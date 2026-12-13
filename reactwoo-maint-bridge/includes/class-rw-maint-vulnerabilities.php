<?php
/**
 * Daily vulnerability check (ReactWoo Connect P3-07, ADR-011).
 *
 * Once a day maint downloads the Wordfence Intelligence v3 Scanner Feed
 * (free, needs an API key: RW_MAINT_WFI_API_KEY in wp-config.php) and
 * compares it with the plugins, themes and WordPress version MainWP already
 * knows for every managed site. Nothing runs on the sites.
 *
 * - New findings become observations ('vuln', state 'found', value = CVSS).
 * - Findings that have gone (updated or removed) become 'resolved'.
 * - High and critical findings raise one Flow incident per site and
 *   vulnerability ('vuln_found'), with the version that fixes it.
 *
 * The feed is large, so it is downloaded to a private file and read one
 * record at a time; only records naming software we manage are decoded.
 *
 * Vulnerability data: Wordfence Intelligence, used under its terms
 * (https://www.wordfence.com/wordfence-intelligence-terms-and-conditions/).
 * Reports that show it must say so.
 *
 * @package ReactWoo_Maint_Bridge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Maint_Vulnerabilities {

	const HOOK        = 'rw_maint_vulnerabilities_daily';
	const FEED_URL    = 'https://www.wordfence.com/api/intelligence/v3/vulnerabilities/scanner';
	const FINDINGS    = 'rw_maint_vuln_findings';
	const FEED_META   = 'rw_maint_vuln_feed';
	const STATUS      = 'rw_maint_vuln_status';
	const ALERT_SCORE = 7.0;
	const ATTRIBUTION = 'Vulnerability data: Wordfence Intelligence';

	public static function register() {
		add_action( self::HOOK, array( __CLASS__, 'run_daily' ) );
		if ( function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 1800, 'daily', self::HOOK );
		}
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
			WP_CLI::add_command( 'rw-maint vulnerabilities', array( __CLASS__, 'cli' ) );
		}
	}

	/* --------------------------------------------------------------------
	 * Pure parts
	 * ------------------------------------------------------------------ */

	/**
	 * Is $version inside one Wordfence affected range?
	 * "*" means unbounded.
	 *
	 * @param string              $version Installed version.
	 * @param array<string,mixed> $range   from_version, from_inclusive, to_version, to_inclusive.
	 * @return bool
	 */
	public static function in_range( $version, array $range ) {
		$version = trim( (string) $version );
		if ( '' === $version ) {
			return false;
		}
		$from = isset( $range['from_version'] ) ? (string) $range['from_version'] : '*';
		$to   = isset( $range['to_version'] ) ? (string) $range['to_version'] : '*';
		if ( '*' !== $from && '' !== $from ) {
			$cmp = version_compare( $version, $from );
			if ( $cmp < 0 || ( 0 === $cmp && empty( $range['from_inclusive'] ) ) ) {
				return false;
			}
		}
		if ( '*' !== $to && '' !== $to ) {
			$cmp = version_compare( $version, $to );
			if ( $cmp > 0 || ( 0 === $cmp && empty( $range['to_inclusive'] ) ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Findings in one feed record for an inventory.
	 *
	 * @param array<string,mixed>                          $record    Feed record.
	 * @param array<string,array<int,array{site:int,version:string}>> $inventory "type:slug" => installs.
	 * @return array<int,array<string,mixed>>
	 */
	public static function match_record( array $record, array $inventory ) {
		$out = array();
		if ( empty( $record['id'] ) || empty( $record['software'] ) || ! is_array( $record['software'] ) ) {
			return $out;
		}
		$score  = isset( $record['cvss']['score'] ) && is_numeric( $record['cvss']['score'] ) ? (float) $record['cvss']['score'] : null;
		$rating = isset( $record['cvss']['rating'] ) && is_string( $record['cvss']['rating'] ) ? $record['cvss']['rating'] : '';
		foreach ( $record['software'] as $sw ) {
			if ( ! is_array( $sw ) || empty( $sw['type'] ) || empty( $sw['slug'] ) || empty( $sw['affected_versions'] ) || ! is_array( $sw['affected_versions'] ) ) {
				continue;
			}
			$key = strtolower( (string) $sw['type'] ) . ':' . strtolower( (string) $sw['slug'] );
			if ( ! isset( $inventory[ $key ] ) ) {
				continue;
			}
			foreach ( $inventory[ $key ] as $install ) {
				foreach ( $sw['affected_versions'] as $range ) {
					if ( is_array( $range ) && self::in_range( $install['version'], $range ) ) {
						$patched = isset( $sw['patched_versions'] ) && is_array( $sw['patched_versions'] ) ? array_values( array_filter( array_map( 'strval', $sw['patched_versions'] ) ) ) : array();
						$out[]   = array(
							'site'     => (int) $install['site'],
							'vuln_id'  => substr( (string) $record['id'], 0, 64 ),
							'type'     => strtolower( (string) $sw['type'] ),
							'slug'     => strtolower( (string) $sw['slug'] ),
							'version'  => (string) $install['version'],
							'title'    => isset( $record['title'] ) ? substr( wp_strip_all_tags( (string) $record['title'] ), 0, 160 ) : '',
							'score'    => $score,
							'rating'   => $rating,
							'cve'      => isset( $record['cve'] ) && is_string( $record['cve'] ) ? substr( $record['cve'], 0, 24 ) : '',
							'fixed_in' => self::lowest_fix_above( $patched, (string) $install['version'] ),
						);
						break;
					}
				}
			}
		}

		return $out;
	}

	/**
	 * The smallest patched version newer than what is installed.
	 *
	 * @param array<int,string> $patched Patched versions.
	 * @param string            $version Installed.
	 * @return string '' when there is no fix yet.
	 */
	public static function lowest_fix_above( array $patched, $version ) {
		$best = '';
		foreach ( $patched as $p ) {
			if ( version_compare( $p, $version, '>' ) && ( '' === $best || version_compare( $p, $best, '<' ) ) ) {
				$best = $p;
			}
		}

		return $best;
	}

	/**
	 * Plugin/theme list from MainWP (JSON or serialized; keyed by file or a list).
	 *
	 * @param mixed  $blob Raw value.
	 * @param string $type plugin or theme.
	 * @return array<int,array{slug:string,version:string}>
	 */
	public static function components( $blob, $type ) {
		if ( is_string( $blob ) ) {
			$trim = trim( $blob );
			if ( '' !== $trim && ( '[' === $trim[0] || '{' === $trim[0] ) ) {
				$blob = json_decode( $trim, true );
			} elseif ( preg_match( '/^(a|O):\d+:/', $trim ) ) {
				$blob = unserialize( $trim, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- MainWP stores serialized arrays; no objects allowed.
			}
		}
		if ( ! is_array( $blob ) ) {
			return array();
		}
		$out = array();
		foreach ( $blob as $index => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$raw = isset( $row['slug'] ) && is_scalar( $row['slug'] ) ? (string) $row['slug'] : ( is_string( $index ) ? $index : '' );
			$ver = '';
			foreach ( array( 'version', 'Version' ) as $k ) {
				if ( isset( $row[ $k ] ) && is_scalar( $row[ $k ] ) ) {
					$ver = trim( (string) $row[ $k ] );
					break;
				}
			}
			// Plugins are "folder/file.php" (or "file.php"); the feed uses the folder.
			$slug = 'plugin' === $type ? preg_replace( '/\.php$/', '', strtok( $raw, '/' ) ) : $raw;
			$slug = strtolower( trim( (string) $slug ) );
			if ( '' !== $slug && '' !== $ver && 1 === preg_match( '/^[a-z0-9._-]+$/', $slug ) ) {
				$out[] = array( 'slug' => $slug, 'version' => $ver );
			}
		}

		return $out;
	}

	/**
	 * Read a feed file one top-level record at a time. Only records whose
	 * text names a slug in $wanted are decoded.
	 *
	 * @param string                $file   Path.
	 * @param array<string,bool>    $wanted Slugs (lower case) => true.
	 * @param callable              $each   Called with each decoded record.
	 * @return int|false Records read, or false when the file is not a feed.
	 */
	public static function each_record( $file, array $wanted, callable $each ) {
		$fh = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming a large local file.
		if ( ! $fh ) {
			return false;
		}
		$depth   = 0;
		$in_str  = false;
		$escape  = false;
		$buf     = '';
		$count   = 0;
		$started = false;
		while ( ! feof( $fh ) ) {
			$chunk = (string) fread( $fh, 1048576 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$len   = strlen( $chunk );
			$from  = 0;
			for ( $i = 0; $i < $len; $i++ ) {
				$ch = $chunk[ $i ];
				if ( $in_str ) {
					if ( $escape ) {
						$escape = false;
					} elseif ( '\\' === $ch ) {
						$escape = true;
					} elseif ( '"' === $ch ) {
						$in_str = false;
					}
					continue;
				}
				if ( '"' === $ch ) {
					$in_str = true;
				} elseif ( '{' === $ch || '[' === $ch ) {
					++$depth;
					if ( 2 === $depth && '{' === $ch ) {
						$from = $i;
						$buf  = '';
						$started = true;
					}
				} elseif ( '}' === $ch || ']' === $ch ) {
					if ( 2 === $depth && $started && '}' === $ch ) {
						$buf    .= substr( $chunk, $from, $i - $from + 1 );
						$started = false;
						++$count;
						if ( preg_match_all( '/"slug"\s*:\s*"([^"]+)"/', $buf, $m ) && array() !== array_intersect_key( array_flip( array_map( 'strtolower', $m[1] ) ), $wanted ) ) {
							$record = json_decode( $buf, true );
							if ( is_array( $record ) ) {
								call_user_func( $each, $record );
							}
						}
						$buf = '';
					}
					--$depth;
				}
			}
			if ( $started ) {
				$buf .= substr( $chunk, $from );
				$from = 0;
			}
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return $count > 0 ? $count : false;
	}

	/**
	 * New and resolved findings between two runs.
	 *
	 * @param array<string,array<string,mixed>> $before key => finding.
	 * @param array<string,array<string,mixed>> $after  key => finding.
	 * @return array{new:array<string,array<string,mixed>>,resolved:array<string,array<string,mixed>>}
	 */
	public static function diff( array $before, array $after ) {
		return array(
			'new'      => array_diff_key( $after, $before ),
			'resolved' => array_diff_key( $before, $after ),
		);
	}

	/**
	 * @param array<string,mixed> $f Finding.
	 * @return string Stable key: site|vuln|type:slug.
	 */
	public static function key( array $f ) {
		return (int) $f['site'] . '|' . $f['vuln_id'] . '|' . $f['type'] . ':' . $f['slug'];
	}

	/* --------------------------------------------------------------------
	 * Run
	 * ------------------------------------------------------------------ */

	/**
	 * @return bool
	 */
	public static function configured() {
		return defined( 'RW_MAINT_WFI_API_KEY' ) && strlen( (string) constant( 'RW_MAINT_WFI_API_KEY' ) ) >= 16;
	}

	/**
	 * Cron entry point (actions return nothing).
	 *
	 * @return void
	 */
	public static function run_daily() {
		self::run();
	}

	/**
	 * Daily job.
	 *
	 * @return array<string,mixed> Status.
	 */
	public static function run() {
		$status = array( 'at' => time(), 'sites' => 0, 'components' => 0, 'records' => 0, 'findings' => 0, 'new' => 0, 'resolved' => 0, 'error' => '' );
		if ( ! self::configured() ) {
			$status['error'] = 'RW_MAINT_WFI_API_KEY is not set.';
			update_option( self::STATUS, $status, false );
			return $status;
		}
		$inventory = self::inventory();
		$sites = array();
		foreach ( $inventory as $installs ) {
			foreach ( $installs as $install ) {
				$sites[ $install['site'] ] = true;
			}
		}
		$status['sites']      = count( $sites );
		$status['components'] = count( $inventory );
		if ( array() === $inventory ) {
			$status['error'] = 'No plugin or theme inventory from MainWP yet.';
			update_option( self::STATUS, $status, false );
			return $status;
		}

		$file = self::fetch_feed();
		if ( is_wp_error( $file ) ) {
			$status['error'] = $file->get_error_message();
			update_option( self::STATUS, $status, false );
			return $status;
		}

		$wanted = array();
		foreach ( array_keys( $inventory ) as $k ) {
			$wanted[ substr( $k, (int) strpos( $k, ':' ) + 1 ) ] = true;
		}
		$after = array();
		$read  = self::each_record(
			$file,
			$wanted,
			static function ( $record ) use ( $inventory, &$after ) {
				foreach ( self::match_record( $record, $inventory ) as $f ) {
					$after[ self::key( $f ) ] = $f;
				}
			}
		);
		if ( false === $read ) {
			$status['error'] = 'The downloaded feed could not be read.';
			update_option( self::STATUS, $status, false );
			return $status;
		}
		$status['records']  = (int) $read;
		$status['findings'] = count( $after );

		$before = get_option( self::FINDINGS, array() );
		$before = is_array( $before ) ? $before : array();
		$change = self::diff( $before, $after );
		$now    = time();
		foreach ( $change['new'] as $f ) {
			RW_Maint_Observations::record( (int) $f['site'], 'vuln', 'found', 'wordfence_intelligence', null, $now, substr( $f['type'] . ' ' . $f['slug'] . ' ' . $f['version'] . ': ' . $f['title'], 0, 191 ), $f['score'] );
			if ( null !== $f['score'] && $f['score'] >= self::ALERT_SCORE && class_exists( 'RW_Maint_Events' ) ) {
				RW_Maint_Events::vuln_found( $f );
			}
		}
		foreach ( $change['resolved'] as $f ) {
			RW_Maint_Observations::record( (int) $f['site'], 'vuln', 'resolved', 'wordfence_intelligence', null, $now, substr( $f['type'] . ' ' . $f['slug'] . ': ' . $f['title'], 0, 191 ), isset( $f['score'] ) ? $f['score'] : null );
		}
		update_option( self::FINDINGS, $after, false );
		$status['new']      = count( $change['new'] );
		$status['resolved'] = count( $change['resolved'] );
		update_option( self::STATUS, $status, false );
		if ( class_exists( 'RW_Maint_Audit' ) ) {
			RW_Maint_Audit::log( 'vulnerability_check', array_diff_key( $status, array( 'error' => 1 ) ) );
		}

		return $status;
	}

	/**
	 * "type:slug" => installs, across active sites, from MainWP's own data.
	 *
	 * @return array<string,array<int,array{site:int,version:string}>>
	 */
	public static function inventory() {
		global $wpdb;
		$table = RW_Maint_DB::table( 'sites' );
		if ( ! RW_Maint_DB::table_exists( $table ) || ! class_exists( 'RW_Maint_MainWP_Status' ) ) {
			return array();
		}
		$rows = $wpdb->get_results( "SELECT * FROM {$table} WHERE status = 'active'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name from RW_Maint_DB::table(); no input.
		$inv  = array();
		foreach ( (array) $rows as $site ) {
			$src  = RW_Maint_MainWP_Status::collect( $site );
			$id   = (int) $site->portal_site_id;
			$opts = isset( $src['options'] ) && is_array( $src['options'] ) ? $src['options'] : array();
			foreach ( array( 'plugin' => 'plugins', 'theme' => 'themes' ) as $type => $field ) {
				$blob = isset( $opts[ $field ] ) && '' !== $opts[ $field ] && '[]' !== $opts[ $field ] ? $opts[ $field ] : ( isset( $src['website'][ $field ] ) ? $src['website'][ $field ] : null );
				foreach ( self::components( $blob, $type ) as $c ) {
					$inv[ $type . ':' . $c['slug'] ][] = array( 'site' => $id, 'version' => $c['version'] );
				}
			}
			if ( ! empty( $src['sync']['wpversion'] ) ) {
				$inv['core:wordpress'][] = array( 'site' => $id, 'version' => (string) $src['sync']['wpversion'] );
			}
		}

		return $inv;
	}

	/**
	 * Download the Scanner Feed to a private file, at most once a day.
	 *
	 * @return string|WP_Error File path.
	 */
	public static function fetch_feed() {
		$dir = trailingslashit( WP_CONTENT_DIR ) . 'rw-maint-private';
		if ( ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'rw_vuln_dir', 'The feed folder could not be created.' );
		}
		if ( ! file_exists( $dir . '/.htaccess' ) ) {
			file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $dir . '/index.php', "<?php\n// Silence.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		$file = $dir . '/wfi-scanner-feed.json';
		$meta = get_option( self::FEED_META, array() );
		$meta = is_array( $meta ) ? $meta : array();
		if ( file_exists( $file ) && ! empty( $meta['fetched'] ) && time() - (int) $meta['fetched'] < 20 * HOUR_IN_SECONDS ) {
			return $file;
		}
		$tmp      = $file . '.part';
		$response = wp_remote_get(
			self::FEED_URL,
			array(
				'timeout'  => 300,
				'stream'   => true,
				'filename' => $tmp,
				'headers'  => array( 'Authorization' => 'Bearer ' . (string) constant( 'RW_MAINT_WFI_API_KEY' ), 'Accept' => 'application/json' ),
			)
		);
		$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code || ! file_exists( $tmp ) || filesize( $tmp ) < 1024 ) {
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
			if ( file_exists( $file ) ) {
				return $file; // Yesterday's copy is better than nothing.
			}
			return new WP_Error( 'rw_vuln_feed', 401 === $code || 403 === $code ? 'Wordfence refused the API key.' : 'The Wordfence feed could not be downloaded (HTTP ' . $code . ').' );
		}
		rename( $tmp, $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		update_option( self::FEED_META, array( 'fetched' => time(), 'bytes' => (int) filesize( $file ) ), false );

		return $file;
	}

	/**
	 * Current findings for a site (for reports and My Account).
	 *
	 * @param int $site_id Portal site.
	 * @return array<int,array<string,mixed>>
	 */
	public static function for_site( $site_id ) {
		$all = get_option( self::FINDINGS, array() );
		$out = array();
		foreach ( is_array( $all ) ? $all : array() as $f ) {
			if ( is_array( $f ) && (int) $f['site'] === (int) $site_id ) {
				$out[] = $f;
			}
		}

		return $out;
	}

	/**
	 * wp rw-maint vulnerabilities run|status|site <portal_site_id>
	 *
	 * @param array<int,string>    $args  Positional.
	 * @param array<string,string> $assoc Named.
	 * @return void
	 */
	public static function cli( $args, $assoc ) {
		unset( $assoc );
		$cmd = isset( $args[0] ) ? $args[0] : 'status';
		if ( 'run' === $cmd || 'status' === $cmd ) {
			$s = 'run' === $cmd ? self::run() : get_option( self::STATUS, array() );
			if ( ! is_array( $s ) || array() === $s ) {
				WP_CLI::log( 'Not run yet.' );
				return;
			}
			WP_CLI::log( sprintf( '%s: %d sites, %d components, %d feed records, %d findings (%d new, %d resolved)%s', gmdate( 'Y-m-d H:i', (int) $s['at'] ), $s['sites'], $s['components'], $s['records'], $s['findings'], $s['new'], $s['resolved'], '' !== $s['error'] ? ' – ' . $s['error'] : '' ) );
			return;
		}
		if ( 'site' === $cmd ) {
			foreach ( self::for_site( isset( $args[1] ) ? absint( $args[1] ) : 0 ) as $f ) {
				WP_CLI::log( sprintf( '%s %s %s: %s (CVSS %s%s)', $f['type'], $f['slug'], $f['version'], $f['title'], null === $f['score'] ? '?' : $f['score'], '' !== $f['fixed_in'] ? ', fixed in ' . $f['fixed_in'] : ', no fix yet' ) );
			}
			WP_CLI::log( self::ATTRIBUTION );
			return;
		}
		WP_CLI::error( 'Use: run | status | site <portal_site_id>' );
	}
}
