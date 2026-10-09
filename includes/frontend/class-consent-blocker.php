<?php
/**
 * Stops third-party scripts running before the visitor has agreed.
 *
 * This is the half of consent that does something. A notice that asks
 * permission while Google Analytics has already loaded is decoration.
 *
 * Two decisions shape the implementation.
 *
 * **Always block, then unblock in the browser.** Checking the consent cookie
 * in PHP breaks on any cached site: the first visitor's answer would be baked
 * into the HTML everyone else receives. Instead the markup is identical for
 * everyone, every matched tag ships inert, and the browser activates what this
 * visitor agreed to. Cache-safe by construction.
 *
 * **Only touch what is recognised.** Nothing is rewritten unless its source
 * matches a service in Consent_Services. A broken checkout is worse for a shop
 * than an undeclared cookie, so the failure mode is chosen: miss a tracker
 * rather than break a page.
 *
 * @package Nili
 */

namespace Nili\Frontend;

use Nili\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Rewrites third-party tags so they cannot run until consent allows it.
 */
class Consent_Blocker {

	/**
	 * Categories that never need permission.
	 *
	 * @var array<string>
	 */
	const ALWAYS_ALLOWED = array( 'essential' );

	/**
	 * Hook into the page render.
	 */
	public function __construct() {
		add_action( 'template_redirect', array( $this, 'start' ), 1 );
	}

	/**
	 * Whether blocking should run on this request.
	 *
	 * @return bool
	 */
	public static function is_active() {
		if ( ! Consent::is_enabled() || ! Settings::get( 'cookie_blocking' ) ) {
			return false;
		}

		// Never on anything that is not a page a visitor is reading.
		if ( is_admin() || wp_doing_ajax() || is_feed() || is_embed() ) {
			return false;
		}

		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return false;
		}

		if ( defined( 'DOING_CRON' ) && DOING_CRON ) {
			return false;
		}

		/*
		 * An administrator editing the site is not a shopper. Blocking their
		 * page builder's embeds would look like the plugin breaking the editor,
		 * and nothing is being tracked for them worth defending.
		 */
		if ( current_user_can( 'manage_options' ) && ! Widget_Loader::is_preview() ) {
			return false;
		}

