<?php
/**
 * Media folders — the provider contract plus the bundled FileBird provider.
 *
 * Browse-first by design: a folder combobox on the existing Media view, fed
 * by whichever folder plugin the site runs. The provider hands Minn its
 * folder list and, per folder, the attachment ids; Minn then filters the
 * normal wp/v2/media query with include= so search, type tabs, Unattached
 * and pagination all keep working. Minn NEVER owns a folder tree of its own
 * (a fifth folder standard invisible to wp-admin and builder pickers), and
 * moving files stays in the plugin's UI for now.
 *
 * Contract (first non-null wins, like minn_admin_traffic):
 *
 *   add_filter( 'minn_admin_media_folders', function ( $provider ) {
 *       if ( null !== $provider ) return $provider;   // someone else answered
 *       return array(
 *           'name'    => 'My Folders',
 *           'folders' => function () {
 *               // Flat list; parent 0 = root. id 0 is reserved for an
 *               // optional "Uncategorized" row (files in no folder) and is
 *               // never treated as a parent. count is optional.
 *               return array( array( 'id' => 12, 'label' => __( 'Logos', 'minn-admin' ), 'parent' => 0, 'count' => 8 ) );
 *           },
 *           'ids'     => function ( $folder_id ) {
 *               // Attachment ids in this folder, or WP_Error. Minn orders
 *               // by date and caps at 500 (newest first) before querying.
 *               return array( 101, 102 );
 *           },
 *           'move'    => function ( $folder_id, array $attachment_ids ) {
 *               // OPTIONAL. Put these attachments in the folder through your
 *               // own machinery (0 = remove from all folders). true or
 *               // WP_Error. Without it, Minn shows no Move control.
 *               return my_folders_move( $folder_id, $attachment_ids );
 *           },
 *       );
 *   } );
 */

defined( 'ABSPATH' ) || exit;

// FileBird's public REST API key: whoever holds it reads and moves the
// library's folders without signing in.
minn_admin_secrets( 'filebird', array( 'options' => array( 'fbv_rest_api_key' ) ) );

/**
 * The active provider descriptor, shape-validated, or null.
 */
function minn_admin_media_folders_provider() {
	$p = apply_filters( 'minn_admin_media_folders', null );
	if ( ! is_array( $p ) || empty( $p['name'] )
		|| empty( $p['folders'] ) || ! is_callable( $p['folders'] )
		|| empty( $p['ids'] ) || ! is_callable( $p['ids'] ) ) {
		return null;
	}
	return $p;
}

/**
 * Boot payload: { name } when a provider is active and the user can browse
 * media, else null (gates the folder combobox client-side).
 */
function minn_admin_media_folders_boot() {
	if ( ! current_user_can( 'upload_files' ) ) {
		return null;
	}
	$p = minn_admin_media_folders_provider();
	if ( ! $p ) {
		return null;
	}
	return array(
		'name' => (string) $p['name'],
		// Move control only when the provider offers it AND the user can
		// organize the library (matches the folder plugins' own gates).
		'move' => ! empty( $p['move'] ) && is_callable( $p['move'] ) && current_user_can( 'upload_files' ),
	);
}

