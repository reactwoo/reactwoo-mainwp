<?php
/**
 * Site secrets are encrypted at rest (connector and portal).
 *
 * Order matters: constants cannot be undefined, so the generated-key path runs
 * first, then the wp-config salt path, then the explicit key constant.
 */

$rw_secret_box_options_before = isset( $GLOBALS['rw_options'] ) ? $GLOBALS['rw_options'] : array();

require_once __DIR__ . '/../reactwoo-support-connector/includes/class-rw-connector-secret-box.php';
require_once __DIR__ . '/../reactwoo-support-portal/includes/class-rw-portal-secret-box.php';
require_once __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-secret-box.php';
require_once __DIR__ . '/../reactwoo-support-connector/includes/class-rw-connector-signing.php';
require_once __DIR__ . '/../reactwoo-support-connector/includes/class-rw-connector-origin.php';
require_once __DIR__ . '/../reactwoo-support-connector/includes/class-rw-connector.php';

if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}
if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( $url ) {
		return (string) $url;
	}
}
if ( ! function_exists( 'current_time' ) ) {
	function current_time( $type, $gmt = 0 ) {
		unset( $type, $gmt );
		return gmdate( 'Y-m-d H:i:s' );
	}
}
if ( ! function_exists( 'wp_next_scheduled' ) ) {
	function wp_next_scheduled( $hook ) {
		return isset( $GLOBALS['rw_scheduled'][ $hook ] ) ? $GLOBALS['rw_scheduled'][ $hook ] : false;
	}
}
if ( ! function_exists( 'wp_schedule_event' ) ) {
	function wp_schedule_event( $timestamp, $recurrence, $hook ) {
		unset( $recurrence );
		$GLOBALS['rw_scheduled'][ $hook ] = $timestamp;
		return true;
	}
}
if ( ! function_exists( 'wp_clear_scheduled_hook' ) ) {
	function wp_clear_scheduled_hook( $hook ) {
		unset( $GLOBALS['rw_scheduled'][ $hook ] );
		return 1;
	}
}

