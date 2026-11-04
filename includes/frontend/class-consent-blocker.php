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
	 * @var array<string>
	 */
	const EXECUTABLE = array( '', 'text/javascript', 'application/javascript', 'application/x-javascript', 'text/ecmascript', 'application/ecmascript', 'module' );

	/**
	 * @var array<string>
	 */
	const FRAME_SOURCES = array( 'src', 'data-src', 'data-lazy-src', 'data-rocket-src', 'data-litespeed-src' );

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
			if ( self::is_exempt_admin() ) {
				nocache_headers();

				if ( ! defined( 'DONOTCACHEPAGE' ) ) {
					define( 'DONOTCACHEPAGE', true );
				}
			}

			return;
		}

		ob_start( array( $this, 'filter' ) );
	}

	/**
	 * @return bool
	 */
	private static function is_exempt_admin() {
		return Consent::is_enabled()
			&& Settings::get( 'cookie_blocking' )
			&& ! is_admin()
			&& current_user_can( 'manage_options' )
			&& ! Widget_Loader::is_preview();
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

		return $this->hold( $html );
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

			foreach ( Consent_Services::patterns( $service, array( 'match', 'frames', 'beacon' ) ) as $needle ) {
				$needles[] = $needle;
			}
		}

		return array_unique( array_filter( $needles ) );
	}

	/**
	 * @param string $html Page HTML.
	 * @return string
	 */
	private function hold( $html ) {
		$attrs  = '((?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+)';
		$script = '((?:[^<]++|<(?!/script))*+)';
		$frame  = '((?:[^<]++|<(?!/iframe))*+)';

		$pattern = '#<!--(?:[^-]++|-(?!->))*+-->'
			. '|<style\b(?:[^<]++|<(?!/style))*+</style\s*>'
			. '|<textarea\b(?:[^<]++|<(?!/textarea))*+</textarea\s*>'
			. '|<script\b' . $attrs . '>' . $script . '</script\s*>'
			. '|<iframe\b' . $attrs . '>' . $frame . '</iframe\s*>'
			. '|<img\b' . $attrs . '>#i';

		$out = preg_replace_callback(
			$pattern,
			function ( $m ) {
				$tag = strtolower( substr( $m[0], 0, 4 ) );

				if ( '<scr' === $tag ) {
					return $this->hold_script( $m[0], $m[1], $m[2] );
				}

				if ( '<ifr' === $tag ) {
					return $this->hold_frame( $m[0], $m[3], $m[4] );
				}

				if ( '<img' === $tag ) {
					return $this->hold_beacon( $m[0], $m[5] );
				}

				return $m[0];
			},
			$html
		);

		if ( null === $out ) {
			if ( class_exists( '\\Nili\\Logger' ) ) {
				\Nili\Logger::debug( 'Consent holding skipped a page: the page could not be read.', array( 'error' => preg_last_error() ) );
			}

			return $html;
		}

		return $out;
	}

	/**
	 * @param string $attrs Everything between the tag name and the closing bracket.
	 * @return array<int,array{name:string,value:string,raw:string}>
	 */
	private static function attributes( $attrs ) {
		$list = array();

		preg_match_all(
			'#([^\s=/"\'>]++)(?:\s*+=\s*+(?:"([^"]*+)"|\'([^\']*+)\'|([^\s"\'>]++)))?+#',
			$attrs,
			$found,
			PREG_SET_ORDER
		);

		foreach ( $found as $item ) {
			$value = '';

			foreach ( array( 2, 3, 4 ) as $group ) {
				if ( isset( $item[ $group ] ) && '' !== $item[ $group ] ) {
					$value = $item[ $group ];
				}
			}

			$list[] = array(
				'name'  => strtolower( $item[1] ),
				'value' => $value,
				'raw'   => $item[0],
			);
		}

		return $list;
	}

	/**
	 * @param array  $list From attributes().
	 * @param string $name Attribute name.
	 * @return string|null
	 */
	private static function attribute( array $list, $name ) {
		foreach ( $list as $item ) {
			if ( $name === $item['name'] ) {
				return $item['value'];
			}
		}

		return null;
	}

	/**
	 * @param array         $list    From attributes().
	 * @param array<string> $without Names to drop.
	 * @return string
	 */
	private static function rebuild( array $list, array $without ) {
		$out = '';

		foreach ( $list as $item ) {
			if ( ! in_array( $item['name'], $without, true ) ) {
				$out .= ' ' . $item['raw'];
			}
		}

		return $out;
	}

	/**
	 * @param string $value Attribute text as it appeared in the page.
	 * @return string
	 */
	private static function quoted( $value ) {
		return str_replace( '"', '&quot;', $value );
	}

	/**
	 * @param string|null $service Service id.
	 * @return array|null
	 */
	private static function definition( $service ) {
		$definition = $service ? Consent_Services::get( $service ) : null;

		if ( ! $definition || in_array( $definition['category'], self::ALWAYS_ALLOWED, true ) ) {
			return null;
		}

		return $definition;
	}

	/**
	 *
	 * A blocked script keeps its src and its attributes; only its type changes,
	 * to one no browser will execute. That matters for putting it back: the
	 * browser has to be able to run the original tag unchanged once consent
	 * arrives, and a script whose src we had moved elsewhere would need
	 * reassembling from parts.
	 *
	 * @param string $whole The whole tag.
	 * @param string $attrs Its attributes.
	 * @param string $inner Its body.
	 * @return string
	 */
	private function hold_script( $whole, $attrs, $inner ) {
		$list = self::attributes( $attrs );

		if ( null !== self::attribute( $list, 'data-nili-consent' ) ) {
			return $whole;
		}

		$type = (string) self::attribute( $list, 'type' );

		if ( ! in_array( strtolower( trim( $type ) ), self::EXECUTABLE, true ) ) {
			return $whole;
		}

		$src = self::attribute( $list, 'src' );

		/*
		 * Inline snippets matter as much as external files: the usual
		 * Google Tag Manager and Meta Pixel installations are a block of
		 * inline JavaScript that loads the real script itself. Blocking
		 * only tags with a src would let both straight through.
		 */
		$service = null !== $src && '' !== $src
			? Consent_Services::identify( html_entity_decode( $src, ENT_QUOTES ) )
			: Consent_Services::identify_inline( $inner );

		$definition = self::definition( $service );

		if ( ! $definition ) {
			return $whole;
		}

		return sprintf(
			'<script type="text/plain" data-nili-consent="%s" data-nili-category="%s" data-nili-type="%s"%s>%s</script>',
			esc_attr( $service ),
			esc_attr( $definition['category'] ),
			esc_attr( '' === $type ? 'application/javascript' : $type ),
			self::rebuild( $list, array( 'type' ) ),
			$inner
		);
	}

	/**
	 *
	 * An embedded video that silently fails to appear reads as a broken site,
	 *
	 * @param string $whole The whole tag.
	 * @param string $attrs Its attributes.
	 * @param string $inner Anything between the tags.
	 * @return string
	 */
	private function hold_frame( $whole, $attrs, $inner ) {
		$list = self::attributes( $attrs );

		if ( null !== self::attribute( $list, 'data-nili-consent' ) ) {
			return $whole;
		}

		$address = null;
		$service = null;

		foreach ( self::FRAME_SOURCES as $name ) {
			$value = self::attribute( $list, $name );

			if ( null === $value || '' === $value ) {
				continue;
			}

			$service = Consent_Services::identify_frame( html_entity_decode( $value, ENT_QUOTES ) );

			if ( $service ) {
				$address = $value;
				break;
			}
		}

		$definition = self::definition( $service );

		if ( ! $definition ) {
			return $whole;
		}

		return sprintf(
			'<iframe data-nili-consent="%s" data-nili-category="%s" data-nili-src="%s" srcdoc="%s"%s>%s</iframe>',
			esc_attr( $service ),
			esc_attr( $definition['category'] ),
			self::quoted( $address ),
			esc_attr( self::placeholder( $definition ) ),
			self::rebuild( $list, array_merge( self::FRAME_SOURCES, array( 'srcdoc' ) ) ),
			$inner
		);
	}

	/**
	 * @param string $whole The whole tag.
	 * @param string $attrs Its attributes.
	 * @return string
	 */
	private function hold_beacon( $whole, $attrs ) {
		$list = self::attributes( $attrs );
		$src  = self::attribute( $list, 'src' );

		if ( null === $src || '' === $src || null !== self::attribute( $list, 'data-nili-consent' ) ) {
			return $whole;
		}

		$service    = Consent_Services::identify_beacon( html_entity_decode( $src, ENT_QUOTES ) );
		$definition = self::definition( $service );

		if ( ! $definition ) {
			return $whole;
		}

		return sprintf(
			'<img data-nili-consent="%s" data-nili-category="%s" data-nili-src="%s"%s>',
			esc_attr( $service ),
			esc_attr( $definition['category'] ),
			self::quoted( $src ),
			self::rebuild( $list, array( 'src', 'srcset' ) )
		);
	}

	/**
	 * @param array $definition Service definition.
	 * @return string
	 */
	private static function placeholder( array $definition ) {
		$kind = (string) ( $definition['embed'] ?? '' );
		$host = (string) $definition['name'];

		if ( 'video' === $kind ) {
			/* translators: %s: service that hosts the video, such as YouTube. */
			$text   = sprintf( __( 'This video is hosted by %s, which may store cookies on your device.', 'nili-ai-shopping-assistant' ), $host );
			$button = __( 'Load video', 'nili-ai-shopping-assistant' );
		} elseif ( 'map' === $kind ) {
			/* translators: %s: service that hosts the map, such as Google Maps. */
			$text   = sprintf( __( 'This map is hosted by %s, which may store cookies on your device.', 'nili-ai-shopping-assistant' ), $host );
			$button = __( 'Load map', 'nili-ai-shopping-assistant' );
		} else {
			/* translators: %s: service that hosts the content. */
			$text   = sprintf( __( 'This content is hosted by %s, which may store cookies on your device.', 'nili-ai-shopping-assistant' ), $host );
			$button = __( 'Load content', 'nili-ai-shopping-assistant' );
		}

		$style = 'html,body{height:100%;margin:0}'
			. 'body{display:grid;place-items:center;box-sizing:border-box;padding:16px;background:#eceef1;color:#1b1f27;'
			. 'font:14px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Arial,sans-serif;text-align:center}'
			. 'p{margin:0 0 12px;max-width:42ch}'
			. 'div{display:flex;flex-wrap:wrap;gap:8px;justify-content:center}'
			. 'button{appearance:none;border:0;border-radius:8px;padding:9px 16px;font:inherit;font-weight:600;cursor:pointer;background:#1b1f27;color:#fff}'
			. 'button+button{background:#fff;color:#1b1f27;box-shadow:inset 0 0 0 1px #1b1f27}'
			. 'button:focus-visible{outline:2px solid #2d5bd0;outline-offset:2px}'
			. '@media (prefers-color-scheme:dark){body{background:#23262c;color:#f2f2f4}button{background:#f2f2f4;color:#16161a}button+button{background:#23262c;color:#f2f2f4;box-shadow:inset 0 0 0 1px #f2f2f4}}';

		return sprintf(
			'<!doctype html><html lang="%s" dir="%s"><head><meta charset="utf-8"><title>%s</title><style>%s</style></head><body><main><p>%s</p><div><button type="button" data-nili-load>%s</button><button type="button" data-nili-open>%s</button></div></main></body></html>',
			esc_attr( (string) get_bloginfo( 'language' ) ),
			is_rtl() ? 'rtl' : 'ltr',
			esc_html( $button ),
			$style,
			esc_html( $text ),
			esc_html( $button ),
			esc_html__( 'Manage preferences', 'nili-ai-shopping-assistant' )
		);
	}
}
