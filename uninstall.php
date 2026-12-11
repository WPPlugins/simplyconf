<?php
/**
 * Runs when SimplyConf is deleted from Plugins → Installed Plugins
 * (checklist 28).
 *
 * By default nothing is removed except the scheduled update check: events,
 * abstracts, reviews, registrations and settings stay in the database, so
 * deleting the plugin to reinstall it, or by mistake, loses nothing.
 *
 * To remove everything, opt in before deleting the plugin, either with
 *   wp option update simplyconf_remove_data_on_uninstall 1
 * or in wp-config.php with
 *   define( 'SIMPLYCONF_REMOVE_ALL_DATA', true );
 * Then every wp_simplyconf_* table (core and add-ons, since the add-ons can't
 * run without core) and every simplyconf_* option and transient is deleted.
 * Pages SimplyConf created and files in the media library are left alone:
 * they're ordinary WordPress content the site owner may still want.
 *
 * @package SimplyConf
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Uninstall one site.
 */
function simplyconf_uninstall_site() {
	global $wpdb;

	wp_clear_scheduled_hook( 'simplyconf_addon_update_check' );

	$opted_in = ( defined( 'SIMPLYCONF_REMOVE_ALL_DATA' ) && SIMPLYCONF_REMOVE_ALL_DATA )
		|| (bool) get_option( 'simplyconf_remove_data_on_uninstall', false );
	if ( ! $opted_in ) {
		return;
	}

	$like   = $wpdb->esc_like( $wpdb->prefix . 'simplyconf_' ) . '%';
	$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $like ) );
	foreach ( $tables as $table ) {
		// Only names that SHOW TABLES returned for our own prefix.
		if ( 0 !== strpos( $table, $wpdb->prefix . 'simplyconf_' ) || ! preg_match( '/^[A-Za-z0-9_]+$/', $table ) ) {
			continue;
		}
		$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Table name checked above; identifiers can't be prepared.
	}

	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( 'simplyconf_' ) . '%',
			$wpdb->esc_like( '_transient_simplyconf_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_simplyconf_' ) . '%'
		)
	);
	wp_cache_flush();
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $simplyconf_site_id ) {
		switch_to_blog( $simplyconf_site_id );
		simplyconf_uninstall_site();
		restore_current_blog();
	}
} else {
	simplyconf_uninstall_site();
}
