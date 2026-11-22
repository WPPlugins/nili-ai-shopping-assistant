<?php
/**
 * Drives ingestion of every knowledge source.
 *
 * @package Nili
 */

namespace Nili\Knowledge;

use Nili\Logger;
use Nili\Providers\Provider_Factory;
use Nili\Settings;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Batched, resumable indexing.
 *
 * Work is done a page at a time and progress is persisted between calls, so a
 * catalogue of any size can be indexed from the browser without hitting the
 * PHP time limit, and a refresh can pick up where a timeout left off.
 */
class Indexer {

	const STATE_OPTION  = 'nili_index_state';
	const EMBED_BATCH   = 32;
	const PRODUCT_PAGE  = 50;

	/*
	 * Pages are read fewer at a time than products. A product description is
	 * capped; a page is not, and can be tens of thousands of characters, so
	 * fifteen pages could mean seven sequential embedding round trips inside a
	 * single PHP request. Four keeps a step inside a shared host's execution
	 * limit even when every page is long.
	 */
	const CONTENT_PAGE  = 4;

	/*
	 * Hard ceiling on chunks embedded in one step, whatever the source. The page
	 * size above bounds the usual case; this bounds a single page holding an
	 * entire catalogue as text. Overflow is left for the next step, not dropped.
	 */
	const MAX_CHUNKS_PER_STEP = 60;

	/**
	 * Read the current run state.
	 *
	 * @return array
	 */
	public static function state() {
		$state = get_option( self::STATE_OPTION, array() );

		return wp_parse_args(
			is_array( $state ) ? $state : array(),
			array(
				'status'    => 'idle',
				'stage'     => '',
				'page'      => 1,
				'processed' => 0,
				'total'     => 0,
				'started'   => '',
				'finished'  => '',
				'mode'      => 'full',
				'message'   => '',
				'embedded'  => 0,
				'lexical'   => false,
			)
		);
	}

	public static function version() {
		$state = self::state();

		return substr( sha1( (string) $state['started'] . '|' . (string) $state['finished'] ), 0, 16 );
	}

	/**
	 * Persist run state.
	 *
	 * @param array $changes Fields to merge.
	 * @return array Updated state.
	 */
	private static function save( array $changes ) {
		$state = array_merge( self::state(), $changes );
		update_option( self::STATE_OPTION, $state, false );

		return $state;
	}

	/**
	 * Begin a run.
	 *
	 * @param string $mode full|incremental.
	 * @return array Initial state.
	 */
	public function start( $mode = 'full' ) {
		$provider = Provider_Factory::current();

		$total = Source_Products::total() + Source_Content::total() + count( Source_Files::attachment_ids() );

		return self::save(
			array(
				'status'    => 'running',
				'stage'     => 'products',
				'page'      => 1,
				'processed' => 0,
				'total'     => max( 1, $total ),
				'started'   => current_time( 'mysql', true ),
				'finished'  => '',
				'mode'      => 'incremental' === $mode ? 'incremental' : 'full',
				'message'   => '',
				'embedded'  => 0,
				// Recorded so the admin screen can explain retrieval quality
				// without ever using the word "embedding".
				'lexical'   => ! $provider->supports_embeddings(),
			)
		);
	}

	/**
	 * Process one batch of work.
	 *
	 * @return array Current state.
	 */
	public function step() {
		$state = self::state();

		if ( 'running' !== $state['status'] ) {
			return $state;
		}

		switch ( $state['stage'] ) {
			case 'products':
				return $this->step_products( $state );

			case 'content':
				return $this->step_content( $state );

			case 'files':
				return $this->step_files( $state );

			case 'prune':
				return $this->step_prune( $state );

			default:
				return $this->finish();
		}
	}

	/**
	 * Run a whole indexing pass to completion.
	 *
	 * Used by cron, where there is no browser to drive the loop.
	 *
	 * @param string $mode full|incremental.
	 * @return array Final state.
	 */
	public function run( $mode = 'full' ) {
		$this->start( $mode );

		$guard = 0;
		do {
			$state = $this->step();
			$guard++;
		} while ( 'running' === $state['status'] && $guard < 2000 );

		return $state;
	}

	/**
	 * Refresh only what changed.
	 *
	 * @return array Final state.
	 */
	public function run_incremental() {
		return $this->run( 'incremental' );
	}

	/**
	 * Index one page of products.
	 *
	 * @param array $state Current state.
	 * @return array
	 */
	private function step_products( array $state ) {
		if ( ! Settings::get( 'index_products' ) || ! Source_Products::is_available() ) {
			return self::save(
				array(
					'stage' => 'content',
					'page'  => 1,
				)
			);
		}

		$page   = (int) $state['page'];
		$result = Source_Products::page( $page, self::PRODUCT_PAGE );

		$outcome = $this->store( $result['records'], Source_Products::TYPE, $state['mode'] );
		if ( is_wp_error( $outcome ) ) {
			return $this->fail( $outcome );
		}

		$processed = (int) $state['processed'] + count( $result['records'] );
		$done      = $page >= (int) $result['total_pages'] || ! $result['records'];

		return self::save(
			array(
				'stage'     => $done ? 'content' : 'products',
				'page'      => $done ? 1 : $page + 1,
				'processed' => $processed,
				'embedded'  => (int) $state['embedded'] + $outcome,
			)
		);
	}

