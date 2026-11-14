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

	const IDS = array( 'elementor_css', 'site_address', 'chat_overlap', 'search_upgrade' );

	const SNOOZE_SECONDS = 7 * DAY_IN_SECONDS;

	private static function dismissals() {
		$state = get_user_meta( get_current_user_id(), self::DISMISS_META, true );

		if ( ! is_array( $state ) ) {
			$state = array();
		}

		return array(
			'hidden'  => isset( $state['hidden'] ) && is_array( $state['hidden'] ) ? $state['hidden'] : array(),
			'snoozed' => isset( $state['snoozed'] ) && is_array( $state['snoozed'] ) ? $state['snoozed'] : array(),
		);
	}

	public static function dismiss() {
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( self::DISMISS_ACTION, 'nonce', false ) ) {
			wp_send_json_error( array(), 403 );
		}

		$id   = isset( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : '';
		$mode = isset( $_POST['mode'] ) && 'forever' === $_POST['mode'] ? 'forever' : 'snooze';

		if ( ! in_array( $id, self::IDS, true ) ) {
			wp_send_json_error( array(), 400 );
		}

		$state = self::dismissals();

		if ( 'forever' === $mode ) {
			$state['hidden'][ $id ] = true;
		} else {
			$state['snoozed'][ $id ] = time() + self::SNOOZE_SECONDS;
		}

		update_user_meta( get_current_user_id(), self::DISMISS_META, $state );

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
		foreach ( array( 'check_elementor_css', 'check_site_address', 'check_chat_overlap', 'check_search_upgrade' ) as $detector ) {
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

		$fix  = '<ol>';
		$fix .= '<li>' . esc_html__( 'In Elementor, go to Tools, then Regenerate Files & Data, and click Regenerate Files. Your site looks right again straight away.', 'nili-ai-shopping-assistant' ) . '</li>';
		$fix .= '<li>' . esc_html__( 'To stop it coming back after future plugin updates, follow the short guide in our docs, or reset Elementor\'s screen sizes to the defaults if you never meant to change them.', 'nili-ai-shopping-assistant' ) . '</li>';
		$fix .= '</ol>';

		return array(
			'id'       => 'elementor_css',
			'severity' => $missing ? 'high' : 'medium',
			'banner'   => $missing,
			'title'    => $missing
				? __( 'Elementor\'s styling files are missing', 'nili-ai-shopping-assistant' )
				: __( 'Elementor may lose its styling when plugins change', 'nili-ai-shopping-assistant' ),
			'detail'   => $missing
				? __( 'Parts of your site may look broken right now, such as very large icons or a collapsed menu. Elementor removes these files whenever any plugin is installed or updated. It is not caused by Nili.', 'nili-ai-shopping-assistant' )
				: __( 'Your site uses custom screen sizes in Elementor. Elementor removes its styling files whenever any plugin or theme is installed or updated, until you regenerate them. Everything looks fine right now.', 'nili-ai-shopping-assistant' ),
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
			'banner'   => true,
			'title'    => __( 'Your site address settings do not match', 'nili-ai-shopping-assistant' ),
			'detail'   => sprintf(
				/* translators: 1: the configured WordPress Address host, 2: the host currently being used. */
				__( 'Your WordPress Address is set to %1$s, but you are viewing the site at %2$s. This can send pages into a redirect loop. It is not caused by Nili.', 'nili-ai-shopping-assistant' ),
				'<code>' . esc_html( $home_host ) . '</code>',
				'<code>' . esc_html( $served_host ) . '</code>'
			),
			'fix'      => $fix,
		);
	}

	const CHAT_PLUGINS = array(
		'tawkto-live-chat'                 => 'Tawk.to',
		'tidio-live-chat'                  => 'Tidio',
		'crisp'                            => 'Crisp',
		'wp-live-chat-support'             => '3CX Live Chat',
		'wp-livechat-software-for-wordpress' => 'LiveChat',
		'leadin'                           => 'HubSpot',
		'intercom'                         => 'Intercom',
		'zopim-live-chat'                  => 'Zendesk Chat',
		'zendesk-chat'                     => 'Zendesk Chat',
		'smartsupp-live-chat'              => 'Smartsupp',
		'creame-whatsapp-me'               => 'Joinchat',
		'click-to-chat-for-whatsapp'       => 'Click to Chat',
		'wp-whatsapp-chat'                 => 'Social Chat',
		'wp-whatsapp'                      => 'WP Chat App',
		'chaty'                            => 'Chaty',
		'facebook-messenger-customer-chat' => 'Messenger chat',
	);

	public static function other_chats() {
		$names = array();

		foreach ( (array) get_option( 'active_plugins', array() ) as $file ) {
			$folder = strtolower( strtok( (string) $file, '/' ) );

			if ( isset( self::CHAT_PLUGINS[ $folder ] ) ) {
				$names[] = self::CHAT_PLUGINS[ $folder ];
			}
		}

		$scan = \Nili\Frontend\Consent_Scanner::latest();

		if ( $scan && ! empty( $scan['found'] ) ) {
			foreach ( array_keys( (array) $scan['found'] ) as $id ) {
				$service = \Nili\Frontend\Consent_Services::get( $id );

				if ( $service && ! empty( $service['chat'] ) ) {
					$names[] = preg_replace( '/\s+(live\s+)?chat$/i', '', (string) $service['name'] );
				}
			}
		}

		return array_values( array_unique( $names ) );
	}

	private static function check_chat_overlap() {
		$others = self::other_chats();

		if ( ! $others ) {
			return null;
		}

		$corners = array(
			'bottom-right'  => __( 'bottom right', 'nili-ai-shopping-assistant' ),
			'bottom-left'   => __( 'bottom left', 'nili-ai-shopping-assistant' ),
			'bottom-center' => __( 'bottom centre', 'nili-ai-shopping-assistant' ),
		);
		$position = (string) \Nili\Settings::get( 'position' );
		$corner   = isset( $corners[ $position ] ) ? $corners[ $position ] : $corners['bottom-right'];

		return array(
			'id'       => 'chat_overlap',
			'severity' => 'medium',
			'banner'   => true,
			'title'    => __( 'Another chat button may sit where Nili does', 'nili-ai-shopping-assistant' ),
			'detail'   => sprintf(
				/* translators: 1: names of other chat tools, 2: the corner Nili is in. */
				esc_html__( 'Your site also shows %1$s. Nili is in the %2$s corner, and if the other button is there too, one will cover the other and shoppers may not reach your team.', 'nili-ai-shopping-assistant' ),
				esc_html( implode( ', ', $others ) ),
				esc_html( $corner )
			),
			'fix'      => '<p>' . esc_html__( 'Open your site and check both buttons are visible. If they overlap, go to Nili, open the Appearance tab and choose another Corner, or move the other button in its own settings.', 'nili-ai-shopping-assistant' ) . '</p>',
		);
	}

	private static function check_search_upgrade() {
		if ( ! \Nili\Providers\Provider_Factory::current() instanceof \Nili\Providers\Nilicloud_Provider ) {
			return null;
		}

		if ( ! \Nili\Settings::get( 'cloud_embeddings' ) || ! \Nili\Providers\Nilicloud_Provider::upgrade_pending() || ! \Nili\Knowledge\Vector_Store::count() ) {
			return null;
		}

		$scheduled = 'off' !== (string) \Nili\Settings::get( 'refresh_schedule' );

		return array(
			'id'       => 'search_upgrade',
			'severity' => 'low',
			'banner'   => true,
			'title'    => __( 'Nili has a better way to find your products', 'nili-ai-shopping-assistant' ),
			'detail'   => $scheduled
				? esc_html__( 'Nili now finds the right product more often, especially when shoppers write in another language. Your store switches over by itself at its next scheduled refresh.', 'nili-ai-shopping-assistant' )
				: esc_html__( 'Nili now finds the right product more often, especially when shoppers write in another language. Your store switches over once Nili reads it again.', 'nili-ai-shopping-assistant' ),
			'fix'      => '<p>' . esc_html__( 'To switch now, open Nili, go to Knowledge base and press Read everything again. It takes a few minutes, and Nili keeps answering while it reads.', 'nili-ai-shopping-assistant' ) . '</p>',
		);
	}

	public static function render_panel() {
		$state = self::dismissals();
		$shown = array();

		foreach ( self::findings() as $finding ) {
			$id = $finding['id'];

			if ( empty( $finding['banner'] ) || ! empty( $state['hidden'][ $id ] ) ) {
				continue;
			}

			if ( ! empty( $state['snoozed'][ $id ] ) && (int) $state['snoozed'][ $id ] > time() ) {
				continue;
			}

			$shown[] = $finding;
		}

		if ( ! $shown ) {
			return;
		}

		printf(
			'<div class="nili-sc" role="region" aria-label="%s" data-nili-sc-nonce="%s">',
			esc_attr__( 'Site check', 'nili-ai-shopping-assistant' ),
			esc_attr( wp_create_nonce( self::DISMISS_ACTION ) )
		);

		foreach ( $shown as $finding ) {
			printf(
				'<div class="nili-sc__item is-%s" data-nili-sc-id="%s">',
				esc_attr( $finding['severity'] ),
				esc_attr( $finding['id'] )
			);
			echo '<span class="nili-sc__mark" aria-hidden="true"></span>';
			echo '<div class="nili-sc__body">';
			echo '<p class="nili-sc__title">' . esc_html( $finding['title'] ) . '</p>';
			echo '<p class="nili-sc__detail">' . wp_kses( $finding['detail'], array( 'code' => array() ) ) . '</p>';

			if ( ! empty( $finding['fix'] ) ) {
				echo '<details class="nili-sc__fix"><summary>' . esc_html__( 'How to fix it', 'nili-ai-shopping-assistant' ) . '</summary>';
				echo wp_kses(
					$finding['fix'],
					array(
						'p'  => array(),
						'ol' => array(),
						'ul' => array(),
						'li' => array(),
					)
				);
				printf(
					'<p><a href="%s" target="_blank" rel="noopener">%s</a></p>',
					esc_url( self::DOCS_URL ),
					esc_html__( 'Read the full guide', 'nili-ai-shopping-assistant' )
				);
				echo '</details>';
			}

			echo '</div>';
			echo '<div class="nili-sc__actions">';
			printf(
				'<button type="button" class="nili-sc__never" data-nili-sc="forever">%s</button>',
				esc_html__( 'Don\'t show again', 'nili-ai-shopping-assistant' )
			);
			printf(
				'<button type="button" class="nili-sc__close" data-nili-sc="snooze" aria-label="%1$s" title="%1$s">&times;</button>',
				esc_attr__( 'Hide for now', 'nili-ai-shopping-assistant' )
			);
			echo '</div>';
			echo '</div>';
		}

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
