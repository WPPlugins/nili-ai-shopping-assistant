<?php
/**
 * @package Nili
 */

namespace Nili\Seo;

defined( 'ABSPATH' ) || exit;

class Check_Text {

	/**
	 * @param string $type Page type.
	 * @return string
	 */
	public static function type_label( $type ) {
		$labels = array(
			'product'  => __( 'Product', 'nili-ai-shopping-assistant' ),
			'policy'   => __( 'Policy', 'nili-ai-shopping-assistant' ),
			'page'     => __( 'Page', 'nili-ai-shopping-assistant' ),
			'post'     => __( 'Blog post', 'nili-ai-shopping-assistant' ),
			'category' => __( 'Category', 'nili-ai-shopping-assistant' ),
		);

		return isset( $labels[ $type ] ) ? $labels[ $type ] : $labels['page'];
	}

	/**
	 * @param string $type Page type.
	 * @return string
	 */
	public static function type_sentence( $type ) {
		$labels = array(
			'product'  => __( 'Product page', 'nili-ai-shopping-assistant' ),
			'policy'   => __( 'Policy page', 'nili-ai-shopping-assistant' ),
			'page'     => __( 'Page', 'nili-ai-shopping-assistant' ),
			'post'     => __( 'Blog post', 'nili-ai-shopping-assistant' ),
			'category' => __( 'Category page', 'nili-ai-shopping-assistant' ),
		);

		return isset( $labels[ $type ] ) ? $labels[ $type ] : $labels['page'];
	}

	/**
	 * @param string $id         Check.
	 * @param int    $unanswered Unanswered questions on the page.
	 * @return string
	 */
	public static function job_label( $id, $unanswered = 0 ) {
		if ( 'question' === $id ) {
			return sprintf(
				/* translators: %s: number of people. */
				_n( 'Does not answer a question %s person asked', 'Does not answer a question %s people asked', (int) $unanswered, 'nili-ai-shopping-assistant' ),
				number_format_i18n( (int) $unanswered )
			);
		}

		$fail = self::fail(
			array(
				'id'   => $id,
				'data' => array( 'missing' => 2 ),
			),
			array()
		);

		return $fail['title'];
	}