	/**
	 * Index one page of pages and posts.
	 *
	 * @param array $state Current state.
	 * @return array
	 */
	private function step_content( array $state ) {
		if ( ! Source_Content::post_types() ) {
			return self::save(
				array(
					'stage' => 'files',
					'page'  => 1,
				)
			);
		}

		$page   = (int) $state['page'];
		$result = Source_Content::page( $page, self::CONTENT_PAGE );

		$outcome = $this->store( $result['records'], Source_Content::TYPE, $state['mode'] );
		if ( is_wp_error( $outcome ) ) {
			return $this->fail( $outcome );
		}

		$processed = (int) $state['processed'] + self::CONTENT_PAGE;
		$done      = $page >= (int) $result['total_pages'];

		return self::save(
			array(
				'stage'     => $done ? 'files' : 'content',
				'page'      => $done ? 1 : $page + 1,
				'processed' => min( $processed, (int) $state['total'] ),
				'embedded'  => (int) $state['embedded'] + $outcome,
			)
		);
	}

	/**
	 * Index uploaded documents.
	 *
	 * @param array $state Current state.
	 * @return array
	 */
	private function step_files( array $state ) {
		$records = Source_Files::records();

		$outcome = $this->store( $records, Source_Files::TYPE, $state['mode'] );
		if ( is_wp_error( $outcome ) ) {
			return $this->fail( $outcome );
		}

		$answers = $this->store( Source_Owner_Answers::records(), Source_Owner_Answers::TYPE, $state['mode'] );
		if ( is_wp_error( $answers ) ) {
			return $this->fail( $answers );
		}

		$outcome += $answers;

		$shipping = $this->store( Source_Shipping::records(), Source_Shipping::TYPE, $state['mode'] );
		if ( is_wp_error( $shipping ) ) {
			return $this->fail( $shipping );
		}

		$outcome += $shipping;

		return self::save(
			array(
				'stage'     => 'prune',
				'processed' => (int) $state['total'],
				'embedded'  => (int) $state['embedded'] + $outcome,
			)
		);
	}

	/**
	 * Drop records for items that no longer exist.
	 *
	 * @param array $state Current state.
	 * @return array
	 */
	private function step_prune( array $state ) {
		$since = (string) $state['started'];

		if ( '' !== $since ) {
			foreach ( array( Source_Products::TYPE, Source_Content::TYPE, Source_Files::TYPE, Source_Owner_Answers::TYPE, Source_Shipping::TYPE ) as $type ) {
				// Only prune buckets this run actually visited, or disabling a
				// source would quietly delete the records of another.
				if ( Source_Products::TYPE === $type && ! Settings::get( 'index_products' ) ) {
					continue;
				}

				if ( Source_Content::TYPE === $type && ! Source_Content::post_types() ) {
					continue;
				}

				Vector_Store::prune_stale( $type, $since );
			}
		}

		return $this->finish();
	}

	/**
	 * Mark the run complete.
	 *
	 * @return array
	 */
	private function finish() {
		Settings::update( array( 'setup_complete' => true ) );

		// Costs nothing and needs no network, so it runs on every pass. This is
		// what greets the owner the moment the scan finishes.
		Health_Check::run();

		$provider = Provider_Factory::current();

		if ( method_exists( $provider, 'index_finished' ) ) {
			$provider->index_finished();
		}

		return self::save(
			array(
				'status'   => 'done',
				'stage'    => '',
				'finished' => current_time( 'mysql', true ),
			)
		);
	}

	/**
	 * Abort the run with a message the admin can act on.
	 *
	 * @param WP_Error $error Failure cause.
	 * @return array
	 */
	private function fail( WP_Error $error ) {
		Logger::error( 'Indexing stopped: ' . $error->get_error_message(), array( 'code' => $error->get_error_code() ) );

		return self::save(
			array(
				'status'   => 'error',
				'message'  => $error->get_error_message(),
				'finished' => current_time( 'mysql', true ),
			)
		);
	}

