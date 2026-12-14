<?php

namespace Nili;

use Nili\Security\Rate_Limiter;
use WP_Error;

defined( 'ABSPATH' ) || exit;

class Stock_Alerts {

	const SOURCE = 'stock_alerts';

	const PER_VISITOR = 10;

	const RESULTS_OPTION = 'nili_stock_alert_results';

	const RESULTS_KEEP = 5;

	const PER_EMAIL = 5;

	const KEEP_DAYS = 90;

	const KEEP_SENT_DAYS = 30;

	const BATCH = 100;

	const STATUSES = array( 'pending', 'ready', 'sent', 'dismissed' );

	public static function register() {
		add_action( 'woocommerce_product_set_stock_status', array( __CLASS__, 'stock_changed' ), 10, 3 );
		add_action( 'woocommerce_variation_set_stock_status', array( __CLASS__, 'stock_changed' ), 10, 3 );
		add_filter( 'nili_inbox_sources', array( __CLASS__, 'inbox_source' ) );
		add_action( Activator::CRON_RETENTION, array( __CLASS__, 'purge_expired' ) );
	}

	public static function table() {
		return Activator::table( 'stock_alerts' );
	}

	public static function normalise_email( $email ) {
		$email = strtolower( trim( (string) $email ) );

		return is_email( $email ) ? $email : '';
	}

