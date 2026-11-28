<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Transient-backed rate limiter for the public auth endpoints.
 *
 * Counts failures (not attempts) per action + client IP + subject, so a real
 * user is never locked out by their own successful logins, and a shared campus
 * IP is only throttled for the username actually being attacked. A second,
 * looser per-IP bucket catches attackers rotating usernames. Registration
 * follows the same shape: thirty people signing up from one university NAT
 * succeed and count for nothing; a bot failing on duplicate emails or captcha
 * is throttled.
 *
 * Limits are filterable via `simplyconf_rate_limit` and the whole limiter can
 * be switched off for a development site with
 * `define( 'SIMPLYCONF_DISABLE_RATE_LIMIT', true );` in wp-config.php.
 */
class SimplyConf_Rate_Limiter {

	/** Default limits: [ max failures, window in seconds ]. */
	private static $limits = array(
		'login'       => array( 5, 900 ),   // failures per username + IP
		'login_ip'    => array( 50, 900 ),  // failures per IP, any username
		'register'    => array( 5, 3600 ),  // failures per attempted login + IP
		'register_ip' => array( 50, 3600 ), // failures per IP, any login
		'forgot'      => array( 5, 3600 ),  // requests per email + IP
		'debug_client' => array( 60, 3600 ), // browser errors per IP, debug mode only
	);

	private static function enabled() {
		return ! ( defined( 'SIMPLYCONF_DISABLE_RATE_LIMIT' ) && SIMPLYCONF_DISABLE_RATE_LIMIT );
	}

	/**
	 * Best-effort client IP. REMOTE_ADDR is the only value a client cannot
	 * forge; sites behind a trusted proxy can override via the filter.
	 */
	public static function client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '0.0.0.0';
		return (string) apply_filters( 'simplyconf_client_ip', $ip );
	}

	private static function limit( $action ) {
		$limit = isset( self::$limits[ $action ] ) ? self::$limits[ $action ] : array( 5, 900 );
		return (array) apply_filters( 'simplyconf_rate_limit', $limit, $action );
	}

	private static function key( $action, $subject ) {
		return 'sc_rl_' . md5( $action . '|' . self::client_ip() . '|' . strtolower( (string) $subject ) );
	}

	/**
	 * Is this action currently blocked? Returns a WP_Error (HTTP 429) or null.
	 *
	 * @param string $action  One of the keys in self::$limits.
	 * @param string $subject Username, email, or '' for IP-only buckets.
	 */
	public static function check( $action, $subject = '' ) {
		if ( ! self::enabled() ) {
			return null;
		}
		list( $max, $window ) = self::limit( $action );
		$state = get_transient( self::key( $action, $subject ) );
		if ( ! is_array( $state ) || (int) $state['count'] < (int) $max ) {
			return null;
		}
		$retry_after = max( 1, (int) $state['reset'] - time() );
		$minutes     = (int) ceil( $retry_after / 60 );
		$error       = new WP_Error(
			'too_many_attempts',
			sprintf(
				/* translators: %d: number of minutes until the block lifts */
				_n( 'Too many attempts. Please try again in %d minute.', 'Too many attempts. Please try again in %d minutes.', $minutes, 'simplyconf' ),
				$minutes
			),
			array(
				'status'      => 429,
				'retry_after' => $retry_after,
			)
		);
		return $error;
	}

	/** Record one failure. */
	public static function hit( $action, $subject = '' ) {
		if ( ! self::enabled() ) {
			return;
		}
		list( , $window ) = self::limit( $action );
		$key   = self::key( $action, $subject );
		$state = get_transient( $key );
		if ( ! is_array( $state ) || (int) $state['reset'] <= time() ) {
			$state = array( 'count' => 0, 'reset' => time() + (int) $window );
		}
		$state['count']++;
		set_transient( $key, $state, max( 1, (int) $state['reset'] - time() ) );
	}

	/** Forget failures for this subject (e.g. after a successful login). */
	public static function clear( $action, $subject = '' ) {
		delete_transient( self::key( $action, $subject ) );
	}

	/**
	 * Turn a check() error into a REST response carrying Retry-After.
	 *
	 * @param WP_Error $error From check().
	 */
	public static function response( WP_Error $error ) {
		$data     = $error->get_error_data();
		$response = new WP_REST_Response(
			array(
				'code'    => $error->get_error_code(),
				'message' => $error->get_error_message(),
				'data'    => array( 'status' => 429 ),
			),
			429
		);
		if ( ! empty( $data['retry_after'] ) ) {
			$response->header( 'Retry-After', (string) (int) $data['retry_after'] );
		}
		return $response;
	}
}
