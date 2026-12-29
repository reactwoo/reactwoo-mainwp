<?php
/**
 * Monthly report figures for one site (Connect P3-08).
 *
 * The portal asks the hub for one period (a calendar month in the
 * customer's time zone) and adds what it knows itself (completed Flow
 * tickets, next steps, branding) to make report.v1.
 *
 * Every section says where its figures came from and when they were
 * measured. A section with no data says "unknown" or "not_measured"; it is
 * never filled in. Raw observations are kept RAW_DAYS (35 days), so a period
 * that starts earlier than that has partial backup, outage and
 * vulnerability history, and says so. Uptime uses hourly rollups, kept 13
 * months.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Maint_Report {

	const SCHEMA     = 'maint.report-data/v1';
	const MAX_DAYS   = 32;
	const MAX_ITEMS  = 20;

	/**
	 * Figures for a site and period, from stored observations.
	 *
	 * @param int $site_id Portal site id.
	 * @param int $from    Period start (Unix).
	 * @param int $to      Period end (Unix, exclusive).
	 * @param int $now     Time.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function for_site( $site_id, $from, $to, $now = 0 ) {
		$now  = $now > 0 ? (int) $now : time();
		$from = (int) $from - ( (int) $from % 3600 );
		$to   = min( (int) $to - ( (int) $to % 3600 ), $now - ( $now % 3600 ) );
		if ( $to <= $from || $to - $from > self::MAX_DAYS * 86400 ) {
			return new WP_Error( 'rw_maint_report_period', 'The report period must be up to 32 days and not in the future.', array( 'status' => 400 ) );
		}
		$site_id = (int) $site_id;
		$open    = null;
		if ( $now - $to < 2 * 3600 && class_exists( 'RW_Maint_Vulnerabilities' ) ) {
			$findings = RW_Maint_Vulnerabilities::for_site( $site_id );
			$open     = is_array( $findings ) ? count( $findings ) : null;
		}

		return self::assemble(
			array(
				'from'        => $from,
				'to'          => $to,
				'now'         => $now,
				'uptime'      => RW_Maint_Observations::uptime_for( $site_id, $from, $to ),
				'rows'        => self::rows( $site_id, $from, $to ),
				'drill'       => self::last_before( $site_id, 'restore_drill', $to ),
				'backup_ok'   => self::last_backup_ok( $site_id, $to ),
				'open_now'    => $open,
				'checks_seen' => self::kinds_seen( $site_id, $from, $to ),
			)
		);
	}

	/**
	 * Build the figures. Pure.
	 *
	 * @param array<string,mixed> $in from, to, now, uptime (uptime_for()), rows (observations in the period),
	 *                                drill (latest drill before the end), backup_ok (latest good backup time),
	 *                                open_now (open findings when the period ends now, else null),
	 *                                checks_seen (kinds with rollups in the period).
	 * @return array<string,mixed>
	 */
	public static function assemble( array $in ) {
		$from    = (int) $in['from'];
		$to      = (int) $in['to'];
		$now     = (int) $in['now'];
		$partial = $from < $now - RW_Maint_Observations::RAW_DAYS * 86400;
		$rows    = isset( $in['rows'] ) && is_array( $in['rows'] ) ? $in['rows'] : array();
		$by_kind = array();
		foreach ( $rows as $r ) {
			$by_kind[ (string) $r['kind'] ][] = $r;
		}

		return array(
			'schema'          => self::SCHEMA,
			'period'          => array(
				'from' => self::iso( $from ),
				'to'   => self::iso( $to ),
			),
			'generated_at'    => self::iso( $now ),
			'history'         => array(
				'partial' => $partial,
				'note'    => $partial ? 'Detailed history is kept for 35 days, so backups, outages and vulnerabilities for this period may be incomplete. Uptime is kept for 13 months.' : '',
			),
			'uptime'          => self::uptime( isset( $in['uptime'] ) && is_array( $in['uptime'] ) ? $in['uptime'] : array(), isset( $by_kind['uptime_event'] ) ? $by_kind['uptime_event'] : array(), $to, $in ),
			'backups'         => self::backups( isset( $by_kind['backup'] ) ? $by_kind['backup'] : array(), isset( $in['backup_ok'] ) ? (int) $in['backup_ok'] : 0, $to, $partial ),
			'drill'           => self::drill( isset( $in['drill'] ) && is_array( $in['drill'] ) ? $in['drill'] : null, $to ),
			'vulnerabilities' => self::vulnerabilities( isset( $by_kind['vuln'] ) ? $by_kind['vuln'] : array(), array_key_exists( 'open_now', $in ) ? $in['open_now'] : null, $to, $partial ),
			'updates'         => array(
				'state' => 'not_measured',
				'note'  => 'Updates applied are not recorded in reports yet.',
			),
			'performance'     => array(
				'state' => 'not_measured',
				'note'  => 'Speed tests are not part of reports yet.',
			),
		);
	}

	/**
	 * @param array<string,mixed>            $u      uptime_for().
	 * @param array<int,array<string,mixed>> $events uptime_event rows.
	 * @param int                            $to     Period end.
	 * @param array<string,mixed>            $in     Inputs.
	 * @return array<string,mixed>
	 */
	private static function uptime( array $u, array $events, $to, array $in ) {
		$period  = isset( $u['period_s'] ) ? (int) $u['period_s'] : 0;
		$known   = ( isset( $u['up_s'] ) ? (int) $u['up_s'] : 0 ) + ( isset( $u['down_s'] ) ? (int) $u['down_s'] : 0 );
		$seen    = isset( $in['checks_seen'] ) && is_array( $in['checks_seen'] ) ? $in['checks_seen'] : array();
		$sources = array();
		if ( in_array( 'uptime_check', $seen, true ) ) {
			$sources[] = 'uptime checks (every 5 minutes)'; // No ReactWoo attribution in agency reports (Decision 5).
		}
		if ( in_array( 'uptime_mainwp', $seen, true ) || in_array( 'uptime', $seen, true ) ) {
			$sources[] = 'hub monitoring';
		}
		$outages = array();
		$recover = array();
		foreach ( $events as $e ) {
			if ( 'recovered' === $e['state'] ) {
				$recover[] = $e;
			}
		}
		foreach ( $events as $e ) {
			if ( 'down' !== $e['state'] || count( $outages ) >= self::MAX_ITEMS ) {
				continue;
			}
			$start = (int) ( $e['observed_at'] > 0 ? $e['observed_at'] : $e['recorded_at'] );
			$end   = null;
			foreach ( $recover as $r ) {
				if ( (int) $r['recorded_at'] >= (int) $e['recorded_at'] ) {
					$end = (int) $r['recorded_at'];
					break;
				}
			}
			$outages[] = array(
				'started_at' => self::iso( $start ),
				'ended_at'   => null === $end ? null : self::iso( $end ),
				'minutes'    => null === $end ? null : (int) round( ( $end - $start ) / 60 ),
			);
		}

		return array(
			'state'           => $known > 0 ? 'measured' : 'unknown',
			'uptime_pct'      => isset( $u['uptime_pct'] ) && null !== $u['uptime_pct'] ? (float) $u['uptime_pct'] : null,
			'coverage_pct'    => isset( $u['coverage_pct'] ) ? (float) $u['coverage_pct'] : 0.0,
			'down_minutes'    => (int) round( ( isset( $u['down_s'] ) ? (int) $u['down_s'] : 0 ) / 60 ),
			'unknown_minutes' => (int) round( max( 0, $period - $known ) / 60 ),
			'outages'         => $outages,
			'source'          => array() !== $sources ? implode( ' and ', $sources ) : 'none',
			'measured_at'     => self::iso( $to ),
		);
	}

	/**
	 * @param array<int,array<string,mixed>> $rows    backup rows in the period.
	 * @param int                            $last_ok Latest good backup before the end.
	 * @param int                            $to      Period end.
	 * @param bool                           $partial History incomplete.
	 * @return array<string,mixed>
	 */
	private static function backups( array $rows, $last_ok, $to, $partial ) {
		$ok      = 0;
		$failed  = 0;
		$seen    = array();
		$sources = array();
		foreach ( $rows as $r ) {
			$at = (int) ( $r['observed_at'] > 0 ? $r['observed_at'] : $r['recorded_at'] );
			// The hub records a backup each time it sees it; count each backup once.
			$key = $at . '|' . $r['state'];
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			if ( 'ok' === $r['state'] ) {
				++$ok;
			} elseif ( 'failed' === $r['state'] ) {
				++$failed;
			}
			$sources[ (string) $r['source'] ] = true;
		}
		$state = $ok + $failed > 0 ? ( $partial ? 'partial' : 'measured' ) : ( $last_ok > 0 ? 'measured' : 'unknown' );

		return array(
			'state'           => $state,
			'successful'      => $ok + $failed > 0 || $last_ok > 0 ? $ok : null,
			'failed'          => $ok + $failed > 0 || $last_ok > 0 ? $failed : null,
			'last_success_at' => $last_ok > 0 ? self::iso( $last_ok ) : null,
			'source'          => array() !== $sources ? implode( ', ', array_keys( $sources ) ) : 'none',
			'measured_at'     => self::iso( $to ),
		);
	}

	/**
	 * @param array<string,mixed>|null $row Latest drill before the end.
	 * @param int                      $to  Period end.
	 * @return array<string,mixed>
	 */
	private static function drill( $row, $to ) {
		if ( null === $row ) {
			return array(
				'state'       => 'none',
				'at'          => null,
				'source'      => 'restore drills',
				'measured_at' => self::iso( $to ),
			);
		}
		$state = in_array( $row['state'], array( 'pass', 'fail', 'skipped' ), true ) ? (string) $row['state'] : 'none';

		return array(
			'state'       => $state,
			'at'          => self::iso( (int) $row['recorded_at'] ),
			'source'      => 'restore drills',
			'measured_at' => self::iso( $to ),
		);
	}

	/**
	 * @param array<int,array<string,mixed>> $rows     vuln rows in the period.
	 * @param int|null                       $open_now Open findings now, or null.
	 * @param int                            $to       Period end.
	 * @param bool                           $partial  History incomplete.
	 * @return array<string,mixed>
	 */
	private static function vulnerabilities( array $rows, $open_now, $to, $partial ) {
		$found    = array();
		$resolved = array();
		foreach ( $rows as $r ) {
			$item = array(
				'title' => substr( (string) $r['detail'], 0, 191 ),
				'cvss'  => isset( $r['value_num'] ) && is_numeric( $r['value_num'] ) ? (float) $r['value_num'] : null,
				'at'    => self::iso( (int) $r['recorded_at'] ),
			);
			if ( 'found' === $r['state'] && count( $found ) < self::MAX_ITEMS ) {
				$found[] = $item;
			} elseif ( 'resolved' === $r['state'] && count( $resolved ) < self::MAX_ITEMS ) {
				$resolved[] = $item;
			}
		}

		return array(
			'state'       => $partial ? 'partial' : 'measured',
			'found'       => $found,
			'resolved'    => $resolved,
			'open_now'    => null === $open_now ? null : (int) $open_now,
			'source'      => 'Wordfence Intelligence',
			'measured_at' => self::iso( $to ),
		);
	}

	/**
	 * Observations of the report kinds in the period, oldest first.
	 *
	 * @param int $site_id Site.
	 * @param int $from    Start.
	 * @param int $to      End.
	 * @return array<int,array<string,mixed>>
	 */
	private static function rows( $site_id, $from, $to ) {
		global $wpdb;
		$table = RW_Maint_DB::table( 'observations' );
		if ( ! RW_Maint_DB::table_exists( $table ) ) {
			return array();
		}
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT kind, state, source, detail, value_num, observed_at, recorded_at FROM {$table} WHERE portal_site_id = %d AND kind IN ('backup','vuln','uptime_event') AND recorded_at >= %s AND recorded_at < %s ORDER BY id ASC LIMIT 5000", (int) $site_id, gmdate( 'Y-m-d H:i:s', (int) $from ), gmdate( 'Y-m-d H:i:s', (int) $to ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name from RW_Maint_DB::table().
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[] = array(
				'kind'        => (string) $r['kind'],
				'state'       => (string) $r['state'],
				'source'      => (string) $r['source'],
				'detail'      => (string) $r['detail'],
				'value_num'   => null === $r['value_num'] ? null : (float) $r['value_num'],
				'observed_at' => ! empty( $r['observed_at'] ) ? (int) strtotime( $r['observed_at'] . ' UTC' ) : 0,
				'recorded_at' => (int) strtotime( $r['recorded_at'] . ' UTC' ),
			);
		}

		return $out;
	}

	/**
	 * @param int    $site_id Site.
	 * @param string $kind    Kind.
	 * @param int    $to      Before this time.
	 * @return array{state:string,recorded_at:int}|null
	 */
	private static function last_before( $site_id, $kind, $to ) {
		global $wpdb;
		$table = RW_Maint_DB::table( 'observations' );
		if ( ! RW_Maint_DB::table_exists( $table ) ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT state, recorded_at FROM {$table} WHERE portal_site_id = %d AND kind = %s AND recorded_at < %s ORDER BY id DESC LIMIT 1", (int) $site_id, (string) $kind, gmdate( 'Y-m-d H:i:s', (int) $to ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name from RW_Maint_DB::table().

		return is_array( $row ) ? array( 'state' => (string) $row['state'], 'recorded_at' => (int) strtotime( $row['recorded_at'] . ' UTC' ) ) : null;
	}

	/**
	 * @param int $site_id Site.
	 * @param int $to      Before this time.
	 * @return int Unix time of the latest good backup, or 0.
	 */
	private static function last_backup_ok( $site_id, $to ) {
		global $wpdb;
		$table = RW_Maint_DB::table( 'observations' );
		if ( ! RW_Maint_DB::table_exists( $table ) ) {
			return 0;
		}
		$at = $wpdb->get_var( $wpdb->prepare( "SELECT observed_at FROM {$table} WHERE portal_site_id = %d AND kind = 'backup' AND state = 'ok' AND observed_at IS NOT NULL AND observed_at < %s ORDER BY observed_at DESC LIMIT 1", (int) $site_id, gmdate( 'Y-m-d H:i:s', (int) $to ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name from RW_Maint_DB::table().

		return $at ? (int) strtotime( $at . ' UTC' ) : 0;
	}

	/**
	 * Which uptime sources have hourly rollups in the period.
	 *
	 * @param int $site_id Site.
	 * @param int $from    Start.
	 * @param int $to      End.
	 * @return array<int,string>
	 */
	private static function kinds_seen( $site_id, $from, $to ) {
		global $wpdb;
		$table = RW_Maint_DB::table( 'rollups' );
		if ( ! RW_Maint_DB::table_exists( $table ) ) {
			return array();
		}
		$kinds = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT kind FROM {$table} WHERE portal_site_id = %d AND hour_start >= %s AND hour_start < %s AND up_s + down_s > 0", (int) $site_id, gmdate( 'Y-m-d H:i:s', (int) $from ), gmdate( 'Y-m-d H:i:s', (int) $to ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name from RW_Maint_DB::table().

		return array_map( 'strval', (array) $kinds );
	}

	/**
	 * @param int $t Unix time.
	 * @return string
	 */
	private static function iso( $t ) {
		return gmdate( 'Y-m-d\TH:i:s\Z', (int) $t );
	}
}
