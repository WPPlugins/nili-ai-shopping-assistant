<?php
/**
 * Option storage, defaults, and credential resolution.
 *
 * @package Nili
 */

namespace Nili;

defined( 'ABSPATH' ) || exit;

/**
 * Single source of truth for every configurable value.
 *
 * Settings are kept in one autoloaded option so the widget bootstrap costs one
 * cached read rather than a dozen.
 */
class Settings {

	const OPTION = 'nili_settings';

	const SECRETS_OPTION = 'nili_secrets';

	/**
	 * Runtime cache of the merged settings array.
	 *
	 * @var array|null
	 */
	private static $cache = null;

	private static $secrets = null;

	/**
	 * Provider credential constants, checked before the stored option.
	 *
	 * @var array<string,string>
	 */
	private static $key_constants = array(
		'openai'    => 'NILI_OPENAI_KEY',
		'azure'     => 'NILI_AZURE_KEY',
		'anthropic' => 'NILI_ANTHROPIC_KEY',
	);

	/**
	 * Shipping defaults for every setting.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			// Connection. On the hosted service the merchant sees neither.
			'provider'               => 'nilicloud',
			'api_key'                => '',

			/*
			 * cloud_token is issued at activation and scoped to this domain; it is not
			 * an AI key. cloud_url names a domain we own rather than the host beneath
			 * it, so moving host stays a DNS change.
			 */
			'cloud_url'              => 'https://api.nili.chat/v1',
			'cloud_token'            => '',
			'cloud_plan'             => '',
			'cloud_plan_label'       => '',
			'cloud_allowance'        => 0,
			'cloud_used'             => 0,
			'cloud_lost_at'          => 0,
			'cloud_status'           => '',
			'cloud_embeddings'       => false,
			'cloud_search'           => '',
			'cloud_search_latest'    => '',
			/*
			 * Stored rather than fetched on demand, so an outage cannot take a paying
			 * customer's features away. Empty is the free set.
			 */
			'cloud_features'         => array(),
			/*
			 * Kept only so the field can show what was entered; the plan it maps to is
			 * decided by the service.
			 */
			'license_key'            => '',

			'chat_model'             => '',
			'embed_model'            => '',
			'vision_model'           => '',
			'azure_endpoint'         => '',
			'azure_chat_deployment'  => '',
			'azure_embed_deployment' => '',
			'azure_api_version'      => '2024-10-21',

			// Persona.
			'assistant_name'         => 'Nili',
			'welcome_message'        => '',
			'tone'                   => 'friendly',
			'custom_instructions'    => '',

			// Appearance.
			'accent_color'           => '#6366f1',
			'position'               => 'bottom-right',
			'color_scheme'           => 'auto',
			'launcher_label'         => '',
			// Off by default. A "Powered by" credit on the shopper-facing widget
			// may only appear if the shop owner deliberately turns it on, per the
			// WordPress.org guidelines on attribution.
			'show_badge'             => false,
			'widget_skin'            => 'glass',
			'launcher_style'         => 'bubble',

			// Behaviour.
			'suggestions'            => array(),
			'launcher_questions'     => array(),
			'vision_enabled'         => true,
			'ability_basket'         => false,
			'ability_orders_customers' => false,
			'ability_orders_guests'  => false,
			'ability_purchase_help'  => false,
			'ability_suggest'        => false,
			'ability_suggest_category' => false,
			'ability_compare'        => false,
			'ability_guided_finder'  => false,
			'ability_back_in_stock'  => false,
			'ability_returns'        => false,
			'ability_ai_readable'    => false,
			'ability_search_rescue'  => false,
			'alerts_enabled'         => true,

			// Proactive opener: a one-time nudge above the launcher.
			'proactive_enabled'      => false,
			'proactive_delay'        => 12,
			'proactive_message'      => '',
			'visibility'             => 'everyone',
			'page_scope'             => 'all',
			'scoped_pages'           => array(),
			'consent_required'       => true,
			'privacy_url'            => '',

