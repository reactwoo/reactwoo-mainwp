<?php
/**
 * Run pending updates waits for a fresh on-site snapshot (rebuilt from PR #14).
 */

require_once __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-update-guard.php';

$ug_now = time();
$ug_ref = 'rwsnap_' . gmdate( 'Ymd\THis\Z', $ug_now - 60 ) . '_0a1b2c3d4e5f6789';

// ---- Hub guard ----
$ug_ok = RW_Maint_Update_Guard::decide( $ug_ref, gmdate( 'c', $ug_now - 60 ), $ug_now );
rw_test( 'a fresh snapshot lets updates start', is_array( $ug_ok ) && $ug_ref === $ug_ok['backup_ref'] && gmdate( 'Y-m-d H:i:s', $ug_now - 60 ) === $ug_ok['backup_at'] );
$ug_none = RW_Maint_Update_Guard::decide( '', '', $ug_now );
rw_test( 'no snapshot blocks updates with 409', is_wp_error( $ug_none ) && 'rw_update_unprotected' === $ug_none->get_error_code() && 409 === $ug_none->get_error_data()['status'] );
rw_test( 'a malformed reference blocks updates', is_wp_error( RW_Maint_Update_Guard::decide( 'rwsnap_../../etc', gmdate( 'c', $ug_now ), $ug_now ) ) );
rw_test( 'a snapshot older than 30 minutes blocks updates', is_wp_error( RW_Maint_Update_Guard::decide( $ug_ref, gmdate( 'c', $ug_now - 1801 ), $ug_now ) ) );
rw_test( 'a snapshot dated in the future blocks updates', is_wp_error( RW_Maint_Update_Guard::decide( $ug_ref, gmdate( 'c', $ug_now + 600 ), $ug_now ) ) );
$GLOBALS['rw_options']['rw_maint_snapshot_fresh_seconds'] = 3600;
rw_test( 'the freshness window can be widened by option', is_array( RW_Maint_Update_Guard::decide( $ug_ref, gmdate( 'c', $ug_now - 1801 ), $ug_now ) ) );
unset( $GLOBALS['rw_options']['rw_maint_snapshot_fresh_seconds'] );

$ug_exp = RW_Maint_Update_Guard::hub_update_exposure( 1, true, 1, '', '', $ug_now );
rw_test( 'hub auto-updates with only MainWP backup-before-upgrade are unprotected', true === $ug_exp['automatic'] && false === $ug_exp['protected'] && 'mainwp_backup_before_upgrade_only' === $ug_exp['reason'] );
$ug_exp = RW_Maint_Update_Guard::hub_update_exposure( 1, true, 0, $ug_ref, gmdate( 'c', $ug_now - 60 ), $ug_now );
rw_test( 'hub auto-updates with a fresh snapshot are protected', true === $ug_exp['protected'] );
$ug_exp = RW_Maint_Update_Guard::hub_update_exposure( 0, true, 0, '', '', $ug_now );
rw_test( 'sites without hub auto-updates are not flagged', false === $ug_exp['automatic'] );
$ug_exp = RW_Maint_Update_Guard::hub_update_exposure( 0, false, 0, '', '', $ug_now );
rw_test( 'an unreadable MainWP flag is treated as unprotected', true === $ug_exp['automatic'] && false === $ug_exp['protected'] );

