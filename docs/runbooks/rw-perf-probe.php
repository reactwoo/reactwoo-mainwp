<?php
/**
 * Plugin Name: ReactWoo perf probe (temporary)
 * Description: P1-12 only. Adds an X-RW-Peak-Mem header to logged-out front-end
 * responses. Copy to wp-content/mu-plugins/ for the test, delete afterwards.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
add_action(
	'shutdown',
	static function () {
		if ( ! is_admin() && ! headers_sent() && ! is_user_logged_in() ) {
			header( 'X-RW-Peak-Mem: ' . memory_get_peak_usage( true ) );
		}
	},
	0
);
// The header must be sent before output; buffer the front end for the test.
add_action( 'template_redirect', static function () { ob_start(); }, 0 );
