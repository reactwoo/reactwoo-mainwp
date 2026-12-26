<?php
/**
 * Native security assessment policy (portal orchestration, design:
 * react-cloud docs/connect/security-assessment/ORCHESTRATION.md §3).
 *
 * Pure decisions only: entitlement and plan caps, who may do what, when a
 * site is due, how a connector failure is classed, and strict validation of
 * a security.native-policy-result/v1 answer from the connector (MainWP #73).
 * No storage, network or WordPress side effects.
 *
 * @package ReactWoo_Support_Portal
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class RW_Security_Assessment_Policy {
	const KIND           = 'native_policy';
	const ROUTE          = '/reactwoo-connector/v2/native-security-policy';
	const REQUEST_SCHEMA = 'security.native-policy-request/v1';
	const RESULT_SCHEMA  = 'security.native-policy-result/v1';
	const SOURCE         = 'wp_native_metadata';
	const REVISIONS      = array( 'native-policy.v1.1' );
	const SKEW           = 5;    // Seconds of clock skew allowed either way (agreed with the API owner).
	const MAX_COLLECTION = 60;   // A request-to-answer interval longer than this is refused.
	const SIGNATURE_HEADER = 'x-rw-response-signature';
	const SIGNATURE_DOMAIN = 'reactwoo-native-policy-response/v1';
	const JITTER         = 21600;

	/** Cadence => seconds. */
	const CADENCES = array(
		'off'     => 0,
		'monthly' => 2592000,
		'weekly'  => 604800,
		'daily'   => 86400,
	);

	/** Highest scheduled cadence per plan [proposed defaults: Paul to confirm]. */
	const PLAN_CAP = array(
		'essential' => 'monthly',
		'standard'  => 'weekly',
		'business'  => 'daily',
	);

	/** Plans whose customers may start a check themselves. */
	const CUSTOMER_RUN_PLANS = array( 'standard', 'business' );
	const CUSTOMER_PER_HOUR  = 1;
	const CUSTOMER_PER_DAY   = 5;

	/** The three controls #73 reports, with the evidence each state must carry. */
	const CONTROLS = array(
		'wp.debug_display_policy' => array( 'pass' => 'debug_display_disabled', 'fail' => 'debug_display_enabled' ),
		'wp.file_edit_policy'     => array( 'pass' => 'file_edit_disabled', 'fail' => 'file_edit_not_disabled' ),
		'wp.admin_https_policy'   => array( 'pass' => 'admin_https_forced', 'fail' => 'admin_https_not_forced' ),
	);

	/**
	 * The highest cadence a plan allows.
	 *
	 * @param string $plan maintenance_plan from connect.entitlement/v1.
	 * @return string
	 */
	public static function cadence_cap( $plan ) {
		return isset( self::PLAN_CAP[ (string) $plan ] ) ? self::PLAN_CAP[ (string) $plan ] : 'off';
	}

	/**
	 * A requested cadence, lowered to the plan's cap.
	 *
	 * @param string $requested Requested cadence.
	 * @param string $plan      Plan key.
	 * @return string
	 */
	public static function effective_cadence( $requested, $plan ) {
		$requested = isset( self::CADENCES[ (string) $requested ] ) ? (string) $requested : 'off';
		$cap       = self::cadence_cap( $plan );
		if ( 'off' === $requested || 'off' === $cap ) {
			return 'off';
		}

		// Longer interval is "lower". Take whichever runs less often.
		return self::CADENCES[ $requested ] >= self::CADENCES[ $cap ] ? $requested : $cap;
	}

	/**
	 * Whether a site may be assessed now, and every reason it may not.
	 *
	 * @param array<string,mixed> $entitlement connect.entitlement/v1 (RW_Site_Entitlement::build()).
	 * @param array<string,mixed> $settings    Site row: enabled, connector_state.
	 * @param string              $trigger     schedule, customer, operator or verification.
	 * @return array{ok:bool,reasons:array<int,string>}
	 */
	public static function runnable( array $entitlement, array $settings, $trigger = 'schedule' ) {
		$reasons = array();
		if ( 'connect.entitlement/v1' !== ( isset( $entitlement['schema'] ) ? $entitlement['schema'] : '' ) ) {
			return array( 'ok' => false, 'reasons' => array( 'entitlement_unavailable' ) );
		}
		if ( empty( $entitlement['writes_allowed'] ) ) {
			foreach ( isset( $entitlement['reasons'] ) ? (array) $entitlement['reasons'] : array( 'not_entitled' ) as $r ) {
				$reasons[] = (string) $r;
			}
			if ( array() === $reasons ) {
				$reasons[] = 'not_entitled';
			}
		}
		$plan = isset( $entitlement['maintenance_plan'] ) ? (string) $entitlement['maintenance_plan'] : 'none';
		if ( 'off' === self::cadence_cap( $plan ) ) {
			$reasons[] = 'plan_excludes_assessments';
		}
		if ( 'customer' === $trigger && ! in_array( $plan, self::CUSTOMER_RUN_PLANS, true ) ) {
			$reasons[] = 'plan_excludes_customer_runs';
		}
		if ( 'operator' !== $trigger && empty( $settings['enabled'] ) ) {
			$reasons[] = 'not_opted_in';
		}
		$state = isset( $settings['connector_state'] ) ? (string) $settings['connector_state'] : 'unknown';
		if ( 'blocked' === $state ) {
			$reasons[] = 'connector_blocked';
		}
		if ( 'not_enabled' === $state && 'operator' !== $trigger ) {
			$reasons[] = 'connector_not_enabled';
		}

		return array(
			'ok'      => array() === $reasons,
			'reasons' => array_values( array_unique( $reasons ) ),
		);
	}

	/**
	 * Who may do what. Always against the current site owner, never a
	 * request parameter.
	 *
	 * actor: user_id, operator (bool: manage_options or support role),
	 *        agency_client (bool: an agency's end client viewing a site).
	 *
	 * @param string              $action view_summary, view_evidence, configure, run, approve_quote.
	 * @param array<string,mixed> $actor  Actor.
	 * @param array<string,mixed> $site   Site: user_id.
	 * @return bool
	 */
	public static function can( $action, array $actor, array $site ) {
		$uid      = isset( $actor['user_id'] ) ? (int) $actor['user_id'] : 0;
		$operator = ! empty( $actor['operator'] );
		$owner    = $uid > 0 && isset( $site['user_id'] ) && (int) $site['user_id'] === $uid;
		$client   = ! empty( $actor['agency_client'] );
		switch ( (string) $action ) {
			case 'view_summary':
				return $operator || $owner || $client;
			case 'view_evidence':
			case 'configure':
			case 'run':
				return $operator || $owner;
			case 'approve_quote':
				return $owner && ! $client;
		}

		return false;
	}

	/**
	 * When a site is next due: a cadence after $from, plus a fixed per-site
	 * offset of up to six hours so sites do not all run together.
	 *
	 * @param int    $site_id Site.
	 * @param int    $from    Last success, or now.
	 * @param string $cadence Cadence.
	 * @return int|null Null when off.
	 */
	public static function next_due( $site_id, $from, $cadence ) {
		$seconds = isset( self::CADENCES[ (string) $cadence ] ) ? self::CADENCES[ (string) $cadence ] : 0;
		if ( $seconds <= 0 ) {
			return null;
		}

		return (int) $from + $seconds + ( crc32( 'rw-security-' . (int) $site_id ) % self::JITTER );
	}

	/**
	 * Whether a customer may start another check (at most 1 an hour and 5 a
	 * day per site).
	 *
	 * @param array<int,int> $recent Start times of recent customer runs.
	 * @param int            $now    Time.
	 * @return bool
	 */
	public static function customer_run_allowed( array $recent, $now ) {
		$hour = 0;
		$day  = 0;
		foreach ( $recent as $t ) {
			if ( (int) $t > (int) $now - 3600 ) {
				++$hour;
			}
			if ( (int) $t > (int) $now - 86400 ) {
				++$day;
			}
		}

		return $hour < self::CUSTOMER_PER_HOUR && $day < self::CUSTOMER_PER_DAY;
	}

	/**
	 * The exact body #73 accepts (it rejects any other encoding).
	 *
	 * @param int    $site_id    Portal site id.
	 * @param string $request_id 32 lowercase hex.
	 * @return string
	 */
	public static function request_body( $site_id, $request_id ) {
		return (string) wp_json_encode(
			array(
				'schema'         => self::REQUEST_SCHEMA,
				'portal_site_id' => (int) $site_id,
				'request_id'     => (string) $request_id,
			),
			JSON_UNESCAPED_SLASHES
		);
	}

	/**
	 * Class of a failed connector call (design §3.5).
	 *
	 * transient   timeout, unreachable, 5xx, 429: retry.
	 * not_enabled the site has not turned the check on: wait, do not retry.
	 * scope       401/409: signature, time, site or origin mismatch. Possibly a
	 *             copied site or a secret problem. Block; never retry.
	 * request     400: our request was wrong. Fail; an operator looks.
	 * missing     404: the connector does not have the route yet.
	 *
	 * @param WP_Error $error Error.
	 * @return string
	 */
	public static function classify( $error ) {
		$data   = $error->get_error_data();
		$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
		$code   = (string) $error->get_error_code();
		// WordPress answered, but the native-assessment route isn't registered:
		// the check is turned off on that site (QA). A connector transport that
		// is absent (no WordPress REST JSON at all) stays "missing" below.
		if ( 'rw_native_assessment_disabled' === $code || 'rw_connector_remote_disabled' === $code || 'rest_no_route' === $code ) {
			return 'not_enabled';
		}
		if ( 404 === $status || 'rw_connector_route_missing' === $code ) {
			return 'missing';
		}
		if ( 401 === $status || 403 === $status || 409 === $status ) {
			return 'scope';
		}
		if ( 400 === $status ) {
			return 'request';
		}

		return 'transient';
	}

	/**
	 * Strictly validate the connector's answer and bind it to this run. Only
	 * the validated, normalised result is ever stored.
	 *
	 * @param mixed  $data         Decoded JSON.
	 * @param string $request_id   The id this run sent.
	 * @param int    $requested_at When the request was signed.
	 * @param int    $received_at  When the answer arrived.
	 * @return array{ok:bool,reason:string,result:array<string,mixed>|null}
	 */
	public static function validate_result( $data, $request_id, $requested_at, $received_at ) {
		$bad = static function ( $reason ) {
			return array( 'ok' => false, 'reason' => $reason, 'result' => null );
		};
		$keys = array( 'schema', 'source', 'source_revision', 'observed_at', 'scope', 'request_id', 'checks' );
		if ( ! is_array( $data ) || count( $data ) !== count( $keys ) || array() !== array_diff( $keys, array_keys( $data ) ) ) {
			return $bad( 'shape' );
		}
		if ( self::RESULT_SCHEMA !== $data['schema'] || self::SOURCE !== $data['source'] ) {
			return $bad( 'schema' );
		}
		if ( ! in_array( $data['source_revision'], self::REVISIONS, true ) ) {
			return $bad( 'revision' );
		}
		if ( ! is_string( $data['request_id'] ) || ! hash_equals( (string) $request_id, $data['request_id'] ) ) {
			return $bad( 'request_id' );
		}
		if ( ! is_string( $data['observed_at'] ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $data['observed_at'] ) ) {
			return $bad( 'observed_at' );
		}
		// Agreed clock policy: collection within 60 s, and observed_at within
		// the actual request/answer interval, allowing 5 s of skew.
		$observed = strtotime( $data['observed_at'] );
		if ( (int) $received_at < (int) $requested_at || (int) $received_at - (int) $requested_at > self::MAX_COLLECTION ) {
			return $bad( 'stale' );
		}
		if ( false === $observed || $observed < (int) $requested_at - self::SKEW || $observed > (int) $received_at + self::SKEW ) {
			return $bad( 'stale' );
		}
		if ( ! in_array( $data['scope'], array( 'single_installation', 'multisite_unverified' ), true ) ) {
			return $bad( 'scope' );
		}
		$multi = 'multisite_unverified' === $data['scope'];
		if ( ! is_array( $data['checks'] ) || count( $data['checks'] ) !== count( self::CONTROLS ) ) {
			return $bad( 'checks' );
		}
		$seen   = array();
		$checks = array();
		foreach ( $data['checks'] as $c ) {
			if ( ! is_array( $c ) || 4 !== count( $c ) || ! isset( $c['control_id'], $c['state'], $c['severity'], $c['evidence_code'] ) ) {
				return $bad( 'check_shape' );
			}
			$id = $c['control_id'];
			if ( ! is_string( $id ) || ! isset( self::CONTROLS[ $id ] ) || isset( $seen[ $id ] ) ) {
				return $bad( 'control' );
			}
			$seen[ $id ] = true;
			$state       = $c['state'];
			if ( $multi ) {
				$want = array( 'manual_required', 'multisite_scope_unverified', 'unrated' );
			} elseif ( 'pass' === $state ) {
				$want = array( 'pass', self::CONTROLS[ $id ]['pass'], 'informational' );
			} elseif ( 'fail' === $state ) {
				$want = array( 'fail', self::CONTROLS[ $id ]['fail'], 'low' );
			} else {
				$want = array( 'unknown', 'policy_unobserved', 'unrated' );
			}
			if ( array( $state, $c['evidence_code'], $c['severity'] ) !== $want ) {
				return $bad( 'evidence' );
			}
			$checks[ $id ] = array(
				'control_id'    => $id,
				'state'         => $want[0],
				'severity'      => $want[2],
				'evidence_code' => $want[1],
			);
		}
		ksort( $checks );

		return array(
			'ok'     => true,
			'reason' => '',
			'result' => array(
				'schema'          => self::RESULT_SCHEMA,
				'source'          => self::SOURCE,
				'source_revision' => (string) $data['source_revision'],
				'observed_at'     => (string) $data['observed_at'],
				'scope'           => (string) $data['scope'],
				'request_id'      => (string) $data['request_id'],
				'checks'          => array_values( $checks ),
			),
		);
	}

	/**
	 * The response signing input agreed with the API owner: domain-separated,
	 * versioned, binding the request id, HTTP status and the SHA-256 of the
	 * exact response body bytes.
	 *
	 * @param string $request_id Request id.
	 * @param int    $status     HTTP status.
	 * @param string $body       Exact response body bytes.
	 * @return string
	 */
	public static function response_signing_input( $request_id, $status, $body ) {
		return self::SIGNATURE_DOMAIN . "\n" . (string) $request_id . "\n" . (int) $status . "\n" . hash( 'sha256', (string) $body );
	}

	/**
	 * Verify the connector's response signature over the exact bytes received,
	 * before anything is parsed. Missing, duplicated or malformed headers fail.
	 *
	 * @param mixed  $header     The header value(s) as received.
	 * @param string $secret     Connection key.
	 * @param string $request_id Request id this run sent.
	 * @param int    $status     HTTP status received.
	 * @param string $body       Exact body bytes received.
	 * @return string '' when valid, else a fixed reason.
	 */
	public static function verify_response_signature( $header, $secret, $request_id, $status, $body ) {
		if ( is_array( $header ) ) {
			return count( $header ) > 1 ? 'signature_duplicate' : self::verify_response_signature( reset( $header ), $secret, $request_id, $status, $body );
		}
		if ( ! is_string( $header ) || '' === $header ) {
			return 'signature_missing';
		}
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/', $header ) ) {
			return 'signature_malformed';
		}
		if ( '' === (string) $secret ) {
			return 'signature_no_key';
		}
		$want = hash_hmac( 'sha256', self::response_signing_input( $request_id, $status, $body ), (string) $secret );

		return hash_equals( $want, $header ) ? '' : 'signature_mismatch';
	}
}