// ---- Hub route ----
if ( ! class_exists( 'RW_Maint_Sites' ) ) {
	class RW_Maint_Sites {
		public static $site    = null;
		public static $updates = array();
		public static $shared  = false;
		public static $busy    = false;
		public static $locks   = 0;
		public static function entry_in_use_elsewhere( $mainwp_site_id, $row_id ) {
			unset( $mainwp_site_id, $row_id );
			return self::$shared;
		}
		public static function lock_website( $site_url, $wait = 10 ) {
			unset( $site_url, $wait );
			self::$locks += self::$busy ? 0 : 1;
			return ! self::$busy;
		}
		public static function unlock_website( $site_url ) {
			unset( $site_url );
			--self::$locks;
		}
		public static $refuse  = false;
		public static function get_by_portal_site_id( $id ) {
			return ( self::$site && (int) self::$site->portal_site_id === (int) $id ) ? self::$site : null;
		}
		public static function get_site( $id ) {
			return ( self::$site && (int) self::$site->id === (int) $id ) ? self::$site : null;
		}
		public static function update_site( $id, array $data ) {
			self::$updates[] = array( 'id' => (int) $id, 'data' => $data );
			if ( self::$refuse ) {
				return false;
			}
			foreach ( self::$site && (int) self::$site->id === (int) $id ? $data : array() as $k => $v ) {
				self::$site->$k = $v;
			}
			return true;
		}
	}
}
RW_Maint_Sites::$site    = (object) array( 'id' => 7, 'portal_site_id' => 70, 'subscription_id' => 3, 'user_id' => 4, 'status' => 'active', 'mainwp_site_id' => 0, 'site_url' => 'https://customer.example' );
RW_Maint_Sites::$updates = array();
RW_Maint_Audit::$events  = array();
$ug_before = count( (array) $GLOBALS['rw_requests'] );
$ug_block  = RW_Maint_Rest_Controller::run_updates( new WP_REST_Request( '{"portal_site_id":70}', array(), 'POST', '/reactwoo-maint/v1/run-updates' ) );
$ug_events = array_column( RW_Maint_Audit::$events, 'event' );
rw_test(
	'the hub refuses run-updates without a snapshot and never calls MainWP',
	is_wp_error( $ug_block ) && 'rw_update_unprotected' === $ug_block->get_error_code()
		&& in_array( 'update_blocked_unprotected', $ug_events, true )
		&& array() === RW_Maint_Sites::$updates
		&& count( (array) $GLOBALS['rw_requests'] ) === $ug_before
);
$ug_pass = RW_Maint_Rest_Controller::run_updates( new WP_REST_Request( wp_json_encode( array( 'portal_site_id' => 70, 'backup_ref' => $ug_ref, 'snapshot_at' => gmdate( 'c', $ug_now - 60 ) ) ), array(), 'POST', '/reactwoo-maint/v1/run-updates' ) );
rw_test(
	'with a fresh snapshot the hub records it and goes on to MainWP',
	! ( is_wp_error( $ug_pass ) && 'rw_update_unprotected' === $ug_pass->get_error_code() )
		&& 1 === count( RW_Maint_Sites::$updates )
		&& $ug_ref === RW_Maint_Sites::$updates[0]['data']['last_backup_ref']
);

