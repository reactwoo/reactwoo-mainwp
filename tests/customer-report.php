<?php
/**
 * P3-08: monthly customer report (hub figures + portal report.v1).
 */
require_once __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-report.php';
require_once __DIR__ . '/../reactwoo-support-portal/includes/class-rw-portal-reports.php';
require_once __DIR__ . '/../reactwoo-support-portal/includes/class-rw-maintenance-emails.php';
require_once __DIR__ . '/../reactwoo-support-portal/includes/class-rw-agency-branding.php';

$cr_tz   = 'Africa/Johannesburg';
$cr_b    = RW_Portal_Reports::month_bounds( '2026-11', $cr_tz );
$cr_from = $cr_b[0];
$cr_to   = $cr_b[1];
rw_test( 'P3-08 a month runs from local midnight to local midnight', '2026-10-31T22:00:00Z' === gmdate( 'Y-m-d\TH:i:s\Z', $cr_from ) && '2026-11-30T22:00:00Z' === gmdate( 'Y-m-d\TH:i:s\Z', $cr_to ) && null === RW_Portal_Reports::month_bounds( '2026-13', $cr_tz ) );
rw_test( 'P3-08 the report month is the one before, in local time', '2026-11' === RW_Portal_Reports::previous_month( gmmktime( 22, 30, 0, 11, 30, 2026 ), $cr_tz ) && '2026-12' === RW_Portal_Reports::previous_month( gmmktime( 6, 0, 0, 1, 2, 2027 ), $cr_tz ) );

$cr_now   = $cr_to + 6 * 3600;
$cr_hours = ( $cr_to - $cr_from ) / 3600;
$cr_rows  = array(
	array( 'kind' => 'backup', 'state' => 'ok', 'source' => 'updraftplus', 'detail' => '', 'value_num' => null, 'observed_at' => $cr_from + 7200, 'recorded_at' => $cr_from + 9000 ),
	array( 'kind' => 'backup', 'state' => 'ok', 'source' => 'updraftplus', 'detail' => '', 'value_num' => null, 'observed_at' => $cr_from + 7200, 'recorded_at' => $cr_from + 12600 ),
	array( 'kind' => 'backup', 'state' => 'failed', 'source' => 'updraftplus', 'detail' => '', 'value_num' => null, 'observed_at' => $cr_from + 93600, 'recorded_at' => $cr_from + 95000 ),
	array( 'kind' => 'backup', 'state' => 'ok', 'source' => 'updraftplus', 'detail' => '', 'value_num' => null, 'observed_at' => $cr_from + 180000, 'recorded_at' => $cr_from + 181000 ),
	array( 'kind' => 'uptime_event', 'state' => 'down', 'source' => 'reactwoo_check', 'detail' => '', 'value_num' => null, 'observed_at' => $cr_from + 86400, 'recorded_at' => $cr_from + 86700 ),
	array( 'kind' => 'uptime_event', 'state' => 'recovered', 'source' => 'reactwoo_check', 'detail' => '', 'value_num' => 1260.0, 'observed_at' => 0, 'recorded_at' => $cr_from + 87660 ),
	array( 'kind' => 'vuln', 'state' => 'found', 'source' => 'wordfence_intelligence', 'detail' => 'plugin contact-form-7 5.3.1: Contact Form 7 <= 5.3.1 - Unrestricted File Upload', 'value_num' => 8.1, 'observed_at' => 0, 'recorded_at' => $cr_from + 200000 ),
	array( 'kind' => 'vuln', 'state' => 'resolved', 'source' => 'wordfence_intelligence', 'detail' => 'plugin contact-form-7: Contact Form 7 <= 5.3.1 - Unrestricted File Upload', 'value_num' => 8.1, 'observed_at' => 0, 'recorded_at' => $cr_from + 300000 ),
);
$cr_up    = RW_Maint_Observations::uptime_summary( array_merge( array_fill( 0, $cr_hours - 11, array( 'up' => 3600 ) ), array( array( 'up' => 2340, 'down' => 1260 ) ), array_fill( 0, 10, array( 'unknown' => 3600 ) ) ) );
$cr_data  = RW_Maint_Report::assemble(
	array(
		'from'        => $cr_from,
		'to'          => $cr_to,
		'now'         => $cr_now,
		'uptime'      => $cr_up,
		'rows'        => $cr_rows,
		'drill'       => array( 'state' => 'pass', 'recorded_at' => $cr_from + 200000 ),
		'backup_ok'   => $cr_from + 180000,
		'open_now'    => null,
		'checks_seen' => array( 'uptime_check' ),
	)
);
rw_test( 'P3-08 hub uptime: % of monitored time, coverage, minutes down and unmonitored, the outage', 'measured' === $cr_data['uptime']['state'] && 21 === $cr_data['uptime']['down_minutes'] && 600 === $cr_data['uptime']['unknown_minutes'] && $cr_data['uptime']['uptime_pct'] > 99.9 && $cr_data['uptime']['coverage_pct'] < 100.0 && 1 === count( $cr_data['uptime']['outages'] ) && 21 === $cr_data['uptime']['outages'][0]['minutes'] && 'uptime checks (every 5 minutes)' === $cr_data['uptime']['source'] );
rw_test( 'P3-08 hub backups: each backup counted once, failures counted, last success', 2 === $cr_data['backups']['successful'] && 1 === $cr_data['backups']['failed'] && gmdate( 'Y-m-d\TH:i:s\Z', $cr_from + 180000 ) === $cr_data['backups']['last_success_at'] && 'updraftplus' === $cr_data['backups']['source'] );
rw_test( 'P3-08 hub vulnerabilities found and resolved, with CVSS; drill result', 1 === count( $cr_data['vulnerabilities']['found'] ) && 8.1 === $cr_data['vulnerabilities']['found'][0]['cvss'] && 1 === count( $cr_data['vulnerabilities']['resolved'] ) && null === $cr_data['vulnerabilities']['open_now'] && 'pass' === $cr_data['drill']['state'] );
rw_test( 'P3-08 updates and speed say "not measured", never a number', 'not_measured' === $cr_data['updates']['state'] && 'not_measured' === $cr_data['performance']['state'] && false === $cr_data['history']['partial'] );

