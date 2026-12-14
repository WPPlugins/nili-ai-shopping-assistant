<?php
/**
 * Nili Cloud adapter, the hosted service.
 *
 * @package Nili
 */

namespace Nili\Providers;

use Nili\Plan;
use Nili\Settings;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Talks to our own service instead of an AI vendor.
 *
 * The merchant never sees or holds an AI key. This adapter carries a site
 * token issued at activation: scoped to one domain, revocable by us, and
 * worthless to anyone who lifts it from the database.
 */
class Nilicloud_Provider extends Abstract_Provider {

	const CHALLENGE_KEY = 'nili_site_challenge';

	const TERMS_VERSION = '2026-08-25';

	const TERMS_URL = 'https://nili.chat/terms/';

	const PRIVACY_URL = 'https://nili.chat/privacy/';

	const ANSWERED_KEY = 'nili_cloud_answered';

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function id() {
		return 'nilicloud';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function label() {
		return __( 'Nili (included)', 'nili-ai-shopping-assistant' );
	}

	/**
	 * The service decides which model answers, so nothing is named here. That
	 * lets us move to a cheaper or faster model without shipping an update.
	 *
	 * @return array
	 */
	public function default_models() {
		return array(
			'chat'   => '',
			'embed'  => '',
			'vision' => '',
		);
	}

	/**
	 * Whether the service currently offers semantic matching.
	 *
	 * Recorded at activation rather than guessed, because it depends on how the
	 * service is configured, not on anything the site can see.
	 *
	 * @return bool
	 */
	public function supports_embeddings() {
		return (bool) Settings::get( 'cloud_embeddings' );
	}

	/**
	 * Register this site and store the token it is given.
	 *
	 * @return array|WP_Error
	 */
	public function activate_site() {
		$body = wp_json_encode(
			array(
				'site_url'      => home_url(),
				'site_name'     => get_bloginfo( 'name' ),
				'verify'        => true,
				'terms_version' => self::TERMS_VERSION,
			)
		);

		/*
		 * Two attempts, and a timeout with room in it. The request that wakes a
		 * sleeping service is the slowest it will ever serve. Retrying is safe:
		 * a site the service already knows is asked to prove it owns the address
		 * before any token is handed over.
		 */
		$response = null;

		for ( $attempt = 1; $attempt <= 2; $attempt++ ) {
			$response = wp_safe_remote_post(
				$this->endpoint( '/activate' ),
				array(
					'timeout' => 45,
					'headers' => array( 'Content-Type' => 'application/json' ),
					'body'    => $body,
				)
			);

			if ( ! is_wp_error( $response ) ) {
				break;
			}
		}

		if ( is_wp_error( $response ) ) {
			/*
			 * Carry the real reason through. "cURL error 28" and "Could not resolve
			 * host" call for completely different fixes, and neither is discoverable
			 * from a sentence written in advance.
			 */
			return new WP_Error(
				'nili_cloud_unreachable',
				sprintf(
					/* translators: %s: the underlying network error. */
					__( 'Could not reach the Nili service: %s. If this site blocks outgoing requests, allow api.nili.chat.', 'nili-ai-shopping-assistant' ),
					$response->get_error_message()
				)
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 202 === $code && is_array( $body ) && ! empty( $body['challenge'] ) && ! empty( $body['secret'] ) ) {
			set_transient( self::CHALLENGE_KEY, (string) $body['challenge'], 10 * MINUTE_IN_SECONDS );

			$response = wp_safe_remote_post(
				$this->endpoint( '/activate/confirm' ),
				array(
					'timeout' => 45,
					'headers' => array( 'Content-Type' => 'application/json' ),
					'body'    => wp_json_encode(
						array(
							'site_url' => home_url(),
							'secret'   => (string) $body['secret'],
						)
					),
				)
			);

			delete_transient( self::CHALLENGE_KEY );

			if ( is_wp_error( $response ) ) {
				return new WP_Error(
					'nili_cloud_unreachable',
					sprintf(
						/* translators: %s: the underlying network error. */
						__( 'Could not reach the Nili service: %s. If this site blocks outgoing requests, allow api.nili.chat.', 'nili-ai-shopping-assistant' ),
						$response->get_error_message()
					)
				);
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			$body = json_decode( wp_remote_retrieve_body( $response ), true );
		}

		if ( $code >= 400 || ! is_array( $body ) || empty( $body['token'] ) ) {
			return new WP_Error(
				'nili_cloud_refused',
				isset( $body['message'] ) ? (string) $body['message'] : __( 'The Nili service refused this site.', 'nili-ai-shopping-assistant' )
			);
		}

		Settings::update(
			array(
				'cloud_token'      => (string) $body['token'],
				'cloud_plan'       => isset( $body['plan'] ) ? (string) $body['plan'] : 'free',
				'cloud_plan_label' => isset( $body['plan_label'] ) ? (string) $body['plan_label'] : '',
				'cloud_allowance'  => isset( $body['monthly_answers'] ) ? (int) $body['monthly_answers'] : 0,
				'cloud_features'   => self::features( $body ),
				'cloud_lost_at'    => 0,
			)
		);

		\Nili\Service_Health::answered();

		// Whether semantic matching is available is answered by /status, which
		// is also the call that proves the freshly issued token works.
		$this->api_key = (string) $body['token'];
		$this->refresh_status();

		return $body;
	}

	/**
	 * Ask the service what this site's plan and limits currently are.
	 *
	 * @return array|WP_Error
	 */
	public function refresh_status() {
		// Same cold start as activation: fifteen seconds is under the time it
		// takes to wake the service, so this reported an outage that was really
		// a container starting up.
		$response = wp_safe_remote_get(
			$this->endpoint( '/status' ),
			array(
				'timeout' => 45,
				'headers' => $this->auth_headers(),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'nili_cloud_unreachable',
				sprintf(
					/* translators: %s: the underlying network error. */
					__( 'Could not reach the Nili service: %s', 'nili-ai-shopping-assistant' ),
					$response->get_error_message()
				)
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 401 === $code ) {
			// The token was revoked or rotated on our side. Clearing it makes
			// the next request re-activate rather than fail forever.
			Settings::update( self::lost_changes( (int) Settings::get( 'cloud_lost_at' ), time() ) );

			return new WP_Error( 'nili_cloud_token', __( 'This site needs to reconnect to Nili.', 'nili-ai-shopping-assistant' ) );
		}

		if ( $code >= 400 || ! is_array( $body ) ) {
			return new WP_Error( 'nili_cloud_error', __( 'The Nili service returned an error.', 'nili-ai-shopping-assistant' ) );
		}

		Settings::update(
			array(
				'cloud_plan'       => isset( $body['plan'] ) ? (string) $body['plan'] : 'free',
				'cloud_plan_label' => isset( $body['plan_label'] ) ? (string) $body['plan_label'] : '',
				'cloud_allowance'  => isset( $body['limit'] ) ? (int) $body['limit'] : 0,
				'cloud_used'       => isset( $body['used'] ) ? (int) $body['used'] : 0,
				'cloud_status'     => self::status_of( $body ),
				'cloud_embeddings'    => ! empty( $body['embeddings'] ),
				'cloud_features'      => self::features( $body ),
				'cloud_search_latest' => isset( $body['search'] ) && isset( self::SPACES[ $body['search'] ] ) ? (string) $body['search'] : (string) Settings::get( 'cloud_search_latest' ),
			)
		);

		return $body;
	}

	public static function lost_changes( $lost_at, $now ) {
		return array(
			'cloud_token'   => '',
			'cloud_lost_at' => (int) $lost_at > 0 ? (int) $lost_at : (int) $now,
		);
	}

	public static function answer_counted( $now = null ) {
		set_transient( self::ANSWERED_KEY, null === $now ? time() : (int) $now, DAY_IN_SECONDS );
	}

	public static function status_of( $body ) {
		return is_array( $body ) && isset( $body['status'] ) && 'frozen' === $body['status'] ? 'frozen' : '';
	}

	public static function remember_refusal( $error ) {
		if ( is_wp_error( $error ) && 'nili_paused' === $error->get_error_code() ) {
			$data = $error->get_error_data();

			if ( is_array( $data ) && 'frozen' === ( $data['upstream'] ?? '' ) ) {
				Settings::flush();
				Settings::update( array( 'cloud_status' => 'frozen' ) );

				return true;
			}

			return false;
		}

		if ( ! is_wp_error( $error ) || 'nili_allowance' !== $error->get_error_code() ) {
			return false;
		}

		$data = $error->get_error_data();

		if ( ! is_array( $data ) || 'quota_reached' !== ( $data['upstream'] ?? '' ) || ! isset( $data['used'], $data['limit'] ) ) {
			return false;
		}

		Settings::flush();
		Settings::update(
			array(
				'cloud_used'      => max( 0, (int) $data['used'] ),
				'cloud_allowance' => max( 0, (int) $data['limit'] ),
			)
		);

		return true;
	}

	protected function normalise_error( $code, $raw ) {
		$error = parent::normalise_error( $code, $raw );

		self::remember_refusal( $error );

		return $error;
	}

	/**
	 * Claim a Freemius licence for this site.
	 *
	 * The service is the only thing that can say whether a key is real: it was
	 * told by a signed webhook when the payment cleared. So this posts the key
	 * with the site's own token and adopts whatever plan comes back.
	 *
	 * A 404 is the interesting case, and it has two causes that are
	 * indistinguishable from here: the key is wrong, or the webhook has not
	 * landed yet. Telling a customer who paid ninety seconds ago that their key
	 * is invalid would be both wrong and infuriating, so the service's own
	 * wording is passed through, which covers both.
	 *
	 * @param string $key Licence key.
	 * @return array|WP_Error
	 */
	public function claim_license( $key ) {
		$response = wp_safe_remote_post(
			$this->endpoint( '/license' ),
			array(
				'timeout' => 45,
				'headers' => array_merge(
					$this->auth_headers(),
					array( 'Content-Type' => 'application/json' )
				),
				'body'    => wp_json_encode( array( 'license_key' => (string) $key ) ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'nili_cloud_unreachable',
				sprintf(
					/* translators: %s: the underlying network error. */
					__( 'Could not reach the Nili service: %s', 'nili-ai-shopping-assistant' ),
					$response->get_error_message()
				)
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code >= 400 || ! is_array( $body ) ) {
			return new WP_Error(
				'nili_license_refused',
				isset( $body['message'] )
					? (string) $body['message']
					: __( 'That licence could not be applied.', 'nili-ai-shopping-assistant' ),
				array( 'status' => 400 )
			);
		}

		Settings::update(
			array(
				'cloud_plan'       => isset( $body['plan'] ) ? (string) $body['plan'] : 'free',
				'cloud_plan_label' => isset( $body['plan_label'] ) ? (string) $body['plan_label'] : '',
				'cloud_allowance'  => isset( $body['limit'] ) ? (int) $body['limit'] : 0,
				'cloud_features'   => self::features( $body ),
			)
		);

		return $body;
	}

	/**
	 * Read the feature list out of a service response.
	 *
	 * Checked against a known list rather than stored as sent. The service is
	 * ours, but this value decides what the plugin unlocks, and anything that
	 * arrives over the network and then grants something is worth treating as
	 * untrusted whatever its return address claims. An unrecognised name is
	 * dropped rather than kept, so a future plan cannot quietly turn on a
	 * capability an older plugin does not understand how to bound.
	 *
	 * A response with no features key at all yields the free set, which is what
	 * an older service or a partial reply should mean.
	 *
	 * @param array $body Decoded response body.
	 * @return array<string>
	 */
	private static function features( $body ) {
		if ( empty( $body['features'] ) || ! is_array( $body['features'] ) ) {
			return array();
		}

		$known = array( Plan::REPORTS, Plan::HEALTH, Plan::HANDOFF, Plan::UNBADGED );

		return array_values(
			array_intersect(
				$known,
				array_map( 'strval', $body['features'] )
			)
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return true|WP_Error
	 */
	public function validate_credentials() {
		if ( '' === $this->api_key ) {
			$result = $this->activate_site();

			return is_wp_error( $result ) ? $result : true;
		}

		$status = $this->refresh_status();

		if ( is_wp_error( $status ) && 'nili_cloud_token' === $status->get_error_code() ) {
			$result = $this->activate_site();

			return is_wp_error( $result ) ? $result : true;
		}

		return is_wp_error( $status ) ? $status : true;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $system   System prompt.
	 * @param array  $messages Turns.
	 * @param array  $options  Call options.
	 * @return array|WP_Error
	 */
	public function generate_answer( $system, array $messages, array $options = array() ) {
		$text  = '';
		$error = null;

		$result = $this->stream_answer(
			$system,
			$messages,
			$options,
			function ( $fragment ) use ( &$text ) {
				$text .= $fragment;
			}
		);

		if ( is_wp_error( $result ) ) {
			$error = $result;
		}

		return $error ? $error : $result;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string   $system   System prompt.
	 * @param array    $messages Turns.
	 * @param array    $options  Call options.
	 * @param callable $on_delta Fragment callback.
	 * @return array|WP_Error
	 */
	public function stream_answer( $system, array $messages, array $options, callable $on_delta ) {
		$text     = '';
		$failure  = null;
		$question = '';

		foreach ( array_reverse( $messages ) as $message ) {
			if ( isset( $message['role'], $message['content'] ) && 'user' === $message['role'] ) {
				$question = (string) $message['content'];
				break;
			}
		}

		$payload = array(
			'system'   => (string) $system,
			'messages' => $this->shape_messages( $messages ),
			'question' => $question,
			'vision'   => ! empty( $options['vision'] ),
		);

		/*
		 * Tell the service whether the catalogue actually matched. Retrieval happens
		 * here, so this side is the only one that can know. Without it the service
		 * reads the finished answer for English refusal phrases, which is wrong for
		 * every shop that does not sell in English.
		 */
		if ( isset( $options['grounded'] ) ) {
			$payload['grounded'] = (bool) $options['grounded'];
		}

		if ( ! empty( $options['knowledge'] ) && is_string( $options['knowledge'] ) ) {
			$payload['knowledge'] = substr( $options['knowledge'], 0, 64 );
		}

		if ( ! empty( $options['ticket'] ) && is_string( $options['ticket'] ) ) {
			$payload['ticket'] = $options['ticket'];
		}

		if ( isset( $options['purpose'] ) && 'describe' === $options['purpose'] ) {
			$payload['purpose'] = 'describe';
		}

		if ( ! empty( $options['owner'] ) ) {
			$payload['owner'] = true;
		}

		$ticket = '';

		$result = $this->post_stream(
			$this->endpoint( '/chat' ),
			$payload,
			function ( array $event ) use ( &$text, &$failure, &$ticket, $on_delta ) {
				if ( isset( $event['ticket'] ) && is_string( $event['ticket'] ) && preg_match( '/^[A-Za-z0-9_-]{16,100}$/', $event['ticket'] ) ) {
					$ticket = $event['ticket'];
					self::answer_counted();
				}

				if ( isset( $event['t'] ) ) {
					$fragment = (string) $event['t'];
					if ( '' !== $fragment ) {
						$text .= $fragment;
						call_user_func( $on_delta, $fragment );
					}

					return;
				}

				if ( isset( $event['message'] ) ) {
					$failure = new WP_Error( 'nili_cloud_error', (string) $event['message'], array( 'upstream' => isset( $event['code'] ) && is_string( $event['code'] ) ? sanitize_key( $event['code'] ) : '' ) );
				}
			}
		);

		if ( $failure ) {
			return $failure;
		}

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return array(
			'text'   => $text,
			// The service meters usage; the site does not need token counts.
			'usage'  => array(
				'in'  => 0,
				'out' => 0,
			),
			'ticket' => $ticket,
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array $texts   Strings to embed.
	 * @param array $options Call options.
	 * @return array|WP_Error
	 */
	const SPACES = array(
		'v1' => 1536,
		'v2' => 1024,
	);

	public static function active_space() {
		$space = (string) Settings::get( 'cloud_search' );

		return isset( self::SPACES[ $space ] ) ? $space : 'v1';
	}

	public static function target_space() {
		$latest = (string) Settings::get( 'cloud_search_latest' );

		return isset( self::SPACES[ $latest ] ) ? $latest : self::active_space();
	}

	public static function upgrade_pending() {
		return self::target_space() !== self::active_space();
	}

	public function expected_embedding_width( $model ) {
		unset( $model );

		return self::SPACES[ self::target_space() ];
	}

	public function index_finished() {
		if ( ! self::upgrade_pending() ) {
			return;
		}

		if ( 0 === \Nili\Knowledge\Vector_Store::count_dimensions( self::SPACES[ self::active_space() ] ) ) {
			Settings::update( array( 'cloud_search' => self::target_space() ) );
		}
	}

	public function embed( array $texts, array $options = array() ) {
		$indexing = isset( $options['purpose'] ) && 'index' === $options['purpose'];
		$space    = $indexing ? self::target_space() : self::active_space();

		if ( ! $texts ) {
			return array(
				'vectors' => array(),
				'usage'   => array(
					'in'  => 0,
					'out' => 0,
				),
			);
		}

		$response = $this->post(
			$this->endpoint( '/embed' ),
			array(
				'texts'    => array_values( $texts ),
				'products' => 0,
				'space'    => $space,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( ! $indexing && isset( $response['latest'] ) && isset( self::SPACES[ $response['latest'] ] ) && $response['latest'] !== Settings::get( 'cloud_search_latest' ) ) {
			Settings::update( array( 'cloud_search_latest' => (string) $response['latest'] ) );
		}

		// A null vector set means the service has no semantic matching right
		// now. Retrieval falls back to keyword search rather than failing.
		if ( ! isset( $response['vectors'] ) || ! is_array( $response['vectors'] ) ) {
			Settings::update( array( 'cloud_embeddings' => false ) );

			return new WP_Error(
				'nili_no_embeddings',
				__( 'Nili is matching by keyword for this store.', 'nili-ai-shopping-assistant' )
			);
		}

		return array(
			'vectors' => $response['vectors'],
			'usage'   => array(
				'in'  => 0,
				'out' => 0,
			),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array
	 */
	protected function auth_headers() {
		return array( 'Authorization' => 'Bearer ' . $this->api_key );
	}

	/**
	 * Build a service URL.
	 *
	 * @param string $path Route beginning with a slash.
	 * @return string
	 */
	private function endpoint( $path ) {
		$base = isset( $this->config['cloud_url'] ) ? (string) $this->config['cloud_url'] : '';
		$base = untrailingslashit( trim( $base ) );

		return $base . $path;
	}

	/**
	 * Shape turns for transport, carrying any attached images with them.
	 *
	 * Images travel in the same envelope as the text they belong to. An earlier
	 * version dropped them here on the assumption the service picked them up
	 * elsewhere, which it did not: the model then received a prompt saying a
	 * photo was attached, with no photo, and invented a description to match
	 * whatever the catalogue search had returned. Confidently describing
	 * something it cannot see is the worst failure this product has.
	 *
	 * @param array $messages Turns.
	 * @return array
	 */
	private function shape_messages( array $messages ) {
		$out = array();

		foreach ( $messages as $message ) {
			$turn = array(
				'role'    => isset( $message['role'] ) && 'assistant' === $message['role'] ? 'assistant' : 'user',
				'content' => isset( $message['content'] ) ? (string) $message['content'] : '',
			);

			if ( ! empty( $message['images'] ) && is_array( $message['images'] ) ) {
				$images = array();

				foreach ( $message['images'] as $image ) {
					if ( ! empty( $image['mime'] ) && ! empty( $image['data'] ) ) {
						$images[] = array(
							'mime' => (string) $image['mime'],
							'data' => (string) $image['data'],
						);
					}
				}

				if ( $images ) {
					$turn['images'] = $images;
				}
			}

			$out[] = $turn;
		}

		return $out;
	}
}
