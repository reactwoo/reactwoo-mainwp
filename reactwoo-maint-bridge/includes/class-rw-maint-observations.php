<?php
/**
 * Observation history and hourly rollups (ReactWoo Connect P3-02, ADR-009).
 *
 * Each read-model refresh records what was seen: an uptime sample, and a
 * backup result when a new one appears. Hourly rollups turn uptime samples
 * into seconds up, down, unknown and unmonitored, so a report can say "99.8%
 * up over the 96% of the month we could see". Gaps between samples longer
 * than GAP_CAP count as unknown, never as up.
 *
 * Retention: raw observations 35 days, hourly rollups about 13 months.
 * Hours (UTC) let reports use any whole-hour time zone.
 *
 * @package ReactWoo_Maint_Bridge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Maint_Observations {

	const HOOK          = 'rw_maint_observations_daily';
	const RAW_DAYS      = 35;
	const ROLLUP_DAYS   = 400;
	const GAP_CAP       = 3600;
	const CATCH_UP_DAYS = 7;

	/** Recent backup rows live status looks at (G3-3). */
	const BACKUP_LOOKBACK_ROWS = 20;

	/** Uptime states a sample can have. */
	const STATES = array( 'up', 'down', 'unknown', 'unmonitored' );

	public static function register() {
		add_action( 'rw_maint_read_model_refreshed', array( __CLASS__, 'on_refresh' ), 10, 3 );
		add_action( self::HOOK, array( __CLASS__, 'run_daily' ) );
		add_action( 'rw_maint_before_purge', array( __CLASS__, 'forget' ), 20, 1 );
		if ( function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 600, 'hourly', self::HOOK );
		}
	}

	/* --------------------------------------------------------------------
	 * Pure parts (no database, no clock)
	 * ------------------------------------------------------------------ */

	/**
	 * What a read-model summary says about uptime right now.
	 *
	 * @param array<string,mixed> $summary Read model summary.
	 * @return string One of STATES.
	 */
	public static function uptime_state( array $summary ) {
		$uptime = isset( $summary['uptime'] ) && is_array( $summary['uptime'] ) ? $summary['uptime'] : array();
		if ( empty( $uptime['monitored'] ) ) {
			return 'unmonitored';
		}
		$status = isset( $uptime['status'] ) ? $uptime['status'] : null;

		return in_array( $status, array( 'up', 'down' ), true ) ? $status : 'unknown';
	}

	/**
	 * Seconds in each state per UTC hour between $from and $to.
	 *
	 * Each sample holds until the next one, for at most GAP_CAP seconds;
	 * the rest of a gap is unknown. Time before the first sample is unknown.
	 *
	 * @param array<int,array{t:int,state:string}> $samples Sorted by t; may include one sample before $from.
	 * @param int                                  $from    Start (inclusive, on an hour).
	 * @param int                                  $to      End (exclusive, on an hour).
	 * @param int                                  $cap     Longest a sample is trusted.
	 * @return array<int,array<string,int>> Keyed by hour start.
	 */
	public static function rollup( array $samples, $from, $to, $cap = self::GAP_CAP ) {
		$hours = array();
		for ( $h = (int) $from; $h < (int) $to; $h += 3600 ) {
			$hours[ $h ] = array_fill_keys( self::STATES, 0 );
		}
		usort(
			$samples,
			static function ( $a, $b ) {
				return $a['t'] <=> $b['t'];
			}
		);

		// Build covered intervals: [start, end, state].
		$spans = array();
		$count = count( $samples );
		for ( $i = 0; $i < $count; $i++ ) {
			$start = (int) $samples[ $i ]['t'];
			$state = in_array( $samples[ $i ]['state'], self::STATES, true ) ? $samples[ $i ]['state'] : 'unknown';
			$next  = $i + 1 < $count ? (int) $samples[ $i + 1 ]['t'] : (int) $to;
			$end   = min( $next, $start + (int) $cap );
			if ( $end > $start ) {
				$spans[] = array( $start, $end, $state );
			}
		}

		foreach ( $spans as $span ) {
			list( $start, $end, $state ) = $span;
			$start = max( $start, (int) $from );
			$end   = min( $end, (int) $to );
			while ( $start < $end ) {
				$hour  = $start - ( ( $start - (int) $from ) % 3600 );
				$slice = min( $end, $hour + 3600 ) - $start;
				$hours[ $hour ][ $state ] += $slice;
				$start += $slice;
			}
		}

		// Whatever no sample covered is unknown.
		foreach ( $hours as $hour => $row ) {
			$covered                    = array_sum( $row );
			$hours[ $hour ]['unknown'] += max( 0, 3600 - $covered );
		}

		return $hours;
	}

	/**
	 * Uptime for a period from hourly rows. The percentage is over the time we
	 * could see; how much we could see is reported beside it.
	 *
	 * @param array<int,array<string,int>> $hours Rollup rows (seconds per state).
	 * @return array{period_s:int,up_s:int,down_s:int,unknown_s:int,unmonitored_s:int,uptime_pct:float|null,coverage_pct:float}
	 */
	public static function uptime_summary( array $hours ) {
		$t = array_fill_keys( self::STATES, 0 );
		foreach ( $hours as $row ) {
			foreach ( self::STATES as $state ) {
				$t[ $state ] += isset( $row[ $state ] ) ? (int) $row[ $state ] : 0;
			}
		}
		$period = array_sum( $t );
		$known  = $t['up'] + $t['down'];

		return array(
			'period_s'      => $period,
			'up_s'          => $t['up'],
			'down_s'        => $t['down'],
			'unknown_s'     => $t['unknown'],
			'unmonitored_s' => $t['unmonitored'],
			// No known time means no figure, never 100%.
			'uptime_pct'    => $known > 0 ? round( 100 * $t['up'] / $known, 3 ) : null,
			'coverage_pct'  => $period > 0 ? round( 100 * $known / $period, 1 ) : 0.0,
		);
	}

	/**
	 * Normalise a backup result.
	 *
	 * @param mixed $status Source status.
	 * @return string ok, failed or unknown.
	 */
	public static function backup_state( $status ) {
		$status = is_string( $status ) ? strtolower( $status ) : '';
		if ( in_array( $status, array( 'success', 'succeeded', 'ok', 'completed', 'complete', 'done' ), true ) ) {
			return 'ok';
		}
		if ( in_array( $status, array( 'failed', 'failure', 'error', 'errored', 'cancelled', 'canceled' ), true ) ) {
			return 'failed';
		}

		return 'unknown';
	}

	/* --------------------------------------------------------------------
	 * Recording
	 * ------------------------------------------------------------------ */

	/**
	 * After every read-model refresh: one uptime sample, and a backup row
	 * when the latest backup is new.
	 *
	 * @param object              $site    Bridge site row.
	 * @param array<string,mixed> $summary Read model summary.
	 * @param int                 $now     Time.
	 * @return void
	 */
	public static function on_refresh( $site, $summary, $now ) {
		$row     = is_object( $site ) ? get_object_vars( $site ) : array();
		$site_id = isset( $row['portal_site_id'] ) ? (int) $row['portal_site_id'] : 0;
		if ( $site_id <= 0 || ! is_array( $summary ) ) {
			return;
		}
		$now     = (int) $now;
		$uptime  = isset( $summary['uptime'] ) && is_array( $summary['uptime'] ) ? $summary['uptime'] : array();
		$checked = isset( $uptime['checked_at'] ) && is_string( $uptime['checked_at'] ) ? strtotime( $uptime['checked_at'] ) : false;
		self::record( $site_id, 'uptime', self::uptime_state( $summary ), 'mainwp_monitor', false !== $checked ? (int) $checked : null, $now );

		$backups = isset( $summary['backups'] ) && is_array( $summary['backups'] ) ? $summary['backups'] : array();
		$last_at = isset( $backups['last_at'] ) && is_string( $backups['last_at'] ) ? strtotime( $backups['last_at'] ) : false;
		if ( false !== $last_at && (int) $last_at !== self::latest_observed_at( $site_id, 'backup', 'mainwp_backup' ) ) {
			self::record( $site_id, 'backup', self::backup_state( isset( $backups['last_status'] ) ? $backups['last_status'] : null ), 'mainwp_backup', (int) $last_at, $now );
		}
	}

	/**
	 * @param int      $site_id     Portal site.
	 * @param string   $kind        uptime, backup, ...
	 * @param string   $state       State.
	 * @param string   $source      Where it came from.
	 * @param int|null $observed_at Source time.
	 * @param int      $now         Recorded time.
	 * @param string   $detail      Short detail.
	 * @param float|null $value     Number (score, days left), if any.
	 * @return void
	 */
	public static function record( $site_id, $kind, $state, $source, $observed_at, $now, $detail = '', $value = null ) {
		global $wpdb;
		$table = RW_Maint_DB::table( 'observations' );
		if ( ! RW_Maint_DB::table_exists( $table ) ) {
			return;
		}
		$wpdb->insert(
			$table,
			array(
				'portal_site_id' => (int) $site_id,
				'kind'           => substr( (string) $kind, 0, 20 ),
				'state'          => substr( (string) $state, 0, 16 ),
				'source'         => substr( (string) $source, 0, 32 ),
				'detail'         => substr( (string) $detail, 0, 191 ),
				'value_num'      => null !== $value ? round( (float) $value, 2 ) : null,
				'observed_at'    => null !== $observed_at ? gmdate( 'Y-m-d H:i:s', (int) $observed_at ) : null,
				'recorded_at'    => gmdate( 'Y-m-d H:i:s', (int) $now ),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%f', '%s', '%s' )
		);
	}

	/**
	 * @param int    $site_id Portal site.
	 * @param string $kind    Kind.
	 * @param string $source  Source.
	 * @return int|null Unix time of the latest observed_at for that kind and source.
	 */
	public static function latest_observed_at( $site_id, $kind, $source ) {
		global $wpdb;
		$table = RW_Maint_DB::table( 'observations' );
		if ( ! RW_Maint_DB::table_exists( $table ) ) {
			return null;
		}
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT observed_at FROM {$table} WHERE portal_site_id = %d AND kind = %s AND source = %s AND observed_at IS NOT NULL ORDER BY id DESC LIMIT 1", (int) $site_id, (string) $kind, (string) $source ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name from RW_Maint_DB::table().

		return is_string( $value ) && '' !== $value ? (int) strtotime( $value . ' UTC' ) : null;
	}

	/**
	 * Latest row of a kind for a site.
	 *
	 * @param int    $site_id Portal site.
	 * @param string $kind    Kind.
	 * @return array{state:string,recorded_at:int}|null
	 */
	public static function latest( $site_id, $kind ) {
		global $wpdb;
		$table = RW_Maint_DB::table( 'observations' );
		if ( ! RW_Maint_DB::table_exists( $table ) ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT state, recorded_at FROM {$table} WHERE portal_site_id = %d AND kind = %s ORDER BY id DESC LIMIT 1", (int) $site_id, (string) $kind ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name from RW_Maint_DB::table().

		return is_array( $row ) ? array( 'state' => (string) $row['state'], 'recorded_at' => (int) strtotime( $row['recorded_at'] . ' UTC' ) ) : null;
	}

	/**
	 * Latest row of a kind for a site, with its times and source (P3-09).
	 *
	 * @param int    $site_id Portal site.
	 * @param string $kind    Kind.
	 * @return array{state:string,source:string,observed_at:int,recorded_at:int}|null observed_at is 0 when the source gave no time.
	 */
	public static function latest_row( $site_id, $kind ) {
		global $wpdb;
		$table = RW_Maint_DB::table( 'observations' );
		if ( ! RW_Maint_DB::table_exists( $table ) ) {
			return null;
		}
		if ( 'backup' === $kind ) {
			// G3-3: look at recent rows so an "unknown" row does not hide a definite result for the same backup.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT state, source, observed_at, recorded_at FROM {$table} WHERE portal_site_id = %d AND kind = %s ORDER BY id DESC LIMIT %d", (int) $site_id, (string) $kind, self::BACKUP_LOOKBACK_ROWS ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name from RW_Maint_DB::table().
			$row  = self::pick_backup_row( is_array( $rows ) ? $rows : array() );
		} else {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT state, source, observed_at, recorded_at FROM {$table} WHERE portal_site_id = %d AND kind = %s ORDER BY id DESC LIMIT 1", (int) $site_id, (string) $kind ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name from RW_Maint_DB::table().
		}
		if ( ! is_array( $row ) ) {
			return null;
		}

		return array(
			'state'       => (string) $row['state'],
			'source'      => (string) $row['source'],
			'observed_at' => ! empty( $row['observed_at'] ) ? (int) strtotime( $row['observed_at'] . ' UTC' ) : 0,
			'recorded_at' => (int) strtotime( $row['recorded_at'] . ' UTC' ),
		);
	}

	/**
	 * Which backup row live status should show (G3-3).
	 *
	 * The hourly read-model refresh records MainWP's view of the latest backup
	 * as "unknown" when MainWP has no result for it, often after UpdraftPlus
	 * has already reported the same backup as ok. Newest row wins, except
	 * that an "unknown" row gives way to the newest ok/failed row whose
	 * backup time is the same or later. A definite result for an older
	 * backup never replaces an unknown newer one.
	 *
	 * @param array<int,array<string,mixed>> $rows Rows, newest first (state, source, observed_at, recorded_at).
	 * @return array<string,mixed>|null
	 */
	public static function pick_backup_row( array $rows ) {
		$rows = array_values( array_filter( $rows, 'is_array' ) );
		if ( array() === $rows ) {
			return null;
		}
		$newest = $rows[0];
		if ( 'unknown' !== ( isset( $newest['state'] ) ? (string) $newest['state'] : '' ) ) {
			return $newest;
		}
		$at = static function ( $row ) {
			return ! empty( $row['observed_at'] ) ? (int) strtotime( $row['observed_at'] . ' UTC' ) : 0;
		};
		$newest_at = $at( $newest );
		foreach ( $rows as $row ) {
			$state = isset( $row['state'] ) ? (string) $row['state'] : '';
			if ( in_array( $state, array( 'ok', 'failed' ), true ) && $at( $row ) > 0 && $at( $row ) >= $newest_at ) {
				return $row;
			}
		}

		return $newest;
	}

	/**
	 * @param int    $site_id Portal site.
	 * @param string $kind    Kind.
	 * @return int|null Unix time the kind was last recorded for the site.
	 */
	public static function latest_recorded_at( $site_id, $kind ) {
		global $wpdb;
		$table = RW_Maint_DB::table( 'observations' );
		if ( ! RW_Maint_DB::table_exists( $table ) ) {
			return null;
		}
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT MAX(recorded_at) FROM {$table} WHERE portal_site_id = %d AND kind = %s", (int) $site_id, (string) $kind ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name from RW_Maint_DB::table().

		return is_string( $value ) && '' !== $value ? (int) strtotime( $value . ' UTC' ) : null;
	}

	/* --------------------------------------------------------------------
	 * Rollups and retention
	 * ------------------------------------------------------------------ */

	/**
	 * Hourly job: roll up every complete hour not rolled up yet (up to a
	 * week back), then drop expired rows.
	 *
	 * @return void
	 */
	public static function run_daily() {
		self::rollup_pending( time() );
		self::purge_expired( time() );
	}

	/**
	 * @param int $now Time.
	 * @return int Hours written.
	 */
	public static function rollup_pending( $now ) {
		global $wpdb;
		$obs     = RW_Maint_DB::table( 'observations' );
		$rollups = RW_Maint_DB::table( 'rollups' );
		if ( ! RW_Maint_DB::table_exists( $obs ) || ! RW_Maint_DB::table_exists( $rollups ) ) {
			return 0;
		}
		$to      = (int) ( floor( (int) $now / 3600 ) * 3600 );
		$floor   = $to - self::CATCH_UP_DAYS * DAY_IN_SECONDS;
		$written = 0;

		foreach ( array( 'uptime', 'uptime_check' ) as $kind ) {
			$written += self::rollup_kind( $kind, $to, $floor );
		}

		return $written;
	}

	/**
	 * Roll up one sample kind (our read-model samples, or our own checks).
	 *
	 * @param string $kind  uptime or uptime_check.
	 * @param int    $to    End (on an hour).
	 * @param int    $floor Earliest hour.
	 * @return int Hours written.
	 */
	private static function rollup_kind( $kind, $to, $floor ) {
		global $wpdb;
		$obs     = RW_Maint_DB::table( 'observations' );
		$rollups = RW_Maint_DB::table( 'rollups' );
		$written = 0;
		$sites   = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT portal_site_id FROM {$obs} WHERE kind = %s", $kind ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name from RW_Maint_DB::table().
		foreach ( (array) $sites as $site_id ) {
			$site_id = (int) $site_id;
			$last    = $wpdb->get_var( $wpdb->prepare( "SELECT MAX(hour_start) FROM {$rollups} WHERE portal_site_id = %d AND kind = %s", $site_id, $kind ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name from RW_Maint_DB::table().
			$from    = is_string( $last ) && '' !== $last ? (int) strtotime( $last . ' UTC' ) + 3600 : $floor;
			$from    = max( $from, $floor );
			if ( $from >= $to ) {
				continue;
			}
			$rows    = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT state, recorded_at FROM {$obs} WHERE portal_site_id = %d AND kind = %s AND recorded_at >= %s AND recorded_at < %s ORDER BY recorded_at ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from RW_Maint_DB::table().
					$site_id,
					$kind,
					gmdate( 'Y-m-d H:i:s', $from - self::GAP_CAP ),
					gmdate( 'Y-m-d H:i:s', $to )
				),
				ARRAY_A
			);
			$samples = array();
			foreach ( (array) $rows as $r ) {
				$samples[] = array( 't' => (int) strtotime( $r['recorded_at'] . ' UTC' ), 'state' => (string) $r['state'] );
			}
			foreach ( self::rollup( $samples, $from, $to ) as $hour => $secs ) {
				$wpdb->replace(
					$rollups,
					array(
						'portal_site_id' => $site_id,
						'kind'           => $kind,
						'hour_start'     => gmdate( 'Y-m-d H:i:s', $hour ),
						'up_s'           => $secs['up'],
						'down_s'         => $secs['down'],
						'unknown_s'      => $secs['unknown'],
						'unmonitored_s'  => $secs['unmonitored'],
					),
					array( '%d', '%s', '%s', '%d', '%d', '%d', '%d' )
				);
				++$written;
			}
		}

		return $written;
	}

	/**
	 * @param int $now Time.
	 * @return void
	 */
	public static function purge_expired( $now ) {
		global $wpdb;
		$obs     = RW_Maint_DB::table( 'observations' );
		$rollups = RW_Maint_DB::table( 'rollups' );
		if ( RW_Maint_DB::table_exists( $obs ) ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$obs} WHERE recorded_at < %s LIMIT 5000", gmdate( 'Y-m-d H:i:s', (int) $now - self::RAW_DAYS * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name from RW_Maint_DB::table().
		}
		if ( RW_Maint_DB::table_exists( $rollups ) ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$rollups} WHERE hour_start < %s LIMIT 5000", gmdate( 'Y-m-d H:i:s', (int) $now - self::ROLLUP_DAYS * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name from RW_Maint_DB::table().
		}
	}

	/**
	 * Uptime for a site over [$from, $to) from the stored rollups.
	 *
	 * @param int $site_id Portal site.
	 * @param int $from    Start (Unix, on an hour).
	 * @param int $to      End (Unix, on an hour).
	 * @return array<string,mixed> uptime_summary() plus the period.
	 */
	public static function uptime_for( $site_id, $from, $to ) {
		global $wpdb;
		$rollups = RW_Maint_DB::table( 'rollups' );
		$hours   = array();
		if ( RW_Maint_DB::table_exists( $rollups ) ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT kind, hour_start, up_s, down_s, unknown_s, unmonitored_s FROM {$rollups} WHERE portal_site_id = %d AND kind IN ('uptime','uptime_check','uptime_mainwp') AND hour_start >= %s AND hour_start < %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from RW_Maint_DB::table().
					(int) $site_id,
					gmdate( 'Y-m-d H:i:s', (int) $from ),
					gmdate( 'Y-m-d H:i:s', (int) $to )
				),
				ARRAY_A
			);
			$by_kind = array();
			foreach ( (array) $rows as $r ) {
				$by_kind[ (int) strtotime( $r['hour_start'] . ' UTC' ) ][ (string) $r['kind'] ] = array(
					'up'          => (int) $r['up_s'],
					'down'        => (int) $r['down_s'],
					'unknown'     => (int) $r['unknown_s'],
					'unmonitored' => (int) $r['unmonitored_s'],
				);
			}
			foreach ( $by_kind as $hour => $kinds ) {
				$hours[ $hour ] = self::preferred_hour( $kinds );
			}
		}
		// Hours with no rollup row are unknown.
		for ( $h = (int) $from; $h < (int) $to; $h += 3600 ) {
			if ( ! isset( $hours[ $h ] ) ) {
				$hours[ $h ] = array( 'up' => 0, 'down' => 0, 'unknown' => 3600, 'unmonitored' => 0 );
			}
		}

		return array_merge(
			array(
				'from' => gmdate( 'Y-m-d\TH:i:s\Z', (int) $from ),
				'to'   => gmdate( 'Y-m-d\TH:i:s\Z', (int) $to ),
			),
			self::uptime_summary( $hours )
		);
	}

	/**
	 * Pick one source for an hour: our own checks, then MainWP's hourly
	 * stats, then our read-model samples. A source that saw nothing (no
	 * up or down time) gives way to the next one.
	 *
	 * @param array<string,array<string,int>> $kinds kind => seconds per state.
	 * @return array<string,int>
	 */
	public static function preferred_hour( array $kinds ) {
		foreach ( array( 'uptime_check', 'uptime_mainwp', 'uptime' ) as $kind ) {
			if ( isset( $kinds[ $kind ] ) && $kinds[ $kind ]['up'] + $kinds[ $kind ]['down'] > 0 ) {
				return $kinds[ $kind ];
			}
		}
		foreach ( array( 'uptime_check', 'uptime_mainwp', 'uptime' ) as $kind ) {
			if ( isset( $kinds[ $kind ] ) ) {
				return $kinds[ $kind ];
			}
		}

		return array( 'up' => 0, 'down' => 0, 'unknown' => 3600, 'unmonitored' => 0 );
	}

	/**
	 * Drop a purged site's history.
	 *
	 * @param mixed $site Bridge site row (object).
	 * @return void
	 */
	public static function forget( $site ) {
		global $wpdb;
		$row = is_object( $site ) ? get_object_vars( $site ) : array();
		if ( empty( $row['portal_site_id'] ) ) {
			return;
		}
		foreach ( array( 'observations', 'rollups' ) as $suffix ) {
			$table = RW_Maint_DB::table( $suffix );
			if ( RW_Maint_DB::table_exists( $table ) ) {
				$wpdb->delete( $table, array( 'portal_site_id' => (int) $row['portal_site_id'] ), array( '%d' ) );
			}
		}
	}
}
