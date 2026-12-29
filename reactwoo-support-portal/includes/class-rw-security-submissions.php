<?php
/**
 * Portal outbox for native assessment results to Security Core (design:
 * react-cloud docs/connect/security-assessment/ORCHESTRATION.md §3.6, §4).
 *
 * The same delivery rules as the hub's event outbox (M5, N2, N3):
 * - a result is stored durably before any network call, and its row is
 *   deleted only when Security Core acknowledges it;
 * - a sender claims a row with a lease, so two ticks never send it twice;
 * - outage failures (unreachable, 5xx, 408, 429) retry for 30 days; other
 *   failures stop after 20 attempts; a rejected request is dead at once;
 *   every dead row says why;
 * - a result whose source_revision Security Core does not declare is held,
 *   never sent or dead-lettered, and released when it is declared;
 * - dead rows come back only through a filtered, limited, paced replay.
 *
 * Contract (agreed with the API owner on react-cloud #11):
 * - envelope security.assessment-submission/v1 with trigger,
 *   response_sha256 and response_authentication connector_hmac_v1 (the
 *   portal attests it verified the connector signature; connector secrets
 *   never leave the portal), and verification_target for remediation
 *   verification runs;
 * - portal-to-API requests are signed over method, route, timestamp, nonce
 *   and body digest with a dedicated credential (RW_SECURITY_CORE_KEY);
 * - the installation id is an immutable, server-issued lowercase UUID set
 *   in wp-config (RW_SECURITY_INSTALLATION_ID), never generated or stored
 *   in the database, so a cloned database cannot act as this installation;
 * - every attempt uses a fresh transport nonce; a retried submission with
 *   the same run_uid, request_id and payload returns the original outcome;
 * - POST /v1/security/assessments; Security Core answers
 *   security.assessment-response/v1 echoing installation_id,
 *   portal_site_id, run_uid and request_id, with an outcome (accepted,
 *   held, rejected), a nullable reason_code, processed_at and per-finding
 *   results (finding, projection, finding_revision, verification);
 * - GET /v1/security/capabilities (security.capabilities/v1), refreshed
 *   every 15 minutes; anything unavailable or incompatible is held.
 *
 * Final contract direction: reactwoo-mainwp #89 comment 8003299729. The API
 * owner owns the endpoints, persistence, finding revisions, verification
 * policy and Flow.
 *
 * Off unless rw_security_submissions_enabled is '1' and the URL, key and
 * installation id are all configured.
 *
 * @package ReactWoo_Support_Portal
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class RW_Security_Submissions {
	const FLAG          = 'rw_security_submissions_enabled';
	const URL_OPTION    = 'rw_security_core_url';
	const KEY_CONSTANT  = 'RW_SECURITY_CORE_KEY';
	const INSTALLATION  = 'RW_SECURITY_INSTALLATION_ID';
	const RESPONSE      = 'security.assessment-response/v1';
	const CAPS_SCHEMA   = 'security.capabilities/v1';
	const SOURCE        = 'wp_native_metadata';
	const RESULT_SCHEMA = 'security.native-policy-result/v1';
	const HISTORICAL    = 'historical_only';
	const CODE_PATTERN  = '/^[a-z][a-z0-9_.-]{0,63}$/';
	/** Checkpoint states Security Core reports (contract, 26 Dec). */
	const CHECKPOINT_STATES = array( 'open', 'resolved', 'unconfirmed' );
	const AUTH          = 'connector_hmac_v1';
	const CAPS          = 'rw_security_core_caps';
	const SCHEMA        = 'security.assessment-submission/v1';
	const SUBMIT_PATH   = '/v1/security/assessments';
	const CAPS_PATH     = '/v1/security/capabilities';
	const CAPS_TTL      = 900;
	const LEASE_FOR     = 300;
	const BATCH         = 25;
	const MAX_ATTEMPTS  = 20;
	const OUTAGE_KEEP   = 2592000;
	const BACKOFF       = array( 60, 300, 900, 3600, 10800, 21600 );
	const PERMANENT     = array( 400, 413, 422 );
	const REPLAY_LIMIT  = 50;
	const REPLAY_SPREAD = 60;
	const TIMEOUT       = 15;

	/**
	 * Submissions run only when turned on and configured.
	 *
	 * @return bool
	 */
	public static function enabled() {
		return '1' === (string) get_option( self::FLAG, '0' ) && '' !== self::url() && '' !== self::key() && '' !== self::installation_id();
	}

	/**
	 * Store a succeeded run's result for Security Core. Called by
	 * RW_Security_Assessments when a run succeeds. Idempotent per run.
	 *
	 * @param array<string,mixed> $run    Run row (id, run_uid, managed_site_id, request_id, started_at, run_trigger, response_sha256).
	 * @param array<string,mixed> $result Validated native-policy result.
	 * @param int                 $now    Time.
	 * @return string pending, held, or '' when submissions are off.
	 */
	public static function enqueue( array $run, array $result, $now ) {
		if ( ! self::enabled() ) {
			return '';
		}
		global $wpdb;
		$t        = RW_DB::table( 'security_outbox' );
		$revision = isset( $result['source_revision'] ) ? (string) $result['source_revision'] : '';
		$digest   = isset( $run['response_sha256'] ) ? (string) $run['response_sha256'] : '';
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/', $digest ) ) {
			return ''; // Only a signature-verified answer is ever submitted.
		}
		$status  = self::accepts( $revision, $now ) ? 'pending' : 'held';
		$payload = array(
			'schema'                  => self::SCHEMA,
			'installation_id'         => self::installation_id(),
			'portal_site_id'          => (int) $run['managed_site_id'],
			'run_uid'                 => (string) $run['run_uid'],
			'request_id'              => (string) $run['request_id'],
			'trigger'                 => (string) $run['run_trigger'],
			'requested_at'            => gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( (string) $run['started_at'] . ' UTC' ) ),
			'received_at'             => gmdate( 'Y-m-d\TH:i:s\Z', self::received( $run, $now ) ),
			'collection'              => 'portal_signed_request',
			'response_sha256'         => $digest,
			'response_authentication' => self::AUTH,
			'result'                  => $result,
		);
		if ( 'verification' === (string) $run['run_trigger'] && isset( $run['verification_target'] ) && is_array( $run['verification_target'] ) ) {
			$payload['verification_target'] = $run['verification_target'];
		}
		if ( method_exists( $wpdb, 'suppress_errors' ) ) {
			$quiet = $wpdb->suppress_errors( true );
		}
		$ok = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
			$t,
			array(
				'run_id'          => (int) $run['id'],
				'run_uid'         => (string) $run['run_uid'],
				'managed_site_id' => (int) $run['managed_site_id'],
				'source_revision' => substr( $revision, 0, 40 ),
				'payload'         => (string) wp_json_encode( $payload, JSON_UNESCAPED_SLASHES ),
				'status'          => $status,
				'attempts'        => 0,
				'next_attempt_at' => self::at( $now ),
				'last_error'      => 'held' === $status ? 'Security Core does not accept ' . substr( $revision, 0, 40 ) . ' yet.' : '',
				'dead_reason'     => '',
				'created_at'      => self::at( $now ),
				'updated_at'      => self::at( $now ),
			)
		); // A second enqueue for the same run fails on the unique run_id; the first row stands.
		if ( isset( $quiet ) ) {
			$wpdb->suppress_errors( $quiet );
		}
		if ( $ok ) {
			self::run_state( (int) $run['id'], $status );
		}

		return $ok ? $status : '';
	}

	/**
	 * Release held rows Security Core now accepts, then deliver due rows.
	 *
	 * @param int $now Time.
	 * @return int Acknowledged.
	 */
	public static function flush( $now ) {
		if ( ! self::enabled() ) {
			return 0;
		}
		self::release_held( $now );
		global $wpdb;
		$t    = RW_DB::table( 'security_outbox' );
		$at   = self::at( $now );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE status = 'pending' AND next_attempt_at <= %s AND ( lease_until IS NULL OR lease_until < %s ) ORDER BY id ASC LIMIT %d", $at, $at, self::BATCH ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
		$sent = 0;
		foreach ( (array) $rows as $row ) {
			if ( self::deliver( $row, $now ) ) {
				++$sent;
			}
		}

		return $sent;
	}

	/**
	 * Claim one row, post it, and act on Security Core's answer.
	 *
	 * @param array<string,mixed> $row Outbox row.
	 * @param int                 $now Time.
	 * @return bool Acknowledged.
	 */
	public static function deliver( array $row, $now ) {
		global $wpdb;
		$t     = RW_DB::table( 'security_outbox' );
		$at    = self::at( $now );
		$token = bin2hex( random_bytes( 16 ) );
		$won   = $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET lease_token = %s, lease_until = %s, updated_at = %s WHERE id = %d AND status = 'pending' AND ( lease_until IS NULL OR lease_until < %s )", $token, self::at( $now + self::LEASE_FOR ), $at, (int) $row['id'], $at ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
		if ( 1 !== (int) $won ) {
			return false;
		}
		$post   = apply_filters( 'rw_security_core_post', array( __CLASS__, 'post' ) );
		$answer = call_user_func( $post, self::SUBMIT_PATH, (string) $row['payload'] );
		$state  = self::outcome( $answer, (array) json_decode( (string) $row['payload'], true ) );
		if ( ! is_wp_error( $answer ) && 'accepted' === $state ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE id = %d AND lease_token = %s", (int) $row['id'], $token ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
			self::run_state( (int) $row['run_id'], 'accepted', $answer );
			return true;
		}
		if ( ! is_wp_error( $answer ) && 'mismatch' === $state ) {
			// An answer for a different submission: never treat it as ours.
			self::settle( $row, $token, 'retry', 'Security Core answered for another submission.', 'other', $now, true );
			RW_Audit::log( 'security_submission_mismatch', array( 'managed_site_id' => (int) $row['managed_site_id'] ) );
			return false;
		}
		if ( ! is_wp_error( $answer ) && 'held' === $state ) {
			delete_option( self::CAPS );
			// Counted, so a row Security Core keeps holding while its
			// capabilities still accept the revision backs off (QA L1):
			// 1 min, 5 min, 15 min, 1 h, 3 h, then every 6 h.
			self::settle( $row, $token, 'held', 'Security Core held it: ' . self::code( $answer ), '', $now, true );
			return false;
		}
		if ( ! is_wp_error( $answer ) && 'rejected' === $state ) {
			self::settle( $row, $token, 'dead', 'Security Core rejected it: ' . self::code( $answer ), 'rejected', $now, false );
			RW_Audit::log( 'security_submission_rejected', array( 'managed_site_id' => (int) $row['managed_site_id'], 'message' => self::code( $answer ) ) );
			return false;
		}
		$code   = 0;
		$reason = 'Not acknowledged by Security Core.';
		// (No usable outcome: a lost or unreadable acknowledgement is retried.
		// Security Core returns the original outcome for the same submission.)
		if ( is_wp_error( $answer ) ) {
			$data   = $answer->get_error_data();
			$code   = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
			$reason = $answer->get_error_code() . ( $code ? ' (HTTP ' . $code . ')' : '' );
		}
		$class = self::failure_class( $code, is_wp_error( $answer ) ? $answer->get_error_code() : 'not_acknowledged' );
		self::settle( $row, $token, 'retry', $reason, $class, $now, true );

		return false;
	}

	/**
	 * outage, auth, rejected or other (the hub's N3 classes).
	 *
	 * @param int    $code       HTTP status, 0 when none.
	 * @param string $error_code Error code.
	 * @return string
	 */
	public static function failure_class( $code, $error_code ) {
		$code = (int) $code;
		if ( in_array( $code, self::PERMANENT, true ) ) {
			return 'rejected';
		}
		if ( 401 === $code || 403 === $code ) {
			return 'auth';
		}
		if ( 0 === $code ? in_array( $error_code, array( 'rw_security_core_unreachable', '' ), true ) : ( $code >= 500 || 408 === $code || 429 === $code ) ) {
			return 'outage';
		}

		return 'other';
	}

	/**
	 * Default transport: signed POST to Security Core. The signing follows
	 * the connector convention (METHOD|path|timestamp|nonce|sha256(body)),
	 * with a key from wp-config, never stored in the database.
	 *
	 * @param string $path Path.
	 * @param string $body JSON body.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function post( $path, $body ) {
		return self::request( 'POST', $path, $body );
	}

	/**
	 * Whether Security Core currently accepts this source revision, from
	 * its security.capabilities/v1 declaration (refreshed every 15 minutes).
	 * Everything is held while Security Core is unavailable, switched off,
	 * or declares anything this portal does not produce: this submission
	 * schema, security.assessment-response/v1, the native source with its
	 * result schema and connector_hmac_v1, and timing limits at least as
	 * wide as the portal's own (60 s collection, 5 s skew). A capability
	 * declaration is not authorisation; Security Core still decides.
	 *
	 * @param string $revision source_revision.
	 * @param int    $now      Time.
	 * @param bool   $force    Ask now.
	 * @return bool
	 */
	public static function accepts( $revision, $now, $force = false ) {
		$caps = get_option( self::CAPS, array() );
		$caps = is_array( $caps ) && isset( $caps['revisions'], $caps['checked_at'] ) ? $caps : null;
		if ( $force || null === $caps || (int) $now - (int) $caps['checked_at'] >= self::CAPS_TTL ) {
			$get    = apply_filters( 'rw_security_core_get', array( __CLASS__, 'get' ) );
			$answer = call_user_func( $get, self::CAPS_PATH );
			// Unavailable or unreadable: accept nothing until the next refresh.
			$caps = array(
				'revisions'  => is_array( $answer ) ? self::accepted_revisions( $answer ) : array(),
				'checked_at' => (int) $now,
			);
			update_option( self::CAPS, $caps, false );
		}

		return in_array( (string) $revision, $caps['revisions'], true );
	}

	/**
	 * Source revisions a security.capabilities/v1 declaration lets this
	 * portal submit; none when anything is incompatible.
	 *
	 * @param array<string,mixed> $caps Declaration.
	 * @return array<int,string>
	 */
	public static function accepted_revisions( array $caps ) {
		$sa = isset( $caps['security_assessments'] ) && is_array( $caps['security_assessments'] ) ? $caps['security_assessments'] : null;
		if ( self::CAPS_SCHEMA !== ( isset( $caps['schema'] ) ? $caps['schema'] : '' ) || null === $sa || true !== ( isset( $sa['enabled'] ) ? $sa['enabled'] : null ) ) {
			return array();
		}
		if ( ! isset( $sa['submission_schemas'] ) || ! is_array( $sa['submission_schemas'] ) || ! in_array( self::SCHEMA, $sa['submission_schemas'], true ) || self::RESPONSE !== ( isset( $sa['response_schema'] ) ? $sa['response_schema'] : '' ) ) {
			return array();
		}
		$policy = isset( $sa['policy'] ) && is_array( $sa['policy'] ) ? $sa['policy'] : array();
		$window = isset( $policy['max_request_duration_seconds'] ) ? $policy['max_request_duration_seconds'] : null;
		$skew   = isset( $policy['max_clock_skew_seconds'] ) ? $policy['max_clock_skew_seconds'] : null;
		if ( ! is_int( $window ) || ! is_int( $skew ) || $window < RW_Security_Assessment_Policy::MAX_COLLECTION || $skew < RW_Security_Assessment_Policy::SKEW ) {
			return array();
		}
		$out = array();
		foreach ( isset( $sa['sources'] ) && is_array( $sa['sources'] ) ? $sa['sources'] : array() as $src ) {
			if ( ! is_array( $src ) || self::SOURCE !== ( isset( $src['source'] ) ? $src['source'] : '' ) || self::RESULT_SCHEMA !== ( isset( $src['result_schema'] ) ? $src['result_schema'] : '' ) || self::AUTH !== ( isset( $src['response_authentication'] ) ? $src['response_authentication'] : '' ) || ! isset( $src['source_revisions'] ) || ! is_array( $src['source_revisions'] ) ) {
				continue;
			}
			foreach ( $src['source_revisions'] as $rev ) {
				if ( is_string( $rev ) && in_array( $rev, RW_Security_Assessment_Policy::REVISIONS, true ) ) {
					$out[] = $rev;
				}
			}
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * @param string $path Path.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function get( $path ) {
		return self::request( 'GET', $path, '' );
	}

	/**
	 * Make held rows pending once their revision is accepted and their
	 * back-off has passed (a row Security Core itself held waits, QA L1).
	 *
	 * @param int $now Time.
	 * @return int Released.
	 */
	public static function release_held( $now ) {
		global $wpdb;
		$t    = RW_DB::table( 'security_outbox' );
		$at   = self::at( $now );
		$revs = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT source_revision FROM {$t} WHERE status = 'held' AND next_attempt_at <= %s", $at ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
		$n    = 0;
		foreach ( (array) $revs as $rev ) {
			if ( self::accepts( (string) $rev, $now ) ) {
				$n += (int) $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = 'pending', last_error = '', updated_at = %s WHERE status = 'held' AND source_revision = %s AND next_attempt_at <= %s", $at, (string) $rev, $at ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
			}
		}

		return $n;
	}

	/**
	 * Counts by status and dead reason, for the operator screen and CLI.
	 *
	 * @return array{pending:int,held:int,dead:int,dead_reasons:array<string,int>}
	 */
	public static function stats() {
		global $wpdb;
		$t   = RW_DB::table( 'security_outbox' );
		$out = array( 'pending' => 0, 'held' => 0, 'dead' => 0, 'dead_reasons' => array() );
		foreach ( (array) $wpdb->get_results( "SELECT status, dead_reason, COUNT(*) AS n FROM {$t} GROUP BY status, dead_reason", ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table, no input.
			$s = (string) $r['status'];
			if ( isset( $out[ $s ] ) && 'dead_reasons' !== $s ) {
				$out[ $s ] += (int) $r['n'];
			}
			if ( 'dead' === $s ) {
				$out['dead_reasons'][ '' !== (string) $r['dead_reason'] ? (string) $r['dead_reason'] : 'other' ] = (int) $r['n'];
			}
		}

		return $out;
	}

	/**
	 * Controlled replay of dead rows: filtered, limited, spread out.
	 *
	 * @param array<string,mixed> $o reason, site, limit, spread, dry-run.
	 * @param int                 $now Time.
	 * @return array{matched:int,replayed:int}
	 */
	public static function replay( array $o, $now ) {
		global $wpdb;
		$t     = RW_DB::table( 'security_outbox' );
		$where = array( "status = 'dead'" );
		$vals  = array();
		if ( ! empty( $o['reason'] ) ) {
			$where[] = 'dead_reason = %s';
			$vals[]  = sanitize_key( (string) $o['reason'] );
		}
		if ( ! empty( $o['site'] ) ) {
			$where[] = 'managed_site_id = %d';
			$vals[]  = (int) $o['site'];
		}
		$sql  = "SELECT id FROM {$t} WHERE " . implode( ' AND ', $where ) . ' ORDER BY id ASC';
		$rows = (array) $wpdb->get_col( array() === $vals ? $sql : $wpdb->prepare( $sql, $vals ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- own table; values prepared.
		$out  = array( 'matched' => count( $rows ), 'replayed' => 0 );
		$lim  = isset( $o['limit'] ) ? max( 1, (int) $o['limit'] ) : self::REPLAY_LIMIT;
		$gap  = isset( $o['spread'] ) ? max( 0, (int) $o['spread'] ) : self::REPLAY_SPREAD;
		foreach ( array_slice( $rows, 0, $lim ) as $i => $id ) {
			if ( ! empty( $o['dry-run'] ) ) {
				++$out['replayed'];
				continue;
			}
			$out['replayed'] += (int) $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = 'pending', attempts = 0, dead_reason = '', next_attempt_at = %s, created_at = %s, updated_at = %s WHERE id = %d AND status = 'dead'", self::at( $now + $i * $gap ), self::at( $now ), self::at( $now ), (int) $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
		}
		if ( empty( $o['dry-run'] ) && $out['replayed'] > 0 ) {
			RW_Audit::log( 'security_submissions_replayed', array( 'message' => 'replayed=' . $out['replayed'] . ' matched=' . $out['matched'] ) );
		}

		return $out;
	}

	/**
	 * This installation's id: the server-issued lowercase UUID from
	 * wp-config, or '' (submissions stay off). Never derived from a domain,
	 * user or site URL, never generated here, never transformed.
	 *
	 * @return string
	 */
	public static function installation_id() {
		$id = defined( self::INSTALLATION ) && is_string( constant( self::INSTALLATION ) ) ? (string) constant( self::INSTALLATION ) : '';

		return 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id ) ? $id : '';
	}

	/**
	 * Read Security Core's security.assessment-response/v1: accepted, held,
	 * rejected, mismatch (an answer naming a different installation, site,
	 * run or request) or '' (unusable, so retried).
	 *
	 * @param mixed               $answer Decoded answer or WP_Error.
	 * @param array<string,mixed> $sent   The submission that was sent.
	 * @return string
	 */
	public static function outcome( $answer, array $sent ) {
		if ( ! is_array( $answer ) || self::RESPONSE !== ( isset( $answer['schema'] ) ? $answer['schema'] : '' ) || ! isset( $answer['outcome'] ) || ! is_string( $answer['outcome'] ) ) {
			return '';
		}
		if ( ! isset( $answer['portal_site_id'] ) || ! is_int( $answer['portal_site_id'] ) ) {
			return ''; // The site id is an integer, never "11".
		}
		foreach ( array( 'installation_id', 'portal_site_id', 'run_uid', 'request_id' ) as $field ) {
			if ( ! isset( $answer[ $field ], $sent[ $field ] ) || ! is_scalar( $answer[ $field ] ) || ! hash_equals( (string) $sent[ $field ], (string) $answer[ $field ] ) ) {
				return 'mismatch';
			}
		}
		if ( ! in_array( $answer['outcome'], array( 'accepted', 'held', 'rejected' ), true ) ) {
			return '';
		}
		// reason_code is required and nullable; processed_at is a date-time.
		if ( ! array_key_exists( 'reason_code', $answer ) || ( null !== $answer['reason_code'] && ( ! is_string( $answer['reason_code'] ) || 1 !== preg_match( self::CODE_PATTERN, $answer['reason_code'] ) ) ) ) {
			return '';
		}
		if ( ! isset( $answer['processed_at'] ) || ! self::is_time( $answer['processed_at'] ) ) {
			return '';
		}
		if ( 'accepted' === $answer['outcome'] && ! self::results_match( $answer, $sent ) ) {
			return '';
		}

		return $answer['outcome'];
	}

	/**
	 * An accepted answer carries exactly one result for each of the three
	 * native controls that were submitted (unique, none extra), each a
	 * security.finding/v1 for this site with a well-formed projection. A
	 * historical_only answer may not accept, open, change or verify anything.
	 *
	 * @param array<string,mixed> $answer Answer.
	 * @param array<string,mixed> $sent   The submission that was sent.
	 * @return bool
	 */
	public static function results_match( array $answer, array $sent ) {
		if ( ! isset( $answer['results'] ) || ! is_array( $answer['results'] ) || array_keys( $answer['results'] ) !== range( 0, count( $answer['results'] ) - 1 ) ) {
			return false;
		}
		$expected = array();
		$checks   = isset( $sent['result']['checks'] ) && is_array( $sent['result']['checks'] ) ? $sent['result']['checks'] : array();
		foreach ( $checks as $c ) {
			if ( is_array( $c ) && isset( $c['control_id'] ) && is_string( $c['control_id'] ) && isset( RW_Security_Assessment_Policy::CONTROLS[ $c['control_id'] ] ) ) {
				$expected[ $c['control_id'] ] = true;
			}
		}
		$native = count( RW_Security_Assessment_Policy::CONTROLS );
		if ( count( $expected ) !== $native || count( $answer['results'] ) !== $native ) {
			return false;
		}
		$historical = self::HISTORICAL === $answer['reason_code'];
		$seen       = array();
		foreach ( $answer['results'] as $r ) {
			if ( ! is_array( $r ) || ! isset( $r['finding'], $r['projection'], $r['verification'] ) || ! array_key_exists( 'finding_revision', $r ) || ! is_array( $r['finding'] ) || ! is_array( $r['projection'] ) || ! is_array( $r['verification'] ) ) {
				return false;
			}
			$f = $r['finding'];
			$p = $r['projection'];
			$v = $r['verification'];
			if ( 'security.finding/v1' !== ( isset( $f['schema'] ) ? $f['schema'] : '' ) || ! isset( $f['control_id'], $f['finding_id'], $f['portal_site_id'] ) || ! is_string( $f['control_id'] ) || ! is_string( $f['finding_id'] ) || '' === $f['finding_id'] ) {
				return false;
			}
			if ( ! isset( $expected[ $f['control_id'] ] ) || isset( $seen[ $f['control_id'] ] ) || $f['portal_site_id'] !== $sent['portal_site_id'] ) {
				return false; // Unknown, duplicated or another site's control.
			}
			$seen[ $f['control_id'] ] = true;
			if ( ! isset( $p['accepted'], $p['decision'] ) || ! is_bool( $p['accepted'] ) || ! is_string( $p['decision'] ) || 1 !== preg_match( self::CODE_PATTERN, $p['decision'] ) || ! array_key_exists( 'checkpoint', $p ) ) {
				return false;
			}
			$cp = $p['checkpoint'];
			if ( null !== $cp && ( ! is_array( $cp ) || ! isset( $cp['state'] ) || ! in_array( $cp['state'], self::CHECKPOINT_STATES, true ) ) ) {
				return false;
			}
			$rev = $r['finding_revision'];
			if ( null !== $rev && ( ! is_int( $rev ) || $rev < 1 ) ) {
				return false;
			}
			if ( ! isset( $v['verified'], $v['reason_code'] ) || ! is_bool( $v['verified'] ) || ! is_string( $v['reason_code'] ) || 1 !== preg_match( self::CODE_PATTERN, $v['reason_code'] ) ) {
				return false;
			}
			if ( $historical && ( false !== $p['accepted'] || 'ignore' !== $p['decision'] || false !== $v['verified'] ) ) {
				return false; // History only: nothing is accepted, opened or verified.
			}
		}

		return true;
	}

	/**
	 * The parts of Security Core's per-finding results the portal keeps on
	 * the run: identity, decision, checkpoint state, revision and whether it
	 * counted as verification. Never the raw answer.
	 *
	 * @param array<int,mixed> $results results[] from the response.
	 * @return array<int,array<string,mixed>>
	 */
	public static function projections( array $results, $historical = false ) {
		$out = array();
		foreach ( array_slice( $results, 0, 32 ) as $r ) {
			if ( ! is_array( $r ) ) {
				continue;
			}
			$finding    = isset( $r['finding'] ) && is_array( $r['finding'] ) ? $r['finding'] : array();
			$projection = isset( $r['projection'] ) && is_array( $r['projection'] ) ? $r['projection'] : array();
			$checkpoint = isset( $projection['checkpoint'] ) && is_array( $projection['checkpoint'] ) ? $projection['checkpoint'] : null;
			$verify     = isset( $r['verification'] ) && is_array( $r['verification'] ) ? $r['verification'] : array();
			$out[]      = array(
				'finding_id'       => isset( $finding['finding_id'] ) && is_string( $finding['finding_id'] ) ? substr( $finding['finding_id'], 0, 191 ) : '',
				'control_id'       => isset( $finding['control_id'] ) && is_string( $finding['control_id'] ) ? substr( $finding['control_id'], 0, 128 ) : '',
				'accepted'         => isset( $projection['accepted'] ) && true === $projection['accepted'],
				'decision'         => isset( $projection['decision'] ) && is_string( $projection['decision'] ) ? sanitize_key( $projection['decision'] ) : '',
				// A historical_only answer changes no checkpoint: its state is not kept.
				'state'            => ! $historical && null !== $checkpoint && isset( $checkpoint['state'] ) && is_string( $checkpoint['state'] ) ? sanitize_key( $checkpoint['state'] ) : '',
				'finding_revision' => isset( $r['finding_revision'] ) && is_int( $r['finding_revision'] ) && $r['finding_revision'] > 0 ? $r['finding_revision'] : null,
				'verified'         => isset( $verify['verified'] ) && true === $verify['verified'],
				'historical'       => (bool) $historical,
			);
		}

		return $out;
	}

	// ----- Internals --------------------------------------------------

	/**
	 * Close an attempt: retry with backoff, hold, or dead.
	 *
	 * @param array<string,mixed> $row       Row.
	 * @param string              $token     Lease.
	 * @param string              $what      retry, held or dead.
	 * @param string              $error     Last error.
	 * @param string              $class     Failure class or dead reason.
	 * @param int                 $now       Time.
	 * @param bool                $count     Count the attempt.
	 * @return void
	 */
	private static function settle( array $row, $token, $what, $error, $class, $now, $count ) {
		global $wpdb;
		$t        = RW_DB::table( 'security_outbox' );
		$attempts = (int) $row['attempts'] + ( $count ? 1 : 0 );
		$status   = 'held' === $what ? 'held' : 'pending';
		$reason   = '';
		if ( 'dead' === $what ) {
			$status = 'dead';
			$reason = $class;
		} elseif ( 'retry' === $what ) {
			$created = (int) strtotime( (string) $row['created_at'] . ' UTC' );
			if ( 'rejected' === $class ) {
				$status = 'dead';
				$reason = 'rejected';
			} elseif ( 'outage' === $class && $now - $created >= self::OUTAGE_KEEP ) {
				$status = 'dead';
				$reason = 'expired';
			} elseif ( 'outage' !== $class && $attempts >= self::MAX_ATTEMPTS ) {
				$status = 'dead';
				$reason = $class;
			}
		}
		$wait = self::BACKOFF[ max( 0, min( $attempts, count( self::BACKOFF ) ) - 1 ) ];
		$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = %s, attempts = %d, next_attempt_at = %s, lease_token = NULL, lease_until = NULL, last_error = %s, dead_reason = %s, updated_at = %s WHERE id = %d AND lease_token = %s", $status, $attempts, self::at( $now + $wait ), substr( (string) $error, 0, 191 ), $reason, self::at( $now ), (int) $row['id'], (string) $token ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
		self::run_state( (int) $row['run_id'], 'dead' === $status ? 'dead' : ( 'held' === $status ? 'held' : 'pending' ) );
		if ( 'dead' === $status ) {
			RW_Audit::log( 'security_submission_dead', array( 'managed_site_id' => (int) $row['managed_site_id'], 'message' => 'reason=' . $reason ) );
		}
	}

	/**
	 * @param int    $run_id Run.
	 * @param string $state  Submission state.
	 * @param mixed  $answer Security Core's outcome when accepted.
	 * @return void
	 */
	private static function run_state( $run_id, $state, $answer = null ) {
		global $wpdb;
		$fields = array( 'submission_state' => $state );
		if ( is_array( $answer ) && isset( $answer['results'] ) && is_array( $answer['results'] ) ) {
			$fields['submission_result'] = (string) wp_json_encode( self::projections( $answer['results'], self::HISTORICAL === ( isset( $answer['reason_code'] ) ? $answer['reason_code'] : null ) ) );
		}
		$wpdb->update( RW_DB::table( 'security_runs' ), $fields, array( 'id' => (int) $run_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
	}

	/**
	 * @param mixed $answer Answer.
	 * @return string
	 */
	private static function code( $answer ) {
		return is_array( $answer ) && isset( $answer['reason_code'] ) && is_string( $answer['reason_code'] ) ? substr( sanitize_key( $answer['reason_code'] ), 0, 64 ) : 'no_reason_code';
	}

	/**
	 * @param string $method GET or POST.
	 * @param string $path   Path.
	 * @param string $body   Body.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function request( $method, $path, $body ) {
		$url = self::url();
		$key = self::key();
		if ( '' === $url || '' === $key ) {
			return new WP_Error( 'rw_security_core_unconfigured', 'Security Core is not configured.', array( 'status' => 0 ) );
		}
		$ts    = (string) time();
		$nonce = bin2hex( random_bytes( 16 ) );
		$sig   = self::api_signature( $method, $path, $ts, $nonce, $body, $key );
		$args  = array(
			'method'      => $method,
			'timeout'     => self::TIMEOUT,
			'redirection' => 0,
			'sslverify'   => true,
			'headers'     => array(
				'Accept'            => 'application/json',
				'Content-Type'      => 'application/json',
				'X-RW-Installation' => self::installation_id(),
				'X-RW-Route'        => $path, // Bound in the signature with the method, time, nonce and body digest.
				'X-RW-Timestamp'    => $ts,
				'X-RW-Nonce'        => $nonce,
				'X-RW-Signature'    => $sig,
			),
		);
		if ( '' !== $body ) {
			$args['body'] = $body;
		}
		$response = wp_remote_request( $url . $path, $args );
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'rw_security_core_unreachable', 'Security Core could not be reached.', array( 'status' => 0 ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( $code < 200 || $code >= 300 ) {
			return new WP_Error( is_array( $data ) && ! empty( $data['code'] ) ? sanitize_key( (string) $data['code'] ) : 'rw_security_core_error', 'Security Core refused the request.', array( 'status' => $code ) );
		}

		return is_array( $data ) ? $data : array();
	}

	/**
	 * Portal-to-API request signature: binds method, route, timestamp,
	 * nonce and the exact body digest (agreed contract).
	 *
	 * @param string $method Method.
	 * @param string $path   Route.
	 * @param string $ts     Unix timestamp.
	 * @param string $nonce  Fresh nonce.
	 * @param string $body   Exact body.
	 * @param string $key    Portal-API credential.
	 * @return string
	 */
	public static function api_signature( $method, $path, $ts, $nonce, $body, $key ) {
		return hash_hmac( 'sha256', strtoupper( (string) $method ) . '|' . (string) $path . '|' . (string) $ts . '|' . (string) $nonce . '|' . hash( 'sha256', (string) $body ), (string) $key );
	}

	/**
	 * @return string
	 */
	private static function url() {
		$url = (string) get_option( self::URL_OPTION, '' );

		return 0 === strpos( $url, 'https://' ) ? untrailingslashit( $url ) : '';
	}

	/**
	 * @return string
	 */
	private static function key() {
		return defined( self::KEY_CONSTANT ) && is_string( constant( self::KEY_CONSTANT ) ) && strlen( (string) constant( self::KEY_CONSTANT ) ) >= 32 ? (string) constant( self::KEY_CONSTANT ) : '';
	}

	/**
	 * When the site's answer actually arrived (the run's received_at, #89),
	 * falling back to the given time only for runs recorded before it.
	 *
	 * @param array<string,mixed> $run Run row.
	 * @param int                 $now Fallback.
	 * @return int
	 */
	private static function received( array $run, $now ) {
		$t = isset( $run['received_at'] ) && is_string( $run['received_at'] ) && '' !== $run['received_at'] ? strtotime( $run['received_at'] . ' UTC' ) : false;

		return false === $t ? (int) $now : (int) $t;
	}

	/**
	 * RFC 3339 date-time, as Security Core sends processed_at.
	 *
	 * @param mixed $v Value.
	 * @return bool
	 */
	private static function is_time( $v ) {
		if ( ! is_string( $v ) || 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})T([01]\d|2[0-3]):[0-5]\d:[0-5]\d(\.\d{1,6})?(Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/', $v, $m ) ) {
			return false;
		}

		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}

	/**
	 * @param int $t Unix time.
	 * @return string
	 */
	private static function at( $t ) {
		return gmdate( 'Y-m-d H:i:s', (int) $t );
	}
}
