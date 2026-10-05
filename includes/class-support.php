<?php
/**
 * Getting hold of us when something is wrong.
 *
 * A store owner with a broken assistant has a bad hour ahead of them: find the
 * plugin's support page, work out which of several products it is, describe a
 * problem in a language they do not speak, and then answer three rounds of
 * "which version are you on?" before anyone looks at it. Most of them will not
 * do that. They will switch the plugin off, and we will never learn why.
 *
 * So the form is here, inside the plugin, and it already knows the answers to
 * the questions we would otherwise have to ask.
 *
 * @package Nili
 */

namespace Nili;

use Nili\Knowledge\Vector_Store;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Collects a support request and sends it to us.
 */
class Support {

	/**
	 * How urgent this is, in the owner's words rather than ours.
	 *
	 * Deliberately about consequences, not severity levels. Nobody outside a
	 * support desk knows whether their problem is a "P2", but everyone knows
	 * whether their shop is broken.
	 *
	 * @return array<string,string>
	 */
	public static function urgencies() {
		return array(
			'broken'   => __( 'My shop or the assistant is broken right now', 'nili-ai-shopping-assistant' ),
			'problem'  => __( 'Something is not working properly', 'nili-ai-shopping-assistant' ),
			'question' => __( 'I have a question', 'nili-ai-shopping-assistant' ),
			'idea'     => __( 'I have an idea or a request', 'nili-ai-shopping-assistant' ),
		);
	}

	/**
	 * What we would otherwise have to ask for.
	 *
	 * Everything here is about the installation, never about the shop's
	 * visitors or its trade: versions, which service is configured, how much
	 * has been read, and the plugin's own recent errors. No customer data, no
	 * order data, no conversations, and no credential, see the redaction in
	 * Logger, and note that api_key and cloud_token are simply never read here.
	 *
	 * @return array<string,mixed>
	 */
	public static function diagnostics() {
		global $wp_version;

		$theme = wp_get_theme();

		return array(
			'plugin'      => NILI_VERSION,
			'wordpress'   => (string) $wp_version,
			'php'         => PHP_VERSION,
			'woocommerce' => defined( 'WC_VERSION' ) ? WC_VERSION : '',
			'theme'       => $theme ? $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ) : '',
			'provider'    => (string) Settings::get( 'provider' ),
			'known'       => (int) Vector_Store::count(),
			'multisite'   => is_multisite(),
			'https'       => is_ssl(),
			'locale'      => get_locale(),
			// The last few plugin errors, which is usually the whole answer.
			'recent'      => array_slice( (array) Logger::recent(), -8 ),
		);
	}

	/**
	 * Send a request to us.
	 *
	 * @param array $request Subject, message, urgency, reply-to address, and
	 *                       whether diagnostics may be attached.
	 * @return array|WP_Error Reference for the owner to quote back.
	 */
	public static function send( array $request ) {
		$subject = trim( (string) ( $request['subject'] ?? '' ) );
		$message = trim( (string) ( $request['message'] ?? '' ) );
		$urgency = (string) ( $request['urgency'] ?? 'question' );
		$email    = trim( (string) ( $request['email'] ?? '' ) );

		if ( '' === $message ) {
			return new WP_Error(
				'nili_support_empty',
				__( 'Please describe what is happening, so we know what to look at.', 'nili-ai-shopping-assistant' ),
				array( 'status' => 400 )
			);
		}

		if ( ! is_email( $email ) ) {
			return new WP_Error(
				'nili_support_email',
				__( 'Please give us an email address we can reply to.', 'nili-ai-shopping-assistant' ),
				array( 'status' => 400 )
			);
		}

		if ( ! array_key_exists( $urgency, self::urgencies() ) ) {
			$urgency = 'question';
		}

		$payload = array(
			'subject'   => $subject ? mb_substr( $subject, 0, 200 ) : mb_substr( $message, 0, 60 ),
			'message'   => mb_substr( $message, 0, 5000 ),
			'urgency'   => $urgency,
			'email'     => $email,
			'site_url'  => home_url(),
			'site_name' => get_bloginfo( 'name' ),
		);

		/*
		 * Diagnostics are opt-out rather than silent. They contain nothing
		 * sensitive, but sending anything about someone's site without saying
		 * so is the kind of thing that gets a plugin written about.
		 */
		if ( ! empty( $request['diagnostics'] ) ) {
			$payload['diagnostics'] = self::diagnostics();
		}

		$response = wp_safe_remote_post(
			self::endpoint(),
			array(
				'timeout' => 20,
				'headers' => array_merge(
					array( 'Content-Type' => 'application/json' ),
					self::auth()
				),
				'body'    => wp_json_encode( $payload ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'nili_support_unreachable',
				__( 'We could not reach Nili support just now. Please check your connection and try again.', 'nili-ai-shopping-assistant' ),
				array( 'status' => 502 )
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( $code < 200 || $code >= 300 ) {
			return new WP_Error(
				'nili_support_failed',
				isset( $body['message'] ) ? (string) $body['message'] : __( 'We could not send that just now. Please try again in a moment.', 'nili-ai-shopping-assistant' ),
				array( 'status' => 502 )
			);
		}

		return array(
			'reference' => isset( $body['reference'] ) ? (string) $body['reference'] : '',
			'message'   => __( 'Thank you, we have it. We will reply to the address you gave.', 'nili-ai-shopping-assistant' ),
		);
	}

	/**
	 * Where support requests go.
	 *
	 * @return string
	 */
	private static function endpoint() {
		$base = untrailingslashit( trim( (string) Settings::get( 'cloud_url' ) ) );

		return ( $base ? $base : 'https://api.nili.chat/v1' ) . '/support';
	}

	/**
	 * Identify the site if it has a token, but do not require one.
	 *
	 * A site whose connection is broken is precisely the site most likely to
	 * need support, so the form has to work without a working connection.
	 *
	 * @return array<string,string>
	 */
	private static function auth() {
		$token = (string) Settings::get( 'cloud_token' );

		return $token ? array( 'Authorization' => 'Bearer ' . $token ) : array();
	}
}
