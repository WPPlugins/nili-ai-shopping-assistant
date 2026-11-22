<?php
/**
 * @package Nili
 */

namespace Nili\Knowledge;

use Nili\Settings;

defined( 'ABSPATH' ) || exit;

class Change_Watcher {

	const HOOK = 'nili_read_changes';

	const DELAY = 60;

	public static function register() {
		add_action( 'wp_after_insert_post', array( __CLASS__, 'changed' ), 20, 4 );
		add_action( 'before_delete_post', array( __CLASS__, 'removed' ) );
		add_action( 'woocommerce_product_set_stock_status', array( __CLASS__, 'stock_changed' ) );
		add_action( 'woocommerce_variation_set_stock_status', array( __CLASS__, 'stock_changed' ) );
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
	}

	public static function watched( $type ) {
		if ( 'product' === $type ) {
			return (bool) Settings::get( 'index_products' );
		}

		return in_array( $type, Source_Content::post_types(), true );
	}

	public static function changed( $post_id, $post, $update = false, $before = null ) {
		if ( ! $post || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		\Nili\Seo\Scanner::post_changed( $post_id, $post, $before );

		if ( 'page' === $post->post_type ) {
			\Nili\Store_Contact::forget();
		}

		if ( ! self::watched( $post->post_type ) ) {
			return;
		}

		$was = $before instanceof \WP_Post ? $before->post_status : '';

		if ( 'publish' !== $post->post_status && 'publish' !== $was ) {
			return;
		}

		self::soon();
	}

	public static function stock_changed() {
		if ( self::watched( 'product' ) ) {
			self::soon();
		}
	}

	public static function removed( $post_id ) {
		$type = get_post_type( $post_id );

		\Nili\Seo\Scanner::post_removed( $post_id );

		if ( $type && self::watched( $type ) && 'publish' === get_post_status( $post_id ) ) {
			self::soon();
		}
	}

	public static function soon() {
		if ( ! Settings::is_ready() || wp_next_scheduled( self::HOOK ) ) {
			return;
		}

		wp_schedule_single_event( time() + self::DELAY, self::HOOK );
	}

	public static function run() {
		if ( ! Settings::is_ready() ) {
			return;
		}

		$state = Indexer::state();

		if ( 'running' === ( $state['status'] ?? '' ) ) {
			wp_schedule_single_event( time() + 5 * self::DELAY, self::HOOK );

			return;
		}

		( new Indexer() )->run_incremental();
	}
}
