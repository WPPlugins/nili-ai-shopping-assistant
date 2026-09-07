<?php
/**
 * Order lookup for signed-in customers.
 *
 * @package Nili
 */

namespace Nili\Actions;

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
				'args'           => array(
					'order_number' => array(
						'type'     => 'string',
						'required' => false,
					),
				),
				'handler'        => array( __CLASS__, 'look_up' ),
			)
		);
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
	private static function describe( $order ) {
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
		$tracking = $order->get_meta( '_tracking_number' );
		if ( $tracking ) {
			$data['tracking'] = sanitize_text_field( (string) $tracking );
		}

		return $data;
	}
}
