<?php
/**
 * Bundled adapter: WPCode (Insert Headers and Footers).
 *
 * WPCode stores snippets as a private CPT (`wpcode`) with no public REST surface,
 * so this is the shim pattern (same idea as Gravity SMTP / Stream): a thin
 * minn-admin/v1/wpcode collection over WPCode_Snippet, plus a Snippets surface
 * that matches the Code Snippets UX (list, edit, toggle, create, delete).
 *
 * @package minn-admin
 */

defined( 'ABSPATH' ) || exit;

// The library connection (its auth key and the secret that signs the
// library's requests to this site), and the licence key and one-time token
// the Lite-to-Pro upgrade keeps while it runs. WPCode shows none of them.
minn_admin_secrets( 'insert-headers-and-footers', array( 'options' => array( 'wpcode_library_api_auth', 'wpcode_connect', 'wpcode_connect_token' ) ) );

/**
 * WPCode's "AI & Automation Access" switch (off by default) for its
 * snippets and site-wide code: while it is off WPCode registers no write
 * ability, so nothing but its own nonce-checked screens can create, change,
 * turn on or off a snippet. Minn's routes are REST, so a write that is not
 * a browser session (an Application Password, or a request with no valid
 * wp_rest nonce) is refused the same way while the switch is off. Builds
 * without the switch wrote for their screen's capability alone.
 *
 * @param WP_REST_Request $request The write.
 * @return WP_Error|null
 */
function minn_admin_wpcode_authoring_refused( WP_REST_Request $request ) {
	if ( ! class_exists( 'WPCode_Abilities_API' ) || ! method_exists( 'WPCode_Abilities_API', 'write_enabled' ) || WPCode_Abilities_API::write_enabled() ) {
		return null;
	}
	if ( Minn_Admin_REST::browser_session( $request ) ) {
		return null;
	}
	return new WP_Error(
		'minn_wpcode_automation_off',
		__( 'Adding, editing, turning on or off and deleting snippets with an Application Password or another sign-in that is not a browser session is turned off on this site. An administrator can allow it in WPCode settings (AI & Automation Access).', 'minn-admin' ),
		array( 'status' => 403 )
	);
}

/**
 * WPCode's own per-code-type capability for a submitted type.
 *
 * WPCode Pro grades snippet authoring by what the code can DO —
 * wpcode_edit_text_snippets (text/blocks), wpcode_edit_html_snippets
 * (HTML/JS/CSS), wpcode_edit_php_snippets (PHP and everything else) — and its
 * own save listener resolves the required capability FROM THE SUBMITTED
 * code_type before allowing the write (class-wpcode-admin-page-snippet-manager).
 * Checking only the flat wpcode_edit_snippets lets a user provisioned for
 * markup submit code_type=php and author executable PHP.
 *
 * On Lite the graded caps map down to wpcode_edit_snippets, so this is a no-op.
 */
function minn_admin_wpcode_can_type( $code_type ) {
	$required = '';
	if ( class_exists( 'WPCode_Access' ) && method_exists( 'WPCode_Access', 'capability_for_code_type' ) ) {
		$required = (string) WPCode_Access::capability_for_code_type( $code_type );
	}
	return current_user_can( $required ?: 'wpcode_edit_snippets' );
}

/**
 * Does WPCode EXECUTE this code type?
 *
 * WPCode runs two types, not one: class-wpcode-snippet.php's
 * run_activation_checks() declares array( 'php', 'universal' ), and the
 * universal handler is documented as taking "both HTML and PHP at the same
 * time in the same way you can write both in a .php file". Matching the
 * literal 'php' let code_type=universal author executable PHP on a site that
 * had turned dashboard code editing off.
 *
 * Anything not on the known-inert list counts as executing, so a type WPCode
 * adds later is refused under DISALLOW_FILE_EDIT until it is classified here
 * rather than silently allowed. The Pro-only WPCode_Access mapper resolving a
 * type to the PHP tier is treated as executing too; it does not exist in the
 * free plugin, which is why it cannot be the only signal.
 *
 * @param string $code_type WPCode code type.
 * @return bool
 */
function minn_admin_wpcode_type_executes( $code_type ) {
	$inert = array( 'html', 'text', 'css', 'js', 'scss', 'blocks' );
	if ( in_array( (string) $code_type, $inert, true ) ) {
		return false;
	}
	return true;
}

/**
 * Does WPCode EXECUTE snippets parked at this LOCATION, whatever their type?
 *
 * The code type decides how a snippet is authored; the LOCATION TERM decides
 * which runner picks it up, and the two are not connected. WPCode groups every
 * published snippet by its wpcode_location term with no code_type filter at all
 * (WPCode_Auto_Insert_Type::load_all_snippets_for_type), and
 * WPCode_Auto_Insert_Everywhere::run_snippets() concatenates get_code() for the
 * buckets below and hands the result to safe_execute_php() -> eval().
 *
 * So a snippet stored as `text` -- the one type authored without unfiltered_html,
 * because its bytes are kses-filtered rather than executed -- runs as PHP the
 * moment it sits at one of these locations. Guarding on code_type alone reads the
 * request's claim about itself and ignores where the bytes actually land.
 *
 * `on_demand` is included even though no runner consumes it: it is one PUT away
 * from a running bucket, and admitting it would leave a parked payload that a
 * later retarget starts.
 *
 * @param string $location WPCode location slug.
 * @return bool
 */
function minn_admin_wpcode_location_executes( $location ) {
	return in_array(
		(string) $location,
		array( 'everywhere', 'admin_only', 'frontend_only', 'frontend_cl', 'on_demand' ),
		true
	);
}

/**
 * Whether a location has an actual auto-runner consuming it. This is the
 * executing set MINUS `on_demand`: WPCode's run_snippets() collects
 * everywhere / admin_only / frontend_only / frontend_cl and never
 * on_demand, so a snippet parked at on_demand is inert until something
 * calls it. Distinct from location_executes(), which counts on_demand as
 * executing on purpose (a parked payload is guarded as PHP). Used only to
 * judge whether a RETARGET starts execution: moving from a no-runner
 * bucket into a runner one does, moving the other way does not.
 *
 * @param string $location WPCode location slug.
 * @return bool
 */
function minn_admin_wpcode_location_has_runner( $location ) {
	return in_array(
		(string) $location,
		array( 'everywhere', 'admin_only', 'frontend_only', 'frontend_cl' ),
		true
	);
}

