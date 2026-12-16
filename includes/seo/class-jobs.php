<?php
/**
 * @package Nili
 */

namespace Nili\Seo;

defined( 'ABSPATH' ) || exit;

class Jobs {

	const LIMIT = 5;

	const MUST_CHECKS = array( 'hidden', 'title', 'dup_title' );

	const WORTH_CHECKS = array( 'description', 'title_length', 'heading', 'thin', 'pictures', 'links_in', 'dup_desc', 'dup_text', 'stale', 'p_text', 'p_photo', 'p_price', 'p_stock', 'p_sizes', 'p_code', 'p_category' );

	/**
	 * @param array $jobs Jobs with must, shoppers and pages.
	 * @return array Top jobs in order.
	 */
	public static function rank( array $jobs ) {
		usort(
			$jobs,
			static function ( $a, $b ) {
				return ( (int) $b['must'] <=> (int) $a['must'] )
					?: ( (int) $b['shoppers'] <=> (int) $a['shoppers'] )
					?: ( (int) $b['pages'] <=> (int) $a['pages'] );
			}
		);

		return array_slice( $jobs, 0, self::LIMIT );
	}

	/**
	 * @param array $checks       Failing checks with counts.
	 * @param array $gaps         Unanswered question groups.
	 * @param bool  $store_hidden Whether the whole store is hidden from Google.
	 * @param bool  $can_describe Whether the owner has a place to write search descriptions.
	 * @return array
	 */
	public static function build( array $checks, array $gaps, $store_hidden, $can_describe ) {
		$jobs = array();

		if ( $store_hidden ) {
			$jobs[] = array(
				'must'     => 1,
				'shoppers' => PHP_INT_MAX,
				'pages'    => PHP_INT_MAX,
				'title'    => __( 'Your whole store is hidden from Google', 'nili-ai-shopping-assistant' ),
				'why'      => __( 'Your Reading settings ask search engines to stay away. Nothing else on this list matters until that is off', 'nili-ai-shopping-assistant' ),
				'action'   => __( 'Open Reading settings', 'nili-ai-shopping-assistant' ),
				'href'     => admin_url( 'options-reading.php' ),
			);

			unset( $checks['hidden'] );
		}

		foreach ( self::MUST_CHECKS as $id ) {
			if ( isset( $checks[ $id ] ) ) {
				$jobs[] = self::page_job( $id, $checks[ $id ], 1 );
			}
		}

		foreach ( $gaps as $gap ) {
			$jobs[] = self::question_job( $gap );
		}

		foreach ( self::WORTH_CHECKS as $id ) {
			if ( ! isset( $checks[ $id ] ) ) {
				continue;
			}

			if ( 'description' === $id && ! $can_describe ) {
				$job = self::describe_job( $checks[ $id ] );

				if ( $job ) {
					$jobs[] = $job;
				}

				continue;
			}

			$jobs[] = self::page_job( $id, $checks[ $id ], 0 );
		}

		return self::rank( $jobs );
	}

	/**
	 * @param array $check Counts.
	 * @return array|null
	 */
	private static function describe_job( array $check ) {
		if ( ! current_user_can( 'install_plugins' ) ) {
			return null;
		}

		return array(
			'must'     => 0,
			'shoppers' => (int) $check['asked'],
			'pages'    => (int) $check['pages'],
			'title'    => __( 'Add an SEO plugin so you can write search descriptions', 'nili-ai-shopping-assistant' ),
			'why'      => sprintf(
				/* translators: %s: number of pages. */
				_n( 'WordPress has no place to write one, so %s page has none and Google is guessing', 'WordPress has no place to write one, so %s pages have none and Google is guessing', (int) $check['pages'], 'nili-ai-shopping-assistant' ),
				number_format_i18n( (int) $check['pages'] )
			),
			'action'   => __( 'Find a plugin', 'nili-ai-shopping-assistant' ),
			'href'     => admin_url( 'plugin-install.php?s=seo&tab=search&type=term' ),
		);
	}

	/**
	 * @param array $gap Question group.
	 * @return array
	 */
	private static function question_job( array $gap ) {
		$target = $gap['target'];
		$count  = (int) $gap['count'];

		return array(
			'must'     => Rules::MUST === Rules::question_level( $count, (bool) $target ) ? 1 : 0,
			'shoppers' => $count,
			'pages'    => 1,
			'title'    => $target
				? sprintf(
					/* translators: %s: page name. */
					__( 'Shoppers asked something %s does not answer', 'nili-ai-shopping-assistant' ),
					$target['name']
				)
				: __( 'Shoppers asked about something your site does not cover', 'nili-ai-shopping-assistant' ),
			'quote'    => self::quote( $gap['q'] ),
			'why'      => $target
				? sprintf(
					/* translators: %s: number of shoppers. */
					_n( '%s shopper asked in the last 30 days, and no page answers it', '%s shoppers asked in the last 30 days, and no page answers it', $count, 'nili-ai-shopping-assistant' ),
					number_format_i18n( $count )
				)
				: sprintf(
					/* translators: %s: number of shoppers. */
					_n( '%s shopper asked in the last 30 days. It may need a new page, or it may be something you do not sell', '%s shoppers asked in the last 30 days. It may need a new page, or it may be something you do not sell', $count, 'nili-ai-shopping-assistant' ),
					number_format_i18n( $count )
				),
			'action'   => $target ? __( 'Open page', 'nili-ai-shopping-assistant' ) : __( 'Add a new page', 'nili-ai-shopping-assistant' ),
			'href'     => $target ? Report::page_url( $target['kind'], $target['id'] ) : admin_url( 'post-new.php?post_type=page' ),
			'ids'      => isset( $gap['ids'] ) ? (array) $gap['ids'] : array(),
			'q'        => $gap['q'],
			'target'   => $target && 'post' === ( $target['kind'] ?? '' ) ? array(
				'id'   => (int) $target['id'],
				'name' => (string) $target['name'],
			) : null,
		);
	}

