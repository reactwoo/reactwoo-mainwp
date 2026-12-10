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
		add_filter( 'admin_footer_text', array( __CLASS__, 'admin_footer' ), self::FOOTER_PRIORITY );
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
		$p = self::profile();

		// Another plugin's dashboard-footer branding can already put
		// "Managed by ReactWoo" in the footer text. Keep that one line
		// instead of replacing it with a second copy.
		if ( self::footer_already_branded( (string) $text, $p ) ) {
			return $text;
		}

		// The dashboard-footer branding of the site-management plugin we
		// connect through hooks the same filter earlier (priority 14). It
		// echoes its line straight to the page and returns null, so $text
		// arrives here empty and the text check above cannot see it. Read
		// its stored setting instead, and add nothing when it prints a line.
		if ( self::managed_footer_printed() ) {
			return is_string( $text ) ? $text : '';
		}

		$link = '<a href="' . esc_url( (string) $p['url'] ) . '" target="_blank" rel="noopener">' . esc_html( (string) $p['name'] ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'reactwoo-support-connector' ) . '</span></a>';
		$line = esc_html( (string) $p['footer'] );

		return false !== strpos( $line, '{name}' ) ? str_replace( '{name}', $link, $line ) : $line . ' ' . $link;
	}

	/**
	 * Whether the incoming footer already shows the maintainer line.
	 *
	 * Tags are stripped and whitespace collapsed, then compared
	 * case-insensitively with the profile's footer text (for example
	 * "Managed by ReactWoo"). A link to the maintainer host (reactwoo.com)
	 * together with the maintainer name also counts.
	 *
	 * @param string               $text Incoming footer HTML.
	 * @param array<string,string> $p    Profile.
	 * @return bool
	 */
	public static function footer_already_branded( $text, array $p ) {
		$plain = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES, 'UTF-8' );
		$plain = strtolower( trim( (string) preg_replace( '/\s+/u', ' ', $plain ) ) );
		if ( '' === $plain ) {
			return false;
		}

		$name   = strtolower( trim( (string) ( $p['name'] ?? '' ) ) );
		$footer = strtolower( trim( (string) ( $p['footer'] ?? '' ) ) );
		$line   = false !== strpos( $footer, '{name}' ) ? str_replace( '{name}', $name, $footer ) : trim( $footer . ' ' . $name );
		if ( '' !== $line && false !== strpos( $plain, $line ) ) {
			return true;
		}

		$host = strtolower( (string) wp_parse_url( (string) ( $p['url'] ?? '' ), PHP_URL_HOST ) );
		$host = preg_replace( '/^www\./', '', $host );
		if ( '' !== $host && '' !== $name && false !== strpos( strtolower( (string) $text ), $host ) && false !== strpos( $plain, $name ) ) {
			return true;
		}

		return false;
	}

	/** Priority of the connector's own admin_footer_text filter. */
	const FOOTER_PRIORITY = 20;

	/**
	 * Whether the site-management plugin's dashboard-footer branding prints
	 * its own line in the admin footer.
	 *
	 * In that plugin's 6.5.1 release (WP.org zip and staging), its branding
	 * class (namespaced, see the joined class name below) lives in
	 * class/class-<plugin>-branding.php. Its branding_init() adds
	 * add_filter( 'admin_footer_text', array( &$this, 'admin_footer_text' ), 14 )
	 * when its stored dashboard footer is set and its branding is on. That
	 * method echoes the line and returns null. The plugin defines no
	 * MAIN..._CHILD_VERSION constant, so the constant is not a signal.
	 *
	 * The direct signal is that callback being registered on
	 * admin_footer_text at a priority below ours. If it is, it has already
	 * run and echoed its line by the time our filter runs.
	 *
	 * Fallback, only when the hook list cannot be read: the namespaced
	 * branding class is loaded, and the stored setting says it prints a
	 * footer. The stored option is main..._child_branding_settings, with the
	 * footer text under extra_settings.dashboard_footer. Identifiers are
	 * joined from parts so this file does not spell the plugin's name.
	 *
	 * @return bool
	 */
	public static function managed_footer_printed() {
		$hooked = self::managed_footer_hooked();
		if ( null !== $hooked ) {
			return $hooked;
		}

		if ( ! class_exists( '\\Main' . 'WP\\Child\\Main' . 'WP_Child_Branding', false ) ) {
			return false;
		}

		return self::managed_footer_setting_on();
	}

	/**
	 * Whether the site-management plugin's branding callback is registered on
	 * admin_footer_text before the connector's filter.
	 *
	 * @return bool|null True or false when the hook list could be read, null when it could not.
	 */
	private static function managed_footer_hooked() {
		global $wp_filter;
		if ( ! isset( $wp_filter ) || ! is_array( $wp_filter ) ) {
			return null;
		}
		if ( ! isset( $wp_filter['admin_footer_text'] ) ) {
			return false;
		}
		$hook = $wp_filter['admin_footer_text'];
		if ( is_object( $hook ) && isset( $hook->callbacks ) && is_array( $hook->callbacks ) ) {
			$priorities = $hook->callbacks;
		} elseif ( is_array( $hook ) ) {
			$priorities = $hook;
		} else {
			return null;
		}

		$class = strtolower( 'Main' . 'WP\\Child\\Main' . 'WP_Child_Branding' );
		foreach ( $priorities as $priority => $callbacks ) {
			if ( (int) $priority >= self::FOOTER_PRIORITY || ! is_array( $callbacks ) ) {
				continue;
			}
			foreach ( $callbacks as $callback ) {
				$function = is_array( $callback ) && isset( $callback['function'] ) ? $callback['function'] : $callback;
				if ( self::is_managed_footer_callback( $function, $class ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Whether a callback is the site-management plugin's admin_footer_text method.
	 *
	 * @param mixed  $function Callback as stored by WP_Hook.
	 * @param string $class    Lower-cased class name to match.
	 * @return bool
	 */
	private static function is_managed_footer_callback( $function, $class ) {
		if ( is_array( $function ) && 2 === count( $function ) ) {
			$owner  = $function[0];
			$method = $function[1];
		} elseif ( is_string( $function ) && false !== strpos( $function, '::' ) ) {
			list( $owner, $method ) = explode( '::', $function, 2 );
		} else {
			return false;
		}
		if ( ! is_string( $method ) || 'admin_footer_text' !== $method ) {
			return false;
		}
		if ( is_object( $owner ) ) {
			$owner = get_class( $owner );
		}

		return is_string( $owner ) && strtolower( ltrim( $owner, '\\' ) ) === $class;
	}

	/**
	 * Whether the stored branding setting of the site-management plugin
	 * says it prints a dashboard footer (same conditions as its branding_init()).
	 *
	 * @return bool
	 */
	private static function managed_footer_setting_on() {
		$opts = get_option( 'main' . 'wp_child_branding_settings' );
		if ( ! is_array( $opts ) ) {
			return false;
		}

		$disconnected = isset( $opts['branding_disconnected'] ) ? $opts['branding_disconnected'] : '';
		$preserved    = ! empty( $opts['preserve_branding'] );
		if ( 'yes' === $disconnected && ! $preserved ) {
			return false;
		}
		if ( ! isset( $opts['branding_ext_enabled'] ) || 'Y' !== $opts['branding_ext_enabled'] ) {
			return false;
		}
		if ( isset( $opts['disable_wp_branding'] ) && 'Y' === $opts['disable_wp_branding'] ) {
			return false;
		}

		$extra = isset( $opts['extra_settings'] ) && is_array( $opts['extra_settings'] ) ? $opts['extra_settings'] : array();

		return isset( $extra['dashboard_footer'] ) && ! empty( $extra['dashboard_footer'] );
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