add_action( 'rest_api_init', function () {
	if ( ! minn_admin_media_folders_provider() ) {
		return;
	}

	// The folder list, tree-ordered with depth for combobox indentation.
	minn_admin_endpoint( '/media/folders', array(
		'methods'             => 'GET',
		'gate'                => function () {
			// upload_files, the bar every provider sets on this same data:
			// FileBird's own folder API asks for it, and Real Media Library
			// and Folders surface the tree only inside the media library.
			// A folder tree is not neutral on a site that files by client
			// or by embargo — the names are the roster.
			return current_user_can( 'upload_files' );
		},
		'run'                 => function () {
			$p = minn_admin_media_folders_provider();
			try {
				$raw = call_user_func( $p['folders'] );
			} catch ( \Throwable $e ) {
				return new WP_Error( 'minn_folders_failed', __( 'The folders could not be read.', 'minn-admin' ), array( 'status' => 500 ) );
			}
			$rows = array();
			foreach ( (array) $raw as $f ) {
				if ( ! is_array( $f ) || ! isset( $f['id'] ) || ! isset( $f['label'] ) ) {
					continue;
				}
				$rows[] = array(
					'id'     => (int) $f['id'],
					'label'  => (string) $f['label'],
					'parent' => isset( $f['parent'] ) ? (int) $f['parent'] : 0,
					'count'  => isset( $f['count'] ) && null !== $f['count'] ? (int) $f['count'] : null,
				);
			}
			// Depth-first walk from the roots, provider order preserved
			// (the terms-manager tree convention; orphans surface at root).
			// id 0 is the reserved Uncategorized row: emitted first, never
			// a parent.
			$special = array_values( array_filter( $rows, function ( $r ) {
				return 0 === $r['id'];
			} ) );
			$rows    = array_values( array_filter( $rows, function ( $r ) {
				return 0 !== $r['id'];
			} ) );
			$by_parent = array();
			foreach ( $rows as $r ) {
				$by_parent[ $r['parent'] ][] = $r;
			}
			$seen = array();
			$out  = array();
			$walk = function ( $parent, $depth ) use ( &$walk, &$by_parent, &$seen, &$out ) {
				if ( $depth > 12 || empty( $by_parent[ $parent ] ) ) {
					return;
				}
				foreach ( $by_parent[ $parent ] as $r ) {
					if ( isset( $seen[ $r['id'] ] ) ) {
						continue;
					}
					$seen[ $r['id'] ] = true;
					$r['depth']       = $depth;
					unset( $r['parent'] );
					$out[] = $r;
					$walk( $r['id'], $depth + 1 );
				}
			};
			$walk( 0, 0 );
			foreach ( $rows as $r ) { // orphans (parent id missing)
				if ( ! isset( $seen[ $r['id'] ] ) ) {
					$r['depth'] = 0;
					unset( $r['parent'] );
					$out[] = $r;
				}
			}
			foreach ( $special as $s ) {
				$s['depth'] = 0;
				unset( $s['parent'] );
				array_unshift( $out, $s );
			}
			return rest_ensure_response( array(
				'name'    => (string) $p['name'],
				'folders' => array_slice( $out, 0, 500 ),
			) );
		},
	) );

	// A folder's attachment ids, date-ordered newest-first and capped at 500
	// so the include= URL stays sane. capped=true says the folder holds more.
	minn_admin_endpoint( '/media/folders/(?P<folder>\d+)/ids', array(
		'methods'             => 'GET',
		'gate'                => function () {
			// upload_files, the bar every provider sets on this same data:
			// FileBird's own folder API asks for it, and Real Media Library
			// and Folders surface the tree only inside the media library.
			// A folder tree is not neutral on a site that files by client
			// or by embargo — the names are the roster.
			return current_user_can( 'upload_files' );
		},
		'run'                 => function ( $req ) {
			$p = minn_admin_media_folders_provider();
			try {
				// Folder 0 is "no folder" (FileBird's Uncategorized, Folders'
				// Unassigned), so the capture is not the kernel's id, which
				// answers 404 for 0 before the handler runs.
				$ids = call_user_func( $p['ids'], (int) Minn_Admin::path_param( $req, 'folder' ) );
			} catch ( \Throwable $e ) {
				return new WP_Error( 'minn_folder_ids_failed', __( 'The folders could not be read.', 'minn-admin' ), array( 'status' => 500 ) );
			}
			if ( is_wp_error( $ids ) ) {
				return $ids;
			}
			$ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $ids ) ) ) );
			if ( ! $ids ) {
				return rest_ensure_response( array( 'ids' => array(), 'capped' => false ) );
			}
			// Order and cap in SQL first, then authorize that bounded set.
			// Checking read_post on every id before the cap cost an
			// uncached post lookup (and its parent's) per attachment, so
			// one request on a large library ran tens of thousands of
			// queries.
			$ordered = array_column( Minn_Admin_Kernel_SQL::select(
				array( 'core' => 'posts' ),
				array( 'ID' ),
				array( 'ID' => $ids, 'post_type' => 'attachment', 'post_status' => array( 'not' => array( 'trash' ) ) ),
				array( 'post_date' => 'DESC' ),
				501
			), 'ID' );
			$capped  = count( $ordered ) > 500;
			$ordered = array_map( 'intval', array_slice( $ordered, 0, 500 ) );
			_prime_post_caches( $ordered, false, false );
			// Folder plugins return their whole membership set. Core's
			// media collection still applies read_post per attachment, so
			// this include-list helper must preserve the same boundary.
			$ordered = array_values( array_filter( $ordered, function ( $id ) {
				return current_user_can( 'read_post', $id );
			} ) );
			return rest_ensure_response( array(
				'ids'    => $ordered,
				'capped' => $capped,
			) );
		},
	) );

	// Move attachments into a folder (0 = out of every folder) through the
	// provider's own machinery. Registered only when the provider offers it.
	$provider = minn_admin_media_folders_provider();
	if ( empty( $provider['move'] ) || ! is_callable( $provider['move'] ) ) {
		return;
	}
	minn_admin_endpoint( '/media/folders/move', array(
		'methods'             => 'POST',
		'gate'                => function () {
			return current_user_can( 'upload_files' );
		},
		'args'                => array(
			'folder' => array( 'type' => 'integer', 'required' => true, 'minimum' => 0 ),
			// Every id is authorized one at a time below, so this is not a
			// permission bound. It is the same ceiling the folder listing
			// already uses, so one request cannot turn into a five figure
			// run of term writes and their recounts.
			'ids'    => array( 'type' => 'array', 'required' => true, 'maxItems' => 500, 'items' => array( 'type' => 'integer' ) ),
		),
		'run'                 => function ( $req ) {
			$p   = minn_admin_media_folders_provider();
			$ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $req['ids'] ) ) ) );
			$submitted = count( $ids );
			$ids       = array_values( array_filter( $ids, function ( $id ) {
				// upload_files alone lets an Author reorganise the whole
				// library, including attachments they do not own.
				return 'attachment' === get_post_type( $id ) && current_user_can( 'edit_post', $id );
			} ) );
			if ( count( $ids ) !== $submitted ) {
				return new WP_Error(
					'forbidden',
					__( 'You cannot move one or more of those items.', 'minn-admin' ),
					array( 'status' => 403 )
				);
			}
			if ( ! $ids ) {
				return new WP_Error( 'minn_move_no_ids', __( 'Nothing to move.', 'minn-admin' ), array( 'status' => 400 ) );
			}
			try {
				// The folder the items are being moved OUT of (the folder being
				// viewed), for providers whose own move removes only that one.
				$result = call_user_func( $p['move'], (int) $req['folder'], $ids, max( 0, (int) $req->get_param( 'from' ) ) );
			} catch ( \Throwable $e ) {
				return new WP_Error( 'minn_move_failed', __( 'The files could not be moved.', 'minn-admin' ), array( 'status' => 500 ) );
			}
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			return rest_ensure_response( array( 'ok' => true, 'moved' => count( $ids ) ) );
		},
	) );
} );

