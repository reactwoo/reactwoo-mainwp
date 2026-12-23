<?php
/**
 * Monitoring health for one site (Connect P3-09, health.v1).
 *
 * What our own Phase 3 checks know about a site, for My Account and
 * reports: confirmed uptime (P3-03), the last offsite backup (P3-05), the
 * last restore drill (P3-06) and open vulnerabilities (P3-07). Each part has
 * a time and a stale flag. A part with no data says "unknown"; a part whose
 * data is too old says so. Nothing here reads as healthy without a recent
 * result behind it.
 *
 * Added to the hub's site status response as "monitoring".
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Maint_Health {

	const SCHEMA          = 'maint.health/v1';
	const UPTIME_STALE    = 900;     // Three missed five-minute checks.
	const BACKUP_STALE    = 172800;  // No backup for two days.
	const DRILL_STALE     = 3888000; // 45 days: drills run every 30.
	const MAX_VULN_ITEMS  = 10;

	/**
	 * Gather the inputs for a site and build its health.
	 *
	 * @param int $site_id Portal site id.
	 * @param int $now     Time.
	 * @return array<string,mixed>
	 */
	public static function for_site( $site_id, $now = 0 ) {
		$site_id = (int) $site_id;
		$now     = $now > 0 ? (int) $now : time();
		$states  = get_option( 'rw_maint_uptime_state', array() );
		$vulns   = class_exists( 'RW_Maint_Vulnerabilities' );

		return self::build(
			array(
				'checks_enabled' => class_exists( 'RW_Maint_Uptime_Checks' ) && RW_Maint_Uptime_Checks::enabled(),
				'uptime_state'   => is_array( $states ) && isset( $states[ $site_id ] ) && is_array( $states[ $site_id ] ) ? $states[ $site_id ] : null,
				'window'         => class_exists( 'RW_Maint_Windows' ) ? RW_Maint_Windows::active( $site_id, $now ) : null,
				'backup'         => class_exists( 'RW_Maint_Observations' ) ? RW_Maint_Observations::latest_row( $site_id, 'backup' ) : null,
				'drill'          => class_exists( 'RW_Maint_Observations' ) ? RW_Maint_Observations::latest_row( $site_id, 'restore_drill' ) : null,
				'vuln_findings'    => $vulns ? RW_Maint_Vulnerabilities::for_site( $site_id ) : null,
				'vuln_check'       => $vulns ? RW_Maint_Vulnerabilities::last_check() : null,
				'vuln_inventory'   => $vulns ? RW_Maint_Vulnerabilities::site_inventory( $site_id ) : null,
				'vuln_unassessed'  => $vulns ? RW_Maint_Vulnerabilities::site_unassessed( $site_id ) : null,
			),
			$now
		);
	}

	/**
	 * Build health.v1 from its inputs. Pure.
	 *
	 * @param array<string,mixed> $in  Inputs (see for_site()).
	 * @param int                 $now Time.
	 * @return array<string,mixed>
	 */
	public static function build( array $in, $now ) {
		$now = (int) $now;

		return array(
			'schema'          => self::SCHEMA,
			'generated_at'    => self::iso( $now ),
			'uptime'          => self::uptime( $in, $now ),
			'backup'          => self::backup( isset( $in['backup'] ) && is_array( $in['backup'] ) ? $in['backup'] : null, $now ),
			'drill'           => self::drill( isset( $in['drill'] ) && is_array( $in['drill'] ) ? $in['drill'] : null, $now ),
			'vulnerabilities' => self::vulnerabilities( isset( $in['vuln_findings'] ) ? $in['vuln_findings'] : null, isset( $in['vuln_check'] ) && is_array( $in['vuln_check'] ) ? $in['vuln_check'] : null, isset( $in['vuln_inventory'] ) ? (string) $in['vuln_inventory'] : '', isset( $in['vuln_unassessed'] ) && is_numeric( $in['vuln_unassessed'] ) ? (int) $in['vuln_unassessed'] : null ),
		);
	}

	/**
	 * @param array<string,mixed> $in  Inputs.
	 * @param int                 $now Time.
	 * @return array<string,mixed>
	 */
	private static function uptime( array $in, $now ) {
		$out   = array(
			'state'       => 'unknown',
			'checked_at'  => null,
			'down_since'  => null,
			'stale'       => false,
			'unconfirmed' => false,
			'maintenance' => null,
		);
		$state = isset( $in['uptime_state'] ) && is_array( $in['uptime_state'] ) ? $in['uptime_state'] : null;
		if ( empty( $in['checks_enabled'] ) || null === $state || empty( $state['checked'] ) ) {
			return $out;
		}
		$checked           = (int) $state['checked'];
		$out['checked_at'] = self::iso( $checked );
		$status            = isset( $state['status'] ) ? (string) $state['status'] : '';
		if ( 'down' === $status ) {
			$out['state']      = 'down';
			$out['down_since'] = ! empty( $state['down_since'] ) ? self::iso( (int) $state['down_since'] ) : null;
		} elseif ( 'up' === $status || 'suspect' === $status ) {
			// One failed check is not an outage yet; it is re-checked in five minutes.
			$out['state']       = 'up';
			$out['unconfirmed'] = 'suspect' === $status;
		}
		if ( $now - $checked > self::UPTIME_STALE ) {
			$out['state'] = 'stale';
			$out['stale'] = true;
		}
		$w = isset( $in['window'] ) && is_array( $in['window'] ) ? $in['window'] : null;
		if ( null !== $w ) {
			$out['maintenance'] = array(
				'reason'  => substr( (string) $w['reason'], 0, 120 ),
				'ends_at' => self::iso( (int) $w['end'] ),
			);
		}

		return $out;
	}

	/**
	 * @param array<string,mixed>|null $row Latest backup observation.
	 * @param int                      $now Time.
	 * @return array<string,mixed>
	 */
	private static function backup( $row, $now ) {
		$out = array(
			'state'   => 'unknown',
			'last_at' => null,
			'source'  => null,
			'stale'   => false,
		);
		if ( null === $row ) {
			return $out;
		}
		$at            = ! empty( $row['observed_at'] ) ? (int) $row['observed_at'] : (int) $row['recorded_at'];
		$out['last_at'] = $at > 0 ? self::iso( $at ) : null;
		$out['source']  = isset( $row['source'] ) ? substr( (string) $row['source'], 0, 40 ) : null;
		$state          = isset( $row['state'] ) ? (string) $row['state'] : '';
		$out['state']   = in_array( $state, array( 'ok', 'failed', 'warning' ), true ) ? $state : 'unknown';
		if ( $at <= 0 || $now - $at > self::BACKUP_STALE ) {
			$out['stale'] = true;
		}

		return $out;
	}

	/**
	 * @param array<string,mixed>|null $row Latest restore drill observation.
	 * @param int                      $now Time.
	 * @return array<string,mixed>
	 */
	private static function drill( $row, $now ) {
		$out = array(
			'state'   => 'unknown',
			'last_at' => null,
			'stale'   => false,
		);
		if ( null === $row ) {
			return $out;
		}
		$at             = (int) $row['recorded_at'];
		$out['last_at'] = $at > 0 ? self::iso( $at ) : null;
		$state          = isset( $row['state'] ) ? (string) $row['state'] : '';
		$out['state']   = in_array( $state, array( 'pass', 'fail', 'skipped' ), true ) ? $state : 'unknown';
		if ( $at <= 0 || $now - $at > self::DRILL_STALE ) {
			$out['stale'] = true;
		}

		return $out;
	}

	/**
	 * Open findings for the site. "clear" only when the last complete check
	 * is current and found nothing; known findings are listed even when the
	 * check is out of date.
	 *
	 * @param mixed                    $findings RW_Maint_Vulnerabilities::for_site().
	 * @param array<string,mixed>|null $check    RW_Maint_Vulnerabilities::last_check().
	 * @param string                   $inv      RW_Maint_Vulnerabilities::site_inventory(): any
	 *                                           state but complete makes the result stale (H1),
	 *                                           so it is never "clear". '' is not known (older data).
	 * @param int|null                 $unassessed Must-use plugins not assessed (S1/S1b).
	 * @return array<string,mixed>
	 */
	private static function vulnerabilities( $findings, $check, $inv = '', $unassessed = null ) {
		$out = array(
			'state'      => 'unknown',
			'open'       => null,
			'high'       => null,
			'checked_at' => null,
			'stale'      => false,
			'items'      => array(),
		);
		if ( ! is_array( $findings ) || null === $check || empty( $check['checked_at'] ) ) {
			return $out;
		}
		$items = array();
		$high  = 0;
		foreach ( $findings as $f ) {
			if ( ! is_array( $f ) ) {
				continue;
			}
			$score = isset( $f['score'] ) && is_numeric( $f['score'] ) ? (float) $f['score'] : null;
			if ( null !== $score && $score >= 7.0 ) {
				++$high;
			}
			$items[] = array(
				'component' => substr( trim( ( isset( $f['type'] ) ? (string) $f['type'] : '' ) . ' ' . ( isset( $f['slug'] ) ? (string) $f['slug'] : '' ) . ' ' . ( isset( $f['version'] ) ? (string) $f['version'] : '' ) ), 0, 120 ),
				'title'     => substr( isset( $f['title'] ) ? (string) $f['title'] : '', 0, 160 ),
				'cvss'      => $score,
				'rating'    => isset( $f['rating'] ) ? substr( (string) $f['rating'], 0, 16 ) : '',
				'fixed_in'  => isset( $f['fixed_in'] ) ? substr( (string) $f['fixed_in'], 0, 40 ) : '',
				'cve'       => isset( $f['cve'] ) ? substr( (string) $f['cve'], 0, 24 ) : '',
			);
		}
		// High and critical first, then those not scored yet (H3: severity
		// unknown, so they are not pushed below known low scores and cut off),
		// then the rest by score.
		$rank = static function ( $i ) {
			return null === $i['cvss'] ? 1 : ( $i['cvss'] >= 7.0 ? 2 : 0 );
		};
		usort(
			$items,
			static function ( $a, $b ) use ( $rank ) {
				$by_rank = $rank( $b ) <=> $rank( $a );

				return 0 !== $by_rank ? $by_rank : ( null === $b['cvss'] ? -1 : $b['cvss'] ) <=> ( null === $a['cvss'] ? -1 : $a['cvss'] );
			}
		);
		$out['open']       = count( $items );
		$out['high']       = $high;
		$out['items']      = array_slice( $items, 0, self::MAX_VULN_ITEMS );
		$out['checked_at'] = self::iso( (int) $check['checked_at'] );
		$out['stale']      = empty( $check['current'] ) || ( '' !== $inv && 'complete' !== $inv );
		if ( null !== $unassessed ) {
			$out['unassessed'] = max( 0, (int) $unassessed ); // S1/S1b: must-use plugins that cannot be matched.
		}
		if ( $out['open'] > 0 ) {
			$out['state'] = 'found';
		} elseif ( ! $out['stale'] ) {
			$out['state'] = 'clear';
		}

		return $out;
	}

	/**
	 * @param int $t Unix time.
	 * @return string
	 */
	private static function iso( $t ) {
		return gmdate( 'Y-m-d\TH:i:s\Z', (int) $t );
	}
}
