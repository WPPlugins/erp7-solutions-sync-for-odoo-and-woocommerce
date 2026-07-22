<?php
/**
 * Plugin Name: ERP7 Solutions Sync for Odoo and WooCommerce
 * Plugin URI: https://odooconnector.cloud
 * Description: Sync WooCommerce products, orders, customers, and inventory with Odoo ERP through the OdooConnector cloud service. Supports all Odoo versions via a single unified API.
 * Version: 1.0.0
 * Author: ERP7 Solutions
 * Text Domain: erp7-solutions-sync-for-odoo-and-woocommerce
 * Requires at least: 5.8
 * Tested up to: 7.0
 * WC requires at least: 7.0
 * WC tested up to: 10.0.4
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
define( 'ERP7SYNC_VERSION', '1.0.0' );
define( 'ERP7SYNC_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'ERP7SYNC_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'ERP7SYNC_PLUGIN_FILE', __FILE__ );
define( 'ERP7SYNC_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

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
					echo esc_html__( 'ERP7 Sync: deactivate the other Odoo Connector plugin (odoo-woocommerce) to avoid duplicate hooks and conflicting behavior.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
					echo '</p></div>';
				}
			);
		}
	}
);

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
	 * Batch processor handler
	 *
	 * @var ERP7Sync_Batch_Processor
	 */
	public $batch_processor;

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
		// Enqueue scripts for order edit page
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_order_edit_scripts' ) );

		// Order sync webhook (must run on rest_api_init for non-admin requests; Settings is only loaded in admin).
		add_action( 'rest_api_init', array( $this, 'register_order_sync_webhook_route' ) );
	}

	/**
	 * Register REST route for order-sync webhook so it works when middleware calls from outside (non-admin).
	 */
	public function register_order_sync_webhook_route() {
		register_rest_route(
			'odoo-connector/v1',
			'/order-sync-callback',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => array( $this, 'handle_order_sync_webhook_request' ),
			)
		);
		register_rest_route(
			'odoo-connector/v1',
			'/webhook',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => array( $this, 'handle_order_sync_webhook_request' ),
			)
		);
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
				if ( class_exists( 'ERP7Sync_Batch_Processor' ) ) {
					//$this->batch_processor = new ERP7Sync_Batch_Processor();
				}
				if ( class_exists( 'ERP7Sync_Dashboard' ) ) {
					$this->dashboard = new ERP7Sync_Dashboard();
				}
				if ( class_exists( 'ERP7Sync_Cache_Manager' ) ) {
					ERP7Sync_Cache_Manager::schedule_cache_refresh();
				}
				if ( class_exists( 'ERP7Sync_Product_Import' ) ) {
					$this->product_importer = new ERP7Sync_Product_Import();
				}
				if ( class_exists( 'ERP7Sync_Realtime_Sync' ) ) {
					$this->realtime_sync = new ERP7Sync_Realtime_Sync();
				}
				if ( $this->api && $this->logger ) {
					$this->init_sync_classes();
				}
			} elseif ( defined( 'DOING_CRON' ) && DOING_CRON && $this->api && $this->logger ) {
				// Cron: sync classes always initialize; the middleware API itself
				// enforces subscription status on each request.
				$this->init_sync_classes();
			} elseif ( $this->api && $this->logger && class_exists( 'ERP7Sync_Cron' ) && ! $this->cron ) {
				// Front-end / REST: load Cron so erp7sync_process_api_queue_all can be scheduled and run without wp-admin.
				$this->cron = new ERP7Sync_Cron();
			} elseif ( defined( 'WP_DEBUG' ) && WP_DEBUG && ( ! $this->api || ! $this->logger ) && $this->logger ) {
				$this->logger->warning(
					sprintf(
						'[ERP7 Sync] WARNING: API or Logger missing - API: %s, Logger: %s',
						$this->api ? 'exists' : 'missing',
						$this->logger ? 'exists' : 'missing'
					),
					'bootstrap'
				);
			}
		} catch ( Exception $e ) {
			if ( $this->logger ) {
				$this->logger->error( 'ERP7 Sync: Error initializing classes: ' . $e->getMessage(), 'bootstrap' );
			}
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
				$this->logger->error( 'ERP7 Sync: Error initializing sync classes: ' . $e->getMessage(), 'bootstrap' );
				$this->logger->debug( 'ERP7 Sync: Stack trace: ' . $e->getTraceAsString(), 'bootstrap' );
			}
		} catch ( Error $e ) {
			if ( $this->logger ) {
				$this->logger->error( 'ERP7 Sync: Fatal error initializing sync classes: ' . $e->getMessage(), 'bootstrap' );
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
	 * Translations are loaded automatically by WordPress.org since WP 4.6;
	 * no manual load_plugin_textdomain() call is needed.
	 *
	 * @since  1.0.0
	 */
	public function load_textdomain() {}

	/**
	 * Enqueue admin scripts and styles
	 *
	 * @param  string $hook Current admin page hook.
	 * @since  1.0.0
	 */
	public function admin_scripts( $hook ) {
		if ( false !== strpos( $hook, 'wc-odoo' ) ) {
			wp_enqueue_style( 'erp7sync-admin', ERP7SYNC_PLUGIN_URL . 'assets/css/admin.css', array(), ERP7SYNC_VERSION );
			wp_enqueue_script( 'erp7sync-admin', ERP7SYNC_PLUGIN_URL . 'assets/js/admin.js', array( 'jquery' ), ERP7SYNC_VERSION, true );
			wp_localize_script(
				'erp7sync-admin',
				'erp7sync_ajax',
				array(
					'ajax_url' => admin_url( 'admin-ajax.php' ),
					'nonce' => wp_create_nonce( 'erp7sync_nonce' ),
					'strings' => array(
						'sync_started' => __( 'Sync started...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						'sync_completed' => __( 'Sync completed successfully!', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						'sync_error' => __( 'Sync failed. Please check the logs.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					),
				)
			);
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

		// Subscription status notice — cache-only so plugins.php never blocks on middleware.
		if ( class_exists( 'ERP7Sync_SaaS_Validator' ) ) {
			$saas_validator = ERP7Sync_SaaS_Validator::get_instance();
			$subscription_status = $saas_validator->get_cached_subscription_status();
			$check_failed = get_transient( 'erp7sync_subscription_check_failed' );
			$message = '';
			$notice_type = 'error';

			if ( null === $subscription_status ) {
				// No cached status yet: optional info without a network call.
				$notice_type = 'info';
				$message = __( 'ERP7 Sync uses the OdooConnector cloud service. Configure your connection under WooCommerce → ERP7 Sync.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
			} elseif ( false !== $check_failed || empty( $subscription_status['has_active'] ) ) {
				if ( ! empty( $subscription_status['has_subscription'] ) ) {
					if ( 'expired' === $subscription_status['status'] ) {
						$message = __( 'Your subscription has expired. Please renew to continue using ERP7 Sync.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
					} elseif ( 'canceled' === $subscription_status['status'] ) {
						$message = __( 'Your subscription has been canceled. Please subscribe to continue using ERP7 Sync.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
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
					'<strong>' . esc_html__( 'ERP7 Sync:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</strong> ' .
					esc_html( $message ) .
					' <a href="' . esc_url( admin_url( 'admin.php?page=wc-odoo-settings&tab=features' ) ) . '">' . esc_html__( 'View Features', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</a>' .
					'</p></div>';
			}
		}

		// Connection status notice.
		if ( class_exists( 'ERP7Sync_Connection_Validator' ) ) {
			$connection_status = ERP7Sync_Connection_Validator::get_connection_status();

			if ( ! $connection_status['has_settings'] ) {
				echo '<div class="notice notice-warning is-dismissible"><p>' .
					'<strong>' . esc_html__( 'ERP7 Sync:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</strong> ' .
					esc_html__( 'API settings are not configured. Please configure the Odoo API settings to enable synchronization.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) .
					' <a href="' . esc_url( admin_url( 'admin.php?page=wc-odoo-settings&tab=connection' ) ) . '">' . esc_html__( 'Configure Now', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</a>' .
					'</p></div>';
			} elseif ( ! $connection_status['is_valid'] ) {
				echo '<div class="notice notice-error is-dismissible"><p>' .
					'<strong>' . esc_html__( 'ERP7 Sync:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</strong> ' .
					esc_html__( 'Connection to Odoo failed. Automatic synchronization is disabled until connection is restored.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) .
					' <a href="' . esc_url( admin_url( 'admin.php?page=wc-odoo-settings&tab=connection' ) ) . '">' . esc_html__( 'Check Settings', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</a>' .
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
	 * AJAX handler to get last sync time for real-time updates
	 */
	public function ajax_get_last_sync_time() {
		check_ajax_referer( 'erp7sync_ajax', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		// Get last sync time using the same logic as dashboard
		$logger = new ERP7Sync_Logger();
		$recent_logs = $logger->get_logs( 1, 1 );
		$last_sync = ! empty( $recent_logs['logs'] ) 
			? human_time_diff( strtotime( $recent_logs['logs'][0]->log_time ), current_time( 'timestamp' ) ) . ' ' . __( 'ago', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) 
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

		?>
		<div class="odoo-order-info" style="padding: 10px 0;">
			<?php if ( ! empty( $odoo_order_id ) ) : ?>
				<p style="margin: 10px 0; padding: 10px; background: #f0f6fc; border-left: 4px solid #2271b1; border-radius: 3px;">
					<strong style="display: block; margin-bottom: 5px; color: #1d2327;">
						<?php esc_html_e( 'Odoo Order ID:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</strong>
					<span style="font-size: 18px; font-weight: bold; color: #2271b1; font-family: monospace;">
						<?php echo esc_html( $odoo_order_id ); ?>
					</span>
				</p>
			<?php else : ?>
				<p style="margin: 10px 0; padding: 10px; background: #fcf0f1; border-left: 4px solid #d63638; border-radius: 3px;">
					<span class="dashicons dashicons-warning" style="color: #d63638; vertical-align: middle;"></span>
					<strong style="color: #1d2327;">
						<?php esc_html_e( 'Odoo Order ID:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</strong>
					<span style="color: #646970; margin-left: 5px;">
						<?php esc_html_e( 'Not available', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</span>
				</p>
			<?php endif; ?>

			<?php if ( ! empty( $odoo_invoice_id ) ) : ?>
				<p style="margin: 10px 0; padding: 10px; background: #f0f9ff; border-left: 4px solid #00a32a; border-radius: 3px;">
					<strong style="display: block; margin-bottom: 5px; color: #1d2327;">
						<?php esc_html_e( 'Odoo Invoice ID:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</strong>
					<span style="font-size: 16px; font-weight: bold; color: #00a32a; font-family: monospace;">
						<?php echo esc_html( $odoo_invoice_id ); ?>
					</span>
				</p>
			<?php elseif ( $can_create_invoice ) : ?>
				<p style="margin: 10px 0;">
					<button type="button" id="wc-odoo-create-invoice-btn" class="button button-primary" data-order-id="<?php echo esc_attr( $order_id ); ?>">
						<span class="dashicons dashicons-media-document" style="vertical-align: middle; margin-top: 3px;"></span>
						<?php esc_html_e( 'Create Invoice in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</button>
					<span id="wc-odoo-invoice-message" style="display: none; margin-left: 10px;"></span>
				</p>
			<?php endif; ?>

			<?php if ( ! empty( $refund_credit_note_ids ) ) : ?>
				<p style="margin: 10px 0; padding: 10px; background: #f7f7ff; border-left: 4px solid #6b5cff; border-radius: 3px;">
					<strong style="display: block; margin-bottom: 5px; color: #1d2327;">
						<?php esc_html_e( 'Refund(s):', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</strong>
					<?php foreach ( $refund_credit_note_ids as $refund_info ) : ?>
						<span style="display: block; font-size: 14px; font-weight: 600; color: #6b5cff; font-family: monospace;">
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

			<?php if ( 'yes' === $odoo_synced ) : ?>
				<p style="margin: 10px 0; display: flex; align-items: center; gap: 5px;">
					<span class="dashicons dashicons-yes-alt" style="color: #00a32a;"></span>
					<span style="color: #00a32a; font-weight: 600;">
						<?php esc_html_e( 'Synced to Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</span>
					<?php if ( $odoo_synced_date ) : ?>
						<br><small style="color: #646970; margin-left: 24px;">
							<?php /* translators: %s: date and time the product was synced to Odoo. */ ?>
							<?php echo esc_html( sprintf( __( 'Synced on: %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $odoo_synced_date ) ); ?>
						</small>
					<?php endif; ?>
				</p>
			<?php elseif ( 'yes' === $odoo_imported ) : ?>
				<p style="margin: 10px 0; display: flex; align-items: center; gap: 5px;">
					<span class="dashicons dashicons-download" style="color: #2271b1;"></span>
					<span style="color: #2271b1; font-weight: 600;">
						<?php esc_html_e( 'Imported from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</span>
				</p>
			<?php else : ?>
				<p style="margin: 10px 0; display: flex; align-items: center; gap: 5px;">
					<span class="dashicons dashicons-update" style="color: #646970;"></span>
					<span style="color: #646970;">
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

		wp_add_inline_script( 'jquery', "
		jQuery(document).ready(function($) {
			$('#wc-odoo-create-invoice-btn').on('click', function(e) {
				e.preventDefault();
				var btn = $(this);
				var orderId = btn.data('order-id');
				var messageEl = $('#wc-odoo-invoice-message');
				
				btn.prop('disabled', true).text('Creating Invoice...');
				messageEl.hide();
				
				$.ajax({
					url: ajaxurl,
					type: 'POST',
					data: {
						action: 'erp7sync_create_invoice',
						order_id: orderId,
						nonce: '" . wp_create_nonce( 'erp7sync_create_invoice' ) . "'
					},
					success: function(response) {
						if (response.success) {
							btn.removeClass('button-primary').addClass('button-secondary').prop('disabled', true).html('<span class=\"dashicons dashicons-yes-alt\" style=\"vertical-align: middle; margin-top: 3px;\"></span> Invoice Created');
							messageEl.css('color', '#00a32a').empty().append($('<strong>').text('✓ ' + response.data.message)).show();
							// Reload page after 2 seconds to show invoice ID
							setTimeout(function() {
								location.reload();
							}, 2000);
						} else {
							btn.prop('disabled', false).html('<span class=\"dashicons dashicons-media-document\" style=\"vertical-align: middle; margin-top: 3px;\"></span> Create Invoice in Odoo');
							messageEl.css('color', '#d63638').empty().append($('<strong>').text('✗ ' + (response.data && response.data.message ? response.data.message : 'Error creating invoice'))).show();
						}
					},
					error: function() {
						btn.prop('disabled', false).html('<span class=\"dashicons dashicons-media-document\" style=\"vertical-align: middle; margin-top: 3px;\"></span> Create Invoice in Odoo');
						messageEl.css('color', '#d63638').empty().append($('<strong>').text('✗ Error: Could not connect to server')).show();
					}
				});
			});
		});
		" );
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
			<div style="margin: 15px 0; padding: 12px; background: #f0f6fc; border: 1px solid #c3c4c7; border-radius: 4px;">
				<strong style="color: #1d2327; font-size: 14px;">
					<?php esc_html_e( 'Odoo Order ID:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
				</strong>
				<span style="font-size: 16px; font-weight: bold; color: #2271b1; margin-left: 8px; font-family: monospace;">
					<?php echo esc_html( $odoo_order_id ); ?>
				</span>
				<?php if ( ! empty( $refund_credit_note_ids ) ) : ?>
					<div style="margin-top: 8px;">
						<strong style="color: #1d2327; font-size: 13px;">
							<?php esc_html_e( 'Refund(s):', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</strong>
						<?php foreach ( $refund_credit_note_ids as $refund_info ) : ?>
							<span style="display: block; font-size: 13px; font-weight: 600; color: #6b5cff; font-family: monospace;">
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