// ---- Hub enrolment ----
if ( ! function_exists( 'rest_ensure_response' ) ) {
	function rest_ensure_response( $response ) {
		return $response;
	}
}
$ug_enrol = static function ( array $client, $user ) {
	$m = new ReflectionMethod( 'RW_Maint_Rest_Controller', 'enroll_site' );
	$m->setAccessible( true );
	RW_Maint_Sites::$updates = array();
	RW_Maint_Audit::$events  = array();
	$r = $m->invoke( null, new WP_REST_Request( wp_json_encode( array( 'portal_site_id' => 70, 'subscription_id' => 3, 'user_id' => $user, 'site_url' => 'https://customer.example', 'client' => $client ) ), array(), 'POST', '/reactwoo-maint/v1/enroll' ) );
	return array( $r, RW_Maint_Sites::$updates[0]['data'], array_column( RW_Maint_Audit::$events, 'event' ) );
};
$ug_was = clone RW_Maint_Sites::$site;
foreach ( array( 'client_name' => 'First', 'client_email' => 'first@customer.example', 'client_company' => 'First Ltd', 'client_locale' => 'en_GB', 'report_email' => 'reports@customer.example', 'report_enabled' => 1 ) as $ug_k => $ug_val ) {
	RW_Maint_Sites::$site->$ug_k = $ug_val;
}
$ug_same = $ug_enrol( array( 'client_name' => 'First Renamed' ), 4 );
rw_test( 'enrolling again for the same customer keeps details the request leaves out', 4 === $ug_same[1]['user_id'] && 'First Renamed' === $ug_same[1]['client_name'] && 'reports@customer.example' === $ug_same[1]['report_email'] && in_array( 'site_reenrolled', $ug_same[2], true ) );
RW_Maint_Sites::$refuse = true;
$ug_lost                = $ug_enrol( array( 'client_name' => 'Second' ), 9 );
RW_Maint_Sites::$refuse = false;
rw_test( 'an enrolment that was not saved is an error and is not recorded as done', is_wp_error( $ug_lost[0] ) && 503 === $ug_lost[0]->get_error_data()['status'] && array() === $ug_lost[2] && 4 === RW_Maint_Sites::$site->user_id );
RW_Maint_Sites::$refuse = true;
$ug_noop = $ug_enrol( array( 'client_name' => 'First Renamed' ), 4 );
rw_test( 'when there is nothing to change, that is a success', ! is_wp_error( $ug_noop[0] ) && in_array( 'site_reenrolled', $ug_noop[2], true ) );
$ug_bad = array();
foreach ( array( 'client_name' => 'Other', 'client_email' => 'other@customer.example', 'client_company' => 'Other Ltd', 'client_locale' => 'de_DE', 'report_email' => 'other@customer.example', 'report_enabled' => 0 ) as $ug_k => $ug_val ) {
	$ug_r = $ug_enrol( array( $ug_k => $ug_val ), 4 );
	if ( ! is_wp_error( $ug_r[0] ) || array() !== $ug_r[2] ) {
		$ug_bad[] = $ug_k;
	}
}
foreach ( array( 'status' => 'disconnected', 'mainwp_site_id' => 99 ) as $ug_k => $ug_val ) {
	$ug_had                        = RW_Maint_Sites::$site->$ug_k;
	RW_Maint_Sites::$site->$ug_k = $ug_val;
	$ug_r                          = $ug_enrol( array(), 4 );
	RW_Maint_Sites::$site->$ug_k = $ug_had;
	if ( ! is_wp_error( $ug_r[0] ) || array() !== $ug_r[2] ) {
		$ug_bad[] = $ug_k;
	}
}
RW_Maint_Sites::$refuse = false;
rw_test( 'a failed save for the same customer is an error too, whichever detail it left behind: ' . ( $ug_bad ? implode( ', ', $ug_bad ) : 'all 8' ), array() === $ug_bad );
$ug_long = $ug_enrol( array( 'client_name' => str_repeat( 'é', 200 ) ), 4 );
rw_test( 'a name longer than the column is shortened, not refused', ! is_wp_error( $ug_long[0] ) && str_repeat( 'é', 190 ) === RW_Maint_Sites::$site->client_name );
$ug_next = $ug_enrol( array( 'client_name' => 'Second' ), 9 );
rw_test( "enrolling for another customer records them and keeps none of the first one's details", 9 === $ug_next[1]['user_id'] && 'Second' === $ug_next[1]['client_name'] && array( '', '', '', '', 0 ) === array( $ug_next[1]['client_email'], $ug_next[1]['client_company'], $ug_next[1]['client_locale'], $ug_next[1]['report_email'], $ug_next[1]['report_enabled'] ) && ! is_wp_error( $ug_next[0] ) );
RW_Maint_Sites::$site = $ug_was;

// ---- Portal chain ----
$ug_site = (object) array( 'id' => 88, 'user_id' => 4, 'subscription_id' => 3, 'site_url' => 'https://customer.example', 'status' => 'active' );
RW_Sites::$sites[] = $ug_site;
$ug_job_ref = 'rwsnap_' . gmdate( 'Ymd\THis\Z', $ug_now ) . '_1234abcd5678ef90';
delete_option( RW_Portal_Customer_Actions::backup_job_option( 88 ) );
delete_option( RW_Portal_Customer_Actions::updates_job_option( 88 ) );

