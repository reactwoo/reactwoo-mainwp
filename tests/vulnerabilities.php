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

// MainWP 6.5 stores WordPress in the site_info option, as {name, value} rows.
// sync.version and site_info.child_version are the MainWP Child plugin.
$vu_core_src = array(
	'sync'    => array( 'version' => '5.4' ),
	'options' => array(
		array( 'name' => 'site_info', 'value' => '{"wpversion":"7.2","child_version":"5.4"}' ),
		array( 'name' => 'plugins', 'value' => '[{"slug":"contact-form-7/contact-form-7.php","version":"5.3.1"}]' ),
	),
	'website' => array(),
);
$vu_core_inv = RW_Maint_Vulnerabilities::site_installs( 11, $vu_core_src );
rw_test( 'P3-07 WordPress core comes from site_info.wpversion, not the MainWP Child version', isset( $vu_core_inv['core:wordpress'][0] ) && 11 === $vu_core_inv['core:wordpress'][0]['site'] && '7.2' === $vu_core_inv['core:wordpress'][0]['version'] && isset( $vu_core_inv['plugin:contact-form-7'][0] ) && '5.3.1' === $vu_core_inv['plugin:contact-form-7'][0]['version'] );
rw_test( 'P3-07 a MainWP Child version alone is not WordPress', array() === RW_Maint_Vulnerabilities::site_installs( 11, array( 'sync' => array( 'version' => '5.4' ), 'options' => array( array( 'name' => 'site_info', 'value' => '{"child_version":"5.4"}' ) ) ) ) );
rw_test( 'P3-07 an older sync.wpversion is still used when site_info has none', '6.7.1' === RW_Maint_Vulnerabilities::wordpress_version( array( 'sync' => array( 'wpversion' => '6.7.1', 'version' => '5.0' ) ) ) && '' === RW_Maint_Vulnerabilities::wordpress_version( array( 'sync' => array( 'wpversion' => 'not-a-version' ) ) ) );
$vu_core_hit = RW_Maint_Vulnerabilities::match_record(
	array(
		'id'       => 'wp-core',
		'title'    => 'WordPress Core <= 7.2 - Example',
		'software' => array(
			array(
				'type'              => 'core',
				'slug'              => 'wordpress',
				'affected_versions' => array( '* - 7.2' => array( 'from_version' => '*', 'from_inclusive' => true, 'to_version' => '7.2', 'to_inclusive' => true ) ),
				'patched_versions'  => array( '7.2.1' ),
			),
		),
	),
	$vu_core_inv
);
rw_test( 'P3-07 a core advisory matches the inventoried WordPress version', 1 === count( $vu_core_hit ) && '7.2' === $vu_core_hit[0]['version'] && 'wordpress' === $vu_core_hit[0]['slug'] && '7.2.1' === $vu_core_hit[0]['fixed_in'] && 'WordPress Core <= 7.2 - Example' === $vu_core_hit[0]['title'] );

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
$vu_le    = str_replace( '<=', '≤', $vu_cf7_title );
rw_test( 'P3-07 the incident text keeps the full title (with ≤, which survives plain-text mail), CVSS 8.1 High and the CVE', is_array( $vu_filed ) && true === $vu_filed['filed'] && false !== strpos( $vu_desc, $vu_le ) && false === strpos( $vu_desc, '<=' ) && false !== strpos( $vu_desc, 'CVSS 8.1 High' ) && false !== strpos( $vu_desc, 'CVE-2020-35489' ) && false !== strpos( $vu_desc, 'Update to 5.3.2' ) && $vu_cf7_title === RW_Hub_Events::visible_text( $vu_cf7_title ) );
rw_test( 'P3-07 the incident title names the component; CVSS 8.1 is filed as high', 'Security vulnerability in plugin contact-form-7 5.3.1: example.com' === $vu_flow[0]['title'] && 'high' === $vu_flow[0]['priority'] );
$vu_crit                         = $vu_event;
$vu_crit['details']['cvss']      = 9.8;
$vu_crit['details']['component'] = 'core wordpress 7.2';
$vu_crit['dedupe_key']           = 'hub:vuln_found:4:00000000000000ff';
RW_Hub_Events::file( $vu_crit );
$vu_nocomp = $vu_event;
unset( $vu_nocomp['details']['component'] );
$vu_nocomp['dedupe_key'] = 'hub:vuln_found:4:00000000000000fe';
RW_Hub_Events::file( $vu_nocomp );
rw_test( 'P3-07 CVSS 9.0 and above is filed as critical; without a component the title falls back to the host', 'critical' === $vu_flow[1]['priority'] && 'Security vulnerability in core wordpress 7.2: example.com' === $vu_flow[1]['title'] && 'Security vulnerability: example.com' === $vu_flow[2]['title'] && 'high' === $vu_flow[2]['priority'] );
RW_Sites::$sites   = $vu_sites;
$GLOBALS['rw_filters'] = $vu_filters;
RW_Maint_Audit::$events = $vu_audit_before;


// --- Feed downloads: validated before caching, no Range resume, retries, last good copy ---
if ( ! defined( 'WP_CONTENT_DIR' ) ) {
	define( 'WP_CONTENT_DIR', sys_get_temp_dir() );
}
if ( ! function_exists( 'wp_mkdir_p' ) ) {
	function wp_mkdir_p( $dir ) {
		return is_dir( $dir ) || mkdir( $dir, 0700, true );
	}
}
$vu_saved_filters = isset( $GLOBALS['rw_filters'] ) ? $GLOBALS['rw_filters'] : array();
$vu_saved_options = isset( $GLOBALS['rw_options'] ) ? $GLOBALS['rw_options'] : array();
$vu_dir           = sys_get_temp_dir() . '/rw-vuln-' . bin2hex( random_bytes( 4 ) );
$vu_http          = array(); // Scripted responses, used in order.
$vu_calls         = array();
$vu_sleeps        = array();
$GLOBALS['rw_filters']['rw_maint_vuln_dir']   = static function () use ( $vu_dir ) {
	return $vu_dir;
};
$GLOBALS['rw_filters']['rw_maint_vuln_sleep'] = static function () use ( &$vu_sleeps ) {
	return static function ( $s ) use ( &$vu_sleeps ) {
		$vu_sleeps[] = $s;
	};
};
$GLOBALS['rw_filters']['rw_maint_vuln_http']  = static function () use ( &$vu_http, &$vu_calls ) {
	return static function ( $url, $args ) use ( &$vu_http, &$vu_calls ) {
		$vu_calls[] = array( 'url' => $url, 'headers' => $args['headers'] );
		$r          = array_shift( $vu_http );
		if ( null === $r ) {
			return new WP_Error( 'http', 'no more scripted responses' );
		}
		if ( isset( $r['body'] ) ) {
			file_put_contents( $args['filename'], $r['body'] );
		}
		return array(
			'response' => array( 'code' => $r['code'] ),
			'headers'  => isset( $r['headers'] ) ? $r['headers'] : array(),
		);
	};
};
$vu_good_json = json_encode( array( 'cf7-2020-35489' => $vu_prod, 'no-score' => $vu_none ) );
$vu_old_json  = json_encode( array( 'cf7-2020-35489' => array_merge( $vu_prod, array( 'title' => 'older copy' ) ) ) );
$vu_prod_file = $vu_dir . '/wfi-production-feed.json';
$vu_reset     = static function () use ( $vu_dir, &$vu_http, &$vu_calls, &$vu_sleeps ) {
	foreach ( glob( $vu_dir . '/*' ) ?: array() as $f ) {
		unlink( $f );
	}
	unset( $GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::FEED_META ] );
	$vu_http   = array();
	$vu_calls  = array();
	$vu_sleeps = array();
};
$vu_parts = static function () use ( $vu_dir ) {
	return glob( $vu_dir . '/*.part-*' ) ?: array();
};

