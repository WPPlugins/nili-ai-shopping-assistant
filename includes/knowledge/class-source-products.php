<?php
/**
 * Reads the WooCommerce catalogue.
 *
 * @package Nili
 */

namespace Nili\Knowledge;

use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Pulls products from the WooCommerce Store API.
 *
 * The route is dispatched in-process rather than over HTTP. A loopback request
 * to the site's own URL is the usual cause of "ingest works locally, fails on
 * the customer's host": page caches, basic auth, staging password walls and
 * split-horizon DNS all break it. Internal dispatch returns the same payload,
 * including the canonical permalinks that product links depend on.
 */
class Source_Products {

	const TYPE  = 'product';
	const ROUTE = '/wc/store/v1/products';

	/**
	 * Whether the catalogue can be read on this site.
	 *
	 * @return bool
	 */
	public static function is_available() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return false;
		}

		$routes = rest_get_server()->get_routes();

		return isset( $routes[ self::ROUTE ] );
	}

	/**
	 * Total number of published products.
	 *
	 * @return int
	 */
	public static function total() {
		if ( ! self::is_available() ) {
			return 0;
		}

		$response = self::request( 1, 1 );
		if ( ! $response ) {
			return 0;
		}

		$headers = $response->get_headers();

		return isset( $headers['X-WP-Total'] ) ? (int) $headers['X-WP-Total'] : 0;
	}

	/**
	 * Fetch one page of products, already formatted as records.
	 *
	 * @param int $page     1-based page number.
	 * @param int $per_page Products per page.
	 * @return array{records:array,total_pages:int}
	 */
	public static function page( $page, $per_page = 50 ) {
		$empty = array(
			'records'     => array(),
			'total_pages' => 0,
		);

		if ( ! self::is_available() ) {
			return $empty;
		}

		$response = self::request( $page, $per_page );
		if ( ! $response ) {
			return $empty;
		}

		$products = self::to_arrays( $response->get_data() );
		if ( ! is_array( $products ) ) {
			return $empty;
		}

		$headers     = $response->get_headers();
		$total_pages = isset( $headers['X-WP-TotalPages'] ) ? (int) $headers['X-WP-TotalPages'] : 1;

		$records = array();
		foreach ( $products as $product ) {
			if ( ! is_array( $product ) || empty( $product['id'] ) ) {
				continue;
			}

			// One record per product. Bundling several products into a chunk
			// saves embedding calls but blurs them together at retrieval time,
			// and embeddings are cheap enough that precision wins.
			$record                = Record_Formatter::product( $product );
			$record['source_type'] = self::TYPE;
			$record['source_id']   = (string) $product['id'];
			$record['chunk_index'] = 0;

			$records[] = $record;
		}

		return array(
			'records'     => $records,
			'total_pages' => $total_pages,
		);
	}

	/**
	 * Normalise a REST payload to nested arrays.
	 *
	 * Dispatched in-process, the Store API hands back objects rather than the
	 * arrays you get over HTTP, because nothing has been through JSON
	 * serialisation yet. Every caller here expects arrays, so convert once at
	 * the boundary rather than type-checking at every field.
	 *
	 * @param mixed $data Raw response data.
	 * @return mixed
	 */
	public static function to_arrays( $data ) {
		if ( is_array( $data ) || is_object( $data ) ) {
			$decoded = json_decode( wp_json_encode( $data ), true );

			return null === $decoded ? $data : $decoded;
		}

		return $data;
	}

	/**
	 * Dispatch the Store API route internally.
	 *
	 * @param int $page     Page number.
	 * @param int $per_page Page size.
	 * @return \WP_REST_Response|null
	 */
	private static function request( $page, $per_page ) {
		$request = new WP_REST_Request( 'GET', self::ROUTE );
		$request->set_query_params(
			array(
				'page'               => max( 1, (int) $page ),
				'per_page'           => min( 100, max( 1, (int) $per_page ) ),
				'orderby'            => 'id',
				'order'              => 'asc',
				'catalog_visibility' => 'visible',
			)
		);

		$response = rest_do_request( $request );

		if ( $response->is_error() ) {
			return null;
		}

		return $response;
	}
}
