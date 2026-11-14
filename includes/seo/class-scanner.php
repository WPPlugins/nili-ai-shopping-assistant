<?php
/**
 * @package Nili
 */

namespace Nili\Seo;

defined( 'ABSPATH' ) || exit;

class Scanner {

	const STATE = 'nili_seo_scan';

	const LOCK = 'nili_seo_lock';

	const QUEUE = 'nili_seo_queue';

	const GAPS = 'nili_seo_gapmap';

	const HOOK_DAILY = 'nili_seo_daily';

	const HOOK_TICK = 'nili_seo_tick';

	const HOOK_QUEUE = 'nili_seo_rescan';

	const READ_BATCH = 100;

	const SCORE_BATCH = 200;

	const SWEEP_BATCH = 500;

	const QUEUE_MAX = 200;

	const LOCK_SECONDS = 120;

	const CRON_SECONDS = 20;

	const ADMIN_SECONDS = 4;

	const QUEUE_DELAY = 60;

	const PHASES = array( 'shell', 'posts', 'terms', 'sweep', 'score', 'finish' );

	/**
	 * @return void
	 */
	public static function register() {
		add_action( self::HOOK_DAILY, array( __CLASS__, 'daily' ) );
		add_action( self::HOOK_TICK, array( __CLASS__, 'cron_tick' ) );
		add_action( self::HOOK_QUEUE, array( __CLASS__, 'run_queue' ) );
		add_action( 'update_option_blog_public', array( __CLASS__, 'store_visibility_changed' ) );
		add_action( 'edited_term', array( __CLASS__, 'term_changed' ), 20, 3 );
		add_action( 'pre_delete_term', array( __CLASS__, 'term_removed' ), 20, 2 );
	}

	/**
	 * @return void
	 */
	public static function schedule() {
		if ( ! wp_next_scheduled( self::HOOK_DAILY ) ) {
			wp_schedule_event( time() + ( 5 * MINUTE_IN_SECONDS ), 'daily', self::HOOK_DAILY );
		}
	}

	/**
	 * @return void
	 */
	public static function unschedule() {
		wp_clear_scheduled_hook( self::HOOK_DAILY );
		wp_clear_scheduled_hook( self::HOOK_TICK );
		wp_clear_scheduled_hook( self::HOOK_QUEUE );
	}

	/**
	 * @return array
	 */
	public static function state() {
		$state = get_option( self::STATE, array() );

		return array_merge(
			array(
				'status'   => 'idle',
				'phase'    => '',
				'cursor'   => 0,
				'run'      => 0,
				'done'     => 0,
				'total'    => 0,
				'started'  => 0,
				'finished' => 0,
			),
			is_array( $state ) ? $state : array()
		);
	}

	/**
	 * @param bool $restart Begin again even if a pass is under way.
	 * @return array
	 */
	public static function start( $restart = false ) {
		$state = self::state();

		if ( ! $restart && 'running' === $state['status'] && $state['started'] > time() - DAY_IN_SECONDS ) {
			return $state;
		}

		$state = array_merge(
			$state,
			array(
				'status'  => 'running',
				'phase'   => self::PHASES[0],
				'cursor'  => 0,
				'run'     => max( 1, (int) $state['run'] + 1 ),
				'done'    => 0,
				'total'   => self::total(),
				'started' => time(),
			)
		);

		update_option( self::STATE, $state, false );

		return $state;
	}

