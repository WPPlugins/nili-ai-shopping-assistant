<?php
/**
 * @package Nili
 */

namespace Nili;

defined( 'ABSPATH' ) || exit;

class Suggestions {

	const OPTION = 'nili_suggestions';

	const CACHE = 'nili_suggest_counts';

	const CACHE_HOURS = 6;

	const ROW_LIMIT = 2000;

	const WEEK_SHOPPERS = 5;

	const MONTH_SHOPPERS = 8;

	const SIGNED_SHARE = 0.6;

	const SNOOZE_DAYS = 30;

	const QUIET_DAYS = 7;

	const SHOWN_DAYS = 14;

	const STOCK_LIMIT = 500;

	const ABILITIES = array(
		'ability_basket',
		'ability_orders_customers',
		'ability_orders_guests',
		'ability_purchase_help',
		'ability_suggest',
		'ability_suggest_category',
		'ability_compare',
		'ability_guided_finder',
		'ability_back_in_stock',
		'ability_returns',
	);

	const SWITCHES = array(
		'returns'       => 'ability_returns',
		'purchase_help' => 'ability_purchase_help',
		'stock'         => 'ability_back_in_stock',
		'basket'        => 'ability_basket',
		'compare'       => 'ability_compare',
		'choose'        => 'ability_guided_finder',
	);

	public static function blank() {
		return array(
			'week'         => array(),
			'month'        => array(),
			'signed_week'  => array(),
			'signed_month' => array(),
			'out_of_stock' => 0,
		);
	}