$ug_start = RW_Portal_Customer_Actions::start_protected_updates( 88, array( 'state' => 'queued', 'job_id' => $ug_job_ref ), $ug_now );
$ug_bjob  = get_option( RW_Portal_Customer_Actions::backup_job_option( 88 ) );
$ug_ujob  = get_option( RW_Portal_Customer_Actions::updates_job_option( 88 ) );
rw_test( 'run updates first starts a pre-update snapshot', ! empty( $ug_start['snapshotting'] ) && 'run_updates' === $ug_bjob['then'] && 'snapshotting' === $ug_ujob['state'] );
rw_test( 'while the snapshot runs, updates count as in progress', true === RW_Portal_Customer_Actions::updates_job_in_progress( 88 ) );
rw_test( 'the card says updates wait for the snapshot', 0 === strpos( RW_Portal_Customer_Actions::updates_status_text( 88 ), 'Saving a snapshot before updating' ) );
$ug_before = count( (array) $GLOBALS['rw_requests'] );
RW_Portal_Customer_Actions::poll_updates_job( 88 );
rw_test( 'the hub is not polled for updates before they start', count( (array) $GLOBALS['rw_requests'] ) === $ug_before );

$ug_before = count( (array) $GLOBALS['rw_requests'] );
RW_Portal_Customer_Actions::apply_backup_status( 88, array( 'state' => 'done', 'job_id' => $ug_job_ref, 'backup_ref' => $ug_job_ref, 'created_at' => gmdate( 'c', $ug_now + 90 ), 'purpose' => 'pre_update' ), $ug_now + 120 );
$ug_sent = array_slice( (array) $GLOBALS['rw_requests'], $ug_before );
$ug_hub  = end( $ug_sent );
$ug_body = is_array( $ug_hub ) ? json_decode( (string) $ug_hub['args']['body'], true ) : array();
rw_test(
	'when the snapshot is saved, updates are sent to the hub with its reference and time',
	1 === count( $ug_sent ) && false !== strpos( (string) $ug_hub['url'], 'run-updates' )
		&& $ug_job_ref === $ug_body['backup_ref'] && gmdate( 'c', $ug_now + 90 ) === $ug_body['snapshot_at'] && 88 === $ug_body['portal_site_id']
);
$ug_ujob = get_option( RW_Portal_Customer_Actions::updates_job_option( 88 ) );
rw_test( 'the updates job then waits for the hub to confirm', 'running' === $ug_ujob['state'] );
$ug_bjob = get_option( RW_Portal_Customer_Actions::backup_job_option( 88 ) );
rw_test( 'the follow-up runs only once', '' === $ug_bjob['then'] );
$ug_before = count( (array) $GLOBALS['rw_requests'] );
RW_Portal_Customer_Actions::apply_backup_status( 88, array( 'state' => 'done', 'job_id' => $ug_job_ref, 'backup_ref' => $ug_job_ref ), $ug_now + 180 );
rw_test( 'a repeated done answer does not send updates twice', count( (array) $GLOBALS['rw_requests'] ) === $ug_before );

// Failed snapshot: updates never start.
delete_option( RW_Portal_Customer_Actions::updates_job_option( 88 ) );
RW_Portal_Customer_Actions::start_protected_updates( 88, array( 'state' => 'running', 'job_id' => $ug_job_ref ), $ug_now );
$ug_before = count( (array) $GLOBALS['rw_requests'] );
RW_Portal_Customer_Actions::apply_backup_status( 88, array( 'state' => 'failed', 'job_id' => $ug_job_ref, 'message' => 'Disk full.' ), $ug_now + 60 );
$ug_ujob = get_option( RW_Portal_Customer_Actions::updates_job_option( 88 ) );
rw_test( 'a failed snapshot blocks updates and nothing is sent to the hub', 'blocked' === $ug_ujob['state'] && count( (array) $GLOBALS['rw_requests'] ) === $ug_before );
rw_test( 'the card explains that nothing was changed', false !== strpos( RW_Portal_Customer_Actions::updates_status_text( 88 ), 'Nothing on the website was changed' ) );
rw_test( 'a blocked job does not count as in progress', false === RW_Portal_Customer_Actions::updates_job_in_progress( 88 ) );

