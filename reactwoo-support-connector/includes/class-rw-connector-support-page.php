<?php
/**
 * Get support: a page in this website's admin area that sends a support
 * request to ReactWoo (Connect P2-03, ADR-006).
 *
 * The request is signed with this website's connection key and sent to the
 * portal's /reactwoo/v1/support/requests route (contract support-request.v1),
 * so ReactWoo knows which website and customer it is from without asking.
 * Customer-facing: never names the third-party maintenance software.
 *
 * @package ReactWoo_Support_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Connector_Support_Page {

	const SLUG   = 'reactwoo-get-support';
	const ACTION = 'rw_connector_support';
	const ROUTE  = '/reactwoo/v1/support/requests';

	/** Where the result of the last submit waits for the redirect (per user). */
	const RESULT_TRANSIENT = 'rw_connector_support_result_';

	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'add_page' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_submit' ) );
	}

	/**
	 * Who may send requests. Administrators by default; an agency can widen it.
	 *
	 * @return string
	 */
	public static function capability() {
		return (string) apply_filters( 'rw_connector_support_capability', 'manage_options' );
	}

	/**
	 * Connected to ReactWoo (site ID, readable key and portal address).
	 *
	 * @return bool
	 */
	public static function connected() {
		return (int) get_option( 'rw_connector_site_id' ) > 0
			&& '' !== (string) get_option( 'rw_connector_portal_url' )
			&& '' !== RW_Connector_Signing::site_secret();
	}

	public static function add_page() {
		if ( ! self::connected() ) {
			return;
		}
		add_menu_page(
			__( 'Get support', 'reactwoo-support-connector' ),
			__( 'Get support', 'reactwoo-support-connector' ),
			self::capability(),
			self::SLUG,
			array( __CLASS__, 'render' ),
			'dashicons-sos',
			3
		);
	}

	/**
	 * Customer-facing categories. Keys match the portal and ReactWoo Flow.
	 *
	 * @return array<string,string>
	 */
	public static function categories() {
		return array(
			'website_change' => __( 'Website change', 'reactwoo-support-connector' ),
			'problem'        => __( 'Report a problem', 'reactwoo-support-connector' ),
			'improvement'    => __( 'Improve my website', 'reactwoo-support-connector' ),
			'question'       => __( 'Ask a question', 'reactwoo-support-connector' ),
		);
	}

	public static function render() {
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'reactwoo-support-connector' ), '', array( 'response' => 403 ) );
		}

		$user_id = get_current_user_id();
		$result  = get_transient( self::RESULT_TRANSIENT . $user_id );
		if ( false !== $result ) {
			delete_transient( self::RESULT_TRANSIENT . $user_id );
		}
		$result = is_array( $result ) ? $result : array();
		$sent   = ! empty( $result['ok'] );
		$old    = ( ! $sent && isset( $result['input'] ) && is_array( $result['input'] ) ) ? $result['input'] : array();
		$value  = static function ( $key ) use ( $old ) {
			return isset( $old[ $key ] ) ? (string) $old[ $key ] : '';
		};

		echo '<div class="wrap rw-get-support">';
		echo '<h1>' . esc_html__( 'Get support', 'reactwoo-support-connector' ) . '</h1>';
		$helper = ( class_exists( 'RW_Connector_Branding' ) && RW_Connector_Branding::enabled() ) ? (string) RW_Connector_Branding::profile()['support_name'] : 'ReactWoo';
		/* translators: %s: who looks after the website, for example ReactWoo. */
		echo '<p>' . esc_html( sprintf( __( 'Ask %s for a change, report a problem or ask a question about this website. We reply by email.', 'reactwoo-support-connector' ), $helper ) ) . '</p>';

		if ( $sent ) {
			echo '<div class="notice notice-success" role="status"><p>' . esc_html(
				sprintf(
					/* translators: %s: request reference, for example RW-1042. */
					__( 'Thanks, we have your request. Your reference is %s. We will reply by email.', 'reactwoo-support-connector' ),
					isset( $result['reference'] ) ? (string) $result['reference'] : ''
				)
			) . '</p></div>';
		} elseif ( isset( $result['message'] ) ) {
			echo '<div class="notice notice-error" role="alert"><p>' . esc_html( (string) $result['message'] ) . '</p></div>';
		}

		if ( RW_Connector_Origin::changed() ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'This website\'s address has changed since it was connected, so requests can\'t be sent from here. If this is a copy (for example a staging site), use the original website or your ReactWoo account.', 'reactwoo-support-connector' ) . '</p></div>';
			self::render_account_link();
			echo '</div>';
			return;
		}

		try {
			$request_id = bin2hex( random_bytes( 16 ) );
		} catch ( Exception $e ) {
			$request_id = wp_generate_password( 32, false );
		}

		$categories = self::categories();
		$selected   = $value( 'category' );

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="rw-get-support-form">';
		wp_nonce_field( self::ACTION );
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
		echo '<input type="hidden" name="rw_request_id" value="' . esc_attr( $request_id ) . '" />';
		echo '<table class="form-table" role="presentation"><tbody>';

		echo '<tr><th scope="row"><label for="rw-support-category">' . esc_html__( 'What do you need?', 'reactwoo-support-connector' ) . '</label></th><td>';
		echo '<select id="rw-support-category" name="rw_category" required>';
		echo '<option value="">' . esc_html__( 'Choose one', 'reactwoo-support-connector' ) . '</option>';
		foreach ( $categories as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( $selected, $key, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></td></tr>';

		echo '<tr><th scope="row"><label for="rw-support-subject">' . esc_html__( 'Subject', 'reactwoo-support-connector' ) . '</label></th><td>';
		echo '<input type="text" id="rw-support-subject" name="rw_subject" class="regular-text" maxlength="150" value="' . esc_attr( $value( 'subject' ) ) . '" aria-describedby="rw-support-subject-help" />';
		echo '<p class="description" id="rw-support-subject-help">' . esc_html__( 'Optional. A few words, for example "Opening hours on the home page".', 'reactwoo-support-connector' ) . '</p></td></tr>';

		echo '<tr><th scope="row"><label for="rw-support-description">' . esc_html__( 'Details', 'reactwoo-support-connector' ) . '</label></th><td>';
		echo '<textarea id="rw-support-description" name="rw_description" class="large-text" rows="8" required minlength="10" maxlength="5000" aria-describedby="rw-support-description-help">' . esc_textarea( $value( 'description' ) ) . '</textarea>';
		echo '<p class="description" id="rw-support-description-help">' . esc_html__( 'What should change, or what went wrong and when. Please do not include passwords.', 'reactwoo-support-connector' ) . '</p></td></tr>';

		echo '<tr><th scope="row"><label for="rw-support-page">' . esc_html__( 'Page address', 'reactwoo-support-connector' ) . '</label></th><td>';
		echo '<input type="url" id="rw-support-page" name="rw_page_url" class="regular-text" maxlength="2000" value="' . esc_attr( $value( 'page_url' ) ) . '" placeholder="' . esc_attr( trailingslashit( home_url() ) ) . '" aria-describedby="rw-support-page-help" />';
		echo '<p class="description" id="rw-support-page-help">' . esc_html__( 'Optional. The page on this website the request is about.', 'reactwoo-support-connector' ) . '</p></td></tr>';

		echo '</tbody></table>';
		submit_button( __( 'Send request', 'reactwoo-support-connector' ) );
		echo '</form>';

		self::render_account_link();
		echo '</div>';
	}

	/**
	 * @return void
	 */
	private static function render_account_link() {
		$portal = (string) get_option( 'rw_connector_portal_url' );
		if ( '' === $portal ) {
			return;
		}
		$url = trailingslashit( $portal ) . 'my-account/maintenance/';
		echo '<p>' . esc_html__( 'You can also send requests and see your plan from your ReactWoo account.', 'reactwoo-support-connector' ) . ' <a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open your ReactWoo account', 'reactwoo-support-connector' ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'reactwoo-support-connector' ) . '</span></a></p>';
	}

	/**
	 * admin-post.php handler: check, send, store the result, redirect back.
	 *
	 * @return void
	 */
	public static function handle_submit() {
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'You do not have permission to send support requests.', 'reactwoo-support-connector' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );

		$field = static function ( $key ) {
			// Nonce checked above; each field is sanitised by the portal and below.
			return isset( $_POST[ $key ] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		};
		$input = array(
			'category'    => sanitize_key( $field( 'rw_category' ) ),
			'subject'     => sanitize_text_field( $field( 'rw_subject' ) ),
			'description' => $field( 'rw_description' ),
			'page_url'    => esc_url_raw( $field( 'rw_page_url' ) ),
			'request_id'  => (string) preg_replace( '/[^A-Za-z0-9-]/', '', $field( 'rw_request_id' ) ),
		);

		$result = self::send( $input, wp_get_current_user() );
		if ( empty( $result['ok'] ) ) {
			$result['input'] = $input;
		}
		set_transient( self::RESULT_TRANSIENT . get_current_user_id(), $result, 10 * MINUTE_IN_SECONDS );

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}

	/**
	 * Send a support-request.v1 to the portal, signed with this site's key.
	 *
	 * @param array<string,string> $input Form fields.
	 * @param WP_User|object|null  $user  Person sending it.
	 * @return array{ok:bool,reference?:string,duplicate?:bool,message?:string}
	 */
	public static function send( array $input, $user ) {
		$site_id = (int) get_option( 'rw_connector_site_id' );
		$portal  = (string) get_option( 'rw_connector_portal_url' );
		$secret  = RW_Connector_Signing::site_secret();
		if ( ! $site_id || '' === $portal || '' === $secret ) {
			return array( 'ok' => false, 'message' => __( 'This website is not connected to ReactWoo, so requests can\'t be sent from here.', 'reactwoo-support-connector' ) );
		}
		if ( RW_Connector_Origin::changed() ) {
			return array( 'ok' => false, 'message' => __( 'This website\'s address has changed since it was connected, so requests can\'t be sent from here.', 'reactwoo-support-connector' ) );
		}

		$theme = function_exists( 'wp_get_theme' ) ? wp_get_theme() : null;
		$body  = array(
			'schema'         => 'support-request.v1',
			'category'       => isset( $input['category'] ) ? (string) $input['category'] : '',
			'description'    => isset( $input['description'] ) ? (string) $input['description'] : '',
			'site_url'       => home_url(),
			'origin_changed' => false,
			'contact'        => array(
				'name'  => ( $user && isset( $user->display_name ) ) ? (string) $user->display_name : '',
				'email' => ( $user && isset( $user->user_email ) ) ? (string) $user->user_email : '',
			),
			'environment'    => array(
				'wp_version'        => (string) get_bloginfo( 'version' ),
				'php_version'       => PHP_VERSION,
				'connector_version' => RW_CONNECTOR_VERSION,
				'theme'             => $theme ? (string) $theme->get( 'Name' ) : '',
			),
		);
		foreach ( array( 'request_id', 'subject', 'page_url' ) as $optional ) {
			if ( isset( $input[ $optional ] ) && '' !== (string) $input[ $optional ] ) {
				$body[ $optional ] = (string) $input[ $optional ];
			}
		}

		$json    = (string) wp_json_encode( $body );
		$headers = RW_Connector_Signing::build_route_headers( 'POST', self::ROUTE, $json, $site_id, $secret );
		$headers['Content-Type'] = 'application/json';

		$response = wp_remote_post(
			rtrim( $portal, '/' ) . '/index.php?rest_route=' . rawurlencode( self::ROUTE ),
			array(
				'timeout'     => 20,
				'redirection' => 0,
				'headers'     => $headers,
				'body'        => $json,
			)
		);

		return self::interpret( $response );
	}

	/**
	 * Turn the portal's answer into a result for the page.
	 *
	 * @param array|WP_Error $response HTTP response.
	 * @return array{ok:bool,reference?:string,duplicate?:bool,message?:string}
	 */
	public static function interpret( $response ) {
		if ( is_wp_error( $response ) ) {
			return array( 'ok' => false, 'message' => self::fallback_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$data = is_array( $data ) ? $data : array();

		if ( 200 === $code && isset( $data['schema'], $data['reference'] ) && 'support-receipt.v1' === $data['schema'] && preg_match( '/^RW-[0-9]+$/', (string) $data['reference'] ) ) {
			return array(
				'ok'        => true,
				'reference' => (string) $data['reference'],
				'duplicate' => ! empty( $data['duplicate'] ),
			);
		}

		// The portal's own messages are written for customers. Anything else
		// (a proxy page, a PHP error) gets the general fallback.
		$known = array( 'rw_support_invalid', 'rw_support_rate_limited', 'rw_support_not_entitled', 'rw_site_disconnected', 'rw_site_origin_mismatch', 'rw_support_busy', 'rw_support_unavailable' );
		if ( isset( $data['code'], $data['message'] ) && in_array( (string) $data['code'], $known, true ) ) {
			return array( 'ok' => false, 'message' => substr( sanitize_text_field( (string) $data['message'] ), 0, 300 ) );
		}

		return array( 'ok' => false, 'message' => self::fallback_message() );
	}

	/**
	 * @return string
	 */
	private static function fallback_message() {
		return __( 'Your request could not be sent just now. Please try again in a few minutes, or contact ReactWoo from your account.', 'reactwoo-support-connector' );
	}
}
