<?php

namespace Nili\Admin;

use Nili\Activity;
use Nili\Interactions;
use Nili\Knowledge\Health_Check;
use Nili\Knowledge\Vector_Store;
use Nili\Plan;
use Nili\Reach;
use Nili\Security\Rate_Limiter;
use Nili\Settings;
use Nili\Status_Check;
use Nili\Suggestions;
use Nili\Wins;

defined( 'ABSPATH' ) || exit;

class Home_Summary {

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

	const TODO_KEYS = array(
		'id'          => '',
		'icon'        => 'spark',
		'text'        => '',
		'button'      => '',
		'tab'         => '',
		'focus'       => '',
		'dismissible' => false,
	);

	const STATUS_KEYS = array(
		'state'       => 'on',
		'label'       => '',
		'detail'      => '',
		'last_answer' => 0,
		'button'      => '',
		'action'      => '',
		'tab'         => '',
		'focus'       => '',
		'href'        => '',
		'keep'        => false,
	);

	const WINS_DAYS = 30;

	const WINS_LIMIT = 3;

	const TODO_LIMIT = 3;

	const FINDING_LIMIT = 2;

	const TOP_LIMIT = 4;

	const TOP_LABEL_LENGTH = 60;

	const NEARLY_USED = 0.8;

	const GAP_DAYS = 30;

	const WEEK_DAYS = 7;

	public static function get() {
		return self::build( self::gather() );
	}

	public static function build( array $facts ) {
		$facts = self::complete( $facts );

		return array(
			'status'   => self::status( $facts ),
			'results'  => self::results( $facts ),
			'todo'     => self::todo( $facts ),
			'activity' => self::activity( $facts['activity'] ),
			'top'      => self::top( $facts['top'] ),
			'wanted'   => self::wanted( $facts['wanted'] ),
			'reach'    => Reach::shape( array( 'view' => $facts['reach']['views'] ?? 0, 'open' => $facts['reach']['opens'] ?? 0 ) ),
			'wins'     => self::wins( $facts ),
			'counts'   => array(
				'waiting'   => $facts['waiting'],
				'open'      => $facts['open_questions'],
				'findings'  => count( $facts['findings'] ),
				'answered'  => $facts['answered_week'],
				'missed'    => $facts['unanswered_week'],
				'last'      => $facts['last_answer'],
				'learned'   => $facts['learned'],
			),
		);
	}

	public static function wins( array $facts ) {
		$items = array();

		foreach ( (array) ( $facts['wins'] ?? array() ) as $win ) {
			if ( is_array( $win ) && '' !== trim( (string) ( $win['text'] ?? '' ) ) ) {
				$items[] = array(
					'text' => (string) $win['text'],
					'at'   => max( 0, (int) ( $win['at'] ?? 0 ) ),
				);
			}
		}

		return array(
			'logging' => (bool) ( $facts['logging'] ?? true ),
			'items'   => array_slice( $items, 0, self::WINS_LIMIT ),
		);
	}

