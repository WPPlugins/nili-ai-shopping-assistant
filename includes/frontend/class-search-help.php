<?php
/**
 * @package Nili
 */

namespace Nili\Frontend;

use Nili\Activity;
use Nili\Knowledge\Retriever;
use Nili\Knowledge\Vector_Store;
use Nili\Security\Rate_Limiter;
use Nili\Settings;

defined( 'ABSPATH' ) || exit;

class Search_Help {

	const SHOWN = 4;

	const SENTENCE_WORDS = 4;

	const CACHE_HOURS = 12;

	const PER_HOUR = 30;

	const QUERY_LENGTH = 120;

	const MARGIN = 0.06;

	const STORE_PER_HOUR = 300;

	private static $fresh = false;

	private static $done = false;

	public static function register() {
		if ( ! Settings::get( 'ability_search_rescue' ) || ! Settings::is_ready() || Settings::get( 'kill_switch' ) ) {
			return;
		}

		add_action( 'woocommerce_no_products_found', array( __CLASS__, 'on_empty' ), 5 );
		add_action( 'woocommerce_before_shop_loop', array( __CLASS__, 'on_sentence' ), 5 );
	}

	public static function query() {
		if ( ! function_exists( 'is_search' ) || ! is_search() || ! self::shown_to_visitor() ) {
			return '';
		}

		return self::clean( (string) get_search_query( false ) );
	}