// The validator: a full parse, not just the braces.
$vu_tmp = tempnam( sys_get_temp_dir(), 'wfi' );
$vu_bad = array(
	'cut'          => substr( $vu_good_json, 0, -3 ),
	'spliced'      => '{"a":{"cvss":{"vector":"CVSS:3.1/AV:N/AC:L/PR:"6.0.0","to_inclusive":true}}}}',
	'trailing'     => $vu_good_json . 'x',
	'html'         => '<html>' . str_repeat( 'e', 1200 ) . '</html>',
	'braces only'  => '{' . str_repeat( 'a', 1200 ) . '}',
	'not object'   => '[1,2]',
);
$vu_bad_ok = true;
foreach ( $vu_bad as $vu_case ) {
	file_put_contents( $vu_tmp, $vu_case );
	$vu_bad_ok = $vu_bad_ok && '' !== RW_Maint_Vulnerabilities::json_file_error( $vu_tmp );
}
file_put_contents( $vu_tmp, $vu_good_json );
rw_test( 'P3-07 a feed must parse as JSON to the end: cut, spliced, trailing and brace-only files fail', $vu_bad_ok && '' === RW_Maint_Vulnerabilities::json_file_error( $vu_tmp ) );
unlink( $vu_tmp );

// A spliced 200 already used the rate-limit slot. It is rejected once and never cached.
$vu_reset();
$vu_http = array(
	array( 'code' => 200, 'body' => $vu_bad['spliced'] ),
	array( 'code' => 200, 'body' => $vu_good_json ),
);
$vu_r = RW_Maint_Vulnerabilities::fetch_production_feed();
rw_test( 'P3-07 a spliced 200 is rejected once and not fetched again in the same run', 'failed' === $vu_r['source'] && array() === $vu_r['files'] && ! file_exists( $vu_prod_file ) && array() === $vu_parts() && 1 === count( $vu_calls ) && array() === $vu_sleeps && false !== strpos( $vu_r['error'], 'not valid JSON' ) && false !== strpos( $vu_r['error'], 'after 1 try' ) && 1 === substr_count( $vu_r['error'], 'not valid JSON' ) && empty( $GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::FEED_META ]['production_fetched'] ) );

// Short body against Content-Length is rejected even if what arrived parses, and not fetched again.
$vu_reset();
$vu_short = strlen( $vu_good_json );
$vu_http  = array(
	array( 'code' => 200, 'body' => $vu_good_json, 'headers' => array( 'content-length' => (string) ( $vu_short + 23200 ) ) ),
	array( 'code' => 200, 'body' => $vu_good_json, 'headers' => array( 'content-length' => (string) $vu_short ) ),
);
$vu_r = RW_Maint_Vulnerabilities::fetch_production_feed();
rw_test( 'P3-07 a truncated HTTP 200 is not requested again in the same run', 'failed' === $vu_r['source'] && 1 === count( $vu_calls ) && array() === $vu_sleeps && ! file_exists( $vu_prod_file ) && array() === $vu_parts() && false !== strpos( $vu_r['error'], 'got ' . $vu_short . ' of ' . ( $vu_short + 23200 ) . ' bytes' ) && false !== strpos( $vu_r['error'], 'after 1 try' ) );
$vu_reset();
$vu_http = array(
	array( 'code' => 200, 'body' => $vu_good_json, 'headers' => array( 'content-length' => (string) strlen( $vu_good_json ) ) ),
);
$vu_r = RW_Maint_Vulnerabilities::fetch_production_feed();
rw_test( 'P3-07 a body that matches Content-Length is cached', 'fresh' === $vu_r['source'] && array( $vu_prod_file ) === $vu_r['files'] && file_get_contents( $vu_prod_file ) === $vu_good_json && array() === $vu_parts() );

// A Content-MD5 mismatch is a served 200: one try. 401 on its own is not retried either.
$vu_reset();
$vu_http = array(
	array( 'code' => 200, 'body' => $vu_good_json, 'headers' => array( 'content-md5' => base64_encode( md5( 'other', true ) ) ) ),
	array( 'code' => 200, 'body' => $vu_good_json ),
);
$vu_r = RW_Maint_Vulnerabilities::fetch_production_feed();
rw_test( 'P3-07 a Content-MD5 mismatch is rejected and not fetched again', 'failed' === $vu_r['source'] && 1 === count( $vu_calls ) && array() === $vu_sleeps && ! file_exists( $vu_prod_file ) && false !== strpos( $vu_r['error'], 'Content-MD5' ) );
$vu_reset();
$vu_http = array(
	array( 'code' => 401 ),
	array( 'code' => 200, 'body' => $vu_good_json ),
);
$vu_r = RW_Maint_Vulnerabilities::fetch_production_feed();
rw_test( 'P3-07 401 is not retried', 'failed' === $vu_r['source'] && 1 === count( $vu_calls ) && ! file_exists( $vu_prod_file ) && false !== strpos( $vu_r['error'], 'refused the API key' ) );

// No resume: never a Range request, and a 206 continuation is not used.
$vu_reset();
$vu_http = array(
	array( 'code' => 206, 'body' => substr( $vu_good_json, 0, 40 ), 'headers' => array( 'content-range' => 'bytes 0-39/' . strlen( $vu_good_json ) ) ),
	array( 'code' => 200, 'body' => $vu_good_json ),
);
$vu_r        = RW_Maint_Vulnerabilities::fetch_production_feed();
$vu_no_range = true;
foreach ( $vu_calls as $vu_c ) {
	$vu_enc      = isset( $vu_c['headers']['Accept-Encoding'] ) ? (string) $vu_c['headers']['Accept-Encoding'] : '';
	$vu_no_range = $vu_no_range && ! isset( $vu_c['headers']['Range'] ) && false !== strpos( $vu_enc, 'gzip' ) && false !== strpos( $vu_enc, 'deflate' ) && false === strpos( $vu_enc, 'identity' );
}
rw_test( 'P3-07 a 206 partial is discarded and downloaded again in full (no Range resume)', 'fresh' === $vu_r['source'] && $vu_no_range && 2 === count( $vu_calls ) && file_get_contents( $vu_prod_file ) === $vu_good_json && false === strpos( (string) file_get_contents( dirname( __DIR__ ) . '/reactwoo-maint-bridge/includes/class-rw-maint-vulnerabilities.php' ), "'Range'" ) );

