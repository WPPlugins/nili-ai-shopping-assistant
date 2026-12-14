<?php
/**
 * @package Nili
 */

namespace Nili\Admin;

defined( 'ABSPATH' ) || exit;

class Test_Questions {

	const LIMIT = 5;

	public static function build() {
		$products = self::products();
		$out      = array();

		$stocked = self::first( $products, array( __CLASS__, 'in_stock' ) );
		if ( $stocked ) {
			/* translators: %s: product name. */
			$out[] = sprintf( __( 'Is the %s in stock?', 'nili-ai-shopping-assistant' ), $stocked->get_name() );
		}

		$variable = self::first( $products, array( __CLASS__, 'has_options' ) );
		if ( $variable ) {
			$label = self::option_label( $variable );
			$out[] = '' !== $label
				/* translators: 1: an option such as size or colour, 2: product name. */
				? sprintf( __( 'Which %1$s does the %2$s come in?', 'nili-ai-shopping-assistant' ), $label, $variable->get_name() )
				/* translators: %s: product name. */
				: sprintf( __( 'What options does the %s come in?', 'nili-ai-shopping-assistant' ), $variable->get_name() );
		}

		$budget = self::budget( $products );
		if ( '' !== $budget ) {
			/* translators: %s: a price, such as $50. */
			$out[] = sprintf( __( 'Do you have anything under %s?', 'nili-ai-shopping-assistant' ), $budget );
		}

		$out[] = __( 'How long does delivery take?', 'nili-ai-shopping-assistant' );
		$out[] = __( 'Can I return something if it does not fit?', 'nili-ai-shopping-assistant' );

		if ( ! $products ) {
			array_unshift( $out, __( 'What do you sell?', 'nili-ai-shopping-assistant' ) );
			$out[] = __( 'How can I get in touch with you?', 'nili-ai-shopping-assistant' );
		}

		return array_slice( array_values( array_unique( $out ) ), 0, self::LIMIT );
	}

	private static function products() {
		if ( ! function_exists( 'wc_get_products' ) ) {
			return array();
		}

		$found = wc_get_products(
			array(
				'status'  => 'publish',
				'limit'   => 30,
				'orderby' => 'popularity',
				'order'   => 'DESC',
			)
		);

		return is_array( $found ) ? array_values( array_filter( $found, array( __CLASS__, 'named' ) ) ) : array();
	}

	public static function named( $product ) {
		return is_object( $product ) && method_exists( $product, 'get_name' ) && '' !== trim( (string) $product->get_name() );
	}

	public static function in_stock( $product ) {
		return method_exists( $product, 'is_in_stock' ) && $product->is_in_stock();
	}

	public static function has_options( $product ) {
		return method_exists( $product, 'is_type' ) && $product->is_type( 'variable' ) && '' !== self::option_label( $product );
	}

	private static function first( array $products, $test ) {
		foreach ( $products as $product ) {
			if ( call_user_func( $test, $product ) ) {
				return $product;
			}
		}

		return null;
	}

	private static function option_label( $product ) {
		if ( ! method_exists( $product, 'get_variation_attributes' ) ) {
			return '';
		}

		foreach ( array_keys( (array) $product->get_variation_attributes() ) as $name ) {
			$label = function_exists( 'wc_attribute_label' ) ? wc_attribute_label( $name, $product ) : $name;
			$label = strtolower( trim( wp_strip_all_tags( (string) $label ) ) );

			if ( '' !== $label ) {
				return $label;
			}
		}

		return '';
	}

	private static function budget( array $products ) {
		$prices = array();

		foreach ( $products as $product ) {
			$price = method_exists( $product, 'get_price' ) ? (float) $product->get_price() : 0;
			if ( $price > 0 ) {
				$prices[] = $price;
			}
		}

		if ( count( $prices ) < 3 ) {
			return '';
		}

		sort( $prices );
		$median = $prices[ (int) floor( count( $prices ) / 2 ) ];
		$round  = self::nice( $median );

		if ( $round <= 0 ) {
			return '';
		}

		$symbol = function_exists( 'get_woocommerce_currency_symbol' ) ? html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ) : '';

		return $symbol . number_format_i18n( $round );
	}

	public static function nice( $price ) {
		$price = (float) $price;

		if ( $price <= 0 ) {
			return 0;
		}

		$scale = pow( 10, max( 0, (int) floor( log10( $price ) ) - 1 ) );
		$step  = $price < 100 ? 10 : 5 * $scale;
		$step  = max( 1, $step );

		return (int) ( ceil( $price / $step ) * $step );
	}
}
