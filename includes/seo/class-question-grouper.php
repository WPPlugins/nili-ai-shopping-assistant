<?php
/**
 * @package Nili
 */

namespace Nili\Seo;

defined( 'ABSPATH' ) || exit;

class Question_Grouper {

	const LOOSE = 0.5;

	const CLOSE = 0.75;

	const STOP = array(
		'a', 'an', 'the', 'do', 'does', 'did', 'you', 'your', 'yours', 'we', 'our', 'i', 'me', 'my', 'is', 'are', 'am', 'was', 'be', 'can', 'could', 'will', 'would', 'should', 'may', 'might', 'have', 'has', 'had', 'what', 'whats', 'how', 'when', 'where', 'which', 'who', 'why', 'with', 'for', 'this', 'that', 'these', 'those', 'it', 'its', 'to', 'of', 'in', 'on', 'at', 'by', 'and', 'or', 'if', 'there', 'any', 'some', 'get', 'please', 'hi', 'hello', 'hey', 'thanks', 'thank', 'ok', 'okay', 'yes', 'no', 'not', 'much', 'many', 'tell', 'about', 'know', 'want', 'need', 'looking', 'something', 'anything', 'else', 'one', 'ones', 'like', 'just', 'also', 'more', 'most', 'very', 'really', 'still', 'than', 'then', 'them', 'they', 'their', 'from', 'into', 'over', 'under', 'out', 'up', 'off', 'so', 'as', 'but', 'too',
		'el', 'la', 'los', 'las', 'un', 'una', 'unos', 'unas', 'de', 'del', 'al', 'que', 'qué', 'cómo', 'como', 'cuándo', 'cuánto', 'dónde', 'por', 'para', 'con', 'tienen', 'tiene', 'hay', 'puedo', 'es', 'son', 'está', 'este', 'esta', 'mi', 'y', 'o', 'hola', 'gracias',
		'le', 'les', 'une', 'des', 'du', 'est', 'sont', 'qui', 'quel', 'quelle', 'quels', 'comment', 'combien', 'où', 'pour', 'avec', 'vous', 'je', 'nous', 'ce', 'cette', 'puis', 'peut', 'avez', 'et', 'au', 'aux', 'mon', 'ma', 'bonjour', 'merci',
		'der', 'die', 'das', 'ein', 'eine', 'einen', 'ist', 'sind', 'und', 'mit', 'für', 'wie', 'was', 'wann', 'wo', 'welche', 'ich', 'sie', 'wir', 'haben', 'hat', 'kann', 'können', 'nach', 'auch', 'nicht', 'gibt', 'es', 'den', 'dem', 'zu', 'auf', 'hallo', 'danke',
		'il', 'lo', 'gli', 'di', 'che', 'quando', 'quanto', 'dove', 'per', 'avete', 'posso', 'sono', 'è', 'questo', 'questa', 'della', 'ci', 'e', 'mio', 'ciao', 'grazie',
		'het', 'een', 'zijn', 'van', 'voor', 'met', 'hoe', 'wat', 'wanneer', 'waar', 'welke', 'ik', 'jullie', 'kunnen', 'heeft', 'hebben', 'naar', 'ook', 'niet', 'en', 'op', 'dit', 'deze', 'bedankt',
		'os', 'as', 'um', 'uma', 'vocês', 'tem', 'têm', 'são', 'do', 'da', 'dos', 'das', 'não', 'em', 'meu', 'minha', 'olá', 'obrigado', 'obrigada',
		'czy', 'jak', 'jaki', 'jaka', 'jakie', 'kiedy', 'gdzie', 'ile', 'co', 'mam', 'mogę', 'można', 'jest', 'są', 'dla', 'na', 'się', 'nie', 'to', 'ten', 'ta', 'w', 'z', 'macie', 'dzień', 'dobry', 'dziękuję',
		've', 'bir', 'bu', 'için', 'ile', 'ne', 'nasıl', 'nerede', 'zaman', 'kaç', 'var', 'mı', 'mi', 'mu', 'mü', 'değil', 'ben', 'siz', 'merhaba', 'teşekkürler',
		'как', 'что', 'где', 'когда', 'сколько', 'есть', 'это', 'или', 'для', 'вы', 'ли', 'и', 'в', 'на', 'с', 'у', 'не', 'я', 'мне', 'можно', 'здравствуйте', 'спасибо',
		'في', 'من', 'الى', 'إلى', 'على', 'عن', 'هل', 'ما', 'ماذا', 'كيف', 'متى', 'اين', 'أين', 'كم', 'هذا', 'هذه', 'و', 'او', 'أو', 'لا', 'مرحبا', 'شكرا',
		'در', 'به', 'از', 'که', 'را', 'با', 'این', 'آن', 'آیا', 'چه', 'چطور', 'چگونه', 'کی', 'کجا', 'چند', 'است', 'هست', 'دارید', 'سلام', 'ممنون',
	);

	const WIDE_STOP = array( 'ありますか', 'できますか', 'ですか', 'ますか', 'ください', 'について', 'これは', 'それは', 'こんにちは', 'ありがとう', '吗', '呢', '吧', '的', '了', '是', '有', '我', '你', '您', '可以', '什么', '怎么', '多少', '你好', '谢谢' );

