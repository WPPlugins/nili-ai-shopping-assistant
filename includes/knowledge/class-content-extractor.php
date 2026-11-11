<?php
/**
 * Gets the readable text out of a page, however it was built.
 *
 * WordPress stopped keeping page content in post_content years ago and nobody
 * told the search layer. Elementor, Oxygen and Breakdance keep theirs in
 * postmeta as JSON; Beaver Builder keeps a serialised object graph; Divi and
 * WPBakery do use post_content but wrap every paragraph in a shortcode.
 *
 * The old behaviour read post_content and called strip_shortcodes() on it,
 * which does not, despite how it reads, render shortcodes away. It removes the
 * shortcode *and everything between its tags*. So on a Divi site the indexer
 * was deleting the page and indexing the whitespace, and on an Elementor site
 * it was reading a field the builder had left empty.
 *
 * That matters more here than it would for a search box. A search engine that
 * cannot see a page ranks it badly. An assistant that cannot see a page tells
 * a customer the shop has no shipping policy, in a confident sentence, about a
 * page that is published and says exactly what the shipping policy is.
 *
 * @package Nili
 */

namespace Nili\Knowledge;

defined( 'ABSPATH' ) || exit;

/**
 * Pulls readable text from post content, page builders and custom fields.
 */
class Content_Extractor {

	/**
	 * Meta keys the major builders store their layout in.
	 *
	 * Ordered by how much of the market they hold, because the first one that
	 * yields text wins and most sites only have one.
	 *
	 * @var array<string,string>
	 */
	private static $builders = array(
		'_elementor_data'         => 'json',
		'_breakdance_data'        => 'json',
		'ct_builder_json'         => 'json',
		'ct_builder_shortcodes'   => 'shortcode',
		'_fl_builder_data'        => 'walk',
		'_bricks_page_content_2'  => 'walk',
	);

	/**
	 * Field names inside a builder's tree that hold something a person reads.
	 *
	 * A builder node is mostly settings, alignment, padding, animation easing.
	 * Harvesting every string would fill the index with "flex-start" and make
	 * every page look alike to a similarity search, so only these are taken.
	 *
	 * @var array<string>
	 */
	private static $text_keys = array(
		'title', 'text', 'editor', 'content', 'description', 'heading',
		'caption', 'label', 'subtitle', 'html', 'testimonial', 'excerpt',
		'button_text', 'title_text', 'sub_title', 'tab_title', 'question',
		'answer', 'address', 'quote', 'name',
	);

	/**
	 * The readable text of a post, from wherever it actually lives.
	 *
	 * @param \WP_Post $post Post.
	 * @return string
	 */
	public static function text( $post ) {
		$parts = array();

		$built = self::from_builder( $post );

		if ( '' !== $built ) {
			$parts[] = $built;
		}

		$parts[] = self::from_post_content( $post );
		$parts[] = self::from_meta( $post );

		/**
		 * Filter the readable text extracted from a post before it is indexed.
		 *
		 * The hook every other builder and field plugin can use. Pods,
		 * JetEngine and anything bespoke belong here rather than in the list
		 * above, which is only the handful common enough to be worth carrying.
		 *
		 * @param array    $parts Text fragments gathered so far.
		 * @param \WP_Post $post  The post being indexed.
		 */
		$parts = (array) apply_filters( 'nili_indexable_content', $parts, $post );

		$text = trim( implode( "\n\n", array_filter( array_map( 'trim', $parts ) ) ) );

		return Record_Formatter::clean( $text, true );
	}

	/**
	 * @param \WP_Post $post Post.
	 * @return string
	 */
	public static function builder_of( $post ) {
		foreach ( array_keys( self::$builders ) as $key ) {
			if ( ! empty( get_post_meta( $post->ID, $key, true ) ) ) {
				return $key;
			}
		}

		if ( preg_match( '/\[(?:et_pb_|vc_|fusion_|cs_|av_|mk_|tb_)/', (string) $post->post_content ) ) {
			return 'shortcodes';
		}

		return '';
	}