	/**
	 * @param array $result Check result.
	 * @param array $facts  Page facts.
	 * @return array Title, detail and tag.
	 */
	public static function fail( array $result, array $facts ) {
		$data = isset( $result['data'] ) ? (array) $result['data'] : array();
		$also = self::also( $data );

		switch ( $result['id'] ) {
			case 'hidden':
				if ( ! empty( $data['store'] ) ) {
					return self::line( __( 'Your whole store is hidden from Google', 'nili-ai-shopping-assistant' ), __( 'Your Reading settings ask search engines to stay away from every page.', 'nili-ai-shopping-assistant' ), 'google' );
				}

				return self::line( __( 'Hidden from Google', 'nili-ai-shopping-assistant' ), __( 'This page is set not to appear in search. Change it where your SEO plugin keeps its settings for this page.', 'nili-ai-shopping-assistant' ), 'google' );

			case 'title':
				return self::line( __( 'No title', 'nili-ai-shopping-assistant' ), __( 'Google has nothing to show as the headline. Add a title in the editor.', 'nili-ai-shopping-assistant' ), 'google' );

			case 'dup_title':
				return self::line( __( 'Same title as another page', 'nili-ai-shopping-assistant' ), $also, 'google' );

			case 'question':
				$count = (int) ( $data['top'] ?? 0 );

				return array(
					'title'  => __( 'Does not answer a common question', 'nili-ai-shopping-assistant' ),
					'detail' => sprintf(
						/* translators: 1: number of shoppers, 2: their question. */
						_n( '%1$s shopper asked: "%2$s" Add the answer to this page.', '%1$s shoppers asked: "%2$s" Add the answer to this page.', $count, 'nili-ai-shopping-assistant' ),
						number_format_i18n( $count ),
						(string) ( $data['q'] ?? '' )
					),
					'tag'    => sprintf(
						/* translators: %s: number of shoppers. */
						__( '%s asked', 'nili-ai-shopping-assistant' ),
						number_format_i18n( $count )
					),
				);

			case 'description':
				$detail = '' === (string) ( $facts['plugin'] ?? '' )
					? __( 'WordPress has no place for this, so it needs an SEO plugin. Then write one or two sentences so you choose what Google shows.', 'nili-ai-shopping-assistant' )
					: __( 'Write one or two sentences so you choose what Google shows.', 'nili-ai-shopping-assistant' );

				return self::line( __( 'No search description', 'nili-ai-shopping-assistant' ), $detail, 'page' );

			case 'title_length':
				return self::line( __( 'Title is too long for Google to show', 'nili-ai-shopping-assistant' ), __( 'Google cuts off long titles. Put what matters first and shorten the rest.', 'nili-ai-shopping-assistant' ), 'google' );

			case 'heading':
				if ( 'several' === ( $data['kind'] ?? '' ) ) {
					return self::line( __( 'More than one main heading', 'nili-ai-shopping-assistant' ), __( 'The page title is already the main heading, and the text adds another. Change the one in the text to a smaller heading.', 'nili-ai-shopping-assistant' ), 'page' );
				}

				return self::line( __( 'No main heading', 'nili-ai-shopping-assistant' ), __( 'Give this page a clear title. Your theme shows it as the main heading.', 'nili-ai-shopping-assistant' ), 'page' );

			case 'thin':
				$words = (int) ( $data['words'] ?? 0 );

				return self::line(
					__( 'Not much detail for this type of page', 'nili-ai-shopping-assistant' ),
					sprintf(
						/* translators: %s: number of words. */
						_n( 'It has %s word. A little more would help shoppers and Google.', 'It has %s words. A little more would help shoppers and Google.', $words, 'nili-ai-shopping-assistant' ),
						number_format_i18n( $words )
					),
					'page'
				);

			case 'pictures':
				$bare = (int) ( $data['missing'] ?? 0 );

				return self::line(
					sprintf(
						/* translators: %s: number of pictures. */
						_n( '%s picture has no description', '%s pictures have no description', $bare, 'nili-ai-shopping-assistant' ),
						number_format_i18n( $bare )
					),
					__( 'Helps people using screen readers, and helps image search', 'nili-ai-shopping-assistant' ),
					'page'
				);

			case 'links_in':
				return self::line( __( 'No links to it from other pages', 'nili-ai-shopping-assistant' ), __( 'Nili found no link to this page in your menus or in the text of other pages.', 'nili-ai-shopping-assistant' ), 'page' );

			case 'dup_desc':
				return self::line( __( 'Same search description as another page', 'nili-ai-shopping-assistant' ), $also, 'google' );

			case 'dup_text':
				return self::line( __( 'Same text as another product', 'nili-ai-shopping-assistant' ), $also, 'product' );

			case 'stale':
				$days = (int) ( $data['days'] ?? 0 );

				return self::line(
					__( 'Not updated in over a year', 'nili-ai-shopping-assistant' ),
					sprintf(
						/* translators: %s: number of days. */
						_n( 'Last changed %s day ago. Check it is still true.', 'Last changed %s days ago. Check it is still true.', $days, 'nili-ai-shopping-assistant' ),
						number_format_i18n( $days )
					),
					'page'
				);

			case 'p_text':
				return self::line( __( 'No product description', 'nili-ai-shopping-assistant' ), __( 'Say what it is, what it is made of and who it suits.', 'nili-ai-shopping-assistant' ), 'product' );

			case 'p_photo':
				return self::line( __( 'No photo', 'nili-ai-shopping-assistant' ), __( 'Add a main image. Products without one look unfinished in search.', 'nili-ai-shopping-assistant' ), 'product' );

			case 'p_price':
				return self::line( __( 'No price', 'nili-ai-shopping-assistant' ), __( 'A product with no price cannot be bought or shown as a product in Google.', 'nili-ai-shopping-assistant' ), 'product' );

			case 'p_stock':
				return self::line( __( 'Stock is not shown', 'nili-ai-shopping-assistant' ), __( 'Set the stock status so shoppers and Google know it is available.', 'nili-ai-shopping-assistant' ), 'product' );

			case 'p_sizes':
				return self::line( __( 'Sizes are in the text, not in product options', 'nili-ai-shopping-assistant' ), __( 'Shoppers cannot filter by size, and Google cannot read it.', 'nili-ai-shopping-assistant' ), 'product' );

			case 'p_code':
				return self::line( __( 'No product code for Google', 'nili-ai-shopping-assistant' ), __( 'Add the barcode or manufacturer code, so Google can match it.', 'nili-ai-shopping-assistant' ), 'google' );

			case 'p_category':
				return self::line( __( 'Not in a category', 'nili-ai-shopping-assistant' ), __( 'Categories give shoppers and Google a way to reach it.', 'nili-ai-shopping-assistant' ), 'product' );
		}

		return self::line( (string) $result['id'], '', 'page' );
	}

