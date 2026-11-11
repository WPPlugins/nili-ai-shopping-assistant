<?php
/**
 * Order lookup for signed-in customers.
 *
 * @package Nili
 */

namespace Nili\Actions;

use Nili\Activity;
use Nili\Logger;
use Nili\Security\Rate_Limiter;
use Nili\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Lets a signed-in customer ask about their own orders.
 *
 * The whole risk here is one sentence: a shopper must never see somebody
 * else's order. Everything below exists to make that impossible rather than
 * unlikely, because the failure is a data breach and the attacker's tool is
 * plain English.
 *
 * The order is therefore never selected by anything the model or the browser
 * supplies. `wc_get_orders` is asked for orders belonging to the current
 * WordPress user, and an order number from the conversation is only ever used
 * to pick from that already-restricted set. A shopper who asks about order
 * 1042 when 1042 is not theirs is told it cannot be found, which is also the
 * correct answer for an order that does not exist, so the reply leaks nothing
 * about which of the two it was.
 */
class Order_Actions {

	/**
	 * Orders considered when no number is given.
	 */
	const RECENT_LIMIT = 5;

	const VISITOR_TRIES = 5;

	const VISITOR_WINDOW = 900;

	const NUMBER_TRIES = 5;

	const NUMBER_WINDOW = 3600;

	const LOCK_SECONDS = 900;

	const EMAIL_TRIES = 5;

	const EMAIL_WINDOW = 3600;

	const HIDDEN_STATUSES = array( 'trash', 'checkout-draft', 'auto-draft', 'draft' );

	/**
	 * Register with the action registry.
	 *
	 * @return void
	 */
	public static function register() {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return;
		}

		Action_Registry::register(
			'look_up_order',
			array(
				'description'    => 'Look up the signed-in customer\'s own orders: status, date, total, items and tracking. Use when they ask about an order, a delivery, or "where is my...", optionally with an order number they mention.',
				'requires_login' => true,
				'mutates'        => false,
				'ability'        => 'ability_orders_customers',
				'args'           => array(
					'order_number' => array(
						'type'     => 'string',
						'required' => false,
					),
				),
				'handler'        => array( __CLASS__, 'look_up' ),
			)
		);