/**
 * Bundled provider: FileBird (6.x, custom fbv tables). Everything goes
 * through FileBird's own model so its per-user folder mode (the
 * fbv_folder_created_by filter), counter-type setting and exclusions all
 * apply exactly as on its own screens.
 */
add_filter( 'minn_admin_media_folders', function ( $provider ) {
	if ( null !== $provider || ! defined( 'NJFB_VERSION' ) || ! class_exists( '\FileBird\Model\Folder' ) ) {
		return $provider;
	}
	return array(
		'name'    => 'FileBird',
		'folders' => function () {
			$rows   = \FileBird\Model\Folder::allFolders( 'id, name, parent' );
			$counts = \FileBird\Model\Folder::countAttachments();
			$counts = isset( $counts['display'] ) ? (array) $counts['display'] : array();
			// FileBird's own Uncategorized (files in none of this scope's
			// folders); it computes no count for it and neither do we.
			$out = array( array( 'id' => 0, 'label' => __( 'Uncategorized', 'minn-admin' ), 'parent' => 0, 'count' => null ) );
			foreach ( (array) $rows as $r ) {
				$out[] = array(
					'id'     => (int) $r->id,
					'label'  => (string) $r->name,
					'parent' => (int) $r->parent,
					'count'  => isset( $counts[ $r->id ] ) ? (int) $counts[ $r->id ] : 0,
				);
			}
			return $out;
		},
		'ids'     => function ( $folder_id ) {
			global $wpdb;
			if ( 0 === (int) $folder_id ) {
				// Mirror FileBird's getRelationsWithFolderUser clause: an
				// attachment is uncategorized when no folder of the current
				// scope (0, or the user in per-user mode) claims it.
				$scope = (int) apply_filters( 'fbv_folder_created_by', 0 );
				return $wpdb->get_col( $wpdb->prepare(
					"SELECT p.ID FROM {$wpdb->posts} p
					 WHERE p.post_type = 'attachment' AND p.ID NOT IN (
						SELECT fbva.attachment_id FROM {$wpdb->prefix}fbv_attachment_folder fbva
						INNER JOIN {$wpdb->prefix}fbv fbv ON fbva.folder_id = fbv.id AND fbv.created_by = %d
					 )",
					$scope
				) );
			}
			$per_user = get_option( 'njt_fbv_folder_per_user', '0' ) === '1';
			if ( ! \FileBird\Model\Folder::verifyAuthor( (int) $folder_id, get_current_user_id(), $per_user ) ) {
				return new WP_Error( 'minn_folder_denied', __( 'That folder belongs to another user.', 'minn-admin' ), array( 'status' => 403 ) );
			}
			return \FileBird\Classes\Helpers::getAttachmentIdsByFolderId( (int) $folder_id );
		},
		'move'    => function ( $folder_id, array $ids ) {
			// Mirror FileBird's own assign-folder route: scope check, then
			// their model (fires their hooks, updates their counters).
			$per_user = get_option( 'njt_fbv_folder_per_user', '0' ) === '1';
			if ( ! \FileBird\Model\Folder::verifyAuthor( (int) $folder_id, get_current_user_id(), $per_user ) ) {
				return new WP_Error( 'minn_folder_denied', __( 'That folder belongs to another user.', 'minn-admin' ), array( 'status' => 403 ) );
			}
			\FileBird\Model\Folder::assignFolder( (int) $folder_id, $ids, '' );
			return true;
		},
	);
} );

