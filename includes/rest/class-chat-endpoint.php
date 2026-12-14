<?php
/**
 * The conversational endpoint.
 *
 * @package Nili
 */

namespace Nili\Rest;

use Nili\Chat\Answer_Formatter;
use Nili\Chat\Conversation;
use Nili\Chat\Coupon_Guard;
use Nili\Chat\Product_Links;
use Nili\Chat\Product_Cards;
use Nili\Chat\Attack_Filter;
use Nili\Chat\Prompt_Builder;
use Nili\Actions\Action_Directive;
use Nili\Actions\Action_Registry;
use Nili\Activity;
use Nili\Good_Answers;
use Nili\Interactions;
use Nili\Knowledge\Retriever;
use Nili\Knowledge\Vector_Store;
use Nili\Logger;
use Nili\Providers\Abstract_Provider;
use Nili\Providers\Provider_Factory;
use Nili\Security\Rate_Limiter;
use Nili\Settings;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Answers a visitor question from indexed store knowledge.
 */
class Chat_Endpoint {

	/**
	 * Image formats accepted for visual search.
	 *
	 * @var array<string>
	 */
	private $allowed_mimes = array( 'image/jpeg', 'image/png', 'image/webp', 'image/gif' );

	/**
	 * Largest decoded image accepted, after the widget has downscaled it.
	 */
	const MAX_IMAGE_BYTES = 4194304;

	/**
	 * Earlier questions borrowed to widen a search that found nothing.
	 */
	const CONTEXT_TURNS = 3;

	/**
	 * Characters of that borrowed context kept, counted from the most recent.
	 */
	const CONTEXT_CHARS = 400;

	const SHORT_FOLLOW_UP = 6;

	const MAX_STEPS = 3;

	const DESCRIBE_CHARS = 500;

	const EARLIER_PRODUCTS = 6;

	const ASK_SHOPPER = array( 'needs_option', 'option_not_offered', 'choice_out_of_stock', 'needs_consent' );

	/**
	 * Handle a chat turn.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle( WP_REST_Request $request ) {
		$limit = Rate_Limiter::check();
		if ( is_wp_error( $limit ) ) {
			return $limit;
		}

		if ( ! Settings::has_credential() ) {
			return new WP_Error(
				'nili_not_configured',
				__( 'The assistant has not been set up yet.', 'nili-ai-shopping-assistant' ),
				array( 'status' => 503 )
			);
		}

		$message = (string) $request->get_param( 'message' );
		$image   = $this->parse_image( (string) $request->get_param( 'image' ) );

		if ( is_wp_error( $image ) ) {
			return $image;
		}

		if ( '' === trim( $message ) && ! $image ) {
			return new WP_Error(
				'nili_empty',
				__( 'Please type a question.', 'nili-ai-shopping-assistant' ),
				array( 'status' => 400 )
			);
		}

		if ( $image && ! Settings::get( 'vision_enabled' ) ) {
			return new WP_Error(
				'nili_vision_off',
				__( 'Photo search is switched off for this store.', 'nili-ai-shopping-assistant' ),
				array( 'status' => 403 )
			);
		}

		$conversation = new Conversation( (string) $request->get_param( 'session_id' ) );
		$provider     = Provider_Factory::current();

		if ( $image && ! $provider->supports_vision() ) {
			return new WP_Error(
				'nili_vision_unsupported',
				__( 'This assistant cannot read photos.', 'nili-ai-shopping-assistant' ),
				array( 'status' => 400 )
			);
		}

		// A photo with no words has no search terms, so the image is described
		// first and that description becomes the query. Without this step,
		// retrieval has nothing to match and visual search returns noise.
		$search_query = trim( $message );
		if ( $image ) {
			$described = $this->describe_image( $provider, $image, $message );
			if ( '' !== $described ) {
				$search_query = trim( $message . ' ' . $described );
			}
		}

		/*
		 * Kept as a variable rather than chained: the retriever carries the
		 * confidence of the search it just ran, and both the interaction log and
		 * the offer of a human read it.
		 */
		$retriever = new Retriever();
		$records   = $retriever->search( $search_query );
		$grounded  = $retriever->grounded();

