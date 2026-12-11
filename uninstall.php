<?php
/**
 * Uninstall: removes only graceac_* data, per site, unless "keep data" is set on that site.
 * Content the user created (posts and pages) is never deleted.
 *
 * @package GracefulAC
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Remove this plugin's data from the current site.
 *
 * @return void
 */
function graceac_uninstall_site() {
	global $wpdb;

	wp_clear_scheduled_hook( 'graceac_prune' );

	$settings = get_option( 'graceac_settings', array() );
	if ( is_array( $settings ) && ! empty( $settings['keep_data'] ) ) {
		return;
	}

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall cleanup of our own tables.
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}graceac_issue_events" );
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}graceac_issues" );
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}graceac_ignores" );
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}graceac_scans" );
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}graceac_scan_parts" );

	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'graceac_' ) . '%' ) );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( '_graceac_' ) . '%' ) );
	// Per-site user options are stored as {blog prefix}graceac_*.
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $wpdb->esc_like( $wpdb->get_blog_prefix() . 'graceac_' ) . '%' ) );
	// phpcs:enable

	wp_cache_delete( 'alloptions', 'options' );

	foreach ( wp_roles()->role_objects as $role ) {
		foreach ( array_keys( (array) $role->capabilities ) as $cap ) {
			if ( 0 === strpos( (string) $cap, 'graceac_' ) ) {
				$role->remove_cap( $cap );
			}
		}
	}
}

if ( is_multisite() ) {
	$graceac_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $graceac_site_ids as $graceac_site_id ) {
		switch_to_blog( (int) $graceac_site_id );
		graceac_uninstall_site();
		restore_current_blog();
	}
} else {
	graceac_uninstall_site();
}
