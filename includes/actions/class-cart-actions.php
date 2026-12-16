<?php
/**
 * Adding a product to the cart from the conversation.
 *
 * @package Nili
 */

namespace Nili\Actions;

use Nili\Activity;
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

	private static $last_added = null;

	private static $added_now = array();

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
				'description'    => 'Add a product to the shopper\'s basket. Use only when they clearly ask to add, buy or order a specific product you can see in STORE KNOWLEDGE whose AVAILABILITY says it can be bought. Pass that product\'s LINK exactly as shown, as product. When the product comes in options such as size or colour, pass the ones the shopper chose as one piece of text, for example "options":"Size: M, Colour: Blue". If an option is missing you will be told which one to ask about.',
				'requires_login' => false,
				'mutates'        => true,
				'when'           => array( __CLASS__, 'sells_online' ),
				'ability'        => 'ability_basket',
				'args'           => array(
					'product'    => array(
						'type'     => 'string',
						'required' => false,
					),
					'product_id' => array(
						'type'     => 'int',
						'required' => false,
					),
					'quantity'   => array(
						'type'     => 'int',
						'required' => false,
					),
					'options'    => array(
						'type'     => 'string',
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
	public static function id_from_link( $link ) {
		$link = esc_url_raw( trim( $link ) );

		if ( '' === $link ) {
			return 0;
		}

		$host = wp_parse_url( home_url(), PHP_URL_HOST );

		if ( strtolower( (string) wp_parse_url( $link, PHP_URL_HOST ) ) !== strtolower( (string) $host ) ) {
			return 0;
		}

		$id = (int) url_to_postid( $link );

		return $id && 'product' === get_post_type( $id ) ? $id : 0;
	}

	public static function prepare_session() {
		if ( ! function_exists( 'WC' ) || ! function_exists( 'wc_load_cart' ) || ! self::sells_online() ) {
			return;
		}

		if ( is_null( WC()->cart ) ) {
			wc_load_cart();
		}

		if ( WC()->cart ) {
			WC()->cart->get_cart();
		}

		if ( WC()->session && method_exists( WC()->session, 'set_customer_session_cookie' ) && ! headers_sent() ) {
			WC()->session->set_customer_session_cookie( true );
		}
	}

	public static function sells_online() {
		$cached = get_transient( 'nili_sells_online' );

		if ( false !== $cached ) {
			return 'yes' === $cached;
		}

		$found = get_posts(
			array(
				'post_type'      => 'product',
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'     => '_price',
						'value'   => '',
						'compare' => '!=',
					),
				),
			)
		);

		set_transient( 'nili_sells_online', $found ? 'yes' : 'no', 12 * HOUR_IN_SECONDS );

		return (bool) $found;
	}

	public static function add( array $args ) {
		$product_id = (int) ( $args['product_id'] ?? 0 );

		if ( ! $product_id && ! empty( $args['product'] ) ) {
			$product_id = self::id_from_link( (string) $args['product'] );
		}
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

		if ( self::restricted( $product ) || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
			return array(
				'added'   => false,
				'reason'  => 'unavailable',
				'product' => $product->get_name(),
			);
		}

		$variation_id = 0;
		$variation    = array();
		$chosen       = array();
		$priced       = $product;

		if ( $product->is_type( 'variation' ) ) {
			$parent = wc_get_product( $product->get_parent_id() );

			if ( ! $parent || self::restricted( $parent ) ) {
				return array(
					'added'   => false,
					'reason'  => 'unavailable',
					'product' => $product->get_name(),
				);
			}

			$variation_id = (int) $product->get_id();
			$variation    = (array) $product->get_variation_attributes();
			$product_id   = (int) $parent->get_id();
		} elseif ( $product->is_type( 'variable' ) ) {
			$pick = self::pick( self::option_table( $product ), self::parse_options( (string) ( $args['options'] ?? '' ) ) );

			if ( 'ok' !== $pick['status'] ) {
				return self::option_reply( $product, $pick );
			}

			$variation_id = (int) $pick['variation_id'];
			$variation    = $pick['variation'];
			$chosen       = $pick['chosen'];
			$priced       = wc_get_product( $variation_id );

			if ( ! $priced ) {
				return array(
					'added'   => false,
					'reason'  => 'unavailable',
					'product' => $product->get_name(),
				);
			}
		}

		if ( is_null( WC()->cart ) ) {
			// The cart is not initialised on every request type.
			Logger::error( 'Add to cart was requested where WooCommerce has no cart session.' );

			return array(
				'added'  => false,
				'reason' => 'no_cart',
			);
		}

		$item = $product_id . ':' . $variation_id;

		if ( isset( self::$added_now[ $item ] ) ) {
			return array(
				'added'     => false,
				'reason'    => 'already_added',
				'in_basket' => true,
				'product'   => $product->get_name(),
				'options'   => $chosen,
				'note'      => 'This exact item was added to the basket a moment ago, while answering this same message, and is in the basket once. It was not added a second time. Tell the customer it has been added.',
			);
		}

		WC()->cart->get_cart();

		if ( ! apply_filters( 'woocommerce_add_to_cart_validation', true, $product_id, $quantity, $variation_id, $variation ) ) {
			return array(
				'added'   => false,
				'reason'  => 'refused',
				'product' => $product->get_name(),
			);
		}

		$key = WC()->cart->add_to_cart( $product_id, $quantity, $variation_id, $variation );

		if ( ! $key ) {
			return array(
				'added'   => false,
				'reason'  => 'refused',
				'product' => $product->get_name(),
			);
		}

		$links = self::links();

		self::$added_now[ $item ] = true;

		self::$last_added = array(
			'count' => (int) WC()->cart->get_cart_contents_count(),
			'links' => $links,
		);

		Activity::record( 'basket_add', implode( ', ', array_merge( array( $product->get_name() ), $chosen ) ) );

		return array(
			'added'        => true,
			'product'      => $product->get_name(),
			'options'      => $chosen,
			'quantity'     => $quantity,
			'price'        => self::money( $priced->get_price() ),
			'cart_url'     => $links['cart_url'],
			'checkout_url' => $links['checkout_url'],
			'cart_count'   => self::$last_added['count'],
		);
	}

	public static function restricted( $product ) {
		if ( ! is_object( $product ) || ! method_exists( $product, 'get_id' ) ) {
			return true;
		}

		$base = $product;

		if ( method_exists( $product, 'get_parent_id' ) && $product->get_parent_id() && function_exists( 'wc_get_product' ) ) {
			$parent = wc_get_product( $product->get_parent_id() );
			$base   = $parent ? $parent : $product;
		}

		$password = method_exists( $base, 'get_post_password' ) ? (string) $base->get_post_password() : '';
		$status   = method_exists( $base, 'get_status' ) ? (string) $base->get_status() : 'publish';

		return '' !== $password || 'publish' !== $status;
	}

	public static function links() {
		return array(
			'cart_url'     => self::own_url( function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : '' ),
			'checkout_url' => self::own_url( function_exists( 'wc_get_checkout_url' ) ? wc_get_checkout_url() : '' ),
		);
	}

	public static function own_url( $url ) {
		$url = esc_url_raw( (string) $url );

		if ( '' === $url ) {
			return '';
		}

		$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );

		return '' !== $host && strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) === $host ? $url : '';
	}

	public static function basket_payload() {
		if ( ! self::$last_added ) {
			return null;
		}

		$buttons = array();

		if ( '' !== self::$last_added['links']['checkout_url'] ) {
			$buttons[] = array(
				'label' => __( 'Go to checkout', 'nili-ai-shopping-assistant' ),
				'url'   => self::$last_added['links']['checkout_url'],
			);
		}

		if ( '' !== self::$last_added['links']['cart_url'] ) {
			$buttons[] = array(
				'label' => __( 'View basket', 'nili-ai-shopping-assistant' ),
				'url'   => self::$last_added['links']['cart_url'],
			);
		}

		return array(
			'added'   => true,
			'count'   => self::$last_added['count'],
			'buttons' => $buttons,
		);
	}

	public static function forget_last_added() {
		self::$last_added = null;
		self::$added_now  = array();
	}

	public static function money( $amount ) {
		if ( '' === $amount || null === $amount ) {
			return '';
		}

		return html_entity_decode( wp_strip_all_tags( wc_price( (float) $amount ) ), ENT_QUOTES, 'UTF-8' );
	}

	public static function shopper_options( $product ) {
		if ( ! is_object( $product ) || ! method_exists( $product, 'is_type' ) || ! $product->is_type( 'variable' ) ) {
			return array();
		}

		$table   = self::option_table( $product );
		$options = array();

		foreach ( $table['attributes'] as $key => $attribute ) {
			$choices = self::choices( $table, $key, array() );

			if ( $choices ) {
				$options[] = array(
					'option'  => $attribute['label'],
					'choices' => $choices,
				);
			}
		}

		return $options;
	}

	public static function option_table( $product ) {
		$attributes = array();

		foreach ( (array) $product->get_variation_attributes() as $name => $values ) {
			$name     = (string) $name;
			$taxonomy = function_exists( 'taxonomy_exists' ) && taxonomy_exists( $name ) ? $name : '';
			$choices  = array();

			foreach ( (array) $values as $value ) {
				$value = (string) $value;
				$shown = $value;

				if ( $taxonomy && function_exists( 'get_term_by' ) ) {
					$term = get_term_by( 'slug', $value, $taxonomy );

					if ( $term && ! is_wp_error( $term ) ) {
						$shown = (string) $term->name;
					}
				}

				$choices[ $value ] = $shown;
			}

			$attributes[ 'attribute_' . sanitize_title( $name ) ] = array(
				'name'   => $name,
				'label'  => function_exists( 'wc_attribute_label' ) ? (string) wc_attribute_label( $name, $product ) : $name,
				'values' => $choices,
			);
		}

		$variations = array();

		foreach ( (array) $product->get_children() as $child_id ) {
			$variation = wc_get_product( (int) $child_id );

			if ( ! $variation || ! $variation->exists() ) {
				continue;
			}

			$variations[] = array(
				'id'          => (int) $child_id,
				'attributes'  => (array) $variation->get_variation_attributes(),
				'in_stock'    => (bool) $variation->is_in_stock(),
				'purchasable' => (bool) $variation->is_purchasable(),
			);
		}

		return array(
			'attributes' => $attributes,
			'variations' => $variations,
		);
	}

	public static function parse_options( $raw ) {
		$raw = trim( (string) $raw );

		if ( '' === $raw ) {
			return array();
		}

		if ( '{' === $raw[0] ) {
			$decoded = json_decode( $raw, true );

			if ( is_array( $decoded ) ) {
				$chosen = array();

				foreach ( $decoded as $name => $value ) {
					if ( is_scalar( $value ) && '' !== trim( (string) $value ) ) {
						$chosen[] = array( is_int( $name ) ? '' : trim( (string) $name ), trim( (string) $value ) );
					}
				}

				return $chosen;
			}
		}

		$chosen = array();

		foreach ( preg_split( '/[,;|\n]+|\s+in\s+/i', $raw ) as $piece ) {
			$piece = trim( $piece );

			if ( '' === $piece ) {
				continue;
			}

			$parts = preg_split( '/\s*[:=]\s*/', $piece, 2 );

			if ( 2 === count( $parts ) && '' !== trim( $parts[1] ) ) {
				$chosen[] = array( trim( $parts[0] ), trim( $parts[1] ) );
			} else {
				$chosen[] = array( '', $piece );
			}
		}

		return $chosen;
	}

	public static function pick( array $table, array $chosen ) {
		$attributes = $table['attributes'];
		$wanted     = array();
		$loose      = array();

		foreach ( $chosen as $pair ) {
			$name  = self::name_key( (string) ( $pair[0] ?? '' ) );
			$given = (string) ( $pair[1] ?? '' );
			$key   = '' === $name ? '' : self::attribute_for( $attributes, $name );

			if ( '' === $key ) {
				$loose[] = $given;
				continue;
			}

			$value = self::value_for( $attributes[ $key ]['values'], $given );

			if ( null === $value ) {
				return array(
					'status'  => 'wrong_value',
					'option'  => $attributes[ $key ]['label'],
					'asked'   => $given,
					'choices' => self::choices( $table, $key, $wanted ),
				);
			}

			$wanted[ $key ] = $value;
		}

		foreach ( $loose as $given ) {
			$given = preg_replace( '/^(in|the|a|an|size|in size)\s+/i', '', trim( $given ) );
			$named = self::named_in_text( $attributes, $given );

			if ( $named ) {
				$value = self::value_for( $attributes[ $named[0] ]['values'], $named[1] );

				if ( null === $value ) {
					return array(
						'status'  => 'wrong_value',
						'option'  => $attributes[ $named[0] ]['label'],
						'asked'   => $given,
						'choices' => self::choices( $table, $named[0], $wanted ),
					);
				}

				$wanted[ $named[0] ] = $value;
				continue;
			}

			$found = array();

			foreach ( $attributes as $key => $attribute ) {
				if ( ! isset( $wanted[ $key ] ) && null !== self::value_for( $attribute['values'], $given ) ) {
					$found[] = $key;
				}
			}

			if ( 1 !== count( $found ) ) {
				$all = array();

				foreach ( $attributes as $key => $attribute ) {
					if ( ! isset( $wanted[ $key ] ) ) {
						$all[] = $attribute['label'] . ': ' . implode( ', ', self::choices( $table, $key, $wanted ) );
					}
				}

				return array(
					'status'  => 'wrong_value',
					'option'  => '',
					'asked'   => $given,
					'choices' => $all,
				);
			}

			$wanted[ $found[0] ] = self::value_for( $attributes[ $found[0] ]['values'], $given );
		}

		foreach ( $attributes as $key => $attribute ) {
			if ( isset( $wanted[ $key ] ) ) {
				continue;
			}

			if ( 1 === count( $attribute['values'] ) ) {
				$wanted[ $key ] = (string) array_key_first( $attribute['values'] );
				continue;
			}

			return array(
				'status'  => 'missing',
				'option'  => $attribute['label'],
				'choices' => self::choices( $table, $key, $wanted ),
			);
		}

		$exists = false;

		foreach ( $table['variations'] as $variation ) {
			if ( ! self::fits( $variation, $wanted ) ) {
				continue;
			}

			$exists = true;

			if ( ! $variation['in_stock'] || ! $variation['purchasable'] ) {
				continue;
			}

			$chosen_names = array();
			$cart_values  = array();

			foreach ( $attributes as $key => $attribute ) {
				$chosen_names[]      = (string) ( $attribute['values'][ $wanted[ $key ] ] ?? $wanted[ $key ] );
				$cart_values[ $key ] = $wanted[ $key ];
			}

			return array(
				'status'       => 'ok',
				'variation_id' => (int) $variation['id'],
				'variation'    => $cart_values,
				'chosen'       => $chosen_names,
			);
		}

		$names = array();

		foreach ( $attributes as $key => $attribute ) {
			$names[] = (string) ( $attribute['values'][ $wanted[ $key ] ] ?? $wanted[ $key ] );
		}

		return array(
			'status' => $exists ? 'out_of_stock' : 'no_such_choice',
			'chosen' => $names,
		);
	}

	private static function option_reply( $product, array $pick ) {
		$reply = array(
			'added'   => false,
			'product' => $product->get_name(),
			'url'     => get_permalink( $product->get_id() ),
		);

		switch ( $pick['status'] ) {
			case 'missing':
				$reply['reason']    = 'needs_option';
				$reply['ask_about'] = $pick['option'];
				$reply['choices']   = $pick['choices'];
				$reply['note']      = 'Nothing was added. Ask the customer one short question: which ' . $pick['option'] . ' they want, naming the choices listed. Then add it once they answer.';
				break;

			case 'wrong_value':
				Activity::record( 'not_offered', $product->get_name() . ': ' . (string) $pick['option'] . ': ' . ( '' !== Activity::asked_value( $pick['asked'] ) ? Activity::asked_value( $pick['asked'] ) : '?' ) );
				$reply['reason']  = 'option_not_offered';
				$reply['asked']   = $pick['asked'];
				$reply['option']  = $pick['option'];
				$reply['choices'] = $pick['choices'];
				$reply['note']    = 'Nothing was added. The product does not come in what the customer asked for. Say so, and name the choices listed if there are any.';
				break;

			default:
				Activity::record( 'sold_out', $product->get_name() . ': ' . implode( ', ', array_map( 'strval', (array) $pick['chosen'] ) ) );
				$reply['reason'] = 'choice_out_of_stock';
				$reply['chosen'] = $pick['chosen'];
				$reply['note']   = 'Nothing was added. That combination of options cannot be bought right now. Say so plainly and offer the choices that are in stock.';
				$reply['in_stock_options'] = self::shopper_options( $product );
				break;
		}

		return $reply;
	}

	private static function choices( array $table, $key, array $wanted ) {
		unset( $wanted[ $key ] );

		$values = $table['attributes'][ $key ]['values'];
		$found  = array();

		foreach ( $table['variations'] as $variation ) {
			if ( ! $variation['in_stock'] || ! $variation['purchasable'] || ! self::fits( $variation, $wanted ) ) {
				continue;
			}

			$own = (string) ( $variation['attributes'][ $key ] ?? '' );

			if ( '' === $own ) {
				foreach ( array_keys( $values ) as $value ) {
					$found[ (string) $value ] = true;
				}
				continue;
			}

			foreach ( array_keys( $values ) as $value ) {
				if ( 0 === strcasecmp( (string) $value, $own ) ) {
					$found[ (string) $value ] = true;
				}
			}
		}

		$shown = array();

		foreach ( $values as $value => $name ) {
			if ( isset( $found[ (string) $value ] ) ) {
				$shown[] = (string) $name;
			}
		}

		return $shown;
	}

	private static function fits( array $variation, array $wanted ) {
		foreach ( $wanted as $key => $value ) {
			$own = (string) ( $variation['attributes'][ $key ] ?? '' );

			if ( '' !== $own && 0 !== strcasecmp( $own, (string) $value ) ) {
				return false;
			}
		}

		return true;
	}

	private static function attribute_for( array $attributes, $name ) {
		foreach ( $attributes as $key => $attribute ) {
			if ( $name === self::name_key( $attribute['label'] ) || $name === self::name_key( $attribute['name'] ) || $name === self::name_key( $key ) ) {
				return $key;
			}
		}

		return '';
	}

	private static function name_key( $name ) {
		$name = mb_strtolower( trim( (string) $name ) );
		$name = preg_replace( '/^(attribute_)?(pa_)?/', '', $name );
		$name = preg_replace( '/[^\p{L}\p{N}]+/u', '', $name );

		return 'color' === $name ? 'colour' : $name;
	}

	private static function value_key( $value ) {
		$value = mb_strtolower( trim( (string) $value ) );

		return preg_replace( '/[\s\-_]+/u', ' ', $value );
	}

	private static function value_for( array $values, $given ) {
		$given = self::value_key( $given );

		if ( '' === $given ) {
			return null;
		}

		$sizes      = array(
			'extra small' => 'xs',
			'x small'     => 'xs',
			'small'       => 's',
			'medium'      => 'm',
			'med'         => 'm',
			'large'       => 'l',
			'extra large' => 'xl',
			'x large'     => 'xl',
			'xx large'    => 'xxl',
			'2xl'         => 'xxl',
		);
		$candidates = array( $given );

		if ( isset( $sizes[ $given ] ) ) {
			$candidates[] = $sizes[ $given ];
		}

		foreach ( array_keys( $sizes, $given, true ) as $long ) {
			$candidates[] = $long;
		}

		foreach ( $candidates as $candidate ) {
			foreach ( $values as $value => $name ) {
				if ( self::value_key( $name ) === $candidate || self::value_key( $value ) === $candidate ) {
					return (string) $value;
				}
			}
		}

		return null;
	}

	private static function named_in_text( array $attributes, $given ) {
		$words = preg_split( '/\s+/u', trim( (string) $given ) );

		if ( count( $words ) < 2 ) {
			return null;
		}

		for ( $cut = count( $words ) - 1; $cut >= 1; $cut-- ) {
			$head = implode( ' ', array_slice( $words, 0, $cut ) );
			$tail = implode( ' ', array_slice( $words, $cut ) );
			$key  = self::attribute_for( $attributes, self::name_key( $head ) );

			if ( '' !== $key ) {
				return array( $key, $tail );
			}

			$key = self::attribute_for( $attributes, self::name_key( $tail ) );

			if ( '' !== $key ) {
				return array( $key, $head );
			}
		}

		return null;
	}
}