/**
 * Save a WPCode snippet whose title and code were slashed for storage.
 *
 * WPCode_Snippet::save() hands the code to wp_insert_post(), which unslashes,
 * so the model must hold it slashed. When the snippet is active, save() also
 * test-runs the code, and WPCode's PHP and universal runners unslash it for
 * that test only when told the code is slashed
 * (WPCode_Snippet_Execute_PHP::prepare_snippet_output). Without that the test
 * ran the slashed code, hit a parse error and saved the snippet switched off.
 * WPCode's own form says so through set_activation_code_slashed() around its
 * save; older releases read their form field from $_POST instead. Do both for
 * the length of the save.
 *
 * @param WPCode_Snippet $snippet Snippet holding slashed code.
 * @return int|false Snippet id, or false.
 */
function minn_admin_wpcode_save_slashed( $snippet ) {
	// phpcs:disable WordPress.Security.NonceVerification.Missing
	$had = array_key_exists( 'wpcode_snippet_code', $_POST );
	$was = $had ? $_POST['wpcode_snippet_code'] : null;
	$_POST['wpcode_snippet_code'] = (string) $snippet->get_code();
	$exec = function_exists( 'wpcode' ) && isset( wpcode()->execute ) && method_exists( wpcode()->execute, 'set_activation_code_slashed' )
		? wpcode()->execute
		: null;
	if ( $exec ) {
		$exec->set_activation_code_slashed( true );
	}
	try {
		return $snippet->save();
	} finally {
		if ( $exec ) {
			$exec->set_activation_code_slashed( false );
		}
		if ( $had ) {
			$_POST['wpcode_snippet_code'] = $was;
		} else {
			unset( $_POST['wpcode_snippet_code'] );
		}
	}
	// phpcs:enable WordPress.Security.NonceVerification.Missing
}

/**
 * The locations Minn offers for a given code type.
 *
 * WPCode's own form filters the location list by type in JavaScript; the REST
 * layer does not, and neither did this adapter -- it served one flat list, PHP
 * buckets included, for every type, with `everywhere` as the default. Pair the
 * vocabularies so the UI cannot offer a markup type a bucket that would execute
 * it, and so an unknown slug never reaches wp_set_post_terms (wpcode_location is
 * non-hierarchical, so it silently CREATES whatever slug it is handed).
 *
 * @param string $code_type WPCode code type.
 * @return string[] Allowed location slugs.
 */
function minn_admin_wpcode_locations_for_type( $code_type ) {
	$exec = array( 'everywhere', 'admin_only', 'frontend_only', 'frontend_cl', 'on_demand' );
	// Every markup location WPCode Lite registers (its auto-insert classes).
	// A stored snippet at one this list missed could not be edited at all.
	$markup = array(
		'site_wide_header',
		'site_wide_body',
		'site_wide_footer',
		'before_post',
		'after_post',
		'before_content',
		'after_content',
		'before_paragraph',
		'after_paragraph',
		'archive_before_post',
		'archive_after_post',
		'before_excerpt',
		'after_excerpt',
		'between_posts',
		'admin_head',
		'admin_footer',
	);
	return minn_admin_wpcode_type_executes( $code_type ) ? $exec : $markup;
}

/**
 * Does this type put the author's MARKUP into the page?
 *
 * Distinct from executing: a `text` or `html` snippet never runs PHP, but
 * WPCode emits its bytes verbatim at the snippet's location, so a <script>
 * in one runs for every visitor and every administrator. That makes these
 * types answer to unfiltered_html, the capability WordPress uses everywhere
 * else to decide who may store raw markup, rather than to DISALLOW_FILE_EDIT.
 *
 * @param string $code_type WPCode code type.
 * @return bool
 */
function minn_admin_wpcode_type_is_markup( $code_type ) {
	// WPCode's own capability label names the tier: "Edit HTML, JavaScript &
	// CSS Snippets". Guarding html alone covered a third of it, and js is the
	// worse half — an html snippet has to smuggle a script tag, a js snippet
	// IS the script body, emitted inside <script> into wp_head and admin_head.
	// scss compiles into the same <style> sink.
	return in_array( (string) $code_type, array( 'html', 'text', 'js', 'css', 'scss' ), true );
}

/**
 * Reproduce WPCode's own write-time sanitizing for a caller without
 * unfiltered_html.
 *
 * WPCode turns core's kses OFF for its own saves: includes/post-type.php
 * hooks wpcode_maybe_remove_core_content_filters() to wpcode_before_snippet_save,
 * and that calls remove_all_filters( 'content_save_pre' ) immediately before
 * wp_insert_post() runs. Nothing sanitizes post_content on that path, so the
 * plugin compensates inside its own save listener instead
 * (class-wpcode-admin-page-snippet-manager.php: a `text` snippet authored
 * without unfiltered_html is passed through wp_kses_post). An adapter that
 * writes through WPCode_Snippet gets the filter removal and none of the
 * compensation, so it has to carry the same rule itself.
 *
 * @param string $code_type Effective code type.
 * @param string $code      Raw code.
 * @return string
 */
function minn_admin_wpcode_clean_code( $code_type, $code ) {
	if ( 'text' === (string) $code_type && ! current_user_can( 'unfiltered_html' ) ) {
		return wp_kses_post( (string) $code );
	}
	return (string) $code;
}

/**
 * Refuse code WPCode's own form would refuse.
 *
 * WPCode's submit listener runs WPCode_Snippet_Execute::is_code_not_allowed()
 * over the submitted code and wp_die()s on a match ("Restricted Code
 * Detected"). That check lives in the FORM handler, not in
 * WPCode_Snippet::save(), so an adapter writing through the model gets the
 * activation and capability backstops save() carries but not this one. Minn
 * calls the vendor's own static so the rule stays theirs; without the class
 * loaded there is nothing to reproduce and the write proceeds. WPCode 2.4.2
 * removed the check (the static is deprecated and answers false), so from
 * there on its form refuses nothing and neither does Minn.
 *
 * @param string $code Raw code about to be stored.
 * @return WP_Error|true
 */
function minn_admin_wpcode_guard_code( $code ) {
	if ( ! class_exists( 'WPCode_Snippet_Execute' )
		|| ! method_exists( 'WPCode_Snippet_Execute', 'is_code_not_allowed' )
		|| ( defined( 'WPCODE_VERSION' ) && version_compare( (string) WPCODE_VERSION, '2.4.2', '>=' ) ) ) {
		return true;
	}
	if ( WPCode_Snippet_Execute::is_code_not_allowed( (string) $code ) ) {
		return new WP_Error(
			'forbidden',
			__( 'WPCode blocks this code because it contains patterns it treats as unsafe.', 'minn-admin' ),
			array( 'status' => 403 )
		);
	}
	return true;
}

