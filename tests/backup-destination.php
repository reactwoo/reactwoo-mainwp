<?php
/**
 * P3-05 part 2: backup destination pushed hub → portal → connector, used by UpdraftPlus at run time only.
 */
require_once __DIR__ . '/../reactwoo-support-connector/includes/class-rw-connector-backup-destination.php';
require_once __DIR__ . '/../reactwoo-support-portal/includes/class-rw-site-backup-destination.php';

$bd_ok = array(
	'type'              => 'r2',
	'endpoint'          => 'https://0123456789abcdef0123456789abcdef.r2.cloudflarestorage.com',
	'bucket'            => 'rw-backup-stg-c42',
	'folder'            => 'example.com',
	'access_key_id'     => str_repeat( 'a1', 16 ),
	'secret_access_key' => hash( 'sha256', 'token-value' ),
);

// Validation: R2 and ReactWoo buckets only.
$bd_v = RW_Connector_Backup_Destination::validate( $bd_ok );
rw_test( 'P3-05b a valid R2 destination is accepted and the endpoint stored without scheme', is_array( $bd_v ) && '0123456789abcdef0123456789abcdef.r2.cloudflarestorage.com' === $bd_v['endpoint'] );
rw_test( 'P3-05b other storage providers are refused', null === RW_Connector_Backup_Destination::validate( array_merge( $bd_ok, array( 'endpoint' => 's3.attacker.example' ) ) ) && null === RW_Connector_Backup_Destination::validate( array_merge( $bd_ok, array( 'type' => 's3' ) ) ) );
rw_test( 'P3-05b only ReactWoo bucket names are accepted', null === RW_Connector_Backup_Destination::validate( array_merge( $bd_ok, array( 'bucket' => 'someone-elses-bucket' ) ) ) );
rw_test( 'P3-05b a folder cannot escape the bucket', null === RW_Connector_Backup_Destination::validate( array_merge( $bd_ok, array( 'folder' => '../other' ) ) ) && null === RW_Connector_Backup_Destination::validate( array_merge( $bd_ok, array( 'folder' => 'a/b' ) ) ) );
rw_test( 'P3-05b malformed keys are refused', null === RW_Connector_Backup_Destination::validate( array_merge( $bd_ok, array( 'secret_access_key' => 'short' ) ) ) && null === RW_Connector_Backup_Destination::validate( 'x' ) );

// Settings for UpdraftPlus.
$bd_i = RW_Connector_Backup_Destination::instance_settings( $bd_v );
rw_test( 'P3-05b UpdraftPlus gets the bucket/folder path, the R2 endpoint, path style and Signature v4', 'rw-backup-stg-c42/example.com' === $bd_i['path'] && 'path_style' === $bd_i['bucket_access_style'] && 'v4' === $bd_i['signature_version'] && $bd_v['access_key_id'] === $bd_i['accesskey'] );

rw_test( 'P3-05b s3generic is added to the active destinations, others are kept', array( 'googledrive', 's3generic' ) === RW_Connector_Backup_Destination::with_service( array( 'googledrive' ) ) && array( 's3generic' ) === RW_Connector_Backup_Destination::with_service( 'none' ) && array( 'dropbox', 's3generic' ) === RW_Connector_Backup_Destination::with_service( 'dropbox' ) && array( 's3generic' ) === RW_Connector_Backup_Destination::with_service( array( 's3generic' ) ) );

// Saving never keeps our instance.
$bd_saved = RW_Connector_Backup_Destination::strip( array( 'version' => '1', 'settings' => array( 's-own' => array( 'path' => 'mine' ), RW_Connector_Backup_Destination::INSTANCE => $bd_i ) ), 'updraft_s3generic' );
rw_test( "P3-05b when UpdraftPlus saves, our key is removed and the site's own generic destination kept", array( 's-own' => array( 'path' => 'mine' ) ) === $bd_saved['settings'] );
rw_test( 'P3-05b other UpdraftPlus options pass through untouched', 'x' === RW_Connector_Backup_Destination::strip( 'x', 'updraft_interval' ) && 'x' === RW_Connector_Backup_Destination::inject( 'x', 'updraft_interval' ) );
rw_test( 'P3-05b with no destination stored, nothing is injected', array( 'googledrive' ) === RW_Connector_Backup_Destination::inject( array( 'googledrive' ), 'updraft_service' ) );

