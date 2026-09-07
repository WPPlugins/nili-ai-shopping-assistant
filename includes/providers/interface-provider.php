<?php
/**
 * The one interface every AI backend is reached through.
 *
 * @package Nili
 */

namespace Nili\Providers;

defined( 'ABSPATH' ) || exit;

/**
 * Provider contract.
 *
 * Nothing outside includes/providers/ may reference a vendor by name; callers
 * resolve an implementation through Provider_Factory and talk to it here.
 */
interface Provider_Interface {

	/**
	 * Machine-readable provider id, e.g. "openai".
	 *
	 * @return string
	 */
	public function id();

	/**
	 * Human-readable provider name for the admin UI.
	 *
	 * @return string
	 */
	public function label();

	/**
	 * Model identifiers used when the admin has not chosen explicitly.
	 *
	 * @return array{chat:string,embed:string,vision:string}
	 */
	public function default_models();

	/**
	 * Whether this provider exposes an embeddings endpoint.
	 *
	 * Anthropic does not, so the retriever falls back to lexical-only search
	 * rather than leaving those stores ungrounded.
	 *
	 * @return bool
	 */
	public function supports_embeddings();

	/**
	 * Whether this provider can accept images in a chat turn.
	 *
	 * @return bool
	 */
	public function supports_vision();

	/**
	 * Confirm the stored credential works.
	 *
	 * @return true|\WP_Error
	 */
	public function validate_credentials();

	/**
	 * Single-shot completion.
	 *
	 * @param string $system   System prompt.
	 * @param array  $messages Ordered turns: array{role:string,content:mixed}.
	 * @param array  $options  max_tokens, temperature, model, images.
	 * @return array{text:string,usage:array}|\WP_Error
	 */
	public function generate_answer( $system, array $messages, array $options = array() );

	/**
	 * Streaming completion.
	 *
	 * @param string   $system   System prompt.
	 * @param array    $messages Ordered turns.
	 * @param array    $options  max_tokens, temperature, model, images.
	 * @param callable $on_delta Receives each text fragment as it arrives.
	 * @return array{text:string,usage:array}|\WP_Error
	 */
	public function stream_answer( $system, array $messages, array $options, callable $on_delta );

	/**
	 * Embed one or more strings.
	 *
	 * @param array $texts   List of strings.
	 * @param array $options model.
	 * @return array{vectors:array,usage:array}|\WP_Error
	 */
	public function embed( array $texts, array $options = array() );
}