/**
 * Bundled provider: Real Media Library Lite (custom realmedialibrary tables,
 * public wp_rml_* API). RML's root (id -1, "Unorganized") maps onto the
 * contract's reserved id 0; everything reads through their API so counts and
 * ordering match their own screens. Lite has no per-user folders.
 */
add_filter( 'minn_admin_media_folders', function ( $provider ) {
	if ( null !== $provider || ! function_exists( 'wp_rml_objects' ) || ! function_exists( 'wp_rml_get_attachments' ) ) {
		return $provider;
	}
	return array(
		'name'    => 'Real Media Library',
		'folders' => function () {
			// RML calls its no-folder root "Unorganized" — the reserved id 0.
			$out = array( array( 'id' => 0, 'label' => __( 'Unorganized', 'minn-admin' ), 'parent' => 0, 'count' => null ) );
			foreach ( (array) wp_rml_objects() as $f ) {
				if ( ! is_object( $f ) || ! method_exists( $f, 'getId' ) ) {
					continue;
				}
				$parent = (int) $f->getParent();
				$out[]  = array(
					'id'     => (int) $f->getId(),
					'label'  => (string) $f->getName(),
					'parent' => $parent > 0 ? $parent : 0, // RML root is -1
					'count'  => method_exists( $f, 'getCnt' ) ? (int) $f->getCnt() : null,
				);
			}
			return $out;
		},
		'ids'     => function ( $folder_id ) {
			// 0 = the contract's Uncategorized = RML's root (-1, Unorganized).
			$ids = wp_rml_get_attachments( 0 === (int) $folder_id ? -1 : (int) $folder_id );
			return null === $ids
				? new WP_Error( 'minn_folder_missing', __( 'That folder no longer exists.', 'minn-admin' ), array( 'status' => 404 ) )
				: $ids;
		},
		'move'    => function ( $folder_id, array $ids ) {
			// Their public API, their validation (supress_validation false).
			$r = wp_rml_move( 0 === (int) $folder_id ? _wp_rml_root() : (int) $folder_id, $ids );
			return true === $r
				? true
				: new WP_Error( 'minn_move_failed', implode( ' ', array_map( 'strval', (array) $r ) ), array( 'status' => 400 ) );
		},
	);
} );

