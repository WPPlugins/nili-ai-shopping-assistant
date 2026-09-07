<?php
/**
 * Anthropic (Claude) adapter.
 *
 * @package Nili
 */

namespace Nili\Providers;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Talks to the Anthropic Messages API.
 */
class Anthropic_Provider extends Abstract_Provider {

	const API_BASE   = 'https://api.anthropic.com/v1';
	const API_VERSION = '2023-06-01';

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function id() {
		return 'anthropic';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function label() {
		return __( 'Anthropic (Claude)', 'nili-ai-shopping-assistant' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array
	 */
	public function default_models() {
		return array(
			'chat'   => 'claude-haiku-4-5-20251001',
			'embed'  => '',
			'vision' => 'claude-haiku-4-5-20251001',
		);
	}

	/**
	 * Anthropic publishes no embeddings endpoint.
	 *
	 * Rather than ask the store owner for a second vendor key, the retriever
	 * drops to lexical-only search when this returns false. Answers stay
	 * grounded in the catalogue either way.
	 *
	 * @return bool
	 */
	public function supports_embeddings() {
		return false;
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
			self::API_BASE . '/messages',
			$this->chat_payload( $system, $messages, $options, false )
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$text = '';
		if ( isset( $response['content'] ) && is_array( $response['content'] ) ) {
			foreach ( $response['content'] as $block ) {
				if ( isset( $block['type'], $block['text'] ) && 'text' === $block['type'] ) {
					$text .= (string) $block['text'];
				}
			}
		}

		return array(
			'text'  => $text,
			'usage' => array(
				'in'  => isset( $response['usage']['input_tokens'] ) ? (int) $response['usage']['input_tokens'] : 0,
				'out' => isset( $response['usage']['output_tokens'] ) ? (int) $response['usage']['output_tokens'] : 0,
			),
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
			self::API_BASE . '/messages',
			$this->chat_payload( $system, $messages, $options, true ),
			function ( array $event ) use ( &$text, &$usage, $on_delta ) {
				$type = isset( $event['type'] ) ? $event['type'] : '';

				if ( 'content_block_delta' === $type && isset( $event['delta']['text'] ) ) {
					$fragment = (string) $event['delta']['text'];
					if ( '' !== $fragment ) {
						$text .= $fragment;
						call_user_func( $on_delta, $fragment );
					}

					return;
				}

				// Input tokens arrive up front, output tokens at the end.
				if ( 'message_start' === $type && isset( $event['message']['usage']['input_tokens'] ) ) {
					$usage['in'] = (int) $event['message']['usage']['input_tokens'];

					return;
				}

				if ( 'message_delta' === $type && isset( $event['usage']['output_tokens'] ) ) {
					$usage['out'] = (int) $event['usage']['output_tokens'];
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
		unset( $texts, $options );

		return new WP_Error(
			'nili_no_embeddings',
			__( 'This AI provider does not offer embeddings, so Nili uses keyword search over your catalogue instead.', 'nili-ai-shopping-assistant' )
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array
	 */
	protected function auth_headers() {
		return array(
			'x-api-key'         => $this->api_key,
			'anthropic-version' => self::API_VERSION,
		);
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
	private function chat_payload( $system, array $messages, array $options, $stream ) {
		$payload = array(
			'model'       => $this->pick_model( $options, empty( $options['vision'] ) ? 'chat' : 'vision' ),
			'max_tokens'  => isset( $options['max_tokens'] ) ? (int) $options['max_tokens'] : 800,
			'temperature' => isset( $options['temperature'] ) ? (float) $options['temperature'] : 0.2,
			'messages'    => $this->shape_messages( $messages ),
		);

		if ( '' !== (string) $system ) {
			$payload['system'] = (string) $system;
		}

		if ( $stream ) {
			$payload['stream'] = true;
		}

		return $payload;
	}

	/**
	 * Convert canonical turns into Anthropic's message format.
	 *
	 * @param array $messages Turns.
	 * @return array
	 */
	private function shape_messages( array $messages ) {
		$out = array();

		foreach ( $messages as $message ) {
			$role   = isset( $message['role'] ) && 'assistant' === $message['role'] ? 'assistant' : 'user';
			$text   = isset( $message['content'] ) ? (string) $message['content'] : '';
			$images = isset( $message['images'] ) && is_array( $message['images'] ) ? $message['images'] : array();

			if ( ! $images ) {
				$out[] = array(
					'role'    => $role,
					'content' => $text,
				);
				continue;
			}

			$parts = array();

			// Claude attends to images more reliably when they precede the text.
			foreach ( $images as $image ) {
				if ( empty( $image['data'] ) || empty( $image['mime'] ) ) {
					continue;
				}

				$parts[] = array(
					'type'   => 'image',
					'source' => array(
						'type'       => 'base64',
						'media_type' => $image['mime'],
						'data'       => $image['data'],
					),
				);
			}

			$parts[] = array(
				'type' => 'text',
				'text' => $text,
			);

			$out[] = array(
				'role'    => $role,
				'content' => $parts,
			);
		}

		return $out;
	}
}
