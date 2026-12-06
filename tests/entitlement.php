<?php
/**
 * Entitlement for the gateway (contract C2): hub-signed, fail closed.
 */

require_once __DIR__ . '/../reactwoo-support-portal/includes/class-rw-site-entitlement.php';
require_once __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-portal-client.php';
require_once __DIR__ . '/../reactwoo-support-portal/includes/rest/class-rw-rest-controller.php';

$en_wpdb         = $GLOBALS['wpdb'];
$GLOBALS['wpdb'] = new RW_Test_Wpdb();
$GLOBALS['rw_wp_rand'] = 2;

class RW_Test_Entitlement_Subscription {
	public $status;
	public $plan;
	public function __construct( $status, $plan ) {
		$this->status = $status;
		$this->plan   = $plan;
	}
	public function get_id() {
		return 900;
	}
	public function get_status() {
		return $this->status;
	}
	public function get_meta( $key, $single = true ) {
		unset( $single );
		return '_rw_maintenance_entitlements' === $key && $this->plan ? array( 'plan_key' => $this->plan, 'is_maintenance' => true ) : '';
	}
}

$en_site = (object) array( 'id' => 81, 'user_id' => 12, 'subscription_id' => 900, 'status' => 'connected', 'site_url' => 'https://shop.example.com' );
update_option( RW_Site_Profile::option( 81 ), array( 'profile' => array( 'capabilities' => array( array( 'id' => 'snapshot.create', 'version' => 1, 'state' => 'enabled' ), array( 'id' => 'security.scan', 'version' => 1, 'state' => 'unsupported' ) ) ), 'fetched_at' => time() ), false );

// ---- Portal: building the answer ----
$en_now = 1800000000;
$en     = RW_Site_Entitlement::build( $en_site, new RW_Test_Entitlement_Subscription( 'active', 'standard' ), $en_now );
rw_contract_sample( 'entitlement.v1', 'active', RW_Site_Entitlement::wire( $en ) );
rw_test( 'an active maintenance site with a profile may receive writes', true === $en['writes_allowed'] && array() === $en['reasons'] );
rw_test( 'the answer carries the contract fields', 'connect.entitlement/v1' === $en['schema'] && 12 === $en['tenant_id'] && 81 === $en['site_id'] && 'standard' === $en['maintenance_plan'] && 'active' === $en['subscription_status'] && 'connected' === $en['site_state'] );
rw_test( 'it is valid for one hour', gmdate( 'c', $en_now + 3600 ) === $en['valid_until'] );
rw_test( 'capability states come from the site profile', array( 'snapshot.create' => 'enabled', 'security.scan' => 'unsupported' ) === $en['capabilities'] );
rw_test( 'support minutes are reported without side effects', array( 'included', 'purchased' ) === array_keys( $en['allowances']['support_minutes'] ) );
rw_test( 'the answer holds no secret', false === strpos( wp_json_encode( $en ), 'secret' ) );

$en_cases = array(
	'subscription_not_active' => array( $en_site, new RW_Test_Entitlement_Subscription( 'cancelled', 'standard' ) ),
	'no_maintenance_plan'     => array( $en_site, null ),
	'site_not_connected'      => array( (object) array_merge( (array) $en_site, array( 'status' => 'suspended' ) ), new RW_Test_Entitlement_Subscription( 'active', 'standard' ) ),
);
foreach ( $en_cases as $en_reason => $en_args ) {
	$en_r = RW_Site_Entitlement::build( $en_args[0], $en_args[1], $en_now );
	rw_test( "writes are refused with reason {$en_reason}", false === $en_r['writes_allowed'] && in_array( $en_reason, $en_r['reasons'], true ) );
}
$en_pc = RW_Site_Entitlement::build( $en_site, new RW_Test_Entitlement_Subscription( 'pending-cancel', 'standard' ), $en_now );
rw_contract_sample( 'entitlement.v1', 'pending-cancel', RW_Site_Entitlement::wire( $en_pc ) );
rw_test( 'a cancelled-but-paid-up subscription still allows writes', true === $en_pc['writes_allowed'] );
$GLOBALS['rw_options']['rw_portal_remote_actions_paused'] = 1;
$en_p = RW_Site_Entitlement::build( $en_site, new RW_Test_Entitlement_Subscription( 'active', 'standard' ), $en_now );
unset( $GLOBALS['rw_options']['rw_portal_remote_actions_paused'] );
rw_test( 'the portal pause refuses writes', false === $en_p['writes_allowed'] && in_array( 'remote_actions_paused', $en_p['reasons'], true ) && true === $en_p['remote_actions_paused'] );
delete_option( RW_Site_Profile::option( 81 ) );
$en_np = RW_Site_Entitlement::build( $en_site, new RW_Test_Entitlement_Subscription( 'active', 'standard' ), $en_now );
rw_test( 'without a site profile, writes are refused', false === $en_np['writes_allowed'] && in_array( 'no_site_profile', $en_np['reasons'], true ) );

