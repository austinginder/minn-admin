<?php
/**
 * Enable Media Replace (ShortPixel, 600k+) — a "Replace file" action on the
 * media detail modal.
 *
 * The plugin's own ReplaceController does everything (old files removed,
 * new file copied over the same path, attachment metadata + thumbnails
 * regenerated, thumbnail references search-replaced, caches kicked, their
 * wp_handle_replace / enable-media-replace-upload-done hooks fired). Minn
 * only adds the per-item entry point and scopes it to EMR's plain replace
 * mode: same filename, same URL. Rename-and-search or moving the file to a
 * new location stays on EMR's own screen in wp-admin.
 *
 * Caps mirror EMR exactly: upload_files plus their checkImagePermission()
 * (which honors an EMR_CAPABILITY wp-config override and falls back to
 * edit_post on the attachment).
 */

defined( 'ABSPATH' ) || exit;

/**
 * Whether EMR is loaded and the current user may replace files at all
 * (drives the boot flag; the endpoint re-checks per attachment).
 */
function minn_admin_emr_available() {
	if ( ! function_exists( 'emr' ) || ! class_exists( '\EnableMediaReplace\Controller\ReplaceController' ) ) {
		return false;
	}
	// EMR's replace handler always requires upload_files. Its EMR_CAPABILITY
	// wp-config override adds a capability on top (a string, or an array of
	// "replace any" then "replace own"), and its per-attachment check falls
	// back to edit_post under REST, so the constant has to be asked here too.
	// It narrows; it never stands in for upload_files.
	if ( ! current_user_can( 'upload_files' ) ) {
		return false;
	}
	if ( defined( 'EMR_CAPABILITY' ) && false !== EMR_CAPABILITY && '' !== EMR_CAPABILITY ) {
		foreach ( (array) EMR_CAPABILITY as $cap ) {
			if ( is_string( $cap ) && '' !== $cap && current_user_can( $cap ) ) {
				return true;
			}
		}
		return false;
	}
	return true;
}

add_action( 'rest_api_init', function () {
	if ( ! function_exists( 'emr' ) ) {
		return;
	}
	minn_admin_endpoint( '/media/(?P<id>\d+)/replace', array(
		'methods'             => 'POST',
		'gate'                => function ( WP_REST_Request $req ) {
			return minn_admin_emr_available()
				&& emr()->checkImagePermission( get_post( (int) Minn_Admin::path_param( $req ) ) );
		},
		'run'                 => 'minn_admin_emr_replace',
	) );
} );

function minn_admin_emr_replace( $req ) {
	$post_id = (int) Minn_Admin::path_param( $req );
	$post    = get_post( $post_id );
	if ( ! $post || 'attachment' !== $post->post_type ) {
		return new WP_Error( 'minn_emr_not_attachment', __( 'Not a media item.', 'minn-admin' ), array( 'status' => 404 ) );
	}

	$files = $req->get_file_params();
	$file  = isset( $files['file'] ) ? $files['file'] : null;
	if ( ! $file || ! empty( $file['error'] ) || empty( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
		return new WP_Error( 'minn_emr_no_file', __( 'The upload did not arrive. Try again.', 'minn-admin' ), array( 'status' => 400 ) );
	}
	// A network's per-file limit and site quota, which wp-admin applies to
	// Enable Media Replace's own screen and a REST request skips.
	$limit = Minn_Admin::upload_limit_error( (int) filesize( $file['tmp_name'] ) );
	if ( $limit ) {
		return $limit;
	}

	// Let the upload filters run before anything reads the bytes. Core fires
	// this first thing in _wp_handle_upload(), and it is where sanitizers hook:
	// Safe SVG cleans the SVG in place here and refuses one it cannot clean.
	// Replacing in place keeps the original URL, so skipping this stored an
	// unsanitized file at an address that was already published.
	$file = apply_filters( 'wp_handle_upload_prefilter', $file );
	if ( ! empty( $file['error'] ) ) {
		return new WP_Error( 'minn_emr_rejected', (string) $file['error'], array( 'status' => 400 ) );
	}

	// Validate the upload the way core does, then hold EMR's plain-replace
	// contract: the file keeps its name and URL, so the new content must be
	// the same type or the extension would lie about what it serves.
	$check = wp_check_filetype_and_ext( $file['tmp_name'], $file['name'] );
	if ( empty( $check['ext'] ) || empty( $check['type'] ) ) {
		return new WP_Error( 'minn_emr_bad_type', __( 'That file type is not allowed here.', 'minn-admin' ), array( 'status' => 400 ) );
	}
	$current_mime = get_post_mime_type( $post_id );
	if ( $current_mime && $check['type'] !== $current_mime ) {
		return new WP_Error(
			'minn_emr_type_mismatch',
			/* translators: %s: MIME type of the current attachment (e.g. image/jpeg). */
			sprintf( __( 'Replacing in place keeps the same URL, so the new file must stay %s. To swap the type, upload it as a new file.', 'minn-admin' ), $current_mime ),
			array( 'status' => 400 )
		);
	}

	$controller = new \EnableMediaReplace\Controller\ReplaceController( $post_id );
	$params     = array(
		'post_id'           => $post_id,
		'replace_type'      => 'replace',
		// Keep the upload date, refresh only the modified stamp — EMR's
		// TIME_UPDATEMODIFIED, its own default.
		'timestamp_replace' => \EnableMediaReplace\Controller\ReplaceController::TIME_UPDATEMODIFIED,
		'new_date'          => current_time( 'mysql' ),
		'new_location'      => false,
		'location_dir'      => null,
		'is_custom_date'    => false,
		'remove_background' => false,
		'uploadFile'        => $file['tmp_name'],
		'new_filename'      => sanitize_file_name( $file['name'] ),
	);

	try {
		if ( false === $controller->setupParams( $params ) ) {
			return new WP_Error(
				'minn_emr_setup_failed',
				__( 'Enable Media Replace refused the file (error ', 'minn-admin' ) . (int) $controller->returnLastError() . ').',
				array( 'status' => 400 )
			);
		}
		$controller->run();
		$err = $controller->returnLastError();
		if ( $err ) {
			return new WP_Error( 'minn_emr_failed', __( 'The replace did not complete (error ', 'minn-admin' ) . (int) $err . ').', array( 'status' => 500 ) );
		}
	} catch ( \Throwable $e ) {
		return new WP_Error( 'minn_emr_failed', __( 'The file could not be replaced.', 'minn-admin' ), array( 'status' => 500 ) );
	}

	clean_post_cache( $post_id );
	$meta = wp_get_attachment_metadata( $post_id );
	$path = get_attached_file( $post_id );
	return rest_ensure_response( array(
		'ok'       => true,
		'url'      => wp_get_attachment_url( $post_id ),
		'mime'     => get_post_mime_type( $post_id ),
		'width'    => isset( $meta['width'] ) ? (int) $meta['width'] : null,
		'height'   => isset( $meta['height'] ) ? (int) $meta['height'] : null,
		'filesize' => ( $path && file_exists( $path ) ) ? filesize( $path ) : null,
	) );
}
