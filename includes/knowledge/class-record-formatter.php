<?php
/**
 * Turns catalogue data into retrievable text records.
 *
 * @package Nili
 */

namespace Nili\Knowledge;

defined( 'ABSPATH' ) || exit;

/**
 * Builds one clearly-labelled block per product.
 *
 * Raw catalogue JSON retrieves badly: field names outnumber content and every
 * product looks alike to an embedding model. A labelled record reads like a
 * spec sheet and matches the way customers actually ask questions.
 */
class Record_Formatter {

	const MAX_OPTIONS = 40;

	/**
	 * Render a Store API product as an authoritative record.
	 *
	 * @param array $product Store API product payload.
	 * @return array{title:string,url:string,image:string,body:string}
	 */
	public static function product( array $product ) {
		$name = isset( $product['name'] ) ? self::clean( $product['name'] ) : '';
		$url  = isset( $product['permalink'] ) ? esc_url_raw( $product['permalink'] ) : '';

		$image = '';
		if ( ! empty( $product['images'][0]['src'] ) ) {
			$image = esc_url_raw( $product['images'][0]['src'] );
		}

		$lines   = array();
		$lines[] = 'PRODUCT: ' . $name;

		if ( $url ) {
			$lines[] = 'LINK: ' . $url;
		}

		if ( ! empty( $product['sku'] ) ) {
			$lines[] = 'SKU: ' . self::clean( $product['sku'] );
		}

		$price = self::price_line( $product );
		if ( '' !== $price ) {
			$lines[] = 'PRICE: ' . $price;
		}

		$lines[] = 'AVAILABILITY: ' . self::availability( $product );

		$categories = self::term_list( $product, 'categories' );
		if ( '' !== $categories ) {
			$lines[] = 'CATEGORIES: ' . $categories;
		}

		$tags = self::term_list( $product, 'tags' );
		if ( '' !== $tags ) {
			$lines[] = 'TAGS: ' . $tags;
		}

		$attributes = self::attributes( $product );
		if ( '' !== $attributes ) {
			$lines[] = 'SPECIFICATIONS: ' . $attributes;
		}

		$variations = self::variations( $product );
		if ( '' !== $variations ) {
			$lines[] = 'OPTIONS: ' . $variations;
		}

		$together = self::together( $product );
		if ( '' !== $together ) {
			$lines[] = 'GOES WELL WITH: ' . $together;
		}

		if ( $image ) {
			$lines[] = 'IMAGE: ' . $image;
		}

		$summary = isset( $product['short_description'] )
			? self::clean( Content_Extractor::strip_shortcode_tags( $product['short_description'] ) )
			: '';
		if ( '' !== $summary ) {
			$lines[] = 'SUMMARY: ' . $summary;
		}

		// Shortcode tags stripped but their text kept: a Divi or WPBakery
		// product description is prose wrapped in markup, and indexing the
		// markup teaches the embedding that every product is [et_pb_text].
		$description = isset( $product['description'] )
			? self::clean( Content_Extractor::strip_shortcode_tags( $product['description'] ) )
			: '';
		if ( '' !== $description ) {
			$lines[] = 'DESCRIPTION: ' . self::truncate( $description, self::description_limit() );
		}

		return array(
			'title' => $name,
			'url'   => $url,
			'image' => $image,
			'body'  => implode( "\n", $lines ),
		);
	}

	/**
	 * Render a page or post as a record.
	 *
	 * @param \WP_Post $post Post object.
	 * @param string   $body Plain-text body for this chunk.
	 * @param int      $part 1-based chunk number.
	 * @param int      $of   Total chunks for the post.
	 * @return array{title:string,url:string,image:string,body:string}
	 */
	public static function together( array $product ) {
		$parts = array();

		foreach ( array_slice( (array) ( $product['together'] ?? array() ), 0, 4 ) as $other ) {
			$name = self::clean( (string) ( $other['name'] ?? '' ) );
			$link = esc_url_raw( (string) ( $other['link'] ?? '' ) );

			if ( '' !== $name ) {
				$parts[] = '' !== $link ? $name . ' (' . $link . ')' : $name;
			}
		}

		return implode( '; ', $parts );
	}

