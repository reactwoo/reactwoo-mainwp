<?php
/**
 * Portal orchestration of native security assessments (design: react-cloud
 * docs/connect/security-assessment/ORCHESTRATION.md §3): policy, opt-in,
 * scheduling, runs with leases, retries by class, strict validation of the
 * connector's answer (MainWP #73 contract), history and permissions.
 *
 * The runner is exercised against SQLite (RW_SQLite_Wpdb from
 * tests/event-outbox.php) with the transport and entitlement injected.
 */

if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}
require_once __DIR__ . '/../reactwoo-support-portal/includes/class-rw-security-assessments.php';

$sa_now = 1800000000;
$sa_req = str_repeat( 'a', 32 );
$sa_ok  = static function ( $request_id, $observed, $scope = 'single_installation', array $states = array( 'pass', 'fail', 'unknown' ) ) {
	$ids    = array_keys( RW_Security_Assessment_Policy::CONTROLS );
	$checks = array();
	foreach ( $ids as $i => $id ) {
		$s = 'multisite_unverified' === $scope ? 'manual_required' : $states[ $i ];
		if ( 'manual_required' === $s ) {
			$checks[] = array( 'control_id' => $id, 'state' => $s, 'evidence_code' => 'multisite_scope_unverified', 'severity' => 'unrated' );
		} elseif ( 'pass' === $s || 'fail' === $s ) {
			$checks[] = array( 'control_id' => $id, 'state' => $s, 'evidence_code' => RW_Security_Assessment_Policy::CONTROLS[ $id ][ $s ], 'severity' => 'pass' === $s ? 'informational' : 'low' );
		} else {
			$checks[] = array( 'control_id' => $id, 'state' => 'unknown', 'evidence_code' => 'policy_unobserved', 'severity' => 'unrated' );
		}
	}
	return array(
		'schema'          => 'security.native-policy-result/v1',
		'source'          => 'wp_native_metadata',
		'source_revision' => 'native-policy.v1.1',
		'observed_at'     => gmdate( 'Y-m-d\TH:i:s\Z', $observed ),
		'scope'           => $scope,
		'request_id'      => $request_id,
		'checks'          => $checks,
	);
};

