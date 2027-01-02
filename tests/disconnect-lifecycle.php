<?php
/**
 * P1-13 rerun defect 1: after a disconnect, a heartbeat must not reconnect the
 * site, and the connector must forget its key.
 */

if ( ! class_exists( 'RW_Rest_Controller' ) ) {
	require_once __DIR__ . '/../reactwoo-support-portal/includes/rest/class-rw-rest-controller.php';
}

$dl_hb = static function ( $site_id, $nonce ) {
	$ts   = (string) time();
	$body = wp_json_encode( array( 'connector_version' => '0.5.22', 'wp_version' => '6.7', 'php_version' => '8.3', 'site_url' => 'https://example.com' ) );
	$sig  = hash_hmac( 'sha256', 'POST|/reactwoo/v1/sites/heartbeat|' . $ts . '|' . $nonce . '|' . hash( 'sha256', $body ), 'site-secret' );
	return new WP_REST_Request( $body, array( 'x-rw-site-id' => (string) $site_id, 'x-rw-signature' => $sig, 'x-rw-timestamp' => $ts, 'x-rw-nonce' => $nonce, 'x-rw-path' => '/reactwoo/v1/sites/heartbeat' ), 'POST', '/reactwoo/v1/sites/heartbeat' );
};
$dl_sites_before = RW_Sites::$sites;
RW_Sites::$sites = array(
	(object) array( 'id' => 71, 'user_id' => 12, 'status' => 'disconnected', 'connection_method' => 'v2', 'connection_state' => 'connected', 'site_url' => 'https://example.com', 'last_seen' => 'before' ),
	(object) array( 'id' => 72, 'user_id' => 12, 'status' => 'suspended', 'connection_method' => 'v2', 'connection_state' => 'connected', 'site_url' => 'https://example.com', 'last_seen' => 'before' ),
	(object) array( 'id' => 73, 'user_id' => 12, 'status' => 'pending', 'connection_method' => 'v1', 'connection_state' => '', 'site_url' => 'https://example.com', 'last_seen' => 'before' ),
);
RW_Audit::$events = array();

$dl_r = RW_Rest_Controller::heartbeat( $dl_hb( 71, 'dl-hb-1' ) );
rw_test( 'a heartbeat from a disconnected site is refused with rw_site_disconnected', is_wp_error( $dl_r ) && 'rw_site_disconnected' === $dl_r->get_error_code() && 403 === $dl_r->get_error_data()['status'] );
rw_test( 'it does not reconnect the site or refresh it', 'disconnected' === RW_Sites::$sites[0]->status && 'before' === RW_Sites::$sites[0]->last_seen );
rw_test( 'the refusal is audited', 'site_heartbeat_refused' === RW_Audit::$events[0]['event'] );

$dl_r = RW_Rest_Controller::heartbeat( $dl_hb( 72, 'dl-hb-2' ) );
rw_test( 'a heartbeat from a paused site is recorded but does not resume maintenance', ! is_wp_error( $dl_r ) && 'suspended' === RW_Sites::$sites[1]->status && 'before' !== RW_Sites::$sites[1]->last_seen );

$dl_r = RW_Rest_Controller::heartbeat( $dl_hb( 73, 'dl-hb-3' ) );
rw_test( 'a heartbeat still marks a pending legacy site connected', ! is_wp_error( $dl_r ) && 'connected' === RW_Sites::$sites[2]->status );

$dl_r = RW_Rest_Controller::heartbeat( $dl_hb( 74, 'dl-hb-4' ) );
rw_test( 'a heartbeat for an unknown site is refused but never tells it to forget its key', is_wp_error( $dl_r ) && 'rw_site_unknown' === $dl_r->get_error_code() );