// Gzip and deflate: the saved file is JSON. Length and digest are the wire bytes.
$vu_gz     = gzencode( $vu_good_json );
$vu_gz_md5 = base64_encode( md5( $vu_gz, true ) );
$vu_gz_sha = base64_encode( hash( 'sha256', $vu_gz, true ) );
$vu_hook_n = static function () {
	$n = 0;
	foreach ( (array) ( isset( $GLOBALS['rw_actions'] ) ? $GLOBALS['rw_actions'] : array() ) as $action ) {
		if ( is_array( $action ) && isset( $action['hook'] ) && 'http_api_curl' === $action['hook'] ) {
			++$n;
		}
	}
	return $n;
};
$vu_hooks_before = $vu_hook_n();
$vu_reset();
$vu_http = array(
	array(
		'code'    => 200,
		'body'    => $vu_gz,
		'headers' => array(
			'content-encoding' => 'gzip',
			'content-length'   => (string) strlen( $vu_gz ),
			'content-md5'      => $vu_gz_md5,
			'digest'           => 'sha-256=' . $vu_gz_sha,
		),
	),
);
$vu_r = RW_Maint_Vulnerabilities::fetch_production_feed();
rw_test( 'P3-07 a gzip body is saved as JSON after the wire length and digest match', 'fresh' === $vu_r['source'] && 1 === count( $vu_calls ) && $vu_hook_n() === $vu_hooks_before + 1 && file_get_contents( $vu_prod_file ) === $vu_good_json && strlen( $vu_gz ) < strlen( $vu_good_json ) && array() === $vu_parts() );
$vu_reset();
$vu_http = array(
	array( 'code' => 200, 'body' => $vu_gz, 'headers' => array( 'content-encoding' => 'gzip', 'content-length' => (string) strlen( $vu_good_json ), 'content-md5' => base64_encode( md5( $vu_good_json, true ) ) ) ),
	array( 'code' => 200, 'body' => $vu_gz, 'headers' => array( 'content-encoding' => 'gzip', 'content-length' => (string) strlen( $vu_gz ), 'content-md5' => $vu_gz_md5 ) ),
);
$vu_r = RW_Maint_Vulnerabilities::fetch_production_feed();
rw_test( 'P3-07 a gzip download is judged on the compressed bytes, and a mismatch is not fetched again', 'failed' === $vu_r['source'] && 1 === count( $vu_calls ) && array() === $vu_sleeps && ! file_exists( $vu_prod_file ) && false !== strpos( $vu_r['error'], 'got ' . strlen( $vu_gz ) . ' of ' . strlen( $vu_good_json ) . ' bytes' ) );
$vu_reset();
$vu_http = array(
	array( 'code' => 200, 'body' => substr( $vu_gz, 0, -8 ), 'headers' => array( 'content-encoding' => 'gzip' ) ),
	array( 'code' => 200, 'body' => $vu_gz, 'headers' => array( 'content-encoding' => 'gzip' ) ),
);
$vu_r = RW_Maint_Vulnerabilities::fetch_production_feed();
rw_test( 'P3-07 a gzip stream that does not finish is rejected once', 'failed' === $vu_r['source'] && 1 === count( $vu_calls ) && array() === $vu_sleeps && ! file_exists( $vu_prod_file ) && false !== strpos( $vu_r['error'], 'incomplete' ) );
$vu_reset();
$vu_http = array(
	array( 'code' => 200, 'body' => $vu_gz, 'headers' => array( 'content-encoding' => 'x-gzip' ) ),
);
$vu_r = RW_Maint_Vulnerabilities::fetch_production_feed();
rw_test( 'P3-07 gzip with no Content-Length is still inflated when the stream finishes', 'fresh' === $vu_r['source'] && file_get_contents( $vu_prod_file ) === $vu_good_json );
$vu_zlib = gzcompress( $vu_good_json );
$vu_raw  = gzdeflate( $vu_good_json );
$vu_reset();
$vu_http = array(
	array( 'code' => 200, 'body' => $vu_zlib, 'headers' => array( 'content-encoding' => 'deflate', 'content-length' => (string) strlen( $vu_zlib ) ) ),
);
$vu_r = RW_Maint_Vulnerabilities::fetch_production_feed();
rw_test( 'P3-07 a zlib deflate body is inflated to JSON', 'fresh' === $vu_r['source'] && file_get_contents( $vu_prod_file ) === $vu_good_json && "\x1f\x8b" !== substr( $vu_zlib, 0, 2 ) );
$vu_reset();
$vu_http = array(
	array( 'code' => 200, 'body' => $vu_raw, 'headers' => array( 'content-encoding' => 'deflate', 'content-length' => (string) strlen( $vu_raw ) ) ),
);
$vu_r = RW_Maint_Vulnerabilities::fetch_production_feed();
rw_test( 'P3-07 a raw deflate body is inflated to JSON', 'fresh' === $vu_r['source'] && file_get_contents( $vu_prod_file ) === $vu_good_json );
$vu_reset();
$vu_http = array(
	array(
		'code'    => 200,
		'body'    => $vu_good_json,
		'headers' => array(
			'content-encoding' => 'gzip',
			'content-length'   => (string) strlen( $vu_gz ),
		),
	),
);
$vu_r = RW_Maint_Vulnerabilities::fetch_production_feed();
rw_test( 'P3-07 a gzip response the transport already inflated is kept, even though Content-Length is the wire size', 'fresh' === $vu_r['source'] && file_get_contents( $vu_prod_file ) === $vu_good_json && strlen( $vu_gz ) !== strlen( $vu_good_json ) );

