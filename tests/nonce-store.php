<?php
/**
 * Durable, atomic one-time nonces (connector, portal, bridge).
 */

$rw_ns_norm = static function ( $path, $cls, $pkg ) {
	return str_replace(
		array( $cls, $pkg ),
		array( 'X', 'N' ),
		preg_replace( '/ \* Keep this class identical to [^@]*/s', '', file_get_contents( $path ) )
	);
};
$rw_ns_connector = $rw_ns_norm( __DIR__ . '/../reactwoo-support-connector/includes/class-rw-connector-nonce-store.php', 'RW_Connector_Nonce_Store', 'ReactWoo_Support_Connector' );
rw_test( 'the portal nonce store is the same code', $rw_ns_connector === $rw_ns_norm( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-portal-nonce-store.php', 'RW_Portal_Nonce_Store', 'ReactWoo_Support_Portal' ) );
rw_test( 'the bridge nonce store is the same code', $rw_ns_connector === $rw_ns_norm( __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-nonce-store.php', 'RW_Maint_Nonce_Store', 'ReactWoo_Maint_Bridge' ) );

$rw_ns_saved_wpdb = $GLOBALS['wpdb'];
$GLOBALS['wpdb']  = new RW_Test_Wpdb();
$GLOBALS['rw_wp_rand'] = 2; // Do not prune unless a test asks for it.

rw_test( 'a nonce is claimed once', true === RW_Portal_Nonce_Store::claim( 'site:1|n1' ) && false === RW_Portal_Nonce_Store::claim( 'site:1|n1' ) );
rw_test( 'the same nonce for another site is a different claim', true === RW_Portal_Nonce_Store::claim( 'site:2|n1' ) );
rw_test( 'the nonce row is in the options table, not the object cache', 2 === count( $GLOBALS['wpdb']->nonce_rows ) );
$rw_ns_name = RW_Portal_Nonce_Store::option_name( 'site:1|n1' );
rw_test( 'nonce option names are prefixed and short', 0 === strpos( $rw_ns_name, '_rw_nonce_' ) && strlen( $rw_ns_name ) < 191 );
rw_test( 'nonce option names do not contain the raw nonce', false === strpos( $rw_ns_name, 'n1' ) || 1 !== substr_count( $rw_ns_name, 'site' ) );

$GLOBALS['wpdb']->nonce_rows[ $rw_ns_name ] = time() - 1;
rw_test( 'an expired nonce can be claimed again', true === RW_Portal_Nonce_Store::claim( 'site:1|n1' ) );
rw_test( 'and is then blocked again until it expires', false === RW_Portal_Nonce_Store::claim( 'site:1|n1' ) );

$GLOBALS['wpdb']->nonce_rows['_rw_nonce_old1']  = time() - 10;
$GLOBALS['wpdb']->nonce_rows['_rw_nonce_old2']  = time() - 10;
$GLOBALS['wpdb']->nonce_rows['_rw_nonce_live']  = time() + 100;
$GLOBALS['wpdb']->nonce_rows['other_option_x'] = 1;
$rw_ns_pruned = RW_Maint_Nonce_Store::prune();
rw_test(
	'prune deletes only expired nonce rows',
	2 === $rw_ns_pruned
		&& ! isset( $GLOBALS['wpdb']->nonce_rows['_rw_nonce_old1'] )
		&& isset( $GLOBALS['wpdb']->nonce_rows['_rw_nonce_live'] )
		&& isset( $GLOBALS['wpdb']->nonce_rows['other_option_x'] )
);
$GLOBALS['rw_wp_rand']             = 1;
$GLOBALS['wpdb']->nonce_queries    = array();
RW_Maint_Nonce_Store::claim( 'bridge|prune-trigger' );
rw_test( 'a successful claim occasionally prunes', array( 'insert', 'prune' ) === $GLOBALS['wpdb']->nonce_queries );
$GLOBALS['rw_wp_rand'] = 2;

$GLOBALS['wpdb'] = null;
rw_test( 'without a database a nonce is refused (fail closed)', false === RW_Connector_Nonce_Store::claim( 'connector|x' ) );
$GLOBALS['wpdb'] = new RW_Test_Wpdb();

// Connector verifier end to end: signature first, then a single claim.
$GLOBALS['rw_options']['rw_connector_site_secret'] = 'conn-secret';
$GLOBALS['rw_options']['rw_connector_site_id']     = 31;
$rw_ns_signed = static function ( $nonce, $signature = null ) {
	$ts      = (string) time();
	$body    = '{"a":1}';
	$payload = 'POST|/reactwoo-connector/v2/status|' . $ts . '|' . $nonce . '|' . hash( 'sha256', $body );
	return new WP_REST_Request(
		$body,
		array(
			'x-rw-signature' => null === $signature ? hash_hmac( 'sha256', $payload, 'conn-secret' ) : $signature,
			'x-rw-timestamp' => $ts,
			'x-rw-nonce'     => $nonce,
		),
		'POST',
		'/reactwoo-connector/v2/status'
	);
};
$rw_ns_forged = RW_Connector_Signing::verify_request( $rw_ns_signed( 'c-1', str_repeat( 'f', 64 ) ) );
rw_test( 'a forged connector request does not burn the nonce', is_wp_error( $rw_ns_forged ) && 'rw_connector_signature_invalid' === $rw_ns_forged->get_error_code() && array() === $GLOBALS['wpdb']->nonce_rows );
rw_test( 'a signed connector request is accepted', true === RW_Connector_Signing::verify_request( $rw_ns_signed( 'c-1' ) ) );
$rw_ns_replay = RW_Connector_Signing::verify_request( $rw_ns_signed( 'c-1' ) );
rw_test( 'replaying it is refused', is_wp_error( $rw_ns_replay ) && 'rw_connector_replay' === $rw_ns_replay->get_error_code() );
unset( $GLOBALS['rw_options']['rw_connector_site_secret'], $GLOBALS['rw_options']['rw_connector_site_id'] );

$rw_ns_src = file_get_contents( __DIR__ . '/../reactwoo-support-connector/includes/class-rw-connector-signing.php' )
	. file_get_contents( __DIR__ . '/../reactwoo-support-portal/includes/class-rw-security.php' )
	. file_get_contents( __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-security.php' );
rw_test( 'no verifier keeps nonces in transients or the object cache', false === strpos( $rw_ns_src, 'set_transient' ) && false === strpos( $rw_ns_src, 'wp_cache_add' ) && false === strpos( $rw_ns_src, 'get_transient' ) );

unset( $GLOBALS['rw_wp_rand'] );
$GLOBALS['wpdb'] = $rw_ns_saved_wpdb;