// Connector side.
$dl_opts = $GLOBALS['rw_options'];
$dl_enrol = static function () {
	$GLOBALS['rw_options']['rw_connector_site_id']    = 71;
	$GLOBALS['rw_options']['rw_connector_portal_url'] = 'https://reactwoo.com';
	$GLOBALS['rw_options'][ RW_Connector::SECRET_OPTION ] = 'rwsb1:secret';
};
$dl_reply = static function ( $code, $body ) {
	return array( 'response' => array( 'code' => $code ), 'headers' => array(), 'body' => wp_json_encode( $body ) );
};
$dl_enrol();
rw_test( 'the connector ignores a successful heartbeat', false === RW_Connector::handle_heartbeat_response( $dl_reply( 200, array( 'received' => true ) ) ) && 71 === $GLOBALS['rw_options']['rw_connector_site_id'] );
rw_test( 'the connector ignores other refusals, such as a signature error during key rotation', false === RW_Connector::handle_heartbeat_response( $dl_reply( 401, array( 'code' => 'rw_signature_invalid' ) ) ) && false === RW_Connector::handle_heartbeat_response( $dl_reply( 403, array( 'code' => 'rw_site_origin_mismatch' ) ) ) && false === RW_Connector::handle_heartbeat_response( $dl_reply( 404, array( 'code' => 'rw_site_unknown' ) ) ) && false === RW_Connector::handle_heartbeat_response( new WP_Error( 'http', 'down' ) ) && 71 === $GLOBALS['rw_options']['rw_connector_site_id'] );
rw_test( 'when the portal says the site was disconnected, the connector forgets its key', true === RW_Connector::handle_heartbeat_response( $dl_reply( 403, array( 'code' => 'rw_site_disconnected' ) ) ) && ! isset( $GLOBALS['rw_options']['rw_connector_site_id'] ) && ! isset( $GLOBALS['rw_options']['rw_connector_portal_url'] ) && ! isset( $GLOBALS['rw_options'][ RW_Connector::SECRET_OPTION ] ) );

$dl_enrol();
$GLOBALS['rw_registered_routes'] = array();
RW_Connector_Bootstrap::register_routes();
$dl_route = isset( $GLOBALS['rw_registered_routes']['reactwoo-connector/v2/disconnect'] ) ? $GLOBALS['rw_registered_routes']['reactwoo-connector/v2/disconnect'] : array();
rw_test( 'the connector has a portal-signed disconnect route', isset( $dl_route['permission_callback'] ) && array( 'RW_Connector_Bootstrap', 'verify_signature' ) === $dl_route['permission_callback'] );
RW_Connector_Bootstrap::disconnect();
rw_test( 'the disconnect route forgets the key and stops heartbeats', ! isset( $GLOBALS['rw_options']['rw_connector_site_id'] ) && ! isset( $GLOBALS['rw_options'][ RW_Connector::SECRET_OPTION ] ) );

// Portal tells the site on customer disconnect, before telling the hub.
$dl_src = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-portal-account.php' );
$dl_fn  = substr( $dl_src, strpos( $dl_src, 'private static function handle_disconnect_site' ), 1500 );
rw_test( 'a customer disconnect tells the website to forget its key', false !== strpos( $dl_fn, 'self::tell_site_disconnected( $site );' ) && false !== strpos( $dl_fn, "'status'           => 'disconnected'," ) && strpos( $dl_fn, "'status'           => 'disconnected'," ) < strpos( $dl_fn, 'self::tell_site_disconnected(' ) );

$GLOBALS['rw_options'] = $dl_opts;
RW_Sites::$sites       = $dl_sites_before;

