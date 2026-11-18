<?php
/**
 * Regressions for the v0.49.0 shipped-zip registry scan (findings that open
 * v0.50.0), server side.
 *
 * L5: Enable Media Replace's route wrote the new file with no word from the
 *   network's upload limits. wp-admin applies them through
 *   check_upload_size(), hooked only by the wp-admin includes, so on a
 *   network an Author could replace their media with files of any size and
 *   fill the site's quota. Minn_Admin::upload_limit_error() asks the same
 *   three questions core's REST media controller asks; every Minn path that
 *   writes an uploaded file outside core's media routes calls it before the
 *   write. Run on a network subsite for the limits themselves.
 *
 * Run: wp eval-file tests/security-v050-registry.test.php --user=admin --path=<site> [--url=<subsite>]
 *
 * @package minn-admin
 */

$results = array();
$check   = function ( $label, $ok, $detail = '' ) use ( &$results ) {
	$results[] = (bool) $ok;
	printf( "%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $label, ( $ok || '' === $detail ) ? '' : " — {$detail}" );
};
$summary = function () use ( &$results ) {
	printf( "\nsecurity-v050-registry: %d/%d passed\n", count( array_filter( $results ) ), count( $results ) );
	exit( count( array_filter( $results ) ) === count( $results ) ? 0 : 1 );
};

if ( ! current_user_can( 'upload_files' ) || ! class_exists( 'Minn_Admin' ) ) {
	echo "SKIP  run with --user=<an administrator> on a site running Minn Admin\n";
	return;
}
$src = static function ( $rel ) {
	return (string) file_get_contents( dirname( __DIR__ ) . '/' . $rel ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
};

/*
 * L5: the limits, and the paths that must ask them.
 */
$check( 'L5 Minn_Admin::upload_limit_error() exists', method_exists( 'Minn_Admin', 'upload_limit_error' ) );

// Every Minn path that writes an uploaded or fetched file outside core's
// media routes asks before the write.
$emr = $src( 'includes/adapters/enable-media-replace.php' );
$at  = strpos( $emr, 'Minn_Admin::upload_limit_error(' );
$check( 'L5 the Enable Media Replace route asks the network\'s limits before Enable Media Replace runs', false !== $at && $at < (int) strpos( $emr, 'new \EnableMediaReplace\Controller\ReplaceController' ) );
$loc = $src( 'includes/adapters/media-localize.php' );
$at  = strpos( $loc, 'Minn_Admin::upload_limit_error(' );
$check( 'L5 localizing a design\'s images asks the network\'s limits before the sideload', false !== $at && $at < (int) strpos( $loc, 'media_handle_sideload( array(' ) );

if ( ! method_exists( 'Minn_Admin', 'upload_limit_error' ) ) {
	$summary();
}
if ( ! is_multisite() ) {
	$check( 'L5 a single site has no network upload limits', null === Minn_Admin::upload_limit_error( 50 * MB_IN_BYTES ) );
	echo "SKIP  L5 the network limits themselves: run with --url=<a network subsite>\n";
	$summary();
}

// Network and site options borrowed for the run, put back however it ends.
$was = array(
	'maxk'     => get_site_option( 'fileupload_maxk', null ),
	'disabled' => get_site_option( 'upload_space_check_disabled', null ),
	'space'    => get_option( 'blog_upload_space', null ),
);
$restore = static function () use ( $was ) {
	null === $was['maxk'] ? delete_site_option( 'fileupload_maxk' ) : update_site_option( 'fileupload_maxk', $was['maxk'] );
	null === $was['disabled'] ? delete_site_option( 'upload_space_check_disabled' ) : update_site_option( 'upload_space_check_disabled', $was['disabled'] );
	null === $was['space'] ? delete_option( 'blog_upload_space' ) : update_option( 'blog_upload_space', $was['space'] );
};
register_shutdown_function( $restore );
try {
	update_site_option( 'upload_space_check_disabled', 0 );
	update_option( 'blog_upload_space', 1000 );
	update_site_option( 'fileupload_maxk', 1500 );
	$check( 'L5 a small file within the limits may be written', null === Minn_Admin::upload_limit_error( 2 * KB_IN_BYTES ) );

	$e = Minn_Admin::upload_limit_error( 1600 * KB_IN_BYTES );
	$check( 'L5 a file over the network\'s per-file limit is refused (400)', is_wp_error( $e ) && 'minn_upload_file_too_big' === $e->get_error_code() && 400 === ( $e->get_error_data()['status'] ?? 0 ), is_wp_error( $e ) ? $e->get_error_code() : 'allowed' );

	update_option( 'blog_upload_space', 0 );
	delete_transient( 'dirsize_cache' );
	$e = Minn_Admin::upload_limit_error( 2 * KB_IN_BYTES );
	$check( 'L5 a file the site has no space left for is refused (400)', is_wp_error( $e ) && in_array( $e->get_error_code(), array( 'minn_upload_limited_space', 'minn_upload_quota_exceeded' ), true ), is_wp_error( $e ) ? $e->get_error_code() : 'allowed' );

	update_site_option( 'upload_space_check_disabled', 1 );
	$check( 'L5 a network that turned the space check off is not limited', null === Minn_Admin::upload_limit_error( 1600 * KB_IN_BYTES ) );
} finally {
	$restore();
}

$summary();
