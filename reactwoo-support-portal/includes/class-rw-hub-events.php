<?php
/**
 * Receives maintenance events from the hub and files them as ReactWoo Flow
 * incidents (ReactWoo Connect P2-10, contract maint.event/v1).
 *
 * Hub-signed. Each event's dedupe key is passed to Flow, so a resent event
 * returns the incident already filed. If Flow is not available the event is
 * refused with 503 and the hub keeps it in its outbox.
 *
 * @package ReactWoo_Support_Portal
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Hub_Events {

	const SCHEMA = 'maint.event/v1';

	/** P3-04: still down after 15 minutes. No incident; maybe a customer notice. */
	const STILL_DOWN    = 'monitor_still_down';
	const NOTICE_OPTION = 'rw_portal_downtime_notice';
	const NOTICE_SENT   = 'rw_portal_downtime_notices_sent';

	/**
	 * Type => title format, priority, item type.
	 */
	const TYPES = array(
		'monitor_down'     => array( 'Website down: %s', 'critical', 'bug_report' ),
		'backup_failed'    => array( 'Backup failed: %s', 'high', 'bug_report' ),
		'backup_overdue'   => array( 'Backup overdue: %s', 'high', 'bug_report' ),
		'hub_lost_contact' => array( 'Maintenance hub lost contact: %s', 'high', 'bug_report' ),
		'restore_drill_failed' => array( 'Restore test failed: %s', 'high', 'bug_report' ),
	);

	/**
	 * POST /reactwoo/v1/hub/events (hub-signed).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function receive( WP_REST_Request $request ) {
		return self::file( (array) $request->get_json_params() );
	}

	/**
	 * @param array<string,mixed> $event maint.event/v1.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function file( array $event ) {
		$type = isset( $event['type'] ) && is_string( $event['type'] ) ? $event['type'] : '';
		$key  = isset( $event['dedupe_key'] ) && is_string( $event['dedupe_key'] ) ? $event['dedupe_key'] : '';
		if ( ! isset( $event['schema'] ) || self::SCHEMA !== $event['schema'] || ( ! isset( self::TYPES[ $type ] ) && self::STILL_DOWN !== $type ) || 1 !== preg_match( '/^hub:[a-z_]+:[0-9]+:[0-9a-f]{16}$/', $key ) ) {
			return new WP_Error( 'rw_event_invalid', 'Not a maint.event/v1 event.', array( 'status' => 400 ) );
		}

		$site = class_exists( 'RW_Sites' ) ? RW_Sites::get_site( isset( $event['portal_site_id'] ) ? (int) $event['portal_site_id'] : 0 ) : null;
		if ( ! $site ) {
			return new WP_Error( 'rw_site_missing', 'Managed site not found.', array( 'status' => 404 ) );
		}
		if ( isset( $site->status ) && in_array( (string) $site->status, array( 'disconnected' ), true ) ) {
			// The customer left; nothing to look after. Accepted so the hub stops resending.
			return array( 'received' => true, 'filed' => false );
		}
		if ( self::STILL_DOWN === $type ) {
			return array( 'received' => true, 'filed' => false, 'notified' => self::downtime_notice( $site, $event ) );
		}

		$create = apply_filters( 'rw_portal_support_create_item', 'RWF_Intake::create_item' );
		if ( ! is_callable( $create ) ) {
			return new WP_Error( 'rw_flow_unavailable', 'ReactWoo Flow is not active.', array( 'status' => 503 ) );
		}

		$host = (string) wp_parse_url( (string) $site->site_url, PHP_URL_HOST );
		$meta = self::TYPES[ $type ];
		$item = call_user_func(
			$create,
			array(
				'title'            => sprintf( $meta[0], $host ),
				'description'      => self::describe( $type, $event, (string) $site->site_url ),
				'source'           => 'system_event',
				'item_type'        => $meta[2],
				'product'          => 'managed_maintenance',
				'priority'         => $meta[1],
				'customer_user_id' => isset( $site->user_id ) ? (int) $site->user_id : 0,
				'subscription_id'  => isset( $site->subscription_id ) ? (int) $site->subscription_id : 0,
				'managed_site_id'  => (int) $site->id,
				'site_url'         => (string) $site->site_url,
				'reporter'         => 'ReactWoo maintenance hub',
				'dedupe_key'       => $key,
				'notify'           => true,
			)
		);
		if ( is_wp_error( $item ) || ! is_array( $item ) || empty( $item['item_id'] ) ) {
			return new WP_Error( 'rw_flow_failed', 'The incident could not be filed.', array( 'status' => 503 ) );
		}

		if ( class_exists( 'RW_Audit' ) ) {
			RW_Audit::log(
				'hub_event_filed',
				array(
					'managed_site_id' => (int) $site->id,
					'user_id'         => isset( $site->user_id ) ? (int) $site->user_id : 0,
					'event'           => $type,
					'flow_item_id'    => (int) $item['item_id'],
					'duplicate'       => empty( $item['created'] ),
				)
			);
		}

		return array(
			'received'  => true,
			'filed'     => true,
			'reference' => 'RW-' . (int) $item['item_id'],
			'duplicate' => empty( $item['created'] ),
		);
	}

	/**
	 * Customer "we're on it" notice for a confirmed outage of 15 minutes or
	 * more. Off by default: turn on with the option rw_portal_downtime_notice
	 * ('1'), or per site with the filter of the same name. Signed with the
	 * agency's support name when agency branding is on. One per outage.
	 *
	 * @param object              $site  Managed site.
	 * @param array<string,mixed> $event maint.event/v1.
	 * @return bool Sent.
	 */
	public static function downtime_notice( $site, array $event ) {
		$on = '1' === (string) get_option( self::NOTICE_OPTION, '0' );
		if ( ! apply_filters( self::NOTICE_OPTION, $on, $site ) ) {
			return false;
		}
		$key  = (string) $event['dedupe_key'];
		$sent = get_option( self::NOTICE_SENT, array() );
		$sent = is_array( $sent ) ? $sent : array();
		if ( isset( $sent[ $key ] ) ) {
			return false;
		}
		$to = class_exists( 'RW_Maintenance_Emails' ) ? RW_Maintenance_Emails::recipient_for( $site ) : '';
		if ( '' === $to ) {
			return false;
		}
		$brand = class_exists( 'RW_Agency_Branding' ) ? RW_Agency_Branding::profile_for( isset( $site->user_id ) ? (int) $site->user_id : 0 ) : array();
		$from  = ! empty( $brand['support_name'] ) ? $brand['support_name'] : ( ! empty( $brand['name'] ) ? $brand['name'] : 'ReactWoo Support' );
		$host  = (string) wp_parse_url( (string) $site->site_url, PHP_URL_HOST );
		$ok    = wp_mail(
			$to,
			sprintf( 'Your website %s is down: we are on it', $host ),
			sprintf(
				"Our monitoring shows that %s has not been reachable for about 15 minutes.\n\nWe already know about it and are working on it. You don't need to do anything. We'll let you know if we need anything from you.\n\n%s\n",
				esc_url_raw( (string) $site->site_url ),
				$from
			)
		);
		if ( $ok ) {
			$sent[ $key ] = time();
			update_option( self::NOTICE_SENT, array_slice( $sent, -200, null, true ), false );
		}

		return (bool) $ok;
	}

	/**
	 * Plain-text incident description for the team.
	 *
	 * @param string              $type  Type.
	 * @param array<string,mixed> $event Event.
	 * @param string              $url   Site URL.
	 * @return string
	 */
	private static function describe( $type, array $event, $url ) {
		$d    = isset( $event['details'] ) && is_array( $event['details'] ) ? $event['details'] : array();
		$when = isset( $event['occurred_at'] ) && is_scalar( $event['occurred_at'] ) ? sanitize_text_field( (string) $event['occurred_at'] ) : '';
		$val  = static function ( $key ) use ( $d ) {
			return isset( $d[ $key ] ) && is_scalar( $d[ $key ] ) ? sanitize_text_field( (string) $d[ $key ] ) : 'unknown';
		};

		switch ( $type ) {
			case 'monitor_down':
				$text = 'Uptime monitoring reports the website as down (last check ' . $val( 'checked_at' ) . ').';
				break;
			case 'backup_failed':
				$text = 'The latest backup (' . $val( 'backup_at' ) . ') failed.';
				break;
			case 'backup_overdue':
				$text = 'No successful backup for over 8 days (last backup ' . $val( 'last_backup_at' ) . ').';
				break;
			default:
				$text = 'The maintenance hub has not synced with this website for over 2 days (last sync ' . $val( 'last_synced_at' ) . '). Check the maintenance connection.';
		}

		return $text . "\n\nWebsite: " . esc_url_raw( $url ) . "\nNoticed: " . $when . "\nSource: ReactWoo maintenance hub (automatic).";
	}
}
