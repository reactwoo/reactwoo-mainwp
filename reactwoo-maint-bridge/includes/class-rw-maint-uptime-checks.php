<?php
/**
 * Confirmed uptime checks (ReactWoo Connect P3-03, ADR-008).
 *
 * Every 5 minutes (maint's system cron) the hub loads each active site's
 * home page itself. One failed check is only "suspect"; the site is
 * "down" when two checks in a row fail, and only then is one Flow incident
 * raised for the outage. A single failure followed by success is recorded
 * as a flap, with no incident. Recovery is recorded with the outage length.
 *
 * While these checks run, MainWP's own monitor no longer raises incidents
 * on its own (it can still be wrong from one bad probe); its readings stay
 * in the read model and history.
 *
 * Answers that count as "up": 2xx, 3xx, and 401/403 (the server is
 * answering; the site is protected). Down: no answer, timeout, TLS error,
 * 404/410 on the home page, or 5xx.
 *
 * @package ReactWoo_Maint_Bridge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Maint_Uptime_Checks {

	const HOOK      = 'rw_maint_uptime_checks';
	const SCHEDULE  = 'rw_maint_five_minutes';
	const STATE     = 'rw_maint_uptime_state';
	const TIMEOUT   = 15;
	const CONFIRM   = 2;
	const MAX_SITES = 200;
	const NOTICE_AFTER = 900; // P3-04: "still down" after 15 minutes (the portal may tell the customer).

	public static function register() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) );
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
			WP_CLI::add_command( 'rw-maint uptime', array( __CLASS__, 'cli' ) );
		}
	}

	/**
	 * @param array<string,array<string,mixed>> $schedules Schedules.
	 * @return array<string,array<string,mixed>>
	 */
	public static function schedules( $schedules ) {
		$schedules[ self::SCHEDULE ] = array( 'interval' => 300, 'display' => 'Every five minutes (ReactWoo uptime checks)' );

		return $schedules;
	}

	/**
	 * @return void
	 */
	public static function schedule() {
		if ( self::enabled() && function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 60, self::SCHEDULE, self::HOOK );
		}
	}

	/**
	 * Checks need a real system cron to run every five minutes.
	 *
	 * @return bool
	 */
	public static function enabled() {
		$on = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;

		return (bool) apply_filters( 'rw_maint_uptime_checks_enabled', $on );
	}

	/* --------------------------------------------------------------------
	 * Pure parts
	 * ------------------------------------------------------------------ */

	/**
	 * Classify one answer.
	 *
	 * @param int    $code  HTTP status (0 = no answer).
	 * @param string $error Transport error, if any.
	 * @return string up or down
	 */
	public static function classify( $code, $error = '' ) {
		$code = (int) $code;
		if ( '' !== $error || $code <= 0 ) {
			return 'down';
		}
		if ( ( $code >= 200 && $code < 400 ) || 401 === $code || 403 === $code ) {
			return 'up';
		}

		return 'down';
	}

	/**
	 * Next state for a site after one check.
	 *
	 * @param array<string,mixed> $prev  Previous state: status (up|suspect|down), fails, since, down_since.
	 * @param string              $check up or down.
	 * @param int                 $now   Time.
	 * @return array{state:array<string,mixed>,event:string,outage_s:int}
	 *   event: '' | 'flap' | 'down' (confirmed, raise incident) | 'recovered'.
	 */
	public static function step( array $prev, $check, $now ) {
		$status = isset( $prev['status'] ) ? (string) $prev['status'] : 'up';
		$fails  = isset( $prev['fails'] ) ? (int) $prev['fails'] : 0;
		$state  = array(
			'status'     => $status,
			'fails'      => $fails,
			'since'      => isset( $prev['since'] ) ? (int) $prev['since'] : (int) $now,
			'down_since' => isset( $prev['down_since'] ) ? (int) $prev['down_since'] : 0,
			'checked'    => (int) $now,
		);

		if ( 'up' === $check ) {
			$event  = 'down' === $status ? 'recovered' : ( 'suspect' === $status ? 'flap' : '' );
			$outage = 'down' === $status && $state['down_since'] > 0 ? max( 0, (int) $now - $state['down_since'] ) : 0;
			$state  = array_merge( $state, array( 'status' => 'up', 'fails' => 0, 'down_since' => 0 ) );
			if ( 'up' !== $status ) {
				$state['since'] = (int) $now;
			}
			return array( 'state' => $state, 'event' => $event, 'outage_s' => $outage );
		}

		++$state['fails'];
		if ( 1 === $state['fails'] ) {
			$state['down_since'] = (int) $now;
		}
		if ( 'down' === $status ) {
			return array( 'state' => $state, 'event' => '', 'outage_s' => 0 );
		}
		if ( $state['fails'] >= self::CONFIRM ) {
			$state['status'] = 'down';
			$state['since']  = (int) $now;
			return array( 'state' => $state, 'event' => 'down', 'outage_s' => 0 );
		}
		$state['status'] = 'suspect';

		return array( 'state' => $state, 'event' => '', 'outage_s' => 0 );
	}

	/* --------------------------------------------------------------------
	 * Run
	 * ------------------------------------------------------------------ */

	/**
	 * Cron entry point.
	 *
	 * @return void
	 */
	public static function run() {
		self::check_all( time() );
	}

	/**
	 * Check every active site once.
	 *
	 * @param int $now Time.
	 * @return array<int,array{site:int,check:string,code:int,ms:int,event:string}>
	 */
	public static function check_all( $now ) {
		global $wpdb;
		$table = RW_Maint_DB::table( 'sites' );
		if ( ! RW_Maint_DB::table_exists( $table ) ) {
			return array();
		}
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT portal_site_id, site_url FROM {$table} WHERE status = 'active' ORDER BY portal_site_id ASC LIMIT %d", self::MAX_SITES ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name from RW_Maint_DB::table().
		$urls = array();
		foreach ( (array) $rows as $r ) {
			$url = (string) $r['site_url'];
			if ( (int) $r['portal_site_id'] > 0 && 0 === strpos( $url, 'http' ) ) {
				$urls[ (int) $r['portal_site_id'] ] = trailingslashit( $url );
			}
		}
		if ( array() === $urls ) {
			return array();
		}
		$answers = self::fetch( $urls );
		$states  = get_option( self::STATE, array() );
		$states  = is_array( $states ) ? $states : array();
		$out     = array();
		foreach ( $urls as $site => $url ) {
			$a     = isset( $answers[ $site ] ) ? $answers[ $site ] : array( 'code' => 0, 'error' => 'no answer', 'ms' => 0 );
			$check = self::classify( $a['code'], $a['error'] );
			$prev   = isset( $states[ $site ] ) && is_array( $states[ $site ] ) ? $states[ $site ] : array();
			$window = class_exists( 'RW_Maint_Windows' ) ? RW_Maint_Windows::active( $site, $now ) : null;
			$step   = self::hold( $prev, self::step( $prev, $check, $now ), null !== $window );
			$states[ $site ] = $step['state'];

			$detail = 'up' === $check ? 'HTTP ' . (int) $a['code'] : ( '' !== $a['error'] ? substr( $a['error'], 0, 120 ) : 'HTTP ' . (int) $a['code'] );
			RW_Maint_Observations::record( $site, 'uptime_check', $check, 'reactwoo_check', null, $now, $detail, (float) $a['ms'] );
			self::after( $site, $step, $now, $detail, $window );
			$out[] = array( 'site' => $site, 'check' => $check, 'code' => (int) $a['code'], 'ms' => (int) $a['ms'], 'event' => $step['event'] );
		}
		// Forget sites no longer checked.
		update_option( self::STATE, array_intersect_key( $states, $urls ), false );

		return $out;
	}

	/**
	 * Maintenance windows (P3-04). Pure.
	 *
	 * - Confirmed down inside a window: event down_held, no incident yet.
	 * - Still down once no window covers the site: down_released, which
	 *   raises the incident it held.
	 * - Back up: the hold is dropped, no incident.
	 *
	 * @param array<string,mixed> $prev      Previous state.
	 * @param array<string,mixed> $step      step() result.
	 * @param bool                $in_window A maintenance window covers the site now.
	 * @return array<string,mixed> step() result, adjusted.
	 */
	public static function hold( array $prev, array $step, $in_window ) {
		$held = ! empty( $prev['held'] );
		if ( 'down' === $step['event'] && $in_window ) {
			$step['event'] = 'down_held';
			$held          = true;
		} elseif ( $held && '' === $step['event'] && 'down' === $step['state']['status'] && ! $in_window ) {
			$step['event'] = 'down_released';
			$held          = false;
		}
		if ( 'down' !== $step['state']['status'] ) {
			$held = false;
		}
		unset( $step['state']['held'], $step['state']['noticed'] );
		if ( $held ) {
			$step['state']['held'] = 1;
		}

		// Down for NOTICE_AFTER and not held: one "still down" event per outage.
		$noticed = ! empty( $prev['noticed'] ) && 'down' === $step['state']['status'];
		if ( ! $noticed && ! $held && 'down' === $step['state']['status'] && (int) $step['state']['down_since'] > 0 && (int) $step['state']['checked'] - (int) $step['state']['down_since'] >= self::NOTICE_AFTER ) {
			$step['notice'] = true;
			$noticed        = true;
		}
		if ( $noticed ) {
			$step['state']['noticed'] = 1;
		}

		return $step;
	}

	/**
	 * Record what a state change means.
	 *
	 * @param int                      $site   Portal site.
	 * @param array<string,mixed>      $step   step() + hold() result.
	 * @param int                      $now    Time.
	 * @param string                   $detail Detail.
	 * @param array<string,mixed>|null $window Maintenance window covering the site.
	 * @return void
	 */
	private static function after( $site, array $step, $now, $detail, $window = null ) {
		$state = $step['state'];
		if ( ! empty( $step['notice'] ) && class_exists( 'RW_Maint_Events' ) ) {
			RW_Maint_Events::still_down( $site, (int) $state['down_since'], $now );
		}
		switch ( $step['event'] ) {
			case 'flap':
				RW_Maint_Observations::record( $site, 'uptime_event', 'flap', 'reactwoo_check', null, $now, 'One failed check, then up again.' );
				break;
			case 'down':
				$since = (int) $state['down_since'];
				RW_Maint_Observations::record( $site, 'uptime_event', 'down', 'reactwoo_check', $since, $now, substr( 'Confirmed down: ' . $detail, 0, 191 ) );
				if ( class_exists( 'RW_Maint_Events' ) ) {
					RW_Maint_Events::confirmed_down( $site, $since );
				}
				break;
			case 'down_held':
				$why = is_array( $window ) && '' !== (string) $window['reason'] ? (string) $window['reason'] : 'maintenance';
				RW_Maint_Observations::record( $site, 'uptime_event', 'down', 'reactwoo_check', (int) $state['down_since'], $now, substr( 'Confirmed down during a maintenance window (' . $why . '); alert held: ' . $detail, 0, 191 ) );
				break;
			case 'down_released':
				$since = (int) $state['down_since'];
				RW_Maint_Observations::record( $site, 'uptime_event', 'down', 'reactwoo_check', $since, $now, substr( 'Still down after the maintenance window ended: ' . $detail, 0, 191 ) );
				if ( class_exists( 'RW_Maint_Events' ) ) {
					RW_Maint_Events::confirmed_down( $site, $since );
				}
				break;
			case 'recovered':
				$minutes = (int) round( (int) $step['outage_s'] / 60 );
				RW_Maint_Observations::record( $site, 'uptime_event', 'recovered', 'reactwoo_check', null, $now, 'Back up after about ' . $minutes . ' minutes.', (float) $step['outage_s'] );
				break;
		}
	}

	/**
	 * Load the home pages, in parallel when WordPress's Requests library is
	 * available.
	 *
	 * @param array<int,string> $urls Portal site => URL.
	 * @return array<int,array{code:int,error:string,ms:int}>
	 */
	public static function fetch( array $urls ) {
		$filtered = apply_filters( 'rw_maint_uptime_fetch', null, $urls );
		if ( is_array( $filtered ) ) {
			return $filtered;
		}
		$headers = array( 'User-Agent' => 'ReactWoo-Uptime/1.0 (+https://reactwoo.com)' );
		$out     = array();
		if ( class_exists( '\WpOrg\Requests\Requests' ) ) {
			$requests = array();
			foreach ( $urls as $site => $url ) {
				$requests[ $site ] = array( 'url' => $url, 'headers' => $headers, 'type' => 'GET' );
			}
			$start     = microtime( true );
			$responses = \WpOrg\Requests\Requests::request_multiple(
				$requests,
				array( 'timeout' => self::TIMEOUT, 'connect_timeout' => 10, 'redirects' => 3, 'follow_redirects' => true, 'verify' => true )
			);
			$elapsed   = (int) round( ( microtime( true ) - $start ) * 1000 );
			foreach ( $urls as $site => $url ) {
				$r = isset( $responses[ $site ] ) ? $responses[ $site ] : null;
				if ( $r instanceof \WpOrg\Requests\Response ) {
					$out[ $site ] = array( 'code' => (int) $r->status_code, 'error' => '', 'ms' => $elapsed );
				} else {
					$out[ $site ] = array( 'code' => 0, 'error' => $r instanceof \Exception ? substr( $r->getMessage(), 0, 120 ) : 'no answer', 'ms' => $elapsed );
				}
			}
			return $out;
		}
		foreach ( $urls as $site => $url ) {
			$start    = microtime( true );
			$response = wp_remote_get( $url, array( 'timeout' => self::TIMEOUT, 'redirection' => 3, 'headers' => $headers ) );
			$out[ $site ] = array(
				'code'  => is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response ),
				'error' => is_wp_error( $response ) ? substr( $response->get_error_message(), 0, 120 ) : '',
				'ms'    => (int) round( ( microtime( true ) - $start ) * 1000 ),
			);
		}

		return $out;
	}

	/**
	 * wp rw-maint uptime check|status
	 *
	 * @param array<int,string>    $args  Positional.
	 * @param array<string,string> $assoc Named.
	 * @return void
	 */
	public static function cli( $args, $assoc ) {
		unset( $assoc );
		$cmd = isset( $args[0] ) ? $args[0] : 'status';
		if ( 'check' === $cmd ) {
			foreach ( self::check_all( time() ) as $r ) {
				WP_CLI::log( sprintf( 'site %d: %s (HTTP %d, %d ms)%s', $r['site'], $r['check'], $r['code'], $r['ms'], '' !== $r['event'] ? ' → ' . $r['event'] : '' ) );
			}
			return;
		}
		if ( 'status' === $cmd ) {
			WP_CLI::log( self::enabled() ? 'Uptime checks run every 5 minutes (system cron).' : 'Uptime checks are off: set DISABLE_WP_CRON and a system cron first.' );
			foreach ( (array) get_option( self::STATE, array() ) as $site => $s ) {
				WP_CLI::log( sprintf( 'site %d: %s since %s', $site, $s['status'], gmdate( 'Y-m-d H:i', (int) $s['since'] ) ) );
			}
			return;
		}
		WP_CLI::error( 'Use: check | status' );
	}
}
