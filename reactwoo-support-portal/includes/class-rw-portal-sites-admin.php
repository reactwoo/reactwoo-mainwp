<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Portal_Sites_Admin {
	const MENU_SLUG = 'rw-portal-sites';
	const PER_PAGE  = 50;

	public static function register() {
		if ( ! is_admin() ) {
			return;
		}

		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ) );
	}

	public static function add_menu() {
		add_submenu_page(
			RW_Portal_Admin_Menu::PARENT_SLUG,
			__( 'ReactWoo Managed Sites', 'reactwoo-support-portal' ),
			__( 'Managed Sites', 'reactwoo-support-portal' ),
			'manage_options',
			self::MENU_SLUG,
			array( __CLASS__, 'render' )
		);
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( isset( $_GET['rw_export'] ) && '1' === $_GET['rw_export'] ) {
			if ( ! self::verify_export_nonce() ) {
				echo '<div class="notice notice-error"><p>Export link expired. Please try again.</p></div>';
			} else {
				self::export_csv();
				return;
			}
		}

		self::handle_actions();
		self::render_notice();

		$table = RW_DB::table( 'managed_sites' );
		if ( ! RW_DB::table_exists( $table ) ) {
			echo '<div class="notice notice-warning"><p>Managed sites table not found.</p></div>';
			return;
		}

		$filters = self::collect_filters();
		$page    = max( 1, absint( $filters['paged'] ) );
		$offset  = ( $page - 1 ) * self::PER_PAGE;

		list( $sites, $total ) = RW_Sites::query_sites( $filters, self::PER_PAGE, $offset );
		$total_pages            = max( 1, (int) ceil( $total / self::PER_PAGE ) );

		echo '<div class="wrap">';
		echo '<h1>ReactWoo Managed Sites</h1>';
		if ( class_exists( 'RW_Support_Sites' ) ) {
			$assignment = RW_Support_Sites::assignment_notice();
			if ( '' !== $assignment ) {
				echo '<div class="notice notice-warning"><p>' . esc_html( $assignment ) . '</p></div>';
			}
		}
		if ( class_exists( 'RW_Support_Site_Admin' ) ) {
			RW_Support_Site_Admin::render_queue( self::unassigned_credit_rows() );
		}
		self::render_filters( $filters );
		self::render_table( $sites );
		self::render_pagination( $page, $total_pages, $filters );
		echo '</div>';
	}

	/**
	 * Purchased rows that still have no website. Used only to render the queue.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private static function unassigned_credit_rows() {
		global $wpdb;

		if ( ! class_exists( 'RW_DB' ) || ! method_exists( 'RW_DB', 'table_exists' ) ) {
			return array();
		}
		$table = RW_DB::table( 'support_ledger' );
		if ( ! RW_DB::table_exists( $table ) ) {
			return array();
		}
		$loaded = $wpdb->get_results(
			"SELECT * FROM {$table} WHERE credit_type = 'purchased' AND service_host = '' ORDER BY id ASC",
			ARRAY_A
		);

		return is_array( $loaded ) ? $loaded : array();
	}

	private static function handle_actions() {
		if ( empty( $_GET['rw_action'] ) ) {
			return;
		}

		$action = sanitize_key( wp_unslash( $_GET['rw_action'] ) );
		if ( 'rotate_key' === $action ) {
			self::handle_rotate_key();
			return;
		}
		if ( 'toggle_override' !== $action ) {
			return;
		}

		$site_id = isset( $_GET['site_id'] ) ? absint( $_GET['site_id'] ) : 0;
		if ( ! $site_id ) {
			self::redirect_notice( 'missing_site' );
		}

		$nonce = isset( $_GET['rw_nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['rw_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'rw_toggle_override_' . $site_id ) ) {
			self::redirect_notice( 'nonce_failed' );
		}

		$site = RW_Sites::get_site( $site_id );
		if ( ! $site ) {
			self::redirect_notice( 'missing_site' );
		}

		$new_value = $site->enroll_url_override ? 0 : 1;
		RW_Sites::set_url_override( $site_id, (bool) $new_value );

		RW_Audit::log(
			'url_override_toggled_admin',
			array(
				'user_id'         => get_current_user_id(),
				'subscription_id' => (int) $site->subscription_id,
				'managed_site_id' => (int) $site->id,
				'enabled'         => (int) $new_value,
			)
		);

		self::redirect_notice( $new_value ? 'override_on' : 'override_off' );
	}

	private static function handle_rotate_key() {
		$site_id = isset( $_GET['site_id'] ) ? absint( $_GET['site_id'] ) : 0;
		$nonce   = isset( $_GET['rw_nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['rw_nonce'] ) ) : '';
		if ( ! $site_id ) {
			self::redirect_notice( 'missing_site' );
		}
		if ( ! wp_verify_nonce( $nonce, 'rw_rotate_key_' . $site_id ) ) {
			self::redirect_notice( 'nonce_failed' );
		}

		$result = RW_Site_Secrets::rotate( RW_Sites::get_site( $site_id ) );
		if ( true === $result ) {
			self::redirect_notice( 'key_rotated' );
		}
		self::redirect_notice( 'rw_rotation_unconfirmed' === $result->get_error_code() ? 'key_unconfirmed' : 'key_failed' );
	}

	private static function redirect_notice( $notice ) {
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'      => self::MENU_SLUG,
					'rw_notice' => $notice,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	private static function render_notice() {
		if ( empty( $_GET['rw_notice'] ) ) {
			return;
		}

		$notice = sanitize_key( wp_unslash( $_GET['rw_notice'] ) );
		$map    = array(
			'override_on'  => array( 'success', 'URL override enabled.' ),
			'override_off' => array( 'success', 'URL override disabled.' ),
			'key_rotated'     => array( 'success', 'Connection key rotated. The old key keeps working for 15 minutes.' ),
			'key_unconfirmed' => array( 'warning', 'The website did not confirm the new key. Both keys stay valid; the new one takes over when the website next uses it. You can retry.' ),
			'key_failed'      => array( 'error', 'The website refused the new key, so nothing changed. Check that the connector is up to date and that remote actions are not paused. Details are in the audit log.' ),
			'nonce_failed' => array( 'error', 'Security check failed.' ),
			'missing_site' => array( 'error', 'Site not found.' ),
		);

		if ( ! isset( $map[ $notice ] ) ) {
			return;
		}

		list( $type, $message ) = $map[ $notice ];
		echo '<div class="notice notice-' . esc_attr( $type ) . '"><p>' . esc_html( $message ) . '</p></div>';
	}

	private static function render_filters( array $filters ) {
		echo '<form method="get">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::MENU_SLUG ) . '" />';
		echo '<table class="form-table"><tbody>';
		self::render_filter_row( 'Status', 'status', $filters['status'] );
		self::render_filter_row( 'User ID', 'user_id', $filters['user_id'] );
		self::render_filter_row( 'Subscription ID', 'subscription_id', $filters['subscription_id'] );
		self::render_filter_row( 'Search (URL or Name)', 'search', $filters['search'] );
		echo '</tbody></table>';
		submit_button( 'Filter', 'secondary', '', false );
		self::render_export_button( $filters );
		echo '</form>';
	}

	private static function render_filter_row( $label, $name, $value ) {
		echo '<tr><th scope="row"><label for="' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label></th>';
		echo '<td><input type="text" name="' . esc_attr( $name ) . '" id="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" class="regular-text" /></td></tr>';
	}

	private static function render_export_button( array $filters ) {
		$nonce = wp_create_nonce( 'rw_portal_sites_export' );
		$url = add_query_arg(
			array_merge(
				$filters,
				array(
					'page'            => self::MENU_SLUG,
					'rw_export'       => '1',
					'rw_export_nonce' => $nonce,
				)
			),
			admin_url( 'admin.php' )
		);

		echo '<p><a class="button button-primary" href="' . esc_url( $url ) . '">Export CSV</a></p>';
	}

	private static function render_table( array $sites ) {
		echo '<table class="widefat striped">';
		echo '<thead><tr>';
		echo '<th>ID</th><th>User</th><th>Subscription</th><th>Site</th><th>Status</th><th>Support</th><th>Override</th><th>Last Seen</th><th>Actions</th>';
		echo '</tr></thead><tbody>';

		if ( empty( $sites ) ) {
			echo '<tr><td colspan="9">No managed sites found.</td></tr>';
		} else {
			foreach ( $sites as $site ) {
				$nonce = wp_create_nonce( 'rw_toggle_override_' . (int) $site->id );
				$action_url = add_query_arg(
					array(
						'page'      => self::MENU_SLUG,
						'rw_action' => 'toggle_override',
						'site_id'   => (int) $site->id,
						'rw_nonce'  => $nonce,
					),
					admin_url( 'admin.php' )
				);

				$override_label = $site->enroll_url_override ? 'Disable' : 'Enable';
				$rotate_url     = add_query_arg(
					array(
						'page'      => self::MENU_SLUG,
						'rw_action' => 'rotate_key',
						'site_id'   => (int) $site->id,
						'rw_nonce'  => wp_create_nonce( 'rw_rotate_key_' . (int) $site->id ),
					),
					admin_url( 'admin.php' )
				);

				echo '<tr>';
				echo '<td>' . esc_html( $site->id ) . '</td>';
				echo '<td>' . esc_html( $site->user_id ) . '</td>';
				echo '<td>' . esc_html( $site->subscription_id ) . '</td>';
				$profile_line = class_exists( 'RW_Site_Profile' ) ? RW_Site_Profile::summary( (int) $site->id ) : '';
				echo '<td><strong>' . esc_html( $site->site_name ) . '</strong><br /><small>' . esc_html( $site->site_url ) . '</small>' . ( '' !== $profile_line ? '<br /><small>' . esc_html( $profile_line ) . '</small>' : '' ) . '</td>';
				echo '<td>' . esc_html( $site->status ) . '</td>';
				echo '<td>' . esc_html( self::support_label( (int) $site->subscription_id, isset( $site->site_url ) ? (string) $site->site_url : '', isset( $site->user_id ) ? (int) $site->user_id : 0 ) ) . '</td>';
				echo '<td>' . ( $site->enroll_url_override ? 'Yes' : 'No' ) . '</td>';
				$origin_label = class_exists( 'RW_Site_Origin' ) ? RW_Site_Origin::admin_label( (int) $site->id ) : '';
				echo '<td>' . esc_html( $site->last_seen ? $site->last_seen : 'Never' ) . ( '' !== $origin_label ? '<br /><strong style="color:#b32d2e">' . esc_html( $origin_label ) . '</strong>' : '' ) . '</td>';
				echo '<td><a class="button" href="' . esc_url( $action_url ) . '">' . esc_html( $override_label ) . ' Override</a> <a class="button" href="' . esc_url( $rotate_url ) . '" onclick="return confirm(\'Rotate the connection key for this site?\');">Rotate key</a></td>';
				echo '</tr>';
			}
		}

		echo '</tbody></table>';
	}

	/**
	 * Support that can be used on this managed site. Other sites' minutes are omitted.
	 *
	 * @param int    $subscription_id Subscription.
	 * @param string $site_url Managed site URL.
	 * @param int    $user_id Customer.
	 * @return string
	 */
	private static function support_label( $subscription_id, $site_url = '', $user_id = 0 ) {
		if ( ! class_exists( 'RW_Support_Ledger' ) || $subscription_id <= 0 ) {
			return '';
		}
		$balances = RW_Support_Ledger::balances( $subscription_id );
		$rows     = $balances['rows'];
		if ( $user_id > 0 ) {
			$user_rows = RW_Support_Ledger::rows_for_user( $user_id );
			if ( ! empty( $user_rows ) ) {
				$rows = $user_rows;
			}
		}
		$now       = current_time( 'mysql' );
		$host           = class_exists( 'RW_Support_Sites' ) ? RW_Support_Sites::host_key( $site_url ) : '';
		$plan_host      = '';
		$hold_plan_host = '';
		if ( function_exists( 'wcs_get_subscription' ) && class_exists( 'RW_Support_Sites' ) ) {
			$subscription = wcs_get_subscription( $subscription_id );
			if ( is_object( $subscription ) ) {
				$plan           = RW_Support_Sites::plan_site( $subscription );
				$hold_plan_host = $plan['host'];
				$plan_host      = '' !== $host ? $hold_plan_host : '';
				if ( '' !== $host && in_array( $plan['status'], array( 'empty', 'disagree' ), true ) ) {
					RW_Support_Sites::flag_plan( $subscription_id, $user_id, $plan['status'] );
				}
			}
		}
		$parts = array();
		$included_here = '' === $plan_host || ( '' !== $host && class_exists( 'RW_Support_Sites' ) && RW_Support_Sites::hosts_match( $host, $plan_host ) );
		// N5-2: minutes held by reservations and pending settlements are not available.
		$held = class_exists( 'RW_Support_Reservations' ) && $user_id > 0 ? RW_Support_Reservations::view_holds( (int) $user_id, (int) $subscription_id, $host, $hold_plan_host, $now ) : array( 'included' => 0, 'purchased' => 0 );
		$balances['included']  = max( 0, (int) $balances['included'] - $held['included'] );
		$balances['purchased'] = max( 0, (int) $balances['purchased'] - ( '' === $host ? $held['purchased'] : 0 ) );
		if ( $included_here && (int) $balances['included'] > 0 ) {
			$label = (int) $balances['included'] . ' included';
			if ( '' !== $plan_host ) {
				$label .= ' for ' . $plan_host;
			}
			$parts[] = $label;
		}
		if ( '' !== $host && class_exists( 'RW_Support_Balance' ) ) {
			$purchased = max( 0, RW_Support_Balance::purchased_remainder_for_host( $rows, $now, $host ) - $held['purchased'] );
			if ( $purchased > 0 ) {
				$parts[] = $purchased . ' purchased for ' . $host;
			}
		} elseif ( (int) $balances['purchased'] > 0 ) {
			$parts[] = (int) $balances['purchased'] . ' purchased';
		}
		if ( class_exists( 'RW_Support_Balance' ) ) {
			$unassigned = RW_Support_Balance::unassigned_purchased_remainder( $rows, $now );
			if ( $unassigned > 0 ) {
				$parts[] = $unassigned . ' purchased need a website';
				if ( class_exists( 'RW_Support_Sites' ) ) {
					RW_Support_Sites::flag_unassigned_rows( $rows, $now, $user_id );
				}
			}
		}

		return $parts ? implode( ', ', $parts ) : 'None remaining';
	}

	private static function render_pagination( $page, $total_pages, array $filters ) {
		if ( $total_pages <= 1 ) {
			return;
		}

		$base = add_query_arg(
			array_merge(
				$filters,
				array(
					'paged' => '%#%',
					'page'  => self::MENU_SLUG,
				)
			),
			admin_url( 'admin.php' )
		);

		echo '<div class="tablenav"><div class="tablenav-pages">';
		echo paginate_links(
			array(
				'base'      => $base,
				'format'    => '',
				'current'   => $page,
				'total'     => $total_pages,
				'prev_text' => '&laquo;',
				'next_text' => '&raquo;',
			)
		);
		echo '</div></div>';
	}

	private static function collect_filters() {
		return array(
			'status'          => isset( $_GET['status'] ) ? sanitize_text_field( wp_unslash( $_GET['status'] ) ) : '',
			'user_id'         => isset( $_GET['user_id'] ) ? sanitize_text_field( wp_unslash( $_GET['user_id'] ) ) : '',
			'subscription_id' => isset( $_GET['subscription_id'] ) ? sanitize_text_field( wp_unslash( $_GET['subscription_id'] ) ) : '',
			'search'          => isset( $_GET['search'] ) ? sanitize_text_field( wp_unslash( $_GET['search'] ) ) : '',
			'paged'           => isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1,
		);
	}

	private static function export_csv() {
		$filters = self::collect_filters();
		list( $sites ) = RW_Sites::query_sites( $filters, 5000, 0 );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=rw-managed-sites.csv' );

		$output = fopen( 'php://output', 'w' );
		fputcsv(
			$output,
			array(
				'id',
				'user_id',
				'subscription_id',
				'site_name',
				'site_url',
				'status',
				'enroll_url_override',
				'last_seen',
				'created_at',
				'updated_at',
			)
		);

		foreach ( $sites as $site ) {
			fputcsv(
				$output,
				array(
					$site->id,
					$site->user_id,
					$site->subscription_id,
					$site->site_name,
					$site->site_url,
					$site->status,
					$site->enroll_url_override,
					$site->last_seen,
					$site->created_at,
					$site->updated_at,
				)
			);
		}

		fclose( $output );
		exit;
	}

	private static function verify_export_nonce() {
		if ( empty( $_GET['rw_export_nonce'] ) ) {
			return false;
		}

		return (bool) wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['rw_export_nonce'] ) ), 'rw_portal_sites_export' );
	}
}