$cr_none = RW_Maint_Report::assemble( array( 'from' => $cr_from, 'to' => $cr_to, 'now' => $cr_now, 'uptime' => RW_Maint_Observations::uptime_summary( array_fill( 0, $cr_hours, array( 'unknown' => 3600 ) ) ), 'rows' => array(), 'drill' => null, 'backup_ok' => 0, 'open_now' => null ) );
rw_test( 'P3-08 no data: uptime unknown (never 100%), backups unknown, no drill', 'unknown' === $cr_none['uptime']['state'] && null === $cr_none['uptime']['uptime_pct'] && 'unknown' === $cr_none['backups']['state'] && null === $cr_none['backups']['successful'] && 'none' === $cr_none['drill']['state'] && 'none' === $cr_none['uptime']['source'] );
$cr_old = RW_Maint_Report::assemble( array( 'from' => $cr_from, 'to' => $cr_to, 'now' => $cr_from + 40 * 86400, 'uptime' => $cr_up, 'rows' => $cr_rows, 'drill' => null, 'backup_ok' => 0, 'open_now' => null ) );
rw_test( 'P3-08 a period older than the raw history says it may be incomplete', true === $cr_old['history']['partial'] && 'partial' === $cr_old['backups']['state'] && 'partial' === $cr_old['vulnerabilities']['state'] && '' !== $cr_old['history']['note'] );
rw_test( 'P3-08 the hub refuses periods over 32 days or wholly in the future', is_wp_error( RW_Maint_Report::for_site( 4, $cr_from, $cr_from + 40 * 86400, $cr_from + 50 * 86400 ) ) && is_wp_error( RW_Maint_Report::for_site( 4, $cr_now + 7200, $cr_now + 86400, $cr_now ) ) );
$cr_ctl = (string) file_get_contents( __DIR__ . '/../reactwoo-maint-bridge/includes/rest/class-rw-maint-rest-controller.php' );
rw_test( 'P3-08 the hub /report route is signed and scoped like /status', false !== strpos( $cr_ctl, "'/report'" ) && false !== strpos( $cr_ctl, "'callback'            => array( __CLASS__, 'site_report' ),\n\t\t\t\t'permission_callback' => array( __CLASS__, 'authorize_request' )," ) && false !== strpos( $cr_ctl, 'RW_Maint_Site_Snapshot::site_is_in_scope( $site, $subscription_id )' ) );