// The real cURL quirk: CURLOPT_ENCODING '' (what Requests sets) inflates before the write, so Content-Length no longer matches the file. The feed hook turns that off.
$vu_live = sys_get_temp_dir() . '/rw-wfi-live-' . bin2hex( random_bytes( 3 ) );
mkdir( $vu_live );
file_put_contents( $vu_live . '/feed.php', "<?php\n\$json = " . var_export( $vu_good_json, true ) . ";\n\$gz = gzencode( \$json );\nheader( 'Content-Type: application/json' );\nheader( 'Content-Encoding: gzip' );\nheader( 'Content-Length: ' . strlen( \$gz ) );\necho \$gz;\n" );
$vu_port = 0;
$vu_proc = null;
for ( $vu_try = 0; $vu_try < 5 && ! is_resource( $vu_proc ); $vu_try++ ) {
	$vu_candidate = random_int( 20000, 45000 );
	$vu_pipes     = array();
	$vu_started   = proc_open( array( PHP_BINARY, '-S', '127.0.0.1:' . $vu_candidate, '-t', $vu_live ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'file', '/dev/null', 'w' ), 2 => array( 'file', '/dev/null', 'w' ) ), $vu_pipes, $vu_live );
	if ( ! is_resource( $vu_started ) ) {
		continue;
	}
	if ( isset( $vu_pipes[0] ) && is_resource( $vu_pipes[0] ) ) {
		fclose( $vu_pipes[0] );
	}
	$vu_up = false;
	for ( $vu_wait = 0; $vu_wait < 30; $vu_wait++ ) {
		$vu_sock = @fsockopen( '127.0.0.1', $vu_candidate, $vu_errno, $vu_err, 0.1 );
		if ( is_resource( $vu_sock ) ) {
			fclose( $vu_sock );
			$vu_up = true;
			break;
		}
		usleep( 50000 );
	}
	if ( $vu_up ) {
		$vu_port = $vu_candidate;
		$vu_proc = $vu_started;
	} else {
		proc_terminate( $vu_started );
		proc_close( $vu_started );
	}
}
$vu_pull = static function ( $url, $disable ) {
	$path    = tempnam( sys_get_temp_dir(), 'wfiwire' );
	$fh      = fopen( $path, 'wb' );
	$headers = '';
	$ch      = curl_init( $url );
	curl_setopt( $ch, CURLOPT_ENCODING, '' );
	curl_setopt( $ch, CURLOPT_HTTPHEADER, array( 'Accept-Encoding: gzip, deflate', 'Accept: application/json' ) );
	curl_setopt(
		$ch,
		CURLOPT_HEADERFUNCTION,
		static function ( $ch, $line ) use ( &$headers ) {
			unset( $ch );
			$headers .= $line;
			return strlen( $line );
		}
	);
	curl_setopt(
		$ch,
		CURLOPT_WRITEFUNCTION,
		static function ( $ch, $data ) use ( $fh ) {
			unset( $ch );
			$n = fwrite( $fh, $data );
			return false === $n ? 0 : $n;
		}
	);
	if ( $disable ) {
		$keep = new ReflectionMethod( 'RW_Maint_Vulnerabilities', 'disable_curl_decode' );
		$keep->setAccessible( true );
		$keep->invoke( null, $ch );
	}
	curl_exec( $ch );
	curl_close( $ch );
	fclose( $fh );
	$length = 1 === preg_match( '/Content-Length:\s*(\d+)/i', $headers, $m ) ? (int) $m[1] : -1;
	return array(
		'path'   => $path,
		'length' => $length,
		'size'   => (int) filesize( $path ),
		'magic'  => (string) file_get_contents( $path, false, null, 0, 2 ),
	);
};
$vu_curl_ok = false;
if ( $vu_port > 0 && function_exists( 'curl_init' ) ) {
	$vu_url   = 'http://127.0.0.1:' . $vu_port . '/feed.php';
	$vu_plain = $vu_pull( $vu_url, false );
	$vu_wire  = $vu_pull( $vu_url, true );
	$vu_inf   = new ReflectionMethod( 'RW_Maint_Vulnerabilities', 'inflate_encoded' );
	$vu_inf->setAccessible( true );
	$vu_inf_err = $vu_inf->invoke( null, $vu_wire['path'], 'gzip' );
	$vu_curl_ok = $vu_plain['size'] === strlen( $vu_good_json )
		&& $vu_plain['size'] !== $vu_plain['length']
		&& $vu_plain['length'] === strlen( $vu_gz )
		&& "\x1f\x8b" !== $vu_plain['magic']
		&& "\x1f\x8b" === $vu_wire['magic']
		&& $vu_wire['size'] === $vu_wire['length']
		&& '' === $vu_inf_err
		&& file_get_contents( $vu_wire['path'] ) === $vu_good_json;
	unlink( $vu_plain['path'] );
	unlink( $vu_wire['path'] );
}
if ( is_resource( $vu_proc ) ) {
	proc_terminate( $vu_proc );
	proc_close( $vu_proc );
}
unlink( $vu_live . '/feed.php' );
@rmdir( $vu_live );
rw_test( 'P3-07 streamed cURL keeps gzip bytes only when decoding is turned off, then inflate restores the JSON', $vu_curl_ok );

// 429 honours Retry-After, then succeeds.
$vu_reset();
$vu_http = array(
	array( 'code' => 429, 'headers' => array( 'retry-after' => '45' ) ),
	array( 'code' => 503 ),
	array( 'code' => 200, 'body' => $vu_good_json ),
);
$vu_r = RW_Maint_Vulnerabilities::fetch_production_feed();
rw_test( 'P3-07 HTTP 429 waits for Retry-After, 5xx backs off, then the download succeeds', 'fresh' === $vu_r['source'] && array( 45, 60 ) === $vu_sleeps && 3 === count( $vu_calls ) );

// A Retry-After beyond the cap is not slept; with a good copy from yesterday it is used.
$vu_reset();
file_put_contents( $vu_prod_file, $vu_good_json );
$GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::FEED_META ] = array( 'production_fetched' => time() - 86400, 'production_bytes' => strlen( $vu_good_json ) );
$vu_http = array( array( 'code' => 429, 'headers' => array( 'retry-after' => '3600' ) ) );
$vu_r    = RW_Maint_Vulnerabilities::fetch_production_feed();
rw_test( 'P3-07 a long Retry-After is not slept, and the last good feed is used with a clear status', 'fallback' === $vu_r['source'] && array( $vu_prod_file ) === $vu_r['files'] && array() === $vu_sleeps && 1 === count( $vu_calls ) && 3600 === $vu_r['retry_after'] && false !== strpos( $vu_r['error'], 'HTTP 429' ) && false !== strpos( $vu_r['error'], 'last good copy' ) && file_get_contents( $vu_prod_file ) === $vu_good_json );

// A good copy older than KEEP_GOOD_FOR is not used.
$GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::FEED_META ]['production_fetched'] = time() - RW_Maint_Vulnerabilities::KEEP_GOOD_FOR - 10;
$vu_http = array( array( 'code' => 429, 'headers' => array( 'retry-after' => '3600' ) ) );
$vu_r    = RW_Maint_Vulnerabilities::fetch_production_feed();
rw_test( 'P3-07 a copy past its age limit is not used', 'failed' === $vu_r['source'] && array() === $vu_r['files'] );

