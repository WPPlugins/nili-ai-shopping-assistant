<?php
/**
 * @package Nili
 */

namespace Nili;

defined( 'ABSPATH' ) || exit;

class Status_Check {

	const ORDER = array(
		'disconnected',
		'key_refused',
		'paused',
		'used_up',
		'out_of_credit',
		'failing',
		'not_launched',
		'hidden_pages',
		'hidden_shop',
		'hidden_owner',
		'reading_stopped',
		'products_unread',
		'pages_unread',
		'quiet',
	);

	const STATES = array(
		'disconnected'    => 'disconnected',
		'key_refused'     => 'disconnected',
		'paused'          => 'limit',
		'used_up'         => 'limit',
		'out_of_credit'   => 'limit',
		'failing'         => 'failing',
		'not_launched'    => 'hidden',
		'hidden_pages'    => 'hidden',
		'hidden_shop'     => 'hidden',
		'hidden_owner'    => 'hidden',
		'reading_stopped' => 'unread',
		'products_unread' => 'unread',
		'pages_unread'    => 'unread',
		'quiet'           => 'quiet',
	);

	const HIDDEN_OK = 'nili_status_hidden_ok';

	const HIDDEN_OK_DAYS = 30;

	const AUTH_FAILS = 3;

	const FAILING_ERRORS = 5;

	const BUSY_DAY = 10;

	const ENOUGH_PAGES = 5;

	const SPECIFIC = array( 'nili_auth', 'nili_allowance', 'nili_paused', 'nili_quota' );

	public static function gather( $now = 0 ) {
		$now      = $now ? (int) $now : time();
		$provider = (string) Settings::get( 'provider' );
		$cloud    = 'nilicloud' === $provider;
		$usage    = (array) self::call( array( __CLASS__, 'usage_today' ), array( $now ), array() );
		$index    = (array) self::call( array( 'Nili\\Knowledge\\Indexer', 'state' ), array(), array() );
		$scope    = (string) Settings::get( 'page_scope' );
		$pages    = array_values( array_filter( array_map( 'absint', (array) Settings::get( 'scoped_pages' ) ) ) );
		$shop     = class_exists( 'WooCommerce' );
		$logging  = (bool) self::call( array( Interactions::class, 'enabled' ), array(), false );
		$facts    = array_merge(
			self::connection( $now ),
			array(
				'now'             => $now,
				'ready'           => (bool) self::call( array( Settings::class, 'is_ready' ), array(), false ),
				'off'             => (bool) Settings::get( 'kill_switch' ),
				'cloud_status'    => (string) Settings::get( 'cloud_status' ),
				'allowance'       => $cloud ? (int) Settings::get( 'cloud_allowance' ) : 0,
				'used'            => $cloud ? (int) Settings::get( 'cloud_used' ) : 0,
				'today_messages'  => (int) ( $usage['messages'] ?? 0 ),
				'today_errors'    => (int) ( $usage['errors'] ?? 0 ),
				'has_shop'        => $shop,
				'coming_soon'     => $shop && 'yes' === get_option( 'woocommerce_coming_soon', 'no' ) && 'yes' !== get_option( 'woocommerce_store_pages_only', 'no' ),
				'page_scope'      => $scope,
				'scoped_public'   => 'selected' === $scope ? self::public_pages( $pages ) : 0,
				'visibility'      => (string) Settings::get( 'visibility' ),
				'hidden_ok'       => self::hidden_ok( $scope, $pages, (string) Settings::get( 'visibility' ), get_option( self::HIDDEN_OK, array() ), $now ),
				'index_status'    => (string) ( $index['status'] ?? '' ),
				'index_started'   => (string) ( $index['started'] ?? '' ),
				'index_finished'  => (string) ( $index['finished'] ?? '' ),
				'index_pages'     => (bool) Settings::get( 'index_pages' ),
				'index_products'  => (bool) Settings::get( 'index_products' ),
				'stored_pages'    => -1,
				'stored_products' => -1,
				'pages_total'     => 0,
				'products_total'  => 0,
				'logging'         => $logging,
			)
		);

		if ( 'done' === $facts['index_status'] && ( $facts['index_pages'] || $facts['index_products'] ) ) {
			$counts                   = (array) self::call( array( 'Nili\\Knowledge\\Vector_Store', 'counts_by_type' ), array(), array() );
			$facts['stored_pages']    = (int) ( $counts['content'] ?? 0 );
			$facts['stored_products'] = (int) ( $counts['product'] ?? 0 );

			if ( $facts['index_pages'] && 0 === $facts['stored_pages'] ) {
				$facts['pages_total'] = (int) self::call( array( 'Nili\\Knowledge\\Source_Content', 'total' ), array(), 0 );
			}

			if ( $shop && $facts['index_products'] && 0 === $facts['stored_products'] && function_exists( 'wp_count_posts' ) ) {
				$counted                  = wp_count_posts( 'product' );
				$facts['products_total'] = is_object( $counted ) && isset( $counted->publish ) ? (int) $counted->publish : 0;
			}
		}

		return array_merge( $facts, (array) self::call( array( __CLASS__, 'activity' ), array( $now, $logging ), array() ) );
	}

