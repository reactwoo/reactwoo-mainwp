<?php
/**
 * P2-03: the connector's Get support page, end to end with the portal route.
 */

foreach ( array(
	'esc_textarea'    => static function ( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES, 'UTF-8' ); },
	'selected'        => static function ( $a, $b, $echo = true ) { return (string) $a === (string) $b ? ' selected="selected"' : ''; },
	'submit_button'   => static function ( $text ) { echo '<button type="submit" class="button button-primary">' . htmlspecialchars( (string) $text ) . '</button>'; },
	'wp_nonce_field'  => static function ( $action ) { echo '<input type="hidden" name="_wpnonce" value="nonce-' . htmlspecialchars( (string) $action ) . '" />'; },
	'wp_get_theme'    => static function () { return new class() { public function get( $k ) { return 'Hello Elementor'; } }; },
	'get_bloginfo'    => static function () { return '6.9'; },
	'wp_get_current_user' => static function () { return (object) array( 'ID' => 7, 'display_name' => 'Site Editor', 'user_email' => 'editor@example.com' ); },
	'add_menu_page'   => static function () { $GLOBALS['cs_menu'][] = func_get_args(); return 'hook'; },
) as $cs_fn => $cs_impl ) {
	if ( ! function_exists( $cs_fn ) ) {
		$GLOBALS[ 'cs_stub_' . $cs_fn ] = $cs_impl;
		eval( 'function ' . $cs_fn . '() { return call_user_func_array( $GLOBALS["cs_stub_' . $cs_fn . '"], func_get_args() ); }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged
	}
}
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}
require_once __DIR__ . '/../reactwoo-support-connector/includes/class-rw-connector-origin.php';
require_once __DIR__ . '/../reactwoo-support-connector/includes/class-rw-connector-support-page.php';

$cs_opts_saved = array();
foreach ( array( 'rw_connector_site_id', 'rw_connector_portal_url', RW_Connector_Origin::OPTION, RW_Connector_Signing::SECRET_OPTION ) as $cs_k ) {
	$cs_opts_saved[ $cs_k ] = get_option( $cs_k, null );
}
$cs_home_saved = isset( $GLOBALS['rw_home_url'] ) ? $GLOBALS['rw_home_url'] : null;

// Not connected: no menu, and send() refuses.
delete_option( 'rw_connector_site_id' );
$GLOBALS['cs_menu'] = array();
RW_Connector_Support_Page::add_page();
rw_test( 'P2-03 the Get support menu is not shown on a site that is not connected', array() === $GLOBALS['cs_menu'] );
$cs_r = RW_Connector_Support_Page::send( array( 'category' => 'problem', 'description' => 'Something is wrong here.' ), null );
rw_test( 'P2-03 a site that is not connected cannot send', false === $cs_r['ok'] && false !== strpos( $cs_r['message'], 'not connected' ) );

// Connected, same address it was connected at.
$GLOBALS['rw_home_url'] = 'https://example.com';
update_option( 'rw_connector_site_id', 601, false );
update_option( 'rw_connector_portal_url', 'https://portal.example', false );
RW_Connector_Secret_Box::store( RW_Connector_Signing::SECRET_OPTION, 'site-secret' );
if ( method_exists( 'RW_Connector_Origin', 'record' ) ) {
	RW_Connector_Origin::record();
}
$GLOBALS['cs_menu'] = array();
RW_Connector_Support_Page::add_page();
rw_test( 'P2-03 a connected site gets a Contact Support menu for administrators', isset( $GLOBALS['cs_menu'][0] ) && 'Contact Support' === $GLOBALS['cs_menu'][0][0] && 'manage_options' === $GLOBALS['cs_menu'][0][2] && 'dashicons-sos' === $GLOBALS['cs_menu'][0][5] );

