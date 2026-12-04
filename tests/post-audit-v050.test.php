<?php
/**
 * Regressions for the review of the work that landed after the v0.50.0
 * release-candidate audit (server side).
 *
 *  - L1 ACF: a multi-term taxonomy sub-field over a taxonomy with no terms
 *       became a multi-select with no choices, and an empty choice list
 *       skips the allowlist, so any value was stored.
 *  - L2 Body-less types: a type under its own REST namespace that shares a
 *       base with posts or pages put that base on the body-less list, so
 *       every post or page opened locked.
 *  - L3 ACF: a repeater inside a row edited as rows even when it sets a
 *       minimum, a maximum or required, though a row's own repeaters are
 *       never counted, so it could be saved short or empty. (b72d2b6f)
 *
 * And the review of the fixes since (post-audit-4):
 *  - F3 Burst: the MainWP user's application password and the Search
 *       Console verifier sat in transients the browser showed, and a share
 *       link's token rode in a transient's name.
 *  - F6 Bricks template conditions and a Gravity Forms confirmation page
 *       named any stored post id's title (a privacy request's address).
 *       (The Popup Maker case, F1, is in popup-maker-status.test.php.)
 *
 * Each section fails on the commit before its fix and passes after, with a
 * control.
 * L1-L3 register in memory for the run; F6 inserts three posts and
 * deletes them however the run ends.
 *
 * Run: wp eval-file <ABSOLUTE path>/tests/post-audit-v050.test.php --user=admin --path=<site>
 *
 * @package minn-admin
 */