// ---- Portal: hub signature ----
$en_secret = str_repeat( '7a', 32 );
RW_Portal_Secret_Box::store( 'rw_portal_maint_secret', $en_secret );
$en_hub = static function ( $route, $nonce, $secret, $path = null, $ts = null ) {
	$ts      = null === $ts ? (string) time() : (string) $ts;
	$payload = 'GET|' . $route . '|' . $ts . '|' . $nonce . '|' . hash( 'sha256', '' );
	return new WP_REST_Request( '', array( 'x-rw-signature' => hash_hmac( 'sha256', $payload, $secret ), 'x-rw-timestamp' => $ts, 'x-rw-nonce' => $nonce, 'x-rw-path' => null === $path ? $route : $path ), 'GET', $route );
};
$en_route = '/reactwoo/v1/hub/sites/81/entitlement';
rw_test( 'a hub-signed request is accepted', true === RW_Security::verify_hub_request( $en_hub( $en_route, 'en-1', $en_secret ) ) );
$en_rep = RW_Security::verify_hub_request( $en_hub( $en_route, 'en-1', $en_secret ) );
rw_test( 'it cannot be replayed', is_wp_error( $en_rep ) && 'rw_hub_replay' === $en_rep->get_error_code() );
$en_swap = $en_hub( '/reactwoo/v1/hub/sites/81/entitlement', 'en-2', $en_secret );
$en_swap = new WP_REST_Request( '', array( 'x-rw-signature' => $en_swap->get_header( 'x-rw-signature' ), 'x-rw-timestamp' => $en_swap->get_header( 'x-rw-timestamp' ), 'x-rw-nonce' => 'en-2', 'x-rw-path' => '' ), 'GET', '/reactwoo/v1/hub/sites/82/entitlement' );
rw_test( 'a signature for one site does not work for another', is_wp_error( RW_Security::verify_hub_request( $en_swap ) ) );
rw_test( 'a site connection key cannot sign hub requests', is_wp_error( RW_Security::verify_hub_request( $en_hub( $en_route, 'en-3', 'site-secret' ) ) ) );
rw_test( 'an old timestamp is refused', is_wp_error( RW_Security::verify_hub_request( $en_hub( $en_route, 'en-4', $en_secret, null, time() - 400 ) ) ) );
rw_test( 'a path header that does not match the route is refused', is_wp_error( RW_Security::verify_hub_request( $en_hub( $en_route, 'en-5', $en_secret, '/reactwoo/v1/sites/heartbeat' ) ) ) );
$GLOBALS['rw_registered_routes'] = array();
RW_Rest_Controller::register_routes();
$en_reg = isset( $GLOBALS['rw_registered_routes']['reactwoo/v1/hub/sites/(?P<id>\d+)/entitlement'] ) ? $GLOBALS['rw_registered_routes']['reactwoo/v1/hub/sites/(?P<id>\d+)/entitlement'] : array();
rw_test( 'the entitlement route is a hub-signed GET', 'GET' === ( isset( $en_reg['methods'] ) ? $en_reg['methods'] : '' ) && array( 'RW_Security', 'verify_hub_request' ) === ( isset( $en_reg['permission_callback'] ) ? $en_reg['permission_callback'] : null ) );

