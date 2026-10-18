<?php
/**
 * Spend and abuse controls.
 *
 * @package Nili
 */

namespace Nili\Security;

use Nili\Activator;
use Nili\Settings;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Two limits, because they protect against different things.
 *
 * The per-IP window stops one visitor monopolising the assistant. The daily cap
 * is the one that matters commercially: it bounds what a bad day can cost the
 * store owner, whose own key is paying for every answer.
 */
class Rate_Limiter {

	/**
	 * Check every gate before a request is allowed to reach the provider.
	 *
	 * @return true|WP_Error
	 */
	public static function check() {
		if ( Settings::get( 'kill_switch' ) ) {
			return new WP_Error(
				'nili_disabled',
				__( 'The assistant is currently switched off.', 'nili-ai-shopping-assistant' ),
				array( 'status' => 503 )
			);
		}

		$daily = self::check_daily_cap();
		if ( is_wp_error( $daily ) ) {
			return $daily;
		}

		$per_ip_day = self::check_daily_per_ip();
		if ( is_wp_error( $per_ip_day ) ) {
			return $per_ip_day;
		}

		return self::check_per_ip();
	}

	/**
	 * Cap how much of the store-wide day one visitor may consume.
	 *
	 * The daily cap is store-wide, so without this one scripted caller could
	 * exhaust it and leave real shoppers with no assistant. Keyed on the same
	 * salted IP hash as the per-minute window, so clearing storage or fetching a
	 * new session does not reset it.
	 *
	 * @return true|WP_Error
	 */
	private static function check_daily_per_ip() {
		$limit = (int) Settings::get( 'rate_limit_daily_per_ip' );
		if ( $limit <= 0 ) {
			return true;
		}

		$key   = 'nili_rld_' . gmdate( 'Ymd' ) . '_' . self::client_hash();
		$count = (int) get_transient( $key );

		if ( $count >= $limit ) {
			return new WP_Error(
				'nili_ip_daily',
				__( 'You have reached today\'s limit for the assistant. Please try again tomorrow.', 'nili-ai-shopping-assistant' ),
				array( 'status' => 429 )
			);
		}

		set_transient( $key, $count + 1, DAY_IN_SECONDS );

		return true;
	}

	/**
	 * Enforce the per-visitor window.
	 *
	 * @return true|WP_Error
	 */
	private static function check_per_ip() {
		$limit = (int) Settings::get( 'rate_limit_messages' );
		if ( $limit <= 0 ) {
			return true;
		}

		$window = max( 30, (int) Settings::get( 'rate_limit_window' ) );
		$key    = 'nili_rl_' . self::client_hash();
		$count  = (int) get_transient( $key );

		if ( $count >= $limit ) {
			return new WP_Error(
				'nili_too_many',
				__( 'You have sent a lot of messages just now. Please wait a moment before asking again.', 'nili-ai-shopping-assistant' ),
				array( 'status' => 429 )
			);
		}

		// Re-setting the transient extends the window from the latest message,
		// which is the behaviour that actually slows a burst down.
		set_transient( $key, $count + 1, $window );

		return true;
	}

	/**
	 * Throttle a cheap public write that is not an AI answer.
	 *
	 * Deliberately separate from check(). That one also enforces the kill
	 * switch and the daily answer cap, which are about spending money on a
	 * model. Recording that a visitor answered the cookie notice costs nothing
	 * and is a compliance record, so it must keep working on a day the
	 * assistant has been switched off or has spent its budget. Equally it gets
	 * its own bucket, so a flood of consent writes cannot use up the allowance
	 * a real shopper needs to ask a question.
	 *
	 * @param string $bucket Name for this kind of write.
	 * @param int    $limit  Writes allowed per window.
	 * @param int    $window Seconds.
	 * @return true|WP_Error
	 */
	public static function check_public_write( $bucket, $limit = 20, $window = 60 ) {
		$limit = (int) $limit;

		if ( $limit <= 0 ) {
			return true;
		}

		$key   = 'nili_pw_' . preg_replace( '/[^a-z0-9_]/', '', (string) $bucket ) . '_' . self::client_hash();
		$count = (int) get_transient( $key );

		if ( $count >= $limit ) {
			return new WP_Error(
				'nili_too_many',
				__( 'Too many requests. Please wait a moment.', 'nili-ai-shopping-assistant' ),
				array( 'status' => 429 )
			);
		}

		set_transient( $key, $count + 1, max( 10, (int) $window ) );

		return true;
	}