	/**
	 * @param string $question A shopper's words.
	 * @return string
	 */
	public static function quote( $question ) {
		return sprintf(
			/* translators: %s: a shopper's own words, shown as a quotation. */
			__( 'A shopper wrote: "%s"', 'nili-ai-shopping-assistant' ),
			$question
		);
	}

	/**
	 * @param string $id    Check.
	 * @param array  $check Counts.
	 * @param int    $must  Whether this is a Must fix.
	 * @return array
	 */
	private static function page_job( $id, array $check, $must ) {
		$pages    = (int) $check['pages'];
		$products = (int) $check['products'] === $pages;
		$words    = self::words( $id, $pages, $products );
		$sample   = Store::sample( $id, 3 );
		$single   = 1 === $pages && $sample;
		$names    = wp_list_pluck( $sample, 'title' );

		return array(
			'must'     => (int) $must,
			'shoppers' => (int) $check['asked'],
			'pages'    => $pages,
			'title'    => $words['title'],
			'why'      => 'hidden' === $id && $names
				? sprintf(
					/* translators: %s: list of page names. */
					_n( '%s is set not to appear in search', '%s are set not to appear in search', count( $names ), 'nili-ai-shopping-assistant' ),
					self::names( $names, $pages )
				)
				: $words['why'],
			'action'   => $single
				? __( 'Open page', 'nili-ai-shopping-assistant' )
				: ( $products ? __( 'See products', 'nili-ai-shopping-assistant' ) : __( 'See pages', 'nili-ai-shopping-assistant' ) ),
			'href'     => $single
				? Report::page_url( 'category' === $sample[0]['page_type'] ? 'term' : 'post', (int) $sample[0]['post_id'] )
				: Report::view_url(
					array(
						'seo'   => 'pages',
						'issue' => $id,
						'type'  => $products ? 'product' : '',
					)
				),
		);
	}

	/**
	 * @param array $names Page names.
	 * @param int   $total Pages affected.
	 * @return string
	 */
	private static function names( array $names, $total ) {
		$list = implode( ', ', $names );

		if ( $total > count( $names ) ) {
			return sprintf(
				/* translators: 1: list of page names, 2: number of further pages. */
				__( '%1$s and %2$s more', 'nili-ai-shopping-assistant' ),
				$list,
				number_format_i18n( $total - count( $names ) )
			);
		}

		return $list;
	}

