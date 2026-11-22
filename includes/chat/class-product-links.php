<?php
/**
 * @package Nili
 */

namespace Nili\Chat;

defined( 'ABSPATH' ) || exit;

class Product_Links {

	const MAX_CARDS = 4;

	const PLAIN_PAGES = array( 'about', 'home', 'blog', 'shop', 'store', 'cart', 'checkout', 'account', 'my account', 'news', 'search', 'sample page' );

	const GENERIC = array( 'custom', 'customized', 'customised', 'personalized', 'personalised', 'printed', 'box', 'boxes', 'packaging', 'package', 'packages', 'the', 'a', 'an', 'and', 'for', 'with', 'of', 'in', 'on', 'by', 'our', 'your', 'new', 'best' );

	public static function enrich( $text, array $records ) {
		$text = (string) $text;

		if ( '' === trim( $text ) || ! $records ) {
			return $text;
		}

		$candidates = array();
		$seen       = array();

		foreach ( array_values( $records ) as $rank => $record ) {
			$title = trim( wp_strip_all_tags( (string) ( $record['title'] ?? '' ) ) );
			$url   = trim( (string) ( $record['url'] ?? '' ) );

			if ( '' === $title || '' === $url || isset( $seen[ $url ] ) || ! preg_match( '#^https?://#i', $url ) ) {
				continue;
			}

			$seen[ $url ] = true;
			$type         = (string) ( $record['source_type'] ?? '' );
			$image        = trim( (string) ( $record['image_url'] ?? ( $record['image'] ?? '' ) ) );

			$candidates[] = array(
				'title'   => $title,
				'url'     => $url,
				'image'   => preg_match( '#^https?://#i', $image ) ? $image : '',
				'product' => 'product' === $type,
				'rank'    => $rank,
				'phrases' => self::phrases( $title, 'product' === $type ),
			);
		}

		usort(
			$candidates,
			static function ( $a, $b ) {
				return mb_strlen( $b['phrases'][0] ?? '' ) <=> mb_strlen( $a['phrases'][0] ?? '' );
			}
		);

		foreach ( $candidates as $candidate ) {
			$trimmed = self::drop_trailing_links( $text, array( $candidate['url'] ) );

			if ( $trimmed === rtrim( $text ) ) {
				continue;
			}

			foreach ( $candidate['phrases'] as $phrase ) {
				if ( null !== self::link_first( $trimmed, $phrase, $candidate['url'] ) ) {
					$text = $trimmed;
					break;
				}
			}
		}

		$mentioned = array();

		foreach ( $candidates as $candidate ) {
			if ( false !== strpos( $text, '](' . $candidate['url'] . ')' ) ) {
				$mentioned[] = $candidate;
				continue;
			}

			foreach ( $candidate['phrases'] as $phrase ) {
				$linked = self::link_first( $text, $phrase, $candidate['url'] );

				if ( null !== $linked ) {
					$text        = $linked;
					$mentioned[] = $candidate;
					break;
				}
			}
		}

		usort(
			$mentioned,
			static function ( $a, $b ) {
				return $a['rank'] <=> $b['rank'];
			}
		);

		$cards  = array();
		$carded = array();

		foreach ( $mentioned as $candidate ) {
			if ( ! $candidate['product'] || '' === $candidate['image'] || false !== strpos( $text, '](' . $candidate['image'] . ')' ) || ! Answer_Formatter::image_allowed( $candidate['image'] ) ) {
				continue;
			}

			$name    = str_replace( array( '[', ']' ), '', $candidate['title'] );
			$cards[]  = '[' . $name . '](' . $candidate['url'] . ")\n![" . $name . '](' . $candidate['image'] . ')';
			$carded[] = $candidate['url'];

			if ( count( $cards ) >= self::MAX_CARDS ) {
				break;
			}
		}

		if ( $cards ) {
			$text = rtrim( self::drop_trailing_links( $text, $carded ) ) . "\n\n" . implode( "\n", $cards );
		}

		return $text;
	}

	public static function drop_trailing_links( $text, array $urls ) {
		$text = rtrim( (string) $text );

		while ( preg_match( '/(^|[.!?:;।。！？]\s*|\n\s*)\[[^\[\]]*\]\(([^)\s]+)\)[.!]?$/u', $text, $match, PREG_OFFSET_CAPTURE ) && in_array( $match[2][0], $urls, true ) ) {
			$text = rtrim( substr( $text, 0, $match[0][1] + strlen( $match[1][0] ) ) );
		}

		return $text;
	}

	public static function phrases( $title, $product = true ) {
		$title   = trim( preg_replace( '/\s+/u', ' ', $title ) );
		$phrases = array( $title );
		$words   = preg_split( '/\s+/u', $title );
		$core    = array();

		foreach ( $words as $word ) {
			if ( ! in_array( mb_strtolower( trim( $word, ".,:;!?()'\"" ) ), self::GENERIC, true ) ) {
				$core[] = $word;
			} elseif ( $core ) {
				break;
			}
		}

		$core = trim( implode( ' ', $core ) );

		if ( $product && '' !== $core && $core !== $title && mb_strlen( $core ) >= 4 ) {
			$phrases[] = $core;
		}

		if ( ! $product && ( mb_strlen( $title ) < 5 || in_array( mb_strtolower( $title ), self::PLAIN_PAGES, true ) ) ) {
			return array();
		}

		return array_values( array_unique( $phrases ) );
	}

	private static function link_first( $text, $phrase, $url ) {
		if ( mb_strlen( $phrase ) < 3 ) {
			return null;
		}

		$parts = preg_split( '/(!?\[[^\]]*\]\([^)]*\)|https?:\/\/\S+)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE );

		if ( ! is_array( $parts ) ) {
			return null;
		}

		$pattern = '/(?<![\p{L}\p{N}])' . preg_quote( $phrase, '/' ) . '(?:e?s)?(?![\p{L}\p{N}])/iu';

		foreach ( $parts as $i => $part ) {
			if ( 1 === $i % 2 ) {
				continue;
			}

			if ( preg_match( $pattern, $part, $match, PREG_OFFSET_CAPTURE ) ) {
				$found       = $match[0][0];
				$at          = $match[0][1];
				$parts[ $i ] = substr( $part, 0, $at ) . '[' . $found . '](' . $url . ')' . substr( $part, $at + strlen( $found ) );

				return implode( '', $parts );
			}
		}

		return null;
	}
}
