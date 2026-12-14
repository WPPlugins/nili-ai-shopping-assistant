<?php
/**
 * @package Nili
 */

namespace Nili;

defined( 'ABSPATH' ) || exit;

class Memo {

	private static $values = array();

	public static function active() {
		if ( ! function_exists( 'is_admin' ) || ! is_admin() ) {
			return false;
		}

		if ( ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) || ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) ) {
			return false;
		}

		return ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) && 'GET' === strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	}

	public static function remember( $method, array $args, callable $fresh ) {
		if ( ! self::active() ) {
			return $fresh();
		}

		$key = $method . '|' . md5( (string) wp_json_encode( $args ) );

		if ( ! array_key_exists( $key, self::$values ) ) {
			self::$values[ $key ] = $fresh();
		}

		return self::$values[ $key ];
	}

	public static function flush() {
		self::$values = array();
	}
}
