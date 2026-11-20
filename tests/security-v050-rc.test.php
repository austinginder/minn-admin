<?php
/**
 * Regressions for the v0.50.0 release-candidate audit (server side; the
 * editor's half is security-v050-rc-client.test.js).
 *
 *  - R2  ACF: a changed value skipped ACF's own validation (required, a
 *        number's range, an email, a site's acf/validate_value rule) on a
 *        published post and on an options page any contributor may save.
 *  - R6  MonsterInsights / ExactMetrics: the relay key, token and
 *        Measurement Protocol secret (the profile rows) and the auth return
 *        token (the tt rows) printed in the database browser.
 *  - R7  Really Simple SSL: the licence key its upgrade installer keeps.
 *  - R8  WP Mail SMTP: Email Detective's token, SendLayer quick connect's
 *        secret and the setup wizard's token.
 *  - R16 FileBird: its public REST API key.
 *  - R9  Write fence: a name with an accented letter lands on the real row
 *        under WordPress's default collation (users_can_régister,
 *        wp_cäpabilities) and passed the fence.
 *  - R10 Write fence: a password set through wp_set_password() on a
 *        powerful account was neither refused nor put back.
 *  - R11 oEmbed: every REST save deleted each failed embed and fetched it
 *        again, as often as anyone saved.
 *  - R12 Image blocks: another plugin's exception text reached any author.
 *  - R14 Gravity Forms: opening an entry resolved the host of a link in its
 *        notes, telling whoever wrote the note when it was opened.
 *  - R15 Meta Box: a box MB Include Exclude keeps off some posts was served
 *        on them (Minn's request carries no post for its rule).
 *  - R17 Design-library images: a fetch whose address no curl pin held
 *        (sockets transport) was kept.
 *  - R19 UpdraftPlus: Premium's settings lock was not honoured.
 *
 * Each section fails on the RC (237e3c7d) and passes after the fix, with a
 * control where the fix could over-block. Fixtures are put back however the
 * run ends.
 *
 * Run: wp eval-file <ABSOLUTE path>/tests/security-v050-rc.test.php --user=admin --path=<site>
 *
 * @package minn-admin
 */

require_once __DIR__ . '/lib/signals.php';
require_once ABSPATH . 'wp-admin/includes/user.php';

