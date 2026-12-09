<?php
/**
 * Branding on connected websites (ReactWoo Connect P2-01, ADR-005).
 *
 * Replaces the White Label extension: the login logo, its link and title,
 * the login accent colour and the admin footer line. Everything comes from a
 * branding profile. ReactWoo's profile is bundled; an agency profile can be
 * stored later by the portal (P2-13) in rw_connector_branding_profile.
 *
 * Only on connected websites, and never on the public front end. A site can
 * opt out with the RW_CONNECTOR_BRANDING constant set to false, or the
 * rw_connector_branding_enabled filter.
 *
 * @package ReactWoo_Support_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Connector_Branding {

	/** Stored agency profile (P2-13). Only keys from defaults() are read. */
	const OPTION = 'rw_connector_branding_profile';

	/** Signed route the portal uses to set or clear the profile (P2-13). */
	const ROUTE = '/reactwoo-connector/v2/branding';
	const SCHEMA = 'connect.branding/v1';

	/** @var bool */
	private static $login_registered = false;

	/** @var bool */
	private static $admin_registered = false;

	/**
	 * Login page hooks. Called on wp-login.php before the rest of the
	 * connector loads (see RW_Connector_Loader), and again harmlessly from
	 * RW_Connector::register().
	 *
	 * @return void
	 */
	public static function register_login() {
		if ( self::$login_registered ) {
			return;
		}
		self::$login_registered = true;
		add_action( 'login_enqueue_scripts', array( __CLASS__, 'login_styles' ), 20 );
		add_filter( 'login_headerurl', array( __CLASS__, 'login_url' ), 20 );
		add_filter( 'login_headertext', array( __CLASS__, 'login_title' ), 20 );
	}

	/**
	 * @return void
	 */
	public static function register() {
		self::register_login();
		if ( self::$admin_registered ) {
			return;
		}
		self::$admin_registered = true;
		add_filter( 'admin_footer_text', array( __CLASS__, 'admin_footer' ), 20 );
	}

	/**
	 * POST /reactwoo-connector/v2/branding, signed by the portal.
	 *
	 * @return void
	 */
	public static function register_routes() {
		register_rest_route(
			'reactwoo-connector/v2',
			'/branding',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle_update' ),
				'permission_callback' => array( 'RW_Connector_Signing', 'verify_request' ),
			)
		);
	}

	/**
	 * Store an agency profile, or clear it to go back to ReactWoo's.
	 * Only validated fields are kept (sanitise()).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function handle_update( WP_REST_Request $request ) {
		$body = (array) $request->get_json_params();
		if ( ! isset( $body['schema'] ) || self::SCHEMA !== $body['schema'] ) {
			return new WP_Error( 'rw_branding_invalid', 'Not a connect.branding/v1 request.', array( 'status' => 400 ) );
		}

		$profile = isset( $body['profile'] ) && is_array( $body['profile'] ) ? self::sanitise( $body['profile'] ) : array();
		if ( array() === $profile ) {
			delete_option( self::OPTION );
		} else {
			update_option( self::OPTION, $profile, false );
		}

		return array(
			'schema'  => self::SCHEMA,
			'applied' => array() === $profile ? 'default' : 'custom',
			'hash'    => self::profile_hash( $profile ),
			'fields'  => array_keys( $profile ),
		);
	}

	/**
	 * Hash the portal can compare with what it sent.
	 *
	 * @param array<string,string> $profile Sanitised profile.
	 * @return string
	 */
	public static function profile_hash( array $profile ) {
		ksort( $profile );

		return hash( 'sha256', (string) wp_json_encode( $profile ) );
	}

	/**
	 * ReactWoo's own profile.
	 *
	 * @return array<string,string>
	 */
	public static function defaults() {
		return array(
			'name'        => 'ReactWoo',
			'url'         => 'https://reactwoo.com/',
			'login_logo'  => self::asset_url( 'reactwoo-login-logo.svg' ),
			'logo_width'  => '213',
			'logo_height' => '64',
			'accent'      => '#7D4DFF',
			'footer'      => 'Managed by {name}',
			'support_name' => 'ReactWoo',
		);
	}

	/**
	 * The profile in use: defaults, overlaid with a stored agency profile
	 * where each value passes validation.
	 *
	 * @return array<string,string>
	 */
	public static function profile() {
		$profile = self::defaults();
		$stored  = get_option( self::OPTION, array() );
		if ( is_array( $stored ) ) {
			foreach ( self::sanitise( $stored ) as $key => $value ) {
				$profile[ $key ] = $value;
			}
		}

		return (array) apply_filters( 'rw_connector_branding_profile', $profile );
	}

	/**
	 * Keep only valid values. Unknown keys and anything unsafe are dropped,
	 * so a bad profile falls back to the default for that field.
	 *
	 * @param array<string,mixed> $raw Raw profile.
	 * @return array<string,string>
	 */
	public static function sanitise( array $raw ) {
		$clean = array();
		$text  = static function ( $key ) use ( $raw ) {
			return isset( $raw[ $key ] ) && is_scalar( $raw[ $key ] ) ? trim( (string) $raw[ $key ] ) : '';
		};

		foreach ( array( 'name', 'support_name' ) as $key ) {
			$value = sanitize_text_field( $text( $key ) );
			if ( '' !== $value && strlen( $value ) <= 80 ) {
				$clean[ $key ] = $value;
			}
		}
		foreach ( array( 'url', 'login_logo' ) as $key ) {
			$url = $text( $key );
			if ( '' !== $url && 1 === preg_match( '#^https://[^\s"\'<>()]+$#i', $url ) && strlen( $url ) <= 2000 ) {
				$clean[ $key ] = esc_url_raw( $url );
			}
		}
		foreach ( array( 'logo_width' => 400, 'logo_height' => 200 ) as $key => $max ) {
			$n = (int) $text( $key );
			if ( $n >= 16 && $n <= $max ) {
				$clean[ $key ] = (string) $n;
			}
		}
		$accent = $text( 'accent' );
		if ( 1 === preg_match( '/^#[0-9a-fA-F]{6}$/', $accent ) ) {
			$clean['accent'] = strtoupper( $accent );
		}
		$footer = sanitize_text_field( $text( 'footer' ) );
		if ( '' !== $footer && strlen( $footer ) <= 120 ) {
			$clean['footer'] = $footer;
		}

		return $clean;
	}

	/**
	 * Connected to ReactWoo and not switched off.
	 *
	 * @return bool
	 */
	public static function enabled() {
		$on = (int) get_option( 'rw_connector_site_id' ) > 0;
		if ( defined( 'RW_CONNECTOR_BRANDING' ) && ! RW_CONNECTOR_BRANDING ) {
			$on = false;
		}

		return (bool) apply_filters( 'rw_connector_branding_enabled', $on );
	}

	/**
	 * @return void
	 */
	public static function login_styles() {
		if ( ! self::enabled() ) {
			return;
		}
		$css = self::login_css( self::profile() );
		if ( function_exists( 'wp_add_inline_style' ) && wp_style_is( 'login', 'enqueued' ) ) {
			wp_add_inline_style( 'login', $css );
			return;
		}
		echo '<style id="rw-connector-branding">' . $css . '</style>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from validated values only (see login_css()).
	}

	/**
	 * Login CSS from a profile. Every value is validated in sanitise() or
	 * bundled; the logo URL is escaped again for the url() context.
	 *
	 * The logo box is not locked to one artwork size, so the "Maintained by"
	 * line is not cropped. Focus rings keep a visible outline (WCAG 2.4.7).
	 *
	 * @param array<string,string> $p Profile.
	 * @return string
	 */
	public static function login_css( array $p ) {
		$logo   = str_replace( array( '"', '\\', "\n", "\r", ')' ), '', esc_url( (string) $p['login_logo'] ) );
		$accent = 1 === preg_match( '/^#[0-9A-Fa-f]{6}$/', (string) $p['accent'] ) ? (string) $p['accent'] : '#7D4DFF';
		$width  = max( 16, (int) $p['logo_width'] );
		$height = max( 16, (int) $p['logo_height'] );

		return 'body.login #login h1 a{'
			. 'background-image:url("' . $logo . '")!important;'
			. 'background-size:contain!important;background-repeat:no-repeat!important;background-position:center center!important;'
			. 'width:min(100%,' . $width . 'px)!important;height:' . $height . 'px!important;'
			. '}'
			. 'body.login .button.button-primary{background:' . $accent . '!important;border-color:' . $accent . '!important;}'
			. 'body.login input[type="text"]:focus,body.login input[type="password"]:focus,body.login input[type="email"]:focus{border-color:' . $accent . '!important;box-shadow:0 0 0 1px ' . $accent . '!important;}'
			. 'body.login #login h1 a:focus,body.login .button.button-primary:focus{outline:2px solid ' . $accent . ';outline-offset:2px;}';
	}

	/**
	 * @param string $url Default (wordpress.org).
	 * @return string
	 */
	public static function login_url( $url ) {
		return self::enabled() ? (string) self::profile()['url'] : $url;
	}

	/**
	 * Accessible name of the login logo link.
	 *
	 * @param string $title Default.
	 * @return string
	 */
	public static function login_title( $title ) {
		if ( ! self::enabled() ) {
			return $title;
		}

		/* translators: %s: maintainer name, for example ReactWoo. */
		return sprintf( __( 'Maintained by %s', 'reactwoo-support-connector' ), (string) self::profile()['name'] );
	}

	/**
	 * "Managed by ReactWoo" in the admin footer, linked to the maintainer.
	 *
	 * @param string $text Default footer text.
	 * @return string
	 */
	public static function admin_footer( $text ) {
		if ( ! self::enabled() ) {
			return $text;
		}
		$p    = self::profile();
		$link = '<a href="' . esc_url( (string) $p['url'] ) . '" target="_blank" rel="noopener">' . esc_html( (string) $p['name'] ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'reactwoo-support-connector' ) . '</span></a>';
		$line = esc_html( (string) $p['footer'] );

		return false !== strpos( $line, '{name}' ) ? str_replace( '{name}', $link, $line ) : $line . ' ' . $link;
	}

	/**
	 * @param string $file File in assets/branding.
	 * @return string
	 */
	public static function asset_url( $file ) {
		if ( function_exists( 'plugins_url' ) && defined( 'RW_CONNECTOR_FILE' ) ) {
			return plugins_url( 'assets/branding/' . $file, RW_CONNECTOR_FILE );
		}

		return 'https://reactwoo.com/wp-content/plugins/reactwoo-support-connector/assets/branding/' . $file;
	}
}