// ---- Defect 2: a disconnected site is removed from MainWP ----
$dl_mopts = $GLOBALS['rw_options'];
$GLOBALS['rw_options']['rw_maint_mainwp_url'] = 'https://mainwp.example.org';
$dl_mw_calls = array();
$dl_mw_fail  = false;
$GLOBALS['rw_request_handler'] = static function ( $url, $args ) use ( &$dl_mw_calls, &$dl_mw_fail ) {
	$dl_mw_calls[] = $args['method'] . ' ' . preg_replace( '#^.*/mainwp/v2/#', '', strtok( $url, '?' ) );
	if ( $dl_mw_fail && 'DELETE' === $args['method'] ) {
		return array( 'response' => array( 'code' => 500 ), 'headers' => array(), 'body' => '{"message":"nope"}' );
	}
	return array( 'response' => array( 'code' => 200 ), 'headers' => array(), 'body' => '{"success":true}' );
};
RW_Maint_Audit::$events = array();
$dl_bsite = (object) array( 'id' => 5, 'portal_site_id' => 71, 'subscription_id' => 900, 'user_id' => 12, 'mainwp_site_id' => 32 );
$dl_res   = RW_Maint_MainWP_Client::disconnect_site( $dl_bsite );
$dl_evs   = array_column( RW_Maint_Audit::$events, 'event' );
rw_test( 'disconnect removes the site from MainWP', ! is_wp_error( $dl_res ) && array( 'DELETE sites/32/remove/' ) === $dl_mw_calls );
rw_test( 'and forgets the MainWP id, so re-enrolment adds one fresh site', 0 === $dl_bsite->mainwp_site_id && in_array( 'mainwp_site_removed', $dl_evs, true ) );

// The entry belongs to the website, not to the record.
$dl_try = static function ( $how, array $set ) use ( &$dl_mw_calls ) {
	$dl_mw_calls                  = array();
	RW_Maint_Audit::$events       = array();
	$row                          = (object) array_merge( array( 'id' => 8, 'portal_site_id' => 74, 'subscription_id' => 900, 'user_id' => 12, 'mainwp_site_id' => 32, 'site_url' => 'https://customer.example' ), isset( $set['row'] ) ? $set['row'] : array() );
	$had                          = RW_Maint_Sites::$site;
	RW_Maint_Sites::$site         = clone $row;
	RW_Maint_Sites::$shared       = array_key_exists( 'shared', $set ) ? $set['shared'] : false;
	RW_Maint_Sites::$busy         = ! empty( $set['busy'] );
	RW_Maint_Sites::$refuse       = ! empty( $set['refuse'] );
	$GLOBALS['wpdb']->mainwp_32   = isset( $set['record'] ) ? $set['record'] : 'https://customer.example/';
	$GLOBALS['wpdb']->last_error  = '';
	$r                            = RW_Maint_MainWP_Client::$how( $row );
	$out                          = array( $dl_mw_calls, (int) RW_Maint_Sites::$site->mainwp_site_id, array_column( RW_Maint_Audit::$events, 'event' ), RW_Maint_MainWP_Client::removal_refused(), is_wp_error( $r ) );
	RW_Maint_Sites::$site         = $had;
	RW_Maint_Sites::$shared       = false;
	RW_Maint_Sites::$busy         = false;
	RW_Maint_Sites::$refuse       = false;
	$GLOBALS['wpdb']->mainwp_32   = null;
	$GLOBALS['wpdb']->last_error  = '';
	return $out;
};
$dl_wpdb         = $GLOBALS['wpdb'];
$GLOBALS['wpdb'] = new RW_Test_Wpdb();
$dl_gone         = array( 'DELETE sites/32/remove/' );
rw_test( 'the only record using an entry still removes it, on disconnect and in the daily clean-up', $dl_gone === $dl_try( 'disconnect_site', array() )[0] && $dl_gone === $dl_try( 'purge_site', array() )[0] );
rw_test( 'an entry another record is working with is kept, and this record lets go', array( array(), 0, array( 'mainwp_site_kept' ), false, false ) === $dl_try( 'disconnect_site', array( 'shared' => true ) ) && array( array(), 0, array( 'mainwp_site_kept' ), false ) === array_slice( $dl_try( 'purge_site', array( 'shared' => true ) ), 0, 4 ) );
rw_test( 'an entry that is now a different website is never removed', array( array(), 0, array( 'mainwp_site_kept' ), false, false ) === $dl_try( 'disconnect_site', array( 'record' => 'https://someone-else.example/' ) ) );
$dl_unsure = array();
foreach ( array( 'sharing unreadable' => array( 'shared' => null ), 'entry unreadable' => array( 'record' => 'error' ), 'another change running' => array( 'busy' => true ), 'letting go not saved' => array( 'shared' => true, 'refuse' => true ) ) as $dl_why => $dl_set ) {
	foreach ( array( 'disconnect_site', 'purge_site' ) as $dl_how ) {
		$dl_r = $dl_try( $dl_how, $dl_set );
		if ( array( array(), 32, array(), true ) !== array_slice( $dl_r, 0, 4 ) ) {
			$dl_unsure[] = $dl_why . ' (' . $dl_how . ')';
		}
	}
}
rw_test( 'when it cannot be sure, nothing is removed or changed, and it can be tried again: ' . ( $dl_unsure ? implode( ', ', $dl_unsure ) : 'all 8' ), array() === $dl_unsure );
rw_test( 'every lock taken is given back', 0 === RW_Maint_Sites::$locks );
$GLOBALS['wpdb'] = $dl_wpdb;

