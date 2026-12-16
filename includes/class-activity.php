<?php

namespace Nili;

defined( 'ABSPATH' ) || exit;

class Activity {

	const KINDS = array( 'basket_add', 'order_check', 'suggestion', 'handoff', 'compare', 'stock_alert', 'return_request', 'order_change', 'draft', 'not_offered', 'sold_out', 'search_help' );

	const WANTED = array( 'not_offered', 'sold_out', 'stock_alert' );

	const UNLABELLED = array( 'order_check', 'handoff', 'search_help' );

	const KEEP_DAYS = 30;

	const LABEL_LENGTH = 190;

	public static function record( $kind, $label = '' ) {
		global $wpdb;

		if ( ! is_string( $kind ) || ! in_array( $kind, self::KINDS, true ) ) {
			return false;
		}

		try {
			$ok = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				Activator::table( 'activity' ),
				array(
					'created_at' => current_time( 'mysql', true ),
					'kind'       => $kind,
					'label'      => self::clean_label( $kind, $label ),
				),
				array( '%s', '%s', '%s' )
			);
		} catch ( \Throwable $e ) {
			return false;
		}

		return (bool) $ok;
	}

	public static function clean_label( $kind, $label ) {
		if ( in_array( $kind, self::UNLABELLED, true ) || ! is_scalar( $label ) ) {
			return '';
		}

		$label = html_entity_decode( (string) $label, ENT_QUOTES, 'UTF-8' );
		$label = sanitize_text_field( wp_strip_all_tags( $label ) );

		return mb_substr( $label, 0, self::LABEL_LENGTH );
	}

	public static function counts( ...$args ) {
		return \Nili\Memo::remember( __METHOD__, $args, static function () use ( $args ) {
			return self::counts_fresh( ...$args );
		} );
	}

	private static function counts_fresh( $days = 7 ) {
		global $wpdb;

		$counts = array_fill_keys( self::KINDS, 0 );
		$table  = Activator::table( 'activity' );

		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"SELECT kind, COUNT(*) AS hits FROM {$table} WHERE created_at >= %s GROUP BY kind", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				gmdate( 'Y-m-d H:i:s', time() - ( max( 1, (int) $days ) * DAY_IN_SECONDS ) )
			),
			ARRAY_A
		);

		foreach ( $rows as $row ) {
			$kind = (string) ( $row['kind'] ?? '' );

			if ( isset( $counts[ $kind ] ) ) {
				$counts[ $kind ] = (int) ( $row['hits'] ?? 0 );
			}
		}

		return $counts;
	}

	public static function wanted( ...$args ) {
		return \Nili\Memo::remember( __METHOD__, $args, static function () use ( $args ) {
			return self::wanted_fresh( ...$args );
		} );
	}

	private static function wanted_fresh( $days = 7, $limit = 4 ) {
		global $wpdb;

		$table = Activator::table( 'activity' );
		$kinds = implode( ',', array_fill( 0, count( self::WANTED ), '%s' ) );

		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"SELECT kind, label, COUNT(*) AS hits FROM {$table} WHERE created_at >= %s AND label <> '' AND kind IN ({$kinds}) GROUP BY kind, label ORDER BY hits DESC, MAX(created_at) DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				array_merge(
					array( gmdate( 'Y-m-d H:i:s', time() - ( max( 1, (int) $days ) * DAY_IN_SECONDS ) ) ),
					self::WANTED,
					array( max( 1, (int) $limit ) )
				)
			),
			ARRAY_A
		);

		return self::wanted_rows( $rows );
	}

	public static function wanted_rows( array $rows ) {
		$wanted = array();

		foreach ( $rows as $row ) {
			$kind  = (string) ( $row['kind'] ?? '' );
			$label = trim( (string) ( $row['label'] ?? '' ) );
			$hits  = (int) ( $row['hits'] ?? 0 );

			if ( '' === $label || $hits <= 0 || ! in_array( $kind, self::WANTED, true ) ) {
				continue;
			}

			$wanted[] = array(
				'label' => $label,
				'store' => 'not_offered' === $kind ? self::store_words( $label ) : $label,
				'count' => $hits,
				'why'   => 'not_offered' === $kind ? 'not_offered' : 'sold_out',
			);
		}

		return $wanted;
	}

	public static function asked_value( $asked ) {
		$asked = trim( preg_replace( '/\s+/u', ' ', (string) $asked ) );

		return preg_match( '/^[\p{L}\p{N} .\/-]{1,24}$/u', $asked ) && ! preg_match( '/[a-z0-9-]+\.[a-z]{2,}/i', $asked ) ? $asked : '';
	}

	public static function store_words( $label ) {
		$label = (string) $label;
		$cut   = strrpos( $label, ': ' );

		return false === $cut ? $label : substr( $label, 0, $cut );
	}

	public static function recent( $limit = 50 ) {
		global $wpdb;

		$table = Activator::table( 'activity' );

		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"SELECT created_at, kind, label FROM {$table} ORDER BY created_at DESC, id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				max( 1, min( 500, (int) $limit ) )
			),
			ARRAY_A
		);

		$recent = array();

		foreach ( $rows as $row ) {
			$recent[] = array(
				'at'    => (int) strtotime( (string) $row['created_at'] . ' UTC' ),
				'kind'  => (string) $row['kind'],
				'label' => (string) $row['label'],
			);
		}

		return $recent;
	}

	public static function purge_expired() {
		global $wpdb;

		$table = Activator::table( 'activity' );

		return (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE created_at < %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				gmdate( 'Y-m-d H:i:s', time() - ( self::KEEP_DAYS * DAY_IN_SECONDS ) )
			)
		);
	}
}
