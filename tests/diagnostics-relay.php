<?php
/**
 * P2-09: diagnostics.read executor (hub) and relay (portal).
 */

require_once __DIR__ . '/../reactwoo-maint-bridge/includes/connect/class-rw-connect-diagnostics.php';
require_once __DIR__ . '/../reactwoo-support-portal/includes/class-rw-site-diagnostics.php';

$dr_good = json_decode( (string) file_get_contents( __DIR__ . '/../docs/contracts/examples/diagnostics.v1--from-connector.json' ), true );
$dr_good['site_id'] = 91;
$dr_filters_saved = isset( $GLOBALS['rw_filters'] ) ? $GLOBALS['rw_filters'] : array();
$dr_routes = array();
$dr_answer = $dr_good;
$GLOBALS['rw_filters']['rw_connect_diagnostics_fetch'] = static function () use ( &$dr_routes, &$dr_answer ) {
	return static function ( $route ) use ( &$dr_routes, &$dr_answer ) {
		$dr_routes[] = $route;
		return $dr_answer;
	};
};

// Hub executor.
$dr_r = RW_Connect_Diagnostics::run( array( 'portal_site_id' => 91 ) );
rw_test( 'P2-09 the executor asks the portal for that site\'s diagnostics over the hub channel', array( '/reactwoo/v1/hub/sites/91/diagnostics' ) === $dr_routes && is_array( $dr_r ) && 'connect.diagnostics/v1' === $dr_r['schema'] );
$dr_answer = array_merge( $dr_good, array( 'site_id' => 92 ) );
rw_test( 'P2-09 an answer for another site is rejected', is_wp_error( RW_Connect_Diagnostics::run( array( 'portal_site_id' => 91 ) ) ) );
$dr_answer = array( 'schema' => 'connect.site_profile/v1', 'site_id' => 91 );
rw_test( 'P2-09 an answer in another format is rejected', is_wp_error( RW_Connect_Diagnostics::run( array( 'portal_site_id' => 91 ) ) ) );
$dr_answer = new WP_Error( 'rw_maint_portal_unreachable', 'down' );
$dr_e = RW_Connect_Diagnostics::run( array( 'portal_site_id' => 91 ) );
rw_test( 'P2-09 a portal failure fails the job with its reason', is_wp_error( $dr_e ) && 'rw_maint_portal_unreachable' === $dr_e->get_error_code() );
rw_test( 'P2-09 a job with no site is refused without a call', is_wp_error( RW_Connect_Diagnostics::run( array() ) ) && 4 === count( $dr_routes ) );
RW_Connect_Gateway::reset_executors();
RW_Connect_Diagnostics::register();
$dr_ex = new ReflectionProperty( 'RW_Connect_Gateway', 'executors' );
$dr_ex->setAccessible( true );
rw_test( 'P2-09 diagnostics.read is the registered executor, and it is read-only', array( 'diagnostics.read' ) === array_keys( $dr_ex->getValue() ) && false === RW_Connect_Gateway::CAPABILITIES['diagnostics.read'] );
RW_Connect_Gateway::reset_executors();
$GLOBALS['rw_filters'] = $dr_filters_saved;

// Portal relay.
$dr_s = RW_Site_Diagnostics::sanitize( $dr_good, 91 );
rw_test( 'P2-09 the portal keeps a valid answer intact', is_array( $dr_s ) && $dr_good['checks'] === $dr_s['checks'] && $dr_good['environment'] === $dr_s['environment'] );
rw_test( 'P2-09 the portal rejects another site\'s or another format\'s answer', null === RW_Site_Diagnostics::sanitize( $dr_good, 92 ) && null === RW_Site_Diagnostics::sanitize( array_merge( $dr_good, array( 'schema' => 'x' ) ), 91 ) );
$dr_bad = $dr_good;
$dr_bad['environment']['secret'] = 'leak';
$dr_bad['extra']                 = 'leak';
$dr_bad['checks'][]              = array( 'id' => 'Bad Id', 'status' => 'pass', 'severity' => 'none', 'message' => 'x' );
$dr_bad['checks'][]              = array( 'id' => 'sneaky', 'status' => 'fail', 'severity' => 'none', 'message' => '<script>x</script>' . str_repeat( 'm', 300 ) );
$dr_b = RW_Site_Diagnostics::sanitize( $dr_bad, 91 );
$dr_last = end( $dr_b['checks'] );
rw_test( 'P2-09 the portal drops unknown fields and bad check ids, and bounds messages', ! isset( $dr_b['extra'] ) && ! isset( $dr_b['environment']['secret'] ) && count( $dr_good['checks'] ) + 1 === count( $dr_b['checks'] ) && 'warning' === $dr_last['severity'] && strlen( $dr_last['message'] ) <= 200 && false === strpos( $dr_last['message'], '<script' ) );

$dr_sites_saved  = RW_Sites::$sites;
RW_Sites::$sites = array( (object) array( 'id' => 91, 'user_id' => 5, 'status' => 'disconnected', 'site_url' => 'https://example.com' ) );
$dr_req = new class( '', array(), 'GET', '/reactwoo/v1/hub/sites/91/diagnostics' ) extends WP_REST_Request {
	public $params = array();
	public function set_param( $k, $v ) { $this->params[ $k ] = $v; }
	public function get_param( $k ) { return isset( $this->params[ $k ] ) ? $this->params[ $k ] : null; }
};
$dr_req->set_param( 'id', 91 );
$dr_h = RW_Site_Diagnostics::handle( $dr_req );
rw_test( 'P2-09 a disconnected site is not read', is_wp_error( $dr_h ) && 'rw_site_not_connected' === $dr_h->get_error_code() );
$dr_req->set_param( 'id', 99 );
$dr_h = RW_Site_Diagnostics::handle( $dr_req );
rw_test( 'P2-09 an unknown site is a 404', is_wp_error( $dr_h ) && 404 === $dr_h->get_error_data()['status'] );
RW_Sites::$sites = $dr_sites_saved;

$dr_rest = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/rest/class-rw-rest-controller.php' );
rw_test( 'P2-09 the relay route is hub-signed', 1 === preg_match( "#'/hub/sites/\(\?P<id>\\\\d\+\)/diagnostics',\s+array\(\s+'methods'\s+=> 'GET',\s+'callback'\s+=> array\( 'RW_Site_Diagnostics', 'handle' \),\s+'permission_callback' => array\( 'RW_Security', 'verify_hub_request' \),#", $dr_rest ) );
