<?php
/**
 * Pure support-minute arithmetic.
 *
 * The service period follows the subscription start anniversary. It is not a
 * calendar month and not the WooCommerce billing cycle. Balance is the sum of
 * unexpired ledger rows. Included minutes and purchased minutes stay separate.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Support_Balance {
	const CREDIT_VALIDITY_META = '_rw_credit_validity_days';

	/**
	 * Option listing product ids whose purchased-minute expiry was not set.
	 * No duration is assumed when this is raised.
	 */
	const CREDIT_POLICY_UNSET_OPTION = 'rw_support_credit_policy_unset';

	/**
	 * Explicit validity in days, or null when the product does not set one.
	 *
	 * @param mixed $raw Product meta.
	 * @return int|null
	 */
	public static function configured_validity_days( $raw ) {
		if ( ! is_numeric( $raw ) ) {
			return null;
		}
		$days = (int) $raw;
		if ( $days <= 0 ) {
			return null;
		}

		return $days;
	}
	/**
	 * @param string $start Subscription start datetime.
	 * @param string $now   Current datetime.
	 * @return array<string,string>|null
	 */
	public static function period_containing( $start, $now ) {
		$start_at = self::parse( $start );
		$now_at   = self::parse( $now );
		if ( ! $start_at || ! $now_at || $now_at < $start_at ) {
			return null;
		}

		$anchor = (int) $start_at->format( 'j' );
		$time   = $start_at->format( 'H:i:s' );
		$cursor = $start_at;
		for ( $guard = 0; $guard < 2400; $guard++ ) {
			$next = self::add_month( $cursor, $anchor, $time );
			if ( $now_at < $next ) {
				$inclusive_end = $next->modify( '-1 day' );
				return array(
					'start'      => $cursor->format( 'Y-m-d H:i:s' ),
					'end'        => $next->format( 'Y-m-d H:i:s' ),
					'start_date' => $cursor->format( 'Y-m-d' ),
					'end_date'   => $inclusive_end->format( 'Y-m-d' ),
				);
			}
			$cursor = $next;
		}

		return null;
	}

	/**
	 * Rows to append for one service period. A second call for the same period
	 * returns no further allowance. Unused included minutes from earlier periods
	 * are closed with an expiry row and are not rolled forward.
	 *
	 * @param array<int,array<string,mixed>> $existing
	 * @param array<string,string>           $period
	 * @return array<int,array<string,mixed>>
	 */
	public static function grant_rows( array $existing, $minutes, array $period, $now ) {
		$reference = 'period:' . $period['start_date'];
		$rows      = array();

		if ( ! self::has_row( $existing, 'plan_allowance', $reference ) ) {
			$rows[] = array(
				'minutes_delta' => (int) $minutes,
				'credit_type'   => 'plan_allowance',
				'reference'     => $reference,
				'expires_at'    => $period['end'],
			);
		}

		$closed = array();
		foreach ( $existing as $row ) {
			if ( ! is_array( $row ) || 'plan_allowance' !== ( isset( $row['credit_type'] ) ? $row['credit_type'] : '' ) ) {
				continue;
			}
			$ref = isset( $row['reference'] ) ? (string) $row['reference'] : '';
			if ( $ref === $reference || 0 !== strpos( $ref, 'period:' ) || isset( $closed[ $ref ] ) ) {
				continue;
			}
			$closed[ $ref ] = true;
			if ( self::has_row( $existing, 'expiry', $ref ) ) {
				continue;
			}
			$remaining = self::period_included_total( $existing, $ref );
			if ( 0 === $remaining ) {
				continue;
			}
			$rows[] = array(
				'minutes_delta' => 0 - $remaining,
				'credit_type'   => 'expiry',
				'reference'     => $ref,
				'expires_at'    => self::parse( $now ) ? self::parse( $now )->format( 'Y-m-d H:i:s' ) : (string) $now,
			);
		}

		return $rows;
	}

	/**
	 * @param array<int,array<string,mixed>> $existing
	 * @return array<string,mixed>|null
	 */
	public static function purchase_row( array $existing, $order_item_id, $minutes, $validity_days, $now, $service_host = '' ) {
		$order_item_id = (int) $order_item_id;
		$minutes       = (int) $minutes;
		if ( $order_item_id <= 0 || $minutes <= 0 ) {
			return null;
		}
		foreach ( $existing as $row ) {
			if ( is_array( $row ) && 'purchased' === ( isset( $row['credit_type'] ) ? $row['credit_type'] : '' ) && (int) $row['order_item_id'] === $order_item_id ) {
				return null;
			}
		}

		$start = self::parse( $now );
		if ( ! $start ) {
			return null;
		}
		$days = (int) $validity_days;
		if ( $days <= 0 ) {
			return null;
		}

		return array(
			'minutes_delta' => $minutes,
			'credit_type'   => 'purchased',
			'reference'     => 'order_item:' . $order_item_id,
			'order_item_id' => $order_item_id,
			'expires_at'    => $start->modify( '+' . $days . ' days' )->format( 'Y-m-d H:i:s' ),
			'service_host'  => self::host_of( $service_host ),
		);
	}

	/**
	 * Included minutes are consumed first. Purchased packs are consumed oldest-expiry first.
	 *
	 * Pass a host to spend purchased minutes for that website only. Packs with
	 * no stored site are left untouched. Omit the host to count every pack,
	 * which is the arithmetic used before sites were stored.
	 *
	 * @param array<int,array<string,mixed>> $rows
	 * @param array<string,string>           $period
	 * @param string|null                    $service_host Host, or null for every pack.
	 * @return array{slices:array<int,array<string,mixed>>,unallocated:int}
	 */
	public static function usage_slices( array $rows, $minutes, array $period, $now, $service_host = null ) {
		$minutes = (int) $minutes;
		$slices  = array();
		if ( $minutes <= 0 ) {
			return array(
				'slices'      => $slices,
				'unallocated' => 0,
			);
		}

		$take_included = min( $minutes, max( 0, self::included_remainder( $rows, $now ) ) );
		$rest          = $minutes - $take_included;
		if ( $take_included > 0 ) {
			$slices[] = array(
				'minutes_delta' => 0 - $take_included,
				'credit_type'   => 'usage',
				'reference'     => 'included:' . $period['start_date'],
				'expires_at'    => $period['end'],
			);
		}

		$host  = null === $service_host ? null : self::host_of( $service_host );
		$packs = self::purchased_packs( $rows, $now, $host );
		foreach ( $packs as $pack ) {
			if ( $rest <= 0 || $pack['left'] <= 0 ) {
				continue;
			}
			$take     = min( $rest, $pack['left'] );
			$slice = array(
				'minutes_delta' => 0 - $take,
				'credit_type'   => 'usage',
				'reference'     => 'purchased:' . $pack['order_item_id'],
				'expires_at'    => $pack['expires_at'],
			);
			if ( '' !== $pack['service_host'] ) {
				$slice['service_host'] = $pack['service_host'];
			}
			$slices[] = $slice;
			$rest    -= $take;
		}

		return array(
			'slices'      => $slices,
			'unallocated' => $rest,
		);
	}

	/**
	 * @param array<string,string> $meta Product meta. Titles are ignored.
	 */
	public static function should_credit( array $meta, $has_maintenance ) {
		$type = isset( $meta['_rw_product_type'] ) ? (string) $meta['_rw_product_type'] : '';
		if ( 'support_credit' !== $type ) {
			return false;
		}
		if ( (int) ( isset( $meta['_rw_support_minutes'] ) ? $meta['_rw_support_minutes'] : 0 ) <= 0 ) {
			return false;
		}
		$requires = isset( $meta['_rw_requires_maintenance'] ) ? (string) $meta['_rw_requires_maintenance'] : '';
		if ( 'yes' === $requires && ! $has_maintenance ) {
			return false;
		}

		return true;
	}

	/**
	 * @param array<int,array<string,mixed>> $rows
	 */
	public static function included_remainder( array $rows, $now ) {
		$sum = 0;
		foreach ( $rows as $row ) {
			if ( ! self::counts( $row, $now ) ) {
				continue;
			}
			$type = (string) $row['credit_type'];
			$ref  = isset( $row['reference'] ) ? (string) $row['reference'] : '';
			if ( 'plan_allowance' === $type || 'expiry' === $type || ( 'usage' === $type && 0 === strpos( $ref, 'included:' ) ) || ( 'adjustment' === $type && 0 === strpos( $ref, 'included:' ) ) ) {
				$sum += (int) $row['minutes_delta'];
			}
		}

		return $sum;
	}

	/**
	 * @param array<int,array<string,mixed>> $rows
	 */
	public static function purchased_remainder( array $rows, $now ) {
		$sum = 0;
		foreach ( $rows as $row ) {
			if ( ! self::counts( $row, $now ) ) {
				continue;
			}
			$type = (string) $row['credit_type'];
			$ref  = isset( $row['reference'] ) ? (string) $row['reference'] : '';
			if ( 'purchased' === $type || ( 'usage' === $type && 0 === strpos( $ref, 'purchased:' ) ) ) {
				$sum += (int) $row['minutes_delta'];
			}
		}

		return $sum;
	}

	/**
	 * Purchased minutes stored for one website. Rows with no site are excluded.
	 *
	 * @param array<int,array<string,mixed>> $rows
	 * @param string                         $now
	 * @param mixed                          $host
	 * @return int
	 */
	public static function purchased_remainder_for_host( array $rows, $now, $host ) {
		$host = self::host_of( $host );
		if ( '' === $host ) {
			return 0;
		}
		$sum = 0;
		foreach ( self::purchased_packs( $rows, $now, $host ) as $pack ) {
			$sum += (int) $pack['left'];
		}

		return $sum;
	}

	/**
	 * Purchased minutes that were kept with no website. They are not spent.
	 *
	 * @param array<int,array<string,mixed>> $rows
	 * @param string                         $now
	 * @return int
	 */
	public static function unassigned_purchased_remainder( array $rows, $now ) {
		$sum = 0;
		foreach ( self::unassigned_packs( $rows, $now ) as $pack ) {
			$sum += (int) $pack['left'];
		}

		return $sum;
	}

	/**
	 * @param array<int,array<string,mixed>> $rows
	 * @param string                         $now
	 * @return array<int,array<string,mixed>>
	 */
	public static function unassigned_packs( array $rows, $now ) {
		$packs = array();
		foreach ( self::purchased_packs( $rows, $now, '' ) as $pack ) {
			if ( (int) $pack['left'] > 0 ) {
				$packs[] = $pack;
			}
		}

		return $packs;
	}

	/**
	 * Spend support on one website.
	 *
	 * Included minutes are used only when the website is the plan site.
	 * Purchased minutes are used only when their stored host matches.
	 * Minutes with no host stay on the account.
	 *
	 * @param array<int,array<string,mixed>> $rows
	 * @param int                            $minutes
	 * @param array<string,string>           $period
	 * @param string                         $now
	 * @param mixed                          $context_host
	 * @param mixed                          $plan_host
	 * @return array{slices:array<int,array<string,mixed>>,unallocated:int,refused:string}
	 */
	public static function usage_for_site( array $rows, $minutes, array $period, $now, $context_host, $plan_host ) {
		$minutes      = (int) $minutes;
		$context_host = self::host_of( $context_host );
		$plan_host    = self::host_of( $plan_host );
		if ( '' === $context_host ) {
			return array(
				'slices'      => array(),
				'unallocated' => max( 0, $minutes ),
				'refused'     => 'missing_site',
			);
		}

		$source = $rows;
		if ( '' === $plan_host || $context_host !== $plan_host ) {
			$source = self::rows_without_included( $rows );
		}
		$result = self::usage_slices( $source, $minutes, $period, $now, $context_host );
		foreach ( $result['slices'] as $index => $slice ) {
			$result['slices'][ $index ]['service_host'] = $context_host;
		}
		$result['refused'] = '';

		return $result;
	}

	/**
	 * @param array<int,array<string,mixed>> $rows
	 */
	public static function current_grant( array $rows, $period_start_date ) {
		$reference = 'period:' . $period_start_date;
		foreach ( $rows as $row ) {
			if ( is_array( $row ) && 'plan_allowance' === ( isset( $row['credit_type'] ) ? $row['credit_type'] : '' ) && $reference === ( isset( $row['reference'] ) ? (string) $row['reference'] : '' ) ) {
				return (int) $row['minutes_delta'];
			}
		}

		return 0;
	}

	/**
	 * @param DateTimeImmutable $cursor
	 */
	public static function add_month( DateTimeImmutable $cursor, $anchor_day, $time ) {
		$year  = (int) $cursor->format( 'Y' );
		$month = (int) $cursor->format( 'n' ) + 1;
		if ( $month > 12 ) {
			$month = 1;
			$year++;
		}
		$day = min( (int) $anchor_day, (int) gmdate( 't', gmmktime( 0, 0, 0, $month, 1, $year ) ) );

		return new DateTimeImmutable( sprintf( '%04d-%02d-%02d %s', $year, $month, $day, $time ) );
	}

	private static function period_included_total( array $rows, $period_reference ) {
		$date = substr( $period_reference, strlen( 'period:' ) );
		$sum  = 0;
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$type = isset( $row['credit_type'] ) ? (string) $row['credit_type'] : '';
			$ref  = isset( $row['reference'] ) ? (string) $row['reference'] : '';
			if ( ( 'plan_allowance' === $type || 'expiry' === $type ) && $ref === $period_reference ) {
				$sum += (int) $row['minutes_delta'];
			}
			if ( 'usage' === $type && $ref === 'included:' . $date ) {
				$sum += (int) $row['minutes_delta'];
			}
		}

		return $sum;
	}

	/**
	 * Minutes left in the pool a usage reference draws from
	 * ("included:<period>" or "purchased:<order item>"); 0 when unknown.
	 *
	 * @param array<int,array<string,mixed>> $rows
	 * @param string                         $now
	 * @param string                         $reference
	 * @return int
	 */
	public static function pool_left( array $rows, $now, $reference ) {
		$reference = (string) $reference;
		if ( 0 === strpos( $reference, 'included:' ) ) {
			return (int) self::included_remainder( $rows, $now );
		}
		if ( 0 === strpos( $reference, 'purchased:' ) ) {
			$id = (int) substr( $reference, strlen( 'purchased:' ) );
			foreach ( self::purchased_packs( $rows, $now ) as $pack ) {
				if ( (int) $pack['order_item_id'] === $id ) {
					return (int) $pack['left'];
				}
			}
		}

		return 0;
	}

	/**
	 * @param array<int,array<string,mixed>> $rows
	 * @param string|null                    $service_host Null keeps every pack. A string keeps that host, including an empty host.
	 * @return array<int,array<string,mixed>>
	 */
	private static function purchased_packs( array $rows, $now, $service_host = null ) {
		$packs = array();
		foreach ( $rows as $row ) {
			if ( ! self::counts( $row, $now ) || 'purchased' !== (string) $row['credit_type'] ) {
				continue;
			}
			$id = (int) $row['order_item_id'];
			if ( ! isset( $packs[ $id ] ) ) {
				$packs[ $id ] = array(
					'order_item_id' => $id,
					'left'          => 0,
					'expires_at'    => isset( $row['expires_at'] ) ? (string) $row['expires_at'] : '',
					'service_host'  => self::host_of( isset( $row['service_host'] ) ? $row['service_host'] : '' ),
				);
			}
			$packs[ $id ]['left'] += (int) $row['minutes_delta'];
			if ( '' === $packs[ $id ]['service_host'] ) {
				$packs[ $id ]['service_host'] = self::host_of( isset( $row['service_host'] ) ? $row['service_host'] : '' );
			}
		}
		foreach ( $rows as $row ) {
			if ( ! self::counts( $row, $now ) || 'usage' !== (string) $row['credit_type'] ) {
				continue;
			}
			$ref = isset( $row['reference'] ) ? (string) $row['reference'] : '';
			if ( 0 !== strpos( $ref, 'purchased:' ) ) {
				continue;
			}
			$id = (int) substr( $ref, strlen( 'purchased:' ) );
			if ( isset( $packs[ $id ] ) ) {
				$packs[ $id ]['left'] += (int) $row['minutes_delta'];
			}
		}

		if ( null !== $service_host ) {
			$wanted = self::host_of( $service_host );
			$packs  = array_filter(
				$packs,
				static function ( $pack ) use ( $wanted ) {
					return $pack['service_host'] === $wanted;
				}
			);
		}

		$packs = array_values( $packs );
		usort(
			$packs,
			static function ( $left, $right ) {
				return strcmp( (string) $left['expires_at'], (string) $right['expires_at'] );
			}
		);

		return $packs;
	}

	/**
	 * @param mixed $raw
	 * @return string
	 */
	private static function host_of( $raw ) {
		if ( class_exists( 'RW_Support_Sites' ) ) {
			return RW_Support_Sites::host_key( $raw );
		}

		return strtolower( trim( (string) $raw ) );
	}

	/**
	 * @param array<int,array<string,mixed>> $rows
	 * @return array<int,array<string,mixed>>
	 */
	private static function rows_without_included( array $rows ) {
		$kept = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$type = isset( $row['credit_type'] ) ? (string) $row['credit_type'] : '';
			$ref  = isset( $row['reference'] ) ? (string) $row['reference'] : '';
			if ( 'plan_allowance' === $type || 'expiry' === $type ) {
				continue;
			}
			if ( ( 'usage' === $type || 'adjustment' === $type ) && 0 === strpos( $ref, 'included:' ) ) {
				continue;
			}
			$kept[] = $row;
		}

		return $kept;
	}

	private static function has_row( array $rows, $type, $reference ) {
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			if ( $type === ( isset( $row['credit_type'] ) ? $row['credit_type'] : '' ) && $reference === ( isset( $row['reference'] ) ? (string) $row['reference'] : '' ) ) {
				return true;
			}
		}

		return false;
	}

	private static function counts( $row, $now ) {
		if ( ! is_array( $row ) || empty( $row['credit_type'] ) ) {
			return false;
		}
		if ( empty( $row['expires_at'] ) ) {
			return true;
		}

		return (string) $row['expires_at'] > (string) $now;
	}

	private static function parse( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return null;
		}
		$parsed = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $value );
		if ( $parsed instanceof DateTimeImmutable ) {
			return $parsed;
		}
		$parsed = DateTimeImmutable::createFromFormat( 'Y-m-d', $value );
		if ( $parsed instanceof DateTimeImmutable ) {
			return $parsed->setTime( 0, 0, 0 );
		}

		return null;
	}
}