	/**
	 * Embed and write a batch of records.
	 *
	 * @param array  $records Records to store.
	 * @param string $type    Source bucket.
	 * @param string $mode    full|incremental.
	 * @return int|WP_Error Number of records embedded, or a fatal error.
	 */
	private function store( array $records, $type, $mode ) {
		if ( ! $records ) {
			return 0;
		}

		$known   = 'incremental' === $mode ? Vector_Store::hashes( $type ) : array();
		$pending = array();

		// Width the provider in use would return today. Zero when it cannot be
		// determined, in which case the check below stands down rather than
		// re-embedding a whole catalogue on a guess.
		$expected_width = Provider_Factory::current()->expected_embedding_width(
			Provider_Factory::model_for( 'embed' )
		);

		foreach ( $records as $record ) {
			$record['content_hash'] = sha1( $record['body'] );
			$key                    = $record['source_id'] . ':' . (int) $record['chunk_index'];

			/*
			 * Unchanged and already embedded: touch the timestamp so the prune step keeps
			 * it, and skip the API call.
			 * 
			 * Width has to match as well as content. A stored vector is only comparable
			 * to a query of the same width, so a change of provider or dimension count
			 * leaves the old vector unmatchable. The content hash cannot see that.
			 */
			$seen = isset( $known[ $key ] ) ? $known[ $key ] : null;

			// Guarded on $seen so a chunk that has never been embedded does not
			// read a dimensions offset off null; the || short-circuit used to
			// evaluate the right side before the isset() below could stand down.
			$width_ok = ! $expected_width || ( $seen && (int) $seen['dimensions'] === $expected_width );

			if ( $seen && $seen['hash'] === $record['content_hash'] && $seen['has_vector'] && $width_ok ) {
				Vector_Store::touch( $type, $record['source_id'], (int) $record['chunk_index'] );
				continue;
			}

			$pending[] = $record;
		}

		if ( ! $pending ) {
			return 0;
		}

		$provider = Provider_Factory::current();
		$embedded = 0;

		// Tracked so a run that stores nothing cannot report success. An index
		// that is silently empty looks identical to a working one until a
		// shopper asks a question and the assistant knows nothing.
		$stored = 0;
		$failed = 0;

		$write = static function ( $record ) use ( &$stored, &$failed ) {
			if ( Vector_Store::upsert( $record ) ) {
				$stored++;

				return;
			}

			$failed++;
		};

		if ( $provider->supports_embeddings() ) {
			$model = Provider_Factory::model_for( 'embed' );

			/*
			 * A step that would embed more than the ceiling stores the overflow without
			 * vectors rather than risking the PHP request being killed. Those records
			 * stay findable by keyword, and the next incremental run embeds them: their
			 * hash is unchanged but they have no vector, which the skip check tests.
			 */
			$overflow = array_slice( $pending, self::MAX_CHUNKS_PER_STEP );
			$pending  = array_slice( $pending, 0, self::MAX_CHUNKS_PER_STEP );

			if ( $overflow ) {
				Logger::error(
					'A step produced more chunks than one request should embed; the remainder is stored for keyword search and will be embedded on the next refresh.',
					array(
						'embedded_now' => count( $pending ),
						'deferred'     => count( $overflow ),
					)
				);

				foreach ( $overflow as $record ) {
					$write( $record );
				}
			}

			foreach ( array_chunk( $pending, self::EMBED_BATCH ) as $batch ) {
				$texts  = array_map(
					static function ( $record ) {
						return $record['body'];
					},
					$batch
				);
				$result = $provider->embed(
					$texts,
					array(
						'model'   => $model,
						'purpose' => 'index',
					)
				);

				if ( is_wp_error( $result ) ) {
					// A bad key or an empty account will not fix itself; stop.
					if ( in_array( $result->get_error_code(), array( 'nili_auth', 'nili_quota', 'nili_no_key' ), true ) ) {
						return $result;
					}

					// Anything else is transient. Store the records without
					// vectors so keyword search can still find them, and let a
					// later refresh fill the vectors in.
					Logger::error( 'Embedding batch failed; storing records for keyword search only.', array( 'code' => $result->get_error_code() ) );

					foreach ( $batch as $record ) {
						$write( $record );
					}

					continue;
				}

				$vectors = isset( $result['vectors'] ) ? $result['vectors'] : array();

				foreach ( $batch as $index => $record ) {
					if ( isset( $vectors[ $index ] ) && is_array( $vectors[ $index ] ) ) {
						$record['embedding']       = $vectors[ $index ];
						$record['embedding_model'] = $model;
						$embedded++;
					}

					$write( $record );
				}
			}

			return $this->settle( $stored, $failed, $embedded );
		}

		// Provider has no embeddings endpoint: keyword retrieval only.
		foreach ( $pending as $record ) {
			$write( $record );
		}

		return $this->settle( $stored, $failed, 0 );
	}

	/**
	 * Decide whether a batch of writes counts as success.
	 *
	 * @param int $stored   Records written.
	 * @param int $failed   Records that could not be written.
	 * @param int $embedded Records that received a vector.
	 * @return int|WP_Error
	 */
	private function settle( $stored, $failed, $embedded ) {
		if ( $failed > 0 && 0 === $stored ) {
			return new WP_Error(
				'nili_storage_failed',
				__( 'Nili could not save what it read. This usually means the database rejected the write, check the diagnostics panel.', 'nili-ai-shopping-assistant' )
			);
		}

		if ( $failed > 0 ) {
			Logger::error(
				sprintf( 'Stored %d records but %d could not be saved.', $stored, $failed )
			);
		}

		return $embedded;
	}
}
