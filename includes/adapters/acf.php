<?php
/**
 * Bundled adapter: Advanced Custom Fields (free and Pro).
 *
 * The proving adapter for the editor-panels framework. Values used to ride
 * ACF's own `acf` REST object, which only exists for field groups with
 * "Show in REST API" enabled — off by default, so on most real sites the
 * panel never rendered at all. Values now ride a dedicated `minn_acf` REST
 * field (the Meta Box / Pods pattern), read and written through ACF's own
 * get_field / update_field by field key, so every applicable group shows up
 * regardless of that setting. Complex field types the app has no control for
 * (relationships, flexible content, clone…) defer to wp-admin, mirroring the
 * editor's locked-mode philosophy.
 *
 * @package minn-admin
 */

defined( 'ABSPATH' ) || exit;

// color_picker stores a plain color string and renders as a text input;
// image stores an attachment id and rides the form engine's image control
// ({ id, url }) in the editor panel and a pick-button row in the inspector;
// gallery stores an ordered attachment-id array and rides the islands
// images editor in items mode (reorder / replace / remove / add); wysiwyg
// stores an HTML fragment and edits in the rich-text modal; checkbox (and a
// select with `multiple`) stores an ordered choice-key array and rides the
// engine's multicheck control; button_group is a styled radio.
// Date fields map onto the app's own picker: date_picker stores 'Ymd' and
// rides the engine's date control ('YYYY-MM-DD'), date_time_picker stores
// 'Y-m-d H:i:s' and rides datetime ('YYYY-MM-DDTHH:mm'), time_picker stores
// 'H:i:s' and rides the lenient time text control ('HH:mm').
// File stores an attachment id like image, but rides the file control (any
// attachment type, filename shown instead of a thumb).
// Relational fields (post_object / relationship / page_link / taxonomy /
// user) map onto ONE picker pair: `suggest` (single, async search) and
// `relation` (ordered multi with chips), both searching through the
// /acf/relation route which honors each field's own constraints.
// The link type stores { title, url, target } and rides the engine's
// three-part link control (URL, text, new-tab).
const MINN_ADMIN_ACF_SIMPLE_TYPES = array( 'text', 'textarea', 'number', 'range', 'email', 'url', 'select', 'radio', 'button_group', 'checkbox', 'true_false', 'color_picker', 'image', 'gallery', 'file', 'link', 'wysiwyg', 'date_picker', 'date_time_picker', 'time_picker', 'post_object', 'relationship', 'page_link', 'taxonomy', 'user' );

/** Layout-only ACF field types: chrome, not data — never mapped, never counted as locked. */
const MINN_ADMIN_ACF_CHROME_TYPES = array( 'tab', 'message', 'accordion' );

/**
 * Stored image value (attachment id) → the { id, url } shape the image
 * control speaks, or '' when unset.
 *
 * @param mixed $val Raw stored value.
 * @return array|string
 */
function minn_admin_acf_image_out( $val ) {
	$id = is_numeric( $val ) ? (int) $val : 0;
	return $id > 0 ? array(
		'id'  => $id,
		'url' => (string) wp_get_attachment_image_url( $id, 'thumbnail' ),
	) : '';
}

/**
 * Stored gallery value (ordered attachment-id list) → [{ id, url }].
 *
 * @param mixed $val Raw stored value.
 * @return array[]
 */
function minn_admin_acf_gallery_out( $val ) {
	$items = array();
	foreach ( (array) $val as $gid ) {
		// A deleted attachment is not an image the panel can show (or send
		// back); ACF's own gallery skips it the same way.
		if ( is_numeric( $gid ) && (int) $gid > 0 && 'attachment' === get_post_type( (int) $gid ) ) {
			$items[] = array(
				'id'  => (int) $gid,
				'url' => (string) wp_get_attachment_image_url( (int) $gid, 'thumbnail' ),
			);
		}
	}
	return $items;
}

/**
 * Incoming image value ({ id, url }, a bare id, or empty) → validated
 * attachment id, or '' to clear (ACF's own form save stores '').
 *
 * @param mixed $value Incoming value.
 * @return int|string
 */
function minn_admin_acf_image_in( $value ) {
	// The same three questions the SEO panel asks of a social image, and the
	// same ones every other mapper that accepts a picture has to ask. They
	// live in minn_admin_attachment_in() so a mapper added later inherits
	// them instead of reaching the rule again on its own.
	return minn_admin_attachment_in( $value );
}

/**
 * Stored multi-choice value (checkbox / multiple select) → list of strings.
 *
 * @param mixed $val Raw stored value.
 * @return string[]
 */
function minn_admin_acf_choices_out( $val ) {
	$out = array();
	foreach ( (array) $val as $x ) {
		if ( is_scalar( $x ) ) {
			$out[] = (string) $x;
		}
	}
	return $out;
}

/**
 * May the current user store markup through ACF unfiltered?
 *
 * ACF runs wp_kses_post_deep over the WHOLE payload on both of its own write
 * paths (the metabox save and its REST field) whenever this says no, on the
 * post scope as much as the options scope. The predicate is theirs when it
 * is loaded, so a site that filters acf/allow_unfiltered_html gets the same
 * answer through Minn.
 *
 * @return bool
 */
function minn_admin_acf_trusts_markup() {
	if ( function_exists( 'acf_allow_unfiltered_html' ) ) {
		return (bool) acf_allow_unfiltered_html();
	}
	return current_user_can( 'unfiltered_html' );
}

/**
 * Incoming multi-choice value → deduped list of strings, whitelisted against
 * the field's choices (skipped for ACF checkbox `allow_custom` fields, whose
 * custom entries are legitimate values).
 *
 * @param mixed $value Incoming value.
 * @param array $field Mapped field ({ choices, anyChoice }).
 * @return string[]
 */
function minn_admin_acf_choices_in( $value, $field, $scope = 'post' ) {
	$keys = array();
	if ( empty( $field['anyChoice'] ) && ! empty( $field['choices'] ) && is_array( $field['choices'] ) ) {
		$keys = array_map( 'strval', array_keys( $field['choices'] ) );
	}
	// A declared choice list IS the allowlist: anything outside it is dropped
	// below, so nothing arbitrary can survive. With ACF's "Allow Custom" set,
	// or no choices declared at all, there is no list to lean on and the value
	// is whatever was sent, and ACF's own save runs wp_kses_post_deep over it
	// for anyone without unfiltered_html on every scope. The same rule the
	// plain string types get in minn_admin_acf_value_in has to reach the array
	// types too; it cannot be applied there: that guard only sees strings, and
	// this returns a list.
	$trusted = $keys || minn_admin_acf_trusts_markup();
	$out = array();
	foreach ( (array) $value as $v ) {
		if ( ! is_scalar( $v ) ) {
			continue;
		}
		$v = (string) $v;
		if ( $keys && ! in_array( $v, $keys, true ) ) {
			continue;
		}
		if ( ! $trusted ) {
			$v = wp_kses_post( $v );
		}
		if ( ! in_array( $v, $out, true ) ) {
			$out[] = $v;
		}
	}
	return $out;
}

/**
 * A multi-choice value as written, with the stored picks the field does not
 * offer put back where they were stored. The panel draws a switch for each
 * of the field's current choices only, so a stored pick outside them (a
 * choice removed since, an "Allow Custom" entry, a value written by code)
 * cannot be unticked in Minn, and turning another switch in the same list
 * dropped it. A repeater row comes back whole, so the same happened there to
 * a sub nobody touched. ACF's own updater stores the list it is given.
 *
 * @param array $field  Mapped field.
 * @param mixed $value  What minn_admin_acf_value_in() made of the sent value.
 * @param mixed $stored The raw stored value (null when there is none).
 * @return mixed
 */
function minn_admin_acf_choices_keep( $field, $value, $stored ) {
	if ( ! is_array( $value ) || 'multicheck' !== ( $field['type'] ?? '' ) || null === $stored || false === $stored || '' === $stored ) {
		return $value;
	}
	$offered = array_map( 'strval', array_keys( is_array( $field['choices'] ?? null ) ? $field['choices'] : array() ) );
	$value   = array_values( $value );
	$sent    = array_map( 'strval', $value );
	foreach ( array_values( (array) $stored ) as $pos => $v ) {
		if ( ! is_scalar( $v ) || '' === (string) $v || in_array( (string) $v, $offered, true ) || in_array( (string) $v, $sent, true ) ) {
			continue;
		}
		array_splice( $value, min( $pos, count( $value ) ), 0, array( $v ) );
		$sent[] = (string) $v;
	}
	return $value;
}

/**
 * Stored file value (attachment id) → { id, url, name } for the file
 * control, or '' when unset. Writes reuse minn_admin_acf_image_in — a file
 * is the same validated attachment id.
 *
 * @param mixed $val Raw stored value.
 * @return array|string
 */
function minn_admin_acf_file_out( $val ) {
	$id = is_numeric( $val ) ? (int) $val : 0;
	if ( $id <= 0 ) {
		return '';
	}
	$url = (string) wp_get_attachment_url( $id );
	$name = $url ? wp_basename( $url ) : '';
	return array(
		'id'   => $id,
		'url'  => $url,
		'name' => $name ? $name : '#' . $id,
	);
}

/**
 * Stored ACF link value → { title, url, target } for the link control
 * ('' when unset). target normalizes to '_blank' or ''.
 *
 * @param mixed $val Raw stored value.
 * @return array|string
 */
function minn_admin_acf_link_out( $val ) {
	// ACF before 5.6 stored a link as a post id or a bare URL, and its own
	// field still reads both (get_link()): a field changed to Link from URL
	// or Page Link holds them. A post id shows here only to who may read it,
	// and 0 is no post (get_permalink( 0 ) would name the current one). A
	// save that writes the structure holding it whole stores it in the array
	// shape (minn_admin_acf_links_upgraded()), title and URL included, as
	// ACF's own screen and front end show them to anyone.
	if ( is_scalar( $val ) && ! is_bool( $val ) && '' !== trim( (string) $val ) ) {
		$val = is_numeric( $val )
			? ( (int) $val > 0 && current_user_can( 'read_post', (int) $val ) ? array( 'title' => get_the_title( (int) $val ), 'url' => (string) get_permalink( (int) $val ) ) : array() )
			: array( 'url' => (string) $val );
	}
	if ( ! is_array( $val ) ) {
		return '';
	}
	return array(
		'title'  => isset( $val['title'] ) && is_scalar( $val['title'] ) ? (string) $val['title'] : '',
		'url'    => isset( $val['url'] ) && is_scalar( $val['url'] ) ? (string) $val['url'] : '',
		'target' => empty( $val['target'] ) ? '' : '_blank',
	);
}

/**
 * A pre-5.6 link (a post id or a bare URL) in the array shape ACF's own form
 * posts for it. ACF's update_value keeps only an array with a url, so a link
 * written back in its old shape (a repeater row saved whole) is emptied. A
 * post id converts whether or not the caller may read that post, as ACF's
 * own screen and front end resolve it; the caller cannot choose the id.
 *
 * @param mixed $held Stored value.
 * @return array|null Null when the value is not an old-shape link.
 */
function minn_admin_acf_link_legacy( $held ) {
	if ( ! is_scalar( $held ) || is_bool( $held ) || '' === trim( (string) $held ) ) {
		return null;
	}
	if ( is_numeric( $held ) ) {
		if ( (int) $held <= 0 ) {
			return null;
		}
		$url = (string) get_permalink( (int) $held );
		return '' === $url ? null : array( 'title' => (string) get_the_title( (int) $held ), 'url' => $url, 'target' => '' );
	}
	return array( 'title' => '', 'url' => (string) $held, 'target' => '' );
}

/**
 * A whole stored structure (a repeater's rows, flexible sections, a group)
 * with every old-shape link in it, at any depth, in the array shape ACF's own
 * form posts. ACF writes such a structure through each sub-field's
 * update_value, and a link's empties anything but an array with a url, so a
 * link the form never showed (inside a nested repeater, a clone, a sub hidden
 * by prepare_field or a condition) was lost to an edit of its neighbour.
 * ACF's screen renders and reposts each of those, or does not post it.
 *
 * @param array $field An ACF field definition (acf_get_field()).
 * @param mixed $value Its stored value, keyed by sub-field key.
 * @return mixed
 */
function minn_admin_acf_links_upgraded( $field, $value ) {
	$type = is_array( $field ) ? (string) ( $field['type'] ?? '' ) : '';
	if ( 'link' === $type ) {
		$v = minn_admin_acf_link_legacy( $value );
		return null === $v ? $value : $v;
	}
	if ( ! is_array( $value ) || ! in_array( $type, array( 'group', 'repeater', 'flexible_content', 'clone' ), true ) ) {
		return $value;
	}
	$subs_of = function ( $parent ) {
		$subs = isset( $parent['sub_fields'] ) && is_array( $parent['sub_fields'] ) ? $parent['sub_fields'] : array();
		if ( ! $subs && function_exists( 'acf_get_fields' ) && ! empty( $parent['key'] ) ) {
			$subs = (array) acf_get_fields( $parent );
		}
		return $subs;
	};
	$keyed = function ( $subs, $row ) {
		foreach ( $subs as $sub ) {
			if ( is_array( $sub ) && ! empty( $sub['key'] ) && is_array( $row ) && array_key_exists( $sub['key'], $row ) ) {
				$row[ $sub['key'] ] = minn_admin_acf_links_upgraded( $sub, $row[ $sub['key'] ] );
			}
		}
		return $row;
	};
	if ( 'group' === $type || 'clone' === $type ) {
		return $keyed( $subs_of( $field ), $value );
	}
	if ( 'repeater' === $type ) {
		$subs = $subs_of( $field );
		foreach ( $value as $i => $row ) {
			$value[ $i ] = $keyed( $subs, $row );
		}
		return $value;
	}
	// Flexible content: each section by its own layout's sub-fields.
	$layouts = array();
	foreach ( (array) ( $field['layouts'] ?? array() ) as $layout ) {
		if ( is_array( $layout ) && isset( $layout['name'] ) ) {
			$layouts[ (string) $layout['name'] ] = isset( $layout['sub_fields'] ) && is_array( $layout['sub_fields'] ) ? $layout['sub_fields'] : array();
		}
	}
	foreach ( $value as $i => $row ) {
		$name = is_array( $row ) && isset( $row['acf_fc_layout'] ) ? (string) $row['acf_fc_layout'] : '';
		if ( isset( $layouts[ $name ] ) ) {
			$value[ $i ] = $keyed( $layouts[ $name ], $row );
		}
	}
	return $value;
}

/**
 * The ACF definition for a mapped field, for minn_admin_acf_links_upgraded().
 *
 * A field from a seamless clone carries a composed key (field_CLONE_field_ORIG)
 * that acf_get_field() cannot resolve; its mapper keeps the resolved array.
 *
 * @param array $field Mapped field (carries the ACF key, may carry `_acf`).
 * @return array|null
 */
function minn_admin_acf_definition( $field ) {
	if ( ! empty( $field['_acf'] ) && is_array( $field['_acf'] ) ) {
		return $field['_acf'];
	}
	if ( ! function_exists( 'acf_get_field' ) || empty( $field['key'] ) ) {
		return null;
	}
	$def = acf_get_field( $field['key'] );
	return is_array( $def ) ? $def : null;
}

/**
 * The sub-fields ACF writes under a field: a repeater's, group's or clone's,
 * or those of every flexible layout.
 *
 * @param array $f ACF field definition.
 * @return array
 */
function minn_admin_acf_def_children( $f ) {
	$type = is_array( $f ) ? (string) ( $f['type'] ?? '' ) : '';
	if ( 'flexible_content' === $type ) {
		$subs = array();
		foreach ( (array) ( $f['layouts'] ?? array() ) as $layout ) {
			if ( is_array( $layout ) && ! empty( $layout['sub_fields'] ) && is_array( $layout['sub_fields'] ) ) {
				$subs = array_merge( $subs, $layout['sub_fields'] );
			}
		}
		return $subs;
	}
	if ( ! in_array( $type, array( 'repeater', 'group', 'clone' ), true ) ) {
		return array();
	}
	$subs = isset( $f['sub_fields'] ) && is_array( $f['sub_fields'] ) ? $f['sub_fields'] : array();
	if ( ! $subs && 'clone' !== $type && function_exists( 'acf_get_fields' ) && ! empty( $f['key'] ) ) {
		$subs = (array) acf_get_fields( $f );
	}
	return $subs;
}

/**
 * Is there a flexible-content field at or under this definition?
 *
 * @param array $f     ACF field definition.
 * @param int   $depth Recursion guard.
 * @return bool
 */
function minn_admin_acf_def_has_flex( $f, $depth = 0 ) {
	if ( ! is_array( $f ) || $depth > 8 ) {
		return false;
	}
	if ( 'flexible_content' === ( $f['type'] ?? '' ) ) {
		return true;
	}
	foreach ( minn_admin_acf_def_children( $f ) as $sub ) {
		if ( minn_admin_acf_def_has_flex( $sub, $depth + 1 ) ) {
			return true;
		}
	}
	return false;
}

/**
 * How many times writing these fields whole has a term-saving taxonomy field
 * set the object's terms, per taxonomy. One inside rows (a repeater's or a
 * flexible layout's) counts as two: it runs once per row.
 *
 * @param array $fields ACF field definitions.
 * @param bool  $rows   Whether these sit inside rows.
 * @param int   $depth  Recursion guard.
 * @return array Taxonomy => count.
 */
function minn_admin_acf_term_writes( $fields, $rows = false, $depth = 0 ) {
	$out = array();
	if ( $depth > 8 ) {
		return $out;
	}
	foreach ( (array) $fields as $f ) {
		if ( ! is_array( $f ) ) {
			continue;
		}
		$type = (string) ( $f['type'] ?? '' );
		if ( 'taxonomy' === $type ) {
			$tax = isset( $f['taxonomy'] ) && is_string( $f['taxonomy'] ) ? $f['taxonomy'] : '';
			if ( ! empty( $f['save_terms'] ) && '' !== $tax ) {
				$out[ $tax ] = ( $out[ $tax ] ?? 0 ) + ( $rows ? 2 : 1 );
			}
			continue;
		}
		$in_rows = $rows || in_array( $type, array( 'repeater', 'flexible_content' ), true );
		foreach ( minn_admin_acf_term_writes( minn_admin_acf_def_children( $f ), $in_rows, $depth + 1 ) as $tax => $n ) {
			$out[ $tax ] = ( $out[ $tax ] ?? 0 ) + $n;
		}
	}
	return $out;
}

/**
 * minn_admin_acf_term_writes() over every field of these groups: the set a
 * save on one object answers to.
 *
 * @param array $groups ACF field groups.
 * @return array Taxonomy => count.
 */
function minn_admin_acf_groups_term_writes( $groups ) {
	$all = array();
	foreach ( (array) $groups as $group ) {
		$all = array_merge( $all, (array) acf_get_fields( $group ) );
	}
	return minn_admin_acf_term_writes( $all );
}

/**
 * Does a flexible-content field at or under this one hold disabled sections
 * or renamed labels (ACF 6.5+) on this object? Walks the stored rows, since a
 * flexible field inside a repeater keeps that meta per row
 * (`_rep_0_fx_layout_meta`).
 *
 * @param array      $f         ACF field definition.
 * @param string     $name      Its full stored name.
 * @param int|string $object_id Post id or options id.
 * @param int        $depth     Recursion guard.
 * @return bool
 */
function minn_admin_acf_layout_meta_held( $f, $name, $object_id, $depth = 0 ) {
	if ( '' === $name || $depth > 8 || ! function_exists( 'acf_get_metadata_by_field' ) || ! minn_admin_acf_def_has_flex( $f ) ) {
		return false;
	}
	$walk = function ( $subs, $prefix ) use ( $object_id, $depth ) {
		foreach ( (array) $subs as $sub ) {
			if ( is_array( $sub ) && '' !== (string) ( $sub['name'] ?? '' ) && minn_admin_acf_layout_meta_held( $sub, $prefix . $sub['name'], $object_id, $depth + 1 ) ) {
				return true;
			}
		}
		return false;
	};
	$type = (string) ( $f['type'] ?? '' );
	if ( 'flexible_content' === $type ) {
		$meta = acf_get_metadata_by_field( $object_id, array( 'name' => '_' . $name . '_layout_meta' ) );
		if ( is_array( $meta ) && ( ! empty( $meta['disabled'] ) || ! empty( $meta['renamed'] ) ) ) {
			return true;
		}
		$layouts = array();
		foreach ( (array) ( $f['layouts'] ?? array() ) as $layout ) {
			if ( is_array( $layout ) && isset( $layout['name'] ) ) {
				$layouts[ (string) $layout['name'] ] = $layout['sub_fields'] ?? array();
			}
		}
		foreach ( (array) acf_get_metadata_by_field( $object_id, array( 'name' => $name ) ) as $i => $layout ) {
			if ( is_scalar( $layout ) && isset( $layouts[ (string) $layout ] ) && $walk( $layouts[ (string) $layout ], "{$name}_{$i}_" ) ) {
				return true;
			}
		}
		return false;
	}
	if ( 'repeater' === $type ) {
		$count = (int) acf_get_metadata_by_field( $object_id, array( 'name' => $name ) );
		for ( $i = 0; $i < $count; $i++ ) {
			if ( $walk( minn_admin_acf_def_children( $f ), "{$name}_{$i}_" ) ) {
				return true;
			}
		}
		return false;
	}
	// A group's subs store under its own name, a clone's under its parent's.
	$prefix = 'group' === $type ? $name . '_' : substr( $name, 0, strlen( $name ) - strlen( (string) ( $f['name'] ?? '' ) ) );
	return $walk( minn_admin_acf_def_children( $f ), $prefix );
}

