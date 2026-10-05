<?php
/**
 * @package Nili
 */

namespace Nili\Chat;

defined( 'ABSPATH' ) || exit;

class Coupon_Guard {

	const PATTERN = '/\b(?:code|coupon|promo|promotion|voucher)\b[^A-Za-z0-9\n]{0,12}([A-Za-z0-9][A-Za-z0-9_-]{2,31})\b/iu';

	public static function scrub( $text ) {
		$text = (string) $text;

		if ( ! preg_match_all( self::PATTERN, $text, $matches ) ) {
			return $text;
		}

		$fake = array();

		foreach ( array_unique( $matches[1] ) as $candidate ) {
			if ( self::looks_like_code( $candidate ) && ! self::is_real( $candidate ) ) {
				$fake[] = $candidate;
			}
		}

		if ( ! $fake ) {
			return $text;
		}

		$kept = array();

		foreach ( preg_split( '/(?<=[.!?])\s+|\n+/u', $text ) as $sentence ) {
			foreach ( $fake as $code ) {
				if ( false !== stripos( $sentence, $code ) ) {
					continue 2;
				}
			}

			if ( '' !== trim( $sentence ) ) {
				$kept[] = $sentence;
			}
		}

		$kept[] = __( 'I do not have a discount code to share. Any current offers are shown on the store\'s own pages.', 'nili-ai-shopping-assistant' );

		return implode( ' ', $kept );
	}

	private static function looks_like_code( $candidate ) {
		if ( preg_match( '/\d/', $candidate ) ) {
			return true;
		}

		return strtoupper( $candidate ) === $candidate && (bool) preg_match( '/[A-Z]/', $candidate );
	}

	private static function is_real( $code ) {
		if ( ! function_exists( 'wc_get_coupon_id_by_code' ) ) {
			return false;
		}

		$id = (int) wc_get_coupon_id_by_code( $code );

		if ( $id <= 0 ) {
			return false;
		}

		if ( class_exists( 'WC_Coupon' ) ) {
			$coupon  = new \WC_Coupon( $id );
			$expires = $coupon->get_date_expires();

			if ( $expires && $expires->getTimestamp() < time() ) {
				return false;
			}
		}

		return true;
	}
}
