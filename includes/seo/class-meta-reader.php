<?php
/**
 * @package Nili
 */

namespace Nili\Seo;

defined( 'ABSPATH' ) || exit;

class Meta_Reader {

	const WORDPRESS = 'wordpress';

	const AIOSEO_COLUMNS = array( 'title', 'description', 'robots_default', 'robots_noindex' );

	private static $aioseo_rows = array();

	private static $aioseo_ready = null;

	/**
	 * @return string
	 */
	public static function active() {
		if ( class_exists( 'RankMath' ) || defined( 'RANK_MATH_VERSION' ) ) {
			return 'rank-math';
		}

		if ( defined( 'WPSEO_VERSION' ) ) {
			return 'yoast';
		}

		if ( defined( 'AIOSEO_VERSION' ) ) {
			return 'aioseo';
		}

		if ( defined( 'SEOPRESS_VERSION' ) ) {
			return 'seopress';
		}

		return '';
	}

	/**
	 * @param string $source Plugin key.
	 * @return string
	 */
	public static function label( $source ) {
		$labels = array(
			'rank-math' => 'Rank Math',
			'yoast'     => 'Yoast SEO',
			'aioseo'    => 'All in One SEO',
			'seopress'  => 'SEOPress',
		);

		return isset( $labels[ $source ] ) ? $labels[ $source ] : __( 'WordPress', 'nili-ai-shopping-assistant' );
	}

