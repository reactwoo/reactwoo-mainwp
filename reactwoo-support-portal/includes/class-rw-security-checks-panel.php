<?php
/**
 * My Account → Maintenance → "Security checks" panel.
 *
 * Shows the last native configuration check in plain language, the schedule
 * and next run, an opt-in with cadence (capped by the plan), "Run check now"
 * where the plan includes it, and why checks are not running when they are
 * not. Customer wording never names the maintenance hub or any vendor, and
 * says "we" rather than a brand so agency-branded accounts read correctly.
 *
 * These are three configuration checks, not a malware scan; the copy says so.
 *
 * Hidden entirely unless security assessments are switched on
 * (rw_security_assessments_enabled).
 *
 * @package ReactWoo_Support_Portal
 */

defined( 'ABSPATH' ) || exit;

/**
 * Customer panel for native security checks.
 */
class RW_Security_Checks_Panel {

	const SAVE_ACTION = 'security_checks_save';
	const RUN_ACTION  = 'security_checks_run';

	/** Plain-language controls: title, then what pass / fail / unknown mean. */
	const CONTROLS = array(
		'wp.debug_display_policy' => array(
			'title'   => 'Error messages hidden from visitors',
			'pass'    => 'Error messages are not shown to visitors.',
			'fail'    => 'Error messages can be shown to visitors, which can reveal details about how the site is built. We recommend hiding them on a live site.',
			'unknown' => 'We could not confirm this setting.',
		),
		'wp.file_edit_policy'     => array(
			'title'   => 'Code editing in the dashboard',
			'pass'    => 'Theme and plugin code cannot be edited from the WordPress dashboard.',
			'fail'    => 'Theme and plugin code can be edited from the WordPress dashboard. If an administrator account were misused, this would allow the site\'s code to be changed. We recommend switching it off.',
			'unknown' => 'We could not confirm this setting.',
		),
		'wp.admin_https_policy'   => array(
			'title'   => 'Secure connection for the dashboard',
			'pass'    => 'WordPress always uses a secure (HTTPS) connection for logins and the dashboard.',
			'fail'    => 'WordPress does not insist on a secure (HTTPS) connection for logins and the dashboard. We recommend requiring it.',
			'unknown' => 'We could not confirm this setting.',
		),
	);

	/** Why checks are not running, in plain language. */
	const REASONS = array(
		'not_opted_in'                => 'Security checks are switched off for this website.',
		'plan_excludes_assessments'   => 'Security checks are not included in this website\'s plan.',
		'plan_excludes_customer_runs' => 'Running a check on demand is included in the Standard and Business plans.',
		'connector_blocked'           => 'The connector plugin on this website is not allowing security checks at the moment.',
		'connector_not_enabled'       => 'Security checks are switched off in the connector plugin on this website.',
		'subscription_inactive'       => 'This website\'s plan is not active.',
		'not_entitled'                => 'This website\'s plan is not active.',
	);

	const CADENCE_LABELS = array(
		'monthly' => 'Monthly',
		'weekly'  => 'Weekly',
		'daily'   => 'Daily',
	);

	/**
	 * @return bool
	 */
	public static function available() {
		return class_exists( 'RW_Security_Assessments' ) && RW_Security_Assessments::enabled();
	}