	public static function gather() {
		$now     = time();
		$summary = (array) self::read( array( Interactions::class, 'summary' ), array( self::WEEK_DAYS ), array() );
		$sales   = (array) self::read( array( Interactions::class, 'sales' ), array( self::month_start( $now ), $now + 1 ), array() );
		$report  = self::read( array( Health_Check::class, 'latest' ), array(), array() );
		$own     = (bool) self::read( array( Plan::class, 'own_account' ), array(), false );
		$asked   = (int) ( $summary['turns'] ?? 0 );
		$missed  = (int) ( $summary['unanswered'] ?? 0 );
		$logging = (bool) self::read( array( Interactions::class, 'enabled' ), array(), false );
		$shop    = class_exists( 'WooCommerce' );

		$abilities = array();

		foreach ( self::ABILITIES as $ability ) {
			$abilities[ $ability ] = (bool) Settings::get( $ability );
		}

		return array(
			'now'             => $now,
			'ready'           => (bool) self::read( array( Settings::class, 'is_ready' ), array(), false ),
			'learned'         => (int) self::read( array( Vector_Store::class, 'count' ), array(), 0 ),
			'off'             => (bool) Settings::get( 'kill_switch' ),
			'allowance'       => $own ? 0 : (int) Settings::get( 'cloud_allowance' ),
			'used'            => $own ? 0 : (int) Settings::get( 'cloud_used' ),
			'today'           => (int) self::read( array( Rate_Limiter::class, 'messages_today' ), array(), 0 ),
			'daily_cap'       => (int) self::read( array( Rate_Limiter::class, 'daily_cap' ), array(), 0 ),
			'last_answer'     => (int) self::read( array( Interactions::class, 'last_at' ), array(), 0 ),
			'sales_amount'    => (float) ( $sales['revenue'] ?? 0 ),
			'sales_orders'    => (int) ( $sales['orders'] ?? 0 ),
			'has_shop'        => $shop,
			'answered_week'   => max( 0, $asked - $missed ),
			'unanswered_week' => $missed,
			'open_questions'  => (int) self::read( array( Interactions::class, 'open_gaps' ), array( self::GAP_DAYS ), 0 ),
			'waiting'         => (int) self::read( array( 'Nili\\Inbox', 'count' ), array(), 0 ),
			'findings'        => is_array( $report ) ? (array) ( $report['findings'] ?? array() ) : array(),
			'abilities'       => $abilities,
			'activity'        => (array) self::read( array( Activity::class, 'counts' ), array( self::WEEK_DAYS ), array() ),
			'top'             => (array) self::read( array( Interactions::class, 'top_questions' ), array( self::TOP_LIMIT, self::WEEK_DAYS ), array() ),
			'wanted'          => $shop ? (array) self::read( array( Activity::class, 'wanted' ), array( self::WEEK_DAYS, self::TOP_LIMIT ), array() ) : array(),
			'reach'           => (array) self::read( array( Reach::class, 'totals' ), array( self::WEEK_DAYS ), array() ),
			'problems'        => (array) self::read( array( Status_Check::class, 'detect' ), array( (array) self::read( array( Status_Check::class, 'gather' ), array( $now ), array() ) ), array() ),
			'logging'         => $logging,
			'suggestion'      => $logging ? self::read( array( Suggestions::class, 'current' ), array( $now ), null ) : null,
			'wins'            => $logging && $shop ? (array) self::read( array( Wins::class, 'recent' ), array( $now - self::WINS_DAYS * DAY_IN_SECONDS, self::WINS_LIMIT ), array() ) : array(),
		);
	}

	public static function complete( array $facts ) {
		$facts = array_merge(
			array(
				'now'             => 0,
				'ready'           => false,
				'learned'         => 0,
				'off'             => false,
				'allowance'       => 0,
				'used'            => 0,
				'today'           => 0,
				'daily_cap'       => 0,
				'last_answer'     => 0,
				'sales_amount'    => 0.0,
				'sales_orders'    => 0,
				'has_shop'        => false,
				'answered_week'   => 0,
				'unanswered_week' => 0,
				'open_questions'  => 0,
				'waiting'         => 0,
				'findings'        => array(),
				'abilities'       => array(),
				'activity'        => array(),
				'top'             => array(),
				'wanted'          => array(),
				'reach'           => array(),
				'problems'        => array(),
				'logging'         => true,
				'suggestion'      => null,
				'wins'            => array(),
			),
			$facts
		);

		$facts['suggestion'] = is_array( $facts['suggestion'] ) && ! empty( $facts['suggestion']['ability'] ) ? $facts['suggestion'] : null;

		foreach ( array( 'findings', 'abilities', 'activity', 'top', 'wanted', 'reach', 'problems', 'wins' ) as $list ) {
			$facts[ $list ] = is_array( $facts[ $list ] ) ? $facts[ $list ] : array();
		}

		foreach ( array( 'learned', 'allowance', 'used', 'today', 'daily_cap', 'last_answer', 'sales_orders', 'answered_week', 'unanswered_week', 'open_questions', 'waiting' ) as $number ) {
			$facts[ $number ] = max( 0, (int) $facts[ $number ] );
		}

		$facts['now']          = (int) $facts['now'] > 0 ? (int) $facts['now'] : time();
		$facts['sales_amount'] = max( 0.0, (float) $facts['sales_amount'] );

		return $facts;
	}

