<?php
/**
 * Connector 0.5.25: copies of a website stay silent; uninstall deletes the
 * connector's own safety snapshots and nothing else.
 */

// ---- A copy of a website does not send heartbeats as the original ----
$c5_opts = $GLOBALS['rw_options'];
$c5_home = isset( $GLOBALS['rw_home_url'] ) ? $GLOBALS['rw_home_url'] : null;
$GLOBALS['rw_options']['rw_connector_site_id']        = 71;
$GLOBALS['rw_options']['rw_connector_portal_url']     = 'https://reactwoo.com';
$GLOBALS['rw_options'][ RW_Connector_Origin::OPTION ] = 'reactwoo.com';
RW_Connector_Secret_Box::store( RW_Connector::SECRET_OPTION, str_repeat( 'cd', 32 ) );
$c5_sent = array();
$GLOBALS['rw_http_post_handler'] = null;
$c5_prev_requests = isset( $GLOBALS['rw_http_posts'] ) ? $GLOBALS['rw_http_posts'] : null;

$GLOBALS['rw_home_url'] = 'https://staging.reactwoo.com';
rw_test( 'a copy at another address is recognised', true === RW_Connector::heartbeat_paused_for_copy() );
$GLOBALS['rw_home_url'] = 'https://reactwoo.com';
rw_test( 'the original website is not paused', false === RW_Connector::heartbeat_paused_for_copy() );
$c5_src  = (string) file_get_contents( __DIR__ . '/../reactwoo-support-connector/includes/class-rw-connector.php' );
$c5_send = substr( $c5_src, strpos( $c5_src, 'public static function send_heartbeat()' ), 3000 );
rw_test( 'the heartbeat stops before signing or sending anything when the website is a copy', false !== strpos( $c5_send, 'if ( self::heartbeat_paused_for_copy() ) {' ) && strpos( $c5_send, 'heartbeat_paused_for_copy' ) < strpos( $c5_send, 'build_route_headers' ) && strpos( $c5_send, 'heartbeat_paused_for_copy' ) < strpos( $c5_send, 'wp_remote_post' ) );
$GLOBALS['rw_options'] = $c5_opts;
if ( null === $c5_home ) {
	unset( $GLOBALS['rw_home_url'] );
} else {
	$GLOBALS['rw_home_url'] = $c5_home;
}

// ---- Uninstall deletes the connector's own snapshots ----
if ( ! function_exists( 'rw_connector_uninstall_remove_snapshots' ) ) {
	if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
		define( 'WP_UNINSTALL_PLUGIN', 'x' );
	}
	$c5_o = $GLOBALS['rw_options'];
	include __DIR__ . '/../reactwoo-support-connector/uninstall.php';
	$GLOBALS['rw_options'] = $c5_o;
}
$c5_base = sys_get_temp_dir() . '/rw-c5-' . getmypid();
$c5_snap = $c5_base . '/reactwoo-private/snapshots';
$c5_out  = $c5_base . '-outside';
@mkdir( $c5_snap, 0700, true );
@mkdir( $c5_out, 0777, true );
file_put_contents( $c5_snap . '/rwsnap_20261206T172700Z_abcdef12.zip', 'zip' );
file_put_contents( $c5_snap . '/rwsnap_20261207T010000Z_0123abcd.zip.partial7', 'zip' );
file_put_contents( $c5_snap . '/.partial-ab12cd.sql', 'sql' );
file_put_contents( $c5_snap . '/customer-notes.txt', 'keep' );
file_put_contents( $c5_out . '/rwsnap_20261206T000000Z_ffffffff.zip', 'outside' );
@symlink( $c5_out . '/rwsnap_20261206T000000Z_ffffffff.zip', $c5_snap . '/rwsnap_20261205T000000Z_eeeeeeee.zip' );
$c5_n = rw_connector_uninstall_remove_snapshots( $c5_base );
rw_test( 'uninstall deletes the snapshots and partial exports', 3 === $c5_n && ! file_exists( $c5_snap . '/rwsnap_20261206T172700Z_abcdef12.zip' ) && ! file_exists( $c5_snap . '/.partial-ab12cd.sql' ) );
rw_test( 'it leaves other files, and never follows a link out of the folder', file_exists( $c5_snap . '/customer-notes.txt' ) && 'outside' === @file_get_contents( $c5_out . '/rwsnap_20261206T000000Z_ffffffff.zip' ) && is_dir( $c5_snap ) );
@unlink( $c5_snap . '/customer-notes.txt' );
@unlink( $c5_snap . '/rwsnap_20261205T000000Z_eeeeeeee.zip' );
rw_connector_uninstall_remove_snapshots( $c5_base );
rw_test( 'the empty snapshot folders are removed', ! file_exists( $c5_base . '/reactwoo-private' ) );
@unlink( $c5_out . '/rwsnap_20261206T000000Z_ffffffff.zip' );
@rmdir( $c5_out );
@rmdir( $c5_base );
$c5_un = (string) file_get_contents( __DIR__ . '/../reactwoo-support-connector/uninstall.php' );
rw_test( 'uninstall calls the snapshot clean-up on the content folder', false !== strpos( $c5_un, 'rw_connector_uninstall_remove_snapshots( WP_CONTENT_DIR );' ) );
