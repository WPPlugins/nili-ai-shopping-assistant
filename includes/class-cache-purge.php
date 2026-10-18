<?php
/**
 * @package Nili
 */

namespace Nili;

defined( 'ABSPATH' ) || exit;

class Cache_Purge {

	public static function all() {
		$cleared = array();

		$attempts = array(
			'LiteSpeed Cache'      => static function () {
				if ( ! defined( 'LSCWP_V' ) && ! has_action( 'litespeed_purge_all' ) ) {
					return false;
				}
				do_action( 'litespeed_purge_all', 'Nili settings saved' );
				return true;
			},
			'WP Rocket'            => static function () {
				if ( ! function_exists( 'rocket_clean_domain' ) ) {
					return false;
				}
				rocket_clean_domain();
				return true;
			},
			'W3 Total Cache'       => static function () {
				if ( ! function_exists( 'w3tc_flush_all' ) ) {
					return false;
				}
				w3tc_flush_all();
				return true;
			},
			'WP Super Cache'       => static function () {
				if ( ! function_exists( 'wp_cache_clear_cache' ) ) {
					return false;
				}
				wp_cache_clear_cache();
				return true;
			},
			'SiteGround Optimizer' => static function () {
				if ( ! function_exists( 'sg_cachepress_purge_cache' ) ) {
					return false;
				}
				sg_cachepress_purge_cache();
				return true;
			},
			'WP Fastest Cache'     => static function () {
				if ( ! function_exists( 'wpfc_clear_all_cache' ) ) {
					return false;
				}
				wpfc_clear_all_cache( true );
				return true;
			},
			'Breeze'               => static function () {
				if ( ! has_action( 'breeze_clear_all_cache' ) ) {
					return false;
				}
				do_action( 'breeze_clear_all_cache' );
				return true;
			},
			'Autoptimize'          => static function () {
				if ( ! class_exists( 'autoptimizeCache' ) || ! method_exists( 'autoptimizeCache', 'clearall' ) ) {
					return false;
				}
				\autoptimizeCache::clearall();
				return true;
			},
			'Hummingbird'          => static function () {
				if ( ! has_action( 'wphb_clear_page_cache' ) ) {
					return false;
				}
				do_action( 'wphb_clear_page_cache' );
				return true;
			},
			'WP-Optimize'          => static function () {
				if ( ! function_exists( 'WP_Optimize' ) ) {
					return false;
				}
				$optimizer = WP_Optimize();
				if ( ! is_object( $optimizer ) || ! method_exists( $optimizer, 'get_page_cache' ) ) {
					return false;
				}
				$cache = $optimizer->get_page_cache();
				if ( ! is_object( $cache ) || ! method_exists( $cache, 'purge' ) ) {
					return false;
				}
				$cache->purge();
				return true;
			},
			'Nginx Helper'         => static function () {
				if ( ! has_action( 'rt_nginx_helper_purge_all' ) ) {
					return false;
				}
				do_action( 'rt_nginx_helper_purge_all' );
				return true;
			},
		);

		foreach ( $attempts as $name => $attempt ) {
			try {
				if ( $attempt() ) {
					$cleared[] = $name;
				}
			} catch ( \Throwable $e ) {
				continue;
			}
		}

		return $cleared;
	}
}