	public static function state( array $facts ) {
		$facts   = self::complete( $facts );
		$problem = self::problem( $facts );

		if ( $problem ) {
			return (string) ( $problem['state'] ?? $problem['id'] );
		}

		if ( ! $facts['ready'] || $facts['learned'] <= 0 ) {
			return 'setup';
		}

		if ( $facts['off'] ) {
			return 'off';
		}

		if ( self::month_used_up( $facts ) || self::day_used_up( $facts ) ) {
			return 'limit';
		}

		return 'on';
	}

	public static function status( array $facts ) {
		$facts   = self::complete( $facts );
		$state   = self::state( $facts );
		$last    = $facts['last_answer'];
		$problem = self::problem( $facts );

		if ( $problem ) {
			return self::status_shape(
				array_merge(
					array_intersect_key( $problem, self::STATUS_KEYS ),
					array(
						'state'       => $state,
						'label'       => (string) $problem['label'],
						'detail'      => (string) $problem['detail'],
						'last_answer' => $last,
					)
				)
			);
		}

		$fix = array();

		switch ( $state ) {
			case 'setup':
				$label  = __( 'Nili is not set up yet', 'nili-ai-shopping-assistant' );
				$detail = $facts['ready']
					? __( 'Nili has not read your store yet. Once it has, it can start answering shoppers.', 'nili-ai-shopping-assistant' )
					: __( 'Finish the setup so Nili can start answering shoppers.', 'nili-ai-shopping-assistant' );
				break;

			case 'off':
				$label  = __( 'Nili is switched off', 'nili-ai-shopping-assistant' );
				$detail = __( 'Shoppers do not see the assistant.', 'nili-ai-shopping-assistant' );
				break;

			case 'limit':
				$label  = __( 'Nili has stopped answering for now', 'nili-ai-shopping-assistant' );
				$detail = self::month_used_up( $facts )
					? __( 'All of the answers for this month are used.', 'nili-ai-shopping-assistant' )
					: __( 'The limit for today is reached. Nili answers again tomorrow.', 'nili-ai-shopping-assistant' );

				if ( ! self::month_used_up( $facts ) ) {
					$fix = array(
						'button' => __( 'Change the daily limit', 'nili-ai-shopping-assistant' ),
						'tab'    => 'overview',
						'focus'  => 'daily_cap_mode',
					);
				}
				break;

			default:
				$label  = __( 'Nili is on and answering', 'nili-ai-shopping-assistant' );
				$detail = self::last_answer_line( $facts );
				break;
		}

		return self::status_shape(
			array_merge(
				$fix,
				array(
					'state'       => $state,
					'label'       => $label,
					'detail'      => $detail,
					'last_answer' => $last,
				)
			)
		);
	}

	public static function status_shape( array $status ) {
		$shaped = array();

		foreach ( self::STATUS_KEYS as $key => $default ) {
			$value          = $status[ $key ] ?? $default;
			$shaped[ $key ] = is_bool( $default ) ? (bool) $value : ( is_int( $default ) ? (int) $value : (string) $value );
		}

		return $shaped;
	}

	public static function todo_item( array $item ) {
		$shaped = array();

		foreach ( self::TODO_KEYS as $key => $default ) {
			$value          = $item[ $key ] ?? $default;
			$shaped[ $key ] = is_bool( $default ) ? (bool) $value : (string) $value;
		}

		return $shaped;
	}

	public static function problem( array $facts ) {
		foreach ( (array) ( $facts['problems'] ?? array() ) as $problem ) {
			if ( is_array( $problem ) && ! empty( $problem['id'] ) && isset( $problem['label'], $problem['detail'] ) ) {
				return $problem;
			}
		}

		return null;
	}

