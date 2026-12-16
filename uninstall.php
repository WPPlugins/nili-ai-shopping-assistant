<?php
/**
 * Removes every trace of the plugin when it is deleted.
 *
 * Deactivation leaves data alone; deletion is an explicit request to clean up,
 * so this drops the tables, options, transients and uploaded knowledge files.
 *
 * @package Nili
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Clean one site.
 *
 * @return void
 */
function nili_uninstall_site() {
	global $wpdb;

	// Uploaded knowledge documents. Read the ids before the meta is deleted.
	$attachments = get_posts(
		array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'meta_key'       => '_nili_knowledge', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value'     => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			'no_found_rows'  => true,
		)
	);

	foreach ( (array) $attachments as $attachment_id ) {
		wp_delete_attachment( (int) $attachment_id, true );
	}

	delete_option( 'nili_settings' );
	delete_option( 'nili_secrets' );
	delete_option( 'nili_index_state' );
	delete_option( 'nili_recent_errors' );
	delete_option( 'nili_health_report' );
	delete_option( 'nili_consent_found' );
	delete_option( 'nili_consent_dropped' );
	delete_option( 'nili_good_answers' );
	delete_option( 'nili_seo_scan' );
	delete_option( 'nili_seo_lock' );
	delete_option( 'nili_seo_queue' );
	delete_option( 'nili_seo_gapmap' );
	delete_option( 'nili_seo_history' );
	delete_option( 'nili_seo_weekly_email' );
	delete_option( 'nili_alerts' );
	delete_option( 'nili_ask_store' );
	delete_option( 'nili_suggestions' );
	delete_option( 'nili_stock_alert_results' );
	delete_option( 'nili_service_health' );
	delete_option( 'nili_status_hidden_ok' );
	delete_transient( 'nili_suggest_counts' );
	$nili_test_page = (int) get_option( 'nili_test_page', 0 );
	if ( $nili_test_page && 'page' === get_post_type( $nili_test_page ) ) {
		wp_delete_post( $nili_test_page, true );
	}
	delete_option( 'nili_test_page' );
	delete_transient( 'nili_activation_redirect' );
	delete_metadata( 'user', 0, 'nili_review_dismissed', '', true );
	delete_metadata( 'user', 0, 'nili_setup_nudge_until', '', true );
	delete_metadata( 'user', 0, 'nili_site_check_dismissed', '', true );
	delete_metadata( 'post', 0, '_nili_chat_sale', '', true );
	delete_metadata( 'post', 0, '_nili_questions', '', true );

	$nili_order_meta = $wpdb->prefix . 'wc_orders_meta';

	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $nili_order_meta ) ) ) === $nili_order_meta ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( $nili_order_meta, array( 'meta_key' => '_nili_chat_sale' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery.slow_db_query_meta_key
	}

	wp_clear_scheduled_hook( 'nili_refresh_knowledge' );
	wp_clear_scheduled_hook( 'nili_retention' );
	wp_clear_scheduled_hook( 'nili_seo_daily' );
	wp_clear_scheduled_hook( 'nili_seo_tick' );
	wp_clear_scheduled_hook( 'nili_seo_rescan' );
	wp_clear_scheduled_hook( 'nili_seo_weekly' );
	wp_clear_scheduled_hook( 'nili_alerts_check' );

	// Conversation and rate-limit transients are named per session, so they
	// have to be matched rather than listed.
	$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_nili_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_nili_' ) . '%'
		)
	);

	/*
	 * Every table the activator creates, and the consent log, which is created
	 * on demand rather than at activation.
	 *
	 * interactions and consent_log were missing here until 0.7.0, which meant
	 * deleting the plugin left behind the only two tables holding anything
	 * personal: what shoppers typed, and proof of who consented to what. The
	 * file promises to remove every trace at the top, so this list must be
	 * checked against class-activator.php whenever a table is added.
	 */
	$tables = array( 'knowledge', 'feedback', 'usage', 'interactions', 'consent_log', 'seo_pages', 'seo_links', 'activity', 'stock_alerts', 'owner_answers', 'reach' );

	foreach ( $tables as $suffix ) {
		$table = $wpdb->prefix . 'nili_' . $suffix;
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	$timestamp = wp_next_scheduled( 'nili_refresh_knowledge' );
	if ( $timestamp ) {
		wp_unschedule_event( $timestamp, 'nili_refresh_knowledge' );
	}
}

if ( is_multisite() ) {
	$nili_sites = get_sites( array( 'fields' => 'ids' ) );

	foreach ( $nili_sites as $nili_site_id ) {
		switch_to_blog( (int) $nili_site_id );
		nili_uninstall_site();
		restore_current_blog();
	}
} else {
	nili_uninstall_site();
}
