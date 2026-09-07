<?php
/**
 * OpenAI adapter.
 *
 * @package Nili
 */

namespace Nili\Providers;

use Nili\Logger;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Talks to the OpenAI REST API.
 */
class Openai_Provider extends Abstract_Provider {

	const API_BASE = 'https://api.openai.com/v1';

	/**
	 * Width requested from third-generation embedding models.
	 */
	const EMBED_DIMENSIONS = 512;

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function id() {
		return 'openai';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function label() {
		return __( 'OpenAI', 'nili-ai-shopping-assistant' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * A small, fast chat model beats a large one here: answers are grounded in
	 * retrieved text, so reasoning depth matters far less than time-to-first-token.
	 *
	 * @return array
	 */
	public function default_models() {
		return array(
			'chat'   => 'gpt-4o-mini',
			'embed'  => 'text-embedding-3-small',
			'vision' => 'gpt-4o-mini',
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return bool
	 */
	public function supports_embeddings() {
		return true;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return true|WP_Error
	 */
	public function validate_credentials() {
		$result = $this->generate_answer(
			'You are a connection test.',
			array(
				array(
					'role'    => 'user',
					'content' => 'Reply with the single word: ok',
				),
			),
			array( 'max_tokens' => 5 )
		);

		return is_wp_error( $result ) ? $result : true;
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
		$response = $this->post(
			$this->chat_url( $options ),
			$this->chat_payload( $system, $messages, $options, false )
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return array(
			'text'  => isset( $response['choices'][0]['message']['content'] )
				? (string) $response['choices'][0]['message']['content']
				: '',
			'usage' => $this->read_usage( $response ),
		);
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
		$text  = '';
		$usage = array(
			'in'  => 0,
			'out' => 0,
		);

		$result = $this->post_stream(
			$this->chat_url( $options ),
			$this->chat_payload( $system, $messages, $options, true ),
			function ( array $event ) use ( &$text, &$usage, $on_delta ) {
				if ( isset( $event['choices'][0]['delta']['content'] ) ) {
					$fragment = (string) $event['choices'][0]['delta']['content'];
					if ( '' !== $fragment ) {
						$text .= $fragment;
						call_user_func( $on_delta, $fragment );
					}
				}

				if ( isset( $event['usage'] ) && is_array( $event['usage'] ) ) {
					$usage = $this->read_usage( $event );
				}
			}
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return array(
			'text'  => $text,
			'usage' => $usage,
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array $texts   Strings to embed.
	 * @param array $options Call options.
	 * @return array|WP_Error
	 */
	public function embed( array $texts, array $options = array() ) {
		if ( ! $texts ) {
			return array(
				'vectors' => array(),
				'usage'   => array(
					'in'  => 0,
					'out' => 0,
				),
			);
		}

		$model = $this->pick_model( $options, 'embed' );

		$payload = array(
			'model' => $model,
			'input' => array_values( $texts ),
		);

		// Shorten the vector where the model supports it. A third of the width
		// costs very little retrieval accuracy but cuts what the similarity
		// pass has to unpack, the difference between 6 KB and 2 KB per record,
		// which is what decides whether a large catalogue stays workable in PHP.
		$dimensions = $this->embed_dimensions( $model );

		if ( $dimensions ) {
			$payload['dimensions'] = $dimensions;
		}

		$response = $this->post( $this->embed_url( $options ), $payload );

		/*
		 * A deployment we guessed wrong about rejects the parameter outright.
		 * Retry at the model's own width rather than fail: a wider vector is
		 * heavier than we would like, but it still answers questions, and an
		 * index that cannot be built at all does not.
		 */
		if ( is_wp_error( $response ) && $dimensions ) {
			Logger::error(
				'Embedding model refused a shortened vector; retrying at full width.',
				array( 'code' => $response->get_error_code() )
			);

			unset( $payload['dimensions'] );
			$response = $this->post( $this->embed_url( $options ), $payload );
		}

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$vectors = array();
		if ( isset( $response['data'] ) && is_array( $response['data'] ) ) {
			// The API may return items out of order; index is authoritative.
			foreach ( $response['data'] as $item ) {
				if ( isset( $item['embedding'] ) && is_array( $item['embedding'] ) ) {
					$index             = isset( $item['index'] ) ? (int) $item['index'] : count( $vectors );
					$vectors[ $index ] = $item['embedding'];
				}
			}
			ksort( $vectors );
		}

		return array(
			'vectors' => array_values( $vectors ),
			'usage'   => $this->read_usage( $response ),
		);
	}

	/**
	 * Chat completions endpoint.
	 *
	 * @param array $options Call options.
	 * @return string
	 */
	protected function chat_url( array $options ) {
		unset( $options );

		return self::API_BASE . '/chat/completions';
	}

	/**
	 * Embeddings endpoint.
	 *
	 * @param array $options Call options.
	 * @return string
	 */
	protected function embed_url( array $options ) {
		unset( $options );

		return self::API_BASE . '/embeddings';
	}

	/**
	 * Width to request from the embedding model, or 0 to accept its default.
	 *
	 * Split out because the answer cannot be read off the model name on every
	 * provider. Here it can: OpenAI is called with a real model id, and only
	 * the v3 family accepts a shortened vector, asking ada-002 for one is an
	 * error rather than a no-op.
	 *
	 * @param string $model Model identifier as sent to the API.
	 * @return int Requested dimensions, or 0 for the model's own width.
	 */
	protected function embed_dimensions( $model ) {
		return 0 === strpos( (string) $model, 'text-embedding-3' ) ? self::EMBED_DIMENSIONS : 0;
	}

	/**
	 * {@inheritDoc}
	 *
	 * Known only where we pin the width ourselves. When the request goes out
	 * without a `dimensions` field the model picks, and guessing which model a
	 * deployment name refers to is exactly the mistake this pair of methods
	 * exists to avoid.
	 *
	 * @param string $model Model or deployment identifier.
	 * @return int
	 */
	public function expected_embedding_width( $model ) {
		return $this->embed_dimensions( $model );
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
	 * Build the request body.
	 *
	 * @param string $system   System prompt.
	 * @param array  $messages Turns.
	 * @param array  $options  Call options.
	 * @param bool   $stream   Whether to request a stream.
	 * @return array
	 */
	protected function chat_payload( $system, array $messages, array $options, $stream ) {
		$payload = array(
			'model'       => $this->pick_model( $options, empty( $options['vision'] ) ? 'chat' : 'vision' ),
			'messages'    => $this->shape_messages( $system, $messages ),
			'max_tokens'  => isset( $options['max_tokens'] ) ? (int) $options['max_tokens'] : 800,
			'temperature' => isset( $options['temperature'] ) ? (float) $options['temperature'] : 0.2,
		);

		if ( $stream ) {
			$payload['stream']         = true;
			$payload['stream_options'] = array( 'include_usage' => true );
		}

		return $payload;
	}

	/**
	 * Convert canonical turns into OpenAI's message format.
	 *
	 * @param string $system   System prompt.
	 * @param array  $messages Turns.
	 * @return array
	 */
	protected function shape_messages( $system, array $messages ) {
		$out = array();

		if ( '' !== (string) $system ) {
			$out[] = array(
				'role'    => 'system',
				'content' => (string) $system,
			);
		}

		foreach ( $messages as $message ) {
			$role   = isset( $message['role'] ) ? $message['role'] : 'user';
			$text   = isset( $message['content'] ) ? (string) $message['content'] : '';
			$images = isset( $message['images'] ) && is_array( $message['images'] ) ? $message['images'] : array();

			if ( ! $images ) {
				$out[] = array(
					'role'    => $role,
					'content' => $text,
				);
				continue;
			}

			$parts = array(
				array(
					'type' => 'text',
					'text' => $text,
				),
			);

			foreach ( $images as $image ) {
				if ( empty( $image['data'] ) || empty( $image['mime'] ) ) {
					continue;
				}

				$parts[] = array(
					'type'      => 'image_url',
					'image_url' => array(
						'url' => 'data:' . $image['mime'] . ';base64,' . $image['data'],
					),
				);
			}

			$out[] = array(
				'role'    => $role,
				'content' => $parts,
			);
		}

		return $out;
	}

	/**
	 * Pull token counts out of a response.
	 *
	 * @param array $response Decoded body.
	 * @return array{in:int,out:int}
	 */
	protected function read_usage( array $response ) {
		return array(
			'in'  => isset( $response['usage']['prompt_tokens'] ) ? (int) $response['usage']['prompt_tokens'] : 0,
			'out' => isset( $response['usage']['completion_tokens'] ) ? (int) $response['usage']['completion_tokens'] : 0,
		);
	}
}