// Portal: report.v1.
$cr_site    = (object) array( 'id' => 4, 'user_id' => 61, 'subscription_id' => 9101, 'status' => 'connected', 'site_url' => 'https://client.example.com', 'report_email' => 'owner@client.example.com' );
$cr_tickets = static function () use ( $cr_from ) {
	return static function ( $ignored, $site_id ) use ( $cr_from ) {
		unset( $ignored, $site_id );
		return array(
			array( 'title' => 'Change the footer phone number', 'status' => 'resolved', 'changed_at' => $cr_from + 600000, 'customer' => 61 ),
			array( 'title' => 'Website down: client.example.com', 'status' => 'closed', 'changed_at' => $cr_from + 90000, 'customer' => 61 ),
			array( 'title' => 'Still open', 'status' => 'in_progress', 'changed_at' => $cr_from + 90000, 'customer' => 61 ),
			array( 'title' => 'Done last month', 'status' => 'resolved', 'changed_at' => $cr_from - 100, 'customer' => 61 ),
		);
	};
};
$cr_filters = isset( $GLOBALS['rw_filters'] ) ? $GLOBALS['rw_filters'] : array();
$GLOBALS['rw_filters']['rw_portal_report_tickets'] = $cr_tickets();
$cr_t = RW_Portal_Reports::tickets( 4, $cr_from, $cr_to, 61 );
rw_test( 'P3-08 tickets: only those completed in the month count', 'measured' === $cr_t['state'] && 2 === $cr_t['completed'] && 'Change the footer phone number' === $cr_t['items'][0]['title'] );
$cr_report = RW_Portal_Reports::compose( $cr_site, '2026-11', $cr_tz, $cr_data, $cr_t, $cr_now );
rw_contract_sample( 'report.v1', 'month', $cr_report );
rw_test( 'P3-08 report.v1: site, month, branding, figures and next steps', 'maint.report/v1' === $cr_report['schema'] && 'November 2026' === $cr_report['period']['label'] && 'client.example.com' === $cr_report['site']['host'] && 'ReactWoo' === $cr_report['brand']['name'] && array( 'We are looking into the failed backups and will confirm when backups run cleanly again.' ) === $cr_report['next_steps'] );
$cr_empty_r = RW_Portal_Reports::compose( $cr_site, '2026-11', $cr_tz, $cr_none, array( 'state' => 'unknown', 'completed' => null, 'items' => array(), 'source' => 'support tickets', 'measured_at' => gmdate( 'Y-m-d\TH:i:s\Z', $cr_to ) ), $cr_now );
rw_contract_sample( 'report.v1', 'no-data', $cr_empty_r );
rw_test( 'P3-08 next steps follow the figures (no backup, no drill, low coverage, open vulnerabilities)', in_array( 'No backup was recorded this month. We will set up and confirm offsite backups.', $cr_empty_r['next_steps'], true ) && in_array( 'Run the first restore test of a recent backup.', $cr_empty_r['next_steps'], true ) && in_array( 'Monitoring covered 0% of the month. We are working to close the gap.', $cr_empty_r['next_steps'], true ) && in_array( 'Update the affected plugins or themes to close 2 known vulnerabilities.', RW_Portal_Reports::next_steps( array_merge( $cr_report, array( 'vulnerabilities' => array_merge( $cr_report['vulnerabilities'], array( 'open_now' => 2 ) ) ) ) ), true ) );

$cr_v = RW_Portal_Reports::view( $cr_report );
$cr_s = array();
foreach ( $cr_v['sections'] as $cr_x ) {
	$cr_s[ $cr_x['label'] ] = $cr_x;
}
rw_test( 'P3-08 every measured figure shows its source and when', 0 === strpos( $cr_s['Uptime']['source'], 'Source: uptime checks (every 5 minutes). Measured to 1 Dec 2026.' ) && 0 === strpos( $cr_s['Backups']['source'], 'Source: updraftplus.' ) && false !== strpos( $cr_s['Vulnerabilities']['source'], 'Wordfence Intelligence' ) && 0 === strpos( $cr_s['Support']['source'], 'Source: support tickets.' ) );
rw_test( 'P3-08 uptime reads with its coverage and the outage in local time', false !== strpos( $cr_s['Uptime']['value'], '%' ) && false !== strpos( $cr_s['Uptime']['detail'], 'Down for 21 minutes; 600 minutes not monitored.' ) && 'Down from 2 Nov 2026, 00:00 for about 21 minutes' === $cr_s['Uptime']['items'][0] && '1 Nov 2026 to 30 Nov 2026 (Africa/Johannesburg)' === $cr_v['period'] );
$cr_ev = RW_Portal_Reports::view( $cr_empty_r );
$cr_e  = array();
foreach ( $cr_ev['sections'] as $cr_x ) {
	$cr_e[ $cr_x['label'] ] = $cr_x;
}
rw_test( 'P3-08 unknown stays unknown in the report', 'Unknown' === $cr_e['Uptime']['value'] && 'Unknown' === $cr_e['Backups']['value'] && 'Not run yet' === $cr_e['Restore test']['value'] && 'Unknown' === $cr_e['Support']['value'] && 'Not measured yet' === $cr_e['Updates']['value'] && 'Not measured yet' === $cr_e['Speed']['value'] );

