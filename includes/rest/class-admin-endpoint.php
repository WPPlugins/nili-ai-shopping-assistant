<?php
/**
 * Administrator-only routes powering the wizard and settings screens.
 *
 * @package Nili
 */

namespace Nili\Rest;

use Nili\Activator;
use Nili\Interactions;
use Nili\Knowledge\Health_Check;
use Nili\Knowledge\Indexer;
use Nili\Knowledge\Source_Content;
use Nili\Knowledge\Source_Files;
use Nili\Knowledge\Source_Products;
use Nili\Knowledge\Vector_Store;
use Nili\Providers\Provider_Factory;
use Nili\Security\Endpoint_Guard;
use Nili\Security\Rate_Limiter;
use Nili\Frontend\Consent;
use Nili\Frontend\Consent_Log;
use Nili\Frontend\Consent_Scanner;
use Nili\Frontend\Consent_Services;
use Nili\Settings;
use Nili\Settings_Sanitiser;
use Nili\Support;
use Nili\Admin\Seo_Tab;
use Nili\Seo\Questions;
use Nili\Seo\Scanner;
use Nili\Seo\Weekly_Email;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Backs the setup wizard, the settings form and the knowledge manager.
 */
class Admin_Endpoint {

	/**
	 * Largest knowledge file accepted, in bytes.
	 *
	 * Twenty megabytes is far beyond any real policy document or product
	 * export, and small enough that reading one cannot exhaust memory on a
	 * modest shared host.
	 */
	const MAX_UPLOAD_BYTES = 20 * MB_IN_BYTES;

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		$namespace = Rest_Router::NAMESPACE_V1;
		$guard     = array( $this, 'permission' );

		\Nili\Admin\Inbox_Panel::register_routes( $namespace, $guard );

