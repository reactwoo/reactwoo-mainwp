<?php
/**
 * On-site snapshot of plugin files, theme files, and the database.
 *
 * MainWP 6.4.1 has no REST route that starts a backup. Its built-in backup
 * ability needs a WordPress application password, which this bridge does not
 * have. This snapshot needs no extra service. It lives on the same site, so a
 * disk failure or a compromised site can remove it with the site. It is a
 * rollback point for a bad update, not an offsite disaster copy. The
 * backup_ref is what a later report or rollback can carry.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Connector_Snapshot {
	const MAX_ARCHIVE_BYTES = 268435456;
	const MAX_EXPORT_BYTES  = 2147483648;
	const MAX_FILE_BYTES    = 33554432;
	const KEEP              = 3;
	const JOB_OPTION        = 'rw_connector_snapshot_job';
	const RUN_HOOK          = 'rw_connector_snapshot_run';
	const QUEUE_STALE       = 900;
	const RUN_STALE         = 3600;
	const DIR_MODE          = 0750;
	const FILE_MODE         = 0640;
	const ARCHIVE_MODE      = 0600;

	public static function register_routes() {
		register_rest_route(
			'reactwoo-connector/v2',
			'/snapshot',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'handle' ),
				'permission_callback' => array( 'RW_Connector_Signing', 'verify_request' ),
			)
		);

		register_rest_route(
			'reactwoo-connector/v2',
			'/snapshot-status',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'status' ),
				'permission_callback' => array( 'RW_Connector_Signing', 'verify_request' ),
			)
		);
	}

	/**
	 * Hook the background worker. Called from RW_Connector::register().
	 *
	 * @return void
	 */
	public static function register_hooks() {
		if ( function_exists( 'add_action' ) ) {
			add_action( self::RUN_HOOK, array( __CLASS__, 'run_job' ), 10, 1 );
		}
	}

	/**
	 * Queue a snapshot and return straight away. The work runs in WP-Cron.
	 *
	 * @param WP_REST_Request $request Signed request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle( WP_REST_Request $request ) {
		$site_id = (int) get_option( 'rw_connector_site_id' );
		if ( ! $site_id ) {
			return new WP_Error( 'rw_connector_not_connected', 'Connector is not enrolled.', array( 'status' => 404 ) );
		}

		$purpose = (string) $request->get_param( 'purpose' );
		if ( ! in_array( $purpose, array( 'customer', 'pre_update' ), true ) ) {
			$purpose = 'customer';
		}

		$job      = self::start_job( $purpose );
		$response = rest_ensure_response( $job );
		if ( is_object( $response ) && method_exists( $response, 'set_status' ) ) {
			$response->set_status( 202 );
		}

		return $response;
	}

	/**
	 * Signed progress check for one job.
	 *
	 * @param WP_REST_Request $request Signed request with job_id.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function status( WP_REST_Request $request ) {
		$site_id = (int) get_option( 'rw_connector_site_id' );
		if ( ! $site_id ) {
			return new WP_Error( 'rw_connector_not_connected', 'Connector is not enrolled.', array( 'status' => 404 ) );
		}

		$view = self::job_status( (string) $request->get_param( 'job_id' ) );
		if ( is_wp_error( $view ) ) {
			return $view;
		}

		return rest_ensure_response( $view );
	}

	/**
	 * @param string   $purpose customer|pre_update.
	 * @param int|null $now Unix time.
	 * @return array<string,mixed> Public job view.
	 */
	public static function start_job( $purpose, $now = null ) {
		$now = null === $now ? time() : (int) $now;
		$job = self::current_job( $now );
		if ( is_array( $job ) && in_array( $job['state'], array( 'queued', 'running' ), true ) ) {
			$view                    = self::public_job( $job );
			$view['already_running'] = true;
			return $view;
		}

		self::remove_partials( self::directory(), 0 );

		$reference = self::make_reference( $now );
		$job       = array(
			'job_id'      => $reference,
			'backup_ref'  => $reference,
			'state'       => 'queued',
			'purpose'     => (string) $purpose,
			'queued_at'   => $now,
			'started_at'  => 0,
			'finished_at' => 0,
			'result'      => array(),
			'error_code'  => '',
			'message'     => '',
		);
		update_option( self::JOB_OPTION, $job, false );

		if ( function_exists( 'wp_schedule_single_event' ) ) {
			wp_schedule_single_event( $now, self::RUN_HOOK, array( $reference ) );
		}
		// spawn_cron() ignores DISABLE_WP_CRON. When a host runs WP-Cron from a
		// system cron job, leave the work to it: a CLI run has no web time limit.
		if ( function_exists( 'spawn_cron' ) && ! ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) ) {
			spawn_cron();
		}

		return self::public_job( $job );
	}

	/**
	 * WP-Cron worker. Runs one queued job once.
	 *
	 * @param string $job_id Job id (the backup reference).
	 * @return void
	 */
	public static function run_job( $job_id ) {
		$job = get_option( self::JOB_OPTION );
		if ( ! is_array( $job ) || empty( $job['job_id'] ) || (string) $job_id !== (string) $job['job_id'] || 'queued' !== $job['state'] ) {
			return;
		}

		$job['state']      = 'running';
		$job['started_at'] = time();
		update_option( self::JOB_OPTION, $job, false );

		if ( function_exists( 'ignore_user_abort' ) ) {
			ignore_user_abort( true );
		}

		$result = self::capture( (string) $job['purpose'], (string) $job['job_id'] );
		self::finish_job( (string) $job['job_id'], $result );
	}

	/**
	 * Record the outcome of a job.
	 *
	 * @param string         $job_id Job id.
	 * @param array|WP_Error $result capture() result.
	 * @param int|null       $now Unix time.
	 * @return array<string,mixed>|null Stored job.
	 */
	public static function finish_job( $job_id, $result, $now = null ) {
		$job = get_option( self::JOB_OPTION );
		if ( ! is_array( $job ) || (string) $job_id !== (string) $job['job_id'] ) {
			return null;
		}
		$job['finished_at'] = null === $now ? time() : (int) $now;
		if ( is_wp_error( $result ) ) {
			$job['state']      = 'failed';
			$job['error_code'] = (string) $result->get_error_code();
			$job['message']    = (string) $result->get_error_message();
			$job['result']     = array();
		} else {
			$job['state']  = 'done';
			$job['result'] = array(
				'created_at' => isset( $result['created_at'] ) ? (string) $result['created_at'] : '',
				'bytes'      => isset( $result['bytes'] ) ? (int) $result['bytes'] : 0,
				'includes'   => isset( $result['includes'] ) && is_array( $result['includes'] ) ? array_values( $result['includes'] ) : array(),
			);
		}
		update_option( self::JOB_OPTION, $job, false );

		return $job;
	}

	/**
	 * @param string   $job_id Job id from the start response.
	 * @param int|null $now Unix time.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function job_status( $job_id, $now = null ) {
		$job_id = (string) $job_id;
		if ( ! self::valid_reference( $job_id ) ) {
			return new WP_Error( 'rw_snapshot_job_unknown', 'That snapshot job is not known on this website.', array( 'status' => 404 ) );
		}
		$job = self::current_job( null === $now ? time() : (int) $now );
		if ( is_array( $job ) && $job_id === (string) $job['job_id'] ) {
			return self::public_job( $job );
		}

		$stored = get_option( 'rw_connector_snapshots', array() );
		if ( is_array( $stored ) && isset( $stored[ $job_id ] ) && is_array( $stored[ $job_id ] ) ) {
			return array(
				'ok'         => true,
				'job_id'     => $job_id,
				'backup_ref' => $job_id,
				'state'      => 'done',
				'created_at' => isset( $stored[ $job_id ]['created_at'] ) ? (string) $stored[ $job_id ]['created_at'] : '',
				'bytes'      => isset( $stored[ $job_id ]['bytes'] ) ? (int) $stored[ $job_id ]['bytes'] : 0,
				'includes'   => isset( $stored[ $job_id ]['includes'] ) ? (array) $stored[ $job_id ]['includes'] : array(),
				'location'   => 'onsite',
			);
		}

		return new WP_Error( 'rw_snapshot_job_unknown', 'That snapshot job is not known on this website.', array( 'status' => 404 ) );
	}

	/**
	 * Current job with stale jobs turned into honest failures.
	 *
	 * @param int $now Unix time.
	 * @return array<string,mixed>|null
	 */
	public static function current_job( $now ) {
		$job = get_option( self::JOB_OPTION );
		if ( ! is_array( $job ) || empty( $job['job_id'] ) || empty( $job['state'] ) ) {
			return null;
		}

		$stale = false;
		if ( 'queued' === $job['state'] && (int) $now - (int) $job['queued_at'] > self::QUEUE_STALE ) {
			$stale             = true;
			$job['error_code'] = 'rw_snapshot_stalled';
			$job['message']    = 'The snapshot did not start. Scheduled tasks (WP-Cron) may not be running on this website. Nothing was kept.';
		} elseif ( 'running' === $job['state'] && (int) $now - (int) $job['started_at'] > self::RUN_STALE ) {
			$stale             = true;
			$job['error_code'] = 'rw_snapshot_stalled';
			$job['message']    = 'The snapshot did not finish in time. Nothing was kept.';
		}
		if ( $stale ) {
			$job['state']       = 'failed';
			$job['finished_at'] = (int) $now;
			update_option( self::JOB_OPTION, $job, false );
			self::remove_partials( self::directory(), 0 );
		}

		return $job;
	}

	/**
	 * @param array<string,mixed> $job Stored job.
	 * @return array<string,mixed>
	 */
	public static function public_job( array $job ) {
		$view = array(
			'ok'         => 'failed' !== $job['state'],
			'job_id'     => (string) $job['job_id'],
			'backup_ref' => (string) $job['backup_ref'],
			'state'      => (string) $job['state'],
			'purpose'    => (string) $job['purpose'],
			'queued_at'  => (int) $job['queued_at'],
			'started_at' => (int) $job['started_at'],
			'location'   => 'onsite',
		);
		if ( 'done' === $job['state'] && is_array( $job['result'] ) ) {
			$view = array_merge( $view, $job['result'] );
		}
		if ( 'failed' === $job['state'] ) {
			$view['error_code'] = (string) $job['error_code'];
			$view['message']    = (string) $job['message'];
		}

		return $view;
	}

	/**
	 * @return string Snapshot directory.
	 */
	public static function directory() {
		$content = defined( 'WP_CONTENT_DIR' ) ? rtrim( WP_CONTENT_DIR, '/\\' ) : sys_get_temp_dir();
		return $content . '/reactwoo-private/snapshots';
	}

	/**
	 * Make a private folder: created and tightened to DIR_MODE.
	 *
	 * @param string $directory Folder.
	 * @return bool
	 */
	public static function ensure_private_dir( $directory ) {
		if ( ! is_dir( $directory ) && ! mkdir( $directory, self::DIR_MODE, true ) && ! is_dir( $directory ) ) {
			return false;
		}
		chmod( $directory, self::DIR_MODE );

		return true;
	}

	/**
	 * Remove leftover partial files from an interrupted run.
	 *
	 * @param string $directory Snapshot folder.
	 * @param int    $min_age Only remove files at least this many seconds old.
	 * @return int Files removed.
	 */
	public static function remove_partials( $directory, $min_age = 0 ) {
		$directory = rtrim( (string) $directory, '/\\' );
		if ( ! is_dir( $directory ) ) {
			return 0;
		}
		$removed = 0;
		$found   = array_merge(
			(array) glob( $directory . '/.partial-*.sql' ),
			(array) glob( $directory . '/rwsnap_*.zip.partial*' )
		);
		foreach ( $found as $file ) {
			if ( is_string( $file ) && is_file( $file ) && time() - (int) filemtime( $file ) >= (int) $min_age ) {
				unlink( $file );
				++$removed;
			}
		}

		return $removed;
	}

	/**
	 * @param string      $purpose customer|pre_update.
	 * @param string|null $reference Backup reference from the job.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function capture( $purpose, $reference = null ) {
		if ( ! defined( 'WP_CONTENT_DIR' ) || ! defined( 'WP_PLUGIN_DIR' ) ) {
			return new WP_Error( 'rw_snapshot_failed', 'The snapshot was not saved because the website paths are not available.', array( 'status' => 500 ) );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 900 );
		}

		$directory = self::directory();
		if ( ! self::ensure_private_dir( dirname( $directory ) ) || ! self::ensure_private_dir( $directory ) ) {
			return new WP_Error( 'rw_snapshot_failed', 'The snapshot folder could not be created.', array( 'status' => 500 ) );
		}
		self::deny_web_access( dirname( $directory ) );
		self::deny_web_access( $directory );

		try {
			$token = bin2hex( random_bytes( 4 ) );
		} catch ( Exception $e ) {
			$token = substr( md5( uniqid( '', true ) ), 0, 8 );
		}
		$sql = $directory . '/.partial-' . $token . '.sql';

		global $wpdb;
		// The size cap applies to the finished zip. This raw export ceiling only
		// stops a runaway export from filling the disk.
		$exported = self::export_database( $wpdb, $sql, self::max_export_bytes() );
		if ( is_wp_error( $exported ) ) {
			if ( is_file( $sql ) ) {
				unlink( $sql );
			}
			return $exported;
		}

		$themes = function_exists( 'get_theme_root' ) ? (string) get_theme_root() : rtrim( WP_CONTENT_DIR, '/\\' ) . '/themes';
		$meta   = array(
			'purpose'        => (string) $purpose,
			'omitted_tables' => $exported['omitted'],
		);
		if ( null !== $reference && self::valid_reference( $reference ) ) {
			$meta['backup_ref'] = (string) $reference;
		}
		$result = self::build_archive(
			$directory,
			array(
				array(
					'name' => 'plugins',
					'path' => WP_PLUGIN_DIR,
				),
				array(
					'name' => 'themes',
					'path' => $themes,
				),
			),
			$sql,
			$meta
		);
		if ( is_file( $sql ) ) {
			unlink( $sql );
		}

		return $result;
	}

	/**
	 * @param int|null $now     Unix time.
	 * @param string|null $entropy Hex entropy.
	 * @return string
	 */
	public static function make_reference( $now = null, $entropy = null ) {
		$now = null === $now ? time() : (int) $now;
		if ( null === $entropy || '' === (string) $entropy ) {
			try {
				$entropy = bin2hex( random_bytes( 8 ) );
			} catch ( Exception $e ) {
				$entropy = substr( md5( uniqid( '', true ) ), 0, 8 );
			}
		}
		$entropy = strtolower( (string) preg_replace( '/[^a-f0-9]/', '', (string) $entropy ) );
		$entropy = substr( str_pad( $entropy, 8, '0' ), 0, 32 );

		return 'rwsnap_' . gmdate( 'Ymd\\THis\\Z', $now ) . '_' . $entropy;
	}

	/**
	 * @param string $reference Candidate reference.
	 * @return bool
	 */
	public static function valid_reference( $reference ) {
		return 1 === preg_match( '/^rwsnap_[0-9]{8}T[0-9]{6}Z_[a-f0-9]{8,32}$/', (string) $reference );
	}

	/**
	 * @param string               $directory Destination directory.
	 * @param array<int,array{name:string,path:string}> $trees Named source trees.
	 * @param string               $sql_path SQL file to store as database.sql.
	 * @param array<string,mixed>  $meta Manifest fields. No absolute paths.
	 * @param array<string,int>    $limits Optional max_file_bytes and max_archive_bytes.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function build_archive( $directory, array $trees, $sql_path, array $meta = array(), array $limits = array() ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'rw_snapshot_unavailable', 'This website cannot save a snapshot because the PHP zip extension is not available.', array( 'status' => 500 ) );
		}
		if ( ! is_file( $sql_path ) || filesize( $sql_path ) < 1 ) {
			return new WP_Error( 'rw_snapshot_failed', 'The snapshot was not saved because the database export was empty.', array( 'status' => 500 ) );
		}
		if ( empty( $trees ) ) {
			return new WP_Error( 'rw_snapshot_failed', 'The snapshot was not saved because there were no files to include.', array( 'status' => 500 ) );
		}

		$directory = rtrim( (string) $directory, '/\\' );
		if ( ! self::ensure_private_dir( $directory ) ) {
			return new WP_Error( 'rw_snapshot_failed', 'The snapshot folder could not be created.', array( 'status' => 500 ) );
		}
		self::deny_web_access( $directory );

		$max_file    = isset( $limits['max_file_bytes'] ) ? (int) $limits['max_file_bytes'] : self::max_file_bytes();
		$max_archive = isset( $limits['max_archive_bytes'] ) ? (int) $limits['max_archive_bytes'] : self::max_archive_bytes();
		$reference   = isset( $meta['backup_ref'] ) && self::valid_reference( $meta['backup_ref'] ) ? (string) $meta['backup_ref'] : self::make_reference();
		$partial     = $directory . '/' . $reference . '.zip.partial';
		$final       = $directory . '/' . $reference . '.zip';
		$skipped     = array();
		$includes    = array( 'database' );

		$zip = new ZipArchive();
		if ( true !== $zip->open( $partial, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			return new WP_Error( 'rw_snapshot_failed', 'The snapshot was not saved because the archive could not be opened.', array( 'status' => 500 ) );
		}

		foreach ( $trees as $tree ) {
			$name = isset( $tree['name'] ) ? (string) $tree['name'] : '';
			$path = isset( $tree['path'] ) ? (string) $tree['path'] : '';
			if ( ! in_array( $name, array( 'plugins', 'themes' ), true ) || ! is_dir( $path ) ) {
				$zip->close();
				if ( is_file( $partial ) ) {
					unlink( $partial );
				}
				return new WP_Error( 'rw_snapshot_failed', 'The snapshot was not saved because the plugin or theme files could not be read.', array( 'status' => 500 ) );
			}
			$added = self::add_tree( $zip, $path, $name, $skipped, $max_file );
			if ( is_wp_error( $added ) ) {
				$zip->close();
				if ( is_file( $partial ) ) {
					unlink( $partial );
				}
				return $added;
			}
			$includes[] = $name;
		}

		$zip->addFile( $sql_path, 'database.sql' );
		$created = gmdate( 'c' );
		$manifest = array(
			'backup_ref'     => $reference,
			'created_at'     => $created,
			'purpose'        => isset( $meta['purpose'] ) ? (string) $meta['purpose'] : 'customer',
			'includes'       => $includes,
			'location'       => 'onsite',
			'omitted_tables' => isset( $meta['omitted_tables'] ) && is_array( $meta['omitted_tables'] ) ? array_values( $meta['omitted_tables'] ) : array(),
			'skipped_count'  => count( $skipped ),
			'skipped'        => array_slice( $skipped, 0, 50 ),
			'rollback'       => array(
				'supported' => false,
				'note'      => 'This reference identifies an on-site snapshot. Restoring it is a later step.',
			),
		);
		$encoded = function_exists( 'wp_json_encode' ) ? wp_json_encode( $manifest ) : json_encode( $manifest );
		$zip->addFromString( 'manifest.json', (string) $encoded );
		$zip->close();

		clearstatcache( true, $partial );
		$bytes = is_file( $partial ) ? (int) filesize( $partial ) : 0;
		if ( $bytes < 1 ) {
			self::remove_partials( $directory, 0 );
			return new WP_Error( 'rw_snapshot_failed', 'The snapshot was not saved because the archive could not be written. Nothing was kept.', array( 'status' => 500 ) );
		}
		if ( $bytes > $max_archive ) {
			if ( is_file( $partial ) ) {
				unlink( $partial );
			}
			self::remove_partials( $directory, 0 );
			return new WP_Error(
				'rw_snapshot_too_large',
				'The snapshot was not saved because the archive would be larger than the ' . self::format_mb( $max_archive ) . ' limit. Nothing was kept.',
				array( 'status' => 500 )
			);
		}
		chmod( $partial, self::ARCHIVE_MODE );
		if ( is_file( $final ) ) {
			unlink( $final );
		}
		if ( ! rename( $partial, $final ) ) {
			if ( is_file( $partial ) ) {
				unlink( $partial );
			}
			return new WP_Error( 'rw_snapshot_failed', 'The snapshot was not saved.', array( 'status' => 500 ) );
		}

		chmod( $final, self::ARCHIVE_MODE );
		self::prune( $directory, self::KEEP );
		self::remember( $reference, $created, $bytes, $includes, (string) $manifest['purpose'] );

		return array(
			'ok'         => true,
			'backup_ref' => $reference,
			'created_at' => $created,
			'bytes'      => $bytes,
			'includes'   => $includes,
			'location'   => 'onsite',
			'purpose'    => (string) $manifest['purpose'],
		);
	}

	/**
	 * @param object $wpdb Database handle.
	 * @param string $destination SQL path.
	 * @param int    $max_bytes Abort above this size.
	 * @return array{omitted:string[]}|WP_Error
	 */
	public static function export_database( $wpdb, $destination, $max_bytes ) {
		if ( ! is_object( $wpdb ) || ! isset( $wpdb->prefix ) || ! method_exists( $wpdb, 'get_results' ) || ! method_exists( $wpdb, 'get_col' ) ) {
			return new WP_Error( 'rw_snapshot_failed', 'The snapshot was not saved because the database could not be read.', array( 'status' => 500 ) );
		}
		$prefix = (string) $wpdb->prefix;
		if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $prefix ) ) {
			return new WP_Error( 'rw_snapshot_failed', 'The snapshot was not saved because the database could not be read.', array( 'status' => 500 ) );
		}

		$handle = fopen( $destination, 'wb' );
		if ( false === $handle ) {
			return new WP_Error( 'rw_snapshot_failed', 'The snapshot was not saved because the database export could not be written.', array( 'status' => 500 ) );
		}
		chmod( $destination, self::ARCHIVE_MODE );

		fwrite( $handle, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n" );
		$omitted = array();
		$tables  = $wpdb->get_col( 'SHOW TABLES' );
		if ( ! is_array( $tables ) ) {
			fclose( $handle );
			return new WP_Error( 'rw_snapshot_failed', 'The snapshot was not saved because the database could not be read.', array( 'status' => 500 ) );
		}

		foreach ( $tables as $table ) {
			$table = (string) $table;
			if ( 0 !== strpos( $table, $prefix ) || ! preg_match( '/^[A-Za-z0-9_]+$/', $table ) ) {
				continue;
			}
			$suffix = self::omitted_suffix( substr( $table, strlen( $prefix ) ) );
			if ( '' !== $suffix ) {
				$omitted[] = $suffix;
				continue;
			}
			$create = $wpdb->get_row( 'SHOW CREATE TABLE `' . $table . '`', ARRAY_A );
			$create_sql = '';
			if ( is_array( $create ) ) {
				foreach ( $create as $key => $value ) {
					if ( is_string( $key ) && false !== stripos( $key, 'create' ) && is_string( $value ) ) {
						$create_sql = $value;
						break;
					}
				}
			}
			if ( '' === $create_sql ) {
				fclose( $handle );
				return new WP_Error( 'rw_snapshot_failed', 'The snapshot was not saved because a database table could not be read.', array( 'status' => 500 ) );
			}
			fwrite( $handle, 'DROP TABLE IF EXISTS `' . $table . "`;\n" . $create_sql . ";\n" );

			$offset = 0;
			while ( true ) {
				$rows = $wpdb->get_results( 'SELECT * FROM `' . $table . '` LIMIT ' . (int) $offset . ', 100', ARRAY_A );
				if ( ! is_array( $rows ) || empty( $rows ) ) {
					break;
				}
				foreach ( $rows as $row ) {
					if ( ! is_array( $row ) ) {
						continue;
					}
					fwrite( $handle, self::insert_sql( $table, $row ) . "\n" );
				}
				$offset += 100;
				$written = ftell( $handle );
				if ( false !== $written && $written > $max_bytes ) {
					fclose( $handle );
					return new WP_Error( 'rw_snapshot_too_large', 'The snapshot was not saved because the database export passed the ' . self::format_mb( $max_bytes ) . ' safety limit. Nothing was kept.', array( 'status' => 500 ) );
				}
				if ( count( $rows ) < 100 ) {
					break;
				}
			}
		}

		fwrite( $handle, "SET FOREIGN_KEY_CHECKS=1;\n" );
		fclose( $handle );

		return array( 'omitted' => array_values( array_unique( $omitted ) ) );
	}

	/**
	 * @param string $directory Snapshot directory.
	 * @param int    $keep How many archives to retain.
	 * @return void
	 */
	public static function prune( $directory, $keep ) {
		$files = glob( rtrim( (string) $directory, '/\\' ) . '/rwsnap_*.zip' );
		if ( ! is_array( $files ) ) {
			return;
		}
		foreach ( $files as $file ) {
			if ( is_file( $file ) ) {
				chmod( $file, self::ARCHIVE_MODE );
			}
		}
		if ( count( $files ) <= (int) $keep ) {
			return;
		}
		usort(
			$files,
			function ( $left, $right ) {
				return filemtime( $right ) <=> filemtime( $left );
			}
		);
		foreach ( array_slice( $files, (int) $keep ) as $old ) {
			if ( is_file( $old ) ) {
				unlink( $old );
			}
		}
	}

	/**
	 * @param string $directory Snapshot directory.
	 * @return void
	 */
	public static function deny_web_access( $directory ) {
		$directory = rtrim( (string) $directory, '/\\' );
		$htaccess  = $directory . '/.htaccess';
		if ( ! is_file( $htaccess ) ) {
			file_put_contents(
				$htaccess,
				"<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n"
			);
		}
		$web_config = $directory . '/web.config';
		if ( ! is_file( $web_config ) ) {
			file_put_contents(
				$web_config,
				"<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n  <system.webServer>\n    <authorization>\n      <deny users=\"*\" />\n    </authorization>\n  </system.webServer>\n</configuration>\n"
			);
		}
		$index = $directory . '/index.php';
		if ( ! is_file( $index ) ) {
			file_put_contents( $index, "<?php\n// Silence is golden.\n" );
		}
		foreach ( array( $htaccess, $web_config, $index ) as $file ) {
			if ( is_file( $file ) ) {
				chmod( $file, self::FILE_MODE );
			}
		}
	}

	/**
	 * @param ZipArchive $zip Archive.
	 * @param string     $root Absolute source directory.
	 * @param string     $prefix Zip folder name.
	 * @param array      $skipped Skipped files, relative only.
	 * @param int        $max_file Bytes.
	 * @return true|WP_Error
	 */
	private static function add_tree( ZipArchive $zip, $root, $prefix, array &$skipped, $max_file ) {
		$root_real = realpath( $root );
		if ( false === $root_real || ! is_dir( $root_real ) ) {
			return new WP_Error( 'rw_snapshot_failed', 'The snapshot was not saved because the plugin or theme files could not be read.', array( 'status' => 500 ) );
		}

		$stack = array( $root_real );
		while ( ! empty( $stack ) ) {
			$dir   = array_pop( $stack );
			$items = scandir( $dir );
			if ( ! is_array( $items ) ) {
				continue;
			}
			foreach ( $items as $item ) {
				if ( '.' === $item || '..' === $item ) {
					continue;
				}
				$path = $dir . DIRECTORY_SEPARATOR . $item;
				$rel  = self::relative_path( $root_real, $path );
				if ( '' === $rel || false !== strpos( $rel, '..' ) ) {
					continue;
				}
				if ( is_link( $path ) ) {
					$skipped[] = array(
						'path'   => $prefix . '/' . $rel,
						'reason' => 'symlink',
					);
					continue;
				}
				if ( is_dir( $path ) ) {
					if ( in_array( $item, array( 'cache', 'node_modules', '.git', 'upgrade' ), true ) ) {
						$skipped[] = array(
							'path'   => $prefix . '/' . $rel,
							'reason' => 'excluded',
						);
						continue;
					}
					$stack[] = $path;
					continue;
				}
				if ( ! is_file( $path ) ) {
					continue;
				}
				$real = realpath( $path );
				if ( false === $real || 0 !== strpos( $real, $root_real . DIRECTORY_SEPARATOR ) ) {
					$skipped[] = array(
						'path'   => $prefix . '/' . $rel,
						'reason' => 'outside',
					);
					continue;
				}
				$size = filesize( $real );
				if ( false !== $size && $size > $max_file ) {
					$skipped[] = array(
						'path'   => $prefix . '/' . $rel,
						'reason' => 'too_large',
					);
					continue;
				}
				$zip->addFile( $real, $prefix . '/' . str_replace( '\\', '/', $rel ) );
			}
		}

		return true;
	}

	/**
	 * @param string $root Absolute root.
	 * @param string $path File path.
	 * @return string
	 */
	private static function relative_path( $root, $path ) {
		$root = rtrim( str_replace( '\\', '/', (string) $root ), '/' );
		$path = str_replace( '\\', '/', (string) $path );
		if ( 0 !== strpos( $path, $root . '/' ) ) {
			return '';
		}

		return substr( $path, strlen( $root ) + 1 );
	}

	/**
	 * @param string $suffix Table name without the WordPress prefix.
	 * @return string Omitted suffix, or empty when the table is included.
	 */
	public static function omitted_suffix( $suffix ) {
		$skip = array(
			'actionscheduler_logs',
			'woocommerce_sessions',
			'wc_sessions',
			'wfhits',
			'wflogins',
			'wftrafficrates',
			'wfstatus',
		);

		return in_array( (string) $suffix, $skip, true ) ? (string) $suffix : '';
	}

	/**
	 * @param string              $table Table name, already validated.
	 * @param array<string,mixed> $row Row.
	 * @return string
	 */
	private static function insert_sql( $table, array $row ) {
		$columns = array();
		$values  = array();
		foreach ( $row as $column => $value ) {
			$column = (string) $column;
			if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $column ) ) {
				continue;
			}
			$columns[] = '`' . $column . '`';
			if ( null === $value ) {
				$values[] = 'NULL';
				continue;
			}
			$values[] = "'" . self::sql_escape( (string) $value ) . "'";
		}

		return 'INSERT INTO `' . $table . '` (' . implode( ',', $columns ) . ') VALUES (' . implode( ',', $values ) . ');';
	}

	/**
	 * @param string $value Raw value.
	 * @return string
	 */
	private static function sql_escape( $value ) {
		return str_replace(
			array( '\\', "'", "\n", "\r", "\x00", "\x1a" ),
			array( '\\\\', "\\'", '\\n', '\\r', '\\0', '\\Z' ),
			$value
		);
	}

	/**
	 * @param string $reference Reference.
	 * @param string $created ISO time.
	 * @param int    $bytes Size.
	 * @param array  $includes Included parts.
	 * @param string $purpose Purpose.
	 * @return void
	 */
	private static function remember( $reference, $created, $bytes, array $includes, $purpose ) {
		if ( ! function_exists( 'get_option' ) || ! function_exists( 'update_option' ) ) {
			return;
		}
		$stored = get_option( 'rw_connector_snapshots', array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		$stored[ $reference ] = array(
			'created_at' => $created,
			'bytes'      => (int) $bytes,
			'includes'   => array_values( $includes ),
			'purpose'    => $purpose,
			'location'   => 'onsite',
		);
		if ( count( $stored ) > 10 ) {
			$stored = array_slice( $stored, -10, null, true );
		}
		update_option( 'rw_connector_snapshots', $stored, false );
	}

	/**
	 * @return int
	 */
	private static function max_archive_bytes() {
		$limit = self::MAX_ARCHIVE_BYTES;
		if ( function_exists( 'apply_filters' ) ) {
			$limit = (int) apply_filters( 'rw_connector_snapshot_max_bytes', $limit );
		}

		return $limit > 0 ? $limit : self::MAX_ARCHIVE_BYTES;
	}

	/**
	 * Disk-safety ceiling for the uncompressed database export.
	 *
	 * @return int
	 */
	private static function max_export_bytes() {
		$limit = self::MAX_EXPORT_BYTES;
		if ( function_exists( 'apply_filters' ) ) {
			$limit = (int) apply_filters( 'rw_connector_snapshot_max_export_bytes', $limit );
		}

		return $limit > 0 ? $limit : self::MAX_EXPORT_BYTES;
	}

	/**
	 * @param int $bytes Bytes.
	 * @return string e.g. "256 MB".
	 */
	public static function format_mb( $bytes ) {
		return (string) (int) round( (int) $bytes / 1048576 ) . ' MB';
	}

	/**
	 * @return int
	 */
	private static function max_file_bytes() {
		$limit = self::MAX_FILE_BYTES;
		if ( function_exists( 'apply_filters' ) ) {
			$limit = (int) apply_filters( 'rw_connector_snapshot_max_file_bytes', $limit );
		}

		return $limit > 0 ? $limit : self::MAX_FILE_BYTES;
	}
}