		/*
		 * A doubting follow-up carries no nouns of its own. "Are you sure?" and
		 * "can you check again?" have nothing for either retriever to match, so
		 * the search came back empty and the model was handed an empty
		 * catalogue while the conversation on screen was still about the
		 * jacket. It then said it had no details about a product it had just
		 * described, which reads as the assistant contradicting itself.
		 *
		 * Retrying with the recent question text attached gives the search the
		 * subject the follow-up is leaning on. Keyed off grounded() rather than
		 * off a list of stopwords, because the plugin has to behave the same in
		 * languages nobody here can write a stopword list for, and because a
		 * search that already succeeded must not be widened.
		 */
		if ( ! $image ) {
			$earlier = Vector_Store::by_urls( self::linked_urls( self::last_answer( $conversation->turns() ), self::EARLIER_PRODUCTS ), self::EARLIER_PRODUCTS );
			$widened = trim( $this->recent_questions( $conversation ) . ' ' . $search_query );
			$short   = count( preg_split( '/\s+/u', $search_query ) ) <= self::SHORT_FOLLOW_UP;
			$follow  = ! $grounded || $short;

			if ( $widened !== $search_query && $follow ) {
				$retry = $retriever->search( $widened );

				if ( $retriever->grounded() ) {
					$records  = self::blend( $retry, $records );
					$grounded = true;
				}
			}

			if ( $earlier && $follow ) {
				$records = self::blend( $earlier, $records, count( $earlier ) + max( count( $records ), (int) Settings::get( 'max_context_chunks' ) ) );
			}

			$limits = function_exists( 'wc_get_product' ) ? \Nili\Actions\Catalogue_Actions::price_limits( $message ) : null;

			if ( $limits ) {
				$priced  = Vector_Store::by_urls( \Nili\Actions\Catalogue_Actions::within( $records, $limits ), \Nili\Actions\Catalogue_Actions::SHOWN );
				$records = self::blend( $priced, $records, count( $priced ) + max( count( $records ), (int) Settings::get( 'max_context_chunks' ) ) );
			}
		}

		/*
		 * Whether that verdict is worth reporting, as opposed to acting on. A
		 * shop with no embeddings has only keyword relevance, which does not
		 * separate a question the catalogue answers from one it cannot, so the
		 * turn is logged as unmeasured rather than counted either way. Read
		 * after the retry above, because the retry is what searched last.
		 */
		$measured = $retriever->measured();

		$builder = new Prompt_Builder();
		$system  = $builder->system( $records, array( 'vision' => (bool) $image ) );

		$messages = $conversation->turns();
		$turn     = array(
			'role'    => 'user',
			'content' => '' !== trim( $message ) ? $message : __( 'What is this? Do you have anything like it?', 'nili-ai-shopping-assistant' ),
		);

		if ( $image ) {
			$turn['images'] = array( $image );
		}

		$messages[] = $turn;

		$options = array(
			'max_tokens'  => 800,
			'temperature' => 0.2,
			'vision'      => (bool) $image,
			'model'       => Provider_Factory::model_for( $image ? 'vision' : 'chat' ),
			// Passed through to providers that keep their own metrics, so the
			// service does not have to guess from the wording of the answer.
			'grounded'    => $grounded,
			'knowledge'   => \Nili\Knowledge\Indexer::version(),
			'owner'       => Rate_Limiter::is_owner(),
		);

		$wants_stream = (bool) $request->get_param( 'stream' );

		if ( self::foreign_origin( (string) $request->get_header( 'origin' ) ) ) {
			Action_Registry::pause();
		}

		if ( isset( Action_Registry::available()['add_to_cart'] ) ) {
			\Nili\Actions\Cart_Actions::prepare_session();
		}

		$planned = self::planned_step( $message, $image );

		if ( $wants_stream && Abstract_Provider::can_stream() ) {
			$this->stream( $provider, $system, $messages, $options, $conversation, $message, $records, $grounded, $request, $measured, $planned );
			// stream() never returns; it writes SSE and exits.
		}

		$result = '' !== $planned ? self::planned_result( $planned ) : $provider->generate_answer( $system, $messages, $options );

		if ( is_wp_error( $result ) ) {
			$photo = self::has_photo( $messages );
			Rate_Limiter::record( array(), ! \Nili\Service_Health::caller_caused( $result, $photo ) );
			\Nili\Service_Health::failed( $result, 0, $photo );

			return self::public_error( $result );
		}

		/*
		 * The model may open with a request to do something rather than an answer.
		 * Run it, hand back the outcome, and ask again. The action layer re-checks
		 * permission and identity, so a request produced under the influence of a
		 * hostile product description is refused rather than obeyed.
		 */
		$lifted = Action_Directive::lift( $result['text'] ?? '' );

		if ( Action_Directive::parse( $lifted ) ) {
			$result['text'] = $lifted;
			$result         = $this->run_steps( $provider, $result, $records, $messages, $options );

			if ( is_wp_error( $result ) ) {
				$photo = self::has_photo( $messages );
				Rate_Limiter::record( array(), ! \Nili\Service_Health::caller_caused( $result, $photo ) );
				\Nili\Service_Health::failed( $result, 0, $photo );

				return self::public_error( $result );
			}
		}

		$grounded       = self::answered( $grounded, $result['text'] ?? '', $records );
		$measured       = $measured || ! empty( $records );
		$raw            = (string) ( $result['text'] ?? '' );
		$result['text'] = Action_Directive::strip( Coupon_Guard::scrub( $result['text'] ) );

		if ( '' === $result['text'] ) {
			$result['text'] = self::empty_reply( $raw, (array) ( $result['actions'] ?? array() ), (array) ( $result['outcomes'] ?? array() ) );
		}