	/**
	 * @param array $post_ids Post ids.
	 * @return void
	 */
	public static function prime( array $post_ids ) {
		global $wpdb;

		self::$aioseo_rows = array();

		if ( 'aioseo' !== self::active() || ! $post_ids || ! self::aioseo_ready() ) {
			return;
		}

		$table = $wpdb->prefix . 'aioseo_posts';
		$ids   = implode( ',', array_map( 'intval', $post_ids ) );
		$rows  = $wpdb->get_results( "SELECT post_id, title, description, robots_default, robots_noindex FROM {$table} WHERE post_id IN ({$ids})", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		foreach ( (array) $rows as $row ) {
			self::$aioseo_rows[ (int) $row['post_id'] ] = $row;
		}
	}

	/**
	 * @param int    $post_id Post id.
	 * @param string $name    Page name.
	 * @param bool   $front   Whether this is the front page.
	 * @return array
	 */
	public static function for_post( $post_id, $name, $front ) {
		$plugin = self::active();

		return self::resolve( $plugin, self::interpret( $plugin, self::stored_post( $plugin, (int) $post_id ) ), self::vars( $name, $front ) );
	}

	/**
	 * @param \WP_Term $term Term.
	 * @return array
	 */
	public static function for_term( $term ) {
		$plugin = self::active();
		$reader = 'yoast' === $plugin ? 'yoast-term' : $plugin;

		return self::resolve( $plugin, self::interpret( $reader, self::stored_term( $plugin, $term ) ), self::vars( $term->name, false ) );
	}

	/**
	 * @param string $reader Stored layout.
	 * @param array  $stored Stored values.
	 * @return array Title, description and noindex, each null when no value is stored for this page.
	 */
	public static function interpret( $reader, array $stored ) {
		$found = array(
			'title'       => null,
			'description' => null,
			'hidden'      => null,
			'unknown'     => false,
		);

		$read = static function ( $key ) use ( $stored ) {
			$value = isset( $stored[ $key ] ) && is_scalar( $stored[ $key ] ) ? trim( (string) $stored[ $key ] ) : '';

			return '' === $value ? null : $value;
		};

		switch ( $reader ) {
			case 'rank-math':
				$found['title']       = $read( 'rank_math_title' );
				$found['description'] = $read( 'rank_math_description' );
				$robots               = isset( $stored['rank_math_robots'] ) ? $stored['rank_math_robots'] : array();

				if ( is_array( $robots ) && in_array( 'noindex', $robots, true ) ) {
					$found['hidden'] = true;
				} elseif ( is_array( $robots ) && in_array( 'index', $robots, true ) ) {
					$found['hidden'] = false;
				}
				break;

			case 'yoast':
				$found['title']       = $read( '_yoast_wpseo_title' );
				$found['description'] = $read( '_yoast_wpseo_metadesc' );
				$noindex              = $read( '_yoast_wpseo_meta-robots-noindex' );

				if ( '1' === $noindex ) {
					$found['hidden'] = true;
				} elseif ( '2' === $noindex ) {
					$found['hidden'] = false;
				}
				break;

			case 'yoast-term':
				$found['title']       = $read( 'wpseo_title' );
				$found['description'] = $read( 'wpseo_desc' );
				$noindex              = $read( 'wpseo_noindex' );

				if ( 'noindex' === $noindex ) {
					$found['hidden'] = true;
				} elseif ( 'index' === $noindex ) {
					$found['hidden'] = false;
				}
				break;

			case 'aioseo':
				$found['title']       = $read( 'title' );
				$found['description'] = $read( 'description' );

				if ( null === $read( 'robots_default' ) || '1' === $read( 'robots_default' ) ) {
					$found['unknown'] = true;
				} else {
					$found['hidden'] = '1' === $read( 'robots_noindex' );
				}
				break;

			case 'seopress':
				$found['title']       = $read( '_seopress_titles_title' );
				$found['description'] = $read( '_seopress_titles_desc' );
				$found['unknown']     = null !== $read( '_seopress_robots_index' );
				break;
		}

		return $found;
	}

	/**
	 * @param string $plugin Plugin key.
	 * @param array  $found  Interpreted values.
	 * @param array  $vars   Page and site names.
	 * @return array
	 */
	public static function resolve( $plugin, array $found, array $vars ) {
		$source = '' === $plugin ? self::WORDPRESS : $plugin;
		$title  = self::wordpress_title( $vars );
		$exact  = true;
		$from   = self::WORDPRESS;

		if ( null !== $found['title'] ) {
			$expanded = self::expand( $found['title'], $vars, $plugin );
			$title    = $expanded['text'];
			$exact    = $expanded['exact'];
			$from     = $source;
		}

		$hidden      = false;
		$hidden_from = self::WORDPRESS;

		if ( $found['unknown'] ) {
			$hidden      = null;
			$hidden_from = $source;
		} elseif ( null !== $found['hidden'] ) {
			$hidden      = (bool) $found['hidden'];
			$hidden_from = $source;
		}

		$description = null === $found['description'] ? '' : self::expand( $found['description'], $vars, $plugin );

		return array(
			'title'              => $title,
			'title_exact'        => $exact,
			'title_source'       => $from,
			'description'        => is_array( $description ) ? $description['text'] : '',
			'description_source' => is_array( $description ) ? $source : self::WORDPRESS,
			'hidden'             => $hidden,
			'hidden_source'      => $hidden_from,
			'plugin'             => $plugin,
		);
	}

	/**
	 * @param string $name    Page name.
	 * @param bool   $front   Whether this is the front page.
	 * @return array
	 */
	private static function vars( $name, $front ) {
		return array(
			'name'    => (string) $name,
			'site'    => (string) get_bloginfo( 'name' ),
			'tagline' => (string) get_bloginfo( 'description' ),
			'front'   => (bool) $front,
		);
	}

	/**
	 * @param array $vars Page and site names.
	 * @return string
	 */
	private static function wordpress_title( array $vars ) {
		if ( $vars['front'] ) {
			return trim( $vars['site'] . ( '' === $vars['tagline'] ? '' : ' - ' . $vars['tagline'] ) );
		}

		return '' === trim( $vars['name'] ) ? '' : trim( $vars['name'] . ' - ' . $vars['site'] );
	}

	/**
	 * @param string $value  Stored text.
	 * @param array  $vars   Page and site names.
	 * @param string $plugin Plugin key.
	 * @return array
	 */
	private static function expand( $value, array $vars, $plugin ) {
		$known = array(
			'title'          => $vars['name'],
			'post_title'     => $vars['name'],
			'term'           => $vars['name'],
			'term_title'     => $vars['name'],
			'taxonomy_title' => $vars['name'],
			'sitename'       => $vars['site'],
			'site_title'     => $vars['site'],
			'sitedesc'       => $vars['tagline'],
			'tagline'        => $vars['tagline'],
			'sep'            => '-',
			'separator_sa'   => '-',
			'page'           => '',
		);

		$exact   = true;
		$pattern = 'aioseo' === $plugin ? '/#([a-z_]{3,})/' : '/%%?([a-z_]+)(?:\([^)]*\))?%%?/';
		$text    = preg_replace_callback(
			$pattern,
			static function ( $match ) use ( $known, &$exact ) {
				if ( isset( $known[ $match[1] ] ) ) {
					return $known[ $match[1] ];
				}

				$exact = false;

				return '';
			},
			(string) $value
		);

		return array(
			'text'  => trim( (string) preg_replace( '/\s+/u', ' ', (string) $text ) ),
			'exact' => $exact,
		);
	}

	/**
	 * @param string $plugin  Plugin key.
	 * @param int    $post_id Post id.
	 * @return array
	 */
	private static function stored_post( $plugin, $post_id ) {
		$keys = array(
			'rank-math' => array( 'rank_math_title', 'rank_math_description', 'rank_math_robots' ),
			'yoast'     => array( '_yoast_wpseo_title', '_yoast_wpseo_metadesc', '_yoast_wpseo_meta-robots-noindex' ),
			'seopress'  => array( '_seopress_titles_title', '_seopress_titles_desc', '_seopress_robots_index' ),
		);

		if ( 'aioseo' === $plugin ) {
			if ( isset( self::$aioseo_rows[ $post_id ] ) ) {
				return self::$aioseo_rows[ $post_id ];
			}

			return array(
				'title'       => get_post_meta( $post_id, '_aioseo_title', true ),
				'description' => get_post_meta( $post_id, '_aioseo_description', true ),
			);
		}

		$stored = array();

		foreach ( isset( $keys[ $plugin ] ) ? $keys[ $plugin ] : array() as $key ) {
			$stored[ $key ] = get_post_meta( $post_id, $key, true );
		}

		return $stored;
	}

	/**
	 * @param string   $plugin Plugin key.
	 * @param \WP_Term $term   Term.
	 * @return array
	 */
	private static function stored_term( $plugin, $term ) {
		if ( 'yoast' === $plugin ) {
			$all = get_option( 'wpseo_taxonomy_meta', array() );

			return isset( $all[ $term->taxonomy ][ $term->term_id ] ) && is_array( $all[ $term->taxonomy ][ $term->term_id ] ) ? $all[ $term->taxonomy ][ $term->term_id ] : array();
		}

		$keys = array(
			'rank-math' => array( 'rank_math_title', 'rank_math_description', 'rank_math_robots' ),
			'seopress'  => array( '_seopress_titles_title', '_seopress_titles_desc', '_seopress_robots_index' ),
		);

		$stored = array();

		foreach ( isset( $keys[ $plugin ] ) ? $keys[ $plugin ] : array() as $key ) {
			$stored[ $key ] = get_term_meta( $term->term_id, $key, true );
		}

		return $stored;
	}

	/**
	 * @return bool
	 */
	private static function aioseo_ready() {
		global $wpdb;

		if ( null === self::$aioseo_ready ) {
			$table    = $wpdb->prefix . 'aioseo_posts';
			$suppress = $wpdb->suppress_errors( true );
			$columns  = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->suppress_errors( $suppress );

			self::$aioseo_ready = ! array_diff( self::AIOSEO_COLUMNS, (array) $columns );
		}

		return self::$aioseo_ready;
	}
}
