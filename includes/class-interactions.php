<?php
/**
 * The record of what was asked and what was answered.
 *
 * @package Nili
 */

namespace Nili;

defined( 'ABSPATH' ) || exit;

/**
 * Writes and reads the interaction log.
 *
 * The feedback table only ever recorded a turn when a visitor clicked thumbs
 * up or down. That is a small and badly skewed sample, people rate when they
 * are annoyed, and three separate features were being built on top of it:
 * what shoppers asked for and could not get, which conversations led to a
 * sale, and an inbox for a human to pick up. All three were reading the
 * complaints and calling it the conversation.
 *
 * This lives on the merchant's server and nowhere else. The hosted service
 * records counts and a grounded flag; it does not receive question text, and
 * this table is the reason it does not need to.
 */
class Interactions {

	/**
	 * Stored in `grounded` when the search produced no figure to judge by.
	 *
	 * A shop whose provider cannot embed has keyword matching and nothing else,
	 * and keyword relevance does not tell an answered question from an
	 * unanswerable one. Rather than guess, those turns are marked and left out
	 * of the counts that a merchant makes decisions from.
	 *
	 * Two rather than null because the column is NOT NULL, and every report
	 * asks for `grounded = 0`, so this value excludes itself.
	 */
	const UNMEASURED = 2;

	const ORDER_META = '_nili_chat_sale';

	const ORDER_MAX_AGE = 7200;

	const UNSOLD = array( 'failed', 'cancelled', 'refunded', 'trash', 'checkout-draft' );

