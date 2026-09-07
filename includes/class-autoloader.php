<?php
/**
 * Maps the Nili namespace onto WordPress-style filenames.
 *
 * @package Nili
 */

namespace Nili;

defined( 'ABSPATH' ) || exit;

/**
 * Translates Nili\Providers\Openai_Provider into
 * includes/providers/class-openai-provider.php.
 */
class Autoloader {

	const PREFIX = 'Nili\\';

	/**
	 * Hook the autoloader onto the SPL stack.
	 *
	 * @return void
	 */
	public static function register() {
		spl_autoload_register( array( __CLASS__, 'load' ) );
	}

	/**
	 * Resolve and require a class file.
	 *
	 * @param string $class_name Fully qualified class name.
	 * @return void
	 */
	public static function load( $class_name ) {
		if ( 0 !== strpos( $class_name, self::PREFIX ) ) {
			return;
		}

		$relative = substr( $class_name, strlen( self::PREFIX ) );
		$segments = explode( '\\', $relative );
		$short    = array_pop( $segments );

		$path = NILI_DIR . 'includes/';
		foreach ( $segments as $segment ) {
			$path .= strtolower( str_replace( '_', '-', $segment ) ) . '/';
		}

		$path .= self::filename( $short );

		if ( is_readable( $path ) ) {
			require_once $path;
		}
	}

	/**
	 * Build a WPCS-style filename for a class, interface or trait.
	 *
	 * @param string $short Unqualified class name.
	 * @return string
	 */
	private static function filename( $short ) {
		$prefix = 'class-';

		if ( '_Interface' === substr( $short, -10 ) ) {
			$prefix = 'interface-';
			$short  = substr( $short, 0, -10 );
		} elseif ( '_Trait' === substr( $short, -6 ) ) {
			$prefix = 'trait-';
			$short  = substr( $short, 0, -6 );
		} elseif ( 'Abstract_' === substr( $short, 0, 9 ) ) {
			$prefix = 'abstract-';
			$short  = substr( $short, 9 );
		}

		return $prefix . strtolower( str_replace( '_', '-', $short ) ) . '.php';
	}
}