	/**
	 * @return int
	 */
	private static function total() {
		$total = 0;

		foreach ( Page_Reader::post_types() as $type ) {
			$counts = wp_count_posts( $type );
			$total += isset( $counts->publish ) ? (int) $counts->publish : 0;
		}

		foreach ( Page_Reader::taxonomies() as $taxonomy ) {
			$count  = wp_count_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => true,
				)
			);
			$total += is_wp_error( $count ) ? 0 : (int) $count;
		}

		return $total;
	}

	/**
	 * @param int $seconds Time allowed.
	 * @return array
	 */
	public static function tick( $seconds ) {
		$state = self::state();

		if ( 'running' !== $state['status'] ) {
			return $state;
		}

		if ( ! self::lock() ) {
			$state['busy'] = true;

			return $state;
		}

		$until = microtime( true ) + self::budget( $seconds );
		$ceil  = self::memory_ceiling();

		try {
			do {
				$state = self::step( $state );

				self::flush_caches();
				update_option( self::STATE, $state, false );
			} while ( 'running' === $state['status'] && microtime( true ) < $until && memory_get_usage() < $ceil );
		} finally {
			self::unlock();
		}

		return $state;
	}

	/**
	 * @param int $seconds Time wanted.
	 * @return float
	 */
	private static function budget( $seconds ) {
		$limit = (int) ini_get( 'max_execution_time' );

		return $limit > 0 ? min( (float) $seconds, $limit * 0.4 ) : (float) $seconds;
	}

	/**
	 * @return int
	 */
	private static function memory_ceiling() {
		$limit = function_exists( 'wp_convert_hr_to_bytes' ) ? wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) ) : -1;

		return $limit > 0 ? (int) ( $limit * 0.7 ) : PHP_INT_MAX;
	}

	/**
	 * @return void
	 */
	private static function flush_caches() {
		global $wpdb;

		$wpdb->queries = array();

		if ( function_exists( 'wp_cache_flush_runtime' ) && function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
	}

	/**
	 * @return bool
	 */
	private static function lock() {
		$until = (int) get_option( self::LOCK, 0 );

		if ( $until > time() ) {
			return false;
		}

		delete_option( self::LOCK );

		return add_option( self::LOCK, time() + self::LOCK_SECONDS, '', false );
	}

	/**
	 * @return void
	 */
	private static function unlock() {
		delete_option( self::LOCK );
	}

	/**
	 * @param array $state Pass state.
	 * @return array
	 */
	private static function step( array $state ) {
		switch ( $state['phase'] ) {
			case 'shell':
				Store::set_links( array( 0 => Page_Reader::site_wide_links() ) );

				return self::advance( $state );

			case 'posts':
				return self::read_posts( $state );

			case 'terms':
				return self::read_terms( $state );

			case 'sweep':
				return self::sweep( $state );

			case 'score':
				return self::score( $state );
		}

		return self::finish( $state );
	}

	/**
	 * @param array $state Pass state.
	 * @return array
	 */
	private static function advance( array $state ) {
		$next = array_search( $state['phase'], self::PHASES, true ) + 1;

		$state['phase']  = self::PHASES[ $next ];
		$state['cursor'] = 0;

		return $state;
	}

	/**
	 * @param array $state Pass state.
	 * @return array
	 */
	private static function read_posts( array $state ) {
		global $wpdb;

		$types = "'" . implode( "','", Page_Reader::post_types() ) . "'";
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ({$types}) AND post_status = 'publish' AND ID > %d ORDER BY ID ASC LIMIT %d", (int) $state['cursor'], self::READ_BATCH ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( ! $ids ) {
			return self::advance( $state );
		}

		$ids = array_map( 'intval', $ids );

		self::apply( 'post', $ids, (int) $state['run'] );

		$state['cursor'] = (int) end( $ids );
		$state['done']  += count( $ids );

		return $state;
	}

	/**
	 * @param array $state Pass state.
	 * @return array
	 */
	private static function read_terms( array $state ) {
		global $wpdb;

		$taxonomies = "'" . implode( "','", Page_Reader::taxonomies() ) . "'";
		$ids        = $wpdb->get_col( $wpdb->prepare( "SELECT term_id FROM {$wpdb->term_taxonomy} WHERE taxonomy IN ({$taxonomies}) AND count > 0 AND term_id > %d ORDER BY term_id ASC LIMIT %d", (int) $state['cursor'], self::READ_BATCH ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( ! $ids ) {
			return self::advance( $state );
		}

		$ids = array_map( 'intval', $ids );

		self::apply( 'term', $ids, (int) $state['run'] );

		$state['cursor'] = (int) end( $ids );
		$state['done']  += count( $ids );

		return $state;
	}

	/**
	 * @param string $kind post or term.
	 * @param array  $ids  Ids.
	 * @param int    $scan Pass number.
	 * @return array Rows written and rows left alone.
	 */
	private static function apply( $kind, array $ids, $scan ) {
		$terms  = 'term' === $kind;
		$stored = Store::known( $ids, $terms );
		$hashes = array();

		foreach ( $stored as $id => $row ) {
			$hashes[ $id ] = $row['content_hash'];
		}

		$read    = $terms ? Page_Reader::terms( $ids, $hashes ) : Page_Reader::posts( $ids, $hashes );
		$same    = array();
		$links   = array();
		$written = array();
		$old     = array();
		$now     = current_time( 'mysql', true );

		foreach ( $read as $page ) {
			$existing = isset( $stored[ $page['post_id'] ] ) ? $stored[ $page['post_id'] ] : null;

			if ( ! empty( $page['same'] ) && $existing ) {
				$same[] = (int) $existing['id'];
				continue;
			}

			$row = array(
				'post_id'      => $page['post_id'],
				'page_type'    => $page['type'],
				'title'        => mb_substr( $page['name'], 0, 255 ),
				'hidden'       => $page['hidden'],
				'title_hash'   => $page['title_hash'],
				'desc_hash'    => $page['desc_hash'],
				'text_hash'    => $page['text_hash'],
				'path_hash'    => $page['path_hash'],
				'content_hash' => $page['hash'],
				'scan_id'      => $scan,
				'data'         => wp_json_encode( array( 'f' => $page['facts'], 'r' => array() ), JSON_UNESCAPED_UNICODE ),
				'checked_at'   => $now,
			);

			$id = Store::save( $row, $existing ? (int) $existing['id'] : 0 );

			$links[ $id ] = $page['links'];
			$written[]    = $id;

			if ( $existing ) {
				$old[] = $existing;
			}
		}

		Store::touch( $same, $scan );
		Store::set_links( $links );

		return array(
			'written' => $written,
			'links'   => $links,
			'old'     => $old,
			'stored'  => $stored,
		);
	}

	/**
	 * @param array $state Pass state.
	 * @return array
	 */
	private static function sweep( array $state ) {
		$ids = Store::stale_ids( (int) $state['run'], self::SWEEP_BATCH );

		if ( ! $ids ) {
			update_option( self::GAPS, Questions::page_map(), false );

			return self::advance( $state );
		}

		Store::remove( $ids );

		return $state;
	}

	/**
	 * @param array $state Pass state.
	 * @return array
	 */
	private static function score( array $state ) {
		$rows = Store::rows_after( (int) $state['cursor'], self::SCORE_BATCH );

		if ( ! $rows ) {
			return self::advance( $state );
		}

		self::score_rows( $rows );

		$last            = end( $rows );
		$state['cursor'] = (int) $last['id'];

		return $state;
	}

	/**
	 * @param array $rows Stored rows.
	 * @return void
	 */
	private static function score_rows( array $rows ) {
		$titles  = Store::shared( 'title_hash', array_column( $rows, 'title_hash' ) );
		$descs   = Store::shared( 'desc_hash', array_column( $rows, 'desc_hash' ) );
		$texts   = Store::shared( 'text_hash', array_column( $rows, 'text_hash' ) );
		$inbound = Store::inbound( array_column( $rows, 'path_hash' ) );
		$gaps    = get_option( self::GAPS, array() );
		$gaps    = is_array( $gaps ) ? $gaps : array();
		$hidden  = Report::store_hidden();
		$now     = time();

		foreach ( $rows as $row ) {
			$data  = json_decode( (string) $row['data'], true );
			$facts = is_array( $data ) && isset( $data['f'] ) ? $data['f'] : array();
			$key   = ( 'category' === $row['page_type'] ? 'term:' : 'post:' ) . (int) $row['post_id'];
			$gap   = isset( $gaps[ $key ] ) ? $gaps[ $key ] : null;

			$context = array(
				'store_hidden' => $hidden,
				'dup_title'    => self::other_rows( $titles, $row['title_hash'], (int) $row['id'] ),
				'dup_desc'     => self::other_rows( $descs, $row['desc_hash'], (int) $row['id'] ),
				'dup_text'     => self::other_rows( $texts, $row['text_hash'], (int) $row['id'] ),
				'links_in'     => (int) ( $inbound[ $row['path_hash'] ] ?? 0 ),
				'question'     => $gap,
				'now'          => $now,
			);

			$results = Rules::evaluate( $facts, $context );
			$score   = Scorer::page( $results );

			$update = array_merge(
				$score,
				array(
					'asked'      => (int) ( $gap['asked'] ?? ( $gap['unanswered'] ?? 0 ) ),
					'unanswered' => (int) ( $gap['unanswered'] ?? 0 ),
				)
			);

			$unchanged = ( isset( $data['r'] ) && $data['r'] === $results );

			foreach ( $update as $column => $value ) {
				if ( (string) $row[ $column ] !== (string) $value ) {
					$unchanged = false;
				}
			}

			if ( $unchanged ) {
				continue;
			}

			$update['data'] = wp_json_encode( array( 'f' => $facts, 'r' => $results ), JSON_UNESCAPED_UNICODE );

			Store::save( $update, (int) $row['id'] );
		}
	}

	/**
	 * @param array  $shared Rows sharing a hash.
	 * @param string $hash   This row's hash.
	 * @param int    $self   This row.
	 * @return array
	 */
	private static function other_rows( array $shared, $hash, $self ) {
		if ( '' === (string) $hash || ! isset( $shared[ $hash ] ) ) {
			return array();
		}

		$group = $shared[ $hash ];
		$other = $group['a'][0] === $self ? $group['b'] : $group['a'];

		return array(
			'others' => $group['count'] - 1,
			'name'   => $other[1],
		);
	}

	/**
	 * @param array $state Pass state.
	 * @return array
	 */
	private static function finish( array $state ) {
		$state['status']   = 'idle';
		$state['phase']    = '';
		$state['finished'] = time();
		$state['done']     = $state['total'];

		Questions::forget();
		Report::snapshot();

		return $state;
	}

	/**
	 * @return void
	 */
	public static function daily() {
		self::start();
		self::cron_tick();
	}

	/**
	 * @return void
	 */
	public static function cron_tick() {
		$state = self::tick( self::CRON_SECONDS );

		if ( 'running' === $state['status'] && ! wp_next_scheduled( self::HOOK_TICK ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::HOOK_TICK );
		}
	}

	/**
	 * @return void
	 */
	public static function store_visibility_changed() {
		self::start( true );

		if ( ! wp_next_scheduled( self::HOOK_TICK ) ) {
			wp_schedule_single_event( time() + self::QUEUE_DELAY, self::HOOK_TICK );
		}
	}

	/**
	 * @param int      $post_id Post id.
	 * @param \WP_Post $post    Post.
	 * @param mixed    $before  Post before the change.
	 * @return void
	 */
	public static function post_changed( $post_id, $post, $before = null ) {
		if ( ! in_array( $post->post_type, Page_Reader::POST_TYPES, true ) ) {
			return;
		}

		$was = $before instanceof \WP_Post ? $before->post_status : '';

		if ( 'publish' === $post->post_status || 'publish' === $was ) {
			self::queue( 'post', (int) $post_id );
		}
	}

	/**
	 * @param int $post_id Post id.
	 * @return void
	 */
	public static function post_removed( $post_id ) {
		if ( in_array( get_post_type( $post_id ), Page_Reader::POST_TYPES, true ) ) {
			self::queue( 'post', (int) $post_id );
		}
	}

	/**
	 * @param int    $term_id  Term id.
	 * @param int    $tt_id    Term taxonomy id.
	 * @param string $taxonomy Taxonomy.
	 * @return void
	 */
	public static function term_changed( $term_id, $tt_id, $taxonomy ) {
		unset( $tt_id );

		if ( in_array( $taxonomy, Page_Reader::TAXONOMIES, true ) ) {
			self::queue( 'term', (int) $term_id );
		}
	}

	/**
	 * @param int    $term_id  Term id.
	 * @param string $taxonomy Taxonomy.
	 * @return void
	 */
	public static function term_removed( $term_id, $taxonomy ) {
		if ( in_array( $taxonomy, Page_Reader::TAXONOMIES, true ) ) {
			$row = Store::page( 'term', (int) $term_id );

			if ( $row ) {
				Store::remove( array( (int) $row['id'] ) );
			}
		}
	}

	/**
	 * @param string $kind post or term.
	 * @param int    $id   Id.
	 * @return void
	 */
	public static function queue( $kind, $id ) {
		$queue = get_option( self::QUEUE, array() );
		$queue = is_array( $queue ) ? $queue : array();
		$key   = $kind . ':' . (int) $id;

		if ( ! in_array( $key, $queue, true ) && count( $queue ) < self::QUEUE_MAX ) {
			$queue[] = $key;
			update_option( self::QUEUE, $queue, false );
		}

		if ( ! wp_next_scheduled( self::HOOK_QUEUE ) ) {
			wp_schedule_single_event( time() + self::QUEUE_DELAY, self::HOOK_QUEUE );
		}
	}

	/**
	 * @return void
	 */
	public static function questions_changed() {
		Questions::forget();

		$before = get_option( self::GAPS, array() );
		$before = is_array( $before ) ? $before : array();
		$after  = Questions::page_map();

		update_option( self::GAPS, $after, false );

		$keys = array();

		foreach ( array_keys( $before + $after ) as $key ) {
			if ( ( $before[ $key ] ?? null ) !== ( $after[ $key ] ?? null ) ) {
				$keys[] = $key;
			}
		}

		$rows = array();

		foreach ( array_slice( $keys, 0, self::QUEUE_MAX ) as $key ) {
			list( $kind, $id ) = explode( ':', $key );

			$row = Store::page( $kind, (int) $id );

			if ( $row ) {
				$rows[] = $row;
			}
		}

		if ( $rows ) {
			self::score_rows( $rows );
		}
	}

	/**
	 * @return void
	 */
	public static function run_queue() {
		$queue = get_option( self::QUEUE, array() );

		if ( ! is_array( $queue ) || ! $queue ) {
			return;
		}

		if ( ! self::lock() ) {
			wp_schedule_single_event( time() + ( 5 * self::QUEUE_DELAY ), self::HOOK_QUEUE );

			return;
		}

		try {
			delete_option( self::QUEUE );

			$grouped = array(
				'post' => array(),
				'term' => array(),
			);

			foreach ( $queue as $key ) {
				list( $kind, $id ) = explode( ':', $key );

				$grouped[ $kind ][] = (int) $id;
			}

			foreach ( $grouped as $kind => $ids ) {
				self::refresh( $kind, $ids );
			}

			Questions::forget();
		} finally {
			self::unlock();
		}
	}

	/**
	 * @param string $kind post or term.
	 * @param array  $ids  Ids.
	 * @return void
	 */
	public static function refresh( $kind, array $ids ) {
		if ( ! $ids ) {
			return;
		}

		$state  = self::state();
		$result = self::apply( $kind, $ids, (int) $state['run'] );
		$gone   = array();
		$old    = array();

		foreach ( $result['stored'] as $id => $row ) {
			$still = in_array( (int) $row['id'], $result['written'], true ) || self::still_published( $kind, (int) $id, $result );

			if ( ! $still ) {
				$gone[] = (int) $row['id'];
				$old[]  = $row;
			}
		}

		Store::remove( $gone );

		$titles = array();
		$descs  = array();
		$texts  = array();
		$paths  = array();

		foreach ( array_merge( $result['old'], $old ) as $row ) {
			$titles[] = $row['title_hash'];
			$descs[]  = $row['desc_hash'];
			$texts[]  = $row['text_hash'];
		}

		foreach ( $result['links'] as $hashes ) {
			$paths = array_merge( $paths, (array) $hashes );
		}

		foreach ( Store::rows( $result['written'] ) as $row ) {
			$titles[] = $row['title_hash'];
			$descs[]  = $row['desc_hash'];
			$texts[]  = $row['text_hash'];
		}

		$neighbours = Store::neighbours( $titles, $descs, $texts, $paths );

		self::score_rows( Store::rows( array_values( array_unique( array_merge( $result['written'], $neighbours ) ) ) ) );
	}

	/**
	 * @param string $kind   post or term.
	 * @param int    $id     Id.
	 * @param array  $result Applied batch.
	 * @return bool
	 */
	private static function still_published( $kind, $id, array $result ) {
		unset( $result );

		if ( 'term' === $kind ) {
			$term = get_term( $id );

			return $term instanceof \WP_Term && (int) $term->count > 0;
		}

		$post = get_post( $id );

		return $post && 'publish' === $post->post_status && '' === (string) $post->post_password;
	}
}
