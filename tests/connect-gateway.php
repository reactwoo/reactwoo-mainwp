<?php
/**
 * Connect gateway: job intake, checks, lifecycle and recovery (P1-09).
 */

require_once __DIR__ . '/../reactwoo-maint-bridge/includes/connect/class-rw-connect-job-store.php';
require_once __DIR__ . '/../reactwoo-maint-bridge/includes/connect/class-rw-connect-gateway.php';
require_once __DIR__ . '/../reactwoo-maint-bridge/includes/connect/class-rw-connect-rest.php';

class RW_Test_Connect_Store extends RW_Connect_Job_Store {
	public $jobs   = array();
	public $locked = array();
	public function insert( array $job ) {
		foreach ( $this->jobs as $row ) {
			if ( $row['idempotency_key'] === $job['idempotency_key'] || $row['job_id'] === $job['job_id'] ) {
				return false;
			}
		}
		$this->jobs[ $job['job_id'] ] = $job;
		return true;
	}
	public function find( $job_id ) {
		return isset( $this->jobs[ $job_id ] ) ? $this->jobs[ $job_id ] : null;
	}
	public function find_by_idempotency( $key ) {
		foreach ( $this->jobs as $row ) {
			if ( $row['idempotency_key'] === $key ) {
				return $row;
			}
		}
		return null;
	}
	public function transition( $job_id, array $from, $to, array $fields = array() ) {
		if ( ! isset( $this->jobs[ $job_id ] ) || ! in_array( $this->jobs[ $job_id ]['state'], $from, true ) ) {
			return false;
		}
		$this->jobs[ $job_id ]['state'] = $to;
		foreach ( $fields as $k => $v ) {
			$this->jobs[ $job_id ][ $k ] = $v;
		}
		return true;
	}
	public function due( $now, $limit = 10 ) {
		return array_values( array_filter( $this->jobs, static function ( $j ) use ( $now ) {
			return 'queued' === $j['state'] && $j['run_after'] <= $now;
		} ) );
	}
	public function stalled( $before ) {
		return array_values( array_filter( $this->jobs, static function ( $j ) use ( $before ) {
			return 'executing' === $j['state'] && isset( $j['started_at'] ) && $j['started_at'] < $before;
		} ) );
	}
	public function lock_site( $id ) {
		if ( ! empty( $this->locked[ $id ] ) ) {
			return false;
		}
		$this->locked[ $id ] = true;
		return true;
	}
	public function unlock_site( $id ) {
		unset( $this->locked[ $id ] );
	}
}

$cg_wpdb         = $GLOBALS['wpdb'];
$GLOBALS['wpdb'] = new RW_Test_Wpdb();
$GLOBALS['rw_wp_rand'] = 2;
$cg_store = new RW_Test_Connect_Store();
RW_Connect_Gateway::set_store( $cg_store );
RW_Connect_Gateway::reset_executors();

$GLOBALS['rw_options']['rw_maint_portal_url'] = 'https://reactwoo.com';
RW_Maint_Secret_Box::store( 'rw_maint_portal_secret', str_repeat( 'ab', 32 ) );
$cg_ent = static function ( $site, array $over = array() ) {
	$url  = 'https://reactwoo.com/index.php?rest_route=' . rawurlencode( '/reactwoo/v1/hub/sites/' . $site . '/entitlement' );
	$body = array_merge(
		array(
			'schema' => 'connect.entitlement/v1', 'tenant_id' => 12, 'site_id' => $site, 'subscription_id' => 900,
			'maintenance_plan' => 'standard', 'subscription_status' => 'active', 'site_state' => 'connected', 'site_url' => 'https://shop.example.com',
			'remote_actions_paused' => false, 'allowances' => array( 'support_minutes' => array( 'included' => 60, 'purchased' => 0 ) ),
			'capabilities' => array( 'diagnostics.read' => 'enabled', 'snapshot.create' => 'enabled', 'security.scan' => 'unsupported', 'key.rotate' => 'enabled' ),
			'plugin_entitlements' => array(), 'writes_allowed' => true, 'reasons' => array(), 'valid_until' => gmdate( 'c', time() + 3600 ),
		),
		$over
	);
	$GLOBALS['rw_http_get'][ $url ] = array( 'response' => array( 'code' => 200 ), 'headers' => array(), 'body' => wp_json_encode( $body ) );
	delete_option( 'rw_maint_entitlement_' . $site );
};
$cg_req = static function ( $cap, $key, array $extra = array() ) {
	return array_merge( array( 'portal_site_id' => 91, 'tenant_id' => 12, 'capability' => $cap, 'idempotency_key' => $key, 'args' => array( 'purpose' => 'test' ), 'actor' => 'customer:12' ), $extra );
};

