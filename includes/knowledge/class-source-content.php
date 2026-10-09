<?php
/**
 * Reads published pages and posts.
 *
 * @package Nili
 */

namespace Nili\Knowledge;

use Nili\Settings;
use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Turns site content into records: shipping policies, returns, sizing guides
 * and the other pages customers actually ask about.
 */
class Source_Content {

	const TYPE = 'content';

	/**
	 * Post types selected for indexing.
	 *
	 * @return array<string>
	 */
	public static function post_types() {
		$types = array();

		if ( Settings::get( 'index_pages' ) ) {
			$types[] = 'page';
		}

		if ( Settings::get( 'index_posts' ) ) {
			$types[] = 'post';
		}

		return $types;
	}

	/**
	 * Count indexable content items.
	 *
	 * @return int
	 */
	public static function total() {
		$types = self::post_types();
		if ( ! $types ) {
			return 0;
		}

		$query = new WP_Query(
			array(
				'post_type'              => $types,
				'post_status'            => 'publish',
				'posts_per_page'         => 1,
				'fields'                 => 'ids',
				'no_found_rows'          => false,
				// Primed, not skipped: the extractor reads builder layouts and
				// custom fields out of postmeta, and a cold cache turns that into
				// a separate query per field per post.
				'update_post_meta_cache' => true,
				'update_post_term_cache' => false,
			)
		);

		return (int) $query->found_posts;
	}

	/**
	 * Fetch one page of content, already formatted and chunked.
	 *
	 * @param int $page     1-based page number.
	 * @param int $per_page Posts per page.
	 * @return array{records:array,total_pages:int}
	 */
	public static function page( $page, $per_page = 20 ) {
		$types = self::post_types();
		if ( ! $types ) {
			return array(
				'records'     => array(),
				'total_pages' => 0,
			);
		}

		$query = new WP_Query(
			array(
				'post_type'              => $types,
				'post_status'            => 'publish',
				'posts_per_page'         => max( 1, (int) $per_page ),
				'paged'                  => max( 1, (int) $page ),
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'ignore_sticky_posts'    => true,
				// Primed, not skipped: the extractor reads builder layouts and
				// custom fields out of postmeta, and a cold cache turns that into
				// a separate query per field per post.
				'update_post_meta_cache' => true,
				'update_post_term_cache' => false,
			)
		);

		$records = array();

		foreach ( $query->posts as $post ) {
			if ( self::is_excluded( $post ) ) {
				continue;
			}

			// Where the text actually lives, post_content for a Gutenberg
			// page, postmeta for anything built with a builder, plus whatever
			// the shop keeps in custom fields.
			$body = Content_Extractor::text( $post );

			if ( mb_strlen( $body ) < 40 ) {
				continue;
			}

			$chunks = Chunker::split( $body );
			$total  = count( $chunks );

			foreach ( $chunks as $index => $chunk ) {
				$record                = Record_Formatter::content( $post, $chunk, $index + 1, $total );
				$record['source_type'] = self::TYPE;
				$record['source_id']   = (string) $post->ID;
				$record['chunk_index'] = $index;

				$records[] = $record;
			}
		}

		return array(
			'records'     => $records,
			'total_pages' => (int) $query->max_num_pages,
		);
	}

	/**
	 * Skip pages that would only confuse the assistant.
	 *
	 * @param \WP_Post $post Post object.
	 * @return bool
	 */
	private static function is_excluded( $post ) {
		if ( '' !== (string) $post->post_password ) {
			return true;
		}

		if ( get_post_meta( $post->ID, '_nili_exclude', true ) ) {
			return true;
		}

		// Cart, checkout and account pages are interactive, not informational.
		if ( function_exists( 'wc_get_page_id' ) ) {
			$functional = array(
				(int) wc_get_page_id( 'cart' ),
				(int) wc_get_page_id( 'checkout' ),
				(int) wc_get_page_id( 'myaccount' ),
			);

			if ( in_array( (int) $post->ID, $functional, true ) ) {
				return true;
			}
		}

		return false;
	}
}
