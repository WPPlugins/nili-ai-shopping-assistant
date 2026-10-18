<?php
/**
 * Cookie consent for the whole shop.
 *
 * Nili already asks a visitor's permission before it stores anything of theirs,
 * but a shop needs one notice covering everything it runs, not a separate one
 * per plugin. Requiring a second plugin for that means a second banner, a second
 * design, and two answers to the same question.
 *
 * What this does and does not do is worth being exact about, because consent
 * tooling is often sold as more than it is. It presents the choice, records it,
 * and makes it readable from both PHP and JavaScript so that anything which
 * ought to wait can wait. It does not go hunting through a theme for third-party
 * scripts and rewrite them, a plugin that silently disables a shop's analytics
 * or its advertising pixels would be worse than the problem. Gating those is
 * done deliberately, with `Consent::allows()` or the `nili_consent` JS event.
 *
 * @package Nili
 */

namespace Nili\Frontend;

use Nili\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the consent notice and records the answer.
 */
class Consent {

	/**
	 * Where the answer is kept.
	 *
	 * A cookie rather than local storage, because PHP has to be able to read it
	 * on the next request. A decision only the browser can see cannot stop a
	 * script being printed into the page in the first place.
	 */
	const COOKIE = 'nili_consent';

	/**
	 * Bumped when the categories change.
	 *
	 * An answer given to a different question is not an answer. Adding a
	 * category has to ask again rather than assume the old yes covers it.
	 */
	const VERSION = 1;

	/**
	 * How long an answer stands before being asked again.
	 */
	const LIFETIME_DAYS = 180;

	/**
	 * Hook into the front end.
	 */
	const REGIONS = array( 'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR', 'HU', 'IS', 'IE', 'IT', 'LV', 'LI', 'LT', 'LU', 'MT', 'NL', 'NO', 'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE', 'GB', 'CH' );

