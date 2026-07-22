<?php
/**
 * Enhanced Settings Page Class
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings Page Class
 *
 * Handles the plugin's settings page and configuration.
 */
class ERP7Sync_Settings {

	/**
	 * Dashboard instance
	 *
	 * @var ERP7Sync_Dashboard
	 */
	private $dashboard;

	/**
	 * Request-level cache for get_unified_settings() to avoid repeated DB/rebuild work.
	 *
	 * @var array|null
	 */
	private static $unified_settings_cache = null;

	/**
	 * Log a debug message through the plugin logger.
	 *
	 * @param string $message Log message.
	 */
	private function log_debug( $message ) {
		if ( class_exists( 'ERP7Sync_Logger' ) ) {
			( new ERP7Sync_Logger() )->debug( $message, 'settings' );
		}
	}

	/**
	 * Log an error message through the plugin logger.
	 *
	 * @param string $message Log message.
	 */
	private function log_error( $message ) {
		if ( class_exists( 'ERP7Sync_Logger' ) ) {
			( new ERP7Sync_Logger() )->error( $message, 'settings' );
		}
	}

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'admin_menu', array( $this, 'add_admin_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_scripts' ) );

		// Handle clear_db functionality.
		add_action( 'admin_init', array( $this, 'handle_clear_db' ) );

		// AJAX handlers.
		add_action( 'wp_ajax_erp7sync_test_connection', array( $this, 'ajax_test_connection' ) );
		add_action( 'wp_ajax_erp7sync_sync_orders', array( $this, 'ajax_sync_orders' ) );

		// MVP AJAX handlers (orders always available in Lite).
		add_action( 'wp_ajax_erp7sync_import_all_orders', array( $this, 'ajax_import_all_orders' ) );
		add_action( 'wp_ajax_erp7sync_cancel_order_import', array( $this, 'ajax_cancel_order_import' ) );
		add_action( 'wp_ajax_erp7sync_check_import_status', array( $this, 'ajax_check_import_status' ) );
		add_action( 'wp_ajax_erp7sync_resume_import', array( $this, 'ajax_resume_import' ) );
		add_action( 'wp_ajax_erp7sync_get_batch_progress', array( $this, 'ajax_get_batch_progress' ) );
		add_action( 'wp_ajax_erp7sync_run_queue_now', array( $this, 'ajax_run_queue_now' ) );
		add_action( 'wp_ajax_erp7sync_get_queue_status', array( $this, 'ajax_get_queue_status' ) );
		add_action( 'wp_ajax_erp7sync_export_orders', array( $this, 'ajax_export_orders' ) );
		add_action( 'wp_ajax_erp7sync_wake_order_export', array( $this, 'ajax_wake_order_export' ) );
		add_action( 'wp_ajax_erp7sync_get_sync_progress', array( $this, 'ajax_get_sync_progress' ) );
		add_action( 'wp_ajax_erp7sync_stop_order_export', array( $this, 'ajax_stop_order_export' ) );
		add_action( 'wp_ajax_erp7sync_clear_all_queues', array( $this, 'ajax_clear_all_queues' ) );

		// Cache management AJAX.
		add_action( 'wp_ajax_erp7sync_refresh_cache', array( $this, 'ajax_refresh_cache' ) );
		add_action( 'wp_ajax_erp7sync_clear_cache', array( $this, 'ajax_clear_cache' ) );
		add_action( 'wp_ajax_erp7sync_get_cache_status', array( $this, 'ajax_get_cache_status' ) );

		// Odoo data fetching AJAX.
		add_action( 'wp_ajax_erp7sync_get_companies', array( $this, 'ajax_get_companies' ) );
		add_action( 'wp_ajax_erp7sync_get_warehouses', array( $this, 'ajax_get_warehouses' ) );
		add_action( 'wp_ajax_erp7sync_get_price_lists', array( $this, 'ajax_get_price_lists' ) );
		add_action( 'wp_ajax_erp7sync_get_accounts', array( $this, 'ajax_get_accounts' ) );
		add_action( 'wp_ajax_erp7sync_get_taxes', array( $this, 'ajax_get_taxes' ) );
		add_action( 'wp_ajax_erp7sync_get_journals', array( $this, 'ajax_get_journals' ) );
		add_action( 'wp_ajax_erp7sync_get_fiscal_positions', array( $this, 'ajax_get_fiscal_positions' ) );
		add_action( 'wp_ajax_erp7sync_get_payment_terms', array( $this, 'ajax_get_payment_terms' ) );
		add_action( 'wp_ajax_erp7sync_get_categories', array( $this, 'ajax_get_categories' ) );

		// Log management AJAX.
		add_action( 'wp_ajax_erp7sync_download_logs', array( $this, 'ajax_download_logs' ) );
		add_action( 'wp_ajax_erp7sync_clear_logs', array( $this, 'ajax_clear_logs' ) );

		// Initialize dashboard.
		$this->dashboard = new ERP7Sync_Dashboard();
		
		// Ensure queue worker continues processing on admin page loads
		add_action( 'admin_init', array( $this, 'ensure_queue_worker_continues' ), 99 );
	}
	
	/**
	 * Ensure queue worker continues processing if there are pending jobs
	 * This runs on every admin page load to keep the queue processing
	 */
	public function ensure_queue_worker_continues() {
		// Only run on admin pages
		if ( ! is_admin() ) {
			return;
		}

		// Skip on AJAX requests to avoid slowing every admin-ajax.php call (progress polls, etc.)
		if ( defined( 'DOING_AJAX' ) && DOING_AJAX ) {
			return;
		}

		// Skip when loading our settings page to keep it fast (worker is triggered by cron / other admin pages)
		$current_page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin page check; value sanitized.
		if ( 'wc-odoo-settings' === $current_page ) {
			return;
		}

		// Throttle: run at most once per 60 seconds to avoid DB/cron on every admin page load
		$last = get_transient( 'erp7sync_queue_ensure_last' );
		if ( false !== $last && ( time() - (int) $last ) < 60 ) {
			return;
		}

		// Check if queue system is available
		if ( ! class_exists( 'ERP7Sync_Queue' ) ) {
			return;
		}
		
		// Check if there are jobs in the queue
		$orders_queue_size = ERP7Sync_Queue::size( 'orders' );
		$default_queue_size = ERP7Sync_Queue::size( 'default' );
		
		// Check if product import is running
		$product_import_running = get_option( 'erp7sync_product_import_running', false );
		
		set_transient( 'erp7sync_queue_ensure_last', time(), 60 );

		// If there are jobs or import is running, ensure cron is scheduled only.
		// Do not call spawn_cron()/triggerWorker() here — loopback HTTP stalls Local/admin pages.
		if ( $orders_queue_size > 0 || $default_queue_size > 0 || $product_import_running ) {
			if ( ! wp_next_scheduled( 'erp7sync_process_queue' ) ) {
				wp_schedule_event( time() + 5, 'every_minute', 'erp7sync_process_queue' );
			}
		}
	}

	/**
	 * Add admin menu.
	 */
	public function add_admin_menu() {
		add_submenu_page(
			'woocommerce',
			__( 'ERP7 Sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			__( 'ERP7 Sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'manage_options',
			'wc-odoo-settings',
			array( $this, 'settings_page' )
		);
	}

	/**
	 * Enqueue admin scripts and styles.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue_scripts( $hook ) {
		if ( false === strpos( $hook, 'wc-odoo-settings' ) ) {
			return;
		}

		wp_enqueue_script( 'jquery' );

		// Enqueue subscription assets on features tab.
		$current_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin tab check; value sanitized.
		if ( in_array( $current_tab, array( 'features', 'pricing' ), true ) ) {
			wp_enqueue_style( 'erp7sync-subscription', ERP7SYNC_PLUGIN_URL . 'assets/css/subscription.css', array(), ERP7SYNC_VERSION );
			wp_enqueue_script( 'erp7sync-subscription', ERP7SYNC_PLUGIN_URL . 'assets/js/subscription.js', array( 'jquery' ), ERP7SYNC_VERSION, true );
			wp_localize_script( 'erp7sync-subscription', 'erp7syncSubscription', array( 'nonce' => wp_create_nonce( 'erp7sync_subscription_nonce' ) ) );
		}

		// Enqueue dashboard CSS.
		wp_enqueue_style(
			'wc-odoo-dashboard',
			ERP7SYNC_PLUGIN_URL . 'assets/css/dashboard.css',
			array(),
			ERP7SYNC_VERSION
		);

		// Enqueue admin JS.
		wp_enqueue_script(
			'erp7sync-admin',
			ERP7SYNC_PLUGIN_URL . 'assets/js/admin.js',
			array( 'jquery' ),
			ERP7SYNC_VERSION,
			true
		);

		wp_localize_script(
			'erp7sync-admin',
			'erp7sync_ajax',
			array(
				'ajax_url' => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( 'erp7sync_nonce' ),
				'rest_nonce' => wp_create_nonce( 'wp_rest' ),
				'is_pro' => true,
				'strings' => array(
					'success' => __( 'Success!', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'error' => __( 'Error!', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'loading' => __( 'Loading...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'sync_started' => __( 'Sync started...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'sync_completed' => __( 'Sync completed successfully!', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'sync_failed' => __( 'Sync failed. Please check the logs.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'connection_testing' => __( 'Testing connection...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'connection_success' => __( 'Connection successful!', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'connection_failed' => __( 'Connection failed. Please check your settings.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'select_company' => __( 'Select a company to load options.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				),
			)
		);

		wp_enqueue_script(
			'erp7sync-settings-connection',
			ERP7SYNC_PLUGIN_URL . 'assets/js/erp7sync-settings-connection.js',
			array(),
			ERP7SYNC_VERSION,
			true
		);
	}

	/**
	 * Register plugin settings.
	 */
	public function register_settings() {
		// Only register when loading our settings page to avoid slowing other admin pages.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only check for current page
		if ( ! isset( $_REQUEST['page'] ) || 'wc-odoo-settings' !== $_REQUEST['page'] ) {
			return;
		}
		// Connection Settings.
		register_setting( 'erp7sync_connection_settings', 'erp7sync_version', array( $this, 'sanitize_version_slug' ) );
		register_setting( 'erp7sync_connection_settings', 'erp7sync_api_url', array( $this, 'sanitize_url' ) );
		register_setting( 'erp7sync_connection_settings', 'erp7sync_odoo_url', array( $this, 'sanitize_url' ) );
		register_setting( 'erp7sync_connection_settings', 'erp7sync_database', array( $this, 'sanitize_text' ) );
		register_setting( 'erp7sync_connection_settings', 'erp7sync_username', array( $this, 'sanitize_text' ) );
		register_setting( 'erp7sync_connection_settings', 'erp7sync_password', array( $this, 'sanitize_text' ) );
		register_setting( 'erp7sync_connection_settings', 'erp7sync_debug_mode', array( $this, 'sanitize_bool' ) );

		// General Configuration Settings.
		register_setting( 'erp7sync_config_settings', 'erp7sync_company', array( $this, 'sanitize_int' ) );
		register_setting( 'erp7sync_config_settings', 'erp7sync_invoice_journal', array( $this, 'sanitize_int' ) );
		register_setting( 'erp7sync_config_settings', 'erp7sync_fiscal_position', array( $this, 'sanitize_int' ) );
		register_setting( 'erp7sync_config_settings', 'erp7sync_sku_mapping', array( $this, 'sanitize_text' ) );
		register_setting( 'erp7sync_config_settings', 'erp7sync_default_tax', array( $this, 'sanitize_int' ) );
		register_setting( 'erp7sync_config_settings', 'erp7sync_shipping_tax', array( $this, 'sanitize_int' ) );
		register_setting( 'erp7sync_config_settings', 'erp7sync_use_fiscal_positions', array( $this, 'sanitize_bool' ) );

		// Product Settings (Import from Odoo).
		register_setting( 'erp7sync_product_settings', 'erp7sync_product_sync_enabled', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_product_settings', 'erp7sync_product_import_enabled', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_product_settings', 'erp7sync_product_import_frequency', array( $this, 'sanitize_cron_interval' ) );
		register_setting( 'erp7sync_product_settings', 'erp7sync_product_import_batch_size', array( $this, 'sanitize_int' ) );
		register_setting( 'erp7sync_product_settings', 'erp7sync_product_import_update', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_product_settings', 'erp7sync_product_import_update_stocks', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_product_settings', 'erp7sync_product_import_update_price', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_product_settings', 'erp7sync_product_import_categories', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_product_settings', 'erp7sync_product_import_attributes', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_product_settings', 'erp7sync_stock_update_frequency', array( $this, 'sanitize_cron_interval' ) );
		register_setting( 'erp7sync_product_settings', 'erp7sync_price_update_frequency', array( $this, 'sanitize_cron_interval' ) );
		register_setting( 'erp7sync_product_settings', 'erp7sync_product_import_include_description', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_product_settings', 'erp7sync_product_import_include_images', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_product_settings', 'erp7sync_product_import_include_other_data', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_product_settings', 'erp7sync_stock_sync_update_price', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_product_settings', 'erp7sync_product_import_exclude_categories', array( $this, 'sanitize_array' ) );
		register_setting( 'erp7sync_product_settings', 'erp7sync_product_import_exclude_description', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_product_settings', 'erp7sync_product_import_exclude_pos', array( $this, 'sanitize_bool' ) );

		// Customer Settings (Export to Odoo).
		register_setting( 'erp7sync_customer_settings', 'erp7sync_customer_export_enabled', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_customer_settings', 'erp7sync_customer_export_roles', array( $this, 'sanitize_array' ) );

		// Order Settings (Export to Odoo).
		register_setting( 'erp7sync_order_settings', 'erp7sync_order_export_on_checkout', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_order_settings', 'erp7sync_order_export_on_checkout', array( $this, 'sanitize_bool' ) );

		// Import Settings (Products from Odoo) - Legacy.
		register_setting( 'erp7sync_import_settings', 'erp7sync_auto_import_products', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_import_settings', 'erp7sync_import_interval', array( $this, 'sanitize_cron_interval' ) );
		register_setting( 'erp7sync_import_settings', 'erp7sync_import_batch_size', array( $this, 'sanitize_int' ) );
		register_setting( 'erp7sync_import_settings', 'erp7sync_import_update_price', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_import_settings', 'erp7sync_import_update_stock', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_import_settings', 'erp7sync_import_exclude_pos', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_import_settings', 'erp7sync_import_exclude_description', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_import_settings', 'erp7sync_import_exclude_categories', array( $this, 'sanitize_array' ) );
		register_setting( 'erp7sync_import_settings', 'erp7sync_import_categories', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_import_settings', 'erp7sync_import_categories_interval', array( $this, 'sanitize_cron_interval' ) );
		register_setting( 'erp7sync_import_settings', 'erp7sync_import_attributes', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_import_settings', 'erp7sync_import_attributes_interval', array( $this, 'sanitize_cron_interval' ) );
		register_setting( 'erp7sync_import_settings', 'erp7sync_import_order_status', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_import_settings', 'erp7sync_import_order_status_interval', array( $this, 'sanitize_cron_interval' ) );
		register_setting( 'erp7sync_import_settings', 'erp7sync_import_customers', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_import_settings', 'erp7sync_import_customers_interval', array( $this, 'sanitize_cron_interval' ) );
		register_setting( 'erp7sync_import_settings', 'erp7sync_import_refunds', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_import_settings', 'erp7sync_import_refunds_interval', array( $this, 'sanitize_cron_interval' ) );
		register_setting( 'erp7sync_import_settings', 'erp7sync_import_coupons', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_import_settings', 'erp7sync_import_coupons_interval', array( $this, 'sanitize_cron_interval' ) );

		// Export Settings (Orders/Customers to Odoo).
		register_setting( 'erp7sync_export_settings', 'erp7sync_auto_export_orders', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_export_settings', 'erp7sync_export_order_status', array( $this, 'sanitize_array' ) );
		register_setting( 'erp7sync_export_settings', 'erp7sync_auto_export_customers', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_export_settings', 'erp7sync_export_guest_customers', array( $this, 'sanitize_bool' ) );

	}

	/**
	 * Render settings page.
	 */
	public function settings_page() {
		// Subscription status: shown in the notice/pricing tab; no longer gates access to other tabs.
		$has_active_subscription = true;
		if ( class_exists( 'ERP7Sync_SaaS_Validator' ) ) {
			$saas_validator = ERP7Sync_SaaS_Validator::get_instance();
			$subscription_status = $saas_validator->get_subscription_status();
			$has_active_subscription = $subscription_status['has_active'];
			if ( $has_active_subscription && false !== get_transient( 'erp7sync_subscription_check_failed' ) ) {
				delete_transient( 'erp7sync_subscription_check_failed' );
			}
		}

		// Get connection status
		$connection_status = ERP7Sync_Connection_Validator::get_connection_status();
		$is_connected = $connection_status['is_valid'] ?? false;
		$unified_settings = $this->get_unified_settings();
		$api_url = $unified_settings['api_url'] ?? '';
		$connection_configured = ! empty( $api_url );

		$requested_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin tab routing; value sanitized.

		// If no tab specified, land on dashboard or connection depending on connection status.
		if ( null === $requested_tab ) {
			if ( $is_connected ) {
				wp_safe_redirect( admin_url( 'admin.php?page=wc-odoo-settings&tab=dashboard' ) );
				exit;
			}
			wp_safe_redirect( admin_url( 'admin.php?page=wc-odoo-settings&tab=connection' ) );
			exit;
		}

		// Legacy alias: Pricing tab renamed to Features.
		if ( 'pricing' === $requested_tab ) {
			wp_safe_redirect( admin_url( 'admin.php?page=wc-odoo-settings&tab=features' ) );
			exit;
		}

		$active_tab = $requested_tab;

		// Redirect to connection tab if not configured and trying to access other tabs.
		$allowed_tabs_without_config = array( 'connection', 'logs', 'issues', 'features' );
		if ( ! $connection_configured && ! in_array( $active_tab, $allowed_tabs_without_config, true ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=wc-odoo-settings&tab=connection' ) );
			exit;
		}
		
		// Redirect dashboard to connection if not connected
		if ( 'dashboard' === $active_tab && ! $is_connected ) {
			wp_safe_redirect( admin_url( 'admin.php?page=wc-odoo-settings&tab=connection' ) );
			exit;
		}

		// Show success message if database was cleared.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin notice flag after redirect.
		if ( isset( $_GET['cleared'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['cleared'] ) ) ) {
			$notice_message = get_transient( 'erp7sync_clear_db_notice' );
			if ( $notice_message ) {
				delete_transient( 'erp7sync_clear_db_notice' );
				echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $notice_message ) . '</p></div>';
			} else {
				echo '<div class="notice notice-success is-dismissible"><p>';
				esc_html_e( 'All plugin data has been cleared successfully. You can now start fresh.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				echo '</p></div>';
			}
		}

		// Show success message if settings were saved.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin notice flag after options save.
		if ( isset( $_GET['settings-updated'] ) && 'true' === sanitize_text_field( wp_unslash( $_GET['settings-updated'] ) ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>';
			esc_html_e( 'Settings saved successfully!', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
			echo '</p></div>';
		}

		// Show file load time profile when ?erp7sync_profile=1 (helps find slow files).
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin-only profiling flag; no state change.
		if ( isset( $_GET['erp7sync_profile'] ) && ! empty( $GLOBALS['erp7sync_load_times'] ) ) {
			$times = $GLOBALS['erp7sync_load_times'];
			$total = array_sum( array_column( $times, 'ms' ) );
			usort( $times, function ( $a, $b ) {
				return $b['ms'] <=> $a['ms'];
			} );
			echo '<div class="notice notice-info" style="margin: 15px 0; padding: 12px 15px;">';
			echo '<p><strong>' . esc_html__( 'ERP7 Sync: File load times (ms)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</strong></p>';
			echo '<table style="border-collapse: collapse; margin-top: 8px; font-size: 12px;">';
			echo '<tr style="background: #f0f0f1;"><th style="text-align: left; padding: 4px 12px 4px 0;">' . esc_html__( 'File', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</th><th style="text-align: right; padding: 4px 0;">ms</th></tr>';
			foreach ( $times as $row ) {
				echo '<tr><td style="padding: 2px 12px 2px 0;">' . esc_html( $row['file'] ) . '</td><td style="text-align: right;">' . esc_html( (string) $row['ms'] ) . '</td></tr>';
			}
			echo '<tr style="background: #f0f0f1; font-weight: 600;"><td style="padding: 6px 12px 6px 0;">' . esc_html__( 'Total (includes only)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</td><td style="text-align: right;">' . esc_html( (string) round( $total, 2 ) ) . '</td></tr>';
			echo '</table>';
			echo '<p style="margin: 8px 0 0; font-size: 11px; color: #646970;">' . esc_html__( 'Remove ?erp7sync_profile=1 from the URL to hide this.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</p>';
			echo '</div>';
		}

		// Show clear DB button for admins.
		$clear_db_url = wp_nonce_url(
			add_query_arg(
				array(
					'page' => 'wc-odoo-settings',
					'clear_db' => '1',
				),
				admin_url( 'admin.php' )
			),
			'clear_odoo_db'
		);

		// Connection status already retrieved above, reuse it for badge display
		
		// Determine badge text and styling based on connection status.
		// Keep text aligned with the connection panel status text.
		$badge_text = esc_html( $connection_status['status_text'] ?? __( 'Not Configured', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		if ( $connection_status['is_valid'] ) {
			$badge_icon = 'yes-alt';
			$badge_style = 'background: #d4edda; color: #155724; border: 1px solid #c3e6cb;';
		} elseif ( ! $connection_status['has_settings'] ) {
			$badge_icon = 'warning';
			$badge_style = 'background: #fff3cd; color: #856404; border: 1px solid #ffeaa7;';
		} else {
			$badge_icon = 'warning';
			$badge_style = 'background: #f8d7da; color: #721c24; border: 1px solid #f5c6cb;';
		}

		?>
		<div class="wrap wc-odoo-settings">
			<div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 20px;">
				<h1 style="margin: 0;"><?php esc_html_e( 'ERP7 Sync for Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h1>

				<!-- Connection Status Badge -->
				<span class="wc-odoo-connection-badge" style="display: inline-flex; align-items: center; gap: 8px; padding: 6px 12px; border-radius: 4px; font-size: 13px; font-weight: 500; <?php echo esc_attr( $badge_style ); ?>">
					<span class="wc-odoo-connection-badge-icon dashicons dashicons-<?php echo esc_attr( $badge_icon ); ?>" style="font-size: 18px;"></span>
					<span class="wc-odoo-connection-badge-text"><?php echo esc_html( $badge_text ); ?></span>
				</span>
			</div>
			
			<nav class="nav-tab-wrapper">
				<?php if ( $is_connected ) : ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-odoo-settings&tab=dashboard' ) ); ?>"
				   class="nav-tab <?php echo 'dashboard' === $active_tab ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'Dashboard', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
				</a>
				<?php endif; ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-odoo-settings&tab=connection' ) ); ?>"
				   class="nav-tab <?php echo 'connection' === $active_tab ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'API Settings', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
				</a>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-odoo-settings&tab=configuration' ) ); ?>"
				   class="nav-tab <?php echo 'configuration' === $active_tab ? 'nav-tab-active' : ''; ?> <?php echo ! $connection_configured ? 'nav-tab-disabled' : ''; ?>">
					<?php esc_html_e( 'Configurations', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
				</a>
				<?php
				$extra_tabs = apply_filters( 'erp7sync_settings_tabs', array() );
				if ( is_array( $extra_tabs ) ) {
					foreach ( $extra_tabs as $tab_key => $tab_label ) {
						$tab_key = sanitize_key( (string) $tab_key );
						if ( '' === $tab_key ) {
							continue;
						}
						?>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-odoo-settings&tab=' . rawurlencode( $tab_key ) ) ); ?>"
						   class="nav-tab <?php echo $active_tab === $tab_key ? 'nav-tab-active' : ''; ?> <?php echo ! $connection_configured ? 'nav-tab-disabled' : ''; ?>">
							<?php echo esc_html( $tab_label ); ?>
						</a>
						<?php
					}
				}
				?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-odoo-settings&tab=orders' ) ); ?>"
				   class="nav-tab <?php echo 'orders' === $active_tab ? 'nav-tab-active' : ''; ?> <?php echo ! $connection_configured ? 'nav-tab-disabled' : ''; ?>">
					<?php esc_html_e( 'Orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
				</a>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-odoo-settings&tab=cache' ) ); ?>"
				   class="nav-tab <?php echo 'cache' === $active_tab ? 'nav-tab-active' : ''; ?> <?php echo ! $connection_configured ? 'nav-tab-disabled' : ''; ?>">
					<?php esc_html_e( 'Cache Management', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
				</a>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-odoo-settings&tab=logs' ) ); ?>"
				   class="nav-tab <?php echo 'logs' === $active_tab ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'Logs', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
				</a>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-odoo-settings&tab=issues' ) ); ?>"
				   class="nav-tab <?php echo 'issues' === $active_tab ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'Issues', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
				</a>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-odoo-settings&tab=features' ) ); ?>" class="nav-tab <?php echo 'features' === $active_tab ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Features', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></a>
			</nav>

			<div class="tab-content">
				<?php
				switch ( $active_tab ) {
					case 'features':
						$this->render_pricing_tab();
						break;
					case 'dashboard':
						$this->render_dashboard_tab();
						break;
					case 'connection':
						$this->render_connection_tab();
						break;
					case 'configuration':
						$this->render_configuration_tab();
						break;
					case 'products':
					case 'customers':
						do_action( 'erp7sync_settings_render_tab_' . $active_tab );
						break;
					case 'orders':
						$this->render_orders_tab();
						break;
					case 'import':
						$this->render_import_tab();
						break;
					case 'export':
						$this->render_export_tab();
						break;
					case 'cache':
						$this->render_cache_tab();
						break;
					case 'logs':
						$this->render_logs_tab();
						break;
					case 'issues':
						$this->render_issues_tab();
						break;
					default:
						$this->render_dashboard_tab();
				}
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render dashboard tab.
	 */
	private function render_dashboard_tab() {
		$this->dashboard->render();
	}

	/**
	 * Render pricing tab (subscription plans and status).
	 */
	private function render_pricing_tab() {
		$user_id = get_current_user_id();
		if ( ! class_exists( 'ERP7Sync_Subscription_Manager' ) || ! class_exists( 'ERP7Sync_Subscription_Frontend' ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Subscription management classes are not available. Please ensure the plugin is properly installed.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</p></div>';
			return;
		}
		$subscription_manager = new ERP7Sync_Subscription_Manager();
		$subscription_frontend = new ERP7Sync_Subscription_Frontend();
		$subscription = $subscription_manager->get_subscription_for_domain( site_url(), true, $user_id );
		$has_subscription = ! empty( $subscription );
		$has_active_subscription = $has_subscription ? $subscription_manager->is_subscription_active( $subscription ) : false;
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Stripe/subscription return query args; values sanitized below.
		$contract_id = isset( $_GET['contract_id'] ) ? sanitize_text_field( wp_unslash( $_GET['contract_id'] ) ) : '';
		$notice = isset( $_GET['notice'] ) ? sanitize_text_field( wp_unslash( $_GET['notice'] ) ) : '';
		$error = isset( $_GET['error'] ) ? sanitize_text_field( wp_unslash( $_GET['error'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! empty( $contract_id ) ) {
			update_user_meta( $user_id, 'erp7sync_contract_id', $contract_id );
			$subscription = $subscription_manager->get_subscription_by_contract_id( $contract_id );
			if ( $subscription ) {
				$has_subscription = true;
				$has_active_subscription = $subscription_manager->is_subscription_active( $subscription );
			}
		}
		// If Features tab shows an active subscription, clear validator cache so the settings gate
		// stops redirecting to Features on next load (fixes stale "no active" cache).
		if ( $has_active_subscription && class_exists( 'ERP7Sync_SaaS_Validator' ) ) {
			$saas_validator = ERP7Sync_SaaS_Validator::get_instance();
			$saas_validator->clear_domain_cache( site_url() );
			delete_transient( 'erp7sync_subscription_check_failed' );
		}
		$plans = $subscription_frontend->get_default_plans();
		?>
		<div class="wrap erp7sync-pricing-wrap">
			<div class="erp7sync-pricing-header">
				<h1><?php esc_html_e( 'Features', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h1>
				<p class="erp7sync-pricing-subtitle">
					<?php
					esc_html_e( 'All sync features are included in this plugin. OdooConnector is the external cloud service that connects to your Odoo instance (optional paid plans for higher usage).', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
					?>
				</p>
			</div>

			<?php if ( ! empty( $error ) ) : ?>
				<div class="erp7sync-pricing-alert erp7sync-pricing-alert--error">
					<strong><?php esc_html_e( 'Error', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
					<p><?php echo esc_html( $error ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( ! empty( $notice ) && empty( $error ) ) : ?>
				<?php if ( 'subscription_created' === $notice ) : ?>
					<div class="erp7sync-pricing-alert erp7sync-pricing-alert--info">
						<strong><?php esc_html_e( 'Subscription confirmation received', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
						<p><?php esc_html_e( 'We are finalizing your subscription. The status will update shortly.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
					</div>
				<?php elseif ( 'cancel_requested' === $notice ) : ?>
					<div class="erp7sync-pricing-alert erp7sync-pricing-alert--warning">
						<strong><?php esc_html_e( 'Cancellation requested', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
						<p><?php esc_html_e( 'Your subscription remains active until the prepaid term ends.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
					</div>
				<?php endif; ?>
			<?php endif; ?>

			<div class="erp7sync-pricing-layout">
				<?php
				$this->render_pricing_tier_cards(
					$plans,
					$has_subscription ? $subscription : null,
					$has_active_subscription
				);
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render plugin features and optional OdooConnector service billing cards.
	 *
	 * @param array      $plans Plans array.
	 * @param array|null $subscription Subscription data.
	 * @param bool       $has_active_subscription Whether OdooConnector paid service is active.
	 */
	private function render_pricing_tier_cards( $plans, $subscription, $has_active_subscription ) {
		$plugin_features = function_exists( 'erp7sync_get_free_feature_labels' ) ? erp7sync_get_free_feature_labels() : array();
		$order_remaining = function_exists( 'erp7sync_get_order_sync_remaining_this_month' ) ? erp7sync_get_order_sync_remaining_this_month() : null;
		$order_limit     = function_exists( 'erp7sync_get_lite_order_sync_monthly_limit' ) ? erp7sync_get_lite_order_sync_monthly_limit() : 10;
		$plan_slug       = is_array( $plans ) && ! empty( $plans ) ? (string) array_key_first( $plans ) : '';
		$plan            = ( '' !== $plan_slug && isset( $plans[ $plan_slug ] ) ) ? $plans[ $plan_slug ] : null;
		$status          = is_array( $subscription ) ? ( $subscription['status'] ?? '' ) : '';
		$can_cancel      = is_array( $subscription ) && in_array( $status, array( 'active', 'paused', 'pending' ), true );
		$is_canceled     = in_array( $status, array( 'canceled', 'cancelled' ), true );
		$plan_name       = is_array( $subscription ) && ! empty( $subscription['plan_name'] ) ? $subscription['plan_name'] : ( is_array( $plan ) ? ( $plan['name'] ?? '' ) : '' );
		$plan_price      = is_array( $subscription ) && isset( $subscription['price'] ) ? (float) $subscription['price'] : ( is_array( $plan ) ? (float) ( $plan['price'] ?? 0 ) : 0 );
		$billing_period  = is_array( $subscription ) && ! empty( $subscription['billing_period'] ) ? $subscription['billing_period'] : ( is_array( $plan ) ? ( $plan['billing_period'] ?? 'month' ) : 'month' );
		?>
		<div class="erp7sync-tier-cards">
			<article class="erp7sync-card erp7sync-card--free erp7sync-card--is-active">
				<div class="erp7sync-card__top">
					<span class="erp7sync-card__badge erp7sync-card__badge--active"><?php esc_html_e( 'Included', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
				</div>
				<header class="erp7sync-card__header">
					<h2><?php esc_html_e( 'Plugin features', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h2>
					<p><?php esc_html_e( 'Fully available in this WordPress.org plugin — no license or upgrade unlock required.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
				</header>
				<?php if ( ! empty( $plugin_features ) ) : ?>
				<ul class="erp7sync-card__features">
					<?php foreach ( $plugin_features as $feature ) : ?>
						<li><span class="erp7sync-card__check" aria-hidden="true">✓</span><span><?php echo esc_html( $feature ); ?></span></li>
					<?php endforeach; ?>
				</ul>
				<?php endif; ?>
				<?php if ( null !== $order_remaining ) : ?>
					<div class="erp7sync-subscription-stats erp7sync-subscription-stats--compact">
						<div class="erp7sync-stat-card">
							<span class="erp7sync-stat-card__label"><?php esc_html_e( 'Est. free order syncs left (OdooConnector service)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							<span class="erp7sync-stat-card__value"><?php echo esc_html( (string) (int) $order_remaining . ' / ' . (int) $order_limit ); ?></span>
						</div>
					</div>
				<?php endif; ?>
			</article>
		</div>

		<div class="erp7sync-card" style="margin-top: 24px; max-width: 720px;">
			<header class="erp7sync-card__header">
				<h2><?php esc_html_e( 'OdooConnector cloud service', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h2>
				<p><?php esc_html_e( 'Sync runs on OdooConnector servers. The free plan allows limited order syncs per month; paid plans increase service limits. This is billing for the external service, not a plugin feature lock.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
			</header>
			<?php if ( $plan_price > 0 || $plan_name ) : ?>
				<div class="erp7sync-plan-price" style="margin: 12px 0;">
					<?php if ( $plan_price > 0 ) : ?>
						<span class="erp7sync-plan-price__amount">$<?php echo esc_html( number_format( $plan_price, 2 ) ); ?></span>
						<span class="erp7sync-plan-price__period">/<?php echo esc_html( $billing_period ); ?></span>
					<?php endif; ?>
					<?php if ( $plan_name ) : ?>
						<span class="erp7sync-plan-price__period"><?php echo $plan_price > 0 ? ' — ' : ''; ?><?php echo esc_html( $plan_name ); ?></span>
					<?php endif; ?>
				</div>
			<?php endif; ?>
			<?php if ( $status ) : ?>
				<p><strong><?php esc_html_e( 'Status:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong> <?php echo esc_html( ucfirst( $status ) ); ?></p>
			<?php endif; ?>
			<footer class="erp7sync-card__footer" style="margin-top: 12px;">
				<?php if ( $has_active_subscription && $can_cancel ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="odoo-cancel-subscription-form"
						data-confirm="<?php echo esc_attr__( 'Cancel your OdooConnector service subscription? Access continues until the end of the billing period.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>">
						<?php wp_nonce_field( 'odoo_cancel_subscription', 'odoo_cancel_subscription_nonce' ); ?>
						<input type="hidden" name="action" value="cancel_subscription" />
						<button type="submit" class="button erp7sync-btn-cancel erp7sync-plan-cta"><?php esc_html_e( 'Cancel service subscription', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></button>
					</form>
				<?php elseif ( $has_active_subscription && $is_canceled ) : ?>
					<p class="erp7sync-card__hint"><?php esc_html_e( 'Service subscription canceled; access continues until the prepaid term ends.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
				<?php elseif ( is_array( $plan ) && '' !== $plan_slug ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="odoo-plan-form">
						<input type="hidden" name="action" value="subscribe" />
						<input type="hidden" name="plan_slug" value="<?php echo esc_attr( $plan_slug ); ?>" />
						<?php wp_nonce_field( 'odoo_subscribe_' . $plan_slug, 'odoo_subscribe_nonce' ); ?>
						<button type="submit" class="button button-primary erp7sync-plan-cta"><?php esc_html_e( 'Subscribe to OdooConnector service', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></button>
					</form>
				<?php endif; ?>
			</footer>
		</div>
		<?php
	}

	/**
	 * Render connection tab.
	 */
	private function render_connection_tab() {
		// Handle form submission.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified below
		if ( isset( $_POST['submit'] ) && isset( $_POST['erp7sync_connection_nonce'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified below
			$nonce = isset( $_POST['erp7sync_connection_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['erp7sync_connection_nonce'] ) ) : '';
			if ( wp_verify_nonce( $nonce, 'erp7sync_connection_settings' ) ) {

				$existing_settings = $this->get_unified_settings();

				// Check if dev mode is enabled.
				$dev_mode = isset( $_GET['devmode'] ) && 'true' === $_GET['devmode'];
				$default_api_url = ERP7SYNC_MIDDLEWARE_URL;

				// Get API URL from form submission.
				$api_url = esc_url_raw( wp_unslash( $_POST['erp7sync_api_url'] ?? '' ) );

				// Handle API URL based on mode:
				// - In dev mode: Save whatever URL is entered (can be custom or default).
				// - In normal mode: Preserve existing saved URL (hidden input contains saved URL or default).
				// This ensures custom URLs set in dev mode persist even when dev mode is off.
				if ( empty( $api_url ) ) {
					// If empty, use default (should only happen on first save).
					$api_url = $default_api_url;
				}

				// Note: The hidden input in normal mode contains the saved URL (or default),
				// so saving in normal mode preserves the existing URL, not overwrites it.

				$log_level = isset( $_POST['erp7sync_log_level'] ) ? sanitize_text_field( wp_unslash( $_POST['erp7sync_log_level'] ) ) : 'info';
				$log_level = in_array( $log_level, array( 'error', 'warning', 'info', 'debug' ), true ) ? $log_level : 'info';
				$settings = array(
					'version' => sanitize_text_field( wp_unslash( $_POST['erp7sync_version'] ?? '' ) ),
					'api_url' => $api_url,
					'odoo_url' => esc_url_raw( wp_unslash( $_POST['erp7sync_odoo_url'] ?? '' ) ),
					'database' => sanitize_text_field( wp_unslash( $_POST['erp7sync_database'] ?? '' ) ),
					'username' => sanitize_text_field( wp_unslash( $_POST['erp7sync_username'] ?? '' ) ),
					'password' => ! empty( $_POST['erp7sync_password'] ) ? sanitize_text_field( wp_unslash( $_POST['erp7sync_password'] ) ) : ( $existing_settings['password'] ?? '' ),
					'debug_mode' => isset( $_POST['erp7sync_debug_mode'] ) ? true : false,
					'log_level' => $log_level,
				);

				$this->save_unified_settings( $settings );

				// If any Odoo connection credential changed, clear the cached auth token so the next
				// authenticate() falls back to register() and pushes the new credentials/API key to the connector.
				$credential_keys = array( 'version', 'odoo_url', 'database', 'username', 'password' );
				foreach ( $credential_keys as $cred_key ) {
					$old_val = isset( $existing_settings[ $cred_key ] ) ? (string) $existing_settings[ $cred_key ] : '';
					$new_val = isset( $settings[ $cred_key ] ) ? (string) $settings[ $cred_key ] : '';
					if ( $old_val !== $new_val ) {
						delete_option( 'erp7sync_api_token' );
						delete_transient( 'erp7sync_force_register_throttle' );
						break;
					}
				}

				// Clear connection cache on settings update.
				if ( class_exists( 'ERP7Sync_Connection_Validator' ) ) {
					ERP7Sync_Connection_Validator::clear_connection_cache();
					delete_transient( 'erp7sync_connection_test_onload_last' );
				}

				// If connection is valid after save, redirect to Configuration tab.
				if ( class_exists( 'ERP7Sync_Connection_Validator' ) ) {
					$connection_status = ERP7Sync_Connection_Validator::get_connection_status();
					if ( ! empty( $connection_status['is_valid'] ) ) {
						wp_safe_redirect( admin_url( 'admin.php?page=wc-odoo-settings&tab=configuration&settings-updated=true' ) );
						exit;
					}
				}

				echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved successfully!', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</p></div>';
				if ( ! erp7sync_has_active_subscription() ) {
					echo '<div class="notice notice-info is-dismissible"><p>' . wp_kses_post( erp7sync_free_tier_info_message() ) . '</p></div>';
				}
			}
		}

		$unified_settings = $this->get_unified_settings();

		// Connection test should run on this page load (throttled) so status is accurate,
		// but must not run on every admin request.
		if ( class_exists( 'ERP7Sync_Connection_Validator' ) ) {
			$has_connection_settings = ! empty( $unified_settings['odoo_url'] ) && ! empty( $unified_settings['database'] ) && ! empty( $unified_settings['password'] );
			$major_version = absint( $unified_settings['version'] ?? 0 );
			if ( $major_version > 0 && $major_version < 19 ) {
				$has_connection_settings = $has_connection_settings && ! empty( $unified_settings['username'] );
			}

			// Throttle: run at most once per 5 minutes on the connection tab.
			$last_onload_test = get_transient( 'erp7sync_connection_test_onload_last' );
			if ( $has_connection_settings && false === $last_onload_test ) {
				ERP7Sync_Connection_Validator::run_connection_test_and_update_cache();
				set_transient( 'erp7sync_connection_test_onload_last', time(), 300 );
			}
		}

		// Check if dev mode is enabled via URL parameter.
		$dev_mode = isset( $_GET['devmode'] ) && 'true' === $_GET['devmode'];

		// Default API URL (used when no custom URL is saved).
		$default_api_url = function_exists( 'erp7sync_get_default_api_base_url' )
			? erp7sync_get_default_api_base_url()
			: ERP7SYNC_MIDDLEWARE_URL;

		// Get API URL from settings.
		$api_url_value = $unified_settings['api_url'] ?? get_option( 'erp7sync_api_url', '' );

		// If no custom URL is saved, use default (but don't save it to settings).
		// This way, if user sets a custom URL in dev mode, it persists even in normal mode.
		$display_api_url   = function_exists( 'erp7sync_get_connector_api_url' )
			? erp7sync_get_connector_api_url()
			: ( ! empty( $api_url_value ) ? $api_url_value : $default_api_url );
		$detected_version  = get_option( 'erp7sync_version', get_option( 'erp7sync_odoo_version', '' ) );

		?>
		<?php if ( ! erp7sync_has_active_subscription() ) : ?>
		<div class="notice notice-info" style="margin: 20px 0;">
			<p><?php echo wp_kses_post( erp7sync_free_tier_info_message() ); ?></p>
		</div>
		<?php endif; ?>
		<!-- Action Header -->
		<div class="wc-odoo-action-header" style="margin: 20px 0; padding: 20px; background: #fff; border: 1px solid #ccd0d4; border-radius: 4px; box-shadow: 0 1px 1px rgba(0,0,0,.04);">
			<div style="display: flex; justify-content: space-between; align-items: flex-start;">
				<div style="flex: 1;">
					<div style="display: flex; align-items: center; gap: 10px; margin-bottom: 8px;">
						<h3 style="margin: 0; color: #23282d; font-size: 16px;">🔧 <?php esc_html_e( 'API Connection', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h3>
						<?php if ( $dev_mode ) : ?>
						<span style="padding: 4px 8px; background: #ff9800; color: #fff; border-radius: 3px; font-size: 11px; font-weight: bold; text-transform: uppercase;">
							<?php esc_html_e( 'Dev Mode', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</span>
						<?php endif; ?>
					</div>
					<p style="margin: 0; color: #666; font-size: 13px; line-height: 1.4;">
						<?php esc_html_e( 'Odoo Unified Connector: all requests use the middleware (JSON-2) API. Your connector server adapts to the Odoo version you configure below.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</p>
					<p style="margin: 8px 0 0; color: #666; font-size: 12px; line-height: 1.4;">
						<strong><?php esc_html_e( 'Connector server URL:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
						<code><?php echo esc_html( $display_api_url ); ?></code>
						<?php if ( function_exists( 'erp7sync_is_local_dev_site' ) && erp7sync_is_local_dev_site() ) : ?>
							<br><small><?php esc_html_e( 'Local dev: using your connector at localhost:7041 when no custom URL is saved.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></small>
						<?php elseif ( ! $dev_mode ) : ?>
							<br><small><?php esc_html_e( 'Add ?devmode=true to this page URL to change the connector server.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></small>
						<?php endif; ?>
					</p>
					<?php if ( class_exists( 'ERP7Sync_Connection_Validator' ) ) : ?>
						<?php $connection_status = ERP7Sync_Connection_Validator::get_connection_status(); ?>
						<?php
						$badge_sync_icon  = ! empty( $connection_status['is_valid'] ) ? 'yes-alt' : 'warning';
						$badge_sync_style = ! empty( $connection_status['is_valid'] )
							? 'background: #d4edda; color: #155724; border: 1px solid #c3e6cb;'
							: ( ! empty( $connection_status['has_settings'] )
								? 'background: #f8d7da; color: #721c24; border: 1px solid #f5c6cb;'
								: 'background: #fff3cd; color: #856404; border: 1px solid #ffeaa7;' );
						?>
						<p style="display: none;" id="connection-status-data"><?php echo esc_html( wp_json_encode( $connection_status ) ); ?></p>
						<div style="margin-top: 10px; padding: 8px 12px; background: <?php echo $connection_status['is_valid'] ? '#d4edda' : ( $connection_status['has_settings'] ? '#f8d7da' : '#fff3cd' ); ?>; border: 1px solid <?php echo $connection_status['is_valid'] ? '#c3e6cb' : ( $connection_status['has_settings'] ? '#f5c6cb' : '#ffeaa7' ); ?>; border-radius: 4px;">
						<strong><?php esc_html_e( 'Connection Status:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong> 
						<?php echo esc_html( $connection_status['status_text'] ); ?>
						<?php if ( $connection_status['last_test'] ) : ?>
						<br><small><?php esc_html_e( 'Last tested:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?> <?php echo esc_html( $connection_status['last_test'] ); ?></small>
						<?php endif; ?>
					</div>
					<span id="erp7sync-connection-badge-data" style="display:none;"
						data-badge-style="<?php echo esc_attr( $badge_sync_style ); ?>"
						data-badge-icon="<?php echo esc_attr( $badge_sync_icon ); ?>"
						data-badge-text="<?php echo esc_attr( (string) ( $connection_status['status_text'] ?? '' ) ); ?>"
					></span>
					<?php endif; ?>
				</div>
				<div style="display: flex; gap: 8px; align-items: center; flex-shrink: 0;">
					<button type="button" id="test-connection-btn" class="button button-secondary">
						<span class="dashicons dashicons-admin-network"></span>
						<?php esc_html_e( 'Test Connection', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</button>
					<?php if ( current_user_can( 'manage_options' ) ) : ?>
						<?php
						$clear_db_url = wp_nonce_url(
							add_query_arg(
								array(
									'page' => 'wc-odoo-settings',
									'clear_db' => '1',
								),
								admin_url( 'admin.php' )
							),
							'clear_odoo_db'
						);
						?>
						<a href="<?php echo esc_url( $clear_db_url ); ?>" 
						   class="button" 
						   style="background: #dc3232; border-color: #dc3232; color: #fff; display: inline-flex; align-items: center; gap: 6px;"
						   onclick="return confirm('<?php esc_attr_e( 'Are you sure you want to remove the connection and clear ALL plugin data? This will delete all settings, cache, and logs. This action cannot be undone!', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>');">
							<span class="dashicons dashicons-dismiss" style="font-size: 16px; line-height: 1; vertical-align: middle;"></span>
							<?php esc_html_e( 'Delete Connection', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</a>
					<?php endif; ?>
				</div>
			</div>
			<div id="connection-test-result" style="margin-top: 15px; display: none;"></div>
		</div>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=wc-odoo-settings&tab=connection' . ( $dev_mode ? '&devmode=true' : '' ) ) ); ?>">
			<?php wp_nonce_field( 'erp7sync_connection_settings', 'erp7sync_connection_nonce' ); ?>
			
			<table class="form-table">
				<tr>
					<th scope="row">
						<label for="erp7sync_version"><?php esc_html_e( 'Odoo Version', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
					</th>
					<td>
						<select id="erp7sync_version" name="erp7sync_version" class="regular-text">
							<option value=""><?php esc_html_e( 'Select Version...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
							<option value="16" <?php selected( $unified_settings['version'] ?? get_option( 'erp7sync_version' ), '16' ); ?>>Odoo 16.0</option>
							<option value="17" <?php selected( $unified_settings['version'] ?? get_option( 'erp7sync_version' ), '17' ); ?>>Odoo 17.0</option>
							<option value="18" <?php selected( $unified_settings['version'] ?? get_option( 'erp7sync_version' ), '18' ); ?>>Odoo 18.0</option>
							<option value="19" <?php selected( $unified_settings['version'] ?? get_option( 'erp7sync_version' ), '19' ); ?>>Odoo 19.0</option>
						</select>
						<p class="description">
							<?php esc_html_e( 'Select your Odoo version for the connector server (metadata). The plugin always uses the unified middleware API regardless of version.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>

				<tr>
					<th scope="row">
						<label for="erp7sync_detected_version"><?php esc_html_e( 'Detected Odoo Version', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
					</th>
					<td>
						<input type="text" id="erp7sync_detected_version" class="regular-text" value="<?php echo esc_attr( ! empty( $detected_version ) ? $detected_version : __( 'Not detected yet', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>" readonly="readonly" disabled="disabled" />
						<p class="description">
							<?php esc_html_e( 'Saved automatically after a successful connection test.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>
				
				<tr id="wc-odoo-api-url-row" style="<?php echo $dev_mode ? '' : 'display: none;'; ?>">
					<th scope="row">
						<label for="erp7sync_api_url"><?php esc_html_e( 'Connector Server URL', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
					</th>
					<td>
						<input type="url" id="erp7sync_api_url" name="erp7sync_api_url" 
							   value="<?php echo esc_attr( $display_api_url ); ?>" 
							   class="regular-text" placeholder="<?php echo esc_url( ERP7SYNC_MIDDLEWARE_URL ); ?>" />
						<p class="description">
							<?php
							/* translators: %s: default connector server URL */
							echo esc_html( sprintf( __( 'URL of your odoo-connector-server instance (e.g., %s)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), ERP7SYNC_MIDDLEWARE_URL ) );
							?>
						</p>
					</td>
				</tr>
				
				<?php if ( ! $dev_mode ) : ?>
				<!-- Hidden input to preserve saved API URL (or default) when not in dev mode -->
				<!-- This ensures custom URLs set in dev mode are preserved -->
				<input type="hidden" id="erp7sync_api_url_hidden" name="erp7sync_api_url" value="<?php echo esc_attr( $display_api_url ); ?>" />
				<?php endif; ?>
				
				<tr>
					<th scope="row">
						<label for="erp7sync_odoo_url"><?php esc_html_e( 'Odoo URL', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
					</th>
					<td>
						<input type="url" id="erp7sync_odoo_url" name="erp7sync_odoo_url" 
							   value="<?php echo esc_attr( $unified_settings['odoo_url'] ?? get_option( 'erp7sync_odoo_url' ) ); ?>" 
							   class="regular-text" placeholder="https://your-company.odoo.com" />
						<p class="description">
							<?php esc_html_e( 'Your Odoo instance URL (e.g., https://your-company.odoo.com)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>
				
				<tr>
					<th scope="row">
						<label for="erp7sync_database"><?php esc_html_e( 'Database Name', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
					</th>
					<td>
						<input type="text" id="erp7sync_database" name="erp7sync_database" 
							   value="<?php echo esc_attr( $unified_settings['database'] ?? get_option( 'erp7sync_database' ) ); ?>" 
							   class="regular-text" />
						<p class="description">
							<?php esc_html_e( 'Your Odoo database name', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>
				
				<tr>
					<th scope="row">
						<label for="erp7sync_username"><?php esc_html_e( 'Username', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
					</th>
					<td>
						<input type="text" id="erp7sync_username" name="erp7sync_username" 
							   value="<?php echo esc_attr( $unified_settings['username'] ?? get_option( 'erp7sync_username' ) ); ?>" 
							   class="regular-text" />
						<p class="description">
							<?php esc_html_e( 'Your Odoo username (usually an email address). Required for legacy connector flows.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>
				
				<tr>
					<th scope="row">
						<label for="erp7sync_password"><?php esc_html_e( 'Password / API Key', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
					</th>
					<td>
						<input type="password" id="erp7sync_password" name="erp7sync_password" 
							   value="<?php echo esc_attr( $unified_settings['password'] ?? get_option( 'erp7sync_password' ) ); ?>" 
							   class="regular-text" autocomplete="new-password" />
						<p class="description">
							<?php esc_html_e( 'Odoo 16–18: account password. Odoo 19+: required API key from Odoo → Preferences → Account Security → New API Key (login password will fail on Configuration).', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>
				
				<tr>
					<th scope="row"><?php esc_html_e( 'Debug Mode', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="erp7sync_debug_mode" value="1" <?php checked( $unified_settings['debug_mode'] ?? get_option( 'erp7sync_debug_mode', false ) ); ?> />
							<?php esc_html_e( 'Enable debug logging', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</label>
						<p class="description">
							<?php esc_html_e( 'Enable this to log detailed API requests and responses for troubleshooting. Check the Logs tab for debug information.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="erp7sync_log_level"><?php esc_html_e( 'Log Level', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
					</th>
					<td>
						<select id="erp7sync_log_level" name="erp7sync_log_level">
							<option value="error" <?php selected( $unified_settings['log_level'] ?? get_option( 'erp7sync_log_level', 'info' ), 'error' ); ?>><?php esc_html_e( 'Error Only', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
							<option value="warning" <?php selected( $unified_settings['log_level'] ?? get_option( 'erp7sync_log_level', 'info' ), 'warning' ); ?>><?php esc_html_e( 'Warning & Error', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
							<option value="info" <?php selected( $unified_settings['log_level'] ?? get_option( 'erp7sync_log_level', 'info' ), 'info' ); ?>><?php esc_html_e( 'Info, Warning & Error', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
							<option value="debug" <?php selected( $unified_settings['log_level'] ?? get_option( 'erp7sync_log_level', 'info' ), 'debug' ); ?>><?php esc_html_e( 'Debug, Info, Warning & Error', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
						</select>
						<p class="description">
							<?php esc_html_e( 'Choose how much detail to record. Error messages are always logged regardless.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>
			</table>
			
			<?php submit_button( __( 'Save Settings', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Sanitize URL value.
	 *
	 * @param string $value URL value to sanitize.
	 * @return string Sanitized URL.
	 */
	public function sanitize_url( $value ) {
		return esc_url_raw( $value );
	}

		/**
		 * Sanitize text value.
		 *
		 * @param string $value Text value to sanitize.
		 * @return string Sanitized text.
		 */
	public function sanitize_text( $value ) {
		return sanitize_text_field( $value );
	}

		/**
		 * Sanitize boolean value.
		 *
		 * @param mixed $value Boolean value to sanitize.
		 * @return string '1' or '0'.
		 */
	public function sanitize_bool( $value ) {
		if ( '1' === $value || 1 === $value || true === $value || 'on' === $value ) {
			return '1';
		}
		return '0';
	}

		/**
		 * Sanitize integer value.
		 *
		 * @param mixed $value Integer value to sanitize.
		 * @return int Sanitized integer.
		 */
	public function sanitize_int( $value ) {
		return absint( $value );
	}

	/**
	 * Sanitize cron interval slug against allowed schedules.
	 *
	 * @param mixed $value Interval slug.
	 * @return string
	 */
	public function sanitize_cron_interval( $value ) {
		$key = sanitize_key( (string) $value );
		$allowed = array( 'every_minute', 'every_5_minutes', 'every_15_minutes', 'every_30_minutes', 'hourly', 'twicedaily', 'daily', 'weekly' );
		if ( in_array( $key, $allowed, true ) ) {
			return $key;
		}
		return 'hourly';
	}

	/**
	 * Sanitize Odoo version slug.
	 *
	 * @param mixed $value Version value.
	 * @return string
	 */
	public function sanitize_version_slug( $value ) {
		$key = sanitize_key( (string) $value );
		return '' !== $key ? $key : '19';
	}

	/**
	 * Sanitize tag to customer email mappings.
	 *
	 * @param array $mappings Raw mappings array.
	 * @return array Sanitized mappings.
	 */
	private function sanitize_tag_customer_mappings( $mappings ) {
		$sanitized = array();
		if ( ! is_array( $mappings ) ) {
			return $sanitized;
		}
		foreach ( $mappings as $mapping ) {
			if ( ! is_array( $mapping ) ) {
				continue;
			}
			$tag = sanitize_text_field( wp_unslash( $mapping['tag'] ?? '' ) );
			$email = sanitize_email( wp_unslash( $mapping['email'] ?? '' ) );
			if ( ! empty( $tag ) && ! empty( $email ) ) {
				$sanitized[] = array(
					'tag' => $tag,
					'email' => $email,
				);
			}
		}
		return $sanitized;
	}

		/**
		 * Sanitize array value.
		 *
		 * @param mixed $value Array value to sanitize.
		 * @return array Sanitized array.
		 */
	public function sanitize_array( $value ) {
		if ( ! is_array( $value ) ) {
			return array();
		}
		return array_map( 'sanitize_text_field', $value );
	}

		/**
		 * Save all settings to unified option key.
		 *
		 * @param array $settings Settings array to save.
		 * @return void
		 */
	private function save_unified_settings( $settings ) {
		// Get existing settings.
		$existing_settings = get_option( 'erp7sync_integration_settings', array() );

		// Merge with new settings.
		$merged_settings = array_merge( $existing_settings, $settings );

		// Save ONLY to unified option key - no individual options.
		update_option( 'erp7sync_integration_settings', $merged_settings );
		// Invalidate request-level cache so next get_unified_settings() reads fresh data.
		self::$unified_settings_cache = null;
		// Clear cron reschedule throttle so next admin load will reschedule crons.
		delete_transient( 'erp7sync_cron_reschedule_last' );
	}

		/**
		 * Get all settings from unified option key
		 *
		 * @return array
		 */
	private function get_unified_settings() {
		// Return request-level cache when set to avoid repeated DB/rebuild on same request.
		if ( null !== self::$unified_settings_cache ) {
			return self::$unified_settings_cache;
		}
		// Return saved settings when present.
		$settings = get_option( 'erp7sync_integration_settings', false );
		if ( ! empty( $settings ) && is_array( $settings ) ) {
			self::$unified_settings_cache = $settings;
			return $settings;
		}

		// Rebuild settings from individual keys without persisting if nothing exists.
		$sentinel = '__erp7sync_missing__';
		$option_map = array(
			// Connection settings.
			'version' => array(
				'key' => 'erp7sync_version',
				'default' => '',
			),
			'api_url' => array(
				'key' => 'erp7sync_api_url',
				'default' => '',
			),
			'odoo_url' => array(
				'key' => 'erp7sync_odoo_url',
				'default' => '',
			),
			'database' => array(
				'key' => 'erp7sync_database',
				'default' => '',
			),
			'username' => array(
				'key' => 'erp7sync_username',
				'default' => '',
			),
			'password' => array(
				'key' => 'erp7sync_password',
				'default' => '',
			),
			'debug_mode' => array(
				'key' => 'erp7sync_debug_mode',
				'default' => false,
			),
			'log_level' => array(
				'key' => 'erp7sync_log_level',
				'default' => 'info',
			),

			// Configuration settings.
			'company' => array(
				'key' => 'erp7sync_company',
				'default' => '',
			),
			'invoice_journal' => array(
				'key' => 'erp7sync_invoice_journal',
				'default' => '',
			),
			'fiscal_position' => array(
				'key' => 'erp7sync_fiscal_position',
				'default' => '',
			),
			'sku_mapping' => array(
				'key' => 'erp7sync_sku_mapping',
				'default' => '',
			),
			'default_tax' => array(
				'key' => 'erp7sync_default_tax',
				'default' => '',
			),
			'shipping_tax' => array(
				'key' => 'erp7sync_shipping_tax',
				'default' => '',
			),
			'use_fiscal_positions' => array(
				'key' => 'erp7sync_use_fiscal_positions',
				'default' => false,
			),

			// Product settings.
			'product_sync_enabled' => array(
				'key' => 'erp7sync_product_sync_enabled',
				'default' => 'yes',
			),
			'product_import_enabled' => array(
				'key' => 'erp7sync_product_import_enabled',
				'default' => 'no',
			),
			'product_import_frequency' => array(
				'key' => 'erp7sync_product_import_frequency',
				'default' => 'hourly',
			),
			'product_import_batch_size' => array(
				'key' => 'erp7sync_product_import_batch_size',
				'default' => 100,
			),
			'product_import_update' => array(
				'key' => 'erp7sync_product_import_update',
				'default' => 'no',
			),
			'inventory_sync_enabled' => array(
				'key' => 'erp7sync_inventory_sync_enabled',
				'default' => 'yes',
			),
			'product_import_update_stocks' => array(
				'key' => 'erp7sync_product_import_update_stocks',
				'default' => 'no',
			),
			'product_import_update_price' => array(
				'key' => 'erp7sync_product_import_update_price',
				'default' => 'no',
			),
			'product_import_categories' => array(
				'key' => 'erp7sync_product_import_categories',
				'default' => 'no',
			),
			'product_import_attributes_as' => array(
				'key' => 'erp7sync_product_import_attributes_as',
				'default' => 'local',
			),
			'stock_update_frequency' => array(
				'key' => 'erp7sync_stock_update_frequency',
				'default' => 'hourly',
			),
			'price_update_frequency' => array(
				'key' => 'erp7sync_price_update_frequency',
				'default' => 'hourly',
			),
			'product_import_include_description' => array(
				'key' => 'erp7sync_product_import_include_description',
				'default' => 'yes',
			),
			'product_import_include_images' => array(
				'key' => 'erp7sync_product_import_include_images',
				'default' => 'yes',
			),
			'product_import_include_other_data' => array(
				'key' => 'erp7sync_product_import_include_other_data',
				'default' => 'yes',
			),
			'stock_sync_update_price' => array(
				'key' => 'erp7sync_stock_sync_update_price',
				'default' => 'no',
			),
			'product_import_exclude_categories' => array(
				'key' => 'erp7sync_product_import_exclude_categories',
				'default' => array(),
			),
			'product_import_exclude_description' => array(
				'key' => 'erp7sync_product_import_exclude_description',
				'default' => 'no',
			),
			'product_import_exclude_pos' => array(
				'key' => 'erp7sync_product_import_exclude_pos',
				'default' => 'no',
			),

			// Customer settings.
			'customer_export_enabled' => array(
				'key' => 'erp7sync_customer_export_enabled',
				'default' => 'no',
			),
			'customer_export_roles' => array(
				'key' => 'erp7sync_customer_export_roles',
				'default' => array(),
			),
			'customer_update_to_odoo_on_wc_update' => array(
				'key' => 'erp7sync_customer_update_to_odoo_on_wc_update',
				'default' => 'yes',
			),

			// Order settings.
			'order_export_on_checkout' => array(
				'key' => 'erp7sync_order_export_on_checkout',
				'default' => 'no',
			),
			'order_sync_enabled' => array(
				'key' => 'erp7sync_order_sync_enabled',
				'default' => 'no',
			),
			'order_use_wc_order_number' => array(
				'key' => 'erp7sync_order_use_wc_order_number',
				'default' => 'no',
			),
			'order_wc_number_prefix' => array(
				'key' => 'erp7sync_order_wc_number_prefix',
				'default' => '',
			),
			'order_wc_number_suffix' => array(
				'key' => 'erp7sync_order_wc_number_suffix',
				'default' => '',
			),
			'order_export_invoice' => array(
				'key' => 'erp7sync_order_export_invoice',
				'default' => 'no',
			),
			'order_invoice_create_for' => array(
				'key' => 'erp7sync_order_invoice_create_for',
				'default' => array(),
			),
			'order_mark_invoice_paid' => array(
				'key' => 'erp7sync_order_mark_invoice_paid',
				'default' => 'no',
			),
			'order_invoice_paid_for_statuses' => array(
				'key' => 'erp7sync_order_invoice_paid_for_statuses',
				'default' => array(),
			),
			'order_auto_register_payment' => array(
				'key' => 'erp7sync_order_auto_register_payment',
				'default' => 'no',
			),
			'payment_gateway_journal_mapping' => array(
				'key' => 'erp7sync_payment_gateway_journal_mapping',
				'default' => array(),
			),
			'order_invoice_in_payment_for_statuses' => array(
				'key' => 'erp7sync_order_invoice_in_payment_for_statuses',
				'default' => array(),
			),
			'order_refund_sync_enabled' => array(
				'key' => 'erp7sync_order_refund_sync_enabled',
				'default' => 'no',
			),
			'order_refund_auto_post' => array(
				'key' => 'erp7sync_order_refund_auto_post',
				'default' => 'yes',
			),
			'order_refund_auto_reconcile' => array(
				'key' => 'erp7sync_order_refund_auto_reconcile',
				'default' => 'no',
			),
			'order_status_sync_enabled' => array(
				'key' => 'erp7sync_order_status_sync_enabled',
				'default' => 'no',
			),
			'order_status_sync_fulfillment' => array(
				'key' => 'erp7sync_order_status_sync_fulfillment',
				'default' => 'no',
			),
			'order_status_sync_cancel' => array(
				'key' => 'erp7sync_order_status_sync_cancel',
				'default' => 'no',
			),
			'order_status_sync_payment' => array(
				'key' => 'erp7sync_order_status_sync_payment',
				'default' => 'no',
			),
			'order_auto_validate' => array(
				'key' => 'erp7sync_order_auto_validate',
				'default' => 'no',
			),
			'order_auto_register_payment' => array(
				'key' => 'erp7sync_order_auto_register_payment',
				'default' => 'no',
			),
			'order_auto_confirm_shipment' => array(
				'key' => 'erp7sync_order_auto_confirm_shipment',
				'default' => 'no',
			),
			'order_force_invoice_date_to_order_date' => array(
				'key' => 'erp7sync_order_force_invoice_date_to_order_date',
				'default' => 'no',
			),
			// Additional Settings.
			'order_creation_state' => array(
				'key' => 'erp7sync_order_creation_state',
				'default' => 'quotation',
			),
			'order_sync_by_status' => array(
				'key' => 'erp7sync_order_sync_by_status',
				'default' => 'all',
			),
			'order_sync_tax_included' => array(
				'key' => 'erp7sync_order_sync_tax_included',
				'default' => 'no',
			),
			'order_sync_payment_method_as_line' => array(
				'key' => 'erp7sync_order_sync_payment_method_as_line',
				'default' => 'no',
			),
			'order_default_discount_product' => array(
				'key' => 'erp7sync_order_default_discount_product',
				'default' => '',
			),
			'order_map_discount_to_product_line' => array(
				'key' => 'erp7sync_order_map_discount_to_product_line',
				'default' => 'no',
			),
			'order_default_shipping_product' => array(
				'key' => 'erp7sync_order_default_shipping_product',
				'default' => '',
			),
			'order_map_to_single_customer' => array(
				'key' => 'erp7sync_order_map_to_single_customer',
				'default' => 'no',
			),
			'order_single_customer_type' => array(
				'key' => 'erp7sync_order_single_customer_type',
				'default' => 'guest_only',
			),
			'order_single_customer_email' => array(
				'key' => 'erp7sync_order_single_customer_email',
				'default' => '',
			),
			'order_map_customer_by_tag' => array(
				'key' => 'erp7sync_order_map_customer_by_tag',
				'default' => 'no',
			),
			'order_tag_customer_mappings' => array(
				'key' => 'erp7sync_order_tag_customer_mappings',
				'default' => array(),
			),
			'order_default_warehouse' => array(
				'key' => 'erp7sync_order_default_warehouse',
				'default' => '',
			),
			'order_sales_team' => array(
				'key' => 'erp7sync_order_sales_team',
				'default' => '',
			),
			'order_status_mapping' => array(
				'key' => 'erp7sync_order_status_mapping',
				'default' => array(
					'draft' => 'pending',
					'sent' => 'pending',
					'sale' => 'processing',
					'done' => 'completed',
					'cancel' => 'cancelled',
				),
			),
		);

		$rebuilt_settings = array();
		$has_existing_data = false;

		foreach ( $option_map as $setting_key => $option_config ) {
			$value = get_option( $option_config['key'], $sentinel );

			if ( $value === $sentinel ) {
				$value = $option_config['default'];
			} else {
				$has_existing_data = true;
			}

			$rebuilt_settings[ $setting_key ] = $value;
		}

		// Only persist rebuilt settings if legacy options were found.
		if ( $has_existing_data ) {
			update_option( 'erp7sync_integration_settings', $rebuilt_settings );
		}

		self::$unified_settings_cache = $rebuilt_settings;
		return $rebuilt_settings;
	}

		/**
		 * AJAX handler for testing connection.
		 */
	public function ajax_test_connection() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		// Apply unsaved form values from the Test Connection button so the live test matches the form.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified via check_ajax_referer above; each settings field sanitized in $merged.
		if ( isset( $_POST['settings'] ) && is_array( $_POST['settings'] ) ) {
			$posted   = wp_unslash( $_POST['settings'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each field individually sanitized in $merged below; nonce verified via check_ajax_referer above.
			$existing = $this->get_unified_settings();
			$merged   = array_merge(
				$existing,
				array(
					'api_url'  => esc_url_raw( $posted['api_url'] ?? ( $existing['api_url'] ?? '' ) ),
					'odoo_url' => esc_url_raw( $posted['odoo_url'] ?? ( $existing['odoo_url'] ?? '' ) ),
					'database' => sanitize_text_field( $posted['database'] ?? ( $existing['database'] ?? '' ) ),
					'username' => sanitize_text_field( $posted['username'] ?? ( $existing['username'] ?? '' ) ),
				)
			);
			if ( ! empty( $posted['password'] ) ) {
				$merged['password'] = sanitize_text_field( $posted['password'] );
			}
			update_option( 'erp7sync_integration_settings', $merged );
			self::$unified_settings_cache = null;
			delete_option( 'erp7sync_api_token' );
			delete_transient( 'erp7sync_force_register_throttle' );
		}

		$api = new ERP7Sync_API();
		$result = $api->test_connection();

		// Save last test time and update connection cache (only place that runs test on demand).
		update_option( 'erp7sync_last_connection_test', current_time( 'timestamp' ) );
		if ( class_exists( 'ERP7Sync_Connection_Validator' ) ) {
			$valid = ! is_wp_error( $result ) && isset( $result['success'] ) && $result['success'];
			ERP7Sync_Connection_Validator::update_connection_cache( $valid );
		}

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => wp_strip_all_tags( $result->get_error_message() ) ) );
		}

		if ( isset( $result['success'] ) && $result['success'] ) {
			wp_send_json_success( array( 'message' => $result['message'] ) );
		} else {
			$message = isset( $result['message'] ) ? $result['message'] : __( 'Connection failed', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
			wp_send_json_error( array( 'message' => wp_strip_all_tags( $message ) ) );
		}
	}

	/**
	 * AJAX handler for running comprehensive API tests.
	 * Test runner files were removed; this returns a no-op response for backward compatibility.
	 */
	public function ajax_run_api_tests() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		wp_send_json_success( array(
			'success'      => true,
			'total_passed' => 0,
			'total_failed' => 0,
			'timestamp'    => current_time( 'mysql' ),
			'suites'       => array(),
			'message'      => __( 'API test runner has been removed.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		) );
	}

		/**
		 * AJAX handler for syncing orders.
		 */
	public function ajax_sync_orders() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		erp7sync_ajax_deny_unless_feature( 'orders' );

		$plugin = ERP7Sync_Integration::get_instance();

		if ( ! isset( $plugin->order_sync ) || ! $plugin->order_sync ) {
			wp_send_json_error( array( 'message' => __( 'Order sync handler not available.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			return;
		}

		try {
			// Sync recent orders (last 30 days).
			$result = $plugin->order_sync->sync_recent_orders( 30 );

			if ( $result ) {
				wp_send_json_success( array( 'message' => __( 'Orders synced successfully!', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			} else {
				wp_send_json_error( array( 'message' => __( 'Order sync failed. Please check the logs.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			}
		} catch ( Exception $e ) {
			wp_send_json_error( array( 'message' => __( 'Order sync failed: ', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . $e->getMessage() ) );
		}
	}

		/**
		 * AJAX handler for refreshing cache.
		 */
	public function ajax_refresh_cache() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		if ( ! class_exists( 'ERP7Sync_Cache_Manager' ) ) {
			wp_send_json_error( array( 'message' => __( 'Cache manager not available.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			return;
		}

		$type = isset( $_POST['type'] ) ? sanitize_text_field( wp_unslash( $_POST['type'] ) ) : 'all';
		if ( '' === $type ) {
			$type = 'all';
		}

		if ( 'all' !== $type ) {
			$result = ERP7Sync_Cache_Manager::refresh_cache( $type );
			if ( false !== $result ) {
				wp_send_json_success(
					array(
						/* translators: %s: Cache type */
						'message' => sprintf( __( 'Cache refreshed successfully for %s.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $type ),
						'data_count' => is_array( $result ) ? count( $result ) : 0,
					)
				);
			} else {
				/* translators: %s: Cache type */
				wp_send_json_error( array( 'message' => sprintf( __( 'Failed to refresh cache for %s.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $type ) ) );
			}
		} else {
			$results = ERP7Sync_Cache_Manager::refresh_all_caches();
			$success_count = 0;
			$total_count = count( $results );

			foreach ( $results as $result ) {
				if ( false !== $result ) {
					++$success_count;
				}
			}

			/* translators: 1: Success count, 2: Total count */
			wp_send_json_success(
				array(
					/* translators: 1: Success count, 2: Total count */
					'message' => sprintf( __( 'Cache refresh completed: %1$d/%2$d successful', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $success_count, $total_count ),
					'success_count' => $success_count,
					'total_count' => $total_count,
				)
			);
		}
	}

		/**
		 * AJAX handler for clearing cache.
		 */
	public function ajax_clear_cache() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		if ( ! class_exists( 'ERP7Sync_Cache_Manager' ) ) {
			wp_send_json_error( array( 'message' => __( 'Cache manager not available.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			return;
		}

		$type = isset( $_POST['type'] ) ? sanitize_text_field( wp_unslash( $_POST['type'] ) ) : 'all';
		if ( '' === $type ) {
			$type = 'all';
		}

		$result = ERP7Sync_Cache_Manager::clear_cache( 'all' === $type ? null : $type );

		if ( $result ) {
			if ( 'all' !== $type ) {
				/* translators: %s: Cache type */
				$message = sprintf( __( 'Cache cleared successfully for %s.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $type );
			} else {
				$message = __( 'All caches cleared successfully.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
			}
			wp_send_json_success( array( 'message' => $message ) );
		} else {
			wp_send_json_error( array( 'message' => __( 'Failed to clear cache.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
	}

		/**
		 * AJAX handler for getting cache status.
		 */
	public function ajax_get_cache_status() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		if ( ! class_exists( 'ERP7Sync_Cache_Manager' ) ) {
			wp_send_json_error( array( 'message' => __( 'Cache manager not available.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			return;
		}

		$status = ERP7Sync_Cache_Manager::get_cache_status();
		$size_info = ERP7Sync_Cache_Manager::get_cache_size_info();

		wp_send_json_success(
			array(
				'status' => $status,
				'size_info' => $size_info,
			)
		);
	}

		/**
		 * AJAX handler for getting companies.
		 */
	public function ajax_get_companies() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
		$this->get_data_with_cache( 'companies', 'get_companies', __( 'Failed to fetch companies.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
	}

		/**
		 * AJAX handler for getting warehouses.
		 */
	public function ajax_get_warehouses() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
		$company_id = isset( $_POST['company_id'] ) ? absint( wp_unslash( $_POST['company_id'] ) ) : 0;
		$args = array();
		if ( $company_id ) {
			$args = array( $company_id );
		}
		$this->get_data_with_cache( 'warehouses', 'get_warehouses', __( 'Failed to fetch warehouses.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $args );
	}

		/**
		 * AJAX handler for getting price lists.
		 */
	public function ajax_get_price_lists() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
		$company_id = isset( $_POST['company_id'] ) ? absint( wp_unslash( $_POST['company_id'] ) ) : 0;
		$args = array();
		if ( $company_id ) {
			$args = array( $company_id );
		}
		$this->get_data_with_cache( 'price_lists', 'get_price_lists', __( 'Failed to fetch price lists.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $args );
	}

		/**
		 * AJAX handler for getting accounts.
		 */
	public function ajax_get_accounts() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
		$company_id = isset( $_POST['company_id'] ) ? absint( wp_unslash( $_POST['company_id'] ) ) : 0;
		$account_type = isset( $_POST['account_type'] ) ? sanitize_text_field( wp_unslash( $_POST['account_type'] ) ) : '';
		$types = array();
		if ( ! empty( $account_type ) ) {
			$types = array( $account_type );
		}
		$company_arg = null;
		if ( $company_id ) {
			$company_arg = $company_id;
		}
		$args = array( $company_arg, $types );
		$this->get_data_with_cache( 'accounts', 'get_accounts', __( 'Failed to fetch accounts.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $args );
	}

		/**
		 * AJAX handler for getting taxes.
		 */
	public function ajax_get_taxes() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
		$company_id = isset( $_POST['company_id'] ) ? absint( wp_unslash( $_POST['company_id'] ) ) : 0;
		$tax_usage = isset( $_POST['tax_usage'] ) ? sanitize_text_field( wp_unslash( $_POST['tax_usage'] ) ) : 'sale';
		$company_arg = null;
		if ( $company_id ) {
			$company_arg = $company_id;
		}
		$args = array( $company_arg, $tax_usage );
		$this->get_data_with_cache( 'tax_templates', 'get_tax_templates', __( 'Failed to fetch taxes.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $args );
	}

		/**
		 * AJAX handler for getting journals.
		 */
	public function ajax_get_journals() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
		$company_id = isset( $_POST['company_id'] ) ? absint( wp_unslash( $_POST['company_id'] ) ) : 0;
		$journal_type = isset( $_POST['journal_type'] ) ? sanitize_text_field( wp_unslash( $_POST['journal_type'] ) ) : 'sale';
		$company_arg = null;
		if ( $company_id ) {
			$company_arg = $company_id;
		}
		$args = array( $company_arg, $journal_type );
		$this->get_data_with_cache( 'journals', 'get_journals', __( 'Failed to fetch journals.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $args );
	}

		/**
		 * AJAX handler for getting fiscal positions.
		 */
	public function ajax_get_fiscal_positions() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
		$company_id = isset( $_POST['company_id'] ) ? absint( wp_unslash( $_POST['company_id'] ) ) : 0;
		$company_arg = null;
		if ( $company_id ) {
			$company_arg = $company_id;
		}
		$args = array( $company_arg );
		$this->get_data_with_cache( 'fiscal_positions', 'get_fiscal_positions', __( 'Failed to fetch fiscal positions.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $args );
	}

		/**
		 * AJAX handler for getting payment terms.
		 */
	public function ajax_get_payment_terms() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
		$this->get_data_with_cache( 'payment_terms', 'get_payment_terms', __( 'Failed to fetch payment terms.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
	}

		/**
		 * AJAX handler for getting categories.
		 */
	public function ajax_get_categories() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
		$this->get_data_with_cache( 'item_groups', 'get_item_groups', __( 'Failed to fetch categories.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
	}

		/**
		 * AJAX handler to download logs.
		 */
	public function ajax_download_logs() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		$logger = new ERP7Sync_Logger();
		$logs = $logger->get_all_logs();

		if ( empty( $logs ) ) {
			wp_send_json_error( array( 'message' => __( 'No logs available to download.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		// Generate CSV content.
		$csv_content = "Time,Type,Context,Message\n";
		foreach ( $logs as $log ) {
			$csv_content .= sprintf(
				'"%s","%s","%s","%s"' . "\n",
				$log->log_time,
				$log->log_type,
				$log->log_context,
				str_replace( '"', '""', $log->log_message )
			);
		}

		$filename = 'odoo-connector-logs-' . gmdate( 'Y-m-d-His' ) . '.csv';

		wp_send_json_success(
			array(
				'content' => base64_encode( $csv_content ),
				'filename' => $filename,
			)
		);
	}

		/**
		 * AJAX handler to clear logs
		 */
	public function ajax_clear_logs() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		$logger = new ERP7Sync_Logger();
		$result = $logger->clear_logs();

		if ( $result ) {
			wp_send_json_success( array( 'message' => __( 'Logs cleared successfully.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		} else {
			wp_send_json_error( array( 'message' => __( 'Failed to clear logs.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
	}

		/**
		 * Helper to get data with cache fallback.
		 *
		 * @param string $type Cache type.
		 * @param string $api_method API method name.
		 * @param string $error_message Error message to display.
		 * @param array  $args Method arguments.
		 */
	private function get_data_with_cache( $type, $api_method, $error_message, $args = array() ) {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );

		$use_cache = empty( $args );

		// For types that support filtering (journals, taxes, etc.), try cache first
		// even when args are provided - we'll filter from cached full dataset.
		$filterable_types = array( 'journals', 'tax_templates', 'fiscal_positions', 'warehouses', 'price_lists', 'accounts' );
		$can_filter_from_cache = in_array( $type, $filterable_types, true ) && ! empty( $args );

		// Use peek_cache to check existence without triggering refresh
		if ( ( $use_cache || $can_filter_from_cache ) && class_exists( 'ERP7Sync_Cache_Manager' ) ) {
			$cached_data = ERP7Sync_Cache_Manager::peek_cache( $type );

			if ( false !== $cached_data && is_array( $cached_data ) && ! empty( $cached_data ) ) {
				// Filter from cached data
				if ( $can_filter_from_cache ) {
					$filtered_data = $this->filter_cached_data( $type, $cached_data, $args );
					// Return filtered results (even if empty) - don't fall through to API call
					wp_send_json_success( array( 'data' => $filtered_data ) );
					return;
				} else {
					wp_send_json_success( array( 'data' => $cached_data ) );
					return;
				}
			}

			// If cache exists but is empty, try to refresh cache first
			if ( false !== $cached_data && empty( $cached_data ) ) {
				$refreshed_data = ERP7Sync_Cache_Manager::refresh_cache( $type );
				if ( false !== $refreshed_data && ! empty( $refreshed_data ) ) {
					if ( $can_filter_from_cache ) {
						$filtered_data = $this->filter_cached_data( $type, $refreshed_data, $args );
						if ( ! empty( $filtered_data ) ) {
							wp_send_json_success( array( 'data' => $filtered_data ) );
							return;
						}
					} else {
						wp_send_json_success( array( 'data' => $refreshed_data ) );
						return;
					}
				}
			}
		}

		// Fallback to API only if cache doesn't exist
		try {
			$api = new ERP7Sync_API();
			if ( ! method_exists( $api, $api_method ) ) {
				wp_send_json_error( array( 'message' => __( 'API method not available.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
				return;
			}

			if ( ! empty( $args ) ) {
				$result = call_user_func_array( array( $api, $api_method ), $args );
			} else {
				$result = $api->$api_method();
			}

			if ( is_wp_error( $result ) ) {
				wp_send_json_error( array( 'message' => $result->get_error_message() ) );
				return;
			}

			if ( $result && isset( $result['data'] ) && is_array( $result['data'] ) ) {
				// Always cache the full dataset when fetched without args.
				// For filtered results, also try to refresh full cache in background.
				if ( $use_cache && class_exists( 'ERP7Sync_Cache_Manager' ) ) {
					ERP7Sync_Cache_Manager::set_data( $type, $result['data'] );
					
					// Detect multi-company when companies are fetched (similar to OPMC)
					if ( 'companies' === $type && class_exists( 'ERP7Sync_Company_Helper' ) && ! empty( $result['data'] ) ) {
						$company_count = count( $result['data'] );
						if ( $company_count > 1 ) {
							update_option( '_erp7sync_is_multi_company', 1 );
						} else {
							update_option( '_erp7sync_is_multi_company', 0 );
						}
					}
				} elseif ( $can_filter_from_cache && class_exists( 'ERP7Sync_Cache_Manager' ) ) {
					// IMPORTANT: Don't cache filtered results - they would overwrite the full cache
					// The full cache should only be populated when fetching without company filter
					// Filtered results should always come from filtering the full cache, not from API
					// If we're here, it means cache was empty or filter returned empty, so we fetched from API
					// But we should NOT cache this filtered result as it would overwrite the full dataset
					// Instead, fetch the full dataset without filter and cache that
					$current_cache = ERP7Sync_Cache_Manager::peek_cache( $type );
					if ( false === $current_cache || empty( $current_cache ) ) {
						// Cache is empty - fetch full dataset without company filter and cache that
						$full_result = $api->$api_method();
						if ( ! is_wp_error( $full_result ) && isset( $full_result['data'] ) && is_array( $full_result['data'] ) ) {
							ERP7Sync_Cache_Manager::set_data( $type, $full_result['data'] );
						}
					}
				}

				wp_send_json_success( array( 'data' => $result['data'] ) );
			} else {
				wp_send_json_error( array( 'message' => $error_message ) );
			}
		} catch ( Exception $e ) {
			wp_send_json_error( array( 'message' => $error_message . ': ' . $e->getMessage() ) );
		}
	}

		/**
		 * Filter cached data based on provided arguments.
		 *
		 * @param string $type Cache type.
		 * @param array  $cached_data Cached data to filter.
		 * @param array  $args Filter arguments.
		 * @return array Filtered data.
		 */
	private function filter_cached_data( $type, $cached_data, $args ) {
		if ( empty( $cached_data ) || ! is_array( $cached_data ) ) {
			return array();
		}

		$filtered = array();
		$company_id = isset( $args[0] ) && ! empty( $args[0] ) ? absint( $args[0] ) : 0;
		$second_arg = isset( $args[1] ) ? $args[1] : '';

		foreach ( $cached_data as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['id'] ) ) {
				continue;
			}

			// Improved company filtering - handle different data structures
			if ( $company_id > 0 ) {
				$item_company_id = 0;
				if ( isset( $item['company'] ) && false !== $item['company'] && null !== $item['company'] ) {
					// Handle many2one field format: [id, name] or {id: X, name: Y} or just id
					$item_company_id = $this->extract_many2one_id( $item['company'] );
				} elseif ( isset( $item['company_id'] ) && false !== $item['company_id'] && null !== $item['company_id'] ) {
					// Handle direct company_id field
					$item_company_id = absint( $item['company_id'] );
				}

				// Only filter if we successfully extracted a company ID
				// If company field is False/null, it might be a shared resource (no company restriction)
				// In multi-company mode, we should only show items that match OR have no company set
				if ( $item_company_id > 0 && $company_id !== $item_company_id ) {
					continue;
				}
			}

			// Filter by type for journals.
			if ( 'journals' === $type && ! empty( $second_arg ) ) {
				$item_type = isset( $item['type'] ) ? $item['type'] : '';
				if ( $second_arg !== $item_type ) {
					continue;
				}
			}

			// Filter by usage for taxes.
			if ( 'tax_templates' === $type && ! empty( $second_arg ) ) {
				$item_usage = isset( $item['type_tax_use'] ) ? $item['type_tax_use'] : '';
				if ( $second_arg !== $item_usage ) {
					continue;
				}
			}

			// Filter by account type for accounts.
			if ( 'accounts' === $type && ! empty( $second_arg ) && is_array( $second_arg ) ) {
				$item_type = isset( $item['internal_type'] ) ? $item['internal_type'] : '';
				if ( ! in_array( $item_type, $second_arg, true ) ) {
					continue;
				}
			}

			$filtered[] = $item;
		}

		return $filtered;
	}

	/**
	 * Ensure cache is populated on initial page load.
	 *
	 * @return void
	 */
	private function ensure_cache_populated() {
		if ( ! class_exists( 'ERP7Sync_Cache_Manager' ) ) {
			return;
		}

		// Check and populate common caches if they don't exist
		$common_types = array( 'companies', 'warehouses', 'price_lists', 'journals', 'tax_templates', 'fiscal_positions' );

		foreach ( $common_types as $type ) {
			$cache_exists = ERP7Sync_Cache_Manager::peek_cache( $type );
			if ( false === $cache_exists ) {
				// Populate cache synchronously on first load (non-blocking for user, but ensures cache exists)
				ERP7Sync_Cache_Manager::refresh_cache( $type );
			}
		}
	}

		/**
		 * Render configuration tab.
		 */
	private function render_configuration_tab() {
		// Pre-populate cache if it doesn't exist (non-blocking)
		$this->ensure_cache_populated();

		// Handle form submission.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified below
		if ( isset( $_POST['submit'] ) && isset( $_POST['erp7sync_config_nonce'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified below
			$nonce = isset( $_POST['erp7sync_config_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['erp7sync_config_nonce'] ) ) : '';
			if ( wp_verify_nonce( $nonce, 'erp7sync_config_settings' ) ) {

				$settings = array(
					'company' => absint( wp_unslash( $_POST['erp7sync_company'] ?? 0 ) ),
					'warehouse' => sanitize_text_field( wp_unslash( $_POST['erp7sync_warehouse'] ?? '' ) ),
					'price_list' => sanitize_text_field( wp_unslash( $_POST['erp7sync_price_list'] ?? '' ) ),
					'invoice_journal' => sanitize_text_field( wp_unslash( $_POST['erp7sync_invoice_journal'] ?? '' ) ),
					'default_tax' => sanitize_text_field( wp_unslash( $_POST['erp7sync_default_tax'] ?? '' ) ),
					'shipping_tax' => sanitize_text_field( wp_unslash( $_POST['erp7sync_shipping_tax'] ?? '' ) ),
					'use_fiscal_positions' => isset( $_POST['erp7sync_use_fiscal_positions'] ) ? true : false,
					'fiscal_position' => sanitize_text_field( wp_unslash( $_POST['erp7sync_fiscal_position'] ?? '' ) ),
					'sku_mapping' => sanitize_text_field( wp_unslash( $_POST['erp7sync_sku_mapping'] ?? 'default_code' ) ),
				);

				$this->save_unified_settings( $settings );

				echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved successfully!', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</p></div>';
			}
		}

		$unified_settings = $this->get_unified_settings();

		$selected_company      = absint( $unified_settings['company'] ?? 0 );
		$selected_warehouse    = $unified_settings['warehouse'] ?? '';
		$selected_price_list   = $unified_settings['price_list'] ?? '';
		$selected_journal      = $unified_settings['invoice_journal'] ?? '';
		$selected_tax          = $unified_settings['default_tax'] ?? '';
		$selected_shipping_tax = $unified_settings['shipping_tax'] ?? '';
		$use_fiscal_positions  = (bool) ( $unified_settings['use_fiscal_positions'] ?? false );
		$selected_fiscal       = $unified_settings['fiscal_position'] ?? '';
		$sku_mapping           = $unified_settings['sku_mapping'] ?? 'default_code';

		$company_options       = $this->get_cached_company_options();
		$warehouse_options     = $selected_company ? $this->get_cached_warehouse_options( $selected_company ) : array();
		$price_list_options    = $selected_company ? $this->get_cached_price_list_options( $selected_company ) : array();
		$journal_options       = $selected_company ? $this->get_cached_journal_options( $selected_company ) : array();
		$tax_options           = $selected_company ? $this->get_cached_tax_options( $selected_company, 'sale' ) : array();
		$shipping_tax_options  = $selected_company ? $this->get_cached_tax_options( $selected_company, 'sale' ) : array();
		$fiscal_position_options = $selected_company ? $this->get_cached_fiscal_position_options( $selected_company ) : array();
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=wc-odoo-settings&tab=configuration' ) ); ?>">
			<?php wp_nonce_field( 'erp7sync_config_settings', 'erp7sync_config_nonce' ); ?>
			
			<h2><?php esc_html_e( 'General Configuration', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Configure your Odoo company settings and default values for synchronization.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
			
			<table class="form-table">
				<tr>
					<th scope="row">
						<label for="erp7sync_company"><?php esc_html_e( 'Company', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
					</th>
					<td>
						<div style="display:flex;gap:8px;align-items:center;">
							<select id="erp7sync_company" name="erp7sync_company" class="regular-text"
								data-source="companies"
								data-preloaded="<?php echo ! empty( $company_options ) ? 'true' : 'false'; ?>"
								data-current-value="<?php echo esc_attr( $selected_company ); ?>">
								<option value=""><?php esc_html_e( 'Select a company...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
							<?php foreach ( $company_options as $company_id => $label ) : ?>
									<option value="<?php echo esc_attr( $company_id ); ?>" <?php selected( $selected_company, $company_id ); ?>>
										<?php echo esc_html( $label ); ?>
									</option>
								<?php endforeach; ?>
							<?php if ( $selected_company && ! isset( $company_options[ $selected_company ] ) ) : ?>
									<option value="<?php echo esc_attr( $selected_company ); ?>" selected>
										<?php
										/* translators: %d: Company ID */
										echo esc_html( sprintf( __( 'Current selection (ID %d)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $selected_company ) );
										?>
									</option>
								<?php endif; ?>
							</select>
							<button type="button" id="refresh-company-btn" class="button button-secondary">
								<span class="dashicons dashicons-update"></span>
							</button>
						</div>
						<p class="description">
								<?php esc_html_e( 'Select the default Odoo company used for syncing data.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>

				<tr>
					<th scope="row">
						<label for="erp7sync_warehouse"><?php esc_html_e( 'Warehouse', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
					</th>
					<td>
						<div style="display:flex;gap:8px;align-items:center;">
							<select id="erp7sync_warehouse" name="erp7sync_warehouse" class="regular-text"
								data-source="warehouses"
								data-preloaded="<?php echo ! empty( $warehouse_options ) ? 'true' : 'false'; ?>"
								data-company-filter="true"
								data-requires-company-text="<?php esc_attr_e( 'Select a company to load warehouses.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>"
								data-current-value="<?php echo esc_attr( $selected_warehouse ); ?>">
								<option value=""><?php esc_html_e( 'Select a warehouse...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
									<?php foreach ( $warehouse_options as $warehouse_id => $label ) : ?>
									<option value="<?php echo esc_attr( $warehouse_id ); ?>" <?php selected( $selected_warehouse, $warehouse_id ); ?>>
										<?php echo esc_html( $label ); ?>
									</option>
								<?php endforeach; ?>
									<?php if ( $selected_warehouse && ! isset( $warehouse_options[ $selected_warehouse ] ) ) : ?>
									<option value="<?php echo esc_attr( $selected_warehouse ); ?>" selected>
										<?php
										/* translators: %s: Warehouse ID */
										echo esc_html( sprintf( __( 'Current selection (ID %s)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $selected_warehouse ) );
										?>
									</option>
								<?php endif; ?>
							</select>
							<button type="button" id="refresh-warehouse-btn" class="button button-secondary">
								<span class="dashicons dashicons-update"></span>
							</button>
						</div>
						<p class="description">
								<?php esc_html_e( 'Select the default Odoo warehouse for inventory management.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>

				<tr>
					<th scope="row">
						<label for="erp7sync_price_list"><?php esc_html_e( 'Price List', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
					</th>
					<td>
						<div style="display:flex;gap:8px;align-items:center;">
							<select id="erp7sync_price_list" name="erp7sync_price_list" class="regular-text"
								data-source="price_lists"
								data-preloaded="<?php echo ! empty( $price_list_options ) ? 'true' : 'false'; ?>"
								data-company-filter="true"
								data-requires-company-text="<?php esc_attr_e( 'Select a company to load price lists.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>"
								data-current-value="<?php echo esc_attr( $selected_price_list ); ?>">
								<option value=""><?php esc_html_e( 'Select a price list...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
									<?php foreach ( $price_list_options as $price_list_id => $label ) : ?>
									<option value="<?php echo esc_attr( $price_list_id ); ?>" <?php selected( $selected_price_list, $price_list_id ); ?>>
										<?php echo esc_html( $label ); ?>
									</option>
								<?php endforeach; ?>
									<?php if ( $selected_price_list && ! isset( $price_list_options[ $selected_price_list ] ) ) : ?>
									<option value="<?php echo esc_attr( $selected_price_list ); ?>" selected>
										<?php
										/* translators: %s: Price list ID */
										echo esc_html( sprintf( __( 'Current selection (ID %s)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $selected_price_list ) );
										?>
									</option>
								<?php endif; ?>
							</select>
							<button type="button" id="refresh-price-list-btn" class="button button-secondary">
								<span class="dashicons dashicons-update"></span>
							</button>
						</div>
						<p class="description">
								<?php esc_html_e( 'Select the default Odoo price list for pricing synchronization.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>

				<tr>
					<th scope="row">
						<label for="erp7sync_invoice_journal"><?php esc_html_e( 'Select Sale Invoice Journal', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
					</th>
					<td>
						<div style="display:flex;gap:8px;align-items:center;">
							<select id="erp7sync_invoice_journal" name="erp7sync_invoice_journal" class="regular-text"
								data-source="journals"
								data-journal-type="sale"
								data-preloaded="<?php echo ! empty( $journal_options ) ? 'true' : 'false'; ?>"
								data-company-filter="true"
								data-requires-company-text="<?php esc_attr_e( 'Select a company to load journals.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>"
								data-current-value="<?php echo esc_attr( $selected_journal ); ?>">
								<option value=""><?php esc_html_e( 'Select Invoice Journal', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
									<?php foreach ( $journal_options as $journal_id => $label ) : ?>
									<option value="<?php echo esc_attr( $journal_id ); ?>" <?php selected( $selected_journal, $journal_id ); ?>>
										<?php echo esc_html( $label ); ?>
									</option>
								<?php endforeach; ?>
									<?php if ( $selected_journal && ! isset( $journal_options[ $selected_journal ] ) ) : ?>
									<option value="<?php echo esc_attr( $selected_journal ); ?>" selected>
										<?php
										/* translators: %s: Journal ID */
										echo esc_html( sprintf( __( 'Current selection (ID %s)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $selected_journal ) );
										?>
									</option>
								<?php endif; ?>
							</select>
							<button type="button" id="refresh-invoice-journals-btn" class="button button-secondary">
								<span class="dashicons dashicons-update"></span>
							</button>
						</div>
						<p class="description">
								<?php esc_html_e( 'Choose the sale journal for invoices created in Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>

				<tr>
					<th scope="row">
						<label for="erp7sync_default_tax"><?php esc_html_e( 'Select Tax Type', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
					</th>
					<td>
						<div style="display:flex;gap:8px;align-items:center;">
							<select id="erp7sync_default_tax" name="erp7sync_default_tax" class="regular-text"
								data-source="tax_templates"
								data-tax-usage="sale"
								data-preloaded="<?php echo ! empty( $tax_options ) ? 'true' : 'false'; ?>"
								data-company-filter="true"
								data-requires-company-text="<?php esc_attr_e( 'Select a company to load taxes.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>"
								data-current-value="<?php echo esc_attr( $selected_tax ); ?>">
								<option value=""><?php esc_html_e( 'Select Tax Type', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
									<?php foreach ( $tax_options as $tax_id => $label ) : ?>
									<option value="<?php echo esc_attr( $tax_id ); ?>" <?php selected( $selected_tax, $tax_id ); ?>>
										<?php echo esc_html( $label ); ?>
									</option>
								<?php endforeach; ?>
									<?php if ( $selected_tax && ! isset( $tax_options[ $selected_tax ] ) ) : ?>
									<option value="<?php echo esc_attr( $selected_tax ); ?>" selected>
										<?php
										/* translators: %s: Tax ID */
										echo esc_html( sprintf( __( 'Current selection (ID %s)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $selected_tax ) );
										?>
									</option>
								<?php endif; ?>
							</select>
							<button type="button" id="refresh-taxes-btn" class="button button-secondary">
								<span class="dashicons dashicons-update"></span>
							</button>
						</div>
						<p class="description">
								<?php esc_html_e( 'Default tax rate applied to order line items.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>

				<tr>
					<th scope="row">
						<label for="erp7sync_shipping_tax"><?php esc_html_e( 'Select Shipping Tax Type', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
					</th>
					<td>
						<div style="display:flex;gap:8px;align-items:center;">
							<select id="erp7sync_shipping_tax" name="erp7sync_shipping_tax" class="regular-text"
								data-source="tax_templates"
								data-tax-usage="sale"
								data-preloaded="<?php echo ! empty( $shipping_tax_options ) ? 'true' : 'false'; ?>"
								data-company-filter="true"
								data-requires-company-text="<?php esc_attr_e( 'Select a company to load taxes.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>"
								data-current-value="<?php echo esc_attr( $selected_shipping_tax ); ?>">
								<option value=""><?php esc_html_e( 'Select Shipping Tax Type', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
									<?php foreach ( $shipping_tax_options as $tax_id => $label ) : ?>
									<option value="<?php echo esc_attr( $tax_id ); ?>" <?php selected( $selected_shipping_tax, $tax_id ); ?>>
										<?php echo esc_html( $label ); ?>
									</option>
								<?php endforeach; ?>
									<?php if ( $selected_shipping_tax && ! isset( $shipping_tax_options[ $selected_shipping_tax ] ) ) : ?>
									<option value="<?php echo esc_attr( $selected_shipping_tax ); ?>" selected>
										<?php
										/* translators: %s: Shipping tax ID */
										echo esc_html( sprintf( __( 'Current selection (ID %s)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $selected_shipping_tax ) );
										?>
									</option>
								<?php endif; ?>
							</select>
							<button type="button" id="refresh-shipping-taxes-btn" class="button button-secondary">
								<span class="dashicons dashicons-update"></span>
							</button>
						</div>
						<p class="description">
								<?php esc_html_e( 'Tax rate applied to shipping lines.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>

				<tr>
					<th scope="row">
						<label for="erp7sync_sku_mapping"><?php esc_html_e( 'Odoo SKU Mapping', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
					</th>
					<td>
						<select id="erp7sync_sku_mapping" name="erp7sync_sku_mapping" class="regular-text">
							<option value="default_code" <?php selected( $sku_mapping, 'default_code' ); ?>><?php esc_html_e( 'Internal Reference (default_code)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
							<option value="barcode" <?php selected( $sku_mapping, 'barcode' ); ?>><?php esc_html_e( 'Barcode', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
							<option value="id" <?php selected( $sku_mapping, 'id' ); ?>><?php esc_html_e( 'Product ID', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
						</select>
						<p class="description">
								<?php esc_html_e( 'Map WooCommerce product SKUs to the selected Odoo field.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>

				<tr>
					<th scope="row">
						<label for="erp7sync_use_fiscal_positions"><?php esc_html_e( 'Use Fiscal Positions', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
					</th>
					<td>
						<label style="display:flex;align-items:center;gap:8px;">
							<input type="checkbox" id="erp7sync_use_fiscal_positions" name="erp7sync_use_fiscal_positions" value="1" <?php checked( $use_fiscal_positions ); ?> />
								<?php esc_html_e( 'Enable fiscal position mapping for invoices.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</label>
					</td>
				</tr>

				<tr>
					<th scope="row">
						<label for="erp7sync_fiscal_position"><?php esc_html_e( 'Select Fiscal Position', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
					</th>
					<td>
						<div style="display:flex;gap:8px;align-items:center;">
							<select id="erp7sync_fiscal_position" name="erp7sync_fiscal_position" class="regular-text"
								data-source="fiscal_positions"
								data-preloaded="<?php echo ! empty( $fiscal_position_options ) ? 'true' : 'false'; ?>"
								data-company-filter="true"
								data-requires-company-text="<?php esc_attr_e( 'Select a company to load fiscal positions.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>"
								data-current-value="<?php echo esc_attr( $selected_fiscal ); ?>"
									<?php disabled( ! $use_fiscal_positions ); ?>>
								<option value=""><?php esc_html_e( 'Select Fiscal Position', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
									<?php foreach ( $fiscal_position_options as $fp_id => $label ) : ?>
									<option value="<?php echo esc_attr( $fp_id ); ?>" <?php selected( $selected_fiscal, $fp_id ); ?>>
										<?php echo esc_html( $label ); ?>
									</option>
								<?php endforeach; ?>
									<?php if ( $selected_fiscal && ! isset( $fiscal_position_options[ $selected_fiscal ] ) ) : ?>
									<option value="<?php echo esc_attr( $selected_fiscal ); ?>" selected>
										<?php
										/* translators: %s: Fiscal position ID */
										echo esc_html( sprintf( __( 'Current selection (ID %s)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $selected_fiscal ) );
										?>
									</option>
								<?php endif; ?>
							</select>
							<button type="button" id="refresh-fiscal-positions-btn" class="button button-secondary">
								<span class="dashicons dashicons-update"></span>
							</button>
						</div>
						<p class="description">
								<?php esc_html_e( 'Default fiscal position to apply when enabled above.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>
			</table>
			
				<?php submit_button(); ?>
		</form>
			<?php
	}

		/**
		 * Get cached company options.
		 *
		 * @return array Company options array.
		 */
	private function get_cached_company_options() {
		$results = array();
		$companies = $this->get_cached_data_items( 'companies' );
		
		foreach ( $companies as $item ) {
			$id = isset( $item['id'] ) ? absint( $item['id'] ) : 0;
			if ( ! $id ) {
				continue;
			}
			/* translators: %d: Company ID */
			$label = isset( $item['name'] ) ? $item['name'] : sprintf( __( 'Company #%d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $id );
			$results[ $id ] = $label;
		}
		
		// Detect multi-company (similar to OPMC)
		if ( class_exists( 'ERP7Sync_Company_Helper' ) && ! empty( $companies ) ) {
			$company_count = count( $companies );
			if ( $company_count > 1 ) {
				update_option( '_erp7sync_is_multi_company', 1 );
			} else {
				update_option( '_erp7sync_is_multi_company', 0 );
			}
		}
		
		return $results;
	}

		/**
		 * Get cached journal options.
		 *
		 * @param int $company_id Company ID.
		 * @return array Journal options array.
		 */
	private function get_cached_journal_options( $company_id ) {
		$results = array();
		if ( ! $company_id ) {
			return $results;
		}
		foreach ( $this->get_cached_data_items( 'journals' ) as $item ) {
			$id = isset( $item['id'] ) ? absint( $item['id'] ) : 0;
			if ( ! $id ) {
				continue;
			}
			$type = isset( $item['type'] ) ? $item['type'] : '';
			if ( ! empty( $type ) && 'sale' !== $type ) {
				continue;
			}
			$company_val = isset( $item['company'] ) ? $item['company'] : null;
			if ( $company_id !== $this->extract_many2one_id( $company_val ) ) {
				continue;
			}
			/* translators: %d: Journal ID */
			$label = isset( $item['name'] ) ? $item['name'] : sprintf( __( 'Journal #%d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $id );
			$results[ $id ] = $label;
		}
		return $results;
	}

		/**
		 * Get cached tax options.
		 *
		 * @param int    $company_id Company ID.
		 * @param string $usage Tax usage type.
		 * @return array Tax options array.
		 */
	private function get_cached_tax_options( $company_id, $usage = 'sale' ) {
		$results = array();
		if ( ! $company_id ) {
			return $results;
		}
		foreach ( $this->get_cached_data_items( 'tax_templates' ) as $item ) {
			$id = isset( $item['id'] ) ? absint( $item['id'] ) : 0;
			if ( ! $id ) {
				continue;
			}
			$company_val = isset( $item['company'] ) ? $item['company'] : null;
			if ( $company_id !== $this->extract_many2one_id( $company_val ) ) {
				continue;
			}
			$tax_usage = isset( $item['type_tax_use'] ) ? $item['type_tax_use'] : '';
			if ( ! empty( $usage ) && $tax_usage && $usage !== $tax_usage ) {
				continue;
			}
			/* translators: %d: Tax ID */
			$label = isset( $item['name'] ) ? $item['name'] : sprintf( __( 'Tax #%d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $id );
			$results[ $id ] = $label;
		}
		return $results;
	}

		/**
		 * Get cached fiscal position options.
		 *
		 * @param int $company_id Company ID.
		 * @return array Fiscal position options array.
		 */
	private function get_cached_fiscal_position_options( $company_id ) {
		$results = array();
		if ( ! $company_id ) {
			return $results;
		}
		foreach ( $this->get_cached_data_items( 'fiscal_positions' ) as $item ) {
			$id = isset( $item['id'] ) ? absint( $item['id'] ) : 0;
			if ( ! $id ) {
				continue;
			}
			$company_val = isset( $item['company'] ) ? $item['company'] : null;
			if ( $company_id !== $this->extract_many2one_id( $company_val ) ) {
				continue;
			}
			/* translators: %d: Fiscal position ID */
			$label = isset( $item['name'] ) ? $item['name'] : sprintf( __( 'Fiscal Position #%d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $id );
			$results[ $id ] = $label;
		}
		return $results;
	}

		/**
		 * Get cached warehouse options.
		 *
		 * @param int $company_id Company ID.
		 * @return array Warehouse options array.
		 */
	private function get_cached_warehouse_options( $company_id ) {
		$results = array();
		if ( ! $company_id ) {
			return $results;
		}
		foreach ( $this->get_cached_data_items( 'warehouses' ) as $item ) {
			$id = isset( $item['id'] ) ? absint( $item['id'] ) : 0;
			if ( ! $id ) {
				continue;
			}
			$company_val = isset( $item['company'] ) ? $item['company'] : null;
			if ( $company_id !== $this->extract_many2one_id( $company_val ) ) {
				continue;
			}
			/* translators: %d: Warehouse ID */
			$label = isset( $item['name'] ) ? $item['name'] : sprintf( __( 'Warehouse #%d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $id );
			$results[ $id ] = $label;
		}
		return $results;
	}

		/**
		 * Get cached price list options.
		 *
		 * @param int $company_id Company ID.
		 * @return array Price list options array.
		 */
	private function get_cached_price_list_options( $company_id ) {
		$results = array();
		if ( ! $company_id ) {
			return $results;
		}
		foreach ( $this->get_cached_data_items( 'price_lists' ) as $item ) {
			$id = isset( $item['id'] ) ? absint( $item['id'] ) : 0;
			if ( ! $id ) {
				continue;
			}
			$company_val = isset( $item['company'] ) ? $item['company'] : null;
			if ( $company_id !== $this->extract_many2one_id( $company_val ) ) {
				continue;
			}
			/* translators: %d: Price list ID */
			$label = isset( $item['name'] ) ? $item['name'] : sprintf( __( 'Price List #%d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $id );
			$results[ $id ] = $label;
		}
		return $results;
	}

		/**
		 * Get cached data items.
		 *
		 * @param string $type Cache type.
		 * @return array Cached data items.
		 */
	private function get_cached_data_items( $type ) {
		if ( ! class_exists( 'ERP7Sync_Cache_Manager' ) ) {
			return array();
		}
		if ( method_exists( 'ERP7Sync_Cache_Manager', 'peek_cache' ) ) {
			$data = ERP7Sync_Cache_Manager::peek_cache( $type );
		} else {
			$data = ERP7Sync_Cache_Manager::get_data( $type );
		}
		return is_array( $data ) ? $data : array();
	}

		/**
		 * Extract many2one ID from value.
		 *
		 * @param mixed $value Many2one value.
		 * @return int Extracted ID.
		 */
	private function extract_many2one_id( $value ) {
		// Handle False/null values from Odoo
		if ( false === $value || null === $value || empty( $value ) ) {
			return 0;
		}
		
		// Handle array format: {id: X, name: Y} from format_many2one_value
		if ( is_array( $value ) && isset( $value['id'] ) ) {
			return absint( $value['id'] );
		}
		
		// Handle array format: [id, name] from Odoo API
		if ( is_array( $value ) && isset( $value[0] ) && is_numeric( $value[0] ) ) {
			return absint( $value[0] );
		}
		
		// Handle direct numeric value
		if ( is_numeric( $value ) ) {
			return absint( $value );
		}
		
		return 0;
	}

		/**
		 * Render import tab.
		 */
	private function render_import_tab() {
		?>
		<form method="post" action="options.php">
		<?php
		settings_fields( 'erp7sync_import_settings' );
		do_settings_sections( 'erp7sync_import_settings' );
		?>
			
			<div class="wc-odoo-tab-header">
				<div class="wc-odoo-tab-title">
					<h2><?php esc_html_e( 'Product Import Settings', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Configure automatic product import from Odoo to WooCommerce.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
				</div>
				<div class="wc-odoo-tab-actions">
					<button type="button" id="manual-import-products" class="button button-primary">
						<span class="dashicons dashicons-download" style="margin-right: 5px;"></span>
					<?php esc_html_e( 'Manual Import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</button>
					<div id="import-progress-container" style="display: none; margin-left: 10px;">
						<div class="wc-odoo-progress-bar">
							<div class="wc-odoo-progress-fill" id="import-progress-fill" style="width: 0%;"></div>
							<span class="wc-odoo-progress-text" id="import-progress-text">
							<?php esc_html_e( 'Importing...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</span>
						</div>
						<div id="import-progress-message" class="wc-odoo-progress-message"></div>
					</div>
				</div>
			</div>
			
			<table class="form-table">
				<tr>
					<th scope="row"><?php esc_html_e( 'Auto Import Products', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="erp7sync_auto_import_products" value="1" 
							   <?php checked( get_option( 'erp7sync_auto_import_products', false ) ); ?> />
						<?php esc_html_e( 'Automatically import products from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</label>
						<p class="description">
						<?php esc_html_e( 'Enable automatic product synchronization from Odoo to WooCommerce.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>
				
				<tr>
					<th scope="row">
						<label for="erp7sync_import_interval"><?php esc_html_e( 'Import Interval', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
					</th>
					<td>
						<select id="erp7sync_import_interval" name="erp7sync_import_interval">
							<option value="hourly" <?php selected( get_option( 'erp7sync_import_interval', 'hourly' ), 'hourly' ); ?>>
							<?php esc_html_e( 'Hourly', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</option>
							<option value="twicedaily" <?php selected( get_option( 'erp7sync_import_interval' ), 'twicedaily' ); ?>>
							<?php esc_html_e( 'Twice Daily', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</option>
							<option value="daily" <?php selected( get_option( 'erp7sync_import_interval' ), 'daily' ); ?>>
							<?php esc_html_e( 'Daily', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</option>
						</select>
						<p class="description">
						<?php esc_html_e( 'How often to check for new products in Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>
				
				<tr>
					<th scope="row">
						<label for="erp7sync_import_batch_size"><?php esc_html_e( 'Batch Size', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
					</th>
					<td>
						<input type="number" id="erp7sync_import_batch_size" name="erp7sync_import_batch_size" 
							   value="<?php echo esc_attr( get_option( 'erp7sync_import_batch_size', 50 ) ); ?>" 
							   min="10" max="200" class="small-text" />
						<p class="description">
						<?php esc_html_e( 'Number of products to process in each batch (10-200).', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>
				
				<tr>
					<th scope="row"><?php esc_html_e( 'Update Product Prices', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="erp7sync_import_update_price" value="1" 
							   <?php checked( get_option( 'erp7sync_import_update_price', false ) ); ?> />
						<?php esc_html_e( 'Synchronize product prices from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</label>
						<p class="description">
						<?php esc_html_e( 'Enable this to update WooCommerce product prices when they change in Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>
				
				<tr>
					<th scope="row"><?php esc_html_e( 'Update Product Stock', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="erp7sync_import_update_stock" value="1" 
							   <?php checked( get_option( 'erp7sync_import_update_stock', false ) ); ?> />
						<?php esc_html_e( 'Synchronize product stock levels from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</label>
						<p class="description">
						<?php esc_html_e( 'Enable this to keep WooCommerce stock synchronized with Odoo inventory.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>
				
				<tr>
					<th scope="row"><?php esc_html_e( 'Exclude PoS Products', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="erp7sync_import_exclude_pos" value="1" 
							   <?php checked( get_option( 'erp7sync_import_exclude_pos', false ) ); ?> />
						<?php esc_html_e( 'Exclude Point of Sale products from import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</label>
						<p class="description">
						<?php esc_html_e( 'Check this to skip importing products marked for PoS in Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>
				
				<tr>
					<th scope="row"><?php esc_html_e( 'Exclude Product Description', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="erp7sync_import_exclude_description" value="1" 
							   <?php checked( get_option( 'erp7sync_import_exclude_description', false ) ); ?> />
						<?php esc_html_e( 'Do not import product descriptions', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</label>
						<p class="description">
						<?php esc_html_e( 'Enable this to skip importing product descriptions from Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>
				
				<tr>
					<th scope="row">
						<label for="erp7sync_import_exclude_categories"><?php esc_html_e( 'Exclude Categories', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
					</th>
					<td>
					<?php
					$excluded_cats = get_option( 'erp7sync_import_exclude_categories', array() );
					if ( ! is_array( $excluded_cats ) ) {
						$excluded_cats = array();
					}
					$product_categories = get_terms(
						array(
							'taxonomy' => 'product_cat',
							'hide_empty' => false,
						)
					);
					?>
						<select id="erp7sync_import_exclude_categories" name="erp7sync_import_exclude_categories[]" 
								class="regular-text" multiple style="height: 120px;">
						<?php foreach ( $product_categories as $category ) : ?>
							<option value="<?php echo esc_attr( $category->term_id ); ?>" 
									<?php selected( in_array( $category->term_id, $excluded_cats ) ); ?>>
								<?php echo esc_html( $category->name ); ?>
							</option>
							<?php endforeach; ?>
						</select>
						<p class="description">
						<?php esc_html_e( 'Select categories to exclude from product import. Hold Ctrl/Cmd to select multiple.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>
			</table>
			
			<h2><?php esc_html_e( 'Category & Attribute Import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h2>
			<table class="form-table">
				<tr>
					<th scope="row"><?php esc_html_e( 'Import Categories', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="erp7sync_import_categories" value="1" 
							   <?php checked( get_option( 'erp7sync_import_categories', false ) ); ?> />
						<?php esc_html_e( 'Import product categories from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</label>
						<p class="description">
						<?php esc_html_e( 'Enable this to synchronize product categories.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>
				
				<tr>
					<th scope="row">
						<label for="erp7sync_import_categories_interval"><?php esc_html_e( 'Category Sync Frequency', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
					</th>
					<td>
						<select id="erp7sync_import_categories_interval" name="erp7sync_import_categories_interval">
							<option value="hourly" <?php selected( get_option( 'erp7sync_import_categories_interval', 'daily' ), 'hourly' ); ?>>
							<?php esc_html_e( 'Hourly', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</option>
							<option value="twicedaily" <?php selected( get_option( 'erp7sync_import_categories_interval' ), 'twicedaily' ); ?>>
							<?php esc_html_e( 'Twice Daily', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</option>
							<option value="daily" <?php selected( get_option( 'erp7sync_import_categories_interval' ), 'daily' ); ?>>
							<?php esc_html_e( 'Daily', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</option>
						</select>
						<p class="description">
						<?php esc_html_e( 'How often to synchronize categories from Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>
				
				<tr>
					<th scope="row"><?php esc_html_e( 'Import Attributes', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="erp7sync_import_attributes" value="1" 
							   <?php checked( get_option( 'erp7sync_import_attributes', false ) ); ?> />
						<?php esc_html_e( 'Import product attributes from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</label>
						<p class="description">
						<?php esc_html_e( 'Enable this to synchronize product attributes and variants.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>
				
				<tr>
					<th scope="row">
						<label for="erp7sync_import_attributes_interval"><?php esc_html_e( 'Attribute Sync Frequency', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
					</th>
					<td>
						<select id="erp7sync_import_attributes_interval" name="erp7sync_import_attributes_interval">
							<option value="hourly" <?php selected( get_option( 'erp7sync_import_attributes_interval', 'daily' ), 'hourly' ); ?>>
							<?php esc_html_e( 'Hourly', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</option>
							<option value="twicedaily" <?php selected( get_option( 'erp7sync_import_attributes_interval' ), 'twicedaily' ); ?>>
							<?php esc_html_e( 'Twice Daily', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</option>
							<option value="daily" <?php selected( get_option( 'erp7sync_import_attributes_interval' ), 'daily' ); ?>>
							<?php esc_html_e( 'Daily', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</option>
						</select>
						<p class="description">
						<?php esc_html_e( 'How often to synchronize attributes from Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>
			</table>
			
			<h2><?php esc_html_e( 'Order & Customer Import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h2>
			<table class="form-table">
				<tr>
					<th scope="row"><?php esc_html_e( 'Import Order Status Updates', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="erp7sync_import_order_status" value="1" 
							   <?php checked( get_option( 'erp7sync_import_order_status', false ) ); ?> />
						<?php esc_html_e( 'Update WooCommerce order statuses from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</label>
						<p class="description">
						<?php esc_html_e( 'Enable this to sync order status changes from Odoo back to WooCommerce.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>
				
				<tr>
					<th scope="row">
						<label for="erp7sync_import_order_status_interval"><?php esc_html_e( 'Order Status Sync Frequency', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
					</th>
					<td>
						<select id="erp7sync_import_order_status_interval" name="erp7sync_import_order_status_interval">
							<option value="hourly" <?php selected( get_option( 'erp7sync_import_order_status_interval', 'hourly' ), 'hourly' ); ?>>
							<?php esc_html_e( 'Hourly', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</option>
							<option value="twicedaily" <?php selected( get_option( 'erp7sync_import_order_status_interval' ), 'twicedaily' ); ?>>
							<?php esc_html_e( 'Twice Daily', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</option>
							<option value="daily" <?php selected( get_option( 'erp7sync_import_order_status_interval' ), 'daily' ); ?>>
							<?php esc_html_e( 'Daily', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</option>
						</select>
						<p class="description">
						<?php esc_html_e( 'How often to check for order status updates in Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>
				
				<tr>
					<th scope="row"><?php esc_html_e( 'Import Customers', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="erp7sync_import_customers" value="1" 
							   <?php checked( get_option( 'erp7sync_import_customers', false ) ); ?> />
						<?php esc_html_e( 'Import customers from Odoo to WooCommerce', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</label>
						<p class="description">
						<?php esc_html_e( 'Enable this to create/update WooCommerce customers from Odoo contacts.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>
				
				<tr>
					<th scope="row">
						<label for="erp7sync_import_customers_interval"><?php esc_html_e( 'Customer Sync Frequency', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
					</th>
					<td>
						<select id="erp7sync_import_customers_interval" name="erp7sync_import_customers_interval">
							<option value="hourly" <?php selected( get_option( 'erp7sync_import_customers_interval', 'daily' ), 'hourly' ); ?>>
							<?php esc_html_e( 'Hourly', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</option>
							<option value="twicedaily" <?php selected( get_option( 'erp7sync_import_customers_interval' ), 'twicedaily' ); ?>>
							<?php esc_html_e( 'Twice Daily', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</option>
							<option value="daily" <?php selected( get_option( 'erp7sync_import_customers_interval' ), 'daily' ); ?>>
							<?php esc_html_e( 'Daily', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</option>
						</select>
						<p class="description">
						<?php esc_html_e( 'How often to synchronize customers from Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>
				
				<tr>
					<th scope="row"><?php esc_html_e( 'Import Refund Orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="erp7sync_import_refunds" value="1" 
							   <?php checked( get_option( 'erp7sync_import_refunds', false ) ); ?> />
						<?php esc_html_e( 'Import refunded orders from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</label>
						<p class="description">
						<?php esc_html_e( 'Enable this to sync credit notes/refunds from Odoo to WooCommerce.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>
				
				<tr>
					<th scope="row">
						<label for="erp7sync_import_refunds_interval"><?php esc_html_e( 'Refund Sync Frequency', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
					</th>
					<td>
						<select id="erp7sync_import_refunds_interval" name="erp7sync_import_refunds_interval">
							<option value="hourly" <?php selected( get_option( 'erp7sync_import_refunds_interval', 'daily' ), 'hourly' ); ?>>
							<?php esc_html_e( 'Hourly', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</option>
							<option value="twicedaily" <?php selected( get_option( 'erp7sync_import_refunds_interval' ), 'twicedaily' ); ?>>
							<?php esc_html_e( 'Twice Daily', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</option>
							<option value="daily" <?php selected( get_option( 'erp7sync_import_refunds_interval' ), 'daily' ); ?>>
							<?php esc_html_e( 'Daily', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</option>
						</select>
						<p class="description">
						<?php esc_html_e( 'How often to check for refunds in Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>
			</table>
			
			<h2><?php esc_html_e( 'Coupon Import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h2>
			<table class="form-table">
				<tr>
					<th scope="row"><?php esc_html_e( 'Import Coupons', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="erp7sync_import_coupons" value="1" 
							   <?php checked( get_option( 'erp7sync_import_coupons', false ) ); ?> />
						<?php esc_html_e( 'Import coupons from Odoo to WooCommerce', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</label>
						<p class="description">
						<?php esc_html_e( 'Enable this to sync promotion codes/coupons from Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>
				
				<tr>
					<th scope="row">
						<label for="erp7sync_import_coupons_interval"><?php esc_html_e( 'Coupon Sync Frequency', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
					</th>
					<td>
						<select id="erp7sync_import_coupons_interval" name="erp7sync_import_coupons_interval">
							<option value="hourly" <?php selected( get_option( 'erp7sync_import_coupons_interval', 'daily' ), 'hourly' ); ?>>
							<?php esc_html_e( 'Hourly', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</option>
							<option value="twicedaily" <?php selected( get_option( 'erp7sync_import_coupons_interval' ), 'twicedaily' ); ?>>
							<?php esc_html_e( 'Twice Daily', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</option>
							<option value="daily" <?php selected( get_option( 'erp7sync_import_coupons_interval' ), 'daily' ); ?>>
							<?php esc_html_e( 'Daily', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</option>
						</select>
						<p class="description">
						<?php esc_html_e( 'How often to synchronize coupons from Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>
			</table>
			
				<?php submit_button(); ?>
		</form>
			<?php
	}

		/**
		 * Render export tab.
		 */
	private function render_export_tab() {
		?>
		<form method="post" action="options.php">
		<?php
		settings_fields( 'erp7sync_export_settings' );
		do_settings_sections( 'erp7sync_export_settings' );
		?>
			
			<div class="wc-odoo-tab-header" style="background: linear-gradient(135deg, #f0fff4 0%, #ffffff 100%); border: 2px solid #46b450; border-left: 5px solid #46b450; border-radius: 4px; padding: 20px; margin-bottom: 20px; box-shadow: 0 2px 4px rgba(70, 180, 80, 0.1);">
				<div class="wc-odoo-tab-title">
					<div style="display: flex; align-items: center; gap: 10px; margin-bottom: 12px;">
						<span class="dashicons dashicons-upload" style="font-size: 24px; color: #46b450; width: 24px; height: 24px;"></span>
						<h2 style="margin: 0; color: #46b450;"><?php esc_html_e( 'Order Export Settings', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h2>
					</div>
					<div style="display: flex; align-items: center; gap: 8px; margin: 8px 0 12px 0; padding: 8px; background: rgba(70, 180, 80, 0.05); border-radius: 4px; font-size: 13px;">
						<span style="color: #666; font-weight: 600;"><?php esc_html_e( 'WooCommerce', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
						<span class="dashicons dashicons-arrow-right-alt" style="font-size: 18px; color: #46b450;"></span>
						<span style="color: #666; font-weight: 600;"><?php esc_html_e( 'Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
					</div>
					<p class="description" style="color: #666;"><?php esc_html_e( 'Configure automatic order and customer export from WooCommerce to Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
				</div>
				<div class="wc-odoo-tab-actions">
					<button type="button" id="manual-export-orders" class="button button-primary" style="background-color: #46b450; border-color: #46b450;">
						<span class="dashicons dashicons-upload" style="margin-right: 5px;"></span>
					<?php esc_html_e( 'Export Orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</button>
					<button type="button" id="manual-export-customers" class="button button-secondary" style="background-color: #46b450; border-color: #46b450; color: #fff;">
						<span class="dashicons dashicons-groups" style="margin-right: 5px;"></span>
					<?php esc_html_e( 'Export Customers', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</button>
					<div id="export-progress-container" style="display: none; margin-left: 10px;">
						<div class="wc-odoo-progress-bar">
							<div class="wc-odoo-progress-fill" id="export-progress-fill" style="width: 0%;"></div>
							<span class="wc-odoo-progress-text" id="export-progress-text">
							<?php esc_html_e( 'Exporting...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</span>
						</div>
						<div id="export-progress-message" class="wc-odoo-progress-message"></div>
					</div>
				</div>
			</div>
			
			<table class="form-table">
				<tr>
					<th scope="row"><?php esc_html_e( 'Auto Export Orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="erp7sync_auto_export_orders" value="1" 
							   <?php checked( get_option( 'erp7sync_auto_export_orders', true ) ); ?> />
						<?php esc_html_e( 'Automatically export orders to Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</label>
						<p class="description">
						<?php esc_html_e( 'Orders will be synced to Odoo when created or updated in WooCommerce.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>
				
				<tr>
					<th scope="row">
						<label for="erp7sync_export_order_status"><?php esc_html_e( 'Export Order Statuses', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
					</th>
					<td>
					<?php
					$selected_statuses = get_option( 'erp7sync_export_order_status', array( 'processing', 'completed' ) );
					if ( ! is_array( $selected_statuses ) ) {
						$selected_statuses = array();
					}
					$order_statuses = wc_get_order_statuses();
					?>
						<select id="erp7sync_export_order_status" name="erp7sync_export_order_status[]" 
								class="regular-text" multiple style="height: 150px;">
						<?php foreach ( $order_statuses as $status_key => $status_label ) : ?>
								<?php $status_slug = str_replace( 'wc-', '', $status_key ); ?>
							<option value="<?php echo esc_attr( $status_slug ); ?>" 
									<?php selected( in_array( $status_slug, $selected_statuses ) ); ?>>
								<?php echo esc_html( $status_label ); ?>
							</option>
							<?php endforeach; ?>
						</select>
						<p class="description">
						<?php esc_html_e( 'Select which order statuses should be synced to Odoo. Hold Ctrl/Cmd to select multiple.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>
				
				<tr>
					<th scope="row"><?php esc_html_e( 'Auto Export Customers', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="erp7sync_auto_export_customers" value="1" 
							   <?php checked( get_option( 'erp7sync_auto_export_customers', true ) ); ?> />
						<?php esc_html_e( 'Automatically export customers to Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</label>
						<p class="description">
						<?php esc_html_e( 'Customers will be synced to Odoo when they register or update their information.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>
				
				<tr>
					<th scope="row"><?php esc_html_e( 'Export Guest Customers', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="erp7sync_export_guest_customers" value="1" 
							   <?php checked( get_option( 'erp7sync_export_guest_customers', true ) ); ?> />
						<?php esc_html_e( 'Create Odoo contacts for guest checkout orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</label>
						<p class="description">
						<?php esc_html_e( 'Enable this to create Odoo contacts even when customers checkout as guests.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>
			</table>
			
				<?php submit_button(); ?>
		</form>
			<?php
	}

		/**
		 * Render cache tab.
		 */
	private function render_cache_tab() {
		?>
		<div class="wc-odoo-cache-management">
			<h2><?php esc_html_e( 'Cache Management', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Manage cached Odoo data to improve performance. Cache is automatically refreshed daily.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
			
			<!-- Cache Actions -->
			<div class="wc-odoo-action-header" style="margin: 20px 0;">
				<div style="display: flex; gap: 10px;">
					<button type="button" id="refresh-all-cache-btn" class="button button-primary">
						<span class="dashicons dashicons-update"></span>
					<?php esc_html_e( 'Refresh All Cache', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</button>
					<button type="button" id="clear-all-cache-btn" class="button button-secondary">
						<span class="dashicons dashicons-trash"></span>
					<?php esc_html_e( 'Clear All Cache', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</button>
				</div>
				<div id="cache-action-result" style="margin-top: 15px; display: none;"></div>
			</div>
			
			<!-- Cache Status Table -->
			<div class="wc-odoo-table-container">
				<h3><?php esc_html_e( 'Cache Status', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h3>
				<table class="wp-list-table widefat fixed striped" id="cache-status-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Data Type', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Status', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Items', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Expires In', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Actions', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
						</tr>
					</thead>
					<tbody id="cache-status-tbody">
						<tr>
							<td colspan="5" style="text-align: center;"><?php esc_html_e( 'Loading cache status...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></td>
						</tr>
					</tbody>
				</table>
			</div>
		</div>
		<?php
	}

	/**
	 * Render logs tab.
	 */
	private function render_logs_tab() {
		// Ensure table is migrated (adds missing columns).
		if ( function_exists( 'erp7sync_migrate_logs_table' ) ) {
			erp7sync_migrate_logs_table();
		}

		$logger = new ERP7Sync_Logger();

		// Test logging if requested.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce verified below
		if ( isset( $_GET['test_logging'] ) && isset( $_GET['_wpnonce'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified below
			$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
			if ( wp_verify_nonce( $nonce, 'test_logging' ) ) {
				$test_result = $logger->test_logging();
				$test_message = $test_result['message'];
				$test_class = ( $test_result['table_exists'] && $test_result['insert_works'] && $test_result['read_works'] ) ? 'notice-success' : 'notice-error';

				// Try to write a test log.
				$logger->info( 'Test log entry created from logs tab', 'order' );

				echo '<div class="notice ' . esc_attr( $test_class ) . ' is-dismissible"><p>';
				echo '<strong>' . esc_html__( 'Logger Test Results:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</strong><br>';
				echo esc_html( $test_message ) . '<br>';
				if ( ! empty( $test_result['errors'] ) ) {
					echo '<strong>' . esc_html__( 'Errors:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</strong> ' . esc_html( implode( ', ', $test_result['errors'] ) );
				}
				echo '</p></div>';
			}
		}

		$page = isset( $_GET['paged'] ) ? absint( wp_unslash( $_GET['paged'] ) ) : 1;
		$filter_type = isset( $_GET['log_type'] ) ? sanitize_text_field( wp_unslash( $_GET['log_type'] ) ) : '';
		$filter_context = isset( $_GET['log_context'] ) ? sanitize_text_field( wp_unslash( $_GET['log_context'] ) ) : '';
		$logs_data = $logger->get_logs( $page, 50, $filter_type, $filter_context );

		?>
		<div class="wc-odoo-logs">
			<h2><?php esc_html_e( 'Sync Logs', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h2>
			
			<div style="margin: 20px 0; padding: 15px; background: #fff; border: 1px solid #ccd0d4; border-radius: 4px;">
				<h3 style="margin-top: 0;"><?php esc_html_e( 'Diagnostics', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h3>
				<p><?php esc_html_e( 'If you don\'t see any logs, click the button below to test if logging is working.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
				<a href="<?php echo esc_url( wp_nonce_url( add_query_arg( 'test_logging', '1' ), 'test_logging' ) ); ?>" class="button">
				<?php esc_html_e( 'Test Logger', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
				</a>
			</div>
			
			<div class="tablenav top">
				<div class="alignleft actions">
					<button type="button" class="button" id="download-logs-btn">
						<span class="dashicons dashicons-download"></span>
					<?php esc_html_e( 'Download Logs', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</button>
					<button type="button" class="button" id="clear-logs-btn">
						<span class="dashicons dashicons-trash"></span>
					<?php esc_html_e( 'Clear Logs', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</button>
					<select id="log-filter-type" class="button" style="height: 32px; padding: 0 10px; margin-left: 10px;">
						<option value="" <?php selected( $filter_type, '' ); ?>><?php esc_html_e( 'All Types', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
						<option value="info" <?php selected( $filter_type, 'info' ); ?>><?php esc_html_e( 'Info', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
						<option value="success" <?php selected( $filter_type, 'success' ); ?>><?php esc_html_e( 'Success', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
						<option value="error" <?php selected( $filter_type, 'error' ); ?>><?php esc_html_e( 'Error', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
						<option value="warning" <?php selected( $filter_type, 'warning' ); ?>><?php esc_html_e( 'Warning', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
					</select>
					<select id="log-filter-context" class="button" style="height: 32px; padding: 0 10px;">
						<option value="" <?php selected( $filter_context, '' ); ?>><?php esc_html_e( 'All Contexts', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
						<option value="product" <?php selected( $filter_context, 'product' ); ?>><?php esc_html_e( 'Product', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
						<option value="order" <?php selected( $filter_context, 'order' ); ?>><?php esc_html_e( 'Order', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
						<option value="customer" <?php selected( $filter_context, 'customer' ); ?>><?php esc_html_e( 'Customer', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
						<option value="connection" <?php selected( $filter_context, 'connection' ); ?>><?php esc_html_e( 'Connection', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
						<option value="api" <?php selected( $filter_context, 'api' ); ?>><?php esc_html_e( 'API', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
					</select>
					<button type="button" class="button button-primary" id="apply-log-filter-btn">
					<?php esc_html_e( 'Apply Filter', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</button>
				<?php if ( ! empty( $filter_type ) || ! empty( $filter_context ) ) : ?>
					<a href="<?php echo esc_url( remove_query_arg( array( 'log_type', 'log_context', 'paged' ) ) ); ?>" class="button">
						<?php esc_html_e( 'Clear Filter', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</a>
					<?php endif; ?>
				</div>
				<div class="alignright">
					<span class="displaying-num">
					<?php
					if ( isset( $logs_data['total'] ) ) {
						/* translators: %s: Number of log entries */
						echo esc_html(
							sprintf(
								/* translators: %s: Number of log entries */
								_n( '%s log entry', '%s log entries', $logs_data['total'], 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
								number_format_i18n( $logs_data['total'] )
							)
						);
					}
					?>
					</span>
				</div>
			</div>
			
			<div class="wc-odoo-table-container">
				<table class="wp-list-table widefat fixed striped">
					<thead>
						<tr>
							<th style="width: 20%;"><?php esc_html_e( 'Time', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
							<th style="width: 15%;"><?php esc_html_e( 'Type', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
							<th style="width: 15%;"><?php esc_html_e( 'Context', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
							<th style="width: 50%;"><?php esc_html_e( 'Message', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php if ( ! empty( $logs_data['logs'] ) ) : ?>
							<?php foreach ( $logs_data['logs'] as $log ) : ?>
								<tr>
									<td><?php echo esc_html( $log->log_time ); ?></td>
									<td><span class="sync-status sync-status-<?php echo esc_attr( $log->log_type ); ?>"><?php echo esc_html( ucfirst( $log->log_type ) ); ?></span></td>
									<td><span class="sync-type-badge sync-type-<?php echo esc_attr( $log->log_context ); ?>"><?php echo esc_html( ucfirst( $log->log_context ) ); ?></span></td>
									<td><?php echo esc_html( $log->log_message ); ?></td>
								</tr>
							<?php endforeach; ?>
						<?php else : ?>
							<tr>
								<td colspan="4" class="wc-odoo-empty-state">
									<span class="dashicons dashicons-info"></span>
									<p><?php esc_html_e( 'No logs available yet.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
								</td>
							</tr>
						<?php endif; ?>
					</tbody>
				</table>
			</div>
			
			<?php if ( ! empty( $logs_data['logs'] ) && isset( $logs_data['total_pages'] ) && $logs_data['total_pages'] > 1 ) : ?>
				<div class="tablenav bottom">
					<div class="alignleft actions bulkactions">
						<!-- Empty for alignment -->
					</div>
					<div class="tablenav-pages">
						<?php
						$current_page = isset( $logs_data['page'] ) ? $logs_data['page'] : 1;
						$total_pages = isset( $logs_data['total_pages'] ) ? $logs_data['total_pages'] : 1;
						$total_items = isset( $logs_data['total'] ) ? $logs_data['total'] : 0;
						$per_page = isset( $logs_data['per_page'] ) ? $logs_data['per_page'] : 50;
						
						// Calculate pagination range
						$start = ( $current_page - 1 ) * $per_page + 1;
						$end = min( $current_page * $per_page, $total_items );
						
						// Build base URL with filters
						$base_url = remove_query_arg( 'paged' );
						if ( ! empty( $filter_type ) ) {
							$base_url = add_query_arg( 'log_type', $filter_type, $base_url );
						}
						if ( ! empty( $filter_context ) ) {
							$base_url = add_query_arg( 'log_context', $filter_context, $base_url );
						}
						?>
						<span class="displaying-num">
							<?php
							/* translators: 1: Start number, 2: End number, 3: Total number */
							echo esc_html(
								sprintf(
									/* translators: 1: Start number, 2: End number, 3: Total number */
									_n(
										'%1$s&ndash;%2$s of %3$s item',
										'%1$s&ndash;%2$s of %3$s items',
										$total_items,
										'erp7-solutions-sync-for-odoo-and-woocommerce'
									),
									number_format_i18n( $start ),
									number_format_i18n( $end ),
									number_format_i18n( $total_items )
								)
							);
							?>
						</span>
						<span class="pagination-links">
							<?php if ( $current_page > 1 ) : ?>
								<a class="first-page button" href="<?php echo esc_url( add_query_arg( 'paged', 1, $base_url ) ); ?>">
									<span class="screen-reader-text"><?php esc_html_e( 'First page', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
									<span aria-hidden="true">&laquo;</span>
								</a>
								<a class="prev-page button" href="<?php echo esc_url( add_query_arg( 'paged', max( 1, $current_page - 1 ), $base_url ) ); ?>">
									<span class="screen-reader-text"><?php esc_html_e( 'Previous page', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
									<span aria-hidden="true">&lsaquo;</span>
								</a>
							<?php else : ?>
								<span class="tablenav-pages-navspan button disabled" aria-hidden="true">&laquo;</span>
								<span class="tablenav-pages-navspan button disabled" aria-hidden="true">&lsaquo;</span>
							<?php endif; ?>
							
							<span class="paging-input">
								<label for="current-page-selector" class="screen-reader-text"><?php esc_html_e( 'Current page', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
								<input class="current-page" id="current-page-selector" type="text" name="paged" value="<?php echo esc_attr( $current_page ); ?>" size="2" aria-describedby="table-paging">
								<span class="tablenav-paging-text">
									<?php
									/* translators: 1: Current page, 2: Total pages */
									printf(
										/* translators: 1: Current page, 2: Total pages */
										esc_html__( 'of %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
										'<span class="total-pages">' . esc_html( number_format_i18n( $total_pages ) ) . '</span>'
									);
									?>
								</span>
							</span>
							
							<?php if ( $current_page < $total_pages ) : ?>
								<a class="next-page button" href="<?php echo esc_url( add_query_arg( 'paged', min( $total_pages, $current_page + 1 ), $base_url ) ); ?>">
									<span class="screen-reader-text"><?php esc_html_e( 'Next page', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
									<span aria-hidden="true">&rsaquo;</span>
								</a>
								<a class="last-page button" href="<?php echo esc_url( add_query_arg( 'paged', $total_pages, $base_url ) ); ?>">
									<span class="screen-reader-text"><?php esc_html_e( 'Last page', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
									<span aria-hidden="true">&raquo;</span>
								</a>
							<?php else : ?>
								<span class="tablenav-pages-navspan button disabled" aria-hidden="true">&rsaquo;</span>
								<span class="tablenav-pages-navspan button disabled" aria-hidden="true">&raquo;</span>
							<?php endif; ?>
						</span>
					</div>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render issues tab.
	 */
	private function render_issues_tab() {
		$connection_status = ERP7Sync_Connection_Validator::get_connection_status();
		$has_issues = ! $connection_status['is_valid'] || ! $connection_status['has_settings'];

		?>
		<div class="wc-odoo-issues">
			<h2><?php esc_html_e( 'Issues & Troubleshooting', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h2>
			
				<?php if ( ! $has_issues ) : ?>
				<div class="wc-odoo-message success">
					<span class="dashicons dashicons-yes-alt"></span>
					<div>
						<strong><?php esc_html_e( 'No Issues Found', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
						<p><?php esc_html_e( 'Your Odoo integration is configured properly and working correctly.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
					</div>
				</div>
			<?php else : ?>
				<div class="wc-odoo-issues-container">
					<?php if ( ! $connection_status['has_settings'] ) : ?>
						<div class="wc-odoo-issue-card warning">
							<h4><?php esc_html_e( '⚠️ Configuration Required', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h4>
							<p><?php esc_html_e( 'API connection settings are not configured yet.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
							<div class="wc-odoo-issue-solution">
								<strong><?php esc_html_e( 'Solution:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
								<?php esc_html_e( 'Go to the API Settings tab and enter your Odoo connection details.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
								<br>
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-odoo-settings&tab=connection' ) ); ?>" class="button button-primary" style="margin-top: 10px;">
									<?php esc_html_e( 'Configure Now', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
								</a>
							</div>
						</div>
					<?php endif; ?>
					
					<?php if ( $connection_status['has_settings'] && ! $connection_status['is_valid'] ) : ?>
						<div class="wc-odoo-issue-card">
							<h4><?php esc_html_e( '🔴 Connection Failed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h4>
							<p><?php esc_html_e( 'Unable to connect to Odoo. Please verify your connection settings.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
							<div class="wc-odoo-issue-solution">
								<strong><?php esc_html_e( 'Possible Solutions:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
								<ul style="margin: 10px 0; padding-left: 20px;">
									<li><?php esc_html_e( 'Verify your Odoo URL is correct and accessible', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></li>
									<li><?php esc_html_e( 'Check your username and password', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></li>
									<li><?php esc_html_e( 'Ensure your odoo-connector-server is running', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></li>
									<li><?php esc_html_e( 'Check firewall and network connectivity', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></li>
								</ul>
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-odoo-settings&tab=connection' ) ); ?>" class="button button-primary">
									<?php esc_html_e( 'Check Settings', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
								</a>
							</div>
						</div>
					<?php endif; ?>
				</div>
			<?php endif; ?>
		</div>
			<?php
	}

		/**
		 * Render Orders Tab.
		 */
	private function render_orders_tab() {
		// Handle form submission.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified below
		if ( isset( $_POST['submit'] ) && isset( $_POST['erp7sync_order_settings_nonce'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified below
			$nonce = isset( $_POST['erp7sync_order_settings_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['erp7sync_order_settings_nonce'] ) ) : '';
			if ( wp_verify_nonce( $nonce, 'erp7sync_order_settings' ) ) {

				$order_sync_enabled = isset( $_POST['erp7sync_order_sync_enabled'] ) ? 'yes' : 'no';
				$settings = array(
					'order_wc_to_odoo_enabled' => isset( $_POST['erp7sync_order_wc_to_odoo_enabled'] ) ? 'yes' : 'no',
					'order_odoo_to_wc_enabled' => isset( $_POST['erp7sync_order_odoo_to_wc_enabled'] ) ? 'yes' : 'no',
					'order_import_enabled' => isset( $_POST['erp7sync_order_import_enabled'] ) ? 'yes' : 'no',
					'order_import_frequency' => sanitize_text_field( wp_unslash( $_POST['erp7sync_order_import_frequency'] ?? 'hourly' ) ),
					'order_import_batch_size' => absint( wp_unslash( $_POST['erp7sync_order_import_batch_size'] ?? 50 ) ),
					'order_export_on_checkout' => isset( $_POST['erp7sync_order_export_on_checkout'] ) ? 'yes' : 'no',
					'order_sync_enabled' => $order_sync_enabled,
					'order_auto_sync' => $order_sync_enabled, // Auto sync is enabled when order sync is enabled
					'order_use_wc_order_number' => isset( $_POST['erp7sync_order_use_wc_order_number'] ) ? 'yes' : 'no',
					'order_wc_number_prefix' => sanitize_text_field( wp_unslash( $_POST['erp7sync_order_wc_number_prefix'] ?? '' ) ),
					'order_wc_number_suffix' => sanitize_text_field( wp_unslash( $_POST['erp7sync_order_wc_number_suffix'] ?? '' ) ),
					'order_export_invoice' => isset( $_POST['erp7sync_order_export_invoice'] ) ? 'yes' : 'no',
					'order_invoice_create_for' => isset( $_POST['erp7sync_order_invoice_create_for'] ) && is_array( $_POST['erp7sync_order_invoice_create_for'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['erp7sync_order_invoice_create_for'] ) ) : array(),
					'order_mark_invoice_paid' => isset( $_POST['erp7sync_order_mark_invoice_paid'] ) ? 'yes' : 'no',
					'order_invoice_paid_for_statuses' => isset( $_POST['erp7sync_order_invoice_paid_for_statuses'] ) && is_array( $_POST['erp7sync_order_invoice_paid_for_statuses'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['erp7sync_order_invoice_paid_for_statuses'] ) ) : array(),
					'order_auto_register_payment' => isset( $_POST['erp7sync_order_auto_register_payment'] ) ? 'yes' : 'no',
					'payment_gateway_journal_mapping' => isset( $_POST['erp7sync_payment_gateway_journal_mapping'] ) && is_array( $_POST['erp7sync_payment_gateway_journal_mapping'] ) ? array_map( 'absint', wp_unslash( $_POST['erp7sync_payment_gateway_journal_mapping'] ) ) : array(),
					'order_invoice_in_payment_for_statuses' => isset( $_POST['erp7sync_order_invoice_in_payment_for_statuses'] ) && is_array( $_POST['erp7sync_order_invoice_in_payment_for_statuses'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['erp7sync_order_invoice_in_payment_for_statuses'] ) ) : array(),
					'order_refund_sync_enabled' => isset( $_POST['erp7sync_order_refund_sync_enabled'] ) ? 'yes' : 'no',
					'order_refund_auto_post' => isset( $_POST['erp7sync_order_refund_auto_post'] ) ? 'yes' : 'no',
					'order_refund_auto_reconcile' => isset( $_POST['erp7sync_order_refund_auto_reconcile'] ) ? 'yes' : 'no',
					'order_status_sync_enabled' => isset( $_POST['erp7sync_order_status_sync_enabled'] ) ? 'yes' : 'no',
					'order_status_sync_fulfillment' => isset( $_POST['erp7sync_order_status_sync_fulfillment'] ) ? 'yes' : 'no',
					'order_status_sync_cancel' => isset( $_POST['erp7sync_order_status_sync_cancel'] ) ? 'yes' : 'no',
					'order_status_sync_payment' => isset( $_POST['erp7sync_order_status_sync_payment'] ) ? 'yes' : 'no',
					'order_auto_validate' => isset( $_POST['erp7sync_order_auto_validate'] ) ? 'yes' : 'no',
					'order_auto_register_payment' => isset( $_POST['erp7sync_order_auto_register_payment'] ) ? 'yes' : 'no',
					'order_auto_confirm_shipment' => isset( $_POST['erp7sync_order_auto_confirm_shipment'] ) ? 'yes' : 'no',
					'order_force_invoice_date_to_order_date' => isset( $_POST['erp7sync_order_force_invoice_date_to_order_date'] ) ? 'yes' : 'no',
					'order_creation_state' => sanitize_text_field( wp_unslash( $_POST['erp7sync_order_creation_state'] ?? 'quotation' ) ),
					'order_sync_by_status' => sanitize_text_field( wp_unslash( $_POST['erp7sync_order_sync_by_status'] ?? 'all' ) ),
					'order_sync_tax_included' => isset( $_POST['erp7sync_order_sync_tax_included'] ) ? 'yes' : 'no',
					'order_sync_payment_method_as_line' => isset( $_POST['erp7sync_order_sync_payment_method_as_line'] ) ? 'yes' : 'no',
					'order_default_discount_product' => sanitize_text_field( wp_unslash( $_POST['erp7sync_order_default_discount_product'] ?? '' ) ),
					'order_map_discount_to_product_line' => isset( $_POST['erp7sync_order_map_discount_to_product_line'] ) ? 'yes' : 'no',
					'order_default_shipping_product' => sanitize_text_field( wp_unslash( $_POST['erp7sync_order_default_shipping_product'] ?? '' ) ),
					'order_map_to_single_customer' => isset( $_POST['erp7sync_order_map_to_single_customer'] ) ? 'yes' : 'no',
					'order_single_customer_type' => sanitize_text_field( wp_unslash( $_POST['erp7sync_order_single_customer_type'] ?? 'guest_only' ) ),
					'order_single_customer_email' => sanitize_email( wp_unslash( $_POST['erp7sync_order_single_customer_email'] ?? '' ) ),
					'order_map_customer_by_tag' => isset( $_POST['erp7sync_order_map_customer_by_tag'] ) ? 'yes' : 'no',
					'order_tag_customer_mappings' => isset( $_POST['erp7sync_order_tag_customer_mappings'] ) && is_array( $_POST['erp7sync_order_tag_customer_mappings'] ) ? $this->sanitize_tag_customer_mappings( wp_unslash( $_POST['erp7sync_order_tag_customer_mappings'] ) ) : array(), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized via sanitize_tag_customer_mappings().
					'order_default_warehouse' => sanitize_text_field( wp_unslash( $_POST['erp7sync_order_default_warehouse'] ?? '' ) ),
					'order_sales_team' => sanitize_text_field( wp_unslash( $_POST['erp7sync_order_sales_team'] ?? '' ) ),
					'order_status_mapping' => isset( $_POST['erp7sync_order_status_mapping'] ) && is_array( $_POST['erp7sync_order_status_mapping'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['erp7sync_order_status_mapping'] ) ) : array(),
				);

				$this->save_unified_settings( $settings );

				// Log settings change.
				$logger = new ERP7Sync_Logger();
				$logger->info( 'Order settings saved successfully', 'order' );

				// Reschedule order import cron if master (Odoo → WC) and order import are enabled
				$odoo_to_wc = ( $settings['order_odoo_to_wc_enabled'] ?? 'yes' ) === 'yes';
				if ( $odoo_to_wc && isset( $settings['order_import_enabled'] ) && 'yes' === $settings['order_import_enabled'] ) {
					wp_clear_scheduled_hook( 'erp7sync_import_orders' );
					$cron = new ERP7Sync_Cron();
					$cron->schedule_events();
					$logger->info( sprintf( 'Order import cron rescheduled with frequency: %s', $settings['order_import_frequency'] ?? 'hourly' ), 'order' );
				} else {
					wp_clear_scheduled_hook( 'erp7sync_import_orders' );
				}

				// Reschedule crons (includes queue cleanup)
				$cron = new ERP7Sync_Cron();
				$cron->schedule_events();

				// Clear any existing cron schedule (no longer using scheduled exports).
				wp_clear_scheduled_hook( 'erp7sync_sync_orders' );

				// Clear the hooks registered flag so hooks can be re-registered with new settings
				if ( class_exists( 'ERP7Sync_Order_Sync' ) ) {
					ERP7Sync_Order_Sync::$hooks_registered = false;
					// Force re-instantiation to register hooks with new settings
					$plugin = ERP7Sync_Integration::get_instance();
					if ( $plugin ) {
						$plugin->order_sync = null; // Clear existing instance
						// Directly instantiate instead of relying on init hook (which already fired)
						try {
							$plugin->order_sync = new ERP7Sync_Order_Sync();
							$this->log_debug( '[ERP7 Sync] Order sync instance recreated after settings save' );
						} catch ( Exception $e ) {
							$this->log_error( '[ERP7 Sync] Error recreating order sync instance: ' . $e->getMessage() );
						}
					}
				}

				echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved successfully!', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</p></div>';
			}
		}

		$unified_settings = $this->get_unified_settings();
		$order_wc_to_odoo_enabled = ( $unified_settings['order_wc_to_odoo_enabled'] ?? 'yes' ) === 'yes';
		$order_odoo_to_wc_enabled = ( $unified_settings['order_odoo_to_wc_enabled'] ?? 'yes' ) === 'yes';
		$order_import_enabled = ( $unified_settings['order_import_enabled'] ?? 'no' ) === 'yes';
		$order_import_frequency = $unified_settings['order_import_frequency'] ?? 'hourly';
		$order_import_batch_size = absint( $unified_settings['order_import_batch_size'] ?? 50 );
		$export_on_checkout = ( $unified_settings['order_export_on_checkout'] ?? 'no' ) === 'yes';
		$order_sync_enabled = ( $unified_settings['order_sync_enabled'] ?? 'no' ) === 'yes';
		$order_use_wc_order_number = ( $unified_settings['order_use_wc_order_number'] ?? 'no' ) === 'yes';
		$order_wc_number_prefix = $unified_settings['order_wc_number_prefix'] ?? '';
		$order_wc_number_suffix = $unified_settings['order_wc_number_suffix'] ?? '';
		$order_export_invoice = ( $unified_settings['order_export_invoice'] ?? 'no' ) === 'yes';
		$order_invoice_create_for_raw = $unified_settings['order_invoice_create_for'] ?? array();
		// Handle backward compatibility: convert old string values to arrays
		if ( ! is_array( $order_invoice_create_for_raw ) ) {
			if ( $order_invoice_create_for_raw === 'all' ) {
				// For backward compatibility with "all", select all available statuses
				$order_statuses = wc_get_order_statuses();
				$order_invoice_create_for = array_keys( $order_statuses );
			} elseif ( $order_invoice_create_for_raw === 'paid' ) {
				$order_invoice_create_for = array( 'wc-processing', 'wc-completed' ); // Common paid statuses
			} else {
				$order_invoice_create_for = array();
			}
		} else {
			$order_invoice_create_for = $order_invoice_create_for_raw;
		}
		$order_mark_invoice_paid = ( $unified_settings['order_mark_invoice_paid'] ?? 'no' ) === 'yes';
		$order_auto_register_payment = ( $unified_settings['order_auto_register_payment'] ?? 'no' ) === 'yes';
		$payment_gateway_journal_mapping = $unified_settings['payment_gateway_journal_mapping'] ?? array();
		// Handle backward compatibility: convert old order_invoice_paid_for to new separate settings
		$old_invoice_paid_for = $unified_settings['order_invoice_paid_for'] ?? null;
		if ( $old_invoice_paid_for !== null && ! isset( $unified_settings['order_invoice_paid_for_statuses'] ) ) {
			// Migrate old setting to new format
			$order_statuses = wc_get_order_statuses();
			if ( $old_invoice_paid_for === 'all' || $old_invoice_paid_for === 'paid' ) {
				$order_invoice_paid_for_statuses = $old_invoice_paid_for === 'all' ? array_keys( $order_statuses ) : array( 'wc-processing', 'wc-completed' );
			} else {
				$order_invoice_paid_for_statuses = array();
			}
			if ( $old_invoice_paid_for === 'in_payment_all' || $old_invoice_paid_for === 'in_payment_paid' ) {
				$order_invoice_in_payment_for_statuses = $old_invoice_paid_for === 'in_payment_all' ? array_keys( $order_statuses ) : array( 'wc-processing', 'wc-completed' );
			} else {
				$order_invoice_in_payment_for_statuses = array();
			}
		} else {
			$order_invoice_paid_for_statuses_raw = $unified_settings['order_invoice_paid_for_statuses'] ?? array();
			$order_invoice_in_payment_for_statuses_raw = $unified_settings['order_invoice_in_payment_for_statuses'] ?? array();
			$order_invoice_paid_for_statuses = is_array( $order_invoice_paid_for_statuses_raw ) ? $order_invoice_paid_for_statuses_raw : array();
			$order_invoice_in_payment_for_statuses = is_array( $order_invoice_in_payment_for_statuses_raw ) ? $order_invoice_in_payment_for_statuses_raw : array();
		}

		$order_refund_sync_enabled = ( $unified_settings['order_refund_sync_enabled'] ?? 'no' ) === 'yes';
		$order_refund_auto_post = ( $unified_settings['order_refund_auto_post'] ?? 'yes' ) === 'yes';
		$order_refund_auto_reconcile = ( $unified_settings['order_refund_auto_reconcile'] ?? 'no' ) === 'yes';
		$order_status_sync_enabled = ( $unified_settings['order_status_sync_enabled'] ?? 'no' ) === 'yes';
		$order_status_sync_fulfillment = ( $unified_settings['order_status_sync_fulfillment'] ?? 'no' ) === 'yes';
		$order_status_sync_cancel = ( $unified_settings['order_status_sync_cancel'] ?? 'no' ) === 'yes';
		$order_status_sync_payment = ( $unified_settings['order_status_sync_payment'] ?? 'no' ) === 'yes';
		$order_auto_validate = ( $unified_settings['order_auto_validate'] ?? 'no' ) === 'yes';
		$order_auto_register_payment = ( $unified_settings['order_auto_register_payment'] ?? 'no' ) === 'yes';
		$order_auto_confirm_shipment = ( $unified_settings['order_auto_confirm_shipment'] ?? 'no' ) === 'yes';
		$order_force_invoice_date_to_order_date = ( $unified_settings['order_force_invoice_date_to_order_date'] ?? 'no' ) === 'yes';
		$order_creation_state = $unified_settings['order_creation_state'] ?? 'quotation';
		$order_sync_by_status = $unified_settings['order_sync_by_status'] ?? 'all';
		$order_sync_tax_included = ( $unified_settings['order_sync_tax_included'] ?? 'no' ) === 'yes';
		$order_sync_payment_method_as_line = ( $unified_settings['order_sync_payment_method_as_line'] ?? 'no' ) === 'yes';
		$order_default_discount_product = $unified_settings['order_default_discount_product'] ?? '';
		$order_map_discount_to_product_line = ( $unified_settings['order_map_discount_to_product_line'] ?? 'no' ) === 'yes';
		$order_default_shipping_product = $unified_settings['order_default_shipping_product'] ?? '';
		$order_map_to_single_customer = ( $unified_settings['order_map_to_single_customer'] ?? 'no' ) === 'yes';
		$order_single_customer_type = $unified_settings['order_single_customer_type'] ?? 'guest_only';
		$order_single_customer_email = $unified_settings['order_single_customer_email'] ?? '';
		$order_map_customer_by_tag = ( $unified_settings['order_map_customer_by_tag'] ?? 'no' ) === 'yes';
		$order_tag_customer_mappings = $unified_settings['order_tag_customer_mappings'] ?? array();
		if ( ! is_array( $order_tag_customer_mappings ) ) {
			$order_tag_customer_mappings = array();
		}
		$order_default_warehouse = $unified_settings['order_default_warehouse'] ?? '';
		$order_sales_team = $unified_settings['order_sales_team'] ?? '';
		$order_status_mapping = $unified_settings['order_status_mapping'] ?? array(
			'draft' => 'pending',
			'sent' => 'pending',
			'sale' => 'processing',
			'done' => 'completed',
			'cancel' => 'cancelled',
		);
		
		// Get WooCommerce order statuses for dropdown
		$wc_order_statuses = wc_get_order_statuses();

		// Get warehouses for dropdown
		$selected_company = absint( $unified_settings['company'] ?? 0 );
		$warehouse_options = $selected_company ? $this->get_cached_warehouse_options( $selected_company ) : array();

		// Get progress.
		$is_running = get_option( 'erp7sync_order_export_running', false );
		$total = (int) get_option( 'erp7sync_order_export_count', 0 );
		$remaining = (int) get_option( 'erp7sync_order_export_remaining', 0 );
		$completed = $total - $remaining;
		$progress = $total > 0 ? round( ( $completed / $total ) * 100 ) : 0;
		$last_sync = get_option( 'erp7sync_order_export_completed_at', '' );
		
		// If export is marked running but nothing remains, consider it completed.
		if ( $is_running && $total > 0 && $remaining <= 0 ) {
			update_option( 'erp7sync_order_export_running', false );
			if ( empty( $last_sync ) ) {
				update_option( 'erp7sync_order_export_completed_at', current_time( 'mysql' ) );
			}
			$is_running = false;
		}
		
		// Clear export status if it's been completed for more than 5 minutes (to avoid stale progress display)
		if ( ! $is_running && $last_sync ) {
			$last_sync_time = strtotime( $last_sync );
			$current_time = current_time( 'timestamp' );
			if ( ( $current_time - $last_sync_time ) > 300 ) { // 5 minutes
				// Clear stale export status
				delete_option( 'erp7sync_order_export_count' );
				delete_option( 'erp7sync_order_export_remaining' );
				$total = 0;
				$completed = 0;
				$progress = 0;
			}
		}

		// Queue Management: hidden for now; set to true to show when order export/queue has activity (see JS show/hide logic).
		$queue_management_section_enabled = false;
		$queue_management_visible = $queue_management_section_enabled && ( $is_running || ( class_exists( 'ERP7Sync_Queue' ) && ERP7Sync_Queue::size( 'orders' ) > 0 ) );

		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=wc-odoo-settings&tab=orders' ) ); ?>">
		<?php wp_nonce_field( 'erp7sync_order_settings', 'erp7sync_order_settings_nonce' ); ?>
			
			<!-- Queue Management Section (hidden when $queue_management_section_enabled is false; re-enable for future use) -->
			<div id="wc-odoo-queue-management-wrap" data-queue-section-enabled="<?php echo $queue_management_section_enabled ? '1' : '0'; ?>" style="margin: 20px 0; <?php echo $queue_management_visible ? '' : 'display: none;'; ?>">
			<div class="wc-odoo-settings-section" style="padding: 20px; background: linear-gradient(135deg, #f5f5f5 0%, #ffffff 100%); border: 2px solid #646970; border-left: 5px solid #646970; border-radius: 4px; box-shadow: 0 2px 4px rgba(100, 105, 112, 0.1);">
				<div style="display: flex; align-items: center; gap: 10px; margin-bottom: 12px;">
					<span class="dashicons dashicons-list-view" style="font-size: 24px; color: #646970; width: 24px; height: 24px;"></span>
					<h2 style="margin: 0; color: #646970;"><?php esc_html_e( 'Queue Management', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h2>
				</div>
				<p style="margin: 0 0 15px 0; color: #666;"><?php esc_html_e( 'Manage and monitor the queue system. Process jobs manually or view batch progress.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
				
				<div style="display: flex; gap: 10px; margin-bottom: 20px;">
					<button type="button" id="wc-odoo-run-queue-now-btn" class="button button-primary">
						<span class="dashicons dashicons-controls-play" style="margin-right: 5px; vertical-align: middle;"></span>
						<?php esc_html_e( 'Run Queue Now', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</button>
					<button type="button" id="wc-odoo-clear-all-queues-btn" class="button button-secondary" style="background-color: #dc3232; color: #fff; border-color: #dc3232;">
						<span class="dashicons dashicons-dismiss" aria-hidden="true"></span>
						<?php esc_html_e( 'Clear All Queues', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</button>
				</div>
				
				<div id="wc-odoo-queue-status" style="margin-top: 15px; padding: 10px; background: #f9f9f9; border-radius: 4px; display: none;">
					<p id="wc-odoo-queue-status-message" style="margin: 0;"></p>
				</div>
				
				<!-- Unified Queue Monitoring (Orders tab: only orders queue; product import is not shown here) -->
				<div id="wc-odoo-unified-queue-monitor" data-queue-filter="orders" style="margin-top: 20px; padding: 15px; background: #f9f9f9; border: 1px solid #ddd; border-radius: 4px;">
					<h3 style="margin: 0 0 15px 0;"><?php esc_html_e( 'Queue Status & Batch Progress', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h3>
					
					<!-- Process ID -->
					<div id="wc-odoo-queue-process-id" style="margin-bottom: 15px; padding: 10px; background: #fff; border: 1px solid #ddd; border-radius: 4px; display: none;">
						<strong style="display: block; color: #666; font-size: 12px; margin-bottom: 5px;"><?php esc_html_e( 'Process ID', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>:</strong>
						<span id="wc-odoo-process-id-value" style="font-family: monospace; font-size: 13px; color: #2271b1; cursor: pointer; user-select: all;" title="<?php esc_attr_e( 'Click to copy', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>"></span>
						<button type="button" class="button button-small" id="wc-odoo-copy-process-id" style="margin-left: 10px; font-size: 11px; padding: 2px 8px; height: auto; line-height: 1.5;"><?php esc_html_e( 'Copy', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></button>
					</div>
					
					<!-- Summary Metrics -->
					<div id="wc-odoo-queue-summary" style="margin-bottom: 15px;">
						<div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px; margin-bottom: 15px;">
							<div style="padding: 10px; background: #fff; border: 1px solid #ddd; border-radius: 4px;">
								<strong style="display: block; color: #666; font-size: 12px; margin-bottom: 5px;"><?php esc_html_e( 'Pending Jobs', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
								<span id="wc-odoo-queue-pending" style="font-size: 24px; font-weight: bold; color: #2271b1;">0</span>
							</div>
							<div style="padding: 10px; background: #fff; border: 1px solid #ddd; border-radius: 4px;">
								<strong style="display: block; color: #666; font-size: 12px; margin-bottom: 5px;"><?php esc_html_e( 'Active Batches', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
								<span id="wc-odoo-queue-active-batches" style="font-size: 24px; font-weight: bold; color: #46b450;">0</span>
							</div>
							<div style="padding: 10px; background: #fff; border: 1px solid #ddd; border-radius: 4px;">
								<strong style="display: block; color: #666; font-size: 12px; margin-bottom: 5px;"><?php esc_html_e( 'Completed Jobs', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
								<span id="wc-odoo-queue-completed" style="font-size: 24px; font-weight: bold; color: #46b450;">0</span>
							</div>
							<div style="padding: 10px; background: #fff; border: 1px solid #ddd; border-radius: 4px;">
								<strong style="display: block; color: #666; font-size: 12px; margin-bottom: 5px;"><?php esc_html_e( 'Failed Jobs', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
								<span id="wc-odoo-queue-failed" style="font-size: 24px; font-weight: bold; color: #d63638;">0</span>
							</div>
						</div>
						
						<!-- Overall Progress Bar -->
						<div id="wc-odoo-overall-progress" style="margin-top: 15px; padding: 10px; background: #fff; border: 1px solid #ddd; border-radius: 4px; display: none;">
							<div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
								<strong style="color: #666; font-size: 12px;"><?php esc_html_e( 'Overall Progress', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
								<span id="wc-odoo-overall-progress-text" style="font-size: 12px; font-weight: bold; color: #2271b1;">0%</span>
							</div>
							<div style="background: #f0f0f0; border-radius: 4px; padding: 2px; height: 20px; position: relative;">
								<div id="wc-odoo-overall-progress-bar" style="background: linear-gradient(90deg, #2271b1 0%, #46b450 100%); height: 100%; border-radius: 2px; width: 0%; transition: width 0.3s ease; display: flex; align-items: center; justify-content: center;">
									<span id="wc-odoo-overall-progress-inner-text" style="font-size: 11px; font-weight: bold; color: #fff; text-shadow: 0 1px 2px rgba(0,0,0,0.2);"></span>
								</div>
							</div>
							<div id="wc-odoo-overall-progress-details" style="margin-top: 5px; font-size: 11px; color: #666;">
								<span id="wc-odoo-overall-progress-completed">0</span> / <span id="wc-odoo-overall-progress-total">0</span> <?php esc_html_e( 'jobs processed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</div>
						</div>
					</div>
					
					<!-- Batch Progress Table -->
					<div style="margin-top: 15px;">
						<h4 style="margin: 0 0 10px 0; font-size: 14px;"><?php esc_html_e( 'Batch Details', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h4>
						<div style="overflow-x: auto; overflow-y: auto; max-height: 500px; border: 1px solid #ccd0d4; border-radius: 4px;">
							<table class="wp-list-table widefat fixed striped" id="wc-odoo-batches-table" style="margin: 0;">
								<thead>
									<tr>
										<th style="width: 200px;"><?php esc_html_e( 'Batch ID', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
										<th style="width: 100px;"><?php esc_html_e( 'Queue', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
										<th style="width: 80px;"><?php esc_html_e( 'Total', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
										<th style="width: 80px;"><?php esc_html_e( 'Pending', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
										<th style="width: 80px;"><?php esc_html_e( 'Completed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
										<th style="width: 80px;"><?php esc_html_e( 'Failed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
										<th style="width: 150px;"><?php esc_html_e( 'Progress', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
										<th style="width: 120px;"><?php esc_html_e( 'Status', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
										<th style="width: 150px;"><?php esc_html_e( 'Created', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
									</tr>
								</thead>
								<tbody id="wc-odoo-batches-tbody">
									<tr>
										<td colspan="8" style="text-align: center; padding: 20px;">
											<span class="spinner is-active" style="float: none; margin: 0;"></span>
											<?php esc_html_e( 'Loading batch data...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
										</td>
									</tr>
								</tbody>
							</table>
						</div>
					</div>
					
					<p style="margin: 10px 0 0 0; font-size: 12px; color: #666;">
						<?php esc_html_e( 'Queue status updates automatically every 5 seconds.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</p>
				</div>
			</div>
			</div>

			<!-- Two-Column Layout for Order Import/Export Settings -->
			<div style="display: flex; gap: 20px; margin: 30px 0; flex-wrap: wrap;">
				
				<!-- Left Column: WooCommerce → Odoo (Export) -->
				<div style="flex: 1; min-width: 400px; padding: 25px; background: #ffffff; border: 2px solid #46b450; border-radius: 12px; box-shadow: 0 4px 6px rgba(70, 180, 80, 0.1);">
					<div style="display: flex; align-items: center; gap: 10px; margin-bottom: 15px; padding-bottom: 15px; border-bottom: 2px solid #f0f0f0;">
						<span class="dashicons dashicons-upload" style="font-size: 28px; color: #46b450; width: 28px; height: 28px;"></span>
						<h2 style="margin: 0; color: #46b450; font-size: 20px;"><?php esc_html_e( 'WooCommerce → Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h2>
					</div>
					<div style="display: flex; align-items: center; gap: 8px; margin: 0 0 20px 0; padding: 10px; background: rgba(70, 180, 80, 0.08); border-radius: 6px; font-size: 13px;">
						<span style="color: #333; font-weight: 600;"><?php esc_html_e( 'WooCommerce', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
						<span class="dashicons dashicons-arrow-right-alt" style="font-size: 20px; color: #46b450;"></span>
						<span style="color: #333; font-weight: 600;"><?php esc_html_e( 'Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
					</div>
					<!-- Master setting: Enable WooCommerce → Odoo -->
					<table class="form-table" style="margin-bottom: 20px;">
						<tr>
							<th scope="row" style="padding-left: 0;">
								<label for="erp7sync_order_wc_to_odoo_enabled"><?php esc_html_e( 'Enable WooCommerce → Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
							</th>
							<td style="padding-left: 0;">
								<label style="display: inline-flex; align-items: center; gap: 8px;">
									<input type="checkbox" id="erp7sync_order_wc_to_odoo_enabled" name="erp7sync_order_wc_to_odoo_enabled" value="1" <?php checked( $order_wc_to_odoo_enabled ); ?>>
									<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Master switch: allow order export and sync from WooCommerce to Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
								</label>
							</td>
						</tr>
					</table>
					<div id="wc-odoo-wc-to-odoo-content" class="wc-odoo-wc-to-odoo-content" style="<?php echo $order_wc_to_odoo_enabled ? '' : 'opacity: 0.6; pointer-events: none;'; ?>">
					<p class="description" style="color: #666; margin-bottom: 25px; line-height: 1.6;"><?php esc_html_e( 'Configure order export from WooCommerce to Odoo, including invoice handling, payment reconciliation, refunds, and advanced settings.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
				
				<!-- Manual Export Button -->
				<div style="margin-bottom: 30px; padding: 15px; background: rgba(70, 180, 80, 0.05); border-radius: 4px;">
					<h3 style="margin: 0 0 10px 0; font-size: 16px;"><?php esc_html_e( 'Manual Export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h3>
					<p style="margin: 0 0 15px 0; color: #666; font-size: 13px;"><?php esc_html_e( 'Start a manual order export to Odoo. This will process all unsynced orders in real-time.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
					<button type="button" id="wc-odoo-export-orders-btn" class="button button-primary" style="background-color: #46b450; border-color: #46b450;" <?php echo $is_running ? 'disabled' : ''; ?>>
						<span class="dashicons dashicons-upload" aria-hidden="true"></span>
						<?php echo $is_running ? esc_html__( 'Export Running...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) : esc_html__( 'Start Export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</button>
					<button type="button" id="wc-odoo-stop-order-export-btn" class="button" style="background-color: #dc3232; border-color: #dc3232; color: #fff; margin-left: 8px; <?php echo $is_running ? '' : 'display: none;'; ?>">
						<span class="dashicons dashicons-dismiss" aria-hidden="true"></span>
						<?php esc_html_e( 'Stop Export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</button>
					
					<?php if ( $is_running ) : ?>
						<div id="wc-odoo-order-export-progress" style="margin-top: 20px; padding: 15px; background: rgba(70, 180, 80, 0.05); border-radius: 4px; border: 1px solid rgba(70, 180, 80, 0.2);">
							<h3 style="color: #46b450; margin-top: 0;"><?php esc_html_e( 'Export Progress', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h3>
							<div style="background: #f0f0f0; border-radius: 4px; padding: 2px; margin: 10px 0;">
								<div style="background: linear-gradient(90deg, #46b450 0%, #2271b1 100%); height: 24px; border-radius: 2px; width: <?php echo esc_attr( $progress ); ?>%; transition: width 0.3s;"></div>
							</div>
							<p>
								<strong><?php esc_html_e( 'Status:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
								<span id="wc-odoo-order-export-status">
									<?php echo $is_running ? esc_html__( 'Running', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) : esc_html__( 'Completed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
								</span>
							</p>
							<p>
								<strong><?php esc_html_e( 'Progress:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
								<span id="wc-odoo-order-export-count"><?php echo esc_html( $completed ); ?></span> / 
								<span id="wc-odoo-order-export-total"><?php echo esc_html( $total ); ?></span>
								(<?php echo esc_html( $progress ); ?>%)
							</p>
							<?php if ( $last_sync ) : ?>
							<p>
								<strong><?php esc_html_e( 'Last Completed:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
								<?php echo esc_html( $last_sync ); ?>
							</p>
							<?php endif; ?>
						</div>
					<?php endif; ?>
				</div>
				
				<!-- Export Settings -->
				<table class="form-table">
					<tr>
						<th scope="row">
							<label for="erp7sync_order_sync_enabled"><?php esc_html_e( 'Enable Order Sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_order_sync_enabled" name="erp7sync_order_sync_enabled" value="1" <?php checked( $order_sync_enabled ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Automatically export orders from WooCommerce to Odoo as sales orders/quotations in real-time (via webhooks) or scheduled cron jobs', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_order_export_on_checkout"><?php esc_html_e( 'Export on Checkout', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_order_export_on_checkout" name="erp7sync_order_export_on_checkout" value="1" <?php checked( $export_on_checkout ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Automatically export orders to Odoo when customers complete checkout', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_order_use_wc_order_number"><?php esc_html_e( 'Set Odoo Order Number Same as WooCommerce Order Number', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_order_use_wc_order_number" name="erp7sync_order_use_wc_order_number" value="1" <?php checked( $order_use_wc_order_number ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Use the exact WooCommerce order number in Odoo (instead of Odoo\'s sequence)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
							<div id="erp7sync_order_number_prefix_suffix" style="margin-top: 10px; <?php echo $order_use_wc_order_number ? '' : 'display: none;'; ?>">
								<p>
									<label for="erp7sync_order_wc_number_prefix" style="display: block; margin-bottom: 5px;">
										<?php esc_html_e( 'Prefix (optional):', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
									</label>
									<input type="text" id="erp7sync_order_wc_number_prefix" name="erp7sync_order_wc_number_prefix" value="<?php echo esc_attr( $order_wc_number_prefix ); ?>" class="regular-text" placeholder="WC-">
									<p class="description"><?php esc_html_e( 'Add a prefix to WooCommerce order numbers (e.g., "WC-")', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
								</p>
								<p>
									<label for="erp7sync_order_wc_number_suffix" style="display: block; margin-bottom: 5px;">
										<?php esc_html_e( 'Suffix (optional):', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
									</label>
									<input type="text" id="erp7sync_order_wc_number_suffix" name="erp7sync_order_wc_number_suffix" value="<?php echo esc_attr( $order_wc_number_suffix ); ?>" class="regular-text" placeholder="-WC">
									<p class="description"><?php esc_html_e( 'Add a suffix to WooCommerce order numbers (e.g., "-WC")', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
								</p>
							</div>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_order_export_invoice"><?php esc_html_e( 'Export Invoice', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_order_export_invoice" name="erp7sync_order_export_invoice" value="1" <?php checked( $order_export_invoice ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Automatically create and export invoices in Odoo for imported WooCommerce orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
							<div id="erp7sync_order_invoice_create_for_options" style="margin-top: 10px; <?php echo $order_export_invoice ? '' : 'display: none;'; ?>">
								<?php
								$order_statuses = wc_get_order_statuses();
								?>
								<fieldset>
									<legend class="screen-reader-text"><?php esc_html_e( 'Create Invoice For Order Statuses', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></legend>
									<div style="max-height: 200px; overflow-y: auto; border: 1px solid #ddd; padding: 10px; background: #fff;">
										<?php foreach ( $order_statuses as $status_key => $status_label ) : ?>
											<label style="display: block; margin: 5px 0;">
												<input type="checkbox" name="erp7sync_order_invoice_create_for[]" value="<?php echo esc_attr( $status_key ); ?>" <?php checked( in_array( $status_key, $order_invoice_create_for, true ) ); ?>>
												<?php echo esc_html( $status_label ); ?>
											</label>
										<?php endforeach; ?>
									</div>
									<p class="description" style="margin-top: 10px;">
										<?php esc_html_e( 'Select which WooCommerce order statuses should trigger invoice creation in Odoo. Invoices will only be created for orders with the selected statuses.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
									</p>
								</fieldset>
							</div>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_order_mark_invoice_paid"><?php esc_html_e( 'Mark Invoice as Paid / In Payment', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_order_mark_invoice_paid" name="erp7sync_order_mark_invoice_paid" value="1" <?php checked( $order_mark_invoice_paid ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Auto-register payment or mark invoice as paid upon import. Enable payment registration to auto-reconcile; supports mapping WooCommerce payment gateways to Odoo journals', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
							<div id="erp7sync_order_invoice_paid_for_options" style="margin-top: 10px; <?php echo $order_mark_invoice_paid ? '' : 'display: none;'; ?>">
								<?php
								$order_statuses = wc_get_order_statuses();
								?>
								<div style="margin-bottom: 20px;">
									<label style="display: block; font-weight: 600; margin-bottom: 8px;">
										<?php esc_html_e( 'Mark Invoice as Paid on Odoo for these statuses:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
									</label>
									<div style="max-height: 150px; overflow-y: auto; border: 1px solid #ddd; padding: 10px; background: #fff;">
										<?php foreach ( $order_statuses as $status_key => $status_label ) : ?>
											<label style="display: block; margin: 5px 0;">
												<input type="checkbox" name="erp7sync_order_invoice_paid_for_statuses[]" value="<?php echo esc_attr( $status_key ); ?>" <?php checked( in_array( $status_key, $order_invoice_paid_for_statuses, true ) ); ?>>
												<?php echo esc_html( $status_label ); ?>
											</label>
										<?php endforeach; ?>
									</div>
									<p class="description" style="margin-top: 5px;">
										<?php esc_html_e( 'Select which WooCommerce order statuses should trigger marking invoices as paid in Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
									</p>
								</div>
								<div>
									<label style="display: block; font-weight: 600; margin-bottom: 8px;">
										<?php esc_html_e( 'Mark Invoice as In Payment on Odoo for these statuses:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
									</label>
									<div style="max-height: 150px; overflow-y: auto; border: 1px solid #ddd; padding: 10px; background: #fff;">
										<?php foreach ( $order_statuses as $status_key => $status_label ) : ?>
											<label style="display: block; margin: 5px 0;">
												<input type="checkbox" name="erp7sync_order_invoice_in_payment_for_statuses[]" value="<?php echo esc_attr( $status_key ); ?>" <?php checked( in_array( $status_key, $order_invoice_in_payment_for_statuses, true ) ); ?>>
												<?php echo esc_html( $status_label ); ?>
											</label>
										<?php endforeach; ?>
									</div>
									<p class="description" style="margin-top: 5px;">
										<?php esc_html_e( 'Select which WooCommerce order statuses should trigger marking invoices as in payment in Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
									</p>
								</div>
							</div>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_order_auto_register_payment"><?php esc_html_e( 'Auto-Register Payment', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_order_auto_register_payment" name="erp7sync_order_auto_register_payment" value="1" <?php checked( $order_auto_register_payment ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Automatically register payment for all invoices upon creation (regardless of order status). This will create payment records and reconcile invoices in Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_order_refund_sync_enabled"><?php esc_html_e( 'Enable Refund Order Sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_order_refund_sync_enabled" name="erp7sync_order_refund_sync_enabled" value="1" <?php checked( $order_refund_sync_enabled ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Sync refunds/credit notes from WooCommerce to Odoo (and optionally back). Supports partial/full refunds with automatic credit note creation', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
							<div id="erp7sync_order_refund_options" style="margin-top: 15px; <?php echo $order_refund_sync_enabled ? '' : 'display: none;'; ?>">
								<label style="display: block; margin-bottom: 10px;">
									<input type="checkbox" id="erp7sync_order_refund_auto_post" name="erp7sync_order_refund_auto_post" value="1" <?php checked( $order_refund_auto_post ); ?>>
									<span class="description" style="display: inline; margin-left: 5px;"><?php esc_html_e( 'Automatically post credit notes after creation (change from draft to posted)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
								</label>
								<label style="display: block;">
									<input type="checkbox" id="erp7sync_order_refund_auto_reconcile" name="erp7sync_order_refund_auto_reconcile" value="1" <?php checked( $order_refund_auto_reconcile ); ?>>
									<span class="description" style="display: inline; margin-left: 5px;"><?php esc_html_e( 'Automatically reconcile credit notes with original invoices (requires additional implementation)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
								</label>
							</div>
						</td>
					</tr>
				</table>
				
				<!-- Advanced Export Settings -->
				<div style="margin-top: 30px; padding-top: 30px; border-top: 2px solid rgba(70, 180, 80, 0.15);">
					<h3 style="margin: 0 0 15px 0; font-size: 18px; color: #46b450; font-weight: 600;"><?php esc_html_e( 'Advanced Export Settings', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h3>
					<table class="form-table">

			<?php
			/*
			// Workflow Automation Section - Commented out for now
			<!-- Workflow Automation Section -->
			<div class="wc-odoo-settings-section" style="margin: 20px 0; padding: 20px; background: #fff; border: 1px solid #ccd0d4; border-radius: 4px;">
				<h2 style="margin-top: 0;"><?php esc_html_e( 'Workflow Automation for Imported Orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Automate actions after order import to streamline your workflow.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
				
				<table class="form-table">
					<tr>
						<th scope="row">
							<label for="erp7sync_order_auto_validate"><?php esc_html_e( 'Auto-Validate/Confirm Order', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_order_auto_validate" name="erp7sync_order_auto_validate" value="1" <?php checked( $order_auto_validate ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Automatically validate/confirm orders in Odoo after import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_order_auto_register_payment"><?php esc_html_e( 'Auto-Register Payment', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_order_auto_register_payment" name="erp7sync_order_auto_register_payment" value="1" <?php checked( $order_auto_register_payment ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Automatically register payment for imported orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_order_auto_confirm_shipment"><?php esc_html_e( 'Auto-Confirm Shipment/Delivery', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_order_auto_confirm_shipment" name="erp7sync_order_auto_confirm_shipment" value="1" <?php checked( $order_auto_confirm_shipment ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Automatically confirm shipment/delivery for imported orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_order_force_invoice_date_to_order_date"><?php esc_html_e( 'Force Invoice Date to Order Date', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_order_force_invoice_date_to_order_date" name="erp7sync_order_force_invoice_date_to_order_date" value="1" <?php checked( $order_force_invoice_date_to_order_date ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Set invoice date to match the order date instead of the creation date', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
						</td>
					</tr>
				</table>
			</div>
			*/
			?>
					<tr>
						<th scope="row">
							<label for="erp7sync_order_creation_state"><?php esc_html_e( 'Odoo Order Creation State', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<select id="erp7sync_order_creation_state" name="erp7sync_order_creation_state" class="regular-text">
								<option value="quotation" <?php selected( $order_creation_state, 'quotation' ); ?>><?php esc_html_e( 'Quotation', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
								<option value="sale" <?php selected( $order_creation_state, 'sale' ); ?>><?php esc_html_e( 'Confirmed (Sale Order)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'Create orders as "Quotation" or "Confirmed (Sale Order)" when exporting from WooCommerce to Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_order_sync_by_status"><?php esc_html_e( 'Sync Orders By Status', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<select id="erp7sync_order_sync_by_status" name="erp7sync_order_sync_by_status" class="regular-text">
								<option value="all" <?php selected( $order_sync_by_status, 'all' ); ?>><?php esc_html_e( 'All Orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
								<option value="paid" <?php selected( $order_sync_by_status, 'paid' ); ?>><?php esc_html_e( 'Paid Orders Only', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
								<option value="processing" <?php selected( $order_sync_by_status, 'processing' ); ?>><?php esc_html_e( 'Processing Orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
								<option value="completed" <?php selected( $order_sync_by_status, 'completed' ); ?>><?php esc_html_e( 'Completed Orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'Export orders based on their WooCommerce status', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_order_sync_tax_included"><?php esc_html_e( 'Sync Tax-Included Price', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_order_sync_tax_included" name="erp7sync_order_sync_tax_included" value="1" <?php checked( $order_sync_tax_included ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Import prices as tax-inclusive (from WooCommerce) or use Odoo\'s tax configuration', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_order_sync_payment_method_as_line"><?php esc_html_e( 'Sync Payment Method as Line Item', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_order_sync_payment_method_as_line" name="erp7sync_order_sync_payment_method_as_line" value="1" <?php checked( $order_sync_payment_method_as_line ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Add payment fees/gateways as separate order lines if applicable', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_order_default_discount_product"><?php esc_html_e( 'Default Discount Product Mapping', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<input type="text" id="erp7sync_order_default_discount_product" name="erp7sync_order_default_discount_product" value="<?php echo esc_attr( $order_default_discount_product ); ?>" class="regular-text" placeholder="DISC-001">
							<p class="description"><?php esc_html_e( 'Map WooCommerce discounts/coupons to a specific Odoo product for line item tracking (e.g., "DISC-001")', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_order_map_discount_to_product_line"><?php esc_html_e( 'Map Discount to Product Line Item', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_order_map_discount_to_product_line" name="erp7sync_order_map_discount_to_product_line" value="1" <?php checked( $order_map_discount_to_product_line ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Apply discounts directly to product lines or as separate lines', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_order_default_shipping_product"><?php esc_html_e( 'Default Shipping Product Mapping', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<input type="text" id="erp7sync_order_default_shipping_product" name="erp7sync_order_default_shipping_product" value="<?php echo esc_attr( $order_default_shipping_product ); ?>" class="regular-text" placeholder="SHIP-001">
							<p class="description"><?php esc_html_e( 'Map WooCommerce shipping costs to a dedicated Odoo product (e.g., "SHIP-001")', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_order_map_to_single_customer">
								<?php esc_html_e( 'Map Orders to Single Odoo Customer', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
								<span class="woocommerce-help-tip" data-tip="<?php esc_attr_e( 'Map orders to a single Odoo customer account instead of creating individual customer records', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>"></span>
							</label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px; margin-bottom: 10px;">
								<input type="checkbox" id="erp7sync_order_map_to_single_customer" name="erp7sync_order_map_to_single_customer" value="1" <?php checked( $order_map_to_single_customer ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Enable mapping orders to a single Odoo customer', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
							<div id="erp7sync_order_single_customer_options" style="margin-top: 15px; <?php echo $order_map_to_single_customer ? '' : 'display: none;'; ?>">
								<p style="margin: 10px 0 8px 0;">
									<label style="display: block; margin-bottom: 8px;">
										<input type="radio" name="erp7sync_order_single_customer_type" value="guest_only" <?php checked( $order_single_customer_type, 'guest_only' ); ?>>
										<?php esc_html_e( 'Map Guest Orders Only', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
									</label>
									<label style="display: block;">
										<input type="radio" name="erp7sync_order_single_customer_type" value="all" <?php checked( $order_single_customer_type, 'all' ); ?>>
										<?php esc_html_e( 'Map All Orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
									</label>
								</p>
								<p style="margin: 10px 0;">
									<label for="erp7sync_order_single_customer_email" style="display: block; margin-bottom: 5px;">
										<?php esc_html_e( 'Odoo Customer Email', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
									</label>
									<input type="email" id="erp7sync_order_single_customer_email" name="erp7sync_order_single_customer_email" value="<?php echo esc_attr( $order_single_customer_email ); ?>" class="regular-text" placeholder="<?php esc_attr_e( 'Enter customer email', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>">
									<p class="description"><?php esc_html_e( 'The email address of the Odoo customer to map orders to', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
								</p>
							</div>
						</td>
					</tr>
					<?php
					// COMMENTED OUT - Map Default Customer Based on Order Tag setting
					if ( false ) : // This condition is always false, so the code below will never execute
					?>
					<tr>
						<th scope="row">
							<label for="erp7sync_order_map_customer_by_tag">
								<?php esc_html_e( 'Map Default Customer Based on Order Tag', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
								<span class="woocommerce-help-tip" data-tip="<?php esc_attr_e( 'Map orders to different Odoo customers based on WooCommerce order tags', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>"></span>
							</label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px; margin-bottom: 10px;">
								<input type="checkbox" id="erp7sync_order_map_customer_by_tag" name="erp7sync_order_map_customer_by_tag" value="1" <?php checked( $order_map_customer_by_tag ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Enable customer mapping based on order tags', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
							<div id="erp7sync_order_tag_customer_mappings" style="margin-top: 15px; <?php echo $order_map_customer_by_tag ? '' : 'display: none;'; ?>">
								<table class="widefat" style="max-width: 600px; margin-top: 10px;">
									<thead>
										<tr>
											<th style="width: 40%;"><?php esc_html_e( 'Order Tag', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
											<th style="width: 50%;"><?php esc_html_e( 'Customer Email', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
											<th style="width: 10%;"><?php esc_html_e( 'Action', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
										</tr>
									</thead>
									<tbody id="erp7sync_tag_customer_mappings_tbody">
										<?php if ( ! empty( $order_tag_customer_mappings ) && is_array( $order_tag_customer_mappings ) ) : ?>
											<?php foreach ( $order_tag_customer_mappings as $index => $mapping ) : ?>
												<tr class="wc-odoo-tag-mapping-row">
													<td>
														<input type="text" name="erp7sync_order_tag_customer_mappings[<?php echo esc_attr( $index ); ?>][tag]" value="<?php echo esc_attr( $mapping['tag'] ?? '' ); ?>" class="regular-text" placeholder="<?php esc_attr_e( 'Enter order tag', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>">
													</td>
													<td>
														<input type="email" name="erp7sync_order_tag_customer_mappings[<?php echo esc_attr( $index ); ?>][email]" value="<?php echo esc_attr( $mapping['email'] ?? '' ); ?>" class="regular-text" placeholder="<?php esc_attr_e( 'Enter customer email', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>">
													</td>
													<td>
														<button type="button" class="button wc-odoo-remove-tag-mapping" style="color: #a00;">
															<span class="dashicons dashicons-trash"></span>
														</button>
						</td>
					</tr>
											<?php endforeach; ?>
										<?php endif; ?>
									</tbody>
								</table>
								<button type="button" id="erp7sync_add_tag_mapping" class="button" style="margin-top: 10px;">
									<span class="dashicons dashicons-plus-alt" style="vertical-align: middle;"></span>
									<?php esc_html_e( 'Add', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
								</button>
								<p class="description" style="margin-top: 10px;"><?php esc_html_e( 'Add mappings to assign orders with specific tags to corresponding Odoo customer emails', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
							</div>
						</td>
					</tr>
					<?php endif; // End of commented out section ?>
					<tr>
						<th scope="row">
							<label for="erp7sync_order_default_warehouse"><?php esc_html_e( 'Default Warehouse to Sync Order Delivery', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<select id="erp7sync_order_default_warehouse" name="erp7sync_order_default_warehouse" class="regular-text">
								<option value=""><?php esc_html_e( 'Select a warehouse...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
								<?php foreach ( $warehouse_options as $warehouse_id => $label ) : ?>
									<option value="<?php echo esc_attr( $warehouse_id ); ?>" <?php selected( $order_default_warehouse, $warehouse_id ); ?>>
										<?php echo esc_html( $label ); ?>
									</option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Select default Odoo warehouse/location for fulfilling WooCommerce orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_order_sales_team"><?php esc_html_e( 'Sales Team Mapping', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<input type="text" id="erp7sync_order_sales_team" name="erp7sync_order_sales_team" value="<?php echo esc_attr( $order_sales_team ); ?>" class="regular-text" placeholder="WooCommerce Sales Team">
							<p class="description"><?php esc_html_e( 'Assign imported orders to a specific Odoo sales team (e.g., "WooCommerce Sales Team")', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
					</table>
					</div><!-- #wc-odoo-wc-to-odoo-content -->
				</div>
				</div>
				
				<!-- Right Column: Odoo → WooCommerce (Import) -->
				<div style="flex: 1; min-width: 400px; padding: 25px; background: #ffffff; border: 2px solid #2271b1; border-radius: 12px; box-shadow: 0 4px 6px rgba(34, 113, 177, 0.1);">
					<div style="display: flex; align-items: center; gap: 10px; margin-bottom: 15px; padding-bottom: 15px; border-bottom: 2px solid #f0f0f0;">
						<span class="dashicons dashicons-download" style="font-size: 28px; color: #2271b1; width: 28px; height: 28px;"></span>
						<h2 style="margin: 0; color: #2271b1; font-size: 20px;"><?php esc_html_e( 'Odoo → WooCommerce', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h2>
					</div>
					<div style="display: flex; align-items: center; gap: 8px; margin: 0 0 20px 0; padding: 10px; background: rgba(34, 113, 177, 0.08); border-radius: 6px; font-size: 13px;">
						<span style="color: #333; font-weight: 600;"><?php esc_html_e( 'Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
						<span class="dashicons dashicons-arrow-right-alt" style="font-size: 20px; color: #2271b1;"></span>
						<span style="color: #333; font-weight: 600;"><?php esc_html_e( 'WooCommerce', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
					</div>
					<!-- Master setting: Enable Odoo → WooCommerce -->
					<table class="form-table" style="margin-bottom: 20px;">
						<tr>
							<th scope="row" style="padding-left: 0;">
								<label for="erp7sync_order_odoo_to_wc_enabled"><?php esc_html_e( 'Enable Odoo → WooCommerce', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
							</th>
							<td style="padding-left: 0;">
								<label style="display: inline-flex; align-items: center; gap: 8px;">
									<input type="checkbox" id="erp7sync_order_odoo_to_wc_enabled" name="erp7sync_order_odoo_to_wc_enabled" value="1" <?php checked( $order_odoo_to_wc_enabled ); ?>>
									<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Master switch: allow order import and status sync from Odoo to WooCommerce', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
								</label>
							</td>
						</tr>
					</table>
					<div id="wc-odoo-odoo-to-wc-content" class="wc-odoo-odoo-to-wc-content" style="<?php echo $order_odoo_to_wc_enabled ? '' : 'opacity: 0.6; pointer-events: none;'; ?>">
					<p class="description" style="color: #666; margin-bottom: 25px; line-height: 1.6;"><?php esc_html_e( 'Configure automatic import of orders from Odoo to WooCommerce on a scheduled basis. Only new orders since the last sync will be imported.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
					
					<!-- Manual Import Button -->
					<div style="margin-bottom: 30px; padding: 15px; background: rgba(34, 113, 177, 0.05); border-radius: 6px;">
						<h3 style="margin: 0 0 10px 0; font-size: 16px; color: #2271b1;"><?php esc_html_e( 'Manual Import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h3>
						<p style="margin: 0 0 15px 0; color: #666; font-size: 13px;"><?php esc_html_e( 'Import orders from Odoo to WooCommerce. The system will automatically create missing products if needed.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						<button type="button" id="wc-odoo-import-all-orders-btn" class="button button-primary" style="background-color: #2271b1; border-color: #2271b1;">
							<span class="dashicons dashicons-download" aria-hidden="true"></span>
							<?php esc_html_e( 'Import All Orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</button>
						<button type="button" id="wc-odoo-stop-order-import-btn" class="button" style="display: none; margin-left: 8px;">
							<span class="dashicons dashicons-no" aria-hidden="true"></span>
							<?php esc_html_e( 'Stop', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</button>
						<span id="wc-odoo-import-orders-message" style="margin-left: 10px; display: block; margin-top: 10px;"></span>
						<div id="wc-odoo-import-all-progress" style="display: none; margin-top: 15px;">
							<div style="background: #f0f0f0; border-radius: 4px; padding: 2px; margin: 10px 0;">
								<div id="wc-odoo-import-all-progress-bar" style="background: linear-gradient(90deg, #2271b1 0%, #46b450 100%); height: 24px; border-radius: 2px; width: 0%; transition: width 0.3s;"></div>
							</div>
							<p id="wc-odoo-import-all-status" style="margin: 5px 0;"></p>
						</div>
					</div>
					
					<!-- Import Settings -->
					<table class="form-table">
						<tr>
							<th scope="row">
								<label for="erp7sync_order_import_enabled"><?php esc_html_e( 'Enable Order Import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
							</th>
							<td>
								<label style="display: inline-flex; align-items: center; gap: 8px;">
									<input type="checkbox" id="erp7sync_order_import_enabled" name="erp7sync_order_import_enabled" value="1" <?php checked( $order_import_enabled ); ?>>
									<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Automatically import orders from Odoo to WooCommerce on a scheduled basis', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
								</label>
							</td>
						</tr>
						<tr class="wc-odoo-order-import-setting-row" style="<?php echo $order_import_enabled ? '' : 'display: none;'; ?>">
							<th scope="row">
								<label for="erp7sync_order_import_frequency"><?php esc_html_e( 'Import Frequency', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
							</th>
							<td>
								<select id="erp7sync_order_import_frequency" name="erp7sync_order_import_frequency" class="regular-text">
									<option value="every_5_minutes" <?php selected( $order_import_frequency, 'every_5_minutes' ); ?>><?php esc_html_e( 'Every 5 Minutes', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
									<option value="every_15_minutes" <?php selected( $order_import_frequency, 'every_15_minutes' ); ?>><?php esc_html_e( 'Every 15 Minutes', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
									<option value="hourly" <?php selected( $order_import_frequency, 'hourly' ); ?>><?php esc_html_e( 'Hourly', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
									<option value="twicedaily" <?php selected( $order_import_frequency, 'twicedaily' ); ?>><?php esc_html_e( 'Twice Daily', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
									<option value="daily" <?php selected( $order_import_frequency, 'daily' ); ?>><?php esc_html_e( 'Daily', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
									<option value="weekly" <?php selected( $order_import_frequency, 'weekly' ); ?>><?php esc_html_e( 'Weekly', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
								</select>
								<p class="description"><?php esc_html_e( 'How often to check for and import new orders from Odoo. Only orders created or modified after the last sync will be imported.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
							</td>
						</tr>
						<tr class="wc-odoo-order-import-setting-row" style="<?php echo $order_import_enabled ? '' : 'display: none;'; ?>">
							<th scope="row">
								<label for="erp7sync_order_import_batch_size"><?php esc_html_e( 'Batch Size', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
							</th>
							<td>
								<input type="number" id="erp7sync_order_import_batch_size" name="erp7sync_order_import_batch_size" 
									   value="<?php echo esc_attr( $order_import_batch_size ); ?>" 
									   min="1" max="100" step="1" class="small-text">
								<p class="description"><?php esc_html_e( 'Number of orders to process per cron run. Lower values reduce server load but take longer to import all orders. Recommended: 25-50 for large imports.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
							</td>
						</tr>
						<tr class="wc-odoo-order-import-setting-row" style="<?php echo $order_import_enabled ? '' : 'display: none;'; ?>">
							<th scope="row">
								<?php esc_html_e( 'Last Sync Information', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</th>
							<td>
								<?php
								$last_sync_date = get_option( 'erp7sync_order_import_last_sync_date', '' );
								$last_sync_order_id = get_option( 'erp7sync_order_import_last_sync_order_id', 0 );
								if ( ! empty( $last_sync_date ) ) {
									$last_sync_display = is_numeric( $last_sync_date )
										? gmdate( 'Y-m-d H:i:s', $last_sync_date )
										: $last_sync_date;
									?>
									<p>
										<strong><?php esc_html_e( 'Last Sync Date:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong> 
										<?php echo esc_html( $last_sync_display ); ?>
									</p>
									<?php if ( $last_sync_order_id > 0 ) : ?>
									<p>
										<strong><?php esc_html_e( 'Last Synced Order ID:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong> 
										<?php echo esc_html( $last_sync_order_id ); ?>
									</p>
									<?php endif; ?>
									<p class="description"><?php esc_html_e( 'Only orders created or modified after this date will be imported in the next cron run.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
									<?php
								} else {
									?>
									<p class="description" style="color: #d63638;">
										<?php esc_html_e( 'No sync has been performed yet. The first cron run will import orders from the last 7 days.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
									</p>
									<?php
								}
								?>
							</td>
						</tr>
						<?php
						// Check next scheduled cron
						$next_scheduled = wp_next_scheduled( 'erp7sync_import_orders' );
						if ( $next_scheduled ) {
							?>
							<tr class="wc-odoo-order-import-setting-row" style="<?php echo $order_import_enabled ? '' : 'display: none;'; ?>">
								<th scope="row">
									<?php esc_html_e( 'Next Scheduled Import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
								</th>
								<td>
									<p>
										<strong><?php esc_html_e( 'Next Run:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong> 
										<?php echo esc_html( date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $next_scheduled ) ); ?>
									</p>
									<p class="description"><?php esc_html_e( 'The cron job is scheduled and will run automatically.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
								</td>
							</tr>
							<?php
						}
						?>
						<tr>
							<th scope="row">
								<label for="erp7sync_order_status_sync_enabled"><?php esc_html_e( 'Sync Order Status from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
							</th>
							<td>
								<label style="display: inline-flex; align-items: center; gap: 8px;">
									<input type="checkbox" id="erp7sync_order_status_sync_enabled" name="erp7sync_order_status_sync_enabled" value="1" <?php checked( $order_status_sync_enabled ); ?>>
									<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Update WooCommerce order status (e.g., fulfillment, payment, cancel) from Odoo actions (hourly cron or real-time via webhooks)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
								</label>
								<div id="erp7sync_order_status_sync_options" style="margin-top: 15px; padding: 15px; background: #f9f9f9; border: 1px solid #ddd; border-radius: 4px; <?php echo $order_status_sync_enabled ? '' : 'display: none;'; ?>">
									<fieldset>
										<legend style="font-weight: 600; margin-bottom: 10px;"><?php esc_html_e( 'Sync Specific Statuses', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></legend>
										<p class="description" style="margin-bottom: 15px; color: #666;">
											<?php esc_html_e( 'Select which order status types should be synced from Odoo to WooCommerce. When enabled, the system will check Odoo order status and update WooCommerce accordingly.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
										</p>
										<label style="display: flex; align-items: center; gap: 8px; margin: 10px 0; padding: 8px; background: #fff; border-radius: 3px;">
											<input type="checkbox" name="erp7sync_order_status_sync_fulfillment" value="1" <?php checked( $order_status_sync_fulfillment ); ?>>
											<span>
												<strong><?php esc_html_e( 'Sync Order Fulfillment Status from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
												<br>
												<span style="color: #666; font-size: 12px;"><?php esc_html_e( 'Update WooCommerce order status when order is delivered/fulfilled in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
											</span>
										</label>
										<label style="display: flex; align-items: center; gap: 8px; margin: 10px 0; padding: 8px; background: #fff; border-radius: 3px;">
											<input type="checkbox" name="erp7sync_order_status_sync_cancel" value="1" <?php checked( $order_status_sync_cancel ); ?>>
											<span>
												<strong><?php esc_html_e( 'Sync Order Cancel Status from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
												<br>
												<span style="color: #666; font-size: 12px;"><?php esc_html_e( 'Update WooCommerce order status when order is cancelled in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
											</span>
										</label>
										<label style="display: flex; align-items: center; gap: 8px; margin: 10px 0; padding: 8px; background: #fff; border-radius: 3px;">
											<input type="checkbox" name="erp7sync_order_status_sync_payment" value="1" <?php checked( $order_status_sync_payment ); ?>>
											<span>
												<strong><?php esc_html_e( 'Sync Order Payment Status from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
												<br>
												<span style="color: #666; font-size: 12px;"><?php esc_html_e( 'Update WooCommerce order status based on payment status in Odoo invoices', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
											</span>
										</label>
									</fieldset>
								</div>
							</td>
						</tr>
						<tr>
							<th scope="row">
								<label><?php esc_html_e( 'Odoo Order Status to WooCommerce Status Mapping', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
							</th>
							<td>
								<p class="description" style="margin-bottom: 15px;"><?php esc_html_e( 'Map Odoo order states to WooCommerce order statuses when importing orders.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
								<div class="wc-odoo-status-mapping-wrap" style="max-width: 680px; width: 100%; overflow-x: auto; margin-top: 10px;">
								<table class="widefat wc-odoo-status-mapping-table" style="width: 100%; min-width: 520px; table-layout: fixed;">
									<colgroup>
										<col style="width: 35%;">
										<col style="width: 65%;">
									</colgroup>
									<thead>
										<tr>
											<th style="white-space: normal; word-break: break-word; text-align: center;"><?php esc_html_e( 'Odoo Order State', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
											<th style="white-space: normal; word-break: break-word; text-align: center;"><?php esc_html_e( 'WooCommerce Order Status', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
										</tr>
									</thead>
									<tbody>
										<?php
										// Common Odoo order states
										$odoo_states = array(
											'draft' => __( 'Draft / Quotation', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
											'sent' => __( 'Quotation Sent', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
											'sale' => __( 'Sales Order (Confirmed)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
											'done' => __( 'Locked / Delivered', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
											'cancel' => __( 'Cancelled', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
										);
										foreach ( $odoo_states as $odoo_state => $odoo_label ) :
											$mapped_status = isset( $order_status_mapping[ $odoo_state ] ) ? $order_status_mapping[ $odoo_state ] : '';
											?>
											<tr>
												<td>
													<strong><?php echo esc_html( $odoo_label ); ?></strong>
													<br>
													<small style="color: #666;">(<?php echo esc_html( $odoo_state ); ?>)</small>
												</td>
												<td>
													<select name="erp7sync_order_status_mapping[<?php echo esc_attr( $odoo_state ); ?>]" style="width: 100%; max-width: 100%; box-sizing: border-box;">
														<option value=""><?php esc_html_e( '-- Use Default (Pending) --', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
														<?php foreach ( $wc_order_statuses as $status_key => $status_label ) : ?>
															<option value="<?php echo esc_attr( $status_key ); ?>" <?php selected( $mapped_status, $status_key ); ?>>
																<?php echo esc_html( $status_label ); ?>
															</option>
														<?php endforeach; ?>
													</select>
												</td>
											</tr>
										<?php endforeach; ?>
									</tbody>
								</table>
								</div>
								<p class="description" style="margin-top: 10px;"><?php esc_html_e( 'When importing orders from Odoo, the order status will be set based on this mapping. If no mapping is set for an Odoo state, the order will default to "Pending payment".', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
							</td>
						</tr>
					</table>
					</div><!-- #wc-odoo-odoo-to-wc-content -->
				</div>
			</div>
			
			<div style="margin-top: 30px; padding-top: 20px; border-top: 1px solid #ddd; clear: both;">
				<?php submit_button( __( 'Save Settings', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>
			</div>
		</form>
		
		<?php ob_start(); ?>
		jQuery(document).ready(function($) {
			function erp7syncEscapeHtml(str) {
				var div = document.createElement('div');
				div.textContent = (str === null || str === undefined) ? '' : String(str);
				return div.innerHTML;
			}

			// Conditional field visibility
			function toggleOrderNumberFields() {
				if ($('#erp7sync_order_use_wc_order_number').is(':checked')) {
					$('#erp7sync_order_number_prefix_suffix').slideDown();
				} else {
					$('#erp7sync_order_number_prefix_suffix').slideUp();
				}
			}

			function toggleInvoiceCreateForFields() {
				if ($('#erp7sync_order_export_invoice').is(':checked')) {
					$('#erp7sync_order_invoice_create_for_options').slideDown();
				} else {
					$('#erp7sync_order_invoice_create_for_options').slideUp();
				}
			}

			function toggleInvoicePaidForFields() {
				if ($('#erp7sync_order_mark_invoice_paid').is(':checked')) {
					$('#erp7sync_order_invoice_paid_for_options').slideDown();
				} else {
					$('#erp7sync_order_invoice_paid_for_options').slideUp();
				}
			}

			function toggleStatusSyncFields() {
				if ($('#erp7sync_order_status_sync_enabled').is(':checked')) {
					$('#erp7sync_order_status_sync_options').slideDown();
				} else {
					$('#erp7sync_order_status_sync_options').slideUp();
				}
			}

			function toggleOrderImportFields() {
				if ($('#erp7sync_order_import_enabled').is(':checked')) {
					$('.wc-odoo-order-import-setting-row').slideDown();
				} else {
					$('.wc-odoo-order-import-setting-row').slideUp();
				}
			}

			function toggleOdooToWcContent() {
				if ($('#erp7sync_order_odoo_to_wc_enabled').is(':checked')) {
					$('#wc-odoo-odoo-to-wc-content').css({ opacity: '1', pointerEvents: 'auto' });
				} else {
					$('#wc-odoo-odoo-to-wc-content').css({ opacity: '0.6', pointerEvents: 'none' });
				}
			}
			function toggleWcToOdooContent() {
				if ($('#erp7sync_order_wc_to_odoo_enabled').is(':checked')) {
					$('#wc-odoo-wc-to-odoo-content').css({ opacity: '1', pointerEvents: 'auto' });
				} else {
					$('#wc-odoo-wc-to-odoo-content').css({ opacity: '0.6', pointerEvents: 'none' });
				}
			}
			$('#erp7sync_order_odoo_to_wc_enabled').on('change', toggleOdooToWcContent);
			$('#erp7sync_order_wc_to_odoo_enabled').on('change', toggleWcToOdooContent);

			// Toggle single customer mapping options
			function toggleSingleCustomerOptions() {
				if ($('#erp7sync_order_map_to_single_customer').is(':checked')) {
					$('#erp7sync_order_single_customer_options').slideDown();
				} else {
					$('#erp7sync_order_single_customer_options').slideUp();
				}
			}

			// Toggle tag-based customer mapping options - COMMENTED OUT
			/*
			function toggleTagCustomerMappingOptions() {
				if ($('#erp7sync_order_map_customer_by_tag').is(':checked')) {
					$('#erp7sync_order_tag_customer_mappings').slideDown();
				} else {
					$('#erp7sync_order_tag_customer_mappings').slideUp();
				}
			}

			// Add new tag mapping row
			var tagMappingIndex = <?php echo ! empty( $order_tag_customer_mappings ) && is_array( $order_tag_customer_mappings ) ? count( $order_tag_customer_mappings ) : 0; ?>;
			var tagPlaceholder = <?php echo wp_json_encode( __( 'Enter order tag', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>;
			var emailPlaceholder = <?php echo wp_json_encode( __( 'Enter customer email', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>;
			$('#erp7sync_add_tag_mapping').on('click', function() {
				var newRow = '<tr class="wc-odoo-tag-mapping-row">' +
					'<td><input type="text" name="erp7sync_order_tag_customer_mappings[' + tagMappingIndex + '][tag]" value="" class="regular-text" placeholder="' + tagPlaceholder + '"></td>' +
					'<td><input type="email" name="erp7sync_order_tag_customer_mappings[' + tagMappingIndex + '][email]" value="" class="regular-text" placeholder="' + emailPlaceholder + '"></td>' +
					'<td><button type="button" class="button wc-odoo-remove-tag-mapping" style="color: #a00;"><span class="dashicons dashicons-trash"></span></button></td>' +
					'</tr>';
				$('#erp7sync_tag_customer_mappings_tbody').append(newRow);
				tagMappingIndex++;
			});

			// Remove tag mapping row
			$(document).on('click', '.wc-odoo-remove-tag-mapping', function() {
				$(this).closest('tr').fadeOut(300, function() {
					$(this).remove();
				});
			});
			*/

			// Bind checkbox change events
			$('#erp7sync_order_map_to_single_customer').on('change', toggleSingleCustomerOptions);
			// $('#erp7sync_order_map_customer_by_tag').on('change', toggleTagCustomerMappingOptions); // COMMENTED OUT

			// Initialize visibility
			toggleOrderNumberFields();
			toggleInvoiceCreateForFields();
			toggleInvoicePaidForFields();
			toggleSingleCustomerOptions();
			// toggleTagCustomerMappingOptions(); // COMMENTED OUT
			toggleStatusSyncFields();
			toggleOrderImportFields();
			toggleOdooToWcContent();
			toggleWcToOdooContent();

			// Bind change events
			$('#erp7sync_order_use_wc_order_number').on('change', toggleOrderNumberFields);
			$('#erp7sync_order_export_invoice').on('change', toggleInvoiceCreateForFields);
			$('#erp7sync_order_mark_invoice_paid').on('change', toggleInvoicePaidForFields);
			
			// Toggle refund options visibility
			function toggleRefundOptions() {
				if ($('#erp7sync_order_refund_sync_enabled').is(':checked')) {
					$('#erp7sync_order_refund_options').show();
				} else {
					$('#erp7sync_order_refund_options').hide();
				}
			}
			toggleRefundOptions();
			$('#erp7sync_order_refund_sync_enabled').on('change', toggleRefundOptions);
			$('#erp7sync_order_status_sync_enabled').on('change', toggleStatusSyncFields);
			$('#erp7sync_order_import_enabled').on('change', toggleOrderImportFields);

			// Order Import Button
			// Run Queue Now button handler
			var $runQueueNowBtn = $('#wc-odoo-run-queue-now-btn');
			var $queueStatus = $('#wc-odoo-queue-status');
			var $queueStatusMessage = $('#wc-odoo-queue-status-message');
			
			$runQueueNowBtn.on('click', function() {
				var $btn = $(this);
				var originalText = $btn.html();
				
				$btn.prop('disabled', true).html('<span class="spinner is-active" style="float: none; margin: 0 5px 0 0;"></span><?php echo esc_js( __( 'Processing...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
				$queueStatus.hide();
				
				$.ajax({
					url: erp7sync_ajax.ajax_url,
					type: 'POST',
					data: {
						action: 'erp7sync_run_queue_now',
						nonce: erp7sync_ajax.nonce
					},
					timeout: 120000, // 2 minutes timeout
					success: function(response) {
						if (response.success && response.data) {
							var data = response.data;
							var message = '<strong>' + erp7syncEscapeHtml(data.message) + '</strong><br>';
							message += '<?php echo esc_js( __( 'Orders queue:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?> ' + data.remaining_orders + ' <?php echo esc_js( __( 'remaining', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?><br>';
							message += '<?php echo esc_js( __( 'Default queue:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?> ' + data.remaining_default + ' <?php echo esc_js( __( 'remaining', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>';
							
							$queueStatusMessage.html(message);
							$queueStatus.css('background-color', '#d4edda').css('border-color', '#c3e6cb').show();
							
							// Refresh batch progress
							loadBatchProgress();
						} else {
							var errorMsg = response.data && response.data.message 
								? response.data.message 
								: '<?php echo esc_js( __( 'An error occurred', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>';
							$queueStatusMessage.html('<strong style="color: #d63638;">' + erp7syncEscapeHtml(errorMsg) + '</strong>');
							$queueStatus.css('background-color', '#f8d7da').css('border-color', '#f5c6cb').show();
						}
					},
					error: function(xhr, status, error) {
						var errorMsg = '<?php echo esc_js( __( 'Network error occurred', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>';
						if (status === 'timeout') {
							errorMsg = '<?php echo esc_js( __( 'Request timed out. Jobs may still be processing.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>';
						}
						$queueStatusMessage.html('<strong style="color: #d63638;">' + erp7syncEscapeHtml(errorMsg) + '</strong>');
						$queueStatus.css('background-color', '#f8d7da').css('border-color', '#f5c6cb').show();
					},
					complete: function() {
						$btn.prop('disabled', false).html(originalText);
					}
				});
			});

			// Initial load (polling will start only when UI is visible and there's active work).
			updateUnifiedQueueMonitor();

			// Clear All Queues button handler
			var $clearAllQueuesBtn = $('#wc-odoo-clear-all-queues-btn');
			$clearAllQueuesBtn.on('click', function() {
				if (!confirm('<?php echo esc_js( __( 'Are you sure you want to clear all queues and stop all running processes? This action cannot be undone.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>')) {
					return;
				}
				
				var $btn = $(this);
				var originalText = $btn.html();
				$btn.prop('disabled', true).html('<span class="dashicons dashicons-update" style="margin-right: 5px; vertical-align: middle; animation: spin 1s linear infinite;"></span><?php echo esc_js( __( 'Clearing...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
				
				$.ajax({
					url: erp7sync_ajax.ajax_url,
					type: 'POST',
					data: {
						action: 'erp7sync_clear_all_queues',
						nonce: erp7sync_ajax.nonce
					},
					success: function(response) {
						if (response.success) {
							alert('<?php echo esc_js( __( 'All queues and running processes have been cleared successfully.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
							location.reload();
						} else {
							var errorMsg = response.data && response.data.message 
								? response.data.message 
								: '<?php echo esc_js( __( 'Failed to clear queues', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>';
							alert('<?php echo esc_js( __( 'Error: ', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>' + errorMsg);
							$btn.prop('disabled', false).html(originalText);
						}
					},
					error: function(xhr, status, error) {
						alert('<?php echo esc_js( __( 'Error clearing queues: ', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>' + error);
						$btn.prop('disabled', false).html(originalText);
						console.error('Clear all queues AJAX error:', {xhr: xhr, status: status, error: error});
					}
				});
			});

			// Bulk import all orders handler
			var $importAllOrdersBtn = $('#wc-odoo-import-all-orders-btn');
			var $importStopBtn = $('#wc-odoo-stop-order-import-btn');
			var $importAllProgress = $('#wc-odoo-import-all-progress');
			var $importAllProgressBar = $('#wc-odoo-import-all-progress-bar');
			var $importAllStatus = $('#wc-odoo-import-all-status');
			var $orderImportMessage = $('#wc-odoo-import-orders-message');
			var bulkImportRunning = false;
			var bulkImportCancelRequested = false;
			var bulkImportOffset = 0;
			var bulkImportStats = {
				total_imported: 0,
				total_skipped: 0,
				total_failed: 0
			};

			// Check for active import on page load
			function checkImportStatus() {
				$.ajax({
					url: erp7sync_ajax.ajax_url,
					type: 'POST',
					data: {
						action: 'erp7sync_check_import_status',
						nonce: erp7sync_ajax.nonce
					},
					success: function(response) {
						if (response.success && response.data && response.data.active) {
							// Import is active, automatically resume on page load (no alerts)
							var progress = response.data;
							bulkImportStats.total_imported = progress.total_imported || 0;
							bulkImportStats.total_skipped = progress.total_skipped || 0;
							bulkImportStats.total_failed = progress.total_failed || 0;
							bulkImportOffset = progress.current_offset || 0;
							if ($('#wc-odoo-queue-management-wrap').data('queue-section-enabled') === 1) {
								$('#wc-odoo-queue-management-wrap').show();
								if (typeof updateUnifiedQueueMonitor === 'function') {
									updateUnifiedQueueMonitor();
								}
							}
							// Calculate progress percentage
							var totalProcessed = bulkImportStats.total_imported + bulkImportStats.total_skipped + bulkImportStats.total_failed;
							var totalCount = progress.total_count || 0;
							var progressPercent = totalCount > 0 ? Math.min(95, (totalProcessed / totalCount) * 100) : 0;
							
							// Show progress UI
							$importAllProgress.show();
							$importAllProgressBar.css('width', progressPercent + '%');
							
							var statusMsg = '<?php echo esc_js( __( 'Imported', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>: ' + bulkImportStats.total_imported + 
								' | <?php echo esc_js( __( 'Skipped', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>: ' + bulkImportStats.total_skipped + 
								' | <?php echo esc_js( __( 'Failed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>: ' + bulkImportStats.total_failed;
							
							if (totalCount > 0) {
								statusMsg += ' | <?php echo esc_js( __( 'Total', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>: ' + totalCount;
							}
							
							$importAllStatus.html(statusMsg);
							
							// Automatically resume import silently (no alerts, no confirm dialogs)
							$importAllOrdersBtn.prop('disabled', true).html('<span class="dashicons dashicons-update" style="margin-right: 5px; vertical-align: middle; animation: spin 1s linear infinite;"></span><?php echo esc_js( __( 'Import Running...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
							bulkImportRunning = true;
							
							// Start polling for batch progress
							if (!batchProgressInterval) {
								batchProgressInterval = setInterval(pollBatchProgress, 2000);
							}
							
							// Continue from saved offset
							processBatch();
						}
					}
				});
			}
			
			// Check import status on page load
			checkImportStatus();

			// Define processBatch function outside click handler so it's accessible from resume button
			// Poll for batch progress
			var batchProgressInterval = null;
			function pollBatchProgress() {
				if (!bulkImportRunning) {
					if (batchProgressInterval) {
						clearInterval(batchProgressInterval);
						batchProgressInterval = null;
					}
					return;
				}

				$.ajax({
					url: erp7sync_ajax.ajax_url,
					type: 'POST',
					data: {
						action: 'erp7sync_get_batch_progress',
						nonce: erp7sync_ajax.nonce
					},
					success: function(response) {
						if (response.success && response.data) {
							var data = response.data;
							
							// Update progress bar (allow 100% when finished; cap at 99% while work remains)
							var percent = data.is_finished ? 100 : Math.min(99, data.percent || 0);
							$importAllProgressBar.css('width', percent + '%');
							
							// Update status message
							var statusMsg = '<?php echo esc_js( __( 'Completed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>: ' + data.completed + 
								' | <?php echo esc_js( __( 'Failed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>: ' + data.failed + 
								' | <?php echo esc_js( __( 'Pending', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>: ' + data.pending;
							
							if (data.total > 0) {
								statusMsg += ' | <?php echo esc_js( __( 'Total', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>: ' + data.total + 
									' (' + percent + '%)';
							}
							
							$importAllStatus.html(statusMsg);
							
							// Check if finished
							if (data.is_finished) {
								bulkImportRunning = false;
								$importAllProgressBar.css('width', '100%');
								
								// Clear progress transient
								$.ajax({
									url: erp7sync_ajax.ajax_url,
									type: 'POST',
									data: {
										action: 'erp7sync_resume_import',
										nonce: erp7sync_ajax.nonce,
										reset: true
									}
								});
								
								var finalMessage = '<?php echo esc_js( __( 'Bulk import completed!', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?> ' +
									'<?php echo esc_js( __( 'Completed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>: ' + data.completed + ', ' +
									'<?php echo esc_js( __( 'Failed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>: ' + data.failed;
								
								$orderImportMessage.html('<span style="color: #46b450;">✓ ' + finalMessage + '</span>').addClass('notice notice-success');
								$importAllOrdersBtn.prop('disabled', false).html('<span class="dashicons dashicons-download" aria-hidden="true"></span><?php echo esc_js( __( 'Import All Orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
								$importStopBtn.hide();
								$importAllStatus.html('<?php echo esc_js( __( 'Import completed!', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
								
								if (batchProgressInterval) {
									clearInterval(batchProgressInterval);
									batchProgressInterval = null;
								}
								
								// Reload page after 3 seconds
								setTimeout(function() {
									location.reload();
								}, 3000);
							}
						}
					},
					error: function() {
						// Silently fail - will retry on next poll
					}
				});
			}

			// Order import: single request (no batches/pagination). Backend fetches all IDs and enqueues to API queue.
			function processBatch() {
				$.ajax({
					url: erp7sync_ajax.ajax_url,
					type: 'POST',
					data: {
						action: 'erp7sync_import_all_orders',
						nonce: erp7sync_ajax.nonce
					},
					timeout: 300000, // 5 min – backend fetches all order IDs and enqueues in one go
					success: function(response) {
						if (response.success && response.data) {
							var data = response.data;
							
							// Check if import is already running - handle silently
							if (data.already_running) {
								// Import is already running, just update UI and continue polling
								$importAllProgress.show();
								$importAllStatus.html('<?php echo esc_js( __( 'Import is already running. Processing will continue in the background.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
								if ($('#wc-odoo-queue-management-wrap').data('queue-section-enabled') === 1) {
									$('#wc-odoo-queue-management-wrap').show();
									if (typeof updateUnifiedQueueMonitor === 'function') {
										updateUnifiedQueueMonitor();
									}
								}
								// Start polling for batch progress if not already polling
								if (!batchProgressInterval) {
									batchProgressInterval = setInterval(pollBatchProgress, 2000); // Poll every 2 seconds
								}
								// Don't show alert, just continue
								return;
							}
							
							// Order import: single request – all orders queued to API queue (no batches, no has_more)
							if ((data.queued && data.queued > 0) || (data.count && data.count > 0)) {
								var queuedCount = data.queued || data.count || 0;
								$importAllProgress.show();
								$importAllProgressBar.css('width', '2%');
								$importAllStatus.html('<?php echo esc_js( __( 'Queued', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>: ' + queuedCount + ' <?php echo esc_js( __( 'orders. Processing...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
								if ($('#wc-odoo-queue-management-wrap').data('queue-section-enabled') === 1) {
									$('#wc-odoo-queue-management-wrap').show();
									if (typeof updateUnifiedQueueMonitor === 'function') {
										updateUnifiedQueueMonitor();
									}
								}
								if (!batchProgressInterval) {
									batchProgressInterval = setInterval(pollBatchProgress, 2000);
								}
							}
							if (data.note) {
								$orderImportMessage.html('<span style="color: #2271b1;">ℹ ' + erp7syncEscapeHtml(data.note) + '</span>');
							}
						} else {
							// Error - only show alert if not "already running"
							if (!response.data || !response.data.already_running) {
								bulkImportRunning = false;
								var errorMsg = response.data && response.data.message 
									? response.data.message 
									: '<?php echo esc_js( __( 'Bulk import encountered an error', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>';
								
								$orderImportMessage.html('<span style="color: #d63638;">⚠ ' + erp7syncEscapeHtml(errorMsg) + '</span>').addClass('notice notice-error');
								$importAllOrdersBtn.prop('disabled', false).html('<span class="dashicons dashicons-download" aria-hidden="true"></span><?php echo esc_js( __( 'Import All Orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
								$importStopBtn.hide();
								
								if (batchProgressInterval) {
									clearInterval(batchProgressInterval);
									batchProgressInterval = null;
								}
							} else {
								// Already running - just update status silently
								$importAllProgress.show();
								$importAllStatus.html('<?php echo esc_js( __( 'Import is already running. Processing will continue in the background.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
								if (!batchProgressInterval) {
									batchProgressInterval = setInterval(pollBatchProgress, 2000);
								}
							}
						}
					},
					error: function(xhr, status, error) {
						// Handle timeout or network errors
						// Don't stop the import - progress is saved and can continue
						var errorMsg = '<?php echo esc_js( __( 'Network error or timeout occurred. Progress has been saved. Continuing in background...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>';
						
						if (status === 'timeout') {
							errorMsg = '<?php echo esc_js( __( 'Request timed out. Progress saved. Continuing in background...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>';
							// On timeout, check if there are more orders and continue automatically
							// The progress is saved, so we can resume from the last offset
							setTimeout(function() {
								// Check import status and continue if needed
								if (bulkImportRunning) {
									// Continue processing after a short delay
									setTimeout(processBatch, 3000);
								}
							}, 2000);
						}
						
						// Show warning but don't stop the import
						$orderImportMessage.html('<span style="color: #f0b849;">⚠ ' + erp7syncEscapeHtml(errorMsg) + '</span>').addClass('notice notice-warning');
						
						// Keep the button disabled and show it's still processing
						$importAllOrdersBtn.prop('disabled', true).html('<span class="dashicons dashicons-update" style="margin-right: 5px; vertical-align: middle; animation: spin 1s linear infinite;"></span><?php echo esc_js( __( 'Processing...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
						$importAllStatus.html('<?php echo esc_js( __( 'Continuing in background. Progress saved.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
						
						// Keep polling for progress
						if (!batchProgressInterval) {
							batchProgressInterval = setInterval(pollBatchProgress, 2000);
						}
					}
				});
			}

			$importAllOrdersBtn.on('click', function() {
				if (bulkImportRunning) {
					return;
				}

				var $btn = $(this);
				var originalText = $btn.html();
				
				// Check if there's an existing import in progress
				// If import is already running, just continue silently without confirm dialog
				$.ajax({
					url: erp7sync_ajax.ajax_url,
					type: 'POST',
					data: {
						action: 'erp7sync_check_import_status',
						nonce: erp7sync_ajax.nonce
					},
					async: false,
					success: function(response) {
						if (response.success && response.data && response.data.active) {
							// Import is already running - just continue silently
							// Don't show confirm dialog, just resume the import
							bulkImportRunning = true;
							bulkImportCancelRequested = false;
							$btn.prop('disabled', true).html('<span class="dashicons dashicons-update" style="margin-right: 5px; vertical-align: middle; animation: spin 1s linear infinite;"></span><?php echo esc_js( __( 'Resuming...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
							$importStopBtn.show().prop('disabled', false);
							$importAllProgress.show();
							// Start polling for progress
							if (!batchProgressInterval) {
								batchProgressInterval = setInterval(pollBatchProgress, 2000);
							}
							// Continue from saved offset
							processBatch();
							return false; // Don't proceed with new import
						}
					}
				});
				
				// Reset stats
				bulkImportStats = { total_imported: 0, total_skipped: 0, total_failed: 0 };
				bulkImportOffset = 0;
				bulkImportRunning = true;
				bulkImportCancelRequested = false;
				
				// Clear any existing progress polling
				if (batchProgressInterval) {
					clearInterval(batchProgressInterval);
					batchProgressInterval = null;
				}
				
				$btn.prop('disabled', true).html('<span class="dashicons dashicons-update" style="margin-right: 5px; vertical-align: middle; animation: spin 1s linear infinite;"></span><?php echo esc_js( __( 'Importing...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
				$importStopBtn.show().prop('disabled', false);
				$orderImportMessage.html('').removeClass('notice notice-success notice-error');
				$importAllProgress.show();
				$importAllProgressBar.css('width', '0%');
				$importAllStatus.html('<?php echo esc_js( __( 'Starting bulk import...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
				
				// Start the process
				processBatch();
			});

			// Stop order import (cancel stuck or running import)
			$importStopBtn.on('click', function() {
				var $stopBtn = $(this);
				if ($stopBtn.prop('disabled')) return;
				$stopBtn.prop('disabled', true);
				bulkImportCancelRequested = true;
				$.ajax({
					url: erp7sync_ajax.ajax_url,
					type: 'POST',
					data: {
						action: 'erp7sync_cancel_order_import',
						nonce: erp7sync_ajax.nonce
					},
					success: function(response) {
						bulkImportRunning = false;
						if (batchProgressInterval) {
							clearInterval(batchProgressInterval);
							batchProgressInterval = null;
						}
						$importAllOrdersBtn.prop('disabled', false).html('<span class="dashicons dashicons-download" aria-hidden="true"></span><?php echo esc_js( __( 'Import All Orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
						$importStopBtn.hide().prop('disabled', false);
						$importAllStatus.html('<?php echo esc_js( __( 'Stopped by user. Pending orders were cancelled.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
						$orderImportMessage.html('<span style="color: #f0b849;">⚠ <?php echo esc_js( __( 'Import stopped. You can start a new import anytime.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?></span>').addClass('notice notice-warning');
						if (typeof updateUnifiedQueueMonitor === 'function') { updateUnifiedQueueMonitor(); }
					},
					error: function() {
						$stopBtn.prop('disabled', false);
						$orderImportMessage.html('<span style="color: #d63638;"><?php echo esc_js( __( 'Failed to stop import. Try again or check logs.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?></span>').addClass('notice notice-error');
					}
				});
			});
			
			// Clean up polling interval on page unload (silent - no dialog)
			// Import continues in background via queue system regardless of page state
			$(window).on('beforeunload', function() {
				if (batchProgressInterval) {
					clearInterval(batchProgressInterval);
					batchProgressInterval = null;
				}
				if (queueStatusInterval) {
					clearInterval(queueStatusInterval);
					queueStatusInterval = null;
				}
				// Explicitly return undefined to prevent any browser dialog
				return undefined;
			});

			// Unified Queue Monitor - Poll queue status and update both summary and table
			var $unifiedQueueMonitor = $('#wc-odoo-unified-queue-monitor');
			var queueStatusInterval = null;
			var queuePollMs = 5500;

			function stopUnifiedQueuePolling() {
				if (queueStatusInterval) {
					clearInterval(queueStatusInterval);
					queueStatusInterval = null;
				}
			}

			function startUnifiedQueuePolling() {
				if (queueStatusInterval) {
					return;
				}
				queueStatusInterval = setInterval(function() {
					updateUnifiedQueueMonitor();
				}, queuePollMs);
			}
			
			function updateUnifiedQueueMonitor() {
				var $monitor = $('#wc-odoo-unified-queue-monitor');
				if (!$monitor.length) {
					stopUnifiedQueuePolling();
					return;
				}

				// Only poll when the queue UI is visible (Orders tab queue panel).
				var $wrap = $('#wc-odoo-queue-management-wrap');
				if (!$wrap.length || !$wrap.is(':visible')) {
					stopUnifiedQueuePolling();
					return;
				}

				var queueFilter = ($monitor && $monitor.length) ? ($monitor.data('queue-filter') || '') : '';
				$.ajax({
					url: erp7sync_ajax.ajax_url,
					type: 'POST',
					data: {
						action: 'erp7sync_get_queue_status',
						nonce: erp7sync_ajax.nonce,
						queue_filter: queueFilter
					},
					success: function(response) {
						if (response.success && response.data) {
							var data = response.data;
							var batches = data.batches || [];
							
							// Calculate totals from batches (completed/failed/active count)
							var totalCompleted = 0;
							var totalFailed = 0;
							var activeBatches = 0;
							
							if (batches.length > 0) {
								batches.forEach(function(batch) {
									if (parseInt(batch.cancelled) === 0) {
										totalCompleted += parseInt(batch.completed_jobs) || 0;
										totalFailed += parseInt(batch.failed_jobs) || 0;
										if (parseInt(batch.pending_jobs) > 0) {
											activeBatches++;
										}
									}
								});
							}
							
							// Pending jobs = actual queue size only (jobs in wp_odoo_wc_jobs).
							// Do NOT add batch.pending_jobs - those are the same jobs; adding both double-counts.
							var pendingJobs = (parseInt(data.orders_queue_size) || 0) + (parseInt(data.default_queue_size) || 0);
							
							// Update summary metrics
							$('#wc-odoo-queue-pending').text(pendingJobs);
							$('#wc-odoo-queue-active-batches').text(activeBatches);
							$('#wc-odoo-queue-completed').text(totalCompleted);
							$('#wc-odoo-queue-failed').text(totalFailed + (parseInt(data.failed_jobs_count) || 0));
							
							// Show/hide process ID
							if (data.process_id) {
								$('#wc-odoo-process-id-value').text(data.process_id);
								$('#wc-odoo-queue-process-id').show();
							} else {
								$('#wc-odoo-queue-process-id').hide();
							}

							// On Orders tab: show when section is enabled and (order queue has jobs, export running, or order batches still processing)
							if ($wrap.length && $wrap.data('queue-section-enabled') === 1) {
								var hasOrderActivity = (parseInt(data.orders_queue_size, 10) || 0) > 0 ||
									(data.order_export_running === true) ||
									(activeBatches > 0);
								$wrap[hasOrderActivity ? 'show' : 'hide']();

								// Poll only while there's active work; otherwise stop to avoid spamming admin-ajax.php.
								if (hasOrderActivity) {
									startUnifiedQueuePolling();
								} else {
									stopUnifiedQueuePolling();
								}
							}
							
							// Update batch table
							var tbody = $('#wc-odoo-batches-tbody');
							if (batches.length === 0) {
								tbody.html('<tr><td colspan="9" style="text-align: center; padding: 20px; color: #666;"><?php echo esc_js( __( 'No batches found', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?></td></tr>');
								$('#wc-odoo-overall-progress').hide();
								return;
							}
							
							// Calculate overall progress
							var overallTotal = 0;
							var overallCompleted = 0;
							var overallFailed = 0;
							
							batches.forEach(function(batch) {
								if (parseInt(batch.cancelled) === 0) {
									overallTotal += parseInt(batch.total_jobs) || 0;
									overallCompleted += parseInt(batch.completed_jobs) || 0;
									overallFailed += parseInt(batch.failed_jobs) || 0;
								}
							});
							
							var overallProcessed = overallCompleted + overallFailed;
							var overallPercent = overallTotal > 0 ? Math.round((overallProcessed / overallTotal) * 100) : 0;
							
							// Update overall progress bar
							if (overallTotal > 0) {
								$('#wc-odoo-overall-progress').show();
								$('#wc-odoo-overall-progress-bar').css('width', overallPercent + '%');
								$('#wc-odoo-overall-progress-text').text(overallPercent + '%');
								$('#wc-odoo-overall-progress-inner-text').text(overallPercent >= 10 ? overallPercent + '%' : '');
								$('#wc-odoo-overall-progress-completed').text(overallProcessed);
								$('#wc-odoo-overall-progress-total').text(overallTotal);
							} else {
								$('#wc-odoo-overall-progress').hide();
							}
							
							var rows = '';
							batches.forEach(function(batch) {
								var status = 'pending';
								var statusClass = '';
								var statusText = '<?php echo esc_js( __( 'Pending', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>';
								
								// Convert cancelled to boolean/int
								var isCancelled = parseInt(batch.cancelled) === 1 || batch.cancelled === true || batch.cancelled === '1';
								
								if (isCancelled) {
									status = 'cancelled';
									statusClass = 'color: #666;';
									statusText = '<?php echo esc_js( __( 'Cancelled', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>';
								} else if (parseInt(batch.pending_jobs) === 0 && parseInt(batch.total_jobs) > 0) {
									status = 'completed';
									statusClass = 'color: #46b450;';
									statusText = '<?php echo esc_js( __( 'Completed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>';
								} else if (parseInt(batch.pending_jobs) < parseInt(batch.total_jobs) && parseInt(batch.pending_jobs) > 0) {
									status = 'processing';
									statusClass = 'color: #2271b1;';
									statusText = '<?php echo esc_js( __( 'Processing', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>';
								}
								
								// Highlight failures in red
								var rowClass = parseInt(batch.failed_jobs) > 0 ? 'style="background-color: #ffeaea;"' : '';
								
								var createdDate = new Date(batch.created_at);
								var createdFormatted = createdDate.toLocaleString();
								
								// Determine queue from batch (default to 'orders')
								var queueName = 'orders';
								
								// Calculate batch progress
								var batchTotal = parseInt(batch.total_jobs) || 0;
								var batchCompleted = parseInt(batch.completed_jobs) || 0;
								var batchFailed = parseInt(batch.failed_jobs) || 0;
								var batchProcessed = batchCompleted + batchFailed;
								var batchPercent = batchTotal > 0 ? Math.round((batchProcessed / batchTotal) * 100) : 0;
								
								// Full batch ID with copy button
								var batchIdCell = '<div style="display: flex; align-items: center; gap: 5px;">';
								batchIdCell += '<code style="font-size: 11px; font-family: monospace; flex: 1; word-break: break-all;">' + batch.id + '</code>';
								batchIdCell += '<button type="button" class="button button-small wc-odoo-copy-batch-id" data-batch-id="' + batch.id + '" style="font-size: 10px; padding: 2px 6px; height: auto; line-height: 1.4; white-space: nowrap;" title="<?php echo esc_js( __( 'Copy full Batch ID', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>"><?php echo esc_js( __( 'Copy', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?></button>';
								batchIdCell += '</div>';
								
								// Progress bar cell
								var progressBarColor = status === 'processing' ? '#2271b1' : (status === 'completed' ? '#46b450' : '#666');
								var progressBarCell = '<div style="padding: 5px 0;">';
								progressBarCell += '<div style="background: #f0f0f0; border-radius: 3px; padding: 2px; height: 18px; position: relative; margin-bottom: 3px;">';
								progressBarCell += '<div style="background: ' + progressBarColor + '; height: 100%; border-radius: 2px; width: ' + batchPercent + '%; transition: width 0.3s ease; display: flex; align-items: center; justify-content: center;">';
								if (batchPercent >= 15) {
									progressBarCell += '<span style="font-size: 10px; font-weight: bold; color: #fff; text-shadow: 0 1px 2px rgba(0,0,0,0.2);">' + batchPercent + '%</span>';
								}
								progressBarCell += '</div></div>';
								progressBarCell += '<div style="font-size: 10px; color: #666; text-align: center;">' + batchProcessed + ' / ' + batchTotal + '</div>';
								progressBarCell += '</div>';
								
								rows += '<tr ' + rowClass + '>';
								rows += '<td>' + batchIdCell + '</td>';
								rows += '<td>' + queueName + '</td>';
								rows += '<td>' + batch.total_jobs + '</td>';
								rows += '<td>' + batch.pending_jobs + '</td>';
								rows += '<td style="color: #46b450;">' + batch.completed_jobs + '</td>';
								rows += '<td style="color: ' + (parseInt(batch.failed_jobs) > 0 ? '#d63638' : '#666') + ';">' + batch.failed_jobs + '</td>';
								rows += '<td>' + progressBarCell + '</td>';
								rows += '<td style="' + statusClass + '">' + statusText + '</td>';
								rows += '<td style="font-size: 11px;">' + createdFormatted + '</td>';
								rows += '</tr>';
							});
							
							tbody.html(rows);
						}
					},
					error: function() {
						// Silently fail - will retry on next poll
					}
				});
			}
			
			// Copy process ID handler
			$(document).on('click', '#wc-odoo-copy-process-id', function() {
				var processId = $('#wc-odoo-process-id-value').text();
				if (processId) {
					var $temp = $('<input>');
					$('body').append($temp);
					$temp.val(processId).select();
					document.execCommand('copy');
					$temp.remove();
					$(this).text('<?php echo esc_js( __( 'Copied!', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
					var $btn = $(this);
					setTimeout(function() {
						$btn.text('<?php echo esc_js( __( 'Copy', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
					}, 2000);
				}
			});
			
			// Copy batch ID handler
			$(document).on('click', '.wc-odoo-copy-batch-id', function() {
				var batchId = $(this).data('batch-id');
				if (batchId) {
					var $temp = $('<input>');
					$('body').append($temp);
					$temp.val(batchId).select();
					document.execCommand('copy');
					$temp.remove();
					$(this).text('<?php echo esc_js( __( 'Copied!', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
					var $btn = $(this);
					setTimeout(function() {
						$btn.text('<?php echo esc_js( __( 'Copy', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
					}, 2000);
				}
			});
			

			var $orderExportBtn = $('#wc-odoo-export-orders-btn');
			var $orderExportStopBtn = $('#wc-odoo-stop-order-export-btn');

			$orderExportBtn.on('click', function() {
				var $btn = $(this);
				$btn.prop('disabled', true).html('<span class="dashicons dashicons-upload" aria-hidden="true"></span><?php echo esc_html__( 'Export Running...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>');
				$orderExportStopBtn.show();
				
				// Show progress container if it exists
				var $progressContainer = $('#wc-odoo-order-export-progress');
				if ($progressContainer.length) {
					$progressContainer.show();
					$('#wc-odoo-order-export-status').text('<?php esc_html_e( 'Running', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>');
				}
				
				$.ajax({
					url: erp7sync_ajax.ajax_url,
					type: 'POST',
					data: {
						action: 'erp7sync_export_orders',
						nonce: erp7sync_ajax.nonce
					},
					timeout: 60000, // 1 min (export runs in background; handler returns immediately)
					success: function(response) {
						if (response.success) {
							var data = response.data || {};
							var total = data.total || 0;
							var isBackground = data.background === true;
							
							// Update progress display
							if ($progressContainer.length) {
								$('#wc-odoo-order-export-status').text(isBackground ? '<?php esc_html_e( 'Running', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>' : '<?php esc_html_e( 'Completed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>');
								$('#wc-odoo-order-export-count').text(data.successful || 0);
								$('#wc-odoo-order-export-total').text(total);
								var progress = total > 0 ? Math.round(((data.successful || 0) / total) * 100) : 0;
								$('#wc-odoo-order-export-progress > div > div').css('width', progress + '%');
							}
							
							var message = data.message || '<?php esc_html_e( 'Export completed successfully', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>';
							alert(message);
							// Start the background processor immediately (otherwise it can take up to 5 min on local/cron)
							if (isBackground) {
								$.post(erp7sync_ajax.ajax_url, { action: 'erp7sync_wake_order_export', nonce: erp7sync_ajax.nonce });
							}
							// Reload so progress polling and "Running" state are active
							setTimeout(function() {
								location.reload();
							}, isBackground ? 800 : 1500);
						} else {
							var errorMsg = response.data && response.data.message 
								? response.data.message 
								: '<?php esc_html_e( 'Export failed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>';
							if (response.data && response.data.error) {
								errorMsg += '\n\nError: ' + response.data.error;
							}
							alert(errorMsg);
							$btn.prop('disabled', false).html('<span class="dashicons dashicons-upload" aria-hidden="true"></span><?php echo esc_html__( 'Start Export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>');
							$orderExportStopBtn.hide();
							if ($progressContainer.length) {
								$('#wc-odoo-order-export-status').text('<?php esc_html_e( 'Failed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>');
							}
							console.error('Order export error:', response);
						}
					},
					error: function(xhr, status, error) {
						var errorMsg = '<?php esc_html_e( 'Error during export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>';
						if (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
							errorMsg = xhr.responseJSON.data.message;
						} else if (error) {
							errorMsg += ': ' + error;
						}
						if (status === 'timeout') {
							errorMsg = '<?php esc_html_e( 'Export timed out. The export may still be processing. Please check the logs.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>';
						}
						alert(errorMsg);
						$btn.prop('disabled', false).html('<span class="dashicons dashicons-upload" aria-hidden="true"></span><?php echo esc_html__( 'Start Export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>');
						$orderExportStopBtn.hide();
						if ($progressContainer.length) {
							$('#wc-odoo-order-export-status').text('<?php esc_html_e( 'Error', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>');
						}
						console.error('Order export AJAX error:', {xhr: xhr, status: status, error: error});
					}
				});
			});

			// Auto-refresh progress for order export
		<?php if ( $is_running ) : ?>
			// Wake processor so it starts within seconds (fallback if first wake after "Start Export" didn't run)
			setTimeout(function() {
				$.post(erp7sync_ajax.ajax_url, { action: 'erp7sync_wake_order_export', nonce: erp7sync_ajax.nonce });
			}, 1500);
			setInterval(function() {
				$.ajax({
					url: erp7sync_ajax.ajax_url,
					type: 'POST',
					data: {
						action: 'erp7sync_get_sync_progress',
						nonce: erp7sync_ajax.nonce,
						type: 'order_export'
					},
					success: function(response) {
						if (response.success && response.data) {
							$('#wc-odoo-order-export-count').text(response.data.completed);
							$('#wc-odoo-order-export-total').text(response.data.total);
							var progress = response.data.total > 0 ? Math.round((response.data.completed / response.data.total) * 100) : 0;
							$('#wc-odoo-order-export-progress > div > div').css('width', progress + '%');
							
							if (!response.data.running) {
								location.reload();
							}
						}
					}
				});
			}, 5500); // Poll every 5-6 seconds
			<?php endif; ?>

			$orderExportStopBtn.on('click', function() {
				var $btn = $(this);
				$btn.prop('disabled', true).text('<?php esc_html_e( 'Stopping...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>');
				$orderExportBtn.prop('disabled', true);
				
				$.ajax({
					url: erp7sync_ajax.ajax_url,
					type: 'POST',
					data: {
						action: 'erp7sync_stop_order_export',
						nonce: erp7sync_ajax.nonce
					},
					headers: {
						'X-WP-Nonce': erp7sync_ajax.nonce
					},
					success: function(response) {
						if (response.success) {
							location.reload();
						} else {
							var errorMsg = response.data && response.data.message 
								? response.data.message 
								: '<?php esc_html_e( 'Failed to stop export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>';
							alert(errorMsg);
							$btn.prop('disabled', false).text('<?php esc_html_e( 'Stop Export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>');
							$orderExportBtn.prop('disabled', false);
							$orderExportStopBtn.hide();
						}
					},
					error: function(xhr, status, error) {
						var errorMsg = '<?php esc_html_e( 'Error stopping export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>';
						if (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
							errorMsg = xhr.responseJSON.data.message;
						} else if (error) {
							errorMsg += ': ' + error;
						}
						alert(errorMsg);
						$btn.prop('disabled', false).text('<?php esc_html_e( 'Stop Export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>');
						$orderExportBtn.prop('disabled', false);
						$orderExportStopBtn.hide();
						console.error('Order export stop AJAX error:', {xhr: xhr, status: status, error: error});
					}
				});
			});
			
			// Auto-refresh progress for order export (updates only after actual sync completion)
		<?php if ( $is_running ) : ?>
			var orderExportProgressInterval = setInterval(function() {
				$.ajax({
					url: erp7sync_ajax.ajax_url,
					type: 'POST',
					data: {
						action: 'erp7sync_get_sync_progress',
						nonce: erp7sync_ajax.nonce,
						type: 'order_export'
					},
					success: function(response) {
						if (response.success && response.data) {
							var completed = parseInt(response.data.completed) || 0;
							var total = parseInt(response.data.total) || 0;
							var progress = total > 0 ? Math.round((completed / total) * 100) : 0;
							
							// Update UI elements
							$('#wc-odoo-order-export-count').text(completed);
							$('#wc-odoo-order-export-total').text(total);
							$('#wc-odoo-order-export-progress > div > div').css('width', progress + '%');
							
							// Update progress text
							var progressText = completed + ' / ' + total + ' (' + progress + '%)';
							$('#wc-odoo-order-export-progress p').each(function() {
								if ($(this).text().indexOf('Progress:') !== -1) {
									$(this).html('<strong><?php esc_html_e( 'Progress:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong> ' + progressText);
								}
							});
							
							// Stop interval and reload when complete
							if (!response.data.running) {
								clearInterval(orderExportProgressInterval);
								setTimeout(function() {
									location.reload();
								}, 2000);
							}
						}
					},
					error: function() {
						// Silently fail - don't spam console
					}
				});
			}, 5500); // Poll every 5-6 seconds
			<?php endif; ?>
		});
		<?php
		$erp7sync_orders_tab_js = ob_get_clean();
		wp_add_inline_script( 'erp7sync-admin', $erp7sync_orders_tab_js );
	}

	/**
	 * AJAX: Import All Orders
	 *
	 * Same flow as product import: fetch all order IDs, enqueue to API queue, schedule cron.
	 * Handled by start_order_import_process().
	 */
	public function ajax_import_all_orders() {
		// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Bulk order import may exceed default PHP time limit.
		@set_time_limit( 300 );
		// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Bulk order import may exceed default PHP time limit.
		@ini_set( 'max_execution_time', 300 );

		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
		erp7sync_ajax_deny_unless_feature( 'orders' );
		if ( ! class_exists( 'WooCommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'WooCommerce is not active', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		$nonce  = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
		$result = $this->start_order_import_process( $nonce );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
			return;
		}

		wp_send_json_success( $result );
	}

	/*
	 * -------------------------------------------------------------------------
	 * PREVIOUS ORDER IMPORT IMPLEMENTATION (commented out).
	 * Used to use pagination (offset/batch_size), multiple AJAX calls, and
	 * legacy batch queue. Replaced by start_order_import_process() which
	 * follows the same flow as product import: fetch all IDs, enqueue to
	 * wp_odoo_api_queue, schedule erp7sync_process_api_queue_order_import.
	 * -------------------------------------------------------------------------
	public function ajax_import_all_orders_OLD() {
		// ... full previous implementation with set_time_limit, logger, api,
		// request_offset, ensure_table_exists, already running check, legacy
		// batch check, api_url, order_odoo_to_wc_enabled, batch_size, offset,
		// get_sale_order_ids_for_import (one page), extract IDs, enqueue one
		// page, has_more/next_offset, legacy ERP7Sync_Import_Single_Order_Job + batch
		// dispatch, progress transient, catch Exception/Error ...
	}
	*/

	/**
	 * AJAX: Check import status (to detect interrupted imports).
	 * Order import uses only API queue (order_import_count/remaining) — no batches. Legacy branch for old runs.
	 */
	public function ajax_check_import_status() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		// Order import (new queue mode) must rely ONLY on `ERP7Sync_Api_Queue`.
		// Legacy batches/transients can keep "running" stuck even when the queue table is empty.
		if ( ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
			wp_send_json_success( array( 'active' => false ) );
		}

		$api_queue = new ERP7Sync_Api_Queue();
		$pending   = $api_queue->count_pending( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT );
		$processing = $api_queue->count_by_status(
			ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT,
			ERP7Sync_Api_Queue::STATUS_PROCESSING
		);
		$awaiting  = $api_queue->count_by_status(
			ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT,
			ERP7Sync_Api_Queue::STATUS_AWAITING_WEBHOOK
		);
		$completed = $api_queue->count_by_status(
			ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT,
			ERP7Sync_Api_Queue::STATUS_COMPLETED
		);
		$failed    = $api_queue->count_by_status(
			ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT,
			ERP7Sync_Api_Queue::STATUS_FAILED
		);

		$queue_remaining = (int) $pending + (int) $processing + (int) $awaiting;
		$is_active        = ( $queue_remaining > 0 );

		// Total must be derived from the queue table; options can get stale between runs.
		$total_count = (int) ( $pending + $processing + $awaiting + $completed + $failed );

		$total_imported = (int) $completed + (int) $failed;
		$current_offset = $total_count > 0 ? ( $total_count - $queue_remaining ) : 0;

		wp_send_json_success( array(
			'active' => $is_active,
			'total_imported' => $total_imported,
			'total_skipped' => 0,
			'total_failed' => (int) $failed,
			'total_count' => (int) $total_count,
			'current_offset' => (int) $current_offset,
			'last_update' => 0,
			'has_pending_jobs' => ( ( $pending + $processing ) > 0 ),
			'has_active_batches' => false,
		) );
	}

	/**
	 * AJAX: Cancel order import (stop stuck or running import).
	 * Cancels all batches in the current bulk import progress so the worker skips remaining jobs.
	 */
	public function ajax_cancel_order_import() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		// Clear API queue order import and cron (new flow).
		$api_queue_deleted = 0;
		if ( class_exists( 'ERP7Sync_Api_Queue' ) ) {
			$api_queue = new ERP7Sync_Api_Queue();
			$api_queue_deleted = $api_queue->delete_pending_by_type( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT );
			wp_clear_scheduled_hook( 'erp7sync_process_api_queue_all' );
			update_option( 'erp7sync_order_import_running', false );
			update_option( 'erp7sync_order_import_remaining', 0 );
		}

		$progress_key = 'erp7sync_bulk_import_progress';
		$progress = get_transient( $progress_key );

		$cancelled_count = 0;
		if ( $progress && ! empty( $progress['batch_ids'] ) && class_exists( 'ERP7Sync_Batch' ) ) {
			foreach ( $progress['batch_ids'] as $batch_id ) {
				$batch = ERP7Sync_Batch::find( $batch_id );
				if ( $batch && ! $batch->cancelled ) {
					$batch->cancel();
					$cancelled_count++;
				}
			}
		}

		delete_transient( $progress_key );

		wp_send_json_success( array(
			'message' => __( 'Import stopped. Pending orders were cancelled.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'cancelled_batches' => $cancelled_count,
			'api_queue_deleted' => $api_queue_deleted,
		) );
	}

	/**
	 * AJAX: Get progress for order import (and legacy batch UI).
	 * Order import uses only API queue (wp_odoo_api_queue) — no batches. Legacy branch below for old batch UI.
	 */
	public function ajax_get_batch_progress() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		// Order import: API queue only (no batches, no transient).
		// Do NOT gate on erp7sync_order_import_running alone: when the last job finishes, running is set
		// false before the UI polls again — if we skipped here, the client would get legacy/empty data
		// (0 / 0 / 0) and never see is_finished, so "Importing..." never stops at 100%.
		if ( class_exists( 'ERP7Sync_Api_Queue' ) ) {
			$running       = (bool) get_option( 'erp7sync_order_import_running', false );
			$remaining_opt = (int) get_option( 'erp7sync_order_import_remaining', 0 );
			$api_queue     = new ERP7Sync_Api_Queue();
			$pending       = $api_queue->count_pending( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT );
			$processing    = $api_queue->count_by_status(
				ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT,
				ERP7Sync_Api_Queue::STATUS_PROCESSING
			);
			$awaiting      = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT, ERP7Sync_Api_Queue::STATUS_AWAITING_WEBHOOK );
			$completed     = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT, ERP7Sync_Api_Queue::STATUS_COMPLETED );
			$failed        = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT, ERP7Sync_Api_Queue::STATUS_FAILED );
			$total         = (int) ( $pending + $processing + $awaiting + $completed + $failed );
			$total_pending = $pending + $processing + $awaiting;
			$percent       = $total > 0 ? round( ( ( $completed + $failed ) / $total ) * 100 ) : 0;

			$report_order_import = $running || $remaining_opt > 0 || $total > 0;

			if ( $report_order_import ) {
				wp_send_json_success(
					array(
						'completed'     => $completed,
						'failed'        => $failed,
						'pending'       => $total_pending,
						'total'         => $total,
						'percent'       => $percent,
						'is_finished'   => ( $total > 0 && $total_pending === 0 ),
					)
				);
			}
		}

		// Legacy: transient + batch_ids
		$progress_key = 'erp7sync_bulk_import_progress';
		$progress = get_transient( $progress_key );

		if ( false === $progress || empty( $progress['batch_ids'] ) ) {
			wp_send_json_success( array(
				'completed' => 0,
				'failed' => 0,
				'pending' => 0,
				'total' => 0,
				'percent' => 0,
				'is_finished' => false,
			) );
		}

		$batch_ids = $progress['batch_ids'];
		$total_completed = 0;
		$total_failed = 0;
		$total_pending = 0;
		$total_jobs = 0;

		foreach ( $batch_ids as $batch_id ) {
			$batch = ERP7Sync_Batch::find( $batch_id );
			if ( $batch ) {
				$total_completed += $batch->completed_jobs;
				$total_failed += $batch->failed_jobs;
				$total_pending += $batch->pending_jobs;
				$total_jobs += $batch->total_jobs;
			}
		}

		$percent = $total_jobs > 0 ? round( ( ( $total_completed + $total_failed ) / $total_jobs ) * 100 ) : 0;

		wp_send_json_success( array(
			'completed' => $total_completed,
			'failed' => $total_failed,
			'pending' => $total_pending,
			'total' => $total_jobs,
			'percent' => $percent,
			'is_finished' => ( $total_pending === 0 && $total_jobs > 0 ),
		) );
	}

	/**
	 * AJAX: Run queue worker immediately
	 */
	public function ajax_run_queue_now() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		$logger = new ERP7Sync_Logger();
		$logger->info( 'Manual queue worker execution triggered by admin', 'queue' );

		if ( ! class_exists( 'ERP7Sync_Worker' ) ) {
			wp_send_json_error( array( 'message' => __( 'Queue system not available', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		$worker = new ERP7Sync_Worker();
		
		// Get queue sizes before processing
		$orders_queue_size = ERP7Sync_Queue::size( 'orders' );
		$default_queue_size = ERP7Sync_Queue::size( 'default' );
		
		// Process orders queue first (higher priority)
		$processed_orders = $worker->work( 'orders', 50 );
		
		// Then process default queue
		$processed_default = $worker->work( 'default', 50 );

		// Update last successful worker run timestamp
		update_option( 'erp7sync_queue_last_run', time() );

		$total_processed = $processed_orders + $processed_default;
		
		$logger->info( 
			sprintf( 
				'Manual queue worker: Processed %d order jobs and %d default jobs (Total: %d)', 
				$processed_orders, 
				$processed_default,
				$total_processed
			), 
			'queue' 
		);

		// Get remaining queue sizes
		$remaining_orders = ERP7Sync_Queue::size( 'orders' );
		$remaining_default = ERP7Sync_Queue::size( 'default' );

		wp_send_json_success( array(
			'message' => sprintf(
				/* translators: 1: total number of jobs processed, 2: jobs from orders queue, 3: jobs from default queue */
				__( 'Processed %1$d jobs (%2$d from orders queue, %3$d from default queue)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				$total_processed,
				$processed_orders,
				$processed_default
			),
			'processed_orders' => $processed_orders,
			'processed_default' => $processed_default,
			'total_processed' => $total_processed,
			'queued_orders_before' => $orders_queue_size,
			'queued_default_before' => $default_queue_size,
			'remaining_orders' => $remaining_orders,
			'remaining_default' => $remaining_default,
		) );
	}

	/**
	 * AJAX: Get queue status (batches, jobs, etc.)
	 */
	public function ajax_get_queue_status() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Queue status reads custom plugin tables.

		// When on Orders tab we only show orders queue (no product import / default queue)
		$queue_filter = isset( $_POST['queue_filter'] ) ? sanitize_text_field( wp_unslash( $_POST['queue_filter'] ) ) : '';
		$orders_only = ( $queue_filter === 'orders' );

		// Get process ID from progress transient
		$progress_key = 'erp7sync_bulk_import_progress';
		$progress = get_transient( $progress_key );
		$process_id = isset( $progress['process_id'] ) ? $progress['process_id'] : null;

		// Get batch statistics
		$batches_table = esc_sql( erp7sync_db_table( 'odoo_wc_batches' ) );
		$batches = $wpdb->get_results(
			"SELECT id, total_jobs, pending_jobs, completed_jobs, failed_jobs, cancelled, created_at 
			FROM `{$batches_table}` 
			ORDER BY created_at DESC 
			LIMIT 50",
			ARRAY_A
		);

		// On Orders tab: only show batches that belong to the orders queue (batch table has no queue column; derive from jobs)
		if ( $orders_only && ! empty( $batches ) ) {
			$jobs_table = esc_sql( erp7sync_db_table( 'odoo_wc_jobs' ) );
			$order_jobs = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT payload FROM `{$jobs_table}` WHERE queue = %s LIMIT 500",
					'orders'
				),
				ARRAY_A
			);
			$orders_batch_ids = array();
			foreach ( $order_jobs as $row ) {
				$job = @unserialize( $row['payload'] );
				if ( is_object( $job ) && ! empty( $job->batch_id ) ) {
					$orders_batch_ids[ $job->batch_id ] = true;
				}
			}
			$batches = array_filter( $batches, function ( $b ) use ( $orders_batch_ids ) {
				return isset( $orders_batch_ids[ $b['id'] ] );
			} );
			$batches = array_values( $batches );
		}

		// Ensure cancelled is returned as integer (0 or 1) for JavaScript
		foreach ( $batches as &$batch ) {
			$batch['cancelled'] = (int) $batch['cancelled'];
			$batch['total_jobs'] = (int) $batch['total_jobs'];
			$batch['pending_jobs'] = (int) $batch['pending_jobs'];
			$batch['completed_jobs'] = (int) $batch['completed_jobs'];
			$batch['failed_jobs'] = (int) $batch['failed_jobs'];
		}
		unset( $batch ); // Break reference

		// Get queue sizes
		$orders_queue_size = ERP7Sync_Queue::size( 'orders' );
		$default_queue_size = ERP7Sync_Queue::size( 'default' );
		if ( $orders_only ) {
			$default_queue_size = 0; // Don't show product import queue on Orders tab
		}

		// Get failed jobs count (when orders_only, count only orders queue failed jobs)
		$failed_table = esc_sql( erp7sync_db_table( 'odoo_wc_failed_jobs' ) );
		if ( $orders_only ) {
			$failed_count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$failed_table}` WHERE queue = %s", 'orders' ) );
		} else {
			$failed_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$failed_table}`" );
		}

		// Get last worker run time
		$last_run = get_option( 'erp7sync_queue_last_run', 0 );
		$last_run_ago = $last_run > 0 ? time() - $last_run : null;

		// Check if cron is scheduled (main jobs queue)
		$cron_scheduled = wp_next_scheduled( 'erp7sync_process_queue' );
		$cron_status = $cron_scheduled ? 'scheduled' : 'not_scheduled';

		// API queue – unified dispatcher (single-event), so only exists when next run is queued
		$api_queue_cron_scheduled = wp_next_scheduled( 'erp7sync_process_api_queue_all' );
		$api_queue_cron_status = $api_queue_cron_scheduled ? 'scheduled' : 'not_scheduled';

		$order_export_running = (bool) get_option( 'erp7sync_order_export_running', false );
		$order_export_total    = (int) get_option( 'erp7sync_order_export_count', 0 );
		$order_export_remaining = (int) get_option( 'erp7sync_order_export_remaining', 0 );
		$order_export_completed = $order_export_total > 0 ? $order_export_total - $order_export_remaining : 0;

		// Auto-clear stuck "running" when export queue is done (e.g. process crashed without complete())
		if ( $order_export_running && $order_export_total > 0 && $order_export_remaining <= 0 ) {
			update_option( 'erp7sync_order_export_running', false );
			update_option( 'erp7sync_order_export_completed_at', current_time( 'mysql' ) );
			$order_export_running = false;
		}

		wp_send_json_success( array(
			'batches' => $batches,
			'orders_queue_size' => $orders_queue_size,
			'default_queue_size' => $default_queue_size,
			'failed_jobs_count' => $failed_count,
			'last_run' => $last_run,
			'last_run_ago' => $last_run_ago,
			'cron_scheduled' => $cron_scheduled,
			'cron_status' => $cron_status,
			'api_queue_cron_scheduled' => $api_queue_cron_scheduled,
			'api_queue_cron_status' => $api_queue_cron_status,
			'process_id' => $process_id, // Process/request ID for tracking
			'order_export_running' => $order_export_running,
			'order_export_total' => $order_export_total,
			'order_export_remaining' => $order_export_remaining,
			'order_export_completed' => $order_export_completed,
		) );

		// phpcs:enable
	}

	/**
	 * AJAX: Resume or reset import
	 */
	public function ajax_resume_import() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		$reset = isset( $_POST['reset'] ) && $_POST['reset'] === 'true';
		$progress_key = 'erp7sync_bulk_import_progress';

		if ( $reset ) {
			// Clear progress to start fresh
			delete_transient( $progress_key );
			wp_send_json_success( array( 'message' => __( 'Import progress cleared', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		} else {
			// Just return success to allow resume
			wp_send_json_success( array( 'message' => __( 'Import can be resumed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
	}

	/**
	 * Import a single order's data into WooCommerce
	 * 
	 * This is a simplified version that processes one order for bulk import.
	 * It reuses the same logic as ajax_import_orders but returns results instead of sending JSON.
	 * 
	 * @param int $odoo_order_id Odoo order ID
	 * @param array $odoo_order Order data from Odoo
	 * @param ERP7Sync_API $api API instance
	 * @param ERP7Sync_Logger $logger Logger instance
	 * @return array|WP_Error Result with 'wc_order_id' on success, 'skipped' => true if already exists, or WP_Error on failure
	 */
	/**
	 * Import a single order from Odoo by order ID.
	 * 
	 * This is a reusable method that can be called from jobs or directly.
	 * It fetches the order from Odoo and imports it into WooCommerce.
	 * 
	 * @param int $odoo_order_id Odoo order ID.
	 * @return array|WP_Error Result with 'wc_order_id' or 'skipped', or WP_Error on failure.
	 */
	public static function import_single_order_from_odoo( $odoo_order_id ) {
		$logger = new ERP7Sync_Logger();
		$api = new ERP7Sync_API();
		$settings = new self();

		$odoo_order_id = absint( $odoo_order_id );
		if ( $odoo_order_id <= 0 ) {
			return new WP_Error( 'invalid_id', __( 'Invalid Odoo order ID', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		// Check if order already exists (idempotent check)
		$args = array(
			'limit' => 1,
			'meta_query' => array(
				array(
					'key' => '_erp7sync_order_id',
					'value' => $odoo_order_id,
					'compare' => '=',
				),
			),
			'return' => 'ids',
		);
		$existing_orders = wc_get_orders( $args );

		if ( ! empty( $existing_orders ) ) {
			$existing_order_id = absint( $existing_orders[0] );
			$logger->info( sprintf( 'Order %d already exists as WC order %d, skipping', $odoo_order_id, $existing_order_id ), 'order-import' );
			return array(
				'skipped' => true,
				'wc_order_id' => $existing_order_id,
				'reason' => 'already_exists',
			);
		}

		// Fetch order from Odoo
		$order_data = $api->import_order( $odoo_order_id );

		if ( is_wp_error( $order_data ) ) {
			/* translators: %s: error message */
			return new WP_Error( 'fetch_failed', sprintf( __( 'Failed to fetch order from Odoo: %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $order_data->get_error_message() ) );
		}

		if ( ! isset( $order_data['success'] ) || ! $order_data['success'] || ! isset( $order_data['data'] ) ) {
			return new WP_Error( 'invalid_data', __( 'Invalid order data from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		// Import using existing method
		return $settings->import_single_order_data( $odoo_order_id, $order_data['data'], $api, $logger );
	}

	/**
	 * Import a single order from Odoo data.
	 * 
	 * @param int   $odoo_order_id Odoo order ID.
	 * @param array $odoo_order    Odoo order data.
	 * @param ERP7Sync_API $api     API instance (unused for raw Odoo branch: products resolved locally / stub from line data).
	 * @param ERP7Sync_Logger $logger Logger instance.
	 * @return array|WP_Error Result with 'wc_order_id' or 'skipped', or WP_Error on failure.
	 */
	public function import_single_order_data( $odoo_order_id, $odoo_order, $api, $logger ) {
		unset( $api ); // Raw Odoo path no longer calls product import API; kept for callers / BC.
		try {
			// Check if order already exists
			$args = array(
				'limit' => 1,
				'meta_query' => array(
					array(
						'key' => '_erp7sync_order_id',
						'value' => $odoo_order_id,
						'compare' => '=',
					),
				),
				'return' => 'ids',
			);
			$existing_orders = wc_get_orders( $args );

			if ( ! empty( $existing_orders ) ) {
				$existing_order_id = absint( $existing_orders[0] );
				$logger->info( sprintf( 'Bulk import: Order %d already exists as WC order %d, skipping', $odoo_order_id, $existing_order_id ), 'order-import' );
				return array(
					'skipped' => true,
					'wc_order_id' => $existing_order_id,
					'reason' => 'already_exists',
				);
			}

			// Validate order data structure
			if ( ! is_array( $odoo_order ) || empty( $odoo_order ) ) {
				/* translators: %d: Odoo order ID */
				return new WP_Error( 'invalid_data', sprintf( __( 'Invalid order data structure for order %d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $odoo_order_id ) );
			}

			// Middleware order_for_wc format (billing, shipping, line_items with WC product_id) — handled by order import class.
			$is_order_for_wc = isset( $odoo_order['line_items'] ) && is_array( $odoo_order['line_items'] ) && isset( $odoo_order['billing'] ) && is_array( $odoo_order['billing'] );
			if ( $is_order_for_wc && class_exists( 'ERP7Sync_Order_Import' ) ) {
				$order_import = new ERP7Sync_Order_Import();
				return $order_import->create_order_from_order_for_wc( $odoo_order_id, $odoo_order, $logger );
			}

			// Extract order lines and process products (same logic as ajax_import_orders)
			$order_lines = isset( $odoo_order['order_line'] ) ? $odoo_order['order_line'] : array();
			if ( ! is_array( $order_lines ) ) {
				$order_lines = array();
			}

			// Get tax-inclusive setting
			$unified_settings = get_option( 'erp7sync_integration_settings', array() );
			$order_sync_tax_included = ( $unified_settings['order_sync_tax_included'] ?? 'no' ) === 'yes';
			
			// Get tax information early
			$odoo_amount_untaxed = isset( $odoo_order['amount_untaxed'] ) ? floatval( $odoo_order['amount_untaxed'] ) : 0;
			$odoo_amount_tax = isset( $odoo_order['amount_tax'] ) ? floatval( $odoo_order['amount_tax'] ) : 0;
			$odoo_amount_total = isset( $odoo_order['amount_total'] ) ? floatval( $odoo_order['amount_total'] ) : 0;
			$tax_percentage = 0;
			if ( $odoo_amount_untaxed > 0 && $odoo_amount_tax > 0 ) {
				$tax_percentage = ( $odoo_amount_tax / $odoo_amount_untaxed ) * 100;
			}

			// Resolve products locally only: existing WC by Odoo meta, or stub from sale.order.line (webhook payload).
			// No $api->product import API / Node — order data is expected to be complete in the webhook.
			$line_product_cache = array();

			// Create WooCommerce order
			$wc_order = wc_create_order();
			if ( is_wp_error( $wc_order ) || ! $wc_order || ! is_a( $wc_order, 'WC_Order' ) ) {
				return new WP_Error( 'order_creation_failed', __( 'Failed to create WooCommerce order', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			}

			// Set customer if available
			$partner_data = isset( $odoo_order['partner'] ) && is_array( $odoo_order['partner'] ) ? $odoo_order['partner'] : array();
			if ( ! empty( $partner_data ) && isset( $partner_data['email'] ) && is_email( $partner_data['email'] ) ) {
				$user = get_user_by( 'email', $partner_data['email'] );
				if ( $user ) {
					$wc_order->set_customer_id( $user->ID );
				}
			}

			// Set order date
			if ( isset( $odoo_order['date_order'] ) && ! empty( $odoo_order['date_order'] ) ) {
				try {
					if ( class_exists( 'WC_DateTime' ) ) {
						$order_date = new WC_DateTime( $odoo_order['date_order'] );
						$wc_order->set_date_created( $order_date );
					}
				} catch ( Exception $e ) {
					// Ignore date errors
				}
			}

			// Add order items
			$items_added = 0;
			foreach ( $order_lines as $line ) {
				if ( ! is_array( $line ) ) {
					continue;
				}
				
				$odoo_product_id = 0;
				$odoo_template_id = 0;
				
				if ( isset( $line['product_id'] ) ) {
					$odoo_product_id = is_array( $line['product_id'] ) ? ( isset( $line['product_id'][0] ) ? absint( $line['product_id'][0] ) : 0 ) : absint( $line['product_id'] );
				}
				if ( isset( $line['product_template_id'] ) ) {
					$odoo_template_id = is_array( $line['product_template_id'] ) ? ( isset( $line['product_template_id'][0] ) ? absint( $line['product_template_id'][0] ) : 0 ) : absint( $line['product_template_id'] );
				}
				
				$cache_key = '';
				if ( $odoo_template_id > 0 ) {
					$cache_key = 't' . $odoo_template_id;
				} elseif ( $odoo_product_id > 0 ) {
					$cache_key = 'v' . $odoo_product_id;
				}

				$product = false;
				if ( $cache_key !== '' && isset( $line_product_cache[ $cache_key ] ) ) {
					$product = wc_get_product( $line_product_cache[ $cache_key ] );
				}
				if ( ! $product ) {
					$product = $this->find_wc_product_by_odoo_ids_for_order_import( $odoo_product_id, $odoo_template_id );
				}
				if ( ! $product ) {
					$product = $this->create_stub_product_from_sale_order_line_for_order_import( $line, $odoo_product_id, $odoo_template_id );
				}
				if ( $product && $cache_key !== '' ) {
					$line_product_cache[ $cache_key ] = $product->get_id();
				}

				if ( ! $product ) {
					continue;
				}
				
				$quantity = isset( $line['product_uom_qty'] ) ? absint( $line['product_uom_qty'] ) : ( isset( $line['quantity'] ) ? absint( $line['quantity'] ) : 1 );
				$price = isset( $line['price_unit'] ) ? floatval( $line['price_unit'] ) : ( isset( $line['price'] ) ? floatval( $line['price'] ) : $product->get_price() );
				
				// Handle tax-inclusive pricing
				$price_exclusive = $price;
				if ( $order_sync_tax_included && $tax_percentage > 0 ) {
					// Price from Odoo already includes tax, so extract tax-exclusive price
					$tax_rate_decimal = $tax_percentage / 100;
					$price_exclusive = $price / ( 1 + $tax_rate_decimal );
				}
				
				$item_id = $wc_order->add_product( $product, $quantity );
				if ( $item_id ) {
					$item = $wc_order->get_item( $item_id );
					if ( $item ) {
						// Set custom price - use tax-exclusive price for subtotal
						$line_subtotal = $price_exclusive * $quantity;
						$line_total = $line_subtotal;
						
						// Calculate tax for this item
						$line_subtotal_tax = 0;
						$line_total_tax = 0;
						if ( $order_sync_tax_included && $tax_percentage > 0 ) {
							// Tax is already included in the price, so calculate tax amount from the difference
							$line_subtotal_tax = ( $price * $quantity ) - $line_subtotal;
							$line_total_tax = $line_subtotal_tax;
						} elseif ( $tax_percentage > 0 && $odoo_amount_untaxed > 0 ) {
							// Tax-exclusive: calculate this item's share of the total tax (proportional to subtotal)
							$item_tax_share = ( $line_subtotal / $odoo_amount_untaxed ) * $odoo_amount_tax;
							$line_subtotal_tax = $item_tax_share;
							$line_total_tax = $item_tax_share;
						}
						
						$item->set_subtotal( $line_subtotal );
						$item->set_total( $line_total );
						$item->set_subtotal_tax( $line_subtotal_tax );
						$item->set_total_tax( $line_total_tax );
						$item->save();
						$items_added++;
					}
				}
			}
			
			if ( $items_added === 0 ) {
				$wc_order->delete( true );
				return new WP_Error( 'no_items', __( 'No valid items could be added to order', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			}

			// Set totals and tax — reload first so line totals are the Odoo amounts we just saved,
			// not the initial catalog price stamped by add_product().
			$wc_order->save();
			$wc_order = wc_get_order( $wc_order->get_id() );
			if ( ! $wc_order ) {
				return new WP_Error( 'order_reload_failed', __( 'Failed to reload WooCommerce order after import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			}

			$line_sum = 0.0;
			foreach ( $wc_order->get_items( 'line_item' ) as $item ) {
				$line_sum += (float) $item->get_total();
			}

			$odoo_amount_total = isset( $odoo_order['amount_total'] ) ? floatval( $odoo_order['amount_total'] ) : 0;
			if ( $odoo_amount_total <= 0 || ( $line_sum > 0 && $odoo_amount_total + 0.01 < $line_sum ) ) {
				$odoo_amount_total = $line_sum + max( 0, $odoo_amount_tax );
			}

			$wc_order->set_cart_tax( $odoo_amount_tax );
			$wc_order->set_shipping_total( 0 );
			$wc_order->set_shipping_tax( 0 );
			$wc_order->set_discount_total( 0 );
			$wc_order->set_discount_tax( 0 );
			$wc_order->set_total( $odoo_amount_total );
			$wc_order->save();
			// Do not call calculate_totals() after forcing Odoo line/order amounts.

			// Add tax line item
			if ( $odoo_amount_tax > 0 && $tax_percentage > 0 ) {
				global $wpdb;
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Lookup WooCommerce tax rate by percentage.
				$tax_rate_percentage = round( $tax_percentage, 2 );
				$existing_rate = $wpdb->get_row( $wpdb->prepare(
					"SELECT tax_rate_id, tax_rate_name FROM {$wpdb->prefix}woocommerce_tax_rates WHERE tax_rate = %s LIMIT 1",
					$tax_rate_percentage
				) );
				
				if ( $existing_rate ) {
					$tax_rate_id = $existing_rate->tax_rate_id;
					/* translators: %s: tax rate percentage */
					$tax_label = $existing_rate->tax_rate_name ? $existing_rate->tax_rate_name : sprintf( __( 'GST %s%%', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $tax_rate_percentage );
				} else {
					$tax_rate_data = array(
						'tax_rate_country' => '',
						'tax_rate_state' => '',
						'tax_rate' => $tax_rate_percentage,
						/* translators: %s: tax rate percentage */
						'tax_rate_name' => sprintf( __( 'GST %s%%', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $tax_rate_percentage ),
						'tax_rate_priority' => 1,
						'tax_rate_compound' => 0,
						'tax_rate_shipping' => 1,
						'tax_rate_order' => 0,
						'tax_rate_class' => '',
					);
					$tax_rate_id = WC_Tax::_insert_tax_rate( $tax_rate_data );
					$tax_label = $tax_rate_data['tax_rate_name'];
					WC_Cache_Helper::invalidate_cache_group( 'taxes' );
				}
				
				$tax_rate_obj = WC_Tax::_get_tax_rate( $tax_rate_id, OBJECT );
				$rate_code = $tax_rate_obj ? WC_Tax::get_rate_code( $tax_rate_obj ) : 'TAX-' . $tax_rate_id;
				$is_compound = $tax_rate_obj ? WC_Tax::is_compound( $tax_rate_obj ) : false;
				
				$tax_item = new WC_Order_Item_Tax();
				$tax_item->set_rate_id( $tax_rate_id );
				$tax_item->set_tax_total( $odoo_amount_tax );
				$tax_item->set_shipping_tax_total( 0 );
				$tax_item->set_label( $tax_label );
				$tax_item->set_rate_code( $rate_code );
				$tax_item->set_compound( $is_compound );
				$tax_item->set_rate_percent( $tax_rate_percentage );
				$wc_order->add_item( $tax_item );
				// phpcs:enable
			}

			// IMPORTANT: Set Odoo meta BEFORE setting status to prevent export hooks from firing
			// Save order first to get the order ID
			$wc_order->save();
			$wc_order_id = $wc_order->get_id();
			
			// Set Odoo meta immediately to mark order as imported/synced
			// IMPORTANT: Set _odoo_imported flag to prevent export hooks from firing
			if ( function_exists( 'erp7sync_update_order_meta' ) ) {
				erp7sync_update_order_meta( $wc_order, '_erp7sync_order_id', $odoo_order_id );
				erp7sync_update_order_meta( $wc_order, '_erp7sync_synced', 'yes' );
				erp7sync_update_order_meta( $wc_order, '_erp7sync_synced_date', current_time( 'mysql' ) );
				erp7sync_update_order_meta( $wc_order, '_erp7sync_imported', 'yes' ); // Mark as imported to skip export hooks
			} else {
				$wc_order->update_meta_data( '_erp7sync_order_id', $odoo_order_id );
				$wc_order->update_meta_data( '_erp7sync_synced', 'yes' );
				$wc_order->update_meta_data( '_erp7sync_synced_date', current_time( 'mysql' ) );
				$wc_order->update_meta_data( '_erp7sync_imported', 'yes' ); // Mark as imported to skip export hooks
				$wc_order->save();
			}
			
			// Now set order status based on Odoo order state mapping
			// Since meta is already set, hooks will see the order as synced and skip export
			$odoo_state = isset( $odoo_order['state'] ) ? $odoo_order['state'] : '';
			if ( ! empty( $odoo_state ) ) {
				$unified_settings = get_option( 'erp7sync_integration_settings', array() );
				$order_status_mapping = $unified_settings['order_status_mapping'] ?? array();
				
				if ( ! empty( $order_status_mapping[ $odoo_state ] ) ) {
					$mapped_status = $order_status_mapping[ $odoo_state ];
					// Remove 'wc-' prefix if present (WooCommerce statuses can be stored with or without prefix)
					$mapped_status = str_replace( 'wc-', '', $mapped_status );
					/* translators: %s: Odoo order state */
					$wc_order->update_status( $mapped_status, sprintf( __( 'Order status set from Odoo state: %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $odoo_state ) );
					$logger->info( sprintf( 'Bulk import: Set order status to "%s" based on Odoo state "%s"', $mapped_status, $odoo_state ), 'order-import' );
				} else {
					// No mapping found, use default (pending payment)
					$default_status = 'pending';
					/* translators: %s: Odoo order state */
					$wc_order->update_status( $default_status, sprintf( __( 'Order status defaulted (no mapping for Odoo state: %s)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $odoo_state ) );
					$logger->info( sprintf( 'Bulk import: No status mapping found for Odoo state "%s", using default "%s"', $odoo_state, $default_status ), 'order-import' );
				}
			}

			return array(
				'wc_order_id' => $wc_order_id,
				'imported' => true,
			);

		} catch ( Exception $e ) {
			/* translators: %s: error message */
			return new WP_Error( 'import_exception', sprintf( __( 'Exception importing order: %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $e->getMessage() ) );
		}
	}

	/**
	 * Shared order import starter (same flow as product import: fetch all IDs, enqueue to API queue, schedule cron).
	 *
	 * @param string $nonce Nonce value for security verification.
	 * @return array|WP_Error Result of import process.
	 */
	private function start_order_import_process( $nonce = '' ) {
		$logger = new ERP7Sync_Logger();

		try {
			$logger->info( 'Order import: start_order_import_process invoked', 'order-import' );
			if ( empty( $nonce ) || ( ! wp_verify_nonce( $nonce, 'erp7sync_nonce' ) && ! wp_verify_nonce( $nonce, 'wp_rest' ) ) ) {
				$logger->warning( 'Order import: Nonce failed validation', 'order-import' );
				return new WP_Error( 'security_check_failed', __( 'Security check failed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			}

			if ( ! current_user_can( 'manage_options' ) ) {
				$logger->error( 'Order import: Permission denied for user ' . get_current_user_id(), 'order-import' );
				return new WP_Error( 'permission_denied', __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			}

			// Check if import is already running (same as product import).
			$is_running = get_option( 'erp7sync_order_import_running', false );
			if ( $is_running ) {
				$queue_size  = 0;
				$awaiting    = 0;
				if ( class_exists( 'ERP7Sync_Api_Queue' ) ) {
					$api_queue  = new ERP7Sync_Api_Queue();
					$queue_size = $api_queue->count_pending( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT );
					$awaiting   = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT, ERP7Sync_Api_Queue::STATUS_AWAITING_WEBHOOK );
				}
				$remaining = (int) get_option( 'erp7sync_order_import_remaining', 0 );
				if ( $queue_size > 0 || $awaiting > 0 || $remaining > 0 ) {
					$logger->info( sprintf( 'Order import: Already running with %d pending, %d awaiting webhook, %d remaining', $queue_size, $awaiting, $remaining ), 'order-import' );
					if ( ! wp_next_scheduled( 'erp7sync_process_api_queue_all' ) ) {
						wp_schedule_single_event( time() + 5, 'erp7sync_process_api_queue_all' );
					}
					if ( ! defined( 'DOING_CRON' ) && ! defined( 'WP_INSTALLING' ) ) {
						spawn_cron();
					}
					return array(
						'message'         => __( 'Import is already running. Processing will continue in the background.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						'count'           => (int) get_option( 'erp7sync_order_import_count', 0 ),
						'remaining'       => $remaining,
						'already_running' => true,
					);
				}
				// Stale: no jobs left, clean up.
				$logger->warning( 'Order import: Marked as running but no jobs in queue, cleaning up', 'order-import' );
				update_option( 'erp7sync_order_import_running', false );
				update_option( 'erp7sync_order_import_count', 0 );
				update_option( 'erp7sync_order_import_remaining', 0 );
			}

			$logger->info( 'Order import: Starting import process', 'order-import' );

			$api_url = erp7sync_get_setting( 'api_url', '' );
			if ( empty( $api_url ) ) {
				$logger->error( 'Order import: API URL is not configured', 'order-import' );
				return new WP_Error( 'missing_api_url', __( 'API URL is not configured. Please configure it in the API Settings tab.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			}

			$unified_settings         = get_option( 'erp7sync_integration_settings', array() );
			$order_odoo_to_wc_enabled = ( $unified_settings['order_odoo_to_wc_enabled'] ?? 'yes' ) === 'yes';
			if ( ! $order_odoo_to_wc_enabled ) {
				$logger->error( 'Order import: Odoo → WooCommerce is disabled in settings', 'order-import' );
				return new WP_Error( 'import_disabled', __( 'Odoo → WooCommerce is disabled in settings. Enable it in Orders settings.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			}

			if ( ! class_exists( 'ERP7Sync_API' ) ) {
				$logger->error( 'Order import: ERP7Sync_API class not found', 'order-import' );
				return new WP_Error( 'api_unavailable', __( 'API class not available', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			}

			$api        = new ERP7Sync_API();
			$conditions = array( array( 'state', 'in', array( 'cancel', 'draft', 'sale', 'sent' ) ) );
			$batch_size = isset( $unified_settings['order_import_batch_size'] ) ? absint( $unified_settings['order_import_batch_size'] ) : 50;
			$batch_size = max( 1, min( 250, $batch_size ) );

			$logger->info( 'Order import: Fetching order IDs from Odoo (same flow as product import)', 'order-import' );

			// Fetch all order IDs. Prefer a single-call fetch (limit=0) when supported,
			// otherwise fall back to paginated fetching.
			$all_order_ids = array();
			$single_call_ok = false;
			if ( method_exists( $api, 'get_sale_order_ids_for_import' ) ) {
				$single = $api->get_sale_order_ids_for_import( $conditions, 0, 0 );
				if ( is_wp_error( $single ) ) {
					$logger->warning( 'Order import: Single-call order ID fetch failed, falling back to paginated fetch - ' . $single->get_error_message(), 'order-import' );
				} else {
					$single_call_ok = true;
					foreach ( (array) $single as $id ) {
						$id = absint( $id );
						if ( $id > 0 ) {
							$all_order_ids[] = $id;
						}
					}
				}
			}

			if ( ! $single_call_ok ) {
				$offset = 0;
				do {
					$order_ids = array();
					if ( method_exists( $api, 'get_sale_order_ids_for_import' ) ) {
						$order_ids = $api->get_sale_order_ids_for_import( $conditions, $batch_size, $offset );
					} else {
						$order_records = $api->search_records( 'sale.order', $conditions, $batch_size, $offset );
						if ( ! is_wp_error( $order_records ) && is_array( $order_records ) ) {
							foreach ( $order_records as $record ) {
								if ( is_array( $record ) && isset( $record['id'] ) ) {
									$order_ids[] = absint( $record['id'] );
								} elseif ( is_numeric( $record ) ) {
									$order_ids[] = absint( $record );
								}
							}
						}
					}
					if ( is_wp_error( $order_ids ) ) {
						$logger->error( 'Order import: Failed to fetch order IDs - ' . $order_ids->get_error_message(), 'order-import' );
						return new WP_Error( 'odoo_fetch_failed', $order_ids->get_error_message() );
					}
					foreach ( (array) $order_ids as $id ) {
						$id = is_numeric( $id ) ? absint( $id ) : ( is_array( $id ) && isset( $id['id'] ) ? absint( $id['id'] ) : 0 );
						if ( $id > 0 ) {
							$all_order_ids[] = $id;
						}
					}
					$offset += count( $order_ids );
				} while ( count( $order_ids ) >= $batch_size );
			}

			if ( empty( $all_order_ids ) ) {
				$logger->info( 'Order import: No orders found in Odoo', 'order-import' );
				return new WP_Error( 'no_orders', __( 'No orders found in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			}

			$total = count( $all_order_ids );
			$logger->info( sprintf( 'Order import: Found %d order IDs to import (queue mode)', $total ), 'order-import' );

			if ( ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
				$logger->error( 'Order import: ERP7Sync_Api_Queue class not found', 'order-import' );
				return new WP_Error( 'queue_unavailable', __( 'Queue system not available', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			}

			if ( function_exists( 'erp7sync_create_tables' ) ) {
				erp7sync_create_tables();
			}
			$api_queue = new ERP7Sync_Api_Queue();
			// Same as cron/product import: drop old completed/failed rows before enqueueing a new run.
			if ( method_exists( $api_queue, 'delete_completed_and_failed_for_type' ) ) {
				$cleared = $api_queue->delete_completed_and_failed_for_type( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT );
				if ( $cleared ) {
					$logger->info(
						sprintf(
							'Order import: removed %d completed/failed queue row(s) before new batch.',
							(int) $cleared
						),
						'order-import'
					);
				}
			}
			$enqueued  = 0;
			foreach ( $all_order_ids as $odoo_order_id ) {
				$odoo_order_id = absint( $odoo_order_id );
				if ( $odoo_order_id <= 0 ) {
					continue;
				}
				if ( false !== $api_queue->enqueue( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT, array( 'odoo_order_id' => $odoo_order_id ) ) ) {
					$enqueued++;
				}
			}

			if ( $enqueued <= 0 ) {
				$logger->warning( 'Order import: No valid order IDs enqueued', 'order-import' );
				return new WP_Error( 'no_valid_orders', __( 'No valid orders to import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			}

			update_option( 'erp7sync_order_import_running', true );
			update_option( 'erp7sync_order_import_count', $enqueued );
			update_option( 'erp7sync_order_import_remaining', $enqueued );

			if ( ! wp_next_scheduled( 'erp7sync_process_api_queue_all' ) ) {
				wp_schedule_single_event( time() + 5, 'erp7sync_process_api_queue_all' );
			}
			if ( ! defined( 'DOING_CRON' ) && ! defined( 'WP_INSTALLING' ) ) {
				spawn_cron();
			}

			return array(
				/* translators: %d: number of orders queued */
				'message'   => sprintf( __( 'Queued %d orders for import. Processing in background...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $enqueued ),
				'queued'    => $enqueued,
				'count'     => $enqueued,
				'remaining' => $enqueued,
			);
		} catch ( Exception $e ) {
			$logger->error( 'Order import: Exception - ' . $e->getMessage(), 'order-import' );
			/* translators: %s: error message */
			return new WP_Error( 'import_exception', sprintf( __( 'Import failed: %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $e->getMessage() ) );
		}
	}

	/**
	 * AJAX: Export Orders
	 */
	public function ajax_export_orders() {
		// Export runs in background via ERP7Sync_Order_Export; this handler returns immediately.
		// Initialize logger early for error logging
		$logger = null;
		try {
			if ( ! class_exists( 'ERP7Sync_Logger' ) ) {
				$plugin_dir = defined( 'ERP7SYNC_PLUGIN_DIR' ) ? ERP7SYNC_PLUGIN_DIR : plugin_dir_path( __FILE__ ) . '../';
				$logger_file = $plugin_dir . 'includes/class-odoo-wc-logger.php';
				if ( file_exists( $logger_file ) ) {
					require_once $logger_file;
				}
			}
			if ( class_exists( 'ERP7Sync_Logger' ) ) {
		$logger = new ERP7Sync_Logger();
			}
		} catch ( Throwable $e ) {
			$this->log_error( 'ERP7 Sync: Failed to initialize logger: ' . $e->getMessage() );
		}

		try {
			check_ajax_referer( 'erp7sync_nonce', 'nonce' );

			// Check permissions.
			if ( ! current_user_can( 'manage_options' ) ) {
				if ( $logger ) {
				$logger->error( 'Order export: Permission denied for user ' . get_current_user_id(), 'order-export' );
				}
				wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
				return;
			}

			erp7sync_ajax_deny_unless_feature( 'orders' );

			// Master switch: WooCommerce → Odoo must be enabled.
			$unified_settings = get_option( 'erp7sync_integration_settings', array() );
			$order_wc_to_odoo_enabled = ( $unified_settings['order_wc_to_odoo_enabled'] ?? 'yes' ) === 'yes';
			if ( ! $order_wc_to_odoo_enabled ) {
				if ( $logger ) {
					$logger->warning( 'Order export: WooCommerce → Odoo is disabled in Orders settings', 'order-export' );
				}
				wp_send_json_error( array( 'message' => __( 'Order export to Odoo is disabled. Enable "WooCommerce → Odoo" in Orders settings.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
				return;
			}

			// Check if already running.
			if ( get_option( 'erp7sync_order_export_running', false ) ) {
				$logger->warning( 'Order export: Already running', 'order-export' );
				wp_send_json_error( array( 'message' => __( 'Export is already running', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			}

			if ( $logger ) {
			$logger->info( 'Order export: Starting export process', 'order-export' );
			}

			// Check if WooCommerce is active
			if ( ! class_exists( 'WooCommerce' ) ) {
				$error_msg = __( 'WooCommerce is not active', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				if ( $logger ) {
					$logger->error( 'Order export: ' . $error_msg, 'order-export' );
				}
				wp_send_json_error( array( 'message' => $error_msg ) );
				return;
			}

			// Check API URL is configured.
			if ( ! function_exists( 'erp7sync_get_setting' ) ) {
				$error_msg = __( 'Plugin helper functions not loaded. Please refresh the page.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				if ( $logger ) {
					$logger->error( 'Order export: ' . $error_msg, 'order-export' );
				}
				wp_send_json_error( array( 'message' => $error_msg ) );
				return;
			}
			
			$api_url = erp7sync_get_setting( 'api_url', '' );
			if ( empty( $api_url ) ) {
				$error_msg = __( 'API URL is not configured. Please configure it in the API Settings tab.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				if ( $logger ) {
				$logger->error( 'Order export: ' . $error_msg, 'order-export' );
				}
				wp_send_json_error( array( 'message' => $error_msg ) );
				return;
			}

			// Get unsynced orders.
			// IMPORTANT: Only include orders that do NOT have an Odoo order ID yet.
			// This prevents recreating duplicate Odoo orders on repeated manual exports.
			$args = array(
				'limit' => 1000, // Increased from 500 to handle larger batches
				// Removed 30-day limit to allow syncing all orders
				'orderby' => 'date',
				'order' => 'ASC',
				'meta_query' => array(
					'relation' => 'OR',
					array(
						'key' => '_erp7sync_order_id',
						'compare' => 'NOT EXISTS',
					),
					array(
						'key' => '_erp7sync_order_id',
						'value' => '',
						'compare' => '=',
					),
				),
			);

			// Get all unsynced orders in batches (handle more than 1000 orders)
			$all_order_ids = array();
			$batch_size = 1000;
			$page = 1;
			
			do {
				$args['limit'] = $batch_size;
				$args['paged'] = $page;
				
				$orders = wc_get_orders( $args );
				
				if ( ! empty( $orders ) && is_array( $orders ) ) {
					$batch_ids = array_map(
						function ( $order ) {
							return $order->get_id();
						},
						$orders
					);
					$all_order_ids = array_merge( $all_order_ids, $batch_ids );
					$page++;
				} else {
					break;
				}
			} while ( count( $orders ) === $batch_size );
			
			$order_ids = array_unique( $all_order_ids ); // Remove duplicates

			if ( 0 === count( $order_ids ) ) {
				if ( $logger ) {
					$logger->info( 'Order export: No unsynced orders found', 'order-export' );
				}
				wp_send_json_error( array( 'message' => __( 'No orders to export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
				return;
			}

			if ( $logger ) {
				$logger->info( 'Order export: Found ' . count( $order_ids ) . ' unsynced orders to export', 'order-export' );
			}

			// Enqueue each order to API queue table for background processing.
			if ( ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
				$error_msg = __( 'API queue not found. Please reinstall the plugin.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				if ( $logger ) {
					$logger->error( 'Order export: ' . $error_msg, 'order-export' );
				}
				wp_send_json_error( array( 'message' => $error_msg ) );
				return;
			}

			$total = count( $order_ids );
			update_option( 'erp7sync_order_export_running', true );
			update_option( 'erp7sync_order_export_count', $total );
			update_option( 'erp7sync_order_export_remaining', $total );
			update_option( 'erp7sync_order_export_successful', 0 );
			delete_option( 'erp7sync_order_export_stop' );

			$api_queue = new ERP7Sync_Api_Queue();
			foreach ( $order_ids as $order_id ) {
				$api_queue->enqueue( ERP7Sync_Api_Queue::TYPE_ORDER_EXPORT, array( 'order_id' => absint( $order_id ) ) );
			}

			// Trigger API queue dispatcher (cron) so export starts within seconds.
			wp_schedule_single_event( time() + 5, 'erp7sync_process_api_queue_all' );
			if ( ! defined( 'DOING_CRON' ) && ! defined( 'WP_INSTALLING' ) ) {
				spawn_cron();
			}

			if ( $logger ) {
				$logger->info( 'Order export: Queued ' . $total . ' orders in API queue for background export', 'order-export' );
			}

			wp_send_json_success(
				array(
					'message' => sprintf(
						/* translators: %d: number of orders */
						__( 'Export started in background. %d orders queued. Progress will update below.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						$total
					),
					'successful' => 0,
					'skipped' => 0,
					'failed' => 0,
					'total' => $total,
					'count' => $total,
					'background' => true,
				)
			);

		} catch ( Exception $e ) {
			$error_msg = $e->getMessage();
			$error_file = $e->getFile();
			$error_line = $e->getLine();
			if ( $logger ) {
				$logger->error( sprintf( 'Order export: Exception in %s:%d - %s | Trace: %s', $error_file, $error_line, $error_msg, $e->getTraceAsString() ), 'order-export' );
			} else {
				$this->log_error( sprintf( 'ERP7 Sync: Order export exception in %s:%d - %s', $error_file, $error_line, $error_msg ) );
			}
			update_option( 'erp7sync_order_export_running', false );
			wp_send_json_error(
				array(
					/* translators: 1: error message, 2: file name, 3: line number */
					'message' => sprintf( __( 'Export failed: %1$s (File: %2$s, Line: %3$d)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $error_msg, basename( $error_file ), $error_line ),
					'error' => $error_msg,
				)
			);
		} catch ( Error $e ) {
			// Catch PHP 7+ fatal errors
			$error_msg = $e->getMessage();
			$error_file = $e->getFile();
			$error_line = $e->getLine();
			if ( $logger ) {
				$logger->error( sprintf( 'Order export: Fatal error in %s:%d - %s', $error_file, $error_line, $error_msg ), 'order-export' );
			} else {
				$this->log_error( sprintf( 'ERP7 Sync: Order export fatal error in %s:%d - %s', $error_file, $error_line, $error_msg ) );
			}
			update_option( 'erp7sync_order_export_running', false );
			wp_send_json_error(
				array(
					/* translators: 1: error message, 2: file name, 3: line number */
					'message' => sprintf( __( 'Fatal error: %1$s (File: %2$s, Line: %3$d)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $error_msg, basename( $error_file ), $error_line ),
					'error' => $error_msg,
				)
			);
		} catch ( Throwable $e ) {
			// Catch any other throwable (PHP 7+)
			$error_msg = $e->getMessage();
			$error_file = $e->getFile();
			$error_line = $e->getLine();
			if ( $logger ) {
				$logger->error( sprintf( 'Order export: Throwable error in %s:%d - %s', $error_file, $error_line, $error_msg ), 'order-export' );
			} else {
				$this->log_error( sprintf( 'ERP7 Sync: Order export throwable error in %s:%d - %s', $error_file, $error_line, $error_msg ) );
			}
			update_option( 'erp7sync_order_export_running', false );
			wp_send_json_error(
				array(
					/* translators: 1: error message, 2: file name, 3: line number */
					'message' => sprintf( __( 'Error: %1$s (File: %2$s, Line: %3$d)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $error_msg, basename( $error_file ), $error_line ),
					'error' => $error_msg,
				)
			);
		}
	}

	/**
	 * AJAX: Wake order export processor so it starts within seconds (avoids waiting for cron).
	 * Runs the processor directly in this request so it works when loopback (wp_remote_post to self) fails (e.g. Local).
	 */
	public function ajax_wake_order_export() {
		$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
		if ( empty( $nonce ) || ! wp_verify_nonce( $nonce, 'erp7sync_nonce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			return;
		}
		if ( ! get_option( 'erp7sync_order_export_running', false ) ) {
			wp_send_json_success( array( 'woke' => false, 'message' => __( 'No export running', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			return;
		}
		// Run API queue processor so at least one batch runs in this request (avoids waiting for cron).
		if ( class_exists( 'ERP7Sync_Cron' ) ) {
			$cron = new ERP7Sync_Cron();
			$cron->process_api_queue();
		}
		wp_send_json_success( array( 'woke' => true ) );
	}

	/**
	 * AJAX: Stop Order Export (clears queue and resets state)
	 */
	public function ajax_stop_order_export() {
		$logger = new ERP7Sync_Logger();

		$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
		if ( empty( $nonce ) || ! wp_verify_nonce( $nonce, 'erp7sync_nonce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		try {
			// Set stop flag first
			update_option( 'erp7sync_order_export_stop', true );

			// Clear API queue table (order_export rows)
			$deleted_api_queue = 0;
			if ( class_exists( 'ERP7Sync_Api_Queue' ) ) {
				$api_queue = new ERP7Sync_Api_Queue();
				$deleted_api_queue = $api_queue->delete_pending_by_type( ERP7Sync_Api_Queue::TYPE_ORDER_EXPORT );
			}

			// Clear legacy WP_Background_Process batches from options (if any)
			global $wpdb;
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Clear background-process batch options.
			$action = 'odoo_wc_order_export';
			$prefix = 'wp';
			$identifier = $prefix . '_' . $action;
			$key_pattern = $wpdb->esc_like( $identifier . '_batch_' ) . '%';
			$deleted_batches = $wpdb->query( $wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
				$key_pattern
			) );
			delete_site_transient( $identifier . '_process_lock' );
			$cron_hook = $identifier . '_cron';
			wp_clear_scheduled_hook( $cron_hook );
			$timestamp = wp_next_scheduled( $cron_hook );
			if ( $timestamp ) {
				wp_unschedule_event( $timestamp, $cron_hook );
			}
			if ( class_exists( 'ERP7Sync_Order_Export' ) ) {
				$processor = new ERP7Sync_Order_Export();
				if ( method_exists( $processor, 'cancel_process' ) ) {
					$processor->cancel_process();
				}
			}

			// phpcs:enable

			wp_clear_scheduled_hook( 'erp7sync_process_api_queue_all' );

			// Reset all status flags
			update_option( 'erp7sync_order_export_running', false );
			update_option( 'erp7sync_order_export_remaining', 0 );
			update_option( 'erp7sync_order_export_count', 0 );
			update_option( 'erp7sync_order_export_successful', 0 );
			update_option( 'erp7sync_order_export_completed_at', current_time( 'mysql' ) );
			delete_option( 'erp7sync_order_export_stop' );

			$logger->info( sprintf( 'Order export stopped. Cleared %d API queue row(s), %d legacy batch(es).', $deleted_api_queue, $deleted_batches ), 'order-export' );

			wp_send_json_success(
				array(
					'message' => __( 'Order export stopped and queue cleared.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				)
			);
		} catch ( Exception $e ) {
			$logger->error( 'Order export stop: Exception - ' . $e->getMessage(), 'order-export' );
			/* translators: %s: Error message */
			wp_send_json_error(
				array(
					/* translators: %s: Error message */
					'message' => sprintf( __( 'Failed to stop export: %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $e->getMessage() ),
				)
			);
		}
	}

	/**
	 * AJAX: Get Sync Progress
	 */
	public function ajax_get_sync_progress() {
		$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
		if ( empty( $nonce ) || ! wp_verify_nonce( $nonce, 'erp7sync_nonce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		$type = sanitize_text_field( wp_unslash( $_POST['type'] ?? '' ) );

		switch ( $type ) {
			case 'product_import':
				$total     = (int) get_option( 'erp7sync_product_import_count', 0 );
				$remaining = (int) get_option( 'erp7sync_product_import_remaining', 0 );
				$running   = get_option( 'erp7sync_product_import_running', false );
				$failed    = 0;

				// Prefer live queue numbers so progress always matches table state.
				if ( class_exists( 'ERP7Sync_Api_Queue' ) ) {
					$api_queue     = new ERP7Sync_Api_Queue();
					$pending       = $api_queue->count_pending( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT );
					$processing    = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, ERP7Sync_Api_Queue::STATUS_PROCESSING );
					$awaiting      = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, ERP7Sync_Api_Queue::STATUS_AWAITING_WEBHOOK );
					$completed_live = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, ERP7Sync_Api_Queue::STATUS_COMPLETED );
					$failed        = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, ERP7Sync_Api_Queue::STATUS_FAILED );

					$total     = $pending + $processing + $awaiting + $completed_live + $failed;
					$remaining = max( 0, $pending + $processing + $awaiting );
					$running   = $remaining > 0;

					// Keep options aligned with queue-derived status to avoid stale UI on refresh.
					update_option( 'erp7sync_product_import_running', $running );
					update_option( 'erp7sync_product_import_remaining', $remaining );
					if ( ! $running && $total > 0 ) {
						update_option( 'erp7sync_product_import_completed_at', current_time( 'mysql' ) );
					}
				}
				break;
			case 'customer_export':
				$total     = (int) get_option( 'erp7sync_customer_export_count', 0 );
				$remaining = (int) get_option( 'erp7sync_customer_export_remaining', 0 );
				$running   = get_option( 'erp7sync_customer_export_running', false );
				$failed    = 0;

				if ( class_exists( 'ERP7Sync_Api_Queue' ) ) {
					$api_queue = new ERP7Sync_Api_Queue();
					$pending   = $api_queue->count_pending( ERP7Sync_Api_Queue::TYPE_CUSTOMER_EXPORT );
					$awaiting  = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_CUSTOMER_EXPORT, ERP7Sync_Api_Queue::STATUS_AWAITING_WEBHOOK );
					$completed_live = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_CUSTOMER_EXPORT, ERP7Sync_Api_Queue::STATUS_COMPLETED );
					$failed    = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_CUSTOMER_EXPORT, ERP7Sync_Api_Queue::STATUS_FAILED );
					$total     = $pending + $awaiting + $completed_live + $failed;
					$remaining = max( 0, $total - $completed_live - $failed );
					$running   = ( $pending + $awaiting ) > 0;
				}
				break;
			case 'order_export':
				$total = (int) get_option( 'erp7sync_order_export_count', 0 );
				$remaining = (int) get_option( 'erp7sync_order_export_remaining', 0 );
				$running = get_option( 'erp7sync_order_export_running', false );
				
				// Auto-fix stale running flag when there is nothing left to process.
				if ( $running && $total > 0 && $remaining <= 0 ) {
					update_option( 'erp7sync_order_export_running', false );
					update_option( 'erp7sync_order_export_completed_at', current_time( 'mysql' ) );
					$running = false;
				}
				break;
			case 'order_import':
				$total = (int) get_option( 'erp7sync_order_import_count', 0 );
				$remaining = (int) get_option( 'erp7sync_order_import_remaining', 0 );
				$running = get_option( 'erp7sync_order_import_running', false );
				if ( $running && $total > 0 && $remaining <= 0 ) {
					update_option( 'erp7sync_order_import_running', false );
					update_option( 'erp7sync_order_import_completed_at', current_time( 'mysql' ) );
					$running = false;
				}
				break;
			default:
				wp_send_json_error( array( 'message' => __( 'Invalid sync type', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		$completed = $total - $remaining;

		$data = array(
			'total'    => $total,
			'completed' => $completed,
			'remaining' => $remaining,
			'running'  => (bool) $running,
			'progress' => $total > 0 ? round( ( $completed / $total ) * 100 ) : 0,
		);
		if ( in_array( $type, array( 'customer_export', 'product_import' ), true ) && isset( $failed ) ) {
			$data['failed'] = (int) $failed;
		}

		wp_send_json_success( $data );
	}

	/**
	 * AJAX: Clear All Queues and Running Processes
	 * 
	 * Clears all background process queues, running flags, progress counters,
	 * process locks, and scheduled cron events for all sync operations.
	 */
	public function ajax_clear_all_queues() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			return;
		}

		$logger = new ERP7Sync_Logger();
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Clear queue tables and batch options.
		
		try {
			$cleared_items = array();
			
			// 1. Clear Product Import queues and status
			$product_import_identifier = 'wp_odoo_wc_product_import';
			$key_pattern = $wpdb->esc_like( $product_import_identifier . '_batch_' ) . '%';
			$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $key_pattern ) );
			$cleared_items[] = sprintf( 'Product Import: %d batch(es)', $deleted );
			delete_site_transient( $product_import_identifier . '_process_lock' );
			delete_option( 'erp7sync_product_import_running' );
			delete_option( 'erp7sync_product_import_count' );
			delete_option( 'erp7sync_product_import_remaining' );
			delete_option( 'erp7sync_product_import_stop' );
			delete_option( 'erp7sync_product_import_last_sync' );
			delete_option( 'erp7sync_product_import_completed_at' );
			wp_clear_scheduled_hook( $product_import_identifier . '_cron' );
			if ( class_exists( 'ERP7Sync_Product_Import' ) ) {
				$processor = new ERP7Sync_Product_Import();
				if ( method_exists( $processor, 'cancel_process' ) ) {
					$processor->cancel_process();
				}
			}
			
			// 2. Clear Order Export queues and status
			$order_export_identifier = 'wp_odoo_wc_order_export';
			$key_pattern = $wpdb->esc_like( $order_export_identifier . '_batch_' ) . '%';
			$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $key_pattern ) );
			$cleared_items[] = sprintf( 'Order Export: %d batch(es)', $deleted );
			delete_site_transient( $order_export_identifier . '_process_lock' );
			delete_option( 'erp7sync_order_export_running' );
			delete_option( 'erp7sync_order_export_count' );
			delete_option( 'erp7sync_order_export_remaining' );
			delete_option( 'erp7sync_order_export_successful' );
			delete_option( 'erp7sync_order_export_stop' );
			delete_option( 'erp7sync_order_export_last_sync' );
			delete_option( 'erp7sync_order_export_completed_at' );
			wp_clear_scheduled_hook( $order_export_identifier . '_cron' );
			if ( class_exists( 'ERP7Sync_Order_Export' ) ) {
				$processor = new ERP7Sync_Order_Export();
				if ( method_exists( $processor, 'cancel_process' ) ) {
					$processor->cancel_process();
				}
			}
			
			// 3. Clear Customer Export queues and status
			$customer_export_identifier = 'wp_odoo_wc_customer_export';
			$key_pattern = $wpdb->esc_like( $customer_export_identifier . '_batch_' ) . '%';
			$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $key_pattern ) );
			$cleared_items[] = sprintf( 'Customer Export: %d batch(es)', $deleted );
			delete_site_transient( $customer_export_identifier . '_process_lock' );
			$this->clear_customer_export_status();
			
			// 4. Clear Real-Time Sync queues and status
			$realtime_sync_identifier = 'wp_odoo_wc_realtime_sync';
			$key_pattern = $wpdb->esc_like( $realtime_sync_identifier . '_batch_' ) . '%';
			$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $key_pattern ) );
			$cleared_items[] = sprintf( 'Real-Time Sync: %d batch(es)', $deleted );
			delete_site_transient( $realtime_sync_identifier . '_process_lock' );
			delete_option( 'erp7sync_realtime_sync_running' );
			delete_option( 'erp7sync_realtime_sync_count' );
			delete_option( 'erp7sync_realtime_sync_remaining' );
			delete_option( 'erp7sync_realtime_sync_processed' );
			delete_option( 'erp7sync_realtime_sync_type' );
			delete_option( 'erp7sync_realtime_sync_stop' );
			wp_clear_scheduled_hook( $realtime_sync_identifier . '_cron' );
			if ( class_exists( 'ERP7Sync_Realtime_Sync' ) ) {
				$processor = new ERP7Sync_Realtime_Sync();
				if ( method_exists( $processor, 'cancel_process' ) ) {
					$processor->cancel_process();
				}
			}
			
			// 5. Clear Order Import status (if exists)
			delete_option( 'erp7sync_order_import_running' );
			delete_option( 'erp7sync_order_import_count' );
			delete_option( 'erp7sync_order_import_remaining' );
			delete_option( 'erp7sync_order_import_completed_at' );
			
			// 6. Clear Queue System tables (jobs, batches, failed_jobs)
			if ( class_exists( 'ERP7Sync_Queue' ) ) {
				$jobs_table = esc_sql( erp7sync_db_table( 'odoo_wc_jobs' ) );
				$batches_table = esc_sql( erp7sync_db_table( 'odoo_wc_batches' ) );
				$failed_jobs_table = esc_sql( erp7sync_db_table( 'odoo_wc_failed_jobs' ) );
				
				// Check if tables exist
				$jobs_exists = $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $jobs_table ) );
				$batches_exists = $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $batches_table ) );
				$failed_exists = $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $failed_jobs_table ) );
				
				if ( $jobs_exists ) {
					$deleted_jobs = $wpdb->query( "DELETE FROM `{$jobs_table}`" );
					$cleared_items[] = sprintf( 'Queue Jobs: %d job(s)', $deleted_jobs );
				}
				
				if ( $batches_exists ) {
					$deleted_batches = $wpdb->query( "DELETE FROM `{$batches_table}`" );
					$cleared_items[] = sprintf( 'Queue Batches: %d batch(es)', $deleted_batches );
				}
				
				if ( $failed_exists ) {
					$deleted_failed = $wpdb->query( "DELETE FROM `{$failed_jobs_table}`" );
					$cleared_items[] = sprintf( 'Failed Jobs: %d job(s)', $deleted_failed );
				}
				
				// Clear batch callbacks stored in transients
				$callback_pattern = $wpdb->esc_like( 'erp7sync_batch_callbacks_' ) . '%';
				$deleted_callbacks = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $callback_pattern ) );
				if ( $deleted_callbacks > 0 ) {
					$cleared_items[] = sprintf( 'Batch Callbacks: %d callback(s)', $deleted_callbacks );
				}
				
				// Clear bulk import progress
				delete_transient( 'erp7sync_bulk_import_progress' );
				
				$logger->info( 'Queue system tables cleared', 'queue' );
			}
			
			// 6. Clear any other background process batches (catch-all)
			$all_patterns = array(
				'%odoo_wc_%_batch_%',
				'%odoo_woocommerce_%_batch_%',
			);
			foreach ( $all_patterns as $pattern ) {
				$key_pattern = $wpdb->esc_like( $pattern );
				$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $key_pattern ) );
				if ( $deleted > 0 ) {
					$cleared_items[] = sprintf( 'Other processes: %d batch(es)', $deleted );
				}
			}
			
			// 7. Clear all process locks (transients)
			$transient_patterns = array(
				'odoo_wc_%_process_lock',
				'odoo_woocommerce_%_process_lock',
			);
			foreach ( $transient_patterns as $pattern ) {
				// Note: WordPress doesn't support LIKE for transients easily, so we'll clear known ones
				$known_locks = array(
					$product_import_identifier . '_process_lock',
					$order_export_identifier . '_process_lock',
					$customer_export_identifier . '_process_lock',
					$realtime_sync_identifier . '_process_lock',
				);
				foreach ( $known_locks as $lock ) {
					delete_site_transient( $lock );
				}
			}
			
			// 8. Clear scheduled cron events
			$cron_hooks = array(
				'erp7sync_sync_products',
				'erp7sync_sync_orders',
				'erp7sync_sync_customers',
				'erp7sync_import_orders',
				$product_import_identifier . '_cron',
				$order_export_identifier . '_cron',
				$customer_export_identifier . '_cron',
				$realtime_sync_identifier . '_cron',
			);
			foreach ( $cron_hooks as $hook ) {
				wp_clear_scheduled_hook( $hook );
				$timestamp = wp_next_scheduled( $hook );
				if ( $timestamp ) {
					wp_unschedule_event( $timestamp, $hook );
				}
			}
			
			$summary = implode( ', ', $cleared_items );
			$logger->info( sprintf( 'All queues and running processes cleared: %s', $summary ), 'system' );
			
			wp_send_json_success(
				array(
					'message' => __( 'All queues and running processes have been cleared successfully.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'details' => $cleared_items,
				)
			);

			// phpcs:enable
			
		} catch ( Exception $e ) {
			$logger->error( 'Clear all queues: Exception - ' . $e->getMessage(), 'system' );
			wp_send_json_error(
				array(
					/* translators: %s: error message */
					'message' => sprintf( __( 'Failed to clear queues: %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $e->getMessage() ),
				)
			);
		}
	}

	/**
	 * Find WC product by Odoo template/variation meta (no API).
	 *
	 * @param int $odoo_product_id  Odoo product.product id.
	 * @param int $odoo_template_id Odoo product.template id.
	 * @return WC_Product|false
	 */
	public function find_wc_product_by_odoo_ids_for_order_import( $odoo_product_id, $odoo_template_id ) {
		$odoo_product_id  = absint( $odoo_product_id );
		$odoo_template_id = absint( $odoo_template_id );
		if ( $odoo_product_id <= 0 && $odoo_template_id <= 0 ) {
			return false;
		}
		$product_args = array(
			'post_type'      => array( 'product', 'product_variation' ),
			'meta_query'     => array( 'relation' => 'OR' ),
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'post_status'    => 'any',
		);
		if ( $odoo_product_id > 0 ) {
			$product_args['meta_query'][] = array(
				'relation' => 'OR',
				array(
					'key'     => '_erp7sync_variation_id',
					'value'   => $odoo_product_id,
					'compare' => '=',
				),
				array(
					'key'     => '_odoo_variation_id',
					'value'   => $odoo_product_id,
					'compare' => '=',
				),
			);
		}
		if ( $odoo_template_id > 0 ) {
			$product_args['meta_query'][] = array(
				'relation' => 'OR',
				array(
					'key'     => '_erp7sync_product_id',
					'value'   => $odoo_template_id,
					'compare' => '=',
				),
				array(
					'key'     => '_odoo_product_id',
					'value'   => $odoo_template_id,
					'compare' => '=',
				),
			);
		}
		if ( count( $product_args['meta_query'] ) <= 1 ) {
			return false;
		}
		$posts = get_posts( $product_args );
		if ( empty( $posts ) ) {
			return false;
		}
		$product = wc_get_product( absint( $posts[0] ) );
		return ( $product && is_a( $product, 'WC_Product' ) ) ? $product : false;
	}

	/**
	 * Create a simple WC product from sale.order.line data (webhook payload) — no Node/API.
	 *
	 * @param array $line              Odoo line dict (name, price_unit, default_code, sku, …).
	 * @param int   $odoo_product_id   product.product id.
	 * @param int   $odoo_template_id  product.template id.
	 * @return WC_Product|false
	 */
	public function create_stub_product_from_sale_order_line_for_order_import( array $line, $odoo_product_id, $odoo_template_id ) {
		$odoo_product_id  = absint( $odoo_product_id );
		$odoo_template_id = absint( $odoo_template_id );

		$name = isset( $line['name'] ) ? trim( (string) $line['name'] ) : '';
		if ( $name !== '' ) {
			$name = preg_replace( '/\s*[\r\n].*$/s', '', $name );
			$name = sanitize_text_field( substr( $name, 0, 255 ) );
		}
		if ( $name === '' ) {
			if ( $odoo_product_id > 0 ) {
				$name = sprintf( /* translators: %d: Odoo product id */ __( 'Product (Odoo %d)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $odoo_product_id );
			} elseif ( $odoo_template_id > 0 ) {
				$name = sprintf( /* translators: %d: Odoo template id */ __( 'Product (Odoo tpl %d)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $odoo_template_id );
			} else {
				return false;
			}
		}

		$price = isset( $line['price_unit'] ) ? floatval( $line['price_unit'] ) : ( isset( $line['price'] ) ? floatval( $line['price'] ) : 0 );

		$sku = '';
		if ( ! empty( $line['default_code'] ) && is_string( $line['default_code'] ) ) {
			$sku = trim( $line['default_code'] );
		} elseif ( ! empty( $line['sku'] ) && is_string( $line['sku'] ) ) {
			$sku = trim( $line['sku'] );
		} elseif ( $odoo_product_id > 0 ) {
			$sku = 'odoo-var-' . $odoo_product_id;
		} elseif ( $odoo_template_id > 0 ) {
			$sku = 'odoo-tpl-' . $odoo_template_id;
		}
		if ( $sku !== '' ) {
			$sku = sanitize_text_field( substr( $sku, 0, 100 ) );
			$by_sku = wc_get_product_id_by_sku( $sku );
			if ( $by_sku ) {
				$existing = wc_get_product( $by_sku );
				return ( $existing && is_a( $existing, 'WC_Product' ) ) ? $existing : false;
			}
		}

		$product = new WC_Product_Simple();
		$product->set_name( $name );
		if ( $sku !== '' ) {
			$product->set_sku( $sku );
		}
		$product->set_regular_price( (string) $price );
		$product->set_price( (string) $price );
		$product->set_status( 'publish' );
		$product->set_catalog_visibility( 'visible' );
		$product->save();
		$pid = $product->get_id();

		if ( $odoo_template_id > 0 ) {
			if ( function_exists( 'erp7sync_update_product_meta' ) ) {
				erp7sync_update_product_meta( $product, '_erp7sync_product_id', (string) $odoo_template_id );
			} else {
				update_post_meta( $pid, '_erp7sync_product_id', $odoo_template_id );
			}
		}
		if ( $odoo_product_id > 0 ) {
			update_post_meta( $pid, '_erp7sync_variation_id', $odoo_product_id );
		}

		return wc_get_product( $pid );
	}

	/**
	 * Handle clear_db functionality - resets all plugin data
	 */
	public function handle_clear_db() {
		// Only act when Clear DB is explicitly requested — never on every admin/cron load.
		if ( ! isset( $_GET['clear_db'] ) || '1' !== $_GET['clear_db'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Presence check only; nonce verified below.
			return;
		}

		// Only allow for administrators.
		if ( ! current_user_can( 'manage_options' ) ) {
			$this->log_error( 'Odoo Clear DB: Permission denied' );
			return;
		}

		// Verify we're on the correct page.
		if ( ! isset( $_GET['page'] ) || 'wc-odoo-settings' !== $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Presence check only; nonce verified below.
			$this->log_error( 'Odoo Clear DB: Wrong page' );
			return;
		}

		// Verify nonce for security.
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		if ( empty( $nonce ) || ! wp_verify_nonce( $nonce, 'clear_odoo_db' ) ) {
			$this->log_error( 'Odoo Clear DB: Nonce verification failed' );
			wp_die( esc_html__( 'Security check failed. Please try again.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		$this->log_debug( 'Odoo Clear DB: Starting deletion process' );

		$deleted_count = erp7sync_delete_plugin_data( array( 'clean_meta' => true ) );

		$this->log_debug( sprintf( 'Odoo Clear DB: Total deleted: %d options', $deleted_count ) );

		// Set admin notice for success (using transients since we're redirecting).
		set_transient(
			'erp7sync_clear_db_notice',
			sprintf(
				/* translators: %d: Number of deleted items */
				__( 'Successfully cleared %d plugin options and all related data.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				$deleted_count
			),
			30
		);

		// Redirect back to settings page with success message.
		$redirect_url = add_query_arg(
			array(
				'page' => 'wc-odoo-settings',
				'tab' => 'dashboard',
				'cleared' => '1',
			),
			admin_url( 'admin.php' )
		);

		wp_safe_redirect( $redirect_url );
		exit;
	}

	/**
	 * Display hook verification results
	 */
	private function display_hook_verification() {
		global $wp_filter;
		
		// Check if class exists
		$class_exists = class_exists( 'ERP7Sync_Order_Sync' );
		
		// Check if instance exists
		$instance_exists = false;
		$hooks_registered_static = false;
		$plugin_instance = null;
		$api_exists = false;
		$logger_exists = false;
		$init_called = false;
		
		if ( class_exists( 'ERP7Sync_Integration' ) ) {
			$plugin_instance = ERP7Sync_Integration::get_instance();
			if ( $plugin_instance ) {
				$api_exists = isset( $plugin_instance->api ) && $plugin_instance->api;
				$logger_exists = isset( $plugin_instance->logger ) && $plugin_instance->logger;
				$instance_exists = isset( $plugin_instance->order_sync ) && is_a( $plugin_instance->order_sync, 'ERP7Sync_Order_Sync' );
				
				// If instance doesn't exist but API and Logger do, try to initialize it
				if ( ! $instance_exists && $api_exists && $logger_exists ) {
					$this->log_debug( '[ERP7 Sync] Instance missing but API/Logger exist, attempting to initialize...' );
					try {
						// Clear the static flag to allow re-registration
						ERP7Sync_Order_Sync::$hooks_registered = false;
						// Call init_sync_classes directly
						$plugin_instance->init_sync_classes();
						$init_called = true;
						// Check again after initialization
						$instance_exists = isset( $plugin_instance->order_sync ) && is_a( $plugin_instance->order_sync, 'ERP7Sync_Order_Sync' );
						$this->log_debug( sprintf( '[ERP7 Sync] After init_sync_classes, instance exists: %s', $instance_exists ? 'YES' : 'NO' ) );
					} catch ( Exception $e ) {
						$this->log_error( '[ERP7 Sync] Error calling init_sync_classes: ' . $e->getMessage() );
					} catch ( Error $e ) {
						$this->log_error( '[ERP7 Sync] Fatal error calling init_sync_classes: ' . $e->getMessage() );
					}
				}
				
				if ( $instance_exists ) {
					$hooks_registered_static = ERP7Sync_Order_Sync::$hooks_registered;
				}
			}
		}
		
		// Get all hooks attached to woocommerce_order_status_changed
		$all_hooks = array();
		if ( isset( $wp_filter['woocommerce_order_status_changed'] ) && is_object( $wp_filter['woocommerce_order_status_changed'] ) ) {
			foreach ( $wp_filter['woocommerce_order_status_changed']->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					if ( is_array( $callback['function'] ) ) {
						$class = is_object( $callback['function'][0] ) ? get_class( $callback['function'][0] ) : $callback['function'][0];
						$method = $callback['function'][1];
						$all_hooks[] = sprintf( 'Priority %d: %s::%s', $priority, $class, $method );
					} else {
						$all_hooks[] = sprintf( 'Priority %d: %s', $priority, $callback['function'] );
					}
				}
			}
		}
		
		// Check if our hook is registered
		$our_hook_found = false;
		foreach ( $all_hooks as $hook ) {
			if ( strpos( $hook, 'ERP7Sync_Order_Sync' ) !== false && strpos( $hook, 'sync_order_status_change' ) !== false ) {
				$our_hook_found = true;
				break;
			}
		}
		
		// Get settings
		$unified_settings = get_option( 'erp7sync_integration_settings', array() );
		$order_sync_enabled = ( $unified_settings['order_sync_enabled'] ?? $unified_settings['order_export_enabled'] ?? 'no' ) === 'yes';
		$order_auto_sync = ( $unified_settings['order_auto_sync'] ?? ( $order_sync_enabled ? 'yes' : 'no' ) ) === 'yes';
		$auto_sync_orders = 'yes' === ( function_exists( 'erp7sync_get_setting' ) ? erp7sync_get_setting( 'auto_sync_orders', 'yes' ) : 'yes' );
		
		?>
		<div class="notice notice-info is-dismissible" style="margin: 20px 0;">
			<h3><?php esc_html_e( 'Hook Verification Results', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h3>
			<table class="widefat" style="margin-top: 10px;">
				<tbody>
					<tr>
						<td><strong><?php esc_html_e( 'Class exists', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>:</strong></td>
						<td><?php echo $class_exists ? '<span style="color: green;">✓ YES</span>' : '<span style="color: red;">✗ NO</span>'; ?></td>
					</tr>
					<tr>
						<td><strong><?php esc_html_e( 'Plugin instance exists', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>:</strong></td>
						<td><?php echo $plugin_instance ? '<span style="color: green;">✓ YES</span>' : '<span style="color: red;">✗ NO</span>'; ?></td>
					</tr>
					<tr>
						<td><strong><?php esc_html_e( 'API exists', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>:</strong></td>
						<td><?php echo $api_exists ? '<span style="color: green;">✓ YES</span>' : '<span style="color: red;">✗ NO</span>'; ?></td>
					</tr>
					<tr>
						<td><strong><?php esc_html_e( 'Logger exists', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>:</strong></td>
						<td><?php echo $logger_exists ? '<span style="color: green;">✓ YES</span>' : '<span style="color: red;">✗ NO</span>'; ?></td>
					</tr>
					<tr>
						<td><strong><?php esc_html_e( 'Order sync instance exists', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>:</strong></td>
						<td>
							<?php 
							if ( $instance_exists ) {
								echo '<span style="color: green;">✓ YES</span>';
							} else {
								echo '<span style="color: red;">✗ NO</span>';
								if ( $init_called ) {
									echo ' <span style="color: orange;">(Attempted to initialize)</span>';
								}
							}
							?>
						</td>
					</tr>
					<tr>
						<td><strong><?php esc_html_e( 'Hooks registered (static flag)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>:</strong></td>
						<td><?php echo $hooks_registered_static ? '<span style="color: green;">✓ YES</span>' : '<span style="color: red;">✗ NO</span>'; ?></td>
					</tr>
					<tr>
						<td><strong><?php esc_html_e( 'Invoice Settings', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>:</strong></td>
						<td>
							<?php
							$invoice_enabled = ( $unified_settings['order_export_invoice'] ?? 'no' ) === 'yes';
							$invoice_statuses = $unified_settings['order_invoice_create_for'] ?? array();
							echo $invoice_enabled ? '<span style="color: green;">✓ Enabled</span>' : '<span style="color: red;">✗ Disabled</span>';
							echo '<br>';
							if ( $invoice_enabled ) {
								if ( empty( $invoice_statuses ) ) {
									echo '<span style="color: orange;">⚠ No statuses selected</span>';
								} else {
									echo '<span style="color: green;">Statuses: ' . esc_html( implode( ', ', $invoice_statuses ) ) . '</span>';
								}
							}
							?>
						</td>
					</tr>
					<tr>
						<td><strong><?php esc_html_e( 'Our hook found in WordPress', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>:</strong></td>
						<td><?php echo $our_hook_found ? '<span style="color: green;">✓ YES</span>' : '<span style="color: red;">✗ NO</span>'; ?></td>
					</tr>
					<tr>
						<td><strong><?php esc_html_e( 'Settings', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>:</strong></td>
						<td>
							<ul style="margin: 0;">
								<li>order_sync_enabled: <?php echo $order_sync_enabled ? '<span style="color: green;">YES</span>' : '<span style="color: red;">NO</span>'; ?></li>
								<li>order_auto_sync: <?php echo $order_auto_sync ? '<span style="color: green;">YES</span>' : '<span style="color: red;">NO</span>'; ?></li>
								<li>auto_sync_orders: <?php echo $auto_sync_orders ? '<span style="color: green;">YES</span>' : '<span style="color: red;">NO</span>'; ?></li>
							</ul>
						</td>
					</tr>
					<tr>
						<td><strong><?php esc_html_e( 'Invoice Settings', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>:</strong></td>
						<td>
							<?php
							$invoice_enabled = ( $unified_settings['order_export_invoice'] ?? 'no' ) === 'yes';
							$invoice_statuses = $unified_settings['order_invoice_create_for'] ?? array();
							echo $invoice_enabled ? '<span style="color: green;">✓ Enabled</span>' : '<span style="color: red;">✗ Disabled</span>';
							echo '<br>';
							if ( $invoice_enabled ) {
								if ( empty( $invoice_statuses ) ) {
									echo '<span style="color: orange;">⚠ No statuses selected</span>';
								} else {
									echo '<span style="color: green;">Statuses: ' . esc_html( implode( ', ', $invoice_statuses ) ) . '</span>';
								}
							}
							?>
						</td>
					</tr>
					<tr>
						<td><strong><?php esc_html_e( 'All hooks on woocommerce_order_status_changed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>:</strong></td>
						<td>
							<?php if ( empty( $all_hooks ) ) : ?>
								<span style="color: red;"><?php esc_html_e( 'NONE FOUND!', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							<?php else : ?>
								<ul style="margin: 0;">
									<?php foreach ( $all_hooks as $hook ) : ?>
										<li><?php echo esc_html( $hook ); ?></li>
									<?php endforeach; ?>
								</ul>
							<?php endif; ?>
						</td>
					</tr>
					<?php
					// Check fallback hooks
					$admin_hook_registered = false;
					$save_post_hook_registered = false;
					if ( $instance_exists && isset( $plugin_instance->order_sync ) ) {
						global $wp_filter;
						if ( isset( $wp_filter['woocommerce_order_edit_status'] ) ) {
							foreach ( $wp_filter['woocommerce_order_edit_status']->callbacks as $callbacks ) {
								foreach ( $callbacks as $callback ) {
									if ( is_array( $callback['function'] ) && isset( $callback['function'][1] ) && $callback['function'][1] === 'sync_order_status_change_admin' ) {
										$admin_hook_registered = true;
										break 2;
									}
								}
							}
						}
						if ( isset( $wp_filter['save_post_shop_order'] ) ) {
							foreach ( $wp_filter['save_post_shop_order']->callbacks as $callbacks ) {
								foreach ( $callbacks as $callback ) {
									if ( is_array( $callback['function'] ) && isset( $callback['function'][1] ) && $callback['function'][1] === 'check_status_change_on_save' ) {
										$save_post_hook_registered = true;
										break 2;
									}
								}
							}
						}
					}
					?>
					<tr>
						<td><strong><?php esc_html_e( 'Fallback hooks', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>:</strong></td>
						<td>
							woocommerce_order_edit_status: <?php echo $admin_hook_registered ? '<span style="color: green;">✓ Registered</span>' : '<span style="color: orange;">⚠ Not found</span>'; ?><br>
							save_post_shop_order: <?php echo $save_post_hook_registered ? '<span style="color: green;">✓ Registered</span>' : '<span style="color: orange;">⚠ Not found</span>'; ?>
						</td>
					</tr>
					<tr>
						<td><strong><?php esc_html_e( 'Test log file', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>:</strong></td>
						<td>
							<?php
							$upload_dir = wp_upload_dir();
							$base = trailingslashit( $upload_dir['basedir'] ) . 'erp7-solutions-sync-for-odoo-and-woocommerce';
							$test_log_file = $base . '/odoo-status-change-test.log';
							if ( file_exists( $test_log_file ) ) {
								$log_content = @file_get_contents( $test_log_file );
								$log_lines = ! empty( $log_content ) ? explode( "\n", trim( $log_content ) ) : array();
								$recent_lines = array_slice( array_filter( $log_lines ), -5 ); // Last 5 non-empty lines
								if ( ! empty( $recent_lines ) ) {
									echo '<span style="color: green;">✓ File exists</span><br>';
									echo '<small>Last entries:<br>';
									foreach ( $recent_lines as $line ) {
										if ( ! empty( trim( $line ) ) ) {
											echo esc_html( $line ) . '<br>';
										}
									}
									echo '</small>';
								} else {
									echo '<span style="color: orange;">⚠ File exists but empty (hook may not be firing)</span>';
								}
							} else {
								echo '<span style="color: red;">✗ File not found (hook may not be firing)</span>';
							}
							?>
						</td>
					</tr>
				</tbody>
			</table>
			<p>
				<a href="<?php echo esc_url( add_query_arg( array( 'tab' => 'logs' ), admin_url( 'admin.php?page=wc-odoo-settings' ) ) ); ?>" class="button">
					<?php esc_html_e( 'Refresh', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
				</a>
			</p>
		</div>
		<?php
	}
}
