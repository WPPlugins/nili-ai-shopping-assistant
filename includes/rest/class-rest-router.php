<?php
/**
 * REST route registration and shared request guards.
 *
 * @package Nili
 */

namespace Nili\Rest;

use Nili\Activator;
use Nili\Chat\Answer_Formatter;
use Nili\Chat\Conversation;
use Nili\Good_Answers;
use Nili\Handoff;
use Nili\Interactions;
use Nili\Reach;
use Nili\Providers\Nilicloud_Provider;
use Nili\Security\Rate_Limiter;
use Nili\Frontend\Consent_Log;
use Nili\Settings;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Every browser-facing route lives under one namespace.
 */
class Rest_Router {

	const NAMESPACE_V1 = 'nili/v1';

	const ATTRIBUTE_PER_DAY = 100;

	const FEEDBACK_PER_WINDOW = 40;

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		/*
		 * Public by design (__return_true). This route mints and returns the very
		 * REST nonce the widget uses on later requests, so it cannot itself
		 * require one: it is the handshake that hands the token out, fetched on
		 * widget load by an anonymous shopper who has no session yet. It reads
		 * only; it changes no data and performs no privileged action. See
		 * handshake().
		 */
		register_rest_route(
			self::NAMESPACE_V1,
			'/session',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'handshake' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/verify',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'site_challenge' ),
				'permission_callback' => '__return_true',
			)
		);

		$chat = new Chat_Endpoint();

		register_rest_route(
			self::NAMESPACE_V1,
			'/chat',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $chat, 'handle' ),
				'permission_callback' => array( $this, 'public_permission' ),
				'args'                => array(
					'message'    => array(
						'required'          => true,
						'type'              => 'string',
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => array( $this, 'sanitise_message' ),
					),
					'session_id' => array(
						'required' => true,
						'type'     => 'string',
					),
					'stream'     => array(
						'type'    => 'boolean',
						'default' => true,
					),
					'image'      => array(
						'type'    => 'string',
						'default' => '',
					),
					'page_url'   => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);

		/*
		 * Public by design (__return_true), and nonce-free for the same reason
		 * chat is. A cookie notice fires on any page of a fully cached site, for a
		 * shopper who has no account and no session, so there is no authenticated
		 * user to check and no reliable nonce to verify: the HTML a CDN serves
		 * carries a nonce minted once and long expired. It performs no privileged
		 */
		register_rest_route(
			self::NAMESPACE_V1,
			'/consent',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'record_consent' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'answer'   => array( 'required' => true ),
					'page_url' => array( 'required' => false ),
					'id'       => array( 'required' => false ),
					'how'      => array( 'required' => false ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/region',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'consent_region' ),
				'permission_callback' => '__return_true',
			)
		);

		/*
		 * Passing a shopper's question to the shop's own people. Public, because the
		 * person using it has no account, and rate limited on the same bucket as
		 * chat: an open mail-sending endpoint is a spam relay otherwise.
		 */
		register_rest_route(
			self::NAMESPACE_V1,
			'/handoff',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'hand_off' ),
				'permission_callback' => array( $this, 'public_permission' ),
				'args'                => array(
					'question'   => array(
						'required' => true,
						'type'     => 'string',
					),
					'reply_to'   => array(
						'type'    => 'string',
						'default' => '',
					),
					'note'       => array(
						'type'    => 'string',
						'default' => '',
					),
					'page_url'   => array(
						'type'    => 'string',
						'default' => '',
					),
					'session_id' => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/basket',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'add_to_basket' ),
				'permission_callback' => array( $this, 'public_permission' ),
				'args'                => array(
					'product' => array(
						'required' => true,
						'type'     => 'integer',
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/attribute',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'attribute_order' ),
				'permission_callback' => array( $this, 'public_permission' ),
				'args'                => array(
					'session_id' => array(
						'type'    => 'string',
						'default' => '',
					),
					'order_id'   => array(
						'type'    => 'integer',
						'default' => 0,
					),
					'key'        => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/seen',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'record_seen' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'k' => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/feedback',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'record_feedback' ),
				'permission_callback' => array( $this, 'public_permission' ),
				'args'                => array(
					'session_id' => array(
						'required' => true,
						'type'     => 'string',
					),
					'rating'     => array(
						'required' => true,
						'type'     => 'integer',
					),
					'answer_id'  => array(
						'type'    => 'string',
						'default' => '',
					),
					'page_url'   => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);

		( new Admin_Endpoint() )->register_routes();
	}

	public static function sent_by_own_page() {
		$origin = get_http_origin();

		if ( $origin ) {
			return in_array( self::origin_of( $origin ), array( self::origin_of( home_url() ), self::origin_of( site_url() ) ), true );
		}

		$fetch_site = isset( $_SERVER['HTTP_SEC_FETCH_SITE'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_SEC_FETCH_SITE'] ) ) ) : '';

		return 'same-origin' === $fetch_site;
	}

	public static function from_own_site() {
		$origin = get_http_origin();

		if ( $origin ) {
			$allowed = array( self::origin_of( home_url() ), self::origin_of( site_url() ) );

			return in_array( self::origin_of( $origin ), $allowed, true );
		}

		$fetch_site = isset( $_SERVER['HTTP_SEC_FETCH_SITE'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_SEC_FETCH_SITE'] ) ) ) : '';

		return '' === $fetch_site || 'same-origin' === $fetch_site || 'none' === $fetch_site;
	}

	private static function origin_of( $url ) {
		$parts = wp_parse_url( (string) $url );

		if ( empty( $parts['host'] ) ) {
			return '';
		}

		$scheme = isset( $parts['scheme'] ) ? strtolower( $parts['scheme'] ) : 'https';
		$port   = isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '';

		return $scheme . '://' . strtolower( $parts['host'] ) . $port;
	}

	/**
	 * A REST nonce the *next* request will actually accept.
	 *
	 * This route carries no nonce of its own, and WordPress refuses to
	 * authenticate a cookie-bearing REST request without one, so by the time this
	 * handler runs the caller has been demoted to a logged-out visitor.
	 * wp_create_nonce() would then mint a guest nonce, which cannot satisfy the
	 * chat request that follows, because that one is evaluated against the auth
	 * cookie the browser sends.
	 *
	 * So the nonce is minted for whoever the auth cookie names, restoring the
	 * previous user afterwards. A visitor with no cookie is unaffected.
	 *
	 * @return string
	 */
	private static function rest_nonce() {
		$uid = wp_validate_auth_cookie( '', 'logged_in' );

		if ( ! $uid || ! self::from_own_site() ) {
			return wp_create_nonce( 'wp_rest' );
		}

		$restore = get_current_user_id();

		wp_set_current_user( $uid );
		$nonce = wp_create_nonce( 'wp_rest' );
		wp_set_current_user( $restore );

		return $nonce;
	}

	/**
	 * Hand the widget a fresh nonce.
	 *
	 * REST nonces expire, and on a full-page-cached site the nonce printed into
	 * the HTML can be hours stale by the time a visitor sees it, the widget
	 * would then fail its first message on every cached page. Fetching the
	 * nonce at runtime from an explicitly uncacheable endpoint sidesteps that
	 * entirely, and the widget retries once against this route on a 403.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function site_challenge( WP_REST_Request $request ) {
		unset( $request );

		nocache_headers();

		$response = new WP_REST_Response(
			array( 'challenge' => (string) get_transient( Nilicloud_Provider::CHALLENGE_KEY ) )
		);
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
		self::no_page_cache( $response );

		return $response;
	}

	public static function no_page_cache( $response = null ) {
		do_action( 'litespeed_control_set_nocache', 'nili session' );

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}

		if ( $response instanceof WP_REST_Response ) {
			$response->header( 'X-LiteSpeed-Cache-Control', 'no-cache' );
			$response->header( 'CDN-Cache-Control', 'no-store' );
		}
	}

	public function handshake( WP_REST_Request $request ) {
		unset( $request );

		nocache_headers();

		$response = new WP_REST_Response(
			array(
				'nonce'     => self::rest_nonce(),
				'ready'     => Settings::is_ready(),
				'available' => ! Settings::get( 'kill_switch' ),
				'expires'   => time() + ( 12 * HOUR_IN_SECONDS ),
			)
		);

		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
		$response->header( 'Pragma', 'no-cache' );
		self::no_page_cache( $response );

		return $response;
	}

	/**
	 * Guard for public routes: valid nonce, then spend controls.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function public_permission( WP_REST_Request $request ) {
		$nonce = $request->get_header( 'X-WP-Nonce' );

		if ( ! $nonce ) {
			$nonce = $request->get_param( '_wpnonce' );
		}

		/*
		 * A missing or stale nonce must not close the door on a shopper. Chat is a
		 * public endpoint, and behind a CDN the nonce printed into the HTML is
		 * minted once and served to every visitor long after it has expired.
		 * 
		 * The nonce was never what protected this route. WordPress refuses to
		 * authenticate a request whose nonce is invalid, so such a caller is
		 * already logged out and Action_Registry gates order lookup on
		 * is_user_logged_in(). Rate_Limiter bounds abuse and cost. Forging a
		 * request buys an attacker a chat reply in their own browser.
		 * 
		 * So an unverified caller is served as a guest rather than turned away.
		 */
		if ( $nonce && ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			// The widget reads this code specifically, refreshes its nonce and replays
			// once. Reaching this means the widget sent a nonce it believed was good.
			return new WP_Error(
				'nili_stale_nonce',
				__( 'Your session expired. Refreshing…', 'nili-ai-shopping-assistant' ),
				array( 'status' => 403 )
			);
		}

		if ( 'admins' === Settings::get( 'visibility' ) && ! current_user_can( 'manage_options' ) ) {
			return new WP_Error(
				'nili_hidden',
				__( 'The assistant is not available.', 'nili-ai-shopping-assistant' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Store that a visitor answered the cookie notice.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function record_consent( WP_REST_Request $request ) {
		if ( ! self::from_own_site() ) {
			return new WP_REST_Response( array( 'ok' => true ), 200 );
		}

		/*
		 * Unauthenticated by necessity: the visitor answering a cookie notice has no
		 * session yet. Without a throttle that is an unlimited public INSERT. Not
		 * the AI limiter, which would refuse a compliance record on a day the
		 * assistant is off or over budget.
		 */
		$allowed = Rate_Limiter::check_public_write( 'consent', 120, 60 );

		if ( is_wp_error( $allowed ) ) {
			Consent_Log::note_dropped();

			return rest_ensure_response( $allowed );
		}

		$answer = $request->get_param( 'answer' );

		if ( ! is_array( $answer ) ) {
			$answer = array();
		}

		Consent_Log::record(
			$answer,
			(string) $request->get_param( 'page_url' ),
			(string) $request->get_param( 'id' ),
			(string) $request->get_param( 'how' )
		);

		// Nothing useful to say back, and nothing the browser waits for.
		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function consent_region( WP_REST_Request $request ) {
		unset( $request );

		$response = new WP_REST_Response( array( 'country' => \Nili\Frontend\Consent::visitor_country() ), 200 );
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0, private' );
		$response->header( 'CDN-Cache-Control', 'no-store' );

		return $response;
	}

	/**
	 * Normalise an incoming message.
	 *
	 * @param string $value Raw message.
	 * @return string
	 */
	public function sanitise_message( $value ) {
		$value = wp_strip_all_tags( (string) $value );

		return trim( mb_substr( $value, 0, 2000 ) );
	}

	/**
	 * Send a shopper's unanswered question to the shop.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function add_to_basket( WP_REST_Request $request ) {
		if ( ! self::from_own_site() ) {
			return new WP_Error( 'nili_cross_site', __( 'That request did not come from this site.', 'nili-ai-shopping-assistant' ), array( 'status' => 403 ) );
		}

		if ( Settings::get( 'kill_switch' ) || ! Settings::get( 'ability_basket' ) || ! function_exists( 'wc_get_product' ) || ! \Nili\Actions\Cart_Actions::sells_online() ) {
			return new WP_Error( 'nili_basket_off', __( 'Adding to the basket is not available here.', 'nili-ai-shopping-assistant' ), array( 'status' => 403 ) );
		}

		$allowed = Rate_Limiter::check_public_write( 'basket', 40, HOUR_IN_SECONDS );

		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$id      = absint( $request->get_param( 'product' ) );
		$product = $id ? wc_get_product( $id ) : null;

		if ( ! $product || ! $product->is_type( 'simple' ) || 'publish' !== $product->get_status() || ! $product->is_visible() || \Nili\Actions\Cart_Actions::restricted( $product ) || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
			return new WP_REST_Response( array( 'added' => false ), 200 );
		}

		\Nili\Actions\Cart_Actions::prepare_session();

		$result = \Nili\Actions\Cart_Actions::add(
			array(
				'product_id' => $id,
				'quantity'   => 1,
			)
		);

		if ( empty( $result['added'] ) ) {
			return new WP_REST_Response( array( 'added' => false ), 200 );
		}

		return new WP_REST_Response(
			array(
				'added'        => true,
				'count'        => (int) ( $result['cart_count'] ?? 0 ),
				'cart_url'     => (string) ( $result['cart_url'] ?? '' ),
				'checkout_url' => (string) ( $result['checkout_url'] ?? '' ),
			),
			200
		);
	}

	public function hand_off( WP_REST_Request $request ) {
		if ( ! self::from_own_site() ) {
			return new WP_Error( 'nili_cross_site', __( 'That request did not come from this site.', 'nili-ai-shopping-assistant' ), array( 'status' => 403 ) );
		}

		$verdict = Rate_Limiter::check();

		if ( is_wp_error( $verdict ) ) {
			return $verdict;
		}

		$allowed = Rate_Limiter::check_public_write( 'handoff', 10, DAY_IN_SECONDS );

		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$result = Handoff::send(
			array(
				'question'   => mb_substr( (string) $request->get_param( 'question' ), 0, 2000 ),
				'reply_to'   => (string) $request->get_param( 'reply_to' ),
				'note'       => (string) $request->get_param( 'note' ),
				'page_url'   => (string) $request->get_param( 'page_url' ),
				'session_id' => (string) $request->get_param( 'session_id' ),
			)
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		Rate_Limiter::record( array() );

		return new WP_REST_Response( array( 'sent' => true ) );
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function attribute_order( WP_REST_Request $request ) {
		if ( self::from_own_site() && ! is_wp_error( Rate_Limiter::check_public_write( 'attribute', self::ATTRIBUTE_PER_DAY, DAY_IN_SECONDS ) ) ) {
			Interactions::attribute_order(
				(int) $request->get_param( 'order_id' ),
				(string) $request->get_param( 'key' ),
				(string) $request->get_param( 'session_id' )
			);
		}

		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	public function record_seen( WP_REST_Request $request ) {
		$kind = sanitize_key( (string) $request->get_param( 'k' ) );

		if ( in_array( $kind, Reach::KINDS, true ) && self::sent_by_own_page() && ! is_wp_error( Rate_Limiter::check_public_write( 'seen_' . $kind, Reach::PER_HOUR[ $kind ], HOUR_IN_SECONDS ) ) ) {
			Reach::add( $kind );
		}

		return new WP_REST_Response( null, 204 );
	}

	/**
	 * Store a thumbs up or down.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function record_feedback( WP_REST_Request $request ) {
		global $wpdb;

		if ( ! self::from_own_site() ) {
			return new WP_Error( 'nili_cross_site', __( 'That request did not come from this site.', 'nili-ai-shopping-assistant' ), array( 'status' => 403 ) );
		}

		$limit = Rate_Limiter::check_public_write( 'feedback', self::FEEDBACK_PER_WINDOW, 600 );
		if ( is_wp_error( $limit ) ) {
			return $limit;
		}

		$rating = (int) $request->get_param( 'rating' );
		if ( ! in_array( $rating, array( -1, 1 ), true ) ) {
			return new WP_Error(
				'nili_bad_rating',
				__( 'Unrecognised rating.', 'nili-ai-shopping-assistant' ),
				array( 'status' => 400 )
			);
		}

		if ( ! \Nili\Interactions::enabled() ) {
			return new WP_REST_Response( array( 'recorded' => false ) );
		}

		$conversation = new Conversation( (string) $request->get_param( 'session_id' ) );
		$rated        = $conversation->rated( (string) $request->get_param( 'answer_id' ) );

		if ( null === $rated ) {
			return new WP_REST_Response( array( 'recorded' => false ) );
		}

		$table    = Activator::table( 'feedback' );
		$question = mb_substr( wp_strip_all_tags( $rated['question'] ), 0, 2000 );
		$answer   = mb_substr( Answer_Formatter::to_plain( $rated['answer'] ), 0, 8000 );
		$prior    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE session_id = %s AND question = %s AND answer = %s ORDER BY id DESC LIMIT 1", $conversation->id(), $question, $answer ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( $prior > 0 ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET rating = %d WHERE id = %d", $rating, $prior ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			if ( $rating < 0 ) {
				Good_Answers::forget();
			}

			return new WP_REST_Response( array( 'recorded' => true ) );
		}

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$table,
			array(
				'created_at' => current_time( 'mysql', true ),
				'session_id' => $conversation->id(),
				'rating'     => $rating,
				'question'   => $question,
				'answer'     => $answer,
				'page_url'   => esc_url_raw( (string) $request->get_param( 'page_url' ) ),
				'ip_hash'    => Rate_Limiter::client_hash(),
				'user_id'    => get_current_user_id(),
			)
		);

		if ( $rating < 0 ) {
			Good_Answers::forget();
		}

		return new WP_REST_Response( array( 'recorded' => true ) );
	}
}
