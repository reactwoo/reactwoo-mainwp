<?php
/**
 * Agency branding (ReactWoo Connect P2-13).
 *
 * A customer that ReactWoo has marked as an agency can set its own name,
 * support name, website link, colour, footer line and login logo in My
 * Account. The profile is delivered to each of the customer's connected
 * sites with a signed connect.branding/v1 request; ReactWoo's branding stays
 * the default everywhere else.
 *
 * Logos: PNG, JPEG or WebP only, re-encoded to PNG (metadata dropped) and
 * stored under uploads/rw-branding. SVG is not accepted: an uploaded SVG
 * served from the portal's own domain could carry script, and no sanitiser
 * removes that risk completely.
 *
 * @package ReactWoo_Support_Portal
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Agency_Branding {

	const ENABLED_META = 'rw_agency_branding';
	const PROFILE_META = 'rw_agency_branding_profile';
	const SENT_PREFIX  = 'rw_agency_branding_sent_';
	const HOOK         = 'rw_agency_branding_push';
	const ROUTE        = '/reactwoo-connector/v2/branding';
	const SCHEMA       = 'connect.branding/v1';
	const LOGO_MAX     = 307200;
	const LOGO_TYPES   = array( 'image/png', 'image/jpeg', 'image/webp' );

	public static function register() {
		add_action( self::HOOK, array( __CLASS__, 'run_push' ), 10, 1 );
		add_action( 'show_user_profile', array( __CLASS__, 'render_user_field' ) );
		add_action( 'edit_user_profile', array( __CLASS__, 'render_user_field' ) );
		add_action( 'personal_options_update', array( __CLASS__, 'save_user_field' ) );
		add_action( 'edit_user_profile_update', array( __CLASS__, 'save_user_field' ) );
	}

	/**
	 * @param int $user_id Customer.
	 * @return bool
	 */
	public static function enabled_for( $user_id ) {
		return (int) $user_id > 0 && '1' === (string) get_user_meta( (int) $user_id, self::ENABLED_META, true );
	}

	/**
	 * Stored profile (validated), or an empty array for ReactWoo's default.
	 *
	 * @param int $user_id Customer.
	 * @return array<string,string>
	 */
	public static function profile_for( $user_id ) {
		if ( ! self::enabled_for( $user_id ) ) {
			return array();
		}
		$raw = get_user_meta( (int) $user_id, self::PROFILE_META, true );

		return is_array( $raw ) ? self::validate( $raw ) : array();
	}

	/**
	 * Same rules as the connector's RW_Connector_Branding::sanitise(), so
	 * what the customer sees is what the site keeps.
	 *
	 * @param array<string,mixed> $raw Raw fields.
	 * @return array<string,string>
	 */
	public static function validate( array $raw ) {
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
	 * WCAG contrast ratio of white text on a #RRGGBB colour.
	 *
	 * @param string $hex Colour.
	 * @return float
	 */
	public static function contrast_with_white( $hex ) {
		$hex = ltrim( (string) $hex, '#' );
		if ( 1 !== preg_match( '/^[0-9a-fA-F]{6}$/', $hex ) ) {
			return 0.0;
		}
		$lum = 0.0;
		foreach ( array( 0 => 0.2126, 2 => 0.7152, 4 => 0.0722 ) as $offset => $weight ) {
			$c    = hexdec( substr( $hex, $offset, 2 ) ) / 255;
			$c    = $c <= 0.03928 ? $c / 12.92 : pow( ( $c + 0.055 ) / 1.055, 2.4 );
			$lum += $weight * $c;
		}

		return round( 1.05 / ( $lum + 0.05 ), 2 );
	}

	/**
	 * Hash of what is sent, to know when a site needs it again.
	 *
	 * @param array<string,string> $profile Profile.
	 * @return string
	 */
	public static function hash( array $profile ) {
		ksort( $profile );

		return hash( 'sha256', (string) wp_json_encode( $profile ) );
	}

	/**
	 * My Account: save (with an optional logo) or reset, then deliver.
	 *
	 * @param int                 $user_id Customer (nonce and token already checked).
	 * @param array<string,mixed> $post    Form fields.
	 * @param array<string,mixed> $file    Uploaded logo ($_FILES entry) or empty.
	 * @param bool                $reset   Go back to ReactWoo's branding.
	 * @return array{ok:bool,message:string,delivered:int,failed:int}
	 */
	public static function save_from_account( $user_id, array $post, array $file, $reset ) {
		if ( ! self::enabled_for( $user_id ) ) {
			return array( 'ok' => false, 'message' => 'Custom branding is not available on this account.', 'delivered' => 0, 'failed' => 0 );
		}

		if ( $reset ) {
			delete_user_meta( (int) $user_id, self::PROFILE_META );
		} else {
			$current = self::profile_for( $user_id );
			$input   = array(
				'name'         => isset( $post['rw_brand_name'] ) ? $post['rw_brand_name'] : '',
				'support_name' => isset( $post['rw_brand_support_name'] ) ? $post['rw_brand_support_name'] : '',
				'url'          => isset( $post['rw_brand_url'] ) ? $post['rw_brand_url'] : '',
				'accent'       => isset( $post['rw_brand_accent'] ) ? $post['rw_brand_accent'] : '',
				'footer'       => isset( $post['rw_brand_footer'] ) ? $post['rw_brand_footer'] : '',
			);
			foreach ( array( 'login_logo', 'logo_width', 'logo_height' ) as $keep ) {
				if ( isset( $current[ $keep ] ) ) {
					$input[ $keep ] = $current[ $keep ];
				}
			}
			if ( ! empty( $file['tmp_name'] ) ) {
				$logo = self::store_logo( (int) $user_id, $file );
				if ( is_wp_error( $logo ) ) {
					return array( 'ok' => false, 'message' => $logo->get_error_message(), 'delivered' => 0, 'failed' => 0 );
				}
				$input = array_merge( $input, $logo );
			}
			$checked = self::validate( $input );
			if ( '' !== trim( (string) $input['url'] ) && ! isset( $checked['url'] ) ) {
				return array( 'ok' => false, 'message' => 'The website link must start with https://.', 'delivered' => 0, 'failed' => 0 );
			}
			if ( isset( $checked['accent'] ) && self::contrast_with_white( $checked['accent'] ) < 4.5 ) {
				return array( 'ok' => false, 'message' => 'That button colour is too light for white text to be readable. Please choose a darker colour.', 'delivered' => 0, 'failed' => 0 );
			}
			update_user_meta( (int) $user_id, self::PROFILE_META, self::validate( $input ) );
		}

		$counts = self::push_to_user_sites( (int) $user_id );
		if ( class_exists( 'RW_Audit' ) ) {
			RW_Audit::log( $reset ? 'agency_branding_reset' : 'agency_branding_saved', array( 'user_id' => (int) $user_id, 'delivered' => $counts['delivered'], 'failed' => $counts['failed'] ) );
		}

		$message = $reset ? 'Your websites are going back to ReactWoo branding.' : 'Your branding is saved.';
		if ( $counts['failed'] > 0 ) {
			$message .= ' ' . $counts['failed'] . ' website(s) could not be updated just now; we will try again automatically.';
		}

		return array( 'ok' => true, 'message' => $message, 'delivered' => $counts['delivered'], 'failed' => $counts['failed'] );
	}

	/**
	 * Validate, re-encode and store a logo.
	 *
	 * @param int                 $user_id Customer.
	 * @param array<string,mixed> $file    $_FILES entry.
	 * @return array<string,string>|WP_Error login_logo, logo_width, logo_height.
	 */
	public static function store_logo( $user_id, array $file ) {
		$tmp  = isset( $file['tmp_name'] ) ? (string) $file['tmp_name'] : '';
		$size = isset( $file['size'] ) ? (int) $file['size'] : 0;
		if ( '' === $tmp || ( isset( $file['error'] ) && UPLOAD_ERR_OK !== (int) $file['error'] ) || ! is_file( $tmp ) ) {
			return new WP_Error( 'rw_logo_upload', 'The logo could not be uploaded. Please try again.' );
		}
		if ( $size <= 0 || $size > self::LOGO_MAX ) {
			return new WP_Error( 'rw_logo_size', 'The logo must be smaller than 300 KB.' );
		}
		$info = function_exists( 'getimagesize' ) ? @getimagesize( $tmp ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a non-image is answered below.
		if ( ! is_array( $info ) || ! isset( $info['mime'] ) || ! in_array( $info['mime'], self::LOGO_TYPES, true ) ) {
			return new WP_Error( 'rw_logo_type', 'The logo must be a PNG, JPEG or WebP image.' );
		}
		if ( (int) $info[0] < 64 || (int) $info[1] < 16 ) {
			return new WP_Error( 'rw_logo_small', 'The logo must be at least 64 pixels wide.' );
		}

		$editor = function_exists( 'wp_get_image_editor' ) ? wp_get_image_editor( $tmp ) : new WP_Error( 'rw_logo_editor', 'No image editor.' );
		if ( is_wp_error( $editor ) ) {
			return new WP_Error( 'rw_logo_process', 'The logo could not be processed.' );
		}
		$editor->resize( 640, 200, false );
		$dims = $editor->get_size();

		$uploads = wp_upload_dir();
		$dir     = trailingslashit( (string) $uploads['basedir'] ) . 'rw-branding';
		if ( ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'rw_logo_store', 'The logo could not be stored.' );
		}
		$name  = 'agency-' . (int) $user_id . '-' . substr( hash( 'sha256', (string) file_get_contents( $tmp ) ), 0, 12 ) . '.png';
		$saved = $editor->save( $dir . '/' . $name, 'image/png' );
		if ( is_wp_error( $saved ) || ! is_array( $saved ) ) {
			return new WP_Error( 'rw_logo_store', 'The logo could not be stored.' );
		}

		$url = set_url_scheme( trailingslashit( (string) $uploads['baseurl'] ) . 'rw-branding/' . $name, 'https' );
		$w   = max( 16, (int) round( (int) $dims['width'] / 2 ) );
		$h   = max( 16, (int) round( (int) $dims['height'] / 2 ) );

		return array(
			'login_logo'  => $url,
			'logo_width'  => (string) min( 400, $w ),
			'logo_height' => (string) min( 200, $h ),
		);
	}

	/**
	 * Deliver to every connected site of a customer.
	 *
	 * @param int $user_id Customer.
	 * @return array{delivered:int,failed:int}
	 */
	public static function push_to_user_sites( $user_id ) {
		$counts = array( 'delivered' => 0, 'failed' => 0 );
		$sites  = class_exists( 'RW_Sites' ) ? RW_Sites::get_sites_by_user( (int) $user_id ) : array();
		foreach ( (array) $sites as $site ) {
			$row = is_object( $site ) ? get_object_vars( $site ) : array();
			if ( ! isset( $row['status'], $row['id'] ) || 'connected' !== (string) $row['status'] ) {
				continue;
			}
			if ( true === self::push_to_site( (int) $row['id'] ) ) {
				++$counts['delivered'];
			} else {
				++$counts['failed'];
			}
		}

		return $counts;
	}

	/**
	 * Cron entry point (actions return nothing).
	 *
	 * @param int $site_id Portal site.
	 * @return void
	 */
	public static function run_push( $site_id ) {
		self::push_to_site( $site_id );
	}

	/**
	 * Send the owner's profile (or the empty default) to one site.
	 *
	 * @param int $site_id Portal site.
	 * @return true|WP_Error
	 */
	public static function push_to_site( $site_id ) {
		$site = class_exists( 'RW_Sites' ) ? RW_Sites::get_site( (int) $site_id ) : null;
		$row  = is_object( $site ) ? get_object_vars( $site ) : array();
		if ( ! isset( $row['status'], $row['id'], $row['user_id'] ) || 'connected' !== (string) $row['status'] || empty( $row['site_url'] ) ) {
			return new WP_Error( 'rw_branding_site', 'Site not connected.' );
		}
		$id     = (int) $row['id'];
		$url    = (string) $row['site_url'];
		$secret = class_exists( 'RW_Tokens' ) ? RW_Tokens::get_site_secret( $id ) : '';
		if ( empty( $secret ) ) {
			return new WP_Error( 'rw_branding_key', 'No connection key.' );
		}

		$profile = self::profile_for( (int) $row['user_id'] );
		$body    = (string) wp_json_encode(
			array(
				'schema'  => self::SCHEMA,
				'profile' => array() === $profile ? new stdClass() : $profile,
			)
		);
		$result  = new WP_Error( 'rw_connector_unreachable', 'The website could not be reached.' );
		$send    = apply_filters( 'rw_agency_branding_send', array( 'RW_WordPress_Client', 'signed_connector_request' ) );
		foreach ( RW_WordPress_Client::connector_rest_roots( $url ) as $root ) {
			$result = call_user_func( $send, $root, self::ROUTE, 'POST', $body, $id, (string) $secret, 20 );
			if ( ! is_wp_error( $result ) ) {
				break;
			}
		}

		$ok = ! is_wp_error( $result ) && is_array( $result ) && isset( $result['schema'] ) && self::SCHEMA === $result['schema'];
		if ( $ok ) {
			update_option( self::SENT_PREFIX . $id, self::hash( $profile ), false );
			return true;
		}

		return is_wp_error( $result ) ? $result : new WP_Error( 'rw_branding_rejected', 'The website did not accept the branding.' );
	}

	/**
	 * After a heartbeat: send again if what the site has is not current.
	 *
	 * @param mixed $site Portal site row (object).
	 * @return bool Whether a push was queued.
	 */
	public static function maybe_schedule( $site ) {
		$row = is_object( $site ) ? get_object_vars( $site ) : array();
		if ( empty( $row['id'] ) || empty( $row['user_id'] ) ) {
			return false;
		}
		$id   = (int) $row['id'];
		$want = self::hash( self::profile_for( (int) $row['user_id'] ) );
		$sent = get_option( self::SENT_PREFIX . $id, '' );
		// Never sent and nothing custom: the site already shows the default.
		if ( '' === $sent && self::hash( array() ) === $want ) {
			return false;
		}
		if ( $sent === $want || ! function_exists( 'wp_schedule_single_event' ) || wp_next_scheduled( self::HOOK, array( $id ) ) ) {
			return false;
		}
		wp_schedule_single_event( time() + 30, self::HOOK, array( $id ) );

		return true;
	}

	/**
	 * My Account panel.
	 *
	 * @param int $user_id Customer.
	 * @return void
	 */
	public static function render_panel( $user_id ) {
		if ( ! self::enabled_for( $user_id ) || ! class_exists( 'RW_Portal_Account' ) ) {
			return;
		}
		$p     = self::profile_for( $user_id );
		$v     = static function ( $key, $fallback = '' ) use ( $p ) {
			return isset( $p[ $key ] ) ? $p[ $key ] : $fallback;
		};
		$name  = $v( 'name', 'Your agency' );
		$color = $v( 'accent', '#7D4DFF' );

		echo '<section class="rw-maint-panel rw-maint-panel--paper rw-maint-branding" aria-labelledby="rw-maint-branding-title">';
		echo '<h2 id="rw-maint-branding-title">Your branding</h2>';
		echo '<p class="rw-maint-helper">Shown on the login page and admin footer of your clients\' websites, and on their Get support page. Your public websites do not change.</p>';

		echo '<div class="rw-maint-branding-preview" aria-hidden="true" style="--rw-brand-accent:' . esc_attr( $color ) . '">';
		if ( '' !== $v( 'login_logo' ) ) {
			echo '<img src="' . esc_url( $v( 'login_logo' ) ) . '" alt="" width="' . esc_attr( $v( 'logo_width', '200' ) ) . '" height="' . esc_attr( $v( 'logo_height', '60' ) ) . '" />';
		} else {
			echo '<strong>' . esc_html( $name ) . '</strong>';
		}
		echo '<span class="rw-maint-branding-button">Log in</span>';
		echo '<small>' . esc_html( str_replace( '{name}', $name, $v( 'footer', 'Managed by {name}' ) ) ) . '</small>';
		echo '</div>';

		echo '<form class="rw-maint-form" method="post" enctype="multipart/form-data">';
		RW_Portal_Account::action_fields();
		echo '<input type="hidden" name="rw_portal_action" value="save_branding" />';
		$fields = array(
			array( 'rw_brand_name', 'Agency name', 'text', $v( 'name' ), 80, 'Shown as "Maintained by …" on the login page.' ),
			array( 'rw_brand_support_name', 'Support name', 'text', $v( 'support_name' ), 80, 'Shown on the Get support page, for example "Acme Support".' ),
			array( 'rw_brand_url', 'Website link', 'url', $v( 'url' ), 2000, 'Must start with https://.' ),
			array( 'rw_brand_footer', 'Admin footer', 'text', $v( 'footer' ), 120, 'Use {name} for your agency name.' ),
		);
		foreach ( $fields as $f ) {
			echo '<label for="' . esc_attr( $f[0] ) . '">' . esc_html( $f[1] ) . '</label>';
			echo '<input type="' . esc_attr( $f[2] ) . '" id="' . esc_attr( $f[0] ) . '" name="' . esc_attr( $f[0] ) . '" value="' . esc_attr( $f[3] ) . '" maxlength="' . esc_attr( (string) $f[4] ) . '" aria-describedby="' . esc_attr( $f[0] ) . '-help" />';
			echo '<p class="rw-maint-helper" id="' . esc_attr( $f[0] ) . '-help">' . esc_html( $f[5] ) . '</p>';
		}
		echo '<label for="rw_brand_accent">Button colour</label>';
		echo '<input type="color" id="rw_brand_accent" name="rw_brand_accent" value="' . esc_attr( $color ) . '" aria-describedby="rw_brand_accent-help" />';
		echo '<p class="rw-maint-helper" id="rw_brand_accent-help">White text must stay readable on it.</p>';
		echo '<label for="rw_brand_logo">Login logo</label>';
		echo '<input type="file" id="rw_brand_logo" name="rw_brand_logo" accept="image/png,image/jpeg,image/webp" aria-describedby="rw_brand_logo-help" />';
		echo '<p class="rw-maint-helper" id="rw_brand_logo-help">PNG, JPEG or WebP, up to 300 KB, ideally 400 × 120 pixels with a transparent background.</p>';
		echo '<button type="submit" class="rw-maint-button">Save branding</button>';
		echo '</form>';

		if ( array() !== $p ) {
			echo '<form class="rw-maint-form" method="post">';
			RW_Portal_Account::action_fields();
			echo '<input type="hidden" name="rw_portal_action" value="reset_branding" />';
			echo '<button type="submit" class="rw-maint-button-secondary">Go back to ReactWoo branding</button>';
			echo '</form>';
		}
		echo '</section>';
	}

	/**
	 * Admin: turn agency branding on for a customer.
	 *
	 * @param WP_User $user User being edited.
	 * @return void
	 */
	public static function render_user_field( $user ) {
		if ( ! current_user_can( 'manage_options' ) || ! is_object( $user ) ) {
			return;
		}
		wp_nonce_field( 'rw_agency_branding_user', 'rw_agency_branding_nonce' );
		echo '<h2>ReactWoo agency branding</h2><table class="form-table" role="presentation"><tr><th scope="row">Agency</th><td>';
		echo '<label for="rw_agency_branding"><input type="checkbox" id="rw_agency_branding" name="rw_agency_branding" value="1"' . checked( self::enabled_for( (int) $user->ID ), true, false ) . ' /> ';
		echo 'Let this customer set their own branding for their maintained websites</label></td></tr></table>';
	}

	/**
	 * @param int $user_id User being saved.
	 * @return void
	 */
	public static function save_user_field( $user_id ) {
		if ( ! current_user_can( 'manage_options' ) || ! isset( $_POST['rw_agency_branding_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['rw_agency_branding_nonce'] ) ), 'rw_agency_branding_user' ) ) {
			return;
		}
		$was = self::enabled_for( (int) $user_id );
		$now = isset( $_POST['rw_agency_branding'] ) && '1' === sanitize_key( wp_unslash( $_POST['rw_agency_branding'] ) );
		if ( $now ) {
			update_user_meta( (int) $user_id, self::ENABLED_META, '1' );
		} else {
			delete_user_meta( (int) $user_id, self::ENABLED_META );
		}
		if ( $was !== $now ) {
			if ( class_exists( 'RW_Audit' ) ) {
				RW_Audit::log( $now ? 'agency_branding_enabled' : 'agency_branding_disabled', array( 'user_id' => (int) $user_id ) );
			}
			if ( ! $now ) {
				self::push_to_user_sites( (int) $user_id ); // Back to ReactWoo's branding.
			}
		}
	}
}
