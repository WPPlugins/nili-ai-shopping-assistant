<?php
/**
 * @package Nili
 */

namespace Nili;

use Nili\Chat\Conversation;
use Nili\Seo\Scanner;

defined( 'ABSPATH' ) || exit;

class Privacy_Tools {

	const BATCH = 100;

	const MAX_ORDERS = 500;

	const MAX_SESSIONS = 1000;

	/**
	 * @return void
	 */
	const ORDER_WORDS = 'orders?|order\\s+(?:number|no\\.?|id)|pedidos?|commandes?|bestellung(?:en)?|bestellnummer|ordine|ordini|zam[oó]wienie|encomendas?|bestellings?|sipari[sş]|заказ[а-я]*';

	public static function mask_details( $text ) {
		$text = (string) $text;
		$text = preg_replace( '/[\p{L}\p{N}._%+\-]+@[\p{L}\p{N}.\-]+\.[\p{L}]{2,}/u', '•••@•••', $text );
		$text = preg_replace( '/((?:' . self::ORDER_WORDS . ')\s*(?:#|n[ºo°]\.?|nr\.?|number|nummer|numero|número)?\s*:?\s*)#?[A-Za-z]{0,4}[\-]?\d[\d\-]{1,}/iu', '$1•••', (string) $text );
		$text = preg_replace( '/#\s?\d{3,}/u', '#•••', (string) $text );
		$text = preg_replace( '/(?<![\p{L}\p{N}])\+?\d[\d\s().\-]{6,}\d(?![\p{L}\p{N}])/u', '•••', (string) $text );

		return (string) $text;
	}

