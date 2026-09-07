<?php
/**
 * Adding a product to the cart from the conversation.
 *
 * @package Nili
 */

namespace Nili\Actions;

use Nili\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * The assistant's first action that changes something.
 *
 * A cart is not a purchase. Nothing is charged, the shopper sees the cart
 * before checkout, and a wrong line is removed in one click. If a poisoned
 * product description talks the assistant into adding something, the worst
 * outcome is an unwanted row the shopper deletes.
 *
 * What still has to hold:
 *
 *   - Only real, purchasable, in-stock products. The model supplies an id from
 *     text it was shown; the id is checked against the catalogue, never trusted.
 *   - A sane quantity. "Add 10,000" is a denial of service against the store's
 *     own session.
 *   - No guest requirement. A shopper does not sign in to fill a basket.
 */
class Cart_Actions {

	/**
	 * Most units one request may add.
	 */
	const MAX_QUANTITY = 12;

	/**
	 * Register with the action registry.
	 *
	 * @return void
	 */
	public static function register() {
		if ( ! function_exists( 'WC' ) ) {
			return;
		}

		Action_Registry::register(
			'add_to_cart',
			array(
				'description'    => 'Add a product to the shopper\'s basket. Use only when they clearly ask to add, buy or order a specific product you can see in STORE KNOWLEDGE. Pass the numeric product id shown there.',
				'requires_login' => false,
				'mutates'        => true,
				'args'           => array(
					'product_id' => array(
						'type'     => 'int',
						'required' => true,
					),
					'quantity'   => array(
						'type'     => 'int',
						'required' => false,
					),
				),
				'handler'        => array( __CLASS__, 'add' ),
			)
		);
	}

	/**
	 * Put a product in the cart.
	 *
	 * @param array $args Validated arguments.
	 * @return array
	 */
	public static function add( array $args ) {
		$product_id = (int) ( $args['product_id'] ?? 0 );
		$quantity   = max( 1, min( self::MAX_QUANTITY, (int) ( $args['quantity'] ?? 1 ) ) );

		$product = $product_id ? wc_get_product( $product_id ) : null;

		/*
		 * The id came out of a model that was reading merchant-authored text.
		 * It is a suggestion about what to look up, not a fact about what
		 * exists, so every property is checked here rather than assumed.
		 */
		if ( ! $product || ! $product->exists() ) {
			return array(
				'added'  => false,
				'reason' => 'no_such_product',
			);
		}

		if ( ! $product->is_purchasable() || ! $product->is_in_stock() ) {
			return array(
				'added'   => false,
				'reason'  => 'unavailable',
				'product' => $product->get_name(),
			);
		}

		// A variable product needs a chosen variation; adding the parent gives
		// the shopper a basket line they cannot check out.
		if ( $product->is_type( 'variable' ) ) {
			return array(
				'added'   => false,
				'reason'  => 'needs_options',
				'product' => $product->get_name(),
				'url'     => get_permalink( $product_id ),
			);
		}

		if ( is_null( WC()->cart ) ) {
			// The cart is not initialised on every request type.
			Logger::error( 'Add to cart was requested where WooCommerce has no cart session.' );

			return array(
				'added'  => false,
				'reason' => 'no_cart',
			);
		}

		$key = WC()->cart->add_to_cart( $product_id, $quantity );

		if ( ! $key ) {
			return array(
				'added'   => false,
				'reason'  => 'refused',
				'product' => $product->get_name(),
			);
		}

		return array(
			'added'      => true,
			'product'    => $product->get_name(),
			'quantity'   => $quantity,
			'price'      => html_entity_decode( wp_strip_all_tags( wc_price( (float) $product->get_price() ) ) ),
			'cart_url'   => wc_get_cart_url(),
			'cart_count' => (int) WC()->cart->get_cart_contents_count(),
		);
	}
}
