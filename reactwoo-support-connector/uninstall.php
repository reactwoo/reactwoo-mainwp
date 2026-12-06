<?php
/**
 * Runs when the ReactWoo Support Connector is deleted from Plugins.
 *
 * Removes the maintenance plugins this connector downloaded and installed
 * (never ones that were already on the site), then everything the connector
 * stored. Deactivating the connector does none of this.
 *
 * Kept on purpose: rw_connector_child_link_backup (the site's previous
 * maintenance link, saved when ReactWoo took over) and the safety snapshots in
 * wp-content/reactwoo-private.
 *
 * @package ReactWoo_Support_Connector
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$rw_allowed = array( 'mainwp-child/mainwp-child.php', 'mainwp-child-reports/mainwp-child-reports.php' );
$rw_ours    = array_values( array_intersect( $rw_allowed, (array) get_option( 'rw_connector_installed_components', array() ) ) );

if ( ! empty( $rw_ours ) ) {
	if ( ! function_exists( 'deactivate_plugins' ) && defined( 'ABSPATH' ) && file_exists( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	if ( ! function_exists( 'delete_plugins' ) && defined( 'ABSPATH' ) && file_exists( ABSPATH . 'wp-admin/includes/file.php' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}
	if ( function_exists( 'deactivate_plugins' ) ) {
		deactivate_plugins( $rw_ours, true );
		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			deactivate_plugins( $rw_ours, true, true );
		}
	}
	if ( function_exists( 'delete_plugins' ) ) {
		// Can fail if the server needs FTP credentials; the plugins are then
		// left inactive and visible, and the owner can delete them.
		delete_plugins( $rw_ours );
	}
}

foreach ( array(
	'rw_connector_portal_url',
	'rw_connector_site_id',
	'rw_connector_site_secret',
	'rw_connector_secret_state',
	'rw_connector_site_secret_previous',
	'rw_connector_site_secret_previous_until',
	'rw_connector_payload',
	'rw_connector_connected_at',
	'rw_connector_admin_login',
	'rw_connector_enrolled_origin',
	'rw_connector_managed',
	'rw_connector_hide_self',
	'rw_connector_remote_disabled',
	'rw_connector_installed_components',
	'rw_connector_mainwp_site_id',
	'rw_connector_snapshot_job',
	'rw_connector_snapshots',
	'rw_connector_encryption_key',
) as $rw_option ) {
	delete_option( $rw_option );
}

if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
	wp_clear_scheduled_hook( 'rw_connector_heartbeat' );
}

global $wpdb;
if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'query' ) ) {
	// Replay-protection nonces (expire after 5 minutes anyway).
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( '_rw_nonce_' ) . '%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- core options table name; the value is prepared.
}
