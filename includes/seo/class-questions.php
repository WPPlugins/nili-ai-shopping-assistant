<?php
/**
 * @package Nili
 */

namespace Nili\Seo;

use Nili\Activator;
use Nili\Interactions;
use Nili\Knowledge\Vector_Store;

defined( 'ABSPATH' ) || exit;

class Questions {

	const MAX_ROWS = 5000;

	const MAX_GAPS = 200;

	const SEARCHED_GAPS = 30;

	const SEARCH_MIN_WORDS = 2;

	const SEARCH_MIN_SHARE = 0.6;

	const DAYS = array( 7, 30, 90 );

	const CACHE = 'nili_seo_asked_';

	const OUTSIDE = 'outside';

	/**
	 * @param int  $days  Window.
	 * @param bool $fresh Skip the cache.
	 * @return array
	 */
	public static function analyse( $days = 30, $fresh = false ) {
		$days = in_array( (int) $days, self::DAYS, true ) ? (int) $days : 30;
		$key  = self::CACHE . $days;

		if ( ! $fresh ) {
			$cached = get_transient( $key );

			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$report = self::build( $days );

		set_transient( $key, $report, HOUR_IN_SECONDS );

		return $report;
	}

	/**
	 * @return void
	 */
	public static function forget() {
		foreach ( self::DAYS as $days ) {
			delete_transient( self::CACHE . $days );
		}
	}

	/**
	 * @param array $ids  Rows in the group.
	 * @param bool  $done Whether they are handled.
	 * @return array Rows that changed.
	 */
	public static function mark_group( array $ids, $done ) {
		$ids = array_slice( array_map( 'absint', $ids ), 0, self::MAX_ROWS );

		if ( $done ) {
			foreach ( self::analyse( 90, true )['gaps'] as $gap ) {
				if ( array_intersect( $gap['ids'], $ids ) ) {
					$ids = array_merge( $ids, $gap['ids'] );
				}
			}
		}

		$changed = Interactions::mark_many( $ids, $done );

		Scanner::questions_changed();

		return $changed;
	}

	/**
	 * @param int $days Window.
	 * @return array
	 */
	private static function build( $days ) {
		$now    = time();
		$since  = $now - ( $days * DAY_IN_SECONDS );
		$before = $since - ( $days * DAY_IN_SECONDS );

		$rows  = self::rows( $since );
		$items = self::items( $rows );
		$split = self::groups( $items );
		$gaps  = self::targets( self::gaps( $split['groups'], $items ) );

		return array(
			'days'         => $days,
			'current'      => self::window( $since, $now ),
			'previous'     => self::window( $before, $since ),
			'weeks'        => self::weeks( $days, $now ),
			'gaps'         => array_slice( $gaps, 0, self::MAX_GAPS ),
			'gap_total'    => count( $gaps ),
			'groups'       => $split['measured'],
			'answered'     => $split['answered'],
			'topics'       => self::topics( $items ),
			'products'     => self::products( $items, $days ),
			'languages'    => self::languages( $items ),
			'capped'       => count( $rows ) >= self::MAX_ROWS,
			'built'        => $now,
		);
	}

	/**
	 * @param int $since Timestamp.
	 * @return array
	 */
	private static function rows( $since ) {
		global $wpdb;

		$table = Activator::table( 'interactions' );

		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"SELECT id, created_at, session_id, visitor_hash, question, grounded, handled, page_url FROM {$table}
				 WHERE created_at >= %s AND question <> '' ORDER BY created_at DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				gmdate( 'Y-m-d H:i:s', $since ),
				self::MAX_ROWS
			),
			ARRAY_A
		);
	}

	/**
	 * @param array $rows Logged rows.
	 * @return array Distinct wordings, most common first.
	 */
	public static function items( array $rows ) {
		$home  = home_url( '/' );
		$items = array();

		foreach ( $rows as $row ) {
			$missed = 0 === (int) $row['grounded'];

			if ( $missed && (int) $row['handled'] ) {
				continue;
			}

			$shown = trim( Privacy_Mask::mask( (string) $row['question'] ) );
			$text  = Privacy_Mask::strip( (string) $row['question'] );

			if ( '' === $text ) {
				continue;
			}

			$key = Text::normal( $shown );

			if ( ! isset( $items[ $key ] ) ) {
				$items[ $key ] = array(
					'text'     => $text,
					'shown'    => $shown,
					'n'        => 0,
					'missed'   => 0,
					'answered' => 0,
					'shoppers' => array(),
					'open'     => array(),
					'ids'      => array(),
					'paths'    => array(),
					'lang'     => Language_Detector::detect( $text ),
					'first'    => 0,
					'last'     => 0,
				);
			}

			$time    = (int) strtotime( $row['created_at'] . ' UTC' );
			$shopper = self::shopper( $row, count( $items ) . $time );
			$path    = Links::key( (string) $row['page_url'], $home );

			++$items[ $key ]['n'];
			$items[ $key ]['shoppers'][ $shopper ] = true;

			if ( $missed ) {
				++$items[ $key ]['missed'];
				$items[ $key ]['open'][ $shopper ] = true;

				if ( ! empty( $row['id'] ) ) {
					$items[ $key ]['ids'][] = (int) $row['id'];
				}
			} elseif ( 1 === (int) $row['grounded'] ) {
				++$items[ $key ]['answered'];
			}

			if ( '' !== $path ) {
				$items[ $key ]['paths'][ $path ] = ( $items[ $key ]['paths'][ $path ] ?? 0 ) + 1;
			}

			$items[ $key ]['first'] = $items[ $key ]['first'] ? min( $items[ $key ]['first'], $time ) : $time;
			$items[ $key ]['last']  = max( $items[ $key ]['last'], $time );
		}

		$items = array_values( $items );

		usort(
			$items,
			static function ( $a, $b ) {
				return $b['n'] <=> $a['n'];
			}
		);

		return $items;
	}

	/**
	 * @param array  $row  Logged row.
	 * @param string $spot Stands in when the row names nobody.
	 * @return string
	 */
	private static function shopper( array $row, $spot ) {
		$visitor = (string) ( $row['visitor_hash'] ?? '' );

		if ( '' !== $visitor ) {
			return 'v' . $visitor;
		}

		return '' === (string) $row['session_id'] ? 'row' . $spot : (string) $row['session_id'];
	}

	/**
	 * @param array $items Distinct wordings.
	 * @return array
	 */
	public static function groups( array $items ) {
		$groups   = Question_Grouper::group( $items );
		$answered = 0;
		$measured = 0;

		foreach ( $groups as $members ) {
			$missed = 0;
			$good   = 0;

			foreach ( $members as $index ) {
				$missed += $items[ $index ]['missed'];
				$good   += $items[ $index ]['answered'];
			}

			if ( $missed + $good > 0 ) {
				++$measured;
			}

			if ( $good > $missed ) {
				++$answered;
			}
		}

		return array(
			'groups'   => $groups,
			'answered' => $answered,
			'measured' => $measured,
		);
	}

	/**
	 * @param array $groups Item indexes per group.
	 * @param array $items  Distinct wordings.
	 * @return array Groups with an unanswered question, most asked first.
	 */
	public static function gaps( array $groups, array $items ) {
		$gaps = array();

		foreach ( $groups as $members ) {
			$open    = array();
			$ids     = array();
			$paths   = array();
			$langs   = array();
			$first   = 0;
			$last    = 0;
			$lead    = null;
			$leading = 0;
			$missed  = 0;
			$good    = 0;

			foreach ( $members as $index ) {
				$item  = $items[ $index ];
				$good += $item['answered'];

				if ( ! $item['missed'] ) {
					continue;
				}

				$missed += $item['missed'];
				$open   += $item['open'];
				$ids     = array_merge( $ids, $item['ids'] );

				foreach ( $item['paths'] as $path => $count ) {
					$paths[ $path ] = ( $paths[ $path ] ?? 0 ) + $count;
				}

				if ( Language_Detector::OTHER !== $item['lang'] ) {
					$langs[ $item['lang'] ] = ( $langs[ $item['lang'] ] ?? 0 ) + $item['missed'];
				}

				$first = $first ? min( $first, $item['first'] ) : $item['first'];
				$last  = max( $last, $item['last'] );

				if ( $item['missed'] > $leading ) {
					$leading = $item['missed'];
					$lead    = $item;
				}
			}

			if ( ! $lead || $good > $missed ) {
				continue;
			}

			arsort( $paths );
			arsort( $langs );

			$gaps[] = array(
				'q'        => Text::clip( $lead['shown'], 160 ),
				'count'    => count( $open ),
				'missed'   => $missed,
				'ids'      => $ids,
				'paths'    => $paths,
				'langs'    => array_keys( $langs ),
				'first'    => $first,
				'last'     => $last,
				'topic'    => Classifier::topic_of( $lead['text'] ),
				'target'   => null,
				'note'     => '',
			);
		}

		usort(
			$gaps,
			static function ( $a, $b ) {
				return ( $b['count'] <=> $a['count'] ) ?: ( $b['missed'] <=> $a['missed'] );
			}
		);

		return $gaps;
	}

	/**
	 * @param array $gaps Groups.
	 * @return array
	 */
	private static function targets( array $gaps ) {
		$hashes = array();

		foreach ( $gaps as $gap ) {
			foreach ( array_keys( $gap['paths'] ) as $path ) {
				$hashes[] = Links::hash( $path );
			}
		}

		$pages    = Store::by_path( $hashes );
		$open     = array( Links::hash( '/' ) => true );
		$shop     = function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( 'shop' ) : 0;
		$policies = Store::topic_pages();

		foreach ( $gaps as $position => $gap ) {
			$target = self::asked_on( $gap, $pages, $open, $shop );

			if ( ! $target && $position < self::SEARCHED_GAPS ) {
				$target = self::searched( $gap );
			}

			if ( ! $target ) {
				$target = self::by_topic( $gap, $policies );
			}

			$gaps[ $position ]['target'] = $target;
			$gaps[ $position ]['note']   = self::note( $gap, $target );
		}

		return $gaps;
	}

	/**
	 * @param array $gap   Group.
	 * @param array $pages Stored pages by path hash.
	 * @param array $open  Paths that say nothing about the question.
	 * @param int   $shop  Shop page.
	 * @return array|null
	 */
	private static function asked_on( array $gap, array $pages, array $open, $shop ) {
		if ( ! $gap['paths'] ) {
			return null;
		}

		$total = array_sum( $gap['paths'] );
		$path  = (string) array_key_first( $gap['paths'] );
		$hash  = Links::hash( $path );

		if ( $gap['paths'][ $path ] * 2 < $total || isset( $open[ $hash ] ) || empty( $pages[ $hash ] ) ) {
			return null;
		}

		$row = $pages[ $hash ];

		if ( $shop && (int) $row['post_id'] === $shop && 'category' !== $row['page_type'] ) {
			return null;
		}

		return self::target( $row, 'page' );
	}

	/**
	 * @param array $gap Group.
	 * @return array|null
	 */
	private static function searched( array $gap ) {
		$words = Question_Grouper::tokens( $gap['q'] );

		if ( count( $words ) < self::SEARCH_MIN_WORDS ) {
			return null;
		}

		$hits = Vector_Store::search_by_keyword( implode( ' ', array_slice( self::plain_words( $gap['q'] ), 0, 8 ) ), 5 );
		$ids  = array();
		$best = array();

		foreach ( (array) $hits as $hit ) {
			$type = isset( $hit['source_type'] ) ? $hit['source_type'] : '';
			$id   = isset( $hit['source_id'] ) ? (int) $hit['source_id'] : 0;

			if ( ! in_array( $type, array( 'product', 'content' ), true ) || ! $id ) {
				continue;
			}

			$found = Question_Grouper::tokens( ( $hit['title'] ?? '' ) . ' ' . ( $hit['body'] ?? '' ) );

			$shared = count( array_intersect( $words, $found ) );

			if ( $shared < self::SEARCH_MIN_WORDS || $shared / count( $words ) < self::SEARCH_MIN_SHARE ) {
				continue;
			}

			$ids[]  = $id;
			$best[] = $id;
		}

		if ( ! $ids ) {
			return null;
		}

		$rows = Store::by_post( $ids );

		foreach ( $best as $id ) {
			if ( isset( $rows[ $id ] ) ) {
				return self::target( $rows[ $id ], 'search' );
			}
		}

		return null;
	}

	/**
	 * @param string $text Question.
	 * @return array
	 */
	private static function plain_words( $text ) {
		return (array) preg_split( '/[^\p{L}\p{N}]+/u', mb_strtolower( (string) $text ), -1, PREG_SPLIT_NO_EMPTY );
	}

	/**
	 * @param array $gap      Group.
	 * @param array $policies Policy pages.
	 * @return array|null
	 */
	private static function by_topic( array $gap, array $policies ) {
		if ( '' === $gap['topic'] ) {
			return null;
		}

		foreach ( $policies as $row ) {
			if ( Classifier::topic_of( $row['title'] ) === $gap['topic'] ) {
				return self::target( $row, 'topic' );
			}
		}

		return null;
	}

	/**
	 * @param array  $row Stored page.
	 * @param string $how How it was matched.
	 * @return array
	 */
	private static function target( array $row, $how ) {
		return array(
			'kind' => 'category' === $row['page_type'] ? 'term' : 'post',
			'id'   => (int) $row['post_id'],
			'type' => $row['page_type'],
			'name' => $row['title'],
			'how'  => $how,
		);
	}

	/**
	 * @param array      $gap    Group.
	 * @param array|null $target Page.
	 * @return string
	 */
	private static function note( array $gap, $target ) {
		if ( count( $gap['langs'] ) > 1 ) {
			return 'languages';
		}

		if ( $target && 'page' === $target['how'] ) {
			return 'product' === $target['type'] ? 'product_page' : 'this_page';
		}

		if ( $gap['count'] > 1 && $gap['last'] >= time() - WEEK_IN_SECONDS && $gap['first'] < time() - WEEK_IN_SECONDS ) {
			return 'again';
		}

		return '';
	}

	/**
	 * @param array $items Distinct wordings.
	 * @return array
	 */
	private static function topics( array $items ) {
		$all    = 0;
		$counts = array();

		foreach ( $items as $item ) {
			$all  += $item['n'];
			$topic = Classifier::topic_of( $item['text'] );

			if ( '' !== $topic ) {
				$counts[ $topic ] = ( $counts[ $topic ] ?? 0 ) + $item['n'];
			}
		}

		arsort( $counts );

		$out = array();

		foreach ( array_slice( $counts, 0, 6, true ) as $topic => $count ) {
			$out[] = array(
				'topic' => $topic,
				'count' => $count,
				'pct'   => $all ? (int) round( ( $count / $all ) * 100 ) : 0,
			);
		}

		return $out;
	}

	/**
	 * @param array $items Distinct wordings.
	 * @return array
	 */
	private static function languages( array $items ) {
		$all    = 0;
		$counts = array();

		foreach ( $items as $item ) {
			$all                     += $item['n'];
			$counts[ $item['lang'] ] = ( $counts[ $item['lang'] ] ?? 0 ) + $item['n'];
		}

		$other = 0;
		$kept  = array();

		foreach ( $counts as $code => $count ) {
			if ( Language_Detector::OTHER === $code || $count * 100 < $all ) {
				$other += $count;
			} else {
				$kept[ $code ] = $count;
			}
		}

		arsort( $kept );

		$out = array();

		foreach ( $kept as $code => $count ) {
			$out[] = array(
				'code' => $code,
				'pct'  => (int) round( ( $count / $all ) * 100 ),
			);
		}

		if ( $other ) {
			$out[] = array(
				'code' => Language_Detector::OTHER,
				'pct'  => (int) round( ( $other / $all ) * 100 ),
			);
		}

		return $out;
	}

	/**
	 * @param array $items Distinct wordings.
	 * @param int   $days  Window.
	 * @return array
	 */
	private static function products( array $items, $days ) {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return array();
		}

		$hashes = array();

		foreach ( $items as $item ) {
			foreach ( array_keys( $item['paths'] ) as $path ) {
				$hashes[] = Links::hash( $path );
			}
		}

		$pages  = Store::by_path( $hashes );
		$names  = self::name_index();
		$counts = array();
		$titles = array();

		foreach ( $items as $item ) {
			$seen = array();

			foreach ( $item['paths'] as $path => $count ) {
				$row = $pages[ Links::hash( $path ) ] ?? null;

				if ( $row && 'product' === $row['page_type'] ) {
					$id                = (int) $row['post_id'];
					$seen[ $id ]       = true;
					$counts[ $id ]     = ( $counts[ $id ] ?? 0 ) + $count;
					$titles[ $id ]     = $row['title'];
				}
			}

			$named = self::named_product( $item['text'], $names );

			if ( $named && ! isset( $seen[ $named['id'] ] ) ) {
				$counts[ $named['id'] ] = ( $counts[ $named['id'] ] ?? 0 ) + $item['n'];
				$titles[ $named['id'] ] = $named['title'];
			}
		}

		arsort( $counts );

		$top   = array_slice( $counts, 0, 6, true );
		$units = self::units_sold( array_keys( $top ), $days );
		$out   = array();

		foreach ( $top as $id => $count ) {
			$out[] = array(
				'id'    => (int) $id,
				'name'  => $titles[ $id ],
				'asked' => $count,
				'sold'  => (int) ( $units[ $id ] ?? 0 ),
			);
		}

		return $out;
	}

	/**
	 * @return array
	 */
	private static function name_index() {
		$index = array();

		foreach ( Store::product_names() as $row ) {
			$words = Question_Grouper::tokens( $row['title'] );

			if ( ! $words || ( 1 === count( $words ) && mb_strlen( $words[0] ) < 5 ) ) {
				continue;
			}

			$index[ $words[0] ][] = array(
				'id'    => (int) $row['post_id'],
				'title' => $row['title'],
				'words' => $words,
			);
		}

		return $index;
	}

	/**
	 * @param string $text  Question.
	 * @param array  $index Names by first word.
	 * @return array|null
	 */
	public static function named_product( $text, array $index ) {
		$tokens = Question_Grouper::tokens( $text );
		$best   = null;
		$size   = 0;

		foreach ( $tokens as $token ) {
			foreach ( $index[ $token ] ?? array() as $product ) {
				if ( count( $product['words'] ) > $size && ! array_diff( $product['words'], $tokens ) ) {
					$best = $product;
					$size = count( $product['words'] );
				}
			}
		}

		return $best;
	}

	/**
	 * @param array $ids  Product ids.
	 * @param int   $days Window.
	 * @return array Units by product id.
	 */
	private static function units_sold( array $ids, $days ) {
		global $wpdb;

		if ( ! $ids ) {
			return array();
		}

		$table  = Activator::table( 'interactions' );
		$since  = gmdate( 'Y-m-d H:i:s', time() - ( (int) $days * DAY_IN_SECONDS ) );
		$orders = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT order_id FROM {$table} WHERE order_id > 0 AND paid = 1 AND created_at >= %s LIMIT 500", $since ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( ! $orders ) {
			return array();
		}

		$items    = $wpdb->prefix . 'woocommerce_order_items';
		$meta     = $wpdb->prefix . 'woocommerce_order_itemmeta';
		$list     = implode( ',', array_map( 'intval', $orders ) );
		$products = implode( ',', array_map( 'intval', $ids ) );
		$suppress = $wpdb->suppress_errors( true );

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			"SELECT p.meta_value AS product_id, SUM(q.meta_value) AS units
			 FROM {$items} i
			 JOIN {$meta} p ON p.order_item_id = i.order_item_id AND p.meta_key = '_product_id'
			 JOIN {$meta} q ON q.order_item_id = i.order_item_id AND q.meta_key = '_qty'
			 WHERE i.order_id IN ({$list}) AND i.order_item_type = 'line_item' AND p.meta_value IN ({$products})
			 GROUP BY p.meta_value", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);

		$wpdb->suppress_errors( $suppress );

		$out = array();

		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['product_id'] ] = (int) $row['units'];
		}

		return $out;
	}

	/**
	 * @param int $from Timestamp.
	 * @param int $to   Timestamp.
	 * @return array
	 */
	private static function window( $from, $to ) {
		global $wpdb;

		$table = Activator::table( 'interactions' );
		$start = gmdate( 'Y-m-d H:i:s', $from );
		$end   = gmdate( 'Y-m-d H:i:s', $to );

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"SELECT COUNT(*) AS turns,
				        SUM(CASE WHEN grounded = 0 THEN 1 ELSE 0 END) AS missed,
				        SUM(CASE WHEN grounded = 0 AND handled = 0 THEN 1 ELSE 0 END) AS open,
				        SUM(CASE WHEN grounded = 1 THEN 1 ELSE 0 END) AS answered
				 FROM {$table} WHERE created_at >= %s AND created_at < %s AND question <> ''", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$start,
				$end
			),
			ARRAY_A
		);

		$sales    = Interactions::sales( $from, $to );
		$missed   = (int) ( $row['missed'] ?? 0 );
		$answered = (int) ( $row['answered'] ?? 0 );
		$measured = $missed + $answered;

		return array(
			'turns'    => (int) ( $row['turns'] ?? 0 ),
			'missed'   => $missed,
			'open'     => (int) ( $row['open'] ?? 0 ),
			'answered' => $answered,
			'pct'      => $measured ? (int) round( ( $answered / $measured ) * 100 ) : null,
			'orders'   => $sales['orders'],
			'revenue'  => $sales['revenue'],
		);
	}

	/**
	 * @param int $days Window.
	 * @param int $now  Timestamp.
	 * @return array Oldest first.
	 */
	private static function weeks( $days, $now ) {
		global $wpdb;

		$count = max( 4, (int) ceil( $days / 7 ) );
		$table = Activator::table( 'interactions' );
		$since = $now - ( $count * WEEK_IN_SECONDS );

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"SELECT SUBSTR(created_at, 1, 10) AS day,
				        SUM(CASE WHEN grounded = 0 THEN 1 ELSE 0 END) AS missed,
				        SUM(CASE WHEN grounded = 1 THEN 1 ELSE 0 END) AS answered
				 FROM {$table} WHERE created_at >= %s AND question <> '' GROUP BY SUBSTR(created_at, 1, 10)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				gmdate( 'Y-m-d H:i:s', $since )
			),
			ARRAY_A
		);

		$weeks = array();

		for ( $i = 0; $i < $count; $i++ ) {
			$weeks[ $i ] = array(
				'start'    => $since + ( $i * WEEK_IN_SECONDS ),
				'answered' => 0,
				'missed'   => 0,
			);
		}

		foreach ( (array) $rows as $row ) {
			$slot = (int) floor( ( strtotime( $row['day'] . ' 12:00:00 UTC' ) - $since ) / WEEK_IN_SECONDS );
			$slot = max( 0, min( $count - 1, $slot ) );

			$weeks[ $slot ]['answered'] += (int) $row['answered'];
			$weeks[ $slot ]['missed']   += (int) $row['missed'];
		}

		return array_values( $weeks );
	}

	/**
	 * @param string $url Page address.
	 * @param int    $days Window.
	 * @param int    $limit Questions shown.
	 * @return array
	 */
	public static function for_page( $url, $days = 90, $limit = 6 ) {
		global $wpdb;

		$home = home_url( '/' );
		$key  = Links::key( $url, $home );

		if ( '' === $key ) {
			return array();
		}

		$table = Activator::table( 'interactions' );
		$path  = strtok( $key, '?' );
		$like  = '/' === $path ? '%' : '%' . $wpdb->esc_like( $path ) . '%';

		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"SELECT created_at, session_id, visitor_hash, question, grounded, handled, page_url FROM {$table}
				 WHERE created_at >= %s AND question <> '' AND page_url LIKE %s ORDER BY created_at DESC LIMIT 500", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				gmdate( 'Y-m-d H:i:s', time() - ( (int) $days * DAY_IN_SECONDS ) ),
				$like
			),
			ARRAY_A
		);

		$rows = array_filter(
			$rows,
			static function ( $row ) use ( $key, $home ) {
				return Links::key( (string) $row['page_url'], $home ) === $key;
			}
		);

		$items  = self::items( $rows );
		$groups = Question_Grouper::group( $items );
		$out    = array();

		foreach ( $groups as $members ) {
			$lead   = $items[ $members[0] ];
			$n      = 0;
			$missed = 0;

			foreach ( $members as $index ) {
				$n      += $items[ $index ]['n'];
				$missed += $items[ $index ]['missed'];
			}

			$out[] = array(
				'q'        => Text::clip( $lead['shown'], 120 ),
				'n'        => $n,
				'answered' => 0 === $missed,
			);
		}

		usort(
			$out,
			static function ( $a, $b ) {
				return $b['n'] <=> $a['n'];
			}
		);

		return array_slice( $out, 0, $limit );
	}

	/**
	 * @return array Questions by page, for the page checks.
	 */
	public static function page_map() {
		if ( ! Interactions::enabled() ) {
			return array();
		}

		$report = self::analyse( 30, true );
		$map    = array();

		foreach ( $report['gaps'] as $gap ) {
			if ( empty( $gap['target'] ) ) {
				continue;
			}

			$key = $gap['target']['kind'] . ':' . $gap['target']['id'];

			if ( ! isset( $map[ $key ] ) ) {
				$map[ $key ] = array(
					'top'        => 0,
					'q'          => '',
					'unanswered' => 0,
				);
			}

			$map[ $key ]['unanswered'] += $gap['count'];

			if ( $gap['count'] > $map[ $key ]['top'] ) {
				$map[ $key ]['top'] = $gap['count'];
				$map[ $key ]['q']   = $gap['q'];
			}
		}

		$rows = self::asked_counts( self::rows( time() - ( 30 * DAY_IN_SECONDS ) ) );

		foreach ( $rows as $key => $asked ) {
			if ( ! isset( $map[ $key ] ) ) {
				$map[ $key ] = array(
					'top'        => 0,
					'q'          => '',
					'unanswered' => 0,
				);
			}

			$map[ $key ]['asked'] = $asked;
		}

		return $map;
	}

	/**
	 * @param array $rows Logged rows.
	 * @return array Question counts by page key.
	 */
	private static function asked_counts( array $rows ) {
		$items  = self::items( $rows );
		$hashes = array();

		foreach ( $items as $item ) {
			foreach ( array_keys( $item['paths'] ) as $path ) {
				$hashes[] = Links::hash( $path );
			}
		}

		$pages = Store::by_path( $hashes );
		$names = self::name_index();
		$out   = array();

		foreach ( $items as $item ) {
			$seen = array();

			foreach ( $item['paths'] as $path => $count ) {
				$row = $pages[ Links::hash( $path ) ] ?? null;

				if ( ! $row ) {
					continue;
				}

				$key          = ( 'category' === $row['page_type'] ? 'term:' : 'post:' ) . (int) $row['post_id'];
				$seen[ $key ] = true;
				$out[ $key ]  = ( $out[ $key ] ?? 0 ) + $count;
			}

			$named = self::named_product( $item['text'], $names );

			if ( $named && ! isset( $seen[ 'post:' . $named['id'] ] ) ) {
				$key         = 'post:' . $named['id'];
				$out[ $key ] = ( $out[ $key ] ?? 0 ) + $item['n'];
			}
		}

		return $out;
	}
}