// Send: capture the signed request.
$GLOBALS['rw_requests'] = array();
$GLOBALS['rw_bloginfo']['name'] = 'Branding Marketing';
update_option( 'admin_email', 'staff@example.com', false );
$cs_user = wp_get_current_user();
$cs_mail_before = isset( $GLOBALS['rw_mail'] ) ? count( $GLOBALS['rw_mail'] ) : 0;
RW_Connector_Support_Page::send(
	array( 'category' => 'bugs', 'summary' => 'Contact form spinner', 'description' => 'The contact form never sends since this morning.', 'request_id' => 'cs-0001-abcd' ),
	$cs_user
);
$cs_sent = end( $GLOBALS['rw_requests'] );
$cs_body = json_decode( (string) $cs_sent['args']['body'], true );
rw_contract_sample( 'support-request.v1', 'from-connector', $cs_body );
rw_test( 'P2-03 the request goes to the portal support route', 'https://portal.example/index.php?rest_route=' . rawurlencode( '/reactwoo/v1/support/requests' ) === $cs_sent['url'] && 0 === $cs_sent['args']['redirection'] );
rw_test( 'P2-03 the request is signed with this site\'s key', isset( $cs_sent['args']['headers']['X-RW-Signature'], $cs_sent['args']['headers']['X-RW-Site-ID'] ) && '601' === (string) $cs_sent['args']['headers']['X-RW-Site-ID'] );
rw_test( 'P2-03 the body carries the site address, the person asking and the environment', 'https://example.com' === $cs_body['site_url'] && 'Site Editor' === $cs_body['contact']['name'] && 'editor@example.com' === $cs_body['contact']['email'] && 'Hello Elementor' === $cs_body['environment']['theme'] && RW_CONNECTOR_VERSION === $cs_body['environment']['connector_version'] );
rw_test( 'RG-94 the subject is the site name, support type and summary', 'Branding Marketing · Bugs: Contact form spinner' === $cs_body['subject'] && 'cs-0001-abcd' === $cs_body['request_id'] && 'Branding Marketing' === $cs_body['site_name'] );
rw_test( 'RG-94 the connector and the portal build the same subject', RW_Connector_Support_Page::build_subject( 'Branding Marketing', 'Bugs', 'Contact form spinner' ) === RW_Support_Requests::build_subject( 'Branding Marketing', 'Bugs', 'Contact form spinner' ) );
rw_test( 'RG-94 hidden metadata is the sender, admin email, site and versions, and there is no From address', 'staff@example.com' === $cs_body['admin_email'] && 'editor@example.com' === $cs_body['reply_to'] && '6.8' === $cs_body['environment']['wp_version'] && ! isset( $cs_body['from'], $cs_body['from_email'] ) && false === strpos( (string) wp_json_encode( $cs_body ), 'info@reactwoo.com' ) );
rw_test( 'RG-94 the connector does not send mail', $cs_mail_before === ( isset( $GLOBALS['rw_mail'] ) ? count( $GLOBALS['rw_mail'] ) : 0 ) );
$cs_urgent_mail = isset( $GLOBALS['rw_mail'] ) ? count( $GLOBALS['rw_mail'] ) : 0;
RW_Connector_Support_Page::send(
	array( 'category' => 'site_down', 'summary' => 'Checkout is down', 'description' => 'The checkout page has been blank since 09:00.', 'request_id' => 'cs-0002-urgent' ),
	(object) array( 'ID' => 7, 'display_name' => 'Site Editor', 'user_email' => '' )
);
$cs_urgent = json_decode( (string) end( $GLOBALS['rw_requests'] )['args']['body'], true );
rw_test( 'RG-94 an urgent request names the type in the subject and replies to the admin email when the user has none', 'Branding Marketing · Site down / urgent: Checkout is down' === $cs_urgent['subject'] && 'site_down' === $cs_urgent['category'] && 'staff@example.com' === $cs_urgent['reply_to'] && $cs_urgent_mail === ( isset( $GLOBALS['rw_mail'] ) ? count( $GLOBALS['rw_mail'] ) : 0 ) );
$GLOBALS['rw_requests'] = array();
$cs_refused = RW_Connector_Support_Page::send( array( 'category' => 'problem', 'summary' => 'Old category', 'description' => 'This uses a category the form no longer offers.' ), $cs_user );
rw_test( 'RG-94 a support type the form does not offer is refused before anything is sent', false === $cs_refused['ok'] && array() === $GLOBALS['rw_requests'] );