/**
 * Bundled provider: Folders by Premio (plain WordPress taxonomy
 * `media_folder`, registered only while "attachment" is enabled on their
 * settings). Terms are the folders; their own admin view includes child
 * folders when filtering, so the ids query does too. Folders 3.2.1 renamed
 * its version constant to FOLDERS_VERSION and stopped defining
 * WCP_FOLDER_VERSION, so either one marks it loaded.
 */
add_filter( 'minn_admin_media_folders', function ( $provider ) {
	if ( null !== $provider
		|| ! ( defined( 'FOLDERS_VERSION' ) || defined( 'WCP_FOLDER_VERSION' ) )
		|| ! taxonomy_exists( 'media_folder' ) ) {
		return $provider;
	}
	return array(
		'name'    => 'Folders',
		'folders' => function () {
			$terms = get_terms( array( 'taxonomy' => 'media_folder', 'hide_empty' => false ) );
			if ( is_wp_error( $terms ) ) {
				return array();
			}
			// Their sidebar's "Unassigned" view (media_folder = -1) = id 0.
			$out = array( array( 'id' => 0, 'label' => __( 'Unassigned', 'minn-admin' ), 'parent' => 0, 'count' => null ) );
			foreach ( $terms as $t ) {
				$out[] = array(
					'id'     => (int) $t->term_id,
					'label'  => (string) $t->name,
					'parent' => (int) $t->parent,
					'count'  => (int) $t->count,
				);
			}
			return $out;
		},
		'ids'     => function ( $folder_id ) {
			if ( 0 === (int) $folder_id ) {
				// Their "Unassigned": attachments carrying no media_folder term.
				return get_posts( array(
					'post_type'        => 'attachment',
					'post_status'      => 'any',
					'fields'           => 'ids',
					'posts_per_page'   => -1,
					'no_found_rows'    => true,
					'suppress_filters' => true,
					'tax_query'        => array( array( 'taxonomy' => 'media_folder', 'operator' => 'NOT EXISTS' ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				) );
			}
			if ( ! term_exists( (int) $folder_id, 'media_folder' ) ) {
				return new WP_Error( 'minn_folder_missing', __( 'That folder no longer exists.', 'minn-admin' ), array( 'status' => 404 ) );
			}
			return get_posts( array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit,private',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'tax_query'      => array( array(
					'taxonomy'         => 'media_folder',
					'field'            => 'term_id',
					'terms'            => (int) $folder_id,
					'include_children' => true, // matches their admin filter
				) ),
			) );
		},
		'move'    => function ( $folder_id, array $ids, $from = 0 ) {
			if ( $folder_id && ! term_exists( (int) $folder_id, 'media_folder' ) ) {
				return new WP_Error( 'minn_folder_missing', __( 'That folder no longer exists.', 'minn-admin' ), array( 'status' => 404 ) );
			}
			// Their move (FoldersItems::save_folder_items) removes only the
			// folder being viewed and ADDS the target, so an item filed in two
			// folders keeps the other one. Folder 0 is their bulk "Unassign"
			// (folder -1 in bulk_folder_action), which clears every folder; an
			// empty term list is their "Unassigned".
			foreach ( $ids as $id ) {
				if ( ! $folder_id ) {
					$r = wp_set_object_terms( $id, array(), 'media_folder', false );
				} else {
					if ( $from && (int) $from !== (int) $folder_id ) {
						wp_remove_object_terms( $id, (int) $from, 'media_folder' );
					}
					$r = wp_set_object_terms( $id, array( (int) $folder_id ), 'media_folder', true );
				}
				if ( is_wp_error( $r ) ) {
					return $r;
				}
			}
			return true;
		},
	);
} );

/**
 * Bundled provider: HappyFiles Pro (plain WordPress taxonomy
 * `happyfiles_category`, hierarchical, REST-exposed). Gated on HappyFiles'
 * OWN access model rather than a capability: per-role option
 * happyfiles_folder_access overridden by per-user meta, values
 * none/view/upload/full, administrators always full. 'none' means their
 * sidebar is disabled for this user, so no provider; only 'full' (their
 * "view, edit, and move folders" tier) gets the Move control. Folder order
 * mirrors their sidebar: happyfiles_position termmeta ascending,
 * unpositioned folders after every positioned one.
 */