$results = array();
$check   = static function ( $label, $ok, $detail = '' ) use ( &$results ) {
	$results[] = (bool) $ok;
	printf( "%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $label, ( $ok || '' === $detail ) ? '' : ' — ' . $detail );
};
$skip    = static function ( $label ) {
	printf( "SKIP  %s\n", $label );
};
$call    = static function ( $method, $route, $body = null ) {
	$r = new WP_REST_Request( $method, $route );
	if ( null !== $body ) {
		$r->set_header( 'content-type', 'application/json' );
		$r->set_body( wp_json_encode( $body ) );
	}
	$res = rest_do_request( $r );
	return array( $res->get_status(), json_decode( wp_json_encode( $res->get_data() ), true ) );
};
$as      = static function ( $uid, callable $fn ) {
	$was = get_current_user_id();
	wp_set_current_user( $uid );
	try {
		return $fn();
	} finally {
		wp_set_current_user( $was );
	}
};
$once    = static function ( callable $fn ) {
	$done = false;
	$run  = static function () use ( &$done, $fn ) {
		if ( $done ) {
			return;
		}
		$done = true;
		$fn();
	};
	register_shutdown_function( $run );
	return $run;
};
// A Minn request's fence, as rest_request_before_callbacks raises it.
$fenced  = static function ( callable $fn ) {
	$req = new WP_REST_Request( 'POST', '/minn-admin/v1/probe' );
	Minn_Admin_Fences::arm( null, array(), $req );
	try {
		return $fn();
	} finally {
		Minn_Admin_Fences::disarm( null, array(), $req );
	}
};
$tag       = strtolower( wp_generate_password( 6, false ) );
$admin     = get_current_user_id();
$users     = array();
$make_user = static function ( $role ) use ( &$users, $tag ) {
	$login = 'minn-v050rc-' . $role . '-' . count( $users ) . '-' . $tag;
	$id    = wp_insert_user( array(
		'user_login' => $login,
		'user_pass'  => wp_generate_password( 24 ),
		'user_email' => $login . '@example.invalid',
		'role'       => $role,
	) );
	if ( is_wp_error( $id ) || ! is_int( $id ) || $id < 2 ) {
		return 0;
	}
	$users[] = $id;
	return $id;
};
$drop_users = $once( static function () use ( &$users ) {
	foreach ( $users as $id ) {
		if ( is_int( $id ) && $id > 1 ) {
			wp_delete_user( $id );
		}
	}
} );

/*
 * R6 R7 R8 R16 credential rows.
 */
( static function () use ( $check ) {
	foreach ( array(
		'R6'  => array( 'monsterinsights_site_profile', 'monsterinsights_network_profile', 'monsterinsights_site_tt', 'monsterinsights_network_tt', 'exactmetrics_site_profile', 'exactmetrics_network_profile', 'exactmetrics_site_tt', 'exactmetrics_network_tt' ),
		'R7'  => array( 'rsssl_auto_installed_license' ),
		'R8'  => array( 'wp_mail_smtp_email_detective_site_token', '_transient_wp_mail_smtp_sendlayer_quick_connect_challenge_secret', '_transient_wp_mail_smtp_setup_wizard_token' ),
		'R16' => array( 'fbv_rest_api_key' ),
	) as $id => $names ) {
		$open = array_values( array_filter( $names, static function ( $n ) {
			return ! Minn_Admin_DB::is_credential_option( $n );
		} ) );
		$check( "{$id} the database browser hides " . implode( ', ', $names ), ! $open, implode( ', ', $open ) );
	}
	$check( 'R6-R16 control: an ordinary row stays readable', ! Minn_Admin_DB::is_credential_option( 'blogname' ) && ! Minn_Admin_DB::is_credential_option( 'monsterinsights_settings' ) );
	$check( 'R6-R16 the declarations read in full', ! Minn_Admin_Kernel_Secrets::problems(), wp_json_encode( Minn_Admin_Kernel_Secrets::problems() ) );
} )();

/*
 * R9 accented names under the write fence.
 */
( static function () use ( $check, $skip, $as, $fenced, $make_user, $once, $admin ) {
	global $wpdb;
	$collation = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s', $wpdb->options, 'option_name' ) );
	if ( false === stripos( $collation, 'unicode' ) && false === stripos( $collation, '0900' ) ) {
		$skip( 'R9 fence: option_name collation ' . $collation . ' does not fold accents' );
		return;
	}
	$editor = $make_user( 'editor' );
	$victim = $make_user( 'subscriber' );
	if ( ! $editor || ! $victim ) {
		$check( 'R9 fixture users', false );
		return;
	}
	$was_reg  = get_option( 'users_can_register' );
	$was_role = get_option( 'default_role' );
	$put      = $once( static function () use ( $was_reg, $was_role ) {
		update_option( 'users_can_register', $was_reg );
		update_option( 'default_role', $was_role );
	} );
	try {
		update_option( 'users_can_register', '0' );
		$as( $editor, static function () use ( $fenced ) {
			$fenced( static function () {
				update_option( "users_can_r\xC3\xA9gister", '1' );
			} );
		} );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'users_can_register', 'options' );
		$check( 'R9 an editor cannot open registration through an accented option name', '0' === (string) get_option( 'users_can_register' ), (string) get_option( 'users_can_register' ) );

		$key = $wpdb->get_blog_prefix() . "c\xC3\xA4pabilities";
		$as( $editor, static function () use ( $fenced, $victim, $key ) {
			$fenced( static function () use ( $victim, $key ) {
				update_user_meta( $victim, $key, array( 'administrator' => true ) );
			} );
		} );
		clean_user_cache( $victim );
		$caps = (array) get_user_meta( $victim, $wpdb->get_blog_prefix() . 'capabilities', true );
		$check( 'R9 nor make a subscriber an administrator through an accented meta key', empty( $caps['administrator'] ), wp_json_encode( $caps ) );

		// An admin-like role holding manage_options alone: the accented
		// spelling asks at least what the plain name asks.
		$opsonly = $make_user( 'editor' );
		if ( $opsonly ) {
			( new WP_User( $opsonly ) )->add_cap( 'manage_options' );
			$as( $opsonly, static function () use ( $fenced ) {
				$fenced( static function () {
					update_option( "users_can_r\xC3\xA9gister", '1' );
					update_option( "d\xC3\xA9fault_role", 'administrator' );
				} );
			} );
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'users_can_register', 'options' );
			wp_cache_delete( 'default_role', 'options' );
			$check( 'R9 a manage_options-only role cannot reach registration or the default role through accented names', '0' === (string) get_option( 'users_can_register' ) && 'administrator' !== get_option( 'default_role' ), get_option( 'users_can_register' ) . ' ' . get_option( 'default_role' ) );
		}
		$as( $editor, static function () use ( $fenced ) {
			$fenced( static function () {
				update_option( 'minn_v050rc_probe', 'ok' );
			} );
		} );
		$check( 'R9 control: an editor\'s ordinary option write still lands', 'ok' === get_option( 'minn_v050rc_probe' ) );
		$as( $admin, static function () use ( $fenced ) {
			$fenced( static function () {
				update_option( "minn_v050rc_\xC3\xA9", 'ok' );
			} );
		} );
		$check( 'R9 control: an administrator\'s accented option name still lands (ACF keeps non-Latin field names)', 'ok' === get_option( "minn_v050rc_\xC3\xA9" ) );
	} finally {
		delete_option( 'minn_v050rc_probe' );
		delete_option( "minn_v050rc_\xC3\xA9" );
		$put();
	}
} )();

