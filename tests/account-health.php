<?php
/**
 * P3-09: health in My Account (health.v1 from the hub, shown by the portal).
 */
require_once __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-health.php';

$ah_now = 1797933600; // 2026-12-22 10:00 UTC.
$ah_in  = array(
	'checks_enabled' => true,
	'uptime_state'   => array( 'status' => 'up', 'fails' => 0, 'down_since' => 0, 'checked' => $ah_now - 120 ),
	'window'         => null,
	'backup'         => array( 'state' => 'ok', 'source' => 'updraftplus', 'observed_at' => $ah_now - 28800, 'recorded_at' => $ah_now - 28000 ),
	'drill'          => array( 'state' => 'pass', 'source' => 'drill', 'observed_at' => 0, 'recorded_at' => $ah_now - 19 * 86400 ),
	'vuln_findings'  => array(
		array( 'site' => 4, 'type' => 'plugin', 'slug' => 'contact-form-7', 'version' => '5.3.1', 'title' => 'Contact Form 7 <= 5.3.1 - Unrestricted File Upload', 'score' => 8.1, 'rating' => 'High', 'fixed_in' => '5.3.2', 'cve' => 'CVE-2020-35489' ),
		array( 'site' => 4, 'type' => 'plugin', 'slug' => 'old-thing', 'version' => '1.0', 'title' => 'Low issue', 'score' => 4.3, 'rating' => 'Medium', 'fixed_in' => '', 'cve' => '' ),
	),
	'vuln_check'     => array( 'checked_at' => $ah_now - 5400, 'current' => true ),
);
$ah_h = RW_Maint_Health::build( $ah_in, $ah_now );
rw_contract_sample( 'health.v1', 'site', $ah_h );
rw_test( 'P3-09 health.v1: up, backed up, drill passed, with times', 'maint.health/v1' === $ah_h['schema'] && 'up' === $ah_h['uptime']['state'] && '2026-12-22T09:58:00Z' === $ah_h['uptime']['checked_at'] && 'ok' === $ah_h['backup']['state'] && false === $ah_h['backup']['stale'] && 'updraftplus' === $ah_h['backup']['source'] && 'pass' === $ah_h['drill']['state'] && false === $ah_h['drill']['stale'] );
rw_test( 'P3-09 vulnerabilities: counted, high ones counted, worst first', 'found' === $ah_h['vulnerabilities']['state'] && 2 === $ah_h['vulnerabilities']['open'] && 1 === $ah_h['vulnerabilities']['high'] && 8.1 === $ah_h['vulnerabilities']['items'][0]['cvss'] && 'plugin contact-form-7 5.3.1' === $ah_h['vulnerabilities']['items'][0]['component'] );

// Nothing reads as healthy without recent data.
$ah_empty = RW_Maint_Health::build( array(), $ah_now );
rw_contract_sample( 'health.v1', 'no-data', $ah_empty );
rw_test( 'P3-09 no data at all is unknown everywhere, never healthy', 'unknown' === $ah_empty['uptime']['state'] && 'unknown' === $ah_empty['backup']['state'] && 'unknown' === $ah_empty['drill']['state'] && 'unknown' === $ah_empty['vulnerabilities']['state'] && null === $ah_empty['vulnerabilities']['open'] );
$ah_off = RW_Maint_Health::build( array_merge( $ah_in, array( 'checks_enabled' => false ) ), $ah_now );
rw_test( 'P3-09 uptime is unknown when our checks are off, even with an old state', 'unknown' === $ah_off['uptime']['state'] );
$ah_old = RW_Maint_Health::build( array_merge( $ah_in, array( 'uptime_state' => array( 'status' => 'up', 'checked' => $ah_now - 1200 ) ) ), $ah_now );
rw_test( 'P3-09 uptime with no check for over 15 minutes is stale, not up', 'stale' === $ah_old['uptime']['state'] && true === $ah_old['uptime']['stale'] );
$ah_down = RW_Maint_Health::build( array_merge( $ah_in, array( 'uptime_state' => array( 'status' => 'down', 'down_since' => $ah_now - 1800, 'checked' => $ah_now - 60 ), 'window' => array( 'reason' => 'Updates in progress', 'end' => $ah_now + 600 ) ) ), $ah_now );
rw_contract_sample( 'health.v1', 'down-in-window', $ah_down );
rw_test( 'P3-09 down carries when it went down and any maintenance window', 'down' === $ah_down['uptime']['state'] && '2026-12-22T09:30:00Z' === $ah_down['uptime']['down_since'] && 'Updates in progress' === $ah_down['uptime']['maintenance']['reason'] );
$ah_sus = RW_Maint_Health::build( array_merge( $ah_in, array( 'uptime_state' => array( 'status' => 'suspect', 'checked' => $ah_now - 60 ) ) ), $ah_now );
rw_test( 'P3-09 one failed check is marked unconfirmed', 'up' === $ah_sus['uptime']['state'] && true === $ah_sus['uptime']['unconfirmed'] );
$ah_late = RW_Maint_Health::build( array_merge( $ah_in, array( 'backup' => array( 'state' => 'ok', 'source' => 'updraftplus', 'observed_at' => $ah_now - 3 * 86400, 'recorded_at' => $ah_now ), 'drill' => array( 'state' => 'pass', 'recorded_at' => $ah_now - 50 * 86400 ) ) ), $ah_now );
rw_test( 'P3-09 a backup over two days old and a drill over 45 days old are stale', true === $ah_late['backup']['stale'] && true === $ah_late['drill']['stale'] );
$ah_nofind = RW_Maint_Health::build( array_merge( $ah_in, array( 'vuln_findings' => array() ) ), $ah_now );
$ah_nofeed = RW_Maint_Health::build( array_merge( $ah_in, array( 'vuln_findings' => array(), 'vuln_check' => array( 'checked_at' => $ah_now - 5400, 'current' => false ) ) ), $ah_now );
$ah_feedold = RW_Maint_Health::build( array_merge( $ah_in, array( 'vuln_check' => array( 'checked_at' => $ah_now - 5400, 'current' => false ) ) ), $ah_now );
rw_test( 'P3-09 "clear" only on a current check; out-of-date data with no findings stays unknown; known findings still show', 'clear' === $ah_nofind['vulnerabilities']['state'] && 'unknown' === $ah_nofeed['vulnerabilities']['state'] && true === $ah_nofeed['vulnerabilities']['stale'] && 'found' === $ah_feedold['vulnerabilities']['state'] && true === $ah_feedold['vulnerabilities']['stale'] );
$ah_ctl = (string) file_get_contents( __DIR__ . '/../reactwoo-maint-bridge/includes/rest/class-rw-maint-rest-controller.php' );
rw_test( 'P3-09 the hub adds health.v1 to the signed site status as monitoring', false !== strpos( $ah_ctl, "\$snapshot['monitoring'] = class_exists( 'RW_Maint_Health' ) ? RW_Maint_Health::for_site( (int) \$portal_site_id ) : null;" ) );

