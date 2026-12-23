<?php
/**
 * H2 (security review P0): alert persistence and recurrence.
 *
 * - An unchanged finding never alerts twice, even when its stored copy has
 *   lost the alerted flag.
 * - A finding that returns after it was resolved files new work in Flow,
 *   linked to the previous incident, instead of returning the closed one.
 * - One site's records never affect another's.
 *
 * Uses the fixtures from tests/vulnerabilities.php ($vu_cf7_scan, $vu_prod).
 */

require_once __DIR__ . '/../reactwoo-support-portal/includes/class-rw-hub-events.php';

$h2_f = static function ( $site, $score = 8.1, array $extra = array() ) {
	return array_merge(
		array(
			'site'     => $site,
			'vuln_id'  => 'cf7-2020-35489',
			'type'     => 'plugin',
			'slug'     => 'contact-form-7',
			'version'  => '5.3.1',
			'title'    => 'Contact Form 7 <= 5.3.1 - Arbitrary File Upload',
			'score'    => $score,
			'rating'   => 'High',
			'cve'      => 'CVE-2020-35489',
			'fixed_in' => '5.3.2',
		),
		$extra
	);
};
$h2_k      = static function ( $site ) {
	return $site . '|cf7-2020-35489|plugin:contact-form-7';
};
$h2_now    = 1800000000;
$h2_legacy = 'hub:vuln_found:4:' . substr( hash( 'sha256', 'cf7-2020-35489|plugin:contact-form-7' ), 0, 16 );

// Pure ledger decisions.
$h2_p1 = RW_Maint_Vulnerabilities::plan_alerts( array(), array(), array( $h2_k( 4 ) => $h2_f( 4 ) ), array(), $h2_now );
rw_test( 'H2 a first high finding alerts once, under the key used since P3-07', 1 === count( $h2_p1['send'] ) && 1 === $h2_p1['send'][0]['occurrence'] && '' === $h2_p1['send'][0]['previous'] && $h2_legacy === $h2_p1['ledger'][ $h2_k( 4 ) ]['dedupe_key'] && true === $h2_p1['after'][ $h2_k( 4 ) ]['alerted'] && true === $h2_p1['ledger'][ $h2_k( 4 ) ]['open'] );

$h2_lost = RW_Maint_Vulnerabilities::plan_alerts( $h2_p1['ledger'], array( $h2_k( 4 ) => $h2_f( 4 ) ), array( $h2_k( 4 ) => $h2_f( 4 ) ), array(), $h2_now + 1800 );
rw_test( 'H2 an unchanged finding that lost its alerted flag does not alert again, and gets the flag back', array() === $h2_lost['send'] && true === $h2_lost['after'][ $h2_k( 4 ) ]['alerted'] && $h2_p1['ledger'] === $h2_lost['ledger'] );

$h2_crit = RW_Maint_Vulnerabilities::plan_alerts( $h2_p1['ledger'], array(), array( $h2_k( 4 ) => $h2_f( 4, 9.8 ) ), array(), $h2_now + 3600 );
rw_test( 'H2 a score change on an open finding is not a new alert', array() === $h2_crit['send'] );

$h2_mig = RW_Maint_Vulnerabilities::plan_alerts( array(), array( $h2_k( 4 ) => $h2_f( 4, 8.1, array( 'alerted' => true ) ) ), array( $h2_k( 4 ) => $h2_f( 4 ) ), array(), $h2_now );
rw_test( 'H2 a finding alerted before the ledger existed is recorded, not resent', array() === $h2_mig['send'] && $h2_legacy === $h2_mig['ledger'][ $h2_k( 4 ) ]['dedupe_key'] && 1 === $h2_mig['ledger'][ $h2_k( 4 ) ]['occurrence'] );

$h2_res = RW_Maint_Vulnerabilities::plan_alerts( $h2_p1['ledger'], array( $h2_k( 4 ) => $h2_f( 4 ) ), array(), array( $h2_k( 4 ) => $h2_f( 4 ) ), $h2_now + 86400 );
rw_test( 'H2 resolving a finding closes its record', false === $h2_res['ledger'][ $h2_k( 4 ) ]['open'] && $h2_now + 86400 === $h2_res['ledger'][ $h2_k( 4 ) ]['resolved_at'] && array() === $h2_res['send'] );

