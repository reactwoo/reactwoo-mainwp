<?php
/** Read-only coverage fixtures; no orders or credit writes. */
require_once __DIR__ . '/../reactwoo-support-portal/includes/class-rw-security-coverage.php';

$sc_now = '2026-12-17 12:00:00';
$sc_scope = array(
	'site_id' => 42,
	'user_id' => 9,
	'subscription_id' => 17,
	'subscription_user_id' => 9,
	'ownership_verified' => true,
	'site_state' => 'connected',
	'subscription_status' => 'active',
	'plan_key' => 'standard',
	'plan_site_status' => 'subscription',
	'site_host' => 'example.test',
	'plan_host' => 'www.example.test',
	'managed_updates' => true,
	'monthly_minutes' => 60,
	'subscription_start' => '2026-11-01 00:00:00',
);
$sc_work = array( 'reviewed' => true, 'category' => 'support_work', 'estimate_minutes' => 80 );
$sc_rows = array(
	array( 'id' => 1, 'user_id' => 9, 'subscription_id' => 17, 'minutes_delta' => 60, 'credit_type' => 'plan_allowance', 'reference' => 'period:2026-12-01', 'expires_at' => '2027-01-01 00:00:00' ),
	array( 'id' => 2, 'user_id' => 9, 'subscription_id' => 17, 'minutes_delta' => -20, 'credit_type' => 'usage', 'reference' => 'included:2026-12-01', 'expires_at' => '2027-01-01 00:00:00' ),
	array( 'id' => 3, 'user_id' => 9, 'subscription_id' => 17, 'minutes_delta' => 30, 'credit_type' => 'purchased', 'reference' => 'order_item:88', 'order_item_id' => 88, 'service_host' => 'example.test', 'expires_at' => '2027-02-01 00:00:00' ),
	array( 'id' => 4, 'user_id' => 9, 'subscription_id' => 17, 'minutes_delta' => -5, 'credit_type' => 'usage', 'reference' => 'purchased:88', 'expires_at' => '2027-02-01 00:00:00' ),
	array( 'id' => 5, 'user_id' => 9, 'subscription_id' => 18, 'minutes_delta' => 120, 'credit_type' => 'plan_allowance', 'reference' => 'period:2026-12-01', 'expires_at' => '2027-01-01 00:00:00' ),
	array( 'id' => 6, 'user_id' => 9, 'subscription_id' => 0, 'minutes_delta' => 100, 'credit_type' => 'purchased', 'reference' => 'order_item:89', 'order_item_id' => 89, 'service_host' => 'other.test', 'expires_at' => '2027-02-01 00:00:00' ),
	array( 'id' => 7, 'user_id' => 9, 'subscription_id' => 0, 'minutes_delta' => 100, 'credit_type' => 'purchased', 'reference' => 'order_item:90', 'order_item_id' => 90, 'service_host' => '', 'expires_at' => '2027-02-01 00:00:00' ),
	array( 'id' => 8, 'user_id' => 9, 'subscription_id' => 0, 'minutes_delta' => 100, 'credit_type' => 'purchased', 'reference' => 'order_item:91', 'order_item_id' => 91, 'service_host' => 'example.test', 'expires_at' => $sc_now ),
);
$sc_preview = RW_Security_Coverage::preview( $sc_scope, $sc_work, $sc_rows, $sc_now );
rw_test( 'security coverage uses only applicable included and purchased minutes, then quotes the shortfall',
	'quote_required' === $sc_preview['state'] && 40 === $sc_preview['included_minutes'] &&
	25 === $sc_preview['purchased_minutes'] && 15 === $sc_preview['uncovered_minutes'] &&
	true === $sc_preview['approval_required'] && false === $sc_preview['reserved'] );
$sc_covered = RW_Security_Coverage::preview( $sc_scope, array_merge( $sc_work, array( 'estimate_minutes' => 50 ) ), $sc_rows, $sc_now );
rw_test( 'security coverage uses included minutes first and does not price or reserve credits',
	'support_minutes_available' === $sc_covered['state'] && 40 === $sc_covered['included_minutes'] &&
	10 === $sc_covered['purchased_minutes'] && 0 === $sc_covered['uncovered_minutes'] &&
	! isset( $sc_covered['price'] ) && false === $sc_covered['reserved'] );