	/**
	 * @param array $result Check result.
	 * @return string
	 */
	public static function pass( array $result ) {
		$listed = isset( $result['data']['listed'] ) ? $result['data']['listed'] : '';
		$linked = __( 'Linked from other pages', 'nili-ai-shopping-assistant' );

		if ( 'category' === $listed ) {
			$linked = __( 'Linked from its category', 'nili-ai-shopping-assistant' );
		} elseif ( 'shop' === $listed ) {
			$linked = __( 'Listed in your shop', 'nili-ai-shopping-assistant' );
		}

		$labels = array(
			'hidden'       => __( 'Google can find this page', 'nili-ai-shopping-assistant' ),
			'title'        => __( 'Has a clear title', 'nili-ai-shopping-assistant' ),
			'dup_title'    => __( 'Title is not used anywhere else', 'nili-ai-shopping-assistant' ),
			'question'     => __( 'Shoppers got answers here', 'nili-ai-shopping-assistant' ),
			'description'  => __( 'Has a search description', 'nili-ai-shopping-assistant' ),
			'title_length' => __( 'Title fits on Google', 'nili-ai-shopping-assistant' ),
			'heading'      => __( 'One main heading', 'nili-ai-shopping-assistant' ),
			'thin'         => __( 'Enough detail for this type of page', 'nili-ai-shopping-assistant' ),
			'pictures'     => __( 'Pictures are described', 'nili-ai-shopping-assistant' ),
			'links_in'     => $linked,
			'dup_desc'     => __( 'Search description is not used anywhere else', 'nili-ai-shopping-assistant' ),
			'dup_text'     => __( 'Not a copy of another product', 'nili-ai-shopping-assistant' ),
			'stale'        => __( 'Updated in the last year', 'nili-ai-shopping-assistant' ),
			'p_text'       => __( 'Has a product description', 'nili-ai-shopping-assistant' ),
			'p_photo'      => __( 'Has a photo', 'nili-ai-shopping-assistant' ),
			'p_price'      => __( 'Has a price', 'nili-ai-shopping-assistant' ),
			'p_stock'      => __( 'Stock is shown', 'nili-ai-shopping-assistant' ),
			'p_sizes'      => __( 'Sizes are in product options', 'nili-ai-shopping-assistant' ),
			'p_code'       => __( 'Has a product code', 'nili-ai-shopping-assistant' ),
			'p_category'   => __( 'In a category', 'nili-ai-shopping-assistant' ),
		);

		return isset( $labels[ $result['id'] ] ) ? $labels[ $result['id'] ] : (string) $result['id'];
	}

	/**
	 * @param array $result Check result.
	 * @return string
	 */
	public static function unknown( array $result ) {
		$labels = array(
			'hidden'       => __( 'Whether Google can find this page', 'nili-ai-shopping-assistant' ),
			'description'  => __( 'Search description', 'nili-ai-shopping-assistant' ),
			'title_length' => __( 'Whether the title fits on Google', 'nili-ai-shopping-assistant' ),
			'heading'      => __( 'Main heading', 'nili-ai-shopping-assistant' ),
			'thin'         => __( 'Enough detail for this type of page', 'nili-ai-shopping-assistant' ),
			'pictures'     => __( 'Picture descriptions', 'nili-ai-shopping-assistant' ),
			'links_in'     => __( 'Links from other pages', 'nili-ai-shopping-assistant' ),
			'live_price'   => __( 'Live price matches what Google is told', 'nili-ai-shopping-assistant' ),
		);

		return isset( $labels[ $result['id'] ] ) ? $labels[ $result['id'] ] : (string) $result['id'];
	}

	/**
	 * @param string $tag Tag key.
	 * @return string
	 */
	public static function tag_label( $tag ) {
		$labels = array(
			'page'    => __( 'Page', 'nili-ai-shopping-assistant' ),
			'product' => __( 'Product', 'nili-ai-shopping-assistant' ),
			'google'  => __( 'Google', 'nili-ai-shopping-assistant' ),
		);

		return isset( $labels[ $tag ] ) ? $labels[ $tag ] : (string) $tag;
	}

	/**
	 * @param array $data Duplicate details.
	 * @return string
	 */
	private static function also( array $data ) {
		if ( empty( $data['name'] ) ) {
			return '';
		}

		$others = (int) ( $data['others'] ?? 1 );

		if ( $others > 1 ) {
			return sprintf(
				/* translators: 1: page name, 2: number of further pages. */
				__( 'Also used on %1$s and %2$s more.', 'nili-ai-shopping-assistant' ),
				(string) $data['name'],
				number_format_i18n( $others - 1 )
			);
		}

		return sprintf(
			/* translators: %s: page name. */
			__( 'Also used on %s.', 'nili-ai-shopping-assistant' ),
			(string) $data['name']
		);
	}

	/**
	 * @param string $title  Title.
	 * @param string $detail Detail.
	 * @param string $tag    Tag key.
	 * @return array
	 */
	private static function line( $title, $detail, $tag ) {
		return array(
			'title'  => $title,
			'detail' => $detail,
			'tag'    => self::tag_label( $tag ),
		);
	}
}
