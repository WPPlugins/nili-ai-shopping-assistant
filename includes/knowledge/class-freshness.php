<?php
/**
 * Notices content the assistant has not read yet.
 *
 * @package Nili
 */

namespace Nili\Knowledge;

use Nili\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Finds products and pages published or edited since the last read.
 *
 * The assistant is only ever as current as its last scan, and nothing in
 * WordPress tells a shop owner that. They add six products on a Tuesday, a
 * customer asks about one on the Wednesday, and the assistant says it has
 * never heard of it, which reads as the product being broken rather than the
 * index being stale.
 *
 * So the plugin counts what has changed and offers to read it. It does not
 * simply index in the background: embedding costs the merchant money and this
 * is their bill, so the decision stays theirs. What it must not do is stay
 * quiet.
 */
class Freshness {

	/**
	 * Post types the assistant reads, mapped to the setting that enables them.
	 *
	 * @return array<string,string>
	 */
	private static function watched() {
		$types = array();

		if ( Settings::get( 'index_products' ) && post_type_exists( 'product' ) ) {
			$types['product'] = __( 'products', 'nili-ai-shopping-assistant' );
		}

		if ( Settings::get( 'index_pages' ) ) {
			$types['page'] = __( 'pages', 'nili-ai-shopping-assistant' );
		}

		if ( Settings::get( 'index_posts' ) ) {
			$types['post'] = __( 'posts', 'nili-ai-shopping-assistant' );
		}

		return $types;
	}

	/**
	 * When the index last read the store.
	 *
	 * @return string MySQL UTC datetime, or '' when it has never run.
	 */
	public static function last_read() {
		global $wpdb;

		$table = \Nili\Activator::table( 'knowledge' );

		return (string) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			"SELECT MAX(updated_at) FROM {$table}" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/**
	 * Count what has changed since then, by type.
	 *
	 * Modified is used rather than published: a price corrected this morning
	 * matters exactly as much as a product added this morning, and only one of
	 * those changes a publish date.
	 *
	 * @return array{total:int,by_type:array<string,int>,since:string}
	 */
	public static function pending() {
		global $wpdb;

		$types = self::watched();
		$since = self::last_read();

		$empty = array(
			'total'   => 0,
			'by_type' => array(),
			'since'   => $since,
		);

		if ( ! $types || ! $since || '0000-00-00 00:00:00' === $since ) {
			return $empty;
		}

		$names        = array_keys( $types );
		$placeholders = implode( ', ', array_fill( 0, count( $names ), '%s' ) );

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"SELECT post_type, COUNT(*) AS n FROM {$wpdb->posts}
				 WHERE post_status = 'publish'
				   AND post_type IN ({$placeholders})
				   AND post_modified_gmt > %s
				 GROUP BY post_type", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				array_merge( $names, array( $since ) )
			),
			ARRAY_A
		);

		$by_type = array();
		$total   = 0;

		foreach ( (array) $rows as $row ) {
			$type = (string) $row['post_type'];
			$n    = (int) $row['n'];

			$by_type[ isset( $types[ $type ] ) ? $types[ $type ] : $type ] = $n;
			$total                                                        += $n;
		}

		return array(
			'total'   => $total,
			'by_type' => $by_type,
			'since'   => $since,
		);
	}

	/**
	 * The things that actually changed, named.
	 *
	 * A count tells an owner how much work there is; it does not tell them
	 * whether the work matters. "6 products changed" could be a supplier price
	 * update worth re-reading today or a batch of typo corrections that can
	 * wait, and only the titles distinguish them. Naming them also catches the
	 * case where something changed that the owner did not expect to.
	 *
	 * @param int $limit Most recent first.
	 * @return array<int,array{title:string,type:string,edit:string,modified:string}>
	 */
	public static function items( $limit = 8 ) {
		global $wpdb;

		$types = self::watched();
		$since = self::last_read();

		if ( ! $types || ! $since || '0000-00-00 00:00:00' === $since ) {
			return array();
		}

		$names        = array_keys( $types );
		$placeholders = implode( ', ', array_fill( 0, count( $names ), '%s' ) );

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"SELECT ID, post_title, post_type, post_modified_gmt FROM {$wpdb->posts}
				 WHERE post_status = 'publish'
				   AND post_type IN ({$placeholders})
				   AND post_modified_gmt > %s
				 ORDER BY post_modified_gmt DESC
				 LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				array_merge( $names, array( $since, max( 1, (int) $limit ) ) )
			),
			ARRAY_A
		);

		$out = array();

		foreach ( (array) $rows as $row ) {
			$type  = (string) $row['post_type'];
			$title = trim( (string) $row['post_title'] );

			$out[] = array(
				'title'    => '' !== $title ? $title : __( '(no title)', 'nili-ai-shopping-assistant' ),
				'type'     => isset( $types[ $type ] ) ? rtrim( $types[ $type ], 's' ) : $type,
				'edit'     => (string) get_edit_post_link( (int) $row['ID'], '' ),
				'modified' => (string) $row['post_modified_gmt'],
			);
		}

		return $out;
	}

	/**
	 * Whether the shop is being re-read on a schedule.
	 *
	 * @return bool
	 */
	public static function is_automatic() {
		return 'off' !== Settings::get( 'refresh_schedule' );
	}

	/**
	 * One sentence a shop owner can act on.
	 *
	 * Named by type and counted, because "content has changed" tells nobody
	 * anything: "5 products and 1 page" is a fact they can weigh against the
	 * cost of a scan.
	 *
	 * @return string Empty when there is nothing to say.
	 */
	public static function summary() {
		$pending = self::pending();

		if ( ! $pending['total'] ) {
			return '';
		}

		$parts = array();
		foreach ( $pending['by_type'] as $label => $count ) {
			$parts[] = sprintf( '%s %s', number_format_i18n( $count ), $count === 1 ? rtrim( $label, 's' ) : $label );
		}

		$last = array_pop( $parts );
		$list = $parts ? implode( ', ', $parts ) . ' ' . __( 'and', 'nili-ai-shopping-assistant' ) . ' ' . $last : $last;

		return sprintf(
			/* translators: %s: a list such as "5 products and 1 page". */
			__( '%s have changed since the assistant last read your shop.', 'nili-ai-shopping-assistant' ),
			$list
		);
	}
}
