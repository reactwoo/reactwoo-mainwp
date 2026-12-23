<?php
/**
 * Vulnerability check (ReactWoo Connect P3-07, ADR-011; RG-96 central feed).
 *
 * Every 30 minutes the hub matches plugins, themes and the WordPress version
 * MainWP already knows against the cached Wordfence Intelligence feeds.
 * Nothing runs on the client sites. That scan does not download anything.
 *
 * Feed bytes come from a separate refresh (daily, and wp rw-maint
 * vulnerabilities refresh). When the central reader is configured, refresh
 * reads both feeds from that cache and does not call Wordfence, so
 * RW_MAINT_WFI_API_KEY is not required:
 *
 *   define( 'RW_MAINT_WFI_FEED_URL', 'https://feed.maint.reactwoo.com' );
 *   define( 'WORDFENCE_FEED_READ_TOKEN', '...' ); // at least 16 characters.
 *
 * The token is the reader bearer (Authorization: Bearer). It is not the
 * Wordfence key. A partial pair does not fall back to Wordfence. Until both
 * are set, refresh still uses RW_MAINT_WFI_API_KEY against Wordfence directly.
 * Remove that key in the same change that turns the central cron on, and
 * only after the reader has a copy. On maint the reader is a Node 22 app;
 * LiteSpeed does not set PORT, so the app environment needs PORT=3000.
 *
 * The reader reports fresh, cached, fallback or failed. A copy older than
 * 20 hours, or any fallback, is not an up-to-date security check. Data older
 * than 24 hours is never reported as current. The last good copy is kept for
 * 7 days when the reader is down; an empty list on stale data is not "clean".
 *
 * The scanner feed has no CVSS score and no CVE id. After matching, the hub
 * reads the cached Production feed and copies score, severity and CVE onto
 * the findings it already has. Only those records are decoded. Both feeds
 * are saved under a private folder and read one record at a time.
 *
 * Downloads: one GET to a temp file (no Range resume). The request accepts
 * gzip or deflate, so the production feed is not sent as ~180 MB of plain
 * JSON. Requests sets CURLOPT_ENCODING to '' before http_api_curl
 * (curl.before_send), which would inflate the body before it is written
 * while Content-Length stays the wire size, and a broken gzip makes
 * Requests request the URL again at once. Decoding is turned off for this
 * request and the file is inflated here, after the wire size matches
 * Content-Length. A digest, when sent, is of those wire bytes. The copy is
 * cached only when the inflated JSON parses to the last byte and is within
 * the size cap. A 200 that fails a check is not requested again in the same
 * run (that second request is what earns a long 429). It is scheduled for
 * later, at least 15 minutes on. 429, 5xx and transport failures are
 * retried as before (Retry-After honoured, capped; a 429 without
 * Retry-After is not retried, and no request is made for 6 h, then 12 h,
 * then 24 h). When a download still fails, the last good copy (up to 7
 * days old) is used, and a copy that will not read is deleted, never
 * half-applied.
 *
 * - New findings become observations ('vuln', state 'found', value = CVSS).
 * - A finding is 'resolved' only on fresh, complete and authoritative
 *   evidence: a current scanner feed, and a MainWP sync of that site less
 *   than 48 hours old whose list for that component type (plugins, themes
 *   or WordPress) was read in full. Each site's inventory is complete,
 *   incomplete, stale or missing. When the evidence is not good enough the
 *   finding is kept as it was ("preserved") and is not reported as fixed.
 * - High and critical findings raise one Flow incident per site and
 *   vulnerability ('vuln_found'), with the version that fixes it.
 * - Alerts are recorded in their own ledger (rw_maint_vuln_alerts), not
 *   only on the finding, so an unchanged finding never alerts twice even if
 *   its stored copy loses the flag (H2). A finding that comes back after it
 *   was resolved is a new occurrence: a new incident, linked to the last.
 * - Each finding is classified (H3): 'alert' (CVSS 7.0 or more), 'monitor'
 *   (a lower score) or 'needs_review' (no CVSS score). A finding with no
 *   score is not treated as critical, and is not ignored either: once the
 *   production feed has been read and still has no score for it, or after it
 *   has gone unscored for 24 hours, it files one medium-priority Flow item
 *   ('vuln_needs_review') for a person to judge. If it is scored high
 *   later, it raises 'vuln_found' then as well.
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
	const SCAN_HOOK      = 'rw_maint_vulnerabilities_scan';
	const SCAN_SCHEDULE  = 'rw_maint_thirty_minutes';
	const SCAN_EVERY     = 1800;    // Local scans use the cached feed. They do not download.
	const FEED_URL       = 'https://www.wordfence.com/api/intelligence/v3/vulnerabilities/scanner';
	const PRODUCTION_URL = 'https://www.wordfence.com/api/intelligence/v3/vulnerabilities/production';
	const FEED_SCHEMA    = 'reactwoo.wordfence-feed/v1';
	const FINDINGS       = 'rw_maint_vuln_findings';
	const FEED_META      = 'rw_maint_vuln_feed';
	const STATUS         = 'rw_maint_vuln_status';
	const ALERT_SCORE    = 7.0;
	const ATTRIBUTION    = 'Vulnerability data: Wordfence Intelligence';
	const TITLE_MARK     = '%%RWLE%%';
	const RETRY_HOOK     = 'rw_maint_vulnerabilities_retry';
	const MAX_FEED_BYTES = 1073741824;
	const MAX_RECORD     = 2097152;
	const FRESH_FOR      = 72000;   // 20 hours: the reader calls a copy fallback after this.
	const STALE_AFTER    = 86400;   // Older than 24 hours is never an up-to-date check.
	const KEEP_GOOD_FOR  = 604800;  // A good copy is still used for 7 days when the feed is down.
	const MAX_ATTEMPTS   = 3;
	const MAX_RETRY_WAIT = 120;     // Longer Retry-After: stop and retry later.
	const MAX_TOTAL_WAIT = 180;
	const BLOCK_FIRST    = 21600;   // After a 429 with no Retry-After: no request for 6 h, then 12 h, then 24 h.
	const BLOCK_MAX      = 86400;
	const INVENTORY_STALE_AFTER = 172800; // A MainWP sync older than 48 hours cannot resolve a finding.
	const INVENTORY_STATE       = 'rw_maint_vuln_inventory_state';
	const UNASSESSED            = 'rw_maint_vuln_inventory_unassessed';
	const ALERTS                = 'rw_maint_vuln_alerts';
	const ALERTS_KEEP           = 34560000; // Closed alert records are kept 400 days.
	const REVIEW_AFTER          = 86400;    // Unscored this long without a production read: file for review anyway.

	/**
	 * @var resource|null
	 */
	private static $lock_fh = null;

	/**
	 * @var int
	 */
	private static $lock_depth = 0;

	/**
	 * @var bool
	 */
	private static $memo_status = false;

	/**
	 * @var array<string,mixed>|null
	 */
	private static $status_memo = null;

	/**
	 * Ratings the production feed uses for cvss.rating.
	 *
	 * @var array<int,string>
	 */
	const RATINGS = array( 'None', 'Low', 'Medium', 'High', 'Critical' );

	public static function register() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) );
		add_action( self::SCAN_HOOK, array( __CLASS__, 'run_scan' ) );
		add_action( self::HOOK, array( __CLASS__, 'run_daily' ) );
		add_action( self::RETRY_HOOK, array( __CLASS__, 'run_daily' ) );
		if ( function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( self::SCAN_HOOK ) ) {
			wp_schedule_event( time() + 120, self::SCAN_SCHEDULE, self::SCAN_HOOK );
		}
		if ( function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 1800, 'daily', self::HOOK );
		}
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
			WP_CLI::add_command( 'rw-maint vulnerabilities', array( __CLASS__, 'cli' ) );
		}
	}

	/**
	 * @param array<string,array<string,mixed>> $schedules Schedules.
	 * @return array<string,array<string,mixed>>
	 */
	public static function schedules( $schedules ) {
		$schedules[ self::SCAN_SCHEDULE ] = array(
			'interval' => self::SCAN_EVERY,
			'display'  => 'Every thirty minutes (ReactWoo vulnerability scan)',
		);

		return $schedules;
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
			if ( is_numeric( $findings[ $key ]['score'] ) ) {
				$findings[ $key ]['scored_at'] = time();
			}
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
	 * How a finding is handled (H3): alert (CVSS 7.0 or more), monitor (a
	 * lower score) or needs_review (no CVSS score, so its severity is unknown).
	 *
	 * @param array<string,mixed> $f Finding.
	 * @return string
	 */
	public static function classify( array $f ) {
		if ( ! isset( $f['score'] ) || ! is_numeric( $f['score'] ) ) {
			return 'needs_review';
		}

		return self::alerts( $f ) ? 'alert' : 'monitor';
	}

	/**
	 * An unscored finding is ready to file for review when the production
	 * feed was read and still has no score for it, or after REVIEW_AFTER.
	 *
	 * @param array<string,mixed> $f   Finding.
	 * @param int                 $now Time.
	 * @return bool
	 */
	public static function review_due( array $f, $now ) {
		if ( 'needs_review' !== self::classify( $f ) ) {
			return false;
		}

		return ! empty( $f['unscored_confirmed'] ) || ( ! empty( $f['unscored_since'] ) && (int) $now - (int) $f['unscored_since'] >= self::REVIEW_AFTER );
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
		$report = self::components_report( $blob, $type );

		return $report['items'];
	}

	/**
	 * components(), plus whether the list was read in full (H1).
	 *
	 * read:    the value decoded to a non-empty list. MainWP Child is itself a
	 *          plugin and every site has a theme, so an empty list is never a
	 *          complete answer.
	 * unknown: slugs listed without a usable version. Their findings cannot
	 *          be confirmed or resolved from this list.
	 * opaque:  rows with no slug at all. While there are any, nothing of this
	 *          type can be resolved.
	 *
	 * @param mixed  $blob Raw value.
	 * @param string $type plugin or theme.
	 * mu_count:   must-use plugins that cannot be assessed (no version, or a
	 *             filename that is not a slug). They do not affect 'read'.
	 * mu_skipped: the slugs among those, so a finding on one is held.
	 *
	 * @return array{items:array<int,array{slug:string,version:string}>,read:bool,unknown:array<int,string>,opaque:int,mu_skipped:array<int,string>,mu_count:int}
	 */
	public static function components_report( $blob, $type ) {
		$report = array(
			'items'      => array(),
			'read'       => false,
			'unknown'    => array(),
			'opaque'     => 0,
			'mu_skipped' => array(),
			'mu_count'   => 0,
		);
		if ( is_string( $blob ) ) {
			$trim = trim( $blob );
			if ( '' !== $trim && ( '[' === $trim[0] || '{' === $trim[0] ) ) {
				$blob = json_decode( $trim, true );
			} elseif ( preg_match( '/^(a|O):\d+:/', $trim ) ) {
				$blob = unserialize( $trim, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- MainWP stores serialized arrays; no objects allowed.
			}
		}
		if ( ! is_array( $blob ) || array() === $blob ) {
			return $report;
		}
		$report['read'] = true;
		$out            = array();
		foreach ( $blob as $index => $row ) {
			if ( ! is_array( $row ) ) {
				++$report['opaque'];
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
			$ok   = '' !== $slug && 1 === preg_match( '/^[a-z0-9._-]+$/', $slug );
			// S1/S1b: MainWP Child lists must-use plugins in the same list,
			// marked "mu". One with no version, or a filename that is not a
			// plugin slug (e.g. SecuPress "(secupress_cookiehash_...).php"),
			// cannot be matched: count it as not assessed, without making the
			// list unreadable. A versioned mu-plugin with a normal slug is
			// assessed like any plugin.
			if ( 'plugin' === $type && ! empty( $row['mu'] ) && ( ! $ok || '' === $ver ) ) {
				++$report['mu_count'];
				if ( $ok ) {
					$report['mu_skipped'][] = $slug;
				}
				continue;
			}
			if ( ! $ok ) {
				++$report['opaque'];
				continue;
			}
			if ( '' === $ver ) {
				$report['unknown'][] = $slug;
				continue;
			}
			$out[] = array( 'slug' => $slug, 'version' => $ver );
		}
		$report['items']      = $out;
		$report['unknown']    = array_values( array_unique( $report['unknown'] ) );
		$report['mu_skipped'] = array_values( array_unique( $report['mu_skipped'] ) );

		return $report;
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
		$fh = is_string( $file ) && is_file( $file ) ? fopen( $file, 'rb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming a large local file.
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
	 * Keep what earlier runs knew about the same finding: whether it has
	 * already raised an incident, and its score, severity and CVE when this
	 * run could not read the production feed. A finding first stored without
	 * a score still alerts once, on the run that scores it.
	 *
	 * @param array<string,array<string,mixed>> $before Stored findings.
	 * @param array<string,array<string,mixed>> $after  This run.
	 * @return array<string,array<string,mixed>>
	 */
	public static function carry_over( array $before, array $after ) {
		foreach ( $after as $k => $f ) {
			if ( ! isset( $before[ $k ] ) || ! is_array( $before[ $k ] ) ) {
				continue;
			}
			$old = $before[ $k ];
			if ( ( ! isset( $f['score'] ) || ! is_numeric( $f['score'] ) ) && isset( $old['score'] ) && is_numeric( $old['score'] ) ) {
				foreach ( array( 'score', 'rating', 'cve', 'scored_at' ) as $field ) {
					if ( isset( $old[ $field ] ) ) {
						$after[ $k ][ $field ] = $old[ $field ];
					}
				}
				unset( $after[ $k ]['unscored_since'], $after[ $k ]['unscored_confirmed'] );
			}
			if ( ! empty( $old['alerted'] ) ) {
				$after[ $k ]['alerted'] = true;
			}
			// H3: how long it has gone without a score, while it still has none.
			if ( ! isset( $after[ $k ]['score'] ) || ! is_numeric( $after[ $k ]['score'] ) ) {
				if ( ! empty( $old['unscored_since'] ) && ( empty( $after[ $k ]['unscored_since'] ) || (int) $old['unscored_since'] < (int) $after[ $k ]['unscored_since'] ) ) {
					$after[ $k ]['unscored_since'] = (int) $old['unscored_since'];
				}
				if ( ! empty( $old['unscored_confirmed'] ) ) {
					$after[ $k ]['unscored_confirmed'] = true;
				}
			}
		}

		return $after;
	}

	/**
	 * Decide which findings alert, and keep the alert ledger (H2). Pure.
	 *
	 * Ledger entries are keyed like findings (site|vuln|type:slug), so one
	 * site's record never affects another's. Each entry holds the current
	 * occurrence, its dedupe key, and whether it is open.
	 *
	 * - A finding alerted before the ledger existed (alerted flag only) is
	 *   recorded as occurrence 1 under its existing key. No resend.
	 * - A finding whose entry is open does not alert again, and gets its
	 *   alerted flag back if the stored copy lost it.
	 * - A resolved finding closes its entry.
	 * - A finding that alerts with a closed entry is the next occurrence: a
	 *   new key, sent with the previous key so the incidents are linked.
	 * - Closed entries are dropped after ALERTS_KEEP.
	 *
	 * @param array<string,array<string,mixed>> $ledger   Stored ledger.
	 * @param array<string,array<string,mixed>> $before   Stored findings.
	 * @param array<string,array<string,mixed>> $after    This run (after carry_over and preserve).
	 * @param array<string,array<string,mixed>> $resolved Resolved this run.
	 * @param int                               $now      Time.
	 * @return array{ledger:array<string,array<string,mixed>>,after:array<string,array<string,mixed>>,send:array<int,array{type:string,key:string,finding:array<string,mixed>,occurrence:int,previous:string}>}
	 */
	public static function plan_alerts( array $ledger, array $before, array $after, array $resolved, $now ) {
		$now = (int) $now;
		$key = static function ( array $f, $occurrence, $type = 'vuln_found' ) {
			if ( ! class_exists( 'RW_Maint_Events' ) ) {
				return '';
			}
			$marker = RW_Maint_Events::vuln_marker( $f, $occurrence );

			return RW_Maint_Events::dedupe_key( $type, (int) $f['site'], 'vuln_needs_review' === $type ? 'review|' . $marker : $marker );
		};
		foreach ( array( $before, $after ) as $set ) {
			foreach ( $set as $k => $f ) {
				if ( is_array( $f ) && ! empty( $f['alerted'] ) && ! isset( $ledger[ $k ] ) ) {
					$ledger[ $k ] = array(
						'site'        => (int) $f['site'],
						'occurrence'  => 1,
						'dedupe_key'  => $key( $f, 1 ),
						'alerted_at'  => $now,
						'open'        => true,
						'resolved_at' => 0,
					);
				}
			}
		}
		foreach ( array_keys( $resolved ) as $k ) {
			foreach ( array( $k, 'review|' . $k ) as $lk ) {
				if ( isset( $ledger[ $lk ] ) && ! empty( $ledger[ $lk ]['open'] ) ) {
					$ledger[ $lk ]['open']        = false;
					$ledger[ $lk ]['resolved_at'] = $now;
				}
			}
		}
		$send = array();
		foreach ( $after as $k => $f ) {
			$entry = isset( $ledger[ $k ] ) && is_array( $ledger[ $k ] ) ? $ledger[ $k ] : null;
			if ( null !== $entry && ! empty( $entry['open'] ) ) {
				$after[ $k ]['alerted'] = true;
				continue;
			}
			unset( $after[ $k ]['alerted'] );
			if ( ! self::alerts( $f ) ) {
				continue;
			}
			$occurrence   = null === $entry ? 1 : max( 1, (int) $entry['occurrence'] ) + 1;
			$previous     = null === $entry ? '' : (string) $entry['dedupe_key'];
			$ledger[ $k ] = array(
				'site'        => (int) $f['site'],
				'occurrence'  => $occurrence,
				'dedupe_key'  => $key( $f, $occurrence ),
				'alerted_at'  => $now,
				'open'        => true,
				'resolved_at' => 0,
			);
			$after[ $k ]['alerted'] = true;
			$send[]                 = array(
				'type'       => 'vuln_found',
				'key'        => (string) $k,
				'finding'    => $f,
				'occurrence' => $occurrence,
				'previous'   => $previous,
			);
		}
		// H3: unscored findings file one review item each, under their own
		// ledger entry ("review|" + key), with the same occurrence rules.
		foreach ( $after as $k => $f ) {
			$lk    = 'review|' . $k;
			$entry = isset( $ledger[ $lk ] ) && is_array( $ledger[ $lk ] ) ? $ledger[ $lk ] : null;
			if ( ( null !== $entry && ! empty( $entry['open'] ) ) || ! self::review_due( $f, $now ) ) {
				continue;
			}
			$occurrence    = null === $entry ? 1 : max( 1, (int) $entry['occurrence'] ) + 1;
			$previous      = null === $entry ? '' : (string) $entry['dedupe_key'];
			$ledger[ $lk ] = array(
				'site'        => (int) $f['site'],
				'occurrence'  => $occurrence,
				'dedupe_key'  => $key( $f, $occurrence, 'vuln_needs_review' ),
				'alerted_at'  => $now,
				'open'        => true,
				'resolved_at' => 0,
			);
			$send[]        = array(
				'type'       => 'vuln_needs_review',
				'key'        => $lk,
				'finding'    => $f,
				'occurrence' => $occurrence,
				'previous'   => $previous,
			);
		}
		foreach ( $ledger as $k => $entry ) {
			if ( ! is_array( $entry ) || ( empty( $entry['open'] ) && (int) $entry['resolved_at'] < $now - self::ALERTS_KEEP ) ) {
				unset( $ledger[ $k ] );
			}
		}

		return array(
			'ledger' => $ledger,
			'after'  => $after,
			'send'   => $send,
		);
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
	 * Check a whole feed file is one valid JSON object, start to end, without
	 * loading it: a streaming grammar check (strings, escapes, numbers,
	 * literals, commas, colons, nesting). Memory is one read buffer plus the
	 * nesting stack. A cut, a splice or trailing bytes all fail.
	 *
	 * @param string $path File.
	 * @return string '' when valid, otherwise what is wrong and the byte offset.
	 */
	public static function json_file_error( $path ) {
		$fh = is_string( $path ) && is_file( $path ) ? fopen( $path, 'rb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming a large local file.
		if ( ! $fh ) {
			return 'the file could not be opened';
		}
		static $stop = null;
		if ( null === $stop ) {
			$stop = "\"\\";
			for ( $c = 0; $c < 32; $c++ ) {
				$stop .= chr( $c );
			}
		}
		$stack  = array();
		$expect = 'V';   // V value, VA value or ], KO key or }, K key, C colon, N comma or close, E end.
		$in_str = false;
		$is_key = false;
		$esc    = 0;     // 0 none, 1 after backslash, 2-5 hex digits left + 1.
		$num    = null;
		$lit    = null;
		$base   = 0;
		$error  = '';
		while ( '' === $error && ! feof( $fh ) ) {
			$chunk = (string) fread( $fh, 1048576 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$len   = strlen( $chunk );
			$i     = ( 0 === $base && 0 === strncmp( $chunk, "\xEF\xBB\xBF", 3 ) ) ? 3 : 0;
			while ( $i < $len ) {
				if ( $in_str ) {
					if ( $esc > 0 ) {
						$c = $chunk[ $i ];
						if ( 1 === $esc ) {
							if ( 'u' === $c ) {
								$esc = 5;
							} elseif ( false !== strpos( '"\\/bfnrt', $c ) ) {
								$esc = 0;
							} else {
								$error = 'bad escape';
								break;
							}
						} elseif ( ctype_xdigit( $c ) ) {
							$esc = 2 === $esc ? 0 : $esc - 1;
						} else {
							$error = 'bad \\u escape';
							break;
						}
						++$i;
						continue;
					}
					$i += strcspn( $chunk, $stop, $i );
					if ( $i >= $len ) {
						break;
					}
					$c = $chunk[ $i ];
					++$i;
					if ( '\\' === $c ) {
						$esc = 1;
						continue;
					}
					if ( '"' !== $c ) {
						$error = 'control character in a string';
						--$i;
						break;
					}
					$in_str = false;
					if ( $is_key ) {
						$expect = 'C';
					} else {
						$expect = array() === $stack ? 'E' : 'N';
					}
					continue;
				}
				if ( null !== $num ) {
					$n    = strspn( $chunk, '0123456789+-.eE', $i );
					$num .= substr( $chunk, $i, $n );
					$i   += $n;
					if ( $i >= $len ) {
						break;
					}
					if ( 1 !== preg_match( '/^-?(?:0|[1-9]\d*)(?:\.\d+)?(?:[eE][+-]?\d+)?$/', $num ) ) {
						$error = 'bad number';
						break;
					}
					$num    = null;
					$expect = array() === $stack ? 'E' : 'N';
					continue;
				}
				if ( null !== $lit ) {
					$n    = strspn( $chunk, 'abcdefghijklmnopqrstuvwxyz', $i );
					$lit .= substr( $chunk, $i, $n );
					$i   += $n;
					if ( $i >= $len ) {
						break;
					}
					if ( 'true' !== $lit && 'false' !== $lit && 'null' !== $lit ) {
						$error = 'bad literal';
						break;
					}
					$lit    = null;
					$expect = array() === $stack ? 'E' : 'N';
					continue;
				}
				$i += strspn( $chunk, " \t\r\n", $i );
				if ( $i >= $len ) {
					break;
				}
				$c = $chunk[ $i ];
				if ( 'V' === $expect || 'VA' === $expect ) {
					if ( 'VA' === $expect && ']' === $c ) {
						array_pop( $stack );
						$expect = array() === $stack ? 'E' : 'N';
					} elseif ( array() === $stack && '{' !== $c ) {
						$error = 'the feed is not a JSON object';
						break;
					} elseif ( '{' === $c ) {
						$stack[] = 'o';
						$expect  = 'KO';
					} elseif ( '[' === $c ) {
						$stack[] = 'a';
						$expect  = 'VA';
					} elseif ( '"' === $c ) {
						$in_str = true;
						$is_key = false;
					} elseif ( '-' === $c || ctype_digit( $c ) ) {
						$num = '';
						continue;
					} elseif ( 't' === $c || 'f' === $c || 'n' === $c ) {
						$lit = '';
						continue;
					} else {
						$error = 'unexpected character';
						break;
					}
				} elseif ( 'KO' === $expect || 'K' === $expect ) {
					if ( 'KO' === $expect && '}' === $c ) {
						array_pop( $stack );
						$expect = array() === $stack ? 'E' : 'N';
					} elseif ( '"' === $c ) {
						$in_str = true;
						$is_key = true;
					} else {
						$error = 'expected a key';
						break;
					}
				} elseif ( 'C' === $expect ) {
					if ( ':' !== $c ) {
						$error = 'expected a colon';
						break;
					}
					$expect = 'V';
				} elseif ( 'N' === $expect ) {
					$top = end( $stack );
					if ( ',' === $c ) {
						$expect = 'o' === $top ? 'K' : 'V';
					} elseif ( ( '}' === $c && 'o' === $top ) || ( ']' === $c && 'a' === $top ) ) {
						array_pop( $stack );
						$expect = array() === $stack ? 'E' : 'N';
					} else {
						$error = 'expected a comma or a closing bracket';
						break;
					}
				} else {
					$error = 'data after the end of the feed';
					break;
				}
				++$i;
			}
			if ( '' !== $error ) {
				$error .= ' at byte ' . ( $base + $i );
			}
			$base += $len;
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		if ( '' !== $error ) {
			return $error;
		}
		if ( 0 === $base ) {
			return 'the file is empty';
		}
		if ( 'E' !== $expect || $in_str || null !== $num || null !== $lit ) {
			return 'the feed ends early at byte ' . $base;
		}

		return '';
	}

	/* --------------------------------------------------------------------
	 * Run
	 * ------------------------------------------------------------------ */

	/**
	 * API key from wp-config. Never written to options, status, or logs.
	 * Unused once the central feed is configured.
	 *
	 * @return string
	 */
	private static function api_key() {
		return defined( 'RW_MAINT_WFI_API_KEY' ) ? (string) constant( 'RW_MAINT_WFI_API_KEY' ) : '';
	}

	/**
	 * Reader bearer. Not the Wordfence key, and never written to status or logs.
	 *
	 * @return string
	 */
	private static function read_token() {
		$token = defined( 'WORDFENCE_FEED_READ_TOKEN' ) ? (string) constant( 'WORDFENCE_FEED_READ_TOKEN' ) : '';
		$token = apply_filters( 'rw_maint_vuln_read_token', $token );

		return is_string( $token ) ? trim( $token ) : '';
	}

	/**
	 * Central reader origin, no path. Empty when this hub still calls Wordfence.
	 *
	 * @return string
	 */
	private static function feed_base() {
		$base = defined( 'RW_MAINT_WFI_FEED_URL' ) ? (string) constant( 'RW_MAINT_WFI_FEED_URL' ) : '';
		$base = apply_filters( 'rw_maint_vuln_feed_base', $base );

		return is_string( $base ) ? untrailingslashit( trim( $base ) ) : '';
	}

	/**
	 * wordfence until both central settings are present (even if one is wrong).
	 * A half-set pair stays central so refresh does not call Wordfence.
	 *
	 * @return string central or wordfence
	 */
	public static function feed_mode() {
		if ( '' !== self::feed_base() || '' !== self::read_token() ) {
			return 'central';
		}

		return 'wordfence';
	}

	/**
	 * An https origin with no path, query or userinfo, and a token of at least 16 characters.
	 * The Wordfence API key is not consulted.
	 *
	 * @param string $base  Reader origin.
	 * @param string $token Reader bearer.
	 * @return bool
	 */
	public static function accepts_central_config( $base, $token ) {
		$token = trim( (string) $token );
		if ( strlen( $token ) < 16 || false !== strpos( $token, ' ' ) ) {
			return false;
		}
		$parts = wp_parse_url( untrailingslashit( trim( (string) $base ) ) );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}
		if ( 'https' !== $parts['scheme'] || ! empty( $parts['user'] ) || ! empty( $parts['pass'] ) || ! empty( $parts['query'] ) || ! empty( $parts['fragment'] ) ) {
			return false;
		}
		$path = isset( $parts['path'] ) ? (string) $parts['path'] : '';

		return '' === $path || '/' === $path;
	}

	/**
	 * @return bool
	 */
	public static function central_configured() {
		return self::accepts_central_config( self::feed_base(), self::read_token() );
	}

	/**
	 * Central mode needs the reader settings. Otherwise the Wordfence key.
	 *
	 * @return bool
	 */
	public static function configured() {
		if ( 'central' === self::feed_mode() ) {
			return self::central_configured();
		}

		return strlen( self::api_key() ) >= 16;
	}

	/**
	 * A stored copy's state once age is applied. fresh is only for a download
	 * that just succeeded; a later read of the same file is cached.
	 *
	 * @param int    $stored_at    When this hub saved the copy.
	 * @param string $server_state fresh, cached, fallback, failed, or ''.
	 * @param int    $now          Time.
	 * @return string cached, fallback or failed
	 */
	public static function local_source( $stored_at, $server_state, $now ) {
		$stored_at = (int) $stored_at;
		$now       = (int) $now;
		$age       = $now - $stored_at;
		if ( $stored_at <= 0 || $age < 0 || $age >= self::KEEP_GOOD_FOR ) {
			return 'failed';
		}
		if ( 'failed' === $server_state || 'fallback' === $server_state || $age >= self::FRESH_FOR ) {
			return 'fallback';
		}

		return 'cached';
	}

	/**
	 * True only for a fresh or cached copy younger than 24 hours.
	 * Fallback, failed and older data are not an up-to-date security check.
	 *
	 * @param string $source    fresh, cached, fallback or failed.
	 * @param int    $stored_at When the copy was saved.
	 * @param int    $now       Time.
	 * @return bool
	 */
	public static function is_current( $source, $stored_at, $now ) {
		$source = (string) $source;
		if ( 'fresh' !== $source && 'cached' !== $source ) {
			return false;
		}
		$stored_at = (int) $stored_at;
		$age       = (int) $now - $stored_at;

		return $stored_at > 0 && $age >= 0 && $age < self::STALE_AFTER;
	}

	/**
	 * Cron: refresh feeds, then scan. Neither overlaps another check.
	 *
	 * @return void
	 */
	public static function run_daily() {
		if ( ! self::acquire_lock() ) {
			return;
		}
		try {
			self::refresh_unlocked();
			self::run_locked();
		} finally {
			self::release_lock();
		}
	}

	/**
	 * Cron: match the cached feeds. Does not download.
	 *
	 * @return void
	 */
	public static function run_scan() {
		self::run();
	}

	/**
	 * Download both feeds if the cached copy is due. Does not match or alert.
	 *
	 * @return array<string,mixed>
	 */
	public static function refresh_feeds() {
		if ( ! self::acquire_lock() ) {
			return array(
				'skipped'    => true,
				'error'      => 'Another vulnerability check is already running.',
				'scanner'    => array(),
				'production' => array(),
			);
		}
		try {
			return self::refresh_unlocked();
		} finally {
			self::release_lock();
		}
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function refresh_unlocked() {
		if ( ! self::configured() ) {
			$error  = 'central' === self::feed_mode()
				? 'The central Wordfence feed is not configured. Set RW_MAINT_WFI_FEED_URL and WORDFENCE_FEED_READ_TOKEN.'
				: 'RW_MAINT_WFI_API_KEY is not set.';
			$failed = array(
				'files'       => array(),
				'source'      => 'failed',
				'error'       => $error,
				'retry_after' => null,
				'code'        => 0,
			);

			return array(
				'skipped'    => false,
				'error'      => $error,
				'scanner'    => $failed,
				'production' => $failed,
			);
		}
		self::$memo_status = true;
		self::$status_memo = null;
		try {
			$scanner    = self::fetch_feed();
			$production = self::fetch_production_feed();
			self::schedule_retry( $scanner );
			if ( 'failed' === $production['source'] ) {
				self::schedule_retry( $production );
			}

			return array(
				'skipped'    => false,
				'error'      => '',
				'scanner'    => $scanner,
				'production' => $production,
			);
		} finally {
			self::$memo_status = false;
			self::$status_memo = null;
		}
	}

	/**
	 * Manual and 30-minute scans. Reads the cached feeds and does not download.
	 *
	 * @return array<string,mixed> Status.
	 */
	public static function run() {
		if ( ! self::acquire_lock() ) {
			return self::note_skip();
		}
		try {
			return self::run_locked();
		} finally {
			self::release_lock();
		}
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function note_skip() {
		$status             = get_option( self::STATUS, array() );
		$status             = is_array( $status ) ? $status : array();
		$status['at']       = time();
		$status['skipped']  = true;
		$status['error']    = 'Another vulnerability check is already running.';
		update_option( self::STATUS, $status, false );

		return $status;
	}

	/**
	 * @return array<string,mixed> Status.
	 */
	private static function run_locked() {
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
			'current'           => false,
			'freshness'         => '',
			'scanner_source'    => 'failed',
			'production_source' => 'failed',
			'skipped'           => false,
		);
		// A failed run keeps the time of the last complete one.
		$status    = array_merge( $status, self::last_check() );
		$report    = self::inventory_report( (int) $status['at'] );
		$inventory = $report['installs'];
		$counts    = array( 'complete' => 0, 'incomplete' => 0, 'stale' => 0, 'missing' => 0 );
		$states    = array();
		foreach ( $report['sites'] as $sid => $r ) {
			$state = is_array( $r ) && isset( $r['state'], $counts[ $r['state'] ] ) ? (string) $r['state'] : 'missing';
			++$counts[ $state ];
			$states[ (int) $sid ] = $state;
		}
		$unassessed = array();
		foreach ( $report['sites'] as $sid => $r ) {
			$unassessed[ (int) $sid ] = is_array( $r ) && isset( $r['unassessed'] ) ? (int) $r['unassessed'] : 0;
		}
		$status['inventory']  = $counts;
		$status['unassessed'] = array_sum( $unassessed );
		$status['preserved']  = 0;
		update_option( self::INVENTORY_STATE, $states, false );
		update_option( self::UNASSESSED, $unassessed, false );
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
			return self::finish( $status, false );
		}

		$wanted = array();
		foreach ( array_keys( $inventory ) as $k ) {
			$wanted[ substr( $k, (int) strpos( $k, ':' ) + 1 ) ] = true;
		}
		// Cached bytes only. Refresh is a different job, so a scan cannot
		// start a Wordfence download.
		$feed                     = self::local_feed( 'scanner' );
		$status['scanner_source'] = $feed['source'];
		$after                    = array();
		$got                      = self::read_first_good( $feed['files'], $wanted, 'slug' );
		$read                     = false === $got ? false : $got['count'];
		foreach ( false === $got ? array() : $got['records'] as $record ) {
			foreach ( self::match_record( $record, $inventory ) as $f ) {
				$after[ self::key( $f ) ] = $f;
			}
		}
		if ( false === $read ) {
			$status['error'] = '' !== $feed['error'] ? $feed['error'] : 'The scanner feed could not be read.';
			return self::finish( $status, false );
		}
		$status['records']         = (int) $read;
		$status['checked_at']      = time();
		$status['scanner_copy_at'] = self::copy_time( $got['file'] );
		if ( '' !== $feed['error'] ) {
			$status['error'] = $feed['error'];
		}

		$prod_read                   = false;
		$prod                        = self::local_feed( 'production' );
		$status['production_source'] = $prod['source'];
		if ( array() !== $after ) {
			$ids = array();
			foreach ( $after as $f ) {
				$ids[ $f['vuln_id'] ] = true;
			}
			$got_p  = self::read_first_good( $prod['files'], $ids, 'id' );
			$read_p = false === $got_p ? false : $got_p['count'];
			$intel  = array();
			foreach ( false === $got_p ? array() : $got_p['records'] as $record ) {
				$row = self::intel_from_record( $record );
				if ( is_array( $row ) ) {
					$intel[ $row['id'] ] = $row;
				}
			}
			if ( false === $read_p ) {
				// Nothing complete to read: no partial scores.
				$status['production_source'] = 'failed';
				$status['error']             = trim( $status['error'] . ' ' . ( '' !== $prod['error'] ? $prod['error'] : 'The production feed could not be read.' ) . ' Findings have no CVSS score from this run.' );
			} else {
				if ( '' !== $prod['error'] ) {
					$status['error'] = trim( $status['error'] . ' ' . $prod['error'] );
				}
				$status['intel_records']      = (int) $read_p;
				$status['production_copy_at'] = self::copy_time( $got_p['file'] );
				$status['production_bytes']   = (int) filesize( $got_p['file'] );
				$after                        = self::apply_intel( $after, $intel );
				$prod_read                    = true;
			}
		} else {
			$status['production_copy_at'] = isset( $prod['files'][0] ) ? self::copy_time( $prod['files'][0] ) : 0;
			if ( '' !== $prod['error'] && '' === $status['error'] ) {
				$status['error'] = $prod['error'];
			}
		}
		// H3: a finding the production feed was read for, and still has no
		// score, is confirmed unscored.
		foreach ( $after as $k => $f ) {
			if ( ! isset( $f['score'] ) || ! is_numeric( $f['score'] ) ) {
				$after[ $k ]['unscored_since'] = (int) $status['at'];
				if ( $prod_read ) {
					$after[ $k ]['unscored_confirmed'] = true;
				}
			}
		}
		$before = get_option( self::FINDINGS, array() );
		$before = is_array( $before ) ? $before : array();
		$after  = self::carry_over( $before, $after );
		// H1: only fresh, complete evidence resolves a finding.
		$feed_current        = self::is_current( $status['scanner_source'], (int) $status['scanner_copy_at'], (int) $status['at'] );
		list( $after, $kept ) = self::preserve( $before, $after, $report['sites'], $feed_current, time() );
		$status['preserved'] = $kept;
		$status['needs_review'] = 0;
		foreach ( $after as $k => $f ) {
			$after[ $k ]['classification'] = self::classify( $f );
			if ( isset( $f['score'] ) && is_numeric( $f['score'] ) ) {
				++$status['scored'];
			} else {
				++$status['needs_review'];
			}
		}
		$status['findings'] = count( $after );

		$change = self::diff( $before, $after );
		$now    = time();
		foreach ( $change['new'] as $f ) {
			RW_Maint_Observations::record( (int) $f['site'], 'vuln', 'found', 'wordfence_intelligence', null, $now, substr( $f['type'] . ' ' . $f['slug'] . ' ' . $f['version'] . ': ' . $f['title'], 0, 191 ), $f['score'] );
		}
		$status['alerted'] = 0;
		if ( class_exists( 'RW_Maint_Events' ) ) {
			// H2: the ledger decides, so an unchanged finding never alerts twice
			// and a returning one is a new, linked occurrence.
			$ledger = get_option( self::ALERTS, array() );
			$ledger = is_array( $ledger ) ? $ledger : array();
			$plan   = self::plan_alerts( $ledger, $before, $after, $change['resolved'], $now );
			$after  = $plan['after'];
			// N1: each event is stored in the outbox before the ledger says it
			// was sent. An event that cannot be stored keeps its old ledger entry,
			// so the next scan plans it again with the same key. A crash between
			// the two writes leaves a stored event and an unsaved ledger: the next
			// scan plans the same key, which the outbox already holds once.
			$queued                 = array();
			$status['review_filed'] = 0;
			$status['queue_failed'] = 0;
			foreach ( $plan['send'] as $item ) {
				$event = 'vuln_needs_review' === $item['type']
					? RW_Maint_Events::build_vuln_needs_review( $item['finding'], $item['occurrence'], $item['previous'] )
					: RW_Maint_Events::build_vuln_found( $item['finding'], $item['occurrence'], $item['previous'] );
				if ( RW_Maint_Events::queue( $event ) ) {
					$queued[] = $event;
					if ( 'vuln_needs_review' === $item['type'] ) {
						++$status['review_filed'];
					} else {
						++$status['alerted'];
					}
					continue;
				}
				++$status['queue_failed'];
				if ( isset( $ledger[ $item['key'] ] ) ) {
					$plan['ledger'][ $item['key'] ] = $ledger[ $item['key'] ];
				} else {
					unset( $plan['ledger'][ $item['key'] ] );
				}
				if ( 'vuln_found' === $item['type'] ) {
					unset( $after[ $item['key'] ]['alerted'] );
				}
			}
			do_action( 'rw_maint_vuln_alerts_queued', $queued ); // Tests: simulate a crash before the ledger is saved.
			update_option( self::ALERTS, $plan['ledger'], false );
			RW_Maint_Events::deliver_queued( $queued );
		}
		foreach ( $change['resolved'] as $f ) {
			RW_Maint_Observations::record( (int) $f['site'], 'vuln', 'resolved', 'wordfence_intelligence', null, $now, substr( $f['type'] . ' ' . $f['slug'] . ': ' . $f['title'], 0, 191 ), isset( $f['score'] ) ? $f['score'] : null );
		}
		update_option( self::FINDINGS, $after, false );
		$status['new']      = count( $change['new'] );
		$status['resolved'] = count( $change['resolved'] );

		return self::finish( $status, true );
	}

	/**
	 * Store the run and say when it must not be read as a clean bill of health.
	 *
	 * @param array<string,mixed> $status Status.
	 * @param bool                $audit  Write the audit row (a finished scan).
	 * @return array<string,mixed>
	 */
	private static function finish( array $status, $audit ) {
		$scanner    = isset( $status['scanner_source'] ) ? (string) $status['scanner_source'] : '';
		$production = isset( $status['production_source'] ) ? (string) $status['production_source'] : '';
		$now        = isset( $status['at'] ) ? (int) $status['at'] : time();
		$status['current']   = self::is_current( $scanner, isset( $status['scanner_copy_at'] ) ? (int) $status['scanner_copy_at'] : 0, $now )
			&& self::is_current( $production, isset( $status['production_copy_at'] ) ? (int) $status['production_copy_at'] : 0, $now );
		$status['freshness'] = self::freshness_note( $status );
		if ( '' === $status['error'] && '' !== $status['freshness'] ) {
			$status['error'] = $status['freshness'];
		}
		update_option( self::STATUS, $status, false );
		if ( $audit && class_exists( 'RW_Maint_Audit' ) ) {
			RW_Maint_Audit::log( 'vulnerability_check', array_diff_key( $status, array( 'error' => 1 ) ) );
		}

		return $status;
	}

	/**
	 * @param array<string,mixed> $status Status.
	 * @return string
	 */
	private static function freshness_note( array $status ) {
		if ( ! empty( $status['current'] ) ) {
			return '';
		}
		$scanner    = isset( $status['scanner_source'] ) && is_string( $status['scanner_source'] ) && '' !== $status['scanner_source'] ? $status['scanner_source'] : 'missing';
		$production = isset( $status['production_source'] ) && is_string( $status['production_source'] ) && '' !== $status['production_source'] ? $status['production_source'] : 'missing';

		return 'Not an up-to-date security check (scanner ' . $scanner . ', production ' . $production . '). An empty list does not mean the site is clean.';
	}

	/**
	 * Read the first good copy that reads completely. A copy that does not
	 * (cut or damaged on disk) is deleted and the next one is tried; records
	 * from a copy that failed are thrown away, never half-applied.
	 *
	 * @param array<int,string>  $files  Good copies, newest first.
	 * @param array<string,bool> $wanted Slugs or ids.
	 * @param string             $field  slug or id.
	 * @return array{count:int,records:array<int,array<string,mixed>>,file:string}|false
	 */
	private static function read_first_good( array $files, array $wanted, $field ) {
		foreach ( $files as $file ) {
			$records = array();
			$count   = self::each_record(
				$file,
				$wanted,
				static function ( $record ) use ( &$records ) {
					$records[] = $record;
				},
				$field
			);
			if ( false !== $count ) {
				return array(
					'count'   => (int) $count,
					'records' => $records,
					'file'    => $file,
				);
			}
			self::forget_copy( $file );
		}

		return false;
	}

	/**
	 * After a rate limit, a rejected 200, or a server error, with no good
	 * copy to fall back on, run once more later (Retry-After, at least 15
	 * minutes, at most 6 hours). A rejected 200 has no Retry-After; 15
	 * minutes is long enough that the follow-up is not a second immediate hit.
	 *
	 * @param array{source:string,retry_after:int|null,code:int} $fetch fetch_cached() result.
	 * @return int 0, or when the retry is due.
	 */
	private static function schedule_retry( array $fetch ) {
		$code = (int) $fetch['code'];
		if ( ! self::configured() || 'failed' !== $fetch['source'] || ! ( 0 === $code || 200 === $code || 429 === $code || $code >= 500 ) || ! function_exists( 'wp_schedule_single_event' ) ) {
			return 0;
		}
		$next = function_exists( 'wp_next_scheduled' ) ? wp_next_scheduled( self::RETRY_HOOK ) : false;
		if ( $next ) {
			return (int) $next;
		}
		$at = time() + min( self::BLOCK_MAX, max( 900, (int) $fetch['retry_after'] ) ) + 60;
		wp_schedule_single_event( $at, self::RETRY_HOOK );

		return $at;
	}

	/**
	 * Plugins, themes and WordPress for one site, from a MainWP collect() result.
	 *
	 * Options arrive as a list of {name, value} rows. On MainWP 6.5 the WordPress
	 * version is site_info.wpversion, not a wp_sync column. sync.version and
	 * site_info.child_version are the MainWP Child plugin.
	 *
	 * @param int                 $site_id Portal site.
	 * @param array<string,mixed> $src     collect() result.
	 * @return array<string,array<int,array{site:int,version:string}>>
	 */
	public static function site_installs( $site_id, array $src ) {
		$report = self::site_report( $site_id, $src );

		return $report['installs'];
	}

	/**
	 * One site's inventory and how far it can be trusted (H1).
	 *
	 * state:     complete   plugins, themes and WordPress were all read in
	 *                       full from a sync less than 48 hours old.
	 *            incomplete a fresh sync, but at least one list is missing,
	 *                       empty or has rows that could not be read, or an
	 *                       ordinary plugin or theme is listed without a
	 *                       version.
	 * unassessed: must-use plugins that cannot be assessed (S1/S1b: no
	 *            version, or a filename that is not a slug). They do not
	 *            make the site incomplete; a finding on one is held
	 *            (version_unknown), never resolved.
	 *            stale      the last sync is older than 48 hours, or its time
	 *                       is unknown. Nothing on the site is resolved.
	 *            missing    MainWP returned nothing for the site.
	 * collected: per type (plugin, theme, core), whether that list can
	 *            resolve findings.
	 * unknown:   per type, slugs whose version could not be read.
	 *
	 * @param int                 $site_id Portal site id.
	 * @param array<string,mixed> $src     RW_Maint_MainWP_Status::collect().
	 * @param int                 $now     Time.
	 * @return array{installs:array<string,array<int,array{site:int,version:string}>>,state:string,collected:array<string,bool>,unknown:array<string,array<int,string>>,synced_at:int,unassessed?:int,held?:array<string,array<int,string>>}
	 */
	public static function site_report( $site_id, array $src, $now = 0 ) {
		$now     = $now > 0 ? (int) $now : time();
		$inv     = array();
		$id      = (int) $site_id;
		$opts    = self::named_options( isset( $src['options'] ) ? $src['options'] : array() );
		$website = isset( $src['website'] ) && is_array( $src['website'] ) ? $src['website'] : array();
		$sync    = isset( $src['sync'] ) && is_array( $src['sync'] ) ? $src['sync'] : array();
		$out     = array(
			'installs'   => array(),
			'state'      => 'missing',
			'collected'  => array( 'plugin' => false, 'theme' => false, 'core' => false ),
			'unknown'    => array( 'plugin' => array(), 'theme' => array() ),
			'synced_at'  => isset( $sync['dtsSync'] ) && is_numeric( $sync['dtsSync'] ) ? (int) $sync['dtsSync'] : 0,
			'unassessed' => 0,
			'held'       => array( 'plugin' => array(), 'theme' => array() ),
		);
		foreach ( array( 'plugin' => 'plugins', 'theme' => 'themes' ) as $type => $field ) {
			$from_opt = isset( $opts[ $field ] ) && '' !== $opts[ $field ] && '[]' !== $opts[ $field ] && null !== $opts[ $field ];
			$blob     = $from_opt ? $opts[ $field ] : ( isset( $website[ $field ] ) ? $website[ $field ] : null );
			$list     = self::components_report( $blob, $type );
			foreach ( $list['items'] as $c ) {
				$inv[ $type . ':' . $c['slug'] ][] = array( 'site' => $id, 'version' => $c['version'] );
			}
			$out['collected'][ $type ] = $list['read'] && 0 === $list['opaque'];
			$out['unknown'][ $type ]   = $list['unknown'];
			$out['unassessed']        += $list['mu_count'];
			$out['held'][ $type ]      = $list['mu_skipped'];
		}
		$core = self::wordpress_version( $src );
		if ( '' !== $core ) {
			$inv['core:wordpress'][]   = array( 'site' => $id, 'version' => $core );
			$out['collected']['core'] = true;
		}
		$out['installs'] = $inv;

		$any = $out['collected']['plugin'] || $out['collected']['theme'] || $out['collected']['core'] || array() !== $inv;
		if ( ! $any && 0 === $out['synced_at'] ) {
			$out['state'] = 'missing';
		} elseif ( 0 === $out['synced_at'] || $now - $out['synced_at'] > self::INVENTORY_STALE_AFTER ) {
			$out['state'] = 'stale';
		} elseif ( ! $out['collected']['plugin'] || ! $out['collected']['theme'] || ! $out['collected']['core'] || array() !== $out['unknown']['plugin'] || array() !== $out['unknown']['theme'] ) {
			$out['state'] = 'incomplete';
		} else {
			$out['state'] = 'complete';
		}

		return $out;
	}

	/**
	 * WordPress version for one collected site. Empty when MainWP has not synced it.
	 *
	 * @param array<string,mixed> $src collect() result.
	 * @return string
	 */
	public static function wordpress_version( array $src ) {
		$options = self::named_options( isset( $src['options'] ) ? $src['options'] : array() );
		$sync    = isset( $src['sync'] ) && is_array( $src['sync'] ) ? $src['sync'] : array();
		$website = isset( $src['website'] ) && is_array( $src['website'] ) ? $src['website'] : array();
		foreach ( array( $options, $sync, $website ) as $bag ) {
			if ( ! isset( $bag['site_info'] ) ) {
				continue;
			}
			$info = self::assoc_blob( $bag['site_info'] );
			if ( is_array( $info ) && array_key_exists( 'wpversion', $info ) ) {
				$version = self::version_token( $info['wpversion'] );
				if ( '' !== $version ) {
					return $version;
				}
			}
		}
		foreach ( array( $sync, $website, $options ) as $bag ) {
			if ( array_key_exists( 'wpversion', $bag ) ) {
				$version = self::version_token( $bag['wpversion'] );
				if ( '' !== $version ) {
					return $version;
				}
			}
		}

		return '';
	}

	/**
	 * MainWP option rows ({name, value}) or an already-keyed map.
	 *
	 * @param mixed $options Options.
	 * @return array<string,mixed>
	 */
	private static function named_options( $options ) {
		if ( ! is_array( $options ) ) {
			return array();
		}
		$map = array();
		foreach ( $options as $key => $value ) {
			if ( is_array( $value ) && isset( $value['name'] ) && is_scalar( $value['name'] ) && array_key_exists( 'value', $value ) ) {
				$map[ (string) $value['name'] ] = $value['value'];
				continue;
			}
			if ( is_string( $key ) ) {
				$map[ $key ] = $value;
			}
		}

		return $map;
	}

	/**
	 * JSON or a serialized array. Objects are never created.
	 *
	 * @param mixed $value Raw option.
	 * @return array<string,mixed>|null
	 */
	private static function assoc_blob( $value ) {
		if ( is_array( $value ) ) {
			return $value;
		}
		if ( ! is_string( $value ) ) {
			return null;
		}
		$trim = trim( $value );
		if ( '' === $trim ) {
			return null;
		}
		if ( '{' === $trim[0] || '[' === $trim[0] ) {
			$decoded = json_decode( $trim, true );
			return is_array( $decoded ) ? $decoded : null;
		}
		if ( preg_match( '/^a:\d+:/', $trim ) ) {
			$decoded = unserialize( $trim, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- MainWP may store site_info serialized; no objects allowed.
			return is_array( $decoded ) ? $decoded : null;
		}

		return null;
	}

	/**
	 * A WordPress version token. The MainWP Child version is not accepted here
	 * because callers never pass that field.
	 *
	 * @param mixed $value Raw version.
	 * @return string
	 */
	private static function version_token( $value ) {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$text = trim( (string) $value );
		if ( '' === $text || strlen( $text ) > 32 || 1 !== preg_match( '/^\d+\.\d+(?:\.\d+)*(?:[-.][A-Za-z0-9]+)*$/', $text ) ) {
			return '';
		}

		return $text;
	}

	/**
	 * "type:slug" => installs, across active sites, from MainWP's own data.
	 *
	 * @return array<string,array<int,array{site:int,version:string}>>
	 */
	public static function inventory() {
		$report = self::inventory_report();

		return $report['installs'];
	}

	/**
	 * Installs across active sites, and each site's site_report() without
	 * its installs (H1).
	 *
	 * The filter rw_maint_vuln_inventory_report returns the whole report.
	 * The older rw_maint_vuln_inventory returns installs only; its sites are
	 * then treated as complete and fresh.
	 *
	 * @param int $now Time.
	 * @return array{installs:array<string,array<int,array{site:int,version:string}>>,sites:array<int,array<string,mixed>>}
	 */
	public static function inventory_report( $now = 0 ) {
		$now      = $now > 0 ? (int) $now : time();
		$injected = apply_filters( 'rw_maint_vuln_inventory_report', null, $now );
		if ( is_array( $injected ) && isset( $injected['installs'], $injected['sites'] ) && is_array( $injected['installs'] ) && is_array( $injected['sites'] ) ) {
			return $injected;
		}
		$injected = apply_filters( 'rw_maint_vuln_inventory', null );
		if ( is_array( $injected ) ) {
			$sites = array();
			foreach ( $injected as $installs ) {
				foreach ( (array) $installs as $install ) {
					$sites[ (int) $install['site'] ] = array(
						'state'     => 'complete',
						'collected' => array( 'plugin' => true, 'theme' => true, 'core' => true ),
						'unknown'   => array( 'plugin' => array(), 'theme' => array() ),
						'synced_at' => $now,
					);
				}
			}

			return array( 'installs' => $injected, 'sites' => $sites );
		}
		$out = array( 'installs' => array(), 'sites' => array() );
		global $wpdb;
		$table = RW_Maint_DB::table( 'sites' );
		if ( ! RW_Maint_DB::table_exists( $table ) || ! class_exists( 'RW_Maint_MainWP_Status' ) ) {
			return $out;
		}
		$rows = $wpdb->get_results( "SELECT * FROM {$table} WHERE status = 'active'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name from RW_Maint_DB::table(); no input.
		foreach ( (array) $rows as $site ) {
			$src    = RW_Maint_MainWP_Status::collect( $site );
			$report = self::site_report( (int) $site->portal_site_id, is_array( $src ) ? $src : array(), $now );
			foreach ( $report['installs'] as $key => $rows_for ) {
				foreach ( $rows_for as $row ) {
					$out['installs'][ $key ][] = $row;
				}
			}
			unset( $report['installs'] );
			$out['sites'][ (int) $site->portal_site_id ] = $report;
		}

		return $out;
	}

	/**
	 * Why a finding that this run did not match must be kept (H1).
	 *
	 * @param array<string,mixed>             $f            Stored finding.
	 * @param array<int,array<string,mixed>>  $sites        inventory_report()['sites'].
	 * @param bool                            $feed_current The scanner feed is current.
	 * @return string '' when the finding may be resolved, otherwise the reason.
	 */
	public static function keep_reason( array $f, array $sites, $feed_current ) {
		if ( ! $feed_current ) {
			return 'feed_not_current';
		}
		$site = isset( $f['site'] ) ? (int) $f['site'] : 0;
		if ( ! isset( $sites[ $site ] ) || ! is_array( $sites[ $site ] ) ) {
			return 'inventory_missing';
		}
		$r     = $sites[ $site ];
		$state = isset( $r['state'] ) ? (string) $r['state'] : 'missing';
		if ( 'missing' === $state || 'stale' === $state ) {
			return 'inventory_' . $state;
		}
		$type = isset( $f['type'] ) ? (string) $f['type'] : '';
		if ( empty( $r['collected'][ $type ] ) ) {
			return 'inventory_incomplete';
		}
		$slug = isset( $f['slug'] ) ? (string) $f['slug'] : '';
		if ( ( isset( $r['unknown'][ $type ] ) && in_array( $slug, (array) $r['unknown'][ $type ], true ) ) || ( isset( $r['held'][ $type ] ) && in_array( $slug, (array) $r['held'][ $type ], true ) ) ) {
			return 'version_unknown';
		}

		return '';
	}

	/**
	 * Put back stored findings this run did not match but cannot resolve.
	 * They keep every field (alerted, score) and say since when, and why,
	 * they are only being kept.
	 *
	 * @param array<string,array<string,mixed>> $before       Stored findings.
	 * @param array<string,array<string,mixed>> $after        This run.
	 * @param array<int,array<string,mixed>>    $sites        inventory_report()['sites'].
	 * @param bool                              $feed_current The scanner feed is current.
	 * @param int                               $now          Time.
	 * @return array{0:array<string,array<string,mixed>>,1:int}
	 */
	public static function preserve( array $before, array $after, array $sites, $feed_current, $now ) {
		$kept = 0;
		foreach ( $before as $k => $f ) {
			if ( isset( $after[ $k ] ) || ! is_array( $f ) ) {
				continue;
			}
			$reason = self::keep_reason( $f, $sites, $feed_current );
			if ( '' === $reason ) {
				continue;
			}
			$f['preserved_since'] = ! empty( $f['preserved_since'] ) ? (int) $f['preserved_since'] : (int) $now;
			$f['preserve_reason'] = $reason;
			$after[ $k ]          = $f;
			++$kept;
		}

		return array( $after, $kept );
	}

	/**
	 * Must-use plugins on a site that could not be assessed at the last scan
	 * (S1/S1b), or null before the first scan.
	 *
	 * @param int $site_id Portal site id.
	 * @return int|null
	 */
	public static function site_unassessed( $site_id ) {
		$all = get_option( self::UNASSESSED, array() );

		return is_array( $all ) && isset( $all[ (int) $site_id ] ) ? (int) $all[ (int) $site_id ] : null;
	}

	/**
	 * A site's inventory state from the last scan: complete, incomplete,
	 * stale, missing, or '' before the first scan.
	 *
	 * @param int $site_id Portal site id.
	 * @return string
	 */
	public static function site_inventory( $site_id ) {
		$all = get_option( self::INVENTORY_STATE, array() );

		return is_array( $all ) && isset( $all[ (int) $site_id ] ) ? (string) $all[ (int) $site_id ] : '';
	}

	/**
	 * The Scanner Feed: a private file, downloaded at most once in FRESH_FOR.
	 *
	 * @return array{files:array<int,string>,source:string,error:string,retry_after:int|null,code:int}
	 */
	public static function fetch_feed() {
		return self::fetch_cached( self::FEED_URL, 'wfi-scanner-feed.json', 'fetched', 'bytes', 'scanner feed' );
	}

	/**
	 * The Production Feed (CVSS, severity, CVE), the same way.
	 *
	 * @return array{files:array<int,string>,source:string,error:string,retry_after:int|null,code:int}
	 */
	public static function fetch_production_feed() {
		return self::fetch_cached( self::PRODUCTION_URL, 'wfi-production-feed.json', 'production_fetched', 'production_bytes', 'production feed' );
	}

	/**
	 * Cached feed only. No HTTP.
	 *
	 * @param string $kind scanner or production.
	 * @return array{files:array<int,string>,source:string,error:string,retry_after:int|null,code:int}
	 */
	private static function local_feed( $kind ) {
		$production  = 'production' === $kind;
		$name        = $production ? 'wfi-production-feed.json' : 'wfi-scanner-feed.json';
		$fetched_key = $production ? 'production_fetched' : 'fetched';
		$label       = $production ? 'production feed' : 'scanner feed';
		$out         = array(
			'files'       => array(),
			'source'      => 'failed',
			'error'       => '',
			'retry_after' => null,
			'code'        => 0,
		);
		$dir         = self::private_dir();
		if ( is_wp_error( $dir ) ) {
			$out['error'] = $dir->get_error_message();
			return $out;
		}
		$file         = $dir . '/' . $name;
		$meta         = self::feed_meta();
		$server       = isset( $meta[ $fetched_key . '_server_state' ] ) ? (string) $meta[ $fetched_key . '_server_state' ] : '';
		$out['files'] = self::good_copies( $file, $fetched_key );
		if ( array() === $out['files'] ) {
			$out['error'] = 'The ' . $label . ' has no usable copy.';
			return $out;
		}
		$out['source'] = self::local_source( isset( $meta[ $fetched_key ] ) ? (int) $meta[ $fetched_key ] : 0, $server, time() );
		if ( 'failed' === $out['source'] ) {
			$out['files'] = array();
			$out['error'] = 'The ' . $label . ' has no usable copy.';
			return $out;
		}
		if ( 'fallback' === $out['source'] ) {
			$out['error'] = 'The ' . $label . ' is out of date. Using the last good copy.';
		}

		return $out;
	}

	/**
	 * @param string $kind scanner or production.
	 * @return string
	 */
	private static function central_feed_url( $kind ) {
		return self::feed_base() . '/api/v5/internal/wordfence/feeds/' . $kind;
	}

	/**
	 * Ask the reader before pulling a feed. Null means the feed URL should be fetched.
	 * A 401, a 409 (no usable bytes) or a sha256 we already have does not fetch the body.
	 *
	 * @param string $kind        scanner or production.
	 * @param string $file        Local copy.
	 * @param string $fetched_key Meta field.
	 * @param string $label       Short name.
	 * @return array{files:array<int,string>,source:string,error:string,retry_after:int|null,code:int}|null
	 */
	private static function central_gate( $kind, $file, $fetched_key, $label ) {
		$status = self::central_status();
		if ( empty( $status['ok'] ) ) {
			$files = self::good_copies( $file, $fetched_key );
			$error = isset( $status['error'] ) ? (string) $status['error'] : 'The central feed could not be read.';

			return array(
				'files'       => $files,
				'source'      => array() === $files ? 'failed' : 'fallback',
				'error'       => $error . ( array() === $files ? '' : ' Using the last good copy.' ),
				'retry_after' => isset( $status['retry_after'] ) ? $status['retry_after'] : null,
				'code'        => isset( $status['code'] ) ? (int) $status['code'] : 0,
			);
		}
		$feeds = isset( $status['feeds'] ) && is_array( $status['feeds'] ) ? $status['feeds'] : array();
		$feed  = isset( $feeds[ $kind ] ) && is_array( $feeds[ $kind ] ) ? $feeds[ $kind ] : array();
		$state = isset( $feed['state'] ) ? self::normalize_state( (string) $feed['state'] ) : 'failed';
		$bytes = ! empty( $feed['bytes_available'] );
		if ( ! $bytes || 'failed' === $state || '' === $state ) {
			$files = self::good_copies( $file, $fetched_key );

			return array(
				'files'       => $files,
				'source'      => array() === $files ? 'failed' : 'fallback',
				'error'       => 'The central ' . $label . ' has no usable copy (HTTP 409).' . ( array() === $files ? '' : ' Using the last good copy.' ),
				'retry_after' => null,
				'code'        => 409,
			);
		}
		$sha   = isset( $feed['sha256'] ) ? strtolower( (string) $feed['sha256'] ) : '';
		$local = self::file_sha256( $file );
		if ( 1 === preg_match( '/^[a-f0-9]{64}$/', $sha ) && 64 === strlen( $local ) && hash_equals( $sha, $local ) ) {
			$meta   = self::feed_meta();
			$now    = time();
			$result = array(
				'feed_state' => $state,
				'feed_date'  => isset( $feed['feed_date'] ) && is_string( $feed['feed_date'] ) ? $feed['feed_date'] : '',
				'etag'       => '"sha256-' . $sha . '"',
				'sha256'     => $sha,
			);
			self::remember_feed( $meta, $fetched_key, $state, $result );
			if ( 'fresh' === $state || 'cached' === $state ) {
				$meta[ $fetched_key ] = $now;
			} elseif ( empty( $meta[ $fetched_key ] ) || ( $now - (int) $meta[ $fetched_key ] ) >= self::KEEP_GOOD_FOR ) {
				$meta[ $fetched_key ] = $now - self::FRESH_FOR - 1;
			}
			update_option( self::FEED_META, $meta, false );
			$source = self::local_source( (int) $meta[ $fetched_key ], $state, $now );
			$files  = self::good_copies( $file, $fetched_key );

			return array(
				'files'       => $files,
				'source'      => array() === $files ? 'failed' : $source,
				'error'       => 'fallback' === $source ? 'The central ' . $label . ' is a fallback copy. Using the last good copy.' : '',
				'retry_after' => null,
				'code'        => 200,
			);
		}

		return null;
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function central_status() {
		if ( self::$memo_status && is_array( self::$status_memo ) ) {
			return self::$status_memo;
		}
		$loaded = self::load_central_status();
		if ( self::$memo_status ) {
			self::$status_memo = $loaded;
		}

		return $loaded;
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function load_central_status() {
		$dir = self::private_dir();
		if ( is_wp_error( $dir ) ) {
			return array(
				'ok'          => false,
				'code'        => 0,
				'error'       => $dir->get_error_message(),
				'retry_after' => null,
			);
		}
		$tmp    = $dir . '/wfi-status.part-' . bin2hex( random_bytes( 4 ) );
		$result = self::download_with_retries( self::feed_base() . '/api/v5/internal/wordfence/status', $tmp, '' );
		$code   = isset( $result['code'] ) ? (int) $result['code'] : 0;
		if ( empty( $result['ok'] ) ) {
			self::unlink_quiet( $tmp );
			if ( 401 === $code || 403 === $code ) {
				$error = 'The central feed refused the read token.';
			} elseif ( 503 === $code ) {
				$error = 'The central feed reader is not configured.';
			} else {
				$why   = isset( $result['reason'] ) && is_string( $result['reason'] ) && '' !== $result['reason'] ? $result['reason'] : 'HTTP ' . $code;
				$error = 'The central feed could not be reached (' . $why . ').';
			}

			return array(
				'ok'          => false,
				'code'        => $code,
				'error'       => $error,
				'retry_after' => isset( $result['retry_after'] ) ? $result['retry_after'] : null,
			);
		}
		$decoded = self::read_small_json( $tmp, 2097152 );
		self::unlink_quiet( $tmp );
		if ( ! is_array( $decoded ) || ! isset( $decoded['feeds'] ) || ! is_array( $decoded['feeds'] ) ) {
			return array(
				'ok'          => false,
				'code'        => $code,
				'error'       => 'The central feed status was not valid.',
				'retry_after' => null,
			);
		}

		return array(
			'ok'          => true,
			'code'        => 200,
			'feeds'       => $decoded['feeds'],
			'error'       => '',
			'retry_after' => null,
		);
	}

	/**
	 * @param string $path File.
	 * @param int    $max  Bytes.
	 * @return array<string,mixed>|null
	 */
	private static function read_small_json( $path, $max ) {
		if ( ! is_string( $path ) || ! is_file( $path ) || filesize( $path ) > $max ) {
			return null;
		}
		$raw = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- small status JSON, capped above.
		if ( ! is_string( $raw ) || '' === $raw ) {
			return null;
		}
		$decoded = json_decode( $raw, true );

		return is_array( $decoded ) ? $decoded : null;
	}

	/**
	 * @param array<string,mixed> $meta        Feed meta.
	 * @param string              $fetched_key Meta field.
	 * @param string              $state       Reader state.
	 * @param array<string,mixed> $result      Download result.
	 * @return void
	 */
	private static function remember_feed( array &$meta, $fetched_key, $state, array $result ) {
		if ( '' !== $state ) {
			$meta[ $fetched_key . '_server_state' ] = $state;
		}
		if ( ! empty( $result['feed_date'] ) && is_string( $result['feed_date'] ) ) {
			$meta[ $fetched_key . '_feed_date' ] = $result['feed_date'];
		}
		$etag = isset( $result['etag'] ) && is_string( $result['etag'] ) ? trim( $result['etag'] ) : '';
		$sha  = isset( $result['sha256'] ) && is_string( $result['sha256'] ) ? strtolower( $result['sha256'] ) : '';
		if ( '' === $etag && 1 === preg_match( '/^[a-f0-9]{64}$/', $sha ) ) {
			$etag = '"sha256-' . $sha . '"';
		}
		if ( '' !== $etag ) {
			$meta[ $fetched_key . '_etag' ] = $etag;
		}
		if ( 1 === preg_match( '/^[a-f0-9]{64}$/', $sha ) ) {
			$meta[ $fetched_key . '_sha256' ] = $sha;
		}
	}

	/**
	 * @param string $state Header or status field.
	 * @return string
	 */
	private static function normalize_state( $state ) {
		$state = strtolower( trim( (string) $state ) );
		if ( 'fresh' === $state || 'cached' === $state || 'fallback' === $state || 'failed' === $state ) {
			return $state;
		}

		return '';
	}

	/**
	 * @param string $path File.
	 * @return string 64 hex chars, or ''.
	 */
	private static function file_sha256( $path ) {
		if ( ! is_string( $path ) || ! is_file( $path ) ) {
			return '';
		}
		$hex = hash_file( 'sha256', $path );

		return is_string( $hex ) ? strtolower( $hex ) : '';
	}

	/**
	 * Use today's copy, or download a new one. A download is written to a
	 * temp file and only renamed into place once json_file_error() and the
	 * size check pass, so the cached file is always a complete feed. The
	 * copy it replaces is kept as .prev.
	 *
	 * files lists the good copies to read, newest first, all within
	 * KEEP_GOOD_FOR. source is fresh, cached, fallback (download failed, an
	 * older good copy is used) or failed (nothing usable).
	 *
	 * @param string $url         Feed URL.
	 * @param string $name        File name.
	 * @param string $fetched_key Meta field for when the current copy was downloaded.
	 * @param string $bytes_key   Meta field for its size.
	 * @param string $label       Short name for messages. No secrets.
	 * @return array{files:array<int,string>,source:string,error:string,retry_after:int|null,code:int}
	 */
	private static function fetch_cached( $url, $name, $fetched_key, $bytes_key, $label ) {
		$out = array(
			'files'       => array(),
			'source'      => 'failed',
			'error'       => '',
			'retry_after' => null,
			'code'        => 0,
		);
		$dir = self::private_dir();
		if ( is_wp_error( $dir ) ) {
			$out['error'] = $dir->get_error_message();
			return $out;
		}
		$file = $dir . '/' . $name;
		$meta = self::feed_meta();
		$now  = time();
		if ( is_file( $file ) && ! empty( $meta[ $fetched_key ] ) && $now - (int) $meta[ $fetched_key ] < self::FRESH_FOR ) {
			$server        = isset( $meta[ $fetched_key . '_server_state' ] ) ? (string) $meta[ $fetched_key . '_server_state' ] : '';
			$out['files']  = self::good_copies( $file, $fetched_key );
			$out['source'] = self::local_source( (int) $meta[ $fetched_key ], $server, $now );
			if ( 'fallback' === $out['source'] ) {
				$out['error'] = 'The ' . $label . ' is out of date. Using the last good copy.';
			}
			return $out;
		}

		$blocked = isset( $meta[ $fetched_key . '_blocked_until' ] ) ? (int) $meta[ $fetched_key . '_blocked_until' ] : 0;
		if ( 'wordfence' === self::feed_mode() && $blocked > $now ) {
			$out['files']       = self::good_copies( $file, $fetched_key );
			$out['source']      = array() === $out['files'] ? 'failed' : 'fallback';
			$out['code']        = 429;
			$out['retry_after'] = $blocked - $now;
			$out['error']       = 'Wordfence rate-limited the ' . $label . '; not asking again until ' . gmdate( 'Y-m-d H:i', $blocked ) . ' UTC.' . ( 'fallback' === $out['source'] ? ' Using the last good copy.' : '' );
			return $out;
		}

		if ( 'central' === self::feed_mode() ) {
			if ( ! self::central_configured() ) {
				$out['files']  = self::good_copies( $file, $fetched_key );
				$out['source'] = array() === $out['files'] ? 'failed' : 'fallback';
				$out['error']  = 'The central Wordfence feed is not configured. Set RW_MAINT_WFI_FEED_URL and WORDFENCE_FEED_READ_TOKEN.' . ( 'fallback' === $out['source'] ? ' Using the last good copy.' : '' );
				return $out;
			}
			$kind = false !== strpos( $name, 'production' ) ? 'production' : 'scanner';
			$url  = self::central_feed_url( $kind );
			$gate = self::central_gate( $kind, $file, $fetched_key, $label );
			if ( is_array( $gate ) ) {
				return $gate;
			}
		}

		$etag   = isset( $meta[ $fetched_key . '_etag' ] ) ? (string) $meta[ $fetched_key . '_etag' ] : '';
		$tmp    = $file . '.part-' . bin2hex( random_bytes( 6 ) );
		$result = self::download_with_retries( $url, $tmp, $etag );
		if ( $result['ok'] && ! empty( $result['not_modified'] ) ) {
			$state = isset( $result['feed_state'] ) && is_string( $result['feed_state'] ) && '' !== $result['feed_state'] ? $result['feed_state'] : 'cached';
			self::remember_feed( $meta, $fetched_key, $state, $result );
			if ( 'fresh' === $state || 'cached' === $state ) {
				$meta[ $fetched_key ] = $now;
			}
			update_option( self::FEED_META, $meta, false );
			$out['files']  = self::good_copies( $file, $fetched_key );
			$out['source'] = array() === $out['files'] ? 'failed' : self::local_source( isset( $meta[ $fetched_key ] ) ? (int) $meta[ $fetched_key ] : 0, $state, $now );
			$out['code']   = 304;
			if ( 'fallback' === $out['source'] ) {
				$out['error'] = 'The central ' . $label . ' is a fallback copy. Using the last good copy.';
			} elseif ( 'failed' === $out['source'] ) {
				$out['error'] = 'The central ' . $label . ' has not changed, and there is no usable local copy.';
			}
			return $out;
		}
		if ( $result['ok'] ) {
			if ( is_file( $file ) ) {
				rename( $file, $file . '.prev' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
				$meta[ $fetched_key . '_prev' ] = isset( $meta[ $fetched_key ] ) ? (int) $meta[ $fetched_key ] : 0;
			}
			if ( ! rename( $tmp, $file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
				self::unlink_quiet( $tmp );
				$out['error'] = 'The ' . $label . ' could not be saved.';
				update_option( self::FEED_META, $meta, false );
				$out['files']  = self::good_copies( $file, $fetched_key );
				$out['source'] = array() === $out['files'] ? 'failed' : 'fallback';
				return $out;
			}
			$meta[ $fetched_key ] = $now;
			$meta[ $bytes_key ]   = (int) filesize( $file );
			$state                = isset( $result['feed_state'] ) && is_string( $result['feed_state'] ) && '' !== $result['feed_state'] ? $result['feed_state'] : 'fresh';
			self::remember_feed( $meta, $fetched_key, $state, $result );
			unset( $meta[ $fetched_key . '_blocked_until' ], $meta[ $fetched_key . '_strikes' ] );
			update_option( self::FEED_META, $meta, false );
			$out['files']  = self::good_copies( $file, $fetched_key );
			$out['source'] = ( 'fallback' === $state || 'failed' === $state ) ? 'fallback' : 'fresh';
			$out['code']   = 200;
			if ( 'fallback' === $out['source'] ) {
				$out['error'] = 'The central ' . $label . ' is a fallback copy. Using the last good copy.';
			}
			return $out;
		}

		self::unlink_quiet( $tmp );
		if ( 429 === (int) $result['code'] ) {
			// Back off across runs so the limit is not kept alive by our own requests.
			$strikes                                 = isset( $meta[ $fetched_key . '_strikes' ] ) ? (int) $meta[ $fetched_key . '_strikes' ] + 1 : 1;
			$wait                                    = null !== $result['retry_after'] ? max( 900, (int) $result['retry_after'] ) : min( self::BLOCK_MAX, self::BLOCK_FIRST * ( 2 ** ( min( $strikes, 3 ) - 1 ) ) );
			$meta[ $fetched_key . '_strikes' ]       = $strikes;
			$meta[ $fetched_key . '_blocked_until' ] = $now + $wait;
			update_option( self::FEED_META, $meta, false );
			$result['retry_after'] = $wait;
		}
		$out['code']        = (int) $result['code'];
		$out['retry_after'] = $result['retry_after'];
		$out['files']       = self::good_copies( $file, $fetched_key );
		$out['source']      = array() === $out['files'] ? 'failed' : 'fallback';
		$out['error']       = self::download_error( $result, $label ) . ( 'fallback' === $out['source'] ? ' Using the last good copy.' : '' );

		return $out;
	}

	/**
	 * @return array<string,int>
	 */
	private static function feed_meta() {
		$meta = get_option( self::FEED_META, array() );

		return is_array( $meta ) ? $meta : array();
	}

	/**
	 * The current and previous good copies still inside KEEP_GOOD_FOR, newest first.
	 *
	 * @param string $file        Current copy.
	 * @param string $fetched_key Meta field.
	 * @return array<int,string>
	 */
	private static function good_copies( $file, $fetched_key ) {
		$meta = self::feed_meta();
		$now  = time();
		$out  = array();
		foreach ( array( $file => $fetched_key, $file . '.prev' => $fetched_key . '_prev' ) as $path => $key ) {
			if ( is_file( $path ) && ! empty( $meta[ $key ] ) && $now - (int) $meta[ $key ] < self::KEEP_GOOD_FOR ) {
				$out[] = $path;
			}
		}

		return $out;
	}

	/**
	 * When the copy at $path was downloaded (0 if unknown).
	 *
	 * @param string $path Copy.
	 * @return int
	 */
	private static function copy_time( $path ) {
		$prev  = '.prev' === substr( (string) $path, -5 );
		$field = ( false !== strpos( basename( (string) $path ), 'production' ) ? 'production_fetched' : 'fetched' ) . ( $prev ? '_prev' : '' );
		$meta  = self::feed_meta();

		return isset( $meta[ $field ] ) ? (int) $meta[ $field ] : 0;
	}

	/**
	 * How fresh the stored findings are, for reports and My Account, so an
	 * empty list is never read as "secure" when no check has completed.
	 *
	 * checked_at: last run that read the scanner feed to the end (0 = never).
	 * scanner_copy_at / production_copy_at: when those feed copies were
	 * downloaded. A finding's own scored_at says when its score was read.
	 *
	 * current is false for fallback, failed, or a copy older than 24 hours,
	 * so a report does not treat stale data as a clean check.
	 *
	 * @return array{checked_at:int,scanner_copy_at:int,production_copy_at:int,scanner_source:string,production_source:string,current:bool}
	 */
	public static function last_check() {
		$s = get_option( self::STATUS, array() );
		$s = is_array( $s ) ? $s : array();
		$g = static function ( $k ) use ( $s ) {
			return isset( $s[ $k ] ) ? (int) $s[ $k ] : 0;
		};
		$scanner    = isset( $s['scanner_source'] ) ? (string) $s['scanner_source'] : '';
		$production = isset( $s['production_source'] ) ? (string) $s['production_source'] : '';
		$now        = time();

		return array(
			'checked_at'         => $g( 'checked_at' ),
			'scanner_copy_at'    => $g( 'scanner_copy_at' ),
			'production_copy_at' => $g( 'production_copy_at' ),
			'scanner_source'     => $scanner,
			'production_source'  => $production,
			'current'            => self::is_current( $scanner, $g( 'scanner_copy_at' ), $now ) && self::is_current( $production, $g( 'production_copy_at' ), $now ),
		);
	}

	/**
	 * A cached copy failed to read: delete it so it is never used again.
	 *
	 * @param string $path Copy.
	 * @return void
	 */
	private static function forget_copy( $path ) {
		$prev  = '.prev' === substr( $path, -5 );
		$field = ( false !== strpos( basename( $path ), 'production' ) ? 'production_fetched' : 'fetched' ) . ( $prev ? '_prev' : '' );
		$meta  = self::feed_meta();
		unset( $meta[ $field ] );
		update_option( self::FEED_META, $meta, false );
		self::unlink_quiet( $path );
	}

	/**
	 * One check at a time. The lock is per process and drops if PHP exits.
	 *
	 * @return bool
	 */
	private static function acquire_lock() {
		if ( self::$lock_depth > 0 ) {
			++self::$lock_depth;
			return true;
		}
		$override = apply_filters( 'rw_maint_vuln_lock', null );
		if ( false === $override ) {
			return false;
		}
		if ( true !== $override ) {
			$dir = self::private_dir();
			if ( is_wp_error( $dir ) ) {
				return false;
			}
			$fh = fopen( $dir . '/rw-maint-vulnerabilities.lock', 'c' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- lock file.
			if ( ! $fh ) {
				return false;
			}
			if ( ! flock( $fh, LOCK_EX | LOCK_NB ) ) {
				fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				return false;
			}
			self::$lock_fh = $fh;
		}
		self::$lock_depth = 1;

		return true;
	}

	/**
	 * @return void
	 */
	private static function release_lock() {
		if ( self::$lock_depth > 1 ) {
			--self::$lock_depth;
			return;
		}
		self::$lock_depth = 0;
		if ( is_resource( self::$lock_fh ) ) {
			flock( self::$lock_fh, LOCK_UN );
			fclose( self::$lock_fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		self::$lock_fh = null;
	}

	/**
	 * @return string|WP_Error Directory path.
	 */
	private static function private_dir() {
		$dir = apply_filters( 'rw_maint_vuln_dir', trailingslashit( WP_CONTENT_DIR ) . 'rw-maint-private' );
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
	 * Try a download up to MAX_ATTEMPTS times. Rate limits (429), server
	 * errors (5xx), transport failures and a 206 are retried, after
	 * Retry-After when the server sends one, otherwise 30 s then 60 s. A
	 * 200 is not retried here, even when the body is short or will not
	 * parse: Wordfence has already counted that request, and an immediate
	 * second one is answered with 429. The caller schedules a later run
	 * instead. A 429 with no Retry-After is not retried. A wait longer than
	 * MAX_RETRY_WAIT, or past MAX_TOTAL_WAIT in all, is not slept: the
	 * attempt stops and the caller falls back to a good copy.
	 *
	 * @param string $url  URL.
	 * @param string $tmp  Temp file.
	 * @param string $etag If-None-Match, or '' .
	 * @return array{ok:bool,code:int,reason:string,retry_after:int|null,attempts:int}
	 */
	private static function download_with_retries( $url, $tmp, $etag = '' ) {
		$waited = 0;
		$result = array();
		$tries  = array();
		for ( $attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++ ) {
			$result             = self::download_once( $url, $tmp, $etag );
			$tries[]            = '' !== $result['reason'] ? $result['reason'] : 'HTTP ' . (int) $result['code'];
			$result['attempts'] = $attempt;
			$result['tries']    = $tries;
			if ( $result['ok'] ) {
				return $result;
			}
			$code      = (int) $result['code'];
			$retryable = 0 === $code || 429 === $code || $code >= 500 || 206 === $code;
			if ( ! $retryable || self::MAX_ATTEMPTS === $attempt ) {
				return $result;
			}
			if ( 429 === $code && null === $result['retry_after'] ) {
				return $result; // No hint how long: retrying now only extends the limit.
			}
			$wait = null !== $result['retry_after'] ? (int) $result['retry_after'] : 30 * ( 2 ** ( $attempt - 1 ) );
			if ( $wait > self::MAX_RETRY_WAIT || $waited + $wait > self::MAX_TOTAL_WAIT ) {
				return $result;
			}
			call_user_func( apply_filters( 'rw_maint_vuln_sleep', 'sleep' ), $wait );
			$waited += $wait;
		}

		return $result;
	}

	/**
	 * One download (no Range, no resume) to $tmp, then checks: HTTP 200,
	 * the wire byte count against Content-Length, Content-MD5 or a sha-256
	 * Content-Digest/Digest when sent, inflate when the body is still
	 * compressed, the size cap on the JSON, and json_file_error(). The API
	 * key is sent only as a Bearer header. $tmp is deleted on failure.
	 *
	 * @param string $url  URL.
	 * @param string $tmp  Temp file.
	 * @param string $etag If-None-Match, or ''.
	 * @return array{ok:bool,code:int,reason:string,retry_after:int|null,attempts:int}
	 */
	private static function download_once( $url, $tmp, $etag = '' ) {
		self::unlink_quiet( $tmp );
		$out       = array(
			'ok'           => false,
			'code'         => 0,
			'reason'       => '',
			'retry_after'  => null,
			'attempts'     => 1,
			'not_modified' => false,
			'feed_state'   => '',
			'feed_date'    => '',
			'etag'         => '',
			'sha256'       => '',
		);
		$curl_hook = static function ( $handle ) {
			self::disable_curl_decode( $handle );
		};
		if ( 'central' === self::feed_mode() ) {
			$authorization = 'Bearer ' . self::read_token();
		} else {
			$authorization = 'Bearer ' . self::api_key();
		}
		$headers = array(
			'Authorization'   => $authorization,
			'Accept'          => 'application/json',
			'Accept-Encoding' => 'gzip, deflate',
		);
		if ( '' !== $etag ) {
			$headers['If-None-Match'] = $etag;
		}
		if ( function_exists( 'add_action' ) ) {
			add_action( 'http_api_curl', $curl_hook, 10, 1 );
		}
		try {
			$response = call_user_func(
				apply_filters( 'rw_maint_vuln_http', 'wp_remote_get' ),
				$url,
				array(
					'timeout'  => 600,
					'stream'   => true,
					'filename' => $tmp,
					'headers'  => $headers,
				)
			);
		} finally {
			if ( function_exists( 'remove_action' ) ) {
				remove_action( 'http_api_curl', $curl_hook, 10 );
			}
		}
		if ( is_wp_error( $response ) ) {
			self::unlink_quiet( $tmp );
			$out['reason'] = 'the connection failed';
			return $out;
		}
		$out['code']        = (int) wp_remote_retrieve_response_code( $response );
		$out['retry_after'] = self::retry_after( self::header_value( $response, 'retry-after' ) );
		$out['feed_state']  = self::normalize_state( self::header_value( $response, 'x-rw-feed-state' ) );
		$out['feed_date']   = trim( self::header_value( $response, 'x-rw-feed-date' ) );
		$out['etag']        = trim( self::header_value( $response, 'etag' ) );
		$out['sha256']      = strtolower( trim( self::header_value( $response, 'x-rw-feed-sha256' ) ) );
		if ( 304 === $out['code'] ) {
			self::unlink_quiet( $tmp );
			$out['ok']           = true;
			$out['not_modified'] = true;
			return $out;
		}
		if ( 200 !== $out['code'] ) {
			self::unlink_quiet( $tmp );
			$out['reason'] = 'HTTP ' . $out['code'];
			return $out;
		}
		clearstatcache( true, $tmp );
		$size    = is_file( $tmp ) ? (int) filesize( $tmp ) : 0;
		$want    = self::header_value( $response, 'content-length' );
		$enc     = self::content_encoding( $response );
		$on_wire = ! self::decoded_by_transport( $enc, $tmp );
		if ( $size > self::MAX_FEED_BYTES ) {
			$out['reason'] = 'the file is larger than ' . self::MAX_FEED_BYTES . ' bytes';
		} elseif ( $on_wire && ctype_digit( $want ) && (int) $want !== $size ) {
			$out['reason'] = 'got ' . $size . ' of ' . (int) $want . ' bytes';
		} elseif ( $on_wire ) {
			$out['reason'] = self::digest_error( $response, $tmp );
		}
		if ( '' === $out['reason'] ) {
			$out['reason'] = self::inflate_encoded( $tmp, $enc );
		}
		if ( '' === $out['reason'] ) {
			$out['reason'] = self::feed_sha_error( $response, $tmp );
		}
		if ( '' === $out['reason'] ) {
			clearstatcache( true, $tmp );
			$plain = is_file( $tmp ) ? (int) filesize( $tmp ) : 0;
			if ( $plain > self::MAX_FEED_BYTES ) {
				$out['reason'] = 'the file is larger than ' . self::MAX_FEED_BYTES . ' bytes';
			} else {
				$bad           = self::json_file_error( $tmp );
				$out['reason'] = '' === $bad ? '' : 'not valid JSON (' . $bad . ')';
			}
		}
		if ( '' !== $out['reason'] ) {
			self::unlink_quiet( $tmp );
			self::unlink_quiet( $tmp . '.plain' );
			return $out;
		}
		$out['ok'] = true;

		return $out;
	}

	/**
	 * Requests sets CURLOPT_ENCODING to '' in the cURL constructor, before
	 * http_api_curl (curl.before_send). That inflates the body before it is
	 * written, so Content-Length (the wire size) no longer matches the file,
	 * and a truncated gzip makes Requests request the URL again at once.
	 * Clear it so the file is the bytes Wordfence sent. inflate_encoded()
	 * turns those into JSON after the length and digest checks.
	 *
	 * @param mixed $handle cURL handle from http_api_curl.
	 * @return void
	 */
	private static function disable_curl_decode( $handle ) {
		if ( ! function_exists( 'curl_setopt' ) || ( ! is_resource( $handle ) && ! is_object( $handle ) ) ) {
			return;
		}
		curl_setopt( $handle, CURLOPT_ENCODING, null );
	}

	/**
	 * Content-Encoding the body is still in, or '' for identity / none.
	 * The last coding is the one applied last (RFC 9110).
	 *
	 * @param mixed $response HTTP response.
	 * @return string gzip, deflate, another token, or ''.
	 */
	private static function content_encoding( $response ) {
		$value = strtolower( trim( self::header_value( $response, 'content-encoding' ) ) );
		if ( '' === $value ) {
			return '';
		}
		$parts = array_map( 'trim', explode( ',', $value ) );
		$last  = (string) end( $parts );
		if ( 'identity' === $last ) {
			return '';
		}
		if ( 'x-gzip' === $last ) {
			return 'gzip';
		}

		return $last;
	}

	/**
	 * True when cURL already inflated the body. Content-Encoding is still
	 * the wire coding (cURL does not remove it) but the file is JSON, so
	 * Content-Length and the digest describe bytes we no longer have.
	 *
	 * @param string $enc  content_encoding().
	 * @param string $path Saved body.
	 * @return bool
	 */
	private static function decoded_by_transport( $enc, $path ) {
		return self::encoding_is_compressed( $enc ) && ! self::body_still_encoded( $path, $enc );
	}

	/**
	 * @param string $enc content_encoding().
	 * @return bool
	 */
	private static function encoding_is_compressed( $enc ) {
		return 'gzip' === $enc || 'deflate' === $enc;
	}

	/**
	 * The saved body is still compressed: gzip magic, or a deflate body
	 * that is not already JSON.
	 *
	 * @param string $path File.
	 * @param string $enc  content_encoding().
	 * @return bool
	 */
	private static function body_still_encoded( $path, $enc ) {
		$prefix = self::file_prefix( $path, 3 );
		if ( strlen( $prefix ) >= 2 && "\x1f\x8b" === substr( $prefix, 0, 2 ) ) {
			return true;
		}
		if ( 'deflate' !== $enc || '' === $prefix ) {
			return false;
		}
		$first = $prefix[0];

		return '{' !== $first && '[' !== $first && "\xEF" !== $first && ' ' !== $first && "\n" !== $first && "\r" !== $first && "\t" !== $first;
	}

	/**
	 * @param string $path   File.
	 * @param int    $length Bytes.
	 * @return string
	 */
	private static function file_prefix( $path, $length ) {
		$fh = is_string( $path ) && is_file( $path ) ? fopen( $path, 'rb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- two or three bytes of a local download.
		if ( ! $fh ) {
			return '';
		}
		$prefix = (string) fread( $fh, $length ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return $prefix;
	}

	/**
	 * Replace a gzip or deflate body with the JSON it contains. A body cURL
	 * already inflated is left as it is. Inflate stops at MAX_FEED_BYTES
	 * and requires the compressed stream to finish (gzip CRC included).
	 *
	 * @param string $path Temp file.
	 * @param string $enc  content_encoding().
	 * @return string '' when the file is plain JSON bytes, or what went wrong.
	 */
	private static function inflate_encoded( $path, $enc ) {
		if ( ! self::body_still_encoded( $path, $enc ) ) {
			return '';
		}
		if ( ! function_exists( 'inflate_init' ) || ! function_exists( 'inflate_add' ) || ! function_exists( 'inflate_get_status' ) || ! defined( 'ZLIB_ENCODING_GZIP' ) || ! defined( 'ZLIB_ENCODING_DEFLATE' ) || ! defined( 'ZLIB_ENCODING_RAW' ) || ! defined( 'ZLIB_NO_FLUSH' ) || ! defined( 'ZLIB_FINISH' ) || ! defined( 'ZLIB_STREAM_END' ) ) {
			return 'the compressed download could not be read';
		}
		$reason = 'the compressed download is incomplete';
		foreach ( self::inflate_modes( $path, $enc ) as $mode ) {
			$dest = $path . '.plain';
			self::unlink_quiet( $dest );
			$reason = self::inflate_to( $path, $dest, $mode );
			if ( '' === $reason && is_file( $dest ) ) {
				if ( ! rename( $dest, $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- replace the wire body with JSON once inflate finished.
					self::unlink_quiet( $dest );
					return 'the compressed download could not be read';
				}
				return '';
			}
			self::unlink_quiet( $dest );
		}

		return $reason;
	}

	/**
	 * @param string $path File.
	 * @param string $enc  content_encoding().
	 * @return array<int,int>
	 */
	private static function inflate_modes( $path, $enc ) {
		$prefix = self::file_prefix( $path, 2 );
		$gzip   = strlen( $prefix ) >= 2 && "\x1f\x8b" === $prefix;
		$modes  = array();
		if ( $gzip || 'gzip' === $enc ) {
			$modes[] = ZLIB_ENCODING_GZIP;
		}
		if ( 'deflate' === $enc ) {
			$modes[] = ZLIB_ENCODING_DEFLATE;
			$modes[] = ZLIB_ENCODING_RAW;
		}

		return $modes;
	}

	/**
	 * @param string $src      Compressed file.
	 * @param string $dest     Plain output.
	 * @param int    $encoding inflate_init encoding.
	 * @return string '' on a finished stream within the size cap.
	 */
	private static function inflate_to( $src, $dest, $encoding ) {
		$in  = fopen( $src, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming a compressed download.
		$out = fopen( $dest, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $in || ! $out ) {
			if ( $in ) {
				fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
			if ( $out ) {
				fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
			return 'the compressed download could not be read';
		}
		$ctx = inflate_init( $encoding );
		if ( false === $ctx ) {
			fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return 'the compressed download could not be read';
		}
		$total   = 0;
		$pending = null;
		$reason  = '';
		while ( '' === $reason && ! feof( $in ) ) {
			$chunk = fread( $in, 1048576 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			if ( false === $chunk ) {
				$reason = 'the compressed download could not be read';
				break;
			}
			if ( '' === $chunk ) {
				break;
			}
			if ( null !== $pending ) {
				$reason = self::write_inflated( $out, $ctx, $pending, ZLIB_NO_FLUSH, $total );
			}
			$pending = $chunk;
		}
		if ( '' === $reason ) {
			if ( null === $pending ) {
				$reason = 'the compressed download is incomplete';
			} else {
				$reason = self::write_inflated( $out, $ctx, $pending, ZLIB_FINISH, $total );
				if ( '' === $reason && ZLIB_STREAM_END !== inflate_get_status( $ctx ) ) {
					$reason = 'the compressed download is incomplete';
				}
			}
		}
		fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return $reason;
	}

	/**
	 * @param resource $out   Plain output.
	 * @param resource $ctx   inflate_init() context (InflateContext on PHP 8; analysed as PHP 7.4).
	 * @param string   $chunk Compressed input.
	 * @param int      $flush ZLIB_NO_FLUSH or ZLIB_FINISH.
	 * @param int      $total Plain bytes written so far.
	 * @return string
	 */
	private static function write_inflated( $out, $ctx, $chunk, $flush, &$total ) {
		set_error_handler(
			static function () {
				return true;
			}
		);
		try {
			$decoded = inflate_add( $ctx, $chunk, $flush );
		} finally {
			restore_error_handler();
		}
		if ( false === $decoded ) {
			return 'the compressed download is incomplete';
		}
		$total += strlen( $decoded );
		if ( $total > self::MAX_FEED_BYTES ) {
			return 'the file is larger than ' . self::MAX_FEED_BYTES . ' bytes';
		}
		if ( '' !== $decoded && false === fwrite( $out, $decoded ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			return 'the compressed download could not be read';
		}

		return '';
	}

	/**
	 * The reader's sha256 is of the JSON file, checked after inflate.
	 * A Wordfence response does not send this header.
	 *
	 * @param mixed  $response HTTP response.
	 * @param string $file     Plain JSON.
	 * @return string
	 */
	private static function feed_sha_error( $response, $file ) {
		$hex = strtolower( trim( self::header_value( $response, 'x-rw-feed-sha256' ) ) );
		if ( '' === $hex ) {
			$etag = self::header_value( $response, 'etag' );
			if ( 1 === preg_match( '/sha256-([a-f0-9]{64})/i', $etag, $m ) ) {
				$hex = strtolower( $m[1] );
			}
		}
		if ( '' === $hex ) {
			return '';
		}
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/', $hex ) ) {
			return 'the feed sha256 header is not valid';
		}
		$actual = self::file_sha256( $file );
		if ( 64 !== strlen( $actual ) || ! hash_equals( $hex, $actual ) ) {
			return 'the feed sha256 does not match';
		}

		return '';
	}

	/**
	 * Compare the wire body with Content-MD5 or a sha-256 Content-Digest/Digest,
	 * when the server sends one. Call this before inflate: the headers cover
	 * the bytes as transferred, Content-Encoding included.
	 *
	 * @param mixed  $response HTTP response.
	 * @param string $file     Saved wire body.
	 * @return string '' when it matches or no digest was sent.
	 */
	private static function digest_error( $response, $file ) {
		$md5 = trim( self::header_value( $response, 'content-md5' ) );
		if ( '' !== $md5 && base64_encode( (string) hash_file( 'md5', $file, true ) ) !== $md5 ) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Content-MD5 is base64.
			return 'the Content-MD5 does not match';
		}
		foreach ( array( 'content-digest', 'digest' ) as $name ) {
			$value = self::header_value( $response, $name );
			if ( 1 === preg_match( '/sha-256=:?([A-Za-z0-9+\/=]+):?/i', $value, $m ) && base64_encode( (string) hash_file( 'sha256', $file, true ) ) !== $m[1] ) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- digests are base64.
				return 'the sha-256 digest does not match';
			}
		}

		return '';
	}

	/**
	 * Seconds to wait from a Retry-After value (seconds or an HTTP date).
	 *
	 * @param string $value Header.
	 * @return int|null
	 */
	public static function retry_after( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return null;
		}
		if ( ctype_digit( $value ) ) {
			return (int) $value;
		}
		$at = strtotime( $value );

		return false === $at ? null : max( 0, $at - time() );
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
	 * @param string $path File.
	 * @return void
	 */
	private static function unlink_quiet( $path ) {
		if ( is_string( $path ) && '' !== $path && file_exists( $path ) ) {
			@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
		}
	}

	/**
	 * @param array{code:int,reason:string,retry_after:int|null,attempts:int} $result Last attempt.
	 * @param string                                                          $label  scanner feed or production feed.
	 * @return string
	 */
	private static function download_error( array $result, $label ) {
		$code  = (int) $result['code'];
		$tries = (int) $result['attempts'];
		$each  = isset( $result['tries'] ) && is_array( $result['tries'] ) && $tries > 1 ? ' (' . implode( '; ', array_map( 'strval', $result['tries'] ) ) . ')' : '';
		$after = ' after ' . $tries . ' ' . ( 1 === $tries ? 'try' : 'tries' ) . $each;
		if ( 401 === $code || 403 === $code ) {
			if ( 'central' === self::feed_mode() ) {
				return 'The central feed refused the read token (' . $label . ').';
			}
			return 'Wordfence refused the API key (' . $label . ').';
		}
		if ( 409 === $code ) {
			return 'The central ' . $label . ' has no usable copy (HTTP 409).';
		}
		$who = 'central' === self::feed_mode() ? 'The central feed' : 'Wordfence';
		if ( 429 === $code ) {
			return $who . ' rate-limited the ' . $label . ' (HTTP 429' . ( null !== $result['retry_after'] ? ', retry after ' . (int) $result['retry_after'] . ' s' : '' ) . ')' . $after . '.';
		}
		if ( 200 === $code ) {
			return 'The ' . ( 'central' === self::feed_mode() ? 'central' : 'Wordfence' ) . ' ' . $label . ' download was rejected' . ( '' === $each ? ': ' . $result['reason'] : '' ) . $after . '.';
		}

		return 'The ' . ( 'central' === self::feed_mode() ? 'central' : 'Wordfence' ) . ' ' . $label . ' could not be downloaded (' . $result['reason'] . ')' . $after . '.';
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
	 * wp rw-maint vulnerabilities run|refresh|status|site <portal_site_id>
	 *
	 * @param array<int,string>    $args  Positional.
	 * @param array<string,string> $assoc Named.
	 * @return void
	 */
	public static function cli( $args, $assoc ) {
		unset( $assoc );
		$cmd = isset( $args[0] ) ? $args[0] : 'status';
		if ( 'refresh' === $cmd ) {
			$refreshed = self::refresh_feeds();
			if ( ! empty( $refreshed['skipped'] ) ) {
				WP_CLI::log( (string) $refreshed['error'] );
				return;
			}
			foreach ( array( 'scanner', 'production' ) as $kind ) {
				$row = isset( $refreshed[ $kind ] ) && is_array( $refreshed[ $kind ] ) ? $refreshed[ $kind ] : array();
				WP_CLI::log( $kind . ': ' . ( isset( $row['source'] ) ? (string) $row['source'] : 'failed' ) . ( ! empty( $row['error'] ) ? ' – ' . (string) $row['error'] : '' ) );
			}
			return;
		}
		if ( 'run' === $cmd || 'status' === $cmd ) {
			$s = 'run' === $cmd ? self::run() : get_option( self::STATUS, array() );
			if ( ! is_array( $s ) || array() === $s ) {
				WP_CLI::log( 'Not run yet.' );
				return;
			}
			$intel  = isset( $s['intel_records'] ) ? (int) $s['intel_records'] : 0;
			$mb     = isset( $s['production_bytes'] ) ? (int) round( (int) $s['production_bytes'] / 1048576 ) : 0;
			$scored = isset( $s['scored'] ) ? (int) $s['scored'] : 0;
			WP_CLI::log( sprintf( '%s: %d sites, %d components, %d scanner records, %d production records (%d MB), %d findings, %d scored, %d need review (%d new, %d resolved)%s', gmdate( 'Y-m-d H:i', (int) $s['at'] ), $s['sites'], $s['components'], $s['records'], $intel, $mb, $s['findings'], $scored, isset( $s['needs_review'] ) ? (int) $s['needs_review'] : 0, $s['new'], $s['resolved'], '' !== $s['error'] ? ' – ' . $s['error'] : '' ) );
			if ( isset( $s['inventory'] ) && is_array( $s['inventory'] ) ) {
				$inv = wp_parse_args( $s['inventory'], array( 'complete' => 0, 'incomplete' => 0, 'stale' => 0, 'missing' => 0 ) );
				WP_CLI::log( sprintf( 'Inventory: %d complete, %d incomplete, %d stale, %d missing. %d must-use plugins not assessed (no version or not a plugin slug). %d findings kept without fresh, complete evidence.', $inv['complete'], $inv['incomplete'], $inv['stale'], $inv['missing'], isset( $s['unassessed'] ) ? (int) $s['unassessed'] : 0, isset( $s['preserved'] ) ? (int) $s['preserved'] : 0 ) );
			}
			$lc = self::last_check();
			WP_CLI::log( ! empty( $s['checked_at'] ) ? 'Last complete check: ' . gmdate( 'Y-m-d H:i', (int) $s['checked_at'] ) . ' UTC.' : 'No complete check yet.' );
			if ( empty( $lc['current'] ) ) {
				WP_CLI::log( 'Not an up-to-date security check. An empty list does not mean the site is clean.' );
			}
			return;
		}
		if ( 'site' === $cmd ) {
			foreach ( self::for_site( isset( $args[1] ) ? absint( $args[1] ) : 0 ) as $f ) {
				$score  = isset( $f['score'] ) && is_numeric( $f['score'] ) ? (string) $f['score'] : '?';
				$rating = isset( $f['rating'] ) && is_string( $f['rating'] ) && '' !== $f['rating'] ? ' ' . $f['rating'] : '';
				$cve    = isset( $f['cve'] ) && is_string( $f['cve'] ) && '' !== $f['cve'] ? ', ' . $f['cve'] : '';
				$fix    = isset( $f['fixed_in'] ) && '' !== $f['fixed_in'] ? ', fixed in ' . $f['fixed_in'] : ', no fix yet';
				$when   = ! empty( $f['scored_at'] ) ? ', score read ' . gmdate( 'Y-m-d', (int) $f['scored_at'] ) : '';
				$score  = 'needs_review' === self::classify( $f ) ? 'not scored, needs review' : $score;
				$kept   = ! empty( $f['preserved_since'] ) ? ' [kept since ' . gmdate( 'Y-m-d H:i', (int) $f['preserved_since'] ) . ': ' . ( isset( $f['preserve_reason'] ) ? (string) $f['preserve_reason'] : 'no fresh evidence' ) . ']' : '';
				WP_CLI::log( sprintf( '%s %s %s: %s (CVSS %s%s%s%s%s)%s', $f['type'], $f['slug'], $f['version'], $f['title'], $score, $rating, $cve, $fix, $when, $kept ) );
			}
			$inv_state = self::site_inventory( isset( $args[1] ) ? absint( $args[1] ) : 0 );
			if ( '' !== $inv_state && 'complete' !== $inv_state ) {
				WP_CLI::log( 'Inventory from MainWP is ' . $inv_state . ': findings are kept, not resolved, until a fresh, complete sync.' );
			}
			$lc = self::last_check();
			WP_CLI::log( $lc['checked_at'] ? 'Last complete check: ' . gmdate( 'Y-m-d H:i', $lc['checked_at'] ) . ' UTC (scanner feed of ' . ( $lc['scanner_copy_at'] ? gmdate( 'Y-m-d H:i', $lc['scanner_copy_at'] ) : 'unknown' ) . ', production feed of ' . ( $lc['production_copy_at'] ? gmdate( 'Y-m-d H:i', $lc['production_copy_at'] ) : 'none yet' ) . ').' : 'No complete check yet: an empty list does not mean the site is clean.' );
			if ( $lc['checked_at'] && empty( $lc['current'] ) ) {
				WP_CLI::log( 'Not an up-to-date security check (scanner ' . ( '' !== $lc['scanner_source'] ? $lc['scanner_source'] : 'missing' ) . ', production ' . ( '' !== $lc['production_source'] ? $lc['production_source'] : 'missing' ) . '). An empty list does not mean the site is clean.' );
			}
			WP_CLI::log( self::ATTRIBUTION );
			return;
		}
		WP_CLI::error( 'Use: run | refresh | status | site <portal_site_id>' );
	}
}