// ----- Policy ---------------------------------------------------------------
rw_test(
	'SA plan caps cadence: essential monthly, standard weekly, business daily, none off',
	'monthly' === RW_Security_Assessment_Policy::effective_cadence( 'daily', 'essential' ) && 'weekly' === RW_Security_Assessment_Policy::effective_cadence( 'daily', 'standard' )
	&& 'daily' === RW_Security_Assessment_Policy::effective_cadence( 'daily', 'business' ) && 'monthly' === RW_Security_Assessment_Policy::effective_cadence( 'monthly', 'business' )
	&& 'off' === RW_Security_Assessment_Policy::effective_cadence( 'weekly', 'none' ) && 'off' === RW_Security_Assessment_Policy::effective_cadence( 'hourly', 'business' )
);
$sa_ent = static function ( $plan = 'standard', $writes = true, array $reasons = array() ) {
	return array( 'schema' => 'connect.entitlement/v1', 'maintenance_plan' => $plan, 'writes_allowed' => $writes, 'reasons' => $reasons );
};
$sa_r1 = RW_Security_Assessment_Policy::runnable( $sa_ent(), array( 'enabled' => 1, 'connector_state' => 'available' ) );
$sa_r2 = RW_Security_Assessment_Policy::runnable( $sa_ent( 'essential', false, array( 'subscription_not_active' ) ), array( 'enabled' => 0, 'connector_state' => 'blocked' ), 'customer' );
$sa_r3 = RW_Security_Assessment_Policy::runnable( array(), array( 'enabled' => 1 ) );
rw_test( 'SA a site runs only when entitled, opted in and not blocked, with every reason given', true === $sa_r1['ok'] && false === $sa_r2['ok'] && array( 'subscription_not_active', 'plan_excludes_customer_runs', 'not_opted_in', 'connector_blocked' ) === $sa_r2['reasons'] && array( 'entitlement_unavailable' ) === $sa_r3['reasons'] );
$sa_r4 = RW_Security_Assessment_Policy::runnable( $sa_ent(), array( 'enabled' => 0, 'connector_state' => 'not_enabled' ), 'operator' );
rw_test( 'SA an operator may check a site that has not opted in; a connector that is off still blocks others', true === $sa_r4['ok'] && in_array( 'connector_not_enabled', RW_Security_Assessment_Policy::runnable( $sa_ent(), array( 'enabled' => 1, 'connector_state' => 'not_enabled' ) )['reasons'], true ) );
$sa_site  = array( 'user_id' => 61 );
$sa_owner = array( 'user_id' => 61 );
$sa_other = array( 'user_id' => 62 );
$sa_op    = array( 'user_id' => 1, 'operator' => true );
$sa_cli   = array( 'user_id' => 77, 'agency_client' => true );
rw_test(
	'SA permissions: owner and operator configure and run; another customer cannot; an agency client sees the summary only',
	RW_Security_Assessment_Policy::can( 'configure', $sa_owner, $sa_site ) && RW_Security_Assessment_Policy::can( 'run', $sa_op, $sa_site ) && ! RW_Security_Assessment_Policy::can( 'run', $sa_other, $sa_site )
	&& ! RW_Security_Assessment_Policy::can( 'view_summary', $sa_other, $sa_site ) && RW_Security_Assessment_Policy::can( 'view_summary', $sa_cli, $sa_site ) && ! RW_Security_Assessment_Policy::can( 'view_evidence', $sa_cli, $sa_site )
	&& RW_Security_Assessment_Policy::can( 'approve_quote', $sa_owner, $sa_site ) && ! RW_Security_Assessment_Policy::can( 'approve_quote', $sa_op, $sa_site ) && ! RW_Security_Assessment_Policy::can( 'delete_everything', $sa_op, $sa_site )
);
$sa_d1 = RW_Security_Assessment_Policy::next_due( 13, $sa_now, 'weekly' );
rw_test( 'SA next due is a cadence later plus a fixed per-site offset under six hours', $sa_d1 === RW_Security_Assessment_Policy::next_due( 13, $sa_now, 'weekly' ) && $sa_d1 >= $sa_now + 604800 && $sa_d1 < $sa_now + 604800 + 21600 && null === RW_Security_Assessment_Policy::next_due( 13, $sa_now, 'off' ) );
rw_test( 'SA customer checks are limited to one an hour and five a day', RW_Security_Assessment_Policy::customer_run_allowed( array( $sa_now - 3700 ), $sa_now ) && ! RW_Security_Assessment_Policy::customer_run_allowed( array( $sa_now - 60 ), $sa_now ) && ! RW_Security_Assessment_Policy::customer_run_allowed( array( $sa_now - 4000, $sa_now - 8000, $sa_now - 12000, $sa_now - 16000, $sa_now - 20000 ), $sa_now ) );
rw_test( 'SA the request body is the exact canonical form #73 accepts', '{"schema":"security.native-policy-request/v1","portal_site_id":13,"request_id":"' . $sa_req . '"}' === RW_Security_Assessment_Policy::request_body( 13, $sa_req ) );
rw_test(
	'SA connector failures are classed: transient, not enabled, scope, request, missing',
	'transient' === RW_Security_Assessment_Policy::classify( new WP_Error( 'rw_wp_request_failed', 'x', array( 'status' => 502 ) ) ) && 'transient' === RW_Security_Assessment_Policy::classify( new WP_Error( 'x', 'x', array( 'status' => 429 ) ) )
	&& 'not_enabled' === RW_Security_Assessment_Policy::classify( new WP_Error( 'rw_native_assessment_disabled', 'x', array( 'status' => 403 ) ) ) && 'scope' === RW_Security_Assessment_Policy::classify( new WP_Error( 'rw_native_assessment_scope', 'x', array( 'status' => 409 ) ) )
	&& 'scope' === RW_Security_Assessment_Policy::classify( new WP_Error( 'rw_connector_signature_invalid', 'x', array( 'status' => 401 ) ) ) && 'request' === RW_Security_Assessment_Policy::classify( new WP_Error( 'rw_native_assessment_request', 'x', array( 'status' => 400 ) ) )
	&& 'not_enabled' === RW_Security_Assessment_Policy::classify( new WP_Error( 'rest_no_route', 'x', array( 'status' => 404 ) ) )
	&& 'missing' === RW_Security_Assessment_Policy::classify( new WP_Error( 'rw_connector_route_missing', 'x', array( 'status' => 404 ) ) )
	&& 'missing' === RW_Security_Assessment_Policy::classify( new WP_Error( 'rw_connector_rejected', 'x', array( 'status' => 404 ) ) )
);
$sa_v  = static function ( $data, $req = null, $at = null, $recv = null ) use ( $sa_req, $sa_now ) {
	return RW_Security_Assessment_Policy::validate_result( $data, null === $req ? $sa_req : $req, null === $at ? $sa_now : $at, null === $recv ? $sa_now + 3 : $recv );
};
$sa_ok1 = $sa_v( $sa_ok( $sa_req, $sa_now + 1 ) );
// Contract sample to add once #73's security-native-policy-result.v1 schema is on main.
rw_test( 'SA a correct answer validates and is normalised (controls sorted, only known fields)', true === $sa_ok1['ok'] && 3 === count( $sa_ok1['result']['checks'] ) && 'wp.admin_https_policy' === $sa_ok1['result']['checks'][0]['control_id'] && true === $sa_v( $sa_ok( $sa_req, $sa_now, 'multisite_unverified' ) )['ok'] );
$sa_bad = array(
	'request_id'   => $sa_v( $sa_ok( str_repeat( 'b', 32 ), $sa_now ) ),
	'stale'        => $sa_v( $sa_ok( $sa_req, $sa_now - 60 ) ),
	'stale_future' => $sa_v( $sa_ok( $sa_req, $sa_now + 9 ) ),
	'stale_slow'   => $sa_v( $sa_ok( $sa_req, $sa_now + 1 ), null, null, $sa_now + 61 ),
	'stale_before' => $sa_v( $sa_ok( $sa_req, $sa_now + 1 ), null, null, $sa_now - 1 ),
	'shape'        => $sa_v( array_merge( $sa_ok( $sa_req, $sa_now ), array( 'inventory' => array() ) ) ),
	'revision'     => $sa_v( array_merge( $sa_ok( $sa_req, $sa_now ), array( 'source_revision' => 'native-policy.v2' ) ) ),
);
$sa_dup                        = $sa_ok( $sa_req, $sa_now );
$sa_dup['checks'][2]           = $sa_dup['checks'][0];
$sa_bad['control']             = $sa_v( $sa_dup );
$sa_mis                        = $sa_ok( $sa_req, $sa_now );
$sa_mis['checks'][0]['evidence_code'] = 'debug_display_enabled';
$sa_bad['evidence']            = $sa_v( $sa_mis );
$sa_man                        = $sa_ok( $sa_req, $sa_now );
$sa_man['checks'][2]           = array( 'control_id' => $sa_man['checks'][2]['control_id'], 'state' => 'manual_required', 'evidence_code' => 'multisite_scope_unverified', 'severity' => 'unrated' );
$sa_bad['evidence_manual']     = $sa_v( $sa_man );
$sa_sev                        = $sa_ok( $sa_req, $sa_now );
$sa_sev['checks'][1]['severity'] = 'critical';
$sa_bad['evidence_severity']   = $sa_v( $sa_sev );
$sa_all = true;
foreach ( $sa_bad as $sa_k => $sa_res ) {
	$sa_want = preg_replace( '/_(future|slow|before|manual|severity)$/', '', $sa_k );
	$sa_all  = $sa_all && false === $sa_res['ok'] && $sa_want === $sa_res['reason'] && null === $sa_res['result'];
}
rw_test( 'SA answers are refused for a wrong request id, staleness, extra fields, unknown revision, duplicate controls or inconsistent evidence', $sa_all );
rw_test( 'SA a severity can never be raised by the connector (fail is low; nothing is critical)', 'evidence' === $sa_bad['evidence_severity']['reason'] );
rw_test( 'SA agreed clock window: observed within request..answer +/- 5 s, collection at most 60 s', true === $sa_v( $sa_ok( $sa_req, $sa_now + 8 ) )['ok'] && true === $sa_v( $sa_ok( $sa_req, $sa_now - 5 ) )['ok'] && false === $sa_v( $sa_ok( $sa_req, $sa_now - 6 ) )['ok'] && true === $sa_v( $sa_ok( $sa_req, $sa_now + 30 ), null, null, $sa_now + 60 )['ok'] );