	public static function todo( array $facts ) {
		$facts   = self::complete( $facts );
		$items   = array();
		$open    = $facts['open_questions'];
		$suggest = $facts['suggestion'] && class_exists( Suggestions::class ) ? Suggestions::item( $facts['suggestion'] ) : null;

		if ( $suggest ) {
			$items[] = $suggest;
		}

		if ( $facts['waiting'] > 0 ) {
			$items[] = array(
				'id'     => 'inbox',
				'icon'   => 'check',
				'text'   => sprintf(
					/* translators: %s: number of things waiting for the owner's approval. */
					_n( '%s thing is waiting for your yes.', '%s things are waiting for your yes.', $facts['waiting'], 'nili-ai-shopping-assistant' ),
					number_format_i18n( $facts['waiting'] )
				),
				'button' => '',
				'tab'    => 'overview',
			);
		}

		if ( $open > 0 ) {
			$items[] = array(
				'id'     => 'questions',
				'icon'   => 'question',
				'text'   => sprintf(
					/* translators: %s: number of shoppers. */
					_n( '%s shopper asked something Nili could not answer.', '%s shoppers asked something Nili could not answer.', $open, 'nili-ai-shopping-assistant' ),
					number_format_i18n( $open )
				),
				'button' => __( 'See the questions', 'nili-ai-shopping-assistant' ),
				'tab'    => 'questions',
			);
		}

		foreach ( self::worst_findings( $facts['findings'] ) as $finding ) {
			$items[] = array(
				'id'     => 'health-' . sanitize_key( (string) ( $finding['id'] ?? '' ) ),
				'icon'   => 'ruler',
				'text'   => wp_strip_all_tags( (string) $finding['title'] ),
				'button' => __( 'Show them', 'nili-ai-shopping-assistant' ),
				'tab'    => 'health',
			);
		}

		if ( ! $suggest && ! array_filter( $facts['abilities'] ) ) {
			$items[] = array(
				'id'     => 'abilities',
				'icon'   => 'cart',
				'text'   => __( 'Nili can do more for shoppers, such as adding products to the basket. These are switched off.', 'nili-ai-shopping-assistant' ),
				'button' => __( 'Review', 'nili-ai-shopping-assistant' ),
				'tab'    => 'abilities',
			);
		}

		if ( self::nearly_used( $facts ) ) {
			$items[] = array(
				'id'     => 'plan',
				'icon'   => 'gauge',
				'text'   => __( "You have used most of this month's answers.", 'nili-ai-shopping-assistant' ),
				'button' => __( 'See plans', 'nili-ai-shopping-assistant' ),
				'tab'    => 'overview',
			);
		}

		return array_slice( array_map( array( __CLASS__, 'todo_item' ), $items ), 0, self::TODO_LIMIT );
	}

	public static function top( array $rows ) {
		$top = array();

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$label = trim( wp_strip_all_tags( (string) ( $row['q'] ?? ( $row['label'] ?? '' ) ) ) );
			$count = (int) ( $row['hits'] ?? ( $row['count'] ?? 0 ) );

			if ( '' === $label || $count <= 0 ) {
				continue;
			}

			$label = mb_strtoupper( mb_substr( $label, 0, 1 ) ) . mb_substr( $label, 1 );

			$top[] = array(
				'label' => self::shorten( $label, self::TOP_LABEL_LENGTH ),
				'count' => $count,
			);
		}