			/*
			 * Off by default: a banner appearing on the day a shop updates a plugin is a
			 * plugin changing the shopfront without permission.
			 */
			'cookie_banner'          => false,
			'cookie_style'           => 'bar',
			'cookie_theme'           => 'dark',
			'cookie_message'         => '',
			'cookie_policy_url'      => '',
			'cookie_categories'      => array( 'marketing', 'analytics' ),
			'cookie_show_reject'     => true,
			/*
			 * Blocking is the half of consent that can break a shop, so it is a separate
			 * switch from the notice.
			 */
			'cookie_blocking'        => false,
			'cookie_consent_mode'    => true,
			'cookie_log_consent'     => true,
			'cookie_eu_only'         => false,
			'cookie_us_optout'       => false,
			'cookie_gpc'             => true,
			'cookie_reopen'          => true,
			'cookie_reload'          => false,
			'cookie_days'            => 180,
			'cookie_reject_days'     => 180,
			'cookie_revision'        => 0,

			// Cost control.
			'rate_limit_messages'    => 15,
			'rate_limit_window'      => 300,
			'rate_limit_daily_per_ip' => 60,
			'daily_cap'              => 500,
			'daily_cap_mode'         => '',
			'feedback_retention_days' => 90,

			/*
			 * Off until an address is given: an offer to pass a question on that goes
			 * nowhere is worse than no offer. Triggered by retrieval confidence, see
			 * Retriever::grounded().
			 */
			'handoff_enabled'         => false,
			'handoff_email'           => '',
			'handoff_prompt'          => '',
			'kill_switch'            => false,

			// Knowledge.
			'refresh_schedule'       => 'daily',
			'index_products'         => true,
			'index_pages'            => true,
			'index_posts'            => false,
			'max_context_chunks'     => 8,