$dl_mw_calls = array();
$dl_mw_fail  = true;
RW_Maint_Audit::$events = array();
$dl_bsite2 = (object) array( 'id' => 6, 'portal_site_id' => 72, 'subscription_id' => 900, 'user_id' => 12, 'mainwp_site_id' => 33 );
RW_Maint_MainWP_Client::disconnect_site( $dl_bsite2 );
rw_test( 'if removal fails, the site is still disconnected in MainWP and the failure is audited', array( 'DELETE sites/33/remove/', 'POST sites/33/disconnect/' ) === $dl_mw_calls && in_array( 'mainwp_site_remove_failed', array_column( RW_Maint_Audit::$events, 'event' ), true ) && 33 === $dl_bsite2->mainwp_site_id );
unset( $GLOBALS['rw_request_handler'] );
$GLOBALS['rw_options'] = $dl_mopts;

// ---- Defect 3: the hub pause stops checks and every other MainWP job ----
$dl_popts = $GLOBALS['rw_options'];
$GLOBALS['rw_options']['rw_maint_mainwp_url']             = 'https://mainwp.example.org';
$GLOBALS['rw_options']['rw_maint_remote_actions_paused'] = 1;
$dl_mw_calls = array();
$dl_mw_fail  = false;
$GLOBALS['rw_request_handler'] = static function ( $url, $args ) use ( &$dl_mw_calls ) {
	$dl_mw_calls[] = $args['method'] . ' ' . preg_replace( '#^.*/mainwp/v2/#', '', strtok( $url, '?' ) );
	return array( 'response' => array( 'code' => 200 ), 'headers' => array(), 'body' => '{"success":true}' );
};
$dl_psite = (object) array( 'id' => 17, 'portal_site_id' => 73, 'subscription_id' => 900, 'user_id' => 12, 'mainwp_site_id' => 34, 'site_url' => 'https://example.com' );
$dl_blocked = array();
foreach ( array( 'check', 'sync', 'reconnect', 'resume' ) as $dl_action ) {
	$dl_m = new ReflectionMethod( 'RW_Maint_MainWP_Client', 'send_lifecycle_action' );
	$dl_m->setAccessible( true );
	$dl_r = $dl_m->invoke( null, $dl_psite, $dl_action );
	$dl_blocked[ $dl_action ] = is_wp_error( $dl_r ) && 'rw_remote_actions_paused' === $dl_r->get_error_code();
}
rw_test( 'while paused, check, sync, reconnect and resume never reach MainWP', ! in_array( false, $dl_blocked, true ) && array() === $dl_mw_calls );
$dl_m->invoke( null, $dl_psite, 'suspend' );
rw_test( 'while paused, a site can still be suspended', array( 'POST sites/34/suspend/' ) === $dl_mw_calls );
$dl_mw_calls = array();
RW_Maint_MainWP_Client::disconnect_site( $dl_psite );
rw_test( 'while paused, a site can still be disconnected and removed', array( 'DELETE sites/34/remove/' ) === $dl_mw_calls );

RW_Connect_Gateway::set_store( new RW_Test_Connect_Store() );
$dl_g = RW_Connect_Gateway::create( array( 'portal_site_id' => 91, 'tenant_id' => 12, 'capability' => 'diagnostics.read', 'idempotency_key' => 'paused-read-1', 'args' => array() ) );
rw_test( 'while paused, the Connect gateway refuses read jobs too', is_wp_error( $dl_g ) && 'rw_remote_actions_paused' === $dl_g->get_error_code() );
RW_Connect_Gateway::set_store( null );

