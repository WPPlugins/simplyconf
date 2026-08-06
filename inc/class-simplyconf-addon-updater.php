<?php
/**
 * SimplyConf — Central Add-on Update Checker + one-click self-heal installer.
 *
 * Core independently checks the store for the latest version of each licensed
 * add-on (using the license key it already holds) — NOT relying on each add-on's
 * bundled EDD_SL updater, which may be missing/broken on older installs. This is
 * what powers the "your add-on isn't updating — Update now" notice: core can
 * fetch the signed package and install it even when the add-on can't update
 * itself. See IN_APP_MESSAGING_PLAN.md (Tier 1).
 *
 * Remote calls reuse the existing, disclosed licensing endpoint (get_version
 * with the license key) — no new tracking surface; licensed add-ons only.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SimplyConf_Addon_Updater {

	const CRON_HOOK      = 'simplyconf_addon_update_check';
	const CACHE_KEY      = 'simplyconf_addon_latest';   // transient: slug => {new_version, download_link}
	const CACHE_TTL      = 12 * HOUR_IN_SECONDS;
	const RESULT_XIENT   = 'simplyconf_addon_update_result'; // transient: last install result for notice

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( self::CRON_HOOK, array( $this, 'refresh_latest_versions' ) );
		// Self-heal the schedule (covers update-in-place where activation didn't run).
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			self::schedule_cron();
		}
		// admin-post handlers for the notice action buttons.
		add_action( 'admin_post_simplyconf_update_addon', array( $this, 'handle_update_addon' ) );
		add_action( 'admin_post_simplyconf_update_all_addons', array( $this, 'handle_update_all' ) );
		add_action( 'admin_post_simplyconf_check_updates', array( $this, 'handle_check_now' ) );
	}

	/** Store URL — production by default, dev override via SIMPLYCONF_STORE_URL. */
	public static function store_url() {
		return defined( 'SIMPLYCONF_STORE_URL' ) ? SIMPLYCONF_STORE_URL : 'https://simplyconf.com';
	}

	/** Register the twice-daily cron on activation. */
	public static function schedule_cron() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'twicedaily', self::CRON_HOOK );
		}
	}

	/** Clear the cron on deactivation. */
	public static function unschedule_cron() {
		$ts = wp_next_scheduled( self::CRON_HOOK );
		if ( $ts ) {
			wp_unschedule_event( $ts, self::CRON_HOOK );
		}
	}

	// ── Version checking ─────────────────────────────────────────────────────

	/**
	 * Latest versions per add-on, cached. Shape: slug => array(
	 *   'new_version' => string, 'download_link' => string|'' ).
	 *
	 * @param bool $force Bypass the cache.
	 */
	public function get_latest_versions( $force = false ) {
		if ( ! $force ) {
			$cached = get_transient( self::CACHE_KEY );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}
		return $this->refresh_latest_versions();
	}

	/** Query the store for each licensed add-on and cache the result. */
	public function refresh_latest_versions() {
		$out = array();
		if ( ! class_exists( 'SimplyConf_License_Manager' ) ) {
			return $out;
		}
		$addons = SimplyConf_License_Manager::get_all_addons_for_licensing();

		foreach ( $addons as $slug => $addon ) {
			$license = SimplyConf_License_Manager::get_license_key( $slug );
			if ( empty( $license ) ) {
				continue; // no license → nothing to check (and nothing to download).
			}
			$info = $this->remote_get_version( $slug, $addon, $license );
			if ( is_array( $info ) ) {
				$out[ $slug ] = $info;
			}
		}

		set_transient( self::CACHE_KEY, $out, self::CACHE_TTL );
		return $out;
	}

	/**
	 * Call the store's get_version for one add-on.
	 *
	 * @return array|null array('new_version'=>, 'download_link'=>) or null on failure.
	 */
	private function remote_get_version( $slug, $addon, $license ) {
		$response = wp_remote_post(
			self::store_url(),
			array(
				'timeout'   => 15,
				'sslverify' => true,
				'body'      => array(
					'edd_action' => 'get_version',
					'license'    => $license,
					'item_id'    => isset( $addon['item_id'] ) ? $addon['item_id'] : false,
					'version'    => isset( $addon['version'] ) ? $addon['version'] : '',
					'slug'       => 'simplyconf-' . $slug,
					'url'        => home_url(),
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return null;
		}
		$data = json_decode( wp_remote_retrieve_body( $response ) );
		if ( ! is_object( $data ) || empty( $data->new_version ) ) {
			return null;
		}
		return array(
			'new_version'   => (string) $data->new_version,
			'download_link' => ! empty( $data->download_link ) ? (string) $data->download_link : '',
		);
	}

	/**
	 * Per-add-on status used by the notices layer.
	 *
	 * @return array slug => array(name, installed, latest, update_available,
	 *   license_active, undetected_by_wp, plugin_file)
	 */
	public function get_addon_status( $force = false ) {
		$latest = $this->get_latest_versions( $force );
		$addons = SimplyConf_License_Manager::get_all_addons_for_licensing();
		$wp_updates = get_site_transient( 'update_plugins' );
		$status = array();

		foreach ( $addons as $slug => $addon ) {
			$installed    = isset( $addon['version'] ) ? $addon['version'] : '0';
			$plugin_file  = ! empty( $addon['file'] ) ? plugin_basename( $addon['file'] ) : '';
			$new_version  = isset( $latest[ $slug ]['new_version'] ) ? $latest[ $slug ]['new_version'] : '';
			$has_update   = $new_version && version_compare( $installed, $new_version, '<' );
			$wp_sees_it   = $plugin_file && isset( $wp_updates->response[ $plugin_file ] );

			$status[ $slug ] = array(
				'name'             => isset( $addon['name'] ) ? $addon['name'] : $slug,
				'installed'        => $installed,
				'latest'           => $new_version,
				'update_available' => (bool) $has_update,
				'license_active'   => ( 'valid' === SimplyConf_License_Manager::get_license_status( $slug ) ),
				'undetected_by_wp' => ( $has_update && ! $wp_sees_it ), // add-on's own updater isn't surfacing it
				'plugin_file'      => $plugin_file,
			);
		}
		return $status;
	}

	// ── One-click self-heal install ──────────────────────────────────────────

	/**
	 * Download the latest signed package for an add-on and install + reactivate
	 * it — works even when the add-on's own updater is broken.
	 *
	 * @return true|WP_Error
	 */
	public function update_addon( $slug ) {
		$addon = SimplyConf_License_Manager::get_all_addons_for_licensing();
		$addon = isset( $addon[ $slug ] ) ? $addon[ $slug ] : null;
		if ( ! $addon ) {
			return new WP_Error( 'unknown_addon', __( 'Unknown add-on.', 'simplyconf' ) );
		}

		$license = SimplyConf_License_Manager::get_license_key( $slug );
		if ( empty( $license ) || 'valid' !== SimplyConf_License_Manager::get_license_status( $slug ) ) {
			return new WP_Error(
				'license_inactive',
				/* translators: %s: add-on name */
				sprintf( __( 'Activate your license for %s before updating.', 'simplyconf' ), isset( $addon['name'] ) ? $addon['name'] : $slug )
			);
		}

		// Fetch a FRESH signed download link (they expire).
		$info = $this->remote_get_version( $slug, $addon, $license );
		if ( ! $info || empty( $info['download_link'] ) ) {
			return new WP_Error( 'no_package', __( 'The store did not return a download for this license. Check that your license is active.', 'simplyconf' ) );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		$plugin_file = ! empty( $addon['file'] ) ? plugin_basename( $addon['file'] ) : '';
		$was_active  = $plugin_file && is_plugin_active( $plugin_file );

		$skin     = new Automatic_Upgrader_Skin();
		$upgrader = new Plugin_Upgrader( $skin );
		// overwrite_package (WP 5.5+) installs over the existing plugin folder.
		$result = $upgrader->install( $info['download_link'], array( 'overwrite_package' => true ) );

		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( false === $result || null === $result ) {
			$messages = $skin->get_upgrade_messages();
			return new WP_Error( 'install_failed', __( 'Install failed.', 'simplyconf' ) . ' ' . implode( ' ', (array) $messages ) );
		}

		// Reactivate if it was active before (install can leave it inactive).
		if ( $was_active && $plugin_file ) {
			$activated = activate_plugin( $plugin_file );
			if ( is_wp_error( $activated ) ) {
				return $activated;
			}
		}

		// Bust caches so the notice clears.
		delete_transient( self::CACHE_KEY );
		wp_clean_plugins_cache( true );
		return true;
	}

	/** Update every add-on that's behind. Returns array(slug => true|WP_Error). */
	public function update_all() {
		$results = array();
		foreach ( $this->get_addon_status() as $slug => $s ) {
			if ( ! empty( $s['update_available'] ) ) {
				$results[ $slug ] = $this->update_addon( $slug );
			}
		}
		return $results;
	}

	// ── admin-post handlers (notice buttons) ─────────────────────────────────

	private function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'simplyconf' ) );
		}
		check_admin_referer( $action );
	}

	private function redirect_back( $summary ) {
		set_transient( self::RESULT_XIENT, $summary, 60 );
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url( 'plugins.php' ) );
		exit;
	}

	public function handle_update_addon() {
		$this->guard( 'simplyconf_update_addon' );
		$slug   = isset( $_GET['slug'] ) ? sanitize_key( wp_unslash( $_GET['slug'] ) ) : '';
		$result = $this->update_addon( $slug );
		$this->redirect_back(
			is_wp_error( $result )
				? array( 'type' => 'error', 'message' => $result->get_error_message() )
				: array( 'type' => 'success', 'message' => __( 'Add-on updated to the latest version.', 'simplyconf' ) )
		);
	}

	public function handle_update_all() {
		$this->guard( 'simplyconf_update_all_addons' );
		$results = $this->update_all();
		$failed  = array_filter( $results, 'is_wp_error' );
		$this->redirect_back(
			empty( $failed )
				? array( 'type' => 'success', 'message' => __( 'All SimplyConf add-ons updated to the latest version.', 'simplyconf' ) )
				: array( 'type' => 'error', 'message' => __( 'Some add-ons could not be updated. Check licenses and try again.', 'simplyconf' ) )
		);
	}

	public function handle_check_now() {
		$this->guard( 'simplyconf_check_updates' );
		$this->refresh_latest_versions();
		$this->redirect_back( array( 'type' => 'success', 'message' => __( 'Checked for add-on updates.', 'simplyconf' ) ) );
	}

	/** URL for a nonce-protected notice action button. */
	public static function action_url( $action, $args = array() ) {
		$url = add_query_arg(
			array_merge( array( 'action' => $action ), $args ),
			admin_url( 'admin-post.php' )
		);
		return wp_nonce_url( $url, $action );
	}
}