// ---- Intake ----
foreach ( array(
	'missing site'      => array( 'portal_site_id' => 0 ),
	'unknown action'    => array( 'capability' => 'shell.exec' ),
	'short idempotency' => array( 'idempotency_key' => 'x' ),
) as $cg_label => $cg_bad ) {
	$cg_r = RW_Connect_Gateway::create( array_merge( $cg_req( 'snapshot.create', 'bad-request-1' ), $cg_bad ) );
	rw_test( "a request with a {$cg_label} is refused with 400", is_wp_error( $cg_r ) && 400 === $cg_r->get_error_data()['status'] );
}
delete_option( 'rw_maint_entitlement_91' );
unset( $GLOBALS['rw_http_get']['https://reactwoo.com/index.php?rest_route=' . rawurlencode( '/reactwoo/v1/hub/sites/91/entitlement' )] );
$cg_down = RW_Connect_Gateway::create( $cg_req( 'snapshot.create', 'portal-down-1' ) );
rw_test( 'without an entitlement the gateway refuses with 503 and stores nothing', is_wp_error( $cg_down ) && 'rw_connect_entitlement_unavailable' === $cg_down->get_error_code() && 503 === $cg_down->get_error_data()['status'] && array() === $cg_store->jobs );

$cg_ent( 91 );
RW_Maint_Audit::$events = array();
$cg_x = RW_Connect_Gateway::create( $cg_req( 'snapshot.create', 'cross-tenant-1', array( 'tenant_id' => 13 ) ) );
rw_test( 'another customer cannot create jobs on this site (403)', is_wp_error( $cg_x ) && 'rw_connect_tenant_mismatch' === $cg_x->get_error_code() && 403 === $cg_x->get_error_data()['status'] );
$cg_xa = isset( RW_Maint_Audit::$events[0] ) ? RW_Maint_Audit::$events[0] : array();
rw_test( 'the cross-customer refusal is in the hub audit log', isset( $cg_xa['event'] ) && 'connect_job_refused' === $cg_xa['event'] && 'rw_connect_tenant_mismatch' === $cg_xa['data']['error_code'] && 13 === $cg_xa['data']['user_id'] && 91 === $cg_xa['data']['portal_site_id'] );
$cg_u = RW_Connect_Gateway::create( $cg_req( 'security.scan', 'unsupported-1' ) );
rw_test( 'an action the site cannot do is refused with 409', is_wp_error( $cg_u ) && 'rw_connect_capability_unavailable' === $cg_u->get_error_code() );
$cg_ent( 91, array( 'writes_allowed' => false, 'reasons' => array( 'subscription_not_active' ) ) );
$cg_n = RW_Connect_Gateway::create( $cg_req( 'snapshot.create', 'not-entitled-1' ) );
rw_test( 'a write without entitlement is refused with 403 and the reason', is_wp_error( $cg_n ) && 'rw_connect_not_entitled' === $cg_n->get_error_code() && false !== strpos( $cg_n->get_error_message(), 'subscription_not_active' ) );
$cg_read = RW_Connect_Gateway::create( $cg_req( 'diagnostics.read', 'read-ok-0001' ) );
rw_test( 'a read is accepted even when writes are not allowed', is_array( $cg_read ) && 201 === $cg_read[0] );
$cg_ent( 91 );
$GLOBALS['rw_options']['rw_maint_remote_actions_paused'] = 1;
$cg_p = RW_Connect_Gateway::create( $cg_req( 'snapshot.create', 'paused-0001' ) );
unset( $GLOBALS['rw_options']['rw_maint_remote_actions_paused'] );
rw_test( 'while the hub is paused writes are refused with 503', is_wp_error( $cg_p ) && 'rw_remote_actions_paused' === $cg_p->get_error_code() );

