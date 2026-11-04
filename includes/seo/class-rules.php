<?php
/**
 * @package Nili
 */

namespace Nili\Seo;

defined( 'ABSPATH' ) || exit;

class Rules {

	const VERSION = 1;

	const PASS = 'pass';

	const FAIL = 'fail';

	const UNKNOWN = 'unknown';

	const MUST = 'must';

	const WORTH = 'worth';

	const COMMON_QUESTION = 3;

	const STALE_DAYS = 365;

	const LIMITS = array(
		'product'  => array(
			'words' => 40,
			'title' => 70,
		),
		'policy'   => array(
			'words' => 80,
			'title' => 65,
		),
		'page'     => array(
			'words' => 60,
			'title' => 65,
		),
		'post'     => array(
			'words' => 200,
			'title' => 70,
		),
		'category' => array(
			'words' => 20,
			'title' => 65,
		),
	);

	/**
	 * @param int  $shoppers Shoppers who asked.
	 * @param bool $matched  Whether an existing page or product should answer it.
	 * @return string
	 */
	public static function question_level( $shoppers, $matched = true ) {
		return $matched && (int) $shoppers >= self::COMMON_QUESTION ? self::MUST : self::WORTH;
	}

	/**
	 * @param array $facts Page facts.
	 * @param array $store Store-wide facts.
	 * @return array
	 */
	public static function evaluate( array $facts, array $store = array() ) {
		$facts = array_merge(
			array(
				'type'        => 'page',
				'name'        => '',
				'title'       => '',
				'title_exact' => true,
				'description' => '',
				'hidden'      => false,
				'text_read'   => true,
				'shape_read'  => true,
				'words'       => 0,
				'body_h1'     => 0,
				'images'      => 0,
				'images_bare' => 0,
				'modified'    => 0,
				'link_free'   => false,
				'listed'      => false,
				'has_text'    => true,
				'product'     => array(),
			),
			$facts
		);

		$store = array_merge(
			array(
				'store_hidden' => false,
				'dup_title'    => array(),
				'dup_desc'     => array(),
				'dup_text'     => array(),
				'links_in'     => null,
				'question'     => null,
				'now'          => 0,
			),
			$store
		);

		$type    = isset( self::LIMITS[ $facts['type'] ] ) ? $facts['type'] : 'page';
		$limits  = self::LIMITS[ $type ];
		$results = array();

		$add = static function ( $id, $state, $level, array $data = array() ) use ( &$results ) {
			$results[] = array(
				'id'    => $id,
				'state' => $state,
				'level' => $level,
				'data'  => $data,
			);
		};

		if ( $store['store_hidden'] ) {
			$add( 'hidden', self::FAIL, self::MUST, array( 'store' => 1 ) );
		} elseif ( null === $facts['hidden'] ) {
			$add( 'hidden', self::UNKNOWN, self::MUST );
		} else {
			$add( 'hidden', $facts['hidden'] ? self::FAIL : self::PASS, self::MUST );
		}

		$has_title = '' !== trim( (string) $facts['title'] );

		$add( 'title', $has_title ? self::PASS : self::FAIL, self::MUST );

		if ( $has_title && true !== $facts['hidden'] ) {
			$add( 'dup_title', $store['dup_title'] ? self::FAIL : self::PASS, self::MUST, $store['dup_title'] );
		}

		if ( is_array( $store['question'] ) ) {
			$question = $store['question'];
			$top      = isset( $question['top'] ) ? (int) $question['top'] : 0;
			$open     = isset( $question['unanswered'] ) ? (int) $question['unanswered'] : 0;

			if ( $open > 0 ) {
				$add( 'question', self::FAIL, self::question_level( $top ), $question );
			} else {
				$add( 'question', self::PASS, self::WORTH, $question );
			}
		}

		if ( null === $facts['description'] ) {
			$add( 'description', self::UNKNOWN, self::WORTH );
		} else {
			$add( 'description', '' === trim( (string) $facts['description'] ) ? self::FAIL : self::PASS, self::WORTH );
		}

		if ( $has_title ) {
			if ( ! $facts['title_exact'] ) {
				$add( 'title_length', self::UNKNOWN, self::WORTH );
			} else {
				$width = Text::width( $facts['title'] );

				$add( 'title_length', $width > $limits['title'] ? self::FAIL : self::PASS, self::WORTH, array( 'width' => $width ) );
			}
		}

		if ( ! $facts['shape_read'] ) {
			$add( 'heading', self::UNKNOWN, self::WORTH );
		} elseif ( '' === trim( (string) $facts['name'] ) ) {
			$add( 'heading', self::FAIL, self::WORTH, array( 'kind' => 'none' ) );
		} elseif ( (int) $facts['body_h1'] > 0 ) {
			$add( 'heading', self::FAIL, self::WORTH, array( 'kind' => 'several' ) );
		} else {
			$add( 'heading', self::PASS, self::WORTH );
		}

		$is_product = 'product' === $type;

		if ( ! $facts['text_read'] ) {
			$add( 'thin', self::UNKNOWN, self::WORTH );
		} elseif ( ! $is_product || ! empty( $facts['has_text'] ) ) {
			$add( 'thin', (int) $facts['words'] < $limits['words'] ? self::FAIL : self::PASS, self::WORTH, array( 'words' => (int) $facts['words'] ) );
		}

		if ( ! $facts['shape_read'] ) {
			$add( 'pictures', self::UNKNOWN, self::WORTH );
		} elseif ( (int) $facts['images'] > 0 ) {
			$bare = (int) $facts['images_bare'];

			$add( 'pictures', $bare > 0 ? self::FAIL : self::PASS, self::WORTH, array( 'missing' => $bare ) );
		}

		if ( 'category' !== $type && ! $facts['link_free'] ) {
			if ( $is_product && ! empty( $facts['listed'] ) ) {
				$add( 'links_in', self::PASS, self::WORTH, array( 'listed' => empty( $facts['product']['category'] ) ? 'shop' : 'category' ) );
			} elseif ( null === $store['links_in'] ) {
				$add( 'links_in', self::UNKNOWN, self::WORTH );
			} else {
				$add( 'links_in', (int) $store['links_in'] > 0 ? self::PASS : self::FAIL, self::WORTH );
			}
		}

		if ( '' !== trim( (string) $facts['description'] ) && true !== $facts['hidden'] ) {
			$add( 'dup_desc', $store['dup_desc'] ? self::FAIL : self::PASS, self::WORTH, $store['dup_desc'] );
		}

		if ( 'policy' === $type && (int) $facts['modified'] > 0 && (int) $store['now'] > 0 ) {
			$days = (int) floor( ( (int) $store['now'] - (int) $facts['modified'] ) / 86400 );

			$add( 'stale', $days > self::STALE_DAYS ? self::FAIL : self::PASS, self::WORTH, array( 'days' => $days ) );
		}

		if ( $is_product ) {
			self::product_checks( (array) $facts['product'], $store, $add );
		}

		return $results;
	}

