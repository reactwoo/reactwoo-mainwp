<?php
/**
 * Tools > ReactWoo Connect. Customer-facing: never names the third-party
 * maintenance software (MainWP); it is described as the maintenance agent
 * and activity log.
 *
 * Tells a site administrator what ReactWoo has
 * installed, what it hides and why, what it stores, and how to disconnect
 * (finding F6). Always visible to administrators, even when the maintenance
 * plugins are hidden. Admin-only: adds no front-end assets.
 *
 * @package ReactWoo_Support_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Connector_Status_Page {

	const SLUG = 'reactwoo-connect';

	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'add_page' ) );
		add_filter( 'plugin_action_links_' . self::basename(), array( __CLASS__, 'action_link' ) );
	}

	/**
	 * @return string
	 */
	private static function basename() {
		return function_exists( 'plugin_basename' ) && defined( 'RW_CONNECTOR_FILE' ) ? plugin_basename( RW_CONNECTOR_FILE ) : RW_Whitelabel::CONNECTOR_FILE;
	}

	public static function add_page() {
		add_management_page(
			__( 'ReactWoo Connect', 'reactwoo-support-connector' ),
			__( 'ReactWoo Connect', 'reactwoo-support-connector' ),
			'manage_options',
			self::SLUG,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * @param array $links Plugin row links.
	 * @return array
	 */
	public static function action_link( $links ) {
		$url = function_exists( 'admin_url' ) ? admin_url( 'tools.php?page=' . self::SLUG ) : 'tools.php?page=' . self::SLUG;
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Status', 'reactwoo-support-connector' ) . '</a>' );

		return $links;
	}

	/**
	 * Everything the page shows, gathered without remote calls.
	 *
	 * @return array<string,mixed>
	 */
	public static function data() {
		$site_id = (int) get_option( 'rw_connector_site_id' );
		// Managed sites hide the MainWP plugins from everyone except ReactWoo support.
		$hidden  = '1' === (string) get_option( 'rw_connector_managed' );

		if ( ! $site_id ) {
			$state = 'not_connected';
		} elseif ( 'unreadable' === get_option( RW_Connector_Signing::SECRET_STATE ) ) {
			$state = 'key_unreadable';
		} elseif ( RW_Connector_Origin::changed() ) {
			$state = 'address_changed';
		} elseif ( RW_Connector_Signing::remote_disabled() ) {
			$state = 'remote_off';
		} else {
			$state = 'connected';
		}

		$portal = (string) get_option( 'rw_connector_portal_url' );
		$host   = '' !== $portal ? (string) wp_parse_url( $portal, PHP_URL_HOST ) : '';

		$components = array(
			array(
				'name'    => __( 'ReactWoo Support Connector (this plugin)', 'reactwoo-support-connector' ),
				'purpose' => __( 'Connects this website to your ReactWoo account and checks that every request really comes from ReactWoo.', 'reactwoo-support-connector' ),
				'file'    => RW_Whitelabel::CONNECTOR_FILE,
				'version' => defined( 'RW_CONNECTOR_VERSION' ) ? RW_CONNECTOR_VERSION : '',
				'hidden'  => $hidden && RW_Whitelabel::hide_connector(),
			),
			array(
				'name'    => __( 'Maintenance agent', 'reactwoo-support-connector' ),
				'purpose' => __( 'Lets ReactWoo\'s maintenance dashboard run updates, health checks and backups.', 'reactwoo-support-connector' ),
				'file'    => RW_Whitelabel::CHILD_FILE,
				'version' => RW_Component_Installer::plugin_version( RW_Whitelabel::CHILD_FILE ),
				'hidden'  => $hidden,
			),
			array(
				'name'    => __( 'Activity log', 'reactwoo-support-connector' ),
				'purpose' => __( 'Records site activity, such as updates, for your maintenance reports.', 'reactwoo-support-connector' ),
				'file'    => RW_Whitelabel::REPORTS_FILE,
				'version' => RW_Component_Installer::plugin_version( RW_Whitelabel::REPORTS_FILE ),
				'hidden'  => $hidden,
			),
		);
		foreach ( $components as $i => $component ) {
			$components[ $i ]['status'] = self::plugin_status( $component['file'], $component['version'] );
		}

		$snapshots = 0;
		$dir       = RW_Connector_Snapshot::directory();
		if ( is_dir( $dir ) ) {
			$found     = glob( $dir . '/*.zip' );
			$snapshots = is_array( $found ) ? count( $found ) : 0;
		}

		$connected_at = (string) get_option( 'rw_connector_connected_at' );

		return array(
			'state'        => $state,
			'site_id'      => $site_id,
			'portal_host'  => $host,
			'connected_at' => $connected_at,
			'components'   => $components,
			'snapshots'    => $snapshots,
			'hidden'       => $hidden,
		);
	}

	/**
	 * @param string $file Plugin file.
	 * @param string $version Version found.
	 * @return string active|inactive|missing
	 */
	private static function plugin_status( $file, $version ) {
		if ( RW_Whitelabel::CONNECTOR_FILE === $file ) {
			return 'active';
		}
		if ( function_exists( 'is_plugin_active' ) && is_plugin_active( $file ) ) {
			return 'active';
		}
		if ( function_exists( 'is_plugin_active_for_network' ) && is_plugin_active_for_network( $file ) ) {
			return 'active';
		}
		$active = (array) get_option( 'active_plugins', array() );
		if ( in_array( $file, $active, true ) ) {
			return 'active';
		}

		return '' !== $version ? 'inactive' : 'missing';
	}

	/**
	 * @param string $state State.
	 * @return array{0:string,1:string} Label and explanation.
	 */
	public static function state_text( $state ) {
		switch ( $state ) {
			case 'connected':
				return array( __( 'Connected', 'reactwoo-support-connector' ), __( 'ReactWoo can maintain this website.', 'reactwoo-support-connector' ) );
			case 'remote_off':
				return array( __( 'Connected, remote access off', 'reactwoo-support-connector' ), __( 'Remote access has been turned off on this website, so maintenance actions from your ReactWoo account are refused.', 'reactwoo-support-connector' ) );
			case 'address_changed':
				return array( __( 'Paused: address changed', 'reactwoo-support-connector' ), __( 'This website\'s address has changed since it was connected, so maintenance actions are paused and it no longer reports to ReactWoo. Reconnect it from your ReactWoo account, or disconnect it if this is a copy such as a staging site.', 'reactwoo-support-connector' ) );
			case 'key_unreadable':
				return array( __( 'Disconnected: key unreadable', 'reactwoo-support-connector' ), __( 'The stored connection key can no longer be read, usually because the security keys in wp-config.php changed. Reconnect this website from your ReactWoo account.', 'reactwoo-support-connector' ) );
			default:
				return array( __( 'Not connected', 'reactwoo-support-connector' ), __( 'This website is not connected to a ReactWoo account. Connect it from your ReactWoo account to start maintenance.', 'reactwoo-support-connector' ) );
		}
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'reactwoo-support-connector' ), '', array( 'response' => 403 ) );
		}

		$data   = self::data();
		$status = self::state_text( $data['state'] );
		$labels = array(
			'active'   => __( 'Active', 'reactwoo-support-connector' ),
			'inactive' => __( 'Installed, not active', 'reactwoo-support-connector' ),
			'missing'  => __( 'Not installed', 'reactwoo-support-connector' ),
		);

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'ReactWoo Connect', 'reactwoo-support-connector' ) . '</h1>';
		echo '<p>' . esc_html__( 'What ReactWoo has added to this website so it can be maintained from your ReactWoo account. Only administrators can see this page.', 'reactwoo-support-connector' ) . '</p>';

		echo '<h2>' . esc_html__( 'Connection', 'reactwoo-support-connector' ) . '</h2>';
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row">' . esc_html__( 'Status', 'reactwoo-support-connector' ) . '</th><td><strong>' . esc_html( $status[0] ) . '</strong><p class="description">' . esc_html( $status[1] ) . '</p></td></tr>';
		if ( $data['site_id'] ) {
			if ( '' !== $data['portal_host'] ) {
				echo '<tr><th scope="row">' . esc_html__( 'Managed from', 'reactwoo-support-connector' ) . '</th><td>' . esc_html( $data['portal_host'] ) . '</td></tr>';
			}
			if ( '' !== $data['connected_at'] ) {
				$when = function_exists( 'mysql2date' ) ? mysql2date( get_option( 'date_format', 'j F Y' ), get_date_from_gmt( $data['connected_at'] ) ) : $data['connected_at'];
				echo '<tr><th scope="row">' . esc_html__( 'Connected since', 'reactwoo-support-connector' ) . '</th><td>' . esc_html( $when ) . '</td></tr>';
			}
		}
		echo '</tbody></table>';

		echo '<h2>' . esc_html__( 'Installed by ReactWoo', 'reactwoo-support-connector' ) . '</h2>';
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Plugin', 'reactwoo-support-connector' ), __( 'What it does', 'reactwoo-support-connector' ), __( 'Version', 'reactwoo-support-connector' ), __( 'Status', 'reactwoo-support-connector' ), __( 'In your Plugins list', 'reactwoo-support-connector' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $data['components'] as $c ) {
			echo '<tr>';
			echo '<th scope="row"><strong>' . esc_html( $c['name'] ) . '</strong></th>';
			echo '<td>' . esc_html( $c['purpose'] ) . '</td>';
			echo '<td>' . esc_html( '' !== $c['version'] ? $c['version'] : '—' ) . '</td>';
			echo '<td>' . esc_html( $labels[ $c['status'] ] ) . '</td>';
			echo '<td>' . esc_html( 'missing' === $c['status'] ? '—' : ( $c['hidden'] ? __( 'Hidden', 'reactwoo-support-connector' ) : __( 'Shown', 'reactwoo-support-connector' ) ) ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';

		if ( $data['hidden'] ) {
			echo '<h2>' . esc_html__( 'Why some plugins are hidden', 'reactwoo-support-connector' ) . '</h2>';
			echo '<p>' . esc_html__( 'While ReactWoo maintains this website, the maintenance agent and activity log are hidden from your Plugins list, menus and update notices to keep your admin area tidy. ReactWoo keeps them up to date. They are not hidden from this page. Deactivating or deleting them stops ReactWoo maintenance.', 'reactwoo-support-connector' ) . '</p>';
		}

		if ( class_exists( 'RW_Connector_Branding' ) && RW_Connector_Branding::enabled() ) {
			$maintainer = (string) RW_Connector_Branding::profile()['name'];
			echo '<h2>' . esc_html__( 'Branding', 'reactwoo-support-connector' ) . '</h2>';
			/* translators: %s: maintainer name, for example ReactWoo. */
			echo '<p>' . esc_html( sprintf( __( 'The login page shows the %1$s logo, and the admin footer says this website is managed by %1$s. Your public website is not changed. To turn this off, add define( \'RW_CONNECTOR_BRANDING\', false ); to wp-config.php.', 'reactwoo-support-connector' ), $maintainer ) ) . '</p>';
		}

		echo '<h2>' . esc_html__( 'Stored on this website', 'reactwoo-support-connector' ) . '</h2>';
		echo '<ul class="ul-disc">';
		echo '<li>' . esc_html__( 'An encrypted connection key, in the database.', 'reactwoo-support-connector' ) . '</li>';
		/* translators: %d: number of snapshots */
		echo '<li>' . esc_html( sprintf( _n( 'Safety snapshots of your plugins, themes and database, taken before updates. They are kept in wp-content/reactwoo-private, protected from web access. ReactWoo keeps the 3 most recent. There is %d at the moment.', 'Safety snapshots of your plugins, themes and database, taken before updates. They are kept in wp-content/reactwoo-private, protected from web access. ReactWoo keeps the 3 most recent. There are %d at the moment.', (int) $data['snapshots'], 'reactwoo-support-connector' ), (int) $data['snapshots'] ) ) . '</li>';
		echo '</ul>';

		echo '<h2>' . esc_html__( 'Stopping ReactWoo maintenance', 'reactwoo-support-connector' ) . '</h2>';
		echo '<p>' . esc_html__( 'Disconnect this website from your ReactWoo account first, then deactivate and delete this plugin. Deleting it also removes the maintenance agent and activity log it installed, and its safety snapshots.', 'reactwoo-support-connector' ) . '</p>';
		echo '</div>';
	}
}