$GLOBALS['rw_scheduled'] = array();
RW_Maint_Audit::$events  = array();
$cg_ok = RW_Connect_Gateway::create( $cg_req( 'snapshot.create', 'snapshot-0001' ) );
$cg_id = is_array( $cg_ok ) ? $cg_ok[1]['job_id'] : '';
rw_test( 'an allowed write is queued (201)', is_array( $cg_ok ) && 201 === $cg_ok[0] && 'queued' === $cg_ok[1]['state'] && 1 === preg_match( '/^[a-f0-9]{26}$/', $cg_id ) );
rw_contract_sample( 'connect-job.v1', 'queued', $cg_ok[1] );
$cg_sched = wp_json_encode( $GLOBALS['rw_scheduled'] );
rw_test( 'it is handed to the background runner and audited', false !== strpos( $cg_sched, 'rw_connect_run_job' ) && false !== strpos( $cg_sched, $cg_id ) && 'connect_job_queued' === RW_Maint_Audit::$events[0]['event'] );
rw_test( 'the public view hides the arguments and idempotency key', ! isset( $cg_ok[1]['args'] ) && ! isset( $cg_ok[1]['idempotency_key'] ) );
$cg_again = RW_Connect_Gateway::create( $cg_req( 'snapshot.create', 'snapshot-0001' ) );
rw_test( 'repeating the same request returns the same job (200)', is_array( $cg_again ) && 200 === $cg_again[0] && $cg_id === $cg_again[1]['job_id'] && 2 === count( $cg_store->jobs ) );
$cg_conf = RW_Connect_Gateway::create( $cg_req( 'snapshot.create', 'snapshot-0001', array( 'args' => array( 'purpose' => 'other' ) ) ) );
rw_test( 'reusing a key for a different request is refused (409)', is_wp_error( $cg_conf ) && 'rw_connect_idempotency_conflict' === $cg_conf->get_error_code() );
foreach ( array( 'entitlement-unavailable' => $cg_down, 'tenant-mismatch' => $cg_x, 'not-entitled' => $cg_n, 'idempotency-conflict' => $cg_conf ) as $cg_label => $cg_err ) {
	rw_contract_sample( 'connect-error.v1', $cg_label, array( 'code' => $cg_err->get_error_code(), 'message' => $cg_err->get_error_message(), 'data' => $cg_err->get_error_data() ) );
}

// ---- Running ----
rw_test( 'without an executor the job fails cleanly', 'failed' === RW_Connect_Gateway::run_job( $cg_id ) && 'rw_connect_no_executor' === $cg_store->jobs[ $cg_id ]['error_code'] && 1 === (int) $cg_store->jobs[ $cg_id ]['attempts'] );
rw_contract_sample( 'connect-job.v1', 'failed', RW_Connect_Gateway::public_job( $cg_store->jobs[ $cg_id ] ) );
rw_test( 'a finished job is never run twice', null === RW_Connect_Gateway::run_job( $cg_id ) );
rw_test( 'the site lock is released after a run', array() === $cg_store->locked );

$cg_calls = 0;
RW_Connect_Gateway::register_executor( 'snapshot.create', static function ( $job ) use ( &$cg_calls ) {
	++$cg_calls;
	return array( 'backup_ref' => 'rwsnap_x', 'site' => (int) $job['portal_site_id'] );
} );
$cg_j2 = RW_Connect_Gateway::create( $cg_req( 'snapshot.create', 'snapshot-0002' ) )[1]['job_id'];
rw_test( 'with an executor the job completes and keeps its result', 'completed' === RW_Connect_Gateway::run_job( $cg_j2 ) && 1 === $cg_calls && array( 'backup_ref' => 'rwsnap_x', 'site' => 91 ) === RW_Connect_Gateway::public_job( $cg_store->jobs[ $cg_j2 ] )['result'] );
rw_contract_sample( 'connect-job.v1', 'completed', RW_Connect_Gateway::public_job( $cg_store->jobs[ $cg_j2 ] ) );

