<?php
/**
 * Plugin orchestrator.
 *
 * @package Nili
 */

namespace Nili;

use Nili\Actions\Cart_Actions;
use Nili\Actions\Catalogue_Actions;
use Nili\Actions\Order_Actions;
use Nili\Actions\Return_Actions;
use Nili\Admin\Admin;
use Nili\Admin\Feedback_Log;
use Nili\Frontend\Consent;
use Nili\Frontend\Consent_Blocker;
use Nili\Frontend\Widget_Loader;
use Nili\Interactions;
use Nili\Knowledge\Indexer;
use Nili\Rest\Rest_Router;

defined( 'ABSPATH' ) || exit;

/**
 * Wires every subsystem onto WordPress hooks.
 */
class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Retrieve the shared instance.
	 *
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->boot();
		}

		return self::$instance;
	}

	/**
	 * Private constructor; use instance().
	 */
	private function __construct() {}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	private function boot() {
		add_action( 'init', array( __CLASS__, 'load_translations' ), 1 );
		add_action( 'init', array( Activator::class, 'maybe_upgrade' ) );
		add_action( 'admin_init', array( Settings::class, 'backfill_flags' ) );

		/*
		 * Actions register late enough for WooCommerce to have loaded, and on
		 * every request rather than only REST ones: the registry is what the
		 * prompt builder reads to decide what the assistant may offer, and an
		 * assistant that offers different things on different requests is worse
		 * than one that offers nothing.
		 */
		add_action( 'init', array( Order_Actions::class, 'register' ), 20 );
		add_action( 'init', array( Return_Actions::class, 'register' ), 20 );
		add_action( 'init', array( Cart_Actions::class, 'register' ), 20 );
		add_action( 'init', array( Catalogue_Actions::class, 'register' ), 20 );
		add_action( 'init', array( \Nili\Actions\Suggest_Actions::class, 'register' ), 20 );
		add_action( 'init', array( \Nili\Actions\Compare_Actions::class, 'register' ), 20 );
		add_action( 'init', array( \Nili\Actions\Stock_Alert_Actions::class, 'register' ), 20 );
		Stock_Alerts::register();

		add_action( 'rest_api_init', array( new Rest_Router(), 'register_routes' ) );
		add_action( Activator::CRON_REFRESH, array( $this, 'run_scheduled_refresh' ) );
		\Nili\Knowledge\Change_Watcher::register();
		\Nili\Knowledge\Source_Shipping::register();
		\Nili\Seo\Scanner::register();
		\Nili\Seo\Weekly_Email::register();
		Alerts::register();
		Privacy_Tools::register();
		Interactions::register();

		/*
		 * Proof of consent is personal data too, and keeping it forever is its
		 * own compliance problem, "we kept it in case" is not a lawful basis.
		 * Pruned on the schedule that already exists rather than a new one.
		 */
		add_action( Activator::CRON_REFRESH, array( 'Nili\\Frontend\\Consent_Log', 'prune' ) );
		add_action( Activator::CRON_RETENTION, array( $this, 'run_retention' ) );

		if ( is_admin() ) {
			new Admin();
		} else {
			new Widget_Loader();
			\Nili\Frontend\Product_Questions::register();
			\Nili\Frontend\Product_Data::register();
			\Nili\Frontend\Search_Help::register();

			// The cookie notice is independent of the assistant: a shop may run
			// one, the other, or both, and a store that switches the assistant
			// off must not lose its consent banner with it.
			new Consent();
			new Consent_Blocker();
		}
	}

	public static function load_translations() {
		load_plugin_textdomain( 'nili-ai-shopping-assistant', false, dirname( NILI_BASENAME ) . '/languages' );
	}

	public function run_retention() {
		Feedback_Log::purge_expired();
		Interactions::purge_expired();
		Suggestions::forget();
		Activity::purge_expired();
		Reach::purge_expired();
		\Nili\Frontend\Consent_Log::prune();
	}

	/**
	 * Cron callback: refresh anything that changed since the last pass.
	 *
	 * @return void
	 */
	public function run_scheduled_refresh() {
		/*
		 * Retention runs before the readiness check and outside it. A site that
		 * has been disconnected still holds whatever it collected while it was
		 * connected, and that data does not stop ageing because the assistant
		 * was switched off.
		 */
		Feedback_Log::purge_expired();
		Interactions::purge_expired();
		Activity::purge_expired();

		if ( ! Settings::is_ready() ) {
			return;
		}

		$indexer = new Indexer();
		$indexer->run_incremental();
	}
}