unset( $GLOBALS['rw_request_handler'] );
$GLOBALS['rw_options'] = $dl_popts;

// ---- Defect 4: Connect form redirects in one pass ----
$dl_acct = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-portal-account.php' );
rw_test( 'account actions are processed on template_redirect, before any output', false !== strpos( $dl_acct, "add_action( 'template_redirect', array( __CLASS__, 'maybe_handle_actions_early' ), 20 );" ) );
$dl_render = substr( $dl_acct, strpos( $dl_acct, 'public static function render()' ), 2500 );
rw_test( 'render() no longer runs actions mid-page, only the once-per-request guard', false === strpos( $dl_render, 'self::handle_actions();' ) && false !== strpos( $dl_render, 'self::run_actions_once();' ) );
$dl_flag = new ReflectionProperty( 'RW_Portal_Account', 'actions_handled' );
$dl_flag->setAccessible( true );
$dl_flag->setValue( null, false );
$dl_once = new ReflectionMethod( 'RW_Portal_Account', 'run_actions_once' );
$dl_once->setAccessible( true );
$_POST = array();
$dl_once->invoke( null );
$dl_first = $dl_flag->getValue( null );
$_POST = array( 'rw_portal_action' => 'disconnect_site' );
$dl_once->invoke( null ); // Must not run again (no nonce here, so a second run would add a notice).
rw_test( 'a form post is handled at most once per request, so its action token is used once', true === $dl_first && true === $dl_flag->getValue( null ) );
$_POST = array();
$dl_flag->setValue( null, false );
$_POST = array( 'rw_portal_action' => 'connect_wordpress' );
RW_Portal_Account::maybe_handle_actions_early();
rw_test( 'the early handler ignores posts that are not on the maintenance page', false === $dl_flag->getValue( null ) );
$_POST = array();

// The connection state survives the trip through the website's authorisation screen.
$dl_auth = RW_Connection_Orchestrator::authorization_redirect_url( 'https://example.com/wp-admin/authorize-application.php', 'https://reactwoo.com/my-account/maintenance/', 'st_AbC-123_xyz', 'app-uuid' );
parse_str( (string) parse_url( $dl_auth, PHP_URL_QUERY ), $dl_q ); // What WordPress reads from $_GET.
$dl_cb = $dl_q['success_url'] . ( false === strpos( $dl_q['success_url'], '?' ) ? '?' : '&' ) . 'site_url=' . rawurlencode( 'https://example.com' ) . '&user_login=owner&password=' . rawurlencode( 'abcd efgh ijkl' );
parse_str( (string) parse_url( $dl_cb, PHP_URL_QUERY ), $dl_back );
rw_test( 'the state comes back on the callback after WordPress appends its credentials', 'callback' === $dl_back['rw_connect'] && 'st_AbC-123_xyz' === RW_Connection_Orchestrator::state_from_callback_query( $dl_back['state'] ) && 'owner' === $dl_back['user_login'] );

// ---- Defect 5: re-enrolling a disconnected site ----
$dl_dis = (object) array( 'id' => 80, 'status' => 'disconnected', 'connection_state' => RW_Connection_State::CONNECTED );
rw_test( 'a disconnected site is not treated as connected, whatever its last state', false === RW_Connection_Orchestrator::record_is_connected( $dl_dis ) );
$dl_out = RW_Connection_Orchestrator::outcome_for_attempt( $dl_dis, RW_Connection_State::AWAITING_AUTHORISATION, '', '' );
rw_test( 'starting a re-enrolment does not show the site as protected again', true === $dl_out['downgraded'] && 'disconnected' === $dl_out['status'] && RW_Connection_State::AWAITING_AUTHORISATION === $dl_out['connection_state'] );
$dl_fail = RW_Connection_Orchestrator::outcome_for_attempt( $dl_dis, RW_Connection_State::ACTION_REQUIRED, 'management_not_connected', 'x' );
rw_test( 'a failed re-enrolment leaves it disconnected with the reason', 'disconnected' === $dl_fail['status'] && 'management_not_connected' === $dl_fail['connection_error_code'] );
$dl_live = (object) array( 'id' => 81, 'status' => 'connected', 'connection_state' => RW_Connection_State::CONNECTED );
rw_test( 'a failed reconnect of a live site still keeps it connected', false === RW_Connection_Orchestrator::outcome_for_attempt( $dl_live, RW_Connection_State::ACTION_REQUIRED, 'x', 'y' )['downgraded'] );
$dl_osrc = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-connection-orchestrator.php' );
rw_test( 'a hub that does not finish the first check is audited', false !== strpos( $dl_osrc, "self::audit_failure( \$attempt, RW_Connection_State::ACTION_REQUIRED, 'management_not_connected' );" ) );