$cg_j3 = RW_Connect_Gateway::create( $cg_req( 'snapshot.create', 'snapshot-0003' ) )[1]['job_id'];
$cg_ent( 91, array( 'writes_allowed' => false, 'reasons' => array( 'remote_actions_paused' ) ) );
rw_test( 'entitlement is checked again just before running', 'failed' === RW_Connect_Gateway::run_job( $cg_j3 ) && 'rw_connect_not_entitled' === $cg_store->jobs[ $cg_j3 ]['error_code'] && 1 === $cg_calls );
$cg_ent( 91 );

RW_Connect_Gateway::register_executor( 'key.rotate', static function () {
	return new WP_Error( 'rw_rotation_unconfirmed', 'lost', array( 'outcome' => 'unknown' ) );
} );
$cg_j4 = RW_Connect_Gateway::create( $cg_req( 'key.rotate', 'rotate-00004' ) )[1]['job_id'];
rw_test( 'a write that may have happened is marked unknown, not failed', 'unknown_outcome' === RW_Connect_Gateway::run_job( $cg_j4 ) );
RW_Connect_Gateway::register_executor( 'key.rotate', static function () {
	throw new RuntimeException( 'boom' );
} );
$cg_j5 = RW_Connect_Gateway::create( $cg_req( 'key.rotate', 'rotate-00005' ) )[1]['job_id'];
rw_test( 'an executor crash on a write is unknown and the lock is released', 'unknown_outcome' === RW_Connect_Gateway::run_job( $cg_j5 ) && array() === $cg_store->locked );
RW_Connect_Gateway::register_executor( 'diagnostics.read', static function () {
	throw new RuntimeException( 'boom' );
} );
$cg_j6 = RW_Connect_Gateway::create( $cg_req( 'diagnostics.read', 'read-crash-06' ) )[1]['job_id'];
rw_test( 'a crash on a read is a plain failure', 'failed' === RW_Connect_Gateway::run_job( $cg_j6 ) );

$cg_j7 = RW_Connect_Gateway::create( $cg_req( 'snapshot.create', 'snapshot-0007' ) )[1]['job_id'];
$cg_store->locked[91]    = true;
$GLOBALS['rw_scheduled'] = array();
rw_test( 'while another job runs on the site, the next waits', null === RW_Connect_Gateway::run_job( $cg_j7 ) && 'queued' === $cg_store->jobs[ $cg_j7 ]['state'] && $cg_store->jobs[ $cg_j7 ]['run_after'] > gmdate( 'Y-m-d H:i:s' ) && false !== strpos( wp_json_encode( $GLOBALS['rw_scheduled'] ), $cg_j7 ) );
unset( $cg_store->locked[91] );

// ---- Recovery ----
$cg_store->jobs[ $cg_j7 ]['run_after'] = gmdate( 'Y-m-d H:i:s', time() - 5 );
$cg_dead = RW_Connect_Gateway::create( $cg_req( 'snapshot.create', 'snapshot-dead' ) )[1]['job_id'];
$cg_store->jobs[ $cg_dead ]['state']      = 'executing';
$cg_store->jobs[ $cg_dead ]['started_at'] = gmdate( 'Y-m-d H:i:s', time() - 1000 );
$cg_sweep = RW_Connect_Gateway::sweep();
rw_test( 'the sweep runs queued jobs whose event was lost', 'completed' === $cg_store->jobs[ $cg_j7 ]['state'] && $cg_sweep['ran'] >= 1 );
rw_test( 'the sweep marks a job that died mid-run as unknown, never retried', 'unknown_outcome' === $cg_store->jobs[ $cg_dead ]['state'] && 'rw_connect_stalled' === $cg_store->jobs[ $cg_dead ]['error_code'] && 1 === $cg_sweep['stalled'] );