/*
 * R10 wp_set_password() on a powerful account.
 */
( static function () use ( $check, $as, $fenced, $make_user ) {
	$editor = $make_user( 'editor' );
	$boss   = $make_user( 'administrator' );
	$plain  = $make_user( 'subscriber' );
	if ( ! $editor || ! $boss || ! $plain ) {
		$check( 'R10 fixture users', false );
		return;
	}
	$before = get_userdata( $boss )->user_pass;
	$as( $editor, static function () use ( $fenced, $boss ) {
		$fenced( static function () use ( $boss ) {
			wp_set_password( 'minn-v050rc-takeover', $boss );
		} );
	} );
	clean_user_cache( $boss );
	$check( 'R10 an editor\'s wp_set_password() on an administrator is put back', get_userdata( $boss )->user_pass === $before && ! wp_check_password( 'minn-v050rc-takeover', get_userdata( $boss )->user_pass, $boss ) );
	$as( $editor, static function () use ( $fenced, $plain ) {
		$fenced( static function () use ( $plain ) {
			wp_set_password( 'minn-v050rc-plain', $plain );
		} );
	} );
	clean_user_cache( $plain );
	$check( 'R10 control: a password set on an account with no power lands', wp_check_password( 'minn-v050rc-plain', get_userdata( $plain )->user_pass, $plain ) );
} )();

/*
 * R11 failed embeds are not fetched again on every save.
 */