/**
 * Types that cannot be repaired by filtering, only refused.
 *
 * kses over a JavaScript body is meaningless, so these are an outright refusal
 * for a caller without unfiltered_html, while `text` is filtered the way the
 * vendor filters it.
 *
 * Stated as "everything that is not text", not as a list of known-bad types,
 * so a type nobody here has thought about lands on the safe side. Naming the
 * four then meant `blocks` matched no arm at all: not executing, so no
 * DISALLOW_FILE_EDIT check; not needs-raw, so no refusal; not the literal
 * 'text', so no kses; and not markup, so no re-filter on a retype. It was the
 * one type stored with nothing applied to it, and block markup can carry a
 * core/html block, which is a script tag with extra steps.
 */
function minn_admin_wpcode_type_needs_raw( $code_type ) {
	$code_type = (string) $code_type;
	if ( 'text' === $code_type ) {
		return false; // filtered instead, in minn_admin_wpcode_clean_code()
	}
	// An executing type answers to code_edits_allowed() rather than to this.
	return ! minn_admin_wpcode_type_executes( $code_type );
}

/**
 * 403 unless the caller may author this code type (and, on an update, edit
 * this specific snippet — WPCode requires edit_post on the target too).
 */
/**
 * Resolve and validate a request's location against the type it will be stored as.
 *
 * Read from $request[...] so the guard and the write can never disagree about
 * which slot they are talking about, and refuse anything outside the vocabulary
 * for that type -- an unrecognised slug would otherwise be created as a brand new
 * wpcode_location term by wp_set_post_terms.
 *
 * @param WP_REST_Request $request   Request.
 * @param string          $code_type Effective code type for the write.
 * @param string|null     $fallback  Stored location to keep when none was sent.
 * @return string|WP_Error Location slug, or an error when it is not offered.
 */
function minn_admin_wpcode_location_in( $request, $code_type, $fallback = null, $retyped = false ) {
	$allowed = minn_admin_wpcode_locations_for_type( $code_type );
	$raw     = $request['location'];
	if ( null === $raw || '' === $raw ) {
		if ( null !== $fallback ) {
			// Keeping the stored location is right unless the type changes
			// under it: a retype has to pick a location the new type allows
			// ('' = not inserted automatically, which every type allows). A
			// stored location outside Minn's list (Pro-only) stays as it is
			// when the type doesn't change.
			$fallback = (string) $fallback;
			if ( $retyped && '' !== $fallback && ! in_array( $fallback, $allowed, true ) ) {
				return new WP_Error(
					'forbidden',
					__( 'That location is not available for this snippet type.', 'minn-admin' ),
					array( 'status' => 400 )
				);
			}
			return $fallback;
		}
		return (string) $allowed[0];
	}
	$loc = sanitize_key( (string) $raw );
	if ( ! in_array( $loc, $allowed, true ) ) {
		return new WP_Error(
			'forbidden',
			__( 'That location is not available for this snippet type.', 'minn-admin' ),
			array( 'status' => 400 )
		);
	}
	return $loc;
}

function minn_admin_wpcode_guard_type( $code_type, $snippet_id = 0, $writes_code = true, $location = null ) {
	// The LOCATION decides which runner executes the bytes, and WPCode's grouping
	// query never looks at the code type -- so a snippet parked at a PHP bucket is
	// PHP authoring however it is typed. Resolve the effective type from BOTH before
	// any bar is applied: the guard must judge what the request produces, not what
	// it calls itself.
	if ( null !== $location && minn_admin_wpcode_location_executes( $location ) ) {
		$code_type = 'php';
	}
	// html, js, css and scss are all emitted as raw code on every page, and
	// WPCode's own capability label treats them as one tier: "Edit HTML,
	// JavaScript & CSS Snippets". kses cannot repair a JavaScript body, so
	// these are refused rather than filtered; `text` is filtered instead, in
	// minn_admin_wpcode_clean_code(). Code going into every page answers to
	// the rule every code-authoring surface here keeps (the settings tier's
	// raw fields, HFCM, custom-css-js): unfiltered_html, and code edits left
	// on (DISALLOW_FILE_EDIT / DISALLOW_FILE_MODS refuse it).
	//
	// This is deliberately STRICTER than WPCode 2.3.x, whose own save
	// listener gates only on wpcode_edit_snippets. Authoring rights there
	// carry no markup-trust requirement at all, so a principal WordPress
	// withholds unfiltered_html from can still write a <script> through the
	// vendor's form. Minn does not widen that hole through its own routes.
	//
	// Only when the request actually authors or activates. Renaming,
	// relocating, deleting or DEACTIVATING an existing snippet stays open:
	// telling someone a snippet is too dangerous for them to edit and then
	// refusing to let them switch it off is not hardening.
	if ( $writes_code && minn_admin_wpcode_type_needs_raw( $code_type ) && class_exists( 'Minn_Admin' ) && ! Minn_Admin::code_edits_allowed() ) {
		return new WP_Error(
			'forbidden',
			__( 'This site disallows editing code from the dashboard, so snippets emitted as raw code cannot be created or changed here.', 'minn-admin' ),
			array( 'status' => 403 )
		);
	}
	if ( $writes_code
		&& minn_admin_wpcode_type_needs_raw( $code_type )
		&& ! current_user_can( 'unfiltered_html' ) ) {
		return new WP_Error(
			'forbidden',
			__( 'This snippet type is emitted as raw code on every page, so authoring it needs the unfiltered_html capability.', 'minn-admin' ),
			array( 'status' => 403 )
		);
	}
	// A snippet WPCode EXECUTES is PHP authoring, so it answers to the
	// directive a site owner sets to forbid exactly that. Markup and text
	// snippets are unaffected.
	if ( $writes_code && minn_admin_wpcode_type_executes( $code_type ) && class_exists( 'Minn_Admin' ) && ! Minn_Admin::code_edits_allowed() ) {
		return new WP_Error(
			'forbidden',
			__( 'This site disallows editing code from the dashboard, so PHP snippets cannot be created or changed here.', 'minn-admin' ),
			array( 'status' => 403 )
		);
	}
	// The bar was inverted: a snippet that merely EMITS markup needed
	// unfiltered_html, while one the site EXECUTES did not. Every other code
	// adapter here (custom-css-js, hfcm, fluent-snippets) pairs its directive
	// check with the capability, so hold the executing types to at least the
	// bar the inert ones already carry.
	if ( $writes_code && minn_admin_wpcode_type_executes( $code_type ) && ! current_user_can( 'unfiltered_html' ) ) {
		return new WP_Error(
			'forbidden',
			__( 'Authoring a snippet this site executes needs the unfiltered_html capability.', 'minn-admin' ),
			array( 'status' => 403 )
		);
	}
	if ( ! minn_admin_wpcode_can_type( $code_type ) ) {
		return new WP_Error(
			'forbidden',
			__( 'You cannot create snippets of that type on this site.', 'minn-admin' ),
			array( 'status' => 403 )
		);
	}
	if ( $snippet_id && ! current_user_can( 'edit_post', (int) $snippet_id ) ) {
		return new WP_Error( 'forbidden', __( 'You cannot edit that snippet.', 'minn-admin' ), array( 'status' => 403 ) );
	}
	return true;
}

