<?php
/**
 * @package Nili
 */

namespace Nili\Seo;

use Nili\Knowledge\Health_Check;

defined( 'ABSPATH' ) || exit;

class Classifier {

	const POLICY_TOPICS = array( 'shipping', 'returns', 'warranty', 'international' );

	const LEGAL_WORDS = array( 'privacy', 'terms', 'conditions', 'legal', 'policy', 'policies', 'cookie', 'cookies', 'imprint', 'privacidad', 'términos', 'condiciones', 'aviso legal', 'confidentialité', 'mentions légales', 'conditions générales', 'cgv', 'datenschutz', 'agb', 'impressum', 'nutzungsbedingungen', 'termini', 'condizioni', 'riservatezza', 'privacybeleid', 'voorwaarden', 'privacidade', 'termos', 'condições', 'الخصوصية', 'الشروط', 'حریم خصوصی', 'قوانین', 'شرایط', '隐私', '条款', 'プライバシー', '利用規約', '特定商取引', 'конфиденциальность', 'условия', 'gizlilik', 'koşullar', 'prywatność', 'regulamin' );

	const SIZE_WORDS = array( 'size', 'sizes', 'sizing', 'talla', 'tallas', 'taille', 'tailles', 'größe', 'grösse', 'groesse', 'größen', 'taglia', 'taglie', 'maat', 'maten', 'tamanho', 'tamanhos', 'rozmiar', 'размер', 'beden', 'مقاس', 'سایز', '尺码', '尺寸', 'サイズ' );

	const QUESTION_WORDS = array(
		'shipping' => array( 'ship', 'ships', 'shipped', 'deliver', 'delivers', 'delivered', 'livrez', 'livrer', 'livre', 'envían', 'envian', 'enviar', 'liefern', 'liefert', 'spedite', 'spedire', 'bezorgen', 'enviam', 'entregam', 'wysyłacie', 'تشحنون', 'توصلون', 'ارسال می', '寄到', '寄送', '発送' ),
		'returns'  => array( 'send back', 'take back', 'bring back', 'devolver', 'renvoyer', 'zurückgeben', 'zurücksenden', 'restituire', 'terugsturen', 'zwrócić' ),
	);

	/**
	 * @param string $post_type Post type.
	 * @param string $title     Title.
	 * @param string $slug      Slug.
	 * @param bool   $policy    Whether WordPress or WooCommerce names it a policy page.
	 * @return string
	 */
	public static function page_type( $post_type, $title, $slug, $policy = false ) {
		if ( 'product' === $post_type || 'post' === $post_type ) {
			return $post_type;
		}

		if ( $policy || self::policy_topic( $title . ' ' . str_replace( '-', ' ', (string) $slug ) ) ) {
			return 'policy';
		}

		return 'page';
	}

	/**
	 * @param string $text Title and slug.
	 * @return string
	 */
	public static function policy_topic( $text ) {
		$topics = Health_Check::topics();

		foreach ( self::POLICY_TOPICS as $key ) {
			if ( isset( $topics[ $key ] ) && self::mentions( $text, $topics[ $key ]['words'] ) ) {
				return $key;
			}
		}

		return self::mentions( $text, self::LEGAL_WORDS ) ? 'legal' : '';
	}

	/**
	 * @param string $text Text.
	 * @return string
	 */
	public static function topic_of( $text ) {
		foreach ( Health_Check::topics() as $key => $topic ) {
			$extra = isset( self::QUESTION_WORDS[ $key ] ) ? self::QUESTION_WORDS[ $key ] : array();

			if ( self::mentions( $text, array_merge( $topic['words'], $extra ) ) ) {
				return $key;
			}
		}

		return '';
	}

	/**
	 * @param string $text  Text.
	 * @param array  $words Words.
	 * @return bool
	 */
	public static function mentions( $text, array $words ) {
		$text = mb_strtolower( (string) $text );

		foreach ( $words as $word ) {
			$word = mb_strtolower( $word );

			if ( false === mb_strpos( $text, $word ) ) {
				continue;
			}

			if ( ! preg_match( '/^[\p{Latin}\s]+$/u', $word ) ) {
				return true;
			}

			$tail = mb_strlen( $word ) <= 5 ? '(?![\p{L}\p{N}])' : '';

			if ( preg_match( '/(?<![\p{L}\p{N}])' . preg_quote( $word, '/' ) . $tail . '/u', $text ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param string $text Product text.
	 * @return bool
	 */
	public static function mentions_sizes( $text ) {
		$text = (string) $text;

		if ( preg_match( '/(?<![\p{L}\p{N}])(?:XXS|XS|S|M|L|XL|XXL|XXXL|2XL|3XL)(?:\s*[,\/|]\s*|\s+(?:and|to|or)\s+)(?:XS|S|M|L|XL|XXL|XXXL|2XL|3XL)(?![\p{L}\p{N}])/u', $text ) ) {
			return true;
		}

		$label = implode( '|', array_map( 'preg_quote', self::SIZE_WORDS ) );

		return (bool) preg_match( '/(?<![\p{L}\p{N}])(?:' . $label . ')\s*[:\x{FF1A}]/iu', $text )
			|| (bool) preg_match( '/\bavailable in (?:[\p{L}\p{N}]+ ){0,3}sizes\b/iu', $text );
	}

	/**
	 * @param array $names Attribute names.
	 * @return bool
	 */
	public static function has_size_option( array $names ) {
		foreach ( $names as $name ) {
			if ( self::mentions( str_replace( array( 'pa_', '-', '_' ), array( '', ' ', ' ' ), (string) $name ), self::SIZE_WORDS ) ) {
				return true;
			}
		}

		return false;
	}
}
