<?php
/**
 * @package Nili
 */

namespace Nili\Seo;

use Nili\Interactions;

defined( 'ABSPATH' ) || exit;

class Report {

	const HISTORY = 'nili_seo_history';

	const HISTORY_DAYS = 90;

	/**
	 * @param array $args View arguments.
	 * @return string
	 */
	public static function view_url( array $args ) {
		$query = array_filter(
			$args,
			static function ( $value ) {
				return '' !== (string) $value && 0 !== $value;
			}
		);

		return add_query_arg( array_merge( array( 'page' => 'nili' ), $query ), admin_url( 'admin.php' ) ) . '#health';
	}

	/**
	 * @param string $kind post or term.
	 * @param int    $id   Post or term id.
	 * @return string
	 */
	public static function page_url( $kind, $id ) {
		return self::view_url(
			array(
				'seo'  => 'page',
				'kind' => $kind,
				'id'   => (int) $id,
			)
		);
	}

	/**
	 * @return bool
	 */
	public static function store_hidden() {
		return ! (bool) (int) get_option( 'blog_public', 1 );
	}

	/**
	 * @param array $types Totals by page type.
	 * @return array
	 */
	public static function parts( array $types ) {
		$pages = array(
			'pages'     => 0,
			'points'    => 0,
			'passed'    => 0,
			'total'     => 0,
			'unchecked' => 0,
			'must'      => 0,
			'worth'     => 0,
		);

		$products = $pages;

		foreach ( $types as $type => $row ) {
			foreach ( $pages as $column => $unused ) {
				if ( 'product' === $type ) {
					$products[ $column ] += (int) $row[ $column ];
				} else {
					$pages[ $column ] += (int) $row[ $column ];
				}
			}
		}

		return array(
			'pages'    => $pages,
			'products' => $products,
		);
	}

	/**
	 * @return array
	 */
	public static function build() {
		$types    = Store::type_totals();
		$parts    = self::parts( $types );
		$hidden   = self::store_hidden();
		$logging  = Interactions::enabled();
		$asked    = $logging ? Questions::analyse( 30 ) : null;
		$shoppers = $asked ? Scorer::shoppers( (int) $asked['answered'], (int) $asked['groups'] ) : null;

		$page_score    = $parts['pages']['pages'] ? (int) round( $parts['pages']['points'] / $parts['pages']['pages'] ) : null;
		$product_score = $parts['products']['pages'] && class_exists( 'WooCommerce' ) ? (int) round( $parts['products']['points'] / $parts['products']['pages'] ) : null;

		$score = Scorer::store(
			array(
				'pages'    => $page_score,
				'products' => $product_score,
				'shoppers' => $shoppers,
			),
			$hidden
		);

		$history = self::history();
		$today   = gmdate( 'Y-m-d' );

		if ( null !== $score ) {
			$history[ $today ] = $score;
		}

		$must  = $parts['pages']['must'] + $parts['products']['must'];
		$worth = $parts['pages']['worth'] + $parts['products']['worth'];

		$checks = Store::fail_counts();

		if ( $hidden && isset( $checks['hidden'] ) ) {
			$must = $must - (int) $checks['hidden']['pages'] + 1;
		}

		foreach ( $asked ? $asked['gaps'] : array() as $gap ) {
			if ( empty( $gap['target'] ) ) {
				++$worth;
			}
		}

		return array(
			'scanned'  => Store::count() > 0,
			'score'    => $score,
			'grade'    => null === $score ? '' : Scorer::grade( $score ),
			'change'   => Scorer::change( $history, $today ),
			'must'     => $must,
			'worth'    => $worth,
			'passed'   => $parts['pages']['passed'] + $parts['products']['passed'],
			'total'    => $parts['pages']['total'] + $parts['products']['total'],
			'open'     => $parts['pages']['unchecked'] + $parts['products']['unchecked'],
			'count'    => $parts['pages']['pages'] + $parts['products']['pages'],
			'pages'    => $page_score,
			'products' => $product_score,
			'shoppers' => $shoppers,
			'hidden'   => $hidden,
			'logging'  => $logging,
			'asked'    => $asked,
			'checks'   => $checks,
			'faults'   => $hidden ? 0 : Store::fault_pages(),
			'state'    => Scanner::state(),
		);
	}

	/**
	 * @param array $report Report.
	 * @param int   $jobs   Jobs on the list.
	 * @return string
	 */
	public static function headline( array $report, $jobs ) {
		if ( $report['hidden'] ) {
			return __( 'Your whole store is hidden from Google, so nothing else can help until that is off.', 'nili-ai-shopping-assistant' );
		}

		$faults = (int) $report['faults'];
		$gaps   = $report['asked'] ? (int) $report['asked']['gap_total'] : 0;

		if ( $faults ) {
			$line = sprintf(
				/* translators: %s: number of pages. */
				_n( '%s page needs fixing before Google can show it properly.', '%s pages need fixing before Google can show them properly.', $faults, 'nili-ai-shopping-assistant' ),
				number_format_i18n( $faults )
			);

			if ( ! $gaps ) {
				return $line;
			}

			return $line . ' ' . sprintf(
				/* translators: %s: number of questions. */
				_n( 'Shoppers also asked %s question your site does not answer yet.', 'Shoppers also asked %s questions your site does not answer yet.', $gaps, 'nili-ai-shopping-assistant' ),
				number_format_i18n( $gaps )
			);
		}

		if ( $gaps ) {
			return sprintf(
				/* translators: %s: number of questions. */
				_n( 'Google can see your pages, but shoppers asked %s question your site does not answer yet.', 'Google can see your pages, but shoppers asked %s questions your site does not answer yet.', $gaps, 'nili-ai-shopping-assistant' ),
				number_format_i18n( $gaps )
			);
		}

		if ( $jobs ) {
			return __( 'Nothing is stopping Google from showing your store. The list below is what would make it better.', 'nili-ai-shopping-assistant' );
		}

		return __( 'Your store is in good shape. There is nothing to do right now.', 'nili-ai-shopping-assistant' );
	}

	/**
	 * @return array
	 */
	public static function history() {
		$history = get_option( self::HISTORY, array() );

		return is_array( $history ) ? $history : array();
	}

	/**
	 * @return void
	 */
	public static function snapshot() {
		$report = self::build();

		if ( null === $report['score'] ) {
			return;
		}

		$history                       = self::history();
		$history[ gmdate( 'Y-m-d' ) ]  = $report['score'];

		ksort( $history );

		update_option( self::HISTORY, array_slice( $history, -self::HISTORY_DAYS, null, true ), false );
	}
}
