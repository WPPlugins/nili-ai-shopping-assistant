<?php
/**
 * Shared HTTP transport, retry policy, and error normalisation.
 *
 * @package Nili
 */

namespace Nili\Providers;

use Nili\Logger;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Base class for every provider adapter.
 */
abstract class Abstract_Provider implements Provider_Interface {

	/**
	 * Provider credential.
	 *
	 * @var string
	 */
	protected $api_key;

	/**
	 * Provider-specific configuration (endpoint, deployments, versions).
	 *
	 * @var array
	 */
	protected $config;

	/**
	 * Seconds to wait on a non-streaming request.
	 *
	 * @var int
	 */
	protected $timeout = 45;

	/**
	 * Constructor.
	 *
	 * @param string $api_key Credential.
	 * @param array  $config  Extra provider settings.
	 */
	public function __construct( $api_key, array $config = array() ) {
		$this->api_key = (string) $api_key;
		$this->config  = $config;
	}

	/**
	 * Most providers can see images; Azure depends on the deployed model.
	 *
	 * @return bool
	 */
	public function supports_vision() {
		return true;
	}

	/**
	 * Width of the vectors this provider would produce right now, or 0 when
	 * that cannot be known.
	 *
	 * The indexer uses this to notice that stored vectors are the wrong width
	 * to compare against, after a provider change, say, and rebuild them.
	 * Returning 0 means "no opinion", and the indexer then leaves existing
	 * records alone: re-embedding an entire catalogue on a guess would be far
	 * more expensive than the problem it might solve.
	 *
	 * @param string $model Model or deployment identifier.
	 * @return int
	 */
	public function expected_embedding_width( $model ) {
		unset( $model );

		return 0;
	}

	public function index_finished() {
	}

