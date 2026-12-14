<?php
/**
 * Admin menu, assets and page routing.
 *
 * @package Nili
 */

namespace Nili\Admin;

use Nili\Chat\Prompt_Builder;
use Nili\Knowledge\Source_Files;
use Nili\Knowledge\Source_Products;
use Nili\Providers\Provider_Factory;
use Nili\Rest\Rest_Router;
use Nili\Settings;
use Nili\Status_Check;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the WordPress admin surface.
 */
class Admin {

	const SLUG = 'nili';

	const REVIEW_META = 'nili_review_dismissed';

	const SETUP_META = 'nili_setup_nudge_until';

	const REVIEW_URL = 'https://wordpress.org/support/plugin/nili-ai-shopping-assistant/reviews/#new-post';

	/**
	 * Hook into the admin.
	 */
	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_init', array( $this, 'maybe_redirect_to_setup' ) );
		add_action( 'admin_init', array( $this, 'handle_review_dismiss' ) );
		add_action( 'admin_notices', array( $this, 'multisite_notice' ) );
		add_action( 'admin_notices', array( $this, 'review_nudge' ) );
		add_action( 'admin_init', array( $this, 'handle_setup_dismiss' ) );
		add_action( 'admin_notices', array( $this, 'setup_nudge' ) );
		add_filter( 'plugin_action_links_' . NILI_BASENAME, array( $this, 'action_links' ) );

