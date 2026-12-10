<?php
/**
 * Relays diagnostics.read for the hub (ReactWoo Connect P2-09).
 *
 * The hub has no site keys, so its executor asks the portal over the signed
 * hub channel; the portal calls the site's signed diagnostics route with the
 * site key, checks the answer against connect.diagnostics/v1 and returns a
 * bounded copy. Read-only throughout.
 *
 * @package ReactWoo_Support_Portal
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Site_Diagnostics {

	const SCHEMA     = 'connect.diagnostics/v1';
	const ROUTE      = '/reactwoo-connector/v2/diagnostics';
	const SEVERITIES = array( 'none', 'notice', 'warning', 'critical' );

	/**
	 * GET /reactwoo/v1/hub/sites/{id}/diagnostics (hub-signed).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function handle( WP_REST_Request $request ) {
		$site_id = absint( $request->get_param( 'id' ) );
		$site    = class_exists( 'RW_Sites' ) ? RW_Sites::get_site( $site_id ) : null;
		if ( ! $site ) {
			return new WP_Error( 'rw_site_missing', 'Managed site not found.', array( 'status' => 404 ) );
		}
		if ( isset( $site->status ) && 'connected' !== (string) $site->status ) {
			return new WP_Error( 'rw_site_not_connected', 'The site is not connected.', array( 'status' => 409 ) );
		}

		$result = self::fetch( $site );
		if ( class_exists( 'RW_Audit' ) ) {
			RW_Audit::log(
				is_wp_error( $result ) ? 'diagnostics_read_failed' : 'diagnostics_read',
				array(
					'managed_site_id' => (int) $site->id,
					'user_id'         => isset( $site->user_id ) ? (int) $site->user_id : 0,
					'reason'          => is_wp_error( $result ) ? $result->get_error_code() : '',
				)
			);
		}

		return $result;
	}

	/**
	 * @param mixed $site Managed site row (object).
	 * @return array<string,mixed>|WP_Error
	 */
	public static function fetch( $site ) {
		$site_id = (int) $site->id;
		$secret  = class_exists( 'RW_Tokens' ) ? RW_Tokens::get_site_secret( $site_id ) : '';
		if ( empty( $site->site_url ) || empty( $secret ) ) {
			return new WP_Error( 'rw_diagnostics_unavailable', 'Site or connection key missing.', array( 'status' => 409 ) );
		}

		$result = new WP_Error( 'rw_connector_unreachable', 'The website could not be reached.', array( 'status' => 502 ) );
		foreach ( RW_WordPress_Client::connector_rest_roots( (string) $site->site_url ) as $root ) {
			$result = RW_WordPress_Client::signed_connector_request( $root, self::ROUTE, 'GET', '', $site_id, (string) $secret, 20 );
			if ( ! is_wp_error( $result ) ) {
				break;
			}
			$data = $result->get_error_data();
			if ( ! ( is_array( $data ) && isset( $data['status'] ) && 404 === (int) $data['status'] ) && 'rw_wp_request_failed' !== $result->get_error_code() ) {
				break;
			}
		}
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			if ( is_array( $data ) && isset( $data['status'] ) && 404 === (int) $data['status'] ) {
				return new WP_Error( 'rw_diagnostics_unsupported', 'The connector on this site is older than 0.8.0.', array( 'status' => 409 ) );
			}
			return new WP_Error( $result->get_error_code(), 'The website could not be reached.', array( 'status' => 502 ) );
		}

		$clean = self::sanitize( is_array( $result ) ? $result : array(), $site_id );

		return null === $clean ? new WP_Error( 'rw_diagnostics_invalid', 'The website answered with unexpected diagnostics.', array( 'status' => 502 ) ) : $clean;
	}

	/**
	 * Contract fields only, typed and bounded; null if it is not
	 * connect.diagnostics/v1 for this site.
	 *
	 * @param array<string,mixed> $raw     Connector answer.
	 * @param int                 $site_id Expected site id.
	 * @return array<string,mixed>|null
	 */
	public static function sanitize( array $raw, $site_id ) {
		if ( ! isset( $raw['schema'] ) || self::SCHEMA !== $raw['schema'] || (int) ( isset( $raw['site_id'] ) ? $raw['site_id'] : 0 ) !== (int) $site_id ) {
			return null;
		}
		$str = static function ( $value, $max ) {
			return is_scalar( $value ) ? substr( sanitize_text_field( (string) $value ), 0, $max ) : '';
		};
		$env = isset( $raw['environment'] ) && is_array( $raw['environment'] ) ? $raw['environment'] : array();

		$checks = array();
		foreach ( isset( $raw['checks'] ) && is_array( $raw['checks'] ) ? $raw['checks'] : array() as $check ) {
			if ( ! is_array( $check ) || ! isset( $check['id'], $check['status'], $check['severity'] ) || ! preg_match( '/^[a-z][a-z0-9_]{1,47}$/', (string) $check['id'] ) ) {
				continue;
			}
			$status   = 'pass' === $check['status'] ? 'pass' : 'fail';
			$severity = in_array( (string) $check['severity'], self::SEVERITIES, true ) ? (string) $check['severity'] : 'warning';
			$checks[] = array(
				'id'       => (string) $check['id'],
				'status'   => $status,
				'severity' => 'pass' === $status ? 'none' : ( 'none' === $severity ? 'warning' : $severity ),
				'message'  => isset( $check['message'] ) ? $str( $check['message'], 200 ) : '',
			);
			if ( count( $checks ) >= 32 ) {
				break;
			}
		}

		return array(
			'schema'       => self::SCHEMA,
			'site_id'      => (int) $site_id,
			'generated_at' => isset( $raw['generated_at'] ) ? $str( $raw['generated_at'], 32 ) : '',
			'environment'  => array(
				'wp_version'         => isset( $env['wp_version'] ) ? $str( $env['wp_version'], 16 ) : '',
				'php_version'        => isset( $env['php_version'] ) ? $str( $env['php_version'], 16 ) : '',
				'memory_limit'       => isset( $env['memory_limit'] ) ? $str( $env['memory_limit'], 16 ) : '',
				'max_execution_time' => isset( $env['max_execution_time'] ) ? (int) $env['max_execution_time'] : 0,
				'multisite'          => ! empty( $env['multisite'] ),
				'object_cache'       => ! empty( $env['object_cache'] ),
				'cron_disabled'      => ! empty( $env['cron_disabled'] ),
				'theme'              => isset( $env['theme'] ) ? $str( $env['theme'], 100 ) : '',
				'active_plugins'     => isset( $env['active_plugins'] ) ? max( 0, (int) $env['active_plugins'] ) : 0,
			),
			'cron'         => array(
				'overdue' => isset( $raw['cron']['overdue'] ) ? max( 0, (int) $raw['cron']['overdue'] ) : 0,
			),
			'checks'       => $checks,
		);
	}
}
