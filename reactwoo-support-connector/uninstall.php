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

if ( ! function_exists( 'rw_connector_uninstall_remove_plugin_dir' ) ) {
	/**
	 * Delete one maintenance plugin folder that this connector installed.
	 *
	 * @param string $plugins_dir WP_PLUGIN_DIR.
	 * @param string $slug        mainwp-child or mainwp-child-reports.
	 * @return bool Whether the folder is gone.
	 */
	function rw_connector_uninstall_remove_plugin_dir( $plugins_dir, $slug ) {
		if ( ! in_array( $slug, array( 'mainwp-child', 'mainwp-child-reports' ), true ) ) {
			return false;
		}
		$base = realpath( (string) $plugins_dir );
		$path = $base ? $base . DIRECTORY_SEPARATOR . $slug : '';
		if ( ! $base || ! file_exists( $path ) ) {
			return true;
		}
		$real = realpath( $path );
		if ( is_link( $path ) || ! $real || dirname( $real ) !== $base || ! is_dir( $real ) ) {
			return false;
		}
		$items = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $real, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $items as $item ) {
			$item_path = $item->getPathname();
			if ( $item->isLink() || ! $item->isDir() ) {
				@unlink( $item_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- uninstall fallback when WP_Filesystem is unavailable; failure leaves the file for the owner.
			} else {
				@rmdir( $item_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- as above.
			}
		}
		@rmdir( $real ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- as above.

		return ! file_exists( $real );
	}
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
		delete_plugins( $rw_ours );
	}
	// delete_plugins() needs WordPress's filesystem layer, which is often not
	// available during an uninstall (it then returns false and leaves the
	// folders). Remove what is left directly, but only these plugin folders,
	// only inside the plugins directory, and without following links.
	if ( defined( 'WP_PLUGIN_DIR' ) ) {
		foreach ( $rw_ours as $rw_file ) {
			rw_connector_uninstall_remove_plugin_dir( WP_PLUGIN_DIR, dirname( $rw_file ) );
		}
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
if ( isset( $wpdb ) && $wpdb instanceof wpdb ) {
	// Replay-protection nonces (expire after 5 minutes anyway).
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( '_rw_nonce_' ) . '%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- core options table name; the value is prepared.
}