// G3-1: an empty stored S3-compatible instance must not be sent the backup.
rw_test( 'G3-1 an instance with no keys, path or endpoint counts as empty', RW_Connector_Backup_Destination::is_empty_instance( array( 'accesskey' => '', 'secretkey' => ' ', 'path' => '', 'endpoint' => '', 'instance_enabled' => 1, 'bucket_access_style' => 'path_style' ) ) && RW_Connector_Backup_Destination::is_empty_instance( array() ) && RW_Connector_Backup_Destination::is_empty_instance( 'x' ) );
rw_test( 'G3-1 an instance with any key, path or endpoint is a real destination', ! RW_Connector_Backup_Destination::is_empty_instance( array( 'path' => 'mine' ) ) && ! RW_Connector_Backup_Destination::is_empty_instance( array( 'endpoint' => 's3.example.com', 'accesskey' => '' ) ) );
$bd_prev = get_option( RW_Connector_Backup_Destination::OPTION );
RW_Connector_Secret_Box::store( RW_Connector_Backup_Destination::OPTION, (string) wp_json_encode( $bd_v ) );
$bd_stored = array(
	'version'  => '1',
	'settings' => array(
		's-empty' => array( 'accesskey' => '', 'secretkey' => '', 'path' => '', 'endpoint' => '', 'instance_enabled' => 1 ),
		's-own'   => array( 'accesskey' => 'AKIA', 'secretkey' => 'x', 'path' => 'mine', 'endpoint' => 's3.example.com', 'instance_enabled' => 1 ),
	),
);
$bd_read = RW_Connector_Backup_Destination::inject( $bd_stored, 'updraft_s3generic' );
rw_test( 'G3-1 with our destination in use, UpdraftPlus reads our instance and the site\'s configured one, not the empty one', isset( $bd_read['settings'][ RW_Connector_Backup_Destination::INSTANCE ], $bd_read['settings']['s-own'] ) && ! isset( $bd_read['settings']['s-empty'] ) && 2 === count( $bd_read['settings'] ) );
rw_test( 'G3-1 a site with only an empty stored instance gets just our destination', array( RW_Connector_Backup_Destination::INSTANCE ) === array_keys( RW_Connector_Backup_Destination::inject( array( 'version' => '1', 'settings' => array( 's-empty' => array( 'instance_enabled' => 1 ) ) ), 'updraft_s3generic' )['settings'] ) );
update_option( 'updraft_s3generic', array( 'version' => '1', 'settings' => array( 's-empty' => array( 'accesskey' => '', 'path' => '' ) ) ) );
rw_test( 'G3-1 on save, an empty stored instance does not keep s3generic active as if the site had its own generic destination', array( 'googledrive' ) === RW_Connector_Backup_Destination::strip( array( 'googledrive', 's3generic' ), 'updraft_service' ) );
update_option( 'updraft_s3generic', $bd_stored );
rw_test( 'G3-1 on save, a configured site instance still keeps s3generic active', array( 'googledrive', 's3generic' ) === RW_Connector_Backup_Destination::strip( array( 'googledrive', 's3generic' ), 'updraft_service' ) );
delete_option( 'updraft_s3generic' );
delete_option( RW_Connector_Backup_Destination::OPTION );
if ( false !== $bd_prev ) {
	update_option( RW_Connector_Backup_Destination::OPTION, $bd_prev );
}
rw_test( 'G3-1 with no destination stored, stored instances are passed through unchanged', $bd_stored === RW_Connector_Backup_Destination::inject( $bd_stored, 'updraft_s3generic' ) );

$bd_src = (string) file_get_contents( __DIR__ . '/../reactwoo-support-connector/includes/class-rw-connector-backup-destination.php' );
rw_test( 'P3-05b the connector route is signed and the key stored sealed', false !== strpos( $bd_src, "'permission_callback' => array( 'RW_Connector_Signing', 'verify_request' )" ) && false !== strpos( $bd_src, 'RW_Connector_Secret_Box::store( self::OPTION' ) );
rw_test( 'P3-05b the connector answer never includes the key', false === strpos( substr( $bd_src, strpos( $bd_src, 'private static function answer' ), 600 ), 'secret_access_key' ) );
$bd_conn = (string) file_get_contents( __DIR__ . '/../reactwoo-support-connector/includes/class-rw-connector.php' );
rw_test( 'P3-05b the connector registers the filters and the route', false !== strpos( $bd_conn, 'RW_Connector_Backup_Destination::register();' ) && false !== strpos( $bd_conn, 'RW_Connector_Backup_Destination::register_routes();' ) );
$bd_origin = (string) file_get_contents( __DIR__ . '/../reactwoo-support-connector/includes/class-rw-connector-origin.php' );
rw_test( 'P3-05b a copied site cannot be given a destination (not a read route)', false === strpos( $bd_origin, 'backup-destination' ) );

