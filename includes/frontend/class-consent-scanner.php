<?php
/**
 * Finds what a shop actually loads.
 *
 * The registry lists what Nili knows how to describe; this reports what is
 * really on the page. The difference matters to a merchant deciding whether to
 * turn blocking on, a list of nine services they may or may not run tells them
 * nothing, while "your home page loads Google Analytics and a YouTube embed"
 * tells them exactly what will change.
 *
 * It reads the shop's own front end over HTTP rather than guessing from active
 * plugins, because a tag pasted into a theme header by a marketing agency two
 * years ago is invisible to any plugin list and is precisely the thing nobody
 * remembers installing.
 *
 * @package Nili
 */

namespace Nili\Frontend;

defined( 'ABSPATH' ) || exit;

/**
 * Scans the storefront for recognised third-party services.
 */
class Consent_Scanner {

	const OPTION = 'nili_consent_found';

	/**
	 * Look at a few representative pages and report what is loaded.
	 *
	 * Several pages, not one: trackers are routinely added to a product page or
	 * a checkout and nowhere else, so a home-page-only scan would miss the ones
	 * that matter most.
	 *
	 * @return array{found:array,scanned:array,at:string}
	 */
	public static function run() {
		$urls   = self::pages();
		$found  = array();
		$seen   = array();
		$basket = self::basket();

		foreach ( $urls as $url ) {
			$html = self::fetch( $url, $basket );

			if ( '' === $html ) {
				continue;
			}

			$seen[] = $url;

			foreach ( self::detect( $html ) as $id ) {
				if ( ! isset( $found[ $id ] ) ) {
					$found[ $id ] = array();
				}

				$found[ $id ][] = $url;
			}
		}

		$report = array(
			'found'   => $found,
			'scanned' => $seen,
			'at'      => current_time( 'mysql', true ),
		);

		update_option( self::OPTION, $report, false );

		return $report;
	}

	/**
	 * The last scan, if there was one.
	 *
	 * @return array|null
	 */
	public static function latest() {
		$report = get_option( self::OPTION, null );

		return is_array( $report ) ? $report : null;
	}

	/**
	 * A handful of pages worth looking at.
	 *
	 * @return array<string>
	 */
	private static function pages() {
		$urls = array( home_url( '/' ) );

		// A shop page and a product, when there is one: tracking is often added
		// to the pages that lead to money and nowhere else.
		if ( function_exists( 'wc_get_page_permalink' ) ) {
			$shop = wc_get_page_permalink( 'shop' );

			if ( $shop ) {
				$urls[] = $shop;
			}

			foreach ( array( 'cart', 'checkout', 'myaccount' ) as $page ) {
				$address = wc_get_page_permalink( $page );

				if ( $address ) {
					$urls[] = $address;
				}
			}

			$products = get_posts(
				array(
					'post_type'      => 'product',
					'post_status'    => 'publish',
					'posts_per_page' => 1,
					'fields'         => 'ids',
					'no_found_rows'  => true,
				)
			);

			if ( $products ) {
				$urls[] = get_permalink( $products[0] );
			}
		}

		$posts = get_posts(
			array(
				'post_type'      => 'post',
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);

		if ( $posts ) {
			$urls[] = get_permalink( $posts[0] );
		}

		/**
		 * Filter which pages the consent scan looks at.
		 *
		 * @param array $urls Absolute URLs.
		 */
		return array_values( array_unique( array_filter( (array) apply_filters( 'nili_consent_scan_pages', $urls ) ) ) );
	}

	/**
	 * @return array
	 */
	private static function basket() {
		if ( ! function_exists( 'wc_get_products' ) || ! function_exists( 'wc_get_cart_url' ) ) {
			return array();
		}

		$products = wc_get_products(
			array(
				'type'         => 'simple',
				'status'       => 'publish',
				'stock_status' => 'instock',
				'limit'        => 1,
				'return'       => 'ids',
			)
		);

		if ( ! $products ) {
			return array();
		}

		$response = wp_remote_get(
			add_query_arg( 'add-to-cart', (int) $products[0], wc_get_cart_url() ),
			array(
				'timeout'     => 20,
				'redirection' => 0,
				'user-agent'  => 'Nili consent scan',
			)
		);

		return is_wp_error( $response ) ? array() : wp_remote_retrieve_cookies( $response );
	}

	/**
	 * Fetch one page as an ordinary visitor would see it.
	 *
	 * @param string $url     Absolute URL.
	 * @param array  $cookies Cookies to send.
	 * @return string HTML, or empty on failure.
	 */
	private static function fetch( $url, array $cookies = array() ) {
		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 20,
				// Logged out, so the scan sees the page a shopper gets rather
				// than an admin bar and whatever an editor's session loads.
				'cookies'     => $cookies,
				'sslverify'   => true,
				'redirection' => 3,
				'user-agent'  => 'Nili consent scan',
			)
		);

		if ( is_wp_error( $response ) ) {
			return '';
		}

		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return '';
		}

		return (string) wp_remote_retrieve_body( $response );
	}

	/**
	 * Which known services appear in one page.
	 *
	 * @param string $html Page HTML.
	 * @return array<string> Service ids.
	 */
	public static function detect( $html ) {
		$hits = array();
		$html = self::loaded_markup( $html );

		foreach ( Consent_Services::all() as $id => $service ) {
			foreach ( Consent_Services::patterns( $service, array( 'match', 'frames', 'beacon' ) ) as $needle ) {
				if ( false !== stripos( $html, $needle ) ) {
					$hits[] = $id;
					break;
				}
			}
		}

		return $hits;
	}

	/**
	 * @param string $html Page HTML.
	 * @return string
	 */
	private static function loaded_markup( $html ) {
		$out = preg_replace_callback(
			'#<!--(?:[^-]++|-(?!->))*+-->|<script\b((?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+)>((?:[^<]++|<(?!/script))*+)</script\s*>#i',
			static function ( $m ) {
				if ( '<!--' === substr( $m[0], 0, 4 ) ) {
					return '';
				}

				$attrs = $m[1];

				if ( false !== stripos( $attrs, 'data-nili-consent' ) ) {
					return $m[0];
				}

				if ( preg_match( '#(?<![\w-])src\s*=#i', $attrs ) ) {
					return $m[0];
				}

				$type = preg_match( '#(?<![\w-])type\s*=\s*["\']?([^"\'\s>]*)#i', $attrs, $found ) ? strtolower( $found[1] ) : '';

				return Consent_Services::loads_something( $m[2] ) && in_array( $type, Consent_Blocker::EXECUTABLE, true ) ? $m[0] : '';
			},
			(string) $html
		);

		return null === $out ? (string) $html : $out;
	}
}