$h2_back = RW_Maint_Vulnerabilities::plan_alerts( $h2_res['ledger'], array(), array( $h2_k( 4 ) => $h2_f( 4 ) ), array(), $h2_now + 2 * 86400 );
$h2_new  = isset( $h2_back['ledger'][ $h2_k( 4 ) ] ) ? $h2_back['ledger'][ $h2_k( 4 ) ] : array();
rw_test( 'H2 a returning finding is occurrence 2 with a new key and the old key as previous', 1 === count( $h2_back['send'] ) && 2 === $h2_back['send'][0]['occurrence'] && $h2_legacy === $h2_back['send'][0]['previous'] && $h2_legacy !== $h2_new['dedupe_key'] && 1 === preg_match( '/^hub:vuln_found:4:[0-9a-f]{16}$/', $h2_new['dedupe_key'] ) && true === $h2_new['open'] );

$h2_back2 = RW_Maint_Vulnerabilities::plan_alerts( $h2_back['ledger'], array(), array( $h2_k( 4 ) => $h2_f( 4 ) ), array(), $h2_now + 3 * 86400 );
rw_test( 'H2 the returned finding, unchanged, does not alert a third time', array() === $h2_back2['send'] );

$h2_low = RW_Maint_Vulnerabilities::plan_alerts( $h2_res['ledger'], array(), array( $h2_k( 4 ) => $h2_f( 4, 5.0 ) ), array(), $h2_now + 2 * 86400 );
rw_test( 'H2 a returning finding below the alert score files nothing and leaves the record closed', array() === $h2_low['send'] && false === $h2_low['ledger'][ $h2_k( 4 ) ]['open'] && ! isset( $h2_low['after'][ $h2_k( 4 ) ]['alerted'] ) );

// Site isolation: the same vulnerability on two sites.
$h2_two  = RW_Maint_Vulnerabilities::plan_alerts( array(), array(), array( $h2_k( 4 ) => $h2_f( 4 ), $h2_k( 7 ) => $h2_f( 7 ) ), array(), $h2_now );
$h2_iso  = RW_Maint_Vulnerabilities::plan_alerts( $h2_two['ledger'], array(), array( $h2_k( 7 ) => $h2_f( 7 ) ), array( $h2_k( 4 ) => $h2_f( 4 ) ), $h2_now + 60 );
$h2_iso2 = RW_Maint_Vulnerabilities::plan_alerts( $h2_iso['ledger'], array(), array( $h2_k( 4 ) => $h2_f( 4 ), $h2_k( 7 ) => $h2_f( 7 ) ), array(), $h2_now + 120 );
rw_test( 'H2 each site has its own alert and key', 2 === count( $h2_two['send'] ) && $h2_two['ledger'][ $h2_k( 4 ) ]['dedupe_key'] !== $h2_two['ledger'][ $h2_k( 7 ) ]['dedupe_key'] && 0 === strpos( $h2_two['ledger'][ $h2_k( 7 ) ]['dedupe_key'], 'hub:vuln_found:7:' ) );
rw_test( 'H2 resolving on one site leaves the other open and silent', true === $h2_iso['ledger'][ $h2_k( 7 ) ]['open'] && array() === $h2_iso['send'] && 1 === count( $h2_iso2['send'] ) && 4 === (int) $h2_iso2['send'][0]['finding']['site'] && 0 === strpos( $h2_iso2['send'][0]['previous'], 'hub:vuln_found:4:' ) );

$h2_old   = $h2_res['ledger'];
$h2_prune = RW_Maint_Vulnerabilities::plan_alerts( $h2_old, array(), array(), array(), $h2_now + 86400 + RW_Maint_Vulnerabilities::ALERTS_KEEP + 1 );
$h2_keep  = RW_Maint_Vulnerabilities::plan_alerts( $h2_p1['ledger'], array(), array(), array(), $h2_now + RW_Maint_Vulnerabilities::ALERTS_KEEP + 10 );
rw_test( 'H2 closed records are dropped after 400 days; open ones are kept', array() === $h2_prune['ledger'] && isset( $h2_keep['ledger'][ $h2_k( 4 ) ] ) );