	public static function clean( $query ) {
		$query = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $query ) ) );

		return mb_substr( $query, 0, self::QUERY_LENGTH );
	}

	public static function is_sentence( $query ) {
		return count( preg_split( '/\s+/u', trim( (string) $query ), -1, PREG_SPLIT_NO_EMPTY ) ) >= self::SENTENCE_WORDS;
	}

	public static function on_empty() {
		$query = self::query();

		if ( '' === $query || self::$done ) {
			return;
		}

		$ids = self::matches( $query );

		if ( ! $ids ) {
			return;
		}

		remove_action( 'woocommerce_no_products_found', 'wc_no_products_found' );
		self::render( $query, $ids, true );
	}

	public static function on_sentence() {
		$query = self::query();

		if ( '' === $query || self::$done || ! self::is_sentence( $query ) ) {
			return;
		}

		$ids = self::matches( $query );

		if ( $ids ) {
			self::render( $query, $ids, false );
		}
	}

	public static function matches( $query ) {
		$key    = 'nili_sh_' . ( self::may_use_cloud() ? 'c' : 'k' ) . md5( mb_strtolower( $query ) );
		$cached = get_transient( $key );

		if ( is_array( $cached ) ) {
			return self::live( $cached );
		}

		$deep = self::may_use_cloud() && self::store_allows() && ! is_wp_error( Rate_Limiter::check_public_write( 'search_help', self::PER_HOUR, HOUR_IN_SECONDS ) );

		self::$fresh = true;

		if ( $deep ) {
			$retriever = new Retriever();
			$rows      = (array) $retriever->search( \Nili\Privacy_Tools::mask_details( $query ), 12 );
			$ids       = $retriever->grounded() ? self::product_ids( self::close( $rows, $retriever ) ) : array();
		} else {
			$ids = array_slice( self::named_in( self::product_ids( (array) Vector_Store::search_by_keyword( $query, 12 ) ), $query ), 0, 2 );
		}

		if ( $deep || ! self::may_use_cloud() ) {
			set_transient( $key, $ids, self::CACHE_HOURS * HOUR_IN_SECONDS );
		}

		return self::live( $ids );
	}

	public static function may_use_cloud() {
		return ! Settings::get( 'consent_required' );
	}

	public static function shown_to_visitor() {
		return 'admins' !== Settings::get( 'visibility' ) || current_user_can( 'manage_options' );
	}

	public static function store_allows() {
		$key  = 'nili_sh_store_' . gmdate( 'YmdH' );
		$used = (int) get_transient( $key );

		if ( $used >= self::STORE_PER_HOUR ) {
			return false;
		}

		set_transient( $key, $used + 1, HOUR_IN_SECONDS );

		return true;
	}

	public static function close( array $rows, $retriever ) {
		$best = null;
		$kept = array();

		foreach ( $rows as $row ) {
			$score = is_array( $row ) ? $retriever->score_of( $row ) : null;

			if ( null === $score || 'product' !== ( $row['source_type'] ?? '' ) ) {
				continue;
			}

			$best = null === $best ? $score : max( $best, $score );
			$kept[] = array( $row, $score );
		}

		return array_values(
			array_map(
				static function ( $pair ) {
					return $pair[0];
				},
				array_filter(
					$kept,
					static function ( $pair ) use ( $best ) {
						return $pair[1] >= max( Retriever::AGREED_FLOOR, $best - self::MARGIN );
					}
				)
			)
		);
	}

	public static function words( $query ) {
		$words = preg_split( '/[^\p{L}\p{N}]+/u', mb_strtolower( (string) $query ), -1, PREG_SPLIT_NO_EMPTY );

		return array_values( array_unique( array_filter( $words, static function ( $word ) {
			return mb_strlen( $word ) >= 4;
		} ) ) );
	}

	public static function names_word( $name, array $words ) {
		$name = mb_strtolower( (string) $name );

		foreach ( $words as $word ) {
			if ( false !== mb_strpos( $name, rtrim( $word, 's' ) ) ) {
				return true;
			}
		}

		return false;
	}

	private static function named_in( array $ids, $query ) {
		$words = self::words( $query );

		return array_values( array_filter( $ids, static function ( $id ) use ( $words ) {
			return self::names_word( get_the_title( (int) $id ), $words );
		} ) );
	}

	public static function product_ids( array $rows ) {
		$ids = array();

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || 'product' !== ( $row['source_type'] ?? '' ) ) {
				continue;
			}

			$id = (int) ( $row['source_id'] ?? 0 );

			if ( $id > 0 && ! in_array( $id, $ids, true ) ) {
				$ids[] = $id;
			}
		}

		return $ids;
	}

	private static function live( array $ids ) {
		$live = array();

		foreach ( $ids as $id ) {
			$product = function_exists( 'wc_get_product' ) ? wc_get_product( (int) $id ) : null;

			if ( $product && 'publish' === $product->get_status() && $product->is_visible() ) {
				$live[] = (int) $id;
			}

			if ( count( $live ) >= self::SHOWN ) {
				break;
			}
		}

		return $live;
	}

	private static function render( $query, array $ids, $empty ) {
		global $post;

		self::$done = true;

		if ( self::$fresh ) {
			Activity::record( 'search_help' );
		}

		$heading = $empty
			/* translators: %s: what the shopper searched for. */
			? __( 'No exact match for “%s”, but these look like what you meant', 'nili-ai-shopping-assistant' )
			/* translators: %s: what the shopper searched for. */
			: __( 'Best matches for “%s”', 'nili-ai-shopping-assistant' );

		echo '<section class="nili-search-help" style="margin:0 0 2em"><h2 style="font-size:1.25em;margin:0 0 1em">' . esc_html( sprintf( $heading, $query ) ) . '</h2>';

		$saved = $post;

		if ( function_exists( 'wc_set_loop_prop' ) ) {
			wc_set_loop_prop( 'name', 'nili_search_help' );
		}

		woocommerce_product_loop_start();

		foreach ( $ids as $id ) {
			$post = get_post( $id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			setup_postdata( $post );
			wc_get_template_part( 'content', 'product' );
		}

		woocommerce_product_loop_end();

		$post = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		wp_reset_postdata();

		echo '<p style="margin:.5em 0 0;font-size:.9em;opacity:.75">' . esc_html__( 'Found by the shop assistant from what you typed.', 'nili-ai-shopping-assistant' ) . '</p></section>';
	}
}