	public static function detect( array $facts ) {
		$found = array();

		foreach ( self::ORDER as $id ) {
			if ( self::applies( $id, $facts ) ) {
				$found[] = self::problem( $id, $facts );
			}
		}

		return $found;
	}

	public static function first( $facts = null ) {
		$found = self::detect( is_array( $facts ) ? $facts : self::gather() );

		return $found ? $found[0] : null;
	}

	public static function has( $id, $facts = null ) {
		if ( null === $facts && 'disconnected' === $id ) {
			return self::applies( 'disconnected', self::connection( time() ) );
		}

		$first = self::first( $facts );

		return is_array( $first ) && $id === $first['id'];
	}

	public static function connection( $now ) {
		$health = (array) self::call( array( Service_Health::class, 'state' ), array(), array() );

		return array(
			'provider'       => (string) Settings::get( 'provider' ),
			'setup_complete' => (bool) Settings::get( 'setup_complete' ),
			'cloud_token'    => '' !== trim( (string) Settings::get( 'cloud_token' ) ),
			'cloud_lost_at'  => (int) Settings::get( 'cloud_lost_at' ),
			'auth_fails'     => (int) self::call( array( Service_Health::class, 'recent' ), array( $health, 'nili_auth', (int) $now ), 0 ),
			'last_code'      => (string) self::call( array( Service_Health::class, 'current_code' ), array( $health ), '' ),
		);
	}

