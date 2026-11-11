<?php
/**
 * Validates settings arriving from the admin screens.
 *
 * @package Nili
 */

namespace Nili;

use Nili\Chat\Prompt_Builder;
use Nili\Frontend\Consent;
use Nili\Security\Endpoint_Guard;

defined( 'ABSPATH' ) || exit;

/**
 * Whitelists and coerces every incoming setting.
 *
 * Nothing reaches the option row without passing through here, so a malformed
 * or hostile POST cannot introduce a key the rest of the plugin does not expect.
 */
class Settings_Sanitiser {

	/**
	 * Sanitise a partial settings payload.
	 *
	 * @param array $incoming Raw values from the request.
	 * @return array Clean values, limited to recognised keys.
	 */
	public static function apply( array $incoming ) {
		$clean = array();

		foreach ( $incoming as $key => $value ) {
			switch ( $key ) {
				/*
				 * assistant_name is deliberately absent, so it falls through to default and
				 * is dropped. Taking the field off the screen is not the same as refusing
				 * the value: the settings route accepts whatever it is sent.
				 */

				case 'welcome_message':
				case 'launcher_label':
					$clean[ $key ] = mb_substr( sanitize_text_field( (string) $value ), 0, 200 );
					break;

				case 'custom_instructions':
					$clean[ $key ] = mb_substr( sanitize_textarea_field( (string) $value ), 0, 2000 );
					break;

				case 'tone':
					$tones         = array_keys( Prompt_Builder::tones() );
					$clean[ $key ] = in_array( $value, $tones, true ) ? $value : 'friendly';
					break;

				case 'accent_color':
					$colour        = sanitize_hex_color( (string) $value );
					$clean[ $key ] = $colour ? $colour : '#6366f1';
					break;

				case 'position':
					$clean[ $key ] = in_array( $value, array( 'bottom-right', 'bottom-left', 'bottom-center' ), true )
						? $value
						: 'bottom-right';
					break;

				case 'color_scheme':
					$clean[ $key ] = in_array( $value, array( 'auto', 'light', 'dark' ), true ) ? $value : 'auto';
					break;

				case 'widget_skin':
					$clean[ $key ] = array_key_exists( $value, Settings::skins() ) ? $value : 'glass';
					break;

				case 'launcher_style':
					// 'dots' was the old fallback and is no longer offered, so a
					// rejected value used to land on a style the chooser cannot
					// even show.
					$clean[ $key ] = array_key_exists( $value, Settings::launchers() ) ? $value : 'bubble';
					break;

				case 'visibility':
					$clean[ $key ] = in_array( $value, array( 'everyone', 'admins' ), true ) ? $value : 'everyone';
					break;

				case 'daily_cap_mode':
					$clean[ $key ] = in_array( $value, array( 'auto', 'custom' ), true ) ? $value : 'auto';
					break;

				case 'page_scope':
					$clean[ $key ] = in_array( $value, array( 'all', 'products', 'selected' ), true ) ? $value : 'all';
					break;

				case 'cookie_style':
					$clean[ $key ] = array_key_exists( $value, Consent::styles() ) ? $value : 'bar';
					break;

				case 'cookie_theme':
					$clean[ $key ] = array_key_exists( $value, Consent::themes() ) ? $value : 'dark';
					break;

				case 'cookie_categories':
					// Only categories we actually know how to ask about, or the
					// notice renders a checkbox with nothing behind it.
					$clean[ $key ] = array_values(
						array_intersect(
							array_map( 'sanitize_key', (array) $value ),
							array_keys( Consent::categories() )
						)
					);
					break;

				case 'cookie_message':
					$clean[ $key ] = sanitize_text_field( (string) $value );
					break;

				case 'cookie_policy_url':
					$clean[ $key ] = esc_url_raw( (string) $value );
					break;

				case 'refresh_schedule':
					$clean[ $key ] = in_array( $value, array( 'off', 'hourly', 'twicedaily', 'daily', 'weekly' ), true )
						? $value
						: 'daily';
					break;

				case 'handoff_email':
					// An empty string is meaningful: it is how the offer is
					// switched off without clearing the rest of the setup.
					$clean[ $key ] = sanitize_email( (string) $value );
					break;

				case 'handoff_prompt':
					$clean[ $key ] = mb_substr( sanitize_text_field( (string) $value ), 0, 200 );
					break;

				case 'privacy_url':
					$clean[ $key ] = esc_url_raw( (string) $value );
					break;

				case 'cloud_url':
					$url = Endpoint_Guard::clean( $value );
					if ( '' !== $url ) {
						$clean[ $key ] = $url;
					}
					break;

				case 'suggestions':
					$clean[ $key ] = self::suggestions( $value );
					break;

				case 'launcher_questions':
					$clean[ $key ] = array_slice( self::suggestions( $value ), 0, 4 );
					break;

				case 'scoped_pages':
					$clean[ $key ] = array_values(
						array_unique(
							array_filter( array_map( 'absint', (array) $value ) )
						)
					);
					break;

				case 'show_badge':
				case 'vision_enabled':
				case 'consent_required':
				case 'kill_switch':
				case 'index_products':
				case 'index_pages':
				case 'index_posts':
				case 'cookie_banner':
				case 'cookie_show_reject':
				case 'cookie_blocking':
				case 'cookie_consent_mode':
				case 'cookie_log_consent':
				case 'cookie_eu_only':
				case 'cookie_us_optout':
				case 'cookie_gpc':
				case 'cookie_reopen':
				case 'cookie_reload':
				case 'handoff_enabled':
				case 'ability_basket':
				case 'ability_orders_customers':
				case 'ability_orders_guests':
				case 'ability_purchase_help':
				case 'ability_suggest':
				case 'ability_suggest_category':
				case 'ability_compare':
				case 'ability_guided_finder':
				case 'ability_back_in_stock':
				case 'ability_returns':
				case 'alerts_enabled':
					$clean[ $key ] = (bool) rest_sanitize_boolean( $value );
					break;

				case 'cookie_days':
				case 'cookie_reject_days':
					$clean[ $key ] = max( 1, min( 395, (int) $value ) );
					break;

				case 'rate_limit_messages':
					$clean[ $key ] = max( 0, min( 500, (int) $value ) );
					break;

				case 'rate_limit_window':
					$clean[ $key ] = max( 30, min( 3600, (int) $value ) );
					break;

				case 'feedback_retention_days':
					// 0 means keep indefinitely; the cap stops a typo becoming
					// a de facto forever.
					$clean[ $key ] = max( 0, min( 3650, (int) $value ) );
					break;

				case 'daily_cap':
					$clean[ $key ] = max( 0, min( 100000, (int) $value ) );
					break;

				case 'max_context_chunks':
					$clean[ $key ] = max( 1, min( 20, (int) $value ) );
					break;

				case 'chat_model':
				case 'embed_model':
				case 'vision_model':
					$clean[ $key ] = mb_substr( sanitize_text_field( (string) $value ), 0, 100 );
					break;

				default:
					// Unrecognised keys, including api_key, which only the
					// connect route may write, are dropped silently.
					break;
			}
		}

		return $clean;
	}

	/**
	 * Clean the suggestion chip list.
	 *
	 * @param mixed $value Raw value.
	 * @return array<string>
	 */
	private static function suggestions( $value ) {
		if ( is_string( $value ) ) {
			$value = preg_split( '/\r\n|\r|\n/', $value );
		}

		$out = array();

		foreach ( (array) $value as $item ) {
			if ( ! is_scalar( $item ) ) {
				continue;
			}

			$item = trim( sanitize_text_field( (string) $item ) );

			if ( '' !== $item ) {
				$out[] = mb_substr( $item, 0, 80 );
			}

			if ( count( $out ) >= 6 ) {
				break;
			}
		}

		return $out;
	}
}
