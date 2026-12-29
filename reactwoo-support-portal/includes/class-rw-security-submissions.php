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
 * The request shape (security.assessment-submission/v1) and Security
 * Core's answer are PROPOSED (design §4.1) and await the API owner. This
 * class is off unless rw_security_submissions_enabled is '1' and a
 * Security Core URL and key are configured.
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
	const INSTALLATION  = 'rw_security_installation_id';
	const CAPS          = 'rw_security_core_caps';
	const SCHEMA        = 'security.assessment-submission/v1';
	const SUBMIT_PATH   = '/v1/security/assessment-submissions';
	const CAPS_PATH     = '/v1/security/capabilities';
	const CAPS_TTL      = 21600;
	const CAPS_RECHECK  = 900;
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
		return '1' === (string) get_option( self::FLAG, '0' ) && '' !== self::url() && '' !== self::key();
	}

	/**
	 * Store a succeeded run's result for Security Core. Called by
	 * RW_Security_Assessments when a run succeeds. Idempotent per run.
	 *
	 * @param array<string,mixed> $run    Run row (id, run_uid, managed_site_id, request_id, started_at).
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
		$status   = self::accepts( $revision, $now ) ? 'pending' : 'held';
		$payload  = array(
			'schema'         => self::SCHEMA,
			'installation_id' => self::installation_id(),
			'portal_site_id' => (int) $run['managed_site_id'],
			'run_uid'        => (string) $run['run_uid'],
			'request_id'     => (string) $run['request_id'],
			'requested_at'   => gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( (string) $run['started_at'] . ' UTC' ) ),
			'received_at'    => gmdate( 'Y-m-d\TH:i:s\Z', (int) $now ),
			'collection'     => 'portal_signed_request',
			'result'         => $result,
		);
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
		$state  = is_array( $answer ) && isset( $answer['state'] ) && is_string( $answer['state'] ) ? $answer['state'] : '';
		if ( ! is_wp_error( $answer ) && 'accepted' === $state ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE id = %d AND lease_token = %s", (int) $row['id'], $token ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
			self::run_state( (int) $row['run_id'], 'accepted' );
			return true;
		}
		if ( ! is_wp_error( $answer ) && 'held' === $state ) {
			delete_option( self::CAPS );
			self::settle( $row, $token, 'held', 'Security Core held it: ' . self::code( $answer ), '', $now, false );
			return false;
		}
		if ( ! is_wp_error( $answer ) && 'rejected' === $state ) {
			self::settle( $row, $token, 'dead', 'Security Core rejected it: ' . self::code( $answer ), 'rejected', $now, false );
			RW_Audit::log( 'security_submission_rejected', array( 'managed_site_id' => (int) $row['managed_site_id'], 'message' => self::code( $answer ) ) );
			return false;
		}
		$code   = 0;
		$reason = 'Not acknowledged by Security Core.';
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
	 * Accepted revisions from Security Core, cached. A Security Core that
	 * does not answer accepts nothing yet: everything is held.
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
			if ( is_array( $answer ) && isset( $answer['schema'], $answer['source_revisions'] ) && 'security.core-capabilities/v1' === $answer['schema'] && is_array( $answer['source_revisions'] ) ) {
				$caps = array(
					'revisions'  => array_values( array_filter( $answer['source_revisions'], 'is_string' ) ),
					'checked_at' => (int) $now,
				);
			} elseif ( null === $caps ) {
				// Unknown: assume nothing is accepted; ask again in CAPS_RECHECK.
				$caps = array( 'revisions' => array(), 'checked_at' => (int) $now - self::CAPS_TTL + self::CAPS_RECHECK );
			} else {
				$caps['checked_at'] = (int) $now - self::CAPS_TTL + self::CAPS_RECHECK;
			}
			update_option( self::CAPS, $caps, false );
		}

		return in_array( (string) $revision, $caps['revisions'], true );
	}

	/**
	 * @param string $path Path.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function get( $path ) {
		return self::request( 'GET', $path, '' );
	}

	/**
	 * Make held rows pending once their revision is accepted.
	 *
	 * @param int $now Time.
	 * @return int Released.
	 */
	public static function release_held( $now ) {
		global $wpdb;
		$t    = RW_DB::table( 'security_outbox' );
		$revs = $wpdb->get_col( "SELECT DISTINCT source_revision FROM {$t} WHERE status = 'held'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table, no input.
		$n    = 0;
		foreach ( (array) $revs as $rev ) {
			if ( self::accepts( (string) $rev, $now ) ) {
				$n += (int) $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = 'pending', next_attempt_at = %s, last_error = '', updated_at = %s WHERE status = 'held' AND source_revision = %s", self::at( $now ), self::at( $now ), (string) $rev ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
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
	 * This portal installation's id in submissions. Generated once.
	 * Its final form awaits the API owner (design §4.1 question 2).
	 *
	 * @return string
	 */
	public static function installation_id() {
		$id = (string) get_option( self::INSTALLATION, '' );
		if ( 1 !== preg_match( '/^[a-f0-9]{32}$/', $id ) ) {
			$id = bin2hex( random_bytes( 16 ) );
			update_option( self::INSTALLATION, $id, false );
		}

		return $id;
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
	 * @return void
	 */
	private static function run_state( $run_id, $state ) {
		global $wpdb;
		$wpdb->update( RW_DB::table( 'security_runs' ), array( 'submission_state' => $state ), array( 'id' => (int) $run_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
	}

	/**
	 * @param mixed $answer Answer.
	 * @return string
	 */
	private static function code( $answer ) {
		return is_array( $answer ) && isset( $answer['code'] ) && is_string( $answer['code'] ) ? substr( sanitize_key( $answer['code'] ), 0, 64 ) : 'no_code';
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
		$sig   = hash_hmac( 'sha256', $method . '|' . $path . '|' . $ts . '|' . $nonce . '|' . hash( 'sha256', $body ), $key );
		$args  = array(
			'method'      => $method,
			'timeout'     => self::TIMEOUT,
			'redirection' => 0,
			'sslverify'   => true,
			'headers'     => array(
				'Accept'            => 'application/json',
				'Content-Type'      => 'application/json',
				'X-RW-Installation' => self::installation_id(),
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
	 * @param int $t Unix time.
	 * @return string
	 */
	private static function at( $t ) {
		return gmdate( 'Y-m-d H:i:s', (int) $t );
	}
}
