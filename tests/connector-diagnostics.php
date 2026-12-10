<?php
/**
 * P2-09: connector diagnostics (connect.diagnostics/v1), read-only.
 */

if ( ! function_exists( '_get_cron_array' ) ) {
	function _get_cron_array() { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		return isset( $GLOBALS['cd_cron'] ) ? $GLOBALS['cd_cron'] : array();
	}
}
require_once __DIR__ . '/../reactwoo-support-connector/includes/class-rw-connector-diagnostics.php';

$cd_now = 1765300000;
$GLOBALS['cd_cron'] = array(
	$cd_now - 7200 => array( 'a' => array(), 'b' => array() ),
	$cd_now - 60   => array( 'c' => array() ),
	$cd_now + 600  => array( 'd' => array() ),
);
$cd_saved = get_option( 'rw_connector_site_id', null );
update_option( 'rw_connector_site_id', 601, false );
$cd = RW_Connector_Diagnostics::build( $cd_now );
rw_contract_sample( 'diagnostics.v1', 'from-connector', $cd );
rw_test( 'P2-09 diagnostics identify the site and schema', 'connect.diagnostics/v1' === $cd['schema'] && 601 === $cd['site_id'] && gmdate( 'Y-m-d\TH:i:s\Z', $cd_now ) === $cd['generated_at'] );
rw_test( 'P2-09 only tasks over an hour late count as overdue', 2 === $cd['cron']['overdue'] );
$cd_ids = array_map( static function ( $c ) { return $c['id']; }, $cd['checks'] );
rw_test( 'P2-09 the checks cover HTTPS, error display, the debug log, the file editor, cron, PHP and search visibility', array( 'https', 'debug_display', 'debug_log_public', 'file_editor', 'cron', 'php_supported', 'search_visible' ) === $cd_ids );
$cd_ok = true;
foreach ( $cd['checks'] as $cd_c ) {
	$cd_ok = $cd_ok && in_array( $cd_c['status'], array( 'pass', 'fail' ), true ) && ( 'pass' === $cd_c['status'] ? 'none' === $cd_c['severity'] : in_array( $cd_c['severity'], array( 'notice', 'warning', 'critical' ), true ) );
}
rw_test( 'P2-09 every check has a status and a severity that matches it', $cd_ok );
$cd_json = (string) wp_json_encode( $cd );
rw_test( 'P2-09 diagnostics carry no secrets, emails or plugin names', false === strpos( $cd_json, 'site-secret' ) && false === strpos( $cd_json, '@' ) && false === strpos( $cd_json, '.php' ) && is_int( $cd['environment']['active_plugins'] ) );
rw_test( 'P2-09 the route is signed and read-only', false !== strpos( (string) file_get_contents( __DIR__ . '/../reactwoo-support-connector/includes/class-rw-connector-diagnostics.php' ), "'methods'             => 'GET',\n\t\t\t\t'callback'            => array( __CLASS__, 'handle' ),\n\t\t\t\t'permission_callback' => array( 'RW_Connector_Signing', 'verify_request' )," ) );
rw_test( 'P2-09 the route is registered and allowed on copies like the other reads', in_array( '/reactwoo-connector/v2/diagnostics', RW_Connector_Origin::READ_ROUTES, true ) && false !== strpos( (string) file_get_contents( __DIR__ . '/../reactwoo-support-connector/includes/class-rw-connector.php' ), 'RW_Connector_Diagnostics::register_routes();' ) );

if ( null === $cd_saved ) {
	delete_option( 'rw_connector_site_id' );
} else {
	update_option( 'rw_connector_site_id', $cd_saved, false );
}
unset( $GLOBALS['cd_cron'] );
