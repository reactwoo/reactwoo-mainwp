<?php
/**
 * Every portal and bridge stylesheet must have balanced braces outside
 * comments and strings. One missing "}" makes browsers drop every rule
 * after it (it hid the monthly report styles from 0.5.39).
 */

$cb_files = array_merge(
	(array) glob( __DIR__ . '/../reactwoo-support-portal/assets/css/*.css' ),
	(array) glob( __DIR__ . '/../reactwoo-maint-bridge/assets/css/*.css' ),
	(array) glob( __DIR__ . '/../reactwoo-connector/assets/css/*.css' )
);
$cb_bad = array();
foreach ( $cb_files as $cb_file ) {
	$cb_css   = (string) file_get_contents( $cb_file );
	$cb_css   = (string) preg_replace( '#/\*.*?\*/#s', '', $cb_css );
	$cb_css   = (string) preg_replace( '/"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'/', '""', $cb_css );
	$cb_depth = 0;
	$cb_line  = 0;
	foreach ( explode( "\n", $cb_css ) as $cb_n => $cb_l ) {
		$cb_depth += substr_count( $cb_l, '{' ) - substr_count( $cb_l, '}' );
		if ( $cb_depth < 0 && 0 === $cb_line ) {
			$cb_line = $cb_n + 1;
		}
	}
	if ( 0 !== $cb_depth || $cb_line ) {
		$cb_bad[] = basename( $cb_file ) . ' (depth ' . $cb_depth . ')';
	}
}
rw_test( 'CSS every stylesheet has balanced braces' . ( $cb_bad ? ': ' . implode( ', ', $cb_bad ) : '' ), count( $cb_files ) > 0 && array() === $cb_bad );