// End to end: the captured request against the portal route.
$cs_sites_saved = RW_Sites::$sites;
RW_Sites::$sites = array( (object) array( 'id' => 601, 'user_id' => 41, 'subscription_id' => 9001, 'status' => 'connected', 'site_url' => 'https://example.com' ) );
$cs_filters_saved = isset( $GLOBALS['rw_filters'] ) ? $GLOBALS['rw_filters'] : array();
$cs_flow = array();
$GLOBALS['rw_filters']['rw_portal_support_flow_available'] = static function () { return true; };
$GLOBALS['rw_filters']['rw_portal_support_entitled']       = static function () { return true; };
$GLOBALS['rw_filters']['rw_portal_support_plan_label']     = static function () { return 'Standard Maintenance'; };
$GLOBALS['rw_filters']['rw_portal_support_create_item']    = static function () use ( &$cs_flow ) {
	return static function ( $args ) use ( &$cs_flow ) {
		$cs_flow[] = $args;
		return array( 'item_id' => 7100, 'created' => 1 === count( $cs_flow ) );
	};
};
$GLOBALS['rw_transients'] = array();
$cs_headers = array();
foreach ( $cs_sent['args']['headers'] as $cs_h => $cs_v ) {
	$cs_headers[ strtolower( $cs_h ) ] = (string) $cs_v;
}
$cs_portal = RW_Support_Requests::rest_submit( new WP_REST_Request( (string) $cs_sent['args']['body'], $cs_headers, 'POST', '/reactwoo/v1/support/requests' ) );
rw_test( 'P2-03 the portal accepts the connector\'s signed request and files it', is_array( $cs_portal ) && 'RW-7100' === $cs_portal['reference'] && isset( $cs_flow[0] ) && 'managed_site' === $cs_flow[0]['source'] && 601 === $cs_flow[0]['managed_site_id'] && 'Site Editor <editor@example.com>' === $cs_flow[0]['reporter'] );
rw_test( 'RG-94 Flow is given the generated subject, medium priority and the plan', isset( $cs_flow[0]['title'], $cs_flow[0]['priority'], $cs_flow[0]['maintenance_plan'], $cs_flow[0]['reply_to'], $cs_flow[0]['from_name'] ) && 'Branding Marketing · Bugs: Contact form spinner' === $cs_flow[0]['title'] && 'medium' === $cs_flow[0]['priority'] && 'bugs' === $cs_flow[0]['support_type'] && 'Standard Maintenance' === $cs_flow[0]['maintenance_plan'] && 'editor@example.com' === $cs_flow[0]['reply_to'] && 'Branding Marketing' === $cs_flow[0]['from_name'] && ! isset( $cs_flow[0]['from_email'] ) && false !== strpos( $cs_flow[0]['description'], "Site details\n" ) && false !== strpos( $cs_flow[0]['description'], 'WordPress: 6.8' ) && false !== strpos( $cs_flow[0]['description'], 'PHP: ' . PHP_VERSION ) );
$cs_view = RW_Connector_Support_Page::interpret( array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( $cs_portal ) ) );
rw_test( 'P2-03 the page shows the reference from the portal\'s receipt', true === $cs_view['ok'] && 'RW-7100' === $cs_view['reference'] );
RW_Sites::$sites       = $cs_sites_saved;
$GLOBALS['rw_filters'] = $cs_filters_saved;
$GLOBALS['rw_transients'] = array();

// Error handling.
$cs_err = static function ( $code, $body ) {
	return RW_Connector_Support_Page::interpret( array( 'response' => array( 'code' => $code ), 'body' => $body ) );
};
$cs_e = $cs_err( 429, '{"code":"rw_support_rate_limited","message":"You have sent several requests recently.","data":{"status":429}}' );
rw_test( 'P2-03 the portal\'s customer message is shown for known refusals', false === $cs_e['ok'] && 'You have sent several requests recently.' === $cs_e['message'] );
$cs_e = $cs_err( 500, '<html>Fatal error: secret path /var/www</html>' );
rw_test( 'P2-03 an unexpected answer gets the general message, not the server\'s text', false === $cs_e['ok'] && false === strpos( $cs_e['message'], '/var/www' ) && false !== strpos( $cs_e['message'], 'could not be sent' ) );
$cs_e = $cs_err( 403, '{"code":"rest_forbidden","message":"<script>x</script> internal detail"}' );
rw_test( 'P2-03 unknown error codes are not passed through', false === strpos( $cs_e['message'], 'internal detail' ) );
$cs_e = $cs_err( 200, '{"schema":"support-receipt.v1","reference":"<b>RW-1</b>"}' );
rw_test( 'P2-03 a malformed receipt is not shown as a success', false === $cs_e['ok'] );
rw_test( 'P2-03 a network failure gets the general message', false === RW_Connector_Support_Page::interpret( new WP_Error( 'http_request_failed', 'cURL error 28' ) )['ok'] );

// A copy of the site cannot send.
$GLOBALS['rw_home_url'] = 'https://staging.example.com';
$GLOBALS['rw_requests'] = array();
$cs_r = RW_Connector_Support_Page::send( array( 'category' => 'problem', 'description' => 'Something is wrong here.' ), $cs_user );
rw_test( 'P2-03 a copy of the site (address changed) sends nothing', false === $cs_r['ok'] && array() === $GLOBALS['rw_requests'] );
$GLOBALS['rw_home_url'] = 'https://example.com';