$results = array();
$check   = static function ( $label, $ok, $detail = '' ) use ( &$results ) {
	$results[] = (bool) $ok;
	printf( "%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $label, ( $ok || '' === $detail ) ? '' : ' — ' . $detail );
};

/* ===== L1: an empty taxonomy keeps its sub-field locked ===== */
if ( ! function_exists( 'minn_admin_acf_term_choice_field' ) ) {
	echo "SKIP  L1 (the ACF adapter is not loaded)\n";
} else {
	register_taxonomy( 'minn_pa_empty', 'post', array( 'public' => false ) );
	try {
		$meta  = array( 'type' => 'relation', 'name' => 'minn_pa_terms', 'route' => 'minn-admin/v1/x' );
		$empty = minn_admin_acf_term_choice_field( $meta, array( 'type' => 'taxonomy', 'taxonomy' => 'minn_pa_empty', 'field_type' => 'checkbox' ) );
		$check( 'L1 a multi-term sub over a taxonomy with no terms stays locked', null === $empty, wp_json_encode( $empty ) );
		$cat = minn_admin_acf_term_choice_field( $meta, array( 'type' => 'taxonomy', 'taxonomy' => 'category', 'field_type' => 'checkbox' ) );
		$check( 'L1 control: categories still edit as switches with their terms', is_array( $cat ) && 'multicheck' === $cat['type'] && ! empty( $cat['choices'] ), wp_json_encode( $cat ) );
	} finally {
		unregister_taxonomy( 'minn_pa_empty' );
	}
}

/* ===== L2: only wp/v2 types join the body-less list ===== */
register_post_type( 'minn_pa_ns', array(
	'public'         => false,
	'show_in_rest'   => true,
	'rest_namespace' => 'minn-pa/v1',
	'rest_base'      => 'pages',
	'supports'       => array( 'title' ),
) );
register_post_type( 'minn_pa_form', array(
	'public'       => false,
	'show_in_rest' => true,
	'rest_base'    => 'minn-pa-forms',
	'supports'     => array( 'title' ),
) );
try {
	$list = Minn_Admin::bodyless_types();
	$check( 'L2 a type under its own namespace never puts pages on the body-less list', post_type_supports( 'page', 'editor' ) && ! in_array( 'pages', $list, true ), wp_json_encode( $list ) );
	$check( 'L2 control: a wp/v2 type without an editor is still body-less', in_array( 'minn-pa-forms', $list, true ), wp_json_encode( $list ) );
} finally {
	unregister_post_type( 'minn_pa_ns' );
	unregister_post_type( 'minn_pa_form' );
}

/* ===== L3: a bounded repeater inside a row stays locked ===== */
if ( ! function_exists( 'minn_admin_acf_flatten_subs' ) ) {
	echo "SKIP  L3 (the ACF adapter is not loaded)\n";
} else {
	$nested = static function ( $extra ) {
		return array(
			array_merge(
				array(
					'key'        => 'field_minn_pa_tiles',
					'name'       => 'tiles',
					'label'      => 'Tiles',
					'type'       => 'repeater',
					'sub_fields' => array(
						array( 'key' => 'field_minn_pa_tile_title', 'name' => 'title', 'label' => 'Title', 'type' => 'text' ),
					),
				),
				$extra
			),
		);
	};
	$rows_of = static function ( $out ) {
		return array_values( array_filter( $out['subs'], static function ( $s ) {
			return 'rows' === $s['type'];
		} ) );
	};
	foreach ( array( 'min' => array( 'min' => 2 ), 'max' => array( 'max' => 3 ), 'required' => array( 'required' => 1 ) ) as $what => $extra ) {
		$out = minn_admin_acf_flatten_subs( $nested( $extra ) );
		$check( "L3 a nested repeater with {$what} stays locked", ! $rows_of( $out ) && 1 === $out['locked'], wp_json_encode( array( 'rows' => count( $rows_of( $out ) ), 'locked' => $out['locked'] ) ) );
	}
	$out = minn_admin_acf_flatten_subs( $nested( array( 'min' => '', 'max' => 0, 'required' => 0 ) ) );
	$check( 'L3 control: an unbounded nested repeater still edits as rows', 1 === count( $rows_of( $out ) ) && 0 === $out['locked'], wp_json_encode( array( 'rows' => count( $rows_of( $out ) ), 'locked' => $out['locked'] ) ) );
}

/* ===== F3: Burst's credential transients ===== */
$check( 'F3 Burst: the MainWP application-password transient is a credential row', Minn_Admin_DB::is_credential_option( '_transient_burst_mainwp_app_token_7' ) );
$check( 'F3 Burst: the Search Console sign-in verifier is a credential row', Minn_Admin_DB::is_credential_option( '_transient_burst_gsc_connect' ) );
$hidden_row = new ReflectionMethod( 'Minn_Admin_DB', 'is_hidden_row' );
$hidden_row->setAccessible( true );
global $wpdb;
$check( 'F3 Burst: a share link\'s request count, its token in the name, is left out of the browser', $hidden_row->invoke( null, $wpdb->options, array( 'option_name' => '_transient_burst_shared_link_request_count_abc123token' ) ) && $hidden_row->invoke( null, $wpdb->options, array( 'option_name' => '_transient_timeout_burst_shared_link_request_count_abc123token' ) ) );
$check( 'F3 control: an ordinary Burst row stays listed and readable', ! $hidden_row->invoke( null, $wpdb->options, array( 'option_name' => 'burst_db_upgrade_version' ) ) && ! Minn_Admin_DB::is_credential_option( 'burst_db_upgrade_version' ) );

/* ===== F6: stored ids name only readable posts ===== */
$editor = get_user_by( 'login', 'minn-editor' );
$was    = get_current_user_id();
$made   = array();
try {
	$secret = wp_insert_post( array( 'post_type' => 'user_request', 'post_title' => 'pa-leak@example.com', 'post_status' => 'request-pending', 'post_name' => 'pa-leak' ) );
	$public = wp_insert_post( array( 'post_type' => 'page', 'post_title' => 'Pa Public Page', 'post_status' => 'publish' ) );
	$tpl    = wp_insert_post( array( 'post_type' => 'post', 'post_title' => 'Pa Template Probe', 'post_status' => 'draft' ) );
	$made   = array_filter( array( $secret, $public, $tpl ) );
	if ( $editor ) {
		wp_set_current_user( $editor->ID );
	}
	if ( ! function_exists( 'minn_admin_bricks_conditions_summary' ) ) {
		echo "SKIP  F6 Bricks (the adapter is not loaded)\n";
	} else {
		if ( ! defined( 'BRICKS_DB_TEMPLATE_SETTINGS' ) ) {
			define( 'BRICKS_DB_TEMPLATE_SETTINGS', '_bricks_template_settings' );
		}
		update_post_meta( $tpl, BRICKS_DB_TEMPLATE_SETTINGS, array( 'templateConditions' => array( array( 'main' => 'ids', 'ids' => array( $secret ) ) ) ) );
		$text = minn_admin_bricks_conditions_summary( $tpl );
		$check( 'F6 Bricks: a template condition on a privacy request names no address', false === strpos( $text, 'pa-leak@' ), $text );
		update_post_meta( $tpl, BRICKS_DB_TEMPLATE_SETTINGS, array( 'templateConditions' => array( array( 'main' => 'ids', 'ids' => array( $public ) ) ) ) );
		$text = minn_admin_bricks_conditions_summary( $tpl );
		$check( 'F6 Bricks control: a published page is named', false !== strpos( $text, 'Pa Public Page' ), $text );
	}
	if ( ! function_exists( 'minn_admin_gfc_row' ) || ! function_exists( 'rgar' ) ) {
		echo "SKIP  F6 Gravity Forms (the adapter or Gravity Forms is not loaded)\n";
	} else {
		$form = array( 'id' => 1, 'title' => 'Pa Form' );
		$row  = minn_admin_gfc_row( $form, array( 'id' => 'c1', 'type' => 'page', 'pageId' => $secret ) );
		$check( 'F6 Gravity Forms: a confirmation page id on a privacy request names no address', false === strpos( (string) $row['shows'], 'pa-leak@' ), (string) $row['shows'] );
		$row  = minn_admin_gfc_row( $form, array( 'id' => 'c1', 'type' => 'page', 'pageId' => $public ) );
		$check( 'F6 Gravity Forms control: a published page is named', 'Pa Public Page' === $row['shows'], (string) $row['shows'] );
	}
} finally {
	wp_set_current_user( $was );
	foreach ( $made as $id ) {
		wp_delete_post( $id, true );
	}
}

$failed = count( array_filter( $results, static function ( $ok ) {
	return ! $ok;
} ) );
printf( "\n%d passed, %d failed\n", count( $results ) - $failed, $failed );
if ( $failed ) {
	exit( 1 );
}