// Bridge: one folder per site.
$bd_dest = RW_Maint_Backup_Storage::destination_for( array( 'endpoint' => 'https://0123456789abcdef0123456789abcdef.r2.cloudflarestorage.com', 'bucket' => 'rw-backup-prd-c58', 'access_key_id' => 'k', 'secret_access_key' => 's' ), 'https://www.Shop.Example.co.za/', 11 );
rw_test( 'P3-05b the hub gives each site its own folder (host and site ID) in the client bucket', 'shop.example.co.za-s11' === $bd_dest['folder'] && 1 === preg_match( '/^[a-z0-9][a-z0-9.-]{0,120}$/', $bd_dest['folder'] ) && 'rw-backup-prd-c58' === $bd_dest['bucket'] && '0123456789abcdef0123456789abcdef.r2.cloudflarestorage.com' === $bd_dest['endpoint'] && 'r2' === $bd_dest['type'] );

// Portal relay.
$bd_sites      = RW_Sites::$sites;
RW_Sites::$sites = array( (object) array( 'id' => 951, 'user_id' => 58, 'status' => 'connected', 'site_url' => 'https://example.com' ) );
$bd_filters    = isset( $GLOBALS['rw_filters'] ) ? $GLOBALS['rw_filters'] : array();
$bd_seen       = array();
$GLOBALS['rw_filters']['rw_portal_backup_destination_send'] = static function () use ( &$bd_seen ) {
	return static function ( $root, $route, $method, $body ) use ( &$bd_seen ) {
		$bd_seen[] = array( 'route' => $route, 'method' => $method, 'body' => json_decode( $body, true ) );
		return array( 'schema' => 'connect.backup-destination/v1', 'applied' => 'r2', 'bucket' => 'rw-backup-stg-c42', 'folder' => 'example.com', 'updraftplus' => true, 'secret_access_key' => 'leak' );
	};
};
$bd_req = new class( array( 'schema' => 'connect.backup-destination/v1', 'destination' => $bd_ok ), 951 ) extends WP_REST_Request {
	private $b; private $id;
	public function __construct( $b, $id ) { $this->b = $b; $this->id = $id; }
	public function get_json_params() { return $this->b; }
	public function get_param( $k ) { return 'id' === $k ? $this->id : null; }
};
RW_Audit::$events = array();
$bd_res = RW_Site_Backup_Destination::handle( $bd_req );
rw_test( 'P3-05b the portal relays to the signed connector route', isset( $bd_seen[0] ) && '/reactwoo-connector/v2/backup-destination' === $bd_seen[0]['route'] && 'POST' === $bd_seen[0]['method'] && $bd_ok['bucket'] === $bd_seen[0]['body']['destination']['bucket'] );
rw_test( 'P3-05b the portal answer never passes a key back', is_array( $bd_res ) && 'r2' === $bd_res['applied'] && ! isset( $bd_res['secret_access_key'] ) );
rw_test( 'P3-05b the audit log records the bucket, never the key', isset( RW_Audit::$events[0] ) && 'backup_destination_set' === RW_Audit::$events[0]['event'] && 'rw-backup-stg-c42' === RW_Audit::$events[0]['context']['bucket'] && false === strpos( (string) wp_json_encode( RW_Audit::$events ), $bd_ok['secret_access_key'] ) );
$bd_bad = new class( array( 'schema' => 'x' ), 951 ) extends WP_REST_Request {
	private $b; private $id;
	public function __construct( $b, $id ) { $this->b = $b; $this->id = $id; }
	public function get_json_params() { return $this->b; }
	public function get_param( $k ) { return 'id' === $k ? $this->id : null; }
};
rw_test( 'P3-05b the portal refuses anything that is not connect.backup-destination/v1', is_wp_error( RW_Site_Backup_Destination::handle( $bd_bad ) ) );
$GLOBALS['rw_filters'] = $bd_filters;
RW_Sites::$sites       = $bd_sites;
RW_Audit::$events      = array();
