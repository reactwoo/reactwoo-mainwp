<?php
/**
 * P3-07: daily vulnerability check against the Wordfence Intelligence feed.
 */
require_once __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-vulnerabilities.php';

// Ranges ("*" = unbounded, inclusive flags honoured).
$vu_r = array( 'from_version' => '1.0', 'from_inclusive' => true, 'to_version' => '2.3.1', 'to_inclusive' => true );
rw_test( 'P3-07 versions inside an inclusive range match', RW_Maint_Vulnerabilities::in_range( '2.3.1', $vu_r ) && RW_Maint_Vulnerabilities::in_range( '1.0', $vu_r ) && RW_Maint_Vulnerabilities::in_range( '2.0.5', $vu_r ) );
rw_test( 'P3-07 versions outside the range do not', ! RW_Maint_Vulnerabilities::in_range( '2.3.2', $vu_r ) && ! RW_Maint_Vulnerabilities::in_range( '0.9', $vu_r ) && ! RW_Maint_Vulnerabilities::in_range( '', $vu_r ) );
rw_test( 'P3-07 exclusive bounds and "*" are honoured', ! RW_Maint_Vulnerabilities::in_range( '2.3.1', array( 'from_version' => '*', 'to_version' => '2.3.1', 'to_inclusive' => false ) ) && RW_Maint_Vulnerabilities::in_range( '0.1', array( 'from_version' => '*', 'from_inclusive' => true, 'to_version' => '2.3.1', 'to_inclusive' => false ) ) && RW_Maint_Vulnerabilities::in_range( '99', array( 'from_version' => '5.0', 'from_inclusive' => true, 'to_version' => '*', 'to_inclusive' => true ) ) );

// Inventory from MainWP's JSON and serialized lists.
$vu_p = RW_Maint_Vulnerabilities::components( '[{"name":"Akismet","slug":"akismet/akismet.php","version":"5.3"},{"name":"Hello","slug":"hello.php","version":"1.7.2"},{"slug":"bad slug/x.php","version":"1"}]', 'plugin' );
rw_test( 'P3-07 plugin slugs are the folder (or file) name, as the feed uses', array( array( 'slug' => 'akismet', 'version' => '5.3' ), array( 'slug' => 'hello', 'version' => '1.7.2' ) ) === $vu_p );
$vu_t = RW_Maint_Vulnerabilities::components( serialize( array( 'astra' => array( 'Name' => 'Astra', 'Version' => '4.1' ) ) ), 'theme' );
rw_test( 'P3-07 serialized theme lists keyed by folder are read', array( array( 'slug' => 'astra', 'version' => '4.1' ) ) === $vu_t );
rw_test( 'P3-07 serialized objects are never instantiated', array() === RW_Maint_Vulnerabilities::components( 'O:8:"stdClass":0:{}', 'plugin' ) );

// Matching records.
$vu_inv = array(
	'plugin:contact-form-x' => array( array( 'site' => 11, 'version' => '2.3.0' ), array( 'site' => 12, 'version' => '2.4.0' ) ),
	'core:wordpress'        => array( array( 'site' => 11, 'version' => '6.4.1' ) ),
);
$vu_rec = array(
	'id'       => 'abc-123',
	'title'    => 'Contact Form X <= 2.3.1 - Stored XSS',
	'cve'      => 'CVE-2026-0001',
	'cvss'     => array( 'score' => 7.2, 'rating' => 'High' ),
	'software' => array(
		array(
			'type'              => 'plugin',
			'slug'              => 'contact-form-x',
			'affected_versions' => array( '* - 2.3.1' => array( 'from_version' => '*', 'from_inclusive' => true, 'to_version' => '2.3.1', 'to_inclusive' => true ) ),
			'patched'           => true,
			'patched_versions'  => array( '2.3.2', '2.4.0' ),
		),
	),
);
$vu_m = RW_Maint_Vulnerabilities::match_record( $vu_rec, $vu_inv );
rw_test( 'P3-07 only the affected install is reported, with the first fixed version above it', 1 === count( $vu_m ) && 11 === $vu_m[0]['site'] && '2.3.2' === $vu_m[0]['fixed_in'] && 7.2 === $vu_m[0]['score'] && 'High' === $vu_m[0]['rating'] && 'CVE-2026-0001' === $vu_m[0]['cve'] && 'Contact Form X <= 2.3.1 - Stored XSS' === $vu_m[0]['title'] );
rw_test( 'P3-07 "no fix yet" when nothing newer is patched', '' === RW_Maint_Vulnerabilities::lowest_fix_above( array( '1.0' ), '2.0' ) && '2.1' === RW_Maint_Vulnerabilities::lowest_fix_above( array( '3.0', '2.1', '1.0' ), '2.0' ) );