// A new good download keeps the old one as .prev; a copy damaged on disk is dropped and .prev is read instead, with no partial records.
$vu_reset();
file_put_contents( $vu_prod_file, $vu_old_json );
$GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::FEED_META ] = array( 'production_fetched' => time() - 90000 );
$vu_http = array( array( 'code' => 200, 'body' => $vu_good_json ) );
$vu_r    = RW_Maint_Vulnerabilities::fetch_production_feed();
rw_test( 'P3-07 a new good download keeps the previous good copy', 'fresh' === $vu_r['source'] && array( $vu_prod_file, $vu_prod_file . '.prev' ) === $vu_r['files'] && file_get_contents( $vu_prod_file . '.prev' ) === $vu_old_json );
// Damage the current copy after it was cached: matched records still decode, but the file is cut.
file_put_contents( $vu_prod_file, substr( $vu_good_json, 0, -10 ) );
$vu_read = new ReflectionMethod( 'RW_Maint_Vulnerabilities', 'read_first_good' );
$vu_read->setAccessible( true );
$vu_got = $vu_read->invoke( null, $vu_r['files'], array( 'cf7-2020-35489' => true ), 'id' );
rw_test( 'P3-07 a damaged copy is not half-applied: it is deleted and the last good copy is read', is_array( $vu_got ) && $vu_prod_file . '.prev' === $vu_got['file'] && 1 === count( $vu_got['records'] ) && 'older copy' === $vu_got['records'][0]['title'] && ! file_exists( $vu_prod_file ) && empty( $GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::FEED_META ]['production_fetched'] ) );
rw_test( 'P3-07 with no readable copy at all, nothing is returned', false === $vu_read->invoke( null, array( $vu_prod_file ), array( 'cf7-2020-35489' => true ), 'id' ) );

// A 429 with no Retry-After (what Wordfence sent on staging) is not retried, and blocks further requests: 6 h, then 12 h.
$vu_reset();
$vu_http = array( array( 'code' => 429 ), array( 'code' => 200, 'body' => $vu_good_json ) );
$vu_r1   = RW_Maint_Vulnerabilities::fetch_production_feed();
$vu_c1   = count( $vu_calls );
$vu_r2   = RW_Maint_Vulnerabilities::fetch_production_feed();
$vu_meta = $GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::FEED_META ];
rw_test( 'P3-07 a 429 without Retry-After is tried once, then no request for 6 hours', 1 === $vu_c1 && 1 === count( $vu_calls ) && array() === $vu_sleeps && 'failed' === $vu_r1['source'] && 'failed' === $vu_r2['source'] && 429 === $vu_r2['code'] && false !== strpos( $vu_r2['error'], 'not asking again until' ) && abs( $vu_meta['production_fetched_blocked_until'] - time() - 21600 ) <= 2 && 1 === $vu_meta['production_fetched_strikes'] );
$GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::FEED_META ]['production_fetched_blocked_until'] = time() - 1;
$vu_http = array( array( 'code' => 429 ) );
RW_Maint_Vulnerabilities::fetch_production_feed();
$vu_meta = $GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::FEED_META ];
rw_test( 'P3-07 a second 429 doubles the wait to 12 hours', 2 === $vu_meta['production_fetched_strikes'] && abs( $vu_meta['production_fetched_blocked_until'] - time() - 43200 ) <= 2 );
$GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::FEED_META ]['production_fetched_blocked_until'] = time() - 1;
$vu_http = array( array( 'code' => 200, 'body' => $vu_good_json ) );
$vu_r    = RW_Maint_Vulnerabilities::fetch_production_feed();
$vu_meta = $GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::FEED_META ];
rw_test( 'P3-07 a good download clears the rate-limit back-off', 'fresh' === $vu_r['source'] && ! isset( $vu_meta['production_fetched_blocked_until'] ) && ! isset( $vu_meta['production_fetched_strikes'] ) );
$vu_sched = new ReflectionMethod( 'RW_Maint_Vulnerabilities', 'schedule_retry' );
$vu_sched->setAccessible( true );
rw_test( 'P3-07 no retry run is scheduled when the API key is not available in that context', 0 === $vu_sched->invoke( null, array( 'source' => 'failed', 'retry_after' => 3600, 'code' => 429 ) ) );
if ( ! defined( 'RW_MAINT_WFI_API_KEY' ) ) {
	define( 'RW_MAINT_WFI_API_KEY', '0123456789abcdef' );
}
$GLOBALS['rw_scheduled'] = array();
$vu_when = $vu_sched->invoke( null, array( 'source' => 'failed', 'retry_after' => null, 'code' => 200 ) );
$vu_row  = is_array( $GLOBALS['rw_scheduled'] ) ? end( $GLOBALS['rw_scheduled'] ) : false;
rw_test( 'P3-07 a rejected 200 is scheduled at least 15 minutes later', $vu_when > time() && abs( $vu_when - time() - 960 ) <= 2 && is_array( $vu_row ) && RW_Maint_Vulnerabilities::RETRY_HOOK === $vu_row['hook'] && $vu_when === (int) $vu_row['time'] );
rw_test( 'P3-07 a 401 is not scheduled, and a rejected 200 that still has a good copy is not scheduled either', 0 === $vu_sched->invoke( null, array( 'source' => 'failed', 'retry_after' => null, 'code' => 401 ) ) && 0 === $vu_sched->invoke( null, array( 'source' => 'fallback', 'retry_after' => null, 'code' => 200 ) ) );

// Today's copy is reused without a download.
$vu_reset();
file_put_contents( $vu_prod_file, $vu_good_json );
$GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::FEED_META ] = array( 'production_fetched' => time() - 3600 );
$vu_r = RW_Maint_Vulnerabilities::fetch_production_feed();
rw_test( "P3-07 today's validated copy is reused without downloading", 'cached' === $vu_r['source'] && array() === $vu_calls );

// Retry-After parsing, and the key never reaches the status text.
rw_test( 'P3-07 Retry-After accepts seconds and HTTP dates', 120 === RW_Maint_Vulnerabilities::retry_after( '120' ) && null === RW_Maint_Vulnerabilities::retry_after( '' ) && abs( RW_Maint_Vulnerabilities::retry_after( gmdate( 'D, d M Y H:i:s', time() + 300 ) . ' GMT' ) - 300 ) <= 2 && 0 === RW_Maint_Vulnerabilities::retry_after( 'Mon, 01 Jan 2001 00:00:00 GMT' ) );

// A finding first stored without a score alerts once, on the run that scores it; known scores survive a failed production read.
$vu_k        = RW_Maint_Vulnerabilities::key( $vu_enriched[ $vu_key ] );
$vu_unscored = array_merge( $vu_enriched[ $vu_key ], array( 'score' => null, 'rating' => '', 'cve' => '' ) );
$vu_first    = RW_Maint_Vulnerabilities::carry_over( array( $vu_k => $vu_unscored ), array( $vu_k => $vu_enriched[ $vu_key ] ) );
$vu_kept     = RW_Maint_Vulnerabilities::carry_over( array( $vu_k => array_merge( $vu_enriched[ $vu_key ], array( 'alerted' => true ) ) ), array( $vu_k => $vu_unscored ) );
rw_test( 'P3-07 an unscored finding that becomes CVSS 8.1 still alerts; an alerted one keeps its score and does not alert again', empty( $vu_first[ $vu_k ]['alerted'] ) && RW_Maint_Vulnerabilities::alerts( $vu_first[ $vu_k ] ) && 8.1 === $vu_kept[ $vu_k ]['score'] && 'CVE-2020-35489' === $vu_kept[ $vu_k ]['cve'] && true === $vu_kept[ $vu_k ]['alerted'] );

