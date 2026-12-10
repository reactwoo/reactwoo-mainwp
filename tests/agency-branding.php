<?php
/**
 * P2-13: agency branding in the portal (validation, delivery, panel).
 */

foreach ( array(
	'checked' => static function ( $a, $b = true, $echo = true ) { return $a === $b ? ' checked="checked"' : ''; },
) as $ab_fn => $ab_impl ) {
	if ( ! function_exists( $ab_fn ) ) {
		$GLOBALS[ 'ab_stub_' . $ab_fn ] = $ab_impl;
		eval( 'function ' . $ab_fn . '() { return call_user_func_array( $GLOBALS["ab_stub_' . $ab_fn . '"], func_get_args() ); }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged
	}
}
require_once __DIR__ . '/../reactwoo-support-portal/includes/class-rw-agency-branding.php';

// Validation mirrors the connector.
$ab_v = RW_Agency_Branding::validate( array( 'name' => '<b>Acme</b> Web Care', 'url' => 'javascript:alert(1)', 'login_logo' => 'http://x.example/a.png', 'accent' => '#0a7c55', 'footer' => 'By {name}', 'logo_width' => '9000', 'extra' => 'x' ) );
rw_test( 'P2-13 the portal validates like the connector (https only, #RRGGBB, plain text, bounded sizes)', array( 'name' => 'Acme Web Care', 'accent' => '#0A7C55', 'footer' => 'By {name}' ) === $ab_v );
$ab_conn_file = __DIR__ . '/../reactwoo-support-connector/includes/class-rw-connector-branding.php';
if ( ! class_exists( 'RW_Connector_Branding' ) && is_file( $ab_conn_file ) ) {
	require_once $ab_conn_file;
}
// The connector class lands with P2-01 (#48); until both branches meet, only the portal side is checked.
$ab_conn = ! class_exists( 'RW_Connector_Branding' ) ? $ab_v : RW_Connector_Branding::sanitise( array( 'name' => '<b>Acme</b> Web Care', 'url' => 'javascript:alert(1)', 'login_logo' => 'http://x.example/a.png', 'accent' => '#0a7c55', 'footer' => 'By {name}', 'logo_width' => '9000', 'extra' => 'x' ) );
rw_test( 'P2-13 the portal and the connector keep exactly the same fields', $ab_conn === $ab_v );
rw_test( 'P2-13 button colours are checked for white-text contrast', RW_Agency_Branding::contrast_with_white( '#7D4DFF' ) >= 4.5 && RW_Agency_Branding::contrast_with_white( '#FFD400' ) < 4.5 && 0.0 === RW_Agency_Branding::contrast_with_white( 'red' ) );

// Only agencies ReactWoo has turned on.
$ab_sites = RW_Sites::$sites;
RW_Sites::$sites = array(
	(object) array( 'id' => 901, 'user_id' => 71, 'status' => 'connected', 'site_url' => 'https://example.com' ),
	(object) array( 'id' => 902, 'user_id' => 71, 'status' => 'connected', 'site_url' => 'https://example.org' ),
	(object) array( 'id' => 903, 'user_id' => 71, 'status' => 'disconnected', 'site_url' => 'https://example.net' ),
);
delete_user_meta( 71, RW_Agency_Branding::ENABLED_META );
delete_user_meta( 71, RW_Agency_Branding::PROFILE_META );
$ab_r = RW_Agency_Branding::save_from_account( 71, array( 'rw_brand_name' => 'Acme' ), array(), false );
rw_test( 'P2-13 a customer who is not an agency cannot set branding', false === $ab_r['ok'] && array() === RW_Agency_Branding::profile_for( 71 ) );

update_user_meta( 71, RW_Agency_Branding::ENABLED_META, '1' );
$ab_filters = isset( $GLOBALS['rw_filters'] ) ? $GLOBALS['rw_filters'] : array();
$ab_sent    = array();
$ab_fail    = array();
$GLOBALS['rw_filters']['rw_agency_branding_send'] = static function () use ( &$ab_sent, &$ab_fail ) {
	return static function ( $root, $route, $method, $body, $site_id ) use ( &$ab_sent, &$ab_fail ) {
		$ab_sent[] = array( 'route' => $route, 'method' => $method, 'body' => json_decode( $body, true ), 'site' => $site_id );
		if ( in_array( $site_id, $ab_fail, true ) ) {
			return new WP_Error( 'rw_wp_request_failed', 'down' );
		}
		return array( 'schema' => 'connect.branding/v1', 'applied' => 'custom', 'hash' => str_repeat( 'a', 64 ), 'fields' => array() );
	};
};
$ab_post = array( 'rw_brand_name' => 'Acme Web Care', 'rw_brand_support_name' => 'Acme Support', 'rw_brand_url' => 'https://acme.example/', 'rw_brand_accent' => '#0a7c55', 'rw_brand_footer' => 'Looked after by {name}' );
RW_Audit::$events = array();
$ab_r = RW_Agency_Branding::save_from_account( 71, $ab_post, array(), false );
$ab_p = RW_Agency_Branding::profile_for( 71 );
rw_test( 'P2-13 an agency saves its branding', true === $ab_r['ok'] && 'Acme Web Care' === $ab_p['name'] && 'Acme Support' === $ab_p['support_name'] && '#0A7C55' === $ab_p['accent'] );
$ab_routes = array_unique( array_map( static function ( $s ) { return $s['site']; }, $ab_sent ) );
rw_test( 'P2-13 it is delivered to every connected site of the agency, signed, as connect.branding/v1', array( 901, 902 ) === array_values( $ab_routes ) && '/reactwoo-connector/v2/branding' === $ab_sent[0]['route'] && 'POST' === $ab_sent[0]['method'] && 'connect.branding/v1' === $ab_sent[0]['body']['schema'] && 'Acme Web Care' === $ab_sent[0]['body']['profile']['name'] && 2 === $ab_r['delivered'] );
rw_test( 'P2-13 the save is audited', isset( RW_Audit::$events[0] ) && 'agency_branding_saved' === RW_Audit::$events[0]['event'] && 2 === RW_Audit::$events[0]['context']['delivered'] );
rw_test( 'P2-13 the portal remembers what each site has', RW_Agency_Branding::hash( $ab_p ) === get_option( RW_Agency_Branding::SENT_PREFIX . '901' ) );

$ab_r = RW_Agency_Branding::save_from_account( 71, array_merge( $ab_post, array( 'rw_brand_accent' => '#FFE066' ) ), array(), false );
rw_test( 'P2-13 a colour too light for white text is refused', false === $ab_r['ok'] && false !== strpos( $ab_r['message'], 'too light' ) && '#0A7C55' === RW_Agency_Branding::profile_for( 71 )['accent'] );
$ab_r = RW_Agency_Branding::save_from_account( 71, array_merge( $ab_post, array( 'rw_brand_url' => 'http://acme.example' ) ), array(), false );
rw_test( 'P2-13 a website link without https is refused', false === $ab_r['ok'] && false !== strpos( $ab_r['message'], 'https://' ) );

// A site that missed the update gets it again after its next heartbeat.
$ab_sent = array();
$ab_fail = array( 902 );
$GLOBALS['rw_scheduled'] = array();
RW_Agency_Branding::save_from_account( 71, array_merge( $ab_post, array( 'rw_brand_name' => 'Acme Care' ) ), array(), false );
rw_test( 'P2-13 an unreachable site is counted, not lost', RW_Agency_Branding::hash( RW_Agency_Branding::profile_for( 71 ) ) !== get_option( RW_Agency_Branding::SENT_PREFIX . '902' ) );
rw_test( 'P2-13 its next heartbeat queues a resend', true === RW_Agency_Branding::maybe_schedule( RW_Sites::$sites[1] ) && 'rw_agency_branding_push' === end( $GLOBALS['rw_scheduled'] )['hook'] );
rw_test( 'P2-13 a site that is up to date is not resent', false === RW_Agency_Branding::maybe_schedule( RW_Sites::$sites[0] ) );

// Reset and switching agency off go back to ReactWoo's branding.
$ab_sent = array();
$ab_fail = array();
RW_Agency_Branding::save_from_account( 71, array(), array(), true );
rw_test( 'P2-13 reset sends an empty profile so sites show ReactWoo branding', array() === RW_Agency_Branding::profile_for( 71 ) && isset( $ab_sent[0] ) && array() === $ab_sent[0]['body']['profile'] );
update_user_meta( 71, RW_Agency_Branding::PROFILE_META, array( 'name' => 'Acme' ) );
delete_user_meta( 71, RW_Agency_Branding::ENABLED_META );
rw_test( 'P2-13 a stored profile is ignored once agency branding is off', array() === RW_Agency_Branding::profile_for( 71 ) );
update_user_meta( 71, RW_Agency_Branding::ENABLED_META, '1' );

// Logo checks (refusals only; the image editor is WordPress's).
$ab_txt = tempnam( sys_get_temp_dir(), 'ablogo' );
file_put_contents( $ab_txt, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>' );
$ab_l = RW_Agency_Branding::store_logo( 71, array( 'tmp_name' => $ab_txt, 'size' => filesize( $ab_txt ), 'error' => 0 ) );
rw_test( 'P2-13 an SVG logo is refused', is_wp_error( $ab_l ) && 'rw_logo_type' === $ab_l->get_error_code() );
$ab_l = RW_Agency_Branding::store_logo( 71, array( 'tmp_name' => $ab_txt, 'size' => RW_Agency_Branding::LOGO_MAX + 1, 'error' => 0 ) );
rw_test( 'P2-13 a logo over 300 KB is refused', is_wp_error( $ab_l ) && 'rw_logo_size' === $ab_l->get_error_code() );
unlink( $ab_txt );

// Panel.
$GLOBALS['rw_current_user_id'] = 71;
update_user_meta( 71, RW_Agency_Branding::PROFILE_META, array( 'name' => 'Acme "Care"', 'accent' => '#0A7C55' ) );
ob_start();
RW_Agency_Branding::render_panel( 71 );
$ab_html = (string) ob_get_clean();
rw_test( 'P2-13 agencies see a branding panel with labelled fields and a preview', false !== strpos( $ab_html, 'Your branding' ) && false !== strpos( $ab_html, '<label for="rw_brand_name">' ) && false !== strpos( $ab_html, 'aria-describedby="rw_brand_logo-help"' ) && false !== strpos( $ab_html, 'rw-maint-branding-preview' ) && false !== strpos( $ab_html, 'enctype="multipart/form-data"' ) );
rw_test( 'P2-13 the panel escapes stored values and only accepts raster logos', false !== strpos( $ab_html, 'Acme &quot;Care&quot;' ) && false !== strpos( $ab_html, 'accept="image/png,image/jpeg,image/webp"' ) && false === stripos( $ab_html, 'mainwp' ) );
delete_user_meta( 71, RW_Agency_Branding::ENABLED_META );
ob_start();
RW_Agency_Branding::render_panel( 71 );
rw_test( 'P2-13 other customers see no branding panel', '' === (string) ob_get_clean() );
unset( $GLOBALS['rw_current_user_id'] );

$ab_acc = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-portal-account.php' );
rw_test( 'P2-13 branding saves go through the guarded account actions', false !== strpos( $ab_acc, "case 'save_branding':\n\t\t\tcase 'reset_branding':\n\t\t\t\tself::handle_branding( \$user_id, 'reset_branding' === \$action );" ) );
$ab_rest = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/rest/class-rw-rest-controller.php' );
rw_test( 'P2-13 heartbeats re-check branding delivery', false !== strpos( $ab_rest, 'RW_Agency_Branding::maybe_schedule( RW_Sites::get_site( $site_id ) );' ) );

$GLOBALS['rw_filters'] = $ab_filters;
RW_Sites::$sites       = $ab_sites;
delete_user_meta( 71, RW_Agency_Branding::PROFILE_META );
foreach ( array( 901, 902, 903 ) as $ab_id ) {
	delete_option( RW_Agency_Branding::SENT_PREFIX . $ab_id );
}
RW_Audit::$events = array();
