<?php
/**
 * Pure initial security hardening controls. No network or filesystem access.
 *
 * @package ReactWoo_Support_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RW_Connector_Security_Controls {
	/**
	 * Assess explicitly observed WordPress configuration flags.
	 * Null means the flag could not be observed. These are hardening
	 * recommendations, not proof of exploitation or full compliance.
	 *
	 * @param bool|null $debug WP_DEBUG.
	 * @param bool|null $display WP_DEBUG_DISPLAY.
	 * @param bool|null $disallow_edit DISALLOW_FILE_EDIT (effective policy).
	 * @return array<string,string> Control ID => observation state.
	 */
	public static function assess( $debug, $display, $disallow_edit ) {
		$debug_state = 'unknown';
		if ( false === $debug || false === $display ) {
			$debug_state = 'pass';
		} elseif ( true === $debug && true === $display ) {
			$debug_state = 'fail';
		}

		return array(
			'wp.debug_display_policy' => $debug_state,
			'wp.file_edit_policy'     => true === $disallow_edit ? 'pass' : ( false === $disallow_edit ? 'fail' : 'unknown' ),
		);
	}
}
