<?php
/**
 * Finds the store records relevant to a question.
 *
 * @package Nili
 */

namespace Nili\Knowledge;

use Nili\Providers\Provider_Factory;
use Nili\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Hybrid retrieval: meaning and exact wording, fused.
 *
 * Embeddings understand "something warm for winter" but regularly miss
 * "AWP-100"; keyword search is the reverse. Running both and fusing the ranks
 * is markedly better on a product catalogue than either alone, and it is what
 * lets providers without an embeddings endpoint still return grounded answers.
 */
class Retriever {

	/**
	 * Reciprocal rank fusion constant. 60 is the value from the original paper
	 * and behaves well without per-store tuning.
	 */
	const RRF_K = 60;

	/**
	 * Cosine below which the best match is treated as "nothing really matched".
	 *
	 * This was 0.28, chosen to err toward calling things grounded on the
	 * reasoning that the opposite would put a false number on a merchant's
	 * dashboard. It produced exactly that. Nine questions were put to a shop
	 * selling hill gear, five of which it plainly could not answer, and
	 * "questions you could not answer" reported zero. The worklist is sold as a
	 * paid feature and it was never going to fill up.
	 *
	 * Measured on that shop rather than guessed at. Questions its catalogue
	 * genuinely answers score 0.53 to 0.67; questions it cannot answer at all,
	 * about kayaks, bicycles, gift wrapping, hiring a guide, a VAT number,
	 * score 0.23 to 0.40. Nothing lands between 0.40 and 0.53, so the boundary
	 * goes in the middle of that gap with room on both sides.
	 *
	 * Being wrong in either direction still costs something, but the costs are
	 * not equal. Too high and a merchant reads a question in the worklist that
	 * was in fact answered. Too low and the feature does nothing at all, which
	 * is where it was.
	 *
	 * One shop, one embedding model, one language. Hence the filter, and hence
	 * the margin.
	 */
	const FLOOR = 0.45;

	const AGREED_FLOOR = 0.35;

	const PAGE_SLOTS = 2;

	const PAGE_MARGIN = 0.06;

	private $agreed = false;

	/**
	 * Best raw cosine from the last search, or null when nothing was measured.
	 *
	 * Kept as state rather than returned, because search() has callers whose
	 * shape should not change for this.
	 *
	 * @var float|null
	 */
	private $confidence = null;

	/**
	 * How well the last search actually matched.
	 *
	 * Null means no similarity pass ran at all, either the provider cannot
	 * embed, or the query never reached the vector store. That is different
	 * from a measured zero and callers need to tell them apart.
	 *
	 * @return float|null
	 */
	public function confidence() {
		return $this->confidence;
	}

	/**
	 * Whether the last search found anything worth answering from.
	 *
	 * This is the signal the interaction log and the human-handoff offer both
	 * read. It is decided at retrieval rather than by inspecting the finished
	 * answer, because reading the answer means matching phrases like "I could
	 * not find anything", which works in one language, breaks the moment the
	 * model rephrases, and silently reports every non-English store as
	 * perfectly grounded.
	 *
	 * @return bool
	 */
	public function grounded() {
		if ( null === $this->confidence ) {
			// No similarity pass. Keyword hits are all we have, and they are a
			// weaker but real signal: something matched the words. Weak enough
			// that measured() exists to say so, and the worklist listens to
			// that rather than to this.
			return (bool) $this->matched;
		}

		/**
		 * Filter the similarity floor for treating an answer as grounded.
		 *
		 * @param float $floor Cosine between 0 and 1.
		 */
		$floor = (float) apply_filters( 'nili_grounded_floor', self::FLOOR );

		if ( $this->confidence >= $floor ) {
			return true;
		}

		return $this->agreed && $this->confidence >= min( $floor, (float) apply_filters( 'nili_grounded_agreed_floor', self::AGREED_FLOOR ) );
	}

	/**
	 * Whether the last search produced a figure worth drawing a line through.
	 *
	 * grounded() always returns a yes or a no, because the shopper-facing side
	 * has to do something either way. Reporting is different: a merchant read
	 * "questions you could not answer" as a fact about their catalogue, and it
	 * has to be one.
	 *
	 * Only the similarity pass produces a measure. Keyword relevance was tried
	 * and does not separate the two cases: on a real shop the questions its
	 * catalogue answers scored 0.33 to 1.00 and the questions it cannot answer
	 * at all scored 0.25 to 0.50, so "what is your VAT number?" is
	 * indistinguishable from "how much is the ridgeline jacket?". There is no
	 * threshold to choose there, and inventing one would put the same false
	 * number on the dashboard that the 0.28 floor already put there once.
	 *
	 * So a shop with no embeddings gets answers, which keyword search is good
	 * enough for, and no worklist, which it is not.
	 *
	 * @return bool
	 */
	public static function agrees( array $vector, array $lexical ) {
		if ( ! $vector || ! $lexical ) {
			return false;
		}

		$top = (int) ( $vector[0]['id'] ?? 0 );

		if ( ! $top ) {
			return false;
		}

		foreach ( array_slice( array_values( $lexical ), 0, 3 ) as $row ) {
			if ( (int) ( $row['id'] ?? 0 ) === $top ) {
				return true;
			}
		}

		return false;
	}

	public function measured() {
		return null !== $this->confidence;
	}

	/**
	 * Whether the last search returned any records at all.
	 *
	 * @var bool
	 */
	private $matched = false;

	private $scores = array();

	public function score_of( array $row ) {
		$id = (int) ( $row['id'] ?? 0 );

		return isset( $this->scores[ $id ] ) ? (float) $this->scores[ $id ] : null;
	}

