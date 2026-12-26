<?php
/**
 * Removes everything the plugin stored, on every site of a network.
 *
 * @package Horamic_Connector
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/** Tables, options, transients and cron events of the current site. */
function horamic_uninstall_site() {
	global $wpdb;

	foreach ( array( 'horamic_hits_daily', 'horamic_flows_daily', 'horamic_paths_daily', 'horamic_engagement_daily', 'horamic_source_detail_daily', 'horamic_hours_daily', 'horamic_bots_daily' ) as $horamic_table ) {
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $horamic_table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
	}

	delete_option( 'horamic_settings' );
	delete_option( 'horamic_state' );
	delete_option( 'horamic_db_version' );
	delete_option( 'horamic_script_version' );
	delete_option( 'horamic_beacon_rejected' );
	delete_option( 'horamic_edge_seen' );
	delete_transient( 'horamic_sync_lock' );
	// Daily row counters of the flow, path, source detail and AI bot tables.
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_horamic_' ) . '%rows_%', $wpdb->esc_like( '_transient_timeout_horamic_' ) . '%rows_%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

	wp_clear_scheduled_hook( 'horamic_sync' );
	wp_clear_scheduled_hook( 'horamic_purge' );
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $horamic_site_id ) {
		switch_to_blog( $horamic_site_id );
		horamic_uninstall_site();
		restore_current_blog();
	}
} else {
	horamic_uninstall_site();
}

// The token key comes from wp_salt( 'horamic_beacon' ), which derives it from WordPress' own
// secret_key: nothing of ours to remove, and secret_key must stay.