// Snapshot never confirmed: updates never start.
RW_Portal_Customer_Actions::start_protected_updates( 88, array( 'state' => 'queued', 'job_id' => $ug_job_ref ), $ug_now );
RW_Portal_Customer_Actions::apply_backup_status( 88, new WP_Error( 'rw_snapshot_job_unknown', 'gone' ), $ug_now + 60 );
$ug_ujob = get_option( RW_Portal_Customer_Actions::updates_job_option( 88 ) );
rw_test( 'an unconfirmed snapshot blocks updates', 'blocked' === $ug_ujob['state'] );

// A customer's own backup does not trigger updates.
delete_option( RW_Portal_Customer_Actions::updates_job_option( 88 ) );
RW_Portal_Customer_Actions::record_backup_start( 88, array( 'state' => 'queued', 'job_id' => $ug_job_ref ), $ug_now );
$ug_before = count( (array) $GLOBALS['rw_requests'] );
RW_Portal_Customer_Actions::apply_backup_status( 88, array( 'state' => 'done', 'job_id' => $ug_job_ref, 'backup_ref' => $ug_job_ref ), $ug_now + 60 );
rw_test( 'a customer backup on its own never starts updates', count( (array) $GLOBALS['rw_requests'] ) === $ug_before && false === get_option( RW_Portal_Customer_Actions::updates_job_option( 88 ) ) );

// A connector that saved the snapshot in the same request goes straight on.
$ug_before = count( (array) $GLOBALS['rw_requests'] );
$ug_sync   = RW_Portal_Customer_Actions::start_protected_updates( 88, array( 'backup_ref' => $ug_job_ref, 'created_at' => gmdate( 'c', $ug_now ) ), $ug_now );
rw_test( 'an immediate snapshot sends updates straight away', $ug_job_ref === $ug_sync['backup_ref'] && count( (array) $GLOBALS['rw_requests'] ) === $ug_before + 1 );

// The hub refusing (here: remote actions paused) blocks with the reason.
$GLOBALS['rw_options']['rw_portal_remote_actions_paused'] = 1;
$ug_paused = RW_Portal_Customer_Actions::dispatch_protected_updates( 88, array( 'backup_ref' => $ug_job_ref, 'created_at' => gmdate( 'c', $ug_now ) ), $ug_now );
unset( $GLOBALS['rw_options']['rw_portal_remote_actions_paused'] );
rw_test( 'a refused update request is blocked with the reason', ! empty( $ug_paused['blocked'] ) && false !== strpos( $ug_paused['message'], 'paused' ) );

// No site or no valid reference: never sent.
$ug_before = count( (array) $GLOBALS['rw_requests'] );
$ug_noref  = RW_Portal_Customer_Actions::dispatch_protected_updates( 88, array( 'backup_ref' => 'not-a-ref' ), $ug_now );
rw_test( 'an invalid snapshot reference is never sent to the hub', ! empty( $ug_noref['blocked'] ) && count( (array) $GLOBALS['rw_requests'] ) === $ug_before );

$ug_src = file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-portal-customer-actions.php' );
rw_test( 'run updates is no longer sent to the hub without a snapshot', false === strpos( $ug_src, "RW_Maint_Client::update_site_status( \$site, 'run-updates'" ) && false !== strpos( $ug_src, "'purpose' => 'run_updates' === \$action ? 'pre_update' : 'customer'" ) );

delete_option( RW_Portal_Customer_Actions::backup_job_option( 88 ) );
delete_option( RW_Portal_Customer_Actions::updates_job_option( 88 ) );
delete_option( 'rw_portal_backup_88' );
