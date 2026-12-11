<?php
/**
 * Observation sources beyond the read model (ReactWoo Connect P3-02, part 2).
 *
 * Hourly:
 * - MainWP's own hourly uptime stats (mainwp_monitor_stat_hourly) become
 *   'uptime_mainwp' rollups, preferred over our 15-minute samples.
 * - Page Speed scores, UpdraftPlus last backup, MainWP backup runs and
 *   Wordfence last scan become observations when they change.
 * - A few sites per run get a TLS certificate check (daily per site) and a
 *   domain expiry check through RDAP (weekly per site). No plugin on the site.
 *
 * Table and column names were checked on maint (MainWP 6.5, 11 Dec 2026).
 *
 * @package ReactWoo_Maint_Bridge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Maint_Observation_Sources {

	const HOOK            = 'rw_maint_observation_sources';
	const IMPORT_DAYS     = 7;
	const CHECKS_PER_RUN  = 5;
	const TLS_EVERY       = 72000;  // 20 hours.
	const DOMAIN_EVERY    = 604800; // 7 days.
	const TLS_WARN_DAYS   = 14;
	const DOMAIN_WARN_DAYS = 30;
	const RDAP_BASE       = 'https://rdap.org/domain/';

	public static function register() {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		if ( function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 900, 'hourly', self::HOOK );
		}
	}

	/**
	 * Hourly job.
	 *
	 * @return void
	 */
	public static function run() {
		$now = time();
		$map = self::site_map();
		if ( array() === $map ) {
			return;
		}
		self::import_monitor_stats( $map, $now );
		self::import_extensions( $map, $now );
		self::run_checks( $now );
	}

	/* --------------------------------------------------------------------
	 * Pure parts
	 * ------------------------------------------------------------------ */

	/**
	 * One MainWP hourly stat row as seconds. MainWP counts up and down
	 * checks in the hour; we spread the hour in that proportion.
	 *
	 * @param mixed $up   Up checks.
	 * @param mixed $down Down checks.
	 * @return array{up:int,down:int,unknown:int,unmonitored:int}
	 */
	public static function stat_hour( $up, $down ) {
		$up   = max( 0, (int) $up );
		$down = max( 0, (int) $down );
		if ( 0 === $up + $down ) {
			return array( 'up' => 0, 'down' => 0, 'unknown' => 3600, 'unmonitored' => 0 );
		}
		$up_s = (int) round( 3600 * $up / ( $up + $down ) );

		return array( 'up' => $up_s, 'down' => 3600 - $up_s, 'unknown' => 0, 'unmonitored' => 0 );
	}

	/**
	 * Page Speed row → observations.
	 *
	 * @param array<string,mixed> $row mainwp_pagespeed row.
	 * @return array<int,array{kind:string,state:string,value:float|null,observed_at:int,detail:string}>
	 */
	public static function pagespeed_observations( array $row ) {
		$out = array();
		$bad = ! empty( $row['bad_api_key'] );
		foreach ( array( 'mobile', 'desktop' ) as $strategy ) {
			$checked = isset( $row[ $strategy . '_last_checked' ] ) ? (int) $row[ $strategy . '_last_checked' ] : 0;
			if ( $checked <= 0 ) {
				continue;
			}
			$score = isset( $row[ 'score_' . $strategy ] ) ? (int) $row[ 'score_' . $strategy ] : 0;
			$out[] = array(
				'kind'        => 'pagespeed_' . $strategy,
				'state'       => $bad ? 'unknown' : 'ok',
				'value'       => $bad ? null : (float) max( 0, min( 100, $score ) ),
				'observed_at' => $checked,
				'detail'      => $bad ? 'PageSpeed API key rejected' : '',
			);
		}

		return $out;
	}

	/**
	 * Certificate expiry → state and days left.
	 *
	 * @param int|null $valid_to Unix expiry, or null when the check failed.
	 * @param int      $now      Time.
	 * @return array{state:string,days:float|null}
	 */
	public static function tls_state( $valid_to, $now ) {
		if ( null === $valid_to || $valid_to <= 0 ) {
			return array( 'state' => 'unknown', 'days' => null );
		}
		$days = round( ( (int) $valid_to - (int) $now ) / 86400, 1 );
		if ( (int) $valid_to <= (int) $now ) {
			return array( 'state' => 'expired', 'days' => $days );
		}

		return array( 'state' => $days < self::TLS_WARN_DAYS ? 'expiring' : 'ok', 'days' => $days );
	}

	/**
	 * Domain expiry → state and days left.
	 *
	 * @param int|null $expires Unix expiry, or null when unknown.
	 * @param int      $now     Time.
	 * @return array{state:string,days:float|null}
	 */
	public static function domain_state( $expires, $now ) {
		if ( null === $expires || $expires <= 0 ) {
			return array( 'state' => 'unknown', 'days' => null );
		}
		$days = round( ( (int) $expires - (int) $now ) / 86400, 1 );
		if ( (int) $expires <= (int) $now ) {
			return array( 'state' => 'expired', 'days' => $days );
		}

		return array( 'state' => $days < self::DOMAIN_WARN_DAYS ? 'expiring' : 'ok', 'days' => $days );
	}

	/**
	 * Names to try with RDAP, longest first, never a bare suffix.
	 * "www.shop.example.co.za" → shop.example.co.za, example.co.za.
	 *
	 * @param string $host Host name.
	 * @return array<int,string>
	 */
	public static function rdap_candidates( $host ) {
		$host   = strtolower( trim( (string) $host, ". \t" ) );
		$host   = preg_replace( '/^www\./', '', $host );
		$labels = array_values( array_filter( explode( '.', (string) $host ), static function ( $label ) { return '' !== $label; } ) );
		if ( count( $labels ) < 2 || 1 === preg_match( '/^[0-9.]+$/', (string) $host ) ) {
			return array();
		}
		$out = array();
		// Stop before two-label public suffixes such as co.za or co.uk.
		$min = ( count( $labels ) >= 3 && strlen( $labels[ count( $labels ) - 2 ] ) <= 3 && strlen( end( $labels ) ) === 2 ) ? 3 : 2;
		for ( $n = count( $labels ); $n >= $min && count( $out ) < 3; $n-- ) {
			$out[] = implode( '.', array_slice( $labels, -$n ) );
		}

		return $out;
	}

	/**
	 * Expiry from an RDAP domain answer.
	 *
	 * @param mixed $data Decoded JSON.
	 * @return int|null
	 */
	public static function rdap_expiry( $data ) {
		if ( ! is_array( $data ) || empty( $data['events'] ) || ! is_array( $data['events'] ) ) {
			return null;
		}
		foreach ( $data['events'] as $event ) {
			if ( is_array( $event ) && isset( $event['eventAction'], $event['eventDate'] ) && 'expiration' === $event['eventAction'] ) {
				$t = strtotime( (string) $event['eventDate'] );
				return false !== $t ? (int) $t : null;
			}
		}

		return null;
	}

	/* --------------------------------------------------------------------
	 * Imports from MainWP tables
	 * ------------------------------------------------------------------ */

	/**
	 * MainWP site id → portal site id, for sites we manage.
	 *
	 * @return array<int,int>
	 */
	public static function site_map() {
		global $wpdb;
		$sites = RW_Maint_DB::table( 'sites' );
		if ( ! RW_Maint_DB::table_exists( $sites ) ) {
			return array();
		}
		$rows = $wpdb->get_results( "SELECT mainwp_site_id, portal_site_id FROM {$sites} WHERE status IN ('active','suspended') AND mainwp_site_id IS NOT NULL", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name from RW_Maint_DB::table(); no input.
		$map  = array();
		foreach ( (array) $rows as $r ) {
			if ( (int) $r['mainwp_site_id'] > 0 && (int) $r['portal_site_id'] > 0 ) {
				$map[ (int) $r['mainwp_site_id'] ] = (int) $r['portal_site_id'];
			}
		}

		return $map;
	}

	/**
	 * @param string $suffix MainWP table suffix.
	 * @return string Table name, or '' when it does not exist.
	 */
	private static function mainwp_table( $suffix ) {
		global $wpdb;
		$allowed = array( 'monitors', 'monitor_stat_hourly', 'pagespeed', 'updraftplus', 'wordfence', 'wp_backup_run_history' );
		if ( ! in_array( $suffix, $allowed, true ) ) {
			return '';
		}
		$table = $wpdb->prefix . 'mainwp_' . $suffix;

		return RW_Maint_DB::table_exists( $table ) ? $table : '';
	}

	/**
	 * @param array<int,int> $map MainWP → portal site.
	 * @param int            $now Time.
	 * @return int Hours written.
	 */
	public static function import_monitor_stats( array $map, $now ) {
		global $wpdb;
		$stats    = self::mainwp_table( 'monitor_stat_hourly' );
		$monitors = self::mainwp_table( 'monitors' );
		$rollups  = RW_Maint_DB::table( 'rollups' );
		if ( '' === $stats || '' === $monitors || ! RW_Maint_DB::table_exists( $rollups ) ) {
			return 0;
		}
		$written = 0;
		$current = (int) ( floor( (int) $now / 3600 ) * 3600 );
		foreach ( $map as $mainwp_id => $site_id ) {
			$last = $wpdb->get_var( $wpdb->prepare( "SELECT MAX(hour_start) FROM {$rollups} WHERE portal_site_id = %d AND kind = 'uptime_mainwp'", $site_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name from RW_Maint_DB::table().
			$from = is_string( $last ) && '' !== $last ? (int) strtotime( $last . ' UTC' ) + 3600 : $current - self::IMPORT_DAYS * DAY_IN_SECONDS;
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT s.timestamp, SUM(s.up) AS up, SUM(s.down) AS down FROM {$stats} s INNER JOIN {$monitors} m ON m.monitor_id = s.monitor_id WHERE m.wpid = %d AND m.issub = 0 AND s.timestamp >= %d AND s.timestamp < %d GROUP BY s.timestamp", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- MainWP table names from an allow-list.
					(int) $mainwp_id,
					$from,
					$current
				),
				ARRAY_A
			);
			foreach ( (array) $rows as $r ) {
				$hour = (int) ( floor( (int) $r['timestamp'] / 3600 ) * 3600 );
				$secs = self::stat_hour( $r['up'], $r['down'] );
				$wpdb->replace(
					$rollups,
					array(
						'portal_site_id' => $site_id,
						'kind'           => 'uptime_mainwp',
						'hour_start'     => gmdate( 'Y-m-d H:i:s', $hour ),
						'up_s'           => $secs['up'],
						'down_s'         => $secs['down'],
						'unknown_s'      => $secs['unknown'],
						'unmonitored_s'  => 0,
					),
					array( '%d', '%s', '%s', '%d', '%d', '%d', '%d' )
				);
				++$written;
			}
		}

		return $written;
	}

	/**
	 * Page Speed, UpdraftPlus, MainWP backup runs and Wordfence, recorded
	 * only when their source time moves.
	 *
	 * @param array<int,int> $map MainWP → portal site.
	 * @param int            $now Time.
	 * @return int Observations written.
	 */
	public static function import_extensions( array $map, $now ) {
		global $wpdb;
		$written = 0;
		$ids     = implode( ',', array_map( 'intval', array_keys( $map ) ) );
		if ( '' === $ids ) {
			return 0;
		}

		$table = self::mainwp_table( 'pagespeed' );
		if ( '' !== $table ) {
			$rows = $wpdb->get_results( "SELECT site_id, bad_api_key, desktop_last_checked, mobile_last_checked, score_desktop, score_mobile FROM {$table} WHERE site_id IN ({$ids})", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table from an allow-list; ids are integers.
			foreach ( (array) $rows as $r ) {
				$site = $map[ (int) $r['site_id'] ];
				foreach ( self::pagespeed_observations( $r ) as $o ) {
					$written += self::record_if_new( $site, $o['kind'], $o['state'], 'mainwp_pagespeed', $o['observed_at'], $now, $o['detail'], $o['value'] );
				}
			}
		}

		$table = self::mainwp_table( 'updraftplus' );
		if ( '' !== $table ) {
			$rows = $wpdb->get_results( "SELECT site_id, lastbackup_gmttime FROM {$table} WHERE site_id IN ({$ids}) AND lastbackup_gmttime > 0", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table from an allow-list; ids are integers.
			foreach ( (array) $rows as $r ) {
				// UpdraftPlus reports when the last backup finished, not whether every part uploaded: confirmed per site in P3-05.
				$written += self::record_if_new( $map[ (int) $r['site_id'] ], 'backup', 'ok', 'updraftplus', (int) $r['lastbackup_gmttime'], $now, 'UpdraftPlus last backup time' );
			}
		}

		$table = self::mainwp_table( 'wp_backup_run_history' );
		if ( '' !== $table ) {
			$since = (int) $now - self::IMPORT_DAYS * DAY_IN_SECONDS;
			$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT site_id, finished, outcome, error_code FROM {$table} WHERE site_id IN ({$ids}) AND finished >= %d AND outcome <> 'running' ORDER BY finished ASC", $since ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table from an allow-list; ids are integers.
			foreach ( (array) $rows as $r ) {
				$written += self::record_if_new( $map[ (int) $r['site_id'] ], 'backup', RW_Maint_Observations::backup_state( $r['outcome'] ), 'mainwp_native_backup', (int) $r['finished'], $now, substr( (string) $r['error_code'], 0, 64 ) );
			}
		}

		$table = self::mainwp_table( 'wordfence' );
		if ( '' !== $table ) {
			$rows = $wpdb->get_results( "SELECT site_id, lastscan FROM {$table} WHERE site_id IN ({$ids}) AND lastscan > 0", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table from an allow-list; ids are integers.
			foreach ( (array) $rows as $r ) {
				$written += self::record_if_new( $map[ (int) $r['site_id'] ], 'security_scan', 'ran', 'wordfence', (int) $r['lastscan'], $now, 'Wordfence scan ran' );
			}
		}

		return $written;
	}

	/**
	 * @return int 1 when written.
	 */
	private static function record_if_new( $site, $kind, $state, $source, $observed_at, $now, $detail = '', $value = null ) {
		if ( (int) $observed_at <= 0 || (int) $observed_at > (int) $now + 300 ) {
			return 0;
		}
		$latest = RW_Maint_Observations::latest_observed_at( $site, $kind, $source );
		if ( null !== $latest && $latest >= (int) $observed_at ) {
			return 0;
		}
		RW_Maint_Observations::record( $site, $kind, $state, $source, (int) $observed_at, $now, $detail, $value );

		return 1;
	}

	/* --------------------------------------------------------------------
	 * Certificate and domain checks (from maint, nothing on the site)
	 * ------------------------------------------------------------------ */

	/**
	 * A few sites per run whose checks are due.
	 *
	 * @param int $now Time.
	 * @return int Checks recorded.
	 */
	public static function run_checks( $now ) {
		global $wpdb;
		$sites = RW_Maint_DB::table( 'sites' );
		if ( ! RW_Maint_DB::table_exists( $sites ) ) {
			return 0;
		}
		$rows = $wpdb->get_results( "SELECT portal_site_id, site_url FROM {$sites} WHERE status IN ('active','suspended') ORDER BY portal_site_id ASC", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name from RW_Maint_DB::table(); no input.
		$done = 0;
		foreach ( (array) $rows as $r ) {
			if ( $done >= self::CHECKS_PER_RUN ) {
				break;
			}
			$site = (int) $r['portal_site_id'];
			$host = (string) wp_parse_url( (string) $r['site_url'], PHP_URL_HOST );
			if ( $site <= 0 || '' === $host ) {
				continue;
			}
			$last_tls = RW_Maint_Observations::latest_recorded_at( $site, 'tls' );
			if ( null === $last_tls || (int) $now - $last_tls >= self::TLS_EVERY ) {
				$result = self::tls_state( self::fetch_certificate_expiry( $host ), $now );
				RW_Maint_Observations::record( $site, 'tls', $result['state'], 'maint_tls', null, $now, $host, $result['days'] );
				++$done;
			}
			$last_domain = RW_Maint_Observations::latest_recorded_at( $site, 'domain' );
			if ( null === $last_domain || (int) $now - $last_domain >= self::DOMAIN_EVERY ) {
				$found  = self::fetch_domain_expiry( $host );
				$result = self::domain_state( $found['expires'], $now );
				RW_Maint_Observations::record( $site, 'domain', $result['state'], 'rdap', null, $now, $found['domain'], $result['days'] );
				++$done;
			}
		}

		return $done;
	}

	/**
	 * @param string $host Host.
	 * @return int|null Certificate expiry.
	 */
	public static function fetch_certificate_expiry( $host ) {
		$filtered = apply_filters( 'rw_maint_tls_expiry', false, $host );
		if ( false !== $filtered ) {
			return is_int( $filtered ) ? $filtered : null;
		}
		if ( ! function_exists( 'stream_socket_client' ) || ! function_exists( 'openssl_x509_parse' ) ) {
			return null;
		}
		$context = stream_context_create(
			array(
				'ssl' => array(
					'capture_peer_cert' => true,
					'verify_peer'       => false, // We read the expiry even of a bad certificate.
					'verify_peer_name'  => false,
					'SNI_enabled'       => true,
					'peer_name'         => $host,
				),
			)
		);
		$errno  = 0;
		$errstr = '';
		$socket = @stream_socket_client( 'ssl://' . $host . ':443', $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $context ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a failed handshake is recorded as unknown.
		if ( ! $socket ) {
			return null;
		}
		$params = stream_context_get_params( $socket );
		fclose( $socket ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- socket, not a file.
		$cert = isset( $params['options']['ssl']['peer_certificate'] ) ? $params['options']['ssl']['peer_certificate'] : null;
		$info = $cert ? openssl_x509_parse( $cert ) : false;

		return is_array( $info ) && isset( $info['validTo_time_t'] ) ? (int) $info['validTo_time_t'] : null;
	}

	/**
	 * @param string $host Host.
	 * @return array{domain:string,expires:int|null}
	 */
	public static function fetch_domain_expiry( $host ) {
		foreach ( self::rdap_candidates( $host ) as $domain ) {
			$response = wp_remote_get( self::RDAP_BASE . rawurlencode( $domain ), array( 'timeout' => 10, 'redirection' => 3, 'headers' => array( 'Accept' => 'application/rdap+json' ) ) );
			if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
				continue;
			}
			$expires = self::rdap_expiry( json_decode( (string) wp_remote_retrieve_body( $response ), true ) );

			return array( 'domain' => $domain, 'expires' => $expires );
		}

		return array( 'domain' => '', 'expires' => null );
	}
}