$rw_box_normalise = static function ( $path, $cls, $ctx, $const, $opt, $pkg ) {
	return str_replace(
		array( $cls, $ctx, $const, $opt, $pkg ),
		array( 'X', 'P', 'K', 'k', 'N' ),
		preg_replace( '/Keep this class identical to [^\n]*/', '', file_get_contents( $path ) )
	);
};
$rw_box_connector = $rw_box_normalise( __DIR__ . '/../reactwoo-support-connector/includes/class-rw-connector-secret-box.php', 'RW_Connector_Secret_Box', 'reactwoo-support-connector', 'RW_CONNECTOR_ENCRYPTION_KEY', 'rw_connector_encryption_key', 'ReactWoo_Support_Connector' );
$rw_box_portal    = $rw_box_normalise( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-portal-secret-box.php', 'RW_Portal_Secret_Box', 'reactwoo-support-portal', 'RW_PORTAL_ENCRYPTION_KEY', 'rw_portal_encryption_key', 'ReactWoo_Support_Portal' );
$rw_box_maint     = $rw_box_normalise( __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-secret-box.php', 'RW_Maint_Secret_Box', 'reactwoo-maint-bridge', 'RW_MAINT_ENCRYPTION_KEY', 'rw_maint_encryption_key', 'ReactWoo_Maint_Bridge' );
rw_test( 'the portal and connector secret boxes are the same code', $rw_box_portal === $rw_box_connector );
rw_test( 'the bridge and connector secret boxes are the same code', $rw_box_maint === $rw_box_connector );

$opt = 'rw_connector_site_secret';
unset( $GLOBALS['rw_options'][ $opt ], $GLOBALS['rw_options']['rw_connector_encryption_key'], $GLOBALS['rw_options']['rw_connector_secret_state'] );

// 1. No usable salts: a random key is generated and kept.
rw_test( 'without salts the key is generated', 'generated' === RW_Connector_Secret_Box::key_source() );
$sealed_generated = RW_Connector_Secret_Box::seal( 'abc123secret', $opt );
rw_test( 'a sealed value carries the prefix and not the secret', 0 === strpos( $sealed_generated, 'rwsb1:' ) && false === strpos( $sealed_generated, 'abc123secret' ) );
$opened = RW_Connector_Secret_Box::open( $sealed_generated, $opt );
rw_test( 'a sealed value opens with the generated key', 'sealed' === $opened['state'] && 'abc123secret' === $opened['value'] );
rw_test( 'the generated key is stored once', is_string( get_option( 'rw_connector_encryption_key' ) ) && '' !== get_option( 'rw_connector_encryption_key' ) );

// 2. Salts in wp-config take over. Values sealed with another key become unreadable, not wrong.
define( 'AUTH_KEY', str_repeat( 'a1B2c3D4', 8 ) );
define( 'SECURE_AUTH_KEY', str_repeat( 'Z9y8X7w6', 8 ) );
rw_test( 'with real salts the key comes from wp-config', 'wordpress' === RW_Connector_Secret_Box::key_source() );
$other_key = RW_Connector_Secret_Box::open( $sealed_generated, $opt );
rw_test( 'a value sealed under a different key is reported unreadable', 'unreadable' === $other_key['state'] && '' === $other_key['value'] );

$sealed = RW_Connector_Secret_Box::seal( 'site-secret-value', $opt );
$back   = RW_Connector_Secret_Box::open( $sealed, $opt );
rw_test( 'seal and open round-trip with the salt key', 'sealed' === $back['state'] && 'site-secret-value' === $back['value'] );
$moved = RW_Connector_Secret_Box::open( $sealed, 'rw_site_secret_99' );
rw_test( 'a sealed value cannot be moved to another option', 'unreadable' === $moved['state'] );
$raw      = base64_decode( substr( $sealed, 6 ) );
$raw[ strlen( $raw ) - 1 ] = chr( ord( $raw[ strlen( $raw ) - 1 ] ) ^ 1 );
$tampered = RW_Connector_Secret_Box::open( 'rwsb1:' . base64_encode( $raw ), $opt );
rw_test( 'a tampered value is reported unreadable', 'unreadable' === $tampered['state'] );
$garbage = RW_Connector_Secret_Box::open( 'rwsb1:not-base64!!', $opt );
rw_test( 'a malformed value is reported unreadable', 'unreadable' === $garbage['state'] );
rw_test( 'two seals of the same secret differ', RW_Connector_Secret_Box::seal( 'same', $opt ) !== RW_Connector_Secret_Box::seal( 'same', $opt ) );

// Legacy plain text keeps working and is sealed on first read.
$GLOBALS['rw_options'][ $opt ] = 'legacy-plain-secret';
rw_test( 'the connector reads a legacy plain-text secret', 'legacy-plain-secret' === RW_Connector::get_site_secret() );
rw_test( 'reading a legacy secret re-seals it in place', 0 === strpos( (string) get_option( $opt ), 'rwsb1:' ) );
rw_test( 'the re-sealed secret still reads back', 'legacy-plain-secret' === RW_Connector::get_site_secret() );

// Enrolment stores sealed; an unreadable secret asks the admin to reconnect.
RW_Connector::persist_enrolment( 'https://reactwoo.com', 7, 'fresh-secret', array() );
rw_test( 'enrolment stores the secret sealed', 0 === strpos( (string) get_option( $opt ), 'rwsb1:' ) && 'fresh-secret' === RW_Connector::get_site_secret() );
$GLOBALS['rw_options'][ $opt ] = $sealed_generated;
rw_test( 'an unreadable secret is treated as missing', '' === RW_Connector::get_site_secret() );
rw_test( 'an unreadable secret is recorded for the admin notice', 'unreadable' === get_option( 'rw_connector_secret_state' ) );
$unsigned = RW_Connector_Signing::verify_request( new WP_REST_Request( '{}', array(), 'POST', '/reactwoo-connector/v2/status' ) );
rw_test( 'signed routes refuse requests while the secret is unreadable', is_wp_error( $unsigned ) );
RW_Connector::persist_enrolment( 'https://reactwoo.com', 7, 'fresh-secret', array() );
rw_test( 'reconnecting clears the unreadable state', false === get_option( 'rw_connector_secret_state' ) );
RW_Connector::clear_enrolment();
rw_test( 'disconnecting removes the stored secret', false === get_option( $opt ) );

// Portal: one sealed option per site.
$popt = 'rw_site_secret_12';
RW_Portal_Secret_Box::store( $popt, 'portal-site-secret' );
$pread = RW_Portal_Secret_Box::read( $popt );
rw_test( 'the portal stores site secrets sealed', 0 === strpos( (string) get_option( $popt ), 'rwsb1:' ) && 'portal-site-secret' === $pread['value'] );
$cross = RW_Portal_Secret_Box::open( RW_Connector_Secret_Box::seal( 'x', $popt ), $popt );
rw_test( 'a connector-sealed value does not open in the portal', 'unreadable' === $cross['state'] );

// 3. An explicit key constant wins over the salts.
define( 'RW_CONNECTOR_ENCRYPTION_KEY', bin2hex( str_repeat( "\x07", 32 ) ) );
rw_test( 'an explicit key constant takes priority', 'constant' === RW_Connector_Secret_Box::key_source() );
$with_constant = RW_Connector_Secret_Box::open( RW_Connector_Secret_Box::seal( 'k', $opt ), $opt );
rw_test( 'seal and open round-trip with the constant key', 'k' === $with_constant['value'] );

unset( $GLOBALS['rw_options'][ $opt ], $GLOBALS['rw_options'][ $popt ], $GLOBALS['rw_options']['rw_connector_secret_state'] );

// Settings fields: blank keeps, sealed passes through, new values are normalised and sealed.
$mopt = 'rw_maint_mainwp_key';
$GLOBALS['rw_options'][ $mopt ] = 'plain-legacy-key';
rw_test( 'a blank settings submission keeps the stored value', 'plain-legacy-key' === RW_Maint_Secret_Box::sanitize_setting( '', $mopt ) );
$fresh = RW_Maint_Secret_Box::sanitize_setting( '  new-bearer-token  ', $mopt );
$fresh_open = RW_Maint_Secret_Box::open( $fresh, $mopt );
rw_test( 'a new settings value is trimmed and sealed', 0 === strpos( $fresh, 'rwsb1:' ) && 'new-bearer-token' === $fresh_open['value'] );
rw_test( 'an already sealed value passes through unchanged', $fresh === RW_Maint_Secret_Box::sanitize_setting( $fresh, $mopt ) );
$hex = RW_Maint_Secret_Box::sanitize_setting( 'shared-phrase', 'rw_maint_portal_secret', static function ( $v ) { return hash( 'sha256', $v ); } );
$hex_open = RW_Maint_Secret_Box::open( $hex, 'rw_maint_portal_secret' );
rw_test( 'the normaliser runs before sealing', hash( 'sha256', 'shared-phrase' ) === $hex_open['value'] );
rw_test( 'has() reports a stored secret', RW_Maint_Secret_Box::has( $mopt ) && ! RW_Maint_Secret_Box::has( 'rw_maint_nothing_here' ) );
unset( $GLOBALS['rw_options'][ $mopt ] );

$GLOBALS['rw_options'] = $rw_secret_box_options_before;
$GLOBALS['rw_scheduled'] = array();