// ---- Status and cancel ----
$cg_j8 = RW_Connect_Gateway::create( $cg_req( 'snapshot.create', 'snapshot-0008' ) )[1]['job_id'];
$cg_other = RW_Connect_Gateway::get( $cg_j8, 13 );
rw_test( 'another customer cannot see the job (404)', is_wp_error( $cg_other ) && 404 === $cg_other->get_error_data()['status'] );
rw_test( 'the owner can see it', 'queued' === RW_Connect_Gateway::get( $cg_j8, 12 )[1]['state'] );
rw_test( 'another customer cannot cancel it', is_wp_error( RW_Connect_Gateway::cancel( $cg_j8, 13 ) ) );
rw_test( 'the owner can cancel a job that has not started', 'cancelled' === RW_Connect_Gateway::cancel( $cg_j8, 12 )[1]['state'] && null === RW_Connect_Gateway::run_job( $cg_j8 ) );
$cg_late = RW_Connect_Gateway::cancel( $cg_j2, 12 );
rw_test( 'a finished job cannot be cancelled (409)', is_wp_error( $cg_late ) && 409 === $cg_late->get_error_data()['status'] );

// ---- REST ----
$GLOBALS['rw_registered_routes'] = array();
RW_Connect_Rest::register_routes();
$cg_routes = $GLOBALS['rw_registered_routes'];
$cg_signed = true;
foreach ( array( 'reactwoo-connect/v1/jobs', 'reactwoo-connect/v1/jobs/(?P<job_id>[a-f0-9]{26})/status', 'reactwoo-connect/v1/jobs/(?P<job_id>[a-f0-9]{26})/cancel' ) as $cg_r ) {
	$cg_signed = $cg_signed && isset( $cg_routes[ $cg_r ] ) && 'POST' === $cg_routes[ $cg_r ]['methods'] && array( 'RW_Maint_Security', 'verify_signed_request' ) === $cg_routes[ $cg_r ]['permission_callback'];
}
rw_test( 'every gateway route is a portal-signed POST', $cg_signed && 3 === count( $cg_routes ) );
$cg_ts   = (string) time();
$cg_body = wp_json_encode( $cg_req( 'snapshot.create', 'rest-signed-01' ) );
$cg_sig  = hash_hmac( 'sha256', 'POST|/reactwoo-connect/v1/jobs|' . $cg_ts . '|cg-rest-1|' . hash( 'sha256', $cg_body ), str_repeat( 'ab', 32 ) );
$cg_rq   = new WP_REST_Request( $cg_body, array( 'x-rw-signature' => $cg_sig, 'x-rw-timestamp' => $cg_ts, 'x-rw-nonce' => 'cg-rest-1', 'x-rw-path' => '/reactwoo-connect/v1/jobs' ), 'POST', '/reactwoo-connect/v1/jobs' );
rw_test( 'the portal hub secret signs gateway requests', true === RW_Maint_Security::verify_signed_request( $cg_rq ) );
$cg_forged = new WP_REST_Request( $cg_body, array( 'x-rw-signature' => str_repeat( 'f', 64 ), 'x-rw-timestamp' => $cg_ts, 'x-rw-nonce' => 'cg-rest-2', 'x-rw-path' => '/reactwoo-connect/v1/jobs' ), 'POST', '/reactwoo-connect/v1/jobs' );
rw_test( 'an unsigned caller is refused', is_wp_error( RW_Maint_Security::verify_signed_request( $cg_forged ) ) );

RW_Connect_Gateway::reset_executors();
RW_Connect_Gateway::set_store( null );
unset( $GLOBALS['rw_options']['rw_maint_portal_url'], $GLOBALS['rw_wp_rand'] );
$GLOBALS['rw_options']['rw_maint_portal_secret'] = str_repeat( 'ab', 32 );
$GLOBALS['wpdb'] = $cg_wpdb;
