<?php
/**
 * @package Nili
 */

namespace Nili\Seo;

defined( 'ABSPATH' ) || exit;

class Privacy_Mask {

	const DIGIT = '0-9\x{0660}-\x{0669}\x{06F0}-\x{06F9}';

	const WORD = '[\p{L}\p{N}._%+\-]+';

	const HOST = '[\p{L}\p{N}\-]+';

	const SPELLED_AT = '(?:\s*[(\[{]\s*(?:at|arroba)\s*[)\]}]\s*|\s+(?:at|arroba)\s+)';

	const BRACKETED_AT = '\s*[(\[{]\s*(?:at|arroba)\s*[)\]}]\s*';

	const SPELLED_DOT = '(?:\s*[(\[{]\s*(?:dot|punto|ponto|punkt)\s*[)\]}]\s*|\s+(?:dot|punto|ponto|punkt)\s+)';

	const MAIL_HOSTS = '(?:gmail|googlemail|yahoo|hotmail|outlook|live|icloud|aol|proton|protonmail|gmx|mail)';

	const WEB_ENDINGS = '(?:com|net|org|info|biz|io|co|xyz|shop|store|site|online|top|club|app)';

	const PASSPORT = '/(?<![\p{L}\p{N}])(passport|pasaporte|passeport|passaporto|reisepass|paspoort|پاسپورت|گذرنامه|جواز سفر)((?:\s+(?:number|no\.?|num|nr\.?|numero|número|numéro))?(?:\s+(?:is|es|est))?[\s:#.\-]*)([\p{L}\p{N}]{6,12})(?![\p{L}\p{N}])/iu';

	/**
	 * @param string $text Shopper text.
	 * @return string
	 */
	public static function mask( $text ) {
		$labels = array(
			'email'    => __( '[email hidden]', 'nili-ai-shopping-assistant' ),
			'link'     => __( '[link hidden]', 'nili-ai-shopping-assistant' ),
			'bank'     => __( '[bank account number hidden]', 'nili-ai-shopping-assistant' ),
			'card'     => __( '[card number hidden]', 'nili-ai-shopping-assistant' ),
			'passport' => __( '[passport number hidden]', 'nili-ai-shopping-assistant' ),
			'phone'    => __( '[phone number hidden]', 'nili-ai-shopping-assistant' ),
		);

		return trim( (string) preg_replace( '/\s+/u', ' ', self::replace( $text, $labels ) ) );
	}

	/**
	 * @param string $text Shopper text.
	 * @return string
	 */
	public static function strip( $text ) {
		$labels = array_fill_keys( array( 'email', 'link', 'bank', 'card', 'passport', 'phone' ), ' ' );

		return trim( (string) preg_replace( '/\s+/u', ' ', self::replace( $text, $labels ) ) );
	}

	/**
	 * @param string $text   Shopper text.
	 * @param array  $labels What stands in for each kind of detail.
	 * @return string
	 */
	private static function replace( $text, array $labels ) {
		$text = self::emails( (string) $text, $labels['email'] );
		$text = self::links( $text, $labels['link'] );
		$text = self::banks( $text, $labels['bank'] );
		$text = self::cards( $text, $labels['card'] );
		$text = self::passports( $text, $labels['passport'] );

		return self::phones( $text, $labels['phone'] );
	}

	/**
	 * @param string $text  Shopper text.
	 * @param string $label Stands in for an address.
	 * @return string
	 */
	private static function emails( $text, $label ) {
		$start    = '(?<![\p{L}\p{N}])';
		$domain   = self::HOST . '(?:(?:' . self::SPELLED_DOT . '|\.)' . self::HOST . ')*(?:' . self::SPELLED_DOT . '|\.)\p{L}{2,}';
		$patterns = array(
			'/' . self::WORD . '@' . self::HOST . '(?:\.' . self::HOST . ')+/u',
			'/' . $start . self::WORD . '(?:' . self::SPELLED_DOT . '[\p{L}\p{N}_%+\-]+){1,4}' . self::SPELLED_AT . $domain . '/iu',
			'/' . $start . self::WORD . self::SPELLED_AT . self::HOST . '(?:' . self::SPELLED_DOT . self::HOST . ')*' . self::SPELLED_DOT . '\p{L}{2,}/iu',
			'/' . $start . self::WORD . self::BRACKETED_AT . self::HOST . '(?:\.' . self::HOST . ')+/iu',
			'/' . $start . self::WORD . '\s+(?:at|arroba)\s+' . self::MAIL_HOSTS . '(?:\.' . self::HOST . ')+/iu',
		);

		foreach ( $patterns as $pattern ) {
			$text = (string) preg_replace( $pattern, $label, $text );
		}

		return $text;
	}

