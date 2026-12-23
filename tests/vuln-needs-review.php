<?php
/**
 * H3 (security review P0): vulnerabilities with no CVSS score are classed
 * needs_review. They stay visible and file one medium-priority review item.
 * They are never treated as critical, and never silently ignored.
 *
 * Uses the fixtures from tests/vulnerabilities.php ($vu_cf7_scan).
 */

$h3_f = static function ( $site, $score, array $extra = array() ) {
	return array_merge(
		array(
			'site'     => $site,
			'vuln_id'  => 'cf7-2020-35489',
			'type'     => 'plugin',
			'slug'     => 'contact-form-7',
			'version'  => '5.3.1',
			'title'    => 'Contact Form 7 <= 5.3.1 - Arbitrary File Upload',
			'score'    => $score,
			'rating'   => null === $score ? '' : 'High',
			'cve'      => 'CVE-2020-35489',
			'fixed_in' => '5.3.2',
		),
		$extra
	);
};
$h3_k   = '4|cf7-2020-35489|plugin:contact-form-7';
$h3_now = 1800000000;

rw_test( 'H3 classification: alert, monitor, needs_review', 'alert' === RW_Maint_Vulnerabilities::classify( $h3_f( 4, 7.0 ) ) && 'monitor' === RW_Maint_Vulnerabilities::classify( $h3_f( 4, 6.9 ) ) && 'needs_review' === RW_Maint_Vulnerabilities::classify( $h3_f( 4, null ) ) && 'needs_review' === RW_Maint_Vulnerabilities::classify( $h3_f( 4, 'n/a' ) ) );
rw_test( 'H3 an unscored finding is never an alert (not critical by default)', false === RW_Maint_Vulnerabilities::alerts( $h3_f( 4, null ) ) );
rw_test( 'H3 review is due once the production feed confirmed no score, or after 24 hours', RW_Maint_Vulnerabilities::review_due( $h3_f( 4, null, array( 'unscored_confirmed' => true ) ), $h3_now ) && ! RW_Maint_Vulnerabilities::review_due( $h3_f( 4, null, array( 'unscored_since' => $h3_now - 3600 ) ), $h3_now ) && RW_Maint_Vulnerabilities::review_due( $h3_f( 4, null, array( 'unscored_since' => $h3_now - 86400 ) ), $h3_now ) && ! RW_Maint_Vulnerabilities::review_due( $h3_f( 4, 8.1, array( 'unscored_confirmed' => true ) ), $h3_now ) );

$h3_p = RW_Maint_Vulnerabilities::plan_alerts( array(), array(), array( $h3_k => $h3_f( 4, null, array( 'unscored_confirmed' => true ) ) ), array(), $h3_now );
rw_test( 'H3 a confirmed unscored finding files one review item and no vulnerability alert', 1 === count( $h3_p['send'] ) && 'vuln_needs_review' === $h3_p['send'][0]['type'] && isset( $h3_p['ledger'][ 'review|' . $h3_k ] ) && ! isset( $h3_p['ledger'][ $h3_k ] ) && ! isset( $h3_p['after'][ $h3_k ]['alerted'] ) );
$h3_p2 = RW_Maint_Vulnerabilities::plan_alerts( $h3_p['ledger'], array(), array( $h3_k => $h3_f( 4, null, array( 'unscored_confirmed' => true ) ) ), array(), $h3_now + 1800 );
rw_test( 'H3 an unchanged unscored finding is not filed twice', array() === $h3_p2['send'] );
$h3_p3 = RW_Maint_Vulnerabilities::plan_alerts( $h3_p2['ledger'], array(), array( $h3_k => $h3_f( 4, 9.8 ) ), array(), $h3_now + 3600 );
rw_test( 'H3 when it is later scored high, it alerts as a vulnerability as well', 1 === count( $h3_p3['send'] ) && 'vuln_found' === $h3_p3['send'][0]['type'] && true === $h3_p3['ledger'][ 'review|' . $h3_k ]['open'] );
$h3_p4 = RW_Maint_Vulnerabilities::plan_alerts( $h3_p2['ledger'], array(), array(), array( $h3_k => $h3_f( 4, null ) ), $h3_now + 7200 );
$h3_p5 = RW_Maint_Vulnerabilities::plan_alerts( $h3_p4['ledger'], array(), array( $h3_k => $h3_f( 4, null, array( 'unscored_confirmed' => true ) ) ), array(), $h3_now + 9000 );
rw_test( 'H3 resolving closes the review record; a return is a new, linked review', false === $h3_p4['ledger'][ 'review|' . $h3_k ]['open'] && 1 === count( $h3_p5['send'] ) && 2 === $h3_p5['send'][0]['occurrence'] && $h3_p['ledger'][ 'review|' . $h3_k ]['dedupe_key'] === $h3_p5['send'][0]['previous'] );
$h3_low = RW_Maint_Vulnerabilities::plan_alerts( array(), array(), array( $h3_k => $h3_f( 4, 5.0, array( 'unscored_confirmed' => true ) ) ), array(), $h3_now );
rw_test( 'H3 a scored low finding files nothing', array() === $h3_low['send'] );