	/**
	 * POST JSON and decode the response.
	 *
	 * @param string $url     Absolute endpoint.
	 * @param array  $body    Payload to encode.
	 * @param array  $headers Extra headers.
	 * @return array|WP_Error Decoded body.
	 */
	protected function post( $url, array $body, array $headers = array() ) {
		if ( '' === $this->api_key ) {
			return new WP_Error(
				'nili_no_key',
				__( 'No AI key has been saved yet.', 'nili-ai-shopping-assistant' ),
				array( 'status' => 400 )
			);
		}

		$attempts = 0;
		$max      = 3;

		while ( true ) {
			$attempts++;

			$response = wp_safe_remote_post(
				$url,
				array(
					'timeout'     => $this->timeout,
					'headers'     => array_merge(
						array( 'Content-Type' => 'application/json' ),
						$this->auth_headers(),
						$headers
					),
					'body'        => wp_json_encode( $body ),
					'data_format' => 'body',
				)
			);

			if ( is_wp_error( $response ) ) {
				if ( $attempts < $max ) {
					usleep( $this->backoff_micros( $attempts ) );
					continue;
				}

				return new WP_Error(
					'nili_transport',
					__( 'Could not reach the AI service. Check the site can make outbound requests.', 'nili-ai-shopping-assistant' ),
					array( 'status' => 502 )
				);
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			$raw  = wp_remote_retrieve_body( $response );

			// 429 and 5xx are worth another go; 4xx is not.
			if ( ( 429 === $code || $code >= 500 ) && $attempts < $max ) {
				usleep( $this->backoff_micros( $attempts ) );
				continue;
			}

			if ( $code >= 400 ) {
				return $this->normalise_error( $code, $raw );
			}

			$decoded = json_decode( $raw, true );
			if ( ! is_array( $decoded ) ) {
				return new WP_Error(
					'nili_bad_response',
					__( 'The AI service returned a response Nili could not read.', 'nili-ai-shopping-assistant' ),
					array( 'status' => 502 )
				);
			}

			return $decoded;
		}
	}

	/**
	 * POST and parse a Server-Sent Events stream.
	 *
	 * The WordPress HTTP API buffers whole responses, so streaming needs cURL
	 * directly. Callers must handle a false return by retrying unstreamed.
	 *
	 * @param string   $url     Absolute endpoint.
	 * @param array    $body    Payload to encode.
	 * @param callable $on_event Receives each decoded SSE data payload.
	 * @param array    $headers Extra headers.
	 * @return true|WP_Error
	 */
	protected function post_stream( $url, array $body, callable $on_event, array $headers = array() ) {
		if ( ! self::can_stream() ) {
			return new WP_Error( 'nili_no_stream', __( 'Streaming is unavailable on this server.', 'nili-ai-shopping-assistant' ) );
		}

		if ( '' === $this->api_key ) {
			return new WP_Error( 'nili_no_key', __( 'No AI key has been saved yet.', 'nili-ai-shopping-assistant' ) );
		}

		$request_headers = array_merge(
			array(
				'Content-Type' => 'application/json',
				'Accept'       => 'text/event-stream',
			),
			$this->auth_headers(),
			$headers
		);

		$buffer     = '';
		$http_code  = 0;
		$error_body = '';

		/*
		 * Streamed through the WordPress HTTP API, not a hand-rolled cURL request.
		 * wp_remote_post() buffers the whole body before returning, which a
		 * token-by-token stream cannot use, so the one part that has to be ours,
		 * the write step, is attached to the underlying handle through the
		 * http_api_curl hook. This is the mechanism the HTTP API documents for
		 * exactly this case: the request still goes through WordPress, with its
		 * proxy settings, filters and SSL configuration, and only the reading of
		 * the streamed body is handled here.
		 */
		$write = function ( $curl, $data ) use ( &$buffer, &$http_code, &$error_body, $on_event ) {
			// An error status means the body is JSON, not a stream.
			if ( 0 === $http_code ) {
				$http_code = (int) curl_getinfo( $curl, CURLINFO_RESPONSE_CODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo
			}

			if ( $http_code >= 400 ) {
				$error_body .= $data;

				return strlen( $data );
			}

			$buffer .= $data;

			// SSE events are separated by a blank line.
			while ( false !== ( $split = strpos( $buffer, "\n\n" ) ) ) { // phpcs:ignore Squiz.PHP.DisallowMultipleAssignments
				$event  = substr( $buffer, 0, $split );
				$buffer = substr( $buffer, $split + 2 );

				foreach ( explode( "\n", $event ) as $line ) {
					$line = trim( $line );
					if ( '' === $line || 0 !== strpos( $line, 'data:' ) ) {
						continue;
					}

					$payload = trim( substr( $line, 5 ) );
					if ( '' === $payload || '[DONE]' === $payload ) {
						continue;
					}

					$decoded = json_decode( $payload, true );
					if ( is_array( $decoded ) ) {
						call_user_func( $on_event, $decoded );
					}
				}
			}

			return strlen( $data );
		};

		// Runs after WordPress has configured its cURL handle, so it replaces the
		// default body handler with ours for this one request only.
		$attach = static function ( $handle ) use ( $write ) {
			curl_setopt( $handle, CURLOPT_WRITEFUNCTION, $write ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt
		};

		add_action( 'http_api_curl', $attach );

		$response = wp_safe_remote_post(
			$url,
			array(
				'headers'     => $request_headers,
				'body'        => wp_json_encode( $body ),
				'timeout'     => 120,
				'sslverify'   => true,
				'blocking'    => true,
				'stream'      => false,
				'data_format' => 'body',
			)
		);

		remove_action( 'http_api_curl', $attach );

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'nili_transport', __( 'The connection to the AI service dropped.', 'nili-ai-shopping-assistant' ) );
		}

		if ( 0 === $http_code ) {
			$http_code = (int) wp_remote_retrieve_response_code( $response );
		}

		if ( $http_code >= 400 ) {
			$raw = '' !== $error_body ? $error_body : wp_remote_retrieve_body( $response );

			return $this->normalise_error( $http_code, $raw );
		}

		return true;
	}

	/**
	 * Whether this server can hold a streaming connection open.
	 *
	 * @return bool
	 */
	public static function can_stream() {
		// Streaming rides WordPress's cURL transport and attaches its write step
		// through http_api_curl, so it needs cURL present for WordPress to pick
		// that transport and curl_setopt to attach the callback.
		return function_exists( 'curl_init' ) && function_exists( 'curl_setopt' );
	}

	/**
	 * Turn an upstream failure into a message worth showing an admin.
	 *
	 * @param int    $code HTTP status.
	 * @param string $raw  Raw response body.
	 * @return WP_Error
	 */
	protected function normalise_error( $code, $raw ) {
		$decoded  = json_decode( (string) $raw, true );
		$detail   = '';
		$upstream = is_array( $decoded ) && isset( $decoded['code'] ) && is_string( $decoded['code'] ) ? $decoded['code'] : '';

		if ( is_array( $decoded ) ) {
			if ( isset( $decoded['error']['message'] ) ) {
				$detail = (string) $decoded['error']['message'];
			} elseif ( isset( $decoded['message'] ) ) {
				$detail = (string) $decoded['message'];
			}
		}

		Logger::error(
			sprintf( '%s request failed with HTTP %d', $this->id(), $code ),
			array( 'detail' => $detail )
		);

		switch ( true ) {
			case 401 === $code || 403 === $code:
				return new WP_Error(
					'nili_auth',
					__( 'The AI service rejected the key. Check it was pasted in full and is still active.', 'nili-ai-shopping-assistant' ),
					array(
						'status' => 401,
						'detail' => $detail,
					)
				);

			case ( 429 === $code || 503 === $code ) && in_array( $upstream, array( 'frozen', 'free_tier_paused', 'service_paused' ), true ):
				return new WP_Error(
					'nili_paused',
					'frozen' === $upstream
						? __( 'Nili is paused for this store. Write to us and we will sort it out.', 'nili-ai-shopping-assistant' )
						: __( 'Nili is paused for today and will be back tomorrow.', 'nili-ai-shopping-assistant' ),
					array(
						'status'   => 429,
						'detail'   => $detail,
						'upstream' => $upstream,
					)
				);

			case ( 429 === $code || 503 === $code ) && 'quota_reached' === $upstream:
				$data = array(
					'status'   => 429,
					'detail'   => $detail,
					'upstream' => $upstream,
				);

				if ( isset( $decoded['used'], $decoded['limit'] ) && is_numeric( $decoded['used'] ) && is_numeric( $decoded['limit'] ) ) {
					$data['used']  = max( 0, (int) $decoded['used'] );
					$data['limit'] = max( 0, (int) $decoded['limit'] );
				}

				return new WP_Error(
					'nili_allowance',
					__( 'This shop has used the answers its plan allows for now. They start again with the next period.', 'nili-ai-shopping-assistant' ),
					$data
				);

			case 429 === $code:
				return new WP_Error(
					'nili_rate_limited',
					__( 'The AI service is rate limiting this key. Wait a moment and try again.', 'nili-ai-shopping-assistant' ),
					array(
						'status'   => 429,
						'detail'   => $detail,
						'upstream' => $upstream,
					)
				);

			case 402 === $code || ( $detail && false !== stripos( $detail, 'quota' ) ):
				return new WP_Error(
					'nili_quota',
					__( 'The AI account has run out of credit. Top it up to keep the assistant running.', 'nili-ai-shopping-assistant' ),
					array(
						'status' => 402,
						'detail' => $detail,
					)
				);

			case 404 === $code:
				return new WP_Error(
					'nili_model_missing',
					__( 'That model was not found on this account. Pick a different one in settings.', 'nili-ai-shopping-assistant' ),
					array(
						'status' => 404,
						'detail' => $detail,
					)
				);

			default:
				return new WP_Error(
					'nili_upstream',
					__( 'The AI service returned an error.', 'nili-ai-shopping-assistant' ),
					array(
						'status'   => 502,
						'detail'   => $detail,
						'upstream' => $upstream,
						'http'     => (int) $code,
					)
				);
		}
	}

	/**
	 * Exponential backoff with jitter, in microseconds.
	 *
	 * @param int $attempt 1-based attempt number.
	 * @return int
	 */
	protected function backoff_micros( $attempt ) {
		$base = (int) ( pow( 2, $attempt - 1 ) * 400000 );

		return $base + wp_rand( 0, 250000 );
	}

	/**
	 * Resolve the model to use for a call.
	 *
	 * @param array  $options Caller options.
	 * @param string $kind    chat|embed|vision.
	 * @return string
	 */
	protected function pick_model( array $options, $kind = 'chat' ) {
		if ( ! empty( $options['model'] ) ) {
			return (string) $options['model'];
		}

		$defaults = $this->default_models();

		return isset( $defaults[ $kind ] ) ? $defaults[ $kind ] : $defaults['chat'];
	}

	/**
	 * Headers carrying the credential.
	 *
	 * @return array<string,string>
	 */
	abstract protected function auth_headers();
}