	/**
	 * Everything the panel shows, without HTML.
	 *
	 * @param object $site    Managed site (owned by the viewer).
	 * @param int    $now     Time.
	 * @return array<string,mixed>
	 */
	public static function view_model( $site, $now = 0 ) {
		$now      = $now > 0 ? (int) $now : time();
		$site_id  = (int) $site->id;
		$settings = RW_Security_Assessments::settings( $site_id );
		$inputs   = RW_Security_Assessments::panel_inputs( $site_id, $now );
		$cap      = RW_Security_Assessment_Policy::cadence_cap( $inputs['plan'] );
		$enabled  = ! empty( $settings['enabled'] );
		$cadence  = isset( $settings['cadence'] ) ? (string) $settings['cadence'] : 'off';

		$options = array();
		if ( 'off' !== $cap ) {
			$max = RW_Security_Assessment_Policy::CADENCES[ $cap ];
			foreach ( self::CADENCE_LABELS as $key => $label ) {
				// A shorter interval is a higher cadence; offer only up to the cap.
				if ( RW_Security_Assessment_Policy::CADENCES[ $key ] >= $max ) {
					$options[ $key ] = $label;
				}
			}
		}

		$history = RW_Security_Assessments::history( $site_id, 5, true );
		$last    = null;
		$pending = false;
		foreach ( $history as $run ) {
			if ( in_array( $run['status'], array( 'queued', 'running', 'retrying' ), true ) ) {
				$pending = true;
				continue;
			}
			if ( 'succeeded' === $run['status'] && null === $last ) {
				$last = $run;
			}
		}

		$checks = array();
		if ( null !== $last ) {
			foreach ( (array) $last['checks'] as $c ) {
				$id = isset( $c['control_id'] ) ? (string) $c['control_id'] : '';
				if ( ! isset( self::CONTROLS[ $id ] ) ) {
					continue;
				}
				$state    = in_array( $c['state'], array( 'pass', 'fail' ), true ) ? (string) $c['state'] : 'unknown';
				$checks[] = array(
					'title' => self::CONTROLS[ $id ]['title'],
					'state' => $state,
					'label' => 'pass' === $state ? 'OK' : ( 'fail' === $state ? 'Needs attention' : 'Not checked' ),
					'copy'  => self::CONTROLS[ $id ][ $state ],
				);
			}
		}

		$blocked = array();
		if ( $enabled ) {
			$from_runner = isset( $settings['paused_reason'] ) && '' !== (string) $settings['paused_reason'] ? explode( ',', (string) $settings['paused_reason'] ) : array();
			$blocked     = self::reasons( array_merge( $inputs['schedule']['reasons'], $from_runner ) );
		}

		$run_ok     = $enabled && ! empty( $inputs['customer']['ok'] ) && $inputs['rate_ok'] && ! $pending;
		$run_reason = '';
		if ( ! $run_ok ) {
			if ( ! $enabled ) {
				$run_reason = '';
			} elseif ( $pending ) {
				$run_reason = 'A check is in progress. The result appears here when it is ready.';
			} elseif ( empty( $inputs['customer']['ok'] ) ) {
				// Say only what the "not running" box above does not already say.
				$why        = array_values( array_diff( self::reasons( $inputs['customer']['reasons'] ), $blocked ) );
				$run_reason = array() === $why ? '' : $why[0];
			} else {
				$run_reason = 'A check was run recently. You can run another later.';
			}
		}

		return array(
			'site_id'       => $site_id,
			'included'      => 'off' !== $cap,
			'enabled'       => $enabled,
			'cadence'       => $enabled ? $cadence : 'off',
			'options'       => $options,
			'next_run'      => $enabled && 'off' !== $cadence && ! empty( $settings['next_due_at'] ) && array() === $blocked ? self::when( (string) $settings['next_due_at'] ) : '',
			'pending'       => $pending,
			'last_checked'  => null !== $last ? self::when( (string) ( $last['observed_at'] ? $last['observed_at'] : $last['finished_at'] ) ) : '',
			'checks'        => $checks,
			'attention'     => count( array_filter( $checks, static function ( $c ) {
				return 'fail' === $c['state'];
			} ) ),
			'blocked'       => $blocked,
			'can_run'       => $run_ok,
			'run_offered'   => $enabled && in_array( $inputs['plan'], RW_Security_Assessment_Policy::CUSTOMER_RUN_PLANS, true ),
			'run_reason'    => $run_reason,
		);
	}