// Storage and access.
$cr_report['owner'] = array( 'customer' => 61, 'subscription' => 9101 );
RW_Portal_Reports::save( $cr_report );
rw_test( 'P3-08 reports are stored per site and month, newest first', null !== RW_Portal_Reports::get( 4, '2026-11' ) && array( '2026-11' ) === RW_Portal_Reports::months( 4 ) && null === RW_Portal_Reports::get( 5, '2026-11' ) );
$cr_links = RW_Portal_Reports::links( $cr_site, 9101, 61 );
rw_test( 'P3-08 My Account links each month to its page and print page', 1 === count( $cr_links ) && 'November 2026' === $cr_links[0]['month'] && false !== strpos( $cr_links[0]['view'], 'rw_report=2026-11' ) && false !== strpos( $cr_links[0]['print'], 'rw_report_print=1' ) );
rw_test( "P3-08 only the site's owner can open a report", RW_Portal_Reports::can_view( $cr_site, 61 ) && ! RW_Portal_Reports::can_view( $cr_site, 62 ) && ! RW_Portal_Reports::can_view( $cr_site, 0 ) );
for ( $cr_m = 1; $cr_m <= 14; $cr_m++ ) {
	$cr_r                    = $cr_report;
	$cr_r['period']['month'] = sprintf( '2025-%02d', min( 12, $cr_m ) );
	if ( $cr_m > 12 ) {
		$cr_r['period']['month'] = sprintf( '2026-%02d', $cr_m - 12 );
	}
	RW_Portal_Reports::save( $cr_r );
}
rw_test( 'P3-08 13 months are kept', 13 === count( RW_Portal_Reports::months( 4 ) ) && null === RW_Portal_Reports::get( 4, '2025-01' ) && '2026-11' === RW_Portal_Reports::months( 4 )[0] );

// A site that moves to another customer: earlier reports stay with the first.
$cr_open = static function ( $site, $ym, $user ) {
	$_GET['rw_report'] = $ym;
	$r                 = RW_Portal_Reports::requested( $site, $user );
	unset( $_GET['rw_report'] );
	return null !== $r;
};
$cr_mk = static function ( $site, $ym, $customer = null ) use ( $cr_report ) {
	$r                    = $cr_report;
	$r['site']['id']      = (int) $site->id;
	$r['period']['month'] = $ym;
	$r['owner']           = array( 'customer' => $customer, 'subscription' => 9101 );
	if ( null === $customer ) {
		unset( $r['owner'] ); // As 0.5.50 stored it.
	}
	RW_Portal_Reports::save( $r );
};
$cr_owner = static function ( $site, $ym ) {
	$r = RW_Portal_Reports::get( (int) $site->id, $ym );
	return isset( $r['owner'] ) ? $r['owner']['customer'] : 'none';
};
$cr_as = static function ( $site, $user ) {
	return (object) array_merge( (array) $site, array( 'user_id' => $user ) );
};
$cr_log = static function ( $only ) { // The log shows only this customer on the site.
	RW_Audit::$only_customer = static function ( $site, $sub, $user, $by ) use ( $only ) {
		unset( $site, $sub, $by );
		return null === $only ? null : $user === $only;
	};
};
$cr_old = $cr_as( array_merge( (array) $cr_site, array( 'id' => 44 ) ), 61 );
$cr_new = $cr_as( $cr_old, 71 );
$cr_mk( $cr_old, '2026-09' );
$cr_mk( $cr_old, '2026-10', 61 );
$cr_log( 61 );
rw_test( 'report isolation: the customer sees their reports, and older ones the log shows are theirs', $cr_open( $cr_old, '2026-09', 61 ) && $cr_open( $cr_old, '2026-10', 61 ) && 2 === count( RW_Portal_Reports::links( $cr_old, 9101, 61 ) ) );
rw_test( 'report isolation: before anything is recorded, a change made with no event or log entry shows the new customer nothing', array() === RW_Portal_Reports::links( $cr_new, 9101, 71 ) && ! $cr_open( $cr_new, '2026-09', 71 ) && ! $cr_open( $cr_new, '2026-10', 71 ) );
$cr_unsure = array();
foreach ( array( 0, null ) as $cr_state ) { // No evidence; log not readable.
	$cr_log( $cr_state );
	$cr_unsure[] = $cr_open( $cr_old, '2026-09', 61 ) || $cr_open( $cr_new, '2026-09', 71 );
}
rw_test( 'report isolation: with no evidence, or no log, an older report is shown to nobody', array( false, false ) === $cr_unsure );
rw_test( 'report isolation: an unreadable log records nothing, so it can be tried again', false === RW_Portal_Reports::record_owners( $cr_old ) && 'none' === $cr_owner( $cr_old, '2026-09' ) );
$cr_log( 61 );
RW_Portal_Reports::record_owners( $cr_old );
$cr_mk( $cr_new, '2026-11', 71 );
RW_Audit::$only_customer = true; // Even a log that would now say yes changes nothing stored.
RW_Portal_Reports::record_owners( $cr_new );
rw_test( 'report isolation: after a move the new customer sees only reports made for them, by link or address', ! $cr_open( $cr_new, '2026-09', 71 ) && ! $cr_open( $cr_new, '2026-10', 71 ) && $cr_open( $cr_new, '2026-11', 71 ) && array( 'November 2026' ) === array_column( RW_Portal_Reports::links( $cr_new, 9101, 71 ), 'month' ) );
rw_test( 'report isolation: a returning customer finds their own and not the other\'s', $cr_open( $cr_old, '2026-09', 61 ) && $cr_open( $cr_old, '2026-10', 61 ) && ! $cr_open( $cr_old, '2026-11', 61 ) );

