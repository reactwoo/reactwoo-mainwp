<?php
/**
 * Standalone fixture checks: php tests/security-controls.php
 */

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
require_once __DIR__ . '/../reactwoo-support-connector/includes/class-rw-connector-security-controls.php';

$cases = array(
	array( array( true, true, false ), array( 'fail', 'fail' ) ),
	array( array( false, null, true ), array( 'pass', 'pass' ) ),
	array( array( null, false, null ), array( 'pass', 'unknown' ) ),
	array( array( true, null, null ), array( 'unknown', 'unknown' ) ),
	array( array( null, true, false ), array( 'unknown', 'fail' ) ),
);
foreach ( $cases as $case ) {
	$actual = array_values( RW_Connector_Security_Controls::assess( ...$case[0] ) );
	if ( function_exists( 'rw_test' ) ) {
		rw_test( 'security control fixture', $actual === $case[1] );
		continue;
	}
	if ( $actual !== $case[1] ) {
		fwrite( STDERR, "Security control fixture failed\n" );
		exit( 1 );
	}
}
if ( ! function_exists( 'rw_test' ) ) {
	echo "Security control fixtures passed\n";
}

require_once __DIR__ . '/../reactwoo-support-connector/includes/class-rw-connector-security-assessment.php';

$flags = array( 'debug' => true, 'debug_display' => true, 'file_edit' => true, 'admin_https' => false );
$plugins = array(
	'contact-form-7/wp-contact-form-7.php' => array( 'Version' => '5.3.1', 'Description' => 'not-exported-description' ),
	'hello.php' => array( 'Version' => '1.7.2' ),
	'duplicate/a.php' => array( 'Version' => '1.0' ),
	'duplicate/b.php' => array( 'Version' => '2.0' ),
	'duplicate/c.php' => array( 'Version' => '3.0' ),
	'../private.php' => array( 'Version' => '1.0' ),
	'bad-version/main.php' => array( 'Version' => 'not a version' ),
);
$themes = array( 'twentytwentyfour' => '1.3', 'broken' => null, 'nested/private' => '1.0' );
$snapshot = RW_Connector_Security_Assessment::snapshot( false, $flags, '6.8.3', '8.3.1', $plugins, $themes, 1700000000 );
$unknown = RW_Connector_Security_Assessment::snapshot( false, array(), null, 'unknown', null, null, 1700000000 );
$multi = RW_Connector_Security_Assessment::snapshot( true, $flags, '6.8.3', '8.3.1', $plugins, $themes, 1700000000 );
$oversize = RW_Connector_Security_Assessment::snapshot( false, array(), '', null, array_fill( 0, 501, array( 'Version' => '1.0' ) ), array(), 1700000000 );
$clean = RW_Connector_Security_Assessment::snapshot( false, array( 'debug' => false, 'file_edit' => false, 'admin_https' => true ), '6.8.3', '8.3.1', array(), array(), 1700000000 );
$invalid = RW_Connector_Security_Assessment::snapshot( false, array( 'debug' => 'true', 'debug_display' => 1, 'file_edit' => 1, 'admin_https' => 'true' ), null, null, array(), array(), 1700000000 );
$reverse = RW_Connector_Security_Assessment::snapshot( false, $flags, '6.8.3', '8.3.1', array_reverse( $plugins, true ), $themes, 1700000000 );
$serialized = json_encode( $snapshot );
$checks = array(
	'configuration checks separate hardening policy from exploit proof' => array_column( $snapshot['checks'], 'state' ) === array( 'fail', 'pass', 'fail' ),
	'failures are low-severity policy observations' => array_column( $snapshot['checks'], 'severity' ) === array( 'low', 'informational', 'low' ),
	'observation has stable IDs, source revision and UTC time' => array_column( $snapshot['checks'], 'control_id' ) === array( 'wp.debug_display_policy', 'wp.file_edit_policy', 'wp.admin_https_policy' ) && '2023-11-14T22:13:20Z' === $snapshot['observed_at'] && 'native-policy.v1.1' === $snapshot['source_revision'],
	'core and running PHP versions retained' => '6.8.3' === $snapshot['inventory']['core'] && '8.3.1' === $snapshot['inventory']['php'],
	'only conventional unique plugin slugs and versions exported' => $snapshot['inventory']['plugins'] === array( 'state' => 'partial', 'rows' => array( array( 'slug' => 'contact-form-7', 'version' => '5.3.1' ), array( 'slug' => 'hello', 'version' => '1.7.2' ) ) ),
	'broken or nested themes prevent complete metadata' => $snapshot['inventory']['themes'] === array( 'state' => 'partial', 'rows' => array( array( 'slug' => 'twentytwentyfour', 'version' => '1.3' ) ) ),
	'raw metadata and file paths are omitted' => false === strpos( $serialized, 'not-exported-description' ) && false === strpos( $serialized, 'wp-contact-form-7.php' ) && false === strpos( $serialized, 'private' ),
	'missing policy and inventory are unknown not pass' => array_column( $unknown['checks'], 'state' ) === array( 'unknown', 'unknown', 'unknown' ) && null === $unknown['inventory']['core'] && 'unknown' === $unknown['inventory']['plugins']['state'],
	'multisite scope holds every check and omits inventory' => 'multisite_unverified' === $multi['scope'] && array_column( $multi['checks'], 'state' ) === array( 'manual_required', 'manual_required', 'manual_required' ) && null === $multi['inventory']['core'] && array() === $multi['inventory']['plugins']['rows'],
	'oversized inventory cannot become a truncated success' => $oversize['inventory']['plugins'] === array( 'state' => 'unknown', 'rows' => array() ),
	'empty metadata is never removal or safety evidence' => false === $clean['inventory']['absence_is_evidence'] && 'metadata_only' === $clean['inventory']['plugins']['state'],
	'HTTPS policy can pass without declaring transport safe' => array_column( $clean['checks'], 'state' ) === array( 'pass', 'fail', 'pass' ),
	'non-boolean policies are unknown' => array_column( $invalid['checks'], 'state' ) === array( 'unknown', 'unknown', 'unknown' ),
	'duplicate handling and row ordering are deterministic' => $snapshot === $reverse,
);
foreach ( $checks as $label => $passed ) {
	if ( function_exists( 'rw_test' ) ) {
		rw_test( 'security assessment: ' . $label, $passed );
		continue;
	}
	if ( ! $passed ) {
		fwrite( STDERR, 'Security assessment fixture failed: ' . $label . "\n" );
		exit( 1 );
	}
}
if ( ! function_exists( 'rw_test' ) ) {
	echo "Security assessment fixtures passed\n";
}

require __DIR__ . '/security-http-assessment.php';
