<?php
/**
 * @package Nili
 */

namespace Nili;

use Nili\Seo\Classifier;

defined( 'ABSPATH' ) || exit;

class Wins {

	const TURNS = 20;

	const FETCH_FACTOR = 4;

	public static function recent( $since, $limit = 3 ) {
		global $wpdb;

		if ( ! Interactions::enabled() || ! function_exists( 'wc_get_order' ) ) {
			return array();
		}

		$limit = max( 1, (int) $limit );
		$table = Activator::table( 'interactions' );
		$rows  = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"SELECT order_id, MAX(created_at) AS last_turn FROM {$table} WHERE order_id > 0 AND paid = 1 GROUP BY order_id HAVING MAX(created_at) >= %s ORDER BY last_turn DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				gmdate( 'Y-m-d H:i:s', (int) $since ),
				$limit * self::FETCH_FACTOR
			),
			ARRAY_A
		);

		$wins = array();

		foreach ( $rows as $row ) {
			if ( count( $wins ) >= $limit ) {
				break;
			}

			$facts = self::order_facts( (int) ( $row['order_id'] ?? 0 ) );

			if ( ! $facts ) {
				continue;
			}

			$facts['at'] = (int) strtotime( (string) ( $row['last_turn'] ?? '' ) . ' UTC' );
			$win         = self::describe( $facts );

			if ( $win ) {
				$wins[] = $win;
			}
		}

		return $wins;
	}

	public static function order_facts( $order_id ) {
		global $wpdb;

		if ( $order_id <= 0 || ! function_exists( 'wc_get_order' ) ) {
			return null;
		}

		$order = wc_get_order( (int) $order_id );

		if ( ! $order instanceof \WC_Order || self::by_owner( $order ) ) {
			return null;
		}

		$lines = self::lines( $order );

		if ( ! $lines ) {
			return null;
		}

		$table = Activator::table( 'interactions' );
		$turns = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare( "SELECT question, page_url FROM {$table} WHERE order_id = %d ORDER BY id ASC LIMIT %d", (int) $order_id, self::TURNS ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);

		return array(
			'lines'     => $lines,
			'questions' => array_map( 'strval', array_column( $turns, 'question' ) ),
			'pages'     => array_map( 'strval', array_column( $turns, 'page_url' ) ),
		);
	}

	public static function lines( $order ) {
		$lines = array();

		if ( ! is_object( $order ) || ! method_exists( $order, 'get_items' ) ) {
			return $lines;
		}

		foreach ( (array) $order->get_items( 'line_item' ) as $item ) {
			if ( ! is_object( $item ) ) {
				continue;
			}

			$product = method_exists( $item, 'get_product' ) ? $item->get_product() : null;
			$name    = '';
			$url     = '';

			if ( is_object( $product ) ) {
				$parent = method_exists( $product, 'get_parent_id' ) ? (int) $product->get_parent_id() : 0;
				$main   = $parent > 0 && function_exists( 'wc_get_product' ) ? wc_get_product( $parent ) : $product;
				$main   = is_object( $main ) ? $main : $product;
				$name   = (string) $main->get_name();
				$url    = function_exists( 'get_permalink' ) && method_exists( $main, 'get_id' ) ? (string) get_permalink( $main->get_id() ) : '';
			}

			if ( '' === trim( $name ) && method_exists( $item, 'get_name' ) ) {
				$name = (string) $item->get_name();
			}

			$name = trim( html_entity_decode( wp_strip_all_tags( $name ), ENT_QUOTES, 'UTF-8' ) );

			if ( '' === $name ) {
				continue;
			}

			$lines[] = array(
				'name'  => $name,
				'total' => method_exists( $item, 'get_total' ) ? (float) $item->get_total() : 0.0,
				'url'   => $url,
			);
		}

		return $lines;
	}

	public static function by_owner( $order ) {
		$customer = method_exists( $order, 'get_customer_id' ) ? (int) $order->get_customer_id() : 0;

		return $customer > 0 && function_exists( 'user_can' ) && user_can( $customer, 'manage_options' );
	}

	public static function describe( array $facts ) {
		$lines = array_values( array_filter( (array) ( $facts['lines'] ?? array() ), 'is_array' ) );

		if ( ! $lines ) {
			return null;
		}

		$questions = array_map( 'strval', (array) ( $facts['questions'] ?? array() ) );
		$pages     = array_map( 'strval', (array) ( $facts['pages'] ?? array() ) );
		$chosen    = self::choose( $lines, $questions, $pages );
		$name      = (string) $lines[ $chosen['index'] ]['name'];
		$others    = count( $lines ) - 1;

		return array(
			'text' => self::sentence( self::topic( $questions ), $chosen['how'], $name, $others ),
			'at'   => max( 0, (int) ( $facts['at'] ?? 0 ) ),
		);
	}

	public static function choose( array $lines, array $questions, array $pages ) {
		foreach ( $lines as $index => $line ) {
			foreach ( $questions as $question ) {
				if ( '' !== $line['name'] && self::names( $question, $line['name'] ) ) {
					return array(
						'index' => $index,
						'how'   => 'named',
					);
				}
			}
		}

		foreach ( $lines as $index => $line ) {
			$own = self::path( (string) ( $line['url'] ?? '' ) );

			if ( '' === $own ) {
				continue;
			}

			foreach ( $pages as $page ) {
				if ( self::path( $page ) === $own ) {
					return array(
						'index' => $index,
						'how'   => 'page',
					);
				}
			}
		}

		$biggest = 0;

		foreach ( $lines as $index => $line ) {
			if ( (float) ( $line['total'] ?? 0 ) > (float) ( $lines[ $biggest ]['total'] ?? 0 ) ) {
				$biggest = $index;
			}
		}

		return array(
			'index' => $biggest,
			'how'   => 'biggest',
		);
	}

	public static function topic( array $questions ) {
		if ( ! class_exists( Classifier::class ) ) {
			return '';
		}

		foreach ( $questions as $question ) {
			$topic = (string) Classifier::topic_of( (string) $question );

			if ( '' === $topic && Classifier::mentions( (string) $question, Classifier::SIZE_WORDS ) ) {
				$topic = 'sizing';
			}

			if ( '' !== $topic ) {
				return $topic;
			}
		}

		return '';
	}

	public static function product( $name, $others ) {
		$others = max( 0, (int) $others );

		if ( 0 === $others ) {
			/* translators: %s: a product name. */
			return sprintf( __( 'the %s', 'nili-ai-shopping-assistant' ), $name );
		}

		return sprintf(
			/* translators: 1: a product name, 2: number of other items in the same order. */
			_n( 'the %1$s and %2$s other item', 'the %1$s and %2$s other items', $others, 'nili-ai-shopping-assistant' ),
			$name,
			number_format_i18n( $others )
		);
	}

	public static function sentence( $topic, $how, $name, $others ) {
		$phrase = self::product( $name, $others );

		switch ( (string) $topic ) {
			case 'shipping':
				/* translators: %s: what was bought, such as the Linen Shirt. */
				return sprintf( __( 'A shopper asked about delivery, then bought %s.', 'nili-ai-shopping-assistant' ), $phrase );

			case 'returns':
				/* translators: %s: what was bought, such as the Linen Shirt. */
				return sprintf( __( 'A shopper asked about returns, then bought %s.', 'nili-ai-shopping-assistant' ), $phrase );

			case 'sizing':
				/* translators: %s: what was bought, such as the Linen Shirt. */
				return sprintf( __( 'A shopper asked about sizes, then bought %s.', 'nili-ai-shopping-assistant' ), $phrase );

			case 'warranty':
				/* translators: %s: what was bought, such as the Linen Shirt. */
				return sprintf( __( 'A shopper asked about the warranty, then bought %s.', 'nili-ai-shopping-assistant' ), $phrase );

			case 'international':
				/* translators: %s: what was bought, such as the Linen Shirt. */
				return sprintf( __( 'A shopper asked about delivery abroad, then bought %s.', 'nili-ai-shopping-assistant' ), $phrase );

			case 'contact':
				/* translators: %s: what was bought, such as the Linen Shirt. */
				return sprintf( __( 'A shopper asked how to reach you, then bought %s.', 'nili-ai-shopping-assistant' ), $phrase );
		}

		if ( 'named' === $how || 'page' === $how ) {
			$others = max( 0, (int) $others );
			$single = self::product( $name, 0 );

			if ( 0 === $others ) {
				/* translators: %s: a product, such as the Linen Shirt. */
				return sprintf( __( 'A shopper asked about %s, then bought it.', 'nili-ai-shopping-assistant' ), $single );
			}

			return sprintf(
				/* translators: 1: a product, such as the Linen Shirt, 2: number of other items in the same order. */
				_n( 'A shopper asked about %1$s, then bought it and %2$s other item.', 'A shopper asked about %1$s, then bought it and %2$s other items.', $others, 'nili-ai-shopping-assistant' ),
				$single,
				number_format_i18n( $others )
			);
		}

		/* translators: %s: what was bought, such as the Linen Shirt. */
		return sprintf( __( 'A shopper chatted with Nili, then bought %s.', 'nili-ai-shopping-assistant' ), $phrase );
	}

	public static function note_paid( $order_id, $now = 0 ) {
		global $wpdb;

		if ( ! class_exists( Alerts::class ) || ! Alerts::enabled() || Alerts::first_win_seen() ) {
			return false;
		}

		$table  = Activator::table( 'interactions' );
		$others = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare( "SELECT COUNT(DISTINCT order_id) FROM {$table} WHERE paid = 1 AND order_id > 0 AND order_id <> %d", (int) $order_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		if ( $others > 0 ) {
			Alerts::mark_first_win( $now );

			return false;
		}

		$facts = self::order_facts( (int) $order_id );

		if ( ! $facts ) {
			return false;
		}

		$chosen = self::choose( $facts['lines'], $facts['questions'], $facts['pages'] );

		return Alerts::first_win( self::product( $facts['lines'][ $chosen['index'] ]['name'], count( $facts['lines'] ) - 1 ), $now );
	}

	private static function names( $question, $name ) {
		if ( class_exists( Classifier::class ) ) {
			return Classifier::mentions( $question, array( $name ) );
		}

		return false !== mb_stripos( (string) $question, (string) $name );
	}

	private static function path( $url ) {
		$path = wp_parse_url( (string) $url, PHP_URL_PATH );

		return is_string( $path ) ? rtrim( $path, '/' ) : '';
	}
}