// The event.
$h2_saved_filters = isset( $GLOBALS['rw_filters'] ) ? $GLOBALS['rw_filters'] : array();
$h2_saved_options = isset( $GLOBALS['rw_options'] ) ? $GLOBALS['rw_options'] : array();
$h2_posted        = array();
$GLOBALS['rw_filters']['rw_maint_events_post'] = static function () use ( &$h2_posted ) {
	return static function ( $route, $body ) use ( &$h2_posted ) {
		unset( $route );
		$h2_posted[] = $body;
		return array( 'received' => true );
	};
};
RW_Maint_Events::vuln_found( $h2_f( 4 ), 2, $h2_legacy );
RW_Maint_Events::vuln_found( $h2_f( 4 ), 2, 'hub:vuln_found:7:0123456789abcdef' );
RW_Maint_Events::vuln_found( $h2_f( 4 ) );
$h2_ev = $h2_posted[0];
rw_contract_sample( 'event.v1', 'vuln-found-recurrence', $h2_ev );
rw_test( 'H2 a recurrence event carries its occurrence and the previous key', 2 === $h2_ev['details']['occurrence'] && $h2_legacy === $h2_ev['details']['previous_dedupe_key'] && $h2_ev['dedupe_key'] === $h2_back['ledger'][ $h2_k( 4 ) ]['dedupe_key'] );
rw_test( 'H2 a previous key for another site is never sent', ! isset( $h2_posted[1]['details']['previous_dedupe_key'] ) && 2 === $h2_posted[1]['details']['occurrence'] );
rw_test( 'H2 a first-time event is unchanged from P3-07', $h2_legacy === $h2_posted[2]['dedupe_key'] && ! isset( $h2_posted[2]['details']['occurrence'] ) && ! isset( $h2_posted[2]['details']['previous_dedupe_key'] ) );

// Whole runs: found, fixed (legitimately), back again.
$h2_dir = sys_get_temp_dir() . '/rw-h2-' . bin2hex( random_bytes( 4 ) );
mkdir( $h2_dir, 0700, true );
file_put_contents( $h2_dir . '/wfi-scanner-feed.json', json_encode( array( 'cf7-2020-35489' => $vu_cf7_scan ) ) );
file_put_contents( $h2_dir . '/wfi-production-feed.json', json_encode( array( 'cf7-2020-35489' => $vu_prod ) ) );
$GLOBALS['rw_filters']['rw_maint_vuln_dir'] = static function () use ( $h2_dir ) {
	return $h2_dir;
};
unset( $GLOBALS['rw_filters']['rw_maint_vuln_inventory'] );
$h2_cf7_version = '5.3.1';
$GLOBALS['rw_filters']['rw_maint_vuln_inventory_report'] = static function () use ( &$h2_cf7_version ) {
	return array(
		'installs' => array( 'plugin:contact-form-7' => array( array( 'site' => 4, 'version' => $h2_cf7_version ) ) ),
		'sites'    => array(
			4 => array(
				'state'     => 'complete',
				'collected' => array( 'plugin' => true, 'theme' => true, 'core' => true ),
				'unknown'   => array( 'plugin' => array(), 'theme' => array() ),
				'synced_at' => time(),
			),
		),
	);
};
$h2_run = static function () {
	$GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::FEED_META ] = array( 'fetched' => time() - 60, 'production_fetched' => time() - 60 );
	return RW_Maint_Vulnerabilities::run();
};
unset( $GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::FINDINGS ], $GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::STATUS ], $GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::ALERTS ], $GLOBALS['rw_options'][ RW_Maint_Events::OUTBOX ] );
$h2_posted = array();
$h2_run();
$h2_run();
$h2_after_two = count( $h2_posted );
// Simulate a stored copy that lost the flag.
$h2_stored = get_option( RW_Maint_Vulnerabilities::FINDINGS );
unset( $h2_stored[ $h2_k( 4 ) ]['alerted'] );
update_option( RW_Maint_Vulnerabilities::FINDINGS, $h2_stored );
$h2_run();
rw_test( 'H2 repeated scans and a lost flag send one alert in total', 1 === $h2_after_two && 1 === count( $h2_posted ) );
$h2_cf7_version = '5.3.2';
$h2_fixed       = $h2_run();
$h2_cf7_version = '5.3.1';
$h2_again       = $h2_run();
$h2_run();
rw_test( 'H2 a vulnerability that returns after a fix files one new, linked alert', 1 === (int) $h2_fixed['resolved'] && 1 === (int) $h2_again['alerted'] && 2 === count( $h2_posted ) && 2 === $h2_posted[1]['details']['occurrence'] && $h2_posted[0]['dedupe_key'] === $h2_posted[1]['details']['previous_dedupe_key'] && $h2_posted[0]['dedupe_key'] !== $h2_posted[1]['dedupe_key'] );
foreach ( glob( $h2_dir . '/*' ) ?: array() as $h2_file ) {
	unlink( $h2_file );
}
@rmdir( $h2_dir );