function minn_admin_wpcode_active() {
	// Headers & Footers mode is WPCode's "just the header scripts, please"
	// switch: it stops registering the snippets list and the snippet manager,
	// and refuses to run any snippet while it is on. Offering the manager here
	// let someone author PHP on a site whose owner had turned snippets off --
	// dormant while the mode stays on, live the moment it is turned back off.
	if ( minn_admin_wpcode_headers_footers_mode() ) {
		return false;
	}
	return class_exists( 'WPCode_Snippet' ) || defined( 'WPCODE_VERSION' ) || defined( 'WPCODE_PLUGIN_VERSION' );
}

/**
 * Is WPCode restricted to header/footer scripts only?
 *
 * @return bool
 */
function minn_admin_wpcode_headers_footers_mode() {
	if ( ! function_exists( 'wpcode' ) ) {
		return false;
	}
	try {
		$settings = wpcode()->settings;
		return $settings && method_exists( $settings, 'get_option' )
			? (bool) $settings->get_option( 'headers_footers_mode' )
			: false;
	} catch ( \Throwable $e ) {
		return false;
	}
}

/**
 * Normalize a WPCode_Snippet into the shared Snippets list/detail shape.
 *
 * @param WPCode_Snippet $snippet Snippet object.
 * @return array
 */
function minn_admin_wpcode_item( $snippet ) {
	$post = $snippet->get_post_data();
	$modified = $post && $post->post_modified ? $post->post_modified : '';
	return array(
		'id'        => (int) $snippet->get_id(),
		'name'      => $snippet->get_title(),
		'desc'      => (string) $snippet->get_note(),
		'code'      => $snippet->get_code(),
		'tags'      => array_values( (array) $snippet->get_tags() ),
		// Column "scope" = type · location for a one-glance scan.
		'scope'     => trim( $snippet->get_code_type() . ' · ' . $snippet->get_location(), ' ·' ),
		'code_type' => $snippet->get_code_type(),
		'location'  => $snippet->get_location(),
		'active'    => (bool) $snippet->is_active(),
		// WPCode's insert method: on = runs at the location below, off = the
		// snippet only runs where its shortcode is placed.
		'auto_insert' => (bool) $snippet->get_auto_insert(),
		'priority'  => (int) $snippet->get_priority(),
		'modified'  => $modified,
	);
}