( static function () use ( $check, $skip, $once ) {
	if ( empty( $GLOBALS['wp_embed'] ) || ! method_exists( 'Minn_Admin', 'refresh_oembed_cache' ) ) {
		$skip( 'R11 oEmbed: no refresh hook' );
		return;
	}
	$url  = 'https://minn-v050rc.example/watch/1';
	$pid  = wp_insert_post( array( 'post_title' => 'Minn v050 rc embeds', 'post_status' => 'draft', 'post_content' => "Intro\n\n{$url}\n\nOutro" ) );
	$drop = $once( static function () use ( $pid ) {
		wp_delete_post( $pid, true );
	} );
	$hits = 0;
	$fake = static function ( $pre, $args, $u ) use ( &$hits ) {
		if ( false !== strpos( (string) $u, 'minn-v050rc.example' ) ) {
			++$hits;
			return new WP_Error( 'minn_offline', 'offline' );
		}
		return $pre;
	};
	add_filter( 'pre_http_request', $fake, 10, 3 );
	try {
		Minn_Admin::refresh_oembed_cache( get_post( $pid ) ); // the first save fetches and fails
		$first = $hits;
		$hits  = 0;
		Minn_Admin::refresh_oembed_cache( get_post( $pid ) );
		$check( 'R11 premise: the first lookup fetched and failed', $first > 0, (string) $first );
		$check( 'R11 a save does not fetch a failure cached within the day again', 0 === $hits, (string) $hits );
		foreach ( get_post_meta( $pid ) as $k => $v ) {
			if ( 0 === strpos( $k, '_oembed_time_' ) ) {
				update_post_meta( $pid, $k, time() - 2 * DAY_IN_SECONDS );
			}
		}
		$hits = 0;
		Minn_Admin::refresh_oembed_cache( get_post( $pid ) );
		$check( 'R11 control: one older than core\'s TTL is fetched again', $hits > 0, (string) $hits );
	} finally {
		remove_filter( 'pre_http_request', $fake, 10 );
		$drop();
	}
} )();

/*
 * R12 an image block's exception text.
 */
( static function () use ( $check, $call, $as, $make_user, $once ) {
	$author = $make_user( 'author' );
	if ( ! $author ) {
		$check( 'R12 fixture user', false );
		return;
	}
	$att  = wp_insert_attachment( array( 'post_title' => 'minn v050 rc', 'post_mime_type' => 'image/png', 'post_status' => 'inherit', 'post_author' => $author ), false );
	$drop = $once( static function () use ( $att ) {
		wp_delete_attachment( $att, true );
	} );
	$reg  = static function ( $b ) {
		$b['minn/v050-throw'] = array(
			'rebuild' => static function () {
				throw new RuntimeException( 'SQLSTATE in /srv/secret/path/wp-content/plugins/x.php near SELECT * FROM wp_users' );
			},
		);
		return $b;
	};
	add_filter( 'minn_admin_image_blocks', $reg );
	try {
		list( $st, $d ) = $as( $author, static function () use ( $call, $att ) {
			return $call( 'POST', '/minn-admin/v1/image-block', array( 'block' => 'minn/v050-throw', 'ids' => array( $att ) ) );
		} );
		$check( 'R12 premise: the rebuild ran and failed', 500 === $st, $st . ' ' . wp_json_encode( $d ) );
		$check( 'R12 an author does not see the plugin\'s exception text', false === strpos( (string) ( $d['message'] ?? '' ), '/srv/secret' ), (string) ( $d['message'] ?? '' ) );
	} finally {
		remove_filter( 'minn_admin_image_blocks', $reg );
		$drop();
	}
} )();

/*
 * R14 a note's link host is not resolved.
 */
