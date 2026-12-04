<?php
/**
 * Core plugin class: routing, app shell, admin integration, maintenance mode.
 *
 * @package minn-admin
 */

defined( 'ABSPATH' ) || exit;

class Minn_Admin {

	const QUERY_VAR = 'minn_admin';

	/**
	 * Whether this request is served by Minn Engine rather than WordPress.
	 * The engine defines MINN_ENGINE_VERSION at boot; there is no /wp-admin/.
	 */
	public static function is_engine() {
		return defined( 'MINN_ENGINE_VERSION' ) || defined( 'MINN_ENGINE_DIR' );
	}

	public static function init() {
		add_filter( 'determine_locale', array( __CLASS__, 'route_locale' ) );
		add_action( 'init', array( __CLASS__, 'load_textdomain' ) );
		add_action( 'change_locale', array( __CLASS__, 'load_parent_catalog' ) );
		add_action( 'init', array( __CLASS__, 'register_route' ) );
		// The editor's crash net keeps unsaved drafts in localStorage; a
		// sign-out that lands on wp-login's loggedout=true screen (the default
		// for every Minn and wp-admin logout link) takes them with it, the way
		// core clears its own sessionStorage backups. Session expiry keeps
		// them on purpose: that is the crash the net exists for.
		add_action( 'login_footer', array( __CLASS__, 'clear_local_drafts_on_logout' ) );
		add_action( 'wp_logout', array( __CLASS__, 'mark_logout_for_drafts' ) );
		add_action( 'wp_loaded', array( __CLASS__, 'maybe_heal_rewrites' ), 20 );
		add_filter( 'query_vars', array( __CLASS__, 'query_vars' ) );
		// Both run ahead of everything else on template_redirect: WooCommerce
		// answers its ?wc-ajax= dispatcher there at priority 0, and a holding
		// page that came after it kept the cart and checkout answering while
		// the site was closed. The app renders first so an operator who is
		// logged out lands on the login screen, not the holding page.
		add_action( 'template_redirect', array( __CLASS__, 'maybe_render_app' ), -20 );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_maintenance_mode' ), -10 );
		add_filter( 'rest_authentication_errors', array( __CLASS__, 'maintenance_rest' ), 20 );
		// admin-ajax.php and admin-post.php never reach template_redirect and are
		// not REST, so neither guard above covers them. admin_init runs on both
		// before the action is dispatched.
		// init, not admin_init: every direct PHP entry point requires
		// wp-load.php and so reaches init, while only the two wp-admin ones
		// reach admin_init. Priority 0 is before any plugin's own handlers.
		add_action( 'init', array( __CLASS__, 'maintenance_admin_entry' ), 0 );
		add_action( 'parse_request', array( __CLASS__, 'maintenance_front_post' ), 15 );
		add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar_link' ), 100 );
		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ) );
		add_action( 'admin_notices', array( __CLASS__, 'copies_notice' ) );
		add_action( 'network_admin_notices', array( __CLASS__, 'copies_notice' ) );
		add_action( 'delete_plugin', array( __CLASS__, 'keep_language_files' ) );
		add_action( 'init', array( __CLASS__, 'register_settings' ) );
		add_filter( 'login_redirect', array( __CLASS__, 'login_redirect' ), 20, 3 );
		add_filter( 'admin_url', array( __CLASS__, 'default_admin_url' ), 10, 2 );
		// Before Minn_Admin_Bar::suppress_core_bar (100), so a 'minn' policy
		// still lets the Minn bar make the call for its own render.
		add_filter( 'show_admin_bar', array( __CLASS__, 'enforce_toolbar_policy' ), 99 );
		add_action( 'init', array( __CLASS__, 'register_x_oembed' ) );
		add_action( 'init', array( __CLASS__, 'register_oembed_refresh' ), 20 );
		add_action( 'init', array( __CLASS__, 'register_toolbar_meta' ) );
		add_action( 'wp_ajax_minn_plugin_status', array( __CLASS__, 'ajax_plugin_status' ) );
	}

	/**
	 * Plugin activate/deactivate over admin-ajax instead of wp/v2/plugins.
	 * An admin-ajax request bootstraps wp-admin, so is_admin() is genuinely
	 * true and the admin includes are loaded — the context activation hooks
	 * were written for. REST is neither admin nor CLI, and plugins that gate
	 * their loading on is_admin() fatal there (Breeze references its
	 * ecommerce class during activation on WooCommerce sites; it will not
	 * be the last with that shape). Accepts the REST-style plugin id
	 * (basename sans .php) so the client speaks one dialect.
	 */
	public static function ajax_plugin_status() {
		check_ajax_referer( 'minn-plugin-status' );
		if ( ! current_user_can( 'activate_plugins' ) ) {
			wp_send_json_error( array( 'message' => __( 'Sorry, you are not allowed to manage plugins for this site.' ) ), 403 );
		}
		$id     = isset( $_POST['plugin'] ) ? sanitize_text_field( wp_unslash( $_POST['plugin'] ) ) : '';
		$status = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : '';
		if ( '' === $id || validate_file( $id ) || ! in_array( $status, array( 'active', 'inactive' ), true ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid plugin or status.', 'minn-admin' ) ), 400 );
		}
		$file = $id . '.php';
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$all = get_plugins();
		if ( ! isset( $all[ $file ] ) ) {
			wp_send_json_error( array( 'message' => __( 'Plugin not found.', 'minn-admin' ) ), 404 );
		}
		$denied = self::plugin_toggle_denied( $file, 'active' === $status );
		if ( $denied ) {
			wp_send_json_error( array( 'message' => $denied->get_error_message() ), 403 );
		}
		if ( 'active' === $status ) {
			$result = activate_plugin( $file, '', self::plugin_toggle_is_network( $file, true ) );
			if ( is_wp_error( $result ) ) {
				wp_send_json_error( array( 'message' => wp_strip_all_tags( $result->get_error_message() ) ), 500 );
			}
		} else {
			deactivate_plugins( $file, false, self::plugin_toggle_is_network( $file, false ) );
		}
		wp_send_json_success( array( 'plugin' => $id, 'status' => $status ) );
	}

	/**
	 * A real sign-out leaves a short-lived marker for the login screen that
	 * follows it. The loggedout query arg alone can't be trusted: any site
	 * can link a person to wp-login.php?loggedout=true.
	 */
	public static function mark_logout_for_drafts() {
		if ( ! headers_sent() ) {
			setcookie( 'minn_net_purge', '1', time() + 120, COOKIEPATH ? COOKIEPATH : '/', COOKIE_DOMAIN, is_ssl(), false );
		}
	}

	/** After a real sign-out lands on wp-login: drop the editor's localStorage drafts. */
	public static function clear_local_drafts_on_logout() {
		if ( empty( $_GET['loggedout'] ) || empty( $_COOKIE['minn_net_purge'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$path = esc_js( COOKIEPATH ? COOKIEPATH : '/' );
		echo "<script>try{Object.keys(localStorage).forEach(function(k){if(k.indexOf('minn-net-')===0)localStorage.removeItem(k);});document.cookie='minn_net_purge=; Max-Age=0; path={$path}';}catch(e){}</script>\n";
	}

	/**
	 * May the current user flip THIS plugin's activation from a per-site surface?
	 *
	 * The per-object `activate_plugin` meta cap is not enough on its own. Core
	 * only folds manage_network_plugins into it when the network HIDES the
	 * plugins menu (capabilities.php reads menu_items['plugins']), so on a
	 * network that grants subsite administrators that menu the meta cap passes
	 * for a network-active plugin too. wp-admin still refuses — plugins.php
	 * redirects away when ! is_network_admin() && is_plugin_active_for_network()
	 * and passes is_network_admin() as $network_wide — and core's REST
	 * controller answers rest_cannot_manage_network_plugins / rest_network_only_plugin.
	 * These are those guards, so one tenant cannot disable a plugin for every
	 * site on the network, or force a network-only plugin on to all of them.
	 *
	 * @param string $file Plugin file relative to the plugins directory.
	 * @param bool   $on   True to activate, false to deactivate.
	 * @return WP_Error|null Error to answer with, or null when the change is allowed.
	 */
	public static function plugin_toggle_denied( $file, $on = true ) {
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		// Core's Plugins screen asks the meta cap for the direction: a host
		// that pins a plugin on filters deactivate_plugin, not activate_plugin.
		if ( ! current_user_can( $on ? 'activate_plugin' : 'deactivate_plugin', $file ) ) {
			return new WP_Error( 'forbidden', __( 'Sorry, you are not allowed to manage this plugin.', 'minn-admin' ) );
		}
		if ( ! is_multisite() || self::network_plugins_owner() ) {
			return null;
		}
		if ( is_plugin_active_for_network( $file ) ) {
			return new WP_Error( 'network_active', __( 'That plugin is turned on for the whole network, so only a network administrator can change it.', 'minn-admin' ) );
		}
		if ( is_network_only_plugin( $file ) ) {
			return new WP_Error( 'network_only', __( 'That plugin can only run network-wide, so only a network administrator can turn it on.', 'minn-admin' ) );
		}
		return null;
	}

	/**
	 * Whether the current user may change a plugin for the whole network: the
	 * network Plugins gate (adapters/network.php), which asks
	 * manage_network_plugins on the main site and the network's owner. The
	 * write fence keeps the network's plugin list for that owner but never
	 * arms on admin-ajax, so this path refuses anyone else itself; a holder
	 * of the capability who is not the owner gets the per-site answers.
	 *
	 * @return bool
	 */
	private static function network_plugins_owner() {
		return function_exists( 'minn_admin_network_can_activate_plugins' ) && minn_admin_network_can_activate_plugins();
	}

	/**
	 * The explicit $network_wide to hand activate_plugin()/deactivate_plugins().
	 *
	 * Never leave it at the default: deactivate_plugins() reads null as "yes,
	 * network-wide" for a network-active plugin, and activate_plugin() lets
	 * is_network_only_plugin() force it true. Passing the value outright means
	 * a per-site request can only ever become a network write for the network's
	 * owner, which plugin_toggle_denied() has confirmed.
	 *
	 * @param string $file       Plugin file relative to the plugins directory.
	 * @param bool   $activating True when turning the plugin on.
	 * @return bool
	 */
	public static function plugin_toggle_is_network( $file, $activating ) {
		if ( ! is_multisite() || ! self::network_plugins_owner() ) {
			return false;
		}
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return $activating
			? is_network_only_plugin( $file )
			: is_plugin_active_for_network( $file );
	}

	/**
	 * Expose core's per-user "Show Toolbar when viewing site" preference
	 * (user meta show_admin_bar_front, 'true'/'false' STRINGS — core's own
	 * storage) over REST so Your profile can flip it. Writes are limited to
	 * whoever can edit that user, exactly like the wp-admin profile screen.
	 */
	public static function register_toolbar_meta() {
		register_meta(
			'user',
			'show_admin_bar_front',
			array(
				'type'              => 'string',
				'single'            => true,
				'default'           => 'true',
				// Edit context only, as core registers persisted_preferences:
				// the public users endpoint lists every author who published
				// something, and a person's toolbar choice is not for it.
				'show_in_rest'      => array(
					'schema' => array(
						'type'    => 'string',
						'context' => array( 'edit' ),
					),
				),
				'sanitize_callback' => function ( $value ) {
					return 'false' === $value ? 'false' : 'true';
				},
				'auth_callback'     => function ( $allowed, $meta_key, $object_id ) {
					return current_user_can( 'edit_user', $object_id );
				},
			)
		);
	}

	/**
	 * Installed locales for the per-user Language picker on Your profile:
	 * [value, label] pairs. '' is the site default and en_US is always
	 * offered. Labels resolve from core's cached translations list when
	 * present (the available_translations site transient) — never a
	 * network call at boot; unknown codes fall back to the code itself.
	 */
	public static function available_languages() {
		$translations = get_site_transient( 'available_translations' );
		$out          = array( array( '', __( 'Site default', 'minn-admin' ) ) );
		foreach ( array_unique( array_merge( array( 'en_US' ), get_available_languages() ) ) as $code ) {
			if ( 'en_US' === $code ) {
				$label = 'English (United States)';
			} elseif ( is_array( $translations ) && isset( $translations[ $code ]['native_name'] ) ) {
				$label = $translations[ $code ]['native_name'];
			} else {
				$label = $code;
			}
			$out[] = array( $code, $label );
		}
		return $out;
	}

	/**
	 * Core refreshes a post's oEmbed caches only from the CLASSIC editor's
	 * ajax hook — REST saves never do, so a cached '{{unknown}}' failure
	 * (e.g. x.com before the provider fix) sticks forever. Refresh the
	 * caches whenever a post is saved through REST, the way that hook does:
	 * cache_oembed() refetches only an entry older than core's oEmbed TTL
	 * (a day). Core stores a failure with no time and never renews the time
	 * of an entry whose refetch fails, which then reads as expired on every
	 * pass, so each entry this pass leaves without a current time gets one:
	 * without it any author could make the site fetch as many outside URLs
	 * as a post holds, as often as they save. A failure is retried once
	 * its time is past the site-wide TTL (a per-URL oembed_ttl filter is
	 * not consulted here).
	 */
	public static function register_oembed_refresh() {
		foreach ( get_post_types( array( 'show_in_rest' => true ), 'objects' ) as $type ) {
			add_action( 'rest_after_insert_' . $type->name, array( __CLASS__, 'refresh_oembed_cache' ) );
		}
	}

	public static function refresh_oembed_cache( $post ) {
		if ( empty( $post->ID ) || empty( $GLOBALS['wp_embed'] ) ) {
			return;
		}
		$GLOBALS['wp_embed']->cache_oembed( $post->ID );
		// Only an entry past the TTL was just tried; one the site keeps
		// longer is left to come due.
		$ttl = (int) apply_filters( 'oembed_ttl', DAY_IN_SECONDS, '', array(), $post->ID );
		foreach ( get_post_meta( $post->ID ) as $key => $values ) {
			if ( 0 !== strpos( $key, '_oembed_' ) || 0 === strpos( $key, '_oembed_time_' ) ) {
				continue;
			}
			$time_key = '_oembed_time_' . substr( $key, strlen( '_oembed_' ) );
			if ( (int) get_post_meta( $post->ID, $time_key, true ) < time() - max( $ttl, 1 ) ) {
				update_post_meta( $post->ID, $time_key, time() );
			}
		}
	}

	/**
	 * WordPress 7.0 ships oEmbed providers for twitter.com but not x.com, so
	 * x.com links resolve only through discovery — which the security filter
	 * (wp_filter_oembed_result) treats as untrusted and strips, because tweet
	 * embeds carry no iframe. Register x.com against its own publish endpoint
	 * so tweets embed like they used to, until core catches up.
	 */
	public static function register_x_oembed() {
		if ( ! function_exists( 'wp_oembed_get' ) ) {
			return;
		}
		$oembed = _wp_oembed_get_object();
		// Probe with a representative URL — core (or another plugin) may
		// already cover x.com. (Never substring-match the provider list:
		// mixcloud\.com contains "x\.com".)
		if ( false !== $oembed->get_provider( 'https://x.com/wordpress/status/1', array( 'discover' => false ) ) ) {
			return;
		}
		wp_oembed_add_provider( '#https?://(www\\.)?x\\.com/\\w{1,15}/status(es)?/.*#i', 'https://publish.x.com/oembed', true );
		wp_oembed_add_provider( '#https?://(www\\.)?x\\.com/\\w{1,15}$#i', 'https://publish.x.com/oembed', true );
	}

	/**
	 * Site-wide role policies for the admin experience (option
	 * minn_admin_role_defaults). Shape: role => array(
	 *   'signin'  => 'minn' | 'choice',              // always land in Minn after sign-in
	 *   'toolbar' => 'minn' | 'wp' | 'off' | 'choice', // which toolbar the role gets on the site
	 * ). The '*' entry is every role, including roles added later: a role
	 * without its own value for a setting follows it. 'choice' is a role's
	 * explicit "person chooses", which only matters when '*' enforces
	 * something. With no '*' entry an absent key means the person chooses,
	 * so an empty option leaves every profile switch behaving as before.
	 * Enforcement is an overlay resolved at read time: nobody's saved
	 * preference is written over, and a role returned to "person chooses"
	 * hands each account its previous choice back.
	 */
	public static function role_defaults() {
		$raw = get_option( 'minn_admin_role_defaults', array() );
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $role => $p ) {
			if ( ! is_array( $p ) ) {
				continue;
			}
			$entry = array();
			if ( isset( $p['signin'] ) && in_array( $p['signin'], array( 'minn', 'choice' ), true ) ) {
				$entry['signin'] = $p['signin'];
			}
			if ( isset( $p['toolbar'] ) && in_array( $p['toolbar'], array( 'minn', 'wp', 'off', 'choice' ), true ) ) {
				$entry['toolbar'] = $p['toolbar'];
			}
			if ( $entry ) {
				$out[ (string) $role ] = $entry;
			}
		}
		return $out;
	}

	/**
	 * The enforced policy for one user, resolved across their roles. Values
	 * are '' when the person chooses. A user holding several roles takes any
	 * enforced sign-in policy, and the strongest toolbar policy
	 * (minn > wp > off): when one role grants the Minn bar and another hides
	 * the toolbar, the grant wins. Minn enforcement needs Minn access, so a
	 * policy saved against a role that later loses edit_posts falls back to
	 * personal choice instead of stranding the account.
	 */
	public static function policy_for_user( $user_id = 0 ) {
		$uid = $user_id ? (int) $user_id : get_current_user_id();
		$out = array(
			'signin'  => '',
			'toolbar' => '',
		);
		if ( $uid <= 0 ) {
			return $out;
		}
		$defaults = self::role_defaults();
		if ( ! $defaults ) {
			return $out;
		}
		$user = get_userdata( $uid );
		if ( ! $user ) {
			return $out;
		}
		$rank = array(
			'minn' => 3,
			'wp'   => 2,
			'off'  => 1,
		);
		// A role's own value wins; without one it follows every role ('*').
		$every = isset( $defaults['*'] ) ? $defaults['*'] : array();
		foreach ( (array) $user->roles as $role ) {
			$p       = isset( $defaults[ $role ] ) ? $defaults[ $role ] : array();
			$signin  = isset( $p['signin'] ) ? $p['signin'] : ( isset( $every['signin'] ) ? $every['signin'] : '' );
			$toolbar = isset( $p['toolbar'] ) ? $p['toolbar'] : ( isset( $every['toolbar'] ) ? $every['toolbar'] : '' );
			if ( 'minn' === $signin ) {
				$out['signin'] = 'minn';
			}
			if ( isset( $rank[ $toolbar ] ) && ( '' === $out['toolbar'] || $rank[ $toolbar ] > $rank[ $out['toolbar'] ] ) ) {
				$out['toolbar'] = $toolbar;
			}
		}
		if ( 'minn' === $out['signin'] && ! user_can( $user, 'edit_posts' ) ) {
			$out['signin'] = '';
		}
		if ( 'minn' === $out['toolbar'] && ! user_can( $user, 'edit_posts' ) ) {
			$out['toolbar'] = '';
		}
		return $out;
	}

	/**
	 * A 'wp' or 'off' toolbar policy overrides the user's own toolbar
	 * preference on the front end. 'minn' passes through: the Minn bar's own
	 * gate (priority 100) suppresses the core bar when it renders.
	 */
	public static function enforce_toolbar_policy( $show ) {
		if ( ! did_action( 'plugins_loaded' ) || ! function_exists( 'is_user_logged_in' ) || ! function_exists( 'wp_get_current_user' ) ) {
			return $show;
		}
		if ( ! is_user_logged_in() ) {
			return $show;
		}
		$policy = self::policy_for_user();
		if ( 'wp' === $policy['toolbar'] ) {
			return true;
		}
		if ( 'off' === $policy['toolbar'] ) {
			return false;
		}
		return $show;
	}

	/**
	 * Per-user "Minn is the default admin" (stored on minn_admin_appearance).
	 * Falls back to the legacy site option until the user saves a profile
	 * preference. A role policy of 'minn' wins over the personal preference
	 * without overwriting it.
	 */
	public static function user_wants_default_admin( $user_id = 0 ) {
		$uid = $user_id ? (int) $user_id : get_current_user_id();
		if ( $uid <= 0 ) {
			return false;
		}
		$policy = self::policy_for_user( $uid );
		if ( 'minn' === $policy['signin'] ) {
			return true;
		}
		$ap = self::get_user_appearance( $uid );
		return ! empty( $ap['defaultAdmin'] );
	}

	/**
	 * Per-user front-end Minn admin bar opt-in (minn_admin_appearance.frontBar).
	 * A toolbar role policy overlays the preference: 'minn' forces the bar on,
	 * 'wp' and 'off' force it off.
	 */
	public static function user_wants_front_bar( $user_id = 0 ) {
		$uid = $user_id ? (int) $user_id : get_current_user_id();
		if ( $uid <= 0 ) {
			return false;
		}
		$policy = self::policy_for_user( $uid );
		if ( 'minn' === $policy['toolbar'] ) {
			return true;
		}
		if ( 'wp' === $policy['toolbar'] || 'off' === $policy['toolbar'] ) {
			return false;
		}
		$ap = self::get_user_appearance( $uid );
		return ! empty( $ap['frontBar'] );
	}

	/**
	 * REST bases of the post types where this user may edit only their own
	 * items. Keyed by rest_base so the client can look one up by the route it
	 * is about to call. Values are always true; absence means "no restriction".
	 */
	public static function own_only_types() {
		$out = array();
		foreach ( get_post_types( array( 'show_in_rest' => true ), 'objects' ) as $pt ) {
			$base = $pt->rest_base ? $pt->rest_base : $pt->name;
			// A type with no edit_others_* cap declared (some CPTs map every
			// cap to the same string) can't be reasoned about — leave it alone
			// rather than silently hiding other authors' rows.
			if ( empty( $pt->cap->edit_others_posts ) || empty( $pt->cap->edit_posts ) ) {
				continue;
			}
			if ( $pt->cap->edit_others_posts === $pt->cap->edit_posts ) {
				continue;
			}
			if ( ! current_user_can( $pt->cap->edit_others_posts ) ) {
				$out[ $base ] = true;
			}
		}
		return (object) $out;
	}

	/**
	 * Titles of the blocks plugins and themes register, by block name: what a
	 * block is called in the editor instead of its code name. Core's names
	 * already read as words once their namespace goes.
	 */
	public static function plugin_block_titles() {
		$out = array();
		foreach ( WP_Block_Type_Registry::get_instance()->get_all_registered() as $name => $type ) {
			if ( 0 !== strpos( $name, 'core/' ) && ! empty( $type->title ) ) {
				$out[ $name ] = self::plain_text( $type->title );
			}
		}
		return $out;
	}

	/**
	 * REST bases of the types this user can't add to, whatever the type's other
	 * caps say: a type can hold a fixed set of records that are edited but
	 * never added (create_posts mapped to do_not_allow).
	 */
	public static function no_create_types() {
		$out = array();
		foreach ( get_post_types( array( 'show_in_rest' => true ), 'objects' ) as $pt ) {
			if ( ! empty( $pt->cap->create_posts ) && ! current_user_can( $pt->cap->create_posts ) ) {
				$out[ $pt->rest_base ? $pt->rest_base : $pt->name ] = true;
			}
		}
		return (object) $out;
	}

	/**
	 * Minn editor URL for a post, or '' when the type isn't REST-editable in Minn.
	 */
	public static function editor_url_for_post( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return '';
		}
		$pto = get_post_type_object( $post->post_type );
		if ( ! $pto || empty( $pto->show_in_rest ) ) {
			return '';
		}
		$rest_base = ! empty( $pto->rest_base ) ? $pto->rest_base : $post->post_type;
		$path      = 'editor/' . rawurlencode( $rest_base ) . '/' . (int) $post->ID;
		if ( get_option( 'permalink_structure' ) ) {
			return trailingslashit( self::app_url() ) . $path;
		}
		// Plain permalinks: app boots via ?minn_admin=1, route rides the hash.
		return self::app_url() . '#/' . $path;
	}

	/**
	 * "Minn is the default admin" (per user): after signing in, land in Minn
	 * instead of the wp-admin dashboard. Only takes over the DEFAULT landing —
	 * an explicit redirect_to deep link still wins, and users who can't use
	 * Minn (no edit_posts) keep core behavior.
	 */
	/**
	 * App URL for an in-app route (`menus`, `editor/pages/12`). Honors the
	 * pretty-permalink vs hash-routing split that editor_url_for_post uses.
	 */
	public static function app_route_url( $route ) {
		$route = ltrim( (string) $route, '/' );
		if ( get_option( 'permalink_structure' ) ) {
			return trailingslashit( self::app_url() ) . $route;
		}
		return self::app_url() . '#/' . $route;
	}

	/**
	 * Front-end links to screens Minn actually has go to Minn when this user
	 * treats Minn as the default admin. Beaver Builder's empty-menu
	 * "Choose Menu" is the reported case (`admin_url( 'nav-menus.php' )`);
	 * the same rewrite covers Divi and Bricks fallbacks. wp-admin and REST
	 * keep the classic URL so those screens stay usable.
	 */
	public static function default_admin_url( $url, $path ) {
		if ( is_admin() || wp_doing_ajax() || wp_is_json_request() || wp_doing_cron() ) {
			return $url;
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return $url;
		}
		// This filter can run while plugins are still being included, before
		// pluggable.php exists. function_exists( 'is_user_logged_in' ) is not
		// enough: another plugin may define that helper itself in terms of
		// wp_get_current_user(), which is still missing, and the call fatals
		// on every front-end request. plugins_loaded is the first moment the
		// real pluggable functions and cookie auth both exist.
		if ( ! did_action( 'plugins_loaded' ) ) {
			return $url;
		}
		if ( ! function_exists( 'is_user_logged_in' ) || ! function_exists( 'wp_get_current_user' ) || ! is_user_logged_in() ) {
			return $url;
		}
		if ( ! self::user_wants_default_admin() ) {
			return $url;
		}
		$path = ltrim( (string) $path, '/' );
		if ( 0 !== strpos( $path, 'nav-menus.php' ) ) {
			return $url;
		}
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'edit_theme_options' ) || wp_is_block_theme() ) {
			return $url;
		}
		return self::app_route_url( 'menus' );
	}

	public static function login_redirect( $redirect_to, $requested, $user ) {
		if ( ! ( $user instanceof WP_User ) || ! $user->has_cap( 'edit_posts' ) ) {
			return $redirect_to;
		}
		if ( ! self::user_wants_default_admin( $user->ID ) ) {
			return $redirect_to;
		}
		$default_targets = array( '', admin_url(), admin_url( 'index.php' ) );
		if ( in_array( (string) $requested, $default_targets, true ) ) {
			return self::app_url();
		}
		return $redirect_to;
	}

	public static function register_route() {
		// Catch-all so app routes like /minn-admin/content resolve to the SPA.
		add_rewrite_rule( '^minn-admin(/.*)?$', 'index.php?' . self::QUERY_VAR . '=1', 'top' );
	}

	/**
	 * Self-healing rewrites: any site where Minn runs but the compiled rules
	 * lack its route gets one soft flush. Covers the multisite cases the
	 * activation hook cannot reach — network activation only flushes the site
	 * it runs in, and subsites that existed before activation keep serving
	 * 404 at /minn-admin/ until their rules are rebuilt. An empty rules
	 * option is left alone: core regenerates it lazily on this same request,
	 * with the route included.
	 */
	public static function maybe_heal_rewrites() {
		if ( ! get_option( 'permalink_structure' ) ) {
			return; // Plain permalinks: the ?minn_admin=1 fallback is the route.
		}
		$rules = get_option( 'rewrite_rules' );
		if ( ! is_array( $rules ) || ! $rules || isset( $rules['^minn-admin(/.*)?$'] ) ) {
			return;
		}
		// Latch it. This runs on wp_loaded for EVERY request, including
		// unauthenticated front-end hits, so on a site where the rule cannot
		// persist — another plugin filtering it out of rewrite_rules_array, a
		// read-only or racing options store — the condition never clears and
		// every uncached request rebuilds the whole ruleset and rewrites an
		// autoloaded option. One attempt per version is enough to heal the
		// case this exists for; anything else degrades to a 404 at
		// /minn-admin/, which is recoverable from the permalinks screen.
		if ( get_option( 'minn_admin_rewrites_healed' ) === MINN_ADMIN_VERSION ) {
			return;
		}
		update_option( 'minn_admin_rewrites_healed', MINN_ADMIN_VERSION, false );
		flush_rewrite_rules( false );
	}

	/**
	 * Drop every site's compiled rewrite rules so each rebuilds them lazily
	 * on its next request — with Minn's route when the plugin is active
	 * there, without it when not. Deleting the option (rather than flushing
	 * under switch_to_blog) sidesteps WP_Rewrite's unreliability in switched
	 * contexts and keeps network activation/deactivation O(sites) cheap.
	 */
	public static function invalidate_network_rewrites() {
		if ( ! is_multisite() || wp_is_large_network() ) {
			return;
		}
		$site_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 10000,
			)
		);
		foreach ( $site_ids as $site_id ) {
			switch_to_blog( $site_id );
			delete_option( 'rewrite_rules' );
			restore_current_blog();
		}
	}

	public static function query_vars( $vars ) {
		$vars[] = self::QUERY_VAR;
		return $vars;
	}

	/**
	 * Expose extra options over the core /wp/v2/settings endpoint so the
	 * Settings view can read/write them.
	 */
	public static function register_settings() {
		register_setting(
			'reading',
			'blog_public',
			array(
				'show_in_rest' => true,
				'type'         => 'integer',
				'default'      => 1,
			)
		);
		register_setting(
			'minn_admin',
			'minn_admin_maintenance',
			array(
				'show_in_rest' => true,
				'type'         => 'boolean',
				'default'      => false,
			)
		);
		// Legacy site option — no longer used (default admin is per-user opt-in
		// on minn_admin_appearance.defaultAdmin). Keep registered so old rows
		// don't fatals if something still reads the option.
		register_setting(
			'minn_admin',
			'minn_admin_default',
			array(
				'show_in_rest' => false,
				'type'         => 'boolean',
				'default'      => false,
			)
		);

		// wp-admin options core never put behind wp/v2/settings — same pattern
		// as blog_public above. Writes are gated by manage_options at the endpoint.
		// Single site only, as in core: options.php accepts these two only when
		// ! is_multisite(), because on a network open registration is the
		// network's call and each site's default role is set from Network
		// Admin, never by the site's own administrator.
		if ( ! is_multisite() ) {
			register_setting(
				'general',
				'users_can_register',
				array(
					'show_in_rest' => true,
					'type'         => 'integer',
					'default'      => 0,
				)
			);
			register_setting(
				'general',
				'default_role',
				array(
					'show_in_rest'      => true,
					'type'              => 'string',
					'default'           => 'subscriber',
					'sanitize_callback' => function ( $value ) {
						// Only real roles. Core's own sanitize_option has already
						// mapped an unknown one to subscriber before this runs.
						return wp_roles()->is_role( $value ) ? $value : get_option( 'default_role', 'subscriber' );
					},
				)
			);
			add_filter( 'rest_pre_update_setting', array( __CLASS__, 'keep_excluded_default_role' ), 10, 3 );
		}
		foreach ( array( 'comment_moderation', 'comment_registration' ) as $discussion_opt ) {
			register_setting(
				'discussion',
				$discussion_opt,
				array(
					'show_in_rest' => true,
					'type'         => 'integer',
					'default'      => 0,
				)
			);
		}
		register_setting(
			'discussion',
			'show_avatars',
			array(
				'show_in_rest' => true,
				'type'         => 'integer',
				'default'      => 1,
			)
		);
	}

	/**
	 * Roles core's New User Default Role picker leaves out unless one is
	 * already the default (options-general.php), through core's own filter.
	 *
	 * @return string[]
	 */
	public static function default_role_excluded_roles() {
		return array_values( array_map( 'strval', (array) apply_filters( 'default_role_dropdown_excluded_roles', array( 'administrator', 'editor' ) ) ) );
	}

	/**
	 * wp/v2/settings refuses a NEW pick of an excluded default role, as
	 * core's picker never offers one; re-sending the stored value (the
	 * settings form sends every field it shows) is not a new pick. Scoped to
	 * this route rather than the option's sanitize callback: core itself
	 * stores any real role, and WP-CLI or a role plugin setting one is not
	 * Minn's to refuse.
	 *
	 * @param bool   $handled Whether an earlier filter already handled the write.
	 * @param string $name    Setting name.
	 * @param mixed  $value   Value sent.
	 * @return bool True to skip the write and keep the stored role.
	 */
	public static function keep_excluded_default_role( $handled, $name, $value ) {
		if ( $handled || 'default_role' !== $name || ! is_string( $value ) ) {
			return $handled;
		}
		return $value !== get_option( 'default_role', 'subscriber' )
			&& in_array( $value, self::default_role_excluded_roles(), true );
	}

	/**
	 * URL of the Minn Admin app.
	 */
	/**
	 * Per-user Minn UI appearance. User meta key `minn_admin_appearance`.
	 *
	 * Shape:
	 *   { scheme: 'site'|'minn'|…|'custom', custom: { dark: {slot: #hex…}, light: {…} },
	 *     font: 'minn'|'wordpress', defaultAdmin, frontBar }
	 *
	 * 'site' (the default for anyone who never picked) follows the site's
	 * default appearance, set in Settings → Appearance (option
	 * minn_admin_site_appearance); effective_appearance() resolves it.
	 *
	 * Scheme slots map to CSS variables (status colors stay fixed). Soft/ring
	 * accents are derived client-side from accent.
	 */
	const APPEARANCE_META = 'minn_admin_appearance';

	/** Configurable scheme slots → CSS custom properties. */
	public static function scheme_slots() {
		return array(
			'bg'       => '--bg',
			'bg2'      => '--bg2',
			'panel'    => '--panel',
			'panel2'   => '--panel2',
			'hover'    => '--hover',
			'border'   => '--border',
			'border2'  => '--border2',
			'text'     => '--text',
			'text2'    => '--text2',
			'text3'    => '--text3',
			'accent'   => '--accent',
			'accent2'  => '--accent2',
			'accentFg' => '--accent-fg',
		);
	}

	/** Named schemes (not wp-admin color schemes). CSS owns the token maps. */
	public static function scheme_ids() {
		return array( 'minn', 'ocean', 'forest', 'amber', 'rose', 'coral', 'teal', 'slate', 'dusk' );
	}

	/**
	 * Default Minn tokens for dark/light — also the fill base for incomplete custom maps.
	 *
	 * @return array{dark:array<string,string>,light:array<string,string>}
	 */
	public static function scheme_base_tokens() {
		return array(
			'dark'  => array(
				'bg'       => '#0b0b0d',
				'bg2'      => '#101013',
				'panel'    => '#151518',
				'panel2'   => '#1b1b1f',
				'hover'    => '#202027',
				'border'   => '#242429',
				'border2'  => '#31313a',
				'text'     => '#ececed',
				'text2'    => '#9d9da7',
				'text3'    => '#63636d',
				'accent'   => '#6e62f5',
				'accent2'  => '#8a80f8',
				'accentFg' => '#ffffff',
			),
			'light' => array(
				'bg'       => '#f6f6f7',
				'bg2'      => '#ffffff',
				'panel'    => '#ffffff',
				'panel2'   => '#f4f4f6',
				'hover'    => '#eeeef1',
				'border'   => '#e7e7ea',
				'border2'  => '#dadade',
				'text'     => '#1a1a1f',
				'text2'    => '#5e5e69',
				'text3'    => '#9696a0',
				'accent'   => '#6a5ef2',
				'accent2'  => '#5a4ef0',
				'accentFg' => '#ffffff',
			),
		);
	}

	public static function appearance_defaults() {
		return array(
			// Follow the site's default palette until the person picks one.
			'scheme'       => 'site',
			'custom'       => self::scheme_base_tokens(),
			// Opt-in only — never seed from the old site option.
			'defaultAdmin' => false,
			// Front-end Minn admin bar (replaces the classic bar on the
			// public site for this user). Opt-in only.
			'frontBar'     => false,
			// UI look: Minn type and density, or WordPress admin type, size, and corners.
			'font'         => 'minn',
		);
	}

	/**
	 * Sanitize a single #rgb / #rrggbb value → lowercase #rrggbb or ''.
	 */
	public static function sanitize_hex_color( $hex ) {
		$hex = strtolower( trim( (string) $hex ) );
		if ( ! preg_match( '/^#([0-9a-f]{3}|[0-9a-f]{6})$/', $hex ) ) {
			return '';
		}
		if ( 4 === strlen( $hex ) ) {
			return '#' . $hex[1] . $hex[1] . $hex[2] . $hex[2] . $hex[3] . $hex[3];
		}
		return $hex;
	}

	/**
	 * Merge a partial slot map onto the Minn base for one mode.
	 *
	 * @param array  $partial Raw slot => hex map.
	 * @param string $mode    dark|light
	 * @return array<string,string>
	 */
	public static function normalize_scheme_tokens( $partial, $mode ) {
		$base  = self::scheme_base_tokens();
		$mode  = ( 'light' === $mode ) ? 'light' : 'dark';
		$out   = $base[ $mode ];
		$slots = array_keys( self::scheme_slots() );
		if ( ! is_array( $partial ) ) {
			return $out;
		}
		foreach ( $slots as $slot ) {
			if ( empty( $partial[ $slot ] ) ) {
				continue;
			}
			$hex = self::sanitize_hex_color( $partial[ $slot ] );
			if ( $hex ) {
				$out[ $slot ] = $hex;
			}
		}
		return $out;
	}

	/**
	 * A custom palette after a save: the colors it sends, by mode and slot,
	 * over the palette as stored. A partial map used to fill every slot it
	 * left out from Minn's base colors, so a save of one color reset the
	 * person's others, and a palette sent whole from a copy loaded earlier
	 * put back colors another session changed since. A color that is not a
	 * hex value keeps the stored one.
	 *
	 * @param mixed $stored  Stored { dark, light } slot maps.
	 * @param mixed $partial Sent { dark?, light? } slot maps.
	 * @return array
	 */
	public static function merge_custom_tokens( $stored, $partial ) {
		$out = is_array( $stored ) ? $stored : array();
		if ( ! is_array( $partial ) ) {
			return $out;
		}
		foreach ( array( 'dark', 'light' ) as $mode ) {
			if ( empty( $partial[ $mode ] ) || ! is_array( $partial[ $mode ] ) ) {
				continue;
			}
			$out[ $mode ] = isset( $out[ $mode ] ) && is_array( $out[ $mode ] ) ? $out[ $mode ] : array();
			foreach ( array_keys( self::scheme_slots() ) as $slot ) {
				$hex = isset( $partial[ $mode ][ $slot ] ) ? self::sanitize_hex_color( $partial[ $mode ][ $slot ] ) : '';
				if ( '' !== $hex ) {
					$out[ $mode ][ $slot ] = $hex;
				}
			}
		}
		return $out;
	}

	/**
	 * Normalize appearance meta / REST body. Migrates legacy {accent,custom:#hex}.
	 *
	 * @param mixed $raw User meta value or request params.
	 * @return array{scheme:string,custom:array{dark:array,light:array},font:string,defaultAdmin:bool,frontBar:bool}
	 */
	public static function normalize_appearance( $raw ) {
		$defaults = self::appearance_defaults();
		if ( ! is_array( $raw ) ) {
			return $defaults;
		}

		$font = isset( $raw['font'] ) ? sanitize_key( (string) $raw['font'] ) : 'minn';
		if ( 'wordpress' !== $font ) {
			$font = 'minn';
		}

		// The two preferences are read the same way whatever shape the rest of
		// the record takes: a legacy-shaped save must not reset them, which is
		// how a saved Minn bar or default-admin choice used to vanish.
		$default_admin = array_key_exists( 'defaultAdmin', $raw )
			&& ! empty( $raw['defaultAdmin'] )
			&& '0' !== (string) $raw['defaultAdmin']
			&& 'false' !== (string) $raw['defaultAdmin'];
		$front_bar = array_key_exists( 'frontBar', $raw )
			&& ! empty( $raw['frontBar'] )
			&& '0' !== (string) $raw['frontBar']
			&& 'false' !== (string) $raw['frontBar'];

		// Legacy v1: { accent: preset|custom, custom: '#hex' }.
		if ( ! isset( $raw['scheme'] ) && isset( $raw['accent'] ) ) {
			$accent = sanitize_key( (string) $raw['accent'] );
			$ids    = self::scheme_ids();
			if ( 'custom' === $accent ) {
				$hex = self::sanitize_hex_color( isset( $raw['custom'] ) ? $raw['custom'] : '' );
				$custom = $defaults['custom'];
				if ( $hex ) {
					// Seed both modes from Minn, swap brand accents only.
					foreach ( array( 'dark', 'light' ) as $mode ) {
						$custom[ $mode ]['accent'] = $hex;
						// Mild second tone: leave accent2 as base unless light needs darker.
						if ( 'light' === $mode ) {
							$custom[ $mode ]['accent2'] = $hex;
						} else {
							$custom[ $mode ]['accent2'] = $hex;
						}
					}
				}
				return array(
					'scheme'       => $hex ? 'custom' : 'minn',
					'custom'       => $custom,
					'defaultAdmin' => $default_admin,
					'frontBar'     => $front_bar,
					'font'         => $font,
				);
			}
			if ( in_array( $accent, $ids, true ) ) {
				return array(
					'scheme'       => $accent,
					'custom'       => $defaults['custom'],
					'defaultAdmin' => $default_admin,
					'frontBar'     => $front_bar,
					'font'         => $font,
				);
			}
			return $defaults;
		}

		$ids    = self::scheme_ids();
		$scheme = isset( $raw['scheme'] ) ? sanitize_key( (string) $raw['scheme'] ) : 'site';
		if ( 'custom' !== $scheme && 'site' !== $scheme && ! in_array( $scheme, $ids, true ) ) {
			$scheme = 'minn';
		}

		$custom_in = isset( $raw['custom'] ) && is_array( $raw['custom'] ) ? $raw['custom'] : array();
		// Legacy custom was a string hex — ignore here (handled above).
		if ( ! is_array( $custom_in ) ) {
			$custom_in = array();
		}
		$custom = array(
			'dark'  => self::normalize_scheme_tokens( isset( $custom_in['dark'] ) ? $custom_in['dark'] : array(), 'dark' ),
			'light' => self::normalize_scheme_tokens( isset( $custom_in['light'] ) ? $custom_in['light'] : array(), 'light' ),
		);

		// Opt-in only: true only when the user explicitly saved defaultAdmin.


		return array(
			'scheme'       => $scheme,
			'custom'       => $custom,
			'defaultAdmin' => $default_admin,
			'frontBar'     => $front_bar,
			'font'         => $font,
		);
	}

	public static function get_user_appearance( $user_id = 0 ) {
		$uid = $user_id ? (int) $user_id : get_current_user_id();
		if ( $uid <= 0 ) {
			return self::appearance_defaults();
		}
		return self::normalize_appearance( get_user_meta( $uid, self::APPEARANCE_META, true ) );
	}

	public static function save_user_appearance( $user_id, $raw ) {
		$uid  = (int) $user_id;
		$norm = self::normalize_appearance( $raw );
		update_user_meta( $uid, self::APPEARANCE_META, $norm );
		return $norm;
	}

	const SITE_APPEARANCE_OPTION = 'minn_admin_site_appearance';

	/**
	 * The site's default appearance: the palette everyone whose scheme is
	 * 'site' sees, and the light/dark mode a device starts in until its
	 * person picks one ('system' follows the device).
	 *
	 * @return array{scheme:string,custom:array{dark:array,light:array},mode:string}
	 */
	public static function site_appearance() {
		$raw  = get_option( self::SITE_APPEARANCE_OPTION, array() );
		$raw  = is_array( $raw ) ? $raw : array();
		$norm = self::normalize_appearance( array_merge( array( 'scheme' => 'minn' ), $raw ) );
		$mode = isset( $raw['mode'] ) && in_array( $raw['mode'], array( 'dark', 'light' ), true ) ? $raw['mode'] : 'system';
		return array(
			'scheme' => 'site' === $norm['scheme'] ? 'minn' : $norm['scheme'],
			'custom' => $norm['custom'],
			'mode'   => $mode,
		);
	}

	public static function save_site_appearance( $raw ) {
		$raw  = is_array( $raw ) ? $raw : array();
		$norm = self::normalize_appearance( array_merge( array( 'scheme' => 'minn' ), $raw ) );
		$out  = array(
			'scheme' => 'site' === $norm['scheme'] ? 'minn' : $norm['scheme'],
			'custom' => $norm['custom'],
			'mode'   => isset( $raw['mode'] ) && in_array( $raw['mode'], array( 'dark', 'light' ), true ) ? $raw['mode'] : 'system',
		);
		update_option( self::SITE_APPEARANCE_OPTION, $out );
		return self::site_appearance();
	}

	/**
	 * Minn's own mark as an SVG favicon, in the accent the current person
	 * sees (their palette, or the site default's), for sites without a Site
	 * Icon. Preset accents mirror SCHEME_PRESETS in app.js.
	 *
	 * @return string data: URI.
	 */
	public static function default_favicon_uri() {
		$ap      = self::effective_appearance();
		$presets = array(
			'minn'   => '#6e62f5',
			'ocean'  => '#3b82f6',
			'forest' => '#34a06c',
			'amber'  => '#d4923a',
			'rose'   => '#d063b0',
			'coral'  => '#e06b5a',
			'teal'   => '#2aa8a0',
			'slate'  => '#7b8599',
			'dusk'   => '#9b7aef',
		);
		$accent = '#6e62f5';
		$fg     = '#ffffff';
		if ( 'custom' === $ap['scheme'] ) {
			$accent = self::sanitize_hex_color( $ap['custom']['dark']['accent'] ) ?: $accent;
			$fg     = self::sanitize_hex_color( $ap['custom']['dark']['accentFg'] ) ?: $fg;
		} elseif ( isset( $presets[ $ap['scheme'] ] ) ) {
			$accent = $presets[ $ap['scheme'] ];
		}
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64">'
			. '<rect width="64" height="64" rx="15" fill="' . $accent . '"/>'
			. '<text x="32" y="45" text-anchor="middle" font-family="-apple-system,BlinkMacSystemFont,Segoe UI,Helvetica,Arial,sans-serif" font-size="42" font-weight="700" fill="' . $fg . '">m</text>'
			. '</svg>';
		return 'data:image/svg+xml,' . rawurlencode( $svg );
	}

	/**
	 * What a user actually sees: their own record, with a 'site' scheme
	 * swapped for the site default's palette.
	 */
	public static function effective_appearance( $user_id = 0 ) {
		$ap = self::get_user_appearance( $user_id );
		if ( 'site' === $ap['scheme'] ) {
			$site         = self::site_appearance();
			$ap['scheme'] = $site['scheme'];
			$ap['custom'] = $site['custom'];
		}
		return $ap;
	}

	/**
	 * Whether the site permits dashboard-driven code editing.
	 *
	 * DISALLOW_FILE_EDIT is the directive a site owner sets to stop anyone,
	 * administrators included, reaching PHP on disk from the dashboard; core
	 * folds it into edit_files via map_meta_cap. DISALLOW_FILE_MODS is the
	 * broader "no filesystem changes" switch. Minn is presented as the whole
	 * admin surface, so a hardened wp-config must describe what Minn will do
	 * too, not just what wp-admin will.
	 *
	 * Deliberately consulted only where code is written or executed: the
	 * wp-config writer and PHP snippet authoring. Ordinary content and
	 * stylesheet editing are not file editing.
	 */
	/**
	 * The id from the ROUTE PATH, ignoring body and query.
	 *
	 * WP_REST_Request resolves JSON, then POST, then GET, and only then URL
	 * parameters, so a stray id in a payload silently retargets a verb while
	 * the path -- and the confirmation the operator read -- named something
	 * else. Destructive verbs should never be steered that way.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param string          $key     Parameter name.
	 * @return string
	 */
	public static function path_param( $request, $key = 'id' ) {
		$url = $request->get_url_params();
		return isset( $url[ $key ] ) ? (string) $url[ $key ] : '';
	}

	/**
	 * Whether a value sent back equals the value the read served for it.
	 *
	 * The editor's field panels send every value they show whenever any one
	 * of them changes. A write skips (or, where the store needs every key,
	 * passes back untouched) a value equal to what the read handed out, so an
	 * untouched field never goes through a cleaner, a parser or a slashing
	 * layer that could change it: a vendor's own form stored it, and nobody
	 * edited it. tests/roundtrip-panels.test.php holds every panel to this.
	 *
	 * A read shows each known credential as its egress mask, so a text or
	 * structured value that holds one comes back masked: it is unchanged when
	 * it equals the whole stored value masked (Minn_Admin_Egress::served_as()).
	 * Pass the STORED value, as the read built it before the fence.
	 *
	 * @param mixed  $sent   Value the client sent.
	 * @param mixed  $served Value the read served for the same field.
	 * @param string $kind   'bool' (on/off), 'number' (numeric), 'list' (a set)
	 *                       or 'text' (line endings normalized).
	 * @return bool
	 */
	public static function unchanged( $sent, $served, $kind = 'text' ) {
		if ( 'bool' === $kind ) {
			// One reading of on/off with the settings tier: "OFF" and " false "
			// are off too.
			$on = function ( $v ) {
				return class_exists( 'Minn_Admin_Kernel_Settings' ) ? Minn_Admin_Kernel_Settings::on( $v ) : ( ! empty( $v ) && 'false' !== $v && '0' !== (string) $v && 'off' !== $v );
			};
			return $on( $sent ) === $on( $served );
		}
		if ( 'list' === $kind ) {
			$a = array_map( 'strval', (array) $sent );
			$b = array_map( 'strval', (array) $served );
			sort( $a );
			sort( $b );
			return $a === $b;
		}
		if ( ( null === $sent || '' === $sent ) && ( null === $served || '' === $served ) ) {
			return true;
		}
		if ( ! is_scalar( $sent ) || ! is_scalar( $served ) ) {
			return wp_json_encode( $sent ) === wp_json_encode( $served ) || Minn_Admin_Egress::served_as( $sent, $served );
		}
		if ( 'number' === $kind && is_numeric( $sent ) && is_numeric( $served ) ) {
			// Whole numbers compare as digits: a float keeps about fifteen, so
			// two long ids that differ only at the end would read as equal and
			// the edit would be dropped. A fraction or exponent compares as a
			// number ('1.50' is '1.5').
			$whole = function ( $v ) {
				if ( ! preg_match( '/^([+-]?)0*(\d+)$/', trim( (string) $v ), $m ) ) {
					return null;
				}
				return ( '-' === $m[1] && '0' !== $m[2] ? '-' : '' ) . $m[2];
			};
			$a = $whole( $sent );
			$b = $whole( $served );
			if ( null !== $a && null !== $b ) {
				return $a === $b;
			}
			return (float) $sent === (float) $served;
		}
		$sent   = str_replace( "\r\n", "\n", (string) $sent );
		$served = str_replace( "\r\n", "\n", (string) $served );
		return $sent === $served || Minn_Admin_Egress::served_as( $sent, $served );
	}

	/**
	 * A stamp of what a page loaded, for a save to prove it saw the latest.
	 *
	 * A page that saves a whole object back (a field group, a form) writes
	 * its copy over the store. If the store changed after the page loaded
	 * (another tab, the vendor's own screen, a sync), that copy would put the
	 * older version back and delete what was added. The read hands out this
	 * stamp of the object as it was; the save recomputes it and refuses with
	 * a 409 when they differ, so the person reloads instead of overwriting.
	 *
	 * @param mixed $data The object as the page's read serves it.
	 * @return string
	 */
	public static function stamp( $data ) {
		return md5( (string) wp_json_encode( $data ) );
	}

	/**
	 * The 409 a save answers when its stamp no longer matches the store.
	 *
	 * @param mixed  $sent    The stamp the client sent.
	 * @param string $current The stamp of the object as stored now.
	 * @return WP_Error|null Null when the save may go ahead.
	 */
	public static function stale( $sent, $current ) {
		if ( is_string( $sent ) && '' !== $sent && hash_equals( $current, $sent ) ) {
			return null;
		}
		return new WP_Error( 'minn_stale', __( 'This changed since you opened it. Reload to get the latest version, then make your changes again.', 'minn-admin' ), array( 'status' => 409 ) );
	}

	/**
	 * Decode a PHP-serialized blob another plugin stored, as data only.
	 *
	 * This is the one sanctioned way for an adapter to read a serialized
	 * third-party value: no class is ever instantiated (allowed_classes is
	 * off, so an object payload comes back as __PHP_Incomplete_Class) and a
	 * payload that carries an object anywhere inside it is refused whole,
	 * because none of the stores adapters read hold objects and a visitor
	 * who can type a serialized string into a form field must not be able
	 * to hand one back to the site. Arrays and scalars round-trip; anything
	 * else, or an undecodable blob, yields $default.
	 *
	 * @param mixed $value   Stored value (a non-string is returned as is).
	 * @param mixed $default What an undecodable or object-bearing blob yields.
	 * @return mixed
	 */
	public static function decode_serialized( $value, $default = null ) {
		if ( ! is_string( $value ) ) {
			return $value;
		}
		if ( ! is_serialized( $value ) ) {
			return $default;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
		$decoded = @unserialize( $value, array( 'allowed_classes' => false ) );
		if ( false === $decoded && 'b:0;' !== $value ) {
			return $default;
		}
		return self::holds_object( $decoded ) ? $default : $decoded;
	}

	/**
	 * Whether a decoded value contains an object anywhere inside it.
	 *
	 * Refuses what it cannot see: an array nested deeper than the walk
	 * goes counts as holding an object, so a payload can never hide one
	 * under enough wrapping to slip past the refusal.
	 */
	private static function holds_object( $value, $depth = 0 ) {
		if ( is_object( $value ) ) {
			return true;
		}
		if ( is_array( $value ) ) {
			if ( $depth >= 32 ) {
				return true;
			}
			foreach ( $value as $item ) {
				if ( self::holds_object( $item, $depth + 1 ) ) {
					return true;
				}
			}
		}
		return false;
	}

	public static function code_edits_allowed() {
		if ( defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT ) {
			return false;
		}
		if ( defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS ) {
			return false;
		}
		return true;
	}

	/**
	 * A network's upload limits for a file Minn writes outside core's media
	 * routes: the per-file size limit, the site's space left and its quota.
	 * wp-admin enforces these through check_upload_size(), hooked on
	 * wp_handle_upload_prefilter only by the wp-admin includes, so a REST
	 * request never reaches it; core's own REST media controller asks the
	 * same three questions itself. Returns null when the file may be written,
	 * or a WP_Error to answer with (never check_upload_size(), which dies).
	 *
	 * @param int $bytes The file's size.
	 * @return WP_Error|null
	 */
	public static function upload_limit_error( $bytes ) {
		if ( ! is_multisite() || get_site_option( 'upload_space_check_disabled' ) ) {
			return null;
		}
		$bytes = (int) $bytes;
		if ( $bytes > get_upload_space_available() ) {
			/* translators: %s: the file's size in kilobytes. */
			return new WP_Error( 'minn_upload_limited_space', sprintf( __( 'Not enough space to upload. %s KB needed.', 'minn-admin' ), number_format_i18n( $bytes / KB_IN_BYTES ) ), array( 'status' => 400 ) );
		}
		$max_kb = (int) get_site_option( 'fileupload_maxk', 1500 );
		if ( $bytes > KB_IN_BYTES * $max_kb ) {
			/* translators: %s: the largest file allowed, in kilobytes. */
			return new WP_Error( 'minn_upload_file_too_big', sprintf( __( 'This file is too big. Files must be less than %s KB in size.', 'minn-admin' ), number_format_i18n( $max_kb ) ), array( 'status' => 400 ) );
		}
		if ( ! function_exists( 'upload_is_user_over_quota' ) ) {
			require_once ABSPATH . 'wp-admin/includes/ms.php';
		}
		if ( upload_is_user_over_quota( false ) ) {
			return new WP_Error( 'minn_upload_quota_exceeded', __( 'You have used your space quota. Please delete files before uploading.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		return null;
	}

	/**
	 * Whether the caller owns network-shared state.
	 *
	 * A plugin that keeps ONE store for the whole network — a backup archive
	 * directory, a base_prefix table, a site option — holds every tenant's
	 * data in it, so on multisite that is the network owner's, whatever
	 * per-site capability the plugin's own screens happen to ask for. The
	 * capability alone can never draw this line: core's multisite pass over
	 * map_meta_cap strips install_plugins, update_plugins and edit_files from
	 * a subsite administrator but leaves export, manage_options and every
	 * plugin-defined capability untouched. Most of these plugins say the same
	 * thing themselves by registering their admin under network_admin_menu,
	 * which shows a subsite administrator nothing at all.
	 *
	 * Call this in the adapter's *_active() check AND in every route's
	 * permission callback: an adapter whose surface is hidden but whose routes
	 * still answer is not gated, it is only quiet.
	 */
	public static function network_owner() {
		return ! is_multisite() || is_super_admin();
	}

	/**
	 * Whether the current user owns install-wide state: the database, the
	 * logs, wp-config. On a single network that is network_owner(). An
	 * install with several networks (WP Multi Network) shares one database
	 * and one set of logs, and is_super_admin() answers only for the CURRENT
	 * network's site_admins, so a secondary network's super admin would read
	 * the primary network's main site and every network's settings. They
	 * belong to the main network's super admins (the per-network test the WP
	 * Multi Network adapter makes; a global $super_admins list is one list).
	 *
	 * @return bool
	 */
	public static function install_owner() {
		if ( ! self::network_owner() ) {
			return false;
		}
		if ( ! is_multisite() || is_main_network() || isset( $GLOBALS['super_admins'] ) ) {
			return true;
		}
		$admins = array_map( 'strtolower', (array) get_network_option( get_main_network_id(), 'site_admins', array() ) );
		$user   = wp_get_current_user();
		return $user && $user->exists() && in_array( strtolower( $user->user_login ), $admins, true );
	}

	public static function app_url() {
		if ( get_option( 'permalink_structure' ) ) {
			return home_url( '/minn-admin/' );
		}
		return add_query_arg( self::QUERY_VAR, '1', home_url( '/' ) );
	}

	/**
	 * Multisite: the sites this user can open Minn on — the switcher's model
	 * (core's own admin-bar "My Sites" membership, narrowed to sites where
	 * the app would actually let them in).
	 *
	 * A site qualifies only when Minn is active there (network-wide or on
	 * that site) AND the user clears the same `edit_posts` gate the app's
	 * route enforces, so every entry leads somewhere usable rather than to a
	 * "not allowed" page or a 404. Each site's URL is read in ITS OWN
	 * context, because permalink structure (and therefore whether the app
	 * lives at /minn-admin/ or ?minn_admin=1) is per site.
	 *
	 * Returns [] off multisite, on large networks (get_blogs_of_user is not
	 * a query to run there), and when only the current site qualifies — the
	 * client hides the switcher on an empty list, so a one-site membership
	 * never renders a menu with nothing to switch to.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	const SITES_MENU_LIMIT = 8;

	/**
	 * The blog ids this user belongs to, newest membership last, or an empty
	 * array off multisite. One query; no per-site work.
	 *
	 * @return int[]
	 */
	/**
	 * Site visibility as the CURRENT user is allowed to see it.
	 *
	 * manage_options gets the full picture, the same as the REST route.
	 * Everyone else gets the state and the search-engine flag, which is what
	 * the banner renders, with the provider identities stripped: which
	 * maintenance, coming-soon or password plugin a site runs is
	 * reconnaissance, and it is not something a lower tier can act on anyway.
	 *
	 * @return array|null
	 */
	public static function visibility_for_current_user() {
		$v = minn_admin_site_visibility();
		if ( ! is_array( $v ) || current_user_can( 'manage_options' ) ) {
			return $v;
		}
		$v['providers'] = array();
		unset( $v['toggles'] );
		return $v;
	}

	public static function user_site_ids() {
		if ( ! is_multisite() ) {
			return array();
		}
		// The switcher's docblock promises this, and it was never implemented:
		// get_blogs_of_user() is an unbounded usermeta scan, which core's own
		// large-network threshold exists to keep off the hot path.
		if ( wp_is_large_network() ) {
			return array();
		}
		$uid = get_current_user_id();
		if ( ! $uid ) {
			return array();
		}
		$blogs = get_blogs_of_user( $uid );
		if ( ! is_array( $blogs ) ) {
			return array();
		}
		return array_map( 'intval', wp_list_pluck( $blogs, 'userblog_id' ) );
	}

	/**
	 * Describe specific sites for the switcher: name, address, and the app
	 * URL to jump to.
	 *
	 * Reading a site's name and permalink structure means entering its
	 * context, so this is O(sites passed in) and callers MUST pass a bounded
	 * page — never a whole network's worth of ids. That is why the boot
	 * payload caps at SITES_MENU_LIMIT and search is paginated: a network can
	 * have thousands of sites, and neither a page load nor a menu can carry
	 * them.
	 *
	 * A site is included only when Minn is active there and the user clears
	 * the app's own `edit_posts` gate, so every entry leads somewhere usable.
	 *
	 * @param int[] $ids Bounded list of blog ids.
	 * @return array<int, array<string, mixed>>
	 */
	public static function describe_sites( $ids ) {
		$uid = get_current_user_id();
		if ( ! $uid || ! $ids ) {
			return array();
		}
		$current = get_current_blog_id();
		$plugin  = plugin_basename( MINN_ADMIN_FILE );
		$network = (array) get_site_option( 'active_sitewide_plugins', array() );
		$net_on  = isset( $network[ $plugin ] );
		$out     = array();
		foreach ( $ids as $blog_id ) {
			$blog_id = (int) $blog_id;
			switch_to_blog( $blog_id );
			$active = $net_on || in_array( $plugin, (array) get_option( 'active_plugins', array() ), true );
			if ( $active && user_can( $uid, 'edit_posts' ) ) {
				$out[] = array(
					'id'      => $blog_id,
					'name'    => self::plain_text( get_bloginfo( 'name' ) ),
					'url'     => home_url( '/' ),
					'app'     => self::app_url(),
					'current' => $blog_id === $current,
				);
			}
			restore_current_blog();
		}
		usort(
			$out,
			function ( $a, $b ) {
				return strcasecmp( $a['name'], $b['name'] );
			}
		);
		return $out;
	}

	/**
	 * Multisite: the switcher's boot model — a CAPPED page of the sites this
	 * user can open Minn on, always including the one they are standing in,
	 * plus the true total so the client knows when to offer search instead of
	 * a longer menu.
	 *
	 * Returns an empty list when only one site qualifies (a menu with nothing
	 * to switch to is worse than no control) and off multisite.
	 *
	 * @return array{sites: array, total: int}
	 */
	public static function user_sites_payload() {
		if ( ! is_multisite() ) {
			// Off multisite the switcher has nothing of its own to list, but a
			// plugin that hosts several sites in one install (WP Freighter's
			// tenants) may supply the same shape. An entry carrying a `login`
			// route instead of an `app` URL is one the client reaches by
			// asking that route for a one-time link and following it.
			$payload = apply_filters( 'minn_admin_sites', array( 'sites' => array(), 'total' => 0 ) );
			if ( ! is_array( $payload ) || empty( $payload['sites'] ) || ! is_array( $payload['sites'] ) ) {
				return array( 'sites' => array(), 'total' => 0 );
			}
			// Same shape and the same rules the multisite branch produces:
			// display strings as plain text, `app` an http(s) URL, `login` a
			// REST route the client may ask (never a URL of its own).
			$sites = array();
			foreach ( $payload['sites'] as $site ) {
				if ( ! is_array( $site ) ) {
					continue;
				}
				$app   = isset( $site['app'] ) ? esc_url_raw( (string) $site['app'], array( 'http', 'https' ) ) : '';
				$login = isset( $site['login'] ) ? self::rest_route_or_null( (string) $site['login'] ) : null;
				$sites[] = array(
					'id'      => isset( $site['id'] ) && is_scalar( $site['id'] ) ? $site['id'] : '',
					'name'    => self::plain_text( isset( $site['name'] ) ? (string) $site['name'] : '' ),
					'url'     => isset( $site['url'] ) ? esc_url_raw( (string) $site['url'], array( 'http', 'https' ) ) : '',
					'app'     => $app,
					'login'   => (string) $login,
					'current' => ! empty( $site['current'] ),
				);
			}
			if ( count( $sites ) < 2 ) {
				return array( 'sites' => array(), 'total' => 0 );
			}
			return array(
				'sites' => $sites,
				'total' => max( (int) ( $payload['total'] ?? 0 ), count( $sites ) ),
			);
		}
		$ids = self::user_site_ids();
		if ( count( $ids ) < 2 ) {
			return array( 'sites' => array(), 'total' => 0 );
		}
		$current = get_current_blog_id();
		// The current site always earns a slot; the rest fill the cap in id
		// order, and the describe pass sorts what survives by name.
		$page = array_slice( array_values( array_diff( $ids, array( $current ) ) ), 0, self::SITES_MENU_LIMIT - 1 );
		if ( in_array( $current, $ids, true ) ) {
			array_unshift( $page, $current );
		}
		$sites = self::describe_sites( $page );
		if ( count( $sites ) < 2 ) {
			return array( 'sites' => array(), 'total' => 0 );
		}
		// `total` counts memberships, not qualifying sites: resolving that
		// exactly would cost the per-site work the cap exists to avoid. It
		// drives one decision only — whether to offer search — and erring
		// toward offering it is the safe direction.
		return array( 'sites' => $sites, 'total' => count( $ids ) );
	}

	/**
	 * A display string as plain text. Labels and names are HTML-context by
	 * WordPress convention — translators and plugins legitimately put
	 * &#039;, &amp; or &nbsp; in them because wp-admin prints them as HTML.
	 * Minn renders text, so decode before sending; the client re-escapes.
	 */
	public static function plain_text( $s ) {
		return html_entity_decode( wp_strip_all_tags( (string) $s ), ENT_QUOTES, 'UTF-8' );
	}

	public static function admin_bar_link( $bar ) {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		// Always a hard link into the Minn app (never "Edit in Minn Admin").
		$bar->add_node(
			array(
				'id'    => 'minn-admin',
				'title' => __( 'Minn Admin', 'minn-admin' ),
				'href'  => self::app_url(),
			)
		);

		// Only the admin-bar Edit Post/Page item is retargeted when this user
		// prefers Minn as default admin. wp-admin list tables and other
		// get_edit_post_link() consumers stay classic so wp-admin remains usable.
		if ( ! self::user_wants_default_admin() ) {
			return;
		}
		$edit = $bar->get_node( 'edit' );
		if ( ! $edit || empty( $edit->href ) ) {
			return;
		}
		// Front-end singular: current post. In wp-admin post.php, the edit node
		// is the current screen's post.
		$post_id = 0;
		if ( ! is_admin() && is_singular() ) {
			$obj = get_queried_object();
			if ( $obj instanceof WP_Post ) {
				$post_id = (int) $obj->ID;
			}
		} elseif ( is_admin() ) {
			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			if ( $screen && 'post' === $screen->base && ! empty( $GLOBALS['post'] ) ) {
				$post_id = (int) $GLOBALS['post']->ID;
			} elseif ( ! empty( $_GET['post'] ) ) {
				$post_id = (int) $_GET['post'];
			}
		}
		if ( $post_id <= 0 || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$minn = self::editor_url_for_post( $post_id );
		if ( ! $minn ) {
			return;
		}
		$bar->add_node(
			array(
				'id'   => 'edit',
				'href' => $minn,
			)
		);
	}

	/**
	 * Says which copy runs when Minn Admin is installed more than once.
	 *
	 * GitHub's source zips unpack to minn-admin-<version>/ and a branch
	 * download to minn-admin-main/, which WordPress installs beside
	 * minn-admin/ instead of replacing it. Only the copy that loads first runs
	 * (minn-admin.php keeps a second one out of the way), so a second copy
	 * that is active gets a notice on every admin screen, and one that is only
	 * installed gets a notice on Plugins. Also confirms the switch made when a
	 * second copy was activated.
	 */
	public static function copies_notice() {
		global $pagenow;
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		$own    = plugin_basename( MINN_ADMIN_FILE );
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$on_plugins = 'plugins.php' === $pagenow;
		$switch     = $on_plugins ? get_site_transient( 'minn_admin_copy_switch' ) : false;
		// The record is network-wide, so it is used up only by the copy it
		// names: another site's Plugins screen, where this copy is not the
		// one switched to, leaves it for the screen it was meant for.
		$mine = is_array( $switch ) && ( $switch['to'] ?? '' ) === $own;
		if ( $mine ) {
			delete_site_transient( 'minn_admin_copy_switch' );
		}
		// Only while the switch still stands: one made from WP-CLI is read on
		// the next visit to Plugins, by when it may have been undone.
		if ( $mine && ! in_array( $switch['off'] ?? '', $active, true ) ) {
			printf(
				'<div class="notice notice-info is-dismissible"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: 1: the version now running, 2: the version switched off, 3: its plugin folder. */
						__( 'Minn Admin %1$s is now the copy that runs. The other copy (version %2$s in plugins/%3$s) was deactivated, and you can delete it.', 'minn-admin' ),
						MINN_ADMIN_VERSION,
						(string) ( $switch['from'] ?? '' ),
						dirname( (string) ( $switch['off'] ?? '' ) )
					)
				)
			);
			return;
		}
		$others = array();
		foreach ( ( $on_plugins ? array_keys( get_plugins() ) : $active ) as $file ) {
			if ( ! is_string( $file ) || $file === $own || 'minn-admin.php' !== basename( $file ) || ! is_file( WP_PLUGIN_DIR . '/' . $file ) ) {
				continue;
			}
			$data = get_plugin_data( WP_PLUGIN_DIR . '/' . $file, false, false );
			if ( 'Minn Admin' === $data['Name'] ) {
				$others[ $file ] = (string) $data['Version'];
			}
		}
		foreach ( $others as $file => $version ) {
			if ( in_array( $file, $active, true ) ) {
				/* translators: 1: running version, 2: its plugin folder, 3: the other version, 4: its plugin folder. */
				$text  = __( 'Two copies of Minn Admin are active, but only one can run. Version %1$s in plugins/%2$s is running. Version %3$s in plugins/%4$s is not. Deactivate the copy you don\'t want, then delete it.', 'minn-admin' );
				$class = 'notice-warning';
			} elseif ( $on_plugins ) {
				/* translators: 1: running version, 2: its plugin folder, 3: the other version, 4: its plugin folder. */
				$text  = __( 'Another copy of Minn Admin is installed. Version %1$s in plugins/%2$s is the copy that runs. Version %3$s in plugins/%4$s is not active and gets no updates. If you don\'t need it, delete it.', 'minn-admin' );
				$class = 'notice-info';
			} else {
				continue;
			}
			printf(
				'<div class="notice %s"><p>%s</p></div>',
				esc_attr( $class ),
				esc_html( sprintf( $text, MINN_ADMIN_VERSION, dirname( $own ), $version, dirname( $file ) ) )
			);
		}
	}

	/**
	 * Deleting an idle copy in plugins/minn-admin from Plugins makes core
	 * delete every Minn language file too: it takes a plugin's folder for its
	 * text domain, and minn-admin is Minn's. The copy running from another
	 * folder still reads them, so they are kept aside and put back once the
	 * deletion is done.
	 *
	 * @param string $plugin_file The plugin being deleted.
	 */
	public static function keep_language_files( $plugin_file ) {
		$kept = self::language_files_at_risk( (string) $plugin_file, plugin_basename( MINN_ADMIN_FILE ) );
		if ( $kept ) {
			add_action(
				'shutdown',
				function () use ( $kept ) {
					self::put_back_files( $kept );
				}
			);
		}
	}

	/**
	 * Minn's language files, with their contents, when deleting $plugin_file
	 * would take them with it while $own keeps running.
	 *
	 * @param string $plugin_file The plugin being deleted.
	 * @param string $own         The running copy's plugin file.
	 * @return array<string,string>
	 */
	public static function language_files_at_risk( $plugin_file, $own ) {
		if ( 'minn-admin' !== dirname( $plugin_file ) || $plugin_file === $own || 'minn-admin' === dirname( $own ) ) {
			return array();
		}
		$kept = array();
		foreach ( (array) glob( WP_LANG_DIR . '/plugins/minn-admin-*' ) as $file ) {
			if ( is_string( $file ) && is_file( $file ) ) {
				$bytes = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				if ( false !== $bytes ) {
					$kept[ $file ] = $bytes;
				}
			}
		}
		return $kept;
	}

	/** @param array<string,string> $kept What language_files_at_risk() kept. */
	public static function put_back_files( array $kept ) {
		foreach ( $kept as $file => $bytes ) {
			if ( ! file_exists( $file ) ) {
				file_put_contents( $file, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
		}
	}

	public static function admin_menu() {
		add_menu_page(
			'Minn Admin',
			'Minn Admin',
			'edit_posts',
			'minn-admin',
			function () {
				printf(
					'<script>window.location.href = %s;</script><p><a href="%s">%s</a></p>',
					// JSON_HEX_TAG or a home_url containing </script> closes the
					// element and everything after it parses as HTML. Same flag
					// set the app shell uses in template.php.
					wp_json_encode( self::app_url(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ),
					esc_url( self::app_url() ),
					esc_html__( 'Open Minn Admin', 'minn-admin' )
				);
			},
			'dashicons-superhero-alt',
			2
		);
	}

	/**
	 * Maintenance mode over REST.
	 *
	 * template_redirect never runs for a REST request, so the holding page
	 * covered the front end, the feeds and the sitemaps while /wp-json/ went
	 * on answering with every published post. On a live site that is the same
	 * content either way; the case it matters for is the one the holding page
	 * is written for, a site being staged before launch, where the owner has
	 * every reason to think the content is not being served yet.
	 *
	 * Minn's own namespace gets no exemption: the people who can still use
	 * the app already pass maintenance_holds_back(), so a route-keyed
	 * exemption could only ever serve a caller that predicate held back
	 * (the same shape as the ?action=minn_ hole in maintenance_admin_entry).
	 *
	 * @param mixed $result Result from a previous filter.
	 * @return mixed
	 */
	public static function maintenance_rest( $result ) {
		if ( ! empty( $result ) ) {
			return $result;
		}
		$held = self::maintenance_holds_back();
		// This runs before core's cookie check (priority 100), which demotes
		// a cookie request carrying NO REST nonce to anonymous. Until then the
		// cookie still reads as the signed-in editor, so such a request is
		// judged the way core is about to judge it: held. Only a request that
		// core itself authenticated by cookie counts (core stores the string
		// 'malformed' when there is no cookie, so application passwords and
		// other header auth are untouched), and a PRESENT but stale nonce is
		// left to core's rest_cookie_invalid_nonce answer, which is what Minn
		// and the block editor refresh their nonce on.
		if ( ! $held && get_option( 'minn_admin_maintenance' ) && true === ( $GLOBALS['wp_rest_auth_cookie'] ?? null ) ) {
			$has_nonce = isset( $_REQUEST['_wpnonce'] ) || isset( $_SERVER['HTTP_X_WP_NONCE'] ); // phpcs:ignore WordPress.Security.NonceVerification
			$held      = ! $has_nonce;
		}
		if ( ! $held ) {
			return $result;
		}
		return new WP_Error(
			'minn_admin_maintenance',
			__( 'This site is undergoing maintenance.', 'minn-admin' ),
			array( 'status' => 503 )
		);
	}

	/**
	 * Is maintenance mode holding this caller back?
	 *
	 * One predicate, because the guard is applied from several entry points
	 * and five copies of "on, and not somebody allowed in" would drift.
	 *
	 * @return bool
	 */
	public static function maintenance_holds_back() {
		if ( ! get_option( 'minn_admin_maintenance' ) ) {
			return false;
		}
		return ! ( is_user_logged_in() && current_user_can( 'edit_posts' ) );
	}

	/**
	 * The PHP entry points that bypass both template_redirect and REST.
	 *
	 * admin-ajax and admin-post matter because both have an unauthenticated
	 * half: any plugin registering a wp_ajax_nopriv_ or admin_post_nopriv_
	 * handler keeps answering anonymous callers with the site's real content
	 * while the operator is looking at a holding page. The rest are the peers
	 * that sweep found: an anonymous caller could still read the bookmark list
	 * out of wp-links-opml.php, post a comment or a trackback into a site that
	 * is supposed to be closed, or register on a network being staged.
	 *
	 * Deliberately absent, and documented in security.md so the next reader
	 * knows this list is finished rather than unfinished: wp-login.php (you
	 * have to be able to log in to a site you are staging; only its register
	 * action is held, see maintenance_admin_entry), wp-cron.php (scheduled
	 * work should keep running behind the holding page) and WooCommerce's
	 * ?wc-api= webhook endpoint (a payment provider's callback about an
	 * order that already exists must not be lost to a holding page).
	 */
	const MAINTENANCE_ENTRY_SCRIPTS = array(
		'admin-ajax.php',
		'admin-post.php',
		'xmlrpc.php',
		'wp-comments-post.php',
		'wp-trackback.php',
		'wp-links-opml.php',
		'wp-signup.php',
		'wp-activate.php',
		'wp-mail.php',
	);

	/**
	 * Hold back the direct PHP entry points while maintenance mode is on.
	 *
	 * Every one of these requires wp-load.php, so they all reach `init` — which
	 * is earlier than the admin_init this used to ride, and is the one hook
	 * they share.
	 *
	 * There is deliberately no exemption for Minn's own ajax action here. The
	 * people the app works for already pass maintenance_holds_back(), so an
	 * exemption keyed on the request could only ever benefit a caller that
	 * predicate had held back: appending ?action=minn_x to xmlrpc.php walked
	 * straight past the holding page.
	 */
	public static function maintenance_admin_entry() {
		$script = isset( $_SERVER['SCRIPT_NAME'] ) ? basename( (string) $_SERVER['SCRIPT_NAME'] ) : '';
		// wp-login.php stays open so a site being staged can still be signed
		// into, but its registration form creates accounts on that site; hold
		// that one action the way wp-signup.php is held.
		// A login-URL plugin (Perfmatters, WPS Hide Login) serves wp-login.php
		// from its own slug and says so through $pagenow, not SCRIPT_NAME.
		$login    = 'wp-login.php' === $script || 'wp-login.php' === ( $GLOBALS['pagenow'] ?? '' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$register = $login && isset( $_REQUEST['action'] ) && 'register' === $_REQUEST['action'];
		if ( ! $register && ! in_array( $script, self::MAINTENANCE_ENTRY_SCRIPTS, true ) ) {
			return;
		}
		if ( ! self::maintenance_holds_back() ) {
			return;
		}
		status_header( 503 );
		nocache_headers();
		wp_die(
			esc_html__( 'This site is undergoing maintenance.', 'minn-admin' ),
			esc_html__( 'Maintenance', 'minn-admin' ),
			array( 'response' => 503 )
		);
	}

	/**
	 * Hold visitors' form posts to the front end while maintenance mode is on.
	 *
	 * Contact Form 7 (parse_request 20) and Gravity Forms (wp 9) process a
	 * POST to any page before template_redirect paints the holding page, so
	 * mail went out and entries (and, through a registration feed, accounts)
	 * were created on a closed site. Priority 15 on parse_request lets
	 * WordPress's own order supply every exemption instead of guessing them
	 * from the URL: REST is served at parse_request 10 and WooCommerce's
	 * wc-api payment callbacks at 0, both exiting before this runs, while
	 * wp-login.php, the login screens login-URL plugins move (they include
	 * it on wp_loaded) and WooCommerce's account forms (wp_loaded) never
	 * reach parse_request at all. Guessing at init locked logged-out
	 * administrators out of a moved login screen.
	 */
	public static function maintenance_front_post() {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET';
		if ( in_array( $method, array( 'GET', 'HEAD' ), true ) || ! self::maintenance_holds_back() ) {
			return;
		}
		status_header( 503 );
		nocache_headers();
		wp_die(
			esc_html__( 'This site is undergoing maintenance.', 'minn-admin' ),
			esc_html__( 'Maintenance', 'minn-admin' ),
			array( 'response' => 503 )
		);
	}

	/**
	 * Simple maintenance mode: show a 503 holding page to visitors when enabled.
	 */
	public static function maybe_maintenance_mode() {
		if ( ! self::maintenance_holds_back() ) {
			return;
		}
		status_header( 503 );
		header( 'Retry-After: 3600' );
		$title = esc_html( get_bloginfo( 'name' ) );
		/* translators: %s: the site title. */
		$page_title = esc_html( sprintf( __( '%s — Coming soon', 'minn-admin' ), get_bloginfo( 'name' ) ) );
		$message    = esc_html__( 'We’re making some improvements. Back soon.', 'minn-admin' );
		echo "<!doctype html><html><head><meta charset='utf-8'><meta name='viewport' content='width=device-width, initial-scale=1'><title>{$page_title}</title><style>body{font-family:system-ui,sans-serif;background:#0b0b0d;color:#ececed;display:flex;align-items:center;justify-content:center;height:100vh;margin:0}div{text-align:center}h1{font-size:22px;letter-spacing:-0.3px}p{color:#9d9da7}</style></head><body><div><h1>{$title}</h1><p>{$message}</p></div></body></html>";
		exit;
	}

	/**
	 * Whether something rewrites the login address away from stock wp-login.php.
	 *
	 * Compares the filtered wp_login_url() against the address WordPress builds
	 * with no plugin involved. Any difference (a renamed slug, a token in the
	 * query string, a custom login page) counts: the caller then avoids
	 * publishing that address to an anonymous visitor.
	 *
	 * @return bool
	 */
	public static function login_url_is_rewritten() {
		// Built exactly as get_site_url() builds it before its filter, so a
		// siteurl saved with a trailing slash is still "stock".
		$stock = set_url_scheme( (string) get_option( 'siteurl' ), 'login' ) . '/wp-login.php';
		return wp_login_url() !== $stock;
	}

	/**
	 * Serve the Minn Admin app at /minn-admin/.
	 */
	public static function maybe_render_app() {
		if ( ! get_query_var( self::QUERY_VAR ) ) {
			return;
		}
		if ( ! is_user_logged_in() ) {
			// auth_redirect() sends the visitor to wp_login_url(), and a login
			// hider (WPS Hide Login's secret slug, Solid Security's
			// itsec-hb-token) rewrites exactly that URL. Those plugins guard
			// wp-admin, never a front-end route, so redirecting from here
			// would print the hidden address in the Location header for
			// anyone who asks. When the login address is not the stock one,
			// hand the visitor to wp-admin instead and let the hider answer
			// the way it answers any anonymous wp-admin request.
			if ( self::login_url_is_rewritten() ) {
				nocache_headers();
				wp_safe_redirect( admin_url() );
				exit;
			}
			auth_redirect();
		}
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access Minn Admin.', 'minn-admin' ), 403 );
		}

		nocache_headers();
		header( 'X-Robots-Tag: noindex' );
		// Core sends these on every wp-admin/login screen via
		// send_frame_options_header(), hooked to admin_init/login_init —
		// neither fires for this front-end template_redirect route. Without
		// them the whole authenticated SPA (its live wp_rest + plugin nonces)
		// is framable for clickjacking, so send them here.
		header( 'X-Frame-Options: SAMEORIGIN' );
		header( "Content-Security-Policy: frame-ancestors 'self'" );
		header( 'Referrer-Policy: strict-origin-when-cross-origin' );

		// LiteSpeed Cache with ESI on swaps the nonces it knows (wp_rest among
		// them) for an <esi:include> tag that the LiteSpeed server fills from
		// a sub-request. In the boot payload that tag lands inside a JSON
		// string in an inline script: when the sub-request answers with
		// anything but the bare nonce, its markup closes the script early and
		// the rest of the payload prints on the page. This document is never
		// cached, so it has no use for ESI; the constant is LiteSpeed's own
		// switch, read each time a nonce is made.
		if ( ! defined( 'LITESPEED_ESI_OFF' ) ) {
			define( 'LITESPEED_ESI_OFF', true );
		}

		$boot = self::boot_payload();

		include MINN_ADMIN_DIR . 'includes/template.php';
		exit;
	}

	/**
	 * Capability flags that ride the boot payload. Recomputed on plugin
	 * toggle (editor-blocks re-poll) so WooCommerce caps appear the moment
	 * the plugin is activated, not after a hard reload.
	 *
	 * @return array
	 */
	public static function boot_caps() {
		return array(
			'plugins'      => current_user_can( 'activate_plugins' ),
			'update'       => current_user_can( 'update_plugins' ),
			'delete'       => current_user_can( 'delete_plugins' ),
			'install'      => current_user_can( 'install_plugins' ),
			'themes'       => current_user_can( 'switch_themes' ),
			'deleteThemes' => current_user_can( 'delete_themes' ),
			'updateThemes' => current_user_can( 'update_themes' ),
			// Core's own gate for the Update Translations button. On a
			// network this maps to the super admin, the same as core.
			'updateLanguages' => current_user_can( 'update_languages' ),
			'installThemes' => current_user_can( 'install_themes' ),
			// Uploading a zip (or installing one from a URL) is core's
			// separate upload_plugins / upload_themes, which hosts can deny.
			'uploadPlugins' => current_user_can( 'upload_plugins' ),
			'uploadThemes'  => current_user_can( 'upload_themes' ),
			'settings'     => current_user_can( 'manage_options' ),
			// The System page (and the database viewer it opens) sits behind
			// core's Site Health floor; don't offer a page that would 403.
			'system'       => Minn_Admin_REST::can_read_system(),
			// Licences are network-scoped on multisite (see
			// minn_admin_licenses_can_manage): the Licenses tab would 403
			// for a subsite administrator, so don't offer it to them.
			'licenses'     => function_exists( 'minn_admin_licenses_can_manage' )
				? minn_admin_licenses_can_manage()
				: current_user_can( 'manage_options' ),
			'moderate'     => current_user_can( 'moderate_comments' ),
			// A shop manager role can hold only the product taxonomies'
			// manage_product_terms; the Terms manager filters per taxonomy.
			'terms'        => current_user_can( 'manage_categories' )
				|| ( class_exists( 'WooCommerce' ) && current_user_can( 'manage_product_terms' ) ),
			'productTerms' => class_exists( 'WooCommerce' ) && current_user_can( 'manage_product_terms' ),
			'upload'       => current_user_can( 'upload_files' ),
			'users'        => current_user_can( 'list_users' ),
			'readPrivate'  => current_user_can( 'read_private_posts' ),
			'editPages'    => current_user_can( 'edit_pages' ),
			'createUsers'  => current_user_can( 'create_users' ),
			'editUsers'    => current_user_can( 'edit_users' ),
			'promoteUsers' => current_user_can( 'promote_users' ),
			'deleteUsers'  => current_user_can( 'delete_users' ),
			'orders'       => class_exists( 'WooCommerce' ) && current_user_can( 'edit_shop_orders' ),
			'products'     => class_exists( 'WooCommerce' ) && current_user_can( 'edit_products' ),
			// Coupons only when WC has them enabled (Settings → General →
			// Enable coupons). When off, shop_coupon is not registered and
			// wc/v3/coupons always 403s "cannot list resources" even for admins.
			'coupons'      => class_exists( 'WooCommerce' )
				&& ( ! function_exists( 'wc_coupons_enabled' ) || wc_coupons_enabled() )
				&& post_type_exists( 'shop_coupon' )
				&& current_user_can( 'edit_shop_coupons' ),
			// Customers REST is manage_woocommerce-gated in WC; shop managers
			// who can edit orders also get the list (read) when that cap holds.
			'customers'    => class_exists( 'WooCommerce' ) && (
				current_user_can( 'manage_woocommerce' ) || current_user_can( 'edit_shop_orders' )
			),
			// WooCommerce Subscriptions — same order cap; routes only exist
			// while the extension is active (B.wcs).
			'subscriptions' => class_exists( 'WooCommerce' )
				&& class_exists( 'WC_Subscriptions' )
				&& current_user_can( 'edit_shop_orders' ),
			// Store settings (Commerce): WooCommerce's own gate for its
			// Settings screens and every wc/v3 configuration route.
			'storeSettings' => class_exists( 'WooCommerce' ) && current_user_can( 'manage_woocommerce' ),
			'themeOptions' => current_user_can( 'edit_theme_options' ),
			'core'         => current_user_can( 'update_core' ),
			// Multisite-only: "Remove from this site" (per-site
			// membership). Deletion stays a Network Admin job there.
			'removeUsers'  => is_multisite() && current_user_can( 'remove_users' ),
			// Network-wide activation of plugins and themes: the network's
			// owner, asked on the main site (adapters/network.php).
			'networkPlugins' => is_multisite() && function_exists( 'minn_admin_network_can_activate_plugins' ) && minn_admin_network_can_activate_plugins(),
			'networkThemes'  => is_multisite() && function_exists( 'minn_admin_network_can_enable_themes' ) && minn_admin_network_can_enable_themes(),
			// Drives Settings → Design (Additional CSS). Core maps this
			// from unfiltered_html; multisite keeps it super-admin-only.
			'editCss'      => current_user_can( 'edit_css' ),
		);
	}

	/**
	 * Boot keys that go stale when a plugin or theme is toggled mid-session.
	 * editor-blocks re-polls this so Commerce nav (and similar flags) track
	 * live without a hard reload.
	 *
	 * @return array
	 */
	public static function session_features() {
		$wc_statuses = (object) array();
		if ( function_exists( 'wc_get_order_statuses' ) ) {
			$raw         = wc_get_order_statuses();
			$wc_statuses = (object) array_combine(
				array_map(
					static function ( $slug ) {
						return preg_replace( '/^wc-/', '', $slug );
					},
					array_keys( $raw )
				),
				array_values( $raw )
			);
		}
		return array(
			'caps'            => self::boot_caps(),
			'wc'              => class_exists( 'WooCommerce' ),
			'wcs'             => class_exists( 'WooCommerce' ) && class_exists( 'WC_Subscriptions' ),
			'wcOrderStatuses' => $wc_statuses,
			// Whether a deleted order goes to the Trash first. WooCommerce's
			// REST delete only trashes while EMPTY_TRASH_DAYS is above zero;
			// at zero the only delete is a permanent one.
			'wcTrash'         => class_exists( 'WooCommerce' ) && EMPTY_TRASH_DAYS > 0,
			'wcLowStock'      => class_exists( 'WooCommerce' )
				? max( 0, (int) get_option( 'woocommerce_notify_low_stock_amount', 2 ) )
				: 0,
			// The store currency, so a total the client adds up itself (a
			// customer's recent orders) and any order the REST list serves
			// without a symbol print the shop's money, never a guessed dollar.
			'wcCurrency'      => function_exists( 'get_woocommerce_currency_symbol' )
				? array(
					'code'   => get_woocommerce_currency(),
					'symbol' => html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ),
					// Where the symbol goes: left, right, left_space, right_space.
					'pos'    => (string) get_option( 'woocommerce_currency_pos', 'left' ),
				)
				: null,
			'comments'        => self::comments_enabled(),
			'wpMigrate'       => function_exists( 'minn_admin_wp_migrate_boot' ) ? minn_admin_wp_migrate_boot() : null,
			'wcpdf'           => function_exists( 'minn_admin_wcpdf_boot' ) ? minn_admin_wcpdf_boot() : null,
		);
	}

	/**
	 * The `window.MINN` boot payload.
	 *
	 * Extracted from maybe_render_app() so the locale slice can be rebuilt on
	 * demand: switching language without a reload means re-deriving exactly
	 * what the server rendered the first time, and a second hand-maintained
	 * copy of these keys would drift the moment either side gained one.
	 *
	 * @return array
	 */
	public static function boot_payload() {
		$user  = wp_get_current_user();
		$roles = array_values( $user->roles );
		$role  = $roles ? wp_roles()->role_names[ $roles[0] ] ?? $roles[0] : '';

		// Raw forms drive insertable_blocks' candidacy (so its shared render
		// probe caches per SITE, not per user); the per-user-filtered copy is
		// only the descriptor payload sent to the client. See insertable_blocks.
		$raw_block_forms = apply_filters( 'minn_admin_block_forms', array() );
		$block_forms     = self::filter_block_forms( $raw_block_forms );
		$sites_payload   = self::user_sites_payload();
		$features        = self::session_features();

		$boot = array(
			'restUrl'  => esc_url_raw( rest_url() ),
			// progress.php reads a bulk update's record without loading
			// WordPress, so the panel keeps moving through maintenance mode.
			'progressUrl' => esc_url_raw( MINN_ADMIN_URL . 'progress.php' ),
			'nonce'    => wp_create_nonce( 'wp_rest' ),
			'appUrl'   => self::app_url(),
			'version'  => MINN_ADMIN_VERSION,
			// This plugin's file without .php (minn-admin/minn-admin, or
			// minn-admin-main/minn-admin when installed from a source zip), the
			// key the Plugins and Updates views find Minn itself by.
			'selfPlugin' => preg_replace( '/\.php$/', '', plugin_basename( MINN_ADMIN_FILE ) ),
			// Named by the plugin, not only by the engine's boot payload, so
			// every wp-admin bail-out can hide when there is no /wp-admin/.
			'engine'   => self::is_engine()
				? ( defined( 'MINN_ENGINE_VERSION' ) ? 'Minn Engine/' . MINN_ENGINE_VERSION : true )
				: false,
			'user'     => array(
				'id'         => $user->ID,
				'login'      => $user->user_login,
				'name'       => $user->display_name,
				'role'       => translate_user_role( $role ),
				'avatar'     => get_avatar_url( $user->ID, array( 'size' => 64 ) ),
				// Per-user color scheme (user meta minn_admin_appearance);
				// scheme 'site' follows siteAppearance below.
				'appearance' => self::get_user_appearance( $user->ID ),
				// Role-enforced admin-experience policy ('' = person chooses).
				// The profile page swaps enforced switches for a locked note.
				'policy'     => self::policy_for_user( $user->ID ),
			),
			// The site's default palette and starting mode (Settings →
			// Appearance): what a 'site' scheme paints and where a device
			// with no saved light/dark choice starts.
			'siteAppearance'  => self::site_appearance(),
			// Scheme slot metadata for the profile custom editor (key + CSS var + label).
			'appearanceSlots' => array_map(
				function ( $css, $key ) {
					// Shown in Your profile's colour-scheme editor, one label
					// per swatch, so they are interface text like any other.
					$labels = array(
						'bg'       => __( 'Background', 'minn-admin' ),
						'bg2'      => __( 'Background elevated', 'minn-admin' ),
						'panel'    => __( 'Panel', 'minn-admin' ),
						'panel2'   => __( 'Panel elevated', 'minn-admin' ),
						'hover'    => __( 'Hover', 'minn-admin' ),
						'border'   => __( 'Border', 'minn-admin' ),
						'border2'  => __( 'Border strong', 'minn-admin' ),
						'text'     => __( 'Text', 'minn-admin' ),
						'text2'    => __( 'Text secondary', 'minn-admin' ),
						'text3'    => __( 'Text muted', 'minn-admin' ),
						'accent'   => __( 'Accent', 'minn-admin' ),
						'accent2'  => __( 'Accent hover / links', 'minn-admin' ),
						'accentFg' => __( 'Text on accent', 'minn-admin' ),
					);
					return array(
						'key'   => $key,
						'css'   => $css,
						'label' => isset( $labels[ $key ] ) ? $labels[ $key ] : $key,
					);
				},
				array_values( self::scheme_slots() ),
				array_keys( self::scheme_slots() )
			),
			'site'     => array(
				// WordPress stores the title HTML-escaped ("Smith &amp; Sons");
				// the client escapes what it prints, so it gets plain text.
				'name'       => self::plain_text( get_bloginfo( 'name' ) ),
				// The WordPress Site Icon (Settings → Site icon), used as the
				// sidebar mark when set; the client falls back to the Minn
				// "m" tile. '' when no icon is configured.
				'icon'       => get_site_icon_url( 64 ),
				'url'        => home_url( '/' ),
				'adminUrl'   => admin_url(),
				// Where uploads live: an entry shows a thumbnail only for a
				// file under here, never for another address on the site.
				'uploadsUrl' => (string) wp_upload_dir( null, false )['baseurl'],
				// Multisite + super admin only: honest link-outs to the
				// network screens Minn does not cover (site/user deletion,
				// network plugins). Absent otherwise — entries gate on it.
				'networkAdminUrl' => is_multisite() && current_user_can( 'manage_network' ) ? network_admin_url() : '',
				'logout'     => str_replace( '&amp;', '&', wp_logout_url( home_url( '/' ) ) ),
				// Block themes manage navigation/widgets in the site editor, so
				// Minn (like wp-admin) only offers Menus/Widgets on classic themes.
				'blockTheme'  => wp_is_block_theme(),
				'hasSidebars' => ! empty( $GLOBALS['wp_registered_sidebars'] ),
				// Template ids are "<owner>//<slug>", and the owner is the
				// PLUGIN slug for templates a plugin registers. Comparing
				// against these two is the only way to tell a theme's own
				// template from one a plugin contributed.
				'stylesheet'  => get_stylesheet(),
				'template'    => get_template(),
			),
			// Hours east of UTC (may be fractional, e.g. +5.5). Used by the
			// client to parse WP REST site-local dates (no zone suffix) so
			// timeAgo / tooltips aren't skewed by gmt_offset.
			'gmtOffset' => (float) get_option( 'gmt_offset' ),
			// The site's timezone (an IANA name, or "+05:30" on a manual
			// offset), so the client prints wall-clock times on the site's
			// clock across a DST change, not only at today's offset.
			'timezone'  => wp_timezone_string(),
			// SPA translation map for the client's __()/_n() (empty for
			// English; object cast so an empty map serializes as {}).
			// The reader's effective locale and writing direction. The client
			// keeps these to tell whether a language save actually changed
			// anything FOR THEM — a site-language change leaves a user with a
			// personal override exactly where they were, and repainting the
			// app in that case would be a visible no-op with a real cost.
			'locale'   => get_user_locale(),
			'rtl'      => (bool) is_rtl(),
			'i18n'     => (object) self::js_translations(),
			// The locale's Plural-Forms rule, verbatim from the catalog. The
			// client evaluates it: "n != 1" is right for English and wrong
			// for most of the world (Japanese has one form, Russian and
			// Polish three, Arabic six), so a hardcoded rule silently prints
			// the wrong plural in the majority of shipped locales.
			'i18nPlural' => self::js_plural_forms(),
			// Installed admin languages for Your profile's Language picker.
			'languages' => self::available_languages(),
			'caps'     => $features['caps'],
			// Post types (by REST base) whose OTHER authors' items this user
			// cannot edit. wp/v2/<type>?context=edit drops those rows from the
			// body but still counts them in X-WP-Total, so an author would see
			// "16 items" above their own two. The client scopes those requests
			// to author=<me> instead, which makes header and body agree.
			// Empty for anyone holding edit_others_* everywhere (admins).
			'ownOnly'  => self::own_only_types(),
			'noCreate' => self::no_create_types(),
			// REST bases that lead the New menu, for a site that mostly writes one
			// custom type rather than posts.
			'newFirst' => array_values( array_filter( array_map( 'strval', array_filter( (array) apply_filters( 'minn_admin_new_first', array() ), 'is_scalar' ) ) ) ),
			'blockTitles' => (object) self::plugin_block_titles(),
			// Multisite context: users are network-shared (delete becomes
			// remove-from-site, profile edits need network caps), plugins can
			// be network-activated. Client views branch on this.
			'multisite' => is_multisite(),
			// Sidebar group names a plugin wants to override: { group => label }.
			// Only `network` is honoured today (WP Freighter calls it Tenants).
			'navGroupLabels' => (array) apply_filters( 'minn_admin_nav_group_labels', array() ),
			// The sites this user can open Minn on: a CAPPED page for the
			// switcher plus the membership total, so a network with thousands
			// of sites costs a page load nothing and offers search instead of
			// an unusable menu. Empty off multisite and for single-site users.
			'sites'     => $sites_payload['sites'],
			'sitesTotal' => $sites_payload['total'],
			'wc'       => $features['wc'],
			// WooCommerce Subscriptions extension (wc/v3/subscriptions REST).
			'wcs'      => $features['wcs'],
			// Order status labels keyed by REST slug (WC stores them 'wc-'
			// prefixed). WC owns this vocabulary, translations and all, and
			// plugins register their own statuses into it — badges and the
			// status picker read it instead of humanizing the slug.
			'wcOrderStatuses' => $features['wcOrderStatuses'],
			// True when deleting an order trashes it (EMPTY_TRASH_DAYS > 0).
			'wcTrash' => $features['wcTrash'],
			// WooCommerce low-stock threshold (Settings → Products → Inventory).
			// Used by the Products "Low stock" filter fallback when Analytics
			// lookup tables lag a fresh write.
			'wcLowStock' => $features['wcLowStock'],
			// Store currency { code, symbol }; null without WooCommerce.
			'wcCurrency' => $features['wcCurrency'],
			// False when Disable Comments (etc.) has removed the feature —
			// Comments nav/palette/badge hide even if the user can moderate.
			'comments'  => $features['comments'],
			'pretty'   => (bool) get_option( 'permalink_structure' ),
			// Site discussion defaults — new-post editor state starts from
			// these so the sidebar switches match what WP will actually store
			// (GH #6: they were hardcoded open).
			// Normalized to open/closed: wp-admin's unchecked Discussion
			// checkbox stores '' (null write bypasses sanitize_option), and
			// core treats anything other than 'open' as closed.
			'discussion' => array(
				'comments' => ( 'open' === get_option( 'default_comment_status', 'open' ) ) ? 'open' : 'closed',
				'pings'    => ( 'open' === get_option( 'default_ping_status', 'open' ) ) ? 'open' : 'closed',
			),
			'roles'    => current_user_can( 'list_users' ) ? wp_roles()->get_names() : new \stdClass(),
			// The role a new account starts on, as core's Add User picker does.
			'defaultRole' => current_user_can( 'create_users' ) ? (string) get_option( 'default_role', 'subscriber' ) : '',
			// WooCommerce's rule for a Shop Manager: they edit only these roles
			// (and themselves). Null for anyone WooCommerce doesn't narrow.
			'shopManagerRoles' => class_exists( 'WooCommerce' ) && function_exists( 'wc_current_user_has_role' ) && wc_current_user_has_role( 'shop_manager' )
				? array_values( array_unique( array_map( 'strval', (array) apply_filters( 'woocommerce_shop_manager_editable_roles', array( 'customer' ) ) ) ) )
				: null,
			// Roles the Settings default-role picker leaves out, as core's does.
			'defaultRoleExcluded' => current_user_can( 'manage_options' ) ? self::default_role_excluded_roles() : array(),
			'surfaces' => Minn_Admin_Surfaces::for_current_user(),
			'editorPanels' => Minn_Admin_Surfaces::editor_panels_for_current_user(),
			// Integrations this user hid (Your profile lists them for restore).
			'hidden'   => Minn_Admin_Surfaces::hidden_for_current_user(),
			// Admin-notice digest: the client triggers this nonced wp-admin
			// pageload in the background when stale; Minn extracts other
			// plugins' notices into structured data for the notification
			// panel (class-minn-admin-notices.php).
			'notices'  => array(
				'url'   => Minn_Admin_Notices::capture_url(),
				'nonce' => Minn_Admin_Notices::nonce(),
				'stale' => Minn_Admin_Notices::is_stale(),
			),
			// Admin-menu items a developer hid with remove_menu_page(),
			// mirrored into Minn's nav (last capture's view; a fresh capture
			// updates it in-session). Cosmetic, like the wp-admin original.
			'menuRemoved' => Minn_Admin_Notices::menu_removed(),
			// Ungated admin-ajax URL: core's `rest-nonce` action lives there,
			// and the client uses it to mint a fresh REST nonce in place when
			// the boot nonce expires (a tab left open past nonce lifetime).
			'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
			// Plugin toggles ride admin-ajax (a REAL admin context) so
			// activation hooks gated on is_admin() work — see
			// ajax_plugin_status(). REST remains the client's fallback.
			'pluginAjax' => current_user_can( 'activate_plugins' ) ? array(
				'url'   => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( 'minn-plugin-status' ),
			) : null,
			// Active cache layers — drives the "Clear site cache" palette
			// command (adapters/cache-purge.php).
			'cache'    => current_user_can( 'manage_options' ) ? minn_admin_cache_purgers_boot() : array(),
			// Backup provider — drives the "Back up site now" palette
			// command. UpdraftPlus wins when both are active (its suite
			// and health check already own the slot); WPvivid is next.
			'backup'   => ( function () {
				if ( ! current_user_can( 'manage_options' ) ) {
					return null;
				}
				if ( function_exists( 'minn_admin_updraftplus_active' ) && minn_admin_updraftplus_active() ) {
					return array( 'name' => 'UpdraftPlus', 'route' => 'minn-admin/v1/updraft/backup-now' );
				}
				if ( function_exists( 'minn_admin_wpvivid_active' ) && minn_admin_wpvivid_active() ) {
					return array( 'name' => 'WPvivid', 'route' => 'minn-admin/v1/wpvivid/backup-now' );
				}
				return null;
			} )(),
			// Regenerate Thumbnails present + allowed — a per-image button
			// on the media detail modal (adapters/regenerate-thumbnails.php).
			// WP Migrate present + this user may migrate — drives the
			// Migrate view (adapters/wp-migrate.php). Null otherwise, so
			// the nonce it carries never reaches a user without their cap.
			'wpMigrate' => $features['wpMigrate'],
			'regenThumbs' => function_exists( 'minn_admin_regen_thumbs_available' ) && minn_admin_regen_thumbs_available(),
			// Force Regenerate Thumbnails fallback — { ajax, nonce } for its
			// own admin-ajax handler; null when RT covers it or FRT is absent.
			'frt'      => function_exists( 'minn_admin_frt_boot' ) ? minn_admin_frt_boot() : null,
			// Enable Media Replace present + allowed — a "Replace file" button
			// on the media detail modal (adapters/enable-media-replace.php).
			'mediaReplace' => function_exists( 'minn_admin_emr_available' ) && minn_admin_emr_available(),
			// Media folders provider (adapters/media-folders.php) — { name }
			// gates the folder combobox on the Media view; null without one.
			'mediaFolders' => function_exists( 'minn_admin_media_folders_boot' ) ? minn_admin_media_folders_boot() : null,
			// An SVG-enabling plugin present (Safe SVG or SVG Support) —
			// media toolbar SVG filter tab + detail note
			// (adapters/safe-svg.php). Sanitization stays the plugin's.
			'safeSvg'    => function_exists( 'minn_admin_svg_provider' ) && null !== minn_admin_svg_provider(),
			'svgProvider' => function_exists( 'minn_admin_svg_provider' ) ? minn_admin_svg_provider() : null,
			// PDF Invoices & Packing Slips — download buttons on the order
			// detail modal (adapters/wcpdf.php). Null without the plugin or
			// order access.
			'wcpdf'    => $features['wcpdf'],
			// One Time Login present (adapters/one-time-login.php) — a boolean
			// only; the users row menu mints the single-use link on demand so
			// the secret never rides a pageload.
			'otl'      => function_exists( 'minn_admin_otl_active' ) && minn_admin_otl_active(),
			// CleanTalk's marked-spam users (adapters/cleantalk.php) — { count,
			// checkUrl } when the plugin is active; drives the Users Spam tab.
			'spamUsers' => function_exists( 'minn_admin_cleantalk_spam_users_boot' )
				? minn_admin_cleantalk_spam_users_boot() : null,
			// Public Post Preview (adapters/public-post-preview.php) — boolean
			// only; editor + content menu load/toggle the share URL on demand.
			'ppp'      => function_exists( 'minn_admin_ppp_active' ) && minn_admin_ppp_active(),
			// A User Switching session's way home (adapters/user-switching.php):
			// { name, url } of the account to switch back to, else null. The
			// plugin's own back-link lives in the admin bar Minn never renders.
			'switchBack' => function_exists( 'minn_admin_user_switching_back' ) ? minn_admin_user_switching_back() : null,
			// Disembark connector present — a boolean only: the palette's
			// "Copy backup command" fetches the command (with its token) on
			// demand rather than inlining a site secret into every pageload.
			'disembark' => current_user_can( 'manage_options' ) && minn_admin_disembark_active(),
			// WP 7.0 Connectors registry present — gates the Settings →
			// Connectors section; the section fetches minn-admin/v1/connectors
			// for the display model and saves through core's wp/v2/settings.
			'connectors' => current_user_can( 'manage_options' ) && function_exists( 'wp_get_connectors' ) && count( wp_get_connectors() ) > 0,
			// Active page builders — drives "+ New → Page in ⟨builder⟩"
			// (docs/page-builders.md; adapters/page-builders.php).
			'builders' => minn_admin_page_builders_boot(),
			// Design libraries registered via minn_admin_design_sources
			// (adapters/stackable.php, kadence.php, generateblocks.php or any
			// third-party plugin) — drive the lazy designs fetches in the
			// editor's slash menu and block picker.
			'designs'  => self::design_sources(),
			// Blocks whose images a plugin rebuilds for us (adapters answer
			// minn_admin_image_blocks) — see image_blocks() below.
			'imageBlocks' => self::image_blocks_payload(),
			/**
			 * Plugin-declared slash-menu commands (boilerplate, async inserts).
			 * See minn_admin_editor_commands / docs/for-plugin-authors.md.
			 */
			'editorCommands' => self::editor_commands(),
			/**
			 * Block-inspector form refinements, keyed by block name. A descriptor
			 * can set per-attribute label/control/options/hide, an attribute
			 * `order`, and `wrapperText` patterns for editable text in an
			 * InnerBlocks wrapper. See docs/for-plugin-authors.md.
			 */
			'blockForms' => $block_forms,
			/**
			 * Dynamic third-party blocks the editor can insert with no adapter
			 * (search-only slash-menu entries). See insertable_blocks().
			 */
			'insertBlocks' => self::insertable_blocks( $raw_block_forms ),
			/**
			 * Post formats the active theme supports (drives the editor's
			 * Format picker). Empty when the theme declares no post-format
			 * support, so Minn hides the control exactly as wp-admin does.
			 * 'standard' always leads as the default.
			 */
			'postFormats' => self::supported_post_formats(),
			/**
			 * Rest bases of the types with no body (registered, or later
			 * changed, without 'editor' support). wp/v2 leaves `content` out
			 * for most of them, but core keeps it in the post and page
			 * schemas whatever they support, so the editor reads this list
			 * to open such an item as its fields.
			 */
			'bodyless'    => self::bodyless_types(),
			/**
			 * Types an adapter lists under Content although they are not
			 * viewable on the front end (Popup Maker's popups): type slugs.
			 */
			'listedTypes' => self::listed_types(),
			/**
			 * Theme support for featured images: true, false, or the post type
			 * slugs it names. Without it the editor drops the Featured image box,
			 * as wp-admin does (a set image still shows, so it can be removed).
			 */
			'themeThumbs' => self::theme_thumbs(),
			/**
			 * The site turned off the Posts screens (no blog): Content drops its
			 * Posts tab and the New menu its Post row.
			 */
			'postsHidden' => ! ( get_post_type_object( 'post' ) && get_post_type_object( 'post' )->show_ui ),
			/**
			 * Settings > Writing "Default Post Format", which a new post starts
			 * on (core does this in get_default_post_to_edit). Falls back to
			 * 'standard' when the option is unset or names a format the theme
			 * does not declare, so the picker can always seed from it.
			 */
			'defaultPostFormat' => self::default_post_format(),
			/**
			 * Site visibility posture (adapters/site-status.php) — drives the
			 * Overview banner warning when a maintenance/coming-soon/password
			 * plugin or "discourage search engines" is hiding the site.
			 */
			// The /visibility ROUTE is manage_options, but this payload rides
			// the SPA's own edit_posts gate, so the two disagreed and an author
			// was handed the provider identities (which maintenance or
			// password plugin is in use) that REST withholds from them. Ship
			// the state to everyone — the banner needs it — and the provider
			// list only to the tier that can act on it.
			'visibility' => function_exists( 'minn_admin_site_visibility' )
				? self::visibility_for_current_user()
				: null,
		);

		return $boot;
	}

	/**
	 * The subset of the boot payload that changes with the reader's locale.
	 *
	 * Everything here is text the SERVER translated: the JED catalog the app
	 * itself renders from, plus labels other code already resolved through
	 * __() before the payload was built (role names, surface descriptors,
	 * post formats). None of it re-translates on the client, so a language
	 * switch has to fetch it again or the nav keeps the old language while
	 * the views change.
	 *
	 * Served by GET minn-admin/v1/boot-locale, which route_locale() has
	 * already scoped to the user's language — so simply building the payload
	 * in that request yields the new locale.
	 *
	 * @return array
	 */
	public static function locale_payload() {
		$boot = self::boot_payload();
		$keys = array(
			'i18n', 'i18nPlural', 'roles', 'surfaces', 'editorPanels', 'hidden',
			'menuRemoved', 'builders', 'designs', 'editorCommands', 'blockForms',
			'insertBlocks', 'imageBlocks', 'postFormats', 'visibility', 'languages',
			'appearanceSlots',
		);
		$out = array_intersect_key( $boot, array_flip( $keys ) );

		// Only the ROLE is taken from the user block. Sending the whole thing
		// would also send appearance, which the client may have changed since
		// boot, and patching it back would silently revert their colour scheme.
		$out['userRole'] = isset( $boot['user']['role'] ) ? $boot['user']['role'] : '';
		$out['locale']   = get_user_locale();
		$out['rtl']      = (bool) is_rtl();

		return $out;
	}

	/**
	 * Theme support for featured images: true, false, or the post type slugs
	 * it names.
	 *
	 * @return bool|string[]
	 */
	public static function theme_thumbs() {
		$support = get_theme_support( 'post-thumbnails' );
		if ( true === $support || false === $support ) {
			return $support;
		}
		return is_array( $support ) && isset( $support[0] ) && is_array( $support[0] ) ? array_values( $support[0] ) : true;
	}

	/**
	 * Content types that are not viewable on the front end but are still
	 * written by people (a popup is shown inside other pages), so they belong
	 * under Content. Adapters add their type slugs through
	 * `minn_admin_listed_types`; only types with an admin UI and REST are kept,
	 * as slugs. The editor reads and writes them at wp/v2/{rest_base}: an
	 * adapter listing a type registered under its own namespace vouches for a
	 * wp/v2 alias (Popup Maker registers one for generic editors).
	 *
	 * @return string[]
	 */
	public static function listed_types() {
		$out = array();
		foreach ( (array) apply_filters( 'minn_admin_listed_types', array() ) as $slug ) {
			$pt = get_post_type_object( (string) $slug );
			if ( ! $pt || empty( $pt->show_ui ) || empty( $pt->show_in_rest ) ) {
				continue;
			}
			$out[] = $pt->name;
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Rest bases of the REST-visible post types without 'editor' support.
	 *
	 * @return string[]
	 */
	public static function bodyless_types() {
		$out = array();
		foreach ( get_post_types( array( 'show_in_rest' => true ), 'objects' ) as $pt ) {
			if ( 'attachment' === $pt->name || post_type_supports( $pt->name, 'editor' ) ) {
				continue;
			}
			// The editor knows types by their wp/v2 base; a type under its own
			// namespace could share a base with posts or pages and lock them.
			if ( ! empty( $pt->rest_namespace ) && 'wp/v2' !== $pt->rest_namespace ) {
				continue;
			}
			$out[] = (string) ( $pt->rest_base ? $pt->rest_base : $pt->name );
		}
		return $out;
	}

	/**
	 * Post formats the active theme supports, as { slug => label } with
	 * 'standard' first. Empty when the theme declares no post-format support
	 * (Minn then hides the editor's Format picker, matching wp-admin). The
	 * label strings come from core's get_post_format_strings().
	 *
	 * @return array<string,string>
	 */
	public static function supported_post_formats() {
		$support = get_theme_support( 'post-formats' );
		if ( ! is_array( $support ) || empty( $support[0] ) || ! is_array( $support[0] ) ) {
			return array();
		}
		$strings = get_post_format_strings(); // includes 'standard'
		$out     = array( 'standard' => isset( $strings['standard'] ) ? $strings['standard'] : 'Standard' );
		foreach ( $support[0] as $slug ) {
			$slug = sanitize_key( $slug );
			if ( '' !== $slug && isset( $strings[ $slug ] ) ) {
				$out[ $slug ] = $strings[ $slug ];
			}
		}
		return $out;
	}

	/**
	 * The format a new post starts on: Settings > Writing "Default Post
	 * Format", mirroring core's get_default_post_to_edit().
	 *
	 * The stored option is 0 when unset, and can name a format the current
	 * theme dropped support for. Either way the answer is 'standard', so the
	 * seeded value is always one the picker actually offers.
	 *
	 * @return string
	 */
	public static function default_post_format() {
		$default = get_option( 'default_post_format' );
		$default = is_string( $default ) ? sanitize_key( $default ) : '';
		$formats = self::supported_post_formats();
		return ( '' !== $default && isset( $formats[ $default ] ) ) ? $default : 'standard';
	}

	/**
	 * Design libraries offered in the editor's slash menu / block picker.
	 *
	 * Adapters (bundled or third-party) answer the `minn_admin_design_sources`
	 * filter with `id => array( 'label' => …, 'route' => … )`, registering the
	 * entry only while their plugin is active. Each route implements the pair
	 * contract: GET {route} returns `{ designs: [ { id, label, category? } ] }`
	 * (a slim list) and POST {route}/{id} returns `{ template, block? }`
	 * (insert-ready serialized block markup, images already localized).
	 * See docs/for-plugin-authors.md.
	 *
	 * @return array[] [ { id, label, route } ]
	 */
	/**
	 * A descriptor's REST route, or null when it is not one.
	 *
	 * Routes ride the boot payload into apiRes(), which attaches the REST
	 * nonce, so a descriptor naming an absolute URL would send that nonce to
	 * another host. Registries take a relative path under the site's own REST
	 * root and nothing else: the character class excludes ':' and so excludes
	 * every scheme.
	 *
	 * @param mixed $route Raw descriptor value.
	 * @return string|null Normalised route, or null to drop the entry.
	 */
	public static function rest_route_or_null( $route ) {
		if ( ! is_string( $route ) || '' === $route ) {
			return null;
		}
		// Anything that could address another origin is refused before the
		// leading slashes come off, because stripping them is what would turn
		// //evil.example into something that reads like a relative route.
		if ( 0 === strpos( $route, '//' )
			|| preg_match( '#^[a-z][a-z0-9+.\-]*:#i', $route )
			|| false !== strpos( $route, '\\' )
			|| preg_match( '/[\x00-\x20\x7F]/', $route ) ) {
			return null;
		}
		$route = ltrim( $route, '/' );
		// A descriptor route may carry a query string: the panels pass the post
		// and its type that way, and every one of them looks like
		// acf/fields?post_id={id}&post_type={type}. Validating the whole thing
		// with the path's own character set refused all of them, which silently
		// emptied the editor's panel list. Path and query answer to their own
		// rules instead.
		$path  = $route;
		$query = '';
		$mark  = strpos( $route, '?' );
		if ( false !== $mark ) {
			$path  = substr( $route, 0, $mark );
			$query = substr( $route, $mark + 1 );
		}
		// No dots in the path, so a host name can never be mistaken for one.
		if ( ! preg_match( '/^[a-z0-9_\-\/{}]+$/i', $path ) ) {
			return null;
		}
		if ( '' !== $query && ! preg_match( '/^[a-z0-9_\-\/{}=&%.,:\[\]]*$/i', $query ) ) {
			return null;
		}
		return $route;
	}

	public static function design_sources() {
		$sources = apply_filters( 'minn_admin_design_sources', array() );
		$hidden  = Minn_Admin_Surfaces::hidden_map();
		$out     = array();
		foreach ( (array) $sources as $id => $src ) {
			$id    = sanitize_key( $id );
			$route = is_array( $src ) && isset( $src['route'] ) ? self::rest_route_or_null( $src['route'] ) : null;
			if ( '' === $id || null === $route ) {
				continue;
			}
			// Per-user hide (v1.0 gate G2) — hidden sources leave the payload.
			if ( isset( $hidden[ 'design:' . $id ] ) ) {
				continue;
			}
			$out[] = array(
				'id'    => $id,
				'label' => ( isset( $src['label'] ) && is_string( $src['label'] ) && '' !== $src['label'] )
					? $src['label']
					: ucfirst( $id ),
				'route' => $route,
			);
		}
		return $out;
	}

	/**
	 * Blocks whose image list only their own plugin can lay out.
	 *
	 * Minn edits images generically wherever the markup lets it: a run of
	 * repeating units can be reordered, dropped and cloned byte-for-byte, and
	 * a fixed layout's openings can at least trade their photos. Some blocks
	 * are neither. Jetpack's tiled gallery packs photos into columns whose
	 * widths it derived from their aspect ratios, so ADDING or REMOVING one
	 * means re-running that layout — knowledge that belongs to the plugin.
	 *
	 * An adapter answers this filter with a `rebuild` callable and Minn hands
	 * it the images the writer chose, in order, getting whole block markup
	 * back. The callable runs in PHP where the plugin's own helpers live; the
	 * editor stays generic and never learns a plugin's layout rules.
	 *
	 * @return array<string,array> Keyed by block name. See
	 *                             docs/for-plugin-authors.md.
	 */
	public static function image_blocks() {
		$blocks = apply_filters( 'minn_admin_image_blocks', array() );
		$out    = array();
		foreach ( (array) $blocks as $name => $desc ) {
			if ( ! is_string( $name ) || ! preg_match( '#^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$#', $name ) ) {
				continue;
			}
			if ( ! is_array( $desc ) || empty( $desc['rebuild'] ) || ! is_callable( $desc['rebuild'] ) ) {
				continue;
			}
			$out[ $name ] = array(
				'label'   => ( isset( $desc['label'] ) && is_string( $desc['label'] ) && '' !== $desc['label'] )
					? $desc['label']
					: ucwords( str_replace( array( '-', '/' ), ' ', $name ) ),
				'insert'  => ! empty( $desc['insert'] ),
				'rebuild' => $desc['rebuild'],
			);
		}
		return $out;
	}

	/** The same list without the callables — safe for the boot payload. */
	public static function image_blocks_payload() {
		$out = array();
		foreach ( self::image_blocks() as $name => $desc ) {
			$out[ $name ] = array(
				'label'  => $desc['label'],
				'insert' => $desc['insert'],
			);
		}
		return $out;
	}

	/**
	 * Plugin-declared slash-menu / block-picker commands.
	 *
	 * Unlike auto-insert blocks (dynamic blocks with a render probe), these
	 * are free-form entries plugins register for writing actions: paste a
	 * boilerplate paragraph, drop a pre-built island template, or fetch
	 * markup from a REST route. Pure descriptors — no third-party JS in the
	 * Minn document. See docs/for-plugin-authors.md.
	 *
	 * Each command needs an id, a label, and exactly one insert shape:
	 * `html` (prose HTML), `template` (+ optional `block` for an island),
	 * or `route` (async: POST/GET returns { html } or { template, block? }).
	 *
	 * @return array[]
	 */
	public static function editor_commands() {
		$raw       = apply_filters( 'minn_admin_editor_commands', array() );
		$hidden_ns = Minn_Admin_Surfaces::hidden_slash_map();
		$out       = array();
		foreach ( (array) $raw as $cmd ) {
			if ( ! is_array( $cmd ) || empty( $cmd['id'] ) || empty( $cmd['label'] ) ) {
				continue;
			}
			// Per-user hide (v1.0 gate G2): a hidden slash namespace takes its
			// commands with it. Namespace-less commands are not hideable.
			if ( ! empty( $cmd['ns'] ) && is_string( $cmd['ns'] ) && isset( $hidden_ns[ sanitize_key( $cmd['ns'] ) ] ) ) {
				continue;
			}
			$id = preg_replace( '/[^a-z0-9_\-\/]/', '', strtolower( (string) $cmd['id'] ) );
			if ( '' === $id ) {
				continue;
			}
			$has_html     = ! empty( $cmd['html'] ) && is_string( $cmd['html'] );
			$has_template = ! empty( $cmd['template'] ) && is_string( $cmd['template'] );
			$has_route    = ! empty( $cmd['route'] ) && is_string( $cmd['route'] );
			// Exactly one insert shape — refuse ambiguous descriptors.
			if ( (int) $has_html + (int) $has_template + (int) $has_route !== 1 ) {
				continue;
			}
			$item = array(
				'id'    => $id,
				'label' => sanitize_text_field( (string) $cmd['label'] ),
			);
			if ( ! empty( $cmd['icon'] ) && is_string( $cmd['icon'] ) ) {
				// Lucide key (file, send…) or a single glyph — client picks.
				$item['icon'] = sanitize_text_field( $cmd['icon'] );
			}
			if ( ! empty( $cmd['ns'] ) && is_string( $cmd['ns'] ) ) {
				$item['ns'] = sanitize_text_field( $cmd['ns'] );
			}
			if ( ! empty( $cmd['keywords'] ) && is_array( $cmd['keywords'] ) ) {
				$item['keywords'] = array_values(
					array_filter(
						array_map(
							static function ( $k ) {
								return is_string( $k ) ? sanitize_text_field( $k ) : '';
							},
							$cmd['keywords']
						)
					)
				);
			}
			if ( ! empty( $cmd['searchOnly'] ) ) {
				$item['searchOnly'] = true;
			}
			if ( $has_html ) {
				// Trusted PHP source (the registering plugin) — the client
				// inserts as prose HTML the same way pullquote/table do.
				$item['html'] = $cmd['html'];
			} elseif ( $has_template ) {
				$item['template'] = $cmd['template'];
				if ( ! empty( $cmd['block'] ) && is_string( $cmd['block'] ) ) {
					$item['block'] = sanitize_text_field( $cmd['block'] );
				}
			} else {
				// Relative REST path under the site's rest root, no leading slash.
				$route = self::rest_route_or_null( $cmd['route'] );
				if ( null === $route ) {
					continue;
				}
				$item['route']  = $route;
				$method         = ! empty( $cmd['method'] ) ? strtoupper( (string) $cmd['method'] ) : 'POST';
				$item['method'] = in_array( $method, array( 'GET', 'POST' ), true ) ? $method : 'POST';
				if ( ! empty( $cmd['body'] ) && is_array( $cmd['body'] ) ) {
					// Shallow sanitize string values only — nested free-form
					// is the plugin's responsibility on its own route.
					$body = array();
					foreach ( $cmd['body'] as $k => $v ) {
						if ( ! is_string( $k ) ) {
							continue;
						}
						$key = sanitize_key( $k );
						if ( '' === $key ) {
							continue;
						}
						if ( is_scalar( $v ) || null === $v ) {
							$body[ $key ] = $v;
						}
					}
					if ( $body ) {
						$item['body'] = $body;
					}
				}
			}
			$out[] = $item;
		}
		return $out;
	}

	/**
	 * Third-party blocks insertable with zero adapter code.
	 *
	 * A self-closing block comment is valid saved markup only for blocks whose
	 * JS `save()` is null — `is_dynamic()` alone is NOT that guarantee (hybrid
	 * blocks like stackable/posts have a render_callback AND a JS save that
	 * emits wrapper HTML; a bare comment renders empty and Gutenberg flags it
	 * invalid). The server can't see JS save(), so the discriminator is a
	 * RENDER PROBE: a block that outputs nothing from a bare self-closing
	 * comment depends on saved HTML, inner blocks or editor-supplied
	 * attributes, and is excluded. Static-save blocks are excluded outright:
	 * only the block's own JS `save()` can produce their HTML
	 * (docs/block-inspector.md, "The honest limit"). Core blocks are excluded
	 * because Minn has native flows for them — EXCEPT the curated widget-shaped
	 * allowlist below (Latest Posts, Archives, Calendar…): dynamic content
	 * lists a writer reasonably drops into a page, which Minn's basics never
	 * covered and which the same probe + schema-driven inspector serve with
	 * zero extra machinery. Template-context core blocks (post-*, site-*,
	 * navigation) stay out on purpose, as does anything the probe finds
	 * renders empty here (Tag Cloud on a site whose tags miss its threshold).
	 *
	 * An adapter descriptor with an `insert` key supersedes the auto entry
	 * (its hand-written template wins); `insert => false` suppresses a block
	 * from the menu entirely.
	 *
	 * @param array $block_forms The applied `minn_admin_block_forms` value.
	 * @return array[] Sorted list of { name, title, ns }.
	 */
	/**
	 * A block with the children its registered example names, serialized,
	 * or '' when the example names none.
	 *
	 * @param string $name    Block name.
	 * @param mixed  $example The block type's example (block.json "example").
	 * @return string
	 */
	private static function example_template( $name, $example ) {
		if ( ! is_array( $example ) || empty( $example['innerBlocks'] ) || ! is_array( $example['innerBlocks'] ) ) {
			return '';
		}
		return serialize_block( self::example_block( $name, $example ) );
	}

	/**
	 * One example block (and its own example children) as a parsed block.
	 *
	 * @param string $name    Block name.
	 * @param array  $example Attributes and innerBlocks.
	 * @return array
	 */
	private static function example_block( $name, $example ) {
		$inner   = array();
		$content = array();
		foreach ( (array) ( isset( $example['innerBlocks'] ) ? $example['innerBlocks'] : array() ) as $child ) {
			if ( ! is_array( $child ) || empty( $child['name'] ) || ! is_string( $child['name'] ) ) {
				continue;
			}
			$inner[]   = self::example_block( $child['name'], $child );
			$content[] = null;
		}
		return array(
			'blockName'    => $name,
			'attrs'        => isset( $example['attributes'] ) && is_array( $example['attributes'] ) ? $example['attributes'] : array(),
			'innerBlocks'  => $inner,
			'innerHTML'    => '',
			'innerContent' => $content,
		);
	}

	/**
	 * @param array $block_forms RAW (unfiltered) block-form descriptors. Pass
	 *   the unfiltered set: candidacy keys the shared render-probe transient,
	 *   so a per-user slash hide must not change it (the per-user filtering is
	 *   applied to the OUTPUT below, after the cache).
	 */
	public static function insertable_blocks( $block_forms ) {
		$core_widgets = array(
			'core/latest-posts'    => true,
			'core/latest-comments' => true,
			'core/archives'        => true,
			'core/calendar'        => true,
			'core/categories'      => true,
			'core/page-list'       => true,
			'core/search'          => true,
			'core/loginout'        => true,
			'core/tag-cloud'       => true,
		);
		$candidates = array();
		foreach ( WP_Block_Type_Registry::get_instance()->get_all_registered() as $name => $type ) {
			if ( 0 === strpos( $name, 'core/' ) && ! isset( $core_widgets[ $name ] ) ) {
				continue;
			}
			if ( ! $type->is_dynamic() ) {
				continue;
			}
			// Child blocks are only valid inside their parent/ancestor.
			if ( ! empty( $type->parent ) || ! empty( $type->ancestor ) ) {
				continue;
			}
			$supports = (array) $type->supports;
			if ( isset( $supports['inserter'] ) && false === $supports['inserter'] ) {
				continue;
			}
			if ( isset( $block_forms[ $name ]['insert'] ) ) {
				continue;
			}
			// Many plugins register titles only in their editor JS — fall back
			// to a humanized slug so those blocks stay reachable.
			$slug  = substr( $name, strpos( $name, '/' ) + 1 );
			$title = $type->title ? $type->title : ucwords( str_replace( array( '-', '_' ), ' ', $slug ) );
			$candidates[ $name ] = array(
				'name'  => $name,
				'title' => $title,
				'ns'    => substr( $name, 0, strpos( $name, '/' ) ),
			);
			// A parent whose block.json example names children starts with
			// them: a list block inserted empty has nothing to edit.
			$template = self::example_template( $name, $type->example );
			if ( '' !== $template ) {
				$candidates[ $name ]['template'] = $template;
			}
		}

		// Render probe, cached: ~60 candidate renders can run real queries, so
		// the surviving list is kept in a transient. The key hashes the
		// candidate set, so activating/deactivating a plugin busts it.
		$key = 'minn_admin_insert_blocks_' . md5( MINN_ADMIN_VERSION . wp_json_encode( $candidates ) );
		$out = get_transient( $key );
		if ( ! is_array( $out ) ) {
			$out = array();
			foreach ( $candidates as $name => $entry ) {
				try {
					$rendered = trim( do_blocks( isset( $entry['template'] ) ? $entry['template'] : '<!-- wp:' . $name . ' /-->' ) );
				} catch ( \Throwable $e ) {
					$rendered = '';
				}
				if ( '' !== $rendered ) {
					$out[] = $entry;
				}
			}
			set_transient( $key, $out, 12 * HOUR_IN_SECONDS );
		}

		usort( $out, function ( $a, $b ) {
			return strcasecmp( $a['title'], $b['title'] );
		} );
		$out = apply_filters( 'minn_admin_insert_blocks', $out );

		// Per-user hide (v1.0 gate G2), applied AFTER the shared transient and
		// the filter so one user's hides never poison the cached probe list.
		$hidden_ns = Minn_Admin_Surfaces::hidden_slash_map();
		if ( $hidden_ns ) {
			$out = array_values( array_filter( (array) $out, function ( $b ) use ( $hidden_ns ) {
				return ! ( is_array( $b ) && isset( $b['ns'] ) && isset( $hidden_ns[ $b['ns'] ] ) );
			} ) );
		}
		return $out;
	}

	/**
	 * Strip the `insert` template from block-form descriptors whose slash
	 * namespace the current user hid — the hide removes the ADD affordance
	 * only; the inspector form stays so existing blocks remain editable.
	 */
	public static function filter_block_forms( $block_forms ) {
		$hidden_ns = Minn_Admin_Surfaces::hidden_slash_map();
		if ( ! $hidden_ns || ! is_array( $block_forms ) ) {
			return $block_forms;
		}
		foreach ( $block_forms as $name => $form ) {
			if ( is_array( $form ) && isset( $form['insert'] ) && isset( $hidden_ns[ strtok( (string) $name, '/' ) ] ) ) {
				unset( $block_forms[ $name ]['insert'] );
			}
		}
		return $block_forms;
	}

	/**
	 * Every slash namespace alive right now — the registry `slash:<ns>` hide
	 * ids validate against. Union of registered non-core block namespaces,
	 * block-form descriptor names, block pattern prefixes, and editor-command
	 * namespaces (the four sources the slash menu / block picker draw from).
	 */
	private static $slash_ns_cache = null;

	public static function slash_namespaces() {
		if ( null !== self::$slash_ns_cache ) {
			return self::$slash_ns_cache;
		}
		$ns = array();
		foreach ( array_keys( WP_Block_Type_Registry::get_instance()->get_all_registered() ) as $name ) {
			$p = strtok( (string) $name, '/' );
			if ( 'core' !== $p && '' !== $p ) {
				$ns[ $p ] = true;
			}
		}
		foreach ( array_keys( (array) apply_filters( 'minn_admin_block_forms', array() ) ) as $name ) {
			$p = strtok( (string) $name, '/' );
			if ( 'core' !== $p && '' !== $p ) {
				$ns[ $p ] = true;
			}
		}
		if ( class_exists( 'WP_Block_Patterns_Registry' ) ) {
			foreach ( WP_Block_Patterns_Registry::get_instance()->get_all_registered() as $p ) {
				$prefix = empty( $p['name'] ) ? '' : strtok( (string) $p['name'], '/' );
				if ( 'core' !== $prefix && '' !== $prefix ) {
					$ns[ $prefix ] = true;
				}
			}
		}
		foreach ( (array) apply_filters( 'minn_admin_editor_commands', array() ) as $cmd ) {
			if ( is_array( $cmd ) && ! empty( $cmd['ns'] ) && is_string( $cmd['ns'] ) ) {
				$p = sanitize_key( $cmd['ns'] );
				if ( '' !== $p ) {
					$ns[ $p ] = true;
				}
			}
		}
		// Per-request memo: this walks the whole block-type and pattern
		// registries plus two filters, and a slash hide alone calls it twice
		// (validation + restore list). The registries are stable per request.
		self::$slash_ns_cache = array_keys( $ns );
		return self::$slash_ns_cache;
	}

	/**
	 * Whether comments are a usable feature on this site.
	 *
	 * Detects the *mechanisms* plugins and snippets use to kill comments,
	 * rather than naming a single plugin. Common kill methods converge on:
	 *
	 *  1. remove_post_type_support( …, 'comments' ) on every type
	 *     (Disable Comments "everywhere", Completely Disable Comments,
	 *     functions.php snippets, host hardening).
	 *  2. add_filter( 'comments_open', '__return_false' ) (and equivalent
	 *     always-false closers) so even open posts never accept replies.
	 *  3. Stripping the REST comments routes so the admin list can't load.
	 *  4. A DISABLE_COMMENTS constant (wp-config / mu-plugin kill-switch).
	 *
	 * Settings → Discussion "Allow comments on new posts" alone does NOT
	 * count as disabled — existing posts still need moderation.
	 *
	 * @return bool
	 */
	/**
	 * Serve Minn's own route in the USER's language.
	 *
	 * core's determine_locale() uses the user's language only when
	 * is_admin(), and Minn deliberately is not wp-admin: it renders at
	 * /minn-admin/ on the front end. Without this the two halves of the same
	 * screen disagree. Someone who picks German in Your profile on an English
	 * site gets a German app (js_translations() reads get_user_locale()) with
	 * every PHP string still in English, and is_rtl() never becomes true for
	 * them, so a Persian or Arabic user never gets a right-to-left layout no
	 * matter what they choose.
	 *
	 * Scoped to Minn's own requests. Widening it would change the language of
	 * the front end for everybody.
	 *
	 * @param string $locale Locale core determined.
	 * @return string
	 */
	public static function route_locale( $locale ) {
		// This filter runs during locale setup, long before the query is
		// parsed and possibly before pluggable functions exist, so the route
		// is matched on the request URI and every dependency is guarded.
		if ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return $locale;
		}
		if ( ! function_exists( 'wp_get_current_user' ) || ! function_exists( 'get_user_locale' ) ) {
			return $locale;
		}
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		if ( '' === $uri ) {
			return $locale;
		}
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$route = isset( $_GET['rest_route'] ) ? (string) wp_unslash( $_GET['rest_route'] ) : '';
		// Minn's app route and Minn's OWN REST namespace only. Widening this
		// to every /wp-json/ request would re-language other plugins'
		// endpoints on this site, which is not Minn's call to make.
		// Anchored to the real app path, which also honours a subdirectory
		// install. An unanchored match would catch any public page whose slug
		// happens to contain minn-admin (/2026/minn-admin/, /category/minn-admin/)
		// and render it in the reader's own language — and a URL-keyed page
		// cache would then serve that to everyone.
		//
		// This runs on `determine_locale`, which core fires while it is still
		// setting itself up: nothing here may touch another of this plugin's
		// classes, and the REST namespace stays a literal for that reason.
		$app_path = function_exists( 'home_url' ) ? (string) wp_parse_url( home_url( '/minn-admin/' ), PHP_URL_PATH ) : '/minn-admin/';
		if ( '' === $app_path ) {
			$app_path = '/minn-admin/';
		}
		$is_app  = 0 === strpos( trailingslashit( $path ), $app_path );
		$is_rest = false !== strpos( $path, '/wp-json/minn-admin/' )
			|| 0 === strpos( $route, '/minn-admin/' );
		if ( ! $is_app && ! $is_rest ) {
			return $locale;
		}
		if ( ! is_user_logged_in() ) {
			return $locale;
		}
		$user_locale = get_user_locale();
		return $user_locale ? $user_locale : $locale;
	}

	public static function load_textdomain() {
		load_plugin_textdomain( 'minn-admin', false, dirname( plugin_basename( MINN_ADMIN_FILE ) ) . '/languages' );
		self::load_parent_catalog( determine_locale() );
	}

	/**
	 * Load the parent catalog for a locale that has none of its own.
	 *
	 * core only ever looks for minn-admin-<exact locale>.mo. Since 6.7 it
	 * no longer applies the plugin_locale filter at all, so a de_CH or
	 * de_DE_formal user got a German app whose PHP half (every REST label,
	 * the greeting) stayed English. This loads the file plugin_locale()
	 * picks on every core version.
	 *
	 * The parent's file is filed under the locale being SERVED, not the
	 * parent's code. load_textdomain() makes its locale argument the
	 * controller's current locale for every domain: passing de_DE would put
	 * core's de_CH strings out of reach, and the next domain to load would
	 * flip it back and put Minn's out of reach instead. That is also why
	 * this is not a plugin_locale filter.
	 *
	 * Runs again on change_locale, because a locale switch unloads the
	 * domain and reloads it under the exact code only.
	 *
	 * @param string $locale Locale being served.
	 */
	public static function load_parent_catalog( $locale ) {
		$locale = (string) $locale;
		if ( '' === $locale || is_textdomain_loaded( 'minn-admin' ) ) {
			return;
		}
		$catalog = self::plugin_locale( $locale, 'minn-admin' );
		if ( $catalog === $locale ) {
			return;
		}
		load_textdomain( 'minn-admin', WP_LANG_DIR . '/plugins/minn-admin-' . $catalog . '.mo', $locale );
	}

	/**
	 * Locales to try when loading a Minn catalog, exact first.
	 *
	 * WordPress treats formal/informal (and a few script variants) as their
	 * own locale: de_DE_formal, nl_NL_formal, de_CH_informal, pt_PT_ao90.
	 * Minn ships the parent catalog. Without this, js_translations() looks
	 * for minn-admin-de_DE_formal-*.json, finds nothing, and the whole SPA
	 * stays English while wp-admin (which has a core pack for that locale)
	 * is German.
	 *
	 * Regional catalogs that are actually different languages (pt_PT vs
	 * pt_BR, es_MX vs es_ES) are not stripped: only the trailing variant
	 * token is. The exception is a region whose written standard is the
	 * same language: Swiss and Austrian German read German German, so
	 * de_CH, de_CH_informal and de_AT end at de_DE rather than at English.
	 *
	 * @param string $locale User or site locale.
	 * @return string[] Unique locales, preferred first.
	 */
	public static function catalog_locales( $locale ) {
		$regional = array(
			'de_CH' => 'de_DE',
			'de_AT' => 'de_DE',
		);
		$locale = preg_replace( '/[^A-Za-z0-9_@-]/', '', (string) $locale );
		$out    = array();
		if ( '' !== $locale ) {
			$out[] = $locale;
		}
		if ( preg_match( '/^(.+)_(formal|informal|ao90)$/', $locale, $m ) ) {
			$out[] = $m[1];
		}
		$base = end( $out );
		if ( isset( $regional[ $base ] ) ) {
			$out[] = $regional[ $base ];
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * The catalog locale PHP should load for this domain.
	 *
	 * Tries the exact locale, then the parent from catalog_locales(), and
	 * only remaps when a file actually exists: a later dedicated
	 * de_DE_formal pack must win over the de_DE fallback.
	 *
	 * @param string $locale Current locale.
	 * @param string $domain Textdomain.
	 * @return string
	 */
	public static function plugin_locale( $locale, $domain ) {
		if ( 'minn-admin' !== $domain ) {
			return $locale;
		}
		foreach ( self::catalog_locales( $locale ) as $try ) {
			if ( self::has_catalog( $try ) ) {
				return $try;
			}
		}
		return $locale;
	}

	/**
	 * Whether a Minn catalog exists on disk for this locale (JSON, mo, or
	 * l10n.php). Packs live in WP_LANG_DIR/plugins/; the plugin's own
	 * languages/ only has source .po files, which WordPress does not load.
	 *
	 * @param string $locale Locale code.
	 * @return bool
	 */
	public static function has_catalog( $locale ) {
		$locale = preg_replace( '/[^A-Za-z0-9_@-]/', '', (string) $locale );
		if ( '' === $locale || 'en_US' === $locale ) {
			return false;
		}
		foreach ( array( MINN_ADMIN_DIR . 'languages', WP_LANG_DIR . '/plugins' ) as $dir ) {
			if ( glob( $dir . '/minn-admin-' . $locale . '-*.json' )
				|| glob( $dir . '/minn-admin-' . $locale . '.mo' )
				|| glob( $dir . '/minn-admin-' . $locale . '.l10n.php' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * JED JSON files for one locale, bundled first so a language pack
	 * overrides. Empty when that locale has no catalog.
	 *
	 * @param string $locale Locale code.
	 * @return string[] Absolute paths.
	 */
	protected static function jed_files( $locale ) {
		$locale = preg_replace( '/[^A-Za-z0-9_@-]/', '', (string) $locale );
		$files  = array();
		if ( '' === $locale ) {
			return $files;
		}
		foreach ( array( MINN_ADMIN_DIR . 'languages', WP_LANG_DIR . '/plugins' ) as $dir ) {
			foreach ( glob( $dir . '/minn-admin-' . $locale . '-*.json' ) ?: array() as $file ) {
				$files[] = $file;
			}
		}
		return $files;
	}

	/**
	 * Translation map for the SPA's __()/_n() helpers, keyed by SOURCE
	 * string (English is the source vocabulary — a missing catalog or entry
	 * falls through to the literal, so the app runs with zero tooling).
	 *
	 * Files are the standard JED JSON that `wp i18n make-json` emits from a
	 * translated .po (one file per locale; the suffix is the md5 of the
	 * script path). Values are a string, or an array of plural forms for
	 * _n() entries. The filter lets sites and fixtures inject or override
	 * entries without shipping files.
	 *
	 * TWO directories, in core's own precedence order. Language packs
	 * installed through the update system land in WP_LANG_DIR/plugins/,
	 * NOT in the plugin's own languages/ — and WP_Textdomain_Registry
	 * checks WP_LANG_DIR/plugins FIRST, so a pack wins over anything
	 * bundled. Reading only the plugin directory (as this did) left PHP
	 * translated while the whole app stayed English, which is the exact
	 * half-translated state a locale is supposed to avoid.
	 */
	public static function js_translations() {
		$locale = get_user_locale();
		$map    = array();
		// Only en_US is the source vocabulary and needs no catalog. The other
		// English variants DO: en_GB (plus en_AU/en_CA/en_NZ/en_ZA) carry a
		// real spelling catalog, so this must not skip every locale starting
		// with "en".
		if ( 'en_US' !== $locale ) {
			foreach ( self::catalog_locales( $locale ) as $try ) {
				$files = self::jed_files( $try );
				if ( ! $files ) {
					continue;
				}
				foreach ( $files as $file ) {
					$jed     = json_decode( (string) file_get_contents( $file ), true );
					$entries = $jed['locale_data']['messages'] ?? array();
					foreach ( (array) $entries as $key => $forms ) {
						if ( '' === $key || ! is_array( $forms ) ) {
							continue;
						}
						// A catalog is a downloaded file like any other. Keep
						// strings only: a non-string leaf (an INF from a
						// malformed JED) is something wp_json_encode cannot
						// encode, and it would take the whole boot payload
						// down with it.
						$forms = array_values( array_filter( $forms, 'is_string' ) );
						if ( ! $forms || '' === $forms[0] ) {
							continue;
						}
						$map[ $key ] = count( $forms ) > 1 ? $forms : $forms[0];
					}
				}
				break;
			}
		}
		/**
		 * Filter the SPA translation map.
		 *
		 * @param array  $map    source string => translation (or plural-forms array).
		 * @param string $locale The user locale being served.
		 */
		return apply_filters( 'minn_admin_js_translations', $map, $locale );
	}

	/**
	 * The locale's Plural-Forms expression, read from the same JED files
	 * js_translations() uses. JED keeps it on the reserved '' entry, which
	 * that method skips because it carries no message.
	 *
	 * Returned verbatim (for example
	 * "nplurals=3; plural=(n%10==1 && n%100!=11 ? 0 : …);") and evaluated on
	 * the client by a small parser, never by eval: a catalog is a
	 * supply-chain input like any other download.
	 *
	 * @return string Empty when the locale has no catalog (English falls
	 *                through to the source strings anyway).
	 */
	public static function js_plural_forms() {
		$locale = get_user_locale();
		$rule   = '';
		if ( 'en_US' === $locale ) {
			return apply_filters( 'minn_admin_js_plural_forms', $rule, $locale );
		}
		foreach ( self::catalog_locales( $locale ) as $try ) {
			$files = self::jed_files( $try );
			if ( ! $files ) {
				continue;
			}
			foreach ( $files as $file ) {
				$jed  = json_decode( (string) file_get_contents( $file ), true );
				$head = $jed['locale_data']['messages'][''] ?? array();
				if ( ! empty( $head['plural-forms'] ) ) {
					$rule = (string) $head['plural-forms'];
				} elseif ( ! empty( $head['plural_forms'] ) ) {
					$rule = (string) $head['plural_forms'];
				}
			}
			break;
		}
		/**
		 * Filter the SPA plural-forms rule.
		 *
		 * @param string $rule   The gettext Plural-Forms expression.
		 * @param string $locale The user locale being served.
		 */
		return apply_filters( 'minn_admin_js_plural_forms', $rule, $locale );
	}

	public static function comments_enabled() {
		// 0. Explicit constant kill-switch (many mu-plugins / host configs).
		if ( defined( 'DISABLE_COMMENTS' ) && DISABLE_COMMENTS ) {
			return self::filter_comments_enabled( false, array() );
		}

		// 1. Post-type support stripped for every UI type.
		//    This is what "remove everywhere" plugins actually do under the hood.
		$types = array();
		foreach ( get_post_types_by_support( 'comments' ) as $type ) {
			$obj = get_post_type_object( $type );
			// Public or show_ui — skip purely internal types that happen to
			// inherit support (and attachment, which almost never means
			// "site comments" for moderation UI purposes).
			if ( ! $obj || ( ! $obj->public && ! $obj->show_ui ) ) {
				continue;
			}
			if ( 'attachment' === $type ) {
				continue;
			}
			$types[] = $type;
		}
		if ( ! $types ) {
			return self::filter_comments_enabled( false, array() );
		}

		// 2. REST route gone — Minn's list is wp/v2/comments; no route, no UI.
		if ( function_exists( 'rest_get_server' ) ) {
			$routes = rest_get_server()->get_routes();
			if ( empty( $routes['/wp/v2/comments'] ) ) {
				return self::filter_comments_enabled( false, $types );
			}
		}

		// 3. Hard-close via comments_open filter (support left in place).
		if ( self::comments_hard_closed( $types ) ) {
			return self::filter_comments_enabled( false, $types );
		}

		return self::filter_comments_enabled( true, $types );
	}

	/**
	 * True when comments_open is forced closed site-wide despite support.
	 *
	 * @param string[] $types Post types that still support comments.
	 * @return bool
	 */
	private static function comments_hard_closed( array $types ) {
		// Sitewide always-false filters (the classic snippet pattern) answer
		// false even with a dummy post id. Per-type closers usually leave
		// post_id 0 alone, so this is a low-false-positive first check.
		if ( ! apply_filters( 'comments_open', true, 0 ) ) {
			return true;
		}

		// Post-level: among recent published posts that *should* accept
		// comments (type supports + comment_status open), does comments_open()
		// still return true for any of them? If every one is filtered closed,
		// the feature is effectively off.
		$q = new WP_Query(
			array(
				'post_type'              => $types,
				'post_status'            => 'publish',
				'posts_per_page'         => 10,
				'orderby'                => 'date',
				'order'                  => 'DESC',
				'ignore_sticky_posts'    => true,
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);

		$saw_candidate = false;
		foreach ( $q->posts as $post ) {
			if ( 'open' !== $post->comment_status ) {
				continue;
			}
			if ( ! post_type_supports( $post->post_type, 'comments' ) ) {
				continue;
			}
			$saw_candidate = true;
			if ( comments_open( $post ) ) {
				return false; // at least one post is truly open
			}
		}

		// Candidates existed but all failed comments_open → hard-closed.
		if ( $saw_candidate ) {
			return true;
		}

		// No open-status posts in the sample (everything closed in Discussion
		// bulk, or a brand-new site). Support remains and the filter didn't
		// force-close post_id 0, so treat as enabled — moderation of any
		// existing comments still makes sense, and new posts can re-open.
		return false;
	}

	/**
	 * @param bool     $enabled Detection result.
	 * @param string[] $types   Types that still support comments.
	 * @return bool
	 */
	private static function filter_comments_enabled( $enabled, array $types ) {
		/**
		 * Filter whether Minn treats comments as enabled (nav, palette, badge).
		 *
		 * @param bool     $enabled Default detection result.
		 * @param string[] $types   Post types that still support comments.
		 */
		return (bool) apply_filters( 'minn_admin_comments_enabled', $enabled, $types );
	}
}
