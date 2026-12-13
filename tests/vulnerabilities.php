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
rw_test( 'P3-07 only the affected install is reported, with the first fixed version above it', 1 === count( $vu_m ) && 11 === $vu_m[0]['site'] && '2.3.2' === $vu_m[0]['fixed_in'] && 7.2 === $vu_m[0]['score'] && 'CVE-2026-0001' === $vu_m[0]['cve'] );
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
rw_test( 'P3-07 uses the v3 Scanner Feed with a Bearer key from wp-config only', false !== strpos( $vu_src, "'https://www.wordfence.com/api/intelligence/v3/vulnerabilities/scanner'" ) && false !== strpos( $vu_src, "'Bearer ' . (string) constant( 'RW_MAINT_WFI_API_KEY' )" ) );
rw_test( 'P3-07 the feed is stored in a private folder', false !== strpos( $vu_src, "'rw-maint-private'" ) && false !== strpos( $vu_src, 'Require all denied' ) );
rw_test( 'P3-07 only high and critical findings raise incidents', 7.0 === RW_Maint_Vulnerabilities::ALERT_SCORE && false !== strpos( $vu_src, "\$f['score'] >= self::ALERT_SCORE" ) );
rw_test( 'P3-07 Wordfence Intelligence is credited', false !== strpos( RW_Maint_Vulnerabilities::ATTRIBUTION, 'Wordfence Intelligence' ) );
$vu_hub = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-hub-events.php' );
rw_test( 'P3-07 the portal files vuln_found with its own wording and credit', false !== strpos( $vu_hub, "'vuln_found'           => array( 'Security vulnerability: %s'" ) && false !== strpos( $vu_hub, 'Vulnerability data: Wordfence Intelligence.' ) && false !== strpos( $vu_hub, "case 'restore_drill_failed':" ) );