	public static function applies( $id, array $facts ) {
		$cloud = 'nilicloud' === ( $facts['provider'] ?? '' );
		$ready = ! empty( $facts['ready'] );
		$off   = ! empty( $facts['off'] );
		$code  = (string) ( $facts['last_code'] ?? '' );

		switch ( $id ) {
			case 'disconnected':
				if ( ! $cloud || empty( $facts['setup_complete'] ) ) {
					return false;
				}

				return ( empty( $facts['cloud_token'] ) && (int) ( $facts['cloud_lost_at'] ?? 0 ) > 0 )
					|| ( ! empty( $facts['cloud_token'] ) && (int) ( $facts['auth_fails'] ?? 0 ) >= self::AUTH_FAILS );

			case 'key_refused':
				return ! $cloud && $ready && (int) ( $facts['auth_fails'] ?? 0 ) >= self::AUTH_FAILS;

			case 'paused':
				return $cloud && $ready && 'frozen' === ( $facts['cloud_status'] ?? '' );

			case 'used_up':
				return $cloud && $ready && (int) ( $facts['allowance'] ?? 0 ) > 0 && (int) ( $facts['used'] ?? 0 ) >= (int) $facts['allowance'];

			case 'out_of_credit':
				return ! $cloud && $ready && 'nili_quota' === $code;

			case 'failing':
				$errors   = (int) ( $facts['today_errors'] ?? 0 );
				$messages = (int) ( $facts['today_messages'] ?? 0 );

				return $ready && $errors >= self::FAILING_ERRORS && $errors * 2 >= $messages && ! in_array( $code, self::SPECIFIC, true );

			case 'not_launched':
				return $ready && ! $off && ! empty( $facts['has_shop'] ) && ! empty( $facts['coming_soon'] );

			case 'hidden_pages':
				return $ready && ! $off && empty( $facts['hidden_ok'] ) && 'selected' === ( $facts['page_scope'] ?? '' ) && (int) ( $facts['scoped_public'] ?? 0 ) <= 0;

			case 'hidden_shop':
				return $ready && ! $off && empty( $facts['hidden_ok'] ) && 'products' === ( $facts['page_scope'] ?? '' ) && empty( $facts['has_shop'] );

			case 'hidden_owner':
				return $ready && ! $off && empty( $facts['hidden_ok'] ) && 'admins' === ( $facts['visibility'] ?? '' );

			case 'reading_stopped':
				return $ready && 'error' === ( $facts['index_status'] ?? '' );

			case 'products_unread':
				return $ready && 'done' === ( $facts['index_status'] ?? '' ) && ! empty( $facts['has_shop'] ) && ! empty( $facts['index_products'] )
					&& 0 === (int) ( $facts['stored_products'] ?? -1 ) && (int) ( $facts['products_total'] ?? 0 ) > 0;

			case 'pages_unread':
				return $ready && 'done' === ( $facts['index_status'] ?? '' ) && ! empty( $facts['index_pages'] )
					&& 0 === (int) ( $facts['stored_pages'] ?? -1 ) && (int) ( $facts['pages_total'] ?? 0 ) >= self::ENOUGH_PAGES;

			case 'quiet':
				return $ready && ! $off && empty( $facts['coming_soon'] ) && 0 === (int) ( $facts['recent'] ?? -1 ) && self::average( $facts ) >= self::BUSY_DAY;
		}

		return false;
	}

	public static function average( array $facts ) {
		return (int) floor( max( 0, (int) ( $facts['week'] ?? 0 ) ) / 7 );
	}

