<?php
/**
 * @package Nili
 */

namespace Nili\Seo;

defined( 'ABSPATH' ) || exit;

class Language_Detector {

	const OTHER = 'other';

	const WORDS = array(
		'en' => array( 'the', 'do', 'does', 'did', 'you', 'your', 'is', 'are', 'can', 'have', 'has', 'what', 'how', 'when', 'where', 'which', 'why', 'with', 'for', 'this', 'that', 'it', 'to', 'of', 'in', 'on', 'my', 'will', 'would', 'should', 'and' ),
		'es' => array( 'el', 'la', 'los', 'las', 'un', 'una', 'de', 'que', 'qué', 'cómo', 'como', 'cuándo', 'cuánto', 'cuánta', 'dónde', 'por', 'para', 'con', 'tienen', 'tiene', 'hay', 'puedo', 'es', 'son', 'está', 'este', 'esta', 'envían', 'hacen', 'mi', 'y', 'del', 'al' ),
		'fr' => array( 'le', 'la', 'les', 'un', 'une', 'des', 'du', 'de', 'est', 'sont', 'que', 'qui', 'quel', 'quelle', 'quels', 'comment', 'combien', 'où', 'pour', 'avec', 'vous', 'je', 'nous', 'ce', 'cette', 'puis', 'peut', 'avez', 'livrez', 'et', 'au', 'aux', 'mon', 'ma' ),
		'de' => array( 'der', 'die', 'das', 'ein', 'eine', 'einen', 'ist', 'sind', 'und', 'mit', 'für', 'wie', 'was', 'wann', 'wo', 'welche', 'welcher', 'ich', 'sie', 'wir', 'haben', 'hat', 'kann', 'können', 'nach', 'auch', 'nicht', 'gibt', 'es', 'den', 'dem', 'zu', 'auf' ),
		'it' => array( 'il', 'lo', 'la', 'gli', 'le', 'un', 'una', 'di', 'che', 'come', 'quando', 'quanto', 'dove', 'per', 'con', 'avete', 'posso', 'sono', 'è', 'questo', 'questa', 'del', 'della', 'spedite', 'ci', 'e', 'al', 'mio' ),
		'nl' => array( 'de', 'het', 'een', 'is', 'zijn', 'van', 'voor', 'met', 'hoe', 'wat', 'wanneer', 'waar', 'welke', 'ik', 'jullie', 'kan', 'kunnen', 'heeft', 'hebben', 'naar', 'ook', 'niet', 'en', 'op', 'dit', 'deze' ),
		'pt' => array( 'o', 'a', 'os', 'as', 'um', 'uma', 'de', 'que', 'como', 'quando', 'quanto', 'onde', 'por', 'para', 'com', 'vocês', 'posso', 'tem', 'têm', 'são', 'é', 'está', 'este', 'esta', 'do', 'da', 'dos', 'das', 'não', 'e', 'em', 'meu', 'minha' ),
		'pl' => array( 'czy', 'jak', 'jaki', 'jaka', 'jakie', 'kiedy', 'gdzie', 'ile', 'co', 'mam', 'mogę', 'można', 'jest', 'są', 'dla', 'na', 'do', 'się', 'nie', 'to', 'ten', 'ta', 'i', 'w', 'z', 'macie' ),
		'tr' => array( 've', 'bir', 'bu', 'için', 'ile', 'ne', 'nasıl', 'nerede', 'zaman', 'kaç', 'var', 'mı', 'mi', 'mu', 'mü', 'değil', 'ben', 'siz', 'olarak', 'kadar', 'en' ),
	);

	const HINTS = array(
		'es' => '/[¿¡ñ]/u',
		'fr' => '/[çœêûëàè]/u',
		'de' => '/[ßäöü]/u',
		'pt' => '/[ãõ]/u',
		'pl' => '/[ąćęłńśźż]/u',
		'tr' => '/[ığş]/u',
	);