	public static function gather( $now = 0 ) {
		global $wpdb;

		$now = $now ? (int) $now : time();

		if ( ! Interactions::enabled() ) {
			return self::blank();
		}

		$admins = function_exists( 'get_users' ) ? array_map( 'intval', (array) get_users( array( 'capability' => 'manage_options', 'fields' => 'ID' ) ) ) : array();
		$admins = $admins ? $admins : array( -1 );
		$marks  = implode( ',', array_fill( 0, count( $admins ), '%d' ) );
		$table  = Activator::table( 'interactions' );

		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"SELECT id, question, user_id, session_id, visitor_hash, created_at FROM {$table} WHERE created_at >= %s AND question <> '' AND user_id NOT IN ({$marks}) ORDER BY id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				array_merge( array( gmdate( 'Y-m-d H:i:s', $now - 30 * DAY_IN_SECONDS ) ), $admins, array( self::ROW_LIMIT ) )
			),
			ARRAY_A
		);

		$counts                 = self::count_rows( $rows, $now );
		$counts['out_of_stock'] = self::out_of_stock();

		return $counts;
	}

	public static function count_rows( array $rows, $now ) {
		$week = gmdate( 'Y-m-d H:i:s', (int) $now - 7 * DAY_IN_SECONDS );
		$seen = array(
			'week'         => array(),
			'month'        => array(),
			'signed_week'  => array(),
			'signed_month' => array(),
		);

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$intent = Ability_Hints::intent_of( (string) ( $row['question'] ?? '' ) );

			if ( '' === $intent ) {
				continue;
			}

			$who    = Interactions::shopper_key( $row );
			$signed = (int) ( $row['user_id'] ?? 0 ) > 0;
			$recent = (string) ( $row['created_at'] ?? '' ) >= $week;

			$seen['month'][ $intent ][ $who ] = true;

			if ( $signed ) {
				$seen['signed_month'][ $intent ][ $who ] = true;
			}

			if ( $recent ) {
				$seen['week'][ $intent ][ $who ] = true;

				if ( $signed ) {
					$seen['signed_week'][ $intent ][ $who ] = true;
				}
			}
		}

		$counts = self::blank();

		foreach ( $seen as $period => $intents ) {
			$counts[ $period ] = array_map( 'count', $intents );
		}

		return $counts;
	}

	public static function counts( $now = 0 ) {
		$cached = get_transient( self::CACHE );

		if ( is_array( $cached ) && isset( $cached['week'], $cached['month'] ) ) {
			return array_merge( self::blank(), $cached );
		}

		$counts = self::gather( $now );

		set_transient( self::CACHE, $counts, self::CACHE_HOURS * HOUR_IN_SECONDS );

		return $counts;
	}

	public static function forget() {
		delete_transient( self::CACHE );
	}

	public static function switches() {
		$switches = array();

		foreach ( self::ABILITIES as $ability ) {
			$switches[ $ability ] = (bool) Settings::get( $ability );
		}

		return $switches;
	}

	public static function facts( array $counts ) {
		$shop = class_exists( 'WooCommerce' );

		return array(
			'has_shop'     => $shop,
			'can_return'   => $shop && is_callable( array( 'Nili\\Actions\\Return_Actions', 'can_send' ) ) && \Nili\Actions\Return_Actions::can_send(),
			'out_of_stock' => (int) ( $counts['out_of_stock'] ?? 0 ),
		);
	}

	public static function state() {
		$state = get_option( self::OPTION, array() );

		return self::clean_state( is_array( $state ) ? $state : array() );
	}

	public static function clean_state( array $state ) {
		$clean = array(
			'snoozed'     => array(),
			'hidden'      => array(),
			'first_shown' => array(),
			'quiet_until' => (int) ( $state['quiet_until'] ?? 0 ),
			'shown'       => in_array( (string) ( $state['shown'] ?? '' ), self::ABILITIES, true ) ? (string) $state['shown'] : '',
		);

		foreach ( array( 'snoozed', 'first_shown' ) as $part ) {
			foreach ( (array) ( $state[ $part ] ?? array() ) as $ability => $at ) {
				if ( in_array( $ability, self::ABILITIES, true ) ) {
					$clean[ $part ][ $ability ] = (int) $at;
				}
			}
		}

		foreach ( (array) ( $state['hidden'] ?? array() ) as $ability => $on ) {
			if ( $on && in_array( $ability, self::ABILITIES, true ) ) {
				$clean['hidden'][ $ability ] = true;
			}
		}

		return $clean;
	}

	public static function evidence( $week, $month ) {
		if ( (int) $week >= self::WEEK_SHOPPERS ) {
			return array( 'week', (int) $week );
		}

		if ( (int) $month >= self::MONTH_SHOPPERS ) {
			return array( 'month', (int) $month );
		}

		return null;
	}

	public static function pick( array $counts, array $switches, array $facts, array $state, $now ) {
		$counts = array_merge( self::blank(), $counts );
		$state  = self::clean_state( $state );
		$now    = (int) $now;

		if ( $state['quiet_until'] > $now ) {
			return null;
		}

		$on   = static function ( $ability ) use ( $switches ) {
			return ! empty( $switches[ $ability ] );
		};
		$shop = ! empty( $facts['has_shop'] );
		$best = null;

		foreach ( Ability_Hints::INTENTS as $intent ) {
			$week  = (int) ( $counts['week'][ $intent ] ?? 0 );
			$month = (int) ( $counts['month'][ $intent ] ?? 0 );
			$kind  = $intent;

			if ( 'orders' === $intent ) {
				if ( ! $shop ) {
					continue;
				}

				$customers = $on( 'ability_orders_customers' );
				$guests    = $on( 'ability_orders_guests' );

				if ( $guests ) {
					continue;
				}

				$signed_week  = (int) ( $counts['signed_week'][ $intent ] ?? 0 );
				$signed_month = (int) ( $counts['signed_month'][ $intent ] ?? 0 );

				if ( $customers ) {
					$found   = self::evidence( $week - $signed_week, $month - $signed_month );
					$ability = 'ability_orders_guests';
					$kind    = 'orders_more';
				} else {
					$found = self::evidence( $week, $month );

					if ( ! $found ) {
						continue;
					}

					$signed  = 'week' === $found[0] ? $signed_week : $signed_month;
					$mostly  = $found[1] > 0 && $signed / $found[1] >= self::SIGNED_SHARE;
					$ability = $mostly ? 'ability_orders_customers' : 'ability_orders_guests';
					$kind    = $mostly ? 'orders_signed' : 'orders_guests';
				}
			} else {
				$ability = self::SWITCHES[ $intent ];
				$found   = self::evidence( $week, $month );

				if ( $on( $ability ) || ! self::allowed( $intent, $switches, $facts ) ) {
					continue;
				}
			}

			if ( ! $found || ! empty( $state['hidden'][ $ability ] ) || (int) ( $state['snoozed'][ $ability ] ?? 0 ) > $now ) {
				continue;
			}

			if ( null === $best || $found[1] > $best['count'] ) {
				$best = array(
					'intent'  => $intent,
					'ability' => $ability,
					'kind'    => $kind,
					'count'   => $found[1],
					'period'  => $found[0],
					'extra'   => 'stock' === $intent ? (int) ( $facts['out_of_stock'] ?? 0 ) : 0,
				);
			}
		}

		return $best;
	}

	public static function allowed( $intent, array $switches, array $facts ) {
		$shop = ! empty( $facts['has_shop'] );

		switch ( $intent ) {
			case 'returns':
				return $shop && ! empty( $facts['can_return'] );

			case 'purchase_help':
				return $shop
					&& ( ! empty( $switches['ability_orders_customers'] ) || ! empty( $switches['ability_orders_guests'] ) )
					&& ( ! empty( $switches['ability_returns'] ) || empty( $facts['can_return'] ) );

			case 'stock':
				return $shop && (int) ( $facts['out_of_stock'] ?? 0 ) > 0;

			case 'basket':
				return $shop;

			case 'compare':
			case 'choose':
				return true;
		}

		return false;
	}

	public static function current( $now = 0 ) {
		$now = $now ? (int) $now : time();

		if ( ! Interactions::enabled() ) {
			return null;
		}

		$switches = self::switches();
		$state    = self::state();
		$before   = $state;

		if ( '' !== $state['shown'] && ! empty( $switches[ $state['shown'] ] ) ) {
			$state['snoozed'][ $state['shown'] ] = $now + self::SNOOZE_DAYS * DAY_IN_SECONDS;
			unset( $state['first_shown'][ $state['shown'] ] );
			$state['shown'] = '';
		}

		$counts = self::counts( $now );
		$facts  = self::facts( $counts );
		$pick   = self::pick( $counts, $switches, $facts, $state, $now );

		if ( $pick ) {
			$ability = $pick['ability'];
			$first   = (int) ( $state['first_shown'][ $ability ] ?? 0 );

			if ( $first > 0 && $now - $first >= self::SHOWN_DAYS * DAY_IN_SECONDS ) {
				$state['snoozed'][ $ability ] = $now + self::SNOOZE_DAYS * DAY_IN_SECONDS;
				unset( $state['first_shown'][ $ability ] );
				$pick = self::pick( $counts, $switches, $facts, $state, $now );
			}
		}

		if ( $pick ) {
			if ( empty( $state['first_shown'][ $pick['ability'] ] ) ) {
				$state['first_shown'][ $pick['ability'] ] = $now;
			}

			$state['shown'] = $pick['ability'];
		} else {
			$state['shown'] = '';
		}

		if ( $state !== $before ) {
			update_option( self::OPTION, $state, false );
		}

		return $pick;
	}

	public static function choose( $ability, $choice, $now = 0 ) {
		$now = $now ? (int) $now : time();

		if ( ! in_array( $ability, self::ABILITIES, true ) || ! in_array( $choice, array( 'later', 'never' ), true ) ) {
			return false;
		}

		$state = self::after_choice( self::state(), $ability, $choice, $now );

		update_option( self::OPTION, $state, false );

		return true;
	}

	public static function after_choice( array $state, $ability, $choice, $now ) {
		$state = self::clean_state( $state );

		if ( 'never' === $choice ) {
			$state['hidden'][ $ability ] = true;
		} else {
			$state['snoozed'][ $ability ] = (int) $now + self::SNOOZE_DAYS * DAY_IN_SECONDS;
		}

		unset( $state['first_shown'][ $ability ] );

		$state['quiet_until'] = (int) $now + self::QUIET_DAYS * DAY_IN_SECONDS;
		$state['shown']       = '';

		return $state;
	}

	public static function show_again() {
		$state           = self::state();
		$state['hidden'] = array();

		update_option( self::OPTION, $state, false );

		return true;
	}

	public static function any_hidden() {
		return (bool) self::state()['hidden'];
	}

	public static function item( array $pick ) {
		$words = self::sentence( $pick );

		if ( '' === $words['text'] ) {
			return null;
		}

		return array(
			'id'          => 'suggest-' . sanitize_key( (string) $pick['ability'] ),
			'icon'        => 'spark',
			'text'        => $words['text'],
			'button'      => $words['button'],
			'tab'         => 'abilities',
			'focus'       => (string) $pick['ability'],
			'dismissible' => true,
		);
	}

	public static function sentence( array $pick ) {
		$count = max( 0, (int) ( $pick['count'] ?? 0 ) );
		$n     = number_format_i18n( $count );
		$month = 'month' === ( $pick['period'] ?? 'week' );
		$text  = '';

		switch ( (string) ( $pick['kind'] ?? '' ) ) {
			case 'orders_guests':
				$text   = $month
					/* translators: %s: number of shoppers. */
					? _n( '%s shopper asked where their order is this month. Turn on order checks so Nili can look them up?', '%s shoppers asked where their order is this month. Turn on order checks so Nili can look them up?', $count, 'nili-ai-shopping-assistant' )
					/* translators: %s: number of shoppers. */
					: _n( '%s shopper asked where their order is this week. Turn on order checks so Nili can look them up?', '%s shoppers asked where their order is this week. Turn on order checks so Nili can look them up?', $count, 'nili-ai-shopping-assistant' );
				$button = __( 'Turn on order checks', 'nili-ai-shopping-assistant' );
				break;

			case 'orders_signed':
				$text   = $month
					/* translators: %s: number of shoppers. */
					? _n( '%s shopper asked where their order is this month, and most were signed in. Turn on order checks for signed-in customers?', '%s shoppers asked where their order is this month, and most were signed in. Turn on order checks for signed-in customers?', $count, 'nili-ai-shopping-assistant' )
					/* translators: %s: number of shoppers. */
					: _n( '%s shopper asked where their order is this week, and most were signed in. Turn on order checks for signed-in customers?', '%s shoppers asked where their order is this week, and most were signed in. Turn on order checks for signed-in customers?', $count, 'nili-ai-shopping-assistant' );
				$button = __( 'Turn on order checks', 'nili-ai-shopping-assistant' );
				break;

			case 'orders_more':
				$text   = $month
					/* translators: %s: number of shoppers. */
					? _n( 'Nili already checks orders for signed-in customers. %s shopper who was not signed in asked too this month. Turn on order checks for guests?', 'Nili already checks orders for signed-in customers. %s shoppers who were not signed in asked too this month. Turn on order checks for guests?', $count, 'nili-ai-shopping-assistant' )
					/* translators: %s: number of shoppers. */
					: _n( 'Nili already checks orders for signed-in customers. %s shopper who was not signed in asked too this week. Turn on order checks for guests?', 'Nili already checks orders for signed-in customers. %s shoppers who were not signed in asked too this week. Turn on order checks for guests?', $count, 'nili-ai-shopping-assistant' );
				$button = __( 'Turn on order checks for guests', 'nili-ai-shopping-assistant' );
				break;

			case 'returns':
				$text   = $month
					/* translators: %s: number of shoppers. */
					? _n( '%s shopper asked to return or exchange something this month. Turn on return requests? Nili collects the details and passes each request to you.', '%s shoppers asked to return or exchange something this month. Turn on return requests? Nili collects the details and passes each request to you.', $count, 'nili-ai-shopping-assistant' )
					/* translators: %s: number of shoppers. */
					: _n( '%s shopper asked to return or exchange something this week. Turn on return requests? Nili collects the details and passes each request to you.', '%s shoppers asked to return or exchange something this week. Turn on return requests? Nili collects the details and passes each request to you.', $count, 'nili-ai-shopping-assistant' );
				$button = __( 'Turn on return requests', 'nili-ai-shopping-assistant' );
				break;

			case 'purchase_help':
				$text   = $month
					/* translators: %s: number of shoppers. */
					? _n( '%s shopper asked whether their order can still be returned this month. Let Nili answer from your returns page using the date of their order?', '%s shoppers asked whether their order can still be returned this month. Let Nili answer from your returns page using the date of their order?', $count, 'nili-ai-shopping-assistant' )
					/* translators: %s: number of shoppers. */
					: _n( '%s shopper asked whether their order can still be returned this week. Let Nili answer from your returns page using the date of their order?', '%s shoppers asked whether their order can still be returned this week. Let Nili answer from your returns page using the date of their order?', $count, 'nili-ai-shopping-assistant' );
				$button = __( 'Turn on purchase questions', 'nili-ai-shopping-assistant' );
				break;

			case 'stock':
				$text   = sprintf(
					$month
						/* translators: 1: number of shoppers, 2: number of sold out products. */
						? _n( '%1$s shopper asked when something would be back in stock this month, and %2$s of your products are sold out. Let Nili tell them when it is back? You approve each message first.', '%1$s shoppers asked when something would be back in stock this month, and %2$s of your products are sold out. Let Nili tell them when it is back? You approve each message first.', $count, 'nili-ai-shopping-assistant' )
						/* translators: 1: number of shoppers, 2: number of sold out products. */
						: _n( '%1$s shopper asked when something would be back in stock this week, and %2$s of your products are sold out. Let Nili tell them when it is back? You approve each message first.', '%1$s shoppers asked when something would be back in stock this week, and %2$s of your products are sold out. Let Nili tell them when it is back? You approve each message first.', $count, 'nili-ai-shopping-assistant' ),
					$n,
					number_format_i18n( max( 0, (int) ( $pick['extra'] ?? 0 ) ) )
				);
				$button = __( 'Turn on back in stock', 'nili-ai-shopping-assistant' );

				return array(
					'text'   => $text,
					'button' => $button,
				);

			case 'basket':
				$text   = $month
					/* translators: %s: number of shoppers. */
					? _n( '%s shopper asked Nili to add something to their basket this month. Let Nili add products for them?', '%s shoppers asked Nili to add something to their basket this month. Let Nili add products for them?', $count, 'nili-ai-shopping-assistant' )
					/* translators: %s: number of shoppers. */
					: _n( '%s shopper asked Nili to add something to their basket this week. Let Nili add products for them?', '%s shoppers asked Nili to add something to their basket this week. Let Nili add products for them?', $count, 'nili-ai-shopping-assistant' );
				$button = __( 'Turn on adding to the basket', 'nili-ai-shopping-assistant' );
				break;

			case 'compare':
				$text   = $month
					/* translators: %s: number of shoppers. */
					? _n( '%s shopper asked how two products differ this month. Let Nili compare them side by side?', '%s shoppers asked how two products differ this month. Let Nili compare them side by side?', $count, 'nili-ai-shopping-assistant' )
					/* translators: %s: number of shoppers. */
					: _n( '%s shopper asked how two products differ this week. Let Nili compare them side by side?', '%s shoppers asked how two products differ this week. Let Nili compare them side by side?', $count, 'nili-ai-shopping-assistant' );
				$button = __( 'Turn on comparing', 'nili-ai-shopping-assistant' );
				break;

			case 'choose':
				$text   = $month
					/* translators: %s: number of shoppers. */
					? _n( '%s shopper asked for help choosing this month. Let Nili ask a few short questions and recommend products?', '%s shoppers asked for help choosing this month. Let Nili ask a few short questions and recommend products?', $count, 'nili-ai-shopping-assistant' )
					/* translators: %s: number of shoppers. */
					: _n( '%s shopper asked for help choosing this week. Let Nili ask a few short questions and recommend products?', '%s shoppers asked for help choosing this week. Let Nili ask a few short questions and recommend products?', $count, 'nili-ai-shopping-assistant' );
				$button = __( 'Turn on help choosing', 'nili-ai-shopping-assistant' );
				break;

			default:
				return array(
					'text'   => '',
					'button' => '',
				);
		}

		return array(
			'text'   => sprintf( $text, $n ),
			'button' => $button,
		);
	}

	private static function out_of_stock() {
		if ( ! function_exists( 'wc_get_products' ) ) {
			return 0;
		}

		try {
			$ids = wc_get_products(
				array(
					'status'       => 'publish',
					'stock_status' => 'outofstock',
					'limit'        => self::STOCK_LIMIT,
					'return'       => 'ids',
				)
			);
		} catch ( \Throwable $e ) {
			return 0;
		}

		return is_array( $ids ) ? count( $ids ) : 0;
	}
}
