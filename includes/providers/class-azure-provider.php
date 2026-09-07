<?php
/**
 * Azure OpenAI adapter.
 *
 * @package Nili
 */

namespace Nili\Providers;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Azure speaks the OpenAI wire format but routes by deployment name and
 * authenticates with a different header, so only those pieces are overridden.
 */
class Azure_Provider extends Openai_Provider {

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function id() {
		return 'azure';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function label() {
		return __( 'Azure OpenAI', 'nili-ai-shopping-assistant' );
	}

	/**
	 * On Azure the model is fixed by the deployment, so these are only used as
	 * display hints when a deployment name has not been entered yet.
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
	 * {@inheritDoc}
	 *
	 * @return true|WP_Error
	 */
	public function validate_credentials() {
		if ( '' === $this->endpoint() ) {
			return new WP_Error(
				'nili_azure_endpoint',
				__( 'Enter the Azure OpenAI endpoint URL before connecting.', 'nili-ai-shopping-assistant' )
			);
		}

		if ( '' === $this->deployment( 'chat' ) ) {
			return new WP_Error(
				'nili_azure_deployment',
				__( 'Enter the name of the chat deployment before connecting.', 'nili-ai-shopping-assistant' )
			);
		}

		return parent::validate_credentials();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array $options Call options.
	 * @return string
	 */
	protected function chat_url( array $options ) {
		unset( $options );

		return sprintf(
			'%s/openai/deployments/%s/chat/completions?api-version=%s',
			$this->endpoint(),
			rawurlencode( $this->deployment( 'chat' ) ),
			rawurlencode( $this->api_version() )
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array $options Call options.
	 * @return string
	 */
	protected function embed_url( array $options ) {
		unset( $options );

		return sprintf(
			'%s/openai/deployments/%s/embeddings?api-version=%s',
			$this->endpoint(),
			rawurlencode( $this->deployment( 'embed' ) ),
			rawurlencode( $this->api_version() )
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array
	 */
	protected function auth_headers() {
		return array( 'api-key' => $this->api_key );
	}

	/**
	 * {@inheritDoc}
	 *
	 * Azure identifies a model by deployment name, which the customer chooses
	 * and which therefore says nothing about the model underneath, ours is
	 * called `store-embed`. The inherited check looks for a `text-embedding-3`
	 * prefix, never matches, and silently accepts full-width vectors: three
	 * times the storage per record, on the path most of our sites use.
	 *
	 * So the default is inverted here. Ask for the shortened vector unless the
	 * deployment name identifies a model that cannot produce one, and let
	 * `embed()` recover if the guess is wrong.
	 *
	 * @param string $model Ignored; Azure carries the deployment in the URL.
	 * @return int
	 */
	protected function embed_dimensions( $model ) {
		unset( $model );

		$deployment = strtolower( $this->deployment( 'embed' ) );

		// ada-002 predates the parameter and rejects it outright.
		if ( false !== strpos( $deployment, 'ada' ) ) {
			return 0;
		}

		return self::EMBED_DIMENSIONS;
	}

	/**
	 * Azure ignores the model field, but sending an empty one is rejected, so
	 * it is dropped entirely.
	 *
	 * @param string $system   System prompt.
	 * @param array  $messages Turns.
	 * @param array  $options  Call options.
	 * @param bool   $stream   Whether to request a stream.
	 * @return array
	 */
	protected function chat_payload( $system, array $messages, array $options, $stream ) {
		$payload = parent::chat_payload( $system, $messages, $options, $stream );
		unset( $payload['model'] );

		return $payload;
	}

	/**
	 * Normalised endpoint root without a trailing slash.
	 *
	 * @return string
	 */
	private function endpoint() {
		$endpoint = isset( $this->config['azure_endpoint'] ) ? (string) $this->config['azure_endpoint'] : '';

		return untrailingslashit( trim( $endpoint ) );
	}

	/**
	 * Deployment name for a call type.
	 *
	 * @param string $kind chat|embed.
	 * @return string
	 */
	private function deployment( $kind ) {
		$key = 'embed' === $kind ? 'azure_embed_deployment' : 'azure_chat_deployment';

		return isset( $this->config[ $key ] ) ? trim( (string) $this->config[ $key ] ) : '';
	}

	/**
	 * API version string.
	 *
	 * @return string
	 */
	private function api_version() {
		$version = isset( $this->config['azure_api_version'] ) ? trim( (string) $this->config['azure_api_version'] ) : '';

		return '' !== $version ? $version : '2024-10-21';
	}
}
