<?php
/**
 * @package Nili
 */

namespace Nili\Seo;

defined( 'ABSPATH' ) || exit;

class Text {

	const WIDE = '\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}';

	/**
	 * @param string $text Plain text.
	 * @return int
	 */
	public static function word_count( $text ) {
		$text  = (string) $text;
		$wide  = (int) preg_match_all( '/[' . self::WIDE . ']/u', $text );
		$rest  = (string) preg_replace( '/[' . self::WIDE . ']+/u', ' ', $text );
		$words = (int) preg_match_all( '/[\p{L}\p{N}][\p{L}\p{N}\p{M}\'\x{2019}-]*/u', $rest );

		return $words + (int) ceil( $wide / 2 );
	}

	/**
	 * @param string $text Plain text.
	 * @return int
	 */
	public static function width( $text ) {
		$text = (string) $text;

		return mb_strlen( $text ) + (int) preg_match_all( '/[' . self::WIDE . ']/u', $text );
	}

	/**
	 * @param string $text Plain text.
	 * @return string
	 */
	public static function normal( $text ) {
		return trim( (string) preg_replace( '/\s+/u', ' ', mb_strtolower( (string) $text ) ) );
	}

	/**
	 * @param string $text Plain text.
	 * @return string
	 */
	public static function hash( $text ) {
		$normal = self::normal( $text );

		return '' === $normal ? '' : md5( $normal );
	}

	/**
	 * @param string $text  Plain text.
	 * @param int    $limit Characters.
	 * @return string
	 */
	public static function clip( $text, $limit ) {
		$text = trim( (string) $text );

		if ( mb_strlen( $text ) <= $limit ) {
			return $text;
		}

		return rtrim( mb_substr( $text, 0, $limit - 3 ) ) . '...';
	}
}
