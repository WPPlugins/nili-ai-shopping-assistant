<?php
/**
 * Install, upgrade, and teardown routines.
 *
 * @package Nili
 */

namespace Nili;

defined( 'ABSPATH' ) || exit;

/**
 * Owns the database schema and scheduled events.
 */
class Activator {

	/**
	 * Bump whenever a CREATE TABLE below changes so upgrades re-run dbDelta.
	 */
	const DB_VERSION = 13;

	const CRON_REFRESH = 'nili_refresh_knowledge';

	const CRON_RETENTION = 'nili_retention';

	/**
	 * Run on activation.
	 *
	 * @return void
	 */
	public static function activate( $network_wide = false ) {
		/*
		 * Refuse network activation rather than warn about it. Connection settings
		 * are per site and editable by any site administrator, so on a network an
		 * ordinary setting becomes a way to spend the network owner's money.
		 * Activating on one site inside a network is still allowed.
		 */
		if ( $network_wide && is_multisite() ) {
			deactivate_plugins( plugin_basename( NILI_FILE ) );

			wp_die(
				esc_html__( 'Nili cannot be network activated. Its connection settings are per site and editable by any site administrator, which is not a safe home for a shared credential. Activate it on individual sites instead.', 'nili-ai-shopping-assistant' ),
				esc_html__( 'Network activation not supported', 'nili-ai-shopping-assistant' ),
				array( 'back_link' => true )
			);
		}

		$new_install = ! get_option( Settings::OPTION );

		self::install_tables();
		self::schedule_refresh();
		\Nili\Seo\Scanner::schedule();
		\Nili\Seo\Weekly_Email::schedule();

		if ( $new_install ) {
			add_option( Settings::OPTION, Settings::defaults(), '', true );
		}

		Settings::update( array_merge( array( 'db_version' => self::DB_VERSION ), $new_install ? self::new_install_settings() : array() ) );
		set_transient( 'nili_activation_redirect', 1, 60 );
	}

	/**
	 * @return array
	 */
	public static function new_install_settings() {
		return array( 'cookie_blocking' => true );
	}

	/**
	 * Run on deactivation. Data is preserved; only scheduling is torn down.
	 *
	 * @return void
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( \Nili\Knowledge\Change_Watcher::HOOK );
		\Nili\Seo\Scanner::unschedule();
		wp_clear_scheduled_hook( \Nili\Seo\Weekly_Email::HOOK );
		wp_clear_scheduled_hook( \Nili\Alerts::HOOK );

		foreach ( array( self::CRON_REFRESH, self::CRON_RETENTION ) as $hook ) {
			$timestamp = wp_next_scheduled( $hook );
			if ( $timestamp ) {
				wp_unschedule_event( $timestamp, $hook );
			}
		}
	}

	public static function schedule_retention() {
		if ( ! wp_next_scheduled( self::CRON_RETENTION ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_RETENTION );
		}
	}

	/**
	 * Re-run the installer when the stored schema version is behind.
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		$from = (int) Settings::get( 'db_version' );

		if ( $from === self::DB_VERSION ) {
			return;
		}

		self::install_tables();
		self::migrate_settings( $from );
		self::schedule_retention();
		\Nili\Seo\Scanner::schedule();

		Settings::update( array( 'db_version' => self::DB_VERSION ) );
	}

	/**
	 * Carry stored settings forward across releases.
	 *
	 * Stored values win over defaults, which is right, an admin's choice
	 * should survive an update. The cost is that changing a default does
	 * nothing for sites that already exist, so a real change of direction has
	 * to be migrated deliberately.
	 *
	 * @param int $from Previously stored schema version.
	 * @return void
	 */
	private static function migrate_settings( $from ) {
		// v2 moved the product from bring-your-own-key to the hosted service.
		// Only sites that never actually connected anything are moved: anyone
		// running their own key keeps it.
		if ( $from < 2 ) {
			$has_own_key = '' !== trim( (string) Settings::get( 'api_key' ) ) || Settings::key_is_locked();

			if ( ! $has_own_key && 'nilicloud' !== Settings::get( 'provider' ) ) {
				Settings::update( array( 'provider' => 'nilicloud' ) );
			}
		}

		if ( $from < 6 ) {
			self::shorten_logged_addresses();
		}
	}

