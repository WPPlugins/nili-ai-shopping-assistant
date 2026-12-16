<?php
/**
 * @package Nili
 */

namespace Nili\Frontend;

use Nili\Settings;

defined( 'ABSPATH' ) || exit;

class Product_Data {

	const BRAND_TAXONOMIES = array( 'product_brand', 'pwb-brand', 'yith_product_brand', 'pa_brand' );

	const NAMED = array(
		'color'    => array( 'color', 'colour', 'colors', 'colours' ),
		'size'     => array( 'size', 'sizes' ),
		'material' => array( 'material', 'materials', 'fabric' ),
	);

	public static function register() {
		if ( ! Settings::get( 'ability_ai_readable' ) ) {
			return;
		}

		add_filter( 'woocommerce_structured_data_product', array( __CLASS__, 'enrich' ), 20, 2 );
		add_action( 'wp_footer', array( __CLASS__, 'questions_markup' ), 20 );
	}

	public static function enrich( $markup, $product ) {
		if ( ! is_array( $markup ) || ! is_object( $product ) || ! method_exists( $product, 'get_id' ) ) {
			return $markup;
		}

		if ( ! function_exists( 'is_product' ) || ! is_product() || (int) $product->get_id() !== (int) get_queried_object_id() ) {
			return $markup;
		}

		return self::merge( $markup, self::facts( $product ) );
	}

	public static function merge( array $markup, array $facts ) {
		if ( empty( $markup['brand'] ) && '' !== ( $facts['brand'] ?? '' ) ) {
			$markup['brand'] = array(
				'@type' => 'Brand',
				'name'  => $facts['brand'],
			);
		}

		if ( '' !== ( $facts['gtin'] ?? '' ) && empty( $markup['gtin'] ) && empty( $markup['gtin8'] ) && empty( $markup['gtin12'] ) && empty( $markup['gtin13'] ) && empty( $markup['gtin14'] ) ) {
			$markup['gtin'] = $facts['gtin'];
		}

		foreach ( array_keys( self::NAMED ) as $field ) {
			if ( empty( $markup[ $field ] ) && '' !== ( $facts[ $field ] ?? '' ) ) {
				$markup[ $field ] = $facts[ $field ];
			}
		}

		if ( ! empty( $facts['properties'] ) && empty( $markup['additionalProperty'] ) ) {
			$markup['additionalProperty'] = array();

			foreach ( $facts['properties'] as $name => $value ) {
				$markup['additionalProperty'][] = array(
					'@type' => 'PropertyValue',
					'name'  => $name,
					'value' => $value,
				);
			}
		}

		return $markup;
	}

	public static function facts( $product ) {
		$facts = array(
			'brand'      => self::brand( (int) $product->get_id() ),
			'gtin'       => self::gtin( $product ),
			'properties' => array(),
		);

		foreach ( method_exists( $product, 'get_attributes' ) ? (array) $product->get_attributes() : array() as $attribute ) {
			if ( ! is_object( $attribute ) || ! method_exists( $attribute, 'get_visible' ) || ! $attribute->get_visible() ) {
				continue;
			}

			$label  = function_exists( 'wc_attribute_label' ) ? wc_attribute_label( $attribute->get_name(), $product ) : $attribute->get_name();
			$values = $attribute->is_taxonomy() && function_exists( 'wc_get_product_terms' )
				? wc_get_product_terms( (int) $product->get_id(), $attribute->get_name(), array( 'fields' => 'names' ) )
				: (array) $attribute->get_options();
			$value  = self::clean( implode( ', ', array_map( 'strval', (array) $values ) ) );
			$label  = self::clean( (string) $label );

			if ( '' === $label || '' === $value ) {
				continue;
			}

			$facts['properties'][ $label ] = $value;
			$field                         = self::named( $label );

			if ( '' !== $field && empty( $facts[ $field ] ) ) {
				$facts[ $field ] = $value;
			}
		}

		return $facts;
	}

	public static function named( $label ) {
		$label = strtolower( trim( (string) $label ) );

		foreach ( self::NAMED as $field => $words ) {
			if ( in_array( $label, $words, true ) ) {
				return $field;
			}
		}

		return '';
	}

	public static function questions_markup() {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}

		$json = self::questions_json( Product_Questions::items( (int) get_queried_object_id() ) );

		if ( '' !== $json ) {
			echo '<script type="application/ld+json">' . $json . '</script>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}

	public static function questions_json( array $items ) {
		$questions = array();

		foreach ( $items as $item ) {
			$question = self::clean( (string) ( $item['q'] ?? '' ) );
			$answer   = self::clean( (string) ( $item['a'] ?? '' ) );

			if ( '' !== $question && '' !== $answer ) {
				$questions[] = array(
					'@type'          => 'Question',
					'name'           => $question,
					'acceptedAnswer' => array(
						'@type' => 'Answer',
						'text'  => $answer,
					),
				);
			}
		}

		if ( ! $questions ) {
			return '';
		}

		return (string) wp_json_encode(
			array(
				'@context'   => 'https://schema.org',
				'@type'      => 'FAQPage',
				'mainEntity' => $questions,
			),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP
		);
	}

	private static function brand( $product_id ) {
		foreach ( self::BRAND_TAXONOMIES as $taxonomy ) {
			if ( ! taxonomy_exists( $taxonomy ) ) {
				continue;
			}

			$terms = get_the_terms( $product_id, $taxonomy );

			if ( is_array( $terms ) && $terms ) {
				return self::clean( (string) $terms[0]->name );
			}
		}

		return '';
	}

	private static function gtin( $product ) {
		$code = method_exists( $product, 'get_global_unique_id' ) ? (string) $product->get_global_unique_id() : '';
		$code = preg_replace( '/\D/', '', $code );

		return in_array( strlen( $code ), array( 8, 12, 13, 14 ), true ) ? $code : '';
	}

	private static function clean( $text ) {
		return trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( html_entity_decode( (string) $text, ENT_QUOTES, 'UTF-8' ) ) ) );
	}
}
