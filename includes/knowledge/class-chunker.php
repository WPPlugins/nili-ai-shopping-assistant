<?php
/**
 * Splits long text into retrievable pieces.
 *
 * @package Nili
 */

namespace Nili\Knowledge;

defined( 'ABSPATH' ) || exit;

/**
 * Paragraph-aware chunking with a small overlap.
 *
 * Splitting on a fixed character count regularly cuts a sentence, and often a
 * price or a measurement, in half, which is exactly the detail a customer
 * asked about. Breaking on paragraphs first, then sentences, keeps facts whole.
 */
class Chunker {

	const MAX_CHARS = 3000;
	const OVERLAP   = 250;

	/**
	 * Split text into chunks.
	 *
	 * @param string $text    Plain text.
	 * @param int    $max     Maximum characters per chunk.
	 * @param int    $overlap Characters of trailing context repeated in the next chunk.
	 * @return array<string>
	 */
	public static function split( $text, $max = self::MAX_CHARS, $overlap = self::OVERLAP ) {
		$text = trim( (string) $text );

		if ( '' === $text ) {
			return array();
		}

		if ( mb_strlen( $text ) <= $max ) {
			return array( $text );
		}

		$blocks = preg_split( '/\n{2,}/u', $text, -1, PREG_SPLIT_NO_EMPTY );
		$blocks = $blocks ? $blocks : array( $text );

		$chunks  = array();
		$current = '';

		foreach ( $blocks as $block ) {
			$block = trim( $block );
			if ( '' === $block ) {
				continue;
			}

			// A single oversized paragraph has to be broken on sentences.
			if ( mb_strlen( $block ) > $max ) {
				if ( '' !== $current ) {
					$chunks[] = $current;
					$current  = '';
				}

				foreach ( self::split_sentences( $block, $max ) as $piece ) {
					$chunks[] = $piece;
				}

				continue;
			}

			$candidate = '' === $current ? $block : $current . "\n\n" . $block;

			if ( mb_strlen( $candidate ) > $max ) {
				$chunks[] = $current;
				$current  = $block;
				continue;
			}

			$current = $candidate;
		}

		if ( '' !== $current ) {
			$chunks[] = $current;
		}

		return $overlap > 0 ? self::apply_overlap( $chunks, $overlap ) : $chunks;
	}

	/**
	 * Break an oversized block on sentence boundaries.
	 *
	 * @param string $block Text to split.
	 * @param int    $max   Maximum characters per piece.
	 * @return array<string>
	 */
	private static function split_sentences( $block, $max ) {
		$sentences = preg_split( '/(?<=[.!?])\s+/u', $block, -1, PREG_SPLIT_NO_EMPTY );
		$sentences = $sentences ? $sentences : array( $block );

		$pieces  = array();
		$current = '';

		foreach ( $sentences as $sentence ) {
			// Still too long: a table or a run-on line with no sentence breaks.
			if ( mb_strlen( $sentence ) > $max ) {
				if ( '' !== $current ) {
					$pieces[] = $current;
					$current  = '';
				}

				$offset = 0;
				$length = mb_strlen( $sentence );
				while ( $offset < $length ) {
					$pieces[] = mb_substr( $sentence, $offset, $max );
					$offset  += $max;
				}

				continue;
			}

			$candidate = '' === $current ? $sentence : $current . ' ' . $sentence;

			if ( mb_strlen( $candidate ) > $max ) {
				$pieces[] = $current;
				$current  = $sentence;
				continue;
			}

			$current = $candidate;
		}

		if ( '' !== $current ) {
			$pieces[] = $current;
		}

		return $pieces;
	}

	/**
	 * Repeat the tail of each chunk at the head of the next.
	 *
	 * Without this, a fact that straddles a boundary is retrievable from
	 * neither side.
	 *
	 * @param array $chunks  Ordered chunks.
	 * @param int   $overlap Characters to carry over.
	 * @return array<string>
	 */
	private static function apply_overlap( array $chunks, $overlap ) {
		$out = array();

		foreach ( $chunks as $index => $chunk ) {
			if ( 0 === $index ) {
				$out[] = $chunk;
				continue;
			}

			$previous = $chunks[ $index - 1 ];
			$tail     = mb_substr( $previous, -$overlap );

			// Start the carried context at a word boundary.
			$space = mb_strpos( $tail, ' ' );
			if ( false !== $space ) {
				$tail = mb_substr( $tail, $space + 1 );
			}

			$out[] = trim( $tail ) . "\n\n" . $chunk;
		}

		return $out;
	}
}
