<?php
/**
 * Looks at the site around Nili and warns about things that will hurt it.
 *
 * Not a check of Nili's own health, that is the catalogue's Health_Check. This
 * is about the ground Nili is standing on: configuration and other plugins that
 * are already fragile, where installing, updating or activating any plugin,
 * Nili included, is the thing that tips them over.
 *
 * Two rules keep this honest.
 *
 * **Advisory, never a hand on the wheel.** It reports and explains. It does not
 * modify another plugin's files, flip another plugin's settings, or block the
 * merchant from doing what they came to do. A plugin that reaches into other
 * plugins to "fix" the site is the same behaviour that causes half the problems
 * it would be trying to solve.
 *
 * **Cheap and safe to run.** Every detector is wrapped so a warning system can
 * never itself be what breaks a page, and each is a few reads, no network.
 *
 * @package Nili
 */

namespace Nili\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Environment and neighbour-plugin risk detection.
 */
class Site_Check {

	/**
	 * Where the full write-ups live, for a "read more" link.
	 */
	const DOCS_URL = 'https://nili.chat/docs/';

	const DISMISS_ACTION = 'nili_dismiss_site_check';

	const DISMISS_META = 'nili_site_check_dismissed';

	/**
	 * Register the admin-side surfaces: a WordPress Site Health test that keeps
	 * watching after setup, and a one-time cache so the same request does not
	 * run every detector twice.
	 *
	 * @return void
	 */
	public static function register() {
		add_filter( 'site_status_tests', array( __CLASS__, 'site_health_tests' ) );
		add_action( 'wp_ajax_' . self::DISMISS_ACTION, array( __CLASS__, 'dismiss' ) );
	}

	private static function findings_hash( $findings ) {
		$parts = array();

		foreach ( $findings as $finding ) {
			$parts[] = $finding['id'] . ':' . $finding['severity'];
		}

		sort( $parts );

		return md5( implode( '|', $parts ) );
	}

	public static function dismiss() {
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( self::DISMISS_ACTION, 'nonce', false ) ) {
			wp_send_json_error( array(), 403 );
		}

		$hash = isset( $_POST['hash'] ) ? sanitize_text_field( wp_unslash( $_POST['hash'] ) ) : '';

		update_user_meta( get_current_user_id(), self::DISMISS_META, $hash );

