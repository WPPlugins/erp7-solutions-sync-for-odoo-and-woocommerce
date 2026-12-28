<?php
/**
 * Plugin Name: Odoo Integration for WooCommerce
 * Plugin URI: https://odooconnector.cloud
 * Description: Sync WooCommerce orders, products, and customers with Odoo ERP — including invoices, payments, and refunds — through the OdooConnector cloud service. Free monthly allowance included; subscribe for unlimited sync.
 * Version: 2.3.18
 * Author: Smgom
 * Text Domain: erp7-solutions-sync-for-odoo-and-woocommerce
 * Domain Path: /languages
 * Requires at least: 5.8
 * Tested up to: 7.1
 * WC requires at least: 7.0
 * WC tested up to: 10.9.1
 * Requires PHP: 7.4
 * License: GNU General Public License v3.0
 * License URI: http://www.gnu.org/licenses/gpl-3.0.html
 *
 * @package ERP7Sync_Integration
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Define plugin constants.
define( 'ERP7SYNC_VERSION', '2.3.18' );
define( 'ERP7SYNC_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'ERP7SYNC_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'ERP7SYNC_PLUGIN_FILE', __FILE__ );
define( 'ERP7SYNC_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

// Human support channels, surfaced in the plugin row and the settings footer.
define( 'ERP7SYNC_SUPPORT_EMAIL', 'support@techmarbles.com' );
define( 'ERP7SYNC_SUPPORT_CALL_URL', 'https://calendly.com/techmarbles/woocommerce-odoo-support' );

// The field behind the Categories box on a product's eCommerce tab in Odoo,
// which the eCommerce app adds. Named once: the setting that switches those
// categories on, and the help text that explains it, must mean the same field.
define( 'ERP7SYNC_ODOO_ECOMMERCE_CATEGORY_FIELD', 'public_categ_ids' );

/** Production connector API base URL. */
if ( ! defined( 'ERP7SYNC_PRODUCTION_API_BASE_URL' ) ) {
	define( 'ERP7SYNC_PRODUCTION_API_BASE_URL', 'https://wp.odooconnector.cloud/api/' );
}

/** Local connector API base URL (override in wp-config.php if your port differs). */
if ( ! defined( 'ERP7SYNC_LOCAL_API_BASE_URL' ) ) {
	define( 'ERP7SYNC_LOCAL_API_BASE_URL', 'http://localhost:7041/api/' );
}

/** Default API base URL (connector/middleware). Override in wp-config.php if needed. */
if ( ! defined( 'ERP7SYNC_DEFAULT_API_BASE_URL' ) ) {
	define( 'ERP7SYNC_DEFAULT_API_BASE_URL', ERP7SYNC_PRODUCTION_API_BASE_URL );
}

if ( ! defined( 'ERP7SYNC_MIDDLEWARE_URL' ) ) {
	define( 'ERP7SYNC_MIDDLEWARE_URL', ERP7SYNC_DEFAULT_API_BASE_URL );
}

// HPOS Compatibility Declaration.
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

// Optional: time bootstrap files when ?erp7sync_profile=1 (admin).
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin-only profiling flag; no state change.
$erp7sync_profile_bootstrap = ( isset( $_GET['erp7sync_profile'] ) && is_admin() && current_user_can( 'manage_options' ) );
if ( $erp7sync_profile_bootstrap ) {
	$GLOBALS['erp7sync_load_times'] = array();
	$erp7sync_t0 = microtime( true );
}
// Load functions file.
require_once ERP7SYNC_PLUGIN_DIR . 'includes/functions.php';
if ( $erp7sync_profile_bootstrap ) {
	$GLOBALS['erp7sync_load_times'][] = array( 'file' => 'functions.php (bootstrap)', 'ms' => round( ( microtime( true ) - $erp7sync_t0 ) * 1000, 2 ) );
	$erp7sync_t0 = microtime( true );
}
// Load queue system
require_once ERP7SYNC_PLUGIN_DIR . 'includes/queue/queue-loader.php';
if ( $erp7sync_profile_bootstrap ) {
	$GLOBALS['erp7sync_load_times'][] = array( 'file' => 'queue/queue-loader.php (bootstrap)', 'ms' => round( ( microtime( true ) - $erp7sync_t0 ) * 1000, 2 ) );
}

// Register activation, deactivation hooks.
register_activation_hook( __FILE__, 'erp7sync_activate' );
register_deactivation_hook( __FILE__, 'erp7sync_deactivate' );