// ---- Defect 7: deleting the connector removes what it installed ----
$dl_uopts = $GLOBALS['rw_options'];
$GLOBALS['rw_options']['rw_connector_installed_components'] = array( 'mainwp-child/mainwp-child.php' ); // Reports was already on the site.
$GLOBALS['rw_options']['rw_connector_site_id']    = 71;
$GLOBALS['rw_options']['rw_connector_managed']    = '1';
$GLOBALS['rw_options']['rw_connector_encryption_key'] = 'k';
$GLOBALS['rw_options']['rw_connector_child_link_backup'] = array( 'options' => array() );
$GLOBALS['rw_options']['rw_some_other_plugin'] = 'keep';
$GLOBALS['dl_deactivated'] = array();
$GLOBALS['dl_deleted']     = array();
if ( ! function_exists( 'deactivate_plugins' ) ) {
	function deactivate_plugins( $plugins, $silent = false, $network = null ) {
		$GLOBALS['dl_deactivated'][] = (array) $plugins;
	}
}
if ( ! function_exists( 'delete_plugins' ) ) {
	function delete_plugins( $plugins ) {
		$GLOBALS['dl_deleted'][] = (array) $plugins;
		return true;
	}
}
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	define( 'WP_UNINSTALL_PLUGIN', 'reactwoo-support-connector/reactwoo-support-connector.php' );
}
$dl_real_wpdb = $GLOBALS['wpdb'];
if ( ! class_exists( 'wpdb' ) ) {
	eval( 'class wpdb {}' );
}
$GLOBALS['wpdb'] = new class() extends wpdb {
	public $options = 'wp_options';
	public $queries = array();
	public function esc_like( $t ) {
		return addcslashes( $t, '_%\\' );
	}
	public function prepare( $q, $a ) {
		return str_replace( '%s', "'" . $a . "'", $q );
	}
	public function query( $q ) {
		$this->queries[] = $q;
		return 0;
	}
};
include __DIR__ . '/../reactwoo-support-connector/uninstall.php';
$dl_nonce_q = $GLOBALS['wpdb']->queries;
rw_test( 'deleting the connector deactivates and deletes only the plugins it installed', array( array( 'mainwp-child/mainwp-child.php' ) ) === $GLOBALS['dl_deleted'] && in_array( array( 'mainwp-child/mainwp-child.php' ), $GLOBALS['dl_deactivated'], true ) && false === strpos( wp_json_encode( $GLOBALS['dl_deleted'] ), 'reports' ) );
rw_test( 'it removes the connector settings and keeps unrelated ones and the previous link backup', ! isset( $GLOBALS['rw_options']['rw_connector_site_id'] ) && ! isset( $GLOBALS['rw_options']['rw_connector_managed'] ) && ! isset( $GLOBALS['rw_options']['rw_connector_encryption_key'] ) && ! isset( $GLOBALS['rw_options']['rw_connector_installed_components'] ) && 'keep' === $GLOBALS['rw_options']['rw_some_other_plugin'] && isset( $GLOBALS['rw_options']['rw_connector_child_link_backup'] ) );
$GLOBALS['rw_options']['rw_connector_installed_components'] = array( '../../evil.php', 'akismet/akismet.php' );
$GLOBALS['dl_deleted'] = array();
include __DIR__ . '/../reactwoo-support-connector/uninstall.php';
rw_test( 'it never deletes anything outside the two maintenance plugins', array() === $GLOBALS['dl_deleted'] );
rw_test( 'it clears its replay-protection rows', 1 === count( $dl_nonce_q ) && false !== strpos( $dl_nonce_q[0], "LIKE '\\_rw\\_nonce\\_%'" ) );
$GLOBALS['wpdb'] = $dl_real_wpdb;
$dl_isrc = (string) file_get_contents( __DIR__ . '/../reactwoo-support-connector/includes/class-rw-component-installer.php' );
$dl_ens  = substr( $dl_isrc, strpos( $dl_isrc, 'private static function ensure_slug' ) );
rw_test( 'the installer records only plugins it downloaded, not ones already present', strpos( $dl_ens, 'self::record_installed( $file );' ) > strpos( $dl_ens, 'self::install_staged_package( $staged );' ) && strpos( $dl_ens, 'self::record_installed' ) > strpos( $dl_ens, 'if ( self::plugin_installed( $file ) ) {' ) );
$GLOBALS['rw_options'] = $dl_uopts;

