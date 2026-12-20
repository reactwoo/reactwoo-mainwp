<?php
/**
 * Read-only security remediation coverage preview. Not registered.
 * Never grants, reserves, consumes credits, prices, approves or purchases work.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-rw-support-balance.php';
require_once __DIR__ . '/class-rw-support-sites.php';

final class RW_Security_Coverage {
	/**
	 * All inputs are internal: current authenticated portal site/owner mapping,
	 * resolved subscription and plan site, operator-reviewed work category
	 * and effort, and a complete owner ledger read. Never accept request
	 * payloads as these facts. Caller must distinguish query errors from
	 * empty ledgers. The trusted adapter must validate and normalize numeric
	 * DB strings to bounded integers for scope IDs and monthly_minutes; this
	 * policy intentionally rejects unnormalized values. Local ledger time
	 * follows the existing balance API.
	 *
	 * @param array<string,mixed> $scope Site, customer, plan and status.
	 * @param array<string,mixed> $work Reviewed category and estimate.
	 * @param array<int,array<string,mixed>>|null $rows Complete customer ledger, null on unavailable read.
	 * @param string $now Current ledger-local datetime.
	 * @return array<string,mixed> Non-binding preview.
	 */
	public static function preview( array $scope, array $work, $rows, $now ) {
		$out = array(
			'state' => 'needs_review',
			'reason' => 'scope_unverified',
			'estimate_minutes' => null,
			'included_minutes' => null,
			'purchased_minutes' => null,
			'uncovered_minutes' => null,
			'approval_required' => true,
			'reserved' => false,
		);
		foreach ( array( 'site_id', 'user_id', 'subscription_id' ) as $field ) {
			if ( ! self::positive_int( $scope[ $field ] ?? null ) ) {
				return $out;
			}
		}
		if ( true !== ( $scope['ownership_verified'] ?? null ) ||
			! self::positive_int( $scope['subscription_user_id'] ?? null ) ||
			$scope['user_id'] !== $scope['subscription_user_id'] ||
			'connected' !== ( $scope['site_state'] ?? null ) ||
			! in_array( $scope['subscription_status'] ?? null, array( 'active', 'pending-cancel' ), true ) ||
			! in_array( $scope['plan_key'] ?? null, array( 'essential', 'standard', 'business' ), true ) ||
			! in_array( $scope['plan_site_status'] ?? null, array( 'subscription', 'lines' ), true ) ||
			! is_string( $scope['site_host'] ?? null ) || ! is_string( $scope['plan_host'] ?? null ) ) {
			return $out;
		}
		$host = RW_Support_Sites::checkout_host( $scope['site_host'] );
		if ( '' === $host || ! RW_Support_Sites::hosts_match( $host, $scope['plan_host'] ) ) {
			return $out;
		}
		if ( true !== ( $work['reviewed'] ?? null ) ) {
			$out['reason'] = 'work_not_reviewed';
			return $out;
		}
		$category = $work['category'] ?? null;
		if ( 'managed_patch' === $category && true === ( $scope['managed_updates'] ?? null ) ) {
			$out['state'] = 'plan_included';
			$out['reason'] = 'reviewed_managed_patch';
			$out['uncovered_minutes'] = 0;
			return $out;
		}
		if ( 'support_work' !== $category ) {
			$out['reason'] = 'coverage_policy_unconfirmed';
			return $out;
		}
		$estimate = $work['estimate_minutes'] ?? null;
		if ( ! self::positive_int( $estimate ) || $estimate > 100000 ) {
			$out['reason'] = 'estimate_required';
			return $out;
		}
		$out['estimate_minutes'] = $estimate;
		$out['reason'] = 'ledger_unavailable';
		if ( ! is_array( $rows ) || ! self::valid_time( $now ) || ! self::valid_time( $scope['subscription_start'] ?? null ) ) {
			return $out;
		}
		$period = RW_Support_Balance::period_containing( $scope['subscription_start'], $now );
		if ( ! $period ) {
			return $out;
		}
		$included_rows = array();
		$ids = array();
		foreach ( $rows as $row ) {
			// The existing balance API expects DB-style integers/strings.
			// Reject mixed owners, duplicate rows and malformed monetary inputs.
			if ( ! is_array( $row ) || ! self::row_id( $row['id'] ?? null ) ||
				isset( $ids[ (string) $row['id'] ] ) ||
				(string) ( $row['user_id'] ?? '' ) !== (string) $scope['user_id'] ||
				! self::signed_minutes( $row['minutes_delta'] ?? null ) ||
				! is_string( $row['credit_type'] ?? null ) || ! is_string( $row['reference'] ?? null ) ||
				! in_array( $row['credit_type'], array( 'plan_allowance', 'expiry', 'usage', 'adjustment', 'purchased' ), true ) ||
				( ! empty( $row['expires_at'] ) && ! self::valid_time( $row['expires_at'] ) ) ) {
				$out['reason'] = 'ledger_scope_or_shape';
				return $out;
			}
			$ids[ (string) $row['id'] ] = true;
			if ( 'purchased' === $row['credit_type'] &&
				( ! self::row_id( $row['order_item_id'] ?? null ) || ! is_string( $row['service_host'] ?? null ) ||
					! self::valid_time( $row['expires_at'] ?? null ) || (int) $row['minutes_delta'] <= 0 ) ) {
				$out['reason'] = 'ledger_scope_or_shape';
				return $out;
			}
			if ( (string) ( $row['subscription_id'] ?? '' ) === (string) $scope['subscription_id'] ) {
				$included_rows[] = $row;
			}
		}
		// Do not treat an ungranted allowance as exhausted. Plans with an
		// included allowance need a current period grant before quoting.
		$monthly = $scope['monthly_minutes'] ?? null;
		if ( ! is_int( $monthly ) || $monthly < 0 || $monthly > 100000 ||
			( $monthly > 0 && RW_Support_Balance::current_grant( $included_rows, $period['start_date'] ) <= 0 ) ) {
			$out['reason'] = 'allowance_unconfirmed';
			return $out;
		}
		$included = max( 0, RW_Support_Balance::included_remainder( $included_rows, $now ) );
		$purchased = max( 0, RW_Support_Balance::purchased_remainder_for_host( $rows, $now, $host ) );
		$take_included = min( $estimate, $included );
		$take_purchased = min( $estimate - $take_included, $purchased );
		$out['included_minutes'] = $take_included;
		$out['purchased_minutes'] = $take_purchased;
		$out['uncovered_minutes'] = $estimate - $take_included - $take_purchased;
		$out['state'] = $out['uncovered_minutes'] > 0 ? 'quote_required' : 'support_minutes_available';
		$out['reason'] = 'preview_only';
		return $out;
	}

	private static function positive_int( $value ) {
		return is_int( $value ) && $value > 0 && $value <= 9007199254740991;
	}

	private static function row_id( $value ) {
		return ( is_int( $value ) || is_string( $value ) ) && 1 === preg_match( '/\A[1-9][0-9]{0,15}\z/', (string) $value ) && (int) $value <= 9007199254740991;
	}

	private static function signed_minutes( $value ) {
		return ( is_int( $value ) || is_string( $value ) ) && 1 === preg_match( '/\A-?(?:0|[1-9][0-9]{0,5})\z/', (string) $value );
	}

	private static function valid_time( $value ) {
		if ( ! is_string( $value ) ) {
			return false;
		}
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value );
		return $date instanceof DateTimeImmutable && $date->format( 'Y-m-d H:i:s' ) === $value;
	}
}
