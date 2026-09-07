<?php
/**
 * Minimal logging that never leaks credentials.
 *
 * @package Nili
 */

namespace Nili;

defined( 'ABSPATH' ) || exit;

/**
 * Writes to the WordPress debug log when WP_DEBUG_LOG is on, and keeps a short
 * ring buffer of recent errors for the admin diagnostics panel.
 */
class Logger {

	const RECENT_OPTION = 'nili_recent_errors';
	const RECENT_LIMIT  = 20;

	/**
	 * Record an error, both to the debug log and the admin-visible buffer.
	 *
	 * @param string $message Human readable summary.
	 * @param array  $context Extra detail; scrubbed before storage.
	 * @return void
	 */
	public static function error( $message, array $context = array() ) {
		self::write( 'error', $message, $context );

		$recent = get_option( self::RECENT_OPTION, array() );
		if ( ! is_array( $recent ) ) {
			$recent = array();
		}

		array_unshift(
			$recent,
			array(
				'time'    => time(),
				'message' => (string) $message,
				'context' => self::scrub( $context ),
			)
		);

		update_option( self::RECENT_OPTION, array_slice( $recent, 0, self::RECENT_LIMIT ), false );
	}

	/**
	 * Record a debug line. No-op unless WP_DEBUG is enabled.
	 *
	 * @param string $message Human readable summary.
	 * @param array  $context Extra detail.
	 * @return void
	 */
	public static function debug( $message, array $context = array() ) {
		if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) {
			return;
		}

		self::write( 'debug', $message, $context );
	}

	/**
	 * Read the recent-error buffer.
	 *
	 * @return array
	 */
	public static function recent() {
		$recent = get_option( self::RECENT_OPTION, array() );

		return is_array( $recent ) ? $recent : array();
	}

	/**
	 * Empty the recent-error buffer.
	 *
	 * @return void
	 */
	public static function clear() {
		delete_option( self::RECENT_OPTION );
	}

	/**
	 * Emit one line to the PHP error log.
	 *
	 * @param string $level   Severity label.
	 * @param string $message Summary.
	 * @param array  $context Extra detail.
	 * @return void
	 */
	private static function write( $level, $message, array $context ) {
		if ( ! defined( 'WP_DEBUG_LOG' ) || ! WP_DEBUG_LOG ) {
			return;
		}

		$line = sprintf( '[Nili] [%s] %s', $level, $message );
		if ( $context ) {
			$line .= ' ' . wp_json_encode( self::scrub( $context ) );
		}

		error_log( $line ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}

	/**
	 * Redact anything that looks like a credential before it is written down.
	 *
	 * @param array $context Raw context.
	 * @return array
	 */
	private static function scrub( array $context ) {
		$secret_keys = array( 'api_key', 'key', 'authorization', 'token', 'secret', 'password' );

		foreach ( $context as $key => $value ) {
			if ( in_array( strtolower( (string) $key ), $secret_keys, true ) ) {
				$context[ $key ] = '[redacted]';
				continue;
			}

			if ( is_array( $value ) ) {
				$context[ $key ] = self::scrub( $value );
				continue;
			}

			if ( is_string( $value ) ) {
				// Catch keys pasted into free-text fields such as error bodies.
				$context[ $key ] = preg_replace( '/\b(sk-|sk-ant-)[A-Za-z0-9_\-]{12,}/', '[redacted]', $value );
			}
		}

		return $context;
	}
}
