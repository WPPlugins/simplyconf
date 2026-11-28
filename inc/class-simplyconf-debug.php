<?php
/**
 * Debug mode and the debug report.
 *
 * When something goes wrong on a customer's site ("users cannot log in", "the
 * form says undefined"), support needs facts the customer cannot easily
 * collect: versions, other plugins, what is hooked into sign-in, and what
 * actually failed. An administrator turns debug mode on under SimplyConf >
 * Settings > Support, repeats what went wrong, then copies the report into
 * their support ticket.
 *
 * - Debug mode is off by default and turns itself off after seven days.
 * - While on, SimplyConf records what fails: its own REST answers with an
 *   error, failed sign-ins (the reason code, never the username), emails
 *   WordPress could not send, fatal PHP errors in SimplyConf files, and
 *   browser-side errors from the SimplyConf forms.
 * - The log is capped at MAX_ENTRIES and stays on the site. Nothing is sent
 *   anywhere; the administrator copies or downloads the report.
 * - Secrets never enter the log or the report: keys that look like
 *   passwords, tokens or keys are replaced, and email addresses are masked.
 *
 * Add-ons can add a section to the report with the
 * `simplyconf_debug_report_sections` filter.
 *
 * @package SimplyConf
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SimplyConf_Debug {

	const OPTION_UNTIL = 'simplyconf_debug_until';
	const OPTION_LOG   = 'simplyconf_debug_log';
	const MAX_ENTRIES  = 200;
	const DURATION     = 7 * DAY_IN_SECONDS;
	const MAX_TEXT     = 500;

	/**
	 * Hooks where other plugins most often break SimplyConf, grouped by the
	 * ticket they cause: sign-in failing (captcha, SSO, redirects), the
	 * portal blank or "not allowed" (security plugins restricting the REST
	 * API), and emails not arriving (SMTP and mail plugins).
	 */
	const KEY_HOOKS = array(
		'Sign-in'         => array( 'authenticate', 'wp_authenticate_user', 'wp_login_failed', 'wp_login', 'login_redirect', 'wp_redirect' ),
		'REST API access' => array( 'rest_authentication_errors', 'rest_pre_dispatch', 'rest_request_before_callbacks', 'rest_endpoints' ),
		'Email'           => array( 'pre_wp_mail', 'wp_mail', 'phpmailer_init', 'wp_mail_from', 'wp_mail_content_type' ),
	);

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );

		if ( ! self::is_on() ) {
			return;
		}
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'record_rest_failure' ), 999, 3 );
		// First, before any plugin that redirects failed logins and exits.
		add_action( 'wp_login_failed', array( __CLASS__, 'record_login_failure' ), PHP_INT_MIN, 2 );
		add_action( 'wp_mail_failed', array( __CLASS__, 'record_mail_failure' ) );
		add_action( 'shutdown', array( __CLASS__, 'record_fatal_error' ) );
		add_action( 'wp_footer', array( __CLASS__, 'flag_scripts' ), 1 );
		add_action( 'admin_footer', array( __CLASS__, 'flag_scripts' ), 1 );
	}

	// ─── STATE ──────────────────────────────────────────────────────────────

	public static function is_on() {
		return (int) get_option( self::OPTION_UNTIL, 0 ) > time();
	}

	public static function until() {
		$until = (int) get_option( self::OPTION_UNTIL, 0 );
		return $until > time() ? $until : 0;
	}

	public static function turn_on() {
		update_option( self::OPTION_UNTIL, time() + self::DURATION, false );
		self::write( 'debug', 'Debug mode turned on', array() );
	}

	public static function turn_off() {
		delete_option( self::OPTION_UNTIL );
	}

	public static function entries() {
		$log = get_option( self::OPTION_LOG, array() );
		return is_array( $log ) ? $log : array();
	}

	public static function clear() {
		delete_option( self::OPTION_LOG );
	}

	/**
	 * Record one entry while debug mode is on.
	 *
	 * @param string $area    Short area name: login, rest, email, php, browser.
	 * @param string $message What happened, in a sentence.
	 * @param array  $context Extra facts. Secrets are removed before saving.
	 */
	public static function log( $area, $message, $context = array() ) {
		if ( ! self::is_on() ) {
			return;
		}
		self::write( $area, $message, $context );
	}

	private static function write( $area, $message, $context ) {
		$entry = array(
			'time'    => gmdate( 'Y-m-d H:i:s' ),
			'area'    => substr( sanitize_key( $area ), 0, 20 ),
			'message' => self::clean_text( $message ),
			'context' => self::redact( (array) $context ),
		);
		$log   = self::entries();
		$log[] = $entry;
		if ( count( $log ) > self::MAX_ENTRIES ) {
			$log = array_slice( $log, -self::MAX_ENTRIES );
		}
		update_option( self::OPTION_LOG, $log, false );
	}

	// ─── REDACTION ──────────────────────────────────────────────────────────

	/** Keys whose values are never kept. */
	private static function is_secret_key( $key ) {
		return (bool) preg_match( '/pass|secret|token|key|nonce|authoriz|cookie|signature|card|cvc|iban/i', (string) $key );
	}

	public static function redact( $data, $depth = 0 ) {
		if ( $depth > 4 ) {
			return '[…]';
		}
		$clean = array();
		foreach ( (array) $data as $key => $value ) {
			if ( self::is_secret_key( $key ) ) {
				$clean[ $key ] = '[removed]';
			} elseif ( is_array( $value ) || is_object( $value ) ) {
				$clean[ $key ] = self::redact( (array) $value, $depth + 1 );
			} elseif ( is_bool( $value ) || is_int( $value ) || is_float( $value ) || null === $value ) {
				$clean[ $key ] = $value;
			} else {
				$clean[ $key ] = self::clean_text( $value );
			}
		}
		return $clean;
	}

	/** Plain text, emails masked, long values cut. */
	public static function clean_text( $text ) {
		$text = wp_strip_all_tags( (string) $text );
		$text = preg_replace_callback(
			'/([A-Z0-9._%+-])[A-Z0-9._%+-]*@([A-Z0-9.-]+\.[A-Z]{2,})/i',
			static function ( $m ) {
				return $m[1] . '***@' . $m[2];
			},
			$text
		);
		// Bearer tokens and JWTs that end up inside a message.
		$text = preg_replace( '/\beyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9._-]+/', '[removed]', $text );
		if ( strlen( $text ) > self::MAX_TEXT ) {
			$text = substr( $text, 0, self::MAX_TEXT ) . '…';
		}
		return $text;
	}

	// ─── RECORDERS ──────────────────────────────────────────────────────────

	/**
	 * Record SimplyConf REST answers that report a failure.
	 *
	 * @param WP_REST_Response $response
	 * @param WP_REST_Server   $server
	 * @param WP_REST_Request  $request
	 */
	public static function record_rest_failure( $response, $server, $request ) {
		$route = (string) $request->get_route();
		if ( 0 !== strpos( $route, '/simplyconf/' ) || 0 === strpos( $route, '/simplyconf/v1/debug' ) ) {
			return $response;
		}
		$status = (int) $response->get_status();
		$data   = $response->get_data();
		$failed = $status >= 400 || ( is_array( $data ) && array_key_exists( 'success', $data ) && false === $data['success'] );
		// A logged-out visitor being told "log in first" is expected (the
		// dashboard asks on every page load), not a failure worth recording.
		if ( ! $failed || ( 401 === $status && ! is_user_logged_in() ) ) {
			return $response;
		}
		$message = '';
		$code    = '';
		// Sign-in messages name the username that was tried ("The password
		// you entered for the username …"). The login entry already has the
		// reason code, so keep only the code here.
		$is_auth = 0 === strpos( $route, '/simplyconf/v1/auth/' );
		if ( is_array( $data ) ) {
			$message = ! $is_auth && isset( $data['message'] ) && is_scalar( $data['message'] ) ? (string) $data['message'] : '';
			$code    = isset( $data['code'] ) && is_scalar( $data['code'] ) ? (string) $data['code'] : '';
		}
		self::write(
			'rest',
			sprintf( '%s %s answered %d', $request->get_method(), $route, $status ),
			array(
				'code'    => $code,
				'message' => $message,
				'user_id' => get_current_user_id(),
			)
		);
		return $response;
	}

	/**
	 * Any failed sign-in on the site, from wp-login.php or the SimplyConf form.
	 * Keeps the reason code only: the username stays out of the log.
	 */
	public static function record_login_failure( $username, $error = null ) {
		$is_form = defined( 'REST_REQUEST' ) && REST_REQUEST;
		self::write(
			'login',
			$is_form ? 'Sign-in failed on the SimplyConf form' : 'Sign-in failed',
			array(
				'reason'   => is_wp_error( $error ) ? $error->get_error_code() : 'unknown',
				'username' => username_exists( $username ) || email_exists( $username ) ? 'exists' : 'not found',
			)
		);
	}

	/** @param WP_Error $error */
	public static function record_mail_failure( $error ) {
		$data = is_wp_error( $error ) ? (array) $error->get_error_data() : array();
		self::write(
			'email',
			'WordPress could not send an email: ' . ( is_wp_error( $error ) ? $error->get_error_message() : '' ),
			array(
				'subject' => isset( $data['subject'] ) ? $data['subject'] : '',
			)
		);
	}

	/** Fatal PHP errors raised in SimplyConf files. */
	public static function record_fatal_error() {
		$error = error_get_last();
		if ( ! $error || ! in_array( $error['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR ), true ) ) {
			return;
		}
		if ( false === strpos( wp_normalize_path( (string) $error['file'] ), '/simplyconf' ) ) {
			return;
		}
		self::write(
			'php',
			'PHP fatal error: ' . $error['message'],
			array( 'file' => self::relative_path( $error['file'] ) . ':' . (int) $error['line'] )
		);
	}

	/** Tell the SimplyConf scripts on this page to report browser errors. */
	public static function flag_scripts() {
		foreach ( array( 'simplyconf', 'simplyconf-scripts' ) as $handle ) {
			if ( wp_script_is( $handle, 'enqueued' ) ) {
				wp_add_inline_script( $handle, 'window.simplyconf = window.simplyconf || {}; window.simplyconf.debug = true;', 'before' );
			}
		}
	}

	// ─── REST ───────────────────────────────────────────────────────────────

	public static function routes() {
		// On SimplyConf SaaS the report would describe our shared hosting,
		// so only network administrators (us) may use it there.
		$admin = static function () {
			if ( function_exists( 'simplyconf_is_saas' ) && simplyconf_is_saas() && ! is_super_admin() ) {
				return false;
			}
			return current_user_can( 'manage_options' );
		};
		register_rest_route(
			'simplyconf/v1',
			'/debug',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'rest_status' ),
					'permission_callback' => $admin,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'rest_toggle' ),
					'permission_callback' => $admin,
				),
			)
		);
		register_rest_route(
			'simplyconf/v1',
			'/debug/log',
			array(
				'methods'             => 'DELETE',
				'callback'            => array( __CLASS__, 'rest_clear' ),
				'permission_callback' => $admin,
			)
		);
		register_rest_route(
			'simplyconf/v1',
			'/debug/report',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest_report' ),
				'permission_callback' => $admin,
			)
		);
		// Browser errors from the SimplyConf forms. Visitors may be logged out
		// (a failed sign-in), so this is public, but it accepts nothing unless
		// debug mode is on, and it is rate limited per IP.
		register_rest_route(
			'simplyconf/v1',
			'/debug/client-log',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_client_log' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	public static function rest_status() {
		return rest_ensure_response( self::status() );
	}

	public static function status() {
		$until = self::until();
		return array(
			'enabled' => $until > 0,
			'until'   => $until ? gmdate( 'c', $until ) : null,
			'count'   => count( self::entries() ),
		);
	}

	public static function rest_toggle( WP_REST_Request $request ) {
		if ( rest_sanitize_boolean( $request->get_param( 'enabled' ) ) ) {
			self::turn_on();
		} else {
			self::turn_off();
		}
		return rest_ensure_response( self::status() );
	}

	public static function rest_clear() {
		self::clear();
		return rest_ensure_response( self::status() );
	}

	public static function rest_report( WP_REST_Request $request ) {
		return rest_ensure_response(
			array(
				'report'   => self::report( rest_sanitize_boolean( $request->get_param( 'include_event' ) ) ),
				'filename' => 'simplyconf-debug-' . gmdate( 'Y-m-d-His' ) . '.txt',
			)
		);
	}

	public static function rest_client_log( WP_REST_Request $request ) {
		if ( ! self::is_on() ) {
			return new WP_REST_Response( array( 'recorded' => false ), 202 );
		}
		$blocked = SimplyConf_Rate_Limiter::check( 'debug_client' );
		if ( $blocked ) {
			return SimplyConf_Rate_Limiter::response( $blocked );
		}
		SimplyConf_Rate_Limiter::hit( 'debug_client' );

		$kind = sanitize_key( (string) $request->get_param( 'kind' ) );
		$kind = in_array( $kind, array( 'request', 'script' ), true ) ? $kind : 'script';

		$context = array(
			'page'    => self::path_only( (string) $request->get_param( 'page' ) ),
			'status'  => (int) $request->get_param( 'status' ),
			'request' => self::clean_text( substr( (string) $request->get_param( 'request' ), 0, 200 ) ),
			'detail'  => self::clean_text( substr( (string) $request->get_param( 'detail' ), 0, self::MAX_TEXT ) ),
			'browser' => self::browser_name( isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '' ),
			'user_id' => get_current_user_id(),
		);
		$message = 'request' === $kind ? 'A request from the browser failed' : 'Browser error';
		$text    = self::clean_text( substr( (string) $request->get_param( 'message' ), 0, self::MAX_TEXT ) );
		self::write( 'browser', '' !== $text ? $message . ': ' . $text : $message, $context );

		return new WP_REST_Response( array( 'recorded' => true ), 201 );
	}

	/**
	 * "Chrome 142 on macOS" from a user agent: enough to spot a browser-only
	 * problem, without keeping the full fingerprint.
	 */
	public static function browser_name( $agent ) {
		$agent = (string) $agent;
		if ( '' === $agent ) {
			return 'unknown';
		}
		$browser = 'other browser';
		foreach ( array( 'Edg' => 'Edge', 'OPR' => 'Opera', 'SamsungBrowser' => 'Samsung Internet', 'Firefox' => 'Firefox', 'Chrome' => 'Chrome', 'Version' => 'Safari' ) as $token => $name ) {
			if ( preg_match( '#' . $token . '/(\d+)#', $agent, $m ) ) {
				$browser = $name . ' ' . $m[1];
				break;
			}
		}
		$os = 'unknown system';
		foreach ( array( 'iPhone|iPad' => 'iOS', 'Android' => 'Android', 'Windows' => 'Windows', 'Mac OS X|Macintosh' => 'macOS', 'CrOS' => 'ChromeOS', 'Linux' => 'Linux' ) as $pattern => $name ) {
			if ( preg_match( '#' . $pattern . '#', $agent ) ) {
				$os = $name;
				break;
			}
		}
		return $browser . ' on ' . $os;
	}

	// ─── REPORT ─────────────────────────────────────────────────────────────

	/**
	 * The plain-text report an administrator pastes into a support ticket.
	 *
	 * @param bool $include_event Add the Current event section (dates,
	 *                            contents, every setting). Long, so only
	 *                            when support asks for it.
	 */
	public static function report( $include_event = false ) {
		$event = self::report_event();

		$sections                         = array();
		$sections['SimplyConf']           = self::simplyconf_lines();
		$sections['SimplyConf']['Event details'] = $include_event ? 'included below' : 'not included (turn on "Include event details" if support asks)';
		if ( $include_event ) {
			$sections['Current event'] = self::event_lines( $event );
		}

		/**
		 * Add sections to the debug report. Values are 'Label' => 'value'
		 * pairs or plain lines. Never add keys, secrets or personal data:
		 * say whether a key is saved, never what it is.
		 *
		 * @param array $sections Section title => lines.
		 * @param int   $event_id The event the report describes (0 when none).
		 */
		$sections = (array) apply_filters( 'simplyconf_debug_report_sections', $sections, $event ? (int) $event->event_id : 0 );

		$sections['WordPress Settings'] = self::wordpress_lines();
		$sections['Server checks']      = self::server_lines( $event ? (int) $event->event_id : 0 );
		$sections['Theme']              = self::theme_lines();
		$sections['Active plugins']     = self::plugin_lines();
		$sections['Must-use plugins']   = self::mu_plugin_lines();
		$sections['Plugins hooked into sign-in, REST API and email'] = self::hook_lines();
		$sections['PHP error log (SimplyConf lines)']                = self::php_log_lines();
		$sections['Debug log']          = self::log_lines();

		$out  = "SimplyConf debug report\n";
		$out .= 'Generated ' . gmdate( 'Y-m-d H:i' ) . " UTC. Secrets and passwords are not included; email addresses are shortened.\n";
		foreach ( $sections as $title => $lines ) {
			$out  .= "\n== " . $title . " ==\n";
			$lines = (array) $lines;
			if ( ! $lines ) {
				$out .= "(none)\n";
				continue;
			}
			foreach ( $lines as $label => $value ) {
				$value = self::clean_text( is_scalar( $value ) ? (string) $value : wp_json_encode( self::redact( (array) $value ) ) );
				$out  .= is_int( $label ) ? $value . "\n" : $label . ': ' . $value . "\n";
			}
		}
		return $out;
	}

	/** Is this plugin file SimplyConf core or one of its add-ons? */
	private static function is_simplyconf_plugin( $file ) {
		$dir = dirname( $file );
		return 'simplyconf' === $dir || 0 === strpos( $dir, 'simplyconf-' ) || 0 === strpos( $file, 'simplyconf' );
	}

	/**
	 * Each installed add-on with its build stamp ("1.3.0-20261123.243bcd7"),
	 * read from the add-on's SIMPLYCONF_<NAME>_BUILD constant. The constant
	 * only exists while the add-on is active, so an inactive one shows its
	 * header version and says so.
	 */
	private static function addon_versions() {
		$updates = get_site_transient( 'update_plugins' );
		$lines   = array();
		foreach ( self::addon_plugins() as $slug => $info ) {
			$name     = 'SimplyConf ' . ucfirst( $slug );
			$constant = 'SIMPLYCONF_' . strtoupper( str_replace( '-', '_', $slug ) ) . '_BUILD';
			if ( ! $info['active'] ) {
				$version = $info['version'] . ' (inactive)';
			} else {
				$version = defined( $constant ) ? constant( $constant ) : $info['version'];
			}
			$lines[ $name ] = implode( ' · ', array_filter( array( $version, self::licence_text( $slug ), self::update_text( $updates, $info['file'] ) ) ) );
		}
		return $lines;
	}

	/**
	 * An add-on's licence as WordPress last stored it. Without a valid
	 * licence the add-on can be active while its screens show an upgrade
	 * prompt and its updates are refused. Keys are never read out.
	 */
	private static function licence_text( $slug ) {
		$status = (string) get_option( 'simplyconf_license_status_' . $slug, '' );
		if ( '' === $status ) {
			return get_option( 'simplyconf_license_key_' . $slug, '' ) ? 'licence key saved, not activated' : 'no licence key';
		}
		$text = 'licence ' . $status;
		$data = get_option( 'simplyconf_license_data_' . $slug, array() );
		if ( is_array( $data ) && ! empty( $data['expires'] ) ) {
			$text .= 'lifetime' === $data['expires'] ? ', never expires' : ', expires ' . substr( (string) $data['expires'], 0, 10 );
		}
		return $text;
	}

	/** "update 1.3.1 available" when WordPress knows of a newer version. */
	private static function update_text( $updates, $file ) {
		return isset( $updates->response[ $file ]->new_version ) ? 'update ' . $updates->response[ $file ]->new_version . ' available' : '';
	}

	/** Installed add-ons: slug => [ file, version, active ], sorted by slug. */
	private static function addon_plugins() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$addons = array();
		foreach ( get_plugins() as $file => $plugin ) {
			$dir = dirname( $file );
			if ( 0 !== strpos( $dir, 'simplyconf-' ) ) {
				continue;
			}
			$addons[ substr( $dir, strlen( 'simplyconf-' ) ) ] = array(
				'file'    => $file,
				'version' => $plugin['Version'],
				'active'  => is_plugin_active( $file ),
			);
		}
		ksort( $addons );
		return $addons;
	}

	private static function simplyconf_lines() {
		global $wpdb;
		$updates = get_site_transient( 'update_plugins' );
		$core    = defined( 'SIMPLYCONF_BUILD' ) ? SIMPLYCONF_BUILD : SIMPLYCONF_VERSION;
		$lines   = array_merge(
			array( 'SimplyConf' => implode( ' · ', array_filter( array( $core, self::update_text( $updates, plugin_basename( SIMPLYCONF_PATH . 'simplyconf.php' ) ) ) ) ) ),
			self::addon_versions()
		);
		$lines['Last update check']  = ! empty( $updates->last_checked ) ? gmdate( 'Y-m-d H:i', (int) $updates->last_checked ) . ' UTC' : 'never';
		$lines['Licence statuses']   = 'as last checked on Settings > Licenses (an expired licence can still read valid)';

		$table = $wpdb->prefix . 'simplyconf_events';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
			$lines['Events'] = sprintf( '%d (%d active)', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ), (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status = 1" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		} else {
			$lines['Events'] = 'events table missing';
		}
		$lines['Database version'] = (string) get_option( 'simplyconf_migration_version', 'unknown' );

		$pages = array();
		foreach ( array( 'simplyconf' => 'Dashboard', 'simplyconf_login' => 'Login', 'simplyconf_register' => 'Sign-up', 'simplyconf_registration' => 'Registration', 'simplyconf_schedule' => 'Schedule' ) as $code => $label ) {
			$path = self::shortcode_page( $code );
			if ( $path || 'simplyconf' === $code ) {
				$pages[] = $label . ' ' . ( $path ? $path : 'not found' );
			}
		}
		$lines['Pages']            = implode( ', ', $pages );
		$lines['Login rate limit'] = defined( 'SIMPLYCONF_DISABLE_RATE_LIMIT' ) && SIMPLYCONF_DISABLE_RATE_LIMIT ? 'off' : 'on';
		return $lines;
	}

	/** First published page using a shortcode, as a path, or ''. */
	private static function shortcode_page( $shortcode ) {
		global $wpdb;
		// "[simplyconf]" or "[simplyconf attr…]", not "[simplyconf_register]".
		$id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ('page','post') AND ( post_content LIKE %s OR post_content LIKE %s ) LIMIT 1",
				'%' . $wpdb->esc_like( '[' . $shortcode . ']' ) . '%',
				'%' . $wpdb->esc_like( '[' . $shortcode . ' ' ) . '%'
			)
		);
		return $id ? self::path_only( get_permalink( (int) $id ) ) : '';
	}

	/** The event the report describes: the default event, else the newest active one. */
	private static function report_event() {
		global $wpdb;
		$table = $wpdb->prefix . 'simplyconf_events';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
		return $wpdb->get_row( "SELECT * FROM {$table} ORDER BY `default` DESC, status DESC, event_id DESC LIMIT 1" );
	}

	/**
	 * The current event: dates against today's date on the site, what it
	 * contains, and its settings (secret ones as "set" or "not set").
	 */
	private static function event_lines( $event ) {
		global $wpdb;
		if ( ! $event ) {
			return array( 'No events yet.' );
		}
		$id    = (int) $event->event_id;
		$today = current_time( 'Y-m-d' );
		$lines = array(
			'Event'      => sprintf( '#%d %s (%s%s)', $id, $event->name, (int) $event->status ? 'active' : 'inactive', (int) $event->default ? ', default' : '' ),
			'Site today' => $today,
		);
		foreach ( array( 'start_date' => 'Starts', 'end_date' => 'Ends', 'deadline' => 'Submission deadline', 'review_deadline' => 'Review deadline' ) as $column => $label ) {
			$date = isset( $event->$column ) ? (string) $event->$column : '';
			if ( '' === $date || '0000-00-00' === $date ) {
				$lines[ $label ] = 'not set';
				continue;
			}
			$lines[ $label ] = $date . ( $date < $today ? ' (passed)' : '' );
		}

		$p = $wpdb->prefix . 'simplyconf_';
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from $wpdb->prefix.
		$lines['Tracks']   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}tracks WHERE event_id = %d", $id ) );
		$lines['Statuses'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}statuses WHERE event_id = %d AND type = 'abstract'", $id ) );

		$by_status = $wpdb->get_results( $wpdb->prepare( "SELECT COALESCE(s.label, CONCAT('status ', a.status)) AS label, COUNT(*) AS n FROM {$p}abstracts a LEFT JOIN {$p}statuses s ON s.status_id = a.status WHERE a.event_id = %d GROUP BY a.status, s.label ORDER BY n DESC", $id ) );
		$parts     = array();
		foreach ( (array) $by_status as $row ) {
			$parts[] = (int) $row->n . ' ' . $row->label;
		}
		$lines['Abstracts'] = $parts ? implode( ', ', $parts ) : 'none';

		$roles = $wpdb->get_results( $wpdb->prepare( "SELECT role, COUNT(*) AS n FROM {$p}event_user_roles WHERE event_id = %d GROUP BY role", $id ) );
		$parts = array();
		foreach ( (array) $roles as $row ) {
			$parts[] = (int) $row->n . ' ' . $row->role;
		}
		$lines['People'] = $parts ? implode( ', ', $parts ) : 'none';

		$settings = $wpdb->get_results( $wpdb->prepare( "SELECT category, name, type, value FROM {$p}settings WHERE event_id = %d ORDER BY category, `order`", $id ) );
		// phpcs:enable
		foreach ( (array) $settings as $row ) {
			if ( 'textarea' === $row->type ) {
				continue;
			}
			$value = (string) $row->value;
			// Keys and secrets: say whether they are saved, never what they
			// are. (Password rules like password_min_length are not secrets.)
			if ( preg_match( '/secret|token|key/i', $row->name ) ) {
				$value = '' === trim( $value ) ? 'not set' : 'set';
			} elseif ( 'boolean' === $row->type ) {
				$value = (int) $value ? 'on' : 'off';
			} elseif ( strlen( $value ) > 80 ) {
				$value = substr( $value, 0, 80 ) . '…';
			}
			$lines[ 'Setting ' . $row->category . '.' . $row->name ] = '' === $value ? '(empty)' : $value;
		}
		return $lines;
	}

	private static function wordpress_lines() {
		global $wpdb, $wp_version;
		$log = defined( 'WP_DEBUG_LOG' ) ? WP_DEBUG_LOG : false;
		return array(
			'Site URL'         => home_url(),
			'WordPress'        => $wp_version,
			'Multisite'        => is_multisite() ? 'yes' : 'no',
			'SimplyConf SaaS'  => function_exists( 'simplyconf_is_saas' ) && simplyconf_is_saas() ? 'yes' : 'no',
			'Language'         => get_locale(),
			'Timezone'         => wp_timezone_string() . ' (site time now ' . current_time( 'Y-m-d H:i' ) . ')',
			'Permalinks'       => get_option( 'permalink_structure' ) ? get_option( 'permalink_structure' ) : 'plain',
			'HTTPS'            => is_ssl() ? 'yes' : 'no',
			'REST API prefix'  => rest_get_url_prefix(),
			'Default From'     => apply_filters( 'wp_mail_from', 'wordpress@' . preg_replace( '/^www\./', '', (string) wp_parse_url( network_home_url(), PHP_URL_HOST ) ) ),
			'PHP'              => PHP_VERSION,
			'Database'         => method_exists( $wpdb, 'db_server_info' ) ? $wpdb->db_server_info() : $wpdb->db_version(),
			'Web server'       => isset( $_SERVER['SERVER_SOFTWARE'] ) && '' !== $_SERVER['SERVER_SOFTWARE'] ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : 'unknown',
			'Memory limit'     => ini_get( 'memory_limit' ) . ' (WordPress ' . ( defined( 'WP_MEMORY_LIMIT' ) ? WP_MEMORY_LIMIT : '?' ) . ')',
			'Max upload'       => size_format( wp_max_upload_size() ),
			'Max run time'     => ini_get( 'max_execution_time' ) . 's',
			'WP_DEBUG'         => defined( 'WP_DEBUG' ) && WP_DEBUG ? 'on' : 'off',
			'WP_DEBUG_LOG'     => $log ? 'on' : 'off',
			'WP-Cron'          => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? 'disabled' : 'enabled',
			'Object cache'     => wp_using_ext_object_cache() ? 'external' : 'none',
		);
	}

	/**
	 * What exports, uploads and the portal need from the server, and a live
	 * request to the SimplyConf API from the site itself: a security plugin
	 * or firewall blocking the REST API shows up here as a failure.
	 */
	private static function server_lines( $event_id = 0 ) {
		$extensions = array();
		foreach ( array( 'gd', 'imagick', 'mbstring', 'curl', 'openssl', 'zip', 'intl', 'json' ) as $ext ) {
			$extensions[] = $ext . ' ' . ( extension_loaded( $ext ) ? 'yes' : 'NO' );
		}
		$uploads = wp_upload_dir( null, false );
		$lines   = array(
			'PHP extensions'    => implode( ', ', $extensions ),
			'Uploads folder'    => empty( $uploads['error'] ) && wp_is_writable( $uploads['basedir'] ) ? 'writable' : 'NOT writable' . ( ! empty( $uploads['error'] ) ? ' (' . $uploads['error'] . ')' : '' ),
			'SimplyConf API'    => self::api_self_test( $event_id ),
		);
		return $lines;
	}

	private static function api_self_test( $event_id ) {
		$url      = add_query_arg( 'event_id', (int) $event_id, rest_url( 'simplyconf/v1/settings/public' ) );
		$started  = microtime( true );
		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 8,
				'redirection' => 0,
				'headers'     => array( 'Accept' => 'application/json' ),
			)
		);
		$ms = (int) round( ( microtime( true ) - $started ) * 1000 );
		if ( is_wp_error( $response ) ) {
			return 'could not reach it from the server: ' . $response->get_error_message();
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$json = is_array( json_decode( wp_remote_retrieve_body( $response ), true ) );
		if ( $code >= 300 && $code < 400 ) {
			return sprintf( 'redirected (HTTP %d to %s)', $code, self::path_only( wp_remote_retrieve_header( $response, 'location' ) ) );
		}
		return sprintf( 'HTTP %d, %s, %d ms', $code, $json ? 'JSON' : 'NOT JSON (blocked or replaced by another page)', $ms );
	}

	/**
	 * The last SimplyConf lines from the PHP error log, when WP_DEBUG_LOG is
	 * on. Reads only the end of the file.
	 */
	private static function php_log_lines() {
		$setting = defined( 'WP_DEBUG_LOG' ) ? WP_DEBUG_LOG : false;
		if ( ! $setting ) {
			return array( 'WP_DEBUG_LOG is off, so there is no PHP error log to read.' );
		}
		$file = is_string( $setting ) && '' !== $setting && ! in_array( strtolower( $setting ), array( 'true', '1' ), true ) ? $setting : WP_CONTENT_DIR . '/debug.log';
		if ( ! is_readable( $file ) ) {
			return array( 'The PHP error log was not found or cannot be read.' );
		}
		$size   = filesize( $file );
		$handle = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $handle ) {
			return array( 'The PHP error log cannot be opened.' );
		}
		fseek( $handle, max( 0, $size - 262144 ) );
		$tail = (string) fread( $handle, 262144 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		$matches = array();
		foreach ( preg_split( '/\r?\n/', $tail ) as $line ) {
			if ( '' !== $line && false !== stripos( $line, 'simplyconf' ) ) {
				$matches[] = $line;
			}
		}
		if ( ! $matches ) {
			return array( 'No SimplyConf lines in the last 256 KB of the log.' );
		}
		$content = wp_normalize_path( WP_CONTENT_DIR );
		$lines   = array();
		foreach ( array_slice( $matches, -20 ) as $line ) {
			$line    = str_replace( array( $content, wp_normalize_path( ABSPATH ) ), array( 'wp-content', '' ), wp_normalize_path( $line ) );
			$lines[] = substr( $line, 0, 300 );
		}
		return $lines;
	}

	private static function theme_lines() {
		$theme = wp_get_theme();
		$line  = $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' );
		if ( $theme->parent() ) {
			$line .= ' (child of ' . $theme->parent()->get( 'Name' ) . ' ' . $theme->parent()->get( 'Version' ) . ')';
		}
		return array( $line, 'Block theme: ' . ( function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() ? 'yes' : 'no' ) );
	}

	private static function plugin_lines() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$all    = get_plugins();
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$lines = array();
		foreach ( array_unique( $active ) as $file ) {
			// SimplyConf itself is listed under Versions, with build stamps.
			if ( isset( $all[ $file ] ) && ! self::is_simplyconf_plugin( $file ) ) {
				$lines[] = $all[ $file ]['Name'] . ' ' . $all[ $file ]['Version'];
			}
		}
		sort( $lines, SORT_NATURAL | SORT_FLAG_CASE );
		return $lines;
	}

	private static function mu_plugin_lines() {
		if ( ! function_exists( 'get_mu_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$lines = array();
		foreach ( get_mu_plugins() as $file => $plugin ) {
			$lines[] = ( $plugin['Name'] ? $plugin['Name'] : $file ) . ( $plugin['Version'] ? ' ' . $plugin['Version'] : '' );
		}
		return $lines;
	}

	/**
	 * Every callback on the key hooks, so a plugin that changes sign-in, the
	 * REST API or email is visible at a glance (Answyr #65: an SSO setup
	 * redirecting failed logins). Debug mode's own recorders are left out.
	 */
	private static function hook_lines() {
		global $wp_filter;
		$lines = array();
		foreach ( self::KEY_HOOKS as $group => $hooks ) {
			$lines[] = '-- ' . $group . ' --';
			foreach ( $hooks as $hook ) {
				$names = array();
				if ( ! empty( $wp_filter[ $hook ] ) ) {
					foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
						foreach ( $callbacks as $callback ) {
							$func = $callback['function'];
							if ( is_array( $func ) && isset( $func[0] ) && ( __CLASS__ === $func[0] || $func[0] instanceof self ) ) {
								continue;
							}
							$names[] = self::callback_label( $func ) . ' @' . $priority;
						}
					}
				}
				$lines[ $hook ] = $names ? implode( ', ', $names ) : '(nothing)';
			}
		}
		return $lines;
	}

	private static function callback_label( $func ) {
		try {
			if ( is_string( $func ) ) {
				if ( false !== strpos( $func, '::' ) ) {
					return $func;
				}
				$ref = new ReflectionFunction( $func );
				return $func . ( $ref->getFileName() ? ' (' . self::relative_path( $ref->getFileName() ) . ')' : '' );
			}
			if ( is_array( $func ) && isset( $func[0], $func[1] ) ) {
				$class = is_object( $func[0] ) ? get_class( $func[0] ) : (string) $func[0];
				$ref   = new ReflectionMethod( $class, (string) $func[1] );
				return $class . '::' . $func[1] . ( $ref->getFileName() ? ' (' . self::relative_path( $ref->getFileName() ) . ')' : '' );
			}
			if ( $func instanceof Closure ) {
				$ref = new ReflectionFunction( $func );
				return 'closure (' . self::relative_path( $ref->getFileName() ) . ':' . $ref->getStartLine() . ')';
			}
			if ( is_object( $func ) ) {
				return get_class( $func ) . '::__invoke';
			}
		} catch ( \Throwable $e ) {
			return 'unknown';
		}
		return 'unknown';
	}

	private static function log_lines() {
		$until = self::until();
		$lines = array(
			'Debug mode' => $until ? 'on until ' . gmdate( 'Y-m-d H:i', $until ) . ' UTC' : 'off',
		);
		$entries = self::entries();
		if ( ! $entries ) {
			$lines[] = 'No entries.';
			return $lines;
		}
		foreach ( array_reverse( $entries ) as $entry ) {
			$context = array_filter(
				(array) $entry['context'],
				static function ( $v ) {
					return '' !== $v && null !== $v && 0 !== $v && array() !== $v;
				}
			);
			$lines[] = sprintf( '[%s UTC] %s: %s%s', $entry['time'], $entry['area'], $entry['message'], $context ? ' ' . wp_json_encode( $context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) : '' );
		}
		return $lines;
	}

	// ─── HELPERS ────────────────────────────────────────────────────────────

	/** Path inside the site, without the domain or query string. */
	private static function path_only( $url ) {
		$path = wp_parse_url( (string) $url, PHP_URL_PATH );
		return $path ? $path : '/';
	}

	/** A file path relative to wp-content, so the server layout stays private. */
	private static function relative_path( $file ) {
		$file    = wp_normalize_path( (string) $file );
		$content = wp_normalize_path( WP_CONTENT_DIR );
		if ( 0 === strpos( $file, $content ) ) {
			return 'wp-content' . substr( $file, strlen( $content ) );
		}
		$abspath = wp_normalize_path( ABSPATH );
		if ( 0 === strpos( $file, $abspath ) ) {
			return substr( $file, strlen( $abspath ) );
		}
		return basename( $file );
	}
}

/**
 * Record a debug entry while debug mode is on. Safe to call anywhere.
 *
 * @param string $area    Short area name: login, rest, email, payments, …
 * @param string $message What happened.
 * @param array  $context Extra facts; secrets are removed.
 */
function simplyconf_debug_log( $area, $message, $context = array() ) {
	SimplyConf_Debug::log( $area, $message, $context );
}

SimplyConf_Debug::init();
