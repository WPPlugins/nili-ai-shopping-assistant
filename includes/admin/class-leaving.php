<?php
/**
 * @package Nili
 */

namespace Nili\Admin;

use Nili\Settings;

defined( 'ABSPATH' ) || exit;

class Leaving {

	const REASONS = array( 'setup', 'answers', 'price', 'other_plugin', 'temporary', 'not_needed', 'other' );

	public static function reasons() {
		return array(
			'setup'        => __( 'Setting it up was too hard', 'nili-ai-shopping-assistant' ),
			'answers'      => __( 'The answers were not good enough', 'nili-ai-shopping-assistant' ),
			'price'        => __( 'It costs too much', 'nili-ai-shopping-assistant' ),
			'other_plugin' => __( 'I found a different plugin', 'nili-ai-shopping-assistant' ),
			'temporary'    => __( 'Only for a while, I will be back', 'nili-ai-shopping-assistant' ),
			'not_needed'   => __( 'My store does not need it', 'nili-ai-shopping-assistant' ),
			'other'        => __( 'Something else', 'nili-ai-shopping-assistant' ),
		);
	}

	public static function enqueue() {
		$style  = nili_asset( 'assets/css/leaving.css' );
		$script = nili_asset( 'assets/js/leaving.js' );

		wp_enqueue_style( 'nili-leaving', NILI_URL . $style, array(), nili_asset_version( $style ) );
		wp_enqueue_script( 'nili-leaving', NILI_URL . $script, array(), nili_asset_version( $script ), true );
		wp_localize_script(
			'nili-leaving',
			'niliLeaving',
			array(
				'plugin'  => NILI_BASENAME,
				'restUrl' => esc_url_raw( rest_url( 'nili/v1/admin/leaving' ) ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'reasons' => self::reasons(),
				'strings' => array(
					'title'   => __( 'Before you go, what made you stop?', 'nili-ai-shopping-assistant' ),
					'note'    => __( 'Anything else we should know? (optional)', 'nili-ai-shopping-assistant' ),
					'privacy' => __( 'Sending shares only your answer, your note and the Nili version with the Nili team. Nothing about your store or your shoppers.', 'nili-ai-shopping-assistant' ),
					'send'    => __( 'Send and deactivate', 'nili-ai-shopping-assistant' ),
					'skip'    => __( 'Deactivate without sending', 'nili-ai-shopping-assistant' ),
					'cancel'  => __( 'Cancel', 'nili-ai-shopping-assistant' ),
				),
			)
		);
	}

	public static function clean( $reason, $note ) {
		$reason = sanitize_key( (string) $reason );

		if ( ! in_array( $reason, self::REASONS, true ) ) {
			return null;
		}

		return array(
			'reason' => $reason,
			'note'   => mb_substr( sanitize_textarea_field( (string) $note ), 0, 200 ),
		);
	}

	public static function stage() {
		$left = Admin::setup_left( Settings::is_ready(), Admin::store_read() );

		return '' === $left ? 'live' : ( 'connect' === $left ? 'not_connected' : 'not_read' );
	}

	public static function send( $reason, $note ) {
		$clean = self::clean( $reason, $note );

		if ( null === $clean ) {
			return false;
		}

		$base = untrailingslashit( trim( (string) Settings::get( 'cloud_url' ) ) );

		if ( '' === $base ) {
			$base = 'https://api.nili.chat/v1';
		}

		$response = wp_safe_remote_post(
			$base . '/leaving',
			array(
				'timeout' => 4,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode(
					array(
						'reason'  => $clean['reason'],
						'note'    => $clean['note'],
						'version' => NILI_VERSION,
						'stage'   => self::stage(),
					)
				),
			)
		);

		return ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response );
	}
}
