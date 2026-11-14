<?php
/**
 * @package Nili
 */

namespace Nili;

defined( 'ABSPATH' ) || exit;

class Text_Codes {

	public static function ord( $char ) {
		$char = (string) $char;

		if ( function_exists( 'mb_ord' ) ) {
			return (int) mb_ord( $char, 'UTF-8' );
		}

		return self::from_bytes( $char );
	}

	public static function from_bytes( $char ) {
		$bytes = array_values( (array) unpack( 'C*', $char ) );
		$first = isset( $bytes[0] ) ? (int) $bytes[0] : 0;

		if ( $first < 0x80 ) {
			return $first;
		}

		if ( $first < 0xE0 && isset( $bytes[1] ) ) {
			return ( ( $first & 0x1F ) << 6 ) | ( $bytes[1] & 0x3F );
		}

		if ( $first < 0xF0 && isset( $bytes[2] ) ) {
			return ( ( $first & 0x0F ) << 12 ) | ( ( $bytes[1] & 0x3F ) << 6 ) | ( $bytes[2] & 0x3F );
		}

		if ( isset( $bytes[3] ) ) {
			return ( ( $first & 0x07 ) << 18 ) | ( ( $bytes[1] & 0x3F ) << 12 ) | ( ( $bytes[2] & 0x3F ) << 6 ) | ( $bytes[3] & 0x3F );
		}

		return 0;
	}
}
