<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Portal_Settings {
	const OPTION_URL    = 'rw_portal_maint_url';
	const OPTION_SECRET = 'rw_portal_maint_secret';
	const OPTION_STALE_HOURS = 'rw_portal_stale_hours';
	const OPTION_ENROLL_STRICT = 'rw_portal_enforce_site_url';
	const OPTION_REMOTE_PAUSED = 'rw_portal_remote_actions_paused';

	/**
	 * Global kill switch for remote actions that change customer sites
	 * (connector writes and bridge actions such as backup, updates and scans).
	 * Reads, health checks, heartbeats and protective actions keep working.
	 * define( 'RW_PORTAL_REMOTE_ACTIONS_PAUSED', true ) forces it on.
	 *
	 * @return bool
	 */
	public static function remote_actions_paused() {
		if ( defined( 'RW_PORTAL_REMOTE_ACTIONS_PAUSED' ) && RW_PORTAL_REMOTE_ACTIONS_PAUSED ) {
			return true;
		}

		return 1 === (int) get_option( self::OPTION_REMOTE_PAUSED, 0 );
	}

	/**
	 * @return WP_Error
	 */
	public static function paused_error() {
		return new WP_Error( 'rw_remote_actions_paused', 'Remote actions are paused by ReactWoo. Your website is not affected. Please try again later.', array( 'status' => 503 ) );
	}

	public static function register() {
		if ( ! is_admin() ) {
			return;
		}

		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'wp_ajax_rw_portal_test_connection', array( __CLASS__, 'ajax_test_connection' ) );
	}

	/**
	 * AJAX: test connection to the maintenance hub. Requires saved URL and secret (uses current form is not submitted yet).
	 */
	public static function ajax_test_connection() {
		check_ajax_referer( 'rw_portal_test_connection', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden.', 'reactwoo-support-portal' ) ), 403 );
		}
		$result = RW_Maint_Client::test_connection();
		if ( is_wp_error( $result ) ) {
			$msg = $result->get_error_message();
			$data = $result->get_error_data();
			if ( is_array( $data ) && isset( $data['status'] ) && (int) $data['status'] === 401 ) {
				$msg = __( 'Connection refused. The shared secret does not match the one in MainWP Bridge. Generate in the bridge and paste the same value here.', 'reactwoo-support-portal' );
			} elseif ( $result->get_error_code() === 'rw_maint_url_missing' ) {
				$msg = __( 'Maintenance hub URL is not set. Enter the URL above and save.', 'reactwoo-support-portal' );
			} elseif ( $result->get_error_code() === 'rw_maint_secret_missing' ) {
				$msg = __( 'Shared secret is not set. Paste the secret from MainWP Bridge and save.', 'reactwoo-support-portal' );
			}
			wp_send_json_error( array( 'message' => $msg ) );
		}
		wp_send_json_success( array( 'message' => __( 'Connection successful. Shared secret is correct.', 'reactwoo-support-portal' ) ) );
	}

	public static function add_menu() {
		add_submenu_page(
			RW_Portal_Admin_Menu::PARENT_SLUG,
			__( 'ReactWoo Portal Settings', 'reactwoo-support-portal' ),
			__( 'Settings', 'reactwoo-support-portal' ),
			'manage_options',
			'rw-portal-settings',
			array( __CLASS__, 'render' )
		);
	}

	public static function register_settings() {
		register_setting(
			'rw_portal_settings',
			self::OPTION_URL,
			array(
				'type'              => 'string',
				'sanitize_callback' => 'esc_url_raw',
				'default'           => '',
			)
		);

		register_setting(
			'rw_portal_settings',
			self::OPTION_SECRET,
			array(
				'type'              => 'string',
				'sanitize_callback' => array( __CLASS__, 'sanitize_secret' ),
				'default'           => '',
			)
		);

		add_settings_section(
			'rw_portal_maint_section',
			'Maintenance Hub Connection',
			array( __CLASS__, 'render_section' ),
			'rw-portal-settings'
		);

		add_settings_field(
			self::OPTION_URL,
			'Maintenance Hub URL',
			array( __CLASS__, 'render_url_field' ),
			'rw-portal-settings',
			'rw_portal_maint_section'
		);

		add_settings_field(
			self::OPTION_SECRET,
			'Shared Secret',
			array( __CLASS__, 'render_secret_field' ),
			'rw-portal-settings',
			'rw_portal_maint_section'
		);

		register_setting(
			'rw_portal_settings',
			self::OPTION_ENROLL_STRICT,
			array(
				'type'              => 'integer',
				'sanitize_callback' => array( __CLASS__, 'sanitize_flag' ),
				'default'           => 0,
			)
		);

		add_settings_field(
			self::OPTION_ENROLL_STRICT,
			'Require Site URL Match',
			array( __CLASS__, 'render_enroll_strict_field' ),
			'rw-portal-settings',
			'rw_portal_maint_section'
		);

		register_setting(
			'rw_portal_settings',
			self::OPTION_STALE_HOURS,
			array(
				'type'              => 'integer',
				'sanitize_callback' => array( __CLASS__, 'sanitize_stale_hours' ),
				'default'           => 24,
			)
		);

		add_settings_field(
			self::OPTION_STALE_HOURS,
			'Stale Heartbeat Threshold (hours)',
			array( __CLASS__, 'render_stale_hours_field' ),
			'rw-portal-settings',
			'rw_portal_maint_section'
		);

		register_setting(
			'rw_portal_settings',
			self::OPTION_REMOTE_PAUSED,
			array(
				'type'              => 'integer',
				'sanitize_callback' => array( __CLASS__, 'sanitize_remote_paused' ),
				'default'           => 0,
			)
		);

		add_settings_field(
			self::OPTION_REMOTE_PAUSED,
			'Pause Remote Actions',
			array( __CLASS__, 'render_remote_paused_field' ),
			'rw-portal-settings',
			'rw_portal_maint_section'
		);
	}

	public static function render_remote_paused_field() {
		$forced = defined( 'RW_PORTAL_REMOTE_ACTIONS_PAUSED' ) && RW_PORTAL_REMOTE_ACTIONS_PAUSED;
		printf(
			'<label><input type="checkbox" name="%s" value="1" %s %s /> Pause every action that changes customer sites</label>',
			esc_attr( self::OPTION_REMOTE_PAUSED ),
			checked( true, self::remote_actions_paused(), false ),
			$forced ? 'disabled' : ''
		);
		echo '<p class="description">Emergency stop for backups, updates, security scans, component installs and new connections. Heartbeats, status checks, suspend and disconnect keep working. Customers see a message that actions are paused.';
		if ( $forced ) {
			echo ' <strong>Forced on by RW_PORTAL_REMOTE_ACTIONS_PAUSED in wp-config.php.</strong>';
		}
		echo '</p>';
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		?>
		<div class="wrap">
			<h1>ReactWoo Portal Settings</h1>
			<form method="post" action="options.php">
				<?php
				settings_fields( 'rw_portal_settings' );
				do_settings_sections( 'rw-portal-settings' );
				submit_button();
				?>
			</form>
		</div>
		<?php
	}

	public static function render_section() {
		echo '<p>Configure the maintenance hub connection and shared secret for signed requests.</p>';
		$nonce = wp_create_nonce( 'rw_portal_test_connection' );
		?>
		<p>
			<button type="button" class="button" id="rw-portal-test-connection" data-nonce="<?php echo esc_attr( $nonce ); ?>"><?php esc_html_e( 'Test connection', 'reactwoo-support-portal' ); ?></button>
			<span id="rw-portal-test-result" style="margin-left: 8px;"></span>
		</p>
		<p class="description"><?php esc_html_e( 'Save your settings above, then click to verify that the hub URL and shared secret are correct.', 'reactwoo-support-portal' ); ?></p>
		<script>
		(function() {
			var btn = document.getElementById('rw-portal-test-connection');
			var result = document.getElementById('rw-portal-test-result');
			if (!btn || !result) return;
			btn.addEventListener('click', function() {
				var nonce = btn.getAttribute('data-nonce');
				result.textContent = '';
				result.className = '';
				btn.disabled = true;
				btn.textContent = '<?php echo esc_js( __( 'Testing…', 'reactwoo-support-portal' ) ); ?>';
				fetch('<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>', {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
					body: 'action=rw_portal_test_connection&nonce=' + encodeURIComponent(nonce)
				}).then(function(r) { return r.json(); }).then(function(data) {
					if (data.success && data.data && data.data.message) {
						result.textContent = data.data.message;
						result.style.color = '#00a32a';
					} else {
						result.textContent = (data.data && data.data.message) ? data.data.message : (data.message || '<?php echo esc_js( __( 'Connection failed.', 'reactwoo-support-portal' ) ); ?>');
						result.style.color = '#d63638';
					}
				}).catch(function() {
					result.textContent = '<?php echo esc_js( __( 'Request failed.', 'reactwoo-support-portal' ) ); ?>';
					result.style.color = '#d63638';
				}).finally(function() {
					btn.disabled = false;
					btn.textContent = '<?php echo esc_js( __( 'Test connection', 'reactwoo-support-portal' ) ); ?>';
				});
			});
		})();
		</script>
		<?php
	}

	public static function render_url_field() {
		$value = esc_url( get_option( self::OPTION_URL, '' ) );

		printf(
			'<input type="url" name="%s" class="regular-text" value="%s" placeholder="https://maint.reactwoo.com" />',
			esc_attr( self::OPTION_URL ),
			esc_attr( $value )
		);
	}

	public static function render_secret_field() {
		$id = 'rw-portal-maint-secret';
		$placeholder = RW_Portal_Secret_Box::has( self::OPTION_SECRET ) ? __( 'Saved and encrypted. Leave blank to keep.', 'reactwoo-support-portal' ) : '';

		printf(
			'<input type="password" id="%s" name="%s" class="regular-text" value="" placeholder="%s" autocomplete="new-password" />',
			esc_attr( $id ),
			esc_attr( self::OPTION_SECRET ),
			esc_attr( $placeholder )
		);
		echo '<p class="description"><strong>Do not generate here.</strong> Generate the secret in <strong>MainWP Bridge</strong>: on the site where the bridge is installed, go to Settings → MainWP Bridge → Shared Secret, click <strong>Generate</strong>, then copy and paste the value here. The saved secret is encrypted and not shown again; leave the field blank to keep it.</p>';
	}

	public static function render_stale_hours_field() {
		$value = (int) get_option( self::OPTION_STALE_HOURS, 24 );

		printf(
			'<input type="number" name="%s" class="small-text" value="%d" min="1" max="168" />',
			esc_attr( self::OPTION_STALE_HOURS ),
			(int) $value
		);
		echo '<p class="description">Controls when a site is marked stale in the dashboard widget.</p>';
	}

	public static function render_enroll_strict_field() {
		$value = (int) get_option( self::OPTION_ENROLL_STRICT, 0 );

		printf(
			'<label><input type="checkbox" name="%s" value="1" %s /> Enforce enrollment URL match</label>',
			esc_attr( self::OPTION_ENROLL_STRICT ),
			checked( 1, $value, false )
		);
		echo '<p class="description">If enabled, enrollment tokens require the connector to report a matching site URL.</p>';
	}

	public static function sanitize_secret( $value ) {
		return RW_Portal_Secret_Box::sanitize_setting( $value, self::OPTION_SECRET, array( __CLASS__, 'normalise_secret' ) );
	}

	/**
	 * @param string $value Plain shared secret.
	 * @return string 64-char lowercase hex.
	 */
	public static function normalise_secret( $value ) {
		if ( self::is_sha256( $value ) ) {
			return strtolower( $value );
		}

		return hash( 'sha256', $value );
	}

	public static function sanitize_stale_hours( $value ) {
		$value = absint( $value );
		if ( $value < 1 ) {
			return 24;
		}

		return min( 168, $value );
	}

	public static function sanitize_flag( $value ) {
		return (int) (bool) $value;
	}

	/**
	 * The remote-actions pause is portal-wide authority. With fenced writers
	 * on (dormant switch, decision RW-AUTH-2026-12-31-01 D1) a change is
	 * written through the shared deny-first protocol; update_option() then
	 * finds the stored value already current and writes nothing itself. If
	 * the fenced write fails, the old value is kept and an error shown.
	 *
	 * @param mixed $value Submitted value.
	 * @return int
	 */
	public static function sanitize_remote_paused( $value ) {
		$value = (int) (bool) $value;
		if ( ! class_exists( 'RW_Site_Authority' ) || ! RW_Site_Authority::fenced_writers() ) {
			return $value;
		}
		$old = (int) get_option( self::OPTION_REMOTE_PAUSED, 0 );
		if ( $value === $old ) {
			return $value;
		}
		if ( class_exists( 'RW_Authority_Publisher' ) && RW_Authority_Publisher::set_option( self::OPTION_REMOTE_PAUSED, $value ) ) {
			return $value;
		}
		if ( function_exists( 'add_settings_error' ) ) {
			add_settings_error( self::OPTION_REMOTE_PAUSED, 'rw_pause_not_saved', 'The remote-actions pause was not changed: the authority store could not be updated safely. Please try again.' );
		}
		return $old;
	}

	private static function is_sha256( $value ) {
		return 64 === strlen( $value ) && ctype_xdigit( $value );
	}
}