// Portal.
$ah_view = RW_Portal_Maintenance_Status::present( array( 'monitoring' => $ah_h, 'timezone' => 'Africa/Johannesburg' ) );
$ah_rows = array();
foreach ( $ah_view['monitoring']['rows'] as $ah_r ) {
	$ah_rows[ $ah_r['id'] ] = $ah_r;
}
rw_test( 'P3-09 My Account shows four monitoring rows with last-checked times', true === $ah_view['monitoring']['known'] && array( 'uptime', 'backup', 'drill', 'vulnerabilities' ) === array_keys( $ah_rows ) && 'good' === $ah_rows['uptime']['state'] && 'Online' === $ah_rows['uptime']['headline'] && '22 Dec 2026, 11:58 SAST' === $ah_rows['uptime']['checked'] && 'good' === $ah_rows['backup']['state'] && 'good' === $ah_rows['drill']['state'] );
rw_test( 'P3-09 vulnerabilities are listed with severity, fix and CVE, and credited', 'attention' === $ah_rows['vulnerabilities']['state'] && '2 known vulnerabilities' === $ah_rows['vulnerabilities']['headline'] && 'CVSS 8.1 High' === $ah_view['monitoring']['vulnerabilities'][0]['severity'] && 'Fixed in 5.3.2' === $ah_view['monitoring']['vulnerabilities'][0]['fix'] && 'No fixed version yet' === $ah_view['monitoring']['vulnerabilities'][1]['fix'] && 'Vulnerability data: Wordfence Intelligence' === $ah_view['monitoring']['attribution'] );
rw_test( 'P3-09 the uptime card uses our confirmed checks', 'uptime' === $ah_view['cards'][5]['id'] && 'Online' === $ah_view['cards'][5]['state_label'] && 'good' === $ah_view['cards'][5]['state'] );
rw_test( 'P3-09 open vulnerabilities raise an attention flag', in_array( '2 known vulnerabilities', $ah_view['flags'], true ) );

$ah_blank = RW_Portal_Maintenance_Status::present( array( 'monitoring' => $ah_empty ) );
$ah_good  = 0;
foreach ( $ah_blank['monitoring']['rows'] as $ah_r ) {
	$ah_good += 'good' === $ah_r['state'] ? 1 : 0;
}
rw_test( 'P3-09 with no data nothing is shown as OK', 0 === $ah_good && 'Not checked yet' === $ah_blank['monitoring']['rows'][0]['headline'] && 'No backup recorded' === $ah_blank['monitoring']['rows'][1]['headline'] && 'Not tested yet' === $ah_blank['monitoring']['rows'][2]['headline'] && 'Not checked yet' === $ah_blank['monitoring']['rows'][3]['headline'] && '' === $ah_blank['monitoring']['attribution'] && array() === $ah_blank['flags'] );

