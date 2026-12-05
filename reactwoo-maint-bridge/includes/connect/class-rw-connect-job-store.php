<?php
/**
 * Durable storage for Connect gateway jobs (table rw_maint_connect_jobs).
 *
 * Every state change is a conditional UPDATE (WHERE state IN (...)), so two
 * workers can never both move the same job. One job per site runs at a time
 * under a MySQL named lock, which MySQL releases by itself if PHP dies.
 *
 * @package ReactWoo_Maint_Bridge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Connect_Job_Store {

	/**
	 * @return string
	 */
	public function table() {
		return RW_Maint_DB::table( 'connect_jobs' );
	}

	/**
	 * Insert a new job. Returns false when the idempotency key or job id exists.
	 *
	 * @param array<string,mixed> $job Row.
	 * @return bool
	 */
	public function insert( array $job ) {
		global $wpdb;
		$columns = array( 'job_id', 'idempotency_key', 'args_hash', 'portal_site_id', 'tenant_id', 'capability', 'args', 'state', 'attempts', 'actor', 'run_after', 'created_at', 'updated_at' );
		$values  = array();
		foreach ( $columns as $column ) {
			$values[ $column ] = isset( $job[ $column ] ) ? $job[ $column ] : null;
		}
		$placeholders = array( '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s' );
		$sql          = 'INSERT IGNORE INTO ' . $this->table() . ' (' . implode( ', ', $columns ) . ') VALUES (' . implode( ', ', $placeholders ) . ')';

		return 1 === (int) $wpdb->query( $wpdb->prepare( $sql, array_values( $values ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * @param string $job_id Job id.
	 * @return array<string,mixed>|null
	 */
	public function find( $job_id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . $this->table() . ' WHERE job_id = %s', $job_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return is_array( $row ) ? $row : null;
	}

	/**
	 * @param string $key Idempotency key.
	 * @return array<string,mixed>|null
	 */
	public function find_by_idempotency( $key ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . $this->table() . ' WHERE idempotency_key = %s', $key ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Move a job from one of $from to $to, atomically.
	 *
	 * @param string               $job_id Job id.
	 * @param string[]             $from Allowed current states.
	 * @param string               $to New state.
	 * @param array<string,scalar> $fields Extra columns to set.
	 * @return bool Whether this caller made the change.
	 */
	public function transition( $job_id, array $from, $to, array $fields = array() ) {
		global $wpdb;
		$allowed = array( 'attempts', 'error_code', 'result', 'run_after', 'started_at', 'finished_at' );
		$sets    = array( 'state = %s', 'updated_at = %s' );
		$params  = array( $to, gmdate( 'Y-m-d H:i:s' ) );
		foreach ( $fields as $column => $value ) {
			if ( ! in_array( $column, $allowed, true ) ) {
				continue;
			}
			$sets[]   = $column . ( 'attempts' === $column ? ' = %d' : ' = %s' );
			$params[] = $value;
		}
		$params[] = $job_id;
		$in       = implode( ', ', array_fill( 0, count( $from ), '%s' ) );
		$params   = array_merge( $params, array_values( $from ) );
		$sql      = 'UPDATE ' . $this->table() . ' SET ' . implode( ', ', $sets ) . ' WHERE job_id = %s AND state IN (' . $in . ')';

		return 1 === (int) $wpdb->query( $wpdb->prepare( $sql, $params ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Queued jobs that are due.
	 *
	 * @param string $now MySQL GMT time.
	 * @param int    $limit Max jobs.
	 * @return array<int,array<string,mixed>>
	 */
	public function due( $now, $limit = 10 ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . $this->table() . " WHERE state = 'queued' AND run_after <= %s ORDER BY run_after ASC LIMIT %d", $now, (int) $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Jobs that started executing before $before and never finished.
	 *
	 * @param string $before MySQL GMT time.
	 * @return array<int,array<string,mixed>>
	 */
	public function stalled( $before ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . $this->table() . " WHERE state = 'executing' AND started_at < %s LIMIT 50", $before ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * @param int $portal_site_id Site.
	 * @return bool
	 */
	public function lock_site( $portal_site_id ) {
		global $wpdb;

		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', self::lock_name( $portal_site_id ) ) );
	}

	/**
	 * @param int $portal_site_id Site.
	 * @return void
	 */
	public function unlock_site( $portal_site_id ) {
		global $wpdb;
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name( $portal_site_id ) ) );
	}

	/**
	 * @param int $portal_site_id Site.
	 * @return string
	 */
	public static function lock_name( $portal_site_id ) {
		return 'rw_connect_site_' . (int) $portal_site_id;
	}
}
