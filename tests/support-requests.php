<?php
/**
 * P2-04: customer support requests (signed site route and My Account form).
 */

foreach ( array(
	'esc_attr'                => static function ( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES, 'UTF-8' ); },
	'esc_html'                => static function ( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES, 'UTF-8' ); },
	'sanitize_textarea_field' => static function ( $v ) { return trim( strip_tags( (string) $v ) ); },
	'get_userdata'            => static function ( $id ) { return isset( $GLOBALS['sr_users'][ $id ] ) ? $GLOBALS['sr_users'][ $id ] : false; },
) as $sr_fn => $sr_impl ) {
	if ( ! function_exists( $sr_fn ) ) {
		$GLOBALS[ 'sr_stub_' . $sr_fn ] = $sr_impl;
		eval( 'function ' . $sr_fn . '() { return call_user_func_array( $GLOBALS["sr_stub_' . $sr_fn . '"], func_get_args() ); }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged
	}
}
if ( ! class_exists( 'RW_Site_Origin' ) ) {
	require_once __DIR__ . '/../reactwoo-support-portal/includes/class-rw-site-origin.php';
}
if ( ! class_exists( 'RW_Rest_Controller' ) ) {
	require_once __DIR__ . '/../reactwoo-support-portal/includes/rest/class-rw-rest-controller.php';
}
require_once __DIR__ . '/../reactwoo-support-portal/includes/class-rw-support-requests.php';

$GLOBALS['sr_users'] = array( 41 => (object) array( 'ID' => 41, 'display_name' => 'Sam Owner', 'user_email' => 'sam@example.com' ) );
$sr_sites_before     = RW_Sites::$sites;
$sr_filters_before   = isset( $GLOBALS['rw_filters'] ) ? $GLOBALS['rw_filters'] : array();
RW_Sites::$sites     = array(
	(object) array( 'id' => 601, 'user_id' => 41, 'subscription_id' => 9001, 'status' => 'connected', 'site_url' => 'https://example.com' ),
	(object) array( 'id' => 602, 'user_id' => 41, 'subscription_id' => 9001, 'status' => 'disconnected', 'site_url' => 'https://example.com' ),
	(object) array( 'id' => 603, 'user_id' => 41, 'subscription_id' => 9002, 'status' => 'connected', 'site_url' => 'https://example.com' ),
);

$sr_flow_calls = array();
$sr_flow_items = array();
$GLOBALS['rw_filters']['rw_portal_support_flow_available'] = static function () { return true; };
$GLOBALS['rw_filters']['rw_portal_support_entitled']       = static function ( $ok, $site ) { return 9001 === (int) $site->subscription_id; };
$GLOBALS['rw_filters']['rw_portal_support_create_item']    = static function () use ( &$sr_flow_calls, &$sr_flow_items ) {
	return static function ( $args ) use ( &$sr_flow_calls, &$sr_flow_items ) {
		$sr_flow_calls[] = $args;
		if ( isset( $sr_flow_items[ $args['dedupe_key'] ] ) ) {
			return array( 'item_id' => $sr_flow_items[ $args['dedupe_key'] ], 'created' => false );
		}
		$id = 5000 + count( $sr_flow_items );
		$sr_flow_items[ $args['dedupe_key'] ] = $id;
		return array( 'item_id' => $id, 'created' => true );
	};
};
$sr_reset = static function () use ( &$sr_flow_calls, &$sr_flow_items ) {
	$sr_flow_calls = array();
	$sr_flow_items = array();
	$GLOBALS['rw_transients'] = array();
	RW_Audit::$events = array();
};

$sr_body = static function ( array $over = array() ) {
	return array_merge(
		array(
			'schema'      => 'support-request.v1',
			'request_id'  => 'req-0001-abcd',
			'category'    => 'problem',
			'description' => 'The contact form never sends since this morning.',
			'page_url'    => 'https://example.com/contact/',
			'site_url'    => 'https://example.com',
			'contact'     => array( 'name' => 'Site Editor', 'email' => 'editor@example.com' ),
			'environment' => array( 'wp_version' => '6.9', 'php_version' => '8.2', 'connector_version' => '0.6.0', 'secret' => 'x' ),
		),
		$over
	);
};
$sr_req = static function ( $site_id, array $body, $nonce, $secret = 'site-secret' ) {
	$ts   = (string) time();
	$json = wp_json_encode( $body );
	$sig  = hash_hmac( 'sha256', 'POST|/reactwoo/v1/support/requests|' . $ts . '|' . $nonce . '|' . hash( 'sha256', $json ), $secret );
	return new WP_REST_Request( $json, array( 'x-rw-site-id' => (string) $site_id, 'x-rw-signature' => $sig, 'x-rw-timestamp' => $ts, 'x-rw-nonce' => $nonce ), 'POST', '/reactwoo/v1/support/requests' );
};
$sr_code = static function ( $r ) {
	return is_wp_error( $r ) ? $r->get_error_code() . ':' . ( is_array( $r->get_error_data() ) && isset( $r->get_error_data()['status'] ) ? $r->get_error_data()['status'] : '' ) : 'ok';
};

// Signed request from the site.
$sr_reset();
rw_contract_sample( 'support-request.v1', 'from-site-test', $sr_body() );
$sr_r = RW_Support_Requests::rest_submit( $sr_req( 601, $sr_body(), 'sr-n-1' ) );
rw_test( 'P2-04 a signed request from a managed site is filed', is_array( $sr_r ) && 'RW-5000' === $sr_r['reference'] && false === $sr_r['duplicate'] && 'received' === $sr_r['status'] );
rw_contract_sample( 'support-receipt.v1', 'received', $sr_r );
$sr_a = isset( $sr_flow_calls[0] ) ? $sr_flow_calls[0] : array();
rw_test( 'P2-04 Flow gets the verified site, owner and subscription, not what the body claims', isset( $sr_a['managed_site_id'] ) && 601 === $sr_a['managed_site_id'] && 41 === $sr_a['customer_user_id'] && 9001 === $sr_a['subscription_id'] && 'sam@example.com' === $sr_a['customer_email'] && 'managed_site' === $sr_a['source'] );
rw_test( 'P2-04 the person on the site is the reporter', isset( $sr_a['reporter'] ) && 'Site Editor <editor@example.com>' === $sr_a['reporter'] );
rw_test( 'P2-04 a request without a subject gets a readable title', isset( $sr_a['title'] ) && 'Report a problem – example.com' === $sr_a['title'] );
rw_test( 'P2-04 only known environment fields are passed on', isset( $sr_a['environment'] ) && array( 'wordpress_version' => '6.9', 'php_version' => '8.2', 'plugin_version' => '0.6.0' ) === $sr_a['environment'] );
rw_test( 'P2-04 the request ID becomes the Flow dedupe key', isset( $sr_a['dedupe_key'] ) && 'portal:site:601:req:req-0001-abcd' === $sr_a['dedupe_key'] );
$sr_ev = RW_Audit::$events ? RW_Audit::$events[ count( RW_Audit::$events ) - 1 ] : array();
rw_test( 'P2-04 the request is audited without its text', isset( $sr_ev['event'] ) && 'support_request_created' === $sr_ev['event'] && 5000 === $sr_ev['context']['flow_item_id'] && false === strpos( json_encode( RW_Audit::$events ), 'contact form' ) );

// Idempotency.
$sr_r2 = RW_Support_Requests::rest_submit( $sr_req( 601, $sr_body(), 'sr-n-2' ) );
rw_test( 'P2-04 a retried request returns the same reference and files nothing new', is_array( $sr_r2 ) && 'RW-5000' === $sr_r2['reference'] && true === $sr_r2['duplicate'] && 1 === count( $sr_flow_calls ) );
$sr_r3 = RW_Support_Requests::rest_submit( $sr_req( 601, $sr_body(), 'sr-n-1' ) );
rw_test( 'P2-04 a replayed signature is refused', 'rw_signature_replay:401' === $sr_code( $sr_r3 ) );

// Signature and site checks.
rw_test( 'P2-04 an unsigned request is refused', 'rw_signature_missing:401' === $sr_code( RW_Support_Requests::rest_submit( new WP_REST_Request( wp_json_encode( $sr_body() ), array( 'x-rw-site-id' => '601' ), 'POST', '/reactwoo/v1/support/requests' ) ) ) );
rw_test( 'P2-04 a request signed with the wrong key is refused', 'rw_signature_invalid:401' === $sr_code( RW_Support_Requests::rest_submit( $sr_req( 601, $sr_body(), 'sr-n-3', 'wrong' ) ) ) );
rw_test( 'P2-04 a request with no site ID is refused', 'rw_site_id_missing:400' === $sr_code( RW_Support_Requests::rest_submit( new WP_REST_Request( '{}', array(), 'POST', '/reactwoo/v1/support/requests' ) ) ) );
rw_test( 'P2-04 an unknown site is refused', 'rw_site_unknown:404' === $sr_code( RW_Support_Requests::rest_submit( $sr_req( 699, $sr_body(), 'sr-n-4' ) ) ) );
$sr_reset();
rw_test( 'P2-04 a copy of the site cannot file as the real site', 'rw_site_origin_mismatch:409' === $sr_code( RW_Support_Requests::rest_submit( $sr_req( 601, $sr_body( array( 'site_url' => 'https://staging.example.com' ) ), 'sr-n-5' ) ) ) && array() === $sr_flow_calls );
rw_test( 'P2-04 a site that reports it was copied is refused', 'rw_site_origin_mismatch:409' === $sr_code( RW_Support_Requests::rest_submit( $sr_req( 601, $sr_body( array( 'origin_changed' => true ) ), 'sr-n-6' ) ) ) );
rw_test( 'P2-04 a request that does not say which site it is from is refused', 'rw_site_origin_mismatch:409' === $sr_code( RW_Support_Requests::rest_submit( $sr_req( 601, $sr_body( array( 'site_url' => null ) ), 'sr-n-7' ) ) ) );
rw_test( 'P2-04 a disconnected site is refused', 'rw_site_disconnected:403' === $sr_code( RW_Support_Requests::rest_submit( $sr_req( 602, $sr_body(), 'sr-n-8' ) ) ) );
rw_test( 'P2-04 a site without an active plan is refused', 'rw_support_not_entitled:403' === $sr_code( RW_Support_Requests::rest_submit( $sr_req( 603, $sr_body(), 'sr-n-9' ) ) ) && array() === $sr_flow_calls );
$sr_refused = array_values( array_filter( RW_Audit::$events, static function ( $e ) { return 'support_request_refused' === $e['event']; } ) );
rw_test( 'P2-04 refusals for known sites are audited with a reason', 5 === count( $sr_refused ) && 'origin_mismatch' === $sr_refused[0]['context']['reason'] && 'disconnected' === $sr_refused[3]['context']['reason'] && 'not_entitled' === $sr_refused[4]['context']['reason'] );

// Validation.
$sr_invalid = array(
	'no category'          => array( array( 'category' => '' ), 'category' ),
	'unknown category'     => array( array( 'category' => 'refund' ), 'category' ),
	'too short'            => array( array( 'description' => 'help' ), 'description' ),
	'too long'             => array( array( 'description' => str_repeat( 'a', 5001 ) ), 'description' ),
	'long subject'         => array( array( 'subject' => str_repeat( 's', 151 ) ), 'subject' ),
	'short summary'        => array( array( 'category' => 'site_down', 'summary' => 'no' ), 'summary' ),
	'page on another site' => array( array( 'page_url' => 'https://evil.example.net/x' ), 'page_url' ),
	'script page address'  => array( array( 'page_url' => 'javascript:alert(1)' ), 'page_url' ),
	'bad request ID'       => array( array( 'request_id' => 'a b' ), 'request_id' ),
);
$sr_n = 10;
foreach ( $sr_invalid as $sr_label => $sr_case ) {
	$sr_x = RW_Support_Requests::rest_submit( $sr_req( 601, $sr_body( $sr_case[0] ), 'sr-n-' . ( ++$sr_n ) ) );
	rw_test( 'P2-04 refused: ' . $sr_label, 'rw_support_invalid:400' === $sr_code( $sr_x ) && $sr_case[1] === $sr_x->get_error_data()['field'] );
}
rw_test( 'P2-04 nothing invalid reached Flow', array() === $sr_flow_calls );

// Rate limit.
$sr_reset();
for ( $sr_i = 1; $sr_i <= RW_Support_Requests::SITE_HOURLY_LIMIT; $sr_i++ ) {
	RW_Support_Requests::rest_submit( $sr_req( 601, $sr_body( array( 'request_id' => 'rate-limit-' . $sr_i ) ), 'sr-rl-' . $sr_i ) );
}
$sr_rl = RW_Support_Requests::rest_submit( $sr_req( 601, $sr_body( array( 'request_id' => 'rate-limit-99' ) ), 'sr-rl-99' ) );
rw_test( 'P2-04 a site is limited to ' . RW_Support_Requests::SITE_HOURLY_LIMIT . ' requests an hour', 'rw_support_rate_limited:429' === $sr_code( $sr_rl ) && $sr_rl->get_error_data()['retry_after'] > 0 && RW_Support_Requests::SITE_HOURLY_LIMIT === count( $sr_flow_calls ) );
$sr_rl2 = RW_Support_Requests::rest_submit( $sr_req( 601, $sr_body( array( 'request_id' => 'rate-limit-1' ) ), 'sr-rl-100' ) );
rw_test( 'P2-04 a retry of an earlier request still gets its receipt at the limit', is_array( $sr_rl2 ) && true === $sr_rl2['duplicate'] );

// Without a request ID, a double submit within the window is one request.
$sr_reset();
$sr_d1 = RW_Support_Requests::rest_submit( $sr_req( 601, $sr_body( array( 'request_id' => '' ) ), 'sr-d-1' ) );
$sr_d2 = RW_Support_Requests::rest_submit( $sr_req( 601, $sr_body( array( 'request_id' => '' ) ), 'sr-d-2' ) );
rw_test( 'P2-04 a double submit without a request ID files one request', is_array( $sr_d2 ) && $sr_d1['reference'] === $sr_d2['reference'] && 1 === count( $sr_flow_calls ) );

// Flow unavailable or failing.
$sr_reset();
$GLOBALS['rw_filters']['rw_portal_support_flow_available'] = static function () { return false; };
rw_test( 'P2-04 without Flow the request is refused with 503 (email is the fallback)', 'rw_support_unavailable:503' === $sr_code( RW_Support_Requests::rest_submit( $sr_req( 601, $sr_body(), 'sr-f-1' ) ) ) );
$GLOBALS['rw_filters']['rw_portal_support_flow_available'] = static function () { return true; };
$sr_saved_create = $GLOBALS['rw_filters']['rw_portal_support_create_item'];
$GLOBALS['rw_filters']['rw_portal_support_create_item'] = static function () {
	return static function () { return new WP_Error( 'rwf_dedupe_busy', 'busy' ); };
};
rw_test( 'P2-04 a simultaneous duplicate is reported as busy (409)', 'rw_support_busy:409' === $sr_code( RW_Support_Requests::rest_submit( $sr_req( 601, $sr_body(), 'sr-f-2' ) ) ) );
$GLOBALS['rw_filters']['rw_portal_support_create_item'] = static function () {
	return static function () { return new WP_Error( 'rwf_insert_failed', 'db' ); };
};
rw_test( 'P2-04 a Flow failure is a 503 and nothing is counted or cached', 'rw_support_unavailable:503' === $sr_code( RW_Support_Requests::rest_submit( $sr_req( 601, $sr_body(), 'sr-f-3' ) ) ) && 0 === RW_Support_Requests::rate_limited( 601 ) && array() === array_filter( array_keys( $GLOBALS['rw_transients'] ), static function ( $k ) { return 0 === strpos( $k, 'rw_sr_receipt_' ); } ) );
$GLOBALS['rw_filters']['rw_portal_support_create_item'] = $sr_saved_create;

// My Account path.
$sr_reset();
$sr_ra = RW_Support_Requests::submit_from_account( RW_Sites::$sites[0], 41, array( 'category' => 'website_change', 'description' => 'Please update the opening hours on the home page.', 'subject' => 'Opening hours', 'request_id' => 'acct-0001-x' ) );
rw_test( 'P2-04 My Account files the request as the account holder', is_array( $sr_ra ) && isset( $sr_flow_calls[0] ) && 'customer_portal' === $sr_flow_calls[0]['source'] && 'Sam Owner <sam@example.com>' === $sr_flow_calls[0]['reporter'] && 'Opening hours' === $sr_flow_calls[0]['title'] );

$sr_handle = new ReflectionMethod( 'RW_Portal_Account', 'handle_request_support' );
$sr_handle->setAccessible( true );
$GLOBALS['rw_current_user_id'] = 41;
$_POST = array( 'rw_portal_action' => 'request_support', 'site_id' => '601', 'rw_support_category' => 'question', 'rw_support_description' => 'Can you add a second admin user for my bookkeeper?', 'rw_support_request_id' => 'acct-0002-y' );
$sr_handle->invoke( null, 41 );
rw_test( 'P2-04 the account form handler files the request', 2 === count( $sr_flow_calls ) && 'question' === $sr_flow_calls[1]['category'] && 601 === $sr_flow_calls[1]['managed_site_id'] );
$_POST['site_id'] = '999';
$sr_handle->invoke( null, 41 );
rw_test( 'P2-04 the account form cannot file for a site the customer does not own', 2 === count( $sr_flow_calls ) );
$_POST = array();
unset( $GLOBALS['rw_current_user_id'] );

$sr_src = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-portal-account.php' );
rw_test( 'P2-04 request_support goes through the guarded action handler', false !== strpos( $sr_src, "case 'request_support':\n\t\t\t\tself::handle_request_support( \$user_id );" ) );
$sr_tpl = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/templates/account-dashboard.php' );
rw_test( 'P2-04 the dashboard shows the form, with email kept as a fallback', false !== strpos( $sr_tpl, 'RW_Portal_Account::render_support_form( $site' ) && false !== strpos( $sr_tpl, "href=\"#rw-maint-support\"" ) );
$sr_rest = (string) file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/rest/class-rw-rest-controller.php' );
rw_test( 'P2-04 the support route is registered', false !== strpos( $sr_rest, "'/support/requests'" ) && false !== strpos( $sr_rest, "array( 'RW_Support_Requests', 'rest_submit' )" ) );
$GLOBALS['rw_current_user_id'] = 41;
ob_start();
RW_Portal_Account::render_support_form( RW_Sites::$sites[0], 'mailto:support@example.com' );
$sr_form = (string) ob_get_clean();
unset( $GLOBALS['rw_current_user_id'] );
rw_test( 'P2-04 the form has labelled fields for category, details and page', false !== strpos( $sr_form, 'for="rw-support-601-category"' ) && false !== strpos( $sr_form, 'id="rw-support-601-category" name="rw_support_category" required' ) && false !== strpos( $sr_form, 'id="rw-support-601-description"' ) && false !== strpos( $sr_form, 'aria-describedby="rw-support-601-description-help"' ) && false !== strpos( $sr_form, 'id="rw-support-601-page"' ) );
rw_test( 'P2-04 the form posts request_support with a fresh request ID and a single-use token', false !== strpos( $sr_form, 'value="request_support"' ) && 1 === preg_match( '/name="rw_support_request_id" value="[a-f0-9]{32}"/', $sr_form ) && false !== strpos( $sr_form, 'name="rw_action_token"' ) );
rw_test( 'P2-04 the form keeps email as a fallback and never says MainWP', false !== strpos( $sr_form, 'mailto:support@example.com' ) && false === stripos( $sr_form, 'mainwp' ) );
$GLOBALS['rw_filters']['rw_portal_support_flow_available'] = static function () { return false; };
ob_start();
RW_Portal_Account::render_support_form( RW_Sites::$sites[0], 'mailto:support@example.com' );
$sr_form = (string) ob_get_clean();
rw_test( 'P2-04 without Flow the form falls back to an email button', false === strpos( $sr_form, '<form' ) && false !== strpos( $sr_form, 'Email support' ) );

// RG-94: Contact Support types, priority, subject and metadata.
$sr_reset();
$GLOBALS['rw_filters']['rw_portal_support_flow_available'] = static function () { return true; };
$GLOBALS['rw_filters']['rw_portal_support_plan_label']     = static function () { return 'Business Maintenance'; };
$GLOBALS['rw_current_user_id'] = 41;
ob_start();
RW_Portal_Account::render_support_form( RW_Sites::$sites[0], 'mailto:support@example.com' );
$sr_account_form = (string) ob_get_clean();
unset( $GLOBALS['rw_current_user_id'] );
rw_test( 'RG-94 My Account keeps the original categories', false !== strpos( $sr_account_form, 'Website change' ) && false === strpos( $sr_account_form, 'Site down / urgent' ) );
$sr_fallback_calls = array();
$GLOBALS['rw_filters']['rw_portal_support_create_item'] = static function () use ( &$sr_fallback_calls ) {
	return static function ( $args ) use ( &$sr_fallback_calls ) {
		$sr_fallback_calls[] = $args;
		if ( 'site_down' === $args['category'] ) {
			return new WP_Error( 'rwf_invalid_category', 'Choose what the request is about.' );
		}
		$id = 5100 + count( $sr_fallback_calls );
		return array( 'item_id' => $id, 'created' => true );
	};
};
$sr_sd = RW_Support_Requests::rest_submit( $sr_req( 601, $sr_body( array(
	'category'    => 'site_down',
	'summary'     => 'Checkout is down',
	'subject'     => 'please ignore this subject',
	'site_name'   => 'Branding Marketing',
	'admin_email' => 'admin@branding.example',
	'reply_to'    => 'attacker@evil.test',
	'request_id'  => 'sd-0001-abcd',
	'description' => 'The checkout page has been blank since 09:00.',
) ), 'sr-sd-1' ) );
$sr_sd_a = isset( $sr_fallback_calls[0] ) ? $sr_fallback_calls[0] : array();
$sr_sd_b = isset( $sr_fallback_calls[1] ) ? $sr_fallback_calls[1] : array();
rw_test( 'RG-94 an urgent request is filed when Flow does not yet know the type', is_array( $sr_sd ) && 'RW-5102' === $sr_sd['reference'] && 'site_down' === $sr_sd['category'] && 2 === count( $sr_fallback_calls ) && 'site_down' === $sr_sd_a['category'] && 'problem' === $sr_sd_b['category'] && 'site_down' === $sr_sd_b['support_type'] );
rw_test( 'RG-94 the subject, high priority and Reply-To survive that fallback', 'Branding Marketing · Site down / urgent: Checkout is down' === $sr_sd_b['title'] && 'high' === $sr_sd_b['priority'] && 'editor@example.com' === $sr_sd_b['reply_to'] && 'Branding Marketing' === $sr_sd_b['from_name'] && ! isset( $sr_sd_b['from_email'] ) && false === strpos( (string) wp_json_encode( $sr_sd_b ), 'attacker@evil.test' ) && false === strpos( (string) wp_json_encode( $sr_sd_b ), 'From:' ) );
rw_test( 'RG-94 the ticket carries the message and the site metadata', 0 === strpos( $sr_sd_b['description'], 'The checkout page has been blank since 09:00.' ) && false !== strpos( $sr_sd_b['description'], 'Support type: Site down / urgent' ) && false !== strpos( $sr_sd_b['description'], 'Maintenance plan: Business Maintenance' ) && false !== strpos( $sr_sd_b['description'], 'Admin email: admin@branding.example' ) && false !== strpos( $sr_sd_b['description'], 'Sent by: Site Editor <editor@example.com>' ) && false !== strpos( $sr_sd_b['description'], 'Site URL: https://example.com' ) && false !== strpos( $sr_sd_b['description'], 'WordPress: 6.9' ) && false !== strpos( $sr_sd_b['description'], 'PHP: 8.2' ) && false !== strpos( $sr_sd_b['description'], 'Priority: high' ) );
$sr_bk = RW_Support_Requests::rest_submit( $sr_req( 601, $sr_body( array(
	'category'    => 'backups',
	'summary'     => 'Last night failed',
	'site_name'   => 'Branding Marketing',
	'admin_email' => 'admin@branding.example',
	'contact'     => array( 'name' => 'Site Editor', 'email' => '' ),
	'request_id'  => 'bk-0001-abcd',
	'description' => 'The backup for last night did not finish.',
) ), 'sr-bk-1' ) );
$sr_bk_a = $sr_fallback_calls[ count( $sr_fallback_calls ) - 1 ];
rw_test( 'RG-94 other types stay medium priority and reply to the admin email when the user has none', is_array( $sr_bk ) && 'backups' === $sr_bk_a['category'] && 'medium' === $sr_bk_a['priority'] && 'Branding Marketing · Backups: Last night failed' === $sr_bk_a['title'] && 'admin@branding.example' === $sr_bk_a['reply_to'] && 1 === count( array_filter( $sr_fallback_calls, static function ( $call ) { return 'bk-0001-abcd' === substr( (string) $call['dedupe_key'], -12 ); } ) ) );
$sr_long = RW_Support_Requests::build_subject( str_repeat( 'N', 200 ), 'Site down / urgent', str_repeat( 's', 80 ) );
rw_test( 'RG-94 a long site name still fits the subject and keeps the support type', strlen( $sr_long ) <= RW_Support_Requests::SUBJECT_MAX && false !== strpos( $sr_long, 'Site down / urgent' ) );

RW_Sites::$sites      = $sr_sites_before;
$GLOBALS['rw_filters'] = $sr_filters_before;
$GLOBALS['rw_transients'] = array();
RW_Audit::$events     = array();