	/**
	 * Find records relevant to a query.
	 *
	 * @param string $query User question.
	 * @param int    $limit Records to return.
	 * @return array
	 */
	public function search( $query, $limit = null ) {
		$query = trim( (string) $query );

		// Reset per call: the same instance answering a second question must
		// not inherit the first one's confidence.
		$this->confidence = null;
		$this->matched    = false;
		$this->agreed     = false;
		$this->scores     = array();

		if ( '' === $query ) {
			return array();
		}

		if ( null === $limit ) {
			$limit = (int) Settings::get( 'max_context_chunks' );
		}

		$limit = max( 1, min( 20, (int) $limit ) );

		// Over-fetch from each retriever so fusion has room to reorder.
		$pool = $limit * 3;

		$lexical = Vector_Store::search_by_keyword( $query, $pool );
		$vector  = $this->vector_search( $query, $pool, $lexical );

		/*
		 * Take the best cosine before fusion, because fuse() overwrites each row's
		 * score with its reciprocal-rank value: right for ordering, meaningless for
		 * confidence. The raw cosine is the only absolute measure here.
		 */
		if ( $vector ) {
			foreach ( $vector as $row ) {
				$this->scores[ (int) ( $row['id'] ?? 0 ) ] = (float) ( $row['score'] ?? 0 );
			}

			$this->confidence = (float) $vector[0]['score'];
			$this->agreed     = self::agrees( $vector, $lexical );
		}

		$this->matched = (bool) ( $vector || $lexical );

		if ( ! $vector ) {
			return array_slice( $lexical, 0, $limit );
		}

		if ( ! $lexical ) {
			return self::make_room( $vector, $vector, $limit );
		}

		return self::make_room( $this->fuse( array( $vector, $lexical ) ), $vector, $limit );
	}

	public static function make_room( array $ranked, array $vector, $limit ) {
		$limit  = max( 1, (int) $limit );
		$chosen = array_slice( array_values( $ranked ), 0, $limit );

		if ( ! $vector ) {
			return $chosen;
		}

		$best  = (float) ( $vector[0]['score'] ?? 0 );
		$floor = max( (float) apply_filters( 'nili_grounded_agreed_floor', self::AGREED_FLOOR ), $best - self::PAGE_MARGIN );
		$have  = array_map(
			static function ( $row ) {
				return (int) ( $row['id'] ?? 0 );
			},
			$chosen
		);
		$pages = array();

		foreach ( $vector as $row ) {
			if ( count( $pages ) >= self::PAGE_SLOTS ) {
				break;
			}

			if ( 'product' !== ( $row['source_type'] ?? 'product' ) && (float) ( $row['score'] ?? 0 ) >= $floor ) {
				$pages[] = $row;
			}
		}

		foreach ( $pages as $page ) {
			if ( in_array( (int) ( $page['id'] ?? 0 ), $have, true ) ) {
				continue;
			}

			if ( count( $chosen ) < $limit ) {
				$chosen[] = $page;
				$have[]   = (int) ( $page['id'] ?? 0 );
				continue;
			}

			for ( $i = count( $chosen ) - 1; $i >= 0; $i-- ) {
				if ( 'product' === ( $chosen[ $i ]['source_type'] ?? '' ) ) {
					$chosen[ $i ] = $page;
					$have[ $i ]   = (int) ( $page['id'] ?? 0 );
					break;
				}
			}
		}

		return $chosen;
	}

	/**
	 * Run the similarity pass, if this provider can embed at all.
	 *
	 * @param string $query   User question.
	 * @param int    $pool    Records to fetch.
	 * @param array  $lexical Keyword results, reused to narrow a large table.
	 * @return array
	 */
	private function vector_search( $query, $pool, array $lexical ) {
		$provider = Provider_Factory::current();

		if ( ! $provider->supports_embeddings() ) {
			return array();
		}

		$result = $provider->embed( array( $query ), array( 'model' => Provider_Factory::model_for( 'embed' ) ) );

		if ( is_wp_error( $result ) || empty( $result['vectors'][0] ) ) {
			// Keyword results alone still ground the answer, so a failed
			// embedding call degrades quality rather than breaking the reply.
			return array();
		}

		$candidates = array();

		// Past the brute-force ceiling, score only what keyword search surfaced
		// rather than unpacking every vector in the table.
		if ( ! Vector_Store::fits_full_scan() ) {
			$candidates = Vector_Store::keyword_candidates( $query, 200 );

			if ( ! $candidates && $lexical ) {
				$candidates = array_map(
					static function ( $row ) {
						return (int) $row['id'];
					},
					$lexical
				);
			}

			if ( ! $candidates ) {
				return array();
			}
		}

		return Vector_Store::search_by_vector( $result['vectors'][0], $pool, $candidates, self::PAGE_SLOTS );
	}

	/**
	 * Combine ranked lists by reciprocal rank fusion.
	 *
	 * Rank position is used rather than raw score because a cosine similarity
	 * and a full-text relevance score are not on comparable scales.
	 *
	 * @param array $lists Ordered result lists.
	 * @return array
	 */
	private function fuse( array $lists ) {
		$scores = array();
		$rows   = array();

		foreach ( $lists as $list ) {
			foreach ( array_values( $list ) as $rank => $row ) {
				$id = (int) $row['id'];

				if ( ! isset( $scores[ $id ] ) ) {
					$scores[ $id ] = 0.0;
					$rows[ $id ]   = $row;
				}

				$scores[ $id ] += 1 / ( self::RRF_K + $rank + 1 );
			}
		}

		arsort( $scores );

		$fused = array();
		foreach ( array_keys( $scores ) as $id ) {
			$row          = $rows[ $id ];
			$row['score'] = $scores[ $id ];
			$fused[]      = $row;
		}

		return $fused;
	}
}
