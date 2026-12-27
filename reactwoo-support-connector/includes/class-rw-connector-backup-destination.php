<?php
/**
 * Offsite backup destination for UpdraftPlus (ReactWoo Connect P3-05, ADR-010).
 *
 * ReactWoo's hub sends this site its client's Cloudflare R2 bucket and a
 * key limited to that bucket (connect.backup-destination/v1, signed). The
 * key is kept sealed here and handed to UpdraftPlus only when UpdraftPlus
 * reads its settings (filter updraftplus_get_option), as an extra
 * "S3-Compatible (Generic)" destination. It is stripped again whenever
 * UpdraftPlus saves (filter updraftplus_update_option), so the key never
 * lands in UpdraftPlus's own settings. The site's own destinations (for
 * example Google Drive) are left alone.
 *
 * Only Cloudflare R2 endpoints and ReactWoo bucket names are accepted.
 *
 * @package ReactWoo_Support_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Connector_Backup_Destination {

	const SCHEMA   = 'connect.backup-destination/v1';
	const OPTION   = 'rw_connector_backup_destination';
	const INSTANCE = 's-reactwooconnectr2';

	public static function register() {
		add_filter( 'updraftplus_get_option', array( __CLASS__, 'inject' ), 10, 3 );
		add_filter( 'updraftplus_update_option', array( __CLASS__, 'strip' ), 10, 3 );
	}

	public static function register_routes() {
		register_rest_route(
			'reactwoo-connector/v2',
			'/backup-destination',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle_update' ),
				'permission_callback' => array( 'RW_Connector_Signing', 'verify_request' ),
			)
		);
	}

	/**
	 * Only an R2 destination with a ReactWoo bucket survives.
	 *
	 * @param mixed $raw Destination from the hub.
	 * @return array<string,string>|null
	 */
	public static function validate( $raw ) {
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$get      = static function ( $key ) use ( $raw ) {
			return isset( $raw[ $key ] ) && is_scalar( $raw[ $key ] ) ? trim( (string) $raw[ $key ] ) : '';
		};
		$endpoint = strtolower( $get( 'endpoint' ) );
		$endpoint = (string) preg_replace( '#^https://#', '', $endpoint );
		$bucket   = $get( 'bucket' );
		$folder   = strtolower( $get( 'folder' ) );
		$key_id   = $get( 'access_key_id' );
		$secret   = $get( 'secret_access_key' );
		if ( 'r2' !== $get( 'type' )
			|| 1 !== preg_match( '/^[a-f0-9]{32}\.r2\.cloudflarestorage\.com$/', $endpoint )
			|| 1 !== preg_match( '/^[a-z0-9-]{1,30}-(stg|prd)-c[0-9]{1,12}$/', $bucket )
			|| 1 !== preg_match( '/^[a-z0-9][a-z0-9.-]{0,120}$/', $folder )
			|| 1 !== preg_match( '/^[A-Za-z0-9]{16,128}$/', $key_id )
			|| 1 !== preg_match( '/^[a-f0-9]{64}$/', $secret ) ) {
			return null;
		}

		return array(
			'endpoint'          => $endpoint,
			'bucket'            => $bucket,
			'folder'            => $folder,
			'access_key_id'     => $key_id,
			'secret_access_key' => $secret,
		);
	}

	/**
	 * POST /reactwoo-connector/v2/backup-destination (signed).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function handle_update( WP_REST_Request $request ) {
		$body = (array) $request->get_json_params();
		if ( ! isset( $body['schema'] ) || self::SCHEMA !== $body['schema'] ) {
			return new WP_Error( 'rw_backup_destination_invalid', 'Not a connect.backup-destination/v1 request.', array( 'status' => 400 ) );
		}
		if ( ! array_key_exists( 'destination', $body ) || null === $body['destination'] ) {
			delete_option( self::OPTION );
			return self::answer( null );
		}
		$dest = self::validate( $body['destination'] );
		if ( null === $dest ) {
			return new WP_Error( 'rw_backup_destination_rejected', 'Only a ReactWoo Cloudflare R2 destination is accepted.', array( 'status' => 422 ) );
		}
		$dest['set_at'] = gmdate( 'c' );
		RW_Connector_Secret_Box::store( self::OPTION, (string) wp_json_encode( $dest ) );

		return self::answer( $dest );
	}

	/**
	 * @param array<string,string>|null $dest Destination.
	 * @return array<string,mixed>
	 */
	private static function answer( $dest ) {
		return array(
			'schema'      => self::SCHEMA,
			'applied'     => null === $dest ? 'none' : 'r2',
			'bucket'      => null === $dest ? null : $dest['bucket'],
			'folder'      => null === $dest ? null : $dest['folder'],
			'updraftplus' => class_exists( 'UpdraftPlus' ) || defined( 'UPDRAFTPLUS_DIR' ),
		);
	}

	/**
	 * @return array<string,string>|null
	 */
	public static function current() {
		$opened = RW_Connector_Secret_Box::read( self::OPTION );
		if ( '' === $opened['value'] ) {
			return null;
		}
		$stored = json_decode( $opened['value'], true );

		return self::validate( is_array( $stored ) ? array_merge( array( 'type' => 'r2' ), $stored ) : null );
	}

	/**
	 * UpdraftPlus instance settings for the destination.
	 *
	 * @param array<string,string> $dest Destination.
	 * @return array<string,mixed>
	 */
	public static function instance_settings( array $dest ) {
		return array(
			'accesskey'           => $dest['access_key_id'],
			'secretkey'           => $dest['secret_access_key'],
			'path'                => $dest['bucket'] . '/' . $dest['folder'],
			'endpoint'            => $dest['endpoint'],
			'bucket_access_style' => 'path_style',
			'signature_version'   => 'v4',
			'instance_enabled'    => 1,
			'instance_label'      => 'ReactWoo offsite (R2)',
		);
	}

	/**
	 * updraftplus_get_option: add our destination at run time.
	 *
	 * @param mixed  $ret     Value UpdraftPlus read.
	 * @param string $option  Option name.
	 * @param mixed  $default Default.
	 * @return mixed
	 */
	public static function inject( $ret, $option, $default = null ) {
		unset( $default );
		if ( 'updraft_s3generic' !== $option && 'updraft_service' !== $option ) {
			return $ret;
		}
		$dest = self::current();
		if ( null === $dest ) {
			return $ret;
		}
		if ( 'updraft_service' === $option ) {
			return self::with_service( $ret );
		}
		$ret = is_array( $ret ) ? $ret : array();
		if ( ! isset( $ret['settings'] ) || ! is_array( $ret['settings'] ) ) {
			$ret = array( 'version' => '1', 'settings' => array() );
		}
		// G3-1: UpdraftPlus sends a backup to every stored S3-compatible
		// instance. An empty one (no keys, path or endpoint) fails every file
		// with "No settings were found" and marks the whole backup unfinished,
		// even though our destination received it. Leave empty instances out
		// while our destination is in use; configured ones are kept.
		foreach ( $ret['settings'] as $id => $settings ) {
			if ( self::INSTANCE !== $id && self::is_empty_instance( $settings ) ) {
				unset( $ret['settings'][ $id ] );
			}
		}
		$ret['settings'][ self::INSTANCE ] = self::instance_settings( $dest );

		return $ret;
	}

	/**
	 * True when a stored S3-compatible instance has nothing to connect with:
	 * no access key, secret, path or endpoint.
	 *
	 * @param mixed $settings Instance settings.
	 * @return bool
	 */
	public static function is_empty_instance( $settings ) {
		if ( ! is_array( $settings ) ) {
			return true;
		}
		foreach ( array( 'accesskey', 'secretkey', 'path', 'endpoint' ) as $key ) {
			if ( isset( $settings[ $key ] ) && is_scalar( $settings[ $key ] ) && '' !== trim( (string) $settings[ $key ] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Add s3generic to the list of active destinations.
	 *
	 * @param mixed $services updraft_service value (string or array).
	 * @return array<int,string>
	 */
	public static function with_service( $services ) {
		if ( is_string( $services ) ) {
			$services = '' === $services || 'none' === $services ? array() : array( $services );
		}
		$services = is_array( $services ) ? array_values( array_filter( $services, 'is_string' ) ) : array();
		$services = array_values( array_diff( $services, array( 'none' ) ) );
		if ( ! in_array( 's3generic', $services, true ) ) {
			$services[] = 's3generic';
		}

		return $services;
	}

	/**
	 * updraftplus_update_option: never save our destination.
	 *
	 * @param mixed  $value     Value being saved.
	 * @param string $option    Option name.
	 * @param mixed  $use_cache Cache flag.
	 * @return mixed
	 */
	public static function strip( $value, $option, $use_cache = null ) {
		unset( $use_cache );
		if ( 'updraft_s3generic' === $option && is_array( $value ) && isset( $value['settings'] ) && is_array( $value['settings'] ) ) {
			unset( $value['settings'][ self::INSTANCE ] );
			return $value;
		}
		if ( 'updraft_service' === $option && null !== self::current() && is_array( $value ) && in_array( 's3generic', $value, true ) ) {
			// Keep s3generic only if the site has a generic destination of its own.
			$own = get_option( 'updraft_s3generic' );
			$has = false;
			if ( is_array( $own ) && isset( $own['settings'] ) && is_array( $own['settings'] ) ) {
				foreach ( $own['settings'] as $id => $settings ) {
					// An empty stored instance is not a destination of the site's own (G3-1).
					if ( self::INSTANCE !== $id && ! self::is_empty_instance( $settings ) ) {
						$has = true;
						break;
					}
				}
			}
			if ( ! $has ) {
				$value = array_values( array_diff( $value, array( 's3generic' ) ) );
			}
		}

		return $value;
	}
}
