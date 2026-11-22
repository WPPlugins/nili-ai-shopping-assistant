<?php

namespace Nili\Actions;

use Nili\Activity;
use Nili\Handoff;
use Nili\Logger;
use Nili\Security\Rate_Limiter;

defined( 'ABSPATH' ) || exit;

class Return_Actions {

	const DAILY_LIMIT = 3;

	const TEXT_LENGTH = 1000;

	public static function register() {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return;
		}

		Action_Registry::register(
			'request_return',
			array(
				'description'    => 'Pass a return or exchange request for one order to the shop owner, who decides. Use only when the shopper clearly asks to return or exchange something and has told you the order number, which items, why, and whether they want a refund, an exchange or store credit. A shopper who is not signed in must also give the billing email used on the order. Pass outcome as refund, exchange or store_credit. Nothing about the order is changed.',
				'requires_login' => false,
				'mutates'        => false,
				'ability'        => 'ability_returns',
				'when'           => array( __CLASS__, 'can_send' ),
				'args'           => array(
					'order_number' => array(
						'type'     => 'string',
						'required' => true,
					),
					'email'        => array(
						'type'     => 'string',
						'required' => false,
					),
					'items'        => array(
						'type'     => 'string',
						'required' => true,
					),
					'reason'       => array(
						'type'     => 'string',
						'required' => true,
					),
					'outcome'      => array(
						'type'     => 'string',
						'required' => true,
					),
				),
				'handler'        => array( __CLASS__, 'request' ),
			)
		);