	/**
	 * @param string $text Question.
	 * @return string
	 */
	public static function detect( $text ) {
		$text = mb_strtolower( trim( (string) $text ) );

		if ( '' === $text ) {
			return self::OTHER;
		}

		if ( preg_match( '/[\p{Hiragana}\p{Katakana}]/u', $text ) ) {
			return 'ja';
		}

		if ( preg_match( '/\p{Han}/u', $text ) ) {
			return 'zh';
		}

		if ( preg_match( '/\p{Arabic}/u', $text ) ) {
			return self::arabic_script( $text );
		}

		if ( preg_match( '/\p{Cyrillic}/u', $text ) ) {
			return self::cyrillic( $text );
		}

		if ( preg_match( '/\p{Latin}/u', $text ) ) {
			return self::latin( $text );
		}

		return self::OTHER;
	}

	/**
	 * @param string $text Lowercased text.
	 * @return string
	 */
	private static function arabic_script( $text ) {
		if ( preg_match( '/[\x{0679}\x{0688}\x{0691}\x{06BA}\x{06BE}\x{06C1}\x{06D2}]/u', $text ) ) {
			return self::OTHER;
		}

		return preg_match( '/[\x{067E}\x{0686}\x{0698}\x{06AF}\x{06A9}\x{06CC}]/u', $text ) ? 'fa' : 'ar';
	}

	/**
	 * @param string $text Lowercased text.
	 * @return string
	 */
	private static function cyrillic( $text ) {
		if ( preg_match( '/[\x{0456}\x{0457}\x{0454}\x{0491}]/u', $text ) ) {
			return self::OTHER;
		}

		return preg_match( '/[ыэъё]|(?<!\p{L})(?:как|что|где|когда|сколько|есть|это|или|для|вы|ли)(?!\p{L})/u', $text ) ? 'ru' : self::OTHER;
	}

	/**
	 * @param string $text Lowercased text.
	 * @return string
	 */
	private static function latin( $text ) {
		$tokens = preg_split( '/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY );
		$scores = array();

		foreach ( self::WORDS as $code => $words ) {
			$scores[ $code ] = count( array_intersect( array_unique( (array) $tokens ), $words ) );
		}

		foreach ( self::HINTS as $code => $pattern ) {
			if ( preg_match( $pattern, $text ) ) {
				$scores[ $code ] += 2;
			}
		}

		arsort( $scores );

		$best   = array_key_first( $scores );
		$values = array_values( $scores );

		if ( $values[0] < 2 || $values[0] === $values[1] ) {
			return self::OTHER;
		}

		return $best;
	}

	/**
	 * @param string $code Language code.
	 * @return string
	 */
	public static function label( $code ) {
		$labels = array(
			'en'        => __( 'English', 'nili-ai-shopping-assistant' ),
			'es'        => __( 'Spanish', 'nili-ai-shopping-assistant' ),
			'fr'        => __( 'French', 'nili-ai-shopping-assistant' ),
			'de'        => __( 'German', 'nili-ai-shopping-assistant' ),
			'it'        => __( 'Italian', 'nili-ai-shopping-assistant' ),
			'nl'        => __( 'Dutch', 'nili-ai-shopping-assistant' ),
			'pt'        => __( 'Portuguese', 'nili-ai-shopping-assistant' ),
			'pl'        => __( 'Polish', 'nili-ai-shopping-assistant' ),
			'tr'        => __( 'Turkish', 'nili-ai-shopping-assistant' ),
			'ru'        => __( 'Russian', 'nili-ai-shopping-assistant' ),
			'ar'        => __( 'Arabic', 'nili-ai-shopping-assistant' ),
			'fa'        => __( 'Persian', 'nili-ai-shopping-assistant' ),
			'zh'        => __( 'Chinese', 'nili-ai-shopping-assistant' ),
			'ja'        => __( 'Japanese', 'nili-ai-shopping-assistant' ),
			self::OTHER => __( 'Other', 'nili-ai-shopping-assistant' ),
		);

		return isset( $labels[ $code ] ) ? $labels[ $code ] : $labels[ self::OTHER ];
	}
}
