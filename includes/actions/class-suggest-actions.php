<?php

namespace Nili\Actions;

use Nili\Activity;
use Nili\Settings;

defined( 'ABSPATH' ) || exit;

class Suggest_Actions {

	const PRICE_WINDOW = 0.3;

	const POOL = 20;

	public static function register() {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return;
		}

		Action_Registry::register(
			'suggest_together',
			array(
				'description'    => 'Find one product the shop itself recommends with a product the customer has just shown interest in or added to the basket. Use it only after they have shown interest in or added a specific product, never in your first reply, never on questions about an order, delivery, a return or a complaint, and never again in a conversation where they said no to a suggestion. Pass that product\'s LINK exactly as shown, as product.',
				'requires_login' => false,
				'mutates'        => false,
				'ability'        => 'ability_suggest',
				'args'           => array(
					'product'    => array(
						'type'     => 'string',
						'required' => false,
					),
					'product_id' => array(
						'type'     => 'int',
						'required' => false,
					),
				),
				'handler'        => array( __CLASS__, 'suggest' ),
			)
		);
	}

	public static function suggest( array $args ) {
		$id = (int) ( $args['product_id'] ?? 0 );

		if ( ! $id && ! empty( $args['product'] ) ) {
			$id = Cart_Actions::id_from_link( (string) $args['product'] );
		}

		$product = $id ? wc_get_product( $id ) : null;

		if ( ! $product || ! $product->exists() || 'publish' !== $product->get_status() ) {
			return array(
				'found'  => false,
				'reason' => 'no_such_product',
				'note'   => 'Suggest nothing and do not mention this.',
			);
		}

		$found = self::choose( $product, (bool) Settings::get( 'ability_suggest_category' ) );

		if ( ! $found ) {
			return array(
				'found'  => false,
				'reason' => 'nothing_suitable',
				'note'   => 'The shop has nothing to suggest with this product. Suggest nothing and do not mention this.',
			);
		}

		$reply = self::describe( $product, $found['product'], $found['kind'] );

		Activity::record( 'suggestion', $found['product']->get_name() );

		return $reply;
	}

	public static function choose( $product, $with_category ) {
		$lists = array(
			'upsell'     => (array) $product->get_upsell_ids(),
			'cross_sell' => (array) $product->get_cross_sell_ids(),
		);

		foreach ( $lists as $kind => $ids ) {
			foreach ( $ids as $id ) {
				$candidate = wc_get_product( (int) $id );

				if ( self::suitable( $candidate, $product ) ) {
					return array(
						'kind'    => $kind,
						'product' => $candidate,
					);
				}
			}
		}

		if ( ! $with_category ) {
			return null;
		}

		$pick = self::closest( $product, self::category_candidates( $product ) );

		return $pick
			? array(
				'kind'    => 'same_category',
				'product' => $pick,
			)
			: null;
	}

	public static function suitable( $candidate, $product ) {
		if ( ! is_object( $candidate ) || ! $candidate->exists() ) {
			return false;
		}

		if ( (int) $candidate->get_id() === (int) $product->get_id() || (int) $candidate->get_parent_id() === (int) $product->get_id() ) {
			return false;
		}

		if ( $candidate->is_type( 'variation' ) || 'publish' !== $candidate->get_status() ) {
			return false;
		}

		return $candidate->is_in_stock() && $candidate->is_purchasable() && $candidate->is_visible();
	}

	public static function closest( $product, array $candidates ) {
		$price = (float) $product->get_price();

		if ( $price <= 0 ) {
			return null;
		}

		$low  = $price * ( 1 - self::PRICE_WINDOW );
		$high = $price * ( 1 + self::PRICE_WINDOW );
		$best = null;
		$gap  = null;

		foreach ( $candidates as $candidate ) {
			if ( ! self::suitable( $candidate, $product ) ) {
				continue;
			}

			$own = $candidate->get_price();

			if ( '' === $own || null === $own ) {
				continue;
			}

			$own = (float) $own;

			if ( $own < $low || $own > $high ) {
				continue;
			}

			if ( null === $gap || abs( $own - $price ) < $gap ) {
				$best = $candidate;
				$gap  = abs( $own - $price );
			}
		}

		return $best;
	}

	private static function category_candidates( $product ) {
		if ( ! function_exists( 'wc_get_products' ) ) {
			return array();
		}

		$slugs = array();
		$terms = get_the_terms( $product->get_id(), 'product_cat' );

		if ( is_array( $terms ) ) {
			foreach ( $terms as $term ) {
				$slugs[] = $term->slug;
			}
		}

		if ( ! $slugs ) {
			return array();
		}

		return (array) wc_get_products(
			array(
				'status'       => 'publish',
				'limit'        => self::POOL,
				'category'     => $slugs,
				'stock_status' => 'instock',
				'visibility'   => 'catalog',
				'exclude'      => array( (int) $product->get_id() ),
				'return'       => 'objects',
			)
		);
	}

	private static function describe( $product, $pick, $kind ) {
		if ( 'upsell' === $kind && (float) $pick->get_price() < (float) $product->get_price() ) {
			$kind = 'cross_sell';
		}

		$reply = array(
			'found'   => true,
			'kind'    => $kind,
			'for'     => $product->get_name(),
			'product' => $pick->get_name(),
			'url'     => get_permalink( $pick->get_id() ),
			'price'   => Cart_Actions::money( $pick->get_price() ),
		);

		if ( 'cross_sell' !== $kind ) {
			$reply['price_difference']  = self::difference( $product->get_price(), $pick->get_price() );
			$reply['what_is_different'] = self::differences( $product, $pick );
			$reply['summary']           = self::summary( $pick );
		}

		$options = Cart_Actions::shopper_options( $pick );

		if ( $options ) {
			$reply['options'] = $options;
		}

		$notes = array(
			'upsell'        => 'The shop offers this as a step up from the product the customer chose. If it suits what they asked for, offer it once, as an option, with what is different and the price difference, for example "the Pro version adds a hood, $30.00 more". Never present it as a correction of their choice. Use only the differences given here.',
			'cross_sell'    => 'The shop lists this as going well with the product the customer chose. If it suits them, mention it once, briefly, as something that goes with it.',
			'same_category' => 'A similar product from the same category at a similar price. If it suits what they asked for, mention it once as another option to consider, with what is different.',
		);

		$reply['note'] = $notes[ $kind ];

		return $reply;
	}

	private static function difference( $from, $to ) {
		if ( '' === $from || null === $from || '' === $to || null === $to ) {
			return '';
		}

		$gap = round( (float) $to - (float) $from, 2 );

		if ( 0.0 === $gap ) {
			return 'the same price';
		}

		return Cart_Actions::money( abs( $gap ) ) . ( $gap > 0 ? ' more' : ' less' );
	}

	private static function differences( $product, $pick ) {
		$lines = array();

		foreach ( (array) $pick->get_attributes() as $name => $attribute ) {
			if ( is_object( $attribute ) && method_exists( $attribute, 'get_visible' ) && ! $attribute->get_visible() ) {
				continue;
			}

			$mine   = trim( (string) $pick->get_attribute( $name ) );
			$theirs = trim( (string) $product->get_attribute( $name ) );

			if ( '' === $mine || 0 === strcasecmp( $mine, $theirs ) ) {
				continue;
			}

			$label   = function_exists( 'wc_attribute_label' ) ? (string) wc_attribute_label( (string) $name, $pick ) : (string) $name;
			$lines[] = $label . ': ' . $mine;
		}

		return $lines;
	}

	private static function summary( $pick ) {
		$text = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) $pick->get_short_description() ) ) );

		return mb_strlen( $text ) > 240 ? rtrim( mb_substr( $text, 0, 239 ) ) . "\u{2026}" : $text;
	}
}
