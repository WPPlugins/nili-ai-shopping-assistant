<?php

namespace Nili\Actions;

use Nili\Activity;
use Nili\Settings;

defined( 'ABSPATH' ) || exit;

class Compare_Actions {

	const SLOTS = array( 'product_1', 'product_2', 'product_3' );

	const SUMMARY_LENGTH = 300;

	const NOT_STATED = 'not stated';

	public static function register() {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return;
		}

		$args = array();

		foreach ( self::SLOTS as $slot ) {
			$args[ $slot ] = array(
				'type'     => 'string',
				'required' => 'product_3' !== $slot,
			);
		}

		Action_Registry::register(
			'compare_products',
			array(
				'description'    => 'Compare two or three products from this shop side by side, when the shopper asks how they differ or which one to choose. Pass each product\'s LINK exactly as shown in STORE KNOWLEDGE, as product_1, product_2 and, for a third, product_3.',
				'requires_login' => false,
				'mutates'        => false,
				'ability'        => 'ability_compare',
				'args'           => $args,
				'handler'        => array( __CLASS__, 'compare' ),
			)
		);
	}

	public static function prompt_sections() {
		$sections = array();

		if ( Settings::get( 'ability_compare' ) ) {
			$sections[] = 'COMPARING PRODUCTS:
When the shopper is weighing two or three products, lay out what differs between them plainly first, one short line per difference. Then say which one suits which need, for example "the first if you walk in rain, the second if weight matters most". Use only facts the shop gave you about these products. If a detail is not stated for one of them, say the listing does not give it rather than guessing, and never invent a feature, a measurement or a review. Do not call one product better overall.';
		}

		if ( Settings::get( 'ability_guided_finder' ) ) {
			$sections[] = 'HELPING A SHOPPER CHOOSE:
When a request is too vague to choose well, for example "a gift for my dad" or "something for the kitchen", ask one short question at a time before recommending: who it is for, their budget, and how it will be used, in whichever order matters most. In that first reply name no products at all. Ask at most three questions in the whole conversation, and stop as soon as you know enough. Then search the shop and recommend at most three products that fit the person and the use you were told about, saying briefly why each one fits, and leave out anything that does not suit them. Never ask when the request is already specific, such as a named product, a type of product with a size, colour or price, or a clear use. If the shopper would rather not answer, recommend from what you already know. For a request this vague, this replaces the usual rule of recommending before asking.';
		}

		return $sections;
	}

	public static function compare( array $args ) {
		$ids = array();

		foreach ( self::SLOTS as $slot ) {
			if ( empty( $args[ $slot ] ) ) {
				continue;
			}

			$id = Cart_Actions::id_from_link( (string) $args[ $slot ] );

			if ( ! $id ) {
				return self::refuse( 'not_in_this_shop' );
			}

			$ids[ $id ] = $id;
		}

		if ( count( $ids ) < 2 || count( $ids ) > count( self::SLOTS ) ) {
			return self::refuse( 'needs_two_or_three_products' );
		}

		$products = array();

		foreach ( $ids as $id ) {
			$product = self::shop_product( $id );

			if ( ! $product ) {
				return self::refuse( 'not_in_this_shop' );
			}

			$products[] = $product;
		}

		$described = array_map( array( __CLASS__, 'describe' ), $products );
		$features  = array_map( array( __CLASS__, 'features' ), $described );
		$compared  = self::differences( $described, $features );

		Activity::record( 'compare', implode( ' and ', array_column( $described, 'name' ) ) );

		return array(
			'ok'          => true,
			'products'    => $described,
			'differences' => $compared['differences'],
			'shared'      => $compared['shared'],
			'note'        => 'Lay out the differences plainly, then say which product suits which need. Use only these facts. Where a value is "' . self::NOT_STATED . '", say the listing does not give it.',
		);
	}

	public static function shop_product( $id ) {
		$product = $id ? wc_get_product( (int) $id ) : null;

		if ( ! $product || ! $product->exists() ) {
			return null;
		}

		if ( 'publish' !== $product->get_status() || ! $product->is_visible() ) {
			return null;
		}

		if ( method_exists( $product, 'get_post_password' ) && '' !== (string) $product->get_post_password() ) {
			return null;
		}

		return $product;
	}

	public static function describe( $product ) {
		$id   = (int) $product->get_id();
		$data = array(
			'name'         => html_entity_decode( wp_strip_all_tags( (string) $product->get_name() ), ENT_QUOTES, 'UTF-8' ),
			'url'          => get_permalink( $id ),
			'price'        => self::money( $product->get_price() ),
			'availability' => self::availability( $product->get_stock_status() ),
		);

		if ( $product->is_on_sale() && '' !== (string) $product->get_regular_price() ) {
			$data['regular_price'] = self::money( $product->get_regular_price() );
		}

		$reviews = (int) $product->get_rating_count();

		if ( $reviews > 0 ) {
			$data['rating']  = round( (float) $product->get_average_rating(), 1 );
			$data['reviews'] = $reviews;
		}

		$attributes = array();

		foreach ( (array) $product->get_attributes() as $key => $attribute ) {
			$name = is_object( $attribute ) && method_exists( $attribute, 'get_name' ) ? (string) $attribute->get_name() : (string) $key;

			if ( is_object( $attribute ) && method_exists( $attribute, 'get_visible' ) && ! $attribute->get_visible() ) {
				continue;
			}

			$value = trim( wp_strip_all_tags( (string) $product->get_attribute( $name ) ) );

			if ( '' === $name || '' === $value ) {
				continue;
			}

			$attributes[ self::clean( wc_attribute_label( $name, $product ) ) ] = self::clean( $value );
		}

		$data['attributes'] = $attributes;

		if ( $product->has_weight() ) {
			$data['weight'] = self::clean( wc_format_weight( $product->get_weight() ) );
		}

		if ( $product->has_dimensions() ) {
			$data['dimensions'] = self::clean( wc_format_dimensions( $product->get_dimensions( false ) ) );
		}

		$summary = self::clean( (string) $product->get_short_description() );

		if ( '' === $summary ) {
			$summary = self::clean( (string) $product->get_description() );
		}

		if ( '' !== $summary ) {
			$data['summary'] = mb_strlen( $summary ) > self::SUMMARY_LENGTH ? rtrim( mb_substr( $summary, 0, self::SUMMARY_LENGTH ) ) . '...' : $summary;
		}

		return $data;
	}

	public static function features( array $described ) {
		$features = array(
			'Price'        => $described['price'],
			'Availability' => $described['availability'],
			'Rating'       => isset( $described['rating'] ) ? sprintf( '%s out of 5 from %d reviews', $described['rating'], $described['reviews'] ) : '',
		);

		foreach ( $described['attributes'] as $label => $value ) {
			$features[ $label ] = $value;
		}

		$features['Weight']     = $described['weight'] ?? '';
		$features['Dimensions'] = $described['dimensions'] ?? '';

		return $features;
	}

	public static function differences( array $described, array $features ) {
		$labels = array();

		foreach ( $features as $set ) {
			foreach ( array_keys( $set ) as $label ) {
				$labels[ $label ] = true;
			}
		}

		$differences = array();
		$shared      = array();

		foreach ( array_keys( $labels ) as $label ) {
			$values = array();

			foreach ( $features as $index => $set ) {
				$values[ $index ] = isset( $set[ $label ] ) ? (string) $set[ $label ] : '';
			}

			$distinct = array_unique( array_map( 'mb_strtolower', $values ) );

			if ( 1 === count( $distinct ) ) {
				if ( '' !== reset( $values ) ) {
					$shared[ $label ] = reset( $values );
				}

				continue;
			}

			$row = array(
				'feature' => $label,
				'values'  => array(),
			);

			foreach ( $values as $index => $value ) {
				$row['values'][] = array(
					'product' => $described[ $index ]['name'],
					'value'   => '' === $value ? self::NOT_STATED : $value,
				);
			}

			$differences[] = $row;
		}

		return array(
			'differences' => $differences,
			'shared'      => $shared,
		);
	}

	private static function refuse( $reason ) {
		return array(
			'ok'     => false,
			'reason' => $reason,
			'note'   => 'not_in_this_shop' === $reason
				? 'At least one of those is not a product this shop sells. Say so plainly and offer to compare products from this shop instead.'
				: 'Only two or three different products from this shop can be compared at once. Say so plainly and ask which ones the shopper means.',
		);
	}

	private static function money( $amount ) {
		if ( '' === $amount || null === $amount ) {
			return '';
		}

		return html_entity_decode( wp_strip_all_tags( (string) wc_price( (float) $amount ) ), ENT_QUOTES, 'UTF-8' );
	}

	private static function availability( $status ) {
		switch ( (string) $status ) {
			case 'instock':
				return 'In stock';
			case 'onbackorder':
				return 'Available on backorder';
			case 'outofstock':
				return 'Out of stock';
			default:
				return '';
		}
	}

	private static function clean( $text ) {
		$text = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES, 'UTF-8' );

		return trim( preg_replace( '/\s+/u', ' ', $text ) );
	}
}
