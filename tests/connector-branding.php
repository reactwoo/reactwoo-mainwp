<?php
/**
 * P2-01: connector branding (login logo, link, title, accent, admin footer).
 */

foreach ( array(
	'wp_style_is'         => static function () { return ! empty( $GLOBALS['cb_login_enqueued'] ); },
	'wp_add_inline_style' => static function ( $handle, $css ) { $GLOBALS['cb_inline'][ $handle ][] = $css; return true; },
	'plugins_url'         => static function ( $path, $file ) { return 'https://example.com/wp-content/plugins/reactwoo-support-connector/' . ltrim( $path, '/' ); },
) as $cb_fn => $cb_impl ) {
	if ( ! function_exists( $cb_fn ) ) {
		$GLOBALS[ 'cb_stub_' . $cb_fn ] = $cb_impl;
		eval( 'function ' . $cb_fn . '() { return call_user_func_array( $GLOBALS["cb_stub_' . $cb_fn . '"], func_get_args() ); }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged
	}
}
require_once __DIR__ . '/../reactwoo-support-connector/includes/class-rw-connector-branding.php';

$cb_site_saved    = get_option( 'rw_connector_site_id', null );
$cb_profile_saved = get_option( RW_Connector_Branding::OPTION, null );
$cb_filters_saved = isset( $GLOBALS['rw_filters'] ) ? $GLOBALS['rw_filters'] : array();
delete_option( RW_Connector_Branding::OPTION );

// Not connected: WordPress defaults stay.
delete_option( 'rw_connector_site_id' );
rw_test( 'P2-01 a site that is not connected keeps the WordPress login link and footer', 'https://wordpress.org/' === RW_Connector_Branding::login_url( 'https://wordpress.org/' ) && 'Thank you' === RW_Connector_Branding::admin_footer( 'Thank you' ) && 'Powered by WordPress' === RW_Connector_Branding::login_title( 'Powered by WordPress' ) );
$cb_styles = static function () {
	$GLOBALS['cb_inline'] = array();
	ob_start();
	RW_Connector_Branding::login_styles();
	$printed = (string) ob_get_clean();
	return $printed . ( isset( $GLOBALS['cb_inline']['login'][0] ) ? $GLOBALS['cb_inline']['login'][0] : '' );
};
rw_test( 'P2-01 and gets no login styles', '' === $cb_styles() );

// Connected: ReactWoo profile.
update_option( 'rw_connector_site_id', 601, false );
rw_test( 'P2-01 the login logo links to the maintainer', 'https://reactwoo.com/' === RW_Connector_Branding::login_url( 'https://wordpress.org/' ) );
rw_test( 'P2-01 the login logo has an accessible name', 'Maintained by ReactWoo' === RW_Connector_Branding::login_title( 'Powered by WordPress' ) );
$cb_footer = RW_Connector_Branding::admin_footer( 'Thank you for creating with WordPress.' );
rw_test( 'P2-01 the admin footer says Managed by ReactWoo, linked, with a new-tab warning', 'Managed by <a href="https://reactwoo.com/" target="_blank" rel="noopener">ReactWoo<span class="screen-reader-text"> (opens in a new tab)</span></a>' === $cb_footer );
$cb_css = $cb_styles();
rw_test( 'P2-01 the login styles use the bundled logo at 213x64 and the accent colour', false !== strpos( $cb_css, 'url("' . RW_Connector_Branding::asset_url( 'reactwoo-login-logo.svg' ) . '")' ) && false !== strpos( RW_Connector_Branding::asset_url( 'x.png' ), 'reactwoo-support-connector/assets/branding/x.png' ) && false !== strpos( $cb_css, 'width:min(100%,213px)' ) && false !== strpos( $cb_css, 'height:64px' ) && false !== strpos( $cb_css, '#7D4DFF' ) );
rw_test( 'P2-01 focus stays visible on the login page', false !== strpos( $cb_css, 'outline:2px solid #7D4DFF' ) );
rw_test( 'P2-01 the bundled logo is in the plugin', is_file( __DIR__ . '/../reactwoo-support-connector/assets/branding/reactwoo-login-logo.svg' ) && is_file( __DIR__ . '/../reactwoo-support-connector/assets/branding/index.php' ) );

// An agency profile (P2-13) overrides field by field; bad values fall back.
update_option(
	RW_Connector_Branding::OPTION,
	array(
		'name'       => 'Acme Web Care',
		'url'        => 'https://acme.example/',
		'login_logo' => 'https://acme.example/logo.png',
		'accent'     => '#0A7c55',
		'footer'     => 'Looked after by {name}',
		'logo_width' => '240',
	),
	false
);
$cb_p = RW_Connector_Branding::profile();
rw_test( 'P2-01 an agency profile replaces the name, link, logo, colour and footer', 'Acme Web Care' === $cb_p['name'] && 'https://acme.example/' === $cb_p['url'] && 'https://acme.example/logo.png' === $cb_p['login_logo'] && '#0A7C55' === $cb_p['accent'] && '240' === $cb_p['logo_width'] && '64' === $cb_p['logo_height'] );
rw_test( 'P2-01 the agency footer reads naturally', 0 === strpos( RW_Connector_Branding::admin_footer( '' ), 'Looked after by <a href="https://acme.example/"' ) );

$cb_bad = RW_Connector_Branding::sanitise(
	array(
		'name'       => '<script>alert(1)</script>',
		'url'        => 'javascript:alert(1)',
		'login_logo' => 'http://insecure.example/logo.png',
		'accent'     => 'red;}body{display:none',
		'footer'     => str_repeat( 'x', 121 ),
		'logo_width' => '5000',
		'extra'      => 'ignored',
	)
);
rw_test( 'P2-01 unsafe profile values are dropped (script URL, plain http, CSS injection, oversize)', ! isset( $cb_bad['url'], $cb_bad['login_logo'], $cb_bad['accent'], $cb_bad['footer'], $cb_bad['logo_width'], $cb_bad['extra'] ) && ( ! isset( $cb_bad['name'] ) || false === strpos( $cb_bad['name'], '<' ) ) );
$cb_css = RW_Connector_Branding::login_css( array_merge( RW_Connector_Branding::defaults(), array( 'login_logo' => 'https://x.example/a.png")}body{display:none', 'accent' => 'red;}x{' ) ) );
rw_test( 'P2-01 the login CSS cannot be broken out of even if a bad value reaches it', false === strpos( $cb_css, '")}body' ) && false === strpos( $cb_css, 'red;}' ) && false !== strpos( $cb_css, '#7D4DFF' ) );
rw_test( 'P2-01 the footer escapes the maintainer name', false === strpos( RW_Connector_Branding::admin_footer( '' ), '<script' ) );
update_option( RW_Connector_Branding::OPTION, array( 'name' => 'Acme <b>Bold</b>', 'footer' => 'By {name} <i>' ), false );
$cb_f = RW_Connector_Branding::admin_footer( '' );
rw_test( 'P2-01 a stored profile cannot add HTML to the footer', false === strpos( $cb_f, '<b>' ) && false === strpos( $cb_f, '<i>' ) );
delete_option( RW_Connector_Branding::OPTION );

// Duplicate footer: the incoming admin footer already says "Managed by ReactWoo".
$cb_incoming_branded = 'Managed by <a href="https://reactwoo.com/">ReactWoo</a>';
rw_test( '0.7.1 an incoming footer that already says Managed by ReactWoo is kept as is', $cb_incoming_branded === RW_Connector_Branding::admin_footer( $cb_incoming_branded ) );
$cb_incoming_case = 'managed by <a href="https://www.reactwoo.com">REACTWOO</a>';
rw_test( '0.7.1 the duplicate check ignores tags and letter case', $cb_incoming_case === RW_Connector_Branding::admin_footer( $cb_incoming_case ) );
rw_test( '0.7.1 a plain WordPress footer is replaced by the connector line', 0 === strpos( RW_Connector_Branding::admin_footer( 'Thank you for creating with WordPress.' ), 'Managed by <a href="https://reactwoo.com/"' ) );
rw_test( '0.7.1 an empty footer gets the connector line', 0 === strpos( RW_Connector_Branding::admin_footer( '' ), 'Managed by <a href="https://reactwoo.com/"' ) );

// Opt out.
$GLOBALS['rw_filters']['rw_connector_branding_enabled'] = static function () { return false; };
rw_test( 'P2-01 a site can switch branding off', 'https://wordpress.org/' === RW_Connector_Branding::login_url( 'https://wordpress.org/' ) && 'Thank you' === RW_Connector_Branding::admin_footer( 'Thank you' ) );
$GLOBALS['rw_filters'] = $cb_filters_saved;

// Opt out with the RW_CONNECTOR_BRANDING constant (own process, the constant is fixed once defined).
$cb_off = json_decode( (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/fixtures/branding-constant-off.php' ) . ' 2>&1' ), true );
rw_test( '0.7.1 RW_CONNECTOR_BRANDING=false still leaves the footer unchanged, branded or not', is_array( $cb_off ) && false === $cb_off['enabled'] && 'Managed by <a href="https://reactwoo.com/">ReactWoo</a>' === $cb_off['branded'] && 'Thank you for creating with WordPress.' === $cb_off['plain'] && '' === $cb_off['empty'] );

// Echo-and-null case: the site-management plugin's dashboard-footer branding
// echoes its line at priority 14 and returns null, so the connector gets null
// or ''. Its stored setting decides (own process, the version constant is fixed).
$cb_mg = json_decode( (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/fixtures/branding-managed-footer.php' ) . ' 2>&1' ), true );
$cb_own = 'Managed by <a href="https://reactwoo.com/" target="_blank" rel="noopener">ReactWoo<span class="screen-reader-text"> (opens in a new tab)</span></a>';
rw_test( '0.7.1-rc2 dashboard footer set and incoming null: the connector adds nothing', is_array( $cb_mg ) && true === $cb_mg['footer_set']['printed'] && '' === $cb_mg['footer_set']['null'] );
rw_test( '0.7.1-rc2 dashboard footer set and incoming empty string: the connector adds nothing', is_array( $cb_mg ) && '' === $cb_mg['footer_set']['empty'] );
rw_test( '0.7.1-rc2 dashboard footer set but branding kept after disconnect: still nothing added', is_array( $cb_mg ) && '' === $cb_mg['cancelled_preserved']['null'] );
foreach ( array( 'footer_empty', 'no_extra', 'ext_disabled', 'wp_branding_off', 'cancelled', 'not_stored' ) as $cb_case ) {
	rw_test( "0.7.1-rc2 no dashboard footer printed ({$cb_case}): the connector adds its line for null and empty", is_array( $cb_mg ) && false === $cb_mg[ $cb_case ]['printed'] && $cb_own === $cb_mg[ $cb_case ]['null'] && $cb_own === $cb_mg[ $cb_case ]['empty'] );
}

// rc3: the staging footer, reproduced with a stub of the 6.5.1 branding class
// (namespaced, callback array( &$this, 'admin_footer_text' ) at priority 14,
// echoes and returns null). No plugin version constant is defined.
$cb_hook = json_decode( (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/fixtures/branding-child-651-hook.php' ) . ' 2>&1' ), true );
$cb_plain_line = 'Managed by <a href="https://reactwoo.com/">ReactWoo</a>';
rw_test( '0.7.1-rc3 staging footer: the earlier branding callback is detected without a version constant', is_array( $cb_hook ) && true === $cb_hook['staging_footer_set']['detected'] );
rw_test( '0.7.1-rc3 staging footer: the rendered footer shows the line once', is_array( $cb_hook ) && $cb_plain_line === $cb_hook['staging_footer_set']['rendered'] );
rw_test( '0.7.1-rc3 no earlier branding callback (footer empty): the connector adds its line', is_array( $cb_hook ) && false === $cb_hook['footer_empty']['detected'] && $cb_own === $cb_hook['footer_empty']['rendered'] );
rw_test( '0.7.1-rc3 no earlier branding callback (branding extension disabled): the connector adds its line', is_array( $cb_hook ) && false === $cb_hook['ext_disabled']['detected'] && $cb_own === $cb_hook['ext_disabled']['rendered'] );
rw_test( '0.7.1-rc3 fallback when the hook list cannot be read: loaded branding class plus stored setting', is_array( $cb_hook ) && true === $cb_hook['fallback_setting_on']['detected'] );
$cb_stub_src = (string) file_get_contents( __DIR__ . '/fixtures/child-651-branding-stub.php' );
rw_test( '0.7.1-rc3 the stub keeps the 6.5.1 registration shape (namespace, class, priority 14, instance callback)', false !== strpos( $cb_stub_src, 'namespace ' . 'Main' . 'WP\\Child {' ) && false !== strpos( $cb_stub_src, 'class ' . 'Main' . 'WP_Child_Branding {' ) && false !== strpos( $cb_stub_src, "add_filter( 'admin_footer_text', array( &\$this, 'admin_footer_text' ), 14 );" ) );

// Printed directly when the login stylesheet handle is not queued, inline otherwise.
rw_test( 'P2-01 login styles are added inline to the login stylesheet, or printed in their own style tag', 1 === preg_match( '/^(<style id="rw-connector-branding">body\.login|body\.login)/', $cb_styles() ) );

// Wiring.
$cb_loader = (string) file_get_contents( __DIR__ . '/../reactwoo-support-connector/includes/class-rw-connector-loader.php' );
rw_test( 'P2-01 the login page loads only the branding class', false !== strpos( $cb_loader, "add_action( 'login_init', array( __CLASS__, 'load_login_branding' ), 0 );" ) && 1 === preg_match( "/function load_login_branding\(\) \{.*?require_once RW_CONNECTOR_DIR \. 'includes\/class-rw-connector-branding\.php';\s+RW_Connector_Branding::register_login\(\);/s", $cb_loader ) );
$cb_conn = (string) file_get_contents( __DIR__ . '/../reactwoo-support-connector/includes/class-rw-connector.php' );
rw_test( 'P2-01 the full connector registers branding', false !== strpos( $cb_conn, 'RW_Connector_Branding::register();' ) && false !== strpos( $cb_conn, "includes/class-rw-connector-branding.php'" ) );
rw_test( 'P2-01 branding never says MainWP', false === stripos( (string) file_get_contents( __DIR__ . '/../reactwoo-support-connector/includes/class-rw-connector-branding.php' ), 'mainwp' ) );

if ( null === $cb_site_saved ) {
	delete_option( 'rw_connector_site_id' );
} else {
	update_option( 'rw_connector_site_id', $cb_site_saved, false );
}
if ( null !== $cb_profile_saved ) {
	update_option( RW_Connector_Branding::OPTION, $cb_profile_saved, false );
}