( static function () use ( $check, $skip, $call, $once ) {
	if ( ! class_exists( 'GFAPI' ) || ! class_exists( 'GFFormsModel' ) || ! method_exists( 'GFFormsModel', 'add_note' ) ) {
		$skip( 'R14 Gravity Forms: not active' );
		return;
	}
	$forms = GFAPI::get_forms();
	if ( ! $forms ) {
		$skip( 'R14 Gravity Forms: no form' );
		return;
	}
	$eid  = GFAPI::add_entry( array( 'form_id' => (int) $forms[0]['id'] ) );
	$drop = $once( static function () use ( $eid ) {
		if ( is_int( $eid ) ) {
			GFAPI::delete_entry( $eid );
		}
	} );
	try {
		if ( ! is_int( $eid ) ) {
			$check( 'R14 fixture entry', false, wp_json_encode( $eid ) );
			return;
		}
		// A host that never resolves: shown only when nothing looked it up.
		GFFormsModel::add_note( $eid, get_current_user_id(), 'admin', 'See <a href="https://minn-v050rc-beacon.invalid/t">the file</a>' );
		list( $st, $d ) = $call( 'GET', '/minn-admin/v1/gf/entries/' . $eid );
		$urls = array();
		array_walk_recursive( $d, static function ( $v, $k ) use ( &$urls ) {
			if ( 'value' === $k && is_string( $v ) && false !== strpos( $v, 'minn-v050rc-beacon' ) ) {
				$urls[] = $v;
			}
		} );
		$check( 'R14 the entry opens', 200 === $st, (string) $st );
		$check( 'R14 a note\'s link is shown without resolving its host', in_array( 'https://minn-v050rc-beacon.invalid/t', $urls, true ), wp_json_encode( $urls ) );
		GFFormsModel::add_note( $eid, get_current_user_id(), 'admin', 'Bad <a href="javascript:alert(1)">x</a>' );
		list( , $d2 ) = $call( 'GET', '/minn-admin/v1/gf/entries/' . $eid );
		$check( 'R14 control: a javascript: link is still not offered', false === strpos( wp_json_encode( $d2 ), 'javascript:alert' ) );
	} finally {
		$drop();
	}
} )();

/*
 * R15 Meta Box exclude rules.
 */
( static function () use ( $check, $skip, $once ) {
	if ( ! function_exists( 'minn_admin_meta_box_boxes_for' ) || ! function_exists( 'rwmb_get_registry' ) || ! minn_admin_meta_box_active() ) {
		$skip( 'R15 Meta Box: not active' );
		return;
	}
	$pid  = wp_insert_post( array( 'post_title' => 'Minn v050 rc box', 'post_status' => 'draft' ) );
	$drop = $once( static function () use ( $pid ) {
		wp_delete_post( $pid, true );
	} );
	// MB Include Exclude's shape: a rwmb_show filter reading the request.
	$rule = static function ( $show, $mb ) {
		if ( ! empty( $mb['exclude']['ID'] ) ) {
			$post = isset( $_GET['post'] ) ? (int) $_GET['post'] : 0; // phpcs:ignore WordPress.Security.NonceVerification
			return $show && ! in_array( $post, (array) $mb['exclude']['ID'], true );
		}
		return $show;
	};
	add_filter( 'rwmb_show', $rule, 10, 2 );
	$ids = array();
	foreach ( array( 'ex' => array( 'exclude' => array( 'ID' => array( $pid ) ) ), 'plain' => array() ) as $k => $extra ) {
		$id    = 'minn_v050rc_' . $k;
		$ids[] = $id;
		$mb    = rwmb_get_registry( 'meta_box' )->make( array_merge( array( 'id' => $id, 'title' => $id, 'post_types' => array( 'post' ), 'fields' => array( array( 'id' => $id . '_f', 'type' => 'text', 'name' => 'F' ) ) ), $extra ) );
		unset( $mb );
	}
	try {
		$got = array_map( static function ( $mb ) {
			return $mb->id;
		}, minn_admin_meta_box_boxes_for( 'post', $pid ) );
		$check( 'R15 a box with exclude rules is not served where Minn cannot judge them', ! in_array( 'minn_v050rc_ex', $got, true ), wp_json_encode( $got ) );
		$check( 'R15 control: a box with no rules still is', in_array( 'minn_v050rc_plain', $got, true ), wp_json_encode( $got ) );
	} finally {
		remove_filter( 'rwmb_show', $rule, 10 );
		foreach ( $ids as $id ) {
			$reg = rwmb_get_registry( 'meta_box' );
			if ( method_exists( $reg, 'delete' ) ) {
				$reg->delete( $id );
			}
		}
		$drop();
	}
} )();

/*
 * R17 an image fetch no pin held.
 */