	const ALIASES = array(
		'shipping'   => 'ship',
		'shipped'    => 'ship',
		'shipment'   => 'ship',
		'deliver'    => 'ship',
		'delivery'   => 'ship',
		'delivered'  => 'ship',
		'dispatch'   => 'ship',
		'postage'    => 'ship',
		'envío'      => 'ship',
		'envio'      => 'ship',
		'envían'     => 'ship',
		'envian'     => 'ship',
		'livraison'  => 'ship',
		'livrez'     => 'ship',
		'livrer'     => 'ship',
		'versand'    => 'ship',
		'lieferung'  => 'ship',
		'liefern'    => 'ship',
		'spedizione' => 'ship',
		'spedite'    => 'ship',
		'refund'     => 'return',
		'refunded'   => 'return',
		'money'      => 'return',
		'devolución' => 'return',
		'devolucion' => 'return',
		'retour'     => 'return',
		'rückgabe'   => 'return',
		'cost'       => 'price',
		'costs'      => 'price',
		'fee'        => 'price',
		'fees'       => 'price',
		'charge'     => 'price',
		'charges'    => 'price',
	);

	/**
	 * @param string $text Question.
	 * @return array<string>
	 */
	public static function tokens( $text ) {
		$text = mb_strtolower( (string) $text );
		$text = strtr( $text, array( 'ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک', 'ة' => 'ه', 'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا' ) );
		$text = str_replace( self::WIDE_STOP, ' ', $text );
		$text = (string) preg_replace( '/[^\p{L}\p{N}\p{M}]+/u', ' ', $text );
		$out  = array();
		$stop = self::stop_words();

		foreach ( preg_split( '/\s+/u', trim( $text ), -1, PREG_SPLIT_NO_EMPTY ) as $word ) {
			if ( preg_match( '/[\p{Han}\p{Hiragana}\p{Katakana}]/u', $word ) ) {
				$out = array_merge( $out, self::pairs( $word ) );
				continue;
			}

			if ( isset( $stop[ $word ] ) ) {
				continue;
			}

			$stem = self::stem( $word );

			if ( '' !== $stem ) {
				$out[] = $stem;
			}
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * @param array $items Items with a text key, most common first.
	 * @return array<array<int>> Item indexes per group.
	 */
	public static function group( array $items ) {
		$groups = array();
		$shapes = array();
		$index  = array();
		$exact  = array();

		foreach ( array_values( $items ) as $position => $item ) {
			$tokens = self::tokens( isset( $item['text'] ) ? $item['text'] : '' );

			if ( ! $tokens ) {
				continue;
			}

			$sorted = $tokens;
			sort( $sorted );
			$key = implode( ' ', $sorted );

			if ( isset( $exact[ $key ] ) ) {
				$groups[ $exact[ $key ] ][] = $position;
				continue;
			}

			$best  = null;
			$score = 0.0;
			$seen  = array();

			foreach ( $tokens as $token ) {
				foreach ( isset( $index[ $token ] ) ? $index[ $token ] : array() as $candidate ) {
					if ( isset( $seen[ $candidate ] ) ) {
						continue;
					}

					$seen[ $candidate ] = true;
					$match              = self::similarity( $tokens, $shapes[ $candidate ] );

					if ( $match > $score ) {
						$score = $match;
						$best  = $candidate;
					}
				}
			}

			if ( null === $best ) {
				$best            = count( $groups );
				$groups[ $best ] = array();
				$shapes[ $best ] = $tokens;

				foreach ( $tokens as $token ) {
					$index[ $token ][] = $best;
				}
			}

			$exact[ $key ]    = $best;
			$groups[ $best ][] = $position;
		}

		return array_values( $groups );
	}

	/**
	 * @param array $left  Tokens.
	 * @param array $right Tokens.
	 * @return float
	 */
	public static function similarity( array $left, array $right ) {
		if ( ! $left || ! $right ) {
			return 0.0;
		}

		$shared = count( array_intersect( $left, $right ) );
		$union  = count( array_unique( array_merge( $left, $right ) ) );
		$ratio  = $shared / max( 1, $union );

		if ( $ratio >= self::LOOSE ) {
			return $ratio;
		}

		$smaller = min( count( $left ), count( $right ) );

		return ( $shared >= 2 && $shared / $smaller >= self::CLOSE ) ? self::LOOSE : 0.0;
	}

	/**
	 * @param string $word Word.
	 * @return string
	 */
	private static function stem( $word ) {
		if ( isset( self::ALIASES[ $word ] ) ) {
			return self::ALIASES[ $word ];
		}

		if ( preg_match( '/^[a-z]+$/', $word ) ) {
			$length = strlen( $word );

			if ( $length > 5 && 'ing' === substr( $word, -3 ) ) {
				$word = substr( $word, 0, -3 );
				$word = (string) preg_replace( '/([a-z])\1$/', '$1', $word );
			} elseif ( $length > 3 && 's' === substr( $word, -1 ) && 'ss' !== substr( $word, -2 ) ) {
				$word = substr( $word, 0, -1 );
			}

			if ( isset( self::ALIASES[ $word ] ) ) {
				return self::ALIASES[ $word ];
			}
		}

		return $word;
	}

	/**
	 * @param string $word Run of wide characters.
	 * @return array<string>
	 */
	private static function pairs( $word ) {
		$chars = preg_split( '//u', $word, -1, PREG_SPLIT_NO_EMPTY );

		if ( count( $chars ) < 2 ) {
			return $chars;
		}

		$pairs = array();

		for ( $i = 0, $last = count( $chars ) - 1; $i < $last; $i++ ) {
			$pairs[] = $chars[ $i ] . $chars[ $i + 1 ];
		}

		return $pairs;
	}

	/**
	 * @return array<string,bool>
	 */
	private static function stop_words() {
		static $flip = null;

		if ( null === $flip ) {
			$flip = array_fill_keys( self::STOP, true );
		}

		return $flip;
	}
}
