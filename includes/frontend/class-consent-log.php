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

	const DROPPED_OPTION = 'nili_consent_dropped';

	const EXPORT_BATCH = 2000;

	/**
	 * @var array<string>
	 */
	const METHODS = array( 'accept', 'reject', 'custom', 'opt_out' );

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
	 * @param array  $answer     Category name => bool.
	 * @param string $page_url   Where the visitor answered.
	 * @param string $consent_id The id kept in the visitor's cookie.
	 * @param string $method     How the answer was given.
	 * @return bool
	 */
	public static function record( array $answer, $page_url = '', $consent_id = '', $method = '' ) {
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

		$refused = array_values( array_intersect( (array) ( $answer['s'] ?? array() ), array_keys( Consent_Services::all() ) ) );

		if ( $refused ) {
			$clean['s'] = $refused;
		}

		$written = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table(),
			array(
				'created_at'     => current_time( 'mysql', true ),
				'visitor_hash'   => Rate_Limiter::client_hash(),
				'answer'         => wp_json_encode( $clean ),
				'policy_version' => Consent::VERSION + Consent::revision(),
				'page_url'       => self::path_only( $page_url ),
				'consent_id'     => self::clean_id( $consent_id ),
				'method'         => in_array( $method, self::METHODS, true ) ? $method : '',
			),
			array( '%s', '%s', '%s', '%d', '%s', '%s', '%s' )
		);

		return (bool) $written;
	}

	/**
	 * @param string $url Page address.
	 * @return string
	 */
	public static function path_only( $url ) {
		$path = mb_substr( sanitize_text_field( (string) strtok( (string) $url, '?#' ) ), 0, 255 );

		return 1 === preg_match( '#^/(?!/)#', $path ) ? $path : '';
	}

	/**
	 * @param string $value Stored text.
	 * @return string One quoted spreadsheet cell.
	 */
	public static function csv_cell( $value ) {
		$value = (string) $value;

		if ( 1 === preg_match( '/^[\x00-\x20]*[=+\-@\x{FF1D}\x{FF0B}\x{FF0D}\x{FF20}]|^[\t\r\n]/u', $value ) ) {
			$value = "'" . $value;
		}

		return '"' . str_replace( '"', '""', $value ) . '"';
	}

	/**
	 * @param string $id Consent id.
	 * @return string
	 */
	public static function clean_id( $id ) {
		$id = (string) $id;

		return 1 === preg_match( '/^[a-f0-9]{32}$/', $id ) ? $id : '';
	}

	/**
	 * @return void
	 */
	public static function note_dropped() {
		update_option( self::DROPPED_OPTION, self::dropped() + 1, false );
	}

	/**
	 * @return int
	 */
	public static function dropped() {
		return (int) get_option( self::DROPPED_OPTION, 0 );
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
	 * @param string        $from First day to include, Y-m-d, or empty.
	 * @param string        $to   Last day to include, Y-m-d, or empty.
	 * @param callable|null $sink Receives each piece of the file; without one the file is returned.
	 * @return string
	 */
	public static function export_csv( $from = '', $to = '', $sink = null ) {
		global $wpdb;

		$table = self::table();
		$where = array( 'id < %d' );
		$args  = array();

		if ( self::is_day( $from ) ) {
			$where[] = 'created_at >= %s';
			$args[]  = $from . ' 00:00:00';
		}

		if ( self::is_day( $to ) ) {
			$where[] = 'created_at <= %s';
			$args[]  = $to . ' 23:59:59';
		}

		$out   = '';
		$after = PHP_INT_MAX;
		$emit  = static function ( $piece ) use ( &$out, $sink ) {
			if ( $sink ) {
				call_user_func( $sink, $piece );
			} else {
				$out .= $piece;
			}
		};

		$emit( "date_utc,visitor_hash,answer,policy_version,page_url,consent_id,method\n" );

		$sql = "SELECT id, created_at, visitor_hash, answer, policy_version, page_url, consent_id, method FROM {$table} WHERE " . implode( ' AND ', $where ) . ' ORDER BY id DESC LIMIT %d';

		do {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
				$wpdb->prepare( $sql, array_merge( array( $after ), $args, array( self::EXPORT_BATCH ) ) ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				ARRAY_A
			);

			$piece = '';

			foreach ( (array) $rows as $row ) {
				$after  = (int) $row['id'];
				$piece .= sprintf(
					"%s,%s,%s,%d,%s,%s,%s\n",
					self::csv_cell( $row['created_at'] ),
					self::csv_cell( $row['visitor_hash'] ),
					self::csv_cell( $row['answer'] ),
					(int) $row['policy_version'],
					self::csv_cell( $row['page_url'] ),
					self::csv_cell( $row['consent_id'] ),
					self::csv_cell( $row['method'] )
				);
			}

			if ( '' !== $piece ) {
				$emit( $piece );
			}
		} while ( is_array( $rows ) && count( $rows ) === self::EXPORT_BATCH );

		return $out;
	}

	/**
	 * @param string $day Value to check.
	 * @return bool
	 */
	public static function is_day( $day ) {
		return 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $day );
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
