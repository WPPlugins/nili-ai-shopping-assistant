<?php

namespace Nili;

defined( 'ABSPATH' ) || exit;

class Activity {

	const KINDS = array( 'basket_add', 'order_check', 'suggestion', 'handoff', 'compare', 'stock_alert', 'return_request', 'order_change', 'draft' );

	const UNLABELLED = array( 'order_check', 'handoff' );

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