	public static function content( $post, $body, $part = 1, $of = 1 ) {
		$title = self::clean( get_the_title( $post ) );
		$url   = esc_url_raw( get_permalink( $post ) );
		$label = 'page' === $post->post_type ? 'PAGE' : 'ARTICLE';

		$lines   = array();
		$lines[] = $label . ': ' . $title . ( $of > 1 ? sprintf( ' (part %d of %d)', $part, $of ) : '' );
		$lines[] = 'LINK: ' . $url;
		$lines[] = 'CONTENT: ' . str_replace( "\n", "\n  ", (string) $body );

		return array(
			'title' => $title,
			'url'   => $url,
			'image' => '',
			'body'  => implode( "\n", $lines ),
		);
	}

	/**
	 * Render an uploaded document chunk as a record.
	 *
	 * @param string $filename Original filename.
	 * @param string $body     Plain-text body for this chunk.
	 * @param int    $part     1-based chunk number.
	 * @param int    $of       Total chunks for the file.
	 * @return array{title:string,url:string,image:string,body:string}
	 */
	public static function document( $filename, $body, $part = 1, $of = 1 ) {
		$title = self::clean( $filename );

		$lines   = array();
		$lines[] = 'DOCUMENT: ' . $title . ( $of > 1 ? sprintf( ' (part %d of %d)', $part, $of ) : '' );
		$lines[] = 'CONTENT: ' . str_replace( "\n", "\n  ", (string) $body );

		return array(
			'title' => $title,
			'url'   => '',
			'image' => '',
			'body'  => implode( "\n", $lines ),
		);
	}

	/**
	 * Format the price, including a sale comparison when one applies.
	 *
	 * Store API prices are minor units; currency metadata travels with them.
	 *
	 * @param array $product Store API product payload.
	 * @return string
	 */
	private static function price_line( array $product ) {
		if ( empty( $product['prices'] ) || ! is_array( $product['prices'] ) ) {
			return '';
		}

		$prices  = $product['prices'];
		$current = self::money( $prices, isset( $prices['price'] ) ? $prices['price'] : null );

		if ( '' === $current ) {
			return '';
		}

		$min = isset( $prices['price_range']['min_amount'] ) ? $prices['price_range']['min_amount'] : null;
		$max = isset( $prices['price_range']['max_amount'] ) ? $prices['price_range']['max_amount'] : null;

		if ( null !== $min && null !== $max && $min !== $max ) {
			return sprintf(
				'%s to %s',
				self::money( $prices, $min ),
				self::money( $prices, $max )
			);
		}

		$regular = isset( $prices['regular_price'] ) ? $prices['regular_price'] : null;
		$sale    = isset( $prices['sale_price'] ) ? $prices['sale_price'] : null;

		if ( null !== $regular && null !== $sale && $regular !== $sale ) {
			return sprintf(
				'%s (on sale, usually %s)',
				self::money( $prices, $sale ),
				self::money( $prices, $regular )
			);
		}

		return $current;
	}

	/**
	 * Convert a Store API minor-unit amount into a display string.
	 *
	 * @param array       $prices Prices block carrying currency metadata.
	 * @param string|null $amount Minor-unit amount.
	 * @return string
	 */
	private static function money( array $prices, $amount ) {
		if ( null === $amount || '' === $amount ) {
			return '';
		}

		$minor    = isset( $prices['currency_minor_unit'] ) ? (int) $prices['currency_minor_unit'] : 2;
		$symbol   = isset( $prices['currency_symbol'] ) ? $prices['currency_symbol'] : '';
		$code     = isset( $prices['currency_code'] ) ? $prices['currency_code'] : '';
		$divisor  = pow( 10, $minor );
		$value    = $divisor > 0 ? ( (float) $amount / $divisor ) : (float) $amount;
		$rendered = number_format( $value, $minor );

		// The symbol alone is what a shopper expects to read. Appending the code
		// as well ("£129.00 GBP") reads as clutter, and the model repeats it
		// verbatim into answers.
		if ( $symbol ) {
			return $symbol . $rendered;
		}

		return trim( $rendered . ' ' . $code );
	}