		return array_slice( $top, 0, self::TOP_LIMIT );
	}

	public static function wanted( array $rows ) {
		$wanted = array();

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$label = trim( wp_strip_all_tags( (string) ( $row['label'] ?? '' ) ) );
			$count = (int) ( $row['count'] ?? 0 );

			if ( '' === $label || $count <= 0 ) {
				continue;
			}

			$wanted[] = array(
				'label' => self::shorten( $label, self::TOP_LABEL_LENGTH ),
				'store' => self::shorten( trim( wp_strip_all_tags( (string) ( $row['store'] ?? $label ) ) ), self::TOP_LABEL_LENGTH ),
				'count' => $count,
				'why'   => 'not_offered' === ( $row['why'] ?? '' ) ? 'not_offered' : 'sold_out',
			);
		}

		return array_slice( $wanted, 0, self::TOP_LIMIT );
	}

	public static function activity( array $counts ) {
		$activity = array();

		foreach ( array( 'basket_add', 'order_check', 'suggestion', 'handoff' ) as $kind ) {
			$activity[ $kind ] = max( 0, (int) ( $counts[ $kind ] ?? 0 ) );
		}

		return $activity;
	}

	public static function month_start( $now ) {
		$zone = function_exists( 'wp_timezone' ) ? wp_timezone() : new \DateTimeZone( 'UTC' );
		$date = ( new \DateTimeImmutable( '@' . (int) $now ) )->setTimezone( $zone );

		return $date->modify( 'first day of this month midnight' )->getTimestamp();
	}

	private static function results( array $facts ) {
		return array(
			'sales_amount'    => $facts['sales_amount'],
			'sales_orders'    => $facts['sales_orders'],
			'sales_html'      => self::money( $facts['sales_amount'] ),
			'has_shop'        => (bool) $facts['has_shop'],
			'answered_week'   => $facts['answered_week'],
			'unanswered_week' => $facts['unanswered_week'],
			'allowance'       => $facts['allowance'],
			'used'            => $facts['used'],
			'left'            => max( 0, $facts['allowance'] - $facts['used'] ),
		);
	}

	private static function money( $amount ) {
		if ( function_exists( 'wc_price' ) ) {
			return (string) wc_price( (float) $amount );
		}

		return (string) number_format_i18n( (float) $amount, 2 );
	}

	private static function last_answer_line( array $facts ) {
		if ( $facts['last_answer'] > 0 ) {
			return sprintf(
				/* translators: %s: a length of time, such as 4 minutes. */
				__( 'Last answer %s ago', 'nili-ai-shopping-assistant' ),
				human_time_diff( $facts['last_answer'], max( $facts['last_answer'], $facts['now'] ) )
			);
		}

		if ( $facts['today'] > 0 ) {
			return sprintf(
				/* translators: %s: number of questions. */
				_n( '%s question answered today', '%s questions answered today', $facts['today'], 'nili-ai-shopping-assistant' ),
				number_format_i18n( $facts['today'] )
			);
		}

		return __( 'Waiting for the first question from a shopper.', 'nili-ai-shopping-assistant' );
	}

	private static function worst_findings( array $findings ) {
		$worst = array();

		foreach ( $findings as $finding ) {
			if ( ! is_array( $finding ) || (int) ( $finding['count'] ?? 0 ) <= 0 || '' === trim( (string) ( $finding['title'] ?? '' ) ) ) {
				continue;
			}

			$worst[] = $finding;
		}

		return array_slice( $worst, 0, self::FINDING_LIMIT );
	}

	private static function month_used_up( array $facts ) {
		return $facts['allowance'] > 0 && $facts['used'] >= $facts['allowance'];
	}

	private static function day_used_up( array $facts ) {
		return $facts['daily_cap'] > 0 && $facts['today'] >= $facts['daily_cap'];
	}

	private static function nearly_used( array $facts ) {
		return $facts['allowance'] > 0 && $facts['used'] > $facts['allowance'] * self::NEARLY_USED;
	}

	private static function read( $callback, array $args, $fallback ) {
		if ( ! is_callable( $callback ) ) {
			return $fallback;
		}

		try {
			$value = call_user_func_array( $callback, $args );
		} catch ( \Throwable $e ) {
			return $fallback;
		}

		return null === $value ? $fallback : $value;
	}

	public static function shorten( $text, $max ) {
		$text = trim( (string) $text );

		if ( mb_strlen( $text ) <= $max ) {
			return $text;
		}

		$cut   = mb_substr( $text, 0, $max );
		$space = mb_strrpos( $cut, ' ' );

		if ( false !== $space && $space > $max / 2 ) {
			$cut = mb_substr( $cut, 0, $space );
		}

		return rtrim( $cut, " ,.;:" ) . "\u{2026}";
	}
}
