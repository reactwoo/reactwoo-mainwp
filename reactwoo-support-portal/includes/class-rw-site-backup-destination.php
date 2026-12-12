<?php
/**
 * Relays a backup destination from the hub to a site (ReactWoo Connect P3-05).
 *
 * The hub holds each client's bucket key; only the portal holds site keys.
 * The portal passes connect.backup-destination/v1 through to the site's
 * signed route and stores nothing. The audit log records the bucket, never
 * the key.
 *
 * @package ReactWoo_Support_Portal
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Site_Backup_Destination {

	const SCHEMA = 'connect.backup-destination/v1';
	const ROUTE  = '/reactwoo-connector/v2/backup-destination';

	/**
	 * POST /reactwoo/v1/hub/sites/{id}/backup-destination (hub-signed).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function handle( WP_REST_Request $request ) {
		$body = (array) $request->get_json_params();
		if ( ! isset( $body['schema'] ) || self::SCHEMA !== $body['schema'] || ! array_key_exists( 'destination', $body ) ) {
			return new WP_Error( 'rw_backup_destination_invalid', 'Not a connect.backup-destination/v1 request.', array( 'status' => 400 ) );
		}
		$site_id = absint( $request->get_param( 'id' ) );
		$site    = class_exists( 'RW_Sites' ) ? RW_Sites::get_site( $site_id ) : null;
		$row     = is_object( $site ) ? get_object_vars( $site ) : array();
		if ( ! isset( $row['id'], $row['site_url'] ) ) {
			return new WP_Error( 'rw_site_missing', 'Managed site not found.', array( 'status' => 404 ) );
		}
		if ( 'connected' !== (string) ( isset( $row['status'] ) ? $row['status'] : '' ) ) {
			return new WP_Error( 'rw_site_not_connected', 'The site is not connected.', array( 'status' => 409 ) );
		}
		$secret = class_exists( 'RW_Tokens' ) ? RW_Tokens::get_site_secret( (int) $row['id'] ) : '';
		if ( empty( $secret ) ) {
			return new WP_Error( 'rw_backup_destination_unavailable', 'No connection key for this site.', array( 'status' => 409 ) );
		}

		$payload = (string) wp_json_encode( array( 'schema' => self::SCHEMA, 'destination' => is_array( $body['destination'] ) ? $body['destination'] : null ) );
		$send    = apply_filters( 'rw_portal_backup_destination_send', array( 'RW_WordPress_Client', 'signed_connector_request' ) );
		$result  = new WP_Error( 'rw_connector_unreachable', 'The website could not be reached.', array( 'status' => 502 ) );
		foreach ( RW_WordPress_Client::connector_rest_roots( (string) $row['site_url'] ) as $root ) {
			$result = call_user_func( $send, $root, self::ROUTE, 'POST', $payload, (int) $row['id'], (string) $secret, 20 );
			if ( ! is_wp_error( $result ) ) {
				break;
			}
		}

		$ok = ! is_wp_error( $result ) && is_array( $result ) && isset( $result['schema'] ) && self::SCHEMA === $result['schema'];
		if ( class_exists( 'RW_Audit' ) ) {
			RW_Audit::log(
				$ok ? 'backup_destination_set' : 'backup_destination_failed',
				array(
					'managed_site_id' => (int) $row['id'],
					'user_id'         => isset( $row['user_id'] ) ? (int) $row['user_id'] : 0,
					'bucket'          => is_array( $body['destination'] ) && isset( $body['destination']['bucket'] ) ? substr( (string) $body['destination']['bucket'], 0, 64 ) : '',
					'reason'          => is_wp_error( $result ) ? $result->get_error_code() : '',
				)
			);
		}
		if ( ! $ok ) {
			if ( is_wp_error( $result ) ) {
				$data = $result->get_error_data();
				if ( is_array( $data ) && isset( $data['status'] ) && 404 === (int) $data['status'] ) {
					return new WP_Error( 'rw_backup_destination_unsupported', 'The connector on this site is older than 0.10.0.', array( 'status' => 409 ) );
				}
			}
			return new WP_Error( 'rw_backup_destination_failed', 'The website did not accept the backup destination.', array( 'status' => 502 ) );
		}

		return array(
			'schema'      => self::SCHEMA,
			'applied'     => in_array( $result['applied'] ?? '', array( 'r2', 'none' ), true ) ? $result['applied'] : 'none',
			'bucket'      => isset( $result['bucket'] ) && is_string( $result['bucket'] ) ? substr( $result['bucket'], 0, 64 ) : null,
			'folder'      => isset( $result['folder'] ) && is_string( $result['folder'] ) ? substr( $result['folder'], 0, 128 ) : null,
			'updraftplus' => ! empty( $result['updraftplus'] ),
		);
	}
}
