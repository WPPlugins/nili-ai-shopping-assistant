<?php
/**
 * Short-lived per-visitor conversation memory.
 *
 * @package Nili
 */

namespace Nili\Chat;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps recent turns server-side, keyed by a session id from the widget.
 *
 * History is deliberately not accepted from the browser. Trusting the client
 * with it would let anyone forge assistant turns to talk the model out of its
 * grounding rules, and would let a crafted request inflate the prompt, and the
 * store owner's bill, without limit.
 */
class Conversation {

	const TTL       = 1800;
	const MAX_TURNS = 8;

	/**
	 * Session identifier.
	 *
	 * @var string
	 */
	private $session_id;

	/**
	 * Constructor.
	 *
	 * @param string $session_id Client-supplied session id.
	 */
	public function __construct( $session_id ) {
		$this->session_id = self::sanitise_id( $session_id );
	}

	/**
	 * Reduce a client value to a safe cache key component.
	 *
	 * @param string $session_id Raw value.
	 * @return string
	 */
	public static function sanitise_id( $session_id ) {
		$clean = preg_replace( '/[^a-zA-Z0-9]/', '', (string) $session_id );

		return substr( (string) $clean, 0, 32 );
	}

	/**
	 * Whether this conversation has a usable id.
	 *
	 * @return bool
	 */
	public function is_valid() {
		return strlen( $this->session_id ) >= 8;
	}

	/**
	 * The session id.
	 *
	 * @return string
	 */
	public function id() {
		return $this->session_id;
	}

	/**
	 * Read stored turns.
	 *
	 * @return array
	 */
	public function turns() {
		if ( ! $this->is_valid() ) {
			return array();
		}

		$stored = get_transient( $this->key() );

		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Append a turn and trim to the retained window.
	 *
	 * @param string $role    user|assistant.
	 * @param string $content Message text.
	 * @return void
	 */
	public function add( $role, $content ) {
		if ( ! $this->is_valid() ) {
			return;
		}

		$content = trim( (string) $content );
		if ( '' === $content ) {
			return;
		}

		$turns   = $this->turns();
		$turns[] = array(
			'role'    => 'assistant' === $role ? 'assistant' : 'user',
			// Stored turns are context, not display; a hard cap keeps one long
			// paste from dominating every later prompt.
			'content' => mb_substr( $content, 0, 4000 ),
		);

		if ( count( $turns ) > self::MAX_TURNS ) {
			$turns = array_slice( $turns, -self::MAX_TURNS );
		}

		set_transient( $this->key(), $turns, self::TTL );
	}

	/**
	 * Transient key.
	 *
	 * @return string
	 */
	private function key() {
		$scope = is_user_logged_in() ? 'u' . get_current_user_id() : 'c' . \Nili\Security\Rate_Limiter::client_hash();

		return 'nili_chat_' . substr( hash( 'sha256', $this->session_id . '|' . $scope ), 0, 40 );
	}
}