$sc_patch = RW_Security_Coverage::preview( $sc_scope, array( 'reviewed' => true, 'category' => 'managed_patch' ), null, $sc_now );
rw_test( 'reviewed managed patch is plan included, without spending support credits',
	'plan_included' === $sc_patch['state'] && 0 === $sc_patch['uncovered_minutes'] &&
	null === $sc_patch['included_minutes'] && null === $sc_patch['purchased_minutes'] );
foreach ( array( array( 'ownership_verified' => false ), array( 'subscription_user_id' => 10 ), array( 'site_state' => 'disconnected' ), array( 'subscription_status' => 'cancelled' ), array( 'plan_host' => '' ), array( 'plan_host' => 'other.test' ), array( 'plan_site_status' => 'disagree' ) ) as $sc_change ) {
	$sc_result = RW_Security_Coverage::preview( array_merge( $sc_scope, $sc_change ), $sc_work, $sc_rows, $sc_now );
	rw_test( 'security coverage refuses invalid scope: ' . key( $sc_change ), 'needs_review' === $sc_result['state'] && null === $sc_result['uncovered_minutes'] );
}
rw_test( 'security coverage retains pending-cancel entitlement',
	'quote_required' === RW_Security_Coverage::preview( array_merge( $sc_scope, array( 'subscription_status' => 'pending-cancel' ) ), $sc_work, $sc_rows, $sc_now )['state'] );
rw_test( 'security coverage refuses unreviewed work, unknown category and missing estimate',
	'needs_review' === RW_Security_Coverage::preview( $sc_scope, array_merge( $sc_work, array( 'reviewed' => false ) ), $sc_rows, $sc_now )['state'] &&
	'needs_review' === RW_Security_Coverage::preview( $sc_scope, array_merge( $sc_work, array( 'category' => 'hardening' ) ), $sc_rows, $sc_now )['state'] &&
	'needs_review' === RW_Security_Coverage::preview( $sc_scope, array_merge( $sc_work, array( 'estimate_minutes' => null ) ), $sc_rows, $sc_now )['state'] );
rw_test( 'security coverage distinguishes unavailable ledger and ungranted allowance from a zero balance',
	'ledger_unavailable' === RW_Security_Coverage::preview( $sc_scope, $sc_work, null, $sc_now )['reason'] &&
	'allowance_unconfirmed' === RW_Security_Coverage::preview( $sc_scope, $sc_work, array(), $sc_now )['reason'] &&
	'quote_required' === RW_Security_Coverage::preview( array_merge( $sc_scope, array( 'plan_key' => 'essential', 'monthly_minutes' => 0 ) ), $sc_work, array(), $sc_now )['state'] );
$sc_bad = $sc_rows;
$sc_bad[0]['user_id'] = 99;
rw_test( 'security coverage rejects mixed-owner and duplicate ledger rows',
	'ledger_scope_or_shape' === RW_Security_Coverage::preview( $sc_scope, $sc_work, $sc_bad, $sc_now )['reason'] &&
	'ledger_scope_or_shape' === RW_Security_Coverage::preview( $sc_scope, $sc_work, array_merge( $sc_rows, array( $sc_rows[0] ) ), $sc_now )['reason'] );

rw_test( 'security coverage holds unnormalized DB allowance strings for trusted adapter normalization',
	'allowance_unconfirmed' === RW_Security_Coverage::preview( array_merge( $sc_scope, array( 'monthly_minutes' => '60' ) ), $sc_work, $sc_rows, $sc_now )['reason'] &&
	'allowance_unconfirmed' === RW_Security_Coverage::preview( array_merge( $sc_scope, array( 'monthly_minutes' => '60minutes' ) ), $sc_work, $sc_rows, $sc_now )['reason'] );
