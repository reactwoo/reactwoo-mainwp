<?php
/**
 * Minimal WP-CLI stub for static analysis only.
 */

class WP_CLI {
	/**
	 * @param string $name     Command.
	 * @param mixed  $callable Handler.
	 * @return bool
	 */
	public static function add_command( $name, $callable ) {
		return true;
	}

	/**
	 * @param string $message Message.
	 * @return void
	 */
	public static function log( $message ) {}

	/**
	 * @param string $message Message.
	 * @return void
	 */
	public static function success( $message ) {}

	/**
	 * @param string $message Message.
	 * @return never
	 */
	public static function error( $message ) {
		exit( 1 );
	}

	/**
	 * @param string $message Message.
	 * @return void
	 */
	public static function warning( $message ) {}

	/**
	 * @param int $code Exit code.
	 * @return never
	 */
	public static function halt( $code ) {
		exit( (int) $code );
	}
}
