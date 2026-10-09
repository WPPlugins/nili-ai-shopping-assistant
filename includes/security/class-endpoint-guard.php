<?php
/**
 * @package Nili
 */

namespace Nili\Security;

defined( 'ABSPATH' ) || exit;

class Endpoint_Guard {

	const LOCAL_SUFFIXES = array( '.localhost', '.local', '.internal', '.lan', '.home.arpa' );

	public static function clean( $url ) {
		$url = esc_url_raw( trim( (string) $url ), array( 'https' ) );

		if ( '' === $url ) {
			return '';
		}

		if ( apply_filters( 'nili_allow_private_endpoint', false, $url ) ) {
			return $url;
		}

		$parts = wp_parse_url( $url );

		if ( empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return '';
		}

		$host = strtolower( rtrim( $parts['host'], '.' ) );

		if ( '' === $host || '[' === $host[0] || self::is_local_name( $host ) ) {
			return '';
		}

		if ( isset( $parts['port'] ) && 443 !== (int) $parts['port'] ) {
			return '';
		}

		$addresses = self::addresses( $host );

		if ( ! $addresses ) {
			return '';
		}

		foreach ( $addresses as $ip ) {
			if ( ! self::is_public_ip( $ip ) ) {
				return '';
			}
		}

		return $url;
	}

	public static function is_safe( $url ) {
		return '' !== self::clean( $url );
	}

	private static function is_local_name( $host ) {
		if ( 'localhost' === $host ) {
			return true;
		}

		foreach ( self::LOCAL_SUFFIXES as $suffix ) {
			if ( substr( $host, -strlen( $suffix ) ) === $suffix ) {
				return true;
			}
		}

		return false === strpos( $host, '.' );
	}

	private static function addresses( $host ) {
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return array( $host );
		}

		$found = gethostbynamel( $host );
		$found = is_array( $found ) ? $found : array();

		if ( function_exists( 'dns_get_record' ) ) {
			$records = @dns_get_record( $host, DNS_AAAA ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			foreach ( is_array( $records ) ? $records : array() as $record ) {
				if ( ! empty( $record['ipv6'] ) ) {
					$found[] = (string) $record['ipv6'];
				}
			}
		}

		return $found;
	}

	private static function is_public_ip( $ip ) {
		if ( false !== strpos( $ip, ':' ) ) {
			$lower = strtolower( $ip );

			if ( 0 === strpos( $lower, '::ffff:' ) ) {
				return self::is_public_ip( substr( $lower, 7 ) );
			}

			if ( 0 === strpos( $lower, '64:ff9b:' ) || 0 === strpos( $lower, '2002:' ) ) {
				return false;
			}

			return (bool) filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
		}

		if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return false;
		}

		$p = array_map( 'intval', explode( '.', $ip ) );

		return ! (
			0 === $p[0]
			|| 127 === $p[0]
			|| ( 169 === $p[0] && 254 === $p[1] )
			|| ( 100 === $p[0] && $p[1] >= 64 && $p[1] <= 127 )
			|| ( 198 === $p[0] && ( 18 === $p[1] || 19 === $p[1] ) )
			|| ( 192 === $p[0] && 0 === $p[1] && 0 === $p[2] )
			|| $p[0] >= 224
		);
	}
}