/**
 * Must this field stay in wp-admin, because writing it from Minn would lose
 * something ACF keeps beside its value?
 *
 * Minn writes a repeater, a flexible-content field or an options-page group
 * whole, through each sub-field's update_value, outside ACF's acf/save_post.
 * Three things do not survive that, so such a field counts as living in
 * wp-admin and is neither read nor written here:
 *
 * - Disabled sections and renamed labels (ACF 6.5+), kept in a flexible
 *   field's `_{name}_layout_meta`. Its load_value drops a disabled section
 *   outside wp-admin and its update_value rebuilds that meta from the rows it
 *   is given, so a write deletes the one and clears the other, at any depth.
 * - Terms saved by a taxonomy field. Outside acf/save_post every call sets
 *   the object's terms outright, where ACF's screen collects them all first,
 *   so one in rows, or a second field saving the same taxonomy, leaves the
 *   object holding only the last call's terms. Terms saved from an options
 *   page attach to no real object, there as on ACF's own screen.
 * - A field from a seamless clone. Its composed key (field_CLONE_field_ORIG)
 *   is one get_field() and update_field() cannot resolve, so both fall back
 *   to a meta key of that name and an edit never reaches the real field. A
 *   flexible one written through its resolved definition (`_acf`) stores
 *   that composed key as its `_{name}` reference, where ACF's clone save
 *   restores the original, and get_field() then no longer finds it.
 *
 * @param array      $f         Top-level ACF field definition.
 * @param int|string $object_id Post id or options id (0 for a post not yet saved).
 * @param array      $terms     minn_admin_acf_groups_term_writes() for the object.
 * @return bool
 */
function minn_admin_acf_wp_admin_only( $f, $object_id, $terms ) {
	if ( ! is_array( $f ) ) {
		return false;
	}
	if ( ! empty( $f['_clone'] ) ) {
		return true;
	}
	$decoded = function_exists( 'acf_decode_post_id' ) ? acf_decode_post_id( $object_id ) : array();
	if ( 'option' !== ( $decoded['type'] ?? '' ) ) {
		foreach ( minn_admin_acf_term_writes( array( $f ) ) as $tax => $n ) {
			if ( max( $n, $terms[ $tax ] ?? 0 ) > 1 ) {
				return true;
			}
		}
	}
	return $object_id && minn_admin_acf_layout_meta_held( $f, (string) ( $f['name'] ?? '' ), $object_id );
}

/**
 * Incoming link value → ACF's stored { title, url, target } array.
 * '' clears; null = invalid (script-running URLs refuse the whole write).
 *
 * @param mixed $value Incoming value.
 * @return array|string|null
 */
/**
 * Is this URL safe to store for a theme to print into an href?
 *
 * An anchored regex over the raw string is not enough. A browser strips C0
 * control characters and whitespace before it resolves a scheme, so
 * "java\tscript:alert(1)" and a URL led by a newline both run while reading
 * as something else to a naive test. Normalise the same way the browser does
 * before looking at the scheme, and let esc_url_raw() have the final say so
 * the allowed set is WordPress's rather than a list kept here.
 *
 * @param string $url Candidate URL.
 * @return bool
 */
/**
 * The storable form of a URL a field holds, or null when there is none.
 *
 * Checking that esc_url_raw() returns SOMETHING and then storing the original
 * is weaker than it looks: esc_url_raw strips quotes and encodes spaces rather
 * than emptying the string, so `http://a" onmouseover="x` passes the check and
 * the quote is kept, which breaks out of an unescaped href in a theme. The
 * page_link field next door has always compared the round trip; do the same
 * here and store the sanitized value, which is what every other URL writer in
 * the plugin does.
 *
 * @param mixed $url Raw field value.
 * @return string|null Sanitized URL, '' when cleared, null when refused.
 */
function minn_admin_acf_url_clean( $url ) {
	// The rule is shared with every other adapter that stores a typed link;
	// see includes/adapters/shared-links.php.
	return minn_admin_url_clean( $url );
}

/** Back-compat predicate for callers that only need the yes/no. */
function minn_admin_acf_url_ok( $url ) {
	return null !== minn_admin_acf_url_clean( $url );
}

function minn_admin_acf_link_in( $value ) {
	if ( null === $value || false === $value || '' === $value ) {
		return '';
	}
	if ( ! is_array( $value ) && ! is_object( $value ) ) {
		return null;
	}
	$value = (array) $value;
	$url   = isset( $value['url'] ) && is_scalar( $value['url'] ) ? trim( (string) $value['url'] ) : '';
	$title = isset( $value['title'] ) && is_scalar( $value['title'] ) ? (string) $value['title'] : '';
	$url   = minn_admin_acf_url_clean( $url );
	if ( null === $url ) {
		return null;
	}
	// A link's title is free text on the same site-global options path, and a
	// link value returns before the options-scope filter downstream, so hold it
	// to the same markup floor the plain text fields get.
	if ( '' !== $title && ! minn_admin_acf_trusts_markup() ) {
		$title = wp_kses_post( $title );
	}
	if ( '' === $url && '' === $title ) {
		return ''; // both emptied = cleared
	}
	$target = ! empty( $value['target'] ) && 'false' !== $value['target'] ? '_blank' : '';
	return array(
		'title'  => $title,
		'url'    => $url,
		'target' => $target,
	);
}

/**
 * Stored ACF date ('Ymd') → the date control's 'YYYY-MM-DD' ('' when unset).
 *
 * @param mixed $val Raw stored value.
 * @return string
 */
function minn_admin_acf_date_out( $val ) {
	$val = is_scalar( $val ) ? (string) $val : '';
	if ( preg_match( '/^(\d{4})(\d{2})(\d{2})$/', $val, $m ) ) {
		return $m[1] . '-' . $m[2] . '-' . $m[3];
	}
	return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $val ) ? $val : '';
}

/**
 * Incoming date ('YYYY-MM-DD' or 'Ymd') → ACF's stored 'Ymd'.
 * '' clears; null means invalid — the caller skips the write.
 *
 * @param mixed $value Incoming value.
 * @return string|null
 */
function minn_admin_acf_date_in( $value ) {
	if ( null === $value || false === $value || '' === $value ) {
		return '';
	}
	if ( ! is_scalar( $value ) ) {
		return null;
	}
	$value = (string) $value;
	if ( preg_match( '/^(\d{4})-?(\d{2})-?(\d{2})$/', $value, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
		return $m[1] . $m[2] . $m[3];
	}
	return null;
}

/**
 * Stored ACF datetime ('Y-m-d H:i:s') → 'YYYY-MM-DDTHH:mm' ('' when unset).
 *
 * @param mixed $val Raw stored value.
 * @return string
 */
function minn_admin_acf_datetime_out( $val ) {
	$val = is_scalar( $val ) ? (string) $val : '';
	return preg_match( '/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2})(:\d{2})?$/', $val, $m ) ? $m[1] . 'T' . $m[2] : '';
}

/**
 * Incoming datetime → ACF's stored 'Y-m-d H:i:s'. '' clears; null = invalid.
 *
 * @param mixed $value Incoming value.
 * @return string|null
 */
function minn_admin_acf_datetime_in( $value ) {
	if ( null === $value || false === $value || '' === $value ) {
		return '';
	}
	if ( ! is_scalar( $value ) ) {
		return null;
	}
	if ( preg_match( '/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})(:\d{2})?$/', (string) $value, $m )
		&& checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) && (int) $m[4] < 24 && (int) $m[5] < 60 ) {
		// Same trailing-optional-group trap as time_in: absent, not ''.
		return $m[1] . '-' . $m[2] . '-' . $m[3] . ' ' . $m[4] . ':' . $m[5] . ( empty( $m[6] ) ? ':00' : $m[6] );
	}
	return null;
}

/**
 * Stored ACF time ('H:i:s') → 'HH:mm' ('' when unset).
 *
 * @param mixed $val Raw stored value.
 * @return string
 */
function minn_admin_acf_time_out( $val ) {
	$val = is_scalar( $val ) ? (string) $val : '';
	return preg_match( '/^(\d{2}:\d{2})(:\d{2})?$/', $val, $m ) ? $m[1] : '';
}

/**
 * Incoming time → ACF's stored 'H:i:s'. '' clears; null = invalid.
 *
 * @param mixed $value Incoming value.
 * @return string|null
 */
function minn_admin_acf_time_in( $value ) {
	if ( null === $value || false === $value || '' === $value ) {
		return '';
	}
	if ( ! is_scalar( $value ) ) {
		return null;
	}
	if ( preg_match( '/^(\d{1,2}):(\d{2})(:\d{2})?$/', (string) $value, $m ) && (int) $m[1] < 24 && (int) $m[2] < 60 ) {
		// A trailing optional group that did not match is ABSENT from $m,
		// not '' — bare $m[3] warns on every seconds-less time.
		return str_pad( $m[1], 2, '0', STR_PAD_LEFT ) . ':' . $m[2] . ( empty( $m[3] ) ? ':00' : $m[3] );
	}
	return null;
}

/**
 * Whether a field's incoming value is exactly what the read served for it.
 *
 * The editor panel sends every ACF field back on any edit, so a field the
 * person never touched arrives as its own read. Writing that read back
 * re-runs it through the field's constraints (a relation entry whose user
 * changed role, a post moved to another type) and its parser, which can
 * change what is stored. Dates are the sharpest case: ACF stores what it was
 * given and reads it through acf_format_date() (a unix timestamp or any
 * strtotime() string shows on its screen, a stored time keeps its seconds),
 * while the readers serve '' for a shape the control cannot show and the
 * minute for a value carrying seconds, so writing the read back would clear
 * the date or zero the seconds. Compared after JSON-level normalisation:
 * scalars as strings, objects by key.
 *
 * @param array $f        Mapped field.
 * @param mixed $incoming Value the client sent.
 * @param mixed $stored   Raw stored value.
 * @return bool
 */
function minn_admin_acf_untouched( $f, $incoming, $stored ) {
	$norm = function ( $v ) use ( &$norm ) {
		if ( is_object( $v ) ) {
			$v = (array) $v;
		}
		if ( is_array( $v ) ) {
			$v = array_map( $norm, $v );
			if ( array_keys( $v ) !== range( 0, count( $v ) - 1 ) ) {
				ksort( $v );
			}
			return $v;
		}
		if ( is_bool( $v ) ) {
			return $v ? '1' : '';
		}
		return null === $v ? '' : (string) $v;
	};
	return $norm( $incoming ) === $norm( minn_admin_acf_value_out( $f, $stored ) );
}

/**
 * Incoming gallery value ([{ id, url }] entries or bare ids) → validated
 * attachment-id list. An empty list clears (ACF stores an empty array).
 *
 * @param mixed $value Incoming value.
 * @return int[]|null Null when an entry is refused (keep the stored value).
 */
function minn_admin_acf_gallery_in( $value ) {
	$ids = array();
	foreach ( (array) $value as $entry ) {
		$raw = is_array( $entry ) || is_object( $entry ) ? ( ( (array) $entry )['id'] ?? 0 ) : $entry;
		// A deleted attachment is dropped, not refused: it is gone either way.
		if ( is_numeric( $raw ) && (int) $raw > 0 && 'attachment' !== get_post_type( (int) $raw ) ) {
			continue;
		}
		$id = minn_admin_acf_image_in( $entry );
		// A refused entry keeps the stored gallery whole (null = skip the
		// write): the panel sends every field back on any edit, and dropping
		// the images this caller may not attach would silently shrink a
		// gallery someone else built.
		if ( null === $id ) {
			return null;
		}
		// '' is an empty slot, not an image.
		if ( '' !== $id ) {
			$ids[] = $id;
		}
	}
	return $ids;
}

/**
 * @return bool
 */
function minn_admin_acf_active() {
	return function_exists( 'acf_get_field_groups' )
		&& function_exists( 'acf_get_fields' )
		&& function_exists( 'get_field' )
		&& function_exists( 'update_field' );
}

/**
 * Field groups that apply to a post (or, for new posts, a post type).
 *
 * acf_get_field_groups applies ACF's own location rules, so block- and
 * options-page-scoped groups never match a post edit screen.
 *
 * @param int    $post_id   Post ID (0 for new).
 * @param string $post_type Post type slug.
 * @return array
 */
function minn_admin_acf_groups_for( $post_id, $post_type ) {
	return acf_get_field_groups( $post_id ? array( 'post_id' => $post_id ) : array( 'post_type' => $post_type ) );
}

/**
 * Whether a duplicate copies one of the original's ACF meta keys that core's
 * meta check refused. ACF writes its values itself and, since 6.8.11, maps
 * add_post_meta on them to do_not_allow so that nobody writes a value for a
 * field ACF doesn't show them; its references (`_name`) are protected meta
 * and always were refused. A key copies when it is where a field ACF shows on
 * the original to this user keeps its value or reference: the fields of the
 * groups shown there, each one and each of its sub fields passing
 * acf/prepare_field, named the way ACF names their storage (clone sub fields
 * under the clone that shows them, repeater and flexible rows by pattern,
 * plus a flexible field's layout meta). Before 6.8.11 core's check lets the
 * values through on its own, and this answers no.
 *
 * @param string $key     Meta key on the original.
 * @param int    $from_id The original post.
 * @return bool
 */
