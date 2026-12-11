<?php
/**
 * Read model of each site's maintenance data (ReactWoo Connect P2-07, ADR-007).
 *
 * Polls MainWP read-only on a schedule (MainWP has no webhooks) and keeps one
 * small summary per site with its source timestamps. It never writes to
 * MainWP. When MainWP has not synced recently, or has no record, the summary
 * says "stale" or "unknown" and its health fields are null: it never shows a
 * site as healthy without fresh evidence.
 *
 * Sources: the same verified tables the My Account status already uses
 * (RW_Maint_MainWP_Status::collect). SSL, domain and Lighthouse add-on data
 * are left for a later item, once their REST schemas are checked on staging.
 *
 * @package ReactWoo_Maint_Bridge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Maint_Read_Model {

	const SCHEMA   = 'maint.read-model/v1';
	const HOOK     = 'rw_maint_read_model_poll';
	const INTERVAL = 'rw_maint_fifteen_minutes';

	/** Sites refreshed per poll, oldest first. */
	const BATCH = 20;

	/** A MainWP sync older than this is stale. */
	const STALE_AFTER = 6 * HOUR_IN_SECONDS;

	/** A sync older than this, or none at all, is unknown. */
	const UNKNOWN_AFTER = 2 * DAY_IN_SECONDS;

	/** A backup older than this is overdue. */
	const BACKUP_OVERDUE_AFTER = 8 * DAY_IN_SECONDS;

	public static function register() {
		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) );
		add_action( self::HOOK, array( __CLASS__, 'run_poll' ) );
		add_action( 'rw_maint_before_purge', array( __CLASS__, 'forget' ), 20, 1 );
		if ( function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 300, self::INTERVAL, self::HOOK );
		}
	}

	/**
	 * @param array<string,array<string,mixed>> $schedules Schedules.
	 * @return array<string,array<string,mixed>>
	 */
	public static function cron_schedules( $schedules ) {
		if ( ! isset( $schedules[ self::INTERVAL ] ) ) {
			$schedules[ self::INTERVAL ] = array(
				'interval' => 15 * MINUTE_IN_SECONDS,
				'display'  => 'Every 15 minutes (ReactWoo read model)',
			);
		}

		return $schedules;
	}

	/**
	 * Refresh the sites whose summary is oldest.
	 *
	 * @return int Sites refreshed.
	 */
	/**
	 * Cron entry point (actions return nothing).
	 *
	 * @return void
	 */
	public static function run_poll() {
		self::poll();
	}

	public static function poll() {
		global $wpdb;
		$sites = RW_Maint_DB::table( 'sites' );
		$model = RW_Maint_DB::table( 'read_model' );
		if ( ! RW_Maint_DB::table_exists( $sites ) || ! RW_Maint_DB::table_exists( $model ) ) {
			return 0;
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT s.* FROM {$sites} s LEFT JOIN {$model} m ON m.portal_site_id = s.portal_site_id WHERE s.status IN ('active','suspended') ORDER BY m.fetched_at IS NULL DESC, m.fetched_at ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names come from RW_Maint_DB::table().
				self::BATCH
			)
		);

		$count = 0;
		foreach ( (array) $rows as $site ) {
			self::refresh( $site );
			++$count;
		}

		return $count;
	}

	/**
	 * Read MainWP for one site, store the summary, and announce any change.
	 *
	 * @param object   $site Bridge site row.
	 * @param int|null $now  Time.
	 * @return array<string,mixed> Summary.
	 */
	public static function refresh( $site, $now = null ) {
		$now      = null === $now ? time() : (int) $now;
		$sources  = RW_Maint_MainWP_Status::collect( $site );
		$snapshot = RW_Maint_Site_Snapshot::build( $site, $sources, $now );
		$summary  = self::summarise( $snapshot, $sources, $now );
		$previous = self::get( isset( $site->portal_site_id ) ? (int) $site->portal_site_id : 0 );

		self::store( $site, $summary, $now );

		/**
		 * Fires after every refresh (P3-02 records an observation from it).
		 *
		 * @param object              $site    Bridge site row.
		 * @param array<string,mixed> $summary Summary.
		 * @param int                 $now     Time.
		 */
		do_action( 'rw_maint_read_model_refreshed', $site, $summary, $now );

		if ( null === $previous || $previous['hash'] !== $summary['hash'] ) {
			/**
			 * Fires when a site's read model changes (P2-10 turns these into incidents).
			 *
			 * @param object                   $site     Bridge site row.
			 * @param array<string,mixed>|null $previous Previous summary, or null for the first read.
			 * @param array<string,mixed>      $summary  New summary.
			 */
			do_action( 'rw_maint_read_model_changed', $site, $previous, $summary );
		}

		return $summary;
	}

	/**
	 * Build the summary from a snapshot. Pure: no database, no clock.
	 *
	 * @param array<string,mixed> $snapshot RW_Maint_Site_Snapshot::build() output.
	 * @param array<string,mixed> $sources  RW_Maint_MainWP_Status::collect() output.
	 * @param int                 $now      Time.
	 * @return array<string,mixed>
	 */
	public static function summarise( array $snapshot, array $sources, $now ) {
		$now        = (int) $now;
		$has_record = ! empty( $sources['website'] ) || ! empty( $sources['sync'] );
		$synced     = isset( $snapshot['last_sync_at'] ) && is_string( $snapshot['last_sync_at'] ) ? strtotime( $snapshot['last_sync_at'] ) : false;
		$age        = false !== $synced ? max( 0, $now - (int) $synced ) : null;

		if ( ! $has_record || null === $age || $age > self::UNKNOWN_AFTER ) {
			$freshness = 'unknown';
		} elseif ( $age > self::STALE_AFTER ) {
			$freshness = 'stale';
		} else {
			$freshness = 'fresh';
		}
		$trust = 'fresh' === $freshness;

		$core     = isset( $snapshot['core'] ) && is_array( $snapshot['core'] ) ? $snapshot['core'] : array();
		$uptime   = isset( $snapshot['uptime'] ) && is_array( $snapshot['uptime'] ) ? $snapshot['uptime'] : array();
		$backups  = isset( $snapshot['backups'] ) && is_array( $snapshot['backups'] ) ? $snapshot['backups'] : array();
		$last     = isset( $backups['last'] ) && is_array( $backups['last'] ) ? $backups['last'] : array();
		$last_at  = isset( $last['time'] ) && is_string( $last['time'] ) ? $last['time'] : null;
		$last_ts  = null !== $last_at ? strtotime( $last_at ) : false;
		$sync     = isset( $sources['sync'] ) && is_array( $sources['sync'] ) ? $sources['sync'] : array();
		$security = isset( $snapshot['security']['issues_count'] ) ? $snapshot['security']['issues_count'] : null;

		$uptime_status = isset( $uptime['status'] ) && in_array( $uptime['status'], array( 'up', 'down' ), true ) ? $uptime['status'] : null;
		$checked_at    = isset( $uptime['checked_at'] ) && is_string( $uptime['checked_at'] ) ? $uptime['checked_at'] : null;
		$checked_ts    = null !== $checked_at ? strtotime( $checked_at ) : false;
		if ( 'up' === $uptime_status && ( false === $checked_ts || $now - (int) $checked_ts > self::STALE_AFTER ) ) {
			// An old "up" proves nothing about now.
			$uptime_status = null;
		}

		$backup_status = isset( $last['status'] ) && is_string( $last['status'] ) ? $last['status'] : null;
		// No backup record means unknown, never "fine".
		$overdue = is_int( $last_ts ) ? ( $now - $last_ts ) > self::BACKUP_OVERDUE_AFTER : null;

		$summary = array(
			'schema'           => self::SCHEMA,
			'portal_site_id'   => isset( $snapshot['portal_site_id'] ) ? (int) $snapshot['portal_site_id'] : 0,
			'freshness'        => $freshness,
			'source_synced_at' => false !== $synced ? gmdate( 'Y-m-d\TH:i:s\Z', (int) $synced ) : null,
			'fetched_at'       => gmdate( 'Y-m-d\TH:i:s\Z', $now ),
			'versions'         => array(
				'wordpress' => isset( $core['wordpress_version'] ) && is_string( $core['wordpress_version'] ) ? $core['wordpress_version'] : null,
				'php'       => isset( $snapshot['php_version'] ) && is_string( $snapshot['php_version'] ) ? $snapshot['php_version'] : null,
				'child'     => isset( $sync['version'] ) && is_scalar( $sync['version'] ) && '' !== (string) $sync['version'] ? (string) $sync['version'] : null,
			),
			'updates'          => array(
				'core'    => $trust && isset( $core['update_available'] ) && is_bool( $core['update_available'] ) ? $core['update_available'] : null,
				'plugins' => $trust ? self::count_or_null( $snapshot, 'plugins' ) : null,
				'themes'  => $trust ? self::count_or_null( $snapshot, 'themes' ) : null,
			),
			'uptime'           => array(
				'monitored'  => ! empty( $uptime['monitored'] ),
				'status'     => $uptime_status,
				'checked_at' => $checked_at,
			),
			'backups'          => array(
				'last_at'     => $last_at,
				'last_status' => $backup_status,
				'overdue'     => $overdue,
			),
			'security'         => array(
				'issues' => $trust && is_int( $security ) ? $security : null,
			),
		);

		$summary['hash'] = self::hash( $summary );

		return $summary;
	}

	/**
	 * Hash of the parts that mean something changed (not the fetch time).
	 *
	 * @param array<string,mixed> $summary Summary.
	 * @return string
	 */
	public static function hash( array $summary ) {
		unset( $summary['fetched_at'], $summary['hash'] );

		return hash( 'sha256', (string) wp_json_encode( $summary ) );
	}

	/**
	 * @param int $portal_site_id Portal site.
	 * @return array<string,mixed>|null
	 */
	public static function get( $portal_site_id ) {
		global $wpdb;
		$table = RW_Maint_DB::table( 'read_model' );
		if ( $portal_site_id <= 0 || ! RW_Maint_DB::table_exists( $table ) ) {
			return null;
		}
		$json = $wpdb->get_var( $wpdb->prepare( "SELECT summary FROM {$table} WHERE portal_site_id = %d", $portal_site_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name from RW_Maint_DB::table(); own table, read once per status request.
		$data = is_string( $json ) ? json_decode( $json, true ) : null;

		return is_array( $data ) ? $data : null;
	}

	/**
	 * Drop a purged site's summary.
	 *
	 * @param object $site Bridge site row.
	 * @return void
	 */
	public static function forget( $site ) {
		global $wpdb;
		$table = RW_Maint_DB::table( 'read_model' );
		if ( ! is_object( $site ) || empty( $site->portal_site_id ) || ! RW_Maint_DB::table_exists( $table ) ) {
			return;
		}
		$wpdb->delete( $table, array( 'portal_site_id' => (int) $site->portal_site_id ), array( '%d' ) );
	}

	/**
	 * @param object              $site    Bridge site row.
	 * @param array<string,mixed> $summary Summary.
	 * @param int                 $now     Time.
	 * @return void
	 */
	private static function store( $site, array $summary, $now ) {
		global $wpdb;
		$table = RW_Maint_DB::table( 'read_model' );
		if ( ! RW_Maint_DB::table_exists( $table ) ) {
			return;
		}
		$wpdb->replace(
			$table,
			array(
				'portal_site_id'   => isset( $site->portal_site_id ) ? (int) $site->portal_site_id : 0,
				'mainwp_site_id'   => isset( $site->mainwp_site_id ) ? (int) $site->mainwp_site_id : 0,
				'freshness'        => (string) $summary['freshness'],
				'source_synced_at' => null !== $summary['source_synced_at'] ? gmdate( 'Y-m-d H:i:s', (int) strtotime( (string) $summary['source_synced_at'] ) ) : null,
				'fetched_at'       => gmdate( 'Y-m-d H:i:s', $now ),
				'summary_hash'     => (string) $summary['hash'],
				'summary'          => (string) wp_json_encode( $summary ),
			),
			array( '%d', '%d', '%s', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * @param array<string,mixed> $snapshot Snapshot.
	 * @param string              $key      plugins or themes.
	 * @return int|null
	 */
	private static function count_or_null( array $snapshot, $key ) {
		return isset( $snapshot[ $key ]['pending_count'] ) && is_int( $snapshot[ $key ]['pending_count'] ) ? $snapshot[ $key ]['pending_count'] : null;
	}
}
