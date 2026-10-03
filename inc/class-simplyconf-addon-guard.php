<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * SimplyConf Add-on Guard
 *
 * Tells an organizer when an installed add-on copy is older than the oldest
 * version we support, and leaves the decision with them.
 *
 * One rule: compare the installed version against a floor per add-on. The
 * guard does not inspect what a copy contains and does not try to predict how
 * it will misbehave. There are many reasons a version stops being supported
 * and we do not want a detection heuristic, or a different message, for each.
 *
 * Deliberately advisory. Nothing is deactivated and no activation is refused:
 * what a site runs is the administrator's decision. What we owe them is a
 * clear warning in the place where it is actually useful — on the Plugins
 * page, before they activate — and the same warning afterwards if they go
 * ahead anyway.
 *
 * Floors sit one version above the build that was fixed, on purpose. The
 * August 2026 updater fix was re-shipped under the existing version numbers,
 * so Reviews 1.0.3 (for instance) exists both as a build that breaks a site
 * and as one that does not. A version number cannot tell those apart, so the
 * first number that only ever existed in fixed form is the floor and the
 * ambiguous ones are reported as unsupported. Someone running a good build of
 * an ambiguous version is advised to update, which they should do regardless.
 *
 * Raising a floor needs a core release, so when an add-on ships, decide
 * whether its floor here should move. See deploy/ADDON-RELEASE.md.
 */
class SimplyConf_Addon_Guard {

	/** Transient holding the notice payload for the next admin page load. */
	const NOTICE_XIENT = 'simplyconf_addon_guard_notice';

	/**
	 * Add-ons and the oldest version of each that we support.
	 *
	 * plugin basename => array( display name, minimum supported version )
	 *
	 * Raise an entry only when a version turns out to be genuinely
	 * unsupportable — not on every add-on release. Filter
	 * `simplyconf_addon_min_supported_versions` to override, for instance to
	 * run an old build on purpose while reproducing a report.
	 */
	public static function supported_versions() {
		$addons = array(
			'simplyconf-reviews/simplyconf-reviews.php'     => array( 'SimplyConf Reviews', '1.0.4' ),
			'simplyconf-emails/simplyconf-emails.php'       => array( 'SimplyConf Emails', '1.0.3' ),
			'simplyconf-payments/simplyconf-payments.php'   => array( 'SimplyConf Payments', '1.0.3' ),
			'simplyconf-exports/simplyconf-exports.php'     => array( 'SimplyConf Exports', '1.0.2' ),
			'simplyconf-schedules/simplyconf-schedules.php' => array( 'SimplyConf Schedules', '1.1.1' ),
		);
		return (array) apply_filters( 'simplyconf_addon_min_supported_versions', $addons );
	}

	public static function init() {
		add_action( 'activated_plugin', array( __CLASS__, 'on_activated' ), 10, 2 );
		add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) );
		add_action( 'network_admin_notices', array( __CLASS__, 'render_notice' ) );
		add_action( 'admin_init', array( __CLASS__, 'hook_plugin_rows' ) );
	}

	/**
	 * Is this installed copy below its floor?
	 *
	 * @param string $basename Plugin basename, e.g. simplyconf-reviews/simplyconf-reviews.php.
	 * @return array|null array( name, installed, minimum ) when unsupported, else null.
	 */
	public static function unsupported( $basename ) {
		$addons = self::supported_versions();
		if ( ! isset( $addons[ $basename ] ) ) {
			return null;
		}

		$file = WP_PLUGIN_DIR . '/' . $basename;
		if ( ! is_readable( $file ) ) {
			return null;
		}

		list( $name, $minimum ) = $addons[ $basename ];

		$data      = get_plugin_data( $file, false, false );
		$installed = isset( $data['Version'] ) ? trim( $data['Version'] ) : '';

		// A missing or unreadable version is not evidence of anything. Say
		// nothing rather than warn on a guess.
		if ( '' === $installed || ! version_compare( $installed, $minimum, '<' ) ) {
			return null;
		}

		return array(
			'name'      => $name,
			'installed' => $installed,
			'minimum'   => $minimum,
		);
	}

	/**
	 * Note an unsupported copy after activation, so the organizer sees it on
	 * the next page load. The add-on stays active: the choice is theirs.
	 *
	 * @param string $plugin       Plugin basename.
	 * @param bool   $network_wide Unused; present to match the hook signature.
	 */
	public static function on_activated( $plugin, $network_wide = false ) {
		$unsupported = self::unsupported( $plugin );
		if ( ! $unsupported ) {
			return;
		}

		set_transient( self::NOTICE_XIENT, $unsupported, 10 * MINUTE_IN_SECONDS );

		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
			WP_CLI::warning( self::message( $unsupported ) );
		}
	}

	/**
	 * The one sentence an organizer needs. Generic by intent: it says the
	 * version is not supported and what to do about it, not why.
	 *
	 * @param array $info From unsupported().
	 */
	private static function message( $info ) {
		return sprintf(
			/* translators: 1: add-on name and installed version, 2: oldest supported version, 3: account page URL */
			__( '%1$s is older than the oldest supported version (%2$s). Download the current version from your account at %3$s.', 'simplyconf' ),
			$info['name'] . ' ' . $info['installed'],
			$info['minimum'],
			self::account_url()
		);
	}

	private static function account_url() {
		$store = defined( 'SIMPLYCONF_STORE_URL' ) ? SIMPLYCONF_STORE_URL : 'https://simplyconf.com';
		return untrailingslashit( $store ) . '/account/';
	}

	public static function render_notice() {
		$info = get_transient( self::NOTICE_XIENT );
		if ( ! is_array( $info ) ) {
			return;
		}
		delete_transient( self::NOTICE_XIENT );
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p><strong>%1$s</strong> %2$s <a href="%3$s" target="_blank" rel="noopener">%4$s</a></p></div>',
			esc_html( $info['name'] . ' ' . $info['installed'] ),
			esc_html(
				sprintf(
					/* translators: %s: oldest supported version */
					__( 'is older than the oldest supported version (%s).', 'simplyconf' ),
					$info['minimum']
				)
			),
			esc_url( self::account_url() ),
			esc_html__( 'Download the current version from your account', 'simplyconf' )
		);
	}

	/** Flag every unsupported copy on its Plugins-page row. */
	public static function hook_plugin_rows() {
		foreach ( array_keys( self::supported_versions() ) as $basename ) {
			add_action( 'after_plugin_row_' . $basename, array( __CLASS__, 'render_plugin_row_warning' ), 10, 2 );
		}
	}

	/**
	 * The warning that matters most, because it is the one an organizer reads
	 * before deciding whether to activate.
	 *
	 * @param string $plugin_file Plugin basename.
	 * @param array  $plugin_data Plugin header data.
	 */
	public static function render_plugin_row_warning( $plugin_file, $plugin_data ) {
		$info = self::unsupported( $plugin_file );
		if ( ! $info ) {
			return;
		}

		printf(
			'<tr class="plugin-update-tr"><td colspan="4" class="plugin-update colspanchange"><div class="update-message notice inline notice-warning notice-alt"><p>%1$s <a href="%2$s" target="_blank" rel="noopener">%3$s</a></p></div></td></tr>',
			esc_html(
				sprintf(
					/* translators: 1: installed version, 2: oldest supported version */
					__( 'Version %1$s is older than the oldest supported version (%2$s).', 'simplyconf' ),
					$info['installed'],
					$info['minimum']
				)
			),
			esc_url( self::account_url() ),
			esc_html__( 'Download the current version from your account', 'simplyconf' )
		);
	}
}
