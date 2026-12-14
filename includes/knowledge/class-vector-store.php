<?php
/**
 * Storage and search over indexed knowledge records.
 *
 * @package Nili
 */

namespace Nili\Knowledge;

use Nili\Activator;
use Nili\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Owns the knowledge table: writes records, and searches them two ways.
 *
 * Embeddings are L2-normalised before storage, so cosine similarity reduces to
 * a dot product and the read path does no square roots.
 */
class Vector_Store {

	/**
	 * Rows scanned in a brute-force similarity pass before the lexical index is
	 * used to narrow candidates instead.
	 */
	const SCAN_LIMIT = 3000;

	/**
	 * A term in more than this share of records is treated as carrying no
	 * meaning, however long it is.
	 *
	 * Measured on a shop of 26 records: "the" appears in 62 per cent of them and
	 * "for" in 69, while every word that actually identifies a product, from
	 * "ridgeline" to "shipping", sits at 19 per cent or below. Anything above
	 * this is a word the shop uses everywhere, and matching on it returns the
	 * catalogue rather than an answer.
	 */
	const COMMON_TERM_SHARE = 0.4;

	/**
	 * Fully qualified table name.
	 *
	 * @return string
	 */
	public static function table() {
		return Activator::table( 'knowledge' );
	}

	/**
	 * Insert or update one record.
	 *
	 * @param array $record Record fields.
	 * @return bool
	 */
	public static function upsert( array $record ) {
		global $wpdb;

		$table  = self::table();
		$vector = isset( $record['embedding'] ) && is_array( $record['embedding'] ) ? $record['embedding'] : null;

		$data = array(
			'source_type'     => (string) $record['source_type'],
			'source_id'       => (string) $record['source_id'],
			'chunk_index'     => isset( $record['chunk_index'] ) ? (int) $record['chunk_index'] : 0,
			'content_hash'    => (string) $record['content_hash'],
			'title'           => isset( $record['title'] ) ? (string) $record['title'] : '',
			'url'             => isset( $record['url'] ) ? (string) $record['url'] : '',
			'image_url'       => isset( $record['image'] ) ? (string) $record['image'] : '',
			'body'            => isset( $record['body'] ) ? (string) $record['body'] : '',
			'embedding'       => $vector ? self::pack( self::normalise( $vector ) ) : null,
			'embedding_model' => isset( $record['embedding_model'] ) ? (string) $record['embedding_model'] : '',
			'dimensions'      => $vector ? count( $vector ) : 0,
			'updated_at'      => current_time( 'mysql', true ),
		);

		$existing = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE source_type = %s AND source_id = %s AND chunk_index = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$data['source_type'],
				$data['source_id'],
				$data['chunk_index']
			)
		);

		$written = $existing
			? $wpdb->update( $table, $data, array( 'id' => (int) $existing ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			: $wpdb->insert( $table, $data ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		if ( false === $written ) {
			// A write that fails quietly is how an index ends up empty while
			// the scan reports success. Say so, once, with the reason.
			Logger::error(
				'Could not store a knowledge record.',
				array(
					'source' => $data['source_type'] . ':' . $data['source_id'],
					'db'     => $wpdb->last_error,
				)
			);

			return false;
		}

		return true;
	}

	/**
	 * Map of "source_id:chunk_index" to stored content hash.
	 *
	 * Lets the indexer skip records whose text has not changed, which is what
	 * makes a refresh cheap on a large catalogue.
	 *
	 * @param string $source_type Source bucket.
	 * @return array<string,string>
	 */
	public static function hashes( $source_type ) {
		global $wpdb;

		$table = self::table();
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"SELECT source_id, chunk_index, content_hash, dimensions, embedding IS NOT NULL AS has_vector FROM {$table} WHERE source_type = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$source_type
			),
			ARRAY_A
		);

		$map = array();
		foreach ( (array) $rows as $row ) {
			$map[ $row['source_id'] . ':' . (int) $row['chunk_index'] ] = array(
				'hash'       => $row['content_hash'],
				'has_vector' => (bool) $row['has_vector'],
				'dimensions' => (int) $row['dimensions'],
			);
		}

		return $map;
	}

	/**
	 * Mark a record as seen in the current run without rewriting its vector.
	 *
	 * Unchanged records still need a fresh timestamp so the prune step can tell
	 * "not touched this run" from "no longer exists".
	 *
	 * @param string $source_type Source bucket.
	 * @param string $source_id   Source identifier.
	 * @param int    $chunk_index Chunk number.
	 * @return void
	 */
	public static function touch( $source_type, $source_id, $chunk_index = 0 ) {
		global $wpdb;

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table(),
			array( 'updated_at' => current_time( 'mysql', true ) ),
			array(
				'source_type' => $source_type,
				'source_id'   => (string) $source_id,
				'chunk_index' => (int) $chunk_index,
			)
		);
	}

	/**
	 * Delete records of a type that were not touched during the current run.
	 *
	 * @param string $source_type Source bucket.
	 * @param string $since       UTC datetime marking the start of the run.
	 * @return int Rows deleted.
	 */
	public static function prune_stale( $source_type, $since ) {
		global $wpdb;

		$table = self::table();

		return (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE source_type = %s AND updated_at < %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$source_type,
				$since
			)
		);
	}

	/**
	 * Delete every record for one source item.
	 *
	 * @param string $source_type Source bucket.
	 * @param string $source_id   Source identifier.
	 * @return int Rows deleted.
	 */
	public static function forget( $source_type, $source_id ) {
		global $wpdb;

		return (int) $wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table(),
			array(
				'source_type' => $source_type,
				'source_id'   => (string) $source_id,
			)
		);
	}

	/**
	 * Count stored records.
	 *
	 * @param string|null $source_type Restrict to one bucket.
	 * @return int
	 */
	public static function count( ...$args ) {
		return \Nili\Memo::remember( __METHOD__, $args, static function () use ( $args ) {
			return self::count_fresh( ...$args );
		} );
	}

	private static function count_fresh( $source_type = null ) {
		global $wpdb;

		$table = self::table();

		if ( null === $source_type ) {
			return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE source_type = %s", $source_type ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	public static function count_dimensions( $dimensions ) {
		global $wpdb;

		$table = self::table();

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE embedding IS NOT NULL AND dimensions = %d", (int) $dimensions ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/**
	 * Count records belonging to one source item.
	 *
	 * @param string $source_type Source bucket.
	 * @param string $source_id   Source identifier.
	 * @return int
	 */
	public static function count_for_source( $source_type, $source_id ) {
		global $wpdb;

		$table = self::table();

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE source_type = %s AND source_id = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$source_type,
				(string) $source_id
			)
		);
	}

	/**
	 * Per-bucket record counts for the admin dashboard.
	 *
	 * @return array<string,int>
	 */
	public static function counts_by_type( ...$args ) {
		return \Nili\Memo::remember( __METHOD__, $args, static function () use ( $args ) {
			return self::counts_by_type_fresh( ...$args );
		} );
	}

	private static function counts_by_type_fresh() {
		global $wpdb;

		$table = self::table();
		$rows  = $wpdb->get_results( "SELECT source_type, COUNT(*) AS total FROM {$table} GROUP BY source_type", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$counts = array();
		foreach ( (array) $rows as $row ) {
			$counts[ $row['source_type'] ] = (int) $row['total'];
		}

		return $counts;
	}

	/**
	 * Empty the knowledge table.
	 *
	 * @return void
	 */
	public static function clear() {
		global $wpdb;

		$table = self::table();
		$wpdb->query( "TRUNCATE TABLE {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Rank records by embedding similarity to a query vector.
	 *
	 * Scores ids first and hydrates only the winners, so a wide catalogue never
	 * pulls every record body into memory.
	 *
	 * @param array $query_vector Query embedding.
	 * @param int   $limit        Rows to return.
	 * @param array $candidates   Optional id whitelist from the lexical pass.
	 * @return array List of rows with a 'score' key.
	 */
	public static function search_by_vector( array $query_vector, $limit = 8, array $candidates = array(), $pages = 0 ) {
		global $wpdb;

		if ( ! $query_vector ) {
			return array();
		}

		$table = self::table();
		$query = self::normalise( $query_vector );
		$dims  = count( $query );

		if ( $candidates ) {
			$placeholders = implode( ', ', array_fill( 0, count( $candidates ), '%d' ) );
			$rows         = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
				$wpdb->prepare(
					"SELECT id, source_type, embedding FROM {$table} WHERE embedding IS NOT NULL AND dimensions = %d AND id IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					array_merge( array( $dims ), array_map( 'intval', $candidates ) )
				),
				ARRAY_A
			);
		} else {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
				$wpdb->prepare(
					"SELECT id, source_type, embedding FROM {$table} WHERE embedding IS NOT NULL AND dimensions = %d ORDER BY id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$dims,
					self::SCAN_LIMIT
				),
				ARRAY_A
			);
		}

		/*
		 * Every stored vector was written at whatever width the provider returned at
		 * the time. Change provider and the filter above matches nothing, similarity
		 * search returns empty, and answers fall back to keyword matching alone.
		 * A real degradation with no visible symptom, so say so in the log.
		 */
		if ( ! $rows && self::count() > 0 ) {
			Logger::error(
				'No stored vectors match the current embedding width, similarity search is inactive and answers are using keyword matching only. Re-index to rebuild it.',
				array( 'expected_dimensions' => $dims )
			);
		}

		$scored  = array();
		$content = array();
		foreach ( (array) $rows as $row ) {
			$vector = self::unpack( $row['embedding'] );
			if ( count( $vector ) !== $dims ) {
				continue;
			}

			$dot = 0.0;
			for ( $i = 0; $i < $dims; $i++ ) {
				$dot += $query[ $i ] * $vector[ $i ];
			}

			$scored[ (int) $row['id'] ] = $dot;

			if ( 'product' !== ( $row['source_type'] ?? 'product' ) ) {
				$content[ (int) $row['id'] ] = $dot;
			}
		}

		if ( ! $scored ) {
			return array();
		}

		arsort( $scored );
		$top = array_slice( $scored, 0, max( 1, (int) $limit ), true );

		if ( $pages > 0 && $content ) {
			arsort( $content );

			foreach ( array_slice( $content, 0, (int) $pages, true ) as $id => $dot ) {
				if ( ! isset( $top[ $id ] ) ) {
					$top[ $id ] = $dot;
				}
			}
		}

		return self::hydrate( array_keys( $top ), $top );
	}

	/**
	 * Rank records by keyword relevance.
	 *
	 * Uses a MySQL full-text index where one exists, which catches exact SKUs
	 * and model numbers that embeddings routinely miss. Falls back to LIKE on
	 * installations without full-text support.
	 *
	 * @param string $query Search terms.
	 * @param int    $limit Rows to return.
	 * @return array List of rows with a 'score' key.
	 */
	public static function search_by_keyword( $query, $limit = 8 ) {
		global $wpdb;

		$terms = self::tokenise( $query );
		if ( ! $terms ) {
			return array();
		}

		$table = self::table();

		if ( self::has_fulltext_index() ) {
			$terms = self::fulltext_terms( $terms );

			if ( ! $terms ) {
				return array();
			}

			$expression = implode( ' ', array_map( static function ( $term ) {
				return '+' . $term . '*';
			}, array_slice( $terms, 0, 12 ) ) );

			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
				$wpdb->prepare(
					"SELECT id, MATCH(title, body) AGAINST (%s IN BOOLEAN MODE) AS score
					 FROM {$table}
					 WHERE MATCH(title, body) AGAINST (%s IN BOOLEAN MODE)
					 ORDER BY score DESC
					 LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$expression,
					$expression,
					max( 1, (int) $limit )
				),
				ARRAY_A
			);

			// Boolean mode with every term required can return nothing; retry
			// with any-term matching before giving up on keywords entirely.
			if ( ! $rows ) {
				$loose = implode( ' ', array_map( static function ( $term ) {
					return $term . '*';
				}, array_slice( $terms, 0, 12 ) ) );

				$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
					$wpdb->prepare(
						"SELECT id, MATCH(title, body) AGAINST (%s IN BOOLEAN MODE) AS score
						 FROM {$table}
						 WHERE MATCH(title, body) AGAINST (%s IN BOOLEAN MODE)
						 ORDER BY score DESC
						 LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						$loose,
						$loose,
						max( 1, (int) $limit )
					),
					ARRAY_A
				);
			}
		} else {
			$rows = self::like_search( $terms, $limit );
		}

		$scores = array();
		foreach ( (array) $rows as $row ) {
			$scores[ (int) $row['id'] ] = (float) $row['score'];
		}

		return $scores ? self::hydrate( array_keys( $scores ), $scores ) : array();
	}

	public static function fulltext_terms( array $terms ) {
		$out = array();

		foreach ( $terms as $term ) {
			foreach ( preg_split( '/[-_]+/u', (string) $term, -1, PREG_SPLIT_NO_EMPTY ) as $part ) {
				if ( mb_strlen( $part ) >= 3 ) {
					$out[] = $part;
				}
			}
		}

		$out = array_values( array_unique( $out ) );

		if ( $out ) {
			return $out;
		}

		return array_values( array_filter( array_map( static function ( $term ) {
			return preg_replace( '/[-_]+/u', '', (string) $term );
		}, $terms ) ) );
	}

	public static function by_urls( array $urls, $limit = 3 ) {
		global $wpdb;

		$wanted = array();

		foreach ( $urls as $url ) {
			$url = trim( (string) $url );

			if ( '' !== $url ) {
				$wanted[] = untrailingslashit( $url );
				$wanted[] = trailingslashit( $url );
			}
		}

		$wanted = array_values( array_unique( $wanted ) );

		if ( ! $wanted ) {
			return array();
		}

		$table        = self::table();
		$placeholders = implode( ', ', array_fill( 0, count( $wanted ), '%s' ) );
		$rows         = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"SELECT id, source_type, source_id, title, url, image_url, body FROM {$table} WHERE chunk_index = 0 AND url IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wanted
			),
			ARRAY_A
		);

		$by_url = array();

		foreach ( $rows as $row ) {
			$row['id']    = (int) $row['id'];
			$row['score'] = 1.0;
			$by_url[ untrailingslashit( (string) $row['url'] ) ] = $row;
		}

		$out = array();

		foreach ( $urls as $url ) {
			$key = untrailingslashit( trim( (string) $url ) );

			if ( isset( $by_url[ $key ] ) && ! isset( $out[ $key ] ) ) {
				$out[ $key ] = $by_url[ $key ];
			}
		}

		return array_slice( array_values( $out ), 0, max( 1, (int) $limit ) );
	}

	/**
	 * Ids of the best keyword matches, used to narrow a similarity scan.
	 *
	 * @param string $query Search terms.
	 * @param int    $limit Ids to return.
	 * @return array<int>
	 */
	public static function keyword_candidates( $query, $limit = 200 ) {
		$rows = self::search_by_keyword( $query, $limit );

		return array_map( static function ( $row ) {
			return (int) $row['id'];
		}, $rows );
	}

	/**
	 * Whether a brute-force similarity scan still covers the whole table.
	 *
	 * @return bool
	 */
	public static function fits_full_scan() {
		return self::count() <= self::SCAN_LIMIT;
	}

	/**
	 * Keyword search without a full-text index.
	 *
	 * This used to select `1 AS score` for every row that matched any term,
	 * which meant a hit on "your" counted exactly as much as a hit on
	 * "ridgeline". Since groundedness falls back to keyword hits when there is
	 * no similarity score, a shop with no embeddings reported every question as
	 * answered, and the worklist it pays for stayed empty.
	 *
	 * Terms are weighted by how rare they are in this shop's own writing. A word
	 * appearing in most records identifies nothing and is dropped; what remains
	 * has to actually match. That is a stopword list derived from the shop
	 * rather than from a dictionary, which matters because a dictionary would
	 * have to exist for every language a shop might be written in.
	 *
	 * @param array $terms Tokenised query.
	 * @param int   $limit Rows to return.
	 * @return array
	 */
	private static function like_search( array $terms, $limit ) {
		global $wpdb;

		$table = self::table();
		$total = self::count();

		if ( ! $total ) {
			return array();
		}

		$useful = array();

		foreach ( array_slice( $terms, 0, 6 ) as $term ) {
			$share = self::document_frequency( $term ) / $total;

			if ( $share <= self::COMMON_TERM_SHARE ) {
				$useful[] = $term;
			}
		}

		/*
		 * Every term was common. The question was built entirely from words this
		 * shop uses everywhere, so there is nothing here to match on. Returning
		 * the whole catalogue would be worse than returning none of it.
		 */
		if ( ! $useful ) {
			return array();
		}

		$cases = array();
		$where = array();
		$args  = array();

		foreach ( $useful as $term ) {
			$like = '%' . $wpdb->esc_like( $term ) . '%';

			// Each term contributes an equal share, so the score is the
			// proportion of the question's meaningful words a record carries.
			$cases[] = 'CASE WHEN (title LIKE %s OR body LIKE %s) THEN 1 ELSE 0 END';
			$where[] = '(title LIKE %s OR body LIKE %s)';

			$args[] = $like;
			$args[] = $like;
		}

		// The CASE list is bound first, then the WHERE list, so the arguments
		// have to be given twice in that order.
		$args   = array_merge( $args, $args );
		$args[] = max( 1, (int) $limit );

		// Written with a decimal point on purpose. Both MySQL and SQLite divide
		// integers into an integer, so "2 / 3" scored zero and every partial
		// match looked like no match at all.
		$divisor = number_format( (float) max( 1, count( $useful ) ), 1, '.', '' );

		/*
		 * Only hardcoded fragments written above are interpolated, each carrying
		 * %s placeholders; every value is in $args and bound by prepare().
		 * $divisor is an integer this function computed.
		 */
		$sql = 'SELECT id, ( ' . implode( ' + ', $cases ) . " ) / {$divisor} AS score
			 FROM {$table}
			 WHERE " . implode( ' OR ', $where ) . '
			 ORDER BY score DESC
			 LIMIT %d';

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare( $sql, $args ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			ARRAY_A
		);

		return (array) $rows;
	}

	/**
	 * How many records contain a term.
	 *
	 * Cached per term: a handful of counts per search is affordable, the same
	 * counts on every search is not.
	 *
	 * @param string $term Single token.
	 * @return int
	 */
	private static function document_frequency( $term ) {
		global $wpdb;

		$key    = 'nili_df_' . md5( (string) $term );
		$cached = wp_cache_get( $key, 'nili' );

		if ( false !== $cached ) {
			return (int) $cached;
		}

		$table = self::table();
		$like  = '%' . $wpdb->esc_like( $term ) . '%';

		$count = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE title LIKE %s OR body LIKE %s", $like, $like ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		wp_cache_set( $key, $count, 'nili', HOUR_IN_SECONDS );

		return $count;
	}

	/**
	 * Load full rows for a set of ids, preserving the given score order.
	 *
	 * @param array $ids    Row ids.
	 * @param array $scores id => score map.
	 * @return array
	 */
	private static function hydrate( array $ids, array $scores ) {
		global $wpdb;

		if ( ! $ids ) {
			return array();
		}

		$table        = self::table();
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"SELECT id, source_type, source_id, title, url, image_url, body FROM {$table} WHERE id IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				array_map( 'intval', $ids )
			),
			ARRAY_A
		);

		$by_id = array();
		foreach ( (array) $rows as $row ) {
			$row['id']          = (int) $row['id'];
			$row['score']       = isset( $scores[ $row['id'] ] ) ? (float) $scores[ $row['id'] ] : 0.0;
			$by_id[ $row['id'] ] = $row;
		}

		$ordered = array();
		foreach ( $ids as $id ) {
			if ( isset( $by_id[ (int) $id ] ) ) {
				$ordered[] = $by_id[ (int) $id ];
			}
		}

		return $ordered;
	}

	/**
	 * Split a query into searchable tokens.
	 *
	 * @param string $query Raw query.
	 * @return array<string>
	 */
	private static function tokenise( $query ) {
		$query = strtolower( wp_strip_all_tags( (string) $query ) );
		$query = preg_replace( '/[^\p{L}\p{N}\-_]+/u', ' ', $query );
		$parts = preg_split( '/\s+/', (string) $query, -1, PREG_SPLIT_NO_EMPTY );

		if ( ! $parts ) {
			return array();
		}

		// Very short tokens fall below the full-text minimum and only add noise,
		// but a lone short query (a bare SKU, say) still deserves a search.
		$filtered = array_values( array_filter( $parts, static function ( $token ) {
			return mb_strlen( $token ) >= 3;
		} ) );

		return $filtered ? $filtered : array_slice( $parts, 0, 4 );
	}

	/**
	 * Whether the knowledge table carries a usable full-text index.
	 *
	 * @return bool
	 */
	public static function has_fulltext_index() {
		global $wpdb;

		$cached = wp_cache_get( 'nili_fulltext', 'nili' );
		if ( false !== $cached ) {
			return (bool) $cached;
		}

		$table   = self::table();
		$indexes = $wpdb->get_results( "SHOW INDEX FROM {$table} WHERE Key_name = 'search'", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$present = ! empty( $indexes );

		/*
		 * Asking whether the index is declared is not the same as asking whether
		 * MATCH will run, and the difference is not theoretical. The SQLite
		 * integration answers SHOW INDEX for compatibility and then fails on
		 * MATCH with a syntax error, so every keyword search on a SQLite site
		 * took the full-text branch, errored twice, and returned nothing. The
		 * LIKE fallback below it, which works perfectly, was never reached.
		 *
		 * Nothing surfaced, because a search that finds nothing looks exactly
		 * like a shop with nothing to find. On a site whose provider also has no
		 * embeddings, that left retrieval with no route at all.
		 *
		 * So run one and see. Cached for an hour like the answer it replaces.
		 */
		if ( $present ) {
			$suppress         = $wpdb->suppress_errors( true );
			$wpdb->last_error = '';

			$wpdb->get_var( "SELECT MATCH(title, body) AGAINST ('nili' IN BOOLEAN MODE) FROM {$table} LIMIT 1" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			$present = ( '' === $wpdb->last_error );

			$wpdb->suppress_errors( $suppress );
		}

		wp_cache_set( 'nili_fulltext', $present ? 1 : 0, 'nili', HOUR_IN_SECONDS );

		return $present;
	}

	/**
	 * Pack a float list for storage.
	 *
	 * The floats are packed to float32 and then base64-encoded. The encoding
	 * costs a third more space and is not optional: $wpdb escapes every value
	 * as UTF-8 text, so raw packed floats, full of null bytes and invalid
	 * sequences, do not survive the round trip. On SQLite the insert fails
	 * outright and silently; on MySQL the behaviour depends on the connection
	 * charset, which is worse, because it can corrupt rather than fail.
	 *
	 * @param array $vector Float list.
	 * @return string
	 */
	public static function pack( array $vector ) {
		return base64_encode( pack( 'g*', ...array_map( 'floatval', $vector ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Unpack a stored vector back into floats.
	 *
	 * @param string $blob Stored value.
	 * @return array
	 */
	public static function unpack( $blob ) {
		if ( ! is_string( $blob ) || '' === $blob ) {
			return array();
		}

		// Data, not code. Embeddings are stored base64 because a packed float
		// array is binary and a text column is the only thing every host's
		// database is guaranteed to hand back byte-for-byte. Strict mode, so
		// anything that is not valid base64 fails rather than half-decodes.
		$binary = base64_decode( $blob, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

		// Fall back to reading it as raw packed floats, so a store written by
		// an earlier build is still readable rather than silently empty.
		if ( false === $binary ) {
			$binary = $blob;
		}

		$values = unpack( 'g*', $binary );

		return false === $values ? array() : array_values( $values );
	}

	/**
	 * Scale a vector to unit length.
	 *
	 * @param array $vector Float list.
	 * @return array
	 */
	public static function normalise( array $vector ) {
		$sum = 0.0;
		foreach ( $vector as $value ) {
			$sum += (float) $value * (float) $value;
		}

		if ( $sum <= 0.0 ) {
			return array_map( 'floatval', $vector );
		}

		$magnitude = sqrt( $sum );

		return array_map(
			static function ( $value ) use ( $magnitude ) {
				return (float) $value / $magnitude;
			},
			$vector
		);
	}
}