// Once after an update: a few sites per run, unknown ones kept but hidden.
$cr_keep_sites = RW_Sites::$sites;
$cr_many       = array();
for ( $cr_i = 1; $cr_i <= 51; $cr_i++ ) {
	$cr_many[] = $cr_as( array_merge( (array) $cr_site, array( 'id' => 1000 + $cr_i ) ), 51 === $cr_i ? 72 : 61 );
	$cr_mk( $cr_many[ $cr_i - 1 ], '2026-09' );
}
RW_Sites::$sites  = $cr_many;
RW_Audit::$events = array();
$cr_log( null );
RW_Portal_Reports::record_existing_owners();
$cr_wait = 'none' === $cr_owner( $cr_many[0], '2026-09' ) && 'done' !== get_option( RW_Portal_Reports::CURSOR );
$cr_log( 61 );
RW_Portal_Reports::record_existing_owners();
$cr_first = array( $cr_owner( $cr_many[49], '2026-09' ), $cr_owner( $cr_many[50], '2026-09' ) );
RW_Portal_Reports::record_existing_owners();
RW_Portal_Reports::record_existing_owners();
RW_Portal_Reports::record_existing_owners();
RW_Sites::$sites = $cr_keep_sites;
rw_test( 'report isolation: older reports are recorded 50 sites at a time, waiting while the log cannot be read', $cr_wait && array( 61, 'none' ) === $cr_first && 'done' === get_option( RW_Portal_Reports::CURSOR ) );
rw_test( 'report isolation: a report of unknown customer is kept, hidden and noted once for staff', 0 === $cr_owner( $cr_many[50], '2026-09' ) && ! $cr_open( $cr_many[50], '2026-09', 72 ) && array( 'report_customer_unknown' ) === array_column( RW_Audit::$events, 'event' ) && array( 'managed_site_id' => 1051, 'reports' => 1 ) === RW_Audit::$events[0]['context'] );

$GLOBALS['rw_filters']['rw_portal_report_tickets'] = static function () use ( $cr_from ) {
	return array(
		array( 'title' => 'Old customer', 'status' => 'resolved', 'changed_at' => $cr_from + 10, 'customer' => 61 ),
		array( 'title' => 'New customer', 'status' => 'resolved', 'changed_at' => $cr_from + 20, 'customer' => 71 ),
		array( 'title' => 'No customer recorded', 'status' => 'resolved', 'changed_at' => $cr_from + 30 ),
	);
};
$cr_iso = RW_Portal_Reports::tickets( 44, $cr_from, $cr_to, 71 );
rw_test( "report isolation: a report uses only tickets recorded for its customer", 1 === $cr_iso['completed'] && array( 'New customer' ) === array_column( $cr_iso['items'], 'title' ) );

