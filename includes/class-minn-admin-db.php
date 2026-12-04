<?php
/**
 * Read-only database viewer (docs/native-editors.md, case study 2).
 *
 * Read-only is the product, not a v1 compromise: a database editor bypasses
 * every plugin's invariants (serialized blobs, caches, code-enforced foreign
 * keys) and turns a diagnostic into a foot-gun. No write routes exist here,
 * and none should be added. "I need real SQL" is answered by WP-CLI or
 * Adminer, honestly.
 *
 * LIMIT discipline: totals come from information_schema estimates (or exact
 * counts only when cheap), filtered counts stop at COUNT_CAP, and paging is
 * bounded to the first WINDOW rows of an ordering — narrowing with a filter
 * is the way to reach the tail. This keeps the viewer harmless on the huge
 * tables it is most needed on.
 */

defined( 'ABSPATH' ) || exit;

class Minn_Admin_DB {

	const NS = 'minn-admin/v1';

	// Exact-count threshold: estimates at or under this are cheap to verify.
	const EXACT_MAX = 10000;
	// Filtered counts stop counting here ("10,000+").
	const COUNT_CAP = 10000;
	// Paging is bounded to the first WINDOW rows of the current ordering.
	const WINDOW = 10000;
	// Per-cell byte caps: grid payloads stay light, the row detail is roomy.
	const CELL_CAP_LIST   = 2048;
	const CELL_CAP_DETAIL = 131072;
	// Health checks: a table estimated bigger than this is not scanned at all
	// (the check reports "too large to check cheaply" instead of running).
	const SCAN_MAX_ROWS = 2000000;
	// Fragmentation warns only when free space is both a large SHARE and a
	// large ABSOLUTE amount — either alone is noise.
	const FRAG_SHARE = 0.25;
	const FRAG_MIN   = 52428800;
	// Health results are cached this long so the System page row is free.
	const HEALTH_TTL = 600;

	/** credential_needles(), for one request (rows() and row() start it over). */
	private static $needles = null;

	/** Whether credential_needles() stopped at a cap, so long cells are withheld (shown_cell()). */
	private static $needles_capped = false;

	/** The credentials themselves behind credential_needles(), for the egress fence. */
	private static $credentials = null;

	/** store_table_hidden() answers, by table and viewer, for one request (resolve_table() and tables() start it over). */
	private static $hidden = array();

	/**
	 * A path segment that holds credentials whatever its entries are keyed by:
	 * licences, keys, tokens, secrets, credentials, codes, alone or after a
	 * word (Jetpack's user_tokens, api_keys, purchase_codes, licence_keys).
	 */
	const CREDENTIAL_CONTAINER = '/^(\w+_)?(licen[cs]es?|licen[cs]e_keys?|keys|tokens|secrets|credentials|codes)$/';

	/** A value search reaches at most this many rows while copies are left out. */
	const NEEDLE_COUNT_CAP = 1000;

