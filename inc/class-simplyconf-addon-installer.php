<?php
/**
 * Add-On Installer
 *
 * Freemius-style acquisition of premium add-ons from the SimplyConf store.
 * The customer pastes one license key; the store resolves everything they own
 * and returns, per add-on, a child license key and a signed download package.
 * This class fetches those entitlements and installs/activates/licenses each
 * add-on without the customer ever downloading a ZIP by hand.
 *
 * SECURITY: the package URL is always taken from the server-fetched entitlement
 * and is verified to live on our own store host. The browser only ever supplies
 * an add-on slug — never a URL — so this can never install code from an
 * arbitrary location.
 *
 * @package SimplyConf
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SimplyConf_Addon_Installer {

	/** Transient holding the last-resolved entitlements, keyed by add-on slug. */
	const ENTITLEMENTS_TRANSIENT = 'simplyconf_addon_entitlements';

	/** Option holding the master (parent) license key the customer connected. */
	const MASTER_KEY_OPTION = 'simplyconf_master_license_key';

	/**
	 * Base URL of the SimplyConf store REST API. Defaults to the EDD store root
	 * (same host used for license activation). Filterable so tests can point it
	 * at a local mock store.
	 *
	 * @return string
	 */
	public static function store_api_url() {
		$base = defined( 'SIMPLYCONF_STORE_URL' ) ? SIMPLYCONF_STORE_URL : 'https://simplyconf.com';
		return apply_filters( 'simplyconf_store_api_url', $base );
	}

	/**
	 * Ask the store what this license entitles the customer to. Caches the
	 * result (which includes child license keys) server-side only.
	 *
	 * @param string $license_key Any of the customer's license keys.
	 * @return array<string,array>|WP_Error Map of slug => entitlement, or error.
	 */
	public static function fetch_entitlements( $license_key ) {
		$license_key = sanitize_text_field( $license_key );

		if ( empty( $license_key ) ) {
			return new WP_Error( 'missing_key', __( 'Please enter your license key.', 'simplyconf' ) );
		}

		$url = trailingslashit( self::store_api_url() ) . 'wp-json/simplyconf-store/v1/entitlements';

		$response = wp_remote_post(
			$url,
			array(
				'timeout'   => 20,
				'sslverify' => true,
				'body'      => array(
					'license_key' => $license_key,
					'url'         => home_url(),
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'store_unreachable',
				__( 'We could not reach the SimplyConf store. Please try again in a moment.', 'simplyconf' )
			);
		}

		$code = wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 !== (int) $code || empty( $data['success'] ) ) {
			// Only repeat the store's wording when the store actually answered
			// as itself. A 404 or 5xx means the endpoint is missing or the site
			// is unwell, and its raw body ("No route was found matching the URL
			// and request method") tells an organizer nothing they can act on.
			$is_store_answer = in_array( (int) $code, array( 200, 400, 401, 403, 429 ), true )
				&& isset( $data['success'] );

			if ( $is_store_answer && ! empty( $data['message'] ) ) {
				$message = $data['message'];
			} elseif ( (int) $code >= 500 || 404 === (int) $code ) {
				$message = __( 'The SimplyConf store is not responding correctly right now. Please try again shortly, or contact support if it continues.', 'simplyconf' );
			} else {
				$message = __( 'We could not verify that license key. Please double-check it or contact support.', 'simplyconf' );
			}

			return new WP_Error( 'entitlements_failed', $message );
		}

		$addons = ( isset( $data['addons'] ) && is_array( $data['addons'] ) ) ? $data['addons'] : array();

		// Cache server-side only; child keys must never be handed to the browser.
		set_transient( self::ENTITLEMENTS_TRANSIENT, $addons, DAY_IN_SECONDS );
		update_option( self::MASTER_KEY_OPTION, $license_key, false );

		return $addons;
	}

	/**
	 * The last-resolved entitlements (server-side cache).
	 *
	 * @return array<string,array>
	 */
	public static function get_entitlements() {
		$entitlements = get_transient( self::ENTITLEMENTS_TRANSIENT );
		return is_array( $entitlements ) ? $entitlements : array();
	}

	/**
	 * Install, activate, and license a single add-on from its entitlement.
	 *
	 * @param string $slug Add-on slug.
	 * @return array|WP_Error Result payload or error.
	 */
	public static function install_addon( $slug ) {
		$slug        = sanitize_key( $slug );
		$catalog     = SimplyConf_License_Manager::get_addon_catalog();
		$entitlement = self::get_entitlements();

		if ( ! isset( $catalog[ $slug ] ) ) {
			return new WP_Error( 'unknown_addon', __( 'Unknown add-on.', 'simplyconf' ) );
		}
		if ( ! isset( $entitlement[ $slug ] ) ) {
			return new WP_Error(
				'not_entitled',
				__( 'This add-on is not included in your license. Connect the license that covers it first.', 'simplyconf' )
			);
		}

		$ent     = $entitlement[ $slug ];
		$package = isset( $ent['package_url'] ) ? esc_url_raw( $ent['package_url'] ) : '';

		if ( empty( $package ) ) {
			return new WP_Error( 'no_package', __( 'No download is available for this add-on. Please contact support.', 'simplyconf' ) );
		}

		// SECURITY: only ever install from our own store host.
		if ( ! self::is_allowed_package_host( $package ) ) {
			return new WP_Error( 'untrusted_package', __( 'Refused to install from an untrusted location.', 'simplyconf' ) );
		}

		$installed = self::run_installer( $package );
		if ( is_wp_error( $installed ) ) {
			return $installed;
		}

		// Activate the plugin.
		$basename = isset( $catalog[ $slug ]['basename'] ) ? $catalog[ $slug ]['basename'] : '';
		if ( $basename ) {
			$activated = activate_plugin( $basename );
			if ( is_wp_error( $activated ) ) {
				return new WP_Error(
					'activation_failed',
					/* translators: %s: error detail */
					sprintf( __( 'The add-on installed but could not be activated: %s', 'simplyconf' ), $activated->get_error_message() )
				);
			}
		}

		// Store and activate the add-on's own (child) license so it works at once.
		// activate_license() returns an array with a 'success' flag (not a WP_Error).
		$licensed = false;
		if ( ! empty( $ent['license_key'] ) ) {
			$result   = SimplyConf_License_Manager::activate_license( $slug, sanitize_text_field( $ent['license_key'] ) );
			$licensed = is_array( $result ) && ! empty( $result['success'] );
		}

		return array(
			'slug'      => $slug,
			'installed' => true,
			'licensed'  => $licensed,
			'version'   => isset( $ent['version'] ) ? $ent['version'] : null,
		);
	}

	/**
	 * Verify a package URL points at our own store host.
	 *
	 * @param string $url Package URL.
	 * @return bool
	 */
	protected static function is_allowed_package_host( $url ) {
		$store_host = wp_parse_url( self::store_api_url(), PHP_URL_HOST );
		$pkg_host   = wp_parse_url( $url, PHP_URL_HOST );
		return $store_host && $pkg_host && strtolower( $store_host ) === strtolower( $pkg_host );
	}

	/**
	 * Download and unpack a plugin package via WordPress's own upgrader.
	 *
	 * @param string $package Package URL.
	 * @return true|WP_Error
	 */
	protected static function run_installer( $package ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		$skin     = new WP_Ajax_Upgrader_Skin();
		$upgrader = new Plugin_Upgrader( $skin );
		$result   = $upgrader->install( $package, array( 'overwrite_package' => true ) );

		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( is_wp_error( $skin->result ) ) {
			return $skin->result;
		}
		if ( $skin->get_errors() instanceof WP_Error && $skin->get_errors()->has_errors() ) {
			return $skin->get_errors();
		}
		if ( false === $result ) {
			return new WP_Error(
				'install_failed',
				__( 'The add-on could not be installed. Your host may require filesystem credentials.', 'simplyconf' )
			);
		}

		return true;
	}
}