		register_rest_route(
			$namespace,
			'/admin/connect',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'connect' ),
				'permission_callback' => $guard,
			)
		);

		register_rest_route(
			$namespace,
			'/admin/index',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index_state' ),
					'permission_callback' => $guard,
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'index_run' ),
					'permission_callback' => $guard,
				),
			)
		);

		register_rest_route(
			$namespace,
			'/admin/settings',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'save_settings' ),
				'permission_callback' => $guard,
			)
		);

		register_rest_route(
			$namespace,
			'/admin/files',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_files' ),
					'permission_callback' => $guard,
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'upload_file' ),
					'permission_callback' => $guard,
				),
			)
		);

		register_rest_route(
			$namespace,
			'/admin/files/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'delete_file' ),
				'permission_callback' => $guard,
			)
		);

		register_rest_route(
			$namespace,
			'/admin/test-page',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'test_page' ),
				'permission_callback' => $guard,
			)
		);

		register_rest_route(
			$namespace,
			'/admin/license',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'apply_license' ),
				'permission_callback' => $guard,
			)
		);

		register_rest_route(
			$namespace,
			'/admin/preview',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'preview_retrieval' ),
				'permission_callback' => $guard,
			)
		);

		/*
		 * Ticking an unanswered question off the worklist. Behind the same
		 * capability guard as everything else here, this writes to the shop's
		 * own interaction log, so it is an owner action, not a shopper one.
		 */
		register_rest_route(
			$namespace,
			'/admin/questions/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => array( $this, 'mark_question' ),
				'permission_callback' => $guard,
				'args'                => array(
					'handled' => array(
						'required' => false,
						'default'  => true,
					),
				),
			)
		);

		register_rest_route(
			$namespace,
			'/admin/leaving',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'leaving' ),
				'permission_callback' => function () {
					return current_user_can( 'activate_plugins' );
				},
			)
		);

		register_rest_route(
			$namespace,
			'/admin/test-questions',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'test_questions' ),
				'permission_callback' => $guard,
			)
		);

		register_rest_route(
			$namespace,
			'/admin/health',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'health_report' ),
					'permission_callback' => $guard,
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'health_rerun' ),
					'permission_callback' => $guard,
				),
			)
		);

		register_rest_route(
			$namespace,
			'/admin/seo/view',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'seo_view' ),
				'permission_callback' => $guard,
			)
		);

		register_rest_route(
			$namespace,
			'/admin/seo/scan',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'seo_scan' ),
				'permission_callback' => $guard,
			)
		);

		register_rest_route(
			$namespace,
			'/admin/seo/questions',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'seo_questions' ),
				'permission_callback' => $guard,
				'args'                => array(
					'ids'  => array(
						'required'          => true,
						'validate_callback' => static function ( $value ) {
							return is_array( $value );
						},
					),
					'done' => array(
						'required' => false,
						'default'  => true,
					),
				),
			)
		);

		register_rest_route(
			$namespace,
			'/admin/seo/email',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'seo_email' ),
				'permission_callback' => $guard,
			)
		);

		register_rest_route(
			$namespace,
			'/admin/ask',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'ask_store' ),
				'permission_callback' => $guard,
			)
		);

		register_rest_route(
			$namespace,
			'/admin/alerts/dismiss',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'dismiss_alert' ),
				'permission_callback' => $guard,
			)
		);

		register_rest_route(
			$namespace,
			'/admin/suggestions',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'suggestion_choice' ),
				'permission_callback' => $guard,
			)
		);

		register_rest_route(
			$namespace,
			'/admin/status/keep',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'keep_status' ),
				'permission_callback' => $guard,
			)
		);

		register_rest_route(
			$namespace,
			'/admin/stats',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'stats' ),
				'permission_callback' => $guard,
			)
		);

		register_rest_route(
			$namespace,
			'/admin/consent-scan',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'consent_scan' ),
				'permission_callback' => $guard,
			)
		);

		register_rest_route(
			$namespace,
			'/admin/consent-log',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'consent_log' ),
				'permission_callback' => $guard,
			)
		);

		register_rest_route(
			$namespace,
			'/admin/consent-reask',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'consent_reask' ),
				'permission_callback' => $guard,
			)
		);

		register_rest_route(
			$namespace,
			'/admin/support',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'support' ),
				'permission_callback' => $guard,
			)
		);
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function seo_view( WP_REST_Request $request ) {
		return new WP_REST_Response( array( 'html' => Seo_Tab::view( $request->get_query_params() ) ) );
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function seo_scan( WP_REST_Request $request ) {
		if ( $request->get_param( 'start' ) ) {
			Scanner::start();
		}

		$state = Scanner::tick( Scanner::ADMIN_SECONDS );

		return new WP_REST_Response(
			array(
				'status' => $state['status'],
				'done'   => min( (int) $state['done'], (int) $state['total'] ),
				'total'  => (int) $state['total'],
				'busy'   => ! empty( $state['busy'] ),
			)
		);
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function seo_questions( WP_REST_Request $request ) {
		$ids = Questions::mark_group( (array) $request->get_param( 'ids' ), rest_sanitize_boolean( $request->get_param( 'done' ) ) );

		return new WP_REST_Response( array( 'ids' => $ids ) );
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function seo_email( WP_REST_Request $request ) {
		return new WP_REST_Response( array( 'enabled' => Weekly_Email::set( rest_sanitize_boolean( $request->get_param( 'enabled' ) ) ) ) );
	}

	public function ask_store( WP_REST_Request $request ) {
		$result = \Nili\Admin\Ask_Nili::ask( (string) $request->get_param( 'question' ) );

		return is_wp_error( $result ) ? $result : new WP_REST_Response( $result );
	}

	public function dismiss_alert( WP_REST_Request $request ) {
		return new WP_REST_Response( array( 'dismissed' => \Nili\Alerts::dismiss( (string) $request->get_param( 'id' ) ) ) );
	}

	public function suggestion_choice( WP_REST_Request $request ) {
		$choice  = (string) $request->get_param( 'choice' );
		$ability = (string) $request->get_param( 'ability' );

		if ( 'again' === $choice ) {
			return new WP_REST_Response( array( 'saved' => \Nili\Suggestions::show_again() ) );
		}

		if ( ! in_array( $ability, \Nili\Suggestions::ABILITIES, true ) || ! in_array( $choice, array( 'later', 'never' ), true ) ) {
			return new WP_Error( 'nili_bad_choice', __( 'That choice was not recognised.', 'nili-ai-shopping-assistant' ), array( 'status' => 400 ) );
		}

		return new WP_REST_Response( array( 'saved' => \Nili\Suggestions::choose( $ability, $choice ) ) );
	}

	public function keep_status( WP_REST_Request $request ) {
		unset( $request );

		return new WP_REST_Response( array( 'saved' => \Nili\Status_Check::keep_hidden() ) );
	}

	/**
	 * Look at the storefront and report the trackers on it.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array
	 */
	public function consent_scan( WP_REST_Request $request ) {
		unset( $request );

		$report = Consent_Scanner::run();
		$named  = array();

		foreach ( $report['found'] as $id => $pages ) {
			$service = Consent_Services::get( $id );

			$named[] = array(
				'id'       => $id,
				'name'     => $service ? $service['name'] : $id,
				'category' => $service ? $service['category'] : '',
				'pages'    => count( $pages ),
			);
		}

		return array(
			'found'     => $named,
			'known'     => max( 0, count( Consent_Services::all() ) - 1 ),
			'scanned'   => count( $report['scanned'] ),
			'at'        => $report['at'],
			'unoffered' => Consent::unoffered_services(),
		);
	}

	/**
	 * The consent record, as a file to hand over.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|array
	 */
	public function consent_log( WP_REST_Request $request ) {
		if ( 'csv' === $request->get_param( 'format' ) ) {
			nocache_headers();
			header( 'Content-Type: text/csv; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename=nili-consent-log.csv' );

			Consent_Log::export_csv(
				(string) $request->get_param( 'from' ),
				(string) $request->get_param( 'to' ),
				static function ( $piece ) {
					echo $piece; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				}
			);

			exit;
		}

		return Consent_Log::summary();
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return array
	 */
	public function consent_reask( WP_REST_Request $request ) {
		unset( $request );

		$revision = Consent::revision() + 1;

		Settings::update( array( 'cookie_revision' => $revision ) );

		return array(
			'revision'       => $revision,
			'caches_cleared' => \Nili\Cache_Purge::all(),
		);
	}

	/**
	 * Pass a support request to us.
	 *
	 * Sent from the server rather than the browser so the site's token never
	 * has to reach a page, and so a store behind a proxy is talking to us over
	 * the same connection everything else uses.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	public function support( WP_REST_Request $request ) {
		return Support::send(
			array(
				'subject'     => (string) $request->get_param( 'subject' ),
				'message'     => (string) $request->get_param( 'message' ),
				'urgency'     => (string) $request->get_param( 'urgency' ),
				'email'       => (string) $request->get_param( 'email' ),
				'diagnostics' => (bool) $request->get_param( 'diagnostics' ),
			)
		);
	}

	/**
	 * Only administrators, and only with a valid nonce.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function permission( WP_REST_Request $request ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error(
				'nili_forbidden',
				__( 'You do not have permission to configure the assistant.', 'nili-ai-shopping-assistant' ),
				array( 'status' => 403 )
			);
		}

		$nonce = $request->get_header( 'X-WP-Nonce' );
		if ( ! $nonce || ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return new WP_Error(
				'nili_stale_nonce',
				__( 'Your session expired. Reload the page and try again.', 'nili-ai-shopping-assistant' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Save connection details and verify them against the provider.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function test_page() {
		$existing = (int) get_option( 'nili_test_page', 0 );

		if ( $existing && 'page' === get_post_type( $existing ) && in_array( get_post_status( $existing ), array( 'private', 'publish' ), true ) ) {
			$id = $existing;
		} else {
			$id = wp_insert_post(
				array(
					'post_type'    => 'page',
					'post_status'  => 'private',
					'post_title'   => __( 'Try Nili', 'nili-ai-shopping-assistant' ),
					'post_content' => '<!-- wp:paragraph --><p>' . esc_html__( 'This private page is only visible to you and other site administrators while signed in. Use it to try Nili before your shoppers see it. You can delete it at any time.', 'nili-ai-shopping-assistant' ) . '</p><!-- /wp:paragraph -->',
				),
				true
			);

			if ( is_wp_error( $id ) ) {
				return new WP_Error( 'nili_test_page', __( 'The test page could not be created. You can create a private page yourself and pick it below.', 'nili-ai-shopping-assistant' ), array( 'status' => 500 ) );
			}

			update_option( 'nili_test_page', (int) $id, false );
		}

		return new WP_REST_Response(
			array(
				'id'    => (int) $id,
				'title' => get_the_title( $id ),
				'url'   => (string) get_permalink( $id ),
			)
		);
	}

	public function connect( WP_REST_Request $request ) {
		$provider = sanitize_key( (string) $request->get_param( 'provider' ) );
		$choices  = Provider_Factory::choices();

		if ( ! isset( $choices[ $provider ] ) ) {
			return new WP_Error(
				'nili_bad_provider',
				__( 'Unknown AI provider.', 'nili-ai-shopping-assistant' ),
				array( 'status' => 400 )
			);
		}

		$changes = array( 'provider' => $provider );

		// The hosted service needs nothing from the merchant: it registers the
		// site and receives a token. There is no field to fill in.
		if ( 'nilicloud' !== $provider ) {
			// An empty key means "keep the stored one", so re-saving the form
			// does not wipe a working credential the field only showed masked.
			$key = trim( (string) $request->get_param( 'api_key' ) );
			if ( '' !== $key && ! Settings::key_is_locked() ) {
				$changes['api_key'] = $key;
			}
		}

		if ( 'nilicloud' === $provider ) {
			$raw = trim( (string) $request->get_param( 'cloud_url' ) );
			if ( '' !== $raw ) {
				$url = Endpoint_Guard::clean( $raw );
				if ( '' === $url ) {
					return $this->unsafe_endpoint();
				}
				$changes['cloud_url'] = $url;
			}
		}

		if ( 'azure' === $provider ) {
			$raw = trim( (string) $request->get_param( 'azure_endpoint' ) );
			$url = '' === $raw ? '' : Endpoint_Guard::clean( $raw );
			if ( '' !== $raw && '' === $url ) {
				return $this->unsafe_endpoint();
			}
			$changes['azure_endpoint']         = $url;
			$changes['azure_chat_deployment']  = sanitize_text_field( (string) $request->get_param( 'azure_chat_deployment' ) );
			$changes['azure_embed_deployment'] = sanitize_text_field( (string) $request->get_param( 'azure_embed_deployment' ) );

			$version = sanitize_text_field( (string) $request->get_param( 'azure_api_version' ) );
			if ( '' !== $version ) {
				$changes['azure_api_version'] = $version;
			}
		}

		Settings::update( $changes );

		$adapter = Provider_Factory::current();
		$check   = $adapter->validate_credentials();

		if ( is_wp_error( $check ) ) {
			return $check;
		}

		\Nili\Service_Health::answered();

		return new WP_REST_Response(
			array(
				'connected'  => true,
				'provider'   => $provider,
				'label'      => $adapter->label(),
				'embeddings' => $adapter->supports_embeddings(),
				'vision'     => $adapter->supports_vision(),
				'catalogue'  => Source_Products::is_available(),
				'products'   => Source_Products::total(),
				'pages'      => Source_Content::total(),
				'plan'       => Settings::get( 'cloud_plan_label' ),
				'allowance'  => (int) Settings::get( 'cloud_allowance' ),
			)
		);
	}

	private function unsafe_endpoint() {
		return new WP_Error(
			'nili_unsafe_endpoint',
			__( 'That address cannot be used. It must start with https:// and point to a public server, not one on your own network.', 'nili-ai-shopping-assistant' ),
			array( 'status' => 400 )
		);
	}

	/**
	 * Current indexing progress.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function index_state( WP_REST_Request $request ) {
		unset( $request );

		return new WP_REST_Response( $this->describe_state( Indexer::state() ) );
	}

	/**
	 * Start or advance an indexing run.
	 *
	 * The browser drives this one batch per request, which keeps every call
	 * short enough to survive shared-host execution limits and gives the wizard
	 * something honest to put in a progress bar.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function index_run( WP_REST_Request $request ) {
		$action  = sanitize_key( (string) $request->get_param( 'action' ) );
		$indexer = new Indexer();

		if ( 'start' === $action ) {
			$mode = 'incremental' === $request->get_param( 'mode' ) ? 'incremental' : 'full';

			if ( 'full' === $mode ) {
				Vector_Store::clear();
			}

			return new WP_REST_Response( $this->describe_state( $indexer->start( $mode ) ) );
		}

		if ( 'step' === $action ) {
			return new WP_REST_Response( $this->describe_state( $indexer->step() ) );
		}

		if ( 'reset' === $action ) {
			Vector_Store::clear();
			delete_option( Indexer::STATE_OPTION );

			return new WP_REST_Response( $this->describe_state( Indexer::state() ) );
		}

		return new WP_Error(
			'nili_bad_action',
			__( 'Unrecognised action.', 'nili-ai-shopping-assistant' ),
			array( 'status' => 400 )
		);
	}

	/**
	 * Persist settings from the options screen.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function save_settings( WP_REST_Request $request ) {
		$incoming = $request->get_param( 'settings' );
		if ( ! is_array( $incoming ) ) {
			$incoming = array();
		}

		$changes = Settings_Sanitiser::apply( $incoming );
		Settings::update( $changes );

		if ( array_key_exists( 'feedback_retention_days', $changes ) && 0 === (int) $changes['feedback_retention_days'] ) {
			\Nili\Interactions::purge_expired();
			\Nili\Admin\Feedback_Log::purge_expired();
		}

		// The refresh cadence may have changed; re-sync the scheduled event.
		Activator::deactivate();
		Activator::schedule_refresh();

		return new WP_REST_Response(
			array(
				'saved'          => true,
				'settings'       => Settings::for_client(),
				'caches_cleared' => \Nili\Cache_Purge::all(),
			)
		);
	}

	/**
	 * List uploaded knowledge files.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function list_files( WP_REST_Request $request ) {
		unset( $request );

		return new WP_REST_Response( array( 'files' => Source_Files::listing() ) );
	}

	/**
	 * Accept a knowledge file upload.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function upload_file( WP_REST_Request $request ) {
		unset( $request );

		if ( empty( $_FILES['file'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return new WP_Error(
				'nili_no_file',
				__( 'No file was received.', 'nili-ai-shopping-assistant' ),
				array( 'status' => 400 )
			);
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';

		$name      = isset( $_FILES['file']['name'] ) ? sanitize_file_name( wp_unslash( $_FILES['file']['name'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$extension = strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) );

		if ( ! in_array( $extension, Source_Files::allowed_extensions(), true ) ) {
			return new WP_Error(
				'nili_file_type',
				sprintf(
					/* translators: %s: comma separated list of file extensions. */
					__( 'Nili can read these file types: %s', 'nili-ai-shopping-assistant' ),
					implode( ', ', Source_Files::allowed_extensions() )
				),
				array( 'status' => 400 )
			);
		}

		/*
		 * Refuse anything oversized before WordPress starts moving it around.
		 *
		 * PHP's own upload_max_filesize is the only ceiling otherwise, and on a
		 * generous host that can be hundreds of megabytes, enough for one
		 * mistaken drag-and-drop to fill the disk or exhaust memory during
		 * extraction. A knowledge source is a policy document or a product
		 * export; nothing legitimate here approaches this figure.
		 */
		$size = isset( $_FILES['file']['size'] ) ? (int) $_FILES['file']['size'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing

		if ( $size > self::MAX_UPLOAD_BYTES ) {
			return new WP_Error(
				'nili_file_too_large',
				sprintf(
					/* translators: %s: maximum file size, already formatted (e.g. "20 MB"). */
					__( 'That file is too large. The most Nili can read is %s.', 'nili-ai-shopping-assistant' ),
					size_format( self::MAX_UPLOAD_BYTES )
				),
				array( 'status' => 400 )
			);
		}

		// WordPress rejects csv, md and json from the media library by default;
		// permit them for the duration of this upload only.
		$allow = static function ( $mimes ) {
			$mimes['csv']  = 'text/csv';
			$mimes['tsv']  = 'text/tab-separated-values';
			$mimes['md']   = 'text/markdown';
			$mimes['json'] = 'application/json';
			$mimes['txt']  = 'text/plain';

			return $mimes;
		};

		$relax = static function ( $data, $file, $filename, $mimes, $real_mime ) {
			unset( $file, $mimes, $real_mime );

			$ext = strtolower( (string) pathinfo( $filename, PATHINFO_EXTENSION ) );

			// Plain-text formats have no reliable magic bytes, so WordPress's
			// content sniffing rejects perfectly good CSV exports.
			if ( in_array( $ext, array( 'csv', 'tsv', 'md', 'json', 'txt' ), true ) ) {
				$data['ext']             = $ext;
				$data['type']            = 'csv' === $ext ? 'text/csv' : 'text/plain';
				$data['proper_filename'] = false;
			}

			return $data;
		};

		add_filter( 'upload_mimes', $allow );
		add_filter( 'wp_check_filetype_and_ext', $relax, 10, 5 );

		$attachment_id = media_handle_upload( 'file', 0 );

		remove_filter( 'upload_mimes', $allow );
		remove_filter( 'wp_check_filetype_and_ext', $relax, 10 );

		if ( is_wp_error( $attachment_id ) ) {
			return $attachment_id;
		}

		update_post_meta( $attachment_id, Source_Files::META_FLAG, '1' );

		$unfinished = (int) $attachment_id;
		register_shutdown_function(
			static function () use ( &$unfinished ) {
				if ( $unfinished ) {
					wp_delete_attachment( $unfinished, true );
				}
			}
		);

		$path       = get_attached_file( $attachment_id );
		$text       = $path ? Source_Files::extract( $path ) : '';
		$readable   = '' !== trim( $text );
		$unfinished = 0;

		/*
		 * Keep the text, drop the file. An upload that produced no text is
		 * removed outright: it is of no use to the assistant and there is no
		 * reason to leave a merchant's document sitting in a public directory.
		 */
		if ( $readable ) {
			Source_Files::keep_text( $attachment_id, $text );
		} elseif ( $path && file_exists( $path ) ) {
			wp_delete_attachment( $attachment_id, true );

			return new WP_REST_Response(
				array(
					'id'       => 0,
					'name'     => '',
					'readable' => false,
					'notice'   => __( 'Nili could not find any text in that file, so it has not been kept. If it is a scanned PDF, the pages are images rather than text.', 'nili-ai-shopping-assistant' ),
				)
			);
		}

		return new WP_REST_Response(
			array(
				'id'       => (int) $attachment_id,
				'name'     => get_the_title( $attachment_id ),
				'readable' => $readable,
				'notice'   => $readable
					? ''
					: __( 'Nili could not find any text in that file. If it is a scanned PDF, the pages are images rather than text.', 'nili-ai-shopping-assistant' ),
			)
		);
	}

	/**
	 * Remove a knowledge file and everything indexed from it.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_file( WP_REST_Request $request ) {
		$id = (int) $request->get_param( 'id' );

		if ( ! $id || '1' !== get_post_meta( $id, Source_Files::META_FLAG, true ) ) {
			return new WP_Error(
				'nili_unknown_file',
				__( 'That file is not one of the assistant\'s sources.', 'nili-ai-shopping-assistant' ),
				array( 'status' => 404 )
			);
		}

		Vector_Store::forget( Source_Files::TYPE, (string) $id );
		wp_delete_attachment( $id, true );

		return new WP_REST_Response( array( 'deleted' => true ) );
	}

	/**
	 * Tick an unanswered question off the worklist, or put it back.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function mark_question( WP_REST_Request $request ) {
		$done = rest_sanitize_boolean( $request->get_param( 'handled' ) );

		Interactions::mark_handled( (int) $request->get_param( 'id' ), $done );
		Scanner::questions_changed();

		return new WP_REST_Response( array( 'handled' => (bool) $done ) );
	}

	/**
	 * Show what the assistant would retrieve for a question.
	 *
	 * Gives the store owner a way to see why an answer was wrong without
	 * needing any vocabulary for how retrieval works.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function preview_retrieval( WP_REST_Request $request ) {
		$query   = sanitize_text_field( (string) $request->get_param( 'query' ) );
		$records = ( new \Nili\Knowledge\Retriever() )->search( $query, 8 );

		$found = array();
		foreach ( $records as $record ) {
			$found[] = array(
				'title' => $record['title'],
				'url'   => $record['url'],
				'type'  => $record['source_type'],
				'score' => round( (float) $record['score'], 4 ),
			);
		}

		return new WP_REST_Response( array( 'results' => $found ) );
	}

	/**
	 * The stored catalogue health report.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function leaving( WP_REST_Request $request ) {
		$sent = \Nili\Admin\Leaving::send( (string) $request->get_param( 'reason' ), (string) $request->get_param( 'note' ) );

		return new WP_REST_Response( array( 'sent' => $sent ) );
	}

	public function test_questions( WP_REST_Request $request ) {
		unset( $request );

		return new WP_REST_Response( array( 'questions' => \Nili\Admin\Test_Questions::build() ) );
	}

	public function health_report( WP_REST_Request $request ) {
		unset( $request );

		/*
		 * Gated here as well as in the page that renders it. The screen is one
		 * caller of this route, not the only one: it answers any authenticated
		 * administrator who asks.
		 */
		$report = Health_Check::latest();

		return new WP_REST_Response( $report ? $report : array( 'score' => null ) );
	}

	/**
	 * Hand a licence key to the service and adopt whatever plan it returns.
	 *
	 * The key is not checked here and could not be: it means nothing without
	 * the record Freemius already sent the service by webhook. This is a relay
	 * with a store attached, which is the point. A merchant who edits the key
	 * in the database gets a different string sent to a service that will not
	 * recognise it.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function apply_license( WP_REST_Request $request ) {
		$key = trim( (string) $request->get_param( 'license_key' ) );

		if ( '' === $key ) {
			return new WP_Error(
				'nili_no_key',
				__( 'Paste the licence key from your receipt.', 'nili-ai-shopping-assistant' ),
				array( 'status' => 400 )
			);
		}

		$provider = Provider_Factory::current();

		if ( ! method_exists( $provider, 'claim_license' ) ) {
			return new WP_Error(
				'nili_own_account',
				__( 'This site uses its own AI account, so there is no plan to apply.', 'nili-ai-shopping-assistant' ),
				array( 'status' => 400 )
			);
		}

		$result = $provider->claim_license( $key );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		// Stored only so the field can show what was entered. It grants nothing.
		Settings::update( array( 'license_key' => $key ) );

		return new WP_REST_Response(
			array(
				'plan'      => Settings::get( 'cloud_plan' ),
				'label'     => Settings::get( 'cloud_plan_label' ),
				'allowance' => (int) Settings::get( 'cloud_allowance' ),
			)
		);
	}

	/**
	 * Recompute the health report.
	 *
	 * Cheap enough to run on demand: no AI call and no network request.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function health_rerun( WP_REST_Request $request ) {
		unset( $request );

		return new WP_REST_Response( Health_Check::run() );
	}

	/**
	 * Usage and knowledge counts for the dashboard.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function stats( WP_REST_Request $request ) {
		unset( $request );

		return new WP_REST_Response(
			array(
				'knowledge' => Vector_Store::counts_by_type(),
				'total'     => Vector_Store::count(),
				'today'     => Rate_Limiter::messages_today(),
				'cap'       => (int) Settings::get( 'daily_cap' ),
				'history'   => Rate_Limiter::history( 30 ),
			)
		);
	}

	/**
	 * Add human-readable progress to raw indexer state.
	 *
	 * @param array $state Indexer state.
	 * @return array
	 */
	private function describe_state( array $state ) {
		$labels = array(
			'products' => __( 'Reading your products…', 'nili-ai-shopping-assistant' ),
			'content'  => __( 'Reading your pages…', 'nili-ai-shopping-assistant' ),
			'files'    => __( 'Reading your uploaded files…', 'nili-ai-shopping-assistant' ),
			'prune'    => __( 'Tidying up…', 'nili-ai-shopping-assistant' ),
		);

		$state['label']   = isset( $labels[ $state['stage'] ] ) ? $labels[ $state['stage'] ] : '';
		$state['percent'] = $state['total'] > 0
			? min( 100, (int) round( ( (int) $state['processed'] / (int) $state['total'] ) * 100 ) )
			: 0;

		if ( 'done' === $state['status'] ) {
			$state['percent'] = 100;
			$state['label']   = __( 'Your assistant is ready.', 'nili-ai-shopping-assistant' );
		}

		$state['records'] = Vector_Store::count();

		return $state;
	}
}