	public static function register() {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'erasers' ), 5 );
		add_action( 'admin_init', array( __CLASS__, 'policy_text' ) );
	}

	/**
	 * @param array $exporters Registered exporters.
	 * @return array
	 */
	public static function exporters( $exporters ) {
		$exporters['nili-questions'] = array(
			'exporter_friendly_name' => __( 'Questions asked in the Nili assistant', 'nili-ai-shopping-assistant' ),
			'callback'               => array( __CLASS__, 'export_questions' ),
		);

		$exporters['nili-ratings'] = array(
			'exporter_friendly_name' => __( 'Answers rated in the Nili assistant', 'nili-ai-shopping-assistant' ),
			'callback'               => array( __CLASS__, 'export_ratings' ),
		);

		$exporters['nili-stock-alerts'] = array(
			'exporter_friendly_name' => __( 'Back in stock requests made in the Nili assistant', 'nili-ai-shopping-assistant' ),
			'callback'               => array( Stock_Alerts::class, 'export' ),
		);

		return $exporters;
	}

	/**
	 * @param array $erasers Registered erasers.
	 * @return array
	 */
	public static function erasers( $erasers ) {
		$erasers['nili-questions'] = array(
			'eraser_friendly_name' => __( 'Questions and ratings in the Nili assistant', 'nili-ai-shopping-assistant' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);

		$erasers['nili-stock-alerts'] = array(
			'eraser_friendly_name' => __( 'Back in stock requests made in the Nili assistant', 'nili-ai-shopping-assistant' ),
			'callback'             => array( Stock_Alerts::class, 'erase' ),
		);

		return $erasers;
	}

	/**
	 * @param string $email Address.
	 * @param int    $page  Page.
	 * @return array
	 */
	public static function export_questions( $email, $page = 1 ) {
		global $wpdb;

		$match = self::match( $email );

		if ( ! $match ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}

		$table = Activator::table( 'interactions' );
		$args  = array_merge( $match['args'], array( self::BATCH, self::offset( $page ) ) );
		$rows  = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"SELECT id, created_at, question, answer, page_url, order_id, revenue FROM {$table} WHERE {$match['sql']} ORDER BY id ASC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$args
			),
			ARRAY_A
		);

		$data = array();

		foreach ( $rows as $row ) {
			$fields = array(
				array(
					'name'  => __( 'Asked on', 'nili-ai-shopping-assistant' ),
					'value' => $row['created_at'],
				),
				array(
					'name'  => __( 'Question', 'nili-ai-shopping-assistant' ),
					'value' => $row['question'],
				),
				array(
					'name'  => __( 'Answer', 'nili-ai-shopping-assistant' ),
					'value' => $row['answer'],
				),
				array(
					'name'  => __( 'Page', 'nili-ai-shopping-assistant' ),
					'value' => $row['page_url'],
				),
			);

			if ( (int) $row['order_id'] ) {
				$fields[] = array(
					'name'  => __( 'Order that followed', 'nili-ai-shopping-assistant' ),
					'value' => (int) $row['order_id'],
				);

				$fields[] = array(
					'name'  => __( 'Order total', 'nili-ai-shopping-assistant' ),
					'value' => number_format_i18n( (float) $row['revenue'], 2 ),
				);
			}

			$data[] = array(
				'group_id'    => 'nili-questions',
				'group_label' => __( 'Questions asked in the store assistant', 'nili-ai-shopping-assistant' ),
				'item_id'     => 'nili-question-' . (int) $row['id'],
				'data'        => self::with_source( $fields, $match ),
			);
		}

		return array(
			'data' => $data,
			'done' => count( $rows ) < self::BATCH,
		);
	}

	/**
	 * @param string $email Address.
	 * @param int    $page  Page.
	 * @return array
	 */
	public static function export_ratings( $email, $page = 1 ) {
		global $wpdb;

		$match = self::match( $email );

		if ( ! $match || '' === $match['ratings_sql'] ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}

		$table = Activator::table( 'feedback' );
		$args  = array_merge( $match['ratings_args'], array( self::BATCH, self::offset( $page ) ) );
		$rows  = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"SELECT id, created_at, rating, question, answer, page_url FROM {$table} WHERE {$match['ratings_sql']} ORDER BY id ASC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$args
			),
			ARRAY_A
		);

		$data = array();

		foreach ( $rows as $row ) {
			$data[] = array(
				'group_id'    => 'nili-ratings',
				'group_label' => __( 'Answers rated in the store assistant', 'nili-ai-shopping-assistant' ),
				'item_id'     => 'nili-rating-' . (int) $row['id'],
				'data'        => self::with_source(
					array(
						array(
							'name'  => __( 'Rated on', 'nili-ai-shopping-assistant' ),
							'value' => $row['created_at'],
						),
						array(
							'name'  => __( 'Rating', 'nili-ai-shopping-assistant' ),
							'value' => (int) $row['rating'] > 0 ? __( 'Helpful', 'nili-ai-shopping-assistant' ) : __( 'Not helpful', 'nili-ai-shopping-assistant' ),
						),
						array(
							'name'  => __( 'Question', 'nili-ai-shopping-assistant' ),
							'value' => (string) $row['question'],
						),
						array(
							'name'  => __( 'Answer', 'nili-ai-shopping-assistant' ),
							'value' => (string) $row['answer'],
						),
						array(
							'name'  => __( 'Page', 'nili-ai-shopping-assistant' ),
							'value' => (string) $row['page_url'],
						),
					),
					$match
				),
			);
		}

		return array(
			'data' => $data,
			'done' => count( $rows ) < self::BATCH,
		);
	}

	/**
	 * @param string $email Address.
	 * @param int    $page  Page.
	 * @return array
	 */
	public static function erase( $email, $page = 1 ) {
		global $wpdb;

		unset( $page );

		$match = self::match( $email );
		$out   = array(
			'items_removed'  => false,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);

		if ( ! $match ) {
			return $out;
		}

		$removed = 0;
		$table   = Activator::table( 'interactions' );
		$held    = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"SELECT DISTINCT session_id, user_id, visitor_hash FROM {$table} WHERE {$match['sql']} LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				array_merge( $match['args'], array( self::MAX_SESSIONS ) )
			),
			ARRAY_A
		);

		foreach ( $held as $row ) {
			Conversation::forget( $row['session_id'], (int) $row['user_id'], $row['visitor_hash'] );
		}

		if ( '' !== $match['ratings_sql'] ) {
			$feedback = Activator::table( 'feedback' );

			$removed += (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
				$wpdb->prepare(
					"DELETE FROM {$feedback} WHERE {$match['ratings_sql']}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$match['ratings_args']
				)
			);
		}

		$removed += (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE {$match['sql']}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$match['args']
			)
		);

		if ( $removed ) {
			Scanner::questions_changed();

			if ( class_exists( Suggestions::class ) ) {
				Suggestions::forget();
			}
		}

		$out['items_removed'] = $removed > 0;
		$out['done']          = count( $held ) < self::MAX_SESSIONS;

		return $out;
	}

	/**
	 * @param string $email Address.
	 * @return array|null Conditions and arguments for questions and for ratings.
	 */
	private static function match( $email ) {
		global $wpdb;

		$user = get_user_by( 'email', $email );

		if ( $user ) {
			return array(
				'sql'          => 'user_id = %d',
				'args'         => array( (int) $user->ID ),
				'ratings_sql'  => 'user_id = %d',
				'ratings_args' => array( (int) $user->ID ),
				'unconfirmed'  => false,
			);
		}

		$orders = self::orders( $email );

		if ( ! $orders ) {
			return null;
		}

		$table    = Activator::table( 'interactions' );
		$sql      = 'user_id = 0 AND order_id IN (' . implode( ',', array_fill( 0, count( $orders ), '%d' ) ) . ')';
		$sessions = array_values(
			array_filter(
				(array) $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
					$wpdb->prepare(
						"SELECT DISTINCT session_id FROM {$table} WHERE {$sql} AND session_id <> '' LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						array_merge( $orders, array( self::MAX_SESSIONS ) )
					)
				)
			)
		);

		return array(
			'sql'          => $sql,
			'args'         => $orders,
			'ratings_sql'  => $sessions ? 'user_id = 0 AND session_id IN (' . implode( ',', array_fill( 0, count( $sessions ), '%s' ) ) . ')' : '',
			'ratings_args' => $sessions,
			'unconfirmed'  => true,
		);
	}

	/**
	 * @param array $fields Exported fields.
	 * @param array $match  How the row was found.
	 * @return array
	 */
	private static function with_source( array $fields, array $match ) {
		if ( $match['unconfirmed'] ) {
			$fields[] = array(
				'name'  => __( 'How this was found', 'nili-ai-shopping-assistant' ),
				'value' => __( 'Through a guest order placed with this email address. Email addresses are not confirmed at checkout, so this may have been written by someone else.', 'nili-ai-shopping-assistant' ),
			);
		}

		return $fields;
	}

	/**
	 * @param string $email Address.
	 * @return array Order ids billed to the address.
	 */
	private static function orders( $email ) {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}

		return array_map(
			'intval',
			(array) wc_get_orders(
				array(
					'billing_email' => $email,
					'limit'         => self::MAX_ORDERS,
					'return'        => 'ids',
				)
			)
		);
	}

	/**
	 * @param int $page Page.
	 * @return int
	 */
	private static function offset( $page ) {
		return ( max( 1, (int) $page ) - 1 ) * self::BATCH;
	}

	/**
	 * @return void
	 */
	public static function policy_text() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		wp_add_privacy_policy_content( 'Nili', wp_kses_post( self::suggested_text() ) );
	}

	/**
	 * @return string
	 */
	public static function suggested_text() {
		$days = (int) Settings::get( 'feedback_retention_days' );

		$paragraphs = array(
			__( 'This store uses Nili, an assistant that answers questions about our products and policies.', 'nili-ai-shopping-assistant' ),
			__( 'When you use the assistant, your question, the last few turns of the conversation and the store records that match it are sent to the Nili service, run by Sama Nova LLC in the United States, so that an answer can be written. An enterprise AI provider writes the answer under contract, and your words are not used to train any model. If you attach a photo, it is sent for that one request.', 'nili-ai-shopping-assistant' ),
			$days > 0
				? sprintf(
					/* translators: %s: number of days. */
					_n( 'We keep what you asked, the answer you were given, the page you were on and any rating you gave on this site for %s day, so we can improve our pages. If you are signed in, this is linked to your account.', 'We keep what you asked, the answer you were given, the page you were on and any rating you gave on this site for %s days, so we can improve our pages. If you are signed in, this is linked to your account.', $days, 'nili-ai-shopping-assistant' ),
					number_format_i18n( $days )
				)
				: __( 'We do not keep what you ask the assistant on this site.', 'nili-ai-shopping-assistant' ),
			__( 'While you chat, this site holds the last few turns of your conversation in temporary memory so the assistant can follow the thread. They are deleted on their own within 30 minutes of your last message.', 'nili-ai-shopping-assistant' ),
			__( 'This site counts how many pages the assistant appeared on and how many times it was opened, as daily totals with nothing that identifies you. The totals stay on this site for 90 days.', 'nili-ai-shopping-assistant' ),
		);

		if ( $days > 0 ) {
			$paragraphs[] = __( 'We keep a one-way code made from your internet address with each question, so that one person is counted once.', 'nili-ai-shopping-assistant' );
		}

		if ( $days > 0 && class_exists( 'WooCommerce' ) ) {
			$paragraphs[] = __( 'If you place an order in the same browser tab within a day of using the assistant, we link that conversation to your order and keep the order number and total with it, so we can see which conversations came before a sale. If you refused analytics in our cookie notice, we do not make this link. This stays on this site and is not sent to the Nili service.', 'nili-ai-shopping-assistant' );
		}

		if ( Settings::get( 'ability_orders_customers' ) || Settings::get( 'ability_orders_guests' ) || Settings::get( 'ability_returns' ) ) {
			$paragraphs[] = __( 'If you ask the assistant about an order, it checks the order on this site and shows its number, status, date, items, total and tracking in the chat. To write the reply, these details and your message are sent to the Nili service. Your address, phone number and payment details are never shown or sent. Guests are asked for the order number and the email on the order. If you ask to return or exchange something, the details you give are emailed to the shop, which decides what happens. The chat, including these details, stays in that browser tab until you close it, press Start over or log out.', 'nili-ai-shopping-assistant' );
		}

		if ( Settings::get( 'ability_search_rescue' ) && ! Settings::get( 'consent_required' ) ) {
			$paragraphs[] = __( 'If a search in our shop finds nothing, or you type a whole sentence, what you typed is sent to the Nili service, with email addresses and numbers hidden first, to find matching products. It is not kept with your name, and only the matching product list is stored on this site, for 12 hours.', 'nili-ai-shopping-assistant' );
		}

				if ( Settings::get( 'ability_back_in_stock' ) ) {
			$paragraphs[] = __( 'If you ask the assistant to tell you when a product is back in stock, we keep your email address and that product on this site, send you one email when it returns and the shop has approved it, and delete the request 30 days after sending or 90 days after you asked, whichever comes first.', 'nili-ai-shopping-assistant' );
		}

		$paragraphs = array_merge(
			$paragraphs,
			array(
				__( 'Your internet address is turned into a one-way code before it leaves this site. If we show a cookie notice, we keep your answer with a code like this and no name or email address, so we cannot find that record from your email address.', 'nili-ai-shopping-assistant' ),
				__( 'You can ask us for a copy of these records, or ask us to delete them, using the email address on your account or order.', 'nili-ai-shopping-assistant' ),
			)
		);

		if ( class_exists( 'WooCommerce' ) ) {
			$paragraphs[] = __( 'If you have an account, we use the records linked to that account. If you ordered as a guest, we find them through orders placed with your email address. Email addresses are not confirmed at checkout, so your copy marks those records as unconfirmed.', 'nili-ai-shopping-assistant' );
		}

		$text = '<p class="privacy-policy-tutorial">' . esc_html__( 'Suggested text. Check that it matches how your store uses Nili, and change anything that does not.', 'nili-ai-shopping-assistant' ) . '</p>';

		foreach ( $paragraphs as $paragraph ) {
			$text .= '<p>' . esc_html( $paragraph ) . '</p>';
		}

		return $text;
	}
}
