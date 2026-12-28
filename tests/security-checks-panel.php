<?php
/**
 * My Account "Security checks" panel (RW_Security_Checks_Panel): view model,
 * plan caps, plain-language results and reasons, run-now rules, rendering
 * (no hub or vendor names, accessible disabled state) and the two actions.
 *
 * SQLite (RW_SQLite_Wpdb from tests/event-outbox.php).
 */

foreach ( array( 'esc_html', 'esc_attr', 'esc_textarea' ) as $sc_fn ) {
	if ( ! function_exists( $sc_fn ) ) {
		eval( 'function ' . $sc_fn . '( $t ) { return htmlspecialchars( (string) $t, ENT_QUOTES, "UTF-8" ); }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- test stubs.
	}
}
if ( ! function_exists( 'checked' ) ) {
	function checked( $a, $b = true, $echo = true ) {
		$out = (string) $a === (string) $b ? ' checked="checked"' : '';
		if ( $echo ) {
			echo $out; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- test stub.
		}
		return $out;
	}
}
if ( ! function_exists( 'selected' ) ) {
	function selected( $a, $b = true, $echo = true ) {
		$out = (string) $a === (string) $b ? ' selected="selected"' : '';
		if ( $echo ) {
			echo $out; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- test stub.
		}
		return $out;
	}
}
if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $v ) {
		return $v;
	}
}
require_once __DIR__ . '/../reactwoo-support-portal/includes/class-rw-security-checks-panel.php';

$sc_file = sys_get_temp_dir() . '/rw-sc-' . bin2hex( random_bytes( 4 ) ) . '.sqlite';
$sc_db   = new RW_SQLite_Wpdb( $sc_file );
$sc_db->pdo->exec( "CREATE TABLE rw_security_sites ( managed_site_id INTEGER PRIMARY KEY, enabled INTEGER NOT NULL DEFAULT 0, consent_user_id INTEGER, consent_at DATETIME, cadence VARCHAR(16) NOT NULL DEFAULT 'off', next_due_at DATETIME, connector_state VARCHAR(16) NOT NULL DEFAULT 'unknown', last_run_id INTEGER, last_success_at DATETIME, consecutive_failures INTEGER NOT NULL DEFAULT 0, paused_reason VARCHAR(190) NOT NULL DEFAULT '', created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL )" );
$sc_db->pdo->exec( "CREATE TABLE rw_security_runs ( id INTEGER PRIMARY KEY AUTOINCREMENT, run_uid CHAR(32) NOT NULL UNIQUE, managed_site_id INTEGER NOT NULL, user_id INTEGER NOT NULL, subscription_id INTEGER NOT NULL, kind VARCHAR(32) NOT NULL, run_trigger VARCHAR(16) NOT NULL, slot VARCHAR(40) NOT NULL, status VARCHAR(16) NOT NULL DEFAULT 'queued', attempt INTEGER NOT NULL DEFAULT 0, next_attempt_at DATETIME NOT NULL, lease_token CHAR(32), lease_until DATETIME, request_id CHAR(32), started_at DATETIME, finished_at DATETIME, observed_at DATETIME, result TEXT, response_sha256 CHAR(64), submission_result TEXT, error_code VARCHAR(64) NOT NULL DEFAULT '', submission_state VARCHAR(16) NOT NULL DEFAULT 'none', created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, UNIQUE (managed_site_id, kind, slot) )" );