// Building: one certain customer from start to finish, or no report.
$cr_site8 = $cr_as( array_merge( (array) $cr_site, array( 'id' => 48, 'subscription_id' => 9108 ) ), 71 );
$cr_month = gmmktime( 9, 0, 0, 12, 2, 2026 );
$cr_run   = static function ( $sub_owner, $during = null ) use ( $cr_site8, $cr_data, $cr_month ) {
	RW_Sites::$sites                  = array( clone $cr_site8 );
	$GLOBALS['rw_sub_owner'][9108]    = $sub_owner;
	$GLOBALS['rw_post_handler']       = static function () use ( $cr_data, $during ) {
		if ( $during ) {
			$during();
		}
		return array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( $cr_data ) );
	};
	delete_option( 'rw_portal_report_index_48' );
	delete_option( 'rw_portal_report_48_2026-11' );
	$out = RW_Portal_Reports::catch_up( $cr_month );
	unset( $GLOBALS['rw_post_handler'] );
	return array( $out['built'], $out['failed'], $out['held'], null !== RW_Portal_Reports::get( 48, '2026-11' ) );
};
$cr_maint_url = get_option( 'rw_portal_maint_url' );
update_option( 'rw_portal_maint_url', 'https://maint.example.com' );
$cr_maint_key = get_option( 'rw_portal_maint_secret' );
update_option( 'rw_portal_maint_secret', 'test-secret' );
RW_Audit::$changed_customer = false;
$cr_good = $cr_run( 71 );
$cr_got  = RW_Portal_Reports::get( 48, '2026-11' );
rw_test( 'report isolation: a new report carries its customer and subscription', array( 1, 0, 0, true ) === $cr_good && array( 'customer' => 71, 'subscription' => 9108 ) === $cr_got['owner'] );
rw_test( 'report isolation: no report while the site and its subscription name different customers', array( 0, 0, 1, false ) === $cr_run( 61 ) );
$cr_moved = $cr_run( 71, static function () {
	RW_Sites::$sites[0]->user_id   = 72;
	$GLOBALS['rw_sub_owner'][9108] = 72;
} );
$cr_half  = $cr_run( 71, static function () {
	$GLOBALS['rw_sub_owner'][9108] = 72;
} );
rw_test( 'report isolation: a change while the figures are being fetched stores nothing', array( 0, 0, 1, false ) === $cr_moved && array( 0, 0, 1, false ) === $cr_half );
$cr_order = array();
update_option( RW_Portal_Reports::EMAIL_OPTION, '1' );
update_option( 'rw_site_contact_of_48', 71 );
$GLOBALS['rw_mail']      = array();
$cr_mail_fail0           = isset( $GLOBALS['rw_mail_fail'] ) ? $GLOBALS['rw_mail_fail'] : null;
$GLOBALS['rw_mail_fail'] = false;
RW_DB::$refuse_once      = true;
$cr_order[]              = $cr_run( 71 );
RW_DB::$refuse_once      = false;
$cr_order[]              = count( $GLOBALS['rw_mail'] );
rw_test( 'report isolation: a report that was not stored is not counted or emailed', array( array( 0, 1, 0, false ), 0 ) === $cr_order );
$cr_theirs = null;
$cr_race   = $cr_run( 71, static function () use ( $cr_mk, $cr_site8, &$cr_theirs ) { // Another request finishes first, for another customer.
	$cr_mk( $cr_site8, '2026-11', 72 );
	$cr_theirs = RW_Portal_Reports::get( 48, '2026-11' );
} );
rw_test( 'report isolation: a month that already has a report keeps it, and no email goes out', array( 0, 1, 0, true ) === $cr_race && $cr_theirs === RW_Portal_Reports::get( 48, '2026-11' ) && array() === $GLOBALS['rw_mail'] );
$cr_run( 71 );
$cr_ok_mail = count( $GLOBALS['rw_mail'] );
$cr_mine    = RW_Portal_Reports::get( 48, '2026-11' );
$cr_stale   = clone RW_Sites::$sites[0];
$cr_sends   = array();
foreach ( array( array( 71, 72 ), array( 72, 72 ) ) as $cr_now_owner ) {
	RW_Sites::$sites[0]->user_id   = $cr_now_owner[0];
	$GLOBALS['rw_sub_owner'][9108] = $cr_now_owner[1];
	$cr_sends[]                    = RW_Portal_Reports::maybe_email( $cr_stale, $cr_mine );
}
rw_test( "report isolation: a report is emailed once, and never after the site or its subscription has moved", 1 === $cr_ok_mail && array( false, false ) === $cr_sends && 1 === count( $GLOBALS['rw_mail'] ) );
delete_option( RW_Portal_Reports::EMAIL_OPTION );
$GLOBALS['rw_mail']      = array();
$GLOBALS['rw_mail_fail'] = $cr_mail_fail0;
$cr_part = array();
foreach ( array( true, null ) as $cr_state ) {
	RW_Audit::$changed_customer = $cr_state;
	$cr_part[]                  = $cr_run( 71 );
}
RW_Audit::$changed_customer = false;
rw_test( 'report isolation: no report for a month the site changed customer in, or when that cannot be read', array( array( 0, 0, 1, false ), array( 0, 0, 1, false ) ) === $cr_part );
$GLOBALS['rw_sub_owner'] = array( 9108 => 72, 9101 => 61 );
update_option( 'rw_site_contact_of_4', 61 );
rw_test( 'report isolation: no customer email while the two disagree or the subscription cannot be read', '' === RW_Maintenance_Emails::recipient_for( $cr_site8 ) && '' === RW_Maintenance_Emails::recipient_for( (object) array_merge( (array) $cr_site8, array( 'subscription_id' => 9199 ) ) ) && 'owner@client.example.com' === RW_Maintenance_Emails::recipient_for( $cr_site ) );
RW_Sites::$sites = $cr_keep_sites;
update_option( 'rw_portal_maint_url', $cr_maint_url );
update_option( 'rw_portal_maint_secret', $cr_maint_key );
$GLOBALS['rw_sub_owner'] = array( 9101 => 61 );
$GLOBALS['rw_filters']['rw_portal_report_tickets'] = $cr_tickets();