( static function () use ( $check, $skip ) {
	if ( ! function_exists( 'minn_admin_localize_download' ) ) {
		$skip( 'R17 media-localize: not loaded' );
		return;
	}
	if ( ! function_exists( 'download_url' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}
	$url = 'https://example.com/minn-v050rc.png';
	if ( ! minn_admin_localize_host_ok( $url ) ) {
		$skip( 'R17 media-localize: example.com does not resolve here' );
		return;
	}
	// Answered before any transport: http_api_curl never runs, as on a
	// server whose Requests falls back to sockets.
	$fake = static function ( $pre, $args, $u ) use ( $url ) {
		if ( $u === $url ) {
			if ( ! empty( $args['filename'] ) ) {
				file_put_contents( $args['filename'], 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			}
			return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => $args['filename'] ?? null );
		}
		return $pre;
	};
	add_filter( 'pre_http_request', $fake, 10, 3 );
	try {
		$file = minn_admin_localize_download( $url );
		$kept = is_string( $file ) && file_exists( $file );
		if ( is_string( $file ) && file_exists( $file ) ) {
			wp_delete_file( $file );
		}
		$check( 'R17 a fetch no curl pin held is not kept', is_wp_error( $file ) && ! $kept, is_wp_error( $file ) ? $file->get_error_code() : (string) $file );
	} finally {
		remove_filter( 'pre_http_request', $fake, 10 );
	}
} )();

/*
 * R19 UpdraftPlus Premium's settings lock.
 */
( static function () use ( $check, $skip, $as, $admin ) {
	if ( ! function_exists( 'minn_admin_updraftplus_can' ) || ! class_exists( 'UpdraftPlus_Options' ) ) {
		$skip( 'R19 UpdraftPlus: not active' );
		return;
	}
	global $updraftplus_addon_lockadmin;
	$was = $updraftplus_addon_lockadmin;
	try {
		$as( $admin, static function () use ( $check ) {
			$check( 'R19 control: an unlocked UpdraftPlus is served to its manager', minn_admin_updraftplus_can() );
		} );
		$updraftplus_addon_lockadmin = new class() {
			public function return_opts() {
				return array( 'password' => 'minn-v050rc-lock', 'session_length' => 3600, 'support_url' => '' );
			}
		};
		$as( $admin, static function () use ( $check ) {
			$check( 'R19 a locked UpdraftPlus is not served in Minn', ! minn_admin_updraftplus_can() );
		} );
	} finally {
		$updraftplus_addon_lockadmin = $was;
	}
} )();

/*
 * R2 ACF validation, on a published post and an options page.
 */
( static function () use ( $check, $skip, $call, $as, $make_user, $once ) {
	if ( ! function_exists( 'acf_add_local_field_group' ) || ! function_exists( 'acf_add_options_page' ) || ! function_exists( 'minn_admin_acf_options_active' ) ) {
		$skip( 'R2 ACF: ACF PRO not active' );
		return;
	}
	$author = $make_user( 'author' );
	if ( ! $author ) {
		$check( 'R2 fixture user', false );
		return;
	}
	$fields = static function ( $p ) {
		return array(
			array( 'key' => "field_{$p}_num", 'name' => "{$p}_num", 'label' => 'Discount', 'type' => 'number', 'min' => 0, 'max' => 50 ),
			array( 'key' => "field_{$p}_mail", 'name' => "{$p}_mail", 'label' => 'Reply to', 'type' => 'email' ),
			array( 'key' => "field_{$p}_req", 'name' => "{$p}_req", 'label' => 'Required', 'type' => 'text', 'required' => 1 ),
			array(
				'key'        => "field_{$p}_rows",
				'name'       => "{$p}_rows",
				'label'      => 'Buttons',
				'type'       => 'repeater',
				'min'        => 1,
				'sub_fields' => array(
					array( 'key' => "field_{$p}_has", 'name' => 'has', 'label' => 'Has button', 'type' => 'true_false' ),
					array( 'key' => "field_{$p}_title", 'name' => 'title', 'label' => 'Title', 'type' => 'text' ),
					array( 'key' => "field_{$p}_url", 'name' => 'url', 'label' => 'Button URL', 'type' => 'text', 'required' => 1, 'conditional_logic' => array( array( array( 'field' => "field_{$p}_has", 'operator' => '==', 'value' => '1' ) ) ) ),
				),
			),
		);
	};
	acf_add_local_field_group( array( 'key' => 'group_minn_v050rc_post', 'title' => 'Minn v050 rc post', 'fields' => $fields( 'minn_v050p' ), 'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ) ) ) );
	acf_add_options_page( array( 'page_title' => 'Minn v050 rc', 'menu_title' => 'Minn v050 rc', 'menu_slug' => 'minn-v050rc-opts', 'post_id' => 'minn_v050rc_opts', 'capability' => 'edit_posts', 'redirect' => false ) );
	acf_add_local_field_group( array( 'key' => 'group_minn_v050rc_opts', 'title' => 'Minn v050 rc opts', 'fields' => $fields( 'minn_v050o' ), 'location' => array( array( array( 'param' => 'options_page', 'operator' => '==', 'value' => 'minn-v050rc-opts' ) ) ) ) );
	$site_rule = static function ( $valid, $value ) {
		return ( is_string( $value ) && false !== strpos( $value, 'blocked' ) ) ? 'The site refuses that word.' : $valid;
	};
	add_filter( 'acf/validate_value/name=minn_v050o_req', $site_rule, 10, 2 );
	$pid  = wp_insert_post( array( 'post_title' => 'Minn v050 rc acf', 'post_status' => 'publish', 'post_author' => $author ) );
	$dpid = wp_insert_post( array( 'post_title' => 'Minn v050 rc acf draft', 'post_status' => 'draft', 'post_author' => $author ) );
	$drop = $once( static function () use ( $pid, $dpid ) {
		wp_delete_post( $pid, true );
		wp_delete_post( $dpid, true );
		foreach ( array( 'num', 'mail', 'req' ) as $f ) {
			delete_option( "minn_v050rc_opts_minn_v050o_{$f}" );
			delete_option( "_minn_v050rc_opts_minn_v050o_{$f}" );
		}
	} );
	try {
		update_field( 'field_minn_v050p_num', 10, $pid );
		update_field( 'field_minn_v050p_rows', array( array( 'field_minn_v050p_has' => 0, 'field_minn_v050p_title' => 'Row', 'field_minn_v050p_url' => '' ) ), $pid );
		update_field( 'field_minn_v050p_req', 'kept', $pid );
		$as( $author, static function () use ( $check, $call, $pid, $dpid ) {
			list( $st, $d ) = $call( 'POST', "/wp/v2/posts/{$pid}", array( 'minn_acf' => array( 'minn_v050p_num' => '9999', 'minn_v050p_mail' => 'not-an-email', 'minn_v050p_req' => '' ) ) );
			$check( 'R2 a published post keeps a number past its maximum out', '10' === (string) get_post_meta( $pid, 'minn_v050p_num', true ), (string) get_post_meta( $pid, 'minn_v050p_num', true ) );
			$check( 'R2 and an address that is not one', 'not-an-email' !== get_post_meta( $pid, 'minn_v050p_mail', true ) );
			$check( 'R2 and cannot clear a required field', 'kept' === get_post_meta( $pid, 'minn_v050p_req', true ), (string) get_post_meta( $pid, 'minn_v050p_req', true ) );
			// The post is saved; the refusal rides on its answer.
			$check( 'R2 the refusal is named with ACF\'s message', false !== strpos( wp_json_encode( $d ), 'lower than 50' ), $st . ' ' . substr( wp_json_encode( $d ), -400 ) );
			// A row whose required sub is hidden by its condition, as ACF's
			// own form leaves it unsent: editing the row still saves.
			list( $st_rows ) = $call( 'POST', "/wp/v2/posts/{$pid}", array( 'minn_acf' => array( 'minn_v050p_rows' => array( array( '__idx' => 0, 'values' => array( 'title' => 'Edited' ) ) ) ) ) );
			$check( 'R2 control: a repeater row with a hidden required sub still saves', 'Edited' === get_post_meta( $pid, 'minn_v050p_rows_0_title', true ), $st_rows . ' ' . wp_json_encode( get_post_meta( $pid, 'minn_v050p_rows_0_title', true ) ) );
			// ACF's server check counts rows against min (max is its form's).
			$call( 'POST', "/wp/v2/posts/{$pid}", array( 'minn_acf' => array( 'minn_v050p_rows' => array() ) ) );
			$check( 'R2 a repeater emptied below its minimum rows is refused', 1 === (int) get_post_meta( $pid, 'minn_v050p_rows', true ), wp_json_encode( get_post_meta( $pid, 'minn_v050p_rows', true ) ) );
			list( $st2 ) = $call( 'POST', "/wp/v2/posts/{$pid}", array( 'minn_acf' => array( 'minn_v050p_num' => '25' ) ) );
			$check( 'R2 control: a valid value saves', '25' === (string) get_post_meta( $pid, 'minn_v050p_num', true ), $st2 . ' ' . get_post_meta( $pid, 'minn_v050p_num', true ) );
			$call( 'POST', "/wp/v2/posts/{$dpid}", array( 'minn_acf' => array( 'minn_v050p_num' => '9999' ) ) );
			$check( 'R2 control: a draft saves incomplete, as on ACF\'s screen', '9999' === (string) get_post_meta( $dpid, 'minn_v050p_num', true ), (string) get_post_meta( $dpid, 'minn_v050p_num', true ) );
		} );
		$contrib = 0;
		foreach ( get_users( array( 'role' => 'contributor', 'number' => 1, 'fields' => 'ID' ) ) as $u ) {
			$contrib = (int) $u;
		}
		$as( $contrib ? $contrib : $author, static function () use ( $check, $call ) {
			list( $st ) = $call( 'POST', '/minn-admin/v1/acf/options/minn-v050rc-opts/tab-0', array( 'values' => array( 'field_minn_v050o_num' => '9999', 'field_minn_v050o_req' => 'ok' ) ) );
			wp_cache_delete( 'alloptions', 'options' );
			$check( 'R2 an options page refuses a value past its maximum', 400 === $st && '9999' !== (string) get_option( 'minn_v050rc_opts_minn_v050o_num' ), $st . ' ' . wp_json_encode( get_option( 'minn_v050rc_opts_minn_v050o_num' ) ) );
			list( $st2 ) = $call( 'POST', '/minn-admin/v1/acf/options/minn-v050rc-opts/tab-0', array( 'values' => array( 'field_minn_v050o_req' => 'this is blocked' ) ) );
			wp_cache_delete( 'alloptions', 'options' );
			$check( 'R2 and a value the site\'s own rule refuses', 400 === $st2 && 'this is blocked' !== get_option( 'minn_v050rc_opts_minn_v050o_req' ), $st2 . ' ' . wp_json_encode( get_option( 'minn_v050rc_opts_minn_v050o_req' ) ) );
			list( $st3 ) = $call( 'POST', '/minn-admin/v1/acf/options/minn-v050rc-opts/tab-0', array( 'values' => array( 'field_minn_v050o_num' => '20', 'field_minn_v050o_mail' => 'ok@example.com', 'field_minn_v050o_req' => 'fine' ) ) );
			wp_cache_delete( 'alloptions', 'options' );
			$check( 'R2 control: valid options save', 200 === $st3 && '20' === (string) get_option( 'minn_v050rc_opts_minn_v050o_num' ), $st3 . ' ' . wp_json_encode( get_option( 'minn_v050rc_opts_minn_v050o_num' ) ) );
		} );
	} finally {
		remove_filter( 'acf/validate_value/name=minn_v050o_req', $site_rule, 10 );
		acf_remove_local_field_group( 'group_minn_v050rc_post' );
		acf_remove_local_field_group( 'group_minn_v050rc_opts' );
		$drop();
	}
} )();

$drop_users();

$failed = count( array_filter( $results, static function ( $ok ) {
	return ! $ok;
} ) );
printf( "\n%d passed, %d failed\n", count( $results ) - $failed, $failed );
if ( $failed ) {
	exit( 1 );
}