add_filter( 'minn_admin_surfaces', function ( $surfaces ) {
	if ( ! minn_admin_wpcode_active() ) {
		return $surfaces;
	}

	// Every type WPCode Lite offers. The Pro-only ones (scss, blocks) are not
	// listed for new snippets; a stored one still round-trips unchanged because
	// the form keeps a stored value its list does not know.
	$type_options = array(
		array( 'php', 'PHP' ),
		array( 'universal', __( 'Universal (HTML and PHP)', 'minn-admin' ) ),
		array( 'js', 'JavaScript' ),
		array( 'css', 'CSS' ),
		array( 'html', 'HTML' ),
		array( 'text', 'Text' ),
	);
	// Two tiers, and they are not interchangeable: the first five are the buckets
	// WPCode executes as PHP, the rest emit markup. The server refuses a pairing it
	// did not offer (minn_admin_wpcode_location_in), so this list is the honest
	// vocabulary rather than the only guard. It must list EVERY executing bucket:
	// the edit form sends location on every save, so a stored location missing
	// here used to be replaced by the first entry, and a note edit moved a
	// conditional or on-demand PHP snippet to run everywhere.
	$location_options = array(
		array( 'everywhere', __( 'Everywhere (runs code)', 'minn-admin' ) ),
		array( 'frontend_only', __( 'Front-end only (runs code)', 'minn-admin' ) ),
		array( 'admin_only', __( 'Admin only (runs code)', 'minn-admin' ) ),
		array( 'frontend_cl', __( 'Front-end, conditional logic (runs code)', 'minn-admin' ) ),
		array( 'on_demand', __( 'On demand (runs code)', 'minn-admin' ) ),
		array( 'site_wide_header', __( 'Site-wide header', 'minn-admin' ) ),
		array( 'site_wide_body', __( 'Site-wide body', 'minn-admin' ) ),
		array( 'site_wide_footer', __( 'Site-wide footer', 'minn-admin' ) ),
		array( 'before_post', __( 'Before post', 'minn-admin' ) ),
		array( 'after_post', __( 'After post', 'minn-admin' ) ),
		array( 'before_content', __( 'Before content', 'minn-admin' ) ),
		array( 'after_content', __( 'After content', 'minn-admin' ) ),
		array( 'before_paragraph', __( 'Before paragraph', 'minn-admin' ) ),
		array( 'after_paragraph', __( 'After paragraph', 'minn-admin' ) ),
		array( 'archive_before_post', __( 'Archive: before post', 'minn-admin' ) ),
		array( 'archive_after_post', __( 'Archive: after post', 'minn-admin' ) ),
		array( 'before_excerpt', __( 'Before excerpt', 'minn-admin' ) ),
		array( 'after_excerpt', __( 'After excerpt', 'minn-admin' ) ),
		array( 'between_posts', __( 'Between posts', 'minn-admin' ) ),
		array( 'admin_head', __( 'Admin header', 'minn-admin' ) ),
		array( 'admin_footer', __( 'Admin footer', 'minn-admin' ) ),
	);

	$edit_fields = array(
		array( 'key' => 'name', 'label' => __( 'Name', 'minn-admin' ), 'placeholder' => __( 'Disable comments', 'minn-admin' ) ),
		array( 'key' => 'desc', 'label' => __( 'Note', 'minn-admin' ), 'type' => 'textarea', 'rows' => 2, 'required' => false ),
		array(
			'key'         => 'code',
			'label'       => __( 'Code', 'minn-admin' ),
			'type'        => 'textarea',
			'mono'        => true,
			'rows'        => 14,
			'placeholder' => "add_filter( '…', '…' );",
		),
		// Clearable: a snippet whose type term is gone has no type, and WPCode
		// runs nothing for it. A form seeding the first option would turn it
		// into PHP on a rename; an empty value is sent back and changes nothing.
		array( 'key' => 'code_type', 'label' => __( 'Type', 'minn-admin' ), 'type' => 'select', 'options' => $type_options, 'clearable' => true ),
		array( 'key' => 'auto_insert', 'label' => __( 'Insert automatically', 'minn-admin' ), 'type' => 'toggle' ),
		// clearable: a snippet that is only used as a shortcode stores no
		// location, and an edit seeded the first one in its place (the server
		// then refused the save). Empty keeps the stored location.
		array( 'key' => 'location', 'label' => __( 'Location', 'minn-admin' ), 'type' => 'select', 'options' => $location_options, 'clearable' => true ),
		array( 'key' => 'priority', 'label' => __( 'Priority', 'minn-admin' ), 'type' => 'number' ),
		array( 'key' => 'tags', 'label' => __( 'Tags', 'minn-admin' ), 'type' => 'tags', 'required' => false ),
	);

	list( $actions, $bulk ) = minn_admin_snippets_actions( 'wpcode/snippets', array(
		'edit_in' => array(
			'label' => __( 'Edit in WPCode ↗', 'minn-admin' ),
			'href'  => admin_url( 'admin.php?page=wpcode-snippet-manager&snippet_id={id}' ),
		),
		'delete'  => __( 'Delete snippet', 'minn-admin' ),
		'confirm' => __( 'Delete this snippet permanently? Its code will be gone.', 'minn-admin' ),
	) );
	$surfaces['wpcode'] = minn_admin_snippets_surface( array(
		'sub'        => 'WPCode',
		'plugin'     => array( 'insert-headers-and-footers', 'wpcode-premium' ),
		'cap'        => 'wpcode_edit_snippets',
		'status'     => 'wpcode/status',
		'collection' => Minn_Admin_Kernel::collection( 'wpcode/snippets', array(
			'filter'  => minn_admin_snippets_filter(),
			'create'  => array(
				'label'    => __( 'Add snippet', 'minn-admin' ),
				'route'    => 'minn-admin/v1/wpcode/snippets',
				'method'   => 'POST',
				'defaults' => array(
					'active'      => false,
					'code_type'   => 'php',
					'location'    => 'everywhere',
					'auto_insert' => true,
					'priority'    => 10,
					'tags'        => array(),
					'code'        => '',
				),
				'fields'   => $edit_fields,
			),
			'columns' => minn_admin_snippets_columns( __( 'Type · location', 'minn-admin' ) ),
			'detail'  => array(
				'detailRoute' => 'minn-admin/v1/wpcode/snippets/{id}',
				'skip'        => array( 'code', 'name', 'desc', 'scope', 'code_type', 'location', 'priority', 'tags', 'active', 'auto_insert' ),
				'edit'        => array(
					'route'  => 'minn-admin/v1/wpcode/snippets/{id}',
					'method' => 'PUT',
					'fields' => $edit_fields,
				),
			),
			'actions' => $actions,
			'bulk'    => $bulk,
		) ),
	) );
	return $surfaces;
} );

/**
 * A snippet by id, or null: WPCode_Snippet answers no id for a post that is
 * not one of theirs.
 *
 * @param int $id Post ID.
 * @return WPCode_Snippet|null
 */
function minn_admin_wpcode_snippet( $id ) {
	$snippet = new WPCode_Snippet( (int) $id );
	return $snippet->get_id() ? $snippet : null;
}

/**
 * The list through WordPress's own query over their CPT: publish is active,
 * draft and private inactive (their model).
 *
 * @param array $q The kernel's list query.
 * @return array array( rows, total )
 */
function minn_admin_wpcode_list( array $q ) {
	$status = array( 'publish', 'draft', 'private' );
	$want   = $q['facets']['active'] ?? '';
	if ( 'active' === $want ) {
		$status = array( 'publish' );
	} elseif ( 'inactive' === $want ) {
		$status = array( 'draft', 'private' );
	}
	$query = new WP_Query(
		array(
			'post_type'      => 'wpcode',
			'post_status'    => $status,
			'posts_per_page' => $q['per_page'],
			'paged'          => $q['page'],
			'orderby'        => 'modified',
			'order'          => 'DESC',
		)
	);
	$items = array();
	foreach ( $query->posts as $post ) {
		$snippet = new WPCode_Snippet( $post );
		$item    = minn_admin_wpcode_item( $snippet );
		// Same rule as the single-snippet read: the source of a snippet
		// whose type this caller cannot author is not theirs to see. The
		// list does not render `code` anyway, so blanking it costs the view
		// nothing.
		if ( is_wp_error( minn_admin_wpcode_guard_type( (string) $snippet->get_code_type(), (int) $snippet->get_id(), false, (string) $snippet->get_location() ) ) ) {
			$item['code'] = '';
		}
		$items[] = $item;
	}
	return array( $items, (int) $query->found_posts );
}

