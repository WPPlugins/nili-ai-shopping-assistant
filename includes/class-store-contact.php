<?php
/**
 * @package Nili
 */

namespace Nili;

defined( 'ABSPATH' ) || exit;

class Store_Contact {

	const CACHE = 'nili_store_contact';

	const SLUGS = array( 'contact', 'contact-us', 'contactus', 'contact-me', 'get-in-touch', 'contacto', 'contactanos', 'contactenos', 'contato', 'fale-conosco', 'contactez-nous', 'nous-contacter', 'kontakt', 'kontaktieren-sie-uns', 'contatti', 'contattaci', 'contatto', 'contacteer-ons', 'neem-contact-op' );

	public static function email() {
		$email = function_exists( 'get_option' ) ? trim( (string) get_option( 'woocommerce_email_from_address', '' ) ) : '';

		if ( '' === $email || preg_match( '/^(no-?reply|do-?not-?reply|wordpress|mailer-daemon)@/i', $email ) || ! function_exists( 'is_email' ) || ! is_email( $email ) ) {
			return '';
		}

		return strtolower( $email );
	}

	public static function page() {
		$cached = function_exists( 'get_transient' ) ? get_transient( self::CACHE ) : false;

		if ( is_array( $cached ) && isset( $cached['page'] ) ) {
			return (string) $cached['page'];
		}

		$url = self::find_page();

		if ( function_exists( 'set_transient' ) ) {
			set_transient( self::CACHE, array( 'page' => $url ), 6 * HOUR_IN_SECONDS );
		}

		return $url;
	}

	public static function forget() {
		if ( function_exists( 'delete_transient' ) ) {
			delete_transient( self::CACHE );
		}
	}

	private static function find_page() {
		if ( ! function_exists( 'get_page_by_path' ) || ! function_exists( 'get_permalink' ) ) {
			return '';
		}

		foreach ( self::SLUGS as $slug ) {
			$page = get_page_by_path( $slug );

			if ( $page && 'publish' === $page->post_status && '' === (string) $page->post_password ) {
				return (string) get_permalink( $page );
			}
		}

		return '';
	}

	public static function shop_name() {
		$name = function_exists( 'get_bloginfo' ) ? html_entity_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ) : '';

		return '' !== trim( $name ) ? trim( $name ) : __( 'the shop', 'nili-ai-shopping-assistant' );
	}

	public static function sentence( $email = null, $page = null, $shop = null ) {
		$email = null === $email ? self::email() : (string) $email;
		$page  = null === $page ? self::page() : (string) $page;
		$shop  = null === $shop ? self::shop_name() : (string) $shop;

		if ( '' !== $email && '' !== $page ) {
			/* translators: 1: the shop name, 2: an email address, 3: a link to the shop's contact page. */
			return sprintf( __( 'You can reach %1$s at %2$s or through its [contact page](%3$s).', 'nili-ai-shopping-assistant' ), $shop, $email, $page );
		}

		if ( '' !== $email ) {
			/* translators: 1: the shop name, 2: an email address. */
			return sprintf( __( 'You can reach %1$s at %2$s.', 'nili-ai-shopping-assistant' ), $shop, $email );
		}

		if ( '' !== $page ) {
			/* translators: 1: the shop name, 2: a link to the shop's contact page. */
			return sprintf( __( 'You can reach %1$s through its [contact page](%2$s).', 'nili-ai-shopping-assistant' ), $shop, $page );
		}

		/* translators: %s: the shop name. */
		return sprintf( __( 'Please contact %s directly.', 'nili-ai-shopping-assistant' ), $shop );
	}

	public static function prompt_detail( $email = null, $page = null ) {
		$email = null === $email ? self::email() : (string) $email;
		$page  = null === $page ? self::page() : (string) $page;
		$parts = array();

		if ( '' !== $email ) {
			$parts[] = 'email ' . $email;
		}

		if ( '' !== $page ) {
			$parts[] = 'contact page ' . $page;
		}

		return $parts ? ' (' . implode( ', ', $parts ) . ')' : ', using contact details from STORE KNOWLEDGE if there are any';
	}
}
