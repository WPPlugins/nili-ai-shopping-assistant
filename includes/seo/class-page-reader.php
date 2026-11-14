<?php
/**
 * @package Nili
 */

namespace Nili\Seo;

use Nili\Knowledge\Content_Extractor;
use Nili\Knowledge\Record_Formatter;

defined( 'ABSPATH' ) || exit;

class Page_Reader {

	const POST_TYPES = array( 'product', 'page', 'post' );

	const TAXONOMIES = array( 'product_cat', 'category' );

	const TEXT_MIN_WORDS = 15;

	/**
	 * @return array
	 */
	public static function post_types() {
		return array_values( array_filter( self::POST_TYPES, 'post_type_exists' ) );
	}

	/**
	 * @return array
	 */
	public static function taxonomies() {
		return array_values( array_filter( self::TAXONOMIES, 'taxonomy_exists' ) );
	}

	/**
	 * @param array $ids   Post ids.
	 * @param array $known Stored content hashes by post id.
	 * @return array
	 */
	public static function posts( array $ids, array $known = array() ) {
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );

		if ( ! $ids ) {
			return array();
		}

		$query = new \WP_Query(
			array(
				'post_type'              => self::post_types(),
				'post_status'            => 'publish',
				'post__in'               => $ids,
				'posts_per_page'         => count( $ids ),
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'ignore_sticky_posts'    => true,
				'no_found_rows'          => true,
				'suppress_filters'       => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters
				'update_post_meta_cache' => true,
				'update_post_term_cache' => true,
			)
		);

		$posts = (array) $query->posts;

		self::prime_images( $posts );
		Meta_Reader::prime( wp_list_pluck( $posts, 'ID' ) );

		$codes = self::variation_codes( $posts );
		$site  = self::site();
		$out   = array();

		foreach ( $posts as $post ) {
			if ( self::skipped( $post, $site ) ) {
				continue;
			}

			$out[] = self::read_post( $post, $site, isset( $known[ $post->ID ] ) ? (string) $known[ $post->ID ] : '', ! empty( $codes[ $post->ID ] ) );
		}