// Email: off by default; a summary and a link, branded, no MainWP.
$GLOBALS['rw_mail']      = array();
$cr_mail_fail            = isset( $GLOBALS['rw_mail_fail'] ) ? $GLOBALS['rw_mail_fail'] : null;
$GLOBALS['rw_mail_fail'] = false;
delete_option( RW_Portal_Reports::EMAIL_OPTION );
rw_test( 'P3-08 the monthly email is off by default (Pro Reports still runs)', false === RW_Portal_Reports::maybe_email( $cr_site, $cr_report ) && array() === $GLOBALS['rw_mail'] );
update_option( RW_Portal_Reports::EMAIL_OPTION, '1' );
update_user_meta( 61, RW_Agency_Branding::ENABLED_META, '1' );
update_user_meta( 61, RW_Agency_Branding::PROFILE_META, array( 'name' => 'Acme Web', 'support_name' => 'Acme Support' ) );
$cr_branded = RW_Portal_Reports::compose( $cr_site, '2026-11', $cr_tz, $cr_data, $cr_t, $cr_now );
$cr_branded['owner'] = $cr_report['owner'];
RW_Sites::$sites     = array( $cr_site );
$cr_sent             = RW_Portal_Reports::maybe_email( $cr_site, $cr_branded );
RW_Sites::$sites     = $cr_keep_sites;
$cr_mail    = isset( $GLOBALS['rw_mail'][0] ) ? $GLOBALS['rw_mail'][0] : array();
rw_test( 'P3-08 turned on, the email has a summary and a link, signed by the agency, no attachment', true === $cr_sent && 'owner@client.example.com' === $cr_mail['to'] && 'November 2026 report for client.example.com' === $cr_mail['subject'] && false !== strpos( $cr_mail['message'], 'Uptime: ' ) && false !== strpos( $cr_mail['message'], 'rw_report=2026-11' ) && false !== strpos( $cr_mail['message'], 'Acme Support' ) && false === strpos( $cr_mail['message'], 'ReactWoo' ) && false === stripos( $cr_mail['message'], 'mainwp' ) && false === strpos( $cr_mail['message'], 'Not measured yet' ) && 'Acme Web' === $cr_branded['brand']['name'] );
update_user_meta( 61, RW_Agency_Branding::ENABLED_META, '' );
delete_option( RW_Portal_Reports::EMAIL_OPTION );
$GLOBALS['rw_mail']      = array();
$GLOBALS['rw_mail_fail'] = $cr_mail_fail;
unset( $GLOBALS['rw_sub_owner'] );

// Contact details left behind by a change nobody recorded.
$rw_left = (object) array( 'id' => 77, 'user_id' => 77, 'subscription_id' => 9177, 'status' => 'connected', 'site_url' => 'https://left.example.com', 'report_enabled' => 1 );
$rw_kept = array( RW_Sites::$sites, get_option( 'rw_portal_maint_url' ), get_option( 'rw_portal_maint_secret' ), RW_Audit::$only_customer );
update_option( 'rw_portal_maint_url', 'https://maint.example.com' );
update_option( 'rw_portal_maint_secret', 'test-secret' );
RW_Audit::$only_customer = false;
foreach ( array( 'known to be another customer\'s' => 8, 'of unknown origin' => 0 ) as $rw_case => $rw_of ) {
	RW_Sites::$sites = array( clone $rw_left );
	foreach ( array( 'client_name' => 'Old Customer', 'client_email' => 'old@old-customer.example.com', 'report_email' => 'reports@old-customer.example.com' ) as $rw_k => $rw_v ) {
		RW_Sites::$sites[0]->$rw_k = $rw_v;
	}
	update_option( 'rw_site_contact_of_' . $rw_left->id, $rw_of );
	$rw_to                  = RW_Maintenance_Emails::recipient_for( RW_Sites::$sites[0] );
	$GLOBALS['rw_requests'] = array();
	RW_Maint_Client::enroll_site( RW_Sites::$sites[0] );
	$rw_sent = end( $GLOBALS['rw_requests'] );
	rw_test( "contact details {$rw_case} are not used for email or sent to the hub", 'ada@example.com' === $rw_to && false !== strpos( $rw_sent['args']['body'], 'ada@example.com' ) && false === strpos( $rw_sent['args']['body'], 'old-customer' ) && false === strpos( $rw_sent['args']['body'], 'Old Customer' ) );
	RW_Portal_Identity_Sync::handle_profile_update( 77 );
	rw_test( "and a profile update replaces contact details {$rw_case}", 'ada@example.com' === RW_Sites::$sites[0]->report_email && 'ada@example.com' === RW_Sites::$sites[0]->client_email );
	RW_Sites::$sites[0]->report_email = 'chosen@example.com';
	rw_test( "after which the customer's own choice is used again ({$rw_case})", 'chosen@example.com' === RW_Maintenance_Emails::recipient_for( RW_Sites::$sites[0] ) );
}
RW_Sites::$sites = $rw_kept[0];
update_option( 'rw_portal_maint_url', $rw_kept[1] );
update_option( 'rw_portal_maint_secret', $rw_kept[2] );
RW_Audit::$only_customer = $rw_kept[3];

