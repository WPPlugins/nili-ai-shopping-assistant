<?php
/**
 * @package Nili
 */

namespace Nili\Seo;

use Nili\Activator;

defined( 'ABSPATH' ) || exit;

class Store {

	const PER_PAGE = 50;

	const SORTED = 'score ASC, asked DESC, id ASC';

	/**
	 * @return string
	 */
	public static function table() {
		return Activator::table( 'seo_pages' );
	}

	/**
	 * @return string
	 */
	public static function links_table() {
		return Activator::table( 'seo_links' );
	}

	/**
	 * @return int
	 */
	public static function count() {
		global $wpdb;

		$table = self::table();

		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * @param array $ids   Post or term ids.
	 * @param bool  $terms Whether these are terms.
	 * @return array
	 */
	public static function known( array $ids, $terms = false ) {
		global $wpdb;

		if ( ! $ids ) {
			return array();
		}

		$table = self::table();
		$list  = implode( ',', array_map( 'intval', $ids ) );
		$kind  = $terms ? "page_type = 'category'" : "page_type <> 'category'";
		$rows  = $wpdb->get_results( "SELECT id, post_id, content_hash, title_hash, desc_hash, text_hash FROM {$table} WHERE post_id IN ({$list}) AND {$kind}", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$out   = array();

		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['post_id'] ] = $row;
		}

		return $out;
	}