	/**
	 * @param string $text  Shopper text.
	 * @param string $label Stands in for a link.
	 * @return string
	 */
	private static function links( $text, $label ) {
		$text = (string) preg_replace( '~(?:https?://|www\.)[^\s<>"\']+~iu', $label, $text );

		return (string) preg_replace(
			'~(?<![\p{L}\p{N}@.\-])' . self::HOST . '(?:\.' . self::HOST . ')*\.(?:\p{L}{2,}/[^\s<>"\']*|' . self::WEB_ENDINGS . '(?![\p{L}\p{N}]))~iu',
			$label,
			$text
		);
	}

	/**
	 * @param string $text  Shopper text.
	 * @param string $label Stands in for an account number.
	 * @return string
	 */
	private static function banks( $text, $label ) {
		return (string) preg_replace_callback(
			'/(?<![\p{L}\p{N}])[A-Z]{2}[0-9]{2}(?:[ \-]?[A-Z0-9]){11,30}(?![\p{L}\p{N}])/u',
			static function ( $match ) use ( $label ) {
				return self::is_bank_account( $match[0] ) ? $label : $match[0];
			},
			$text
		);
	}

	/**
	 * @param string $value Possible IBAN.
	 * @return bool
	 */
	private static function is_bank_account( $value ) {
		$plain = str_replace( array( ' ', '-' ), '', $value );
		$left  = 0;

		foreach ( str_split( substr( $plain, 4 ) . substr( $plain, 0, 4 ) ) as $char ) {
			$digits = ctype_digit( $char ) ? $char : (string) ( ord( $char ) - 55 );

			foreach ( str_split( $digits ) as $digit ) {
				$left = ( $left * 10 + (int) $digit ) % 97;
			}
		}

		return 1 === $left;
	}

	/**
	 * @param string $text  Shopper text.
	 * @param string $label Stands in for a card number.
	 * @return string
	 */
	private static function cards( $text, $label ) {
		return (string) preg_replace_callback(
			'/(?<![\p{L}\p{N}])[' . self::DIGIT . '](?:[ \-]?[' . self::DIGIT . ']){12,18}(?![\p{L}\p{N}])/u',
			static function ( $match ) use ( $label ) {
				return self::is_card( $match[0] ) ? $label : $match[0];
			},
			$text
		);
	}

	/**
	 * @param string $value Possible card number.
	 * @return bool
	 */
	private static function is_card( $value ) {
		preg_match_all( '/[' . self::DIGIT . ']/u', $value, $found );

		$sum   = 0;
		$place = 0;

		foreach ( array_reverse( $found[0] ) as $char ) {
			$code  = \Nili\Text_Codes::ord( $char );
			$digit = $code >= 0x06F0 ? $code - 0x06F0 : ( $code >= 0x0660 ? $code - 0x0660 : $code - 48 );

			if ( 1 === $place % 2 ) {
				$digit = $digit > 4 ? $digit * 2 - 9 : $digit * 2;
			}

			$sum += $digit;
			++$place;
		}

		return 0 === $sum % 10;
	}

	/**
	 * @param string $text  Shopper text.
	 * @param string $label Stands in for a passport number.
	 * @return string
	 */
	private static function passports( $text, $label ) {
		return (string) preg_replace_callback(
			self::PASSPORT,
			static function ( $match ) use ( $label ) {
				return preg_match( '/[' . self::DIGIT . ']/u', $match[3] ) ? $match[1] . ' ' . $label : $match[0];
			},
			$text
		);
	}

	/**
	 * @param string $text  Shopper text.
	 * @param string $label Stands in for a phone number.
	 * @return string
	 */
	private static function phones( $text, $label ) {
		return (string) preg_replace_callback(
			'/(?<![\p{L}\p{N}])\+?\(?[' . self::DIGIT . '][' . self::DIGIT . '\s().\-]{5,}[' . self::DIGIT . '](?![\p{L}\p{N}])/u',
			static function ( $match ) use ( $label ) {
				$digits = (int) preg_match_all( '/[' . self::DIGIT . ']/u', $match[0] );

				return $digits >= 7 ? $label : $match[0];
			},
			$text
		);
	}
}
