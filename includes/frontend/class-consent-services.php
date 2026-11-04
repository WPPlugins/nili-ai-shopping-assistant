<?php
/**
 * What a shop actually loads, and what each thing stores.
 *
 * A consent notice that lists categories is telling a visitor almost nothing.
 * "Analytics" is not informed consent; "Google Analytics sets _ga for two years
 * to tell one browser from another" is. That distinction is the whole reason
 * merchants end up installing a second plugin, so it belongs here.
 *
 * The registry is a starting point rather than the truth. Third parties change
 * their cookies, shops run services nobody has heard of, and a stale list is
 * worse than an honest short one, so everything here is filterable, and the
 * detector that uses it reports what it actually finds on the page rather than
 * what this file expects to find.
 *
 * @package Nili
 */

namespace Nili\Frontend;

defined( 'ABSPATH' ) || exit;

/**
 * The known services, their cookies, and how to spot them.
 */
class Consent_Services {

	const LOADER = '#createElement\s*\(|insertBefore\s*\(|appendChild\s*\(|\.src\s*=|document\.write|getScript\s*\(|importScripts|\bimport\s*\(|["\']script["\']\s*[,)]#i';

	/**
	 * @var array<string,array>
	 */
	private static $cache = array();

	/**
	 * Every service Nili can describe.
	 *
	 * `match` is a list of substrings looked for in script and iframe sources.
	 * Deliberately narrow: a pattern that catches too much would block a shop's
	 * own scripts, and a blocked checkout is a far worse outcome than an
	 * undeclared cookie.
	 *
	 * @return array<string,array>
	 */
	public static function all() {
		$cacheable = function_exists( 'did_action' ) && did_action( 'init' );
		$locale    = function_exists( 'determine_locale' ) ? determine_locale() : '';

		if ( $cacheable && isset( self::$cache[ $locale ] ) ) {
			return self::$cache[ $locale ];
		}

		$services = self::registry();

		/**
		 * Filter the services Nili knows how to describe and block.
		 *
		 * The registry will always be behind reality. A shop running something
		 * unusual, or a third party that has changed its cookies, is handled
		 * here rather than by waiting for a plugin update.
		 *
		 * @param array $services Service definitions keyed by id.
		 */
		$services = (array) apply_filters( 'nili_consent_services', $services );

		if ( $cacheable ) {
			self::$cache[ $locale ] = $services;
		}

		return $services;
	}

	/**
	 * @return void
	 */
	public static function flush() {
		self::$cache = array();
	}