// Portal: the new incident names the previous one, for the same site only.
$h2_sites        = RW_Sites::$sites;
RW_Sites::$sites = array(
	(object) array( 'id' => 4, 'user_id' => 61, 'subscription_id' => 9101, 'status' => 'connected', 'site_url' => 'https://example.com' ),
	(object) array( 'id' => 7, 'user_id' => 62, 'subscription_id' => 9102, 'status' => 'connected', 'site_url' => 'https://example.org' ),
);
$h2_flow   = array();
$h2_lookup = array();
$GLOBALS['rw_filters']['rw_portal_support_create_item'] = static function () use ( &$h2_flow ) {
	return static function ( $args ) use ( &$h2_flow ) {
		$h2_flow[] = $args;
		return array( 'item_id' => 9100 + count( $h2_flow ), 'created' => true );
	};
};
$GLOBALS['rw_filters']['rw_portal_support_find_item'] = static function () use ( &$h2_lookup, $h2_legacy ) {
	return static function ( $key ) use ( &$h2_lookup, $h2_legacy ) {
		$h2_lookup[] = $key;
		return $h2_legacy === $key ? 9001 : 0;
	};
};
$h2_filed = RW_Hub_Events::file( $h2_ev );
rw_test( 'H2 the portal files the recurrence as new work that names the previous incident', is_array( $h2_filed ) && 'RW-9101' === $h2_filed['reference'] && 'RW-9001' === $h2_filed['previous_reference'] && 0 === strpos( $h2_flow[0]['description'], 'This vulnerability came back after it had been resolved (occurrence 2). Previous incident: RW-9001.' ) && $h2_ev['dedupe_key'] === $h2_flow[0]['dedupe_key'] && 4 === $h2_flow[0]['managed_site_id'] );
$h2_cross = $h2_ev;
$h2_cross['portal_site_id'] = 7;
$h2_cross['dedupe_key']     = 'hub:vuln_found:7:00000000000000aa';
$h2_lookup                  = array();
$h2_x                       = RW_Hub_Events::file( $h2_cross );
rw_test( 'H2 a previous key from another site is never looked up or linked', is_array( $h2_x ) && ! isset( $h2_x['previous_reference'] ) && array() === $h2_lookup && false === strpos( $h2_flow[1]['description'], 'RW-9001' ) );
$h2_first = RW_Hub_Events::file( $h2_posted[0] );
rw_test( 'H2 a first-time vulnerability is filed as before, with no recurrence note', is_array( $h2_first ) && ! isset( $h2_first['previous_reference'] ) && 0 === strpos( $h2_flow[2]['description'], 'A known vulnerability affects' ) );

RW_Sites::$sites       = $h2_sites;
$GLOBALS['rw_filters'] = $h2_saved_filters;
$GLOBALS['rw_options'] = $h2_saved_options;
RW_Audit::$events      = array();
