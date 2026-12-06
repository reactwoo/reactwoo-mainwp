<?php
if ( ! function_exists( 'sanitize_user' ) ) {
	function sanitize_user( $name ) {
		return preg_replace( '/[^A-Za-z0-9 _.@-]/', '', (string) $name );
	}
}
if ( ! function_exists( 'rest_ensure_response' ) ) {
	function rest_ensure_response( $data ) {
		return $data;
	}
}
/**
 * Enrolment regression (P1-13 step 1.3): the portal must not need `uniqueid`
 * from the connector's signed /status (removed in connector 0.5.12, F1). It
 * waits for child_active and reads the ID from POST /identity.
 */

// Build the /status body from the real connector code, so the portal is tested
// against what the connector actually sends.
$ew_opts = $GLOBALS['rw_options'];
$ew_act  = isset( $GLOBALS['rw_active_plugins'] ) ? $GLOBALS['rw_active_plugins'] : array();
$GLOBALS['rw_options']['rw_connector_site_id']    = 9;
$GLOBALS['rw_options']['rw_connector_admin_login'] = 'owner';
$GLOBALS['rw_active_plugins'] = array( 'mainwp-child/mainwp-child.php', 'mainwp-child-reports/mainwp-child-reports.php' );
$ew_real = RW_Connector_Bootstrap::status();
if ( is_object( $ew_real ) && method_exists( $ew_real, 'get_data' ) ) {
	$ew_real = $ew_real->get_data();
}
rw_test( 'the real connector status reports the agent active without the connection id', is_array( $ew_real ) && ! empty( $ew_real['child_active'] ) && ! array_key_exists( 'uniqueid', $ew_real ) );

$ew_calls   = array();
$GLOBALS['rw_request_handler'] = static function ( $url, $args ) use ( &$ew_calls, $ew_real ) {
	$query = array();
	parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $query );
	$route = isset( $query['rest_route'] ) ? $query['rest_route'] : (string) parse_url( $url, PHP_URL_PATH );
	$ew_calls[] = $route;
	$bodies = array(
		'/reactwoo-connector/v2/install-components' => array( 'installed' => array( 'mainwp-child', 'mainwp-child-reports' ), 'managed' => true ),
		'/reactwoo-connector/v2/status'             => $ew_real,
		'/reactwoo-connector/v2/identity'           => array( 'admin' => 'owner', 'uniqueid' => 'child-security-id', 'auth_mode' => 'unique_id', 'child_version' => '6.4', 'child_active' => true ),
	);
	foreach ( $bodies as $suffix => $body ) {
		if ( substr( $route, -strlen( $suffix ) ) === $suffix ) {
			return array( 'response' => array( 'code' => 200 ), 'headers' => array(), 'body' => wp_json_encode( $body ) );
		}
	}
	return array( 'response' => array( 'code' => 404 ), 'headers' => array(), 'body' => '{}' );
};

$ew_attempt = (object) array( 'id' => 5, 'rest_root' => 'https://shop.example.com/wp-json/', 'user_id' => 12, 'subscription_id' => 900, 'managed_site_id' => 9 );
$ew_wait    = new ReflectionMethod( 'RW_Connection_Orchestrator', 'wait_for_child' );
$ew_wait->setAccessible( true );
$ew_start  = microtime( true );
$ew_status = $ew_wait->invoke( null, $ew_attempt, 9, 'portal-site-secret' );
rw_test( 'enrolment stops waiting as soon as the agent is active, without a connection id in status', is_array( $ew_status ) && ! empty( $ew_status['child_active'] ) && microtime( true ) - $ew_start < 1.5 );

$ew_calls = array();
$ew_prov  = new ReflectionMethod( 'RW_Connection_Orchestrator', 'provision_components' );
$ew_prov->setAccessible( true );
$ew_result = $ew_prov->invoke( null, $ew_attempt, (object) array( 'id' => 9 ) );
rw_test( 'provisioning installs, waits, then takes the connection id from identity', is_array( $ew_result ) && 'child-security-id' === $ew_result['uniqueid'] && 'owner' === $ew_result['admin'] && '6.4' === $ew_result['child_version'] );
rw_test( 'it calls install, status and identity in that order', 3 === count( $ew_calls ) && false !== strpos( $ew_calls[0], 'install-components' ) && false !== strpos( $ew_calls[1], '/status' ) && false !== strpos( $ew_calls[2], '/identity' ) );

// Every failed enrolment is audited, including components_timeout.
RW_Audit::$events = array();
RW_Connection_Orchestrator::audit_failure( $ew_attempt, RW_Connection_State::ACTION_REQUIRED, 'components_timeout' );
$ew_ev = isset( RW_Audit::$events[0] ) ? RW_Audit::$events[0] : array();
rw_test( 'a timed-out enrolment writes a maintenance_connection_failed audit event', isset( $ew_ev['event'] ) && 'maintenance_connection_failed' === $ew_ev['event'] && 9 === $ew_ev['context']['managed_site_id'] && 12 === $ew_ev['context']['user_id'] && 'components_timeout' === $ew_ev['context']['error_code'] && 5 === $ew_ev['context']['attempt_id'] );
$ew_src  = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-connection-orchestrator.php' );
$ew_fail = substr( $ew_src, strpos( $ew_src, 'private static function fail_and_revoke' ), 1200 );
rw_test( 'every failure path audits before redirecting', false !== strpos( $ew_fail, 'self::audit_failure(' ) && strpos( $ew_fail, 'self::audit_failure(' ) < strpos( $ew_fail, 'self::finish_redirect(' ) );

unset( $GLOBALS['rw_request_handler'] );
$GLOBALS['rw_options']        = $ew_opts;
$GLOBALS['rw_active_plugins'] = $ew_act;
