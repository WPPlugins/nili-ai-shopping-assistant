<?php
/**
 * @package Nili
 */

namespace Nili\Seo;

defined( 'ABSPATH' ) || exit;

class Links {

	const LIMIT = 50;

	/**
	 * @param string $url  Link address.
	 * @param string $home Home address.
	 * @return string
	 */
	public static function key( $url, $home ) {
		$url = trim( (string) $url );

		if ( '' === $url || '#' === $url[0] || preg_match( '/^(?:mailto|tel|javascript|data):/i', $url ) ) {
			return '';
		}

		$parts = wp_parse_url( $url );

		if ( false === $parts ) {
			return '';
		}

		$own = (string) wp_parse_url( (string) $home, PHP_URL_HOST );

		if ( ! empty( $parts['host'] ) && self::bare( $parts['host'] ) !== self::bare( $own ) ) {
			return '';
		}

		$path = rawurldecode( isset( $parts['path'] ) ? (string) $parts['path'] : '' );
		$path = mb_strtolower( rtrim( $path, '/' ) );

		if ( '' !== $path && '/' !== $path[0] ) {
			$path = '/' . $path;
		}

		$query = isset( $parts['query'] ) ? (string) $parts['query'] : '';

		if ( preg_match( '/(?:^|&)((?:p|page_id|product|cat|product_cat)=[^&]+)/', $query, $found ) ) {
			return ( '' === $path ? '/' : $path ) . '?' . mb_strtolower( $found[1] );
		}

		return '' === $path ? '/' : $path;
	}

	/**
	 * @param string $key Path key.
	 * @return string
	 */
	public static function hash( $key ) {
		return '' === (string) $key ? '' : md5( (string) $key );
	}

	/**
	 * @param string $html Raw content.
	 * @param string $home Home address.
	 * @return array<string>
	 */
	public static function in_html( $html, $home ) {
		$found = array();

		if ( ! preg_match_all( '/<a\b[^>]*\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', (string) $html, $matches, PREG_SET_ORDER ) ) {
			return $found;
		}

		foreach ( $matches as $match ) {
			$href = isset( $match[2] ) && '' !== $match[2] ? $match[2] : $match[1];
			$key  = self::key( html_entity_decode( $href, ENT_QUOTES, 'UTF-8' ), $home );

			if ( '' !== $key ) {
				$found[ $key ] = true;
			}

			if ( count( $found ) >= self::LIMIT ) {
				break;
			}
		}

		return array_keys( $found );
	}

	/**
	 * @param string $host Host name.
	 * @return string
	 */
	private static function bare( $host ) {
		return (string) preg_replace( '/^www\./', '', mb_strtolower( (string) $host ) );
	}
}
