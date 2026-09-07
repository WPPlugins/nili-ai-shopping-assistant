<?php
/**
 * The record that consent was actually given.
 *
 * The question a regulator asks is not "do you have a banner" but "show me that
 * this visitor agreed, and to what". A notice that keeps no record cannot answer
 * it, which is why every paid consent tool stores one and why this is part of
 * the feature rather than an extra.
 *
 * It is deliberately thin. This is a privacy tool, and over-collecting here
 * would be its own kind of failure, so there is no name, no address, no user
 * agent, and the IP is salted and hashed exactly as the rate limiter does it.
 * That is enough to show two answers came from the same visitor and useless for
 * identifying who they are, which is the correct trade for a proof-of-consent
 * record.
 *
 * @package Nili
 */

namespace Nili\Frontend;

use Nili\Security\Rate_Limiter;
use Nili\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Stores and prunes proof of consent.
 */
class Consent_Log {

	/**
	 * How long a record is kept unless the merchant says otherwise.
	 *
	 * Longer than the consent itself, on purpose: proof has to outlive the thing
	 * it proves, or a complaint arriving after the cookie expired has nothing
	 * behind it.
	 */
	const DEFAULT_MONTHS = 24;

	/**
	 * The table.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;

		return $wpdb->prefix . 'nili_consent_log';
	}

	/**
	 * Whether records are being kept.
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		return Consent::is_enabled() && (bool) Settings::get( 'cookie_log_consent' );
	}

	/**
	 * Record one answer.
	 *
	 * @param array  $answer   Category name => bool.
	 * @param string $page_url Where the visitor answered.
	 * @return bool
	 */
	public static function record( array $answer, $page_url = '' ) {
		global $wpdb;

		if ( ! self::is_enabled() ) {
			return false;
		}

		$clean = array();

		// Only categories we actually asked about, so a forged payload cannot
		// write arbitrary keys into the record.
		foreach ( array_keys( Consent::categories() ) as $name ) {
			$clean[ $name ] = ! empty( $answer[ $name ] );
		}

		$written = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table(),
			array(
				'created_at'     => current_time( 'mysql', true ),
				'visitor_hash'   => Rate_Limiter::client_hash(),
				'answer'         => wp_json_encode( $clean ),
				'policy_version' => Consent::VERSION,
				'page_url'       => esc_url_raw( $page_url ),
			),
			array( '%s', '%s', '%s', '%d', '%s' )
		);

		return (bool) $written;
	}

	/**
	 * How many records are held, and the span they cover.
	 *
	 * @return array{total:int,oldest:string,newest:string}
	 */
	public static function summary() {
		global $wpdb;

		$table = self::table();

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			"SELECT COUNT(*) AS total, MIN(created_at) AS oldest, MAX(created_at) AS newest FROM {$table}",
			ARRAY_A
		);

		return array(
			'total'  => isset( $row['total'] ) ? (int) $row['total'] : 0,
			'oldest' => isset( $row['oldest'] ) ? (string) $row['oldest'] : '',
			'newest' => isset( $row['newest'] ) ? (string) $row['newest'] : '',
		);
	}

	/**
	 * Every record, as CSV.
	 *
	 * Exported rather than shown as a table: the only time anyone reads this is
	 * when they have been asked for it, and what they need is a file to hand
	 * over, not a screen to scroll.
	 *
	 * @param int $limit Most recent first.
	 * @return string
	 */
	public static function export_csv( $limit = 10000 ) {
		global $wpdb;

		$table = self::table();

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare( "SELECT created_at, visitor_hash, answer, policy_version, page_url FROM {$table} ORDER BY id DESC LIMIT %d", max( 1, (int) $limit ) ),
			ARRAY_A
		);

		$out = "date_utc,visitor_hash,answer,policy_version,page_url\n";

		foreach ( (array) $rows as $row ) {
			$out .= sprintf(
				"%s,%s,\"%s\",%d,\"%s\"\n",
				$row['created_at'],
				$row['visitor_hash'],
				str_replace( '"', '""', (string) $row['answer'] ),
				(int) $row['policy_version'],
				str_replace( '"', '""', (string) $row['page_url'] )
			);
		}

		return $out;
	}

	/**
	 * Drop records past their retention.
	 *
	 * Keeping proof forever is its own compliance problem: the record is
	 * personal data, and "we kept it in case" is not a lawful basis.
	 *
	 * @return int Rows removed.
	 */
	public static function prune() {
		global $wpdb;

		$months = (int) apply_filters( 'nili_consent_log_months', self::DEFAULT_MONTHS );

		if ( $months <= 0 ) {
			return 0;
		}

		$table  = self::table();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $months * 30 * DAY_IN_SECONDS ) );

		return (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s", $cutoff )
		);
	}
}