// Freshness: when the stored scores were read, and when the last complete check ran.
$vu_scored = RW_Maint_Vulnerabilities::apply_intel( array( $vu_k => $vu_unscored ), array( $vu_unscored['vuln_id'] => array( 'score' => 8.1, 'rating' => 'High', 'cve' => 'CVE-2020-35489' ) ) );
$vu_old    = array( $vu_k => array_merge( $vu_scored[ $vu_k ], array( 'scored_at' => 1700000000 ) ) );
$vu_still  = RW_Maint_Vulnerabilities::carry_over( $vu_old, array( $vu_k => $vu_unscored ) );
$GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::STATUS ] = array( 'checked_at' => 1700000500, 'scanner_copy_at' => 1700000100, 'production_copy_at' => 1700000000 );
$vu_lc = RW_Maint_Vulnerabilities::last_check();
unset( $GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::STATUS ] );
rw_test( 'P3-07 a score records when it was read, keeps that time when carried over, and the last complete check is reported', abs( $vu_scored[ $vu_k ]['scored_at'] - time() ) <= 2 && 1700000000 === $vu_still[ $vu_k ]['scored_at'] && 1700000500 === $vu_lc['checked_at'] && 1700000000 === $vu_lc['production_copy_at'] && 0 === RW_Maint_Vulnerabilities::last_check()['checked_at'] );

// --- RG-96: central reader. Local mocks only. No Wordfence and no live feed host. ---
$vu_sched = RW_Maint_Vulnerabilities::schedules( array() );
rw_test( 'RG-96 local scans are scheduled every 30 minutes and do not download', 1800 === RW_Maint_Vulnerabilities::SCAN_EVERY && isset( $vu_sched[ RW_Maint_Vulnerabilities::SCAN_SCHEDULE ] ) && 1800 === $vu_sched[ RW_Maint_Vulnerabilities::SCAN_SCHEDULE ]['interval'] && false !== strpos( $vu_src, 'self::local_feed(' ) && false !== strpos( $vu_src, 'LOCK_NB' ) && false !== strpos( $vu_src, 'PORT=3000' ) );
$vu_now = time();
rw_test( 'RG-96 fallback or data older than 24 hours is not an up-to-date check', RW_Maint_Vulnerabilities::is_current( 'cached', $vu_now - 3600, $vu_now ) && RW_Maint_Vulnerabilities::is_current( 'fresh', $vu_now - 86399, $vu_now ) && ! RW_Maint_Vulnerabilities::is_current( 'cached', $vu_now - 86400, $vu_now ) && ! RW_Maint_Vulnerabilities::is_current( 'fallback', $vu_now - 60, $vu_now ) && ! RW_Maint_Vulnerabilities::is_current( 'failed', $vu_now - 60, $vu_now ) && 'fallback' === RW_Maint_Vulnerabilities::local_source( $vu_now - 90000, '', $vu_now ) && 'failed' === RW_Maint_Vulnerabilities::local_source( $vu_now - RW_Maint_Vulnerabilities::KEEP_GOOD_FOR - 1, 'cached', $vu_now ) && 'cached' === RW_Maint_Vulnerabilities::local_source( $vu_now - 3600, 'fresh', $vu_now ) );
rw_test( 'RG-96 the central reader does not need the Wordfence API key', RW_Maint_Vulnerabilities::accepts_central_config( 'https://feed.maint.reactwoo.com', 'feedreadtokenvalue1' ) && ! RW_Maint_Vulnerabilities::accepts_central_config( 'https://feed.maint.reactwoo.com', '' ) && ! RW_Maint_Vulnerabilities::accepts_central_config( 'https://feed.maint.reactwoo.com', 'short-token' ) && ! RW_Maint_Vulnerabilities::accepts_central_config( 'http://feed.maint.reactwoo.com', 'feedreadtokenvalue1' ) && ! RW_Maint_Vulnerabilities::accepts_central_config( 'https://user:secret@feed.maint.reactwoo.com', 'feedreadtokenvalue1' ) && ! RW_Maint_Vulnerabilities::accepts_central_config( 'https://feed.maint.reactwoo.com/api', 'feedreadtokenvalue1' ) && false !== strpos( $vu_src, "constant( 'WORDFENCE_FEED_READ_TOKEN' )" ) && false !== strpos( $vu_src, "constant( 'RW_MAINT_WFI_FEED_URL' )" ) );

$vu_token = 'feedreadtokenvalue1';
$vu_base  = 'https://feed.maint.reactwoo.com';
$GLOBALS['rw_filters']['rw_maint_vuln_read_token'] = static function () use ( $vu_token ) {
	return $vu_token;
};
$GLOBALS['rw_filters']['rw_maint_vuln_feed_base'] = static function () use ( $vu_base ) {
	return $vu_base;
};
$vu_status_body = static function ( $production, $scanner = null ) {
	if ( null === $scanner ) {
		$scanner = $production;
	}
	return json_encode(
		array(
			'schema' => 'reactwoo.wordfence-feed/v1',
			'state'  => 'fresh',
			'feeds'  => array(
				'production' => $production,
				'scanner'    => $scanner,
			),
		)
	);
};
$vu_feed_row = static function ( $state, $sha = '' ) {
	$row = array(
		'state'           => $state,
		'bytes_available' => 'failed' !== $state,
		'feed_date'       => '2026-12-16T03:15:00.000Z',
	);
	if ( '' !== $sha ) {
		$row['sha256'] = $sha;
	}
	return $row;
};
$vu_bearer_ok = static function () use ( &$vu_calls, $vu_token, $vu_base ) {
	$ok = array() !== $vu_calls;
	foreach ( $vu_calls as $call ) {
		$auth = isset( $call['headers']['Authorization'] ) ? (string) $call['headers']['Authorization'] : '';
		$url  = (string) $call['url'];
		$ok   = $ok && 'Bearer ' . $vu_token === $auth && 0 === strpos( $url, $vu_base . '/api/v5/internal/wordfence/' ) && false === strpos( $url, 'wordfence.com' ) && false === strpos( $auth, '0123456789abcdef' );
	}
	return $ok;
};

$vu_reset();
$vu_http = array( array( 'code' => 401, 'body' => '{"error":"unauthorized"}' ), array( 'code' => 200, 'body' => $vu_good_json ) );
$vu_r    = RW_Maint_Vulnerabilities::fetch_production_feed();
rw_test( 'RG-96 a 401 from the central reader is not retried and does not call Wordfence', 'failed' === $vu_r['source'] && 1 === count( $vu_calls ) && $vu_bearer_ok() && false !== strpos( $vu_calls[0]['url'], '/wordfence/status' ) && false !== strpos( $vu_r['error'], 'read token' ) && false === strpos( $vu_r['error'], $vu_token ) && false === strpos( $vu_r['error'], 'API key' ) && ! file_exists( $vu_prod_file ) );