// The page.
$GLOBALS['rw_user_caps'] = array( 'manage_options' );
ob_start();
RW_Connector_Support_Page::render();
$cs_html = (string) ob_get_clean();
rw_test( 'P2-03 the page has labelled fields, help text and a fresh request ID', false !== strpos( $cs_html, '<label for="rw-support-type">' ) && false !== strpos( $cs_html, 'id="rw-support-summary" name="rw_summary"' ) && false !== strpos( $cs_html, 'id="rw-support-description" name="rw_description"' ) && false !== strpos( $cs_html, 'aria-describedby="rw-support-description-help"' ) && 1 === preg_match( '/name="rw_request_id" value="[a-f0-9]{32}"/', $cs_html ) );
$cs_types_ok = true;
foreach ( array( 'backups', 'security', 'performance', 'bugs', 'content', 'site_down', 'other' ) as $cs_type ) {
	if ( false === strpos( $cs_html, 'value="' . $cs_type . '"' ) ) {
		$cs_types_ok = false;
	}
}
rw_test( 'RG-94 the page offers the seven support types and no From field', $cs_types_ok && false !== strpos( $cs_html, 'Site down / urgent' ) && false !== strpos( $cs_html, 'id="rw-support-summary-help"' ) && false === strpos( $cs_html, 'name="rw_subject"' ) && false === strpos( $cs_html, 'name="rw_from"' ) && false === strpos( $cs_html, 'info@reactwoo.com' ) && false === strpos( $cs_html, 'type="email"' ) );
rw_test( 'P2-03 the page posts to admin-post with a nonce', false !== strpos( $cs_html, 'value="rw_connector_support"' ) && false !== strpos( $cs_html, 'name="_wpnonce"' ) );
rw_test( 'P2-03 the page links to the ReactWoo account and never says MainWP', false !== strpos( $cs_html, 'https://portal.example/my-account/maintenance/' ) && false !== strpos( $cs_html, '(opens in a new tab)' ) && false === stripos( $cs_html, 'mainwp' ) );
set_transient( RW_Connector_Support_Page::RESULT_TRANSIENT . get_current_user_id(), array( 'ok' => false, 'message' => 'Please keep your request under 5,000 characters.', 'input' => array( 'category' => 'backups', 'summary' => 'Nightly backup', 'description' => 'Kept <text>' ) ), 600 );
ob_start();
RW_Connector_Support_Page::render();
$cs_html = (string) ob_get_clean();
rw_test( 'P2-03 after a refusal the message is announced and the text is kept', false !== strpos( $cs_html, 'role="alert"' ) && false !== strpos( $cs_html, 'Kept &lt;text&gt;</textarea>' ) && false !== strpos( $cs_html, 'value="backups" selected="selected"' ) && false !== strpos( $cs_html, 'value="Nightly backup"' ) );
set_transient( RW_Connector_Support_Page::RESULT_TRANSIENT . get_current_user_id(), array( 'ok' => true, 'reference' => 'RW-7100' ), 600 );
ob_start();
RW_Connector_Support_Page::render();
$cs_html = (string) ob_get_clean();
rw_test( 'P2-03 after sending, the reference is shown once', false !== strpos( $cs_html, 'RW-7100' ) && false !== strpos( $cs_html, 'role="status"' ) && false === get_transient( RW_Connector_Support_Page::RESULT_TRANSIENT . get_current_user_id() ) );
$GLOBALS['rw_user_caps'] = array();

$cs_src = (string) file_get_contents( __DIR__ . '/../reactwoo-support-connector/includes/class-rw-connector.php' );
rw_test( 'P2-03 the connector loads and registers the page', false !== strpos( $cs_src, "includes/class-rw-connector-support-page.php'" ) && false !== strpos( $cs_src, 'RW_Connector_Support_Page::register();' ) );
$cs_page = (string) file_get_contents( __DIR__ . '/../reactwoo-support-connector/includes/class-rw-connector-support-page.php' );
rw_test( 'P2-03 the submit handler checks capability and nonce before sending', 1 === preg_match( '/function handle_submit\(\) \{\s+if \( ! current_user_can\( self::capability\(\) \) \) \{.*?check_admin_referer\( self::ACTION \);.*?self::send\(/s', $cs_page ) );

foreach ( $cs_opts_saved as $cs_k => $cs_v ) {
	if ( null === $cs_v ) {
		delete_option( $cs_k );
	} else {
		update_option( $cs_k, $cs_v, false );
	}
}
$GLOBALS['rw_home_url'] = $cs_home_saved;
if ( null === $cs_home_saved ) {
	unset( $GLOBALS['rw_home_url'] );
}