	/**
	 * @param array    $product Product facts.
	 * @param array    $store   Store-wide facts.
	 * @param callable $add     Result writer.
	 * @return void
	 */
	private static function product_checks( array $product, array $store, callable $add ) {
		$product = array_merge(
			array(
				'text_hash'    => '',
				'has_text'     => false,
				'photo'        => false,
				'price'        => false,
				'stock'        => false,
				'sizes_said'   => false,
				'size_option'  => false,
				'code'         => false,
				'category'     => false,
			),
			$product
		);

		if ( '' !== $product['text_hash'] ) {
			$add( 'dup_text', $store['dup_text'] ? self::FAIL : self::PASS, self::WORTH, $store['dup_text'] );
		}

		$add( 'p_text', $product['has_text'] ? self::PASS : self::FAIL, self::WORTH );
		$add( 'p_photo', $product['photo'] ? self::PASS : self::FAIL, self::WORTH );

		if ( null !== $product['price'] ) {
			$add( 'p_price', $product['price'] ? self::PASS : self::FAIL, self::WORTH );
		}

		$add( 'p_stock', $product['stock'] ? self::PASS : self::FAIL, self::WORTH );

		if ( $product['sizes_said'] ) {
			$add( 'p_sizes', $product['size_option'] ? self::PASS : self::FAIL, self::WORTH );
		}

		$add( 'p_code', $product['code'] ? self::PASS : self::FAIL, self::WORTH );
		$add( 'p_category', $product['category'] ? self::PASS : self::FAIL, self::WORTH );
		$add( 'live_price', self::UNKNOWN, self::WORTH );
	}
}