$h3_co = RW_Maint_Vulnerabilities::carry_over( array( $h3_k => $h3_f( 4, null, array( 'unscored_since' => $h3_now - 90000, 'unscored_confirmed' => true ) ) ), array( $h3_k => $h3_f( 4, null, array( 'unscored_since' => $h3_now ) ) ) );
$h3_sc = RW_Maint_Vulnerabilities::carry_over( array( $h3_k => $h3_f( 4, 8.1 ) ), array( $h3_k => $h3_f( 4, null, array( 'unscored_since' => $h3_now ) ) ) );
rw_test( 'H3 carry-over keeps when it first went unscored, and drops it once a score is known', $h3_now - 90000 === $h3_co[ $h3_k ]['unscored_since'] && true === $h3_co[ $h3_k ]['unscored_confirmed'] && 8.1 === $h3_sc[ $h3_k ]['score'] && ! isset( $h3_sc[ $h3_k ]['unscored_since'] ) );

// The event.
$h3_saved_filters = isset( $GLOBALS['rw_filters'] ) ? $GLOBALS['rw_filters'] : array();
$h3_saved_options = isset( $GLOBALS['rw_options'] ) ? $GLOBALS['rw_options'] : array();
$h3_posted        = array();
$GLOBALS['rw_filters']['rw_maint_events_post'] = static function () use ( &$h3_posted ) {
	return static function ( $route, $body ) use ( &$h3_posted ) {
		unset( $route );
		$h3_posted[] = $body;
		return array( 'received' => true );
	};
};
RW_Maint_Events::vuln_needs_review( $h3_f( 4, null ) );
$h3_ev = $h3_posted[0];
rw_contract_sample( 'event.v1', 'vuln-needs-review', $h3_ev );
rw_test( 'H3 the review event has its own key, no score, and the fix', 'vuln_needs_review' === $h3_ev['type'] && null === $h3_ev['details']['cvss'] && '5.3.2' === $h3_ev['details']['fixed_in'] && $h3_ev['dedupe_key'] === $h3_p['ledger'][ 'review|' . $h3_k ]['dedupe_key'] && $h3_ev['dedupe_key'] !== RW_Maint_Events::dedupe_key( 'vuln_found', 4, RW_Maint_Events::vuln_marker( $h3_f( 4, null ) ) ) );

// Whole runs: a production feed without a score for the vulnerability.
$h3_dir = sys_get_temp_dir() . '/rw-h3-' . bin2hex( random_bytes( 4 ) );
mkdir( $h3_dir, 0700, true );
$GLOBALS['rw_filters']['rw_maint_vuln_dir'] = static function () use ( $h3_dir ) {
	return $h3_dir;
};
unset( $GLOBALS['rw_filters']['rw_maint_vuln_inventory'] );
$GLOBALS['rw_filters']['rw_maint_vuln_inventory_report'] = static function () {
	return array(
		'installs' => array( 'plugin:contact-form-7' => array( array( 'site' => 4, 'version' => '5.3.1' ) ) ),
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
$h3_scan = json_encode( array( 'cf7-2020-35489' => $vu_cf7_scan ) );
$h3_run  = static function ( $prod_json ) use ( $h3_dir, $h3_scan ) {
	file_put_contents( $h3_dir . '/wfi-scanner-feed.json', $h3_scan );
	if ( null === $prod_json ) {
		@unlink( $h3_dir . '/wfi-production-feed.json' );
	} else {
		file_put_contents( $h3_dir . '/wfi-production-feed.json', $prod_json );
	}
	$GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::FEED_META ] = array( 'fetched' => time() - 60, 'production_fetched' => time() - 60 );
	return RW_Maint_Vulnerabilities::run();
};
$h3_clear = static function () use ( &$h3_posted ) {
	unset( $GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::FINDINGS ], $GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::STATUS ], $GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::ALERTS ], $GLOBALS['rw_options'][ RW_Maint_Events::OUTBOX ] );
	$h3_posted = array();
};
$h3_unscored_prod = json_encode( array( 'cf7-2020-35489' => array( 'id' => 'cf7-2020-35489', 'title' => 'x', 'cvss' => null, 'cve' => 'CVE-2020-35489' ) ) );

