<?php
/**
 * Searching the catalogue with the conditions a shopper actually stated.
 *
 * "Wireless headphones under $80, not Beats" is three things at once: a
 * description, a price ceiling and an exclusion. Similarity search handles the
 * first and is blind to the other two. It will happily rank a $340 pair of
 * Beats first, because they are, semantically, extremely wireless headphones.
 *
 * So the two layers do what each is good at. Retrieval finds candidates by
 * meaning; this filters them on facts. And it filters against the live product
 * via wc_get_product()->get_price(), rather than against the "PRICE: $248.00"
 * line in the indexed text, because that line is a description of the price at
 * the moment of indexing and the shopper is asking about the price now.
 *
 * @package Nili
 */

namespace Nili\Actions;

use Nili\Knowledge\Retriever;

defined( 'ABSPATH' ) || exit;

/**
 * A filtered product search the model can call.
 */
class Catalogue_Actions {

	/**
	 * Candidates pulled from retrieval before filtering.
	 *
	 * Deliberately wider than the number returned. A price ceiling can remove
	 * most of a result set, and a search that surfaced four products and showed
	 * none is worse than one that considered thirty and showed three.
	 */
	const POOL = 30;

	/**
	 * Most products described back to the shopper.
	 */
	const SHOWN = 6;

	/**
	 * Register with the action registry.
	 *
	 * @return void
	 */
	public static function register() {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return;
		}