		return $out;
	}

	/**
	 * @param array $ids   Term ids.
	 * @param array $known Stored content hashes by term id.
	 * @return array
	 */
	public static function terms( array $ids, array $known = array() ) {
		$out = array();

		foreach ( array_map( 'intval', $ids ) as $id ) {
			$term = get_term( $id );

			if ( ! $term instanceof \WP_Term || ! in_array( $term->taxonomy, self::taxonomies(), true ) || (int) $term->count < 1 || self::is_default_term( $term ) ) {
				continue;
			}

			$out[] = self::read_term( $term, isset( $known[ $id ] ) ? (string) $known[ $id ] : '' );
		}

		return $out;
	}

	/**
	 * @param \WP_Term $term Term.
	 * @return bool
	 */
	private static function is_default_term( $term ) {
		$option = 'product_cat' === $term->taxonomy ? 'default_product_cat' : 'default_category';

		return (int) get_option( $option ) === (int) $term->term_id;
	}

	/**
	 * @return array Link hashes that every page of the store carries.
	 */
	public static function site_wide_links() {
		global $wpdb;

		$home  = home_url( '/' );
		$found = array();

		$items = $wpdb->get_results( "SELECT p.ID, m.meta_key, m.meta_value FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE p.post_type = 'nav_menu_item' AND p.post_status = 'publish' AND m.meta_key IN ('_menu_item_url', '_menu_item_object_id', '_menu_item_type', '_menu_item_object') LIMIT 8000", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$menu  = array();

		foreach ( (array) $items as $item ) {
			$menu[ (int) $item['ID'] ][ $item['meta_key'] ] = $item['meta_value'];
		}

		foreach ( $menu as $item ) {
			$url = '';

			if ( 'custom' === ( $item['_menu_item_type'] ?? '' ) ) {
				$url = (string) ( $item['_menu_item_url'] ?? '' );
			} elseif ( 'post_type' === ( $item['_menu_item_type'] ?? '' ) ) {
				$url = (string) get_permalink( (int) ( $item['_menu_item_object_id'] ?? 0 ) );
			} elseif ( 'taxonomy' === ( $item['_menu_item_type'] ?? '' ) ) {
				$link = get_term_link( (int) ( $item['_menu_item_object_id'] ?? 0 ), (string) ( $item['_menu_item_object'] ?? '' ) );
				$url  = is_wp_error( $link ) ? '' : (string) $link;
			}

			$key = Links::key( $url, $home );

			if ( '' !== $key ) {
				$found[ Links::hash( $key ) ] = true;
			}
		}

		$shells = $wpdb->get_col( "SELECT post_content FROM {$wpdb->posts} WHERE post_type IN ('wp_navigation', 'wp_template_part', 'wp_template') AND post_status = 'publish' LIMIT 100" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		foreach ( (array) $shells as $html ) {
			foreach ( self::block_links( (string) $html, $home ) as $hash ) {
				$found[ $hash ] = true;
			}
		}

		foreach ( array( 'widget_block', 'widget_text', 'widget_custom_html' ) as $option ) {
			foreach ( (array) get_option( $option, array() ) as $widget ) {
				if ( ! is_array( $widget ) ) {
					continue;
				}

				$html = (string) ( $widget['content'] ?? ( $widget['text'] ?? '' ) );

				foreach ( self::block_links( $html, $home ) as $hash ) {
					$found[ $hash ] = true;
				}
			}
		}

		return array_keys( $found );
	}

	/**
	 * @param string $html Markup.
	 * @param string $home Home address.
	 * @return array
	 */
	private static function block_links( $html, $home ) {
		$hashes = array();

		foreach ( Links::in_html( $html, $home ) as $key ) {
			$hashes[] = Links::hash( $key );
		}

		if ( preg_match_all( '/"url"\s*:\s*"([^"]+)"/', $html, $urls ) ) {
			foreach ( $urls[1] as $url ) {
				$key = Links::key( stripslashes( $url ), $home );

				if ( '' !== $key ) {
					$hashes[] = Links::hash( $key );
				}
			}
		}

		return $hashes;
	}

	/**
	 * @return array
	 */
	private static function site() {
		$functional = array();
		$policy     = array( (int) get_option( 'wp_page_for_privacy_policy' ) );
		$open       = array( (int) get_option( 'page_on_front' ), (int) get_option( 'page_for_posts' ) );

		if ( function_exists( 'wc_get_page_id' ) ) {
			$functional = array( (int) wc_get_page_id( 'cart' ), (int) wc_get_page_id( 'checkout' ), (int) wc_get_page_id( 'myaccount' ) );
			$policy[]   = (int) wc_get_page_id( 'terms' );
			$open[]     = (int) wc_get_page_id( 'shop' );
		}

		$functional[] = (int) get_option( 'nili_test_page' );

		return array(
			'functional' => array_filter( $functional, array( __CLASS__, 'positive' ) ),
			'policy'     => array_filter( $policy, array( __CLASS__, 'positive' ) ),
			'open'       => array_filter( $open, array( __CLASS__, 'positive' ) ),
			'front'      => (int) get_option( 'page_on_front' ),
			'home'       => home_url( '/' ),
			'plugin'     => Meta_Reader::active(),
		);
	}

	/**
	 * @param int $value Id.
	 * @return bool
	 */
	private static function positive( $value ) {
		return (int) $value > 0;
	}

	/**
	 * @param \WP_Post $post Post.
	 * @param array    $site Site facts.
	 * @return bool
	 */
	private static function skipped( $post, array $site ) {
		return '' !== (string) $post->post_password || in_array( (int) $post->ID, $site['functional'], true );
	}

	/**
	 * @param \WP_Post $post      Post.
	 * @param array    $site      Site facts.
	 * @param string   $known     Stored hash.
	 * @param bool     $code_held Whether a variation holds a product code.
	 * @return array
	 */
	private static function read_post( $post, array $site, $known, $code_held ) {
		$id      = (int) $post->ID;
		$is_shop = 'product' === $post->post_type;
		$meta    = Meta_Reader::for_post( $id, $post->post_title, $id === $site['front'] );
		$stored  = $is_shop ? self::product_inputs( $post, $code_held ) : array();
		$images  = self::image_ids( $post );
		$alts    = self::alts( $images );
		$url     = (string) get_permalink( $post );
		$key     = Links::key( $url, $site['home'] );

		$hash = sha1(
			(string) wp_json_encode(
				array(
					Rules::VERSION,
					$post->post_title,
					$post->post_name,
					$post->post_type,
					$post->post_excerpt,
					md5( (string) $post->post_content ),
					$post->post_modified_gmt,
					$meta,
					$stored,
					$alts,
					$key,
					$site['plugin'],
					in_array( $id, $site['policy'], true ),
					in_array( $id, $site['open'], true ),
				)
			)
		);

		$base = array(
			'post_id' => $id,
			'hash'    => $hash,
			'same'    => $hash === $known,
		);

		if ( $base['same'] ) {
			return $base;
		}

		$builder = Content_Extractor::builder_of( $post );
		$html    = (string) $post->post_content;
		$text    = Content_Extractor::text( $post );

		if ( $is_shop && '' !== trim( (string) $post->post_excerpt ) ) {
			$text = trim( Record_Formatter::clean( Content_Extractor::strip_shortcode_tags( $post->post_excerpt ) ) . ' ' . $text );
			$html = $post->post_excerpt . "\n" . $html;
		}

		$words  = Text::word_count( $text );
		$shape  = '' === $builder;
		$typed  = Classifier::page_type( $post->post_type, $post->post_title, $post->post_name, in_array( $id, $site['policy'], true ) );
		$open   = in_array( $id, $site['open'], true );
		$built  = '' !== $builder || Content_Extractor::has_dynamic_parts( $html );
		$body   = self::body_shape( $html );
		$photos = count( $images );
		$bare   = count( array_filter( $alts, array( __CLASS__, 'blank' ) ) );

		$facts = array(
			'kind'        => 'post',
			'type'        => $typed,
			'topic'       => 'policy' === $typed ? Classifier::policy_topic( $post->post_title . ' ' . str_replace( '-', ' ', $post->post_name ) ) : '',
			'name'        => (string) $post->post_title,
			'url'         => $url,
			'title'       => $meta['title'],
			'title_exact' => $meta['title_exact'],
			'title_from'  => $meta['title_source'],
			'description' => $meta['description'],
			'desc_from'   => $meta['description_source'],
			'hidden'      => $meta['hidden'],
			'hidden_from' => $meta['hidden_source'],
			'plugin'      => $meta['plugin'],
			'builder'     => $builder,
			'text_read'   => ! ( $open || ( $built && $words < Rules::LIMITS[ $typed ]['words'] ) ),
			'shape_read'  => $shape,
			'words'       => $words,
			'body_h1'     => $body['h1'],
			'images'      => $body['images'] + $photos,
			'images_bare' => $body['bare'] + $bare,
			'modified'    => (int) strtotime( $post->post_modified_gmt . ' UTC' ),
			'link_free'   => $open,
			'has_text'    => '' !== trim( $text ),
		);

		$product = array();

		if ( $is_shop ) {
			$product = array(
				'text_hash'   => $words >= self::TEXT_MIN_WORDS ? Text::hash( $text ) : '',
				'has_text'    => '' !== trim( $text ),
				'photo'       => $photos > 0,
				'price'       => $stored['price'],
				'stock'       => '' !== $stored['stock'],
				'sizes_said'  => Classifier::mentions_sizes( $text ),
				'size_option' => Classifier::has_size_option( $stored['attributes'] ),
				'code'        => '' !== $stored['sku'] || '' !== $stored['gtin'] || $code_held,
				'category'    => $stored['category'],
			);

			$facts['product'] = $product;
			$facts['listed']  = $stored['listed'];
		}

		$links = array();

		foreach ( Links::in_html( $post->post_content, $site['home'] ) as $target ) {
			if ( $target !== $key ) {
				$links[] = Links::hash( $target );
			}
		}

		return array_merge(
			$base,
			array(
				'type'       => $typed,
				'name'       => (string) $post->post_title,
				'facts'      => $facts,
				'links'      => $links,
				'path_hash'  => Links::hash( $key ),
				'title_hash' => Text::hash( $meta['title'] ),
				'desc_hash'  => Text::hash( $meta['description'] ),
				'text_hash'  => $product ? $product['text_hash'] : '',
				'hidden'     => true === $meta['hidden'] ? 1 : 0,
			)
		);
	}

	/**
	 * @param \WP_Term $term  Term.
	 * @param string   $known Stored hash.
	 * @return array
	 */
	private static function read_term( $term, $known ) {
		$meta  = Meta_Reader::for_term( $term );
		$thumb = (int) get_term_meta( $term->term_id, 'thumbnail_id', true );
		$alts  = self::alts( $thumb ? array( $thumb ) : array() );
		$link  = get_term_link( $term );
		$url   = is_wp_error( $link ) ? '' : (string) $link;
		$home  = home_url( '/' );
		$key   = Links::key( $url, $home );
		$hash  = sha1( (string) wp_json_encode( array( Rules::VERSION, $term->name, $term->slug, $term->description, $meta, $alts, $key ) ) );

		$base = array(
			'post_id' => (int) $term->term_id,
			'hash'    => $hash,
			'same'    => $hash === $known,
		);

		if ( $base['same'] ) {
			return $base;
		}

		$text = Record_Formatter::clean( Content_Extractor::strip_shortcode_tags( $term->description ) );
		$body = self::body_shape( $term->description );

		$facts = array(
			'kind'        => 'term',
			'taxonomy'    => $term->taxonomy,
			'type'        => 'category',
			'topic'       => '',
			'name'        => (string) $term->name,
			'url'         => $url,
			'title'       => $meta['title'],
			'title_exact' => $meta['title_exact'],
			'title_from'  => $meta['title_source'],
			'description' => $meta['description'],
			'desc_from'   => $meta['description_source'],
			'hidden'      => $meta['hidden'],
			'hidden_from' => $meta['hidden_source'],
			'plugin'      => $meta['plugin'],
			'builder'     => '',
			'text_read'   => true,
			'shape_read'  => true,
			'words'       => Text::word_count( $text ),
			'body_h1'     => $body['h1'],
			'images'      => $body['images'] + ( $thumb ? 1 : 0 ),
			'images_bare' => $body['bare'] + count( array_filter( $alts, array( __CLASS__, 'blank' ) ) ),
			'modified'    => 0,
			'link_free'   => true,
			'has_text'    => '' !== $text,
		);

		$links = array();

		foreach ( Links::in_html( $term->description, $home ) as $target ) {
			if ( $target !== $key ) {
				$links[] = Links::hash( $target );
			}
		}

		return array_merge(
			$base,
			array(
				'type'       => 'category',
				'name'       => (string) $term->name,
				'facts'      => $facts,
				'links'      => $links,
				'path_hash'  => Links::hash( $key ),
				'title_hash' => Text::hash( $meta['title'] ),
				'desc_hash'  => Text::hash( $meta['description'] ),
				'text_hash'  => '',
				'hidden'     => true === $meta['hidden'] ? 1 : 0,
			)
		);
	}

	/**
	 * @param string $value Alt text.
	 * @return bool
	 */
	private static function blank( $value ) {
		return '' === trim( (string) $value );
	}

	/**
	 * @param string $html Raw content.
	 * @return array
	 */
	public static function body_shape( $html ) {
		$html = (string) $html;
		$h1   = (int) preg_match_all( '/<h1\b/i', $html );
		$bare = 0;
		$all  = 0;

		if ( preg_match_all( '/<img\b[^>]*>/i', $html, $images ) ) {
			foreach ( $images[0] as $tag ) {
				++$all;

				if ( ! preg_match( '/\balt\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $tag, $alt ) || '' === trim( $alt[1] . ( $alt[2] ?? '' ) ) ) {
					++$bare;
				}
			}
		}

		return array(
			'h1'     => $h1,
			'images' => $all,
			'bare'   => $bare,
		);
	}

	/**
	 * @param \WP_Post $post Post.
	 * @return array
	 */
	private static function image_ids( $post ) {
		$ids   = array();
		$thumb = (int) get_post_meta( $post->ID, '_thumbnail_id', true );

		if ( $thumb > 0 ) {
			$ids[] = $thumb;
		}

		if ( 'product' === $post->post_type ) {
			$gallery = (string) get_post_meta( $post->ID, '_product_image_gallery', true );

			foreach ( array_filter( array_map( 'intval', explode( ',', $gallery ) ) ) as $image ) {
				$ids[] = $image;
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * @param array $posts Posts.
	 * @return void
	 */
	private static function prime_images( array $posts ) {
		$ids = array();

		foreach ( $posts as $post ) {
			$ids = array_merge( $ids, self::image_ids( $post ) );
		}

		if ( $ids ) {
			update_meta_cache( 'post', array_unique( $ids ) );
		}
	}

	/**
	 * @param array $images Attachment ids.
	 * @return array
	 */
	private static function alts( array $images ) {
		$alts = array();

		foreach ( $images as $image ) {
			$alts[ (int) $image ] = (string) get_post_meta( (int) $image, '_wp_attachment_image_alt', true );
		}

		return $alts;
	}

	/**
	 * @param array $posts Posts.
	 * @return array Parent ids with a variation holding a code.
	 */
	private static function variation_codes( array $posts ) {
		global $wpdb;

		$parents = array();

		foreach ( $posts as $post ) {
			if ( 'product' === $post->post_type ) {
				$parents[] = (int) $post->ID;
			}
		}

		if ( ! $parents ) {
			return array();
		}

		$list = implode( ',', $parents );
		$rows = $wpdb->get_col( "SELECT DISTINCT p.post_parent FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE p.post_parent IN ({$list}) AND p.post_type = 'product_variation' AND m.meta_key IN ('_sku', '_global_unique_id') AND m.meta_value <> ''" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return array_fill_keys( array_map( 'intval', (array) $rows ), true );
	}

	/**
	 * @param \WP_Post $post      Product.
	 * @param bool     $code_held Whether a variation holds a product code.
	 * @return array
	 */
	private static function product_inputs( $post, $code_held ) {
		$id       = (int) $post->ID;
		$kind     = wp_get_object_terms( $id, 'product_type', array( 'fields' => 'slugs' ) );
		$kind     = is_wp_error( $kind ) || ! $kind ? 'simple' : (string) $kind[0];
		$raw      = get_post_meta( $id, '_product_attributes', true );
		$names    = array();
		$terms    = get_the_terms( $id, 'product_cat' );
		$terms    = is_array( $terms ) ? $terms : array();
		$default  = (int) get_option( 'default_product_cat' );
		$real     = false;
		$flags    = get_the_terms( $id, 'product_visibility' );
		$unlisted = false;

		foreach ( is_array( $raw ) ? $raw : array() as $slug => $attribute ) {
			$names[] = is_array( $attribute ) && ! empty( $attribute['name'] ) ? (string) $attribute['name'] : (string) $slug;
		}

		foreach ( $terms as $term ) {
			if ( (int) $term->term_id !== $default ) {
				$real = true;
			}
		}

		foreach ( is_array( $flags ) ? $flags : array() as $flag ) {
			if ( 'exclude-from-catalog' === $flag->slug ) {
				$unlisted = true;
			}
		}

		$price = (string) get_post_meta( $id, '_price', true );

		return array(
			'kind'       => $kind,
			'price'      => 'grouped' === $kind || 'external' === $kind && '' === $price ? null : '' !== $price,
			'price_raw'  => $price,
			'stock'      => (string) get_post_meta( $id, '_stock_status', true ),
			'sku'        => (string) get_post_meta( $id, '_sku', true ),
			'gtin'       => (string) get_post_meta( $id, '_global_unique_id', true ),
			'attributes' => $names,
			'category'   => $real,
			'listed'     => $terms && ! $unlisted,
			'code_held'  => $code_held,
		);
	}
}
