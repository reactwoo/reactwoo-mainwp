<?php
/**
 * Child process for tests/connector-branding.php: reproduces the staging
 * footer with the MainWP Child 6.5.1 branding stub. The stub registers
 * admin_footer_text at priority 14, echoes its line and returns null. No
 * plugin version constant is defined, as on staging.
 *
 * Prints the rendered footer for each case: what the stub echoed, plus what
 * the filter chain returns.
 */
define( 'ABSPATH', sys_get_temp_dir() . '/' );
$GLOBALS['opts']     = array( 'rw_connector_site_id' => 9 );
$GLOBALS['wp_filter'] = array();
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['opts'] ) ? $GLOBALS['opts'][ $k ] : $d; }
function apply_filters( $h, $v ) { return $v; }
function add_filter( $hook = null, $callback = null, $priority = 10 ) {
	if ( ! isset( $GLOBALS['wp_filter'][ $hook ] ) ) {
		$GLOBALS['wp_filter'][ $hook ] = new RW_Test_Hook();
	}
	$GLOBALS['wp_filter'][ $hook ]->add( $callback, $priority );
	return true;
}
function add_action() { return true; }
function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
function wp_parse_url( $u, $c = -1 ) { return parse_url( (string) $u, $c ); }
function esc_url( $u ) { return (string) $u; }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_html__( $s, $d = null ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function sanitize_text_field( $s ) { return trim( (string) $s ); }
function wp_kses_post( $s ) { return (string) $s; }

require_once __DIR__ . '/child-651-branding-stub.php';
require_once __DIR__ . '/../../reactwoo-support-connector/includes/class-rw-connector-branding.php';

$line = 'Managed by <a href="https://reactwoo.com/">ReactWoo</a>';
$on   = array(
	'branding_ext_enabled' => 'Y',
	'disable_wp_branding'  => 'N',
	'extra_settings'       => array( 'dashboard_footer' => $line ),
);
$cases = array(
	'staging_footer_set' => $on,
	'footer_empty'       => array_merge( $on, array( 'extra_settings' => array( 'dashboard_footer' => '' ) ) ),
	'ext_disabled'       => array_merge( $on, array( 'branding_ext_enabled' => 'N' ) ),
);

$out = array();
foreach ( $cases as $name => $settings ) {
	$GLOBALS['wp_filter'] = array();
	$GLOBALS['opts'][ 'main' . 'wp_child_branding_settings' ] = $settings;
	$child = new \MainWP\Child\MainWP_Child_Branding( $settings );
	$child->branding_init();
	// The connector's own filter, at its registered priority.
	add_filter( 'admin_footer_text', array( 'RW_Connector_Branding', 'admin_footer' ), RW_Connector_Branding::FOOTER_PRIORITY );

	// As wp-admin/admin-footer.php: echo apply_filters( 'admin_footer_text', ... ).
	ob_start();
	$returned = $GLOBALS['wp_filter']['admin_footer_text']->apply( 'Thank you for creating with WordPress.' );
	$echoed   = (string) ob_get_clean();

	$out[ $name ] = array(
		'detected' => RW_Connector_Branding::managed_footer_printed(),
		'rendered' => $echoed . (string) $returned,
	);
}

// Fallback: hook list unreadable, namespaced branding class loaded, setting on.
unset( $GLOBALS['wp_filter'] );
$GLOBALS['opts'][ 'main' . 'wp_child_branding_settings' ] = $on;
$out['fallback_setting_on'] = array( 'detected' => RW_Connector_Branding::managed_footer_printed() );

echo json_encode( $out );