$sc_saved_wpdb    = isset( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb'] : null;
$sc_saved_filters = isset( $GLOBALS['rw_filters'] ) ? $GLOBALS['rw_filters'] : array();
$sc_saved_options = isset( $GLOBALS['rw_options'] ) ? $GLOBALS['rw_options'] : array();
$sc_saved_sites   = RW_Sites::$sites;
$sc_saved_post    = $_POST;
$GLOBALS['wpdb']  = $sc_db;
$sc_site          = (object) array( 'id' => 21, 'user_id' => 70, 'subscription_id' => 9200, 'status' => 'connected', 'site_url' => 'https://b.example.com' );
RW_Sites::$sites  = array( $sc_site );
$sc_plan          = 'standard';
$sc_writes        = true;
$GLOBALS['rw_filters']['rw_security_assessment_entitlement'] = static function () use ( &$sc_plan, &$sc_writes ) {
	return array( 'schema' => 'connect.entitlement/v1', 'maintenance_plan' => $sc_plan, 'writes_allowed' => $sc_writes, 'reasons' => $sc_writes ? array() : array( 'subscription_inactive' ) );
};
update_option( RW_Security_Assessments::FLAG, '1' );
$sc_reset = static function () use ( $sc_db, &$sc_plan, &$sc_writes ) {
	$sc_db->pdo->exec( 'DELETE FROM rw_security_sites' );
	$sc_db->pdo->exec( 'DELETE FROM rw_security_runs' );
	$sc_plan  = 'standard';
	$sc_writes = true;
};
$sc_add_run = static function ( $status, $trigger, $checks, $created ) use ( $sc_db ) {
	$result = null === $checks ? null : json_encode( array( 'schema' => 'security.native-policy-result/v1', 'scope' => 'single_installation', 'checks' => $checks ) );
	$st     = $sc_db->pdo->prepare( "INSERT INTO rw_security_runs (run_uid, managed_site_id, user_id, subscription_id, kind, run_trigger, slot, status, next_attempt_at, observed_at, finished_at, result, created_at, updated_at) VALUES (?, 21, 70, 9200, 'native_policy', ?, ?, ?, ?, ?, ?, ?, ?, ?)" );
	$st->execute( array( bin2hex( random_bytes( 16 ) ), $trigger, bin2hex( random_bytes( 4 ) ), $status, $created, $created, $created, $result, $created, $created ) );
};
$sc_checks = array(
	array( 'control_id' => 'wp.admin_https_policy', 'state' => 'unknown', 'severity' => 'unrated', 'evidence_code' => 'policy_unobserved' ),
	array( 'control_id' => 'wp.debug_display_policy', 'state' => 'pass', 'severity' => 'informational', 'evidence_code' => 'debug_display_disabled' ),
	array( 'control_id' => 'wp.file_edit_policy', 'state' => 'fail', 'severity' => 'low', 'evidence_code' => 'file_edit_not_disabled' ),
);
$sc_now    = 1800000000;
$sc_render = static function () use ( $sc_site ) {
	ob_start();
	RW_Security_Checks_Panel::render( $sc_site );
	return (string) ob_get_clean();
};

// Off unless the feature flag is on.
$sc_reset();
update_option( RW_Security_Assessments::FLAG, '0' );
rw_test( 'SC the panel is hidden while security assessments are switched off', false === RW_Security_Checks_Panel::available() && '' === $sc_render() );
update_option( RW_Security_Assessments::FLAG, '1' );

// Plans.
$sc_plan = 'none';
$sc_m    = RW_Security_Checks_Panel::view_model( $sc_site, $sc_now );
$sc_html = $sc_render();
rw_test( 'SC a plan without checks says so and offers no controls', false === $sc_m['included'] && false !== strpos( $sc_html, 'not included in this website' ) && false === strpos( $sc_html, '<form' ) );
$sc_plan = 'essential';
$sc_m    = RW_Security_Checks_Panel::view_model( $sc_site, $sc_now );
rw_test( 'SC Essential offers monthly only and no "Run check now"', array( 'monthly' => 'Monthly' ) === $sc_m['options'] && false === $sc_m['run_offered'] );
$sc_plan = 'standard';
$sc_m    = RW_Security_Checks_Panel::view_model( $sc_site, $sc_now );
rw_test( 'SC Standard offers monthly or weekly, not daily', array( 'monthly' => 'Monthly', 'weekly' => 'Weekly' ) === $sc_m['options'] );
$sc_plan = 'business';
rw_test( 'SC Business offers up to daily', 3 === count( RW_Security_Checks_Panel::view_model( $sc_site, $sc_now )['options'] ) );

// Opting in, capped by the plan.
$sc_reset();
$_POST = array( 'site_id' => '21', 'security_checks_enabled' => '1', 'security_checks_cadence' => 'daily' );
$sc_n  = RW_Security_Checks_Panel::handle_save( 70 );
$sc_s  = RW_Security_Assessments::settings( 21 );
rw_test( 'SC opting in at a higher cadence than the plan allows saves the cap and says so', 'success' === $sc_n['type'] && 'weekly' === $sc_s['cadence'] && 1 === (int) $sc_s['enabled'] && 70 === (int) $sc_s['consent_user_id'] && false !== strpos( $sc_n['message'], 'Your plan allows checks weekly' ) );
$_POST = array( 'site_id' => '21', 'security_checks_enabled' => '1', 'security_checks_cadence' => 'monthly' );
rw_test( 'SC choosing a cadence within the plan is saved as asked', 'success' === RW_Security_Checks_Panel::handle_save( 70 )['type'] && 'monthly' === RW_Security_Assessments::settings( 21 )['cadence'] );
$_POST = array( 'site_id' => '21', 'security_checks_enabled' => '1', 'security_checks_cadence' => 'weekly' );
rw_test( 'SC another customer cannot change this website\'s checks', 'error' === RW_Security_Checks_Panel::handle_save( 71 )['type'] && 'monthly' === RW_Security_Assessments::settings( 21 )['cadence'] );
$_POST = array( 'site_id' => '21', 'security_checks_cadence' => 'weekly' );
$sc_n  = RW_Security_Checks_Panel::handle_save( 70 );
rw_test( 'SC unticking switches checks off', 'success' === $sc_n['type'] && 0 === (int) RW_Security_Assessments::settings( 21 )['enabled'] && false !== strpos( $sc_n['message'], 'switched off' ) );

// Results in plain language.
$sc_reset();
RW_Security_Assessments::configure( 21, true, 'weekly', array( 'user_id' => 70 ), $sc_now );
$sc_add_run( 'succeeded', 'schedule', $sc_checks, gmdate( 'Y-m-d H:i:s', $sc_now - 7200 ) );
$sc_m    = RW_Security_Checks_Panel::view_model( $sc_site, $sc_now );
$sc_html = $sc_render();
rw_test(
	'SC the last check is shown in plain language with one setting needing attention',
	3 === count( $sc_m['checks'] ) && 1 === $sc_m['attention'] && '' !== $sc_m['last_checked']
		&& false !== strpos( $sc_html, 'Code editing in the dashboard' ) && false !== strpos( $sc_html, 'Needs attention' ) && false !== strpos( $sc_html, 'Not checked' ) && false !== strpos( $sc_html, '1 setting needs attention' )
		&& false === strpos( $sc_html, 'wp.file_edit_policy' ) && false === strpos( $sc_html, 'file_edit_not_disabled' ) && false === strpos( $sc_html, 'DISALLOW_FILE_EDIT' )
);
rw_test( 'SC the panel says it is a configuration check, not a malware scan', false !== strpos( $sc_html, 'not a malware scan' ) );
rw_test( 'SC customer wording never names the hub, a vendor or a brand', false === stripos( $sc_html, 'mainwp' ) && false === stripos( $sc_html, 'reactwoo' ) && false === stripos( $sc_html, 'wordfence' ) );
rw_test( 'SC the schedule and "Run check now" are offered on Standard', false !== strpos( $sc_html, 'security_checks_save' ) && false !== strpos( $sc_html, 'security_checks_run' ) && false !== strpos( $sc_html, '>Run check now</button>' ) && false === strpos( $sc_html, 'disabled>Run check now' ) && '' !== $sc_m['next_run'] );
$sc_add_run( 'failed', 'schedule', null, gmdate( 'Y-m-d H:i:s', $sc_now - 60 ) );
rw_test( 'SC a later failed run does not hide the last good result', 3 === count( RW_Security_Checks_Panel::view_model( $sc_site, $sc_now )['checks'] ) );

// Run now.
$_POST = array( 'site_id' => '21' );
$sc_n  = RW_Security_Checks_Panel::handle_run( 70 );
$sc_m  = RW_Security_Checks_Panel::view_model( $sc_site, time() );
$sc_html = $sc_render();
rw_test( 'SC "Run check now" queues a check and the button waits for it', 'success' === $sc_n['type'] && true === $sc_m['pending'] && false === $sc_m['can_run'] && false !== strpos( $sc_m['run_reason'], 'in progress' ) );
rw_test( 'SC a disabled button carries its reason for screen readers', 1 === preg_match( '/<button[^>]*disabled aria-describedby="rw-security-run-why-21">Run check now/', $sc_html ) && false !== strpos( $sc_html, 'id="rw-security-run-why-21"' ) );
// QA M1 as the customer sees it: a check whose worker died does not lock the panel for ever.
$sc_db->pdo->exec( "UPDATE rw_security_runs SET status = 'running', attempt = 3, lease_token = 'dead', lease_until = '" . gmdate( 'Y-m-d H:i:s', time() - 1 ) . "' WHERE run_trigger = 'customer'" );
$sc_stuck = RW_Security_Checks_Panel::view_model( $sc_site, time() );
RW_Security_Assessments::recover_expired( time() );
$sc_m = RW_Security_Checks_Panel::view_model( $sc_site, time() );
rw_test( 'SC M1 a check left running by a dead worker stops showing "in progress" once its lease is recovered', true === $sc_stuck['pending'] && false === $sc_m['pending'] && false === strpos( $sc_m['run_reason'], 'in progress' ) && 'failed' === $sc_db->get_var( "SELECT status FROM rw_security_runs WHERE run_trigger = 'customer'" ) );
$sc_db->pdo->exec( "UPDATE rw_security_runs SET status = 'succeeded' WHERE run_trigger = 'customer'" );
$sc_m = RW_Security_Checks_Panel::view_model( $sc_site, time() );
rw_test( 'SC after a customer run, the hourly limit is explained', false === $sc_m['can_run'] && false !== strpos( $sc_m['run_reason'], 'run recently' ) );
$sc_n = RW_Security_Checks_Panel::handle_run( 70 );
rw_test( 'SC running again too soon is refused with a plain message', 'error' === $sc_n['type'] && false !== strpos( $sc_n['message'], 'recently' ) );
$sc_plan = 'essential';
$sc_n    = RW_Security_Checks_Panel::handle_run( 70 );
rw_test( 'SC on Essential the run is refused with the plan reason', 'error' === $sc_n['type'] && RW_Security_Checks_Panel::REASONS['plan_excludes_customer_runs'] === $sc_n['message'] );
rw_test( 'SC another customer cannot start a check', 'error' === RW_Security_Checks_Panel::handle_run( 71 )['type'] );

// Why checks are not running.
$sc_reset();
RW_Security_Assessments::configure( 21, true, 'weekly', array( 'user_id' => 70 ), $sc_now );
$sc_writes = false;
$sc_m      = RW_Security_Checks_Panel::view_model( $sc_site, $sc_now );
$sc_html   = $sc_render();
rw_test( 'SC an inactive plan is explained and no next check is promised', array( 'This website\'s plan is not active.' ) === $sc_m['blocked'] && '' === $sc_m['next_run'] && false !== strpos( $sc_html, 'Checks are not running' ) && false === strpos( $sc_html, 'Next check:' ) );
$sc_writes = true;
$sc_db->pdo->exec( "UPDATE rw_security_sites SET connector_state = 'not_enabled'" );
rw_test( 'SC a connector with checks switched off is explained', in_array( RW_Security_Checks_Panel::REASONS['connector_not_enabled'], RW_Security_Checks_Panel::view_model( $sc_site, $sc_now )['blocked'], true ) );
rw_test( 'SC unknown reason codes are folded into one plain line', array( 'Security checks are paused for this website while we look into it.' ) === RW_Security_Checks_Panel::reasons( array( 'weird_code', 'other_thing', '' ) ) );
$sc_reset();
rw_test( 'SC nothing is shown as blocked before the customer opts in', array() === RW_Security_Checks_Panel::view_model( $sc_site, $sc_now )['blocked'] && '' === RW_Security_Checks_Panel::view_model( $sc_site, $sc_now )['run_reason'] );

// Wiring.
$sc_account = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-portal-account.php' );
$sc_tpl     = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/templates/account-dashboard.php' );
rw_test( 'SC both actions go through the account action handler (nonce, token, ownership)', false !== strpos( $sc_account, "case 'security_checks_save':" ) && false !== strpos( $sc_account, "case 'security_checks_run':" ) && false !== strpos( $sc_tpl, 'RW_Security_Checks_Panel::render( $site )' ) );

$_POST                 = $sc_saved_post;
$GLOBALS['wpdb']       = $sc_saved_wpdb;
$GLOBALS['rw_filters'] = $sc_saved_filters;
$GLOBALS['rw_options'] = $sc_saved_options;
RW_Sites::$sites       = $sc_saved_sites;
RW_Audit::$events      = array();
$sc_db                 = null;
@unlink( $sc_file );