$vu_reset();
file_put_contents( $vu_prod_file, $vu_good_json );
$GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::FEED_META ] = array( 'production_fetched' => time() - ( 6 * 86400 ), 'production_bytes' => strlen( $vu_good_json ) );
$vu_http = array( array( 'code' => 401, 'body' => '{"error":"unauthorized"}' ) );
$vu_r    = RW_Maint_Vulnerabilities::fetch_production_feed();
rw_test( 'RG-96 a 401 keeps a last good copy younger than 7 days', 'fallback' === $vu_r['source'] && array( $vu_prod_file ) === $vu_r['files'] && 1 === count( $vu_calls ) && false !== strpos( $vu_r['error'], 'last good copy' ) && file_get_contents( $vu_prod_file ) === $vu_good_json );
$GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::FEED_META ]['production_fetched'] = time() - RW_Maint_Vulnerabilities::KEEP_GOOD_FOR - 10;
$vu_http = array( array( 'code' => 401 ) );
$vu_r    = RW_Maint_Vulnerabilities::fetch_production_feed();
rw_test( 'RG-96 a copy older than 7 days is not served when the reader returns 401', 'failed' === $vu_r['source'] && array() === $vu_r['files'] );

$vu_reset();
file_put_contents( $vu_prod_file, $vu_good_json );
$GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::FEED_META ] = array( 'production_fetched' => time() - ( 6 * 86400 ) );
$vu_http = array( array( 'code' => 200, 'body' => $vu_status_body( $vu_feed_row( 'failed' ) ) ) );
$vu_r    = RW_Maint_Vulnerabilities::fetch_production_feed();
rw_test( 'RG-96 feed-not-ready (409) does not download and keeps the 6-day copy', 'fallback' === $vu_r['source'] && 409 === $vu_r['code'] && 1 === count( $vu_calls ) && false !== strpos( $vu_calls[0]['url'], '/status' ) && false === strpos( $vu_calls[0]['url'], '/feeds/' ) && array( $vu_prod_file ) === $vu_r['files'] && false !== strpos( $vu_r['error'], 'HTTP 409' ) );
$GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::FEED_META ]['production_fetched'] = time() - RW_Maint_Vulnerabilities::KEEP_GOOD_FOR - 10;
$vu_calls = array();
$vu_http  = array( array( 'code' => 200, 'body' => $vu_status_body( $vu_feed_row( 'failed' ) ) ) );
$vu_r     = RW_Maint_Vulnerabilities::fetch_production_feed();
rw_test( 'RG-96 a 409 with no copy inside 7 days is a failure, not a clean check', 'failed' === $vu_r['source'] && array() === $vu_r['files'] && 1 === count( $vu_calls ) );

$vu_plain_sha = hash( 'sha256', $vu_good_json );
$vu_reset();
file_put_contents( $vu_prod_file, $vu_good_json );
$GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::FEED_META ] = array( 'production_fetched' => time() - 90000 );
$vu_http = array( array( 'code' => 200, 'body' => $vu_status_body( $vu_feed_row( 'fresh', $vu_plain_sha ) ) ), array( 'code' => 200, 'body' => $vu_good_json ) );
$vu_r    = RW_Maint_Vulnerabilities::fetch_production_feed();
rw_test( 'RG-96 a matching sha256 skips the feed download', 'cached' === $vu_r['source'] && 1 === count( $vu_calls ) && $vu_bearer_ok() && file_get_contents( $vu_prod_file ) === $vu_good_json );

$vu_gz_sha = hash( 'sha256', $vu_good_json );
$vu_reset();
$vu_http = array(
	array( 'code' => 200, 'body' => $vu_status_body( $vu_feed_row( 'fresh', $vu_gz_sha ) ) ),
	array(
		'code'    => 200,
		'body'    => $vu_gz,
		'headers' => array(
			'content-encoding' => 'gzip',
			'content-length'   => (string) strlen( $vu_gz ),
			'x-rw-feed-sha256' => $vu_gz_sha,
			'x-rw-feed-state'  => 'fresh',
			'etag'             => '"sha256-' . $vu_gz_sha . '"',
		),
	),
);
$vu_r = RW_Maint_Vulnerabilities::fetch_production_feed();
rw_test( 'RG-96 a gzip feed is stored as JSON after the reader sha256 matches', 'fresh' === $vu_r['source'] && 2 === count( $vu_calls ) && false !== strpos( $vu_calls[1]['url'], '/feeds/production' ) && false !== strpos( (string) $vu_calls[1]['headers']['Accept-Encoding'], 'gzip' ) && file_get_contents( $vu_prod_file ) === $vu_good_json && array() === $vu_parts() );

$vu_reset();
$vu_http = array(
	array( 'code' => 200, 'body' => $vu_status_body( $vu_feed_row( 'fresh' ) ) ),
	array( 'code' => 200, 'body' => $vu_good_json, 'headers' => array( 'x-rw-feed-sha256' => str_repeat( 'ab', 32 ) ) ),
	array( 'code' => 200, 'body' => $vu_good_json, 'headers' => array( 'x-rw-feed-sha256' => $vu_plain_sha ) ),
);
$vu_r = RW_Maint_Vulnerabilities::fetch_production_feed();
rw_test( 'RG-96 a sha256 mismatch is rejected once and not cached', 'failed' === $vu_r['source'] && 2 === count( $vu_calls ) && ! file_exists( $vu_prod_file ) && false !== strpos( $vu_r['error'], 'sha256' ) );

$vu_reset();
file_put_contents( $vu_prod_file, $vu_old_json );
$vu_old_sha = hash( 'sha256', $vu_old_json );
$GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::FEED_META ] = array(
	'production_fetched' => time() - 90000,
	'production_fetched_etag' => '"sha256-' . $vu_old_sha . '"',
);
$vu_http = array(
	array( 'code' => 200, 'body' => $vu_status_body( $vu_feed_row( 'cached', $vu_plain_sha ) ) ),
	array( 'code' => 304, 'headers' => array( 'x-rw-feed-state' => 'cached', 'etag' => '"sha256-' . $vu_old_sha . '"' ) ),
);
$vu_r = RW_Maint_Vulnerabilities::fetch_production_feed();
rw_test( 'RG-96 If-None-Match is sent and a 304 keeps the local file', 'cached' === $vu_r['source'] && 2 === count( $vu_calls ) && isset( $vu_calls[1]['headers']['If-None-Match'] ) && '"sha256-' . $vu_old_sha . '"' === $vu_calls[1]['headers']['If-None-Match'] && file_get_contents( $vu_prod_file ) === $vu_old_json );

$vu_reset();
$vu_http = array(
	array( 'code' => 200, 'body' => $vu_status_body( $vu_feed_row( 'fresh', $vu_plain_sha ) ) ),
	array( 'code' => 409, 'body' => '{"schema":"reactwoo.wordfence-feed/v1","state":"failed","error":"no usable copy","feed":"production","generation":"current"}' ),
);
$vu_r = RW_Maint_Vulnerabilities::fetch_production_feed();
rw_test( 'RG-96 an HTTP 409 from the feed URL is not cached', 'failed' === $vu_r['source'] && 409 === $vu_r['code'] && 2 === count( $vu_calls ) && ! file_exists( $vu_prod_file ) && false !== strpos( $vu_r['error'], 'HTTP 409' ) );

