<?php
/**
 * Native security assessment orchestration (portal). Design: react-cloud
 * docs/connect/security-assessment/ORCHESTRATION.md §3.
 *
 * Per-site opt-in and cadence (rw_security_sites), scan history with
 * claim-and-lease runs (rw_security_runs), scheduling, customer and
 * operator runs, the signed connector call (MainWP #73 route), retries by
 * failure class and strict result validation (RW_Security_Assessment_Policy).
 *
 * Off unless rw_security_assessments_enabled is '1'. Validated results go
 * to Security Core through RW_Security_Submissions only when that is also
 * turned on and configured; otherwise submission_state stays 'none'.
 *
 * @package ReactWoo_Support_Portal
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-rw-security-assessment-policy.php';
require_once __DIR__ . '/class-rw-security-submissions.php';

final class RW_Security_Assessments {
	const FLAG          = 'rw_security_assessments_enabled';
	const HOOK          = 'rw_security_assessments_tick';
	const SCHEDULE      = 'rw_security_quarter_hour';
	const SCHEDULE_MAX  = 20;   // Sites queued per tick.
	const RUN_MAX       = 5;    // Runs executed per tick.
	const LEASE_FOR     = 300;
	const TIMEOUT       = 20;
	const MAX_ATTEMPTS  = 3;
	const BACKOFF       = array( 300, 1800, 7200 );
	const PAUSE_AFTER   = 3;    // Failed scheduled runs in a row before a site is paused.
	const PAUSE_FOR     = 86400;
	const KEEP          = 34128000; // 13 months.

	/**
	 * @return void
	 */
	public static function register() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- 15 minutes is intended.
		add_action( self::HOOK, array( __CLASS__, 'run_tick' ) );
		if ( self::enabled() ) {
			if ( ! wp_next_scheduled( self::HOOK ) ) {
				wp_schedule_event( time() + 300, self::SCHEDULE, self::HOOK );
			}
		} elseif ( wp_next_scheduled( self::HOOK ) ) {
			// Feature turned off (QA L3): stop waking up every 15 minutes.
			self::unschedule();
		}
	}

	/**
	 * Remove the tick (feature off, or the plugin deactivated).
	 *
	 * @return void
	 */
	public static function unschedule() {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * @param array<string,array<string,mixed>> $s Schedules.
	 * @return array<string,array<string,mixed>>
	 */
	public static function schedules( $s ) {
		$s[ self::SCHEDULE ] = array(
			'interval' => 900,
			'display'  => 'Every 15 minutes (ReactWoo security checks)',
		);

		return $s;
	}

	/**
	 * @return bool
	 */
	public static function enabled() {
		return '1' === (string) get_option( self::FLAG, '0' );
	}

	/**
	 * Cron callback.
	 *
	 * @return void
	 */
	public static function run_tick() {
		self::tick();
	}

	/**
	 * Queue due sites, then run what is claimable. Safe to call often.
	 *
	 * @param int $now Time.
	 * @return array{queued:int,ran:int}
	 */
	public static function tick( $now = 0 ) {
		$out = array( 'queued' => 0, 'ran' => 0 );
		if ( ! self::enabled() ) {
			return $out;
		}
		$now           = $now > 0 ? (int) $now : time();
		$out['queued'] = self::queue_due( $now );
		self::recover_expired( $now );
		foreach ( self::claim( self::RUN_MAX, $now ) as $run ) {
			self::execute( $run, $now );
			++$out['ran'];
		}
		RW_Security_Submissions::flush( $now );
		self::prune( $now );

		return $out;
	}

	// ----- Site settings --------------------------------------------------

	/**
	 * @param int $site_id Managed site.
	 * @return array<string,mixed>
	 */
	public static function settings( $site_id ) {
		global $wpdb;
		$t   = RW_DB::table( 'security_sites' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE managed_site_id = %d", (int) $site_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.

		return is_array( $row ) ? $row : array(
			'managed_site_id'      => (int) $site_id,
			'enabled'              => 0,
			'cadence'              => 'off',
			'connector_state'      => 'unknown',
			'next_due_at'          => null,
			'consecutive_failures' => 0,
			'paused_reason'        => '',
		);
	}

	/**
	 * Opt a site in or out and set its cadence, within the plan's cap.
	 *
	 * @param int                 $site_id Managed site.
	 * @param bool                $enabled Opted in.
	 * @param string              $cadence Requested cadence.
	 * @param array<string,mixed> $actor   user_id, operator, agency_client.
	 * @param int                 $now     Time.
	 * @return array<string,mixed>|WP_Error Saved settings.
	 */
	public static function configure( $site_id, $enabled, $cadence, array $actor, $now = 0 ) {
		$now  = $now > 0 ? (int) $now : time();
		$site = self::site( $site_id );
		if ( null === $site ) {
			return new WP_Error( 'rw_security_site', 'Site not found.', array( 'status' => 404 ) );
		}
		if ( ! RW_Security_Assessment_Policy::can( 'configure', $actor, (array) $site ) ) {
			return new WP_Error( 'rw_security_forbidden', 'You cannot change security checks for this website.', array( 'status' => 403 ) );
		}
		if ( $enabled && ! isset( RW_Security_Assessment_Policy::CADENCES[ (string) $cadence ] ) ) {
			// QA L2: never save "on" with a cadence nobody chose.
			return new WP_Error( 'rw_security_cadence', 'Choose how often to run security checks.', array( 'status' => 400 ) );
		}
		$ent       = self::entitlement( $site );
		$plan      = is_array( $ent ) && isset( $ent['maintenance_plan'] ) ? (string) $ent['maintenance_plan'] : 'none';
		$effective = $enabled ? RW_Security_Assessment_Policy::effective_cadence( $cadence, $plan ) : 'off';
		$current   = self::settings( $site_id );
		$was_on    = ! empty( $current['enabled'] );
		$due       = 'off' === $effective ? null : ( $was_on && ! empty( $current['next_due_at'] ) ? (string) $current['next_due_at'] : self::at( $now ) );
		$row       = array(
			'managed_site_id' => (int) $site_id,
			'enabled'         => $enabled ? 1 : 0,
			'cadence'         => $effective,
			'next_due_at'     => $due,
			'updated_at'      => self::at( $now ),
		);
		if ( $enabled && ! $was_on ) {
			$row['consent_user_id'] = isset( $actor['user_id'] ) ? (int) $actor['user_id'] : 0;
			$row['consent_at']      = self::at( $now );
			$row['paused_reason']   = '';
		}
		self::upsert_settings( $row, $now );
		RW_Audit::log(
			$enabled ? 'security_checks_configured' : 'security_checks_turned_off',
			array(
				'managed_site_id' => (int) $site_id,
				'user_id'         => isset( $actor['user_id'] ) ? (int) $actor['user_id'] : 0,
				'message'         => 'cadence=' . $effective . ( $effective !== $cadence && $enabled ? ' (requested ' . sanitize_key( (string) $cadence ) . ', plan ' . $plan . ')' : '' ),
			)
		);

		return self::settings( $site_id );
	}

	// ----- Runs -----------------------------------------------------------

	/**
	 * Queue a scheduled run for each due, runnable site. The unique slot
	 * key (site, kind, day) means a second tick cannot queue it twice.
	 *
	 * @param int $now Time.
	 * @return int Queued.
	 */
	public static function queue_due( $now ) {
		global $wpdb;
		$t    = RW_DB::table( 'security_sites' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE enabled = 1 AND cadence <> 'off' AND next_due_at IS NOT NULL AND next_due_at <= %s ORDER BY next_due_at ASC LIMIT %d", self::at( $now ), self::SCHEDULE_MAX ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
		$n    = 0;
		foreach ( (array) $rows as $s ) {
			$site = self::site( (int) $s['managed_site_id'] );
			$ent  = null === $site ? null : self::entitlement( $site );
			$ok   = null !== $site && is_array( $ent ) ? RW_Security_Assessment_Policy::runnable( $ent, $s, 'schedule' ) : array( 'ok' => false, 'reasons' => array( 'site_missing' ) );
			if ( ! $ok['ok'] ) {
				// Not runnable now: look again in a day; the reasons are shown to the customer.
				self::upsert_settings(
					array(
						'managed_site_id' => (int) $s['managed_site_id'],
						'next_due_at'     => self::at( $now + self::PAUSE_FOR ),
						'paused_reason'   => substr( implode( ',', $ok['reasons'] ), 0, 190 ),
						'updated_at'      => self::at( $now ),
					),
					$now
				);
				continue;
			}
			if ( self::insert_run( $site, 'schedule', gmdate( 'Y-m-d', $now ), $now ) ) {
				++$n;
			}
		}

		return $n;
	}

	/**
	 * A check started by the customer or an operator.
	 *
	 * @param int                 $site_id Managed site.
	 * @param array<string,mixed> $actor   user_id, operator, agency_client.
	 * @param int                 $now     Time.
	 * @return int|WP_Error Run id.
	 */
	public static function request_run( $site_id, array $actor, $now = 0 ) {
		$now  = $now > 0 ? (int) $now : time();
		$site = self::site( $site_id );
		if ( null === $site ) {
			return new WP_Error( 'rw_security_site', 'Site not found.', array( 'status' => 404 ) );
		}
		if ( ! RW_Security_Assessment_Policy::can( 'run', $actor, (array) $site ) ) {
			return new WP_Error( 'rw_security_forbidden', 'You cannot run security checks for this website.', array( 'status' => 403 ) );
		}
		$trigger = ! empty( $actor['operator'] ) ? 'operator' : 'customer';
		$ent     = self::entitlement( $site );
		$ok      = is_array( $ent ) ? RW_Security_Assessment_Policy::runnable( $ent, self::settings( $site_id ), $trigger ) : array( 'ok' => false, 'reasons' => array( 'entitlement_unavailable' ) );
		if ( ! $ok['ok'] ) {
			return new WP_Error( 'rw_security_not_runnable', 'Security checks cannot run for this website right now.', array( 'status' => 409, 'reasons' => $ok['reasons'] ) );
		}
		if ( 'customer' === $trigger && ! RW_Security_Assessment_Policy::customer_run_allowed( self::recent_starts( $site_id, 'customer', $now ), $now ) ) {
			return new WP_Error( 'rw_security_rate_limited', 'A check was run recently. Please try again later.', array( 'status' => 429 ) );
		}
		$id = self::insert_run( $site, $trigger, $trigger . '-' . bin2hex( random_bytes( 6 ) ), $now );
		if ( ! $id ) {
			return new WP_Error( 'rw_security_queue', 'The check could not be queued.', array( 'status' => 500 ) );
		}
		RW_Audit::log(
			'security_check_requested',
			array(
				'managed_site_id' => (int) $site_id,
				'user_id'         => isset( $actor['user_id'] ) ? (int) $actor['user_id'] : 0,
				'message'         => 'trigger=' . $trigger,
			)
		);

		return $id;
	}

	/**
	 * Claim runs that are due, one conditional UPDATE each, so two ticks
	 * never execute the same run.
	 *
	 * @param int $limit Max.
	 * @param int $now   Time.
	 * @return array<int,array<string,mixed>>
	 */
	public static function claim( $limit, $now ) {
		// The attempt is counted here, in the same UPDATE that takes the lease,
		// so a worker that dies after claiming still used up an attempt (QA M1).
		global $wpdb;
		$t    = RW_DB::table( 'security_runs' );
		$at   = self::at( $now );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id FROM {$t} WHERE status = 'queued' AND next_attempt_at <= %s AND ( lease_until IS NULL OR lease_until < %s ) ORDER BY id ASC LIMIT %d", $at, $at, (int) $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$token = bin2hex( random_bytes( 16 ) );
			$won   = $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = 'running', attempt = attempt + 1, lease_token = %s, lease_until = %s, updated_at = %s WHERE id = %d AND status = 'queued' AND ( lease_until IS NULL OR lease_until < %s )", $token, self::at( $now + self::LEASE_FOR ), $at, (int) $r['id'], $at ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
			if ( 1 === (int) $won ) {
				$run = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", (int) $r['id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
				if ( is_array( $run ) ) {
					$out[] = $run;
				}
			}
		}

		return $out;
	}

	/**
	 * Take back runs whose worker died (QA M1). A run left 'running' after
	 * its lease expired is retried with the usual back-off if it has
	 * attempts left, or failed as lease_expired, which also updates the
	 * site's schedule. Its attempt was counted when it was claimed. The
	 * run is re-leased first, so two ticks cannot recover it twice, and a
	 * late answer from the dead worker cannot write to it (its lease token
	 * no longer matches).
	 *
	 * @param int $now Time.
	 * @return int Runs recovered.
	 */
	public static function recover_expired( $now ) {
		global $wpdb;
		$t    = RW_DB::table( 'security_runs' );
		$at   = self::at( $now );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id FROM {$t} WHERE status = 'running' AND lease_until IS NOT NULL AND lease_until < %s ORDER BY id ASC LIMIT %d", $at, self::RUN_MAX * 4 ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
		$done = 0;
		foreach ( (array) $rows as $r ) {
			$token = bin2hex( random_bytes( 16 ) );
			$won   = $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET lease_token = %s, lease_until = %s, updated_at = %s WHERE id = %d AND status = 'running' AND lease_until IS NOT NULL AND lease_until < %s", $token, self::at( $now + self::LEASE_FOR ), $at, (int) $r['id'], $at ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
			if ( 1 !== (int) $won ) {
				continue;
			}
			$run = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", (int) $r['id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
			if ( ! is_array( $run ) ) {
				continue;
			}
			$run['attempt'] = max( 1, (int) $run['attempt'] );
			if ( $run['attempt'] < self::MAX_ATTEMPTS ) {
				self::retry( $run, 'lease_expired', $now );
			} else {
				self::finish( $run, 'failed', 'lease_expired', $now );
			}
			RW_Audit::log( 'security_check_lease_expired', array( 'managed_site_id' => (int) $run['managed_site_id'], 'message' => 'attempt=' . (int) $run['attempt'] ) );
			++$done;
		}

		return $done;
	}

	/**
	 * Execute one claimed run: re-check ownership and entitlement, sign a
	 * fresh single-use request id, call the connector, classify the outcome.
	 *
	 * @param array<string,mixed> $run Claimed run.
	 * @param int                 $now Time.
	 * @return string Final or interim status.
	 */
	public static function execute( array $run, $now ) {
		$site = self::site( (int) $run['managed_site_id'] );
		if ( null === $site || (int) $site->user_id !== (int) $run['user_id'] || (int) $site->subscription_id !== (int) $run['subscription_id'] ) {
			return self::finish( $run, 'cancelled', 'ownership_changed', $now );
		}
		$ent = self::entitlement( $site );
		$ok  = is_array( $ent ) ? RW_Security_Assessment_Policy::runnable( $ent, self::settings( (int) $site->id ), (string) $run['run_trigger'] ) : array( 'ok' => false, 'reasons' => array( 'entitlement_unavailable' ) );
		if ( ! $ok['ok'] ) {
			return self::finish( $run, 'blocked', substr( 'not_runnable:' . implode( ',', $ok['reasons'] ), 0, 64 ), $now );
		}
		$secret = class_exists( 'RW_Tokens' ) ? (string) RW_Tokens::get_site_secret( (int) $site->id ) : '';
		if ( '' === $secret ) {
			return self::finish( $run, 'blocked', 'no_connection_key', $now );
		}
		$request_id = bin2hex( random_bytes( 16 ) );
		$requested  = (int) apply_filters( 'rw_security_assessment_now', max( (int) $now, time() ) );
		$held = self::update_run(
			$run,
			array(
				'request_id' => $request_id,
				'started_at' => self::at( $requested ),
			)
		);
		if ( 0 === $held ) {
			// The lease was taken back (QA N1): another worker owns this run now.
			return 'lease_lost';
		}
		$send     = apply_filters( 'rw_security_assessment_transport', array( __CLASS__, 'transport' ) );
		$result   = call_user_func( $send, (string) $site->site_url, RW_Security_Assessment_Policy::request_body( (int) $site->id, $request_id ), (int) $site->id, $secret );
		$received = (int) apply_filters( 'rw_security_assessment_now', max( (int) $now, time() ) );
		// Persist the actual collection times. Runs that reach the site finish
		// at the time the answer arrived (finished_at, and the received time
		// handed on for submission), never the earlier tick time, so they never
		// predate requested_at and include collection latency (ChatGPT 26 Dec).
		// Scheduling (retry back-off, next due) stays on the tick clock.
		self::update_run( $run, array( 'received_at' => self::at( $received ) ) );

		if ( is_wp_error( $result ) ) {
			$class = RW_Security_Assessment_Policy::classify( $result );
			if ( 'transient' === $class && (int) $run['attempt'] < self::MAX_ATTEMPTS ) {
				return self::retry( $run, 'transient:' . sanitize_key( $result->get_error_code() ), $now );
			}
			if ( 'not_enabled' === $class ) {
				self::upsert_settings( array( 'managed_site_id' => (int) $site->id, 'connector_state' => 'not_enabled', 'updated_at' => self::at( $now ) ), $now );
				return self::finish( $run, 'blocked', 'connector_not_enabled', $now, null, $received );
			}
			if ( 'scope' === $class ) {
				self::upsert_settings( array( 'managed_site_id' => (int) $site->id, 'connector_state' => 'blocked', 'paused_reason' => 'connector_scope', 'updated_at' => self::at( $now ) ), $now );
				RW_Audit::log( 'security_check_blocked', array( 'managed_site_id' => (int) $site->id, 'message' => 'scope: ' . sanitize_key( $result->get_error_code() ) ) );
				return self::finish( $run, 'blocked', 'scope:' . sanitize_key( $result->get_error_code() ), $now, null, $received );
			}
			return self::finish( $run, 'failed', $class . ':' . sanitize_key( $result->get_error_code() ), $now, null, $received );
		}

		// Agreed with the API owner: verify the signature over the exact bytes
		// received, before parsing anything.
		$body   = is_array( $result ) && isset( $result['body'] ) && is_string( $result['body'] ) ? $result['body'] : '';
		$status = is_array( $result ) && isset( $result['status'] ) ? (int) $result['status'] : 0;
		$sig    = RW_Security_Assessment_Policy::verify_response_signature( is_array( $result ) && array_key_exists( 'signature', $result ) ? $result['signature'] : null, $secret, $request_id, $status, $body );
		if ( '' !== $sig ) {
			RW_Audit::log( 'security_check_invalid_response', array( 'managed_site_id' => (int) $site->id, 'message' => 'reason=' . $sig ) );
			return self::finish( $run, 'failed', 'invalid_response:' . $sig, $now, null, $received );
		}
		$data = json_decode( $body, true, 8 );
		$v    = RW_Security_Assessment_Policy::validate_result( $data, $request_id, $requested, $received );
		if ( ! $v['ok'] ) {
			RW_Audit::log( 'security_check_invalid_response', array( 'managed_site_id' => (int) $site->id, 'message' => 'reason=' . $v['reason'] ) );
			return self::finish( $run, 'failed', 'invalid_response:' . $v['reason'], $now, null, $received );
		}
		self::update_run( $run, array( 'response_sha256' => hash( 'sha256', $body ) ) );

		return self::finish( $run, 'succeeded', '', $now, $v['result'], $received );
	}

	/**
	 * Default transport: the signed connector call over each REST root the
	 * site may use. Returns the raw answer, not parsed, so the response
	 * signature can be checked over the exact bytes:
	 * array{status:int, body:string, signature:string|array|null}.
	 * Request signing is the existing connector scheme, unchanged.
	 *
	 * @param string $site_url Site.
	 * @param string $body     Canonical request body.
	 * @param int    $site_id  Portal site id.
	 * @param string $secret   Connection key.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function transport( $site_url, $body, $site_id, $secret ) {
		$last  = new WP_Error( 'rw_connector_unreachable', 'The website could not be reached.', array( 'status' => 502 ) );
		$route = RW_Security_Assessment_Policy::ROUTE;
		foreach ( RW_WordPress_Client::connector_rest_roots( $site_url ) as $root ) {
			$url = RW_WordPress_Client::api_url( $root, ltrim( $route, '/' ) );
			if ( is_wp_error( $url ) ) {
				$last = $url;
				continue;
			}
			$ts       = (string) time();
			$nonce    = bin2hex( random_bytes( 16 ) );
			$sig      = hash_hmac( 'sha256', 'POST|' . $route . '|' . $ts . '|' . $nonce . '|' . hash( 'sha256', $body ), (string) $secret );
			$response = wp_remote_request(
				$url,
				array(
					'method'      => 'POST',
					'timeout'     => self::TIMEOUT,
					'redirection' => 0,
					'sslverify'   => true,
					'headers'     => array(
						'Accept'         => 'application/json',
						'Content-Type'   => 'application/json',
						'X-RW-Site-ID'   => (string) (int) $site_id,
						'X-RW-Timestamp' => $ts,
						'X-RW-Nonce'     => $nonce,
						'X-RW-Signature' => $sig,
					),
					'body'        => $body,
				)
			);
			if ( is_wp_error( $response ) ) {
				$last = new WP_Error( 'rw_wp_request_failed', 'The website could not be reached.', array( 'status' => 502 ) );
				continue;
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			$raw  = (string) wp_remote_retrieve_body( $response );
			if ( $code >= 300 && $code < 400 ) {
				return new WP_Error( 'rw_wp_redirect_blocked', 'The website redirected an authenticated request.', array( 'status' => 502 ) );
			}
			if ( $code < 200 || $code >= 300 ) {
				$data = json_decode( $raw, true );
				$err  = is_array( $data ) && ! empty( $data['code'] ) ? sanitize_key( (string) $data['code'] ) : 'rw_connector_rejected';
				if ( 404 === $code ) {
					$last = new WP_Error( $err, 'Not found.', array( 'status' => 404 ) );
					if ( 'rest_no_route' === $err ) {
						// N73-1: WordPress itself answered that the route is not
						// registered (the check is off on the site). Another REST
						// address reaches the same WordPress, and on plain-permalink
						// sites /wp-json/ falls through to the home page (HTTP 200),
						// so stop here: blocked connector_not_enabled.
						return $last;
					}
					continue;
				}
				return new WP_Error( $err, 'The website refused the check.', array( 'status' => $code ) );
			}
			$headers = wp_remote_retrieve_headers( $response );
			$value   = null;
			if ( is_object( $headers ) && method_exists( $headers, 'offsetGet' ) ) {
				$value = $headers->offsetGet( RW_Security_Assessment_Policy::SIGNATURE_HEADER );
			} elseif ( is_array( $headers ) ) {
				foreach ( $headers as $name => $v ) {
					if ( RW_Security_Assessment_Policy::SIGNATURE_HEADER === strtolower( (string) $name ) ) {
						$value = $v;
					}
				}
			}

			return array(
				'status'    => $code,
				'body'      => $raw,
				'signature' => $value,
			);
		}

		return $last;
	}

	/**
	 * Recent runs for a site, newest first, for the customer panel and the
	 * operator screen. Evidence (checks) only when $evidence.
	 *
	 * @param int  $site_id  Managed site.
	 * @param int  $limit    Max.
	 * @param bool $evidence Include checks.
	 * @return array<int,array<string,mixed>>
	 */
	public static function history( $site_id, $limit = 10, $evidence = false ) {
		global $wpdb;
		$t    = RW_DB::table( 'security_runs' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT run_uid, kind, run_trigger, status, attempt, error_code, created_at, started_at, finished_at, observed_at, result FROM {$t} WHERE managed_site_id = %d ORDER BY id DESC LIMIT %d", (int) $site_id, max( 1, (int) $limit ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$result = json_decode( (string) $r['result'], true );
			$item   = array(
				'run'         => (string) $r['run_uid'],
				'trigger'     => (string) $r['run_trigger'],
				'status'      => (string) $r['status'],
				'created_at'  => (string) $r['created_at'],
				'finished_at' => null === $r['finished_at'] ? null : (string) $r['finished_at'],
				'observed_at' => null === $r['observed_at'] ? null : (string) $r['observed_at'],
				'summary'     => self::summary( is_array( $result ) ? $result : null ),
			);
			if ( $evidence ) {
				$item['error_code'] = (string) $r['error_code'];
				$item['checks']     = is_array( $result ) && isset( $result['checks'] ) ? $result['checks'] : array();
				$item['scope']      = is_array( $result ) && isset( $result['scope'] ) ? (string) $result['scope'] : '';
			}
			$out[] = $item;
		}

		return $out;
	}

	/**
	 * What the customer panel needs to decide what to offer: the plan, why
	 * scheduled checks cannot run, and whether "Run check now" is allowed.
	 *
	 * @param int $site_id Managed site.
	 * @param int $now     Time.
	 * @return array{plan:string,schedule:array<string,mixed>,customer:array<string,mixed>,rate_ok:bool}
	 */
	public static function panel_inputs( $site_id, $now = 0 ) {
		$now      = $now > 0 ? (int) $now : time();
		$site     = self::site( $site_id );
		$ent      = null === $site ? null : self::entitlement( $site );
		$settings = self::settings( $site_id );
		$missing  = array( 'ok' => false, 'reasons' => array( null === $site ? 'site_missing' : 'entitlement_unavailable' ) );

		return array(
			'plan'     => is_array( $ent ) && isset( $ent['maintenance_plan'] ) ? (string) $ent['maintenance_plan'] : 'none',
			'schedule' => is_array( $ent ) ? RW_Security_Assessment_Policy::runnable( $ent, $settings, 'schedule' ) : $missing,
			'customer' => is_array( $ent ) ? RW_Security_Assessment_Policy::runnable( $ent, $settings, 'customer' ) : $missing,
			'rate_ok'  => RW_Security_Assessment_Policy::customer_run_allowed( self::recent_starts( $site_id, 'customer', $now ), $now ),
		);
	}

	/**
	 * Counts by state: pass, fail, not_assessed (unknown or manual).
	 *
	 * @param array<string,mixed>|null $result Validated result.
	 * @return array{pass:int,fail:int,not_assessed:int}|null
	 */
	public static function summary( $result ) {
		if ( ! is_array( $result ) || ! isset( $result['checks'] ) ) {
			return null;
		}
		$out = array( 'pass' => 0, 'fail' => 0, 'not_assessed' => 0 );
		foreach ( (array) $result['checks'] as $c ) {
			$state = isset( $c['state'] ) ? (string) $c['state'] : '';
			if ( 'pass' === $state || 'fail' === $state ) {
				++$out[ $state ];
			} else {
				++$out['not_assessed'];
			}
		}

		return $out;
	}

	// ----- Internals ------------------------------------------------------

	/**
	 * @param object $site    Managed site.
	 * @param string $trigger Trigger.
	 * @param string $slot    Slot (day for scheduled runs).
	 * @param int    $now     Time.
	 * @return int Run id, 0 if it already existed or failed.
	 */
	private static function insert_run( $site, $trigger, $slot, $now ) {
		global $wpdb;
		$t = RW_DB::table( 'security_runs' );
		if ( method_exists( $wpdb, 'suppress_errors' ) ) {
			$quiet = $wpdb->suppress_errors( true );
		}
		$ok = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
			$t,
			array(
				'run_uid'          => bin2hex( random_bytes( 16 ) ),
				'managed_site_id'  => (int) $site->id,
				'user_id'          => (int) $site->user_id,
				'subscription_id'  => (int) $site->subscription_id,
				'kind'             => RW_Security_Assessment_Policy::KIND,
				'run_trigger'      => (string) $trigger,
				'slot'             => substr( (string) $slot, 0, 40 ),
				'status'           => 'queued',
				'attempt'          => 0,
				'next_attempt_at'  => self::at( $now ),
				'error_code'       => '',
				'submission_state' => 'none',
				'created_at'       => self::at( $now ),
				'updated_at'       => self::at( $now ),
			)
		);
		if ( isset( $quiet ) ) {
			$wpdb->suppress_errors( $quiet );
		}

		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * @param array<string,mixed> $run    Run.
	 * @param string              $reason Why.
	 * @param int                 $now    Time.
	 * @return string
	 */
	private static function retry( array $run, $reason, $now ) {
		$wait = self::BACKOFF[ min( (int) $run['attempt'], count( self::BACKOFF ) ) - 1 ];
		$held = self::update_run(
			$run,
			array(
				'status'          => 'queued',
				'next_attempt_at' => self::at( $now + $wait ),
				'lease_token'     => null,
				'lease_until'     => null,
				'error_code'      => substr( (string) $reason, 0, 64 ),
			)
		);

		return 0 === $held ? 'lease_lost' : 'queued';
	}

	/**
	 * Close a run and update the site's schedule.
	 *
	 * @param array<string,mixed>      $run    Run.
	 * @param string                   $status succeeded, failed, blocked, cancelled.
	 * @param string                   $reason Error code.
	 * @param int                      $now    Time.
	 * @param array<string,mixed>|null $result   Validated result.
	 * @param int|null                 $received When the site's answer arrived (runs that reached the site).
	 * @return string
	 */
	private static function finish( array $run, $status, $reason, $now, $result = null, $received = null ) {
		$done   = null === $received ? (int) $now : (int) $received;
		$fields = array(
			'status'      => $status,
			'finished_at' => self::at( $done ),
			'lease_token' => null,
			'lease_until' => null,
			'error_code'  => substr( (string) $reason, 0, 64 ),
		);
		if ( null !== $result ) {
			$fields['result']      = (string) wp_json_encode( $result );
			$fields['observed_at'] = gmdate( 'Y-m-d H:i:s', (int) strtotime( (string) $result['observed_at'] ) );
		}
		if ( 0 === self::update_run( $run, $fields ) ) {
			// QA N1: this caller no longer holds the lease (the run was
			// recovered and belongs to another attempt). Its outcome must not
			// move the site's schedule, failures or pause.
			return 'lease_lost';
		}
		$sid = (int) $run['managed_site_id'];
		$s   = self::settings( $sid );
		$set = array(
			'managed_site_id' => $sid,
			'last_run_id'     => (int) $run['id'],
			'updated_at'      => self::at( $now ),
		);
		if ( 'succeeded' === $status ) {
			$set['last_success_at']      = self::at( $done );
			$set['consecutive_failures'] = 0;
			$set['connector_state']      = 'available';
			$set['paused_reason']        = '';
			if ( 'schedule' === $run['run_trigger'] && ! empty( $s['enabled'] ) ) {
				$due                = RW_Security_Assessment_Policy::next_due( $sid, $now, (string) $s['cadence'] );
				$set['next_due_at'] = null === $due ? null : self::at( $due );
			}
		} elseif ( 'schedule' === $run['run_trigger'] && in_array( $status, array( 'failed', 'blocked' ), true ) ) {
			$fails                       = (int) $s['consecutive_failures'] + 1;
			$set['consecutive_failures'] = $fails;
			$set['next_due_at']          = self::at( $now + self::PAUSE_FOR );
			if ( $fails >= self::PAUSE_AFTER ) {
				$set['paused_reason'] = 'failing';
			}
		}
		self::upsert_settings( $set, $now );
		if ( 'succeeded' === $status && null !== $result ) {
			global $wpdb;
			$t     = RW_DB::table( 'security_runs' );
			$fresh = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", (int) $run['id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
			if ( is_array( $fresh ) ) {
				RW_Security_Submissions::enqueue( $fresh, $result, $now );
			}
		}

		return $status;
	}

	/**
	 * Update a run only while this caller still holds its lease.
	 *
	 * @param array<string,mixed> $run    Run (id, lease_token).
	 * @param array<string,mixed> $fields Columns.
	 * @return int Rows changed; 0 when the lease is no longer this caller's.
	 */
	private static function update_run( array $run, array $fields ) {
		global $wpdb;
		$fields['updated_at'] = self::at( time() );
		$where                = array( 'id' => (int) $run['id'] );
		if ( isset( $run['lease_token'] ) && null !== $run['lease_token'] ) {
			$where['lease_token'] = (string) $run['lease_token'];
		}
		$n = $wpdb->update( RW_DB::table( 'security_runs' ), $fields, $where ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.

		return false === $n ? 0 : (int) $n;
	}

	/**
	 * @param array<string,mixed> $row Columns (managed_site_id required).
	 * @param int                 $now Time.
	 * @return void
	 */
	private static function upsert_settings( array $row, $now ) {
		global $wpdb;
		$t      = RW_DB::table( 'security_sites' );
		$current = $wpdb->get_row( $wpdb->prepare( "SELECT managed_site_id, enabled, connector_state FROM {$t} WHERE managed_site_id = %d", (int) $row['managed_site_id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
		// Opt-in and connector state are security authority (dormant fence):
		// a change runs inside an authority transition. Telemetry does not.
		$authority = false;
		if ( class_exists( 'RW_Site_Authority' ) ) {
			foreach ( RW_Site_Authority::SECURITY_COLUMNS as $col ) {
				$was       = is_array( $current ) ? (string) $current[ $col ] : ( 'enabled' === $col ? '0' : 'unknown' );
				$authority = $authority || ( array_key_exists( $col, $row ) && (string) $row[ $col ] !== $was );
			}
		}
		// Fenced writers (dormant, off by default): authority changes go
		// through the shared deny-first protocol, or are refused.
		if ( $authority && RW_Site_Authority::fenced_writers() ) {
			$data = $row;
			unset( $data['managed_site_id'] );
			if ( ! is_array( $current ) ) {
				$data += array( 'created_at' => self::at( $now ) );
			}
			if ( class_exists( 'RW_Authority_Publisher' ) ) {
				RW_Authority_Publisher::set_security( (int) $row['managed_site_id'], $data );
			}
			return;
		}
		$token = $authority ? RW_Site_Authority::begin( (int) $row['managed_site_id'] ) : '';
		if ( false === $token ) {
			return; // Could not fence: leave the settings unchanged.
		}
		self::write_settings( $row, is_array( $current ), $now );
		if ( $authority ) {
			RW_Site_Authority::end( (int) $row['managed_site_id'], $token );
		}
	}

	/**
	 * @param array<string,mixed> $row    Columns.
	 * @param bool                $exists Row exists.
	 * @param int                 $now    Time.
	 * @return void
	 */
	private static function write_settings( array $row, $exists, $now ) {
		global $wpdb;
		$t = RW_DB::table( 'security_sites' );
		if ( ! $exists ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
				$t,
				array_merge(
					array(
						'enabled'              => 0,
						'cadence'              => 'off',
						'connector_state'      => 'unknown',
						'consecutive_failures' => 0,
						'paused_reason'        => '',
						'created_at'           => self::at( $now ),
						'updated_at'           => self::at( $now ),
					),
					$row
				)
			);
			return;
		}
		$id = (int) $row['managed_site_id'];
		unset( $row['managed_site_id'] );
		$wpdb->update( $t, $row, array( 'managed_site_id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
	}

	/**
	 * @param int    $site_id Site.
	 * @param string $trigger Trigger.
	 * @param int    $now     Time.
	 * @return array<int,int>
	 */
	private static function recent_starts( $site_id, $trigger, $now ) {
		global $wpdb;
		$t    = RW_DB::table( 'security_runs' );
		$rows = $wpdb->get_col( $wpdb->prepare( "SELECT created_at FROM {$t} WHERE managed_site_id = %d AND run_trigger = %s AND created_at > %s", (int) $site_id, (string) $trigger, self::at( $now - 86400 ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[] = (int) strtotime( (string) $r . ' UTC' );
		}

		return $out;
	}

	/**
	 * @param int $now Time.
	 * @return void
	 */
	private static function prune( $now ) {
		global $wpdb;
		$t = RW_DB::table( 'security_runs' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE created_at < %s AND status IN ('succeeded','failed','blocked','cancelled')", self::at( $now - self::KEEP ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
	}

	/**
	 * @param int $site_id Site.
	 * @return object|null
	 */
	private static function site( $site_id ) {
		$site = class_exists( 'RW_Sites' ) ? RW_Sites::get_site( (int) $site_id ) : null;

		return is_object( $site ) && isset( $site->id, $site->user_id, $site->subscription_id ) ? $site : null;
	}

	/**
	 * connect.entitlement/v1 for a site, always built fresh.
	 *
	 * @param object $site Site.
	 * @return array<string,mixed>|null
	 */
	private static function entitlement( $site ) {
		$given = apply_filters( 'rw_security_assessment_entitlement', null, $site );
		if ( is_array( $given ) ) {
			return $given;
		}
		if ( ! class_exists( 'RW_Site_Entitlement' ) ) {
			return null;
		}
		$sub = function_exists( 'wcs_get_subscription' ) && ! empty( $site->subscription_id ) ? wcs_get_subscription( (int) $site->subscription_id ) : null;

		return RW_Site_Entitlement::build( $site, $sub ? $sub : null );
	}

	/**
	 * @param int $t Unix time.
	 * @return string
	 */
	private static function at( $t ) {
		return gmdate( 'Y-m-d H:i:s', (int) $t );
	}
}
