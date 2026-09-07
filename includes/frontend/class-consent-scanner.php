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
		$urls  = self::pages();
		$found = array();
		$seen  = array();

		foreach ( $urls as $url ) {
			$html = self::fetch( $url );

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

		/**
		 * Filter which pages the consent scan looks at.
		 *
		 * @param array $urls Absolute URLs.
		 */
		return array_values( array_unique( array_filter( (array) apply_filters( 'nili_consent_scan_pages', $urls ) ) ) );
	}

	/**
	 * Fetch one page as an ordinary visitor would see it.
	 *
	 * @param string $url Absolute URL.
	 * @return string HTML, or empty on failure.
	 */
	private static function fetch( $url ) {
		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 20,
				// Logged out, so the scan sees the page a shopper gets rather
				// than an admin bar and whatever an editor's session loads.
				'cookies'     => array(),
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

		foreach ( Consent_Services::all() as $id => $service ) {
			// Nili's own storage is not something to discover on the page; it
			// is here by definition and is declared without being detected.
			if ( ! $service['match'] ) {
				continue;
			}

			foreach ( (array) $service['match'] as $needle ) {
				if ( false !== stripos( $html, $needle ) ) {
					$hits[] = $id;
					break;
				}
			}
		}

		return $hits;
	}
}