// ---- Bridge client ----
RW_Maint_Secret_Box::store( 'rw_maint_portal_secret', $en_secret );
rw_test( 'without a portal URL the hub refuses to ask', is_wp_error( RW_Maint_Portal_Client::entitlement( 81, true ) ) );
$GLOBALS['rw_options']['rw_maint_portal_url'] = 'http://reactwoo.com';
rw_test( 'a plain-http portal URL is ignored', '' === RW_Maint_Settings::portal_url() );
$GLOBALS['rw_options']['rw_maint_portal_url'] = 'https://reactwoo.com/';
$en_url = 'https://reactwoo.com/index.php?rest_route=' . rawurlencode( $en_route );
$GLOBALS['rw_http_get_args'] = array();
RW_Maint_Portal_Client::entitlement( 81, true );
$en_sent = end( $GLOBALS['rw_http_get_args'] );
$en_req  = new WP_REST_Request( '', array_change_key_case( $en_sent['args']['headers'], CASE_LOWER ), 'GET', $en_route );
rw_test( 'the hub calls the portal by query-style URL without following redirects', $en_url === $en_sent['url'] && 0 === $en_sent['args']['redirection'] );
rw_test( 'the portal verifies exactly what the hub sends', true === RW_Security::verify_hub_request( $en_req ) );

$en_doc = RW_Site_Entitlement::build( $en_site, new RW_Test_Entitlement_Subscription( 'active', 'standard' ) );
$GLOBALS['rw_http_get'][ $en_url ] = array( 'response' => array( 'code' => 200 ), 'headers' => array(), 'body' => wp_json_encode( $en_doc ) );
$en_got = RW_Maint_Portal_Client::entitlement( 81, true );
rw_test( 'the hub accepts a valid entitlement', is_array( $en_got ) && 'connect.entitlement/v1' === $en_got['schema'] );
$GLOBALS['rw_http_get_log'] = array();
RW_Maint_Portal_Client::entitlement( 81 );
rw_test( 'and caches it briefly', array() === $GLOBALS['rw_http_get_log'] );
$GLOBALS['rw_http_get'][ $en_url ] = array( 'response' => array( 'code' => 200 ), 'headers' => array(), 'body' => wp_json_encode( array_merge( $en_doc, array( 'site_id' => 99 ) ) ) );
rw_test( 'an answer for another site is rejected and not cached', is_wp_error( RW_Maint_Portal_Client::entitlement( 81, true ) ) && false === get_option( 'rw_maint_entitlement_81' ) );
$GLOBALS['rw_http_get'][ $en_url ] = array( 'response' => array( 'code' => 401 ), 'headers' => array(), 'body' => '{"code":"rw_hub_signature_invalid"}' );
$en_err = RW_Maint_Portal_Client::entitlement( 81, true );
rw_test( 'a refusal is passed on as an error (fail closed)', is_wp_error( $en_err ) && 'rw_hub_signature_invalid' === $en_err->get_error_code() );
unset( $GLOBALS['rw_http_get'][ $en_url ] );
rw_test( 'an unreachable portal is an error', is_wp_error( RW_Maint_Portal_Client::entitlement( 81, true ) ) );

$en_schema = json_decode( file_get_contents( __DIR__ . '/../docs/contracts/entitlement.v1.schema.json' ), true );
$en_full   = RW_Site_Entitlement::build( $en_site, null, $en_now );
rw_contract_sample( 'entitlement.v1', 'no-subscription', RW_Site_Entitlement::wire( $en_full ) );
rw_test( 'an entitlement with no capabilities is sent as a JSON object, not a list', '{}' === wp_json_encode( RW_Site_Entitlement::wire( array( 'capabilities' => array() ) )['capabilities'] ) );
rw_test(
	'the entitlement matches the published JSON Schema',
	array() === array_diff( $en_schema['required'], array_keys( $en_full ) )
		&& array() === array_diff( array_keys( $en_full ), array_keys( $en_schema['properties'] ) )
		&& array() === array_diff( $en_full['reasons'], $en_schema['properties']['reasons']['items']['enum'] )
		&& in_array( $en_full['maintenance_plan'], $en_schema['properties']['maintenance_plan']['enum'], true )
);
unset( $GLOBALS['rw_options']['rw_maint_portal_url'], $GLOBALS['rw_wp_rand'] );
delete_option( 'rw_portal_maint_secret' );
$GLOBALS['rw_options']['rw_maint_portal_secret'] = str_repeat( 'ab', 32 );
$GLOBALS['wpdb'] = $en_wpdb;
