<?php
/**
 * Dormant: what a new customer sees and can do while their website is being
 * reconnected to their account (ChatGPT's UX, MainWP #114).
 *
 * The plugin does not load this file. Its callers do nothing without it.
 *
 * While a website is in this journey its account page shows only this, never
 * the dashboard: that would show what was measured for the earlier customer.
 * For the same reason no other action on the site is taken from the account.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Site_Reconnect {
	const ACTION  = 'start_reconnect';
	const CONFIRM = 'rw_reconnect';

	/** Account actions that remain open during the journey. */
	const OPEN_ACTIONS = array( self::ACTION, 'request_support', 'save_branding', 'reset_branding' );

	/**
	 * Where a site is in the journey.
	 *
	 * @param object $site Managed site.
	 * @return string ''        not in it
	 *                needed    retired, nothing started
	 *                pending   a new record exists; the website has not paired
	 *                switching paired, moving over
	 *                held      stopped for staff
	 *                done      this is the new record, connected
	 *                unknown   cannot be read
	 */
	public static function state( $site ) {
		$pair = RW_Site_Replacement::find( (int) $site->id );
		if ( false === $pair ) {
			return 'unknown';
		}
		if ( is_array( $pair ) ) {
			if ( 'complete' !== $pair['state'] ) {
				return $pair['state'];
			}
			if ( (int) $site->id === $pair['old'] ) {
				return ''; // Finished with; its replacement speaks for the website.
			}
		}
		if ( 'disconnected' === (string) $site->status ) {
			return '';
		}
		$retired = RW_Authority_Publisher::site_retired( (int) $site->id );
		if ( null === $retired ) {
			return 'unknown';
		}

		return $retired ? 'needed' : ( is_array( $pair ) ? 'done' : '' );
	}

	/**
	 * Whether an account action on a site must wait.
	 *
	 * @param object|null $site   Managed site.
	 * @param string      $action Action.
	 * @return bool
	 */
	public static function blocks( $site, $action ) {
		return is_object( $site ) && ! in_array( $action, self::OPEN_ACTIONS, true ) && ! in_array( self::state( $site ), array( '', 'done' ), true );
	}

	/**
	 * What to show for a plan's websites: the first one in the journey.
	 *
	 * @param object[] $sites       Sites on the plan.
	 * @param object   $user        Signed-in customer.
	 * @param bool     $can_connect Whether the plan allows connecting.
	 * @param string   $message     Why not, when it does not.
	 * @return array<string,mixed>|null
	 */
	public static function view( array $sites, $user, $can_connect, $message ) {
		$done = null;
		foreach ( $sites as $site ) {
			$state = self::state( $site );
			if ( '' === $state ) {
				continue;
			}
			if ( 'done' === $state ) {
				$done = $done ? $done : self::model( $site, $state, $user, $can_connect, $message );
				continue;
			}

			return self::model( $site, $state, $user, $can_connect, $message );
		}
		/** Security monitoring has been activated, so there is nothing left to say. */
		return $done && ! apply_filters( 'rw_portal_security_monitoring_active', false, $done['site_id'] ) ? $done : null;
	}

	/**
	 * @param object $site        Site.
	 * @param string $state       state().
	 * @param object $user        Customer.
	 * @param bool   $can_connect Plan allows connecting.
	 * @param string $message     Why not.
	 * @return array<string,mixed>
	 */
	private static function model( $site, $state, $user, $can_connect, $message ) {
		$host = (string) wp_parse_url( (string) $site->site_url, PHP_URL_HOST );
		$host = '' !== $host ? $host : 'your website';
		$pair = RW_Site_Replacement::find( (int) $site->id );
		$old  = is_array( $pair ) && 'done' !== $state ? $pair['old'] : (int) $site->id;
		$asked = isset( $_GET[ self::CONFIRM ] ) ? absint( wp_unslash( $_GET[ self::CONFIRM ] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view.
		if ( 'needed' === $state && $asked === $old ) {
			$state = 'confirm';
		}
		$url  = RW_Portal_Account::maintenance_url( (int) $site->subscription_id );
		$copy = array(
			'needed'    => array( 'Security monitoring paused', 'attention', 'Reconnect ' . $host, 'This website needs to be reconnected before security monitoring can resume. Connect it to your current account to start a new security history.' ),
			'confirm'   => array( 'Security monitoring paused', 'attention', 'Connect ' . $host . ' to your account', 'You’ll approve the connection in WordPress, then come back here. This starts a new history for your account.' ),
			'pending'   => array( 'Not finished', 'attention', 'Finish reconnecting ' . $host, 'The connection was started but didn’t finish.' ),
			'switching' => array( 'Connecting', 'unknown', 'We’re connecting ' . $host, 'WordPress has approved the connection and we’re finishing the setup. We’ll keep trying, so you don’t need to stay on this page.' ),
			'held'      => array( 'Needs our help', 'attention', 'We couldn’t finish connecting ' . $host, 'Our team needs to check this before it can continue. Contact support and we’ll help you finish.' ),
			'unknown'   => array( 'Status unavailable', 'unknown', 'We can’t show ' . $host . ' right now', 'We couldn’t verify your account. Try again or contact support.' ),
			'done'      => array( 'Connected', 'good', 'Site connected', 'Security monitoring is not active yet. The rest of your maintenance plan is running.' ),
		);
		list( $label, $tone, $title, $text ) = $copy[ $state ];
		$button = array(
			'needed'    => 'Reconnect site',
			'confirm'   => 'Continue to WordPress',
			'pending'   => 'Continue to WordPress',
			'switching' => 'Try again now',
		);
		$acts = isset( $button[ $state ] );
		if ( $acts && ! $can_connect ) {
			$acts = false;
			$text = '' !== (string) $message ? (string) $message : 'This plan is not active, so website connection is paused.';
		}

		return array(
			'state'       => $state,
			'site_id'     => (int) $site->id,
			'old_site_id' => $old,
			'host'        => $host,
			'account'     => is_object( $user ) && isset( $user->user_email ) ? (string) $user->user_email : '',
			'label'       => $label,
			'tone'        => $tone,
			'title'       => $title,
			'text'        => $text,
			'button'      => $acts ? $button[ $state ] : '',
			'confirm_url' => 'needed' === $state ? add_query_arg( self::CONFIRM, $old, $url ) . '#rw-maint-reconnect' : '',
			'back_url'    => $url,
			'problem'     => 'pending' === $state && ! empty( $site->connection_error_message ) ? trim( str_replace( array( 'Try Connect WordPress again in a few minutes.', 'Try Connect WordPress again.' ), '', (string) $site->connection_error_message ) ) : '', // That button is not on this screen.
			// Only what the hub does by itself carries on meanwhile.
			'running'     => in_array( $state, array( 'needed', 'pending' ), true ) ? 'Uptime checks' : '',
			'paused'      => in_array( $state, array( 'needed', 'pending', 'switching', 'held' ), true ) ? 'Security monitoring, and backups, updates and checks you start from this page' : '',
			'whole_page'  => 'done' !== $state,
		);
	}

	/**
	 * The customer pressed the button.
	 *
	 * @param int         $user_id Customer.
	 * @param object|null $site    The site posted, already checked to be theirs.
	 * @return string Message to show. Nothing is returned when WordPress is next.
	 */
	public static function handle( $user_id, $site ) {
		$state = is_object( $site ) ? self::state( $site ) : '';
		if ( '' === $state || 'done' === $state ) {
			return 'This website doesn’t need to be reconnected.';
		}
		$pair = RW_Site_Replacement::find( (int) $site->id );
		if ( 'unknown' === $state || false === $pair ) {
			return 'We couldn’t verify your account. Try again or contact support.';
		}
		if ( 'held' === $state ) {
			return 'Our team needs to check this connection. Contact support and we’ll help you finish.';
		}
		if ( 'switching' === $state ) {
			$r = RW_Site_Switch::begin( $pair['new'], '' );
			return is_wp_error( $r ) ? $r->get_error_message() : 'Your website is connected.';
		}
		$new = RW_Site_Replacement::prepare( (int) $user_id, is_array( $pair ) ? $pair['old'] : (int) $site->id );
		if ( is_wp_error( $new ) ) {
			return $new->get_error_message();
		}
		$r = RW_Connection_Orchestrator::start( (int) $user_id, (int) $site->subscription_id, (string) $site->site_url, $new );

		return is_wp_error( $r ) ? $r->get_error_message() : '';
	}
}
