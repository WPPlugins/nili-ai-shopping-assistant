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
				'created_at' => current_time( 'mysql', true ),
				'session_id' => substr( preg_replace( '/[^a-zA-Z0-9]/', '', (string) ( $turn['session_id'] ?? '' ) ), 0, 32 ),
				'question'   => mb_substr( wp_strip_all_tags( (string) ( $turn['question'] ?? '' ) ), 0, 2000 ),
				'answer'     => mb_substr( wp_strip_all_tags( (string) ( $turn['answer'] ?? '' ) ), 0, 8000 ),
				'grounded'   => self::grounding_value( $turn['grounded'] ?? null ),
				'page_url'   => esc_url_raw( (string) ( $turn['page_url'] ?? '' ) ),
				'user_id'    => get_current_user_id(),
			),
			array( '%s', '%s', '%s', '%s', '%d', '%s', '%d' )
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
	 * @return int Rows attributed.
	 */
	public static function attribute( $order_id, $session, $revenue, $window = DAY_IN_SECONDS ) {
		global $wpdb;

		$session = substr( preg_replace( '/[^a-zA-Z0-9]/', '', (string) $session ), 0, 32 );

		if ( '' === $session || ! $order_id ) {
			return 0;
		}

		$since = gmdate( 'Y-m-d H:i:s', time() - (int) $window );
		$table = Activator::table( 'interactions' );

		return (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"UPDATE {$table} SET order_id = %d, revenue = %f WHERE session_id = %s AND created_at >= %s AND order_id = 0", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $order_id,
				(float) $revenue,
				$session,
				$since
			)
		);
	}

	/**
	 * Headline numbers for the merchant's dashboard.
	 *
	 * @param int $days Window.
	 * @return array
	 */
	public static function summary( $days = 30 ) {
		global $wpdb;

		$table = Activator::table( 'interactions' );
		$since = gmdate( 'Y-m-d H:i:s', time() - ( (int) $days * DAY_IN_SECONDS ) );

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"SELECT COUNT(*) AS turns,
				        SUM(CASE WHEN grounded = 0 THEN 1 ELSE 0 END) AS unanswered,
				        COUNT(DISTINCT session_id) AS conversations,
				        COUNT(DISTINCT CASE WHEN order_id > 0 THEN order_id END) AS orders,
				        COALESCE(SUM(CASE WHEN order_id > 0 THEN revenue ELSE 0 END), 0) AS revenue
				 FROM {$table} WHERE created_at >= %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$since
			),
			ARRAY_A
		);

		/*
		 * Revenue is summed per attributed row, so a conversation of six turns
		 * before one order would count that order six times. Divide it back out
		 * by counting each order once.
		 */
		$orders  = (int) ( $row['orders'] ?? 0 );
		$revenue = 0.0;

		if ( $orders ) {
			$revenue = (float) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
				$wpdb->prepare(
					"SELECT COALESCE(SUM(r), 0) FROM (
						SELECT MAX(revenue) AS r FROM {$table}
						WHERE created_at >= %s AND order_id > 0 GROUP BY order_id
					) AS per_order", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$since
				)
			);
		}

		return array(
			'turns'         => (int) ( $row['turns'] ?? 0 ),
			'unanswered'    => (int) ( $row['unanswered'] ?? 0 ),
			'conversations' => (int) ( $row['conversations'] ?? 0 ),
			'orders'        => $orders,
			'revenue'       => $revenue,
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
	public static function top_questions( $limit = 20, $days = 30 ) {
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
	 * Delete records past the retention period.
	 *
	 * @return int Rows removed.
	 */
	public static function purge_expired() {
		global $wpdb;

		$days = (int) Settings::get( 'feedback_retention_days' );

		if ( $days <= 0 ) {
			return 0;
		}

		$table = Activator::table( 'interactions' );

		return (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE created_at < %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) )
			)
		);
	}
}
