<?php
/**
 * Bundled adapter: Popup Maker (wp.org free, 700k).
 *
 * A popup is written like any other content (a title and a body) but it is
 * never viewable on its own: it opens inside other pages. So:
 *   1. Popups are listed under Content (`minn_admin_listed_types`) and open in
 *      Minn's editor like a page.
 *   2. A "Popup" status panel in the editor says, in plain words, whether the
 *      popup is on, where and when it opens, how long it stays away once
 *      closed, and how often it has been opened and clicked. It switches the
 *      popup on and off. Its targeting and look stay Popup Maker's (the panel
 *      reports them; it does not edit them).
 *   3. Duplicate is how a new campaign starts from last year's popup: the copy
 *      starts without the original's counts and gets its own cookie, so
 *      visitors who closed the original still see the new one.
 *
 * @package minn-admin
 */

defined( 'ABSPATH' ) || exit;

/** Whether Popup Maker is active and its type registered. */
function minn_admin_pum_active() {
	return post_type_exists( 'popup' ) && ( defined( 'POPMAKE_VERSION' ) || class_exists( 'Popup_Maker', false ) || function_exists( 'pum_get_popup' ) );
}

/** Counters and logs a popup keeps for itself. */
function minn_admin_pum_stat_keys() {
	return array(
		'popup_open_count',
		'popup_open_count_total',
		'popup_last_opened',
		'popup_conversion_count',
		'popup_conversion_count_total',
		'popup_conversion_rate',
		'popup_last_conversion',
		'_pum_link_click_count',
		'popup_count_reset',
	);
}

add_filter(
	'minn_admin_listed_types',
	function ( $types ) {
		// The editor reads popups at wp/v2/popups, an alias Popup Maker
		// registers from 1.24.0; on older versions a popup would answer 404.
		if ( minn_admin_pum_active() && method_exists( 'PopupMaker\Controllers\PostTypes', 'register_standard_rest_routes' ) ) {
			$types[] = 'popup';
		}
		return $types;
	}
);

add_filter(
	'minn_admin_duplicate_skip_meta',
	function ( $skip, $post ) {
		return $post && 'popup' === $post->post_type ? array_merge( $skip, minn_admin_pum_stat_keys() ) : $skip;
	},
	10,
	2
);

// The copy's cookie and the triggers that read it take the copy's own name.
add_action(
	'minn_admin_post_duplicated',
	function ( $new_id, $post ) {
		if ( ! $post || 'popup' !== $post->post_type ) {
			return;
		}
		$settings = get_post_meta( $new_id, 'popup_settings', true );
		if ( ! is_array( $settings ) ) {
			return;
		}
		$old = 'pum-' . $post->ID;
		$new = 'pum-' . (int) $new_id;
		foreach ( (array) ( $settings['cookies'] ?? array() ) as $i => $cookie ) {
			if ( isset( $cookie['settings']['name'] ) && $old === $cookie['settings']['name'] ) {
				$settings['cookies'][ $i ]['settings']['name'] = $new;
			}
		}
		foreach ( (array) ( $settings['triggers'] ?? array() ) as $i => $trigger ) {
			$names = $trigger['settings']['cookie_name'] ?? null;
			if ( is_array( $names ) ) {
				$settings['triggers'][ $i ]['settings']['cookie_name'] = array_map( fn( $n ) => $old === $n ? $new : $n, $names );
			} elseif ( $old === $names ) {
				$settings['triggers'][ $i ]['settings']['cookie_name'] = $new;
			}
		}
		// update_post_meta unslashes: slashed, the settings keep their backslashes.
		update_post_meta( $new_id, 'popup_settings', wp_slash( $settings ) );
	},
	10,
	2
);

add_filter(
	'minn_admin_editor_panels',
	function ( $panels ) {
		if ( minn_admin_pum_active() ) {
			$panels['popup-maker'] = array(
				'label'       => __( 'Popup', 'minn-admin' ),
				'sub'         => 'Popup Maker',
				'cap'         => 'edit_posts',
				'statusRoute' => 'minn-admin/v1/popup-maker/{id}',
			);
		}
		return $panels;
	}
);

