<?php
/**
 * @package Nili
 */

namespace Nili;

defined( 'ABSPATH' ) || exit;

class Reach {

	const SAMPLE = 10;

	const KINDS = array( 'view', 'open' );

	const KEEP_DAYS = 90;

	const PER_HOUR = array(
		'view' => 6,
		'open' => 10,
	);

	public static function weight( $kind ) {
		return 'view' === $kind ? self::SAMPLE : 1;
	}

	public static function add( $kind ) {
		global $wpdb;

		if ( ! is_string( $kind ) || ! in_array( $kind, self::KINDS, true ) ) {
			return false;
		}

		$table = Activator::table( 'reach' );

		try {
			$ok = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"INSERT INTO {$table} (day, kind, hits) VALUES (%s, %s, %d) ON DUPLICATE KEY UPDATE hits = hits + VALUES(hits)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					self::today(),
					$kind,
					self::weight( $kind )
				)
			);
		} catch ( \Throwable $e ) {
			return false;
		}

		return false !== $ok;
	}

	public static function totals( ...$args ) {
		return Memo::remember( __METHOD__, $args, static function () use ( $args ) {
			return self::totals_fresh( ...$args );
		} );
	}

	private static function totals_fresh( $days = 7 ) {
		global $wpdb;

		$totals = array_fill_keys( self::KINDS, 0 );
		$table  = Activator::table( 'reach' );

		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT kind, SUM(hits) AS hits FROM {$table} WHERE day > %s GROUP BY kind", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				self::today( time() - max( 1, (int) $days ) * DAY_IN_SECONDS )
			),
			ARRAY_A
		);

		foreach ( $rows as $row ) {
			$kind = (string) ( $row['kind'] ?? '' );

			if ( isset( $totals[ $kind ] ) ) {
				$totals[ $kind ] = max( 0, (int) ( $row['hits'] ?? 0 ) );
			}
		}

		return self::shape( $totals );
	}

	public static function shape( array $totals ) {
		$views = max( 0, (int) ( $totals['view'] ?? 0 ) );
		$opens = max( 0, (int) ( $totals['open'] ?? 0 ) );

		return array(
			'views' => max( $views, $opens ),
			'opens' => $opens,
		);
	}

	public static function purge_expired() {
		global $wpdb;

		$table = Activator::table( 'reach' );

		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE day < %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				self::today( time() - self::KEEP_DAYS * DAY_IN_SECONDS )
			)
		);
	}

	private static function today( $at = null ) {
		$zone = function_exists( 'wp_timezone' ) ? wp_timezone() : new \DateTimeZone( 'UTC' );

		return ( new \DateTimeImmutable( '@' . (int) ( null === $at ? time() : $at ) ) )->setTimezone( $zone )->format( 'Y-m-d' );
	}
}
