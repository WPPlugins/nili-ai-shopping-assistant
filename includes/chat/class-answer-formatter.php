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
		$text = self::strip_citations( str_replace( "\x1A", '', (string) $text ) );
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

	private static function inline( $text ) {
		$tokens = array();
		$stash  = static function ( $html ) use ( &$tokens ) {
			$tokens[] = $html;

			return "\x1A" . ( count( $tokens ) - 1 ) . "\x1A";
		};

		$text = preg_replace_callback(
			'/(!?)\[([^\[\]\x1A]*)\]\(([^)\s\x1A]+)\)/',
			static function ( $m ) use ( $stash ) {
				$url = self::safe_url( html_entity_decode( $m[3], ENT_QUOTES, 'UTF-8' ) );

				if ( '!' === $m[1] ) {
					if ( '' === $url || ! self::image_allowed( $url ) ) {
						return $m[2];
					}

					return $stash(
						sprintf(
							'<img src="%s" alt="%s" loading="lazy" decoding="async" />',
							esc_url( $url ),
							esc_attr( wp_strip_all_tags( $m[2] ) )
						)
					);
				}

				if ( '' === $url || '' === $m[2] ) {
					return $m[2];
				}

				return $stash( sprintf( '<a href="%s" rel="nofollow">%s</a>', esc_url( $url ), $m[2] ) );
			},
			(string) $text
		);

		$text = preg_replace( '/\*\*([^*]+)\*\*/', '<strong>$1</strong>', (string) $text );
		$text = preg_replace( '/(?<!\*)\*([^*\n]+)\*(?!\*)/', '<em>$1</em>', (string) $text );

		return (string) preg_replace_callback(
			'/\x1A(\d+)\x1A/',
			static function ( $m ) use ( &$tokens ) {
				return isset( $tokens[ (int) $m[1] ] ) ? $tokens[ (int) $m[1] ] : '';
			},
			(string) $text
		);
	}

	public static function image_hosts() {
		$hosts = array(
			wp_parse_url( home_url(), PHP_URL_HOST ),
			wp_parse_url( site_url(), PHP_URL_HOST ),
		);

		$uploads = wp_get_upload_dir();
		if ( ! empty( $uploads['baseurl'] ) ) {
			$hosts[] = wp_parse_url( $uploads['baseurl'], PHP_URL_HOST );
		}

		if ( function_exists( 'jetpack_photon_url' ) ) {
			$hosts = array_merge( $hosts, array( 'i0.wp.com', 'i1.wp.com', 'i2.wp.com', 'i3.wp.com' ) );
		}

		$hosts = (array) apply_filters( 'nili_image_hosts', $hosts );

		return array_values( array_unique( array_filter( array_map( 'strtolower', array_map( 'strval', $hosts ) ) ) ) );
	}

	private static function image_allowed( $url ) {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );

		return '' !== $host && in_array( $host, self::image_hosts(), true );
	}

	/**
	 * Reduce an answer to plain text, for logs and feedback listings.
	 *
	 * @param string $text Raw model output.
	 * @return string
	 */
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