/**
 * A list of names in plain words: "A", "A and B", "A, B and C".
 *
 * @param string[] $names Names.
 * @return string
 */
function minn_admin_pum_list( array $names ) {
	$names = array_values( array_filter( array_map( 'strval', $names ) ) );
	if ( count( $names ) < 2 ) {
		return (string) ( $names[0] ?? '' );
	}
	$last = array_pop( $names );
	/* translators: 1: comma-separated names, 2: the last name. */
	return sprintf( __( '%1$s and %2$s', 'minn-admin' ), implode( ', ', $names ), $last );
}

/**
 * One targeting condition in plain words ("the home page", "Annie").
 *
 * @param array $c A Popup Maker condition.
 * @return string
 */
function minn_admin_pum_condition( array $c ) {
	$target = (string) ( $c['target'] ?? '' );
	$not    = ! empty( $c['not_operand'] );
	// A list, or (the _ID targets) a comma-separated string of ids.
	$ids    = wp_parse_id_list( $c['settings']['selected'] ?? array() );
	$fixed  = array(
		'is_front_page' => __( 'the home page', 'minn-admin' ),
		'is_home'       => __( 'the blog page', 'minn-admin' ),
		'is_search'     => __( 'search results', 'minn-admin' ),
		'is_404'        => __( 'the page-not-found page', 'minn-admin' ),
	);
	if ( isset( $fixed[ $target ] ) ) {
		$text = $fixed[ $target ];
	} elseif ( preg_match( '/^(tax_)?(.+)_(selected|ID)$/', $target, $m ) && $ids ) {
		// Popup Maker offers these for public post types ({type}_selected) and
		// public taxonomies (tax_{taxonomy}_selected) only, and stores any
		// target it is sent. So a name is given only for those kinds, and a
		// post only when the reader may read it: an id in a condition is not
		// a licence to show a privacy request's address or a coupon's code.
		$type_obj = '' === $m[1] ? get_post_type_object( $m[2] ) : null;
		$tax_obj  = 'tax_' === $m[1] ? get_taxonomy( $m[2] ) : null;
		$names    = array();
		foreach ( $ids as $id ) {
			if ( $type_obj && $type_obj->public ) {
				if ( get_post_type( $id ) === $m[2] && current_user_can( 'read_post', $id ) ) {
					$names[] = html_entity_decode( get_the_title( $id ), ENT_QUOTES );
				}
			} elseif ( $tax_obj && $tax_obj->public ) {
				$term = get_term( $id, $m[2] );
				if ( $term instanceof WP_Term ) {
					$names[] = html_entity_decode( $term->name, ENT_QUOTES );
				}
			}
		}
		$shown = array_slice( array_values( array_filter( $names, 'strlen' ) ), 0, 6 );
		$more  = count( $ids ) - count( $shown );
		$text  = $shown ? minn_admin_pum_list( $shown ) : ucfirst( str_replace( '_', ' ', $target ) );
		if ( $shown && $more > 0 ) {
			/* translators: %d: how many more items. */
			$text .= ' ' . sprintf( __( '(and %d more)', 'minn-admin' ), $more );
		}
	} elseif ( preg_match( '/^(.+)_all$/', $target, $m ) && post_type_exists( $m[1] ) ) {
		/* translators: %s: plural content type name, e.g. "Shows". */
		$text = sprintf( __( 'every one of the %s', 'minn-admin' ), get_post_type_object( $m[1] )->labels->name );
	} else {
		$text = ucfirst( str_replace( '_', ' ', $target ) );
	}
	/* translators: %s: a place, e.g. "the home page". */
	return $not ? sprintf( __( 'anywhere but %s', 'minn-admin' ), $text ) : $text;
}

/**
 * The panel's model for one popup.
 *
 * @param int $id Popup ID.
 * @return array
 */
