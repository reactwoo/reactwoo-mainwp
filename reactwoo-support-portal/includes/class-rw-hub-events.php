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

	const SCHEMA      = 'maint.event/v1';
	const CAPS_SCHEMA = 'maint.event-capabilities/v1';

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
		'vuln_found'           => array( 'Security vulnerability: %s', 'high', 'bug_report' ),
		'vuln_needs_review'    => array( 'Vulnerability needs review: %s', 'medium', 'bug_report' ),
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
	 * GET /reactwoo/v1/hub/events/capabilities (hub-signed). Which event types
	 * and detail fields this portal files (N2), so the hub holds events this
	 * portal would refuse instead of sending them.
	 *
	 * @return array<string,mixed>
	 */
	public static function capabilities() {
		return array(
			'schema'         => self::CAPS_SCHEMA,
			'event_schema'   => self::SCHEMA,
			'portal_version' => defined( 'RW_PORTAL_VERSION' ) ? (string) RW_PORTAL_VERSION : '',
			'types'          => array_merge( array_keys( self::TYPES ), array( self::STILL_DOWN ) ),
			'details'        => array( 'occurrence', 'previous_dedupe_key' ),
		);
	}

	/**
	 * REST callback for capabilities().
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string,mixed>
	 */
	public static function receive_capabilities( WP_REST_Request $request ) {
		unset( $request );

		return self::capabilities();
	}

	/**
	 * @param array<string,mixed> $event maint.event/v1.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function file( array $event ) {
		$type = isset( $event['type'] ) && is_string( $event['type'] ) ? $event['type'] : '';
		$key  = isset( $event['dedupe_key'] ) && is_string( $event['dedupe_key'] ) ? $event['dedupe_key'] : '';
		if ( ! isset( $event['schema'] ) || self::SCHEMA !== $event['schema'] || 1 !== preg_match( '/^hub:[a-z_]+:[0-9]+:[0-9a-f]{16}$/', $key ) || 1 !== preg_match( '/^[a-z_]{1,32}$/', $type ) ) {
			return new WP_Error( 'rw_event_invalid', 'Not a maint.event/v1 event.', array( 'status' => 400 ) );
		}
		if ( ! isset( self::TYPES[ $type ] ) && self::STILL_DOWN !== $type ) {
			// N2: a well-formed event of a type this portal does not file. The
			// hub holds it (it is not dead) until a portal that files it is installed.
			return new WP_Error( 'rw_event_type_unsupported', 'This portal does not file this event type.', array( 'status' => 400, 'supported_types' => self::capabilities()['types'] ) );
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
		if ( 'vuln_found' === $type || 'vuln_needs_review' === $type ) {
			$meta = self::vuln_meta( $meta, $event, $host, $type );
		}
		$previous = self::previous_item( $type, $event );
		$recur    = self::recurrence_note( $event, $previous );
		$item = call_user_func(
			$create,
			array(
				'title'            => false !== strpos( $meta[0], '%s' ) ? sprintf( $meta[0], $host ) : $meta[0],
				'description'      => $recur . self::describe( $type, $event, (string) $site->site_url ),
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
					'previous_item'   => $previous,
				)
			);
		}

		$out = array(
			'received'  => true,
			'filed'     => true,
			'reference' => 'RW-' . (int) $item['item_id'],
			'duplicate' => empty( $item['created'] ),
		);
		if ( $previous > 0 ) {
			$out['previous_reference'] = 'RW-' . $previous;
		}

		return $out;
	}

	/**
	 * The Flow item of the previous occurrence of a returning vulnerability
	 * (H2, H3). Only a key for the same event type and the same portal site is
	 * looked up, so an event can never link to another site's incident.
	 *
	 * @param string              $type  Event type.
	 * @param array<string,mixed> $event Event.
	 * @return int Item id, or 0.
	 */
	public static function previous_item( $type, array $event ) {
		$d    = isset( $event['details'] ) && is_array( $event['details'] ) ? $event['details'] : array();
		$prev = isset( $d['previous_dedupe_key'] ) && is_string( $d['previous_dedupe_key'] ) ? $d['previous_dedupe_key'] : '';
		$site = isset( $event['portal_site_id'] ) ? (int) $event['portal_site_id'] : 0;
		if ( ! in_array( $type, array( 'vuln_found', 'vuln_needs_review' ), true ) || '' === $prev || $site <= 0 || 1 !== preg_match( '/^hub:' . $type . ':' . $site . ':[0-9a-f]{16}$/', $prev ) || ( isset( $event['dedupe_key'] ) && $prev === $event['dedupe_key'] ) ) {
			return 0;
		}
		$find = apply_filters( 'rw_portal_support_find_item', 'RWF_Intake::find_by_dedupe_key' );
		if ( ! is_callable( $find ) ) {
			return 0;
		}

		return max( 0, (int) call_user_func( $find, $prev ) );
	}

	/**
	 * First lines of the description for a returning vulnerability.
	 *
	 * @param array<string,mixed> $event    Event.
	 * @param int                 $previous Previous item id, or 0.
	 * @return string
	 */
	private static function recurrence_note( array $event, $previous ) {
		$d          = isset( $event['details'] ) && is_array( $event['details'] ) ? $event['details'] : array();
		$occurrence = isset( $d['occurrence'] ) && is_numeric( $d['occurrence'] ) ? (int) $d['occurrence'] : 1;
		if ( $occurrence < 2 ) {
			return '';
		}

		return 'This vulnerability came back after it had been resolved (occurrence ' . $occurrence . ').' . ( $previous > 0 ? ' Previous incident: RW-' . (int) $previous . '.' : '' ) . "\n\n";
	}

	/**
	 * vuln_found: name the component in the title, so findings on one site
	 * are told apart, and file CVSS 9.0 and above as critical.
	 *
	 * @param array{0:string,1:string,2:string} $meta  Title format, priority, item type.
	 * @param array<string,mixed>               $event Event.
	 * @param string                            $host  Site host.
	 * @param string                            $type  vuln_found or vuln_needs_review.
	 * @return array{0:string,1:string,2:string}
	 */
	public static function vuln_meta( array $meta, array $event, $host, $type = 'vuln_found' ) {
		$d         = isset( $event['details'] ) && is_array( $event['details'] ) ? $event['details'] : array();
		$component = isset( $d['component'] ) && is_scalar( $d['component'] ) ? self::visible_text( (string) $d['component'] ) : '';
		$lead      = 'vuln_needs_review' === $type ? 'Vulnerability needs review in ' : 'Security vulnerability in ';
		if ( '' !== $component ) {
			$meta[0] = substr( $lead . $component . ': ' . $host, 0, 200 );
		} else {
			$meta[0] = sprintf( $meta[0], $host );
		}
		// H3: an unscored finding is never raised to critical on a guess.
		if ( 'vuln_found' === $type && isset( $d['cvss'] ) && is_numeric( $d['cvss'] ) && (float) $d['cvss'] >= 9.0 ) {
			$meta[1] = 'critical';
		}

		return $meta;
	}

	/**
	 * Plain text that keeps "<=" . sanitize_text_field() would otherwise
	 * treat it as an unclosed tag and drop the rest of a vulnerability title.
	 *
	 * @param string $text Raw text.
	 * @return string
	 */
	public static function visible_text( $text ) {
		$text = str_replace( '<=', '%%RWLE%%', (string) $text );
		$text = sanitize_text_field( $text );

		return str_replace( '%%RWLE%%', '<=', $text );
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
		$when = isset( $event['occurred_at'] ) && is_scalar( $event['occurred_at'] ) ? self::visible_text( (string) $event['occurred_at'] ) : '';
		$val  = static function ( $key ) use ( $d ) {
			return isset( $d[ $key ] ) && is_scalar( $d[ $key ] ) ? self::visible_text( (string) $d[ $key ] ) : 'unknown';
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
			case 'restore_drill_failed':
				$text = 'The monthly restore test of the latest offsite backup failed: ' . $val( 'reason' ) . ' (drill ' . $val( 'drill_job' ) . '). The backup may not be usable; check the backup and run the drill again.';
				break;
			case 'vuln_found':
				$fix    = $val( 'fixed_in' );
				$rating = isset( $d['rating'] ) && is_scalar( $d['rating'] ) ? self::visible_text( (string) $d['rating'] ) : '';
				// "≤" survives kses, plain-text mail and HTML alike; "<=" is stored as "&lt;=".
				$text   = 'A known vulnerability affects ' . $val( 'component' ) . ': ' . str_replace( '<=', '≤', $val( 'title' ) ) . ' (CVSS ' . $val( 'cvss' ) . ( '' !== $rating ? ' ' . $rating : '' ) . ( 'unknown' !== $val( 'cve' ) && '' !== $val( 'cve' ) ? ', ' . $val( 'cve' ) : '' ) . '). '
					. ( 'unknown' !== $fix && '' !== $fix ? 'Update to ' . $fix . ' or later.' : 'No fixed version yet: consider disabling or replacing it.' )
					. "
Vulnerability data: Wordfence Intelligence.";
				break;
			case 'vuln_needs_review':
				$fix  = $val( 'fixed_in' );
				$text = 'A known vulnerability affects ' . $val( 'component' ) . ': ' . str_replace( '<=', '≤', $val( 'title' ) ) . ( 'unknown' !== $val( 'cve' ) && '' !== $val( 'cve' ) ? ' (' . $val( 'cve' ) . ')' : '' ) . '. '
					. 'It has no CVSS score yet, so its severity is not known. Review it and decide how urgent it is; it has not been treated as critical or as safe. '
					. ( 'unknown' !== $fix && '' !== $fix ? 'Update to ' . $fix . ' or later.' : 'No fixed version yet: consider disabling or replacing it.' )
					. "\nVulnerability data: Wordfence Intelligence.";
				break;
			case 'hub_lost_contact':
			default:
				$text = 'The maintenance hub has not synced with this website for over 2 days (last sync ' . $val( 'last_synced_at' ) . '). Check the maintenance connection.';
		}

		return $text . "\n\nWebsite: " . esc_url_raw( $url ) . "\nNoticed: " . $when . "\nSource: ReactWoo maintenance hub (automatic).";
	}
}