		Action_Registry::register(
			'find_products',
			array(
				'description'    => 'Search the shop when the request carries conditions as well as a description, a price limit, a brand or material to avoid, or a requirement that it be in stock. Put the descriptive part in "query" and each condition in its own argument. Do not use this for an ordinary question you can already answer from STORE KNOWLEDGE.',
				'requires_login' => false,
				'mutates'        => false,
				'args'           => array(
					'query'     => array(
						'type'     => 'string',
						'required' => true,
					),
					'max_price' => array( 'type' => 'float' ),
					'min_price' => array( 'type' => 'float' ),
					'exclude'   => array( 'type' => 'string' ),
					'in_stock'  => array( 'type' => 'bool' ),
				),
				'handler'        => array( __CLASS__, 'find' ),
			)
		);
	}

	/**
	 * Find products matching a description and a set of conditions.
	 *
	 * @param array $args Validated arguments.
	 * @return array
	 */
	public static function find( array $args ) {
		$query = isset( $args['query'] ) ? (string) $args['query'] : '';

		$records = ( new Retriever() )->search( $query, self::POOL );
		$seen    = array();
		$matches = array();
		$removed = 0;

		foreach ( $records as $record ) {
			if ( 'product' !== ( $record['source_type'] ?? '' ) ) {
				continue;
			}

			$id = (int) ( $record['source_id'] ?? 0 );

			// One product can occupy several chunks; it should be offered once.
			if ( ! $id || isset( $seen[ $id ] ) ) {
				continue;
			}

			$seen[ $id ] = true;

			$product = wc_get_product( $id );

			if ( ! $product || ! $product->is_visible() ) {
				continue;
			}

			if ( ! self::passes( $product, $args ) ) {
				++$removed;
				continue;
			}

			$match = array(
				'id'       => $id,
				'name'     => $product->get_name(),
				'price'    => wp_strip_all_tags( (string) wc_price( $product->get_price() ) ),
				'in_stock' => $product->is_in_stock(),
				'url'      => get_permalink( $id ),
			);

			$options = Cart_Actions::shopper_options( $product );

			if ( $options ) {
				$match['options'] = $options;
			}

			$matches[] = $match;

			if ( count( $matches ) >= self::SHOWN ) {
				break;
			}
		}

		/*
		 * The count of what was excluded is returned deliberately.
		 *
		 * Without it the model cannot tell "the shop sells nothing like this"
		 * from "the shop sells eleven of these and they are all above your
		 * budget", and those deserve very different sentences. One is a dead
		 * end; the other is a negotiation.
		 */
		return array(
			'ok'       => true,
			'products' => $matches,
			'filtered' => $removed,
			'note'     => $matches
				? 'Describe these in your own words. Do not invent any that are not listed. Where a product lists options, those are the choices in stock right now.'
				: 'Nothing in the shop met every condition. Say so plainly, and mention how many were ruled out if that number is above zero.',
		);
	}

	const BELOW = '(?:under|below|less than|cheaper than|up to|no more than|at most|max(?:imum)?|menos de|por debajo de|hasta|moins de|jusqu\'à|jusqu\'a|unter|weniger als|höchstens|meno di|sotto|fino a|abaixo de|onder|minder dan)';

	const ABOVE = '(?:over|above|more than|at least|min(?:imum)?|más de|plus de|über|mehr als|più di|oltre|mais de|acima de|boven|meer dan)';

	const AMOUNT = '[$£€¥₹]?\\s*(\\d{1,3}(?:[,. ]\\d{3})*(?:[.,]\\d{1,2})?|\\d+(?:[.,]\\d{1,2})?)\\s*(?:[$£€¥₹]|dollars?|euros?|pounds?|usd|eur|gbp)?';

	public static function price_limits( $text ) {
		$text = mb_strtolower( (string) $text );
		$text = preg_replace( '/(?:size|talla|taille|größe|taglia|tamanho|maat)\s*\d+/u', ' ', $text );
		$text = preg_replace( '/\d+(?:[.,]\d+)?\s*(?:working\s+)?(?:days?|hours?|weeks?|months?|years?|yrs?|cm|mm|m|kg|g|ml|l|inch(?:es)?|in|%|d[ií]as?|jours?|tage?n?|giorni|dias|dagen|ans|años|jahre)(?![\p{L}])/u', ' ', (string) $text );

		if ( ! preg_match( '/\d/', (string) $text ) ) {
			return null;
		}

		$between = '/(?:between|entre|zwischen|tra|tussen)\s+' . self::AMOUNT . '\s+(?:and|y|et|und|e|en|-)\s+' . self::AMOUNT . '/u';

		if ( preg_match( $between, $text, $m ) ) {
			$low  = self::amount( $m[1] );
			$high = self::amount( $m[2] );

			return $low < $high ? array( 'min' => $low, 'max' => $high ) : array( 'min' => $high, 'max' => $low );
		}

		$limits = array();

		if ( preg_match( '/(?<![\p{L}])' . self::BELOW . '\s+' . self::AMOUNT . '/u', $text, $m ) || preg_match( '/' . self::AMOUNT . '\s+(?:or less|or under|and under|or cheaper|max)(?![\p{L}])/u', $text, $m ) ) {
			$limits['max'] = self::amount( $m[1] );
		}

		if ( preg_match( '/(?<![\p{L}])' . self::ABOVE . '\s+' . self::AMOUNT . '/u', $text, $m ) || preg_match( '/' . self::AMOUNT . '\s+(?:or more|and up|and over|or above|plus)(?![\p{L}])/u', $text, $m ) ) {
			$limits['min'] = self::amount( $m[1] );
		}

		$limits = array_filter( $limits );

		return $limits ? $limits : null;
	}

	private static function amount( $raw ) {
		$raw = preg_replace( '/\s+/u', '', (string) $raw );

		if ( preg_match( '/^\d{1,3}(?:[,.]\d{3})+$/', $raw ) ) {
			return (float) preg_replace( '/[,.]/', '', $raw );
		}

		return (float) str_replace( ',', '.', $raw );
	}

	public static function within( array $records, array $limits, $count = self::SHOWN ) {
		$urls = array();

		foreach ( $records as $record ) {
			if ( 'product' !== ( $record['source_type'] ?? '' ) ) {
				continue;
			}

			$product = wc_get_product( (int) ( $record['source_id'] ?? 0 ) );

			if ( $product && $product->is_visible() && self::passes( $product, array( 'max_price' => $limits['max'] ?? null, 'min_price' => $limits['min'] ?? null ) ) ) {
				$urls[ $product->get_id() ] = (string) get_permalink( $product->get_id() );
			}
		}

		if ( count( $urls ) < $count && function_exists( 'wc_get_products' ) ) {
			$more = (array) wc_get_products(
				array(
					'status'       => 'publish',
					'limit'        => 60,
					'visibility'   => 'catalog',
					'stock_status' => 'instock',
					'orderby'      => 'popularity',
					'return'       => 'objects',
				)
			);

			foreach ( $more as $product ) {
				if ( count( $urls ) >= $count ) {
					break;
				}

				if ( is_object( $product ) && ! isset( $urls[ $product->get_id() ] ) && self::passes( $product, array( 'max_price' => $limits['max'] ?? null, 'min_price' => $limits['min'] ?? null ) ) ) {
					$urls[ $product->get_id() ] = (string) get_permalink( $product->get_id() );
				}
			}
		}

		return array_slice( array_values( $urls ), 0, $count );
	}

	/**
	 * Whether one product survives the stated conditions.
	 *
	 * @param \WC_Product $product Product.
	 * @param array       $args    Conditions.
	 * @return bool
	 */
	private static function passes( $product, array $args ) {
		if ( ! empty( $args['in_stock'] ) && ! $product->is_in_stock() ) {
			return false;
		}

		$price = $product->get_price();

		// A product with no price, "call for a quote", cannot satisfy a price
		// condition, so it is only excluded when one was actually asked for.
		if ( '' === $price || null === $price ) {
			if ( isset( $args['max_price'] ) || isset( $args['min_price'] ) ) {
				return false;
			}
		} else {
			$price = (float) $price;

			if ( isset( $args['max_price'] ) && $args['max_price'] > 0 && $price > $args['max_price'] ) {
				return false;
			}

			if ( isset( $args['min_price'] ) && $args['min_price'] > 0 && $price < $args['min_price'] ) {
				return false;
			}
		}

		if ( ! empty( $args['exclude'] ) ) {
			return ! self::mentions( $product, (string) $args['exclude'] );
		}

		return true;
	}

	/**
	 * Whether a product is associated with a word the shopper ruled out.
	 *
	 * Checks the name, its terms and its attributes rather than the full
	 * description, because "not Beats" means do not sell me that brand, not
	 * "no product whose review text happens to mention Beats". Matching the
	 * description would quietly exclude honest competitors.
	 *
	 * @param \WC_Product $product Product.
	 * @param string      $word    Term to avoid.
	 * @return bool
	 */
	private static function mentions( $product, $word ) {
		$word = trim( mb_strtolower( $word ) );

		if ( '' === $word ) {
			return false;
		}

		$haystack = array( $product->get_name() );

		foreach ( array( 'product_cat', 'product_tag', 'product_brand' ) as $taxonomy ) {
			$terms = get_the_terms( $product->get_id(), $taxonomy );

			if ( is_array( $terms ) ) {
				foreach ( $terms as $term ) {
					$haystack[] = $term->name;
				}
			}
		}

		foreach ( $product->get_attributes() as $attribute ) {
			if ( is_object( $attribute ) && method_exists( $attribute, 'get_options' ) ) {
				foreach ( (array) $attribute->get_options() as $option ) {
					$haystack[] = is_scalar( $option ) ? (string) $option : '';
				}
			}
		}

		foreach ( $haystack as $candidate ) {
			if ( '' !== $candidate && false !== mb_strpos( mb_strtolower( $candidate ), $word ) ) {
				return true;
			}
		}

		return false;
	}
}