	/**
	 * Credential columns redacted by table (is_secret_cell()) whose values are
	 * also looked for elsewhere: base => columns.
	 */
	const SECRET_COLUMN_SOURCES = array(
		'woocommerce_api_keys' => array( 'consumer_secret' ),
		'gf_rest_api_keys'     => array( 'consumer_secret' ),
		'wc_webhooks'          => array( 'secret' ),
		'wfls_2fa_secrets'     => array( 'secret' ),
	);

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	public static function register_routes() {
		// On multisite, manage_options is a PER-SITE capability while the
		// database is shared network-wide: wp_users and wp_usermeta are common
		// tables, and every other tenant's wp_N_options sit in the same schema.
		// A subsite administrator reading them would cross a real boundary —
		// they cannot install plugins or edit files here either, which is why
		// the wp-config routes already gate on is_super_admin(). Same floor as
		// the System page it opens from: core's Site Health floor, which on a
		// network takes a super admin.
		$manage = array( 'Minn_Admin_REST', 'can_read_system' );
		register_rest_route(
			self::NS,
			'/db/tables',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'tables' ),
				'permission_callback' => $manage,
			)
		);
		register_rest_route(
			self::NS,
			'/db/health',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'health' ),
				'permission_callback' => $manage,
			)
		);
		register_rest_route(
			self::NS,
			'/db/structure',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'structure' ),
				'permission_callback' => $manage,
			)
		);
		register_rest_route(
			self::NS,
			'/db/rows',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rows' ),
				'permission_callback' => $manage,
			)
		);
		register_rest_route(
			self::NS,
			'/db/row',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'row' ),
				'permission_callback' => $manage,
			)
		);
	}

	/**
	 * All tables in this database, from information_schema metadata only
	 * (never touches the tables themselves). rows is the storage engine's
	 * ESTIMATE — InnoDB is routinely off by 2×, which is fine for a browser.
	 */
	/**
	 * Keep only the tables that belong to THIS site.
	 *
	 * table_index() already encodes the rule (this site's prefix plus the
	 * shared base-prefixed tables); the health checks that ran their own
	 * information_schema queries were the two places not using it.
	 *
	 * @param string[] $names Table names from information_schema.
	 * @return string[]
	 */
	private static function scope_to_site( $names ) {
		$mine = self::site_table_names();
		$out  = array();
		foreach ( (array) $names as $n ) {
			if ( isset( $mine[ strtolower( (string) $n ) ] ) ) {
				$out[] = $n;
			}
		}
		return $out;
	}

	/**
	 * This site's table names as a lookup map (lowercased name => true).
	 *
	 * table_index() returns a LIST of row objects, so it cannot be probed with
	 * isset() directly.
	 *
	 * @return array<string, true>
	 */
	private static function site_table_names() {
		$map = array();
		foreach ( (array) self::table_index() as $t ) {
			$name = is_object( $t ) ? ( $t->name ?? '' ) : (string) $t;
			if ( '' !== $name ) {
				$map[ strtolower( (string) $name ) ] = true;
			}
		}
		return $map;
	}

	/**
	 * This site's tables, largest first, for callers outside the browser.
	 *
	 * Anything reporting on "the database" wants the same scoped set the
	 * browser lists. A caller running its own information_schema query with a
	 * plain prefix LIKE names a neighbouring install's tables, which is the
	 * rule table_index() exists to apply.
	 *
	 * @return object[] Rows carrying name, size and rows_est.
	 */
	public static function site_tables() {
		$rows = (array) self::table_index();
		usort(
			$rows,
			static function ( $a, $b ) {
				return (int) ( $b->size ?? 0 ) <=> (int) ( $a->size ?? 0 );
			}
		);
		return $rows;
	}

	private static function table_index() {
		// Memoized per request: resolve_table() runs once per route call, but
		// a health run resolves many tables back to back.
		static $memo = null;
		if ( null !== $memo ) {
			return $memo;
		}
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT table_name AS name, engine AS engine, table_rows AS rows_est,
					( data_length + index_length ) AS size, data_free AS data_free,
					auto_increment AS auto_increment, table_collation AS collation
				 FROM information_schema.TABLES
				 WHERE table_schema = %s AND table_type = %s
				 ORDER BY table_name ASC',
				DB_NAME,
				'BASE TABLE'
			)
		);
		$rows = is_array( $rows ) ? $rows : array();
		// MySQL 8 returns information_schema columns UPPERCASE unless every
		// one is explicitly aliased; MariaDB returns them as typed. The
		// aliases above force lowercase on both servers, and this fold keeps
		// any future bare column from reading as an undefined property on
		// MySQL (GH #28: engine / data_free / auto_increment warned there
		// while the MariaDB dev stack stayed silent).
		$rows = array_map(
			static function ( $t ) {
				return (object) array_change_key_case( (array) $t, CASE_LOWER );
			},
			$rows
		);

		// Scope to THIS install's own tables — always, not only on networks.
		// On single-site this matters just as much: shared-database hosting
		// (one DB, one prefix per install, the standard cPanel pattern) puts
		// another site's wp2_users — password hashes, reset tokens — in the
		// same schema, and an unscoped list would let a route name it. A
		// subsite only ever sees its own tables plus the truly shared ones.
		// ($wpdb->prefix is the CURRENT site's; base_prefix covers shared;
		// on single-site the two are equal.)
		$own  = strtolower( $wpdb->prefix );
		$base = strtolower( $wpdb->base_prefix );

		// A neighbour whose prefix EXTENDS ours passes a plain prefix test:
		// wp_ matches wp_staging_ and wp_blog2_ just as happily as wp_posts.
		// The wp_N_ rule below catches the multisite shape and nothing else,
		// so on shared-database hosting another install's users table was
		// listable. Let the schema name its own neighbours instead.
		//
		// Requiring options AND posts AND postmeta missed a co-tenant that had
		// lost one of them — a half-removed install, or one whose postmeta was
		// renamed — and its users table was admitted. The signal set is wider
		// now and the bar is TWO distinct core-shaped tables under one prefix:
		// a real install always has many, while a plugin's own table is
		// normally alone under its prefix (wp_myplugin_options stays visible).
		// Getting this wrong in the shy direction hides one row from a
		// diagnostics viewer; getting it wrong in the other direction shows a
		// neighbour's password hashes.
		$suffixes = array( 'options', 'posts', 'postmeta', 'users', 'usermeta', 'comments', 'commentmeta', 'terms', 'termmeta', 'term_taxonomy' );
		$needed   = 2;
		$seen     = array();
		foreach ( $rows as $t ) {
			$name = strtolower( (string) $t->name );
			foreach ( $suffixes as $suffix ) {
				$len = strlen( $name ) - strlen( $suffix );
				// Measure against the BASE prefix, which is what the admit
				// branch below tests. Measuring against this site's own prefix
				// missed every neighbour whose prefix is shorter than it: on a
				// network at wp_12_, a wp_x_ install never became a candidate
				// and its users table was admitted as a base-prefixed table.
				if ( $len < strlen( $base ) || substr( $name, $len ) !== $suffix ) {
					continue;
				}
				$candidate = substr( $name, 0, $len );
				// Our own prefixes are not neighbours: $own is this site's, and
				// the base prefix carries the shared and main-site tables.
				if ( $candidate === $own || $candidate === $base ) {
					continue;
				}
				$seen[ $candidate ][ $suffix ] = true;
			}
		}
		$foreign = array();
		foreach ( $seen as $candidate => $found ) {
			if ( count( $found ) >= $needed ) {
				$foreign[] = $candidate;
			}
		}

		$rows = array_values(
			array_filter(
				$rows,
				function ( $t ) use ( $own, $base, $foreign ) {
					$name = strtolower( (string) $t->name );
					foreach ( $foreign as $prefix ) {
						if ( 0 === strpos( $name, $prefix ) ) {
							// A neighbour's prefix can be the START of ours: a
							// site at wp_12_ beside one at wp_1 matches here on
							// every one of its own tables, and this runs before
							// the branch that admits them, so all of them would
							// vanish. Exempt our own tables in exactly that
							// case and no other.
							//
							// The exemption has to test all three parts. Asking
							// only whether the table starts with our prefix is
							// the same question as the admit branch below, and
							// on single-site (where our prefix IS the base
							// prefix) it is true of every neighbour that
							// extends it — which is every neighbour this rule
							// exists to catch, so the whole check collapsed and
							// a co-tenant's users table came back in with our
							// own. Our prefix must be strictly longer than the
							// neighbour's AND begin with it before the table's
							// own prefix means anything.
							if ( strlen( $own ) > strlen( $prefix )
								&& 0 === strpos( $own, $prefix )
								&& 0 === strpos( $name, $own ) ) {
								continue;
							}
							return false;
						}
					}
					if ( 0 === strpos( $name, $own ) ) {
						return true;
					}
					// Base-prefixed tables are shared only when they are
					// not some OTHER site's wp_N_ table.
					return 0 === strpos( $name, $base )
						&& ! preg_match( '/^' . preg_quote( $base, '/' ) . '\d+_/', $name );
				}
			)
		);

		$memo = $rows;
		return $memo;
	}

	/**
	 * Resolve an untrusted table name against the live table list. The
	 * CANONICAL name from information_schema is what gets interpolated
	 * (backtick-quoted) into SQL — user input never reaches a query as an
	 * identifier. Case-insensitive match (rule: macOS/case-folding MySQL
	 * report names in drifting case).
	 */
	private static function resolve_table( $name ) {
		self::$hidden = array();
		foreach ( self::table_index() as $t ) {
			if ( 0 === strcasecmp( (string) $t->name, (string) $name ) ) {
				return self::store_table_hidden( $t->name ) ? null : $t;
			}
		}
		return null;
	}

	/**
	 * Whether a table's own plugin keeps the viewer out of it, so the browser
	 * leaves it out of the list and answers 404 for it, as that plugin's own
	 * screen and Minn's view of it refuse. A role can hold the System page's
	 * caps and still be refused there: WooCommerce without
	 * manage_woocommerce, an activity log set to "only me", a gift card
	 * plugin whose privilege an agency raised. Three sources, any of which
	 * refuses: WooCommerce's rule, the gate and scope each kernel resource
	 * declares for the tables it reads (Minn_Admin_Kernel::table_refused()),
	 * and the logs and stores whose rule lives outside those declarations
	 * (viewer_refused()). Asked whether or not the plugin is active, since
	 * its tables outlive it.
	 *
	 * @param string $table Table name as resolved (prefix included).
	 * @return bool
	 */
	private static function store_table_hidden( $table ) {
		$key = strtolower( (string) $table ) . '|' . get_current_user_id();
		if ( ! isset( self::$hidden[ $key ] ) ) {
			self::$hidden[ $key ] = self::woocommerce_hidden( $table )
				|| ( class_exists( 'Minn_Admin_Kernel' ) && Minn_Admin_Kernel::table_refused( $table ) )
				|| self::viewer_refused( $table );
		}
		return self::$hidden[ $key ];
	}

	/**
	 * Whether a table is WooCommerce's own and the viewer is someone
	 * WooCommerce keeps out of it. Its tables hold orders, addresses,
	 * sessions and customer records, and its logs when they are kept in the
	 * database, and a role can hold the System page's caps without
	 * manage_woocommerce: the log viewer leaves WooCommerce's channels out
	 * for that role (Minn_Admin_Logs), so the browser leaves these out too.
	 * Asked of copies under any leading word or separator (wp_bak_wc_orders,
	 * wp_old_woocommerce_log, wp_wp_wc_order_addresses, wp_woocommerce-log).
	 *
	 * @param string $table Table name as resolved (prefix included).
	 * @return bool
	 */
	private static function woocommerce_hidden( $table ) {
		if ( current_user_can( 'manage_woocommerce' ) ) {
			return false;
		}
		$base = self::secret_base( $table );
		if ( in_array( $base, self::WPDISCUZ_TABLES, true ) ) {
			return false;
		}
		return false !== strpos( $base, 'woocommerce' ) || (bool) preg_match( '/(^|[^a-z])wc([^a-z]|$)/', $base );
	}

	/**
	 * wpDiscuz's own tables, which it names with WooCommerce's wc_ prefix
	 * (votes, phrases, subscriptions, follows, feedback forms, ratings, the
	 * avatar cache, and its Report & Flagging and Online Users add-ons'
	 * tables). A copy of one is left to the rule above.
	 */
	const WPDISCUZ_TABLES = array( 'wc_users_voted', 'wc_phrases', 'wc_comments_subscription', 'wc_follow_users', 'wc_feedback_forms', 'wc_users_rated', 'wc_avatars_cache', 'wc_flagged', 'wc_online_users' );

	/**
	 * Logs, entries and stores whose plugin keeps viewers out by its own
	 * rule, for the tables no kernel resource declares whole: every table
	 * under the plugin's own name (its meta, context and other tables, a copy
	 * under any leading word), asked through the helper Minn's adapter for
	 * that plugin uses, the plugin's own capability (cap:), or a rule of this
	 * class's own (self::). Pattern on the base name => rule; a helper that
	 * is not there refuses. Stream's names are too common a word to match
	 * inside another name, so its tables are known by their columns
	 * (stream_table()).
	 */
	const VIEWER_RULES = array(
		'/(^|[^a-z0-9])wsal_/'             => 'minn_admin_wsal_can_view',
		'/(^|[^a-z0-9])simple_history/'    => 'self::simple_history_admits',
		'/(^|[^a-z0-9])aryo_activity_log/' => 'self::aryo_admits',
		'/(^|[^a-z0-9])pimwick_gift_card/' => 'minn_admin_pwgc_can',
		'/(^|[^a-z0-9])wpml_mails/'        => 'minn_admin_wpml_can',
		// Gravity Forms' entries, their meta and notes, saved drafts, the
		// payment add-ons' transactions and callbacks for those entries, and
		// the pre-2.3 tables a migration leaves behind.
		'/(^|[^a-z0-9])(gf_entry|gf_draft_submissions|gf_addon_payment_(transaction|callback)|rg_lead|rg_incomplete_submissions)/' => 'self::gravity_forms_admits',
		'/(^|[^a-z0-9])burst_/'            => 'cap:view_burst_statistics',
		'/(^|[^a-z0-9])koko_analytics_/'   => 'cap:view_koko_analytics',
		// WP Statistics' own tables by name (Burst's statistics_searches is
		// not one of them).
		'/(^|[^a-z0-9])statistics_(visitor|visit|exclusions|pages|historical|summary_totals|events|ar_outbox|campaigns|goals|useronline|search)([^a-z0-9]|$)/' => 'self::wp_statistics_admits',
		'/(^|[^a-z0-9])independent_analytics_/' => 'self::independent_analytics_admits',
		'/(^|[^a-z0-9])matomo_/'           => 'self::matomo_admits',
		'/(^|[^a-z0-9])analytics_wp_/'     => 'self::analyticswp_admits',
		'/(^|[^a-z0-9])rank_math_404_logs/' => 'cap:rank_math_404_monitor',
		'/(^|[^a-z0-9])rank_math_analytics_/' => 'cap:rank_math_analytics',
		// Redirection keeps its logs and its 404s each behind a capability
		// of their own, beyond its plugin role.
		'/(^|[^a-z0-9])redirection_logs/'  => 'minn_admin_redirection_can_logs',
		'/(^|[^a-z0-9])redirection_404/'   => 'minn_admin_redirection_can_404',
		'/(^|[^a-z0-9])itsec_/'            => 'minn_admin_solid_security_can',
	);

	/**
	 * Whether a VIEWER_RULES plugin, or Stream, keeps the viewer out of this
	 * table.
	 *
	 * @param string $table Table name as resolved (prefix included).
	 * @return bool
	 */
	private static function viewer_refused( $table ) {
		$base  = self::secret_base( $table );
		$rules = self::VIEWER_RULES;
		if ( self::stream_table( $table ) ) {
			$rules['/./'] = 'minn_admin_stream_can';
		}
		foreach ( $rules as $pattern => $admits ) {
			if ( ! preg_match( $pattern, $base ) ) {
				continue;
			}
			try {
				if ( 0 === strpos( $admits, 'self::' ) ) {
					$method = substr( $admits, 6 );
					$yes    = true === self::$method();
				} elseif ( 0 === strpos( $admits, 'cap:' ) ) {
					$yes = current_user_can( substr( $admits, 4 ) );
				} else {
					$yes = function_exists( $admits ) && true === call_user_func( $admits );
				}
			} catch ( \Throwable $e ) {
				$yes = false;
			}
			if ( ! $yes ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a table is Stream's, or a copy of one: its own two names, a
	 * records table by the columns only Stream's carries together (connector,
	 * context, action: the records table, and its pre-3.0 context table), or
	 * a meta table by Stream's meta columns under a name holding "stream".
	 * The columns come from information_schema once per request, narrowed to
	 * this install's tables and to the columns asked about.
	 *
	 * @param string $table Table name as resolved (prefix included).
	 * @return bool
	 */
	private static function stream_table( $table ) {
		global $wpdb;
		static $shapes = null;
		$base = self::secret_base( $table );
		if ( 'stream' === $base || 'stream_meta' === $base ) {
			return true;
		}
		if ( null === $shapes ) {
			// Two narrow reads, once a request: the tables carrying one of the
			// two rare columns, then only those tables' other columns.
			$shapes = array();
			$like   = $wpdb->esc_like( $wpdb->base_prefix ) . '%';
			$found  = $wpdb->get_col(
				$wpdb->prepare(
					'SELECT DISTINCT table_name FROM information_schema.COLUMNS
					 WHERE table_schema = %s AND table_name LIKE %s AND column_name IN ( %s, %s )',
					DB_NAME,
					$like,
					'connector',
					'record_id'
				)
			);
			$found  = array_values( array_filter( array_map( 'strval', (array) $found ), 'strlen' ) );
			if ( $found ) {
				$in   = implode( ', ', array_fill( 0, count( $found ), '%s' ) );
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is placeholders only.
						"SELECT table_name AS t, LOWER( column_name ) AS c FROM information_schema.COLUMNS
						 WHERE table_schema = %s AND table_name IN ( {$in} ) AND column_name IN ( %s, %s, %s, %s, %s, %s )",
						array_merge( array( DB_NAME ), $found, array( 'connector', 'context', 'action', 'record_id', 'meta_key', 'meta_value' ) )
					)
				);
				foreach ( (array) $rows as $r ) {
					$r                                 = array_change_key_case( (array) $r, CASE_LOWER );
					$shapes[ strtolower( $r['t'] ) ][] = $r['c'];
				}
			}
		}
		$cols = $shapes[ strtolower( (string) $table ) ] ?? array();
		return ! array_diff( array( 'connector', 'context', 'action' ), $cols )
			|| ( ! array_diff( array( 'record_id', 'meta_key', 'meta_value' ), $cols ) && (bool) preg_match( '/(^|[^a-z0-9])stream([^a-z0-9]|$)/', $base ) );
	}

	/**
	 * Gravity Forms shows its entries to whoever holds its view-entries
	 * capability or full access, asked as Minn's own entries view asks.
	 *
	 * @return bool
	 */
	private static function gravity_forms_admits() {
		$caps = array( 'gravityforms_view_entries', 'gform_full_access' );
		if ( class_exists( 'GFCommon' ) && method_exists( 'GFCommon', 'current_user_can_any' ) ) {
			return (bool) GFCommon::current_user_can_any( $caps );
		}
		foreach ( $caps as $cap ) {
			if ( current_user_can( $cap ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * WP Statistics shows its reports to whoever holds the capability its
	 * read_capability setting names (manage_options unless changed), asked
	 * as Minn's own traffic card asks it, and read from its stored settings
	 * when the plugin is not loaded.
	 *
	 * @return bool
	 */
	private static function wp_statistics_admits() {
		if ( defined( 'WP_STATISTICS_VERSION' ) && function_exists( 'minn_admin_wps_ready' ) ) {
			return true === minn_admin_wps_ready();
		}
		$stored = get_option( 'wp_statistics' );
		$cap    = is_array( $stored ) && is_string( $stored['read_capability'] ?? null ) && '' !== $stored['read_capability'] ? $stored['read_capability'] : 'manage_options';
		return current_user_can( $cap );
	}

	/**
	 * Independent Analytics shows its reports to the administrator role (or
	 * setup_network) and to a role it granted read-only or full access; its
	 * authored-posts tier sees only its own posts' rows, so not these tables
	 * whole. Asked as Minn's own traffic card asks it, and by the same rule
	 * from the capabilities its grants left on roles when it is not loaded.
	 *
	 * @return bool
	 */
	private static function independent_analytics_admits() {
		if ( class_exists( '\\IAWP\\Capability_Manager' ) && function_exists( 'minn_admin_iawp_ready' ) ) {
			return true === minn_admin_iawp_ready();
		}
		return current_user_can( 'setup_network' ) || in_array( 'administrator', (array) wp_get_current_user()->roles, true )
			|| current_user_can( 'iawp_read_only_access' ) || current_user_can( 'iawp_full_access' );
	}

	/**
	 * Matomo shows its reports to whoever holds view_matomo, which its own
	 * filter grants a site's administrators (its super users) and the roles
	 * its access settings name. With the plugin gone that filter is too, so
	 * its super-user rule is asked as it asks it: the administrator role, or
	 * a super admin on a network.
	 *
	 * @return bool
	 */
	private static function matomo_admits() {
		if ( current_user_can( 'view_matomo' ) ) {
			return true;
		}
		return ! class_exists( '\\WpMatomo\\Capabilities' )
			&& ( current_user_can( 'administrator' ) || ( is_multisite() && is_super_admin() ) );
	}

	/**
	 * AnalyticsWP decides access in its own page from a role allowlist, and
	 * Minn's own traffic card asks its resolver with none, which admits only
	 * a super admin (on a single site, whoever may delete users), above the
	 * manage_options floor. Asked here the same way without the resolver,
	 * which keeps its first answer for the whole request.
	 *
	 * @return bool
	 */
	private static function analyticswp_admits() {
		return is_super_admin() && current_user_can( 'manage_options' );
	}

	/**
	 * Simple History shows its log only to whoever its stealth mode lets see
	 * the screen, and each logger's events only to whoever may read that
	 * logger (the user logger asks edit_users). Its tables hold every
	 * logger's events, so they are shown only to a viewer who passes the
	 * first and may read every logger it runs.
	 *
	 * @return bool
	 */
	private static function simple_history_admits() {
		if ( ! function_exists( 'minn_admin_simple_history_can' ) || ! function_exists( 'minn_admin_simple_history_loggers' )
			|| ! minn_admin_simple_history_can() ) {
			return false;
		}
		$readable = minn_admin_simple_history_loggers();
		if ( null === $readable || ! method_exists( '\\Simple_History\\Simple_History', 'get_instance' ) ) {
			return false;
		}
		$sh = \Simple_History\Simple_History::get_instance();
		if ( ! method_exists( $sh, 'get_instantiated_loggers' ) ) {
			return false;
		}
		foreach ( (array) $sh->get_instantiated_loggers() as $logger ) {
			$slug = isset( $logger['instance'] ) && is_object( $logger['instance'] ) && method_exists( $logger['instance'], 'get_slug' )
				? (string) $logger['instance']->get_slug() : '';
			if ( '' === $slug || ! in_array( $slug, $readable, true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Activity Log (Aryo) shows each viewer the rows its role scoping admits
	 * (minn_admin_aryo_scope(), the rule its own query applies): the object
	 * types the viewer's capabilities cover, and the actors whose role theirs
	 * outranks. The table is shown only to a viewer whose scope is all of it,
	 * the scope Aryo gives the accounts it lets see everything (super admins,
	 * view_all_aryo_activity_log), asked the same way: the adapter's own
	 * answer, which the kernel asks of its resource too.
	 *
	 * @return bool
	 */
	private static function aryo_admits() {
		return function_exists( 'minn_admin_aryo_can_view' ) && function_exists( 'minn_admin_aryo_sees_all' )
			&& minn_admin_aryo_can_view() && true === minn_admin_aryo_sees_all();
	}

	private static function quote_ident( $name ) {
		return '`' . str_replace( '`', '``', $name ) . '`';
	}

	/**
	 * Column metadata for a resolved table. Returns array of
	 * { name, type, nullable, key, extra, default, collation, comment } plus
	 * the primary-key column list.
	 */
	private static function columns_of( $table ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- identifier from the information_schema whitelist, backtick-quoted.
		$raw     = $wpdb->get_results( 'SHOW FULL COLUMNS FROM ' . self::quote_ident( $table ) );
		$columns = array();
		$primary = array();
		foreach ( (array) $raw as $c ) {
			$columns[] = array(
				'name'      => $c->Field,
				'type'      => $c->Type,
				'nullable'  => 'YES' === $c->Null,
				'key'       => $c->Key,
				'extra'     => $c->Extra,
				'default'   => $c->Default,
				'collation' => $c->Collation,
				'comment'   => (string) $c->Comment,
			);
			if ( 'PRI' === $c->Key ) {
				$primary[] = $c->Field;
			}
		}
		return array( $columns, $primary );
	}

	/**
	 * Index metadata for a resolved table, grouped by index name and ordered
	 * PRIMARY first. Cardinality is the optimizer's ESTIMATE (same caveat as
	 * table_rows). Metadata only: never reads the table itself.
	 */
	private static function indexes_of( $table ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- identifier from the information_schema whitelist, backtick-quoted.
		$raw     = $wpdb->get_results( 'SHOW INDEX FROM ' . self::quote_ident( $table ) );
		$indexes = array();
		foreach ( (array) $raw as $i ) {
			$name = (string) $i->Key_name;
			if ( ! isset( $indexes[ $name ] ) ) {
				$indexes[ $name ] = array(
					'name'        => $name,
					'unique'      => '0' === (string) $i->Non_unique,
					'type'        => (string) $i->Index_type,
					'cardinality' => (int) $i->Cardinality,
					'columns'     => array(),
				);
			}
			// Sub_part is the prefix length on a partial index (meta_key(191)).
			$indexes[ $name ]['columns'][ (int) $i->Seq_in_index ] = $i->Column_name
				. ( null === $i->Sub_part ? '' : '(' . (int) $i->Sub_part . ')' );
		}
		foreach ( $indexes as &$index ) {
			ksort( $index['columns'] );
			$index['columns'] = array_values( $index['columns'] );
		}
		unset( $index );
		$primary = isset( $indexes['PRIMARY'] ) ? array( $indexes['PRIMARY'] ) : array();
		unset( $indexes['PRIMARY'] );
		return array_merge( $primary, array_values( $indexes ) );
	}

	/**
	 * Columns whose value is a credential rather than data: password hashes,
	 * pending reset keys, login session tokens, application-password hashes
	 * and REST consumer secrets. The browser is read-only and admin-only, but
	 * a page of these is still an offline-cracking export nobody needs on
	 * screen. Emits { redacted, bytes } so the cell says what it is holding.
	 *
	 * @param string   $table Table name as resolved (prefix included).
	 * @param string   $col   Column name.
	 * @param string[] $row   The row keyed by column name (for meta_key).
	 * @return bool
	 */
	private static function is_secret_cell( $table, $col, $row ) {
		$base = self::secret_base( $table );
		if ( 'users' === $base ) {
			return in_array( $col, array( 'user_pass', 'user_activation_key' ), true );
		}
		$keyed = self::keyed_secret( $table, $col );
		if ( $keyed ) {
			// A copy that kept the value column but not the key column cannot
			// say which of its rows are credentials, so none of them prints.
			if ( $row && ! array_key_exists( $keyed[0], $row ) ) {
				return true;
			}
			$key = isset( $row[ $keyed[0] ] ) ? (string) $row[ $keyed[0] ] : '';
			return self::keyed_match( $key, $keyed );
		}
		// A column an adapter declares (minn_admin_secrets()), in its table
		// or a copy of it.
		foreach ( Minn_Admin_Kernel_Secrets::columns() as $declared => $cols ) {
			if ( false !== strpos( $base, $declared ) && in_array( strtolower( $col ), array_map( 'strtolower', $cols ), true ) ) {
				return true;
			}
		}
		if ( 'woocommerce_api_keys' === $base ) {
			return in_array( $col, array( 'consumer_key', 'consumer_secret' ), true );
		}
		// Gravity Forms hashes the key but keeps the REST API secret in
		// plain text, the same pair WooCommerce's table holds.
		if ( 'gf_rest_api_keys' === $base ) {
			return 'consumer_secret' === $col;
		}
		// Webhook signing secrets, Wordfence 2FA seeds/recovery codes and multisite signup
		// activation keys are credentials the same way.
		if ( 'wc_webhooks' === $base ) {
			return 'secret' === $col;
		}
		// The TOTP seed and the raw recovery codes (each bypasses 2FA once),
		// in the live table or a copy of it (wp_wfls_2fa_secrets_old), where
		// a binary cell would otherwise print as hex.
		if ( false !== strpos( $base, 'wfls_2fa_secrets' ) ) {
			return in_array( $col, array( 'secret', 'recovery' ), true );
		}
		if ( 'signups' === $base ) {
			return 'activation_key' === $col;
		}
		// OttoKit's retry writes its SaaS bearer token into the logged
		// request's headers (its own screen and Minn's OttoKit view drop them),
		// and a copy of the log keeps it.
		if ( false !== strpos( $base, 'suretriggers_webhook_requests' ) ) {
			return 'request_data' === $col;
		}
		// SearchWP's index keeps search terms in a column called token, and
		// Search & Filter its style tokens (spacing, colours) in one called
		// tokens.
		if ( ( 0 === strpos( $base, 'searchwp' ) && 'token' === strtolower( $col ) )
			|| ( 'search_filter_styles' === $base && 'tokens' === strtolower( $col ) ) ) {
			return false;
		}
		return self::secret_column_name( $col );
	}

	/**
	 * Whether a column's NAME says it holds a credential, in any table. A
	 * vendor's own accounts or API-key table keeps password hashes, reset
	 * tokens and API secrets that no list above can know about (ACPT's
	 * api_secret, LatePoint's password and account_nonse, Amelia's
	 * password_hash and calendar tokens, a wp_users_backup copy's user_pass).
	 * camelCase names count word by word; a column that only describes one
	 * (token_expires, secret_id, password_hint) does not.
	 *
	 * @param string $col Column name.
	 * @return bool
	 */
	private static function secret_column_name( $col ) {
		$n = strtolower( preg_replace( '/([a-z0-9])([A-Z])/', '$1_$2', (string) $col ) );
		if ( preg_match( '/_(id|ids|count|type|status|at|date|time|expires|expiry|expiration|length|name|label|hint|created|updated|modified|used|action|method)$/', $n ) ) {
			return false;
		}
		// Token counts (AI usage, design tokens), not tokens.
		if ( preg_match( '/(^|_)(prompt|completion|total|num|max|min|input|output|remaining|cached|reasoning|design)_tokens$/', $n ) ) {
			return false;
		}
		// A private key under any arrangement of the two words: MainWP's
		// privkey, UpdraftCentral's key_local_private.
		if ( preg_match( '/(^|_)priv(ate)?_?keys?(_|$)/', $n )
			|| ( preg_match( '/(^|_)priv(ate)?(_|$)/', $n ) && preg_match( '/(^|_)keys?(_|$)/', $n ) ) ) {
			return true;
		}
		return (bool) preg_match( '/(^|_)(pass|passwd|passwords?|passphrases?|pwd|secrets?|tokens?|nonces?|nonse|salts?|api_?keys?|licen[cs]e_?keys?|secret_?keys?|access_?keys?|auth_?keys?|consumer_?keys?|activation_?keys?|client_?secrets?|access_?tokens?|refresh_?tokens?)(_|$)/', $n );
	}

	/**
	 * A table's name without its site prefix, lowercased (case-folding MySQL
	 * setups report wp_wfconfig for Wordfence's wfConfig). The user tables
	 * answer 'users' / 'usermeta' whatever CUSTOM_USER_TABLE named them.
	 */
	private static function secret_base( $table ) {
		global $wpdb;
		if ( 0 === strcasecmp( $table, $wpdb->users ) ) {
			return 'users';
		}
		if ( 0 === strcasecmp( $table, $wpdb->usermeta ) ) {
			return 'usermeta';
		}
		$base = $table;
		foreach ( array_unique( array( $wpdb->prefix, $wpdb->base_prefix ) ) as $prefix ) {
			// Case-blind, as table_index() matches: a case-folding server
			// reports an upper-case prefix's tables in lower case.
			if ( '' !== $prefix && 0 === stripos( $base, $prefix ) ) {
				$base = substr( $base, strlen( $prefix ) );
				break;
			}
		}
		// A multisite blog prefix (wp_3_) leaves the numeric part behind.
		return strtolower( preg_replace( '/^\d+_/', '', $base ) );
	}

	/**
	 * Key/value tables where only SOME rows hold a credential: base =>
	 * { value column, key column, secret keys }.
	 */
	const KEYED_SECRETS = array(
		'usermeta'      => array( 'meta_value', 'meta_key', self::SECRET_USERMETA_KEYS ),
		// Core's keys and salts when they live in the database, not wp-config,
		// and the option rows that hold another vendor's credentials.
		'options'       => array( 'option_value', 'option_name', self::SECRET_OPTION_KEYS ),
		// The network's options. wp_salt() reads its salts from here on
		// multisite, and a network-activated vendor keeps here (through
		// get_site_option) the same credential rows it keeps in options on a
		// single site, so the two tables share one list: keyed_secret() hands
		// both secret_option_names().
		'sitemeta'      => array( 'meta_value', 'meta_key', self::SECRET_OPTION_KEYS ),
		// Licence rows the Licences screen reads outside the options table
		// (minn_admin_license_secret_options() covers the ones inside it):
		// Search & Filter Pro keeps its key in its own table, Brizy Pro in
		// a post's meta.
		'search_filter_options' => array( 'value', 'name', array( 'license-data' ) ),
		'postmeta'      => array( 'meta_value', 'meta_key', array( 'brizy-license-key' ) ),
		// Wordfence Login Security: remembered-device cookie keys (whoever
		// holds them can mark any user as past 2FA) and the reCAPTCHA secret.
		'wfls_settings' => array( 'value', 'name', array( 'shared-hash-secret', 'shared-symmetric-secret', 'recaptcha-secret' ) ),
		// Wordfence: the Central connection's keys and tokens, and the key
		// its encrypted settings are sealed with.
		'wfconfig'      => array( 'val', 'name', array( 'apiKey', 'longEncKey', 'wordfenceCentralSecretKey', 'wordfenceCentralAccessToken', 'wordfenceCentralUserSiteAccessToken', 'wordfenceCentralJWT', 'wordfenceCentralPK', 'wordfenceCentralUserSiteAuthGrant', 'encKey', 'currentCronKey' ) ),
	);

	/**
	 * The KEYED_SECRETS store a table is, or is a copy of. A copy made before
	 * a migration (wp_usermeta_backup, wp_usermeta-bak, wp_optionsbak,
	 * wp_2_postmeta2) keeps the same rows under another name, and the store's
	 * list is the only thing that hides its TOTP seeds and sign-in tokens:
	 * the value search's copies rule leaves those out on purpose. A copy of a
	 * vendor's store (wp_wfconfig_old) made before a key rotation holds a key
	 * the live table no longer does, so no needle names it either. A store's
	 * name counts wherever it stands in the table's name, the leftmost (and
	 * then longest) one deciding; a plugin table that merely contains one
	 * (wp_myplugin_options) only gains redaction from that. A copy whose name
	 * holds no store's name (wp_user_meta_backup, wp_um_bak) is known by its
	 * columns (STORE_COLUMNS), which decide first.
	 *
	 * @param string $table Table name as resolved (prefix included).
	 * @return string
	 */
	private static function keyed_base( $table ) {
		static $any = null;
		$base = self::secret_base( $table );
		if ( isset( self::KEYED_SECRETS[ $base ] ) ) {
			return $base;
		}
		$by_columns = self::store_by_columns( $table );
		if ( '' !== $by_columns ) {
			return $by_columns;
		}
		if ( null === $any ) {
			$stores = array_keys( self::KEYED_SECRETS );
			usort(
				$stores,
				static function ( $a, $b ) {
					return strlen( $b ) - strlen( $a );
				}
			);
			$any = '/' . implode( '|', array_map( 'preg_quote', $stores ) ) . '/';
		}
		return preg_match( $any, $base, $m ) ? $m[0] : $base;
	}

	/**
	 * The columns that carry each of core's key/value stores' rows: its owner
	 * column (none for options), key and value. A copy keeps them whatever it
	 * is called, even one made from a subset of the columns (CREATE TABLE ...
	 * AS SELECT user_id, meta_key, meta_value), so the id columns are not
	 * asked for. No other core or WooCommerce table holds a set: term and
	 * comment meta and WooCommerce's meta tables key their rows by term,
	 * comment, order, order item or token.
	 */
	const STORE_COLUMNS = array(
		'usermeta' => array( 'user_id', 'meta_key', 'meta_value' ),
		'sitemeta' => array( 'site_id', 'meta_key', 'meta_value' ),
		'postmeta' => array( 'post_id', 'meta_key', 'meta_value' ),
		'options'  => array( 'option_name', 'option_value' ),
	);

	/**
	 * The core store a table's columns say it is a copy of, or ''.
	 *
	 * @param string $table Table name as resolved (prefix included).
	 * @return string
	 */
	private static function store_by_columns( $table ) {
		static $memo = array();
		$k = strtolower( (string) $table );
		if ( ! isset( $memo[ $k ] ) ) {
			$memo[ $k ] = '';
			if ( -1 === self::rows_est( $table ) ) {
				return '';
			}
			list( $columns ) = self::columns_of( $table );
			$names = array_map( 'strtolower', wp_list_pluck( $columns, 'name' ) );
			foreach ( self::STORE_COLUMNS as $store => $needed ) {
				if ( ! array_diff( $needed, $names ) ) {
					$memo[ $k ] = $store;
					break;
				}
			}
		}
		return $memo[ $k ];
	}

	/**
	 * For a keyed-secret table's value column: [ key column, secret keys,
	 * [ prefix, suffix ] name shapes ].
	 *
	 * @return array|null
	 */
	private static function keyed_secret( $table, $col ) {
		$base = self::keyed_base( $table );
		if ( ! isset( self::KEYED_SECRETS[ $base ] ) || 0 !== strcasecmp( $col, self::KEYED_SECRETS[ $base ][0] ) ) {
			return null;
		}
		$keys   = self::KEYED_SECRETS[ $base ][2];
		$shapes = array();
		if ( 'options' === $base || 'sitemeta' === $base ) {
			$keys   = self::secret_option_names();
			$shapes = self::secret_option_shapes();
		} elseif ( 'usermeta' === $base ) {
			list( $declared, $shapes ) = Minn_Admin_Kernel_Secrets::usermeta();
			$keys                      = array_merge( $keys, $declared );
			$shapes                    = array_merge( self::SECRET_USERMETA_SHAPES, $shapes );
		}
		return array( self::KEYED_SECRETS[ $base ][1], $keys, $shapes );
	}

	/**
	 * Every option name whose row is a credential, for the options table and
	 * the network's sitemeta alike: the fixed list, the rows adapters declare
	 * (minn_admin_secrets()), the payment gateways' settings rows, the core
	 * Connectors' key rows and the rows the licences screen reads a key or
	 * token from.
	 *
	 * @return string[]
	 */
	private static function secret_option_names() {
		$licences = function_exists( 'minn_admin_license_secret_options' ) ? minn_admin_license_secret_options()[0] : array();
		return array_values( array_unique( array_merge( self::SECRET_OPTION_KEYS, Minn_Admin_Kernel_Secrets::option_names(), self::gateway_option_names(), self::connector_option_names(), $licences ) ) );
	}

	/** The option name shapes redacted with them: the fixed shapes, the declared ones and the licences screen's. */
	private static function secret_option_shapes() {
		$licences = function_exists( 'minn_admin_license_secret_options' ) ? minn_admin_license_secret_options()[1] : array();
		return array_merge( self::SECRET_OPTION_SHAPES, Minn_Admin_Kernel_Secrets::option_shapes(), $licences );
	}

	/**
	 * Option rows redacted by name shape, as [ prefix, suffix ] pairs. The
	 * value search leaves rows out with LIKE 'prefix%suffix' and keyed_match()
	 * tests the same pattern (case-sensitively, so a case-folding collation
	 * only widens what the search leaves out): no row is redacted on screen
	 * yet still searchable by value.
	 *
	 * Gravity SMTP keeps each mail connector's API key in its own
	 * gravitysmtp_<connector> row (and its licence in gravitysmtp_config);
	 * Minn's own adapter masks them. Core's Connectors keep a credential in
	 * connectors_{type}_{id}_api_key or
	 * connectors_{type}_{id}_application_password unless the connector names
	 * its own row, and the row outlives the registration: a deactivated
	 * provider plugin, or a site that turns AI support off, drops the
	 * connector from wp_get_connectors() and leaves its key behind.
	 *
	 * Premium plugins' update caches carry the licence key in their download
	 * links, raw or inside a base64 token: Easy Digital Downloads' updater
	 * (edd_sl_, and edd_api_request_ in older copies of it), Plugin Update
	 * Checker (external_updates-, puc_external_updates_ for themes), StellarWP
	 * Uplink's update status, Elementor Pro's remote info and the copy its
	 * updater keeps of it, and WP All Import Pro's version cache.
	 */
	const SECRET_OPTION_SHAPES = array(
		array( 'gravitysmtp_', '' ),
		array( 'connectors_', '_api_key' ),
		array( 'connectors_', '_application_password' ),
		array( 'edd_sl_', '' ),
		array( 'edd_api_request_', '' ),
		array( 'external_updates-', '' ),
		array( 'puc_external_updates_', '' ),
		array( 'stellarwp_uplink_update_status_', '' ),
		array( 'elementor_pro_remote_info_api_data_', '' ),
		array( '_site_transient_elementor_pro_api_request_', '' ),
		array( 'wp-all-import-pro_', '' ),
		// Formidable's Stripe, Square and PayPal Connect: the passwords the
		// site signs its Connect requests with, and the one-time token its
		// unauthenticated verify endpoint accepts for 15 minutes while a
		// Connect onboarding runs (frm_{stripe,square,paypal}_lite_connect_verify).
		array( 'frm_strp_connect_', '' ),
		array( 'frm_square_connect_', '' ),
		array( 'frm_paypal_connect_', '' ),
		array( 'frm_', '_lite_connect_verify' ),
		// Sucuri's freshly generated two-factor backup codes, in plain text
		// for the five minutes it shows them (the user id ends the name).
		array( '_transient_sucuriscan_backup_codes_reveal_', '' ),
		// SureCart's hash of the account password a shopper typed at
		// checkout, kept a day until the order creates the account.
		array( '_transient_sc_checkout_password_hash_', '' ),
	);

	/**
	 * Option name prefixes whose NAME carries a licence key, so redacting the
	 * value is not enough: classic Oxygen caches each update check under
	 * edd_get_version_<product><key>, and Burst counts each share link's
	 * requests under burst_shared_link_request_count_<token>. The browser
	 * leaves these rows out of every list, count, search and sort, and a
	 * single-row read answers 404.
	 */
	const SECRET_NAME_PREFIXES = array( '_transient_edd_get_version_', '_transient_timeout_edd_get_version_', '_transient_burst_shared_link_request_count_', '_transient_timeout_burst_shared_link_request_count_' );

	/**
	 * The option each registered core Connector (WP 7.0+) keeps its API key or
	 * application password in. Core masks these on every wp/v2/settings
	 * response and Minn's /connectors model sends out only the last four
	 * characters; a connector may name its own row, which only the live
	 * registry knows.
	 *
	 * @return string[]
	 */
	private static function connector_option_names() {
		if ( ! function_exists( 'wp_get_connectors' ) ) {
			return array();
		}
		$names = array();
		try {
			foreach ( (array) wp_get_connectors() as $connector ) {
				$auth = is_array( $connector ) && isset( $connector['authentication'] ) && is_array( $connector['authentication'] ) ? $connector['authentication'] : array();
				if ( isset( $auth['setting_name'] ) && is_string( $auth['setting_name'] ) && '' !== $auth['setting_name'] ) {
					$names[] = $auth['setting_name'];
				}
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		return $names;
	}

	/**
	 * Every registered WooCommerce payment gateway's settings row
	 * (woocommerce_stripe_settings and the like): live and test secret keys
	 * sit in them, which Store settings masks. Asked from WooCommerce so the
	 * shipping and email settings rows stay readable.
	 *
	 * @return string[]
	 */
	private static function gateway_option_names() {
		// The common gateways' rows whether or not WooCommerce loads them right
		// now (PayPal Standard only loads when used; a deactivated gateway
		// plugin leaves its row and keys behind).
		$names = array(
			'woocommerce_paypal_settings',
			'woocommerce_ppcp-gateway_settings',
			'woocommerce_stripe_settings',
			'woocommerce_woocommerce_payments_settings',
			'woocommerce_square_credit_card_settings',
			'woocommerce_braintree_credit_card_settings',
			'woocommerce_braintree_paypal_settings',
			'woocommerce_authorize_net_cim_credit_card_settings',
		);
		if ( ! function_exists( 'WC' ) ) {
			return $names;
		}
		try {
			$gateways = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
			foreach ( (array) $gateways as $gw ) {
				if ( is_object( $gw ) && method_exists( $gw, 'get_option_key' ) ) {
					$names[] = (string) $gw->get_option_key();
				}
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		return $names;
	}

	/** Whether a keyed-secret row's key is one of the listed names or name shapes. */
	private static function keyed_match( $key, $keyed ) {
		if ( in_array( $key, $keyed[1], true ) ) {
			return true;
		}
		foreach ( isset( $keyed[2] ) ? (array) $keyed[2] : array() as $shape ) {
			list( $prefix, $suffix ) = $shape;
			// LIKE 'prefix%suffix' never lets the two overlap. An empty
			// prefix is tested apart: PHP 7.4's strpos() refuses an empty
			// needle (false and a warning) where 8.0 answers 0.
			if ( strlen( $key ) >= strlen( $prefix ) + strlen( $suffix )
				&& ( '' === $prefix || 0 === strpos( $key, $prefix ) )
				&& ( '' === $suffix || substr( $key, -strlen( $suffix ) ) === $suffix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * usermeta keys whose value is a credential: sessions, app passwords,
	 * TOTP seeds and emergency codes (core Two Factor and Solid Security,
	 * Sucuri, All In One Security), the hash of the code an email second
	 * factor sent (core Two Factor and Solid Security), and the plaintext
	 * one-time sign-in tokens the One Time Login and WP Freighter routes
	 * mint (each signs in as that user). Adapters declare their plugins'
	 * keys beside them (minn_admin_secrets()).
	 */
	/**
	 * usermeta rows redacted by name shape. Elementor Connect keeps each
	 * user's access_token_secret and auth_secret in a user OPTION, stored as
	 * {blog prefix}elementor_connect_common_data, so every blog's copy ends
	 * with the same name.
	 */
	const SECRET_USERMETA_SHAPES = array(
		array( '', 'elementor_connect_common_data' ),
	);

	const SECRET_USERMETA_KEYS = array( 'session_tokens', '_application_passwords', '_two_factor_totp_key', '_two_factor_backup_codes', 'one_time_login_token', 'captaincore_login_token', 'sucuriscan_topt_secret_key', 'sucuriscan_topt_backup_codes', '_two_factor_email_token', 'tfa_priv_key_64', 'simba_tfa_emergency_codes_64', 'tfa_trusted_devices', 'wp_2fa_totp_key', 'wp_2fa_totp_pending_key' );

	/**
	 * Option and network option rows redacted whole: core's keys and salts,
	 * plus rows that hold another vendor's live credentials, which their own
	 * screens mask and Minn's adapters read for presence only. The
	 * WooCommerce.com account link, WP Mail SMTP's provider keys, the key that
	 * seals its SMTP password and the one-hour token its logged-out Connect
	 * endpoint is checked against, All In One Security's captcha secrets (the
	 * peer of Wordfence's redacted one), Post SMTP's settings and its
	 * plaintext OAuth access and refresh tokens, Freemius accounts (user,
	 * install and licence secret keys), the WPMU DEV key (the HMAC secret its
	 * Hub's remote commands are verified with) and Smush's validation cache,
	 * which is keyed by that same key. Formidable Lite's usage uuid is the
	 * password it signs Connect requests with when no licence is active;
	 * Independent Analytics signs tracking payloads with one salt and hashes
	 * visitors with another; and SureCart keeps its reCAPTCHA secret and its
	 * webhook signing secret (sealed with a key that may not exist). Core's plugin
	 * and theme update caches hold every premium vendor's download link, and
	 * some links carry the licence key; Gravity Forms' telemetry snapshot
	 * copies its key. Freemius' API cache keeps its licence answers, secret keys
	 * included, beside the redacted accounts row. WPForms keeps its Stripe
	 * secret keys in its settings row and its Square tokens in their own row,
	 * sealed with the key in wpforms_crypto_secret_key. The other mailers'
	 * connection rows: FluentSMTP's connections (an SMTP password, an API key,
	 * a mailbox's OAuth tokens, plaintext wherever its encryption is off or
	 * older than the stored blob) and its alert channels' bot token and
	 * webhook URLs, both of which its own screens mask; Post SMTP's Microsoft
	 * 365 OAuth tokens and the tokens and keys its mobile app reads the mail
	 * log with; SureMails' connections, kept base64-encoded only; GoSMTP's
	 * mailer keys and passwords; Easy WP SMTP's settings and the key that
	 * seals its password beside them; and Site Mailer's Connect client secret
	 * and tokens and the key it seals unsubscribe links with.
	 *
	 * A plugin Minn has an adapter for declares its rows beside the adapter
	 * instead (minn_admin_secrets(), includes/kernel/class-minn-admin-kernel-secrets.php);
	 * this list is for the plugins no adapter covers.
	 */
	const SECRET_OPTION_KEYS = array( 'auth_key', 'secure_auth_key', 'logged_in_key', 'nonce_key', 'auth_salt', 'secure_auth_salt', 'logged_in_salt', 'nonce_salt', 'secret_key', 'woocommerce_helper_data', 'wp_mail_smtp', 'wp_mail_smtp_mail_key', '_transient_wp_mail_smtp_connect_token', 'aio_wp_security_configs', 'postman_options', 'postman_auth_token', 'fs_accounts', 'wpmudev_apikey', 'wp_smush_api_auth', '_site_transient_update_plugins', '_site_transient_update_themes', 'gf_telemetry_data', '_site_transient_wp_rocket_update_data', 'fs_api_cache', 'fs_dbg_api_cache', 'wpforms_settings', 'wpforms_crypto_secret_key', 'wpforms_square_connections', 'frm-usage-uuid', 'iawp_salt', 'iawp_request_payload_salt', 'surecart_recaptcha_secret_key', 'surecart_registered_webhook', 'surecart_previous_webhook', 'fluentmail-settings', '_fluent_smtp_notify_settings', 'postman_office365_oauth', 'post_smtp_mobile_app_connection', 'suremails_connections', 'gosmtp_options', 'swpsmtp_options', 'swpsmtp_enc_key', 'site_mailer_client_secret', 'site_mailer_access_token', 'site_mailer_refresh_token', 'site_mailer_user_access_token', 'site_mailer_unsubscribe_encryption_data', 'wp_2fa_secret_key', 'cmplz_auto_installed_license' );

	/**
	 * Whether a whole COLUMN can hold a credential on some row, so it must
	 * never be filtered or sorted on: a LIKE filter or an ORDER BY over the raw
	 * value answers "does this substring occur" / "which is larger" about a
	 * cell the viewer redacts, which recovers a hash or token a character at
	 * a time. usermeta.meta_value counts whole, since which rows are secret
	 * depends on meta_key.
	 *
	 * @param string $table Table name as resolved (prefix included).
	 * @param string $col   Column name.
	 * @return bool
	 */
	/**
	 * The SQL condition that leaves out the rows SECRET_NAME_PREFIXES names,
	 * for an options table (a site's or a network blog's), else ''.
	 *
	 * @param string   $table Table name.
	 * @param string[] $names Its column names.
	 */
	private static function hidden_rows_sql( $table, $names ) {
		global $wpdb;
		if ( 'options' !== self::keyed_base( $table ) || ! in_array( 'option_name', $names, true ) ) {
			return '';
		}
		$not = array();
		foreach ( self::SECRET_NAME_PREFIXES as $prefix ) {
			$not[] = $wpdb->prepare( '`option_name` NOT LIKE %s', $wpdb->esc_like( $prefix ) . '%' );
		}
		return implode( ' AND ', $not );
	}

	/** Whether a fetched row is one hidden_rows_sql() leaves out. */
	private static function is_hidden_row( $table, $row ) {
		if ( 'options' !== self::keyed_base( $table ) || ! isset( $row['option_name'] ) ) {
			return false;
		}
		foreach ( self::SECRET_NAME_PREFIXES as $prefix ) {
			if ( 0 === stripos( (string) $row['option_name'], $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the browser prints a cell redacted: a credential by its row,
	 * column or table (is_secret_cell()), or a copy of one in any other cell.
	 * The licence guard asks this same question.
	 *
	 * @param string   $table Table name as resolved (prefix included).
	 * @param string   $col   Column name.
	 * @param string[] $row   The row keyed by column name.
	 * @return bool
	 */
	public static function redacts_cell( $table, $col, $row ) {
		$v = isset( $row[ $col ] ) ? $row[ $col ] : null;
		return self::is_secret_cell( $table, $col, $row ) || self::holds_credential( $table, $v );
	}

	/**
	 * Whether the browser prints a cell redacted or withheld (shown_cell()):
	 * redacts_cell(), or a value long enough to hold a copy of a credential
	 * while the copies list stopped at its cap. Another screen that prints
	 * the same row, such as the transients list, asks this of the whole
	 * stored value before it cuts the value short: a cut copy is one neither
	 * this class nor the egress fence can recognise afterwards.
	 *
	 * @param string   $table Table name as resolved (prefix included).
	 * @param string   $col   Column name.
	 * @param string[] $row   The row keyed by column name, the value whole.
	 * @return bool
	 */
	public static function withholds_cell( $table, $col, $row ) {
		$v = isset( $row[ $col ] ) ? (string) $row[ $col ] : '';
		if ( '' === $v ) {
			return false;
		}
		return self::redacts_cell( $table, $col, $row ) || ( strlen( $v ) >= 16 && ! self::is_activity_log( $table ) && self::needles_capped() );
	}

	/**
	 * Tables whose own screen shows the values it logged, credentials
	 * included (WP Activity Log's metadata, Simple History's contexts). A copy
	 * there stays as visible here as it is there.
	 */
	private static function is_activity_log( $table ) {
		$base = self::secret_base( $table );
		// Only for a viewer that screen admits (store_table_hidden()).
		return ( 0 === strpos( $base, 'wsal_' ) || 0 === strpos( $base, 'simple_history' ) ) && ! self::store_table_hidden( $table );
	}

	/** Whether a cell holds a copy of a credential the browser redacts elsewhere. */
	private static function holds_credential( $table, $value ) {
		if ( null === $value || strlen( (string) $value ) < 16 || self::is_activity_log( $table ) ) {
			return false;
		}
		$value = (string) $value;
		foreach ( self::credential_needles() as $needle => $unused ) {
			if ( false !== strpos( $value, (string) $needle ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Every credential the browser redacts by name, as the strings a copy of
	 * one would contain. A plugin that logs a settings change or caches a
	 * licence answer under a hashed name keeps a copy no name rule reaches,
	 * so the browser looks for these in every cell it prints and leaves rows
	 * holding one out of a value search. Each key or token is found in the
	 * redacted rows through PHP serialization (no classes), JSON and a base64
	 * wrapper, and kept raw and as the part of its base64 encoding that does
	 * not depend on where it sits, standard and URL-safe, each also with its
	 * slashes as JSON text escapes them.
	 *
	 * @return array Needle => true.
	 */
	private static function credential_needles() {
		if ( null !== self::$needles ) {
			return self::$needles;
		}
		global $wpdb;
		$needles     = array();
		$credentials = array();
		$values      = array();
		$capped  = false;
		$take    = function ( $sql, $limit ) use ( $wpdb, &$values, &$capped ) {
			$got = (array) $wpdb->get_col( $sql . ' LIMIT ' . (int) $limit ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared by the caller.
			if ( count( $got ) >= $limit ) {
				$capped = true;
			}
			$values = array_merge( $values, $got );
		};
		$names   = self::secret_option_names();
		$shapes  = self::secret_option_shapes();
		// This site's options and, on a network, the main site's too (a
		// subsite's browser lists the base-prefixed tables) and the network's.
		$stores = array( array( $wpdb->options, 'option_name', 'option_value', $names, $shapes ) );
		if ( is_multisite() ) {
			if ( $wpdb->base_prefix . 'options' !== $wpdb->options ) {
				$stores[] = array( $wpdb->base_prefix . 'options', 'option_name', 'option_value', $names, $shapes );
			}
			$stores[] = array( $wpdb->sitemeta, 'meta_key', 'meta_value', $names, $shapes );
		}
		// Users' licence keys and connected-account secrets, by exact key (a
		// leading-wildcard LIKE scanned all of usermeta on every request).
		// Sessions and application passwords never yield one (token hashes are
		// array keys, the password a $-hash) and every user who ever signed in
		// has a session row, so they stay out; so do TOTP seeds, one per user
		// with two-factor, which would exhaust the needle cap on a large site,
		// and the per-user tokens adapters declare (user_tokens). One Time
		// Login keeps its sign-in token raw, and a delayed delete copies it
		// into the cron option's arguments. An adapter's declared user meta
		// counts, a shape only when it has a prefix to search by.
		list( $um_keys, $um_shapes ) = Minn_Admin_Kernel_Secrets::usermeta( true );
		$um_keys = array_merge( $um_keys, array( 'one_time_login_token' ) );
		foreach ( array_unique( array( $wpdb->get_blog_prefix(), $wpdb->base_prefix ) ) as $prefix ) {
			$um_keys[] = $prefix . 'elementor_connect_common_data';
		}
		$um_shapes = array_values(
			array_filter(
				$um_shapes,
				static function ( $shape ) {
					return '' !== $shape[0];
				}
			)
		);
		$stores[] = array( $wpdb->usermeta, 'meta_key', 'meta_value', array_values( array_unique( $um_keys ) ), $um_shapes );
		foreach ( $stores as $store ) {
			list( $table, $kcol, $vcol, $keys, $key_shapes ) = $store;
			$or   = array();
			$args = array();
			if ( $keys ) {
				$or[] = "`{$kcol}` IN (" . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ')';
				$args = $keys;
			}
			foreach ( $key_shapes as $shape ) {
				$or[]   = "`{$kcol}` LIKE %s";
				$args[] = $wpdb->esc_like( $shape[0] ) . '%' . $wpdb->esc_like( $shape[1] );
			}
			if ( $or ) {
				// phpcs:ignore WordPress.DB.PreparedSQL -- identifiers are this class's own; values prepared.
				$take( $wpdb->prepare( "SELECT `{$vcol}` FROM `{$table}` WHERE " . implode( ' OR ', $or ), $args ), 2000 );
			}
		}
		// The vendor tables' listed rows (their names folded to lower case,
		// as table_index() matches them) and WP Migrate's per-user key.
		$all = array();
		foreach ( (array) $wpdb->get_col( 'SHOW TABLES' ) as $t ) {
			$all[ strtolower( $t ) ] = $t;
		}
		foreach ( self::KEYED_SECRETS as $base => $spec ) {
			if ( in_array( $base, array( 'options', 'sitemeta', 'usermeta' ), true ) ) {
				continue;
			}
			foreach ( array_unique( array( $wpdb->prefix, $wpdb->base_prefix ) ) as $prefix ) {
				$t = $all[ strtolower( $prefix . $base ) ] ?? '';
				if ( '' === $t ) {
					continue;
				}
				list( $vcol, $kcol, $keys ) = $spec;
				// phpcs:ignore WordPress.DB.PreparedSQL -- identifiers from SHOW TABLES and the class constant; values prepared.
				$take( $wpdb->prepare( "SELECT `{$vcol}` FROM `{$t}` WHERE `{$kcol}` IN (" . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ')', $keys ), 500 );
			}
		}
		// The credential columns of the tables is_secret_cell() names, and the
		// ones adapters declare.
		$columns = self::SECRET_COLUMN_SOURCES;
		foreach ( Minn_Admin_Kernel_Secrets::columns( true ) as $base => $cols ) {
			$columns[ $base ] = array_values( array_unique( array_merge( $columns[ $base ] ?? array(), $cols ) ) );
		}
		foreach ( $columns as $base => $cols ) {
			foreach ( array_unique( array( $wpdb->prefix, $wpdb->base_prefix ) ) as $prefix ) {
				$t = $all[ strtolower( $prefix . $base ) ] ?? '';
				foreach ( '' === $t ? array() : $cols as $col ) {
					$take( "SELECT `{$col}` FROM `{$t}` WHERE `{$col}` IS NOT NULL AND `{$col}` <> ''", 2000 );
				}
			}
		}
		foreach ( $values as $raw ) {
			$credentials += self::credential_strings( (string) $raw );
		}
		// Leaves an adapter names inside a row, whatever they are called (a
		// secret keyed by its public site key), and anything below them, to
		// any depth, and a row an adapter declares whose whole value is one
		// bare key (declared_credentials()).
		$credentials += self::declared_credentials();
		self::$credentials = array_map( 'strval', array_keys( $credentials ) );
		foreach ( array_keys( $credentials ) as $v ) {
			$v    = (string) $v;
			$mine = array( $v => true );
			for ( $s = 0; $s < 3; $s++ ) {
				$core = base64_encode( substr( $v, $s, (int) floor( ( strlen( $v ) - $s ) / 3 ) * 3 ) );
				if ( strlen( $core ) >= 16 ) {
					$mine[ $core ]                      = true;
					$mine[ strtr( $core, '+/', '-_' ) ] = true;
				}
			}
			// A JSON string holding one escapes its slashes ("\/"), and JSON
			// text inside a JSON string escapes them again ("\\\/", or "\\/"
			// where the inner text left them alone).
			foreach ( array_keys( $mine ) as $n ) {
				if ( false !== strpos( (string) $n, '/' ) ) {
					foreach ( array( '\\/', '\\\\\\/', '\\\\/' ) as $slash ) {
						$mine[ str_replace( '/', $slash, (string) $n ) ] = true;
					}
				}
			}
			$needles += $mine;
			if ( count( $needles ) >= 1500 ) {
				$capped = true;
				break;
			}
		}
		self::$needles        = $needles;
		self::$needles_capped = $capped;
		return $needles;
	}

	/**
	 * Every credential the browser redacts, as the plain strings (the same
	 * rows, vendor tables and account meta credential_needles() reads), for
	 * the egress fence (class-minn-admin-egress.php). It runs only when a
	 * response holds something shaped like a key, so its cost is paid rarely.
	 *
	 * @return string[]
	 */
	public static function egress_credentials() {
		if ( null === self::$credentials ) {
			self::$needles = null;
			self::credential_needles();
		}
		return (array) self::$credentials;
	}

	/**
	 * Read the credentials again when next asked: the egress fence calls
	 * this after a credential row changes, so a key saved earlier in the
	 * request is masked in its response.
	 */
	public static function forget_credentials() {
		self::$credentials    = null;
		self::$needles        = null;
		self::$needles_capped = false;
	}

	/** The option names the browser treats as credential rows, for guards outside it. */
	public static function credential_option_names() {
		return self::secret_option_names();
	}

	/**
	 * Whether the browser redacts an option row by its name (a listed name or
	 * a name shape), for another screen that shows option rows, such as the
	 * transients list: a value the egress fence cannot recognise as a key (a
	 * password hash, eight-character backup codes) is hidden only by name.
	 *
	 * @param string $name Option name.
	 * @return bool
	 */
	public static function is_credential_option( $name ) {
		return self::keyed_match( (string) $name, array( 'option_name', self::secret_option_names(), self::secret_option_shapes() ) );
	}

	/**
	 * The credentials the adapters' declared rows hold beyond their names:
	 * each value at or below a declared leaf (whatever it is called: a
	 * secret keyed by its public site key) and a declared row's whole value
	 * when it is one bare key (a 42-character connect token can hold fewer
	 * than three digits). Each counts when it is shaped like a key
	 * (key_shaped(), the egress fence's own gate), whatever its length.
	 * Read from this site's options and, on a network, the main site's and
	 * the network's, as credential_needles() reads its rows.
	 *
	 * @return array Credential => path.
	 */
	private static function declared_credentials() {
		global $wpdb;
		$leafy = array_change_key_case( Minn_Admin_Kernel_Secrets::option_leaves(), CASE_LOWER );
		$bare  = array_map( 'strtolower', Minn_Admin_Kernel_Secrets::option_names() );
		$ask   = array_values( array_unique( array_merge( array_keys( $leafy ), $bare ) ) );
		if ( ! $ask ) {
			return array();
		}
		$stores = array( array( $wpdb->options, 'option_name', 'option_value' ) );
		if ( is_multisite() ) {
			if ( $wpdb->base_prefix . 'options' !== $wpdb->options ) {
				$stores[] = array( $wpdb->base_prefix . 'options', 'option_name', 'option_value' );
			}
			$stores[] = array( $wpdb->sitemeta, 'meta_key', 'meta_value' );
		}
		$in   = implode( ',', array_fill( 0, count( $ask ), '%s' ) );
		$rows = array();
		foreach ( $stores as $store ) {
			list( $table, $kcol, $vcol ) = $store;
			// phpcs:ignore WordPress.DB.PreparedSQL -- identifiers are this class's own; values prepared.
			$rows = array_merge( $rows, (array) $wpdb->get_results( $wpdb->prepare( "SELECT `{$kcol}` AS k, `{$vcol}` AS v FROM `{$table}` WHERE `{$kcol}` IN ({$in})", $ask ), ARRAY_A ) );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$k = strtolower( (string) $row['k'] );
			$t = rtrim( trim( (string) $row['v'] ), '=' );
			if ( in_array( $k, $bare, true ) && preg_match( '#^[A-Za-z0-9_\-+/]{16,}$#', $t ) && self::key_shaped( $t ) ) {
				$out[ $t ] = '';
			}
			foreach ( isset( $leafy[ $k ] ) ? self::credential_leaves( (string) $row['v'], '', 0, 32 ) : array() as $leaf ) {
				foreach ( $leafy[ $k ] as $re ) {
					$v = rtrim( $leaf[1], '=' );
					if ( preg_match( $re, $leaf[0] ) && preg_match( '#^[A-Za-z0-9_\-+/]{16,}$#', $v ) && self::key_shaped( $v ) ) {
						$out[ $v ] = $leaf[0];
						break;
					}
				}
			}
		}
		return $out;
	}

	/**
	 * Whether a declared row holds a key that three digits and three letters
	 * would miss: the only needles the egress fence's narrower scan rule can
	 * pass over (every other needle is held to that rule). Read from the
	 * rows as stored, so nothing remembered can go stale: a row written with
	 * SQL, by an import or from another site of a network counts at once.
	 *
	 * @return bool
	 */
	public static function declared_loose() {
		foreach ( array_keys( self::declared_credentials() ) as $c ) {
			if ( preg_match_all( '/\d/', (string) $c ) < 3 || preg_match_all( '/[A-Za-z]/', (string) $c ) < 3 ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The credentials a stored value holds, as value => the path it sits at.
	 * The browser's needles and the licence guard both come from here.
	 *
	 * @param string $raw A stored value.
	 * @return array Credential => path.
	 */
	public static function credential_strings( $raw ) {
		$out = array();
		foreach ( self::credential_leaves( (string) $raw ) as $leaf ) {
			// A dotted token (Jetpack's key.secret, SendGrid's SG.x.y) is
			// copied whole or in parts, so each long part counts, but only
			// where the value is named as a credential: a file name in a
			// settings list is dotted too. A JWT's header and claims are not
			// secret (the HS256 header is the same everywhere); only its
			// signature is.
			$parts = array( $leaf[1] );
			if ( false !== strpos( $leaf[1], '.' ) && self::credential_named( $leaf[0] ) ) {
				$split = explode( '.', $leaf[1] );
				$parts = array_merge( $parts, ( 3 === count( $split ) && 0 === strpos( $split[0], 'eyJ' ) ) ? array( $split[2] ) : $split );
			}
			foreach ( $parts as $part ) {
				$part = rtrim( $part, '=' );
				if ( self::is_credential_leaf( $leaf[0], $part ) ) {
					$out[ $part ] = $leaf[0];
				}
			}
		}
		return $out;
	}

	/**
	 * The string leaves of a stored value, through PHP serialization (objects
	 * stay incomplete, nothing is woken), JSON and a base64 wrapper (ACF PRO
	 * keeps its key as base64 of a serialized array), with their key paths.
	 *
	 * @return array[] [ path, value ] pairs.
	 */
	private static function credential_leaves( $v, $path = '', $depth = 0, $max = 6 ) {
		if ( $depth > $max ) {
			return array();
		}
		if ( is_string( $v ) ) {
			$t = trim( $v );
			if ( is_serialized( $t ) ) {
				$u = @unserialize( $t, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.PHP.DiscouragedPHPFunctions -- no classes: nothing is woken.
				if ( false !== $u || 'b:0;' === $t ) {
					return self::credential_leaves( $u, $path, $depth + 1, $max );
				}
			}
			if ( '' !== $t && ( '{' === $t[0] || '[' === $t[0] ) ) {
				$j = json_decode( $t, true );
				if ( is_array( $j ) ) {
					return self::credential_leaves( $j, $path, $depth + 1, $max );
				}
			}
			if ( strlen( $t ) >= 24 && preg_match( '#^[A-Za-z0-9+/]+={0,2}$#', $t ) ) {
				$b = base64_decode( $t, true );
				if ( false !== $b && ( is_serialized( $b ) || ( '' !== $b && '{' === $b[0] ) ) ) {
					return self::credential_leaves( $b, $path, $depth + 1, $max );
				}
			}
			return array( array( $path, $t ) );
		}
		if ( is_array( $v ) || is_object( $v ) ) {
			$out = array();
			foreach ( (array) $v as $k => $x ) {
				$out = array_merge( $out, self::credential_leaves( $x, $path . '/' . preg_replace( '/^\0[^\0]*\0/', '', (string) $k ), $depth + 1, $max ) );
			}
			return $out;
		}
		return array();
	}

	/**
	 * Whether a run of token characters is shaped like a key: three digits
	 * and three letters, or both cases of letters with a digit or a symbol
	 * among them (a captcha secret can have fewer than three digits; a slug
	 * or a word is one case). The egress fence scans a response only when a
	 * run passes this, and a declared leaf's value counts only when it does,
	 * so every needle from a declared leaf is one the scan looks for.
	 *
	 * @param string $run Token characters.
	 * @return bool
	 */
	public static function key_shaped( $run ) {
		$run = (string) $run;
		if ( preg_match_all( '/\d/', $run ) >= 3 && preg_match_all( '/[A-Za-z]/', $run ) >= 3 ) {
			return true;
		}
		return (bool) ( preg_match( '/[a-z]/', $run ) && preg_match( '/[A-Z]/', $run ) && preg_match( '/[\d_\-+\/]/', $run ) );
	}

	/**
	 * Whether a leaf's path names it a credential outright: a bare value, a
	 * leaf whose own name says key, licence, token, secret and the like, or
	 * one under a licence or key container. A numbered list item or a generic
	 * value is not, which keeps the wider rules for real credentials only.
	 */
	private static function credential_named( $path ) {
		if ( '' === $path ) {
			return true;
		}
		$segments = array_map(
			function ( $seg ) {
				return strtolower( preg_replace( '/([a-z0-9])([A-Z])/', '$1_$2', $seg ) );
			},
			explode( '/', trim( $path, '/' ) )
		);
		foreach ( array_slice( $segments, 0, -1 ) as $seg ) {
			if ( preg_match( self::CREDENTIAL_CONTAINER, $seg ) ) {
				return true;
			}
		}
		// code, sig and hash as whole words wherever they sit in the name
		// (code_verifier, access-code, sig_value; signature too): a
		// shortcode or a decoder is not one.
		return (bool) preg_match( '/key|licen[cs]e|token|secret|pass|auth|api|seed|salt|nonce|(^|[_\-])(code|sig|signature|hash)([_\-]|$)|^val$|^value$/', (string) end( $segments ) );
	}

	/**
	 * A leaf that is a key or token: token alphabet, long, letters and digits
	 * both, and (inside a structure) under a name that says so. Statuses,
	 * dates, URLs and names never count, so a copy of one is never hidden.
	 */
	private static function is_credential_leaf( $path, $v ) {
		// + and / (base64 secrets) only where the value is named as a
		// credential: a path in a settings list has them too.
		$alphabet = self::credential_named( $path ) ? '#^[A-Za-z0-9_\-+/]+$#' : '#^[A-Za-z0-9_\-]+$#';
		if ( strlen( $v ) < 16 || strlen( $v ) > 512 || ! preg_match( $alphabet, $v ) ) {
			return false;
		}
		if ( preg_match_all( '/\d/', $v ) < 3 || preg_match_all( '/[A-Za-z]/', $v ) < 3 ) {
			return false;
		}
		if ( '' === $path ) {
			return true;
		}
		$segments = array_map(
			function ( $seg ) {
				return strtolower( preg_replace( '/([a-z0-9])([A-Z])/', '$1_$2', $seg ) );
			},
			explode( '/', trim( $path, '/' ) )
		);
		$leaf = (string) end( $segments );
		// Under a licence or key container the entry is a credential whatever
		// it is keyed by (WP All Import Pro keeps its key at
		// licenses/<plugin class>).
		foreach ( array_slice( $segments, 0, -1 ) as $seg ) {
			if ( preg_match( self::CREDENTIAL_CONTAINER, $seg ) ) {
				return true;
			}
		}
		// Whole words: account_key and update_token still count.
		if ( preg_match( '/(^|[_\-])(public|publishable|status|expir\w*|date|time|count|limit|url|email|name|slug|type|version|item|plugin|theme|site|domain)([_\-]|$)/', $leaf ) ) {
			return false;
		}
		// A numbered list item counts at the top of a credential row (a list
		// of keys); deeper in, a settings list of file names would count too,
		// so there only a key container (above) makes it one.
		if ( preg_match( '/^\d+$/', $leaf ) ) {
			return 1 === count( $segments );
		}
		return (bool) preg_match( '/key|licen[cs]e|token|secret|code|pass|auth|api|sig|hash|seed|salt|nonce|^val$|^value$/', $leaf );
	}

	/**
	 * Whether a column may be a sort key: not a credential column, and not a
	 * long text, binary or JSON one (a copy of a credential can sit in any of
	 * those, and sorting crafted rows around it reads it a character at a
	 * time; nobody sorts by a post body or an option value). A copy in a
	 * short varchar column stays sortable.
	 */
	private static function sortable( $table, $col, $type ) {
		if ( self::is_secret_column( $table, $col ) ) {
			return false;
		}
		// A title or name is a short display field nothing copies a key into
		// (core's post_title is a text column); those keep their sort.
		if ( preg_match( '/(^|_)(title|name)$/i', $col ) && preg_match( '/^(tiny)?text\b/i', $type ) ) {
			return true;
		}
		return ! preg_match( '/^(tiny|medium|long)?(text|blob)\b|^json\b/i', $type );
	}

	private static function is_secret_column( $table, $col ) {
		return null !== self::keyed_secret( $table, $col ) || self::is_secret_cell( $table, $col, array() );
	}

	private static function redacted_cell( $value ) {
		return array( 'redacted' => true, 'bytes' => strlen( (string) $value ) );
	}

	/**
	 * One cell as the browser prints it: redacted when it holds a credential
	 * or a copy of one, withheld (redacted, marked unchecked) when it is long
	 * enough to hold a copy and the copies list stopped at its cap, so a
	 * credential left out of the list cannot print through it. A value search
	 * is refused in the same case.
	 *
	 * @param string   $table Table name as resolved (prefix included).
	 * @param string   $col   Column name.
	 * @param string[] $row   The row keyed by column name.
	 * @param int      $cap   Byte cap for a printed cell.
	 * @return mixed
	 */
	private static function shown_cell( $table, $col, $row, $cap ) {
		$v = isset( $row[ $col ] ) ? $row[ $col ] : null;
		if ( null === $v || '' === (string) $v ) {
			return self::cell( $v, $cap );
		}
		if ( self::redacts_cell( $table, $col, $row ) ) {
			return self::redacted_cell( $v );
		}
		if ( strlen( (string) $v ) >= 16 && ! self::is_activity_log( $table ) && self::needles_capped() ) {
			return self::redacted_cell( $v ) + array( 'unchecked' => true );
		}
		return self::cell( $v, $cap );
	}

	/**
	 * Whether credential_needles() stopped at a cap. Asked on its own: a
	 * source that reached its limit says the list is incomplete even when
	 * nothing it read so far parsed to a credential.
	 *
	 * @return bool
	 */
	private static function needles_capped() {
		self::credential_needles();
		return self::$needles_capped;
	}

	/**
	 * Reduce a raw cell value to a JSON-safe payload. Serialized blobs stay
	 * RAW text by design (the standing shim rule: never unserialize protects
	 * even a viewer). Binary/invalid-UTF-8 values become a hex preview so
	 * wp_json_encode can never choke mid-response.
	 *
	 * Shapes: null · plain string · { v, cut } (truncated, cut = total bytes)
	 * · { hex, bin } (binary preview, bin = total bytes).
	 */
	private static function cell( $value, $cap ) {
		if ( null === $value ) {
			return null;
		}
		$value = (string) $value;
		$bytes = strlen( $value );
		// Valid UTF-8 and free of C0 controls (tab/newline/CR allowed)?
		$printable = (bool) preg_match( '//u', $value )
			&& ! preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $value );
		if ( ! $printable ) {
			return array(
				'hex' => bin2hex( substr( $value, 0, 120 ) ),
				'bin' => $bytes,
			);
		}
		if ( $bytes > $cap ) {
			$clip = substr( $value, 0, $cap );
			// A UTF-8 sequence may be split at the cap — trim to validity.
			while ( '' !== $clip && ! preg_match( '//u', $clip ) ) {
				$clip = substr( $clip, 0, -1 );
			}
			return array(
				'v'   => $clip,
				'cut' => $bytes,
			);
		}
		return $value;
	}

	/** GET /db/tables — table list with estimates; prefix-scoped by default. */
	public static function tables( $request ) {
		global $wpdb;
		$all     = rest_sanitize_boolean( $request->get_param( 'all' ) );
		$prefix  = $wpdb->prefix;
		$index   = self::table_index();
		$tables  = array();
		$total   = 0;
		$foreign = 0;
		self::$hidden = array();
		foreach ( $index as $t ) {
			$own    = 0 === stripos( $t->name, $prefix );
			$total += (int) $t->size;
			if ( self::store_table_hidden( $t->name ) ) {
				continue;
			}
			if ( ! $own ) {
				$foreign++;
				if ( ! $all ) {
					continue;
				}
			}
			$tables[] = array(
				'name'       => $t->name,
				'own'        => $own,
				'engine'     => (string) $t->engine,
				'rows'       => (int) $t->rows_est,
				'size'       => (int) $t->size,
				'size_human' => size_format( (int) $t->size, 1 ),
			);
		}
		return rest_ensure_response(
			array(
				'prefix'           => $prefix,
				'database'         => DB_NAME,
				'tables'           => $tables,
				'foreign'          => $foreign,
				'total_size'       => $total,
				'total_size_human' => size_format( $total, 1 ),
			)
		);
	}

	/**
	 * GET /db/structure — columns and indexes for one table. Metadata only:
	 * information_schema plus SHOW, so it stays free on tables of any size.
	 */
	public static function structure( $request ) {
		$meta = self::resolve_table( $request->get_param( 'table' ) );
		if ( ! $meta ) {
			return new WP_Error( 'minn_db_no_table', __( 'Unknown table.', 'minn-admin' ), array( 'status' => 404 ) );
		}
		list( $columns, $primary ) = self::columns_of( $meta->name );
		if ( ! $columns ) {
			return new WP_Error( 'minn_db_no_columns', __( 'Could not read the table structure.', 'minn-admin' ), array( 'status' => 500 ) );
		}
		return rest_ensure_response(
			array(
				'table'          => $meta->name,
				'engine'         => (string) $meta->engine,
				'collation'      => (string) $meta->collation,
				'rows'           => (int) $meta->rows_est,
				'size'           => (int) $meta->size,
				'size_human'     => size_format( (int) $meta->size, 1 ),
				'data_free'      => (int) $meta->data_free,
				'auto_increment' => null === $meta->auto_increment ? null : (int) $meta->auto_increment,
				'columns'        => $columns,
				'primary'        => $primary,
				'indexes'        => self::indexes_of( $meta->name ),
			)
		);
	}

	/** GET /db/rows — one page of a table, sorted/filtered, LIMIT-bounded. */
	public static function rows( $request ) {
		global $wpdb;
		self::$needles = null;
		$meta = self::resolve_table( $request->get_param( 'table' ) );
		if ( ! $meta ) {
			return new WP_Error( 'minn_db_no_table', __( 'Unknown table.', 'minn-admin' ), array( 'status' => 404 ) );
		}
		list( $columns, $primary ) = self::columns_of( $meta->name );
		if ( ! $columns ) {
			return new WP_Error( 'minn_db_no_columns', __( 'Could not read the table structure.', 'minn-admin' ), array( 'status' => 500 ) );
		}
		$names    = wp_list_pluck( $columns, 'name' );
		$ident    = self::quote_ident( $meta->name );
		$per_page = min( 100, max( 1, (int) ( $request->get_param( 'per_page' ) ?: 50 ) ) );
		$page     = max( 1, (int) ( $request->get_param( 'page' ) ?: 1 ) );

		// Sort: whitelisted column only. Default = primary key DESC (recent
		// rows first on log-shaped tables); no PK means natural order.
		$orderby = (string) $request->get_param( 'orderby' );
		$order   = 'asc' === strtolower( (string) $request->get_param( 'order' ) ) ? 'ASC' : 'DESC';
		// A credential column is never a sort key (ordering leaks its value),
		// nor is a long text or binary one, where a copy of a credential can
		// sit and a sort over crafted neighbours would read it the same way.
		$types = wp_list_pluck( $columns, 'type', 'name' );
		if ( ! in_array( $orderby, $names, true ) || ! self::sortable( $meta->name, $orderby, (string) ( $types[ $orderby ] ?? '' ) ) ) {
			$orderby = '';
		}
		$sorted_default = false;
		if ( '' === $orderby && count( $primary ) === 1 && ! self::is_secret_column( $meta->name, $primary[0] ) ) {
			$orderby        = $primary[0];
			$sorted_default = true;
		}
		$order_sql = $orderby ? ' ORDER BY ' . self::quote_ident( $orderby ) . ' ' . $order : '';

		// Per-column contains-filter: whitelisted column, LIKE-escaped value.
		$count_cap = self::COUNT_CAP;
		$fcol  = (string) $request->get_param( 'fcol' );
		$fq    = (string) $request->get_param( 'fq' );
		$where = '';
		// usermeta.meta_value (like the other key/value tables in
		// KEYED_SECRETS) is ordinary data on almost every row; it stays
		// searchable, with the credential rows left out of the match (below).
		$keyed = in_array( $fcol, $names, true ) ? self::keyed_secret( $meta->name, $fcol ) : null;
		// A copy without the key column has no rows to leave out by key.
		if ( $keyed && ! in_array( $keyed[0], $names, true ) ) {
			$keyed = null;
		}
		if ( '' !== $fq && in_array( $fcol, $names, true ) && self::is_secret_column( $meta->name, $fcol ) && ! $keyed ) {
			return new WP_Error( 'minn_db_secret_filter', __( 'That column holds passwords or tokens, so it cannot be searched.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		if ( '' !== $fq && in_array( $fcol, $names, true ) ) {
			$where = $wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- identifier whitelisted + backtick-quoted above.
				' WHERE ' . self::quote_ident( $fcol ) . ' LIKE %s',
				'%' . $wpdb->esc_like( $fq ) . '%'
			);
			if ( $keyed ) {
				$keys   = $keyed[1];
				$where .= $wpdb->prepare( ' AND ' . self::quote_ident( $keyed[0] ) . ' NOT IN (' . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ')', $keys ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				foreach ( isset( $keyed[2] ) ? (array) $keyed[2] : array() as $shape ) {
					$where .= $wpdb->prepare( ' AND ' . self::quote_ident( $keyed[0] ) . ' NOT LIKE %s', $wpdb->esc_like( $shape[0] ) . '%' . $wpdb->esc_like( $shape[1] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				}
			}
			// A cell holding a copy of a credential prints redacted, so a value
			// search must not answer for it either: "does this substring
			// occur" recovers a redacted value a character at a time.
			// Compared as bytes: a copy is byte-identical, and a collation-aware
			// LIKE per needle took seconds over a large options table where
			// the byte compare takes a tenth of that. The count then stops at
			// NEEDLE_COUNT_CAP rows, which bounds the work on a broad search.
			if ( ! self::is_activity_log( $meta->name ) && self::needles_capped() ) {
				return new WP_Error( 'minn_db_search_capped', __( 'This site holds too many credentials for Minn to check a value search against, so values cannot be searched here.', 'minn-admin' ), array( 'status' => 400 ) );
			}
			if ( ! self::is_activity_log( $meta->name ) && self::credential_needles() ) {
				$count_cap = self::NEEDLE_COUNT_CAP;
				foreach ( array_keys( self::credential_needles() ) as $needle ) {
					$where .= $wpdb->prepare( ' AND ' . self::quote_ident( $fcol ) . ' NOT LIKE CAST(%s AS BINARY)', '%' . $wpdb->esc_like( (string) $needle ) . '%' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				}
			}
		} else {
			$fcol = '';
			$fq   = '';
		}
		// Rows whose name carries a key never come back, filtered or not.
		$hide = self::hidden_rows_sql( $meta->name, $names );
		if ( '' !== $hide ) {
			$where = $where ? $where . ' AND ' . $hide : ' WHERE ' . $hide;
		}

		// Count. Unfiltered: information_schema estimate, verified exactly
		// only when small. Filtered: exact but capped (the subquery LIMIT
		// stops the scan at COUNT_CAP + 1 rows).
		$approx = false;
		if ( $where ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- built from whitelisted parts; value prepared above.
			$total  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM (SELECT 1 FROM {$ident}{$where} LIMIT " . ( $count_cap + 1 ) . ') x' );
			$capped = $total > $count_cap;
			if ( $capped ) {
				$total  = $count_cap;
				$approx = true;
			}
		} else {
			$total = (int) $meta->rows_est;
			if ( $total <= self::EXACT_MAX ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- whitelisted identifier.
				$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$ident}" );
			} else {
				$approx = true;
			}
		}

		// Paging window: offsets never pass WINDOW (deep OFFSET on an
		// unindexed ordering is a table-killer; filters reach the tail).
		$window    = min( max( $total, 0 ), self::WINDOW );
		$max_pages = max( 1, (int) ceil( $window / $per_page ) );
		$page      = min( $page, $max_pages );
		$offset    = ( $page - 1 ) * $per_page;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- identifiers whitelisted, limits are ints.
		$raw = $wpdb->get_results( "SELECT * FROM {$ident}{$where}{$order_sql} LIMIT {$per_page} OFFSET {$offset}", ARRAY_N );

		$rows = array();
		foreach ( (array) $raw as $r ) {
			$cells = array();
			$assoc = array_combine( $names, array_slice( array_values( $r ), 0, count( $names ) ) ) ?: array();
			foreach ( $r as $i => $v ) {
				$col     = isset( $names[ $i ] ) ? $names[ $i ] : '';
				$cells[] = self::shown_cell( $meta->name, $col, $assoc + array( $col => $v ), self::CELL_CAP_LIST );
			}
			$rows[] = $cells;
		}

		// Say which columns cannot be sorted (they can hold a credential), so
		// the grid does not offer a sort the server will refuse.
		foreach ( $columns as &$col ) {
			$col['sortable'] = self::sortable( $meta->name, $col['name'], (string) $col['type'] );
		}
		unset( $col );
		return rest_ensure_response(
			array(
				'table'      => $meta->name,
				'engine'     => (string) $meta->engine,
				'collation'  => (string) $meta->collation,
				'size_human' => size_format( (int) $meta->size, 1 ),
				'columns'    => $columns,
				'primary'    => $primary,
				'rows'       => $rows,
				'total'      => $total,
				'approx'     => $approx,
				'window'     => min( self::WINDOW, $count_cap ),
				'page'       => $page,
				'per_page'   => $per_page,
				'orderby'    => $orderby,
				'order'      => strtolower( $order ),
				'sorted_default' => $sorted_default,
				'fcol'       => $fcol,
				'fq'         => $fq,
			)
		);
	}

	/** GET /db/row — one row by primary key, with the roomy per-cell cap. */
	public static function row( $request ) {
		global $wpdb;
		self::$needles = null;
		$meta = self::resolve_table( $request->get_param( 'table' ) );
		if ( ! $meta ) {
			return new WP_Error( 'minn_db_no_table', __( 'Unknown table.', 'minn-admin' ), array( 'status' => 404 ) );
		}
		list( $columns, $primary ) = self::columns_of( $meta->name );
		$pk = json_decode( (string) $request->get_param( 'pk' ), true );
		if ( ! $primary || ! is_array( $pk ) || array_diff( array_keys( $pk ), $primary ) || count( $pk ) !== count( $primary )
			|| count( array_filter( $pk, 'is_scalar' ) ) !== count( $pk ) ) {
			return new WP_Error( 'minn_db_bad_pk', __( 'This table has no usable primary key.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		$where = array();
		foreach ( $primary as $col ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- identifier from SHOW COLUMNS, backtick-quoted.
			$where[] = $wpdb->prepare( self::quote_ident( $col ) . ' = %s', (string) $pk[ $col ] );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- identifiers whitelisted; values prepared above.
		$raw = $wpdb->get_row( 'SELECT * FROM ' . self::quote_ident( $meta->name ) . ' WHERE ' . implode( ' AND ', $where ) . ' LIMIT 1', ARRAY_A );
		if ( null === $raw || self::is_hidden_row( $meta->name, $raw ) ) {
			return new WP_Error( 'minn_db_no_row', __( 'Row not found.', 'minn-admin' ), array( 'status' => 404 ) );
		}
		$cells = array();
		foreach ( $columns as $c ) {
			$cells[] = self::shown_cell( $meta->name, $c['name'], $raw, self::CELL_CAP_DETAIL );
		}
		return rest_ensure_response(
			array(
				'table'   => $meta->name,
				'columns' => $columns,
				'primary' => $primary,
				'cells'   => $cells,
			)
		);
	}

	/*
	 * ===== Health checks =====
	 *
	 * Every statement below is AUTHORED: no request parameter reaches any of
	 * this SQL, so the checks add no identifier or injection surface over the
	 * viewer's existing envelope. Scans are bounded by the same COUNT_CAP
	 * subquery idiom as rows(), and skipped entirely on tables estimated over
	 * SCAN_MAX_ROWS, so this stays polite on the sites that need it most.
	 *
	 * The only remedy a check ever offers is a WP-CLI command to COPY. Minn
	 * runs no cleanup itself: read-only is the product (docs/native-editors.md).
	 */

	/** Bounded COUNT(*) over an authored FROM clause. Returns [ count, capped ]. */
	private static function bounded_count( $from_sql ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- authored SQL; no request input reaches this.
		$n = (int) $wpdb->get_var( "SELECT COUNT(*) FROM (SELECT 1 FROM {$from_sql} LIMIT " . ( self::COUNT_CAP + 1 ) . ') x' );
		return array( min( $n, self::COUNT_CAP ), $n > self::COUNT_CAP );
	}

	/**
	 * Estimated rows for a table, or -1 when it does not exist. Read from the
	 * table list, not resolve_table(): a check runs for whoever happens to
	 * fill the shared cache, and only counts reach the result.
	 */
	private static function rows_est( $name ) {
		foreach ( self::table_index() as $t ) {
			if ( 0 === strcasecmp( (string) $t->name, (string) $name ) ) {
				return (int) $t->rows_est;
			}
		}
		return -1;
	}

	/**
	 * Shape one scan-backed check. Skips the scan (severity info) when the
	 * table is missing or estimated too large to count cheaply.
	 */
	private static function scan_check( $args ) {
		$est = self::rows_est( $args['table'] );
		if ( $est < 0 ) {
			return null; // table absent: the check simply does not apply here.
		}
		$check = array(
			'label'   => $args['label'],
			'table'   => $args['table'],
			'command' => isset( $args['command'] ) ? $args['command'] : null,
		);
		if ( $est > self::SCAN_MAX_ROWS ) {
			$check['severity'] = 'info';
			$check['value']    = __( 'Not checked', 'minn-admin' );
			$check['detail']   = __( 'This table is too large to count cheaply, so Minn does not scan it. Run the command below to check it yourself.', 'minn-admin' );
			return $check;
		}
		list( $count, $capped ) = self::bounded_count( $args['from'] );
		$check['severity']      = $count > 0 ? $args['when_found'] : 'ok';
		$check['value']         = $capped
			? number_format_i18n( $count ) . '+'
			: number_format_i18n( $count );
		$check['detail']        = $count > 0 ? $args['detail'] : $args['clear'];
		if ( 0 === $count ) {
			$check['command'] = null;
		}
		return $check;
	}

	/**
	 * GET /db/health — fixed read-only checks over this install's storage.
	 * Cached briefly so the System page's summary row costs nothing; ?refresh=1
	 * recomputes (a recompute is only ever more reads).
	 */
	public static function health( $request = null ) {
		$fresh = $request ? rest_sanitize_boolean( $request->get_param( 'refresh' ) ) : false;
		$data  = self::health_data( $fresh );
		// The run is shared by every viewer, and a row's table opens the
		// browser on it: a table this viewer may not open is not offered.
		// A row whose detail or command names such a table (by its table, or
		// in the list it prints) keeps its label, count and severity, and
		// offers neither.
		self::$hidden = array();
		foreach ( (array) ( $data['checks'] ?? array() ) as $i => $c ) {
			$named = isset( $c['names'] ) && is_array( $c['names'] ) ? $c['names'] : array();
			if ( ! empty( $c['table'] ) ) {
				$named[] = (string) $c['table'];
				if ( self::store_table_hidden( (string) $c['table'] ) ) {
					$data['checks'][ $i ]['table'] = null;
				}
			}
			foreach ( $named as $name ) {
				if ( self::store_table_hidden( (string) $name ) ) {
					$data['checks'][ $i ]['detail']  = '';
					$data['checks'][ $i ]['command'] = null;
					break;
				}
			}
			unset( $data['checks'][ $i ]['names'] );
		}
		return rest_ensure_response( $data );
	}

	/** Cached check run. Shared by the route and the System page row. */
	public static function health_data( $fresh = false ) {
		if ( ! $fresh ) {
			$cached = get_transient( 'minn_admin_db_health' );
			if ( is_array( $cached ) && isset( $cached['checks'] ) ) {
				return $cached;
			}
		}
		$out = self::run_checks();
		set_transient( 'minn_admin_db_health', $out, self::HEALTH_TTL );
		return $out;
	}

	/**
	 * The System page's one-line summary of this surface, or null when the
	 * checks cannot be read. Shape matches the other system checks.
	 */
	public static function system_check() {
		try {
			$data = self::health_data();
		} catch ( \Throwable $e ) {
			return null;
		}
		$warn = (int) $data['warnings'];
		return array(
			'label'  => __( 'Database hygiene', 'minn-admin' ),
			'status' => $warn > 0 ? 'warn' : 'pass',
			'goto'   => 'dbhealth',
			'detail' => $warn > 0
				? sprintf(
					/* translators: %s: number of database checks needing attention. */
					_n(
						'%s storage check needs attention',
						'%s storage checks need attention',
						$warn,
						'minn-admin'
					),
					number_format_i18n( $warn )
				)
				: __( 'Orphaned rows, indexes and engines all look healthy', 'minn-admin' ),
		);
	}

	private static function run_checks() {
		$checks = array();
		foreach ( self::check_list() as $id => $fn ) {
			try {
				$c = call_user_func( $fn );
			} catch ( \Throwable $e ) {
				continue; // one odd schema can never break the page
			}
			if ( is_array( $c ) ) {
				$c['id']  = $id;
				$checks[] = $c;
			}
		}
		$rank = array(
			'warn' => 0,
			'info' => 1,
			'ok'   => 2,
		);
		usort(
			$checks,
			function ( $a, $b ) use ( $rank ) {
				$ra = isset( $rank[ $a['severity'] ] ) ? $rank[ $a['severity'] ] : 3;
				$rb = isset( $rank[ $b['severity'] ] ) ? $rank[ $b['severity'] ] : 3;
				return $ra === $rb ? strcmp( $a['label'], $b['label'] ) : $ra - $rb;
			}
		);
		$warn = 0;
		foreach ( $checks as $c ) {
			if ( 'warn' === $c['severity'] ) {
				$warn++;
			}
		}
		return array(
			'checks'   => $checks,
			'warnings' => $warn,
			'scan_max' => self::SCAN_MAX_ROWS,
		);
	}

	/** The registry. Each entry returns a check array, or null to skip. */
	private static function check_list() {
		global $wpdb;
		return array(

			'no_primary_key' => function () use ( $wpdb ) {
				$rows = $wpdb->get_col(
					$wpdb->prepare(
						'SELECT t.table_name FROM information_schema.TABLES t
						 LEFT JOIN information_schema.STATISTICS s
						   ON s.table_schema = t.table_schema AND s.table_name = t.table_name
						   AND s.index_name = %s
						 WHERE t.table_schema = %s AND t.table_type = %s AND s.index_name IS NULL
						 ORDER BY t.table_name ASC',
						'PRIMARY',
						DB_NAME,
						'BASE TABLE'
					)
				);
				// Scope to THIS site's tables. table_schema = DB_NAME alone
				// enumerates every tenant on a network, and the names are
				// imploded into a user-visible detail string.
				$rows = self::scope_to_site( is_array( $rows ) ? $rows : array() );
				return array(
					'label'    => __( 'Tables without a primary key', 'minn-admin' ),
					'severity' => $rows ? 'warn' : 'ok',
					'value'    => number_format_i18n( count( $rows ) ),
					'names'    => array_slice( $rows, 0, 8 ),
					'detail'   => $rows
						? sprintf(
							/* translators: %s: comma-separated list of database table names. */
							__( 'These tables have no primary key, which breaks row-level replication and confuses backup and migration tools: %s', 'minn-admin' ),
							implode( ', ', array_slice( $rows, 0, 8 ) )
						)
						: __( 'Every table has a primary key.', 'minn-admin' ),
				);
			},

			'storage_engine' => function () {
				$old   = array();
				$names = array();
				foreach ( self::table_index() as $t ) {
					if ( $t->engine && 0 !== strcasecmp( (string) $t->engine, 'InnoDB' ) ) {
						$old[]   = $t->name . ' (' . $t->engine . ')';
						$names[] = $t->name;
					}
				}
				return array(
					'label'    => __( 'Storage engine', 'minn-admin' ),
					'severity' => $old ? 'warn' : 'ok',
					'names'    => array_slice( $names, 0, 8 ),
					'value'    => $old ? number_format_i18n( count( $old ) ) : 'InnoDB',
					'detail'   => $old
						? sprintf(
							/* translators: %s: comma-separated list of tables and their storage engines. */
							__( 'These tables do not use InnoDB, so they miss row-level locking and crash recovery: %s', 'minn-admin' ),
							implode( ', ', array_slice( $old, 0, 8 ) )
						)
						: __( 'Every table uses InnoDB.', 'minn-admin' ),
					'command'  => $old ? array(
						'label' => __( 'Convert a table', 'minn-admin' ),
						'text'  => 'wp db query "ALTER TABLE ' . preg_replace( '/ .*/', '', $old[0] ) . ' ENGINE=InnoDB"',
						'hint'  => __( 'Back up first. Converting locks the table while it runs.', 'minn-admin' ),
					) : null,
				);
			},

			'fragmentation' => function () {
				$worst = null;
				$total = 0;
				foreach ( self::table_index() as $t ) {
					$free   = (int) $t->data_free;
					$size   = (int) $t->size;
					$total += $free;
					if ( $free > self::FRAG_MIN && $size > 0 && ( $free / $size ) > self::FRAG_SHARE ) {
						if ( ! $worst || $free > (int) $worst->data_free ) {
							$worst = $t;
						}
					}
				}
				return array(
					'label'    => __( 'Reclaimable space', 'minn-admin' ),
					'severity' => $worst ? 'warn' : 'ok',
					'value'    => size_format( $total, 1 ),
					'table'    => $worst ? $worst->name : null,
					'detail'   => $worst
						? sprintf(
							/* translators: 1: table name, 2: reclaimable size (e.g. "82.0 MB"). */
							__( '%1$s alone is holding %2$s of free space inside its own file. Optimising rewrites the table and returns it to the disk.', 'minn-admin' ),
							$worst->name,
							size_format( (int) $worst->data_free, 1 )
						)
						: __( 'No table is holding a significant amount of reclaimable space.', 'minn-admin' ),
					'command'  => $worst ? array(
						'label' => __( 'Optimise tables', 'minn-admin' ),
						'text'  => 'wp db optimize',
						'hint'  => __( 'Back up first. Optimising locks each table while it runs.', 'minn-admin' ),
					) : null,
				);
			},

			'postmeta_index' => function () use ( $wpdb ) {
				$meta = self::resolve_table( $wpdb->postmeta );
				if ( ! $meta ) {
					return null;
				}
				$composite = false;
				foreach ( self::indexes_of( $meta->name ) as $i ) {
					$cols = $i['columns'];
					if ( count( $cols ) >= 2 && 0 === stripos( $cols[0], 'post_id' ) && 0 === stripos( $cols[1], 'meta_key' ) ) {
						$composite = true;
					}
				}
				return array(
					'label'    => __( 'Post meta lookup index', 'minn-admin' ),
					'table'    => $meta->name,
					'severity' => $composite ? 'ok' : 'warn',
					'value'    => $composite ? __( 'Present', 'minn-admin' ) : __( 'Missing', 'minn-admin' ),
					'detail'   => $composite
						? __( 'A combined post_id and meta_key index is present, so meta lookups stay fast.', 'minn-admin' )
						: __( 'Lookups by post and meta key fall back to two separate indexes. On sites with heavy meta use (WooCommerce, event and booking plugins) a combined index is a large, low-risk speed win.', 'minn-admin' ),
					'command'  => $composite ? null : array(
						'label' => __( 'Add the index', 'minn-admin' ),
						'text'  => 'wp db query "ALTER TABLE ' . $meta->name . ' ADD INDEX post_id_meta_key (post_id, meta_key(191))"',
						'hint'  => __( 'Back up first. Adding an index locks the table briefly.', 'minn-admin' ),
					),
				);
			},

			'autoincrement_headroom' => function () use ( $wpdb ) {
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						'SELECT t.table_name AS name, t.auto_increment AS next_id, c.column_type AS col_type
						 FROM information_schema.TABLES t
						 JOIN information_schema.COLUMNS c
						   ON c.table_schema = t.table_schema AND c.table_name = t.table_name
						   AND c.extra LIKE %s
						 WHERE t.table_schema = %s AND t.auto_increment IS NOT NULL',
						'%auto_increment%',
						DB_NAME
					)
				);
				$limits = array(
					'tinyint'   => array( 127, 255 ),
					'smallint'  => array( 32767, 65535 ),
					'mediumint' => array( 8388607, 16777215 ),
					'int'       => array( 2147483647, 4294967295 ),
					'bigint'    => array( 9223372036854775807, 18446744073709551615 ),
				);
				$tight = array();
				$mine  = self::site_table_names();
				foreach ( (array) $rows as $r ) {
					// Same prefix scoping as the check above.
					if ( ! isset( $mine[ strtolower( (string) $r->name ) ] ) ) {
						continue;
					}
					$type = strtolower( (string) $r->col_type );
					$base = preg_replace( '/\(.*/', '', $type );
					$base = trim( preg_replace( '/\s.*/', '', $base ) );
					if ( ! isset( $limits[ $base ] ) ) {
						continue;
					}
					$max = false !== strpos( $type, 'unsigned' ) ? $limits[ $base ][1] : $limits[ $base ][0];
					if ( $max > 0 && ( (float) $r->next_id / (float) $max ) > 0.8 ) {
						$tight[] = $r->name;
					}
				}
				return array(
					'label'    => __( 'Auto-increment headroom', 'minn-admin' ),
					'severity' => $tight ? 'warn' : 'ok',
					'value'    => $tight ? number_format_i18n( count( $tight ) ) : __( 'Healthy', 'minn-admin' ),
					'table'    => $tight ? $tight[0] : null,
					'names'    => array_slice( $tight, 0, 8 ),
					'detail'   => $tight
						? sprintf(
							/* translators: %s: comma-separated list of database table names. */
							__( 'These tables are within 20 percent of the largest id their column type can store. Once the ceiling is reached, new rows stop being written: %s', 'minn-admin' ),
							implode( ', ', array_slice( $tight, 0, 8 ) )
						)
						: __( 'No table is close to exhausting its id column.', 'minn-admin' ),
				);
			},

			'orphan_postmeta' => function () use ( $wpdb ) {
				return self::scan_check(
					array(
						'table'      => $wpdb->postmeta,
						'label'      => __( 'Orphaned post meta', 'minn-admin' ),
						'from'       => "{$wpdb->postmeta} pm LEFT JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE p.ID IS NULL",
						'when_found' => 'warn',
						'detail'     => __( 'These meta rows belong to posts that no longer exist. They are dead weight in every query that touches post meta.', 'minn-admin' ),
						'clear'      => __( 'Every meta row belongs to a post that still exists.', 'minn-admin' ),
						'command'    => array(
							'label' => __( 'Delete them', 'minn-admin' ),
							'text'  => 'wp db query "DELETE pm FROM ' . $wpdb->postmeta . ' pm LEFT JOIN ' . $wpdb->posts . ' p ON p.ID = pm.post_id WHERE p.ID IS NULL"',
							'hint'  => __( 'Back up first. This permanently deletes rows.', 'minn-admin' ),
						),
					)
				);
			},

			'orphan_usermeta' => function () use ( $wpdb ) {
				return self::scan_check(
					array(
						'table'      => $wpdb->usermeta,
						'label'      => __( 'Orphaned user meta', 'minn-admin' ),
						'from'       => "{$wpdb->usermeta} um LEFT JOIN {$wpdb->users} u ON u.ID = um.user_id WHERE u.ID IS NULL",
						'when_found' => 'warn',
						'detail'     => __( 'These meta rows belong to users who no longer exist, usually left behind by a plugin that removed accounts directly.', 'minn-admin' ),
						'clear'      => __( 'Every meta row belongs to a user who still exists.', 'minn-admin' ),
						'command'    => array(
							'label' => __( 'Delete them', 'minn-admin' ),
							'text'  => 'wp db query "DELETE um FROM ' . $wpdb->usermeta . ' um LEFT JOIN ' . $wpdb->users . ' u ON u.ID = um.user_id WHERE u.ID IS NULL"',
							'hint'  => __( 'Back up first. This permanently deletes rows.', 'minn-admin' ),
						),
					)
				);
			},

			'orphan_term_relationships' => function () use ( $wpdb ) {
				return self::scan_check(
					array(
						'table'      => $wpdb->term_relationships,
						'label'      => __( 'Orphaned term relationships', 'minn-admin' ),
						'from'       => "{$wpdb->term_relationships} tr LEFT JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tt.term_taxonomy_id IS NULL",
						'when_found' => 'warn',
						'detail'     => __( 'These rows link content to categories or tags that no longer exist.', 'minn-admin' ),
						'clear'      => __( 'Every relationship points at a term that still exists.', 'minn-admin' ),
						'command'    => array(
							'label' => __( 'Delete them', 'minn-admin' ),
							'text'  => 'wp db query "DELETE tr FROM ' . $wpdb->term_relationships . ' tr LEFT JOIN ' . $wpdb->term_taxonomy . ' tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tt.term_taxonomy_id IS NULL"',
							'hint'  => __( 'Back up first. This permanently deletes rows.', 'minn-admin' ),
						),
					)
				);
			},

			'revisions' => function () use ( $wpdb ) {
				return self::scan_check(
					array(
						'table'      => $wpdb->posts,
						'label'      => __( 'Stored revisions', 'minn-admin' ),
						'from'       => $wpdb->prepare( "{$wpdb->posts} WHERE post_type = %s", 'revision' ),
						'when_found' => 'info',
						'detail'     => __( 'Revisions are the editor safety net, so a large number is normal and not a fault. Trimming them is only worthwhile if the posts table has grown unwieldy.', 'minn-admin' ),
						'clear'      => __( 'No revisions are stored.', 'minn-admin' ),
						'command'    => array(
							'label' => __( 'Delete all revisions', 'minn-admin' ),
							'text'  => 'wp post delete $(wp post list --post_type=revision --format=ids) --force',
							'hint'  => __( 'Back up first. This removes every saved revision permanently.', 'minn-admin' ),
						),
					)
				);
			},

			'spam_comments' => function () use ( $wpdb ) {
				return self::scan_check(
					array(
						'table'      => $wpdb->comments,
						'label'      => __( 'Spam and trashed comments', 'minn-admin' ),
						'from'       => $wpdb->prepare( "{$wpdb->comments} WHERE comment_approved IN ( %s, %s )", 'spam', 'trash' ),
						'when_found' => 'info',
						'detail'     => __( 'Spam and trashed comments stay in the database until they are emptied. WordPress clears them on its own after a while.', 'minn-admin' ),
						'clear'      => __( 'No spam or trashed comments are waiting.', 'minn-admin' ),
						'command'    => array(
							'label' => __( 'Delete spam', 'minn-admin' ),
							'text'  => 'wp comment delete $(wp comment list --status=spam --format=ids) --force',
							'hint'  => __( 'Back up first. This permanently deletes the comments.', 'minn-admin' ),
						),
					)
				);
			},

			'wc_sessions' => function () use ( $wpdb ) {
				$table = $wpdb->prefix . 'woocommerce_sessions';
				return self::scan_check(
					array(
						'table'      => $table,
						'label'      => __( 'Expired WooCommerce sessions', 'minn-admin' ),
						'from'       => "{$table} WHERE session_expiry < UNIX_TIMESTAMP()",
						'when_found' => 'warn',
						'detail'     => __( 'Expired cart sessions should be cleared by a scheduled WooCommerce job. A large backlog usually means that job has stopped running.', 'minn-admin' ),
						'clear'      => __( 'No expired sessions are left behind.', 'minn-admin' ),
						'command'    => array(
							'label' => __( 'Delete expired sessions', 'minn-admin' ),
							'text'  => 'wp db query "DELETE FROM ' . $table . ' WHERE session_expiry < UNIX_TIMESTAMP()"',
							'hint'  => __( 'Back up first. Shoppers with an expired cart lose it, which has already happened by definition.', 'minn-admin' ),
						),
					)
				);
			},

			'action_scheduler' => function () use ( $wpdb ) {
				$table = $wpdb->prefix . 'actionscheduler_actions';
				return self::scan_check(
					array(
						'table'      => $table,
						'label'      => __( 'Action Scheduler backlog', 'minn-admin' ),
						'from'       => $wpdb->prepare( "{$table} WHERE status IN ( %s, %s )", 'pending', 'failed' ),
						'when_found' => 'info',
						'detail'     => __( 'Pending and failed background jobs. A steady backlog is normal on a busy store; a very large one suggests the queue is not draining.', 'minn-admin' ),
						'clear'      => __( 'No pending or failed background jobs.', 'minn-admin' ),
						'command'    => array(
							'label' => __( 'Clean the queue', 'minn-admin' ),
							'text'  => 'wp action-scheduler clean',
							'hint'  => __( 'Removes finished actions. Pending work is left alone.', 'minn-admin' ),
						),
					)
				);
			},
		);
	}
}