add_filter( 'minn_admin_media_folders', function ( $provider ) {
	if ( null !== $provider || ! defined( 'HAPPYFILES_VERSION' ) || ! taxonomy_exists( 'happyfiles_category' ) ) {
		return $provider;
	}
	// Their User class resolves access on init; calling the resolver again is
	// idempotent and covers any context where init ordering differed.
	$access = 'view';
	if ( class_exists( '\HappyFiles\User' ) ) {
		\HappyFiles\User::get_folder_access();
		$access = (string) \HappyFiles\User::$folder_access;
	}
	if ( 'none' === $access ) {
		return $provider;
	}
	$p = array(
		'name'    => 'HappyFiles',
		'folders' => function () {
			$terms = get_terms( array( 'taxonomy' => 'happyfiles_category', 'hide_empty' => false ) );
			if ( is_wp_error( $terms ) ) {
				return array();
			}
			// Their sidebar order: positioned folders ascending, the rest
			// appended in term order (Data::get_folders' running index).
			$rows = array();
			$next = count( $terms );
			foreach ( $terms as $t ) {
				$pos    = get_term_meta( $t->term_id, HAPPYFILES_POSITION, true );
				$rows[] = array(
					'id'     => (int) $t->term_id,
					'label'  => wp_specialchars_decode( (string) $t->name ),
					'parent' => (int) $t->parent,
					'count'  => (int) $t->count,
					'pos'    => is_numeric( $pos ) ? (int) $pos : ++$next,
				);
			}
			usort( $rows, function ( $a, $b ) {
				return $a['pos'] <=> $b['pos'];
			} );
			$out = array( array( 'id' => 0, 'label' => __( 'Uncategorized', 'minn-admin' ), 'parent' => 0, 'count' => null ) );
			foreach ( $rows as $r ) {
				unset( $r['pos'] );
				$out[] = $r;
			}
			return $out;
		},
		'ids'     => function ( $folder_id ) {
			if ( 0 === (int) $folder_id ) {
				// Their "Uncategorized" folder (id -1): attachments carrying
				// no happyfiles_category term at all.
				return get_posts( array(
					'post_type'      => 'attachment',
					'post_status'    => 'inherit,private',
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'tax_query'      => array( array(
						'taxonomy' => 'happyfiles_category',
						'operator' => 'NOT EXISTS',
					) ),
				) );
			}
			if ( ! term_exists( (int) $folder_id, 'happyfiles_category' ) ) {
				return new WP_Error( 'minn_folder_missing', __( 'That folder no longer exists.', 'minn-admin' ), array( 'status' => 404 ) );
			}
			return get_posts( array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit,private',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'tax_query'      => array( array(
					'taxonomy'         => 'happyfiles_category',
					'field'            => 'term_id',
					'terms'            => (int) $folder_id,
					'include_children' => false, // their sidebar filters direct assignments only
				) ),
			) );
		},
	);
	if ( 'full' !== $access ) {
		return $p;
	}
	$p['move'] = function ( $folder_id, array $ids, $from = 0 ) {
		if ( $folder_id && ! term_exists( (int) $folder_id, 'happyfiles_category' ) ) {
			return new WP_Error( 'minn_folder_missing', __( 'That folder no longer exists.', 'minn-admin' ), array( 'status' => 404 ) );
		}
		// Mirror their move_item_ids handler: with "multiple folders per
		// item" enabled a move ADDS the folder, otherwise it replaces. Folder
		// 0 (Uncategorized) takes an item out of every folder in single mode
		// or with their "remove from all folders" on; otherwise only out of
		// the folder being viewed, and out of nothing from All.
		$multiple = (bool) get_option( 'happyfiles_multiple_folders', false );
		$from_all = (bool) get_option( 'happyfiles_remove_from_all_folders', false );
		foreach ( $ids as $id ) {
			if ( ! $folder_id ) {
				if ( ! $multiple || $from_all ) {
					wp_delete_object_term_relationships( $id, 'happyfiles_category' );
				} elseif ( $from ) {
					wp_remove_object_terms( $id, array( (int) $from ), 'happyfiles_category' );
				}
				continue;
			}
			$r = wp_set_object_terms( $id, array( (int) $folder_id ), 'happyfiles_category', $multiple );
			if ( is_wp_error( $r ) ) {
				return $r;
			}
		}
		return true;
	};
	return $p;
} );