		Action_Registry::register(
			'request_order_change',
			array(
				'description'    => 'Pass a request to cancel an order, or to change something on it such as the delivery address, to the shop owner, who decides. Use it as soon as you know the order number and what the shopper wants. A signed-in customer needs no email for an order on their account; a shopper who is not signed in must also give the billing email used on the order. Nothing about the order is changed.',
				'requires_login' => false,
				'mutates'        => false,
				'ability'        => array( 'ability_returns', 'handoff_enabled' ),
				'when'           => array( __CLASS__, 'can_send' ),
				'args'           => array(
					'order_number' => array(
						'type'     => 'string',
						'required' => true,
					),
					'email'        => array(
						'type'     => 'string',
						'required' => false,
					),
					'change'       => array(
						'type'     => 'string',
						'required' => true,
					),
				),
				'handler'        => array( __CLASS__, 'request_change' ),
			)
		);
	}

	public static function can_send() {
		return '' !== Handoff::recipient();
	}

	public static function outcomes() {
		return array(
			'refund'       => __( 'A refund', 'nili-ai-shopping-assistant' ),
			'exchange'     => __( 'An exchange', 'nili-ai-shopping-assistant' ),
			'store_credit' => __( 'Store credit', 'nili-ai-shopping-assistant' ),
		);
	}

	public static function outcome( $text ) {
		$text = strtolower( trim( (string) $text ) );

		if ( false !== strpos( $text, 'exchange' ) ) {
			return 'exchange';
		}

		if ( false !== strpos( $text, 'credit' ) ) {
			return 'store_credit';
		}

		if ( false !== strpos( $text, 'refund' ) ) {
			return 'refund';
		}

		return '';
	}

	public static function request( array $args ) {
		$outcome = self::outcome( $args['outcome'] ?? '' );
		$items   = self::text( $args['items'] ?? '' );
		$reason  = self::text( $args['reason'] ?? '' );

		if ( '' === $outcome || '' === $items || '' === $reason ) {
			return array(
				'sent'     => false,
				'reason'   => 'needs_details',
				'outcomes' => array_keys( self::outcomes() ),
			);
		}

		$order = self::proven_order( $args );

		if ( ! $order ) {
			return Order_Actions::not_found();
		}

		if ( Rate_Limiter::hits( 'return_request', $order->get_id() ) >= self::DAILY_LIMIT ) {
			return array(
				'sent'   => false,
				'reason' => 'already_sent_today',
				'reply'  => __( 'The store already has requests for this order from today and will reply by email.', 'nili-ai-shopping-assistant' ),
			);
		}

		if ( ! self::send( $order, $items, $reason, $outcome ) ) {
			Logger::error( 'A return request email could not be sent.' );

			return array(
				'sent'   => false,
				'reason' => 'not_sent',
				'reply'  => __( 'That could not be sent to the store just now.', 'nili-ai-shopping-assistant' ) . ' ' . \Nili\Store_Contact::sentence(),
			);
		}

		Rate_Limiter::hit( 'return_request', $order->get_id(), DAY_IN_SECONDS );
		Activity::record( 'return_request' );

		return array(
			'sent'  => true,
			'reply' => __( 'The request was passed to the store. They will reply by email.', 'nili-ai-shopping-assistant' ),
		);
	}

	public static function request_change( array $args ) {
		$change = self::text( $args['change'] ?? '' );

		if ( '' === $change ) {
			return array(
				'sent'   => false,
				'reason' => 'needs_details',
			);
		}

		$order = self::proven_order( $args );

		if ( ! $order ) {
			return Order_Actions::not_found();
		}

		if ( Rate_Limiter::hits( 'order_change', $order->get_id() ) >= self::DAILY_LIMIT ) {
			return array(
				'sent'   => false,
				'reason' => 'already_sent_today',
				'reply'  => __( 'The store already has requests for this order from today and will reply by email.', 'nili-ai-shopping-assistant' ),
			);
		}

		if ( ! self::send_change( $order, $change ) ) {
			Logger::error( 'An order change request email could not be sent.' );

			return array(
				'sent'   => false,
				'reason' => 'not_sent',
				'reply'  => __( 'That could not be sent to the store just now.', 'nili-ai-shopping-assistant' ) . ' ' . \Nili\Store_Contact::sentence(),
			);
		}

		Rate_Limiter::hit( 'order_change', $order->get_id(), DAY_IN_SECONDS );
		Activity::record( 'order_change' );

		return array(
			'sent'  => true,
			'reply' => __( 'I have passed your request to the store. Nothing has been changed yet, and they will reply by email.', 'nili-ai-shopping-assistant' ),
		);
	}

	private static function send_change( $order, $change ) {
		$to = Handoff::recipient();

		if ( '' === $to ) {
			return false;
		}

		$reply_to = sanitize_email( (string) $order->get_billing_email() );
		$reply_to = is_email( $reply_to ) ? $reply_to : '';
		$number   = trim( (string) preg_replace( '/[\r\n]+/', ' ', sanitize_text_field( (string) $order->get_order_number() ) ) );
		$link     = method_exists( $order, 'get_edit_order_url' ) ? (string) $order->get_edit_order_url() : admin_url( 'post.php?post=' . (int) $order->get_id() . '&action=edit' );

		$lines = array(
			__( 'A shopper asked your shop assistant to cancel or change an order. Nothing on the order has been changed. You decide what happens next.', 'nili-ai-shopping-assistant' ),
			'',
			/* translators: %s: an order number. */
			sprintf( __( 'Order: %s', 'nili-ai-shopping-assistant' ), $number ),
			/* translators: %s: a link to the order in the shop's dashboard. */
			sprintf( __( 'Open the order: %s', 'nili-ai-shopping-assistant' ), esc_url_raw( $link ) ),
			'',
			__( 'What they asked for:', 'nili-ai-shopping-assistant' ),
			$change,
			'',
			'' !== $reply_to
				? __( 'Replying to this email goes to the email address on the order.', 'nili-ai-shopping-assistant' )
				: __( 'The order has no email address, so you will need to contact them another way.', 'nili-ai-shopping-assistant' ),
		);

		$headers = array( 'Content-Type: text/plain; charset=UTF-8' );

		if ( '' !== $reply_to ) {
			$headers[] = 'Reply-To: ' . $reply_to;
		}

		return (bool) wp_mail(
			$to,
			sprintf(
				/* translators: 1: an order number, 2: the shop name. */
				__( 'A request to cancel or change order %1$s, %2$s', 'nili-ai-shopping-assistant' ),
				$number,
				wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES )
			),
			implode( "\n", $lines ),
			$headers
		);
	}

	private static function proven_order( array $args ) {
		$number  = Order_Actions::clean_number( $args['order_number'] ?? '' );
		$user_id = (int) get_current_user_id();

		if ( '' === $number ) {
			return null;
		}

		if ( $user_id > 0 ) {
			$order = Order_Actions::find_by_number( $number );

			if ( $order && (int) $order->get_customer_id() === $user_id ) {
				return $order;
			}
		}

		if ( '' === Order_Actions::clean_email( $args['email'] ?? '' ) ) {
			return null;
		}

		return Order_Actions::find_for_guest( $number, $args['email'] );
	}

	private static function text( $value ) {
		return mb_substr( trim( wp_strip_all_tags( (string) $value ) ), 0, self::TEXT_LENGTH );
	}

	private static function send( $order, $items, $reason, $outcome ) {
		$to = Handoff::recipient();

		if ( '' === $to ) {
			return false;
		}

		$reply_to = sanitize_email( (string) $order->get_billing_email() );
		$reply_to = is_email( $reply_to ) ? $reply_to : '';
		$number   = trim( (string) preg_replace( '/[\r\n]+/', ' ', sanitize_text_field( (string) $order->get_order_number() ) ) );
		$link     = method_exists( $order, 'get_edit_order_url' ) ? (string) $order->get_edit_order_url() : admin_url( 'post.php?post=' . (int) $order->get_id() . '&action=edit' );
		$choices  = self::outcomes();

		$lines = array(
			__( 'A shopper asked your shop assistant to return or exchange something. Nothing on the order has been changed. You decide what happens next.', 'nili-ai-shopping-assistant' ),
			'',
			/* translators: %s: an order number. */
			sprintf( __( 'Order: %s', 'nili-ai-shopping-assistant' ), $number ),
			/* translators: %s: a link to the order in the shop's dashboard. */
			sprintf( __( 'Open the order: %s', 'nili-ai-shopping-assistant' ), esc_url_raw( $link ) ),
			'',
			__( 'Items:', 'nili-ai-shopping-assistant' ),
			$items,
			'',
			__( 'Why:', 'nili-ai-shopping-assistant' ),
			$reason,
			'',
			/* translators: %s: refund, exchange or store credit. */
			sprintf( __( 'They would like: %s', 'nili-ai-shopping-assistant' ), $choices[ $outcome ] ),
			'',
			'' !== $reply_to
				? __( 'Replying to this email goes to the email address on the order.', 'nili-ai-shopping-assistant' )
				: __( 'The order has no email address, so you will need to contact them another way.', 'nili-ai-shopping-assistant' ),
		);

		$headers = array( 'Content-Type: text/plain; charset=UTF-8' );

		if ( '' !== $reply_to ) {
			$headers[] = 'Reply-To: ' . $reply_to;
		}

		return (bool) wp_mail(
			$to,
			sprintf(
				/* translators: 1: an order number, 2: the shop name. */
				__( 'A return request for order %1$s, %2$s', 'nili-ai-shopping-assistant' ),
				$number,
				wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES )
			),
			implode( "\n", $lines ),
			$headers
		);
	}
}
