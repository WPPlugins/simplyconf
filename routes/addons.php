<?php
/**
 * Add-On Installer REST API Routes
 *
 * Powers the Freemius-style "connect your license and install your add-ons"
 * flow on the Licenses page and in the per-add-on upgrade prompts.
 *
 * @package SimplyConf
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Capability gate: must manage the site AND be allowed to install plugins.
 *
 * @return bool
 */
function simplyconf_addons_permission() {
	return current_user_can( 'manage_options' ) && current_user_can( 'install_plugins' );
}

add_action(
	'rest_api_init',
	function () {
		// Connect a license key and resolve which add-ons the customer owns.
		register_rest_route(
			'simplyconf/v1',
			'/addons/connect',
			array(
				'methods'             => 'POST',
				'callback'            => 'simplyconf_rest_addons_connect',
				'permission_callback' => 'simplyconf_addons_permission',
				'args'                => array(
					'license_key' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		// Install (and license) a single add-on the customer is entitled to.
		register_rest_route(
			'simplyconf/v1',
			'/addons/install',
			array(
				'methods'             => 'POST',
				'callback'            => 'simplyconf_rest_addons_install',
				'permission_callback' => 'simplyconf_addons_permission',
				'args'                => array(
					'slug' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
					),
				),
			)
		);
	}
);

/**
 * POST /addons/connect
 * Resolve entitlements for a license key. Returns a browser-safe summary only
 * (no license keys, no package URLs — those stay server-side).
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response
 */
function simplyconf_rest_addons_connect( $request ) {
	$entitlements = SimplyConf_Addon_Installer::fetch_entitlements( $request->get_param( 'license_key' ) );

	if ( is_wp_error( $entitlements ) ) {
		return new WP_REST_Response(
			array(
				'success' => false,
				'message' => $entitlements->get_error_message(),
			),
			200
		);
	}

	$catalog = SimplyConf_License_Manager::get_addon_catalog();
	$addons  = array();

	foreach ( $entitlements as $slug => $ent ) {
		if ( ! isset( $catalog[ $slug ] ) ) {
			continue;
		}
		$addons[] = array(
			'slug'         => $slug,
			'name'         => $catalog[ $slug ]['name'],
			'version'      => isset( $ent['version'] ) ? $ent['version'] : null,
			'installed'    => SimplyConf_License_Manager::is_addon_installed( $slug ),
			'installable'  => ! empty( $ent['package_url'] ),
		);
	}

	return new WP_REST_Response(
		array(
			'success' => true,
			'count'   => count( $addons ),
			'addons'  => $addons,
			'message' => sprintf(
				/* translators: %d: number of add-ons found */
				_n( 'Found %d add-on on your license.', 'Found %d add-ons on your license.', count( $addons ), 'simplyconf' ),
				count( $addons )
			),
		),
		200
	);
}

/**
 * POST /addons/install
 * Install, activate, and license one entitled add-on.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response
 */
function simplyconf_rest_addons_install( $request ) {
	$result = SimplyConf_Addon_Installer::install_addon( $request->get_param( 'slug' ) );

	if ( is_wp_error( $result ) ) {
		return new WP_REST_Response(
			array(
				'success' => false,
				'message' => $result->get_error_message(),
			),
			200
		);
	}

	return new WP_REST_Response(
		array(
			'success'  => true,
			'slug'     => $result['slug'],
			'licensed' => $result['licensed'],
			'version'  => $result['version'],
			'message'  => __( 'Add-on installed and activated.', 'simplyconf' ),
		),
		200
	);
}
