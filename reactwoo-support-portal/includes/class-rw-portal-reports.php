<?php
/**
 * Monthly customer report (Connect P3-08, ADR-012, report.v1).
 *
 * Built on the portal from the hub's stored figures (RW_Maint_Report on
 * maint) plus what the portal knows: completed Flow tickets, next steps and
 * agency branding. Shown in My Account, as a print page that saves as PDF,
 * and announced by a short email with a link (no attachments).
 *
 * Rules:
 * - Every figure carries its source and the time it was measured.
 * - Missing data is shown as unknown or "not measured yet"; nothing is
 *   filled in and there is no made-up health score.
 * - Customer text never names MainWP.
 *
 * Built on days 1 to 5 of each month for the month before, in the portal's
 * time zone (filter rw_portal_report_timezone), a few sites per run. The
 * email is off until Pro Reports is retired for customers (option
 * rw_portal_reports_email = '1' turns it on).
 *
 * Storage: one non-autoloaded option per site and month, plus an index of
 * months per site and the customer each report was made for. A site can move
 * to another customer; its earlier reports never move with it.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Portal_Reports {

	const SCHEMA       = 'maint.report/v1';
	const HOOK         = 'rw_portal_reports_monthly';
	const EMAIL_OPTION = 'rw_portal_reports_email';
	const PER_RUN      = 10;
	const KEEP_MONTHS  = 13;
	const RECORDED     = 'rw_portal_report_customers_recorded';
	const DONE         = array( 'resolved', 'closed', 'released' );

	/**
	 * @return void
	 */
	public static function register() {
		add_action( 'init', array( __CLASS__, 'schedule' ) );
		add_action( self::HOOK, array( __CLASS__, 'run_monthly' ) );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_print' ), 5 );
	}

	/**
	 * @return void
	 */
	public static function schedule() {
		if ( function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 600, 'hourly', self::HOOK );
		}
	}

	/**
	 * @return string
	 */
	public static function timezone() {
		$tz = function_exists( 'wp_timezone_string' ) ? wp_timezone_string() : 'UTC';
		$tz = (string) apply_filters( 'rw_portal_report_timezone', $tz );

		return in_array( $tz, timezone_identifiers_list(), true ) ? $tz : 'UTC';
	}

	/**
	 * Start and end (exclusive) of a calendar month in a time zone. Pure.
	 *
	 * @param string $ym YYYY-MM.
	 * @param string $tz Time zone.
	 * @return array{0:int,1:int}|null
	 */
	public static function month_bounds( $ym, $tz ) {
		if ( 1 !== preg_match( '/^(\d{4})-(0[1-9]|1[0-2])$/', (string) $ym ) ) {
			return null;
		}
		$zone  = new DateTimeZone( $tz );
		$start = new DateTimeImmutable( $ym . '-01 00:00:00', $zone );

		return array( $start->getTimestamp(), $start->modify( '+1 month' )->getTimestamp() );
	}

	/**
	 * The month before the one containing $now, in $tz. Pure.
	 *
	 * @param int    $now Time.
	 * @param string $tz  Time zone.
	 * @return string YYYY-MM.
	 */
	public static function previous_month( $now, $tz ) {
		$local = ( new DateTimeImmutable( '@' . (int) $now ) )->setTimezone( new DateTimeZone( $tz ) );

		return $local->modify( 'first day of last month' )->format( 'Y-m' );
	}

	/**
	 * Cron: on days 1 to 5, build last month's reports, a few at a time.
	 *
	 * @return void
	 */
	public static function run_monthly() {
		self::record_existing();
		self::catch_up( time() );
	}

	/**
	 * @param int $now Time.
	 * @return array{built:int,failed:int}
	 */
	public static function catch_up( $now ) {
		$tz    = self::timezone();
		$out   = array( 'built' => 0, 'failed' => 0 );
		$local = ( new DateTimeImmutable( '@' . (int) $now ) )->setTimezone( new DateTimeZone( $tz ) );
		if ( (int) $local->format( 'j' ) > 5 || ! class_exists( 'RW_Sites' ) ) {
			return $out;
		}
		$ym = self::previous_month( $now, $tz );
		list( $sites ) = RW_Sites::query_sites( array( 'status' => 'connected' ), 500, 0 );
		foreach ( (array) $sites as $site ) {
			if ( $out['built'] + $out['failed'] >= self::PER_RUN ) {
				break;
			}
			if ( null !== self::get( (int) $site->id, $ym ) ) {
				continue;
			}
			$report = self::build( $site, $ym, $now );
			if ( is_wp_error( $report ) ) {
				++$out['failed'];
				continue;
			}
			self::save( $report, self::customer_of( $site ) );
			self::maybe_email( $site, $report );
			++$out['built'];
		}

		return $out;
	}

	/**
	 * Build report.v1 for a site and month.
	 *
	 * @param object $site Managed site.
	 * @param string $ym   YYYY-MM.
	 * @param int    $now  Time.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function build( $site, $ym, $now ) {
		$tz     = self::timezone();
		$bounds = self::month_bounds( $ym, $tz );
		if ( null === $bounds ) {
			return new WP_Error( 'rw_report_month', 'Unknown month.' );
		}
		$data = RW_Maint_Client::fetch_site_report( $site, $bounds[0], $bounds[1] );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		if ( ! is_array( $data ) || ! isset( $data['schema'] ) || 'maint.report-data/v1' !== $data['schema'] ) {
			return new WP_Error( 'rw_report_data', 'The maintenance hub did not send report figures.' );
		}
		$tickets = self::tickets( (int) $site->id, $bounds[0], $bounds[1], self::customer_of( $site ) );

		return self::compose( $site, $ym, $tz, $data, $tickets, $now );
	}

	/**
	 * Put the report together. Pure.
	 *
	 * @param object              $site    Managed site.
	 * @param string              $ym      YYYY-MM.
	 * @param string              $tz      Time zone.
	 * @param array<string,mixed> $data    maint.report-data/v1 from the hub.
	 * @param array<string,mixed> $tickets tickets().
	 * @param int                 $now     Time.
	 * @return array<string,mixed>
	 */
	public static function compose( $site, $ym, $tz, array $data, array $tickets, $now ) {
		$brand = class_exists( 'RW_Agency_Branding' ) ? RW_Agency_Branding::profile_for( isset( $site->user_id ) ? (int) $site->user_id : 0 ) : array();
		$month = ( new DateTimeImmutable( $ym . '-01', new DateTimeZone( $tz ) ) )->format( 'F Y' );

		$report = array(
			'schema'          => self::SCHEMA,
			'site'            => array(
				'id'   => (int) $site->id,
				'host' => (string) wp_parse_url( (string) $site->site_url, PHP_URL_HOST ),
				'path' => self::site_path( (string) $site->site_url ),
			),
			'period'          => array(
				'month'    => (string) $ym,
				'label'    => $month,
				'from'     => (string) $data['period']['from'],
				'to'       => (string) $data['period']['to'],
				'timezone' => $tz,
			),
			'generated_at'    => gmdate( 'Y-m-d\TH:i:s\Z', (int) $now ),
			'brand'           => array(
				'name'         => ! empty( $brand['name'] ) ? (string) $brand['name'] : 'ReactWoo',
				'support_name' => ! empty( $brand['support_name'] ) ? (string) $brand['support_name'] : ( ! empty( $brand['name'] ) ? (string) $brand['name'] : 'ReactWoo Support' ),
			),
			'history'         => $data['history'],
			'uptime'          => $data['uptime'],
			'backups'         => $data['backups'],
			'drill'           => $data['drill'],
			'vulnerabilities' => $data['vulnerabilities'],
			'updates'         => $data['updates'],
			'performance'     => $data['performance'],
			'tickets'         => $tickets,
		);
		$report['next_steps'] = self::next_steps( $report );

		return $report;
	}

	/**
	 * The site's path below its host ("/shop" for https://example.com/shop/),
	 * '' for a site at the root, so reports for two sites on one host differ.
	 *
	 * @param string $url Site URL.
	 * @return string
	 */
	public static function site_path( $url ) {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$path = '/' . trim( $path, '/' );

		return '/' === $path ? '' : substr( $path, 0, 200 );
	}

	/**
	 * Source labels in reports name the kind of data, not ReactWoo: agency
	 * reports must not attribute work to ReactWoo (Decision 5). Hubs on an
	 * older bridge still send "ReactWoo uptime checks", so the prefix is
	 * dropped here too. Third-party data attribution (Wordfence) is kept.
	 *
	 * @param string $source Source label.
	 * @return string
	 */
	public static function neutral_source( $source ) {
		$out = (string) preg_replace( '/\bReactWoo\s+/i', '', $source );

		return '' === trim( $out ) ? 'no source' : $out;
	}

	/**
	 * Flow tickets for the site completed in the period.
	 *
	 * @param int $site_id Managed site.
	 * @param int $from    Start.
	 * @param int $to      End.
	 * @param int $customer Customer the report is for. Tickets recorded for
	 *                      another customer are left out (0: no customer known).
	 * @return array<string,mixed>
	 */
	public static function tickets( $site_id, $from, $to, $customer = 0 ) {
		$out    = array(
			'state'       => 'unknown',
			'completed'   => null,
			'items'       => array(),
			'source'      => 'support tickets', // Neutral: agency reports carry no ReactWoo attribution (Decision 5).
			'measured_at' => gmdate( 'Y-m-d\TH:i:s\Z', (int) $to ),
		);
		$custom = apply_filters( 'rw_portal_report_tickets', null, (int) $site_id, (int) $from, (int) $to );
		if ( is_array( $custom ) ) {
			$rows = $custom;
		} elseif ( class_exists( 'RWF_CPT' ) && class_exists( 'WP_Query' ) ) {
			$q    = new WP_Query(
				array(
					'post_type'      => RWF_CPT::POST_TYPE,
					'post_status'    => 'any',
					'posts_per_page' => 200,
					'fields'         => 'ids',
					'no_found_rows'  => true,
					'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one site's items.
						array(
							'key'   => RWF_CPT::meta_key( 'managed_site_id' ),
							'value' => (string) (int) $site_id,
						),
					),
				)
			);
			$rows = array();
			foreach ( (array) $q->posts as $id ) {
				$rows[] = array(
					'title'      => (string) get_the_title( (int) $id ),
					'status'     => RWF_CPT::get_meta( (int) $id, 'status' ),
					'changed_at' => (int) RWF_CPT::get_meta( (int) $id, 'status_changed_at' ),
					'customer'   => (int) RWF_CPT::get_meta( (int) $id, 'customer_user_id' ),
				);
			}
		} else {
			return $out;
		}
		$items = array();
		foreach ( $rows as $r ) {
			$at = isset( $r['changed_at'] ) ? (int) $r['changed_at'] : 0;
			if ( ! empty( $r['customer'] ) && (int) $r['customer'] !== (int) $customer ) {
				continue; // A previous customer's ticket on this site.
			}
			if ( in_array( isset( $r['status'] ) ? $r['status'] : '', self::DONE, true ) && $at >= $from && $at < $to ) {
				$items[] = array(
					'title'        => substr( (string) $r['title'], 0, 160 ),
					'completed_at' => gmdate( 'Y-m-d\TH:i:s\Z', $at ),
				);
			}
		}
		$out['state']     = 'measured';
		$out['completed'] = count( $items );
		$out['items']     = array_slice( $items, 0, 20 );

		return $out;
	}

	/**
	 * Plain next steps from the figures. Pure.
	 *
	 * @param array<string,mixed> $r Report.
	 * @return array<int,string>
	 */
	public static function next_steps( array $r ) {
		$steps = array();
		$open  = isset( $r['vulnerabilities']['open_now'] ) ? $r['vulnerabilities']['open_now'] : null;
		if ( is_int( $open ) && $open > 0 ) {
			$steps[] = sprintf( 'Update the affected plugins or themes to close %d known %s.', $open, 1 === $open ? 'vulnerability' : 'vulnerabilities' );
		}
		if ( isset( $r['backups']['failed'] ) && (int) $r['backups']['failed'] > 0 ) {
			$steps[] = 'We are looking into the failed backups and will confirm when backups run cleanly again.';
		}
		if ( isset( $r['backups']['state'] ) && 'unknown' === $r['backups']['state'] ) {
			$steps[] = 'No backup was recorded this month. We will set up and confirm offsite backups.';
		}
		if ( isset( $r['drill']['state'] ) && 'fail' === $r['drill']['state'] ) {
			$steps[] = 'The last restore test did not pass. We will fix it and test again.';
		} elseif ( isset( $r['drill']['state'] ) && 'none' === $r['drill']['state'] ) {
			$steps[] = 'Run the first restore test of a recent backup.';
		}
		if ( isset( $r['uptime']['coverage_pct'] ) && (float) $r['uptime']['coverage_pct'] < 90.0 ) {
			$steps[] = sprintf( 'Monitoring covered %s%% of the month. We are working to close the gap.', self::num( (float) $r['uptime']['coverage_pct'], 1 ) );
		}
		if ( array() === $steps ) {
			$steps[] = 'Nothing needs your attention. We will keep monitoring and maintaining the website.';
		}

		return $steps;
	}

	/* --------------------------------------------------------------------
	 * Storage
	 * ------------------------------------------------------------------ */

	/**
	 * @param int    $site_id Site.
	 * @param string $ym      Month.
	 * @return string
	 */
	private static function key( $site_id, $ym ) {
		return 'rw_portal_report_' . (int) $site_id . '_' . preg_replace( '/[^0-9-]/', '', (string) $ym );
	}

	/**
	 * The customer a site's reports are for now: whoever holds its
	 * subscription, or the site record's owner when that cannot be read.
	 *
	 * @param object $site Managed site.
	 * @return int 0 when unknown.
	 */
	public static function customer_of( $site ) {
		$sub = ! empty( $site->subscription_id ) && function_exists( 'wcs_get_subscription' ) ? wcs_get_subscription( (int) $site->subscription_id ) : null;
		$id  = is_object( $sub ) && method_exists( $sub, 'get_user_id' ) ? (int) $sub->get_user_id() : 0;

		return $id > 0 ? $id : ( isset( $site->user_id ) ? (int) $site->user_id : 0 );
	}

	/**
	 * Recorded customer per month for a site.
	 *
	 * @param int $site_id Site.
	 * @return array<string,int>
	 */
	private static function customers( $site_id ) {
		$map = get_option( 'rw_portal_report_customers_' . (int) $site_id, array() );

		return is_array( $map ) ? array_map( 'intval', $map ) : array();
	}

	/**
	 * Once after an update: record the customer of reports built before that
	 * was stored, so a later change made any other way cannot move them.
	 *
	 * @return bool Whether every site has been covered.
	 */
	public static function record_existing() {
		if ( get_option( self::RECORDED ) ) {
			return true;
		}
		if ( ! class_exists( 'RW_Sites' ) ) {
			return false;
		}
		list( $sites, $total ) = RW_Sites::query_sites( array(), 5000, 0 );
		if ( ! is_array( $sites ) || count( $sites ) < (int) $total ) {
			return false;
		}
		foreach ( $sites as $site ) {
			self::keep_for_current_customer( $site );
		}
		update_option( self::RECORDED, '1', false );

		return true;
	}

	/**
	 * Record who a site's existing reports were made for, where that is known.
	 * One that may be an earlier customer's stays unrecorded, and so hidden.
	 *
	 * @param object $site Managed site, still with its current owner.
	 * @return void
	 */
	public static function keep_for_current_customer( $site ) {
		$map   = self::customers( (int) $site->id );
		$owner = isset( $site->user_id ) ? (int) $site->user_id : 0;
		foreach ( self::months( (int) $site->id ) as $ym ) {
			if ( ! isset( $map[ $ym ] ) && self::made_for( $site, $ym, $owner ) ) {
				$map[ $ym ] = $owner;
			}
		}
		if ( $map ) {
			update_option( 'rw_portal_report_customers_' . (int) $site->id, $map, false );
		}
	}

	/**
	 * Whether a stored report was made for this customer.
	 *
	 * A report without a record is older than the records: it belongs to the
	 * site's present owner, unless the site has changed customer since it was
	 * made. When that cannot be established, the report is not shown.
	 *
	 * @param object $site    Managed site.
	 * @param string $ym      Month.
	 * @param int    $user_id Customer.
	 * @return bool
	 */
	public static function made_for( $site, $ym, $user_id ) {
		$user_id = (int) $user_id;
		$map     = self::customers( (int) $site->id );
		if ( $user_id <= 0 ) {
			return false;
		}
		if ( isset( $map[ $ym ] ) ) {
			return $map[ $ym ] === $user_id;
		}
		$report = self::get( (int) $site->id, $ym );
		if ( null === $report || (int) $site->user_id !== $user_id || empty( $report['generated_at'] ) ) {
			return false;
		}

		return false === RW_Audit::subscription_changed_customer_since( (int) $site->subscription_id, (int) strtotime( (string) $report['generated_at'] ) );
	}

	/**
	 * @param array<string,mixed> $report   report.v1.
	 * @param int                 $customer Customer the report was made for.
	 * @return void
	 */
	public static function save( array $report, $customer = 0 ) {
		$site = (int) $report['site']['id'];
		$ym   = (string) $report['period']['month'];
		update_option( self::key( $site, $ym ), $report, false );
		$index = self::months( $site );
		if ( ! in_array( $ym, $index, true ) ) {
			$index[] = $ym;
		}
		rsort( $index );
		foreach ( array_slice( $index, self::KEEP_MONTHS ) as $old ) {
			delete_option( self::key( $site, $old ) );
		}
		$index = array_slice( $index, 0, self::KEEP_MONTHS );
		update_option( 'rw_portal_report_index_' . $site, $index, false );
		if ( (int) $customer > 0 ) {
			$map        = self::customers( $site );
			$map[ $ym ] = (int) $customer;
			update_option( 'rw_portal_report_customers_' . $site, array_intersect_key( $map, array_flip( $index ) ), false );
		}
	}

	/**
	 * @param int    $site_id Site.
	 * @param string $ym      Month.
	 * @return array<string,mixed>|null
	 */
	public static function get( $site_id, $ym ) {
		$r = get_option( self::key( $site_id, $ym ), null );

		return is_array( $r ) && isset( $r['schema'] ) && self::SCHEMA === $r['schema'] ? $r : null;
	}

	/**
	 * Months with a report for a site, newest first.
	 *
	 * @param int $site_id Site.
	 * @return array<int,string>
	 */
	public static function months( $site_id ) {
		$index = get_option( 'rw_portal_report_index_' . (int) $site_id, array() );

		return is_array( $index ) ? array_values( array_filter( array_map( 'strval', $index ) ) ) : array();
	}

	/* --------------------------------------------------------------------
	 * Showing it
	 * ------------------------------------------------------------------ */

	/**
	 * Report links for a site's dashboard: only reports made for this customer.
	 *
	 * @param object $site            Managed site.
	 * @param int    $subscription_id Subscription.
	 * @param int    $user_id         Customer.
	 * @return array<int,array<string,string>>
	 */
	public static function links( $site, $subscription_id, $user_id ) {
		$out     = array();
		$site_id = (int) $site->id;
		foreach ( self::months( $site_id ) as $ym ) {
			if ( ! self::made_for( $site, $ym, $user_id ) ) {
				continue;
			}
			$r = self::get( $site_id, $ym );
			if ( null === $r ) {
				continue;
			}
			$base  = class_exists( 'RW_Portal_Account' ) ? RW_Portal_Account::maintenance_url( (int) $subscription_id ) : '';
			$view  = add_query_arg( array( 'rw_report' => $ym ), $base );
			$out[] = array(
				'month' => (string) $r['period']['label'],
				'view'  => $view,
				'print' => add_query_arg( array( 'rw_report_print' => '1' ), $view ),
			);
		}

		return $out;
	}

	/**
	 * The report the current user asked for, if they may see it.
	 *
	 * @param object $site Managed site.
	 * @param int    $user_id User.
	 * @return array<string,mixed>|null
	 */
	public static function requested( $site, $user_id ) {
		$ym = isset( $_GET['rw_report'] ) ? sanitize_text_field( wp_unslash( $_GET['rw_report'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view.
		if ( '' === $ym || ! $site || ! self::can_view( $site, $user_id ) || ! self::made_for( $site, $ym, $user_id ) ) {
			return null;
		}

		return self::get( (int) $site->id, $ym );
	}

	/**
	 * The site's owner, or anyone entitled to its subscription.
	 *
	 * @param object $site    Managed site.
	 * @param int    $user_id User.
	 * @return bool
	 */
	public static function can_view( $site, $user_id ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return false;
		}
		if ( isset( $site->user_id ) && (int) $site->user_id === $user_id ) {
			return true;
		}

		return class_exists( 'RW_Portal_Account' ) && in_array( (int) $site->subscription_id, array_map( 'intval', RW_Portal_Account::entitled_subscription_ids( $user_id ) ), true );
	}

	/**
	 * Display text for a report (shared by the page, the print page and the
	 * email). Pure.
	 *
	 * @param array<string,mixed> $r report.v1.
	 * @return array<string,mixed>
	 */
	public static function view( array $r ) {
		$tz   = isset( $r['period']['timezone'] ) ? (string) $r['period']['timezone'] : 'UTC';
		$when = static function ( $iso ) use ( $tz ) {
			if ( ! is_string( $iso ) || '' === $iso ) {
				return '';
			}
			return ( new DateTimeImmutable( $iso ) )->setTimezone( new DateTimeZone( $tz ) )->format( 'j M Y, H:i' );
		};
		$day  = static function ( $iso ) use ( $tz ) {
			return is_string( $iso ) && '' !== $iso ? ( new DateTimeImmutable( $iso ) )->setTimezone( new DateTimeZone( $tz ) )->format( 'j M Y' ) : '';
		};
		$src  = static function ( $section ) use ( $day ) {
			$s = isset( $section['source'] ) && 'none' !== $section['source'] ? self::neutral_source( (string) $section['source'] ) : 'no source';
			return 'Source: ' . $s . ( ! empty( $section['measured_at'] ) ? '. Measured to ' . $day( $section['measured_at'] ) . '.' : '.' );
		};

		$u      = $r['uptime'];
		$uptime = array(
			'label'  => 'Uptime',
			'value'  => 'measured' === $u['state'] && null !== $u['uptime_pct'] ? self::num( (float) $u['uptime_pct'], 2 ) . '%' : 'Unknown',
			'detail' => 'measured' === $u['state']
				? sprintf( 'Over the %s%% of the month we could see. Down for %d minutes; %d minutes not monitored.', self::num( (float) $u['coverage_pct'], 1 ), (int) $u['down_minutes'], (int) $u['unknown_minutes'] )
				: 'We have no uptime measurements for this month.',
			'source' => $src( $u ),
			'items'  => array(),
		);
		foreach ( $u['outages'] as $o ) {
			$uptime['items'][] = 'Down from ' . $when( $o['started_at'] ) . ( null !== $o['ended_at'] ? ' for about ' . (int) $o['minutes'] . ' minutes' : ', not recovered by the end of the month' );
		}

		$b       = $r['backups'];
		$backups = array(
			'label'  => 'Backups',
			'value'  => 'unknown' === $b['state'] ? 'Unknown' : (int) $b['successful'] . ' successful',
			'detail' => 'unknown' === $b['state']
				? 'No backup was recorded this month.'
				: trim( ( (int) $b['failed'] > 0 ? (int) $b['failed'] . ' failed. ' : '' ) . ( ! empty( $b['last_success_at'] ) ? 'Last successful backup ' . $when( $b['last_success_at'] ) . '.' : 'No successful backup recorded.' ) ),
			'source' => $src( $b ),
			'items'  => array(),
		);

		$d      = $r['drill'];
		$labels = array(
			'pass'    => 'Passed',
			'fail'    => 'Failed',
			'skipped' => 'Skipped',
			'none'    => 'Not run yet',
		);
		$drill  = array(
			'label'  => 'Restore test',
			'value'  => isset( $labels[ $d['state'] ] ) ? $labels[ $d['state'] ] : 'Unknown',
			'detail' => 'none' === $d['state'] ? 'A recent backup has not been test-restored yet.' : 'Last restore test ' . $day( $d['at'] ) . '.',
			'source' => $src( $d ),
			'items'  => array(),
		);

		$v     = $r['vulnerabilities'];
		$vulns = array(
			'label'  => 'Vulnerabilities',
			'value'  => count( $v['found'] ) . ' found, ' . count( $v['resolved'] ) . ' resolved',
			'detail' => null !== $v['open_now'] ? (int) $v['open_now'] . ' open now.' : 'How many are open now is not part of this report.',
			'source' => $src( $v ) . ' Vulnerability data: Wordfence Intelligence.',
			'items'  => array(),
		);
		foreach ( $v['found'] as $f ) {
			$vulns['items'][] = 'Found ' . $day( $f['at'] ) . ': ' . $f['title'] . ( null !== $f['cvss'] ? ' (CVSS ' . self::num( (float) $f['cvss'], 1 ) . ')' : '' );
		}
		foreach ( $v['resolved'] as $f ) {
			$vulns['items'][] = 'Resolved ' . $day( $f['at'] ) . ': ' . $f['title'];
		}

		$t       = $r['tickets'];
		$tickets = array(
			'label'  => 'Support',
			'value'  => 'measured' === $t['state'] ? (int) $t['completed'] . ' completed' : 'Unknown',
			'detail' => 'measured' === $t['state'] ? 'Support requests completed this month.' : 'Support requests could not be counted.',
			'source' => $src( $t ),
			'items'  => array(),
		);
		foreach ( $t['items'] as $i ) {
			$tickets['items'][] = $day( $i['completed_at'] ) . ': ' . $i['title'];
		}

		$sections = array( $uptime, $backups, $drill, $vulns, $tickets );
		foreach ( array( 'updates' => 'Updates', 'performance' => 'Speed' ) as $k => $label ) {
			$sections[] = array(
				'label'  => $label,
				'value'  => 'Not measured yet',
				'detail' => isset( $r[ $k ]['note'] ) ? (string) $r[ $k ]['note'] : '',
				'source' => '',
				'items'  => array(),
			);
		}

		return array(
			'title'      => $r['period']['label'] . ' report for ' . $r['site']['host'] . ( isset( $r['site']['path'] ) ? (string) $r['site']['path'] : '' ),
			'brand'      => (string) $r['brand']['name'],
			'support'    => (string) $r['brand']['support_name'],
			'period'     => $day( $r['period']['from'] ) . ' to ' . $day( gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( (string) $r['period']['to'] ) - 1 ) ) . ' (' . $tz . ')',
			'generated'  => $when( $r['generated_at'] ),
			'partial'    => ! empty( $r['history']['partial'] ) ? (string) $r['history']['note'] : '',
			'sections'   => $sections,
			'next_steps' => $r['next_steps'],
		);
	}

	/**
	 * The print page: a complete, standalone HTML page that saves as PDF.
	 *
	 * @return void
	 */
	public static function maybe_print() {
		if ( empty( $_GET['rw_report_print'] ) || empty( $_GET['rw_report'] ) || ! class_exists( 'RW_Portal_Account' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view.
			return;
		}
		$user_id = get_current_user_id();
		$sub     = RW_Portal_Account::selected_subscription_id();
		$sites   = $sub ? RW_Sites::get_sites_by_subscription( $sub ) : array();
		$report  = null;
		foreach ( (array) $sites as $site ) {
			$report = self::requested( $site, $user_id );
			if ( null !== $report ) {
				break;
			}
		}
		if ( null === $report ) {
			return;
		}
		$rw_report = self::view( $report );
		include RW_PORTAL_DIR . 'templates/report-print.php';
		exit;
	}

	/**
	 * Monthly email: a short summary and a link. Off until Pro Reports is
	 * retired for customers.
	 *
	 * @param object              $site   Managed site.
	 * @param array<string,mixed> $report report.v1.
	 * @return bool Sent.
	 */
	public static function maybe_email( $site, array $report ) {
		if ( '1' !== (string) get_option( self::EMAIL_OPTION, '0' ) || ! class_exists( 'RW_Maintenance_Emails' ) ) {
			return false;
		}
		$to = RW_Maintenance_Emails::recipient_for( $site );
		if ( '' === $to ) {
			return false;
		}
		$v    = self::view( $report );
		$link = add_query_arg( array( 'rw_report' => $report['period']['month'] ), RW_Portal_Account::maintenance_url( (int) $site->subscription_id ) );
		$body = $v['title'] . "\n\n";
		foreach ( $v['sections'] as $s ) {
			if ( 'Not measured yet' !== $s['value'] ) {
				$body .= $s['label'] . ': ' . $s['value'] . "\n";
			}
		}
		$body .= "\nNext steps:\n";
		foreach ( $v['next_steps'] as $step ) {
			$body .= '- ' . $step . "\n";
		}
		$body .= "\nRead the full report, with sources and times for every figure:\n" . $link . "\n\n" . $v['support'] . "\n";

		return (bool) wp_mail( $to, $v['title'], $body );
	}

	/**
	 * @param float $n   Number.
	 * @param int   $dec Decimals.
	 * @return string
	 */
	private static function num( $n, $dec ) {
		return rtrim( rtrim( number_format( (float) $n, $dec, '.', '' ), '0' ), '.' );
	}
}