	/**
	 * @param array $row Column values.
	 * @param int   $id  Existing row.
	 * @return int
	 */
	public static function save( array $row, $id = 0 ) {
		global $wpdb;

		if ( $id ) {
			$wpdb->update( self::table(), $row, array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

			return (int) $id;
		}

		$wpdb->insert( self::table(), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		return (int) $wpdb->insert_id;
	}

	/**
	 * @param array $ids  Row ids.
	 * @param int   $scan Pass number.
	 * @return void
	 */
	public static function touch( array $ids, $scan ) {
		global $wpdb;

		if ( ! $ids ) {
			return;
		}

		$table = self::table();
		$list  = implode( ',', array_map( 'intval', $ids ) );

		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET scan_id = %d, checked_at = %s WHERE id IN ({$list})", (int) $scan, current_time( 'mysql', true ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * @param array $ids Row ids.
	 * @return void
	 */
	public static function remove( array $ids ) {
		global $wpdb;

		if ( ! $ids ) {
			return;
		}

		$table = self::table();
		$links = self::links_table();
		$list  = implode( ',', array_map( 'intval', $ids ) );

		$wpdb->query( "DELETE FROM {$table} WHERE id IN ({$list})" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DELETE FROM {$links} WHERE from_id IN ({$list})" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * @param int $scan  Current pass.
	 * @param int $limit Rows.
	 * @return array
	 */
	public static function stale_ids( $scan, $limit = 500 ) {
		global $wpdb;

		$table = self::table();

		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE scan_id <> %d LIMIT %d", (int) $scan, (int) $limit ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * @param array $by_row Link hashes by source row, zero for menus.
	 * @return void
	 */
	public static function set_links( array $by_row ) {
		global $wpdb;

		if ( ! $by_row ) {
			return;
		}

		$links = self::links_table();
		$list  = implode( ',', array_map( 'intval', array_keys( $by_row ) ) );

		$wpdb->query( "DELETE FROM {$links} WHERE from_id IN ({$list})" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$values = array();

		foreach ( $by_row as $from => $hashes ) {
			foreach ( array_unique( (array) $hashes ) as $hash ) {
				$values[] = $wpdb->prepare( '(%d,%s)', (int) $from, (string) $hash );
			}
		}

		foreach ( array_chunk( $values, 200 ) as $chunk ) {
			$wpdb->query( "INSERT INTO {$links} (from_id, to_hash) VALUES " . implode( ',', $chunk ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		}
	}

	/**
	 * @param array $hashes Page path hashes.
	 * @return array Link counts by path hash.
	 */
	public static function inbound( array $hashes ) {
		global $wpdb;

		$hashes = array_values( array_filter( array_unique( $hashes ) ) );

		if ( ! $hashes ) {
			return array();
		}

		$links = self::links_table();
		$marks = implode( ',', array_fill( 0, count( $hashes ), '%s' ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT to_hash, COUNT(DISTINCT from_id) AS n FROM {$links} WHERE to_hash IN ({$marks}) GROUP BY to_hash", $hashes ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$out   = array();

		foreach ( (array) $rows as $row ) {
			$out[ $row['to_hash'] ] = (int) $row['n'];
		}

		return $out;
	}

	/**
	 * @param string $column Hash column.
	 * @param array  $hashes Hashes.
	 * @return array Count and two sample rows per hash that appears more than once.
	 */
	public static function shared( $column, array $hashes ) {
		global $wpdb;

		$column = in_array( $column, array( 'title_hash', 'desc_hash', 'text_hash' ), true ) ? $column : 'title_hash';
		$hashes = array_values( array_filter( array_unique( $hashes ) ) );

		if ( ! $hashes ) {
			return array();
		}

		$table = self::table();
		$marks = implode( ',', array_fill( 0, count( $hashes ), '%s' ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT {$column} AS h, COUNT(*) AS n, MIN(id) AS first_id, MAX(id) AS last_id FROM {$table} WHERE {$column} IN ({$marks}) AND hidden = 0 GROUP BY {$column} HAVING COUNT(*) > 1", $hashes ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

		if ( ! $rows ) {
			return array();
		}

		$ids = array();

		foreach ( $rows as $row ) {
			$ids[] = (int) $row['first_id'];
			$ids[] = (int) $row['last_id'];
		}

		$list   = implode( ',', array_unique( $ids ) );
		$titles = $wpdb->get_results( "SELECT id, title FROM {$table} WHERE id IN ({$list})", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$named  = array();

		foreach ( (array) $titles as $row ) {
			$named[ (int) $row['id'] ] = $row['title'];
		}

		$out = array();

		foreach ( $rows as $row ) {
			$out[ $row['h'] ] = array(
				'count' => (int) $row['n'],
				'a'     => array( (int) $row['first_id'], isset( $named[ (int) $row['first_id'] ] ) ? $named[ (int) $row['first_id'] ] : '' ),
				'b'     => array( (int) $row['last_id'], isset( $named[ (int) $row['last_id'] ] ) ? $named[ (int) $row['last_id'] ] : '' ),
			);
		}

		return $out;
	}

	/**
	 * @param int $after Row id.
	 * @param int $limit Rows.
	 * @return array
	 */
	public static function rows_after( $after, $limit ) {
		global $wpdb;

		$table = self::table();

		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE id > %d ORDER BY id ASC LIMIT %d", (int) $after, (int) $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * @param array $ids Row ids.
	 * @return array
	 */
	public static function rows( array $ids ) {
		global $wpdb;

		if ( ! $ids ) {
			return array();
		}

		$table = self::table();
		$list  = implode( ',', array_map( 'intval', $ids ) );

		return (array) $wpdb->get_results( "SELECT * FROM {$table} WHERE id IN ({$list})", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * @param array $title_hashes Title hashes.
	 * @param array $desc_hashes  Description hashes.
	 * @param array $text_hashes  Product text hashes.
	 * @param array $path_hashes  Link targets.
	 * @param int   $limit        Rows.
	 * @return array
	 */
	public static function neighbours( array $title_hashes, array $desc_hashes, array $text_hashes, array $path_hashes, $limit = 100 ) {
		global $wpdb;

		$table = self::table();
		$out   = array();

		foreach ( array(
			'title_hash' => $title_hashes,
			'desc_hash'  => $desc_hashes,
			'text_hash'  => $text_hashes,
			'path_hash'  => $path_hashes,
		) as $column => $hashes ) {
			$hashes = array_values( array_filter( array_unique( $hashes ) ) );

			if ( ! $hashes ) {
				continue;
			}

			$marks = implode( ',', array_fill( 0, count( $hashes ), '%s' ) );
			$args  = array_merge( $hashes, array( (int) $limit ) );
			$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE {$column} IN ({$marks}) LIMIT %d", $args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$out   = array_merge( $out, array_map( 'intval', (array) $ids ) );
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * @param string $kind post or term.
	 * @param int    $id   Post or term id.
	 * @return array|null
	 */
	public static function page( $kind, $id ) {
		global $wpdb;

		$table = self::table();
		$where = 'term' === $kind ? "page_type = 'category'" : "page_type <> 'category'";
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE post_id = %d AND {$where} LIMIT 1", (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $row ? $row : null;
	}

	/**
	 * @param array $hashes Path hashes.
	 * @return array Rows by path hash.
	 */
	public static function by_path( array $hashes ) {
		global $wpdb;

		$hashes = array_values( array_filter( array_unique( $hashes ) ) );
		$out    = array();

		if ( ! $hashes ) {
			return $out;
		}

		$table = self::table();

		foreach ( array_chunk( $hashes, 200 ) as $chunk ) {
			$marks = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, post_id, page_type, title, path_hash FROM {$table} WHERE path_hash IN ({$marks})", $chunk ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

			foreach ( (array) $rows as $row ) {
				$out[ $row['path_hash'] ] = $row;
			}
		}

		return $out;
	}

	/**
	 * @param array $ids Post ids.
	 * @return array Rows by post id.
	 */
	public static function by_post( array $ids ) {
		global $wpdb;

		if ( ! $ids ) {
			return array();
		}

		$table = self::table();
		$list  = implode( ',', array_map( 'intval', $ids ) );
		$rows  = $wpdb->get_results( "SELECT id, post_id, page_type, title, path_hash FROM {$table} WHERE post_id IN ({$list}) AND page_type <> 'category'", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$out   = array();

		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['post_id'] ] = $row;
		}

		return $out;
	}

	/**
	 * @param int $limit Rows.
	 * @return array
	 */
	public static function topic_pages( $limit = 400 ) {
		global $wpdb;

		$table = self::table();

		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, post_id, page_type, title, path_hash FROM {$table} WHERE page_type IN ('policy', 'page') ORDER BY page_type DESC, id ASC LIMIT %d", (int) $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * @param int $limit Rows.
	 * @return array
	 */
	public static function product_names( $limit = 20000 ) {
		global $wpdb;

		$table = self::table();

		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT post_id, title FROM {$table} WHERE page_type = 'product' ORDER BY id ASC LIMIT %d", (int) $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * @return array Totals by page type.
	 */
	public static function type_totals() {
		global $wpdb;

		$table = self::table();
		$rows  = $wpdb->get_results( "SELECT page_type, COUNT(*) AS pages, SUM(score) AS points, SUM(passed) AS passed, SUM(total) AS total, SUM(unchecked) AS unchecked, SUM(must) AS must, SUM(worth) AS worth FROM {$table} GROUP BY page_type", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$out   = array();

		foreach ( (array) $rows as $row ) {
			$out[ $row['page_type'] ] = array_map( 'intval', array_diff_key( $row, array( 'page_type' => 1 ) ) );
		}

		return $out;
	}

	/**
	 * @return array Failing checks with pages affected and shoppers behind them.
	 */
	public static function fail_counts() {
		global $wpdb;

		$table = self::table();
		$rows  = $wpdb->get_results( "SELECT page_type, fails, COUNT(*) AS pages, SUM(asked) AS asked FROM {$table} WHERE fails <> '' GROUP BY page_type, fails", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$out   = array();

		foreach ( (array) $rows as $row ) {
			foreach ( array_filter( explode( ',', $row['fails'] ) ) as $id ) {
				if ( ! isset( $out[ $id ] ) ) {
					$out[ $id ] = array(
						'pages'    => 0,
						'products' => 0,
						'asked'    => 0,
					);
				}

				$out[ $id ]['pages'] += (int) $row['pages'];
				$out[ $id ]['asked'] += (int) $row['asked'];

				if ( 'product' === $row['page_type'] ) {
					$out[ $id ]['products'] += (int) $row['pages'];
				}
			}
		}

		return $out;
	}

	/**
	 * @return int Pages with a fault that keeps them out of search or makes them hard to show.
	 */
	public static function fault_pages() {
		global $wpdb;

		$table = self::table();

		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE fails LIKE '%,hidden,%' OR fails LIKE '%,title,%' OR fails LIKE '%,dup_title,%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * @return array Pages by state.
	 */
	public static function states() {
		global $wpdb;

		$table = self::table();
		$row   = $wpdb->get_row( "SELECT SUM(CASE WHEN must > 0 THEN 1 ELSE 0 END) AS must, SUM(CASE WHEN must = 0 AND worth > 0 THEN 1 ELSE 0 END) AS worth, SUM(CASE WHEN must = 0 AND worth = 0 THEN 1 ELSE 0 END) AS good FROM {$table}", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return array(
			'must'  => (int) ( $row['must'] ?? 0 ),
			'worth' => (int) ( $row['worth'] ?? 0 ),
			'good'  => (int) ( $row['good'] ?? 0 ),
		);
	}

	/**
	 * @param array $args Filters: type, issue, find, page.
	 * @return array Rows and total.
	 */
	public static function listing( array $args ) {
		global $wpdb;

		$table = self::table();
		$where = array( '1 = 1' );
		$binds = array();

		if ( ! empty( $args['type'] ) ) {
			$where[] = 'page_type = %s';
			$binds[] = (string) $args['type'];
		}

		if ( ! empty( $args['issue'] ) ) {
			$where[] = 'fails LIKE %s';
			$binds[] = '%,' . $wpdb->esc_like( (string) $args['issue'] ) . ',%';
		}

		if ( isset( $args['find'] ) && '' !== (string) $args['find'] ) {
			$where[] = 'title LIKE %s';
			$binds[] = '%' . $wpdb->esc_like( (string) $args['find'] ) . '%';
		}

		$clause = implode( ' AND ', $where );
		$count  = "SELECT COUNT(*) FROM {$table} WHERE {$clause}";
		$total  = (int) $wpdb->get_var( $binds ? $wpdb->prepare( $count, $binds ) : $count ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared

		$page   = max( 1, (int) ( $args['page'] ?? 1 ) );
		$offset = ( $page - 1 ) * self::PER_PAGE;
		$sorted = self::SORTED;
		$select = "SELECT id, post_id, page_type, title, score, fails, asked, unanswered, must, worth FROM {$table} WHERE {$clause} ORDER BY {$sorted} LIMIT %d OFFSET %d";
		$rows   = $wpdb->get_results( $wpdb->prepare( $select, array_merge( $binds, array( self::PER_PAGE, $offset ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared

		return array(
			'rows'  => (array) $rows,
			'total' => $total,
		);
	}

	/**
	 * @param string $issue Failing check.
	 * @param int    $limit Rows.
	 * @return array
	 */
	public static function sample( $issue, $limit = 3 ) {
		global $wpdb;

		$table  = self::table();
		$sorted = self::SORTED;
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, page_type, title FROM {$table} WHERE fails LIKE %s ORDER BY {$sorted} LIMIT %d", '%,' . $wpdb->esc_like( (string) $issue ) . ',%', (int) $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return (array) $rows;
	}
}