	/**
	 * @param string $content Raw content.
	 * @return bool
	 */
	public static function has_dynamic_parts( $content ) {
		$content = (string) $content;

		return (bool) preg_match( '/\[[a-zA-Z][a-zA-Z0-9_\-]*[\s\]\/]/', $content )
			|| (bool) preg_match( '/<!--\s*wp:(?!paragraph|heading|image|list|quote|table|separator|spacer|group|columns|column|buttons|button|gallery|html|freeform|media-text|cover|pullquote|verse|preformatted|code|details|embed|video|audio|file)[a-z0-9\-\/]+/', $content );
	}

	/**
	 * Remove shortcode tags while keeping what they wrap.
	 *
	 * The distinction is the whole point. strip_shortcodes() deletes the
	 * enclosed text along with the tags, which is right for a gallery and
	 * catastrophic for a page builder that wraps every paragraph. It also only
	 * acts on *registered* shortcodes, so whether a page survived depended on
	 * which plugins happened to be active when the indexer ran.
	 *
	 * @param string $content Raw content.
	 * @return string
	 */
	public static function strip_shortcode_tags( $content ) {
		$content = (string) $content;

		if ( '' === trim( $content ) ) {
			return '';
		}

		/*
		 * Self-closing shortcodes go entirely, [gallery], a contact form, a
		 * slider, because they carry no prose and their attributes are
		 * configuration. Enclosing ones lose only their brackets.
		 */
		$content = preg_replace( '/\[[^\]\/]+\/\]/', ' ', $content );
		$content = preg_replace( '/\[\/?[a-zA-Z0-9_\-]+(?:\s[^\]]*)?\]/', ' ', $content );

		return (string) $content;
	}

	/**
	 * post_content, with shortcode tags removed but their contents kept.
	 *
	 * @param \WP_Post $post Post.
	 * @return string
	 */
	private static function from_post_content( $post ) {
		return self::strip_shortcode_tags( $post->post_content );
	}

	/**
	 * Layout text from whichever builder this site uses.
	 *
	 * @param \WP_Post $post Post.
	 * @return string
	 */
	private static function from_builder( $post ) {
		foreach ( self::$builders as $key => $kind ) {
			$raw = get_post_meta( $post->ID, $key, true );

			if ( empty( $raw ) ) {
				continue;
			}

			$text = '';

			if ( 'json' === $kind ) {
				$decoded = json_decode( is_string( $raw ) ? $raw : wp_json_encode( $raw ), true );
				$text    = is_array( $decoded ) ? self::harvest( $decoded ) : '';
			} elseif ( 'shortcode' === $kind ) {
				// Oxygen's older format is one long shortcode string; the same
				// bracket-stripping post_content gets applies cleanly.
				$text = self::strip_shortcode_tags( $raw );
			} else {
				// Already unserialised by get_post_meta. Walked generically
				// because the shape is the builder's business, not ours.
				$text = self::harvest( $raw );
			}

			$text = trim( (string) $text );

			if ( '' !== $text ) {
				return $text;
			}
		}

		return '';
	}

	/**
	 * Text from custom fields.
	 *
	 * Reads what is registered rather than sweeping every meta row: a post's
	 * meta is full of counters, timestamps, serialised settings and other
	 * plugins' bookkeeping, and indexing it would bury the page's own words.
	 *
	 * @param \WP_Post $post Post.
	 * @return string
	 */
	private static function from_meta( $post ) {
		$parts = array();

		if ( ! apply_filters( 'nili_index_custom_fields', false, $post ) ) {
			return '';
		}

		// ACF, when it is present. get_fields() returns only fields the site
		// actually registered, already keyed by name.
		if ( function_exists( 'get_fields' ) ) {
			$fields = get_fields( $post->ID );

			if ( is_array( $fields ) ) {
				$parts[] = self::harvest( $fields, true );
			}
		}

		// Meta Box, via its own registry for the same reason.
		if ( function_exists( 'rwmb_get_object_fields' ) ) {
			$fields = rwmb_get_object_fields( $post->ID );

			if ( is_array( $fields ) ) {
				foreach ( array_keys( $fields ) as $name ) {
					if ( function_exists( 'rwmb_meta' ) ) {
						$parts[] = self::harvest( rwmb_meta( $name, array(), $post->ID ), true );
					}
				}
			}
		}

		return trim( implode( "\n", array_filter( array_map( 'trim', $parts ) ) ) );
	}

