<?php
/**
 * Maintenance windows (P3-04): per-site periods in which downtime alerts
 * are held, because we are working on the site.
 *
 * - Manual: `wp rw-maint window open <portal_site_id> <minutes> [--reason=…]`.
 * - Automatic: every update the bridge runs gets a window. It opens before
 *   the update starts (UPDATE_MAX long, in case the update never returns)
 *   and is cut to UPDATE_GRACE after the update returns, so the site has
 *   time to come back.
 *
 * Held, not dropped: checks still run and are recorded. A site that is
 * still confirmed down when its window ends raises the usual incident then
 * (RW_Maint_Uptime_Checks). A site that recovers inside the window raises
 * nothing.
 *
 * Stored in one small option: portal site id => list of windows.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Maint_Windows {

	const OPTION       = 'rw_maint_windows';
	const UPDATE_MAX   = 3600; // An update that never returns still ends its window after an hour.
	const UPDATE_GRACE = 600;  // After an update returns: 10 more minutes to come back up.
	const MAX_MINUTES  = 1440; // A manual window is at most a day.
	const MAX_PER_SITE = 10;

	/**
	 * @return void
	 */
	public static function register() {
		add_action( 'rw_maint_site_run_updates_requested', array( __CLASS__, 'before_update' ), 5, 2 );
		add_action( 'rw_maint_site_run_updates_requested', array( __CLASS__, 'after_update' ), 20, 2 );
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
			WP_CLI::add_command( 'rw-maint window', array( __CLASS__, 'cli' ) );
		}
	}

	/**
	 * Open a window.
	 *
	 * @param int    $site    Portal site id.
	 * @param int    $seconds Length.
	 * @param string $reason  Short reason (shown in observations and incidents).
	 * @param string $source  manual or update.
	 * @param int    $now     Time.
	 * @return array{id:string,site:int,start:int,end:int,reason:string,source:string}|null Null for a bad site or length.
	 */
	public static function open( $site, $seconds, $reason, $source = 'manual', $now = 0 ) {
		$site    = (int) $site;
		$seconds = (int) $seconds;
		$now     = $now > 0 ? (int) $now : time();
		if ( $site <= 0 || $seconds <= 0 || $seconds > self::MAX_MINUTES * 60 ) {
			return null;
		}
		$window = array(
			'id'     => substr( md5( $site . '|' . $now . '|' . $source . '|' . wp_rand() ), 0, 12 ),
			'site'   => $site,
			'start'  => $now,
			'end'    => $now + $seconds,
			'reason' => substr( sanitize_text_field( (string) $reason ), 0, 120 ),
			'source' => 'update' === $source ? 'update' : 'manual',
		);
		$all            = self::all( $now );
		$list           = isset( $all[ $site ] ) ? $all[ $site ] : array();
		$list[]         = $window;
		$all[ $site ]   = array_slice( $list, -self::MAX_PER_SITE );
		update_option( self::OPTION, $all, false );
		self::audit( 'maintenance_window_opened', $window );

		return $window;
	}

	/**
	 * End a site's windows now (all of them, or one by id), or move their end.
	 *
	 * @param int    $site Portal site id.
	 * @param string $id   Window id, or '' for all of the site's windows.
	 * @param int    $end  New end; 0 = now.
	 * @param string $only Only windows from this source ('' = any).
	 * @return int Windows changed.
	 */
	public static function close( $site, $id = '', $end = 0, $only = '' ) {
		$site    = (int) $site;
		$now     = time();
		$end     = $end > 0 ? (int) $end : $now;
		$all     = self::all( $now );
		$changed = 0;
		if ( ! isset( $all[ $site ] ) ) {
			return 0;
		}
		foreach ( $all[ $site ] as $i => $w ) {
			if ( ( '' === $id || $w['id'] === $id ) && ( '' === $only || $w['source'] === $only ) && $w['end'] > $end ) {
				$all[ $site ][ $i ]['end'] = max( (int) $w['start'], $end );
				++$changed;
				self::audit( 'maintenance_window_closed', $all[ $site ][ $i ] );
			}
		}
		update_option( self::OPTION, self::prune( $all, $now ), false );

		return $changed;
	}

	/**
	 * The window covering this site now, if any (the one ending last).
	 *
	 * @param int $site Portal site id.
	 * @param int $now  Time.
	 * @return array{id:string,site:int,start:int,end:int,reason:string,source:string}|null
	 */
	public static function active( $site, $now = 0 ) {
		$now  = $now > 0 ? (int) $now : time();
		$all  = self::all( $now );
		$best = null;
		foreach ( isset( $all[ (int) $site ] ) ? $all[ (int) $site ] : array() as $w ) {
			if ( $w['start'] <= $now && $now < $w['end'] && ( null === $best || $w['end'] > $best['end'] ) ) {
				$best = $w;
			}
		}

		return $best;
	}

	/**
	 * All windows not yet ended, by site.
	 *
	 * @param int $now Time.
	 * @return array<int,array<int,array{id:string,site:int,start:int,end:int,reason:string,source:string}>>
	 */
	public static function all( $now = 0 ) {
		$raw = get_option( self::OPTION, array() );

		return self::prune( is_array( $raw ) ? $raw : array(), $now > 0 ? (int) $now : time() );
	}

	/**
	 * Drop ended and malformed windows.
	 *
	 * @param array<mixed,mixed> $all Stored.
	 * @param int                $now Time.
	 * @return array<int,array<int,array{id:string,site:int,start:int,end:int,reason:string,source:string}>>
	 */
	private static function prune( array $all, $now ) {
		$out = array();
		foreach ( $all as $site => $list ) {
			if ( ! is_array( $list ) ) {
				continue;
			}
			foreach ( $list as $w ) {
				if ( is_array( $w ) && isset( $w['id'], $w['start'], $w['end'] ) && (int) $w['end'] > $now ) {
					$out[ (int) $site ][] = array(
						'id'     => (string) $w['id'],
						'site'   => (int) $site,
						'start'  => (int) $w['start'],
						'end'    => (int) $w['end'],
						'reason' => isset( $w['reason'] ) ? (string) $w['reason'] : '',
						'source' => isset( $w['source'] ) && 'update' === $w['source'] ? 'update' : 'manual',
					);
				}
			}
		}

		return $out;
	}

	/**
	 * Before a bridge-run update: open the window.
	 *
	 * @param int         $portal_site_id Portal site id.
	 * @param object|null $site           Bridge site row.
	 * @return void
	 */
	public static function before_update( $portal_site_id, $site = null ) {
		unset( $site );
		self::open( (int) $portal_site_id, self::UPDATE_MAX, 'Updates in progress', 'update' );
	}

	/**
	 * After the update returned: keep the window for UPDATE_GRACE more.
	 *
	 * @param int         $portal_site_id Portal site id.
	 * @param object|null $site           Bridge site row.
	 * @return void
	 */
	public static function after_update( $portal_site_id, $site = null ) {
		unset( $site );
		self::close( (int) $portal_site_id, '', time() + self::UPDATE_GRACE, 'update' );
	}

	/**
	 * @param string              $action Audit action.
	 * @param array<string,mixed> $w      Window.
	 * @return void
	 */
	private static function audit( $action, array $w ) {
		if ( class_exists( 'RW_Maint_Audit' ) ) {
			RW_Maint_Audit::log(
				$action,
				array(
					'portal_site_id' => (int) $w['site'],
					'window'         => (string) $w['id'],
					'source'         => (string) $w['source'],
					'ends_at'        => gmdate( 'c', (int) $w['end'] ),
				)
			);
		}
	}

	/**
	 * wp rw-maint window open <portal_site_id> <minutes> [--reason=<text>] | close <portal_site_id> | list
	 *
	 * @param array<int,string>    $args  Positional.
	 * @param array<string,string> $assoc Named.
	 * @return void
	 */
	public static function cli( $args, $assoc ) {
		$cmd = isset( $args[0] ) ? $args[0] : 'list';
		if ( 'open' === $cmd ) {
			$w = self::open( isset( $args[1] ) ? absint( $args[1] ) : 0, ( isset( $args[2] ) ? absint( $args[2] ) : 0 ) * 60, isset( $assoc['reason'] ) ? $assoc['reason'] : 'Planned maintenance' );
			if ( null === $w ) {
				WP_CLI::error( 'Give a portal site id and 1 to ' . self::MAX_MINUTES . ' minutes.' );
			}
			WP_CLI::success( sprintf( 'Window %s open for site %d until %s UTC. Downtime alerts are held until then.', $w['id'], $w['site'], gmdate( 'Y-m-d H:i', $w['end'] ) ) );
			return;
		}
		if ( 'close' === $cmd ) {
			$n = self::close( isset( $args[1] ) ? absint( $args[1] ) : 0 );
			WP_CLI::success( $n . ' window(s) ended. A site still down raises its incident at the next check.' );
			return;
		}
		if ( 'list' === $cmd ) {
			$any = false;
			foreach ( self::all() as $list ) {
				foreach ( $list as $w ) {
					$any = true;
					WP_CLI::log( sprintf( 'site %d  %s  %s to %s UTC  %s  %s', $w['site'], $w['id'], gmdate( 'Y-m-d H:i', $w['start'] ), gmdate( 'Y-m-d H:i', $w['end'] ), $w['source'], $w['reason'] ) );
				}
			}
			if ( ! $any ) {
				WP_CLI::log( 'No maintenance windows.' );
			}
			return;
		}
		WP_CLI::error( 'Use: open <portal_site_id> <minutes> [--reason=<text>] | close <portal_site_id> | list' );
	}
}