	public static function problem( $id, array $facts = array() ) {
		$now  = (int) ( $facts['now'] ?? 0 ) > 0 ? (int) $facts['now'] : time();
		$own  = 'nilicloud' !== ( $facts['provider'] ?? 'nilicloud' );
		$day  = gmdate( 'Ymd', $now );
		$fix  = array(
			'button' => '',
			'action' => '',
			'tab'    => '',
			'focus'  => '',
			'href'   => '',
			'keep'   => false,
			'email'  => false,
			'key'    => '',
		);
		$item = null;

		switch ( $id ) {
			case 'disconnected':
				$lost = (int) ( $facts['cloud_lost_at'] ?? 0 );
				$item = array(
					'label'  => __( 'Nili lost its connection to your shop', 'nili-ai-shopping-assistant' ),
					'detail' => __( 'Click Reconnect to switch it back on. Shoppers cannot see Nili until you do. Your settings and everything Nili has learned are kept.', 'nili-ai-shopping-assistant' ),
					'button' => __( 'Reconnect', 'nili-ai-shopping-assistant' ),
					'action' => 'reconnect',
					'email'  => true,
					'key'    => 'disconnected-' . gmdate( 'Ymd', $lost > 0 ? $lost : $now ),
				);
				break;

			case 'key_refused':
				$item = array(
					'label'  => __( 'Your AI account turned Nili away', 'nili-ai-shopping-assistant' ),
					'detail' => __( 'Nili cannot answer until the key under Settings, Advanced works again.', 'nili-ai-shopping-assistant' ),
					'button' => __( 'Open Advanced', 'nili-ai-shopping-assistant' ),
					'tab'    => 'advanced',
					'email'  => true,
					'key'    => 'key-refused-' . $day,
				);
				break;

			case 'paused':
				$item = array(
					'label'  => __( 'Nili is paused for this store', 'nili-ai-shopping-assistant' ),
					'detail' => __( 'Write to us and we will sort it out.', 'nili-ai-shopping-assistant' ),
					'button' => __( 'Get help', 'nili-ai-shopping-assistant' ),
					'tab'    => 'support',
					'email'  => true,
					'key'    => 'paused-' . gmdate( 'Ym', $now ),
				);
				break;

			case 'used_up':
				$item = array(
					'label'  => __( 'Nili has stopped answering for now', 'nili-ai-shopping-assistant' ),
					'detail' => sprintf(
						/* translators: 1: number of answers, 2: a month such as November, 3: a date such as 1 December 2026. */
						__( 'All %1$s answers for %2$s are used. Shoppers see a short note asking them to contact you. Answers start again on %3$s.', 'nili-ai-shopping-assistant' ),
						number_format_i18n( (int) ( $facts['allowance'] ?? 0 ) ),
						self::date( 'F', $now ),
						self::date( '', self::reset_day( $now ) )
					),
					'button' => __( 'See plans', 'nili-ai-shopping-assistant' ),
					'tab'    => 'overview',
				);
				break;

			case 'out_of_credit':
				$item = array(
					'label'  => __( 'Your AI account has run out of credit', 'nili-ai-shopping-assistant' ),
					'detail' => __( 'Nili cannot answer until you add credit with your AI provider.', 'nili-ai-shopping-assistant' ),
					'email'  => true,
					'key'    => 'credit-' . $day,
				);
				break;

			case 'failing':
				$errors   = (int) ( $facts['today_errors'] ?? 0 );
				$messages = max( $errors, (int) ( $facts['today_messages'] ?? 0 ) );
				$item     = array(
					'label'  => __( 'Nili could not answer some shoppers today', 'nili-ai-shopping-assistant' ),
					'detail' => $own
						? sprintf(
							/* translators: 1: questions that failed, 2: questions asked today. */
							__( '%1$s of %2$s questions today got an apology instead of an answer. Your AI account did not reply.', 'nili-ai-shopping-assistant' ),
							number_format_i18n( $errors ),
							number_format_i18n( $messages )
						)
						: sprintf(
							/* translators: 1: questions that failed, 2: questions asked today. */
							__( '%1$s of %2$s questions today got an apology instead of an answer. Nili keeps trying by itself. If this lasts more than an hour, tell us.', 'nili-ai-shopping-assistant' ),
							number_format_i18n( $errors ),
							number_format_i18n( $messages )
						),
					'button' => $own ? __( 'Open Advanced', 'nili-ai-shopping-assistant' ) : __( 'Tell us', 'nili-ai-shopping-assistant' ),
					'tab'    => $own ? 'advanced' : 'support',
					'email'  => true,
					'key'    => 'failing-' . $day,
				);
				break;

			case 'not_launched':
				$item = array(
					'label'  => __( 'Your store is in coming soon mode', 'nili-ai-shopping-assistant' ),
					'detail' => __( 'Shoppers cannot see your store or Nili until you launch it.', 'nili-ai-shopping-assistant' ),
					'button' => __( 'Open site visibility', 'nili-ai-shopping-assistant' ),
					'href'   => self::admin_link( 'admin.php?page=wc-settings&tab=site-visibility' ),
				);
				break;

			case 'hidden_pages':
				$item = array(
					'label'  => __( 'Shoppers cannot see Nili', 'nili-ai-shopping-assistant' ),
					'detail' => __( 'Nili shows only on pages you chose, and none of them are open to shoppers.', 'nili-ai-shopping-assistant' ),
					'button' => __( 'Choose where it appears', 'nili-ai-shopping-assistant' ),
					'tab'    => 'appearance',
					'focus'  => 'page_scope',
					'keep'   => true,
				);
				break;

			case 'hidden_shop':
				$item = array(
					'label'  => __( 'Shoppers cannot see Nili', 'nili-ai-shopping-assistant' ),
					'detail' => __( 'Nili shows only on shop and product pages, and this site has none.', 'nili-ai-shopping-assistant' ),
					'button' => __( 'Choose where it appears', 'nili-ai-shopping-assistant' ),
					'tab'    => 'appearance',
					'focus'  => 'page_scope',
					'keep'   => true,
				);
				break;

			case 'hidden_owner':
				$item = array(
					'label'  => __( 'Shoppers cannot see Nili', 'nili-ai-shopping-assistant' ),
					'detail' => __( 'Only you can see Nili at the moment.', 'nili-ai-shopping-assistant' ),
					'button' => __( 'Show it to everyone', 'nili-ai-shopping-assistant' ),
					'action' => 'visibility',
					'keep'   => true,
				);
				break;

			case 'reading_stopped':
				$item = array(
					'label'  => __( 'Nili stopped reading your store', 'nili-ai-shopping-assistant' ),
					'detail' => __( 'It is answering from what it read before. Try again, and if it stops again, tell us.', 'nili-ai-shopping-assistant' ),
					'button' => __( 'Read everything again', 'nili-ai-shopping-assistant' ),
					'action' => 'scan',
					'email'  => true,
					'key'    => 'reading-' . sanitize_key( (string) ( $facts['index_started'] ?? '' ) ),
				);
				break;

			case 'products_unread':
				$item = array(
					'label'  => __( 'Nili has not read your products', 'nili-ai-shopping-assistant' ),
					'detail' => __( 'It cannot answer questions about what you sell until it does.', 'nili-ai-shopping-assistant' ),
					'button' => __( 'Read everything again', 'nili-ai-shopping-assistant' ),
					'action' => 'scan',
					'email'  => true,
					'key'    => 'unread-products-' . sanitize_key( (string) ( $facts['index_finished'] ?? '' ) ),
				);
				break;

			case 'pages_unread':
				$item = array(
					'label'  => __( 'Nili has not read your pages', 'nili-ai-shopping-assistant' ),
					'detail' => __( 'It knows your products but not pages such as delivery or returns, so it cannot answer questions about them.', 'nili-ai-shopping-assistant' ),
					'button' => __( 'Read everything again', 'nili-ai-shopping-assistant' ),
					'action' => 'scan',
					'email'  => true,
					'key'    => 'unread-pages-' . sanitize_key( (string) ( $facts['index_finished'] ?? '' ) ),
				);
				break;

			case 'quiet':
				$item = array(
					'label'  => __( 'Nili has not answered anyone for a day', 'nili-ai-shopping-assistant' ),
					'detail' => sprintf(
						/* translators: %s: usual number of answers a day. */
						__( 'It usually answers about %s a day. Open your store to check Nili is there.', 'nili-ai-shopping-assistant' ),
						number_format_i18n( self::average( $facts ) )
					),
					'button' => __( 'Open your store', 'nili-ai-shopping-assistant' ),
					'href'   => function_exists( 'home_url' ) ? home_url( '/' ) : '',
				);
				break;
		}

		if ( null === $item ) {
			return null;
		}

		return array_merge(
			array(
				'id'    => $id,
				'state' => self::STATES[ $id ],
			),
			array_merge( $fix, $item )
		);
	}