// Templates: page and print page, escaped, sourced, no MainWP.
$rw_report = $cr_v;
ob_start();
include __DIR__ . '/../reactwoo-support-portal/templates/partials/monthly-report.php';
$cr_page = (string) ob_get_clean();
ob_start();
include __DIR__ . '/../reactwoo-support-portal/templates/report-print.php';
$cr_print = (string) ob_get_clean();
unset( $rw_report );

// Decision 5: agency reports carry no ReactWoo attribution, keep the
// Wordfence data attribution, and name a subdirectory site by its path.
$cr_sub        = (object) array( 'id' => 4, 'user_id' => 61, 'subscription_id' => 9101, 'status' => 'connected', 'site_url' => 'https://client.example.com/shop/', 'report_email' => 'owner@client.example.com' );
$cr_old_hub    = $cr_data;
$cr_old_hub['uptime']['source'] = 'ReactWoo uptime checks (every 5 minutes), hub monitoring'; // A hub still on the previous bridge.
update_user_meta( 61, RW_Agency_Branding::ENABLED_META, '1' );
update_user_meta( 61, RW_Agency_Branding::PROFILE_META, array( 'name' => 'Acme Web', 'support_name' => 'Acme Support' ) );
$cr_agency     = RW_Portal_Reports::compose( $cr_sub, '2026-11', $cr_tz, $cr_old_hub, RW_Portal_Reports::tickets( 4, $cr_from, $cr_to, 61 ), $cr_now );
rw_contract_sample( 'report.v1', 'agency-subdirectory', $cr_agency );
$rw_report     = RW_Portal_Reports::view( $cr_agency );
ob_start();
include __DIR__ . '/../reactwoo-support-portal/templates/partials/monthly-report.php';
$cr_apage = (string) ob_get_clean();
ob_start();
include __DIR__ . '/../reactwoo-support-portal/templates/report-print.php';
$cr_aprint = (string) ob_get_clean();
unset( $rw_report );
rw_test( 'D5 an agency report names no ReactWoo source, even from a hub on the previous bridge', 'Acme Web' === $cr_agency['brand']['name'] && false === stripos( $cr_apage, 'reactwoo' ) && false === stripos( $cr_aprint, 'reactwoo' ) && false !== strpos( $cr_apage, 'Source: uptime checks (every 5 minutes), hub monitoring.' ) && false !== strpos( $cr_apage, 'Source: support tickets' ) );
rw_test( 'D5 the Wordfence data attribution is kept', false !== strpos( $cr_apage, 'Vulnerability data: Wordfence Intelligence.' ) );
rw_test( 'D5 a subdirectory site is named by host and path', '/shop' === $cr_agency['site']['path'] && false !== strpos( $cr_aprint, '<title>November 2026 report for client.example.com/shop</title>' ) && '' === RW_Portal_Reports::site_path( 'https://client.example.com' ) && '' === RW_Portal_Reports::site_path( 'https://client.example.com/' ) && '/a/b' === RW_Portal_Reports::site_path( 'https://x.test/a/b/' ) );
rw_test( 'D5 the hub bridge sends a neutral uptime source', false === strpos( (string) file_get_contents( __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-report.php' ), "'ReactWoo uptime checks" ) );
update_user_meta( 61, RW_Agency_Branding::ENABLED_META, '' );
rw_test( 'P3-08 the report page shows figures with sources, escaped, with a print link and no MainWP', false !== strpos( $cr_page, 'id="rw-maint-report"' ) && false !== strpos( $cr_page, 'Contact Form 7 &lt;= 5.3.1' ) && false !== strpos( $cr_page, 'Source: uptime checks' ) && false !== strpos( $cr_page, 'rw_report_print=1' ) && false === stripos( $cr_page, 'mainwp' ) );
rw_test( 'P3-08 the print page is a whole page that prints cleanly', 0 === strpos( $cr_print, '<!DOCTYPE html>' ) && false !== strpos( $cr_print, '@media print' ) && false !== strpos( $cr_print, '<title>November 2026 report for client.example.com</title>' ) && false !== strpos( $cr_print, 'Next steps' ) && false === stripos( $cr_print, 'mainwp' ) );
$cr_dash = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/templates/account-dashboard.php' );
rw_test( 'P3-08 the dashboard lists monthly reports and shows the one asked for', false !== strpos( $cr_dash, 'Monthly reports' ) && false !== strpos( $cr_dash, "include RW_PORTAL_DIR . 'templates/partials/monthly-report.php';" ) );

$GLOBALS['rw_filters'] = $cr_filters;