// ---- Defect 6: Managed Sites and Audit links point at the page's real address ----
foreach ( array( 'class-rw-portal-sites-admin.php', 'class-rw-portal-audit-admin.php', 'class-rw-support-site-admin.php' ) as $dl_f ) {
	$dl_s = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/' . $dl_f );
	rw_test( "{$dl_f} links to admin.php, where its Support Portal page lives, not tools.php", false === strpos( $dl_s, "admin_url( 'tools.php" ) );
}
$dl_sa = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-portal-sites-admin.php' );
rw_test( 'Managed Sites is registered under the Support Portal menu', false !== strpos( $dl_sa, "add_submenu_page(\n\t\t\tRW_Portal_Admin_Menu::PARENT_SLUG" ) );

// ---- Defect 8: the temporary application password has a clear name ----
$dl_auth2 = RW_Connection_Orchestrator::authorization_redirect_url( 'https://example.com/wp-admin/authorize-application.php', 'https://reactwoo.com/my-account/maintenance/', 'st1', 'app' );
parse_str( (string) parse_url( $dl_auth2, PHP_URL_QUERY ), $dl_q2 );
rw_test( 'the temporary application password is named ReactWoo-Maintenance-setup, with no spaces to lose', 'ReactWoo-Maintenance-setup' === $dl_q2['app_name'] );

// ---- Defect 9: the hidden plugins' admin scripts are not loaded ----
rw_test( 'scripts from the hidden plugins are recognised', RW_Whitelabel::asset_is_hidden( 'https://example.com/wp-content/plugins/mainwp-child-reports/js/uninstall.js?ver=2' ) && RW_Whitelabel::asset_is_hidden( 'https://example.com/wp-content/plugins/mainwp-child/assets/js/x.js' ) );
rw_test( 'other plugins\' scripts are left alone', ! RW_Whitelabel::asset_is_hidden( 'https://example.com/wp-content/plugins/woocommerce/assets/js/x.js' ) && ! RW_Whitelabel::asset_is_hidden( 'https://example.com/wp-content/plugins/reactwoo-support-connector/x.js' ) );
$dl_wopts = $GLOBALS['rw_options'];
$GLOBALS['rw_options']['rw_connector_managed'] = '1';
$GLOBALS['dl_dequeued'] = array();
if ( ! function_exists( 'wp_dequeue_script' ) ) {
	function wp_dequeue_script( $h ) {
		$GLOBALS['dl_dequeued'][] = 'js:' . $h;
	}
}
if ( ! function_exists( 'wp_dequeue_style' ) ) {
	function wp_dequeue_style( $h ) {
		$GLOBALS['dl_dequeued'][] = 'css:' . $h;
	}
}
$dl_prev_scripts = isset( $GLOBALS['wp_scripts'] ) ? $GLOBALS['wp_scripts'] : null;
$dl_prev_styles  = isset( $GLOBALS['wp_styles'] ) ? $GLOBALS['wp_styles'] : null;
$GLOBALS['wp_scripts'] = (object) array( 'registered' => array( 'mwcr-uninstall' => (object) array( 'src' => 'https://example.com/wp-content/plugins/mainwp-child-reports/js/uninstall.js' ), 'jquery' => (object) array( 'src' => '/wp-includes/js/jquery/jquery.js' ) ) );
$GLOBALS['wp_styles']  = (object) array( 'registered' => array( 'mwc-admin' => (object) array( 'src' => 'https://example.com/wp-content/plugins/mainwp-child/css/admin.css' ) ) );
$dl_bypass_user = isset( $GLOBALS['rw_user_caps'] ) ? $GLOBALS['rw_user_caps'] : array();
$GLOBALS['rw_user_caps'] = array( 'manage_options' );
RW_Whitelabel::dequeue_hidden_assets();
rw_test( 'on a managed site the hidden plugins\' scripts and styles are dequeued, core ones kept', true === RW_Whitelabel::hiding() && array( 'js:mwcr-uninstall', 'css:mwc-admin' ) === $GLOBALS['dl_dequeued'] );
$GLOBALS['rw_user_caps'] = $dl_bypass_user;
$GLOBALS['wp_scripts']   = $dl_prev_scripts;
$GLOBALS['wp_styles']    = $dl_prev_styles;
$GLOBALS['rw_options']   = $dl_wopts;

