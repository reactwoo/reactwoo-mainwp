<?php
/**
 * P1-12 follow-up: an unenrolled (or enrolled) connector does nothing on a
 * logged-out front-end request. Each case runs in its own PHP process.
 */
$cl_run = static function ( $mode ) {
	$out = shell_exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/fixtures/loader-request.php' ) . ' ' . escapeshellarg( $mode ) . ' 2>&1' );
	$data = json_decode( (string) $out, true );
	return is_array( $data ) ? $data : array( 'error' => $out );
};

$cl = $cl_run( 'front' );
rw_test( 'a logged-out page reads only the plugin file and the loader', isset( $cl['files_at_boot'] ) && 2 === $cl['files_at_boot'] && false === $cl['loaded'] );
rw_test( 'and only adds the hooks that load it later', array( 'init', 'login_init', 'rest_api_init', 'rw_connector_heartbeat', 'rw_connector_snapshot_run' ) === $cl['boot_hooks'] );
$cl = $cl_run( 'rest' );
rw_test( 'a REST request loads the plugin and registers its routes once', true === $cl['loaded'] && 1 === count( array_filter( $cl['ran'], static function ( $r ) { return false !== strpos( $r, 'RW_Connector::register_routes' ); } ) ) );
$cl = $cl_run( 'heartbeat' );
rw_test( 'the scheduled heartbeat loads the plugin and runs the real handler', true === $cl['loaded'] && in_array( 'rw_connector_heartbeat@10:RW_Connector::send_heartbeat', $cl['ran'], true ) );
foreach ( array( 'admin' => 'admin screens', 'cron' => 'WP-Cron' ) as $cl_mode => $cl_label ) {
	$cl = $cl_run( $cl_mode );
	rw_test( "{$cl_label} load the whole plugin as before", true === $cl['loaded_at_boot'] && in_array( 'all_plugins', $cl['boot_hooks'], true ) && in_array( 'admin_menu', $cl['boot_hooks'], true ) );
}
$cl = $cl_run( 'loggedin' );
rw_test( 'a logged-in visitor loads it (admin bar update counts stay filtered)', false === $cl['loaded_at_boot'] && true === $cl['loaded'] && in_array( 'site_transient_update_plugins', $cl['boot_hooks'], true ) );
$cl = $cl_run( 'activate' );
rw_test( 'activating an unenrolled site schedules no heartbeat', array() === $cl['scheduled'] );
$cl = $cl_run( 'activate-enrolled' );
rw_test( 'activating an enrolled site schedules the heartbeat', array( 'rw_connector_heartbeat' ) === $cl['scheduled'] );
$cl = $cl_run( 'deactivate' );
rw_test( 'deactivating clears the heartbeat', false === $cl['heartbeat_left'] );
