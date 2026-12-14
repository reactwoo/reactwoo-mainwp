<?php
/**
 * Daily vulnerability check (ReactWoo Connect P3-07, ADR-011).
 *
 * Once a day maint downloads the Wordfence Intelligence v3 Scanner Feed
 * (free, needs an API key: RW_MAINT_WFI_API_KEY in wp-config.php) and
 * compares it with the plugins, themes and WordPress version MainWP already
 * knows for every managed site. Nothing runs on the sites.
 *
 * The scanner feed has no CVSS score and no CVE id. After matching, maint
 * streams the v3 Production Feed (same API key) and copies score, severity
 * and CVE onto the findings it already has. Only those records are decoded.
 * Both feeds are saved under a private folder and read one record at a time.
 *
 * - New findings become observations ('vuln', state 'found', value = CVSS).
 * - Findings that have gone (updated or removed) become 'resolved'.
 * - High and critical findings raise one Flow incident per site and
 *   vulnerability ('vuln_found'), with the version that fixes it.
 * - A finding with no numeric score does not raise an incident.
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

	const HOOK           = 'rw_maint_vulnerabilities_daily';
	const FEED_URL       = 'https://www.wordfence.com/api/intelligence/v3/vulnerabilities/scanner';
	const PRODUCTION_URL = 'https://www.wordfence.com/api/intelligence/v3/vulnerabilities/production';
	const FINDINGS       = 'rw_maint_vuln_findings';
	const FEED_META      = 'rw_maint_vuln_feed';
	const STATUS         = 'rw_maint_vuln_status';
	const ALERT_SCORE    = 7.0;
	const ATTRIBUTION    = 'Vulnerability data: Wordfence Intelligence';
	const TITLE_MARK     = '%%RWLE%%';
	const MAX_FEED_BYTES = 1073741824;
	const MAX_RECORD     = 2097152;

	/**
	 * Ratings the production feed uses for cvss.rating.
	 *
	 * @var array<int,string>
	 */
	const RATINGS = array( 'None', 'Low', 'Medium', 'High', 'Critical' );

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
	 * Title text with HTML removed. strip_tags() treats "<=" as an unclosed
	 * tag and drops the rest of the title, so comparison operators are held
	 * aside first. The event contract allows 160 characters.
	 *
	 * @param mixed $title Raw title.
	 * @return string
	 */
	public static function clean_title( $title ) {
		$title = str_replace( '<=', self::TITLE_MARK, (string) $title );
		$title = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $title ) : trim( strip_tags( $title ) );
		$title = str_replace( self::TITLE_MARK, '<=', $title );
		if ( strlen( $title ) > 160 ) {
			$title = substr( $title, 0, 160 );
		}

		return $title;
	}

	/**
	 * CVSS score and severity from a production (or already-enriched) record.
	 * Missing, non-numeric, or out-of-range scores are null. Severity is kept
	 * only alongside a usable score.
	 *
	 * @param mixed $cvss cvss object, or null.
	 * @return array{score:float|null,rating:string}
	 */
	public static function cvss_parts( $cvss ) {
		$score  = null;
		$rating = '';
		if ( is_array( $cvss ) && isset( $cvss['score'] ) && is_numeric( $cvss['score'] ) ) {
			$n = (float) $cvss['score'];
			if ( $n >= 0.0 && $n <= 10.0 ) {
				$score = $n;
			}
		}
		if ( null !== $score && is_array( $cvss ) && isset( $cvss['rating'] ) && is_string( $cvss['rating'] ) && in_array( $cvss['rating'], self::RATINGS, true ) ) {
			$rating = $cvss['rating'];
		}

		return array(
			'score'  => $score,
			'rating' => $rating,
		);
	}

	/**
	 * CVE id from a production record. The feed assigns one string (or null).
	 * Several ids are kept whole, joined, only when they fit the 24-character
	 * event field; otherwise the first whole id is kept. Anything else is ''.
	 *
	 * @param mixed $value cve string, list of strings, or null.
	 * @return string
	 */
	public static function cve_id( $value ) {
		$text = '';
		if ( is_string( $value ) ) {
			$text = $value;
		} elseif ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				if ( is_string( $item ) ) {
					$text .= ' ' . $item;
				}
			}
		}
		if ( ! preg_match_all( '/CVE-\d{4}-\d{4,7}/i', $text, $m ) ) {
			return '';
		}
		$ids = array();
		foreach ( $m[0] as $id ) {
			$id = strtoupper( $id );
			if ( strlen( $id ) <= 24 && ! in_array( $id, $ids, true ) ) {
				$ids[] = $id;
			}
		}
		if ( array() === $ids ) {
			return '';
		}
		$joined = implode( ', ', $ids );

		return strlen( $joined ) <= 24 ? $joined : $ids[0];
	}

	/**
	 * Score, severity and CVE from one production record. Null when it has no id.
	 *
	 * @param array<string,mixed> $record Production feed record.
	 * @return array{id:string,score:float|null,rating:string,cve:string}|null
	 */
	public static function intel_from_record( array $record ) {
		$id = isset( $record['id'] ) ? substr( (string) $record['id'], 0, 64 ) : '';
		if ( '' === $id ) {
			return null;
		}
		$cvss = self::cvss_parts( isset( $record['cvss'] ) ? $record['cvss'] : null );

		return array(
			'id'     => $id,
			'score'  => $cvss['score'],
			'rating' => $cvss['rating'],
			'cve'    => self::cve_id( isset( $record['cve'] ) ? $record['cve'] : null ),
		);
	}

	/**
	 * Copy production CVSS and CVE onto findings, keyed by vuln id.
	 * An id the production feed does not contain is left as it was (no score).
	 *
	 * @param array<string,array<string,mixed>> $findings key => finding.
	 * @param array<string,array<string,mixed>> $intel    vuln id => intel_from_record().
	 * @return array<string,array<string,mixed>>
	 */
	public static function apply_intel( array $findings, array $intel ) {
		foreach ( $findings as $key => $finding ) {
			if ( ! is_array( $finding ) || empty( $finding['vuln_id'] ) || ! isset( $intel[ $finding['vuln_id'] ] ) || ! is_array( $intel[ $finding['vuln_id'] ] ) ) {
				continue;
			}
			$row                        = $intel[ $finding['vuln_id'] ];
			$findings[ $key ]['score']  = array_key_exists( 'score', $row ) ? $row['score'] : null;
			$findings[ $key ]['rating'] = isset( $row['rating'] ) && is_string( $row['rating'] ) ? $row['rating'] : '';
			$findings[ $key ]['cve']    = isset( $row['cve'] ) ? self::cve_id( $row['cve'] ) : '';
		}

		return $findings;
	}

	/**
	 * High and critical only. A missing score never alerts.
	 *
	 * @param array<string,mixed> $f Finding.
	 * @return bool
	 */
	public static function alerts( array $f ) {
		return isset( $f['score'] ) && is_numeric( $f['score'] ) && (float) $f['score'] >= self::ALERT_SCORE;
	}

	/**
	 * Findings in one feed record for an inventory.
	 *
	 * @param array<string,mixed>                                         $record    Feed record.
	 * @param array<string,array<int,array{site:int,version:string}>>    $inventory "type:slug" => installs.
	 * @return array<int,array<string,mixed>>
	 */
	public static function match_record( array $record, array $inventory ) {
		$out = array();
		if ( empty( $record['id'] ) || empty( $record['software'] ) || ! is_array( $record['software'] ) ) {
			return $out;
		}
		$cvss = self::cvss_parts( isset( $record['cvss'] ) ? $record['cvss'] : null );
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
							'title'    => isset( $record['title'] ) ? self::clean_title( $record['title'] ) : '',
							'score'    => $cvss['score'],
							'rating'   => $cvss['rating'],
							'cve'      => self::cve_id( isset( $record['cve'] ) ? $record['cve'] : null ),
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
	 * Read a feed file one top-level record at a time.
	 *
	 * $field "slug" decodes records that name a wanted slug (the scanner pass).
	 * $field "id" decodes only wanted vulnerability ids and drops the buffer
	 * once an unwanted id is known, so the production feed is not loaded whole.
	 * A record larger than MAX_RECORD is skipped rather than decoded.
	 *
	 * @param string             $file   Path.
	 * @param array<string,bool> $wanted Slugs or ids => true.
	 * @param callable           $each   Called with each decoded record.
	 * @param string             $field  slug or id.
	 * @return int|false Records read, or false when the file is not a complete feed.
	 */
	public static function each_record( $file, array $wanted, callable $each, $field = 'slug' ) {
		$fh = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming a large local file.
		if ( ! $fh ) {
			return false;
		}
		$by_id   = 'id' === $field;
		$depth   = 0;
		$in_str  = false;
		$escape  = false;
		$buf     = '';
		$count   = 0;
		$started = false;
		$skip    = false;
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
						$from    = $i;
						$buf     = '';
						$started = true;
						$skip    = false;
					}
				} elseif ( '}' === $ch || ']' === $ch ) {
					if ( 2 === $depth && $started && '}' === $ch ) {
						if ( ! $skip ) {
							$buf .= substr( $chunk, $from, $i - $from + 1 );
							self::emit_record( $buf, $wanted, $by_id, $each );
						}
						$buf     = '';
						$started = false;
						$skip    = false;
						++$count;
					}
					--$depth;
				}
			}
			if ( $started && ! $skip ) {
				$buf .= substr( $chunk, $from );
				if ( $by_id && self::discard_record( $buf, $wanted ) ) {
					$skip = true;
					$buf  = '';
				}
			}
		}
		$open = ( 0 !== $depth || $in_str );
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return ( ! $open && $count > 0 ) ? $count : false;
	}

	/**
	 * Stop holding a production record once its id is not one we matched,
	 * or once it is too large to decode safely.
	 *
	 * @param string             $buf    Record text so far.
	 * @param array<string,bool> $wanted Ids => true.
	 * @return bool
	 */
	private static function discard_record( $buf, array $wanted ) {
		if ( strlen( $buf ) > self::MAX_RECORD ) {
			return true;
		}
		$id = self::leading_id( $buf );

		return null !== $id && ! isset( $wanted[ $id ] );
	}

	/**
	 * @param string $buf Record text.
	 * @return string|null
	 */
	private static function leading_id( $buf ) {
		if ( 1 !== preg_match( '/"id"\s*:\s*"([^"]+)"/', (string) $buf, $m ) ) {
			return null;
		}

		return $m[1];
	}

	/**
	 * @param string             $buf    One record.
	 * @param array<string,bool> $wanted Slugs or ids.
	 * @param bool               $by_id  Match vulnerability id instead of slug.
	 * @param callable           $each   Consumer.
	 * @return void
	 */
	private static function emit_record( $buf, array $wanted, $by_id, callable $each ) {
		if ( strlen( $buf ) > self::MAX_RECORD ) {
			return;
		}
		if ( $by_id ) {
			$id = self::leading_id( $buf );
			if ( null === $id || ! isset( $wanted[ $id ] ) ) {
				return;
			}
		} elseif ( ! preg_match_all( '/"slug"\s*:\s*"([^"]+)"/', $buf, $m ) || array() === array_intersect_key( array_flip( array_map( 'strtolower', $m[1] ) ), $wanted ) ) {
			return;
		}
		$record = json_decode( $buf, true );
		if ( is_array( $record ) ) {
			call_user_func( $each, $record );
		}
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

	/**
	 * A downloaded feed is usable when the status is 200 or 206 and the file
	 * is a complete JSON object. 206 with a Content-Range that does not cover
	 * the file is not usable (the transfer is still partial).
	 *
	 * @param int    $code          HTTP status.
	 * @param string $path          Saved body.
	 * @param string $content_range Content-Range header, if any.
	 * @return bool
	 */
	public static function saved_feed_ok( $code, $path, $content_range = '' ) {
		$code = (int) $code;
		if ( 200 !== $code && 206 !== $code ) {
			return false;
		}
		if ( ! is_string( $path ) || ! is_file( $path ) ) {
			return false;
		}
		$size = filesize( $path );
		if ( false === $size || $size < 1024 ) {
			return false;
		}
		if ( 206 === $code && '' !== (string) $content_range && ! self::range_covers_file( $content_range, (int) $size ) ) {
			return false;
		}
		$fh = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- reading the ends of a feed file.
		if ( ! $fh ) {
			return false;
		}
		$head = (string) fread( $fh, 64 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		fseek( $fh, max( 0, (int) $size - 64 ), SEEK_SET );
		$tail = (string) fread( $fh, 64 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return self::starts_json_object( $head ) && self::ends_json_object( $tail );
	}

	/**
	 * Content-Range covers this file from the first byte through the last.
	 *
	 * @param string $header Content-Range value.
	 * @param int    $bytes  File size.
	 * @return bool
	 */
	public static function range_covers_file( $header, $bytes ) {
		if ( ! is_string( $header ) || 1 !== preg_match( '/bytes\s+(\d+)-(\d+)\/(\d+)/', $header, $m ) ) {
			return false;
		}
		$start = (int) $m[1];
		$end   = (int) $m[2];
		$total = (int) $m[3];

		return 0 === $start && $total > 0 && ( $end + 1 ) === $total && (int) $bytes === $total;
	}

	/**
	 * @param string $head Leading bytes.
	 * @return bool
	 */
	private static function starts_json_object( $head ) {
		$head = ltrim( $head, "\xEF\xBB\xBF \t\r\n" );

		return isset( $head[0] ) && '{' === $head[0];
	}

	/**
	 * @param string $tail Trailing bytes.
	 * @return bool
	 */
	private static function ends_json_object( $tail ) {
		$tail = rtrim( $tail, " \t\r\n" );
		$n    = strlen( $tail );

		return $n > 0 && '}' === $tail[ $n - 1 ];
	}

	/* --------------------------------------------------------------------
	 * Run
	 * ------------------------------------------------------------------ */

	/**
	 * API key from wp-config. Never written to options, status, or logs.
	 *
	 * @return string
	 */
	private static function api_key() {
		return defined( 'RW_MAINT_WFI_API_KEY' ) ? (string) constant( 'RW_MAINT_WFI_API_KEY' ) : '';
	}

	/**
	 * @return bool
	 */
	public static function configured() {
		return strlen( self::api_key() ) >= 16;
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
		$status = array(
			'at'                => time(),
			'sites'             => 0,
			'components'        => 0,
			'records'           => 0,
			'intel_records'     => 0,
			'production_bytes'  => 0,
			'findings'          => 0,
			'scored'            => 0,
			'new'               => 0,
			'resolved'          => 0,
			'error'             => '',
		);
		if ( ! self::configured() ) {
			$status['error'] = 'RW_MAINT_WFI_API_KEY is not set.';
			update_option( self::STATUS, $status, false );
			return $status;
		}
		$inventory = self::inventory();
		$sites     = array();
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
		$status['records'] = (int) $read;

		if ( array() !== $after ) {
			$intel_file = self::fetch_production_feed();
			if ( is_wp_error( $intel_file ) ) {
				$status['error'] = $intel_file->get_error_message() . ' Findings have no CVSS score from this run.';
			} else {
				$status['production_bytes'] = (int) filesize( $intel_file );
				$ids                        = array();
				foreach ( $after as $f ) {
					$ids[ $f['vuln_id'] ] = true;
				}
				$intel  = array();
				$read_p = self::each_record(
					$intel_file,
					$ids,
					static function ( $record ) use ( &$intel ) {
						$row = self::intel_from_record( $record );
						if ( is_array( $row ) ) {
							$intel[ $row['id'] ] = $row;
						}
					},
					'id'
				);
				if ( false === $read_p ) {
					$status['error'] = 'The Wordfence production feed could not be read. Findings have no CVSS score from this run.';
				} else {
					$status['intel_records'] = (int) $read_p;
					$after                   = self::apply_intel( $after, $intel );
				}
			}
		}
		foreach ( $after as $f ) {
			if ( isset( $f['score'] ) && is_numeric( $f['score'] ) ) {
				++$status['scored'];
			}
		}
		$status['findings'] = count( $after );

		$before = get_option( self::FINDINGS, array() );
		$before = is_array( $before ) ? $before : array();
		$change = self::diff( $before, $after );
		$now    = time();
		foreach ( $change['new'] as $f ) {
			RW_Maint_Observations::record( (int) $f['site'], 'vuln', 'found', 'wordfence_intelligence', null, $now, substr( $f['type'] . ' ' . $f['slug'] . ' ' . $f['version'] . ': ' . $f['title'], 0, 191 ), $f['score'] );
			if ( self::alerts( $f ) && class_exists( 'RW_Maint_Events' ) ) {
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
		return self::fetch_cached( self::FEED_URL, 'wfi-scanner-feed.json', 'fetched', 'bytes', 'scanner feed' );
	}

	/**
	 * Download the Production Feed (CVSS, severity, CVE) the same way.
	 *
	 * @return string|WP_Error File path.
	 */
	public static function fetch_production_feed() {
		return self::fetch_cached( self::PRODUCTION_URL, 'wfi-production-feed.json', 'production_fetched', 'production_bytes', 'production feed' );
	}

	/**
	 * @param string $url         Feed URL.
	 * @param string $name        File name.
	 * @param string $fetched_key Option field for the last good download.
	 * @param string $bytes_key   Option field for the size.
	 * @param string $label       Short name for errors. No secrets.
	 * @return string|WP_Error
	 */
	private static function fetch_cached( $url, $name, $fetched_key, $bytes_key, $label ) {
		$dir = self::private_dir();
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}
		$file = $dir . '/' . $name;
		$meta = get_option( self::FEED_META, array() );
		$meta = is_array( $meta ) ? $meta : array();
		if ( file_exists( $file ) && ! empty( $meta[ $fetched_key ] ) && time() - (int) $meta[ $fetched_key ] < 20 * HOUR_IN_SECONDS ) {
			return $file;
		}
		$tmp  = $file . '.part';
		$code = self::download_feed( $url, $tmp );
		if ( ! self::saved_feed_ok( $code, $tmp ) ) {
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
			if ( file_exists( $file ) ) {
				return $file; // Yesterday's copy is better than nothing.
			}
			return new WP_Error( 'rw_vuln_feed', self::download_error( $code, $label ) );
		}
		rename( $tmp, $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		$meta[ $fetched_key ] = time();
		$meta[ $bytes_key ]   = (int) filesize( $file );
		update_option( self::FEED_META, $meta, false );

		return $file;
	}

	/**
	 * @return string|WP_Error Directory path.
	 */
	private static function private_dir() {
		$dir = trailingslashit( WP_CONTENT_DIR ) . 'rw-maint-private';
		if ( ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'rw_vuln_dir', 'The feed folder could not be created.' );
		}
		if ( ! file_exists( $dir . '/.htaccess' ) ) {
			file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $dir . '/index.php', "<?php\n// Silence.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}

		return $dir;
	}

	/**
	 * Stream a feed to $dest. Accepts HTTP 200 and 206. A 206 whose
	 * Content-Range is only part of the file is continued with Range until
	 * the file is complete. The API key is sent only as a Bearer header.
	 *
	 * @param string $url  Feed URL.
	 * @param string $dest Temp path.
	 * @return int HTTP status, or 0 on a transport failure. The file remains only when it passed saved_feed_ok.
	 */
	private static function download_feed( $url, $dest ) {
		@unlink( $dest ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
		$offset = 0;
		$code   = 0;
		for ( $attempt = 0; $attempt < 256; $attempt++ ) {
			$part    = $dest . '.chunk';
			$headers = array(
				'Authorization' => 'Bearer ' . self::api_key(),
				'Accept'        => 'application/json',
			);
			if ( $offset > 0 ) {
				$headers['Range'] = 'bytes=' . $offset . '-';
			}
			$response = wp_remote_get(
				$url,
				array(
					'timeout'  => 300,
					'stream'   => true,
					'filename' => $part,
					'headers'  => $headers,
				)
			);
			$code  = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			$range = self::header_value( $response, 'content-range' );
			$got   = file_exists( $part ) ? (int) filesize( $part ) : 0;
			if ( ( 200 !== $code && 206 !== $code ) || $got < 1 ) {
				self::unlink_quiet( $part );
				self::unlink_quiet( $dest );
				return $code;
			}
			if ( 200 === $code && $offset > 0 ) {
				self::unlink_quiet( $dest );
				rename( $part, $dest ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
				if ( self::saved_feed_ok( 200, $dest ) ) {
					return 200;
				}
				self::unlink_quiet( $dest );
				return 200;
			}
			if ( ! self::append_file( $part, $dest ) ) {
				self::unlink_quiet( $part );
				self::unlink_quiet( $dest );
				return 0;
			}
			self::unlink_quiet( $part );
			$size = (int) filesize( $dest );
			if ( $size > self::MAX_FEED_BYTES || $size < $offset + $got ) {
				self::unlink_quiet( $dest );
				return 0;
			}
			if ( 200 === $code || ( 206 === $code && '' === $range ) ) {
				if ( self::saved_feed_ok( $code, $dest ) ) {
					return $code;
				}
				self::unlink_quiet( $dest );
				return $code;
			}
			if ( 1 !== preg_match( '/bytes\s+(\d+)-(\d+)\/(\d+)/', $range, $m ) ) {
				self::unlink_quiet( $dest );
				return $code;
			}
			$start = (int) $m[1];
			$end   = (int) $m[2];
			$total = (int) $m[3];
			if ( $start !== $offset || $size !== $end + 1 || $end < $start || $total < 1 || $end + 1 <= $offset ) {
				self::unlink_quiet( $dest );
				return $code;
			}
			if ( $end + 1 >= $total ) {
				if ( self::saved_feed_ok( 206, $dest, $range ) ) {
					return 206;
				}
				self::unlink_quiet( $dest );
				return 206;
			}
			$offset = $end + 1;
		}
		self::unlink_quiet( $dest );

		return $code;
	}

	/**
	 * @param mixed  $response HTTP response or WP_Error.
	 * @param string $name     Header name.
	 * @return string
	 */
	private static function header_value( $response, $name ) {
		if ( is_wp_error( $response ) ) {
			return '';
		}
		$value = wp_remote_retrieve_header( $response, $name );
		if ( is_array( $value ) ) {
			$value = reset( $value );
		}

		return is_string( $value ) ? $value : '';
	}

	/**
	 * Append one chunk without reading it into a string.
	 *
	 * @param string $from Chunk path.
	 * @param string $to   Destination path.
	 * @return bool
	 */
	private static function append_file( $from, $to ) {
		$in  = fopen( $from, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$out = fopen( $to, 'ab' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $in || ! $out ) {
			if ( $in ) {
				fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
			if ( $out ) {
				fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
			return false;
		}
		stream_copy_to_stream( $in, $out );
		fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return true;
	}

	/**
	 * @param string $path File.
	 * @return void
	 */
	private static function unlink_quiet( $path ) {
		if ( is_string( $path ) && '' !== $path && file_exists( $path ) ) {
			@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
		}
	}

	/**
	 * @param int    $code  HTTP status.
	 * @param string $label scanner feed or production feed.
	 * @return string
	 */
	private static function download_error( $code, $label ) {
		$code = (int) $code;
		if ( 401 === $code || 403 === $code ) {
			return 'Wordfence refused the API key (' . $label . ').';
		}
		if ( 429 === $code ) {
			return 'Wordfence rate-limited the ' . $label . ' (HTTP 429).';
		}
		if ( 206 === $code ) {
			return 'The Wordfence ' . $label . ' download was incomplete (HTTP 206).';
		}
		if ( 200 === $code ) {
			return 'The Wordfence ' . $label . ' was not a complete feed (HTTP 200).';
		}

		return 'The Wordfence ' . $label . ' could not be downloaded (HTTP ' . $code . ').';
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
			$intel  = isset( $s['intel_records'] ) ? (int) $s['intel_records'] : 0;
			$mb     = isset( $s['production_bytes'] ) ? (int) round( (int) $s['production_bytes'] / 1048576 ) : 0;
			$scored = isset( $s['scored'] ) ? (int) $s['scored'] : 0;
			WP_CLI::log( sprintf( '%s: %d sites, %d components, %d scanner records, %d production records (%d MB), %d findings, %d scored (%d new, %d resolved)%s', gmdate( 'Y-m-d H:i', (int) $s['at'] ), $s['sites'], $s['components'], $s['records'], $intel, $mb, $s['findings'], $scored, $s['new'], $s['resolved'], '' !== $s['error'] ? ' – ' . $s['error'] : '' ) );
			return;
		}
		if ( 'site' === $cmd ) {
			foreach ( self::for_site( isset( $args[1] ) ? absint( $args[1] ) : 0 ) as $f ) {
				$score  = isset( $f['score'] ) && is_numeric( $f['score'] ) ? (string) $f['score'] : '?';
				$rating = isset( $f['rating'] ) && is_string( $f['rating'] ) && '' !== $f['rating'] ? ' ' . $f['rating'] : '';
				$cve    = isset( $f['cve'] ) && is_string( $f['cve'] ) && '' !== $f['cve'] ? ', ' . $f['cve'] : '';
				$fix    = isset( $f['fixed_in'] ) && '' !== $f['fixed_in'] ? ', fixed in ' . $f['fixed_in'] : ', no fix yet';
				WP_CLI::log( sprintf( '%s %s %s: %s (CVSS %s%s%s%s)', $f['type'], $f['slug'], $f['version'], $f['title'], $score, $rating, $cve, $fix ) );
			}
			WP_CLI::log( self::ATTRIBUTION );
			return;
		}
		WP_CLI::error( 'Use: run | status | site <portal_site_id>' );
	}
}
