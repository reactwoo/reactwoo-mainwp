<?php
/**
 * Portal outbox of native assessment results to Security Core
 * (RW_Security_Submissions), per the contract agreed with the API owner on
 * react-cloud #11: envelope fields, installation id from wp-config,
 * capability negotiation (schema + revision, else held), acknowledged
 * delivery, lost-acknowledgement retry with the identical payload,
 * mismatched answers, outage-aware retries, dead reasons, paced replay.
 *
 * SQLite (RW_SQLite_Wpdb from tests/event-outbox.php).
 */

if ( ! defined( 'RW_SECURITY_CORE_KEY' ) ) {
	define( 'RW_SECURITY_CORE_KEY', str_repeat( 'k', 40 ) );
}
if ( ! defined( 'RW_SECURITY_INSTALLATION_ID' ) ) {
	define( 'RW_SECURITY_INSTALLATION_ID', '3f2b6c1e-9a4d-4e2b-8c7a-1d2e3f4a5b6c' );
}

$ss_file = sys_get_temp_dir() . '/rw-ss-' . bin2hex( random_bytes( 4 ) ) . '.sqlite';
$ss_db   = new RW_SQLite_Wpdb( $ss_file );
$ss_db->pdo->exec( "CREATE TABLE rw_security_sites ( managed_site_id INTEGER PRIMARY KEY, enabled INTEGER NOT NULL DEFAULT 0, consent_user_id INTEGER, consent_at DATETIME, cadence VARCHAR(16) NOT NULL DEFAULT 'off', next_due_at DATETIME, connector_state VARCHAR(16) NOT NULL DEFAULT 'unknown', last_run_id INTEGER, last_success_at DATETIME, consecutive_failures INTEGER NOT NULL DEFAULT 0, paused_reason VARCHAR(190) NOT NULL DEFAULT '', created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL )" );
$ss_db->pdo->exec( "CREATE TABLE rw_security_runs ( id INTEGER PRIMARY KEY AUTOINCREMENT, run_uid CHAR(32) NOT NULL UNIQUE, managed_site_id INTEGER NOT NULL, user_id INTEGER NOT NULL, subscription_id INTEGER NOT NULL, kind VARCHAR(32) NOT NULL, run_trigger VARCHAR(16) NOT NULL, slot VARCHAR(40) NOT NULL, status VARCHAR(16) NOT NULL DEFAULT 'queued', attempt INTEGER NOT NULL DEFAULT 0, next_attempt_at DATETIME NOT NULL, lease_token CHAR(32), lease_until DATETIME, request_id CHAR(32), started_at DATETIME, finished_at DATETIME, observed_at DATETIME, result TEXT, response_sha256 CHAR(64), submission_result TEXT, error_code VARCHAR(64) NOT NULL DEFAULT '', submission_state VARCHAR(16) NOT NULL DEFAULT 'none', created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, UNIQUE (managed_site_id, kind, slot) )" );
$ss_db->pdo->exec( "CREATE TABLE rw_security_outbox ( id INTEGER PRIMARY KEY AUTOINCREMENT, run_id INTEGER NOT NULL UNIQUE, run_uid CHAR(32) NOT NULL, managed_site_id INTEGER NOT NULL, source_revision VARCHAR(40) NOT NULL, payload TEXT NOT NULL, status VARCHAR(12) NOT NULL DEFAULT 'pending', attempts INTEGER NOT NULL DEFAULT 0, next_attempt_at DATETIME NOT NULL, lease_token CHAR(32), lease_until DATETIME, last_error VARCHAR(191) NOT NULL DEFAULT '', dead_reason VARCHAR(20) NOT NULL DEFAULT '', created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL )" );