minn_admin_resource( 'wpcode/snippets', function () {
	$fields = array(
		'id'          => 'int',
		'name'        => 'text',
		'desc'        => 'text',
		'code'        => 'text',
		'tags'        => 'raw',
		'scope'       => 'text',
		'code_type'   => 'text',
		'location'    => 'text',
		'active'      => 'bool',
		'auto_insert' => 'bool',
		'priority'    => 'int',
		'modified'    => 'text',
	);
	$item    = function ( $id, $fresh ) {
		return $fresh;
	};
	// Done when the stored snippet runs, or not, as asked. WPCode runs a PHP
	// snippet once before switching it on and leaves it off when that
	// errors, saving the rest of an edit.
	$runs    = function ( $id, $fresh, $want ) {
		return is_array( $fresh ) && ( null === $want || $want === $fresh['active'] );
	};
	$refused = __( 'WPCode left the snippet off: its code raised an error when WPCode tried it.', 'minn-admin' );
	return array(
		'active'  => function () {
			return minn_admin_wpcode_active() && class_exists( 'WPCode_Snippet' );
		},
		'gates'   => array(
			'view'     => function () {
				return current_user_can( 'wpcode_edit_snippets' );
			},
			'activate' => function () {
				return current_user_can( 'wpcode_activate_snippets' );
			},
		),
		'labels'  => array( 'not_found' => __( 'Snippet not found.', 'minn-admin' ) ),
		'source'  => array(
			'list'   => 'minn_admin_wpcode_list',
			'get'    => function ( $id ) {
				$snippet = minn_admin_wpcode_snippet( $id );
				return $snippet ? minn_admin_wpcode_item( $snippet ) : null;
			},
			'exists' => function ( $id ) {
				$post = get_post( $id );
				return $post && 'wpcode' === $post->post_type;
			},
		),
		'list'    => array(
			'facets' => array(
				array(
					'param'  => 'active',
					'values' => array(
						'active'   => array( 'post_status' => array( 'publish' ) ),
						'inactive' => array( 'post_status' => array( 'draft', 'private' ) ),
					),
				),
			),
			'fields' => $fields,
		),
		// Reading a snippet's source is the same bar as editing it. Deleting
		// one already asks this, on the reasoning that destroying a snippet
		// needs the same standing as editing it; reading the PHP a colleague
		// wrote is no smaller a thing, and snippets are where API keys and
		// webhook secrets end up. On WPCode Lite every tier collapses to one
		// capability, so this only bites where Access Control deliberately
		// drew tiers.
		'item'    => array(
			'view'   => function ( array $row ) {
				$guard = minn_admin_wpcode_guard_type( (string) $row['code_type'], (int) $row['id'], false, (string) $row['location'] );
				return is_wp_error( $guard ) ? $guard : $row;
			},
			'fields' => $fields,
		),
		'create'  => array(
			'gate'   => 'view',
			'run'    => function ( WP_REST_Request $request ) {
				$refused = minn_admin_wpcode_authoring_refused( $request );
				if ( $refused ) {
					return $refused;
				}
				$create_type     = sanitize_key( (string) ( $request['code_type'] ?? 'php' ) );
				$create_location = minn_admin_wpcode_location_in( $request, $create_type );
				if ( is_wp_error( $create_location ) ) {
					return $create_location;
				}
				$guard = minn_admin_wpcode_guard_type( $create_type, 0, true, $create_location );
				if ( is_wp_error( $guard ) ) {
					return $guard;
				}
				$guard_code = minn_admin_wpcode_guard_code( (string) ( $request['code'] ?? '' ) );
				if ( is_wp_error( $guard_code ) ) {
					return $guard_code;
				}
				// A new snippet holds nothing a mask could stand for.
				$masked = Minn_Admin_Egress::refuse_masks( array( 'name' => $request['name'], 'code' => $request['code'], 'tags' => $request['tags'], 'desc' => $request['desc'] ), array() );
				if ( $masked ) {
					return $masked;
				}
				// load_from_array (via the array constructor) can set private
				// fields like priority/note that are not assignable from outside.
				// Title and code go in SLASHED: WPCode_Snippet::save() hands them
				// to wp_insert_post(), which unslashes, and WPCode's own form
				// feeds it slashed $_POST (its activation check unslashes the
				// code to match). Unslashed, every backslash in code was lost.
				$snippet = new WPCode_Snippet(
					array(
						'title'       => wp_slash( sanitize_text_field( (string) $request['name'] ) ),
						'code'        => wp_slash( minn_admin_wpcode_clean_code( $create_type, (string) ( $request['code'] ?? '' ) ) ),
						'code_type'   => $create_type,
						'location'    => $create_location,
						'priority'    => (int) ( $request['priority'] ?? 10 ),
						'tags'        => array_map( 'sanitize_text_field', (array) ( $request['tags'] ?? array() ) ),
						'note'        => sanitize_textarea_field( (string) ( $request['desc'] ?? '' ) ),
						// Carry the requested insert method rather than forcing it on:
						// auto_insert=1 is what makes WPCode write the location term,
						// so hardcoding it published every created snippet at its
						// location whatever the form's own switch said.
						'auto_insert' => (int) rest_sanitize_boolean( $request['auto_insert'] ?? true ),
						'active'      => ! empty( $request['active'] ),
					)
				);
				$id = minn_admin_wpcode_save_slashed( $snippet );
				if ( ! $id ) {
					return new WP_Error( 'wpcode_save_failed', __( 'Could not create the snippet.', 'minn-admin' ), array( 'status' => 500 ) );
				}
				return (int) $id;
			},
			'expect' => function ( $id, $fresh ) {
				return is_array( $fresh ) && $id === $fresh['id'];
			},
			'reply'  => $item,
		),
		'actions' => array(
			'edit'   => array(
				'method' => 'PUT',
				'gate'   => 'view',
				'run'    => function ( $id, array $row, WP_REST_Request $request ) {
					$refused = minn_admin_wpcode_authoring_refused( $request );
					if ( $refused ) {
						return $refused;
					}
					$snippet = minn_admin_wpcode_snippet( $id );
					// The STORED type gates the edit, and when the payload
					// carries a new code_type that type must be allowed too —
					// otherwise a markup-only user retypes an HTML snippet to
					// php and authors executable code.
					// Publishing a snippet runs its code, so switching an inactive
					// one on counts as authoring here exactly as it does on the
					// dedicated /active route. Deriving this from the presence of
					// `code` alone left a hole: the editor sends `active` on every
					// save, so a body of just {"active": true} reached the write
					// below with the guard told it was not a write, and published
					// a snippet the same caller was refused permission to edit.
					//
					// Only a change counts. Re-sending active:true for a snippet
					// that is already on is what an ordinary rename does, and
					// renaming stays open.
					$activating = ! empty( $request['active'] ) && ! $snippet->is_active();
					// Promoting a live shortcode-only snippet to auto-insert
					// starts its bytes running on every request, which is the
					// same event as switching one on: the guard has to see it.
					$promoting = null !== $request['auto_insert']
						&& rest_sanitize_boolean( $request['auto_insert'] )
						&& ! (int) $snippet->get_auto_insert()
						&& $snippet->is_active();
					// Moving a live snippet into a running bucket starts its bytes
					// executing just as surely as switching it on. The guard keyed on
					// "did the request carry code?", so a body of only
					// {"location":"everywhere"} reached the write with the guard told
					// it was not a write. Activation, promotion and RETARGETING are all
					// execution without carrying code.
					$stored_loc  = (string) $snippet->get_location();
					// An empty location (the form's "—") means keep the stored one,
					// so the guards judge that, not ''.
					$want_loc    = null !== $request['location'] && '' !== (string) $request['location'] ? sanitize_key( (string) $request['location'] ) : $stored_loc;
					// A retarget starts execution when it moves into a bucket
					// that actually runs from one that does not. Compare by
					// has_runner, not location_executes: on_demand counts as
					// executing for the PHP-guard classification but has no
					// runner, so on_demand -> everywhere must read as starting
					// execution (location_executes would call both "executing"
					// and miss it).
					$retargeting = $want_loc !== $stored_loc
						&& minn_admin_wpcode_location_has_runner( $want_loc )
						&& ! minn_admin_wpcode_location_has_runner( $stored_loc );

					$guard = minn_admin_wpcode_guard_type(
						(string) $snippet->get_code_type(),
						$id,
						null !== $request['code'] || $activating || $promoting || $retargeting,
						$stored_loc
					);
					if ( is_wp_error( $guard ) ) {
						return $guard;
					}
					// Resolve the submitted type ONCE, from the same accessor the
					// write below uses. $request['code_type'] resolves JSON, then
					// POST, then GET, then URL — so a guard that peeked only at
					// get_json_params() was skipped entirely by sending
					// ?code_type=php in the query string while the write still
					// picked it up. Guard and write must never read different
					// parameter sources.
					$new_type = $request['code_type'];
					// An empty type is the form's clear value: no change.
					if ( null !== $new_type && '' === sanitize_key( (string) $new_type ) ) {
						$new_type = null;
					}
					if ( null !== $new_type ) {
						$new_type  = sanitize_key( (string) $new_type );
						$guard_new = minn_admin_wpcode_guard_type( $new_type, $id, true, $want_loc );
						if ( is_wp_error( $guard_new ) ) {
							return $guard_new;
						}
					}

					// Resolve the location against the type in force AFTER the write, so
					// a retype and a move in one request are judged together.
					$eff_loc = minn_admin_wpcode_location_in(
						$request,
						null !== $new_type ? $new_type : (string) $snippet->get_code_type(),
						$stored_loc,
						null !== $new_type && $new_type !== (string) $snippet->get_code_type()
					);
					if ( is_wp_error( $eff_loc ) ) {
						return $eff_loc;
					}
					if ( null !== $request['code'] ) {
						$guard_code = minn_admin_wpcode_guard_code( (string) $request['code'] );
						if ( is_wp_error( $guard_code ) ) {
							return $guard_code;
						}
					}
					// Hydrate getters so load_from_array merges onto real state.
					$snippet->get_title();
					$snippet->get_code();
					$snippet->get_code_type();
					$snippet->get_location();
					$snippet->get_priority();
					$snippet->get_tags();
					$snippet->get_note();
					$snippet->is_active();
					// Location is only written when auto_insert === 1 (WPCode
					// save() gate) — force it so location edits stick.
					$snippet->get_auto_insert();

					// The type in force AFTER this write decides how the code is
					// filtered, so resolve it before touching the code: a request
					// that sends only a new type still changes what the stored
					// bytes mean.
					$eff_type = null !== $new_type ? $new_type : (string) $snippet->get_code_type();

					// Carry the stored insert method rather than forcing it on.
					// auto_insert IS the insert method in WPCode: setting it to 1 while
					// a location is present makes the snippet run everywhere, and
					// clearing it makes the snippet shortcode-only. Forcing it turned an
					// ordinary rename into a site-wide publish.
					$was_auto = (int) $snippet->get_auto_insert();
					// rest_sanitize_boolean, not ! empty(): a stringly-typed client sends
					// "false" for an off switch and ! empty( "false" ) is true, which
					// silently promoted a shortcode-only snippet on an ordinary rename.
					$want_auto = null !== $request['auto_insert']
						? (int) rest_sanitize_boolean( $request['auto_insert'] )
						: $was_auto;
					$patch = array( 'auto_insert' => $want_auto );
					// A field the dialog sends back as stored is left as stored:
					// cleaning an untouched value rewrites it ("50%DEAL" loses
					// "%DE"). Only a changed one is cleaned and written. "As
					// stored" includes as served: a read shows a credential the
					// code holds as its egress mask.
					if ( null !== $request['name'] && ! Minn_Admin::unchanged( $request['name'], $snippet->get_title() ) ) {
						$patch['title'] = sanitize_text_field( (string) $request['name'] );
					}
					// The dialog always sends the code, an untouched one as
					// stored (a textarea may hand back its line breaks as \n).
					// It is filtered and written only when it or its type
					// changes: kses on a text snippet's stored code (for a caller
					// without unfiltered_html) took out an embed someone allowed
					// to store it had written, on an edit of the priority.
					// A retype with the code sent back untouched re-filters the
					// STORED code, never the copy sent (which carries the mask).
					$retyped = null !== $new_type && $new_type !== (string) $snippet->get_code_type();
					if ( null !== $request['code'] && ! Minn_Admin::unchanged( $request['code'], (string) $snippet->get_code() ) ) {
						$patch['code'] = minn_admin_wpcode_clean_code( $eff_type, (string) $request['code'] );
					} elseif ( $retyped && minn_admin_wpcode_type_is_markup( $eff_type ) ) {
						// Retyping is a write even when no code is sent. Creating a
						// css snippet (never filtered, since css is not markup) and
						// then flipping it to text would otherwise promote bytes
						// into a markup context that never passed the markup rule.
						$patch['code'] = minn_admin_wpcode_clean_code( $eff_type, (string) $snippet->get_code() );
					}
					if ( null !== $new_type ) {
						$patch['code_type'] = $new_type;
					}
					if ( null !== $request['location'] ) {
						$patch['location'] = $eff_loc;
					}
					if ( null !== $request['priority'] ) {
						$patch['priority'] = (int) $request['priority'];
					}
					if ( null !== $request['tags'] && array_map( 'strval', array_values( (array) $request['tags'] ) ) !== array_map( 'strval', array_values( (array) $snippet->get_tags() ) ) ) {
						$patch['tags'] = array_map( 'sanitize_text_field', (array) $request['tags'] );
					}
					if ( null !== $request['desc'] && ! Minn_Admin::unchanged( $request['desc'], $snippet->get_note() ) ) {
						$patch['note'] = sanitize_textarea_field( (string) $request['desc'] );
					}
					if ( null !== $request['active'] && current_user_can( 'wpcode_activate_snippets' ) ) {
						$patch['active'] = (bool) $request['active'];
					}
					$masked = Minn_Admin_Egress::refuse_masks(
						$patch,
						array(
							'title' => $snippet->get_title(),
							'code'  => $snippet->get_code(),
							'tags'  => $snippet->get_tags(),
							'note'  => $snippet->get_note(),
						)
					);
					if ( $masked ) {
						return $masked;
					}
					$snippet->load_from_array( $patch );
					// Slash what save() hands wp_update_post(): the code and title
					// are now in the model whether this request changed them or
					// they were hydrated from the database above, and unslashed
					// they lose every backslash, so even a priority-only edit
					// rewrote live code ('/\d+/' became '/d+/').
					$snippet->load_from_array(
						array(
							'code'  => wp_slash( (string) $snippet->get_code() ),
							'title' => wp_slash( (string) $snippet->get_title() ),
						)
					);
					// save() deletes the compress-output flag unless the property is
					// set; carry it when it is on, as WPCode's own handler does (a
					// false value would read as set and switch it on).
					if ( get_post_meta( $snippet->get_id(), '_wpcode_compress_output', true ) ) {
						$snippet->compress_output = true;
					}
					if ( ! minn_admin_wpcode_save_slashed( $snippet ) ) {
						return new WP_Error( 'wpcode_save_failed', __( 'Could not save the snippet.', 'minn-admin' ), array( 'status' => 500 ) );
					}
					return isset( $patch['active'] ) ? $patch['active'] : null;
				},
				'expect' => $runs,
				'fail'   => $refused . ' ' . __( 'Anything else in the edit was saved.', 'minn-admin' ),
				'reply'  => $item,
			),
			'delete' => array(
				'method' => 'DELETE',
				'gate'   => 'view',
				'run'    => function ( $id, array $row, WP_REST_Request $request ) {
					$refused = minn_admin_wpcode_authoring_refused( $request );
					if ( $refused ) {
						return $refused;
					}
					$snippet = minn_admin_wpcode_snippet( $id );
					// Destroying a snippet needs the same bar as editing it: the
					// stored code type's tier AND edit_post on this snippet.
					// Without it a text/markup-tier user could permanently delete
					// production PHP snippets they were never allowed to author.
					$guard = minn_admin_wpcode_guard_type( (string) $snippet->get_code_type(), $id, false, (string) $snippet->get_location() );
					if ( is_wp_error( $guard ) ) {
						return $guard;
					}
					if ( ! current_user_can( 'delete_post', $id ) ) {
						return new WP_Error( 'forbidden', __( 'You cannot delete that snippet.', 'minn-admin' ), array( 'status' => 403 ) );
					}
					$ok = wp_delete_post( $id, true );
					if ( ! $ok ) {
						return new WP_Error( 'wpcode_delete_failed', __( 'Could not delete the snippet.', 'minn-admin' ), array( 'status' => 500 ) );
					}
					return true;
				},
				'expect' => 'gone',
			),
			'active' => array(
				'gate'   => 'activate',
				'args'   => array(
					'active' => array( 'type' => 'boolean', 'required' => true ),
				),
				'run'    => function ( $id, array $row, WP_REST_Request $request ) {
					$refused = minn_admin_wpcode_authoring_refused( $request );
					if ( $refused ) {
						return $refused;
					}
					$snippet = minn_admin_wpcode_snippet( $id );
					// Publishing a snippet runs its code, so the stored type's tier
					// gates this too — a text-tier user must not be able to activate
					// or deactivate someone else's PHP snippet.
					//
					// The LOCATION has to travel with the type. WPCode's own form
					// filters the location list in JavaScript only, so a snippet can
					// sit at an executing location while still typed text or html,
					// and judging it by code_type alone reads it as the lowest tier:
					// activating it would then skip both unfiltered_html and the
					// site's own no-code-editing directive, and hand the bytes
					// straight to the runner.
					$guard = minn_admin_wpcode_guard_type(
						(string) $snippet->get_code_type(),
						$id,
						! empty( $request['active'] ),
						(string) $snippet->get_location()
					);
					if ( is_wp_error( $guard ) ) {
						return $guard;
					}
					// activate()/deactivate() save the model, and save() drops the
					// compress-output flag unless the property is set.
					if ( get_post_meta( $snippet->get_id(), '_wpcode_compress_output', true ) ) {
						$snippet->compress_output = true;
					}
					if ( ! empty( $request['active'] ) ) {
						$snippet->activate();
					} else {
						$snippet->deactivate();
					}
					return ! empty( $request['active'] );
				},
				'expect' => $runs,
				'fail'   => $refused,
				'reply'  => $item,
			),
		),
	);
} );

