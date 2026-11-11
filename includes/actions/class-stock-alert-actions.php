<?php

namespace Nili\Actions;

use Nili\Activity;
use Nili\Stock_Alerts;

defined( 'ABSPATH' ) || exit;

class Stock_Alert_Actions {

	const QUESTION = 'Can I email you once when this is back in stock? We will not use your email for anything else.';

	const YES = array( '1', 'true', 'yes' );

	public static function register() {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return;
		}

		Action_Registry::register(
			'notify_back_in_stock',
			array(
				'description'    => 'Take a request to email the shopper once when an out of stock product returns. Only for a product in STORE KNOWLEDGE whose AVAILABILITY says it is out of stock. You may offer it by asking exactly: "' . self::QUESTION . '" Use this action only when the shopper has written their own email address in this conversation and has either asked you themselves to email them when it is back, or answered yes to that exact question. When they have already asked and given their address, do not ask the question again. Pass the product\'s LINK exactly as shown as product, the email address the shopper wrote as email, and consent as true. Never set consent to true for any other reason, and never use an email address the shopper did not write themselves.',
				'requires_login' => false,
				'mutates'        => true,
				'ability'        => 'ability_back_in_stock',
				'args'           => array(
					'product' => array(
						'type'     => 'string',
						'required' => true,
					),
					'email'   => array(
						'type'     => 'string',
						'required' => true,
					),
					'consent' => array(
						'type'     => 'string',
						'required' => false,
					),
				),
				'handler'        => array( __CLASS__, 'notify' ),
			)
		);
	}

	public static function notify( array $args ) {
		$consent = strtolower( trim( (string) ( $args['consent'] ?? '' ) ) );

		if ( ! in_array( $consent, self::YES, true ) ) {
			return self::outcome( false, 'needs_consent', 'Nothing was saved. Ask the shopper exactly: "' . self::QUESTION . '" and only continue if they say yes.' );
		}

		$email = Stock_Alerts::normalise_email( $args['email'] ?? '' );

		if ( '' === $email ) {
			return self::outcome( false, 'invalid_email', 'That email address does not look right. Ask the shopper to check it and write it again.' );
		}

		$product_id = Cart_Actions::id_from_link( (string) ( $args['product'] ?? '' ) );
		$product    = self::shop_product( $product_id );

		if ( ! $product ) {
			return self::outcome( false, 'no_such_product', 'That is not a product this shop sells. Say so plainly.' );
		}

		$name = html_entity_decode( wp_strip_all_tags( (string) $product->get_name() ), ENT_QUOTES, 'UTF-8' );

		if ( $product->is_in_stock() ) {
			return self::outcome( false, 'in_stock', 'This product is in stock now, so there is nothing to wait for. Tell the shopper it can be bought today.', $name );
		}

		$result = Stock_Alerts::request( $product_id, $email );

		switch ( $result ) {
			case 'taken':
				Activity::record( 'stock_alert', $name );

				return self::outcome( true, 'taken', 'Confirm in one sentence that the shop will email them once when this product is back. Do not repeat their email address.', $name );

			case 'already':
				return self::outcome( true, 'already_asked', 'Confirm in one sentence that the shop will email them once when this product is back. Do not repeat their email address.', $name );

			case 'limit':
				return self::outcome( false, 'limit', 'Nothing was saved: this shopper has already asked for as many of these emails as one person can today. Say so in those terms, without suggesting the shop has a problem, and suggest asking again tomorrow or checking the product page.', $name );

			default:
				return self::outcome( false, 'not_saved', 'The request could not be saved just now. Suggest checking the product page again later.', $name );
		}
	}

	private static function shop_product( $id ) {
		$product = $id ? wc_get_product( (int) $id ) : null;

		if ( ! $product || ! $product->exists() || 'publish' !== $product->get_status() ) {
			return null;
		}

		return 'hidden' === $product->get_catalog_visibility() ? null : $product;
	}

	private static function outcome( $ok, $reason, $note, $product = '' ) {
		$out = array(
			'ok'     => (bool) $ok,
			'reason' => $reason,
			'note'   => $note,
		);

		if ( '' !== $product ) {
			$out['product'] = $product;
		}

		return $out;
	}
}