function minn_admin_pum_status( $id ) {
	$settings = get_post_meta( $id, 'popup_settings', true );
	$settings = is_array( $settings ) ? $settings : array();
	// As Popup Maker reads it (PUM_Model_Popup::is_enabled): a popup that
	// never stored the flag, or stored something other than 0 or 1, is on.
	$raw  = get_post_meta( $id, 'enabled', true );
	$on   = '' === $raw || ! in_array( (int) $raw, array( 0, 1 ), true ) || 1 === (int) $raw;
	$live = 'publish' === get_post_status( $id );

	// Where. Every group must match, and a group matches on any one of its
	// conditions (Popup Maker's check_conditions).
	$groups = array();
	foreach ( (array) ( $settings['conditions'] ?? array() ) as $group ) {
		$parts = array_map( 'minn_admin_pum_condition', array_filter( (array) $group, 'is_array' ) );
		if ( $parts ) {
			$groups[] = implode( __( ', or on ', 'minn-admin' ), $parts );
		}
	}
	/* translators: %s: places, e.g. "the home page or Annie". */
	$where = $groups ? sprintf( __( 'On %s', 'minn-admin' ), implode( __( ' and on ', 'minn-admin' ), $groups ) ) : __( 'On every page', 'minn-admin' );

	// When.
	$when = array();
	foreach ( (array) ( $settings['triggers'] ?? array() ) as $t ) {
		$type = (string) ( $t['type'] ?? '' );
		if ( 'auto_open' === $type ) {
			$secs   = round( (int) ( $t['settings']['delay'] ?? 0 ) / 1000, 1 );
			/* translators: %s: seconds, e.g. 0.5. */
			$when[] = $secs > 0 ? sprintf( __( 'by itself, %s seconds after the page opens', 'minn-admin' ), rtrim( rtrim( number_format( $secs, 1 ), '0' ), '.' ) ) : __( 'by itself, as the page opens', 'minn-admin' );
		} elseif ( 'click_open' === $type ) {
			$when[] = __( 'when someone clicks one of its links', 'minn-admin' );
		} elseif ( 'exit_intent' === $type ) {
			$when[] = __( 'when someone moves to leave the page', 'minn-admin' );
		} elseif ( 'scroll' === $type ) {
			$when[] = __( 'when someone scrolls down the page', 'minn-admin' );
		} elseif ( $type ) {
			$when[] = str_replace( '_', ' ', $type );
		}
	}
	$when_text = $when ? ucfirst( minn_admin_pum_list( $when ) ) : __( 'Never by itself (nothing opens it)', 'minn-admin' );

	// Coming back.
	$again = __( 'On every visit, even after it is closed', 'minn-admin' );
	foreach ( (array) ( $settings['cookies'] ?? array() ) as $cookie ) {
		$time = trim( (string) ( $cookie['settings']['time'] ?? '' ) );
		if ( ! empty( $cookie['settings']['session'] ) ) {
			$again = __( 'Once closed, not again until the browser is reopened', 'minn-admin' );
		} elseif ( $time ) {
			/* translators: %s: a length of time, e.g. "1 month". */
			$again = sprintf( __( 'Once closed, not again for %s', 'minn-admin' ), $time );
		}
		break;
	}

	$opens  = (int) get_post_meta( $id, 'popup_open_count', true );
	$clicks = (int) get_post_meta( $id, 'popup_conversion_count', true );
	$last   = (int) get_post_meta( $id, 'popup_last_opened', true );

	if ( ! $on ) {
		$summary = __( 'Off', 'minn-admin' );
		$tone    = 'amber';
	} elseif ( ! $live ) {
		$summary = __( 'On, shows once published', 'minn-admin' );
		$tone    = 'amber';
	} else {
		$summary = __( 'On', 'minn-admin' ) . ' · ' . lcfirst( $where );
		$tone    = 'green';
	}

	$rows = array(
		array(
			'label' => __( 'Showing', 'minn-admin' ),
			'value' => $on ? ( $live ? __( 'Yes', 'minn-admin' ) : __( 'Not yet: publish it to show it', 'minn-admin' ) ) : __( 'No, it is switched off', 'minn-admin' ),
			'tone'  => $on && $live ? 'green' : 'amber',
		),
		array( 'label' => __( 'Where', 'minn-admin' ), 'value' => $where ),
		array( 'label' => __( 'Opens', 'minn-admin' ), 'value' => $when_text ),
		array( 'label' => __( 'Comes back', 'minn-admin' ), 'value' => $again ),
	);
	if ( $opens || $clicks ) {
		$rows[] = array(
			'label' => __( 'Seen', 'minn-admin' ),
			/* translators: 1: number of opens, 2: number of clicks, 3: percent. */
			'value' => sprintf( __( 'Opened %1$s times, %2$s clicks (%3$s%%)', 'minn-admin' ), number_format_i18n( $opens ), number_format_i18n( $clicks ), $opens ? number_format_i18n( 100 * $clicks / $opens, 1 ) : '0' ),
			'hint'  => $last ? sprintf(
				/* translators: %s: time ago, e.g. "2 hours". */
				__( 'Last opened %s ago', 'minn-admin' ),
				human_time_diff( $last )
			) : '',
		);
	}

	// Popup Maker offers the switch once a popup is published.
	$route   = 'minn-admin/v1/popup-maker/' . (int) $id . '/enabled';
	$actions = ! $live ? array() : array(
		$on
			? array( 'label' => __( 'Switch off', 'minn-admin' ), 'route' => $route, 'body' => array( 'enabled' => false ) )
			: array( 'label' => __( 'Switch on', 'minn-admin' ), 'route' => $route, 'body' => array( 'enabled' => true ) ),
	);

	return array(
		'summary' => $summary,
		'tone'    => $tone,
		'note'    => __( 'Where and when a popup opens, and its look, are set in Popup Maker. To start a new popup with the same settings, duplicate this one from the Content list.', 'minn-admin' ),
		'rows'    => $rows,
		'actions' => $actions,
	);
}