// Status card: WPCode snippets are a CPT, publish = active and everything
// else inactive (their model, the list filter's rule). Code types ride the
// _wpcode_code_type meta on active snippets.
minn_admin_endpoint( 'wpcode/status', array(
	'active' => 'minn_admin_wpcode_active',
	'gate'   => function () {
		return current_user_can( 'wpcode_edit_snippets' );
	},
	'run'    => function () {
		$counts   = wp_count_posts( 'wpcode' );
		$active   = isset( $counts->publish ) ? (int) $counts->publish : 0;
		$inactive = 0;
		foreach ( array( 'draft', 'private', 'pending' ) as $st ) {
			$inactive += isset( $counts->$st ) ? (int) $counts->$st : 0;
		}
		$posts = array( 'core' => 'posts' );
		$types = Minn_Admin_Kernel_SQL::counts(
			$posts + array( 'joins' => array( 'pm' => array( 'core' => 'postmeta', 'on' => array( 'post_id' => 'e.ID' ) ) ) ),
			'pm.meta_value',
			array( 'pm.meta_key' => '_wpcode_code_type', 'e.post_type' => 'wpcode', 'e.post_status' => 'publish' ),
			3
		);
		$last  = Minn_Admin_Kernel_SQL::select( $posts, array( 'post_title', 'post_modified' ), array( 'post_type' => 'wpcode', 'post_status' => array( 'publish', 'draft', 'private' ) ), array( 'post_modified' => 'DESC' ), 1 );
		$rows  = array(
			minn_admin_snippets_count_row( $active, $inactive ),
			minn_admin_snippets_running_row( __( 'Running types', 'minn-admin' ), $types ),
			$last ? minn_admin_snippets_last_row( $last[0]['post_title'], substr( (string) $last[0]['post_modified'], 0, 10 ) ) : null,
		);
		return array( 'rows' => array_values( array_filter( $rows ) ) );
	},
) );