	/**
	 * @return array<string,array>
	 */
	private static function registry() {
		return array(

			/*
			 * Nili's own storage, declared like anything else. None of it is optional:
			 * without the session id there is no conversation, so it sits under
			 * essential.
			 */
			'nili'       => array(
				'name'     => __( 'Nili assistant', 'nili-ai-shopping-assistant' ),
				'category' => 'essential',
				'provider' => __( 'This site', 'nili-ai-shopping-assistant' ),
				'url'      => '',
				'about'    => __( 'Remembers your conversation with the shopping assistant while you are on the site, and remembers your answer to this notice.', 'nili-ai-shopping-assistant' ),
				'match'    => array(),
				'cookies'  => array(
					array(
						'name'     => 'nili_consent',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Stores your answer to this cookie notice so you are not asked again.', 'nili-ai-shopping-assistant' ),
						/* translators: %d: number of days the answer is remembered. */
						'duration' => sprintf( __( '%d days', 'nili-ai-shopping-assistant' ), Consent::lifetime_days() ),
					),
					array(
						'name'     => 'niliSession',
						'kind'     => __( 'Session storage', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Identifies your conversation so the assistant can follow the thread, and links it to your order if you buy, unless you refused analytics. Replaced when you log in or out, and cleared when you close the tab.', 'nili-ai-shopping-assistant' ),
						'duration' => __( 'Until the tab closes', 'nili-ai-shopping-assistant' ),
					),
					array(
						'name'     => 'niliTranscript',
						'kind'     => __( 'Session storage', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Keeps your conversation on screen if you refresh or change page. Cleared when you close the tab, press Start over, or log out.', 'nili-ai-shopping-assistant' ),
						'duration' => __( 'Until the tab closes', 'nili-ai-shopping-assistant' ),
					),
					array(
						'name'     => 'niliNudge',
						'kind'     => __( 'Session storage', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Remembers that the assistant has already said hello, so it does not repeat itself.', 'nili-ai-shopping-assistant' ),
						'duration' => __( 'Until the tab closes', 'nili-ai-shopping-assistant' ),
					),
					array(
						'name'     => 'niliConsent',
						'kind'     => __( 'Local storage', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Remembers that you agreed before your first message, so the assistant does not ask twice.', 'nili-ai-shopping-assistant' ),
						'duration' => __( 'Until you clear your browser data', 'nili-ai-shopping-assistant' ),
					),
					array(
						'name'     => 'niliRegion',
						'kind'     => __( 'Session storage', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Remembers which country\'s privacy rules apply to your visit, so the shop does not have to check on every page.', 'nili-ai-shopping-assistant' ),
						'duration' => __( 'Until the tab closes', 'nili-ai-shopping-assistant' ),
					),
				),
			),

			'woocommerce' => array(
				'name'     => __( 'Shop and account', 'nili-ai-shopping-assistant' ),
				'category' => 'essential',
				'provider' => __( 'This site', 'nili-ai-shopping-assistant' ),
				'url'      => '',
				'about'    => __( 'Keeps your basket, your checkout and your login working.', 'nili-ai-shopping-assistant' ),
				'match'    => array(),
				'cookies'  => array(
					array(
						'name'     => 'woocommerce_cart_hash',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Tells the shop when your basket has changed.', 'nili-ai-shopping-assistant' ),
						'duration' => __( 'Session', 'nili-ai-shopping-assistant' ),
					),
					array(
						'name'     => 'woocommerce_items_in_cart',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Tells the shop that your basket has something in it.', 'nili-ai-shopping-assistant' ),
						'duration' => __( 'Session', 'nili-ai-shopping-assistant' ),
					),
					array(
						'name'     => 'wp_woocommerce_session_*',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Links you to your basket while you shop.', 'nili-ai-shopping-assistant' ),
						'duration' => __( '2 days', 'nili-ai-shopping-assistant' ),
					),
					array(
						'name'     => 'wc_fragments_*',
						'kind'     => __( 'Session storage', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Keeps the basket summary up to date without reloading the page.', 'nili-ai-shopping-assistant' ),
						'duration' => __( 'Until the tab closes', 'nili-ai-shopping-assistant' ),
					),
					array(
						'name'     => 'wordpress_logged_in_*',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Keeps you logged in to your account.', 'nili-ai-shopping-assistant' ),
						'duration' => __( 'Session', 'nili-ai-shopping-assistant' ),
					),
					array(
						'name'     => 'wordpress_sec_*',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Protects your account while you are logged in.', 'nili-ai-shopping-assistant' ),
						'duration' => __( 'Session', 'nili-ai-shopping-assistant' ),
					),
				),
			),

			'wc_order_attribution' => array(
				'name'     => __( 'Order source tracking', 'nili-ai-shopping-assistant' ),
				'category' => 'marketing',
				'provider' => __( 'This site', 'nili-ai-shopping-assistant' ),
				'url'      => '',
				'about'    => __( 'Tells the shop which advert or website led to an order.', 'nili-ai-shopping-assistant' ),
				'match'    => array( 'assets/js/sourcebuster/sourcebuster', 'assets/js/frontend/order-attribution' ),
				'cookies'  => array(
					array(
						'name'     => 'sbjs_*',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Records where your visit came from, so an order can be credited to it.', 'nili-ai-shopping-assistant' ),
						'duration' => __( 'Session', 'nili-ai-shopping-assistant' ),
					),
				),
			),

			'ga4'        => array(
				'name'     => __( 'Google Analytics', 'nili-ai-shopping-assistant' ),
				'category' => 'analytics',
				'provider' => 'Google',
				'url'      => 'https://policies.google.com/privacy',
				'about'    => __( 'Measures how visitors use the site, so the shop can see which pages work and which do not.', 'nili-ai-shopping-assistant' ),
				'match'    => array( 'googletagmanager.com/gtag/js', 'google-analytics.com/analytics.js', 'google-analytics.com/ga.js' ),
				'beacon'   => array( 'google-analytics.com/collect', 'google-analytics.com/g/collect' ),
				'cookies'  => array(
					array(
						'name'     => '_ga',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Tells one browser from another so returning visits are not counted twice.', 'nili-ai-shopping-assistant' ),
						'duration' => __( '2 years', 'nili-ai-shopping-assistant' ),
					),
					array(
						'name'     => '_ga_*',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Keeps the state of your visit for a specific Analytics property.', 'nili-ai-shopping-assistant' ),
						'duration' => __( '2 years', 'nili-ai-shopping-assistant' ),
					),
					array(
						'name'     => '_gid',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Tells one browser from another for a single day of reporting.', 'nili-ai-shopping-assistant' ),
						'duration' => __( '24 hours', 'nili-ai-shopping-assistant' ),
					),
				),
			),

			'gtm'        => array(
				'name'     => __( 'Google Tag Manager', 'nili-ai-shopping-assistant' ),
				'category' => 'analytics',
				'provider' => 'Google',
				'url'      => 'https://policies.google.com/privacy',
				// Worth stating plainly: the container is the thing that loads
				// everything else, so blocking it blocks whatever it carries.
				'about'    => __( 'Loads other measurement and advertising tags on the site. It stores nothing itself, but decides what else runs.', 'nili-ai-shopping-assistant' ),
				'match'    => array( 'googletagmanager.com/gtm.js' ),
				'cookies'  => array(),
			),

			'meta_pixel' => array(
				'name'     => __( 'Meta Pixel', 'nili-ai-shopping-assistant' ),
				'category' => 'marketing',
				'provider' => 'Meta (Facebook)',
				'url'      => 'https://www.facebook.com/privacy/policy',
				'about'    => __( 'Measures the result of Facebook and Instagram adverts, and builds audiences for future ones.', 'nili-ai-shopping-assistant' ),
				'match'    => array( '/fbevents.js', 'connect.facebook.net/signals' ),
				'beacon'   => array( 'facebook.com/tr' ),
				'cookies'  => array(
					array(
						'name'     => '_fbp',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Identifies your browser so adverts can be attributed and targeted.', 'nili-ai-shopping-assistant' ),
						'duration' => __( '3 months', 'nili-ai-shopping-assistant' ),
					),
				),
			),

			'facebook_login' => array(
				'name'     => __( 'Facebook Login', 'nili-ai-shopping-assistant' ),
				'category' => 'essential',
				'provider' => 'Meta (Facebook)',
				'url'      => 'https://www.facebook.com/privacy/policy',
				'about'    => __( 'Lets you log in with your Facebook account. Never held back, because holding it would break the login button.', 'nili-ai-shopping-assistant' ),
				'match'    => array( 'connect.facebook.net' ),
				'cookies'  => array(),
			),

			'google_ads' => array(
				'name'     => __( 'Google Ads', 'nili-ai-shopping-assistant' ),
				'category' => 'marketing',
				'provider' => 'Google',
				'url'      => 'https://policies.google.com/privacy',
				'about'    => __( 'Measures which adverts led to a sale, and builds audiences for future adverts.', 'nili-ai-shopping-assistant' ),
				'match'    => array( 'googleadservices.com', 'doubleclick.net' ),
				'beacon'   => array( 'googleadservices.com/pagead/conversion', 'doubleclick.net/pagead', 'google.com/pagead/' ),
				'cookies'  => array(
					array(
						'name'     => '_gcl_au',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Records which advert brought you to the site, so a sale can be credited to it.', 'nili-ai-shopping-assistant' ),
						'duration' => __( '90 days', 'nili-ai-shopping-assistant' ),
					),
				),
			),

			'youtube'    => array(
				'name'     => __( 'YouTube', 'nili-ai-shopping-assistant' ),
				'category' => 'marketing',
				'provider' => 'Google',
				'url'      => 'https://policies.google.com/privacy',
				'about'    => __( 'Plays embedded videos. YouTube records what you watch and uses it for recommendations and advertising.', 'nili-ai-shopping-assistant' ),
				'match'    => array( 'youtube.com/embed', 'youtube-nocookie.com/embed', 'youtube.com/iframe_api' ),
				'embed'    => 'video',
				'cookies'  => array(
					array(
						'name'     => 'VISITOR_INFO1_LIVE',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Estimates your bandwidth and remembers player preferences.', 'nili-ai-shopping-assistant' ),
						'duration' => __( '6 months', 'nili-ai-shopping-assistant' ),
					),
					array(
						'name'     => 'YSC',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Counts video views for the current browsing session.', 'nili-ai-shopping-assistant' ),
						'duration' => __( 'Until the browser closes', 'nili-ai-shopping-assistant' ),
					),
				),
			),

			'clarity'    => array(
				'name'     => __( 'Microsoft Clarity', 'nili-ai-shopping-assistant' ),
				'category' => 'analytics',
				'provider' => 'Microsoft',
				'url'      => 'https://privacy.microsoft.com/privacystatement',
				'about'    => __( 'Records how visitors move and click, so the shop can see where people get stuck.', 'nili-ai-shopping-assistant' ),
				'match'    => array( 'clarity.ms' ),
				'beacon'   => array( 'c.clarity.ms/c.gif' ),
				'cookies'  => array(
					array(
						'name'     => '_clck',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Keeps one identifier for your browser across visits.', 'nili-ai-shopping-assistant' ),
						'duration' => __( '1 year', 'nili-ai-shopping-assistant' ),
					),
					array(
						'name'     => '_clsk',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Joins several page views into one recorded session.', 'nili-ai-shopping-assistant' ),
						'duration' => __( '1 day', 'nili-ai-shopping-assistant' ),
					),
				),
			),

			'hotjar'     => array(
				'name'     => __( 'Hotjar', 'nili-ai-shopping-assistant' ),
				'category' => 'analytics',
				'provider' => 'Hotjar',
				'url'      => 'https://www.hotjar.com/legal/policies/privacy/',
				'about'    => __( 'Records how visitors use pages, and shows surveys.', 'nili-ai-shopping-assistant' ),
				'match'    => array( 'static.hotjar.com', 'script.hotjar.com' ),
				'cookies'  => array(
					array(
						'name'     => '_hjSessionUser_*',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Keeps one identifier for your browser across visits.', 'nili-ai-shopping-assistant' ),
						'duration' => __( '1 year', 'nili-ai-shopping-assistant' ),
					),
					array(
						'name'     => '_hjSession_*',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Holds the current session so page views are joined together.', 'nili-ai-shopping-assistant' ),
						'duration' => __( '30 minutes', 'nili-ai-shopping-assistant' ),
					),
				),
			),

			'linkedin'   => array(
				'name'     => __( 'LinkedIn Insight', 'nili-ai-shopping-assistant' ),
				'category' => 'marketing',
				'provider' => 'LinkedIn',
				'url'      => 'https://www.linkedin.com/legal/privacy-policy',
				'about'    => __( 'Measures the result of LinkedIn adverts and builds audiences.', 'nili-ai-shopping-assistant' ),
				'match'    => array( 'snap.licdn.com' ),
				'beacon'   => array( 'px.ads.linkedin.com/collect' ),
				'cookies'  => array(
					array(
						'name'     => 'bcookie',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Identifies your browser to LinkedIn.', 'nili-ai-shopping-assistant' ),
						'duration' => __( '1 year', 'nili-ai-shopping-assistant' ),
					),
					array(
						'name'     => 'lidc',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Routes your requests to the right LinkedIn data centre.', 'nili-ai-shopping-assistant' ),
						'duration' => __( '24 hours', 'nili-ai-shopping-assistant' ),
					),
				),
			),

			'tiktok'     => array(
				'name'     => __( 'TikTok Pixel', 'nili-ai-shopping-assistant' ),
				'category' => 'marketing',
				'provider' => 'TikTok',
				'url'      => 'https://www.tiktok.com/legal/privacy-policy',
				'about'    => __( 'Measures the result of TikTok adverts and builds audiences.', 'nili-ai-shopping-assistant' ),
				'match'    => array( 'analytics.tiktok.com' ),
				'beacon'   => array( 'analytics.tiktok.com/i18n/pixel' ),
				'cookies'  => array(
					array(
						'name'     => '_ttp',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Identifies your browser so adverts can be attributed.', 'nili-ai-shopping-assistant' ),
						'duration' => __( '13 months', 'nili-ai-shopping-assistant' ),
					),
				),
			),

			'recaptcha' => array(
				'name'     => __( 'Google reCAPTCHA', 'nili-ai-shopping-assistant' ),
				'category' => 'essential',
				'provider' => 'Google',
				'url'      => 'https://policies.google.com/privacy',
				'about'    => __( 'Tells people from automated programs, so forms on the site are protected from spam and abuse.', 'nili-ai-shopping-assistant' ),
				'match'    => array( 'google.com/recaptcha', 'gstatic.com/recaptcha', 'recaptcha.net/recaptcha' ),
				'cookies'  => array(
					array(
						'name'     => '_GRECAPTCHA',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Remembers the result of the spam check so you are not asked again.', 'nili-ai-shopping-assistant' ),
						'duration' => __( '6 months', 'nili-ai-shopping-assistant' ),
					),
				),
			),

			'turnstile' => array(
				'name'     => __( 'Cloudflare Turnstile', 'nili-ai-shopping-assistant' ),
				'category' => 'essential',
				'provider' => 'Cloudflare',
				'url'      => 'https://www.cloudflare.com/privacypolicy/',
				'about'    => __( 'Checks that a form is being filled in by a person rather than an automated program.', 'nili-ai-shopping-assistant' ),
				'match'    => array( 'challenges.cloudflare.com/turnstile' ),
				'cookies'  => array(),
			),

			'stripe' => array(
				'name'     => __( 'Stripe', 'nili-ai-shopping-assistant' ),
				'category' => 'essential',
				'provider' => 'Stripe',
				'url'      => 'https://stripe.com/privacy',
				'about'    => __( 'Processes card payments securely and helps prevent fraud at checkout.', 'nili-ai-shopping-assistant' ),
				'match'    => array( 'js.stripe.com' ),
				'cookies'  => array(
					array(
						'name'     => '__stripe_mid',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Helps detect fraud during payment.', 'nili-ai-shopping-assistant' ),
						'duration' => __( '1 year', 'nili-ai-shopping-assistant' ),
					),
					array(
						'name'     => '__stripe_sid',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Helps detect fraud during a single visit.', 'nili-ai-shopping-assistant' ),
						'duration' => __( '30 minutes', 'nili-ai-shopping-assistant' ),
					),
				),
			),

			'paypal' => array(
				'name'     => __( 'PayPal', 'nili-ai-shopping-assistant' ),
				'category' => 'essential',
				'provider' => 'PayPal',
				'url'      => 'https://www.paypal.com/privacy',
				'about'    => __( 'Shows PayPal payment buttons and processes payments made with PayPal.', 'nili-ai-shopping-assistant' ),
				'match'    => array( 'paypal.com/sdk/js', 'paypalobjects.com' ),
				'cookies'  => array(),
			),

			'tawk' => array(
				'name'     => __( 'Tawk.to live chat', 'nili-ai-shopping-assistant' ),
				'category' => 'essential',
				'provider' => 'tawk.to',
				'url'      => 'https://www.tawk.to/privacy-policy/',
				'about'    => __( 'The shop\'s live chat, so you can talk to a person.', 'nili-ai-shopping-assistant' ),
				'match'    => array( 'embed.tawk.to' ),
				'chat'     => true,
				'cookies'  => array(
					array(
						'name'     => 'twk_uuid_*',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Keeps your chat going as you move between pages.', 'nili-ai-shopping-assistant' ),
						'duration' => __( '6 months', 'nili-ai-shopping-assistant' ),
					),
					array(
						'name'     => 'TawkConnectionTime',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Keeps the chat connection open during your visit.', 'nili-ai-shopping-assistant' ),
						'duration' => __( 'Session', 'nili-ai-shopping-assistant' ),
					),
				),
			),

			'tidio' => array(
				'name'     => __( 'Tidio live chat', 'nili-ai-shopping-assistant' ),
				'category' => 'essential',
				'provider' => 'Tidio',
				'url'      => 'https://www.tidio.com/privacy-policy/',
				'about'    => __( 'The shop\'s live chat, so you can talk to a person.', 'nili-ai-shopping-assistant' ),
				'match'    => array( 'code.tidio.co' ),
				'chat'     => true,
				'cookies'  => array(
					array(
						'name'     => 'tidio_state_*',
						'kind'     => __( 'Local storage', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Keeps your chat going as you move between pages.', 'nili-ai-shopping-assistant' ),
						'duration' => __( 'Until you clear your browser data', 'nili-ai-shopping-assistant' ),
					),
				),
			),

			'crisp' => array(
				'name'     => __( 'Crisp live chat', 'nili-ai-shopping-assistant' ),
				'category' => 'essential',
				'provider' => 'Crisp',
				'url'      => 'https://crisp.chat/en/privacy/',
				'about'    => __( 'The shop\'s live chat, so you can talk to a person.', 'nili-ai-shopping-assistant' ),
				'match'    => array( 'client.crisp.chat' ),
				'chat'     => true,
				'cookies'  => array(
					array(
						'name'     => 'crisp-client/session/*',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Keeps your chat going as you move between pages.', 'nili-ai-shopping-assistant' ),
						'duration' => __( '6 months', 'nili-ai-shopping-assistant' ),
					),
				),
			),

			'intercom' => array(
				'name'     => __( 'Intercom chat', 'nili-ai-shopping-assistant' ),
				'category' => 'essential',
				'provider' => 'Intercom',
				'url'      => 'https://www.intercom.com/legal/privacy',
				'about'    => __( 'The shop\'s chat and help messages.', 'nili-ai-shopping-assistant' ),
				'match'    => array( 'widget.intercom.io', 'js.intercomcdn.com' ),
				'chat'     => true,
				'cookies'  => array(
					array(
						'name'     => 'intercom-id-*',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Recognises your browser so earlier conversations are kept.', 'nili-ai-shopping-assistant' ),
						'duration' => __( '9 months', 'nili-ai-shopping-assistant' ),
					),
					array(
						'name'     => 'intercom-session-*',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Keeps your chat going during your visit.', 'nili-ai-shopping-assistant' ),
						'duration' => __( '1 week', 'nili-ai-shopping-assistant' ),
					),
				),
			),

			'zendesk' => array(
				'name'     => __( 'Zendesk chat', 'nili-ai-shopping-assistant' ),
				'category' => 'essential',
				'provider' => 'Zendesk',
				'url'      => 'https://www.zendesk.com/company/agreements-and-terms/privacy-notice/',
				'about'    => __( 'The shop\'s live chat and help messages.', 'nili-ai-shopping-assistant' ),
				'match'    => array( 'static.zdassets.com' ),
				'chat'     => true,
				'cookies'  => array(
					array(
						'name'     => '__zlcmid',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Recognises your browser so earlier conversations are kept.', 'nili-ai-shopping-assistant' ),
						'duration' => __( '1 year', 'nili-ai-shopping-assistant' ),
					),
				),
			),

			'livechat' => array(
				'name'     => __( 'LiveChat', 'nili-ai-shopping-assistant' ),
				'category' => 'essential',
				'provider' => 'LiveChat',
				'url'      => 'https://www.livechat.com/legal/privacy-policy/',
				'about'    => __( 'The shop\'s live chat, so you can talk to a person.', 'nili-ai-shopping-assistant' ),
				'match'    => array( 'cdn.livechatinc.com' ),
				'chat'     => true,
				'cookies'  => array(
					array(
						'name'     => '__lc_cid',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Recognises your browser so earlier conversations are kept.', 'nili-ai-shopping-assistant' ),
						'duration' => __( '2 years', 'nili-ai-shopping-assistant' ),
					),
					array(
						'name'     => '__lc_cst',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Keeps your chat secure.', 'nili-ai-shopping-assistant' ),
						'duration' => __( '2 years', 'nili-ai-shopping-assistant' ),
					),
				),
			),

			'hubspot' => array(
				'name'     => __( 'HubSpot', 'nili-ai-shopping-assistant' ),
				'category' => 'marketing',
				'provider' => 'HubSpot',
				'url'      => 'https://legal.hubspot.com/privacy-policy',
				'about'    => __( 'Tracks visits and form fills for the shop\'s marketing, and can show a chat window.', 'nili-ai-shopping-assistant' ),
				'match'    => array( 'js.hs-scripts.com', 'js.hsforms.net', 'js.usemessages.com' ),
				'chat'     => true,
				'cookies'  => array(
					array(
						'name'     => '__hstc',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Tracks visits for marketing reports.', 'nili-ai-shopping-assistant' ),
						'duration' => __( '6 months', 'nili-ai-shopping-assistant' ),
					),
					array(
						'name'     => 'hubspotutk',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Recognises your browser when you fill in a form.', 'nili-ai-shopping-assistant' ),
						'duration' => __( '6 months', 'nili-ai-shopping-assistant' ),
					),
				),
			),

			'pinterest' => array(
				'name'     => __( 'Pinterest Tag', 'nili-ai-shopping-assistant' ),
				'category' => 'marketing',
				'provider' => 'Pinterest',
				'url'      => 'https://policy.pinterest.com/privacy-policy',
				'about'    => __( 'Measures visits from Pinterest ads and helps show you relevant ads there.', 'nili-ai-shopping-assistant' ),
				'match'    => array( 's.pinimg.com/ct/core.js' ),
				'beacon'   => array( 'ct.pinterest.com/v3' ),
				'cookies'  => array(
					array(
						'name'     => '_pin_unauth',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Recognises your browser for Pinterest ad measurement.', 'nili-ai-shopping-assistant' ),
						'duration' => __( '1 year', 'nili-ai-shopping-assistant' ),
					),
				),
			),

			'snapchat' => array(
				'name'     => __( 'Snap Pixel', 'nili-ai-shopping-assistant' ),
				'category' => 'marketing',
				'provider' => 'Snap',
				'url'      => 'https://values.snap.com/privacy/privacy-policy',
				'about'    => __( 'Measures visits from Snapchat ads and helps show you relevant ads there.', 'nili-ai-shopping-assistant' ),
				'match'    => array( 'sc-static.net/scevent.min.js' ),
				'beacon'   => array( 'tr.snapchat.com/p' ),
				'cookies'  => array(
					array(
						'name'     => '_scid',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Recognises your browser for Snapchat ad measurement.', 'nili-ai-shopping-assistant' ),
						'duration' => __( '13 months', 'nili-ai-shopping-assistant' ),
					),
				),
			),

			'x_pixel' => array(
				'name'     => __( 'X (Twitter) Pixel', 'nili-ai-shopping-assistant' ),
				'category' => 'marketing',
				'provider' => 'X Corp',
				'url'      => 'https://x.com/en/privacy',
				'about'    => __( 'Measures visits from X ads and helps show you relevant ads there.', 'nili-ai-shopping-assistant' ),
				'match'    => array( 'static.ads-twitter.com' ),
				'beacon'   => array( 't.co/i/adsct', 'analytics.twitter.com/i/adsct' ),
				'cookies'  => array(
					array(
						'name'     => 'muc_ads',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Recognises your browser for X ad measurement.', 'nili-ai-shopping-assistant' ),
						'duration' => __( '2 years', 'nili-ai-shopping-assistant' ),
					),
				),
			),

			'bing_ads' => array(
				'name'     => __( 'Microsoft Advertising', 'nili-ai-shopping-assistant' ),
				'category' => 'marketing',
				'provider' => 'Microsoft',
				'url'      => 'https://privacy.microsoft.com/privacystatement',
				'about'    => __( 'Measures visits from Microsoft and Bing ads.', 'nili-ai-shopping-assistant' ),
				'match'    => array( 'bat.bing.com' ),
				'beacon'   => array( 'bat.bing.com/action' ),
				'cookies'  => array(
					array(
						'name'     => '_uetsid',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Links your visit to an ad click.', 'nili-ai-shopping-assistant' ),
						'duration' => __( '1 day', 'nili-ai-shopping-assistant' ),
					),
					array(
						'name'     => '_uetvid',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Recognises your browser across visits for ad measurement.', 'nili-ai-shopping-assistant' ),
						'duration' => __( '13 months', 'nili-ai-shopping-assistant' ),
					),
				),
			),

			'klaviyo' => array(
				'name'     => __( 'Klaviyo', 'nili-ai-shopping-assistant' ),
				'category' => 'marketing',
				'provider' => 'Klaviyo',
				'url'      => 'https://www.klaviyo.com/legal/privacy-notice',
				'about'    => __( 'Connects your visits to the shop\'s email and text marketing.', 'nili-ai-shopping-assistant' ),
				'match'    => array( 'static.klaviyo.com' ),
				'cookies'  => array(
					array(
						'name'     => '__kla_id',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Recognises your browser for email marketing.', 'nili-ai-shopping-assistant' ),
						'duration' => __( '2 years', 'nili-ai-shopping-assistant' ),
					),
				),
			),

			'mailchimp' => array(
				'name'     => __( 'Mailchimp', 'nili-ai-shopping-assistant' ),
				'category' => 'marketing',
				'provider' => 'Intuit Mailchimp',
				'url'      => 'https://www.intuit.com/privacy/statement/',
				'about'    => __( 'Signup forms and tracking for the shop\'s email marketing.', 'nili-ai-shopping-assistant' ),
				'match'    => array( 'chimpstatic.com' ),
				'cookies'  => array(),
			),

			'vimeo' => array(
				'name'     => __( 'Vimeo', 'nili-ai-shopping-assistant' ),
				'category' => 'analytics',
				'provider' => 'Vimeo',
				'url'      => 'https://vimeo.com/privacy',
				'about'    => __( 'Plays videos embedded on the site and counts views.', 'nili-ai-shopping-assistant' ),
				'match'    => array( 'player.vimeo.com' ),
				'embed'    => 'video',
				'cookies'  => array(
					array(
						'name'     => 'vuid',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Counts video views.', 'nili-ai-shopping-assistant' ),
						'duration' => __( '2 years', 'nili-ai-shopping-assistant' ),
					),
				),
			),

			'google_maps' => array(
				'name'     => __( 'Google Maps', 'nili-ai-shopping-assistant' ),
				'category' => 'marketing',
				'provider' => 'Google',
				'url'      => 'https://policies.google.com/privacy',
				'about'    => __( 'Shows maps embedded on the site. Google may use them to learn about your interests.', 'nili-ai-shopping-assistant' ),
				'match'    => array( 'google.com/maps/embed' ),
				'frames'   => array( 'maps.google.com/maps', 'google.com/maps?' ),
				'embed'    => 'map',
				'cookies'  => array(),
			),

			'google_maps_tools' => array(
				'name'     => __( 'Google address and map tools', 'nili-ai-shopping-assistant' ),
				'category' => 'essential',
				'provider' => 'Google',
				'url'      => 'https://policies.google.com/privacy',
				'about'    => __( 'Suggests addresses as you type and powers store finders. Never held back, because holding it would break those forms.', 'nili-ai-shopping-assistant' ),
				'match'    => array( 'maps.googleapis.com/maps/api/js' ),
				'cookies'  => array(),
			),

			'jetpack_stats' => array(
				'name'     => __( 'Jetpack Stats', 'nili-ai-shopping-assistant' ),
				'category' => 'analytics',
				'provider' => 'Automattic',
				'url'      => 'https://automattic.com/privacy/',
				'about'    => __( 'Counts page views for the site\'s own statistics.', 'nili-ai-shopping-assistant' ),
				'match'    => array( 'stats.wp.com' ),
				'beacon'   => array( 'pixel.wp.com/g.gif' ),
				'cookies'  => array(),
			),

			'matomo' => array(
				'name'     => __( 'Matomo Analytics', 'nili-ai-shopping-assistant' ),
				'category' => 'analytics',
				'provider' => 'Matomo',
				'url'      => 'https://matomo.org/privacy-policy/',
				'about'    => __( 'Measures how visitors use the site.', 'nili-ai-shopping-assistant' ),
				'match'    => array( 'matomo.js', 'piwik.js' ),
				'beacon'   => array( 'matomo.php', 'piwik.php' ),
				'cookies'  => array(
					array(
						'name'     => '_pk_id.*',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Tells one browser from another.', 'nili-ai-shopping-assistant' ),
						'duration' => __( '13 months', 'nili-ai-shopping-assistant' ),
					),
					array(
						'name'     => '_pk_ses.*',
						'kind'     => __( 'Cookie', 'nili-ai-shopping-assistant' ),
						'purpose'  => __( 'Keeps the state of your visit.', 'nili-ai-shopping-assistant' ),
						'duration' => __( '30 minutes', 'nili-ai-shopping-assistant' ),
					),
				),
			),
		);
	}

	/**
	 * One service by id.
	 *
	 * @param string $id Service id.
	 * @return array|null
	 */
	public static function get( $id ) {
		$all = self::all();

		return isset( $all[ $id ] ) ? $all[ $id ] : null;
	}

	/**
	 * Services in one category.
	 *
	 * @param string $category essential|analytics|marketing.
	 * @return array<string,array>
	 */
	public static function in_category( $category ) {
		return array_filter(
			self::all(),
			static function ( $service ) use ( $category ) {
				return $service['category'] === $category;
			}
		);
	}

	/**
	 * Which service, if any, a script or iframe source belongs to.
	 *
	 * @param string $src A script src or iframe src.
	 * @return string|null Service id.
	 */
	public static function identify( $src ) {
		return self::find( $src, array( 'match' ) );
	}

	/**
	 * @param string $src Iframe src.
	 * @return string|null Service id.
	 */
	public static function identify_frame( $src ) {
		return self::find( $src, array( 'match', 'frames' ) );
	}

	/**
	 * @param string $src Image src.
	 * @return string|null Service id.
	 */
	public static function identify_beacon( $src ) {
		return self::find( $src, array( 'beacon' ) );
	}

	/**
	 * @param string $body Script body.
	 * @return string|null Service id.
	 */
	public static function identify_inline( $body ) {
		return self::loads_something( $body ) ? self::identify( $body ) : null;
	}

	/**
	 * @param string $body Script body.
	 * @return bool
	 */
	public static function loads_something( $body ) {
		return 1 === preg_match( self::LOADER, (string) $body );
	}

	/**
	 * @param array         $service Definition.
	 * @param array<string> $keys    Pattern kinds.
	 * @return array<string>
	 */
	public static function patterns( array $service, array $keys ) {
		$patterns = array();

		foreach ( $keys as $key ) {
			$patterns = array_merge( $patterns, (array) ( $service[ $key ] ?? array() ) );
		}

		return $patterns;
	}

	/**
	 * @param string        $source Text to search.
	 * @param array<string> $keys   Pattern kinds.
	 * @return string|null Service id.
	 */
	private static function find( $source, array $keys ) {
		if ( '' === $source ) {
			return null;
		}

		$haystack = strtolower( $source );

		foreach ( self::all() as $id => $service ) {
			foreach ( self::patterns( $service, $keys ) as $needle ) {
				if ( false !== strpos( $haystack, strtolower( $needle ) ) ) {
					return $id;
				}
			}
		}

		return null;
	}
}