$h3_clear();
$h3_r1 = $h3_run( $h3_unscored_prod );
$h3_r2 = $h3_run( $h3_unscored_prod );
$h3_fs = get_option( RW_Maint_Vulnerabilities::FINDINGS, array() );
rw_test( 'H3 an unscored finding stays listed, classed needs_review, and files one review', 1 === (int) $h3_r1['findings'] && 1 === (int) $h3_r1['needs_review'] && 1 === (int) $h3_r1['review_filed'] && 0 === (int) $h3_r1['alerted'] && 0 === (int) $h3_r2['review_filed'] && 1 === count( $h3_posted ) && 'vuln_needs_review' === $h3_posted[0]['type'] && 'needs_review' === $h3_fs[ $h3_k ]['classification'] );

$h3_clear();
$h3_r3 = $h3_run( null );
rw_test( 'H3 with no production feed, the finding is listed but not filed for review yet', 1 === (int) $h3_r3['needs_review'] && 0 === (int) $h3_r3['review_filed'] && array() === $h3_posted );
$h3_fs = get_option( RW_Maint_Vulnerabilities::FINDINGS, array() );
$h3_fs[ $h3_k ]['unscored_since'] = time() - 86401;
update_option( RW_Maint_Vulnerabilities::FINDINGS, $h3_fs );
$h3_r4 = $h3_run( null );
rw_test( 'H3 after 24 hours unscored without a production read, it is filed for review', 1 === (int) $h3_r4['review_filed'] && 1 === count( $h3_posted ) && 'vuln_needs_review' === $h3_posted[0]['type'] );
foreach ( glob( $h3_dir . '/*' ) ?: array() as $h3_file ) {
	unlink( $h3_file );
}
@rmdir( $h3_dir );

// Health: unscored items are shown above known low scores.
$h3_h = RW_Maint_Health::build(
	array(
		'vuln_findings'  => array( $h3_f( 4, 5.0, array( 'slug' => 'low' ) ), $h3_f( 4, null, array( 'slug' => 'unknown' ) ), $h3_f( 4, 8.1, array( 'slug' => 'high' ) ) ),
		'vuln_check'     => array( 'checked_at' => time(), 'current' => true ),
		'vuln_inventory' => 'complete',
	),
	time()
);
rw_test( 'H3 health lists high first, then not scored, then low', 'plugin high 5.3.1' === $h3_h['vulnerabilities']['items'][0]['component'] && 'plugin unknown 5.3.1' === $h3_h['vulnerabilities']['items'][1]['component'] && null === $h3_h['vulnerabilities']['items'][1]['cvss'] && 'plugin low 5.3.1' === $h3_h['vulnerabilities']['items'][2]['component'] && 1 === $h3_h['vulnerabilities']['high'] );

// Portal: a medium-priority review item, never critical.
$h3_sites        = RW_Sites::$sites;
RW_Sites::$sites = array( (object) array( 'id' => 4, 'user_id' => 61, 'subscription_id' => 9101, 'status' => 'connected', 'site_url' => 'https://example.com' ) );
$h3_flow         = array();
$GLOBALS['rw_filters']['rw_portal_support_create_item'] = static function () use ( &$h3_flow ) {
	return static function ( $args ) use ( &$h3_flow ) {
		$h3_flow[] = $args;
		return array( 'item_id' => 9200 + count( $h3_flow ), 'created' => true );
	};
};
$h3_filed = RW_Hub_Events::file( $h3_ev );
$h3_a     = isset( $h3_flow[0] ) ? $h3_flow[0] : array();
rw_test( 'H3 the portal files a review item at medium priority that says the severity is unknown', is_array( $h3_filed ) && true === $h3_filed['filed'] && 'medium' === $h3_a['priority'] && 'Vulnerability needs review in plugin contact-form-7 5.3.1: example.com' === $h3_a['title'] && false !== strpos( $h3_a['description'], 'no CVSS score yet' ) && false !== strpos( $h3_a['description'], 'Update to 5.3.2 or later.' ) && false !== strpos( $h3_a['description'], 'Wordfence Intelligence' ) );
$h3_forged                       = $h3_ev;
$h3_forged['details']['cvss']    = 9.9;
RW_Hub_Events::file( array_merge( $h3_forged, array( 'dedupe_key' => 'hub:vuln_needs_review:4:00000000000000ab' ) ) );
rw_test( 'H3 a review item is never raised to critical, even with a score in its details', 'medium' === $h3_flow[1]['priority'] );

RW_Sites::$sites       = $h3_sites;
$GLOBALS['rw_filters'] = $h3_saved_filters;
$GLOBALS['rw_options'] = $h3_saved_options;
RW_Audit::$events      = array();
