<?php
/**
 * Maintenance events into Flow incidents (ReactWoo Connect P2-10).
 *
 * Watches read-model changes (P2-07) and turns real transitions into
 * maint.event/v1 events, sent to the portal over the signed hub channel,
 * where they become ReactWoo Flow incidents. Each event carries a dedupe
 * key, so a resend never files a second incident.
 *
 * Events: monitor_down, backup_failed, backup_overdue, hub_lost_contact.
 * The first read of a site only sets the baseline (no events), so turning
 * this on does not flood Flow with old problems. If the portal cannot be
 * reached, events wait in a small outbox and are retried on the next poll.
 *
 * @package ReactWoo_Maint_Bridge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Maint_Events {

	const SCHEMA     = 'maint.event/v1';
	const ROUTE      = '/reactwoo/v1/hub/events';
	const OUTBOX     = 'rw_maint_event_outbox';
	const OUTBOX_MAX = 200;
	const FAILED     = array( 'failed', 'failure', 'error', 'errored' );

	public static function register() {
		add_action( 'rw_maint_read_model_changed', array( __CLASS__, 'on_change' ), 10, 3 );
		add_action( RW_Maint_Read_Model::HOOK, array( __CLASS__, 'run_flush' ), 20 );
	}

	/**
	 * @param object                   $site     Bridge site row.
	 * @param array<string,mixed>|null $previous Previous summary.
	 * @param array<string,mixed>      $current  New summary.
	 * @return void
	 */
	public static function on_change( $site, $previous, $current ) {
		$events = self::detect( is_array( $previous ) ? $previous : null, is_array( $current ) ? $current : array() );
		foreach ( $events as $event ) {
			// With our own confirmed checks running (P3-03), MainWP's single
			// reading no longer raises "down" on its own.
			if ( 'monitor_down' === $event['type'] && class_exists( 'RW_Maint_Uptime_Checks' ) && RW_Maint_Uptime_Checks::enabled() ) {
				continue;
			}
			// Maintenance window (P3-04): we are working on the site.
			if ( 'monitor_down' === $event['type'] && class_exists( 'RW_Maint_Windows' ) && null !== RW_Maint_Windows::active( (int) $event['portal_site_id'] ) ) {
				continue;
			}
			self::send( $event );
		}
	}

	/**
	 * Events for a change. Pure: no storage, no network.
	 *
	 * @param array<string,mixed>|null $prev Previous summary, or null on the first read.
	 * @param array<string,mixed>      $cur  New summary.
	 * @return array<int,array<string,mixed>>
	 */
	public static function detect( $prev, array $cur ) {
		if ( null === $prev || empty( $cur['portal_site_id'] ) ) {
			return array();
		}
		$site = (int) $cur['portal_site_id'];
		$at   = isset( $cur['fetched_at'] ) ? (string) $cur['fetched_at'] : gmdate( 'Y-m-d\TH:i:s\Z' );
		$out  = array();

		$was_down = isset( $prev['uptime']['status'] ) && 'down' === $prev['uptime']['status'];
		if ( isset( $cur['uptime']['status'] ) && 'down' === $cur['uptime']['status'] && ! $was_down ) {
			$since = isset( $cur['uptime']['checked_at'] ) && is_string( $cur['uptime']['checked_at'] ) ? $cur['uptime']['checked_at'] : $at;
			$out[] = self::event( 'monitor_down', $site, $at, $since, array( 'checked_at' => $since ) );
		}

		$last_at     = isset( $cur['backups']['last_at'] ) ? $cur['backups']['last_at'] : null;
		$last_status = isset( $cur['backups']['last_status'] ) && is_string( $cur['backups']['last_status'] ) ? strtolower( $cur['backups']['last_status'] ) : '';
		$prev_at     = isset( $prev['backups']['last_at'] ) ? $prev['backups']['last_at'] : null;
		$prev_status = isset( $prev['backups']['last_status'] ) && is_string( $prev['backups']['last_status'] ) ? strtolower( $prev['backups']['last_status'] ) : '';
		if ( in_array( $last_status, self::FAILED, true ) && ( $last_at !== $prev_at || $last_status !== $prev_status ) ) {
			$out[] = self::event( 'backup_failed', $site, $at, (string) $last_at, array( 'backup_at' => $last_at ) );
		}

		$was_overdue = isset( $prev['backups']['overdue'] ) && true === $prev['backups']['overdue'];
		if ( isset( $cur['backups']['overdue'] ) && true === $cur['backups']['overdue'] && ! $was_overdue ) {
			$out[] = self::event( 'backup_overdue', $site, $at, null === $last_at ? 'none' : (string) $last_at, array( 'last_backup_at' => $last_at ) );
		}

		$was_unknown = isset( $prev['freshness'] ) && 'unknown' === $prev['freshness'];
		if ( isset( $cur['freshness'] ) && 'unknown' === $cur['freshness'] && ! $was_unknown ) {
			$synced = isset( $cur['source_synced_at'] ) ? $cur['source_synced_at'] : null;
			$out[]  = self::event( 'hub_lost_contact', $site, $at, null === $synced ? substr( $at, 0, 10 ) : (string) $synced, array( 'last_synced_at' => $synced ) );
		}

		return $out;
	}

	/**
	 * @param string              $type    Event type.
	 * @param int                 $site    Portal site.
	 * @param string              $at      When it was noticed.
	 * @param string              $marker  What makes this occurrence unique.
	 * @param array<string,mixed> $details Details.
	 * @return array<string,mixed>
	 */
	private static function event( $type, $site, $at, $marker, array $details ) {
		return array(
			'schema'         => self::SCHEMA,
			'type'           => $type,
			'portal_site_id' => $site,
			'occurred_at'    => $at,
			'dedupe_key'     => self::dedupe_key( $type, $site, $marker ),
			'details'        => $details,
		);
	}

	/**
	 * The dedupe key for an event type, site and marker.
	 *
	 * @param string $type   Event type.
	 * @param int    $site   Portal site.
	 * @param string $marker What makes this occurrence unique.
	 * @return string
	 */
	public static function dedupe_key( $type, $site, $marker ) {
		return 'hub:' . $type . ':' . (int) $site . ':' . substr( hash( 'sha256', (string) $marker ), 0, 16 );
	}

	/**
	 * Marker for a vulnerability alert. The first occurrence keeps the marker
	 * used since P3-07, so existing incidents keep their keys. A finding that
	 * comes back after it was resolved is a new occurrence with its own key,
	 * so Flow files new work instead of returning the closed incident (H2).
	 *
	 * @param array<string,mixed> $f          Finding.
	 * @param int                 $occurrence 1 for the first time.
	 * @return string
	 */
	public static function vuln_marker( array $f, $occurrence = 1 ) {
		$marker = (string) $f['vuln_id'] . '|' . $f['type'] . ':' . $f['slug'];

		return (int) $occurrence > 1 ? $marker . '|occurrence:' . (int) $occurrence : $marker;
	}

	/**
	 * A restore drill failed (P3-06). One incident per drill.
	 *
	 * @param int    $site   Portal site.
	 * @param string $job_id Drill job.
	 * @param string $reason Short reason.
	 * @return bool Delivered.
	 */
	public static function restore_drill_failed( $site, $job_id, $reason ) {
		return self::send( self::event( 'restore_drill_failed', (int) $site, gmdate( 'c' ), (string) $job_id, array( 'drill_job' => substr( (string) $job_id, 0, 40 ), 'reason' => substr( (string) $reason, 0, 180 ) ) ) );
	}

	/**
	 * Still down after RW_Maint_Uptime_Checks::NOTICE_AFTER (P3-04). The
	 * portal files no new incident for this; it may send the customer a
	 * "we're on it" notice (off by default). One per outage.
	 *
	 * @param int $site  Portal site.
	 * @param int $since Outage start.
	 * @param int $now   Time.
	 * @return bool Delivered.
	 */
	public static function still_down( $site, $since, $now ) {
		$at = gmdate( 'Y-m-d\TH:i:s\Z', (int) $since );

		return self::send( self::event( 'monitor_still_down', (int) $site, gmdate( 'Y-m-d\TH:i:s\Z', (int) $now ), 'still-' . $at, array( 'checked_at' => $at, 'down_minutes' => (int) floor( max( 0, (int) $now - (int) $since ) / 60 ) ) ) );
	}

	/**
	 * Downtime confirmed by two failed checks in a row (P3-03). One
	 * incident per outage: the outage start is the dedupe key.
	 *
	 * @param int $site  Portal site.
	 * @param int $since First failed check.
	 * @return bool Delivered.
	 */
	public static function confirmed_down( $site, $since ) {
		$at = gmdate( 'Y-m-d\TH:i:s\Z', (int) $since );

		return self::send( self::event( 'monitor_down', (int) $site, gmdate( 'Y-m-d\TH:i:s\Z' ), 'confirmed-' . $at, array( 'checked_at' => $at ) ) );
	}

	/**
	 * A high or critical vulnerability on a site (P3-07). One incident per
	 * site, vulnerability and component, and per occurrence (H2): a finding
	 * that returns after it was resolved carries the occurrence number and
	 * the previous occurrence's key, so the portal can link the two.
	 *
	 * @param array<string,mixed> $f          Finding.
	 * @param int                 $occurrence 1 for the first time.
	 * @param string              $previous   Dedupe key of the previous occurrence.
	 * @return bool Delivered.
	 */
	public static function vuln_found( array $f, $occurrence = 1, $previous = '' ) {
		$details = array(
			'component' => substr( $f['type'] . ' ' . $f['slug'] . ' ' . $f['version'], 0, 120 ),
			'title'     => substr( (string) $f['title'], 0, 160 ),
			'cvss'      => null === $f['score'] ? null : (float) $f['score'],
			'rating'    => isset( $f['rating'] ) ? substr( (string) $f['rating'], 0, 16 ) : '',
			'fixed_in'  => (string) $f['fixed_in'],
			'cve'       => substr( (string) $f['cve'], 0, 24 ),
		);

		return self::send( self::vuln_event( 'vuln_found', $f, $details, $occurrence, $previous ) );
	}

	/**
	 * A vulnerability with no CVSS score (H3). Its severity is unknown, so it
	 * is neither ignored nor treated as critical: it files one medium-priority
	 * item for a person to review. One per site, vulnerability and component,
	 * and per occurrence, like vuln_found but with its own key.
	 *
	 * @param array<string,mixed> $f          Finding.
	 * @param int                 $occurrence 1 for the first time.
	 * @param string              $previous   Dedupe key of the previous occurrence.
	 * @return bool Delivered.
	 */
	public static function vuln_needs_review( array $f, $occurrence = 1, $previous = '' ) {
		$details = array(
			'component' => substr( $f['type'] . ' ' . $f['slug'] . ' ' . $f['version'], 0, 120 ),
			'title'     => substr( (string) $f['title'], 0, 160 ),
			'cvss'      => null,
			'fixed_in'  => (string) $f['fixed_in'],
			'cve'       => substr( (string) $f['cve'], 0, 24 ),
		);

		return self::send( self::vuln_event( 'vuln_needs_review', $f, $details, $occurrence, $previous ) );
	}

	/**
	 * @param string              $type       vuln_found or vuln_needs_review.
	 * @param array<string,mixed> $f          Finding.
	 * @param array<string,mixed> $details    Details.
	 * @param int                 $occurrence Occurrence.
	 * @param string              $previous   Previous key (same type and site only).
	 * @return array<string,mixed>
	 */
	private static function vuln_event( $type, array $f, array $details, $occurrence, $previous ) {
		if ( (int) $occurrence > 1 ) {
			$details['occurrence'] = (int) $occurrence;
			if ( 1 === preg_match( '/^hub:' . $type . ':' . (int) $f['site'] . ':[0-9a-f]{16}$/', (string) $previous ) ) {
				$details['previous_dedupe_key'] = (string) $previous;
			}
		}
		$marker = self::vuln_marker( $f, $occurrence );

		return self::event( $type, (int) $f['site'], gmdate( 'c' ), 'vuln_needs_review' === $type ? 'review|' . $marker : $marker, $details );
	}

	/**
	 * Send now; keep it in the outbox if the portal is not reachable.
	 *
	 * @param array<string,mixed> $event Event.
	 * @return bool Delivered.
	 */
	public static function send( array $event ) {
		$result = call_user_func( apply_filters( 'rw_maint_events_post', array( 'RW_Maint_Portal_Client', 'signed_post' ) ), self::ROUTE, $event );
		$ok     = ! is_wp_error( $result ) && is_array( $result ) && ! empty( $result['received'] );

		if ( ! $ok ) {
			$box                          = get_option( self::OUTBOX, array() );
			$box                          = is_array( $box ) ? $box : array();
			$box[ $event['dedupe_key'] ] = $event;
			if ( count( $box ) > self::OUTBOX_MAX ) {
				$box = array_slice( $box, -self::OUTBOX_MAX, null, true );
			}
			update_option( self::OUTBOX, $box, false );
		}

		if ( class_exists( 'RW_Maint_Audit' ) ) {
			RW_Maint_Audit::log(
				$ok ? 'event_sent' : 'event_queued',
				array(
					'portal_site_id' => (int) $event['portal_site_id'],
					'event'          => (string) $event['type'],
					'dedupe_key'     => (string) $event['dedupe_key'],
				)
			);
		}

		return $ok;
	}

	/**
	 * Retry queued events (after each poll).
	 *
	 * @return int Delivered.
	 */
	/**
	 * Cron entry point (actions return nothing).
	 *
	 * @return void
	 */
	public static function run_flush() {
		self::flush();
	}

	public static function flush() {
		$box = get_option( self::OUTBOX, array() );
		if ( ! is_array( $box ) || array() === $box ) {
			return 0;
		}
		update_option( self::OUTBOX, array(), false );
		$sent = 0;
		foreach ( $box as $event ) {
			if ( is_array( $event ) && isset( $event['dedupe_key'], $event['type'], $event['portal_site_id'] ) && self::send( $event ) ) {
				++$sent;
			}
		}

		return $sent;
	}
}