	/**
	 * @return void
	 */
	private static function shorten_logged_addresses() {
		global $wpdb;

		$table = $wpdb->prefix . 'nili_consent_log';

		do {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( "SELECT id, page_url FROM {$table} WHERE page_url LIKE %s LIMIT 500", '%' . $wpdb->esc_like( '?' ) . '%' ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				ARRAY_A
			);

			foreach ( (array) $rows as $row ) {
				$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$table,
					array( 'page_url' => strtok( (string) $row['page_url'], '?#' ) ),
					array( 'id' => (int) $row['id'] )
				);
			}
		} while ( is_array( $rows ) && $rows );
	}

	/**
	 * Table name helper.
	 *
	 * @param string $suffix Table suffix without prefix.
	 * @return string
	 */
	public static function table( $suffix ) {
		global $wpdb;

		return $wpdb->prefix . 'nili_' . $suffix;
	}

	/**
	 * Create or migrate the plugin tables.
	 *
	 * @return void
	 */
	private static function install_tables() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$k       = self::table( 'knowledge' );
		$f       = self::table( 'feedback' );
		$u       = self::table( 'usage' );
		$i       = self::table( 'interactions' );

		// One row per retrievable record. Vectors are stored as packed float32
		// and pre-normalised, so similarity is a plain dot product at read time.
		$sql = array();

		$sql[] = "CREATE TABLE {$k} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			source_type VARCHAR(20) NOT NULL DEFAULT 'product',
			source_id VARCHAR(191) NOT NULL DEFAULT '',
			chunk_index SMALLINT UNSIGNED NOT NULL DEFAULT 0,
			content_hash CHAR(40) NOT NULL DEFAULT '',
			title TEXT NULL,
			url TEXT NULL,
			image_url TEXT NULL,
			body LONGTEXT NULL,
			embedding LONGBLOB NULL,
			embedding_model VARCHAR(100) NOT NULL DEFAULT '',
			dimensions SMALLINT UNSIGNED NOT NULL DEFAULT 0,
			updated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY source (source_type(20), source_id(64)),
			KEY hash (content_hash),
			KEY freshness (updated_at)
		) {$charset};";

		$sql[] = "CREATE TABLE {$f} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			session_id CHAR(32) NOT NULL DEFAULT '',
			rating TINYINT NOT NULL DEFAULT 0,
			question TEXT NULL,
			answer LONGTEXT NULL,
			page_url TEXT NULL,
			ip_hash CHAR(64) NOT NULL DEFAULT '',
			user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY created (created_at),
			KEY rating (rating)
		) {$charset};";

		$sql[] = "CREATE TABLE {$u} (
			day DATE NOT NULL,
			messages INT UNSIGNED NOT NULL DEFAULT 0,
			tokens_in BIGINT UNSIGNED NOT NULL DEFAULT 0,
			tokens_out BIGINT UNSIGNED NOT NULL DEFAULT 0,
			errors INT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (day)
		) {$charset};";

		/*
		 * Every turn, not only the rated ones. The feedback table records a turn when
		 * a visitor clicks thumbs up or down, which is a small and annoyed sample.
		 * This lives on the merchant's own server: the questions are between them
		 * and their customer, and the hosted service stores counts only.
		 */
		$sql[] = "CREATE TABLE {$i} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			session_id CHAR(32) NOT NULL DEFAULT '',
			question TEXT NULL,
			answer LONGTEXT NULL,
			grounded TINYINT(1) NOT NULL DEFAULT 1,
			handled TINYINT(1) NOT NULL DEFAULT 0,
			page_url TEXT NULL,
			user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			order_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			revenue DECIMAL(18,4) NOT NULL DEFAULT 0,
			paid TINYINT(1) NOT NULL DEFAULT 0,
			visitor_hash CHAR(32) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY created (created_at),
			KEY session (session_id),
			KEY grounded (grounded),
			KEY attributed (order_id),
			KEY unhandled (handled, created_at)
		) {$charset};";

		/*
		 * Proof that consent was given. A notice that keeps no record cannot answer
		 * the question a regulator asks, which is not "do you have a banner" but
		 * "show me that this visitor agreed".
		 * 
		 */
		$c = $wpdb->prefix . 'nili_consent_log';

		$sql[] = "CREATE TABLE {$c} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			visitor_hash CHAR(64) NOT NULL DEFAULT '',
			answer TEXT NULL,
			policy_version INT UNSIGNED NOT NULL DEFAULT 0,
			page_url TEXT NULL,
			consent_id CHAR(32) NOT NULL DEFAULT '',
			method VARCHAR(20) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY created (created_at),
			KEY visitor (visitor_hash),
			KEY consent (consent_id)
		) {$charset};";

		$p = self::table( 'seo_pages' );
		$l = self::table( 'seo_links' );

		$sql[] = "CREATE TABLE {$p} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			post_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			page_type VARCHAR(20) NOT NULL DEFAULT 'page',
			title VARCHAR(255) NOT NULL DEFAULT '',
			score TINYINT UNSIGNED NOT NULL DEFAULT 0,
			passed SMALLINT UNSIGNED NOT NULL DEFAULT 0,
			total SMALLINT UNSIGNED NOT NULL DEFAULT 0,
			unchecked SMALLINT UNSIGNED NOT NULL DEFAULT 0,
			must SMALLINT UNSIGNED NOT NULL DEFAULT 0,
			worth SMALLINT UNSIGNED NOT NULL DEFAULT 0,
			fails VARCHAR(191) NOT NULL DEFAULT '',
			asked INT UNSIGNED NOT NULL DEFAULT 0,
			unanswered INT UNSIGNED NOT NULL DEFAULT 0,
			hidden TINYINT(1) NOT NULL DEFAULT 0,
			title_hash CHAR(32) NOT NULL DEFAULT '',
			desc_hash CHAR(32) NOT NULL DEFAULT '',
			text_hash CHAR(32) NOT NULL DEFAULT '',
			path_hash CHAR(32) NOT NULL DEFAULT '',
			content_hash CHAR(40) NOT NULL DEFAULT '',
			scan_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			data LONGTEXT NULL,
			checked_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY page (post_id, page_type),
			KEY listing (page_type, score),
			KEY worst (score),
			KEY title_hash (title_hash),
			KEY desc_hash (desc_hash),
			KEY text_hash (text_hash),
			KEY path_hash (path_hash),
			KEY scan (scan_id)
		) {$charset};";

		$sql[] = "CREATE TABLE {$l} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			from_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			to_hash CHAR(32) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY source (from_id),
			KEY target (to_hash)
		) {$charset};";

		$a = self::table( 'activity' );

		$sql[] = "CREATE TABLE {$a} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			kind VARCHAR(24) NOT NULL DEFAULT '',
			label VARCHAR(190) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY created (created_at),
			KEY kind (kind)
		) {$charset};";

		$sa = self::table( 'stock_alerts' );

		$sql[] = "CREATE TABLE {$sa} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			product_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			email VARCHAR(190) NOT NULL DEFAULT '',
			visitor_hash CHAR(32) NOT NULL DEFAULT '',
			created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			status VARCHAR(12) NOT NULL DEFAULT 'pending',
			sent_at DATETIME NULL DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY product_status (product_id, status),
			KEY email (email),
			KEY visitor (visitor_hash, created_at),
			KEY created (created_at)
		) {$charset};";

		$rc = self::table( 'reach' );

		$sql[] = "CREATE TABLE {$rc} (
			day DATE NOT NULL DEFAULT '1970-01-01',
			kind VARCHAR(12) NOT NULL DEFAULT '',
			hits INT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (day,kind)
		) {$charset};";

		$oa = self::table( 'owner_answers' );

		$sql[] = "CREATE TABLE {$oa} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			question TEXT NULL,
			answer LONGTEXT NULL,
			created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			updated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			product_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY updated (updated_at),
			KEY product (product_id)
		) {$charset};";

		foreach ( $sql as $statement ) {
			dbDelta( $statement );
		}

		self::install_fulltext_index( $k );
	}

	/**
	 * Add the full-text index used for keyword retrieval.
	 *
	 * dbDelta handles FULLTEXT inconsistently across MySQL and MariaDB, so the
	 * index is added by hand and treated as optional: the store falls back to
	 * LIKE matching when the engine refuses it.
	 *
	 * @param string $table Knowledge table name.
	 * @return void
	 */
	private static function install_fulltext_index( $table ) {
		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );

		$existing = $wpdb->get_results( "SHOW INDEX FROM {$table} WHERE Key_name = 'search'", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( empty( $existing ) ) {
			$wpdb->query( "ALTER TABLE {$table} ADD FULLTEXT KEY search (title, body)" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		$wpdb->suppress_errors( $suppress );
		wp_cache_delete( 'nili_fulltext', 'nili' );
	}

	/**
	 * Ensure the knowledge refresh cron exists.
	 *
	 * @return void
	 */
	public static function schedule_refresh() {
		$schedule = Settings::get( 'refresh_schedule' );

		if ( 'off' === $schedule ) {
			self::deactivate();
			self::schedule_retention();
			\Nili\Seo\Scanner::schedule();
			\Nili\Seo\Weekly_Email::schedule();

			return;
		}

		self::schedule_retention();

		if ( ! wp_next_scheduled( self::CRON_REFRESH ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, $schedule, self::CRON_REFRESH );
		}
	}
}
