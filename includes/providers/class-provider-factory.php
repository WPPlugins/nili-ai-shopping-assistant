<?php
/**
 * Resolves the configured provider.
 *
 * @package Nili
 */

namespace Nili\Providers;

use Nili\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * The only place that maps a provider id onto a concrete class.
 */
class Provider_Factory {

	/**
	 * Provider id to implementing class.
	 *
	 * @var array<string,string>
	 */
	private static $map = array(
		'nilicloud' => Nilicloud_Provider::class,
		'openai'    => Openai_Provider::class,
		'azure'     => Azure_Provider::class,
		'anthropic' => Anthropic_Provider::class,
	);

	/**
	 * Build the provider described by current settings.
	 *
	 * @return Provider_Interface
	 */
	public static function current() {
		$provider = Settings::get( 'provider' );

		// The hosted service authenticates with a site token rather than an AI
		// key, so it draws its credential from a different setting.
		$credential = 'nilicloud' === $provider
			? (string) Settings::get( 'cloud_token' )
			: Settings::api_key();

		return self::make( $provider, $credential, self::config_from_settings() );
	}

	/**
	 * Build an arbitrary provider.
	 *
	 * Unknown ids fall back to OpenAI rather than fataling, so a corrupted
	 * option never takes the front end down.
	 *
	 * @param string $id      Provider id.
	 * @param string $api_key Credential.
	 * @param array  $config  Provider-specific settings.
	 * @return Provider_Interface
	 */
	public static function described() {
		return self::make( (string) Settings::get( 'provider' ), '', self::config_from_settings() );
	}

	public static function make( $id, $api_key, array $config = array() ) {
		$class = isset( self::$map[ $id ] ) ? self::$map[ $id ] : self::$map['openai'];

		return new $class( $api_key, $config );
	}

	/**
	 * Provider ids and labels for the setup wizard.
	 *
	 * @return array<string,string>
	 */
	public static function choices() {
		$choices = array();

		foreach ( array_keys( self::$map ) as $id ) {
			$provider       = self::make( $id, '' );
			$choices[ $id ] = $provider->label();
		}

		return $choices;
	}

	/**
	 * Extract the provider-relevant slice of settings.
	 *
	 * @return array
	 */
	private static function config_from_settings() {
		return array(
			'cloud_url'              => Settings::get( 'cloud_url' ),
			'azure_endpoint'         => Settings::get( 'azure_endpoint' ),
			'azure_chat_deployment'  => Settings::get( 'azure_chat_deployment' ),
			'azure_embed_deployment' => Settings::get( 'azure_embed_deployment' ),
			'azure_api_version'      => Settings::get( 'azure_api_version' ),
		);
	}

	/**
	 * Resolve the model the admin has chosen, or the provider default.
	 *
	 * @param string $kind chat|embed|vision.
	 * @return string
	 */
	public static function model_for( $kind ) {
		$map      = array(
			'chat'   => 'chat_model',
			'embed'  => 'embed_model',
			'vision' => 'vision_model',
		);
		$setting  = isset( $map[ $kind ] ) ? $map[ $kind ] : 'chat_model';
		$explicit = trim( (string) Settings::get( $setting ) );

		if ( '' !== $explicit ) {
			return $explicit;
		}

		$defaults = self::current()->default_models();

		return isset( $defaults[ $kind ] ) ? $defaults[ $kind ] : '';
	}
}