	public static function reset_day( $now ) {
		$date = ( new \DateTimeImmutable( '@' . (int) $now ) )->setTimezone( new \DateTimeZone( 'UTC' ) );

		return $date->modify( 'first day of next month midnight' )->getTimestamp();
	}

	public static function hidden_hash( $scope, array $pages, $visibility ) {
		$pages = array_values( array_unique( array_map( 'absint', $pages ) ) );
		sort( $pages );

		return md5( (string) $scope . '|' . implode( ',', $pages ) . '|' . (string) $visibility );
	}

	public static function hidden_ok( $scope, array $pages, $visibility, $stored, $now ) {
		return is_array( $stored )
			&& isset( $stored['hash'], $stored['until'] )
			&& (int) $stored['until'] > (int) $now
			&& self::hidden_hash( $scope, $pages, $visibility ) === (string) $stored['hash'];
	}

	public static function keep_hidden( $now = 0 ) {
		$now = $now ? (int) $now : time();

		update_option(
			self::HIDDEN_OK,
			array(
				'hash'  => self::hidden_hash( (string) Settings::get( 'page_scope' ), (array) Settings::get( 'scoped_pages' ), (string) Settings::get( 'visibility' ) ),
				'until' => $now + self::HIDDEN_OK_DAYS * DAY_IN_SECONDS,
			),
			false
		);

		return true;
	}