		return true;
	}

	/**
	 * Begin buffering the page so third-party tags can be rewritten.
	 *
	 * @return void
	 */
	public function start() {
		if ( ! self::is_active() ) {
			return;
		}

		ob_start( array( $this, 'filter' ) );
	}

	/**
	 * Rewrite recognised third-party tags so they do not execute.
	 *
	 * @param string $html The whole page.
	 * @return string
	 */
	public function filter( $html ) {
		// Anything at all going wrong here must return the page untouched. A
		// consent feature is not worth a white screen.
		try {
			return $this->rewrite( $html );
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
			return $html;
		}
	}

	/**
	 * The rewrite itself.
	 *
	 * @param string $html The whole page.
	 * @return string
	 */
	private function rewrite( $html ) {
		if ( ! is_string( $html ) || '' === $html ) {
			return $html;
		}

		$needles = $this->needles();

		if ( ! $needles ) {
			return $html;
		}

		/*
		 * Cheap check before an expensive one. Most pages contain none of these
		 * domains, and running several regular expressions over every page of
		 * every shop to discover that would be a tax on people who have no
		 * trackers at all.
		 */
		$found = false;

		foreach ( $needles as $needle ) {
			if ( false !== stripos( $html, $needle ) ) {
				$found = true;
				break;
			}
		}

		if ( ! $found ) {
			return $html;
		}

		$html = $this->block_scripts( $html );
		$html = $this->block_iframes( $html );

		return $html;
	}

	/**
	 * Every source fragment worth looking for.
	 *
	 * @return array<string>
	 */
	private function needles() {
		$needles = array();

		foreach ( Consent_Services::all() as $service ) {
			if ( in_array( $service['category'], self::ALWAYS_ALLOWED, true ) ) {
				continue;
			}

			foreach ( (array) $service['match'] as $needle ) {
				$needles[] = $needle;
			}
		}

		return array_unique( array_filter( $needles ) );
	}

	/**
	 * Make matching script tags inert.
	 *
	 * A blocked script keeps its src and its attributes; only its type changes,
	 * to one no browser will execute. That matters for putting it back: the
	 * browser has to be able to run the original tag unchanged once consent
	 * arrives, and a script whose src we had moved elsewhere would need
	 * reassembling from parts.
	 *
	 * @param string $html Page HTML.
	 * @return string
	 */
	private function block_scripts( $html ) {
		$out = preg_replace_callback(
			'#<script\b([^>]*)>(.*?)</script>#is',
			function ( $m ) {
				$attrs = $m[1];
				$inner = $m[2];

				// Already handled, or already inert.
				if ( false !== stripos( $attrs, 'data-nili-consent' ) ) {
					return $m[0];
				}

				$service = null;

				if ( preg_match( '#\bsrc\s*=\s*["\']([^"\']+)["\']#i', $attrs, $src ) ) {
					$service = Consent_Services::identify( $src[1] );
				}

				/*
				 * Inline snippets matter as much as external files: the usual
				 * Google Tag Manager and Meta Pixel installations are a block of
				 * inline JavaScript that loads the real script itself. Blocking
				 * only tags with a src would let both straight through.
				 */
				if ( ! $service && '' !== trim( $inner ) ) {
					$service = Consent_Services::identify( $inner );
				}

				if ( ! $service ) {
					return $m[0];
				}

				$definition = Consent_Services::get( $service );

				if ( ! $definition || in_array( $definition['category'], self::ALWAYS_ALLOWED, true ) ) {
					return $m[0];
				}

				// Remember the original type so it can be restored exactly.
				$original = 'application/javascript';

				if ( preg_match( '#\btype\s*=\s*["\']([^"\']+)["\']#i', $attrs, $type ) ) {
					$original = $type[1];
					$attrs    = (string) preg_replace( '#\btype\s*=\s*["\'][^"\']*["\']#i', '', $attrs );
				}

				return sprintf(
					'<script type="text/plain" data-nili-consent="%s" data-nili-category="%s" data-nili-type="%s"%s>%s</script>',
					esc_attr( $service ),
					esc_attr( $definition['category'] ),
					esc_attr( $original ),
					$attrs,
					$inner
				);
			},
			$html
		);

		return null === $out ? $html : $out;
	}

	/**
	 * Hold back matching iframes, and say why the space is empty.
	 *
	 * An embedded video that silently fails to appear reads as a broken site,
	 * so the frame is replaced with a note explaining what is missing and a
	 * button that loads it. That button is also consent, clicking it is the
	 * visitor asking for this specific thing.
	 *
	 * @param string $html Page HTML.
	 * @return string
	 */
	private function block_iframes( $html ) {
		$out = preg_replace_callback(
			'#<iframe\b([^>]*)>\s*</iframe>#is',
			function ( $m ) {
				$attrs = $m[1];

				if ( false !== stripos( $attrs, 'data-nili-consent' ) ) {
					return $m[0];
				}

				if ( ! preg_match( '#\bsrc\s*=\s*["\']([^"\']+)["\']#i', $attrs, $src ) ) {
					return $m[0];
				}

				$service = Consent_Services::identify( $src[1] );

				if ( ! $service ) {
					return $m[0];
				}

				$definition = Consent_Services::get( $service );

				if ( ! $definition || in_array( $definition['category'], self::ALWAYS_ALLOWED, true ) ) {
					return $m[0];
				}

				// The address moves out of src so nothing is requested, and
				// comes back when the category is allowed.
				$held = (string) preg_replace( '#\bsrc\s*=\s*["\'][^"\']*["\']#i', '', $attrs );

				return sprintf(
					'<iframe data-nili-consent="%s" data-nili-category="%s" data-nili-src="%s"%s></iframe>',
					esc_attr( $service ),
					esc_attr( $definition['category'] ),
					esc_url( $src[1] ),
					$held
				);
			},
			$html
		);

		return null === $out ? $html : $out;
	}
}