$ah_stale = RW_Portal_Maintenance_Status::present( array( 'monitoring' => array_merge( $ah_h, array( 'uptime' => $ah_old['uptime'], 'backup' => $ah_late['backup'], 'drill' => $ah_late['drill'], 'vulnerabilities' => $ah_nofeed['vulnerabilities'] ) ) ) );
$ah_s = array();
foreach ( $ah_stale['monitoring']['rows'] as $ah_r ) {
	$ah_s[ $ah_r['id'] ] = $ah_r;
}
rw_test( 'P3-09 stale results say so and are never OK', 'Out of date' === $ah_s['uptime']['headline'] && 'unknown' === $ah_s['uptime']['state'] && 'Backup overdue' === $ah_s['backup']['headline'] && 'attention' === $ah_s['backup']['state'] && 'Test overdue' === $ah_s['drill']['headline'] && 'unknown' === $ah_s['drill']['state'] && 'Out of date' === $ah_s['vulnerabilities']['headline'] && 'unknown' === $ah_s['vulnerabilities']['state'] && in_array( 'Backup overdue', $ah_stale['flags'], true ) );

$ah_dv = RW_Portal_Maintenance_Status::present( array( 'monitoring' => $ah_down, 'timezone' => 'UTC' ) );
rw_test( 'P3-09 offline shows since when, the maintenance window, and a flag', 'Offline' === $ah_dv['monitoring']['rows'][0]['headline'] && false !== strpos( $ah_dv['monitoring']['rows'][0]['detail'], 'Offline since 22 Dec 2026, 09:30' ) && false !== strpos( $ah_dv['monitoring']['rows'][0]['detail'], 'Maintenance in progress (Updates in progress)' ) && in_array( 'Website offline', $ah_dv['flags'], true ) && 'Offline' === $ah_dv['summary']['uptime_label'] && 'attention' === $ah_dv['summary']['uptime_state'] );

$ah_fail = RW_Maint_Health::build( array_merge( $ah_in, array( 'backup' => array( 'state' => 'failed', 'source' => 'updraftplus', 'observed_at' => $ah_now - 3600, 'recorded_at' => $ah_now ), 'drill' => array( 'state' => 'fail', 'recorded_at' => $ah_now - 86400 ) ) ), $ah_now );
$ah_fv   = RW_Portal_Maintenance_Status::present( array( 'monitoring' => $ah_fail, 'backups' => array( 'last' => array( 'status' => 'failed' ) ) ) );
$ah_fv2  = RW_Portal_Maintenance_Status::present( array( 'monitoring' => $ah_fail ) );
rw_test( 'P3-09 a failed offsite backup and a failed restore test are flagged, without repeating an existing backup flag', in_array( 'Restore test failed', $ah_fv['flags'], true ) && ! in_array( 'Offsite backup failed', $ah_fv['flags'], true ) && in_array( 'Last backup failed', $ah_fv['flags'], true ) && in_array( 'Offsite backup failed', $ah_fv2['flags'], true ) );

$ah_legacy = RW_Portal_Maintenance_Status::present( array( 'uptime' => array( 'monitored' => true, 'status' => 'up', 'checked_at' => '2026-12-22T09:58:00Z' ) ) );
rw_test( 'P3-09 a hub without health.v1 keeps the earlier view', false === $ah_legacy['monitoring']['known'] && 'Online' === $ah_legacy['cards'][5]['state_label'] );

// Template: escaped, credited, no MainWP.
$maintenance = $ah_view;
ob_start();
include __DIR__ . '/../reactwoo-support-portal/templates/partials/maintenance-status.php';
$ah_html = (string) ob_get_clean();
rw_test( 'P3-09 the dashboard shows the monitoring section, escaped and credited, with no MainWP', false !== strpos( $ah_html, 'id="rw-maint-monitoring-title"' ) && false !== strpos( $ah_html, 'Contact Form 7 &lt;= 5.3.1' ) && false !== strpos( $ah_html, 'Vulnerability data: Wordfence Intelligence' ) && false !== strpos( $ah_html, 'Last checked 22 Dec 2026, 11:58 SAST' ) && false === stripos( $ah_html, 'mainwp' ) );
unset( $maintenance );
$rw_sites = RW_Portal_Account::site_index_cards( array( array( 'view' => array( 'state' => 'connected', 'subscription_id' => 5, 'maintenance' => $ah_dv ) ) ) );
rw_test( 'P3-09 the sites list shows uptime per site, flagged when offline', 'Offline' === $rw_sites[0]['uptime'] && true === $rw_sites[0]['uptime_attention'] );
ob_start();
include __DIR__ . '/../reactwoo-support-portal/templates/account-sites.php';
$ah_list = (string) ob_get_clean();
unset( $rw_sites );
rw_test( 'P3-09 the sites list template renders the uptime line', false !== strpos( $ah_list, '<dt>Uptime</dt>' ) && false !== strpos( $ah_list, 'Offline' ) );