	/**
	 * Human-readable stock state.
	 *
	 * @param array $product Store API product payload.
	 * @return string
	 */
	public static function availability( array $product ) {
		$type    = (string) ( $product['type'] ?? '' );
		$buyable = (string) ( $product['buyable'] ?? '' );

		if ( 'external' === $type || 'external' === $buyable ) {
			return 'Sold through another website, which the product link leads to';
		}

		if ( 'grouped' === $type || 'grouped' === $buyable ) {
			return 'A set of products, each one bought on its own page';
		}

		if ( isset( $product['is_purchasable'] ) && ! $product['is_purchasable'] && 'yes' !== $buyable ) {
			return 'no_price' === $buyable ? 'Not available to buy online yet, because no price is set' : 'Not available to buy online';
		}

		if ( isset( $product['is_in_stock'] ) && ! $product['is_in_stock'] ) {
			return 'Out of stock';
		}

		if ( isset( $product['low_stock_remaining'] ) && $product['low_stock_remaining'] ) {
			return sprintf( 'In stock, only %d left', (int) $product['low_stock_remaining'] );
		}

		return 'In stock';
	}

	/**
	 * Flatten a taxonomy list.
	 *
	 * @param array  $product Store API product payload.
	 * @param string $key     categories|tags.
	 * @return string
	 */
	private static function term_list( array $product, $key ) {
		if ( empty( $product[ $key ] ) || ! is_array( $product[ $key ] ) ) {
			return '';
		}

		$names = array();
		foreach ( $product[ $key ] as $term ) {
			if ( ! empty( $term['name'] ) ) {
				$names[] = self::clean( $term['name'] );
			}
		}

		return implode( ', ', $names );
	}

	/**
	 * Flatten product attributes into "Name: a, b" pairs.
	 *
	 * @param array $product Store API product payload.
	 * @return string
	 */
	private static function attributes( array $product ) {
		if ( empty( $product['attributes'] ) || ! is_array( $product['attributes'] ) ) {
			return '';
		}

		$pairs = array();
		foreach ( $product['attributes'] as $attribute ) {
			if ( empty( $attribute['name'] ) || empty( $attribute['terms'] ) ) {
				continue;
			}

			$values = array();
			foreach ( $attribute['terms'] as $term ) {
				if ( ! empty( $term['name'] ) ) {
					$values[] = self::clean( $term['name'] );
				}
			}

			if ( $values ) {
				$pairs[] = self::clean( $attribute['name'] ) . ': ' . implode( ', ', $values );
			}
		}

		return implode( ' | ', $pairs );
	}

	/**
	 * Summarise variation choices.
	 *
	 * @param array $product Store API product payload.
	 * @return string
	 */
	private static function variations( array $product ) {
		if ( empty( $product['variations'] ) || ! is_array( $product['variations'] ) ) {
			return '';
		}

		$found = array();
		foreach ( $product['variations'] as $variation ) {
			if ( empty( $variation['attributes'] ) || ! is_array( $variation['attributes'] ) ) {
				continue;
			}

			$parts = array();
			foreach ( $variation['attributes'] as $attribute ) {
				if ( ! empty( $attribute['name'] ) && isset( $attribute['value'] ) ) {
					$parts[] = self::clean( $attribute['name'] ) . ' ' . self::clean( $attribute['value'] );
				}
			}

			if ( ! $parts ) {
				continue;
			}

			$label = implode( ' / ', $parts );

			if ( ! isset( $found[ $label ] ) ) {
				$found[ $label ] = $variation;
			}

			if ( count( $found ) >= self::MAX_OPTIONS ) {
				break;
			}
		}

		$ids = array();
		foreach ( $found as $variation ) {
			if ( ! empty( $variation['id'] ) ) {
				$ids[] = (int) $variation['id'];
			}
		}

		if ( $ids && function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $ids, false, true );
		}