	public function __construct() {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'wp_footer', array( $this, 'render' ), 5 );
		add_action( 'wp_head', array( $this, 'consent_defaults' ), 1 );
		add_filter( 'wp_consent_api_registered_' . NILI_BASENAME, array( $this, 'registered' ) );
		add_filter( 'wp_get_consent_type', array( $this, 'consent_type' ) );
	}

	public function registered( $registered ) {
		return self::is_enabled() ? true : $registered;
	}

	public function consent_type( $type ) {
		return self::is_enabled() ? 'optin' : $type;
	}

	public function consent_defaults() {
		if ( is_admin() || ! self::is_enabled() || ! Settings::get( 'cookie_consent_mode' ) ) {
			return;
		}

		$config = array(
			'cookie'  => self::COOKIE,
			'version' => self::VERSION,
			'europe'  => (bool) Settings::get( 'cookie_eu_only' ),
			'regions' => self::REGIONS,
		);

		$script = '(function(c){window.dataLayer=window.dataLayer||[];window.gtag=window.gtag||function(){window.dataLayer.push(arguments);};var a=null;try{var m=document.cookie.match(new RegExp("(?:^|; )"+c.cookie+"=([^;]*)"));if(m){var p=JSON.parse(decodeURIComponent(m[1]));if(p&&String(p.v)===String(c.version)){a=p;}}}catch(e){}function g(k){return a&&a[k]?"granted":"denied";}var d={analytics_storage:g("analytics"),ad_storage:g("marketing"),ad_user_data:g("marketing"),ad_personalization:g("marketing"),functionality_storage:"granted",security_storage:"granted",wait_for_update:500};if(c.europe&&!a){window.gtag("consent","default",{analytics_storage:"granted",ad_storage:"granted",ad_user_data:"granted",ad_personalization:"granted",functionality_storage:"granted",security_storage:"granted"});d.region=c.regions;}window.gtag("consent","default",d);window.gtag("set","ads_data_redaction",true);})(' . wp_json_encode( $config ) . ');';

		wp_print_inline_script_tag( $script, array( 'id' => 'nili-consent-mode' ) );
	}

	/**
	 * The categories a shopper is asked about.
	 *
	 * Essentials is not among them: it covers what the shop cannot work
	 * without, and offering a choice that is not a choice, a checkbox that
	 * cannot be unticked, wastes the one moment of attention the notice gets.
	 * It is stated as always on instead.
	 *
	 * @return array<string,array{label:string,note:string}>
	 */
	public static function categories() {
		return array(
			'marketing' => array(
				'label' => __( 'Marketing', 'nili-ai-shopping-assistant' ),
				'note'  => __( 'Used for targeted advertising', 'nili-ai-shopping-assistant' ),
			),
			'analytics' => array(
				'label' => __( 'Analytics', 'nili-ai-shopping-assistant' ),
				'note'  => __( 'Measures usage and improves your experience', 'nili-ai-shopping-assistant' ),
			),
		);
	}

	/**
	 * The banner shapes on offer.
	 *
	 * @return array<string,array{label:string,note:string}>
	 */
	public static function styles() {
		return array(
			'bar'    => array(
				'label' => __( 'Slim bar', 'nili-ai-shopping-assistant' ),
				'note'  => __( 'A single line across the foot of the page. The least intrusive.', 'nili-ai-shopping-assistant' ),
			),
			'card'   => array(
				'label' => __( 'Corner card', 'nili-ai-shopping-assistant' ),
				'note'  => __( 'A small panel in the corner, out of the way of your content.', 'nili-ai-shopping-assistant' ),
			),
			'modal'  => array(
				'label' => __( 'Centred dialog', 'nili-ai-shopping-assistant' ),
				'note'  => __( 'Sits over the page and asks before anything else. The most explicit.', 'nili-ai-shopping-assistant' ),
			),
			'banner' => array(
				'label' => __( 'Full-width banner', 'nili-ai-shopping-assistant' ),
				'note'  => __( 'A solid band across the foot, with room for longer wording.', 'nili-ai-shopping-assistant' ),
			),
		);
	}

	/**
	 * Whether this preview is specifically previewing the cookie notice.
	 *
	 * The widget appearance preview and the cookie preview load the same shop in
	 * the same kind of frame, so they are told apart by a flag the cookie preview
	 * carries and the widget one does not. Without it the notice forces itself
	 * open over the widget preview and hides the very button and panel that
	 * preview exists to show.
	 *
	 * @return bool
	 */
	public static function is_cookie_preview() {
		// is_preview() has already checked the capability and the nonce.
		return Widget_Loader::is_preview() && ! empty( $_GET['cookie_preview'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Whether the notice should run at all.
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		/*
		 * A cookie preview shows the notice whether or not it is switched on, so
		 * the owner can decide what it should look like first. Every other preview
		 * is the widget appearance preview, and the notice stays out of its way so
		 * the button and panel styles are visible.
		 */
		if ( Widget_Loader::is_preview() ) {
			return self::is_cookie_preview();
		}

		return (bool) Settings::get( 'cookie_banner' );
	}

	/**
	 * The shape to draw, letting a preview try one without saving it.
	 *
	 * @return string
	 */
	private static function style() {
		if ( Widget_Loader::is_preview() && isset( $_GET['cookie_style'] ) ) {
			$style = sanitize_key( wp_unslash( $_GET['cookie_style'] ) );

			if ( array_key_exists( $style, self::styles() ) ) {
				return $style;
			}
		}

		return (string) Settings::get( 'cookie_style' );
	}

	/**
	 * The visual themes the notice can wear, distinct from where it sits.
	 *
	 * Placement (styles()) decides where the notice appears; this decides how it
	 * looks there, so any theme works with any placement.
	 *
	 * @return array<string,array>
	 */
	public static function themes() {
		return array(
			'dark'  => array(
				'label' => __( 'Dark', 'nili-ai-shopping-assistant' ),
				'note'  => __( 'A dark card that reads as chrome over any page. The default.', 'nili-ai-shopping-assistant' ),
			),
			'light' => array(
				'label' => __( 'Light', 'nili-ai-shopping-assistant' ),
				'note'  => __( 'A clean, bright card with a hairline border. Best on light shops.', 'nili-ai-shopping-assistant' ),
			),
			'glass' => array(
				'label' => __( 'Glass', 'nili-ai-shopping-assistant' ),
				'note'  => __( 'Frosted and translucent, to match the glass widget.', 'nili-ai-shopping-assistant' ),
			),
		);
	}

	/**
	 * The theme to draw, letting a cookie preview try one without saving it.
	 *
	 * @return string
	 */
	private static function theme() {
		if ( self::is_cookie_preview() && isset( $_GET['cookie_theme'] ) ) {
			$theme = sanitize_key( wp_unslash( $_GET['cookie_theme'] ) );

			if ( array_key_exists( $theme, self::themes() ) ) {
				return $theme;
			}
		}

		$stored = (string) Settings::get( 'cookie_theme' );

		return array_key_exists( $stored, self::themes() ) ? $stored : 'dark';
	}

	/**
	 * What this visitor has agreed to.
	 *
	 * An unanswered notice is not consent. Everything optional is false until
	 * somebody says otherwise, which is the only default that is lawful in the
	 * places that care and polite everywhere else.
	 *
	 * @return array<string,bool>
	 */
	public static function choice() {
		$given = array();

		foreach ( array_keys( self::categories() ) as $name ) {
			$given[ $name ] = false;
		}

		if ( empty( $_COOKIE[ self::COOKIE ] ) ) {
			return $given;
		}

		$raw = json_decode( sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ), true );

		if ( ! is_array( $raw ) || (int) ( $raw['v'] ?? 0 ) !== self::VERSION ) {
			// Asked under different terms, so it does not carry over.
			return $given;
		}

		foreach ( $given as $name => $unused ) {
			$given[ $name ] = ! empty( $raw[ $name ] );
		}

		return $given;
	}

	/**
	 * Whether a visitor has agreed to one kind of cookie.
	 *
	 * The check a theme or another plugin makes before printing a tag:
	 *
	 *     if ( Nili\Frontend\Consent::allows( 'analytics' ) ) { ... }
	 *
	 * Returns true when the notice is switched off, so wrapping a script in
	 * this never silently breaks a shop that is not using the banner.
	 *
	 * @param string $category Category name.
	 * @return bool
	 */
	public static function allows( $category ) {
		if ( ! self::is_enabled() ) {
			return true;
		}

		$choice = self::choice();

		return ! empty( $choice[ $category ] );
	}

	/**
	 * Whether this visitor has answered at all.
	 *
	 * @return bool
	 */
	public static function has_answered() {
		if ( empty( $_COOKIE[ self::COOKIE ] ) ) {
			return false;
		}

		$raw = json_decode( sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ), true );

		return is_array( $raw ) && (int) ( $raw['v'] ?? 0 ) === self::VERSION;
	}

	/**
	 * Load the notice's assets.
	 *
	 * @return void
	 */
	public function enqueue() {
		if ( ! self::is_enabled() || is_admin() ) {
			return;
		}

		wp_enqueue_style(
			'nili-consent',
			NILI_URL . 'assets/css/consent.css',
			array(),
			nili_asset_version( 'assets/css/consent.css' )
		);

		wp_enqueue_script(
			'nili-consent',
			NILI_URL . 'assets/js/consent.js',
			array(),
			nili_asset_version( 'assets/js/consent.js' ),
			true
		);

		wp_localize_script( 'nili-consent', 'niliConsent', $this->config() );
	}

	/**
	 * Values the notice needs in the browser.
	 *
	 * @return array
	 */
	private function config() {
		$chosen = (array) Settings::get( 'cookie_categories' );
		$offer  = array();

		foreach ( self::categories() as $name => $meta ) {
			if ( in_array( $name, $chosen, true ) ) {
				$offer[] = array(
					'name'  => $name,
					'label' => $meta['label'],
					'note'  => $meta['note'],
				);
			}
		}

		/*
		 * The detail behind each category. "Analytics" is not informed consent: a
		 * visitor needs to know it means Google Analytics, that it sets _ga for two
		 * years, and what that cookie is for.
		 */
		$detail = array();

		foreach ( Consent_Services::all() as $id => $service ) {
			$detail[ $service['category'] ][] = array(
				'id'       => $id,
				'name'     => $service['name'],
				'provider' => $service['provider'],
				'url'      => $service['url'],
				'about'    => $service['about'],
				'cookies'  => array_values( (array) $service['cookies'] ),
			);
		}

		return array(
			'cookie'     => self::COOKIE,
			'services'   => $detail,
			'blocking'   => (bool) Settings::get( 'cookie_blocking' ),
			'consentMode' => (bool) Settings::get( 'cookie_consent_mode' ),
			// Where to post proof of the answer, and whether to bother.
			'logUrl'     => Consent_Log::is_enabled()
				? esc_url_raw( rest_url( 'nili/v1/consent' ) )
				: '',
			/*
			 * Only show the notice where it is required, if the shop asks for that.
			 * Decided in the browser from the time zone rather than the IP: a cached
			 * page cannot carry a per-visitor decision. Less precise than geolocation,
			 * and anything it cannot place is shown the notice.
			 */
			'onlyEurope' => (bool) Settings::get( 'cookie_eu_only' ),
			// Linked inside the shadow root, which cannot see the page's own
			// stylesheets.
			'cssUrl'     => esc_url_raw( NILI_URL . 'assets/css/consent.css?v=' . nili_asset_version( 'assets/css/consent.css' ) ),
			'version'    => self::VERSION,
			'days'       => self::LIFETIME_DAYS,
			'style'      => self::style(),
			'theme'      => self::theme(),
			/*
			 * A cookie preview shows the notice even to someone who answered months
			 * ago, or the owner sees an empty page and cannot tell whether it is
			 * broken. The widget appearance preview does not force it open.
			 */
			'forceOpen'  => self::is_cookie_preview(),
			'message'    => self::message(),
			'policyUrl'  => (string) Settings::get( 'cookie_policy_url' ),
			'categories' => $offer,
			/*
			 * Whether the optional categories start ticked in the preferences panel.
			 * 
			 * Ticked-by-default is an opt-out model. That is the shop owner's call and
			 * is common on US-facing sites, but under GDPR it is not valid consent, and
			 * pre-ticked boxes were rejected by the CJEU in Planet49. Nothing loads
			 * until write() records an answer, so this governs the starting position of
			 * the checkboxes, not tracking that has already happened. Filterable.
			 */
			'defaultOn'  => (bool) apply_filters( 'nili_consent_default_on', false ),
			'showReject' => (bool) Settings::get( 'cookie_show_reject' ),
			'accent'     => (string) Settings::get( 'accent_color' ),
			'answered'   => self::has_answered(),
			'strings'    => array(
				'policy'     => __( 'cookie policy', 'nili-ai-shopping-assistant' ),
				'accept'     => __( 'Accept', 'nili-ai-shopping-assistant' ),
				'reject'     => __( 'Reject', 'nili-ai-shopping-assistant' ),
				'manage'     => __( 'Manage preferences', 'nili-ai-shopping-assistant' ),
				'title'      => __( 'Manage Consent Preferences', 'nili-ai-shopping-assistant' ),
				'essentials' => __( 'Essentials', 'nili-ai-shopping-assistant' ),
				'always'     => __( 'Always active', 'nili-ai-shopping-assistant' ),
				'essential'  => __( 'Necessary for the site to function. Always on.', 'nili-ai-shopping-assistant' ),
				'save'       => __( 'Save', 'nili-ai-shopping-assistant' ),
				'acceptAll'  => __( 'Accept all', 'nili-ai-shopping-assistant' ),
				'provider'   => __( 'Provider', 'nili-ai-shopping-assistant' ),
				'stores'     => __( 'What it stores', 'nili-ai-shopping-assistant' ),
				'colName'    => __( 'Name', 'nili-ai-shopping-assistant' ),
				'colPurpose' => __( 'Purpose', 'nili-ai-shopping-assistant' ),
				'colKeeps'   => __( 'Kept for', 'nili-ai-shopping-assistant' ),
				'nothing'    => __( 'Stores nothing itself.', 'nili-ai-shopping-assistant' ),
				'details'    => __( 'Details', 'nili-ai-shopping-assistant' ),
				'close'      => __( 'Close', 'nili-ai-shopping-assistant' ),
			),
		);
	}

	/**
	 * The sentence shown in the notice.
	 *
	 * @return string
	 */
	public static function message() {
		$custom = trim( (string) Settings::get( 'cookie_message' ) );

		if ( '' !== $custom ) {
			return $custom;
		}

		return sprintf(
			/* translators: %s: the shop's name. */
			__( 'By using %s, you accept our', 'nili-ai-shopping-assistant' ),
			get_bloginfo( 'name' )
		);
	}

	/**
	 * Somewhere for the notice to render into.
	 *
	 * The markup is built in the browser rather than printed here, because a
	 * page cache would otherwise store one visitor's answered-or-not state and
	 * serve it to everyone, showing the notice to people who have already
	 * dealt with it, and hiding it from people who have not.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! self::is_enabled() || is_admin() ) {
			return;
		}

		echo '<div data-nili-consent-root></div>';
	}
}
