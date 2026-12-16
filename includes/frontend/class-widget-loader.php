<?php
/**
 * Decides when the widget loads and hands it its configuration.
 *
 * @package Nili
 */

namespace Nili\Frontend;

use Nili\Chat\Answer_Formatter;
use Nili\Interactions;
use Nili\Providers\Provider_Factory;
use Nili\Rest\Rest_Router;
use Nili\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Front-end bootstrap.
 */
class Widget_Loader {

	/**
	 * Nonce action for the owner's own preview of the widget.
	 */
	const PREVIEW_ACTION = 'nili_preview';

	/**
	 * Hook into the front end.
	 */
	public function __construct() {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'wp_footer', array( $this, 'link_order' ) );
	}

	/**
	 * @return void
	 */
	public function link_order() {
		if ( ! function_exists( 'is_order_received_page' ) || ! is_order_received_page() || ! Interactions::enabled() || Consent::refused( 'analytics' ) ) {
			return;
		}

		$order_id = absint( get_query_var( 'order-received' ) );

		if ( ! $order_id ) {
			return;
		}

		wp_print_inline_script_tag(
			sprintf(
				'(function(u,o,v){try{var p=(sessionStorage.getItem("niliSession")||"").split("."),k=new URLSearchParams(location.search).get("key");if(p[0]&&k&&(!p[1]||p[1]===v)){fetch(u,{method:"POST",credentials:"omit",keepalive:true,headers:{"Content-Type":"application/json"},body:JSON.stringify({session_id:p[0],order_id:o,key:k})}).catch(function(){})}}catch(e){}})(%s,%d,%s);',
				wp_json_encode( esc_url_raw( rest_url( Rest_Router::NAMESPACE_V1 . '/attribute' ) ) ),
				$order_id,
				wp_json_encode( self::viewer() )
			)
		);
	}

	/**
	 * @return string Stands for the logged-in user, or empty for a guest.
	 */
	private static function counts_reach() {
		return ! self::is_preview() && ! current_user_can( 'manage_options' ) && ! current_user_can( 'manage_woocommerce' );
	}

	private static function viewer() {
		return is_user_logged_in() ? substr( wp_hash( 'nili-viewer|' . get_current_user_id() ), 0, 16 ) : '';
	}

	/**
	 * Enqueue the widget where it should appear.
	 *
	 * @return void
	 */
	public function enqueue() {
		if ( ! $this->should_display() ) {
			return;
		}

		// Not enqueued as a page stylesheet: the widget renders in a shadow root, so
		// the CSS is injected there instead. That keeps theme styles from reaching
		// in and ours from leaking out.
		$script = nili_asset( 'assets/js/widget.js' );

		wp_enqueue_script(
			'nili-widget',
			NILI_URL . $script,
			array(),
			nili_asset_version( $script ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

		wp_localize_script( 'nili-widget', 'niliConfig', $this->config() );
	}

	/**
	 * Whether this request is the owner previewing their own assistant.
	 *
	 * Two independent conditions, because this bypasses every rule about who
	 * may see the widget and where. The capability check is the one that
	 * matters: without it, a link would be enough to force the assistant onto
	 * pages a store had deliberately kept it off. The nonce stops a preview
	 * being triggered by a link someone else wrote.
	 *
	 * @return bool
	 */
	public static function is_preview() {
		if ( empty( $_GET['nili_preview'] ) ) {
			return false;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return false;
		}

		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';

		return (bool) wp_verify_nonce( $nonce, self::PREVIEW_ACTION );
	}

	/**
	 * Appearance values the preview may override without saving.
	 *
	 * Confined to what the eye can see. Every one is checked against the same
	 * list the settings screen offers, so a hand-edited preview link cannot put
	 * an unknown value in front of the browser, and nothing here can reach the
	 * shop itself, these apply only on a preview request.
	 *
	 * @return array
	 */
	private static function preview_overrides() {
		if ( ! self::is_preview() ) {
			return array();
		}

		$out = array();

		$skin = isset( $_GET['skin'] ) ? sanitize_key( wp_unslash( $_GET['skin'] ) ) : '';
		if ( array_key_exists( $skin, Settings::skins() ) ) {
			$out['widget_skin'] = $skin;
		}

		$launcher = isset( $_GET['launcher'] ) ? sanitize_key( wp_unslash( $_GET['launcher'] ) ) : '';
		if ( array_key_exists( $launcher, Settings::launchers() ) ) {
			$out['launcher_style'] = $launcher;
		}

		$accent = isset( $_GET['accent'] ) ? sanitize_hex_color( '#' . ltrim( sanitize_text_field( wp_unslash( $_GET['accent'] ) ), '#' ) ) : '';
		if ( $accent ) {
			$out['accent_color'] = $accent;
		}

		$position = isset( $_GET['position'] ) ? sanitize_key( wp_unslash( $_GET['position'] ) ) : '';
		if ( in_array( $position, array( 'bottom-right', 'bottom-left', 'bottom-center' ), true ) ) {
			$out['position'] = $position;
		}

		$scheme = isset( $_GET['scheme'] ) ? sanitize_key( wp_unslash( $_GET['scheme'] ) ) : '';
		if ( in_array( $scheme, array( 'auto', 'light', 'dark' ), true ) ) {
			$out['color_scheme'] = $scheme;
		}

		return $out;
	}

	/**
	 * Read a setting, letting a preview request override the display ones.
	 *
	 * @param string $key Setting name.
	 * @return mixed
	 */
	private static function look( $key ) {
		$overrides = self::preview_overrides();

		return array_key_exists( $key, $overrides ) ? $overrides[ $key ] : Settings::get( $key );
	}

	/**
	 * Whether the widget belongs on the current request.
	 *
	 * @return bool
	 */
	private function should_display() {
		if ( is_admin() || is_feed() || is_embed() ) {
			return false;
		}

		if ( ! Settings::is_ready() ) {
			return false;
		}

		/*
		 * Preview overrides everything below it. The owner is looking at their own
		 * shop to decide how the assistant should look, so the switches that hide
		 * it from shoppers must not hide it from them here.
		 */
		if ( self::is_preview() ) {
			return true;
		}

		if ( Settings::get( 'kill_switch' ) ) {
			return false;
		}

		if ( 'admins' === Settings::get( 'visibility' ) && ! current_user_can( 'manage_options' ) ) {
			return false;
		}

		$scope = Settings::get( 'page_scope' );

		if ( 'products' === $scope ) {
			$is_product = function_exists( 'is_product' ) && ( is_product() || is_shop() || is_product_category() || is_product_tag() );

			if ( ! $is_product ) {
				return false;
			}
		}

		if ( 'selected' === $scope ) {
			$allowed = array_map( 'absint', (array) Settings::get( 'scoped_pages' ) );

			if ( ! $allowed || is_404() || ! in_array( (int) get_queried_object_id(), $allowed, true ) ) {
				return false;
			}
		}

		/**
		 * Filter whether the assistant renders on this request.
		 *
		 * @param bool $display Current decision.
		 */
		return (bool) apply_filters( 'nili_display_widget', true );
	}

	/**
	 * Configuration handed to the browser.
	 *
	 * Carries no credential of any kind: the widget only ever talks to this
	 * site, and this site holds the provider key.
	 *
	 * @return array
	 */
	private static function css_url( $relative ) {
		$file = nili_asset( $relative );

		return esc_url_raw( NILI_URL . $file . '?v=' . nili_asset_version( $file ) );
	}

	public static function skin_css_url( $skin ) {
		$skin = sanitize_key( $skin );

		if ( ! in_array( $skin, array( 'quiet', 'halo' ), true ) ) {
			return '';
		}

		$base = nili_asset( 'assets/css/widget.css' );

		if ( 'assets/css/widget.css' === $base || ! is_readable( NILI_DIR . 'assets/css/widget-' . $skin . '.min.css' ) ) {
			return '';
		}

		return self::css_url( 'assets/css/widget-' . $skin . '.css' );
	}

	private function config() {
		$provider = Provider_Factory::described();

		return array(
			'restUrl'     => esc_url_raw( rest_url( Rest_Router::NAMESPACE_V1 ) ),
			'cssUrl'      => self::css_url( 'assets/css/widget.css' ),
			'skinCssUrl'  => self::skin_css_url( (string) self::look( 'widget_skin' ) ),
			// Printed for the first request; the widget refreshes it from the
			// session route when a cached page hands it a stale one.
			'nonce'       => wp_create_nonce( 'wp_rest' ),
			'imageHosts'  => Answer_Formatter::image_hosts(),
			'name'        => Settings::get( 'assistant_name' ),
			/*
			 * "Talk to Nili" rather than "Nili" alone: the header should invite rather
			 * than label. A store that renames the assistant gets its own name here;
			 * the badge is what carries ours.
			 */
			/* translators: %s: the assistant's name, e.g. Nili. */
			'title'       => sprintf( __( 'Talk to %s', 'nili-ai-shopping-assistant' ), Settings::get( 'assistant_name' ) ),
			'welcome'     => Settings::welcome_message(),
			'launcher'    => Settings::get( 'launcher_label' ),
			'accent'      => self::look( 'accent_color' ),
			/*
			 * Halo is a bar across the foot of the page, so a corner position is not a
			 * preference it can honour. Centring is forced rather than duplicated in
			 * CSS, which reuses the bottom-center rules and their mobile case.
			 */
			'position'    => 'halo' === self::look( 'widget_skin' )
				? 'bottom-center'
				: self::look( 'position' ),
			'scheme'      => self::look( 'color_scheme' ),
			'skin'        => self::look( 'widget_skin' ),
			/*
			 * Halo comes with the bar for the same reason: an orb floating above a strip
			 * is two widgets, and the bar is the only launcher carrying the cycling
			 * suggested questions.
			 */
			'launcherStyle' => 'halo' === self::look( 'widget_skin' )
				? 'bar'
				: self::look( 'launcher_style' ),
			'suggestions' => array_values( (array) Settings::get( 'suggestions' ) ),
			'launcherQuestions' => array_values( (array) Settings::get( 'launcher_questions' ) ),
			'proactive'   => (bool) Settings::get( 'proactive_enabled' ),
			'proactiveDelay' => max( 3, (int) Settings::get( 'proactive_delay' ) ),
			'proactiveText'  => (string) Settings::get( 'proactive_message' ),
			'vision'      => (bool) Settings::get( 'vision_enabled' ) && $provider->supports_vision(),
			'consent'     => (bool) Settings::get( 'consent_required' ),
			/*
			 * Whether the widget may offer a person when nothing matched. A plain
			 * boolean; the address never reaches the browser, because the message is
			 * posted here and relayed server-side.
			 */
			'handoff'     => \Nili\Handoff::available(),
			'privacyUrl'  => Settings::get( 'privacy_url' ),
			// A free, user-controlled setting, on by default; the merchant can
			// switch it off under Appearance.
			'badge'       => \Nili\Plan::shows_badge(),
			/* The wordmark, so the badge shows the logotype rather than the word. */
			'badgeMark'   => esc_url_raw( NILI_URL . 'assets/img/nili-wordmark.svg' ),
			/*
			 * The bare address, deliberately. Campaign parameters would hang a string of
			 * gibberish off a link sitting on somebody else's shop. The referrer still
			 * says which shop sent them.
			 */
			'badgeUrl'    => 'https://nili.chat/',
			'pageUrl'     => esc_url_raw( $this->current_url() ),
			'viewer'      => self::viewer(),
			'preview'     => self::is_preview(),
			'reach'       => self::counts_reach() ? \Nili\Reach::SAMPLE : 0,
			'strings'     => $this->strings(),
		);
	}

	/**
	 * The URL of the current request, for the feedback log.
	 *
	 * @return string
	 */
	private function current_url() {
		$id = get_queried_object_id();

		if ( $id && is_singular() ) {
			return (string) get_permalink( $id );
		}

		return home_url( add_query_arg( array() ) );
	}

	/**
	 * Translatable interface strings.
	 *
	 * @return array<string,string>
	 */
	private function strings() {
		return array(
			'open'          => __( 'Open the assistant', 'nili-ai-shopping-assistant' ),
			'close'         => __( 'Close', 'nili-ai-shopping-assistant' ),
			'placeholder'   => class_exists( 'WooCommerce' ) ? __( 'Ask about our products…', 'nili-ai-shopping-assistant' ) : __( 'Ask me anything…', 'nili-ai-shopping-assistant' ),
			'askAnything'   => __( 'Ask me anything', 'nili-ai-shopping-assistant' ),
			'send'          => __( 'Send', 'nili-ai-shopping-assistant' ),
			'attach'        => __( 'Search with a photo', 'nili-ai-shopping-assistant' ),
			'removeImage'   => __( 'Remove photo', 'nili-ai-shopping-assistant' ),
			'thinking'      => __( 'Thinking…', 'nili-ai-shopping-assistant' ),
			'addToBasket'   => __( 'Add to basket', 'nili-ai-shopping-assistant' ),
			'adding'        => __( 'Adding…', 'nili-ai-shopping-assistant' ),
			'added'         => __( 'Added', 'nili-ai-shopping-assistant' ),
			'addFailed'     => __( 'Could not add it', 'nili-ai-shopping-assistant' ),
			'chooseOptions' => __( 'Choose options', 'nili-ai-shopping-assistant' ),
			'viewProduct'   => __( 'View', 'nili-ai-shopping-assistant' ),
			'viewBasket'    => __( 'View basket', 'nili-ai-shopping-assistant' ),
			'inStock'       => __( 'In stock', 'nili-ai-shopping-assistant' ),
			'outOfStock'    => __( 'Out of stock', 'nili-ai-shopping-assistant' ),
			'onBackorder'   => __( 'On backorder', 'nili-ai-shopping-assistant' ),
			'wasPrice'      => __( 'Original price', 'nili-ai-shopping-assistant' ),
			/*
			 * "Check important details" said the same thing twice. One short line under a
			 * composer is read; two are skimmed past.
			 */
			'disclaimer'    => __( 'AI can make mistakes.', 'nili-ai-shopping-assistant' ),
			'consentTitle'  => __( 'Before we start', 'nili-ai-shopping-assistant' ),
			'consentBody'   => __( 'Your messages are sent to an AI service to generate answers. Do not share payment details or passwords.', 'nili-ai-shopping-assistant' ),
			'consentAccept' => __( 'Start chatting', 'nili-ai-shopping-assistant' ),
			'privacyLink'   => __( 'Privacy policy', 'nili-ai-shopping-assistant' ),
			'helpful'       => __( 'This was helpful', 'nili-ai-shopping-assistant' ),
			'notHelpful'    => __( 'This was not helpful', 'nili-ai-shopping-assistant' ),
			'thanks'        => __( 'Thanks for the feedback.', 'nili-ai-shopping-assistant' ),
			'ratingFailed'  => __( 'Your rating was not saved. Please try again.', 'nili-ai-shopping-assistant' ),
			'error'         => __( 'Something went wrong. Please try again.', 'nili-ai-shopping-assistant' ),
			'offline'       => __( 'You appear to be offline.', 'nili-ai-shopping-assistant' ),
			'imageTooBig'   => __( 'That image is too large.', 'nili-ai-shopping-assistant' ),
			'imageType'     => __( 'Please choose a JPEG, PNG, WebP or GIF image.', 'nili-ai-shopping-assistant' ),
			'poweredBy'     => __( 'Powered by Nili', 'nili-ai-shopping-assistant' ),
			// Split from the name so the badge can set the words and the logotype
			// separately. poweredBy stays as the link's accessible label.
			'poweredByLead' => __( 'Powered by', 'nili-ai-shopping-assistant' ),
			'newChat'       => __( 'Start over', 'nili-ai-shopping-assistant' ),
			'proactive'     => __( 'Questions? I can help.', 'nili-ai-shopping-assistant' ),
			'handoffOffer'  => __( 'I could not find that in the shop. Would you like me to pass your question to the team?', 'nili-ai-shopping-assistant' ),
			'handoffYes'    => __( 'Yes, pass it on', 'nili-ai-shopping-assistant' ),
			'handoffEmail'  => __( 'Your email, if you would like a reply', 'nili-ai-shopping-assistant' ),
			'handoffNote'   => __( 'Anything else they should know? (optional)', 'nili-ai-shopping-assistant' ),
			'handoffSend'   => __( 'Send to the shop', 'nili-ai-shopping-assistant' ),
			'handoffSent'   => __( 'Sent. Someone will take a look.', 'nili-ai-shopping-assistant' ),
			'handoffFailed' => __( 'That could not be sent. Please try again shortly.', 'nili-ai-shopping-assistant' ),
		);
	}
}