	public static function usage_today( ...$args ) {
		return \Nili\Memo::remember( __METHOD__, $args, static function () use ( $args ) {
			return self::usage_today_fresh( ...$args );
		} );
	}

	private static function usage_today_fresh( $now ) {
		global $wpdb;

		$table = Activator::table( 'usage' );
		$row   = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare( "SELECT messages, errors FROM {$table} WHERE day = %s", gmdate( 'Y-m-d', (int) $now ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);

		return array(
			'messages' => (int) ( $row['messages'] ?? 0 ),
			'errors'   => (int) ( $row['errors'] ?? 0 ),
		);
	}

	public static function activity( ...$args ) {
		return \Nili\Memo::remember( __METHOD__, $args, static function () use ( $args ) {
			return self::activity_fresh( ...$args );
		} );
	}

	private static function activity_fresh( $now, $logging ) {
		global $wpdb;

		$now = (int) $now;

		if ( $logging ) {
			$table = Activator::table( 'interactions' );
			$day   = gmdate( 'Y-m-d H:i:s', $now - DAY_IN_SECONDS );
			$week  = gmdate( 'Y-m-d H:i:s', $now - 8 * DAY_IN_SECONDS );

			$recent = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
				$wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE created_at >= %s", $day ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			);
			$before = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
				$wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE created_at >= %s AND created_at < %s", $week, $day ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			);
			$last   = (int) Interactions::last_at();

			return array(
				'recent'    => $recent,
				'week'      => $before,
				'quiet_key' => 'quiet-' . $last,
			);
		}

		$table = Activator::table( 'usage' );
		$rows  = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare( "SELECT day, messages, errors FROM {$table} WHERE day >= %s", gmdate( 'Y-m-d', $now - 9 * DAY_IN_SECONDS ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);

		return self::from_usage( $rows, $now );
	}

	public static function from_usage( array $rows, $now ) {
		$today     = gmdate( 'Y-m-d', (int) $now );
		$yesterday = gmdate( 'Y-m-d', (int) $now - DAY_IN_SECONDS );
		$first     = gmdate( 'Y-m-d', (int) $now - 8 * DAY_IN_SECONDS );
		$recent    = 0;
		$week      = 0;
		$last      = '';

		foreach ( $rows as $row ) {
			$day     = (string) ( $row['day'] ?? '' );
			$answers = max( 0, (int) ( $row['messages'] ?? 0 ) - (int) ( $row['errors'] ?? 0 ) );

			if ( $answers <= 0 || '' === $day ) {
				continue;
			}

			if ( $day === $today || $day === $yesterday ) {
				$recent += $answers;
			} elseif ( $day >= $first && $day < $yesterday ) {
				$week += $answers;
			}

			if ( $day > $last ) {
				$last = $day;
			}
		}

		return array(
			'recent'    => $recent,
			'week'      => $week,
			'quiet_key' => 'quiet-' . str_replace( '-', '', $last ),
		);
	}

	private static function public_pages( array $pages ) {
		if ( ! function_exists( 'get_post_status' ) ) {
			return count( $pages );
		}

		$open = 0;

		foreach ( $pages as $page ) {
			if ( 'publish' === get_post_status( $page ) ) {
				++$open;
			}
		}

		return $open;
	}

	private static function date( $format, $timestamp ) {
		if ( '' === $format ) {
			$format = function_exists( 'get_option' ) ? (string) get_option( 'date_format', 'j F Y' ) : 'j F Y';
			$format = '' !== $format ? $format : 'j F Y';
		}

		if ( function_exists( 'wp_date' ) ) {
			return (string) wp_date( $format, (int) $timestamp, new \DateTimeZone( 'UTC' ) );
		}

		return gmdate( $format, (int) $timestamp );
	}

	private static function admin_link( $path ) {
		return function_exists( 'admin_url' ) ? admin_url( $path ) : $path;
	}

	private static function call( $callback, array $args, $fallback ) {
		if ( ! is_callable( $callback ) ) {
			return $fallback;
		}

		try {
			$value = call_user_func_array( $callback, $args );
		} catch ( \Throwable $e ) {
			return $fallback;
		}

		return null === $value ? $fallback : $value;
	}
}