		wp_send_json_success();
	}

	/**
	 * Every finding worth showing, most severe first.
	 *
	 * A finding is an array: id, severity (high|medium|low), title, detail, and
	 * fix (already-escaped HTML the caller can print). Anything that throws is
	 * dropped rather than allowed to take the admin screen down with it.
	 *
	 * @return array<int,array<string,string>>
	 */
	public static function findings() {
		static $cache = null;

		if ( null !== $cache ) {
			return $cache;
		}

		$found = array();

		/*
		 * Only things that can actually break the site or hurt the assistant
		 * belong here. A missing optional dependency is not a fault to warn a
		 * merchant about, least of all a shop that does not sell products, so
		 * this list stays short on purpose.
		 */
		foreach ( array( 'check_elementor_css', 'check_site_address' ) as $detector ) {
			try {
				$result = self::$detector();

				if ( $result ) {
					$found[] = $result;
				}
			} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
				// A broken detector must never be louder than the problem it looks for.
				continue;
			}
		}

		$rank = array(
			'high'   => 0,
			'medium' => 1,
			'low'    => 2,
		);

		usort(
			$found,
			function ( $a, $b ) use ( $rank ) {
				return $rank[ $a['severity'] ] <=> $rank[ $b['severity'] ];
			}
		);

		$cache = $found;

		return $cache;
	}

	/**
	 * Elementor deletes its own custom-breakpoint CSS whenever ANY plugin or
	 * theme is installed, updated, activated or deactivated, and on such sites
	 * never rebuilds it until the next Site Settings save. Installing Nili is a
	 * trigger, so is every other plugin change, and the result is giant icons
	 * and a collapsed layout. Only sites on custom breakpoints are exposed.
	 *
	 * @return array<string,string>|null
	 */
	private static function check_elementor_css() {
		if ( ! class_exists( '\Elementor\Plugin' ) ) {
			return null;
		}

		$elementor = \Elementor\Plugin::$instance;

		if ( ! isset( $elementor->breakpoints )
			|| ! method_exists( $elementor->breakpoints, 'has_custom_breakpoints' )
			|| ! $elementor->breakpoints->has_custom_breakpoints() ) {
			return null;
		}

		$uploads = wp_upload_dir();
		$bundle  = trailingslashit( $uploads['basedir'] ) . 'elementor/css/custom-frontend.min.css';
		$missing = ! file_exists( $bundle );

		$fix  = '<p>' . esc_html__( 'This is an Elementor issue, not a Nili one, but changing any plugin is what sets it off. Two ways to protect the site:', 'nili-ai-shopping-assistant' ) . '</p>';
		$fix .= '<ol>';
		$fix .= '<li>' . esc_html__( 'In Elementor, open Tools then Regenerate Files & Data to rebuild the CSS now.', 'nili-ai-shopping-assistant' ) . '</li>';
		$fix .= '<li>' . esc_html__( 'To stop it recurring, add the small must-use plugin from our docs that rebuilds the CSS automatically, or reset your Elementor breakpoints to the defaults if the custom ones were not deliberate.', 'nili-ai-shopping-assistant' ) . '</li>';
		$fix .= '</ol>';

		return array(
			'id'       => 'elementor_css',
			'severity' => $missing ? 'high' : 'medium',
			'title'    => $missing
				? __( 'Elementor has lost its stylesheet', 'nili-ai-shopping-assistant' )
				: __( 'Elementor may drop its stylesheet when plugins change', 'nili-ai-shopping-assistant' ),
			'detail'   => $missing
				? __( 'Your site uses Elementor with custom breakpoints, and its generated CSS is currently missing, which shows as oversized icons and a broken layout. Elementor deletes this file whenever a plugin or theme changes and only rebuilds it when you save Site Settings.', 'nili-ai-shopping-assistant' )
				: __( 'Your site uses Elementor with custom breakpoints. Elementor deletes its generated CSS whenever any plugin or theme is installed, updated or activated, and rebuilds it only when you save Site Settings. Until then icons render oversized and the layout collapses.', 'nili-ai-shopping-assistant' ),
			'fix'      => $fix,
		);
	}

	/**
	 * A WordPress Address on a different host from the one being used to reach
	 * wp-admin is the classic redirect-loop setup, seen most on hosts that put
	 * the site on a temporary domain behind an HTTPS proxy. Activating a plugin
	 * did not cause it, but it is often noticed at the same time, so it is worth
	 * naming plainly.
	 *
	 * @return array<string,string>|null
	 */
	private static function check_site_address() {
		$home_host = (string) wp_parse_url( home_url(), PHP_URL_HOST );

		$served_host = isset( $_SERVER['HTTP_HOST'] )
			? strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) )
			: '';

		// Drop any port so :443 against a bare host is not read as a mismatch.
		$served_host = preg_replace( '/:\d+$/', '', $served_host );
		$home_host   = strtolower( preg_replace( '/:\d+$/', '', $home_host ) );

		if ( '' === $home_host || '' === $served_host || $home_host === $served_host ) {
			return null;
		}

		/*
		 * Some hosts park a new site on a temporary domain and leave the
		 * WordPress Address pointing at it. That is the strongest form of this
		 * problem, so it is called out as high rather than medium.
		 */
		$temp_markers = array( 'hostingersite.com', 'wpenginepowered.com', 'instawp.xyz', 'wpcomstaging.com', 'pantheonsite.io', 'kinsta.cloud', 'myftpupload.com', 'dreamhosters.com' );

		$looks_temporary = false;

		foreach ( $temp_markers as $marker ) {
			if ( false !== strpos( $home_host, $marker ) ) {
				$looks_temporary = true;
				break;
			}
		}

		$fix  = '<p>' . esc_html__( 'Open Settings then General and set both WordPress Address and Site Address to the address you actually use, or define WP_HOME and WP_SITEURL in wp-config.php. On a host that terminates HTTPS at a proxy, also honour the forwarded protocol so WordPress does not fight the proxy.', 'nili-ai-shopping-assistant' ) . '</p>';

		return array(
			'id'       => 'site_address',
			'severity' => $looks_temporary ? 'high' : 'medium',
			'title'    => __( 'Your site address may not match how the site is served', 'nili-ai-shopping-assistant' ),
			/* translators: 1: the configured WordPress Address host, 2: the host currently being used. */
			'detail'   => sprintf(
				__( 'Your WordPress Address is set to %1$s, but you are viewing the site at %2$s. A mismatch like this can send the site into a redirect loop, which looks like a plugin breaking the site when in fact the address is misconfigured.', 'nili-ai-shopping-assistant' ),
				'<code>' . esc_html( $home_host ) . '</code>',
				'<code>' . esc_html( $served_host ) . '</code>'
			),
			'fix'      => $fix,
		);
	}

	/**
	 * Print the advisory panel, or nothing when there is nothing to say.
	 *
	 * Rendered above setup so a real problem is seen before the merchant spends
	 * five minutes configuring an assistant on a site that is mid-break. It does
	 * not block: Nili shows nothing to shoppers until setup finishes anyway, so
	 * the safe thing is to inform loudly, not to bar the door.
	 *
	 * @return void
	 */
	public static function render_panel() {
		$findings = self::findings();

		if ( ! $findings ) {
			return;
		}

		$hash = self::findings_hash( $findings );

		if ( (string) get_user_meta( get_current_user_id(), self::DISMISS_META, true ) === $hash ) {
			return;
		}

		$class = array(
			'high'   => 'notice-error',
			'medium' => 'notice-warning',
			'low'    => 'notice-info',
		);

		echo '<div class="nili-site-check">';
		printf(
			'<button type="button" class="nili-site-check__dismiss" data-nili-dismiss data-nonce="%s" data-hash="%s" aria-label="%s" title="%s">&times;</button>',
			esc_attr( wp_create_nonce( self::DISMISS_ACTION ) ),
			esc_attr( $hash ),
			esc_attr__( 'Dismiss', 'nili-ai-shopping-assistant' ),
			esc_attr__( 'Dismiss', 'nili-ai-shopping-assistant' )
		);
		echo '<h2 class="nili-site-check__title">' . esc_html__( 'Before you continue: a look at your site', 'nili-ai-shopping-assistant' ) . '</h2>';
		echo '<p class="nili-site-check__lead">' . esc_html__( 'Nili checked the ground it is standing on and found something worth sorting out first. None of this is caused by Nili, but changing any plugin can surface it, so it is better seen now.', 'nili-ai-shopping-assistant' ) . '</p>';

		foreach ( $findings as $finding ) {
			$notice = isset( $class[ $finding['severity'] ] ) ? $class[ $finding['severity'] ] : 'notice-info';

			echo '<div class="notice ' . esc_attr( $notice ) . ' inline nili-site-check__item">';
			echo '<p><strong>' . esc_html( $finding['title'] ) . '</strong></p>';

			// detail carries <code> spans this class built and escaped itself.
			echo '<p>' . wp_kses( $finding['detail'], array( 'code' => array() ) ) . '</p>';

			if ( ! empty( $finding['fix'] ) ) {
				echo wp_kses(
					$finding['fix'],
					array(
						'p'  => array(),
						'ol' => array(),
						'ul' => array(),
						'li' => array(),
					)
				);
			}

			echo '</div>';
		}

		echo '<p class="nili-site-check__foot">';
		printf(
			/* translators: %s: link to the documentation. */
			esc_html__( 'You can continue setting up Nili either way. For the full explanation of any of these, see the %s.', 'nili-ai-shopping-assistant' ),
			'<a href="' . esc_url( self::DOCS_URL ) . '" target="_blank" rel="noopener">' . esc_html__( 'Nili docs', 'nili-ai-shopping-assistant' ) . '</a>'
		);
		echo '</p>';

		printf(
			'<script>(function(){var s=document.currentScript,p=s.parentNode,b=p.querySelector("[data-nili-dismiss]");if(!b)return;b.addEventListener("click",function(){p.style.display="none";if(typeof ajaxurl==="undefined")return;fetch(ajaxurl,{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/x-www-form-urlencoded"},body:"action=%s&nonce="+encodeURIComponent(b.getAttribute("data-nonce"))+"&hash="+encodeURIComponent(b.getAttribute("data-hash"))});});})();</script>',
			esc_js( self::DISMISS_ACTION )
		);

		echo '</div>';
	}

	/**
	 * Register the findings as a WordPress Site Health test, so the same
	 * information keeps surfacing under Tools then Site Health long after setup.
	 *
	 * @param array $tests Registered tests.
	 * @return array
	 */
	public static function site_health_tests( $tests ) {
		$tests['direct']['nili_site_check'] = array(
			'label' => __( 'Nili environment checks', 'nili-ai-shopping-assistant' ),
			'test'  => array( __CLASS__, 'site_health_result' ),
		);

		return $tests;
	}

	/**
	 * Fold the findings into a single Site Health result.
	 *
	 * @return array<string,mixed>
	 */
	public static function site_health_result() {
		$findings = self::findings();

		if ( ! $findings ) {
			return array(
				'label'       => __( 'Nili found no site problems', 'nili-ai-shopping-assistant' ),
				'status'      => 'good',
				'badge'       => array(
					'label' => __( 'Nili', 'nili-ai-shopping-assistant' ),
					'color' => 'blue',
				),
				'description' => '<p>' . esc_html__( 'The site configuration and neighbouring plugins look fine for Nili.', 'nili-ai-shopping-assistant' ) . '</p>',
				'test'        => 'nili_site_check',
			);
		}

		$worst  = $findings[0]['severity'];
		$status = 'high' === $worst ? 'critical' : ( 'medium' === $worst ? 'recommended' : 'good' );

		$description = '';

		foreach ( $findings as $finding ) {
			$description .= '<p><strong>' . esc_html( $finding['title'] ) . '</strong><br>' . wp_kses( $finding['detail'], array( 'code' => array() ) ) . '</p>';
		}

		return array(
			'label'       => __( 'Nili found something to look at on your site', 'nili-ai-shopping-assistant' ),
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'Nili', 'nili-ai-shopping-assistant' ),
				'color' => 'blue',
			),
			'description' => $description,
			'actions'     => sprintf(
				'<a href="%s" target="_blank" rel="noopener">%s</a>',
				esc_url( self::DOCS_URL ),
				esc_html__( 'How to fix these', 'nili-ai-shopping-assistant' )
			),
			'test'        => 'nili_site_check',
		);
	}
}
