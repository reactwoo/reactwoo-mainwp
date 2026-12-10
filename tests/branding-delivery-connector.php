<?php
/**
 * P2-13: the connector's signed branding route.
 */

$bd_saved = get_option( RW_Connector_Branding::OPTION, null );
$bd_send  = static function ( array $body ) {
	return RW_Connector_Branding::handle_update( new WP_REST_Request( wp_json_encode( $body ), array(), 'POST', '/reactwoo-connector/v2/branding' ) );
};
$bd_body = array(
	'schema'  => 'connect.branding/v1',
	'profile' => array(
		'name'         => 'Acme Web Care',
		'support_name' => 'Acme Support',
		'url'          => 'https://acme.example/',
		'login_logo'   => 'https://portal.example/wp-content/uploads/rw-branding/acme.png',
		'logo_width'   => '200',
		'logo_height'  => '60',
		'accent'       => '#0a7c55',
		'footer'       => 'Looked after by {name}',
	),
);
rw_contract_sample( 'branding.v1', 'agency', $bd_body );
$bd_r = $bd_send( $bd_body );
$bd_stored = get_option( RW_Connector_Branding::OPTION );
rw_test( 'P2-13 the connector stores a valid agency profile', is_array( $bd_r ) && 'custom' === $bd_r['applied'] && 'Acme Web Care' === $bd_stored['name'] && 'Acme Support' === $bd_stored['support_name'] && '#0A7C55' === $bd_stored['accent'] );
rw_test( 'P2-13 it answers with the hash of what it stored', RW_Connector_Branding::profile_hash( $bd_stored ) === $bd_r['hash'] && 64 === strlen( $bd_r['hash'] ) );
$bd_bad = $bd_body;
$bd_bad['profile']['url']        = 'javascript:alert(1)';
$bd_bad['profile']['login_logo'] = 'http://insecure.example/x.png';
$bd_bad['profile']['evil']       = 'x';
$bd_r = $bd_send( $bd_bad );
$bd_stored = get_option( RW_Connector_Branding::OPTION );
rw_test( 'P2-13 unsafe fields are dropped and the rest kept', ! isset( $bd_stored['url'], $bd_stored['login_logo'], $bd_stored['evil'] ) && 'Acme Web Care' === $bd_stored['name'] && ! in_array( 'url', $bd_r['fields'], true ) );
$bd_r = $bd_send( array( 'schema' => 'connect.branding/v1', 'profile' => array() ) );
rw_test( 'P2-13 an empty profile restores ReactWoo branding', 'default' === $bd_r['applied'] && false === get_option( RW_Connector_Branding::OPTION, false ) && 'ReactWoo' === RW_Connector_Branding::profile()['name'] );
$bd_r = $bd_send( array( 'profile' => array( 'name' => 'x' ) ) );
rw_test( 'P2-13 a request in another format is refused', is_wp_error( $bd_r ) && 400 === $bd_r->get_error_data()['status'] );
$bd_src = (string) file_get_contents( __DIR__ . '/../reactwoo-support-connector/includes/class-rw-connector-branding.php' );
rw_test( 'P2-13 the branding route is signed', false !== strpos( $bd_src, "'callback'            => array( __CLASS__, 'handle_update' ),\n\t\t\t\t'permission_callback' => array( 'RW_Connector_Signing', 'verify_request' )," ) && false !== strpos( (string) file_get_contents( __DIR__ . '/../reactwoo-support-connector/includes/class-rw-connector.php' ), 'RW_Connector_Branding::register_routes();' ) );
$bd_sp = (string) file_get_contents( __DIR__ . '/../reactwoo-support-connector/includes/class-rw-connector-support-page.php' );
rw_test( 'P2-13 the Get support page names the support provider from the profile', false !== strpos( $bd_sp, "RW_Connector_Branding::profile()['support_name']" ) );

if ( null === $bd_saved ) {
	delete_option( RW_Connector_Branding::OPTION );
} else {
	update_option( RW_Connector_Branding::OPTION, $bd_saved, false );
}
