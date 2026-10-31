<?php
/**
 * Parses the marker a model emits when it wants something done.
 *
 * @package Nili
 */

namespace Nili\Actions;

defined( 'ABSPATH' ) || exit;

/**
 * A provider-agnostic way for the model to ask for an action.
 *
 * OpenAI, Azure, Anthropic and the hosted service each express tool calling
 * differently. Rather than maintain four schemas, the model is asked to open
 * its reply with a marker:
 *
 *     [[nili:look_up_order {"order_number":"1042"}]]
 *
 * Which mechanism carries the request has no bearing on safety: a native tool
 * call and this marker are both text the model produced, and Action_Registry
 * re-derives identity and re-checks permission either way.
 *
 * The marker must be the first thing in the reply. That is what lets the
 * streaming path hold back a few characters, decide, and then either run the
 * action or release them, so a shopper never sees internal syntax.
 */
class Action_Directive {

	/**
	 * Characters to hold before a decision can be made.
	 *
	 * Long enough to contain the opening marker, short enough that an ordinary
	 * answer is delayed imperceptibly.
	 */
	const PEEK = 10;

	/** The literal that opens a directive. */
	const OPEN = '[[nili:';

	const UNKNOWN = 'unknown';

	const ANSWERED = 'answered';

	/**
	 * Whether a buffer could still turn out to be a directive.
	 *
	 * Used while streaming: true means keep holding, false means release.
	 *
	 * @param string $buffer Text so far.
	 * @return bool
	 */
	public static function may_be_directive( $buffer ) {
		$buffer = ltrim( (string) $buffer );

		if ( '' === $buffer ) {
			return true;
		}

		$len = min( mb_strlen( $buffer ), mb_strlen( self::OPEN ) );

		return mb_substr( $buffer, 0, $len ) === mb_substr( self::OPEN, 0, $len );
	}

	/**
	 * Extract a directive from the start of a reply.
	 *
	 * @param string $text Model output.
	 * @return array|null name, args and the remaining text, or null.
	 */
	public static function says_unknown( $text ) {
		return (bool) preg_match( '/\[\[nili:\s*unknown\b/i', (string) $text );
	}

	public static function says_answered( $text ) {
		return (bool) preg_match( '/\[\[nili:\s*answered\b/i', (string) $text );
	}

	public static function strip( $text ) {
		$text = preg_replace( '/\[\[nili:[^\]]*\]\]/u', '', (string) $text );
		$text = preg_replace( '/\[\[nili:[^\]]*$/u', '', (string) $text );

		return trim( preg_replace( '/[ \t]{2,}/', ' ', (string) $text ) );
	}

	public static function filter_stream( &$hold, $chunk ) {
		$s   = $hold . $chunk;
		$out = '';

		for ( ;; ) {
			$at = strpos( $s, '[[' );

			if ( false === $at ) {
				if ( '[' === substr( $s, -1 ) ) {
					$out .= substr( $s, 0, -1 );
					$hold = '[';
				} else {
					$out .= $s;
					$hold = '';
				}

				return $out;
			}

			$out .= substr( $s, 0, $at );
			$rest = substr( $s, $at );

			if ( strlen( $rest ) < strlen( self::OPEN ) && 0 === strpos( self::OPEN, $rest ) ) {
				$hold = $rest;

				return $out;
			}

			if ( 0 !== strpos( $rest, self::OPEN ) ) {
				$out .= '[[';
				$s    = substr( $rest, 2 );
				continue;
			}

			$close = strpos( $rest, ']]' );

			if ( false === $close ) {
				$hold = strlen( $rest ) > 600 ? '' : $rest;

				return $out;
			}

			$s = substr( $rest, $close + 2 );
		}
	}

	public static function flush_stream( $hold ) {
		return 0 === strpos( (string) $hold, self::OPEN ) ? '' : (string) $hold;
	}

	public static function parse( $text ) {
		$text = ltrim( (string) $text );

		if ( 0 !== strpos( $text, self::OPEN ) ) {
			return null;
		}

		$close = strpos( $text, ']]' );
		if ( false === $close ) {
			return null;
		}

		$inner = trim( substr( $text, strlen( self::OPEN ), $close - strlen( self::OPEN ) ) );
		$rest  = trim( substr( $text, $close + 2 ) );

		// name, then optionally a JSON object.
		$brace = strpos( $inner, '{' );
		$name  = trim( false === $brace ? $inner : substr( $inner, 0, $brace ) );
		$args  = array();

		if ( false !== $brace ) {
			$decoded = json_decode( substr( $inner, $brace ), true );
			if ( is_array( $decoded ) ) {
				$args = $decoded;
			}
		}

		// A model asked for a name; whether it is real is the registry's call.
		$name = preg_replace( '/[^a-z0-9_]/', '', strtolower( $name ) );

		if ( '' === $name || self::UNKNOWN === $name || self::ANSWERED === $name ) {
			return null;
		}

		return array(
			'name' => $name,
			'args' => $args,
			'rest' => $rest,
		);
	}

	/**
	 * The instructions that teach the model to emit one.
	 *
	 * Returns an empty string when the visitor can use nothing, so a guest is
	 * never told about abilities that would be refused, an assistant that
	 * offers to check an order and then cannot reads as broken.
	 *
	 * @param array $actions Available actions from the registry.
	 * @return string
	 */
	public static function instructions( array $actions ) {
		if ( ! $actions ) {
			return '';
		}

		$lines = array(
			'ACTIONS:',
			'You can ask the shop to do a small number of things. To use one, make the FIRST characters of your reply a marker in exactly this form, with nothing before it:',
			'',
			'[[nili:action_name {"argument":"value"}]]',
			'',
			'Emit the marker alone and stop. Do not describe what you are about to do, do not guess the outcome, and do not invent an action that is not listed. You will be given the result and asked again, and that is when you answer the customer.',
			'',
			'Available:',
		);

		foreach ( $actions as $name => $spec ) {
			$args = array();
			foreach ( (array) ( $spec['args'] ?? array() ) as $key => $rule ) {
				$args[] = $key . ( ! empty( $rule['required'] ) ? ' (required)' : '' );
			}

			$lines[] = sprintf(
				'- %s, %s%s',
				$name,
				$spec['description'],
				$args ? ' Arguments: ' . implode( ', ', $args ) . '.' : ' No arguments.'
			);
		}

		return implode( "\n", $lines );
	}
}