// Warn if the other (legacy) Odoo Connector plugin is still active (duplicate classes / hooks).
add_action(
	'admin_init',
	static function () {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$original_connector = 'odoo-woocommerce/odoo-connector.php';
		if ( is_plugin_active( $original_connector ) && is_plugin_active( plugin_basename( __FILE__ ) ) ) {
			add_action(
				'admin_notices',
				static function () {
					echo '<div class="notice notice-warning"><p>';
					echo esc_html__( 'Odoo Integration for WooCommerce: deactivate the other Odoo Connector plugin (odoo-woocommerce) to avoid duplicate hooks and conflicting behavior.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
					echo '</p></div>';
				}
			);
		}
	}
);

// ---------------------------------------------------------------------------
// Built-in catalog modules (formerly the separate Pro add-on): product,
// customer, inventory & realtime sync — settings tabs, cron, webhooks,
// metabox, dashboard cards. Free stores get a metered monthly allowance
// enforced by the OdooConnector service; nothing is locked in plugin code.
//
// Priority 10: AFTER an old Pro add-on's bootstrap (priority 5) and BEFORE
// erp7sync_init (20). While the old add-on is still active it keeps providing
// these modules and the built-in copies stand down entirely.
// ---------------------------------------------------------------------------
add_action( 'plugins_loaded', 'erp7sync_builtin_catalog_bootstrap', 10 );

/**
 * Load and wire the built-in catalog modules.
 */
function erp7sync_builtin_catalog_bootstrap() {
	// WooCommerce deactivated or deleted while this plugin stayed active?
	// Everything below needs it — erp7sync_load_files() pulls in the
	// background-process classes, and those extend WooCommerce's
	// WP_Background_Process. Without this the `extends` is a fatal on every
	// single request, wp-admin included, so the admin cannot even get to the
	// screen that would switch us off.
	//
	// erp7sync_init (plugins_loaded, priority 20) has always had this check and
	// shows the "WooCommerce is required" notice. This bootstrap runs at 10 and
	// went straight past it.
	if ( ! class_exists( 'WooCommerce' ) ) {
		return;
	}

	// Old Pro add-on active? Its main file defined this constant at load time.
	// Defer to it completely and ask the admin to retire the add-on.
	if ( defined( 'ERP7SYNC_PRO_PLUGIN_DIR' ) ) {
		add_action( 'admin_notices', 'erp7sync_pro_addon_superseded_notice' );
		return;
	}

	// Unlocks every erp7sync_is_pro_active() branch: catalog features are built in.
	if ( ! defined( 'ERP7SYNC_PRO_ACTIVE' ) ) {
		define( 'ERP7SYNC_PRO_ACTIVE', true );
	}

	// UI mirror of the service entitlement: inventory/stock sync remains
	// subscription-only; products & customers are available to every store
	// (the service meters the free monthly allowance server-side).
	add_filter( 'erp7sync_can_use_feature', 'erp7sync_builtin_feature_entitlement', 10, 2 );

	// Ensure Lite core (incl. ERP7Sync_API_JSON2) is loaded first.
	if ( function_exists( 'erp7sync_load_files' ) ) {
		erp7sync_load_files();
	}

	$erp7sync_catalog_modules = array(
		'class-odoo-wc-pro-cron.php'            => 'ERP7Sync_Pro_Cron',
		'class-odoo-wc-pro-settings.php'        => 'ERP7Sync_Pro_Settings',
		'class-odoo-wc-pro-product-metabox.php' => 'ERP7Sync_Pro_Product_Metabox',
		'class-odoo-wc-pro-dashboard.php'       => 'ERP7Sync_Pro_Dashboard',
		'class-odoo-wc-pro-batch.php'           => 'ERP7Sync_Pro_Batch_Processor',
	);
	foreach ( $erp7sync_catalog_modules as $erp7sync_module_file => $erp7sync_module_class ) {
		if ( class_exists( $erp7sync_module_class ) ) {
			continue; // Already provided (safety against double-loading).
		}
		$erp7sync_module_path = ERP7SYNC_PLUGIN_DIR . 'includes/' . $erp7sync_module_file;
		if ( file_exists( $erp7sync_module_path ) ) {
			require_once $erp7sync_module_path;
			if ( class_exists( $erp7sync_module_class ) ) {
				new $erp7sync_module_class();
			}
		}
	}

	$erp7sync_webhooks = ERP7SYNC_PLUGIN_DIR . 'includes/functions-pro-webhooks.php';
	if ( file_exists( $erp7sync_webhooks ) && ! function_exists( 'erp7sync_pro_handle_catalog_webhook' ) ) {
		require_once $erp7sync_webhooks;
	}

	// Health → Compare with Odoo runs the inventory apply above without saving,
	// so it loads with it.
	$erp7sync_compare = ERP7SYNC_PLUGIN_DIR . 'includes/compare-with-odoo.php';
	if ( file_exists( $erp7sync_compare ) && ! function_exists( 'erp7sync_compare_templates' ) ) {
		require_once $erp7sync_compare;
	}
}

/**
 * Feature entitlement (UI mirror of the service): inventory needs a plan,
 * everything else is available — the service meters free usage server-side.
 *
 * @param bool   $allowed Default (true).
 * @param string $feature Feature key.
 * @return bool
 */
function erp7sync_builtin_feature_entitlement( $allowed, $feature ) {
	if ( 'inventory' === $feature ) {
		return function_exists( 'erp7sync_has_active_subscription' ) ? erp7sync_has_active_subscription() : $allowed;
	}
	return $allowed;
}

/**
 * Notice while the retired Pro add-on is still active.
 */
function erp7sync_pro_addon_superseded_notice() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	echo '<div class="notice notice-warning"><p>';
	echo esc_html__( 'Product, customer & inventory sync are now built into Odoo Integration for WooCommerce — the separate Pro add-on is no longer needed. Please deactivate and delete the "Connector for Odoo Pro" plugin; all features and your subscription continue to work without it.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
	echo '</p></div>';
}

// Initialize plugin after WooCommerce is fully loaded.
add_action( 'plugins_loaded', 'erp7sync_init', 20 );

/**
 * Main plugin class
 */
class ERP7Sync_Integration {

	/**
	 * Plugin instance
	 *
	 * @var ERP7Sync_Integration
	 */
	private static $_instance = null;

	/**
	 * API handler
	 *
	 * @var ERP7Sync_API
	 */
	public $api;

	/**
	 * Settings handler
	 *
	 * @var ERP7Sync_Settings
	 */
	public $settings;

	/**
	 * Customer sync handler
	 *
	 * @var ERP7Sync_Customer_Sync
	 */
	public $customer_sync;

	/**
	 * Order sync handler
	 *
	 * @var ERP7Sync_Order_Sync
	 */
	public $order_sync;

	/**
	 * Product sync handler
	 *
	 * @var ERP7Sync_Product_Sync
	 */
	public $product_sync;

	/**
	 * Cron handler
	 *
	 * @var ERP7Sync_Cron
	 */
	public $cron;

	/**
	 * Logger handler
	 *
	 * @var ERP7Sync_Logger
	 */
	public $logger;

	/**
	 * Dashboard handler
	 *
	 * @var ERP7Sync_Dashboard
	 */
	public $dashboard;

	/**
	 * Background processor for product imports
	 *
	 * @var ERP7Sync_Product_Import
	 */
	public $product_importer;

	/**
	 * Background processor for customer exports
	 *
	 * @var ERP7Sync_Customer_Export
	 */
	public $customer_exporter;

	/**
	 * Background processor for order exports
	 *
	 * @var ERP7Sync_Order_Export
	 */
	public $order_exporter;

	/**
	 * Background processor for real-time sync
	 *
	 * @var ERP7Sync_Realtime_Sync
	 */
	public $realtime_sync;

	/**
	 * Get plugin instance
	 *
	 * @since  1.0.0
	 * @return ERP7Sync_Integration
	 */
	public static function get_instance() {
		if ( null === self::$_instance ) {
			self::$_instance = new self();
		}
		return self::$_instance;
	}

	/**
	 * Constructor
	 *
	 * @since 1.0.0
	 */
	private function __construct() {
		$this->_init_hooks();
		// Delay class instantiation until after init to prevent early WooCommerce translation loading.
		add_action( 'init', array( $this, '_init_classes' ), 25 );
	}

	/**
	 * Initialize WordPress hooks
	 *
	 * @since 1.0.0
	 */
	private function _init_hooks() {
		add_action( 'init', array( $this, 'load_textdomain' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'admin_scripts' ) );
		add_action( 'admin_notices', array( $this, 'admin_notices' ) );
		add_filter( 'plugin_action_links_' . ERP7SYNC_PLUGIN_BASENAME, array( $this, 'plugin_action_links' ) );
		add_filter( 'plugin_row_meta', array( $this, 'plugin_row_meta' ), 10, 2 );

		// Ensure API queue dispatcher is scheduled on any request (front + admin), not only when connection cache is valid.
		add_action( 'wp_loaded', array( $this, 'ensure_api_queue_dispatcher_scheduled' ), 99 );

		// Check connection status periodically.
		add_action( 'wp_loaded', array( $this, 'check_and_reschedule_crons' ) );
		add_action( 'wp_loaded', array( $this, 'schedule_connection_monitoring' ) );
		add_action( 'erp7sync_connection_monitor', array( $this, 'monitor_connection_status' ) );

		// Hook for daily cache refresh cron.
		add_action( 'erp7sync_daily_cache_refresh', array( 'ERP7Sync_Cache_Manager', 'handle_daily_cache_refresh' ) );

		// Order metabox to show Odoo order ID.
		add_action( 'add_meta_boxes', array( $this, 'add_order_metabox' ) );
		
		// Add Odoo ID to order header (alternative display method).
		add_action( 'woocommerce_admin_order_data_after_payment_info', array( $this, 'display_odoo_order_id_in_header' ), 10, 1 );
		// AJAX handler for manual invoice creation
		add_action( 'wp_ajax_erp7sync_create_invoice', array( $this, 'ajax_create_invoice' ) );
		// AJAX handler for getting last sync time (for real-time updates)
		add_action( 'wp_ajax_erp7sync_get_last_sync_time', array( $this, 'ajax_get_last_sync_time' ) );
		// Push this order to Odoo, or read it back, without touching its status.
		add_action( 'wp_ajax_erp7sync_update_odoo_order', array( $this, 'ajax_update_odoo_order' ) );
		add_action( 'wp_ajax_erp7sync_update_wc_order', array( $this, 'ajax_update_wc_order' ) );
		// Enqueue scripts for order edit page
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_order_edit_scripts' ) );

		// REST webhook routes are registered early via erp7sync_register_rest_routes() on plugins_loaded.
	}

	/**
	 * Register REST route for order-sync webhook (kept for BC; routes register via erp7sync_register_rest_routes).
	 */
	public function register_order_sync_webhook_route() {
		if ( function_exists( 'erp7sync_register_rest_routes' ) ) {
			erp7sync_register_rest_routes();
		}
	}

	/**
	 * Handle order-sync webhook request. Uses standalone handler so we don't load Settings (and Dashboard, etc.) on REST.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function handle_order_sync_webhook_request( $request ) {
		if ( ! function_exists( 'erp7sync_handle_order_sync_webhook' ) ) {
			return new WP_REST_Response( array( 'success' => false, 'message' => 'Plugin not ready' ), 503 );
		}
		return erp7sync_handle_order_sync_webhook( $request );
	}

	/**
	 * Initialize plugin classes
	 *
	 * @since 1.0.0
	 */
	public function _init_classes() {
		try {
			// Always load logger and API (needed for front-end e.g. order export, and admin).
			if ( class_exists( 'ERP7Sync_Logger' ) ) {
				$this->logger = new ERP7Sync_Logger();
			}
			if ( class_exists( 'ERP7Sync_API' ) ) {
				$this->api = new ERP7Sync_API();
			}
			if ( class_exists( 'ERP7Sync_Customer_Export' ) ) {
				$this->customer_exporter = new ERP7Sync_Customer_Export();
			}
			if ( class_exists( 'ERP7Sync_Order_Export' ) ) {
				$this->order_exporter = new ERP7Sync_Order_Export();
			}

			// Admin-only: settings UI, dashboard, batch, cache schedule, product import, realtime sync, subscription.
			if ( is_admin() ) {
				if ( class_exists( 'ERP7Sync_Subscription_Callback' ) ) {
					new ERP7Sync_Subscription_Callback();
				}
				if ( class_exists( 'ERP7Sync_Subscription_Sync' ) ) {
					new ERP7Sync_Subscription_Sync();
				}
				if ( class_exists( 'ERP7Sync_Subscription_Frontend' ) ) {
					new ERP7Sync_Subscription_Frontend();
				}
				if ( class_exists( 'ERP7Sync_Settings' ) ) {
					$this->settings = new ERP7Sync_Settings();
				}
				if ( class_exists( 'ERP7Sync_Dashboard' ) ) {
					$this->dashboard = new ERP7Sync_Dashboard();
				}
				if ( class_exists( 'ERP7Sync_Deactivation_Feedback' ) ) {
					new ERP7Sync_Deactivation_Feedback();
				}
				if ( class_exists( 'ERP7Sync_Cache_Manager' ) ) {
					ERP7Sync_Cache_Manager::schedule_cache_refresh();
				}
				$this->init_background_workers();
				if ( $this->api && $this->logger ) {
					$this->init_sync_classes();
				}
			} elseif ( defined( 'DOING_CRON' ) && DOING_CRON && $this->api && $this->logger ) {
				// Cron: sync classes always initialize; the middleware API itself
				// enforces subscription status on each request.
				$this->init_background_workers();
				$this->init_sync_classes();
			} elseif ( $this->api && $this->logger && ! $this->cron ) {
				// Front-end / REST: full sync classes must load here too — the checkout
				// hooks (woocommerce_thankyou / woocommerce_checkout_order_processed /
				// Store API) only ever fire on customer-facing requests, never in admin.
				// Also covers my-account address changes (customer sync) and ensures the
				// api-queue dispatcher cron is registered.
				$this->init_sync_classes();
			} elseif ( defined( 'WP_DEBUG' ) && WP_DEBUG && ( ! $this->api || ! $this->logger ) && $this->logger ) {
				$this->logger->warning(
					sprintf(
						erp7sync_log_text( '[ERP7 Sync] WARNING: API or Logger missing - API: %s, Logger: %s' ),
						$this->api ? 'exists' : 'missing',
						$this->logger ? 'exists' : 'missing'
					),
					'bootstrap'
				);
			}
		} catch ( Exception $e ) {
			if ( $this->logger ) {
				$this->logger->error( sprintf( erp7sync_log_text( 'ERP7 Sync: Error initializing classes: %s' ), $e->getMessage() ), 'bootstrap' );
			}
		}
	}

	/**
	 * Create the background workers: the product import and the real-time sync.
	 *
	 * In admin, where they are started, and in cron, where their health check
	 * runs. Each worker registers its health-check hook and interval when it is
	 * created, and the health check is what finishes a batch whose first request
	 * failed: a site behind a Basic-auth password, a host or security plugin that
	 * blocks requests to the site itself, a timeout. Created in admin only, the
	 * hook did nothing in cron, the batch never moved, and its run flag kept every
	 * later stock, price and product sync from starting.
	 *
	 * @return void
	 */
	public function init_background_workers() {
		if ( null === $this->product_importer && function_exists( 'erp7sync_ensure_class' ) && erp7sync_ensure_class( 'ERP7Sync_Product_Import' ) ) {
			$this->product_importer = new ERP7Sync_Product_Import();
		}
		if ( null === $this->realtime_sync && function_exists( 'erp7sync_ensure_class' ) && erp7sync_ensure_class( 'ERP7Sync_Realtime_Sync' ) ) {
			$this->realtime_sync = new ERP7Sync_Realtime_Sync();
		}
	}

	/**
	 * Initialize sync classes on demand
	 *
	 * @since 1.0.0
	 */
	public function init_sync_classes() {
		try {
			if ( class_exists( 'ERP7Sync_Customer_Sync' ) ) {
				$this->customer_sync = new ERP7Sync_Customer_Sync();
			}

			if ( class_exists( 'ERP7Sync_Order_Sync' ) ) {
				$this->order_sync = new ERP7Sync_Order_Sync();
			}

			if ( class_exists( 'ERP7Sync_Product_Sync' ) ) {
				$this->product_sync = new ERP7Sync_Product_Sync();
			}

			if ( class_exists( 'ERP7Sync_Cron' ) ) {
				$this->cron = new ERP7Sync_Cron();
				// Do not call schedule_events() here — full sync crons are scheduled by
				// check_and_reschedule_crons() (admin, throttled). The API queue dispatcher is ensured
				// separately via ensure_api_queue_dispatcher_scheduled() on wp_loaded (all requests).
			}
		} catch ( Exception $e ) {
			if ( $this->logger ) {
				$this->logger->error( sprintf( erp7sync_log_text( 'ERP7 Sync: Error initializing sync classes: %s' ), $e->getMessage() ), 'bootstrap' );
				$this->logger->debug( 'ERP7 Sync: Stack trace: ' . $e->getTraceAsString(), 'bootstrap' );
			}
		} catch ( Error $e ) {
			if ( $this->logger ) {
				$this->logger->error( sprintf( erp7sync_log_text( 'ERP7 Sync: Fatal error initializing sync classes: %s' ), $e->getMessage() ), 'bootstrap' );
				$this->logger->debug( 'ERP7 Sync: Stack trace: ' . $e->getTraceAsString(), 'bootstrap' );
			}
		}
	}

	/**
	 * Ensure erp7sync_process_api_queue_all is registered so wp_odoo_api_queue rows are processed without opening wp-admin.
	 *
	 * @return void
	 */
	public function ensure_api_queue_dispatcher_scheduled() {
		if ( ! $this->cron instanceof ERP7Sync_Cron ) {
			return;
		}
		$this->cron->ensure_api_queue_dispatcher_cron();
	}

	/**
	 * Check and reschedule crons if connection is restored
	 *
	 * @since 1.0.0
	 */
	public function check_and_reschedule_crons() {
		// Only run in admin (not front-end) and skip AJAX to avoid slowing every request.
		if ( ! is_admin() || ( defined( 'DOING_AJAX' ) && DOING_AJAX ) ) {
			return;
		}
		// Throttle: run at most every 5 minutes to avoid is_connection_valid() + schedule_events() on every page load.
		$last = get_transient( 'erp7sync_cron_reschedule_last' );
		if ( false !== $last && ( time() - $last ) < 300 ) {
			return;
		}
		if ( class_exists( 'ERP7Sync_Connection_Validator' ) ) {
			if ( ERP7Sync_Connection_Validator::is_connection_valid() ) {
				if ( $this->cron ) {
					$this->cron->schedule_events();
				}
				set_transient( 'erp7sync_cron_reschedule_last', time(), 300 );
			}
		}
	}

	/**
	 * Schedule connection monitoring
	 *
	 * @since 1.0.0
	 */
	public function schedule_connection_monitoring() {
		// Only run in admin (not front-end) and skip AJAX to avoid DB query on every request.
		if ( ! is_admin() || ( defined( 'DOING_AJAX' ) && DOING_AJAX ) ) {
			return;
		}
		if ( class_exists( 'ERP7Sync_Connection_Validator' ) ) {
			ERP7Sync_Connection_Validator::schedule_connection_monitoring();
		}
	}

	/**
	 * Monitor connection status (called by WordPress cron)
	 *
	 * @since 1.0.0
	 */
	public function monitor_connection_status() {
		if ( class_exists( 'ERP7Sync_Connection_Validator' ) ) {
			ERP7Sync_Connection_Validator::monitor_connection_status();
		}
	}

	/**
	 * Load plugin textdomain.
	 *
	 * A WordPress.org language pack, once one exists for the site's language,
	 * is what WordPress loads, and load_plugin_textdomain() looks there first.
	 * The translations shipped in languages/ are the fallback for a language
	 * with no pack yet, so a French, Spanish or German store is translated
	 * from the day it updates.
	 *
	 * @since  1.0.0
	 */
	public function load_textdomain() {
		load_plugin_textdomain( 'erp7-solutions-sync-for-odoo-and-woocommerce', false, dirname( ERP7SYNC_PLUGIN_BASENAME ) . '/languages' );
	}

	/**
	 * Enqueue admin scripts and styles
	 *
	 * @param  string $hook Current admin page hook.
	 * @since  1.0.0
	 */
	public function admin_scripts( $hook ) {
		if ( false !== strpos( $hook, 'wc-odoo' ) ) {
			$admin_css     = ERP7SYNC_PLUGIN_DIR . 'assets/css/admin.css';
			$admin_css_ver = file_exists( $admin_css ) ? ERP7SYNC_VERSION . '.' . (string) filemtime( $admin_css ) : ERP7SYNC_VERSION;
			wp_enqueue_style( 'erp7sync-admin', ERP7SYNC_PLUGIN_URL . 'assets/css/admin.css', array(), $admin_css_ver );
			$admin_js = ERP7SYNC_PLUGIN_DIR . 'assets/js/admin.js';
			$admin_js_ver = ERP7SYNC_VERSION . '.' . (string) filemtime( $admin_js );
			wp_enqueue_script( 'erp7sync-admin', ERP7SYNC_PLUGIN_URL . 'assets/js/admin.js', array( 'jquery' ), $admin_js_ver, true );
			// The erp7sync_ajax localization for this handle lives in
			// ERP7Sync_Settings::enqueue_scripts() — single definition, all keys.
		}
	}

	/**
	 * Check subscription on plugin load (admin).
	 *
	 * Deprecated: no longer hooked. Kept for backward compatibility if called externally.
	 * Subscription status is refreshed by hourly cron / Features tab / checkout callback.
	 */
	public function check_subscription_on_load() {
		return;
	}

	/**
	 * Add settings link to plugin action links
	 *
	 * @param  array $links Plugin action links.
	 * @since  1.0.0
	 * @return array
	 */
	public function plugin_action_links( $links ) {
		$settings_link = '<a href="' . admin_url( 'admin.php?page=wc-odoo-settings' ) . '">' . __( 'Settings', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</a>';
		array_unshift( $links, $settings_link );

		// "Upgrade To Pro" first, Wordfence-style — only while no paid plan is
		// active. Uses the CACHED subscription status so plugins.php never
		// blocks on a remote call (no cache yet = treat as free).
		$has_active = false;
		if ( class_exists( 'ERP7Sync_SaaS_Validator' ) ) {
			$cached     = ERP7Sync_SaaS_Validator::get_instance()->get_cached_subscription_status();
			$has_active = is_array( $cached ) && ! empty( $cached['has_active'] );
		}
		if ( ! $has_active ) {
			$upgrade_link = '<a href="' . admin_url( 'admin.php?page=wc-odoo-settings&tab=features' ) . '" style="color:#00a32a;font-weight:700;">'
				. __( 'Upgrade To Pro', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</a>';
			array_unshift( $links, $upgrade_link );
		}

		return $links;
	}

	/**
	 * Add Website and Support links to the plugin row meta.
	 *
	 * @param  array  $links Plugin row meta links.
	 * @param  string $file  Plugin basename being rendered.
	 * @return array
	 */
	public function plugin_row_meta( $links, $file ) {
		if ( ERP7SYNC_PLUGIN_BASENAME !== $file ) {
			return $links;
		}
		$links[] = '<a href="https://odooconnector.cloud" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Website', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</a>';
		$links[] = '<a href="https://wp.odooconnector.cloud/support" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Support', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</a>';
		$support_mailto = function_exists( 'erp7sync_support_email_url' )
			? erp7sync_support_email_url()
			: 'mailto:' . ERP7SYNC_SUPPORT_EMAIL;
		$links[] = '<a href="' . esc_url( $support_mailto ) . '">' . esc_html__( 'Email us', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</a>';
		$links[] = '<a href="' . esc_url( ERP7SYNC_SUPPORT_CALL_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Book a call', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</a>';
		return $links;
	}

	/**
	 * Display admin notices
	 *
	 * @since 1.0.0
	 */
	public function admin_notices() {
		$screen = get_current_screen();
		if ( ! $screen ) {
			return;
		}

		// Only show on relevant pages.
		$allowed_pages = array( 'plugins', 'plugins-network' );
		$is_plugin_page = false !== strpos( $screen->id, 'wc-odoo' );
		$is_woocommerce_page = false !== strpos( $screen->id, 'woocommerce' );
		$is_allowed_page = in_array( $screen->id, $allowed_pages, true );

		// Don't show notices on the settings page itself - the badge already shows the status.
		if ( $is_plugin_page && false !== strpos( $screen->id, 'wc-odoo-settings' ) ) {
			return;
		}

		if ( ! $is_plugin_page && ! $is_woocommerce_page && ! $is_allowed_page ) {
			return;
		}

		// Connection state, read once and shared with the notice below. Entirely
		// cache-based, so this never blocks plugins.php on a network call.
		$erp7sync_connection_status = class_exists( 'ERP7Sync_Connection_Validator' )
			? ERP7Sync_Connection_Validator::get_connection_status()
			: array( 'has_settings' => false, 'is_valid' => false );

		// Subscription status notice — cache-only so plugins.php never blocks on middleware.
		if ( class_exists( 'ERP7Sync_SaaS_Validator' ) ) {
			$saas_validator = ERP7Sync_SaaS_Validator::get_instance();
			$subscription_status = $saas_validator->get_cached_subscription_status();
			$check_failed = get_transient( 'erp7sync_subscription_check_failed' );
			$message = '';
			$notice_type = 'error';

			if ( null === $subscription_status ) {
				// No cached subscription answer yet. That is the normal state for a
				// fresh install, where this pointer is useful — but it is also the
				// state whenever the cache has simply expired, and telling an
				// already-configured store to "configure your connection" is both
				// wrong and confusing. Stores with credentials saved are covered by
				// the connection notice below, which says something specific.
				// A fresh install is welcomed once, by the connection notice below.
				// This block used to add a second notice on the same condition,
				// so every new store opened the Plugins screen to two messages
				// saying the same thing, one of them linking to the wrong place.
			} elseif ( false !== $check_failed || empty( $subscription_status['has_active'] ) ) {
				if ( ! empty( $subscription_status['has_subscription'] ) ) {
					if ( 'expired' === $subscription_status['status'] ) {
						$message = __( 'Your subscription has expired. Please renew to continue using Odoo Connector.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
					} elseif ( 'canceled' === $subscription_status['status'] ) {
						$message = __( 'Your subscription has been canceled. Please subscribe to continue using Odoo Connector.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
					} elseif ( 'paused' === $subscription_status['status'] ) {
						$message = __( 'Your subscription is paused. Please update your payment method to continue.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
					}
				} elseif ( empty( $message ) ) {
					$notice_type = 'info';
					$message = __( 'No paid OdooConnector service plan is active. Free plan order sync allowance may apply (enforced by the service).', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				}
			}

			if ( ! empty( $message ) ) {
				echo '<div class="notice notice-' . esc_attr( $notice_type ) . ' is-dismissible"><p>' .
					'<strong>' . esc_html__( 'Odoo Connector:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</strong> ' .
					esc_html( $message ) .
					' <a href="' . esc_url( admin_url( 'admin.php?page=wc-odoo-settings&tab=features' ) ) . '">' . esc_html__( 'View Features', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</a>' .
					'</p></div>';
			}
		}

		// Connection status notice.
		if ( class_exists( 'ERP7Sync_Connection_Validator' ) ) {
			$connection_status = $erp7sync_connection_status;

			if ( ! $connection_status['has_settings'] ) {
				// Not a warning: nothing is wrong with a store that has just been
				// installed. It needs one thing, and the button goes straight to it.
				echo '<div class="notice notice-info is-dismissible"><p>' .
					'<strong>' . esc_html__( 'Odoo Connector is installed.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</strong> ' .
					esc_html__( 'Connect your Odoo account to start syncing orders, products and customers — it takes about 3 minutes.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) .
					' <a class="button button-primary" style="margin-left:8px;vertical-align:baseline" href="' . esc_url( erp7sync_admin_tab_url( 'settings', 'connection' ) ) . '">' . esc_html__( 'Connect Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</a>' .
					'</p></div>';
			} elseif ( ! $connection_status['is_valid'] ) {
				echo '<div class="notice notice-error is-dismissible"><p>' .
					'<strong>' . esc_html__( 'Odoo Connector:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</strong> ' .
					esc_html__( 'Connection to Odoo failed. Automatic synchronization is disabled until connection is restored.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) .
					' <a href="' . esc_url( erp7sync_admin_tab_url( 'settings', 'connection' ) ) . '">' . esc_html__( 'Check Settings', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</a>' .
					'</p></div>';
			}
		}
	}

	/**
	 * Add order metabox to display Odoo order ID
	 *
	 * @since 1.0.0
	 */
	public function add_order_metabox() {
		// Support both HPOS and legacy order screens
		$screen_ids = array();
		
		// Check if HPOS is enabled
		if ( class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && 
			 \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
			// HPOS: Use the HPOS screen ID
			if ( function_exists( 'wc_get_page_screen_id' ) ) {
				$screen_ids[] = wc_get_page_screen_id( 'shop_order' );
			} else {
				$screen_ids[] = 'woocommerce_page_wc-orders';
			}
		} else {
			// Legacy: Use post type screen
			$screen_ids[] = 'shop_order';
		}
		
		// Also add for legacy support (in case HPOS is disabled later)
		if ( ! in_array( 'shop_order', $screen_ids, true ) ) {
			$screen_ids[] = 'shop_order';
		}
		if ( ! in_array( 'woocommerce_page_wc-orders', $screen_ids, true ) ) {
			$screen_ids[] = 'woocommerce_page_wc-orders';
		}
		
		foreach ( $screen_ids as $screen_id ) {
			add_meta_box(
				'odoo_order_info',
				__( 'Odoo Integration', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				array( $this, 'render_order_metabox' ),
				$screen_id,
				'side',
				'default'
			);
		}
	}

	/**
	 * AJAX handler to manually create invoice in Odoo
	 */
	public function ajax_create_invoice() {
		check_ajax_referer( 'erp7sync_create_invoice', 'nonce' );

		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		if ( ! $order_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid order ID.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		$order = wc_get_order( $order_id );
		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			wp_send_json_error( array( 'message' => __( 'Order not found.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		// Check if order has Odoo order ID
		$odoo_order_id = erp7sync_get_order_meta( $order, '_erp7sync_order_id', true );
		if ( empty( $odoo_order_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Order does not exist in Odoo. Please sync the order first.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		// Check if invoice already exists
		$existing_invoice_id = erp7sync_get_order_meta( $order, '_erp7sync_invoice_id', true );
		if ( ! empty( $existing_invoice_id ) ) {
			/* translators: %d: Odoo invoice ID. */
			wp_send_json_error( array( 'message' => sprintf( __( 'Invoice already exists in Odoo (Invoice ID: %d).', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $existing_invoice_id ) ) );
		}

		// Get API backend and create invoice
		try {
			$api = new ERP7Sync_API();
			$reflection = new ReflectionClass( $api );
			$get_backend_method = $reflection->getMethod( 'get_backend' );
			$get_backend_method->setAccessible( true );
			$api_backend = $get_backend_method->invoke( $api );

			if ( $api_backend && method_exists( $api_backend, 'create_invoice_for_order' ) ) {
				$result = $api_backend->create_invoice_for_order( $order, $odoo_order_id, $order->get_status() );
				
				if ( is_wp_error( $result ) ) {
					wp_send_json_error( array( 'message' => $result->get_error_message() ) );
				} else {
					$invoice_id = erp7sync_get_order_meta( $order, '_erp7sync_invoice_id', true );
					wp_send_json_success( array(
						/* translators: %d: Odoo invoice ID. */
						'message' => sprintf( __( 'Invoice created successfully in Odoo (Invoice ID: %d).', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $invoice_id ),
						'invoice_id' => $invoice_id
					) );
				}
			} else {
				wp_send_json_error( array( 'message' => __( 'API backend does not support invoice creation.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			}
		} catch ( Exception $e ) {
			/* translators: %s: error message. */
			wp_send_json_error( array( 'message' => sprintf( __( 'Error creating invoice: %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $e->getMessage() ) ) );
		}
	}


	/**
	 * AJAX: add to the Odoo sale order the lines WooCommerce has and it does not.
	 *
	 * The reason this exists at all: an export cannot do it. sync_order() only
	 * refreshes contacts on an order that already carries an Odoo id, and both
	 * export buttons skip such an order entirely, so a line dropped during the
	 * first export could never be recovered from WooCommerce.
	 *
	 * Deliberately not a status change. The merchant asked to push the order
	 * again without moving it through Processing or Completed to trigger a sync,
	 * so this runs on its own and leaves the WooCommerce order untouched.
	 */
	public function ajax_update_odoo_order() {
		check_ajax_referer( 'erp7sync_order_update', 'nonce' );

		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$order    = $order_id ? wc_get_order( $order_id ) : false;
		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			wp_send_json_error( array( 'message' => __( 'Order not found.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		$allowed       = erp7sync_order_update_buttons( $order );
		$odoo_order_id = $allowed['odoo_order_id'];
		if ( $odoo_order_id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'This order is not in Odoo yet. Export it first.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
		if ( ! $allowed['odoo'] ) {
			wp_send_json_error( array( 'message' => __( 'WooCommerce → Odoo is switched off in the Orders settings, so nothing was sent.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		// One at a time. Two clicks a second apart would each read the sale order
		// before the other's write landed, and each would add the same lines.
		$lock_key = 'erp7sync_order_update_' . $order_id;
		if ( get_transient( $lock_key ) ) {
			wp_send_json_error( array( 'message' => __( 'This order is already being updated. Give it a moment and reload.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
		set_transient( $lock_key, true, 120 );

		try {
			$api        = new ERP7Sync_API();
			$reflection = new ReflectionClass( $api );
			$get_backend = $reflection->getMethod( 'get_backend' );
			$get_backend->setAccessible( true );
			$backend = $get_backend->invoke( $api );

			if ( ! $backend || ! method_exists( $backend, 'add_missing_lines_to_odoo_order' ) ) {
				delete_transient( $lock_key );
				wp_send_json_error( array( 'message' => __( 'This Odoo connection cannot update order lines.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			}

			$result = $backend->add_missing_lines_to_odoo_order( $order, $odoo_order_id );
			delete_transient( $lock_key );

			if ( is_wp_error( $result ) ) {
				wp_send_json_error( array( 'message' => $result->get_error_message() ) );
			}

			$added   = absint( $result['added'] ?? 0 );
			$skipped = isset( $result['skipped'] ) && is_array( $result['skipped'] ) ? $result['skipped'] : array();

			if ( $added > 0 ) {
				$message = sprintf(
					/* translators: 1: number of lines added, 2: Odoo sale order name. */
					_n( 'Added %1$d missing line to %2$s.', 'Added %1$d missing lines to %2$s.', $added, 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					$added,
					(string) ( $result['sale_order'] ?? '' )
				);
			} else {
				$message = sprintf(
					/* translators: %s: Odoo sale order name. */
					__( '%s already has every line this order has. Nothing was changed.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					(string) ( $result['sale_order'] ?? '' )
				);
			}
			if ( ! empty( $skipped ) ) {
				$message .= ' ' . implode( ' ', $skipped );
			}

			wp_send_json_success(
				array(
					'message' => $message,
					'added'   => $added,
				)
			);
		} catch ( Exception $e ) {
			delete_transient( $lock_key );
			wp_send_json_error(
				array(
					/* translators: %s: error message. */
					'message' => sprintf( __( 'Could not update the Odoo order: %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $e->getMessage() ),
				)
			);
		}
	}

	/**
	 * AJAX: re-read the Odoo sale order and apply it to the WooCommerce order.
	 *
	 * The same two things a repeated import callback applies to an order
	 * WooCommerce already has — the status and the import field mappings — and
	 * for the same reason: line items and addresses are left alone so that
	 * re-reading an order can never rewrite what the shop sold.
	 *
	 * Both follow the Orders settings. The status moves only when "Sync order
	 * status" is on and the direction rules allow that move, so this cannot drag
	 * a Completed order backwards.
	 */
	public function ajax_update_wc_order() {
		check_ajax_referer( 'erp7sync_order_update', 'nonce' );

		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$order    = $order_id ? wc_get_order( $order_id ) : false;
		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			wp_send_json_error( array( 'message' => __( 'Order not found.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		$allowed       = erp7sync_order_update_buttons( $order );
		$odoo_order_id = $allowed['odoo_order_id'];
		if ( $odoo_order_id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'This order has no Odoo sale order to read.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
		if ( ! $allowed['wc'] ) {
			wp_send_json_error( array( 'message' => __( 'Odoo → WooCommerce is switched off in the Orders settings, so nothing was read.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		// Read the state, and whatever the import mappings name. An unknown
		// field fails the whole read in Odoo, so only the fields the rules
		// actually carry are asked for, and each is already sanitised to
		// [a-z0-9_] where the rule was saved.
		$fields = array( 'state', 'name' );
		if ( function_exists( 'erp7sync_fm_active_rules' ) ) {
			foreach ( erp7sync_fm_active_rules( 'import', 'order', 'sale.order' ) as $rule ) {
				$field = (string) ( $rule['odoo_field'] ?? '' );
				if ( '' !== $field && preg_match( '/^[a-z][a-z0-9_]*$/', $field ) ) {
					$fields[] = $field;
				}
			}
		}
		$fields = array_values( array_unique( $fields ) );

		try {
			$api        = new ERP7Sync_API();
			$reflection = new ReflectionClass( $api );
			$get_backend = $reflection->getMethod( 'get_backend' );
			$get_backend->setAccessible( true );
			$backend = $get_backend->invoke( $api );

			if ( ! $backend || ! method_exists( $backend, 'call_method' ) ) {
				wp_send_json_error( array( 'message' => __( 'This Odoo connection cannot read sale orders.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			}

			$read = $backend->call_method( 'sale.order', 'read', array( array( $odoo_order_id ), $fields ) );
			if ( is_wp_error( $read ) ) {
				wp_send_json_error( array( 'message' => $read->get_error_message() ) );
			}
			$odoo_order = ( is_array( $read ) && isset( $read[0] ) && is_array( $read[0] ) ) ? $read[0] : array();
			if ( empty( $odoo_order ) ) {
				wp_send_json_error( array( 'message' => __( 'Odoo returned no sale order for this id. It may have been deleted.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			}

			$logger = new ERP7Sync_Logger();
			$sale_order = (string) ( $odoo_order['name'] ?? $odoo_order_id );

			// Nothing here may bounce back to Odoo: a status change fires the
			// export hooks, and the order already exists there.
			$applied = erp7sync_without_order_side_effects(
				function () use ( $order, $odoo_order, $logger ) {
					$status_updated = function_exists( 'erp7sync_apply_odoo_order_status' )
						? erp7sync_apply_odoo_order_status( $order, (string) ( $odoo_order['state'] ?? '' ), $logger, 'order-update' )
						: false;

					$mapped = 0;
					if ( function_exists( 'erp7sync_fm_apply_import' ) ) {
						$mapped = (int) erp7sync_fm_apply_import( $order, $odoo_order, 'sale.order', 'order' );
						if ( $mapped > 0 ) {
							$order->save();
						}
					}

					return array(
						'status_updated' => (bool) $status_updated,
						'mapped'         => $mapped,
					);
				}
			);

			$parts = array();
			if ( ! empty( $applied['status_updated'] ) ) {
				$parts[] = sprintf(
					/* translators: %s: new WooCommerce order status. */
					__( 'status set to %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					wc_get_order_status_name( $order->get_status() )
				);
			}
			if ( ! empty( $applied['mapped'] ) ) {
				$parts[] = sprintf(
					/* translators: %d: number of mapped fields written. */
					_n( '%d mapped field written', '%d mapped fields written', (int) $applied['mapped'], 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					(int) $applied['mapped']
				);
			}

			$message = empty( $parts )
				/* translators: %s: Odoo sale order name. */
				? sprintf( __( 'Read %s. Nothing needed changing.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $sale_order )
				/* translators: 1: Odoo sale order name, 2: list of what changed. */
				: sprintf( __( 'Updated from %1$s: %2$s.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $sale_order, implode( ', ', $parts ) );

			$logger->info(
				sprintf(
					erp7sync_log_text( 'Order #%1$s: updated from Odoo sale order %2$s on request (%3$s).' ),
					$order->get_order_number(),
					$sale_order,
					empty( $parts ) ? 'no change' : implode( ', ', $parts )
				),
				'order'
			);

			wp_send_json_success(
				array(
					'message' => $message,
					'changed' => ! empty( $parts ),
				)
			);
		} catch ( Exception $e ) {
			wp_send_json_error(
				array(
					/* translators: %s: error message. */
					'message' => sprintf( __( 'Could not update the WooCommerce order: %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $e->getMessage() ),
				)
			);
		}
	}

	/**
	 * AJAX handler to get last sync time for real-time updates
	 */
	public function ajax_get_last_sync_time() {
		// 'erp7sync_nonce', not 'erp7sync_ajax': the nonce the script sends is
		// created for that action, and 'erp7sync_ajax' is the name of the
		// localized object, not of any nonce. Verifying against the object name
		// meant this handler answered 403 on every call it ever received.
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		$last_sync = function_exists( 'erp7sync_get_last_sync_label' )
			? erp7sync_get_last_sync_label()
			: __( 'Never', 'erp7-solutions-sync-for-odoo-and-woocommerce' );

		wp_send_json_success( array( 'last_sync' => $last_sync ) );
	}

	/**
	 * Render order metabox content to display Odoo order ID
	 *
	 * @param WP_Post|WC_Order $post_or_order Post or order object.
	 */
	public function render_order_metabox( $post_or_order ) {
		// Get order object
		if ( is_a( $post_or_order, 'WC_Order' ) ) {
			$order = $post_or_order;
		} else {
			$order = wc_get_order( $post_or_order->ID );
		}

		if ( ! $order ) {
			return;
		}

		// Get Odoo-related meta data
		$odoo_order_id = erp7sync_get_order_meta( $order, '_erp7sync_order_id', true );
		$odoo_synced = erp7sync_get_order_meta( $order, '_erp7sync_synced', true );
		$odoo_synced_date = erp7sync_get_order_meta( $order, '_erp7sync_synced_date', true );
		$odoo_imported = erp7sync_get_order_meta( $order, '_erp7sync_imported', true );
		$odoo_invoice_id = erp7sync_get_order_meta( $order, '_erp7sync_invoice_id', true );
		$order_id = $order->get_id();
		$refunds = $order->get_refunds();
		$refund_credit_note_ids = array();
		if ( ! empty( $refunds ) ) {
			foreach ( $refunds as $refund ) {
				$refund_credit_note_id = erp7sync_get_order_meta( $refund, '_erp7sync_refund_id', true );
				$refund_credit_note_ids[] = array(
					'refund_id' => $refund->get_id(),
					'credit_note_id' => $refund_credit_note_id,
				);
			}
		}

		// Check invoice settings
		$unified_settings = get_option( 'erp7sync_integration_settings', array() );
		$order_export_invoice = ( $unified_settings['order_export_invoice'] ?? 'no' ) === 'yes';
		$order_invoice_create_for = $unified_settings['order_invoice_create_for'] ?? array();
		$current_status = $order->get_status();
		$status_key = 'wc-' . $current_status;
		$can_create_invoice = $order_export_invoice && 
			! empty( $odoo_order_id ) && 
			empty( $odoo_invoice_id ) &&
			( in_array( $status_key, $order_invoice_create_for, true ) || in_array( $current_status, $order_invoice_create_for, true ) );

		// One button per direction, from the same helper the AJAX handlers ask,
		// so a button is never shown that the handler would then refuse.
		$erp7sync_updates         = erp7sync_order_update_buttons( $order, $unified_settings );
		$erp7sync_can_update_odoo = $erp7sync_updates['odoo'];
		$erp7sync_can_update_wc   = $erp7sync_updates['wc'];

		?>
		<div class="odoo-order-info erp7sync-metabox">
			<?php if ( ! empty( $odoo_order_id ) ) : ?>
				<p class="erp7sync-note">
					<strong class="erp7sync-note-label">
						<?php esc_html_e( 'Odoo Order ID:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</strong>
					<span class="erp7sync-id">
						<?php
						$erp7sync_metabox_odoo_url = function_exists( 'erp7sync_get_odoo_record_url' ) ? erp7sync_get_odoo_record_url( $odoo_order_id ) : '';
						if ( '' !== $erp7sync_metabox_odoo_url ) :
							?>
							<a href="<?php echo esc_url( $erp7sync_metabox_odoo_url ); ?>" target="_blank" rel="noopener noreferrer" title="<?php esc_attr_e( 'Open this sale order in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>">
								<?php echo esc_html( $odoo_order_id ); ?>
								<span class="dashicons dashicons-external" aria-hidden="true"></span>
							</a>
						<?php else : ?>
							<?php echo esc_html( $odoo_order_id ); ?>
						<?php endif; ?>
					</span>
				</p>
			<?php else : ?>
				<p class="erp7sync-note erp7sync-note--error">
					<span class="dashicons dashicons-warning" aria-hidden="true"></span>
					<strong class="erp7sync-dark-label">
						<?php esc_html_e( 'Odoo Order ID:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</strong>
					<span class="erp7sync-muted erp7sync-muted--indent">
						<?php esc_html_e( 'Not available', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</span>
				</p>
			<?php endif; ?>

			<?php if ( ! empty( $odoo_invoice_id ) ) : ?>
				<p class="erp7sync-note erp7sync-note--success">
					<strong class="erp7sync-note-label">
						<?php esc_html_e( 'Odoo Invoice ID:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</strong>
					<span class="erp7sync-id erp7sync-id--invoice">
						<?php
						$erp7sync_invoice_odoo_url = function_exists( 'erp7sync_get_odoo_record_url' ) ? erp7sync_get_odoo_record_url( $odoo_invoice_id, 'account.move' ) : '';
						if ( '' !== $erp7sync_invoice_odoo_url ) :
							?>
							<a href="<?php echo esc_url( $erp7sync_invoice_odoo_url ); ?>" target="_blank" rel="noopener noreferrer" title="<?php esc_attr_e( 'Open this invoice in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>">
								<?php echo esc_html( $odoo_invoice_id ); ?>
								<span class="dashicons dashicons-external" aria-hidden="true"></span>
							</a>
						<?php else : ?>
							<?php echo esc_html( $odoo_invoice_id ); ?>
						<?php endif; ?>
					</span>
				</p>
			<?php elseif ( $can_create_invoice ) : ?>
				<p class="erp7sync-plain-row">
					<button type="button" id="wc-odoo-create-invoice-btn" class="button button-primary" data-order-id="<?php echo esc_attr( $order_id ); ?>">
						<span class="dashicons dashicons-media-document erp7sync-icon-inline" aria-hidden="true"></span>
						<?php esc_html_e( 'Create Invoice in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</button>
					<span id="wc-odoo-invoice-message" class="erp7sync-inline-message"></span>
				</p>
			<?php endif; ?>

			<?php if ( ! empty( $refund_credit_note_ids ) ) : ?>
				<p class="erp7sync-note erp7sync-note--refund">
					<strong class="erp7sync-note-label">
						<?php esc_html_e( 'Refund(s):', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</strong>
					<?php foreach ( $refund_credit_note_ids as $refund_info ) : ?>
						<span class="erp7sync-id erp7sync-id--refund">
							<?php
							$refund_label = sprintf( 'Refund #%d', $refund_info['refund_id'] );
							if ( ! empty( $refund_info['credit_note_id'] ) ) {
								$refund_label .= sprintf( ' → Credit Note %s', $refund_info['credit_note_id'] );
							} else {
								$refund_label .= ' → Credit Note pending';
							}
							echo esc_html( $refund_label );
							?>
						</span>
					<?php endforeach; ?>
				</p>
			<?php endif; ?>

			<?php if ( $erp7sync_can_update_odoo || $erp7sync_can_update_wc ) : ?>
				<div class="erp7sync-order-update">
					<?php if ( $erp7sync_can_update_odoo ) : ?>
						<p class="erp7sync-plain-row">
							<button type="button" id="erp7sync-update-odoo-order" class="button" data-order-id="<?php echo esc_attr( $order_id ); ?>">
								<span class="dashicons dashicons-upload erp7sync-icon-inline" aria-hidden="true"></span>
								<?php esc_html_e( 'Update Odoo Order', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</button>
						</p>
					<?php endif; ?>

					<?php if ( $erp7sync_can_update_wc ) : ?>
						<p class="erp7sync-plain-row">
							<button type="button" id="erp7sync-update-wc-order" class="button" data-order-id="<?php echo esc_attr( $order_id ); ?>">
								<span class="dashicons dashicons-download erp7sync-icon-inline" aria-hidden="true"></span>
								<?php esc_html_e( 'Update WC Order', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</button>
						</p>
					<?php endif; ?>

					<p id="erp7sync-order-update-message" class="erp7sync-inline-message"></p>
					<p class="description">
						<?php esc_html_e( 'Neither button changes this order\'s status. "Update Odoo Order" adds lines the sale order is missing and never edits or removes one it already has; "Update WC Order" re-reads the sale order and applies the status and field mappings your Orders settings allow.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</p>
				</div>
			<?php endif; ?>

			<?php if ( 'yes' === $odoo_synced ) : ?>
				<p class="erp7sync-status-row erp7sync-status-row--synced">
					<span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>
					<span class="erp7sync-status-label">
						<?php esc_html_e( 'Synced to Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</span>
					<?php if ( $odoo_synced_date ) : ?>
						<small class="erp7sync-status-date">
							<?php /* translators: %s: date and time the product was synced to Odoo. */ ?>
							<?php echo esc_html( sprintf( __( 'Synced on: %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $odoo_synced_date ) ); ?>
						</small>
					<?php endif; ?>
				</p>
			<?php elseif ( 'yes' === $odoo_imported ) : ?>
				<p class="erp7sync-status-row erp7sync-status-row--imported">
					<span class="dashicons dashicons-download" aria-hidden="true"></span>
					<span class="erp7sync-status-label">
						<?php esc_html_e( 'Imported from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</span>
				</p>
			<?php else : ?>
				<p class="erp7sync-status-row">
					<span class="dashicons dashicons-update" aria-hidden="true"></span>
					<span class="erp7sync-status-label">
						<?php esc_html_e( 'Not synced', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</span>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Enqueue scripts for order edit page
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue_order_edit_scripts( $hook ) {
		// Only load on order edit pages
		$screen_ids = array();
		if ( class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && 
			 \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
			if ( function_exists( 'wc_get_page_screen_id' ) ) {
				$screen_ids[] = wc_get_page_screen_id( 'shop_order' );
			} else {
				$screen_ids[] = 'woocommerce_page_wc-orders';
			}
		}
		$screen_ids[] = 'shop_order';
		$screen_ids[] = 'woocommerce_page_wc-orders';

		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, $screen_ids, true ) ) {
			return;
		}

		// Metabox/header styles (.erp7sync-*) live in admin.css.
		$erp7sync_admin_css     = ERP7SYNC_PLUGIN_DIR . 'assets/css/admin.css';
		$erp7sync_admin_css_ver = file_exists( $erp7sync_admin_css ) ? ERP7SYNC_VERSION . '.' . (string) filemtime( $erp7sync_admin_css ) : ERP7SYNC_VERSION;
		wp_enqueue_style( 'erp7sync-admin', ERP7SYNC_PLUGIN_URL . 'assets/css/admin.css', array(), $erp7sync_admin_css_ver );

		$invoice_js = ERP7SYNC_PLUGIN_DIR . 'assets/js/invoice-metabox.js';
		wp_enqueue_script(
			'erp7sync-invoice-metabox',
			ERP7SYNC_PLUGIN_URL . 'assets/js/invoice-metabox.js',
			array( 'jquery' ),
			ERP7SYNC_VERSION . '.' . (string) filemtime( $invoice_js ),
			true
		);
		$erp7sync_update_js = ERP7SYNC_PLUGIN_DIR . 'assets/js/order-update-metabox.js';
		if ( file_exists( $erp7sync_update_js ) ) {
			wp_enqueue_script(
				'erp7sync-order-update-metabox',
				ERP7SYNC_PLUGIN_URL . 'assets/js/order-update-metabox.js',
				array( 'jquery' ),
				ERP7SYNC_VERSION . '.' . (string) filemtime( $erp7sync_update_js ),
				true
			);
			wp_localize_script(
				'erp7sync-order-update-metabox',
				'erp7syncOrderUpdate',
				array(
					'nonce'   => wp_create_nonce( 'erp7sync_order_update' ),
					'strings' => array(
						'working'       => __( 'Working…', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						'update_odoo'   => __( 'Update Odoo Order', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						'update_wc'     => __( 'Update WC Order', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						'failed'        => __( 'The update did not run.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						'connect_error' => __( 'Error: could not reach the server. Nothing was changed.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					),
				)
			);
		}

		wp_localize_script(
			'erp7sync-invoice-metabox',
			'erp7syncInvoice',
			array(
				'nonce'   => wp_create_nonce( 'erp7sync_create_invoice' ),
				'strings' => array(
					'creating'       => __( 'Creating Invoice...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'created'        => __( 'Invoice Created', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'create'         => __( 'Create Invoice in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'error_creating' => __( 'Error creating invoice', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'connect_error'  => __( 'Error: Could not connect to server', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				),
			)
		);
	}

	/**
	 * Display Odoo order ID in order header (alternative display method)
	 *
	 * @param WC_Order $order Order object.
	 */
	public function display_odoo_order_id_in_header( $order ) {
		$odoo_order_id = erp7sync_get_order_meta( $order, '_erp7sync_order_id', true );
		$refunds = $order->get_refunds();
		$refund_credit_note_ids = array();
		if ( ! empty( $refunds ) ) {
			foreach ( $refunds as $refund ) {
				$refund_credit_note_id = erp7sync_get_order_meta( $refund, '_erp7sync_refund_id', true );
				$refund_credit_note_ids[] = array(
					'refund_id' => $refund->get_id(),
					'credit_note_id' => $refund_credit_note_id,
				);
			}
		}
		
		if ( ! empty( $odoo_order_id ) ) {
			?>
			<div class="erp7sync-order-header">
				<strong class="erp7sync-dark-label">
					<?php esc_html_e( 'Odoo Order ID:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
				</strong>
				<span class="erp7sync-id erp7sync-id--header">
					<?php
					$erp7sync_odoo_order_url = function_exists( 'erp7sync_get_odoo_record_url' ) ? erp7sync_get_odoo_record_url( $odoo_order_id ) : '';
					if ( '' !== $erp7sync_odoo_order_url ) :
						?>
						<a href="<?php echo esc_url( $erp7sync_odoo_order_url ); ?>" target="_blank" rel="noopener noreferrer" title="<?php esc_attr_e( 'Open this sale order in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>">
							<?php echo esc_html( $odoo_order_id ); ?>
							<span class="dashicons dashicons-external" aria-hidden="true"></span>
						</a>
					<?php else : ?>
						<?php echo esc_html( $odoo_order_id ); ?>
					<?php endif; ?>
				</span>
				<?php if ( ! empty( $refund_credit_note_ids ) ) : ?>
					<div class="erp7sync-order-header-refunds">
						<strong class="erp7sync-dark-label">
							<?php esc_html_e( 'Refund(s):', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</strong>
						<?php foreach ( $refund_credit_note_ids as $refund_info ) : ?>
							<span class="erp7sync-id erp7sync-id--refund erp7sync-id--small">
								<?php
								$refund_label = sprintf( 'Refund #%d', $refund_info['refund_id'] );
								if ( ! empty( $refund_info['credit_note_id'] ) ) {
									$refund_label .= sprintf( ' → Credit Note %s', $refund_info['credit_note_id'] );
								} else {
									$refund_label .= ' → Credit Note pending';
								}
								echo esc_html( $refund_label );
								?>
							</span>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>
			</div>
			<?php
		}
	}

}