// The panel's status: anyone who may edit posts asks; a popup id answers only
// to someone who may edit that popup, any other id with nothing.
minn_admin_endpoint(
	'/popup-maker/(?P<id>\d+)',
	array(
		'methods' => 'GET',
		'active'  => 'minn_admin_pum_active',
		'gate'    => function ( WP_REST_Request $r ) {
			$id = (int) Minn_Admin::path_param( $r );
			return current_user_can( 'edit_posts' ) && ( 'popup' !== get_post_type( $id ) || current_user_can( 'edit_post', $id ) );
		},
		'run'     => function ( WP_REST_Request $r, $ctx ) {
			return 'popup' === get_post_type( $ctx['id'] ) ? minn_admin_pum_status( $ctx['id'] ) : new stdClass();
		},
	)
);

minn_admin_endpoint(
	'/popup-maker/(?P<id>\d+)/enabled',
	array(
		'methods' => 'POST',
		'active'  => 'minn_admin_pum_active',
		'args'    => array(
			'enabled' => array(
				'type'     => 'boolean',
				'required' => true,
			),
		),
		'gate'    => function ( WP_REST_Request $r ) {
			$id = (int) Minn_Admin::path_param( $r );
			return 'popup' === get_post_type( $id ) && current_user_can( 'edit_post', $id );
		},
		'run'     => function ( WP_REST_Request $r, $ctx ) {
			$id = (int) $ctx['id'];
			$on = rest_sanitize_boolean( $r->get_param( 'enabled' ) );
			update_post_meta( $id, 'enabled', $on ? 1 : 0 );
			// Popup Maker keeps its own caches of which popups load.
			if ( function_exists( 'pum_reset_assets' ) ) {
				pum_reset_assets();
			}
			return array(
				'message' => $on ? __( 'Popup switched on', 'minn-admin' ) : __( 'Popup switched off', 'minn-admin' ),
				'status'  => minn_admin_pum_status( $id ),
			);
		},
	)
);
