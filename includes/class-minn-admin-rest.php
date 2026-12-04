<?php
/**
 * Custom REST endpoints for Minn Admin (namespace minn-admin/v1).
 *
 * Everything the app can't get from core wp/v2 routes lives here:
 * dashboard overview, notifications, plugin update info and bulk updates.
 *
 * @package minn-admin
 */

defined( 'ABSPATH' ) || exit;

class Minn_Admin_REST {

	const NS = 'minn-admin/v1';

	const LANG_PACK_HOOK = 'minn_admin_install_lang_packs';

	const PROGRESS_EXPIRE_HOOK = 'minn_admin_progress_expire';

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		// Plugin and theme translation packs install in the BACKGROUND (see
		// install_component_translations): the download talks to
		// wordpress.org for every installed component and must not sit in
		// front of the language switch the user is waiting to see.
		add_action( self::LANG_PACK_HOOK, array( __CLASS__, 'run_lang_pack_install' ) );
		// A finished batch's progress file is deleted a few minutes after the
		// batch closes (see Minn_Admin_Batch::finish): on servers that ignore
		// the directory's .htaccess the web server would otherwise hand it out
		// as a static file, past progress.php's one-hour limit.
		add_action( self::PROGRESS_EXPIRE_HOOK, array( __CLASS__, 'progress_expire' ) );
		// Minn's in-place content saves carry the post id in an
		// X-Minn-Expect-Lock header — verified against _edit_lock inside the
		// save request itself, so a session that lost a lock takeover can't
		// clobber the taker's work during the up-to-30s window before its
		// next lock refresh notices. Requests without the header (Gutenberg,
		// third parties) are untouched.
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'guard_locked_save' ), 10, 3 );
		// Core's WP_Locale swaps a space thousands separator for the literal
		// string `&nbsp;` (wp-admin prints numbers as HTML, where the entity
		// renders invisibly). Minn renders REST values as plain text, so on
		// space-separated locales (pl, cs, fr, ru…) every
		// number_format_i18n() value — size_format() included — would show
		// the raw entity. Scoped to Minn routes; decoding to U+00A0 keeps
		// core's no-wrap intent.
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'arm_plain_numbers' ), 10, 3 );
	}

	public static function register_routes() {
		register_rest_route(
			self::NS,
			'/plugin-meta',
			array(
				'methods'             => 'GET',
				'permission_callback' => function () {
					return current_user_can( 'activate_plugins' );
				},
				'callback'            => function () {
					// wp.org icons + directory URLs already ride the
					// update_plugins transient (core fetched them for the
					// updates screen) — zero extra HTTP, and presence here IS
					// the "this plugin is on wp.org" signal. Keyed by plugin
					// file ("dir/plugin.php").
					$tr = get_site_transient( 'update_plugins' );
					// Plugin toggles wipe this transient (wp_clean_plugins_cache),
					// and Minn may be the only admin this site ever loads — when
					// it's near-empty, prime it ourselves instead of waiting for
					// the next wp-cron check (one attempt per 5 minutes).
					$have = count( (array) ( $tr->response ?? array() ) ) + count( (array) ( $tr->no_update ?? array() ) );
					if ( $have < 5 && ! get_transient( 'minn_plugin_meta_primed' ) ) {
						set_transient( 'minn_plugin_meta_primed', 1, 5 * MINUTE_IN_SECONDS );
						wp_update_plugins();
						$tr = get_site_transient( 'update_plugins' );
					}
					$out = array();
					require_once ABSPATH . 'wp-admin/includes/plugin.php';
					$headers = get_plugins();
					$host_is = function ( $url, $host ) {
						$h = wp_parse_url( (string) $url, PHP_URL_HOST );
						return $h && ( $h === $host || substr( $h, -strlen( '.' . $host ) ) === '.' . $host );
					};
					foreach ( array( 'response', 'no_update' ) as $bucket ) {
						if ( empty( $tr->$bucket ) || ! is_array( $tr->$bucket ) ) {
							continue;
						}
						foreach ( $tr->$bucket as $file => $data ) {
							// A site's Plugins screen and core's plugins endpoint do
							// not show a site's administrator a network-only plugin
							// that is not active there (as plugin_changelog()).
							if ( is_multisite() && ! empty( $headers[ $file ]['Network'] ) && ! is_plugin_active( $file ) && ! Minn_Admin::network_owner() ) {
								continue;
							}
							$data  = (object) $data;
							$icons = isset( $data->icons ) ? (array) $data->icons : array();
							$slug  = isset( $data->slug ) && $data->slug ? $data->slug : dirname( $file );
							// A self-hosted updater (EDD-SL, Freemius, Kernl, a
							// GitHub-fed one) fills the same buckets, so being in
							// the transient is not being on wp.org: only a
							// wp.org-shaped entry gets the directory link, the
							// rest their own URL, else the plugin header's.
							$wporg = ( isset( $data->id ) && 0 === strpos( (string) $data->id, 'w.org/plugins/' ) )
								|| $host_is( isset( $data->url ) ? $data->url : '', 'wordpress.org' )
								|| $host_is( isset( $data->package ) ? $data->package : '', 'downloads.wordpress.org' );
							$url = isset( $data->url ) && $data->url ? esc_url_raw( (string) $data->url ) : '';
							if ( $wporg ) {
								$url = 'https://wordpress.org/plugins/' . $slug . '/';
							} elseif ( ! $url && ! empty( $headers[ $file ]['PluginURI'] ) ) {
								$url = esc_url_raw( (string) $headers[ $file ]['PluginURI'] );
							}
							$out[ $file ] = array(
								'slug' => $slug,
								'icon' => isset( $icons['svg'] ) ? $icons['svg']
									: ( isset( $icons['2x'] ) ? $icons['2x']
									: ( isset( $icons['1x'] ) ? $icons['1x'] : '' ) ),
								'url'  => $url,
							);
						}
					}
					return rest_ensure_response( $out );
				},
			)
		);

		register_rest_route(
			self::NS,
			'/plugins/update-progress',
			array(
				'methods'             => 'GET',
				'permission_callback' => function () {
					return current_user_can( 'update_plugins' ) || current_user_can( 'update_themes' ) || current_user_can( 'update_languages' );
				},
				'args'                => array(
					'token' => array( 'required' => true, 'sanitize_callback' => 'sanitize_key' ),
				),
				'callback'            => function ( $req ) {
					$p = get_transient( 'minn_bulk_update_' . $req['token'] );
					return rest_ensure_response( is_array( $p ) ? $p : array( 'known' => false ) );
				},
			)
		);

		register_rest_route(
			self::NS,
			'/plugin-changelog',
			array(
				'methods'             => 'GET',
				'permission_callback' => function () {
					return current_user_can( 'activate_plugins' );
				},
				'args'                => array(
					'plugin' => array( 'required' => true, 'sanitize_callback' => 'sanitize_text_field' ),
				),
				'callback'            => array( __CLASS__, 'plugin_changelog' ),
			)
		);

		register_rest_route(
			self::NS,
			'/plugin-links',
			array(
				'methods'             => 'GET',
				'permission_callback' => function () {
					return current_user_can( 'activate_plugins' );
				},
				'callback'            => function () {
					// Harvested wp-admin links (class-minn-admin-plugin-links.php)
					// plus where each plugin lives inside Minn. `stale` asks the
					// client to run the hidden plugins.php capture and re-read.
					$stored = Minn_Admin_Plugin_Links::stored();
					return rest_ensure_response(
						array(
							'names'    => (object) Minn_Admin_Plugin_Links::active_names(),
							'captured' => (int) $stored['captured'],
							'stale'    => Minn_Admin_Plugin_Links::is_stale(),
							'capture'  => Minn_Admin_Plugin_Links::capture_url(),
							'links'    => (object) $stored['links'],
							'minn'     => (object) Minn_Admin_Plugin_Links::minn_links(),
							'settingsApi' => (object) $stored['settings_api'],
						)
					);
				},
			)
		);

		register_rest_route(
			self::NS,
			'/theme-changelog',
			array(
				'methods'             => 'GET',
				'permission_callback' => function () {
					return current_user_can( 'switch_themes' );
				},
				'args'                => array(
					'theme' => array( 'required' => true, 'sanitize_callback' => 'sanitize_text_field' ),
				),
				'callback'            => array( __CLASS__, 'theme_changelog' ),
			)
		);

		register_rest_route(
			self::NS,
			'/changelog',
			array(
				'methods'             => 'GET',
				'permission_callback' => function () {
					return current_user_can( 'edit_posts' );
				},
				'callback'            => function () {
					// The bundled changelog.md, rendered client-side.
					$file = MINN_ADMIN_DIR . 'changelog.md';
					return rest_ensure_response( array(
						'version'  => MINN_ADMIN_VERSION,
						'markdown' => is_readable( $file ) ? (string) file_get_contents( $file ) : '',
					) );
				},
			)
		);

		register_rest_route(
			self::NS,
			'/guide',
			array(
				'methods'             => 'GET',
				'permission_callback' => function () {
					return current_user_can( 'edit_posts' );
				},
				'callback'            => function () {
					// The bundled site-owner guide — served locally so the copy
					// always matches the installed version (its whole premise).
					$file = MINN_ADMIN_DIR . 'docs/user-guide.md';
					return rest_ensure_response( array(
						'version'  => MINN_ADMIN_VERSION,
						'markdown' => is_readable( $file ) ? (string) file_get_contents( $file ) : '',
					) );
				},
			)
		);

		register_rest_route(
			self::NS,
			'/overview',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'overview' ),
				'permission_callback' => function () {
					return current_user_can( 'edit_posts' );
				},
				'args'                => array(
					'days' => array(
						'type'    => 'integer',
						'default' => 30,
						'minimum' => 7,
						'maximum' => 90,
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/overview/metrics',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'set_overview_metrics' ),
				'permission_callback' => function () {
					return current_user_can( 'edit_posts' );
				},
			)
		);
		register_rest_route(
			self::NS,
			'/overview/metric-defaults',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'set_overview_metric_defaults' ),
				'permission_callback' => function () {
					return current_user_can( 'manage_options' );
				},
			)
		);

		register_rest_route(
			self::NS,
			'/stats',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'stats' ),
				'permission_callback' => function () {
					return current_user_can( 'edit_posts' );
				},
				'args'                => array(
					'days' => array(
						'type'    => 'integer',
						'default' => 30,
						'minimum' => 7,
						'maximum' => 365,
					),
					// Custom window: both or neither; overrides days.
					'from' => array(
						'type'    => 'string',
						'pattern' => '^\d{4}-\d{2}-\d{2}$',
					),
					'to'   => array(
						'type'    => 'string',
						'pattern' => '^\d{4}-\d{2}-\d{2}$',
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/overview/activity',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'overview_activity' ),
				'permission_callback' => function () {
					return current_user_can( 'edit_posts' );
				},
				'args'                => array(
					'from' => array(
						'type'     => 'string',
						'required' => true,
						'pattern'  => '^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$',
					),
					'to'   => array(
						'type'     => 'string',
						'required' => true,
						'pattern'  => '^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$',
					),
				),
			)
		);

		// Range-wide breakdowns for the Stats page: providers answer
		// minn_admin_traffic_report, with a traffic-day fallback.
		register_rest_route(
			self::NS,
			'/stats/report',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'stats_report' ),
				'permission_callback' => function () {
					return current_user_can( 'edit_posts' );
				},
				'args'                => array(
					'from' => array(
						'type'     => 'string',
						'required' => true,
						'pattern'  => '^\d{4}-\d{2}-\d{2}$',
					),
					'to'   => array(
						'type'     => 'string',
						'required' => true,
						'pattern'  => '^\d{4}-\d{2}-\d{2}$',
					),
				),
			)
		);

		// Traffic day drill-down: top pages (and optional referrers) for a
		// chart bar's date window. Providers answer minn_admin_traffic_day.
		register_rest_route(
			self::NS,
			'/overview/traffic-day',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'overview_traffic_day' ),
				'permission_callback' => function () {
					return current_user_can( 'edit_posts' );
				},
				'args'                => array(
					'from' => array(
						'type'     => 'string',
						'required' => true,
						'pattern'  => '^\d{4}-\d{2}-\d{2}$',
					),
					'to'   => array(
						'type'     => 'string',
						'required' => true,
						'pattern'  => '^\d{4}-\d{2}-\d{2}$',
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/templates',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'page_templates' ),
				'permission_callback' => function () {
					return current_user_can( 'edit_posts' );
				},
				'args'                => array(
					'type' => array(
						'type'    => 'string',
						'default' => 'page',
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/posts/(?P<id>\d+)/restore',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'restore_post' ),
				'permission_callback' => function () {
					return current_user_can( 'edit_posts' );
				},
			)
		);

		// Post locking on core's own _edit_lock meta (wp_set_post_lock /
		// wp_check_post_lock), so Minn, the classic editor and Gutenberg all
		// see each other's locks. POST acquires or refreshes; {"take_over":true}
		// steals, exactly like wp-admin's takeover button.
		register_rest_route(
			self::NS,
			'/posts/(?P<id>\d+)/lock',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'lock_post' ),
				'permission_callback' => function () {
					return current_user_can( 'edit_posts' );
				},
			)
		);

		// Release is its own POST route (not DELETE on /lock): the client frees
		// the lock from pagehide via navigator.sendBeacon, which can only POST
		// and can't set headers — the nonce rides in as a ?_wpnonce query param.
		register_rest_route(
			self::NS,
			'/posts/(?P<id>\d+)/unlock',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'unlock_post' ),
				'permission_callback' => function () {
					return current_user_can( 'edit_posts' );
				},
			)
		);

		register_rest_route(
			self::NS,
			'/notifications',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'notifications' ),
				'permission_callback' => function () {
					return current_user_can( 'edit_posts' );
				},
			)
		);

		// One round trip for the boot burst: notifications, plugin caches,
		// core status, pending-comment badge, types and the order summary.
		// Each section internally rides the SAME route the standalone fetch
		// used, so shapes and permission checks stay identical by
		// construction. The standalone routes all remain (refreshes use them).
		register_rest_route(
			self::NS,
			'/boot-status',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'boot_status' ),
				'permission_callback' => function () {
					return current_user_can( 'edit_posts' );
				},
			)
		);

		// The locale-dependent slice of the boot payload, so changing
		// language can repaint the app instead of demanding a reload. GET,
		// because it reads: the language was already switched by the POST
		// that preceded it, and route_locale() has this namespace serving the
		// user's language, so simply building the payload here yields the new
		// one.
		register_rest_route(
			self::NS,
			'/boot-locale',
			array(
				'methods'             => 'GET',
				'callback'            => function () {
					return rest_ensure_response( Minn_Admin::locale_payload() );
				},
				'permission_callback' => function () {
					return current_user_can( 'edit_posts' );
				},
			)
		);

		register_rest_route(
			self::NS,
			'/notifications/read',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'notifications_read' ),
				'permission_callback' => function () {
					return current_user_can( 'edit_posts' );
				},
			)
		);

		// Hide/unhide a captured admin notice in Minn's own digest — the
		// answer for notices whose dismissal only exists as plugin-specific
		// admin-ajax JS that Minn cannot replay (see Minn_Admin_Notices).
		foreach ( array( 'hide', 'unhide' ) as $op ) {
			register_rest_route(
				self::NS,
				'/notices/' . $op,
				array(
					'methods'             => 'POST',
					'permission_callback' => function () {
						return current_user_can( 'edit_posts' );
					},
					'args'                => array(
						'id'    => array(
							'type'     => 'string',
							// Hide requires a 12-char hash; unhide also accepts
							// "all" / "*" / "" to clear every hide (suite reset).
							'required' => 'hide' === $op,
						),
						'clear' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
					'callback'            => function ( WP_REST_Request $request ) use ( $op ) {
						$id = (string) $request['id'];
						if ( 'unhide' === $op && ( ! empty( $request['clear'] ) || in_array( $id, array( '', 'all', '*' ), true ) ) ) {
							Minn_Admin_Notices::unhide( 'all' );
							return rest_ensure_response( array( 'ok' => true, 'cleared' => true ) );
						}
						if ( ! preg_match( '/^[a-f0-9]{12}$/', $id ) ) {
							return new WP_Error( 'bad_id', __( 'Invalid notice id.', 'minn-admin' ), array( 'status' => 400 ) );
						}
						Minn_Admin_Notices::$op( $id );
						return rest_ensure_response( array( 'ok' => true ) );
					},
				)
			);
		}

		// Whitelisted notice ajax (Everest "No, Thanks" / "Allow" and peers):
		// href="#" buttons that only work via admin-ajax JS in wp-admin.
		register_rest_route(
			self::NS,
			'/notices/ajax',
			array(
				'methods'             => 'POST',
				'permission_callback' => function () {
					return current_user_can( 'edit_posts' );
				},
				'args'                => array(
					'action'    => array(
						'type'     => 'string',
						'required' => true,
					),
					'args'      => array(
						'type'    => 'object',
						'default' => array(),
					),
					'notice_id' => array(
						'type'    => 'string',
						'default' => '',
					),
				),
				'callback'            => function ( WP_REST_Request $request ) {
					$result = Minn_Admin_Notices::run_ajax(
						sanitize_key( $request['action'] ),
						is_array( $request['args'] ) ? $request['args'] : array()
					);
					if ( is_wp_error( $result ) ) {
						return $result;
					}
					// Also hide from Minn's digest so a lagging re-capture
					// does not bounce the row back before the plugin's option sticks.
					$id = preg_replace( '/[^a-f0-9]/', '', (string) $request['notice_id'] );
					if ( strlen( $id ) === 12 ) {
						Minn_Admin_Notices::hide( $id );
					}
					return rest_ensure_response( array( 'ok' => true ) );
				},
			)
		);

		register_rest_route(
			self::NS,
			'/plugin-updates',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'plugin_updates' ),
				'permission_callback' => function () {
					return current_user_can( 'update_plugins' );
				},
			)
		);

		register_rest_route(
			self::NS,
			'/translations',
			array(
				'methods'             => 'GET',
				'callback'            => function () {
					return rest_ensure_response( self::translation_update_summary() );
				},
				'permission_callback' => function () {
					return current_user_can( 'update_languages' );
				},
			)
		);

		// Every language installed on this site (core + plugin + theme packs),
		// not just the ones with an update waiting — so an unused language can
		// be seen and removed even when everything is current.
		register_rest_route(
			self::NS,
			'/translations/installed',
			array(
				'methods'             => 'GET',
				'callback'            => function () {
					return rest_ensure_response( array( 'languages' => self::installed_languages() ) );
				},
				'permission_callback' => function () {
					return current_user_can( 'update_languages' );
				},
			)
		);

		// Remove one installed language: delete its core + plugin + theme
		// translation files, then re-check so the pending count settles. The
		// site language and any locale a user has personally selected are
		// refused — removing those would break a real reader.
		register_rest_route(
			self::NS,
			'/translations/remove',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'remove_language' ),
				'permission_callback' => function () {
					return current_user_can( 'update_languages' );
				},
				'args'                => array(
					'locale' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/translations/update',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'update_translations' ),
				'permission_callback' => function () {
					return current_user_can( 'update_languages' );
				},
				'args'                => array(
					// A client-minted id the batch reports progress under.
					'token' => array( 'sanitize_callback' => 'sanitize_key' ),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/translations/update-progress',
			array(
				'methods'             => 'GET',
				'permission_callback' => function () {
					return current_user_can( 'update_languages' );
				},
				'args'                => array(
					'token' => array( 'required' => true, 'sanitize_callback' => 'sanitize_key' ),
				),
				'callback'            => function ( $req ) {
					$p = get_transient( 'minn_bulk_update_' . $req['token'] );
					return rest_ensure_response( is_array( $p ) ? $p : array( 'known' => false ) );
				},
			)
		);

		register_rest_route(
			self::NS,
			'/auto-updates',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'toggle_auto_updates' ),
				'permission_callback' => function ( WP_REST_Request $request ) {
					return current_user_can( 'theme' === $request['type'] ? 'update_themes' : 'update_plugins' );
				},
				'args'                => array(
					'type'    => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => array( 'plugin', 'theme' ),
					),
					'asset'   => array(
						'type'     => 'string',
						'required' => true,
					),
					'enabled' => array(
						'type'     => 'boolean',
						'required' => true,
					),
				),
			)
		);

		// Per-object meta cap, not the plural primitive. `edit_users` is
		// administrator-only on stock WordPress, but WooCommerce grants it
		// outright to every shop_manager and relies ENTIRELY on its
		// map_meta_cap filter to confine them to customers — a filter that only
		// runs for `edit_user, $id`. Checking the primitive skips that
		// confinement and lets a shop manager read an administrator's session
		// IPs and force them out. Also require a session and a real target: an
		// anonymous request has get_current_user_id() === 0, and the route
		// regex happily matches /users/0/sessions.
		// The same floor $edit_user_gate carries, and for the same reason:
		// edit_user short-circuits to true against one's own id, so without
		// it these routes answered a Subscriber about their own account —
		// below the bar for using Minn at all. Core's profile page does show
		// its Sessions box to every role, but that is core's surface; this is
		// Minn's, and every other /users/{id}/* route here asks this first.
		$sessions_perm = function ( WP_REST_Request $request ) {
			$uid = self::target_user_id( $request );
			return is_user_logged_in() && $uid > 0 && current_user_can( 'edit_posts' )
				&& ( get_current_user_id() === $uid || current_user_can( 'edit_user', $uid ) );
		};

		register_rest_route(
			self::NS,
			'/users/(?P<id>\d+)/sessions',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'user_sessions' ),
					'permission_callback' => $sessions_perm,
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( __CLASS__, 'destroy_all_sessions' ),
					'permission_callback' => $sessions_perm,
				),
			)
		);

		register_rest_route(
			self::NS,
			'/users/(?P<id>\d+)/sessions/(?P<verifier>[a-f0-9]{40,64})',
			array(
				'methods'             => 'DELETE',
				'callback'            => array( __CLASS__, 'destroy_session' ),
				'permission_callback' => $sessions_perm,
			)
		);

		// Another user's Minn appearance + language — the /minn-admin/users/{id}
		// page (GH #8): admins pre-configure a user's Minn experience before
		// their first sign-in. Same callbacks as the /me routes; the {id}
		// param retargets them, gated on edit_user like wp-admin's profile.
		// Resolve the target from the URL SEGMENT, exactly like the handlers do
		// via self::target_user_id(). `$request['id']` also resolves from the
		// JSON body, the POST body and the query string, so a gate reading it
		// could be aimed at the caller's own id (`?id=<self>`) while the handler
		// still acted on the id in the path: current_user_can('edit_user', $own)
		// is true for EVERY logged-in user, so that let a Subscriber write to an
		// administrator's account. Gate and handler must read the same source.
		$edit_user_gate = function ( WP_REST_Request $request ) {
			$url = $request->get_url_params();
			$uid = isset( $url['id'] ) ? (int) $url['id'] : 0;
			// edit_user short-circuits to true against your own id, so without
			// the edit_posts floor these routes admitted a Subscriber writing
			// to their own account, below the bar for using Minn at all. The
			// /me twins of these same handlers require it.
			return is_user_logged_in() && $uid > 0
				&& current_user_can( 'edit_posts' )
				&& current_user_can( 'edit_user', $uid );
		};
		register_rest_route(
			self::NS,
			'/users/(?P<id>\d+)/appearance',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'get_my_appearance' ),
					'permission_callback' => $edit_user_gate,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'update_my_appearance' ),
					'permission_callback' => $edit_user_gate,
				),
			)
		);
		// The target user's hidden-items restore list + admin restore (GH #7):
		// the user edit page shows what they hid and lets an admin bring it
		// back. Restore only — hiding remains each user's own choice.
		register_rest_route(
			self::NS,
			'/users/(?P<id>\d+)/hidden',
			array(
				'methods'             => 'GET',
				'callback'            => function ( WP_REST_Request $request ) {
					return rest_ensure_response( array(
						'hidden' => Minn_Admin_Surfaces::hidden_for_user( self::target_user_id( $request ) ),
					) );
				},
				'permission_callback' => $edit_user_gate,
			)
		);
		register_rest_route(
			self::NS,
			'/users/(?P<id>\d+)/integrations/unhide',
			array(
				'methods'             => 'POST',
				'callback'            => function ( WP_REST_Request $request ) {
					$uid = self::target_user_id( $request );
					Minn_Admin_Surfaces::unhide_integration( (string) $request['integration'], $uid );
					return rest_ensure_response( array(
						'ok'     => true,
						'hidden' => Minn_Admin_Surfaces::hidden_for_user( $uid ),
					) );
				},
				'permission_callback' => $edit_user_gate,
				'args'                => array(
					'integration' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => function ( $v ) {
							return preg_replace( '/[^a-z0-9:_-]/', '', strtolower( (string) $v ) );
						},
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/users/(?P<id>\d+)/language',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'set_my_language' ),
				'permission_callback' => $edit_user_gate,
				'args'                => array(
					'locale' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => function ( $v ) {
							return preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $v );
						},
					),
				),
			)
		);

		// Current user's Minn UI appearance (color scheme). Self only.
		// The site's default appearance (Settings → Appearance). Site-wide, so
		// manage_options like every other site setting.
		register_rest_route(
			self::NS,
			'/site-appearance',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'get_site_appearance' ),
					'permission_callback' => function () {
						return current_user_can( 'manage_options' );
					},
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'update_site_appearance' ),
					'permission_callback' => function () {
						return current_user_can( 'manage_options' );
					},
				),
			)
		);

		register_rest_route(
			self::NS,
			'/me/appearance',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'get_my_appearance' ),
					'permission_callback' => function () {
						return is_user_logged_in() && current_user_can( 'edit_posts' );
					},
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'update_my_appearance' ),
					'permission_callback' => function () {
						return is_user_logged_in() && current_user_can( 'edit_posts' );
					},
					'args'                => array(
						'scheme' => array(
							'type'              => 'string',
							'required'          => false,
							'sanitize_callback' => 'sanitize_key',
						),
						'custom' => array(
							'type'     => 'object',
							'required' => false,
						),
						// Legacy fields still accepted and migrated in normalize_appearance.
						'accent' => array(
							'type'     => 'string',
							'required' => false,
						),
						'font'   => array(
							'type'              => 'string',
							'required'          => false,
							'sanitize_callback' => 'sanitize_key',
						),
					),
				),
			)
		);

		// Users list with session-status filter (active / expired / never).
		// Core wp/v2/users can't filter on session_tokens (serialized meta with
		// nested expiration), so this endpoint classifies tokens in PHP then
		// paginates via WP_User_Query include/exclude.
		// Per-user integration hide/unhide (goal #7). Both answer with the
		// fresh boot slices so one round trip repaints nav + panels + the
		// restore list without a reload.
		foreach ( array( 'hide', 'unhide' ) as $op ) {
			register_rest_route(
				self::NS,
				'/integrations/' . $op,
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'hide' === $op ? 'hide_integration' : 'unhide_integration' ),
					'permission_callback' => function () {
						return is_user_logged_in() && current_user_can( 'edit_posts' );
					},
					'args'                => array(
						'id' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => function ( $v ) {
								return preg_replace( '/[^a-z0-9_:\-]/', '', strtolower( (string) $v ) );
							},
						),
					),
				)
			);
		}

		// Language catalog + per-user language. GET mirrors options-general's
		// Site Language dropdown (installed + downloadable, cached by core's
		// available_translations transient); POST sets the CURRENT user's
		// locale, downloading the language pack first when needed — exactly
		// what saving options-general.php does.
		register_rest_route(
			self::NS,
			'/languages',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'get_languages' ),
				'permission_callback' => function () {
					return is_user_logged_in() && current_user_can( 'edit_posts' );
				},
			)
		);
		// Role defaults: site-wide admin-experience policy per role (the
		// Users → Role defaults tab). GET lists roles with people counts and
		// the stored policies; POST replaces the policies wholesale. A policy
		// overlays profile preferences at read time and never writes them.
		register_rest_route(
			self::NS,
			'/role-defaults',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'get_role_defaults' ),
					'permission_callback' => function () {
						return current_user_can( 'manage_options' );
					},
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'set_role_defaults' ),
					'permission_callback' => function () {
						return current_user_can( 'manage_options' );
					},
				),
			)
		);
		// The theme's custom logo (a theme_mod, not a wp/v2 setting) — the
		// last Site Identity piece. Gated on the active theme declaring
		// custom-logo support, exactly like the Customizer control.
		register_rest_route(
			self::NS,
			'/site-logo',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'get_site_logo' ),
					'permission_callback' => function () {
						return current_user_can( 'edit_theme_options' );
					},
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'set_site_logo' ),
					'permission_callback' => function () {
						return current_user_can( 'edit_theme_options' );
					},
					'args'                => array(
						'id' => array(
							'type'     => 'integer',
							'required' => true,
						),
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/site/language',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'set_site_language' ),
				'permission_callback' => function () {
					return current_user_can( 'manage_options' );
				},
				'args'                => array(
					// Required: '' is English, so a body without it must not
					// read as a choice of English.
					'locale' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/me/language',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'set_my_language' ),
				'permission_callback' => function () {
					return is_user_logged_in() && current_user_can( 'edit_posts' );
				},
				'args'                => array(
					'locale' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => function ( $v ) {
							return preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $v );
						},
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/users',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'list_users' ),
				'permission_callback' => function () {
					return current_user_can( 'list_users' );
				},
				'args'                => array(
					'page'     => array(
						'type'    => 'integer',
						'default' => 1,
						'minimum' => 1,
					),
					'per_page' => array(
						'type'    => 'integer',
						'default' => 50,
						'minimum' => 1,
						'maximum' => 100,
					),
					'search'   => array(
						'type'    => 'string',
						'default' => '',
					),
					'roles'    => array(
						'type'    => 'string',
						'default' => '',
					),
					'orderby'  => array(
						'type'    => 'string',
						'default' => 'registered_date',
						'enum'    => array( 'id', 'name', 'email', 'registered_date', 'slug' ),
					),
					'order'    => array(
						'type'    => 'string',
						'default' => 'desc',
						'enum'    => array( 'asc', 'desc' ),
					),
					'session'  => array(
						'type'    => 'string',
						'default' => 'all',
						'enum'    => array( 'all', 'active', 'expired', 'never' ),
					),
				),
			)
		);

		// Per-object meta cap — see $sessions_perm above for why the plural
		// primitive is not enough on a WooCommerce site — plus the same role
		// floor the email route carries. edit_user short-circuits against
		// one's own id, so without it any Subscriber could have the site mint
		// them a reset link from the admin API. wp-login already offers that
		// to everyone, so nothing is lost by refusing it here, where these
		// routes exist for an administrator emailing somebody else a link.
		$reset_link_gate = function ( WP_REST_Request $request ) {
			$uid = self::target_user_id( $request );
			return is_user_logged_in() && $uid > 0 && current_user_can( 'edit_user', $uid )
				&& ( get_current_user_id() !== $uid || current_user_can( 'list_users' ) );
		};

		// Password-reset email (wp-admin "Send password reset").
		register_rest_route(
			self::NS,
			'/users/(?P<id>\d+)/reset-password',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'user_reset_password' ),
				'permission_callback' => $reset_link_gate,
			)
		);

		// The new-account email (wp-admin Add User's "Send the new user an
		// email about their account"): the username and a link to set a
		// password, the same kind of link the reset route mints.
		register_rest_route(
			self::NS,
			'/users/(?P<id>\d+)/welcome',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'user_send_welcome' ),
				'permission_callback' => $reset_link_gate,
			)
		);

		// Multisite "Remove from this site" — the per-site counterpart of
		// deletion, which core REST refuses outright on multisite (501).
		// The remove_user meta cap carries core's own rules (super-admin
		// targets need a super-admin actor); the id resolves from the URL
		// segment in the gate AND the handler (target_user_id rule).
		register_rest_route(
			self::NS,
			'/users/(?P<id>\d+)/remove',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'user_remove_from_site' ),
				'permission_callback' => function ( WP_REST_Request $request ) {
					$url = $request->get_url_params();
					$id  = isset( $url['id'] ) ? (int) $url['id'] : 0;
					return is_multisite() && $id && current_user_can( 'remove_user', $id );
				},
			)
		);

		// Multisite "Add existing user": attach a network account to this
		// site with a role — wp-admin's user-new.php Add Existing flow,
		// which promote_users holders (subsite admins) may run even though
		// creating accounts stays a network-admin job.
		register_rest_route(
			self::NS,
			'/users/add-existing',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'user_add_existing' ),
				'permission_callback' => function () {
					return is_multisite() && current_user_can( 'promote_users' );
				},
				'args'                => array(
					'user' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'role' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_key',
					),
				),
			)
		);

		// Styled HTML email from Minn Admin to a user.
		register_rest_route(
			self::NS,
			'/users/(?P<id>\d+)/email',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'user_send_email' ),
				// Per-object meta cap — see $sessions_perm above — plus a role
				// floor. edit_user short-circuits against one's own id, so
				// without list_users any Subscriber could make the site send
				// arbitrary content From its admin address, with the site's
				// real SPF/DKIM alignment, to an inbox they control.
				'permission_callback' => function ( WP_REST_Request $request ) {
					$uid = self::target_user_id( $request );
					return is_user_logged_in() && $uid > 0 && current_user_can( 'edit_user', $uid )
						&& ( get_current_user_id() !== $uid || current_user_can( 'list_users' ) );
				},
				'args'                => array(
					'subject' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'message' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_textarea_field',
					),
				),
			)
		);

		// Reply to a form entry by email. The recipient is an address the
		// entry itself holds, read through its provider's own detail route
		// (so that route's view permission decides), never one the client
		// names freely: without that check this would be a mail relay From
		// the site's admin address to any inbox.
		register_rest_route(
			self::NS,
			'/entries/reply',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'entry_reply' ),
				'permission_callback' => function () {
					return is_user_logged_in() && current_user_can( 'edit_posts' );
				},
				'args'                => array(
					'surface' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_key',
					),
					'id'      => array(
						'type'     => 'string',
						'required' => true,
					),
					'to'      => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_email',
					),
					'subject' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'message' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_textarea_field',
					),
				),
			)
		);

		// WooCommerce order helpers (email + resend WC transactional emails).
		// Order CRUD/refunds ride wc/v3; these cover what core WC REST leaves out.
		if ( class_exists( 'WooCommerce' ) ) {
			$order_cap = function ( WP_REST_Request $request ) {
				if ( ! current_user_can( 'edit_shop_orders' ) ) {
					return false;
				}
				$url_params = $request->get_url_params();
				$id         = absint( $url_params['id'] ?? 0 );
				return ! $id || current_user_can( 'edit_post', $id );
			};
			register_rest_route(
				self::NS,
				'/orders/(?P<id>\d+)/email',
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'order_send_email' ),
					'permission_callback' => $order_cap,
					'args'                => array(
						'subject' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
						),
						'message' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_textarea_field',
						),
					),
				)
			);
			register_rest_route(
				self::NS,
				'/orders/(?P<id>\d+)/emails',
				array(
					array(
						'methods'             => 'GET',
						'callback'            => array( __CLASS__, 'order_list_emails' ),
						'permission_callback' => $order_cap,
					),
					array(
						'methods'             => 'POST',
						'callback'            => array( __CLASS__, 'order_trigger_email' ),
						'permission_callback' => $order_cap,
						'args'                => array(
							'email_id' => array(
								'type'              => 'string',
								'required'          => true,
								'sanitize_callback' => 'sanitize_key',
							),
						),
					),
				)
			);
			register_rest_route(
				self::NS,
				'/wc/gateways',
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'wc_payment_gateways' ),
					'permission_callback' => $order_cap,
				)
			);
			// The orders that used a coupon, found by their coupon lines.
			// WooCommerce's order search matches the code anywhere (a
			// product named like it, an address), so its newest hits could
			// hold none of the real uses. Ids only: the client reads the
			// orders through wc/v3, under WooCommerce's own read check.
			register_rest_route(
				self::NS,
				'/coupons/(?P<id>\d+)/orders',
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'coupon_orders' ),
					'permission_callback' => function ( WP_REST_Request $request ) {
						$url = $request->get_url_params();
						$id  = absint( $url['id'] ?? 0 );
						// Every order that used it, so every seller's: a
						// marketplace vendor edits shop orders but not others'.
						return $id > 0 && current_user_can( 'edit_others_shop_orders' ) && current_user_can( 'edit_post', $id );
					},
					'args'                => array(
						'page' => array(
							'type'    => 'integer',
							'default' => 1,
							'minimum' => 1,
						),
					),
				)
			);
			// Restore a trashed order. WooCommerce's REST API trashes and
			// deletes (DELETE wc/v3/orders/{id}) but has no way back, so this
			// is the one piece Minn adds. Gated exactly like that DELETE: the
			// right to trash an order is the right to un-trash it.
			register_rest_route(
				self::NS,
				'/wc/orders/(?P<id>\d+)/restore',
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'wc_order_restore' ),
					'permission_callback' => function ( WP_REST_Request $request ) {
						$id = self::target_order_id( $request );
						return $id > 0
							&& current_user_can( 'edit_shop_orders' )
							&& function_exists( 'wc_rest_check_post_permissions' )
							&& wc_rest_check_post_permissions( 'shop_order', 'delete', $id );
					},
				)
			);
			register_rest_route(
				self::NS,
				'/wc/orders/(?P<id>\d+)/refund-state',
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'wc_order_refund_state' ),
					'permission_callback' => $order_cap,
				)
			);
			// Which orders on a list page belong to a subscription. One request
			// for the whole page: the alternative is asking WooCommerce for
			// every order's meta_data, which drags the entire meta bag of every
			// row across the wire to read one key.
			register_rest_route(
				self::NS,
				'/wc/orders/subscription-relations',
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'wc_order_subscription_relations' ),
					'permission_callback' => $order_cap,
					'args'                => array(
						'ids' => array(
							'type'     => 'string',
							'required' => true,
						),
					),
				)
			);
			// The gateway's own "view this payment" link, the one wp-admin
			// wraps around the transaction ID (Stripe's dashboard, for one).
			// Rides wc/v3 so the order detail's save-then-refetch keeps it in
			// step with an edited transaction ID. WordPress includes an extra
			// field in every response that has no _fields (list pages, webhook
			// payloads, wc-analytics), so the callback answers null unless the
			// request names it.
			register_rest_field(
				'shop_order',
				'minn_transaction',
				array(
					'get_callback' => array( __CLASS__, 'wc_order_transaction_link' ),
					'schema'       => array(
						'type'        => array( 'object', 'null' ),
						'context'     => array( 'view', 'edit' ),
						'readonly'    => true,
						'description' => __( 'Link to the payment in the payment provider\'s dashboard, as the order screen shows it.', 'minn-admin' ),
						'properties'  => array(
							'url'      => array( 'type' => 'string' ),
							'provider' => array( 'type' => 'string' ),
						),
					),
				)
			);
		}

		register_rest_route(
			self::NS,
			'/themes',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'list_themes' ),
				'permission_callback' => function () {
					return current_user_can( 'switch_themes' );
				},
			)
		);

		foreach ( array( 'activate', 'delete', 'update' ) as $theme_action ) {
			register_rest_route(
				self::NS,
				'/themes/' . $theme_action,
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'theme_' . $theme_action ),
					'permission_callback' => function () use ( $theme_action ) {
						$caps = array(
							'activate' => 'switch_themes',
							'delete'   => 'delete_themes',
							'update'   => 'update_themes',
						);
						return current_user_can( $caps[ $theme_action ] );
					},
					'args'                => array(
						'stylesheet' => array(
							'type'     => 'string',
							'required' => true,
						),
					),
				)
			);
		}

		// Terms manager: taxonomy switcher data + merge. Term CRUD itself
		// rides core's own wp/v2 taxonomy routes (create/update/delete with
		// core's per-taxonomy capability checks); only merge is Minn's.
		register_rest_route(
			self::NS,
			'/term-taxonomies',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'term_taxonomies' ),
				'permission_callback' => function () {
					return current_user_can( 'edit_posts' );
				},
			)
		);

		register_rest_route(
			self::NS,
			'/terms/merge',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'merge_terms' ),
				'permission_callback' => function () {
					// The app's own floor; the real check is per-taxonomy in the callback.
					return current_user_can( 'edit_posts' );
				},
				'args'                => array(
					'taxonomy' => array( 'type' => 'string', 'required' => true ),
					'from'     => array( 'type' => 'integer', 'required' => true ),
					'into'     => array( 'type' => 'integer', 'required' => true ),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/navigation/usage',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'navigation_usage' ),
				'permission_callback' => function () {
					return current_user_can( 'edit_theme_options' );
				},
			)
		);

		register_rest_route(
			self::NS,
			'/templates/usage',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'template_usage' ),
				'permission_callback' => function () {
					return current_user_can( 'edit_theme_options' );
				},
			)
		);

		register_rest_route(
			self::NS,
			'/styles/variations',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'style_variations' ),
				'permission_callback' => function () {
					return current_user_can( 'edit_theme_options' );
				},
			)
		);
		register_rest_route(
			self::NS,
			'/styles/history',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'styles_history' ),
				'permission_callback' => function () {
					return current_user_can( 'edit_theme_options' );
				},
			)
		);
		register_rest_route(
			self::NS,
			'/styles/update',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'styles_update' ),
				'permission_callback' => function () {
					return current_user_can( 'edit_theme_options' );
				},
			)
		);
		register_rest_route(
			self::NS,
			'/styles/mix',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'styles_mix' ),
				'permission_callback' => function () {
					return current_user_can( 'edit_theme_options' );
				},
				'args'                => array(
					'kind' => array( 'type' => 'string', 'required' => true, 'enum' => array( 'colors', 'typography' ) ),
					'id'   => array( 'type' => 'string', 'required' => true ),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/styles/restore',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'styles_restore' ),
				'permission_callback' => function () {
					return current_user_can( 'edit_theme_options' );
				},
				'args'                => array(
					'revision' => array( 'type' => 'integer', 'required' => true ),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/themes/search',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'search_themes' ),
				'permission_callback' => function () {
					return current_user_can( 'install_themes' );
				},
				'args'                => array(
					'q' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/themes/install',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'install_theme' ),
				'permission_callback' => function () {
					return current_user_can( 'install_themes' );
				},
				'args'                => array(
					'slug' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/themes/upload',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'upload_theme' ),
				'permission_callback' => function () {
					return current_user_can( 'upload_themes' ) && current_user_can( 'upload_files' );
				},
			)
		);

		register_rest_route(
			self::NS,
			'/plugins/search',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'search_plugins' ),
				'permission_callback' => function () {
					return current_user_can( 'install_plugins' );
				},
				'args'                => array(
					'q'    => array(
						'type'     => 'string',
						'required' => true,
					),
					'page' => array(
						'type'    => 'integer',
						'default' => 1,
						'minimum' => 1,
					),
				),
			)
		);

		// Hover-tooltip payload for the Add-plugin catalog (one slug at a time).
		register_rest_route(
			self::NS,
			'/plugins/info',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'plugin_info' ),
				'permission_callback' => function () {
					return current_user_can( 'install_plugins' );
				},
				'args'                => array(
					'slug' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_title',
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/plugins/upload',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'upload_plugin' ),
				// upload_plugins, not install_plugins: core's own upload screen
				// asks for it, and hosts deny it to keep installs to wp.org.
				'permission_callback' => function () {
					return current_user_can( 'upload_plugins' ) && current_user_can( 'upload_files' );
				},
			)
		);

		// Install from a remote zip (GitHub release, etc.). Used by the curated
		// Add-plugin catalog for plugins that are not on wordpress.org.
		register_rest_route(
			self::NS,
			'/plugins/install-url',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'install_plugin_from_url' ),
				// A zip from anywhere is an upload as far as core is concerned.
				'permission_callback' => function () {
					return current_user_can( 'upload_plugins' );
				},
				'args'                => array(
					'url'    => array(
						'type'     => 'string',
						'required' => false,
					),
					'github' => array(
						'type'     => 'string',
						'required' => false,
					),
					'asset'  => array(
						'type'     => 'string',
						'required' => false,
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/plugins/update',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'update_single_plugin' ),
				'permission_callback' => function () {
					return current_user_can( 'update_plugins' );
				},
				'args'                => array(
					'plugin' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/core',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'core_status' ),
				'permission_callback' => function () {
					return current_user_can( 'update_core' );
				},
			)
		);

		register_rest_route(
			self::NS,
			'/core/update',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'core_update' ),
				'permission_callback' => function () {
					return current_user_can( 'update_core' );
				},
			)
		);

		// Multisite only: re-run every subsite's DB migration (see
		// core_network_upgrade), for whoever core's own Upgrade Network
		// screen admits (can_upgrade_network).
		register_rest_route(
			self::NS,
			'/core/network-upgrade',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'core_network_upgrade' ),
				'permission_callback' => array( __CLASS__, 'can_upgrade_network' ),
			)
		);

		register_rest_route(
			self::NS,
			'/updates/all',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'update_all' ),
				'permission_callback' => function () {
					return current_user_can( 'update_plugins' ) || current_user_can( 'update_themes' ) || current_user_can( 'update_languages' );
				},
				'args'                => array(
					'token'        => array( 'sanitize_callback' => 'sanitize_key' ),
					'plugins'      => array( 'type' => 'boolean' ),
					'themes'       => array( 'type' => 'boolean' ),
					'translations' => array( 'type' => 'boolean' ),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/plugins/update-all',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'update_all_plugins' ),
				'permission_callback' => function () {
					return current_user_can( 'update_plugins' );
				},
				'args'                => array(
					// A client-minted id the batch reports progress under.
					'token' => array( 'sanitize_callback' => 'sanitize_key' ),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/cache/purge',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'cache_purge' ),
				'permission_callback' => function () {
					return current_user_can( 'manage_options' );
				},
			)
		);

		register_rest_route(
			self::NS,
			'/connectors',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'connectors' ),
				'permission_callback' => function () {
					return current_user_can( 'manage_options' );
				},
			)
		);

		register_rest_route(
			self::NS,
			'/posts/(?P<id>\d+)/duplicate',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'duplicate_post' ),
				'permission_callback' => function ( $request ) {
					return current_user_can( 'edit_post', (int) Minn_Admin::path_param( $request ) );
				},
			)
		);

		// What a revision changed OUTSIDE the content: custom fields. Core
		// revisions carry no postmeta, but field plugins write their own values
		// onto the revision post, so the comparison is a read away.
		register_rest_route(
			'minn-admin/v1',
			'/revision-fields/(?P<id>\d+)/(?P<revision>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'revision_fields' ),
				'permission_callback' => function ( $request ) {
					return current_user_can( 'edit_post', (int) Minn_Admin::path_param( $request ) );
				},
			)
		);

		// Rebuild an image block's markup for a chosen set of images. The
		// layout rules belong to the plugin that owns the block; Minn only
		// says WHICH images, in what order (see Minn_Admin::image_blocks).
		register_rest_route(
			self::NS,
			'/image-block',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rebuild_image_block' ),
				'permission_callback' => function () {
					return current_user_can( 'edit_posts' );
				},
				'args'                => array(
					'block' => array(
						'type'     => 'string',
						'required' => true,
					),
					'ids'   => array(
						'type'     => 'array',
						'required' => true,
						'items'    => array( 'type' => 'integer' ),
						// One lookup per id: the same ceiling as the media folders move.
						'maxItems' => 500,
					),
					'raw'   => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);

		// Shortcodes the editor can offer as tokens inside in-place text: the
		// registered tag names, plus what themes and plugins describe through
		// minn_admin_shortcode_hints (label, attribute choices, current output).
		register_rest_route(
			self::NS,
			'/shortcodes',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'shortcode_hints' ),
				'permission_callback' => function () {
					return current_user_can( 'edit_posts' );
				},
			)
		);

		register_rest_route(
			self::NS,
			'/render-blocks',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'render_blocks' ),
				'permission_callback' => function () {
					return current_user_can( 'edit_posts' );
				},
				'args'                => array(
					'blocks' => array(
						'type'     => 'array',
						'required' => true,
						'items'    => array( 'type' => 'string' ),
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/editor-styles',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'editor_styles' ),
				'permission_callback' => function () {
					return current_user_can( 'edit_posts' );
				},
			)
		);

		// Live re-poll of the boot payload keys that change when plugins/
		// themes are toggled — insertable blocks, inspector forms, design-
		// library flags. Same shape as window.MINN's boot fields.
		register_rest_route(
			self::NS,
			'/editor-blocks',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'editor_blocks' ),
				'permission_callback' => function () {
					return current_user_can( 'edit_posts' );
				},
			)
		);

		// Same idea for the sidebar: B.surfaces is a boot snapshot, so
		// activating/deactivating Safe Redirect Manager (etc.) would leave
		// stale nav items until a full reload without this re-poll.
		register_rest_route(
			self::NS,
			'/surfaces',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'surfaces' ),
				'permission_callback' => function () {
					return current_user_can( 'edit_posts' );
				},
			)
		);

		// Run a surface's one-time plugin setup (the `setup` descriptor key)
		// through the plugin's own installer. Capability is the SURFACE's own
		// cap, checked in the handler where the descriptor is at hand.
		register_rest_route(
			self::NS,
			'/surfaces/(?P<id>[a-z0-9_-]+)/setup',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'surface_setup' ),
				// Nothing below the app's own floor has any reason to reach a
				// setup route; the surface's own capability is still checked
				// in the handler, where the descriptor can be read.
				'permission_callback' => function () {
					return current_user_can( 'edit_posts' );
				},
			)
		);

		register_rest_route(
			self::NS,
			'/patterns',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'patterns' ),
				'permission_callback' => function () {
					return current_user_can( 'edit_posts' );
				},
			)
		);

		// Single pattern content — `name` is a query arg because pattern names
		// contain slashes (otter-blocks/aw-hero-split).
		register_rest_route(
			self::NS,
			'/pattern',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'pattern' ),
				'permission_callback' => function () {
					return current_user_can( 'edit_posts' );
				},
				'args'                => array(
					'name' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);

		$permalinks_perm = function () {
			return current_user_can( 'manage_options' );
		};
		register_rest_route(
			self::NS,
			'/permalinks',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'get_permalinks' ),
					'permission_callback' => $permalinks_perm,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'save_permalinks' ),
					'permission_callback' => $permalinks_perm,
					'args'                => array(
						'structure'     => array(
							'type'     => 'string',
							'required' => true,
						),
						'category_base' => array( 'type' => 'string' ),
						'tag_base'      => array( 'type' => 'string' ),
					),
				),
			)
		);

		// Custom CSS — core's per-theme custom_css post (what the Customizer's
		// "Additional CSS" edits), surfaced in Settings → Design. Cap is core's
		// own edit_css (unfiltered_html-mapped; super-admin-only on multisite).
		// Core's only UI for the custom_css post is the Customizer, which needs
		// `customize` (edit_theme_options) on top of edit_css. edit_css alone
		// resolves to unfiltered_html, which editors hold — so this route was a
		// lower door to a stylesheet that renders on every front-end page.
		$css_perm = function () {
			return current_user_can( 'edit_css' ) && current_user_can( 'edit_theme_options' );
		};
		register_rest_route(
			self::NS,
			'/custom-css',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'get_custom_css' ),
					'permission_callback' => $css_perm,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'save_custom_css' ),
					'permission_callback' => $css_perm,
					'args'                => array(
						'css' => array(
							'type'     => 'string',
							'required' => true,
						),
					),
				),
			)
		);

		// System diagnostics — the developer's "what am I running on" page.
		register_rest_route(
			self::NS,
			'/system',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'system_info' ),
				'permission_callback' => array( __CLASS__, 'can_read_system' ),
			)
		);

		// Toggle a whitelisted debug constant in wp-config.php. Sensitive — the
		// callback re-checks writability, DISALLOW_FILE_MODS and multisite.
		register_rest_route(
			self::NS,
			'/system/config',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'set_config_constant' ),
				// edit_files as well as manage_options: this rewrites
				// wp-config.php, and core gates every other dashboard-driven
				// PHP write on edit_files, which map_meta_cap resolves
				// separately. They coincide on stock WordPress; role plugins
				// routinely grant manage_options to a site manager while
				// withholding file editing.
				'permission_callback' => function () {
					return self::can_read_system() && current_user_can( 'edit_files' );
				},
				'args'                => array(
					'constant' => array(
						'type'     => 'string',
						'required' => true,
					),
					'value'    => array(
						'type'     => 'boolean',
						'required' => true,
					),
				),
			)
		);

		// Full autoload + cron detail behind the System page's summary rows.
		register_rest_route(
			self::NS,
			'/system/autoload',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'autoload_detail' ),
				'permission_callback' => array( __CLASS__, 'can_read_system' ),
			)
		);
		register_rest_route(
			self::NS,
			'/system/cron',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'cron_detail' ),
				'permission_callback' => array( __CLASS__, 'can_read_system' ),
			)
		);

		// Read (tail) or clear the WordPress debug log.
		register_rest_route(
			self::NS,
			'/system/debug-log',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'read_debug_log' ),
					'permission_callback' => array( __CLASS__, 'can_read_logs' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( __CLASS__, 'clear_debug_log' ),
					'permission_callback' => array( __CLASS__, 'can_read_logs' ),
				),
			)
		);

		// The multi-source log viewer: list sources, tail one, clear one.
		// /system/debug-log above stays as the debug source's legacy alias.
		// wp-content is NETWORK-SHARED on multisite, so debug.log accumulates
		// every subsite's fatals and query errors, and these routes both read
		// it and truncate it. manage_options is a per-site capability that a
		// subsite administrator holds, so gate the way the database viewer
		// already does: network data needs a network capability.
		$logs_cap = array( __CLASS__, 'can_read_logs' );
		register_rest_route(
			self::NS,
			'/system/logs',
			array(
				'methods'             => 'GET',
				'callback'            => function () {
					return rest_ensure_response( array( 'sources' => Minn_Admin_Logs::list_payload() ) );
				},
				'permission_callback' => $logs_cap,
			)
		);
		register_rest_route(
			self::NS,
			'/system/logs/(?P<id>[a-zA-Z0-9:_.\-]+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => function ( WP_REST_Request $request ) {
						return rest_ensure_response( Minn_Admin_Logs::read( Minn_Admin::path_param( $request ) ) );
					},
					'permission_callback' => $logs_cap,
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => function ( WP_REST_Request $request ) {
						$result = Minn_Admin_Logs::clear( Minn_Admin::path_param( $request ) );
						return is_wp_error( $result ) ? $result : rest_ensure_response( array( 'cleared' => true ) );
					},
					'permission_callback' => $logs_cap,
				),
			)
		);

		// The "Modified" state: a live post (publish/future/private) whose
		// newest autosave revision is newer than the post itself — edits sit
		// unsaved while the old version keeps serving. The status-aware
		// autosave rule creates exactly this state; this names it. Field for
		// list rows; ?minn_modified=1 filters a collection to just those.
		$modified_types = get_post_types( array( 'show_in_rest' => true ), 'names' );
		unset( $modified_types['attachment'] );
		register_rest_field(
			array_values( $modified_types ),
			'minn_modified',
			array(
				'get_callback' => array( __CLASS__, 'post_modified_unsaved' ),
				'schema'       => array(
					'type'        => 'boolean',
					// Editor-list data, like minn_lock below. Without this the
					// field defaults into `view` context, so an anonymous
					// wp/v2/posts read computes it — one extra revision query
					// per item, and it tells the public which posts carry
					// unsaved edits.
					'context'     => array( 'edit' ),
					'description' => __( 'Whether an autosave newer than the saved post exists (live post carrying unsaved edits).', 'minn-admin' ),
				),
			)
		);
		foreach ( $modified_types as $modified_type ) {
			add_filter(
				"rest_{$modified_type}_query",
				function ( $args, $request ) use ( $modified_type ) {
					if ( empty( $request['minn_modified'] ) ) {
						return $args;
					}
					// The FIELD above is context=edit for a stated reason: it
					// tells the reader which posts carry unsaved edits. This
					// filter reaches the same fact by selecting on it, and
					// rest_{type}_query runs for unauthenticated collection
					// reads too, so without the same gate a logged-out visitor
					// could enumerate exactly the set the field withholds.
					// Ask for the edit context AND the type's edit-others cap:
					// the per-post field answers only for posts the caller may
					// edit, and the set this filter selects spans every author,
					// so a contributor would otherwise read the editorial
					// state of published posts that are not theirs.
					$type_obj = get_post_type_object( $modified_type );
					$can_edit = $type_obj && current_user_can( $type_obj->cap->edit_others_posts );
					if ( 'edit' !== $request['context'] || ! $can_edit ) {
						return $args;
					}
					$args['minn_modified'] = true;
					return $args;
				},
				10,
				2
			);
		}
		add_filter( 'posts_where', array( __CLASS__, 'posts_where_modified' ), 10, 2 );

		// "Being edited": core's own edit lock, surfaced on list rows. The
		// value is the OTHER user holding a live _edit_lock — an own lock is
		// not news, matching wp-admin's list table. Core's window rules
		// apply (wp_check_post_lock: 150s, wp_check_post_lock_window
		// filterable), so a crashed session's stale lock ages out on its own.
		register_rest_field(
			array_values( $modified_types ),
			'minn_lock',
			array(
				'get_callback' => array( __CLASS__, 'post_lock_holder' ),
				'schema'       => array(
					'type'        => array( 'object', 'null' ),
					'description' => __( 'The other user currently editing this post (core edit lock), or null.', 'minn-admin' ),
					// Edit-context only — the lock holder's id + display name is
					// list-view data for editors, not for public wp/v2 reads.
					'context'     => array( 'edit' ),
				),
			)
		);

		// Whether this person may delete this record. Core's REST links name
		// publish and assign but never delete, so the trash controls had nothing
		// to ask, and a record they can't delete answered their click with a 403.
		register_rest_field(
			array_values( $modified_types ),
			'minn_can_delete',
			array(
				'get_callback' => function ( $item ) {
					$id = isset( $item['id'] ) ? (int) $item['id'] : 0;
					return $id && current_user_can( 'delete_post', $id );
				},
				'schema'       => array(
					'type'        => 'boolean',
					'description' => __( 'Whether the current user may delete this post.', 'minn-admin' ),
					'context'     => array( 'edit' ),
				),
			)
		);

		// Months that actually hold uploads — feeds the Media view's date
		// filter combobox (wp-admin's months_dropdown, minus the markup).
		// Counts every author's uploads, so it asks what core's Media
		// screens ask.
		register_rest_route(
			self::NS,
			'/media/months',
			array(
				'methods'             => 'GET',
				'permission_callback' => function () {
					return current_user_can( 'upload_files' );
				},
				'callback'            => function () {
					global $wpdb;
					$rows = $wpdb->get_results(
						"SELECT YEAR(post_date) AS y, MONTH(post_date) AS m, COUNT(1) AS n
						 FROM {$wpdb->posts}
						 WHERE post_type = 'attachment' AND post_status != 'auto-draft'
						 GROUP BY y, m
						 ORDER BY y DESC, m DESC
						 LIMIT 120"
					);
					return rest_ensure_response( array_map( function ( $r ) {
						return array(
							'value' => sprintf( '%04d-%02d', (int) $r->y, (int) $r->m ),
							'count' => (int) $r->n,
						);
					}, (array) $rows ) );
				},
			)
		);

		// "Attached to" on media items: the parent post's identity, plus what
		// the client needs to offer an editor jump. Lazy — only computed when
		// a request's _fields asks for it (core skips unlisted fields).
		register_rest_field(
			'attachment',
			'minn_attached_to',
			array(
				'get_callback' => function ( $item ) {
					$parent = ! empty( $item['post'] ) ? (int) $item['post'] : (int) get_post_field( 'post_parent', $item['id'] );
					if ( ! $parent ) {
						return null;
					}
					$post = get_post( $parent );
					if ( ! $post || 'attachment' === $post->post_type ) {
						return null;
					}
					// Never compute a title the caller could not read. Core returns
					// attachments regardless of their parent's status, so without
					// this a draft, pending, scheduled or private parent's title
					// rides out on wp/v2/media.
					if ( ! current_user_can( 'read_post', $post->ID ) ) {
						return null;
					}
					$type = get_post_type_object( $post->post_type );
					return array(
						'id'        => $post->ID,
						'title'     => get_the_title( $post ) !== '' ? get_the_title( $post ) : __( '(no title)', 'minn-admin' ),
						'type'      => $post->post_type,
						'rest_base' => ( $type && $type->show_in_rest ) ? ( $type->rest_base ?: $post->post_type ) : null,
						'editable'  => current_user_can( 'edit_post', $post->ID ),
					);
				},
				'schema'       => array(
					'type'    => array( 'object', 'null' ),
					// Stays in view context because the media library reads it
					// there (the grid's _fields list, no context=edit). The
					// read_post check in the callback above is the actual
					// control: it returns null for a parent the caller cannot
					// read, so an anonymous request gets nothing for a draft,
					// pending, scheduled or private post. Restricting the
					// context as well only removed the Attached to button.
					'context' => array( 'view', 'edit' ),
				),
			)
		);
	}

	/**
	 * Every autoloaded option by size, for the System page's detail modal.
	 * Same variant-aware autoload IN() as the summary; capped at 200 rows
	 * (past that the long tail is sub-100-byte noise).
	 */
	public static function autoload_detail() {
		global $wpdb;
		$autoload_in  = function_exists( 'wp_autoload_values_to_autoload' )
			? array_values( (array) wp_autoload_values_to_autoload() )
			: array( 'yes', 'on', 'auto', 'auto-on' );
		$placeholders = implode( ',', array_fill( 0, count( $autoload_in ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQL -- placeholders built above
		$totals = $wpdb->get_row( $wpdb->prepare(
			"SELECT COUNT(*) AS c, COALESCE(SUM(LENGTH(option_value)),0) AS s FROM {$wpdb->options} WHERE autoload IN ($placeholders)",
			$autoload_in
		) );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT option_name AS name, LENGTH(option_value) AS len, autoload FROM {$wpdb->options} WHERE autoload IN ($placeholders) ORDER BY len DESC LIMIT 200",
			$autoload_in
		) );
		// phpcs:enable
		return rest_ensure_response( array(
			'count'      => (int) $totals->c,
			'size'       => (int) $totals->s,
			'size_human' => size_format( (int) $totals->s, 1 ),
			'shown'      => count( (array) $rows ),
			'items'      => array_map( function ( $r ) {
				return array(
					'name'     => (string) $r->name,
					'size'     => (int) $r->len,
					'sizeh'    => size_format( (int) $r->len, 1 ),
					'autoload' => (string) $r->autoload,
				);
			}, (array) $rows ),
		) );
	}

	/**
	 * Every scheduled cron event with its next run and recurrence, for the
	 * System page's detail modal. Times are UTC epochs (cron stores GMT);
	 * the client renders relative times.
	 */
	public static function cron_detail() {
		$schedules = wp_get_schedules();
		$items     = array();
		foreach ( (array) _get_cron_array() as $ts => $hooks ) {
			if ( ! is_numeric( $ts ) ) {
				continue; // the 'version' key
			}
			foreach ( (array) $hooks as $hook => $entries ) {
				foreach ( (array) $entries as $entry ) {
					$schedule = isset( $entry['schedule'] ) ? (string) $entry['schedule'] : '';
					$items[]  = array(
						'hook'       => (string) $hook,
						'next'       => (int) $ts,
						'overdue'    => $ts < time() - 5 * MINUTE_IN_SECONDS,
						'recurrence' => $schedule
							? ( isset( $schedules[ $schedule ]['display'] ) ? (string) $schedules[ $schedule ]['display'] : $schedule )
							: 'One-off',
						'args'       => isset( $entry['args'] ) ? count( (array) $entry['args'] ) : 0,
					);
				}
			}
		}
		return rest_ensure_response( array(
			'now'      => time(),
			'disabled' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
			'items'    => $items, // already time-ordered (cron array is)
		) );
	}

	/**
	 * Total users without count_users()' per-role breakdown — a single
	 * COUNT(*) instead of the meta JOIN, cheap even on huge user tables.
	 */
	private static function user_count() {
		global $wpdb;
		// wp_users holds the whole network. A site's people are the accounts
		// carrying its capabilities key, which is still one cheap COUNT.
		if ( is_multisite() ) {
			return (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key = %s",
				$wpdb->get_blog_prefix( get_current_blog_id() ) . 'capabilities'
			) );
		}
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" );
	}

	/**
	 * A title as plain text: get_the_title() returns stored entities
	 * (&#8217; etc.) which read as raw code in the activity feed — decode
	 * them, and give untitled drafts a label instead of empty quotes.
	 * The client re-escapes on render.
	 */
	private static function plain_title( $post ) {
		$t = html_entity_decode( wp_strip_all_tags( get_the_title( $post ) ), ENT_QUOTES, 'UTF-8' );
		return '' === trim( $t ) ? __( '(no title)', 'minn-admin' ) : $t;
	}

	/**
	 * May this caller see that a comment exists on this post?
	 *
	 * Core asks exactly this before printing a row in its recent-comments
	 * dashboard widget (wp-admin/includes/dashboard.php), and the reason is
	 * that a comment row carries the POST'S TITLE and the commenter's name.
	 * A comment query is not scoped by post status, so without this a feed
	 * hands anyone who can reach it the titles of private, draft, pending and
	 * trashed posts that happen to carry a comment.
	 *
	 * Being able to edit the post is enough on its own; otherwise the post
	 * must be readable AND not password-walled.
	 *
	 * @param int $post_id Post the comment belongs to.
	 * @return bool
	 */
	private static function comment_row_visible( $post_id ) {
		$post_id = (int) $post_id;
		if ( current_user_can( 'edit_post', $post_id ) ) {
			return true;
		}
		return ! post_password_required( $post_id ) && current_user_can( 'read_post', $post_id );
	}

	/**
	 * The active debug log path: a string WP_DEBUG_LOG wins, else PHP's
	 * error_log if it points at a real file, else the WordPress default.
	 */
	private static function debug_log_path() {
		return Minn_Admin_Logs::debug_log_path();
	}

	/**
	 * Whether a live post carries unsaved edits: an autosave revision with a
	 * modified stamp newer than the post's own. Only live statuses qualify —
	 * drafts and pending autosave in place, so they never diverge this way.
	 */
	public static function post_modified_unsaved( $item ) {
		$id = isset( $item['id'] ) ? (int) $item['id'] : 0;
		// context=edit on a COLLECTION is authorised against the post type's
		// blanket edit_posts, so the field still has to ask about THIS post.
		// Without it a contributor reads the editorial state of every published
		// post on the site.
		if ( ! $id || ! current_user_can( 'edit_post', $id ) ) {
			return false;
		}
		$post = get_post( $id );
		if ( ! $post || ! in_array( $post->post_status, array( 'publish', 'future', 'private' ), true ) ) {
			return false;
		}
		global $wpdb;
		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'revision' AND post_name LIKE %s AND post_modified_gmt > %s LIMIT 1",
				$post->ID,
				$wpdb->esc_like( $post->ID . '-autosave' ) . '%',
				$post->post_modified_gmt
			)
		);
	}

	/**
	 * The minn_lock list field: the other user holding a live edit lock on
	 * this post, or null. Runs core's own wp_check_post_lock (150s window,
	 * returns false for the requesting user's own lock). The list query's
	 * meta cache already holds _edit_lock, so this is cache reads plus one
	 * get_userdata on the rare locked row.
	 *
	 * @param array $item Prepared REST item.
	 * @return array|null
	 */
	public static function post_lock_holder( $item ) {
		$id = isset( $item['id'] ) ? (int) $item['id'] : 0;
		// Who is editing a post is only the business of someone who may edit
		// it; see post_modified_unsaved() for why context alone is not enough.
		if ( ! $id || ! current_user_can( 'edit_post', $id ) ) {
			return null;
		}
		require_once ABSPATH . 'wp-admin/includes/post.php';
		$other = wp_check_post_lock( $id );
		if ( ! $other ) {
			return null;
		}
		$user = get_userdata( $other );
		return array(
			'user' => (int) $other,
			'name' => $user ? $user->display_name : __( 'Someone', 'minn-admin' ),
		);
	}

	/**
	 * Collection filter for ?minn_modified=1 — live posts with a newer
	 * autosave, via an EXISTS on the revisions (post_parent is indexed).
	 */
	public static function posts_where_modified( $where, $query ) {
		if ( ! $query->get( 'minn_modified' ) ) {
			return $where;
		}
		global $wpdb;
		$where .= " AND {$wpdb->posts}.post_status IN ('publish','future','private')"
			. " AND EXISTS (SELECT 1 FROM {$wpdb->posts} r"
			. " WHERE r.post_parent = {$wpdb->posts}.ID"
			. " AND r.post_type = 'revision'"
			. " AND r.post_name LIKE CONCAT({$wpdb->posts}.ID, '-autosave%')"
			. " AND r.post_modified_gmt > {$wpdb->posts}.post_modified_gmt)";
		return $where;
	}

	/**
	 * Return the tail of the debug log (last 256 KB, partial first line
	 * dropped) plus metadata — never the whole thing, which can be enormous.
	 */
	public static function read_debug_log( WP_REST_Request $request ) {
		$path    = self::debug_log_path();
		$payload = Minn_Admin_Logs::tail_file( $path );
		if ( ! empty( $payload['exists'] ) && Minn_Admin_Logs::site_owned( $path ) ) {
			$payload['writable'] = wp_is_writable( $path );
		}
		return rest_ensure_response( $payload );
	}

	/** Empty the debug log (truncate to zero). */
	public static function clear_debug_log() {
		$path = self::debug_log_path();
		// Same refusal the registry route makes: WP_DEBUG_LOG can point outside
		// the install, at a host-level log other sites on the box write to, and
		// truncating that is not ours to do. The guarded route already refuses
		// it; this alias used to destroy the file.
		if ( class_exists( 'Minn_Admin_Logs' ) && ! Minn_Admin_Logs::site_owned( $path ) ) {
			return new WP_Error(
				'not_clearable',
				__( 'That log lives outside this site, so Minn will not clear it.', 'minn-admin' ),
				array( 'status' => 400 )
			);
		}
		if ( ! file_exists( $path ) ) {
			return rest_ensure_response( array( 'cleared' => true ) );
		}
		if ( ! wp_is_writable( $path ) ) {
			return new WP_Error( 'not_writable', __( 'The debug log is not writable.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		$fh = @fopen( $path, 'w' );
		if ( ! $fh ) {
			return new WP_Error( 'clear_failed', __( 'Could not clear the debug log.', 'minn-admin' ), array( 'status' => 500 ) );
		}
		fclose( $fh );
		return rest_ensure_response( array( 'cleared' => true ) );
	}

	/**
	 * Render raw block markup server-side (do_blocks) — powers island previews
	 * in the editor and the block inspector's post-edit refresh. This runs the
	 * same render callbacks the front end runs on every page view; the cap gate
	 * (edit_posts) matches the editor itself.
	 */
	/**
	 * Whether a request comes from a signed-in browser session: not an
	 * Application Password, and over HTTP a valid wp_rest nonce (core checks
	 * the nonce only for cookie sign-ins, so any other authentication arrives
	 * without one). For writes a vendor keeps off its REST API until the site
	 * owner allows it, because a leaked credential could make them.
	 *
	 * A dispatch inside PHP that is not serving a REST request (WP-CLI, a
	 * cron job) is already code running on the server and has no nonce to
	 * show, so it passes; one made while serving a REST request does not.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return bool
	 */
	public static function browser_session( WP_REST_Request $request ) {
		if ( function_exists( 'rest_get_authenticated_app_password' ) && rest_get_authenticated_app_password() ) {
			return false;
		}
		if ( ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return true;
		}
		$nonce = (string) $request->get_header( 'X-WP-Nonce' );
		if ( '' === $nonce && is_string( $request->get_param( '_wpnonce' ) ) ) {
			$nonce = $request->get_param( '_wpnonce' );
		}
		return '' !== $nonce && false !== wp_verify_nonce( $nonce, 'wp_rest' );
	}

	/**
	 * Hand a block's owner the images a writer picked, take back its markup.
	 *
	 * Attachments are resolved HERE rather than trusted from the browser: the
	 * callable gets real dimensions and URLs, which is what a layout needs,
	 * and a caller cannot describe an image that isn't in the library.
	 */
	public static function rebuild_image_block( $req ) {
		$name   = (string) $req->get_param( 'block' );
		$blocks = Minn_Admin::image_blocks();
		if ( ! isset( $blocks[ $name ] ) ) {
			return new WP_Error( 'minn_unknown_image_block', __( 'That block does not offer image editing here.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		$images = array();
		foreach ( (array) $req->get_param( 'ids' ) as $id ) {
			// The shared attachment gate every mapper that takes a picture
			// asks (upload_files, and read_post on the file); a refused id
			// refuses the set, as the ACF and JetEngine galleries do.
			$id = minn_admin_attachment_in( (int) $id );
			if ( ! is_int( $id ) ) {
				return new WP_Error( 'minn_image_refused', __( 'One of those images cannot be used here.', 'minn-admin' ), array( 'status' => 403 ) );
			}
			$meta = wp_get_attachment_metadata( $id );
			$full = wp_get_attachment_image_src( $id, 'full' );
			$images[] = array(
				'id'     => $id,
				'url'    => $full ? $full[0] : wp_get_attachment_url( $id ),
				'width'  => $full ? (int) $full[1] : (int) ( isset( $meta['width'] ) ? $meta['width'] : 0 ),
				'height' => $full ? (int) $full[2] : (int) ( isset( $meta['height'] ) ? $meta['height'] : 0 ),
				'alt'    => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
				'link'   => (string) get_attachment_link( $id ),
			);
		}
		if ( ! $images ) {
			return new WP_Error( 'minn_no_images', __( 'Pick at least one image.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		$markup = null;
		try {
			$markup = call_user_func( $blocks[ $name ]['rebuild'], $images, (string) $req->get_param( 'raw' ) );
		} catch ( Throwable $e ) {
			// The rebuild is another plugin's code, and any author can reach
			// it: its exception text can carry server paths or a query.
			$markup = null;
		}
		if ( ! is_string( $markup ) || '' === trim( $markup ) ) {
			return new WP_Error( 'minn_image_block_failed', __( 'That block could not be rebuilt for those images.', 'minn-admin' ), array( 'status' => 500 ) );
		}
		return array( 'markup' => $markup );
	}

	/**
	 * Shortcode tags plus author-described hints for the editor's token picker.
	 *
	 * Filter minn_admin_shortcode_hints: array( tag => array(
	 *   'label'  => 'Business fact',
	 *   'fields' => array( array( 'name' => 'key', 'label' => 'Fact',
	 *     'options' => array( array( value, label, current output ), … ) ) ),
	 * ) ). Only registered tags are kept, and option values lose the quote and
	 * bracket characters that would end the attribute or the shortcode.
	 *
	 * @return WP_REST_Response
	 */
	public static function shortcode_hints() {
		global $shortcode_tags;
		$tags  = array_values( array_map( 'strval', array_keys( (array) $shortcode_tags ) ) );
		$hints = array();
		foreach ( (array) apply_filters( 'minn_admin_shortcode_hints', array() ) as $tag => $hint ) {
			$tag = (string) $tag;
			if ( ! is_array( $hint ) || ! preg_match( '/^[\w-]+$/', $tag ) || ! shortcode_exists( $tag ) ) {
				continue;
			}
			$fields = array();
			foreach ( array_slice( (array) ( $hint['fields'] ?? array() ), 0, 5 ) as $field ) {
				if ( ! is_array( $field ) || empty( $field['name'] ) || ! preg_match( '/^[\w-]+$/', (string) $field['name'] ) ) {
					continue;
				}
				$options = array();
				foreach ( array_slice( (array) ( $field['options'] ?? array() ), 0, 200 ) as $option ) {
					$option = array_values( (array) $option );
					if ( ! isset( $option[0] ) || ! is_scalar( $option[0] ) ) {
						continue;
					}
					$value     = str_replace( array( '"', '[', ']' ), '', (string) $option[0] );
					$options[] = array(
						$value,
						isset( $option[1] ) && is_scalar( $option[1] ) ? (string) $option[1] : $value,
						isset( $option[2] ) && is_scalar( $option[2] ) ? (string) $option[2] : '',
					);
				}
				$fields[] = array(
					'name'    => (string) $field['name'],
					'label'   => isset( $field['label'] ) && is_scalar( $field['label'] ) ? (string) $field['label'] : (string) $field['name'],
					'options' => $options,
				);
			}
			$hints[ $tag ] = array(
				'label'  => isset( $hint['label'] ) && is_scalar( $hint['label'] ) ? (string) $hint['label'] : $tag,
				'fields' => $fields,
			);
		}
		return rest_ensure_response( array( 'tags' => $tags, 'hints' => (object) $hints ) );
	}

	/**
	 * A string with its JSON \uXXXX escapes decoded, so a marker spelled
	 * \u006b\u0062… in a block attribute's JSON is matched too. Invalid or
	 * lone escapes are left as written.
	 *
	 * @param string $s Raw markup.
	 * @return string
	 */
	private static function decode_unicode_escapes( $s ) {
		if ( false === strpos( $s, '\\u' ) ) {
			return $s;
		}
		return (string) preg_replace_callback(
			'/\\\\u([0-9a-fA-F]{4})/',
			static function ( $m ) {
				$cp = hexdec( $m[1] );
				return function_exists( 'mb_chr' ) ? (string) mb_chr( $cp, 'UTF-8' ) : (string) chr( $cp & 0xFF );
			},
			$s
		);
	}

	/**
	 * The directory roots whose code the island preview trusts to resolve
	 * block content: WordPress core, wp-admin and Minn itself (wherever each
	 * lives, raw and resolved, since a plugin folder may be a symlink and
	 * Minn Engine keeps core elsewhere). Everything else — a plugin, a theme,
	 * an mu-plugin, a dropin — is a vendor whose render-time resolver reads
	 * data on the current object with no read check.
	 *
	 * @return string[][]
	 */
	private static function trusted_render_roots() {
		static $roots = null;
		if ( null !== $roots ) {
			return $roots;
		}
		$roots = array();
		foreach ( array( ABSPATH . WPINC, ABSPATH . 'wp-admin', dirname( __DIR__ ) ) as $dir ) {
			foreach ( array( untrailingslashit( wp_normalize_path( (string) $dir ) ), (string) realpath( (string) $dir ) ) as $root ) {
				$root = untrailingslashit( wp_normalize_path( (string) $root ) );
				if ( '' !== $root ) {
					$roots[ $root ] = $root;
				}
			}
		}
		$roots = array_values( $roots );
		return $roots;
	}

	/**
	 * Whether a hooked callback's code is WordPress core's, wp-admin's or
	 * Minn's own. A PHP-internal callback is core. Anything that cannot be
	 * reflected to a file under a trusted root is treated as untrusted, so an
	 * unreadable or anonymous resolver fails closed (its block previews with
	 * that resolver parked). Decisions are memoized per callback.
	 *
	 * @param callable|string|array $fn A hook callback.
	 * @return bool
	 */
	private static function render_callback_trusted( $fn ) {
		static $memo = array();
		$key = null;
		if ( is_string( $fn ) ) {
			$key = 's:' . $fn;
		} elseif ( is_array( $fn ) && isset( $fn[1] ) ) {
			$key = 'a:' . ( is_object( $fn[0] ) ? get_class( $fn[0] ) . '#' . spl_object_id( $fn[0] ) : (string) $fn[0] ) . '::' . (string) $fn[1];
		} elseif ( is_object( $fn ) ) {
			$key = 'o:' . spl_object_id( $fn );
		}
		if ( null !== $key && isset( $memo[ $key ] ) ) {
			return $memo[ $key ];
		}
		$trusted = false;
		try {
			if ( is_array( $fn ) && isset( $fn[0], $fn[1] ) ) {
				$ref = new ReflectionMethod( $fn[0], (string) $fn[1] );
			} elseif ( is_string( $fn ) && false !== strpos( $fn, '::' ) ) {
				$ref = new ReflectionMethod( ...explode( '::', $fn, 2 ) );
			} elseif ( $fn instanceof Closure || is_string( $fn ) ) {
				$ref = new ReflectionFunction( $fn );
			} elseif ( is_object( $fn ) && method_exists( $fn, '__invoke' ) ) {
				$ref = new ReflectionMethod( $fn, '__invoke' );
			} else {
				$ref = null;
			}
			if ( $ref && $ref->isInternal() ) {
				$trusted = true;
			} elseif ( $ref ) {
				$file = (string) $ref->getFileName();
				// eval()'d code reflects as "<host>(NN) : eval()'d code".
				// A render hook never reaches a real minn-admin/v1 request
				// from eval()'d code (a REST request runs no eval'd render
				// hook), so the only such callback is one a suite registers
				// while it drives this route in-process from `wp eval-file`:
				// the operator's own code, trusted like Minn. A plugin that
				// eval()s a render hook keeps its own file as the host, which
				// the root check below still judges. Only under WP-CLI: on a
				// web request a phar or a path that merely says wp-cli is no
				// operator.
				if ( preg_match( "#^(.*)\(\d+\) : eval\(\)'d code$#", $file, $m ) ) {
					$host = $m[1];
					if ( defined( 'WP_CLI' ) && WP_CLI && ( 0 === strpos( $host, 'phar://' ) || false !== strpos( $host, '/wp-cli/' ) || false !== strpos( $host, '/wp-cli-bundle/' ) ) ) {
						$trusted = true;
					} else {
						$file = $host;
					}
				}
				if ( ! $trusted ) {
					$real  = realpath( $file );
					$paths = array_unique( array_filter( array( wp_normalize_path( $file ), false === $real ? '' : wp_normalize_path( $real ) ) ) );
					foreach ( $paths as $path ) {
						foreach ( self::trusted_render_roots() as $root ) {
							if ( 0 === strpos( $path, $root . '/' ) ) {
								$trusted = true;
								break 2;
							}
						}
					}
				}
			}
		} catch ( \Throwable $e ) {
			$trusted = false;
		}
		if ( null !== $key ) {
			$memo[ $key ] = $trusted;
		}
		return $trusted;
	}

	/**
	 * Take off every block-render hook callback that is not core's,
	 * wp-admin's or Minn's own, and say which came off ([ hook, callback,
	 * priority, accepted args ] each). The hooks are the ones a vendor
	 * resolves dynamic content on — render_block, render_block_{name},
	 * pre_render_block and render_block_data (and render_block_context, which
	 * steers inner blocks) — and a vendor's filter runs on EVERY block,
	 * including a core block carrying its markup in an attribute, so a marker
	 * on the block itself cannot be relied on. Called again after each block
	 * so a resolver a vendor re-arms mid-render (Otter's excerpt reader does)
	 * is caught and that block blanked.
	 *
	 * @return array[]
	 */
	private static function park_untrusted_render_hooks() {
		global $wp_filter;
		$parked = array();
		foreach ( (array) $wp_filter as $hook => $obj ) {
			$hook = (string) $hook;
			if ( ! $obj instanceof WP_Hook ) {
				continue;
			}
			if ( 'render_block' !== $hook && 'pre_render_block' !== $hook && 0 !== strpos( $hook, 'render_block_' ) ) {
				continue;
			}
			foreach ( $obj->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $cb ) {
					if ( ! self::render_callback_trusted( $cb['function'] ) ) {
						$parked[] = array( $hook, $cb['function'], $priority, (int) $cb['accepted_args'] );
					}
				}
			}
		}
		foreach ( $parked as $p ) {
			remove_filter( $p[0], $p[1], $p[2] );
		}
		return $parked;
	}

	/**
	 * Take every one of Otter's dynamic-content resolvers off the hooks they
	 * run on, and say which came off: [ hook, callback, priority, accepted
	 * args ] each. A resolver is any callback of an Otter (ThemeIsle) class
	 * named Dynamic, so one a later Otter adds comes off too.
	 *
	 * @return array[]
	 */
	private static function park_otter_resolvers() {
		global $wp_filter;
		$parked = array();
		foreach ( array( 'render_block', 'otter_apply_dynamic_image' ) as $hook ) {
			if ( ! isset( $wp_filter[ $hook ] ) || ! $wp_filter[ $hook ] instanceof WP_Hook ) {
				continue;
			}
			foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $cb ) {
					$fn    = $cb['function'];
					$owner = is_array( $fn ) && isset( $fn[0] ) ? $fn[0] : ( is_string( $fn ) && false !== strpos( $fn, '::' ) ? strstr( $fn, '::', true ) : null );
					$class = is_object( $owner ) ? get_class( $owner ) : ( is_string( $owner ) ? ltrim( $owner, '\\' ) : '' );
					if ( 0 === stripos( $class, 'ThemeIsle\\' ) && false !== stripos( $class, 'Dynamic' ) ) {
						$parked[] = array( $hook, $fn, $priority, (int) $cb['accepted_args'] );
					}
				}
			}
		}
		foreach ( $parked as $p ) {
			remove_filter( $p[0], $p[1], $p[2] );
		}
		return $parked;
	}

	/**
	 * Whether block markup carries anything Otter's dynamic content reads:
	 * its <o-dynamic> and <o-dynamic-link> elements, {otterDynamic?…} magic
	 * tags, #otterDynamicLink targets and otter/v1/dynamic image sources.
	 * Each is looked for as written, with entities and percent-escapes
	 * decoded, and in every block attribute as parsed (a block comment's
	 * JSON may spell one with \u escapes). Any letter case counts.
	 *
	 * @param string $raw Block markup.
	 * @return bool
	 */
	private static function otter_marked( $raw ) {
		$hay  = array( $raw );
		$walk = function ( $blocks ) use ( &$walk, &$hay ) {
			foreach ( (array) $blocks as $b ) {
				if ( ! empty( $b['attrs'] ) ) {
					$hay[] = (string) wp_json_encode( $b['attrs'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
				}
				if ( ! empty( $b['innerBlocks'] ) ) {
					$walk( $b['innerBlocks'] );
				}
			}
		};
		$walk( parse_blocks( $raw ) );
		foreach ( $hay as $h ) {
			foreach ( array( $h, html_entity_decode( $h, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), rawurldecode( $h ), self::decode_unicode_escapes( $h ) ) as $s ) {
				if ( preg_match( '#<\s*o-dynamic|otterdynamic|otter\\\\?/v1\\\\?/dynamic#i', $s ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Whether block markup carries a vendor's dynamic content, as $spec
	 * names it: a block whose name starts with one of `prefixes` (other than
	 * the `except` names) or is one of `names`, a block attribute key in
	 * `attrs`, at any depth of inner blocks, or the `markup` pattern in the
	 * markup as written, with entities and percent-escapes decoded. Attribute
	 * keys are matched exactly, as the vendors read them from the parsed
	 * block (parse_blocks has undone any \u escape).
	 *
	 * @param string $raw  Block markup.
	 * @param array  $spec { prefixes, except, names, attrs, markup }.
	 * @return bool
	 */
	private static function vendor_dynamic_marked( $raw, array $spec ) {
		$walk = function ( $blocks ) use ( &$walk, $spec ) {
			foreach ( (array) $blocks as $b ) {
				$name = strtolower( (string) ( $b['blockName'] ?? '' ) );
				if ( in_array( $name, (array) ( $spec['names'] ?? array() ), true ) ) {
					return true;
				}
				foreach ( (array) ( $spec['prefixes'] ?? array() ) as $prefix ) {
					if ( 0 === strpos( $name, $prefix ) && ! in_array( $name, (array) ( $spec['except'] ?? array() ), true ) ) {
						return true;
					}
				}
				if ( is_array( $b['attrs'] ?? null ) && array_intersect_key( $b['attrs'], array_flip( (array) ( $spec['attrs'] ?? array() ) ) ) ) {
					return true;
				}
				if ( ! empty( $b['innerBlocks'] ) && $walk( $b['innerBlocks'] ) ) {
					return true;
				}
			}
			return false;
		};
		if ( $walk( parse_blocks( $raw ) ) ) {
			return true;
		}
		if ( ! empty( $spec['markup'] ) ) {
			foreach ( array( $raw, html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), rawurldecode( $raw ), self::decode_unicode_escapes( $raw ) ) as $s ) {
				if ( preg_match( $spec['markup'], $s ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Embed lookups one render may start. A lookup is an outbound fetch (and
	 * a discovery fetch when no provider matches); an answer already cached
	 * costs nothing and is not counted, so a post's embeds fill in over its
	 * next loads however many it holds.
	 */
	const PREVIEW_EMBED_LOOKUPS = 10;

	/**
	 * Island previews show an embed block as the front end will: its own
	 * URL, alone in the block's wrapper, turned into the provider's player.
	 *
	 * Only a core embed block's wrapper is resolved, never other URLs in the
	 * markup: WP_Embed::autoembed() over a whole block embedded every URL
	 * standing alone on a line, as many as the caller wrote. And never
	 * through WP_Embed's no-post cache, which keeps every answer, a failure
	 * included, as a published oembed_cache post that nothing removes. With
	 * a post the caller may edit whose saved content holds the URL, the
	 * answer is cached in that post's meta, where the front end caches the
	 * same embed; otherwise (an unsaved URL, or no post), in an expiring
	 * transient, as core's oEmbed proxy does for the block editor.
	 *
	 * @param string $raw     The block markup the caller sent.
	 * @param string $html    Its render.
	 * @param int    $post_id A post the caller may edit, or 0.
	 * @param int    $budget  Lookups left for this request (counted down).
	 * @param array  $seen    URL => answer, for this request.
	 * @param array  $frames  Filled with the exact src of each frame a core
	 *                        oEmbed provider answered with.
	 * @return string
	 */
	private static function preview_embeds( $raw, $html, $post_id, &$budget, array &$seen, array &$frames = array() ) {
		foreach ( self::embed_wrappers( $raw ) as $wrapper => $url ) {
			if ( false === strpos( $html, $wrapper ) ) {
				continue;
			}
			$embed = self::preview_embed( $url, $post_id, $budget, $seen );
			if ( is_string( $embed ) && '' !== $embed ) {
				$html = str_replace( $wrapper, str_replace( $url, $embed, $wrapper ), $html );
				foreach ( self::vouched_embed_frames( $url, $embed ) as $src ) {
					$frames[ $src ] = true;
				}
			}
		}
		return $html;
	}

	/**
	 * Each core embed block's wrapper in block markup, wrapper => its URL.
	 *
	 * @param string $raw Block markup.
	 * @return array
	 */
	private static function embed_wrappers( $raw ) {
		$wrappers = array();
		$walk     = static function ( $blocks ) use ( &$walk, &$wrappers ) {
			foreach ( (array) $blocks as $block ) {
				$name = (string) ( $block['blockName'] ?? '' );
				// core-embed/* is the block's name before WordPress 5.6, still
				// in older posts and still embedded by the front end.
				if ( ( 'core/embed' === $name || 0 === strpos( $name, 'core-embed/' ) )
					&& preg_match( '#<div class="wp-block-embed__wrapper">\s*(https?://[^\s<>"]+)\s*</div>#i', (string) ( $block['innerHTML'] ?? '' ), $m ) ) {
					$wrappers[ $m[0] ] = $m[1];
				}
				if ( ! empty( $block['innerBlocks'] ) ) {
					$walk( $block['innerBlocks'] );
				}
			}
		};
		$walk( parse_blocks( (string) $raw ) );
		return $wrappers;
	}

	/**
	 * The exact src of each frame in an embed's answer, when the URL belongs
	 * to one of core's own oEmbed providers (no discovery, nothing a plugin
	 * added through oembed_providers or wp_oembed_add_provider) and no embed
	 * handler answered it. The editor keeps every content frame in an
	 * opaque-origin sandbox; a provider's own player needs its origin to
	 * run, and these are the only frames given it back, matched by exact
	 * src inside the preview this render fills and never in a caption. The
	 * site's own origin is never named.
	 *
	 * @param string $url   The URL as the block holds it.
	 * @param string $embed Its embed HTML.
	 * @return string[]
	 */
	private static function vouched_embed_frames( $url, $embed ) {
		if ( false === stripos( $embed, '<iframe' ) ) {
			return array();
		}
		$clean = str_replace( '&amp;', '&', $url );
		if ( isset( $GLOBALS['wp_embed'] ) && false !== $GLOBALS['wp_embed']->get_embed_handler_html( array(), $clean ) ) {
			return array();
		}
		$core     = self::core_oembed();
		$provider = $core ? $core->get_provider( $clean, array( 'discover' => false ) ) : false;
		// The answer came from the live object: a provider a plugin put ahead
		// of core's, or core's removed (so discovery answered), is not core's.
		if ( false === $provider || _wp_oembed_get_object()->get_provider( $clean, array( 'discover' => false ) ) !== $provider ) {
			return array();
		}
		$home   = wp_parse_url( home_url() );
		$own    = strtolower( (string) ( $home['host'] ?? '' ) );
		$frames = array();
		if ( preg_match_all( '#<iframe\b[^>]*?\ssrc\s*=\s*(["\'])(.*?)\1#is', $embed, $m ) ) {
			foreach ( $m[2] as $src ) {
				$src   = html_entity_decode( $src, ENT_QUOTES );
				$parts = wp_parse_url( $src );
				if ( ! is_array( $parts ) || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) || empty( $parts['host'] ) ) {
					continue;
				}
				$host = strtolower( $parts['host'] );
				if ( $host === $own || ! preg_match( '/^[a-z0-9.-]+$/', $host ) ) {
					continue;
				}
				$frames[] = $src;
			}
		}
		return array_values( array_unique( $frames ) );
	}

	/**
	 * A WP_oEmbed holding core's own provider list only: built with the
	 * oembed_providers filter and the early (wp_oembed_add_provider) list
	 * held aside, both put back at once. Core does not expose its unfiltered
	 * list any other way.
	 *
	 * @return WP_oEmbed|null
	 */
	private static function core_oembed() {
		static $core = null;
		if ( null !== $core ) {
			return $core ? $core : null;
		}
		if ( ! class_exists( 'WP_oEmbed' ) ) {
			require_once ABSPATH . WPINC . '/class-wp-oembed.php';
		}
		global $wp_filter;
		$held_filter = $wp_filter['oembed_providers'] ?? null;
		$held_early  = WP_oEmbed::$early_providers;
		unset( $wp_filter['oembed_providers'] );
		WP_oEmbed::$early_providers = array();
		try {
			$core = new WP_oEmbed();
			// The constructor hooks the instance into oembed_dataparse; this
			// copy only matches URLs and must not filter real answers.
			remove_filter( 'oembed_dataparse', array( $core, '_strip_newlines' ), 10 );
		} catch ( \Throwable $e ) {
			$core = false;
		} finally {
			WP_oEmbed::$early_providers = $held_early;
			if ( null !== $held_filter ) {
				$wp_filter['oembed_providers'] = $held_filter;
			}
		}
		return $core ? $core : null;
	}

	/**
	 * One embed URL as WP_Embed::shortcode() answers it, cached where
	 * preview_embeds() says. False when the lookup budget is spent.
	 *
	 * @param string $url     The URL as the block holds it.
	 * @param int    $post_id A post the caller may edit, or 0.
	 * @param int    $budget  Lookups left for this request.
	 * @param array  $seen    URL => answer, for this request.
	 * @return string|false
	 */
	private static function preview_embed( $url, $post_id, &$budget, array &$seen ) {
		if ( array_key_exists( $url, $seen ) ) {
			return $seen[ $url ];
		}
		$wp_embed = $GLOBALS['wp_embed'];
		// The same keys WP_Embed::shortcode() reads (kses writes & as &amp;).
		$clean = str_replace( '&amp;', '&', $url );
		$attr  = wp_parse_args( array(), wp_embed_defaults( $url ) );
		// A registered handler (core's audio and video, a plugin's own)
		// answers from the URL alone, as it does first in shortcode().
		$handled = $wp_embed->get_embed_handler_html( array(), $clean );
		if ( false !== $handled ) {
			$seen[ $url ] = $handled;
			return $handled;
		}
		$suffix = md5( $clean . serialize( $attr ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- WP_Embed's own cache key.
		// Only an embed block URL the post already holds is cached in its
		// meta, where the front end reads it; one only typed into the editor
		// goes to an expiring transient, so previews can't grow the post's meta.
		if ( $post_id ) {
			// Read once per content, not once per embed.
			static $saved = array( '', array() );
			$content = (string) get_post_field( 'post_content', $post_id, 'raw' );
			$key     = $post_id . ':' . md5( $content );
			if ( $saved[0] !== $key ) {
				$saved = array( $key, array_flip( self::embed_wrappers( $content ) ) );
			}
			if ( ! isset( $saved[1][ $url ] ) ) {
				$post_id = 0;
			}
		}
		if ( $post_id ) {
			if ( '' === get_post_meta( $post_id, '_oembed_' . $suffix, true ) ) {
				if ( $budget < 1 ) {
					return false;
				}
				--$budget;
			}
			$held              = $wp_embed->post_ID;
			$wp_embed->post_ID = $post_id;
			try {
				$seen[ $url ] = $wp_embed->shortcode( array(), $url );
			} finally {
				$wp_embed->post_ID = $held;
			}
			return $seen[ $url ];
		}
		$key    = 'minn_embed_' . $suffix;
		$cached = get_transient( $key );
		if ( false === $cached ) {
			if ( $budget < 1 ) {
				return false;
			}
			--$budget;
			/** This filter is documented in wp-includes/class-wp-embed.php */
			$fetched = wp_oembed_get( $clean, array_merge( $attr, array( 'discover' => apply_filters( 'embed_oembed_discover', true ) ) ) );
			$cached  = $fetched ? $fetched : '{{unknown}}';
			// A failure is remembered for an hour, so a retry loop costs
			// nothing and a provider that was down comes back soon.
			/** This filter is documented in wp-includes/class-wp-embed.php */
			$ttl = $fetched ? apply_filters( 'oembed_ttl', DAY_IN_SECONDS, $clean, $attr, 0 ) : HOUR_IN_SECONDS;
			set_transient( $key, $cached, $ttl );
		}
		/** This filter is documented in wp-includes/class-wp-embed.php */
		$seen[ $url ] = ( '{{unknown}}' === $cached ) ? $wp_embed->maybe_make_link( $clean ) : apply_filters( 'embed_oembed_html', $cached, $clean, $attr, 0 );
		return $seen[ $url ];
	}

	/**
	 * do_blocks() for a preview, with the embed lookups core's own renderers
	 * start (cover's video background through wp_oembed_get, autoembed in
	 * synced patterns, patterns and template parts) drawn on the request's
	 * lookup budget like preview_embeds' own. No embed cache is written
	 * meanwhile: with no post, WP_Embed keeps every answer, a failure
	 * included, as a published oembed_cache post that nothing removes, and
	 * inside a Latest Posts or Query loop it keeps it in that post's
	 * _oembed_ meta, where a lookup the spent budget refused would stay as
	 * a failure the front end never retries.
	 *
	 * @param string $raw    Block markup.
	 * @param int    $budget Lookups left for this request (counted down).
	 * @return string
	 */
	private static function do_blocks_budgeted( $raw, &$budget ) {
		$count = static function ( $pre ) use ( &$budget ) {
			if ( null !== $pre ) {
				return $pre; // answered without a fetch (a local embed)
			}
			if ( $budget < 1 ) {
				return false;
			}
			--$budget;
			return null;
		};
		$no_cache_post = static function ( $empty, $postarr ) {
			return ( is_array( $postarr ) && isset( $postarr['post_type'] ) && 'oembed_cache' === $postarr['post_type'] ) ? true : $empty;
		};
		$no_cache_meta = static function ( $check, $object_id, $meta_key ) {
			return ( is_string( $meta_key ) && 0 === strpos( $meta_key, '_oembed_' ) ) ? false : $check;
		};
		add_filter( 'pre_oembed_result', $count, PHP_INT_MAX );
		add_filter( 'wp_insert_post_empty_content', $no_cache_post, PHP_INT_MAX, 2 );
		add_filter( 'update_post_metadata', $no_cache_meta, PHP_INT_MAX, 3 );
		add_filter( 'add_post_metadata', $no_cache_meta, PHP_INT_MAX, 3 );
		try {
			return do_blocks( $raw );
		} finally {
			remove_filter( 'pre_oembed_result', $count, PHP_INT_MAX );
			remove_filter( 'wp_insert_post_empty_content', $no_cache_post, PHP_INT_MAX );
			remove_filter( 'update_post_metadata', $no_cache_meta, PHP_INT_MAX );
			remove_filter( 'add_post_metadata', $no_cache_meta, PHP_INT_MAX );
		}
	}

	public static function render_blocks( WP_REST_Request $request ) {
		$blocks = $request['blocks'];
		if ( ! is_array( $blocks ) ) {
			return new WP_Error( 'invalid_blocks', __( 'Expected an array of block markup strings.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		// The post these islands belong to, when the client knows it — some
		// plugins cache per-post generated CSS the styles filter below can
		// recover (adapters/otter.php).
		$post_id = absint( $request['post'] ?? 0 );
		// The route is gated on edit_posts only, and adapters render against
		// this id (ACF block fields, Otter's cached CSS), so an id the caller
		// can't edit would hand back other people's drafts and private posts.
		// Core's block renderer refuses the same way.
		if ( $post_id && ! current_user_can( 'edit_post', $post_id ) ) {
			$post_id = 0;
		}
		// GenerateBlocks keeps each block's CSS in a `css` attribute and only
		// inlines it after wp_head; this documented filter makes every GB
		// block prepend its own <style> during our render
		// (docs/block-suites.md, CSS models).
		add_filter( 'generateblocks_do_inline_styles', '__return_true' );
		// Adapters that need to register assets *before* do_blocks (Otter
		// front-end style handles only exist after its has_block enqueue
		// path — adapters/otter.php registers them from the submitted
		// markup so the queue-diff below can see them).
		do_action( 'minn_admin_before_render_blocks', $blocks, $post_id );
		// Plugins with lazy CSS loading (Stackable's optimizer, Kadence,
		// GenerateBlocks) only enqueue their stylesheets from inside a
		// render_block filter when one of their blocks actually renders — an
		// editor-styles sweep can never see those. Diff the style queue across
		// the render and hand the newly-enqueued styles to the client, which
		// scopes them into the previews like everything else.
		// A preview is a preview. A Query Loop's settings are a plain object
		// with no schema behind it, so core rounds "how many items" to a whole
		// number and asks the database for exactly that many. This route
		// renders up to a hundred blocks per call for anyone who may write a
		// post, so one request could ask for a hundred half-million-row
		// queries. Hold the previewed loop to a readable page; what gets saved
		// is untouched and the real page still shows the writer's own number.
		$clamp_preview_query = static function ( $parsed ) {
			if ( ! is_array( $parsed ) ) {
				return $parsed;
			}
			// Latest Posts takes -1 as "all" (get_posts numberposts), with
			// full content per item; Latest Comments takes any count. Same
			// readable page as the loop below.
			$counted = array(
				'core/latest-posts'    => 'postsToShow',
				'core/latest-comments' => 'commentsToShow',
			);
			$name = (string) ( $parsed['blockName'] ?? '' );
			if ( isset( $counted[ $name ] ) ) {
				$attr = $counted[ $name ];
				if ( isset( $parsed['attrs'][ $attr ] ) && is_numeric( $parsed['attrs'][ $attr ] ) ) {
					$n                         = (int) $parsed['attrs'][ $attr ];
					$parsed['attrs'][ $attr ] = ( $n < 1 ) ? 20 : min( 20, $n );
				}
				return $parsed;
			}
			if ( 'core/query' !== $name
				|| empty( $parsed['attrs']['query'] ) || ! is_array( $parsed['attrs']['query'] ) ) {
				return $parsed;
			}
			$q = $parsed['attrs']['query'];
			if ( isset( $q['perPage'] ) && is_numeric( $q['perPage'] ) ) {
				$parsed['attrs']['query']['perPage'] = min( 20, max( 1, absint( $q['perPage'] ) ) );
			}
			if ( isset( $q['offset'] ) && is_numeric( $q['offset'] ) ) {
				$parsed['attrs']['query']['offset'] = min( 10000, absint( $q['offset'] ) );
			}
			return $parsed;
		};
		add_filter( 'render_block_data', $clamp_preview_query );
		// And a floor under every post query the render runs, for blocks the
		// clamp above cannot name (a plugin's own posts grid): "all" or a
		// huge page becomes a readable one, for this loop only.
		$cap_preview_posts = static function ( $query ) {
			if ( ! $query instanceof WP_Query ) {
				return;
			}
			// A classic menu's items ride one nopaging query; a preview of the
			// menu needs all of them. And a query that never set a page size
			// takes the site's own default, not this cap.
			if ( in_array( 'nav_menu_item', (array) $query->get( 'post_type' ), true ) ) {
				return;
			}
			$raw = $query->get( 'posts_per_page' );
			$ppp = (int) $raw;
			if ( $query->get( 'nopaging' ) || ( '' !== $raw && null !== $raw && ( $ppp < 1 || $ppp > 50 ) ) ) {
				$query->set( 'nopaging', false );
				$query->set( 'posts_per_page', 20 );
			}
		};
		add_action( 'pre_get_posts', $cap_preview_posts, PHP_INT_MAX );

		// Dynamic content in block markup reads a post by an id the markup
		// names, and the vendors check no read access when they render it:
		// they rely on a save gate and on treating core's block renderer as
		// untrusted for anyone who may not author dynamic data. This route
		// renders unsaved markup the caller wrote, which is that same trust,
		// so for such a caller no vendor dynamic data resolves here.
		// GenerateBlocks answers who may author it (before 2.4, its 2.4
		// default rule stands in); its own stripper empties the tags. Otter
		// has no such rule to ask, and its resolvers take each other off and
		// put each other back while they run, so for this caller a block
		// carrying any of Otter's dynamic markup previews empty, and none of
		// its resolvers stays on for the render.
		$gb_untrusted = false;
		if ( class_exists( 'GenerateBlocks_Dynamic_Content' ) ) {
			$gb_untrusted = class_exists( 'GenerateBlocks_Dynamic_Tag_Security' )
				&& method_exists( 'GenerateBlocks_Dynamic_Tag_Security', 'user_can_author_dynamic_data' )
				? ! GenerateBlocks_Dynamic_Tag_Security::user_can_author_dynamic_data()
				: ! current_user_can( 'unfiltered_html' ) && ! current_user_can( 'manage_options' );
		}
		$otter_untrusted = ! current_user_can( 'unfiltered_html' ) && ! current_user_can( 'manage_options' )
			&& ( defined( 'OTTER_BLOCKS_VERSION' ) || class_exists( '\ThemeIsle\GutenbergBlocks\Plugins\Dynamic_Content' ) );
		$otter_parked = $otter_untrusted ? self::park_otter_resolvers() : array();
		// JetEngine and Kadence Blocks Pro have no such rule either, and check
		// nothing at render: JetEngine's macros read any option or run any
		// shortcode, its blocks read any post or user, and Kadence's dynamic
		// HTML reads options and an author's user meta (it checks only on
		// save, which a preview never does). For the same caller a block
		// carrying their dynamic markup previews empty. Their query and grid
		// blocks ask for published posts only and stay.
		$vendor_marks = array();
		$request_keys = array();
		if ( ! current_user_can( 'unfiltered_html' ) && ! current_user_can( 'manage_options' ) ) {
			if ( function_exists( 'jet_engine' ) ) {
				// Its two layout wrappers show nothing of their own but what
				// jetEngineDynamicData drives.
				$vendor_marks[] = array(
					'prefixes' => array( 'jet-engine/' ),
					'except'   => array( 'jet-engine/container', 'jet-engine/section' ),
					'attrs'    => array( 'jetEngineDynamicData', 'jetDynamicVisibility' ),
				);
				// Its blocks also take the object they show from the request
				// (?listing=, ?post_id=, ?object=), and a published synced
				// pattern can hold one: none of those reach this render.
				$request_keys = array( 'listing', 'post_id', 'object' );
			}
			if ( defined( 'KBP_VERSION' ) ) {
				// Its repeater reads the rows of a repeater field on any post
				// id (or ACF's options) the block names.
				$vendor_marks[] = array(
					'names'  => array( 'kadence/dynamichtml', 'kadence/dynamiclist', 'kadence/repeater', 'kadence/repeatertemplate' ),
					'attrs'  => array( 'kadenceDynamic', 'kadenceConditional' ),
					'markup' => '#kb-inline-dynamic#i',
				);
			}
		}
		// phpcs:disable WordPress.Security.NonceVerification -- set aside, never read.
		$request_held = array( 'get' => array(), 'post' => array(), 'request' => array() );
		foreach ( $request_keys as $key ) {
			if ( array_key_exists( $key, $_GET ) ) {
				$request_held['get'][ $key ] = $_GET[ $key ];
				unset( $_GET[ $key ] );
			}
			if ( array_key_exists( $key, $_POST ) ) {
				$request_held['post'][ $key ] = $_POST[ $key ];
				unset( $_POST[ $key ] );
			}
			if ( array_key_exists( $key, $_REQUEST ) ) {
				$request_held['request'][ $key ] = $_REQUEST[ $key ];
				unset( $_REQUEST[ $key ] );
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification

		// Fail closed for a caller who may not author dynamic data: the
		// marker lists above cannot cover every carrier, because a vendor's
		// render_block filter runs on core blocks too (a shortcode in a
		// Kadence button's link, a dynamic span in a nav-link label) and its
		// shortcodes resolve on any block that calls do_shortcode. So take
		// off every block-render hook that is not core's or Minn's, and empty
		// the shortcode table, for the length of the render. The markers stay
		// a second layer. Vendor block styling may thin out; this is a
		// preview for a writer who could not author the data anyway.
		$untrusted        = ! current_user_can( 'unfiltered_html' ) && ! current_user_can( 'manage_options' );
		$untrusted_parked = $untrusted ? self::park_untrusted_render_hooks() : array();
		global $shortcode_tags;
		$held_shortcodes = $shortcode_tags;
		if ( $untrusted ) {
			$shortcode_tags = array();
		}

		$queue_before = wp_styles()->queue;
		$rendered     = array();
		$embed_budget = self::PREVIEW_EMBED_LOOKUPS;
		$embed_seen   = array();
		// Block index => the exact player frames its embed preview vouches for.
		$embed_frames = array();
		// The resolvers and the preview clamps come back off however the
		// render ends, a block that throws included.
		try {
			foreach ( array_slice( $blocks, 0, 100 ) as $raw ) {
				$raw = (string) $raw;
				if ( $gb_untrusted ) {
					// GenerateBlocks' first blocks (headline, button, image,
					// container) read dynamic data from their attributes, with no
					// tag to strip, and GenerateBlocks blanks them only on core's
					// block renderer. A block its own save gate would flag
					// previews empty here.
					$gb_marked = method_exists( 'GenerateBlocks_Dynamic_Content', 'content_has_dynamic_attribute_markers' )
						? GenerateBlocks_Dynamic_Content::content_has_dynamic_attribute_markers( $raw )
						: false !== stripos( $raw, 'useDynamicData' );
					$gb_strip  = class_exists( 'GenerateBlocks_Dynamic_Tag_Security' )
						&& method_exists( 'GenerateBlocks_Dynamic_Tag_Security', 'replace_dynamic_tags_with_empty' );
					if ( $gb_marked || ( ! $gb_strip && false !== strpos( $raw, '{{' ) ) ) {
						$rendered[] = '';
						continue;
					}
					if ( $gb_strip ) {
						$raw = GenerateBlocks_Dynamic_Tag_Security::replace_dynamic_tags_with_empty( $raw );
					}
				}
				if ( $otter_untrusted && self::otter_marked( $raw ) ) {
					$rendered[] = '';
					continue;
				}
				foreach ( $vendor_marks as $spec ) {
					if ( self::vendor_dynamic_marked( $raw, $spec ) ) {
						$rendered[] = '';
						continue 2;
					}
				}
				$html = self::do_blocks_budgeted( $raw, $embed_budget );
				// A resolver a vendor re-armed while this block rendered (Otter's
				// own excerpt reader does exactly that) may have run on part of
				// it: that block previews empty, and every re-armed resolver
				// comes off again before the next one.
				if ( $otter_untrusted && self::park_otter_resolvers() ) {
					$rendered[] = '';
					continue;
				}
				if ( $untrusted ) {
					$rearmed = (bool) self::park_untrusted_render_hooks();
					// The same for a shortcode a block registered while it
					// rendered: the table is emptied again before the next
					// block can call do_shortcode.
					if ( $shortcode_tags ) {
						$shortcode_tags = array();
						$rearmed        = true;
					}
					if ( $rearmed ) {
						$rendered[] = '';
						continue;
					}
				}
				// Embed blocks keep a bare URL in their saved HTML; the front end
				// converts it via WP_Embed on the_content, so island previews
				// resolve each embed block's own URL (preview_embeds says how).
				if ( isset( $GLOBALS['wp_embed'] ) && false !== strpos( $html, 'wp-block-embed__wrapper' ) ) {
					$vouched = array();
					$html    = self::preview_embeds( $raw, $html, $post_id, $embed_budget, $embed_seen, $vouched );
					if ( $vouched ) {
						$embed_frames[ count( $rendered ) ] = array_keys( $vouched );
					}
				}
				/**
				 * Per-block HTML post-process for island previews. Used by the
				 * Otter adapter to swap JS-only Leaflet maps for an OSM embed.
				 *
				 * @param string $html    Rendered HTML from do_blocks.
				 * @param string $raw     Original block markup string.
				 * @param int    $post_id Post being edited (0 when unknown).
				 */
				$html       = apply_filters( 'minn_admin_rendered_html', $html, $raw, $post_id );
				$rendered[] = $html;
			}
		} finally {
			// Back exactly as they were: whatever came back mid-render is
			// taken off first, so nothing is left on twice.
			if ( $otter_untrusted ) {
				self::park_otter_resolvers();
			}
			if ( $untrusted ) {
				self::park_untrusted_render_hooks();
			}
			$shortcode_tags = $held_shortcodes;
			foreach ( $untrusted_parked as $parked ) {
				add_filter( $parked[0], $parked[1], $parked[2], $parked[3] );
			}
			foreach ( $otter_parked as $parked ) {
				add_filter( $parked[0], $parked[1], $parked[2], $parked[3] );
			}
			remove_filter( 'render_block_data', $clamp_preview_query );
			remove_action( 'pre_get_posts', $cap_preview_posts, PHP_INT_MAX );
			// Whatever an adapter armed for this render comes off here, so a
			// later render in the same process (a batch request, a page) is
			// not run through it.
			do_action( 'minn_admin_after_render_blocks', $blocks, $post_id );
			foreach ( $request_held['get'] as $key => $value ) {
				$_GET[ $key ] = $value;
			}
			foreach ( $request_held['post'] as $key => $value ) {
				$_POST[ $key ] = $value;
			}
			foreach ( $request_held['request'] as $key => $value ) {
				$_REQUEST[ $key ] = $value;
			}
		}
		$out         = array( 'rendered' => $rendered );
		if ( $embed_frames ) {
			// An object keyed by block index, beside rendered.
			$out['embed_frames'] = (object) $embed_frames;
		}
		$new_handles = array_values( array_diff( wp_styles()->queue, $queue_before ) );
		$styles      = $new_handles ? self::collect_style_urls( $new_handles ) : array(
			'urls'   => array(),
			'inline' => '',
		);
		// Core's layout support (gallery columns, group flex/grid, blockGap)
		// generates per-render `wp-container-…` classes whose CSS lands in the
		// style engine's store; a real pageload emits it via
		// wp_enqueue_stored_styles, a REST render never does — so a columns:4
		// gallery previewed at the browser's default wrap (a real corporate
		// page). The store only holds THIS render's rules, so hand them over.
		if ( function_exists( 'wp_style_engine_get_stylesheet_from_context' ) ) {
			$support_css = (string) wp_style_engine_get_stylesheet_from_context( 'block-supports' );
			if ( '' !== trim( $support_css ) ) {
				$styles['inline'] = trim( ( $styles['inline'] ?? '' ) . "\n" . $support_css );
			}
		}
		/**
		 * Preview styles adapters can extend — e.g. per-post generated CSS a
		 * plugin cached in postmeta (Otter/atomic-wind) or CSS carried inside
		 * the submitted markup itself (Essential Blocks' blockMeta).
		 *
		 * @param array $styles  { urls: string[], inline: string }
		 * @param array $blocks  The submitted block markup strings.
		 * @param int   $post_id The post being edited (0 when unknown).
		 */
		$styles = apply_filters( 'minn_admin_render_styles', $styles, $blocks, $post_id );
		if ( ! empty( $styles['urls'] ) || ! empty( $styles['inline'] ) || ! empty( $styles['warm'] ) ) {
			$out['styles'] = $styles;
		}
		return rest_ensure_response( $out );
	}

	/**
	 * Resolve style handles — with their dependency chains, inline
	 * wp_add_inline_style extras, and versioned URLs — into a fetchable
	 * { urls, inline } bundle for the client's preview-scoping pipeline.
	 */
	private static function collect_style_urls( $handles ) {
		$styles = wp_styles();
		$urls   = array();
		$inline = '';
		$done   = array();
		$add    = function ( $handle ) use ( &$add, &$urls, &$inline, &$done, $styles ) {
			if ( isset( $done[ $handle ] ) || empty( $styles->registered[ $handle ] ) ) {
				return;
			}
			$done[ $handle ] = true;
			$dep             = $styles->registered[ $handle ];
			foreach ( (array) $dep->deps as $d ) {
				$add( $d );
			}
			if ( $dep->src ) {
				$src = $dep->src;
				if ( 0 === strpos( $src, '/' ) && 0 !== strpos( $src, '//' ) ) {
					$src = site_url( $src );
				}
				$urls[] = add_query_arg( 'ver', $dep->ver ? $dep->ver : get_bloginfo( 'version' ), $src );
			}
			$after = $styles->get_data( $handle, 'after' );
			if ( $after ) {
				$inline .= implode( "\n", (array) $after ) . "\n";
			}
		};
		foreach ( array_unique( $handles ) as $handle ) {
			$add( $handle );
		}
		return array(
			'urls'   => array_values( array_unique( $urls ) ),
			'inline' => $inline,
		);
	}

	/**
	 * The stylesheets that make blocks look like the front end — what the block
	 * editor loads into its canvas, collected for Minn's island previews: every
	 * registered block's style handles (resolved with their dependencies and
	 * wp_add_inline_style extras), the theme's declared editor styles, and the
	 * theme.json global stylesheet. The client fetches, scopes and injects them.
	 */
	public static function editor_styles() {
		// Many plugins register their block styles only on front-end enqueue
		// hooks (Stackable's ugb-style-css, for one), which never fire during
		// a REST request — the handles below would resolve to nothing and
		// previews render unstyled. Fire the registration hooks defensively:
		// output-buffered (some callbacks echo) and exception-swallowed (a
		// misbehaving enqueue must never break the editor).
		$queue_before = wp_styles()->queue;
		ob_start();
		try {
			do_action( 'wp_enqueue_scripts' );
			do_action( 'enqueue_block_assets' );
		} catch ( \Throwable $e ) {
			// Best effort — whatever registered before the throw still counts.
		}
		ob_end_clean();

		$handles = array( 'wp-block-library', 'wp-block-library-theme' );
		// Styles those hooks ENQUEUED directly (atomic-wind's base CSS et al)
		// never appear as block style_handles — carry them too.
		foreach ( array_diff( wp_styles()->queue, $queue_before ) as $handle ) {
			$handles[] = $handle;
		}
		foreach ( WP_Block_Type_Registry::get_instance()->get_all_registered() as $block_type ) {
			foreach ( (array) $block_type->style_handles as $handle ) {
				$handles[] = $handle;
			}
			if ( isset( $block_type->view_style_handles ) ) {
				foreach ( (array) $block_type->view_style_handles as $handle ) {
					$handles[] = $handle;
				}
			}
		}
		$out = self::collect_style_urls( $handles );

		// The same theme styles the block editor honors (add_editor_style API).
		foreach ( get_editor_stylesheets() as $url ) {
			$out['urls'][] = $url;
		}
		if ( function_exists( 'wp_get_global_stylesheet' ) ) {
			$out['inline'] .= wp_get_global_stylesheet();
		}
		$out['urls'] = array_values( array_unique( $out['urls'] ) );

		return rest_ensure_response( $out );
	}

	/**
	 * Re-poll of the boot keys that go stale when a plugin/theme is toggled
	 * mid-session. Mirrors the corresponding window.MINN fields so the
	 * client can update them without a full page reload (slash menu, block
	 * picker, design libraries).
	 */
	public static function editor_blocks() {
		$raw_block_forms = apply_filters( 'minn_admin_block_forms', array() );
		$block_forms     = Minn_Admin::filter_block_forms( $raw_block_forms );
		return rest_ensure_response(
			array_merge(
				array(
					'insertBlocks'   => Minn_Admin::insertable_blocks( $raw_block_forms ),
					'blockForms'     => $block_forms,
					'designs'        => Minn_Admin::design_sources(),
					'editorCommands' => Minn_Admin::editor_commands(),
				),
				// Commerce nav, comments, Migrate, PDF invoices — all boot
				// snapshots that change when a plugin is toggled. Same re-poll
				// as blocks so the sidebar tracks live without a hard reload.
				Minn_Admin::session_features()
			)
		);
	}

	/**
	 * Live surface list for the current user — same shape as the boot
	 * payload's `surfaces` key. Re-polled after plugin/theme toggles so the
	 * sidebar tracks adapters that appear/disappear.
	 */
	public static function surfaces() {
		return rest_ensure_response( Minn_Admin_Surfaces::for_current_user() );
	}

	/**
	 * Run a surface's one-time setup through the plugin's OWN installer
	 * (the descriptor's `run` callable — vendor code, never a rebuild).
	 * Choices are booleans keyed by the descriptor's declared option ids;
	 * anything undeclared is dropped, absent ids get the declared default.
	 *
	 * @param WP_REST_Request $req { id, choices? }.
	 */
	public static function surface_setup( WP_REST_Request $req ) {
		$id       = sanitize_key( Minn_Admin::path_param( $req ) );
		$surfaces = Minn_Admin_Surfaces::all();
		$surface  = null;
		foreach ( $surfaces as $sid => $s ) {
			if ( sanitize_key( $sid ) === $id ) {
				$surface = $s;
				break;
			}
		}
		if ( ! $surface || empty( $surface['setup'] ) || ! is_array( $surface['setup'] ) ) {
			return new WP_Error( 'no_setup', __( 'That surface has no setup to run.', 'minn-admin' ), array( 'status' => 404 ) );
		}
		// This is the one place a descriptor cap is a real authorization
		// decision rather than nav gating, and the author guide tells adapters
		// with their own access model to declare 'read' here and gate in the
		// route instead. A third of the bundled adapters do. 'read' is not an
		// answer to "may this person run a vendor's installer", so a surface
		// that gives no real capability gets the floor for site configuration,
		// and an adapter that wants a different one says so explicitly.
		$setup = $surface['setup'];
		// Running a vendor's installer (it creates database tables, writes
		// options) is a site-configuration action, so the DEFAULT is
		// manage_options — the surface's own list/read cap is not inherited
		// here (a list surface may sit at edit_posts or read, neither of which
		// answers "may this person install a plugin's storage"). An adapter
		// that genuinely wants a vendor's own setup capability names it
		// explicitly in setup['cap']; the documented 'read' placeholder is
		// never accepted as one.
		$cap = isset( $setup['cap'] ) && is_string( $setup['cap'] ) && '' !== $setup['cap'] && 'read' !== $setup['cap']
			? $setup['cap']
			: 'manage_options';
		if ( ! current_user_can( $cap ) ) {
			// Same answer as an unknown id. Telling the two apart lets anyone
			// who can reach this route enumerate which adapters are registered,
			// and which of them are sitting unconfigured.
			return new WP_Error( 'no_setup', __( 'That surface has no setup to run.', 'minn-admin' ), array( 'status' => 404 ) );
		}
		if ( empty( $setup['run'] ) || ! is_callable( $setup['run'] ) ) {
			return new WP_Error( 'no_setup', __( 'This setup runs on the plugin\'s own screen.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		if ( isset( $setup['needed'] ) && is_callable( $setup['needed'] ) && ! call_user_func( $setup['needed'] ) ) {
			return rest_ensure_response( array( 'ok' => true, 'already' => true ) );
		}
		$sent    = (array) $req->get_param( 'choices' );
		$choices = array();
		foreach ( (array) ( $setup['options'] ?? array() ) as $opt ) {
			if ( ! is_array( $opt ) || empty( $opt['id'] ) ) {
				continue;
			}
			$oid             = sanitize_key( $opt['id'] );
			$choices[ $oid ] = array_key_exists( $oid, $sent )
				? rest_sanitize_boolean( $sent[ $oid ] )
				: ! empty( $opt['default'] );
		}
		try {
			$result = call_user_func( $setup['run'], $choices );
		} catch ( \Throwable $e ) {
			$msg = trim( wp_strip_all_tags( (string) $e->getMessage() ) );
			return new WP_Error( 'setup_failed', '' !== $msg ? $msg : __( 'The plugin reported an error during setup.', 'minn-admin' ), array( 'status' => 500 ) );
		}
		if ( is_wp_error( $result ) ) {
			$result->add_data( array( 'status' => 500 ) );
			return $result;
		}
		return rest_ensure_response( array( 'ok' => true ) );
	}

	/**
	 * Server-registered block patterns, slim: ready-made valid saved markup
	 * from WP_Block_Patterns_Registry (core, the active theme, Otter,
	 * Essential Blocks, anything else that registers locally). Contextual
	 * patterns are excluded — blockTypes-bound ones are query-variation /
	 * template-part fills, templateTypes ones belong to the site editor.
	 * postTypes restrictions ride along for the client to filter against the
	 * post being edited.
	 */
	public static function patterns() {
		$out       = array();
		$hidden_ns = Minn_Admin_Surfaces::hidden_slash_map();
		foreach ( WP_Block_Patterns_Registry::get_instance()->get_all_registered() as $p ) {
			if ( isset( $p['inserter'] ) && false === $p['inserter'] ) {
				continue;
			}
			if ( empty( $p['content'] ) || empty( $p['name'] ) ) {
				continue;
			}
			if ( ! empty( $p['blockTypes'] ) || ! empty( $p['templateTypes'] ) ) {
				continue;
			}
			// Per-user hide (v1.0 gate G2): a hidden slash namespace takes
			// its patterns with it.
			if ( $hidden_ns && isset( $hidden_ns[ strtok( (string) $p['name'], '/' ) ] ) ) {
				continue;
			}
			$item = array(
				'name'  => (string) $p['name'],
				'title' => wp_strip_all_tags( (string) ( $p['title'] ?? $p['name'] ) ),
				'ns'    => strtok( (string) $p['name'], '/' ),
			);
			if ( ! empty( $p['postTypes'] ) ) {
				$item['postTypes'] = array_values( (array) $p['postTypes'] );
			}
			$out[] = $item;
		}
		usort( $out, function ( $a, $b ) {
			return strcasecmp( $a['title'], $b['title'] );
		} );
		return rest_ensure_response( array( 'patterns' => $out ) );
	}

	public static function pattern( WP_REST_Request $request ) {
		$p = WP_Block_Patterns_Registry::get_instance()->get_registered( (string) $request['name'] );
		if ( ! $p || empty( $p['content'] ) || ( isset( $p['inserter'] ) && false === $p['inserter'] ) ) {
			return new WP_Error( 'minn_pattern_not_found', __( 'Pattern not found.', 'minn-admin' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response( array( 'content' => (string) $p['content'] ) );
	}

	/**
	 * Permalink settings — core leaves these out of wp/v2/settings because
	 * changing them needs a rewrite flush, so Minn exposes its own endpoint.
	 */
	private static function permalink_state() {
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		$blog  = self::permalink_blog_prefix();
		$shown = static function ( $value ) use ( $blog ) {
			return '' === $blog ? (string) $value : (string) preg_replace( '|^/?blog|', '', (string) $value );
		};
		return array(
			'structure'     => $shown( get_option( 'permalink_structure' ) ),
			// Where WordPress can't tell the server rewrites URLs, its presets
			// carry /index.php; a custom structure is stored as typed.
			'index_prefix'  => got_url_rewrite() ? '' : '/index.php',
			'category_base' => $shown( get_option( 'category_base' ) ),
			'tag_base'      => $shown( get_option( 'tag_base' ) ),
			'pretty'        => (bool) get_option( 'permalink_structure' ),
			// Where the app lives under the new structure — the client hard-redirects
			// here when saving flips between path routing and ?minn_admin=1.
			'app_url'       => Minn_Admin::app_url(),
		);
	}

	/**
	 * The /blog prefix of the main site of a subdirectory network, which
	 * keeps its posts and archives under /blog so they can't collide with a
	 * site's path, while its stored structure still starts with it. Core
	 * shows that site's structure and bases without it and puts it back on
	 * save (options-permalink.php); '' everywhere else.
	 */
	private static function permalink_blog_prefix() {
		$main = (bool) apply_filters( 'minn_admin_subdirectory_main_site', is_multisite() && ! is_subdomain_install() && is_main_site() );
		return $main && 0 === strpos( (string) get_option( 'permalink_structure' ), '/blog/' ) ? '/blog' : '';
	}

	public static function get_permalinks() {
		return rest_ensure_response( self::permalink_state() );
	}

	public static function save_permalinks( WP_REST_Request $request ) {
		global $wp_rewrite;
		// misc.php supplies got_url_rewrite() + the .htaccess writer that a hard
		// flush uses when it can (file.php for get_home_path underneath it).
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';

		$sent      = (string) $request['structure'];
		$structure = trim( $sent );
		$blog      = self::permalink_blog_prefix();
		$state     = self::permalink_state();
		// The page sends all three fields when any one changed, and each is
		// cleaned on the way in (a leading slash, single slashes, no hash),
		// so only one that differs from what the page showed is written: a
		// new tag base must not rewrite a structure stored without its
		// leading slash, or refuse one stored without a tag.
		$set_structure = $sent !== $state['structure'] && $structure !== $state['structure'];
		$set_category  = $request->has_param( 'category_base' ) && (string) $request['category_base'] !== $state['category_base'];
		$set_tag       = $request->has_param( 'tag_base' ) && (string) $request['tag_base'] !== $state['tag_base'];
		// Nothing changed: the same structure and bases go back unflushed.
		if ( ! $set_structure && ! $set_category && ! $set_tag ) {
			return rest_ensure_response( $state );
		}
		if ( $set_structure && '' !== $structure && ! preg_match( '/%[^\/%]+%/', $structure ) ) {
			return new WP_Error(
				'invalid_structure',
				__( 'A custom structure needs at least one tag, e.g. %postname%.', 'minn-admin' ),
				array( 'status' => 400 )
			);
		}
		if ( $set_structure && '' !== $structure ) {
			// Same normalization as options-permalink.php: no hash, single
			// slashes, a leading slash. Core adds no /index.php to what was
			// typed on a single site; its presets carry it (index_prefix).
			// Where it keeps /blog it puts that back, or /index.php in its
			// place where rewriting is unknown.
			$structure = preg_replace( '#/+#', '/', '/' . str_replace( '#', '', $structure ) );
			if ( '' !== $blog ) {
				$structure = '' !== $state['index_prefix'] ? $state['index_prefix'] . preg_replace( '#^/?index\.php#', '', $structure ) : $blog . $structure;
			}
		}
		if ( $set_structure ) {
			$wp_rewrite->set_permalink_structure( $structure );
		}

		$based = static function ( $base ) use ( $blog ) {
			if ( '' !== $blog && ! empty( $base ) ) {
				$base = $blog . preg_replace( '#/+#', '/', '/' . str_replace( '#', '', $base ) );
			}
			return $base;
		};
		if ( $set_category ) {
			$wp_rewrite->set_category_base( sanitize_option( 'category_base', $based( (string) $request['category_base'] ) ) );
		}
		if ( $set_tag ) {
			$wp_rewrite->set_tag_base( sanitize_option( 'tag_base', $based( (string) $request['tag_base'] ) ) );
		}

		flush_rewrite_rules();

		return rest_ensure_response( self::permalink_state() );
	}

	/**
	 * The Custom CSS state: the active theme's stylesheet (core keeps one
	 * custom_css post per theme) plus the theme name for the UI note.
	 *
	 * `css` is the post as stored, which is what the Customizer edits.
	 * wp_get_custom_css() is the front end's copy: its filter lets a plugin
	 * add rules, and a save of that copy wrote them into the post. `stamp`
	 * is what a save carries back as `base`, so a copy opened before someone
	 * else saved is refused (409) instead of written over their change.
	 */
	private static function custom_css_state() {
		$css = self::stored_custom_css();
		return array(
			'css'   => $css,
			'stamp' => substr( md5( $css ), 0, 12 ),
			'theme' => wp_get_theme()->get( 'Name' ),
		);
	}

	/** The active theme's custom_css post content, '' without one. */
	private static function stored_custom_css() {
		$post = wp_get_custom_css_post();
		return $post ? (string) $post->post_content : '';
	}

	public static function get_custom_css() {
		return rest_ensure_response( self::custom_css_state() );
	}

	public static function save_custom_css( WP_REST_Request $request ) {
		$css    = (string) $request['css'];
		$stored = self::stored_custom_css();
		$base   = (string) $request->get_param( 'base' );
		// A save with no stamp cannot show it saw what is stored now.
		if ( ! hash_equals( substr( md5( $stored ), 0, 12 ), $base ) ) {
			return new WP_Error( 'minn_stale', __( 'The custom CSS was changed somewhere else after you opened it. Copy your edit, reload, and apply it again.', 'minn-admin' ), array( 'status' => 409 ) );
		}
		// The stylesheet as stored goes back unwritten: no revision, and no
		// pass through the update_custom_css_data filter. As served counts as
		// stored: a credential copy in it (a URL carrying a key) is masked.
		if ( Minn_Admin::unchanged( $css, $stored ) ) {
			return rest_ensure_response( self::custom_css_state() );
		}
		$masked = Minn_Admin_Egress::refuse_masks( array( 'css' => $css ), array( 'css' => $stored ) );
		if ( $masked ) {
			return $masked;
		}

		// The Customizer refuses obviously broken CSS rather than blanking the
		// front end with it; mirror its cheap structural checks (balance only —
		// full parsing stays out of scope, exactly like core).
		$balance = array(
			array( '{', '}', __( 'curly brackets', 'minn-admin' ) ),
			array( '(', ')', __( 'parentheses', 'minn-admin' ) ),
			array( '[', ']', __( 'square brackets', 'minn-admin' ) ),
		);
		foreach ( $balance as $pair ) {
			if ( substr_count( $css, $pair[0] ) !== substr_count( $css, $pair[1] ) ) {
				/* translators: %s: the bracket type that is unbalanced (e.g. "curly brackets"). */
				return new WP_Error( 'invalid_css', sprintf( __( 'That CSS has unbalanced %s. Fix it and save again; nothing was changed.', 'minn-admin' ), $pair[2] ), array( 'status' => 400 ) );
			}
		}
		if ( substr_count( $css, '/*' ) !== substr_count( $css, '*/' ) ) {
			return new WP_Error( 'invalid_css', __( 'That CSS has an unclosed comment. Fix it and save again; nothing was changed.', 'minn-admin' ), array( 'status' => 400 ) );
		}

		$result = wp_update_custom_css_post( $css );
		if ( is_wp_error( $result ) ) {
			$result->add_data( array( 'status' => 400 ) );
			return $result;
		}
		return rest_ensure_response( self::custom_css_state() );
	}

	/**
	 * Bucket a traffic provider's day-keyed rows into chart columns, shared
	 * by the Overview card and the Stats page.
	 *
	 * Buckets by whole-calendar-day distance from today (both anchored at
	 * midnight UTC), so a provider's day rows land on the same column their
	 * drill window queries. The old noon-UTC "age" fudge dropped TODAY's data
	 * whenever the current UTC time was before noon (a future anchor →
	 * negative age → out-of-range index) and could shift a bar off its own
	 * drill day.
	 *
	 * The window is anchored at $end_ts (today by default): rows after the
	 * anchor day or before the first bucket fall out of range and are simply
	 * skipped — which is also what slices a wider provider answer down to a
	 * custom from/to sub-window.
	 *
	 * @return array { chart: [{label,value,views,from,to}], visitors, pageviews }
	 */
	private static function traffic_chart_data( $traffic, $bucket_days, $buckets, $end_ts = null ) {
		$end_ts    = $end_ts ? (int) $end_ts : time();
		$tseries   = array_fill( 0, $buckets, array( 'v' => 0, 'p' => 0 ) );
		$visitors  = 0;
		$pageviews = 0;
		$anchor_mid = strtotime( gmdate( 'Y-m-d', $end_ts ) . ' 00:00:00 UTC' );
		foreach ( $traffic['days'] as $date => $row ) {
			$date_mid = strtotime( $date . ' 00:00:00 UTC' );
			if ( false === $date_mid ) {
				continue;
			}
			$days_ago = (int) round( ( $anchor_mid - $date_mid ) / DAY_IN_SECONDS );
			if ( $days_ago < 0 ) {
				continue; // after the anchor (future row, or past a custom $to)
			}
			$idx = $buckets - 1 - (int) floor( $days_ago / $bucket_days );
			if ( $idx < 0 || $idx >= $buckets ) {
				continue;
			}
			$tseries[ $idx ]['v'] += (int) $row['visitors'];
			$tseries[ $idx ]['p'] += (int) $row['pageviews'];
			$visitors             += (int) $row['visitors'];
			$pageviews            += (int) $row['pageviews'];
		}
		$tchart = array();
		foreach ( $tseries as $i => $bucket ) {
			$offset  = ( $buckets - 1 - $i ) * $bucket_days;
			// Inclusive calendar window for the traffic-day drill-down
			// (Y-m-d — matches how analytics plugins store daily rows).
			$from_ts = $end_ts - ( $offset + $bucket_days - 1 ) * DAY_IN_SECONDS;
			$to_ts   = $end_ts - $offset * DAY_IN_SECONDS;
			if ( 1 === $bucket_days ) {
				$label = date_i18n( 'M j, Y', $to_ts );
			} elseif ( $bucket_days >= 28 ) {
				// A ~monthly window is not a calendar month, so the label is
				// honest about being a range.
				/* translators: 1: the window's first day (e.g. "Jun 3"). 2: its last day with the year (e.g. "Jul 2, 2026"). */
				$label = sprintf( __( '%1$s – %2$s', 'minn-admin' ), date_i18n( 'M j', $from_ts ), date_i18n( 'M j, Y', $to_ts ) );
			} else {
				/* translators: %s: the date the week starts on (e.g. "Jun 3, 2026"). */
				$label = sprintf( __( 'Week of %s', 'minn-admin' ), date_i18n( 'M j, Y', $from_ts ) );
			}
			$tchart[] = array(
				'label' => $label,
				'value' => $bucket['v'],
				'views' => $bucket['p'],
				'from'  => gmdate( 'Y-m-d', $from_ts ),
				'to'    => gmdate( 'Y-m-d', $to_ts ),
			);
		}
		return array(
			'chart'     => $tchart,
			'visitors'  => $visitors,
			'pageviews' => $pageviews,
		);
	}

	/**
	 * The Stats page: the traffic series alone, over ranges the Overview card
	 * never asks for. Same provider filter, same capability gate; buckets grow
	 * with the window (daily ≤45d, weekly ≤190d, ~monthly beyond) so the drill
	 * windows always fit traffic-day's 31-day cap.
	 */
	public static function stats( WP_REST_Request $request ) {
		$can  = (bool) apply_filters( 'minn_admin_traffic_cap', current_user_can( 'manage_options' ) );
		$from = $request['from'];
		$to   = $request['to'];

		// Custom window: every provider answers minn_admin_traffic with a
		// day-keyed map covering the last N days, so a from/to range is the
		// same fetch reaching back to $from, sliced by the $to-anchored
		// bucketing. No provider needs to know custom ranges exist.
		if ( $from && $to ) {
			$today = gmdate( 'Y-m-d' );
			if ( $from > $to ) {
				return new WP_Error( 'bad_range', __( 'from must be on or before to.', 'minn-admin' ), array( 'status' => 400 ) );
			}
			if ( $to > $today ) {
				$to = $today;
			}
			$to_ts = strtotime( $to . ' UTC' );
			$span  = (int) ( ( $to_ts - strtotime( $from . ' UTC' ) ) / DAY_IN_SECONDS ) + 1;
			$reach = (int) ( ( strtotime( $today . ' UTC' ) - strtotime( $from . ' UTC' ) ) / DAY_IN_SECONDS ) + 1;
			// Reach (how far back the fetch goes) allows two years so "Last
			// year" works from any point in the current one; the WINDOW is
			// still capped at a year.
			if ( $reach > 731 ) {
				return new WP_Error( 'range_too_long', __( 'Custom ranges reach back two years at most.', 'minn-admin' ), array( 'status' => 400 ) );
			}
			if ( $span > 366 ) {
				return new WP_Error( 'range_too_long', __( 'Pick a window of a year or less.', 'minn-admin' ), array( 'status' => 400 ) );
			}
			$days        = $span;
			$traffic     = $can ? apply_filters( 'minn_admin_traffic', null, $reach ) : null;
			$bucket_days = $span > 190 ? 30 : ( $span > 45 ? 7 : 1 );
			$buckets     = (int) ceil( $span / $bucket_days );
			$anchor      = $to_ts;
		} else {
			$days        = (int) $request['days'];
			$traffic     = $can ? apply_filters( 'minn_admin_traffic', null, $days ) : null;
			$bucket_days = $days > 190 ? 30 : ( $days > 45 ? 7 : 1 );
			$buckets     = (int) ceil( $days / $bucket_days );
			$anchor      = null;
		}

		// Echo the true inclusive window: the first chart bucket's from can
		// overshoot it (buckets × bucket_days rounds up past the range), so
		// bucket edges are never the source of truth for "the selected range".
		$base = array(
			'source'     => '',
			'days'       => $days,
			'bucketDays' => $bucket_days,
			'from'       => $anchor ? $from : gmdate( 'Y-m-d', time() - ( $days - 1 ) * DAY_IN_SECONDS ),
			'to'         => $anchor ? $to : gmdate( 'Y-m-d' ),
			'chart'      => array(),
			'totals'     => null,
			'allowed'    => $can,
		);
		if ( ! is_array( $traffic ) || empty( $traffic['days'] ) ) {
			return rest_ensure_response( $base );
		}
		$t = self::traffic_chart_data( $traffic, $bucket_days, $buckets, $anchor );
		// A provider's prev_visitors describes the window before ITS trailing
		// range, which is not the period before a custom sub-window — the
		// delta stays honest by going absent there.
		$prev  = $anchor ? 0 : ( isset( $traffic['prev_visitors'] ) ? (int) $traffic['prev_visitors'] : 0 );
		$delta = $prev > 0 ? round( ( $t['visitors'] - $prev ) / $prev * 100, 1 ) : null;
		return rest_ensure_response(
			array_merge(
				$base,
				array(
					'source' => isset( $traffic['source'] ) ? (string) $traffic['source'] : 'Analytics',
					'chart'  => $t['chart'],
					'totals' => array(
						'visitors'     => $t['visitors'],
						'pageviews'    => $t['pageviews'],
						'prevVisitors' => $prev,
						'delta'        => $delta,
					),
				)
			)
		);
	}

	/**
	 * Range-wide breakdowns for the Stats page.
	 *
	 * Providers with richer dimensions answer the `minn_admin_traffic_report`
	 * filter with { source, sections: [ { id, label, rows: [ { label, sub?,
	 * url?, postId?, visitors?, pageviews? } ] } ], adminUrl? } — first
	 * non-null wins, same priority convention as minn_admin_traffic. When no
	 * provider answers, the endpoint synthesizes Top pages + Referrers from
	 * `minn_admin_traffic_day`: every bundled drill-down aggregates a date
	 * window generically (SQL SUMs or range API calls), so the whole family
	 * gets range-wide breakdowns without new adapter code.
	 */
	public static function stats_report( WP_REST_Request $request ) {
		$from = $request['from'];
		$to   = $request['to'];
		if ( $from > $to ) {
			return new WP_Error( 'bad_range', __( 'from must be on or before to.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		$span = (int) ( ( strtotime( $to . ' UTC' ) - strtotime( $from . ' UTC' ) ) / DAY_IN_SECONDS ) + 1;
		if ( $span > 366 ) {
			return new WP_Error( 'range_too_long', __( 'Pick a window of a year or less.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		$empty = array(
			'source'   => '',
			'sections' => array(),
			'adminUrl' => '',
		);
		if ( ! apply_filters( 'minn_admin_traffic_cap', current_user_can( 'manage_options' ) ) ) {
			return rest_ensure_response( $empty );
		}

		/**
		 * Range-wide traffic breakdowns for the Stats page.
		 *
		 * @param array|null $report Existing answer (return early when non-null).
		 * @param string     $from   Inclusive Y-m-d start.
		 * @param string     $to     Inclusive Y-m-d end.
		 */
		$report = apply_filters( 'minn_admin_traffic_report', null, $from, $to );
		if ( ! is_array( $report ) ) {
			$day = apply_filters( 'minn_admin_traffic_day', null, $from, $to );
			if ( ! is_array( $day ) ) {
				return rest_ensure_response( $empty );
			}
			$sections = array();
			$pages    = array();
			foreach ( (array) ( $day['pages'] ?? array() ) as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				$title   = isset( $row['title'] ) ? (string) $row['title'] : '';
				$path    = isset( $row['path'] ) ? (string) $row['path'] : '';
				$pages[] = array(
					'label'     => '' !== $title ? $title : $path,
					'sub'       => ( '' !== $path && $path !== $title ) ? $path : '',
					'url'       => isset( $row['url'] ) ? (string) $row['url'] : '',
					'postId'    => isset( $row['postId'] ) ? (int) $row['postId'] : 0,
					'visitors'  => isset( $row['visitors'] ) ? (int) $row['visitors'] : 0,
					'pageviews' => isset( $row['pageviews'] ) ? (int) $row['pageviews'] : 0,
				);
			}
			if ( $pages ) {
				$sections[] = array(
					'id'    => 'pages',
					'label' => __( 'Top pages', 'minn-admin' ),
					'rows'  => $pages,
				);
			}
			$refs = array();
			foreach ( (array) ( $day['referrers'] ?? array() ) as $row ) {
				if ( ! is_array( $row ) || empty( $row['label'] ) ) {
					continue;
				}
				$refs[] = array(
					'label'     => (string) $row['label'],
					'visitors'  => isset( $row['visitors'] ) ? (int) $row['visitors'] : 0,
					'pageviews' => isset( $row['pageviews'] ) ? (int) $row['pageviews'] : 0,
				);
			}
			if ( $refs ) {
				$sections[] = array(
					'id'    => 'referrers',
					'label' => __( 'Referrers', 'minn-admin' ),
					'rows'  => $refs,
				);
			}
			$report = array(
				'source'   => isset( $day['source'] ) ? (string) $day['source'] : '',
				'sections' => $sections,
				'adminUrl' => isset( $day['adminUrl'] ) ? (string) $day['adminUrl'] : '',
			);
		}

		// Normalize whatever the filter answered: bounded lists, typed cells.
		$sections = array();
		foreach ( array_slice( (array) ( $report['sections'] ?? array() ), 0, 8 ) as $sec ) {
			if ( ! is_array( $sec ) || empty( $sec['label'] ) || empty( $sec['rows'] ) ) {
				continue;
			}
			$rows = array();
			foreach ( array_slice( (array) $sec['rows'], 0, 25 ) as $row ) {
				if ( ! is_array( $row ) || ! isset( $row['label'] ) || '' === (string) $row['label'] ) {
					continue;
				}
				$rows[] = array(
					'label'     => (string) $row['label'],
					'sub'       => isset( $row['sub'] ) ? (string) $row['sub'] : '',
					'url'       => isset( $row['url'] ) ? esc_url_raw( (string) $row['url'] ) : '',
					'postId'    => isset( $row['postId'] ) ? (int) $row['postId'] : 0,
					'visitors'  => isset( $row['visitors'] ) ? (int) $row['visitors'] : 0,
					'pageviews' => isset( $row['pageviews'] ) ? (int) $row['pageviews'] : 0,
				);
			}
			if ( $rows ) {
				$sections[] = array(
					'id'    => isset( $sec['id'] ) ? sanitize_key( $sec['id'] ) : sanitize_key( $sec['label'] ),
					'label' => (string) $sec['label'],
					'rows'  => $rows,
				);
			}
		}
		return rest_ensure_response(
			array(
				'source'   => isset( $report['source'] ) ? (string) $report['source'] : '',
				'sections' => $sections,
				'adminUrl' => isset( $report['adminUrl'] ) ? esc_url_raw( (string) $report['adminUrl'] ) : '',
			)
		);
	}

	/**
	 * Dashboard: stat cards, activity chart buckets and a recent-activity feed.
	 */
	public static function overview( WP_REST_Request $request ) {
		global $wpdb;

		$days = (int) $request['days'];

		$posts    = wp_count_posts( 'post' );
		$pages    = wp_count_posts( 'page' );
		$comments = wp_count_comments();
		$media    = wp_count_posts( 'attachment' );

		/**
		 * Traffic providers (analytics plugins) hook `minn_admin_traffic` and
		 * return ['source' => 'Koko Analytics', 'days' => ['Y-m-d' => ['visitors' => int,
		 * 'pageviews' => int]], 'prev_visitors' => int] covering the requested
		 * range (prev_visitors = the period before it, for the delta).
		 */
		// Visitor and pageview totals are site intelligence: every analytics
		// plugin gates its own reports behind a reporting capability, and
		// routing them through the dashboard's edit_posts floor handed them to
		// Contributors. Filterable so a provider can name its own cap.
		$can_traffic = (bool) apply_filters( 'minn_admin_traffic_cap', current_user_can( 'manage_options' ) );
		$traffic     = $can_traffic ? apply_filters( 'minn_admin_traffic', null, $days ) : null;
		$traffic_out = null;

		// Every stat carries a STABLE `key` alongside its label. The client
		// used to map a card to its view by matching the label text, which
		// works only while the label is English: the moment a locale ships,
		// every overview card stops being a door. The key is what the client
		// routes on; the label is free to be translated.
		$stats = array(
			array(
				'key'   => 'posts',
				'group' => 'content',
				'label' => __( 'Published posts', 'minn-admin' ),
				'value' => number_format_i18n( (int) $posts->publish ),
				// Same reasoning as the Drafts card: the count covers every
				// author, so it only belongs to someone who can see their work.
				'delta' => current_user_can( 'edit_others_posts' )
					/* translators: %s: number of draft posts. */
					? sprintf( _n( '%s draft', '%s drafts', (int) $posts->draft, 'minn-admin' ), number_format_i18n( (int) $posts->draft ) )
					: __( 'published', 'minn-admin' ),
				'up'    => null,
				'goto'  => 'content:posts',
			),
			array(
				'key'   => 'pages',
				'group' => 'content',
				'label' => __( 'Pages', 'minn-admin' ),
				'value' => number_format_i18n( (int) $pages->publish ),
				'delta' => __( 'published', 'minn-admin' ),
				'up'    => null,
				'goto'  => 'content:pages',
			),
			// Many sites never use comments — an eternal zero is dead weight,
			// so a comment-less site gets a Users count instead. Pending
			// comments still force the card (they need moderating).
			// The Users fallback is a site-wide registered-user count, which is
			// list_users territory in wp-admin. A Contributor who simply has no
			// comments on the site should not learn the size of the user base,
			// so fall back to the Comments card for them instead.
			( 0 === (int) $comments->approved && 0 === (int) $comments->moderated && current_user_can( 'list_users' ) ) ? array(
				'key'   => 'users',
				'group' => 'people',
				'label' => __( 'Users', 'minn-admin' ),
				'value' => number_format_i18n( self::user_count() ),
				'delta' => __( 'registered', 'minn-admin' ),
				'up'    => null,
				'goto'  => 'users',
			) : array(
				'key'   => 'comments',
				'group' => 'content',
				'label' => __( 'Comments', 'minn-admin' ),
				'value' => number_format_i18n( (int) $comments->approved ),
				/* translators: %s: number of comments awaiting moderation. */
				// The moderation queue size is Editor-and-up data: the
				// sibling Pending comments card is gated on it, so leaking the
				// same number through this delta would make that gate pointless.
				'delta' => current_user_can( 'moderate_comments' )
					/* translators: %s: number of comments awaiting moderation. */
					? sprintf( __( '%s pending', 'minn-admin' ), number_format_i18n( (int) $comments->moderated ) )
					: __( 'approved', 'minn-admin' ),
				'up'    => current_user_can( 'moderate_comments' ) && (int) $comments->moderated > 0 ? 'warn' : null,
				'goto'  => 'comments',
			),
			array(
				'key'   => 'media',
				'group' => 'content',
				'label' => __( 'Media files', 'minn-admin' ),
				'value' => number_format_i18n( (int) $media->inherit ),
				'delta' => self::uploads_size_label(),
				'up'    => null,
				'goto'  => 'media',
			),
		);
		// Every author's uploads and the folder's size: for who can upload,
		// as core's Media screens are (the Media view's month filter too).
		if ( ! current_user_can( 'upload_files' ) ) {
			array_pop( $stats );
		}

		// Activity chart: posts published + comments received per bucket.
		$bucket_days = $days > 45 ? 7 : 1;
		$buckets     = (int) ceil( $days / $bucket_days );
		$series      = array_fill( 0, $buckets, 0 );
		$since       = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );

		$activity_types     = self::overview_content_types();
		$activity_types_sql = self::overview_types_sql( $activity_types );
		$post_dates         = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT post_date_gmt FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ({$activity_types_sql}) AND post_date_gmt >= %s",
				$since
			)
		);
		// The bars have to answer the same question the drill-down behind them
		// answers, or the chart reports a quantity the list it opens will not
		// show. Both halves matter: comment_type keeps WooCommerce order notes
		// and Action Scheduler rows out (a hardcoded query runs no
		// comments_clauses filters, so nothing else excludes them), and the
		// approved clause keeps the moderation queue out for anyone who cannot
		// act on it. Without the second, a Contributor could read the height of
		// a bar against the public comment count and learn how much is waiting
		// in moderation.
		//
		// The third half, and the one the first pass missed: the drill-down
		// also drops every comment whose POST the caller may not read, so a
		// chart that counts them reports activity the list behind it will not
		// show — and the difference between the bar and the list is itself a
		// per-day reading of how much is happening on content you are not
		// allowed to see. Over-fetch the post id and run the drill-down's own
		// predicate, memoised because a busy post carries many comments.
		$chart_comment_where = current_user_can( 'moderate_comments' ) ? '' : " AND comment_approved = '1'";
		$comment_rows        = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- literal fragment chosen above.
				"SELECT comment_date_gmt, comment_post_ID FROM {$wpdb->comments}
				 WHERE comment_date_gmt >= %s{$chart_comment_where}
				 AND comment_type IN ( '', 'comment' )",
				$since
			)
		);
		$comment_dates = array();
		$visible       = array();
		foreach ( (array) $comment_rows as $row ) {
			$pid = (int) $row->comment_post_ID;
			if ( ! isset( $visible[ $pid ] ) ) {
				$visible[ $pid ] = self::comment_row_visible( $pid );
			}
			if ( $visible[ $pid ] ) {
				$comment_dates[] = $row->comment_date_gmt;
			}
		}
		foreach ( array_merge( $post_dates, $comment_dates ) as $date ) {
			$age = time() - strtotime( $date . ' UTC' );
			$idx = $buckets - 1 - (int) floor( $age / ( $bucket_days * DAY_IN_SECONDS ) );
			if ( $idx >= 0 && $idx < $buckets ) {
				$series[ $idx ]++;
			}
		}

		$chart = array();
		foreach ( $series as $i => $count ) {
			$offset  = ( $buckets - 1 - $i ) * $bucket_days;
			$label   = 1 === $bucket_days
				? date_i18n( 'M j', time() - $offset * DAY_IN_SECONDS )
				/* translators: %s: the date the week starts on (e.g. "Jun 3"). */
				: sprintf( __( 'Week of %s', 'minn-admin' ), date_i18n( 'M j', time() - ( $offset + $bucket_days - 1 ) * DAY_IN_SECONDS ) );
			$chart[] = array(
				'label' => $label,
				'value' => $count,
				// GMT bounds of the bucket ((from, to] — the same math the counting
				// loop uses), so the client can fetch the events behind a bar.
				'from'  => gmdate( 'Y-m-d H:i:s', time() - ( $buckets - $i ) * $bucket_days * DAY_IN_SECONDS ),
				'to'    => gmdate( 'Y-m-d H:i:s', time() - ( $buckets - 1 - $i ) * $bucket_days * DAY_IN_SECONDS ),
			);
		}

		// When an analytics provider responded, bucket its daily numbers the
		// same way and lead the stats with a Visitors card.
		if ( is_array( $traffic ) && ! empty( $traffic['days'] ) ) {
			$t         = self::traffic_chart_data( $traffic, $bucket_days, $buckets );
			$tchart    = $t['chart'];
			$visitors  = $t['visitors'];
			$pageviews = $t['pageviews'];

			$compact = function ( $n ) {
				return $n >= 10000 ? round( $n / 1000, 1 ) . 'k' : number_format_i18n( $n );
			};
			$prev  = isset( $traffic['prev_visitors'] ) ? (int) $traffic['prev_visitors'] : 0;
			$delta = $prev > 0 ? round( ( $visitors - $prev ) / $prev * 100, 1 ) : null;
			// Always surface pageviews on the card; when a period delta exists
			// it leads, with pageviews as a quiet second clause.
			/* translators: %s: page-view count, already formatted. */
			$views_bit = sprintf( __( '%s pageviews', 'minn-admin' ), $compact( $pageviews ) );
			$delta_bit = null !== $delta
				/* translators: 1: up or down arrow, 2: percentage change, 3: number of days, 4: pageviews clause. */
				? sprintf( __( '%1$s %2$s%% vs prior %3$sd · %4$s', 'minn-admin' ), $delta >= 0 ? '↑' : '↓', abs( $delta ), $days, $views_bit )
				: $views_bit;
			array_unshift(
				$stats,
				array(
					'key'   => 'visitors',
					'group' => 'traffic',
					'label' => __( 'Visitors', 'minn-admin' ),
					'value' => $compact( $visitors ),
					'delta' => $delta_bit,
					'up'    => null !== $delta ? ( $delta >= 0 ? true : 'down' ) : null,
					'goto'  => 'stats',
				)
			);
			$traffic_out = array(
				'source' => isset( $traffic['source'] ) ? $traffic['source'] : 'Analytics',
				'chart'  => $tchart,
			);
		}

		// Recent activity feed.
		$activity = array();

		// Two queries, merged: never-edited drafts carry a zeroed modified
		// date and sort out of an orderby=modified window, but a fresh draft
		// IS activity — the by-date query catches them. The usort below
		// settles the merged order.
		// 'perm' => 'editable' makes WP_Query add the post_author restriction
		// for callers without edit_others_posts. Without it the non-public
		// statuses below come back for EVERY author, so a Contributor reading
		// /overview saw the titles and authors of other people's unpublished
		// and embargoed drafts — content wp-admin's list table scopes away from
		// them and core's wp/v2/posts strips per item. Each row is additionally
		// filtered through read_post below, the same way the comment rows a few
		// lines down already gate on moderate_comments.
		// One type at a time: over several, WP_Query's 'editable' asks for a
		// capability no role holds (edit_others_multiple_post_types), and an
		// Editor sees only their own work.
		$recent_posts = array();
		$seen_ids     = array();
		foreach ( array_keys( $activity_types ) as $activity_type ) {
			$base_query = array(
				'post_type'   => $activity_type,
				'post_status' => array( 'publish', 'draft', 'future', 'pending' ),
				'numberposts' => 5,
				'perm'        => 'editable',
			);
			foreach ( array( 'modified', 'date' ) as $activity_order ) {
				foreach ( get_posts( array_merge( $base_query, array( 'orderby' => $activity_order ) ) ) as $recent ) {
					if ( ! in_array( $recent->ID, $seen_ids, true ) ) {
						$seen_ids[]     = $recent->ID;
						$recent_posts[] = $recent;
					}
				}
			}
		}
		foreach ( $recent_posts as $p ) {
			// Belt and braces behind 'perm' => 'editable': never surface a row
			// for a post this user cannot read (a published post is fine; a
			// draft resolves read_post to edit_post).
			if ( ! current_user_can( 'read_post', $p->ID ) ) {
				continue;
			}
			$time = strtotime( $p->post_modified_gmt . ' UTC' );
			if ( ! $time || $time < 0 ) {
				// Never-updated drafts zero BOTH gmt columns — post_date
				// (site-local) is the only truthful stamp; convert it here
				// instead of hiding the draft from the feed.
				$time = strtotime( get_gmt_from_date( $p->post_date ) . ' UTC' );
			}
			if ( ! $time || $time < 0 ) {
				continue;
			}
			$author = get_the_author_meta( 'display_name', $p->post_author );
			if ( 'publish' === $p->post_status ) {
				/* translators: 1: author display name, 2: post title. */
				$tpl = __( '%1$s published “%2$s”', 'minn-admin' );
			} elseif ( 'future' === $p->post_status ) {
				/* translators: 1: author display name, 2: post title. */
				$tpl = __( '%1$s scheduled “%2$s”', 'minn-admin' );
			} else {
				/* translators: 1: author display name, 2: post title. */
				$tpl = __( '%1$s drafted “%2$s”', 'minn-admin' );
			}
			$pto    = get_post_type_object( $p->post_type );
			$activity[] = array(
				'text'  => sprintf( $tpl, $author, self::plain_title( $p ) ),
				'time'  => $time,
				'color' => 'publish' === $p->post_status ? 'green' : ( 'future' === $p->post_status ? 'blue' : 'accent' ),
				// Rows are clickable: land in the editor. The
				// editor route takes the REST base, not the post type.
				'goto'  => array(
					'kind' => 'editor',
					'type' => $activity_types[ $p->post_type ] ?? ( $pto && $pto->rest_base ? $pto->rest_base : $p->post_type ),
					'id'   => $p->ID,
				),
			);
		}

		// Pending comments are moderation-queue data (author names included);
		// they only appear for users who can act on them — the same
		// moderate_comments gate the notifications feed applies, and the
		// pending row's goto lands on a view non-moderators can't open.
		$recent_comments = get_comments(
			array(
				'number' => 3,
				'status' => current_user_can( 'moderate_comments' ) ? 'all' : 'approve',
			)
		);
		foreach ( $recent_comments as $c ) {
			// The status gate above decides which QUEUE a caller may see; this
			// decides which POSTS, and a comment row names its post.
			if ( ! self::comment_row_visible( $c->comment_post_ID ) ) {
				continue;
			}
			$pending = '0' === $c->comment_approved;
			$activity[] = array(
				'text'  => sprintf(
					$pending ? 'Comment from %s awaiting moderation on “%s”' : '%s commented on “%s”',
					$c->comment_author ? $c->comment_author : 'Anonymous',
					self::plain_title( $c->comment_post_ID )
				),
				'time'  => strtotime( $c->comment_date_gmt . ' UTC' ),
				'color' => $pending ? 'amber' : 'blue',
				'goto'  => array(
					'kind' => 'comments',
					'tab'  => $pending ? 'hold' : 'approve',
				),
			);
		}

		usort( $activity, function ( $a, $b ) {
			return $b['time'] - $a['time'];
		} );
		// 4 rows keeps the Recent activity card the same height as the chart card.
		$activity = array_slice( $activity, 0, 4 );
		foreach ( $activity as &$item ) {
			$item['time'] = sprintf( /* translators: %s: human-readable time difference (e.g. "5 mins"). */ __( '%s ago', 'minn-admin' ), human_time_diff( $item['time'] ) );
		}

		// Store needs-attention counts: the day-to-day order buckets a store
		// owner actually works (awaiting payment, on hold, to fulfill, failed).
		// wc_orders_count() is HPOS-safe and rides WooCommerce's own cache.
		// Store-wide numbers, so the same cap as the catalog's cards for them
		// and WooCommerce's own processing-count bubble: a marketplace vendor
		// who edits only their own orders does not read the store's volume.
		$store = null;
		if ( class_exists( 'WooCommerce' ) && function_exists( 'wc_orders_count' ) && current_user_can( 'edit_others_shop_orders' ) ) {
			$store = array(
				'pending'    => (int) wc_orders_count( 'pending' ),
				'onhold'     => (int) wc_orders_count( 'on-hold' ),
				'processing' => (int) wc_orders_count( 'processing' ),
				'failed'     => (int) wc_orders_count( 'failed' ),
			);
		}

		// The chart's third source on a store: what sold each day. The same
		// store-wide gate as the strip above, and WooCommerce's own reports
		// permission inside the helper, as the Sales this month card has.
		$sales = is_array( $store ) ? self::wc_sales_chart( $bucket_days, $buckets ) : null;

		/**
		 * The Overview's stat cards. A site that mostly writes one custom type can
		 * put its count where the posts count is. Each row needs a stable `key`
		 * and a `label`; `value`, `delta`, `group` and `goto` (an app route) work
		 * as the built-in cards' do. The cards reach every user who can open the
		 * Overview, so add one only when the current user may see its count.
		 *
		 * @param array[] $stats The cards.
		 */
		$stats = array_values( array_filter( (array) apply_filters( 'minn_admin_overview_stats', $stats ), static function ( $row ) {
			return is_array( $row ) && ! empty( $row['key'] ) && ! empty( $row['label'] );
		} ) );

		$catalog = self::overview_metric_catalog( $posts, $pages, $comments, $media, $store, $stats );
		$layout  = self::overview_metric_layout( $catalog, $stats );

		return rest_ensure_response(
			array(
				'stats'                 => $stats,
				'metrics'               => $catalog,
				'metricKeys'            => $layout['keys'],
				'metricDefaults'        => $layout['defaults'],
				'metricCustom'          => $layout['custom'],
				'canSetMetricDefaults'  => current_user_can( 'manage_options' ),
				'chart'                 => $chart,
				'traffic'               => $traffic_out,
				'sales'                 => $sales,
				'activity'              => $activity,
				'store'                 => $store,
				'greeting'              => self::greeting(),
			)
		);
	}

	/**
	 * Full Overview metric catalog. `stats` is the default layout; the client
	 * lets a right-click on a card swap that slot for any catalog entry.
	 * Cap-gated the same way the matching view is, so a Contributor never
	 * learns the size of the user base or the store.
	 */
	private static function overview_metric_catalog( $posts, $pages, $comments, $media, $store, $stats ) {
		$metrics = array();
		$push    = static function ( $row ) use ( &$metrics ) {
			$metrics[] = $row;
		};

		$have = array();
		$add  = static function ( $row ) use ( &$have, $push ) {
			if ( empty( $row['key'] ) || isset( $have[ $row['key'] ] ) ) {
				return;
			}
			$have[ $row['key'] ] = true;
			$push( $row );
		};
		// Seed with the default layout so every card that is already showing
		// can be picked again after a swap (comments can be on the dashboard
		// even when the Comments view is hidden).
		foreach ( (array) $stats as $row ) {
			$add( $row );
		}

		$add(
			array(
				'key'   => 'posts',
				'group' => 'content',
				'label' => __( 'Published posts', 'minn-admin' ),
				'value' => number_format_i18n( (int) $posts->publish ),
				// Same reasoning as the Drafts card: the count covers every
				// author, so it only belongs to someone who can see their work.
				'delta' => current_user_can( 'edit_others_posts' )
					/* translators: %s: number of draft posts. */
					? sprintf( _n( '%s draft', '%s drafts', (int) $posts->draft, 'minn-admin' ), number_format_i18n( (int) $posts->draft ) )
					: __( 'published', 'minn-admin' ),
				'up'    => null,
				'goto'  => 'content:posts',
			)
		);
		// A site-wide draft count is other people's unfinished work. The
		// activity feed below already refuses to show it below
		// edit_others_posts; the card has to agree.
		if ( current_user_can( 'edit_others_posts' ) ) {
			$add(
				array(
					'key'   => 'drafts',
					'group' => 'content',
					'label' => __( 'Drafts', 'minn-admin' ),
					'value' => number_format_i18n( (int) $posts->draft ),
					'delta' => __( 'posts', 'minn-admin' ),
					'up'    => (int) $posts->draft > 0 ? 'warn' : null,
					'goto'  => 'content:posts',
				)
			);
		}
		$add(
			array(
				'key'   => 'pages',
				'group' => 'content',
				'label' => __( 'Pages', 'minn-admin' ),
				'value' => number_format_i18n( (int) $pages->publish ),
				'delta' => __( 'published', 'minn-admin' ),
				'up'    => null,
				'goto'  => 'content:pages',
			)
		);
		if ( Minn_Admin::comments_enabled() ) {
			$add(
				array(
					'key'   => 'comments',
					'group' => 'content',
					'label' => __( 'Comments', 'minn-admin' ),
					'value' => number_format_i18n( (int) $comments->approved ),
					/* translators: %s: number of comments awaiting moderation. */
				// The moderation queue size is Editor-and-up data: the
					// sibling Pending comments card is gated on it, so leaking the
					// same number through this delta would make that gate pointless.
					'delta' => current_user_can( 'moderate_comments' )
						/* translators: %s: number of comments awaiting moderation. */
						? sprintf( __( '%s pending', 'minn-admin' ), number_format_i18n( (int) $comments->moderated ) )
						: __( 'approved', 'minn-admin' ),
					'up'    => current_user_can( 'moderate_comments' ) && (int) $comments->moderated > 0 ? 'warn' : null,
					'goto'  => 'comments',
				)
			);
			if ( current_user_can( 'moderate_comments' ) ) {
				$add(
					array(
						'key'   => 'comments_pending',
						'group' => 'content',
						'label' => __( 'Pending comments', 'minn-admin' ),
						'value' => number_format_i18n( (int) $comments->moderated ),
						'delta' => __( 'awaiting review', 'minn-admin' ),
						'up'    => (int) $comments->moderated > 0 ? 'warn' : null,
						'goto'  => 'comments:hold',
					)
				);
			}
		}
		if ( current_user_can( 'upload_files' ) ) {
			$add(
				array(
					'key'   => 'media',
					'group' => 'content',
					'label' => __( 'Media files', 'minn-admin' ),
					'value' => number_format_i18n( (int) $media->inherit ),
					'delta' => self::uploads_size_label(),
					'up'    => null,
					'goto'  => 'media',
				)
			);
		}
		if ( current_user_can( 'list_users' ) ) {
			$add(
				array(
					'key'   => 'users',
					'group' => 'people',
					'label' => __( 'Users', 'minn-admin' ),
					'value' => number_format_i18n( self::user_count() ),
					'delta' => __( 'registered', 'minn-admin' ),
					'up'    => null,
					'goto'  => 'users',
				)
			);
		}

		if ( is_array( $store ) && current_user_can( 'edit_shop_orders' ) ) {
			$month = self::wc_month_sales();
			if ( is_array( $month ) ) {
				$sales_n  = (float) $month['total_sales'];
				$net_n    = (float) $month['net_sales'];
				$month_n  = (int) $month['total_orders'];
				$items_n  = (int) $month['total_items'];
				$avg_n    = (float) $month['average_sales'];
				$add(
					array(
						'key'   => 'sales_month',
						'group' => 'store',
						'label' => __( 'Sales this month', 'minn-admin' ),
						'value' => self::wc_money( $sales_n ),
						/* translators: %s: formatted net sales. */
						'delta' => sprintf( __( 'net %s', 'minn-admin' ), self::wc_money( $net_n ) ),
						'up'    => null,
						'goto'  => 'orders:analytics',
					)
				);
				$add(
					array(
						'key'   => 'orders_month',
						'group' => 'store',
						'label' => __( 'Orders this month', 'minn-admin' ),
						'value' => number_format_i18n( $month_n ),
						'delta' => __( 'this month', 'minn-admin' ),
						'up'    => null,
						'goto'  => 'orders:analytics',
					)
				);
				$add(
					array(
						'key'   => 'items_month',
						'group' => 'store',
						'label' => __( 'Items sold', 'minn-admin' ),
						'value' => number_format_i18n( $items_n ),
						'delta' => __( 'this month', 'minn-admin' ),
						'up'    => null,
						'goto'  => 'orders:analytics',
					)
				);
				$add(
					array(
						'key'   => 'average_month',
						'group' => 'store',
						'label' => __( 'Average order', 'minn-admin' ),
						'value' => self::wc_money( $avg_n ),
						'delta' => __( 'this month', 'minn-admin' ),
						'up'    => null,
						'goto'  => 'orders:analytics',
					)
				);
			}
			// The cards above defer to WooCommerce's own reports permission,
			// so they stay. The four below are raw site-wide counts over
			// every seller's orders, and that is the same split the Products
			// card makes: stock WooCommerce hands edit_shop_orders and
			// edit_others_shop_orders to the same roles, but a marketplace
			// plugin grants a vendor the first alone, and the store's total
			// order volume is not that vendor's to read.
			if ( current_user_can( 'edit_others_shop_orders' ) ) {
				$orders_n = self::wc_orders_total();
				$add(
					array(
						'key'   => 'orders',
						'group' => 'store',
						'label' => __( 'All orders', 'minn-admin' ),
						'value' => number_format_i18n( $orders_n ),
						/* translators: %s: number of orders awaiting fulfillment. */
						'delta' => sprintf( _n( '%s to fulfill', '%s to fulfill', (int) $store['processing'], 'minn-admin' ), number_format_i18n( (int) $store['processing'] ) ),
						'up'    => (int) $store['processing'] > 0 ? 'warn' : null,
						'goto'  => 'orders',
					)
				);
				$add(
					array(
						'key'   => 'orders_pending',
						'group' => 'store',
						'label' => __( 'Awaiting payment', 'minn-admin' ),
						'value' => number_format_i18n( (int) $store['pending'] ),
						'delta' => __( 'pending orders', 'minn-admin' ),
						'up'    => (int) $store['pending'] > 0 ? 'warn' : null,
						'goto'  => 'orders:pending',
					)
				);
				$add(
					array(
						'key'   => 'orders_processing',
						'group' => 'store',
						'label' => __( 'To fulfill', 'minn-admin' ),
						'value' => number_format_i18n( (int) $store['processing'] ),
						'delta' => __( 'processing', 'minn-admin' ),
						'up'    => (int) $store['processing'] > 0 ? 'warn' : null,
						'goto'  => 'orders:processing',
					)
				);
				$add(
					array(
						'key'   => 'orders_hold',
						'group' => 'store',
						'label' => __( 'On hold', 'minn-admin' ),
						'value' => number_format_i18n( (int) $store['onhold'] ),
						'delta' => __( 'orders', 'minn-admin' ),
						'up'    => (int) $store['onhold'] > 0 ? 'warn' : null,
						'goto'  => 'orders:on-hold',
					)
				);
			}
		}
		if ( class_exists( 'WooCommerce' ) && post_type_exists( 'product' ) && current_user_can( 'edit_products' ) ) {
			$products = wp_count_posts( 'product' );
			$add(
				array(
					'key'   => 'products',
					'group' => 'store',
					'label' => __( 'Products', 'minn-admin' ),
					'value' => number_format_i18n( (int) $products->publish ),
					// Same reasoning as the posts card: the draft count covers
					// every author. Stock WooCommerce gives edit_products only
					// to roles that also hold edit_others_products, but every
					// marketplace plugin grants vendors the first without the
					// second, and a vendor has no business reading the whole
					// catalogue's unfinished work.
					'delta' => current_user_can( 'edit_others_products' )
						/* translators: %s: number of draft products. */
						? sprintf( _n( '%s draft', '%s drafts', (int) $products->draft, 'minn-admin' ), number_format_i18n( (int) $products->draft ) )
						: __( 'published', 'minn-admin' ),
					'up'    => null,
					'goto'  => 'products',
				)
			);
		}
		// The size of the customer base is the same class of number as the
		// Users card twenty lines up, which asks for list_users precisely so a
		// lower principal does not learn it. Asking for less here than there,
		// for the same kind of fact, was the inconsistency.
		if ( class_exists( 'WooCommerce' ) && current_user_can( 'list_users' ) && (
			current_user_can( 'manage_woocommerce' ) || current_user_can( 'edit_shop_orders' )
		) ) {
			$roles = count_users();
			$cust  = isset( $roles['avail_roles']['customer'] ) ? (int) $roles['avail_roles']['customer'] : 0;
			$add(
				array(
					'key'   => 'customers',
					'group' => 'store',
					'label' => __( 'Customers', 'minn-admin' ),
					'value' => number_format_i18n( $cust ),
					'delta' => __( 'registered', 'minn-admin' ),
					'up'    => null,
					'goto'  => 'customers',
				)
			);
		}
		if ( class_exists( 'WooCommerce' )
			&& post_type_exists( 'shop_coupon' )
			&& current_user_can( 'edit_shop_coupons' )
			&& ( ! function_exists( 'wc_coupons_enabled' ) || wc_coupons_enabled() )
		) {
			$coupons = wp_count_posts( 'shop_coupon' );
			$add(
				array(
					'key'   => 'coupons',
					'group' => 'store',
					'label' => __( 'Coupons', 'minn-admin' ),
					'value' => number_format_i18n( (int) $coupons->publish ),
					'delta' => __( 'published', 'minn-admin' ),
					'up'    => null,
					'goto'  => 'coupons',
				)
			);
		}

		return $metrics;
	}

	/**
	 * Resolve which Overview cards this user sees.
	 *
	 * Personal picks (user meta) win, then the site-wide default
	 * administrators set, then the built-in stats layout. Unknown keys
	 * (a Woo metric after WooCommerce was turned off) drop and the slot
	 * fills from the next fallback. Setting a site default never wipes
	 * someone else's personal picks.
	 */
	private static function overview_metric_layout( $catalog, $stats ) {
		$allowed = array();
		foreach ( (array) $catalog as $row ) {
			if ( ! empty( $row['key'] ) ) {
				$allowed[ $row['key'] ] = true;
			}
		}
		$builtin = array();
		foreach ( (array) $stats as $row ) {
			if ( ! empty( $row['key'] ) ) {
				$builtin[] = $row['key'];
			}
		}
		$site = self::overlay_overview_metric_keys(
			self::overview_metric_keys_clean( get_option( 'minn_admin_overview_metric_defaults', array() ) ),
			$builtin,
			$allowed
		);
		$uid    = get_current_user_id();
		$raw    = $uid ? get_user_meta( $uid, 'minn_admin_overview_metrics', true ) : '';
		$custom = is_array( $raw );
		$keys   = $custom
			? self::overlay_overview_metric_keys( self::overview_metric_keys_clean( $raw ), $site, $allowed )
			: $site;
		return array(
			'keys'     => $keys,
			'defaults' => $site,
			'custom'   => $custom,
		);
	}

	/**
	 * Shape stored in user meta / the site option, without catalog filtering.
	 * POST handlers return this so a save is not a second Overview round-trip.
	 */
	private static function overview_metric_stored_layout() {
		$uid    = get_current_user_id();
		$raw    = $uid ? get_user_meta( $uid, 'minn_admin_overview_metrics', true ) : '';
		$custom = is_array( $raw );
		$site   = self::overview_metric_keys_clean( get_option( 'minn_admin_overview_metric_defaults', array() ) );
		return array(
			'keys'                 => $custom ? self::overview_metric_keys_clean( $raw ) : $site,
			'defaults'             => $site,
			'custom'               => $custom,
			'canSetMetricDefaults' => current_user_can( 'manage_options' ),
		);
	}

	/**
	 * Keep at most six unique sanitize_key metric ids. Empty in, empty out.
	 */
	private static function overview_metric_keys_clean( $keys ) {
		if ( ! is_array( $keys ) ) {
			return array();
		}
		$out  = array();
		$seen = array();
		foreach ( $keys as $k ) {
			if ( ! is_string( $k ) && ! is_numeric( $k ) ) {
				continue;
			}
			$k = sanitize_key( (string) $k );
			// A key is a name from the catalog, not free text. Reading is
			// already filtered against what the caller may see, but there is
			// no reason to persist a string that can never name a card, and a
			// length bound keeps the stored row from growing without limit.
			if ( '' === $k || strlen( $k ) > 32 || isset( $seen[ $k ] ) ) {
				continue;
			}
			$seen[ $k ] = true;
			$out[]      = $k;
			if ( count( $out ) >= 6 ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Overlay saved keys onto a fallback of the same length, dropping
	 * anything not in $allowed and de-duplicating left to right.
	 */
	private static function overlay_overview_metric_keys( $saved, $fallback, $allowed ) {
		$keys = array_values( (array) $fallback );
		$i    = 0;
		foreach ( (array) $saved as $k ) {
			if ( $i >= count( $keys ) ) {
				break;
			}
			if ( isset( $allowed[ $k ] ) ) {
				$keys[ $i ] = $k;
			}
			++$i;
		}
		$seen = array();
		foreach ( $keys as $i => $k ) {
			if ( $k && empty( $seen[ $k ] ) && isset( $allowed[ $k ] ) ) {
				$seen[ $k ] = true;
				continue;
			}
			$next = null;
			foreach ( $fallback as $d ) {
				if ( $d && empty( $seen[ $d ] ) && isset( $allowed[ $d ] ) ) {
					$next = $d;
					break;
				}
			}
			if ( ! $next && isset( $fallback[ $i ] ) ) {
				$next = $fallback[ $i ];
			}
			$keys[ $i ] = $next;
			if ( $next ) {
				$seen[ $next ] = true;
			}
		}
		return $keys;
	}

	/**
	 * The keys a card save stores, with each slot the person left alone
	 * holding the stored key rather than the one the page showed there. The
	 * page fills a slot whose stored card this account cannot see right now
	 * (a WooCommerce card while WooCommerce is off) from the fallback, and
	 * sends what it shows, so a pick in another slot replaced the hidden
	 * card for good. `base` is the layout the page showed before the pick:
	 * a slot sent as shown keeps what the store holds there, the caller's
	 * own pick when it has one, else the site default. `touched` names the
	 * slots the person acted on, which keep what was sent even when that
	 * equals the shown card (picking the fallback a hidden card shows under,
	 * or resetting to it, is a real choice that must take, not silently
	 * restore the hidden card).
	 *
	 * @param array $keys    Sent keys.
	 * @param mixed $base    The layout the page showed, or null.
	 * @param mixed $touched Slot indexes the person acted on, or null.
	 * @return array
	 */
	private static function overview_metric_keys_kept( array $keys, $base, $touched = null ) {
		if ( ! is_array( $base ) ) {
			return $keys;
		}
		$acted  = array();
		foreach ( is_array( $touched ) ? $touched : array() as $i ) {
			if ( is_numeric( $i ) ) {
				$acted[ (int) $i ] = true;
			}
		}
		$uid    = get_current_user_id();
		$raw    = $uid ? get_user_meta( $uid, 'minn_admin_overview_metrics', true ) : '';
		$stored = self::overview_metric_keys_clean( is_array( $raw ) ? $raw : get_option( 'minn_admin_overview_metric_defaults', array() ) );
		$base   = array_values( $base );
		foreach ( array_values( $keys ) as $i => $k ) {
			if ( isset( $acted[ $i ] ) ) {
				continue;
			}
			if ( isset( $base[ $i ], $stored[ $i ] ) && is_scalar( $base[ $i ] ) && is_scalar( $k ) && (string) $base[ $i ] === (string) $k ) {
				$keys[ $i ] = $stored[ $i ];
			}
		}
		return $keys;
	}

	/**
	 * POST minn-admin/v1/overview/metrics { keys, base? } — this user's Overview
	 * cards. An empty or null keys list clears the personal pick so the
	 * site default (or the built-in layout) shows again.
	 */
	public static function set_overview_metrics( WP_REST_Request $request ) {
		$uid = get_current_user_id();
		if ( $uid <= 0 ) {
			return new WP_Error( 'minn_admin_no_user', __( 'You must be signed in.', 'minn-admin' ), array( 'status' => 401 ) );
		}
		$json = $request->get_json_params();
		if ( ! is_array( $json ) || ! array_key_exists( 'keys', $json ) ) {
			return new WP_Error( 'minn_admin_bad_metrics', __( 'No metrics provided.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		$keys = $json['keys'];
		if ( null === $keys || ( is_array( $keys ) && ! $keys ) ) {
			delete_user_meta( $uid, 'minn_admin_overview_metrics' );
		} elseif ( ! is_array( $keys ) ) {
			return new WP_Error( 'minn_admin_bad_metrics', __( 'No metrics provided.', 'minn-admin' ), array( 'status' => 400 ) );
		} else {
			$clean = self::overview_metric_keys_clean( self::overview_metric_keys_kept( array_values( $keys ), $json['base'] ?? null, $json['touched'] ?? null ) );
			if ( $clean ) {
				update_user_meta( $uid, 'minn_admin_overview_metrics', $clean );
			} else {
				delete_user_meta( $uid, 'minn_admin_overview_metrics' );
			}
		}
		return rest_ensure_response( self::overview_metric_stored_layout() );
	}

	/**
	 * POST minn-admin/v1/overview/metric-defaults { keys, base? } — site-wide
	 * Overview cards for anyone without a personal pick. Does not rewrite
	 * existing user metas. Empty or null keys restores the built-in layout
	 * as the default.
	 */
	public static function set_overview_metric_defaults( WP_REST_Request $request ) {
		$json = $request->get_json_params();
		if ( ! is_array( $json ) || ! array_key_exists( 'keys', $json ) ) {
			return new WP_Error( 'minn_admin_bad_metrics', __( 'No metrics provided.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		$keys = $json['keys'];
		if ( null === $keys || ( is_array( $keys ) && ! $keys ) ) {
			delete_option( 'minn_admin_overview_metric_defaults' );
		} elseif ( ! is_array( $keys ) ) {
			return new WP_Error( 'minn_admin_bad_metrics', __( 'No metrics provided.', 'minn-admin' ), array( 'status' => 400 ) );
		} else {
			$clean = self::overview_metric_keys_clean( self::overview_metric_keys_kept( array_values( $keys ), $json['base'] ?? null, $json['touched'] ?? null ) );
			if ( $clean ) {
				update_option( 'minn_admin_overview_metric_defaults', $clean );
			} else {
				delete_option( 'minn_admin_overview_metric_defaults' );
			}
		}
		return rest_ensure_response( self::overview_metric_stored_layout() );
	}

	/**
	 * This calendar month's WooCommerce sales report. Same endpoint the
	 * Orders list summary uses (`wc/v3/reports/sales?period=month`). Inner
	 * permission_callback is preserved; a 15-minute transient keeps Overview
	 * from re-running the report on every dashboard paint.
	 */
	private static function wc_month_sales() {
		if ( ! function_exists( 'wc_rest_check_manager_permissions' )
			|| ! wc_rest_check_manager_permissions( 'reports', 'read' ) ) {
			return null;
		}
		$month = gmdate( 'Y-m' );
		$key   = 'minn_admin_wc_sales_' . $month;
		$hit   = get_transient( $key );
		if ( is_array( $hit ) && isset( $hit['total_sales'] ) ) {
			return $hit;
		}
		$req = new WP_REST_Request( 'GET', '/wc/v3/reports/sales' );
		$req->set_param( 'period', 'month' );
		try {
			$res = rest_do_request( $req );
		} catch ( Throwable $e ) {
			return null;
		}
		if ( $res->is_error() ) {
			return null;
		}
		$data = $res->get_data();
		$row  = ( is_array( $data ) && isset( $data[0] ) && is_array( $data[0] ) ) ? $data[0] : $data;
		if ( ! is_array( $row ) || ! isset( $row['total_sales'] ) ) {
			return null;
		}
		$out = array(
			'total_sales'   => $row['total_sales'],
			'net_sales'     => isset( $row['net_sales'] ) ? $row['net_sales'] : $row['total_sales'],
			'total_orders'  => isset( $row['total_orders'] ) ? (int) $row['total_orders'] : 0,
			'total_items'   => isset( $row['total_items'] ) ? (int) $row['total_items'] : 0,
			'average_sales' => isset( $row['average_sales'] ) ? $row['average_sales'] : 0,
		);
		set_transient( $key, $out, 15 * MINUTE_IN_SECONDS );
		return $out;
	}

	/**
	 * The Overview chart's Sales source: what sold on each of the store's
	 * days, summed into the chart's buckets.
	 *
	 * It asks WooCommerce's sales report's question (orders in its four
	 * statuses, by creation day in the store's time zone, totals without
	 * refunds taken off) but of the orders themselves. The report caches its
	 * queries for a day and clears them from a deferred job, so a new order
	 * reached the bar minutes after the list showed it. Each bar carries its
	 * local days and the statuses, so the Orders list it opens shows exactly
	 * the orders it counted.
	 *
	 * @return array|null { chart: [{label,value,orders,from,to}], total, orders, statuses }
	 */
	private static function wc_sales_chart( $bucket_days, $buckets ) {
		global $wpdb;
		if ( ! function_exists( 'wc_rest_check_manager_permissions' )
			|| ! wc_rest_check_manager_permissions( 'reports', 'read' ) ) {
			return null;
		}
		$statuses = array( 'completed', 'processing', 'on-hold', 'refunded' );
		$in       = "'wc-" . implode( "','wc-", $statuses ) . "'";
		$span     = $bucket_days * $buckets;
		$tz       = wp_timezone();
		$start    = new DateTimeImmutable( 'today', $tz );
		$start    = $start->modify( '-' . ( $span - 1 ) . ' days' );
		$end      = $start->modify( '+' . $span . ' days' );

		// Rows of [ local day, order count, sales ].
		$days = array();
		$hpos = class_exists( '\\Automattic\\WooCommerce\\Utilities\\OrderUtil' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		if ( $hpos ) {
			// The orders table keeps only GMT. Every time zone's offset is a
			// whole number of quarter hours, so a quarter-hour slot never
			// straddles two local days, and it bounds the rows a busy store
			// returns.
			$table = \Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore::get_orders_table_name();
			$utc   = new DateTimeZone( 'UTC' );
			$rows  = $wpdb->get_results(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from WooCommerce, status list literal.
					"SELECT LEFT( date_created_gmt, 13 ) AS h, FLOOR( MINUTE( date_created_gmt ) / 15 ) AS q, COUNT(*) AS n, SUM( total_amount ) AS t
					 FROM {$table}
					 WHERE type = 'shop_order' AND status IN ( {$in} )
					 AND date_created_gmt >= %s AND date_created_gmt < %s
					 GROUP BY h, q",
					$start->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
					$end->setTimezone( $utc )->format( 'Y-m-d H:i:s' )
				)
			);
			foreach ( (array) $rows as $r ) {
				$at = DateTimeImmutable::createFromFormat( 'Y-m-d H:i', $r->h . ':' . str_pad( (string) ( 15 * (int) $r->q ), 2, '0', STR_PAD_LEFT ), $utc );
				if ( $at ) {
					$days[] = array( $at->setTimezone( $tz )->format( 'Y-m-d' ), (int) $r->n, (float) $r->t );
				}
			}
		} else {
			// post_date is already the store's local time, and it is the
			// column WooCommerce's REST after/before compare against.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- status list literal.
					"SELECT DATE( p.post_date ) AS d, COUNT(*) AS n, SUM( m.meta_value ) AS t
					 FROM {$wpdb->posts} p
					 LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_order_total'
					 WHERE p.post_type = 'shop_order' AND p.post_status IN ( {$in} )
					 AND p.post_date >= %s AND p.post_date < %s
					 GROUP BY d",
					$start->format( 'Y-m-d H:i:s' ),
					$end->format( 'Y-m-d H:i:s' )
				)
			);
			foreach ( (array) $rows as $r ) {
				$days[] = array( (string) $r->d, (int) $r->n, (float) $r->t );
			}
		}

		$series = array_fill( 0, $buckets, array( 'sales' => 0.0, 'orders' => 0 ) );
		$total  = 0.0;
		$orders = 0;
		foreach ( $days as $row ) {
			$at = DateTimeImmutable::createFromFormat( '!Y-m-d', $row[0], $tz );
			if ( ! $at ) {
				continue;
			}
			// Rounded, because a day with a DST change is not 24 hours long.
			$i = (int) round( ( $at->getTimestamp() - $start->getTimestamp() ) / DAY_IN_SECONDS );
			if ( $i < 0 || $i >= $span ) {
				continue;
			}
			$b = (int) floor( $i / $bucket_days );
			$series[ $b ]['orders'] += $row[1];
			$series[ $b ]['sales']  += $row[2];
			$orders                 += $row[1];
			$total                  += $row[2];
		}

		$chart = array();
		foreach ( $series as $b => $bucket ) {
			$from  = $start->modify( '+' . ( $b * $bucket_days ) . ' days' );
			$to    = $from->modify( '+' . ( $bucket_days - 1 ) . ' days' );
			$label = 1 === $bucket_days
				? wp_date( 'M j, Y', $from->getTimestamp() )
				/* translators: %s: the date the week starts on (e.g. "Jun 3, 2026"). */
				: sprintf( __( 'Week of %s', 'minn-admin' ), wp_date( 'M j, Y', $from->getTimestamp() ) );
			$chart[] = array(
				'label'  => $label,
				'value'  => round( $bucket['sales'], 2 ),
				'orders' => $bucket['orders'],
				'from'   => $from->format( 'Y-m-d' ),
				'to'     => $to->format( 'Y-m-d' ),
			);
		}
		return array(
			'chart'    => $chart,
			'total'    => self::wc_money( $total ),
			'orders'   => $orders,
			'statuses' => $statuses,
		);
	}

	/**
	 * A money string for Overview cards: currency symbol plus a compact
	 * number (no decimals when the amount is whole), the symbol where the
	 * store's currency position puts it.
	 */
	private static function wc_money( $n ) {
		$n   = (float) $n;
		$dec = ( abs( $n - round( $n ) ) < 0.005 ) ? 0 : 2;
		$num = number_format_i18n( abs( $n ), $dec );
		if ( ! function_exists( 'get_woocommerce_currency_symbol' ) ) {
			return ( $n < 0 ? '-' : '' ) . '$' . $num;
		}
		$money = sprintf( get_woocommerce_price_format(), get_woocommerce_currency_symbol(), $num );
		return ( $n < 0 ? '-' : '' ) . html_entity_decode( $money, ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Count of orders in every registered WooCommerce status. HPOS-safe via
	 * wc_orders_count(); those counters are cached by WooCommerce.
	 */
	private static function wc_orders_total() {
		if ( ! function_exists( 'wc_orders_count' ) || ! function_exists( 'wc_get_order_statuses' ) ) {
			return 0;
		}
		$n = 0;
		foreach ( array_keys( wc_get_order_statuses() ) as $slug ) {
			$n += (int) wc_orders_count( preg_replace( '/^wc-/', '', $slug ) );
		}
		return $n;
	}

	/**
	 * The events behind one activity-chart bar: posts/pages published and
	 * comments received in the (from, to] GMT window the overview handed out.
	 */
	/**
	 * Traffic chart bar drill-down: top pages (and optional referrers) for a
	 * date window. Providers answer the `minn_admin_traffic_day` filter with
	 * { source, pages:[{title,path,url?,postId?,visitors,pageviews}],
	 *   referrers?:[{label,visitors,pageviews}], adminUrl? }.
	 * First non-null wins, same priority convention as minn_admin_traffic.
	 */
	public static function overview_traffic_day( WP_REST_Request $request ) {
		$from = $request['from'];
		$to   = $request['to'];
		if ( $from > $to ) {
			return new WP_Error( 'bad_range', __( 'from must be on or before to.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		// Cap the window so a bad client can't ask for years of aggregation.
		$span = (int) ( ( strtotime( $to . ' UTC' ) - strtotime( $from . ' UTC' ) ) / DAY_IN_SECONDS ) + 1;
		if ( $span > 31 ) {
			return new WP_Error( 'range_too_long', __( 'Pick a window of 31 days or fewer.', 'minn-admin' ), array( 'status' => 400 ) );
		}

		/**
		 * Traffic day detail for the Overview chart drill-down.
		 *
		 * @param array|null $data Existing answer (return early when non-null).
		 * @param string     $from Inclusive Y-m-d start.
		 * @param string     $to   Inclusive Y-m-d end.
		 */
		// Same reporting gate as the overview card this drills into, or the
		// per-page paths and referrers would still be a Contributor read.
		$data = apply_filters( 'minn_admin_traffic_cap', current_user_can( 'manage_options' ) )
			? apply_filters( 'minn_admin_traffic_day', null, $from, $to )
			: null;
		if ( ! is_array( $data ) ) {
			return rest_ensure_response(
				array(
					'source'    => '',
					'pages'     => array(),
					'referrers' => array(),
					'adminUrl'  => '',
				)
			);
		}
		$pages = array();
		foreach ( (array) ( $data['pages'] ?? array() ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$pages[] = array(
				'title'     => isset( $row['title'] ) ? (string) $row['title'] : '',
				'path'      => isset( $row['path'] ) ? (string) $row['path'] : '',
				'url'       => isset( $row['url'] ) ? esc_url_raw( (string) $row['url'] ) : '',
				'postId'    => isset( $row['postId'] ) ? (int) $row['postId'] : 0,
				'visitors'  => isset( $row['visitors'] ) ? (int) $row['visitors'] : 0,
				'pageviews' => isset( $row['pageviews'] ) ? (int) $row['pageviews'] : 0,
			);
		}
		$referrers = array();
		foreach ( (array) ( $data['referrers'] ?? array() ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$referrers[] = array(
				'label'     => isset( $row['label'] ) ? (string) $row['label'] : '',
				'visitors'  => isset( $row['visitors'] ) ? (int) $row['visitors'] : 0,
				'pageviews' => isset( $row['pageviews'] ) ? (int) $row['pageviews'] : 0,
			);
		}
		return rest_ensure_response(
			array(
				'source'    => isset( $data['source'] ) ? (string) $data['source'] : '',
				'pages'     => $pages,
				'referrers' => $referrers,
				'adminUrl'  => isset( $data['adminUrl'] ) ? esc_url_raw( (string) $data['adminUrl'] ) : '',
			)
		);
	}

	/**
	 * What the Overview counts as writing: posts, pages and the custom types Minn
	 * lists as content, as post type => REST base. A site writing in a custom
	 * type otherwise looks empty on its own dashboard. Stores and builders keep
	 * their own screens, the same set the Content view leaves out.
	 *
	 * @return array<string, string>
	 */
	private static function overview_content_types() {
		$out  = array( 'post' => 'posts', 'page' => 'pages' );
		$skip = array( 'attachment', 'product', 'product_variation', 'shop_coupon', 'shop_subscription', 'elementor_library', 'e-floating-buttons', 'e-landing-page', 'jet-theme-core', 'jet-engine', 'jet-menu' );
		foreach ( get_post_types( array( 'public' => true, 'show_in_rest' => true, '_builtin' => false ), 'objects' ) as $pt ) {
			$base = $pt->rest_base ? $pt->rest_base : $pt->name;
			if ( ! in_array( $pt->name, $skip, true ) && false === strpos( $base, '/' ) ) {
				$out[ $pt->name ] = $base;
			}
		}
		return $out;
	}

	/**
	 * Those types as a quoted list for an IN clause.
	 *
	 * @param array<string, string> $types post type => REST base.
	 * @return string
	 */
	private static function overview_types_sql( $types ) {
		return implode( ',', array_map( static function ( $name ) {
			return "'" . esc_sql( $name ) . "'";
		}, array_keys( $types ) ) );
	}

	public static function overview_activity( WP_REST_Request $request ) {
		global $wpdb;

		$from  = $request['from'];
		$to    = $request['to'];
		$items = array();

		$activity_types     = self::overview_content_types();
		$activity_types_sql = self::overview_types_sql( $activity_types );

		$posts = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_title, post_type, post_author, post_date_gmt FROM {$wpdb->posts}
				 WHERE post_status = 'publish' AND post_type IN ({$activity_types_sql})
				 AND post_date_gmt > %s AND post_date_gmt <= %s
				 ORDER BY post_date_gmt DESC LIMIT 100",
				$from,
				$to
			)
		);
		foreach ( $posts as $p ) {
			$author  = get_the_author_meta( 'display_name', (int) $p->post_author );
			// Titles carry HTML entities; the client escapes, so decode here.
			$title   = html_entity_decode( $p->post_title ?: __( '(no title)', 'minn-admin' ), ENT_QUOTES );
			$items[] = array(
				'kind'  => 'post',
				'id'    => (int) $p->ID,
				'type'  => isset( $activity_types[ $p->post_type ] ) ? $activity_types[ $p->post_type ] : 'posts',
				/* translators: 1: author display name, 2: post title. */
				'text'  => sprintf( __( '%1$s published “%2$s”', 'minn-admin' ), $author ?: __( 'Someone', 'minn-admin' ), $title ),
				'time'  => strtotime( $p->post_date_gmt . ' UTC' ),
				'color' => 'green',
			);
		}

		// Same gate the overview feed applies: unapproved, spam and trashed
		// rows are moderation-queue data and carry the commenter's name, so
		// they only appear for someone who can act on them. Without this the
		// drill-down let a Contributor, who has no comment screen at all, walk
		// the moderation queue through the chart.
		$approved_only = ! current_user_can( 'moderate_comments' );
		$comment_where = $approved_only ? " AND comment_approved = '1'" : '';
		$comments      = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- literal fragment chosen above.
				// comment_type is not decoration. A hardcoded query runs no
				// comments_clauses filters, so the layer plugins use to keep
				// their own rows out of comment feeds never runs: WooCommerce
				// order notes and Action Scheduler logs are comments, and
				// WooCommerce's source says outright that it relies on a
				// dashboard's read_post check to cover the queries it cannot
				// filter. Ask for real comments, and gate every row below.
				// LIMIT over-fetches because that gate drops rows after the
				// database has counted them.
				"SELECT comment_ID, comment_author, comment_post_ID, comment_date_gmt, comment_approved FROM {$wpdb->comments}
				 WHERE comment_date_gmt > %s AND comment_date_gmt <= %s{$comment_where}
				 AND comment_type IN ( '', 'comment' )
				 ORDER BY comment_date_gmt DESC LIMIT 300",
				$from,
				$to
			)
		);
		foreach ( $comments as $c ) {
			if ( ! self::comment_row_visible( $c->comment_post_ID ) ) {
				continue;
			}
			$pending = '0' === $c->comment_approved;
			$items[] = array(
				'kind'  => 'comment',
				'id'    => (int) $c->comment_ID,
				'text'  => sprintf(
					$pending
						/* translators: 1: comment author name, 2: post title. */
						? __( 'Comment from %1$s awaiting moderation on “%2$s”', 'minn-admin' )
						/* translators: 1: comment author name, 2: post title. */
						: __( '%1$s commented on “%2$s”', 'minn-admin' ),
					$c->comment_author ? $c->comment_author : __( 'Anonymous', 'minn-admin' ),
					html_entity_decode( get_the_title( (int) $c->comment_post_ID ) ?: __( '(no title)', 'minn-admin' ), ENT_QUOTES )
				),
				'time'  => strtotime( $c->comment_date_gmt . ' UTC' ),
				'color' => $pending ? 'amber' : 'blue',
			);
		}

		usort( $items, function ( $a, $b ) {
			return $b['time'] - $a['time'];
		} );
		$items = array_slice( $items, 0, 100 );
		foreach ( $items as &$item ) {
			$item['ago'] = sprintf( /* translators: %s: human-readable time difference (e.g. "5 mins"). */ __( '%s ago', 'minn-admin' ), human_time_diff( $item['time'] ) );
		}

		return rest_ensure_response( array( 'items' => $items ) );
	}

	/**
	 * Theme page templates for a post type — the classic `Template Name:`
	 * headers (plus anything added via the theme_page_templates filter). Core
	 * REST validates the `template` field against this list but never exposes
	 * it, so the editor's picker needs its own endpoint.
	 */
	public static function page_templates( WP_REST_Request $request ) {
		$type      = sanitize_key( $request['type'] );
		$templates = wp_get_theme()->get_page_templates( null, $type );
		asort( $templates );
		$out = array();
		foreach ( $templates as $file => $name ) {
			$out[] = array(
				'file' => $file,
				'name' => $name,
			);
		}
		return rest_ensure_response( array( 'templates' => $out ) );
	}

	/**
	 * Restore a trashed post — core wp/v2 has no untrash, so Minn provides one.
	 * wp_untrash_post lands on draft by default (core behavior since 5.6).
	 */
	/**
	 * Whether a post is content someone edits on a screen. Internal types
	 * (privacy requests, changesets) map to ordinary post caps, so an Editor
	 * passes edit_post and delete_post on them; Minn's per-post routes answer
	 * only for types with an admin screen and a REST base, as its lists and
	 * editor do.
	 *
	 * @param WP_Post|null $post Post.
	 * @return bool
	 */
	private static function screen_type( $post ) {
		$type = $post ? get_post_type_object( $post->post_type ) : null;
		return $type && ! empty( $type->show_ui ) && ! empty( $type->show_in_rest );
	}

	public static function restore_post( WP_REST_Request $request ) {
		$id   = (int) Minn_Admin::path_param( $request );
		$post = get_post( $id );
		if ( ! $post || ! self::screen_type( $post ) ) {
			return new WP_Error( 'not_found', __( 'Post not found.', 'minn-admin' ), array( 'status' => 404 ) );
		}
		if ( 'trash' !== $post->post_status ) {
			return new WP_Error( 'not_trashed', __( 'That post is not in the trash.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		// Same capability wp-admin's own untrash link requires.
		if ( ! current_user_can( 'delete_post', $id ) ) {
			return new WP_Error( 'forbidden', __( 'You are not allowed to restore this item.', 'minn-admin' ), array( 'status' => 403 ) );
		}
		if ( ! wp_untrash_post( $id ) ) {
			return new WP_Error( 'restore_failed', __( 'Could not restore the item.', 'minn-admin' ), array( 'status' => 500 ) );
		}
		return rest_ensure_response(
			array(
				'restored' => true,
				'status'   => get_post_status( $id ),
			)
		);
	}

	/**
	 * Reject a write from a session whose edit lock was taken over — the
	 * server-side half of conflict safety. The client's 30s lock refresh
	 * detects a takeover eventually; this closes the blind window in between
	 * by failing the save itself with a 409 the client turns into the
	 * taken-over UI. Only fires when the request carries our header.
	 */
	/**
	 * See init(): number_format_i18n output carries a literal `&nbsp;` on
	 * space-separated locales. One filter here fixes every call site (the
	 * overview stats, the DB browser, every adapter status card) at once.
	 */
	public static function arm_plain_numbers( $response, $handler, $request ) {
		if ( 0 === strpos( $request->get_route(), '/' . self::NS . '/' ) ) {
			add_filter( 'number_format_i18n', array( __CLASS__, 'decode_formatted_number' ) );
		}
		return $response;
	}

	public static function decode_formatted_number( $formatted ) {
		return false === strpos( (string) $formatted, '&' )
			? $formatted
			: html_entity_decode( (string) $formatted, ENT_QUOTES, 'UTF-8' );
	}

	public static function guard_locked_save( $response, $handler, $request ) {
		if ( null !== $response ) {
			return $response;
		}
		$id = (int) $request->get_header( 'X-Minn-Expect-Lock' );
		if ( ! $id || ! in_array( $request->get_method(), array( 'POST', 'PUT', 'PATCH' ), true ) ) {
			return $response;
		}
		// This filter runs before permission callbacks — gate on edit_post so
		// lock-holder identities never leak to callers who couldn't open the
		// editor in the first place (core's own auth still runs after us).
		if ( ! get_post( $id ) || ! current_user_can( 'edit_post', $id ) ) {
			return $response;
		}
		require_once ABSPATH . 'wp-admin/includes/post.php';
		$other = wp_check_post_lock( $id );
		if ( ! $other ) {
			return $response;
		}
		$user = get_userdata( $other );
		$name = $user ? $user->display_name : __( 'Someone else', 'minn-admin' );
		return new WP_Error(
			'minn_locked',
			/* translators: %s: display name of the user who now holds the edit lock. */
			sprintf( __( '%s took over editing. Your copy was not saved.', 'minn-admin' ), $name ),
			array(
				'status' => 409,
				'holder' => array(
					'id'     => $other,
					'name'   => $name,
					'avatar' => get_avatar_url( $other, array( 'size' => 96 ) ),
				),
			)
		);
	}

	/**
	 * Acquire or refresh the edit lock. Uses core's lock primitives (150s
	 * window by default, refreshed by wp-admin's heartbeat every 15s and by
	 * Minn every 30s) so both admins honor the same lock. When someone else
	 * holds a fresh lock and take_over wasn't asked for, returns who — taking
	 * over is just setting the lock to us, same as wp-admin's takeover.
	 */
	public static function lock_post( WP_REST_Request $request ) {
		$id   = (int) Minn_Admin::path_param( $request );
		$post = get_post( $id );
		if ( ! $post || ! self::screen_type( $post ) ) {
			return new WP_Error( 'not_found', __( 'Post not found.', 'minn-admin' ), array( 'status' => 404 ) );
		}
		if ( ! current_user_can( 'edit_post', $id ) ) {
			return new WP_Error( 'forbidden', __( 'You are not allowed to edit this item.', 'minn-admin' ), array( 'status' => 403 ) );
		}
		require_once ABSPATH . 'wp-admin/includes/post.php';
		$other = wp_check_post_lock( $id );
		if ( $other && empty( $request['take_over'] ) ) {
			$user = get_userdata( $other );
			return rest_ensure_response(
				array(
					'acquired' => false,
					'holder'   => array(
						'id'     => $other,
						'name'   => $user ? $user->display_name : __( 'Someone', 'minn-admin' ),
						'avatar' => get_avatar_url( $other, array( 'size' => 96 ) ),
					),
				)
			);
		}
		wp_set_post_lock( $id );
		return rest_ensure_response( array( 'acquired' => true ) );
	}

	/**
	 * Release the edit lock — but only our own. A stale release arriving after
	 * someone else took over (a beacon from a closing tab) must not free THEIR
	 * lock.
	 */
	public static function unlock_post( WP_REST_Request $request ) {
		$id   = (int) Minn_Admin::path_param( $request );
		$post = get_post( $id );
		if ( ! $post || ! self::screen_type( $post ) ) {
			return new WP_Error( 'not_found', __( 'Post not found.', 'minn-admin' ), array( 'status' => 404 ) );
		}
		if ( ! current_user_can( 'edit_post', $id ) ) {
			return new WP_Error( 'forbidden', __( 'You are not allowed to edit this item.', 'minn-admin' ), array( 'status' => 403 ) );
		}
		$lock  = (string) get_post_meta( $id, '_edit_lock', true );
		$parts = explode( ':', $lock );
		if ( ! empty( $parts[1] ) && (int) $parts[1] === get_current_user_id() ) {
			delete_post_meta( $id, '_edit_lock' );
		}
		return rest_ensure_response( array( 'unlocked' => true ) );
	}

	private static function greeting() {
		$hour = (int) current_time( 'G' );
		if ( $hour < 12 ) {
			return __( 'Good morning', 'minn-admin' );
		}
		if ( $hour < 17 ) {
			return __( 'Good afternoon', 'minn-admin' );
		}
		return __( 'Good evening', 'minn-admin' );
	}

	/**
	 * Total size of the uploads directory, cached for 12 hours.
	 *
	 * The walk is a full pass over the media library, seconds on a large
	 * one, and the dashboard that asks for it is open to every Contributor.
	 * So a cold cache is only ever filled by an administrator's request,
	 * one walk runs at a time, and a walk that outlives its budget stops
	 * and records what it counted so far as a floor. Everyone else reads
	 * the cache or gets nothing to show.
	 *
	 * @return array|null { bytes, partial } or null when nothing is known.
	 */
	private static function uploads_size() {
		$cached = get_transient( 'minn_admin_uploads_size' );
		if ( is_array( $cached ) && isset( $cached['bytes'] ) ) {
			return $cached;
		}
		if ( false !== $cached ) {
			// The pre-budget shape: a bare byte count.
			return array( 'bytes' => (int) $cached, 'partial' => false );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return null;
		}
		$lock = 'minn_admin_uploads_size_lock';
		if ( ! add_option( $lock, time(), '', false ) ) {
			if ( (int) get_option( $lock ) > time() - 2 * MINUTE_IN_SECONDS ) {
				return null; // another request is walking
			}
			update_option( $lock, time(), false );
		}
		$uploads = wp_get_upload_dir();
		$size    = 0;
		$partial = false;
		$budget  = microtime( true ) + (float) apply_filters( 'minn_admin_uploads_size_budget', 4.0 );
		// On a network the main site's uploads folder also holds every
		// subsite's files under sites/; core's get_dirsize() leaves them out
		// of the main site's figure, and so does this.
		$exclude = is_multisite() && is_main_site() ? wp_normalize_path( untrailingslashit( $uploads['basedir'] ) . '/sites' ) : '';
		if ( is_dir( $uploads['basedir'] ) ) {
			try {
				$dir = new RecursiveDirectoryIterator( $uploads['basedir'], FilesystemIterator::SKIP_DOTS );
				if ( '' !== $exclude ) {
					$dir = new RecursiveCallbackFilterIterator( $dir, function ( $file ) use ( $exclude ) {
						return wp_normalize_path( $file->getPathname() ) !== $exclude;
					} );
				}
				$iterator = new RecursiveIteratorIterator(
					$dir,
					RecursiveIteratorIterator::LEAVES_ONLY,
					RecursiveIteratorIterator::CATCH_GET_CHILD
				);
				$n = 0;
				foreach ( $iterator as $file ) {
					$size += (int) $file->getSize();
					if ( 0 === ( ++$n % 200 ) && microtime( true ) > $budget ) {
						$partial = true;
						break;
					}
				}
			} catch ( \Throwable $e ) {
				$partial = true;
			}
		}
		$out = array( 'bytes' => $size, 'partial' => $partial );
		set_transient( 'minn_admin_uploads_size', $out, ( $partial ? 1 : 12 ) * HOUR_IN_SECONDS );
		delete_option( $lock );
		return $out;
	}

	/** The "N used" line for the Media stat card, or '' when the size is not known. */
	private static function uploads_size_label() {
		$size = self::uploads_size();
		if ( null === $size ) {
			return '';
		}
		$formatted = size_format( $size['bytes'], 1 );
		return $size['partial']
			/* translators: %s: disk space used by uploads, already formatted. */
			? sprintf( __( 'over %s used', 'minn-admin' ), $formatted )
			/* translators: %s: disk space used by uploads, already formatted. */
			: sprintf( __( '%s used', 'minn-admin' ), $formatted );
	}

	/**
	 * Notification feed: pending comments, recent comments, plugin/core updates.
	 */
	/**
	 * Consolidated boot payload — the app's startup burst was ~9 parallel
	 * REST requests, each paying a full WordPress bootstrap (on shared
	 * hosting with a few FPM workers they serialize into seconds of
	 * trickling panels). This aggregates them into one request by
	 * dispatching each section through its existing route internally.
	 *
	 * A section the user cannot read (or whose provider errors) is simply
	 * ABSENT from the response — the client falls back to its per-section
	 * capability gates and standalone loads, so a transient failure here
	 * degrades to exactly the old behavior.
	 *
	 * @return array Sections keyed for the client's cache seeding.
	 */
	public static function boot_status() {
		$sub = function ( $path, $params = array() ) {
			$req = new WP_REST_Request( 'GET', $path );
			foreach ( $params as $k => $v ) {
				$req->set_param( $k, $v );
			}
			$res = rest_do_request( $req );
			return ( $res instanceof WP_REST_Response && ! $res->is_error() ) ? $res : null;
		};
		$total = function ( $res ) {
			$h = $res ? $res->get_headers() : array();
			return isset( $h['X-WP-Total'] ) ? (int) $h['X-WP-Total'] : null;
		};

		$out = array();

		$res = $sub( '/' . self::NS . '/notifications' );
		if ( $res ) {
			$out['notifications'] = $res->get_data();
		}

		$res = $sub( '/' . self::NS . '/core' );
		if ( $res ) {
			$out['core'] = $res->get_data();
		}

		if ( current_user_can( 'activate_plugins' ) ) {
			$res = $sub( '/wp/v2/plugins' );
			if ( $res ) {
				$out['plugins'] = $res->get_data();
			}
			$res = $sub( '/' . self::NS . '/plugin-updates' );
			if ( $res ) {
				$out['pluginUpdates'] = $res->get_data();
			}
			$res = $sub( '/' . self::NS . '/plugin-meta' );
			if ( $res ) {
				$out['pluginMeta'] = $res->get_data();
			}
		}

		// Slimmed to what the client's type map keeps; context=edit drops
		// types the user cannot edit, same as the standalone fetch. (The
		// rule-of-the-house "_fields breaks wp/v2/types over HTTP" doesn't
		// bite here: no _fields, and the slimming is plain PHP.)
		$res = $sub( '/wp/v2/types', array( 'context' => 'edit' ) );
		if ( $res ) {
			$types = array();
			foreach ( (array) $res->get_data() as $t ) {
				$t      = (array) $t;
				$labels = (array) ( $t['labels'] ?? array() );
				$types[] = array(
					'slug'         => $t['slug'] ?? '',
					'rest_base'    => $t['rest_base'] ?? '',
					'name'         => $t['name'] ?? '',
					'viewable'     => ! empty( $t['viewable'] ),
					// The create path (GH #26) derives a blank document's
					// sidebar controls and the + New menu noun from these —
					// a seed without them would gate every control off.
					'labels'       => array( 'singular_name' => $labels['singular_name'] ?? '' ),
					'supports'     => (array) ( $t['supports'] ?? array() ),
					'hierarchical' => ! empty( $t['hierarchical'] ),
					// Its REST taxonomies: none spares the editor a lookup.
					'taxonomies'   => array_values( (array) ( $t['taxonomies'] ?? array() ) ),
				);
			}
			$out['types'] = $types;
		}

		if ( Minn_Admin::comments_enabled() ) {
			$res = $sub(
				'/wp/v2/comments',
				array(
					'status'   => 'hold',
					'per_page' => 1,
					'_fields'  => 'id',
				)
			);
			$pending = $total( $res );
			if ( null !== $pending ) {
				$out['pendingComments'] = $pending;
			}
		}

		if ( class_exists( 'WooCommerce' ) && current_user_can( 'edit_shop_orders' ) ) {
			$orders = array(
				'month'      => null,
				'processing' => null,
			);
			$res = $sub( '/wc/v3/reports/sales', array( 'period' => 'month' ) );
			if ( $res ) {
				$d               = $res->get_data();
				$orders['month'] = ( is_array( $d ) && isset( $d[0] ) ) ? $d[0] : null;
			}
			$orders['processing'] = $total(
				$sub(
					'/wc/v3/orders',
					array(
						'status'   => 'processing',
						'per_page' => 1,
						'_fields'  => 'id',
					)
				)
			);
			$out['orders'] = $orders;
		}

		return $out;
	}

	public static function notifications() {
		$read_at = (int) get_user_meta( get_current_user_id(), 'minn_admin_notif_read_at', true );
		$items   = array();

		if ( current_user_can( 'moderate_comments' ) ) {
			foreach ( get_comments( array( 'status' => 'hold', 'number' => 5 ) ) as $c ) {
				if ( ! self::comment_row_visible( $c->comment_post_ID ) ) {
					continue;
				}
				$items[] = array(
					'id'    => 'comment-' . $c->comment_ID,
					'kind'  => 'comments',
					'icon'  => '💬',
					'title' => sprintf( 'New comment from %s awaiting moderation on “%s”', $c->comment_author ?: 'Anonymous', get_the_title( $c->comment_post_ID ) ),
					'time'  => strtotime( $c->comment_date_gmt . ' UTC' ),
				);
			}
		}
		foreach ( get_comments( array( 'status' => 'approve', 'number' => 3 ) ) as $c ) {
			if ( ! self::comment_row_visible( $c->comment_post_ID ) ) {
				continue;
			}
			$items[] = array(
				'id'    => 'comment-' . $c->comment_ID,
				'kind'  => 'comments',
				'icon'  => '💬',
				'title' => sprintf( '%s commented on “%s”', $c->comment_author ?: 'Anonymous', get_the_title( $c->comment_post_ID ) ),
				'time'  => strtotime( $c->comment_date_gmt . ' UTC' ),
			);
		}

		if ( current_user_can( 'update_plugins' ) ) {
			$updates = get_site_transient( 'update_plugins' );
			$checked = $updates && ! empty( $updates->last_checked ) ? (int) $updates->last_checked : time();
			// real_plugin_updates: the transient's stale already-installed
			// offers never become notification rows.
			$real = self::real_plugin_updates();
			if ( $real ) {
				$all_plugins = get_plugins();
				foreach ( $real as $file => $data ) {
					$name    = isset( $all_plugins[ $file ]['Name'] ) ? $all_plugins[ $file ]['Name'] : $file;
					$items[] = array(
						'id'     => 'plugin-' . $file . '-' . $data->new_version,
						'kind'   => 'updates',
						'icon'   => '⬆',
						/* translators: 1: plugin name, 2: version number. */
						'title'  => sprintf( __( '%1$s %2$s is available to install', 'minn-admin' ), $name, $data->new_version ),
						'time'   => $checked,
						// Client renders an in-row Update button from this.
						'update' => array(
							'type'    => 'plugin',
							'plugin'  => $file,
							'version' => $data->new_version,
							'name'    => $name,
						),
					);
				}
			}
		}

		// Language packs are counted, not listed: core offers one button for
		// all of them, and a row per plugin translation would bury everything
		// else in the panel.
		$lang_count = self::translation_update_count();
		if ( $lang_count ) {
			$items[] = array(
				'id'     => 'translations-' . $lang_count,
				'kind'   => 'updates',
				'icon'   => '⬆',
				'title'  => sprintf(
					/* translators: %d: how many translation packs have an update waiting. */
					_n(
						'%d translation is available to update',
						'%d translations are available to update',
						$lang_count,
						'minn-admin'
					),
					$lang_count
				),
				'time'   => time(),
				'update' => array(
					'type'  => 'translations',
					'count' => $lang_count,
				),
			);
		}

		if ( current_user_can( 'update_themes' ) ) {
			$tupdates = get_site_transient( 'update_themes' );
			$tchecked = $tupdates && ! empty( $tupdates->last_checked ) ? (int) $tupdates->last_checked : time();
			$treal    = self::real_theme_updates();
			if ( $treal ) {
				foreach ( $treal as $stylesheet => $data ) {
					$theme   = wp_get_theme( $stylesheet );
					$ver     = is_array( $data ) ? ( $data['new_version'] ?? '' ) : '';
					$tname   = $theme->exists() ? $theme->get( 'Name' ) : $stylesheet;
					$items[] = array(
						'id'     => 'theme-' . $stylesheet . '-' . $ver,
						'kind'   => 'updates',
						'icon'   => '⬆',
						/* translators: 1: theme name, 2: version number. */
						'title'  => sprintf( __( '%1$s theme %2$s is available to install', 'minn-admin' ), $tname, $ver ),
						'time'   => $tchecked,
						'update' => array(
							'type'       => 'theme',
							'stylesheet' => $stylesheet,
							'version'    => $ver,
							'name'       => $tname,
						),
					);
				}
			}
		}

		if ( current_user_can( 'update_core' ) ) {
			$core = get_site_transient( 'update_core' );
			if ( $core && ! empty( $core->updates ) && 'upgrade' === $core->updates[0]->response ) {
				$items[] = array(
					'id'     => 'core-' . $core->updates[0]->version,
					'kind'   => 'system',
					'icon'   => '🛡',
					/* translators: %s: WordPress version number. */
					'title'  => sprintf( __( 'WordPress %s is available', 'minn-admin' ), $core->updates[0]->version ),
					'time'   => (int) $core->last_checked,
					'update' => array(
						'type'    => 'core',
						'version' => $core->updates[0]->version,
						'name'    => 'WordPress',
					),
				);
			}
			// When core auto-updated itself (minor releases do, within hours),
			// say so — otherwise an update nag the user saw in wp-admin just
			// vanishes with no explanation.
			$auto = get_option( 'auto_core_update_notified' );
			if ( is_array( $auto ) && 'success' === ( $auto['type'] ?? '' ) && ! empty( $auto['version'] )
				&& ( time() - (int) ( $auto['timestamp'] ?? 0 ) ) < 14 * DAY_IN_SECONDS ) {
				$items[] = array(
					'id'    => 'core-auto-' . $auto['version'],
					'kind'  => 'system',
					'icon'  => '🛡',
					/* translators: %s: WordPress version number. */
					'title' => sprintf( __( 'WordPress updated itself to %s', 'minn-admin' ), $auto['version'] ),
					'time'  => (int) $auto['timestamp'],
				);
			}
		}

		// Extracted admin notices (class-minn-admin-notices.php) — captured
		// per user, so capability gating already happened inside the
		// plugins' own callbacks at capture time.
		foreach ( Minn_Admin_Notices::items_for_user() as $n ) {
			$items[] = $n;
		}

		if ( current_user_can( 'list_users' ) ) {
			$users = get_users(
				array(
					'orderby'    => 'registered',
					'order'      => 'DESC',
					'number'     => 2,
					'date_query' => array( array( 'after' => '7 days ago' ) ),
				)
			);
			foreach ( $users as $u ) {
				$items[] = array(
					'id'    => 'user-' . $u->ID,
					'kind'  => 'system',
					'icon'  => '👤',
					/* translators: %s: the new user's display name. */
					'title' => sprintf( __( 'New user registered: %s', 'minn-admin' ), $u->display_name ),
					'time'  => strtotime( $u->user_registered . ' UTC' ),
				);
			}
		}

		usort( $items, function ( $a, $b ) {
			return $b['time'] - $a['time'];
		} );

		$read_ids = get_user_meta( get_current_user_id(), 'minn_admin_notif_read_ids', true );
		$read_ids = is_array( $read_ids ) ? $read_ids : array();

		$today = strtotime( 'today', current_time( 'timestamp' ) ) - (int) ( get_option( 'gmt_offset' ) * HOUR_IN_SECONDS );
		foreach ( $items as &$item ) {
			$item['unread'] = $item['time'] > $read_at && ! in_array( $item['id'], $read_ids, true );
			$item['group']  = $item['time'] >= $today ? __( 'Today', 'minn-admin' ) : __( 'Earlier', 'minn-admin' );
			$item['ago']    = sprintf( /* translators: %s: human-readable time difference (e.g. "5 mins"). */ __( '%s ago', 'minn-admin' ), human_time_diff( $item['time'] ) );
		}

		return rest_ensure_response( array( 'items' => $items ) );
	}

	/**
	 * Mark one notification read (body: {id}) or everything read (no id).
	 */
	public static function notifications_read( WP_REST_Request $request ) {
		$uid = get_current_user_id();
		$id  = sanitize_text_field( (string) $request->get_param( 'id' ) );
		if ( $id ) {
			$ids   = get_user_meta( $uid, 'minn_admin_notif_read_ids', true );
			$ids   = is_array( $ids ) ? $ids : array();
			$ids[] = $id;
			update_user_meta( $uid, 'minn_admin_notif_read_ids', array_slice( array_unique( $ids ), -200 ) );
		} else {
			update_user_meta( $uid, 'minn_admin_notif_read_at', time() );
			delete_user_meta( $uid, 'minn_admin_notif_read_ids' );
		}
		return rest_ensure_response( array( 'ok' => true ) );
	}

	/**
	 * Map of plugin_file => new_version for available updates.
	 */
	/**
	 * The update_plugins transient serves STALE offers routinely — an update
	 * installed elsewhere (WP-CLI, wp-admin, an auto-update) leaves the old
	 * offer in `response` until the next refresh, and wp-admin's screens
	 * paper over it by refreshing on load. Validate every offer against the
	 * LIVE plugin headers — never the transient's own `checked` map, which
	 * is exactly the part that goes stale — and drop satisfied offers plus
	 * rows for plugins that no longer exist.
	 */
	public static function real_plugin_updates() {
		$updates = get_site_transient( 'update_plugins' );
		$out     = array();
		if ( ! $updates || empty( $updates->response ) ) {
			return $out;
		}
		$all = self::all_plugins();
		foreach ( $updates->response as $file => $data ) {
			$new = isset( $data->new_version ) ? (string) $data->new_version : '';
			if ( '' === $new || ! isset( $all[ $file ] ) ) {
				continue;
			}
			$installed = (string) ( $all[ $file ]['Version'] ?? '' );
			if ( '' !== $installed && version_compare( $installed, $new, '>=' ) ) {
				continue;
			}
			$out[ $file ] = $data;
		}
		return $out;
	}

	/** Same staleness gate for themes, against the live stylesheet headers. */
	public static function real_theme_updates() {
		$updates = get_site_transient( 'update_themes' );
		$out     = array();
		if ( ! $updates || empty( $updates->response ) ) {
			return $out;
		}
		foreach ( $updates->response as $stylesheet => $data ) {
			$new = is_array( $data ) ? (string) ( $data['new_version'] ?? '' ) : '';
			if ( '' === $new ) {
				continue;
			}
			$theme = wp_get_theme( $stylesheet );
			if ( ! $theme->exists() ) {
				continue;
			}
			$installed = (string) $theme->get( 'Version' );
			if ( '' !== $installed && version_compare( $installed, $new, '>=' ) ) {
				continue;
			}
			$out[ $stylesheet ] = $data;
		}
		return $out;
	}

	/**
	 * Pending language packs, grouped by locale for the Extensions UI.
	 *
	 * Core exposes one update per component and locale. A multilingual site can
	 * therefore have hundreds waiting, which is useful for the upgrader but too
	 * noisy for a flat interface. Keep the exact package count while returning a
	 * compact locale summary. Each locale keeps the component identity so the
	 * interface can explain why one language may need dozens of files. Package
	 * URLs never leave the server.
	 *
	 * @return array{count:int,groups:array<int,array<string,mixed>>}
	 */
	public static function translation_update_summary() {
		if ( ! current_user_can( 'update_languages' ) ) {
			return array( 'count' => 0, 'groups' => array() );
		}

		$pending = (array) wp_get_translation_updates();
		// Only packs for languages this site still has. The update transients
		// are rewritten by whichever check finishes last, and a cron-spawned
		// check that began before a language was removed lands its packs
		// after the removal, so the removed language would show up again as
		// waiting for updates until the next check. WordPress itself asks the
		// directory for exactly these locales, so nothing real is dropped.
		$wanted = array_values( get_available_languages() );
		$wanted = array_merge( $wanted, (array) apply_filters( 'plugins_update_check_locales', $wanted ), (array) apply_filters( 'themes_update_check_locales', $wanted ), array( get_locale() ) );
		$wanted = array_fill_keys( array_filter( array_map( 'strval', $wanted ) ), true );
		$pending = array_filter( $pending, function ( $update ) use ( $wanted ) {
			$update = (object) $update;
			return isset( $update->language ) && isset( $wanted[ (string) $update->language ] );
		} );
		$labels  = array();
		foreach ( Minn_Admin::available_languages() as $language ) {
			if ( ! empty( $language[0] ) ) {
				$labels[ $language[0] ] = $language[1];
			}
		}

		$plugin_names = array();
		foreach ( self::all_plugins() as $file => $data ) {
			$directory = dirname( $file );
			$slug      = '.' === $directory ? basename( $file, '.php' ) : $directory;
			$name      = isset( $data['Name'] ) ? wp_strip_all_tags( (string) $data['Name'] ) : '';
			if ( '' !== $slug && '' !== $name ) {
				$plugin_names[ $slug ] = $name;
			}
			$text_domain = isset( $data['TextDomain'] ) ? sanitize_key( (string) $data['TextDomain'] ) : '';
			if ( '' !== $text_domain && '' !== $name ) {
				$plugin_names[ $text_domain ] = $name;
			}
		}

		$theme_names = array();
		foreach ( wp_get_themes() as $stylesheet => $theme ) {
			$theme_names[ $stylesheet ] = wp_strip_all_tags( (string) $theme->get( 'Name' ) );
		}

		$groups = array();
		foreach ( $pending as $update ) {
			$update = (object) $update;
			$locale = isset( $update->language ) ? preg_replace( '/[^A-Za-z0-9_@.-]/', '', (string) $update->language ) : '';
			if ( '' === $locale ) {
				continue;
			}
			if ( ! isset( $groups[ $locale ] ) ) {
				$groups[ $locale ] = array(
					'locale' => $locale,
					'name'   => isset( $labels[ $locale ] ) ? $labels[ $locale ] : $locale,
					'total'  => 0,
					'counts' => array(
						'plugin' => 0,
						'theme'  => 0,
						'core'   => 0,
					),
					'components' => array(),
				);
			}
			$type = isset( $update->type ) && in_array( $update->type, array( 'plugin', 'theme', 'core' ), true )
				? $update->type
				: '';
			$slug = isset( $update->slug ) ? sanitize_key( (string) $update->slug ) : '';
			if ( 'core' === $type && '' === $slug ) {
				$slug = 'wordpress';
			}
			$name = '';
			if ( 'plugin' === $type && isset( $plugin_names[ $slug ] ) ) {
				$name = $plugin_names[ $slug ];
			} elseif ( 'theme' === $type && isset( $theme_names[ $slug ] ) ) {
				$name = $theme_names[ $slug ];
			} elseif ( 'core' === $type ) {
				$name = 'WordPress';
			} elseif ( '' !== $slug ) {
				$name = ucwords( str_replace( array( '-', '_' ), ' ', $slug ) );
			}
			++$groups[ $locale ]['total'];
			if ( $type ) {
				++$groups[ $locale ]['counts'][ $type ];
				$groups[ $locale ]['components'][] = array(
					'type'    => $type,
					'slug'    => $slug,
					'name'    => '' !== $name ? $name : $slug,
					'version' => isset( $update->version ) ? sanitize_text_field( (string) $update->version ) : '',
				);
			}
		}

		$groups = array_values( $groups );
		foreach ( $groups as &$group ) {
			usort( $group['components'], function ( $a, $b ) {
				if ( $a['type'] !== $b['type'] ) {
					return strcmp( $a['type'], $b['type'] );
				}
				return strcasecmp( $a['name'], $b['name'] );
			} );
		}
		unset( $group );
		usort( $groups, function ( $a, $b ) {
			return strcasecmp( $a['name'], $b['name'] );
		} );

		return array(
			'count'  => count( $pending ),
			'groups' => $groups,
		);
	}

	/**
	 * Locales that a real reader depends on: the configured site language,
	 * every locale a user has personally selected, every language a known
	 * multilingual plugin serves visitors and, on a network, the language of
	 * every other site. These can never be removed. Returns the site
	 * language, a map locale => user count, a map locale => site count and a
	 * map locale => the plugin that serves it; two answers that keep every
	 * language: the network was too large to walk ('large'), or a known
	 * multilingual plugin runs whose list cannot be read ('multilingual',
	 * its name); and 'switchers', other code on the locale filters that may
	 * switch the language for some visitors, named for the page to say so
	 * without keeping anything.
	 *
	 * Every site of a network reads the one shared WP_LANG_DIR and keeps its
	 * own WPLANG; a site with none falls back to its own network's (an
	 * install with several networks has one each). A multilingual plugin
	 * keeps its languages in its own storage and loads WordPress's packs for
	 * them, so they are in use however the site and its users are set. This
	 * site's plugins are asked through their own API; on any other site that
	 * runs one (active there, network-active, or a must-use plugin), its list
	 * is read from that site's own tables.
	 */
	private static function protected_locales() {
		global $wpdb;
		$site = get_locale();
		$users = array();
		$rows  = $wpdb->get_col( "SELECT meta_value FROM {$wpdb->usermeta} WHERE meta_key = 'locale' AND meta_value <> ''" );
		foreach ( (array) $rows as $loc ) {
			$loc = (string) $loc;
			if ( '' === $loc ) {
				continue;
			}
			$users[ $loc ] = isset( $users[ $loc ] ) ? $users[ $loc ] + 1 : 1;
		}
		$here_read    = self::multilingual_locales();
		$plugins      = $here_read['served'];
		$multilingual = $here_read['unread'];
		$sites        = array();
		// wp_is_large_network() counts the current network only; get_sites()
		// below walks every network.
		$large = is_multisite() && ( wp_is_large_network() || (int) get_sites( array( 'count' => true, 'number' => 0 ) ) > 10000 );
		if ( is_multisite() && ! $large ) {
			$here       = (int) get_current_blog_id();
			$languages  = array();
			$sitewide   = array();
			$everywhere = array_values( array_unique( array_merge( self::multilingual_mu_plugins(), $here_read['unlisted'] ) ) );
			$quiet      = $wpdb->suppress_errors( true );
			foreach ( get_sites( array( 'number' => 0 ) ) as $s ) {
				$blog_id = (int) $s->blog_id;
				$net     = (int) $s->network_id;
				if ( ! isset( $languages[ $net ] ) ) {
					$languages[ $net ] = (string) get_network_option( $net, 'WPLANG', '' );
					$sitewide[ $net ]  = self::multilingual_plugins_in( array_keys( (array) get_network_option( $net, 'active_sitewide_plugins', array() ) ) );
				}
				$opts = $wpdb->get_results( 'SELECT option_name, option_value FROM ' . $wpdb->get_blog_prefix( $blog_id ) . "options WHERE option_name IN ( 'WPLANG', 'active_plugins' )", OBJECT_K );
				$loc  = isset( $opts['WPLANG'] ) ? (string) $opts['WPLANG']->option_value : $languages[ $net ];
				if ( '' !== $loc && 'en_US' !== $loc ) {
					$sites[ $loc ] = isset( $sites[ $loc ] ) ? $sites[ $loc ] + 1 : 1;
				}
				if ( '' !== $multilingual || $blog_id === $here ) {
					continue;
				}
				$runs = array_values( array_unique( array_merge(
					self::multilingual_plugins_in( isset( $opts['active_plugins'] ) ? self::plain_unserialize( $opts['active_plugins']->option_value ) : array() ),
					$sitewide[ $net ],
					$everywhere
				) ) );
				if ( ! $runs ) {
					continue;
				}
				$read = self::site_multilingual_locales( $blog_id, $runs );
				if ( ! is_array( $read ) ) {
					$multilingual = (string) $read;
					continue;
				}
				$plugins += $read;
			}
			$wpdb->suppress_errors( $quiet );
		}
		return array(
			'site'         => 'en_US' === $site ? '' : $site,
			'users'        => $users,
			'sites'        => $sites,
			'plugins'      => $plugins,
			'large'        => $large,
			'multilingual' => $multilingual,
			'switchers'    => self::locale_hook_owners(),
		);
	}

	/**
	 * The multilingual plugins that switch visitors between WordPress's own
	 * language packs: name => plugin folders. Polylang, WPML, TranslatePress,
	 * Bogo and qTranslate-XT are read by multilingual_locales() (and the
	 * first three by site_multilingual_locales() on other sites); the rest
	 * have no list Minn can read, so any of them running keeps every
	 * language.
	 */
	const MULTILINGUAL_PLUGINS = array(
		'Polylang'            => array( 'polylang', 'polylang-pro' ),
		'WPML'                => array( 'sitepress-multilingual-cms' ),
		'TranslatePress'      => array( 'translatepress-multilingual' ),
		'Bogo'                => array( 'bogo' ),
		'qTranslate-XT'       => array( 'qtranslate-xt', 'qtranslate-x' ),
		'WPGlobus'            => array( 'wpglobus' ),
		'WP Multilang'        => array( 'wp-multilang' ),
		'Falang'              => array( 'falang' ),
		'Sublanguage'         => array( 'sublanguage' ),
		'xili-language'       => array( 'xili-language' ),
		'Ceceppa Multilingua' => array( 'ceceppa-multilingua' ),
	);

	/**
	 * Callbacks on the locale filters known not to switch visitors between
	 * languages, by hook: a function or Class::method name, or the end of
	 * the path of the file that defines the callback.
	 */
	const LOCALE_HOOKS_PASSED = array(
		'locale'               => array(
			// Complianz: en_US for its US legal documents on ?clang=en,
			// otherwise the locale it was given.
			'cmplz_set_plugin_language',
			// WPFunnels: en_US inside its own funnel canvas.
			'WPFunnels\Admin\Wpfnl_Admin::change_local_for_funnel_canvas',
		),
		// Gravity SMTP installs its error handler on the earliest filter it
		// can and returns what it was given.
		'pre_determine_locale' => array( 'gravitysmtp/includes/errors/class-error-handler-service-provider.php' ),
	);

	/**
	 * The names of the multilingual plugins in a list of active plugin
	 * files.
	 *
	 * @param mixed $active Plugin files ('folder/file.php').
	 * @return string[]
	 */
	private static function multilingual_plugins_in( $active ) {
		$out = array();
		foreach ( (array) $active as $file ) {
			$folder = strtolower( (string) strtok( (string) $file, '/' ) );
			foreach ( self::MULTILINGUAL_PLUGINS as $name => $folders ) {
				if ( in_array( $folder, $folders, true ) ) {
					$out[ $name ] = $name;
				}
			}
		}
		return array_values( $out );
	}

	/**
	 * The multilingual plugins installed as must-use plugins. Every site of
	 * the install runs WPMU_PLUGIN_DIR, so one there runs on every site:
	 * a must-use file whose plugin header names one, or one's own folder
	 * holding a file with a plugin header. A file that only mentions one is
	 * not counted.
	 *
	 * @return string[]
	 */
	private static function multilingual_mu_plugins() {
		if ( ! defined( 'WPMU_PLUGIN_DIR' ) || ! is_dir( WPMU_PLUGIN_DIR ) ) {
			return array();
		}
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$found = array();
		foreach ( (array) scandir( WPMU_PLUGIN_DIR ) as $entry ) {
			$entry = (string) $entry;
			if ( '' === $entry || '.' === $entry[0] ) {
				continue;
			}
			$path  = WPMU_PLUGIN_DIR . '/' . $entry;
			$heads = array();
			if ( is_file( $path ) && '.php' === strtolower( substr( $entry, -4 ) ) ) {
				$heads[] = (string) get_plugin_data( $path, false, false )['Name'];
			} elseif ( is_dir( $path ) ) {
				foreach ( self::MULTILINGUAL_PLUGINS as $name => $folders ) {
					if ( in_array( strtolower( $entry ), $folders, true ) ) {
						foreach ( (array) glob( $path . '/*.php' ) as $file ) {
							if ( '' !== (string) get_plugin_data( $file, false, false )['Name'] ) {
								$found[ $name ] = $name;
								break;
							}
						}
					}
				}
			}
			foreach ( $heads as $head ) {
				foreach ( array_keys( self::MULTILINGUAL_PLUGINS ) as $name ) {
					if ( '' !== $head && preg_match( '/(?<![\w-])' . preg_quote( $name, '/' ) . '(?![\w-])/i', $head ) ) {
						$found[ $name ] = $name;
					}
				}
			}
		}
		return array_values( $found );
	}

	/**
	 * What this site's multilingual plugins serve visitors. 'served' maps
	 * each locale to the plugin that serves it. 'unread' is the name of a
	 * known multilingual plugin that runs here and whose list cannot be read
	 * (a listed plugin whose list does not answer, or one Minn has no list
	 * for), or ''. 'unlisted' names the plugins whose code is loaded here
	 * without being active through a plugin list (a must-use or other
	 * loader), which so run on every site.
	 *
	 * @return array
	 */
	private static function multilingual_locales() {
		$here = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$here = array_merge( $here, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$readers = array(
			'Polylang'       => array(
				function_exists( 'pll_languages_list' ) || defined( 'POLYLANG_VERSION' ),
				static function () {
					return function_exists( 'pll_languages_list' ) ? pll_languages_list( array( 'fields' => 'locale' ) ) : null;
				},
			),
			'WPML'           => array(
				defined( 'ICL_SITEPRESS_VERSION' ),
				static function () {
					// Its own tables hold every active language, hidden ones
					// included; the API adds any a filter supplies.
					$table = self::wpml_site_locales( $GLOBALS['wpdb']->prefix );
					if ( null === $table ) {
						return null;
					}
					$langs = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) );
					foreach ( is_array( $langs ) ? $langs : array() as $l ) {
						$table[] = is_array( $l ) && isset( $l['default_locale'] ) ? $l['default_locale'] : null;
					}
					return $table;
				},
			),
			'TranslatePress' => array(
				defined( 'TRP_PLUGIN_VERSION' ) || class_exists( 'TRP_Translate_Press' ),
				static function () {
					$settings = get_option( 'trp_settings' );
					return is_array( $settings ) && isset( $settings['translation-languages'] ) ? $settings['translation-languages'] : null;
				},
			),
			'Bogo'           => array(
				function_exists( 'bogo_available_locales' ) || defined( 'BOGO_VERSION' ),
				static function () {
					if ( ! function_exists( 'bogo_available_locales' ) ) {
						return null;
					}
					$list = bogo_available_locales();
					return is_array( $list ) ? array_merge( array_values( $list ), array_filter( array_keys( $list ), 'is_string' ) ) : null;
				},
			),
			'qTranslate-XT'  => array(
				defined( 'QTX_VERSION' ),
				static function () {
					global $q_config;
					if ( ! is_array( $q_config ) || ! isset( $q_config['enabled_languages'], $q_config['locale'] ) || ! is_array( $q_config['enabled_languages'] ) ) {
						return null;
					}
					$out = array();
					foreach ( $q_config['enabled_languages'] as $code ) {
						if ( ! isset( $q_config['locale'][ $code ] ) ) {
							return null;
						}
						$out[] = $q_config['locale'][ $code ];
					}
					return $out;
				},
			),
		);
		$listed = self::multilingual_plugins_in( $here );
		$out    = array( 'served' => array(), 'unread' => '', 'unlisted' => array() );
		foreach ( self::MULTILINGUAL_PLUGINS as $name => $folders ) {
			$loaded = isset( $readers[ $name ] ) && $readers[ $name ][0];
			// Its code is loaded, or the site lists it as active and it never
			// loaded: either way only its own list can say what it serves.
			if ( ! $loaded && ! in_array( $name, $listed, true ) ) {
				continue;
			}
			if ( $loaded && ! in_array( $name, $listed, true ) ) {
				$out['unlisted'][] = $name;
			}
			$list = isset( $readers[ $name ] ) ? $readers[ $name ][1]() : null;
			if ( ! self::locale_list_ok( $list ) ) {
				$out['unread'] = $name;
				return $out;
			}
			foreach ( $list as $loc ) {
				if ( 'en_US' !== $loc && ! isset( $out['served'][ $loc ] ) ) {
					$out['served'][ $loc ] = $name;
				}
			}
		}
		return $out;
	}

	/**
	 * Every language the multilingual plugins named run on another site
	 * serve there, read from that site's own tables, as locale => plugin
	 * name; or the name of the first whose list cannot be read there. A
	 * store that is not there (no language terms, no WPML table) serves
	 * nothing. Call with the database's errors suppressed.
	 *
	 * @param int      $blog_id Site.
	 * @param string[] $names   MULTILINGUAL_PLUGINS names that run there.
	 * @return array|string
	 */
	private static function site_multilingual_locales( $blog_id, array $names ) {
		global $wpdb;
		$prefix = $wpdb->get_blog_prefix( (int) $blog_id );
		$served = array();
		foreach ( $names as $name ) {
			if ( 'Polylang' === $name ) {
				$list = self::polylang_site_locales( $prefix );
			} elseif ( 'WPML' === $name ) {
				$list = self::wpml_site_locales( $prefix );
			} elseif ( 'TranslatePress' === $name ) {
				$list = self::option_from( $prefix, 'trp_settings' );
				$list = false === $list ? array() : ( is_array( $list ) && isset( $list['translation-languages'] ) ? $list['translation-languages'] : null );
			} else {
				$list = null;
			}
			if ( ! self::locale_list_ok( $list ) ) {
				return $name;
			}
			foreach ( $list as $loc ) {
				if ( 'en_US' !== $loc && ! isset( $served[ $loc ] ) ) {
					$served[ $loc ] = $name;
				}
			}
		}
		return $served;
	}

	/**
	 * Whether a plugin's answer is a list of locales.
	 *
	 * @param mixed $list The answer.
	 * @return bool
	 */
	private static function locale_list_ok( $list ) {
		if ( ! is_array( $list ) ) {
			return false;
		}
		foreach ( $list as $loc ) {
			if ( ! is_string( $loc ) || ! preg_match( '/^[A-Za-z0-9_@.-]+$/', $loc ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * A stored value read from another site's tables, unserialized without
	 * building any object (an object comes back incomplete).
	 *
	 * @param mixed $raw Stored value.
	 * @return mixed
	 */
	private static function plain_unserialize( $raw ) {
		if ( ! is_string( $raw ) || ! is_serialized( $raw ) ) {
			return $raw;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
		$value = @unserialize( trim( $raw ), array( 'allowed_classes' => false ) );
		return false === $value && 'b:0;' !== trim( $raw ) ? null : $value;
	}

	/**
	 * One option of a site, read from its own table: false when it is not
	 * there, null when it cannot be read.
	 *
	 * @param string $prefix The site's table prefix.
	 * @param string $name   Option name.
	 * @return mixed
	 */
	private static function option_from( $prefix, $name ) {
		global $wpdb;
		$raw = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM ' . $prefix . 'options WHERE option_name = %s', $name ) );
		if ( '' !== $wpdb->last_error ) {
			return null;
		}
		return null === $raw ? false : self::plain_unserialize( $raw );
	}

	/**
	 * Polylang's languages on a site, from its own terms: each 'language'
	 * term keeps its locale in its description. No such terms is no
	 * languages; null when one cannot be read.
	 *
	 * @param string $prefix The site's table prefix.
	 * @return string[]|null
	 */
	private static function polylang_site_locales( $prefix ) {
		global $wpdb;
		$rows = $wpdb->get_col( 'SELECT description FROM ' . $prefix . "term_taxonomy WHERE taxonomy = 'language'" );
		if ( '' !== $wpdb->last_error ) {
			return null;
		}
		$out = array();
		foreach ( (array) $rows as $raw ) {
			$data = self::plain_unserialize( $raw );
			if ( is_string( $data ) ) {
				$data = json_decode( $data, true );
			}
			if ( ! is_array( $data ) || ! isset( $data['locale'] ) || ! is_string( $data['locale'] ) ) {
				return null;
			}
			$out[] = $data['locale'];
		}
		return $out;
	}

	/**
	 * WPML's languages on a site, hidden ones included: every active row of
	 * its icl_languages table, by its default locale and by any locale
	 * icl_locale_map gives that code. No table is no languages; null when
	 * the table is there and cannot be read. Two queries at most.
	 *
	 * @param string $prefix The site's table prefix.
	 * @return string[]|null
	 */
	private static function wpml_site_locales( $prefix ) {
		global $wpdb;
		$missing = static function () use ( $wpdb ) {
			// MySQL and MariaDB: 1146, "Table '…' doesn't exist".
			return false !== stripos( (string) $wpdb->last_error, "doesn't exist" );
		};
		$quiet = $wpdb->suppress_errors( true );
		$rows  = $wpdb->get_results( 'SELECT l.code, l.default_locale, m.locale FROM `' . $prefix . 'icl_languages` l LEFT JOIN `' . $prefix . 'icl_locale_map` m ON m.code = l.code WHERE l.active = 1', ARRAY_A );
		if ( '' !== $wpdb->last_error && $missing() ) {
			// No locale map is a plain read of the languages.
			$rows = $wpdb->get_results( 'SELECT code, default_locale, NULL AS locale FROM `' . $prefix . 'icl_languages` WHERE active = 1', ARRAY_A );
			if ( '' !== $wpdb->last_error && $missing() ) {
				$wpdb->suppress_errors( $quiet );
				return array();
			}
		}
		$failed = '' !== $wpdb->last_error || ! is_array( $rows );
		$wpdb->suppress_errors( $quiet );
		if ( $failed ) {
			return null;
		}
		$out = array();
		foreach ( $rows as $r ) {
			$out[] = (string) $r['default_locale'];
			if ( null !== $r['locale'] ) {
				$out[] = (string) $r['locale'];
			}
		}
		return array_values( array_unique( array_filter( $out, 'strlen' ) ) );
	}

	/**
	 * What, outside WordPress, Minn and the known multilingual plugins,
	 * hooks the locale filters (locale, determine_locale,
	 * pre_determine_locale): code that may switch the language for some
	 * visitors. Their plugin, must-use plugin or theme names, else file
	 * names. Nothing is kept for them; the page names them. Callbacks
	 * LOCALE_HOOKS_PASSED lists are passed over.
	 *
	 * @return string[]
	 */
	private static function locale_hook_owners() {
		global $wp_filter;
		// Each root both as written and as resolved: a plugin folder may be
		// a symlink, and Minn Engine keeps its core elsewhere.
		$roots = array();
		foreach ( array(
			'core'    => ABSPATH . WPINC,
			'admin'   => ABSPATH . 'wp-admin',
			'minn'    => dirname( __DIR__ ),
			'plugins' => WP_PLUGIN_DIR,
			'mu'      => defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : '',
			'themes'  => get_theme_root(),
		) as $key => $dir ) {
			$roots[ $key ] = array_unique( array_filter( array( untrailingslashit( wp_normalize_path( (string) $dir ) ), (string) realpath( (string) $dir ) ) ) );
		}
		$rest_of = static function ( array $paths, $key ) use ( $roots ) {
			foreach ( $paths as $file ) {
				foreach ( $roots[ $key ] as $root ) {
					$root = untrailingslashit( wp_normalize_path( $root ) );
					if ( '' !== $root && 0 === strpos( $file, $root . '/' ) ) {
						return substr( $file, strlen( $root ) + 1 );
					}
				}
			}
			return null;
		};
		// A plugin folder that is a symlink resolves outside WP_PLUGIN_DIR:
		// its target, back to the folder's name.
		$links = array();
		foreach ( (array) scandir( WP_PLUGIN_DIR ) as $entry ) {
			$entry = (string) $entry;
			if ( '' !== $entry && '.' !== $entry[0] && is_link( WP_PLUGIN_DIR . '/' . $entry ) ) {
				$target = realpath( WP_PLUGIN_DIR . '/' . $entry );
				if ( false !== $target ) {
					$links[ untrailingslashit( wp_normalize_path( $target ) ) ] = $entry;
				}
			}
		}
		$read = array();
		foreach ( self::MULTILINGUAL_PLUGINS as $folders ) {
			$read = array_merge( $read, $folders );
		}
		$names = array();
		foreach ( array( 'locale', 'determine_locale', 'pre_determine_locale' ) as $hook ) {
			if ( ! isset( $wp_filter[ $hook ] ) || ! $wp_filter[ $hook ] instanceof WP_Hook ) {
				continue;
			}
			$passed = self::LOCALE_HOOKS_PASSED[ $hook ] ?? array();
			foreach ( $wp_filter[ $hook ]->callbacks as $callbacks ) {
				foreach ( $callbacks as $cb ) {
					$fn = $cb['function'];
					try {
						if ( is_array( $fn ) && isset( $fn[0], $fn[1] ) ) {
							$ref = new ReflectionMethod( $fn[0], (string) $fn[1] );
						} elseif ( is_string( $fn ) && false !== strpos( $fn, '::' ) ) {
							$ref = new ReflectionMethod( ...explode( '::', $fn, 2 ) );
						} elseif ( $fn instanceof Closure || is_string( $fn ) ) {
							$ref = new ReflectionFunction( $fn );
						} elseif ( is_object( $fn ) && method_exists( $fn, '__invoke' ) ) {
							$ref = new ReflectionMethod( $fn, '__invoke' );
						} else {
							continue;
						}
					} catch ( \Throwable $e ) {
						continue;
					}
					$class = $ref instanceof ReflectionMethod ? $ref->getDeclaringClass()->getName() : '';
					$id    = '' !== $class ? $class . '::' . $ref->getName() : $ref->getName();
					// Core's own switcher, wherever core lives (Minn Engine).
					if ( $ref->isInternal() || 'WP_Locale_Switcher' === $class || in_array( $id, $passed, true ) ) {
						continue;
					}
					$raw   = wp_normalize_path( (string) $ref->getFileName() );
					$real  = realpath( (string) $ref->getFileName() );
					$paths = array_unique( array_filter( array( $raw, false === $real ? '' : wp_normalize_path( $real ) ) ) );
					if ( null !== $rest_of( $paths, 'core' ) || null !== $rest_of( $paths, 'admin' ) || null !== $rest_of( $paths, 'minn' ) ) {
						continue;
					}
					$in_plugins = $rest_of( $paths, 'plugins' );
					foreach ( $links as $target => $entry ) {
						foreach ( null === $in_plugins ? $paths : array() as $file ) {
							if ( 0 === strpos( $file, $target . '/' ) ) {
								$in_plugins = $entry . '/' . substr( $file, strlen( $target ) + 1 );
							}
						}
					}
					// A listed file, by its path in the plugins folder or its
					// path as loaded.
					foreach ( $passed as $tail ) {
						$tail = '/' . ltrim( $tail, '/' );
						foreach ( array_merge( $paths, null === $in_plugins ? array() : array( '/' . $in_plugins ) ) as $file ) {
							if ( $tail === substr( $file, -strlen( $tail ) ) ) {
								continue 3;
							}
						}
					}
					if ( null !== $in_plugins ) {
						$folder = (string) strtok( $in_plugins, '/' );
						if ( in_array( strtolower( $folder ), $read, true ) ) {
							continue;
						}
						if ( ! function_exists( 'get_plugins' ) ) {
							require_once ABSPATH . 'wp-admin/includes/plugin.php';
						}
						$data  = get_plugins( '/' . $folder );
						$first = $data ? reset( $data ) : array();
						$name  = ! empty( $first['Name'] ) ? (string) $first['Name'] : $folder;
					} elseif ( null !== $rest_of( $paths, 'mu' ) ) {
						if ( ! function_exists( 'get_plugin_data' ) ) {
							require_once ABSPATH . 'wp-admin/includes/plugin.php';
						}
						$data = is_file( $paths[0] ) ? get_plugin_data( $paths[0], false, false ) : array();
						$name = ! empty( $data['Name'] ) ? (string) $data['Name'] : basename( $paths[0] );
					} elseif ( null !== $rest_of( $paths, 'themes' ) ) {
						$folder = (string) strtok( (string) $rest_of( $paths, 'themes' ), '/' );
						$theme  = wp_get_theme( $folder );
						$name   = $theme->exists() ? (string) $theme->get( 'Name' ) : $folder;
					} else {
						$name = basename( $paths ? $paths[0] : '' );
					}
					if ( '' !== $name ) {
						$names[ $name ] = $name;
					}
				}
			}
		}
		return array_values( $names );
	}

	/**
	 * Every language installed on this site, whether or not it has an update
	 * waiting. Components are counted from wp_get_installed_translations()
	 * (core collapses to a single WordPress entry). Each language is marked
	 * removable unless protected_locales() keeps it, and says why; each also
	 * names the code that may switch the language for some visitors
	 * ('switchers'), for the page to say before a removal.
	 *
	 * @param array|null $protected protected_locales(), when the caller has
	 *                              it (one walk of a network per request).
	 */
	public static function installed_languages( $protected = null ) {
		if ( ! current_user_can( 'update_languages' ) ) {
			return array();
		}

		$labels = array();
		foreach ( Minn_Admin::available_languages() as $language ) {
			if ( ! empty( $language[0] ) ) {
				$labels[ $language[0] ] = $language[1];
			}
		}
		$translations = get_site_transient( 'available_translations' );

		// locale => array( core => bool, plugin => int, theme => int ).
		$found = array();
		$bump  = function ( $locale, $type ) use ( &$found ) {
			if ( 'en_US' === $locale || '' === $locale ) {
				return;
			}
			if ( ! isset( $found[ $locale ] ) ) {
				$found[ $locale ] = array( 'core' => false, 'plugin' => 0, 'theme' => 0 );
			}
			if ( 'core' === $type ) {
				$found[ $locale ]['core'] = true;
			} else {
				++$found[ $locale ][ $type ];
			}
		};
		foreach ( array( 'core', 'plugins', 'themes' ) as $set ) {
			$type = 'plugins' === $set ? 'plugin' : ( 'themes' === $set ? 'theme' : 'core' );
			foreach ( (array) wp_get_installed_translations( $set ) as $domain => $locales ) {
				foreach ( (array) $locales as $loc => $meta ) {
					$bump( (string) $loc, $type );
				}
			}
		}

		// Pending update count per locale, so a language can say how many of
		// its packs are waiting.
		$pending = array();
		foreach ( (array) wp_get_translation_updates() as $update ) {
			$update = (object) $update;
			$loc    = isset( $update->language ) ? (string) $update->language : '';
			if ( '' !== $loc ) {
				$pending[ $loc ] = isset( $pending[ $loc ] ) ? $pending[ $loc ] + 1 : 1;
			}
		}

		$protected = is_array( $protected ) ? $protected : self::protected_locales();
		$out       = array();
		foreach ( $found as $locale => $counts ) {
			$name = isset( $labels[ $locale ] ) ? $labels[ $locale ]
				: ( is_array( $translations ) && isset( $translations[ $locale ]['native_name'] ) ? $translations[ $locale ]['native_name'] : $locale );
			$is_site  = $protected['site'] === $locale;
			$users    = isset( $protected['users'][ $locale ] ) ? (int) $protected['users'][ $locale ] : 0;
			$sites    = isset( $protected['sites'][ $locale ] ) ? (int) $protected['sites'][ $locale ] : 0;
			$plugin   = isset( $protected['plugins'][ $locale ] ) ? (string) $protected['plugins'][ $locale ] : '';
			if ( $is_site ) {
				$reason = 'site';
			} elseif ( $users > 0 ) {
				$reason = 'users';
			} elseif ( '' !== $plugin ) {
				$reason = 'plugin';
			} elseif ( $sites > 0 ) {
				$reason = 'sites';
			} elseif ( $protected['large'] ) {
				$reason = 'network';
			} elseif ( '' !== $protected['multilingual'] ) {
				// A multilingual plugin that may serve it: kept, and named.
				$reason = 'multilingual';
				$plugin = $protected['multilingual'];
			} else {
				$reason = '';
			}
			$total    = ( $counts['core'] ? 1 : 0 ) + $counts['plugin'] + $counts['theme'];
			$out[]    = array(
				'locale'    => $locale,
				'name'      => $name,
				'core'      => (bool) $counts['core'],
				'plugins'   => (int) $counts['plugin'],
				'themes'    => (int) $counts['theme'],
				'total'     => $total,
				'pending'   => isset( $pending[ $locale ] ) ? (int) $pending[ $locale ] : 0,
				'site'      => $is_site,
				'users'     => $users,
				'sites'     => $sites,
				'plugin'    => $plugin,
				'switchers' => $protected['switchers'],
				'removable' => '' === $reason,
				'reason'    => $reason,
			);
		}
		usort( $out, function ( $a, $b ) {
			return strcasecmp( $a['name'], $b['name'] );
		} );
		return $out;
	}

	/**
	 * Delete every translation file for a locale across core, plugins and
	 * themes. The locale is matched as a bounded token in each filename
	 * ((start|dash)LOCALE(dot|dash)) so removing de_DE never touches
	 * de_DE_formal, and only files inside WP_LANG_DIR are ever unlinked.
	 * Returns the number of files removed.
	 */
	/**
	 * Every locale this site could plausibly have files for, longest first.
	 *
	 * Longest-first matters: de_DE_formal must be tested before de_DE, or the
	 * shorter one claims the file.
	 *
	 * @param string $extra Locale to include even if nothing is installed for it.
	 * @return string[]
	 */
	private static function known_locales( $extra = '' ) {
		$locales = get_available_languages();
		foreach ( array( 'core', 'plugins', 'themes' ) as $set ) {
			foreach ( (array) wp_get_installed_translations( $set ) as $domain => $per_locale ) {
				foreach ( (array) $per_locale as $loc => $meta ) {
					$locales[] = (string) $loc;
				}
			}
		}
		if ( '' !== $extra ) {
			$locales[] = $extra;
		}
		$locales = array_values( array_unique( array_filter( $locales ) ) );
		usort( $locales, function ( $a, $b ) {
			return strlen( $b ) - strlen( $a );
		} );
		return $locales;
	}

	/**
	 * Which locale does a translation filename belong to?
	 *
	 * The locale sits in a dash-delimited slot before the extension, optionally
	 * followed by a JS-i18n suffix (a script handle or an md5). When several known
	 * locales match, the LAST one wins: in uk-cookie-consent-de_DE.mo the `uk` is
	 * part of the textdomain and de_DE is the language.
	 *
	 * @param string   $name  Basename.
	 * @param string[] $known Known locales, longest first.
	 * @return string Locale, or '' when the file is not a translation file.
	 */
	private static function locale_of_file( $name, $known ) {
		if ( ! preg_match( '/\.(?:po|mo|json|l10n\.php)$/', $name ) ) {
			return '';
		}
		$best     = '';
		$best_pos = -1;
		foreach ( $known as $loc ) {
			$q = preg_quote( $loc, '/' );
			if ( preg_match( '/(?:^|-)' . $q . '(?:-[^.]*)?\.(?:po|mo|json|l10n\.php)$/', $name, $m, PREG_OFFSET_CAPTURE ) ) {
				$pos = (int) $m[0][1];
				if ( $pos > $best_pos ) {
					$best_pos = $pos;
					$best     = $loc;
				}
			}
		}
		return $best;
	}

	private static function remove_language_files( $locale ) {
		$base    = untrailingslashit( WP_LANG_DIR );
		$dirs    = array( $base, $base . '/plugins', $base . '/themes' );
		// Which locale a translation file belongs to cannot be decided by position
		// alone. A bare (^|-)LOCALE(\.|-) token matches the locale ANYWHERE in the
		// name, and wp.org slugs routinely contain a token that is itself a shipped
		// locale code -- 54 of the 131 core locales are three characters or fewer --
		// so removing `uk` also selected uk-cookie-consent-de_DE.mo, the GERMAN packs
		// of an unrelated plugin. Anchoring to the end does not work either: the
		// JS-i18n suffix is not always a hash (WooCommerce ships
		// woocommerce-nl_NL-wc-admin-app.json).
		//
		// So resolve it the way the names are actually built: a file belongs to the
		// LAST known locale that occupies a locale slot in it. Only files that
		// resolve to the locale being removed are unlinked; everything else is left
		// for its own language to remove.
		$known = self::known_locales( $locale );
		$removed = 0;
		foreach ( $dirs as $dir ) {
			if ( ! is_dir( $dir ) ) {
				continue;
			}
			$real_dir = realpath( $dir );
			foreach ( (array) glob( $dir . '/*' ) as $file ) {
				if ( ! is_file( $file ) ) {
					continue;
				}
				$name = basename( $file );
				if ( $locale !== self::locale_of_file( $name, $known ) ) {
					continue;
				}
				// Never follow a path outside WP_LANG_DIR, a sibling folder
				// that only starts with its name (languages-old) included.
				$real = realpath( $file );
				if ( ! $real || ! $real_dir || 0 !== strpos( $real, rtrim( $real_dir, '/\\' ) . DIRECTORY_SEPARATOR ) ) {
					continue;
				}
				if ( @unlink( $file ) ) {
					++$removed;
				}
			}
		}
		return $removed;
	}

	/**
	 * POST minn-admin/v1/translations/remove { locale } — remove an unused
	 * language. Refuses the site language and any user's personal locale
	 * (the client hides the control for those, so arriving here is a stale
	 * or hand-built request). After deleting the files a fresh update check
	 * rebuilds the transients so the pending count drops the removed packs.
	 */
	public static function remove_language( WP_REST_Request $request ) {
		$locale = preg_replace( '/[^A-Za-z0-9_@.-]/', '', (string) $request->get_param( 'locale' ) );
		if ( '' === $locale || 'en_US' === $locale ) {
			return new WP_Error( 'minn_admin_bad_locale', __( 'That language cannot be removed.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		$protected = self::protected_locales();
		if ( $protected['site'] === $locale ) {
			return new WP_Error( 'minn_admin_locale_site', __( 'This is the site language, so it cannot be removed.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		if ( isset( $protected['users'][ $locale ] ) ) {
			return new WP_Error( 'minn_admin_locale_in_use', __( 'A user has chosen this language, so it cannot be removed.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		if ( isset( $protected['sites'][ $locale ] ) ) {
			return new WP_Error( 'minn_admin_locale_network', __( 'Another site on the network uses this language, so it cannot be removed.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		if ( isset( $protected['plugins'][ $locale ] ) ) {
			/* translators: %s: a multilingual plugin's name, such as Polylang. */
			return new WP_Error( 'minn_admin_locale_plugin', sprintf( __( '%s serves this language to visitors, so it cannot be removed.', 'minn-admin' ), $protected['plugins'][ $locale ] ), array( 'status' => 400 ) );
		}
		if ( $protected['large'] ) {
			return new WP_Error( 'minn_admin_locale_large_network', __( 'This network has too many sites to check which languages they use, so languages cannot be removed here.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		if ( '' !== $protected['multilingual'] ) {
			/* translators: %s: a multilingual plugin's name, such as Polylang. */
			return new WP_Error( 'minn_admin_locale_multilingual', sprintf( __( '%s may serve any installed language to visitors, so languages cannot be removed here.', 'minn-admin' ), $protected['multilingual'] ), array( 'status' => 400 ) );
		}
		// Only ever act on a locale this site actually has installed: a
		// request for anything else is refused rather than answered with a
		// cheerful "removed nothing".
		$known = wp_list_pluck( self::installed_languages( $protected ), 'locale' );
		if ( ! in_array( $locale, (array) $known, true ) ) {
			return new WP_Error( 'minn_admin_locale_absent', __( 'That language is not installed on this site.', 'minn-admin' ), array( 'status' => 404 ) );
		}

		$removed = self::remove_language_files( $locale );

		// WP_Textdomain_Registry caches each language directory's file list for
		// an hour (cache group translation_files, keyed by md5 of the path WITH
		// a trailing slash). Without dropping those keys the very next read
		// still lists the files we just deleted, so the language would appear
		// to survive its own removal. Core invalidates exactly these keys after
		// a translation install; mirror that.
		foreach ( array( WP_LANG_DIR . '/', WP_LANG_DIR . '/plugins/', WP_LANG_DIR . '/themes/' ) as $path ) {
			wp_cache_delete( md5( $path ), 'translation_files' );
		}

		// Re-query the update APIs so the pending list no longer offers packs
		// for a locale we no longer have installed (the same work Check for
		// updates does). Clearing the plugin and theme caches is what forces
		// those two to really ask rather than answer from their transient.
		wp_clean_plugins_cache();
		wp_clean_themes_cache();
		if ( function_exists( 'wp_update_plugins' ) ) {
			wp_update_plugins();
		}
		if ( function_exists( 'wp_update_themes' ) ) {
			wp_update_themes();
		}
		// Core needs the same treatment spelled out. wp_version_check() skips
		// the request when core was last checked under a minute ago, and this
		// admin asks for core status on nearly every screen, so the skip is
		// the normal case rather than a rare one. Its transient also survives
		// the two cache clears above, so its translations list kept offering
		// packs for a language that had just been removed.
		delete_site_transient( 'update_core' );
		if ( function_exists( 'wp_version_check' ) ) {
			wp_version_check( array(), true );
		}

		$summary = self::translation_update_summary();
		return rest_ensure_response(
			array(
				'removed'   => $removed,
				'locale'    => $locale,
				// Removing files changes nothing protected_locales() read.
				'languages' => self::installed_languages( $protected ),
				'count'     => $summary['count'],
				'groups'    => $summary['groups'],
			)
		);
	}

	public static function plugin_updates() {
		$translation_summary = self::translation_update_summary();
		$map = array();
		foreach ( self::real_plugin_updates() as $file => $data ) {
			$map[ $file ] = $data->new_version;
		}
		$theme_map = array();
		if ( current_user_can( 'update_themes' ) ) {
			foreach ( self::real_theme_updates() as $stylesheet => $data ) {
				$theme_map[ $stylesheet ] = is_array( $data ) ? ( $data['new_version'] ?? '' ) : '';
			}
		}
		return rest_ensure_response(
			array(
				'updates'      => $map,
				'themes'       => $theme_map,
				'translations'      => $translation_summary['count'],
				'translationGroups' => $translation_summary['groups'],
				'auto'         => array_values( array_intersect(
					(array) get_site_option( 'auto_update_plugins', array() ),
					array_keys( self::all_plugins() )
				) ),
				'autoAllowed'  => self::auto_updates_allowed( 'plugin' ),
			)
		);
	}

	/**
	 * Update every waiting language pack, the way core's Update Translations
	 * button does. Language packs are small and independent, so this is one
	 * bulk call rather than the per-item loop themes need.
	 */
	/** Every pending language pack as one batch (Minn_Admin_Batch::run_translations). */
	public static function update_translations( ?WP_REST_Request $request = null ) {
		$batch = self::batch( $request ? (string) $request->get_param( 'token' ) : '' );
		$r     = $batch->run_translations();
		$batch->finish( $r['errors'] );
		if ( ! $r['updated'] && $r['failed'] ) {
			$result = $r['result'] ?? null;
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			return new WP_Error(
				'translations_failed',
				$r['errors'] ? implode( ' ', (array) $r['errors'] ) : __( 'Translation update failed.', 'minn-admin' ),
				array( 'status' => 500 )
			);
		}
		return rest_ensure_response( array( 'updated' => $r['updated'], 'failed' => $r['failed'], 'remaining' => $r['remaining'], 'groups' => $r['groups'] ) );
	}

	/**
	 * How many language packs have an update waiting.
	 *
	 * Core keeps these alongside the plugin, theme and core update transients
	 * rather than in one of them, which is why a site can read "everything is
	 * current" while wp-admin still offers Update Translations. Counted the
	 * way core's own update-core.php screen counts them, and only for a user
	 * who could act on it.
	 */
	public static function translation_update_count() {
		if ( ! current_user_can( 'update_languages' ) ) {
			return 0;
		}
		return count( (array) wp_get_translation_updates() );
	}

	/**
	 * get_plugins() lives in wp-admin/includes/plugin.php, which REST
	 * requests never load on their own.
	 */
	private static function all_plugins() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return get_plugins();
	}

	/**
	 * Core's own gate for whether per-item auto-update toggles apply at all
	 * (AUTOMATIC_UPDATER_DISABLED, VCS checkout, the *_auto_update_enabled
	 * filters). Lives in wp-admin/includes/update.php — same REST caveat.
	 */
	private static function auto_updates_allowed( $type ) {
		if ( ! function_exists( 'wp_is_auto_update_enabled_for_type' ) ) {
			require_once ABSPATH . 'wp-admin/includes/update.php';
		}
		return (bool) wp_is_auto_update_enabled_for_type( $type );
	}

	/**
	 * Flip one plugin/theme in auto_update_plugins / auto_update_themes —
	 * the same option writes as core's wp_ajax_toggle_auto_updates,
	 * including pruning entries for assets no longer installed.
	 */
	public static function toggle_auto_updates( WP_REST_Request $request ) {
		$type    = $request['type'];
		$asset   = wp_unslash( (string) $request['asset'] );
		$enabled = (bool) $request['enabled'];

		if ( ! self::auto_updates_allowed( $type ) ) {
			return new WP_Error(
				'minn_auto_updates_disabled',
				__( 'Automatic updates are turned off for this site.', 'minn-admin' ),
				array( 'status' => 400 )
			);
		}

		$all = 'plugin' === $type ? array_keys( self::all_plugins() ) : array_keys( wp_get_themes() );
		if ( ! in_array( $asset, $all, true ) ) {
			return new WP_Error(
				'minn_auto_updates_unknown',
				'plugin' === $type ? __( 'Unknown plugin.', 'minn-admin' ) : __( 'Unknown theme.', 'minn-admin' ),
				array( 'status' => 404 )
			);
		}

		$option = "auto_update_{$type}s";
		$list   = (array) get_site_option( $option, array() );
		if ( $enabled ) {
			$list[] = $asset;
		} else {
			$list = array_diff( $list, array( $asset ) );
		}
		$list = array_values( array_intersect( array_unique( $list ), $all ) );
		update_site_option( $option, $list );

		return rest_ensure_response( array( 'auto' => $list ) );
	}

	/**
	 * Gate for every log-reading route.
	 *
	 * wp-content is shared by the whole network on multisite, so a per-site
	 * capability is not enough to read or truncate what lands there.
	 */
	public static function can_read_logs() {
		return self::can_read_system();
	}

	/**
	 * Who may read the System diagnostics (PHP ini, loaded extensions, the
	 * security-posture checks, backup state, the hidden login URL) and the
	 * autoload / cron / debug-log tools: the manage_options administrator who
	 * may also open core's Site Health, and on a network only a super admin.
	 * Core grants view_site_health_checks to a role holding install_plugins
	 * and, on a network, to super admins only, but the capability is a plain
	 * one a role plugin can hand out, as manage_network_options is, so the
	 * network test is Minn's own (network_owner(), as licences and the
	 * wp-config routes ask).
	 */
	public static function can_read_system() {
		return current_user_can( 'manage_options' ) && current_user_can( 'view_site_health_checks' ) && Minn_Admin::install_owner();
	}

	/**
	 * Which user a shared /me + /users/{id} handler is acting on.
	 *
	 * Read the id from the URL SEGMENT only. `$request['id']` also resolves
	 * from the JSON body, the POST body and the QUERY STRING (see
	 * WP_REST_Request::get_parameter_order), so on the /me/* routes — whose
	 * permission callback is only `edit_posts` — `?id=1` used to retarget the
	 * write at any account, including an administrator's.
	 *
	 * $edit_user_gate resolves the id the SAME way (URL segment only). It used
	 * to read `$request['id']`, which let a caller satisfy the gate against
	 * their own id while this resolver handed the handler the id in the path.
	 * Any new gate gating these handlers must resolve through this method.
	 */
	private static function target_user_id( WP_REST_Request $request ) {
		$url = $request->get_url_params();
		return isset( $url['id'] ) ? (int) $url['id'] : get_current_user_id();
	}

	/**
	 * The order id an order route's permission callback authorized.
	 *
	 * $request['id'] resolves through get_parameter_order(), which reads JSON,
	 * then POST, then GET, and only then URL — so a body or query `id` outranks
	 * the path segment. The order permission callback checks edit_post against
	 * the URL segment, so a handler reading $request['id'] can act on a
	 * different order than the one that was authorized. Read the same source
	 * the gate read, the way target_user_id() does for the user routes.
	 */
	private static function target_order_id( WP_REST_Request $request ) {
		$url = $request->get_url_params();
		return isset( $url['id'] ) ? (int) $url['id'] : 0;
	}

	/**
	 * Accounts that picked their own palette instead of the site default and
	 * whose choice the current user may change: every saved appearance whose
	 * scheme is not 'site', of an account the current user may edit_user
	 * (what each account's own appearance route asks). On a network the
	 * record is the account's own on every site, so a site's administrator
	 * may not reset a super admin's, or another site's administrator's.
	 *
	 * @return int[]
	 */
	private static function own_palette_user_ids() {
		$ids = get_users(
			array(
				'meta_key' => Minn_Admin::APPEARANCE_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'fields'   => 'ID',
				'number'   => 5000,
			)
		);
		$out = array();
		foreach ( $ids as $id ) {
			$ap = Minn_Admin::get_user_appearance( (int) $id );
			if ( 'site' !== $ap['scheme'] && current_user_can( 'edit_user', (int) $id ) ) {
				$out[] = (int) $id;
			}
		}
		return $out;
	}

	/**
	 * GET minn-admin/v1/site-appearance — the site default plus how many
	 * accounts picked their own palette.
	 */
	public static function get_site_appearance( WP_REST_Request $request ) {
		return rest_ensure_response(
			array(
				'appearance' => Minn_Admin::site_appearance(),
				'ownPalette' => count( self::own_palette_user_ids() ),
			)
		);
	}

	/**
	 * POST minn-admin/v1/site-appearance { scheme, custom, mode, resetUsers }.
	 * resetUsers moves every account that picked its own palette, and that
	 * the caller may edit, back to the site default; their other preferences
	 * (default admin, Minn bar, font) stay as they are.
	 */
	public static function update_site_appearance( WP_REST_Request $request ) {
		$json = $request->get_json_params();
		$json = is_array( $json ) ? $json : array();
		$cur  = Minn_Admin::site_appearance();
		Minn_Admin::save_site_appearance(
			array(
				'scheme' => array_key_exists( 'scheme', $json ) ? $json['scheme'] : $cur['scheme'],
				'custom' => array_key_exists( 'custom', $json ) ? Minn_Admin::merge_custom_tokens( $cur['custom'], $json['custom'] ) : $cur['custom'],
				'mode'   => array_key_exists( 'mode', $json ) ? $json['mode'] : $cur['mode'],
			)
		);
		if ( ! empty( $json['resetUsers'] ) ) {
			foreach ( self::own_palette_user_ids() as $uid ) {
				$ap           = Minn_Admin::get_user_appearance( $uid );
				$ap['scheme'] = 'site';
				Minn_Admin::save_user_appearance( $uid, $ap );
			}
		}
		return self::get_site_appearance( $request );
	}

	/**
	 * GET minn-admin/v1/me/appearance — current user's color scheme preference.
	 */
	public static function get_my_appearance( WP_REST_Request $request ) {
		$uid = self::target_user_id( $request );
		return rest_ensure_response( Minn_Admin::get_user_appearance( $uid ) );
	}

	/**
	 * GET minn-admin/v1/role-defaults — the roles table for Users → Role
	 * defaults: every role with its people count, whether it can use Minn
	 * (edit_posts), and the stored policies. Counts come from core's
	 * count_users(), the same source wp-admin's Users screen uses.
	 */
	public static function get_role_defaults( WP_REST_Request $request ) {
		$counts = count_users();
		$avail  = isset( $counts['avail_roles'] ) ? (array) $counts['avail_roles'] : array();
		$roles  = array();
		foreach ( wp_roles()->role_objects as $id => $role ) {
			$names   = wp_roles()->role_names;
			$roles[] = array(
				'id'    => $id,
				'name'  => translate_user_role( isset( $names[ $id ] ) ? $names[ $id ] : $id ),
				'count' => isset( $avail[ $id ] ) ? (int) $avail[ $id ] : 0,
				// Whether the role passes Minn's own gate; without it the
				// sign-in policy and the Minn bar cannot apply.
				'minn'  => $role->has_cap( 'edit_posts' ),
			);
		}
		// Real sites carry dozens of plugin-registered roles nobody holds:
		// the core five lead in their canonical order, then roles with
		// people, then the empty tail alphabetically.
		$core = array(
			'administrator' => 1,
			'editor'        => 2,
			'author'        => 3,
			'contributor'   => 4,
			'subscriber'    => 5,
		);
		usort(
			$roles,
			function ( $a, $b ) use ( $core ) {
				$ca = isset( $core[ $a['id'] ] ) ? $core[ $a['id'] ] : 99;
				$cb = isset( $core[ $b['id'] ] ) ? $core[ $b['id'] ] : 99;
				if ( $ca !== $cb ) {
					return $ca - $cb;
				}
				if ( ( $b['count'] > 0 ) !== ( $a['count'] > 0 ) ) {
					return ( $b['count'] > 0 ) ? 1 : -1;
				}
				if ( $a['count'] !== $b['count'] ) {
					return $b['count'] - $a['count'];
				}
				return strcasecmp( $a['name'], $b['name'] );
			}
		);
		return rest_ensure_response(
			array(
				'roles'    => $roles,
				'policies' => Minn_Admin::role_defaults(),
				// What a save carries back as `base`: the page sends every
				// policy, so a copy opened before another administrator saved
				// is refused (409) instead of putting theirs back.
				'stamp'    => self::role_defaults_stamp(),
			)
		);
	}

	/** The stored role policies' stamp (see get_role_defaults()). */
	private static function role_defaults_stamp() {
		return substr( md5( (string) wp_json_encode( Minn_Admin::role_defaults() ) ), 0, 12 );
	}

	/**
	 * POST minn-admin/v1/role-defaults { policies } — replace the stored role
	 * policies. '*' is every role, including roles added later; a role's
	 * 'choice' is its explicit "person chooses", kept only when '*' enforces
	 * that setting (otherwise it says nothing an absent key does not).
	 * Unknown roles and unknown values are refused.
	 * Minn-dependent values ('minn') are refused for roles without edit_posts:
	 * the UI never offers them, so arriving here means a stale or hand-built
	 * request, and an honest 400 beats silently storing a no-op.
	 */
	public static function set_role_defaults( WP_REST_Request $request ) {
		$json     = $request->get_json_params();
		$policies = isset( $json['policies'] ) && is_array( $json['policies'] ) ? $json['policies'] : null;
		if ( null === $policies ) {
			return new WP_Error( 'minn_admin_bad_policies', __( 'No policies provided.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		$base = (string) ( is_array( $json ) && isset( $json['base'] ) && is_scalar( $json['base'] ) ? $json['base'] : '' );
		// A save with no stamp cannot show it saw what is stored now.
		if ( ! hash_equals( self::role_defaults_stamp(), $base ) ) {
			return new WP_Error( 'minn_stale', __( 'Role defaults were changed somewhere else after you opened them. Reload to see the change, then make yours again.', 'minn-admin' ), array( 'status' => 409 ) );
		}
		$all    = wp_roles()->role_objects;
		$stored = Minn_Admin::role_defaults();
		$clean  = array();
		$every  = isset( $policies['*'] ) && is_array( $policies['*'] ) ? $policies['*'] : array();
		foreach ( $policies as $role => $p ) {
			$role = (string) $role;
			if ( '*' !== $role && ! isset( $all[ $role ] ) ) {
				return new WP_Error( 'minn_admin_bad_role', __( 'Unknown role.', 'minn-admin' ), array( 'status' => 400 ) );
			}
			if ( ! is_array( $p ) ) {
				continue;
			}
			$entry  = array();
			$signin = isset( $p['signin'] ) ? (string) $p['signin'] : '';
			if ( 'minn' === $signin ) {
				$entry['signin'] = 'minn';
			} elseif ( 'choice' === $signin ) {
				if ( '*' !== $role && isset( $every['signin'] ) && 'minn' === $every['signin'] ) {
					$entry['signin'] = 'choice';
				}
			} elseif ( '' !== $signin ) {
				return new WP_Error( 'minn_admin_bad_policy_value', __( 'Unknown sign-in policy.', 'minn-admin' ), array( 'status' => 400 ) );
			}
			$toolbar = isset( $p['toolbar'] ) ? (string) $p['toolbar'] : '';
			if ( in_array( $toolbar, array( 'minn', 'wp', 'off' ), true ) ) {
				$entry['toolbar'] = $toolbar;
			} elseif ( 'choice' === $toolbar ) {
				if ( '*' !== $role && isset( $every['toolbar'] ) && in_array( $every['toolbar'], array( 'minn', 'wp', 'off' ), true ) ) {
					$entry['toolbar'] = 'choice';
				}
			} elseif ( '' !== $toolbar ) {
				return new WP_Error( 'minn_admin_bad_policy_value', __( 'Unknown toolbar policy.', 'minn-admin' ), array( 'status' => 400 ) );
			}
			// Every role may name Minn: a role without Minn access simply
			// keeps its choice when the policy resolves (policy_for_user).
			// A Minn value the role already holds is not a new one: a role
			// that lost edit_posts after it was set keeps it, and the save
			// of every other role goes through.
			$was        = isset( $stored[ $role ] ) ? $stored[ $role ] : array();
			$needs_minn = ( isset( $entry['signin'] ) && 'minn' === $entry['signin'] && 'minn' !== ( $was['signin'] ?? '' ) )
				|| ( isset( $entry['toolbar'] ) && 'minn' === $entry['toolbar'] && 'minn' !== ( $was['toolbar'] ?? '' ) );
			if ( '*' !== $role && $needs_minn && ! $all[ $role ]->has_cap( 'edit_posts' ) ) {
				return new WP_Error( 'minn_admin_role_no_minn', __( 'That role cannot use Minn, so a Minn policy cannot apply to it.', 'minn-admin' ), array( 'status' => 400 ) );
			}
			if ( $entry ) {
				$clean[ $role ] = $entry;
			}
		}
		// What the page cannot show stays as stored. It lists the roles that
		// exist now, so a policy for a role a switched-off plugin registers
		// is not in the body; and it shows no sign-in choice for a role
		// without Minn access, so the one such a role holds is not either.
		foreach ( $stored as $role => $p ) {
			if ( '*' === $role ) {
				continue;
			}
			if ( ! isset( $all[ $role ] ) ) {
				if ( ! array_key_exists( $role, $policies ) ) {
					$clean[ $role ] = $p;
				}
				continue;
			}
			if ( isset( $p['signin'] ) && ! $all[ $role ]->has_cap( 'edit_posts' )
				&& ! ( isset( $policies[ $role ] ) && is_array( $policies[ $role ] ) && array_key_exists( 'signin', $policies[ $role ] ) ) ) {
				$clean[ $role ] = array_merge( array( 'signin' => $p['signin'] ), isset( $clean[ $role ] ) ? $clean[ $role ] : array() );
			}
		}
		if ( $clean ) {
			update_option( 'minn_admin_role_defaults', $clean );
		} else {
			delete_option( 'minn_admin_role_defaults' );
		}
		return self::get_role_defaults( $request );
	}

	/**
	 * GET minn-admin/v1/languages — the language catalog for Your profile:
	 * installed locales plus (for users who can install languages) the full
	 * downloadable list from the translations API. The network fetch rides
	 * core's own available_translations transient (3h), so only the first
	 * cold open pays it; a failed fetch degrades to installed-only.
	 * `current` is the user's RAW locale meta ('' = site default) — the
	 * wp/v2 users field can't say "default", it reports the effective locale.
	 */
	public static function get_languages( WP_REST_Request $request ) {
		// ?user={id} reports THAT user's raw locale as `current` (the
		// user-edit page); requires edit_user for the target.
		$for = absint( $request->get_param( 'user' ) );
		if ( $for && ( $for === get_current_user_id() || ! current_user_can( 'edit_user', $for ) ) ) {
			$for = 0;
		}
		$installed = Minn_Admin::available_languages();
		$available = array();
		$can       = current_user_can( 'install_languages' ) && wp_is_file_mod_allowed( 'download_language_pack' );
		if ( $can ) {
			require_once ABSPATH . 'wp-admin/includes/translation-install.php';
			$translations = wp_get_available_translations(); // cached by core, 3h
			$have         = array();
			foreach ( $installed as $pair ) {
				$have[ $pair[0] ] = true;
			}
			foreach ( (array) $translations as $code => $t ) {
				if ( ! isset( $have[ $code ] ) ) {
					$available[] = array( $code, isset( $t['native_name'] ) ? $t['native_name'] : $code );
				}
			}
			// available_languages() names locales from the cached catalog, so
			// while that cache is cold it can only answer with the raw code
			// and a reader sees "pl_PL" where "Polski" belongs. The fetch
			// above just filled it, so name the installed ones properly too.
			foreach ( $installed as $i => $pair ) {
				if ( isset( $pair[0], $pair[1] ) && $pair[0] === $pair[1] && isset( $translations[ $pair[0] ]['native_name'] ) ) {
					$installed[ $i ][1] = $translations[ $pair[0] ]['native_name'];
				}
			}
			usort( $available, function ( $a, $b ) {
				return strcasecmp( $a[1], $b[1] );
			} );
		}
		$user = get_userdata( $for ? $for : get_current_user_id() );
		return rest_ensure_response(
			array(
				'installed'  => $installed,
				'available'  => $available,
				'canInstall' => $can,
				'current'    => $user ? (string) $user->locale : '',
				'site'       => (string) get_option( 'WPLANG', '' ),
			)
		);
	}

	/**
	 * GET minn-admin/v1/site-logo — { supported, id, url }.
	 */
	public static function get_site_logo() {
		// A block theme rarely DECLARES custom-logo support (stock Twenty
		// Twenty-Five doesn't), yet its Site Logo block manages one all the
		// same, and core registers the theme-mod ↔ site_logo-option sync
		// filters unconditionally — so the mod read/write below works there.
		// Only a classic theme with no support keeps the field hidden, since
		// nothing in it would ever render the logo.
		$supported = current_theme_supports( 'custom-logo' ) || wp_is_block_theme();
		$id        = $supported ? (int) get_theme_mod( 'custom_logo' ) : 0;
		return rest_ensure_response(
			array(
				'supported' => (bool) $supported,
				'id'        => $id,
				'url'       => $id ? (string) wp_get_attachment_image_url( $id, 'medium' ) : '',
			)
		);
	}

	/**
	 * POST minn-admin/v1/site-logo { id } — set (or clear with 0) the
	 * active theme's custom logo through the same theme_mod the Customizer
	 * writes. Refused when the theme declares no custom-logo support.
	 */
	public static function set_site_logo( WP_REST_Request $request ) {
		if ( ! current_theme_supports( 'custom-logo' ) && ! wp_is_block_theme() ) {
			return new WP_Error( 'minn_no_logo_support', __( 'The active theme does not support a custom logo.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		$id = (int) $request->get_param( 'id' );
		if ( $id > 0 ) {
			if ( ! wp_attachment_is_image( $id ) ) {
				return new WP_Error( 'minn_bad_logo', __( 'That attachment is not an image.', 'minn-admin' ), array( 'status' => 400 ) );
			}
			// The same three questions the SEO panel and the field adapters ask
			// of an image: an id alone says nothing about whether this person
			// may publish that file, and a logo is published site-wide.
			if ( ! current_user_can( 'upload_files' ) || ! current_user_can( 'read_post', $id ) ) {
				return new WP_Error( 'minn_bad_logo', __( 'You cannot use that attachment.', 'minn-admin' ), array( 'status' => 403 ) );
			}
			set_theme_mod( 'custom_logo', $id );
		} else {
			remove_theme_mod( 'custom_logo' );
		}
		return self::get_site_logo();
	}

	/**
	 * POST minn-admin/v1/site/language { locale } — the SITE default
	 * (options-general's Site Language), downloading the pack first when it
	 * is not installed. '' is English (United States). One route for every
	 * case so the client save path never branches.
	 */
	public static function set_site_language( WP_REST_Request $request ) {
		$locale = (string) $request->get_param( 'locale' );
		$downloaded = false;
		if ( '' !== $locale && 'en_US' !== $locale && ! in_array( $locale, get_available_languages(), true ) ) {
			if ( ! current_user_can( 'install_languages' ) || ! wp_is_file_mod_allowed( 'download_language_pack' ) ) {
				return new WP_Error( 'minn_language_install', __( 'That language is not installed, and you cannot install languages on this site.', 'minn-admin' ), array( 'status' => 403 ) );
			}
			require_once ABSPATH . 'wp-admin/includes/translation-install.php';
			require_once ABSPATH . 'wp-admin/includes/file.php';
			$result = wp_download_language_pack( $locale );
			if ( ! $result ) {
				return new WP_Error( 'minn_language_install', __( 'The language pack could not be downloaded. Check the site can reach wordpress.org and try again.', 'minn-admin' ), array( 'status' => 500 ) );
			}
			$locale     = $result; // the API echoes the canonical code
			$downloaded = true;
		}
		if ( 'en_US' === $locale ) {
			$locale = '';
		}
		update_option( 'WPLANG', $locale );
		Minn_Admin_Updater::forget_user_locales();
		self::install_component_translations( $locale );
		return rest_ensure_response(
			array(
				'ok'        => true,
				'locale'    => $locale,
				'installed' => $downloaded,
			)
		);
	}

	/**
	 * Install plugin and theme translation packs for one locale. Core's
	 * wp_download_language_pack() fetches CORE only; wp-admin completes the
	 * job from its Updates screen, so a language switched from Minn used to
	 * leave every plugin's strings (WooCommerce's order statuses, most
	 * visibly) in English until someone visited wp-admin. Runs on every
	 * switch, not only after a download: the core pack being installed says
	 * nothing about the plugins'. Failures are swallowed — the switch itself
	 * already succeeded, and a missing plugin pack only means English
	 * fallbacks.
	 */
	private static function install_component_translations( $locale ) {
		if ( '' === $locale || 'en_US' === $locale ) {
			return;
		}
		if ( ! current_user_can( 'install_languages' ) || ! wp_is_file_mod_allowed( 'download_language_pack' ) ) {
			return;
		}
		// Already done for this locale — nothing to schedule.
		$done = get_option( 'minn_admin_lang_components', array() );
		if ( is_array( $done ) && isset( $done[ $locale ] ) ) {
			return;
		}
		// OFF the response. The packs being fetched are other plugins' and
		// themes' strings; Minn's own interface ships its catalogs through its
		// updater, and core's pack is a separate, already-installed step. So
		// none of this is what the switch is waiting for, and it cost ~22s of
		// staring at the old language on a first switch. The backup-now path
		// schedules the same way.
		if ( ! wp_next_scheduled( self::LANG_PACK_HOOK, array( $locale ) ) ) {
			wp_schedule_single_event( time() - 1, self::LANG_PACK_HOOK, array( $locale ) );
		}
		spawn_cron();
	}

	/**
	 * The scheduled worker: fetch this locale's plugin and theme packs.
	 *
	 * Stamped only on a COMPLETED pass, and only from in here — stamping when
	 * the job was merely queued would mark a locale done that never
	 * downloaded anything, and it would never be retried.
	 *
	 * @param string $locale Locale to install component packs for.
	 */
	public static function run_lang_pack_install( $locale ) {
		$locale = (string) $locale;
		if ( '' === $locale || 'en_US' === $locale ) {
			return;
		}
		if ( ! wp_is_file_mod_allowed( 'download_language_pack' ) ) {
			return;
		}
		self::install_component_translations_now( $locale );
	}

	/**
	 * Do the install. Runs in the background job, never in a user request.
	 *
	 * @param string $locale Locale.
	 */
	private static function install_component_translations_now( $locale ) {
		// Once per locale, not once per save. Clearing the update cache and
		// re-checking made every plugin and theme phone home on EVERY language
		// save, guaranteed — the same forced-update-check storm the
		// single-plugin update path guards against further down this file.
		//
		// An empty result cannot be the signal: "nothing left to install" and
		// "the cache predates this locale" look identical, and the first is the
		// common case, so testing on it would make the ordinary switch the slow
		// one. A stamp per completed locale is unambiguous. A locale installed
		// before a later plugin was added gets its packs from wp-admin or cron,
		// the same places every other translation update comes from.
		$done = get_option( 'minn_admin_lang_components', array() );
		if ( is_array( $done ) && isset( $done[ $locale ] ) ) {
			return;
		}
		$stamp = function () use ( $locale ) {
			$map = get_option( 'minn_admin_lang_components', array() );
			$map = is_array( $map ) ? $map : array();
			$map[ $locale ] = time();
			update_option( 'minn_admin_lang_components', $map, false );
		};
		try {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
			// The update transients only list translations for languages that
			// were installed when the check ran — recompute now.
			wp_clean_update_cache();
			wp_update_plugins();
			wp_update_themes();
			$updates = array_values( array_filter(
				wp_get_translation_updates(),
				function ( $u ) use ( $locale ) {
					return isset( $u->language ) && $u->language === $locale;
				}
			) );
			// Nothing to fetch is a finished pass: the work of ASKING is what
			// must not repeat.
			if ( ! $updates ) {
				$stamp();
				return;
			}
			$upgrader = new Language_Pack_Upgrader( new Automatic_Upgrader_Skin() );
			$upgrader->bulk_upgrade( $updates );
			// Stamp only after the packs actually landed. Stamping earlier
			// would mark a locale done whose download failed, and nothing
			// would ever try it again.
			$stamp();
		} catch ( \Throwable $e ) {
			// English fallback is the worst case; never fail the switch, and
			// leave the locale unstamped so the next switch retries.
		}
	}

	/**
	 * POST minn-admin/v1/me/language { locale } — set the CURRENT user's
	 * language, downloading the pack first when it isn't installed (the
	 * options-general.php save behavior). '' restores the site default.
	 */
	public static function set_my_language( WP_REST_Request $request ) {
		$locale     = (string) $request->get_param( 'locale' );
		$downloaded = false;
		if ( '' !== $locale && 'en_US' !== $locale && ! in_array( $locale, get_available_languages(), true ) ) {
			if ( ! current_user_can( 'install_languages' ) || ! wp_is_file_mod_allowed( 'download_language_pack' ) ) {
				return new WP_Error( 'minn_language_install', __( 'That language is not installed, and you cannot install languages on this site.', 'minn-admin' ), array( 'status' => 403 ) );
			}
			require_once ABSPATH . 'wp-admin/includes/translation-install.php';
			require_once ABSPATH . 'wp-admin/includes/file.php';
			$downloaded = wp_download_language_pack( $locale );
			if ( ! $downloaded ) {
				return new WP_Error( 'minn_language_install', __( 'The language pack could not be downloaded. Check the site can reach wordpress.org and try again.', 'minn-admin' ), array( 'status' => 500 ) );
			}
			$locale = $downloaded; // the API echoes the canonical code
			$downloaded = true;
		}
		$result = wp_update_user(
			array(
				'ID'     => self::target_user_id( $request ),
				'locale' => $locale,
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		Minn_Admin_Updater::forget_user_locales();
		self::install_component_translations( $locale );
		return rest_ensure_response(
			array(
				'ok'        => true,
				'locale'    => $locale,
				'installed' => $downloaded,
			)
		);
	}

	/**
	 * POST minn-admin/v1/me/appearance — save scheme for the current user only.
	 * Body: { scheme, custom?: { dark: {slot:hex}, light: {slot:hex} } }
	 * Partial custom maps merge onto the stored palette. Legacy {accent,custom:#hex}
	 * still migrates via normalize_appearance.
	 */
	public static function hide_integration( WP_REST_Request $request ) {
		$id = (string) $request->get_param( 'id' );
		if ( ! Minn_Admin_Surfaces::hide_integration( $id ) ) {
			return new WP_Error( 'minn_unknown_integration', __( 'That integration is not registered.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		return rest_ensure_response( self::integration_state() );
	}

	public static function unhide_integration( WP_REST_Request $request ) {
		Minn_Admin_Surfaces::unhide_integration( (string) $request->get_param( 'id' ) );
		return rest_ensure_response( self::integration_state() );
	}

	private static function integration_state() {
		// The editor-menu slices ride along so hiding a design source or a
		// slash namespace repaints in the same round trip as surfaces/panels.
		$raw_block_forms = apply_filters( 'minn_admin_block_forms', array() );
		$block_forms     = Minn_Admin::filter_block_forms( $raw_block_forms );
		return array(
			'ok'             => true,
			'surfaces'       => Minn_Admin_Surfaces::for_current_user(),
			'editorPanels'   => Minn_Admin_Surfaces::editor_panels_for_current_user(),
			'hidden'         => Minn_Admin_Surfaces::hidden_for_current_user(),
			'designs'        => Minn_Admin::design_sources(),
			'editorCommands' => Minn_Admin::editor_commands(),
			'blockForms'     => $block_forms,
			'insertBlocks'   => Minn_Admin::insertable_blocks( $raw_block_forms ),
		);
	}

	public static function update_my_appearance( WP_REST_Request $request ) {
		// {id} present = the admin user-edit page targeting another user
		// (permission_callback gated on edit_user); absent = self.
		$uid = self::target_user_id( $request );
		$cur = Minn_Admin::get_user_appearance( $uid );
		// JSON body may put nested custom under get_json_params.
		$json = $request->get_json_params();
		if ( ! is_array( $json ) ) {
			$json = array();
		}
		$raw = array(
			'scheme'       => array_key_exists( 'scheme', $json )
				? $json['scheme']
				: ( $request->has_param( 'scheme' ) ? $request->get_param( 'scheme' ) : $cur['scheme'] ),
			// Only the colors sent change; the rest of the palette stays as
			// stored (Minn_Admin::merge_custom_tokens()).
			'custom'       => array_key_exists( 'custom', $json )
				? Minn_Admin::merge_custom_tokens( $cur['custom'], $json['custom'] )
				: ( $request->has_param( 'custom' ) ? Minn_Admin::merge_custom_tokens( $cur['custom'], $request->get_param( 'custom' ) ) : $cur['custom'] ),
			'defaultAdmin' => array_key_exists( 'defaultAdmin', $json )
				? $json['defaultAdmin']
				: ( $request->has_param( 'defaultAdmin' ) ? $request->get_param( 'defaultAdmin' ) : $cur['defaultAdmin'] ),
			'frontBar'     => array_key_exists( 'frontBar', $json )
				? $json['frontBar']
				: ( $request->has_param( 'frontBar' ) ? $request->get_param( 'frontBar' ) : $cur['frontBar'] ),
			'font'         => array_key_exists( 'font', $json )
				? $json['font']
				: ( $request->has_param( 'font' ) ? $request->get_param( 'font' ) : $cur['font'] ),
		);
		// Legacy accent-only body (no scheme key).
		if ( ! array_key_exists( 'scheme', $json ) && isset( $json['accent'] ) ) {
			$raw = array_merge(
				array(
					'defaultAdmin' => $cur['defaultAdmin'],
					'frontBar'     => $cur['frontBar'],
					'font'         => $cur['font'],
				),
				$json
			);
		}
		$norm = Minn_Admin::save_user_appearance( $uid, $raw );
		return rest_ensure_response( $norm );
	}

	/**
	 * Classify raw session_tokens meta: active (any non-expired), expired
	 * (tokens present but all past expiration), never (empty / absent).
	 * Matches the filtering in user_sessions() — expiration 0 counts as live.
	 */
	public static function classify_session_tokens( $tokens ) {
		if ( ! is_array( $tokens ) || empty( $tokens ) ) {
			return 'never';
		}
		$now = time();
		foreach ( $tokens as $session ) {
			if ( ! is_array( $session ) ) {
				continue;
			}
			$expiration = isset( $session['expiration'] ) ? (int) $session['expiration'] : 0;
			if ( ! $expiration || $expiration >= $now ) {
				return 'active';
			}
		}
		return 'expired';
	}

	/**
	 * User IDs grouped by session status from the raw session_tokens meta.
	 * Only users with non-empty tokens appear in active/expired; everyone
	 * else (no meta, empty array after sign-out) is "never".
	 *
	 * @return array{active:int[],expired:int[]}
	 */
	public static function session_user_ids() {
		global $wpdb;
		$active  = array();
		$expired = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			"SELECT user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key = 'session_tokens'"
		);
		if ( ! is_array( $rows ) ) {
			return array( 'active' => array(), 'expired' => array() );
		}
		foreach ( $rows as $row ) {
			$uid    = (int) $row->user_id;
			// list_users is only the collection gate. WooCommerce and other
			// integrations narrow edit_user per account, and session presence is
			// private user data just like the email returned by the list below.
			if ( ! current_user_can( 'edit_user', $uid ) ) {
				continue;
			}
			// classify_session_tokens only ever inspects an array, and core
			// only ever writes one here, so nothing is lost by decoding with
			// class construction switched off — and the plugin's own rule is
			// that no stored value is decoded into objects.
			$tokens = minn_admin_meta_copy_value( $row->meta_value );
			$class  = self::classify_session_tokens( $tokens );
			if ( 'active' === $class ) {
				$active[] = $uid;
			} elseif ( 'expired' === $class ) {
				$expired[] = $uid;
			}
		}
		return array(
			'active'  => $active,
			'expired' => $expired,
		);
	}

	/**
	 * List users with optional session-status filter. Shape matches the
	 * fields the Users view loads from wp/v2/users (context=edit).
	 */
	/**
	 * POST /users/{id}/remove — take an account off THIS site (multisite).
	 * The user keeps their network account and any other site memberships;
	 * their content here stays attributed to them (core's own remove
	 * semantics — wp-admin's Remove bulk action reassigns nothing either).
	 */
	public static function user_remove_from_site( WP_REST_Request $request ) {
		$id = self::target_user_id( $request );
		if ( $id === get_current_user_id() ) {
			return new WP_Error(
				'cannot_remove_self',
				__( 'You cannot remove your own account from this site.', 'minn-admin' ),
				array( 'status' => 400 )
			);
		}
		$user = get_userdata( $id );
		if ( ! $user || ! is_user_member_of_blog( $id ) ) {
			return new WP_Error(
				'not_a_member',
				__( 'That account is not a member of this site.', 'minn-admin' ),
				array( 'status' => 404 )
			);
		}
		// The remove_user meta cap does NOT protect super admins — wp-admin
		// enforces that at the screen level (its list table never offers
		// Remove against get_super_admins()). Without this, a subsite admin
		// could eject every network administrator from their own site.
		if ( is_super_admin( $id ) ) {
			return new WP_Error(
				'cannot_remove_super_admin',
				__( 'Network administrators cannot be removed from a site here. Manage network administrators in Network Admin.', 'minn-admin' ),
				array( 'status' => 403 )
			);
		}
		$result = remove_user_from_blog( $id, get_current_blog_id() );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return rest_ensure_response( array( 'removed' => true ) );
	}

	/**
	 * POST /users/add-existing — attach an existing network account to this
	 * site by email or username, with a role. Deliberately NOT account
	 * creation: an unknown address gets an honest refusal naming the
	 * network-admin path, never a new user.
	 */
	public static function user_add_existing( WP_REST_Request $request ) {
		$who  = trim( (string) $request->get_param( 'user' ) );
		$role = (string) $request->get_param( 'role' );

		// wp-admin's own vocabulary for assignable roles (editable_roles
		// filter included, so role-manager plugins keep their say).
		$editable = apply_filters( 'editable_roles', wp_roles()->roles );
		if ( '' === $role || ! isset( $editable[ $role ] ) ) {
			return new WP_Error(
				'bad_role',
				__( 'That role cannot be assigned here.', 'minn-admin' ),
				array( 'status' => 400 )
			);
		}

		$network_admin = current_user_can( 'manage_network_users' );

		// Looking an account up by USERNAME is a network administrator's
		// privilege in wp-admin (user-new.php sends everyone else back with
		// update=enter_email), because the answer is an existence oracle over
		// wp_users for the whole network: a site administrator could otherwise
		// walk a username list and learn which accounts exist on sites they
		// have nothing to do with. An email address is different — the caller
		// has to know it already for the lookup to tell them anything.
		if ( str_contains( $who, '@' ) ) {
			$user = get_user_by( 'email', $who );
		} elseif ( $network_admin ) {
			$user = get_user_by( 'login', $who );
		} else {
			return new WP_Error(
				'enter_email',
				__( 'Enter the email address of the account you want to add. Only network administrators can add an account by username.', 'minn-admin' ),
				array( 'status' => 400 )
			);
		}
		if ( ! $user ) {
			return new WP_Error(
				'no_such_user',
				__( 'No account on this network matches that email address. New accounts are created by a network administrator.', 'minn-admin' ),
				array( 'status' => 404 )
			);
		}
		if ( is_user_member_of_blog( $user->ID ) ) {
			// Core's equivalent names nobody, and the invite reply deliberately
			// withholds name, id and email for the same reason.
			return new WP_Error(
				'already_member',
				__( 'That account is already a member of this site.', 'minn-admin' ),
				array( 'status' => 400 )
			);
		}
		// Per-target meta cap, same as every role write in wp-admin. Note this
		// maps to plain promote_users and carries no protection of its own for
		// a network administrator as the TARGET, which is why the next check
		// exists — the same reason remove_user needed one.
		if ( ! current_user_can( 'promote_user', $user->ID ) ) {
			return new WP_Error(
				'cannot_promote',
				__( 'You are not allowed to add that account.', 'minn-admin' ),
				array( 'status' => 403 )
			);
		}
		if ( is_super_admin( $user->ID ) ) {
			if ( $network_admin ) {
				return new WP_Error(
					'cannot_promote',
					__( 'Network administrators are added to a site from Network Admin.', 'minn-admin' ),
					array( 'status' => 403 )
				);
			}
			// Keep the guard, but stop it being distinguishable. Answering 403
			// only for a network administrator's address turns this route into
			// a way of asking which addresses belong to one. Reply exactly as
			// the invite path does, and simply send no invitation: the caller
			// learns nothing they did not already supply.
			return rest_ensure_response(
				array(
					'pending' => true,
					'message' => __( 'Invitation sent. The account holder has to confirm before they join this site.', 'minn-admin' ),
				)
			);
		}

		// Attaching an account outright is a network administrator's action.
		// For anyone else wp-admin sends the account holder a confirmation
		// link and waits, so joining a site is the account holder's decision
		// rather than something a single site's administrator can do to them.
		// Core picks the invitation up again at /newbloguser/<key>/ through
		// maybe_add_existing_user_to_blog(), so nothing else is needed here.
		if ( ! $network_admin ) {
			$key = wp_generate_password( 20, false );
			add_option(
				'new_user_' . $key,
				array(
					'user_id' => $user->ID,
					'email'   => $user->user_email,
					'role'    => $role,
				)
			);

			/** This action is documented in wp-admin/user-new.php */
			do_action( 'invite_user', $user->ID, $editable[ $role ], $key );

			$switched   = switch_to_user_locale( $user->ID );
			$site_title = '' !== get_option( 'blogname' )
				? wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES )
				: wp_parse_url( home_url(), PHP_URL_HOST );
			wp_mail(
				$user->user_email,
				/* translators: Joining confirmation notification email subject. %s: Site title. */
				sprintf( __( '[%s] Joining Confirmation', 'minn-admin' ), $site_title ),
				sprintf(
					/* translators: 1: Site title, 2: Site URL, 3: User role, 4: Activation URL. */
					__(
						'Hi,

You\'ve been invited to join \'%1$s\' at
%2$s with the role of %3$s.

Please click the following link to confirm the invite:
%4$s',
						'minn-admin'
					),
					get_option( 'blogname' ),
					home_url(),
					wp_specialchars_decode( translate_user_role( $editable[ $role ]['name'] ) ),
					home_url( "/newbloguser/$key/" )
				)
			);
			if ( $switched ) {
				restore_previous_locale();
			}

			// Deliberately no name, id or email in the reply: the caller only
			// proved they knew an email address, and confirming whose account
			// it is would hand back more than they came with.
			return rest_ensure_response(
				array(
					'pending' => true,
					'message' => __( 'Invitation sent. The account holder has to confirm before they join this site.', 'minn-admin' ),
				)
			);
		}

		$result = add_user_to_blog( get_current_blog_id(), $user->ID, $role );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return rest_ensure_response(
			array(
				'id'    => $user->ID,
				'name'  => $user->display_name,
				'email' => $user->user_email,
				'roles' => array( $role ),
			)
		);
	}

	public static function list_users( WP_REST_Request $request ) {
		$page     = max( 1, (int) $request->get_param( 'page' ) );
		$per_page = min( 100, max( 1, (int) $request->get_param( 'per_page' ) ) );
		$search   = trim( (string) $request->get_param( 'search' ) );
		$roles    = trim( (string) $request->get_param( 'roles' ) );
		$orderby  = (string) $request->get_param( 'orderby' );
		$order    = strtoupper( (string) $request->get_param( 'order' ) ) === 'ASC' ? 'ASC' : 'DESC';
		$session  = (string) $request->get_param( 'session' );
		if ( ! in_array( $session, array( 'all', 'active', 'expired', 'never' ), true ) ) {
			$session = 'all';
		}

		$orderby_map = array(
			'id'              => 'ID',
			'name'            => 'display_name',
			'email'           => 'user_email',
			'registered_date' => 'user_registered',
			'slug'            => 'user_nicename',
		);
		$wp_orderby = isset( $orderby_map[ $orderby ] ) ? $orderby_map[ $orderby ] : 'user_registered';

		$args = array(
			'number'  => $per_page,
			'paged'   => $page,
			'orderby' => $wp_orderby,
			'order'   => $order,
			'fields'  => 'ID',
		);
		if ( $search !== '' ) {
			$args['search']         = '*' . $search . '*';
			$args['search_columns'] = array( 'user_login', 'user_nicename', 'user_email', 'display_name' );
		}
		if ( $roles !== '' ) {
			// Core REST accepts a single role or comma list; WP_User_Query takes one role
			// or role__in for multiple.
			$role_list = array_values( array_filter( array_map( 'sanitize_key', explode( ',', $roles ) ) ) );
			if ( count( $role_list ) === 1 ) {
				$args['role'] = $role_list[0];
			} elseif ( $role_list ) {
				$args['role__in'] = $role_list;
			}
		}

		if ( 'all' !== $session ) {
			$buckets = self::session_user_ids();
			if ( 'active' === $session ) {
				$ids = $buckets['active'];
			} elseif ( 'expired' === $session ) {
				$ids = $buckets['expired'];
			} else {
				// never: everyone not currently active or holding only-expired tokens
				$known = array_values( array_unique( array_merge( $buckets['active'], $buckets['expired'] ) ) );
				if ( $known ) {
					$args['exclude'] = $known;
				}
				$ids = null;
			}
			if ( null !== $ids ) {
				if ( ! $ids ) {
					$response = rest_ensure_response( array() );
					$response->header( 'X-WP-Total', 0 );
					$response->header( 'X-WP-TotalPages', 0 );
					return $response;
				}
				$args['include'] = $ids;
			}
		}

		$query = new WP_User_Query( $args );
		$total = (int) $query->get_total();
		$ids   = array_map( 'intval', (array) $query->get_results() );
		$items = array();
		foreach ( $ids as $uid ) {
			// Match core's users collection in edit context: a delegated
			// list_users capability does not override per-account edit_user
			// restrictions (notably WooCommerce shop managers). On a network
			// a site's administrator edits no one else's account (edit_user
			// maps to manage_network_users there) yet promotes and removes
			// the site's members, so those rows stay, as wp-admin's Users
			// screen lists them; the client offers only the role and
			// removal controls for them.
			if ( ! current_user_can( 'edit_user', $uid )
				&& ! ( is_multisite() && ( current_user_can( 'promote_user', $uid ) || current_user_can( 'remove_user', $uid ) ) ) ) {
				continue;
			}
			$user = get_userdata( $uid );
			if ( ! $user ) {
				continue;
			}
			$item = array(
				'id'              => $uid,
				'name'            => $user->display_name,
				'email'           => $user->user_email,
				'roles'           => array_values( $user->roles ),
				'registered_date' => mysql_to_rfc3339( $user->user_registered ),
				'avatar_urls'     => rest_get_avatar_urls( $user->user_email ),
			);
			// Multisite: the client hides per-site role/removal controls for
			// network administrators (wp-admin's list table does the same —
			// their power doesn't ride the per-site role anyway).
			if ( is_multisite() && is_super_admin( $uid ) ) {
				$item['super'] = true;
			}
			// Same shape as the User Switching REST field when the plugin is active.
			if ( class_exists( 'user_switching' ) && method_exists( 'user_switching', 'maybe_switch_url' ) ) {
				$url = user_switching::maybe_switch_url( $user );
				$item['minn_switch_url'] = $url ? str_replace( '&amp;', '&', $url ) : '';
			}
			$items[] = $item;
		}

		$pages    = $per_page > 0 ? (int) ceil( $total / $per_page ) : 0;
		$response = rest_ensure_response( $items );
		$response->header( 'X-WP-Total', $total );
		$response->header( 'X-WP-TotalPages', max( 1, $pages ) );
		if ( 0 === $total ) {
			$response->header( 'X-WP-TotalPages', 0 );
		}
		return $response;
	}

	/**
	 * Active login sessions for a user, from the session_tokens user meta.
	 */
	public static function user_sessions( WP_REST_Request $request ) {
		$uid    = self::target_user_id( $request );
		$tokens = get_user_meta( $uid, 'session_tokens', true );
		$tokens = is_array( $tokens ) ? $tokens : array();

		// Flag the requester's own current session so the UI can warn.
		$current = '';
		if ( get_current_user_id() === $uid && function_exists( 'wp_get_session_token' ) ) {
			$token   = wp_get_session_token();
			$current = function_exists( 'hash' ) ? hash( 'sha256', $token ) : sha1( $token );
		}

		// Match core: only NON-EXPIRED tokens are real sessions.
		// get_user_meta reads the raw store, which can hold expired tokens
		// WordPress has not garbage-collected yet (GC is probabilistic);
		// core's WP_Session_Tokens::get_all() filters them via is_still_valid,
		// so list them the same way rather than showing dead sessions.
		// Where a session came from (IP, browser, sign-in time) is the
		// account holder's own business and an administrator's when
		// reviewing an account; core shows it to nobody else, not even a
		// role that may edit the user (WooCommerce hands shop managers
		// edit_user over every customer). Everyone else still gets the
		// session count and the sign-out verbs. The expiry counts as
		// detail too: core sets it to the sign-in time plus two or fourteen
		// days, so it gives the sign-in time back to the second. On a
		// network the reviewer is the network's owner, not whoever holds a
		// network capability through some site's role.
		$detail = get_current_user_id() === $uid
			|| ( is_multisite() ? Minn_Admin::network_owner() : current_user_can( 'manage_options' ) );
		$now    = time();
		$items  = array();
		foreach ( $tokens as $verifier => $session ) {
			$expiration = isset( $session['expiration'] ) ? (int) $session['expiration'] : 0;
			if ( $expiration && $expiration < $now ) {
				continue;
			}
			$items[] = array(
				'verifier'   => $verifier,
				'ip'         => $detail && isset( $session['ip'] ) ? $session['ip'] : '',
				'ua'         => $detail && isset( $session['ua'] ) ? $session['ua'] : '',
				'login'      => $detail && isset( $session['login'] ) ? (int) $session['login'] : 0,
				'expiration' => $detail ? $expiration : 0,
				'current'    => $verifier === $current,
			);
		}
		usort( $items, function ( $a, $b ) {
			return $b['login'] - $a['login'];
		} );

		return rest_ensure_response( array( 'sessions' => $items ) );
	}

	/**
	 * Destroy every session for a user (keeps the requester's own current
	 * session when acting on themselves, so they aren't logged out mid-action).
	 */
	public static function destroy_all_sessions( WP_REST_Request $request ) {
		$uid     = self::target_user_id( $request );
		$manager = WP_Session_Tokens::get_instance( $uid );
		if ( get_current_user_id() === $uid ) {
			$manager->destroy_others( wp_get_session_token() );
		} else {
			$manager->destroy_all();
		}
		return rest_ensure_response( array( 'ok' => true ) );
	}

	/**
	 * Destroy a single session by its verifier hash.
	 */
	public static function destroy_session( WP_REST_Request $request ) {
		$uid = self::target_user_id( $request );
		// The URL segment, not the parameter chain: Minn_Admin::path_param( $request, 'verifier' ) also
		// resolves from the body and the query string, so a caller could aim
		// the route's own regex at one value and this at another. Same rule as
		// target_user_id() above.
		$url      = $request->get_url_params();
		$verifier = isset( $url['verifier'] ) ? (string) $url['verifier'] : '';
		$tokens   = get_user_meta( $uid, 'session_tokens', true );
		if ( ! is_array( $tokens ) || ! isset( $tokens[ $verifier ] ) ) {
			return new WP_Error( 'not_found', __( 'Session not found', 'minn-admin' ), array( 'status' => 404 ) );
		}
		unset( $tokens[ $verifier ] );
		update_user_meta( $uid, 'session_tokens', $tokens );
		return rest_ensure_response( array( 'ok' => true ) );
	}

	/**
	 * Email the user WordPress's standard password-reset link.
	 */
	public static function user_reset_password( WP_REST_Request $request ) {
		$user = get_userdata( self::target_user_id( $request ) );
		if ( ! $user ) {
			return new WP_Error( 'not_found', __( 'User not found.', 'minn-admin' ), array( 'status' => 404 ) );
		}
		// Super admins on multisite need network-level rights.
		if ( is_multisite() && is_super_admin( $user->ID ) && ! current_user_can( 'manage_network_users' ) ) {
			return new WP_Error( 'forbidden', __( 'You cannot reset a super admin password.', 'minn-admin' ), array( 'status' => 403 ) );
		}
		$result = retrieve_password( $user->user_login );
		if ( true !== $result ) {
			$msg = is_wp_error( $result ) ? $result->get_error_message() : __( 'Could not send the reset email.', 'minn-admin' );
			return new WP_Error( 'reset_failed', $msg, array( 'status' => 500 ) );
		}
		return rest_ensure_response( array(
			'ok'    => true,
			'email' => $user->user_email,
		) );
	}

	/**
	 * Email the user WordPress's new-account message, as core's Add User
	 * screen does when its notification box is ticked.
	 */
	public static function user_send_welcome( WP_REST_Request $request ) {
		$user = get_userdata( self::target_user_id( $request ) );
		if ( ! $user ) {
			return new WP_Error( 'not_found', __( 'User not found.', 'minn-admin' ), array( 'status' => 404 ) );
		}
		// The message carries a set-password link, and on a network only a
		// super admin may hand one to another super admin (core's edit_user).
		if ( is_multisite() && is_super_admin( $user->ID ) && ! Minn_Admin::network_owner() ) {
			return new WP_Error( 'forbidden', __( 'You cannot send a super admin a password link.', 'minn-admin' ), array( 'status' => 403 ) );
		}
		// A site that turned resets off for this account (a forced-2FA or
		// lockdown plugin) would make the email skip itself; say so instead.
		// wp_is_password_reset_allowed_for_user() is WP 6.3+; before it, the
		// same allow_password_reset filter is the whole test.
		$allowed = function_exists( 'wp_is_password_reset_allowed_for_user' )
			? wp_is_password_reset_allowed_for_user( $user )
			: apply_filters( 'allow_password_reset', true, $user->ID );
		if ( true !== $allowed ) {
			return new WP_Error( 'minn_welcome_blocked', __( 'This site does not let this account set a password by email, so WordPress sent no email.', 'minn-admin' ), array( 'status' => 409 ) );
		}
		// wp_new_user_notification() returns nothing and also stays silent
		// when a plugin turns this email off. Its email filter runs only once
		// a set-password key exists and the email is being sent; a failed
		// send shows only on wp_mail_failed, which can also carry another
		// email that fails meanwhile, so only one addressed to them counts.
		$built  = false;
		$failed = null;
		$mark   = static function ( $email ) use ( &$built ) {
			$built = true;
			return $email;
		};
		$catch  = static function ( $error ) use ( &$failed, $user ) {
			$data = is_wp_error( $error ) ? $error->get_error_data() : null;
			$to   = is_array( $data ) && isset( $data['to'] ) ? (array) $data['to'] : null;
			if ( null === $to || in_array( $user->user_email, array_map( 'strval', $to ), true ) ) {
				$failed = $error;
			}
		};
		add_filter( 'wp_new_user_notification_email', $mark, PHP_INT_MAX );
		add_action( 'wp_mail_failed', $catch );
		wp_send_new_user_notifications( $user->ID, 'user' );
		remove_action( 'wp_mail_failed', $catch );
		remove_filter( 'wp_new_user_notification_email', $mark, PHP_INT_MAX );
		// The function is pluggable, and a replacement need not run that
		// filter: only core's own silence means nothing went out.
		$core_sender = realpath( ( new ReflectionFunction( 'wp_new_user_notification' ) )->getFileName() ) === realpath( ABSPATH . WPINC . '/pluggable.php' );
		if ( ! $built && $core_sender ) {
			return new WP_Error( 'minn_welcome_off', __( 'A plugin on this site turned off the new-account email, so WordPress sent none.', 'minn-admin' ), array( 'status' => 409 ) );
		}
		if ( $failed instanceof WP_Error ) {
			// The mailer's own text can carry server or API detail: the log
			// keeps it, the caller gets the plain fact.
			error_log( sprintf( 'minn_welcome_failed user=%d target=%d error="%s"', get_current_user_id(), $user->ID, str_replace( '"', "'", $failed->get_error_message() ) ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return new WP_Error( 'minn_welcome_failed', __( 'The account email could not be sent. Check that this site can send email.', 'minn-admin' ), array( 'status' => 500 ) );
		}
		return rest_ensure_response( array(
			'ok'    => true,
			'email' => $user->user_email,
		) );
	}

	/**
	 * Send a styled HTML email to a user: as the site for an administrator,
	 * From the sender's own address otherwise (delegated_sender()).
	 */
	public static function user_send_email( WP_REST_Request $request ) {
		$user = get_userdata( self::target_user_id( $request ) );
		if ( ! $user ) {
			return new WP_Error( 'not_found', __( 'User not found.', 'minn-admin' ), array( 'status' => 404 ) );
		}
		$subject = trim( (string) $request['subject'] );
		$message = trim( (string) $request['message'] );
		if ( '' === $subject || '' === $message ) {
			return new WP_Error( 'invalid', __( 'Subject and message are required.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		if ( ! is_email( $user->user_email ) ) {
			return new WP_Error( 'invalid_email', __( 'This user has no valid email address.', 'minn-admin' ), array( 'status' => 400 ) );
		}

		$sender = self::delegated_sender();
		if ( is_wp_error( $sender ) ) {
			return $sender;
		}

		$who  = $user->display_name ? $user->display_name : $user->user_login;
		$html = self::minn_email_html( $subject, $message, $who );
		$sent = self::minn_send_html_mail( $user->user_email, $subject, $html, $sender );
		if ( is_wp_error( $sent ) ) {
			return $sent;
		}
		return rest_ensure_response( array(
			'ok'    => true,
			'email' => $user->user_email,
		) );
	}

	/**
	 * Reply to a Forms family entry with a styled HTML email.
	 *
	 * The entry is read through its surface's own detail route
	 * (collection.detail.sectionsRoute) as the current user, so the plugin's
	 * view permission applies, and the reply goes only to an email address
	 * among the entry's answers.
	 *
	 * @param WP_REST_Request $request { surface, id, to?, subject, message }.
	 * @return WP_REST_Response|WP_Error
	 */
	/**
	 * Who may email a form entry's submitter from the site. A forms surface's
	 * own cap is only its view floor ('read' for the bundled ones, the vendor
	 * gating each entry), and anyone can plant an address in an entry by
	 * submitting the form, so the reply asks more: the descriptor's replyCap
	 * (Gravity Forms declares its entry-notes cap, which its own "email this
	 * note" needs), else manage_options.
	 *
	 * @param array $surface A forms surface descriptor.
	 * @return bool
	 */
	public static function can_reply_to_entries( $surface ) {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}
		$cap = $surface['collection']['detail']['replyCap'] ?? '';
		return is_string( $cap ) && '' !== $cap && current_user_can( $cap );
	}

	public static function entry_reply( WP_REST_Request $request ) {
		$unavailable = new WP_Error( 'not_found', __( 'That form entry is not available.', 'minn-admin' ), array( 'status' => 404 ) );
		$sid         = (string) $request['surface'];
		$all         = Minn_Admin_Surfaces::all();
		$surface     = isset( $all[ $sid ] ) && is_array( $all[ $sid ] ) ? $all[ $sid ] : null;
		if ( ! $surface || 'forms' !== ( $surface['family'] ?? '' ) || empty( $surface['collection']['detail']['sectionsRoute'] ) ) {
			return $unavailable;
		}
		if ( ! current_user_can( isset( $surface['cap'] ) ? (string) $surface['cap'] : 'manage_options' ) ) {
			return $unavailable;
		}
		if ( ! self::can_reply_to_entries( $surface ) ) {
			return new WP_Error( 'rest_forbidden', __( 'Your account can’t email people who submit this form.', 'minn-admin' ), array( 'status' => 403 ) );
		}
		$route = str_replace( '{id}', rawurlencode( (string) $request['id'] ), (string) $surface['collection']['detail']['sectionsRoute'] );
		$parts = wp_parse_url( '/' . ltrim( $route, '/' ) );
		$inner = new WP_REST_Request( 'GET', isset( $parts['path'] ) ? $parts['path'] : '' );
		if ( ! empty( $parts['query'] ) ) {
			wp_parse_str( $parts['query'], $query );
			$inner->set_query_params( $query );
		}
		$res = rest_do_request( $inner );
		if ( $res->is_error() || 200 !== $res->get_status() ) {
			$err = $res->as_error();
			return is_wp_error( $err ) ? $err : $unavailable;
		}
		$data   = (array) $res->get_data();
		$groups = isset( $data['sections'] ) && is_array( $data['sections'] ) ? array_values( $data['sections'] ) : array();
		// The answers: the group titled like "Response", else the first (the
		// same reading the entry page and card apply).
		$answers = array();
		foreach ( $groups as $g ) {
			if ( is_array( $g ) && preg_match( '/response/i', (string) ( $g['title'] ?? '' ) ) ) {
				$answers = (array) ( $g['rows'] ?? array() );
				break;
			}
		}
		if ( ! $answers && isset( $groups[0]['rows'] ) ) {
			$answers = (array) $groups[0]['rows'];
		}
		$addresses = array();
		$name      = '';
		foreach ( $answers as $row ) {
			if ( ! is_array( $row ) || ! is_scalar( $row['value'] ?? null ) ) {
				continue;
			}
			$value = trim( (string) $row['value'] );
			$type  = (string) ( $row['type'] ?? '' );
			if ( is_email( $value ) ) {
				// Typed email answers first.
				if ( 'email' === $type ) {
					array_unshift( $addresses, $value );
				} else {
					$addresses[] = $value;
				}
			} elseif ( '' === $name && ( 'name' === $type || preg_match( '/^(full\s*)?name$|your name|first name/i', (string) ( $row['label'] ?? '' ) ) ) ) {
				$name = $value;
			}
		}
		$addresses = array_values( array_unique( $addresses ) );
		$to        = (string) $request['to'];
		if ( '' !== $to ) {
			$match = '';
			foreach ( $addresses as $a ) {
				if ( strtolower( $a ) === strtolower( $to ) ) {
					$match = $a;
					break;
				}
			}
			if ( '' === $match ) {
				return new WP_Error( 'invalid_email', __( 'That address is not on this entry.', 'minn-admin' ), array( 'status' => 400 ) );
			}
			$to = $match;
		} else {
			$to = $addresses ? $addresses[0] : '';
		}
		if ( ! is_email( $to ) ) {
			return new WP_Error( 'invalid_email', __( 'This entry has no email address to reply to.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		$subject = trim( (string) $request['subject'] );
		$message = trim( (string) $request['message'] );
		if ( '' === $subject || '' === $message ) {
			return new WP_Error( 'invalid', __( 'Subject and message are required.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		$sender = self::delegated_sender();
		if ( is_wp_error( $sender ) ) {
			return $sender;
		}
		// "Hi Jordan," reads better than the full name; no name, "Hi there,".
		$first = $name ? strtok( wp_strip_all_tags( $name ), " \t" ) : '';
		$who   = $first ? $first : __( 'there', 'minn-admin' );
		$sent  = self::minn_send_html_mail( $to, $subject, self::minn_email_html( $subject, $message, $who ), $sender );
		if ( is_wp_error( $sent ) ) {
			return $sent;
		}
		return rest_ensure_response( array(
			'ok'    => true,
			'email' => $to,
		) );
	}

	/**
	 * Send a styled HTML email to an order's billing address (order context).
	 */
	/** Order ids carrying a coupon's code in a coupon line, newest first. */
	public static function coupon_orders( WP_REST_Request $request ) {
		global $wpdb;
		$url = $request->get_url_params();
		$id  = absint( $url['id'] ?? 0 );
		if ( 'shop_coupon' !== get_post_type( $id ) ) {
			return new WP_Error( 'rest_not_found', __( 'No such coupon.', 'minn-admin' ), array( 'status' => 404 ) );
		}
		$code  = ( new WC_Coupon( $id ) )->get_code();
		$per   = 20;
		$page  = max( 1, (int) $request['page'] );
		$table = $wpdb->prefix . 'woocommerce_order_items';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids   = '' === $code ? array() : $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT order_id FROM {$table} WHERE order_item_type = 'coupon' AND order_item_name = %s ORDER BY order_id DESC LIMIT %d OFFSET %d", $code, $per, ( $page - 1 ) * $per ) );
		$total = '' === $code ? 0 : (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT( DISTINCT order_id ) FROM {$table} WHERE order_item_type = 'coupon' AND order_item_name = %s", $code ) );
		// phpcs:enable
		return rest_ensure_response(
			array(
				'ids'      => array_map( 'intval', $ids ),
				'total'    => $total,
				'per_page' => $per,
			)
		);
	}

	public static function order_send_email( WP_REST_Request $request ) {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return new WP_Error( 'no_wc', __( 'WooCommerce is not available.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		$order = wc_get_order( self::target_order_id( $request ) );
		if ( ! $order ) {
			return new WP_Error( 'not_found', __( 'Order not found.', 'minn-admin' ), array( 'status' => 404 ) );
		}
		$to = $order->get_billing_email();
		if ( ! is_email( $to ) ) {
			return new WP_Error( 'invalid_email', __( 'This order has no valid billing email.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		$subject = trim( (string) $request['subject'] );
		$message = trim( (string) $request['message'] );
		if ( '' === $subject || '' === $message ) {
			return new WP_Error( 'invalid', __( 'Subject and message are required.', 'minn-admin' ), array( 'status' => 400 ) );
		}

		$who = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		if ( '' === $who ) {
			$who = $to;
		}
		// CTA: payment link when unpaid, else the customer view-order URL.
		$cta_url   = $order->needs_payment() ? $order->get_checkout_payment_url() : $order->get_view_order_url();
		$cta_label = $order->needs_payment() ? 'Pay for order #' . $order->get_order_number() : 'View order #' . $order->get_order_number();
		$html      = self::minn_email_html( $subject, $message, $who, $cta_url, $cta_label );
		// A free subject and body are not WooCommerce's customer note (a
		// fixed subject from the store's sender), so order staff below an
		// administrator write From their own address, as every other Minn
		// composer has them do.
		$sender = self::delegated_sender();
		if ( is_wp_error( $sender ) ) {
			return $sender;
		}
		$sent = self::minn_send_html_mail( $to, $subject, $html, $sender );
		if ( is_wp_error( $sent ) ) {
			return $sent;
		}
		$order->add_order_note(
			sprintf(
				/* translators: 1: admin name, 2: subject */
				__( 'Minn Admin email sent by %1$s: %2$s', 'minn-admin' ),
				wp_get_current_user()->display_name,
				$subject
			),
			false,
			true
		);
		return rest_ensure_response( array(
			'ok'    => true,
			'email' => $to,
		) );
	}

	/**
	 * Payment gateways for the order payment picker.
	 *
	 * Mirrors the wp-admin order screen exactly (class-wc-meta-box-order-data):
	 * every registered gateway, gated by the raw enabled flag, labeled by
	 * get_title() — the filtered/overridable title wp-admin both renders in
	 * its dropdown and stores as payment_method_title on save. wc/v3's
	 * payment_gateways route serves the raw title property instead, which
	 * diverges on gateways that compute their title (Stripe-style).
	 */
	public static function wc_payment_gateways() {
		$out = array();
		if ( function_exists( 'WC' ) && WC()->payment_gateways ) {
			foreach ( WC()->payment_gateways->payment_gateways() as $gateway ) {
				try {
					$title = (string) $gateway->get_title();
				} catch ( \Throwable $e ) {
					$title = (string) $gateway->title;
				}
				$out[] = array(
					'id'      => $gateway->id,
					'title'   => '' !== $title ? $title : (string) $gateway->get_method_title(),
					'enabled' => 'yes' === $gateway->enabled,
				);
			}
		}
		return array( 'gateways' => $out );
	}

	/**
	 * Refund accounting for one order — what wc/v3 leaves out.
	 *
	 * Serves the refund history with dates and refunder names (resolved
	 * server-side), per-line refunded quantities/totals through the order's
	 * own accounting (REST refund line items don't expose _refunded_item_id,
	 * so a client can't reliably match them back to lines), and whether this
	 * order's gateway can push money back itself.
	 */
	/**
	 * Map order ids to the subscription they belong to, if any.
	 *
	 * WooCommerce Subscriptions owns this relation and answers it through its
	 * own helper, which knows both storage layouts (post meta and HPOS). We
	 * never read `_subscription_renewal` ourselves for that reason.
	 *
	 * Returns { orderId: { kind, subscription } } and omits unrelated orders
	 * entirely, so a store without subscriptions answers with an empty object
	 * rather than a page of nulls.
	 */
	public static function wc_order_subscription_relations( WP_REST_Request $request ) {
		if ( ! function_exists( 'wcs_get_subscriptions_for_order' ) ) {
			return new \stdClass(); // WCS inactive: nothing relates to anything.
		}
		$ids = array_filter( array_map( 'absint', explode( ',', (string) $request['ids'] ) ) );
		// A list page is 20 rows; the cap is for a caller that asks for more.
		$ids = array_slice( array_values( array_unique( $ids ) ), 0, 60 );
		$out = array();
		foreach ( $ids as $id ) {
			// The route capability answers whether the caller may work with
			// orders at all. WooCommerce's mapped meta capability answers the
			// separate question this batch endpoint must ask for every supplied
			// ID, including HPOS orders without a normal wp_posts row.
			if ( ! current_user_can( 'edit_post', $id ) ) {
				continue;
			}
			$found = null;
			$all   = array();
			foreach ( array( 'parent', 'renewal', 'resubscribe', 'switch' ) as $kind ) {
				$args = array( 'order_type' => $kind );
				// A permanent delete of a (trashed) parent order also deletes
				// trashed subscriptions (WCS maybe_delete_subscription looks
				// them up with any + trash), so the warning must see them.
				if ( 'parent' === $kind && $request->get_param( 'include_trash' ) ) {
					$args['subscription_status'] = array( 'any', 'trash' );
				}
				$subs = wcs_get_subscriptions_for_order( $id, $args );
				if ( empty( $subs ) ) {
					continue;
				}
				$found = array( $kind, reset( $subs ) );
				// One checkout can start a subscription per billing schedule;
				// WCS cancels or deletes every one, so name every one.
				foreach ( $subs as $one ) {
					$all[] = (string) $one->get_order_number();
				}
				break;
			}
			if ( ! $found ) {
				continue;
			}
			list( $kind, $sub ) = $found;
			$status = $sub->get_status();
			$out[ (string) $id ] = array(
				'kind'         => $kind,
				'numbers'      => $all,
				'subscription' => array(
					'id'                     => $sub->get_id(),
					'number'                 => (string) $sub->get_order_number(),
					'status'                 => $status,
					'status_label'           => function_exists( 'wcs_get_subscription_status_name' )
						? wcs_get_subscription_status_name( $status )
						: $status,
					'total'                  => wc_format_decimal( $sub->get_total(), wc_get_price_decimals() ),
					'currency'               => $sub->get_currency(),
					'billing_period'         => $sub->get_billing_period(),
					'billing_interval'       => $sub->get_billing_interval(),
					// WCS returns GMT unless asked otherwise, which is the
					// shape the rest of the subscription surface reads.
					'next_payment_date_gmt'  => $sub->get_date( 'next_payment' ) ? $sub->get_date( 'next_payment' ) : null,
				),
			);
		}
		return empty( $out ) ? new \stdClass() : $out;
	}

	/**
	 * The order's transaction link, resolved the way WooCommerce's order data
	 * meta box does it: the gateway registered under the order's payment
	 * method (never "other"), asked through its own get_transaction_url(),
	 * which is where Stripe picks its live or test dashboard. Null when the
	 * order has no transaction ID or the gateway offers no link.
	 *
	 * @param array $data Prepared wc/v3 order response.
	 * @return array|null { url, provider }
	 */
	public static function wc_order_transaction_link( $data, $field_name = '', $request = null ) {
		// Absent _fields (every ordinary order response, webhooks included)
		// means nobody asked; wp_parse_list( null ) would also raise a PHP 8.1
		// deprecation per order.
		$raw_fields = ( $request instanceof WP_REST_Request ) ? $request->get_param( '_fields' ) : null;
		if ( empty( $raw_fields ) ) {
			return null;
		}
		$asked = wp_parse_list( $raw_fields );
		$named = false;
		foreach ( $asked as $f ) {
			if ( 'minn_transaction' === $f || 0 === strpos( $f, 'minn_transaction.' ) ) {
				$named = true;
				break;
			}
		}
		if ( ! $named ) {
			return null;
		}
		$id    = isset( $data['id'] ) ? absint( $data['id'] ) : 0;
		$order = ( $id && function_exists( 'wc_get_order' ) ) ? wc_get_order( $id ) : false;
		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			return null;
		}
		$method = (string) $order->get_payment_method();
		if ( '' === $method || 'other' === $method || '' === (string) $order->get_transaction_id() ) {
			return null;
		}
		try {
			$gateways = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
			if ( empty( $gateways[ $method ] ) ) {
				return null;
			}
			$gateway = $gateways[ $method ];
			$url     = (string) $gateway->get_transaction_url( $order );
			// The admin-facing name ("Stripe"), not the checkout title the
			// customer saw ("Credit / Debit Card").
			$provider = (string) $gateway->get_method_title();
		} catch ( \Throwable $e ) {
			return null;
		}
		// The URL passes through the woocommerce_get_transaction_url filter,
		// so only a web link survives into an href.
		$url = esc_url_raw( $url, array( 'http', 'https' ) );
		if ( '' === $url ) {
			return null;
		}
		return array(
			'url'      => $url,
			'provider' => wp_strip_all_tags( $provider ),
		);
	}

	/**
	 * POST minn-admin/v1/wc/orders/{id}/restore — take an order back out of
	 * the Trash. WC_Order::untrash() runs through whichever data store the
	 * site uses (posts or HPOS tables) and puts back the status the order
	 * had when it was trashed, the same path wp-admin's Restore takes.
	 */
	public static function wc_order_restore( WP_REST_Request $request ) {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( self::target_order_id( $request ) ) : false;
		// Orders only: a subscription's trash runs through WooCommerce
		// Subscriptions' own restore rules, and a refund is never trashed.
		if ( ! $order || ! is_a( $order, 'WC_Order' ) || 'shop_order' !== $order->get_type() ) {
			return new WP_Error( 'not_found', __( 'Order not found.', 'minn-admin' ), array( 'status' => 404 ) );
		}
		if ( 'trash' !== $order->get_status() ) {
			return new WP_Error( 'not_trashed', __( 'This order is not in the Trash.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		// The return value is not the verdict: when the old status no longer
		// exists, HPOS restores the order as pending and then reports failure
		// (it compares "wc-pending" with "pending"). Whether the order left
		// the Trash is what counts.
		// HPOS: WooCommerce's own Restore is the order's untrash() (it sets
		// the old status and saves). Posts storage: wp-admin's Restore is
		// wp_untrash_post() alone, with WooCommerce's wp_untrash_post_status
		// filter putting the old status back; untrash() there runs a full
		// status transition (trash -> failed restored a renewal's failure and
		// put its subscription on hold), so do what post.php does.
		$hpos = class_exists( '\\Automattic\\WooCommerce\\Utilities\\OrderUtil' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		try {
			if ( $hpos ) {
				$order->untrash();
			} else {
				wp_untrash_post( $order->get_id() );
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		$order = wc_get_order( $order->get_id() );
		if ( ! $order || 'trash' === $order->get_status() ) {
			return new WP_Error( 'restore_failed', __( 'The order could not be restored.', 'minn-admin' ), array( 'status' => 500 ) );
		}
		return array(
			'id'     => $order->get_id(),
			'status' => $order->get_status(),
		);
	}

	public static function wc_order_refund_state( WP_REST_Request $request ) {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return new WP_Error( 'no_wc', __( 'WooCommerce is not available.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		$order = wc_get_order( self::target_order_id( $request ) );
		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			return new WP_Error( 'not_found', __( 'Order not found.', 'minn-admin' ), array( 'status' => 404 ) );
		}

		$refunds = array();
		foreach ( $order->get_refunds() as $refund ) {
			$by   = (int) $refund->get_refunded_by();
			$user = $by ? get_userdata( $by ) : false;
			$date = $refund->get_date_created();
			$refunds[] = array(
				'id'     => $refund->get_id(),
				'date'   => $date ? $date->date( 'c' ) : null,
				'amount' => (float) $refund->get_amount(),
				'reason' => (string) $refund->get_reason(),
				'by'     => $user ? $user->display_name : '',
			);
		}

		$lines = array();
		foreach ( $order->get_items() as $item_id => $item ) {
			$lines[ $item_id ] = array(
				// get_qty_refunded_for_item returns a negative count.
				'qty_refunded'   => abs( (int) $order->get_qty_refunded_for_item( $item_id ) ),
				'total_refunded' => abs( (float) $order->get_total_refunded_for_item( $item_id ) ),
			);
		}

		$gateway_out = null;
		$gateway     = function_exists( 'wc_get_payment_gateway_by_order' ) ? wc_get_payment_gateway_by_order( $order ) : false;
		if ( $gateway ) {
			try {
				$title = (string) $gateway->get_title();
			} catch ( \Throwable $e ) {
				$title = (string) $gateway->title;
			}
			$can = false;
			try {
				// can_refund_order also checks credentials where the gateway
				// implements it (Stripe-style); supports() alone over-promises.
				$can = method_exists( $gateway, 'can_refund_order' )
					? (bool) $gateway->can_refund_order( $order )
					: $gateway->supports( 'refunds' );
			} catch ( \Throwable $e ) {
				$can = false;
			}
			$gateway_out = array(
				'id'         => $gateway->id,
				'title'      => '' !== $title ? $title : (string) $gateway->get_method_title(),
				'can_refund' => $can,
			);
		}

		return array(
			'refunds' => $refunds,
			'lines'   => $lines,
			'gateway' => $gateway_out,
		);
	}

	/**
	 * List WooCommerce emails that can be re-triggered for an order.
	 */
	/**
	 * Order-scoped transactional emails only — never account/reset.
	 *
	 * The listing filtered on this while the trigger walked the whole
	 * WC()->mailer() registry, so a shop_manager could fire
	 * customer_new_account or customer_reset_password (or any third-party
	 * WC_Email) with the order-email signature. WC_Email_Customer_New_Account
	 * reads trigger( $order_id, $order ) as trigger( $user_id, $user_pass ) and
	 * mails whichever user holds that numeric id a set-password link they never
	 * asked for. Both handlers use this list now.
	 *
	 * @return string[]
	 */
	private static function order_email_allowlist() {
		return array(
			'new_order',
			'cancelled_order',
			'failed_order',
			'customer_on_hold_order',
			'customer_processing_order',
			'customer_completed_order',
			'customer_refunded_order',
			'customer_invoice',
			'customer_note',
			'customer_failed_order',
			'customer_cancelled_order',
		);
	}

	/**
	 * Whether an order email fits the order as it stands, by WooCommerce's
	 * own rule for sending one from an order (OrderActionsRestController):
	 * the invoice for any order, a status email only while the order is in
	 * that status, the refund email only once something was refunded. The
	 * admin "new order" email is its own order action, and a customer note
	 * resends a note the customer was already sent. Anything else would tell
	 * a customer their order was completed, cancelled or refunded when it
	 * was not.
	 *
	 * @param WC_Order $order    Order.
	 * @param string   $email_id WC_Email id.
	 * @return bool
	 */
	private static function order_email_fits( $order, $email_id ) {
		$status = (string) $order->get_status();
		$map    = array(
			'cancelled_order'           => 'cancelled',
			'failed_order'              => 'failed',
			'customer_on_hold_order'    => 'on-hold',
			'customer_processing_order' => 'processing',
			'customer_completed_order'  => 'completed',
			'customer_failed_order'     => 'failed',
			'customer_cancelled_order'  => 'cancelled',
		);
		if ( isset( $map[ $email_id ] ) ) {
			return $map[ $email_id ] === $status;
		}
		if ( 'customer_refunded_order' === $email_id ) {
			return 'refunded' === $status || (float) $order->get_total_refunded() > 0;
		}
		return in_array( $email_id, array( 'new_order', 'customer_invoice', 'customer_note' ), true );
	}

	public static function order_list_emails( WP_REST_Request $request ) {
		if ( ! function_exists( 'WC' ) || ! function_exists( 'wc_get_order' ) ) {
			return new WP_Error( 'no_wc', __( 'WooCommerce is not available.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		$order = wc_get_order( self::target_order_id( $request ) );
		if ( ! $order ) {
			return new WP_Error( 'not_found', __( 'Order not found.', 'minn-admin' ), array( 'status' => 404 ) );
		}
		$allow = self::order_email_allowlist();
		$out = array();
		foreach ( WC()->mailer()->get_emails() as $email ) {
			if ( ! is_object( $email ) || empty( $email->id ) || ! in_array( $email->id, $allow, true ) || ! self::order_email_fits( $order, $email->id ) ) {
				continue;
			}
			$out[] = array(
				'id'      => $email->id,
				'title'   => $email->get_title(),
				'enabled' => (bool) $email->is_enabled(),
				// customer_invoice is the usual "resend order details" even when disabled by default.
				'to'      => ( method_exists( $email, 'is_customer_email' ) && $email->is_customer_email() )
					? 'customer'
					: 'admin',
			);
		}
		usort( $out, function ( $a, $b ) {
			return strcasecmp( $a['title'], $b['title'] );
		} );
		return rest_ensure_response( array(
			'emails' => $out,
			'order'  => (int) $order->get_id(),
		) );
	}

	/**
	 * Trigger a WooCommerce email for an order (their Email::trigger).
	 */
	public static function order_trigger_email( WP_REST_Request $request ) {
		if ( ! function_exists( 'WC' ) || ! function_exists( 'wc_get_order' ) ) {
			return new WP_Error( 'no_wc', __( 'WooCommerce is not available.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		$order = wc_get_order( self::target_order_id( $request ) );
		if ( ! $order ) {
			return new WP_Error( 'not_found', __( 'Order not found.', 'minn-admin' ), array( 'status' => 404 ) );
		}
		$email_id = (string) $request['email_id'];
		if ( ! in_array( $email_id, self::order_email_allowlist(), true ) ) {
			return new WP_Error( 'unknown_email', __( 'That email type is not available.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		if ( ! self::order_email_fits( $order, $email_id ) ) {
			return new WP_Error( 'minn_email_not_for_order', __( 'That email does not fit this order as it stands. WooCommerce sends it when an order reaches that status.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		$found    = null;
		foreach ( WC()->mailer()->get_emails() as $email ) {
			if ( is_object( $email ) && ! empty( $email->id ) && $email->id === $email_id ) {
				$found = $email;
				break;
			}
		}
		if ( ! $found || ! is_callable( array( $found, 'trigger' ) ) ) {
			return new WP_Error( 'unknown_email', __( 'That email type is not available.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		// The customer note email tells the customer about one note, and
		// WooCommerce sends it only as that note is added: its trigger takes
		// the order and the note together. A resend is of the order's latest
		// note to the customer; an order with none has nothing to resend.
		$note = '';
		if ( 'customer_note' === $found->id ) {
			$notes  = function_exists( 'wc_get_order_notes' ) ? wc_get_order_notes( array( 'order_id' => $order->get_id(), 'type' => 'customer', 'orderby' => 'id', 'order' => 'DESC', 'limit' => 1 ) ) : array();
			$latest = $notes ? reset( $notes ) : null;
			$note   = is_object( $latest ) && isset( $latest->content ) ? (string) $latest->content : '';
			if ( '' === trim( $note ) ) {
				return new WP_Error( 'minn_no_customer_note', __( 'This order has no note to the customer, so there is nothing to resend.', 'minn-admin' ), array( 'status' => 400 ) );
			}
		}
		// Send it even if it is switched off in settings, for someone who could
		// switch it back on (WC_Email::trigger checks is_enabled()). Anyone else
		// sends what the store sends, as WooCommerce's own order actions do.
		// The filter passes ( enabled, the order, the email ).
		$force = function ( $enabled, $object = null, $email_obj = null ) use ( $found ) {
			return ( $email_obj === $found ) ? true : $enabled;
		};
		// The refund email renames itself for a partial refund while it sends,
		// so it is asked under both names.
		$forced = 'customer_refunded_order' === $found->id ? array( 'customer_refunded_order', 'customer_partially_refunded_order' ) : array( $found->id );
		if ( current_user_can( 'manage_woocommerce' ) ) {
			foreach ( $forced as $hook_id ) {
				add_filter( 'woocommerce_email_enabled_' . $hook_id, $force, 100, 3 );
			}
		}
		// The new order email goes out once per order unless this filter
		// allows it again, as WooCommerce's own "Resend new order
		// notification" order action does.
		$resend = static function () {
			return true;
		};
		if ( 'new_order' === $found->id ) {
			add_filter( 'woocommerce_new_order_email_allows_resend', $resend );
		}
		// A trigger returns nothing, and returns quietly when the email has no
		// recipient (an order without a billing address), when a plugin stops
		// it, or when it was sent once already. Only WooCommerce's own report
		// of this email's send says it went, and whether the mailer took it.
		$sent   = null;
		$listen = static function ( $ok, $id = '', $email = null ) use ( &$sent, $found ) {
			if ( null === $email ? (string) $id === $found->id : $email === $found ) {
				$sent = ( null === $sent || $sent ) && (bool) $ok;
			}
		};
		add_action( 'woocommerce_email_sent', $listen, 10, 3 );
		// Most order emails accept ( $order_id, $order ). customer_refunded_order
		// takes ( $order_id, $partial_refund ). invoice takes ( $order_id, $order ).
		$thrown = null;
		try {
			if ( 'customer_refunded_order' === $found->id ) {
				// Partial unless the order itself is refunded, so the email says
				// what happened (WooCommerce's trigger_partial / trigger_full).
				$found->trigger( $order->get_id(), 'refunded' !== $order->get_status() );
			} elseif ( 'customer_note' === $found->id ) {
				$found->trigger(
					array(
						'order_id'      => $order->get_id(),
						'customer_note' => $note,
					)
				);
			} else {
				$found->trigger( $order->get_id(), $order );
			}
		} catch ( \Throwable $e ) {
			$thrown = $e;
		} finally {
			remove_action( 'woocommerce_email_sent', $listen, 10 );
			remove_filter( 'woocommerce_new_order_email_allows_resend', $resend );
			foreach ( $forced as $hook_id ) {
				remove_filter( 'woocommerce_email_enabled_' . $hook_id, $force, 100 );
			}
		}
		if ( $thrown ) {
			return new WP_Error( 'send_failed', $thrown->getMessage(), array( 'status' => 500 ) );
		}
		if ( null === $sent ) {
			return new WP_Error(
				'minn_email_not_sent',
				/* translators: %s: a WooCommerce email's title, such as Processing order. */
				sprintf( __( 'WooCommerce sent no “%s” email: this order has no address for it, or a plugin on this site stopped it.', 'minn-admin' ), $found->get_title() ),
				array( 'status' => 409 )
			);
		}
		if ( ! $sent ) {
			return new WP_Error(
				'minn_email_failed',
				/* translators: %s: a WooCommerce email's title, such as Processing order. */
				sprintf( __( 'The “%s” email could not be sent. Check that this site can send email.', 'minn-admin' ), $found->get_title() ),
				array( 'status' => 500 )
			);
		}

		$order->add_order_note(
			sprintf(
				/* translators: 1: email title, 2: admin name */
				__( '“%1$s” email resent via Minn Admin by %2$s.', 'minn-admin' ),
				$found->get_title(),
				wp_get_current_user()->display_name
			),
			false,
			true
		);
		return rest_ensure_response( array(
			'ok'    => true,
			'email' => $found->id,
			'title' => $found->get_title(),
		) );
	}

	/**
	 * Who a free-text email from Minn goes out as. Administrators send as the
	 * site; anyone else sends From their own address, as Gravity Forms' own
	 * "email this note" does: a delegated cap (entry notes, a user manager's
	 * edit_users) lets someone write to a person, not mail as the site.
	 *
	 * @return string|WP_Error '' for the site's address, the caller's address, or an error when they have none.
	 */
	private static function delegated_sender() {
		if ( current_user_can( 'manage_options' ) ) {
			return '';
		}
		$me = wp_get_current_user();
		if ( ! $me || ! is_email( $me->user_email ) ) {
			return new WP_Error( 'invalid_email', __( 'Your account needs an email address to send from.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		return (string) $me->user_email;
	}

	/**
	 * Shared wp_mail HTML send with site From + admin Reply-To, or From a
	 * given sender's own address.
	 *
	 * @param string $to      Recipient address.
	 * @param string $subject Subject.
	 * @param string $html    HTML body.
	 * @param string $sender  Optional. Send From this address instead of the site's.
	 * @return true|WP_Error
	 */
	private static function minn_send_html_mail( $to, $subject, $html, $sender = '' ) {
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
		if ( '' !== $sender ) {
			// Named by the address itself, as Gravity Forms names it: a display
			// name is the account's own to set and could read as the site.
			// Replies reach the sender through From, so no Reply-To.
			$headers[] = 'From: "' . $sender . '" <' . $sender . '>';
		} else {
			$from      = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
			$headers[] = 'From: ' . $from . ' <' . get_option( 'admin_email' ) . '>';
			$me        = wp_get_current_user();
			if ( $me && $me->user_email && is_email( $me->user_email ) ) {
				$headers[] = 'Reply-To: ' . $me->display_name . ' <' . $me->user_email . '>';
			}
		}
		$sent = wp_mail( $to, $subject, $html, $headers );
		if ( ! $sent ) {
			return new WP_Error( 'send_failed', __( 'wp_mail() could not send the message. Check your mail configuration.', 'minn-admin' ), array( 'status' => 500 ) );
		}
		return true;
	}

	/**
	 * Minn-styled HTML email wrapper for admin messages.
	 *
	 * @param string      $subject   Subject line (already sanitized).
	 * @param string      $message   Plain-text body (already sanitized).
	 * @param string      $who       Recipient greeting name.
	 * @param string|null $cta_url   Optional button URL.
	 * @param string|null $cta_label Optional button label.
	 */
	public static function minn_email_html( $subject, $message, $who, $cta_url = null, $cta_label = null ) {
		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$url  = home_url( '/' );
		$who  = is_string( $who ) ? $who : '';
		// Plain text → escaped paragraphs (no untrusted HTML in the body).
		$paras = array_filter( array_map( 'trim', preg_split( '/\n\s*\n/', $message ) ) );
		$body  = '';
		foreach ( $paras as $p ) {
			$body .= '<p style="margin:0 0 14px;font-size:15.5px;line-height:1.55;color:#3a3a42;">'
				. nl2br( esc_html( $p ) ) . '</p>';
		}
		if ( ! $body ) {
			$body = '<p style="margin:0;font-size:15.5px;line-height:1.55;color:#3a3a42;">'
				. nl2br( esc_html( $message ) ) . '</p>';
		}

		$btn_url   = $cta_url ? $cta_url : $url;
		$btn_label = $cta_label ? $cta_label : ( 'Visit ' . $site );

		return '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"></head>
<body style="margin:0;padding:0;background:#f4f4f6;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Helvetica,Arial,sans-serif;">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#f4f4f6;padding:28px 16px;">
<tr><td align="center">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:560px;background:#ffffff;border:1px solid #e7e7ea;border-radius:14px;overflow:hidden;">
<tr><td style="padding:20px 24px;background:linear-gradient(135deg,#7166f6,#8f86f8);">
<div style="font-size:18px;font-weight:700;color:#ffffff;">' . esc_html( $site ) . '</div>
</td></tr>
<tr><td style="padding:28px 24px 8px;">
<p style="margin:0 0 18px;font-size:15px;color:#65656f;">Hi ' . esc_html( $who ) . ',</p>
' . $body . '
</td></tr>
<tr><td style="padding:8px 24px 24px;">
<a href="' . esc_url( $btn_url ) . '" style="display:inline-block;background:#7166f6;color:#ffffff;text-decoration:none;font-weight:600;font-size:14px;padding:11px 18px;border-radius:10px;">' . esc_html( $btn_label ) . '</a>
</td></tr>
<tr><td style="padding:16px 24px;border-top:1px solid #e7e7ea;font-size:12.5px;color:#9494a0;line-height:1.45;">
Sent from <a href="' . esc_url( $url ) . '" style="color:#5a4ef0;text-decoration:none;">' . esc_html( $site ) . '</a>
</td></tr>
</table>
</td></tr>
</table>
</body></html>';
	}

	/**
	 * Installed themes with active state, screenshots and update availability.
	 */
	public static function list_themes() {
		$updates    = get_site_transient( 'update_themes' );
		$active     = get_stylesheet();
		$auto       = (array) get_site_option( 'auto_update_themes', array() );
		$owner      = Minn_Admin::network_owner();
		// Which themes this network lets its sites choose from (multisite).
		$network_themes = is_multisite() ? (array) get_site_option( 'allowedthemes', array() ) : array();
		// switch_themes is an ordinary site administrator's capability and core
		// does not strip it on multisite, so the tenancy line here is drawn by
		// FILTERING, exactly as wp_prepare_themes_for_js() does: a site sees the
		// themes the network allowed it, not the whole host's inventory. The
		// active theme is always included even if the allowlist dropped it.
		$all = is_multisite() && ! $owner ? wp_get_themes( array( 'allowed' => true ) ) : wp_get_themes();
		if ( ! isset( $all[ $active ] ) ) {
			$all[ $active ] = wp_get_theme();
		}
		// Update offers are only meaningful to someone who can act on them;
		// core suppresses them on multisite for the same reason.
		$show_updates = current_user_can( 'update_themes' );
		// Offers checked against the installed version: the transient keeps an
		// old one for hours after a theme is replaced outside the upgrader.
		$real_updates = $show_updates ? self::real_theme_updates() : array();
		$items      = array();
		foreach ( $all as $stylesheet => $theme ) {
			// update_themes lists only themes WordPress.org (or a licensed
			// vendor channel) knows about — response = has update, no_update
			// = current. Used so the context menu can offer a wp.org link
			// without guessing for custom themes.
			$on_wporg = $updates && (
				isset( $updates->response[ $stylesheet ] )
				|| isset( $updates->no_update[ $stylesheet ] )
			);
			$items[] = array(
				'stylesheet' => $stylesheet,
				'name'       => $theme->get( 'Name' ),
				'version'    => $theme->get( 'Version' ),
				'author'     => wp_strip_all_tags( $theme->get( 'Author' ) ),
				'author_uri' => esc_url_raw( (string) $theme->get( 'AuthorURI' ) ),
				'theme_uri'  => esc_url_raw( (string) $theme->get( 'ThemeURI' ) ),
				'screenshot' => $theme->get_screenshot() ?: '',
				'active'     => $stylesheet === $active,
				'parent'     => $theme->parent() ? $theme->parent()->get_stylesheet() : null,
				'on_wporg'   => (bool) $on_wporg,
				// Multisite: whether sites may CHOOSE this theme (the network
				// allowedthemes list). Not the same as being active anywhere.
				// The policy itself is the operator's, so only they read it.
				'network'    => $owner && is_multisite() && ! empty( $network_themes[ $stylesheet ] ),
				'update'     => isset( $real_updates[ $stylesheet ]['new_version'] ) ? $real_updates[ $stylesheet ]['new_version'] : null,
				// Block themes live-preview through the Site Editor, classic
				// themes through the Customizer.
				'block'      => $theme->is_block_theme(),
				'auto_update' => in_array( $stylesheet, $auto, true ),
			);
		}
		usort( $items, function ( $a, $b ) {
			return $b['active'] <=> $a['active'] ?: strcasecmp( $a['name'], $b['name'] );
		} );
		return rest_ensure_response( array(
			'themes'       => $items,
			'auto_updates' => current_user_can( 'update_themes' ) && self::auto_updates_allowed( 'theme' ),
		) );
	}

	/**
	 * The installed theme a request names, or null. Only a stylesheet
	 * WordPress lists as a theme counts (broken ones included, so they can
	 * still be deleted, as on wp-admin's screen): wp_get_theme()->exists()
	 * is true for any directory under the themes root, '..' and a theme's own
	 * subfolder among them, and delete_theme() deletes whatever it is given.
	 */
	public static function get_valid_theme( $stylesheet ) {
		$stylesheet = (string) $stylesheet;
		if ( '' === $stylesheet || validate_file( $stylesheet ) || ! array_key_exists( $stylesheet, wp_get_themes( array( 'errors' => null ) ) ) ) {
			return null;
		}
		$theme = wp_get_theme( $stylesheet );
		return $theme->exists() ? $theme : null;
	}

	public static function theme_activate( WP_REST_Request $request ) {
		$stylesheet = sanitize_text_field( $request['stylesheet'] );
		$theme      = self::get_valid_theme( $stylesheet );
		if ( ! $theme ) {
			return new WP_Error( 'not_found', __( 'Theme not found.', 'minn-admin' ), array( 'status' => 404 ) );
		}
		// switch_theme() checks version floors but never the network allowlist,
		// so this is the only enforcement point — wp-admin/themes.php refuses
		// here too. switch_themes is an ordinary subsite administrator's
		// capability, and the allowlist IS the tenancy boundary for themes, so
		// without this a tenant activates a theme the network withheld from it.
		// Single site: is_allowed() is unconditionally true.
		if ( ! $theme->is_allowed() ) {
			return new WP_Error(
				'not_allowed',
				__( 'That theme is not enabled for this site. A network administrator can enable it.', 'minn-admin' ),
				array( 'status' => 403 )
			);
		}
		switch_theme( $stylesheet );
		return rest_ensure_response( array( 'active' => get_stylesheet() ) );
	}

	public static function theme_delete( WP_REST_Request $request ) {
		$stylesheet = sanitize_text_field( $request['stylesheet'] );
		if ( ! self::get_valid_theme( $stylesheet ) ) {
			return new WP_Error( 'not_found', __( 'Theme not found.', 'minn-admin' ), array( 'status' => 404 ) );
		}
		if ( get_stylesheet() === $stylesheet || get_template() === $stylesheet ) {
			return new WP_Error( 'theme_in_use', __( 'The active theme (or its parent) cannot be deleted.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		require_once ABSPATH . 'wp-admin/includes/theme.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		$result = delete_theme( $stylesheet );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return rest_ensure_response( array( 'deleted' => true ) );
	}

	/**
	 * Theme_Upgrader hooks upgrader_process_complete → wp_clean_themes_cache,
	 * which deletes the entire update_themes transient — same trap as plugins.
	 * Snapshot response[] before the upgrade; restore every stylesheet that
	 * was not successfully updated (notifications + Themes badges).
	 *
	 * @param array $pending_before stylesheet => update data, from before upgrade.
	 * @param array $updated_styles Stylesheets that upgraded successfully.
	 */
	public static function restore_theme_update_offers( array $pending_before, array $updated_styles ) {
		foreach ( $updated_styles as $s ) {
			unset( $pending_before[ $s ] );
		}
		if ( ! $pending_before && ! $updated_styles ) {
			return;
		}
		$current = get_site_transient( 'update_themes' );
		if ( ! is_object( $current ) ) {
			$current = (object) array(
				'last_checked' => time(),
				'checked'      => array(),
				'response'     => array(),
				'no_update'    => array(),
			);
		}
		$response = ( isset( $current->response ) && is_array( $current->response ) )
			? $current->response
			: array();
		foreach ( $pending_before as $stylesheet => $data ) {
			if ( ! isset( $response[ $stylesheet ] ) ) {
				$response[ $stylesheet ] = $data;
			}
		}
		foreach ( $updated_styles as $s ) {
			unset( $response[ $s ] );
		}
		$current->response     = $response;
		$current->last_checked = time();
		set_site_transient( 'update_themes', $current );
	}

	public static function theme_update( WP_REST_Request $request ) {
		$stylesheet = sanitize_text_field( $request['stylesheet'] );
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/theme.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/update.php';

		// Only re-hit the API when this stylesheet has no offer newer than the
		// installed theme (mirrors update_single_plugin, which avoids a full
		// check on every click). The transient keeps an offer until its next
		// refresh, so after a theme is replaced outside the upgrader it can
		// offer an older release, and the upgrader compares no versions: an
		// offer only counts while it is newer than what is installed.
		if ( ! isset( self::real_theme_updates()[ $stylesheet ] ) ) {
			wp_update_themes();
		}
		if ( ! isset( self::real_theme_updates()[ $stylesheet ] ) ) {
			return new WP_Error( 'no_update', __( 'No update available for that theme.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		$updates = get_site_transient( 'update_themes' );

		// Snapshot every pending offer — upgrade() wipes the transient.
		$pending_before = is_array( $updates->response ) ? $updates->response : array();

		$skin     = new WP_Ajax_Upgrader_Skin();
		$upgrader = new Theme_Upgrader( $skin );
		$result   = $upgrader->upgrade( $stylesheet );
		if ( ! $result || is_wp_error( $result ) ) {
			self::restore_theme_update_offers( $pending_before, array() );
			$errors = $skin->get_error_messages();
			return new WP_Error( 'update_failed', $errors ? implode( ' ', (array) $errors ) : __( 'Update failed.', 'minn-admin' ), array( 'status' => 500 ) );
		}

		// Put every other pending offer back.
		self::restore_theme_update_offers( $pending_before, array( $stylesheet ) );

		$theme = wp_get_theme( $stylesheet );
		return rest_ensure_response( array( 'updated' => true, 'version' => $theme->get( 'Version' ) ) );
	}

	/**
	 * Search the wordpress.org theme directory (proxied server-side).
	 */
	/**
	 * Taxonomies the current user can manage terms in, for the Terms
	 * manager's switcher. REST-enabled + show_ui only (a taxonomy outside
	 * REST is invisible to Minn by construction), filtered per-user by the
	 * taxonomy's own manage_terms capability.
	 */
	public static function term_taxonomies() {
		$out = array();
		foreach ( get_taxonomies( array( 'show_in_rest' => true, 'show_ui' => true ), 'objects' ) as $tax ) {
			if ( ! current_user_can( $tax->cap->manage_terms ) ) {
				continue;
			}
			// Only taxonomies that organize PUBLIC content — internals like
			// wp_pattern_category (attached to wp_block) are not daily work.
			$organizes_public = false;
			foreach ( (array) $tax->object_type as $pt ) {
				$obj = get_post_type_object( $pt );
				if ( $obj && $obj->public ) {
					$organizes_public = true;
					break;
				}
			}
			if ( ! $organizes_public ) {
				continue;
			}
			$count = wp_count_terms( array( 'taxonomy' => $tax->name, 'hide_empty' => false ) );
			$out[] = array(
				'slug'         => $tax->name,
				'rest'         => $tax->rest_base ? $tax->rest_base : $tax->name,
				'label'        => Minn_Admin::plain_text( $tax->labels->name ),
				'item'         => strtolower( Minn_Admin::plain_text( $tax->labels->singular_name ) ),
				'hierarchical' => (bool) $tax->hierarchical,
				'canDelete'    => current_user_can( $tax->cap->delete_terms ),
				'canEdit'      => current_user_can( $tax->cap->edit_terms ),
				'count'        => is_wp_error( $count ) ? 0 : (int) $count,
				'types'        => array_values( (array) $tax->object_type ),
			);
		}
		// Categories and tags first (the daily pair), then alphabetical.
		usort( $out, function ( $a, $b ) {
			$rank = array( 'category' => 0, 'post_tag' => 1 );
			$ra   = isset( $rank[ $a['slug'] ] ) ? $rank[ $a['slug'] ] : 2;
			$rb   = isset( $rank[ $b['slug'] ] ) ? $rank[ $b['slug'] ] : 2;
			return $ra !== $rb ? $ra - $rb : strcasecmp( $a['label'], $b['label'] );
		} );
		return rest_ensure_response( $out );
	}

	/**
	 * Merge one term into another: every object assigned to `from` gets
	 * `into` instead, then `from` is deleted. Core has no merge endpoint,
	 * but wp_delete_term's force_default arg IS the reassignment machinery
	 * its own category-delete uses, so the whole operation stays core code.
	 * Children of `from` are reparented to from's parent (core behavior).
	 */
	public static function merge_terms( WP_REST_Request $request ) {
		$taxonomy = sanitize_key( $request->get_param( 'taxonomy' ) );
		$from_id  = (int) $request->get_param( 'from' );
		$into_id  = (int) $request->get_param( 'into' );

		$tax = get_taxonomy( $taxonomy );
		if ( ! $tax || ! $tax->show_in_rest ) {
			return new WP_Error( 'bad_taxonomy', __( 'Unknown taxonomy.', 'minn-admin' ), array( 'status' => 404 ) );
		}
		if ( ! current_user_can( $tax->cap->delete_terms ) || ! current_user_can( $tax->cap->edit_terms ) ) {
			return new WP_Error( 'forbidden', __( 'You cannot manage terms in this taxonomy.', 'minn-admin' ), array( 'status' => 403 ) );
		}
		if ( $from_id === $into_id ) {
			return new WP_Error( 'same_term', __( 'Pick a different term to merge into.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		$from = get_term( $from_id, $taxonomy );
		$into = get_term( $into_id, $taxonomy );
		if ( ! $from || is_wp_error( $from ) || ! $into || is_wp_error( $into ) ) {
			return new WP_Error( 'bad_term', __( 'Both terms must exist in this taxonomy.', 'minn-admin' ), array( 'status' => 404 ) );
		}
		// The per-term meta caps, not only the taxonomy's primitive ones: core
		// maps delete_term to do_not_allow for a taxonomy's default term
		// (default_category, WooCommerce's default_product_cat), and plugins
		// filter both per term. A merge deletes `from` and assigns its posts to
		// `into`, so it needs exactly what wp-admin would ask for each.
		$default_id = (int) get_option( 'default_' . $taxonomy );
		if ( $default_id && $default_id === $from_id ) {
			return new WP_Error( 'default_term', __( 'This is the default term for its taxonomy, so it cannot be merged away. Merge other terms into it instead.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		if ( ! current_user_can( 'delete_term', $from_id ) || ! current_user_can( 'assign_term', $into_id ) ) {
			return new WP_Error( 'forbidden', __( 'You cannot merge these terms.', 'minn-admin' ), array( 'status' => 403 ) );
		}

		// Term counts only include published posts; count real assignments.
		$objects = get_objects_in_term( $from_id, $taxonomy );
		$moved   = is_wp_error( $objects ) ? 0 : count( $objects );
		$result  = wp_delete_term( $from_id, $taxonomy, array(
			'default'       => $into_id,
			'force_default' => true,
		) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( true !== $result ) {
			return new WP_Error( 'merge_failed', __( 'The merge did not complete.', 'minn-admin' ), array( 'status' => 500 ) );
		}
		clean_term_cache( $into_id, $taxonomy );
		return rest_ensure_response( array(
			'ok'    => true,
			'moved' => $moved,
			'into'  => $into->name,
		) );
	}

	/**
	 * Where the site's navigation menus are actually used, plus their size.
	 *
	 * A wp_navigation post carries no record of who renders it: templates
	 * reference one as `wp:navigation {"ref":N}`, so "used in Header" can only
	 * be answered by scanning the active theme's markup. get_block_templates()
	 * merges the theme's own files with any database overrides and scopes the
	 * result to the active theme, which is exactly the set that renders, so a
	 * menu left over from a previous theme correctly reports as unused.
	 *
	 * Counts ride along because the alternative is shipping every menu's
	 * markup to the client just to count its links.
	 */
	public static function navigation_usage() {
		$usage  = array();
		$inline = array();

		foreach ( array( 'wp_template_part', 'wp_template' ) as $type ) {
			foreach ( get_block_templates( array(), $type ) as $tpl ) {
				if ( empty( $tpl->content ) ) {
					continue;
				}
				$refs      = array();
				$has_inline = false;
				$blocks     = parse_blocks( $tpl->content );
				// A block theme usually keeps its header in a PATTERN, so the
				// part's own markup is just `wp:pattern` and the navigation is
				// one level down. Without expanding those first, a stock theme
				// reports every menu as unused.
				if ( function_exists( 'resolve_pattern_blocks' ) ) {
					$blocks = resolve_pattern_blocks( $blocks );
				}
				self::scan_navigation_refs( $blocks, $refs, $has_inline );

				$where = array(
					'slug'   => isset( $tpl->slug ) ? $tpl->slug : '',
					'title'  => isset( $tpl->title ) && $tpl->title ? $tpl->title : ( isset( $tpl->slug ) ? $tpl->slug : '' ),
					// 'header' / 'footer' / 'uncategorized' on parts, absent on templates.
					'area'   => isset( $tpl->area ) ? $tpl->area : '',
					'type'   => $type,
					// 'theme' (shipped as a file) or 'custom' (edited, in the DB).
					'source' => isset( $tpl->source ) ? $tpl->source : '',
				);
				foreach ( array_unique( $refs ) as $ref ) {
					if ( ! isset( $usage[ $ref ] ) ) {
						$usage[ $ref ] = array();
					}
					$usage[ $ref ][] = $where;
				}
				if ( $has_inline ) {
					$inline[] = $where;
				}
			}
		}

		// Menus are a small set by nature, so counting them all is cheap.
		$counts = array();
		$navs   = get_posts( array(
			'post_type'        => 'wp_navigation',
			'post_status'      => array( 'publish', 'draft' ),
			'numberposts'      => 100,
			'suppress_filters' => false,
		) );
		foreach ( $navs as $nav ) {
			$counts[ $nav->ID ] = self::count_navigation_items( parse_blocks( $nav->post_content ) );
		}

		return rest_ensure_response( array(
			'usage'  => (object) $usage,
			'counts' => (object) $counts,
			'inline' => $inline,
		) );
	}

	/**
	 * Collect every `ref` a navigation block points at, and note navigation
	 * blocks that carry no ref at all (their items live inline in the
	 * template, so no menu in the list represents them).
	 */
	private static function scan_navigation_refs( array $blocks, array &$refs, &$has_inline ) {
		foreach ( $blocks as $block ) {
			$name = isset( $block['blockName'] ) ? $block['blockName'] : '';
			if ( 'core/navigation' === $name ) {
				if ( ! empty( $block['attrs']['ref'] ) ) {
					$refs[] = (int) $block['attrs']['ref'];
				} else {
					$has_inline = true;
				}
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				self::scan_navigation_refs( $block['innerBlocks'], $refs, $has_inline );
			}
		}
	}

	/** Link / submenu / everything-else tally for one menu, nesting included. */
	private static function count_navigation_items( array $blocks ) {
		$out = array( 'total' => 0, 'links' => 0, 'submenus' => 0, 'other' => 0 );
		foreach ( $blocks as $block ) {
			$name = isset( $block['blockName'] ) ? $block['blockName'] : '';
			if ( ! $name ) {
				continue; // whitespace between blocks
			}
			$out['total']++;
			if ( 'core/navigation-link' === $name ) {
				$out['links']++;
			} elseif ( 'core/navigation-submenu' === $name ) {
				$out['submenus']++;
			} else {
				$out['other']++;
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$inner = self::count_navigation_items( $block['innerBlocks'] );
				foreach ( $inner as $k => $v ) {
					$out[ $k ] += $v;
				}
			}
		}
		return $out;
	}

	/**
	 * What actually uses each template and template part.
	 *
	 * The Site Editor lists templates without saying whether anything reaches
	 * them, so a template nobody uses looks exactly like the one behind half
	 * the site. "Used" means two different things and both are answered here:
	 *
	 * - A TEMPLATE is chosen per page and stored in `_wp_page_template`, so
	 *   its usage is a count of the pages assigned to it. Hierarchy templates
	 *   (single, archive, 404) are reached by rule rather than assignment and
	 *   simply have no assignments, which is why the client only speaks of a
	 *   count for templates a person can actually pick.
	 * - A PART is pulled in by markup, so its usage is the number of templates
	 *   and parts whose blocks reference its slug.
	 */
	public static function template_usage() {
		global $wpdb;

		// One grouped query rather than a count per template. Revisions and
		// auto-drafts would inflate the numbers with copies of a real page.
		$rows = $wpdb->get_results(
			"SELECT pm.meta_value AS slug, COUNT(*) AS n
			 FROM {$wpdb->postmeta} pm
			 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
			 WHERE pm.meta_key = '_wp_page_template'
			   AND p.post_type != 'revision'
			   AND p.post_status NOT IN ( 'trash', 'auto-draft' )
			 GROUP BY pm.meta_value",
			ARRAY_A
		);
		$templates = array();
		foreach ( (array) $rows as $row ) {
			// 'default' means "no template chosen", not a template named default.
			if ( 'default' !== $row['slug'] && '' !== $row['slug'] ) {
				$templates[ (string) $row['slug'] ] = (int) $row['n'];
			}
		}

		// Templates reached ONLY by being chosen, which is what makes "nothing
		// uses this" a true statement. Core's is_custom is exactly that: the
		// slug is not one of WordPress's hierarchy template types. The theme's
		// declared customTemplates is NOT a substitute — a theme may list a
		// hierarchy name there (mmonroe declares "page" and "404"), and those
		// serve every page and every 404 whether or not anyone picks them.
		$assignable = array();
		foreach ( get_block_templates( array(), 'wp_template' ) as $tpl ) {
			if ( ! empty( $tpl->is_custom ) ) {
				$assignable[] = (string) $tpl->slug;
			}
		}

		// Which templates and parts pull in each part.
		$parts = array();
		foreach ( array( 'wp_template', 'wp_template_part' ) as $type ) {
			foreach ( get_block_templates( array(), $type ) as $tpl ) {
				if ( empty( $tpl->content ) ) {
					continue;
				}
				$blocks = parse_blocks( $tpl->content );
				if ( function_exists( 'resolve_pattern_blocks' ) ) {
					$blocks = resolve_pattern_blocks( $blocks );
				}
				$slugs = array();
				self::scan_template_part_refs( $blocks, $slugs );
				foreach ( array_unique( $slugs ) as $slug ) {
					$parts[ $slug ] = isset( $parts[ $slug ] ) ? $parts[ $slug ] + 1 : 1;
				}
			}
		}

		return rest_ensure_response( array(
			'templates'  => (object) $templates,
			'parts'      => (object) $parts,
			'assignable' => array_values( array_unique( $assignable ) ),
		) );
	}

	/** Collect the slug of every template part a block tree pulls in. */
	private static function scan_template_part_refs( array $blocks, array &$slugs ) {
		foreach ( $blocks as $block ) {
			if ( 'core/template-part' === ( isset( $block['blockName'] ) ? $block['blockName'] : '' )
				&& ! empty( $block['attrs']['slug'] ) ) {
				$slugs[] = (string) $block['attrs']['slug'];
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				self::scan_template_part_refs( $block['innerBlocks'], $slugs );
			}
		}
	}

	/**
	 * The theme's style variations, shaped for a picker.
	 *
	 * Core's variations route recursively sweeps styles/ INCLUDING the
	 * color/ and typography/ subdirectories, whose partial variations are
	 * meant for mixing and duplicate the top-level titles (Twenty
	 * Twenty-Five ships "Evening" twice); Gutenberg de-duplicates
	 * client-side. This reads only the top-level styles/*.json — the set
	 * the Site Editor's own Browse styles shows — parent theme first so a
	 * child's same-named file wins.
	 *
	 * Also carries the user global-styles post id (what a picker writes to),
	 * the CURRENT user config (what an Undo restores), and which variation,
	 * if any, the current config matches.
	 */
	public static function style_variations() {
		$files = array();
		$dirs  = array_unique( array( get_template_directory() . '/styles', get_stylesheet_directory() . '/styles' ) );
		foreach ( $dirs as $dir ) {
			$found = is_dir( $dir ) ? glob( $dir . '/*.json' ) : array();
			foreach ( (array) $found as $path ) {
				$files[ basename( $path ) ] = $path;
			}
		}
		ksort( $files );

		$user_post_id = WP_Theme_JSON_Resolver::get_user_global_styles_post_id();
		$current      = array( 'settings' => array(), 'styles' => array() );
		$req          = new WP_REST_Request( 'GET', '/wp/v2/global-styles/' . $user_post_id );
		$req->set_param( 'context', 'edit' );
		$res = rest_do_request( $req );
		if ( ! $res->is_error() ) {
			$data                = $res->get_data();
			$current['settings'] = ! empty( $data['settings'] ) ? (array) json_decode( wp_json_encode( $data['settings'] ), true ) : array();
			$current['styles']   = ! empty( $data['styles'] ) ? (array) json_decode( wp_json_encode( $data['styles'] ), true ) : array();
		}
		$customized = ! empty( $current['settings'] ) || ! empty( $current['styles'] );

		$variations = array();
		$any_active = false;
		foreach ( $files as $base => $path ) {
			$decoded = json_decode( (string) file_get_contents( $path ), true );
			// blockTypes marks a per-block style variation, not a site style.
			if ( ! is_array( $decoded ) || isset( $decoded['blockTypes'] ) ) {
				continue;
			}
			$settings = isset( $decoded['settings'] ) && is_array( $decoded['settings'] ) ? $decoded['settings'] : array();
			$styles   = isset( $decoded['styles'] ) && is_array( $decoded['styles'] ) ? $decoded['styles'] : array();
			// "Active" means the stored user config equals this variation —
			// but a write passes through WP_Theme_JSON's user-origin
			// sanitization (which drops styles.variations, among others), so
			// the RAW file never matches what got stored. Run the variation
			// through the same sanitizer before comparing; loose equality then
			// ignores key order on maps. A miss means no badge, never a wrong
			// one.
			// Two different sanitizers run depending on the caller. Everyone
			// gets WP_Theme_JSON's user-origin pass; a caller without
			// unfiltered_html ALSO gets remove_insecure_properties on the way
			// into the post, and that one resolves presets only under an
			// origin key (settings.color.palette.custom). A theme variation
			// ships a FLAT palette, so it matches nothing and the whole
			// settings tree is dropped. Compare against what this caller's
			// write would actually store, or the badge can never match.
			if ( current_user_can( 'unfiltered_html' ) ) {
				$sanitized = ( new WP_Theme_JSON( $decoded, 'custom' ) )->get_raw_data();
			} else {
				// Compare against exactly what the apply would POST — the raw
				// settings/styles pair — run through the filter core puts on
				// the way into the post. Feeding it the WP_Theme_JSON-processed
				// tree instead gives a different answer than the write does.
				$sanitized = WP_Theme_JSON::remove_insecure_properties(
					array(
						'settings'                    => $settings,
						'styles'                      => $styles,
						'isGlobalStylesUserThemeJSON' => true,
						'version'                     => WP_Theme_JSON::LATEST_SCHEMA,
					),
					'custom'
				);
			}
			$cmp       = self::gs_comparable( array( 'settings' => isset( $sanitized['settings'] ) ? (array) $sanitized['settings'] : array(), 'styles' => isset( $sanitized['styles'] ) ? (array) $sanitized['styles'] : array() ) );
			$cur_cmp   = self::gs_comparable( $current );
			$active    = $customized && $cur_cmp['settings'] == $cmp['settings'] && $cur_cmp['styles'] == $cmp['styles'];
			if ( $active ) {
				$any_active = true;
			}
			$variations[] = array(
				'id'       => preg_replace( '/\.json$/', '', $base ),
				// A theme is free to put anything here; casting an array to a
				// string emits a PHP notice that lands ahead of the JSON body.
				'title'    => isset( $decoded['title'] ) && is_string( $decoded['title'] ) ? $decoded['title'] : $base,
				'palette'  => self::variation_palette( $settings ),
				'fonts'    => self::variation_fonts( $settings ),
				'settings' => (object) $settings,
				'styles'   => (object) $styles,
				'active'   => $active,
			);
		}

		// The default card: the theme as shipped, from its own theme.json.
		$theme_json = array();
		foreach ( array( get_stylesheet_directory() . '/theme.json', get_template_directory() . '/theme.json' ) as $tj ) {
			if ( file_exists( $tj ) ) {
				$theme_json = json_decode( (string) file_get_contents( $tj ), true );
				break;
			}
		}
		$tj_settings = isset( $theme_json['settings'] ) && is_array( $theme_json['settings'] ) ? $theme_json['settings'] : array();

		$revision_ids = wp_get_post_revisions( $user_post_id, array( 'fields' => 'ids' ) );

		return rest_ensure_response( array(
			'userStylesId' => (int) $user_post_id,
			'current'      => array( 'settings' => (object) $current['settings'], 'styles' => (object) $current['styles'] ),
			'customized'   => $customized,
			'anyActive'    => $any_active,
			// The site's effective look (theme merged with the user's edits)
			// and what the user changed, in words.
			'look'         => self::gs_look(),
			'changes'      => self::gs_describe_changes( array(), $current ),
			'changeMeta'   => $customized ? self::gs_change_meta( $current ) : array(),
			// The current config equals one of the theme's variations: the
			// card says so in one line instead of listing its forty parts.
			'appliedVariation' => $customized ? self::gs_variation_match( $current ) : '',
			'historyCount' => count( (array) $revision_ids ),
			'siteEditor'   => self::gs_site_editor_links(),
			// The editable slice: catalogs for the pickers, the user's raw
			// values for the whitelisted paths, and the theme's effective
			// values as placeholders.
			'edit'         => self::gs_edit_payload( $current ),

			// On this site, for this caller, a variation's colors and fonts
			// cannot be stored: WordPress drops the settings tree for anyone
			// without unfiltered_html (every subsite administrator on
			// multisite, and everyone under DISALLOW_UNFILTERED_HTML). Saying
			// so is the difference between an honest refusal and applying half
			// a design and offering an Undo that destroys the other half.
			'lossy'        => ! current_user_can( 'unfiltered_html' ),
			'default'      => array(
				'palette' => self::variation_palette( $tj_settings ),
				'fonts'   => self::variation_fonts( $tj_settings ),
				'active'  => ! $customized,
			),
			'variations'   => $variations,
		) );
	}

	/** Up to six swatch colors from a settings tree (raw file or processed shape). */
	private static function variation_palette( $settings ) {
		$palette = array();
		if ( isset( $settings['color']['palette'] ) ) {
			$palette = $settings['color']['palette'];
			// The processed shape nests by origin; raw files are a flat list.
			if ( isset( $palette['theme'] ) ) {
				$palette = $palette['theme'];
			}
		}
		$out = array();
		foreach ( (array) $palette as $entry ) {
			if ( is_array( $entry ) && ! empty( $entry['color'] ) && is_string( $entry['color'] ) ) {
				$out[] = $entry['color'];
			}
			if ( count( $out ) >= 6 ) {
				break;
			}
		}
		return $out;
	}

	/** Display names of a settings tree's font families. */
	private static function variation_fonts( $settings ) {
		$families = array();
		if ( isset( $settings['typography']['fontFamilies'] ) ) {
			$families = $settings['typography']['fontFamilies'];
			if ( isset( $families['theme'] ) ) {
				$families = $families['theme'];
			}
		}
		$out = array();
		foreach ( (array) $families as $entry ) {
			if ( is_array( $entry ) && ! empty( $entry['name'] ) && is_string( $entry['name'] ) ) {
				$out[] = $entry['name'];
			}
			if ( count( $out ) >= 3 ) {
				break;
			}
		}
		return $out;
	}

	/** Site Editor deep links for each Styles panel. */
	private static function gs_site_editor_links() {
		$base = admin_url( 'site-editor.php?p=' . rawurlencode( '/styles' ) );
		$sec  = function ( $section ) use ( $base ) {
			return $base . '&section=' . rawurlencode( $section );
		};
		return array(
			'styles'     => $base,
			'colors'     => $sec( '/colors' ),
			'typography' => $sec( '/typography' ),
			'fontSizes'  => $sec( '/typography/font-sizes' ),
			'background' => $sec( '/background' ),
			'shadows'    => $sec( '/shadows' ),
			'layout'     => $sec( '/layout' ),
			'revisions'  => $sec( '/revisions' ),
		);
	}

	/**
	 * Preset lookups from a settings tree: CSS custom-property name →
	 * { name, value }, across every origin (default / theme / custom).
	 */
	private static function gs_preset_map( $settings ) {
		$map   = array();
		$lists = array(
			array( 'color', 'palette', 'color', 'color' ),
			array( 'color', 'gradients', 'gradient', 'gradient' ),
			array( 'typography', 'fontFamilies', 'font-family', 'fontFamily' ),
			array( 'typography', 'fontSizes', 'font-size', 'size' ),
			array( 'spacing', 'spacingSizes', 'spacing', 'size' ),
			array( 'shadow', 'presets', 'shadow', 'shadow' ),
		);
		foreach ( $lists as $l ) {
			list( $group, $key, $css, $val_key ) = $l;
			$node = isset( $settings[ $group ][ $key ] ) ? $settings[ $group ][ $key ] : null;
			if ( ! is_array( $node ) ) {
				continue;
			}
			// Processed shape nests by origin; a raw file is a flat list.
			$origins = isset( $node[0] ) ? array( 'flat' => $node ) : $node;
			foreach ( (array) $origins as $entries ) {
				foreach ( (array) $entries as $e ) {
					if ( ! is_array( $e ) || empty( $e['slug'] ) ) {
						continue;
					}
					$map[ '--wp--preset--' . $css . '--' . $e['slug'] ] = array(
						'name'  => isset( $e['name'] ) && is_string( $e['name'] ) ? $e['name'] : (string) $e['slug'],
						// A font family's "value" is its CSS stack, which adds
						// nothing next to the name; colors and sizes are worth
						// showing.
						'value' => in_array( $css, array( 'color', 'font-size', 'spacing' ), true ) && isset( $e[ $val_key ] ) && is_scalar( $e[ $val_key ] ) ? (string) $e[ $val_key ] : '',
					);
				}
			}
		}
		return $map;
	}

	/** Replace var(--wp--preset--…) references with the preset's display name. */
	private static function gs_resolve( $value, $map, $with_value = false ) {
		if ( ! is_string( $value ) ) {
			return is_scalar( $value ) ? (string) $value : '';
		}
		return preg_replace_callback(
			'/var\(\s*(--wp--preset--[a-z0-9-]+)\s*(?:,[^)]*)?\)/i',
			function ( $m ) use ( $map, $with_value ) {
				if ( ! isset( $map[ $m[1] ] ) ) {
					return $m[0];
				}
				$p = $map[ $m[1] ];
				return ( $with_value && '' !== $p['value'] && $p['value'] !== $p['name'] ) ? $p['name'] . ' (' . $p['value'] . ')' : $p['name'];
			},
			$value
		);
	}

	/** Effective merged theme.json settings + styles (theme + user). */
	private static function gs_merged() {
		try {
			$merged = WP_Theme_JSON_Resolver::get_merged_data();
			$raw    = $merged->get_raw_data();
			return array(
				'settings' => isset( $raw['settings'] ) && is_array( $raw['settings'] ) ? $raw['settings'] : array(),
				'styles'   => isset( $raw['styles'] ) && is_array( $raw['styles'] ) ? $raw['styles'] : array(),
			);
		} catch ( \Throwable $e ) {
			return array( 'settings' => array(), 'styles' => array() );
		}
	}

	/**
	 * The site's current look in one glance: effective palette, fonts, text
	 * sizes, layout widths, background and shadow presets. Everything here
	 * is what the front end actually renders (theme merged with the user's
	 * global styles), resolved to display names.
	 */
	private static function gs_look() {
		$m        = self::gs_merged();
		$settings = $m['settings'];
		$styles   = $m['styles'];
		$map      = self::gs_preset_map( $settings );

		$palette = array();
		$node    = isset( $settings['color']['palette'] ) ? $settings['color']['palette'] : array();
		foreach ( array( 'theme', 'custom' ) as $origin ) {
			foreach ( (array) ( $node[ $origin ] ?? array() ) as $e ) {
				if ( is_array( $e ) && ! empty( $e['color'] ) && is_string( $e['color'] ) ) {
					$palette[] = array(
						'name'   => isset( $e['name'] ) && is_string( $e['name'] ) ? $e['name'] : (string) ( $e['slug'] ?? '' ),
						'color'  => $e['color'],
						'custom' => 'custom' === $origin,
					);
				}
			}
		}
		$fonts = array();
		$fnode = isset( $settings['typography']['fontFamilies'] ) ? $settings['typography']['fontFamilies'] : array();
		foreach ( array( 'theme', 'custom' ) as $origin ) {
			foreach ( (array) ( $fnode[ $origin ] ?? array() ) as $e ) {
				if ( is_array( $e ) && ! empty( $e['name'] ) && is_string( $e['name'] ) ) {
					$fonts[] = $e['name'];
				}
			}
		}
		$sizes = array();
		$snode = isset( $settings['typography']['fontSizes'] ) ? $settings['typography']['fontSizes'] : array();
		foreach ( array( 'theme', 'custom', 'default' ) as $origin ) {
			foreach ( (array) ( $snode[ $origin ] ?? array() ) as $e ) {
				if ( is_array( $e ) && ! empty( $e['slug'] ) ) {
					$sizes[] = array(
						'name' => isset( $e['name'] ) && is_string( $e['name'] ) ? $e['name'] : (string) $e['slug'],
						'size' => isset( $e['size'] ) && is_scalar( $e['size'] ) ? (string) $e['size'] : '',
					);
				}
			}
			if ( $sizes ) {
				break; // theme sizes replace the defaults; only fall through when the theme ships none.
			}
		}
		$shadows = 0;
		foreach ( (array) ( $settings['shadow']['presets'] ?? array() ) as $entries ) {
			$shadows += is_array( $entries ) ? count( $entries ) : 0;
		}
		$body_font    = self::gs_resolve( $styles['typography']['fontFamily'] ?? '', $map );
		$heading_font = self::gs_resolve(
			$styles['elements']['heading']['typography']['fontFamily']
				?? $styles['elements']['h1']['typography']['fontFamily']
				?? '',
			$map
		);
		$background = self::gs_resolve( $styles['color']['background'] ?? '', $map, true );
		$text       = self::gs_resolve( $styles['color']['text'] ?? '', $map, true );
		// A raw hex/rgb for the swatch, when the value resolves to a preset.
		$bg_raw = $styles['color']['background'] ?? '';
		if ( is_string( $bg_raw ) && preg_match( '/var\(\s*(--wp--preset--color--[a-z0-9-]+)/i', $bg_raw, $mm ) && isset( $map[ $mm[1] ] ) ) {
			$bg_raw = $map[ $mm[1] ]['value'];
		}
		return array(
			'contrast'    => self::gs_contrast_checks( $styles, $map ),
			'palette'     => $palette,
			'fonts'       => array_values( array_unique( $fonts ) ),
			'bodyFont'    => $body_font,
			'headingFont' => $heading_font,
			'bodySize'    => self::gs_resolve( $styles['typography']['fontSize'] ?? '', $map, true ),
			'fontSizes'   => $sizes,
			'layout'      => array(
				'content' => isset( $settings['layout']['contentSize'] ) ? (string) $settings['layout']['contentSize'] : '',
				'wide'    => isset( $settings['layout']['wideSize'] ) ? (string) $settings['layout']['wideSize'] : '',
			),
			'background'  => $background,
			'backgroundSwatch' => is_string( $bg_raw ) ? $bg_raw : '',
			'hasBackgroundImage' => ! empty( $styles['background']['backgroundImage'] ),
			'text'        => $text,
			'shadows'     => $shadows,
		);
	}

	/**
	 * Flatten a config tree to dot paths. Preset LISTS (palette, font
	 * families, sizes, shadows) stay one leaf each, since a list is edited
	 * as a unit; per-block styles collapse to one leaf per block, since the
	 * detail belongs to the Site Editor's Blocks panel.
	 */
	private static function gs_flatten( $tree, $prefix = '', &$out = array() ) {
		if ( ! is_array( $tree ) ) {
			$out[ rtrim( $prefix, '.' ) ] = is_scalar( $tree ) || null === $tree ? $tree : wp_json_encode( $tree );
			return $out;
		}
		if ( empty( $tree ) ) {
			return $out;
		}
		$path = rtrim( $prefix, '.' );
		if ( array_keys( $tree ) === range( 0, count( $tree ) - 1 ) || preg_match( '/^styles\.blocks\.[^.]+$/', $path ) ) {
			$out[ $path ] = wp_json_encode( $tree );
			return $out;
		}
		foreach ( $tree as $k => $v ) {
			self::gs_flatten( $v, $prefix . $k . '.', $out );
		}
		return $out;
	}

	/** A human label for a flattened global-styles path. */
	private static function gs_label( $path ) {
		$elements = array(
			'heading' => __( 'Headings', 'minn-admin' ),
			'link'    => __( 'Links', 'minn-admin' ),
			'button'  => __( 'Buttons', 'minn-admin' ),
			'caption' => __( 'Captions', 'minn-admin' ),
			'cite'    => __( 'Citations', 'minn-admin' ),
		);
		$props = array(
			'fontFamily'     => __( 'font', 'minn-admin' ),
			'fontSize'       => __( 'size', 'minn-admin' ),
			'lineHeight'     => __( 'line height', 'minn-admin' ),
			'fontWeight'     => __( 'weight', 'minn-admin' ),
			'fontStyle'      => __( 'style', 'minn-admin' ),
			'letterSpacing'  => __( 'letter spacing', 'minn-admin' ),
			'textTransform'  => __( 'case', 'minn-admin' ),
			'textDecoration' => __( 'decoration', 'minn-admin' ),
			'textColumns'    => __( 'columns', 'minn-admin' ),
			'text'           => __( 'color', 'minn-admin' ),
			'background'     => __( 'background', 'minn-admin' ),
			'gradient'       => __( 'gradient', 'minn-admin' ),
			'radius'         => __( 'corner radius', 'minn-admin' ),
			'width'          => __( 'border width', 'minn-admin' ),
			'color'          => __( 'border color', 'minn-admin' ),
		);
		$pseudo = array( ':hover' => __( 'hover', 'minn-admin' ), ':focus' => __( 'focus', 'minn-admin' ), ':active' => __( 'active', 'minn-admin' ), ':visited' => __( 'visited', 'minn-admin' ) );
		$fixed  = array(
			'styles.color.background'              => __( 'Background color', 'minn-admin' ),
			'styles.color.text'                    => __( 'Text color', 'minn-admin' ),
			'styles.color.gradient'                => __( 'Background gradient', 'minn-admin' ),
			'styles.background.backgroundImage'    => __( 'Background image', 'minn-admin' ),
			'styles.spacing.blockGap'              => __( 'Block spacing', 'minn-admin' ),
			'settings.layout.contentSize'          => __( 'Content width', 'minn-admin' ),
			'settings.layout.wideSize'             => __( 'Wide width', 'minn-admin' ),
			'settings.color.palette.custom'        => __( 'Custom colors', 'minn-admin' ),
			'settings.color.palette.theme'         => __( 'Theme palette', 'minn-admin' ),
			'settings.color.gradients.custom'      => __( 'Custom gradients', 'minn-admin' ),
			'settings.color.duotone.custom'        => __( 'Custom duotone filters', 'minn-admin' ),
			'settings.typography.fontFamilies.custom' => __( 'Custom fonts', 'minn-admin' ),
			'settings.typography.fontFamilies.theme'  => __( 'Theme fonts', 'minn-admin' ),
			'settings.typography.fontSizes.custom'    => __( 'Custom text sizes', 'minn-admin' ),
			'settings.typography.fontSizes.theme'     => __( 'Text size presets', 'minn-admin' ),
			'settings.spacing.spacingSizes.custom'    => __( 'Custom spacing presets', 'minn-admin' ),
			'settings.spacing.spacingSizes.theme'     => __( 'Spacing presets', 'minn-admin' ),
			'settings.shadow.presets.custom'          => __( 'Custom shadows', 'minn-admin' ),
			'settings.shadow.presets.theme'           => __( 'Shadow presets', 'minn-admin' ),
			'styles.css'                              => __( 'Additional CSS', 'minn-admin' ),
		);
		if ( isset( $fixed[ $path ] ) ) {
			return $fixed[ $path ];
		}
		$parts = explode( '.', $path );
		if ( 'styles' === $parts[0] && 'spacing' === ( $parts[1] ?? '' ) && 'padding' === ( $parts[2] ?? '' ) ) {
			/* translators: %s: top, right, bottom or left. */
			return sprintf( __( 'Page padding (%s)', 'minn-admin' ), $parts[3] ?? '' );
		}
		if ( 'styles' === $parts[0] && 'typography' === ( $parts[1] ?? '' ) ) {
			$prop = $parts[2] ?? '';
			/* translators: %s: a typography property such as font or line height. */
			return sprintf( __( 'Body %s', 'minn-admin' ), $props[ $prop ] ?? $prop );
		}
		if ( 'styles' === $parts[0] && 'elements' === ( $parts[1] ?? '' ) ) {
			$el   = $parts[2] ?? '';
			$name = $elements[ $el ] ?? ( preg_match( '/^h[1-6]$/', $el ) ? strtoupper( $el ) : ucfirst( $el ) );
			$rest = array_slice( $parts, 3 );
			$state = '';
			if ( $rest && isset( $pseudo[ $rest[0] ] ) ) {
				$state = $pseudo[ array_shift( $rest ) ];
			}
			// e.g. typography.fontFamily → 'font'; color.text → 'color'.
			$prop = end( $rest );
			$word = $props[ $prop ] ?? (string) $prop;
			return trim( $name . ' ' . ( $state ? $state . ' ' : '' ) . $word );
		}
		if ( 'styles' === $parts[0] && 'blocks' === ( $parts[1] ?? '' ) ) {
			$block = $parts[2] ?? '';
			$type  = class_exists( 'WP_Block_Type_Registry' ) ? WP_Block_Type_Registry::get_instance()->get_registered( $block ) : null;
			$title = $type && ! empty( $type->title ) ? $type->title : $block;
			/* translators: %s: a block's name. */
			return sprintf( __( '%s block', 'minn-admin' ), $title );
		}
		if ( 'settings' === $parts[0] ) {
			/* translators: %s: a theme.json settings path. */
			return sprintf( __( 'Setting: %s', 'minn-admin' ), implode( ' › ', array_slice( $parts, 1 ) ) );
		}
		return ucfirst( str_replace( array( '.', 'styles ' ), array( ' › ', '' ), $path ) );
	}

	/** Display form of a flattened leaf value. */
	private static function gs_value( $value, $map ) {
		if ( null === $value || '' === $value ) {
			return '';
		}
		if ( is_string( $value ) && ( '[' === $value[0] || '{' === $value[0] ) ) {
			$decoded = json_decode( $value, true );
			if ( is_array( $decoded ) ) {
				/* translators: %s: number of entries in an edited list. */
				return sprintf( _n( '%s entry', '%s entries', count( $decoded ), 'minn-admin' ), number_format_i18n( count( $decoded ) ) );
			}
		}
		$text = self::gs_resolve( $value, $map, true );
		// Additional CSS and the like: one line of it is enough to recognize.
		$text = preg_replace( '/\s+/', ' ', trim( $text ) );
		if ( function_exists( 'mb_strlen' ) ? mb_strlen( $text ) > 60 : strlen( $text ) > 60 ) {
			$text = Minn_Admin_Egress::clip( $text, 57 );
		}
		return $text;
	}

	/**
	 * Describe the difference between two global-styles configs in words,
	 * one line per changed thing ("H1 font → Quattrocento", "Background
	 * color: #ffffff → #f0efee", "Buttons hover color reset").
	 */
	private static function gs_describe_changes( $from, $to, $map = null, $structured = false ) {
		if ( null === $map ) {
			$map = self::gs_preset_map( self::gs_merged()['settings'] );
		}
		$a = self::gs_flatten( array( 'settings' => (array) ( $from['settings'] ?? array() ), 'styles' => (array) ( $from['styles'] ?? array() ) ) );
		$b = self::gs_flatten( array( 'settings' => (array) ( $to['settings'] ?? array() ), 'styles' => (array) ( $to['styles'] ?? array() ) ) );
		$paths = array_unique( array_merge( array_keys( $a ), array_keys( $b ) ) );
		// Styles first (what people see), then settings; stable within.
		usort( $paths, function ( $x, $y ) {
			$rx = 0 === strpos( $x, 'styles.' ) ? 0 : 1;
			$ry = 0 === strpos( $y, 'styles.' ) ? 0 : 1;
			return $rx === $ry ? strcmp( $x, $y ) : $rx - $ry;
		} );
		$lines = array();
		foreach ( $paths as $path ) {
			$old = $a[ $path ] ?? null;
			$new = $b[ $path ] ?? null;
			if ( $old === $new ) {
				continue;
			}
			$label = self::gs_label( $path );
			$is_block = 0 === strpos( $path, 'styles.blocks.' );
			$text = '';
			if ( $is_block ) {
				$nc = is_string( $new ) ? count( self::gs_flatten( json_decode( $new, true ) ?: array() ) ) : 0;
				if ( 0 === $nc ) {
					/* translators: %s: a block's name. */
					$text = sprintf( __( '%s reset to theme', 'minn-admin' ), $label );
				} else {
					/* translators: 1: a block's name, 2: number of style settings. */
					$text = sprintf( _n( '%1$s: %2$s setting', '%1$s: %2$s settings', $nc, 'minn-admin' ), $label, number_format_i18n( $nc ) );
				}
			} else {
				$ov = self::gs_value( $old, $map );
				$nv = self::gs_value( $new, $map );
				if ( '' === $nv ) {
					/* translators: %s: what was customized (e.g. "H1 font"). */
					$text = sprintf( __( '%s reset to theme', 'minn-admin' ), $label );
				} elseif ( '' === $ov ) {
					$text = $label . ' → ' . $nv;
				} else {
					$text = $label . ': ' . $ov . ' → ' . $nv;
				}
			}
			$lines[] = $structured ? array( 'path' => $path, 'text' => $text ) : $text;
		}
		return $lines;
	}

	/**
	 * The paths Minn edits directly, with their value class. Everything
	 * else in the global-styles record (per-block styles, background
	 * images, custom presets) stays the Site Editor's.
	 */
	private static function gs_editable_paths() {
		$paths = array(
			'styles.color.background'                       => 'color',
			'styles.color.text'                             => 'color',
			'styles.elements.link.color.text'               => 'color',
			'styles.elements.heading.color.text'            => 'color',
			'styles.elements.button.color.background'       => 'color',
			'styles.elements.button.color.text'             => 'color',
			'styles.elements.caption.color.text'            => 'color',
			'styles.typography.fontFamily'                  => 'font',
			'styles.elements.heading.typography.fontFamily' => 'font',
			'styles.typography.fontSize'                    => 'size',
			'styles.typography.lineHeight'                  => 'number',
			'styles.spacing.blockGap'                       => 'length',
			'styles.spacing.padding.top'                    => 'length',
			'styles.spacing.padding.right'                  => 'length',
			'styles.spacing.padding.bottom'                 => 'length',
			'styles.spacing.padding.left'                   => 'length',
			'settings.layout.contentSize'                   => 'length',
			'settings.layout.wideSize'                      => 'length',
		);
		// Per-level heading font and size: real customizations target H1,
		// H2 and H3 individually far more often than "all headings".
		for ( $i = 1; $i <= 6; $i++ ) {
			$paths[ "styles.elements.h{$i}.typography.fontFamily" ] = 'font';
			$paths[ "styles.elements.h{$i}.typography.fontSize" ]   = 'size';
		}
		return $paths;
	}

	private static function gs_get_path( $tree, $path ) {
		$node = $tree;
		foreach ( explode( '.', $path ) as $k ) {
			if ( ! is_array( $node ) || ! array_key_exists( $k, $node ) ) {
				return null;
			}
			$node = $node[ $k ];
		}
		return $node;
	}

	/** Set (or with null, unset and prune) a dot path on a config tree. */
	private static function gs_set_path( array $tree, $path, $value ) {
		$keys = explode( '.', $path );
		$ref  = &$tree;
		$trail = array();
		foreach ( $keys as $i => $k ) {
			if ( $i === count( $keys ) - 1 ) {
				if ( null === $value ) {
					unset( $ref[ $k ] );
				} else {
					$ref[ $k ] = $value;
				}
				break;
			}
			if ( ! isset( $ref[ $k ] ) || ! is_array( $ref[ $k ] ) ) {
				if ( null === $value ) {
					return $tree; // nothing to unset
				}
				$ref[ $k ] = array();
			}
			$trail[] = &$ref;
			$ref     = &$ref[ $k ];
		}
		unset( $ref );
		if ( null === $value ) {
			// Prune now-empty parents so a cleared field leaves no husk.
			for ( $i = count( $keys ) - 2; $i >= 0; $i-- ) {
				$parent = &$tree;
				for ( $j = 0; $j < $i; $j++ ) {
					$parent = &$parent[ $keys[ $j ] ];
				}
				if ( isset( $parent[ $keys[ $i ] ] ) && is_array( $parent[ $keys[ $i ] ] ) && empty( $parent[ $keys[ $i ] ] ) ) {
					unset( $parent[ $keys[ $i ] ] );
				}
				unset( $parent );
			}
		}
		return $tree;
	}

	/** Validate one editable value by class. Returns the clean value or a WP_Error. */
	private static function gs_clean_value( $class, $value, $catalog ) {
		$v = is_scalar( $value ) ? trim( (string) $value ) : '';
		if ( '' === $v ) {
			return null;
		}
		$preset = function ( $kind ) use ( $v, $catalog ) {
			if ( ! preg_match( '/^var\(\s*--wp--preset--' . $kind . '--([a-z0-9-]+)\s*\)$/i', $v, $m ) ) {
				return false;
			}
			foreach ( (array) ( $catalog[ $kind ] ?? array() ) as $e ) {
				if ( strtolower( $e['slug'] ) === strtolower( $m[1] ) ) {
					return 'var(--wp--preset--' . $kind . '--' . $e['slug'] . ')';
				}
			}
			return false;
		};
		$length = '/^(0|-?\d*\.?\d+(px|rem|em|%|vw|vh|ch|svw|dvw))$/i';
		switch ( $class ) {
			case 'color':
				if ( $p = $preset( 'color' ) ) { // phpcs:ignore Squiz.PHP.DisallowMultipleAssignments
					return $p;
				}
				if ( preg_match( '/^#([0-9a-f]{3}|[0-9a-f]{6}|[0-9a-f]{8})$/i', $v )
					|| preg_match( '/^(rgb|rgba|hsl|hsla)\(\s*[\d.%,\s\/]+\)$/i', $v )
					|| 'transparent' === strtolower( $v ) ) {
					return $v;
				}
				return new WP_Error( 'bad_color', __( 'Colors take a palette color, a hex value like #1a1a1a, or rgb()/hsl().', 'minn-admin' ), array( 'status' => 400 ) );
			case 'font':
				if ( $p = $preset( 'font-family' ) ) { // phpcs:ignore Squiz.PHP.DisallowMultipleAssignments
					return $p;
				}
				return new WP_Error( 'bad_font', __( 'Fonts must be one of the families the theme (or Font Library) provides.', 'minn-admin' ), array( 'status' => 400 ) );
			case 'size':
				if ( $p = $preset( 'font-size' ) ) { // phpcs:ignore Squiz.PHP.DisallowMultipleAssignments
					return $p;
				}
				if ( preg_match( $length, $v ) ) {
					return $v;
				}
				return new WP_Error( 'bad_size', __( 'Text sizes take a preset or a CSS length such as 18px or 1.125rem.', 'minn-admin' ), array( 'status' => 400 ) );
			case 'number':
				if ( preg_match( '/^\d*\.?\d+$/', $v ) || preg_match( $length, $v ) ) {
					return $v;
				}
				return new WP_Error( 'bad_number', __( 'Line height takes a number such as 1.6.', 'minn-admin' ), array( 'status' => 400 ) );
			case 'length':
				if ( $p = $preset( 'spacing' ) ) { // phpcs:ignore Squiz.PHP.DisallowMultipleAssignments
					return $p;
				}
				if ( preg_match( $length, $v ) ) {
					return $v;
				}
				return new WP_Error( 'bad_length', __( 'Widths and spacing take a CSS length such as 24px, 1.5rem or 5%.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		return new WP_Error( 'bad_value', __( 'Unsupported value.', 'minn-admin' ), array( 'status' => 400 ) );
	}

	/** Preset catalogs (every origin) keyed by CSS preset kind. */
	private static function gs_catalog( $settings ) {
		$out  = array( 'color' => array(), 'font-family' => array(), 'font-size' => array(), 'spacing' => array() );
		$defs = array(
			array( 'color', 'palette', 'color', 'color' ),
			array( 'typography', 'fontFamilies', 'font-family', 'fontFamily' ),
			array( 'typography', 'fontSizes', 'font-size', 'size' ),
			array( 'spacing', 'spacingSizes', 'spacing', 'size' ),
		);
		foreach ( $defs as $d ) {
			list( $group, $key, $kind, $vk ) = $d;
			$node = isset( $settings[ $group ][ $key ] ) ? $settings[ $group ][ $key ] : array();
			$origins = is_array( $node ) && isset( $node[0] ) ? array( 'theme' => $node ) : (array) $node;
			foreach ( array( 'theme', 'custom', 'default' ) as $origin ) {
				foreach ( (array) ( $origins[ $origin ] ?? array() ) as $e ) {
					if ( is_array( $e ) && ! empty( $e['slug'] ) ) {
						$out[ $kind ][] = array(
							'slug'   => (string) $e['slug'],
							'name'   => isset( $e['name'] ) && is_string( $e['name'] ) ? $e['name'] : (string) $e['slug'],
							'value'  => isset( $e[ $vk ] ) && is_scalar( $e[ $vk ] ) ? (string) $e[ $vk ] : '',
							'origin' => $origin,
						);
					}
				}
			}
		}
		return $out;
	}

	/** What the edit form needs: catalogs, the user's raw values, theme placeholders. */
	private static function gs_edit_payload( $current ) {
		$merged  = self::gs_merged();
		$catalog = self::gs_catalog( $merged['settings'] );
		$map     = self::gs_preset_map( $merged['settings'] );
		$values  = array();
		$theme   = array();
		foreach ( self::gs_editable_paths() as $path => $class ) {
			$uv = self::gs_get_path( $current, $path );
			$values[ $path ] = is_scalar( $uv ) ? (string) $uv : '';
			$mv = self::gs_get_path( $merged, $path );
			$theme[ $path ] = array(
				'raw'   => is_scalar( $mv ) ? (string) $mv : '',
				'label' => is_scalar( $mv ) ? self::gs_resolve( (string) $mv, $map, 'color' === $class ) : '',
			);
		}
		return array(
			'paths'   => self::gs_editable_paths(),
			'values'  => $values,
			'theme'   => $theme,
			'catalog' => $catalog,
			// Widths live under settings.*, which WordPress drops for anyone
			// without unfiltered_html; the client hides those fields then.
			'settingsWritable' => current_user_can( 'unfiltered_html' ),
		);
	}

	/**
	 * Direct edits to the whitelisted paths: read the user config, apply
	 * set/clear per path, write through core's global-styles route.
	 */
	public static function styles_update( WP_REST_Request $request ) {
		$changes = $request->get_param( 'changes' );
		if ( ! is_array( $changes ) || empty( $changes ) ) {
			return new WP_Error( 'no_changes', __( 'Nothing to change.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		$allowed = self::gs_editable_paths();
		$merged  = self::gs_merged();
		$catalog = self::gs_catalog( $merged['settings'] );
		$clean   = array();
		foreach ( $changes as $path => $value ) {
			$path = (string) $path;
			if ( ! isset( $allowed[ $path ] ) ) {
				/* translators: %s: a theme.json path. */
				return new WP_Error( 'bad_path', sprintf( __( '%s is not something Minn edits here.', 'minn-admin' ), $path ), array( 'status' => 400 ) );
			}
			if ( 0 === strpos( $path, 'settings.' ) && ! current_user_can( 'unfiltered_html' ) ) {
				return new WP_Error( 'settings_locked', __( 'WordPress only stores layout width changes for someone who can post unfiltered HTML, which this account cannot on this site.', 'minn-admin' ), array( 'status' => 403 ) );
			}
			$cv = self::gs_clean_value( $allowed[ $path ], $value, $catalog );
			if ( is_wp_error( $cv ) ) {
				return $cv;
			}
			$clean[ $path ] = $cv;
		}
		$id  = (int) WP_Theme_JSON_Resolver::get_user_global_styles_post_id();
		$cfg = self::gs_stored_config( $id );
		if ( is_wp_error( $cfg ) ) {
			return $cfg;
		}
		foreach ( $clean as $path => $value ) {
			$cfg = self::gs_set_path( $cfg, $path, $value );
		}
		$write = new WP_REST_Request( 'POST', '/wp/v2/global-styles/' . $id );
		$write->set_body_params( array( 'settings' => (object) self::gs_settings_to_write( $cfg['settings'] ?? array() ), 'styles' => (object) ( $cfg['styles'] ?? array() ) ) );
		$wres = rest_do_request( $write );
		if ( $wres->is_error() ) {
			return $wres->as_error();
		}
		return rest_ensure_response( array( 'ok' => true, 'changed' => array_keys( $clean ) ) );
	}

	/** styles/{sub}/*.json across parent + child (child wins by basename), sorted. */
	private static function gs_style_files( $sub ) {
		$files = array();
		foreach ( array_unique( array( get_template_directory(), get_stylesheet_directory() ) ) as $root ) {
			$dir = $root . '/styles' . ( '' !== $sub ? '/' . $sub : '' );
			foreach ( ( is_dir( $dir ) ? (array) glob( $dir . '/*.json' ) : array() ) as $path ) {
				$files[ basename( $path ) ] = $path;
			}
		}
		ksort( $files );
		return $files;
	}

	/** The active theme's own theme.json settings (child first). */
	private static function gs_theme_json_settings() {
		foreach ( array( get_stylesheet_directory() . '/theme.json', get_template_directory() . '/theme.json' ) as $tj ) {
			if ( file_exists( $tj ) ) {
				$decoded = json_decode( (string) file_get_contents( $tj ), true );
				return isset( $decoded['settings'] ) && is_array( $decoded['settings'] ) ? $decoded['settings'] : array();
			}
		}
		return array();
	}

	/** Keep only the subtrees under keys named $prop (color / typography), at any depth. */
	private static function gs_slice( $tree, $prop ) {
		if ( ! is_array( $tree ) ) {
			return array();
		}
		$out = array();
		foreach ( $tree as $k => $v ) {
			if ( (string) $k === $prop ) {
				$out[ $k ] = $v;
				continue;
			}
			if ( is_array( $v ) && ! isset( $v[0] ) ) {
				$sub = self::gs_slice( $v, $prop );
				if ( $sub ) {
					$out[ $k ] = $sub;
				}
			}
		}
		return $out;
	}

	/** Drop every subtree under keys named $prop, pruning emptied parents. */
	private static function gs_strip( $tree, $prop ) {
		if ( ! is_array( $tree ) ) {
			return $tree;
		}
		$out = array();
		foreach ( $tree as $k => $v ) {
			if ( (string) $k === $prop ) {
				continue;
			}
			if ( is_array( $v ) && ! isset( $v[0] ) ) {
				$sub = self::gs_strip( $v, $prop );
				if ( $sub ) {
					$out[ $k ] = $sub;
				}
				continue;
			}
			$out[ $k ] = $v;
		}
		return $out;
	}

	/** A partial's config: from its own file, else sliced from the full variation of that id. */
	private static function gs_partial_config( $kind, $id ) {
		$prop = 'colors' === $kind ? 'color' : 'typography';
		$path = self::gs_partial_file( $kind, $id );
		if ( '' !== $path ) {
			$decoded = json_decode( (string) file_get_contents( $path ), true );
			return is_array( $decoded ) ? array(
				'settings' => isset( $decoded['settings'] ) && is_array( $decoded['settings'] ) ? $decoded['settings'] : array(),
				'styles'   => isset( $decoded['styles'] ) && is_array( $decoded['styles'] ) ? $decoded['styles'] : array(),
			) : null;
		}
		// No partial of that id: slice the full variation (its colors or its
		// type), which is what "use this style's colors only" means.
		$path = self::gs_partial_file( '', $id );
		if ( '' === $path ) {
			return null;
		}
		$decoded = json_decode( (string) file_get_contents( $path ), true );
		if ( ! is_array( $decoded ) || isset( $decoded['blockTypes'] ) ) {
			return null;
		}
		return array(
			'settings' => self::gs_slice( isset( $decoded['settings'] ) ? $decoded['settings'] : array(), $prop ),
			'styles'   => self::gs_slice( isset( $decoded['styles'] ) ? $decoded['styles'] : array(), $prop ),
		);
	}

	/** Parse a color (preset var, hex, rgb/rgba) to [r,g,b], or null. */
	private static function gs_rgb( $value, $map ) {
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return null;
		}
		$v = trim( $value );
		if ( preg_match( '/^var\(\s*(--wp--preset--color--[a-z0-9-]+)/i', $v, $m ) ) {
			if ( ! isset( $map[ $m[1] ] ) ) {
				return null;
			}
			$v = $map[ $m[1] ]['value'];
		}
		if ( preg_match( '/^#([0-9a-f]{3})$/i', $v, $m ) ) {
			$h = $m[1];
			return array( hexdec( $h[0] . $h[0] ), hexdec( $h[1] . $h[1] ), hexdec( $h[2] . $h[2] ) );
		}
		if ( preg_match( '/^#([0-9a-f]{6})([0-9a-f]{2})?$/i', $v, $m ) ) {
			// A translucent color composites over something unknown: skip.
			if ( ! empty( $m[2] ) && hexdec( $m[2] ) < 255 ) {
				return null;
			}
			return array( hexdec( substr( $m[1], 0, 2 ) ), hexdec( substr( $m[1], 2, 2 ) ), hexdec( substr( $m[1], 4, 2 ) ) );
		}
		if ( preg_match( '/^rgba?\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)\s*(?:,\s*([\d.]+)\s*)?\)$/i', $v, $m ) ) {
			if ( isset( $m[4] ) && '' !== $m[4] && (float) $m[4] < 1 ) {
				return null;
			}
			return array( (int) $m[1], (int) $m[2], (int) $m[3] );
		}
		if ( 'white' === strtolower( $v ) ) {
			return array( 255, 255, 255 );
		}
		if ( 'black' === strtolower( $v ) ) {
			return array( 0, 0, 0 );
		}
		return null;
	}

	/** WCAG contrast ratio between two [r,g,b] colors. */
	private static function gs_contrast_ratio( $a, $b ) {
		$lum = function ( $rgb ) {
			$c = array();
			foreach ( $rgb as $ch ) {
				$x   = $ch / 255;
				$c[] = $x <= 0.03928 ? $x / 12.92 : pow( ( $x + 0.055 ) / 1.055, 2.4 );
			}
			return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
		};
		$l1 = $lum( $a );
		$l2 = $lum( $b );
		return ( max( $l1, $l2 ) + 0.05 ) / ( min( $l1, $l2 ) + 0.05 );
	}

	/**
	 * Site-level contrast: body text, links and headings against the page
	 * background, button text against the button background. AA is 4.5
	 * for body-size text and 3 for large text (headings). Pairs whose
	 * colors do not resolve (gradients, transparency, unknown presets)
	 * are left out rather than guessed.
	 */
	private static function gs_contrast_checks( $styles, $map ) {
		$bg    = self::gs_rgb( $styles['color']['background'] ?? '', $map );
		$pairs = array(
			array( 'text', __( 'Text', 'minn-admin' ), $styles['color']['text'] ?? '', $bg, 4.5 ),
			array( 'links', __( 'Links', 'minn-admin' ), $styles['elements']['link']['color']['text'] ?? '', $bg, 4.5 ),
			array( 'headings', __( 'Headings', 'minn-admin' ), $styles['elements']['heading']['color']['text'] ?? ( $styles['elements']['h1']['color']['text'] ?? '' ), $bg, 3 ),
			array( 'buttons', __( 'Buttons', 'minn-admin' ), $styles['elements']['button']['color']['text'] ?? '', self::gs_rgb( $styles['elements']['button']['color']['background'] ?? '', $map ), 4.5 ),
		);
		$out = array();
		foreach ( $pairs as $p ) {
			list( $id, $label, $fg_raw, $bg_rgb, $need ) = $p;
			$fg = self::gs_rgb( $fg_raw, $map );
			if ( ! $fg || ! $bg_rgb ) {
				continue;
			}
			$ratio = self::gs_contrast_ratio( $fg, $bg_rgb );
			$out[] = array(
				'id'    => $id,
				'label' => $label,
				'ratio' => round( $ratio, 1 ),
				'need'  => $need,
				'pass'  => $ratio >= $need,
			);
		}
		return $out;
	}

	private static function gs_partial_file( $kind, $id ) {
		$id = sanitize_file_name( $id );
		if ( '' === $id ) {
			return '';
		}
		// Child wins, so look there last.
		$found = '';
		foreach ( array_unique( array( get_template_directory(), get_stylesheet_directory() ) ) as $root ) {
			$path = $root . '/styles/' . ( '' !== $kind ? $kind . '/' : '' ) . $id . '.json';
			if ( file_exists( $path ) ) {
				$found = $path;
			}
		}
		return $found;
	}

	/** Deep merge: maps recurse, lists and scalars are replaced by the overlay. */
	private static function gs_merge( array $base, array $over ) {
		foreach ( $over as $k => $v ) {
			if ( is_array( $v ) && isset( $base[ $k ] ) && is_array( $base[ $k ] )
				&& ! ( isset( $v[0] ) || isset( $base[ $k ][0] ) ) ) {
				$base[ $k ] = self::gs_merge( $base[ $k ], $v );
			} else {
				$base[ $k ] = $v;
			}
		}
		return $base;
	}

	/**
	 * Use one slice of a style: a variation's colors (or type) replace the
	 * same slice of the current look, the model behind Gutenberg's palette
	 * and typeset pickers, written through core's route. `default` hands
	 * that slice back to the theme.
	 */
	public static function styles_mix( WP_REST_Request $request ) {
		$kind = (string) $request['kind'];
		$mid  = (string) $request['id'];
		$prop = 'colors' === $kind ? 'color' : 'typography';
		$is_default = ( 'default' === $mid );
		$decoded = $is_default ? array( 'settings' => array(), 'styles' => array() ) : self::gs_partial_config( $kind, $mid );
		if ( ! is_array( $decoded ) ) {
			return new WP_Error( 'no_partial', __( 'That palette or typeset is not part of the active theme.', 'minn-admin' ), array( 'status' => 404 ) );
		}
		if ( ! current_user_can( 'unfiltered_html' ) && ! empty( $decoded['settings'] ) ) {
			return new WP_Error( 'settings_locked', __( 'WordPress only stores a palette or typeset for someone who can post unfiltered HTML, which this account cannot on this site.', 'minn-admin' ), array( 'status' => 403 ) );
		}
		$id  = (int) WP_Theme_JSON_Resolver::get_user_global_styles_post_id();
		$cfg = self::gs_stored_config( $id );
		if ( is_wp_error( $cfg ) ) {
			return $cfg;
		}
		// A slice replaces the same slice of the current look: strip the
		// user's color (or type) keys first, then merge the new ones in, so
		// a palette with fewer colors does not inherit leftovers. Default
		// is the strip alone.
		$cfg['settings'] = self::gs_strip( $cfg['settings'], $prop );
		$cfg['styles']   = self::gs_strip( $cfg['styles'], $prop );
		if ( ! $is_default ) {
			$cfg['settings'] = self::gs_merge( $cfg['settings'], isset( $decoded['settings'] ) && is_array( $decoded['settings'] ) ? $decoded['settings'] : array() );
			$cfg['styles']   = self::gs_merge( $cfg['styles'], isset( $decoded['styles'] ) && is_array( $decoded['styles'] ) ? $decoded['styles'] : array() );
		}
		$write = new WP_REST_Request( 'POST', '/wp/v2/global-styles/' . $id );
		$write->set_body_params( array( 'settings' => (object) self::gs_settings_to_write( $cfg['settings'] ), 'styles' => (object) $cfg['styles'] ) );
		$wres = rest_do_request( $write );
		if ( $wres->is_error() ) {
			return $wres->as_error();
		}
		return rest_ensure_response( array( 'ok' => true ) );
	}

	/**
	 * The stored settings as a save should send them. The raw read keeps
	 * presets as they were written, and a palette or typeset applied by
	 * someone who may post unfiltered HTML is stored as a flat list. For
	 * anyone else, core's kses pass on the post keeps only presets filed
	 * under their origin, so a save of one link color dropped every flat
	 * palette, font and size the edit never touched. Their settings go out
	 * as core's own read files them (WP_Theme_JSON, origin 'custom'), which
	 * is what the Site Editor sends.
	 *
	 * @param array $settings Stored settings.
	 * @return array
	 */
	private static function gs_settings_to_write( $settings ) {
		$settings = is_array( $settings ) ? $settings : array();
		if ( ! $settings || current_user_can( 'unfiltered_html' ) || ! class_exists( 'WP_Theme_JSON' ) ) {
			return $settings;
		}
		$json = new WP_Theme_JSON(
			array(
				'version'                     => WP_Theme_JSON::LATEST_SCHEMA,
				'isGlobalStylesUserThemeJSON' => true,
				'settings'                    => $settings,
			),
			'custom'
		);
		$raw = $json->get_raw_data();
		return isset( $raw['settings'] ) && is_array( $raw['settings'] ) ? $raw['settings'] : $settings;
	}

	/** The Customized lines with who/when per line (same order as `changes`). */
	private static function gs_change_meta( $current ) {
		$who   = self::gs_attribution( $current );
		$lines = self::gs_describe_changes( array(), $current, null, true );
		$out   = array();
		foreach ( $lines as $l ) {
			$out[] = isset( $who[ $l['path'] ] ) ? $who[ $l['path'] ] : null;
		}
		return $out;
	}

	/**
	 * The theme's full variations as the config a write of each would store
	 * (the same sanitizer the picker's active-detection uses), keyed by id.
	 */
	private static function gs_variation_configs() {
		static $cache = null;
		if ( null !== $cache ) {
			return $cache;
		}
		$cache = array();
		foreach ( self::gs_style_files( '' ) as $base => $path ) {
			$decoded = json_decode( (string) file_get_contents( $path ), true );
			if ( ! is_array( $decoded ) || isset( $decoded['blockTypes'] ) ) {
				continue;
			}
			$settings = isset( $decoded['settings'] ) && is_array( $decoded['settings'] ) ? $decoded['settings'] : array();
			$styles   = isset( $decoded['styles'] ) && is_array( $decoded['styles'] ) ? $decoded['styles'] : array();
			if ( current_user_can( 'unfiltered_html' ) ) {
				$san = ( new WP_Theme_JSON( $decoded, 'custom' ) )->get_raw_data();
			} else {
				$san = WP_Theme_JSON::remove_insecure_properties(
					array( 'settings' => $settings, 'styles' => $styles, 'isGlobalStylesUserThemeJSON' => true, 'version' => WP_Theme_JSON::LATEST_SCHEMA ),
					'custom'
				);
			}
			$cache[ preg_replace( '/\.json$/', '', $base ) ] = array(
				'title'    => isset( $decoded['title'] ) && is_string( $decoded['title'] ) ? $decoded['title'] : $base,
				'settings' => isset( $san['settings'] ) ? (array) $san['settings'] : array(),
				'styles'   => isset( $san['styles'] ) ? (array) $san['styles'] : array(),
			);
		}
		return $cache;
	}

	/**
	 * Drop per-block style-variation branches (styles.blocks.X.variations)
	 * before comparing configs. WP_Theme_JSON keeps those keys only for
	 * block-style variations registered at that moment, and registration
	 * happens as a side effect of loading merged theme data, so the same
	 * variation file sanitizes differently depending on what ran earlier
	 * in the request. The stored config may carry them or not for the same
	 * reason; neither side should decide identity.
	 */
	private static function gs_comparable( $cfg ) {
		$styles = isset( $cfg['styles'] ) && is_array( $cfg['styles'] ) ? $cfg['styles'] : array();
		if ( isset( $styles['blocks'] ) && is_array( $styles['blocks'] ) ) {
			foreach ( $styles['blocks'] as $name => $b ) {
				if ( is_array( $b ) && array_key_exists( 'variations', $b ) ) {
					unset( $styles['blocks'][ $name ]['variations'] );
					if ( empty( $styles['blocks'][ $name ] ) ) {
						unset( $styles['blocks'][ $name ] );
					}
				}
			}
			if ( empty( $styles['blocks'] ) ) {
				unset( $styles['blocks'] );
			}
		}
		return array(
			'settings' => isset( $cfg['settings'] ) && is_array( $cfg['settings'] ) ? $cfg['settings'] : array(),
			'styles'   => $styles,
		);
	}

	/** The variation title a config equals, or ''. */
	private static function gs_variation_match( $cfg ) {
		$c = self::gs_comparable( $cfg );
		foreach ( self::gs_variation_configs() as $v ) {
			$w = self::gs_comparable( $v );
			if ( $c['settings'] == $w['settings'] && $c['styles'] == $w['styles'] ) {
				return $v['title'];
			}
		}
		return '';
	}

	/**
	 * Who last changed each path of the current config, and when: walk the
	 * revisions oldest to newest and remember the save that set each
	 * flattened value; a path whose remembered value is still the current
	 * one carries that save's author and date.
	 *
	 * @return array path => { author, date }
	 */
	private static function gs_attribution( $current ) {
		$id  = (int) WP_Theme_JSON_Resolver::get_user_global_styles_post_id();
		$req = new WP_REST_Request( 'GET', '/wp/v2/global-styles/' . $id . '/revisions' );
		$req->set_param( 'context', 'edit' );
		$req->set_param( 'per_page', 100 );
		$res = rest_do_request( $req );
		if ( $res->is_error() ) {
			return array();
		}
		$now  = self::gs_flatten( array( 'settings' => (array) ( $current['settings'] ?? array() ), 'styles' => (array) ( $current['styles'] ?? array() ) ) );
		$seen = array();
		$last = array();
		$names = array();
		foreach ( array_reverse( (array) $res->get_data() ) as $r ) {
			$cfg  = self::gs_revision_config( (array) $r );
			$flat = self::gs_flatten( $cfg );
			$uid  = (int) ( $r['author'] ?? 0 );
			if ( ! isset( $names[ $uid ] ) ) {
				$u = $uid ? get_userdata( $uid ) : null;
				$names[ $uid ] = $u ? $u->display_name : __( 'Unknown', 'minn-admin' );
			}
			foreach ( $flat as $path => $val ) {
				if ( ! array_key_exists( $path, $seen ) || $seen[ $path ] !== $val ) {
					$seen[ $path ] = $val;
					$last[ $path ] = array( 'author' => $names[ $uid ], 'date' => isset( $r['date_gmt'] ) ? $r['date_gmt'] . 'Z' : '' );
				}
			}
			foreach ( array_keys( $seen ) as $path ) {
				if ( ! array_key_exists( $path, $flat ) ) {
					unset( $seen[ $path ], $last[ $path ] );
				}
			}
		}
		$out = array();
		foreach ( $now as $path => $val ) {
			if ( isset( $last[ $path ] ) && array_key_exists( $path, $seen ) && $seen[ $path ] === $val ) {
				$out[ $path ] = $last[ $path ];
			}
		}
		return $out;
	}

	/** One revision's settings/styles as plain arrays. */
	/**
	 * The user styles as stored, for a write that changes part of them.
	 * Core's REST read passes the config through WP_Theme_JSON, which drops
	 * the styles of every block and block style variation not registered on
	 * the server (one a plugin registers in the editor only, or a plugin
	 * switched off) and any key outside this core's schema, so writing that
	 * copy back deleted what the edit never touched. The stored post is read
	 * instead, moved to the current schema as core's read does
	 * (WP_Theme_JSON_Schema::migrate, which sanitizes nothing). A post that
	 * is not a user config falls back to core's read.
	 *
	 * @param int $id The user global styles post.
	 * @return array|WP_Error { settings, styles }
	 */
	private static function gs_stored_config( $id ) {
		$post = $id ? get_post( $id ) : null;
		$raw  = ( $post && 'wp_global_styles' === $post->post_type ) ? json_decode( (string) $post->post_content, true ) : null;
		if ( is_array( $raw ) && ! empty( $raw['isGlobalStylesUserThemeJSON'] ) ) {
			if ( class_exists( 'WP_Theme_JSON_Schema' ) && method_exists( 'WP_Theme_JSON_Schema', 'migrate' ) ) {
				$raw = WP_Theme_JSON_Schema::migrate( $raw, 'custom' );
			}
			return array(
				'settings' => isset( $raw['settings'] ) && is_array( $raw['settings'] ) ? $raw['settings'] : array(),
				'styles'   => isset( $raw['styles'] ) && is_array( $raw['styles'] ) ? $raw['styles'] : array(),
			);
		}
		$req = new WP_REST_Request( 'GET', '/wp/v2/global-styles/' . $id );
		$req->set_param( 'context', 'edit' );
		$res = rest_do_request( $req );
		if ( $res->is_error() ) {
			return $res->as_error();
		}
		return self::gs_revision_config( (array) $res->get_data() );
	}

	private static function gs_revision_config( $row ) {
		return array(
			'settings' => ! empty( $row['settings'] ) ? (array) json_decode( wp_json_encode( $row['settings'] ), true ) : array(),
			'styles'   => ! empty( $row['styles'] ) ? (array) json_decode( wp_json_encode( $row['styles'] ), true ) : array(),
		);
	}

	/**
	 * Global-styles history: every revision of the user styles post, newest
	 * first, each described against the one before it. Pure core REST
	 * underneath (wp/v2/global-styles/{id}/revisions); this adds the words.
	 */
	public static function styles_history() {
		$id  = (int) WP_Theme_JSON_Resolver::get_user_global_styles_post_id();
		$req = new WP_REST_Request( 'GET', '/wp/v2/global-styles/' . $id . '/revisions' );
		$req->set_param( 'context', 'edit' );
		$req->set_param( 'per_page', 100 );
		$res = rest_do_request( $req );
		if ( $res->is_error() ) {
			return $res->as_error();
		}
		$rows = (array) $res->get_data();
		$cur  = new WP_REST_Request( 'GET', '/wp/v2/global-styles/' . $id );
		$cur->set_param( 'context', 'edit' );
		$cres    = rest_do_request( $cur );
		$current = $cres->is_error() ? array( 'settings' => array(), 'styles' => array() ) : self::gs_revision_config( (array) $cres->get_data() );
		$map     = self::gs_preset_map( self::gs_merged()['settings'] );

		// Oldest → newest for the diffs, then flip for display.
		$asc = array_reverse( $rows );
		$out = array();
		$prev = array( 'settings' => array(), 'styles' => array() );
		$names = array();
		foreach ( $asc as $r ) {
			$cfg     = self::gs_revision_config( (array) $r );
			$changes = self::gs_describe_changes( $prev, $cfg, $map );
			$uid     = (int) ( $r['author'] ?? 0 );
			if ( ! isset( $names[ $uid ] ) ) {
				$u = $uid ? get_userdata( $uid ) : null;
				$names[ $uid ] = $u ? $u->display_name : __( 'Unknown', 'minn-admin' );
			}
			$out[] = array(
				'id'        => (int) $r['id'],
				'date'      => isset( $r['date_gmt'] ) ? $r['date_gmt'] . 'Z' : '',
				'author'    => $names[ $uid ],
				'changes'   => $changes,
				'current'   => ( $cfg['settings'] == $current['settings'] && $cfg['styles'] == $current['styles'] ),
				'empty'     => empty( $cfg['settings'] ) && empty( $cfg['styles'] ),
				// A save that equals one of the theme's variations reads as
				// "Applied X" rather than forty block lines.
				'variation' => self::gs_variation_match( $cfg ),
			);
			$prev = $cfg;
		}
		return rest_ensure_response( array(
			'userStylesId' => $id,
			'total'        => count( $out ),
			'rows'         => array_reverse( $out ),
		) );
	}

	/**
	 * Restore a global-styles revision by writing its settings + styles
	 * back through core's own route, so the same sanitization and
	 * capability checks apply as any Site Editor save. Returns the fresh
	 * variations payload so the client repaints in one round trip.
	 */
	public static function styles_restore( WP_REST_Request $request ) {
		$id  = (int) WP_Theme_JSON_Resolver::get_user_global_styles_post_id();
		$rev = (int) $request['revision'];
		$req = new WP_REST_Request( 'GET', '/wp/v2/global-styles/' . $id . '/revisions/' . $rev );
		$req->set_param( 'context', 'edit' );
		$res = rest_do_request( $req );
		if ( $res->is_error() ) {
			return $res->as_error();
		}
		$cfg   = self::gs_revision_config( (array) $res->get_data() );
		$write = new WP_REST_Request( 'POST', '/wp/v2/global-styles/' . $id );
		$write->set_body_params( array( 'settings' => (object) $cfg['settings'], 'styles' => (object) $cfg['styles'] ) );
		$wres = rest_do_request( $write );
		if ( $wres->is_error() ) {
			return $wres->as_error();
		}
		return rest_ensure_response( array( 'ok' => true, 'restored' => $rev ) );
	}

	public static function search_themes( WP_REST_Request $request ) {
		require_once ABSPATH . 'wp-admin/includes/theme.php';

		// No search term → the popular directory, so the Add theme dialog
		// opens with something to pick instead of a blank box.
		$q    = sanitize_text_field( (string) $request['q'] );
		$args = '' === $q
			? array( 'browse' => 'popular' )
			: array( 'search' => $q );

		$res = themes_api(
			'query_themes',
			array_merge(
				$args,
				array(
					'per_page' => 12,
					'fields'   => array(
						'screenshot_url' => true,
						'rating'         => true,
						'active_installs'=> true,
					),
				)
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}

		$installed = array_keys( wp_get_themes() );

		$items = array();
		foreach ( (array) $res->themes as $t ) {
			$t       = (array) $t;
			$items[] = array(
				'slug'       => $t['slug'],
				'name'       => html_entity_decode( wp_strip_all_tags( $t['name'] ), ENT_QUOTES ),
				'version'    => isset( $t['version'] ) ? $t['version'] : '',
				'screenshot' => isset( $t['screenshot_url'] ) ? $t['screenshot_url'] : '',
				'installs'   => isset( $t['active_installs'] ) ? (int) $t['active_installs'] : 0,
				'installed'  => in_array( $t['slug'], $installed, true ),
				'active'     => get_stylesheet() === $t['slug'],
			);
		}
		return rest_ensure_response( array( 'themes' => $items ) );
	}

	/**
	 * Install a theme from the wordpress.org directory by slug.
	 */
	public static function install_theme( WP_REST_Request $request ) {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/theme.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';

		$slug = sanitize_key( $request['slug'] );
		$api  = themes_api( 'theme_information', array( 'slug' => $slug ) );
		if ( is_wp_error( $api ) ) {
			return $api;
		}

		$skin     = new WP_Ajax_Upgrader_Skin();
		$upgrader = new Theme_Upgrader( $skin );
		$result   = $upgrader->install( $api->download_link );

		if ( ! $result || is_wp_error( $result ) ) {
			$errors = $skin->get_error_messages();
			return new WP_Error( 'install_failed', $errors ? implode( ' ', (array) $errors ) : __( 'Install failed.', 'minn-admin' ), array( 'status' => 500 ) );
		}
		return rest_ensure_response( array( 'installed' => true, 'stylesheet' => $slug ) );
	}

	/**
	 * Install a theme from an uploaded zip.
	 */
	public static function upload_theme( WP_REST_Request $request ) {
		$files = $request->get_file_params();
		if ( empty( $files['file'] ) || empty( $files['file']['tmp_name'] ) ) {
			return new WP_Error( 'no_file', __( 'No file uploaded.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		if ( ! preg_match( '/\.zip$/i', $files['file']['name'] ) ) {
			return new WP_Error( 'not_zip', __( 'Theme uploads must be .zip files.', 'minn-admin' ), array( 'status' => 400 ) );
		}

		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/theme.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';

		$package = wp_tempnam( $files['file']['name'] );
		if ( ! $package || ! move_uploaded_file( $files['file']['tmp_name'], $package ) ) {
			return new WP_Error( 'move_failed', __( 'Could not store the upload.', 'minn-admin' ), array( 'status' => 500 ) );
		}

		if ( empty( $request['overwrite'] ) ) {
			$offer = self::upload_existing_offer( $package, 'theme' );
			if ( $offer ) {
				@unlink( $package ); // phpcs:ignore
				return $offer;
			}
		}

		$skin     = new WP_Ajax_Upgrader_Skin();
		$upgrader = new Theme_Upgrader( $skin );
		$result   = $upgrader->install( $package, array( 'overwrite_package' => ! empty( $request['overwrite'] ) ) );
		@unlink( $package ); // phpcs:ignore

		if ( ! $result || is_wp_error( $result ) ) {
			$offer = self::upload_overwrite_offer( $upgrader, $result, 'theme' );
			if ( $offer ) {
				return $offer;
			}
			$errors = $skin->get_error_messages();
			return new WP_Error( 'install_failed', $errors ? implode( ' ', (array) $errors ) : __( 'Install failed.', 'minn-admin' ), array( 'status' => 500 ) );
		}
		return rest_ensure_response( array( 'installed' => true, 'stylesheet' => $upgrader->theme_info() ? $upgrader->theme_info()->get_stylesheet() : null ) );
	}

	/**
	 * Search the wordpress.org plugin directory (proxied server-side so the
	 * app never talks to external hosts).
	 */
	public static function search_plugins( WP_REST_Request $request ) {
		require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		$page = max( 1, (int) $request['page'] );
		$res  = plugins_api(
			'query_plugins',
			array(
				'search'   => sanitize_text_field( $request['q'] ),
				'per_page' => 12,
				'page'     => $page,
				'fields'   => array(
					'icons'             => true,
					'short_description' => true,
					'active_installs'   => true,
					'rating'            => true,
				),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}

		// Directory names of installed plugins, for "Installed" labels.
		$installed = array();
		foreach ( array_keys( get_plugins() ) as $file ) {
			$installed[ dirname( $file ) ] = $file;
		}

		$items = array();
		foreach ( (array) $res->plugins as $p ) {
			$p       = (array) $p;
			$icons   = isset( $p['icons'] ) ? (array) $p['icons'] : array();
			$items[] = array(
				'slug'        => $p['slug'],
				'name'        => html_entity_decode( wp_strip_all_tags( $p['name'] ), ENT_QUOTES ),
				'description' => html_entity_decode( wp_strip_all_tags( isset( $p['short_description'] ) ? $p['short_description'] : '' ), ENT_QUOTES ),
				'installs'    => isset( $p['active_installs'] ) ? (int) $p['active_installs'] : 0,
				'rating'      => isset( $p['rating'] ) ? (int) $p['rating'] : 0,
				'version'     => isset( $p['version'] ) ? $p['version'] : '',
				'icon'        => isset( $icons['1x'] ) ? $icons['1x'] : ( isset( $icons['default'] ) ? $icons['default'] : '' ),
				'installed'   => isset( $installed[ $p['slug'] ] ) ? $installed[ $p['slug'] ] : null,
			);
		}
		$info = isset( $res->info ) ? (array) $res->info : array();
		return rest_ensure_response(
			array(
				'plugins' => $items,
				'page'    => $page,
				'pages'   => isset( $info['pages'] ) ? (int) $info['pages'] : 1,
				'total'   => isset( $info['results'] ) ? (int) $info['results'] : count( $items ),
			)
		);
	}

	/**
	 * A plugin's changelog: what its pending update changes, or, with no
	 * update on offer, the release notes behind the version it runs.
	 *
	 * Reads the plugin's entry from the update_plugins transient (the offer
	 * in `response`, else the current-version record in `no_update`, which
	 * is how the transient names a wp.org plugin that is up to date), then
	 * asks plugins_api( 'plugin_information' ) for the plugin's sections.
	 * That is the same call wp-admin's "View version X details" makes, so a
	 * self-hosted updater that answers it (EDD-SL, Freemius) gets its
	 * changelog shown too; a vendor that never wired one up gets an honest
	 * empty answer plus whatever details URL it put in the transient.
	 *
	 * The HTML is a vendor document. It is reduced to plain text markup
	 * (headings, lists, emphasis, links) before it leaves the server, and
	 * split on the wp.org convention of one h4 per version so the modal can
	 * offer a version rail.
	 */
	public static function plugin_changelog( WP_REST_Request $request ) {
		$file = (string) $request['plugin'];
		if ( ! $file || false !== strpos( $file, '..' ) ) {
			return new WP_Error( 'bad_plugin', __( 'Plugin file is required.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$all       = get_plugins();
		$installed = isset( $all[ $file ] ) ? $all[ $file ] : null;
		if ( ! $installed ) {
			return new WP_Error( 'not_installed', __( 'That plugin is not installed.', 'minn-admin' ), array( 'status' => 404 ) );
		}
		// A site's Plugins screen and core's plugins endpoint do not show a
		// site's administrator a network-only plugin that is not active
		// there (WP_REST_Plugins_Controller::check_read_permission()).
		if ( is_multisite() && is_network_only_plugin( $file ) && ! is_plugin_active( $file ) && ! Minn_Admin::network_owner() ) {
			return new WP_Error( 'forbidden', __( 'Sorry, you are not allowed to manage this plugin.', 'minn-admin' ), array( 'status' => 403 ) );
		}
		$tr    = get_site_transient( 'update_plugins' );
		$offer = isset( $tr->response[ $file ] ) ? (object) $tr->response[ $file ] : null;
		$known = $offer ? $offer : ( isset( $tr->no_update[ $file ] ) ? (object) $tr->no_update[ $file ] : null );
		if ( ! $known ) {
			// Every plugin toggle empties the transient (the letter-tile
			// effect on the cards); a plugin the transient has no record of
			// gets one fresh check before it counts as unknown, at most
			// once per five minutes per plugin.
			$lock = 'minn_cl_primed_' . md5( $file );
			if ( ! get_transient( $lock ) ) {
				set_transient( $lock, 1, 5 * MINUTE_IN_SECONDS );
				wp_update_plugins();
				$tr    = get_site_transient( 'update_plugins' );
				$offer = isset( $tr->response[ $file ] ) ? (object) $tr->response[ $file ] : null;
				$known = $offer ? $offer : ( isset( $tr->no_update[ $file ] ) ? (object) $tr->no_update[ $file ] : null );
			}
		}
		$slug    = $known && isset( $known->slug ) && $known->slug ? sanitize_title( (string) $known->slug ) : dirname( $file );
		$offered = $offer && isset( $offer->new_version ) ? (string) $offer->new_version : '';
		$host_is = function ( $url, $host ) {
			$h = wp_parse_url( (string) $url, PHP_URL_HOST );
			return $h && ( $h === $host || substr( $h, -strlen( '.' . $host ) ) === '.' . $host );
		};
		// wp.org entries carry id "w.org/plugins/<slug>"; older shapes only
		// the directory URL or the downloads host. Anything else is a
		// vendor's own update server, and a plugin with no entry at all is
		// one wp.org does not list (an Update URI elsewhere, or nowhere).
		$wporg = $known && (
			( isset( $known->id ) && 0 === strpos( (string) $known->id, 'w.org/plugins/' ) )
			|| $host_is( isset( $known->url ) ? $known->url : '', 'wordpress.org' )
			|| $host_is( isset( $known->package ) ? $known->package : '', 'downloads.wordpress.org' )
		);
		$details = $known && isset( $known->url ) && $known->url ? esc_url_raw( (string) $known->url ) : '';
		if ( $wporg ) {
			$details = 'https://wordpress.org/plugins/' . $slug . '/#developers';
		}
		if ( ! $details && ! empty( $installed['PluginURI'] ) ) {
			$details = esc_url_raw( (string) $installed['PluginURI'] );
		}
		$notice = $offer && isset( $offer->upgrade_notice ) && is_string( $offer->upgrade_notice )
			? trim( html_entity_decode( wp_strip_all_tags( $offer->upgrade_notice ), ENT_QUOTES ) )
			: '';

		$payload = array(
			'file'      => $file,
			'slug'      => $slug,
			'name'      => html_entity_decode( wp_strip_all_tags( $installed['Name'] ), ENT_QUOTES ),
			'installed' => (string) $installed['Version'],
			'offered'   => $offered,
			'source'    => $wporg ? 'wporg' : 'vendor',
			'url'       => $details,
			'notice'    => $notice,
			'sections'  => array(),
			'from'      => 'api',
		);

		$cache_key = 'minn_plugin_cl_' . md5( $file . '|' . $installed['Version'] . '|' . $offered );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) && isset( $cached['sections'] ) ) {
			$payload['sections'] = $cached['sections'];
			$payload['from']     = isset( $cached['from'] ) ? $cached['from'] : 'api';
			return rest_ensure_response( $payload );
		}

		require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		// Vendor plugins_api hooks run here, and one whose own update
		// server is unreachable can throw (an EDD updater assigning onto a
		// false response). wp-admin's "View details" white-screens on that;
		// this route treats it as no answer and reads the bundled file.
		try {
			$res = plugins_api(
				'plugin_information',
				array(
					'slug'   => $slug,
					'fields' => array(
						'sections'          => true,
						'short_description' => false,
						'description'       => false,
						'icons'             => false,
						'banners'           => false,
						'reviews'           => false,
						'ratings'           => false,
						'downloaded'        => false,
						'active_installs'   => false,
						'tags'              => false,
						'contributors'      => false,
						'compatibility'     => false,
						'versions'          => false,
					),
				)
			);
		} catch ( \Throwable $e ) {
			$res = new WP_Error( 'vendor_hook_failed', $e->getMessage() );
		}
		$fallback = $offered ? $offered : (string) $installed['Version'];
		$html     = '';
		if ( ! is_wp_error( $res ) ) {
			$res = (object) $res;
			// A vendor offer whose slug happens to match a directory plugin
			// gets wp.org's answer for the STRANGER when no vendor hook
			// replied. wp.org's own responses point their download at its
			// host; a vendor's hook points at the vendor's.
			if ( $wporg || ! $host_is( isset( $res->download_link ) ? $res->download_link : '', 'downloads.wordpress.org' ) ) {
				$sections = isset( $res->sections ) ? (array) $res->sections : array();
				$html     = isset( $sections['changelog'] ) ? (string) $sections['changelog'] : '';
			}
		}
		$payload['sections'] = self::changelog_sections_from_html( $html, $fallback );
		// No published notes: the plugin's own folder often carries them
		// (changelog.txt, or the readme's changelog section).
		if ( ! $payload['sections'] && '.' !== dirname( $file ) ) {
			$payload['sections'] = self::changelog_sections_from_dir( WP_PLUGIN_DIR . '/' . dirname( $file ), $fallback );
			$payload['from']     = $payload['sections'] ? 'local' : '';
		}
		set_transient( $cache_key, array( 'sections' => $payload['sections'], 'from' => $payload['from'] ), 12 * HOUR_IN_SECONDS );
		return rest_ensure_response( $payload );
	}

	/**
	 * A theme's changelog. wordpress.org publishes none for themes (its
	 * theme_information answer carries only a description), so this is
	 * mostly the local file the theme ships (changelog.txt, readme.txt's
	 * changelog section); a vendor's own themes_api hook is tried first.
	 */
	public static function theme_changelog( WP_REST_Request $request ) {
		$stylesheet = (string) $request['theme'];
		if ( ! $stylesheet || false !== strpos( $stylesheet, '..' ) ) {
			return new WP_Error( 'bad_theme', __( 'Theme is required.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		// An installed theme only, as activate and delete take it: a folder
		// inside one (twentytwentyfive/assets) is not a theme to read about.
		$theme = self::get_valid_theme( $stylesheet );
		// On multisite a subsite admin only sees themes the network allows
		// for their site (core's themes.php, list_themes, theme_activate);
		// anything else answers exactly like a theme that is not there.
		if ( ! $theme || ( ! Minn_Admin::network_owner() && ! $theme->is_allowed() ) ) {
			return new WP_Error( 'not_installed', __( 'That theme is not installed.', 'minn-admin' ), array( 'status' => 404 ) );
		}
		$tr    = get_site_transient( 'update_themes' );
		$offer = isset( $tr->response[ $stylesheet ] ) ? (object) $tr->response[ $stylesheet ] : null;
		$known = $offer ? $offer : ( isset( $tr->no_update[ $stylesheet ] ) ? (object) $tr->no_update[ $stylesheet ] : null );
		if ( ! $known ) {
			// Same as plugins: a theme switch empties the transient.
			$lock = 'minn_cl_primed_theme_' . md5( $stylesheet );
			if ( ! get_transient( $lock ) ) {
				set_transient( $lock, 1, 5 * MINUTE_IN_SECONDS );
				wp_update_themes();
				$tr    = get_site_transient( 'update_themes' );
				$offer = isset( $tr->response[ $stylesheet ] ) ? (object) $tr->response[ $stylesheet ] : null;
				$known = $offer ? $offer : ( isset( $tr->no_update[ $stylesheet ] ) ? (object) $tr->no_update[ $stylesheet ] : null );
			}
		}
		$offered = $offer && isset( $offer->new_version ) ? (string) $offer->new_version : '';
		$host_is = function ( $url, $host ) {
			$h = wp_parse_url( (string) $url, PHP_URL_HOST );
			return $h && ( $h === $host || substr( $h, -strlen( '.' . $host ) ) === '.' . $host );
		};
		$wporg = $known && (
			$host_is( isset( $known->url ) ? $known->url : '', 'wordpress.org' )
			|| $host_is( isset( $known->package ) ? $known->package : '', 'downloads.wordpress.org' )
		);
		$details = $known && isset( $known->url ) && $known->url ? esc_url_raw( (string) $known->url ) : '';
		if ( $wporg ) {
			$details = 'https://wordpress.org/themes/' . sanitize_title( $stylesheet ) . '/';
		}
		if ( ! $details && $theme->get( 'ThemeURI' ) ) {
			$details = esc_url_raw( (string) $theme->get( 'ThemeURI' ) );
		}
		$installed = (string) $theme->get( 'Version' );
		$payload   = array(
			'file'      => $stylesheet,
			'slug'      => $stylesheet,
			'kind'      => 'theme',
			'name'      => html_entity_decode( wp_strip_all_tags( (string) $theme->get( 'Name' ) ), ENT_QUOTES ),
			'installed' => $installed,
			'offered'   => $offered,
			'source'    => $wporg ? 'wporg' : 'vendor',
			'url'       => $details,
			'notice'    => '',
			'sections'  => array(),
			'from'      => 'api',
		);
		$cache_key = 'minn_theme_cl_' . md5( $stylesheet . '|' . $installed . '|' . $offered );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) && isset( $cached['sections'] ) ) {
			$payload['sections'] = $cached['sections'];
			$payload['from']     = isset( $cached['from'] ) ? $cached['from'] : 'api';
			return rest_ensure_response( $payload );
		}
		$fallback = $offered ? $offered : $installed;
		$html     = '';
		// Only a vendor hook can answer with a changelog; wp.org's own
		// reply never carries one, so the network call is skipped there.
		if ( ! $wporg ) {
			require_once ABSPATH . 'wp-admin/includes/theme.php';
			try {
				$res = themes_api( 'theme_information', array( 'slug' => $stylesheet, 'fields' => array( 'sections' => true ) ) );
			} catch ( \Throwable $e ) {
				$res = new WP_Error( 'vendor_hook_failed', $e->getMessage() );
			}
			if ( ! is_wp_error( $res ) ) {
				$res = (object) $res;
				if ( ! $host_is( isset( $res->download_link ) ? $res->download_link : '', 'downloads.wordpress.org' ) ) {
					$sections = isset( $res->sections ) ? (array) $res->sections : array();
					$html     = isset( $sections['changelog'] ) ? (string) $sections['changelog'] : '';
				}
			}
		}
		$payload['sections'] = self::changelog_sections_from_html( $html, $fallback );
		if ( ! $payload['sections'] ) {
			$payload['sections'] = self::changelog_sections_from_dir( $theme->get_stylesheet_directory(), $fallback );
			$payload['from']     = $payload['sections'] ? 'local' : '';
		}
		set_transient( $cache_key, array( 'sections' => $payload['sections'], 'from' => $payload['from'] ), 12 * HOUR_IN_SECONDS );
		return rest_ensure_response( $payload );
	}

	/**
	 * The date and version in a release heading, or null when the line is
	 * not one. Accepts the shapes readmes and changelog files actually use:
	 * "1.2.3", "v1.2.3", "Version 1.2.3", "= 1.2.3 =", "## [1.2.3]",
	 * "1.2.3 - 2026-01-01", "1.2.3 (Date: Jan 5, 2026)", "1.2.3 | 5th
	 * January 2026", "1.2.3: 02.09.2026", and date-first "2026-01-01 1.2.3"
	 * or "2026-01-01 - version 1.2.3". The version is the first token; a
	 * date anywhere beside it is kept; any other tail is dropped ("1.2.3 -
	 * Hotfix" reads 1.2.3) unless $strict, where a tail longer than a word
	 * or two means the line is prose, not a heading.
	 */
	public static function release_heading( $text, $strict = false ) {
		$t = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES );
		// Markdown / readme decoration and the words around a date.
		$t = preg_replace( '/^[\s=#*\-–—|>]+|[\s=#*]+$/u', '', $t );
		$t = preg_replace( '/[\[\]()*_`]/u', ' ', $t );
		$t = preg_replace( '/\b(released?|release date|date|on)\s*:?\s*/iu', ' ', $t );
		$t = trim( preg_replace( '/\s+/u', ' ', $t ) );
		if ( '' === $t ) {
			return null;
		}
		$mon  = '(?:jan|feb|mar|apr|may|jun|jul|aug|sep|sept|oct|nov|dec)[a-z]*\.?';
		$ord  = '(?:st|nd|rd|th)?';
		// Numeric dates need a four-digit year: "1.24.12" is a version, and
		// a two-digit-year form would happily read it as a date.
		$ymd  = '\d{4}[.\/-]\d{1,2}[.\/-]\d{1,2}';
		$date = '(?:' . $ymd . '|\d{1,2}[.\/-]\d{1,2}[.\/-]\d{4}|\d{1,2}[\/-]' . $mon . '[\/-]\d{2,4}|' . $mon . ' \d{1,2}' . $ord . ',? \d{4}|\d{1,2}' . $ord . ' ' . $mon . ',? \d{4}|' . $mon . ' \d{4})';
		// A pre-release suffix rides with the version ("1.0.0-beta6",
		// "4.0.0-alpha-5"); it must start with a letter so a dashed date
		// after the version is never swallowed.
		$ver  = ( $strict ? '\d+(?:\.\d+)+' : '\d+(?:\.\d+)*' ) . '(?:-[A-Za-z][0-9A-Za-z.\-]*)?';
		$sep  = '\s*[-–—:|,]?\s*';
		$word = '(?:version|ver|v|release)?\.?\s*';
		// A product name may lead a heading ("CMP 4.1.19"); one short word,
		// and only for real headings, since in a text file "Requires
		// WordPress 6.5" must stay prose.
		$lead = $strict ? '' : '(?:[A-Za-z][A-Za-z0-9]{0,11}\s+)?';
		// Version-first is tried before date-first: "2.1.53: 2026-08-13"
		// would otherwise read 2.1.53 as a d.m.yy date. The exception is a
		// heading that opens with a full year-first date ("2026.09.02 -
		// version 2.7.7"), which the version pattern would swallow. A parse
		// whose tail starts with a digit took the wrong split and is
		// discarded.
		$forms = array(
			'/^' . $lead . $word . '(?<v>' . $ver . ')(?:' . $sep . '(?<d>' . $date . '))?' . $sep . '(?<tail>.*)$/iu',
			'/^(?<d>' . $date . ')' . $sep . $lead . $word . '(?<v>' . $ver . ')' . $sep . '(?<tail>.*)$/iu',
		);
		if ( preg_match( '/^' . $ymd . '\b/', $t ) ) {
			$forms = array_reverse( $forms );
		}
		foreach ( $forms as $re ) {
			if ( ! preg_match( $re, $t, $m ) ) {
				continue;
			}
			$tail = trim( $m['tail'] );
			if ( preg_match( '/^\d/', $tail ) ) {
				continue;
			}
			if ( $strict && str_word_count( $tail ) > 2 ) {
				return null;
			}
			return array( 'version' => $m['v'], 'date' => trim( $m['d'] ) );
		}
		return null;
	}

	/**
	 * The changelog a plugin or theme ships in its own folder, as sections.
	 * Tries changelog.txt / changelog.md first, then the changelog section
	 * of readme.txt / readme.md. Read once per request; files over 512KB
	 * are truncated (the newest releases lead in every convention).
	 */
	public static function changelog_sections_from_dir( $dir, $fallback_version = '' ) {
		$dir = rtrim( (string) $dir, '/' );
		if ( ! $dir || ! is_dir( $dir ) ) {
			return array();
		}
		$want  = array( 'changelog.txt', 'changelog.md', 'change_log.txt', 'changes.md', 'changes.txt', 'changelog.html', 'release_log.html', 'readme.txt', 'readme.md' );
		$found = array();
		foreach ( (array) scandir( $dir ) as $entry ) {
			$lower = strtolower( $entry );
			if ( in_array( $lower, $want, true ) && ! isset( $found[ $lower ] ) && is_file( $dir . '/' . $entry ) ) {
				$found[ $lower ] = $dir . '/' . $entry;
			}
		}
		foreach ( $want as $name ) {
			if ( ! isset( $found[ $name ] ) ) {
				continue;
			}
			$text = file_get_contents( $found[ $name ], false, null, 0, 512 * 1024 ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			if ( false === $text || '' === trim( $text ) ) {
				continue;
			}
			$text = str_replace( array( "\r\n", "\r" ), "\n", $text );
			if ( 0 === strpos( $name, 'readme' ) ) {
				// Only the changelog section of a readme; the rest is the
				// listing (description, installation, FAQ). The section
				// ends at the next heading of the same or a higher level:
				// a markdown "# Changelog" owns every "## 1.2.3" under it.
				if ( ! preg_match( '/^[ \t]*(?:(?<eq>==)\s*changelog\s*==|(?<md>#{1,3})\s*changelog\s*#*)[ \t]*$/imu', $text, $hm, PREG_OFFSET_CAPTURE ) ) {
					continue;
				}
				$start = $hm[0][1] + strlen( $hm[0][0] );
				$rest  = substr( $text, $start );
				$end   = ! empty( $hm['md'][0] )
					? '/^[ \t]*#{1,' . strlen( $hm['md'][0] ) . '}[ \t]+\S/mu'
					: '/^[ \t]*==\s*[^=\n]+\s*==[ \t]*$/mu';
				$text  = preg_match( $end, $rest, $em, PREG_OFFSET_CAPTURE ) ? substr( $rest, 0, $em[0][1] ) : $rest;
			}
			$html     = substr( $name, -5 ) === '.html' ? $text : self::changelog_text_to_html( $text );
			$sections = self::changelog_sections_from_html( $html, $fallback_version );
			if ( $sections ) {
				return $sections;
			}
		}
		return array();
	}

	/**
	 * Plain-text / markdown changelog → the HTML shape the section splitter
	 * reads: one h4 per release heading, bullets as lists, other lines as
	 * paragraphs, sub-headings ("Fixed", "Bugfixes") as bold lines.
	 * Everything is escaped; the splitter's kses pass runs after.
	 */
	public static function changelog_text_to_html( $text ) {
		$out    = array();
		$list   = array();
		$para   = array();
		$heads  = 0;
		$flush_list = function () use ( &$out, &$list ) {
			if ( $list ) {
				$out[] = '<ul>' . implode( '', $list ) . '</ul>';
				$list  = array();
			}
		};
		$flush_para = function () use ( &$out, &$para ) {
			if ( $para ) {
				$out[] = '<p>' . implode( ' ', $para ) . '</p>';
				$para  = array();
			}
		};
		$inline = function ( $s ) {
			$s = esc_html( trim( $s ) );
			$s = preg_replace( '/\*\*([^*]+)\*\*|__([^_]+)__/u', '<strong>$1$2</strong>', $s );
			$s = preg_replace( '/`([^`]+)`/u', '<code>$1</code>', $s );
			// Markdown links become their text plus the URL, kses-safe.
			$s = preg_replace( '/\[([^\]]+)\]\((https?:\/\/[^)\s]+)\)/u', '<a href="$2">$1</a>', $s );
			return $s;
		};
		$pending = null; // the last heading, until its first body line
		$emit_head = function ( $head ) use ( &$out ) {
			$out[] = '<h4>' . esc_html( $head['version'] . ( $head['date'] ? ' - ' . $head['date'] : '' ) ) . '</h4>';
		};
		foreach ( explode( "\n", (string) $text ) as $line ) {
			$raw = rtrim( $line );
			$l   = trim( $raw );
			if ( '' === $l ) {
				$flush_list();
				$flush_para();
				continue;
			}
			// A date on its own line right under the heading ("Release
			// Date: October 14th, 2022", "* Released: May 20, 2026") is
			// the release's date, not an entry.
			if ( $pending ) {
				$head = $pending;
				$pending = null;
				if ( ! $head['date'] && preg_match( '/^[-*+•]?\s*(?:release date|released|date)\s*:?\s*(.+?)\s*$/iu', $l, $dm ) && ( $dh = self::release_heading( '0.0 ' . $dm[1] ) ) && $dh['date'] ) {
					$head['date'] = $dh['date'];
					$emit_head( $head );
					continue;
				}
				$emit_head( $head );
			}
			if ( preg_match( '/^[-=_*]{3,}$/', $l ) ) {
				continue; // rules and underlines
			}
			$bullet = preg_match( '/^[-*+•]\s+(.*)$/u', $l, $bm ) ? $bm[1] : null;
			$body   = null === $bullet ? $l : $bullet;
			$head   = self::release_heading( $body, true );
			// A bullet is an entry unless the whole line is a bare release
			// heading (some files bullet their versions).
			if ( $head && ( null === $bullet || $head['version'] === preg_replace( '/^v/i', '', $body ) ) ) {
				$flush_list();
				$flush_para();
				if ( ++$heads > 40 ) {
					break;
				}
				$pending = $head;
				continue;
			}
			if ( null !== $bullet ) {
				$flush_para();
				$list[] = '<li>' . $inline( $bullet ) . '</li>';
				continue;
			}
			// Markdown / readme sub-headings inside a release.
			if ( preg_match( '/^(?:#{1,6}\s+|=+\s*)(.+?)\s*=*$/u', $l, $hm ) && strlen( $hm[1] ) < 60 ) {
				$flush_list();
				$flush_para();
				$out[] = '<p><strong>' . esc_html( trim( $hm[1], " =*" ) ) . '</strong></p>';
				continue;
			}
			// A continuation line of the last bullet (indented) rides along.
			if ( $list && preg_match( '/^\s{2,}/', $raw ) ) {
				$last = array_pop( $list );
				$list[] = substr( $last, 0, -5 ) . ' ' . $inline( $l ) . '</li>';
				continue;
			}
			$flush_list();
			$para[] = $inline( $l );
		}
		if ( $pending ) {
			$emit_head( $pending );
		}
		$flush_list();
		$flush_para();
		return implode( '', $out );
	}

	/**
	 * Vendor changelog HTML → [ { version, html } ], reduced to text markup.
	 * Splits on the wp.org readme convention (one h4 per version); a body
	 * with no headings becomes one section named for the offered version.
	 */
	public static function changelog_sections_from_html( $html, $fallback_version = '' ) {
		$html = trim( (string) $html );
		if ( '' === $html ) {
			return array();
		}
		// A vendor that pastes its changelog.txt into the section as text
		// with <br> line breaks has no headings to split on; read it as the
		// text file it is when that finds releases.
		if ( ! preg_match( '/<h[2-5]\b/i', $html ) && preg_match( '/<br\s*\/?>|<\/p>/i', $html ) ) {
			$text = preg_replace( '/<br\s*\/?>|<\/p>|<\/li>|<\/div>/i', "\n", $html );
			$text = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES );
			$text_html = self::changelog_text_to_html( $text );
			if ( false !== strpos( $text_html, '<h4>' ) ) {
				$html = $text_html;
			}
		}
		$allowed = array(
			'h3'     => array(),
			'h4'     => array(),
			'h5'     => array(),
			'p'      => array(),
			'ul'     => array(),
			'ol'     => array(),
			'li'     => array(),
			'strong' => array(),
			'b'      => array(),
			'em'     => array(),
			'i'      => array(),
			'code'   => array(),
			'br'     => array(),
			'a'      => array( 'href' => true ),
		);
		// kses drops the tags but keeps their text, so script and style
		// bodies go first, whole.
		$html = preg_replace( '#<(script|style)\b[^>]*>.*?</\1>#is', '', $html );
		$html = wp_kses( $html, $allowed );
		// Vendor links leave the app in a new tab; kses has already checked
		// the protocol.
		$html = preg_replace( '/<a href=/i', '<a target="_blank" rel="noopener" href=', $html );
		// Readmes use h4 ("= 1.2.3 =") or h3 (markdown "###") for versions
		// AND for the sub-headings under them ("Bugfixes", "Enhancements"),
		// so only a heading that reads as a version opens a release; the
		// rest stay in the body as headings.
		$out   = array();
		$cur   = null;
		$parts = preg_split( '/(?=<h[34]>)/i', $html, -1, PREG_SPLIT_NO_EMPTY );
		foreach ( $parts as $part ) {
			$part = trim( $part );
			if ( '' === $part ) {
				continue;
			}
			$heading = '';
			if ( preg_match( '/^<h([34])>(.*?)<\/h\1>(.*)$/is', $part, $m ) ) {
				$heading = trim( html_entity_decode( wp_strip_all_tags( $m[2] ), ENT_QUOTES ) );
				$m[2]    = $m[3];
			}
			// The version becomes the chip, a date beside it the chip's
			// sub-line, and anything else in the heading is dropped so
			// every vendor's rail reads the same way.
			$head = $heading ? self::release_heading( $heading ) : null;
			$ver  = $head ? $head['version'] : '';
			$date = $head ? $head['date'] : '';
			if ( $ver ) {
				if ( $cur && '' !== trim( wp_strip_all_tags( $cur['html'] ) ) ) {
					$out[] = $cur;
				}
				if ( count( $out ) >= 40 ) {
					$cur = null;
					break;
				}
				$cur = array( 'version' => $ver, 'date' => $date, 'html' => trim( $m[2] ) );
				continue;
			}
			if ( ! $cur ) {
				$cur = array( 'version' => '', 'date' => '', 'html' => '' );
			}
			$cur['html'] .= $part;
		}
		if ( $cur && '' !== trim( wp_strip_all_tags( $cur['html'] ) ) ) {
			$out[] = $cur;
		}
		// A heading-less lead-in (a file title, "IMPORTANT" boilerplate,
		// links to a Pro changelog) only counts when it is the whole
		// changelog; beside real releases it is dropped so the rail is
		// versions only.
		if ( count( $out ) > 1 && '' === $out[0]['version'] ) {
			array_shift( $out );
		}
		foreach ( $out as $i => $sec ) {
			if ( '' === $sec['version'] ) {
				$out[ $i ]['version'] = $i ? __( 'Notes', 'minn-admin' ) : ( $fallback_version ? $fallback_version : __( 'Changes', 'minn-admin' ) );
			}
		}
		return array_values( $out );
	}

	/**
	 * Slim plugin card for the Add-plugin catalog hover tip.
	 *
	 * Reads wordpress.org via plugins_api (plugin_information). Cached 12h per
	 * slug so opening the catalog and hovering many chips stays snappy.
	 */
	public static function plugin_info( WP_REST_Request $request ) {
		$slug = sanitize_title( (string) $request['slug'] );
		if ( ! $slug ) {
			return new WP_Error( 'no_slug', __( 'Plugin slug is required.', 'minn-admin' ), array( 'status' => 400 ) );
		}

		// Non-wp.org catalog entries (GitHub-only) answer from a small local map
		// so the tip never 404s on Disembark et al.
		$local = self::catalog_external_info( $slug );
		if ( $local ) {
			return rest_ensure_response( $local );
		}

		$cache_key = 'minn_pi_info_' . md5( $slug );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return rest_ensure_response( $cached );
		}

		require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		$res = plugins_api(
			'plugin_information',
			array(
				'slug'   => $slug,
				'fields' => array(
					'short_description' => true,
					'icons'             => true,
					'active_installs'   => true,
					'sections'          => false,
					'description'       => false,
					'reviews'           => false,
					'downloaded'        => false,
					'rating'            => true,
					'ratings'           => false,
					'last_updated'      => false,
					'added'             => false,
					'tags'              => false,
					'homepage'          => false,
					'donate_link'       => false,
					'contributors'      => false,
				),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$p     = (array) $res;
		$icons = isset( $p['icons'] ) ? (array) $p['icons'] : array();
		// author is HTML like <a href="…">Name</a> — strip to plain text.
		$author = isset( $p['author'] ) ? wp_strip_all_tags( (string) $p['author'] ) : '';
		$author = html_entity_decode( $author, ENT_QUOTES );
		$payload = array(
			'slug'        => $slug,
			'name'        => html_entity_decode( wp_strip_all_tags( isset( $p['name'] ) ? $p['name'] : $slug ), ENT_QUOTES ),
			'author'      => $author,
			'description' => html_entity_decode( wp_strip_all_tags( isset( $p['short_description'] ) ? $p['short_description'] : '' ), ENT_QUOTES ),
			'installs'    => isset( $p['active_installs'] ) ? (int) $p['active_installs'] : 0,
			'version'     => isset( $p['version'] ) ? (string) $p['version'] : '',
			'rating'      => isset( $p['rating'] ) ? (int) $p['rating'] : 0,
			'icon'        => isset( $icons['2x'] ) ? $icons['2x'] : ( isset( $icons['1x'] ) ? $icons['1x'] : ( isset( $icons['default'] ) ? $icons['default'] : '' ) ),
			'source'      => 'wporg',
		);
		set_transient( $cache_key, $payload, 12 * HOUR_IN_SECONDS );
		return rest_ensure_response( $payload );
	}

	/**
	 * Static tip payload for catalog plugins that are not on wordpress.org.
	 *
	 * @param string $slug Plugin directory slug.
	 * @return array|null
	 */
	private static function catalog_external_info( $slug ) {
		$map = array(
			'breakdance' => array(
				'slug'        => 'breakdance',
				'name'        => 'Breakdance Pro',
				'author'      => 'Breakdance',
				'description' => __( 'Build pages visually while Minn protects Breakdance-owned content and links straight to its builder. Download the plugin .zip from Breakdance.', 'minn-admin' ),
				'installs'    => 0,
				'version'     => '',
				'rating'      => 0,
				'icon'        => '',
				'source'      => 'upload',
				'homepage'    => 'https://breakdance.com/',
			),
			'gravityforms' => array(
				'slug'        => 'gravityforms',
				'name'        => 'Gravity Forms',
				'author'      => 'Gravity Forms',
				'description' => __( 'Build forms and manage their entries, notifications, feeds, and daily settings in Minn. Download the plugin .zip from your Gravity account.', 'minn-admin' ),
				'installs'    => 0,
				'version'     => '',
				'rating'      => 0,
				'icon'        => '',
				'source'      => 'upload',
				'homepage'    => 'https://www.gravityforms.com/pricing/',
			),
			'gravitysmtp' => array(
				'slug'        => 'gravitysmtp',
				'name'        => 'Gravity SMTP',
				'author'      => 'Gravity Forms',
				'description' => __( 'Send and track WordPress email through the full Email surface in Minn. Download the plugin .zip from a qualifying Gravity account.', 'minn-admin' ),
				'installs'    => 0,
				'version'     => '',
				'rating'      => 0,
				'icon'        => '',
				'source'      => 'upload',
				'homepage'    => 'https://www.gravityforms.com/gravity-smtp/',
			),
			'perfmatters' => array(
				'slug'        => 'perfmatters',
				'name'        => 'Perfmatters',
				'author'      => 'Perfmatters',
				'description' => __( 'Manage the Perfmatters settings estate from Minn\'s Performance surface. Download the paid plugin .zip from Perfmatters.', 'minn-admin' ),
				'installs'    => 0,
				'version'     => '',
				'rating'      => 0,
				'icon'        => '',
				'source'      => 'upload',
				'homepage'    => 'https://perfmatters.io/pricing/',
			),
			'advanced-custom-fields-pro' => array(
				'slug'        => 'advanced-custom-fields-pro',
				'name'        => 'ACF PRO',
				'author'      => 'WP Engine',
				'description' => __( 'Bring ACF PRO repeaters, flexible content, galleries, options pages, blocks, and field groups into Minn. Download the plugin .zip from ACF.', 'minn-admin' ),
				'installs'    => 0,
				'version'     => '',
				'rating'      => 0,
				'icon'        => '',
				'source'      => 'upload',
				'homepage'    => 'https://www.advancedcustomfields.com/pro/',
			),
			'elementor-pro' => array(
				'slug'        => 'elementor-pro',
				'name'        => 'Elementor Pro',
				'author'      => 'Elementor',
				'description' => __( 'Manage Elementor form submissions in Minn while keeping Elementor-owned page content protected. Download the plugin .zip from Elementor.', 'minn-admin' ),
				'installs'    => 0,
				'version'     => '',
				'rating'      => 0,
				'icon'        => '',
				'source'      => 'upload',
				'homepage'    => 'https://elementor.com/pro/',
			),
			'wpforms' => array(
				'slug'        => 'wpforms',
				'name'        => 'WPForms Pro',
				'author'      => 'WPForms',
				'description' => __( 'Manage WPForms Pro entries, read and starred state, spam, trash, search, and form filters in Minn. Download the plugin .zip from WPForms.', 'minn-admin' ),
				'installs'    => 0,
				'version'     => '',
				'rating'      => 0,
				'icon'        => '',
				'source'      => 'upload',
				'homepage'    => 'https://wpforms.com/pricing/',
			),
			'wp-rocket' => array(
				'slug'        => 'wp-rocket',
				'name'        => 'WP Rocket',
				'author'      => 'WP Media',
				'description' => __( 'Clear WP Rocket caches from Minn and monitor its license alongside other paid components. Download the plugin .zip from WP Rocket.', 'minn-admin' ),
				'installs'    => 0,
				'version'     => '',
				'rating'      => 0,
				'icon'        => '',
				'source'      => 'upload',
				'homepage'    => 'https://wp-rocket.me/pricing/',
			),
			'analyticswp' => array(
				'slug'        => 'analyticswp',
				'name'        => 'AnalyticsWP',
				'author'      => 'AnalyticsWP',
				'description' => __( 'Feed AnalyticsWP traffic and drill-down data into Minn\'s Overview. Download the paid plugin .zip from AnalyticsWP.', 'minn-admin' ),
				'installs'    => 0,
				'version'     => '',
				'rating'      => 0,
				'icon'        => '',
				'source'      => 'upload',
				'homepage'    => 'https://analyticswp.com/',
			),
			'woocommerce-subscriptions' => array(
				'slug'        => 'woocommerce-subscriptions',
				'name'        => 'WooCommerce Subscriptions',
				'author'      => 'WooCommerce',
				'description' => __( 'Sell recurring products and services with WooCommerce. This paid extension is installed by uploading the .zip downloaded from WooCommerce.com.', 'minn-admin' ),
				'installs'    => 0,
				'version'     => '',
				'rating'      => 0,
				'icon'        => '',
				'source'      => 'upload',
				'homepage'    => 'https://woocommerce.com/products/woocommerce-subscriptions/',
			),
			'woocommerce-memberships' => array(
				'slug'        => 'woocommerce-memberships',
				'name'        => 'WooCommerce Memberships',
				'author'      => 'SkyVerge',
				'description' => __( 'Sell memberships that unlock restricted content, products and discounts. This paid extension is installed by uploading the .zip downloaded from WooCommerce.com.', 'minn-admin' ),
				'installs'    => 0,
				'version'     => '',
				'rating'      => 0,
				'icon'        => '',
				'source'      => 'upload',
				'homepage'    => 'https://woocommerce.com/products/woocommerce-memberships/',
			),
			'disembark' => array(
				'slug'        => 'disembark',
				'name'        => 'Disembark',
				'author'      => 'Disembark Host',
				'description' => __( 'Generate a full WordPress backup (files + database) and pull it off-site with the Disembark CLI or disembark.host.', 'minn-admin' ),
				'installs'    => 0,
				'version'     => '',
				'rating'      => 0,
				'icon'        => '',
				'source'      => 'github',
				'homepage'    => 'https://disembark.host/',
			),
		);
		return isset( $map[ $slug ] ) ? $map[ $slug ] : null;
	}

	/**
	 * Install a plugin from an uploaded zip.
	 */
	public static function upload_plugin( WP_REST_Request $request ) {
		$files = $request->get_file_params();
		if ( empty( $files['file'] ) || empty( $files['file']['tmp_name'] ) ) {
			return new WP_Error( 'no_file', __( 'No file uploaded.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		if ( ! preg_match( '/\.zip$/i', $files['file']['name'] ) ) {
			return new WP_Error( 'not_zip', __( 'Plugin uploads must be .zip files.', 'minn-admin' ), array( 'status' => 400 ) );
		}

		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';

		$package = wp_tempnam( $files['file']['name'] );
		if ( ! $package || ! move_uploaded_file( $files['file']['tmp_name'], $package ) ) {
			return new WP_Error( 'move_failed', __( 'Could not store the upload.', 'minn-admin' ), array( 'status' => 500 ) );
		}

		if ( empty( $request['overwrite'] ) ) {
			$offer = self::upload_existing_offer( $package, 'plugin' );
			if ( $offer ) {
				@unlink( $package ); // phpcs:ignore
				return $offer;
			}
		}

		$skin     = new WP_Ajax_Upgrader_Skin();
		$upgrader = new Plugin_Upgrader( $skin );
		$result   = $upgrader->install( $package, array( 'overwrite_package' => ! empty( $request['overwrite'] ) ) );
		@unlink( $package ); // phpcs:ignore

		if ( ! $result || is_wp_error( $result ) ) {
			$offer = self::upload_overwrite_offer( $upgrader, $result, 'plugin' );
			if ( $offer ) {
				return $offer;
			}
			$errors = $skin->get_error_messages();
			return new WP_Error( 'install_failed', $errors ? implode( ' ', (array) $errors ) : __( 'Install failed.', 'minn-admin' ), array( 'status' => 500 ) );
		}

		return rest_ensure_response(
			array(
				'installed' => true,
				'plugin'    => $upgrader->plugin_info(),
			)
		);
	}

	/**
	 * When an uploaded zip's install fails because its folder already exists,
	 * answer 409 with what is installed versus what was uploaded, so the
	 * client can offer wp-admin's "replace current with uploaded" flow. Any
	 * other failure returns null and the caller's generic error stands.
	 *
	 * @param WP_Upgrader $upgrader The upgrader that just failed.
	 * @param mixed       $result   Its install() return value.
	 * @param string      $kind     'plugin' or 'theme'.
	 * @return WP_Error|null
	 */
	private static function upload_existing_offer( $package, $kind ) {
		$new = self::upload_zip_identity( $package, $kind );
		if ( ! $new || empty( $new['folder'] ) ) {
			return null;
		}
		$folder = $new['folder'];
		if ( 'plugin' === $kind ) {
			if ( ! is_dir( WP_PLUGIN_DIR . '/' . $folder ) && ! is_file( WP_PLUGIN_DIR . '/' . $folder . '.php' ) ) {
				return null;
			}
		} elseif ( ! is_dir( get_theme_root() . '/' . $folder ) ) {
			return null;
		}
		return self::upload_overwrite_error( $kind, $folder, $new );
	}

	private static function upload_zip_identity( $package, $kind ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return null;
		}
		$za = new ZipArchive();
		if ( true !== $za->open( $package ) ) {
			return null;
		}
		$top   = array();
		$names = array();
		for ( $i = 0, $n = $za->numFiles; $i < $n; $i++ ) {
			$name = str_replace( '\\', '/', (string) $za->getNameIndex( $i ) );
			if ( '' === $name || 0 === strpos( $name, '__MACOSX/' ) ) {
				continue;
			}
			$names[] = $name;
			$first   = strtok( $name, '/' );
			if ( $first ) {
				$top[ $first ] = true;
			}
		}
		$tops   = array_keys( $top );
		$folder = ( 1 === count( $tops ) && false === strpos( $tops[0], '.' ) ) ? $tops[0] : '';
		$prefix = $folder ? $folder . '/' : '';
		$buf    = '';
		foreach ( $names as $name ) {
			if ( $prefix && 0 !== strpos( $name, $prefix ) ) {
				continue;
			}
			$rel = $prefix ? substr( $name, strlen( $prefix ) ) : $name;
			if ( false !== strpos( $rel, '/' ) ) {
				continue;
			}
			if ( 'plugin' === $kind && preg_match( '/\.php$/i', $rel ) ) {
				$candidate = $za->getFromName( $name );
				if ( is_string( $candidate ) && preg_match( '/^[ \t\/*#@]*Plugin Name:/mi', $candidate ) ) {
					$buf = $candidate;
					break;
				}
			}
			if ( 'theme' === $kind && 0 === strcasecmp( $rel, 'style.css' ) ) {
				$candidate = $za->getFromName( $name );
				if ( is_string( $candidate ) ) {
					$buf = $candidate;
					break;
				}
			}
		}
		$za->close();
		if ( '' === $buf && '' === $folder ) {
			return null;
		}
		$tmp = wp_tempnam( 'plugin' === $kind ? 'plugin.php' : 'style.css' );
		if ( ! $tmp || false === file_put_contents( $tmp, $buf ) ) {
			return $folder ? array( 'folder' => $folder, 'Name' => $folder, 'Version' => '' ) : null;
		}
		if ( 'plugin' === $kind ) {
			$data = get_plugin_data( $tmp, false, false );
		} else {
			$data = get_file_data( $tmp, array( 'Name' => 'Theme Name', 'Version' => 'Version' ) );
		}
		@unlink( $tmp ); // phpcs:ignore
		if ( '' === $folder ) {
			$folder = ! empty( $data['Name'] ) ? sanitize_title( $data['Name'] ) : '';
		}
		if ( '' === $folder ) {
			return null;
		}
		return array(
			'folder'  => $folder,
			'Name'    => (string) ( $data['Name'] ?? $folder ),
			'Version' => (string) ( $data['Version'] ?? '' ),
		);
	}

	private static function upload_overwrite_error( $kind, $folder, $new ) {
		$current_name    = '';
		$current_version = '';
		if ( 'plugin' === $kind ) {
			foreach ( get_plugins() as $file => $data ) {
				if ( 0 === strpos( $file, $folder . '/' ) || $file === $folder . '.php' ) {
					$current_name    = (string) $data['Name'];
					$current_version = (string) $data['Version'];
					break;
				}
			}
		} else {
			$theme = wp_get_theme( $folder );
			if ( $theme->exists() ) {
				$current_name    = (string) $theme->get( 'Name' );
				$current_version = (string) $theme->get( 'Version' );
			}
		}
		return new WP_Error(
			'folder_exists',
			/* translators: %s: the installed plugin or theme's name. */
			sprintf( __( '%s is already installed.', 'minn-admin' ), $current_name ? $current_name : $folder ),
			array(
				'status'          => 409,
				'name'            => $current_name ? $current_name : (string) ( $new['Name'] ?? $folder ),
				'current_version' => $current_version,
				'new_version'     => (string) ( $new['Version'] ?? '' ),
			)
		);
	}

	private static function upload_overwrite_offer( $upgrader, $result, $kind ) {
		$err = is_wp_error( $result ) ? $result : ( isset( $upgrader->result ) && is_wp_error( $upgrader->result ) ? $upgrader->result : null );
		if ( ( ! $err || 'folder_exists' !== $err->get_error_code() ) && isset( $upgrader->skin ) && method_exists( $upgrader->skin, 'get_errors' ) ) {
			$skin_err = $upgrader->skin->get_errors();
			if ( is_wp_error( $skin_err ) && $skin_err->has_errors() && 'folder_exists' === $skin_err->get_error_code() ) {
				$err = $skin_err;
			}
		}
		if ( ! $err || 'folder_exists' !== $err->get_error_code() ) {
			return null;
		}
		$folder = basename( untrailingslashit( (string) $err->get_error_data( 'folder_exists' ) ) );
		$new    = 'plugin' === $kind
			? (array) ( $upgrader->new_plugin_data ?? array() )
			: (array) ( $upgrader->new_theme_data ?? array() );
		return self::upload_overwrite_error( $kind, $folder, $new );
	}

	/**
	 * Install a plugin from a remote zip URL or a GitHub release.
	 *
	 * Body: { url: "https://…/plugin.zip" } OR
	 *       { github: "Owner/repo", asset?: "name.zip" }
	 *
	 * Hosts are allowlisted (GitHub release downloads + wp.org packages) so a
	 * compromised client cannot point the server at arbitrary URLs.
	 */
	public static function install_plugin_from_url( WP_REST_Request $request ) {
		$url    = trim( (string) $request['url'] );
		$github = trim( (string) $request['github'] );
		$asset  = trim( (string) $request['asset'] );

		if ( $github ) {
			$resolved = self::github_release_zip_url( $github, $asset );
			if ( is_wp_error( $resolved ) ) {
				return $resolved;
			}
			$url = $resolved;
		}

		if ( ! $url ) {
			return new WP_Error( 'no_source', __( 'Provide a zip URL or a github owner/repo.', 'minn-admin' ), array( 'status' => 400 ) );
		}

		$allowed = self::plugin_install_url_allowed( $url );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';

		// Plugin_Upgrader::install accepts a remote package URL and downloads
		// it through download_url() (follows redirects to objects.githubusercontent.com).
		$skin     = new WP_Ajax_Upgrader_Skin();
		$upgrader = new Plugin_Upgrader( $skin );
		$result   = $upgrader->install( $url );

		if ( ! $result || is_wp_error( $result ) ) {
			$errors = $skin->get_error_messages();
			return new WP_Error( 'install_failed', $errors ? implode( ' ', (array) $errors ) : __( 'Install failed.', 'minn-admin' ), array( 'status' => 500 ) );
		}

		return rest_ensure_response(
			array(
				'installed' => true,
				'plugin'    => $upgrader->plugin_info(),
				'url'       => $url,
			)
		);
	}

	/**
	 * Resolve the latest GitHub release zip for owner/repo.
	 *
	 * @param string $repo  "Owner/repo".
	 * @param string $asset Preferred asset filename (optional).
	 * @return string|WP_Error Download URL.
	 */
	private static function github_release_zip_url( $repo, $asset = '' ) {
		if ( ! preg_match( '#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo ) ) {
			return new WP_Error( 'bad_github', __( 'Invalid GitHub repository.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		$api = 'https://api.github.com/repos/' . $repo . '/releases/latest';
		$res = wp_remote_get(
			$api,
			array(
				'timeout' => 15,
				'headers' => array(
					'Accept'     => 'application/vnd.github+json',
					'User-Agent' => 'Minn-Admin/' . ( defined( 'MINN_ADMIN_VERSION' ) ? MINN_ADMIN_VERSION : '1' ),
				),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$body = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( 200 !== $code || ! is_array( $body ) ) {
			return new WP_Error( 'github_api', __( 'Could not read the latest GitHub release.', 'minn-admin' ), array( 'status' => 502 ) );
		}
		$assets = isset( $body['assets'] ) && is_array( $body['assets'] ) ? $body['assets'] : array();
		$pick   = null;
		if ( $asset ) {
			foreach ( $assets as $a ) {
				if ( isset( $a['name'] ) && $a['name'] === $asset && ! empty( $a['browser_download_url'] ) ) {
					$pick = $a['browser_download_url'];
					break;
				}
			}
		}
		if ( ! $pick ) {
			foreach ( $assets as $a ) {
				if ( ! empty( $a['browser_download_url'] ) && preg_match( '/\.zip$/i', (string) ( $a['name'] ?? '' ) ) ) {
					$pick = $a['browser_download_url'];
					break;
				}
			}
		}
		if ( ! $pick ) {
			return new WP_Error( 'github_no_zip', __( 'That release has no zip asset.', 'minn-admin' ), array( 'status' => 404 ) );
		}
		return $pick;
	}

	/**
	 * Allowlist remote install hosts.
	 *
	 * @param string $url Candidate package URL.
	 * @return true|WP_Error
	 */
	private static function plugin_install_url_allowed( $url ) {
		$parts = wp_parse_url( $url );
		if ( empty( $parts['scheme'] ) || 'https' !== strtolower( $parts['scheme'] ) ) {
			return new WP_Error( 'bad_url', __( 'Install URL must be HTTPS.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		$host = isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '';
		$ok   = array(
			'github.com',
			'www.github.com',
			'objects.githubusercontent.com',
			'release-assets.githubusercontent.com',
			'downloads.wordpress.org',
			'downloads.w.org',
		);
		if ( ! in_array( $host, $ok, true ) ) {
			return new WP_Error( 'host_not_allowed', __( 'That download host is not allowed.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		// GitHub release assets: /…/releases/download/…/*.zip
		// wp.org packages: /plugin/*.zip
		$path = isset( $parts['path'] ) ? $parts['path'] : '';
		if ( ! preg_match( '/\.zip$/i', $path ) ) {
			return new WP_Error( 'not_zip', __( 'Install URL must point at a .zip file.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		return true;
	}

	/**
	 * Plugin_Upgrader hooks upgrader_process_complete → wp_clean_plugins_cache,
	 * which deletes the entire update_plugins transient. Without restoration,
	 * updating Jetpack wipes every other pending offer until the next full
	 * wp_update_plugins() (notifications + Extensions badges all go blank).
	 *
	 * Snapshot response[] before the upgrade; put back every file that was
	 * not successfully updated. Prefer any post-upgrade responses if present.
	 *
	 * @param array $pending_before file => update object, from before upgrade.
	 * @param array $updated_files  Plugin files that upgraded successfully.
	 */
	public static function restore_plugin_update_offers( array $pending_before, array $updated_files ) {
		foreach ( $updated_files as $f ) {
			unset( $pending_before[ $f ] );
		}
		if ( ! $pending_before && ! $updated_files ) {
			return;
		}
		$current = get_site_transient( 'update_plugins' );
		if ( ! is_object( $current ) ) {
			$current = (object) array(
				'last_checked' => time(),
				'checked'      => array(),
				'response'     => array(),
				'no_update'    => array(),
			);
		}
		$response = ( isset( $current->response ) && is_array( $current->response ) )
			? $current->response
			: array();
		// Re-seed offers the clean wiped; keep fresher entries if any exist.
		foreach ( $pending_before as $file => $data ) {
			if ( ! isset( $response[ $file ] ) ) {
				$response[ $file ] = $data;
			}
		}
		foreach ( $updated_files as $f ) {
			unset( $response[ $f ] );
		}
		$current->response     = $response;
		$current->last_checked = time();
		set_site_transient( 'update_plugins', $current );
	}

	/**
	 * Update one plugin by its plugin file (e.g. "akismet/akismet.php").
	 */
	public static function update_single_plugin( WP_REST_Request $request ) {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/update.php';

		$file = sanitize_text_field( $request['plugin'] );
		// Normalize: list rows use "dir/file", the update map uses ".php".
		if ( $file && ! str_ends_with( $file, '.php' ) ) {
			$file .= '.php';
		}

		// Only re-hit the update API when this file is not already known
		// pending. Calling wp_update_plugins() on every single-plugin click
		// races when two updates fire close together (network + transient
		// rewrite) and is the slow half of "Failed to fetch" after a second
		// concurrent upgrade recycled the worker.
		// An offer counts only while it is newer than the installed plugin: the
		// transient keeps one until its next refresh, so after a plugin is
		// replaced or deleted outside the upgrader it can offer an older
		// release or a plugin that is gone, and the upgrader compares nothing.
		if ( ! isset( self::real_plugin_updates()[ $file ] ) ) {
			wp_update_plugins();
		}
		if ( ! isset( self::real_plugin_updates()[ $file ] ) ) {
			return new WP_Error( 'no_update', __( 'No update available for that plugin.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		$updates = get_site_transient( 'update_plugins' );

		// Snapshot every pending offer — bulk_upgrade wipes the transient.
		$pending_before = is_array( $updates->response ) ? $updates->response : array();

		$was_active  = is_plugin_active( $file );
		$was_network = is_plugin_active_for_network( $file );

		$skin     = new WP_Ajax_Upgrader_Skin();
		$upgrader = new Plugin_Upgrader( $skin );
		// bulk_upgrade (like core's own AJAX single-plugin update) — upgrade()
		// deactivates an active plugin and leaves reactivation to the caller,
		// which is how updating an active plugin here used to strand it inactive.
		$results = $upgrader->bulk_upgrade( array( $file ) );
		$result  = is_array( $results ) && isset( $results[ $file ] ) ? $results[ $file ] : false;

		if ( ! $result || is_wp_error( $result ) ) {
			// Even on failure the upgrader may have cleaned the cache — put offers back.
			self::restore_plugin_update_offers( $pending_before, array() );
			$errors = $skin->get_error_messages();
			return new WP_Error( 'update_failed', $errors ? implode( ' ', (array) $errors ) : __( 'Update failed.', 'minn-admin' ), array( 'status' => 500 ) );
		}

		// Safety net: whatever the upgrade path did, an active plugin stays
		// active, for whoever may switch it on. A role that may update plugins
		// but not activate them would have the new file loaded and the
		// active_plugins write refused by the write fence, whose 403 then hid
		// that the update itself landed; it gets the plugin back inactive and
		// is told so.
		$can_activate     = $was_network ? current_user_can( 'manage_network_plugins' ) : current_user_can( 'activate_plugin', $file );
		$reactivate_error = null;
		if ( $was_active && ! is_plugin_active( $file ) && $can_activate ) {
			$activated = activate_plugin( $file, '', $was_network, true );
			if ( ! is_plugin_active( $file ) ) {
				$reactivate_error = is_wp_error( $activated ) ? wp_strip_all_tags( $activated->get_error_message() ) : '';
			}
		}

		// Put every other pending offer back (Jetpack update must not clear
		// the rest of the notification panel).
		self::restore_plugin_update_offers( $pending_before, array( $file ) );

		$plugins = get_plugins();
		return rest_ensure_response(
			array(
				'updated'             => true,
				'version'             => isset( $plugins[ $file ]['Version'] ) ? $plugins[ $file ]['Version'] : '',
				// The update switched it off and this caller may not switch it
				// back on.
				'switched_off'        => $was_active && ! is_plugin_active( $file ) && ! $can_activate,
				// It was switched back on and WordPress refused (a missing
				// dependency, a main file the new version renamed), with
				// WordPress's reason when it gave one.
				'reactivation_failed' => null !== $reactivate_error,
				'reactivate_error'    => (string) $reactivate_error,
			)
		);
	}

	/**
	 * Core version + whether an update is on offer. wp_version_check() is
	 * self-throttling, so calling it here just keeps the offer fresh.
	 */
	public static function core_status() {
		require_once ABSPATH . 'wp-admin/includes/update.php';
		wp_version_check();
		$offers = get_core_updates();
		$offer  = is_array( $offers ) && $offers && 'upgrade' === $offers[0]->response ? $offers[0] : null;
		// The loaded $GLOBALS['wp_version'] can be stale right after an update —
		// read the file that ships with the current core instead.
		include ABSPATH . WPINC . '/version.php';
		// True when files updated but a DB migration hasn't run — the update
		// request's connection dropped before its loopback. On multisite the
		// walk covers every subsite, and core's own wpmu_upgrade_site stamp
		// (network/upgrade.php line-for-line) says whether it finished.
		$db_stale = (int) get_option( 'db_version' ) < (int) $wp_db_version;
		if ( ! $db_stale && self::can_upgrade_network()
			&& (int) get_site_option( 'wpmu_upgrade_site' ) !== (int) $wp_db_version ) {
			$db_stale = true;
		}
		return rest_ensure_response(
			array(
				'version' => $wp_version,
				'dbUpgrade' => $db_stale,
				'update'  => $offer ? array(
					'version' => $offer->current,
					'locale'  => $offer->locale,
				) : null,
			)
		);
	}

	/**
	 * Run the offered core update — the same Core_Upgrader path as
	 * wp-admin/update-core.php, including its automatic rollback protections.
	 */
	public static function core_update() {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/update.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';

		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 300 ); // the package download + copy can be slow
		}

		wp_version_check();
		$offers = get_core_updates();
		$offer  = is_array( $offers ) && $offers && 'upgrade' === $offers[0]->response ? $offers[0] : null;
		if ( ! $offer ) {
			return new WP_Error( 'no_update', __( 'WordPress is already up to date.', 'minn-admin' ), array( 'status' => 400 ) );
		}

		$skin     = new WP_Ajax_Upgrader_Skin();
		$upgrader = new Core_Upgrader( $skin );
		$result   = $upgrader->upgrade( $offer );

		if ( is_wp_error( $result ) ) {
			return new WP_Error( 'update_failed', $result->get_error_message() ?: __( 'Core update failed.', 'minn-admin' ), array( 'status' => 500 ) );
		}

		// Run any database migration with the NEW code — the standard
		// upgrade.php step, hit over loopback (what wp-admin does after its
		// post-update redirect). Multisite walks EVERY subsite: their
		// migrations otherwise wait for someone to open each wp-admin, which
		// a Minn-only site never does.
		if ( is_multisite() ) {
			self::run_network_upgrade();
		} else {
			wp_remote_get( admin_url( 'upgrade.php?step=1' ), array( 'timeout' => 60, 'sslverify' => false ) );
		}

		include ABSPATH . WPINC . '/version.php';
		return rest_ensure_response(
			array(
				'updated' => true,
				'version' => $wp_version,
			)
		);
	}

	/**
	 * Whether the current user may run the network's database upgrade:
	 * core's upgrade_network, asked on the main site, which is where core
	 * asks it (network/admin.php moves every request there before
	 * network/upgrade.php checks). upgrade_network maps to itself, so a
	 * role plugin can put it in a subsite's role, where it never counts.
	 *
	 * @return bool
	 */
	public static function can_upgrade_network() {
		if ( ! is_multisite() ) {
			return false;
		}
		return function_exists( 'minn_admin_network_user_can' )
			? minn_admin_network_user_can( 'upgrade_network' )
			: Minn_Admin::network_owner();
	}

	/**
	 * Multisite: run every subsite's database migration — the
	 * network/upgrade.php loop (per-site upgrade.php?step=upgrade_db over
	 * loopback, DESC id order, wpmu_upgrade_site stamped, the same two
	 * actions fired). Serves both the post-update path above and the
	 * healing route the client polls when an update's connection dropped.
	 *
	 * @return int|WP_Error Sites walked, or an error on large networks.
	 */
	private static function run_network_upgrade() {
		global $wp_db_version;
		if ( wp_is_large_network() ) {
			return new WP_Error(
				'large_network',
				__( 'This network is too large to upgrade from here. Run Network Admin → Upgrade Network instead.', 'minn-admin' ),
				array( 'status' => 400 )
			);
		}
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 600 );
		}
		update_site_option( 'wpmu_upgrade_site', $wp_db_version );
		$site_ids = get_sites(
			array(
				'spam'                   => 0,
				'deleted'                => 0,
				'archived'               => 0,
				'network_id'             => get_current_network_id(),
				'number'                 => 10000,
				'fields'                 => 'ids',
				'order'                  => 'DESC',
				'orderby'                => 'id',
				'update_site_meta_cache' => false,
			)
		);
		$done = 0;
		foreach ( (array) $site_ids as $site_id ) {
			switch_to_blog( $site_id );
			$upgrade_url = admin_url( 'upgrade.php?step=upgrade_db' );
			restore_current_blog();
			$response = wp_remote_get(
				$upgrade_url,
				array(
					'timeout'     => 120,
					'httpversion' => '1.1',
					'sslverify'   => false,
				)
			);
			if ( ! is_wp_error( $response ) ) {
				/** This action is documented in wp-admin/network/upgrade.php */
				do_action( 'after_mu_upgrade', $response );
				/** This action is documented in wp-admin/network/upgrade.php */
				do_action( 'wpmu_upgrade_site', $site_id );
				$done++;
			}
		}
		return $done;
	}

	/**
	 * POST /core/network-upgrade — the client's healing path: when a core
	 * update's own request dropped mid-flight (the FrankenPHP-class worker
	 * recycle), the status poll sees dbUpgrade and calls this instead of a
	 * single-site upgrade.php fetch, which could never reach the other
	 * subsites' migrations.
	 */
	public static function core_network_upgrade() {
		$result = self::run_network_upgrade();
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return rest_ensure_response( array( 'sites' => $result ) );
	}

	/**
	 * Purge every active cache layer (adapters/cache-purge.php). Each
	 * provider runs in its own Throwable guard so one broken cache plugin
	 * can't fail the action for the rest.
	 */
	public static function cache_purge( WP_REST_Request $request ) {
		$only    = sanitize_text_field( (string) $request->get_param( 'provider' ) );
		$purged  = array();
		$failed  = array();
		$matched = false;
		foreach ( minn_admin_cache_purgers() as $p ) {
			if ( $only && $p['id'] !== $only ) {
				continue;
			}
			$matched = true;
			try {
				call_user_func( $p['purge'] );
				$purged[] = $p['name'];
			} catch ( \Throwable $e ) {
				$failed[] = $p['name'];
			}
		}
		if ( ! $matched ) {
			return new WP_Error( 'no_cache', __( 'No cache layer detected on this site.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		return rest_ensure_response(
			array(
				'purged' => $purged,
				'failed' => $failed,
			)
		);
	}

	/**
	 * WP 7.0 Connectors (Settings → Connectors): the core registry reduced
	 * to a display model. Raw keys never leave the server — only the source
	 * (env / constant / database / none) and the last four characters of a
	 * database-stored key ride out. Saves go through core's OWN
	 * wp/v2/settings route, where core masks responses and validates
	 * AI-provider keys against the live provider; a connector's setting is
	 * only REST-registered while its companion plugin is active, so the
	 * client gates the key field on `registered`.
	 */
	public static function connectors() {
		if ( ! function_exists( 'wp_get_connectors' ) ) {
			return rest_ensure_response(
				array(
					'supported'  => false,
					'connectors' => array(),
				)
			);
		}
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$registered = get_registered_settings();
		$out        = array();
		foreach ( wp_get_connectors() as $id => $c ) {
			$auth    = isset( $c['authentication'] ) && is_array( $c['authentication'] ) ? $c['authentication'] : array();
			$setting = isset( $auth['setting_name'] ) ? (string) $auth['setting_name'] : '';
			// Key source in core's own precedence (env → constant →
			// database). Core's resolver is @access private, so the three
			// checks are mirrored here rather than called.
			$source  = 'none';
			$db_key  = '';
			$env     = isset( $auth['env_var_name'] ) ? (string) $auth['env_var_name'] : '';
			$const   = isset( $auth['constant_name'] ) ? (string) $auth['constant_name'] : '';
			if ( '' !== $env && false !== getenv( $env ) && '' !== getenv( $env ) ) {
				$source = 'env';
			} elseif ( '' !== $const && defined( $const ) && is_string( constant( $const ) ) && '' !== constant( $const ) ) {
				$source = 'constant';
			} elseif ( '' !== $setting ) {
				$db_key = (string) get_option( $setting, '' );
				if ( '' !== $db_key ) {
					$source = 'database';
				}
			}
			$plugin = null;
			if ( ! empty( $c['plugin']['file'] ) && is_string( $c['plugin']['file'] ) ) {
				$file      = $c['plugin']['file'];
				$installed = file_exists( WP_PLUGIN_DIR . '/' . $file );
				$active    = false;
				if ( isset( $c['plugin']['is_active'] ) && is_callable( $c['plugin']['is_active'] ) ) {
					try {
						$active = (bool) call_user_func( $c['plugin']['is_active'] );
					} catch ( \Throwable $e ) {
						$active = false;
					}
				} else {
					$active = is_plugin_active( $file );
				}
				$plugin = array(
					'file'        => $file,
					'slug'        => dirname( $file ),
					'installed'   => $installed,
					'active'      => $active,
					'canInstall'  => ! $installed && current_user_can( 'install_plugins' ) && wp_is_file_mod_allowed( 'install_plugins' ),
					'canActivate' => $installed && ! $active && current_user_can( 'activate_plugins' ),
				);
			}
			$out[] = array(
				'id'             => (string) $id,
				'name'           => isset( $c['name'] ) ? (string) $c['name'] : (string) $id,
				'description'    => isset( $c['description'] ) ? (string) $c['description'] : '',
				'type'           => isset( $c['type'] ) ? (string) $c['type'] : '',
				'method'         => isset( $auth['method'] ) ? (string) $auth['method'] : 'none',
				'settingName'    => $setting,
				'registered'     => '' !== $setting && isset( $registered[ $setting ] ),
				'credentialsUrl' => isset( $auth['credentials_url'] ) ? (string) $auth['credentials_url'] : '',
				'constantName'   => $const,
				'envVarName'     => $env,
				'source'         => $source,
				// CleanTalk's key is a vendor's, aliased into the registry, with
				// its own rule for who sees any of it.
				'keyTail'        => ( 'database' === $source && strlen( $db_key ) > 8
					&& ( 'cleantalk' !== (string) $id || ( function_exists( 'minn_admin_cleantalk_key_tail_allowed' ) && minn_admin_cleantalk_key_tail_allowed() ) ) )
					? substr( $db_key, -4 ) : '',
				// The key save asks the same rule (minn_admin_cleantalk_save_access_key),
				// so a card that would only be refused offers no key box.
				'keyLocked'      => 'cleantalk' === (string) $id
					&& ! ( current_user_can( 'activate_plugins' ) && function_exists( 'minn_admin_cleantalk_key_tail_allowed' ) && minn_admin_cleantalk_key_tail_allowed() ),
				'plugin'         => $plugin,
			);
		}
		return rest_ensure_response(
			array(
				'supported'  => true,
				'connectors' => $out,
			)
		);
	}

	/**
	 * Duplicate a post as a new draft owned by the current user — content,
	 * excerpt, taxonomy terms and meta (builder data, featured image, SEO)
	 * ride along, so the copy renders like the original everywhere.
	 */
	/**
	 * Custom-field changes between a revision and the post it belongs to.
	 *
	 * Core revisions store no postmeta, but field plugins write their values
	 * onto the revision post themselves (ACF does), so a revision that changed
	 * nothing but fields can still be compared. Providers answer
	 * `minn_admin_revision_fields` with display-ready rows; nothing here knows
	 * any field vocabulary.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function revision_fields( WP_REST_Request $request ) {
		$post_id  = (int) Minn_Admin::path_param( $request );
		$revision = get_post( (int) Minn_Admin::path_param( $request, 'revision' ) );
		if ( ! $revision || 'revision' !== $revision->post_type || (int) $revision->post_parent !== $post_id ) {
			return new WP_Error( 'minn_bad_revision', __( 'That revision belongs to another post.', 'minn-admin' ), array( 'status' => 404 ) );
		}
		$rows = array();
		/**
		 * Filter the field rows shown in a revision comparison.
		 *
		 * @param array $rows     [{ group, label, was, now }] — `was` and `now`
		 *                        are display strings, already formatted.
		 * @param int   $post_id  The post.
		 * @param int   $revision The revision being compared against it.
		 */
		$rows = apply_filters( 'minn_admin_revision_fields', $rows, $post_id, (int) $revision->ID );
		$groups = array();
		foreach ( (array) $rows as $row ) {
			if ( empty( $row['label'] ) ) {
				continue;
			}
			$key = (string) ( $row['group'] ?? '' );
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array( 'label' => $key, 'rows' => array() );
			}
			$groups[ $key ]['rows'][] = array(
				'label' => (string) $row['label'],
				'was'   => (string) ( $row['was'] ?? '' ),
				'now'   => (string) ( $row['now'] ?? '' ),
			);
		}
		$groups  = array_values( $groups );
		$changed = 0;
		foreach ( $groups as $group ) {
			$changed += count( $group['rows'] );
		}
		return rest_ensure_response( array(
			'changed' => $changed,
			'groups'  => $groups,
		) );
	}

	public static function duplicate_post( WP_REST_Request $request ) {
		$post = get_post( (int) Minn_Admin::path_param( $request ) );
		if ( ! $post || 'trash' === $post->post_status ) {
			return new WP_Error( 'not_found', __( 'Post not found.', 'minn-admin' ), array( 'status' => 404 ) );
		}
		// A copy of an internal type would hand back what only its own
		// screens show (a requester's email address).
		if ( ! self::screen_type( $post ) ) {
			return new WP_Error( 'not_found', __( 'Post not found.', 'minn-admin' ), array( 'status' => 404 ) );
		}
		$type = get_post_type_object( $post->post_type );
		if ( ! current_user_can( $type->cap->create_posts ) ) {
			return new WP_Error( 'forbidden', __( 'You are not allowed to create this type of content.', 'minn-admin' ), array( 'status' => 403 ) );
		}
		// wp_insert_post() unslashes its input, so stored values go in
		// slashed or every backslash in the copy is lost (block-attribute
		// \u escapes, code samples, Windows paths).
		$new_id = wp_insert_post(
			wp_slash( array(
				'post_title'     => $post->post_title ? $post->post_title : 'Untitled',
				'post_content'   => $post->post_content,
				'post_excerpt'   => $post->post_excerpt,
				'post_type'      => $post->post_type,
				'post_status'    => 'draft',
				'post_parent'    => $post->post_parent,
				'menu_order'     => $post->menu_order,
				'comment_status' => $post->comment_status,
				'ping_status'    => $post->ping_status,
				'post_password'  => $post->post_password,
				'post_author'    => get_current_user_id(),
			) ),
			true
		);
		if ( is_wp_error( $new_id ) ) {
			return $new_id;
		}
		foreach ( get_object_taxonomies( $post->post_type ) as $tax ) {
			// Only copy a taxonomy's terms the caller could assign themselves;
			// a Contributor duplicating a post must not gain terms in a
			// taxonomy their role cannot touch.
			$tax_obj = get_taxonomy( $tax );
			if ( ! $tax_obj || ! current_user_can( $tax_obj->cap->assign_terms ) ) {
				continue;
			}
			$terms = wp_get_object_terms( $post->ID, $tax, array( 'fields' => 'ids' ) );
			if ( $terms && ! is_wp_error( $terms ) ) {
				wp_set_object_terms( $new_id, $terms, $tax );
			}
		}
		/**
		 * Meta a copy starts without: a plugin's counters and logs belong to
		 * the original (Popup Maker's open and conversion counts).
		 *
		 * @param string[] $skip_meta Meta keys not copied.
		 * @param WP_Post  $post      The post being duplicated.
		 */
		$skip_meta = (array) apply_filters( 'minn_admin_duplicate_skip_meta', array( '_edit_lock', '_edit_last', '_wp_old_slug', '_wp_old_date' ), $post );
		foreach ( get_post_meta( $post->ID ) as $key => $values ) {
			if ( in_array( $key, $skip_meta, true ) ) {
				continue;
			}
			// Every key copies only when the caller could add it to the new
			// post themselves: protected meta (a _-prefixed key: page template,
			// builder data, SEO flags) and a key a plugin registered with an
			// auth_callback alike. core's own meta writes run the same check.
			// ACF refuses that check on its own fields, which it writes itself;
			// its adapter answers for those as ACF's screen would.
			if ( ! current_user_can( 'add_post_meta', $new_id, $key )
				&& ! ( function_exists( 'minn_admin_acf_duplicate_copies' ) && minn_admin_acf_duplicate_copies( $key, $post->ID ) ) ) {
				continue;
			}
			foreach ( $values as $value ) {
				// get_post_meta(single=false) returns serialized-form strings;
				// add_post_meta would double-serialize without the decode. The
				// decode never instantiates classes; see shared-meta.php.
				add_post_meta( $new_id, $key, wp_slash( minn_admin_meta_copy_value( $value ) ) );
			}
		}
		/**
		 * After a copy is made: a plugin fixes what must not be shared with
		 * the original (Popup Maker gives the copy its own cookie).
		 *
		 * @param int     $new_id The copy's ID.
		 * @param WP_Post $post   The original.
		 */
		do_action( 'minn_admin_post_duplicated', $new_id, $post );
		return rest_ensure_response(
			array(
				'id'    => $new_id,
				'title' => get_the_title( $new_id ),
			)
		);
	}

	/**
	 * Run all pending plugin updates.
	 */
	/**
	 * Every pending plugin in one batch: one update check, one bulk upgrader
	 * run (what wp-admin's bulk action and `wp plugin update --all` do),
	 * plus two things neither does. The wp.org packages are fetched in
	 * PARALLEL before the batch and handed to the upgrader as local files,
	 * since sequential downloads are most of a bulk run's wall time. And
	 * the batch reports progress under a client token as it goes (the
	 * upgrader's per-plugin hooks write a transient), so the cards can show
	 * which plugin is installing without splitting the work into one
	 * request per plugin, which is what made the old Extensions button slow:
	 * every request re-ran wp_update_plugins() against wp.org and every
	 * vendor updater, because the previous install had changed the set.
	 */
	/**
	 * Where a batch's progress record is written for progress.php to read
	 * while WordPress is in maintenance mode: <wp-content>/minn-admin-
	 * progress/<token>.json. '' when the token is not a 40-hex client id or
	 * the plugin is not under <wp-content>/plugins (then only the transient
	 * is written and the client polls REST alone).
	 */
	public static function progress_file_path( $token ) {
		if ( ! preg_match( '/^[a-f0-9]{40}$/', $token ) || wp_normalize_path( dirname( WP_PLUGIN_DIR ) ) !== wp_normalize_path( WP_CONTENT_DIR ) ) {
			return '';
		}
		$dir = WP_CONTENT_DIR . '/minn-admin-progress';
		if ( ! wp_mkdir_p( $dir ) ) {
			return '';
		}
		if ( ! file_exists( $dir . '/index.php' ) ) {
			file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		// progress.php is the one reader (it enforces the token shape and
		// the record's age); the records themselves are not for the web
		// server to hand out as static files. Apache honors this; nginx
		// sites need the matching location rule.
		if ( ! file_exists( $dir . '/.htaccess' ) ) {
			file_put_contents( $dir . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		// Records older than an hour are leftovers from batches whose
		// client never came back for the final read.
		foreach ( (array) glob( $dir . '/*.json' ) as $old ) {
			if ( filemtime( $old ) < time() - HOUR_IN_SECONDS ) {
				wp_delete_file( $old );
			}
		}
		$name = self::progress_file_name( $token );
		return '' === $name ? '' : $dir . '/' . $name;
	}

	/**
	 * A record's file name: the token keyed with a secret only this site
	 * holds, so the token a GET query string carries cannot be turned into
	 * the name the web server would hand the file out under where .htaccess
	 * is ignored. The key sits beside the records as PHP, which a web server
	 * runs (printing nothing) rather than serves; progress.php reads it.
	 *
	 * @param string $token The batch's token.
	 * @return string '' when no key could be kept.
	 */
	public static function progress_file_name( $token ) {
		// Read as text, not included: no opcache copy outlives a new key, and
		// a half-written file is no key rather than a parse error.
		$keyfile = WP_CONTENT_DIR . '/minn-admin-progress/key.php';
		$read    = static function () use ( $keyfile ) {
			return is_file( $keyfile ) && preg_match( '/\b([a-f0-9]{64})\b/', (string) file_get_contents( $keyfile ), $m ) ? $m[1] : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions
		};
		$key     = $read();
		if ( '' === $key ) {
			if ( ! wp_mkdir_p( dirname( $keyfile ) ) ) {
				return '';
			}
			// Written whole and renamed into place; two batches that both
			// found no key keep whichever landed, read back.
			$tmp = $keyfile . '.' . wp_generate_password( 8, false ) . '.tmp';
			if ( false !== file_put_contents( $tmp, "<?php exit; // " . bin2hex( random_bytes( 32 ) ) . "\n" ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
				if ( ! is_file( $keyfile ) ) {
					rename( $tmp, $keyfile ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				}
				wp_delete_file( $tmp );
			}
			$key = $read();
			if ( '' === $key ) {
				return '';
			}
		}
		return hash_hmac( 'sha256', (string) $token, $key ) . '.json';
	}

	/**
	 * Write a batch's progress record twice: a transient for the REST
	 * reader, and (when the layout allows) the file progress.php serves.
	 */
	public static function progress_write( $token, $file_path, array $progress ) {
		set_transient( 'minn_bulk_update_' . $token, $progress, 15 * MINUTE_IN_SECONDS );
		if ( $file_path ) {
			// The file is read without a login (progress.php, or the web
			// server directly where .htaccess is ignored), so upgrader
			// messages lose the site's absolute paths there; the transient
			// behind the REST reader keeps them for the admin.
			$public = self::progress_strip_paths( $progress );
			// Atomic rename so a reader never sees a half-written record.
			$tmp = $file_path . '.tmp';
			if ( false !== file_put_contents( $tmp, wp_json_encode( $public ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
				rename( $tmp, $file_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			}
		}
	}

	/** Absolute server paths out of every string in a progress record. */
	private static function progress_strip_paths( $value ) {
		if ( is_array( $value ) ) {
			return array_map( array( __CLASS__, 'progress_strip_paths' ), $value );
		}
		if ( ! is_string( $value ) || '' === $value ) {
			return $value;
		}
		// The temp dir (wp_tempnam() downloads) and a languages folder
		// outside wp-content show up in upgrader messages too.
		$roots = array( WP_CONTENT_DIR . '/', ABSPATH, trailingslashit( get_temp_dir() ) );
		if ( defined( 'WP_LANG_DIR' ) ) {
			$roots[] = trailingslashit( WP_LANG_DIR );
		}
		$roots = array_unique( array_merge( $roots, array_map( 'wp_normalize_path', $roots ) ) );
		// Longest first, so a folder inside another is stripped whole.
		usort( $roots, function ( $a, $b ) {
			return strlen( $b ) - strlen( $a );
		} );
		foreach ( $roots as $root ) {
			if ( strlen( $root ) > 1 ) { // a site rooted at '/' has nothing to strip
				$value = str_replace( $root, '', $value );
			}
		}
		return $value;
	}

	/** Delete one finished batch's progress file (scheduled by finish()). */
	public static function progress_expire( $token ) {
		$token = (string) $token;
		if ( ! preg_match( '/^[a-f0-9]{40}$/', $token ) ) {
			return;
		}
		$name = self::progress_file_name( $token );
		$file = WP_CONTENT_DIR . '/minn-admin-progress/' . $name;
		if ( '' !== $name && is_file( $file ) ) {
			wp_delete_file( $file );
		}
	}

	/** Every pending plugin as one batch (Minn_Admin_Batch::run_plugins). */
	public static function update_all_plugins( ?WP_REST_Request $request = null ) {
		$batch = self::batch( $request ? (string) $request->get_param( 'token' ) : '' );
		$r     = $batch->run_plugins();
		$batch->finish( $r['errors'] );
		return rest_ensure_response( array( 'updated' => $r['updated'], 'failed' => $r['failed'], 'errors' => $r['errors'] ) );
	}

	/** The batch runner, loaded on demand (its file also pulls the upgrader). */
	private static function batch( $token ) {
		if ( ! class_exists( 'Minn_Admin_Batch' ) ) {
			require_once MINN_ADMIN_DIR . 'includes/class-minn-admin-batch.php';
		}
		return new Minn_Admin_Batch( $token );
	}

	/**
	 * Plugins, themes and language packs in ONE request and one progress
	 * record, in that order, each section only when asked for and allowed.
	 * WordPress core stays its own run (it owns the maintenance window and
	 * has its own dropped-reply recovery on the client).
	 */
	public static function update_all( WP_REST_Request $request ) {
		$want  = function ( $key, $cap ) use ( $request ) {
			$v = $request->get_param( $key );
			return ( null === $v || rest_sanitize_boolean( $v ) ) && current_user_can( $cap );
		};
		$batch = self::batch( (string) $request->get_param( 'token' ) );
		$out   = array( 'plugins' => null, 'themes' => null, 'translations' => null );
		$errs  = array();
		if ( $want( 'plugins', 'update_plugins' ) ) {
			$r = $batch->run_plugins();
			$out['plugins'] = array( 'updated' => $r['updated'], 'failed' => $r['failed'] );
			$errs = array_merge( $errs, $r['errors'] );
		}
		if ( $want( 'themes', 'update_themes' ) ) {
			$r = $batch->run_themes();
			$out['themes'] = array( 'updated' => $r['updated'], 'failed' => $r['failed'] );
			$errs = array_merge( $errs, $r['errors'] );
		}
		if ( $want( 'translations', 'update_languages' ) ) {
			$r = $batch->run_translations();
			$out['translations'] = array( 'updated' => $r['updated'], 'failed' => $r['failed'], 'remaining' => $r['remaining'], 'groups' => $r['groups'] );
			$errs = array_merge( $errs, $r['errors'] );
		}
		$batch->finish( $errs );
		$out['errors'] = array_values( array_unique( $errs ) );
		return rest_ensure_response( $out );
	}

	/** A zip starts with "PK": a vendor's "license invalid" page with a 200 status does not. */
	private static function looks_like_zip( $path ) {
		$h = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! $h ) {
			return false;
		}
		$magic = fread( $h, 2 ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return 'PK' === $magic;
	}

	/**
	 * Download the batch's packages side by side, into temp
	 * files the upgrader then installs from: wordpress.org packages and
	 * vendor packages alike, the latter with the request arguments their
	 * updater sets through http_request_args (license headers, tokens).
	 * Every URL still passes the same validation download_url() applies,
	 * and a file that arrives empty, short or not a zip is dropped so the
	 * upgrader downloads it itself. The only thing that differs from
	 * WP_Http::request is that the downloads overlap: the filters and
	 * actions it runs around a request run here too, per package.
	 *
	 * @return array package URL => local path
	 */
	public static function prefetch_packages( array $pending, $on_progress = null ) {
		if ( ! class_exists( '\WpOrg\Requests\Requests' ) ) {
			return array();
		}
		$note = function ( $file, $state, $bytes = 0 ) use ( $on_progress ) {
			if ( is_callable( $on_progress ) ) {
				$on_progress( $file, $state, $bytes );
			}
		};
		$requests = array();
		$paths    = array();
		$file_of  = array();
		$args_of  = array();
		// The fetch goes through Requests directly (one pool, progress per
		// byte), so what WP_Http::request would do on the way is done here
		// by hand: the site's egress policy (WP_HTTP_BLOCK_EXTERNAL /
		// WP_ACCESSIBLE_HOSTS), pre_http_request, its proxy, its TLS
		// settings, http_api_curl and the requests-* actions, http_response,
		// http_api_debug, and re-validation of every redirect hop against
		// wp_http_validate_url so a package host cannot bounce the download
		// to a private address.
		$http  = function_exists( '_wp_http_get_object' ) ? _wp_http_get_object() : null;
		$proxy = class_exists( 'WP_HTTP_Proxy' ) ? new WP_HTTP_Proxy() : null;
		foreach ( $pending as $file => $data ) {
			$url = isset( $data->package ) ? (string) $data->package : '';
			if ( '' === $url || ! wp_http_validate_url( $url ) ) {
				$note( $file, 'vendor' );
				continue;
			}
			if ( $http && method_exists( $http, 'block_request' ) && $http->block_request( $url ) ) {
				$note( $file, 'vendor' );
				continue;
			}
			$tmp = wp_tempnam( basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) ?: 'package.zip' );
			if ( ! $tmp ) {
				$note( $file, 'vendor' );
				continue;
			}
			// A vendor package is fetched the way download_url() would fetch
			// it: the same request arguments, after the http_request_args
			// filter, which is where vendor updaters attach license headers
			// or tokens. Only the pieces Requests understands ride along;
			// a package the vendor guards some other way fails here and the
			// upgrader downloads it itself in the install phase.
			// The defaults mirror what download_url() hands WP_Http, so a
			// filter reading any of them sees the shape it expects.
			$args = apply_filters( 'http_request_args', array(
				'method'              => 'GET',
				'timeout'             => 120,
				'redirection'         => apply_filters( 'http_request_redirection_count', 5, $url ),
				'httpversion'         => apply_filters( 'http_request_version', '1.0', $url ),
				'user-agent'          => apply_filters( 'http_headers_useragent', 'WordPress/' . get_bloginfo( 'version' ) . '; ' . get_bloginfo( 'url' ), $url ),
				'reject_unsafe_urls'  => true,
				'blocking'            => true,
				'headers'             => array(),
				'cookies'             => array(),
				'body'                => null,
				'compress'            => false,
				'decompress'          => true,
				'sslverify'           => true,
				'sslcertificates'     => ABSPATH . WPINC . '/certificates/ca-bundle.crt',
				'stream'              => true,
				'filename'            => $tmp,
				'limit_response_size' => null,
			), $url );
			// A filter that answers the request itself (an offline or
			// staging guard, a mock, a vendor serving the package another
			// way) means the site does not want this URL fetched directly.
			// Leave the package to the upgrader, whose download_url() runs
			// the same filter and gets the same answer.
			if ( false !== apply_filters( 'pre_http_request', false, $args, $url ) ) {
				wp_delete_file( $tmp );
				$note( $file, 'vendor' );
				continue;
			}
			$headers = array( 'User-Agent' => (string) ( $args['user-agent'] ?? '' ) );
			foreach ( (array) ( $args['headers'] ?? array() ) as $k => $v ) {
				if ( is_string( $k ) && is_scalar( $v ) ) {
					$headers[ $k ] = (string) $v;
				}
			}
			$cookie_pairs = array();
			foreach ( (array) ( $args['cookies'] ?? array() ) as $ck => $cv ) {
				if ( $cv instanceof WP_Http_Cookie ) {
					$cookie_pairs[] = $cv->name . '=' . $cv->value;
				} elseif ( is_string( $ck ) && is_scalar( $cv ) ) {
					$cookie_pairs[] = $ck . '=' . $cv;
				}
			}
			if ( $cookie_pairs ) {
				$headers['Cookie'] = implode( '; ', $cookie_pairs );
			}
			$paths[ $url ]   = $tmp;
			$file_of[ $url ] = $file;
			$args_of[ $url ] = $args;
			// TLS the way WP_Http sets it: sslverify off disables checks,
			// otherwise the certificate bundle (a site's own CA included),
			// then https_ssl_verify has the last word.
			if ( empty( $args['sslverify'] ) ) {
				$verify = false;
			} else {
				$verify = $args['sslcertificates'];
			}
			$verify = apply_filters( 'https_ssl_verify', $verify, $url );
			// Core's hooks class fires the requests-* actions, and
			// http_api_curl on curl.before_send. A parallel transfer fires
			// curl.before_multi_add for its handle instead, and Requests
			// skips its verify option on that path, so both are applied to
			// the handle here: the TLS setting first, then http_api_curl, so
			// curl options sites set there (IPv4 only, pinned DNS, client
			// certificates) land on these downloads too and win.
			$hooks = class_exists( 'WP_HTTP_Requests_Hooks' ) ? new WP_HTTP_Requests_Hooks( $url, $args ) : new \WpOrg\Requests\Hooks();
			$hooks->register( 'curl.before_multi_add', function ( &$handle ) use ( $args, $url, $verify ) {
				if ( false === $verify ) {
					curl_setopt( $handle, CURLOPT_SSL_VERIFYHOST, 0 ); // phpcs:ignore WordPress.WP.AlternativeFunctions
					curl_setopt( $handle, CURLOPT_SSL_VERIFYPEER, 0 ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				} elseif ( is_string( $verify ) && '' !== $verify ) {
					curl_setopt( $handle, CURLOPT_CAINFO, $verify ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				}
				do_action_ref_array( 'http_api_curl', array( &$handle, $args, $url ) );
			} );
			// Bytes as they land, so the record can show each download moving.
			$hooks->register( 'request.progress', function ( $data, $bytes ) use ( $note, $file ) {
				$note( $file, 'fetching', $bytes );
			} );
			$hooks->register( 'requests.before_redirect', array( 'WP_Http', 'browser_redirect_compatibility' ) );
			if ( function_exists( 'wp_kses_bad_protocol' ) && ! empty( $args['reject_unsafe_urls'] ) ) {
				$hooks->register( 'requests.before_redirect', array( 'WP_Http', 'validate_redirects' ) );
			}
			$options = array(
				'filename'        => $tmp,
				'timeout'         => (float) $args['timeout'],
				'connect_timeout' => 15,
				'useragent'       => (string) $args['user-agent'],
				'hooks'           => $hooks,
			);
			if ( empty( $args['redirection'] ) ) {
				$options['follow_redirects'] = false;
			} else {
				$options['follow_redirects'] = true;
				$options['redirects']        = (int) $args['redirection'];
			}
			if ( isset( $args['limit_response_size'] ) ) {
				$options['max_bytes'] = $args['limit_response_size'];
			}
			// The non-curl transport runs these one by one through its own
			// request(), which does read the verify options.
			$options['verify'] = $verify;
			if ( false === $verify ) {
				$options['verifyname'] = false;
			}
			if ( $proxy && $proxy->is_enabled() && $proxy->send_through_proxy( $url ) ) {
				$options['proxy'] = new \WpOrg\Requests\Proxy\Http( $proxy->host() . ':' . $proxy->port() );
				if ( $proxy->use_authentication() ) {
					$options['proxy']->use_authentication = true;
					$options['proxy']->user               = $proxy->username();
					$options['proxy']->pass               = $proxy->password();
				}
			}
			$requests[ $url ] = array(
				'url'     => $url,
				'type'    => 'GET',
				'headers' => $headers,
				'options' => $options,
			);
			$note( $file, 'queued' );
		}
		if ( ! $requests ) {
			return array();
		}
		$out = array();
		// Six at a time: enough to hide latency, gentle on the host's
		// outbound capacity and the directory's edge.
		foreach ( array_chunk( $requests, 6, true ) as $chunk ) {
			foreach ( $chunk as $url => $req ) {
				$note( $file_of[ $url ], 'fetching', 0 );
			}
			try {
				$responses = \WpOrg\Requests\Requests::request_multiple( $chunk, array( 'timeout' => 120, 'connect_timeout' => 15 ) );
			} catch ( \Throwable $e ) {
				$responses = array();
			}
			foreach ( $chunk as $url => $req ) {
				$res  = isset( $responses[ $url ] ) ? $responses[ $url ] : null;
				$path = $paths[ $url ];
				$args = $args_of[ $url ];
				// The same response shape, actions and filter WP_Http hands
				// back, so logging and monitoring plugins see these
				// downloads and an http_response filter can still veto one.
				if ( $res instanceof \WpOrg\Requests\Response && class_exists( 'WP_HTTP_Requests_Response' ) ) {
					$wrapped                   = new WP_HTTP_Requests_Response( $res, $path );
					$response                  = $wrapped->to_array();
					$response['http_response'] = $wrapped;
				} else {
					$response = new WP_Error( 'http_request_failed', $res instanceof \Throwable ? $res->getMessage() : __( 'The package could not be downloaded.', 'minn-admin' ) );
				}
				do_action( 'http_api_debug', $response, 'response', 'WpOrg\Requests\Requests', $args, $url );
				if ( ! is_wp_error( $response ) ) {
					$response = apply_filters( 'http_response', $response, $args, $url );
				}
				$ok = ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) && is_file( $path ) && filesize( $path ) > 1024 && self::looks_like_zip( $path );
				if ( $ok ) {
					$out[ $url ] = $path;
					$note( $file_of[ $url ], 'fetched', filesize( $path ) );
				} else {
					if ( is_file( $path ) ) {
						wp_delete_file( $path );
					}
					// The upgrader downloads it itself during install.
					$note( $file_of[ $url ], 'vendor', 0 );
				}
			}
		}
		return $out;
	}


	/**
	 * System diagnostics: WordPress, PHP, database, server and directory facts
	 * a developer wants at a glance, plus derived health checks. Every probe is
	 * defensive — a missing constant or a slow DB never fatals the page.
	 */
	public static function system_info() {
		global $wpdb;

		$bytes = function ( $val ) {
			// Parse a php.ini shorthand size (128M, 1G, -1) into bytes.
			$val = trim( (string) $val );
			if ( '' === $val || '-1' === $val ) {
				return -1;
			}
			$unit = strtolower( substr( $val, -1 ) );
			$num  = (float) $val;
			switch ( $unit ) {
				case 'g':
					$num *= 1024;
					// fall through.
				case 'm':
					$num *= 1024;
					// fall through.
				case 'k':
					$num *= 1024;
			}
			return (int) $num;
		};

		// --- WordPress -----------------------------------------------------
		$upload = wp_get_upload_dir();
		$theme  = wp_get_theme();
		$parent = $theme->parent();
		$cron   = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;

		$wordpress = array(
			__( 'Version', 'minn-admin' )     => get_bloginfo( 'version' ),
			__( 'Environment', 'minn-admin' ) => function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'production',
			__( 'Site URL', 'minn-admin' )    => site_url(),
			__( 'Home URL', 'minn-admin' )    => home_url(),
			// The REAL login URL — wp_login_url() honors login-hiders (WPS Hide
			// Login and friends filter it), so this shows the custom slug when
			// one is active rather than a wp-login.php that would 404.
			__( 'Login URL', 'minn-admin' )   => wp_login_url(),
			__( 'Multisite', 'minn-admin' )   => is_multisite()
				/* translators: %s: how many sites the multisite network contains. */
				? sprintf( _n( 'Yes (%s site)', 'Yes (%s sites)', get_blog_count(), 'minn-admin' ), get_blog_count() )
				: __( 'No', 'minn-admin' ),
			__( 'Language', 'minn-admin' )    => get_locale(),
			__( 'Timezone', 'minn-admin' )    => wp_timezone_string() ? wp_timezone_string() : (string) get_option( 'gmt_offset' ),
			__( 'Permalinks', 'minn-admin' )  => get_option( 'permalink_structure' ) ? get_option( 'permalink_structure' ) : __( 'Plain', 'minn-admin' ),
			__( 'Debug mode', 'minn-admin' )  => ( defined( 'WP_DEBUG' ) && WP_DEBUG )
				? ( ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) ? __( 'On + log', 'minn-admin' ) : __( 'On', 'minn-admin' ) )
				: __( 'Off', 'minn-admin' ),
			__( 'Object cache', 'minn-admin' ) => wp_using_ext_object_cache() ? __( 'External (persistent)', 'minn-admin' ) : __( 'None (transient)', 'minn-admin' ),
			'WP-Cron'                          => $cron ? __( 'Disabled (external)', 'minn-admin' ) : __( 'Enabled', 'minn-admin' ),
			__( 'Memory limit', 'minn-admin' ) => defined( 'WP_MEMORY_LIMIT' ) ? WP_MEMORY_LIMIT : __( '(default)', 'minn-admin' ),
			__( 'Max memory limit', 'minn-admin' ) => defined( 'WP_MAX_MEMORY_LIMIT' ) ? WP_MAX_MEMORY_LIMIT : __( '(default)', 'minn-admin' ),
			__( 'Active theme', 'minn-admin' ) => $parent
				/* translators: 1: theme name, 2: theme version, 3: parent theme name. */
				? sprintf( __( '%1$s %2$s (child of %3$s)', 'minn-admin' ), $theme->get( 'Name' ), $theme->get( 'Version' ), $parent->get( 'Name' ) )
				: $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ),
			__( 'Active plugins', 'minn-admin' ) => count( (array) ( function_exists( 'wp_get_mu_plugins' ) ? wp_get_mu_plugins() : array() ) )
				/* translators: 1: how many plugins are active, 2: how many must-use plugins are installed. */
				? sprintf( __( '%1$s + %2$s mu', 'minn-admin' ), count( (array) get_option( 'active_plugins', array() ) ), count( wp_get_mu_plugins() ) )
				: (string) count( (array) get_option( 'active_plugins', array() ) ),
		);

		// --- PHP -----------------------------------------------------------
		$exts = array( 'curl', 'gd', 'imagick', 'mbstring', 'xml', 'zip', 'intl', 'openssl', 'opcache', 'redis', 'memcached', 'apcu', 'exif', 'fileinfo', 'sodium' );
		$loaded = array();
		foreach ( $exts as $e ) {
			if ( extension_loaded( $e ) ) {
				$loaded[] = $e;
			}
		}
		$opcache = self::opcache_state();
		$php     = array(
			__( 'Version', 'minn-admin' )          => PHP_VERSION,
			__( 'Interface (SAPI)', 'minn-admin' ) => PHP_SAPI,
			'memory_limit'        => ini_get( 'memory_limit' ),
			'max_execution_time'  => ini_get( 'max_execution_time' ) . 's',
			'upload_max_filesize' => ini_get( 'upload_max_filesize' ),
			'post_max_size'       => ini_get( 'post_max_size' ),
			'max_input_vars'      => ini_get( 'max_input_vars' ),
			'max_input_time'      => ini_get( 'max_input_time' ) . 's',
			'OPcache'             => 'on' === $opcache ? __( 'Enabled', 'minn-admin' ) : ( 'hidden' === $opcache ? __( 'Enabled (status hidden by the host)', 'minn-admin' ) : ( 'off' === $opcache ? __( 'Disabled', 'minn-admin' ) : __( 'Not installed', 'minn-admin' ) ) ),
			__( 'Extensions', 'minn-admin' ) => implode( ', ', $loaded ),
			'cURL'                => function_exists( 'curl_version' ) ? ( curl_version()['version'] ?? 'yes' ) : 'no',
		);

		// --- Database ------------------------------------------------------
		$db_version = $wpdb->get_var( 'SELECT VERSION()' );
		$server_info = '';
		if ( isset( $wpdb->dbh ) && $wpdb->dbh instanceof mysqli ) {
			$server_info = @mysqli_get_server_info( $wpdb->dbh );
		}
		$is_maria = false !== stripos( (string) ( $server_info ? $server_info : $db_version ), 'maria' );
		// Table count + total data/index size, scoped through the browser's own
		// rule (fast — reads information_schema metadata, not the tables). A
		// plain prefix LIKE here named a neighbouring install's tables on
		// shared-database hosting, the same way the browser's list once did.
		$tables = Minn_Admin_DB::site_tables();
		// That helper also admits the base-prefixed tables a whole network
		// shares, the users table among them, plus the main site's content.
		// That is right for the database browser it was written for, which is
		// gated on managing the network. This card is gated on managing the
		// site, which on a network means one site out of many, so narrow it to
		// this install's own tables for anyone who does not own the network.
		// Whoever does owns the browser's tier too and keeps the full picture.
		if ( ! Minn_Admin::network_owner() ) {
			$own    = strtolower( $wpdb->prefix );
			$tables = array_values(
				array_filter(
					(array) $tables,
					static function ( $t ) use ( $own ) {
						return 0 === strpos( strtolower( (string) $t->name ), $own );
					}
				)
			);
		}
		$db_size    = 0;
		$top_tables = array();
		foreach ( (array) $tables as $i => $tbl ) {
			$db_size += (int) $tbl->size;
			if ( $i < 5 ) {
				$top_tables[] = array(
					'name' => $tbl->name,
					'size' => size_format( (int) $tbl->size, 1 ),
					'rows' => number_format_i18n( (int) ( $tbl->rows_est ?? 0 ) ),
				);
			}
		}
		// --- Autoload / transients / cron: the silent-rot trio --------------
		// Autoloaded options load on EVERY request — the classic hidden
		// performance tax. WP 6.6 split autoload into yes/on/auto* variants;
		// core's resolver is the source of truth where it exists.
		$autoload_in  = function_exists( 'wp_autoload_values_to_autoload' )
			? array_values( (array) wp_autoload_values_to_autoload() )
			: array( 'yes', 'on', 'auto-on', 'auto' );
		$placeholders = implode( ',', array_fill( 0, count( $autoload_in ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above; core tables.
		$autoload_totals = $wpdb->get_row( $wpdb->prepare(
			"SELECT COUNT(*) AS c, COALESCE(SUM(LENGTH(option_value)),0) AS s FROM {$wpdb->options} WHERE autoload IN ($placeholders)",
			$autoload_in
		) );
		$autoload_top = $wpdb->get_results( $wpdb->prepare(
			"SELECT option_name AS name, LENGTH(option_value) AS len FROM {$wpdb->options} WHERE autoload IN ($placeholders) ORDER BY len DESC LIMIT 8",
			$autoload_in
		) );
		// Expired transients never clean themselves up without object caching
		// — dead weight in the options table. '_transient_timeout_' is 19
		// chars, so the paired value key starts at position 20.
		$expired_transients = $wpdb->get_row(
			"SELECT COUNT(*) AS c, COALESCE(SUM(LENGTH(b.option_value)),0) AS s
			 FROM {$wpdb->options} a
			 LEFT JOIN {$wpdb->options} b ON b.option_name = CONCAT('_transient_', SUBSTRING(a.option_name, 20))
			 WHERE a.option_name LIKE '\\_transient\\_timeout\\_%' AND a.option_value < UNIX_TIMESTAMP()"
		);
		// phpcs:enable
		$autoload_size  = (int) $autoload_totals->s;
		$autoload       = array(
			'count'      => (int) $autoload_totals->c,
			'size'       => $autoload_size,
			'size_human' => size_format( $autoload_size, 1 ),
			'top'        => array_map(
				function ( $r ) {
					return array( 'name' => $r->name, 'size' => size_format( (int) $r->len, 1 ) );
				},
				(array) $autoload_top
			),
		);

		// Post types the owner created that REST will not serve: present in
		// wp-admin, absent from Content, with nothing on screen to say why.
		$hidden_types = class_exists( 'Minn_Admin_CPT' ) ? Minn_Admin_CPT::hidden_from_rest() : array();

		// Cron: overdue events mean scheduled posts and emails silently stall.
		$cron_events  = 0;
		$cron_overdue = 0;
		$cron_next    = null;
		foreach ( (array) _get_cron_array() as $ts => $hooks ) {
			if ( ! is_numeric( $ts ) ) {
				continue; // the 'version' key
			}
			$n = 0;
			foreach ( (array) $hooks as $entries ) {
				$n += count( (array) $entries );
			}
			$cron_events += $n;
			if ( $ts < time() - 5 * MINUTE_IN_SECONDS ) {
				$cron_overdue += $n;
			}
			if ( null === $cron_next ) {
				$cron_next = (int) $ts; // the array is time-ordered
			}
		}
		$cron_disabled = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		/* translators: %s: how many cron events are scheduled. */
		$cron_bits = array( sprintf( _n( '%s event', '%s events', $cron_events, 'minn-admin' ), $cron_events ) );
		if ( $cron_next ) {
			$cron_bits[] = $cron_next <= time()
				? __( 'next due now', 'minn-admin' )
				/* translators: %s: human-readable time until the next cron event (e.g. "4 mins"). */
				: sprintf( __( 'next in %s', 'minn-admin' ), human_time_diff( time(), $cron_next ) );
		}
		$wordpress[ __( 'Cron', 'minn-admin' ) ] = implode( ', ', $cron_bits )
			. ( $cron_disabled ? ' · ' . __( 'WP-Cron disabled (system cron expected)', 'minn-admin' ) : '' );

		$database = array(
			__( 'Engine', 'minn-admin' )    => $is_maria ? 'MariaDB' : 'MySQL',
			__( 'Version', 'minn-admin' )   => $server_info ? $server_info : $db_version,
			__( 'Host', 'minn-admin' )      => DB_HOST,
			__( 'Name', 'minn-admin' )      => DB_NAME,
			__( 'Charset', 'minn-admin' )   => defined( 'DB_CHARSET' ) ? DB_CHARSET : $wpdb->charset,
			__( 'Collation', 'minn-admin' ) => $wpdb->collate ? $wpdb->collate : __( '(default)', 'minn-admin' ),
			__( 'Prefix', 'minn-admin' )    => $wpdb->prefix,
			__( 'Tables', 'minn-admin' )    => (string) count( (array) $tables ),
			__( 'Size', 'minn-admin' )      => size_format( $db_size, 1 ),
			__( 'Expired transients', 'minn-admin' ) => number_format_i18n( (int) $expired_transients->c )
				. ( (int) $expired_transients->s > 0 ? ' (' . size_format( (int) $expired_transients->s, 1 ) . ')' : '' ),
		);

		// --- Server & filesystem -------------------------------------------
		// Managed hosts (Kinsta) strip disk_*_space + php_uname from the web SAPI
		// via disable_functions — calling one is a FATAL, and @ does not save you.
		// CLI shows them enabled, so only a real web request catches this.
		$uploads_writable = wp_is_writable( $upload['basedir'] );
		$disk_free        = function_exists( 'disk_free_space' ) ? @disk_free_space( ABSPATH ) : false;
		$disk_total       = function_exists( 'disk_total_space' ) ? @disk_total_space( ABSPATH ) : false;
		$has_uname        = function_exists( 'php_uname' );
		$server           = array(
			__( 'Web server', 'minn-admin' )       => isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : __( 'Unknown', 'minn-admin' ),
			__( 'Protocol', 'minn-admin' )         => isset( $_SERVER['SERVER_PROTOCOL'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_PROTOCOL'] ) ) : '',
			'HTTPS'                                => is_ssl() ? __( 'Yes', 'minn-admin' ) : __( 'No', 'minn-admin' ),
			__( 'Operating system', 'minn-admin' ) => $has_uname ? php_uname( 's' ) . ' ' . php_uname( 'r' ) : PHP_OS,
			__( 'Architecture', 'minn-admin' )     => $has_uname ? php_uname( 'm' ) : ( PHP_INT_SIZE === 8 ? '64-bit' : '32-bit' ),
			__( 'Server IP', 'minn-admin' )        => isset( $_SERVER['SERVER_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_ADDR'] ) ) : '',
			__( 'Uploads writable', 'minn-admin' ) => $uploads_writable ? __( 'Yes', 'minn-admin' ) : __( 'No', 'minn-admin' ),
			__( 'Disk free', 'minn-admin' )        => ( $disk_free && $disk_total )
				/* translators: 1: free disk space, 2: total disk space. */
				? sprintf( __( '%1$s free of %2$s', 'minn-admin' ), size_format( $disk_free ), size_format( $disk_total ) )
				: __( 'Unknown', 'minn-admin' ),
		);

		// --- Health checks (pass / warn / fail) ----------------------------
		$php_ok    = version_compare( PHP_VERSION, '8.1', '>=' );
		$php_warn  = ! $php_ok && version_compare( PHP_VERSION, '7.4', '>=' );
		$mem_bytes = $bytes( ini_get( 'memory_limit' ) );
		// Read the raw value, not the info-card row: that array's display keys
		// are translated now, so a literal key lookup would miss.
		$env       = function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'production';
		$debug_on  = defined( 'WP_DEBUG' ) && WP_DEBUG;
		$core_t     = get_site_transient( 'update_core' );
		$core_offer = ( $core_t && ! empty( $core_t->updates ) && 'upgrade' === $core_t->updates[0]->response )
			? $core_t->updates[0]->version : '';
		$checks    = array(
			array(
				'key'    => 'core',
				'label'  => __( 'WordPress version', 'minn-admin' ),
				'status' => $core_offer ? 'warn' : 'pass',
				'detail' => $core_offer
					/* translators: 1: installed WordPress version, 2: available WordPress version. */
					? sprintf( __( '%1$s installed — WordPress %2$s is available', 'minn-admin' ), get_bloginfo( 'version' ), $core_offer )
					/* translators: %s: installed WordPress version. */
					: sprintf( __( '%s is current', 'minn-admin' ), get_bloginfo( 'version' ) ),
			),
			array(
				'key'    => 'php',
				'label'  => __( 'PHP version', 'minn-admin' ),
				'status' => $php_ok ? 'pass' : ( $php_warn ? 'warn' : 'fail' ),
				'detail' => $php_ok
					/* translators: %s: the PHP version in use. */
					? sprintf( __( '%s is current', 'minn-admin' ), PHP_VERSION )
					/* translators: %s: the PHP version in use. */
					: sprintf( __( '%s is past its supported life — upgrade to 8.2+', 'minn-admin' ), PHP_VERSION ),
			),
			array(
				'key'    => 'https',
				'label'  => __( 'HTTPS', 'minn-admin' ),
				'status' => is_ssl() ? 'pass' : 'warn',
				'detail' => is_ssl() ? __( 'Served over TLS', 'minn-admin' ) : __( 'This request is not over HTTPS', 'minn-admin' ),
			),
			array(
				'key'    => 'object-cache',
				'label'  => __( 'Persistent object cache', 'minn-admin' ),
				'status' => wp_using_ext_object_cache() ? 'pass' : 'warn',
				'detail' => wp_using_ext_object_cache() ? __( 'A drop-in is active', 'minn-admin' ) : __( 'Redis/Memcached would speed up repeat queries', 'minn-admin' ),
			),
			array(
				'key'    => 'memory',
				'label'  => __( 'Memory limit', 'minn-admin' ),
				'status' => ( $mem_bytes < 0 || $mem_bytes >= 256 * 1024 * 1024 ) ? 'pass' : ( $mem_bytes >= 128 * 1024 * 1024 ? 'warn' : 'fail' ),
				/* translators: %s: the configured PHP memory limit (e.g. "256M"). */
				'detail' => sprintf( __( '%s available to PHP', 'minn-admin' ), ini_get( 'memory_limit' ) ),
			),
			array(
				'key'    => 'opcache',
				'label'  => __( 'OPcache', 'minn-admin' ),
				'status' => ( 'on' === $opcache || 'hidden' === $opcache ) ? 'pass' : 'warn',
				'detail' => 'on' === $opcache ? __( 'Bytecode caching is on', 'minn-admin' ) : ( 'hidden' === $opcache ? __( 'Bytecode caching is on; the host keeps its status private', 'minn-admin' ) : __( 'Not enabled — pages recompile each request', 'minn-admin' ) ),
			),
			array(
				'key'    => 'debug',
				'label'  => __( 'Debug mode', 'minn-admin' ),
				'status' => ( $debug_on && 'production' === $env ) ? 'warn' : 'pass',
				'detail' => ( $debug_on && 'production' === $env )
					? __( 'WP_DEBUG is on in a production environment', 'minn-admin' )
					/* translators: %s: the environment type (e.g. "staging"). */
					: ( $debug_on ? sprintf( __( 'On (fine for %s)', 'minn-admin' ), $env ) : __( 'Off', 'minn-admin' ) ),
			),
			array(
				'key'    => 'uploads',
				'label'  => __( 'Uploads writable', 'minn-admin' ),
				'status' => $uploads_writable ? 'pass' : 'fail',
				'detail' => $uploads_writable ? __( 'The uploads directory accepts writes', 'minn-admin' ) : __( 'Uploads directory is not writable', 'minn-admin' ),
			),
			array(
				'key'    => 'autoload',
				'label'  => __( 'Autoload size', 'minn-admin' ),
				// The usual guidance: under ~800 KB is healthy, past a few MB
				// every request pays a real tax.
				'status' => $autoload_size < 800 * 1024 ? 'pass' : ( $autoload_size < 3 * 1024 * 1024 ? 'warn' : 'fail' ),
				'detail' => $autoload_size < 800 * 1024
					/* translators: 1: total autoloaded size (e.g. "412 KB"), 2: how many autoloaded options. */
					? sprintf( __( '%1$s across %2$s options — healthy', 'minn-admin' ), $autoload['size_human'], number_format_i18n( $autoload['count'] ) )
					/* translators: 1: total autoloaded size (e.g. "3.1 MB"), 2: how many autoloaded options. */
					: sprintf( __( '%1$s across %2$s options loads on every request — see the top offenders in the Database card', 'minn-admin' ), $autoload['size_human'], number_format_i18n( $autoload['count'] ) ),
			),
			array(
				'key'    => 'cpt_rest',
				'label'  => __( 'Post types in Minn', 'minn-admin' ),
				// A type the owner created that REST will not serve is
				// invisible in Content with nothing to explain why — the
				// failure looks like Minn losing it. Name the types, because
				// "1 post type is hidden" sends people hunting.
				'status' => $hidden_types ? 'warn' : 'pass',
				'goto'   => $hidden_types ? 'posttypes' : '',
				'detail' => $hidden_types
					? sprintf(
						/* translators: 1: how many post types are hidden, 2: their names, comma-separated. */
						_n(
							'%2$s is not exposed over the REST API, so it cannot appear in Content — turn on Show in REST API',
							'%1$s post types are not exposed over the REST API, so they cannot appear in Content (%2$s) — turn on Show in REST API',
							count( $hidden_types ),
							'minn-admin'
						),
						number_format_i18n( count( $hidden_types ) ),
						implode( ', ', array_map( function ( $t ) {
							return $t['label'];
						}, array_slice( $hidden_types, 0, 4 ) ) )
					)
					: __( 'Every post type you created is available to Minn', 'minn-admin' ),
			),
			array(
				'key'    => 'cron',
				'label'  => __( 'Cron', 'minn-admin' ),
				'status' => $cron_overdue > 0 ? 'warn' : 'pass',
				'detail' => $cron_overdue > 0
					/* translators: %s: how many cron events are past their scheduled run time. */
					? sprintf( _n( '%s overdue event — cron may be stalled', '%s overdue events — cron may be stalled', $cron_overdue, 'minn-admin' ), $cron_overdue )
						. ( $cron_disabled ? ' ' . __( '(WP-Cron is disabled; is the system cron running?)', 'minn-admin' ) : '' )
					/* translators: %s: how many cron events are scheduled. */
					: sprintf( _n( '%s scheduled event, none overdue', '%s scheduled events, none overdue', $cron_events, 'minn-admin' ), $cron_events ),
			),
		);

		// Loopback + REST self-checks: core's OWN Site Health tests, each a
		// real HTTP request back to this site (broken loopback silently
		// kills cron, scheduled posts and background updates). Cached 15
		// minutes so the System page doesn't pay two self-requests per load.
		$self = get_transient( 'minn_admin_self_checks' );
		if ( ! is_array( $self ) && empty( $_COOKIE ) ) {
			// CLI/cron context: core's REST test forwards the requester's
			// cookies + nonce, so it would report a FALSE failure here and
			// cache it. Skip the rows rather than poison the transient.
			$self = array();
		} elseif ( ! is_array( $self ) ) {
			$self = array();
			if ( ! class_exists( 'WP_Site_Health' ) ) {
				require_once ABSPATH . 'wp-admin/includes/class-wp-site-health.php';
			}
			try {
				$health = WP_Site_Health::get_instance();
				$loop   = $health->can_perform_loopback();
				$self['loopback'] = array(
					'status'  => isset( $loop->status ) ? (string) $loop->status : 'critical',
					'message' => isset( $loop->message ) ? wp_strip_all_tags( (string) $loop->message ) : '',
				);
				$rest_test    = $health->get_test_rest_availability();
				$self['rest'] = array(
					'status'  => isset( $rest_test['status'] ) ? (string) $rest_test['status'] : 'critical',
					'message' => isset( $rest_test['label'] ) ? wp_strip_all_tags( (string) $rest_test['label'] ) : '',
				);
			} catch ( \Throwable $e ) {
				$self = array();
			}
			set_transient( 'minn_admin_self_checks', $self, 15 * MINUTE_IN_SECONDS );
		}
		$grade = function ( $status ) {
			return 'good' === $status ? 'pass' : ( 'recommended' === $status ? 'warn' : 'fail' );
		};
		if ( isset( $self['loopback'] ) ) {
			$checks[] = array(
				'key'    => 'loopback',
				'label'  => __( 'Loopback requests', 'minn-admin' ),
				'status' => $grade( $self['loopback']['status'] ),
				'detail' => 'good' === $self['loopback']['status']
					? __( 'The site can reach itself (cron and scheduled posts depend on this)', 'minn-admin' )
					: ( $self['loopback']['message'] ? $self['loopback']['message'] : __( 'Loopback requests are failing', 'minn-admin' ) ),
			);
		}
		if ( isset( $self['rest'] ) ) {
			$checks[] = array(
				'key'    => 'rest',
				'label'  => __( 'REST API self-check', 'minn-admin' ),
				'status' => $grade( $self['rest']['status'] ),
				'detail' => 'good' === $self['rest']['status']
					? __( 'The REST API answers external requests (Minn itself rides it)', 'minn-admin' )
					: ( $self['rest']['message'] ? $self['rest']['message'] : __( 'The REST API did not answer', 'minn-admin' ) ),
			);
		}

		// Backups — only when a backup plugin is present to report on.
		// UpdraftPlus first (existing health slot owner); WPvivid when
		// Updraft is not the active reporter.
		$bk_provider = null;
		$bk          = null;
		if ( function_exists( 'minn_admin_updraftplus_active' ) && minn_admin_updraftplus_active() ) {
			$bk_provider = 'UpdraftPlus';
			$bk          = minn_admin_updraft_last();
		} elseif ( function_exists( 'minn_admin_wpvivid_active' ) && minn_admin_wpvivid_active() ) {
			$bk_provider = 'WPvivid';
			$bk          = minn_admin_wpvivid_last();
		}
		if ( $bk_provider ) {
			$age = $bk ? time() - $bk['time'] : null;
			if ( ! $bk ) {
				$bk_status = 'warn';
				/* translators: %s: the backup plugin's name. */
				$bk_detail = sprintf( __( '%s is active but no backup has completed yet', 'minn-admin' ), $bk_provider );
			} elseif ( ! $bk['success'] ) {
				$bk_status = 'fail';
				/* translators: %s: human-readable time since the failed backup (e.g. "3 hours"). */
				$bk_detail = sprintf( __( 'The last backup reported errors (%s ago)', 'minn-admin' ), human_time_diff( $bk['time'] ) );
			} elseif ( $age <= 36 * HOUR_IN_SECONDS ) {
				$bk_status = 'pass';
				/* translators: %s: human-readable time since the last backup (e.g. "3 hours"). */
				$bk_detail = sprintf( __( 'Last backup completed %s ago', 'minn-admin' ), human_time_diff( $bk['time'] ) );
			} elseif ( $age <= 8 * DAY_IN_SECONDS ) {
				$bk_status = 'warn';
				/* translators: %s: human-readable time since the last backup (e.g. "4 days"). */
				$bk_detail = sprintf( __( 'Last backup was %s ago — consider a fresher schedule', 'minn-admin' ), human_time_diff( $bk['time'] ) );
			} else {
				$bk_status = 'fail';
				/* translators: %s: human-readable time since the last backup (e.g. "2 weeks"). */
				$bk_detail = sprintf( __( 'Last backup was %s ago', 'minn-admin' ), human_time_diff( $bk['time'] ) );
			}
			array_splice( $checks, 1, 0, array( array(
				'key'    => 'backups',
				'label'  => __( 'Backups', 'minn-admin' ),
				'status' => $bk_status,
				'detail' => $bk_detail,
			) ) );
		}

		// Site visibility — surfaced high because "the public can't see the
		// site" is one of the loudest things Minn can tell an owner.
		if ( function_exists( 'minn_admin_visibility_check' ) ) {
			$vis = minn_admin_visibility_check();
			if ( is_array( $vis ) ) {
				array_splice( $checks, 1, 0, array( $vis ) );
			}
		}

		// SSL enforcement (Really Simple SSL) — near the HTTPS check.
		if ( function_exists( 'minn_admin_rsssl_check' ) ) {
			$rsssl = minn_admin_rsssl_check();
			if ( is_array( $rsssl ) ) {
				$checks[] = $rsssl;
			}
		}

		// Database hygiene — one summary row for the viewer's Health view
		// (class-minn-admin-db.php). Cached there, so this costs nothing.
		if ( class_exists( 'Minn_Admin_DB' ) ) {
			$db_check = Minn_Admin_DB::system_check();
			if ( $db_check ) {
				$checks[] = $db_check;
			}
		}

		// Security posture — Wordfence firewall + scan rows (adapters/
		// wordfence.php). Appended (not spliced high) since they're informative
		// rather than the loudest thing on the page.
		if ( function_exists( 'minn_admin_wordfence_checks' ) ) {
			foreach ( minn_admin_wordfence_checks() as $wf_check ) {
				$checks[] = $wf_check;
			}
		}

		// Solid Security posture (adapters/solid-security.php), same shape.
		if ( function_exists( 'minn_admin_solid_security_checks' ) ) {
			foreach ( minn_admin_solid_security_checks() as $ss_check ) {
				$checks[] = $ss_check;
			}
		}

		// WPS Hide Login (adapters/wps-hide-login.php): where the login page
		// lives, and a warning while it still answers on the default slug.
		if ( function_exists( 'minn_admin_wps_hide_login_checks' ) ) {
			foreach ( minn_admin_wps_hide_login_checks() as $whl_check ) {
				$checks[] = $whl_check;
			}
		}

		// All-In-One Security posture (adapters/all-in-one-security.php):
		// failed logins, active lockdowns, permanent blocks.
		if ( function_exists( 'minn_admin_aios_checks' ) ) {
			foreach ( minn_admin_aios_checks() as $aios_check ) {
				$checks[] = $aios_check;
			}
		}

		// FluentSMTP connection health (adapters/fluent-smtp.php): their
		// daily check's verdict — a failing mailer connection is silent
		// breakage until the first lost email.
		if ( function_exists( 'minn_admin_fluent_smtp_checks' ) ) {
			foreach ( minn_admin_fluent_smtp_checks() as $fsmtp_check ) {
				$checks[] = $fsmtp_check;
			}
		}

		// Redis Object Cache drop-in + connection (adapters/cache-purge.php).
		// Only renders when the plugin is loaded; complements the generic
		// "Persistent object cache" row with vendor-specific status.
		if ( function_exists( 'minn_admin_redis_object_cache_checks' ) ) {
			foreach ( minn_admin_redis_object_cache_checks() as $redis_check ) {
				$checks[] = $redis_check;
			}
		}

		// SiteGround Speed Optimizer's page and object caching
		// (adapters/cache-purge.php). Only renders when the plugin is loaded.
		if ( function_exists( 'minn_admin_siteground_cache_checks' ) ) {
			foreach ( minn_admin_siteground_cache_checks() as $sg_check ) {
				$checks[] = $sg_check;
			}
		}

		// Licenses — read-only visibility (adapters/licenses.php); the health
		// check only renders when the site has license-wanting components.
		// /system is manage_options, so on multisite this re-export would hand
		// a subsite administrator the network's licensing inventory and the
		// account identities in each note. Defer to the same gate the licenses
		// routes use rather than re-deciding it here.
		$licenses = function_exists( 'minn_admin_licenses' ) && function_exists( 'minn_admin_licenses_can_manage' ) && minn_admin_licenses_can_manage()
			? minn_admin_licenses()
			: null;
		if ( $licenses && ! empty( $licenses['items'] ) ) {
			$sum  = $licenses['summary'];
			$bad  = $sum['expired'] + $sum['invalid'];
			$soft = $sum['missing'] + $sum['unknown'];
			$bits       = array();
			$bit_labels = array(
				/* translators: %s: how many licenses are expired. */
				'expired' => __( '%s expired', 'minn-admin' ),
				/* translators: %s: how many licenses are invalid. */
				'invalid' => __( '%s invalid', 'minn-admin' ),
				/* translators: %s: how many licenses are missing. */
				'missing' => __( '%s missing', 'minn-admin' ),
				/* translators: %s: how many licenses are in an unknown state. */
				'unknown' => __( '%s unknown', 'minn-admin' ),
			);
			foreach ( array( 'expired', 'invalid', 'missing', 'unknown' ) as $k ) {
				if ( $sum[ $k ] ) {
					$bits[] = sprintf( $bit_labels[ $k ], $sum[ $k ] );
				}
			}
			// Denominator = summary total, NOT count(items): read-only core
			// connector rows ride in items but stay out of the summary by
			// design (an AI provider with no key must not tip this check).
			$lic_total = array_sum( $sum );
			$checks[]  = array(
				'key'    => 'licenses',
				'label'  => __( 'Licenses', 'minn-admin' ),
				'goto'   => 'licenses',
				'status' => $bad ? 'fail' : ( $soft ? 'warn' : 'pass' ),
				'detail' => $bits
					/* translators: 1: comma-separated problem counts (e.g. "2 expired, 1 missing"), 2: how many licensed components exist. */
					? sprintf( __( '%1$s of %2$s components; see the Licenses tab', 'minn-admin' ), implode( ', ', $bits ), $lic_total )
					/* translators: %s: how many licensed components exist. */
					: sprintf( __( 'All %s components are licensed or connected', 'minn-admin' ), $lic_total ),
			);
		}

		// Most of this page describes the SERVER and the install, which on
		// multisite every tenant shares and none of them owns: the database
		// connection, the machine's address and kernel, its free disk, the
		// full plugin/theme inventory, whether wp-config is writable. This
		// route is manage_options, which is per site there, so a subsite
		// administrator would read the operator's fingerprint and the exact
		// list of third-party code running on every neighbour. Core draws the
		// same line on its own equivalent screen: Site Health Info sits behind
		// view_site_health_checks, which is granted only to super admins on
		// multisite. Their own site's WordPress and PHP facts stay.
		$network_owner = Minn_Admin::install_owner();

		$groups = array(
			array( 'title' => 'WordPress', 'icon' => 'wp', 'rows' => self::kv_rows( $wordpress ) ),
			array( 'title' => 'PHP', 'icon' => 'php', 'rows' => self::kv_rows( $php ) ),
		);
		if ( $network_owner ) {
			$groups[] = array( 'title' => __( 'Database', 'minn-admin' ), 'icon' => 'database', 'rows' => self::kv_rows( $database ), 'tables' => $top_tables, 'autoload' => $autoload );
			$groups[] = array( 'title' => __( 'Server', 'minn-admin' ), 'icon' => 'server', 'rows' => self::kv_rows( $server ) );
		}

		return rest_ensure_response(
			array(
				'generated'  => current_time( 'c' ),
				'checks'     => $checks,
				'config'     => $network_owner ? self::config_state() : null,
				// The log routes are network-gated on multisite (wp-content's
				// debug.log is shared by every subsite), so don't advertise
				// sources this user's reads would 403 on — an empty list also
				// drops the whole Debug card client-side when the config
				// toggles are super-admin-locked too.
				'logs'       => self::can_read_logs() ? Minn_Admin_Logs::list_payload() : array(),
				'licenses'   => $licenses,
				'extensions' => $network_owner ? self::extensions_manifest() : null,
				// Live registry of everything hooked into Minn, with owner
				// attribution + descriptor-contract problems — the feedback
				// loop for integration authors (class-minn-admin-surfaces.php).
				'integrations' => $network_owner ? Minn_Admin_Surfaces::integrations() : null,
				'groups'     => $groups,
			)
		);
	}

	/**
	 * Installed plugins (active first), must-use plugins, and themes with
	 * versions — the diagnostic manifest a developer pastes into a ticket.
	 */
	/**
	 * OPcache as on, hidden, off or missing. Shared hosts often fence the status
	 * API with opcache.restrict_api (it returns false and warns) or list it in
	 * disable_functions (it doesn't exist at all), so a failed status read is
	 * not proof OPcache is off: the loaded extension and its enable setting
	 * still are. CLI runs answer to opcache.enable_cli instead.
	 */
	private static function opcache_state() {
		$status = function_exists( 'opcache_get_status' ) ? @opcache_get_status( false ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$ini    = 'cli' === PHP_SAPI ? 'opcache.enable_cli' : 'opcache.enable';
		return self::opcache_state_of( $status, extension_loaded( 'Zend OPcache' ), filter_var( ini_get( $ini ), FILTER_VALIDATE_BOOLEAN ) );
	}

	/** The decision behind opcache_state(), apart from the runtime it reads. */
	private static function opcache_state_of( $status, $loaded, $enabled ) {
		if ( is_array( $status ) ) {
			return empty( $status['opcache_enabled'] ) ? 'off' : 'on';
		}
		if ( ! $loaded ) {
			return 'missing';
		}
		return $enabled ? 'hidden' : 'off';
	}

	private static function extensions_manifest() {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$plugins = array();
		foreach ( get_plugins() as $file => $data ) {
			$plugins[] = array(
				'name'    => $data['Name'],
				'version' => $data['Version'] ? $data['Version'] : '—',
				'active'  => in_array( $file, $active, true ),
			);
		}
		usort(
			$plugins,
			function ( $a, $b ) {
				if ( $a['active'] !== $b['active'] ) {
					return $a['active'] ? -1 : 1;
				}
				return strcasecmp( $a['name'], $b['name'] );
			}
		);

		$mu = array();
		foreach ( (array) get_mu_plugins() as $file => $data ) {
			$mu[] = array(
				'name'    => ! empty( $data['Name'] ) ? $data['Name'] : $file,
				'version' => ! empty( $data['Version'] ) ? $data['Version'] : '',
				'active'  => true,
			);
		}

		$current = get_stylesheet();
		$themes  = array();
		foreach ( wp_get_themes() as $slug => $theme ) {
			$parent   = $theme->parent();
			$themes[] = array(
				'name'    => $theme->get( 'Name' ),
				'version' => $theme->get( 'Version' ) ? $theme->get( 'Version' ) : '—',
				'active'  => $slug === $current,
				'parent'  => $parent ? $parent->get( 'Name' ) : '',
			);
		}
		usort(
			$themes,
			function ( $a, $b ) {
				if ( $a['active'] !== $b['active'] ) {
					return $a['active'] ? -1 : 1;
				}
				return strcasecmp( $a['name'], $b['name'] );
			}
		);

		return array(
			'plugins'        => $plugins,
			'active_plugins' => count( array_filter( $plugins, function ( $p ) { return $p['active']; } ) ),
			'mu_plugins'     => $mu,
			'themes'         => $themes,
		);
	}

	/**
	 * The whitelisted, boolean-only wp-config constants Minn will toggle. This
	 * is the ONLY set the write endpoint accepts — never an arbitrary name.
	 */
	private static function debug_constants() {
		return array(
			'WP_DEBUG'         => array( 'label' => __( 'Debug mode', 'minn-admin' ), 'desc' => __( 'Master switch for WordPress debugging.', 'minn-admin' ) ),
			'WP_DEBUG_LOG'     => array( 'label' => __( 'Log to file', 'minn-admin' ), 'desc' => __( 'Write notices and errors to wp-content/debug.log.', 'minn-admin' ) ),
			'WP_DEBUG_DISPLAY' => array( 'label' => __( 'Show errors on screen', 'minn-admin' ), 'desc' => __( 'Render errors in the page. Leave off in production and read the log instead.', 'minn-admin' ) ),
			'SCRIPT_DEBUG'     => array( 'label' => __( 'Unminified assets', 'minn-admin' ), 'desc' => __( 'Load the full-length core and plugin JS/CSS.', 'minn-admin' ) ),
			'SAVEQUERIES'      => array( 'label' => __( 'Log database queries', 'minn-admin' ), 'desc' => __( 'Record every query for inspection — a real performance cost; turn off when done.', 'minn-admin' ) ),
		);
	}

	/** Regex matching a `define( 'NAME', <value> );` line, any quote/spacing. */
	private static function const_pattern( $name ) {
		return "/define\\(\\s*(['\"])" . preg_quote( $name, '/' ) . "\\1\\s*,\\s*[^)]*\\)\\s*;/";
	}

	/**
	 * How wp-config.php defines a constant: 'absent', 'bool' (one literal
	 * true or false, which a switch may rewrite), 'custom' (anything else: a
	 * log file path for WP_DEBUG_LOG, an expression), 'multiple' (defined
	 * more than once in a way that leaves which define wins to the file's
	 * own branches), 'branch' (one define, inside a condition or a
	 * function, so it may not be the one that ran) or 'late' (after the
	 * line that loads wp-settings.php, so it never takes effect). A switch writes only true or false, so it must never
	 * replace a custom value: a private log path would become true and move
	 * the log to the public wp-content/debug.log.
	 *
	 * The kind is that of the very define a write would replace: the one PHP
	 * runs. A commented-out define is not one. A fallback written as
	 * `if ( ! defined( 'NAME' ) ) { define( … ); }` (or `defined( 'NAME' ) ||
	 * define( … )`) at the top of the file, as WP-CLI's wp-config template
	 * has it, never overrides a define above it, so it is passed over when
	 * one comes first, and is the define when it stands alone. Two defines neither of which is such
	 * a fallback (an environment branch), or a fallback ahead of the define,
	 * are 'multiple'. A define this cannot place (a value holding a
	 * parenthesis, a name that is not a plain string, a define inside a
	 * string) is 'custom'.
	 *
	 * @param string $name     Constant name.
	 * @param string $contents wp-config.php source.
	 * @return string
	 */
	public static function config_define_kind( $name, $contents ) {
		return self::config_define_scan( $name, $contents )['kind'];
	}

	/**
	 * config_define_kind() with where the define a switch rewrites sits:
	 * kind, plus that define's offset and length when the kind is 'bool'.
	 *
	 * @param string $name     Constant name.
	 * @param string $contents wp-config.php source.
	 * @return array
	 */
	private static function config_define_scan( $name, $contents ) {
		$contents = (string) $contents;
		$custom   = array( 'kind' => 'custom', 'offset' => null, 'length' => 0 );
		// A bare snippet (no open tag) is read as the code it shows.
		$pad = false === strpos( $contents, '<?' ) ? "<?php\n" : '';
		try {
			$tokens = token_get_all( $pad . $contents );
		} catch ( \Throwable $e ) {
			return $custom;
		}
		$count  = count( $tokens );
		$starts = array();
		$offset = -strlen( $pad );
		foreach ( $tokens as $i => $t ) {
			$starts[ $i ] = $offset;
			$offset      += strlen( is_array( $t ) ? $t[1] : $t );
		}
		$noise = array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT );
		$next  = static function ( $k ) use ( $tokens, $count, $noise ) {
			for ( ++$k; $k < $count; $k++ ) {
				if ( ! ( is_array( $tokens[ $k ] ) && in_array( $tokens[ $k ][0], $noise, true ) ) ) {
					return $k;
				}
			}
			return $count;
		};
		$prev  = static function ( $k ) use ( $tokens, $noise ) {
			for ( --$k; $k >= 0; $k-- ) {
				if ( ! ( is_array( $tokens[ $k ] ) && in_array( $tokens[ $k ][0], $noise, true ) ) ) {
					return $k;
				}
			}
			return -1;
		};
		$is    = static function ( $k, $id, $text = null ) use ( $tokens, $count ) {
			if ( $k < 0 || $k >= $count ) {
				return false;
			}
			$t = $tokens[ $k ];
			if ( is_string( $id ) ) {
				return $t === $id;
			}
			return is_array( $t ) && $t[0] === $id && ( null === $text || 0 === strcasecmp( $t[1], $text ) );
		};
		$named = static function ( $k ) use ( $tokens, $name, $is ) {
			return $is( $k, T_CONSTANT_ENCAPSED_STRING ) && substr( $tokens[ $k ][1], 1, -1 ) === $name;
		};
		// `defined( 'NAME' )` ending at the ')' $k: the index of `defined`, or -1.
		$defined_call = static function ( $k ) use ( $prev, $is, $named ) {
			if ( ! $is( $k, ')' ) ) {
				return -1;
			}
			$k = $prev( $k );
			if ( ! $named( $k ) ) {
				return -1;
			}
			$k = $prev( $k );
			if ( ! $is( $k, '(' ) ) {
				return -1;
			}
			$k = $prev( $k );
			return $is( $k, T_STRING, 'defined' ) ? $k : -1;
		};
		// Where the guard starts when the define starting at $at only runs
		// while NAME is undefined: its `if`, or the `defined()` of a
		// `defined() ||`; -1 otherwise. An elseif is no such guard: it runs
		// only when the branches before it did not.
		$fallback = static function ( $at ) use ( $prev, $is, $defined_call ) {
			$k = $prev( $at );
			if ( $is( $k, T_BOOLEAN_OR ) || $is( $k, T_LOGICAL_OR ) ) {
				return $defined_call( $prev( $k ) );
			}
			if ( $is( $k, '{' ) ) {
				$k = $prev( $k );
			}
			if ( ! $is( $k, ')' ) ) {
				return -1;
			}
			$d = $defined_call( $prev( $k ) );
			if ( $d < 0 ) {
				return -1;
			}
			$k = $prev( $d );
			if ( ! $is( $k, '!' ) ) {
				return -1;
			}
			$k = $prev( $k );
			if ( ! $is( $k, '(' ) ) {
				return -1;
			}
			return $is( $prev( $k ), T_IF ) ? $prev( $k ) : -1;
		};

		// The block depth of every token: braces (an if, else, switch, loop,
		// function, class) and alternative syntax (if: … endif; and the like,
		// opened by the ':' after its header, closed by its end keyword).
		$opens = array();
		foreach ( $tokens as $i => $t ) {
			if ( ! is_array( $t ) || ! in_array( $t[0], array( T_IF, T_WHILE, T_FOR, T_FOREACH, T_SWITCH, T_DECLARE ), true ) ) {
				continue;
			}
			$k = $next( $i );
			if ( ! $is( $k, '(' ) ) {
				continue;
			}
			for ( $level = 0; $k < $count; $k++ ) {
				if ( '(' === $tokens[ $k ] ) {
					++$level;
				} elseif ( ')' === $tokens[ $k ] && 0 === --$level ) {
					break;
				}
			}
			$c = $next( $k );
			if ( $is( $c, ':' ) ) {
				$opens[ $c ] = true;
			}
		}
		$depth_at = array();
		$depth    = 0;
		foreach ( $tokens as $i => $t ) {
			$depth_at[ $i ] = $depth;
			if ( '{' === $t || ( is_array( $t ) && in_array( $t[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) || isset( $opens[ $i ] ) ) {
				++$depth;
			} elseif ( '}' === $t || ( is_array( $t ) && in_array( $t[0], array( T_ENDIF, T_ENDWHILE, T_ENDFOR, T_ENDFOREACH, T_ENDSWITCH, T_ENDDECLARE ), true ) ) ) {
				--$depth;
			}
		}
		// A statement of its own at the top of the file: nothing before it
		// but the end of another statement or block, or the open tag.
		$top = static function ( $k ) use ( $prev, $is, $depth_at ) {
			if ( ! isset( $depth_at[ $k ] ) || 0 !== $depth_at[ $k ] ) {
				return false;
			}
			$before = $prev( $k );
			while ( $is( $before, '@' ) ) {
				$before = $prev( $before );
			}
			return $before < 0 || $is( $before, ';' ) || $is( $before, '}' ) || $is( $before, T_OPEN_TAG );
		};
		// Where wp-config.php loads wp-settings.php: a define after it runs
		// once WordPress has already read the constant (core defines its
		// defaults in wp-settings), so it never takes effect.
		$settings_at = null;
		foreach ( $tokens as $i => $t ) {
			if ( null !== $settings_at || ! is_array( $t ) || ! in_array( $t[0], array( T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE ), true ) ) {
				continue;
			}
			for ( $k = $i + 1; $k < $count && ';' !== $tokens[ $k ] && ! $is( $k, T_CLOSE_TAG ); $k++ ) {
				if ( $is( $k, T_CONSTANT_ENCAPSED_STRING ) && false !== stripos( $tokens[ $k ][1], 'wp-settings.php' ) ) {
					$settings_at = $starts[ $i ];
					break;
				}
			}
		}
		// Every other file wp-config.php loads (a host's file, a local
		// config), in or out of a branch: one that defines the constant
		// before a define here runs leaves that define dead, whatever the
		// values. A path with no string in it could name any file,
		// wp-settings.php too.
		$loads = array();
		foreach ( $tokens as $i => $t ) {
			if ( ! is_array( $t ) || ! in_array( $t[0], array( T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE ), true ) || $starts[ $i ] === $settings_at ) {
				continue;
			}
			$named_path = false;
			for ( $k = $i + 1; $k < $count && ';' !== $tokens[ $k ] && ! $is( $k, T_CLOSE_TAG ); $k++ ) {
				if ( $is( $k, T_CONSTANT_ENCAPSED_STRING ) || $is( $k, T_ENCAPSED_AND_WHITESPACE ) ) {
					$named_path = true;
					break;
				}
			}
			$loads[] = array( $starts[ $i ], $named_path );
		}

		// Every define( 'NAME', … ) PHP would run, and every comment's span.
		// A define inside a block (an if, else, switch, loop, function) or
		// right after a condition runs only sometimes, and so does a guard
		// that is not a statement of its own at the top of the file.
		$real     = array();
		$comments = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$t = $tokens[ $i ];
			if ( ! is_array( $t ) ) {
				continue;
			}
			if ( T_COMMENT === $t[0] || T_DOC_COMMENT === $t[0] ) {
				$comments[] = array( $starts[ $i ], $starts[ $i ] + strlen( $t[1] ) );
				continue;
			}
			// define, or \define (one token from PHP 8), in any letter case.
			$qualified = defined( 'T_NAME_FULLY_QUALIFIED' ) && T_NAME_FULLY_QUALIFIED === $t[0];
			if ( ! ( T_STRING === $t[0] || $qualified ) || 0 !== strcasecmp( ltrim( $t[1], '\\' ), 'define' ) ) {
				continue;
			}
			$at = $i;
			$p  = $prev( $i );
			if ( $is( $p, T_NS_SEPARATOR ) ) {
				$at = $p;
				$p  = $prev( $p );
			}
			// A method, property or declaration named define is not the function.
			$member = array( T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_CONST );
			if ( defined( 'T_NULLSAFE_OBJECT_OPERATOR' ) ) {
				$member[] = T_NULLSAFE_OBJECT_OPERATOR;
			}
			if ( $p >= 0 && is_array( $tokens[ $p ] ) && in_array( $tokens[ $p ][0], $member, true ) ) {
				continue;
			}
			$j = $next( $i );
			if ( ! $is( $j, '(' ) ) {
				continue;
			}
			$j = $next( $j );
			if ( ! $is( $j, T_CONSTANT_ENCAPSED_STRING ) ) {
				// A name that is not a plain string could be this constant.
				return $custom;
			}
			if ( $named( $j ) ) {
				$guard  = $fallback( $at );
				$real[] = array(
					'offset'   => $starts[ $at ],
					'fallback' => $guard >= 0 && $top( $guard ),
					'branch'   => ! $top( $at ),
					'late'     => null !== $settings_at && $starts[ $at ] > $settings_at,
				);
			}
		}

		// The define PHP runs first is the one that holds.
		$plain = array_values( array_filter( $real, static function ( $d ) {
			return ! $d['fallback'];
		} ) );
		if ( count( $plain ) > 1 ) {
			return array( 'kind' => 'multiple', 'offset' => null, 'length' => 0 );
		}
		if ( $plain ) {
			$target = $plain[0];
			foreach ( $real as $d ) {
				if ( $d['fallback'] && $d['offset'] < $target['offset'] ) {
					// A fallback ahead of it would win.
					return array( 'kind' => 'multiple', 'offset' => null, 'length' => 0 );
				}
			}
		} elseif ( count( $real ) > 1 ) {
			return array( 'kind' => 'multiple', 'offset' => null, 'length' => 0 );
		} else {
			$target = $real ? $real[0] : null;
		}
		if ( $target && $target['late'] ) {
			// WordPress has read the constant before this line runs.
			return array( 'kind' => 'late', 'offset' => null, 'length' => 0 );
		}
		if ( $target && ! $target['fallback'] && $target['branch'] ) {
			// It may not be the define that ran, whatever the running value.
			return array( 'kind' => 'branch', 'offset' => null, 'length' => 0 );
		}

		// The pattern must see that same define, and nothing PHP would not
		// run as one (outside a comment).
		preg_match_all( self::const_pattern( $name ), $contents, $m, PREG_OFFSET_CAPTURE );
		$offsets = wp_list_pluck( $real, 'offset' );
		$hit     = null;
		foreach ( $m[0] as $match ) {
			foreach ( $comments as $span ) {
				if ( $match[1] >= $span[0] && $match[1] < $span[1] ) {
					continue 2;
				}
			}
			if ( ! in_array( $match[1], $offsets, true ) ) {
				return $custom;
			}
			if ( $target && $match[1] === $target['offset'] ) {
				$hit = $match;
			}
		}
		if ( ! $target ) {
			return array( 'kind' => 'absent', 'offset' => null, 'length' => 0 );
		}
		$literal = "/^define\\(\\s*(['\"])" . preg_quote( $name, '/' ) . "\\1\\s*,\\s*(true|false)\\s*\\)\\s*;$/i";
		if ( null === $hit || ! preg_match( $literal, $hit[0], $lit ) ) {
			return $custom;
		}
		// What wp-config.php loads ahead of the define (config_define_live()
		// asks whether one of those files defined the constant first).
		$first = array_values( array_filter( $loads, static function ( $load ) use ( $target ) {
			return $load[0] < $target['offset'];
		} ) );
		return array(
			'kind'   => 'bool',
			'offset' => $hit[1],
			'length' => strlen( $hit[0] ),
			'value'  => 'true' === strtolower( $lit[2] ),
			'loads'  => count( $first ),
			'blind'  => in_array( false, array_column( $first, 1 ), true ),
		);
	}

	/**
	 * wp-config.php with a debug switch set: the one literal define of the
	 * constant rewritten in place, or a new define added when the file has
	 * none. A custom value, or a constant defined more than once, is
	 * refused rather than flattened.
	 *
	 * @param string $name     Constant name.
	 * @param bool   $value    The switch.
	 * @param string $contents wp-config.php source.
	 * @return string|WP_Error The new source.
	 */
	public static function config_rewrite( $name, $value, $contents ) {
		$contents = (string) $contents;
		$line     = "define( '" . $name . "', " . ( $value ? 'true' : 'false' ) . ' );';
		$scan     = self::config_define_scan( $name, $contents );
		if ( 'custom' === $scan['kind'] ) {
			/* translators: %s: a wp-config.php constant name, such as WP_DEBUG_LOG. */
			return new WP_Error( 'custom_value', sprintf( __( '%s is set to a custom value in wp-config.php, so it can only be changed there.', 'minn-admin' ), $name ), array( 'status' => 400 ) );
		}
		if ( 'multiple' === $scan['kind'] ) {
			/* translators: %s: a wp-config.php constant name, such as WP_DEBUG_LOG. */
			return new WP_Error( 'defined_twice', sprintf( __( '%s is defined more than once in wp-config.php, so it can only be changed there.', 'minn-admin' ), $name ), array( 'status' => 400 ) );
		}
		if ( 'branch' === $scan['kind'] ) {
			/* translators: %s: a wp-config.php constant name, such as WP_DEBUG_LOG. */
			return new WP_Error( 'in_branch', sprintf( __( '%s is set inside a condition in wp-config.php, so it can only be changed there.', 'minn-admin' ), $name ), array( 'status' => 400 ) );
		}
		if ( 'late' === $scan['kind'] ) {
			/* translators: %s: a wp-config.php constant name, such as WP_DEBUG_LOG. */
			return new WP_Error( 'too_late', sprintf( __( '%s is set after wp-config.php loads WordPress, so it never takes effect; move it above that line in wp-config.php.', 'minn-admin' ), $name ), array( 'status' => 400 ) );
		}
		if ( 'bool' === $scan['kind'] ) {
			return substr_replace( $contents, $line, $scan['offset'], $scan['length'] );
		}
		if ( defined( $name ) ) {
			// Defined elsewhere — a wp-config edit would be a confusing no-op.
			return new WP_Error( 'defined_elsewhere', $name . ' is defined outside wp-config.php, so it can\'t be toggled here.', array( 'status' => 400 ) );
		}
		$marker = "/* That's all, stop editing! Happy publishing. */";
		if ( false !== strpos( $contents, $marker ) ) {
			$new = str_replace( $marker, $line . "\n\n" . $marker, $contents );
		} else {
			// Fall back to just before wp-settings.php loads.
			$new = preg_replace( "/(require_once\\s*\\(?\\s*ABSPATH\\s*\\.\\s*['\"]wp-settings\\.php['\"])/", $line . "\n\n\$1", $contents, 1 );
		}
		if ( null === $new || $new === $contents ) {
			return new WP_Error( 'place_failed', __( 'Could not find a safe place to add the constant.', 'minn-admin' ), array( 'status' => 500 ) );
		}
		return $new;
	}

	/**
	 * Locate the wp-config.php this install actually loads (core's own rule:
	 * ABSPATH first, then one level up when there's no wp-settings.php there).
	 */
	private static function wpconfig_path() {
		if ( file_exists( ABSPATH . 'wp-config.php' ) ) {
			return ABSPATH . 'wp-config.php';
		}
		$up = dirname( ABSPATH ) . '/wp-config.php';
		if ( file_exists( $up ) && ! file_exists( dirname( ABSPATH ) . '/wp-settings.php' ) ) {
			return $up;
		}
		return '';
	}

	/** Where the pre-edit copy of wp-config.php lives (see backup_wpconfig). */
	private static function wpconfig_backup_path( $path ) {
		return dirname( $path ) . '/wp-config-minn-bak.php';
	}

	/**
	 * Copy wp-config.php next to itself, in a form the web server can never
	 * disclose.
	 *
	 * Two properties do the work:
	 *
	 *   1. The name ENDS IN .php, so nginx's `location ~ \.php$` and Apache's
	 *      `<FilesMatch \.php$>` hand it to PHP instead of serving it as static
	 *      text. A `.bak`/`.minn-bak` suffix does not match those rules and is
	 *      served verbatim — DB credentials and the whole salt block, at a
	 *      fixed path published in this plugin's source.
	 *   2. It opens with `<?php exit;`, so on the off chance someone requests
	 *      it, it stops on line 1 rather than defining the DB constants and
	 *      running `require_once ABSPATH . 'wp-settings.php'` the way a bare
	 *      copy would — a copy is otherwise a second, unauthenticated
	 *      WordPress bootstrap.
	 *
	 * Restoring is a manual, emergency-only step: delete that first line and
	 * rename over wp-config.php. The header says so in the file.
	 */
	private static function backup_wpconfig( $path ) {
		$contents = @file_get_contents( $path );
		if ( false === $contents ) {
			return '';
		}
		$header = "<?php exit; /* Minn Admin backup of wp-config.php, taken "
			. gmdate( 'Y-m-d H:i:s' ) . " UTC before a debug-constant edit.\n"
			. "To restore: delete this first line, then rename this file over wp-config.php.\n"
			. "The exit keeps the web server from ever serving these credentials. */ ?>\n";
		$dest = self::wpconfig_backup_path( $path );
		if ( false === file_put_contents( $dest, $header . $contents ) ) {
			return '';
		}
		// Owner-only while it exists. It holds the database password and the
		// full salt block.
		@chmod( $dest, 0600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		return $dest;
	}

	/**
	 * Remove the web-root wp-config backup older versions left behind.
	 *
	 * Up to 0.26.0 every debug-constant toggle wrote `wp-config.php.minn-bak`
	 * next to wp-config.php and never removed it. That name does not end in
	 * .php, so the web server serves it as static text — any install that used
	 * the toggle is still handing out its DB credentials and salts at a fixed,
	 * published path. Sweep it on the settings read (cheap, admin-gated, runs
	 * whenever the System page loads) and again on every write.
	 */
	private static function purge_legacy_wpconfig_backup() {
		$path = self::wpconfig_path();
		if ( ! $path ) {
			return false;
		}
		$legacy = $path . '.minn-bak';
		return file_exists( $legacy ) ? @unlink( $legacy ) : false;
	}

	/**
	 * One debug switch as the System page shows it: its value now, whether
	 * wp-config.php defines it, and whether it is locked, with why:
	 * 'elsewhere' (defined outside wp-config.php, or by a literal there
	 * that is not what WordPress runs with: dead code under an if, a define
	 * something earlier overrides), 'custom', 'multiple', 'branch' or 'late'
	 * (see config_define_kind()).
	 *
	 * @param string $name     Constant name.
	 * @param string $contents wp-config.php source ('' when unreadable).
	 * @return array
	 */
	public static function config_switch( $name, $contents ) {
		$scan    = '' !== (string) $contents ? self::config_define_scan( $name, $contents ) : array( 'kind' => 'absent' );
		$kind    = $scan['kind'];
		$defined = defined( $name );
		if ( 'absent' === $kind ) {
			$lock = $defined ? 'elsewhere' : '';
		} elseif ( 'bool' === $kind ) {
			$lock = self::config_define_live( $name, $scan ) ? '' : 'elsewhere';
		} else {
			$lock = $kind;
		}
		return array(
			'value'     => $defined ? (bool) constant( $name ) : false,
			'in_config' => 'absent' !== $kind,
			'locked'    => '' !== $lock,
			'lock'      => $lock,
		);
	}

	/**
	 * Whether the one literal define config_define_scan() found is the value
	 * WordPress runs with. A literal under a branch that did not run, or
	 * after something that defined the constant first, is not: rewriting it
	 * would change nothing. A file wp-config.php loads ahead of the line, or
	 * one PHP ran before wp-config.php itself (a host's or firewall's
	 * auto_prepend_file), can define it first to the very value the line
	 * holds, which the running value cannot tell apart, so the line counts
	 * as live only when none of those files may define the constant.
	 *
	 * @param string        $name   Constant name.
	 * @param array         $scan   config_define_scan()'s answer, kind 'bool'.
	 * @param string[]|null $loaded The files wp-config.php loaded, or null to ask PHP.
	 * @param string[]|null $before The files PHP ran before wp-config.php, or null to ask PHP.
	 * @return bool
	 */
	private static function config_define_live( $name, array $scan, $loaded = null, $before = null ) {
		if ( ! defined( $name ) || ! isset( $scan['value'] ) || constant( $name ) !== $scan['value'] ) {
			return false;
		}
		if ( ! empty( $scan['blind'] ) ) {
			return false;
		}
		if ( self::config_defined_by_loaded( $name, null === $before ? self::config_files_before() : $before ) ) {
			return false;
		}
		return empty( $scan['loads'] ) || ! self::config_defined_by_loaded( $name, null === $loaded ? self::config_loaded_files() : $loaded );
	}

	/**
	 * The files PHP ran before wp-config.php: the auto_prepend_file php.ini
	 * or .user.ini names and, when PHP lists wp-config.php, every file it
	 * lists ahead of it (what the prepend loaded, the entry script, core's
	 * loader). A prepend that cannot be found here is kept as named, so it
	 * reads as a file that cannot be read. WP-CLI does not list
	 * wp-config.php (see config_loaded_files()), so there the prepend is
	 * all there is.
	 *
	 * @param string[]|null $included What PHP has loaded, or null to ask it.
	 * @param string|null   $prepend  The prepend as ini names it, or null to ask it.
	 * @return string[]
	 */
	private static function config_files_before( $included = null, $prepend = null ) {
		$prepend = (string) ( null === $prepend ? ini_get( 'auto_prepend_file' ) : $prepend );
		$files   = array();
		if ( '' !== $prepend ) {
			$found   = stream_resolve_include_path( $prepend );
			$real    = false === $found ? false : realpath( $found );
			$files[] = false === $real ? $prepend : $real;
		}
		$included = null === $included ? get_included_files() : (array) $included;
		$path     = self::wpconfig_path();
		$config   = $path ? realpath( $path ) : false;
		$at       = false === $config ? false : array_search( $config, $included, true );
		if ( false !== $at ) {
			$files = array_merge( $files, array_slice( $included, 0, $at ) );
		}
		return array_values( array_unique( $files ) );
	}

	/**
	 * The files wp-config.php loaded before WordPress, as PHP lists them
	 * (between wp-config.php and wp-settings.php, what those files loaded
	 * included), or null when that cannot be told: WP-CLI evaluates
	 * wp-config.php's code instead of loading the file, and serves no
	 * System page.
	 *
	 * @return string[]|null
	 */
	private static function config_loaded_files() {
		$path     = self::wpconfig_path();
		$config   = $path ? realpath( $path ) : false;
		$settings = realpath( ABSPATH . 'wp-settings.php' );
		$files    = get_included_files();
		$from     = false === $config ? false : array_search( $config, $files, true );
		$to       = false === $settings ? false : array_search( $settings, $files, true );
		if ( false === $from || false === $to || $to < $from ) {
			return null;
		}
		return array_slice( $files, $from + 1, $to - $from - 1 );
	}

	/**
	 * Whether any of these files may define the constant: a define of it,
	 * a define this cannot name (a loop over a list of settings), or a
	 * const of that name. A file that cannot be read, or is too large to
	 * read (8 MB), counts as one that may. A file with no define and no
	 * mention of the name cannot, however large: a firewall's compiled
	 * rules, loaded before wp-config.php on every request, run to about a
	 * megabyte of defined() checks. A file over $whole is judged by
	 * pattern instead of tokens (a few megabytes of source is hundreds of
	 * megabytes of tokens): any define whose name is not a plain string,
	 * or a define of this name, counts, even inside a comment. With no
	 * list (WP-CLI) the running value is all there is to judge by.
	 *
	 * @param string        $name  Constant name.
	 * @param string[]|null $files Files to read.
	 * @param int           $whole The largest file read token by token, in bytes.
	 * @return bool
	 */
	private static function config_defined_by_loaded( $name, $files, $whole = 524288 ) {
		if ( ! is_array( $files ) ) {
			return false;
		}
		// Whitespace and comments PHP allows between a define and its name.
		$gap = '(?:\s|\/\*.*?\*\/|(?:\/\/|#)[^\n]*\n)*';
		foreach ( $files as $file ) {
			$size = is_readable( (string) $file ) ? filesize( (string) $file ) : false;
			$src  = false !== $size && $size <= 8388608 ? file_get_contents( (string) $file ) : false;
			if ( false === $src ) {
				return true;
			}
			if ( ! preg_match( '/\bdefine\b/i', $src ) && false === strpos( $src, $name ) ) {
				continue;
			}
			if ( preg_match( '/\bconst\s+' . preg_quote( $name, '/' ) . '\b/i', $src ) ) {
				return true;
			}
			if ( $size > $whole ) {
				// A double-quoted name holding a $ or a backslash is built
				// as it runs ("$k", "WP_{$x}"), so it is not a plain string.
				// A pattern that fails to run (false) counts as a match.
				$found = preg_match( '/\bdefine' . $gap . '\(' . $gap . '(?:[^\'"\s]|"[^"]*[$\\\\]|([\'"])' . preg_quote( $name, '/' ) . '\1)/is', $src );
				if ( 0 !== $found ) {
					return true;
				}
				continue;
			}
			if ( 'absent' !== self::config_define_scan( $name, $src )['kind'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether editing wp-config is possible here, and the current state of each
	 * debug constant. A constant defined OUTSIDE wp-config (a mu-plugin, the
	 * host's prepend, even to the value wp-config's own line holds) is
	 * 'locked' — editing wp-config wouldn't change it.
	 */
	private static function config_state() {
		// Clean up the web-root backup older versions left behind (see
		// purge_legacy_wpconfig_backup). This read is admin-gated and runs
		// whenever the System page loads, which is the earliest reliable
		// moment to get the credentials off a public path.
		self::purge_legacy_wpconfig_backup();

		$path       = self::wpconfig_path();
		$writable   = $path && wp_is_writable( $path );
		// DISALLOW_FILE_EDIT counts here too: this endpoint rewrites a PHP file,
		// which is precisely what that directive exists to forbid, and core maps
		// it into edit_files for every other PHP-editing path. edit_files itself
		// is what the save asks, so the switches show to exactly who it answers
		// (a role without it, or a host's file_mod_allowed filter).
		$disallowed = ! Minn_Admin::code_edits_allowed() || ! Minn_Admin::network_owner() || ! current_user_can( 'edit_files' );
		$contents   = ( $path && is_readable( $path ) ) ? (string) file_get_contents( $path ) : '';

		$constants = array();
		foreach ( self::debug_constants() as $name => $meta ) {
			$constants[] = array_merge(
				array(
					'name'  => $name,
					'label' => $meta['label'],
					'desc'  => $meta['desc'],
				),
				self::config_switch( $name, $contents )
			);
		}

		$log_path = self::debug_log_path();
		$log_read = Minn_Admin_Logs::tail_file( $log_path );
		$log      = array(
			'path'       => (string) ( $log_read['path'] ?? '' ),
			'exists'     => ! empty( $log_read['exists'] ),
			'size_human' => (string) ( $log_read['size_human'] ?? '' ),
		);

		return array(
			'editable'   => (bool) ( $writable && ! $disallowed ),
			'writable'   => (bool) $writable,
			'disallowed' => (bool) $disallowed,
			'constants'  => $constants,
			'log'        => $log,
		);
	}

	/**
	 * Set a whitelisted boolean debug constant in wp-config.php. Every write is
	 * gated (writability / DISALLOW_FILE_MODS / multisite super-admin), scoped
	 * to the whitelist, syntax-validated before it touches disk, and preceded
	 * by a backup the web server cannot disclose (see backup_wpconfig).
	 */
	public static function set_config_constant( WP_REST_Request $request ) {
		self::purge_legacy_wpconfig_backup();
		$name  = (string) $request['constant'];
		$value = (bool) $request['value'];

		$consts = self::debug_constants();
		if ( ! isset( $consts[ $name ] ) ) {
			return new WP_Error( 'bad_constant', __( 'That constant is not editable.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		if ( ! Minn_Admin::code_edits_allowed() || ! Minn_Admin::network_owner() ) {
			return new WP_Error( 'forbidden', __( 'File modifications are disabled on this site.', 'minn-admin' ), array( 'status' => 403 ) );
		}
		$path = self::wpconfig_path();
		if ( ! $path || ! wp_is_writable( $path ) ) {
			return new WP_Error( 'not_writable', __( 'wp-config.php is not writable.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		$contents = file_get_contents( $path );
		if ( false === $contents ) {
			return new WP_Error( 'read_failed', __( 'Could not read wp-config.php.', 'minn-admin' ), array( 'status' => 500 ) );
		}

		$scan = self::config_define_scan( $name, $contents );
		if ( 'bool' === $scan['kind'] && ! self::config_define_live( $name, $scan ) ) {
			/* translators: %s: a wp-config.php constant name, such as WP_DEBUG_LOG. */
			return new WP_Error( 'not_live', sprintf( __( 'The %s line in wp-config.php is not the one WordPress runs with, so it can only be changed there.', 'minn-admin' ), $name ), array( 'status' => 400 ) );
		}
		$new = self::config_rewrite( $name, $value, $contents );
		if ( is_wp_error( $new ) ) {
			return $new;
		}

		// Validate the transformed file parses BEFORE writing it. TOKEN_PARSE
		// makes token_get_all throw ParseError on a syntax error (PHP 7+).
		try {
			token_get_all( $new, TOKEN_PARSE );
		} catch ( \ParseError $e ) {
			return new WP_Error( 'parse_error', __( 'The change would break wp-config.php, so it was not saved.', 'minn-admin' ), array( 'status' => 500 ) );
		}

		// Honour the backup's return value: a write that proceeds without a
		// rollback copy is the case the copy exists for.
		$backup = self::backup_wpconfig( $path );
		if ( '' === $backup ) {
			return new WP_Error(
				'minn_backup_failed',
				__( 'Could not write a rollback copy of wp-config.php, so the change was not made.', 'minn-admin' ),
				array( 'status' => 500 )
			);
		}
		$wrote = self::config_write( $path, $new, $contents );
		if ( is_wp_error( $wrote ) && 'write_broken' === $wrote->get_error_code() ) {
			// The rollback copy is all that is left of the original: keep it.
			return new WP_Error(
				'write_broken',
				/* translators: %s: the file name of the kept copy of wp-config.php. */
				sprintf( __( 'wp-config.php did not save completely and could not be put back. A copy of the original is kept as %s.', 'minn-admin' ), basename( self::wpconfig_backup_path( $path ) ) ),
				array( 'status' => 500 )
			);
		}
		self::drop_wpconfig_backup( $path );
		if ( is_wp_error( $wrote ) ) {
			return $wrote;
		}

		return rest_ensure_response(
			array(
				'constant' => $name,
				// The value that will apply on the next request (this one already
				// bootstrapped with the old constant).
				'value'    => $value,
				// Kept for the response's shape: a write that did not land is
				// now an error, so no copy is ever left behind on success.
				'backup'   => '',
			)
		);
	}

	/**
	 * Write wp-config.php and prove it: every byte written, and the same
	 * bytes read back. A write that falls short puts the original back,
	 * proved the same way. Only a write that landed is handed to OPcache, so
	 * the next request runs the new file rather than its cached copy (as
	 * core's own file editors do).
	 *
	 * @param string $path     wp-config.php.
	 * @param string $new      The new source.
	 * @param string $original The source it replaces.
	 * @return true|WP_Error 'write_incomplete' when the original is back,
	 *                       'write_broken' when it could not be put back.
	 */
	public static function config_write( $path, $new, $original ) {
		$put = static function ( $bytes ) use ( $path ) {
			$n = @file_put_contents( $path, $bytes ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			clearstatcache( true, $path );
			return strlen( $bytes ) === $n && @file_get_contents( $path ) === $bytes; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		};
		if ( $put( (string) $new ) ) {
			if ( ! function_exists( 'wp_opcache_invalidate' ) && is_file( ABSPATH . 'wp-admin/includes/file.php' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}
			if ( function_exists( 'wp_opcache_invalidate' ) ) {
				wp_opcache_invalidate( $path, true );
			} elseif ( function_exists( 'opcache_invalidate' ) ) {
				@opcache_invalidate( $path, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
			return true;
		}
		if ( $put( (string) $original ) ) {
			return new WP_Error( 'write_incomplete', __( 'wp-config.php did not save completely, so it was put back as it was. Nothing changed.', 'minn-admin' ), array( 'status' => 500 ) );
		}
		return new WP_Error( 'write_broken', __( 'wp-config.php did not save completely and could not be put back.', 'minn-admin' ), array( 'status' => 500 ) );
	}

	/**
	 * Remove the rollback copy.
	 *
	 * It is a full plaintext copy of DB_USER, DB_PASSWORD and the whole salt
	 * block, at a fixed path published in this plugin's source, inside the web
	 * root. The `<?php exit;` header and the .php name stop a web server
	 * serving it, but host and security-plugin rules that protect credentials
	 * match the literal filename wp-config.php and do not cover this one, so
	 * any local file read or backup archive picks it up. A pre-write rollback
	 * copy has no reason to outlive the write.
	 */
	private static function drop_wpconfig_backup( $path ) {
		$bak = self::wpconfig_backup_path( $path );
		if ( file_exists( $bak ) ) {
			wp_delete_file( $bak );
		}
	}

	/** Turn an ordered assoc array into [{key,value}] rows for the client. */
	private static function kv_rows( array $data ) {
		$rows = array();
		foreach ( $data as $k => $v ) {
			$rows[] = array(
				'key'   => $k,
				'value' => (string) $v,
			);
		}
		return $rows;
	}
}
