<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Maint_Client {
	const DEFAULT_TIMEOUT = 20;
	const ENROLL_TIMEOUT  = 180;

	public static function enroll_site( $site, array $extra = array(), $idempotency_key = '' ) {
		if ( ! $site ) {
			return new WP_Error( 'rw_maint_missing_site', 'Managed site is required.' );
		}

		return self::post( 'enroll', self::enrol_payload( $site, $extra ), $idempotency_key );
	}

	/**
	 * Signed body for operational enrolment.
	 * Phone is included only when the subscriber has a billing phone.
	 *
	 * @param object              $site  Managed site.
	 * @param array<string,mixed> $extra Connection and entitlement fields.
	 * @return array<string,mixed>
	 */
	public static function enrol_payload( $site, array $extra = array() ) {
		$customer_id = isset( $site->user_id ) ? (int) $site->user_id : 0;
		$phone       = isset( $site->client_phone ) ? trim( (string) $site->client_phone ) : '';
		$client      = self::client_fields(
			isset( $site->client_name ) ? $site->client_name : '',
			isset( $site->client_company ) ? $site->client_company : '',
			isset( $site->client_email ) ? $site->client_email : '',
			$customer_id,
			$phone
		);
		$client['client_locale']  = isset( $site->client_locale ) ? $site->client_locale : '';
		$client['report_email']   = isset( $site->report_email ) ? $site->report_email : '';
		$client['report_enabled'] = isset( $site->report_enabled ) ? (int) $site->report_enabled : 1;

		$payload = array(
			'portal_site_id'  => (int) $site->id,
			'subscription_id' => (int) $site->subscription_id,
			'user_id'         => $customer_id,
			'site_url'        => $site->site_url,
			'site_name'       => isset( $site->site_name ) ? $site->site_name : '',
			'client'          => $client,
		);

		if ( isset( $extra['connection'] ) && is_array( $extra['connection'] ) ) {
			$payload['connection'] = $extra['connection'];
		}
		if ( isset( $extra['maintenance_entitlements'] ) && is_array( $extra['maintenance_entitlements'] ) ) {
			$payload['maintenance_entitlements'] = $extra['maintenance_entitlements'];
		}

		return $payload;
	}

	/**
	 * Signed body for a subscriber details update.
	 *
	 * @param int                 $user_id  WooCommerce customer id.
	 * @param array<string,mixed> $identity Identity from RW_Identity.
	 * @return array<string,mixed>
	 */
	public static function client_update_payload( $user_id, array $identity ) {
		$user_id = (int) $user_id;
		$phone   = isset( $identity['client_phone'] ) ? (string) $identity['client_phone'] : '';

		return array(
			'customer_id' => $user_id,
			'client'      => self::client_fields(
				isset( $identity['client_name'] ) ? $identity['client_name'] : '',
				isset( $identity['client_company'] ) ? $identity['client_company'] : '',
				isset( $identity['client_email'] ) ? $identity['client_email'] : '',
				$user_id,
				$phone
			),
		);
	}

	/**
	 * @param int                       $user_id WooCommerce customer id.
	 * @param array<string,mixed>|null  $identity Subscriber identity.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function update_client( $user_id, $identity = null ) {
		$user_id = (int) $user_id;
		if ( ! is_array( $identity ) ) {
			$identity = class_exists( 'RW_Identity' ) ? RW_Identity::from_user( $user_id ) : array();
		}

		return self::post( 'client-update', self::client_update_payload( $user_id, $identity ) );
	}

	/**
	 * Subscriber fields. Billing phone is omitted when it is empty.
	 *
	 * @param string $name
	 * @param string $company
	 * @param string $email
	 * @param int    $customer_id
	 * @param string $phone
	 * @return array<string,mixed>
	 */
	public static function client_fields( $name, $company, $email, $customer_id, $phone = '' ) {
		$client = array(
			'client_name'    => (string) $name,
			'client_company' => (string) $company,
			'client_email'   => (string) $email,
			'customer_id'    => (int) $customer_id,
		);
		$phone  = trim( (string) $phone );
		if ( '' !== $phone ) {
			$client['client_phone'] = $phone;
		}

		return $client;
	}

	/**
	 * Ask the hub to run pending updates, naming the fresh on-site snapshot
	 * taken for them. The hub refuses without one (rw_update_unprotected).
	 *
	 * @param object $site        Portal managed site.
	 * @param string $backup_ref  Snapshot reference.
	 * @param string $snapshot_at Snapshot time (ISO 8601 or MySQL GMT).
	 * @return array|WP_Error
	 */
	public static function run_updates( $site, $backup_ref, $snapshot_at ) {
		if ( ! $site ) {
			return new WP_Error( 'rw_maint_missing_site', 'Managed site is required.' );
		}

		return self::post(
			'run-updates',
			array(
				'portal_site_id' => (int) $site->id,
				'backup_ref'     => (string) $backup_ref,
				'snapshot_at'    => (string) $snapshot_at,
			)
		);
	}

	public static function update_site_status( $site, $action ) {
		if ( ! $site ) {
			return new WP_Error( 'rw_maint_missing_site', 'Managed site is required.' );
		}

		$payload = array(
			'portal_site_id' => (int) $site->id,
		);

		return self::post( $action, $payload );
	}

	/**
	 * Test the connection to the maintenance hub (URL + shared secret). Use from Support Portal settings.
	 *
	 * @return true|WP_Error True on success, WP_Error on failure.
	 */
	/**
	 * Read the synced maintenance snapshot for one enrolled site.
	 *
	 * @param object $site Portal managed site.
	 * @return array|WP_Error
	 */
	public static function fetch_site_status( $site ) {
		if ( ! $site ) {
			return new WP_Error( 'rw_maint_missing_site', 'Managed site is required.' );
		}

		return self::post(
			'status',
			array(
				'portal_site_id'  => (int) $site->id,
				'subscription_id' => (int) $site->subscription_id,
			)
		);
	}

	/**
	 * Monthly report figures for one site and period (P3-08).
	 *
	 * @param object $site Managed site.
	 * @param int    $from Period start (Unix).
	 * @param int    $to   Period end (Unix, exclusive).
	 * @return array|WP_Error
	 */
	public static function fetch_site_report( $site, $from, $to ) {
		if ( ! $site ) {
			return new WP_Error( 'rw_maint_missing_site', 'Managed site is required.' );
		}

		return self::post(
			'report',
			array(
				'portal_site_id'  => (int) $site->id,
				'subscription_id' => (int) $site->subscription_id,
				'from'            => (int) $from,
				'to'              => (int) $to,
			)
		);
	}

	public static function test_connection() {
		$result = self::post( 'test', array() );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return true;
	}

	public static function update_subscription_sites( $subscription_id, $portal_status ) {
		$action = self::map_portal_status_to_action( $portal_status );
		if ( ! $action ) {
			return;
		}

		$sites = RW_Sites::get_sites_by_subscription( $subscription_id );
		if ( empty( $sites ) ) {
			return;
		}

		foreach ( $sites as $site ) {
			$result = self::update_site_status( $site, $action );
			self::log_request_result( $action, $site->id, $result );
		}
	}

	/**
	 * Bridge actions that change customer sites; refused while paused.
	 */
	const PAUSE_BLOCKED_ACTIONS = array( 'enroll', 'resume', 'reconnect', 'backup', 'run-updates', 'security-scan', 'site-handover' );

	/**
	 * Dormant: ask the hub to move a website to its new site id. The hub has
	 * no such route until customer reconnection is activated.
	 *
	 * @param array<string,mixed> $payload maint.site-handover/v1.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function hand_over_site( array $payload ) {
		return self::post( 'site-handover', $payload );
	}

	private static function post( $action, array $payload, $idempotency_key = '' ) {
		if ( class_exists( 'RW_Portal_Settings' ) && RW_Portal_Settings::remote_actions_paused()
			&& in_array( trim( (string) $action, '/' ), self::PAUSE_BLOCKED_ACTIONS, true ) ) {
			return RW_Portal_Settings::paused_error();
		}

		$endpoint = self::endpoint_url( $action );
		if ( is_wp_error( $endpoint ) ) {
			return $endpoint;
		}

		$body    = wp_json_encode( $payload );
		$headers = array(
			'Content-Type' => 'application/json',
		);

		$signature_headers = self::build_signature_headers( 'POST', $action, $body );
		if ( is_wp_error( $signature_headers ) ) {
			return $signature_headers;
		}

		$headers = array_merge( $headers, $signature_headers );
		$idempotency_key = trim( (string) $idempotency_key );
		if ( strlen( $idempotency_key ) >= 8 && strlen( $idempotency_key ) <= 128 && preg_match( '/^[A-Za-z0-9._:-]+$/', $idempotency_key ) ) {
			$headers['X-RW-Idempotency-Key'] = $idempotency_key;
		}

		$response = wp_remote_post(
			$endpoint,
			array(
				'timeout' => self::timeout_for( $action ),
				'headers' => $headers,
				'body'    => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'rw_maint_request_failed', $response->get_error_message() );
		}

		$code = wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code < 200 || $code >= 300 ) {
			$message = 'Maintenance hub responded with an error.';
			if ( is_array( $data ) && ! empty( $data['code'] ) && 0 === strpos( (string) $data['code'], 'rw_' ) && ! empty( $data['message'] ) ) {
				$candidate = sanitize_text_field( (string) $data['message'] );
				if ( '' !== $candidate && strlen( $candidate ) <= 240 && self::customer_safe( $candidate ) ) {
					$message = $candidate;
				}
			}
			return new WP_Error(
				'rw_maint_bad_response',
				$message,
				array(
					'status' => $code,
					'body'   => RW_Redact::scrub( is_array( $data ) ? $data : array() ),
				)
			);
		}

		return is_array( $data ) ? $data : array();
	}

	/**
	 * Whether a hub message may be shown to a customer. Messages that name the
	 * underlying maintenance software are replaced with a generic one.
	 *
	 * @param string $message Message.
	 * @return bool
	 */
	public static function customer_safe( $message ) {
		return false === stripos( (string) $message, 'mainwp' );
	}

	private static function build_signature_headers( $method, $action, $body ) {
		$secret = self::get_secret();
		if ( '' === $secret ) {
			return new WP_Error( 'rw_maint_secret_missing', 'Maintenance hub secret is not configured.' );
		}

		$timestamp = (string) time();
		$nonce     = self::random_nonce();
		$path = self::signing_path( $action );
		$payload   = strtoupper( $method ) . '|' . $path . '|' . $timestamp . '|' . $nonce . '|' . hash( 'sha256', (string) $body );
		$signature = hash_hmac( 'sha256', $payload, $secret );

		return array(
			'X-RW-Timestamp' => $timestamp,
			'X-RW-Nonce'     => $nonce,
			'X-RW-Signature' => $signature,
			'X-RW-Path'      => $path,
		);
	}

	private static function timeout_for( $action ) {
		$default = ( 'enroll' === $action ) ? self::ENROLL_TIMEOUT : self::DEFAULT_TIMEOUT;

		return (int) apply_filters( 'rw_portal_maint_timeout', $default, $action );
	}

	private static function endpoint_url( $action ) {
		$base = self::get_base_url();
		if ( '' === $base ) {
			return new WP_Error( 'rw_maint_url_missing', 'Maintenance hub URL is not configured.' );
		}

		$route = '/reactwoo-maint/v1/' . ltrim( (string) $action, '/' );
		return RW_Rest_Url::build( $base, $route, RW_Rest_Url::configured_style() );
	}

	private static function get_base_url() {
		$url = (string) get_option( 'rw_portal_maint_url', '' );
		$url = (string) apply_filters( 'rw_portal_maint_url', $url );

		return rtrim( $url, '/' );
	}

	private static function get_secret() {
		$opened = RW_Portal_Secret_Box::read( 'rw_portal_maint_secret' );
		$secret = (string) $opened['value'];

		$secret = (string) apply_filters( 'rw_portal_maint_secret', $secret );

		return self::normalize_secret( $secret );
	}

	private static function signing_path( $action ) {
		return RW_Rest_Url::sign_path( '/reactwoo-maint/v1/' . ltrim( (string) $action, '/' ) );
	}

	private static function map_portal_status_to_action( $portal_status ) {
		switch ( $portal_status ) {
			case 'connected':
				return 'resume';
			case 'suspended':
				return 'suspend';
			case 'disconnected':
				return 'disconnect';
			default:
				return '';
		}
	}

	private static function random_nonce() {
		try {
			return bin2hex( random_bytes( 16 ) );
		} catch ( Exception $e ) {
			return wp_generate_password( 32, false, false );
		}
	}

	private static function normalize_secret( $secret ) {
		$secret = (string) $secret;
		if ( '' === $secret ) {
			return '';
		}

		if ( 64 === strlen( $secret ) && ctype_xdigit( $secret ) ) {
			return strtolower( $secret );
		}

		return hash( 'sha256', $secret );
	}

	private static function log_request_result( $action, $site_id, $result ) {
		if ( is_wp_error( $result ) ) {
			RW_Audit::log(
				'maint_' . sanitize_key( $action ) . '_failed',
				array(
					'managed_site_id' => (int) $site_id,
					'error'           => $result->get_error_message(),
				)
			);

			return;
		}

		RW_Audit::log(
			'maint_' . sanitize_key( $action ) . '_sent',
			array(
				'managed_site_id' => (int) $site_id,
			)
		);
	}
}