	/**
	 * Walk a nested structure and collect the parts a person would read.
	 *
	 * @param mixed $node    Array, object or scalar.
	 * @param bool  $any_key Take any string, not only recognised field names.
	 *                       Custom fields are named by the site owner, so their
	 *                       keys carry no convention we can rely on.
	 * @param int   $depth   Recursion guard.
	 * @return string
	 */
	private static function harvest( $node, $any_key = false, $depth = 0 ) {
		// Builder trees nest deeply and a malformed one could nest forever.
		if ( $depth > 12 ) {
			return '';
		}

		if ( is_object( $node ) ) {
			$node = get_object_vars( $node );
		}

		if ( is_string( $node ) ) {
			return self::keep( $node ) ? $node : '';
		}

		if ( ! is_array( $node ) ) {
			return '';
		}

		$out = array();

		foreach ( $node as $key => $value ) {
			if ( is_array( $value ) || is_object( $value ) ) {
				$out[] = self::harvest( $value, $any_key, $depth + 1 );
				continue;
			}

			if ( ! is_string( $value ) || ! self::keep( $value ) ) {
				continue;
			}

			$wanted = $any_key || ( is_string( $key ) && self::is_text_key( $key ) );

			if ( $wanted ) {
				$out[] = $value;
			}
		}

		return trim( implode( "\n", array_filter( array_map( 'trim', $out ) ) ) );
	}

	/**
	 * Whether a field name suggests prose rather than configuration.
	 *
	 * @param string $key Field name.
	 * @return bool
	 */
	private static function is_text_key( $key ) {
		$key = strtolower( $key );

		foreach ( self::$text_keys as $wanted ) {
			if ( $key === $wanted || false !== strpos( $key, $wanted ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a value is worth putting in front of a similarity search.
	 *
	 * Hex colours, CSS lengths, URLs, dates and bare identifiers are the bulk
	 * of what a builder tree contains. They are not wrong, they are just not
	 * language, and a few thousand of them make every page in a shop look
	 * like every other page to an embedding.
	 *
	 * @param string $value Candidate.
	 * @return bool
	 */
	private static function keep( $value ) {
		$value = trim( wp_strip_all_tags( $value ) );

		if ( mb_strlen( $value ) < 3 ) {
			return false;
		}

		// A colour, a length, a number, an id, a date, a URL, a file.
		if ( preg_match( '/^#[0-9a-f]{3,8}$/i', $value ) ) {
			return false;
		}

		if ( preg_match( '/^-?\d+(\.\d+)?(px|em|rem|%|vh|vw|s|ms|deg)?$/i', $value ) ) {
			return false;
		}

		if ( preg_match( '#^(https?:)?//#i', $value ) || preg_match( '#^/wp-content/#i', $value ) ) {
			return false;
		}

		if ( preg_match( '/^\d{4}-\d{2}-\d{2}/', $value ) ) {
			return false;
		}

		if ( preg_match( '/^[a-z0-9_\-]+$/i', $value ) && false === strpos( $value, ' ' ) ) {
			// A slug, a class name, an easing curve. Real prose has spaces.
			return false;
		}

		if ( preg_match( '/^(rgba?|hsla?|var|calc|linear-gradient)\s*\(/i', $value ) ) {
			return false;
		}

		return true;
	}
}