// Streaming the feed: braces inside strings, records split across reads, only wanted slugs decoded.
$vu_feed = array();
for ( $i = 0; $i < 3000; $i++ ) {
	$vu_feed[ 'id-' . $i ] = array( 'id' => 'id-' . $i, 'title' => 'Filler {not a brace} "quoted" \\ ' . str_repeat( 'x', 300 ), 'software' => array( array( 'type' => 'plugin', 'slug' => 'other-' . $i, 'affected_versions' => array() ) ) );
}
$vu_feed['abc-123'] = $vu_rec;
$vu_file            = tempnam( sys_get_temp_dir(), 'wfi' );
file_put_contents( $vu_file, json_encode( $vu_feed, JSON_PRETTY_PRINT ) );
$vu_seen = array();
$vu_n    = RW_Maint_Vulnerabilities::each_record( $vu_file, array( 'contact-form-x' => true ), static function ( $r ) use ( &$vu_seen ) { $vu_seen[] = $r['id']; } );
unlink( $vu_file );
rw_test( 'P3-07 the feed is read record by record (over 1 MB), decoding only software we manage', 3001 === $vu_n && array( 'abc-123' ) === $vu_seen );

// Changes between runs.
$vu_a = array( '11|abc|plugin:x' => array( 'site' => 11 ), '12|def|plugin:y' => array( 'site' => 12 ) );
$vu_b = array( '12|def|plugin:y' => array( 'site' => 12 ), '13|ghi|theme:z' => array( 'site' => 13 ) );
$vu_d = RW_Maint_Vulnerabilities::diff( $vu_a, $vu_b );
rw_test( 'P3-07 new and resolved findings are told apart', array( '13|ghi|theme:z' ) === array_keys( $vu_d['new'] ) && array( '11|abc|plugin:x' ) === array_keys( $vu_d['resolved'] ) );

