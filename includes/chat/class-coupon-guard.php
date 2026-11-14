<?php
/**
 * @package Nili
 */

namespace Nili\Chat;

defined( 'ABSPATH' ) || exit;

class Coupon_Guard {

	const KEYWORDS = '/\b(?:c[o0]des?|coupons?|promo|promotions?|vouchers?|discounts?|rabatt(?:code)?|gutschein(?:code)?|c[oó]digo(?!\s+(?:d[eo]\s+)?(?:postal|barras|produto|producto|rastreamento|seguimiento)\b)|cup[oó]n|cupons?|cupom|cup[aã]o|cup[oõ]es|descontos?|sconto|r[eé]duction|remise|korting(?:en|s?code|sbon)?|kuponcode|actiecode|waardebon|[iİ]ndirim\w*|kupon\w*|promosyon\w*|promocyjn\w*|rabat\w*|zni[zż]k\w*|(?<!ürün )(?<!urun )(?<!posta )(?<!renk )(?<!stok )(?<!model )(?<!barkod )kod(?:u|em|la|le|unu|una|uyla|uyle|unuz)?(?!\s+(?:pocztow\w*|produktu|towaru|kreskow\w*)\b)|alennus\w*|alekoodi\w*|kuponki\w*|промокод\w*|промо-код\w*|купон\w*|скидк\w*|скидочн\w*|ваучер\w*)\b|(?<!\p{Arabic})[وبلف]?(?:ال)?(?:كود(?!\s+(?:ال)?(?:منتج|بريد))|كوبون|قسيمة|خصم|تخفيض)|تخف[یي]ف|[کك]وپن|优惠|優惠|折扣|打折|促[销銷][码碼]|[兑兌][换換][码碼]|代金券|クーポン|割引|値引|プロモコード|プロモーションコード|ส่วนลด|คูปอง|קופון|הנחה|쿠폰|할인|\d\s*[%％٪]|\boff\b/iu';

	const PROMO_TOKEN = '/(?<![A-Za-z0-9_-])(?:SAVE|DEAL|WELCOME|FREE|PROMO|SALE|EXTRA|BONUS|GIFT|VIP)-?\d{1,3}(?![A-Za-z0-9_-])/';

	const TOKEN = '/(?<![A-Za-z0-9_-])([A-Za-z0-9][A-Za-z0-9_-]{2,31})(?![A-Za-z0-9_-])/u';

	const AFTER_KEYWORD = '/\b(?:codes?|coupons?|promo|vouchers?|rabattcode|gutscheincode|c[oó]digo|cup[oó]n|kod)\b[^A-Za-z0-9\n]{0,12}([A-Za-z0-9][A-Za-z0-9_-]{2,31})(?![A-Za-z0-9_-])/iu';

	const MEASURE = '/^\d+(?:[.,]\d+)?(?:(?:mm|cm|km|m|in|ft|yd|mg|g|kg|gsm|oz|lbs?|ml|cl|l|w|kw|v|mah|wh|mb|gb|tb|hz|khz|ghz|mp|p|k|d|h|x{0,3}l|pcs?|pack)|-(?!(?:off|save|free|sale|deal|promo|code|discount)\b)[a-z]{2,})$/i';

	const AFTER_VERB = '/\b(?:use|enter|apply|redeem|type|paste)\b[^A-Za-z0-9\n]{0,6}([A-Za-z0-9][A-Za-z0-9_-]{2,31})(?![A-Za-z0-9_-])/iu';

	const STOPWORDS = array( 'the', 'and', 'for', 'you', 'your', 'that', 'this', 'with', 'from', 'here', 'below', 'above', 'which', 'use', 'apply', 'enter', 'valid', 'available', 'not', 'any', 'our', 'can', 'will', 'was', 'were', 'are', 'has', 'have', 'may', 'also', 'but', 'into', 'then', 'when', 'where', 'field', 'box', 'checkout', 'cart', 'basket', 'order', 'store', 'shop', 'page', 'today', 'now', 'get', 'take', 'give', 'need', 'please', 'simply', 'just', 'only', 'one', 'two', 'per', 'off', 'all', 'postal', 'promocional', 'descuento', 'desconto', 'rabatowy', 'rabatowego', 'rabatowym', 'promocyjny', 'promocyjnego', 'promocyjnym', 'zni', 'pocztowy', 'pocztowego', 'produktu', 'kreskowy', 'towaru' );

	public static function note() {
		return __( 'I do not have a discount code to share. Any current offers are shown on the store\'s own pages.', 'nili-ai-shopping-assistant' );
	}

	public static function scrub( $text ) {
		$removed = false;
		$clean   = self::scrub_part( $text, $removed );

		if ( ! $removed ) {
			return $clean;
		}

		return trim( $clean . ' ' . self::note() );
	}