// ---- Defect 10: with remote access off, a backup gets the remote-access refusal ----
$dl_copts = $GLOBALS['rw_options'];
$GLOBALS['rw_options'][ RW_Portal_Customer_Actions::backup_job_option( 71 ) ] = array( 'job_id' => 'rwsnap_20261206T172700Z_abcdef12', 'state' => 'running', 'started_at' => time() - 120, 'checked_at' => time() - 120, 'attempts' => 0, 'message' => '', 'then' => '' );
RW_Sites::$sites = array( (object) array( 'id' => 71, 'user_id' => 12, 'status' => 'connected', 'site_url' => 'https://example.com' ) );
$GLOBALS['rw_request_handler'] = static function () {
	return array( 'response' => array( 'code' => 403 ), 'headers' => array(), 'body' => wp_json_encode( array( 'code' => 'rw_connector_remote_disabled', 'message' => 'Remote access to this site has been turned off by the site owner.' ) ) );
};
$dl_poll = RW_Portal_Customer_Actions::poll_backup_job( 71 );
rw_test( 'checking a running snapshot returns the site\'s refusal', is_wp_error( $dl_poll ) && 'rw_connector_remote_disabled' === $dl_poll->get_error_code() );
$dl_ca = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-portal-customer-actions.php' );
$dl_h  = substr( $dl_ca, strpos( $dl_ca, "\$poll = self::poll_backup_job( (int) \$site->id );" ), 900 );
rw_test( 'the backup action reports that refusal before saying a snapshot is already running', false !== strpos( $dl_h, "'rw_connector_remote_disabled'" ) && strpos( $dl_h, 'self::friendly_error( $poll )' ) < strpos( $dl_h, 'A snapshot is already being saved' ) );
$GLOBALS['rw_options'][ RW_Portal_Customer_Actions::backup_job_option( 71 ) ] = array( 'job_id' => 'rwsnap_20261206T172700Z_abcdef12', 'state' => 'running', 'started_at' => time() - 7200 );
rw_test( 'a snapshot record stuck for over an hour no longer blocks a new backup', false === RW_Portal_Customer_Actions::backup_job_in_progress( 71 ) );
$GLOBALS['rw_options'][ RW_Portal_Customer_Actions::backup_job_option( 71 ) ] = array( 'job_id' => 'rwsnap_20261206T172700Z_abcdef12', 'state' => 'running', 'started_at' => time() - 60 );
rw_test( 'a snapshot started a minute ago still counts as running', true === RW_Portal_Customer_Actions::backup_job_in_progress( 71 ) );
unset( $GLOBALS['rw_request_handler'] );
RW_Sites::$sites       = $dl_sites_before;
$GLOBALS['rw_options'] = $dl_copts;
