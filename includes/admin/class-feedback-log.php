<?php
/**
 * Reads the visitor feedback table.
 *
 * @package Nili
 */

namespace Nili\Admin;

use Nili\Activator;
use Nili\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Query helpers for the feedback screen.
 */
class Feedback_Log {

	/**
	 * Recent feedback entries.
	 *
	 * @param int    $limit  Rows to return.
	 * @param string $filter all|up|down.
	 * @return array
	 */
	public static function recent( $limit = 50, $filter = 'all' ) {
		global $wpdb;

		$table = Activator::table( 'feedback' );
		$limit = max( 1, min( 200, (int) $limit ) );

		if ( 'up' === $filter || 'down' === $filter ) {
			return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
				$wpdb->prepare(
					"SELECT * FROM {$table} WHERE rating = %d ORDER BY created_at DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					'up' === $filter ? 1 : -1,
					$limit
				),
				ARRAY_A
			);
		}

		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"SELECT * FROM {$table} ORDER BY created_at DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$limit
			),
			ARRAY_A
		);
	}

	/**
	 * Thumbs up and down totals.
	 *
	 * @return array{up:int,down:int}
	 */
	/**
	 * Delete feedback older than the configured retention period.
	 *
	 * Feedback rows carry what a shopper typed and what they were told. That is
	 * the merchant's data on the merchant's server, which is where it belongs,
	 * but keeping it forever is a liability rather than an asset, and under GDPR
	 * an indefinite retention period is not a retention period at all.
	 *
	 * Zero days means keep everything, which stays available for anyone who has
	 * a reason to and knows they are choosing it.
	 *
	 * @return int Rows removed.
	 */
	public static function purge_expired() {
		global $wpdb;

		$days = (int) Settings::get( 'feedback_retention_days' );

		if ( $days <= 0 ) {
			return 0;
		}

		$table  = Activator::table( 'feedback' );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) );

		$removed = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE created_at < %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$cutoff
			)
		);

		return (int) $removed;
	}

	public static function totals() {
		global $wpdb;

		$table = Activator::table( 'feedback' );

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			"SELECT rating, COUNT(*) AS total FROM {$table} GROUP BY rating",
			ARRAY_A
		);

		$totals = array(
			'up'   => 0,
			'down' => 0,
		);

		foreach ( (array) $rows as $row ) {
			if ( (int) $row['rating'] > 0 ) {
				$totals['up'] = (int) $row['total'];
			} elseif ( (int) $row['rating'] < 0 ) {
				$totals['down'] = (int) $row['total'];
			}
		}

		return $totals;
	}
}