$vu_saved_base = $GLOBALS['rw_filters']['rw_maint_vuln_feed_base'];
$GLOBALS['rw_filters']['rw_maint_vuln_feed_base'] = static function () {
	return '';
};
$vu_reset();
$vu_http = array( array( 'code' => 200, 'body' => $vu_good_json ) );
$vu_r    = RW_Maint_Vulnerabilities::fetch_production_feed();
$vu_ref  = RW_Maint_Vulnerabilities::refresh_feeds();
rw_test( 'RG-96 a half-configured reader does not fall back to Wordfence', 'central' === RW_Maint_Vulnerabilities::feed_mode() && ! RW_Maint_Vulnerabilities::central_configured() && 'failed' === $vu_r['source'] && array() === $vu_calls && false !== strpos( $vu_r['error'], 'RW_MAINT_WFI_FEED_URL' ) && false === strpos( $vu_r['error'], 'www.wordfence.com' ) && empty( $vu_ref['skipped'] ) && false !== strpos( (string) $vu_ref['error'], 'WORDFENCE_FEED_READ_TOKEN' ) && array() === $vu_calls );
$GLOBALS['rw_filters']['rw_maint_vuln_feed_base'] = $vu_saved_base;

$vu_scan_json = json_encode( array( 'cf7-2020-35489' => $vu_cf7_scan ) );
$vu_prod_json = json_encode( array( 'cf7-2020-35489' => $vu_prod ) );
$vu_scan_file = $vu_dir . '/wfi-scanner-feed.json';
$vu_posted    = array();
$GLOBALS['rw_filters']['rw_maint_vuln_inventory'] = static function () {
	return array( 'plugin:contact-form-7' => array( array( 'site' => 4, 'version' => '5.3.1' ) ) );
};
$GLOBALS['rw_filters']['rw_maint_events_post'] = static function () use ( &$vu_posted ) {
	return static function ( $route, $body ) use ( &$vu_posted ) {
		unset( $route );
		$vu_posted[] = $body;
		return array( 'received' => true );
	};
};
$vu_reset();
file_put_contents( $vu_scan_file, $vu_scan_json );
file_put_contents( $vu_prod_file, $vu_prod_json );
$GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::FEED_META ] = array( 'fetched' => time() - 60, 'production_fetched' => time() - 60 );
unset( $GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::FINDINGS ], $GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::STATUS ] );
$vu_scan  = RW_Maint_Vulnerabilities::run();
$vu_one   = count( $vu_posted );
$vu_found = get_option( RW_Maint_Vulnerabilities::FINDINGS, array() );
$vu_found = is_array( $vu_found ) ? reset( $vu_found ) : array();
$vu_scan2 = RW_Maint_Vulnerabilities::run();
rw_test( 'RG-96 a 30-minute scan uses the cached feeds and does not download', array() === $vu_calls && ! empty( $vu_scan['current'] ) && 1 === (int) $vu_scan['findings'] && 1 === (int) $vu_scan['scored'] && is_array( $vu_found ) && 8.1 === $vu_found['score'] && 'CVE-2020-35489' === $vu_found['cve'] && 1 === (int) $vu_scan['alerted'] && 1 === $vu_one && 1 === count( $vu_posted ) && 'vuln_found' === $vu_posted[0]['type'] && 0 === (int) $vu_scan2['alerted'] && array() === $vu_calls );
$GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::FEED_META ]['fetched'] = time() - 90000;
$GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::FEED_META ]['production_fetched'] = time() - 90000;
$vu_stale = RW_Maint_Vulnerabilities::run();
rw_test( 'RG-96 a scan of a feed older than 24 hours is not reported as up to date', array() === $vu_calls && empty( $vu_stale['current'] ) && false !== strpos( (string) $vu_stale['freshness'], 'Not an up-to-date security check' ) && 1 === (int) $vu_stale['findings'] && 'fallback' === $vu_stale['scanner_source'] );
$GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::FEED_META ]['fetched'] = time() - RW_Maint_Vulnerabilities::KEEP_GOOD_FOR - 10;
$GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::FINDINGS ] = array( 'keep' => array( 'site' => 4 ) );
$vu_oldscan = RW_Maint_Vulnerabilities::run();
rw_test( 'RG-96 a scan does not apply a feed older than 7 days', array() === $vu_calls && empty( $vu_oldscan['current'] ) && 'failed' === $vu_oldscan['scanner_source'] && array( 'keep' => array( 'site' => 4 ) ) === $GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::FINDINGS ] );

$GLOBALS['rw_filters']['rw_maint_vuln_lock'] = static function () {
	return false;
};
$vu_locked = RW_Maint_Vulnerabilities::run();
rw_test( 'RG-96 a second check does not overlap the one already running', ! empty( $vu_locked['skipped'] ) && array() === $vu_calls && false !== strpos( (string) $vu_locked['error'], 'already running' ) && array( 'keep' => array( 'site' => 4 ) ) === $GLOBALS['rw_options'][ RW_Maint_Vulnerabilities::FINDINGS ] );
unset( $GLOBALS['rw_filters']['rw_maint_vuln_lock'] );

$vu_reset();
$vu_http = array(
	array( 'code' => 200, 'body' => $vu_status_body( $vu_feed_row( 'fresh', $vu_plain_sha ), $vu_feed_row( 'fresh', hash( 'sha256', $vu_scan_json ) ) ) ),
	array( 'code' => 200, 'body' => $vu_scan_json, 'headers' => array( 'x-rw-feed-sha256' => hash( 'sha256', $vu_scan_json ), 'x-rw-feed-state' => 'fresh' ) ),
	array( 'code' => 200, 'body' => $vu_prod_json, 'headers' => array( 'x-rw-feed-sha256' => hash( 'sha256', $vu_prod_json ), 'x-rw-feed-state' => 'fresh' ) ),
);
$vu_ref = RW_Maint_Vulnerabilities::refresh_feeds();
$vu_urls = array();
foreach ( $vu_calls as $vu_c ) {
	$vu_urls[] = $vu_c['url'];
}
rw_test( 'RG-96 refresh reads both feeds from the central reader and not from Wordfence', empty( $vu_ref['skipped'] ) && 3 === count( $vu_calls ) && $vu_bearer_ok() && 'fresh' === $vu_ref['scanner']['source'] && 'fresh' === $vu_ref['production']['source'] && false === strpos( implode( ' ', $vu_urls ), 'www.wordfence.com' ) );

$vu_reset();
@rmdir( $vu_dir );
$GLOBALS['rw_filters'] = $vu_saved_filters;
$GLOBALS['rw_options'] = $vu_saved_options;