		Action_Registry::register(
			'look_up_guest_order',
			array(
				'description'    => 'Check one order when the shopper gives both its order number and the billing email used on that order. Ask for whichever is missing first and never guess either. Use for questions about an order, a delivery or tracking from a shopper who is not signed in, or about an order that is not on their account.',
				'requires_login' => false,
				'mutates'        => false,
				'ability'        => 'ability_orders_guests',
				'args'           => array(
					'order_number' => array(
						'type'     => 'string',
						'required' => true,
					),
					'email'        => array(
						'type'     => 'string',
						'required' => true,
					),
				),
				'handler'        => array( __CLASS__, 'look_up_guest' ),
			)
		);
	}

	public static function look_up_guest( array $args ) {
		$order = self::find_for_guest( $args['order_number'] ?? '', $args['email'] ?? '' );

		if ( ! $order ) {
			return self::not_found();
		}

		Activity::record( 'order_check' );

		return array(
			'found'  => true,
			'orders' => array( self::describe( $order ) ),
		);
	}

	public static function not_found() {
		return array(
			'found' => false,
			'reply' => __( 'I could not find an order with those details.', 'nili-ai-shopping-assistant' ),
		);
	}

	public static function find_for_guest( $number, $email ) {
		$number  = self::clean_number( $number );
		$email   = self::clean_email( $email );
		$visitor = Rate_Limiter::client_hash();
		$key     = strtolower( $number );

		if ( self::limited( $visitor, $key, $email ) ) {
			self::note_miss( 'limited' );

			return null;
		}

		$tries = array(
			array( 'guest_order_visitor', $visitor, self::VISITOR_WINDOW, self::VISITOR_TRIES ),
			array( 'guest_order_number', $key, self::NUMBER_WINDOW, self::NUMBER_TRIES ),
			array( 'guest_order_email', $email, self::EMAIL_WINDOW, self::EMAIL_TRIES ),
		);
		$over  = false;

		foreach ( $tries as $index => $try ) {
			if ( '' === (string) $try[1] ) {
				unset( $tries[ $index ] );
				continue;
			}

			$tries[ $index ][] = Rate_Limiter::hit( $try[0], $try[1], $try[2] );
			$over              = $over || $tries[ $index ][4] > $try[3];
		}

		if ( $over ) {
			foreach ( $tries as $try ) {
				if ( $try[4] >= $try[3] ) {
					Rate_Limiter::lock( $try[0], $try[1], self::LOCK_SECONDS );
				}
			}

			self::note_miss( 'limited' );

			return null;
		}

		$order    = '' !== $number && '' !== $email ? self::find_by_number( $number ) : null;
		$expected = $order ? self::clean_email( $order->get_billing_email() ) : '';
		$matches  = hash_equals( hash( 'sha256', '' !== $expected ? $expected : "\0" ), hash( 'sha256', $email ) );

		if ( $order && '' !== $expected && '' !== $email && $matches ) {
			foreach ( $tries as $try ) {
				Rate_Limiter::unhit( $try[0], $try[1] );
			}

			return $order;
		}

		foreach ( $tries as $try ) {
			if ( $try[4] >= $try[3] ) {
				Rate_Limiter::lock( $try[0], $try[1], self::LOCK_SECONDS );
			}
		}

		self::note_miss( $order ? 'details' : 'number' );

		return null;
	}

	private static function limited( $visitor, $key, $email = '' ) {
		if ( Rate_Limiter::locked( 'guest_order_visitor', $visitor ) || Rate_Limiter::hits( 'guest_order_visitor', $visitor ) >= self::VISITOR_TRIES ) {
			return true;
		}

		if ( '' !== $email && ( Rate_Limiter::locked( 'guest_order_email', $email ) || Rate_Limiter::hits( 'guest_order_email', $email ) >= self::EMAIL_TRIES ) ) {
			return true;
		}

		if ( '' === $key ) {
			return false;
		}

		return Rate_Limiter::locked( 'guest_order_number', $key ) || Rate_Limiter::hits( 'guest_order_number', $key ) >= self::NUMBER_TRIES;
	}

	private static function note_miss( $reason ) {
		Logger::debug( 'A guest order check did not match.', array( 'locked' => 'limited' === $reason ) );
	}

	public static function clean_number( $number ) {
		$number = trim( wp_strip_all_tags( (string) $number ) );
		$number = ltrim( $number, "# \t" );
		$number = (string) preg_replace( '/[^A-Za-z0-9\-_\/.]/', '', $number );

		return substr( $number, 0, 40 );
	}

	public static function clean_email( $email ) {
		return strtolower( (string) preg_replace( '/\s+/u', '', (string) $email ) );
	}

	public static function find_by_number( $number ) {
		$number = self::clean_number( $number );
		$wanted = strtolower( $number );

		if ( '' === $number ) {
			return null;
		}

		if ( ctype_digit( $number ) ) {
			$order = wc_get_order( (int) $number );

			if ( self::visible( $order ) && strtolower( (string) $order->get_order_number() ) === $wanted ) {
				return $order;
			}
		}

		if ( ! function_exists( 'wc_get_orders' ) ) {
			return null;
		}

		$posts = class_exists( '\\Automattic\\WooCommerce\\Utilities\\OrderUtil' ) && ! \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();

		if ( ! $posts ) {
			$found = wc_get_orders(
				array(
					'limit'      => 2,
					'type'       => 'shop_order',
					'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
						array(
							'key'   => '_order_number',
							'value' => $number,
						),
					),
				)
			);
		} else {
			$ids   = get_posts(
				array(
					'post_type'      => 'shop_order',
					'post_status'    => 'any',
					'posts_per_page' => 2,
					'fields'         => 'ids',
					'no_found_rows'  => true,
					'meta_key'       => '_order_number', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value'     => $number, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				)
			);
			$found = array_filter( array_map( 'wc_get_order', (array) $ids ) );
		}

		$matches = array();

		foreach ( is_array( $found ) ? $found : array() as $candidate ) {
			if ( self::visible( $candidate ) && strtolower( (string) $candidate->get_order_number() ) === $wanted ) {
				$matches[] = $candidate;
			}
		}

		return 1 === count( $matches ) ? $matches[0] : null;
	}

	public static function visible( $order ) {
		if ( ! $order instanceof \WC_Order ) {
			return false;
		}

		if ( method_exists( $order, 'get_type' ) && 'shop_order' !== $order->get_type() ) {
			return false;
		}

		return ! in_array( (string) $order->get_status(), self::HIDDEN_STATUSES, true );
	}

	public static function prompt_rules() {
		$customers = (bool) Settings::get( 'ability_orders_customers' );
		$guests    = (bool) Settings::get( 'ability_orders_guests' );
		$returns   = (bool) Settings::get( 'ability_returns' );

		if ( ! $customers && ! $guests && ! $returns ) {
			return '';
		}

		$lines = array(
			'ORDERS:',
			'- Only describe an order the shop returned to you, and only with the details it returned. Never repeat an email address, street address, phone number or payment detail, even one the customer gives you.',
		);

		if ( $guests || $returns ) {
			$lines[] = '- For a shopper who is not signed in, an order needs both its order number and the billing email used on it. Ask for whichever is missing. When a result says found is false, say only: "I could not find an order with those details." Never suggest which detail was wrong, and never confirm or deny that an order number exists.';
		}

		if ( ( $customers || $guests ) && Settings::get( 'ability_purchase_help' ) ) {
			$lines[] = '- days_since_order and days_since_completed say how many days ago an order was placed and completed. Answer questions about returns, exchanges and warranty only from the store\'s own policy pages in STORE KNOWLEDGE, using those numbers. If the policy pages do not cover the question, say plainly that the store\'s policy does not say, and suggest asking the store. Never promise a refund, a replacement or an exception, and never say a return will be accepted.';
		}

		if ( $returns ) {
			$lines[] = '- A return or exchange request is passed to the store owner, who decides. Before asking for one, make sure you know the order number, which items, why, and whether they want a refund, an exchange or store credit. When the result says sent is true, tell the customer the request was passed to the store and they will hear back by email. Never say it is approved.';
		}

		return implode( "\n", $lines );
	}

	/**
	 * Fetch the caller's orders.
	 *
	 * @param array $args Validated arguments.
	 * @return array
	 */
	public static function look_up( array $args ) {
		/*
		 * Identity comes from the session and nowhere else. Not from the chat
		 * session id, which the browser sets; not from an email or id in the
		 * model's arguments, which is text a hostile product description could
		 * have put there.
		 */
		$user_id = get_current_user_id();

		if ( ! $user_id ) {
			return array( 'orders' => array() );
		}

		$orders = wc_get_orders(
			array(
				'customer_id' => $user_id,
				'limit'       => self::RECENT_LIMIT,
				'orderby'     => 'date',
				'order'       => 'DESC',
			)
		);

		if ( ! $orders ) {
			return array( 'orders' => array() );
		}

		$wanted = isset( $args['order_number'] ) ? preg_replace( '/[^0-9]/', '', (string) $args['order_number'] ) : '';

		$out = array();
		foreach ( $orders as $order ) {
			// Filtering happens after the ownership query, never instead of it.
			if ( '' !== $wanted && (string) $order->get_order_number() !== $wanted ) {
				continue;
			}

			$out[] = self::describe( $order );
		}

		return array( 'orders' => $out );
	}

	/**
	 * Reduce an order to what a shopper asked about.
	 *
	 * Deliberately narrow. The order object carries the billing address, phone
	 * number, payment method and customer note, none of which answers "where is
	 * my parcel", and all of which would then be sitting in a conversation
	 * transcript and in the prompt sent to the model.
	 *
	 * @param \WC_Order $order Order.
	 * @return array
	 */
	public static function describe( $order ) {
		$items = array();

		foreach ( $order->get_items() as $item ) {
			$items[] = sprintf( '%s x%d', $item->get_name(), (int) $item->get_quantity() );
		}

		$data = array(
			'number' => $order->get_order_number(),
			'status' => wc_get_order_status_name( $order->get_status() ),
			'date'   => $order->get_date_created() ? $order->get_date_created()->date_i18n( get_option( 'date_format' ) ) : '',
			'total'  => html_entity_decode( wp_strip_all_tags( $order->get_formatted_order_total() ) ),
			'items'  => $items,
		);

		// Only include tracking where a plugin has actually recorded it.
		$tracking = self::tracking( $order );
		if ( '' !== $tracking ) {
			$data['tracking'] = $tracking;
		}

		if ( Settings::get( 'ability_purchase_help' ) ) {
			$placed = self::days_since( $order->get_date_created() );

			if ( null !== $placed ) {
				$data['days_since_order'] = $placed;
			}

			$completed = self::days_since( method_exists( $order, 'get_date_completed' ) ? $order->get_date_completed() : null );

			if ( null !== $completed ) {
				$data['days_since_completed'] = $completed;
			}
		}

		return $data;
	}

	private static function tracking( $order ) {
		$tracking = $order->get_meta( '_tracking_number' );

		if ( ! $tracking ) {
			$shipments = $order->get_meta( '_wc_shipment_tracking_items' );

			foreach ( is_array( $shipments ) ? $shipments : array() as $shipment ) {
				if ( is_array( $shipment ) && ! empty( $shipment['tracking_number'] ) ) {
					$tracking = $shipment['tracking_number'];
					break;
				}
			}
		}

		return is_scalar( $tracking ) && '' !== (string) $tracking ? sanitize_text_field( (string) $tracking ) : '';
	}

	private static function days_since( $date ) {
		if ( ! is_object( $date ) || ! method_exists( $date, 'getTimestamp' ) ) {
			return null;
		}

		return max( 0, (int) floor( ( time() - (int) $date->getTimestamp() ) / DAY_IN_SECONDS ) );
	}
}
