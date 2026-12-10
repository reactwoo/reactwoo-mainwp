<?php
/**
 * Stub of the site-management plugin's branding, copied from MainWP Child
 * 6.5.1 (WP.org zip sha256 bf268702...5e1d, same on staging):
 * class/class-mainwp-child-branding.php line 11 (namespace), line 25 (class),
 * lines 1100-1102 (hook registration in branding_init()), lines 1361-1366
 * (the callback). That release defines no version constant for the plugin.
 */

namespace MainWP\Child {

class MainWP_Child_Branding {

	/** @var array<string,mixed> */
	public $child_branding_options;

	public function __construct( array $opts ) {
		$this->child_branding_options = $opts;
	}

	public function get_extra_options() {
		$extra = array();
		if ( isset( $this->child_branding_options['extra_settings'] ) && is_array( $this->child_branding_options['extra_settings'] ) ) {
			$extra = $this->child_branding_options['extra_settings'];
		}
		return $extra;
	}

	/** As branding_init(), lines 1061-1103 of 6.5.1. */
	public function branding_init() {
		$extra_setting = $this->get_extra_options();
		$opts          = $this->child_branding_options;

		if ( ! empty( $opts['cancelled_branding'] ) ) {
			return;
		}
		if ( ! isset( $opts['branding_ext_enabled'] ) || 'Y' !== $opts['branding_ext_enabled'] ) {
			return;
		}
		if ( ! isset( $opts['disable_wp_branding'] ) || 'Y' !== $opts['disable_wp_branding'] ) {
			if ( isset( $extra_setting['dashboard_footer'] ) && ! empty( $extra_setting['dashboard_footer'] ) ) {
				add_filter( 'admin_footer_text', array( &$this, 'admin_footer_text' ), 14 );
			}
		}
	}

	/** Lines 1361-1366 of 6.5.1: echoes and returns null. */
	public function admin_footer_text() {
		$extra_setting = $this->get_extra_options();
		if ( isset( $extra_setting['dashboard_footer'] ) && ! empty( $extra_setting['dashboard_footer'] ) ) {
			echo wp_kses_post( nl2br( stripslashes( $extra_setting['dashboard_footer'] ) ) );
		}
	}
}
}

namespace {

/** Minimal WP_Hook: stores callbacks by priority like WordPress. */
	class RW_Test_Hook {
		/** @var array<int,array<string,array<string,mixed>>> */
		public $callbacks = array();

		public function add( $function, $priority ) {
			$this->callbacks[ (int) $priority ][] = array(
				'function'      => $function,
				'accepted_args' => 1,
			);
		}

		public function apply( $value ) {
			ksort( $this->callbacks );
			foreach ( $this->callbacks as $callbacks ) {
				foreach ( $callbacks as $cb ) {
					$value = call_user_func( $cb['function'], $value );
				}
			}
			return $value;
		}
	}
}
