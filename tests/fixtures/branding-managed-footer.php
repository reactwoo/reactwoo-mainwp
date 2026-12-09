<?php
/**
 * Child process for tests/connector-branding.php: runs the admin footer
 * filter with the site-management plugin loaded, for each of its
 * dashboard-footer branding settings. That plugin echoes its footer line
 * directly and returns null, so the connector receives null or ''.
 */
define( 'ABSPATH', sys_get_temp_dir() . '/' );
require_once __DIR__ . '/child-651-branding-stub.php'; // defines the namespaced branding class, no version constant
$GLOBALS['opts'] = array( 'rw_connector_site_id' => 9 );
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['opts'] ) ? $GLOBALS['opts'][ $k ] : $d; }
function apply_filters( $h, $v ) { return $v; }
function add_filter() { return true; }
function add_action() { return true; }
function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
function wp_parse_url( $u, $c = -1 ) { return parse_url( (string) $u, $c ); }
function sanitize_text_field( $s ) { return trim( (string) $s ); }
function esc_url( $u ) { return (string) $u; }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_html__( $s, $d = null ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }

require_once __DIR__ . '/../../reactwoo-support-connector/includes/class-rw-connector-branding.php';

$opt    = 'main' . 'wp_child_branding_settings';
$line   = 'Managed by <a href="https://reactwoo.com/">ReactWoo</a>';
$on     = array(
	'branding_ext_enabled' => 'Y',
	'disable_wp_branding'  => 'N',
	'extra_settings'       => array( 'dashboard_footer' => $line ),
);
$cases  = array(
	'footer_set'          => $on,
	'footer_empty'        => array_merge( $on, array( 'extra_settings' => array( 'dashboard_footer' => '' ) ) ),
	'no_extra'            => array( 'branding_ext_enabled' => 'Y' ),
	'ext_disabled'        => array_merge( $on, array( 'branding_ext_enabled' => 'N' ) ),
	'wp_branding_off'     => array_merge( $on, array( 'disable_wp_branding' => 'Y' ) ),
	'cancelled'           => array_merge( $on, array( 'branding_disconnected' => 'yes' ) ),
	'cancelled_preserved' => array_merge( $on, array( 'branding_disconnected' => 'yes', 'preserve_branding' => 1 ) ),
	'not_stored'          => null,
);
$out = array();
foreach ( $cases as $name => $settings ) {
	if ( null === $settings ) {
		unset( $GLOBALS['opts'][ $opt ] );
	} else {
		$GLOBALS['opts'][ $opt ] = $settings;
	}
	$out[ $name ] = array(
		'printed' => RW_Connector_Branding::managed_footer_printed(),
		'null'    => RW_Connector_Branding::admin_footer( null ),
		'empty'   => RW_Connector_Branding::admin_footer( '' ),
		'plain'   => RW_Connector_Branding::admin_footer( 'Thank you for creating with WordPress.' ),
	);
}
echo json_encode( $out );
