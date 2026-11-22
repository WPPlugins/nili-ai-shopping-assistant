<?php

namespace Nili;

use WP_Error;

defined( 'ABSPATH' ) || exit;

class Inbox {

	const LIMIT = 50;

	public static function sources() {
		$raw     = apply_filters( 'nili_inbox_sources', array() );
		$sources = array();

		foreach ( is_array( $raw ) ? $raw : array() as $key => $source ) {
			$key = sanitize_key( (string) $key );

			if ( '' === $key || ! is_array( $source ) || ! isset( $source['items'] ) || ! is_callable( $source['items'] ) ) {
				continue;
			}

			$sources[ $key ] = array(
				'label'   => isset( $source['label'] ) && is_scalar( $source['label'] ) ? (string) $source['label'] : $key,
				'items'   => $source['items'],
				'approve' => isset( $source['approve'] ) && is_callable( $source['approve'] ) ? $source['approve'] : null,
				'dismiss' => isset( $source['dismiss'] ) && is_callable( $source['dismiss'] ) ? $source['dismiss'] : null,
				'report'  => isset( $source['report'] ) && is_callable( $source['report'] ) ? $source['report'] : null,
			);
		}

		return $sources;
	}

	public static function items() {
		$items = array();

		foreach ( self::sources() as $key => $source ) {
			foreach ( self::source_items( $source ) as $item ) {
				$item['source'] = $key;
				$item['label']  = $source['label'];
				$items[]        = $item;
			}
		}

		usort(
			$items,
			static function ( $a, $b ) {
				return $b['created_at'] - $a['created_at'];
			}
		);

		return array_slice( $items, 0, self::LIMIT );
	}

	public static function counts() {
		$counts = array();

		foreach ( self::sources() as $key => $source ) {
			$counts[ $key ] = count( self::source_items( $source ) );
		}

		return $counts;
	}

	public static function count() {
		return (int) array_sum( self::counts() );
	}

	public static function approve( $source, $id ) {
		return self::decide( $source, $id, 'approve' );
	}

	public static function dismiss( $source, $id ) {
		return self::decide( $source, $id, 'dismiss' );
	}

	public static function report( $source ) {
		$sources = self::sources();
		$source  = sanitize_key( (string) $source );

		if ( ! isset( $sources[ $source ] ) || ! $sources[ $source ]['report'] ) {
			return '';
		}

		$report = call_user_func( $sources[ $source ]['report'] );

		return is_string( $report ) ? $report : '';
	}

	private static function decide( $source, $id, $verb ) {
		$sources = self::sources();
		$source  = sanitize_key( (string) $source );
		$id      = is_scalar( $id ) ? (string) $id : '';

		if ( ! isset( $sources[ $source ] ) || '' === $id || ! $sources[ $source ][ $verb ] ) {
			return self::gone();
		}

		$waiting = array_column( self::source_items( $sources[ $source ] ), 'id' );

		if ( ! in_array( $id, $waiting, true ) ) {
			return self::gone();
		}

		try {
			$result = call_user_func( $sources[ $source ][ $verb ], $id );
		} catch ( \Throwable $e ) {
			$result = null;
		}

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( true !== $result ) {
			return new WP_Error(
				'nili_inbox_failed',
				__( 'That did not go through. Please try again.', 'nili-ai-shopping-assistant' ),
				array( 'status' => 500 )
			);
		}

		return true;
	}

	private static function source_items( array $source ) {
		try {
			$raw = call_user_func( $source['items'] );
		} catch ( \Throwable $e ) {
			return array();
		}

		$items = array();

		foreach ( is_array( $raw ) ? $raw : array() as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['id'] ) || ! is_scalar( $item['id'] ) || '' === (string) $item['id'] ) {
				continue;
			}

			$items[] = array(
				'id'         => (string) $item['id'],
				'title'      => isset( $item['title'] ) && is_scalar( $item['title'] ) ? wp_strip_all_tags( (string) $item['title'] ) : '',
				'detail'     => isset( $item['detail'] ) && is_scalar( $item['detail'] ) ? wp_strip_all_tags( (string) $item['detail'] ) : '',
				'created_at' => isset( $item['created_at'] ) ? max( 0, (int) $item['created_at'] ) : 0,
			);
		}

		return $items;
	}

	private static function gone() {
		return new WP_Error(
			'nili_inbox_gone',
			__( 'That is no longer waiting. Reload the page to see what is.', 'nili-ai-shopping-assistant' ),
			array( 'status' => 404 )
		);
	}
}
