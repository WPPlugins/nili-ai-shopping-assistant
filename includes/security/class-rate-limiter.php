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

	private const CLOUDFLARE_RANGES = array(
		'173.245.48.0/20',
		'103.21.244.0/22',
		'103.22.200.0/22',
		'103.31.4.0/22',
		'141.101.64.0/18',
		'108.162.192.0/18',
		'190.93.240.0/20',
		'188.114.96.0/20',
		'197.234.240.0/22',
		'198.41.128.0/17',
		'162.158.0.0/15',
		'104.16.0.0/13',
		'104.24.0.0/14',
		'172.64.0.0/13',
		'131.0.72.0/22',
		'2400:cb00::/32',
		'2606:4700::/32',
		'2803:f800::/32',
		'2405:b500::/32',
		'2405:8100::/32',
		'2a06:98c0::/29',
		'2c0f:f248::/32',
	);

	private const LOCAL_RANGES = array(
		'10.0.0.0/8',
		'172.16.0.0/12',
		'192.168.0.0/16',
		'127.0.0.0/8',
		'169.254.0.0/16',
		'100.64.0.0/10',
		'::1/128',
		'fc00::/7',
		'fe80::/10',
	);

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

	public static function is_owner() {
		if ( ! function_exists( 'current_user_can' ) || ! function_exists( 'is_user_logged_in' ) || ! is_user_logged_in() ) {
			return false;
		}

		return self::owner( true, current_user_can( 'manage_woocommerce' ), current_user_can( 'manage_options' ) );
	}

	public static function owner( $logged_in, $manages_shop, $manages_site ) {
		return (bool) $logged_in && ( (bool) $manages_shop || (bool) $manages_site );
	}

	public static function over_cap( $cap, $counted, $owner ) {
		return (int) $cap > 0 && ! $owner && (int) $counted >= (int) $cap;
	}

	public static function owner_messages_today() {
		$data = get_transient( self::hit_key( 'owner_day', gmdate( 'Y-m-d' ) ) );

		return is_array( $data ) && (int) ( $data['until'] ?? 0 ) > time() ? max( 0, (int) ( $data['n'] ?? 0 ) ) : 0;
	}

	public static function counted( $all, $owner ) {
		return max( 0, (int) $all - max( 0, (int) $owner ) );
	}

	private static function check_daily_cap() {
		$cap = self::daily_cap();
		if ( $cap <= 0 ) {
			return true;
		}

		$owner = self::is_owner();

		if ( self::over_cap( $cap, $owner ? 0 : self::messages_today(), $owner ) ) {
			return new WP_Error(
				'nili_daily_cap',
				self::cap_message(),
				array(
					'status' => 429,
					'calm'   => true,
				)
			);
		}

		return true;
	}

	public static function cap_message() {
		return __( 'Thanks for stopping by. The assistant is taking a break until tomorrow.', 'nili-ai-shopping-assistant' ) . ' ' . \Nili\Store_Contact::sentence();
	}

	/**
	 * Messages answered so far today that count toward the daily cap.
	 *
	 * @return int
	 */
	public static function messages_today() {
		return self::counted( self::all_messages_today(), self::owner_messages_today() );
	}

	public static function all_messages_today( ...$args ) {
		return \Nili\Memo::remember( __METHOD__, $args, static function () use ( $args ) {
			return self::all_messages_today_fresh( ...$args );
		} );
	}

	private static function all_messages_today_fresh() {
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
	 * @param bool  $count Whether it counts as a message toward the daily cap.
	 * @return void
	 */
	public static function record( array $usage = array(), $error = false, $count = true ) {
		global $wpdb;

		$table = Activator::table( 'usage' );
		$day   = gmdate( 'Y-m-d' );
		$in    = isset( $usage['in'] ) ? (int) $usage['in'] : 0;
		$out   = isset( $usage['out'] ) ? (int) $usage['out'] : 0;
		$fail  = $error ? 1 : 0;
		$one   = $count ? 1 : 0;

		if ( $count && self::is_owner() ) {
			self::hit( 'owner_day', $day, DAY_IN_SECONDS );
		}

		// A single upsert avoids the read-modify-write race two visitors
		// arriving in the same second would otherwise cause.
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"INSERT INTO {$table} (day, messages, tokens_in, tokens_out, errors)
				 VALUES (%s, %d, %d, %d, %d)
				 ON DUPLICATE KEY UPDATE
					messages = messages + %d,
					tokens_in = tokens_in + %d,
					tokens_out = tokens_out + %d,
					errors = errors + %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$day,
				$one,
				$in,
				$out,
				$fail,
				$one,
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
		return substr( hash_hmac( 'sha256', self::visitor_block( self::client_ip() ), wp_salt( 'auth' ) ), 0, 32 );
	}

	public static function visitor_block( $ip ) {
		$ip = (string) $ip;

		if ( false === strpos( $ip, ':' ) || ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			return $ip;
		}

		$packed = inet_pton( $ip );

		if ( false === $packed || 16 !== strlen( $packed ) ) {
			return $ip;
		}

		if ( 0 === strncmp( $packed, str_repeat( "\0", 10 ) . "\xff\xff", 12 ) ) {
			return (string) inet_ntop( substr( $packed, 12 ) );
		}

		return (string) inet_ntop( substr( $packed, 0, 8 ) . str_repeat( "\0", 8 ) ) . '/64';
	}

	public static function hits( $bucket, $id ) {
		$data = get_transient( self::hit_key( $bucket, $id ) );

		if ( ! is_array( $data ) || (int) ( $data['until'] ?? 0 ) <= time() ) {
			return 0;
		}

		return max( 0, (int) ( $data['n'] ?? 0 ) );
	}

	public static function hit( $bucket, $id, $window ) {
		$key  = self::hit_key( $bucket, $id );
		$held = self::hold( $key );
		$data = get_transient( $key );
		$now  = time();

		if ( ! is_array( $data ) || (int) ( $data['until'] ?? 0 ) <= $now ) {
			$data = array(
				'n'     => 0,
				'until' => $now + max( 1, (int) $window ),
			);
		}

		$data['n'] = (int) $data['n'] + 1;

		set_transient( $key, $data, max( 1, (int) $data['until'] - $now ) );
		self::release( $key, $held );

		return $data['n'];
	}

	public static function unhit( $bucket, $id ) {
		$key  = self::hit_key( $bucket, $id );
		$held = self::hold( $key );
		$data = get_transient( $key );
		$now  = time();

		if ( is_array( $data ) && (int) ( $data['until'] ?? 0 ) > $now && (int) ( $data['n'] ?? 0 ) > 0 ) {
			$data['n'] = (int) $data['n'] - 1;
			set_transient( $key, $data, max( 1, (int) $data['until'] - $now ) );
		}

		self::release( $key, $held );
	}

	private static function hold( $key ) {
		global $wpdb;

		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) || ! method_exists( $wpdb, 'prepare' ) || ! empty( $wpdb->is_sqlite ) || defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE ) {
			return false;
		}

		$suppress = $wpdb->suppress_errors( true );
		$got      = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 2)', 'nili_' . md5( $key ) ) );
		$wpdb->suppress_errors( $suppress );

		return '1' === (string) $got;
	}

	private static function release( $key, $held ) {
		global $wpdb;

		if ( ! $held ) {
			return;
		}

		$suppress = $wpdb->suppress_errors( true );
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', 'nili_' . md5( $key ) ) );
		$wpdb->suppress_errors( $suppress );
	}

	public static function lock( $bucket, $id, $seconds ) {
		$seconds = max( 1, (int) $seconds );

		set_transient(
			self::hit_key( $bucket . '_lock', $id ),
			array(
				'n'     => 1,
				'until' => time() + $seconds,
			),
			$seconds
		);
	}

	public static function locked( $bucket, $id ) {
		return self::hits( $bucket . '_lock', $id ) > 0;
	}

	public static function hit_key( $bucket, $id ) {
		return 'nili_h_' . preg_replace( '/[^a-z0-9_]/', '', strtolower( (string) $bucket ) ) . '_' . substr( hash_hmac( 'sha256', (string) $id, wp_salt( 'auth' ) ), 0, 32 );
	}

	public static function client_ip() {
		$peer = empty( $_SERVER['REMOTE_ADDR'] ) ? '' : sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) );

		if ( defined( 'NILI_TRUST_PROXY' ) && constant( 'NILI_TRUST_PROXY' ) ) {
			$named   = is_string( constant( 'NILI_TRUST_PROXY' ) ) ? strtoupper( str_replace( '-', '_', constant( 'NILI_TRUST_PROXY' ) ) ) : '';
			$headers = array( 'HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR' );

			if ( '' !== $named && in_array( 'HTTP_' . $named, $headers, true ) ) {
				$headers = array( 'HTTP_' . $named );
			}

			foreach ( $headers as $header ) {
				if ( 'HTTP_CF_CONNECTING_IP' === $header && ! self::in_ranges( $peer, self::CLOUDFLARE_RANGES ) && ! self::in_ranges( $peer, self::LOCAL_RANGES ) ) {
					continue;
				}

				if ( ! empty( $_SERVER[ $header ] ) ) {
					$hops      = array_map( 'trim', explode( ',', sanitize_text_field( wp_unslash( $_SERVER[ $header ] ) ) ) );
					$candidate = (string) end( $hops );

					if ( filter_var( $candidate, FILTER_VALIDATE_IP ) ) {
						return $candidate;
					}
				}
			}

			return $peer;
		}

		if ( ! filter_var( $peer, FILTER_VALIDATE_IP ) ) {
			return $peer;
		}

		if ( ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) && self::in_ranges( $peer, self::LOCAL_RANGES ) ) {
			$hops = array_map( 'trim', explode( ',', sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) ) );

			foreach ( array_reverse( $hops ) as $hop ) {
				if ( filter_var( $hop, FILTER_VALIDATE_IP ) ) {
					$peer = $hop;
					break;
				}
			}
		}

		if ( ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) && self::in_ranges( $peer, self::CLOUDFLARE_RANGES ) ) {
			$visitor = sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) );

			if ( filter_var( $visitor, FILTER_VALIDATE_IP ) ) {
				return $visitor;
			}
		}

		return $peer;
	}

	private static function in_ranges( $ip, array $ranges ) {
		foreach ( $ranges as $cidr ) {
			if ( self::in_cidr( $ip, $cidr ) ) {
				return true;
			}
		}

		return false;
	}

	private static function in_cidr( $ip, $cidr ) {
		$parts = explode( '/', (string) $cidr, 2 );

		if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) || ! filter_var( $parts[0], FILTER_VALIDATE_IP ) ) {
			return false;
		}

		$addr = inet_pton( $ip );
		$net  = inet_pton( $parts[0] );

		if ( false === $addr || false === $net || strlen( $addr ) !== strlen( $net ) ) {
			return false;
		}

		$width = 8 * strlen( $net );
		$bits  = isset( $parts[1] ) ? (int) $parts[1] : $width;

		if ( $bits < 0 || $bits > $width ) {
			return false;
		}

		$whole = (int) floor( $bits / 8 );
		$rest  = $bits % 8;

		if ( substr( $addr, 0, $whole ) !== substr( $net, 0, $whole ) ) {
			return false;
		}

		if ( 0 === $rest ) {
			return true;
		}

		$mask = 0xFF & ( 0xFF << ( 8 - $rest ) );

		return ( ord( $addr[ $whole ] ) & $mask ) === ( ord( $net[ $whole ] ) & $mask );
	}
}