	/**
	 * Plain-language reasons, de-duplicated, unknown codes folded into one line.
	 *
	 * @param array<int,string> $codes Reason codes.
	 * @return array<int,string>
	 */
	public static function reasons( array $codes ) {
		$out = array();
		foreach ( $codes as $code ) {
			$code = sanitize_key( (string) $code );
			if ( '' === $code ) {
				continue;
			}
			$out[] = isset( self::REASONS[ $code ] ) ? self::REASONS[ $code ] : 'Security checks are paused for this website while we look into it.';
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * @param string $utc Y-m-d H:i:s (UTC) or ISO 8601.
	 * @return string
	 */
	private static function when( $utc ) {
		$ts = (int) strtotime( str_replace( array( 'T', 'Z' ), array( ' ', '' ), $utc ) . ' UTC' );
		if ( $ts <= 0 ) {
			return '';
		}

		return function_exists( 'wp_date' ) ? (string) wp_date( 'j F Y, H:i', $ts ) : gmdate( 'j F Y, H:i', $ts ) . ' UTC';
	}

	/**
	 * Render the panel for a site the viewer owns.
	 *
	 * @param object $site Managed site.
	 * @return void
	 */
	public static function render( $site ) {
		if ( ! self::available() || ! is_object( $site ) || empty( $site->id ) ) {
			return;
		}
		$m   = self::view_model( $site );
		$sid = (string) (int) $m['site_id'];

		echo '<article class="rw-maint-panel rw-maint-panel--paper rw-maint-security-checks" id="rw-maint-security-checks" aria-labelledby="rw-security-checks-title-' . esc_attr( $sid ) . '">';
		echo '<h3 id="rw-security-checks-title-' . esc_attr( $sid ) . '">Security checks</h3>';

		if ( ! $m['included'] ) {
			echo '<p class="rw-maint-panel-copy">Regular security checks are not included in this website\'s plan.</p>';
			echo '</article>';
			return;
		}

		echo '<p class="rw-maint-panel-copy">We check three WordPress settings that commonly weaken a site\'s security. This is a configuration check, not a malware scan.</p>';

		if ( $m['enabled'] && array() !== $m['blocked'] ) {
			echo '<div class="rw-maint-security-blocked" role="status"><p><strong>Checks are not running.</strong></p><ul>';
			foreach ( $m['blocked'] as $line ) {
				echo '<li>' . esc_html( $line ) . '</li>';
			}
			echo '</ul></div>';
		}

		if ( array() !== $m['checks'] ) {
			echo '<p class="rw-maint-helper">Last checked ' . esc_html( $m['last_checked'] ) . ( $m['attention'] > 0 ? ' · ' . esc_html( (string) $m['attention'] ) . ' ' . ( 1 === $m['attention'] ? 'setting needs' : 'settings need' ) . ' attention' : ' · all settings OK' ) . '</p>';
			echo '<ul class="rw-maint-security-list">';
			foreach ( $m['checks'] as $c ) {
				$pill = 'pass' === $c['state'] ? 'good' : ( 'fail' === $c['state'] ? 'attention' : 'muted' );
				echo '<li class="rw-maint-security-item">';
				echo '<div class="rw-maint-security-head"><span class="rw-maint-security-title">' . esc_html( $c['title'] ) . '</span>';
				echo '<span class="rw-maint-pill rw-maint-pill--' . esc_attr( $pill ) . '">' . esc_html( $c['label'] ) . '</span></div>';
				echo '<p>' . esc_html( $c['copy'] ) . '</p>';
				echo '</li>';
			}
			echo '</ul>';
		} elseif ( $m['pending'] ) {
			echo '<p class="rw-maint-helper" role="status">The first check is in progress. The result appears here when it is ready.</p>';
		} elseif ( $m['enabled'] ) {
			echo '<p class="rw-maint-helper">No check has completed yet.</p>';
		}

		echo '<form class="rw-maint-form rw-maint-security-form" method="post">';
		RW_Portal_Account::action_fields();
		echo '<input type="hidden" name="rw_portal_action" value="' . esc_attr( self::SAVE_ACTION ) . '" />';
		echo '<input type="hidden" name="site_id" value="' . esc_attr( $sid ) . '" />';
		echo '<label class="rw-maint-check"><input type="checkbox" name="security_checks_enabled" value="1" ' . checked( $m['enabled'], true, false ) . ' /> Run security checks on this website</label>';
		if ( count( $m['options'] ) > 1 ) {
			echo '<label for="rw-security-cadence-' . esc_attr( $sid ) . '">How often</label>';
			echo '<select id="rw-security-cadence-' . esc_attr( $sid ) . '" name="security_checks_cadence">';
			$selected = isset( $m['options'][ $m['cadence'] ] ) ? $m['cadence'] : (string) array_key_first( $m['options'] );
			foreach ( $m['options'] as $key => $label ) {
				echo '<option value="' . esc_attr( $key ) . '" ' . selected( $selected, $key, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select>';
		} else {
			$only = (string) array_key_first( $m['options'] );
			echo '<input type="hidden" name="security_checks_cadence" value="' . esc_attr( $only ) . '" />';
			echo '<p class="rw-maint-helper">Checks run ' . esc_html( strtolower( (string) $m['options'][ $only ] ) ) . ' on this plan.</p>';
		}
		if ( '' !== $m['next_run'] ) {
			echo '<p class="rw-maint-helper">Next check: ' . esc_html( $m['next_run'] ) . '</p>';
		}
		echo '<button type="submit" class="rw-maint-button">Save</button>';
		echo '</form>';

		if ( $m['run_offered'] ) {
			echo '<form class="rw-maint-form rw-maint-security-run" method="post">';
			RW_Portal_Account::action_fields();
			echo '<input type="hidden" name="rw_portal_action" value="' . esc_attr( self::RUN_ACTION ) . '" />';
			echo '<input type="hidden" name="site_id" value="' . esc_attr( $sid ) . '" />';
			$describe = '' !== $m['run_reason'] ? ' aria-describedby="rw-security-run-why-' . esc_attr( $sid ) . '"' : '';
			echo '<button type="submit" class="rw-maint-button-secondary"' . ( $m['can_run'] ? '' : ' disabled' ) . $describe . '>Run check now</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
			if ( '' !== $m['run_reason'] ) {
				echo '<p class="rw-maint-helper" id="rw-security-run-why-' . esc_attr( $sid ) . '">' . esc_html( $m['run_reason'] ) . '</p>';
			}
			echo '</form>';
		}

		echo '</article>';
	}

	/**
	 * Save the opt-in and cadence. Nonce, action token and ownership are
	 * already checked by RW_Portal_Account::handle_actions(); the runner
	 * checks ownership again against the stored site.
	 *
	 * @param int $user_id Customer.
	 * @return array{type:string,message:string}
	 */
	public static function handle_save( $user_id ) {
		$site_id = isset( $_POST['site_id'] ) ? absint( wp_unslash( $_POST['site_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by the caller.
		$enabled = ! empty( $_POST['security_checks_enabled'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by the caller.
		$cadence = isset( $_POST['security_checks_cadence'] ) ? sanitize_key( wp_unslash( $_POST['security_checks_cadence'] ) ) : 'off'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by the caller.
		if ( ! self::available() ) {
			return array( 'type' => 'error', 'message' => 'Security checks are not available yet.' );
		}
		$saved = RW_Security_Assessments::configure( $site_id, $enabled, $cadence, array( 'user_id' => (int) $user_id ) );
		if ( is_wp_error( $saved ) ) {
			return array( 'type' => 'error', 'message' => $saved->get_error_message() );
		}
		if ( ! $enabled ) {
			return array( 'type' => 'success', 'message' => 'Security checks are switched off for this website.' );
		}
		$label = isset( self::CADENCE_LABELS[ $saved['cadence'] ] ) ? strtolower( self::CADENCE_LABELS[ $saved['cadence'] ] ) : '';
		$note  = $saved['cadence'] !== $cadence && '' !== $label ? ' Your plan allows checks ' . $label . ', so that is the schedule we have set.' : '';

		return array( 'type' => 'success', 'message' => 'Security checks are on' . ( '' !== $label ? ' and will run ' . $label : '' ) . '.' . $note );
	}

	/**
	 * Start a check now.
	 *
	 * @param int $user_id Customer.
	 * @return array{type:string,message:string}
	 */
	public static function handle_run( $user_id ) {
		$site_id = isset( $_POST['site_id'] ) ? absint( wp_unslash( $_POST['site_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by the caller.
		if ( ! self::available() ) {
			return array( 'type' => 'error', 'message' => 'Security checks are not available yet.' );
		}
		$run = RW_Security_Assessments::request_run( $site_id, array( 'user_id' => (int) $user_id ) );
		if ( is_wp_error( $run ) ) {
			$data    = $run->get_error_data();
			$reasons = is_array( $data ) && isset( $data['reasons'] ) ? self::reasons( (array) $data['reasons'] ) : array();

			return array( 'type' => 'error', 'message' => array() !== $reasons ? $reasons[0] : $run->get_error_message() );
		}

		return array( 'type' => 'success', 'message' => 'The check has started. The result appears in Security checks within a few minutes.' );
	}
}
