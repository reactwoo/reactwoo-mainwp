<?php
/**
 * Child process for tests/connector-branding.php: runs the admin footer
 * filter with RW_CONNECTOR_BRANDING set to false, as a wp-config opt-out.
 */
define( 'ABSPATH', sys_get_temp_dir() . '/' );
define( 'RW_CONNECTOR_BRANDING', false );
$GLOBALS['opts'] = array( 'rw_connector_site_id' => 9 );
function get_option( $k, $d = false ) { return isset( $GLOBALS['opts'][ $k ] ) ? $GLOBALS['opts'][ $k ] : $d; }
function apply_filters( $h, $v ) { return $v; }
function add_filter() { return true; }
function add_action() { return true; }
function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
function wp_parse_url( $u, $c = -1 ) { return parse_url( (string) $u, $c ); }
function esc_url( $u ) { return (string) $u; }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_html__( $s, $d = null ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }

require_once __DIR__ . '/../../reactwoo-support-connector/includes/class-rw-connector-branding.php';

echo json_encode(
	array(
		'enabled' => RW_Connector_Branding::enabled(),
		'branded' => RW_Connector_Branding::admin_footer( 'Managed by <a href="https://reactwoo.com/">ReactWoo</a>' ),
		'plain'   => RW_Connector_Branding::admin_footer( 'Thank you for creating with WordPress.' ),
		'empty'   => RW_Connector_Branding::admin_footer( '' ),
	)
);
