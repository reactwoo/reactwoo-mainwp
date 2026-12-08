<?php
/**
 * Child process for tests/connector-loader.php: loads the connector as
 * WordPress would for one kind of request and reports what happened.
 * argv[1] = mode (front, admin, cron, loggedin, rest, heartbeat, activate, activate-enrolled, deactivate)
 */
$mode = $argv[1];
define( 'ABSPATH', sys_get_temp_dir() . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
if ( 'rest' === $mode ) {
	// REST_REQUEST is defined only later in a real request; the loader must not need it.
}
$GLOBALS['hooks'] = array();
$GLOBALS['opts']  = 'activate-enrolled' === $mode ? array( 'rw_connector_site_id' => 9 ) : array();
$GLOBALS['sched'] = array( 'rw_connector_heartbeat' => true );
$GLOBALS['act']   = null;
$GLOBALS['deact'] = null;
function add_action( $h, $cb, $p = 10, $a = 1 ) { $GLOBALS['hooks'][ $h ][ $p ][] = $cb; return true; }
function add_filter( $h, $cb, $p = 10, $a = 1 ) { return add_action( $h, $cb, $p, $a ); }
function do_action( $h ) {
	// Like WP_Hook: callbacks added during the call at a later priority still run.
	for ( $p = 0; $p <= 1000; $p++ ) {
		$list = isset( $GLOBALS['hooks'][ $h ][ $p ] ) ? $GLOBALS['hooks'][ $h ][ $p ] : array();
		foreach ( $list as $cb ) {
			$GLOBALS['ran'][] = $h . '@' . $p . ':' . ( is_array( $cb ) ? ( is_string( $cb[0] ) ? $cb[0] : get_class( $cb[0] ) ) . '::' . $cb[1] : 'closure' );
			if ( is_array( $cb ) && in_array( $cb[1], array( 'load', 'load_for_logged_in_user' ), true ) ) {
				call_user_func( $cb );
			}
		}
	}
}
function register_activation_hook( $f, $cb ) { $GLOBALS['act'] = $cb; }
function register_deactivation_hook( $f, $cb ) { $GLOBALS['deact'] = $cb; }
function plugin_dir_path( $f ) { return dirname( $f ) . '/'; }
function plugin_dir_url( $f ) { return 'https://example.com/'; }
function plugin_basename( $f ) { return 'reactwoo-support-connector/reactwoo-support-connector.php'; }
function is_admin() { return 'admin' === $GLOBALS['argv'][1]; }
function wp_doing_cron() { return 'cron' === $GLOBALS['argv'][1]; }
function is_user_logged_in() { return 'loggedin' === $GLOBALS['argv'][1]; }
function get_option( $k, $d = false ) { return isset( $GLOBALS['opts'][ $k ] ) ? $GLOBALS['opts'][ $k ] : $d; }
function wp_next_scheduled( $h ) { return false; }
function wp_schedule_event( $t, $r, $h ) { $GLOBALS['scheduled'][] = $h; return true; }
function wp_clear_scheduled_hook( $h ) { unset( $GLOBALS['sched'][ $h ] ); return 1; }

$before = count( get_included_files() );
require dirname( __DIR__, 2 ) . '/reactwoo-support-connector/reactwoo-support-connector.php';
$at_boot = class_exists( 'RW_Connector', false );
$files_at_boot = count( get_included_files() ) - $before;

if ( in_array( $mode, array( 'front', 'loggedin' ), true ) ) {
	do_action( 'init' );
}
if ( 'rest' === $mode ) {
	do_action( 'init' );
	do_action( 'rest_api_init' );
}
if ( 'heartbeat' === $mode ) {
	do_action( 'rw_connector_heartbeat' );
}
if ( 0 === strpos( $mode, 'activate' ) ) {
	call_user_func( $GLOBALS['act'] );
}
if ( 'deactivate' === $mode ) {
	call_user_func( $GLOBALS['deact'] );
}

echo json_encode(
	array(
		'loaded_at_boot'  => $at_boot,
		'loaded'          => class_exists( 'RW_Connector', false ),
		'files_at_boot'   => $files_at_boot,
		'boot_hooks'      => array_keys( $GLOBALS['hooks'] ),
		'ran'             => isset( $GLOBALS['ran'] ) ? $GLOBALS['ran'] : array(),
		'scheduled'       => isset( $GLOBALS['scheduled'] ) ? $GLOBALS['scheduled'] : array(),
		'heartbeat_left'  => isset( $GLOBALS['sched']['rw_connector_heartbeat'] ),
	)
);
