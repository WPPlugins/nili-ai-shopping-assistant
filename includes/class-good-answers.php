<?php
/**
 * @package Nili
 */

namespace Nili;

defined( 'ABSPATH' ) || exit;

class Good_Answers {

	const OPTION = 'nili_good_answers';

	const THRESHOLD = 20;

	public static function count() {
		$stored = get_option( self::OPTION, null );

		if ( null !== $stored && false !== $stored ) {
			return (int) $stored;
		}

		$count = min( self::THRESHOLD, self::from_history() );
		update_option( self::OPTION, $count, false );

		return $count;
	}

	public static function reached() {
		return self::count() >= self::THRESHOLD;
	}

	public static function record( $grounded ) {
		if ( true !== $grounded || current_user_can( 'manage_options' ) ) {
			return;
		}

		$count = self::count();

		if ( $count >= self::THRESHOLD ) {
			return;
		}

		update_option( self::OPTION, $count + 1, false );
	}

	public static function forget() {
		if ( current_user_can( 'manage_options' ) ) {
			return;
		}

		$count = self::count();

		if ( $count <= 0 || $count >= self::THRESHOLD ) {
			return;
		}

		update_option( self::OPTION, $count - 1, false );
	}

	private static function from_history() {
		global $wpdb;

		$admins = get_users(
			array(
				'capability' => 'manage_options',
				'fields'     => 'ID',
			)
		);
		$admins = array_map( 'intval', (array) $admins );
		$admins = $admins ? $admins : array( 0 );

		$interactions = Activator::table( 'interactions' );
		$feedback     = Activator::table( 'feedback' );
		$placeholders = implode( ',', array_fill( 0, count( $admins ), '%d' ) );

		$good = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$interactions} WHERE grounded = 1 AND user_id NOT IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$admins
			)
		);

		$bad = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$feedback} WHERE rating < 0" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return max( 0, $good - $bad );
	}
}