		// Watch the ground Nili stands on: config and neighbour plugins that a
		// plugin change can tip over. Advisory only, and it also registers a
		// WordPress Site Health test that keeps watching after setup.
		Site_Check::register();
	}

	/**
	 * Register the menu.
	 *
	 * @return void
	 */
	public function register_menu() {
		$label = Settings::is_ready() || Status_Check::has( 'disconnected' )
			? __( 'Nili', 'nili-ai-shopping-assistant' )
			: __( 'Nili Setup', 'nili-ai-shopping-assistant' );

		add_menu_page(
			__( 'Nili Assistant', 'nili-ai-shopping-assistant' ),
			$label,
			'manage_options',
			self::SLUG,
			array( $this, 'render' ),
			self::menu_icon(),
			58
		);
	}

	/**
	 * The menu icon, as a data URI.
	 *
	 * WordPress tints its own menu icons and changes the tint on hover and when
	 * the menu is open, so the file is deliberately single-colour, anything
	 * carrying its own palette fights the admin theme and looks wrong on half
	 * the colour schemes a merchant might be using.
	 *
	 * Inlined rather than linked because WordPress applies that tint through a
	 * CSS mask, which will not load a cross-origin file and renders nothing at
	 * all when it cannot.
	 *
	 * @return string
	 */
	private static function menu_icon() {
		$file = NILI_DIR . 'assets/img/nili-menu.svg';

		if ( ! is_readable( $file ) ) {
			// Never leave the menu without an icon; a blank space in the
			// sidebar reads as a broken install.
			return 'dashicons-format-chat';
		}

		$svg = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}

	/**
	 * Send a freshly activated plugin straight into setup.
	 *
	 * @return void
	 */
	public function maybe_redirect_to_setup() {
		if ( ! get_transient( 'nili_activation_redirect' ) ) {
			return;
		}

		delete_transient( 'nili_activation_redirect' );

		// Never hijack a bulk activation; the admin is mid-task.
		if ( isset( $_GET['activate-multi'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}

	/**
	 * Add a settings shortcut on the plugins screen.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public function action_links( $links ) {
		$label = Settings::is_ready() || Status_Check::has( 'disconnected' ) ? __( 'Settings', 'nili-ai-shopping-assistant' ) : __( 'Set up', 'nili-ai-shopping-assistant' );

		array_unshift(
			$links,
			sprintf(
				'<a href="%s">%s</a>',
				esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ),
				esc_html( $label )
			)
		);

		return $links;
	}

	/**
	 * Load admin assets on our screen only.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public function enqueue( $hook ) {
		if ( 'plugins.php' === $hook && current_user_can( 'activate_plugins' ) && ! is_multisite() ) {
			Leaving::enqueue();
			return;
		}

		if ( 'toplevel_page_' . self::SLUG !== $hook ) {
			return;
		}

		$style  = nili_asset( 'assets/css/admin.css' );
		$script = nili_asset( 'assets/js/admin.js' );

		wp_enqueue_style(
			'nili-admin',
			NILI_URL . $style,
			array(),
			nili_asset_version( $style )
		);

		wp_enqueue_script(
			'nili-admin',
			NILI_URL . $script,
			array(),
			nili_asset_version( $script ),
			true
		);

		wp_localize_script(
			'nili-admin',
			'niliAdmin',
			array(
				'restUrl'  => esc_url_raw( rest_url( Rest_Router::NAMESPACE_V1 ) ),
				'nonce'    => wp_create_nonce( 'wp_rest' ),
				'settings' => $this->client_settings(),
				'strings'  => array(
					'licenseChecking' => __( 'Checking…', 'nili-ai-shopping-assistant' ),
					'licenseApplied'  => __( 'Applied', 'nili-ai-shopping-assistant' ),
					'licensePaste'    => __( 'Thank you. Paste the licence key from your receipt to finish.', 'nili-ai-shopping-assistant' ),
					'connecting'   => __( 'Checking your key…', 'nili-ai-shopping-assistant' ),
					'connected'    => __( 'Connected', 'nili-ai-shopping-assistant' ),
					'scanning'     => __( 'Reading your store…', 'nili-ai-shopping-assistant' ),
					'saved'        => __( 'Saved', 'nili-ai-shopping-assistant' ),
					/* translators: %s: names of the caching plugins that were cleared. */
					'savedCleared' => __( 'Saved. Cleared %s so shoppers see the change.', 'nili-ai-shopping-assistant' ),
					'checking'     => __( 'Reading your catalogue…', 'nili-ai-shopping-assistant' ),
					'saveFailed'   => __( 'Could not save. Please try again.', 'nili-ai-shopping-assistant' ),
					'genericError' => __( 'Something went wrong', 'nili-ai-shopping-assistant' ),
					'testAsk'      => __( 'Ask', 'nili-ai-shopping-assistant' ),
					'testThinking' => __( 'Nili is answering...', 'nili-ai-shopping-assistant' ),
					'testFound'    => __( 'Answered from your store', 'nili-ai-shopping-assistant' ),
					'testMissing'  => __( 'Nili could not find this in your store', 'nili-ai-shopping-assistant' ),
					'uploading'    => __( 'Uploading…', 'nili-ai-shopping-assistant' ),
					'confirmReset' => __( 'This clears everything Nili has learned about your store. You can scan again afterwards. Continue?', 'nili-ai-shopping-assistant' ),
					'noResults'    => __( 'Nothing matched. Try different wording, or scan your store again.', 'nili-ai-shopping-assistant' ),
					'deleteFile'   => __( 'Remove this file and everything learned from it?', 'nili-ai-shopping-assistant' ),
					'seeTestPage'  => __( 'Open my test page', 'nili-ai-shopping-assistant' ),
					'testPageReady' => __( 'Done. Your private test page is picked below.', 'nili-ai-shopping-assistant' ),
					'readyToTry'   => __( 'Nili is ready for you to try', 'nili-ai-shopping-assistant' ),
					'liveTitle'    => __( 'Your assistant is live', 'nili-ai-shopping-assistant' ),
					'pickAPage'    => __( 'Pick at least one page, or create the private test page.', 'nili-ai-shopping-assistant' ),
					'supportEmpty' => __( 'Please describe what is happening, so we know what to look at.', 'nili-ai-shopping-assistant' ),
					'supportSending' => __( 'Sending…', 'nili-ai-shopping-assistant' ),
					'supportSent'  => __( 'Thank you, we have it', 'nili-ai-shopping-assistant' ),
					'consentScanning'  => __( 'Looking at your site…', 'nili-ai-shopping-assistant' ),
					/* translators: 1: number of services Nili recognises, 2: number of pages checked. */
					'consentNone'      => __( 'None of the %1$s services Nili recognises were found on the %2$s pages checked. Services Nili does not recognise are not listed, so if your site uses anything else that stores cookies, mention it in your cookie policy.', 'nili-ai-shopping-assistant' ),
					'consentExporting' => __( 'Preparing…', 'nili-ai-shopping-assistant' ),
					'consentReask'     => __( 'Everyone will see the notice again and their earlier answers stop counting. Continue?', 'nili-ai-shopping-assistant' ),
					'consentReasked'   => __( 'Done. Everyone will be asked again.', 'nili-ai-shopping-assistant' ),
					'reading'          => __( 'Reading…', 'nili-ai-shopping-assistant' ),
					'readingStarted'   => __( 'Starting to read your shop…', 'nili-ai-shopping-assistant' ),
					'readingDone'      => __( 'Everything is up to date', 'nili-ai-shopping-assistant' ),
					/* translators: %s: a shopper's question. */
					'seoMarkedDone'    => __( 'Marked as done: "%s"', 'nili-ai-shopping-assistant' ),
					'seoUndo'          => __( 'Undo', 'nili-ai-shopping-assistant' ),
					'seoPutBack'       => __( 'Put back on your list', 'nili-ai-shopping-assistant' ),
					'reconnecting'     => __( 'Reconnecting…', 'nili-ai-shopping-assistant' ),
					'reconnected'      => __( 'Connected again', 'nili-ai-shopping-assistant' ),
					'saving'           => __( 'Saving…', 'nili-ai-shopping-assistant' ),
					'suggestLater'     => __( 'Done. Nili will not suggest this for a month.', 'nili-ai-shopping-assistant' ),
					'suggestNever'     => __( 'Done. Nili will not suggest this again.', 'nili-ai-shopping-assistant' ),
				),
			)
		);
	}

	/**
	 * Say plainly that multisite is not supported.
	 *
	 * On a network install the AI credential and the cloud URL are per-site
	 * settings that any site administrator can edit, and a site administrator
	 * is not the network owner. That makes an ordinary setting into a way to
	 * spend somebody else's money and point the assistant at somebody else's
	 * host. Rather than half-fix it, the plugin says so where it will be read.
	 *
	 * @return void
	 */
	public function multisite_notice() {
		if ( ! is_multisite() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p><strong>%s</strong> %s</p></div>',
			esc_html__( 'Nili does not support multisite yet.', 'nili-ai-shopping-assistant' ),
			esc_html__( 'It will run, but its connection settings are per-site and editable by any site administrator, so on a network they are not a safe place for a shared credential. Use it on single-site installs until this is addressed.', 'nili-ai-shopping-assistant' )
		);
	}

	public function review_nudge() {
		if ( ! current_user_can( 'manage_options' ) || is_multisite() || ! self::own_screen() ) {
			return;
		}

		if ( ! Settings::is_ready() ) {
			return;
		}

		if ( get_user_meta( get_current_user_id(), self::REVIEW_META, true ) ) {
			return;
		}

		if ( ! \Nili\Good_Answers::reached() ) {
			return;
		}

		$dismiss = wp_nonce_url( add_query_arg( 'nili_review', 'dismiss' ), 'nili_review_dismiss' );

		printf(
			'<div class="notice notice-info"><p>%s</p><p><a href="%s" class="button button-primary" target="_blank" rel="noopener">%s</a> <a href="%s" class="button-link" style="margin-left:8px">%s</a></p></div>',
			esc_html__( 'Nili has now answered 20 shopper questions from your own products and pages. If it has been helpful, a quick review on WordPress.org would mean a lot and helps other store owners find it.', 'nili-ai-shopping-assistant' ),
			esc_url( self::REVIEW_URL ),
			esc_html__( 'Leave a review', 'nili-ai-shopping-assistant' ),
			esc_url( $dismiss ),
			esc_html__( 'Do not show this again', 'nili-ai-shopping-assistant' )
		);
	}

	public static function setup_left( $ready, $read ) {
		if ( ! $ready ) {
			return 'connect';
		}

		return $read ? '' : 'read';
	}

	public static function store_read() {
		$state = \Nili\Knowledge\Indexer::state();

		return '' !== (string) ( $state['finished'] ?? '' );
	}

	public function setup_nudge() {
		if ( ! current_user_can( 'manage_options' ) || is_multisite() ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! is_object( $screen ) || ! in_array( (string) ( $screen->id ?? '' ), array( 'dashboard', 'plugins' ), true ) ) {
			return;
		}

		$left = self::setup_left( Settings::is_ready(), self::store_read() );

		if ( '' === $left || (int) get_user_meta( get_current_user_id(), self::SETUP_META, true ) > time() ) {
			return;
		}

		$text = 'connect' === $left
			? __( 'Nili is installed but not switched on yet. It takes about a minute, and there is no key or account to set up.', 'nili-ai-shopping-assistant' )
			: __( 'Nili is switched on but has not read your store yet, so it cannot answer shoppers. One click and about a minute.', 'nili-ai-shopping-assistant' );

		$dismiss = wp_nonce_url( add_query_arg( 'nili_setup_nudge', 'later' ), 'nili_setup_nudge' );

		printf(
			'<div class="notice notice-info"><p>%s</p><p><a href="%s" class="button button-primary">%s</a> <a href="%s" class="button-link" style="margin-left:8px">%s</a></p></div>',
			esc_html( $text ),
			esc_url( admin_url( 'admin.php?page=' . self::SLUG . '&setup=1' ) ),
			esc_html__( 'Finish setting up Nili', 'nili-ai-shopping-assistant' ),
			esc_url( $dismiss ),
			esc_html__( 'Remind me next week', 'nili-ai-shopping-assistant' )
		);
	}

	public function handle_setup_dismiss() {
		if ( ! isset( $_GET['nili_setup_nudge'], $_GET['_wpnonce'] ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'nili_setup_nudge' ) ) {
			return;
		}

		update_user_meta( get_current_user_id(), self::SETUP_META, time() + WEEK_IN_SECONDS );

		wp_safe_redirect( remove_query_arg( array( 'nili_setup_nudge', '_wpnonce' ) ) );
		exit;
	}

	public static function own_screen() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		return is_object( $screen ) && isset( $screen->id ) && 'toplevel_page_' . self::SLUG === $screen->id;
	}

	public function handle_review_dismiss() {
		if ( ! isset( $_GET['nili_review'], $_GET['_wpnonce'] ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'nili_review_dismiss' ) ) {
			return;
		}

		update_user_meta( get_current_user_id(), self::REVIEW_META, 1 );

		wp_safe_redirect( remove_query_arg( array( 'nili_review', '_wpnonce' ) ) );
		exit;
	}

	/**
	 * Settings the admin JS needs, minus anything sensitive.
	 *
	 * @return array
	 */
	private function client_settings() {
		// for_client() strips every credential, not just the API key. This used
		// to unset api_key by name and quietly shipped cloud_token alongside it.
		$settings = Settings::for_client();

		$settings['has_key']     = '' !== Settings::api_key();
		$settings['key_locked']  = Settings::key_is_locked();
		$settings['has_woo']     = Source_Products::is_available();

		return $settings;
	}

	const PLAN_FRESH = 600;

	const PLAN_AFTER_ANSWER = 60;

	public static function plan_due( $returning, $checked, $answered, $now ) {
		$checked  = (int) $checked;
		$answered = (int) $answered;
		$now      = (int) $now;

		if ( $returning || $checked <= 0 || $now - $checked >= self::PLAN_FRESH ) {
			return true;
		}

		return $answered >= $checked && $now - $checked >= self::PLAN_AFTER_ANSWER;
	}

	public static function refresh_plan() {
		$returning = isset( $_GET['nili_licensed'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$now       = time();

		if ( ! self::plan_due( $returning, get_transient( 'nili_plan_checked' ), get_transient( \Nili\Providers\Nilicloud_Provider::ANSWERED_KEY ), $now ) ) {
			return;
		}

		set_transient( 'nili_plan_checked', $now, self::PLAN_FRESH );

		$provider = \Nili\Providers\Provider_Factory::current();

		if ( method_exists( $provider, 'refresh_status' ) ) {
			$provider->refresh_status();
		}
	}

	/**
	 * Render the plugin screen.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$forced_setup = isset( $_GET['setup'] ) && '1' === $_GET['setup']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		echo '<div class="wrap nili-wrap">';

		/*
		 * Where other plugins' notices go. WordPress moves every admin notice to just
		 * before the first element carrying `wp-header-end`, or after the first
		 * heading when there is none. Ours lives inside the glass header, so this
		 * gives them a home above our interface instead.
		 */
		echo '<hr class="wp-header-end" />';

		// A problem on the site itself is worth seeing before anything else, so
		// it is not buried under a five-minute setup on a site that is mid-break.
		Site_Check::render_panel();

		if ( ! $forced_setup && Status_Check::has( 'disconnected' ) ) {
			( new Settings_Page() )->render();
		} elseif ( ! Settings::is_ready() || $forced_setup ) {
			( new Wizard() )->render();
		} else {
			self::refresh_plan();
			( new Settings_Page() )->render();
		}

		printf(
			'<p class="nili-footer-version">%s</p>',
			esc_html( sprintf(
				/* translators: %s: plugin version number. */
				__( 'Nili version %s', 'nili-ai-shopping-assistant' ),
				NILI_VERSION
			) )
		);

		echo '</div>';
	}

	/**
	 * Shared helper: provider choices for a select element.
	 *
	 * @return array<string,string>
	 */
	public static function provider_choices() {
		return Provider_Factory::choices();
	}

	/**
	 * Shared helper: tone choices.
	 *
	 * @return array<string,string>
	 */
	public static function tone_choices() {
		return Prompt_Builder::tones();
	}

	/**
	 * Shared helper: accepted upload extensions, formatted for display.
	 *
	 * @return string
	 */
	public static function upload_hint() {
		return implode( ', ', array_map( 'strtoupper', Source_Files::allowed_extensions() ) );
	}
}
