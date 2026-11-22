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
	 * @return string
	 */
	public function add( $role, $content, $consent_for = 0, $consent_key = '' ) {
		if ( ! $this->is_valid() ) {
			return '';
		}

		$content = trim( (string) $content );
		if ( '' === $content ) {
			return '';
		}

		$turns   = $this->turns();
		$turns[] = array(
			'role'    => 'assistant' === $role ? 'assistant' : 'user',
			// Stored turns are context, not display; a hard cap keeps one long
			// paste from dominating every later prompt.
			'content' => mb_substr( $content, 0, 4000 ),
		);

		$id = '';

		if ( 'assistant' === $role ) {
			$id = bin2hex( random_bytes( 8 ) );

			$turns[ count( $turns ) - 1 ]['id'] = $id;
		}

		if ( 'assistant' === $role && (int) $consent_for > 0 ) {
			$turns[ count( $turns ) - 1 ]['consent_for'] = (int) $consent_for;
			$turns[ count( $turns ) - 1 ]['consent_key'] = (string) $consent_key;
		}

		if ( count( $turns ) > self::MAX_TURNS ) {
			$turns = array_slice( $turns, -self::MAX_TURNS );
		}

		set_transient( $this->key(), $turns, self::TTL );

		return $id;
	}

	public function rated( $answer_id ) {
		$answer_id = (string) $answer_id;

		if ( ! preg_match( '/^[a-f0-9]{16}$/', $answer_id ) ) {
			return null;
		}

		$turns = array_values( $this->turns() );

		foreach ( $turns as $i => $turn ) {
			if ( 'assistant' !== ( $turn['role'] ?? '' ) || ! is_string( $turn['id'] ?? null ) || ! hash_equals( $turn['id'], $answer_id ) ) {
				continue;
			}

			$before = $turns[ $i - 1 ] ?? array();

			return array(
				'question' => 'user' === ( $before['role'] ?? '' ) ? (string) ( $before['content'] ?? '' ) : '',
				'answer'   => (string) ( $turn['content'] ?? '' ),
			);
		}

		return null;
	}

	/**
	 * @param string $session_id   Session.
	 * @param int    $user_id      Account, or 0 for a guest.
	 * @param string $visitor_hash Hashed address of a guest.
	 * @return void
	 */
	public static function forget( $session_id, $user_id, $visitor_hash ) {
		delete_transient( self::cache_key( self::sanitise_id( $session_id ), $user_id ? 'u' . (int) $user_id : 'c' . $visitor_hash ) );
	}

	/**
	 * @param string $session_id Clean session id.
	 * @param string $scope      Whose memory this is.
	 * @return string
	 */
	private static function cache_key( $session_id, $scope ) {
		return 'nili_chat_' . substr( hash( 'sha256', $session_id . '|' . $scope ), 0, 40 );
	}

	/**
	 * Transient key.
	 *
	 * @return string
	 */
	private function key() {
		return self::cache_key( $this->session_id, is_user_logged_in() ? 'u' . get_current_user_id() : 'c' . \Nili\Security\Rate_Limiter::client_hash() );
	}
}
