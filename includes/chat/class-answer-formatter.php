<?php
/**
 * Renders model output as safe HTML.
 *
 * @package Nili
 */

namespace Nili\Chat;

defined( 'ABSPATH' ) || exit;

/**
 * A deliberately tiny markdown subset: links, images, emphasis and lists.
 *
 * The input is text from a language model, which means it is influenced by
 * product descriptions the store owner wrote and by whatever a customer typed.
 * Everything is escaped first and only known-safe constructs are re-introduced,
 * so there is no path from a crafted description to markup in the page.
 */
class Answer_Formatter {

	/**
	 * Convert an answer to display HTML.
	 *
	 * @param string $text Raw model output.
	 * @return string
	 */
	public static function to_html( $text ) {
		$text = self::strip_citations( (string) $text );
		$text = esc_html( $text );

		$blocks = preg_split( '/\n{2,}/', $text, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! $blocks ) {
			return '';
		}

		$html = '';

		foreach ( $blocks as $block ) {
			$block = trim( $block );
			if ( '' === $block ) {
				continue;
			}

			$lines     = preg_split( '/\n/', $block );
			$is_bullet = true;

			foreach ( $lines as $line ) {
				if ( ! preg_match( '/^\s*(?:[-*]|\d+\.)\s+/', $line ) ) {
					$is_bullet = false;
					break;
				}
			}

			if ( $is_bullet && $lines ) {
				$ordered = (bool) preg_match( '/^\s*\d+\.\s+/', $lines[0] );
				$items   = '';

				foreach ( $lines as $line ) {
					$item   = preg_replace( '/^\s*(?:[-*]|\d+\.)\s+/', '', $line );
					$items .= '<li>' . self::inline( $item ) . '</li>';
				}

				$html .= $ordered ? '<ol>' . $items . '</ol>' : '<ul>' . $items . '</ul>';
				continue;
			}

			$html .= '<p>' . self::inline( str_replace( "\n", '<br />', $block ) ) . '</p>';
		}

		return $html;
	}

	/**
	 * Reduce an answer to plain text, for logs and feedback listings.
	 *
	 * @param string $text Raw model output.
	 * @return string
	 */
	public static function to_plain( $text ) {
		$text = self::strip_citations( (string) $text );
		$text = preg_replace( '/!\[([^\]]*)\]\(([^)\s]+)\)/', '$1', $text );
		$text = preg_replace( '/\[([^\]]+)\]\(([^)\s]+)\)/', '$1', (string) $text );
		$text = str_replace( array( '**', '__', '*', '`' ), '', (string) $text );

		return trim( (string) $text );
	}

	/**
	 * Remove retrieval citation markers.
	 *
	 * File-search backends splice markers such as the CJK-bracketed form below
	 * into their output. They are meaningless to a shopper and look like a bug.
	 *
	 * @param string $text Raw model output.
	 * @return string
	 */
	public static function strip_citations( $text ) {
		$text = preg_replace( '/【[^】]*】/u', '', (string) $text );
		$text = preg_replace( '/\x{3010}[^\x{3011}]*\x{3011}/u', '', (string) $text );
		$text = preg_replace( '/\[\s*\d+\s*:\s*\d+\s*[^\]]*source[^\]]*\]/iu', '', (string) $text );
		$text = preg_replace( '/\s{2,}/u', ' ', (string) $text );

		return trim( (string) $text );
	}

	/**
	 * Apply inline formatting to already-escaped text.
	 *
	 * @param string $text Escaped text.
	 * @return string
	 */
	private static function inline( $text ) {
		// Images before links: the syntaxes differ only by a leading "!".
		$text = preg_replace_callback(
			'/!\[([^\]]*)\]\(([^)\s]+)\)/',
			static function ( $matches ) {
				$url = self::safe_url( html_entity_decode( $matches[2], ENT_QUOTES, 'UTF-8' ) );
				if ( '' === $url ) {
					return '';
				}

				return sprintf(
					'<img src="%s" alt="%s" loading="lazy" decoding="async" />',
					esc_url( $url ),
					esc_attr( $matches[1] )
				);
			},
			$text
		);

		$text = preg_replace_callback(
			'/\[([^\]]+)\]\(([^)\s]+)\)/',
			static function ( $matches ) {
				$url = self::safe_url( html_entity_decode( $matches[2], ENT_QUOTES, 'UTF-8' ) );
				if ( '' === $url ) {
					return $matches[1];
				}

				return sprintf(
					'<a href="%s" rel="nofollow">%s</a>',
					esc_url( $url ),
					$matches[1]
				);
			},
			(string) $text
		);

		$text = preg_replace( '/\*\*([^*]+)\*\*/', '<strong>$1</strong>', (string) $text );
		$text = preg_replace( '/(?<!\*)\*([^*\n]+)\*(?!\*)/', '<em>$1</em>', (string) $text );

		return (string) $text;
	}

	/**
	 * Allow only http(s) URLs through.
	 *
	 * Blocks javascript:, data: and protocol-relative URLs, which are the ways
	 * a link in generated text could otherwise become an attack.
	 *
	 * @param string $url Candidate URL.
	 * @return string Empty when rejected.
	 */
	private static function safe_url( $url ) {
		$url = trim( (string) $url );

		if ( '' === $url || 0 === strpos( $url, '//' ) ) {
			return '';
		}

		$clean = esc_url_raw( $url, array( 'http', 'https' ) );

		return $clean ? $clean : '';
	}
}