		$conversation->add( 'user', $message );
		$answer_id = $conversation->add( 'assistant', $result['text'], \Nili\Actions\Stock_Alert_Actions::asked(), \Nili\Actions\Stock_Alert_Actions::asked_for() );
		Rate_Limiter::record( isset( $result['usage'] ) ? $result['usage'] : array(), false, self::counts_toward_cap( (array) ( $result['outcomes'] ?? array() ) ) );
		\Nili\Service_Health::answered();

		$this->log_turn( $request, $message, $result['text'], $grounded, $measured );

		$carded = Product_Cards::build( Product_Links::enrich( $result['text'], $records ), $records );
		$shown  = $carded['text'];

		return new WP_REST_Response(
			array(
				'text'      => Answer_Formatter::strip_citations( $shown ),
				'html'      => Answer_Formatter::to_html( $shown ),
				'cards'     => $carded['cards'],
				/*
				 * The widget uses this to decide whether to offer a person. Sent rather than
				 * inferred in the browser, which cannot see how well the catalogue matched.
				 */
				'grounded'  => (bool) $grounded,
				'basket'    => \Nili\Actions\Cart_Actions::basket_payload(),
				'answer_id' => $answer_id,
			)
		);
	}

	/**
	 * Write the turn to the shop's own interaction log.
	 *
	 * Deliberately last, and deliberately unable to break the reply: the
	 * shopper's answer has already been assembled by this point, and a logging
	 * failure must not cost them it. Interactions::record() swallows its own
	 * database errors for the same reason.
	 *
	 * @param WP_REST_Request $request  The request, for the page URL.
	 * @param string          $question What was asked.
	 * @param string          $answer   What was said back.
	 * @param bool            $grounded Whether retrieval actually matched.
	 * @return void
	 */
	public static function answered( $grounded, $raw, array $records ) {
		if ( Action_Directive::says_unknown( $raw ) ) {
			return false;
		}

		if ( Action_Directive::says_answered( $raw ) ) {
			return true;
		}

		return (bool) $grounded;
	}

	private function log_turn( WP_REST_Request $request, $question, $answer, $grounded, $measured = true ) {
		if ( Attack_Filter::looks_like_attack( $question ) ) {
			$measured = false;
		}

		Good_Answers::record( $measured ? (bool) $grounded : null );

		if ( ! Interactions::enabled() ) {
			return;
		}

		if ( '' === trim( (string) $question ) && '' !== (string) $request->get_param( 'image' ) ) {
			$question = __( '(The shopper sent a photo with no words)', 'nili-ai-shopping-assistant' );
		}

		Interactions::record(
			array(
				'question'   => $question,
				'answer'     => $answer,
				// null means the search produced nothing to judge by, and the
				// reports leave those turns out rather than guessing.
				'grounded'   => $measured ? (bool) $grounded : null,
				'page_url'   => (string) $request->get_param( 'page_url' ),
				// session_id, not session: that is what the widget sends, and
				// getting it wrong silently logs every turn as anonymous, which
				// breaks revenue attribution rather than throwing.
				'session_id' => (string) $request->get_param( 'session_id' ),
			)
		);
	}

	public function run_steps( $provider, array $result, array $records, array $messages, array $options ) {
		$ticket   = (string) ( $result['ticket'] ?? '' );
		$usage    = array(
			'in'  => (int) ( $result['usage']['in'] ?? 0 ),
			'out' => (int) ( $result['usage']['out'] ?? 0 ),
		);
		$outcomes = array();
		$actions  = array();
		$typed    = array();

		foreach ( $messages as $turn ) {
			if ( 'user' === ( $turn['role'] ?? '' ) && is_string( $turn['content'] ?? null ) ) {
				$typed[] = $turn['content'];
			}
		}

		Action_Registry::set_shopper_text( implode( "\n", $typed ), $typed, self::asked_before( $messages ), self::asked_for( $messages ) );

		try {
			return $this->steps_loop( $provider, $result, $records, $messages, $options, $ticket, $usage, $outcomes, $actions );
		} finally {
			Action_Registry::set_shopper_text( null );
		}
	}

	private function steps_loop( $provider, array $result, array $records, array $messages, array $options, $ticket, array $usage, array $outcomes, array $actions ) {
		$seen = array();

		while ( count( $actions ) < self::MAX_STEPS ) {
			$directive = Action_Directive::parse( Action_Directive::lift( $result['text'] ?? '' ) );

			if ( ! $directive ) {
				break;
			}

			$step = $directive['name'] . wp_json_encode( $directive['args'] );

			if ( isset( $seen[ $step ] ) ) {
				$call = $options;
				if ( '' !== $ticket ) {
					$call['ticket'] = $ticket;
				}

				$next = $provider->generate_answer( $this->follow_up_system( $records, $outcomes, false ), $messages, $call );

				if ( is_wp_error( $next ) ) {
					return $next;
				}

				$usage['in']  += (int) ( $next['usage']['in'] ?? 0 );
				$usage['out'] += (int) ( $next['usage']['out'] ?? 0 );
				$result        = $next;
				break;
			}

			$seen[ $step ] = true;

			$outcome = Action_Registry::run( $directive['name'], $directive['args'] );

			self::note_activity( $directive['name'], $outcome );

			$done = ! is_wp_error( $outcome );

			if ( ! $done ) {
				$outcome = array(
					'ok'     => false,
					'reason' => $outcome->get_error_message(),
				);
			}

			$actions[]  = $directive['name'];
			$outcomes[] = array(
				'action' => $directive['name'],
				'result' => $outcome,
			);
			$asks       = $done && is_array( $outcome ) && in_array( (string) ( $outcome['reason'] ?? '' ), self::ASK_SHOPPER, true );
			$more       = $done && ! $asks && count( $actions ) < self::MAX_STEPS;
			$call       = $options;

			if ( '' !== $ticket ) {
				$call['ticket'] = $ticket;
			}

			$next = $provider->generate_answer( $this->follow_up_system( $records, $outcomes, $more ), $messages, $call );

			if ( is_wp_error( $next ) ) {
				return $next;
			}

			if ( ! empty( $next['ticket'] ) ) {
				$ticket = (string) $next['ticket'];
			}

			$usage['in']  += (int) ( $next['usage']['in'] ?? 0 );
			$usage['out'] += (int) ( $next['usage']['out'] ?? 0 );
			$result        = $next;

			if ( ! $more ) {
				break;
			}
		}

		$result['usage']    = $usage;
		$result['actions']  = $actions;
		$result['outcomes'] = $outcomes;

		if ( $actions ) {
			$result['action'] = end( $actions );
		}

		return $result;
	}

	public static function has_photo( array $messages ) {
		foreach ( $messages as $turn ) {
			if ( is_array( $turn ) && ! empty( $turn['images'] ) ) {
				return true;
			}
		}

		return false;
	}

	public static function asked_before( array $messages ) {
		$count = count( $messages );

		if ( $count < 2 || 'user' !== ( $messages[ $count - 1 ]['role'] ?? '' ) || 'assistant' !== ( $messages[ $count - 2 ]['role'] ?? '' ) ) {
			return 0;
		}

		return (int) ( $messages[ $count - 2 ]['consent_for'] ?? 0 );
	}

	public static function asked_for( array $messages ) {
		return self::asked_before( $messages ) > 0 ? (string) ( $messages[ count( $messages ) - 2 ]['consent_key'] ?? '' ) : '';
	}

	protected function follow_up_system( array $records, array $outcomes, $more ) {
		$builder = new Prompt_Builder();

		return $builder->system( $records, array( 'no_actions' => ! $more ) ) . "\n\n" . Action_Directive::follow_up( $outcomes, $more );
	}

	public static function foreign_origin( $origin ) {
		$origin = trim( (string) $origin );

		if ( '' === $origin ) {
			return false;
		}

		if ( function_exists( 'is_allowed_http_origin' ) && is_allowed_http_origin( $origin ) ) {
			return false;
		}

		$host = strtolower( (string) wp_parse_url( $origin, PHP_URL_HOST ) );

		foreach ( array( home_url(), site_url() ) as $own ) {
			if ( '' !== $host && strtolower( (string) wp_parse_url( $own, PHP_URL_HOST ) ) === $host ) {
				return false;
			}
		}

		return true;
	}

	public static function planned_step( $message, $image = null ) {
		if ( $image || ! function_exists( 'wc_get_orders' ) ) {
			return '';
		}

		if ( ! isset( Action_Registry::available()['look_up_guest_order'] ) ) {
			return '';
		}

		$args = \Nili\Actions\Order_Actions::spotted( $message );

		return $args ? Action_Directive::marker( 'look_up_guest_order', $args ) : '';
	}

	public static function planned_result( $marker ) {
		return array(
			'text'   => (string) $marker,
			'usage'  => array(
				'in'  => 0,
				'out' => 0,
			),
			'ticket' => '',
		);
	}

	const FREE_FAILED_CHECKS = 30;

	public static function counts_toward_cap( array $outcomes ) {
		if ( ! $outcomes ) {
			return true;
		}

		foreach ( $outcomes as $outcome ) {
			$result = is_array( $outcome ) ? ( $outcome['result'] ?? null ) : null;

			if ( ! in_array( (string) ( $outcome['action'] ?? '' ), array( 'look_up_guest_order', 'look_up_order' ), true ) || ! is_array( $result ) || false !== ( $result['found'] ?? null ) ) {
				return true;
			}
		}

		if ( class_exists( '\\Nili\\Actions\\Order_Actions' ) && \Nili\Actions\Order_Actions::visitor_limited() ) {
			return true;
		}

		$key  = 'nili_free_checks_' . gmdate( 'Ymd' );
		$used = (int) get_transient( $key );

		if ( $used >= self::FREE_FAILED_CHECKS ) {
			return true;
		}

		set_transient( $key, $used + 1, DAY_IN_SECONDS );

		return false;
	}

	public static function cannot_do() {
		return __( 'Sorry, I can\'t do that here.', 'nili-ai-shopping-assistant' ) . ' ' . \Nili\Store_Contact::sentence();
	}

	public static function empty_reply( $raw, array $actions, array $outcomes = array() ) {
		if ( 'add_to_cart' === end( $actions ) && \Nili\Actions\Cart_Actions::basket_payload() ) {
			return __( 'Done, it is in your basket.', 'nili-ai-shopping-assistant' );
		}

		$last = $outcomes ? end( $outcomes ) : null;
		$done = is_array( $last ) ? ( $last['result'] ?? null ) : null;

		if ( is_array( $done ) && false === ( $done['ok'] ?? null ) ) {
			return self::cannot_do();
		}

		if ( is_array( $done ) && ! empty( $done['orders'] ) && is_array( $done['orders'][0] ) ) {
			return \Nili\Actions\Order_Actions::summary( $done['orders'][0] );
		}

		if ( is_array( $done ) && isset( $done['orders'] ) && array() === $done['orders'] && 'look_up_order' === ( $last['action'] ?? '' ) ) {
			return __( 'I could not find any orders on your account.', 'nili-ai-shopping-assistant' );
		}

		if ( is_array( $done ) && is_string( $done['reply'] ?? null ) && '' !== $done['reply'] ) {
			return $done['reply'];
		}

		if ( $actions || Action_Directive::says_unknown( $raw ) ) {
			return __( 'Sorry, something went wrong while looking that up. Please try asking again.', 'nili-ai-shopping-assistant' );
		}

		return __( 'Is there anything else I can help you find?', 'nili-ai-shopping-assistant' );
	}

	public static function note_activity( $name, $outcome ) {
		if ( ! is_array( $outcome ) ) {
			return;
		}

		if ( 'look_up_order' === $name && ! empty( $outcome['orders'] ) ) {
			Activity::record( 'order_check' );
		}
	}

	private static function public_error( $error ) {
		$data   = $error->get_error_data();
		$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 502;
		$out    = array( 'status' => $status );

		if ( self::calm( $error->get_error_code() ) ) {
			$out['calm'] = true;
		}

		return new WP_Error( $error->get_error_code(), self::shopper_message( $error->get_error_code() ), $out );
	}

	public static function calm( $code ) {
		return in_array( (string) $code, array( 'nili_allowance', 'nili_paused', 'nili_quota', 'nili_daily_cap' ), true );
	}

	public static function shopper_message( $code ) {
		switch ( (string) $code ) {
			case 'nili_rate_limited':
				return __( 'Lots of questions right now. Please try again in a minute.', 'nili-ai-shopping-assistant' );

			case 'nili_allowance':
			case 'nili_paused':
			case 'nili_quota':
				return __( 'The assistant cannot answer more questions right now.', 'nili-ai-shopping-assistant' ) . ' ' . \Nili\Store_Contact::sentence();

			default:
				return __( 'The assistant is unavailable right now. Please try again later.', 'nili-ai-shopping-assistant' );
		}
	}

	/**
	 * Stream an answer to the browser as Server-Sent Events.
	 *
	 * Time-to-first-token is what makes an assistant feel fast, so this path is
	 * preferred whenever the host can hold a connection open.
	 *
	 * @param object       $provider     Provider adapter.
	 * @param string       $system       System prompt.
	 * @param array        $messages     Turns.
	 * @param array        $options      Call options.
	 * @param Conversation $conversation Session memory.
	 * @param string       $message      Original visitor message.
	 * @param array        $records      Retrieved records, for a follow-up prompt.
	 * @return void
	 */
	private function stream( $provider, $system, array $messages, array $options, Conversation $conversation, $message, array $records = array(), $grounded = true, $request = null, $measured = true, $planned = '' ) {
		$this->open_stream();

		/*
		 * Hold the opening characters back. A reply beginning with an action marker
		 * is a request, not an answer, and a shopper must never watch
		 * "[[nili:look_up_order" appear on screen. The marker is required to be
		 * first precisely so a handful of characters is enough to decide.
		 */
		$held        = '';
		$deciding    = true;
		$pending     = '';
		$cleaned_any = false;
		$marker      = '';

		$emit = function ( $chunk ) use ( &$pending, &$cleaned_any ) {
			$pending .= $chunk;
			list( $done, $tail ) = Coupon_Guard::split_complete( $pending );

			if ( '' === $done ) {
				return;
			}

			$removed     = false;
			$out         = Coupon_Guard::scrub_part( $done, $removed );
			$cleaned_any = $cleaned_any || $removed;

			if ( '' !== $out ) {
				$this->send( 'delta', array( 't' => $out ) );
			}

			$pending = $tail;
		};

		$result = '' !== $planned ? self::planned_result( $planned ) : $provider->stream_answer(
			$system,
			$messages,
			$options,
			function ( $fragment ) use ( &$held, &$deciding, &$marker, $emit ) {
				if ( ! $deciding ) {
					$emit( Action_Directive::filter_stream( $marker, $fragment ) );

					return;
				}

				$held .= $fragment;

				if ( Action_Directive::may_be_directive( $held ) ) {
					// Still could be one. Keep holding unless it is now long
					// enough that a complete marker would have closed by now.
					if ( mb_strlen( $held ) < 400 ) {
						return;
					}
				}

				// Not a directive after all: release through the sentence buffer.
				$deciding = false;
				$emit( Action_Directive::filter_stream( $marker, $held ) );
				$held = '';
			}
		);

		if ( ! $deciding ) {
			$emit( Action_Directive::flush_stream( $marker ) );
			$marker = '';
		}

		if ( ! $deciding && '' !== $pending ) {
			$removed     = false;
			$tail        = Coupon_Guard::scrub_part( $pending, $removed );
			$cleaned_any = $cleaned_any || $removed;
			$pending     = '';

			if ( '' !== $tail ) {
				$this->send( 'delta', array( 't' => $tail ) );
			}
		}

		if ( $cleaned_any ) {
			$this->send( 'delta', array( 't' => ' ' . Coupon_Guard::note() ) );
		}

		if ( is_wp_error( $result ) ) {
			$photo = self::has_photo( $messages );
			Rate_Limiter::record( array(), ! \Nili\Service_Health::caller_caused( $result, $photo ) );
			\Nili\Service_Health::failed( $result, 0, $photo );

			$this->send(
				'error',
				array(
					'code'    => $result->get_error_code(),
					'message' => self::shopper_message( $result->get_error_code() ),
					'calm'    => self::calm( $result->get_error_code() ),
				)
			);
			$this->close_stream();
		}

		$text   = isset( $result['text'] ) ? $result['text'] : '';
		$lifted = Action_Directive::lift( $text );

		/*
		 * If the reply was a directive, nothing has reached the browser yet. Run the
		 * action, generate the real answer, and send that instead.
		 */
		if ( Action_Directive::parse( $lifted ) ) {
			$late           = ! $deciding;
			$result['text'] = $lifted;
			$second         = $this->run_steps( $provider, $result, $records, $messages, $options );

			if ( ! is_wp_error( $second ) ) {
				$result = $second;
				$text   = isset( $second['text'] ) ? $second['text'] : '';
				$shown  = Action_Directive::strip( Coupon_Guard::scrub( $text ) );

				if ( '' !== $shown ) {
					$this->send( 'delta', array( 't' => ( $late ? "\n\n" : '' ) . $shown ) );
				}
			} else {
				/*
				 * The follow-up call failed, so $text is still the raw directive. Left alone
				 * it reaches the shopper's screen, the conversation memory, and the
				 * question log the owner reads.
				 */
				$text = __( 'Sorry, something went wrong while looking that up. Please try asking again.', 'nili-ai-shopping-assistant' );
				$this->send( 'delta', array( 't' => $text ) );
			}
		} elseif ( '' !== $held ) {
			// Held characters that turned out to be an ordinary short answer.
			$this->send( 'delta', array( 't' => Action_Directive::strip( Coupon_Guard::scrub( $held ) ) ) );
		}

		$grounded = self::answered( $grounded, $text, $records );
		$measured = $measured || ! empty( $records );
		$raw      = (string) $text;
		$text     = Action_Directive::strip( Coupon_Guard::scrub( $text ) );

		if ( '' === $text ) {
			$text = self::empty_reply( $raw, is_array( $result ) ? (array) ( $result['actions'] ?? array() ) : array(), is_array( $result ) ? (array) ( $result['outcomes'] ?? array() ) : array() );
			$this->send( 'delta', array( 't' => $text ) );
		}

		$conversation->add( 'user', $message );
		$answer_id = $conversation->add( 'assistant', $text, \Nili\Actions\Stock_Alert_Actions::asked(), \Nili\Actions\Stock_Alert_Actions::asked_for() );
		Rate_Limiter::record( isset( $result['usage'] ) ? $result['usage'] : array(), false, self::counts_toward_cap( is_array( $result ) ? (array) ( $result['outcomes'] ?? array() ) : array() ) );
		\Nili\Service_Health::answered();

		// The widget renders deltas optimistically; this final payload is the
		// sanitised version it swaps in, so the DOM never holds unvetted markup.
		if ( $request instanceof WP_REST_Request ) {
			$this->log_turn( $request, $message, $text, $grounded, $measured );
		}

		$carded = Product_Cards::build( Product_Links::enrich( $text, $records ), $records );
		$shown  = $carded['text'];

		$this->send(
			'done',
			array(
				'html'      => Answer_Formatter::to_html( $shown ),
				'text'      => Answer_Formatter::strip_citations( $shown ),
				'cards'     => $carded['cards'],
				'grounded'  => (bool) $grounded,
				'basket'    => \Nili\Actions\Cart_Actions::basket_payload(),
				'answer_id' => $answer_id,
			)
		);

		$this->close_stream();
	}

	/**
	 * Put the connection into streaming mode.
	 *
	 * @return void
	 */
	private function open_stream() {
		// Compression and buffering at any layer would hold fragments back
		// until the response completed, defeating the point of streaming.
		if ( function_exists( 'apache_setenv' ) ) {
			@apache_setenv( 'no-gzip', '1' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		@ini_set( 'zlib.output_compression', '0' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.IniSet.Risky
		@ini_set( 'output_buffering', '0' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.IniSet.Risky
		@ini_set( 'implicit_flush', '1' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.IniSet.Risky

		while ( ob_get_level() > 0 ) {
			ob_end_flush();
		}

		ob_implicit_flush( true );

		if ( ! headers_sent() ) {
			header( 'Content-Type: text/event-stream; charset=utf-8' );
			header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
			header( 'Connection: keep-alive' );
			// Understood by nginx; without it a proxy buffers the whole stream.
			header( 'X-Accel-Buffering: no' );
		}

		// Some proxies will not forward anything until a few KB have arrived.
		echo ':' . str_repeat( ' ', 2048 ) . "\n\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		flush();
	}

	/**
	 * Write one SSE event.
	 *
	 * @param string $event Event name.
	 * @param array  $data  Payload.
	 * @return void
	 */
	private function send( $event, array $data ) {
		echo 'event: ' . esc_html( $event ) . "\n";
		echo 'data: ' . wp_json_encode( $data ) . "\n\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		flush();
	}

	/**
	 * End the stream.
	 *
	 * @return void
	 */
	private function close_stream() {
		echo "event: end\ndata: {}\n\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		flush();
		exit;
	}

	/**
	 * The customer's recent questions, for widening a search that found nothing.
	 *
	 * Only what the customer typed. Feeding the assistant's own replies back
	 * into retrieval would let one loose answer pull the next search towards
	 * whatever it had already said, which is the opposite of grounding.
	 *
	 * Three turns rather than one, because a follow-up often trails another
	 * follow-up: "how does it handle snow?" names the subject no better than
	 * "are you sure?" does, and the product only appears further back.
	 *
	 * @param Conversation $conversation Current session.
	 * @return string
	 */
	public static function blend( array $first, array $second, $limit = null ) {
		$limit = null === $limit ? max( 1, (int) Settings::get( 'max_context_chunks' ) ) : (int) $limit;
		$out   = array();
		$seen  = array();
		$count = max( count( $first ), count( $second ) );

		for ( $i = 0; $i < $count && count( $out ) < $limit; $i++ ) {
			foreach ( array( $first, $second ) as $list ) {
				if ( ! isset( $list[ $i ] ) || count( $out ) >= $limit ) {
					continue;
				}

				$key = isset( $list[ $i ]['id'] ) ? 'id:' . $list[ $i ]['id'] : md5( wp_json_encode( $list[ $i ] ) );

				if ( isset( $seen[ $key ] ) ) {
					continue;
				}

				$seen[ $key ] = true;
				$out[]        = $list[ $i ];
			}
		}

		return $out;
	}

	public static function last_answer( array $turns ) {
		foreach ( array_reverse( $turns ) as $turn ) {
			if ( is_array( $turn ) && 'assistant' === ( $turn['role'] ?? '' ) ) {
				return (string) ( $turn['content'] ?? '' );
			}
		}

		return '';
	}

	public static function linked_urls( $text, $limit = 3 ) {
		preg_match_all( '/\]\((https?:\/\/[^\s)]+)\)|(https?:\/\/[^\s<>()\[\]"\']+)/i', (string) $text, $found, PREG_SET_ORDER );

		$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$urls = array();

		foreach ( $found as $match ) {
			$url = rtrim( '' !== ( $match[1] ?? '' ) ? $match[1] : ( $match[2] ?? '' ), '.,;:!?' );

			if ( '' === $url || strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) !== $host || preg_match( '/\.(jpe?g|png|gif|webp|avif|svg)(\?|$)/i', $url ) ) {
				continue;
			}

			$urls[ untrailingslashit( $url ) ] = $url;

			if ( count( $urls ) >= $limit ) {
				break;
			}
		}

		return array_values( $urls );
	}

	private function recent_questions( Conversation $conversation ) {
		$questions = array();

		foreach ( array_reverse( $conversation->turns() ) as $turn ) {
			if ( ! is_array( $turn ) || 'user' !== ( $turn['role'] ?? '' ) ) {
				continue;
			}

			$text = trim( (string) ( $turn['content'] ?? '' ) );

			if ( '' === $text ) {
				continue;
			}

			array_unshift( $questions, $text );

			if ( count( $questions ) >= self::CONTEXT_TURNS ) {
				break;
			}
		}

		// Bounded because this becomes an embedding query, which is billed by
		// the token and degrades as it gets longer.
		return substr( implode( ' ', $questions ), -self::CONTEXT_CHARS );
	}

	/**
	 * Ask the model what is in the photo, in a few words.
	 *
	 * @param object $provider Provider adapter.
	 * @param array  $image    Parsed image.
	 * @param string $message  Any accompanying text.
	 * @return string
	 */
	private function describe_image( $provider, array $image, $message ) {
		$result = $provider->generate_answer(
			'You label product photos for a catalogue search. Reply with 5 to 12 words naming the object, its category, colour, material and any visible brand or model text. No sentences, no punctuation beyond commas.',
			array(
				array(
					'role'    => 'user',
					'content' => self::describe_text( $message ),
					'images'  => array( $image ),
				),
			),
			array(
				'max_tokens'  => 60,
				'temperature' => 0,
				'vision'      => true,
				'model'       => Provider_Factory::model_for( 'vision' ),
				'purpose'     => 'describe',
			)
		);

		if ( is_wp_error( $result ) ) {
			Logger::error( 'Image description failed: ' . $result->get_error_message() );
			Rate_Limiter::record( array(), ! \Nili\Service_Health::caller_caused( $result, true ), false );
			\Nili\Service_Health::failed( $result, 0, true );

			return '';
		}

		/*
		 * Photo search costs two provider calls, not one: this description and then
		 * the answer built from it. Recording only the second understated the bill.
		 */
		Rate_Limiter::record( isset( $result['usage'] ) ? $result['usage'] : array(), false, false );

		return trim( (string) $result['text'] );
	}

	public static function describe_text( $message ) {
		$text = trim( (string) $message );

		if ( '' === $text ) {
			return 'Describe this item for a product search.';
		}

		$chars = preg_split( '//u', mb_substr( $text, 0, self::DESCRIBE_CHARS ), -1, PREG_SPLIT_NO_EMPTY );

		if ( ! is_array( $chars ) ) {
			return mb_substr( $text, 0, (int) ( self::DESCRIBE_CHARS / 2 ) );
		}

		$out   = '';
		$units = 0;

		foreach ( $chars as $char ) {
			$units += strlen( $char ) >= 4 ? 2 : 1;

			if ( $units > self::DESCRIBE_CHARS ) {
				break;
			}

			$out .= $char;
		}

		return $out;
	}

	/**
	 * Validate and decode an uploaded data URL.
	 *
	 * The widget already downscales and re-encodes, which strips EXIF and GPS,
	 * but a request can be crafted by hand so everything is checked again here.
	 *
	 * @param string $data_url Raw data URL.
	 * @return array|null|WP_Error
	 */
	private function parse_image( $data_url ) {
		$data_url = trim( $data_url );

		if ( '' === $data_url ) {
			return null;
		}

		if ( ! preg_match( '#^data:(image/[a-z+.-]+);base64,#i', $data_url, $matches ) ) {
			return new WP_Error(
				'nili_bad_image',
				__( 'That image could not be read.', 'nili-ai-shopping-assistant' ),
				array( 'status' => 400 )
			);
		}

		$mime = strtolower( $matches[1] );
		if ( ! in_array( $mime, $this->allowed_mimes, true ) ) {
			return new WP_Error(
				'nili_image_type',
				__( 'Please upload a JPEG, PNG, WebP or GIF image.', 'nili-ai-shopping-assistant' ),
				array( 'status' => 400 )
			);
		}

		$encoded = substr( $data_url, strlen( $matches[0] ) );
		// Data, not code: the pixels of a photo a shopper attached, sent as a data
		// URL. The MIME type was checked against an allow-list above, and the bytes
		// are only measured and forwarded, never written to disk or executed.
		$binary  = base64_decode( $encoded, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

		if ( false === $binary || '' === $binary ) {
			return new WP_Error(
				'nili_bad_image',
				__( 'That image could not be read.', 'nili-ai-shopping-assistant' ),
				array( 'status' => 400 )
			);
		}

		if ( strlen( $binary ) > self::MAX_IMAGE_BYTES ) {
			return new WP_Error(
				'nili_image_size',
				__( 'That image is too large. Please use one under 4 MB.', 'nili-ai-shopping-assistant' ),
				array( 'status' => 413 )
			);
		}

		// The declared MIME type is just a claim; confirm it is really an image
		// and that the real format matches what was declared.
		$info = @getimagesizefromstring( $binary ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! $info || empty( $info['mime'] ) || strtolower( $info['mime'] ) !== $mime ) {
			return new WP_Error(
				'nili_bad_image',
				__( 'That file does not look like an image.', 'nili-ai-shopping-assistant' ),
				array( 'status' => 400 )
			);
		}

		return array(
			'mime' => $mime,
			'data' => base64_encode( $binary ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		);
	}
}
