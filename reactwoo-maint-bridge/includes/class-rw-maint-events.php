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
 * this on does not flood Flow with old problems.
 *
 * Delivery (M5): every event is written to the outbox table before it is
 * sent, and its row is deleted only when the portal acknowledges it
 * ({received: true}). A sender claims a row with a short lease, so two
 * runs never send the same row at once, and a run that dies mid-send
 * leaves a lease that expires and is picked up again. Failures are retried
 * with backoff, up to MAX_ATTEMPTS; then, or at once for a request the
 * portal can never accept (400, 413, 422), the row is marked dead and kept
 * for a person (wp rw-maint events). Nothing is dropped for size. A resend
 * after a crash is safe: the portal and Flow return the incident already
 * filed for the same dedupe key.
 *
 * Compatibility (N2): the hub asks the portal which event types it accepts
 * (GET /reactwoo/v1/hub/events/capabilities, portal 0.5.43+). A portal too
 * old to answer is assumed to accept only LEGACY_TYPES. An event of a type
 * the portal does not accept is stored as 'held', never sent and never
 * dead-lettered, and is released automatically once the portal accepts it.
 * A 400 that means "unknown type" also holds the event rather than killing
 * it. Until the table exists (DB 1.7), events
 * use the old option outbox, which is now emptied only as each event is
 * acknowledged.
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
	const OUTBOX_MAX = 200;      // Legacy option outbox: above this, warn. Never drop.
	const LEASE_FOR    = 300;
	const BATCH        = 50;
	const MAX_ATTEMPTS = 20;     // About four days with the backoff below.
	const BACKOFF      = array( 60, 300, 900, 3600, 10800, 21600 );
	const PERMANENT    = array( 400, 413, 422 );
	const BACKLOG_WARN = 1000;
	const CAPS         = 'rw_maint_portal_event_caps';
	const CAPS_ROUTE   = '/reactwoo/v1/hub/events/capabilities';
	const CAPS_TTL     = 21600;  // Re-ask the portal every 6 hours.
	const HELD_RECHECK = 900;    // With events held, re-ask at most every 15 minutes.
	const MIN_PORTAL   = '0.5.43';
	/** What every portal since P3-07 accepts. */
	const LEGACY_TYPES = array( 'monitor_down', 'backup_failed', 'backup_overdue', 'hub_lost_contact', 'restore_drill_failed', 'vuln_found', 'monitor_still_down' );

	/**
	 * Per-request answer to "does the outbox table exist?".
	 *
	 * @var bool|null
	 */
	private static $table_ready = null;
	const FAILED     = array( 'failed', 'failure', 'error', 'errored' );

	public static function register() {
		add_action( 'rw_maint_read_model_changed', array( __CLASS__, 'on_change' ), 10, 3 );
		add_action( RW_Maint_Read_Model::HOOK, array( __CLASS__, 'run_flush' ), 20 );
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
			WP_CLI::add_command( 'rw-maint events', array( __CLASS__, 'cli' ) );
		}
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
		return self::send( self::build_vuln_found( $f, $occurrence, $previous ) );
	}

	/**
	 * The vuln_found event, built but not sent (N1: queued before the alert
	 * ledger is saved).
	 *
	 * @param array<string,mixed> $f          Finding.
	 * @param int                 $occurrence 1 for the first time.
	 * @param string              $previous   Dedupe key of the previous occurrence.
	 * @return array<string,mixed>
	 */
	public static function build_vuln_found( array $f, $occurrence = 1, $previous = '' ) {
		$details = array(
			'component' => substr( $f['type'] . ' ' . $f['slug'] . ' ' . $f['version'], 0, 120 ),
			'title'     => substr( (string) $f['title'], 0, 160 ),
			'cvss'      => null === $f['score'] ? null : (float) $f['score'],
			'rating'    => isset( $f['rating'] ) ? substr( (string) $f['rating'], 0, 16 ) : '',
			'fixed_in'  => (string) $f['fixed_in'],
			'cve'       => substr( (string) $f['cve'], 0, 24 ),
		);

		return self::vuln_event( 'vuln_found', $f, $details, $occurrence, $previous );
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
		return self::send( self::build_vuln_needs_review( $f, $occurrence, $previous ) );
	}

	/**
	 * The vuln_needs_review event, built but not sent.
	 *
	 * @param array<string,mixed> $f          Finding.
	 * @param int                 $occurrence 1 for the first time.
	 * @param string              $previous   Dedupe key of the previous occurrence.
	 * @return array<string,mixed>
	 */
	public static function build_vuln_needs_review( array $f, $occurrence = 1, $previous = '' ) {
		$details = array(
			'component' => substr( $f['type'] . ' ' . $f['slug'] . ' ' . $f['version'], 0, 120 ),
			'title'     => substr( (string) $f['title'], 0, 160 ),
			'cvss'      => null,
			'fixed_in'  => (string) $f['fixed_in'],
			'cve'       => substr( (string) $f['cve'], 0, 24 ),
		);

		return self::vuln_event( 'vuln_needs_review', $f, $details, $occurrence, $previous );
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
	 * Queue durably, then try to deliver now.
	 *
	 * @param array<string,mixed> $event Event.
	 * @return bool Delivered (acknowledged by the portal).
	 */
	public static function send( array $event ) {
		if ( ! self::table_ready() ) {
			return self::send_legacy( $event );
		}
		$row = self::enqueue( $event );
		if ( null === $row ) {
			// The table refused the row: do not lose the event.
			return self::send_legacy( $event );
		}

		return self::deliver( $row );
	}

	/**
	 * Store an event durably without sending it (N1). Safe to repeat: the
	 * same dedupe key is stored once.
	 *
	 * @param array<string,mixed> $event Event.
	 * @return bool Stored.
	 */
	public static function queue( array $event ) {
		if ( ! isset( $event['dedupe_key'], $event['type'], $event['portal_site_id'] ) || '' === (string) $event['dedupe_key'] ) {
			return false;
		}
		if ( false === apply_filters( 'rw_maint_event_queue_allowed', true, $event ) ) {
			return false; // Tests: a storage failure.
		}
		if ( self::table_ready() ) {
			return null !== self::enqueue( $event );
		}
		$box                         = get_option( self::OUTBOX, array() );
		$box                         = is_array( $box ) ? $box : array();
		$box[ $event['dedupe_key'] ] = $event;

		return (bool) update_option( self::OUTBOX, $box, false ) || isset( $box[ $event['dedupe_key'] ] );
	}

	/**
	 * Try to deliver events already stored with queue(). Undelivered ones stay
	 * stored for the next flush.
	 *
	 * @param array<int,array<string,mixed>> $events Events.
	 * @return int Delivered.
	 */
	public static function deliver_queued( array $events ) {
		$sent = 0;
		foreach ( $events as $event ) {
			if ( self::table_ready() ) {
				$row = self::row( (string) $event['dedupe_key'] );
				if ( null !== $row && self::deliver( $row ) ) {
					++$sent;
				}
				continue;
			}
			$result = call_user_func( apply_filters( 'rw_maint_events_post', array( 'RW_Maint_Portal_Client', 'signed_post' ) ), self::ROUTE, $event );
			if ( ! is_wp_error( $result ) && is_array( $result ) && ! empty( $result['received'] ) ) {
				$box = get_option( self::OUTBOX, array() );
				$box = is_array( $box ) ? $box : array();
				unset( $box[ $event['dedupe_key'] ] );
				update_option( self::OUTBOX, $box, false );
				self::audit( 'event_sent', $event );
				++$sent;
			} else {
				self::audit( 'event_queued', $event );
			}
		}

		return $sent;
	}

	/**
	 * Retry what is due (after each poll).
	 *
	 * @return void
	 */
	public static function run_flush() {
		self::flush();
	}

	/**
	 * Deliver due rows, oldest first, at most BATCH per run.
	 *
	 * @return int Delivered.
	 */
	public static function flush() {
		if ( ! self::table_ready() ) {
			return self::flush_legacy();
		}
		self::migrate_legacy();
		self::release_held();
		global $wpdb;
		$table = self::table();
		$now   = self::at( time() );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE status = 'pending' AND next_attempt_at <= %s AND ( lease_until IS NULL OR lease_until < %s ) ORDER BY id ASC LIMIT %d", $now, $now, self::BATCH ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name from RW_Maint_DB::table().
		$sent  = 0;
		foreach ( (array) $rows as $row ) {
			if ( self::deliver( $row ) ) {
				++$sent;
			}
		}
		self::warn_backlog();

		return $sent;
	}

	/**
	 * Insert the event, or return the row already queued for its key. A dead
	 * row for the same key is made pending again: the hub has just seen the
	 * problem again.
	 *
	 * @param array<string,mixed> $event Event.
	 * @return object|null Row.
	 */
	public static function enqueue( array $event ) {
		global $wpdb;
		$key = isset( $event['dedupe_key'] ) ? (string) $event['dedupe_key'] : '';
		if ( '' === $key || strlen( $key ) > 64 ) {
			return null;
		}
		$table = self::table();
		$now   = self::at( time() );
		$row   = self::row( $key );
		if ( null === $row ) {
			$quiet = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : null;
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
				$table,
				array(
					'dedupe_key'      => $key,
					'event_type'      => substr( (string) $event['type'], 0, 32 ),
					'portal_site_id'  => (int) $event['portal_site_id'],
					'payload'         => (string) wp_json_encode( $event ),
					'status'          => self::supports( (string) $event['type'] ) ? 'pending' : 'held',
					'attempts'        => 0,
					'next_attempt_at' => $now,
					'last_error'      => self::supports( (string) $event['type'] ) ? '' : self::held_reason( (string) $event['type'] ),
					'created_at'      => $now,
					'updated_at'      => $now,
				),
				array( '%s', '%s', '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s' )
			); // Another sender may insert the same key first: the unique key refuses ours and theirs is used.
			if ( null !== $quiet ) {
				$wpdb->suppress_errors( $quiet );
			}
			$row = self::row( $key );
		}
		if ( null !== $row && 'dead' === $row->status ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'pending', attempts = 0, next_attempt_at = %s, updated_at = %s WHERE id = %d AND status = 'dead'", $now, $now, (int) $row->id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
			$row = self::row( $key );
		}
		if ( null !== $row && 'held' === $row->status && 1 === self::release_row( $row ) ) {
			$row = self::row( $key );
		}
		if ( null !== $row && 'held' === $row->status ) {
			self::audit( 'event_held', array( 'dedupe_key' => $key, 'type' => (string) $row->event_type, 'portal_site_id' => (int) $row->portal_site_id ), (int) $row->attempts, (string) $row->last_error );
		}

		return $row;
	}

	/**
	 * Claim one row with a lease, post it, and delete it only on an
	 * acknowledgement. Another sender holding the lease wins.
	 *
	 * @param object $row Outbox row.
	 * @return bool Delivered.
	 */
	public static function deliver( $row ) {
		global $wpdb;
		$table = self::table();
		$time  = time();
		$now   = self::at( $time );
		$token = bin2hex( random_bytes( 16 ) );
		$won   = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET lease_token = %s, lease_until = %s, updated_at = %s WHERE id = %d AND status = 'pending' AND ( lease_until IS NULL OR lease_until < %s )", $token, self::at( $time + self::LEASE_FOR ), $now, (int) $row->id, $now ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
		if ( 1 !== (int) $won ) {
			return false;
		}
		$event = json_decode( (string) $row->payload, true );
		if ( ! is_array( $event ) || ! isset( $event['dedupe_key'], $event['type'], $event['portal_site_id'] ) ) {
			self::fail( $row, $token, 'The stored event could not be read.', true );
			return false;
		}
		do_action( 'rw_maint_event_before_post', $event, $row ); // Tests: simulate a crash here.
		$result = call_user_func( apply_filters( 'rw_maint_events_post', array( 'RW_Maint_Portal_Client', 'signed_post' ) ), self::ROUTE, $event );
		do_action( 'rw_maint_event_after_post', $event, $row ); // Tests: simulate a crash before the ack.
		$ok = ! is_wp_error( $result ) && is_array( $result ) && ! empty( $result['received'] );
		if ( $ok ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id = %d AND lease_token = %s", (int) $row->id, $token ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
			self::audit( 'event_sent', $event, (int) $row->attempts + 1 );
			return true;
		}
		$code = 0;
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			$code = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
			$err  = $result->get_error_code() . ( $code ? ' (HTTP ' . $code . ')' : '' );
			// N2: "unknown type" from the portal holds the event; it is not dead.
			if ( 400 === $code && ( 'rw_event_type_unsupported' === $result->get_error_code() || ( 'rw_event_invalid' === $result->get_error_code() && ! in_array( (string) $event['type'], self::LEGACY_TYPES, true ) ) ) ) {
				delete_option( self::CAPS );
				self::hold( $row, $token, self::held_reason( (string) $event['type'] ) . ' (the portal refused it: ' . $err . ')' );
				return false;
			}
		} else {
			$err = 'Not acknowledged by the portal.';
		}
		self::fail( $row, $token, $err, in_array( $code, self::PERMANENT, true ) );

		return false;
	}

	/**
	 * A failed attempt: back off, or mark dead after MAX_ATTEMPTS or a
	 * request the portal can never accept.
	 *
	 * @param object $row       Row.
	 * @param string $token     Lease held.
	 * @param string $error     Reason.
	 * @param bool   $permanent Never retry.
	 * @return void
	 */
	private static function fail( $row, $token, $error, $permanent ) {
		global $wpdb;
		$table    = self::table();
		$attempts = (int) $row->attempts + 1;
		$dead     = $permanent || $attempts >= self::MAX_ATTEMPTS;
		$wait     = self::BACKOFF[ min( $attempts, count( self::BACKOFF ) ) - 1 ];
		$time     = time();
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET attempts = %d, status = %s, next_attempt_at = %s, lease_token = NULL, lease_until = NULL, last_error = %s, updated_at = %s WHERE id = %d AND lease_token = %s", $attempts, $dead ? 'dead' : 'pending', self::at( $time + $wait ), substr( (string) $error, 0, 191 ), self::at( $time ), (int) $row->id, (string) $token ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
		$event = json_decode( (string) $row->payload, true );
		self::audit( $dead ? 'event_dead_letter' : 'event_queued', is_array( $event ) ? $event : array( 'dedupe_key' => (string) $row->dedupe_key, 'type' => (string) $row->event_type, 'portal_site_id' => (int) $row->portal_site_id ), $attempts, $error );
	}

	/**
	 * Move events from the old option outbox into the table. Each one leaves
	 * the option only once its row exists, so a crash here loses nothing.
	 *
	 * @return int Moved.
	 */
	public static function migrate_legacy() {
		$box = get_option( self::OUTBOX, array() );
		if ( ! is_array( $box ) || array() === $box ) {
			return 0;
		}
		$moved = 0;
		foreach ( $box as $key => $event ) {
			if ( ! is_array( $event ) || ! isset( $event['dedupe_key'], $event['type'], $event['portal_site_id'] ) ) {
				continue; // Kept: not ours to delete.
			}
			if ( null !== self::enqueue( $event ) ) {
				unset( $box[ $key ] );
				++$moved;
			}
		}
		if ( array() === $box ) {
			delete_option( self::OUTBOX );
		} else {
			update_option( self::OUTBOX, $box, false );
		}

		return $moved;
	}

	/**
	 * Counts by status, the oldest pending event and the dead rows.
	 *
	 * @return array{pending:int,held:int,held_types:array<string,int>,dead:int,oldest_pending:string|null,dead_rows:array<int,array<string,mixed>>,legacy:int}
	 */
	public static function stats() {
		$legacy = get_option( self::OUTBOX, array() );
		$out    = array(
			'pending'        => 0,
			'held'           => 0,
			'held_types'     => array(),
			'dead'           => 0,
			'oldest_pending' => null,
			'dead_rows'      => array(),
			'legacy'         => is_array( $legacy ) ? count( $legacy ) : 0,
		);
		if ( ! self::table_ready() ) {
			$out['pending'] = $out['legacy'];
			return $out;
		}
		global $wpdb;
		$table = self::table();
		foreach ( (array) $wpdb->get_results( "SELECT status, COUNT(*) AS n, MIN(created_at) AS oldest FROM {$table} GROUP BY status" ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table, no input.
			if ( 'pending' === $r->status ) {
				$out['pending']        = (int) $r->n;
				$out['oldest_pending'] = (string) $r->oldest;
			} elseif ( 'dead' === $r->status ) {
				$out['dead'] = (int) $r->n;
			} elseif ( 'held' === $r->status ) {
				$out['held'] = (int) $r->n;
			}
		}
		foreach ( (array) $wpdb->get_results( "SELECT event_type, COUNT(*) AS n FROM {$table} WHERE status = 'held' GROUP BY event_type" ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table, no input.
			$out['held_types'][ (string) $r->event_type ] = (int) $r->n;
		}
		foreach ( (array) $wpdb->get_results( "SELECT dedupe_key, event_type, portal_site_id, attempts, last_error, updated_at FROM {$table} WHERE status = 'dead' ORDER BY id ASC LIMIT 50" ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table, no input.
			$out['dead_rows'][] = (array) $r;
		}

		return $out;
	}

	/**
	 * Make dead rows pending again (all, or one key).
	 *
	 * @param string $key Dedupe key, or '' for all.
	 * @return int Rows.
	 */
	public static function retry_dead( $key = '' ) {
		if ( ! self::table_ready() ) {
			return 0;
		}
		global $wpdb;
		$table = self::table();
		$now   = self::at( time() );
		if ( '' !== $key ) {
			return (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'pending', attempts = 0, next_attempt_at = %s, updated_at = %s WHERE status = 'dead' AND dedupe_key = %s", $now, $now, (string) $key ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
		}

		return (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'pending', attempts = 0, next_attempt_at = %s, updated_at = %s WHERE status = 'dead'", $now, $now ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
	}

	/**
	 * wp rw-maint events status | flush | capabilities | retry-dead [<dedupe_key>]
	 *
	 * @param array<int,string>    $args  Positional.
	 * @param array<string,string> $assoc Named.
	 * @return void
	 */
	public static function cli( $args, $assoc ) {
		unset( $assoc );
		$cmd = isset( $args[0] ) ? $args[0] : 'status';
		if ( 'flush' === $cmd ) {
			WP_CLI::log( 'Delivered: ' . self::flush() );
			$cmd = 'status';
		}
		if ( 'capabilities' === $cmd ) {
			$caps = self::capabilities( true );
			WP_CLI::log( $caps['known'] ? 'Portal ' . ( '' !== $caps['portal_version'] ? $caps['portal_version'] . ' ' : '' ) . 'accepts: ' . implode( ', ', $caps['types'] ) . '.' : 'The portal did not say which event types it accepts (older than ' . self::MIN_PORTAL . ', or not reachable). Assuming: ' . implode( ', ', $caps['types'] ) . '.' );
			WP_CLI::log( 'Released from hold: ' . self::release_held( true ) );
			return;
		}
		if ( 'retry-dead' === $cmd ) {
			WP_CLI::log( 'Made pending again: ' . self::retry_dead( isset( $args[1] ) ? (string) $args[1] : '' ) );
			return;
		}
		if ( 'status' === $cmd ) {
			$s = self::stats();
			WP_CLI::log( sprintf( 'Outbox: %d pending%s, %d held, %d dead%s.', $s['pending'], null !== $s['oldest_pending'] ? ' (oldest ' . $s['oldest_pending'] . ' UTC)' : '', $s['held'], $s['dead'], self::table_ready() ? '' : ' (old option outbox: the DB 1.7 table is not there yet)' ) );
			foreach ( $s['held_types'] as $type => $n ) {
				WP_CLI::warning( sprintf( '%d %s event(s) held: %s', $n, $type, self::held_reason( $type ) ) );
			}
			foreach ( $s['dead_rows'] as $r ) {
				WP_CLI::log( sprintf( 'dead: %s %s site %d, %d attempts, %s (%s)', $r['dedupe_key'], $r['event_type'], (int) $r['portal_site_id'], (int) $r['attempts'], $r['last_error'], $r['updated_at'] ) );
			}
			return;
		}
		WP_CLI::error( 'Use: status | flush | capabilities | retry-dead [<dedupe_key>]' );
	}

	/**
	 * What the portal accepts (N2). Cached CAPS_TTL. A portal that does not
	 * answer the capabilities route (404: older than MIN_PORTAL) is assumed
	 * to accept LEGACY_TYPES. A transient failure keeps the last answer.
	 *
	 * @param bool $force Ask the portal now.
	 * @return array{known:bool,types:array<int,string>,portal_version:string,checked_at:int,asked_at?:int}
	 */
	public static function capabilities( $force = false ) {
		$cached = get_option( self::CAPS, array() );
		$cached = is_array( $cached ) && isset( $cached['types'], $cached['checked_at'] ) && is_array( $cached['types'] ) ? $cached : null;
		if ( ! $force && null !== $cached && time() - (int) $cached['checked_at'] < self::CAPS_TTL ) {
			return $cached;
		}
		$result = call_user_func( apply_filters( 'rw_maint_events_get', array( 'RW_Maint_Portal_Client', 'signed_get' ) ), self::CAPS_ROUTE );
		$caps   = null;
		if ( is_array( $result ) && isset( $result['schema'], $result['types'] ) && 'maint.event-capabilities/v1' === $result['schema'] && is_array( $result['types'] ) ) {
			$types = array();
			foreach ( $result['types'] as $t ) {
				if ( is_string( $t ) && 1 === preg_match( '/^[a-z_]{1,32}$/', $t ) ) {
					$types[] = $t;
				}
			}
			$caps = array(
				'known'          => true,
				'types'          => array_values( array_unique( $types ) ),
				'portal_version' => isset( $result['portal_version'] ) && is_string( $result['portal_version'] ) ? substr( $result['portal_version'], 0, 20 ) : '',
				'checked_at'     => time(),
			);
		} elseif ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			$code = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
			if ( 404 === $code || 'rest_no_route' === $result->get_error_code() ) {
				$caps = array(
					'known'          => false,
					'types'          => self::LEGACY_TYPES,
					'portal_version' => '',
					'checked_at'     => time(),
				);
			}
		}
		if ( null === $caps ) {
			// Not reachable or not understood: keep the last answer, or assume the
			// oldest portal, and ask again in HELD_RECHECK rather than on every event.
			$caps               = null !== $cached ? $cached : array(
				'known'          => false,
				'types'          => self::LEGACY_TYPES,
				'portal_version' => '',
			);
			$caps['checked_at'] = time() - self::CAPS_TTL + self::HELD_RECHECK;
		}
		$caps['asked_at'] = time();
		update_option( self::CAPS, $caps, false );

		return $caps;
	}

	/**
	 * Whether the portal accepts an event type.
	 *
	 * @param string $type Event type.
	 * @return bool
	 */
	public static function supports( $type ) {
		$caps = self::capabilities();

		return in_array( (string) $type, $caps['types'], true );
	}

	/**
	 * @param string $type Event type.
	 * @return string Why an event of this type is held.
	 */
	public static function held_reason( $type ) {
		return sprintf( 'The portal does not accept %s events yet. Install portal %s or later; held events are sent then.', (string) $type, self::MIN_PORTAL );
	}

	/**
	 * Make held rows pending once the portal accepts their type. With rows
	 * held, the portal is asked again at most every HELD_RECHECK.
	 *
	 * @param bool $force Ask the portal now.
	 * @return int Released.
	 */
	public static function release_held( $force = false ) {
		if ( ! self::table_ready() ) {
			return 0;
		}
		global $wpdb;
		$table = self::table();
		$types = $wpdb->get_results( "SELECT event_type, COUNT(*) AS n FROM {$table} WHERE status = 'held' GROUP BY event_type" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table, no input.
		if ( empty( $types ) ) {
			return 0;
		}
		$cached = get_option( self::CAPS, array() );
		$age    = is_array( $cached ) && isset( $cached['asked_at'] ) ? time() - (int) $cached['asked_at'] : PHP_INT_MAX;
		self::capabilities( $force || $age >= self::HELD_RECHECK );
		$now      = self::at( time() );
		$released = 0;
		foreach ( (array) $types as $t ) {
			if ( self::supports( (string) $t->event_type ) ) {
				$released += (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'pending', next_attempt_at = %s, last_error = '', updated_at = %s WHERE status = 'held' AND event_type = %s", $now, $now, (string) $t->event_type ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
			}
		}
		if ( $released > 0 && class_exists( 'RW_Maint_Audit' ) ) {
			RW_Maint_Audit::log( 'event_released', array( 'events' => $released ) );
		}

		return $released;
	}

	/**
	 * One held row back to pending if its type is accepted now.
	 *
	 * @param object $row Row.
	 * @return int 1 when released.
	 */
	private static function release_row( $row ) {
		if ( ! self::supports( (string) $row->event_type ) ) {
			return 0;
		}
		global $wpdb;
		$table = self::table();
		$now   = self::at( time() );

		return (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'pending', next_attempt_at = %s, last_error = '', updated_at = %s WHERE id = %d AND status = 'held'", $now, $now, (int) $row->id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
	}

	/**
	 * Hold a claimed row (the portal refused its type).
	 *
	 * @param object $row    Row.
	 * @param string $token  Lease held.
	 * @param string $reason Why.
	 * @return void
	 */
	private static function hold( $row, $token, $reason ) {
		global $wpdb;
		$table = self::table();
		$now   = self::at( time() );
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'held', attempts = attempts + 1, lease_token = NULL, lease_until = NULL, last_error = %s, updated_at = %s WHERE id = %d AND lease_token = %s", substr( (string) $reason, 0, 191 ), $now, (int) $row->id, (string) $token ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.
		$event = json_decode( (string) $row->payload, true );
		self::audit( 'event_held', is_array( $event ) ? $event : array( 'dedupe_key' => (string) $row->dedupe_key ), (int) $row->attempts + 1, $reason );
	}

	/**
	 * @return string
	 */
	private static function table() {
		return RW_Maint_DB::table( 'event_outbox' );
	}

	/**
	 * @return bool
	 */
	public static function table_ready() {
		$forced = apply_filters( 'rw_maint_event_outbox_ready', null );
		if ( is_bool( $forced ) ) {
			return $forced;
		}
		if ( null === self::$table_ready ) {
			self::$table_ready = class_exists( 'RW_Maint_DB' ) && RW_Maint_DB::table_exists( self::table() );
		}

		return self::$table_ready;
	}

	/**
	 * @param string $key Dedupe key.
	 * @return object|null
	 */
	private static function row( $key ) {
		global $wpdb;
		$table = self::table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE dedupe_key = %s", (string) $key ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table.

		return is_object( $row ) ? $row : null;
	}

	/**
	 * Audit a large backlog, at most once an hour. Nothing is dropped.
	 *
	 * @return void
	 */
	private static function warn_backlog() {
		global $wpdb;
		$table   = self::table();
		$pending = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status = 'pending'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table, no input.
		if ( $pending > self::BACKLOG_WARN && ! get_transient( 'rw_maint_event_backlog_warned' ) ) {
			set_transient( 'rw_maint_event_backlog_warned', 1, 3600 );
			if ( class_exists( 'RW_Maint_Audit' ) ) {
				RW_Maint_Audit::log( 'event_backlog', array( 'pending' => $pending ) );
			}
		}
	}

	/**
	 * @param int $t Unix time.
	 * @return string
	 */
	private static function at( $t ) {
		return gmdate( 'Y-m-d H:i:s', (int) $t );
	}

	/**
	 * @param string              $what     Audit action.
	 * @param array<string,mixed> $event    Event.
	 * @param int                 $attempts Attempts so far.
	 * @param string              $error    Error.
	 * @return void
	 */
	private static function audit( $what, array $event, $attempts = 1, $error = '' ) {
		if ( ! class_exists( 'RW_Maint_Audit' ) ) {
			return;
		}
		$ctx = array(
			'portal_site_id' => isset( $event['portal_site_id'] ) ? (int) $event['portal_site_id'] : 0,
			'event'          => isset( $event['type'] ) ? (string) $event['type'] : '',
			'dedupe_key'     => isset( $event['dedupe_key'] ) ? (string) $event['dedupe_key'] : '',
			'attempts'       => (int) $attempts,
		);
		if ( '' !== $error ) {
			$ctx['error'] = substr( (string) $error, 0, 120 );
		}
		RW_Maint_Audit::log( $what, $ctx );
	}

	/**
	 * Before DB 1.7: send now, and on failure keep the event in the option
	 * outbox. It is never dropped for size; a large outbox is audited.
	 *
	 * @param array<string,mixed> $event Event.
	 * @return bool Delivered.
	 */
	private static function send_legacy( array $event ) {
		$result = call_user_func( apply_filters( 'rw_maint_events_post', array( 'RW_Maint_Portal_Client', 'signed_post' ) ), self::ROUTE, $event );
		$ok     = ! is_wp_error( $result ) && is_array( $result ) && ! empty( $result['received'] );

		if ( ! $ok ) {
			$box                         = get_option( self::OUTBOX, array() );
			$box                         = is_array( $box ) ? $box : array();
			$box[ $event['dedupe_key'] ] = $event;
			update_option( self::OUTBOX, $box, false );
			if ( count( $box ) > self::OUTBOX_MAX && class_exists( 'RW_Maint_Audit' ) ) {
				RW_Maint_Audit::log( 'event_backlog', array( 'pending' => count( $box ) ) );
			}
		}
		self::audit( $ok ? 'event_sent' : 'event_queued', $event );

		return $ok;
	}

	/**
	 * Before DB 1.7: retry the option outbox under a lock. Each event leaves
	 * the outbox only once the portal acknowledges it.
	 *
	 * @return int Delivered.
	 */
	private static function flush_legacy() {
		$box = get_option( self::OUTBOX, array() );
		if ( ! is_array( $box ) || array() === $box ) {
			return 0;
		}
		if ( ! add_option( 'rw_maint_event_outbox_lock', time(), '', false ) ) {
			$held = (int) get_option( 'rw_maint_event_outbox_lock', 0 );
			if ( $held > time() - self::LEASE_FOR ) {
				return 0;
			}
			update_option( 'rw_maint_event_outbox_lock', time(), false );
		}
		$sent = 0;
		foreach ( $box as $key => $event ) {
			if ( ! is_array( $event ) || ! isset( $event['dedupe_key'], $event['type'], $event['portal_site_id'] ) ) {
				continue;
			}
			$result = call_user_func( apply_filters( 'rw_maint_events_post', array( 'RW_Maint_Portal_Client', 'signed_post' ) ), self::ROUTE, $event );
			if ( ! is_wp_error( $result ) && is_array( $result ) && ! empty( $result['received'] ) ) {
				$now = get_option( self::OUTBOX, array() );
				$now = is_array( $now ) ? $now : array();
				unset( $now[ $key ] );
				update_option( self::OUTBOX, $now, false );
				self::audit( 'event_sent', $event );
				++$sent;
			}
		}
		delete_option( 'rw_maint_event_outbox_lock' );

		return $sent;
	}
}