	/**
	 * Enforce the store-wide daily cap.
	 *
	 * @return true|WP_Error
	 */
	public static function daily_cap_mode() {
		$mode = (string) Settings::get( 'daily_cap_mode' );

		if ( in_array( $mode, array( 'auto', 'custom' ), true ) ) {
			return $mode;
		}

		return 500 === (int) Settings::get( 'daily_cap' ) ? 'auto' : 'custom';
	}

	public static function daily_cap() {
		return 'auto' === self::daily_cap_mode() ? \Nili\Plan::daily_default() : (int) Settings::get( 'daily_cap' );
	}

	private static function check_daily_cap() {
		$cap = self::daily_cap();
		if ( $cap <= 0 ) {
			return true;
		}

		if ( self::messages_today() >= $cap ) {
			return new WP_Error(
				'nili_daily_cap',
				__( 'The assistant has reached its limit for today and will be back tomorrow.', 'nili-ai-shopping-assistant' ),
				array( 'status' => 429 )
			);
		}

		return true;
	}

	/**
	 * Messages answered so far today.
	 *
	 * @return int
	 */
	public static function messages_today() {
		global $wpdb;

		$table = Activator::table( 'usage' );

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"SELECT messages FROM {$table} WHERE day = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				gmdate( 'Y-m-d' )
			)
		);
	}

	/**
	 * Record one answered message and its token cost.
	 *
	 * @param array $usage Token counts from the provider.
	 * @param bool  $error Whether the exchange failed.
	 * @return void
	 */
	public static function record( array $usage = array(), $error = false ) {
		global $wpdb;

		$table = Activator::table( 'usage' );
		$day   = gmdate( 'Y-m-d' );
		$in    = isset( $usage['in'] ) ? (int) $usage['in'] : 0;
		$out   = isset( $usage['out'] ) ? (int) $usage['out'] : 0;
		$fail  = $error ? 1 : 0;

		// A single upsert avoids the read-modify-write race two visitors
		// arriving in the same second would otherwise cause.
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"INSERT INTO {$table} (day, messages, tokens_in, tokens_out, errors)
				 VALUES (%s, 1, %d, %d, %d)
				 ON DUPLICATE KEY UPDATE
					messages = messages + 1,
					tokens_in = tokens_in + %d,
					tokens_out = tokens_out + %d,
					errors = errors + %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$day,
				$in,
				$out,
				$fail,
				$in,
				$out,
				$fail
			)
		);
	}

	/**
	 * Daily usage rows for the admin dashboard.
	 *
	 * @param int $days Days of history.
	 * @return array
	 */
	public static function history( $days = 30 ) {
		global $wpdb;

		$table = Activator::table( 'usage' );

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"SELECT day, messages, tokens_in, tokens_out, errors FROM {$table} WHERE day >= %s ORDER BY day ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				gmdate( 'Y-m-d', time() - ( max( 1, (int) $days ) * DAY_IN_SECONDS ) )
			),
			ARRAY_A
		);

		return (array) $rows;
	}

	/**
	 * A stable, non-reversible identifier for the current visitor.
	 *
	 * The raw address is never stored: it is salted with the site's auth salt
	 * and truncated, which is enough to rate limit without keeping personal
	 * data the store owner would then have to account for.
	 *
	 * @return string
	 */
	public static function client_hash() {
		$ip = '';

		// Only consult proxy headers when the site is actually behind one; any
		// visitor can otherwise set them and reset their own limit at will.
		if ( defined( 'NILI_TRUST_PROXY' ) && constant( 'NILI_TRUST_PROXY' ) ) {
			$named   = is_string( constant( 'NILI_TRUST_PROXY' ) ) ? strtoupper( str_replace( '-', '_', constant( 'NILI_TRUST_PROXY' ) ) ) : '';
			$headers = array( 'HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR' );

			if ( '' !== $named && in_array( 'HTTP_' . $named, $headers, true ) ) {
				$headers = array( 'HTTP_' . $named );
			}

			foreach ( $headers as $header ) {
				if ( ! empty( $_SERVER[ $header ] ) ) {
					$hops      = array_map( 'trim', explode( ',', sanitize_text_field( wp_unslash( $_SERVER[ $header ] ) ) ) );
					$candidate = (string) end( $hops );

					if ( filter_var( $candidate, FILTER_VALIDATE_IP ) ) {
						$ip = $candidate;
						break;
					}
				}
			}
		}

		if ( '' === $ip && ! empty( $_SERVER['REMOTE_ADDR'] ) ) {
			$ip = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) );
		}

		return substr( hash_hmac( 'sha256', $ip, wp_salt( 'auth' ) ), 0, 32 );
	}
}
