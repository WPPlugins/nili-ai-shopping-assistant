<?php
/**
 * @package Nili
 */

namespace Nili\Knowledge;

defined( 'ABSPATH' ) || exit;

class Source_Shipping {

	const TYPE = 'shipping';

	const MAX_ZONES = 25;

	const MAX_CHARS = 6000;

	const OPTIONS = array( 'woocommerce_pickup_location_settings', 'pickup_location_pickup_locations', 'woocommerce_ship_to_countries', 'woocommerce_specific_ship_to_countries', 'woocommerce_calc_shipping', 'woocommerce_currency', 'woocommerce_price_num_decimals' );

	public static function register() {
		foreach ( array( 'woocommerce_shipping_zone_method_added', 'woocommerce_shipping_zone_method_deleted', 'woocommerce_shipping_zone_method_status_toggled', 'woocommerce_after_shipping_zone_object_save', 'woocommerce_delete_shipping_zone', 'woocommerce_shipping_classes_save_class' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'changed' ) );
		}

		add_action( 'updated_option', array( __CLASS__, 'option_changed' ) );
		add_action( 'added_option', array( __CLASS__, 'option_changed' ) );
	}

	public static function watches( $option ) {
		$option = (string) $option;

		return in_array( $option, self::OPTIONS, true ) || (bool) preg_match( '/^woocommerce_[a-z0-9_]+_\d+_settings$/', $option );
	}

	public static function option_changed( $option ) {
		if ( self::watches( $option ) ) {
			self::changed();
		}
	}

	public static function changed() {
		Change_Watcher::soon();
	}

	public static function available() {
		return class_exists( '\WC_Shipping_Zones' ) && function_exists( 'wc_shipping_enabled' ) && wc_shipping_enabled();
	}

	public static function records() {
		if ( ! self::available() ) {
			return array();
		}

		$zones = array();

		foreach ( array_slice( (array) \WC_Shipping_Zones::get_zones(), 0, self::MAX_ZONES ) as $zone ) {
			$object = is_array( $zone ) && isset( $zone['zone_id'] ) ? \WC_Shipping_Zones::get_zone( (int) $zone['zone_id'] ) : null;

			if ( $object ) {
				$zones[] = self::zone( $object, false );
			}
		}

		$rest = \WC_Shipping_Zones::get_zone( 0 );

		if ( $rest ) {
			$zones[] = self::zone( $rest, true );
		}

		$body = self::body( $zones, self::pickup_locations() );

		return '' === $body ? array() : array( self::record( $body ) );
	}

	public static function record( $body ) {
		return array(
			'source_type'  => self::TYPE,
			'source_id'    => '0',
			'chunk_index'  => 0,
			'title'        => 'Delivery and shipping costs',
			'url'          => '',
			'image'        => '',
			'body'         => $body,
			'content_hash' => sha1( $body ),
		);
	}

	public static function zone( $zone, $rest ) {
		$methods = array();

		foreach ( (array) $zone->get_shipping_methods( true ) as $method ) {
			$line = self::method( $method );

			if ( '' !== $line ) {
				$methods[] = $line;
			}
		}

		return array(
			'name'    => $rest ? '' : Record_Formatter::clean( (string) $zone->get_zone_name() ),
			'where'   => $rest ? '' : Record_Formatter::clean( wp_strip_all_tags( (string) $zone->get_formatted_location( 20 ) ) ),
			'rest'    => (bool) $rest,
			'methods' => $methods,
		);
	}

	public static function method( $method ) {
		if ( ! is_object( $method ) || ( method_exists( $method, 'is_enabled' ) && ! $method->is_enabled() ) ) {
			return '';
		}

		$id    = (string) ( $method->id ?? '' );
		$title = Record_Formatter::clean( method_exists( $method, 'get_title' ) ? (string) $method->get_title() : '' );
		$get   = static function ( $key ) use ( $method ) {
			return method_exists( $method, 'get_option' ) ? $method->get_option( $key ) : '';
		};

		return self::describe(
			$id,
			$title,
			array(
				'cost'             => (string) $get( 'cost' ),
				'requires'         => (string) $get( 'requires' ),
				'min_amount'       => (string) $get( 'min_amount' ),
				'ignore_discounts' => (string) $get( 'ignore_discounts' ),
				'tax_status'       => (string) $get( 'tax_status' ),
				'classes'          => 'flat_rate' === $id ? self::class_costs( $get ) : array(),
			)
		);
	}

	public static function describe( $id, $title, array $settings ) {
		$kinds = array(
			'flat_rate'     => 'flat rate',
			'free_shipping' => 'free delivery',
			'local_pickup'  => 'collect in person',
		);
		$label = ( '' !== $title ? $title : ( $kinds[ $id ] ?? 'delivery' ) ) . ( isset( $kinds[ $id ] ) && strtolower( $title ) !== $kinds[ $id ] ? ' (' . $kinds[ $id ] . ')' : '' );

		if ( 'free_shipping' === $id ) {
			$min    = self::amount( $settings['min_amount'] ?? '' );
			$before = 'yes' === ( $settings['ignore_discounts'] ?? '' ) ? ' before discounts' : '';

			switch ( (string) ( $settings['requires'] ?? '' ) ) {
				case 'coupon':
					return $label . ': free with a free delivery coupon';
				case 'min_amount':
					return $label . ': ' . ( '' !== $min ? 'free on orders of ' . $min . ' or more' . $before : 'free' );
				case 'either':
					return $label . ': ' . ( '' !== $min ? 'free on orders of ' . $min . ' or more' . $before . ', or with a free delivery coupon' : 'free with a free delivery coupon' );
				case 'both':
					return $label . ': ' . ( '' !== $min ? 'free on orders of ' . $min . ' or more' . $before . ' that also use a free delivery coupon' : 'free with a free delivery coupon' );
				default:
					return $label . ': free';
			}
		}

		$cost = trim( (string) ( $settings['cost'] ?? '' ) );
		$tax  = self::taxed( $settings['tax_status'] ?? '' ) ? ' plus tax' : '';

		if ( '' === $cost || ( is_numeric( self::decimal( $cost ) ) && 0.0 === (float) self::decimal( $cost ) ) ) {
			$line = $label . ': free';
		} elseif ( is_numeric( self::decimal( $cost ) ) ) {
			$line = $label . ': ' . self::amount( $cost ) . ( 'flat_rate' === $id ? ' per order' : '' ) . $tax;
		} else {
			$line = $label . ': the cost is worked out at checkout from what is in the basket';
		}

		$extra = array();

		foreach ( (array) ( $settings['classes'] ?? array() ) as $class => $amount ) {
			$extra[] = $amount . ' more for products in the "' . $class . '" group';
		}

		return $extra ? $line . ' (' . implode( '; ', $extra ) . ')' : $line;
	}

	public static function class_costs( callable $get ) {
		if ( ! function_exists( 'WC' ) || ! is_object( WC() ) || ! method_exists( WC(), 'shipping' ) ) {
			return array();
		}

		$out = array();

		foreach ( array_slice( (array) WC()->shipping()->get_shipping_classes(), 0, 10 ) as $class ) {
			if ( ! is_object( $class ) || empty( $class->term_id ) ) {
				continue;
			}

			$cost = trim( (string) $get( 'class_cost_' . (int) $class->term_id ) );

			if ( '' !== $cost && is_numeric( self::decimal( $cost ) ) && (float) self::decimal( $cost ) > 0 ) {
				$out[ Record_Formatter::clean( (string) $class->name ) ] = self::amount( $cost );
			}
		}

		return $out;
	}

	public static function pickup_locations() {
		$settings = get_option( 'woocommerce_pickup_location_settings', array() );

		if ( ! is_array( $settings ) || 'yes' !== ( $settings['enabled'] ?? '' ) ) {
			return array();
		}

		$cost  = trim( (string) ( $settings['cost'] ?? '' ) );
		$price = '' === $cost || ! is_numeric( self::decimal( $cost ) ) || 0.0 === (float) self::decimal( $cost ) ? 'free' : self::amount( $cost );
		$title = Record_Formatter::clean( (string) ( $settings['title'] ?? '' ) );
		$out   = array();

		foreach ( array_slice( (array) get_option( 'pickup_location_pickup_locations', array() ), 0, 10 ) as $place ) {
			if ( ! is_array( $place ) || empty( $place['enabled'] ) || '' === trim( (string) ( $place['name'] ?? '' ) ) ) {
				continue;
			}

			$address = is_array( $place['address'] ?? null ) ? implode( ', ', array_filter( array_map( 'strval', array_intersect_key( $place['address'], array_flip( array( 'address_1', 'city', 'postcode' ) ) ) ) ) ) : '';
			$details = mb_substr( Record_Formatter::clean( wp_strip_all_tags( (string) ( $place['details'] ?? '' ) ) ), 0, 160 );
			$out[]   = ( '' !== $title ? $title . ', ' : 'Collect in person, ' ) . Record_Formatter::clean( (string) $place['name'] ) . ( '' !== $address ? ' (' . Record_Formatter::clean( $address ) . ')' : '' ) . ': ' . $price . ( '' !== $details ? '. ' . $details : '' );
		}

		return $out;
	}

	public static function body( array $zones, array $pickup = array() ) {
		$lines = array();

		foreach ( $zones as $zone ) {
			$methods = (array) ( $zone['methods'] ?? array() );

			if ( ! empty( $zone['rest'] ) ) {
				if ( $methods && $lines ) {
					$lines[] = 'Delivery to everywhere else:';
				} elseif ( $methods ) {
					$lines[] = 'Delivery everywhere:';
				} elseif ( $lines ) {
					$lines[] = 'Delivery to anywhere not listed above: not offered.';
					continue;
				} else {
					continue;
				}
			} else {
				if ( ! $methods ) {
					continue;
				}

				$where   = trim( (string) ( $zone['where'] ?? '' ) );
				$name    = trim( (string) ( $zone['name'] ?? '' ) );
				$lines[] = 'Delivery to ' . ( '' !== $where ? $where : $name ) . ( '' !== $name && '' !== $where && false === stripos( $where, $name ) ? ' (' . $name . ')' : '' ) . ':';
			}

			foreach ( $methods as $method ) {
				$lines[] = '- ' . $method;
			}
		}

		if ( $pickup ) {
			$lines[] = 'Collecting in person:';

			foreach ( $pickup as $place ) {
				$lines[] = '- ' . $place;
			}
		}

		if ( ! $lines ) {
			return '';
		}

		array_unshift( $lines, 'DELIVERY AND SHIPPING: what delivery costs, from the shop\'s own shipping settings.' );

		$lines[] = 'These settings do not say how long delivery takes. Give a delivery time only if another part of STORE KNOWLEDGE states one.';

		return mb_substr( implode( "\n", $lines ), 0, self::MAX_CHARS );
	}

	public static function taxed( $status ) {
		return 'taxable' === (string) $status && function_exists( 'wc_tax_enabled' ) && wc_tax_enabled() && function_exists( 'wc_prices_include_tax' ) && ! wc_prices_include_tax();
	}

	public static function decimal( $value ) {
		$value = trim( (string) $value );

		return function_exists( 'wc_format_decimal' ) ? (string) wc_format_decimal( $value ) : str_replace( ',', '.', $value );
	}

	public static function amount( $value ) {
		$number = self::decimal( $value );

		if ( '' === $number || ! is_numeric( $number ) ) {
			return '';
		}

		if ( function_exists( 'wc_price' ) ) {
			return trim( html_entity_decode( wp_strip_all_tags( (string) wc_price( (float) $number ) ), ENT_QUOTES, 'UTF-8' ) );
		}

		return number_format( (float) $number, 2, '.', '' );
	}
}
