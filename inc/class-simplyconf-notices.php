<?php
/**
 * SimplyConf — Local, self-diagnosing admin notices (Tier 1).
 *
 * Surfaces conditions core can detect on its own — a behind/undeliverable add-on
 * update (with one-click self-heal), an inactive license, a core/add-on version
 * mismatch, or an unsupported environment — as dismissible admin notices. No
 * hosted feed and no new phone-home surface; the only remote calls are the
 * existing licensing checks in SimplyConf_Addon_Updater. See
 * IN_APP_MESSAGING_PLAN.md (Tier 1).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SimplyConf_Notices {

	const DISMISSED_OPT = 'simplyconf_dismissed_notices';
	const MIN_PHP       = '7.0';
	const MIN_WP        = '5.0';

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_action( 'admin_post_simplyconf_dismiss_notice', array( $this, 'handle_dismiss' ) );
	}

	// ── Dismissal ────────────────────────────────────────────────────────────

	private function dismissed() {
		$d = get_option( self::DISMISSED_OPT, array() );
		return is_array( $d ) ? $d : array();
	}

	private function is_dismissed( $key ) {
		return in_array( $key, $this->dismissed(), true );
	}

	public function handle_dismiss() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'simplyconf' ) );
		}
		check_admin_referer( 'simplyconf_dismiss_notice' );
		$key = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		if ( $key ) {
			$d = $this->dismissed();
			if ( ! in_array( $key, $d, true ) ) {
				$d[] = $key;
				update_option( self::DISMISSED_OPT, $d );
			}
		}
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url() );
		exit;
	}

	// ── Notice building ──────────────────────────────────────────────────────

	/**
	 * @return array list of notices: array(
	 *   key, severity(error|warning|info|success), message(html), actions[] )
	 */
	public function get_notices() {
		$notices = array();

		if ( ! class_exists( 'SimplyConf_Addon_Updater' ) || ! class_exists( 'SimplyConf_License_Manager' ) ) {
			return $notices;
		}

		$status  = SimplyConf_Addon_Updater::instance()->get_addon_status();
		$updates = array();

		foreach ( $status as $slug => $s ) {
			// (2) License inactive/expired/missing — prerequisite for updates.
			if ( ! $s['license_active'] ) {
				$notices[] = array(
					'key'      => 'license_' . $slug,
					'severity' => 'warning',
					'message'  => sprintf(
						/* translators: %s: add-on name */
						esc_html__( 'Activate your license for %s to receive updates and support.', 'simplyconf' ),
						'<strong>' . esc_html( $s['name'] ) . '</strong>'
					),
					'actions'  => array(
						array(
							'label'   => __( 'Manage licenses', 'simplyconf' ),
							'url'     => admin_url( 'admin.php?page=simplyconf#settings/licenses' ),
							'primary' => true,
						),
					),
				);
				continue; // don't also nag about an update they can't download yet.
			}

			// (1) Update available — collected for a combined notice below.
			if ( $s['update_available'] ) {
				$updates[ $slug ] = $s;
			}

			// (3) Core ↔ add-on version incompatibility.
			$requires_core = $this->requires_core( $slug );
			if ( $requires_core && defined( 'SIMPLYCONF_VERSION' )
				&& version_compare( SIMPLYCONF_VERSION, $requires_core, '<' ) ) {
				$notices[] = array(
					'key'      => 'compat_' . $slug . '_' . $requires_core,
					'severity' => 'warning',
					'message'  => sprintf(
						/* translators: 1: add-on name, 2: required core version, 3: installed core version */
						esc_html__( '%1$s needs SimplyConf core %2$s or newer — you\'re on %3$s. Update core to keep it working.', 'simplyconf' ),
						'<strong>' . esc_html( $s['name'] ) . '</strong>',
						esc_html( $requires_core ),
						esc_html( SIMPLYCONF_VERSION )
					),
					'actions'  => array(
						array(
							'label'   => __( 'Update SimplyConf', 'simplyconf' ),
							'url'     => admin_url( 'plugins.php?plugin_status=upgrade' ),
							'primary' => true,
						),
					),
				);
			}
		}

		// (1) Combined "updates available — Update now" notice.
		if ( $updates ) {
			$names       = array();
			$undetected  = false;
			foreach ( $updates as $s ) {
				$names[]    = $s['name'] . ' ' . $s['installed'] . ' → ' . $s['latest'];
				$undetected = $undetected || $s['undetected_by_wp'];
			}
			$multi = count( $updates ) > 1;
			$lead  = $multi
				? esc_html__( 'Updates are available for your SimplyConf add-ons:', 'simplyconf' )
				: esc_html__( 'An update is available for your SimplyConf add-on:', 'simplyconf' );
			$tail = $undetected
				? ' <em>' . esc_html__( 'Your site isn\'t receiving this update automatically — use Update now to install it.', 'simplyconf' ) . '</em>'
				: '';
			$message = '<strong>' . $lead . '</strong><br>' . esc_html( implode( ', ', $names ) ) . $tail;

			$actions = array();
			if ( $multi ) {
				$actions[] = array(
					'label'   => __( 'Update all add-ons', 'simplyconf' ),
					'url'     => SimplyConf_Addon_Updater::action_url( 'simplyconf_update_all_addons' ),
					'primary' => true,
				);
			} else {
				$slug_keys = array_keys( $updates );
				$slug      = $slug_keys[0];
				$actions[] = array(
					'label'   => __( 'Update now', 'simplyconf' ),
					'url'     => SimplyConf_Addon_Updater::action_url( 'simplyconf_update_addon', array( 'slug' => $slug ) ),
					'primary' => true,
				);
			}

			$key_parts = array();
			foreach ( $updates as $slug => $s ) {
				$key_parts[] = $slug . ':' . $s['latest'];
			}
			$notices[] = array(
				'key'      => 'update_' . md5( implode( ',', $key_parts ) ),
				'severity' => $undetected ? 'error' : 'warning',
				'message'  => $message,
				'actions'  => $actions,
			);
		}

		// (4) Environment below minimum.
		if ( version_compare( PHP_VERSION, self::MIN_PHP, '<' )
			|| version_compare( get_bloginfo( 'version' ), self::MIN_WP, '<' ) ) {
			$notices[] = array(
				'key'      => 'env_' . PHP_VERSION . '_' . get_bloginfo( 'version' ),
				'severity' => 'warning',
				'message'  => sprintf(
					/* translators: 1: required PHP, 2: required WP, 3: current PHP, 4: current WP */
					esc_html__( 'SimplyConf recommends PHP %1$s+ and WordPress %2$s+. You\'re on PHP %3$s / WordPress %4$s.', 'simplyconf' ),
					esc_html( self::MIN_PHP ),
					esc_html( self::MIN_WP ),
					esc_html( PHP_VERSION ),
					esc_html( get_bloginfo( 'version' ) )
				),
				'actions'  => array(),
			);
		}

		// Drop dismissed.
		return array_values( array_filter( $notices, function ( $n ) {
			return ! $this->is_dismissed( $n['key'] );
		} ) );
	}

	private function requires_core( $slug ) {
		$addon = function_exists( 'simplyconf_get_addon' ) ? simplyconf_get_addon( $slug ) : null;
		return ( $addon && ! empty( $addon['requires_core'] ) ) ? $addon['requires_core'] : '';
	}

	// ── Render ───────────────────────────────────────────────────────────────

	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// One-time result banner after an Update now / Update all action.
		$result = get_transient( SimplyConf_Addon_Updater::RESULT_XIENT );
		if ( is_array( $result ) ) {
			delete_transient( SimplyConf_Addon_Updater::RESULT_XIENT );
			$class = ( 'success' === $result['type'] ) ? 'notice-success' : 'notice-error';
			printf(
				'<div class="notice %s"><p>%s</p></div>',
				esc_attr( $class ),
				esc_html( $result['message'] )
			);
		}

		foreach ( $this->get_notices() as $n ) {
			$this->render_notice( $n );
		}
	}

	private function render_notice( $n ) {
		$sev_class = array(
			'error'   => 'notice-error',
			'warning' => 'notice-warning',
			'info'    => 'notice-info',
			'success' => 'notice-success',
		);
		$class = isset( $sev_class[ $n['severity'] ] ) ? $sev_class[ $n['severity'] ] : 'notice-info';

		echo '<div class="notice ' . esc_attr( $class ) . '">';
		// Message may contain a few safe inline tags built above.
		echo '<p>' . wp_kses( $n['message'], array( 'strong' => array(), 'em' => array(), 'br' => array(), 'a' => array( 'href' => array() ) ) ) . '</p>';

		echo '<p>';
		foreach ( $n['actions'] as $a ) {
			printf(
				'<a href="%s" class="button %s" style="margin-right:8px">%s</a>',
				esc_url( $a['url'] ),
				! empty( $a['primary'] ) ? 'button-primary' : '',
				esc_html( $a['label'] )
			);
		}
		// Our own persistent Dismiss (WP's is-dismissible X doesn't persist server-side).
		printf(
			'<a href="%s" style="text-decoration:none">%s</a>',
			esc_url( wp_nonce_url(
				add_query_arg(
					array( 'action' => 'simplyconf_dismiss_notice', 'key' => rawurlencode( $n['key'] ) ),
					admin_url( 'admin-post.php' )
				),
				'simplyconf_dismiss_notice'
			) ),
			esc_html__( 'Dismiss', 'simplyconf' )
		);
		echo '</p>';
		echo '</div>';
	}
}
