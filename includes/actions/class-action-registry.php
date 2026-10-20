<?php
/**
 * Actions the assistant may ask the site to perform.
 *
 * @package Nili
 */

namespace Nili\Actions;

use Nili\Logger;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The boundary between what the model suggests and what the site does.
 *
 * Three rules, and they are the whole design:
 *
 * 1. The model never acts. It names an action and supplies arguments; this
 *    class decides whether that action runs. A model persuaded by injected
 *    text can ask for anything it likes and still be refused.
 *
 * 2. Identity is never an argument. Every action derives the customer from the
 *    WordPress session on the server. The chat session id is client-supplied,
 *    scopes conversation memory only, and must never scope data.
 *
 * 3. Arguments are validated against a declared schema before the handler is
 *    reached, so a handler never sees a value it did not ask for.
 */
class Action_Registry {

	/**
	 * Registered actions, keyed by name.
	 *
	 * @var array<string,array>
	 */
	private static $actions = array();

	/**
	 * Register an action.
	 *
	 * @param string $name    Machine name the model uses.
	 * @param array  $spec    description, args, requires_login, mutates, handler.
	 * @return void
	 */
	public static function register( $name, array $spec ) {
		self::$actions[ $name ] = wp_parse_args(
			$spec,
			array(
				'description'    => '',
				'args'           => array(),
				'requires_login' => true,
				'mutates'        => false,
				'handler'        => null,
				'when'           => null,
			)
		);
	}

	/**
	 * Actions available to the current visitor, as the model should see them.
	 *
	 * An action the visitor cannot use is not described to the model at all.
	 * Describing it and refusing later teaches the assistant to promise things
	 * it cannot deliver, which reads to a shopper as the assistant being broken.
	 *
	 * @return array<string,array>
	 */
	public static function available() {
		$available = array();

		foreach ( self::$actions as $name => $spec ) {
			if ( $spec['requires_login'] && ! is_user_logged_in() ) {
				continue;
			}

			if ( is_callable( $spec['when'] ) && ! call_user_func( $spec['when'] ) ) {
				continue;
			}

			$available[ $name ] = array(
				'description' => $spec['description'],
				'args'        => $spec['args'],
			);
		}

		return $available;
	}

	/**
	 * Run an action the model asked for.
	 *
	 * @param string $name Action name as named by the model.
	 * @param array  $args Arguments as supplied by the model. Untrusted.
	 * @return array|WP_Error Result for the model to describe, or an error.
	 */
	public static function run( $name, array $args = array() ) {
		$name = (string) $name;

		if ( ! isset( self::$actions[ $name ] ) ) {
			// Models invent plausible-sounding action names. That is not an
			// attack, but it is not something to execute either.
			return new WP_Error( 'nili_unknown_action', __( 'That is not something I can do here.', 'nili-ai-shopping-assistant' ) );
		}

		$spec = self::$actions[ $name ];

		/*
		 * The capability check happens here, on every call, and reads the
		 * session rather than the arguments. If this were inside the handler it
		 * would be one forgotten line away from being absent.
		 */
		if ( $spec['requires_login'] && ! is_user_logged_in() ) {
			Logger::error(
				'An action needing a signed-in customer was requested by a guest.',
				array( 'action' => $name )
			);

			return new WP_Error(
				'nili_not_signed_in',
				__( 'You will need to sign in before I can look that up.', 'nili-ai-shopping-assistant' )
			);
		}

		$clean = self::validate( $spec['args'], $args );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}

		if ( ! is_callable( $spec['handler'] ) ) {
			return new WP_Error( 'nili_action_broken', __( 'I could not complete that just now.', 'nili-ai-shopping-assistant' ) );
		}

		return call_user_func( $spec['handler'], $clean );
	}

	/**
	 * Coerce and check the model's arguments against the declared schema.
	 *
	 * Anything not declared is dropped rather than passed through. A model that
	 * has read a hostile product description may add arguments a handler never
	 * expected, and "unused" is only safe until someone adds a use.
	 *
	 * @param array $schema Declared arguments.
	 * @param array $args   Supplied arguments.
	 * @return array|WP_Error
	 */
	private static function validate( array $schema, array $args ) {
		$clean = array();

		foreach ( $schema as $key => $rule ) {
			$rule     = wp_parse_args( $rule, array( 'type' => 'string', 'required' => false ) );
			$supplied = $args[ $key ] ?? null;

			if ( null === $supplied || '' === $supplied ) {
				if ( $rule['required'] ) {
					return new WP_Error(
						'nili_missing_arg',
						__( 'I need a little more detail before I can do that.', 'nili-ai-shopping-assistant' )
					);
				}

				continue;
			}

			switch ( $rule['type'] ) {
				case 'int':
					$clean[ $key ] = (int) $supplied;
					break;

				case 'bool':
					$clean[ $key ] = (bool) $supplied;
					break;

				case 'float':
					// Prices arrive as "80", "$80", "80.00" or "eighty",
					// only the first three are usable, and a stray currency
					// symbol should not make the whole filter vanish.
					$clean[ $key ] = (float) preg_replace( '/[^0-9.\-]/', '', (string) $supplied );
					break;

				default:
					$clean[ $key ] = sanitize_text_field( (string) $supplied );
					break;
			}
		}

		return $clean;
	}

	/** Forget every registration. Tests only. */
	public static function reset() {
		self::$actions = array();
	}
}