	public static function request( $product_id, $email, $visitor = null ) {
		global $wpdb;

		$product_id = (int) $product_id;
		$email      = self::normalise_email( $email );
		$visitor    = null === $visitor ? Rate_Limiter::client_hash() : (string) $visitor;
		$table      = self::table();

		if ( ! $product_id || '' === $email ) {
			return 'invalid';
		}

		$waiting = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE product_id = %d AND email = %s AND status IN ('pending', 'ready')", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$product_id,
				$email
			)
		);

		if ( $waiting > 0 ) {
			return 'already';
		}

		$since = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );

		$by_visitor = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE visitor_hash = %s AND created_at >= %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$visitor,
				$since
			)
		);

		if ( $by_visitor >= self::PER_VISITOR ) {
			return 'limit';
		}

		$by_email = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE email = %s AND created_at >= %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$email,
				$since
			)
		);

		if ( $by_email >= self::PER_EMAIL ) {
			return 'limit';
		}

		$ok = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$table,
			array(
				'product_id'   => $product_id,
				'email'        => $email,
				'visitor_hash' => $visitor,
				'created_at'   => gmdate( 'Y-m-d H:i:s' ),
				'status'       => 'pending',
			),
			array( '%d', '%s', '%s', '%s', '%s' )
		);

		return $ok ? 'taken' : 'failed';
	}

	public static function stock_changed( $product_id, $status = '', $product = null ) {
		global $wpdb;

		if ( 'instock' !== $status ) {
			return 0;
		}

		$ids = array( (int) $product_id );

		if ( is_object( $product ) && method_exists( $product, 'get_parent_id' ) ) {
			$ids[] = (int) $product->get_parent_id();
		}

		$ids   = array_values( array_unique( array_filter( $ids ) ) );
		$table = self::table();

		if ( ! $ids ) {
			return 0;
		}

		return (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'ready' WHERE status = 'pending' AND product_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
				$ids
			)
		);
	}

	public static function inbox_source( $sources ) {
		$sources                 = is_array( $sources ) ? $sources : array();
		$sources[ self::SOURCE ] = array(
			'label'   => __( 'Back in stock emails to send', 'nili-ai-shopping-assistant' ),
			'items'   => array( __CLASS__, 'items' ),
			'approve' => array( __CLASS__, 'approve' ),
			'dismiss' => array( __CLASS__, 'dismiss' ),
			'report'  => array( __CLASS__, 'report' ),
		);

		return $sources;
	}

	public static function catch_up() {
		global $wpdb;

		if ( ! function_exists( 'wc_get_product' ) ) {
			return 0;
		}

		$table = self::table();
		$ids   = (array) $wpdb->get_col( "SELECT DISTINCT product_id FROM {$table} WHERE status = 'pending' LIMIT 50" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$moved = 0;

		foreach ( $ids as $id ) {
			$product = wc_get_product( (int) $id );

			if ( $product && $product->is_in_stock() ) {
				$moved += self::stock_changed( (int) $id, 'instock', $product );
			}
		}

		return $moved;
	}

	public static function items( ...$args ) {
		return \Nili\Memo::remember( __METHOD__, $args, static function () use ( $args ) {
			return self::items_fresh( ...$args );
		} );
	}

	private static function items_fresh() {
		global $wpdb;

		self::catch_up();

		$table = self::table();
		$rows  = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			"SELECT product_id, COUNT(*) AS waiting, MIN(created_at) AS first_at FROM {$table} WHERE status = 'ready' GROUP BY product_id ORDER BY first_at ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);

		$items = array();

		foreach ( $rows as $row ) {
			$product_id = (int) $row['product_id'];
			$waiting    = (int) $row['waiting'];
			$product    = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;

			$items[] = array(
				'id'         => (string) $product_id,
				'title'      => $product ? wp_strip_all_tags( (string) $product->get_name() ) : __( 'A product that is no longer in your shop', 'nili-ai-shopping-assistant' ),
				'detail'     => sprintf(
					/* translators: %s: number of shoppers. */
					_n( '%s shopper asked to hear when it is back. Approve to email them once.', '%s shoppers asked to hear when it is back. Approve to email each of them once.', $waiting, 'nili-ai-shopping-assistant' ),
					number_format_i18n( $waiting )
				),
				'created_at' => (int) strtotime( (string) $row['first_at'] . ' UTC' ),
			);
		}

		return $items;
	}

	public static function approve( $id ) {
		global $wpdb;

		$product_id = (int) $id;
		$table      = self::table();
		$product    = $product_id && function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;

		if ( ! $product || ! $product->exists() ) {
			return new WP_Error( 'nili_stock_gone', __( 'This product is no longer in your shop, so nothing was sent.', 'nili-ai-shopping-assistant' ) );
		}

		if ( ! $product->is_in_stock() ) {
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( "UPDATE {$table} SET status = 'pending' WHERE product_id = %d AND status = 'ready'", $product_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			);

			return new WP_Error( 'nili_stock_out_again', __( 'This product is out of stock again, so nothing was sent. Nili will ask you again when it is back.', 'nili-ai-shopping-assistant' ) );
		}

		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare( "SELECT id, email FROM {$table} WHERE product_id = %d AND status = 'ready' ORDER BY id ASC", $product_id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);

		if ( ! $rows ) {
			return new WP_Error( 'nili_stock_nothing', __( 'There is no one waiting for this product any more.', 'nili-ai-shopping-assistant' ) );
		}

		$message = self::message( $product );
		$sent    = 0;
		$failed  = 0;

		foreach ( $rows as $row ) {
			$claimed = (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"UPDATE {$table} SET status = 'sent', sent_at = %s WHERE id = %d AND status = 'ready'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					gmdate( 'Y-m-d H:i:s' ),
					(int) $row['id']
				)
			);

			if ( 1 !== $claimed ) {
				continue;
			}

			if ( wp_mail( (string) $row['email'], $message['subject'], $message['body'], $message['headers'] ) ) {
				++$sent;
				continue;
			}

			++$failed;

			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( "UPDATE {$table} SET status = 'ready', sent_at = NULL WHERE id = %d", (int) $row['id'] ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			);
		}

		self::remember( wp_strip_all_tags( (string) $product->get_name() ), $sent, $failed );

		if ( ! $sent ) {
			return new WP_Error( 'nili_stock_not_sent', __( 'Your site could not send the emails just now. Nothing was lost, so you can try again later.', 'nili-ai-shopping-assistant' ) );
		}

		return true;
	}

	private static $report = '';

	public static function remember( $name, $sent, $failed, $now = null ) {
		$results   = self::results();
		$results[] = array(
			'product' => (string) $name,
			'sent'    => (int) $sent,
			'failed'  => (int) $failed,
			'at'      => null === $now ? time() : (int) $now,
		);

		update_option( self::RESULTS_OPTION, array_slice( $results, -self::RESULTS_KEEP ), false );

		self::$report = self::describe( (int) $sent, (int) $failed );
	}

	public static function results() {
		$results = get_option( self::RESULTS_OPTION, array() );

		return is_array( $results ) ? array_values( array_filter( $results, 'is_array' ) ) : array();
	}

	public static function describe( $sent, $failed ) {
		if ( $sent > 0 && $failed > 0 ) {
			return sprintf(
				/* translators: 1: shoppers emailed, 2: shoppers not emailed. */
				__( 'Sent to %1$s. Could not send to %2$s, kept here so you can try again later.', 'nili-ai-shopping-assistant' ),
				sprintf( /* translators: %s: a number. */ _n( '%s shopper', '%s shoppers', $sent, 'nili-ai-shopping-assistant' ), number_format_i18n( $sent ) ),
				sprintf( /* translators: %s: a number. */ _n( '%s shopper', '%s shoppers', $failed, 'nili-ai-shopping-assistant' ), number_format_i18n( $failed ) )
			);
		}

		if ( $sent > 0 ) {
			return sprintf(
				/* translators: %s: number of shoppers. */
				_n( 'Sent to %s shopper.', 'Sent to %s shoppers.', $sent, 'nili-ai-shopping-assistant' ),
				number_format_i18n( $sent )
			);
		}

		return __( 'Your site could not send the emails just now. Nothing was lost, so you can try again later.', 'nili-ai-shopping-assistant' );
	}

	public static function report() {
		return self::$report;
	}

	public static function dismiss( $id ) {
		global $wpdb;

		$table = self::table();

		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "UPDATE {$table} SET status = 'dismissed' WHERE product_id = %d AND status = 'ready'", (int) $id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		return true;
	}

	public static function message( $product ) {
		$store = self::one_line( wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) );
		$name  = self::one_line( html_entity_decode( wp_strip_all_tags( (string) $product->get_name() ), ENT_QUOTES, 'UTF-8' ) );
		$from  = self::one_line( (string) get_option( 'woocommerce_email_from_name', '' ) );
		$email = sanitize_email( (string) get_option( 'woocommerce_email_from_address', '' ) );

		if ( '' === $from ) {
			$from = $store;
		}

		if ( '' === $email || ! is_email( $email ) ) {
			$email = sanitize_email( (string) get_option( 'admin_email', '' ) );
		}

		$from = str_replace( array( '"', '<', '>', ',', ';' ), '', $from );

		$headers = array( 'Content-Type: text/plain; charset=UTF-8' );

		if ( '' !== $email && is_email( $email ) ) {
			$headers[] = sprintf( 'From: %s <%s>', '' !== $from ? $from : $email, $email );
		}

		$body = implode(
			"\n\n",
			array(
				__( 'Hello,', 'nili-ai-shopping-assistant' ),
				sprintf(
					/* translators: 1: product name, 2: store name. */
					__( '%1$s is back in stock at %2$s.', 'nili-ai-shopping-assistant' ),
					$name,
					$store
				),
				esc_url_raw( (string) get_permalink( $product->get_id() ) ),
				sprintf(
					/* translators: %s: store name. */
					__( 'You are getting this email because you asked for it on %s. It is the only one you will get about this product, and your email address is not used for anything else.', 'nili-ai-shopping-assistant' ),
					$store
				),
			)
		);

		return array(
			'subject' => sprintf(
				/* translators: 1: product name, 2: store name. */
				__( '%1$s is back in stock at %2$s', 'nili-ai-shopping-assistant' ),
				$name,
				$store
			),
			'body'    => $body,
			'headers' => $headers,
		);
	}

	public static function purge_expired() {
		global $wpdb;

		$table = self::table();

		return (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE created_at < %s OR ( status = 'sent' AND sent_at IS NOT NULL AND sent_at < %s )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				gmdate( 'Y-m-d H:i:s', time() - ( self::KEEP_DAYS * DAY_IN_SECONDS ) ),
				gmdate( 'Y-m-d H:i:s', time() - ( self::KEEP_SENT_DAYS * DAY_IN_SECONDS ) )
			)
		);
	}

	public static function export( $email, $page = 1 ) {
		global $wpdb;

		$email = strtolower( trim( (string) $email ) );
		$table = self::table();

		if ( '' === $email ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}

		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"SELECT id, product_id, created_at, status, sent_at FROM {$table} WHERE email = %s ORDER BY id ASC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$email,
				self::BATCH,
				( max( 1, (int) $page ) - 1 ) * self::BATCH
			),
			ARRAY_A
		);

		$data = array();

		foreach ( $rows as $row ) {
			$product = function_exists( 'wc_get_product' ) ? wc_get_product( (int) $row['product_id'] ) : null;
			$fields  = array(
				array(
					'name'  => __( 'Asked on', 'nili-ai-shopping-assistant' ),
					'value' => (string) $row['created_at'],
				),
				array(
					'name'  => __( 'Product', 'nili-ai-shopping-assistant' ),
					'value' => $product ? wp_strip_all_tags( (string) $product->get_name() ) : (string) (int) $row['product_id'],
				),
				array(
					'name'  => __( 'Email address', 'nili-ai-shopping-assistant' ),
					'value' => $email,
				),
				array(
					'name'  => __( 'Where it stands', 'nili-ai-shopping-assistant' ),
					'value' => self::status_label( (string) $row['status'] ),
				),
			);

			if ( ! empty( $row['sent_at'] ) && 'sent' === $row['status'] ) {
				$fields[] = array(
					'name'  => __( 'Sent on', 'nili-ai-shopping-assistant' ),
					'value' => (string) $row['sent_at'],
				);
			}

			$data[] = array(
				'group_id'    => 'nili-stock-alerts',
				'group_label' => __( 'Back in stock requests made through the store assistant', 'nili-ai-shopping-assistant' ),
				'item_id'     => 'nili-stock-alert-' . (int) $row['id'],
				'data'        => $fields,
			);
		}

		return array(
			'data' => $data,
			'done' => count( $rows ) < self::BATCH,
		);
	}

	public static function erase( $email, $page = 1 ) {
		global $wpdb;

		unset( $page );

		$email   = strtolower( trim( (string) $email ) );
		$table   = self::table();
		$removed = 0;

		if ( '' !== $email ) {
			$removed = (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( "DELETE FROM {$table} WHERE email = %s", $email ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			);
		}

		return array(
			'items_removed'  => $removed > 0,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}

	private static function status_label( $status ) {
		switch ( $status ) {
			case 'pending':
				return __( 'Waiting for the product to come back', 'nili-ai-shopping-assistant' );
			case 'ready':
				return __( 'Back in stock, email not sent yet', 'nili-ai-shopping-assistant' );
			case 'sent':
				return __( 'Email sent', 'nili-ai-shopping-assistant' );
			default:
				return __( 'Not sent', 'nili-ai-shopping-assistant' );
		}
	}

	private static function one_line( $text ) {
		return trim( preg_replace( '/[\r\n\t]+/', ' ', (string) $text ) );
	}
}
