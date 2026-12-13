<?php
/**
 * Restore drill, hub side (ReactWoo Connect P3-06, ADR-010).
 *
 * The drill account (drill.reactwoo.click) asks maint for work over a signed
 * request. maint picks the site whose last drill is oldest (from clients with
 * offsite storage), finds the newest complete UpdraftPlus backup set in the
 * client's bucket, and answers with download links that expire within the
 * hour. The drill account never holds a storage key. It restores into a
 * silenced, password-protected copy, checks it, wipes it and posts the
 * result here. Results are observations ('restore_drill'); a failure files a
 * Flow incident.
 *
 * Shared secret: RW_MAINT_DRILL_SECRET in wp-config.php on maint and in the
 * drill agent's config.
 *
 * @package ReactWoo_Maint_Bridge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Maint_Restore_Drill {

	const JOB_OPTION   = 'rw_maint_drill_job';
	const EVERY_DAYS   = 30;
	const RETRY_DAYS   = 1;
	const LINK_SECONDS = 3600;
	const JOB_SECONDS  = 7200;
	const SKEW         = 300;
	const NAMESPACE_V1 = 'reactwoo-maint/v1';

	public static function register() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
			WP_CLI::add_command( 'rw-maint drill', array( __CLASS__, 'cli' ) );
		}
	}

	public static function register_routes() {
		register_rest_route(
			self::NAMESPACE_V1,
			'/drill/next',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle_next' ),
				'permission_callback' => array( __CLASS__, 'verify' ),
			)
		);
		register_rest_route(
			self::NAMESPACE_V1,
			'/drill/result',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle_result' ),
				'permission_callback' => array( __CLASS__, 'verify' ),
			)
		);
	}

	/* --------------------------------------------------------------------
	 * Pure parts
	 * ------------------------------------------------------------------ */

	/**
	 * The HMAC the drill agent sends: METHOD|route|ts|nonce|sha256(body).
	 *
	 * @param string $secret Shared secret.
	 * @param string $method Method.
	 * @param string $route  Route.
	 * @param string $ts     Unix time.
	 * @param string $nonce  Nonce.
	 * @param string $body   Body.
	 * @return string
	 */
	public static function signature( $secret, $method, $route, $ts, $nonce, $body ) {
		return hash_hmac( 'sha256', strtoupper( $method ) . '|' . $route . '|' . $ts . '|' . $nonce . '|' . hash( 'sha256', (string) $body ), (string) $secret );
	}

	/**
	 * Newest complete UpdraftPlus backup set among objects.
	 * Names look like backup_2026-12-12-1725_<site>_<nonce>-db.gz,
	 * -plugins.zip, -themes.zip, -uploads.zip, -uploads2.zip, -others.zip.
	 *
	 * @param array<int,array{key:string,size:int,modified:int}> $objects Objects.
	 * @return array{stamp:string,nonce:string,files:array<int,array{key:string,size:int,entity:string}>,db:bool,encrypted:bool}|null
	 */
	public static function latest_set( array $objects ) {
		$sets = array();
		foreach ( $objects as $o ) {
			$name = basename( (string) $o['key'] );
			if ( 1 !== preg_match( '/^backup_(\d{4}-\d{2}-\d{2}-\d{4})_.+_([0-9a-f]{12,16})-(db|plugins|themes|uploads|others|mu-plugins|more)(\d*)\.(gz|zip|crypt|gz\.crypt)$/', $name, $m ) ) {
				continue;
			}
			$id = $m[1] . '_' . $m[2];
			if ( ! isset( $sets[ $id ] ) ) {
				$sets[ $id ] = array( 'stamp' => $m[1], 'nonce' => $m[2], 'files' => array(), 'db' => false, 'encrypted' => false );
			}
			$sets[ $id ]['files'][] = array( 'key' => (string) $o['key'], 'size' => (int) $o['size'], 'entity' => $m[3] );
			if ( 'db' === $m[3] ) {
				$sets[ $id ]['db'] = true;
			}
			if ( false !== strpos( $m[5], 'crypt' ) ) {
				$sets[ $id ]['encrypted'] = true;
			}
		}
		// Newest first; a set without a database dump is never "the latest backup".
		krsort( $sets, SORT_STRING );
		foreach ( $sets as $set ) {
			if ( $set['db'] ) {
				usort(
					$set['files'],
					static function ( $a, $b ) {
						return strcmp( $a['key'], $b['key'] );
					}
				);
				return $set;
			}
		}

		return null;
	}

	/**
	 * Whether a site is due: never drilled, last drill over EVERY_DAYS ago,
	 * or last attempt skipped over RETRY_DAYS ago.
	 *
	 * @param array{state:string,recorded_at:int}|null $latest Latest drill row.
	 * @param int                                      $now    Time.
	 * @return bool
	 */
	public static function is_due( $latest, $now ) {
		if ( null === $latest ) {
			return true;
		}
		$age = (int) $now - (int) $latest['recorded_at'];

		return 'skipped' === $latest['state'] ? $age >= self::RETRY_DAYS * DAY_IN_SECONDS : $age >= self::EVERY_DAYS * DAY_IN_SECONDS;
	}

	/**
	 * Clean a result report from the drill agent.
	 *
	 * @param mixed $raw Body.
	 * @return array{job_id:string,status:string,mode:string,checks:array<string,bool>,reason:string,duration_s:int}|null
	 */
	public static function clean_result( $raw ) {
		if ( ! is_array( $raw ) || ! isset( $raw['job_id'], $raw['status'] ) || ! is_string( $raw['job_id'] ) || 1 !== preg_match( '/^drill-[0-9a-f]{16}$/', $raw['job_id'] ) ) {
			return null;
		}
		$status = in_array( $raw['status'], array( 'pass', 'fail', 'skipped' ), true ) ? $raw['status'] : null;
		if ( null === $status ) {
			return null;
		}
		$checks = array();
		foreach ( array( 'downloaded', 'archives_intact', 'database_imported', 'files_restored', 'home_page', 'title_matches', 'content_present', 'wiped' ) as $name ) {
			if ( isset( $raw['checks'][ $name ] ) ) {
				$checks[ $name ] = (bool) $raw['checks'][ $name ];
			}
		}

		return array(
			'job_id'     => $raw['job_id'],
			'status'     => $status,
			'mode'       => isset( $raw['mode'] ) && in_array( $raw['mode'], array( 'full', 'db_only' ), true ) ? $raw['mode'] : 'full',
			'checks'     => $checks,
			'reason'     => isset( $raw['reason'] ) && is_string( $raw['reason'] ) ? substr( sanitize_text_field( $raw['reason'] ), 0, 180 ) : '',
			'duration_s' => isset( $raw['duration_s'] ) ? max( 0, min( 86400, (int) $raw['duration_s'] ) ) : 0,
		);
	}

	/* --------------------------------------------------------------------
	 * Signed requests from the drill agent
	 * ------------------------------------------------------------------ */

	/**
	 * @return string
	 */
	private static function secret() {
		return defined( 'RW_MAINT_DRILL_SECRET' ) ? (string) constant( 'RW_MAINT_DRILL_SECRET' ) : '';
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public static function verify( WP_REST_Request $request ) {
		$secret = self::secret();
		if ( strlen( $secret ) < 32 ) {
			return new WP_Error( 'rw_drill_disabled', 'Restore drills are not set up on this hub.', array( 'status' => 503 ) );
		}
		$ts    = (string) $request->get_header( 'x-rw-drill-timestamp' );
		$nonce = (string) $request->get_header( 'x-rw-drill-nonce' );
		$sig   = (string) $request->get_header( 'x-rw-drill-signature' );
		if ( 1 !== preg_match( '/^\d{10}$/', $ts ) || abs( time() - (int) $ts ) > self::SKEW || 1 !== preg_match( '/^[A-Za-z0-9]{16,64}$/', $nonce ) ) {
			return new WP_Error( 'rw_drill_unsigned', 'Unsigned or stale drill request.', array( 'status' => 401 ) );
		}
		$expected = self::signature( $secret, $request->get_method(), $request->get_route(), $ts, $nonce, (string) $request->get_body() );
		if ( ! hash_equals( $expected, $sig ) ) {
			return new WP_Error( 'rw_drill_unsigned', 'Bad drill signature.', array( 'status' => 401 ) );
		}
		$seen_key = 'rw_drill_nonce_' . md5( $nonce );
		if ( false !== get_transient( $seen_key ) ) {
			return new WP_Error( 'rw_drill_replay', 'Drill request replayed.', array( 'status' => 401 ) );
		}
		set_transient( $seen_key, 1, 2 * self::SKEW );

		return true;
	}

	/**
	 * POST /reactwoo-maint/v1/drill/next: the current job (with fresh links)
	 * or nothing to do.
	 *
	 * @return array<string,mixed>
	 */
	public static function handle_next() {
		$job = get_option( self::JOB_OPTION, array() );
		$job = is_array( $job ) ? $job : array();
		if ( array() !== $job && (int) $job['created'] + self::JOB_SECONDS < time() ) {
			self::record( $job, array( 'status' => 'fail', 'mode' => 'full', 'checks' => array(), 'reason' => 'The drill did not report back in time.', 'duration_s' => 0 ) );
			$job = array();
		}
		if ( array() === $job ) {
			$job = self::due_job( time() );
		}
		if ( array() === $job ) {
			return array( 'schema' => 'maint.drill-job/v1', 'job' => null );
		}

		return array( 'schema' => 'maint.drill-job/v1', 'job' => self::with_links( $job ) );
	}

	/**
	 * POST /reactwoo-maint/v1/drill/result.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function handle_result( WP_REST_Request $request ) {
		$result = self::clean_result( $request->get_json_params() );
		$job    = get_option( self::JOB_OPTION, array() );
		if ( null === $result || ! is_array( $job ) || empty( $job['id'] ) || $job['id'] !== $result['job_id'] ) {
			return new WP_Error( 'rw_drill_result', 'No matching drill.', array( 'status' => 409 ) );
		}
		self::record( $job, $result );

		return array( 'recorded' => true );
	}

	/* --------------------------------------------------------------------
	 * Jobs
	 * ------------------------------------------------------------------ */

	/**
	 * Make a job for the next site that is due, if any.
	 *
	 * @param int $now  Time.
	 * @param int $user Only this client (manual run), or 0.
	 * @return array<string,mixed>
	 */
	public static function due_job( $now, $user = 0 ) {
		global $wpdb;
		$table = RW_Maint_DB::table( 'sites' );
		if ( ! RW_Maint_DB::table_exists( $table ) ) {
			return array();
		}
		$rows = $user > 0
			? $wpdb->get_results( $wpdb->prepare( "SELECT portal_site_id, user_id, site_url FROM {$table} WHERE status = 'active' AND user_id = %d ORDER BY portal_site_id ASC", (int) $user ), ARRAY_A ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name from RW_Maint_DB::table().
			: $wpdb->get_results( "SELECT portal_site_id, user_id, site_url FROM {$table} WHERE status = 'active' ORDER BY portal_site_id ASC", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name from RW_Maint_DB::table(); no input.

		// Oldest drill first; sites never drilled come first of all.
		$candidates = array();
		foreach ( (array) $rows as $r ) {
			$record = RW_Maint_Backup_Storage::stored( (int) $r['user_id'] );
			if ( null === $record ) {
				continue;
			}
			$latest = RW_Maint_Observations::latest( (int) $r['portal_site_id'], 'restore_drill' );
			if ( 0 === $user && ! self::is_due( $latest, (int) $now ) ) {
				continue;
			}
			$candidates[] = array( 'row' => $r, 'record' => $record, 'last' => null === $latest ? 0 : $latest['recorded_at'] );
		}
		usort(
			$candidates,
			static function ( $a, $b ) {
				return $a['last'] <=> $b['last'];
			}
		);

		foreach ( $candidates as $c ) {
			$dest    = RW_Maint_Backup_Storage::destination_for( $c['record'], (string) $c['row']['site_url'], (int) $c['row']['portal_site_id'] );
			$objects = RW_Maint_S3::list_objects( $dest['endpoint'], $dest['bucket'], $dest['folder'] . '/', $dest['access_key_id'], $dest['secret_access_key'] );
			$site    = (int) $c['row']['portal_site_id'];
			// Nothing to restore is a backup problem, reported by backup monitoring,
			// not a failed drill: record "skipped" (retried tomorrow), no incident.
			if ( is_wp_error( $objects ) ) {
				self::record( array( 'id' => self::new_id(), 'site' => $site, 'user' => (int) $c['row']['user_id'], 'created' => $now ), array( 'status' => 'skipped', 'mode' => 'full', 'checks' => array(), 'reason' => $objects->get_error_message(), 'duration_s' => 0 ) );
				continue;
			}
			$set = self::latest_set( $objects );
			if ( null === $set ) {
				self::record( array( 'id' => self::new_id(), 'site' => $site, 'user' => (int) $c['row']['user_id'], 'created' => $now ), array( 'status' => 'skipped', 'mode' => 'full', 'checks' => array(), 'reason' => 'No complete backup with a database in offsite storage yet.', 'duration_s' => 0 ) );
				continue;
			}
			if ( $set['encrypted'] ) {
				self::record( array( 'id' => self::new_id(), 'site' => $site, 'user' => (int) $c['row']['user_id'], 'created' => $now ), array( 'status' => 'skipped', 'mode' => 'full', 'checks' => array(), 'reason' => 'The backup is encrypted; the drill cannot read it.', 'duration_s' => 0 ) );
				continue;
			}
			$job = array(
				'id'      => self::new_id(),
				'site'    => $site,
				'user'    => (int) $c['row']['user_id'],
				'site_url' => (string) $c['row']['site_url'],
				'backup'  => $set['stamp'],
				'files'   => $set['files'],
				'created' => (int) $now,
			);
			update_option( self::JOB_OPTION, $job, false );
			if ( class_exists( 'RW_Maint_Audit' ) ) {
				RW_Maint_Audit::log( 'restore_drill_queued', array( 'portal_site_id' => $site, 'job' => $job['id'], 'backup' => $set['stamp'], 'files' => count( $set['files'] ) ) );
			}

			return $job;
		}

		return array();
	}

	/**
	 * The job as the agent sees it: fresh one-hour links, no keys.
	 *
	 * @param array<string,mixed> $job Job.
	 * @return array<string,mixed>
	 */
	private static function with_links( array $job ) {
		$record = RW_Maint_Backup_Storage::stored( (int) $job['user'] );
		$dest   = null === $record ? null : RW_Maint_Backup_Storage::destination_for( $record, (string) $job['site_url'], (int) $job['site'] );
		$files  = array();
		foreach ( (array) $job['files'] as $f ) {
			$files[] = array(
				'name'   => basename( (string) $f['key'] ),
				'entity' => (string) $f['entity'],
				'size'   => (int) $f['size'],
				'url'    => null === $dest ? '' : RW_Maint_S3::presign_get( $dest['endpoint'], $dest['bucket'], (string) $f['key'], $dest['access_key_id'], $dest['secret_access_key'], self::LINK_SECONDS, time() ),
			);
		}

		return array(
			'id'       => (string) $job['id'],
			'backup'   => (string) $job['backup'],
			'site_url' => (string) $job['site_url'],
			'files'    => $files,
			'expires'  => gmdate( 'c', time() + self::LINK_SECONDS ),
		);
	}

	/**
	 * Store the outcome, clear the job, and raise an incident on failure.
	 *
	 * @param array<string,mixed> $job    Job.
	 * @param array<string,mixed> $result Clean result.
	 * @return void
	 */
	private static function record( array $job, array $result ) {
		$site   = (int) $job['site'];
		$detail = substr( $result['mode'] . ( '' !== $result['reason'] ? ': ' . $result['reason'] : '' ), 0, 191 );
		RW_Maint_Observations::record( $site, 'restore_drill', (string) $result['status'], 'drill', isset( $job['created'] ) ? (int) $job['created'] : null, time(), $detail, (float) $result['duration_s'] );
		$current = get_option( self::JOB_OPTION, array() );
		if ( is_array( $current ) && isset( $current['id'], $job['id'] ) && $current['id'] === $job['id'] ) {
			delete_option( self::JOB_OPTION );
		}
		if ( class_exists( 'RW_Maint_Audit' ) ) {
			RW_Maint_Audit::log( 'restore_drill_' . $result['status'], array( 'portal_site_id' => $site, 'job' => (string) $job['id'], 'mode' => $result['mode'], 'reason' => $result['reason'], 'checks' => $result['checks'] ) );
		}
		if ( 'fail' === $result['status'] && class_exists( 'RW_Maint_Events' ) ) {
			RW_Maint_Events::restore_drill_failed( $site, (string) $job['id'], (string) $result['reason'] );
		}
	}

	/**
	 * @return string
	 */
	private static function new_id() {
		return 'drill-' . bin2hex( random_bytes( 8 ) );
	}

	/**
	 * wp rw-maint drill status
	 * wp rw-maint drill queue <user_id>   (drill one of this client's sites next)
	 * wp rw-maint drill cancel
	 *
	 * @param array<int,string>    $args  Positional.
	 * @param array<string,string> $assoc Named.
	 * @return void
	 */
	public static function cli( $args, $assoc ) {
		unset( $assoc );
		$cmd = isset( $args[0] ) ? $args[0] : 'status';
		if ( 'status' === $cmd ) {
			$job = get_option( self::JOB_OPTION, array() );
			WP_CLI::log( is_array( $job ) && ! empty( $job['id'] ) ? "Waiting for the drill account: {$job['id']}, site {$job['site']}, backup {$job['backup']}, " . count( (array) $job['files'] ) . ' files.' : 'No drill waiting.' );
			WP_CLI::log( strlen( self::secret() ) >= 32 ? 'Drill secret is set.' : 'RW_MAINT_DRILL_SECRET is missing or shorter than 32 characters.' );
			return;
		}
		if ( 'queue' === $cmd ) {
			$job = get_option( self::JOB_OPTION, array() );
			if ( is_array( $job ) && ! empty( $job['id'] ) ) {
				WP_CLI::error( 'A drill is already waiting. Run "wp rw-maint drill cancel" first.' );
			}
			$job = self::due_job( time(), isset( $args[1] ) ? absint( $args[1] ) : 0 );
			if ( array() === $job ) {
				WP_CLI::error( 'Nothing to drill: no site with a complete offsite backup (see the audit log for why).' );
			}
			WP_CLI::success( "Queued {$job['id']} for site {$job['site']} (backup {$job['backup']}). The drill account picks it up on its next run." );
			return;
		}
		if ( 'cancel' === $cmd ) {
			delete_option( self::JOB_OPTION );
			WP_CLI::success( 'Cleared.' );
			return;
		}
		WP_CLI::error( 'Use: status | queue [user_id] | cancel' );
	}
}
