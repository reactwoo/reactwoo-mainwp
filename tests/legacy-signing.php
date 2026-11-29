<?php
/**
 * The portal accepts heartbeats signed by connectors up to 0.5.12 (URL path)
 * as well as 0.5.13+ (REST route). Every variant still needs the site HMAC.
 */

if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $value ) {
		return is_string( $value ) ? stripslashes( $value ) : $value;
	}
}

$rw_ls_route  = '/reactwoo/v1/sites/heartbeat';
$rw_ls_signed = static function ( $signed_path, $secret = 'site-secret', $nonce = null ) use ( $rw_ls_route ) {
	$ts      = (string) time();
	$nonce   = null === $nonce ? bin2hex( random_bytes( 8 ) ) : $nonce;
	$body    = '{"site_id":4}';
	$payload = 'POST|' . $signed_path . '|' . $ts . '|' . $nonce . '|' . hash( 'sha256', $body );
	return new WP_REST_Request(
		$body,
		array(
			'x-rw-signature' => hash_hmac( 'sha256', $payload, $secret ),
			'x-rw-timestamp' => $ts,
			'x-rw-nonce'     => $nonce,
			'x-rw-site-id'   => '4',
		),
		'POST',
		$rw_ls_route
	);
};

$rw_ls_saved_uri = isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : null;
unset( $_SERVER['REQUEST_URI'] );

rw_test( 'the portal accepts a heartbeat signed with the REST route (0.5.13+)', true === RW_Security::verify_signed_request( $rw_ls_signed( $rw_ls_route ), 4 ) );
rw_test( 'the portal accepts a heartbeat signed with /wp-json (up to 0.5.12)', true === RW_Security::verify_signed_request( $rw_ls_signed( '/wp-json' . $rw_ls_route ), 4 ) );

$rw_ls_sub = $rw_ls_signed( '/staging/wp-json' . $rw_ls_route );
rw_test( 'a subdirectory path is not trusted without evidence of that path', is_wp_error( RW_Security::verify_signed_request( $rw_ls_sub, 4 ) ) );
$_SERVER['REQUEST_URI'] = '/staging/wp-json' . $rw_ls_route;
rw_test( 'the portal accepts a legacy heartbeat sent to a subdirectory portal', true === RW_Security::verify_signed_request( $rw_ls_signed( '/staging/wp-json' . $rw_ls_route ), 4 ) );

$_SERVER['REQUEST_URI'] = '/evil' . $rw_ls_route;
rw_test( 'a request URI without /wp-json does not add a candidate', ! in_array( '/evil' . $rw_ls_route, RW_Security::candidate_paths( $rw_ls_route ), true ) );
rw_test( 'an arbitrary signed path is rejected', is_wp_error( RW_Security::verify_signed_request( $rw_ls_signed( '/evil' . $rw_ls_route ), 4 ) ) );
unset( $_SERVER['REQUEST_URI'] );

$rw_ls_wrong = RW_Security::verify_signed_request( $rw_ls_signed( '/wp-json' . $rw_ls_route, 'not-the-secret' ), 4 );
rw_test( 'a legacy path with the wrong secret is rejected', is_wp_error( $rw_ls_wrong ) && 'rw_signature_invalid' === $rw_ls_wrong->get_error_code() );

$rw_ls_once = $rw_ls_signed( '/wp-json' . $rw_ls_route, 'site-secret', 'legacy-once' );
RW_Security::verify_signed_request( $rw_ls_once, 4 );
$rw_ls_replay = RW_Security::verify_signed_request( $rw_ls_once, 4 );
rw_test( 'a legacy-signed heartbeat cannot be replayed', is_wp_error( $rw_ls_replay ) && 'rw_signature_replay' === $rw_ls_replay->get_error_code() );

if ( null !== $rw_ls_saved_uri ) {
	$_SERVER['REQUEST_URI'] = $rw_ls_saved_uri;
}