function minn_admin_acf_duplicate_copies( $key, $from_id ) {
	static $cache = array();
	if ( ! is_string( $key ) || '' === $key || ! minn_admin_acf_active() || ! function_exists( '_acf_get_field_storage_sub_fields' ) ) {
		return false;
	}
	$from_id = (int) $from_id;
	$slot    = get_current_user_id() . ':' . $from_id;
	if ( ! isset( $cache[ $slot ] ) ) {
		$names = array(
			'names'    => array(),
			'patterns' => array(),
		);
		$add   = static function ( $field, $top ) use ( &$add, &$names, $from_id ) {
			$name = is_array( $field ) ? (string) ( $field['name'] ?? '' ) : '';
			if ( '' === $name ) {
				return;
			}
			// ACF's screen saves a read-only field's input; a hidden one, or
			// one a site filter couldn't answer for, is left out.
			if ( function_exists( 'acf_prepare_field' ) ) {
				$probe = $field;
				if ( $top && function_exists( 'acf_get_value' ) ) {
					try {
						$probe['value'] = acf_get_value( $from_id, $field );
					} catch ( \Throwable $e ) {
						$probe['value'] = null;
					}
				}
				try {
					if ( ! acf_prepare_field( $probe ) ) {
						return;
					}
				} catch ( \Throwable $e ) {
					return;
				}
			}
			$stored = array( $name );
			if ( 'flexible_content' === ( $field['type'] ?? '' ) ) {
				$stored[] = $name . '_layout_meta';
			}
			foreach ( $stored as $one ) {
				if ( false !== strpos( $one, "\0" ) ) {
					$names['patterns'][] = '/^' . implode( '\d+', array_map( static function ( $part ) {
						return preg_quote( $part, '/' );
					}, explode( "\0", $one ) ) ) . '$/';
				} else {
					$names['names'][ $one ] = true;
				}
			}
			foreach ( (array) _acf_get_field_storage_sub_fields( $field ) as $sub ) {
				$add( $sub, false );
			}
		};
		try {
			foreach ( (array) minn_admin_acf_groups_for( $from_id, get_post_type( $from_id ) ) as $group ) {
				foreach ( (array) acf_get_fields( $group ) as $field ) {
					$add( $field, true );
				}
			}
		} catch ( \Throwable $e ) {
			$names = array(
				'names'    => array(),
				'patterns' => array(),
			);
		}
		$names['patterns'] = array_values( array_unique( $names['patterns'] ) );
		$cache[ $slot ]    = $names;
	}
	$ref  = '_' === $key[0];
	$name = $ref ? substr( $key, 1 ) : $key;
	if ( '' === $name ) {
		return false;
	}
	// A protected `_name` copies only as what ACF keeps there: a field-key
	// reference, or a flexible field's layout meta.
	if ( $ref ) {
		$held = get_post_meta( $from_id, $key, true );
		$meta = '_layout_meta' === substr( $name, -12 ) && is_array( $held );
		if ( ! $meta && ! ( is_string( $held ) && function_exists( 'acf_is_field_key' ) && acf_is_field_key( $held ) ) ) {
			return false;
		}
	}
	if ( isset( $cache[ $slot ]['names'][ $name ] ) ) {
		return true;
	}
	foreach ( $cache[ $slot ]['patterns'] as $pattern ) {
		if ( preg_match( $pattern, $name ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Map one ACF field onto the panel vocabulary, or null if locked.
 *
 * ACF types normalize onto engine types: button_group is a styled radio;
 * checkbox and a select with `multiple` are the same multi-value control
 * (`multicheck`, value = ordered choice-key list). `multiple` on anything
 * else stays locked.
 *
 * @param array $f ACF field array.
 * @return array|null { name, label, type, choices?, min?, max?, anyChoice?, key }
 */
/**
 * Choice labels as plain text. ACF renders its own screens as HTML, so a
 * choice label can carry markup (a dashicon span in front of "Center"); Minn's
 * selects escape what they are given, which would print the tag verbatim.
 * A label that was ONLY markup keeps its stored value as the fallback label.
 *
 * @param array $choices Stored choices.
 * @return array
 */
function minn_admin_acf_plain_choices( $choices ) {
	$out = array();
	foreach ( (array) $choices as $value => $label ) {
		$plain        = trim( wp_strip_all_tags( (string) $label ) );
		$out[ $value ] = '' !== $plain ? $plain : (string) $value;
	}
	return $out;
}

/**
 * ACF's own per-field display gate: the acf/prepare_field filter, which is
 * the documented way to hide a field from some users (return false) or make
 * it read-only. ACF only runs it when rendering its screens, so every field
 * list Minn builds asks it too: 'hide' leaves the field out entirely (not
 * listed, read or written), 'lock' counts it as living in wp-admin, '' is
 * an ordinary field.
 *
 * A hidden field is still COUNTED where a list shows "N fields live in
 * wp-admin": a site filter keyed on is_admin() hides on anything that is not
 * wp-admin, Minn included, and the count is the hint that points there.
 *
 * @param array    $f         ACF field array.
 * @param int|null $object_id Post id or 'options' to load the value from.
 * @return string
 */
function minn_admin_acf_gate( $f, $object_id = null ) {
	if ( ! is_array( $f ) || ! function_exists( 'acf_prepare_field' ) ) {
		return '';
	}
	// ACF hands its filter a loaded field; a rule that locks a field once it
	// holds a value needs to see that value.
	// (acf_validate_field() always sets 'value' => null, so null means
	// "not loaded"; ACF's value store makes the repeat load cheap.)
	if ( null !== $object_id && ! isset( $f['value'] ) && function_exists( 'acf_get_value' ) ) {
		try {
			$f['value'] = acf_get_value( $object_id, $f );
		} catch ( \Throwable $e ) {
			$f['value'] = null;
		}
	}
	// Site filters are written for ACF's screen; one that assumes wp-admin
	// (get_current_screen() and friends) must not take Minn down with it.
	// A filter that cannot answer keeps the field in wp-admin.
	try {
		$p = acf_prepare_field( $f );
	} catch ( \Throwable $e ) {
		return 'lock';
	}
	if ( ! $p ) {
		return 'hide';
	}
	if ( ! empty( $p['readonly'] ) || ! empty( $p['disabled'] ) ) {
		return 'lock';
	}
	return '';
}

function minn_admin_acf_map_field( $f ) {
	if ( empty( $f['name'] ) || empty( $f['type'] ) ) {
		return null;
	}
	if ( ! in_array( $f['type'], MINN_ADMIN_ACF_SIMPLE_TYPES, true ) ) {
		return null;
	}
	$type = $f['type'];
	if ( 'button_group' === $type ) {
		$type = 'radio';
	} elseif ( 'checkbox' === $type || ( 'select' === $type && ! empty( $f['multiple'] ) ) ) {
		$type = 'multicheck';
	} elseif ( 'date_picker' === $type ) {
		$type = 'date';
	} elseif ( 'date_time_picker' === $type ) {
		$type = 'datetime';
	} elseif ( 'time_picker' === $type ) {
		$type = 'time';
	} elseif ( in_array( $type, array( 'post_object', 'page_link', 'user' ), true ) ) {
		$type = ! empty( $f['multiple'] ) ? 'relation' : 'suggest';
	} elseif ( 'relationship' === $type ) {
		$type = 'relation'; // always an ordered multi
	} elseif ( 'taxonomy' === $type ) {
		// The field_type setting decides single vs multi, not `multiple`.
		$type = in_array( $f['field_type'] ?? '', array( 'checkbox', 'multi_select' ), true ) ? 'relation' : 'suggest';
	}
	if ( ! empty( $f['multiple'] ) && ! in_array( $type, array( 'multicheck', 'relation' ), true ) ) {
		return null;
	}
	$out = array(
		'name'      => $f['name'],
		'label'     => $f['label'],
		'type'      => $type,
		'choices'   => ! empty( $f['choices'] ) ? minn_admin_acf_plain_choices( $f['choices'] ) : null,
		'min'       => isset( $f['min'] ) && '' !== $f['min'] ? $f['min'] : null,
		'max'       => isset( $f['max'] ) && '' !== $f['max'] ? $f['max'] : null,
		'anyChoice' => ! empty( $f['allow_custom'] ) ? true : null,
		'help'      => ! empty( $f['instructions'] ) ? trim( html_entity_decode( wp_strip_all_tags( (string) $f['instructions'] ), ENT_QUOTES ) ) : null,
		'key'       => $f['key'],
	);
	if ( in_array( $type, array( 'suggest', 'relation' ), true ) ) {
		// The route carries a per-field, per-user signature. Mapping a field is
		// the moment Minn has already decided this caller may be SERVED it (a
		// post they can edit, a post type they can author, an options page
		// their capability opened), so signing here is what makes the picker
		// reachable exactly where the field is — the same binding ACF's own
		// ajax gets from its per-field nonce. Without it the route's only gate
		// is `edit_posts`, and any field key on the site answers to any
		// contributor.
		$out['route'] = 'minn-admin/v1/acf/relation?field=' . rawurlencode( $f['key'] )
			. '&sig=' . rawurlencode( minn_admin_acf_relation_sig( $f['key'] ) );
	}
	return $out;
}

/**
 * Signature proving this user was served this relational field.
 *
 * Nonces are user-bound, so a signature minted for one caller is worthless to
 * another; it expires like any other, which is why the route answers an
 * exhausted one with "reload the screen" rather than a bare 403.
 *
 * @param string $key ACF field key.
 * @return string
 */
function minn_admin_acf_relation_sig( $key ) {
	return wp_create_nonce( 'minn_acf_relation_' . $key );
}

/**
 * The object kind behind a relational ACF field: post, term or user.
 *
 * @param array $acf_field Raw ACF field array.
 * @return string 'post' | 'term' | 'user' | ''
 */
function minn_admin_acf_relation_kind( $acf_field ) {
	$t = is_array( $acf_field ) ? ( $acf_field['type'] ?? '' ) : '';
	if ( in_array( $t, array( 'post_object', 'relationship', 'page_link' ), true ) ) {
		return 'post';
	}
	if ( 'taxonomy' === $t ) {
		return 'term';
	}
	if ( 'user' === $t ) {
		return 'user';
	}
	return '';
}

/**
 * May the current user be shown this account through a relational field?
 *
 * Mirrors the picker's own rule: browsing a directory IS `list_users`, and
 * without it the line core draws for author queries is accounts the site
 * already attributes publicly. Your own account is always yours to see.
 *
 * @param WP_User $u User.
 * @return bool
 */
function minn_admin_acf_may_see_user( $u ) {
	if ( ! $u instanceof WP_User ) {
		return false;
	}
	if ( (int) $u->ID === get_current_user_id() ) {
		return true;
	}
	// On a network wp_users is shared by every site, while list_users is a
	// per-site capability every subsite administrator holds. It lists THIS
	// site's members, the same set core's users endpoint and ACF's own user
	// lookup answer for; anyone else on the network falls through to the
	// attribution rule unless the caller administers the network's users.
	$member = ! is_multisite() || is_user_member_of_blog( $u->ID ) || current_user_can( 'manage_network_users' );
	if ( $member && current_user_can( 'list_users' ) ) {
		return true;
	}
	return (bool) count_user_posts( $u->ID );
}

/**
 * May a relational post field name this post at all, by ACF's own reading?
 *
 * ACF resolves a stored id only through acf_get_posts(): the field's post
 * types, or, when it names none, acf_get_post_types(), which leaves out
 * core's internal types (user_request, whose title is a privacy requester's
 * email address, customize_changeset, oembed_cache...), and post_status
 * 'any', which leaves out the statuses kept out of search (trash,
 * auto-draft, the request-* states). A stored id outside that reads as
 * nothing on ACF's screen, so it is neither offered nor resolved here.
 *
 * @param WP_Post    $p   Post.
 * @param array|null $acf Raw ACF field array.
 * @return bool
 */
function minn_admin_acf_post_in_field( $p, $acf ) {
	$status = get_post_status_object( $p->post_status );
	if ( $status && ! empty( $status->exclude_from_search ) ) {
		return false;
	}
	$types = is_array( $acf ) && ! empty( $acf['post_type'] ) ? (array) $acf['post_type'] : ( function_exists( 'acf_get_post_types' ) ? acf_get_post_types() : array() );
	return in_array( $p->post_type, $types, true );
}

/**
 * The taxonomy a relational term field names (ACF's default is category).
 *
 * @param array|null $acf Raw ACF field array.
 * @return string
 */
function minn_admin_acf_field_taxonomy( $acf ) {
	return is_array( $acf ) && ! empty( $acf['taxonomy'] ) && is_string( $acf['taxonomy'] ) ? $acf['taxonomy'] : 'category';
}

/**
 * One stored relational id → the picker's { value, label } row, or null when
 * the object is gone or withheld from this field or this user. Non-published
 * posts carry their status in the label.
 *
 * @param string     $kind post | term | user.
 * @param mixed      $id   Stored id.
 * @param array|null $acf  Raw ACF field array: the post types and taxonomy
 *                         an id must belong to.
 * @return array|null
 */
function minn_admin_acf_relation_entry( $kind, $id, $acf = null ) {
	if ( 'post' === $kind ) {
		$p = get_post( (int) $id );
		if ( ! $p || in_array( $p->post_status, array( 'trash', 'auto-draft' ), true ) ) {
			return null;
		}
		if ( ! minn_admin_acf_post_in_field( $p, $acf ) ) {
			return null;
		}
		// The picker withholds other people's unpublished posts and applies a
		// per-row read check; reading a stored id back skipped both, so an id
		// written by hand answered with a title the picker would not have
		// offered — and the label names the status, so it reported the
		// existence of a draft as well as its title. Same boundary on the way
		// out as on the way in.
		if ( ! current_user_can( 'read_post', $p->ID ) ) {
			return null;
		}
		$label = '' !== $p->post_title ? $p->post_title : '#' . $p->ID;
		if ( 'publish' !== $p->post_status ) {
			$status = get_post_status_object( $p->post_status );
			$label .= ' (' . ( $status ? $status->label : $p->post_status ) . ')';
		}
		return array( 'value' => (string) $p->ID, 'label' => $label );
	}
	if ( 'term' === $kind ) {
		// Within the field's own taxonomy, as ACF resolves it: an id from
		// another taxonomy (a menu, a private classification) shows nothing.
		$t = get_term( (int) $id, minn_admin_acf_field_taxonomy( $acf ) );
		return ( $t instanceof WP_Term ) ? array( 'value' => (string) $t->term_id, 'label' => $t->name ) : null;
	}
	if ( 'user' === $kind ) {
		$u = get_userdata( (int) $id );
		// Same rule the picker applies when it lists accounts.
		if ( ! $u || ! minn_admin_acf_may_see_user( $u ) ) {
			return null;
		}
		return array( 'value' => (string) $u->ID, 'label' => $u->display_name ? $u->display_name : $u->user_login );
	}
	return null;
}

/**
 * Stored single relational value → { value, label } or ''. page_link archive
 * URLs (non-numeric strings) pass through with the URL as their own label.
 *
 * @param string $key Field key.
 * @param mixed  $val Raw stored value.
 * @return array|string
 */
function minn_admin_acf_suggest_out( $key, $val ) {
	if ( is_array( $val ) ) {
		$val = reset( $val ); // defensive: a single field holding an array
	}
	if ( null === $val || false === $val || '' === $val ) {
		return '';
	}
	$acf  = acf_get_field( $key );
	$kind = minn_admin_acf_relation_kind( $acf );
	if ( 'post' === $kind && ! is_numeric( $val ) ) {
		return array( 'value' => (string) $val, 'label' => (string) $val );
	}
	$entry = minn_admin_acf_relation_entry( $kind, $val, $acf );
	return $entry ? $entry : '';
}

/**
 * Stored relational list → ordered [{ value, label }] rows.
 *
 * @param string $key Field key.
 * @param mixed  $val Raw stored value.
 * @return array[]
 */
function minn_admin_acf_relation_list_out( $key, $val ) {
	$acf  = acf_get_field( $key );
	$kind = minn_admin_acf_relation_kind( $acf );
	$out  = array();
	foreach ( (array) $val as $id ) {
		if ( ! is_scalar( $id ) || '' === $id ) {
			continue;
		}
		if ( 'post' === $kind && ! is_numeric( $id ) ) {
			$out[] = array( 'value' => (string) $id, 'label' => (string) $id );
			continue;
		}
		$entry = minn_admin_acf_relation_entry( $kind, $id, $acf );
		if ( $entry ) {
			$out[] = $entry;
		}
	}
	return $out;
}

/**
 * Validate one incoming relational value against the field's own
 * constraints. Returns the storable id, '' to clear, or null when invalid
 * (the caller skips the write, never clobbering the stored value).
 *
 * @param array $acf   Raw ACF field array.
 * @param mixed $value { value, label }, a bare id, or empty.
 * @return string|int|null
 */
function minn_admin_acf_relation_id_in( $acf, $value ) {
	if ( is_array( $value ) || is_object( $value ) ) {
		$value = (array) $value;
		$value = isset( $value['value'] ) ? $value['value'] : null;
	}
	if ( null === $value || false === $value || '' === $value ) {
		return '';
	}
	if ( ! is_scalar( $value ) ) {
		return null;
	}
	$kind = minn_admin_acf_relation_kind( $acf );
	if ( 'post' === $kind ) {
		// page_link archives are stored as URL strings by ACF itself; pass
		// an untouched one back through so a whole-panel save can't drop it.
		if ( ! is_numeric( $value ) ) {
			$value = (string) $value;
			return ( 'page_link' === $acf['type'] && $value === esc_url_raw( $value ) && 0 === strpos( $value, 'http' ) ) ? $value : null;
		}
		$p = get_post( (int) $value );
		if ( ! $p || in_array( $p->post_status, array( 'trash', 'auto-draft' ), true ) ) {
			return null;
		}
		if ( ! minn_admin_acf_post_in_field( $p, $acf ) ) {
			return null;
		}
		// Refuse an id the caller could not have been offered, so a hand-written
		// one is never stored and cannot be read back later by someone who may
		// see it. The read path applies the same check.
		if ( ! current_user_can( 'read_post', $p->ID ) ) {
			return null;
		}
		return (string) $p->ID;
	}
	if ( 'term' === $kind ) {
		if ( ! is_numeric( $value ) ) {
			return null;
		}
		$t = get_term( (int) $value, minn_admin_acf_field_taxonomy( $acf ) );
		if ( ! $t instanceof WP_Term ) {
			return null;
		}
		return (int) $t->term_id; // ACF's own taxonomy save stores ints
	}
	if ( 'user' === $kind ) {
		if ( ! is_numeric( $value ) ) {
			return null;
		}
		$u = get_userdata( (int) $value );
		// Same boundary as the picker and the read path: an account the caller
		// could not have been offered is not storable by hand either.
		if ( ! $u || ! minn_admin_acf_may_see_user( $u ) ) {
			return null;
		}
		if ( ! empty( $acf['role'] ) && ! array_intersect( (array) $acf['role'], (array) $u->roles ) ) {
			return null;
		}
		return (string) $u->ID;
	}
	return null;
}

/**
 * Incoming single relational value → stored id ('' clears, null = invalid).
 *
 * @param string $key   Field key.
 * @param mixed  $value Incoming value.
 * @return string|int|null
 */
function minn_admin_acf_suggest_in( $key, $value ) {
	$acf = acf_get_field( $key );
	return $acf ? minn_admin_acf_relation_id_in( $acf, $value ) : null;
}

/**
 * Incoming relational list → ordered stored-id list; invalid entries drop,
 * an empty list clears.
 *
 * @param string $key   Field key.
 * @param mixed  $value Incoming value.
 * @return array
 */
function minn_admin_acf_relation_in( $key, $value ) {
	$acf = acf_get_field( $key );
	$out = array();
	if ( ! $acf ) {
		return $out;
	}
	foreach ( (array) $value as $entry ) {
		$id = minn_admin_acf_relation_id_in( $acf, $entry );
		if ( null !== $id && '' !== $id && ! in_array( $id, $out, true ) ) {
			$out[] = $id;
		}
	}
	return $out;
}

/**
 * Flatten one repeating unit's sub-fields (a repeater's `sub_fields`, or one
 * flexible-content layout's) onto the row dialect's sub vocabulary.
 *
 * Subs share the field map — everything simple except wysiwyg (the row cards
 * have no rich-text seat) and the relational pickers (no arming in the rows
 * dialect yet). A GROUP sub is a namespace, not a control: its subs flatten
 * into the row as prefixed columns ("Hover · Bg"), stored nested exactly where
 * ACF keeps them (gpath = the group-key chain the read/write descend).
 * Recursion is depth-capped, matching the options flatten.
 *
 * @param array $sub_fields ACF sub-field list.
 * @return array { subs: array, locked: int }
 */
/**
 * Is a conditional rule's field key one of these keys?
 *
 * ACF composes clone-derived keys (field_CLONE_field_ORIG) at load time but
 * leaves conditional logic pointing at the ORIGINAL key, resolving the two by
 * suffix at render time. Comparing the strings outright would read every rule
 * inside a cloned group as pointing somewhere else.
 *
 * @param string $key  Rule field key.
 * @param array  $keys Key => true map to test against.
 * @return bool
 */
function minn_admin_acf_key_in( $key, $keys ) {
	if ( '' === $key ) {
		return false;
	}
	if ( isset( $keys[ $key ] ) ) {
		return true;
	}
	foreach ( $keys as $k => $unused ) {
		$len = strlen( $key ) + 1;
		if ( strlen( $k ) > $len && substr( $k, -$len ) === '_' . $key ) {
			return true;
		}
		$len = strlen( $k ) + 1;
		if ( strlen( $key ) > $len && substr( $key, -$len ) === '_' . $k ) {
			return true;
		}
	}
	return false;
}

/**
 * A taxonomy sub-field as a plain choice control, for repeater rows (which
 * hold no async pickers). A short term list, such as a theatre's performance
 * times, reads better as a select (or switches, for a multi field) than a
 * search box anyway. Only where the stored value is the term ids alone: a
 * field that also saves or loads the post's own terms stays locked, and so
 * does a taxonomy too long to list. The terms are listed to whoever the
 * field is served to, as ACF's own field lists them: an id in the row
 * assigns nothing, so the taxonomy's assign_terms has no say here.
 *
 * @param array $m   The field as map_field() mapped it (suggest or relation).
 * @param array $sub The ACF sub-field.
 * @return array|null The select / multicheck mapping, or null.
 */
function minn_admin_acf_term_choice_field( $m, $sub ) {
	$tax = isset( $sub['taxonomy'] ) && is_string( $sub['taxonomy'] ) ? $sub['taxonomy'] : '';
	$obj = '' !== $tax ? get_taxonomy( $tax ) : null;
	if ( ! $obj || ! empty( $sub['save_terms'] ) || ! empty( $sub['load_terms'] ) ) {
		return null;
	}
	$terms = get_terms( array(
		'taxonomy'   => $tax,
		'hide_empty' => false,
		'number'     => 101,
	) );
	// No terms means no list to check a value against: the sub stays locked.
	if ( ! is_array( $terms ) || ! $terms || count( $terms ) > 100 ) {
		return null;
	}
	$choices = array();
	$options = array();
	foreach ( $terms as $t ) {
		if ( ! $t instanceof WP_Term ) {
			continue;
		}
		$label                           = trim( html_entity_decode( wp_strip_all_tags( (string) $t->name ), ENT_QUOTES ) );
		$label                           = '' !== $label ? $label : (string) $t->term_id;
		$choices[ (string) $t->term_id ] = $label;
		$options[]                       = array( (string) $t->term_id, $label );
	}
	if ( ! $choices ) {
		return null;
	}
	$m['type']      = 'relation' === $m['type'] ? 'multicheck' : 'select';
	$m['choices']   = $choices;
	// The ordered list rides beside the map: a browser orders an object's
	// numeric keys by number, which would list the terms by id.
	$m['options']   = $options;
	$m['anyChoice'] = null;
	$m['termTax']   = $tax;
	unset( $m['route'] );
	return $m;
}

function minn_admin_acf_flatten_subs( $sub_fields, $depth = 0 ) {
	$subs   = array();
	$locked = 0;
	// Every key inside this unit, so a sub's conditional logic can be told
	// apart: rules over SIBLINGS vary per row (rendered unconditionally for
	// now, values always preserved), rules over anything else can never be
	// satisfied in here — ACF's own screen leaves those hidden, so counting
	// them as "living in wp-admin" would point at a field nobody can see.
	$own  = array();
	$keys = function ( $list ) use ( &$keys, &$own ) {
		foreach ( (array) $list as $f ) {
			if ( ! empty( $f['key'] ) ) {
				$own[ $f['key'] ] = true;
			}
			if ( 'group' === ( $f['type'] ?? '' ) && ! empty( $f['sub_fields'] ) ) {
				$keys( $f['sub_fields'] );
			}
		}
	};
	$keys( $sub_fields );
	$push = function ( $sub, $label_prefix, $name_prefix, $gpath ) use ( &$push, &$subs, &$locked, &$own, $depth ) {
		if ( in_array( $sub['type'] ?? '', MINN_ADMIN_ACF_CHROME_TYPES, true ) ) {
			return;
		}
		if ( '' !== minn_admin_acf_gate( $sub ) ) {
			$locked++;
			return;
		}
		$cond = ! empty( $sub['conditional_logic'] ) && is_array( $sub['conditional_logic'] ) ? $sub['conditional_logic'] : null;
		if ( $cond ) {
			$foreign = true;
			foreach ( $cond as $rules ) {
				foreach ( (array) $rules as $rule ) {
					if ( minn_admin_acf_key_in( $rule['field'] ?? '', $own ) ) {
						$foreign = false;
					}
				}
			}
			// A controller that is not in the row answers as no value, exactly
			// as it does on ACF's screen, where the field simply never shows.
			if ( $foreign && ! minn_admin_acf_eval_cond( $cond, '__return_null' ) ) {
				return;
			}
		}
		if ( 'group' === ( $sub['type'] ?? '' ) && ! empty( $sub['sub_fields'] ) && count( $gpath ) < 3 ) {
			// An unlabelled group namespaces nothing a reader can see, so it
			// contributes no prefix (a bare "· Height" reads as a bug).
			$glabel = trim( wp_strip_all_tags( (string) ( $sub['label'] ?? '' ) ) );
			foreach ( (array) $sub['sub_fields'] as $s2 ) {
				$push(
					$s2,
					$label_prefix . ( '' !== $glabel ? $glabel . ' · ' : '' ),
					$name_prefix . $sub['name'] . '_',
					array_merge( $gpath, array( $sub['key'] ) )
				);
			}
			return;
		}
		// A repeater inside a row (a section's list of tiles, a column's
		// questions) edits as its own row cards, two levels down at most.
		// Its rows merge against the stored ones like any repeater's.
		if ( 'repeater' === ( $sub['type'] ?? '' ) ) {
			// Its count is not checked inside a row, so one ACF holds to a minimum,
			// a maximum or required stays locked.
			$bounded = ! empty( $sub['min'] ) || ! empty( $sub['max'] ) || ! empty( $sub['required'] );
			$inner   = ! $bounded && $depth < 2 && ! empty( $sub['name'] ) && ! empty( $sub['key'] )
				? minn_admin_acf_flatten_subs( $sub['sub_fields'] ?? array(), $depth + 1 )
				: array( 'subs' => array() );
			if ( ! $inner['subs'] ) {
				$locked++;
				return;
			}
			$subs[] = array(
				'name'      => $name_prefix . $sub['name'],
				'label'     => $label_prefix . $sub['label'],
				'type'      => 'rows',
				'choices'   => null,
				'anyChoice' => null,
				'subfields' => minn_admin_acf_client_subs( $inner['subs'] ),
				'subLocked' => $inner['locked'],
				'key'       => $sub['key'],
				'gpath'     => $gpath ? $gpath : null,
				'subs'      => $inner['subs'],
				'_acf'      => $sub,
			);
			return;
		}
		$m = minn_admin_acf_map_field( $sub );
		if ( $m && 'taxonomy' === ( $sub['type'] ?? '' ) ) {
			$m = minn_admin_acf_term_choice_field( $m, $sub );
		}
		if ( ! $m || in_array( $m['type'], array( 'suggest', 'relation' ), true ) ) {
			$locked++;
			return;
		}
		$one = array(
			'name'      => $name_prefix . $m['name'],
			'label'     => $label_prefix . $m['label'],
			'type'      => $m['type'],
			'choices'   => $m['choices'],
			'anyChoice' => $m['anyChoice'],
			'key'       => $m['key'],
			'gpath'     => $gpath ? $gpath : null,
		);
		if ( ! empty( $m['termTax'] ) ) {
			$one['termTax'] = $m['termTax'];
			$one['options'] = $m['options'];
		}
		// What a row added on ACF's screen starts with, in the control's
		// shape, for the client to seed a new row with. An unticked toggle
		// is the client's own seed already.
		$default = minn_admin_acf_default_of( $sub );
		if ( null !== $default && ( 'true_false' !== $m['type'] || ! empty( $default ) ) ) {
			$one['default'] = minn_admin_acf_value_out( $m, $default );
		}
		$subs[] = $one;
	};
	foreach ( (array) $sub_fields as $sub ) {
		$push( $sub, '', '', array() );
	}
	return array(
		'subs'   => $subs,
		'locked' => $locked,
	);
}

/**
 * Strip a flattened sub list down to the client shape (the form keys
 * sub-inputs by name; key and gpath are the write path's business).
 *
 * @param array $subs Flattened subs.
 * @return array
 */
function minn_admin_acf_client_subs( $subs ) {
	return array_map( function ( $s ) {
		unset( $s['key'], $s['gpath'], $s['termTax'], $s['subs'], $s['_acf'] );
		return $s;
	}, $subs );
}

/**
 * Map an ACF repeater (Pro) onto the panel's `rows` control, or null when no
 * sub-field is editable. One level deep: sub-fields from the simple set edit
 * in rows — including image (media picker) and gallery (images editor) since
 * the row cards learned those controls; nested-repeater and other complex
 * subs count as locked per row, and their stored values are PRESERVED by the
 * write path's row merge (an edit overlays only the mapped subs onto the
 * original row).
 *
 * `_acf` is the resolved ACF field array, as on map_flex(): internal, stripped
 * before the payload ships.
 *
 * @param array $f ACF repeater field array.
 * @return array|null { name, label, type: 'rows', subfields, subLocked, key, subs, _acf }
 */
function minn_admin_acf_map_repeater( $f ) {
	if ( empty( $f['name'] ) || empty( $f['key'] ) ) {
		return null;
	}
	$flat = minn_admin_acf_flatten_subs( $f['sub_fields'] ?? array() );
	if ( ! $flat['subs'] ) {
		return null;
	}
	return array(
		'name'      => $f['name'],
		'label'     => $f['label'],
		'type'      => 'rows',
		'subfields' => minn_admin_acf_client_subs( $flat['subs'] ),
		'subLocked' => $flat['locked'],
		'key'       => $f['key'],
		'subs'      => $flat['subs'],
		'_acf'      => $f,
	);
}

/**
 * Map an ACF flexible-content field (Pro) onto the `flex` control — a rows
 * control whose every row picks its schema by layout.
 *
 * Every declared layout is listed, including one with no mappable sub at all:
 * a stored section of that layout must still render (as an inert card naming
 * what lives in wp-admin) rather than silently disappear from a page's
 * content. Layout SCHEMAS stay ACF's business; Minn edits sections.
 *
 * `_acf` is the resolved ACF field array. Clone-derived fields carry composed
 * keys (field_CLONE_field_ORIG) that `acf_get_field()` cannot resolve, so the
 * key-based readers answer null for them — the raw read/write helpers fall
 * back to this array. It is internal: strip it before the payload ships.
 *
 * @param array $f ACF flexible-content field array.
 * @return array|null { name, label, type: 'flex', key, layouts, layoutSubs, _acf }
 */
function minn_admin_acf_map_flex( $f ) {
	if ( empty( $f['name'] ) || empty( $f['key'] ) || empty( $f['layouts'] ) ) {
		return null;
	}
	$layouts = array();
	$subs    = array();
	foreach ( (array) $f['layouts'] as $lay ) {
		$name = isset( $lay['name'] ) ? (string) $lay['name'] : '';
		if ( '' === $name || isset( $layouts[ $name ] ) ) {
			continue;
		}
		$flat             = minn_admin_acf_flatten_subs( $lay['sub_fields'] ?? array() );
		$label            = trim( wp_strip_all_tags( (string) ( $lay['label'] ?? '' ) ) );
		$layouts[ $name ] = array(
			'label'     => '' !== $label ? $label : $name,
			'subfields' => minn_admin_acf_client_subs( $flat['subs'] ),
			'subLocked' => $flat['locked'],
		);
		$subs[ $name ]    = $flat['subs'];
	}
	if ( ! $layouts ) {
		return null;
	}
	return array(
		'name'       => $f['name'],
		'label'      => $f['label'],
		'type'       => 'flex',
		'key'        => $f['key'],
		'layouts'    => $layouts,
		'layoutSubs' => $subs,
		'_acf'       => $f,
	);
}

/**
 * Raw stored value for a mapped field, through ACF's own reader.
 *
 * @param array      $field   Mapped field (may carry `_acf`).
 * @param int|string $post_id Post id or options id.
 * @return mixed
 */
function minn_admin_acf_raw_value( $field, $post_id ) {
	if ( ! empty( $field['_acf'] ) && ! acf_get_field( $field['key'] ) ) {
		return acf_get_value( acf_get_valid_post_id( $post_id ), $field['_acf'] );
	}
	return get_field( $field['key'], $post_id, false );
}

/**
 * Write a mapped field's stored value through ACF's own setter.
 *
 * @param array      $field   Mapped field (may carry `_acf`).
 * @param mixed      $value   Stored-shape value.
 * @param int|string $post_id Post id or options id.
 */
function minn_admin_acf_raw_update( $field, $value, $post_id ) {
	// Slashed: ACF's own form hands its setters the slashed $_POST, and the
	// stores underneath unslash once (update_metadata() for post meta,
	// wp_unslash() for options), down through every repeater row and group
	// sub. The panel resends every field on any edit, so an unslashed value
	// would lose a level of backslashes from every untouched field per save.
	$value = wp_slash( $value );
	$local = ! empty( $field['_acf'] ) && ! acf_get_field( $field['key'] );
	// What a person sends is saved the way ACF saves its own form and REST
	// API (6.8.11+): inside its submitted-values wrapper, so a relationship
	// keeps only the posts ACF lets this user pick (stored ones stay) and a
	// bidirectional field adds a back-reference only to an item this user may
	// edit. update_field() is ACF's call for values code writes, unchecked.
	if ( function_exists( '_acf_save_submitted_values' ) ) {
		$pid = acf_get_valid_post_id( $post_id );
		$acf = $local ? $field['_acf'] : acf_maybe_get_field( $field['key'], $pid, false );
		if ( $acf ) {
			_acf_save_submitted_values( static function () use ( $value, $pid, $acf ) {
				return acf_update_value( $value, $pid, $acf );
			} );
			return;
		}
	}
	if ( $local ) {
		acf_update_value( $value, acf_get_valid_post_id( $post_id ), $field['_acf'] );
		return;
	}
	update_field( $field['key'], $value, $post_id );
}

/**
 * Strip a mapped field's internals before it ships to the client.
 *
 * @param array $f Mapped field.
 * @return array
 */
function minn_admin_acf_public_field( $f ) {
	unset( $f['subs'], $f['layoutSubs'], $f['_acf'] );
	return $f;
}

/**
 * Evaluate ACF conditional logic (OR groups of AND rules) against values
 * from $get_value( field_key ). Mirrors acfCondShow in app.js — the two
 * must stay in sync.
 *
 * @param mixed    $logic     The field's conditional_logic setting.
 * @param callable $get_value Field key => current value.
 * @return bool Show the field.
 */
function minn_admin_acf_eval_cond( $logic, $get_value ) {
	if ( empty( $logic ) || ! is_array( $logic ) ) {
		return true;
	}
	foreach ( $logic as $group ) {
		if ( ! is_array( $group ) || ! $group ) {
			continue;
		}
		$ok = true;
		foreach ( $group as $rule ) {
			if ( ! is_array( $rule ) || ! minn_admin_acf_eval_rule( $rule, $get_value ) ) {
				$ok = false;
				break;
			}
		}
		if ( $ok ) {
			return true;
		}
	}
	return false;
}

/**
 * One conditional rule. Unknown operators answer true (never hide a field
 * over a rule Minn does not model).
 *
 * @param array    $rule      { field, operator, value }.
 * @param callable $get_value Field key => current value.
 * @return bool
 */
function minn_admin_acf_eval_rule( $rule, $get_value ) {
	$op  = isset( $rule['operator'] ) ? (string) $rule['operator'] : '==';
	$val = isset( $rule['value'] ) ? (string) $rule['value'] : '';
	$cur = call_user_func( $get_value, isset( $rule['field'] ) ? (string) $rule['field'] : '' );
	// An unchecked toggle (0/'0'), '', null and an empty list all read as
	// "no value" — ACF's own condition semantics for ==empty / !=empty.
	$has  = is_array( $cur ) ? count( $cur ) > 0 : ! ( null === $cur || false === $cur || '' === $cur || '0' === (string) $cur );
	$curS = ( true === $cur ) ? '1' : ( ( false === $cur || null === $cur ) ? '0' : ( is_scalar( $cur ) ? (string) $cur : '' ) );
	$list = is_array( $cur ) ? array_map( 'strval', array_filter( $cur, 'is_scalar' ) ) : null;
	switch ( $op ) {
		case '==empty':
			return ! $has;
		case '!=empty':
			return $has;
		case '==':
			return null !== $list ? in_array( $val, $list, true ) : $curS === $val;
		case '!=':
			return null !== $list ? ! in_array( $val, $list, true ) : $curS !== $val;
		case '==contains':
			return null !== $list ? in_array( $val, $list, true ) : ( '' !== $val && false !== strpos( $curS, $val ) );
		case '==pattern':
			return (bool) @preg_match( '/' . str_replace( '/', '\/', $val ) . '/', $curS );
		case '>':
			return is_numeric( $curS ) && is_numeric( $val ) && (float) $curS > (float) $val;
		case '<':
			return is_numeric( $curS ) && is_numeric( $val ) && (float) $curS < (float) $val;
	}
	return true;
}

/**
 * One mapped field's stored value → the engine value shape. Shared by the
 * panel read path, repeater rows, and the options engine — the per-type
 * vocabulary lives HERE, once.
 *
 * @param array $f Mapped field ({ type, key, choices… }).
 * @param mixed $v Raw stored value.
 * @return mixed
 */
function minn_admin_acf_value_out( $f, $v ) {
	switch ( $f['type'] ) {
		case 'rows':
			return minn_admin_acf_rows_out( $f, $v );
		case 'true_false':
			return ! empty( $v );
		case 'image':
			return minn_admin_acf_image_out( $v );
		case 'file':
			return minn_admin_acf_file_out( $v );
		case 'gallery':
			return minn_admin_acf_gallery_out( $v );
		case 'link':
			return minn_admin_acf_link_out( $v );
		case 'multicheck':
			return minn_admin_acf_choices_out( $v );
		case 'date':
			return minn_admin_acf_date_out( $v );
		case 'datetime':
			return minn_admin_acf_datetime_out( $v );
		case 'time':
			return minn_admin_acf_time_out( $v );
		case 'suggest':
			return minn_admin_acf_suggest_out( $f['key'], $v );
		case 'relation':
			return minn_admin_acf_relation_list_out( $f['key'], $v );
	}
	if ( is_array( $v ) ) {
		return ''; // never leak structure through a scalar field
	}
	return null === $v ? '' : $v;
}

/**
 * One mapped field's incoming value → ACF's stored shape. Null means
 * invalid — callers skip the write so bad input never clobbers a stored
 * value. The kses trust boundary for wysiwyg lives here.
 *
 * @param array  $f     Mapped field.
 * @param mixed  $value Incoming value.
 * @param string $scope Where the value is headed: 'post' (post meta, the
 *                      caller's own post) or 'options' (site-global).
 * @return mixed|null
 */
function minn_admin_acf_value_in( $f, $value, $scope = 'post' ) {
	// A term id picked from a row's term select: one of the terms offered,
	// or nothing. (A multi term field rides multicheck, whose choices are
	// already its allowlist.)
	if ( ! empty( $f['termTax'] ) && 'select' === $f['type'] ) {
		if ( null === $value || false === $value || '' === $value ) {
			return '';
		}
		$id = is_scalar( $value ) ? (string) $value : '';
		return isset( $f['choices'][ $id ] ) ? (int) $id : null;
	}
	switch ( $f['type'] ) {
		case 'true_false':
			// The settings tier's reading of on/off, so "off" is off here too.
			return Minn_Admin_Kernel_Settings::on( $value ) ? 1 : 0;
		case 'image':
		case 'file':
			return minn_admin_acf_image_in( $value );
		case 'gallery':
			return minn_admin_acf_gallery_in( $value );
		case 'link':
			return minn_admin_acf_link_in( $value );
		case 'multicheck':
			return minn_admin_acf_choices_in( $value, $f, $scope );
		case 'date':
			return minn_admin_acf_date_in( $value );
		case 'datetime':
			return minn_admin_acf_datetime_in( $value );
		case 'time':
			return minn_admin_acf_time_in( $value );
		case 'suggest':
			return minn_admin_acf_suggest_in( $f['key'], $value );
		case 'relation':
			return minn_admin_acf_relation_in( $f['key'], $value );
		case 'wysiwyg':
			$value = is_scalar( $value ) ? (string) $value : '';
			return minn_admin_acf_trusts_markup() ? $value : wp_kses_post( $value );
		case 'url':
			// A url field's whole purpose is to be printed into an href, and
			// the link field next door already refuses these schemes.
			$value = is_scalar( $value ) ? trim( (string) $value ) : '';
			return minn_admin_acf_url_clean( $value );
	}
	if ( null === $value || false === $value ) {
		return ''; // clearing stores '' — ACF's own form save does the same
	}
	if ( is_string( $value ) && ! minn_admin_acf_trusts_markup() ) {
		// ACF's own metabox save and its REST field both run
		// wp_kses_post_deep over the whole payload for anyone without
		// unfiltered_html, on the post scope as much as the options scope:
		// the_field() does not escape, and a text field lands on the page
		// as markup wherever a theme prints it. Same rule here, every type.
		return wp_kses_post( $value );
	}
	return is_scalar( $value ) ? $value : null;
}

/**
 * Stored repeater rows → the rows control's [{ __idx, values }] list.
 * __idx is the row's position in the stored data, the write merge's anchor;
 * raw rows key by subfield KEY, the client speaks names.
 *
 * @param array $field Mapped repeater (map_repeater output incl. subs).
 * @param mixed $val   Raw stored rows.
 * @return array
 */
function minn_admin_acf_rows_out( $field, $val ) {
	$rows = array();
	foreach ( array_values( is_array( $val ) ? $val : array() ) as $i => $raw_row ) {
		$rows[] = array(
			'__idx'  => $i,
			'values' => (object) minn_admin_acf_row_values_out( $field['subs'], $raw_row ),
		);
	}
	return $rows;
}

/**
 * One stored row → the form's { sub name => value } map.
 *
 * @param array $subs    Flattened subs (incl. key/gpath).
 * @param mixed $raw_row The stored row.
 * @return array
 */
function minn_admin_acf_row_values_out( $subs, $raw_row ) {
	$vals = array();
	foreach ( $subs as $sub ) {
		// Flattened group subs live nested in the row (gpath descends the
		// group-key chain to the node carrying the sub).
		$node = $raw_row;
		foreach ( (array) ( $sub['gpath'] ?? array() ) as $gk ) {
			$node = is_array( $node ) && isset( $node[ $gk ] ) ? $node[ $gk ] : null;
		}
		$v = is_array( $node ) && array_key_exists( $sub['key'], $node ) ? $node[ $sub['key'] ] : null;
		$vals[ $sub['name'] ] = minn_admin_acf_value_out( $sub, $v );
	}
	return $vals;
}

/**
 * A sub-field's default value, or null when it has none: ACF leaves false,
 * null, '' or an empty list in default_value for "no default" (a select's
 * stays false unless one is chosen).
 *
 * @param array $sub ACF sub-field definition.
 * @return mixed|null
 */
function minn_admin_acf_default_of( $sub ) {
	$default = is_array( $sub ) && isset( $sub['default_value'] ) ? $sub['default_value'] : null;
	return in_array( $default, array( null, false, '', array() ), true ) ? null : $default;
}

/**
 * A new row the way ACF's own form posts one: every sub-field present, at
 * its default value or empty, a group's or clone's subs nested under it.
 *
 * update_row() writes only the subs a row carries and leaves the rest as the
 * row that last sat at that index stored them, so a row added above another,
 * or in place of a deleted one, would take that row's values for every sub it
 * leaves blank and every sub Minn does not show. A group's update_value skips
 * an absent sub the same way. A sub the row shows takes what the client sends
 * instead, so a default the person cleared stays cleared.
 *
 * @param array $sub_fields ACF sub-field definitions (a repeater's, or one layout's).
 * @param int   $depth      Recursion guard.
 * @return array
 */
function minn_admin_acf_blank_row( $sub_fields, $depth = 0 ) {
	$row = array();
	foreach ( (array) $sub_fields as $sub ) {
		if ( ! is_array( $sub ) || empty( $sub['key'] ) || '' === (string) ( $sub['name'] ?? '' ) ) {
			continue;
		}
		if ( in_array( $sub['type'] ?? '', array( 'group', 'clone' ), true ) && $depth < 8 ) {
			$row[ $sub['key'] ] = minn_admin_acf_blank_row( minn_admin_acf_def_children( $sub ), $depth + 1 );
		} else {
			$default            = minn_admin_acf_default_of( $sub );
			$row[ $sub['key'] ] = null === $default ? '' : $default;
		}
	}
	return $row;
}

/**
 * Overlay a form row's edited subs onto the stored row it references. Only
 * mapped subs are written, so values the form never rendered survive.
 *
 * @param array $subs Flattened subs (incl. key/gpath).
 * @param array $vals Incoming { sub name => value }.
 * @param array $base The stored row (a blank one for a new row).
 * @return array
 */
function minn_admin_acf_row_overlay_in( $subs, $vals, $base, $scope = 'post' ) {
	foreach ( $subs as $sub ) {
		if ( ! array_key_exists( $sub['name'], $vals ) ) {
			continue;
		}
		$node = $base;
		foreach ( (array) ( $sub['gpath'] ?? array() ) as $gk ) {
			$node = is_array( $node ) && isset( $node[ $gk ] ) ? $node[ $gk ] : null;
		}
		$held = is_array( $node ) && array_key_exists( $sub['key'], $node );
		$was  = $held ? $node[ $sub['key'] ] : null;
		// A row comes back whole whenever any sub in any row changes; a sub
		// sent as served stays as stored, never re-parsed (a value the read
		// can't show, served empty, would otherwise be written empty). The
		// rows are written whole through ACF, so an old-shape link goes in
		// the shape ACF's own form posts for it. A sub the row does not hold
		// has nothing stored to keep: left out, ACF keeps another row's.
		if ( $held && minn_admin_acf_untouched( $sub, $vals[ $sub['name'] ], $was ) ) {
			$v = 'link' === ( $sub['type'] ?? '' ) ? minn_admin_acf_link_legacy( $was ) : null;
			if ( null === $v ) {
				continue; // the stored value as served, not an edit
			}
		} elseif ( 'rows' === ( $sub['type'] ?? '' ) ) {
			// A nested list merges against the list this row stored.
			$v = minn_admin_acf_rows_in( $sub, $vals[ $sub['name'] ], $held ? $was : array(), $scope );
			if ( null === $v ) {
				continue;
			}
		} else {
			$v = minn_admin_acf_choices_keep( $sub, minn_admin_acf_value_in( $sub, $vals[ $sub['name'] ], $scope ), $held ? $was : null );
		}
		if ( null === $v && ! $held ) {
			$v = minn_admin_acf_value_in( $sub, '', $scope );
		}
		if ( null === $v ) {
			continue; // invalid input keeps the stored sub value
		}
		// Flattened group subs write back into their nested home, creating
		// the group arrays on rows that never had them.
		$ref = &$base;
		foreach ( (array) ( $sub['gpath'] ?? array() ) as $gk ) {
			if ( ! isset( $ref[ $gk ] ) || ! is_array( $ref[ $gk ] ) ) {
				$ref[ $gk ] = array();
			}
			$ref = &$ref[ $gk ];
		}
		$ref[ $sub['key'] ] = $v;
		unset( $ref );
	}
	return $base;
}

/**
 * Incoming rows → merged stored rows. Each kept row overlays ONLY its
 * mapped subs onto the original stored row it references (__idx), so
 * complex sub values the form never rendered survive edits, reorders and
 * deletions. Rows without __idx are new and start blank; omission deletes;
 * the incoming order is the new order.
 *
 * @param array $field Mapped repeater.
 * @param mixed $value Incoming [{ __idx?, values }] list.
 * @param mixed $orig  The currently stored rows.
 * @return array|null Null when the incoming shape is not a list.
 */
function minn_admin_acf_rows_in( $field, $value, $orig, $scope = 'post' ) {
	if ( ! is_array( $value ) ) {
		return null;
	}
	$orig  = is_array( $orig ) ? array_values( $orig ) : array();
	$blank = minn_admin_acf_blank_row( minn_admin_acf_def_children( minn_admin_acf_definition( $field ) ) );
	$new   = array();
	foreach ( $value as $row ) {
		$row  = (array) $row;
		$vals = isset( $row['values'] ) ? (array) $row['values'] : array();
		$base = isset( $row['__idx'] ) && is_numeric( $row['__idx'] ) && isset( $orig[ (int) $row['__idx'] ] ) && is_array( $orig[ (int) $row['__idx'] ] )
			? $orig[ (int) $row['__idx'] ]
			: $blank;
		$new[] = minn_admin_acf_row_overlay_in( $field['subs'], $vals, $base, $scope );
	}
	return $new;
}

/**
 * Stored flexible-content sections → the flex control's
 * [{ __idx, __layout, values }] list. Each row maps through its own layout's
 * subs; a section whose stored layout the field no longer declares comes back
 * flagged `__locked` with no values, so the form shows it as preserved rather
 * than dropping it.
 *
 * @param array $field Mapped flex field (map_flex output incl. layoutSubs).
 * @param mixed $val   Raw stored sections.
 * @return array
 */
function minn_admin_acf_flex_out( $field, $val ) {
	$rows = array();
	foreach ( array_values( is_array( $val ) ? $val : array() ) as $i => $raw_row ) {
		$raw_row = (array) $raw_row;
		$layout  = isset( $raw_row['acf_fc_layout'] ) ? (string) $raw_row['acf_fc_layout'] : '';
		$known   = isset( $field['layoutSubs'][ $layout ] );
		$row     = array(
			'__idx'    => $i,
			'__layout' => $layout,
			'values'   => (object) ( $known ? minn_admin_acf_row_values_out( $field['layoutSubs'][ $layout ], $raw_row ) : array() ),
		);
		if ( ! $known ) {
			$row['__locked'] = true;
		}
		$rows[] = $row;
	}
	return $rows;
}

/**
 * Incoming sections → merged stored sections. The rows merge, per layout.
 *
 * A KEPT row's layout is the stored one: the form offers no layout switch, so
 * an incoming mismatch is bad input rather than an edit, and re-keying a row
 * would orphan every sub value under it. A NEW row's layout must be one the
 * field declares — anything else is dropped rather than stored as a section
 * ACF cannot render — and it starts blank. Rows whose stored layout the field
 * no longer declares pass through verbatim.
 *
 * @param array $field Mapped flex field.
 * @param mixed $value Incoming [{ __idx?, __layout, values }] list.
 * @param mixed $orig  The currently stored sections.
 * @return array|null Null when the incoming shape is not a list.
 */
function minn_admin_acf_flex_in( $field, $value, $orig, $scope = 'post' ) {
	if ( ! is_array( $value ) ) {
		return null;
	}
	$orig   = is_array( $orig ) ? array_values( $orig ) : array();
	$def    = minn_admin_acf_definition( $field );
	$blanks = array();
	foreach ( (array) ( $def['layouts'] ?? array() ) as $lay ) {
		if ( is_array( $lay ) && isset( $lay['name'] ) && ! isset( $blanks[ (string) $lay['name'] ] ) ) {
			$blanks[ (string) $lay['name'] ] = minn_admin_acf_blank_row( $lay['sub_fields'] ?? array() );
		}
	}
	$new = array();
	foreach ( $value as $row ) {
		$row      = (array) $row;
		$anchored = isset( $row['__idx'] ) && is_numeric( $row['__idx'] ) && isset( $orig[ (int) $row['__idx'] ] ) && is_array( $orig[ (int) $row['__idx'] ] );
		$layout   = $anchored
			? (string) ( $orig[ (int) $row['__idx'] ]['acf_fc_layout'] ?? '' )
			: ( isset( $row['__layout'] ) ? (string) $row['__layout'] : '' );
		$base     = $anchored ? $orig[ (int) $row['__idx'] ] : ( $blanks[ $layout ] ?? array() );
		if ( ! isset( $field['layoutSubs'][ $layout ] ) ) {
			if ( $anchored ) {
				$new[] = $base;
			}
			continue;
		}
		$vals                  = isset( $row['values'] ) ? (array) $row['values'] : array();
		$base                  = minn_admin_acf_row_overlay_in( $field['layoutSubs'][ $layout ], $vals, $base, $scope );
		$base['acf_fc_layout'] = $layout;
		$new[]                 = $base;
	}
	return $new;
}

/**
 * Build the fieldsRoute response for a post.
 *
 * Conditional logic: when EVERY controlling field is itself rendered in the
 * payload, the condition ships as `cond` (rule field keys translated to
 * sibling names, [[{ f, op, v }]]) and the client shows/hides live. When a
 * controller is not rendered (locked type, another screen), the condition is
 * evaluated ONCE here against stored values — its answer cannot change
 * mid-session because the controller has no control — and a false hides the
 * field entirely, exactly like ACF's own screen.
 *
 * @param int    $post_id   Post ID (0 for new).
 * @param string $post_type Post type slug.
 * @return array{groups: array}
 */
function minn_admin_acf_fields_payload( $post_id, $post_type ) {
	$out    = array();
	$by_key = array(); // mapped field key => name, across ALL groups (ACF conditions may cross groups)
	$groups = minn_admin_acf_groups_for( $post_id, $post_type );
	$terms  = minn_admin_acf_groups_term_writes( $groups );
	foreach ( $groups as $group ) {
		$fields  = acf_get_fields( $group );
		$mapped  = array();
		$locked  = 0;
		$section = '';
		$tab     = '';
		foreach ( (array) $fields as $f ) {
			// Tabs and accordions are how the group is arranged on ACF's
			// screen. Their labels head the fields after them, so a long
			// group reads in the sections its author chose. An accordion
			// endpoint hands the fields after it back to their tab.
			if ( 'tab' === ( $f['type'] ?? '' ) ) {
				$tab     = trim( html_entity_decode( wp_strip_all_tags( (string) ( $f['label'] ?? '' ) ), ENT_QUOTES ) );
				$section = $tab;
				continue;
			}
			if ( 'accordion' === ( $f['type'] ?? '' ) ) {
				$section = empty( $f['endpoint'] ) ? trim( html_entity_decode( wp_strip_all_tags( (string) ( $f['label'] ?? '' ) ), ENT_QUOTES ) ) : $tab;
				continue;
			}
			if ( in_array( $f['type'] ?? '', MINN_ADMIN_ACF_CHROME_TYPES, true ) ) {
				continue;
			}
			if ( '' !== minn_admin_acf_gate( $f, $post_id ? $post_id : null ) || minn_admin_acf_wp_admin_only( $f, $post_id, $terms ) ) {
				$locked++;
				continue;
			}
			$cond = ! empty( $f['conditional_logic'] ) && is_array( $f['conditional_logic'] ) ? $f['conditional_logic'] : null;
			// Repeaters (Pro) ride the `rows` control when any sub is simple.
			// Panel-only: options pages and block dataForms keep them locked
			// (their engines have no rows binding).
			if ( 'repeater' === ( $f['type'] ?? '' ) ) {
				$rep = minn_admin_acf_map_repeater( $f );
				if ( $rep ) {
					$by_key[ $rep['key'] ] = $rep['name'];
					$rep                   = minn_admin_acf_public_field( $rep );
					$rep['_cond']          = $cond;
					$rep['section']        = $section;
					$mapped[]              = $rep;
				} else {
					$locked++;
				}
				continue;
			}
			// Flexible content (Pro): the `flex` control, sibling of `rows`.
			if ( 'flexible_content' === ( $f['type'] ?? '' ) ) {
				$fx = minn_admin_acf_map_flex( $f );
				if ( $fx ) {
					$by_key[ $fx['key'] ] = $fx['name'];
					$fx                   = minn_admin_acf_public_field( $fx );
					$fx['_cond']          = $cond;
					$fx['section']        = $section;
					$mapped[]             = $fx;
				} else {
					$locked++;
				}
				continue;
			}
			$simple = minn_admin_acf_map_field( $f );
			if ( ! $simple ) {
				$locked++;
				continue;
			}
			$by_key[ $simple['key'] ] = $simple['name'];
			$simple['_cond']          = $cond;
			$simple['section']        = $section;
			$mapped[]                 = $simple;
		}
		if ( $mapped || $locked ) {
			$out[] = array(
				'group'  => $group['title'],
				'fields' => $mapped,
				'locked' => $locked,
			);
		}
	}
	// Second pass: translate or statically evaluate each condition.
	$stored = function ( $key ) use ( $post_id ) {
		if ( $post_id ) {
			return get_field( $key, $post_id, false );
		}
		$acf = acf_get_field( $key );
		return $acf && isset( $acf['default_value'] ) ? $acf['default_value'] : '';
	};
	foreach ( $out as $gi => $group ) {
		$fields = array();
		foreach ( $group['fields'] as $f ) {
			$cond = $f['_cond'];
			unset( $f['_cond'], $f['key'] ); // key is internal — the panel keys inputs by name
			if ( isset( $f['section'] ) && '' === $f['section'] ) {
				unset( $f['section'] );
			}
			if ( $cond ) {
				$all_mapped = true;
				foreach ( $cond as $rules ) {
					foreach ( (array) $rules as $rule ) {
						if ( ! isset( $by_key[ $rule['field'] ?? '' ] ) ) {
							$all_mapped = false;
						}
					}
				}
				if ( $all_mapped ) {
					$f['cond'] = array_map( function ( $rules ) use ( $by_key ) {
						return array_map( function ( $rule ) use ( $by_key ) {
							return array(
								'f'  => $by_key[ $rule['field'] ],
								'op' => isset( $rule['operator'] ) ? (string) $rule['operator'] : '==',
								'v'  => isset( $rule['value'] ) ? (string) $rule['value'] : '',
							);
						}, (array) $rules );
					}, $cond );
				} elseif ( ! minn_admin_acf_eval_cond( $cond, $stored ) ) {
					continue; // statically hidden, exactly like ACF's screen
				}
			}
			$fields[] = $f;
		}
		$out[ $gi ]['fields'] = $fields;
	}
	// A group left with no visible fields and nothing locked drops entirely.
	$out = array_values( array_filter( $out, function ( $g ) {
		return $g['fields'] || $g['locked'];
	} ) );
	return array( 'groups' => $out );
}

/**
 * All simple fields that apply to a post, keyed by field name.
 *
 * @param int $post_id Post ID.
 * @return array { name => { name, type, key, … } }
 */
function minn_admin_acf_simple_fields_for_post( $post_id ) {
	$post = get_post( $post_id );
	if ( ! $post ) {
		return array();
	}
	$out    = array();
	$groups = minn_admin_acf_groups_for( $post_id, $post->post_type );
	$terms  = minn_admin_acf_groups_term_writes( $groups );
	foreach ( $groups as $group ) {
		foreach ( (array) acf_get_fields( $group ) as $f ) {
			// Hidden or read-only for this user on ACF's screen, or not
			// writable from here without loss: neither read into minn_acf
			// nor accepted back from it.
			if ( '' !== minn_admin_acf_gate( $f, (int) $post_id ) || minn_admin_acf_wp_admin_only( $f, (int) $post_id, $terms ) ) {
				continue;
			}
			if ( 'repeater' === ( $f['type'] ?? '' ) ) {
				$rep = minn_admin_acf_map_repeater( $f );
				if ( $rep ) {
					$out[ $rep['name'] ] = $rep;
				}
				continue;
			}
			if ( 'flexible_content' === ( $f['type'] ?? '' ) ) {
				$fx = minn_admin_acf_map_flex( $f );
				if ( $fx ) {
					$out[ $fx['name'] ] = $fx;
				}
				continue;
			}
			$simple = minn_admin_acf_map_field( $f );
			if ( $simple ) {
				$out[ $simple['name'] ] = $simple;
			}
		}
	}
	return $out;
}

/**
 * Read all simple ACF values for a post as { field_name => value }.
 *
 * Raw (unformatted) values: a select's stored choice key is what the panel's
 * choices map wants; format_value could hand back labels or arrays depending
 * on each field's return_format.
 *
 * @param int $post_id Post ID.
 * @return array
 */
function minn_admin_acf_read_values( $post_id ) {
	$out = array();
	foreach ( minn_admin_acf_simple_fields_for_post( $post_id ) as $name => $field ) {
		$val = minn_admin_acf_raw_value( $field, $post_id );
		if ( 'rows' === $field['type'] ) {
			$out[ $name ] = minn_admin_acf_rows_out( $field, $val );
		} elseif ( 'flex' === $field['type'] ) {
			$out[ $name ] = minn_admin_acf_flex_out( $field, $val );
		} else {
			$out[ $name ] = minn_admin_acf_value_out( $field, $val );
		}
	}
	return $out;
}

/**
 * Keep the relational ids a caller was never shown.
 *
 * The read path withholds posts the caller may not read and accounts they
 * may not list; the client then sends the whole panel back on any edit, and
 * a withheld id would arrive as a clear (single) or as an absence (list).
 * That is not a decision the caller made, so a withheld stored id stays:
 * for a list it keeps its stored position among the ids that came back,
 * for a single value an empty submission over a withheld id changes nothing.
 * An id the caller COULD see and left out is a real removal and goes.
 *
 * A stored id that came back is kept too, where it was sent, even when it no
 * longer meets the field's constraints (a user whose role changed, a post
 * since moved to another type): the parser refuses such an id as a NEW
 * choice, but sending back what is stored is not choosing it, and ACF's own
 * screen keeps it the same way.
 *
 * @param array        $field  Mapped field (type suggest or relation).
 * @param mixed        $value  Parsed incoming value from minn_admin_acf_value_in.
 * @param mixed        $stored Raw stored value for this field on this object.
 * @param mixed        $sent   The value as the client sent it, before parsing.
 * @return mixed The value to write, or null to leave the stored value alone.
 */
function minn_admin_acf_relation_preserve( $field, $value, $stored, $sent = null ) {
	if ( null === $value || ! in_array( $field['type'], array( 'suggest', 'relation' ), true ) ) {
		return $value;
	}
	$acf  = acf_get_field( $field['key'] );
	$kind = $acf ? minn_admin_acf_relation_kind( $acf ) : '';
	if ( '' === $kind ) {
		return $value;
	}
	$withheld = function ( $id ) use ( $kind, $acf ) {
		if ( ! is_scalar( $id ) || '' === (string) $id || ! is_numeric( $id ) ) {
			return false;
		}
		if ( 'post' === $kind ) {
			$p = get_post( (int) $id );
			if ( ! $p || in_array( $p->post_status, array( 'trash', 'auto-draft' ), true ) ) {
				return false; // gone, not withheld
			}
		}
		if ( 'user' === $kind && ! get_userdata( (int) $id ) ) {
			return false;
		}
		return null === minn_admin_acf_relation_entry( $kind, $id, $acf );
	};
	if ( 'suggest' === $field['type'] ) {
		if ( '' === $value && $withheld( is_array( $stored ) ? reset( $stored ) : $stored ) ) {
			return null;
		}
		return $value;
	}
	$stored = array_values( array_filter( array_map( 'strval', (array) $stored ), 'strlen' ) );
	$value  = array_values( array_map( 'strval', (array) $value ) );
	if ( is_array( $sent ) ) {
		$kept = array();
		foreach ( $sent as $entry ) {
			$entry = is_array( $entry ) || is_object( $entry ) ? ( ( (array) $entry )['value'] ?? '' ) : $entry;
			$id    = is_scalar( $entry ) ? (string) $entry : '';
			if ( '' !== $id && ! in_array( $id, $kept, true ) && ( in_array( $id, $value, true ) || in_array( $id, $stored, true ) ) ) {
				$kept[] = $id;
			}
		}
		$value = $kept;
	}
	foreach ( $stored as $pos => $id ) {
		if ( in_array( $id, $value, true ) || ! $withheld( $id ) ) {
			continue;
		}
		array_splice( $value, min( $pos, count( $value ) ), 0, array( $id ) );
	}
	// ACF's taxonomy field stores ints; the parser already emits them.
	if ( 'term' === $kind ) {
		$value = array_map( 'intval', $value );
	}
	return $value;
}

/**
 * ACF's own validation of a parsed value, as its post and options screens
 * run it before saving: required, each field type's checks (number range,
 * email, maxlength, a repeater's rows and their subs) and the site's own
 * acf/validate_value filters, which a site may use to refuse a value.
 *
 * @param array $field Minn's field (with _acf) or an ACF definition.
 * @param mixed $value The parsed value about to be written.
 * @return string ACF's message when it refuses the value, '' otherwise.
 */
function minn_admin_acf_invalid( $field, $value ) {
	if ( ! function_exists( 'acf_validate_value' ) || ! function_exists( 'acf_get_validation_errors' ) || ! function_exists( 'acf_reset_validation_errors' ) ) {
		return '';
	}
	$def = minn_admin_acf_definition( $field );
	if ( ! is_array( $def ) || empty( $def['key'] ) ) {
		return '';
	}
	$def  += array(
		'_name'    => (string) ( $def['name'] ?? '' ),
		'label'    => '',
		'required' => 0,
	);
	// A row carries every sub, stored ones and blank fills included, where
	// ACF's form leaves out the subs its conditions hide (its validators
	// skip a sub that is not set), so a hidden required sub would refuse an
	// edit ACF accepts. Rows are judged by their count and layouts alone;
	// a group's subs are each validated where they are flattened, or not.
	$type = (string) ( $def['type'] ?? '' );
	if ( in_array( $type, array( 'group', 'clone' ), true ) ) {
		return '';
	}
	if ( in_array( $type, array( 'repeater', 'flexible_content' ), true ) && is_array( $value ) ) {
		$value = array_map(
			static function ( $row ) {
				return is_array( $row ) ? array_intersect_key( $row, array_flip( array( 'acf_fc_layout', 'acf_fc_layout_disabled' ) ) ) : array();
			},
			$value
		);
	}
	$input = 'acf[' . $def['key'] . ']';
	acf_reset_validation_errors();
	$ok     = acf_validate_value( $value, $def, $input );
	$errors = acf_get_validation_errors(); // false when there are none
	$errors = is_array( $errors ) ? $errors : array();
	acf_reset_validation_errors();
	if ( $ok && ! $errors ) {
		return '';
	}
	foreach ( $errors as $error ) {
		if ( is_array( $error ) && ! empty( $error['message'] ) ) {
			return wp_strip_all_tags( (string) $error['message'] );
		}
	}
	return __( 'That value was not accepted, so the stored one was kept.', 'minn-admin' );
}

/**
 * Write simple field values through ACF's own setter, by field key.
 *
 * Writing by key (not name) is what makes ACF store the `_name` key
 * reference correctly on first write.
 *
 * @param int   $post_id Post ID.
 * @param array $values  Field name => value.
 * @return WP_Error|null The fields whose value was refused (each kept as
 *                       stored), or null.
 */
function minn_admin_acf_write_values( $post_id, $values ) {
	if ( ! is_array( $values ) ) {
		return null;
	}
	$allowed = minn_admin_acf_simple_fields_for_post( $post_id );
	$refused = array();
	$why     = array();
	// ACF's post screen validates only a save that leaves the post published
	// (a draft may be saved incomplete); its attachment screen validates
	// every save. The same rules here.
	$validate = 'publish' === get_post_status( $post_id ) || 'attachment' === get_post_type( $post_id );
	foreach ( $values as $name => $value ) {
		if ( ! isset( $allowed[ $name ] ) ) {
			continue;
		}
		$field = $allowed[ $name ];
		if ( 'rows' === $field['type'] || 'flex' === $field['type'] ) {
			$value = 'rows' === $field['type']
				? minn_admin_acf_rows_in( $field, $value, minn_admin_acf_raw_value( $field, $post_id ) )
				: minn_admin_acf_flex_in( $field, $value, minn_admin_acf_raw_value( $field, $post_id ) );
			if ( null !== $value ) {
				$value = minn_admin_acf_links_upgraded( minn_admin_acf_definition( $field ), $value );
			}
		} else {
			$stored = minn_admin_acf_raw_value( $field, $post_id );
			if ( minn_admin_acf_untouched( $field, $value, $stored ) ) {
				continue; // the stored value as served, not an edit
			}
			$sent  = $value;
			$value = minn_admin_acf_value_in( $field, $value );
			if ( null === $value ) {
				// The parser's refusal, not the relational keep below (which
				// answers null for a withheld id the caller never chose to
				// clear, and is no refusal).
				$refused[] = $name;
				continue;
			}
			$value = minn_admin_acf_relation_preserve( $field, $value, $stored, $sent );
			$value = minn_admin_acf_choices_keep( $field, $value, $stored );
		}
		if ( null === $value ) {
			if ( 'rows' === $field['type'] || 'flex' === $field['type'] ) {
				$refused[] = $name; // not a list of rows at all
			}
			continue; // invalid input never clobbers a stored value
		}
		$invalid = $validate ? minn_admin_acf_invalid( $field, $value ) : '';
		if ( '' !== $invalid ) {
			$refused[]    = $name;
			$why[ $name ] = $invalid;
			continue;
		}
		minn_admin_acf_raw_update( $field, $value, $post_id );
	}
	if ( ! $refused ) {
		return null;
	}
	// Each refusal is named on the post's own answer: kept as stored, it read
	// as saved while the editor showed what was typed.
	$message = __( 'That value was not accepted, so the stored one was kept.', 'minn-admin' );
	$fields  = array();
	foreach ( $refused as $name ) {
		$fields[] = array(
			'key'     => (string) $name,
			'label'   => isset( $allowed[ $name ]['label'] ) ? (string) $allowed[ $name ]['label'] : (string) $name,
			'message' => $why[ $name ] ?? $message,
		);
	}
	return new WP_Error(
		'minn_acf_refused',
		_n( 'One custom field was not saved.', 'Some custom fields were not saved.', count( $fields ), 'minn-admin' ),
		array( 'status' => 400, 'fields' => $fields )
	);
}

/**
 * Map ACF block fields onto a `dataForm` descriptor for the block inspector.
 *
 * ACF blocks (Pro) store their content inside the comment's `data` attribute
 * as { field_name: value, _field_name: field_key }. The generic inspector
 * rightly skips object attributes, which left these blocks uneditable in Minn
 * (and worse, exposed the raw name/mode wrapper attrs). This describes each
 * registered acf/* block's simple fields so the inspector renders a real form.
 *
 * @return array Block name => descriptor additions.
 */
function minn_admin_acf_block_forms() {
	if ( ! function_exists( 'acf_get_block_types' ) || ! function_exists( 'acf_get_block_fields' ) ) {
		return array(); // blocks are ACF Pro
	}
	$out = array();
	foreach ( acf_get_block_types() as $name => $block_type ) {
		$fields = array();
		$alias  = array();
		$locked = 0;
		foreach ( (array) acf_get_block_fields( array( 'name' => $name ) ) as $f ) {
			if ( in_array( $f['type'] ?? '', MINN_ADMIN_ACF_CHROME_TYPES, true ) ) {
				continue;
			}
			$simple = '' !== minn_admin_acf_gate( $f ) ? null : minn_admin_acf_map_field( $f );
			if ( ! $simple ) {
				$locked++;
				continue;
			}
			// Date, file, link and relational types stay locked in block
			// forms: their values live in the block's data attribute in
			// ACF's raw storage formats, and the inspector has no adapter
			// layer (or per-type picker arming) to translate.
			if ( in_array( $simple['type'], array( 'date', 'datetime', 'time', 'file', 'link', 'suggest', 'relation' ), true ) ) {
				$locked++;
				continue;
			}
			$entry = array(
				'name'  => $simple['name'],
				'label' => $simple['label'],
			);
			switch ( $simple['type'] ) {
				case 'textarea':
					$entry['control'] = 'textarea';
					break;
				case 'number':
				case 'range':
					$entry['control'] = 'number';
					break;
				case 'true_false':
					$entry['control'] = 'checkbox';
					break;
				case 'select':
				case 'radio':
					$entry['control'] = 'select';
					break;
				case 'multicheck':
					$entry['control'] = 'multicheck';
					break;
				case 'image':
					$entry['control'] = 'image';
					break;
				case 'gallery':
					$entry['control'] = 'gallery';
					break;
				case 'wysiwyg':
					$entry['control'] = 'richtext';
					break;
				case 'color_picker':
					$entry['control'] = 'color';
					break;
				default:
					$entry['control'] = 'text';
			}
			if ( ! empty( $simple['choices'] ) && is_array( $simple['choices'] ) ) {
				$entry['options'] = array();
				foreach ( $simple['choices'] as $value => $label ) {
					$entry['options'][] = array( (string) $value, (string) $label );
				}
			}
			$fields[]                  = $entry;
			$alias[ $simple['name'] ] = $simple['key'];
		}
		$out[ $name ] = array(
			// The wrapper attrs are plumbing: `name` edits corrupt the block,
			// `data` is the map the form below owns, `mode` is a Gutenberg UI
			// concern. Hidden even when no fields mapped.
			'attributes' => array(
				'name' => array( 'hide' => true ),
				'data' => array( 'hide' => true ),
				'mode' => array( 'hide' => true ),
				'id'   => array( 'hide' => true ),
			),
		);
		if ( $fields || $locked ) {
			$out[ $name ]['dataForm'] = array(
				'attr'   => 'data',
				'fields' => $fields,
				'alias'  => $alias,
				'locked' => $locked,
			);
		}
	}
	return $out;
}

add_filter( 'minn_admin_block_forms', function ( $forms ) {
	if ( ! minn_admin_acf_active() ) {
		return $forms;
	}
	foreach ( minn_admin_acf_block_forms() as $name => $form ) {
		$forms[ $name ] = isset( $forms[ $name ] ) && is_array( $forms[ $name ] )
			? array_merge( $forms[ $name ], $form )
			: $form;
	}
	return $forms;
} );

/*
 * Island previews of ACF blocks render the way the block editor previews them.
 *
 * ACF Pro's v3 blocks define an inline-editing contract: a template marks an
 * element with acf_inline_text_editing_attrs( 'field' ) and ACF emits
 * data-acf-inline-contenteditable + the field name, or the block opts into
 * autoInlineEditing and ACF marks matching values itself. autoInlineEditing
 * runs only when $is_preview is true, and templates that print their own
 * markers gate them on $is_preview too (ACF 6.8 prints them on every v3
 * render, front end included). Minn's render-blocks route goes through
 * do_blocks(), the front-end path, where $is_preview is false, so the
 * markers never reached the editor and the copy stayed sidebar-only. During
 * that one request, ACF v3 blocks render through ACF's own preview path
 * instead: the same acf_render_block( …, $is_preview = true ) the block
 * editor's preview runs, minus the sidebar form it also builds (wp_editor
 * enqueues have no place in a preview). Templates that branch on
 * $is_preview (placeholder copy, a first-slide-only carousel) now match what
 * the block editor shows. Blocks with InnerBlocks keep the front-end path,
 * because ACF leaves the <InnerBlocks /> placeholder unreplaced in previews,
 * and so do blocks registered with render_preview false, which the block
 * editor never renders.
 *
 * Filter minn_admin_acf_preview_render ( bool, block name ) opts a block out.
 */
add_action( 'minn_admin_before_render_blocks', function ( $blocks, $post_id ) {
	if ( ! function_exists( 'acf_render_block' ) || ! function_exists( 'acf_has_block_type' ) || ! function_exists( 'acf_get_block_id' ) ) {
		return; // ACF free has no blocks
	}
	// ACF's own preview (acf_ajax_fetch_block) refuses a post the user can't
	// edit. render_blocks() already drops one; this keeps the hook safe for
	// any other caller of the action.
	if ( $post_id && ! current_user_can( 'edit_post', $post_id ) ) {
		$post_id = 0;
	}
	// Without a post it asks acf/blocks/render_capability (edit_theme_options
	// unless a site narrows it), as ACF's own preview does. Anyone else gets
	// the block's ordinary front-end render.
	if ( ! $post_id && ! current_user_can( (string) apply_filters( 'acf/blocks/render_capability', 'edit_theme_options', $post_id ) ) ) {
		return;
	}
	$preview = function ( $pre, $parsed ) use ( $post_id ) {
		if ( null !== $pre || ! is_array( $parsed ) || empty( $parsed['blockName'] ) || ! empty( $parsed['innerBlocks'] ) ) {
			return $pre;
		}
		$name = (string) $parsed['blockName'];
		if ( ! acf_has_block_type( $name ) ) {
			return $pre;
		}
		$type = WP_Block_Type_Registry::get_instance()->get_registered( $name );
		if ( ! $type || empty( $type->acf_block_version ) || (int) $type->acf_block_version < 3 ) {
			return $pre; // the inline contract is v3-only
		}
		$settings = function_exists( 'acf_get_block_type' ) ? acf_get_block_type( $name ) : array();
		if ( is_array( $settings ) && isset( $settings['render_preview'] ) && false === $settings['render_preview'] ) {
			return $pre;
		}
		if ( ! apply_filters( 'minn_admin_acf_preview_render', true, $name ) ) {
			return $pre;
		}
		$attributes         = $type->prepare_attributes_for_render( is_array( $parsed['attrs'] ?? null ) ? $parsed['attrs'] : array() );
		$attributes['name'] = $name;
		$attributes['id']   = acf_get_block_id( $attributes );
		$was                = function_exists( 'acf_get_data' ) ? acf_get_data( 'acf_doing_block_preview' ) : false;
		// Which of this block's fields the template read. The editor pairs an
		// unmarked block's text with a field only when the field is listed,
		// the same rule ACF's autoInlineEditing applies, so a hidden field
		// whose value happens to match static copy never takes the edit.
		$read   = array();
		$ids    = array( (string) $attributes['id'], function_exists( 'acf_ensure_block_id_prefix' ) ? (string) acf_ensure_block_id_prefix( (string) $attributes['id'] ) : '' );
		$record = static function ( $value, $pid, $field ) use ( &$read, $ids ) {
			if ( is_string( $value ) && ! empty( $field['name'] ) && empty( $field['parent_repeater'] ) && in_array( (string) $pid, $ids, true ) ) {
				$read[ (string) $field['name'] ] = true;
			}
			return $value;
		};
		add_filter( 'acf/format_value', $record, 1, 3 );
		acf_set_data( 'acf_doing_block_preview', true );
		ob_start();
		try {
			acf_render_block( $attributes, '', true, $post_id ? $post_id : get_the_ID() );
		} catch ( Throwable $e ) {
			ob_end_clean();
			remove_filter( 'acf/format_value', $record, 1 );
			acf_set_data( 'acf_doing_block_preview', $was );
			return $pre; // a template that throws in preview falls back to the front-end render
		}
		$html = ob_get_clean();
		remove_filter( 'acf/format_value', $record, 1 );
		acf_set_data( 'acf_doing_block_preview', $was );
		if ( ! is_string( $html ) ) {
			return $pre;
		}
		if ( $read && class_exists( 'WP_HTML_Tag_Processor' ) ) {
			$tags = new WP_HTML_Tag_Processor( $html );
			if ( $tags->next_tag() ) {
				$tags->set_attribute( 'data-minn-acf-read', implode( ' ', array_keys( $read ) ) );
				$html = $tags->get_updated_html();
			}
		}
		return $html;
	};
	// For this render only: left on, it ran a later render in the same
	// process (a batch request, another caller) through the preview path
	// with this caller's post.
	add_filter( 'pre_render_block', $preview, 10, 2 );
	$done = function () use ( $preview, &$done ) {
		remove_filter( 'pre_render_block', $preview, 10 );
		remove_action( 'minn_admin_after_render_blocks', $done );
	};
	add_action( 'minn_admin_after_render_blocks', $done, 10, 0 );
}, 10, 2 );

/**
 * One field value as a short display string for the revision comparison.
 *
 * Structural values (rows, sections, galleries) are SUMMARIZED rather than
 * spelled out: a diff that claimed to show every sub-value of nineteen
 * sections would be unreadable, and half-showing one would be dishonest.
 * The summary says what changed shape; the fields themselves are one click
 * away in the panel.
 *
 * @param array $f Mapped field.
 * @param mixed $v Raw stored value.
 * @return string
 */
function minn_admin_acf_display_value( $f, $v ) {
	$empty = __( 'empty', 'minn-admin' );
	switch ( $f['type'] ) {
		case 'rows':
			$n = is_array( $v ) ? count( $v ) : 0;
			/* translators: %d: number of repeater rows. */
			return $n ? sprintf( _n( '%d row', '%d rows', $n, 'minn-admin' ), $n ) : $empty;
		case 'flex':
			$names = array();
			foreach ( (array) $v as $row ) {
				$row     = (array) $row;
				$layout  = (string) ( $row['acf_fc_layout'] ?? '' );
				$names[] = isset( $f['layouts'][ $layout ] ) ? $f['layouts'][ $layout ]['label'] : $layout;
			}
			return $names ? implode( ', ', $names ) : $empty;
		case 'gallery':
			$n = is_array( $v ) ? count( $v ) : 0;
			/* translators: %d: number of images in a gallery field. */
			return $n ? sprintf( _n( '%d image', '%d images', $n, 'minn-admin' ), $n ) : $empty;
		case 'true_false':
			return empty( $v ) ? __( 'Off', 'minn-admin' ) : __( 'On', 'minn-admin' );
		case 'image':
		case 'file':
			$id = is_array( $v ) ? ( $v['ID'] ?? $v['id'] ?? 0 ) : $v;
			if ( ! $id ) {
				return $empty;
			}
			// ACF stores any number here, and core's Custom Fields box lets
			// the post's author write one, so the id can name any post. Its
			// title shows only for an attachment the viewer may read, as
			// minn_admin_attachment_in() rules; anything else is the number,
			// which is all ACF's own comparison shows.
			$id    = (int) $id;
			$title = $id > 0 && 'attachment' === get_post_type( $id ) && current_user_can( 'read_post', $id ) ? get_the_title( $id ) : '';
			return '' !== $title ? $title : '#' . $id;
		case 'link':
			$v = (array) $v;
			return ( $v['url'] ?? '' ) ? (string) $v['url'] : $empty;
		case 'multicheck':
		case 'relation':
			$parts = array();
			foreach ( (array) $v as $entry ) {
				if ( is_scalar( $entry ) ) {
					$parts[] = ! empty( $f['choices'][ $entry ] ) ? (string) $f['choices'][ $entry ] : (string) $entry;
				}
			}
			return $parts ? implode( ', ', $parts ) : $empty;
	}
	if ( is_array( $v ) ) {
		return $empty;
	}
	$s = trim( wp_strip_all_tags( (string) $v ) );
	if ( '' === $s ) {
		return $empty;
	}
	if ( ! empty( $f['choices'][ $s ] ) ) {
		$s = (string) $f['choices'][ $s ];
	}
	return Minn_Admin_Egress::clip( $s, 160 );
}

/**
 * A repeating field's value as a bare count, for when the fuller summary
 * reads the same on both sides of a comparison.
 *
 * @param array $f Mapped field.
 * @param mixed $v Raw stored value.
 * @return string
 */
function minn_admin_acf_count_label( $f, $v ) {
	$n = is_array( $v ) ? count( $v ) : 0;
	if ( ! $n ) {
		return __( 'empty', 'minn-admin' );
	}
	if ( 'flex' === $f['type'] ) {
		/* translators: %d: number of flexible-content sections. */
		return sprintf( _n( '%d section', '%d sections', $n, 'minn-admin' ), $n );
	}
	/* translators: %d: number of repeater rows. */
	return sprintf( _n( '%d row', '%d rows', $n, 'minn-admin' ), $n );
}

// Custom fields in the revision comparison. ACF writes its values onto each
// revision post, so a revision whose only change was a field can finally say
// so instead of reporting itself identical.
add_filter( 'minn_admin_revision_fields', function ( $rows, $post_id, $revision_id ) {
	if ( ! minn_admin_acf_active() ) {
		return $rows;
	}
	$label  = __( 'Custom fields', 'minn-admin' );
	$fields = minn_admin_acf_simple_fields_for_post( $post_id );
	// Only fields the revision actually RECORDED can be compared. ACF writes
	// its values onto a revision as it is taken, so a revision made before the
	// field existed (or by a path that never stored one) simply has nothing —
	// reading that as "was empty" would invent a change that never happened.
	// The `_name` reference meta is what proves a value was written.
	$fields = array_filter( $fields, function ( $f ) use ( $revision_id ) {
		return '' !== (string) get_post_meta( $revision_id, '_' . $f['name'], true );
	} );
	foreach ( $fields as $field ) {
		$was = minn_admin_acf_raw_value( $field, $revision_id );
		$now = minn_admin_acf_raw_value( $field, $post_id );
		if ( wp_json_encode( $was ) === wp_json_encode( $now ) ) {
			continue;
		}
		$was_s = minn_admin_acf_display_value( $field, $was );
		$now_s = minn_admin_acf_display_value( $field, $now );
		// The values differ but their summaries read the same (the same eight
		// sections, edited inside). Saying "X → X" would report the change as
		// no change, so name what actually moved.
		if ( $was_s === $now_s ) {
			if ( in_array( $field['type'], array( 'rows', 'flex' ), true ) ) {
				$was_s = minn_admin_acf_count_label( $field, $was );
				$now_s = minn_admin_acf_count_label( $field, $now );
				$n     = 0;
				$old   = is_array( $was ) ? array_values( $was ) : array();
				foreach ( ( is_array( $now ) ? array_values( $now ) : array() ) as $i => $row ) {
					if ( ! isset( $old[ $i ] ) || wp_json_encode( $old[ $i ] ) !== wp_json_encode( $row ) ) {
						$n++;
					}
				}
				if ( $n ) {
					/* translators: %d: how many rows or sections were edited. */
					$now_s .= ' · ' . sprintf( _n( '%d edited', '%d edited', $n, 'minn-admin' ), $n );
				}
			} else {
				$now_s .= ' · ' . __( 'changed', 'minn-admin' );
			}
		}
		$rows[] = array(
			'group' => $label,
			'label' => trim( wp_strip_all_tags( (string) $field['label'] ) ),
			'was'   => $was_s,
			'now'   => $now_s,
		);
	}
	return $rows;
}, 10, 3 );

add_filter( 'minn_admin_editor_panels', function ( $panels ) {
	if ( ! minn_admin_acf_active() ) {
		return $panels;
	}
	$panels['acf'] = array(
		'label'       => __( 'Custom fields', 'minn-admin' ),
		'sub'         => 'ACF',
		'cap'         => 'edit_posts',
		'fieldsRoute' => 'minn-admin/v1/acf/fields?post_id={id}&post_type={type}',
		'valuesKey'   => 'minn_acf',
		'writeKey'    => 'minn_acf',
	);
	return $panels;
} );

add_action( 'rest_api_init', function () {
	if ( ! minn_admin_acf_active() ) {
		return;
	}

	register_rest_route( 'minn-admin/v1', '/acf/fields', array(
		'methods'             => 'GET',
		'permission_callback' => function ( WP_REST_Request $request ) {
			if ( ! current_user_can( 'edit_posts' ) ) {
				return false;
			}
			$post_id = (int) $request['post_id'];
			return ! $post_id || current_user_can( 'edit_post', $post_id );
		},
		'args'                => array(
			'post_id'   => array( 'type' => 'integer', 'default' => 0 ),
			'post_type' => array( 'type' => 'string', 'default' => 'posts' ),
		),
		'callback'            => function ( WP_REST_Request $request ) {
			$post_id = (int) $request['post_id'];

			// The app passes the REST base; resolve it to a post type slug.
			$rest_base = sanitize_key( $request['post_type'] );
			$post_type = 'post';
			foreach ( get_post_types( array( 'show_in_rest' => true ), 'objects' ) as $obj ) {
				$base = $obj->rest_base ? $obj->rest_base : $obj->name;
				if ( $base === $rest_base || $obj->name === $rest_base ) {
					$post_type = $obj->name;
					break;
				}
			}

			// Authorize against the resolved target, the way the Pods and Meta
			// Box panels do. The permission callback can only see edit_posts and
			// the post id; with no post id its second clause short-circuits true,
			// which let a Contributor name any post type and read its private
			// field schema. A field group describes the site's data model, and
			// internal naming and credential field ids live in it.
			if ( $post_id ) {
				$post = get_post( $post_id );
				if ( ! $post ) {
					return new WP_Error( 'not_found', __( 'Post not found.', 'minn-admin' ), array( 'status' => 404 ) );
				}
				if ( ! current_user_can( 'edit_post', $post_id ) ) {
					return new WP_Error( 'rest_forbidden', __( 'You cannot edit this post.', 'minn-admin' ), array( 'status' => 403 ) );
				}
				$post_type = $post->post_type;
			} else {
				$type_obj = get_post_type_object( $post_type );
				if ( ! $type_obj || ! current_user_can( $type_obj->cap->edit_posts ) ) {
					return new WP_Error( 'rest_forbidden', __( 'You cannot edit that post type.', 'minn-admin' ), array( 'status' => 403 ) );
				}
			}

			return rest_ensure_response( minn_admin_acf_fields_payload( $post_id, $post_type ) );
		},
	) );

	// Relational-field search: rows for the suggest / relation pickers. The
	// field key names the constraints — post types, taxonomy terms filter,
	// user roles — so the picker can only ever offer what the field itself
	// allows (mirroring ACF's own ajax queries). Listing follows the TEC
	// suggest precedent: published (and scheduled) posts are shared choices;
	// drafts/pending/private are ownership-scoped for users who cannot edit
	// other people's posts.
	register_rest_route( 'minn-admin/v1', '/acf/relation', array(
		'methods'             => 'GET',
		'permission_callback' => function () {
			return current_user_can( 'edit_posts' );
		},
		'args'                => array(
			'field' => array( 'type' => 'string', 'required' => true ),
			'sig'   => array( 'type' => 'string', 'default' => '' ),
			'q'     => array( 'type' => 'string', 'default' => '' ),
		),
		'callback'            => function ( WP_REST_Request $request ) {
			$key = (string) $request['field'];
			// `edit_posts` says the caller uses the editor at all; it does not
			// say WHICH fields are theirs. The signature does, and it exists
			// only on routes Minn handed this user alongside a field it had
			// already authorized them to see. Without it a contributor can
			// point the picker at any field key on the site and read back that
			// field's choices — for a user field, the whole user list, which
			// is wider than core shows them.
			if ( ! wp_verify_nonce( (string) $request['sig'], 'minn_acf_relation_' . $key ) ) {
				return new WP_Error(
					'minn_stale_picker',
					__( 'This picker is no longer available. Reload the screen and try again.', 'minn-admin' ),
					array( 'status' => 403 )
				);
			}
			$acf  = acf_get_field( $key );
			$kind = $acf ? minn_admin_acf_relation_kind( $acf ) : '';
			if ( ! $kind ) {
				return new WP_Error( 'minn_no_field', __( 'Unknown relational field.', 'minn-admin' ), array( 'status' => 404 ) );
			}
			$q    = trim( (string) $request['q'] );
			$rows = array();

			if ( 'post' === $kind ) {
				$base = array(
					'post_type'        => ! empty( $acf['post_type'] ) ? (array) $acf['post_type'] : 'any',
					'posts_per_page'   => 20,
					'orderby'          => 'title',
					'order'            => 'ASC',
					'suppress_filters' => false,
				);
				if ( '' !== $q ) {
					$base['s'] = $q;
				}
				// ACF's taxonomy filter entries are "taxonomy:term-slug".
				if ( ! empty( $acf['taxonomy'] ) && is_array( $acf['taxonomy'] ) ) {
					$tax_query = array( 'relation' => 'OR' );
					foreach ( $acf['taxonomy'] as $pair ) {
						$bits = explode( ':', (string) $pair, 2 );
						if ( 2 === count( $bits ) ) {
							$tax_query[] = array( 'taxonomy' => $bits[0], 'field' => 'slug', 'terms' => $bits[1] );
						}
					}
					if ( count( $tax_query ) > 1 ) {
						$base['tax_query'] = $tax_query;
					}
				}
				$posts = get_posts( array_merge( $base, array( 'post_status' => array( 'publish', 'future' ) ) ) );
				// Unpublished posts are ownership-scoped, and ownership is a
				// PER-TYPE question: `edit_others_posts` is the posts type's
				// own cap, and an editor who holds it routinely lacks
				// `edit_others_products`. Asking it once for a field that
				// spans types lets the most permissive type answer for all of
				// them, so a picker constrained to products would hand an
				// editor draft titles core refuses them outright. Split the
				// query and keep every type on its own cap.
				$types = (array) $base['post_type'];
				if ( in_array( 'any', $types, true ) ) {
					$types = get_post_types( array( 'exclude_from_search' => false ) );
				}
				$others = array();
				$own    = array();
				foreach ( $types as $ptn ) {
					$obj = get_post_type_object( $ptn );
					$cap = $obj && ! empty( $obj->cap->edit_others_posts ) ? $obj->cap->edit_others_posts : 'edit_others_posts';
					if ( current_user_can( $cap ) ) {
						$others[] = $ptn;
					} else {
						$own[] = $ptn;
					}
				}
				$unpublished = array( 'draft', 'pending', 'private' );
				if ( $others ) {
					$posts = array_merge( $posts, get_posts( array_merge( $base, array(
						'post_type'   => $others,
						'post_status' => $unpublished,
					) ) ) );
				}
				if ( $own ) {
					$posts = array_merge( $posts, get_posts( array_merge( $base, array(
						'post_type'   => $own,
						'post_status' => $unpublished,
						'author'      => get_current_user_id(),
					) ) ) );
				}
				usort( $posts, function ( $a, $b ) {
					return strcasecmp( (string) $a->post_title, (string) $b->post_title );
				} );
				$multi_type = ! is_array( $base['post_type'] ) || count( $base['post_type'] ) > 1;
				foreach ( array_slice( $posts, 0, 20 ) as $p ) {
					$entry = minn_admin_acf_relation_entry( 'post', $p->ID, $acf );
					if ( ! $entry ) {
						continue;
					}
					if ( $multi_type ) {
						$type_obj        = get_post_type_object( $p->post_type );
						$entry['label'] .= ' · ' . ( $type_obj ? $type_obj->labels->singular_name : $p->post_type );
					}
					$rows[] = $entry;
				}
			} elseif ( 'term' === $kind ) {
				$args = array(
					'taxonomy'   => ! empty( $acf['taxonomy'] ) ? $acf['taxonomy'] : 'category',
					'hide_empty' => false,
					'number'     => 20,
				);
				if ( '' !== $q ) {
					$args['search'] = $q;
				}
				foreach ( (array) get_terms( $args ) as $t ) {
					if ( $t instanceof WP_Term ) {
						$rows[] = array( 'value' => (string) $t->term_id, 'label' => $t->name );
					}
				}
			} else {
				// The site builder put a user picker on this form on purpose
				// (same trust call ACF's own ajax makes); the role filter is
				// the field's, never ours.
				$args = array(
					'number'  => 20,
					'orderby' => 'display_name',
				);
				$may_list = current_user_can( 'list_users' );
				if ( ! $may_list ) {
					// Browsing a directory IS the list_users capability. Without
					// it, scope to accounts the site already attributes publicly,
					// which is the line core draws for author queries — otherwise
					// an empty query pages the whole user table.
					$args['has_published_posts'] = true;
				}
				if ( '' !== $q ) {
					$args['search'] = '*' . $q . '*';
					// Pin the columns. WP_User_Query picks its own set from
					// the search term, and a term containing @ makes it search
					// user_email, which turns a picker into a way of asking
					// whether an address has an account here. user_login is out
					// for the same reason the network user routes refuse a
					// lookup by username: it answers existence questions about
					// a name the picker never shows. Someone who may list users
					// can have core's behaviour.
					if ( ! $may_list ) {
						$args['search_columns'] = array( 'display_name', 'user_nicename' );
					}
				}
				if ( ! empty( $acf['role'] ) ) {
					$args['role__in'] = (array) $acf['role'];
				}
				foreach ( get_users( $args ) as $u ) {
					$rows[] = array( 'value' => (string) $u->ID, 'label' => $u->display_name ? $u->display_name : $u->user_login );
				}
			}
			return rest_ensure_response( $rows );
		},
	) );

	// Values ride the post REST object as `minn_acf` (the Meta Box pattern) —
	// present whether or not the group opted into ACF's own REST exposure.
	foreach ( get_post_types( array( 'show_in_rest' => true ), 'names' ) as $type ) {
		register_rest_field(
			$type,
			'minn_acf',
			array(
				'get_callback'    => function ( $obj ) {
					$id = isset( $obj['id'] ) ? (int) $obj['id'] : 0;
					if ( ! $id || ! current_user_can( 'edit_post', $id ) ) {
						return new stdClass(); // empty object in JSON
					}
					return (object) minn_admin_acf_read_values( $id );
				},
				'update_callback' => function ( $value, $post, $field_name = '', $request = null ) {
					if ( ! $post instanceof WP_Post ) {
						return;
					}
					if ( ! current_user_can( 'edit_post', $post->ID ) ) {
						return;
					}
					if ( is_object( $value ) ) {
						$value = (array) $value;
					}
					if ( ! is_array( $value ) ) {
						return;
					}
					$error = minn_admin_acf_write_values( $post->ID, $value );
					// Never an error from here: the post is already saved, a
					// new one included. The refusal rides on the post's own
					// answer instead (minn_admin_panel_report_held(),
					// the fields tier).
					if ( is_wp_error( $error ) && $request instanceof WP_REST_Request && function_exists( 'minn_admin_panel_held' ) ) {
						minn_admin_panel_held( $request, $error, 'minn_acf' );
					}
				},
				'schema'          => array(
					'description' => __( 'ACF simple field values for Minn Admin.', 'minn-admin' ),
					'type'        => 'object',
					'context'     => array( 'edit' ),
				),
			)
		);
	}
} );

/* ===== ACF options pages (Pro) as settings-only surfaces ===== */

/**
 * Options pages are ACF Pro; the free plugin has no registry to read.
 *
 * @return bool
 */
function minn_admin_acf_options_active() {
	return minn_admin_acf_active() && function_exists( 'acf_get_options_pages' );
}

/**
 * Options pages the current user may manage, keyed by menu slug. Each page
 * declares its own capability (ACF defaults to edit_posts); Minn honors it
 * rather than inventing a gate.
 *
 * @return array
 */
function minn_admin_acf_options_pages_allowed() {
	$out = array();
	foreach ( (array) acf_get_options_pages() as $page ) {
		if ( empty( $page['menu_slug'] ) ) {
			continue;
		}
		// Redirect parents exist only to hold children in the admin menu.
		if ( ! empty( $page['redirect'] ) && ! empty( $page['child_slugs'] ) ) {
			continue;
		}
		// Absent and declared-empty are different answers. ACF always injects
		// a default, so a missing key means the page never said; an empty one
		// was set on purpose (directly or through acf/validate_options_page,
		// the documented way to lock a page down) and ACF passes it straight
		// to add_menu_page, where current_user_can('') denies everyone. Read
		// that as deny rather than as unset, or Minn grants what ACF refuses.
		if ( array_key_exists( 'capability', $page ) && empty( $page['capability'] ) ) {
			continue;
		}
		$cap = ! empty( $page['capability'] ) ? $page['capability'] : 'edit_posts';
		if ( ! current_user_can( $cap ) ) {
			continue;
		}
		$out[ $page['menu_slug'] ] = $page;
	}
	return $out;
}

/**
 * Tab layout for one options page. ACF `tab` fields are the natural tab
 * boundaries: each starts a Minn tab that collects the fields after it (ACF's
 * own semantics); fields before any tab land in a tab named for their group.
 * Ids are positional (tab-0…) — both GET and POST re-derive the same walk, so
 * they stay stable within a schema version.
 *
 * GROUP fields flatten into a titled SECTION: each mappable sub (including
 * repeaters) becomes a tab field that reads and writes through the parent —
 * group raw arrays key by sub KEY, exactly like repeater rows — carrying
 * `_section` (the group label) and `_parent` (the group key). The group's own
 * conditional logic distributes onto every sub (a hidden group hides them all).
 *
 * @param array $page Options page array.
 * @return array[] { id, label, fields (mapped incl. key/_section/_parent), locked }
 */
function minn_admin_acf_options_tabs( $page ) {
	$tabs    = array();
	$current = -1;
	$open    = function ( $label ) use ( &$tabs, &$current ) {
		$tabs[]  = array(
			'label'        => $label,
			'fields'       => array(),
			'locked'       => 0,
			'lockedLabels' => array(),
		);
		$current = count( $tabs ) - 1;
	};
	$lock = function ( $label ) use ( &$tabs, &$current ) {
		$tabs[ $current ]['locked']++;
		$label = trim( wp_strip_all_tags( (string) $label ) );
		if ( '' !== $label ) {
			$tabs[ $current ]['lockedLabels'][] = $label;
		}
	};
	// AND two OR-of-AND conditional trees by distribution: (A|B) AND C
	// becomes (A,C)|(B,C).
	$and_conds = function ( $a, $b ) {
		if ( ! $a ) {
			return $b;
		}
		if ( ! $b ) {
			return $a;
		}
		$out = array();
		foreach ( $a as $ga ) {
			foreach ( $b as $gb ) {
				$out[] = array_merge( (array) $ga, (array) $gb );
			}
		}
		return $out;
	};
	$post_id = ! empty( $page['post_id'] ) ? $page['post_id'] : 'options';
	$groups  = acf_get_field_groups( array( 'options_page' => $page['menu_slug'] ) );
	$terms   = minn_admin_acf_groups_term_writes( $groups );
	// Where ACF reads and writes this page's values: options_{lang} on a
	// multilingual site.
	$acf_id = function_exists( 'acf_get_valid_post_id' ) ? acf_get_valid_post_id( $post_id ) : $post_id;
	foreach ( $groups as $group ) {
		$current = -1;
		foreach ( (array) acf_get_fields( $group ) as $f ) {
			$type = $f['type'] ?? '';
			if ( 'tab' === $type ) {
				$open( $f['label'] );
				continue;
			}
			if ( in_array( $type, MINN_ADMIN_ACF_CHROME_TYPES, true ) ) {
				continue;
			}
			$gate = minn_admin_acf_gate( $f, $acf_id );
			if ( $current < 0 ) {
				$open( $group['title'] );
			}
			if ( '' !== $gate ) {
				// A hidden field is counted but never named: the site chose
				// to keep it from this user, label included.
				$lock( 'hide' === $gate ? '' : ( $f['label'] ?? '' ) );
				continue;
			}
			// A group goes back whole on any edit of its subs, so it answers
			// for everything inside it.
			if ( minn_admin_acf_wp_admin_only( $f, $acf_id, $terms ) ) {
				$lock( $f['label'] ?? '' );
				continue;
			}
			$cond = ! empty( $f['conditional_logic'] ) && is_array( $f['conditional_logic'] ) ? $f['conditional_logic'] : null;
			if ( 'group' === $type ) {
				// Recursive flatten: a group inside a group is still a
				// namespace — its subs join the top group's SECTION with
				// prefixed labels ("Bar · Title"), and `_path` records the
				// group-key chain the read/write descend. Group labels can
				// carry admin-screen markup (dashicons spans); section and
				// prefix text is plain.
				$section = trim( wp_strip_all_tags( (string) $f['label'] ) );
				$flatten = function ( $sub_fields, $path, $prefix, $inherited ) use ( &$flatten, &$tabs, &$current, $and_conds, $lock, $f, $section ) {
					foreach ( (array) $sub_fields as $sub ) {
						if ( in_array( $sub['type'] ?? '', MINN_ADMIN_ACF_CHROME_TYPES, true ) ) {
							continue;
						}
						$sgate = minn_admin_acf_gate( $sub );
						if ( '' !== $sgate ) {
							$lock( 'hide' === $sgate ? '' : ( $sub['label'] ?? '' ) );
							continue;
						}
						$scond = $and_conds( $inherited, ! empty( $sub['conditional_logic'] ) && is_array( $sub['conditional_logic'] ) ? $sub['conditional_logic'] : null );
						if ( 'group' === ( $sub['type'] ?? '' ) && count( $path ) < 4 ) {
							$glabel = trim( wp_strip_all_tags( (string) ( $sub['label'] ?? '' ) ) );
							$flatten(
								$sub['sub_fields'] ?? array(),
								array_merge( $path, array( $sub['key'] ) ),
								$prefix . ( '' !== $glabel ? $glabel . ' · ' : '' ),
								$scond
							);
							continue;
						}
						$stype = $sub['type'] ?? '';
						if ( 'repeater' === $stype ) {
							$m = minn_admin_acf_map_repeater( $sub );
						} elseif ( 'flexible_content' === $stype ) {
							$m = minn_admin_acf_map_flex( $sub );
						} else {
							$m = minn_admin_acf_map_field( $sub );
						}
						if ( ! $m ) {
							$lock( $prefix . ( $sub['label'] ?? '' ) );
							continue;
						}
						$m['label']    = $prefix . $m['label'];
						$m['_cond']    = $scond;
						$m['_section'] = $section;
						$m['_parent']  = $f['key'];
						$m['_path']    = $path;
						$tabs[ $current ]['fields'][] = $m;
					}
				};
				$flatten( $f['sub_fields'] ?? array(), array( $f['key'] ), '', $cond );
				continue;
			}
			if ( 'repeater' === $type || 'flexible_content' === $type ) {
				$rep = 'repeater' === $type ? minn_admin_acf_map_repeater( $f ) : minn_admin_acf_map_flex( $f );
				if ( ! $rep ) {
					$lock( $f['label'] ?? '' );
					continue;
				}
				$rep['_cond']    = $cond;
				$rep['_section'] = '';
				$rep['_parent']  = null;
				$tabs[ $current ]['fields'][] = $rep;
				continue;
			}
			$simple = minn_admin_acf_map_field( $f );
			if ( ! $simple ) {
				$lock( $f['label'] ?? '' );
				continue;
			}
			$simple['_cond']    = $cond;
			$simple['_section'] = '';
			$simple['_parent']  = null;
			$tabs[ $current ]['fields'][] = $simple;
		}
	}
	// Conditional logic: live (`cond`, rule fields = keys — options controls
	// already key by field key) when every controller sits on the SAME tab;
	// otherwise a one-time evaluation against stored values, hiding the
	// field like ACF's own screen would. A flattened group sub's stored
	// value reads through its parent.
	$stored = function ( $key ) use ( $post_id ) {
		$acf = acf_get_field( $key );
		if ( $acf && ! empty( $acf['parent'] ) ) {
			$parent = acf_get_field( $acf['parent'] );
			if ( $parent && 'group' === ( $parent['type'] ?? '' ) ) {
				$praw = get_field( $parent['key'], $post_id, false );
				return is_array( $praw ) && array_key_exists( $key, $praw ) ? $praw[ $key ] : null;
			}
		}
		return get_field( $key, $post_id, false );
	};
	foreach ( $tabs as $ti => $tab ) {
		$keys = array();
		foreach ( $tab['fields'] as $f ) {
			$keys[ $f['key'] ] = true;
		}
		$fields = array();
		foreach ( $tab['fields'] as $f ) {
			$cond = $f['_cond'];
			unset( $f['_cond'] );
			if ( $cond ) {
				$same_tab = true;
				foreach ( $cond as $rules ) {
					foreach ( (array) $rules as $rule ) {
						if ( ! isset( $keys[ $rule['field'] ?? '' ] ) ) {
							$same_tab = false;
						}
					}
				}
				if ( $same_tab ) {
					$f['cond'] = array_map( function ( $rules ) {
						return array_map( function ( $rule ) {
							return array(
								'f'  => (string) $rule['field'],
								'op' => isset( $rule['operator'] ) ? (string) $rule['operator'] : '==',
								'v'  => isset( $rule['value'] ) ? (string) $rule['value'] : '',
							);
						}, (array) $rules );
					}, $cond );
				} elseif ( ! minn_admin_acf_eval_cond( $cond, $stored ) ) {
					continue;
				}
			}
			$fields[] = $f;
		}
		$tabs[ $ti ]['fields'] = $fields;
	}
	$out = array();
	foreach ( $tabs as $tab ) {
		if ( ! $tab['fields'] && ! $tab['locked'] ) {
			continue;
		}
		$tab['id'] = 'tab-' . count( $out );
		$out[]     = $tab;
	}
	return $out;
}

/**
 * The wp-admin URL for an options page (its locked-fields link-out).
 *
 * @param array $page Options page array.
 * @return string
 */
function minn_admin_acf_options_admin_url( $page ) {
	$parent = ! empty( $page['parent_slug'] ) ? (string) $page['parent_slug'] : '';
	$base   = ( $parent && false !== strpos( $parent, '.php' ) ) ? $parent : 'admin.php';
	return admin_url( $base . '?page=' . rawurlencode( $page['menu_slug'] ) );
}

/**
 * One options-page tab as the settings tier offers it, or every tab of the
 * page (null) for a save from PHP; null for a tab the page does not have.
 * Values key by ACF field KEY (unique and unambiguous across groups).
 * Flattened ACF group fields render as their own titled sections; the
 * tab-level locked count rides the last section. Each field carries its
 * mapped ACF field as `_acf`, for the read and the write.
 *
 * @param array       $page   Options page array.
 * @param string|null $tab_id Positional tab id, or null for the whole page.
 * @return array|null { groups, adminUrl }
 */
function minn_admin_acf_options_layout( $page, $tab_id ) {
	$picked = array();
	foreach ( minn_admin_acf_options_tabs( $page ) as $t ) {
		if ( null === $tab_id || $t['id'] === $tab_id ) {
			$picked[] = $t;
		}
	}
	if ( ! $picked && null !== $tab_id ) {
		return null;
	}
	$groups = array();
	foreach ( $picked as $tab ) {
		$sections = array();
		foreach ( $tab['fields'] as $f ) {
			$sf = array(
				'key'   => $f['key'],
				'label' => $f['label'],
				'type'  => 'true_false' === $f['type'] ? 'toggle'
					: ( in_array( $f['type'], array( 'select', 'radio' ), true ) ? 'select'
					: ( in_array( $f['type'], array( 'number', 'range' ), true ) ? 'number'
					: ( in_array( $f['type'], array( 'textarea', 'wysiwyg', 'gallery', 'image', 'file', 'link', 'multicheck', 'date', 'datetime', 'time', 'suggest', 'relation', 'rows', 'flex', 'color_picker' ), true ) ? $f['type'] : 'text' ) ) ),
			);
			if ( 'rows' === $sf['type'] ) {
				$sf['subfields'] = $f['subfields'];
				$sf['subLocked'] = $f['subLocked'];
			}
			if ( 'flex' === $sf['type'] ) {
				$sf['layouts'] = $f['layouts'];
			}
			if ( ! empty( $f['route'] ) ) {
				$sf['route'] = $f['route'];
			}
			if ( ! empty( $f['cond'] ) ) {
				$sf['cond'] = $f['cond'];
			}
			if ( in_array( $sf['type'], array( 'select', 'multicheck' ), true ) ) {
				$sf['options'] = array();
				foreach ( (array) ( $f['choices'] ?? array() ) as $value => $label ) {
					$sf['options'][] = array( (string) $value, (string) $label );
				}
			}
			$sf['_acf'] = $f;
			$sec_key    = (string) ( $f['_parent'] ? $f['_parent'] : '' );
			if ( ! isset( $sections[ $sec_key ] ) ) {
				$sections[ $sec_key ] = array(
					'title'  => (string) ( $f['_section'] ?? '' ),
					'fields' => array(),
					'locked' => 0,
				);
			}
			$sections[ $sec_key ]['fields'][] = $sf;
		}
		$tab_groups = array_values( $sections );
		if ( ! $tab_groups ) {
			$tab_groups = array( array( 'title' => '', 'fields' => array(), 'locked' => 0 ) );
		}
		$tab_groups[ count( $tab_groups ) - 1 ]['locked'] = $tab['locked'];
		if ( ! empty( $tab['lockedLabels'] ) ) {
			// Name what the count hides — "1 advanced setting" alone reads as a
			// bug when the tab's whole content is one flexible-content builder.
			$tab_groups[ count( $tab_groups ) - 1 ]['lockedLabels'] = array_values( array_unique( $tab['lockedLabels'] ) );
		}
		$groups = array_merge( $groups, $tab_groups );
	}
	return array(
		'groups'   => $groups,
		'adminUrl' => minn_admin_acf_options_admin_url( $page ),
	);
}

/**
 * A mapped field's raw stored value at its home: the field itself, or its
 * place inside a group (the group-key chain past the top parent).
 *
 * @param array      $f       Mapped field.
 * @param string|int $post_id Where the page stores its values.
 * @return mixed
 */
function minn_admin_acf_options_stored( $f, $post_id ) {
	if ( empty( $f['_parent'] ) ) {
		return minn_admin_acf_raw_value( $f, $post_id );
	}
	$node = get_field( $f['_parent'], $post_id, false );
	foreach ( array_slice( (array) ( $f['_path'] ?? array( $f['_parent'] ) ), 1 ) as $step ) {
		$node = is_array( $node ) && isset( $node[ $step ] ) ? $node[ $step ] : null;
	}
	return is_array( $node ) && array_key_exists( $f['key'], $node ) ? $node[ $f['key'] ] : null;
}

/**
 * A mapped field's value as the page shows it.
 *
 * @param array $f    Mapped field.
 * @param array $page Options page array.
 * @return mixed
 */
function minn_admin_acf_options_read( $f, $page ) {
	$v = minn_admin_acf_options_stored( $f, ! empty( $page['post_id'] ) ? $page['post_id'] : 'options' );
	if ( 'rows' === $f['type'] ) {
		return minn_admin_acf_rows_out( $f, $v );
	}
	if ( 'flex' === $f['type'] ) {
		return minn_admin_acf_flex_out( $f, $v );
	}
	return minn_admin_acf_value_out( $f, $v );
}

/**
 * ACF's own parsing of every changed value, before anything is written: the
 * shared value_in layer coerces each to ACF's stored shape. A value the
 * parser refuses refuses the save with a 400 naming its fields (the settings
 * tier writes nothing then).
 *
 * @param array $page    Options page array.
 * @param array $changes Changed values, by field key.
 * @param array $fields  Their fields, by the same key.
 * @return array|WP_Error Parsed values to write, by field key.
 */
function minn_admin_acf_options_parse( $page, $changes, $fields ) {
	$post_id = ! empty( $page['post_id'] ) ? $page['post_id'] : 'options';
	$writes  = array();
	$refused = array();
	$why     = array();
	foreach ( $changes as $key => $v ) {
		$f = $fields[ $key ]['_acf'];
		if ( 'rows' === $f['type'] || 'flex' === $f['type'] ) {
			// Rows need their stored rows for the __idx merge.
			$v = 'rows' === $f['type']
				? minn_admin_acf_rows_in( $f, $v, minn_admin_acf_options_stored( $f, $post_id ), 'options' )
				: minn_admin_acf_flex_in( $f, $v, minn_admin_acf_options_stored( $f, $post_id ), 'options' );
			if ( null === $v ) {
				$refused[] = $f; // not a list of rows at all
				continue;
			}
			$v = minn_admin_acf_links_upgraded( minn_admin_acf_definition( $f ), $v );
		} else {
			$stored = minn_admin_acf_options_stored( $f, $post_id );
			$sent   = $v;
			$v      = minn_admin_acf_value_in( $f, $v, 'options' );
			if ( null === $v ) {
				// The parser's refusal, not the relational keep below (which
				// answers null for a withheld id, and is no refusal).
				$refused[] = $f;
				continue;
			}
			$v = minn_admin_acf_relation_preserve( $f, $v, $stored, $sent );
			$v = minn_admin_acf_choices_keep( $f, $v, $stored );
		}
		if ( null === $v ) {
			continue; // invalid input never clobbers a stored value
		}
		// ACF's options page saves nothing when a value fails its validation.
		$invalid = minn_admin_acf_invalid( $f, $v );
		if ( '' !== $invalid ) {
			$refused[]                 = $f;
			$why[ (string) $f['key'] ] = $invalid;
			continue;
		}
		$writes[ $key ] = $v;
	}
	if ( $refused ) {
		$message = __( 'That value was not accepted, so the stored one was kept.', 'minn-admin' );
		$named   = array();
		$names   = array();
		foreach ( $refused as $f ) {
			$label   = isset( $f['label'] ) && '' !== (string) $f['label'] ? (string) $f['label'] : (string) $f['key'];
			$names[] = $label;
			$named[] = array( 'key' => (string) $f['key'], 'label' => $label, 'message' => $why[ (string) $f['key'] ] ?? $message );
		}
		return new WP_Error(
			'minn_acf_options_refused',
			sprintf(
				/* translators: %s: comma-separated field names. */
				_n( 'Nothing was saved: %s has a value the field does not accept.', 'Nothing was saved: %s have values the fields do not accept.', count( $named ), 'minn-admin' ),
				implode( ', ', $names )
			),
			array( 'status' => 400, 'fields' => $named )
		);
	}
	return $writes;
}

/**
 * Write parsed values through ACF's own setter. Flattened group subs collect
 * into ONE parent write each: the stored group array is the base, edited
 * subs overlay it, so unmapped subs survive untouched (the repeater-merge
 * discipline, at group scale).
 *
 * @param array $page   Options page array.
 * @param array $writes Parsed values, by field key.
 * @param array $fields Their fields, by the same key.
 * @return true
 */
function minn_admin_acf_options_write( $page, $writes, $fields ) {
	$post_id        = ! empty( $page['post_id'] ) ? $page['post_id'] : 'options';
	$parent_updates = array(); // top group key => [ { path (past the top), key, value } ]
	foreach ( $writes as $key => $v ) {
		$f = $fields[ $key ]['_acf'];
		if ( ! empty( $f['_parent'] ) ) {
			$parent_updates[ $f['_parent'] ][] = array(
				'path'  => array_slice( (array) ( $f['_path'] ?? array( $f['_parent'] ) ), 1 ),
				'key'   => $key,
				'value' => $v,
			);
		} else {
			minn_admin_acf_raw_update( $f, $v, $post_id );
		}
	}
	// One write per top-level group: the stored array is the base, each
	// edited sub set at its nested home (group arrays created as needed),
	// so subs Minn cannot render survive untouched.
	foreach ( $parent_updates as $gkey => $edits ) {
		$base = get_field( $gkey, $post_id, false );
		$base = is_array( $base ) ? $base : array();
		foreach ( $edits as $edit ) {
			$ref = &$base;
			foreach ( $edit['path'] as $step ) {
				if ( ! isset( $ref[ $step ] ) || ! is_array( $ref[ $step ] ) ) {
					$ref[ $step ] = array();
				}
				$ref = &$ref[ $step ];
			}
			$ref[ $edit['key'] ] = $edit['value'];
			unset( $ref );
		}
		// The group goes back whole through ACF, so an old-shape link
		// anywhere in it goes in the shape ACF's own form posts.
		$base = minn_admin_acf_links_upgraded( minn_admin_acf_definition( array( 'key' => $gkey ) ), $base );
		// Through the one writer, which slashes for ACF's unslashing store.
		minn_admin_acf_raw_update( array( 'key' => $gkey ), $base, $post_id );
	}
	return true;
}

/**
 * Save edited values from PHP, over every tab of the page, through the
 * settings tier's checks (the same path the tab's POST takes).
 *
 * @param array $page   Options page array.
 * @param array $values Field key => value.
 * @return true|WP_Error
 */
function minn_admin_acf_options_save( $page, $values ) {
	return minn_admin_settings_save( 'acf-options', array( 'values' => (array) $values ), array( 'page' => $page, 'tab' => null ) );
}

/**
 * Group options pages into their ACF parent MENUS, so a "Site Options"
 * parent with four child pages is ONE sidebar item, not four (ACF's own
 * admin shows exactly one).
 *
 * Two registration shapes exist in the wild, both handled: the documented
 * one (children carry parent_slug = the redirect parent's slug), and the
 * first-child one (ACF re-parents children onto the FIRST child's slug,
 * while the real parent floats as a fieldless redirect page registered just
 * before it — the menu label). The anchor is whatever slug other pages name
 * as their parent; core-menu parents ('themes.php'…) never group.
 *
 * @return array{menus: array, standalone: array} menus: anchor => { label,
 *         members (allowed page slugs, registration order) }.
 */
function minn_admin_acf_options_menu_map() {
	static $map = null;
	if ( null !== $map ) {
		return $map;
	}
	$all     = (array) acf_get_options_pages();
	$allowed = minn_admin_acf_options_pages_allowed();
	$anchors = array();
	foreach ( $all as $slug => $p ) {
		$parent = isset( $p['parent_slug'] ) ? (string) $p['parent_slug'] : '';
		if ( '' === $parent || false !== strpos( $parent, '.php' ) || ! isset( $all[ $parent ] ) ) {
			continue;
		}
		$anchors[ $parent ] = true;
	}
	$menus = array();
	$used  = array();
	foreach ( array_keys( $anchors ) as $anchor ) {
		$members = array();
		foreach ( $all as $slug => $p ) {
			$parent = isset( $p['parent_slug'] ) ? (string) $p['parent_slug'] : '';
			if ( $slug !== $anchor && $parent !== $anchor ) {
				continue;
			}
			$used[ $slug ] = true; // grouped even when cap-filtered for this user
			if ( isset( $allowed[ $slug ] ) ) {
				$members[] = $slug;
			}
		}
		if ( ! $members ) {
			continue;
		}
		// The menu label. Documented shape: the anchor IS the fieldless
		// redirect parent — its title is the label. First-child shape: the
		// real parent floats as a redirect page whose menu_slug ACF has
		// REWRITTEN to point at the anchor (its registry KEY keeps the
		// original slug) — that pointer is the link, and its title is the
		// menu's name.
		$label = ! empty( $all[ $anchor ]['page_title'] ) ? $all[ $anchor ]['page_title'] : $anchor;
		foreach ( $all as $key => $p ) {
			if ( $key !== $anchor && ! empty( $p['redirect'] ) && $anchor === (string) ( $p['menu_slug'] ?? '' ) ) {
				$label = ! empty( $p['page_title'] ) ? $p['page_title'] : $label;
				$used[ $key ] = true;
				break;
			}
		}
		$menus[ $anchor ] = array(
			'label'   => $label,
			'members' => $members,
		);
	}
	$standalone = array();
	foreach ( $allowed as $slug => $p ) {
		if ( empty( $used[ $slug ] ) ) {
			$standalone[] = $slug;
		}
	}
	$map = array(
		'menus'      => $menus,
		'standalone' => $standalone,
	);
	return $map;
}

/**
 * Merged tab list for one menu: each member page's tabs in registration
 * order, re-numbered positionally. A single-tab member's tab takes the
 * PAGE's name (it reads as the menu item it was); multi-tab members keep
 * their own tab labels. Each tab remembers its member page and the
 * member-local id so GET/POST can delegate.
 *
 * @param string $anchor Menu anchor slug.
 * @return array[]
 */
function minn_admin_acf_options_menu_tabs( $anchor ) {
	$map  = minn_admin_acf_options_menu_map();
	$menu = isset( $map['menus'][ $anchor ] ) ? $map['menus'][ $anchor ] : null;
	if ( ! $menu ) {
		return array();
	}
	$allowed = minn_admin_acf_options_pages_allowed();
	$out     = array();
	foreach ( $menu['members'] as $slug ) {
		$page   = $allowed[ $slug ];
		$tabs   = minn_admin_acf_options_tabs( $page );
		$single = 1 === count( $tabs );
		foreach ( $tabs as $t ) {
			$t['_page'] = $slug;
			$t['_ptab'] = $t['id'];
			if ( $single && ! empty( $page['page_title'] ) ) {
				$t['label'] = $page['page_title'];
			}
			$t['id'] = 'tab-' . count( $out );
			$out[]   = $t;
		}
	}
	return $out;
}

/**
 * The anchor standing for "every options page on this site", merged into one
 * surface. Not a real ACF slug: ACF's own slugs are what the members use.
 */
const MINN_ADMIN_ACF_OPTIONS_ALL = '__minn_options__';

/**
 * Every allowed options page's tabs, merged into ONE strip.
 *
 * ACF options pages are registered independently, so a site with three of
 * them used to put three items in Minn's sidebar — options bleeding into
 * top-level navigation, which is not how anyone thinks about them (and not
 * what ACF's own admin does with a parent menu). One "Site Options" item
 * holds them all, each page contributing its tabs the way a parent menu's
 * children already do.
 *
 * Menu members come first, in menu order, so a parent's children stay
 * together; standalone pages follow. A page with a single tab is named for
 * the PAGE, since its own tab label ("General") would say nothing about
 * which page it came from.
 *
 * @return array[] Merged tabs, each carrying _page and _ptab.
 */
function minn_admin_acf_options_all_tabs() {
	$map     = minn_admin_acf_options_menu_map();
	$allowed = minn_admin_acf_options_pages_allowed();
	$slugs   = array();
	foreach ( $map['menus'] as $menu ) {
		foreach ( $menu['members'] as $slug ) {
			$slugs[] = $slug;
		}
	}
	foreach ( $map['standalone'] as $slug ) {
		$slugs[] = $slug;
	}
	$out = array();
	foreach ( $slugs as $slug ) {
		if ( ! isset( $allowed[ $slug ] ) ) {
			continue;
		}
		$page   = $allowed[ $slug ];
		$tabs   = minn_admin_acf_options_tabs( $page );
		$single = 1 === count( $tabs );
		foreach ( $tabs as $t ) {
			$t['_page'] = $slug;
			$t['_ptab'] = $t['id'];
			if ( $single && ! empty( $page['page_title'] ) ) {
				$t['label'] = $page['page_title'];
			}
			$t['id'] = 'tab-' . count( $out );
			$out[]   = $t;
		}
	}
	return $out;
}

/**
 * Resolve a merged tab id from the all-pages strip.
 *
 * @param string $tab_id Merged tab id.
 * @return array|null { page (array), tab (member-local id) }
 */
function minn_admin_acf_options_all_target( $tab_id ) {
	$allowed = minn_admin_acf_options_pages_allowed();
	foreach ( minn_admin_acf_options_all_tabs() as $t ) {
		if ( $t['id'] === $tab_id && isset( $allowed[ $t['_page'] ] ) ) {
			return array(
				'page' => $allowed[ $t['_page'] ],
				'tab'  => $t['_ptab'],
			);
		}
	}
	return null;
}

/**
 * Resolve one merged tab id to its member page + member-local tab id.
 *
 * @param string $anchor Menu anchor slug.
 * @param string $tab_id Merged tab id.
 * @return array|null { page (array), tab (member-local id) }
 */
function minn_admin_acf_options_menu_target( $anchor, $tab_id ) {
	$allowed = minn_admin_acf_options_pages_allowed();
	foreach ( minn_admin_acf_options_menu_tabs( $anchor ) as $t ) {
		if ( $t['id'] === $tab_id && isset( $allowed[ $t['_page'] ] ) ) {
			return array(
				'page' => $allowed[ $t['_page'] ],
				'tab'  => $t['_ptab'],
			);
		}
	}
	return null;
}

// Option pages gather under the shared Site options item rather than
// claiming their own place in the sidebar; see adapters/option-pages.php.
add_filter( 'minn_admin_option_pages', function ( $pages ) {
	if ( ! minn_admin_acf_options_active() ) {
		return $pages;
	}
	$allowed = minn_admin_acf_options_pages_allowed();
	$tabs    = minn_admin_acf_options_all_tabs();
	if ( ! $tabs || ! $allowed ) {
		return $pages;
	}
	// ACF's pages arrive already merged into one tab list, each tab knowing
	// the page it came from, so they contribute as one entry: the shared
	// surface names a single-tab entry after itself, and ACF's own naming
	// (a page title for a one-tab page) already ran on the way here.
	$map     = minn_admin_acf_options_menu_map();
	$sources = array();
	foreach ( $tabs as $t ) {
		$sources[ $t['_page'] ] = true;
	}
	$label = '';
	if ( 1 === count( $sources ) ) {
		$only  = $allowed[ key( $sources ) ];
		$label = ! empty( $only['page_title'] ) ? $only['page_title'] : $only['menu_slug'];
	} else {
		foreach ( $map['menus'] as $menu ) {
			// A parent menu that covers every page keeps its own name.
			if ( count( $menu['members'] ) === count( $sources ) ) {
				$label = $menu['label'];
			}
		}
	}
	if ( '' === $label ) {
		$label = __( 'Site Options', 'minn-admin' );
	}
	$first    = $allowed[ key( $sources ) ];
	$tab_list = array();
	foreach ( $tabs as $t ) {
		// Each tab names the options page it came from, so a menu tool
		// hiding that page hides the tab.
		$tab_list[] = array( 'id' => $t['id'], 'label' => $t['label'], 'adminPage' => $t['_page'] );
	}
	$pages[] = array(
		'id'     => 'acf:options',
		'label'  => $label,
		'source' => 'ACF',
		'plugin' => array( 'advanced-custom-fields-pro', 'advanced-custom-fields', 'secure-custom-fields' ),
		// Every page here already passed pages_allowed for this user, and each
		// tab's data is capability-filtered again at request time.
		'cap'    => ! empty( $first['capability'] ) ? $first['capability'] : 'edit_posts',
		'tabs'   => $tab_list,
		'route'  => 'minn-admin/v1/acf/options/' . rawurlencode( MINN_ADMIN_ACF_OPTIONS_ALL ) . '/{tab}',
	);
	return $pages;
} );

/**
 * What an options-page route addresses: a standalone allowed page, or a menu
 * anchor (or every page at once) whose merged tab id delegates to the member
 * page owning it, its own capability already filtered through pages_allowed.
 *
 * @param WP_REST_Request $req Request.
 * @return array|null { page (array), tab (member-local id) }
 */
function minn_admin_acf_options_resolve( WP_REST_Request $req ) {
	$pages = minn_admin_acf_options_pages_allowed();
	$slug  = rawurldecode( Minn_Admin::path_param( $req, 'page' ) );
	$tab   = Minn_Admin::path_param( $req, 'tab' );
	if ( MINN_ADMIN_ACF_OPTIONS_ALL === $slug ) {
		return minn_admin_acf_options_all_target( $tab );
	}
	$map = minn_admin_acf_options_menu_map();
	if ( isset( $map['menus'][ $slug ] ) ) {
		return minn_admin_acf_options_menu_target( $slug, $tab );
	}
	return isset( $pages[ $slug ] ) ? array(
		'page' => $pages[ $slug ],
		'tab'  => $tab,
	) : null;
}

minn_admin_settings( 'acf-options', array(
	'route'    => 'acf/options/(?P<page>[A-Za-z0-9_%.\-]+)/(?P<tab>tab-\d+)',
	'active'   => 'minn_admin_acf_options_active',
	// Allowed pages already filter by each page's own capability.
	'gate'     => function ( WP_REST_Request $req ) {
		return null !== minn_admin_acf_options_resolve( $req );
	},
	'target'   => 'minn_admin_acf_options_resolve',
	'layout'   => function ( $ctx ) {
		return minn_admin_acf_options_layout( $ctx['page'], $ctx['tab'] );
	},
	'read'     => function ( $field, $ctx ) {
		return minn_admin_acf_options_read( $field['_acf'], $ctx['page'] );
	},
	'validate' => function ( $changes, $fields, $ctx ) {
		return minn_admin_acf_options_parse( $ctx['page'], $changes, $fields );
	},
	// ACF stores an options page through the options API (or post meta for a
	// page given a post id); the tier puts a hidden key sent back to its
	// credential either way, only where the page was shown it.
	'restore'  => true,
	'write'    => function ( $writes, $fields, $ctx ) {
		return minn_admin_acf_options_write( $ctx['page'], $writes, $fields );
	},
) );
