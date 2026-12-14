<?php
/**
 * Plugin Name:       Nili for WooCommerce: AI Shopping Assistant, Chatbot & Product Finder
 * Plugin URI:        https://nili.chat
 * Description:       Free AI shopping assistant and product finder. Answers shoppers from your own WooCommerce products and finds items by photo. No API key.
 * Version:           1.4.1
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Nili
 * Author URI:        https://nili.chat/about/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       nili-ai-shopping-assistant
 * Domain Path:       /languages
 *
 * WC requires at least: 7.0
 * WC tested up to:      11.2
 *
 * @package Nili
 */

defined( 'ABSPATH' ) || exit;

define( 'NILI_VERSION', '1.4.1' );
define( 'NILI_FILE', __FILE__ );
define( 'NILI_DIR', plugin_dir_path( __FILE__ ) );
define( 'NILI_URL', plugin_dir_url( __FILE__ ) );
define( 'NILI_BASENAME', plugin_basename( __FILE__ ) );

/**
 * A cache-busting version for one of our own asset files.
 *
 * The plugin version alone is not enough. Two builds can carry the same
 * version while the scripts inside them differ, and a browser holding the
 * older copy has no way to know, because the URL it already fetched has not
 * changed. That failure is silent and looks exactly like a broken feature:
 * the markup is the new one, the behaviour is the old one, and nothing in
 * the console says so. The file's timestamp changes whenever the file does,
 * so it cannot disagree with the file it names.
 *
 * Falls back to the plugin version when the file cannot be read, which is
 * the old behaviour and never worse than it.
 *
 * @param string $relative Path inside the plugin directory.
 * @return string
 */
if ( ! function_exists( 'nili_asset_version' ) ) {
	/**
	 * See above.
	 *
	 * Guarded because a redeclared function is a fatal error, and a fatal
	 * error here takes the whole site down rather than one plugin. No other
	 * plugin should ever claim this name, but a white screen is a far worse
	 * outcome than a cache-buster we did not write.
	 *
	 * @param string $relative Path inside the plugin directory.
	 * @return string
	 */
	function nili_asset_version( $relative ) {
		$stamp = @filemtime( NILI_DIR . $relative ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A missing asset is already handled by the fallback; a warning would only add noise.

		return $stamp ? NILI_VERSION . '.' . $stamp : NILI_VERSION;
	}
}

if ( ! function_exists( 'nili_asset' ) ) {
	function nili_asset( $relative ) {
		if ( defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ) {
			return $relative;
		}

		$min = preg_replace( '/\.(js|css)$/', '.min.$1', $relative );

		if ( ! is_readable( NILI_DIR . $min ) ) {
			return $relative;
		}

		$source = @filemtime( NILI_DIR . $relative ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		return ( false === $source || @filemtime( NILI_DIR . $min ) >= $source ) ? $min : $relative; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}
}

/**
 * Bail loudly but harmlessly on unsupported PHP rather than fataling on parse.
 *
 * Everything below this guard is PHP 7.4-compatible, but a store on 7.2 would
 * still hit runtime errors deeper in, so we stop at the door.
 */
if ( version_compare( PHP_VERSION, '7.4', '<' ) ) {
	add_action(
		'admin_notices',
		static function () {
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %s: current PHP version. */
						__( 'Nili requires PHP 7.4 or newer. This site is running PHP %s, so the plugin has not been loaded.', 'nili-ai-shopping-assistant' ),
						PHP_VERSION
					)
				)
			);
		}
	);
	return;
}

require_once NILI_DIR . 'includes/class-autoloader.php';
Nili\Autoloader::register();

register_activation_hook( __FILE__, array( 'Nili\\Activator', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Nili\\Activator', 'deactivate' ) );

/**
 * Main plugin instance.
 *
 * @return Nili\Plugin
 */
function nili() {
	return Nili\Plugin::instance();
}

add_action( 'plugins_loaded', 'nili', 5 );

// Declare compatibility with WooCommerce High-Performance Order Storage.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', NILI_FILE, true );
		}
	}
);