$ss_saved_wpdb    = isset( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb'] : null;
$ss_saved_filters = isset( $GLOBALS['rw_filters'] ) ? $GLOBALS['rw_filters'] : array();
$ss_saved_options = isset( $GLOBALS['rw_options'] ) ? $GLOBALS['rw_options'] : array();
$ss_saved_sites   = RW_Sites::$sites;
$GLOBALS['wpdb']  = $ss_db;
$ss_now           = 1800000000;
$ss_clock         = $ss_now;
$ss_uid           = str_repeat( 'c', 32 );
$ss_result        = array(
	'schema'          => 'security.native-policy-result/v1',
	'source'          => 'wp_native_metadata',
	'source_revision' => 'native-policy.v1.1',
	'observed_at'     => gmdate( 'Y-m-d\TH:i:s\Z', $ss_now + 1 ),
	'scope'           => 'single_installation',
	'request_id'      => str_repeat( 'a', 32 ),
	'checks'          => array( array( 'control_id' => 'wp.file_edit_policy', 'state' => 'fail', 'severity' => 'low', 'evidence_code' => 'file_edit_not_disabled' ) ),
);
$ss_mkcaps = static function ( array $over = array(), array $src_over = array(), array $policy_over = array() ) {
	$src = array_merge( array( 'source' => 'wp_native_metadata', 'result_schema' => 'security.native-policy-result/v1', 'source_revisions' => array( 'native-policy.v1.1' ), 'response_authentication' => 'connector_hmac_v1', 'controls' => array( 'wp.debug_display_policy', 'wp.file_edit_policy', 'wp.admin_https_policy' ) ), $src_over );
	$sa  = array_merge(
		array(
			'enabled'            => true,
			'submission_schemas' => array( 'security.assessment-submission/v1' ),
			'response_schema'    => 'security.assessment-response/v1',
			'sources'            => array( $src ),
			'policy'             => array_merge( array( 'max_request_duration_seconds' => 60, 'max_clock_skew_seconds' => 5, 'max_submission_age_seconds' => 900, 'evidence_ttl_seconds' => 86400 ), $policy_over ),
		),
		$over
	);
	return array( 'schema' => 'security.capabilities/v1', 'security_assessments' => $sa );
};
$ss_caps   = $ss_mkcaps();
$ss_gets  = 0;
$GLOBALS['rw_filters']['rw_security_core_get'] = static function () use ( &$ss_caps, &$ss_gets ) {
	return static function ( $path ) use ( &$ss_caps, &$ss_gets ) {
		unset( $path );
		++$ss_gets;
		return $ss_caps;
	};
};
$ss_posts = array();
$ss_reply = 'accept'; // accept, a WP_Error, held, rejected, other_uid, junk.
$GLOBALS['rw_filters']['rw_security_core_post'] = static function () use ( &$ss_posts, &$ss_reply ) {
	return static function ( $path, $body ) use ( &$ss_posts, &$ss_reply ) {
		$ss_posts[] = array( 'path' => $path, 'body' => $body );
		if ( $ss_reply instanceof WP_Error ) {
			return $ss_reply;
		}
		$p = json_decode( $body, true );
		if ( 'junk' === $ss_reply ) {
			return array( 'ok' => true );
		}
		$out = array(
			'schema'          => 'security.assessment-response/v1',
			'installation_id' => 'other_install' === $ss_reply ? '00000000-0000-4000-8000-000000000000' : $p['installation_id'],
			'portal_site_id'  => $p['portal_site_id'],
			'run_uid'         => 'other_uid' === $ss_reply ? str_repeat( 'e', 32 ) : $p['run_uid'],
			'request_id'      => 'other_request' === $ss_reply ? str_repeat( 'f', 32 ) : $p['request_id'],
			'outcome'         => in_array( $ss_reply, array( 'held', 'rejected' ), true ) ? $ss_reply : 'accepted',
			'reason_code'     => 'rejected' === $ss_reply ? 'payload_conflict' : ( 'held' === $ss_reply ? 'revision_unsupported' : null ),
			'processed_at'    => '2027-01-15T08:00:03Z',
			'results'         => array(
				array(
					'finding'          => array( 'schema' => 'security.finding/v1', 'finding_id' => 'native:13:wp.file_edit_policy', 'control_id' => 'wp.file_edit_policy', 'raw' => 'not kept' ),
					'projection'       => array( 'accepted' => true, 'decision' => 'open', 'checkpoint' => array( 'state' => 'fail', 'lastObservedAt' => '2027-01-15T08:00:01Z', 'validUntil' => '2027-01-16T08:00:01Z', 'reviewRequired' => false ) ),
					'finding_revision' => 1,
					'verification'     => array( 'verified' => false, 'reason_code' => 'trigger_not_verification' ),
				),
				array(
					'finding'          => array( 'schema' => 'security.finding/v1', 'finding_id' => 'native:13:wp.admin_https_policy', 'control_id' => 'wp.admin_https_policy' ),
					'projection'       => array( 'accepted' => true, 'decision' => 'unassessed', 'checkpoint' => null ),
					'finding_revision' => null,
					'verification'     => array( 'verified' => false, 'reason_code' => 'no_checkpoint' ),
				),
			),
		);
		if ( 'no_results' === $ss_reply ) {
			unset( $out['results'] );
		}
		return $out;
	};
};
$ss_run = static function ( $i = 1, $digest = true ) use ( $ss_db, $ss_now, $ss_uid ) {
	$uid = $i > 1 ? str_repeat( dechex( $i ), 32 ) : $ss_uid;
	$st  = $ss_db->pdo->prepare( "INSERT INTO rw_security_runs (run_uid, managed_site_id, user_id, subscription_id, kind, run_trigger, slot, status, attempt, next_attempt_at, request_id, started_at, response_sha256, created_at, updated_at) VALUES (?, 13, 61, 9101, 'native_policy', 'schedule', ?, 'succeeded', 1, ?, ?, ?, ?, ?, ?)" );
	$st->execute( array( $uid, 'd' . $i, gmdate( 'Y-m-d H:i:s', $ss_now ), str_repeat( 'a', 32 ), gmdate( 'Y-m-d H:i:s', $ss_now ), $digest ? str_repeat( '9', 64 ) : null, gmdate( 'Y-m-d H:i:s', $ss_now ), gmdate( 'Y-m-d H:i:s', $ss_now ) ) );
	return $ss_db->get_row( 'SELECT * FROM rw_security_runs WHERE id = ' . (int) $ss_db->pdo->lastInsertId(), 'ARRAY_A' );
};
$ss_q     = static function ( $sql ) use ( $ss_db ) {
	return $ss_db->get_var( $sql );
};
$ss_due   = static function () use ( $ss_db ) {
	$ss_db->pdo->exec( "UPDATE rw_security_outbox SET next_attempt_at = '2000-01-01 00:00:00' WHERE status = 'pending'" );
};
$ss_reset = static function () use ( $ss_db, &$ss_posts, &$ss_reply, &$ss_gets, &$ss_caps, $ss_mkcaps ) {
	foreach ( array( 'rw_security_runs', 'rw_security_outbox', 'rw_security_sites' ) as $t ) {
		$ss_db->pdo->exec( "DELETE FROM {$t}" );
	}
	$ss_posts = array();
	$ss_reply = 'accept';
	$ss_gets  = 0;
	$ss_caps  = $ss_mkcaps();
	delete_option( RW_Security_Submissions::CAPS );
	update_option( RW_Security_Submissions::FLAG, '1' );
	update_option( RW_Security_Submissions::URL_OPTION, 'https://core.example' );
	RW_Audit::$events = array();
};

// Configuration.
$ss_reset();
update_option( RW_Security_Submissions::URL_OPTION, 'http://core.example' );
$ss_off_http = RW_Security_Submissions::enabled();
update_option( RW_Security_Submissions::URL_OPTION, 'https://core.example' );
update_option( RW_Security_Submissions::FLAG, '0' );
$ss_off_flag = RW_Security_Submissions::enabled();
update_option( RW_Security_Submissions::FLAG, '1' );
rw_test( 'SS submissions are off unless flagged on with an HTTPS Security Core, a key and an installation id', false === $ss_off_http && false === $ss_off_flag && true === RW_Security_Submissions::enabled() && '3f2b6c1e-9a4d-4e2b-8c7a-1d2e3f4a5b6c' === RW_Security_Submissions::installation_id() );
$ss_src = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-security-submissions.php' );
rw_test( 'SS the installation id comes only from wp-config (a cloned database cannot carry it) and must be a lowercase UUID', false !== strpos( $ss_src, "const INSTALLATION  = 'RW_SECURITY_INSTALLATION_ID';" ) && false === strpos( $ss_src, 'update_option( self::INSTALLATION' ) && false !== strpos( $ss_src, '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}' ) );
rw_test( 'SS portal-to-API signature binds method, route, time, nonce and the exact body digest', hash_hmac( 'sha256', 'POST|/v1/security/assessments|1800000000|n1|' . hash( 'sha256', '{"a":1}' ), 'key' ) === RW_Security_Submissions::api_signature( 'post', '/v1/security/assessments', '1800000000', 'n1', '{"a":1}', 'key' ) && RW_Security_Submissions::api_signature( 'POST', '/x', '1', 'n', '{"a":1}', 'key' ) !== RW_Security_Submissions::api_signature( 'POST', '/x', '1', 'n', '{"a":2}', 'key' ) );

// Envelope.
$ss_r = $ss_run();
rw_test( 'SS a result without a verified response digest is never submitted', '' === RW_Security_Submissions::enqueue( $ss_run( 2, false ), $ss_result, $ss_now ) );
$ss_e = RW_Security_Submissions::enqueue( $ss_r, $ss_result, $ss_now + 2 );
$ss_p = json_decode( (string) $ss_q( 'SELECT payload FROM rw_security_outbox' ), true );
rw_contract_sample( 'security-assessment-submission.v1', 'scheduled', $ss_p );
rw_test(
	'SS the envelope carries the agreed fields and no secret',
	'pending' === $ss_e && 'security.assessment-submission/v1' === $ss_p['schema'] && '3f2b6c1e-9a4d-4e2b-8c7a-1d2e3f4a5b6c' === $ss_p['installation_id'] && 13 === $ss_p['portal_site_id'] && $ss_uid === $ss_p['run_uid']
	&& 'schedule' === $ss_p['trigger'] && str_repeat( '9', 64 ) === $ss_p['response_sha256'] && 'connector_hmac_v1' === $ss_p['response_authentication'] && 'portal_signed_request' === $ss_p['collection']
	&& $ss_result === $ss_p['result'] && ! isset( $ss_p['verified'] ) && ! isset( $ss_p['verification_target'] ) && false === strpos( (string) $ss_q( 'SELECT payload FROM rw_security_outbox' ), 'site-secret' ) && false === strpos( (string) $ss_q( 'SELECT payload FROM rw_security_outbox' ), RW_SECURITY_CORE_KEY )
);
rw_test( 'SS enqueueing the same run twice keeps one row', '' === RW_Security_Submissions::enqueue( $ss_r, $ss_result, $ss_now + 3 ) && 1 === (int) $ss_q( 'SELECT COUNT(*) FROM rw_security_outbox' ) && 'pending' === $ss_q( 'SELECT submission_state FROM rw_security_runs WHERE id = ' . (int) $ss_r['id'] ) );

// Acknowledged delivery and lost acknowledgements.
$ss_reply = new WP_Error( 'rw_security_core_unreachable', 'down', array( 'status' => 0 ) );
RW_Security_Submissions::flush( $ss_now + 10 );
$ss_reply = 'accept';
$ss_due();
RW_Security_Submissions::flush( $ss_now + 20 );
rw_test( 'SS a lost acknowledgement is retried with the identical payload, then deleted on acceptance', 2 === count( $ss_posts ) && $ss_posts[0]['body'] === $ss_posts[1]['body'] && '/v1/security/assessments' === $ss_posts[0]['path'] && 0 === (int) $ss_q( 'SELECT COUNT(*) FROM rw_security_outbox' ) );
rw_test( 'SS the run records acceptance and only the per-finding projections', 'accepted' === $ss_q( 'SELECT submission_state FROM rw_security_runs WHERE id = ' . (int) $ss_r['id'] ) && array(
	array( 'finding_id' => 'native:13:wp.file_edit_policy', 'control_id' => 'wp.file_edit_policy', 'accepted' => true, 'decision' => 'open', 'state' => 'fail', 'finding_revision' => 1, 'verified' => false ),
	array( 'finding_id' => 'native:13:wp.admin_https_policy', 'control_id' => 'wp.admin_https_policy', 'accepted' => true, 'decision' => 'unassessed', 'state' => '', 'finding_revision' => null, 'verified' => false ),
) === json_decode( (string) $ss_q( 'SELECT submission_result FROM rw_security_runs WHERE id = ' . (int) $ss_r['id'] ), true ) && false === strpos( (string) $ss_q( 'SELECT submission_result FROM rw_security_runs WHERE id = ' . (int) $ss_r['id'] ), 'not kept' ) );

// Answers that are not ours, or not usable.
$ss_reset();
RW_Security_Submissions::enqueue( $ss_run(), $ss_result, $ss_now );
$ss_reply = 'other_uid';
RW_Security_Submissions::flush( $ss_now );
rw_test( 'SS an answer for another submission is never taken as acceptance, and is audited', 'pending' === $ss_q( 'SELECT status FROM rw_security_outbox' ) && 1 === (int) $ss_q( 'SELECT attempts FROM rw_security_outbox' ) && in_array( 'security_submission_mismatch', array_column( RW_Audit::$events, 'event' ), true ) );
$ss_reply = 'junk';
$ss_due();
RW_Security_Submissions::flush( $ss_now );
rw_test( 'SS an unreadable answer is retried, not taken as acceptance', 'pending' === $ss_q( 'SELECT status FROM rw_security_outbox' ) && 2 === (int) $ss_q( 'SELECT attempts FROM rw_security_outbox' ) );

foreach ( array( 'other_install', 'other_request' ) as $ss_bad ) {
	$ss_reply = $ss_bad;
	$ss_due();
	RW_Security_Submissions::flush( $ss_now );
}
rw_test( 'SS an answer naming another installation or request is never taken as acceptance', 'pending' === $ss_q( 'SELECT status FROM rw_security_outbox' ) && 4 === (int) $ss_q( 'SELECT attempts FROM rw_security_outbox' ) );
$ss_reply = 'no_results';
$ss_due();
RW_Security_Submissions::flush( $ss_now );
rw_test( 'SS "accepted" without results is unusable and retried', 'pending' === $ss_q( 'SELECT status FROM rw_security_outbox' ) && 5 === (int) $ss_q( 'SELECT attempts FROM rw_security_outbox' ) );

// Held and rejected.
$ss_reset();
RW_Security_Submissions::enqueue( $ss_run(), $ss_result, $ss_now );
$ss_reply = 'held';
RW_Security_Submissions::flush( $ss_now );
rw_test( 'SS a held outcome holds the row; it is not dead', 'held' === $ss_q( 'SELECT status FROM rw_security_outbox' ) && 'held' === $ss_q( 'SELECT submission_state FROM rw_security_runs' ) );
$ss_reset();
RW_Security_Submissions::enqueue( $ss_run(), $ss_result, $ss_now );
$ss_reply = 'rejected';
RW_Security_Submissions::flush( $ss_now );
rw_test( 'SS a rejected submission (e.g. the same identity with a different payload) is dead as "rejected" and audited', 'dead' === $ss_q( 'SELECT status FROM rw_security_outbox' ) && 'rejected' === $ss_q( 'SELECT dead_reason FROM rw_security_outbox' ) && in_array( 'security_submission_rejected', array_column( RW_Audit::$events, 'event' ), true ) && in_array( 'security_submission_dead', array_column( RW_Audit::$events, 'event' ), true ) );

// Capability negotiation.
$ss_reset();
$ss_caps = $ss_mkcaps( array(), array( 'source_revisions' => array( 'native-policy.v2' ) ) );
$ss_h1   = RW_Security_Submissions::enqueue( $ss_run(), $ss_result, $ss_now );
$ss_reset();
$ss_caps = $ss_mkcaps( array( 'submission_schemas' => array( 'security.assessment-submission/v2' ) ) );
$ss_h2   = RW_Security_Submissions::enqueue( $ss_run(), $ss_result, $ss_now );
RW_Security_Submissions::flush( $ss_now );
rw_test( 'SS a revision or submission schema Security Core does not declare is held and not sent', 'held' === $ss_h1 && 'held' === $ss_h2 && array() === $ss_posts );
$ss_caps = $ss_mkcaps();
RW_Security_Submissions::flush( $ss_now + 60 );
rw_test( 'SS within the cache window Security Core is not asked again', array() === $ss_posts && 'held' === $ss_q( 'SELECT status FROM rw_security_outbox' ) );
RW_Security_Submissions::flush( $ss_now + RW_Security_Submissions::CAPS_TTL + 1 );
rw_test( 'SS once declared, held rows are released and delivered once', 1 === count( $ss_posts ) && 0 === (int) $ss_q( 'SELECT COUNT(*) FROM rw_security_outbox' ) );
$ss_bad_caps = array(
	'switched off'                => $ss_mkcaps( array( 'enabled' => false ) ),
	'enabled given as a string'   => $ss_mkcaps( array( 'enabled' => 'true' ) ),
	'another response schema'     => $ss_mkcaps( array( 'response_schema' => 'security.assessment-response/v2' ) ),
	'another result schema'       => $ss_mkcaps( array(), array( 'result_schema' => 'security.native-policy-result/v2' ) ),
	'another response auth'       => $ss_mkcaps( array(), array( 'response_authentication' => 'none' ) ),
	'another source'              => $ss_mkcaps( array(), array( 'source' => 'wordfence' ) ),
	'a narrower collection window' => $ss_mkcaps( array(), array(), array( 'max_request_duration_seconds' => 30 ) ),
	'a narrower clock skew'       => $ss_mkcaps( array(), array(), array( 'max_clock_skew_seconds' => 2 ) ),
	'no policy'                   => $ss_mkcaps( array( 'policy' => null ) ),
	'the old draft shape'         => array( 'schema' => 'security.core-capabilities/v1', 'submission_schemas' => array( 'security.assessment-submission/v1' ), 'source_revisions' => array( 'native-policy.v1.1' ) ),
);
$ss_bad_hit = array();
foreach ( $ss_bad_caps as $ss_label => $ss_c ) {
	if ( array() !== RW_Security_Submissions::accepted_revisions( $ss_c ) ) {
		$ss_bad_hit[] = $ss_label;
	}
}
rw_test( 'SS an incompatible capabilities declaration accepts nothing' . ( $ss_bad_hit ? ': ' . implode( ', ', $ss_bad_hit ) : '' ), array() === $ss_bad_hit );
rw_test( 'SS the agreed declaration accepts native-policy.v1.1, and never a revision the portal does not produce', array( 'native-policy.v1.1' ) === RW_Security_Submissions::accepted_revisions( $ss_mkcaps() ) && array( 'native-policy.v1.1' ) === RW_Security_Submissions::accepted_revisions( $ss_mkcaps( array(), array( 'source_revisions' => array( 'native-policy.v1.1', 'native-policy.v9' ) ) ) ) );
$ss_reset();
$ss_gets = 0;
RW_Security_Submissions::accepts( 'native-policy.v1.1', $ss_now );
RW_Security_Submissions::accepts( 'native-policy.v1.1', $ss_now + 899 );
RW_Security_Submissions::accepts( 'native-policy.v1.1', $ss_now + 900 );
rw_test( 'SS capabilities are refreshed every 15 minutes', 2 === $ss_gets );

$ss_reset();
$ss_caps = array( 'nope' => true );
rw_test( 'SS when Security Core does not answer capabilities, everything is held', 'held' === RW_Security_Submissions::enqueue( $ss_run(), $ss_result, $ss_now ) );

// Outages, auth failures, expiry.
$ss_reset();
RW_Security_Submissions::enqueue( $ss_run(), $ss_result, $ss_now );
$ss_reply = new WP_Error( 'rw_security_core_error', 'down', array( 'status' => 503 ) );
for ( $ss_i = 0; $ss_i < RW_Security_Submissions::MAX_ATTEMPTS + 5; $ss_i++ ) {
	$ss_due();
	RW_Security_Submissions::flush( $ss_now + 100 );
}
rw_test( 'SS an outage keeps retrying past 20 attempts', 'pending' === $ss_q( 'SELECT status FROM rw_security_outbox' ) && (int) $ss_q( 'SELECT attempts FROM rw_security_outbox' ) > RW_Security_Submissions::MAX_ATTEMPTS );
$ss_due();
RW_Security_Submissions::flush( $ss_now + RW_Security_Submissions::OUTAGE_KEEP + 10 );
rw_test( 'SS after 30 days it is dead as "expired"', 'dead' === $ss_q( 'SELECT status FROM rw_security_outbox' ) && 'expired' === $ss_q( 'SELECT dead_reason FROM rw_security_outbox' ) );
$ss_reset();
RW_Security_Submissions::enqueue( $ss_run(), $ss_result, $ss_now );
$ss_reply = new WP_Error( 'rw_security_core_auth', 'no', array( 'status' => 401 ) );
for ( $ss_i = 0; $ss_i < RW_Security_Submissions::MAX_ATTEMPTS; $ss_i++ ) {
	$ss_due();
	RW_Security_Submissions::flush( $ss_now + 100 );
}
rw_test( 'SS an auth failure stops after 20 attempts as "auth"', 'dead' === $ss_q( 'SELECT status FROM rw_security_outbox' ) && 'auth' === $ss_q( 'SELECT dead_reason FROM rw_security_outbox' ) );

// Lease: a stale copy cannot be sent while another sender holds it.
$ss_reset();
RW_Security_Submissions::enqueue( $ss_run(), $ss_result, $ss_now );
$ss_stale = $ss_db->get_row( 'SELECT * FROM rw_security_outbox', 'ARRAY_A' );
$ss_db->pdo->exec( "UPDATE rw_security_outbox SET lease_token = 'x', lease_until = '" . gmdate( 'Y-m-d H:i:s', $ss_now + 300 ) . "'" );
rw_test( 'SS a leased row cannot be sent by another sender', false === RW_Security_Submissions::deliver( $ss_stale, $ss_now ) && array() === $ss_posts );

// Controlled replay.
$ss_reset();
$ss_reply = 'rejected';
RW_Security_Submissions::enqueue( $ss_run(), $ss_result, $ss_now );
RW_Security_Submissions::enqueue( $ss_run( 2 ), $ss_result, $ss_now );
RW_Security_Submissions::flush( $ss_now );
$ss_dry = RW_Security_Submissions::replay( array( 'reason' => 'rejected', 'dry-run' => true ), $ss_now );
$ss_rp  = RW_Security_Submissions::replay( array( 'reason' => 'rejected', 'limit' => 1, 'spread' => 600 ), $ss_now );
$ss_st  = RW_Security_Submissions::stats();
rw_test( 'SS replay is filtered, limited, dry-run safe, and counted in stats', 2 === $ss_dry['matched'] && 1 === $ss_rp['replayed'] && 1 === $ss_st['pending'] && 1 === $ss_st['dead'] && array( 'rejected' => 1 ) === $ss_st['dead_reasons'] );

// End to end: a scheduled check, submitted in the same tick.
$ss_reset();
update_option( RW_Security_Assessments::FLAG, '1' );
RW_Sites::$sites = array( (object) array( 'id' => 13, 'user_id' => 61, 'subscription_id' => 9101, 'status' => 'connected', 'site_url' => 'https://a.example.com' ) );
$GLOBALS['rw_filters']['rw_security_assessment_entitlement'] = static function () {
	return array( 'schema' => 'connect.entitlement/v1', 'maintenance_plan' => 'standard', 'writes_allowed' => true, 'reasons' => array() );
};
$GLOBALS['rw_filters']['rw_security_assessment_now'] = static function () use ( &$ss_clock ) {
	return $ss_clock + 2;
};
$GLOBALS['rw_filters']['rw_security_assessment_transport'] = static function () use ( $ss_result, &$ss_clock ) {
	return static function ( $url, $body, $site_id, $secret ) use ( $ss_result, &$ss_clock ) {
		unset( $url, $site_id );
		$req                       = json_decode( $body, true );
		$data                      = $ss_result;
		$data['request_id']        = $req['request_id'];
		$data['observed_at']       = gmdate( 'Y-m-d\TH:i:s\Z', $ss_clock + 1 );
		$data['checks']            = array(
			array( 'control_id' => 'wp.debug_display_policy', 'state' => 'pass', 'severity' => 'informational', 'evidence_code' => 'debug_display_disabled' ),
			array( 'control_id' => 'wp.file_edit_policy', 'state' => 'fail', 'severity' => 'low', 'evidence_code' => 'file_edit_not_disabled' ),
			array( 'control_id' => 'wp.admin_https_policy', 'state' => 'unknown', 'severity' => 'unrated', 'evidence_code' => 'policy_unobserved' ),
		);
		$raw = (string) json_encode( $data, JSON_UNESCAPED_SLASHES );
		return array( 'status' => 200, 'body' => $raw, 'signature' => hash_hmac( 'sha256', RW_Security_Assessment_Policy::response_signing_input( $req['request_id'], 200, $raw ), $secret ) );
	};
};
RW_Security_Assessments::configure( 13, true, 'weekly', array( 'user_id' => 61 ), $ss_now );
RW_Security_Assessments::tick( $ss_now );
$ss_sent = isset( $ss_posts[0] ) ? json_decode( $ss_posts[0]['body'], true ) : array();
rw_test( 'SS a scheduled check is signed, validated and submitted in the same tick, with the digest of the bytes the connector signed', 1 === count( $ss_posts ) && 'accepted' === $ss_q( 'SELECT submission_state FROM rw_security_runs' ) && isset( $ss_sent['response_sha256'] ) && $ss_sent['response_sha256'] === $ss_q( 'SELECT response_sha256 FROM rw_security_runs' ) && $ss_sent['request_id'] === $ss_q( 'SELECT request_id FROM rw_security_runs' ) );

$ss_db_src = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-db.php' );
rw_test( 'SS the outbox has its own table, one row per run', false !== strpos( $ss_db_src, 'UNIQUE KEY run_id (run_id)' ) && false !== strpos( $ss_db_src, 'dbDelta( $sec_outbox_sql );' ) );

$GLOBALS['wpdb']       = $ss_saved_wpdb;
$GLOBALS['rw_filters'] = $ss_saved_filters;
$GLOBALS['rw_options'] = $ss_saved_options;
RW_Sites::$sites       = $ss_saved_sites;
RW_Audit::$events      = array();
$ss_db                 = null;
@unlink( $ss_file );