$vu_src = (string) file_get_contents( __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-vulnerabilities.php' );
rw_test( 'P3-07 matches the v3 scanner feed and reads CVSS and CVE from the v3 production feed', false !== strpos( $vu_src, "'https://www.wordfence.com/api/intelligence/v3/vulnerabilities/scanner'" ) && false !== strpos( $vu_src, "'https://www.wordfence.com/api/intelligence/v3/vulnerabilities/production'" ) && false !== strpos( $vu_src, "'Bearer ' . self::api_key()" ) && 2 === substr_count( $vu_src, 'self::api_key()' ) && 1 === substr_count( $vu_src, "constant( 'RW_MAINT_WFI_API_KEY' )" ) );
rw_test( 'P3-07 the feed is stored in a private folder', false !== strpos( $vu_src, "'rw-maint-private'" ) && false !== strpos( $vu_src, 'Require all denied' ) );
rw_test( 'P3-07 only high and critical findings raise incidents', 7.0 === RW_Maint_Vulnerabilities::ALERT_SCORE && false !== strpos( $vu_src, 'self::alerts( $f )' ) && RW_Maint_Vulnerabilities::alerts( array( 'score' => 7.0 ) ) && RW_Maint_Vulnerabilities::alerts( array( 'score' => 8.1, 'rating' => 'High' ) ) && ! RW_Maint_Vulnerabilities::alerts( array( 'score' => 6.9 ) ) && ! RW_Maint_Vulnerabilities::alerts( array( 'score' => null ) ) && ! RW_Maint_Vulnerabilities::alerts( array( 'score' => 0 ) ) && ! RW_Maint_Vulnerabilities::alerts( array() ) );
rw_test( 'P3-07 Wordfence Intelligence is credited', false !== strpos( RW_Maint_Vulnerabilities::ATTRIBUTION, 'Wordfence Intelligence' ) );
$vu_hub = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-hub-events.php' );
rw_test( 'P3-07 the portal files vuln_found with its own wording and credit', false !== strpos( $vu_hub, "'vuln_found'           => array( 'Security vulnerability: %s'" ) && false !== strpos( $vu_hub, 'Vulnerability data: Wordfence Intelligence.' ) && false !== strpos( $vu_hub, "case 'restore_drill_failed':" ) );

// Scanner records have no CVSS and no CVE. Titles keep the text after "<=".
$vu_cf7_title = 'Contact Form 7 <= 5.3.1 - Arbitrary File Upload via Bypass';
$vu_cf7_scan  = array(
	'id'       => 'cf7-2020-35489',
	'title'    => $vu_cf7_title,
	'software' => array(
		array(
			'type'              => 'plugin',
			'slug'              => 'contact-form-7',
			'affected_versions' => array( '* - 5.3.1' => array( 'from_version' => '*', 'from_inclusive' => true, 'to_version' => '5.3.1', 'to_inclusive' => true ) ),
			'patched_versions'  => array( '5.3.2' ),
		),
	),
);
$vu_cf7_inv = array( 'plugin:contact-form-7' => array( array( 'site' => 4, 'version' => '5.3.1' ) ) );
$vu_cf7     = RW_Maint_Vulnerabilities::match_record( $vu_cf7_scan, $vu_cf7_inv );
rw_test( 'P3-07 a scanner finding keeps the full title and has no score or CVE yet', 1 === count( $vu_cf7 ) && $vu_cf7_title === $vu_cf7[0]['title'] && null === $vu_cf7[0]['score'] && '' === $vu_cf7[0]['cve'] && '' === $vu_cf7[0]['rating'] && '5.3.2' === $vu_cf7[0]['fixed_in'] );
rw_test( 'P3-07 HTML tags are removed without eating text after <=', 'Plugin <= 1.0 - XSS' === RW_Maint_Vulnerabilities::clean_title( 'Plugin <= 1.0 - <em>XSS</em>' ) );
$vu_long = RW_Maint_Vulnerabilities::clean_title( 'Contact Form 7 <= 5.3.1 - ' . str_repeat( 'A', 200 ) );
rw_test( 'P3-07 a long title is capped at 160 characters without cutting at <=', 160 === strlen( $vu_long ) && 0 === strpos( $vu_long, 'Contact Form 7 <= 5.3.1 - ' ) );

$vu_prod = array(
	'id'          => 'cf7-2020-35489',
	'title'       => $vu_cf7_title,
	'description' => 'Ignored. { not a record } "<=" stays in the title.',
	'cvss'        => array( 'score' => '8.1', 'rating' => 'High', 'vector' => 'CVSS:3.1/AV:N/AC:L/PR:N/UI:N/S:U/C:H/I:H/A:H' ),
	'cve'         => 'CVE-2020-35489',
	'copyrights'  => array( 'message' => str_repeat( 'licence ', 40 ) ),
);
$vu_none = array(
	'id'    => 'no-score',
	'title' => 'Example <= 1.0 - No score',
	'cvss'  => null,
	'cve'   => 'CVE-2024-1000',
);
$vu_low  = array(
	'id'   => 'low-score',
	'cvss' => array( 'score' => 6.9, 'rating' => 'Medium' ),
	'cve'  => array( 'CVE-2021-0001', 'CVE-2021-0002' ),
);
$vu_bad  = array(
	'id'   => 'bad-score',
	'cvss' => array( 'score' => 11, 'rating' => 'Critical' ),
	'cve'  => 'not-a-cve',
);
$vu_intel_cf7 = RW_Maint_Vulnerabilities::intel_from_record( $vu_prod );
$vu_intel_none = RW_Maint_Vulnerabilities::intel_from_record( $vu_none );
$vu_intel_low  = RW_Maint_Vulnerabilities::intel_from_record( $vu_low );
$vu_intel_bad  = RW_Maint_Vulnerabilities::intel_from_record( $vu_bad );
rw_test( 'P3-07 production intel carries CVSS 8.1, High, and CVE-2020-35489', is_array( $vu_intel_cf7 ) && 8.1 === $vu_intel_cf7['score'] && 'High' === $vu_intel_cf7['rating'] && 'CVE-2020-35489' === $vu_intel_cf7['cve'] );
rw_test( 'P3-07 a production record with no score stays unscored and does not alert', is_array( $vu_intel_none ) && null === $vu_intel_none['score'] && '' === $vu_intel_none['rating'] && 'CVE-2024-1000' === $vu_intel_none['cve'] );
rw_test( 'P3-07 several CVE ids keep the first whole id, and an out-of-range score is dropped', is_array( $vu_intel_low ) && 'CVE-2021-0001' === $vu_intel_low['cve'] && 6.9 === $vu_intel_low['score'] && is_array( $vu_intel_bad ) && null === $vu_intel_bad['score'] && '' === $vu_intel_bad['cve'] && '' === $vu_intel_bad['rating'] );

$vu_key = RW_Maint_Vulnerabilities::key( $vu_cf7[0] );
$vu_other = $vu_cf7[0];
$vu_other['vuln_id'] = 'no-score';
$vu_other['site']    = 5;
$vu_findings         = array(
	$vu_key                              => $vu_cf7[0],
	RW_Maint_Vulnerabilities::key( $vu_other ) => $vu_other,
	'9|missing|plugin:x'                 => array( 'site' => 9, 'vuln_id' => 'missing', 'type' => 'plugin', 'slug' => 'x', 'version' => '1.0', 'title' => 'X <= 1', 'score' => null, 'rating' => '', 'cve' => '', 'fixed_in' => '' ),
);
$vu_enriched = RW_Maint_Vulnerabilities::apply_intel(
	$vu_findings,
	array(
		'cf7-2020-35489' => $vu_intel_cf7,
		'no-score'       => $vu_intel_none,
	)
);
rw_test( 'P3-07 enrichment fills score, severity and CVE, and leaves unknown ids unscored', 8.1 === $vu_enriched[ $vu_key ]['score'] && 'High' === $vu_enriched[ $vu_key ]['rating'] && 'CVE-2020-35489' === $vu_enriched[ $vu_key ]['cve'] && $vu_cf7_title === $vu_enriched[ $vu_key ]['title'] && null === $vu_enriched['9|missing|plugin:x']['score'] && '' === $vu_enriched['9|missing|plugin:x']['cve'] && RW_Maint_Vulnerabilities::alerts( $vu_enriched[ $vu_key ] ) && ! RW_Maint_Vulnerabilities::alerts( $vu_enriched[ RW_Maint_Vulnerabilities::key( $vu_other ) ] ) && ! RW_Maint_Vulnerabilities::alerts( $vu_enriched['9|missing|plugin:x'] ) );

// Production pass: a huge unwanted record is not decoded, and the records we matched still are.
$vu_big = array(
	'id'          => 'filler',
	'title'       => 'Filler <= 9 - ignore',
	'description' => 'brace { inside "quoted \\" <= text" } ' . str_repeat( 'y', 1100000 ),
	'cvss'        => array( 'score' => 9.9, 'rating' => 'Critical' ),
	'cve'         => 'CVE-1999-0001',
	'software'    => array( array( 'type' => 'plugin', 'slug' => 'contact-form-7', 'affected_versions' => array() ) ),
);
$vu_pf = tempnam( sys_get_temp_dir(), 'wfi' );
file_put_contents( $vu_pf, json_encode( array( 'no-score' => $vu_none, 'filler' => $vu_big, 'cf7-2020-35489' => $vu_prod ) ) );
$vu_got = array();
$vu_pn  = RW_Maint_Vulnerabilities::each_record(
	$vu_pf,
	array( 'no-score' => true, 'cf7-2020-35489' => true ),
	static function ( $r ) use ( &$vu_got ) {
		$vu_got[] = $r['id'];
	},
	'id'
);
unlink( $vu_pf );
rw_test( 'P3-07 the production feed is read by id, skipping records we did not match', 3 === $vu_pn && array( 'no-score', 'cf7-2020-35489' ) === $vu_got );

$vu_cut = tempnam( sys_get_temp_dir(), 'wfi' );
file_put_contents( $vu_cut, substr( json_encode( array( 'cf7-2020-35489' => $vu_prod ) ), 0, -8 ) );
rw_test( 'P3-07 a truncated feed is not treated as readable', false === RW_Maint_Vulnerabilities::each_record( $vu_cut, array( 'cf7-2020-35489' => true ), static function () {}, 'id' ) );
unlink( $vu_cut );

$vu_body = tempnam( sys_get_temp_dir(), 'wfi' );
file_put_contents( $vu_body, '{' . str_repeat( 'a', 1200 ) . '}' );
$vu_len = (int) filesize( $vu_body );
rw_test( 'P3-07 HTTP 206 is a usable feed only when the body is a complete JSON object', RW_Maint_Vulnerabilities::saved_feed_ok( 206, $vu_body ) && RW_Maint_Vulnerabilities::saved_feed_ok( 200, $vu_body ) && RW_Maint_Vulnerabilities::saved_feed_ok( 206, $vu_body, 'bytes 0-' . ( $vu_len - 1 ) . '/' . $vu_len ) && ! RW_Maint_Vulnerabilities::saved_feed_ok( 206, $vu_body, 'bytes 0-100/' . ( $vu_len * 2 ) ) && ! RW_Maint_Vulnerabilities::saved_feed_ok( 401, $vu_body ) && ! RW_Maint_Vulnerabilities::saved_feed_ok( 206, $vu_body, 'bytes 0-' . ( $vu_len - 1 ) . '/' . ( $vu_len + 50 ) ) );
$vu_html = tempnam( sys_get_temp_dir(), 'wfi' );
file_put_contents( $vu_html, '<html>' . str_repeat( 'e', 1200 ) . '</html>' );
rw_test( 'P3-07 an HTML body is not stored as a feed', ! RW_Maint_Vulnerabilities::saved_feed_ok( 200, $vu_html ) && ! RW_Maint_Vulnerabilities::saved_feed_ok( 206, $vu_html ) );
unlink( $vu_body );
unlink( $vu_html );

// The incident the hub files keeps the full title, the score, the severity and the CVE.
$vu_filters = isset( $GLOBALS['rw_filters'] ) ? $GLOBALS['rw_filters'] : array();
$vu_posted  = array();
$GLOBALS['rw_filters']['rw_maint_events_post'] = static function () use ( &$vu_posted ) {
	return static function ( $route, $body ) use ( &$vu_posted ) {
		unset( $route );
		$vu_posted[] = $body;
		return array( 'received' => true );
	};
};
$vu_audit_before = RW_Maint_Audit::$events;
RW_Maint_Events::vuln_found( $vu_enriched[ $vu_key ] );
$vu_event = isset( $vu_posted[0] ) ? $vu_posted[0] : array();
rw_contract_sample( 'event.v1', 'vuln-found', $vu_event );
rw_test( 'P3-07 a high finding is sent with the full title, CVSS, severity and CVE', isset( $vu_event['details'] ) && $vu_cf7_title === $vu_event['details']['title'] && 8.1 === $vu_event['details']['cvss'] && 'High' === $vu_event['details']['rating'] && 'CVE-2020-35489' === $vu_event['details']['cve'] && '5.3.2' === $vu_event['details']['fixed_in'] && 'vuln_found' === $vu_event['type'] );
$vu_sites = RW_Sites::$sites;
RW_Sites::$sites = array( (object) array( 'id' => 4, 'user_id' => 61, 'subscription_id' => 9101, 'status' => 'connected', 'site_url' => 'https://example.com' ) );
$vu_flow = array();
$GLOBALS['rw_filters']['rw_portal_support_create_item'] = static function () use ( &$vu_flow ) {
	return static function ( $args ) use ( &$vu_flow ) {
		$vu_flow[] = $args;
		return array( 'item_id' => 9100, 'created' => true );
	};
};
$vu_filed = RW_Hub_Events::file( $vu_event );
$vu_desc  = isset( $vu_flow[0]['description'] ) ? $vu_flow[0]['description'] : '';
rw_test( 'P3-07 the incident text keeps the full title, CVSS 8.1 High and the CVE', is_array( $vu_filed ) && true === $vu_filed['filed'] && false !== strpos( $vu_desc, $vu_cf7_title ) && false !== strpos( $vu_desc, 'CVSS 8.1 High' ) && false !== strpos( $vu_desc, 'CVE-2020-35489' ) && false !== strpos( $vu_desc, 'Update to 5.3.2' ) && $vu_cf7_title === RW_Hub_Events::visible_text( $vu_cf7_title ) );
RW_Sites::$sites   = $vu_sites;
$GLOBALS['rw_filters'] = $vu_filters;
RW_Maint_Audit::$events = $vu_audit_before;
