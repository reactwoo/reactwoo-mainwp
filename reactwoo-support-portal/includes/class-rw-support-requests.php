<?php
/**
 * Customer support requests (ReactWoo Connect P2-04, ADR-006).
 *
 * Two ways in, one backend:
 * - a managed site's "Get support" page, sent to
 *   POST /reactwoo/v1/support/requests signed with the site's key;
 * - My Account → Maintenance → Request support, a logged-in form.
 *
 * Both are verified here (site key or account session, ownership, an active
 * plan), rate limited and made idempotent, then filed in ReactWoo Flow with
 * RWF_Intake::create_item(). Request text is never written to the audit log.
 * Contact Support (RG-94) adds a support type, a generated subject, high
 * priority for "Site down / urgent", and site metadata. Mail is not sent
 * from the customer's domain.
 *
 * @package ReactWoo_Support_Portal
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Support_Requests {

	const ROUTE = '/reactwoo/v1/support/requests';

	/** Requests per site per hour, and per day. */
	const SITE_HOURLY_LIMIT = 5;
	const SITE_DAILY_LIMIT  = 20;

	const SUBJECT_MAX     = 150;
	const SUMMARY_MIN     = 3;
	const SUMMARY_MAX     = 80;
	const DESCRIPTION_MIN = 10;
	const DESCRIPTION_MAX = 5000;

	/** How long a receipt is kept, so a retried request gets the same answer. */
	const RECEIPT_TTL = 86400;

	/** A request without its own ID is treated as a repeat within this window (double clicks). */
	const DUPLICATE_WINDOW = 600;

	/**
	 * Categories My Account still offers. Keys match ReactWoo Flow today.
	 *
	 * @return array<string,string>
	 */
	public static function legacy_categories() {
		return array(
			'website_change' => 'Website change',
			'problem'        => 'Report a problem',
			'improvement'    => 'Improve my website',
			'question'       => 'Ask a question',
		);
	}

	/**
	 * Support types from the site's Contact Support page (RG-94).
	 * Flow's get_support_categories() does not list these yet. submit()
	 * files them under flow_category() when Flow refuses the new key.
	 *
	 * @return array<string,string>
	 */
	public static function support_types() {
		return array(
			'backups'     => 'Backups',
			'security'    => 'Security',
			'performance' => 'Performance',
			'bugs'        => 'Bugs',
			'content'     => 'Content',
			'site_down'   => 'Site down / urgent',
			'other'       => 'Other',
		);
	}

	/**
	 * Every category this portal accepts.
	 *
	 * @return array<string,string>
	 */
	public static function categories() {
		return self::legacy_categories() + self::support_types();
	}

	/**
	 * @param string $category Category key.
	 * @return bool
	 */
	public static function is_support_type( $category ) {
		return isset( self::support_types()[ $category ] );
	}

	/**
	 * Category Flow accepts today for a support type it does not list yet.
	 * A type Flow already knows is returned unchanged.
	 *
	 * @param string $category Category key.
	 * @return string
	 */
	public static function flow_category( $category ) {
		$map = array(
			'backups'     => 'problem',
			'security'    => 'problem',
			'performance' => 'problem',
			'bugs'        => 'problem',
			'content'     => 'website_change',
			'site_down'   => 'problem',
			'other'       => 'question',
		);
		$category = sanitize_key( (string) $category );

		return isset( $map[ $category ] ) ? $map[ $category ] : $category;
	}

	/**
	 * Site down / urgent is high. Everything else stays medium.
	 *
	 * @param string $category Category key.
	 * @return string
	 */
	public static function priority_for( $category ) {
		return 'site_down' === $category ? 'high' : 'medium';
	}

	/**
	 * "<Site name> · <Support type>: <short summary>", never over 150 characters.
	 * Kept in step with RW_Connector_Support_Page::build_subject().
	 *
	 * @param string $site_name  Blog name.
	 * @param string $type_label Support type label.
	 * @param string $summary    Short line the client typed.
	 * @return string
	 */
	public static function build_subject( $site_name, $type_label, $summary ) {
		$site_name  = trim( (string) preg_replace( '/\s+/', ' ', (string) $site_name ) );
		$type_label = trim( (string) preg_replace( '/\s+/', ' ', (string) $type_label ) );
		$summary    = trim( (string) preg_replace( '/\s+/', ' ', (string) $summary ) );
		if ( '' === $site_name ) {
			$site_name = 'Website';
		}
		$mid   = ' · ' . $type_label . ': ';
		$max   = self::SUBJECT_MAX;
		$whole = $site_name . $mid . $summary;
		if ( strlen( $whole ) <= $max ) {
			return $whole;
		}
		$room = $max - strlen( $mid );
		if ( $room < 16 ) {
			return substr( $site_name . $mid . $summary, 0, $max );
		}
		$name_room = min( strlen( $site_name ), max( 12, (int) floor( $room / 2 ) ) );
		$sum_room  = $room - $name_room;
		if ( strlen( $summary ) < $sum_room ) {
			$name_room = min( strlen( $site_name ), $room - strlen( $summary ) );
			$sum_room  = $room - $name_room;
		}
		if ( strlen( $site_name ) > $name_room ) {
			$site_name = rtrim( substr( $site_name, 0, $name_room ) );
		}
		if ( strlen( $summary ) > $sum_room ) {
			$summary = rtrim( substr( $summary, 0, $sum_room ) );
		}
		$subject = $site_name . $mid . $summary;
		if ( strlen( $subject ) > $max ) {
			$subject = substr( $subject, 0, $max );
		}

		return $subject;
	}

	/**
	 * Whether requests can be filed (ReactWoo Flow is active on this site).
	 *
	 * @return bool
	 */
	public static function available() {
		return (bool) apply_filters( 'rw_portal_support_flow_available', class_exists( 'RWF_Intake' ) );
	}

	/**
	 * REST: a request from a managed site, signed with that site's key.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error|array<string,mixed>
	 */
	public static function rest_submit( WP_REST_Request $request ) {
		$site_id = absint( $request->get_header( 'x-rw-site-id' ) );
		if ( ! $site_id ) {
			return new WP_Error( 'rw_site_id_missing', 'Site ID header missing.', array( 'status' => 400 ) );
		}

		$verified = RW_Security::verify_signed_request( $request, $site_id );
		if ( is_wp_error( $verified ) ) {
			return $verified;
		}

		$site = RW_Sites::get_site( $site_id );
		if ( ! $site ) {
			return new WP_Error( 'rw_site_unknown', 'Site not found.', array( 'status' => 404 ) );
		}

		$params = (array) $request->get_json_params();

		// A copy of the site (staging clone, moved files) must not file
		// requests as the real site, so the address has to match exactly.
		$reported = isset( $params['site_url'] ) && is_string( $params['site_url'] ) ? RW_Site_Origin::normalise( $params['site_url'] ) : '';
		$expected = RW_Site_Origin::normalise( isset( $site->site_url ) ? (string) $site->site_url : '' );
		if ( '' === $reported || '' === $expected || $reported !== $expected || ! empty( $params['origin_changed'] ) ) {
			self::audit( 'support_request_refused', $site, 'managed_site', array( 'reason' => 'origin_mismatch' ) );
			return new WP_Error( 'rw_site_origin_mismatch', 'This website address does not match the connected site. Reconnect it from your ReactWoo account.', array( 'status' => 409 ) );
		}

		$contact = isset( $params['contact'] ) && is_array( $params['contact'] ) ? $params['contact'] : array();
		$name    = isset( $contact['name'] ) && is_scalar( $contact['name'] ) ? substr( sanitize_text_field( (string) $contact['name'] ), 0, 100 ) : '';
		$email   = isset( $contact['email'] ) && is_scalar( $contact['email'] ) ? sanitize_email( (string) $contact['email'] ) : '';

		$result = self::submit(
			$site,
			'managed_site',
			$params,
			array(
				'name'  => $name,
				'email' => ( '' !== $email && is_email( $email ) ) ? $email : '',
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return rest_ensure_response( $result );
	}

	/**
	 * My Account: a request from the logged-in owner of the site.
	 * The caller has already checked the nonce, action token and ownership.
	 *
	 * @param mixed               $site    Site owned by $user_id.
	 * @param int                 $user_id Customer.
	 * @param array<string,mixed> $input   Form fields.
	 * @return array<string,mixed>|WP_Error Receipt.
	 */
	public static function submit_from_account( $site, $user_id, array $input ) {
		$user = function_exists( 'get_userdata' ) ? get_userdata( (int) $user_id ) : null;

		return self::submit(
			$site,
			'customer_portal',
			$input,
			array(
				'name'  => ( $user && isset( $user->display_name ) ) ? (string) $user->display_name : '',
				'email' => ( $user && isset( $user->user_email ) ) ? (string) $user->user_email : '',
			)
		);
	}

	/**
	 * Shared path: checks, rate limit, idempotency, filing in Flow.
	 *
	 * @param mixed               $site    Managed site.
	 * @param string              $source  customer_portal or managed_site.
	 * @param array<string,mixed> $input   Request fields (support-request.v1).
	 * @param array<string,string> $contact Person asking: name, email.
	 * @return array<string,mixed>|WP_Error support-receipt.v1
	 */
	public static function submit( $site, $source, array $input, array $contact ) {
		$clean = self::validate( $input, $site );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}

		$status = isset( $site->status ) ? (string) $site->status : '';
		if ( 'disconnected' === $status ) {
			self::audit( 'support_request_refused', $site, $source, array( 'reason' => 'disconnected' ) );
			return new WP_Error( 'rw_site_disconnected', 'This website has been disconnected from ReactWoo. Reconnect it from your ReactWoo account.', array( 'status' => 403 ) );
		}

		if ( ! self::site_entitled( $site ) ) {
			self::audit( 'support_request_refused', $site, $source, array( 'reason' => 'not_entitled' ) );
			return new WP_Error( 'rw_support_not_entitled', 'This website does not have an active maintenance plan.', array( 'status' => 403 ) );
		}

		$dedupe = self::dedupe_key( $site, $clean );

		// A repeat of a request we already filed gets the same receipt, even
		// when the site is at its rate limit.
		$cached = get_transient( self::receipt_key( $dedupe ) );
		if ( is_array( $cached ) ) {
			$cached['duplicate'] = true;
			return $cached;
		}

		if ( ! self::available() ) {
			return new WP_Error( 'rw_support_unavailable', 'Support requests can\'t be sent right now. Please email us instead.', array( 'status' => 503 ) );
		}

		$limited = self::rate_limited( (int) $site->id );
		if ( $limited ) {
			self::audit( 'support_request_refused', $site, $source, array( 'reason' => 'rate_limited' ) );
			return new WP_Error( 'rw_support_rate_limited', 'You have sent several requests recently. Please wait a little before sending another, or email us if it is urgent.', array( 'status' => 429, 'retry_after' => $limited ) );
		}

		$owner       = function_exists( 'get_userdata' ) ? get_userdata( (int) $site->user_id ) : null;
		$owner_email = ( $owner && isset( $owner->user_email ) ) ? (string) $owner->user_email : '';
		$categories  = self::categories();
		$host        = (string) wp_parse_url( (string) $site->site_url, PHP_URL_HOST );
		$priority    = self::priority_for( $clean['category'] );
		$reply_to    = self::reply_to( $contact, 'managed_site' === $source ? $clean['admin_email'] : '' );
		$site_name   = '' !== $clean['site_name'] ? $clean['site_name'] : $host;
		if ( self::is_support_type( $clean['category'] ) ) {
			$title       = self::build_subject( $site_name, $categories[ $clean['category'] ], $clean['summary'] );
			$plan        = self::plan_label( $site );
			$description = $clean['description'] . "\n\n" . self::site_details( $clean, $site, $contact, $reply_to, $plan, $priority, $site_name );
			if ( strlen( $description ) > 10000 ) {
				$description = substr( $description, 0, 10000 );
			}
		} else {
			$title       = '' !== $clean['subject'] ? $clean['subject'] : $categories[ $clean['category'] ] . ' – ' . $host;
			$plan        = '';
			$description = $clean['description'];
		}
		$reporter = trim( $contact['name'] . ( '' !== $contact['email'] ? ' <' . $contact['email'] . '>' : '' ) );

		$create = apply_filters( 'rw_portal_support_create_item', 'RWF_Intake::create_item' );
		if ( ! is_callable( $create ) ) {
			return new WP_Error( 'rw_support_unavailable', 'Support requests can\'t be sent right now. Please email us instead.', array( 'status' => 503 ) );
		}

		// Filed in Flow on ReactWoo's site. Do not set a From address on the
		// customer's domain: ReactWoo's mail server would fail SPF/DMARC.
		// from_name is only the display name. reply_to is who Flow should
		// put on Reply-To when it sends its own notification.
		$args    = array(
			'title'             => $title,
			'description'       => $description,
			'source'            => $source,
			'category'          => $clean['category'],
			'support_type'      => $clean['category'],
			'item_type'         => 'support_ticket',
			'product'           => 'managed_maintenance',
			'priority'          => $priority,
			'customer_email'    => $owner_email,
			'customer_user_id'  => (int) $site->user_id,
			'subscription_id'   => isset( $site->subscription_id ) ? (int) $site->subscription_id : 0,
			'managed_site_id'   => (int) $site->id,
			'site_url'          => (string) $site->site_url,
			'site_name'         => $site_name,
			'page_url'          => $clean['page_url'],
			'reporter'          => $reporter,
			'reply_to'          => $reply_to,
			'from_name'         => $site_name,
			'admin_email'       => $clean['admin_email'],
			'maintenance_plan'  => $plan,
			'dedupe_key'        => $dedupe,
			'environment'       => $clean['environment'],
		);
		$created = call_user_func( $create, $args );
		if ( is_wp_error( $created ) && 'rwf_invalid_category' === $created->get_error_code() ) {
			$fallback = self::flow_category( $clean['category'] );
			if ( $fallback !== $args['category'] ) {
				$args['category'] = $fallback;
				$created          = call_user_func( $create, $args );
			}
		}

		if ( is_wp_error( $created ) ) {
			$code = $created->get_error_code();
			self::audit( 'support_request_failed', $site, $source, array( 'reason' => sanitize_key( (string) $code ) ) );
			if ( 'rwf_dedupe_busy' === $code ) {
				return new WP_Error( 'rw_support_busy', 'We are already saving this request. Please wait a moment.', array( 'status' => 409 ) );
			}
			return new WP_Error( 'rw_support_unavailable', 'Your request could not be saved. Please try again, or email us.', array( 'status' => 503 ) );
		}
		if ( ! is_array( $created ) || empty( $created['item_id'] ) ) {
			return new WP_Error( 'rw_support_unavailable', 'Your request could not be saved. Please try again, or email us.', array( 'status' => 503 ) );
		}

		$receipt = array(
			'schema'      => 'support-receipt.v1',
			'reference'   => 'RW-' . (int) $created['item_id'],
			'status'      => 'received',
			'duplicate'   => empty( $created['created'] ),
			'category'    => $clean['category'],
			'received_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
		);

		set_transient( self::receipt_key( $dedupe ), $receipt, self::RECEIPT_TTL );
		if ( ! empty( $created['created'] ) ) {
			self::count_request( (int) $site->id );
		}

		self::audit(
			'support_request_created',
			$site,
			$source,
			array(
				'flow_item_id' => (int) $created['item_id'],
				'category'     => $clean['category'],
				'duplicate'    => $receipt['duplicate'],
			)
		);

		return $receipt;
	}

	/**
	 * Validate support-request.v1 fields.
	 *
	 * @param array<string,mixed> $input Raw fields.
	 * @param mixed               $site  Site the request is about.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function validate( array $input, $site ) {
		$text = static function ( $key ) use ( $input ) {
			return isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ? (string) $input[ $key ] : '';
		};

		$category    = sanitize_key( $text( 'category' ) );
		$description = trim( sanitize_textarea_field( $text( 'description' ) ) );
		$subject     = trim( sanitize_text_field( $text( 'subject' ) ) );
		$summary     = trim( sanitize_text_field( $text( 'summary' ) ) );
		$site_name   = trim( sanitize_text_field( $text( 'site_name' ) ) );
		$admin_email = sanitize_email( $text( 'admin_email' ) );
		$page_url    = trim( $text( 'page_url' ) );
		$request_id  = trim( $text( 'request_id' ) );

		if ( ! isset( self::categories()[ $category ] ) ) {
			return self::invalid( 'category', 'Choose what your request is about.' );
		}
		if ( strlen( $summary ) > self::SUMMARY_MAX ) {
			$summary = substr( $summary, 0, self::SUMMARY_MAX );
		}
		if ( self::is_support_type( $category ) ) {
			$summary_len = function_exists( 'mb_strlen' ) ? mb_strlen( $summary ) : strlen( $summary );
			if ( $summary_len < self::SUMMARY_MIN ) {
				return self::invalid( 'summary', 'Add a short line about what this is about.' );
			}
		} elseif ( strlen( $subject ) > self::SUBJECT_MAX ) {
			return self::invalid( 'subject', 'Please keep the subject under 150 characters.' );
		}
		if ( strlen( $site_name ) > 100 ) {
			$site_name = substr( $site_name, 0, 100 );
		}
		if ( '' !== $admin_email && ! is_email( $admin_email ) ) {
			$admin_email = '';
		}
		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $description ) : strlen( $description );
		if ( $length < self::DESCRIPTION_MIN ) {
			return self::invalid( 'description', 'Tell us a little more about what you need (at least 10 characters).' );
		}
		if ( $length > self::DESCRIPTION_MAX ) {
			return self::invalid( 'description', 'Please keep your request under 5,000 characters.' );
		}
		if ( '' !== $request_id && ! preg_match( '/^[A-Za-z0-9-]{8,64}$/', $request_id ) ) {
			return self::invalid( 'request_id', 'The request ID is not valid.' );
		}

		if ( '' !== $page_url ) {
			$page_host = strtolower( (string) wp_parse_url( $page_url, PHP_URL_HOST ) );
			$site_host = strtolower( (string) wp_parse_url( isset( $site->site_url ) ? (string) $site->site_url : '', PHP_URL_HOST ) );
			$scheme    = strtolower( (string) wp_parse_url( $page_url, PHP_URL_SCHEME ) );
			if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || '' === $page_host || $page_host !== $site_host || strlen( $page_url ) > 2000 ) {
				return self::invalid( 'page_url', 'The page address must be a page on this website.' );
			}
			$page_url = esc_url_raw( $page_url );
		}

		$environment = array();
		if ( isset( $input['environment'] ) && is_array( $input['environment'] ) ) {
			$map = array(
				'wp_version'        => 'wordpress_version',
				'php_version'       => 'php_version',
				'connector_version' => 'plugin_version',
				'theme'             => 'theme',
			);
			foreach ( $map as $from => $to ) {
				if ( isset( $input['environment'][ $from ] ) && is_scalar( $input['environment'][ $from ] ) ) {
					$environment[ $to ] = substr( sanitize_text_field( (string) $input['environment'][ $from ] ), 0, 100 );
				}
			}
		}

		return array(
			'category'    => $category,
			'description' => $description,
			'subject'     => $subject,
			'summary'     => $summary,
			'site_name'   => $site_name,
			'admin_email' => $admin_email,
			'page_url'    => $page_url,
			'request_id'  => $request_id,
			'environment' => $environment,
		);
	}

	/**
	 * Reply-To for Flow's notification: the person who wrote the request,
	 * or the client site's admin email when that person has none.
	 *
	 * @param array<string,string> $contact     Name and email.
	 * @param string               $admin_email Client site admin email, or ''.
	 * @return string
	 */
	public static function reply_to( array $contact, $admin_email ) {
		$email = isset( $contact['email'] ) ? sanitize_email( (string) $contact['email'] ) : '';
		if ( '' !== $email && is_email( $email ) ) {
			return $email;
		}
		$admin = sanitize_email( (string) $admin_email );

		return ( '' !== $admin && is_email( $admin ) ) ? $admin : '';
	}

	/**
	 * Verified maintenance plan name for the site's subscription.
	 * A filter may supply it in tests. The client's own words are not used.
	 *
	 * @param mixed $site Managed site.
	 * @return string
	 */
	public static function plan_label( $site ) {
		$filtered = apply_filters( 'rw_portal_support_plan_label', null, $site );
		if ( is_string( $filtered ) ) {
			return substr( sanitize_text_field( $filtered ), 0, 80 );
		}
		$sub_id = ( is_object( $site ) && isset( $site->subscription_id ) ) ? (int) $site->subscription_id : 0;
		if ( $sub_id <= 0 || ! function_exists( 'wcs_get_subscription' ) || ! class_exists( 'RW_Maintenance_Entitlements' ) ) {
			return '';
		}
		$entitlement = RW_Maintenance_Entitlements::resolve( wcs_get_subscription( $sub_id ) );
		if ( is_wp_error( $entitlement ) || empty( $entitlement['plan_key'] ) || 'none' === $entitlement['plan_key'] ) {
			return '';
		}

		return ucwords( str_replace( array( '-', '_' ), ' ', (string) $entitlement['plan_key'] ) ) . ' Maintenance';
	}

	/**
	 * Staff-visible block stored with the customer's message. Flow keeps the
	 * description even when it drops fields it does not know yet.
	 *
	 * @param array<string,mixed>  $clean     Validated fields.
	 * @param mixed                $site      Managed site.
	 * @param array<string,string> $contact   Person asking.
	 * @param string               $reply_to  Reply-To address.
	 * @param string               $plan      Plan name, or ''.
	 * @param string               $priority  Flow priority.
	 * @param string               $site_name Site title.
	 * @return string
	 */
	private static function site_details( array $clean, $site, array $contact, $reply_to, $plan, $priority, $site_name ) {
		$types = self::support_types();
		$type  = isset( $types[ $clean['category'] ] ) ? $types[ $clean['category'] ] : (string) $clean['category'];
		$who   = trim( ( isset( $contact['name'] ) ? (string) $contact['name'] : '' ) . ( ! empty( $contact['email'] ) ? ' <' . $contact['email'] . '>' : '' ) );
		$wp    = isset( $clean['environment']['wordpress_version'] ) ? (string) $clean['environment']['wordpress_version'] : '';
		$php   = isset( $clean['environment']['php_version'] ) ? (string) $clean['environment']['php_version'] : '';
		$lines = array(
			'Site details',
			'Site name: ' . $site_name,
			'Site URL: ' . ( is_object( $site ) && isset( $site->site_url ) ? (string) $site->site_url : '' ),
			'Support type: ' . $type,
			'Maintenance plan: ' . ( '' !== $plan ? $plan : 'Not recorded' ),
			'Sent by: ' . $who,
			'Admin email: ' . (string) $clean['admin_email'],
			'Reply-To: ' . $reply_to,
			'WordPress: ' . $wp,
			'PHP: ' . $php,
			'Priority: ' . $priority,
		);

		return implode( "\n", $lines );
	}

	/**
	 * Idempotency key shared with Flow. The caller's request ID if given,
	 * otherwise the content within a short window, so a double click or a
	 * retried post doesn't file two requests.
	 *
	 * @param mixed               $site  Site.
	 * @param array<string,mixed> $clean Validated fields.
	 * @return string
	 */
	public static function dedupe_key( $site, array $clean ) {
		if ( '' !== $clean['request_id'] ) {
			return 'portal:site:' . (int) $site->id . ':req:' . $clean['request_id'];
		}
		$bucket = (int) floor( time() / self::DUPLICATE_WINDOW );

		return 'portal:site:' . (int) $site->id . ':hash:' . substr( hash( 'sha256', $clean['category'] . '|' . $clean['description'] . '|' . $bucket ), 0, 32 );
	}

	/**
	 * Seconds until the site may send another request, or 0.
	 *
	 * @param int $site_id Site.
	 * @return int
	 */
	public static function rate_limited( $site_id ) {
		$now   = time();
		$hour  = (int) get_transient( self::counter_key( $site_id, 'h', $now ) );
		$day   = (int) get_transient( self::counter_key( $site_id, 'd', $now ) );
		if ( $day >= self::SITE_DAILY_LIMIT ) {
			return 86400 - ( $now % 86400 );
		}
		if ( $hour >= self::SITE_HOURLY_LIMIT ) {
			return 3600 - ( $now % 3600 );
		}

		return 0;
	}

	/**
	 * @param int $site_id Site.
	 * @return void
	 */
	private static function count_request( $site_id ) {
		$now = time();
		foreach ( array( 'h' => 3600, 'd' => 86400 ) as $window => $ttl ) {
			$key = self::counter_key( $site_id, $window, $now );
			set_transient( $key, (int) get_transient( $key ) + 1, $ttl );
		}
	}

	/**
	 * @param int    $site_id Site.
	 * @param string $window  h or d.
	 * @param int    $now     Time.
	 * @return string
	 */
	private static function counter_key( $site_id, $window, $now ) {
		$bucket = 'h' === $window ? (int) floor( $now / 3600 ) : (int) floor( $now / 86400 );

		return 'rw_sr_' . $window . '_' . (int) $site_id . '_' . $bucket;
	}

	/**
	 * @param string $dedupe Dedupe key.
	 * @return string
	 */
	private static function receipt_key( $dedupe ) {
		return 'rw_sr_receipt_' . md5( $dedupe );
	}

	/**
	 * The site's subscription is an active maintenance plan for its owner.
	 *
	 * @param mixed  $site Site.
	 * @return bool
	 */
	private static function site_entitled( $site ) {
		$user_id = isset( $site->user_id ) ? (int) $site->user_id : 0;
		$sub_id  = isset( $site->subscription_id ) ? (int) $site->subscription_id : 0;
		$ids     = ( $user_id > 0 && class_exists( 'RW_Portal_Account' ) ) ? RW_Portal_Account::entitled_subscription_ids( $user_id ) : array();

		return (bool) apply_filters( 'rw_portal_support_entitled', $sub_id > 0 && in_array( $sub_id, $ids, true ), $site );
	}

	/**
	 * @param string $field   Field.
	 * @param string $message Customer message.
	 * @return WP_Error
	 */
	private static function invalid( $field, $message ) {
		return new WP_Error( 'rw_support_invalid', $message, array( 'status' => 400, 'field' => $field ) );
	}

	/**
	 * Audit without request text.
	 *
	 * @param string              $event  Event.
	 * @param mixed               $site   Site.
	 * @param string              $source Source.
	 * @param array<string,mixed> $extra  Extra fields.
	 * @return void
	 */
	private static function audit( $event, $site, $source, array $extra ) {
		if ( ! class_exists( 'RW_Audit' ) ) {
			return;
		}
		RW_Audit::log(
			$event,
			array_merge(
				array(
					'managed_site_id' => isset( $site->id ) ? (int) $site->id : 0,
					'user_id'         => isset( $site->user_id ) ? (int) $site->user_id : 0,
					'source'          => $source,
				),
				$extra
			)
		);
	}
}
