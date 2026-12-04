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
 *
 * Each section fails on 0d5d180f and passes after the fix, with a control.
 * Everything is registered in memory for the run; nothing is written.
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

$failed = count( array_filter( $results, static function ( $ok ) {
	return ! $ok;
} ) );
printf( "\n%d passed, %d failed\n", count( $results ) - $failed, $failed );
if ( $failed ) {
	exit( 1 );
}
