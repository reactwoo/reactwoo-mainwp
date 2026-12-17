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