	/**
	 * @param string $id       Check.
	 * @param int    $count    Pages.
	 * @param bool   $products Whether all of them are products.
	 * @return array
	 */
	private static function words( $id, $count, $products ) {
		$n = number_format_i18n( $count );

		switch ( $id ) {
			case 'hidden':
				/* translators: %s: number of pages. */
				$title = sprintf( _n( '%s page is hidden from Google', '%s pages are hidden from Google', $count, 'nili-ai-shopping-assistant' ), $n );
				$why   = __( 'They are set not to appear in search', 'nili-ai-shopping-assistant' );
				break;

			case 'title':
				/* translators: %s: number of pages. */
				$title = sprintf( _n( '%s page has no title', '%s pages have no title', $count, 'nili-ai-shopping-assistant' ), $n );
				$why   = __( 'Google has nothing to show as the headline', 'nili-ai-shopping-assistant' );
				break;

			case 'dup_title':
				/* translators: %s: number of pages. */
				$title = sprintf( _n( '%s page has the same title as another', '%s pages have the same title as another', $count, 'nili-ai-shopping-assistant' ), $n );
				$why   = __( 'Google cannot tell them apart, so they compete with each other', 'nili-ai-shopping-assistant' );
				break;

			case 'description':
				$title = $products
					/* translators: %s: number of products. */
					? sprintf( _n( 'Write a search description for %s product', 'Write search descriptions for %s products', $count, 'nili-ai-shopping-assistant' ), $n )
					/* translators: %s: number of pages. */
					: sprintf( _n( 'Write a search description for %s page', 'Write search descriptions for %s pages', $count, 'nili-ai-shopping-assistant' ), $n );
				$why   = __( 'Google is guessing what to show under their names', 'nili-ai-shopping-assistant' );
				break;

			case 'title_length':
				/* translators: %s: number of titles. */
				$title = sprintf( _n( 'Shorten %s title Google would cut off', 'Shorten %s titles Google would cut off', $count, 'nili-ai-shopping-assistant' ), $n );
				$why   = __( 'The end of a long title does not show in search', 'nili-ai-shopping-assistant' );
				break;

			case 'heading':
				/* translators: %s: number of pages. */
				$title = sprintf( _n( 'Fix the main heading on %s page', 'Fix the main heading on %s pages', $count, 'nili-ai-shopping-assistant' ), $n );
				$why   = __( 'Each page reads best with one clear main heading', 'nili-ai-shopping-assistant' );
				break;

			case 'thin':
				/* translators: %s: number of pages. */
				$title = sprintf( _n( 'Add more detail to %s page', 'Add more detail to %s pages', $count, 'nili-ai-shopping-assistant' ), $n );
				$why   = __( 'There is little here for a shopper or for Google to go on', 'nili-ai-shopping-assistant' );
				break;

			case 'pictures':
				/* translators: %s: number of pages. */
				$title = sprintf( _n( 'Describe the pictures on %s page', 'Describe the pictures on %s pages', $count, 'nili-ai-shopping-assistant' ), $n );
				$why   = __( 'Helps people using screen readers, and helps image search', 'nili-ai-shopping-assistant' );
				break;

			case 'links_in':
				/* translators: %s: number of pages. */
				$title = sprintf( _n( 'Link to %s page from your other pages', 'Link to %s pages from your other pages', $count, 'nili-ai-shopping-assistant' ), $n );
				$why   = __( 'Nili found no link to them in your menus or in the text of other pages', 'nili-ai-shopping-assistant' );
				break;

			case 'dup_desc':
				/* translators: %s: number of pages. */
				$title = sprintf( _n( 'Rewrite the search description on %s page', 'Rewrite the search description on %s pages', $count, 'nili-ai-shopping-assistant' ), $n );
				$why   = __( 'The same description appears on more than one page', 'nili-ai-shopping-assistant' );
				break;

			case 'dup_text':
				/* translators: %s: number of products. */
				$title = sprintf( _n( 'Rewrite the text on %s product', 'Rewrite the text on %s products', $count, 'nili-ai-shopping-assistant' ), $n );
				$why   = __( 'Their description is an exact copy of another product', 'nili-ai-shopping-assistant' );
				break;

			case 'stale':
				/* translators: %s: number of policy pages. */
				$title = sprintf( _n( 'Review %s policy page', 'Review %s policy pages', $count, 'nili-ai-shopping-assistant' ), $n );
				$why   = __( 'Not updated in over a year', 'nili-ai-shopping-assistant' );
				break;

			case 'p_text':
				/* translators: %s: number of products. */
				$title = sprintf( _n( 'Write a description for %s product', 'Write descriptions for %s products', $count, 'nili-ai-shopping-assistant' ), $n );
				$why   = __( 'Neither shoppers nor Google can tell what these are', 'nili-ai-shopping-assistant' );
				break;

			case 'p_photo':
				/* translators: %s: number of products. */
				$title = sprintf( _n( 'Add a photo to %s product', 'Add photos to %s products', $count, 'nili-ai-shopping-assistant' ), $n );
				$why   = __( 'Google shows products with a picture first', 'nili-ai-shopping-assistant' );
				break;

			case 'p_price':
				/* translators: %s: number of products. */
				$title = sprintf( _n( 'Set a price on %s product', 'Set prices on %s products', $count, 'nili-ai-shopping-assistant' ), $n );
				$why   = __( 'A product with no price cannot be bought or shown as a product in Google', 'nili-ai-shopping-assistant' );
				break;

			case 'p_stock':
				/* translators: %s: number of products. */
				$title = sprintf( _n( 'Set the stock status on %s product', 'Set the stock status on %s products', $count, 'nili-ai-shopping-assistant' ), $n );
				$why   = __( 'Shoppers and Google cannot tell whether these are available', 'nili-ai-shopping-assistant' );
				break;

			case 'p_sizes':
				/* translators: %s: number of products. */
				$title = sprintf( _n( 'Move sizes into options on %s product', 'Move sizes into options on %s products', $count, 'nili-ai-shopping-assistant' ), $n );
				$why   = __( 'Shoppers cannot filter by size, and Google cannot read it', 'nili-ai-shopping-assistant' );
				break;

			case 'p_code':
				/* translators: %s: number of products. */
				$title = sprintf( _n( 'Add a product code to %s product', 'Add product codes to %s products', $count, 'nili-ai-shopping-assistant' ), $n );
				$why   = __( 'A barcode or product code helps Google match the product', 'nili-ai-shopping-assistant' );
				break;

			default:
				/* translators: %s: number of products. */
				$title = sprintf( _n( 'Put %s product in a category', 'Put %s products in a category', $count, 'nili-ai-shopping-assistant' ), $n );
				$why   = __( 'Categories give shoppers and Google a way to reach them', 'nili-ai-shopping-assistant' );
				break;
		}

		return array(
			'title' => $title,
			'why'   => $why,
		);
	}
}