	/**
	 * @return void
	 */
	public static function register() {
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'sync_order' ), 10, 1 );
		add_action( 'woocommerce_order_partially_refunded', array( __CLASS__, 'sync_order' ), 10, 1 );
		add_action( 'woocommerce_trash_order', array( __CLASS__, 'sync_order' ), 10, 1 );
		add_action( 'woocommerce_untrash_order', array( __CLASS__, 'sync_order' ), 10, 1 );
		add_action( 'woocommerce_delete_order', array( __CLASS__, 'sync_order' ), 10, 1 );
	}

	/**
	 * Record one turn.
	 *
	 * Failures are swallowed deliberately. This is a log: if it cannot be
	 * written the shopper should still get their answer, and the merchant
	 * should not see an error about analytics while asking about a jacket.
	 *
	 * @param array $turn question, answer, grounded, page_url, session_id.
	 * @return int Row id, or 0.
	 */
	/**
	 * Answered, not answered, or no way to tell.
	 *
	 * The column is NOT NULL, and every report keys off `grounded = 0`, so a
	 * third value drops out of the miss counts on its own while the turn still
	 * counts as a question that was asked. Which is exactly the meaning wanted:
	 * this happened, and we are not going to pretend to know how it went.
	 *
	 * @param mixed $grounded true, false, or null for unmeasured.
	 * @return int
	 */
	private static function grounding_value( $grounded ) {
		if ( null === $grounded ) {
			return self::UNMEASURED;
		}

		return $grounded ? 1 : 0;
	}

	public static function record( array $turn ) {
		global $wpdb;

		if ( ! self::enabled() ) {
			return 0;
		}

		$ok = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Activator::table( 'interactions' ),
			array(
				'created_at'   => current_time( 'mysql', true ),
				'session_id'   => substr( preg_replace( '/[^a-zA-Z0-9]/', '', (string) ( $turn['session_id'] ?? '' ) ), 0, 32 ),
				'question'     => mb_substr( wp_strip_all_tags( (string) ( $turn['question'] ?? '' ) ), 0, 2000 ),
				'answer'       => mb_substr( wp_strip_all_tags( (string) ( $turn['answer'] ?? '' ) ), 0, 8000 ),
				'grounded'     => self::grounding_value( $turn['grounded'] ?? null ),
				'page_url'     => esc_url_raw( self::own_url( (string) ( $turn['page_url'] ?? '' ) ) ),
				'user_id'      => get_current_user_id(),
				'visitor_hash' => Security\Rate_Limiter::client_hash(),
			),
			array( '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%s' )
		);

		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Whether the merchant keeps conversation records at all.
	 *
	 * Retention of zero days is a deliberate "keep nothing" choice, and a
	 * merchant who has made it should not have a table quietly filling up.
	 *
	 * @return bool
	 */
	public static function enabled() {
		return (int) Settings::get( 'feedback_retention_days' ) > 0;
	}

	public static function shopper_key( array $row ) {
		$visitor = (string) ( $row['visitor_hash'] ?? '' );

		if ( '' !== $visitor ) {
			return 'v' . $visitor;
		}

		$session = (string) ( $row['session_id'] ?? '' );

		return '' !== $session ? 's' . $session : 'r' . (int) ( $row['id'] ?? 0 );
	}

	/**
	 * Attribute an order to the conversation that preceded it.
	 *
	 * Attribution is last-touch within a window, which is the honest thing to
	 * claim: it says this shopper was talking to the assistant shortly before
	 * they bought, not that the assistant caused the sale. Anything stronger
	 * would need an experiment, not a log.
	 *
	 * @param int    $order_id  Order.
	 * @param string $session   Chat session id carried by the browser.
	 * @param float  $revenue   Order total.
	 * @param int    $window    Seconds to look back.
	 * @param int    $until     Latest turn to count, as a timestamp.
	 * @param bool   $paid      Whether the order has been paid.
	 * @return int Rows attributed.
	 */
	public static function attribute( $order_id, $session, $revenue, $window = DAY_IN_SECONDS, $until = 0, $paid = true ) {
		global $wpdb;

		$session = substr( preg_replace( '/[^a-zA-Z0-9]/', '', (string) $session ), 0, 32 );

		if ( '' === $session || ! $order_id ) {
			return 0;
		}

		$since = gmdate( 'Y-m-d H:i:s', time() - (int) $window );
		$end   = gmdate( 'Y-m-d H:i:s', $until ? (int) $until : time() );
		$table = Activator::table( 'interactions' );

		return (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"UPDATE {$table} SET order_id = %d, revenue = %f, paid = %d WHERE session_id = %s AND created_at >= %s AND created_at <= %s AND order_id = 0", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $order_id,
				(float) $revenue,
				$paid ? 1 : 0,
				$session,
				$since,
				$end
			)
		);
	}

	/**
	 * @param int    $order_id Order number from the browser.
	 * @param string $key      Order key from the browser.
	 * @param string $session  Chat session id from the browser.
	 * @return int Rows attributed.
	 */
	public static function attribute_order( $order_id, $key, $session ) {
		if ( ! self::enabled() || ! function_exists( 'wc_get_order' ) || '' === (string) $key ) {
			return 0;
		}

		$order = wc_get_order( (int) $order_id );

		if ( ! $order instanceof \WC_Order || ! hash_equals( (string) $order->get_order_key(), (string) $key ) ) {
			return 0;
		}

		$placed = $order->get_date_created();

		if ( ! $placed || time() - $placed->getTimestamp() > self::ORDER_MAX_AGE ) {
			return 0;
		}

		if ( $order->get_meta( self::ORDER_META ) || $order->has_status( self::UNSOLD ) ) {
			return 0;
		}

		$saved = $order->get_date_modified();
		$rows  = self::attribute( $order->get_id(), $session, self::amount( $order ), DAY_IN_SECONDS, $saved ? $saved->getTimestamp() : 0, self::is_paid( $order ) );

		if ( $rows ) {
			$order->update_meta_data( self::ORDER_META, time() );
			$order->save_meta_data();
			Seo\Questions::forget();

			if ( self::is_paid( $order ) ) {
				self::paid_win( $order->get_id() );
			}
		}

		return $rows;
	}

	/**
	 * @param int $order_id Order.
	 * @return int Rows changed.
	 */
	public static function sync_order( $order_id ) {
		global $wpdb;

		if ( ! function_exists( 'wc_get_order' ) ) {
			return 0;
		}

		$order = wc_get_order( (int) $order_id );
		$table = Activator::table( 'interactions' );

		if ( $order instanceof \WC_Order ) {
			if ( ! $order->get_meta( self::ORDER_META ) ) {
				return 0;
			}

			$rows = (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
				$wpdb->prepare(
					"UPDATE {$table} SET paid = %d, revenue = %f WHERE order_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					self::is_paid( $order ) ? 1 : 0,
					self::amount( $order ),
					(int) $order_id
				)
			);

			if ( $rows && self::is_paid( $order ) ) {
				self::paid_win( (int) $order_id );
			}
		} else {
			$rows = (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
				$wpdb->prepare( "UPDATE {$table} SET paid = 0 WHERE order_id = %d", (int) $order_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			);
		}

		if ( $rows ) {
			Seo\Questions::forget();
		}

		return $rows;
	}

	private static function paid_win( $order_id ) {
		if ( ! class_exists( Wins::class ) ) {
			return;
		}

		try {
			Wins::note_paid( (int) $order_id );
		} catch ( \Throwable $e ) {
			return;
		}
	}

	/**
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	private static function is_paid( $order ) {
		return function_exists( 'wc_get_is_paid_statuses' ) && $order->has_status( wc_get_is_paid_statuses() );
	}

	/**
	 * @param \WC_Order $order Order.
	 * @return float
	 */
	private static function amount( $order ) {
		return max( 0, (float) $order->get_total() - (float) $order->get_total_refunded() );
	}

	/**
	 * @param int $from Timestamp.
	 * @param int $to   Timestamp.
	 * @return array Orders and their total.
	 */
	public static function sales( ...$args ) {
		return \Nili\Memo::remember( __METHOD__, $args, static function () use ( $args ) {
			return self::sales_fresh( ...$args );
		} );
	}

	private static function sales_fresh( $from, $to ) {
		global $wpdb;

		$table = Activator::table( 'interactions' );

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"SELECT COUNT(*) AS orders, COALESCE(SUM(amount), 0) AS revenue FROM (
					SELECT order_id, MAX(revenue) AS amount, MAX(created_at) AS last_turn FROM {$table}
					WHERE order_id > 0 AND paid = 1 GROUP BY order_id
				) AS per_order WHERE last_turn >= %s AND last_turn < %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				gmdate( 'Y-m-d H:i:s', (int) $from ),
				gmdate( 'Y-m-d H:i:s', (int) $to )
			),
			ARRAY_A
		);

		return array(
			'orders'  => (int) ( $row['orders'] ?? 0 ),
			'revenue' => (float) ( $row['revenue'] ?? 0 ),
		);
	}

	/**
	 * Keep an address only when it belongs to this site.
	 *
	 * @param string $url Address reported by the browser.
	 * @return string The address, or an empty string.
	 */
	public static function own_url( $url ) {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		$home = wp_parse_url( home_url( '/' ), PHP_URL_HOST );

		return is_string( $host ) && is_string( $home ) && 0 === strcasecmp( $host, $home ) ? $url : '';
	}

	/**
	 * Headline numbers for the merchant's dashboard.
	 *
	 * @param int $days Window.
	 * @return array
	 */
	public static function summary( ...$args ) {
		return \Nili\Memo::remember( __METHOD__, $args, static function () use ( $args ) {
			return self::summary_fresh( ...$args );
		} );
	}

	private static function summary_fresh( $days = 30 ) {
		global $wpdb;

		$table = Activator::table( 'interactions' );
		$from  = time() - ( (int) $days * DAY_IN_SECONDS );

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"SELECT COUNT(*) AS turns,
				        SUM(CASE WHEN grounded = 0 THEN 1 ELSE 0 END) AS unanswered,
				        COUNT(DISTINCT session_id) AS conversations
				 FROM {$table} WHERE created_at >= %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				gmdate( 'Y-m-d H:i:s', $from )
			),
			ARRAY_A
		);

		$sales = self::sales( $from, time() + 1 );

		return array(
			'turns'         => (int) ( $row['turns'] ?? 0 ),
			'unanswered'    => (int) ( $row['unanswered'] ?? 0 ),
			'conversations' => (int) ( $row['conversations'] ?? 0 ),
			'orders'        => $sales['orders'],
			'revenue'       => $sales['revenue'],
		);
	}

	/**
	 * Turns the assistant could not answer, newest first.
	 *
	 * @param int $limit Rows.
	 * @return array
	 */
	public static function unanswered( $limit = 40 ) {
		global $wpdb;

		$table = Activator::table( 'interactions' );

		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"SELECT id, created_at, question, page_url, handled FROM {$table}
				 WHERE grounded = 0 ORDER BY created_at DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $limit
			),
			ARRAY_A
		);
	}

	/**
	 * The questions asked most often.
	 *
	 * Grouped on the question text lowercased and stripped of trailing
	 * punctuation, which collapses "do you ship to canada" and "Do you ship to
	 * Canada?" into one row. It will not collapse a rephrasing, and it is not
	 * meant to: this is a frequency list a merchant reads, not a clustering
	 * problem, and pretending otherwise would need embeddings on every read.
	 *
	 * @param int $limit Rows.
	 * @param int $days  Window.
	 * @return array
	 */
	public static function top_questions( ...$args ) {
		return \Nili\Memo::remember( __METHOD__, $args, static function () use ( $args ) {
			return self::top_questions_fresh( ...$args );
		} );
	}

	private static function top_questions_fresh( $limit = 20, $days = 30 ) {
		global $wpdb;

		$table = Activator::table( 'interactions' );
		$since = gmdate( 'Y-m-d H:i:s', time() - ( (int) $days * DAY_IN_SECONDS ) );
		$limit = max( 1, (int) $limit );

		/*
		 * Grouped on the lowercased question, which every database does the same
		 * way. The trailing "?" is stripped and its variants merged in PHP below,
		 * not in SQL: MySQL spells that TRIM(TRAILING '?' FROM x) and SQLite spells
		 * it RTRIM(x, '?'), and each errors on the other's syntax. WordPress
		 * Playground runs on SQLite, so the MySQL form broke there outright.
		 *
		 * A few more rows than asked for are fetched so the merge still has the
		 * real leaders to work with after "tents" and "tents?" fold together.
		 */
		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"SELECT LOWER(question) AS q,
				        COUNT(*) AS hits,
				        SUM(CASE WHEN grounded = 0 THEN 1 ELSE 0 END) AS misses
				 FROM {$table}
				 WHERE created_at >= %s AND question <> ''
				 GROUP BY LOWER(question)
				 ORDER BY hits DESC, q ASC
				 LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$since,
				$limit * 3
			),
			ARRAY_A
		);

		$merged = array();

		foreach ( $rows as $row ) {
			$q = trim( rtrim( (string) $row['q'], '?' ) );

			if ( '' === $q ) {
				continue;
			}

			if ( ! isset( $merged[ $q ] ) ) {
				$merged[ $q ] = array(
					'q'      => $q,
					'hits'   => 0,
					'misses' => 0,
				);
			}

			$merged[ $q ]['hits']   += (int) $row['hits'];
			$merged[ $q ]['misses'] += (int) $row['misses'];
		}

		$merged = array_values( $merged );

		usort(
			$merged,
			static function ( $a, $b ) {
				return ( $b['hits'] <=> $a['hits'] ) ?: strcmp( $a['q'], $b['q'] );
			}
		);

		return array_slice( $merged, 0, $limit );
	}

	public static function recent( $limit = 20 ) {
		global $wpdb;

		$table = Activator::table( 'interactions' );

		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"SELECT id, created_at, question, grounded, page_url FROM {$table} WHERE question <> '' ORDER BY created_at DESC, id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				max( 1, (int) $limit )
			),
			ARRAY_A
		);
	}

	public static function local_day( $created_at, $zone = null ) {
		$zone = $zone instanceof \DateTimeZone ? $zone : ( function_exists( 'wp_timezone' ) ? wp_timezone() : new \DateTimeZone( 'UTC' ) );

		try {
			return ( new \DateTimeImmutable( (string) $created_at, new \DateTimeZone( 'UTC' ) ) )->setTimezone( $zone )->format( 'Y-m-d' );
		} catch ( \Exception $e ) {
			return '';
		}
	}

	public static function daily( $days = 14, $now = null, $zone = null ) {
		global $wpdb;

		$days  = max( 1, (int) $days );
		$now   = null === $now ? time() : (int) $now;
		$zone  = $zone instanceof \DateTimeZone ? $zone : ( function_exists( 'wp_timezone' ) ? wp_timezone() : new \DateTimeZone( 'UTC' ) );
		$table = Activator::table( 'interactions' );
		$today = ( new \DateTimeImmutable( '@' . $now ) )->setTimezone( $zone );
		$rows  = array();

		for ( $i = $days - 1; $i >= 0; $i-- ) {
			$rows[ $today->modify( '-' . $i . ' days' )->format( 'Y-m-d' ) ] = 0;
		}

		$times = (array) $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"SELECT created_at FROM {$table} WHERE created_at >= %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				gmdate( 'Y-m-d H:i:s', $now - ( ( $days + 1 ) * DAY_IN_SECONDS ) )
			)
		);

		foreach ( $times as $created_at ) {
			$day = self::local_day( $created_at, $zone );

			if ( isset( $rows[ $day ] ) ) {
				++$rows[ $day ];
			}
		}

		$out = array();

		foreach ( $rows as $day => $count ) {
			$out[] = array(
				'day'      => $day,
				'messages' => $count,
			);
		}

		return $out;
	}

	public static function last_at( ...$args ) {
		return \Nili\Memo::remember( __METHOD__, $args, static function () use ( $args ) {
			return self::last_at_fresh( ...$args );
		} );
	}

	private static function last_at_fresh() {
		global $wpdb;

		$table = Activator::table( 'interactions' );
		$last  = (string) $wpdb->get_var( "SELECT MAX(created_at) FROM {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return '' === $last ? 0 : (int) strtotime( $last . ' UTC' );
	}

	public static function open_gaps( $days = 30 ) {
		global $wpdb;

		$table = Activator::table( 'interactions' );

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE grounded = 0 AND handled = 0 AND created_at >= %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				gmdate( 'Y-m-d H:i:s', time() - ( max( 1, (int) $days ) * DAY_IN_SECONDS ) )
			)
		);
	}

	/**
	 * Mark an unanswered question as dealt with.
	 *
	 * @param int  $id   Row id.
	 * @param bool $done Whether it is handled.
	 * @return bool
	 */
	public static function mark_handled( $id, $done = true ) {
		global $wpdb;

		return (bool) $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Activator::table( 'interactions' ),
			array( 'handled' => $done ? 1 : 0 ),
			array( 'id' => (int) $id ),
			array( '%d' ),
			array( '%d' )
		);
	}

	/**
	 * @param array $ids  Row ids.
	 * @param bool  $done Whether they are handled.
	 * @return array Ids that changed.
	 */
	public static function mark_many( array $ids, $done = true ) {
		global $wpdb;

		$table   = Activator::table( 'interactions' );
		$ids     = array_values( array_filter( array_unique( array_map( 'absint', $ids ) ) ) );
		$changed = array();

		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$marks = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$found = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
				$wpdb->prepare(
					"SELECT id FROM {$table} WHERE grounded = 0 AND handled = %d AND id IN ({$marks})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					array_merge( array( $done ? 0 : 1 ), $chunk )
				)
			);

			$found = array_map( 'intval', (array) $found );

			if ( ! $found ) {
				continue;
			}

			$marks = implode( ',', array_fill( 0, count( $found ), '%d' ) );

			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
				$wpdb->prepare(
					"UPDATE {$table} SET handled = %d WHERE id IN ({$marks})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					array_merge( array( $done ? 1 : 0 ), $found )
				)
			);

			$changed = array_merge( $changed, $found );
		}

		return $changed;
	}

	public static function mark_same_handled( $question ) {
		global $wpdb;

		$question = trim( (string) $question );

		if ( '' === $question ) {
			return 0;
		}

		$table = Activator::table( 'interactions' );

		return (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"UPDATE {$table} SET handled = 1 WHERE grounded = 0 AND handled = 0 AND LOWER(TRIM(question)) = LOWER(%s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$question
			)
		);
	}

	public static function purge_expired() {
		global $wpdb;

		$days  = max( 0, (int) Settings::get( 'feedback_retention_days' ) );
		$table = Activator::table( 'interactions' );

		if ( 0 === $days ) {
			return (int) $wpdb->query( "DELETE FROM {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		return (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE created_at < %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) )
			)
		);
	}
}