			// Internal state.
			'setup_complete'         => false,
			'db_version'             => 0,
		);
	}

	/**
	 * Read the full settings array with defaults applied.
	 *
	 * @return array
	 */
	public static function all() {
		return array_merge( self::open(), self::secrets() );
	}

	private static function open() {
		if ( null === self::$cache ) {
			$stored      = get_option( self::OPTION, array() );
			self::$cache = wp_parse_args( is_array( $stored ) ? array_diff_key( $stored, array_flip( self::secret_keys() ) ) : array(), self::defaults() );
		}

		return self::$cache;
	}

	private static function secrets() {
		if ( null === self::$secrets ) {
			$names         = array_flip( self::secret_keys() );
			$legacy        = get_option( self::OPTION, array() );
			$stored        = get_option( self::SECRETS_OPTION, array() );
			self::$secrets = array_merge(
				array_intersect_key( is_array( $legacy ) ? $legacy : array(), $names ),
				array_intersect_key( is_array( $stored ) ? $stored : array(), $names )
			);
		}

		return self::$secrets;
	}

	/**
	 * Settings that hold a credential.
	 *
	 * @return array<string>
	 */
	public static function secret_keys() {
		return array( 'api_key', 'cloud_token', 'license_key' );
	}

	/**
	 * The settings as they may be sent to a browser.
	 *
	 * Every credential is replaced with a flag saying whether one is stored.
	 * The admin screens only ever need to know that much, they render a
	 * placeholder, never the value, so sending the real thing put two working
	 * credentials into the network log, browser memory and the reach of any
	 * extension with host permissions, in exchange for nothing.
	 *
	 * @return array
	 */
	public static function for_client() {
		$safe = self::all();

		foreach ( self::secret_keys() as $key ) {
			if ( ! array_key_exists( $key, $safe ) ) {
				continue;
			}

			$safe[ $key . '_set' ] = '' !== trim( (string) $safe[ $key ] );
			$safe[ $key ]          = '';
		}

		return $safe;
	}

	/**
	 * Read a single setting.
	 *
	 * @param string $key     Setting name.
	 * @param mixed  $fallback Value returned when the key is unknown.
	 * @return mixed
	 */
	public static function get( $key, $fallback = null ) {
		/*
		 * NILI_PROVIDER is the only way to choose a different AI service. A constant
		 * rather than a setting: it is a deployment decision, it survives a settings
		 * reset, and it lives in a file rather than a database.
		 */
		if ( 'provider' === $key && defined( 'NILI_PROVIDER' ) && constant( 'NILI_PROVIDER' ) ) {
			$named = sanitize_key( (string) constant( 'NILI_PROVIDER' ) );

			// An unknown name would take the assistant off the air entirely, so
			// a typo falls back to the service that always works.
			if ( array_key_exists( $named, Providers\Provider_Factory::choices() ) ) {
				return $named;
			}
		}

		$all = in_array( $key, self::secret_keys(), true ) ? self::all() : self::open();

		return array_key_exists( $key, $all ) ? $all[ $key ] : $fallback;
	}

	/**
	 * Merge a partial array of settings and persist.
	 *
	 * @param array $changes Key/value pairs to write.
	 * @return void
	 */
	public static function update( array $changes ) {
		$merged  = array_merge( self::stored(), $changes );
		$secrets = array_intersect_key( $merged, array_flip( self::secret_keys() ) );
		$public  = array_diff_key( $merged, $secrets );

		foreach ( self::secret_keys() as $name ) {
			$public[ $name . '_set' ] = '' !== trim( (string) ( $secrets[ $name ] ?? '' ) );
		}

		update_option( self::OPTION, $public, true );

		if ( false === get_option( self::SECRETS_OPTION, false ) ) {
			add_option( self::SECRETS_OPTION, $secrets, '', false );
		} else {
			update_option( self::SECRETS_OPTION, $secrets, false );
		}

		self::$cache   = wp_parse_args( $public, self::defaults() );
		self::$secrets = $secrets;
	}

	public static function stored() {
		global $wpdb;

		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) || ! isset( $wpdb->options ) ) {
			return self::all();
		}

		$read = static function ( $name ) use ( $wpdb ) {
			$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			$value = null === $raw ? array() : maybe_unserialize( $raw );

			return is_array( $value ) ? $value : array();
		};

		return wp_parse_args( array_merge( $read( self::OPTION ), $read( self::SECRETS_OPTION ) ), self::defaults() );
	}

	/**
	 * Drop the runtime cache. Used by tests and after imports.
	 *
	 * @return void
	 */
	public static function flush() {
		self::$cache   = null;
		self::$secrets = null;
	}

	/**
	 * Resolve the provider credential.
	 *
	 * A wp-config.php constant wins over the stored option, it is the only way
	 * to keep the key out of reach of other administrators.
	 *
	 * @return string
	 */
	public static function api_key() {
		$provider = self::get( 'provider' );

		if ( defined( 'NILI_API_KEY' ) && constant( 'NILI_API_KEY' ) ) {
			return (string) constant( 'NILI_API_KEY' );
		}

		if ( isset( self::$key_constants[ $provider ] ) ) {
			$constant = self::$key_constants[ $provider ];
			if ( defined( $constant ) && constant( $constant ) ) {
				return (string) constant( $constant );
			}
		}

		return (string) self::get( 'api_key' );
	}

	/**
	 * Whether the credential comes from a constant, in which case the settings
	 * field is displayed read-only.
	 *
	 * @return bool
	 */
	public static function key_is_locked() {
		if ( defined( 'NILI_API_KEY' ) && constant( 'NILI_API_KEY' ) ) {
			return true;
		}

		$provider = self::get( 'provider' );
		if ( isset( self::$key_constants[ $provider ] ) ) {
			$constant = self::$key_constants[ $provider ];

			return defined( $constant ) && (bool) constant( $constant );
		}

		return false;
	}

	/**
	 * Whether the assistant has whatever credential its provider needs.
	 *
	 * On the hosted service that is a site token issued at activation; on
	 * bring-your-own-key it is the AI key. Callers should not care which.
	 *
	 * @return bool
	 */
	public static function has_credential() {
		$open = self::open();

		if ( 'nilicloud' === self::get( 'provider' ) ) {
			return array_key_exists( 'cloud_token_set', $open ) ? (bool) $open['cloud_token_set'] : '' !== trim( (string) self::get( 'cloud_token' ) );
		}

		if ( self::key_from_constant() ) {
			return true;
		}

		return array_key_exists( 'api_key_set', $open ) ? (bool) $open['api_key_set'] : '' !== self::api_key();
	}

	public static function backfill_flags() {
		if ( ! array_key_exists( 'cloud_token_set', self::open() ) ) {
			self::update( array() );
		}
	}

	private static function key_from_constant() {
		if ( defined( 'NILI_API_KEY' ) && constant( 'NILI_API_KEY' ) ) {
			return true;
		}

		$provider = self::get( 'provider' );

		return isset( self::$key_constants[ $provider ] ) && defined( self::$key_constants[ $provider ] ) && constant( self::$key_constants[ $provider ] );
	}

	/**
	 * True once the assistant is connected and has read the store.
	 *
	 * @return bool
	 */
	public static function is_ready() {
		return self::has_credential() && (bool) self::get( 'setup_complete' );
	}

	/**
	 * Panel appearances the merchant can choose between.
	 *
	 * Classic exists for more than taste: frosted glass depends on
	 * backdrop-filter and costs compositing work on weak hardware, so a solid,
	 * high-contrast option is the accessible and dependable fallback.
	 *
	 * @return array<string,array>
	 */
	public static function skins() {
		/*
		 * Three skins, each a genuinely different decision about how much the panel
		 * should assert itself.
		 */
		$skins = array(
			'glass'  => array(
				'label' => __( 'Glass', 'nili-ai-shopping-assistant' ),
				'note'  => __( 'Frosted and translucent. Modern and light-touch.', 'nili-ai-shopping-assistant' ),
			),
			'modern' => array(
				'label' => __( 'Soft', 'nili-ai-shopping-assistant' ),
				'note'  => __( 'Rounded, warm and friendly, with a coloured header.', 'nili-ai-shopping-assistant' ),
			),
			'quiet'  => array(
				'label' => __( 'Quiet', 'nili-ai-shopping-assistant' ),
				'note'  => __( 'No panel at all. The conversation floats over your page above a slim typing bar, and a click anywhere closes it.', 'nili-ai-shopping-assistant' ),
			),
		);

		/*
		 * Halo is built and works, but its product carousel and motion are not
		 * finished, so it is not offered for sale yet. Putting it back is this one
		 * entry. A shop already set to Halo keeps it.
		 */
		if ( 'halo' === self::get( 'widget_skin' ) || ( defined( 'NILI_PREVIEW_HALO' ) && NILI_PREVIEW_HALO ) ) {
			$skins['halo'] = array(
				'label' => __( 'Halo', 'nili-ai-shopping-assistant' ),
				'note'  => __( 'A slim bar across the foot of the page. Still being worked on.', 'nili-ai-shopping-assistant' ),
			);
		}

		return $skins;
	}

	/**
	 * Launcher button styles.
	 *
	 * @return array<string,array>
	 */
	public static function launchers() {
		/* Four marks, from seven. The rest were decoration, or the same idea twice. */
		return array(
			'bubble' => array( 'label' => __( 'Chat bubble', 'nili-ai-shopping-assistant' ) ),
			'orb'    => array( 'label' => __( 'Nili orb', 'nili-ai-shopping-assistant' ) ),
			'liquid' => array( 'label' => __( 'Liquid', 'nili-ai-shopping-assistant' ) ),
			'pill'   => array( 'label' => __( 'Talk to Nili', 'nili-ai-shopping-assistant' ) ),
			'bar'    => array( 'label' => __( 'Search bar', 'nili-ai-shopping-assistant' ) ),
		);
	}

	/**
	 * The welcome line, falling back to a persona-aware default.
	 *
	 * @return string
	 */
	public static function welcome_message() {
		$stored = trim( (string) self::get( 'welcome_message' ) );
		if ( '' !== $stored ) {
			return $stored;
		}

		return sprintf(
			/* translators: %s: assistant display name. */
			__( 'Hi, I am %s. Ask me anything about our products and I will find the right one for you.', 'nili-ai-shopping-assistant' ),
			self::get( 'assistant_name' )
		);
	}
}