	public static function scrub_part( $text, &$removed = false ) {
		$text    = (string) $text;
		$removed = false;

		if ( '' === $text || ! self::has_signal( self::comparable( $text ) ) ) {
			return $text;
		}

		$pieces = preg_split( '/((?<=[.!?])\s+|(?<=[。！？])\s*|\n+)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( ! is_array( $pieces ) ) {
			return $text;
		}

		$out = '';

		for ( $i = 0, $n = count( $pieces ); $i < $n; $i += 2 ) {
			$sentence  = $pieces[ $i ];
			$delimiter = isset( $pieces[ $i + 1 ] ) ? $pieces[ $i + 1 ] : '';

			if ( self::mentions_fake_code( $sentence ) ) {
				$removed = true;
				continue;
			}

			$out .= $sentence . $delimiter;
		}

		return $removed ? trim( $out ) : $text;
	}

	public static function split_complete( $text ) {
		$text = (string) $text;

		if ( ! preg_match_all( '/(?<=[.!?])\s|(?<=[。！？])|\n/u', $text, $m, PREG_OFFSET_CAPTURE ) ) {
			return array( '', $text );
		}

		$last = end( $m[0] );
		$cut  = $last[1] + strlen( $last[0] );

		return array( substr( $text, 0, $cut ), substr( $text, $cut ) );
	}

	private static function without_links( $text ) {
		return (string) preg_replace_callback(
			'~\]\(\s*([^)\s]+)[^)]*\)|\bhttps?://[^\s)\]>"\']+~iu',
			static function ( $m ) {
				$url   = isset( $m[1] ) && '' !== $m[1] ? $m[1] : $m[0];
				$query = (string) wp_parse_url( $url, PHP_URL_QUERY );

				return ( 0 === strpos( $m[0], ']' ) ? ']' : '' ) . ( '' === $query ? ' ' : ' ' . rawurldecode( $query ) . ' ' );
			},
			(string) $text
		);
	}

	private static function mentions_fake_code( $sentence ) {
		$plain = self::comparable( $sentence );

		if ( ! self::has_signal( $plain ) ) {
			return false;
		}

		foreach ( self::candidates( $plain ) as $candidate ) {
			if ( ! self::is_real( $candidate ) ) {
				return true;
			}
		}

		return false;
	}

	private static function has_signal( $text ) {
		return preg_match( self::KEYWORDS, $text ) || preg_match( self::PROMO_TOKEN, $text );
	}

	private static function comparable( $text ) {
		return self::normalise( self::without_links( self::fold_wide( (string) $text ) ) );
	}

	private static function fold_wide( $text ) {
		return (string) preg_replace_callback(
			'/[\x{FF01}-\x{FF5E}]/u',
			static function ( $m ) {
				return chr( \Nili\Text_Codes::ord( $m[0] ) - 0xFEE0 );
			},
			$text
		);
	}

	private static function normalise( $sentence ) {
		$plain = str_replace( array( '**', '__', '`', '*' ), '', (string) $sentence );

		return (string) preg_replace_callback(
			'/\b(?:[A-Za-z0-9][ \-]){3,}[A-Za-z0-9]\b/u',
			static function ( $m ) {
				return str_replace( array( ' ', '-' ), '', $m[0] );
			},
			$plain
		);
	}

	private static function candidates( $plain ) {
		$found = array();

		if ( preg_match_all( self::AFTER_KEYWORD, $plain, $m ) ) {
			foreach ( $m[1] as $token ) {
				if ( ! self::is_stopword( $token ) && ! ctype_digit( $token ) ) {
					$found[] = $token;
				}
			}
		}

		if ( preg_match_all( self::AFTER_VERB, $plain, $m ) ) {
			foreach ( $m[1] as $token ) {
				if ( preg_match( '/\d/', $token ) && ! ctype_digit( $token ) && false === strpos( $token, '-' ) ) {
					$found[] = $token;
				}
			}
		}

		if ( preg_match_all( self::TOKEN, $plain, $m ) ) {
			foreach ( $m[1] as $token ) {
				if ( self::looks_like_code( $token ) ) {
					$found[] = $token;
				}
			}
		}

		return array_values( array_unique( $found ) );
	}

	private static function is_stopword( $token ) {
		return in_array( strtolower( $token ), self::STOPWORDS, true );
	}

	private static function looks_like_code( $token ) {
		if ( ctype_digit( $token ) || preg_match( self::MEASURE, $token ) ) {
			return false;
		}

		if ( preg_match( '/\d/', $token ) && preg_match( '/[A-Za-z]/', $token ) ) {
			return true;
		}

		return strlen( $token ) >= 5 && strtoupper( $token ) === $token && (bool) preg_match( '/[A-Z]{2}/', $token );
	}

	private static function is_real( $code ) {
		if ( ! function_exists( 'wc_get_coupon_id_by_code' ) ) {
			return false;
		}

		$id = (int) wc_get_coupon_id_by_code( $code );

		if ( $id <= 0 ) {
			return false;
		}

		if ( 'publish' !== get_post_status( $id ) ) {
			return false;
		}

		if ( class_exists( 'WC_Coupon' ) ) {
			$coupon  = new \WC_Coupon( $id );
			$expires = $coupon->get_date_expires();

			if ( $expires && $expires->getTimestamp() < time() ) {
				return false;
			}

			if ( $coupon->get_email_restrictions() ) {
				return false;
			}
		}

		return true;
	}
}
