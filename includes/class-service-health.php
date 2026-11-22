<?php
/**
 * @package Nili
 */

namespace Nili;

defined( 'ABSPATH' ) || exit;

class Service_Health {

	const OPTION = 'nili_service_health';

	const KEEP = 50;

	const WINDOW = DAY_IN_SECONDS;

	const CALLER_UPSTREAM = array( 'too_fast', 'bad_input' );

	const PHOTO_REFUSED = array( 400, 413, 415, 422 );

	public static function state() {
		$state = get_option( self::OPTION, array() );

		return self::clean( is_array( $state ) ? $state : array() );
	}

	public static function clean( array $state ) {
		$fails = array();

		foreach ( (array) ( $state['fails'] ?? array() ) as $fail ) {
			if ( is_array( $fail ) && isset( $fail['at'] ) ) {
				$fails[] = array(
					'at'   => (int) $fail['at'],
					'code' => sanitize_key( (string) ( $fail['code'] ?? '' ) ),
				);
			}
		}

		return array(
			'last_ok'       => (int) ( $state['last_ok'] ?? 0 ),
			'last_fail'     => (int) ( $state['last_fail'] ?? 0 ),
			'last_code'     => sanitize_key( (string) ( $state['last_code'] ?? '' ) ),
			'last_upstream' => sanitize_key( (string) ( $state['last_upstream'] ?? '' ) ),
			'fails'         => array_slice( $fails, -self::KEEP ),
		);
	}

	public static function after_failure( array $state, $code, $upstream, $now ) {
		$state = self::clean( $state );
		$now   = (int) $now;
		$fails = array();

		foreach ( $state['fails'] as $fail ) {
			if ( $now - $fail['at'] < self::WINDOW ) {
				$fails[] = $fail;
			}
		}

		$fails[] = array(
			'at'   => $now,
			'code' => sanitize_key( (string) $code ),
		);

		$state['fails']         = array_slice( $fails, -self::KEEP );
		$state['last_fail']     = $now;
		$state['last_code']     = sanitize_key( (string) $code );
		$state['last_upstream'] = sanitize_key( (string) $upstream );

		return $state;
	}

	public static function after_success( array $state, $now ) {
		$state = self::clean( $state );

		if ( $state['last_fail'] <= $state['last_ok'] ) {
			return null;
		}

		$state['last_ok']       = (int) $now;
		$state['last_code']     = '';
		$state['last_upstream'] = '';
		$state['fails']         = array();

		return $state;
	}

	public static function caller_caused( $error, $with_photo = false ) {
		if ( ! is_wp_error( $error ) ) {
			return false;
		}

		$data = $error->get_error_data();
		$data = is_array( $data ) ? $data : array();

		if ( in_array( (string) ( $data['upstream'] ?? '' ), self::CALLER_UPSTREAM, true ) ) {
			return true;
		}

		return (bool) $with_photo && in_array( (int) ( $data['http'] ?? 0 ), self::PHOTO_REFUSED, true );
	}

	public static function failed( $error, $now = 0, $with_photo = false ) {
		if ( ! is_wp_error( $error ) || self::caller_caused( $error, $with_photo ) ) {
			return false;
		}

		$data     = $error->get_error_data();
		$upstream = is_array( $data ) && isset( $data['upstream'] ) ? (string) $data['upstream'] : '';

		update_option( self::OPTION, self::after_failure( self::state(), $error->get_error_code(), $upstream, $now ? $now : time() ), false );

		return true;
	}

	public static function answered( $now = 0 ) {
		$next = self::after_success( self::state(), $now ? $now : time() );

		if ( 'frozen' === (string) Settings::get( 'cloud_status' ) ) {
			Settings::update( array( 'cloud_status' => '' ) );
		}

		if ( null === $next ) {
			return false;
		}

		update_option( self::OPTION, $next, false );

		return true;
	}

	public static function recent( array $state, $code, $now ) {
		$state = self::clean( $state );

		if ( $state['last_fail'] <= $state['last_ok'] ) {
			return 0;
		}

		$count = 0;

		foreach ( $state['fails'] as $fail ) {
			if ( $code === $fail['code'] && (int) $now - $fail['at'] < self::WINDOW ) {
				++$count;
			}
		}

		return $count;
	}

	public static function current_code( array $state ) {
		$state = self::clean( $state );

		return $state['last_fail'] > $state['last_ok'] ? $state['last_code'] : '';
	}
}
