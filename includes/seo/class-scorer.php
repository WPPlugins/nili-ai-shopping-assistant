<?php
/**
 * @package Nili
 */

namespace Nili\Seo;

use Nili\Knowledge\Health_Check;

defined( 'ABSPATH' ) || exit;

class Scorer {

	const CAP_HARD = 49;

	const CAP_QUESTION = 59;

	const WEIGHTS = array(
		'pages'    => 40,
		'products' => 40,
		'shoppers' => 20,
	);

	const ORDER = array( 'hidden', 'title', 'dup_title', 'question', 'p_price', 'p_text', 'p_photo', 'description', 'title_length', 'thin', 'heading', 'p_sizes', 'p_code', 'dup_desc', 'dup_text', 'pictures', 'links_in', 'stale', 'p_stock', 'p_category' );

	/**
	 * @param array $results Check results.
	 * @return array
	 */
	public static function page( array $results ) {
		$passed = 0;
		$failed = 0;
		$open   = 0;
		$must   = 0;
		$worth  = 0;
		$cap    = 100;
		$fails  = array();

		foreach ( $results as $result ) {
			if ( Rules::UNKNOWN === $result['state'] ) {
				++$open;
				continue;
			}

			if ( Rules::PASS === $result['state'] ) {
				++$passed;
				continue;
			}

			++$failed;
			$fails[] = $result['id'];

			if ( Rules::MUST !== $result['level'] ) {
				++$worth;
				continue;
			}

			++$must;
			$cap = min( $cap, 'question' === $result['id'] ? self::CAP_QUESTION : self::CAP_HARD );
		}

		$total = $passed + $failed;
		$score = $total > 0 ? (int) round( ( $passed / $total ) * 100 ) : 0;

		$rank = array_flip( self::ORDER );

		usort(
			$fails,
			static function ( $a, $b ) use ( $rank ) {
				return ( isset( $rank[ $a ] ) ? $rank[ $a ] : 99 ) <=> ( isset( $rank[ $b ] ) ? $rank[ $b ] : 99 );
			}
		);

		return array(
			'score'     => min( $cap, $score ),
			'passed'    => $passed,
			'total'     => $total,
			'unchecked' => $open,
			'must'      => $must,
			'worth'     => $worth,
			'fails'     => $fails ? ',' . implode( ',', $fails ) . ',' : '',
		);
	}

	/**
	 * @param int $answered Groups answered.
	 * @param int $groups   Groups in all.
	 * @return int|null
	 */
	public static function shoppers( $answered, $groups ) {
		return (int) $groups > 0 ? (int) round( ( (int) $answered / (int) $groups ) * 100 ) : null;
	}

	/**
	 * @param array $parts        Pages, products and shoppers scores, null when a part does not apply.
	 * @param bool  $store_hidden Whether the whole store is hidden from Google.
	 * @return int|null
	 */
	public static function store( array $parts, $store_hidden = false ) {
		$sum    = 0.0;
		$weight = 0;

		foreach ( self::WEIGHTS as $part => $share ) {
			if ( isset( $parts[ $part ] ) && null !== $parts[ $part ] ) {
				$sum    += (float) $parts[ $part ] * $share;
				$weight += $share;
			}
		}

		if ( 0 === $weight ) {
			return null;
		}

		$score = (int) round( $sum / $weight );

		return $store_hidden ? min( self::CAP_HARD, $score ) : $score;
	}

	/**
	 * @param int $score Score.
	 * @return string
	 */
	public static function grade( $score ) {
		return Health_Check::grade( (int) $score );
	}

	/**
	 * @param int $score Score.
	 * @return string
	 */
	public static function band( $score ) {
		if ( $score >= 80 ) {
			return 'high';
		}

		return $score >= 50 ? 'mid' : 'low';
	}

	/**
	 * @param array  $history Scores by date, oldest first.
	 * @param string $today   Date.
	 * @param int    $days    Look back.
	 * @return int|null
	 */
	public static function change( array $history, $today, $days = 7 ) {
		if ( ! isset( $history[ $today ] ) ) {
			return null;
		}

		$target = strtotime( $today . ' UTC' ) - ( $days * 86400 );
		$best   = null;

		foreach ( $history as $date => $score ) {
			if ( strtotime( $date . ' UTC' ) <= $target ) {
				$best = (int) $score;
			}
		}

		return null === $best ? null : (int) $history[ $today ] - $best;
	}
}
