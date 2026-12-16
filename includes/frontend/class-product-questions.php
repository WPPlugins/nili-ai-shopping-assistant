<?php
/**
 * @package Nili
 */

namespace Nili\Frontend;

use Nili\Owner_Answers;

defined( 'ABSPATH' ) || exit;

class Product_Questions {

	public static function register() {
		add_filter( 'woocommerce_product_tabs', array( __CLASS__, 'tab' ), 25 );
	}

	public static function items( $product_id ) {
		$items = get_post_meta( (int) $product_id, Owner_Answers::PAGE_META, true );
		$clean = array();

		foreach ( is_array( $items ) ? $items : array() as $item ) {
			$question = is_array( $item ) ? trim( wp_strip_all_tags( (string) ( $item['q'] ?? '' ) ) ) : '';
			$answer   = is_array( $item ) ? trim( wp_strip_all_tags( (string) ( $item['a'] ?? '' ) ) ) : '';

			if ( '' !== $question && '' !== $answer ) {
				$clean[] = array(
					'q' => $question,
					'a' => $answer,
				);
			}
		}

		return array_slice( $clean, 0, Owner_Answers::ON_PAGE );
	}

	public static function tab( $tabs ) {
		global $product;

		$id    = is_object( $product ) && method_exists( $product, 'get_id' ) ? (int) $product->get_id() : (int) get_the_ID();
		$items = $id > 0 ? self::items( $id ) : array();

		if ( ! $items ) {
			return $tabs;
		}

		$tabs = is_array( $tabs ) ? $tabs : array();

		$tabs['nili_questions'] = array(
			'title'    => sprintf(
				/* translators: %s: number of questions. */
				__( 'Questions shoppers asked (%s)', 'nili-ai-shopping-assistant' ),
				number_format_i18n( count( $items ) )
			),
			'priority' => 25,
			'callback' => static function () use ( $items ) {
				echo self::html( $items ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			},
		);

		return $tabs;
	}

	public static function html( array $items ) {
		$html = '<section class="nili-product-questions"><h2>' . esc_html__( 'Questions shoppers asked', 'nili-ai-shopping-assistant' ) . '</h2><dl>';

		foreach ( $items as $item ) {
			$html .= '<dt style="margin:1.2em 0 .3em;font-weight:600">' . esc_html( $item['q'] ) . '</dt><dd style="margin:0">' . nl2br( esc_html( $item['a'] ) ) . '</dd>';
		}

		return $html . '</dl><p style="margin-top:1.4em;font-size:.9em;opacity:.75">' . esc_html__( 'Answered by the shop.', 'nili-ai-shopping-assistant' ) . '</p></section>';
	}
}