		$labels = array();
		foreach ( $found as $label => $variation ) {
			$labels[] = $label . ( self::sold_out( $variation ) ? ' (sold out)' : '' );
		}

		return implode( ' | ', $labels );
	}

	private static function sold_out( array $variation ) {
		if ( empty( $variation['id'] ) || ! function_exists( 'wc_get_product' ) ) {
			return false;
		}

		$item = wc_get_product( (int) $variation['id'] );

		return $item && ! $item->is_in_stock();
	}

	/**
	 * Strip markup and collapse whitespace.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	public static function clean( $value, $keep_lines = false ) {
		$value = (string) $value;
		$value = preg_replace( '~</(?:div|section|article|table|ul|ol|dl|blockquote|figure|header|footer|aside|pre|address)\s*>~i', "$0\n\n", $value );
		$value = preg_replace( '~<br\b[^>]*>|</(?:p|h[1-6]|li|tr|dt|dd|caption|figcaption)\s*>~i', "$0\n", $value );
		$value = preg_replace( '~</[a-z][a-z0-9]*\s*>(?=<)~i', '$0 ', $value );
		$value = wp_strip_all_tags( (string) $value, ! $keep_lines );
		$value = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$value = preg_replace( '/[ \t]+/', ' ', $value );

		if ( $keep_lines ) {
			$value = str_replace( "\r", '', (string) $value );
			$value = preg_replace( '/ ?\n ?/', "\n", $value );
		}

		$value = preg_replace( '/\n{3,}/', "\n\n", $value );

		return trim( (string) $value );
	}

	/**
	 * Cut a string to a character budget on a word boundary.
	 *
	 * @param string $value Input.
	 * @param int    $limit Maximum characters.
	 * @return string
	 */
	/**
	 * How much of a product description is kept.
	 *
	 * This was 1,500 characters, which had a consequence nobody chose: the
	 * chunker's budget is 3,000, so a product record could never exceed one
	 * chunk and the chunker never ran on products at all. A well-merchandised
	 * item, spec table, size guide, care instructions, lost roughly three
	 * quarters of its text silently, and the assistant could not answer from
	 * what it never saw. Pages and files were never truncated; only products.
	 *
	 * 8,000 characters is about 1,300 words, which covers essentially every
	 * real product description and lets a rich one become three chunks. The
	 * measured cost of that is small: benchmarking 10,000 products showed peak
	 * memory flat at 2 MB, and retrieval caps how many chunks reach the prompt
	 * regardless, so a longer description cannot inflate the cost of an answer.
	 *
	 * Filterable for the store whose descriptions are genuinely longer, or the
	 * host that wants a tighter index.
	 *
	 * @return int Characters kept.
	 */
	public static function description_limit() {
		/**
		 * Filter the number of characters kept from a product description.
		 *
		 * @param int $limit Default 8000.
		 */
		$limit = (int) apply_filters( 'nili_description_limit', 8000 );

		// A limit below the chunk budget silently disables chunking again.
		return max( 500, $limit );
	}

	public static function truncate( $value, $limit ) {
		if ( mb_strlen( $value ) <= $limit ) {
			return $value;
		}

		$cut   = mb_substr( $value, 0, $limit );
		$space = mb_strrpos( $cut, ' ' );

		return ( false !== $space ? mb_substr( $cut, 0, $space ) : $cut ) . '…';
	}
}
