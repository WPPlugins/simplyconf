<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * REST API Endpoints for Authentication (login, register, forgot, reset, logout)
 * Integrates with WordPress authentication and user meta
 */
class SimplyConf_Auth_Routes {

	public function __construct() {
		add_action('rest_api_init', array( $this, 'create_auth_routes' ));
	}
	public function create_auth_routes() {
		register_rest_route(
			'simplyconf/v1',
			'/auth/login',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'login' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			'simplyconf/v1',
			'/auth/register',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'register' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			'simplyconf/v1',
			'/auth/forgot',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'forgot' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			'simplyconf/v1',
			'/auth/reset',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'reset' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			'simplyconf/v1',
			'/auth/logout',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'logout' ),
				'permission_callback' => '__return_true',
			)
		);
	}
	public function login( $req ) {
		$params   = $req->get_json_params();
		$username = sanitize_user($params['username'] ?? '');
		$password = $params['password'] ?? '';

		if (empty($username) || empty($password)) {
			return rest_ensure_response(array( 'success' => false, 'message' => 'Username and password are required.' ));
		}

		// Throttle: this username from this IP, and this IP overall.
		$blocked = SimplyConf_Rate_Limiter::check( 'login', $username )
			?: SimplyConf_Rate_Limiter::check( 'login_ip' );
		if ( $blocked ) {
			return SimplyConf_Rate_Limiter::response( $blocked );
		}

		// Verify reCAPTCHA if enabled
		$captcha_error = $this->verify_recaptcha($req, 'login');
		if ($captcha_error) {
			// reCAPTCHA v3 is score-based: a real person on a VPN can score low
			// for a whole session. The captcha already blocks the request, so a
			// low score counts only toward the loose per-IP backstop, never
			// toward locking that person's username.
			SimplyConf_Rate_Limiter::hit( 'login_ip' );
			return $captcha_error;
		}

		// REST API logins don't render other plugins' captcha widgets, so their
		// captcha checks on the authenticate hooks would always fail (BUG-F021,
		// Jetpack "Invalid security code"). Suspend ONLY those — matched by
		// name — for the duration of this login. Everything else on the hooks
		// (brute-force lockouts, two-factor, user approval, role restrictions)
		// stays in force: this endpoint must be as hard to get through as
		// wp-login.php. SimplyConf's own reCAPTCHA is verified above.
		// Jetpack Brute Force Protection decides per IP. Its callback stays on
		// the hook, but its "answer this math problem" fallback either exits
		// with an HTML page or, for a JSON login, never runs. Ask it directly
		// and answer in JSON so the block is honoured AND explained.
		$jetpack_block = $this->jetpack_login_block();
		if ( $jetpack_block ) {
			SimplyConf_Rate_Limiter::hit( 'login_ip' );
			return rest_ensure_response( array( 'success' => false, 'message' => $jetpack_block ) );
		}

		$removed_filters = $this->suspend_third_party_auth_filters();

		// Some sites send failed logins to their own page from wp_login_failed
		// (custom login pages, SSO setups: "/login/?login=failed"). Over REST
		// that turned the answer into a redirect to an HTML page and the form
		// showed "undefined" (BUG-F059). Keep every listener running (lockout
		// plugins count failures there) but answer in JSON instead of
		// following the redirect.
		$this->guard_login_redirects( $username );

		// Application passwords are for API clients, not this form. Because
		// the form posts over REST, WordPress ran its application-password
		// check too, and a mistyped password was reported as "an invalid
		// application password" instead of "incorrect password".
		$app_password_priority = has_filter( 'authenticate', 'wp_authenticate_application_password' );
		if ( false !== $app_password_priority ) {
			remove_filter( 'authenticate', 'wp_authenticate_application_password', $app_password_priority );
		}

		$user = wp_authenticate($username, $password);

		if ( false !== $app_password_priority ) {
			add_filter( 'authenticate', 'wp_authenticate_application_password', $app_password_priority, 3 );
		}

		// Restore removed filters
		$this->restore_auth_filters($removed_filters);

		if (is_wp_error($user)) {
			$this->release_login_redirects();
			// A two-factor plugin refused this login because the form can't
			// ask for the code. The password was right, so send the person to
			// wp-login.php to finish there, and back to this page afterwards.
			$handoff = $this->two_factor_handoff( $username, $password, $params['redirect_to'] ?? '' );
			if ( $handoff ) {
				return rest_ensure_response( $handoff );
			}
			SimplyConf_Rate_Limiter::hit( 'login', $username );
			SimplyConf_Rate_Limiter::hit( 'login_ip' );
			$message = $user->get_error_message();
			// A captcha check we did not recognise by name is blocking the
			// form. Say so, and point at the two fixes, instead of leaving the
			// organizer to guess.
			if ( preg_match( '/security code|captcha/i', wp_strip_all_tags( $message ) ) ) {
				$message .= ' ' . __( 'A security plugin\'s CAPTCHA is blocking this login form. Enable SimplyConf\'s built-in reCAPTCHA instead, or see "Invalid security code" in the troubleshooting guide.', 'simplyconf' );
			}
			return rest_ensure_response(
				array(
					'success' => false,
					'message' => $message,
				)
			);
		}

		SimplyConf_Rate_Limiter::clear( 'login', $username );

		// Set WordPress auth cookie so the browser session is authenticated
		wp_set_current_user($user->ID);
		wp_set_auth_cookie($user->ID, true);

		// The answer is built before wp_login runs: a "redirect after login"
		// plugin may redirect and exit there, and the guard then sends this.
		$this->login_success = array(
			'success' => true,
			'token'   => SimplyConf_JWT_Auth::generate_token( $user->ID ),
			'user'    => array(
				'ID'           => $user->ID,
				'display_name' => $user->display_name,
				'email'        => $user->user_email,
				'roles'        => $user->roles,
				'status'       => 1,
			),
		);

		// wp_signon() would fire this; setting the cookie directly does not.
		// Plugins that record last login, cap concurrent sessions, or run
		// post-login steps listen here — make this login look like any other.
		do_action( 'wp_login', $user->user_login, $user );

		$this->release_login_redirects();

		return rest_ensure_response( $this->login_success );
	}

	/**
	 * Hand a two-factor account off to wp-login.php (checklist 44, #101).
	 *
	 * The form signs in over REST and has no step for a two-factor code, so
	 * two-factor plugins refuse it (WP 2FA: "Error: API login for user
	 * disabled."). Only when the password is right and the account really
	 * uses two-factor does the answer say so; a wrong password gets the
	 * normal error, so the form never reveals which accounts use two-factor.
	 * The two-factor check itself is never skipped: it runs on wp-login.php.
	 *
	 * @param string $username    Username or email from the form.
	 * @param string $password    Password from the form.
	 * @param string $redirect_to Page to return to; this site only.
	 * @return array|null Hand-off answer, or null to report the error as is.
	 */
	private function two_factor_handoff( $username, $password, $redirect_to ) {
		$user = get_user_by( 'login', $username );
		if ( ! $user && is_email( $username ) ) {
			$user = get_user_by( 'email', $username );
		}
		if ( ! $user || ! wp_check_password( $password, $user->user_pass, $user->ID ) ) {
			return null;
		}
		if ( ! $this->user_uses_two_factor( $user ) ) {
			return null;
		}

		$back = wp_validate_redirect( esc_url_raw( (string) $redirect_to ), home_url( '/' ) );

		return array(
			'success'    => false,
			'two_factor' => true,
			'login_url'  => wp_login_url( $back ),
			'message'    => __( 'This account uses two-step verification. Taking you to the sign-in page to enter your code…', 'simplyconf' ),
		);
	}

	/**
	 * Whether a two-factor plugin has the user enrolled.
	 *
	 * Knows WP 2FA (tested), Two Factor and Wordfence Login Security. Other
	 * plugins can answer through the simplyconf_user_uses_two_factor filter.
	 *
	 * @param WP_User $user The account.
	 * @return bool
	 */
	private function user_uses_two_factor( $user ) {
		$uses = false;

		$wp2fa = '\\WP2FA\\Admin\\Helpers\\User_Helper';
		if ( class_exists( $wp2fa ) && method_exists( $wp2fa, 'is_user_using_two_factor' ) ) {
			$uses = (bool) $wp2fa::is_user_using_two_factor( $user );
		}

		if ( ! $uses && class_exists( 'Two_Factor_Core' ) && method_exists( 'Two_Factor_Core', 'is_user_using_two_factor' ) ) {
			$uses = (bool) Two_Factor_Core::is_user_using_two_factor( $user->ID );
		}

		$wordfence = '\\WordfenceLS\\Controller_Users';
		if ( ! $uses && class_exists( $wordfence ) && method_exists( $wordfence, 'shared' ) ) {
			$users = $wordfence::shared();
			if ( method_exists( $users, 'has_2fa_active' ) ) {
				$uses = (bool) $users->has_2fa_active( $user );
			}
		}

		/**
		 * Filters whether the SimplyConf sign-in form hands this account off to
		 * wp-login.php for its two-factor step.
		 *
		 * @param bool    $uses Whether a known two-factor plugin has the user enrolled.
		 * @param WP_User $user The account.
		 */
		return (bool) apply_filters( 'simplyconf_user_uses_two_factor', $uses, $user );
	}

	/** WP_Error from wp_login_failed during this REST login, if any. */
	private $login_error = null;

	/** Success payload once credentials pass, for a redirect during wp_login. */
	private $login_success = null;

	/** Username being signed in, for the rate limiter. */
	private $login_username = '';

	/**
	 * Answer this REST login in JSON even if another plugin redirects.
	 */
	private function guard_login_redirects( $username ) {
		$this->login_error    = null;
		$this->login_success  = null;
		$this->login_username = $username;
		add_action( 'wp_login_failed', array( $this, 'capture_login_error' ), PHP_INT_MIN, 2 );
		add_filter( 'wp_redirect', array( $this, 'answer_redirect_in_json' ), PHP_INT_MAX, 2 );
	}

	private function release_login_redirects() {
		remove_action( 'wp_login_failed', array( $this, 'capture_login_error' ), PHP_INT_MIN );
		remove_filter( 'wp_redirect', array( $this, 'answer_redirect_in_json' ), PHP_INT_MAX );
	}

	/**
	 * @param string        $username Username tried.
	 * @param WP_Error|null $error    Why it failed (WordPress 5.4+).
	 */
	public function capture_login_error( $username, $error = null ) {
		$this->login_error = is_wp_error( $error ) ? $error : new WP_Error( 'login_failed', __( 'The username or password is incorrect.', 'simplyconf' ) );
	}

	/**
	 * wp_redirect filter while a REST login runs: send the JSON answer the
	 * form expects and stop, instead of redirecting to an HTML page.
	 *
	 * @param string $location Where another plugin wanted to send the visitor.
	 * @return string Unchanged when no login is being guarded.
	 */
	public function answer_redirect_in_json( $location, $status = 302 ) {
		$this->release_login_redirects();

		if ( function_exists( 'simplyconf_debug_log' ) ) {
			simplyconf_debug_log(
				'login',
				'Another plugin redirected a SimplyConf sign-in',
				array(
					'redirect_to' => esc_url_raw( (string) $location ),
					'stage'       => $this->login_success ? 'after_login' : 'failed_login',
					'error_code'  => $this->login_error ? $this->login_error->get_error_code() : '',
				)
			);
		}

		if ( $this->login_success ) {
			wp_send_json( $this->login_success );
		}

		SimplyConf_Rate_Limiter::hit( 'login', $this->login_username );
		SimplyConf_Rate_Limiter::hit( 'login_ip' );

		$message = $this->login_error ? wp_strip_all_tags( $this->login_error->get_error_message() ) : '';
		if ( '' === trim( $message ) ) {
			$message = __( 'Sign-in failed. Check your username and password and try again.', 'simplyconf' );
		}
		wp_send_json(
			array(
				'success' => false,
				'message' => $message,
			)
		);
	}
	public function register( $req ) {
		$params = $req->get_json_params();
		$login  = sanitize_user($params['login'] ?? '');
		$email  = sanitize_email($params['email'] ?? '');
		$pass   = $params['password'] ?? '';

		if (empty($login) || empty($email) || empty($pass)) {
			return rest_ensure_response(array( 'success' => false, 'message' => 'Login, email, and password are required.' ));
		}

		// Throttle FAILED registrations: this login from this IP, and this IP
		// overall. Successes never count, so a room full of people signing up
		// from one campus network is unaffected.
		$blocked = SimplyConf_Rate_Limiter::check( 'register', $login )
			?: SimplyConf_Rate_Limiter::check( 'register_ip' );
		if ( $blocked ) {
			return SimplyConf_Rate_Limiter::response( $blocked );
		}

		// Verify reCAPTCHA if enabled
		$captcha_error = $this->verify_recaptcha($req, 'register');
		if ($captcha_error) {
			// Low v3 score: per-IP backstop only (see login()).
			SimplyConf_Rate_Limiter::hit( 'register_ip' );
			return $captcha_error;
		}

		// Create WordPress user
		$user_data = array(
			'user_login' => $login,
			'user_email' => $email,
			'user_pass'  => $pass,
		);

		$user_id = wp_create_user($user_data['user_login'], $user_data['user_pass'], $user_data['user_email']);

		if (is_wp_error($user_id)) {
			SimplyConf_Rate_Limiter::hit( 'register', $login );
			SimplyConf_Rate_Limiter::hit( 'register_ip' );
			return rest_ensure_response(array( 'success' => false, 'message' => $user_id->get_error_message() ));
		}
		SimplyConf_Rate_Limiter::clear( 'register', $login );

		// Handle custom fields if provided
		if ( ! empty($params['custom_fields']) && is_array($params['custom_fields'])) {
			global $wpdb;
			$custom_values_tbl = SimplyConf_DB::get_table('custom_values');

			foreach ($params['custom_fields'] as $field) {
				if ( ! empty($field['field_id']) && isset($field['value'])) {
					$wpdb->insert(
						$custom_values_tbl,
						array(
							'entity_id'   => $user_id,
							'entity_type' => 'user',
							'field_id'    => intval($field['field_id']),
							// Checkbox groups arrive as arrays; sanitize_text_field()
							// alone would store '' and lose the selection entirely.
							'value'       => SimplyConf_Helpers::prepare_custom_field_value($field['value']),
						)
					);
				}
			}
		}

		// Set default event roles for all active events
		global $wpdb;
		$event_user_roles_tbl = SimplyConf_DB::get_table('event_user_roles');
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name uses $wpdb->prefix + hardcoded suffix; no user input.
		$events               = $wpdb->get_results("SELECT event_id FROM {$wpdb->prefix}simplyconf_events WHERE status = 1");

		foreach ($events as $event) {
			$wpdb->insert(
				$event_user_roles_tbl,
				array(
					'event_id' => $event->event_id,
					'user_id'  => $user_id,
					'role'     => 'author', // Default role for new registrations
				)
			);
		}

		return rest_ensure_response(array( 'success' => true, 'user_id' => $user_id ));
	}

	public function forgot( $req ) {
		$params = $req->get_json_params();
		$email  = sanitize_email( $params['email'] ?? '' );

		$blocked = SimplyConf_Rate_Limiter::check( 'forgot', $email );
		if ( $blocked ) {
			return SimplyConf_Rate_Limiter::response( $blocked );
		}
		SimplyConf_Rate_Limiter::hit( 'forgot', $email );

		// Same answer whether or not the email has an account, so the form
		// can't be used to find out who is registered (checklist 12).
		$neutral = array(
			'success' => true,
			'message' => __( 'If an account exists for that email, we have sent a link to reset the password.', 'simplyconf' ),
		);

		$user = get_user_by('email', $email);
		if ( ! $user) {
			return rest_ensure_response( $neutral );
		}
		$reset_key = get_password_reset_key($user);
		if ( is_wp_error( $reset_key ) ) {
			// Resets disallowed for this user (allow_password_reset filter).
			return rest_ensure_response( $neutral );
		}

		// get_password_reset_key() fires the 'retrieve_password_key' action,
		// which the emails addon hooks into to send a branded reset email.
		// Only send a fallback email when the emails addon is NOT active.
		if ( ! function_exists('simplyconf_has_addon') || ! simplyconf_has_addon('emails')) {
			$reset_url = site_url("wp-login.php?action=rp&key=$reset_key&login=" . rawurlencode($user->user_login), 'login');
			wp_mail($user->user_email, 'Password Reset', "Reset your password: $reset_url");
		}

		return rest_ensure_response( $neutral );
	}
	public function reset( $req ) {
		$params = $req->get_json_params();
		$user   = check_password_reset_key($params['key'], $params['login']);
		if (is_wp_error($user)) {
			return rest_ensure_response(array( 'success' => false, 'message' => $user->get_error_message() ));
		}
		reset_password($user, $params['password']);
		return rest_ensure_response(array( 'success' => true ));
	}
	public function logout( $req ) {
		if ( is_user_logged_in() ) {
			wp_logout();
		}
		return rest_ensure_response(array( 'success' => true ));
	}
	public function get_current_user( $req ) {
		$user = wp_get_current_user();
		if ( ! $user || ! $user->ID) {
			return new WP_Error('rest_forbidden', 'Not logged in', array( 'status' => 401 ));
		}
		// SimplyConf users are always considered active

		return rest_ensure_response(
			array(
				'ID'           => $user->ID,
				'username'     => $user->user_login,
				'email'        => $user->user_email,
				'display_name' => $user->display_name,
				'roles'        => $user->roles,
				'status'       => 1, // Always active for SimplyConf users
			)
		);
	}
	/**
	 * Verify Google reCAPTCHA v3 token if captcha is enabled for the current event.
	 *
	 * @param WP_REST_Request $req    The incoming request.
	 * @param string          $action Expected reCAPTCHA action name.
	 * @return WP_REST_Response|null  Error response if verification fails, null if OK.
	 */
	private function verify_recaptcha( $req, $action ) {
		$params   = $req->get_json_params();
		$event_id = absint($params['event_id'] ?? 0);

		// Whether captcha applies is decided server-side and site-wide: on if
		// ANY event enables it. The client's event_id only picks which keys to
		// verify with. Previously omitting event_id skipped the check entirely.
		$captcha = simplyconf_captcha_config( $event_id );
		if ( ! $captcha ) {
			return null; // Captcha not enabled on any event
		}
		$secret_key = $captcha['secret_key'];

		$token = $params['recaptcha_token'] ?? '';

		if (empty($token)) {
			return rest_ensure_response(array(
				'success' => false,
				'message' => 'reCAPTCHA verification is required.',
			));
		}

		// Call Google reCAPTCHA verify API
		$response = wp_remote_post('https://www.google.com/recaptcha/api/siteverify', array(
			'body' => array(
				'secret'   => $secret_key,
				'response' => $token,
				'remoteip' => sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ) ),
			),
		));

		if (is_wp_error($response)) {
			// Network error — don't block the user
			error_log('SimplyConf reCAPTCHA: verification request failed — ' . $response->get_error_message());
			return null;
		}

		$body = json_decode(wp_remote_retrieve_body($response), true);

		if (empty($body['success'])) {
			return rest_ensure_response(array(
				'success' => false,
				'message' => 'reCAPTCHA verification failed. Please try again.',
			));
		}

		// Check action matches (prevents token reuse across endpoints)
		if (isset($body['action']) && $body['action'] !== $action) {
			return rest_ensure_response(array(
				'success' => false,
				'message' => 'reCAPTCHA verification failed. Please try again.',
			));
		}

		// Check score — 0.5 is Google's recommended threshold
		if (isset($body['score']) && $body['score'] < 0.5) {
			return rest_ensure_response(array(
				'success' => false,
				'message' => 'reCAPTCHA verification failed. Please try again.',
			));
		}

		return null; // Verification passed
	}

	/**
	 * If Jetpack Brute Force Protection has blocked this IP, a message for
	 * the user; otherwise ''. On wp-login.php Jetpack answers a blocked IP
	 * with a math question; solving it there sets the jpp_math_pass cookie,
	 * which also clears this form.
	 *
	 * check_login_ability() is not the block test: it returns true for a
	 * blocked IP (it only queues the math question), and false when Jetpack
	 * cannot reach its protection service. In that second case Jetpack asks
	 * wp-login.php's form for a math answer but lets every other sign-in
	 * through, so this form does too; SimplyConf's own rate limits still
	 * apply. Treating it as a block locked everyone out of sites whose
	 * Jetpack could not reach the service, such as WordPress.com (BUG-F063).
	 *
	 * @return string
	 */
	private function jetpack_login_block() {
		$class = '\\Automattic\\Jetpack\\Waf\\Brute_Force_Protection\\Brute_Force_Protection';
		if ( ! class_exists( $class ) || ! method_exists( $class, 'instance' ) ) {
			return '';
		}
		try {
			$protect = $class::instance();
			foreach ( array( 'check_login_ability', 'get_cached_status', 'get_transient' ) as $method ) {
				if ( ! method_exists( $protect, $method ) ) {
					return '';
				}
			}
			// Jetpack's allow list and private networks are never blocked.
			if ( method_exists( $protect, 'is_current_ip_allowed' ) && $protect->is_current_ip_allowed() ) {
				return '';
			}
			// Looks the IP up and caches its status; exits for a hard block.
			$protect->check_login_ability( true );
			if ( 'blocked' !== $protect->get_cached_status() ) {
				return '';
			}
			// Answered the math question on wp-login.php already.
			$pass = isset( $_COOKIE['jpp_math_pass'] ) ? sanitize_key( wp_unslash( $_COOKIE['jpp_math_pass'] ) ) : '';
			if ( '' !== $pass && (int) $protect->get_transient( 'jpp_math_pass_' . $pass ) > 0 ) {
				return '';
			}
		} catch ( \Throwable $e ) {
			return '';
		}
		return sprintf(
			/* translators: %s: URL of wp-login.php */
			__( 'Jetpack has temporarily blocked sign-ins from your network after too many failed attempts. Wait a few minutes, or sign in once at %s to answer its security check.', 'simplyconf' ),
			wp_login_url()
		);
	}

	/**
	 * Name fragments identifying captcha-style checks on the authenticate
	 * hooks. Matched case-insensitively against the callback's function name,
	 * or "Class::method" for method callbacks. Closures cannot be named and
	 * are never suspended.
	 *
	 * Deliberately NOT listed: Wordfence Login Security's `_authenticate`,
	 * which performs two-factor authentication in the same callback as its
	 * captcha — suspending it would bypass 2FA. A site using its captcha on
	 * the SimplyConf form should switch to SimplyConf's built-in reCAPTCHA.
	 * Jetpack's brute-force check (`check_preauth`) is likewise kept; its
	 * math challenge is handled by jetpack_login_block() below.
	 *
	 * Filter `simplyconf_suspended_auth_callbacks` to add or remove entries.
	 *
	 * @return string[]
	 */
	private function suspended_auth_callback_patterns() {
		$patterns = array(
			'captcha', // Loginizer, Advanced noCaptcha, Login No Captcha, most others
			'recaptcha',
			'hcaptcha',
			'turnstile',
		);
		return array_filter( array_map( 'strval', (array) apply_filters( 'simplyconf_suspended_auth_callbacks', $patterns ) ) );
	}

	/**
	 * Human-readable name for a hook callback, or '' when it cannot be named.
	 */
	private function callback_name( $callback ) {
		$func = $callback['function'] ?? null;
		if ( is_string( $func ) ) {
			return $func;
		}
		if ( is_array( $func ) && isset( $func[0], $func[1] ) && is_string( $func[1] ) ) {
			$class = is_object( $func[0] ) ? get_class( $func[0] ) : (string) $func[0];
			return $class . '::' . $func[1];
		}
		return '';
	}

	/**
	 * Temporarily remove captcha-type callbacks from the authenticate hooks.
	 *
	 * @return array Removed callbacks keyed by hook, then priority, for restore_auth_filters().
	 */
	private function suspend_third_party_auth_filters() {
		global $wp_filter;
		$patterns = $this->suspended_auth_callback_patterns();
		$removed  = array();

		foreach ( array( 'authenticate', 'wp_authenticate_user' ) as $hook ) {
			$removed[ $hook ] = array();
			if ( ! isset( $wp_filter[ $hook ] ) ) {
				continue;
			}
			foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $key => $callback ) {
					$name = strtolower( $this->callback_name( $callback ) );
					if ( '' === $name ) {
						continue;
					}
					foreach ( $patterns as $pattern ) {
						if ( '' !== $pattern && false !== strpos( $name, strtolower( $pattern ) ) ) {
							$removed[ $hook ][ $priority ][ $key ] = $callback;
							unset( $wp_filter[ $hook ]->callbacks[ $priority ][ $key ] );
							break;
						}
					}
				}
			}
		}

		return $removed;
	}

	/**
	 * Restore previously removed auth filter callbacks.
	 *
	 * @param array $removed Callbacks keyed by hook, from suspend_third_party_auth_filters().
	 */
	private function restore_auth_filters( $removed ) {
		global $wp_filter;

		foreach ( (array) $removed as $hook => $priorities ) {
			if ( empty($priorities) || ! isset($wp_filter[ $hook ])) {
				continue;
			}
			foreach ($priorities as $priority => $callbacks) {
				foreach ($callbacks as $key => $callback) {
					$wp_filter[ $hook ]->callbacks[ $priority ][ $key ] = $callback;
				}
			}
		}
	}
}
new SimplyConf_Auth_Routes();