// Response signature (agreed fixture: domain-separated, versioned).
$sa_body  = '{"schema":"security.native-policy-result/v1"}';
$sa_input = RW_Security_Assessment_Policy::response_signing_input( $sa_req, 200, $sa_body );
$sa_sig   = hash_hmac( 'sha256', $sa_input, 'site-secret' );
rw_test( 'SA the response signing input is "reactwoo-native-policy-response/v1\\n{request_id}\\n{status}\\n{sha256(body)}"', "reactwoo-native-policy-response/v1\n" . $sa_req . "\n200\n" . hash( 'sha256', $sa_body ) === $sa_input );
rw_test(
	'SA the signature is checked over the exact bytes: missing, duplicate, malformed, wrong key, other status or changed bytes all fail',
	'' === RW_Security_Assessment_Policy::verify_response_signature( $sa_sig, 'site-secret', $sa_req, 200, $sa_body ) && '' === RW_Security_Assessment_Policy::verify_response_signature( array( $sa_sig ), 'site-secret', $sa_req, 200, $sa_body )
	&& 'signature_missing' === RW_Security_Assessment_Policy::verify_response_signature( null, 'site-secret', $sa_req, 200, $sa_body ) && 'signature_duplicate' === RW_Security_Assessment_Policy::verify_response_signature( array( $sa_sig, $sa_sig ), 'site-secret', $sa_req, 200, $sa_body )
	&& 'signature_malformed' === RW_Security_Assessment_Policy::verify_response_signature( strtoupper( $sa_sig ), 'site-secret', $sa_req, 200, $sa_body ) && 'signature_mismatch' === RW_Security_Assessment_Policy::verify_response_signature( $sa_sig, 'other-secret', $sa_req, 200, $sa_body )
	&& 'signature_mismatch' === RW_Security_Assessment_Policy::verify_response_signature( $sa_sig, 'site-secret', $sa_req, 201, $sa_body ) && 'signature_mismatch' === RW_Security_Assessment_Policy::verify_response_signature( $sa_sig, 'site-secret', $sa_req, 200, $sa_body . ' ' )
	&& 'signature_mismatch' === RW_Security_Assessment_Policy::verify_response_signature( $sa_sig, 'site-secret', str_repeat( 'b', 32 ), 200, $sa_body )
);

// Shared signing fixture (agreed with the API owner; the connector signer in #73 reads the same file).
$sa_fx = json_decode( (string) file_get_contents( __DIR__ . '/fixtures/native-policy-response-signature.v1.json' ), true );
rw_test(
	'SA the portal verifier accepts the shared fixture for status 200 and 201 and rejects a trailing newline or swapped status',
	is_array( $sa_fx ) && RW_Security_Assessment_Policy::SIGNATURE_DOMAIN === $sa_fx['domain'] && $sa_fx['body_sha256'] === hash( 'sha256', $sa_fx['body'] )
		&& '' === RW_Security_Assessment_Policy::verify_response_signature( $sa_fx['signatures']['200'], $sa_fx['key'], $sa_fx['request_id'], 200, $sa_fx['body'] )
		&& '' === RW_Security_Assessment_Policy::verify_response_signature( $sa_fx['signatures']['201'], $sa_fx['key'], $sa_fx['request_id'], 201, $sa_fx['body'] )
		&& 'signature_mismatch' === RW_Security_Assessment_Policy::verify_response_signature( $sa_fx['signatures']['200'], $sa_fx['key'], $sa_fx['request_id'], 200, $sa_fx['body'] . "\n" )
		&& 'signature_mismatch' === RW_Security_Assessment_Policy::verify_response_signature( $sa_fx['signatures']['201'], $sa_fx['key'], $sa_fx['request_id'], 200, $sa_fx['body'] )
);

