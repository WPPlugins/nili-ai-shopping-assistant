<?php
/**
 * Passing a shopper to a person.
 *
 * This is not the support form. That one carries a merchant's problem to us;
 * this one carries a shopper's question to the merchant. They look similar and
 * are opposites: different sender, different recipient, different urgency, and
 * only one of them ever contains a customer's email address.
 *
 * The trigger is retrieval confidence, decided in Retriever::grounded() before
 * the model writes a word. Reading the finished answer for phrases like "I
 * could not find anything" was the old approach and it only worked in English,
 * only until the model rephrased, and never for a cached reply.
 *
 * @package Nili
 */

namespace Nili;

defined( 'ABSPATH' ) || exit;

/**
 * Takes an unanswered question and gets it to the shop's inbox.
 */
class Handoff {

	/**
	 * Whether the assistant may offer a person at all.
	 *
	 * Requires an address as well as the switch. An offer to pass a question
	 * along that has nowhere to go is worse than no offer: the shopper waits
	 * for a reply that was never going to come.
	 *
	 * @return bool
	 */
	public static function available() {
		// The merchant's own switch, plus somewhere for the question to go. A
		// handover runs on this site and costs the service nothing, so it is
		// free: the only controls are the ones the merchant sets.
		return (bool) Settings::get( 'handoff_enabled' ) && '' !== self::recipient();
	}

	/**
	 * Where a handed-over question goes.
	 *
	 * Falls back to the site's own admin address, so a merchant who switches
	 * this on without filling anything in still receives their customers.
	 *
	 * @return string
	 */
	public static function recipient() {
		$to = sanitize_email( (string) Settings::get( 'handoff_email' ) );

		if ( '' === $to ) {
			$to = sanitize_email( (string) get_option( 'admin_email' ) );
		}

		return is_email( $to ) ? $to : '';
	}

	/**
	 * Send one shopper's question to the shop.
	 *
	 * @param array $payload question, reply_to, note, page_url, session_id.
	 * @return true|\WP_Error
	 */
	public static function send( array $payload ) {
		if ( ! self::available() ) {
			return new \WP_Error(
				'nili_handoff_off',
				__( 'This shop is not taking questions by email right now.', 'nili-ai-shopping-assistant' ),
				array( 'status' => 400 )
			);
		}

		$question = trim( wp_strip_all_tags( (string) ( $payload['question'] ?? '' ) ) );

		if ( '' === $question ) {
			return new \WP_Error(
				'nili_handoff_empty',
				__( 'There is no question to pass on.', 'nili-ai-shopping-assistant' ),
				array( 'status' => 400 )
			);
		}

		/*
		 * The shopper's address is optional and never required to send.
		 *
		 * Plenty of people will want the shop to see the question without
		 * handing over a way to be contacted, and refusing them would mean the
		 * merchant never learns what was asked. An invalid address is dropped
		 * rather than rejected, for the same reason.
		 */
		$reply_to = sanitize_email( (string) ( $payload['reply_to'] ?? '' ) );
		$reply_to = is_email( $reply_to ) ? $reply_to : '';

		$note = mb_substr( trim( wp_strip_all_tags( (string) ( $payload['note'] ?? '' ) ) ), 0, 1000 );
		$page = esc_url_raw( (string) ( $payload['page_url'] ?? '' ) );

		$lines = array(
			__( 'Someone asked your shop assistant a question it could not answer.', 'nili-ai-shopping-assistant' ),
			'',
			__( 'They asked:', 'nili-ai-shopping-assistant' ),
			$question,
		);

		if ( '' !== $note ) {
			$lines[] = '';
			$lines[] = __( 'They added:', 'nili-ai-shopping-assistant' );
			$lines[] = $note;
		}

		if ( '' !== $page ) {
			$lines[] = '';
			$lines[] = __( 'They were on:', 'nili-ai-shopping-assistant' );
			$lines[] = $page;
		}

		$lines[] = '';
		$lines[] = '' !== $reply_to
			? sprintf( /* translators: %s: an email address. */ __( 'Reply to them at: %s', 'nili-ai-shopping-assistant' ), $reply_to )
			: __( 'They did not leave an address, so there is no way to reply, but the question is still worth knowing about.', 'nili-ai-shopping-assistant' );

		$headers = array( 'Content-Type: text/plain; charset=UTF-8' );

		if ( '' !== $reply_to ) {
			// Reply-To rather than From: forging the sender is how a shop's mail
			// ends up in a spam folder, and this has to arrive.
			$headers[] = 'Reply-To: ' . $reply_to;
		}

		$sent = wp_mail(
			self::recipient(),
			sprintf(
				/* translators: %s: the shop name. */
				__( 'A question your assistant could not answer, %s', 'nili-ai-shopping-assistant' ),
				wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES )
			),
			implode( "\n", $lines ),
			$headers
		);

		if ( ! $sent ) {
			Logger::error( 'Handoff email could not be sent.' );

			return new \WP_Error(
				'nili_handoff_failed',
				__( 'That could not be sent just now. Please try again shortly.', 'nili-ai-shopping-assistant' ),
				array( 'status' => 500 )
			);
		}

		Activity::record( 'handoff' );

		return true;
	}
}