// ----- Runner (SQLite) -------------------------------------------------------
$sa_file = sys_get_temp_dir() . '/rw-sa-' . bin2hex( random_bytes( 4 ) ) . '.sqlite';
$sa_db   = new RW_SQLite_Wpdb( $sa_file );
$sa_db->pdo->exec( "CREATE TABLE rw_security_sites ( managed_site_id INTEGER PRIMARY KEY, enabled INTEGER NOT NULL DEFAULT 0, consent_user_id INTEGER, consent_at DATETIME, cadence VARCHAR(16) NOT NULL DEFAULT 'off', next_due_at DATETIME, connector_state VARCHAR(16) NOT NULL DEFAULT 'unknown', last_run_id INTEGER, last_success_at DATETIME, consecutive_failures INTEGER NOT NULL DEFAULT 0, paused_reason VARCHAR(190) NOT NULL DEFAULT '', created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL )" );
$sa_db->pdo->exec( "CREATE TABLE rw_security_runs ( id INTEGER PRIMARY KEY AUTOINCREMENT, run_uid CHAR(32) NOT NULL UNIQUE, managed_site_id INTEGER NOT NULL, user_id INTEGER NOT NULL, subscription_id INTEGER NOT NULL, kind VARCHAR(32) NOT NULL, run_trigger VARCHAR(16) NOT NULL, slot VARCHAR(40) NOT NULL, status VARCHAR(16) NOT NULL DEFAULT 'queued', attempt INTEGER NOT NULL DEFAULT 0, next_attempt_at DATETIME NOT NULL, lease_token CHAR(32), lease_until DATETIME, request_id CHAR(32), started_at DATETIME, received_at DATETIME, finished_at DATETIME, observed_at DATETIME, result TEXT, response_sha256 CHAR(64), error_code VARCHAR(64) NOT NULL DEFAULT '', submission_state VARCHAR(16) NOT NULL DEFAULT 'none', created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, UNIQUE (managed_site_id, kind, slot) )" );
$sa_saved_wpdb    = isset( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb'] : null;
$sa_saved_filters = isset( $GLOBALS['rw_filters'] ) ? $GLOBALS['rw_filters'] : array();
$sa_saved_options = isset( $GLOBALS['rw_options'] ) ? $GLOBALS['rw_options'] : array();
$sa_saved_sites   = RW_Sites::$sites;
$GLOBALS['wpdb']  = $sa_db;
RW_Sites::$sites  = array(
	(object) array( 'id' => 13, 'user_id' => 61, 'subscription_id' => 9101, 'status' => 'connected', 'site_url' => 'https://a.example.com' ),
	(object) array( 'id' => 14, 'user_id' => 62, 'subscription_id' => 9102, 'status' => 'connected', 'site_url' => 'https://b.example.com' ),
);
$sa_plan = array( 13 => 'standard', 14 => 'essential' );
$GLOBALS['rw_filters']['rw_security_assessment_entitlement'] = static function ( $given, $site ) use ( &$sa_plan, $sa_ent ) {
	unset( $given );
	return $sa_ent( $sa_plan[ (int) $site->id ] );
};
$sa_calls = array();
$sa_reply = 'ok'; // ok, a WP_Error, 'wrong_id', 'unsigned' or 'tampered'.
$sa_delay = 0;
$GLOBALS['rw_filters']['rw_security_assessment_transport'] = static function () use ( &$sa_calls, &$sa_reply, $sa_ok, &$sa_clock, &$sa_delay ) {
	return static function ( $url, $body, $site_id, $secret ) use ( &$sa_calls, &$sa_reply, $sa_ok, &$sa_clock, &$sa_delay ) {
		$sa_calls[] = array( 'url' => $url, 'body' => $body, 'site' => $site_id, 'secret' => $secret );
		$sa_clock  += $sa_delay; // How long the site took to answer.
		if ( $sa_reply instanceof WP_Error ) {
			return $sa_reply;
		}
		$req  = json_decode( $body, true );
		$raw  = (string) json_encode( $sa_ok( 'wrong_id' === $sa_reply ? str_repeat( 'f', 32 ) : $req['request_id'], $sa_clock + 1 ), JSON_UNESCAPED_SLASHES );
		$sign = hash_hmac( 'sha256', RW_Security_Assessment_Policy::response_signing_input( $req['request_id'], 200, $raw ), $secret );
		return array(
			'status'    => 200,
			'body'      => 'tampered' === $sa_reply ? str_replace( '"pass"', '"fail"', $raw ) : $raw,
			'signature' => 'unsigned' === $sa_reply ? null : $sign,
		);
	};
};
$sa_clock = $sa_now;
$GLOBALS['rw_filters']['rw_security_assessment_now'] = static function () use ( &$sa_clock ) {
	return $sa_clock + 2;
};
$sa_q     = static function ( $sql ) use ( $sa_db ) {
	return $sa_db->get_var( $sql );
};
$sa_run_status = static function () use ( $sa_db ) {
	return $sa_db->get_results( 'SELECT id, run_trigger, status, attempt, error_code, request_id FROM rw_security_runs ORDER BY id', 'ARRAY_A' );
};
$sa_reset = static function () use ( $sa_db, &$sa_calls, &$sa_reply, &$sa_clock, &$sa_delay, $sa_now ) {
	$sa_delay = 0;
	$sa_db->pdo->exec( 'DELETE FROM rw_security_runs' );
	$sa_db->pdo->exec( 'DELETE FROM rw_security_sites' );
	$sa_calls = array();
	$sa_reply = 'ok';
	$sa_clock = $sa_now;
	RW_Audit::$events = array();
	update_option( RW_Security_Assessments::FLAG, '1' );
};

// Opt-in and permissions.
$sa_reset();
$sa_forbid = RW_Security_Assessments::configure( 13, true, 'daily', $sa_other, $sa_now );
$sa_cfg    = RW_Security_Assessments::configure( 13, true, 'daily', $sa_owner, $sa_now );
rw_test( 'SA another customer cannot opt a site in; the owner can, capped to the plan, with consent recorded and audited', is_wp_error( $sa_forbid ) && 403 === $sa_forbid->get_error_data()['status'] && 'weekly' === $sa_cfg['cadence'] && 1 === (int) $sa_cfg['enabled'] && 61 === (int) $sa_cfg['consent_user_id'] && gmdate( 'Y-m-d H:i:s', $sa_now ) === $sa_cfg['next_due_at'] && 'security_checks_configured' === RW_Audit::$events[0]['event'] );

update_option( RW_Security_Assessments::FLAG, '0' );
rw_test( 'SA nothing runs while the feature is off', array( 'queued' => 0, 'ran' => 0 ) === RW_Security_Assessments::tick( $sa_now ) && array() === $sa_calls );
update_option( RW_Security_Assessments::FLAG, '1' );

// A scheduled run.
$sa_t = RW_Security_Assessments::tick( $sa_now );
$sa_r = $sa_run_status();
$sa_s = RW_Security_Assessments::settings( 13 );
rw_test( 'SA a due site is queued and run once: canonical signed body, the site\'s key, a fresh request id', array( 'queued' => 1, 'ran' => 1 ) === $sa_t && 1 === count( $sa_calls ) && 'https://a.example.com' === $sa_calls[0]['url'] && 'site-secret' === $sa_calls[0]['secret'] && RW_Security_Assessment_Policy::request_body( 13, $sa_r[0]['request_id'] ) === $sa_calls[0]['body'] && 1 === preg_match( '/^[a-f0-9]{32}$/', $sa_r[0]['request_id'] ) );
rw_test( 'SA success stores the validated result and the digest of the signed bytes, resets failures and sets the next due time', 'succeeded' === $sa_r[0]['status'] && 1 === preg_match( '/^[a-f0-9]{64}$/', (string) $sa_q( 'SELECT response_sha256 FROM rw_security_runs' ) ) && 'available' === $sa_s['connector_state'] && gmdate( 'Y-m-d H:i:s', RW_Security_Assessment_Policy::next_due( 13, $sa_now, 'weekly' ) ) === $sa_s['next_due_at'] && 0 === (int) $sa_s['consecutive_failures'] );
$sa_h  = RW_Security_Assessments::history( 13, 5 );
$sa_he = RW_Security_Assessments::history( 13, 5, true );
rw_test( 'SA history gives a plain summary; evidence only when asked', 1 === count( $sa_h ) && array( 'pass' => 1, 'fail' => 1, 'not_assessed' => 1 ) === $sa_h[0]['summary'] && ! isset( $sa_h[0]['checks'] ) && 3 === count( $sa_he[0]['checks'] ) && 'single_installation' === $sa_he[0]['scope'] && 'schedule' === $sa_h[0]['trigger'] );
$sa_db->pdo->exec( "UPDATE rw_security_sites SET next_due_at = '" . gmdate( 'Y-m-d H:i:s', $sa_now ) . "'" );
$sa_t2 = RW_Security_Assessments::tick( $sa_now + 60 );
rw_test( 'SA a second tick the same day cannot queue a duplicate scheduled run', 0 === $sa_t2['queued'] && 1 === count( $sa_calls ) && 1 === (int) $sa_q( 'SELECT COUNT(*) FROM rw_security_runs' ) );
rw_test( 'SA nothing is sent to Security Core or Flow yet', 'none' === $sa_q( 'SELECT submission_state FROM rw_security_runs' ) );

// Actual collection times (ChatGPT 26 Dec): a slow site and a stale tick.
$sa_reset();
RW_Security_Assessments::configure( 13, true, 'weekly', $sa_owner, $sa_now );
$sa_delay = 45;
$sa_clock = $sa_now + 30; // The request is signed 30 s after the tick began (a long tick).
RW_Security_Assessments::tick( $sa_now );
$sa_t = $sa_db->get_results( 'SELECT status, started_at, received_at, finished_at FROM rw_security_runs', 'ARRAY_A' )[0];
rw_test(
	'SA a slow answer and a stale tick: requested and received are the real times, and the run finishes when the answer arrived',
	'succeeded' === $sa_t['status'] && strtotime( $sa_t['started_at'] . ' UTC' ) >= $sa_now + 30 && 45 === strtotime( $sa_t['received_at'] . ' UTC' ) - strtotime( $sa_t['started_at'] . ' UTC' ) && $sa_t['received_at'] === $sa_t['finished_at']
);
rw_test( 'SA last success is the received time, not the tick time', $sa_t['received_at'] === RW_Security_Assessments::settings( 13 )['last_success_at'] );
foreach ( array( 60 => 'succeeded', 61 => 'failed' ) as $sa_d => $sa_want ) {
	$sa_reset();
	RW_Security_Assessments::configure( 13, true, 'weekly', $sa_owner, $sa_now );
	$sa_delay = $sa_d;
	RW_Security_Assessments::tick( $sa_now );
	$sa_t = $sa_db->get_results( 'SELECT status, error_code, started_at, received_at FROM rw_security_runs', 'ARRAY_A' )[0];
	rw_test( "SA a {$sa_d} s collection is {$sa_want} (limit 60 s), with both times stored", $sa_want === $sa_t['status'] && strtotime( $sa_t['received_at'] . ' UTC' ) - strtotime( $sa_t['started_at'] . ' UTC' ) === $sa_d && ( 'succeeded' === $sa_want || 0 === strpos( $sa_t['error_code'], 'invalid_response:' ) ) );
}
// N73-1: the real transport, plain permalinks behind a front controller: the
// first address (?rest_route=) gets WordPress's JSON rest_no_route 404, and
// /wp-json/ falls through to the home page with HTTP 200.
$sa_n73_calls                  = array();
$GLOBALS['rw_request_handler'] = static function ( $url ) use ( &$sa_n73_calls ) {
	$sa_n73_calls[] = $url;
	if ( false !== strpos( $url, 'rest_route=' ) ) {
		return array( 'response' => array( 'code' => 404 ), 'body' => '{"code":"rest_no_route","message":"No route was found matching the URL and request method.","data":{"status":404}}' );
	}
	return array( 'response' => array( 'code' => 200 ), 'body' => '<!doctype html><html><body>Home</body></html>' );
};
$sa_n73 = RW_Security_Assessments::transport( 'https://plain.example.com', '{}', 13, str_repeat( 'k', 64 ) );
rw_test( 'SA N73-1 a JSON rest_no_route 404 from the first address is final (no fall-through to the home page)', is_wp_error( $sa_n73 ) && 'rest_no_route' === $sa_n73->get_error_code() && 1 === count( $sa_n73_calls ) && 'not_enabled' === RW_Security_Assessment_Policy::classify( $sa_n73 ) );
$sa_n73_calls                  = array();
$GLOBALS['rw_request_handler'] = static function ( $url ) use ( &$sa_n73_calls ) {
	$sa_n73_calls[] = $url;
	if ( false !== strpos( $url, 'rest_route=' ) ) {
		return array( 'response' => array( 'code' => 404 ), 'body' => '<html>Not Found</html>' ); // A server 404, not WordPress.
	}
	return array( 'response' => array( 'code' => 200 ), 'body' => '{"ok":true}', 'headers' => array( RW_Security_Assessment_Policy::SIGNATURE_HEADER => 'sig' ) );
};
$sa_n73b = RW_Security_Assessments::transport( 'https://pretty.example.com', '{}', 13, str_repeat( 'k', 64 ) );
rw_test( 'SA N73-1 any other 404 still tries the next address', is_array( $sa_n73b ) && 200 === $sa_n73b['status'] && 2 === count( $sa_n73_calls ) );
unset( $GLOBALS['rw_request_handler'] );

$sa_reset();
RW_Security_Assessments::configure( 13, true, 'weekly', $sa_owner, $sa_now );
$sa_reply = new WP_Error( 'rest_no_route', 'No route was found matching the URL and request method.', array( 'status' => 404 ) );
RW_Security_Assessments::tick( $sa_now );
rw_test( 'SA a site whose WordPress has no assessment route is "not enabled" (blocked, not retried)', 'blocked' === $sa_run_status()[0]['status'] && 'connector_not_enabled' === $sa_run_status()[0]['error_code'] && 'not_enabled' === RW_Security_Assessments::settings( 13 )['connector_state'] && 1 === count( $sa_calls ) );

// Transient failures retry with backoff, then fail.
$sa_reset();
RW_Security_Assessments::configure( 13, true, 'weekly', $sa_owner, $sa_now );
$sa_reply = new WP_Error( 'rw_wp_request_failed', 'down', array( 'status' => 502 ) );
RW_Security_Assessments::tick( $sa_now );
$sa_r = $sa_run_status();
rw_test( 'SA an unreachable site is retried after 5 minutes', 'queued' === $sa_r[0]['status'] && 1 === (int) $sa_r[0]['attempt'] && 0 === strpos( $sa_r[0]['error_code'], 'transient:' ) && gmdate( 'Y-m-d H:i:s', $sa_now + 300 ) === $sa_q( 'SELECT next_attempt_at FROM rw_security_runs' ) );
RW_Security_Assessments::tick( $sa_now + 299 );
rw_test( 'SA not before the backoff', 1 === count( $sa_calls ) );
RW_Security_Assessments::tick( $sa_now + 300 );
RW_Security_Assessments::tick( $sa_now + 300 + 1800 );
$sa_r = $sa_run_status();
$sa_s = RW_Security_Assessments::settings( 13 );
rw_test( 'SA after three attempts the run fails and the site waits a day', 3 === count( $sa_calls ) && 'failed' === $sa_r[0]['status'] && 3 === (int) $sa_r[0]['attempt'] && 1 === (int) $sa_s['consecutive_failures'] && gmdate( 'Y-m-d H:i:s', $sa_now + 2100 + 86400 ) === $sa_s['next_due_at'] );
$sa_ids = array();
foreach ( $sa_calls as $sa_c ) {
	$sa_ids[] = json_decode( $sa_c['body'], true )['request_id'];
}
rw_test( 'SA every attempt signs a new request id (single use)', 3 === count( array_unique( $sa_ids ) ) );

// Not enabled on the site.
$sa_reset();
RW_Security_Assessments::configure( 13, true, 'weekly', $sa_owner, $sa_now );
$sa_reply = new WP_Error( 'rw_native_assessment_disabled', 'off', array( 'status' => 403 ) );
RW_Security_Assessments::tick( $sa_now );
$sa_s = RW_Security_Assessments::settings( 13 );
rw_test( 'SA a site that has not turned the check on is blocked, not retried', 'blocked' === $sa_run_status()[0]['status'] && 'not_enabled' === $sa_s['connector_state'] && 1 === count( $sa_calls ) );
$sa_db->pdo->exec( "UPDATE rw_security_sites SET next_due_at = '" . gmdate( 'Y-m-d H:i:s', $sa_now + 86400 ) . "'" );
RW_Security_Assessments::tick( $sa_now + 86400 );
rw_test( 'SA the next scheduled time it is skipped with the reason shown', 1 === count( $sa_calls ) && false !== strpos( RW_Security_Assessments::settings( 13 )['paused_reason'], 'connector_not_enabled' ) );

// Scope failures block the site.
$sa_reset();
RW_Security_Assessments::configure( 13, true, 'weekly', $sa_owner, $sa_now );
$sa_reply = new WP_Error( 'rw_native_assessment_scope', 'scope', array( 'status' => 409 ) );
RW_Security_Assessments::tick( $sa_now );
$sa_cust = RW_Security_Assessments::request_run( 13, $sa_owner, $sa_now + 7200 );
rw_test( 'SA a scope failure (e.g. a copied site) blocks the site, is audited, and refuses further runs', 'blocked' === $sa_run_status()[0]['status'] && 'blocked' === RW_Security_Assessments::settings( 13 )['connector_state'] && 'security_check_blocked' === RW_Audit::$events[ count( RW_Audit::$events ) - 1 ]['event'] && is_wp_error( $sa_cust ) && in_array( 'connector_blocked', $sa_cust->get_error_data()['reasons'], true ) );

// An invalid answer is never stored.
$sa_reset();
RW_Security_Assessments::configure( 13, true, 'weekly', $sa_owner, $sa_now );
$sa_reply = 'wrong_id';
RW_Security_Assessments::tick( $sa_now );
$sa_reply = 'unsigned';
$sa_db->pdo->exec( "UPDATE rw_security_sites SET next_due_at = '" . gmdate( 'Y-m-d H:i:s', $sa_now ) . "'" );
RW_Security_Assessments::request_run( 13, $sa_op, $sa_now );
RW_Security_Assessments::tick( $sa_now );
$sa_reply = 'tampered';
RW_Security_Assessments::request_run( 13, $sa_op, $sa_now );
RW_Security_Assessments::tick( $sa_now );
$sa_rr = $sa_run_status();
rw_test( 'SA an unsigned answer, or one changed after signing, fails before it is read', 'invalid_response:signature_missing' === $sa_rr[1]['error_code'] && 'invalid_response:signature_mismatch' === $sa_rr[2]['error_code'] && 0 === (int) $sa_q( 'SELECT COUNT(*) FROM rw_security_runs WHERE result IS NOT NULL' ) );
rw_test( 'SA an answer for another request id fails the run and stores nothing', 'failed' === $sa_run_status()[0]['status'] && 'invalid_response:request_id' === $sa_run_status()[0]['error_code'] && null === $sa_q( 'SELECT result FROM rw_security_runs' ) && 'security_check_invalid_response' === RW_Audit::$events[ count( RW_Audit::$events ) - 1 ]['event'] );

// Ownership changes between queueing and running.
$sa_reset();
RW_Security_Assessments::configure( 13, true, 'weekly', $sa_owner, $sa_now );
RW_Security_Assessments::queue_due( $sa_now );
RW_Sites::$sites[0]->user_id = 99;
RW_Security_Assessments::tick( $sa_now );
RW_Sites::$sites[0]->user_id = 61;
rw_test( 'SA a site that changed owner after queueing is cancelled, not checked', 'cancelled' === $sa_run_status()[0]['status'] && 'ownership_changed' === $sa_run_status()[0]['error_code'] && array() === $sa_calls );

// Customer and operator runs.
$sa_reset();
RW_Security_Assessments::configure( 13, true, 'off', $sa_owner, $sa_now );
RW_Security_Assessments::configure( 13, true, 'weekly', $sa_owner, $sa_now );
$sa_c1 = RW_Security_Assessments::request_run( 13, $sa_owner, $sa_now );
$sa_c2 = RW_Security_Assessments::request_run( 13, $sa_owner, $sa_now + 60 );
$sa_c3 = RW_Security_Assessments::request_run( 13, $sa_other, $sa_now + 60 );
$sa_o1 = RW_Security_Assessments::request_run( 13, $sa_op, $sa_now + 60 );
RW_Security_Assessments::configure( 14, true, 'weekly', array( 'user_id' => 62 ), $sa_now );
$sa_e1 = RW_Security_Assessments::request_run( 14, array( 'user_id' => 62 ), $sa_now );
rw_test( 'SA a standard-plan owner may run a check once an hour; operators are not limited; others are refused', is_int( $sa_c1 ) && is_wp_error( $sa_c2 ) && 429 === $sa_c2->get_error_data()['status'] && is_wp_error( $sa_c3 ) && 403 === $sa_c3->get_error_data()['status'] && is_int( $sa_o1 ) );
rw_test( 'SA an essential-plan customer cannot run checks on demand', is_wp_error( $sa_e1 ) && in_array( 'plan_excludes_customer_runs', $sa_e1->get_error_data()['reasons'], true ) );

// Two ticks cannot claim the same run.
$sa_first  = RW_Security_Assessments::claim( 5, $sa_now + 120 );
$sa_second = RW_Security_Assessments::claim( 5, $sa_now + 120 );
rw_test( 'SA a claimed run cannot be claimed again while leased', count( $sa_first ) >= 2 && array() === $sa_second );
$sa_db->pdo->exec( "UPDATE rw_security_runs SET lease_until = '2000-01-01 00:00:00'" );
rw_test( 'SA an expired lease frees nothing that is not queued (a running run is not re-run)', array() === RW_Security_Assessments::claim( 5, $sa_now + 120 ) );

// QA M1: a run whose worker died is taken back, not left 'running' forever.
$sa_reset();
RW_Security_Assessments::configure( 13, true, 'weekly', $sa_owner, $sa_now );
RW_Security_Assessments::queue_due( $sa_now );
$sa_dead = RW_Security_Assessments::claim( 5, $sa_now ); // The worker dies here, before execute().
rw_test( 'SA M1 claiming a run counts the attempt in the same update as the lease', 1 === count( $sa_dead ) && 'running' === $sa_dead[0]['status'] && 1 === (int) $sa_dead[0]['attempt'] );
$sa_t = RW_Security_Assessments::tick( $sa_now + 60 );
rw_test( 'SA M1 a run inside its lease is left alone', 'running' === $sa_run_status()[0]['status'] && 0 === $sa_t['ran'] && array() === $sa_calls );
$sa_t = RW_Security_Assessments::tick( $sa_now + RW_Security_Assessments::LEASE_FOR + 1 );
$sa_r = $sa_run_status();
rw_test(
	'SA M1 after the lease expires the run is queued again with the usual back-off, the lost attempt counted and audited',
	'queued' === $sa_r[0]['status'] && 1 === (int) $sa_r[0]['attempt'] && 'lease_expired' === $sa_r[0]['error_code'] && 0 === $sa_t['ran'] && array() === $sa_calls
		&& gmdate( 'Y-m-d H:i:s', $sa_now + RW_Security_Assessments::LEASE_FOR + 1 + 300 ) === $sa_q( 'SELECT next_attempt_at FROM rw_security_runs' )
		&& null === $sa_q( 'SELECT lease_token FROM rw_security_runs' )
		&& 'security_check_lease_expired' === RW_Audit::$events[ count( RW_Audit::$events ) - 1 ]['event']
);
$sa_old = $sa_dead[0];
$sa_upd = new ReflectionMethod( 'RW_Security_Assessments', 'update_run' );
$sa_upd->setAccessible( true );
$sa_upd->invoke( null, $sa_old, array( 'status' => 'succeeded', 'error_code' => 'late' ) );
rw_test( 'SA M1 a late write from the dead worker is ignored (its lease token no longer matches)', 'queued' === $sa_run_status()[0]['status'] && 'lease_expired' === $sa_run_status()[0]['error_code'] );
// QA N1: the dead worker's late outcome must not move the site's schedule either.
$sa_set_before = RW_Security_Assessments::settings( 13 );
$sa_fin        = new ReflectionMethod( 'RW_Security_Assessments', 'finish' );
$sa_fin->setAccessible( true );
$sa_late = $sa_fin->invoke( null, $sa_old, 'failed', 'late_failure', $sa_now + RW_Security_Assessments::LEASE_FOR + 2 );
$sa_set_after = RW_Security_Assessments::settings( 13 );
$sa_rty       = new ReflectionMethod( 'RW_Security_Assessments', 'retry' );
$sa_rty->setAccessible( true );
$sa_late2  = $sa_rty->invoke( null, $sa_old, 'late_transient', $sa_now + RW_Security_Assessments::LEASE_FOR + 2 );
$sa_late3  = RW_Security_Assessments::execute( $sa_old, $sa_now + RW_Security_Assessments::LEASE_FOR + 2 );
rw_test(
	'SA N1 a late finish, retry or execute by the dead worker changes nothing: no failure counted, schedule kept, site not contacted',
	'lease_lost' === $sa_late && 'lease_lost' === $sa_late2 && 'lease_lost' === $sa_late3 && array() === $sa_calls
		&& (int) $sa_set_before['consecutive_failures'] === (int) $sa_set_after['consecutive_failures'] && $sa_set_before['next_due_at'] === $sa_set_after['next_due_at'] && $sa_set_before['paused_reason'] === $sa_set_after['paused_reason']
		&& 'queued' === $sa_run_status()[0]['status'] && 'lease_expired' === $sa_run_status()[0]['error_code'] && null === $sa_run_status()[0]['request_id']
);
$sa_clock = $sa_now + RW_Security_Assessments::LEASE_FOR + 302;
$sa_t     = RW_Security_Assessments::tick( $sa_now + RW_Security_Assessments::LEASE_FOR + 302 );
$sa_r     = $sa_run_status();
rw_test( 'SA M1 the recovered run then runs normally as attempt 2', 1 === $sa_t['ran'] && 1 === count( $sa_calls ) && 'succeeded' === $sa_r[0]['status'] && 2 === (int) $sa_r[0]['attempt'] );

$sa_reset();
RW_Security_Assessments::configure( 13, true, 'weekly', $sa_owner, $sa_now );
RW_Security_Assessments::queue_due( $sa_now );
$sa_db->pdo->exec( "UPDATE rw_security_runs SET attempt = 2 WHERE status = 'queued'" );
RW_Security_Assessments::claim( 5, $sa_now );
RW_Security_Assessments::tick( $sa_now + RW_Security_Assessments::LEASE_FOR + 1 );
$sa_r = $sa_run_status();
$sa_s = RW_Security_Assessments::settings( 13 );
rw_test( 'SA M1 a dead worker on the last attempt fails the run as lease_expired and counts a failed scheduled run', 'failed' === $sa_r[0]['status'] && 3 === (int) $sa_r[0]['attempt'] && 'lease_expired' === $sa_r[0]['error_code'] && 1 === (int) $sa_s['consecutive_failures'] && array() === $sa_calls );
$sa_c1 = RW_Security_Assessments::request_run( 13, $sa_op, $sa_now + 400 );
rw_test( 'SA M1 once recovered, a new check can be started again', is_int( $sa_c1 ) );

$sa_reset();
RW_Security_Assessments::configure( 13, true, 'weekly', $sa_owner, $sa_now );
RW_Security_Assessments::queue_due( $sa_now );
$sa_db->pdo->exec( "UPDATE rw_security_runs SET status = 'running', attempt = 0, lease_token = 'x', lease_until = '" . gmdate( 'Y-m-d H:i:s', $sa_now - 1 ) . "'" );
RW_Security_Assessments::recover_expired( $sa_now );
rw_test( 'SA M1 a run left by an older portal with no attempt counted is still counted once', 'queued' === $sa_run_status()[0]['status'] && 'lease_expired' === $sa_run_status()[0]['error_code'] );

// QA L2: an unknown cadence is refused, not saved as "on" with cadence off.
$sa_reset();
$sa_l2 = RW_Security_Assessments::configure( 13, true, 'hourly', $sa_owner, $sa_now );
rw_test( 'SA L2 a crafted unknown cadence is refused with 400 and nothing is saved', is_wp_error( $sa_l2 ) && 'rw_security_cadence' === $sa_l2->get_error_code() && 400 === $sa_l2->get_error_data()['status'] && 0 === (int) RW_Security_Assessments::settings( 13 )['enabled'] && 0 === (int) $sa_q( 'SELECT COUNT(*) FROM rw_security_sites' ) );
$sa_l2b = RW_Security_Assessments::configure( 13, false, 'hourly', $sa_owner, $sa_now );
rw_test( 'SA L2 turning checks off still works whatever cadence is sent', is_array( $sa_l2b ) && 0 === (int) $sa_l2b['enabled'] && 'off' === $sa_l2b['cadence'] );

// QA L3: the tick is removed when the feature is off or the plugin is deactivated.
$sa_saved_sched = isset( $GLOBALS['rw_scheduled'] ) ? $GLOBALS['rw_scheduled'] : array();
$GLOBALS['rw_scheduled'] = array( RW_Security_Assessments::HOOK => $sa_now );
update_option( RW_Security_Assessments::FLAG, '0' );
RW_Security_Assessments::register();
$sa_l3_off = false === wp_next_scheduled( RW_Security_Assessments::HOOK );
update_option( RW_Security_Assessments::FLAG, '1' );
RW_Security_Assessments::register();
$sa_l3_on = false !== wp_next_scheduled( RW_Security_Assessments::HOOK );
RW_Security_Assessments::unschedule(); // What RW_Portal::deactivate() calls.
$sa_l3_deact = false === wp_next_scheduled( RW_Security_Assessments::HOOK );
$GLOBALS['rw_scheduled'] = $sa_saved_sched;
rw_test( 'SA L3 the 15-minute tick is cleared when the feature is off, scheduled when on, and cleared on deactivation', $sa_l3_off && $sa_l3_on && $sa_l3_deact && false !== strpos( $portal_main, "register_deactivation_hook( __FILE__, array( 'RW_Portal', 'deactivate' ) );" ) && false !== strpos( (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-portal.php' ), 'RW_Security_Assessments::unschedule();' ) );

// Repeated scheduled failures pause the site.
$sa_reset();
RW_Security_Assessments::configure( 13, true, 'weekly', $sa_owner, $sa_now );
$sa_reply = new WP_Error( 'rw_native_assessment_request', 'bad', array( 'status' => 400 ) );
for ( $sa_i = 0; $sa_i < 3; $sa_i++ ) {
	$sa_db->pdo->exec( "UPDATE rw_security_sites SET next_due_at = '" . gmdate( 'Y-m-d H:i:s', $sa_now + $sa_i * 86400 ) . "'" );
	RW_Security_Assessments::tick( $sa_now + $sa_i * 86400 );
}
rw_test( 'SA three failed scheduled runs in a row pause the site as failing', 'failing' === RW_Security_Assessments::settings( 13 )['paused_reason'] && 3 === (int) RW_Security_Assessments::settings( 13 )['consecutive_failures'] );

// Schema.
$sa_dbsrc = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-db.php' );
rw_test( 'SA the portal has its own tables, with a unique scheduled slot per site (DB 1.10 or later)', 1 === preg_match( "/const DB_VERSION = '([0-9.]+)';/", $sa_dbsrc, $sa_dbv ) && version_compare( $sa_dbv[1], '1.10', '>=' ) && false !== strpos( $sa_dbsrc, 'UNIQUE KEY site_slot (managed_site_id, kind, slot)' ) && false !== strpos( $sa_dbsrc, 'dbDelta( $sec_runs_sql );' ) && false !== strpos( $sa_dbsrc, 'dbDelta( $sec_sites_sql );' ) );

$GLOBALS['wpdb']       = $sa_saved_wpdb;
$GLOBALS['rw_filters'] = $sa_saved_filters;
$GLOBALS['rw_options'] = $sa_saved_options;
RW_Sites::$sites       = $sa_saved_sites;
RW_Audit::$events      = array();
$sa_db                 = null;
@unlink( $sa_file );
