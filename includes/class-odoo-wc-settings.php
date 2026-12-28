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
	 * Connection error recorded by the last settings save, if any.
	 *
	 * Read from its transient once per request in render() and displayed inside
	 * the Odoo Connection card, so the message sits next to the fields that need
	 * correcting rather than only at the top of the screen.
	 *
	 * @var string
	 */
	private static $connection_save_error = '';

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
		// Priority 20, not the default 10: this plugin loads before WooCommerce,
		// so at equal priority our callback runs first and WooCommerce has not
		// registered selectWoo yet — the field picker would silently fall back to
		// a plain <select> on every install.
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_scripts' ), 20 );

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
		add_action( 'wp_ajax_erp7sync_retry_order_export', array( $this, 'ajax_retry_order_export' ) );
		add_action( 'wp_ajax_erp7sync_wake_order_export', array( $this, 'ajax_wake_order_export' ) );
		add_action( 'wp_ajax_erp7sync_get_sync_progress', array( $this, 'ajax_get_sync_progress' ) );
		add_action( 'wp_ajax_erp7sync_stop_order_export', array( $this, 'ajax_stop_order_export' ) );
		add_action( 'wp_ajax_erp7sync_clear_all_queues', array( $this, 'ajax_clear_all_queues' ) );

		// Cache management AJAX.
		add_action( 'wp_ajax_erp7sync_refresh_cache', array( $this, 'ajax_refresh_cache' ) );
		add_action( 'wp_ajax_erp7sync_snooze_upgrade_modal', array( $this, 'ajax_snooze_upgrade_modal' ) );
		add_action( 'wp_ajax_erp7sync_dismiss_update_modal', array( $this, 'ajax_dismiss_update_modal' ) );
		add_action( 'wp_ajax_erp7sync_billing_history', array( $this, 'ajax_billing_history' ) );
		add_action( 'wp_ajax_erp7sync_payment_method', array( $this, 'ajax_payment_method' ) );
		add_action( 'wp_ajax_erp7sync_remove_card_details', array( $this, 'ajax_remove_card_details' ) );
		add_action( 'wp_ajax_erp7sync_plan_change_preview', array( $this, 'ajax_plan_change_preview' ) );
		add_action( 'wp_ajax_erp7sync_get_active_syncs', array( $this, 'ajax_get_active_syncs' ) );
		add_action( 'wp_ajax_erp7sync_stop_sync', array( $this, 'ajax_stop_sync' ) );
		// Customer export had no stop endpoint at all — only a "reset stuck
		// export" GET link. Route it through the same canonical stop.
		add_action( 'wp_ajax_erp7sync_stop_customer_export', array( $this, 'ajax_stop_customer_export' ) );
		add_action( 'wp_ajax_erp7sync_ack_sync_completion', array( $this, 'ajax_ack_sync_completion' ) );
		add_action( 'wp_ajax_erp7sync_clear_cache', array( $this, 'ajax_clear_cache' ) );
		add_action( 'wp_ajax_erp7sync_get_cache_status', array( $this, 'ajax_get_cache_status' ) );

		// Odoo data fetching AJAX.
		add_action( 'wp_ajax_erp7sync_get_companies', array( $this, 'ajax_get_companies' ) );
		add_action( 'wp_ajax_erp7sync_get_warehouses', array( $this, 'ajax_get_warehouses' ) );
		add_action( 'wp_ajax_erp7sync_get_price_lists', array( $this, 'ajax_get_price_lists' ) );
		add_action( 'wp_ajax_erp7sync_get_accounts', array( $this, 'ajax_get_accounts' ) );
		add_action( 'wp_ajax_erp7sync_get_sales_teams', array( $this, 'ajax_get_sales_teams' ) );
		add_action( 'wp_ajax_erp7sync_get_taxes', array( $this, 'ajax_get_taxes' ) );
		add_action( 'wp_ajax_erp7sync_get_journals', array( $this, 'ajax_get_journals' ) );
		add_action( 'wp_ajax_erp7sync_get_fiscal_positions', array( $this, 'ajax_get_fiscal_positions' ) );
		add_action( 'wp_ajax_erp7sync_get_payment_terms', array( $this, 'ajax_get_payment_terms' ) );
		add_action( 'wp_ajax_erp7sync_get_categories', array( $this, 'ajax_get_categories' ) );
		add_action( 'wp_ajax_erp7sync_get_languages', array( $this, 'ajax_get_languages' ) );
		// Field mapping endpoints exist only while the feature is available, so
		// a site that switched it off keeps no route that calls Odoo.
		if ( function_exists( 'erp7sync_field_mapping_available' ) && erp7sync_field_mapping_available() ) {
			add_action( 'wp_ajax_erp7sync_fm_save', array( $this, 'ajax_fm_save' ) );
			add_action( 'wp_ajax_erp7sync_fm_odoo_fields', array( $this, 'ajax_fm_odoo_fields' ) );
		}
		// The older order and customer cards, and the field refresh only they use.
		if ( function_exists( 'erp7sync_legacy_field_map_available' ) && erp7sync_legacy_field_map_available() ) {
			add_action( 'wp_ajax_erp7sync_refresh_odoo_fields', array( $this, 'ajax_refresh_odoo_fields' ) );

			// Customers are rendered by the Pro add-on through this action.
			// Hooking at 20 puts the card after that tab's own content without
			// editing a class that also exists as a separate plugin.
			add_action( 'erp7sync_settings_render_tab_customers', array( $this, 'render_customer_field_map' ), 20 );
		}

		// Log management AJAX.
		add_action( 'wp_ajax_erp7sync_download_logs', array( $this, 'ajax_download_logs' ) );
		add_action( 'wp_ajax_erp7sync_transfer_export', array( $this, 'ajax_transfer_export' ) );
		add_action( 'wp_ajax_erp7sync_transfer_preview', array( $this, 'ajax_transfer_preview' ) );
		add_action( 'wp_ajax_erp7sync_transfer_apply', array( $this, 'ajax_transfer_apply' ) );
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
		// DISABLED with the queue-worker cron. This guard fires whenever a product
		// import is running, so leaving it would re-create the cron on nearly every
		// import and undo the change. If a producer for wp_odoo_wc_jobs is ever
		// reintroduced, re-enable this block FIRST — it is what keeps real jobs
		// from sitting unprocessed.
		// if ( $orders_queue_size > 0 || $default_queue_size > 0 || $product_import_running ) {
		// 	if ( ! wp_next_scheduled( 'erp7sync_process_queue' ) ) {
		// 		wp_schedule_event( time() + 5, 'every_minute', 'erp7sync_process_queue' );
		// 	}
		// }
	}

	/**
	 * Add admin menu.
	 */
	public function add_admin_menu() {
		add_submenu_page(
			'woocommerce',
			__( 'Odoo Connector', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			__( 'Odoo Connector', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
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
			$subscription_css     = ERP7SYNC_PLUGIN_DIR . 'assets/css/subscription.css';
			$subscription_js      = ERP7SYNC_PLUGIN_DIR . 'assets/js/subscription.js';
			$subscription_css_ver = ERP7SYNC_VERSION . '.' . (string) filemtime( $subscription_css );
			$subscription_js_ver  = ERP7SYNC_VERSION . '.' . (string) filemtime( $subscription_js );
			wp_enqueue_style( 'erp7sync-subscription', ERP7SYNC_PLUGIN_URL . 'assets/css/subscription.css', array(), $subscription_css_ver );
			wp_enqueue_script( 'erp7sync-subscription', ERP7SYNC_PLUGIN_URL . 'assets/js/subscription.js', array( 'jquery' ), $subscription_js_ver, true );
		}

		// Enqueue dashboard CSS (filemtime cache-busts style edits).
		$erp7sync_dash_css = ERP7SYNC_PLUGIN_DIR . 'assets/css/dashboard.css';
		wp_enqueue_style(
			'wc-odoo-dashboard',
			ERP7SYNC_PLUGIN_URL . 'assets/css/dashboard.css',
			array(),
			file_exists( $erp7sync_dash_css ) ? ERP7SYNC_VERSION . '.' . (string) filemtime( $erp7sync_dash_css ) : ERP7SYNC_VERSION
		);

		// Dashboard order table: export, retry a failed order, search and paging.
		// Depends on erp7sync-admin for the shared ajax_url and nonce.
		if ( in_array( $current_tab, array( '', 'dashboard' ), true ) ) {
			$erp7sync_dash_js = ERP7SYNC_PLUGIN_DIR . 'assets/js/dashboard.js';
			wp_enqueue_script(
				'erp7sync-dashboard',
				ERP7SYNC_PLUGIN_URL . 'assets/js/dashboard.js',
				array( 'jquery', 'erp7sync-admin' ),
				file_exists( $erp7sync_dash_js ) ? ERP7SYNC_VERSION . '.' . (string) filemtime( $erp7sync_dash_js ) : ERP7SYNC_VERSION,
				true
			);
			wp_localize_script(
				'erp7sync-dashboard',
				'erp7syncDash',
				array(
					'exporting'     => __( 'Exporting…', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'exportStarted' => __( 'Export started. Orders are being sent to Odoo in the background — use Refresh to see progress.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'queued'        => __( 'Queued', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'genericError'  => __( 'Something went wrong. Please try again.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				)
			);
		}

		// Health → Compare with Odoo.
		$current_subtab = isset( $_GET['subtab'] ) ? sanitize_key( wp_unslash( $_GET['subtab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin tab check; value sanitized.
		if ( 'health' === $current_tab && 'compare' === $current_subtab ) {
			$erp7sync_cmp_js = ERP7SYNC_PLUGIN_DIR . 'assets/js/compare-with-odoo.js';
			wp_enqueue_script(
				'erp7sync-compare-with-odoo',
				ERP7SYNC_PLUGIN_URL . 'assets/js/compare-with-odoo.js',
				array( 'jquery', 'erp7sync-admin' ),
				file_exists( $erp7sync_cmp_js ) ? ERP7SYNC_VERSION . '.' . (string) filemtime( $erp7sync_cmp_js ) : ERP7SYNC_VERSION,
				true
			);
			wp_localize_script(
				'erp7sync-compare-with-odoo',
				'erp7syncCompare',
				array(
					/* translators: 1: products checked so far, 2: products in all */
					'checking'     => __( 'Checking %1$d of %2$d products…', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					/* translators: 1: products checked, 2: products that differ */
					'done'         => __( 'Checked %1$d products. %2$d differ from Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'allMatch'     => __( 'Every synced product matches Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'none'         => __( 'No synced products to compare yet. Import products from Odoo first.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					/* translators: %d: number of products */
					'excluded'     => __( '%d products excluded from sync were left out.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					/* translators: %d: number of products */
					'filtered'     => __( '%d products outside your inventory sync categories were left out.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'store'        => __( 'Store', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'odoo'         => __( 'Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'fix'          => __( 'Fix', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'fixing'       => __( 'Fixing…', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'fixed'        => __( 'Fixed — now matches Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'stillDiffers' => __( 'Still differs after the fix. Check the product\'s settings.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'problems'     => __( 'Could not compare', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'edit'         => __( 'Edit product', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'genericError' => __( 'Something went wrong. Please try again.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				)
			);
		}

		// Field mapping screen.
		if ( 'field-mapping' === $current_tab ) {
			$erp7sync_fm_css = ERP7SYNC_PLUGIN_DIR . 'assets/css/field-mapping.css';
			$erp7sync_fm_js  = ERP7SYNC_PLUGIN_DIR . 'assets/js/field-mapping.js';
			wp_enqueue_style(
				'erp7sync-field-mapping',
				ERP7SYNC_PLUGIN_URL . 'assets/css/field-mapping.css',
				array(),
				file_exists( $erp7sync_fm_css ) ? ERP7SYNC_VERSION . '.' . (string) filemtime( $erp7sync_fm_css ) : ERP7SYNC_VERSION
			);
			wp_enqueue_script(
				'erp7sync-field-mapping',
				ERP7SYNC_PLUGIN_URL . 'assets/js/field-mapping.js',
				array( 'jquery', 'erp7sync-admin' ),
				file_exists( $erp7sync_fm_js ) ? ERP7SYNC_VERSION . '.' . (string) filemtime( $erp7sync_fm_js ) : ERP7SYNC_VERSION,
				true
			);
		}

		// WooCommerce already ships selectWoo (its select2 fork) for wp-admin, so
		// the field picker gets a real searchable dropdown that matches the rest
		// of WooCommerce without this plugin bundling a second copy. Guarded:
		// if WooCommerce ever stops registering it, the pickers stay plain
		// <select> elements and everything still works.
		$erp7sync_admin_deps = array( 'jquery' );
		if ( wp_script_is( 'wc-enhanced-select', 'registered' ) ) {
			wp_enqueue_script( 'wc-enhanced-select' );
			$erp7sync_admin_deps[] = 'wc-enhanced-select';
		}
		if ( wp_style_is( 'woocommerce_admin_styles', 'registered' ) ) {
			wp_enqueue_style( 'woocommerce_admin_styles' );
		}

		// Enqueue admin JS.
		$admin_js = ERP7SYNC_PLUGIN_DIR . 'assets/js/admin.js';
		$admin_js_ver = ERP7SYNC_VERSION . '.' . (string) filemtime( $admin_js );
		wp_enqueue_script(
			'erp7sync-admin',
			ERP7SYNC_PLUGIN_URL . 'assets/js/admin.js',
			$erp7sync_admin_deps,
			$admin_js_ver,
			true
		);

		// Free-tier usage for JS (limit-exceeded intercepts). Null when the
		// service is unreachable or the store is unlimited — JS fails open.
		$erp7sync_js_usage = null;
		if ( function_exists( 'erp7sync_get_usage' ) ) {
			$erp7sync_usage_data = erp7sync_get_usage();
			if ( is_array( $erp7sync_usage_data ) && empty( $erp7sync_usage_data['unlimited'] ) && ! empty( $erp7sync_usage_data['buckets'] ) ) {
				$erp7sync_js_usage = $erp7sync_usage_data['buckets'];
			}
		}

		wp_localize_script(
			'erp7sync-admin',
			'erp7sync_ajax',
			array(
				'ajax_url' => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( 'erp7sync_nonce' ),
				'rest_nonce' => wp_create_nonce( 'wp_rest' ),
				'usage' => $erp7sync_js_usage,
				'strings' => array(
					'bucket_order' => __( 'order', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'bucket_product' => __( 'product', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'bucket_customer' => __( 'customer', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'success' => __( 'Success!', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'error' => __( 'Error!', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'loading' => __( 'Loading...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'search_odoo_fields' => __( 'Search Odoo fields…', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'transfer_preparing' => __( 'Preparing…', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'transfer_empty'     => __( 'not set', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'transfer_reading'   => __( 'Reading the file…', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'transfer_checking'  => __( 'Checking what would change, and whether the Odoo records it names exist here…', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'transfer_unreadable' => __( 'That file could not be read. Choose the .json file exported from the other store.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'transfer_no_odoo'   => __( 'Odoo is not connected on this store yet, so settings that name an Odoo record — the invoice journal, warehouse, taxes — are applied as they came. Check them once you have connected Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'transfer_applying'  => __( 'Applying…', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'transfer_failed'    => __( 'That did not work. Try again.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'transfer_will_change' => __( 'settings would change on this store:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'transfer_will_change_one' => __( 'setting would change on this store:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'transfer_nothing'   => __( 'Nothing would change — this store already matches the file.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'transfer_skipped'   => __( 'Left for you to set, because they name records this Odoo does not have:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'transfer_ignored'   => __( 'Ignored, because they belong to the store the file came from:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'transfer_other_odoo' => __( 'This file came from a store using a different Odoo database. Settings that name an Odoo record are likely to be left unset — check the list below.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'no_fields_match' => __( 'No matching field', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'sync_started' => __( 'Sync started...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'sync_completed' => __( 'Sync completed successfully!', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'sync_failed' => __( 'Sync failed. Please check the logs.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'connection_testing' => __( 'Testing connection...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'connection_success' => __( 'Connection successful!', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'connection_failed' => __( 'Connection failed. Please check your settings.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'select_company' => __( 'Select a company to load options.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'configure_first' => __( 'Please configure your API connection settings first. Go to the API Settings tab and fill in all required fields.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'auth_failed' => __( 'Authentication failed. Please check your Odoo username, password, and database name.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'endpoint_not_found' => __( 'API endpoint not found. Please check your API URL.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'cannot_connect' => __( 'Cannot connect to the API server. Please check the API URL and your internet connection.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'db_connection_failed' => __( 'Database connection failed. Please check your Odoo database name.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'server_error' => __( 'Server error. The API server encountered an error. Please try again later.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'exporting_orders' => __( 'Exporting orders...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'confirm_clear_cache' => __( 'Are you sure you want to clear all cached data? This will require re-fetching data from Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'confirm_clear_logs' => __( 'Are you sure you want to clear all logs? This action cannot be undone.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'download_logs_failed' => __( 'Failed to download logs', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'download_logs_error' => __( 'Error downloading logs:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'clear_logs_failed' => __( 'Failed to clear logs', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'clear_logs_error' => __( 'Error clearing logs:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'clearing' => __( 'Clearing...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'import_preparing' => __( 'Preparing import — reading products from Odoo…', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					/* translators: 1: products imported so far, 2: products in this run */
					'import_progress' => __( 'Imported %1$d of %2$d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'import_finished' => __( 'Import finished', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'health_running' => __( 'Checking…', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'health_failed' => __( 'The health check could not run. Reload the page and try again.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					/* translators: %s: Odoo version number, e.g. 19.0 */
					'odoo_version' => __( 'Odoo %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'err_auth_odoo' => __( 'Authentication failed. Please check your Odoo API credentials and try again.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'err_connection_odoo' => __( 'Connection failed. Please check your internet connection and Odoo server status.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'err_timeout' => __( 'Request timed out. The Odoo server may be busy. Please try again later.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'err_auth_api' => __( 'Authentication failed. Please check your API credentials in the settings.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'err_forbidden' => __( 'Access denied. You may not have permission to perform this action.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'err_not_found' => __( 'Service not found. Please check your API URL configuration.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'err_server_odoo' => __( 'Server error. The Odoo server encountered an error. Please try again later.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'err_connection' => __( 'Connection failed. Please check your internet connection and try again.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'cache_cached' => __( 'Cached', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'cache_empty' => __( 'Empty', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'cache_expired' => __( 'Expired', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					/* translators: 1: hours, 2: minutes */
					'cache_hours_minutes' => __( '%1$dh %2$dm', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'refresh' => __( 'Refresh', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'clear' => __( 'Clear', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'cache_status_failed' => __( 'Failed to load cache status', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					/* translators: %d: Odoo record id */
					'item_number' => __( 'Item #%d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'select_tax_type' => __( 'Select Tax Type', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'select_shipping_tax_type' => __( 'Select Shipping Tax Type', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'plan_price_failed' => __( 'We couldn’t price the switch right now. Try again in a few minutes.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'never' => __( 'Never', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'exporting_customers' => __( 'Exporting customers...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'import_starting' => __( 'Starting import...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'import_started' => __( 'Import started', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'import_failed' => __( 'Import failed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'fill_required' => __( 'Please fill in all required fields.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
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
		register_setting( 'erp7sync_config_settings', 'erp7sync_company_mode', array( $this, 'sanitize_text' ) );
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
		register_setting( 'erp7sync_product_settings', 'erp7sync_product_import_update_name', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_product_settings', 'erp7sync_product_import_update_fields', array( $this, 'sanitize_array' ) );
		register_setting( 'erp7sync_product_settings', 'erp7sync_product_import_update_stocks', array( $this, 'sanitize_bool' ) );
		// One window per direction. The shared erp7sync_order_sync_*_date pair is
		// kept registered so a store that rolls back still has its value, and
		// erp7sync_migrate_order_date_window() copies it onto both sides once.
		register_setting( 'erp7sync_order_settings', 'erp7sync_order_sync_start_date', array( $this, 'sanitize_date' ) );
		register_setting( 'erp7sync_order_settings', 'erp7sync_order_sync_end_date', array( $this, 'sanitize_date' ) );
		register_setting( 'erp7sync_order_settings', 'erp7sync_order_export_start_date', array( $this, 'sanitize_date' ) );
		register_setting( 'erp7sync_order_settings', 'erp7sync_order_export_end_date', array( $this, 'sanitize_date' ) );
		register_setting( 'erp7sync_order_settings', 'erp7sync_order_import_start_date', array( $this, 'sanitize_date' ) );
		register_setting( 'erp7sync_order_settings', 'erp7sync_order_import_end_date', array( $this, 'sanitize_date' ) );
		register_setting( 'erp7sync_product_settings', 'erp7sync_product_import_update_price', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_product_settings', 'erp7sync_product_import_categories', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_product_settings', 'erp7sync_product_import_selected_categories_only', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_product_settings', 'erp7sync_product_import_ecommerce_categories', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_product_settings', 'erp7sync_product_import_extra_category_field', 'sanitize_key' );
		register_setting( 'erp7sync_product_settings', 'erp7sync_product_import_attributes', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_product_settings', 'erp7sync_stock_update_frequency', array( $this, 'sanitize_cron_interval' ) );
		register_setting( 'erp7sync_product_settings', 'erp7sync_price_update_frequency', array( $this, 'sanitize_cron_interval' ) );
		register_setting( 'erp7sync_product_settings', 'erp7sync_product_import_include_description', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_product_settings', 'erp7sync_product_import_include_images', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_product_settings', 'erp7sync_product_import_include_other_data', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_product_settings', 'erp7sync_stock_sync_update_price', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_product_settings', 'erp7sync_product_import_exclude_categories', array( $this, 'sanitize_array' ) );
		register_setting( 'erp7sync_product_settings', 'erp7sync_product_import_exclude_description', array( $this, 'sanitize_bool' ) );

		// Customer Settings (Export to Odoo).
		register_setting( 'erp7sync_customer_settings', 'erp7sync_customer_export_enabled', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_customer_settings', 'erp7sync_customer_match_by_phone', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_customer_settings', 'erp7sync_order_export_without_email', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_customer_settings', 'erp7sync_customer_company_from_billing', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_customer_settings', 'erp7sync_customer_vat_meta_key', array( $this, 'sanitize_text' ) );
		register_setting( 'erp7sync_customer_settings', 'erp7sync_customer_export_roles', array( $this, 'sanitize_array' ) );

		// Order Settings (Export to Odoo).
		register_setting( 'erp7sync_order_settings', 'erp7sync_order_export_on_checkout', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_order_settings', 'erp7sync_order_export_on_checkout', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_order_settings', 'erp7sync_order_resend_fields_on_status', array( $this, 'sanitize_bool' ) );

		// Import Settings (Products from Odoo) - Legacy.
		register_setting( 'erp7sync_import_settings', 'erp7sync_auto_import_products', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_import_settings', 'erp7sync_import_interval', array( $this, 'sanitize_cron_interval' ) );
		register_setting( 'erp7sync_import_settings', 'erp7sync_import_batch_size', array( $this, 'sanitize_int' ) );
		register_setting( 'erp7sync_import_settings', 'erp7sync_import_update_price', array( $this, 'sanitize_bool' ) );
		register_setting( 'erp7sync_import_settings', 'erp7sync_import_update_stock', array( $this, 'sanitize_bool' ) );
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
		$connection_configured = ! empty( $connection_status['has_settings'] );

		$requested_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin tab routing; value sanitized.

		// If no tab specified, land on dashboard or connection depending on connection status.
		if ( null === $requested_tab ) {
			if ( $is_connected ) {
				wp_safe_redirect( erp7sync_admin_tab_url( 'dashboard' ) );
				exit;
			}
			wp_safe_redirect( erp7sync_admin_tab_url( 'settings', 'connection' ) );
			exit;
		}

		// Retired slugs, mapped to where their screen now lives. Cache, Logs and
		// Issues became sub-tabs of Health; API Settings and Configurations
		// became sub-tabs of Settings. 'pricing'/'plans' are the older aliases
		// for the Plans tab, which keeps its 'features' slug.
		//
		// add_query_arg() is deliberately called without a URL so it rewrites the
		// CURRENT request; every other argument survives the hop. That is what
		// keeps a deep link such as tab=logs&log_type=failed&paged=2 working —
		// it lands on the Sync Logs sub-tab with the filter and page intact.
		$erp7sync_tab_aliases = array(
			'pricing'       => array( 'features', '' ),
			'plans'         => array( 'features', '' ),
			'connection'    => array( 'settings', 'connection' ),
			'configuration' => array( 'settings', 'configuration' ),
			'issues'        => array( 'health', 'overview' ),
			'logs'          => array( 'health', 'logs' ),
			'cache'         => array( 'health', 'cache' ),
		);

		if ( isset( $erp7sync_tab_aliases[ $requested_tab ] ) ) {
			list( $erp7sync_alias_tab, $erp7sync_alias_subtab ) = $erp7sync_tab_aliases[ $requested_tab ];
			$erp7sync_alias_args = array( 'tab' => $erp7sync_alias_tab );
			if ( '' !== $erp7sync_alias_subtab ) {
				$erp7sync_alias_args['subtab'] = $erp7sync_alias_subtab;
			}
			wp_safe_redirect( esc_url_raw( add_query_arg( $erp7sync_alias_args ) ) );
			exit;
		}

		$active_tab = $requested_tab;

		// Redirect to connection tab if not configured and trying to access other tabs.
		// Health and Settings replace the old connection/logs/issues entries here.
		// Their gated inner screens (Cache, Configuration) are held back by
		// resolve_subtab() instead, so the tab itself stays reachable.
		$allowed_tabs_without_config = array( 'settings', 'health', 'features' );
		if ( ! $connection_configured && ! in_array( $active_tab, $allowed_tabs_without_config, true ) ) {
			wp_safe_redirect( erp7sync_admin_tab_url( 'settings', 'connection' ) );
			exit;
		}
		
		// Redirect dashboard to connection if not connected
		if ( 'dashboard' === $active_tab && ! $is_connected ) {
			wp_safe_redirect( erp7sync_admin_tab_url( 'settings', 'connection' ) );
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

		// A connection failure recorded during save. Read (and cleared) once here,
		// then rendered inside the Odoo Connection card next to the fields that
		// need fixing — see render_connection_tab().
		$erp7sync_save_error = get_transient( 'erp7sync_settings_save_error' );
		if ( ! empty( $erp7sync_save_error ) ) {
			delete_transient( 'erp7sync_settings_save_error' );
			self::$connection_save_error = (string) $erp7sync_save_error;
		}

		// Show success message if settings were saved. Suppressed when the save
		// produced a connection error above — "saved successfully" next to a
		// failure notice reads as a contradiction.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin notice flag after options save.
		if ( empty( $erp7sync_save_error ) && isset( $_GET['settings-updated'] ) && 'true' === sanitize_text_field( wp_unslash( $_GET['settings-updated'] ) ) ) {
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
			echo '<p><strong>' . esc_html__( 'Odoo Connector: File load times (ms)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</strong></p>';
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

		// Plain permalinks disable the pretty /wp-json/ REST URLs the sync
		// callbacks target; the service can fall back to ?rest_route=, but the
		// healthy configuration is pretty permalinks — warn and link the fix.
		if ( '' === (string) get_option( 'permalink_structure' ) ) {
			echo '<div class="wc-odoo-message warning" role="status"><span class="dashicons dashicons-warning" aria-hidden="true"></span><div>';
			printf(
				/* translators: %s: link to the Permalinks settings screen */
				esc_html__( 'Your site uses "Plain" permalinks, which disables the standard WordPress REST URLs that sync callbacks use. Please choose any other structure (e.g. "Post name") under %s.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				'<a href="' . esc_url( admin_url( 'options-permalink.php' ) ) . '">' . esc_html__( 'Settings → Permalinks', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</a>'
			);
			echo '</div></div>';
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
		$status_key = $connection_status['status_key'] ?? '';
		if ( 'connected' === $status_key || ! empty( $connection_status['is_valid'] ) ) {
			$badge_icon  = 'yes-alt';
			$badge_style = 'background: #d4edda; color: #155724; border: 1px solid #c3e6cb;';
		} elseif ( 'failed' === $status_key ) {
			$badge_icon  = 'warning';
			$badge_style = 'background: #f8d7da; color: #721c24; border: 1px solid #f5c6cb;';
		} else {
			$badge_icon  = 'warning';
			$badge_style = 'background: #fff3cd; color: #856404; border: 1px solid #ffeaa7;';
		}

		?>
		<div class="wrap wc-odoo-settings">
			<div class="erp7sync-sticky-top">
			<div class="erp7sync-page-head">
				<h1><?php esc_html_e( 'Odoo Integration for WooCommerce', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h1>

				<div class="erp7sync-header-actions">
					<?php if ( ! empty( $connection_status['has_settings'] ) ) : ?>
					<!-- Connection Status Badge -->
					<span class="wc-odoo-connection-badge" style="display: inline-flex; align-items: center; gap: 8px; padding: 6px 12px; border-radius: 4px; font-size: 13px; font-weight: 500; <?php echo esc_attr( $badge_style ); ?>">
						<span class="wc-odoo-connection-badge-icon dashicons dashicons-<?php echo esc_attr( $badge_icon ); ?>" style="font-size: 18px;"></span>
						<span class="wc-odoo-connection-badge-text"><?php echo esc_html( $badge_text ); ?></span>
					</span>
					<?php endif; ?>
					<?php
					if ( function_exists( 'erp7sync_render_help_menu' ) ) {
						erp7sync_render_help_menu();
					}
					?>
				</div>
			</div>


			<nav class="nav-tab-wrapper">
				<?php
				// One ordered registry rather than a run of literal anchors: the
				// day-to-day tabs have to sit in a fixed order, but Products and
				// Customers arrive together through the erp7sync_settings_tabs
				// filter, so their position can only be controlled by collecting
				// everything first and emitting it afterwards.
				$erp7sync_nav = array();

				if ( $is_connected ) {
					$erp7sync_nav['dashboard'] = array(
						'label' => __( 'Dashboard', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						'gated' => false,
					);
				}

				$erp7sync_extra = apply_filters( 'erp7sync_settings_tabs', array() );
				$erp7sync_extra = is_array( $erp7sync_extra ) ? $erp7sync_extra : array();

				$erp7sync_sanitized_extra = array();
				foreach ( $erp7sync_extra as $erp7sync_key => $erp7sync_label ) {
					$erp7sync_key = sanitize_key( (string) $erp7sync_key );
					if ( '' !== $erp7sync_key ) {
						$erp7sync_sanitized_extra[ $erp7sync_key ] = $erp7sync_label;
					}
				}

				$erp7sync_sanitized_extra['orders'] = __( 'Orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' );

				// Known catalogue tabs in a fixed order; anything else an add-on
				// registered still renders, just after them.
				foreach ( array( 'products', 'orders', 'customers' ) as $erp7sync_key ) {
					if ( isset( $erp7sync_sanitized_extra[ $erp7sync_key ] ) ) {
						$erp7sync_nav[ $erp7sync_key ] = array(
							'label' => $erp7sync_sanitized_extra[ $erp7sync_key ],
							'gated' => true,
						);
						unset( $erp7sync_sanitized_extra[ $erp7sync_key ] );
					}
				}
				foreach ( $erp7sync_sanitized_extra as $erp7sync_key => $erp7sync_label ) {
					$erp7sync_nav[ $erp7sync_key ] = array(
						'label' => $erp7sync_label,
						'gated' => true,
					);
				}

				// Field mapping sits with the catalogue tabs it configures.
				if ( function_exists( 'erp7sync_field_mapping_available' ) && erp7sync_field_mapping_available() ) {
					$erp7sync_nav['field-mapping'] = array(
						'label' => __( 'Field mapping', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						'gated' => true,
					);
				}

				// Health and Settings are never greyed out: an unconfigured or
				// broken store is exactly when you need the logs and the
				// credentials form. Their gated inner screens are held back by
				// resolve_subtab() instead.
				$erp7sync_nav['health'] = array(
					'label' => __( 'Health', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'gated' => false,
				);
				$erp7sync_nav['settings'] = array(
					'label' => __( 'Settings', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'gated' => false,
				);

				// Settings leads while the store is still being connected, then
				// moves to the end once it works — the day-to-day tabs are what an
				// established store actually opens.
				if ( ! $is_connected ) {
					$erp7sync_settings_entry = $erp7sync_nav['settings'];
					unset( $erp7sync_nav['settings'] );
					$erp7sync_nav = array( 'settings' => $erp7sync_settings_entry ) + $erp7sync_nav;
				}

				foreach ( $erp7sync_nav as $erp7sync_key => $erp7sync_entry ) {
					$erp7sync_classes = array( 'nav-tab' );
					if ( $active_tab === $erp7sync_key ) {
						$erp7sync_classes[] = 'nav-tab-active';
					}
					if ( ! empty( $erp7sync_entry['gated'] ) && ! $connection_configured ) {
						$erp7sync_classes[] = 'nav-tab-disabled';
					}
					?>
					<a href="<?php echo esc_url( erp7sync_admin_tab_url( $erp7sync_key ) ); ?>"
					   class="<?php echo esc_attr( implode( ' ', $erp7sync_classes ) ); ?>">
						<?php echo esc_html( $erp7sync_entry['label'] ); ?>
					</a>
					<?php
				}

				// Plans is a destination you visit rarely, so it sits apart from the
				// working tabs as a status pill: it doubles as the answer to
				// "what plan am I on?", which the tab label never gave.
				$erp7sync_on_free = function_exists( 'erp7sync_has_active_subscription' ) && ! erp7sync_has_active_subscription();
				// Granted access reads as paid everywhere, which is correct — but
				// "Pro plan active" on a store that never subscribed, with nothing
				// saying it ends, is how a free month quietly becomes a surprise.
				$erp7sync_comp_until = function_exists( 'erp7sync_comp_access_until' ) ? erp7sync_comp_access_until() : 0;
				$erp7sync_pill_title = $erp7sync_comp_until > 0
					/* translators: %s: the date the granted free access ends */
					? sprintf( __( 'Free access until %s. Subscribe before then to keep the paid features.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), erp7sync_comp_access_date( $erp7sync_comp_until ) )
					: '';
				?>
				<a href="<?php echo esc_url( erp7sync_admin_tab_url( 'features' ) ); ?>"
				   class="erp7sync-plan-pill <?php echo $erp7sync_on_free ? 'is-upgrade' : 'is-active'; ?> <?php echo 'features' === $active_tab ? 'is-current' : ''; ?>"
				   <?php echo '' !== $erp7sync_pill_title ? 'title="' . esc_attr( $erp7sync_pill_title ) . '"' : ''; ?>>
					<span class="erp7sync-plan-pill__star" aria-hidden="true">&#9733;</span>
					<?php
					if ( $erp7sync_comp_until > 0 ) {
						echo esc_html__( 'Free access', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
					} else {
						echo esc_html(
							$erp7sync_on_free
								? __( 'Upgrade', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
								: __( 'Pro plan active', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
						);
					}
					?>
				</a>
			</nav>
			</div><!-- .erp7sync-sticky-top -->

			<?php // WP admin JS relocates div.notice elements to just after this marker; without it they get wedged into the sticky header above. ?>
			<hr class="wp-header-end" />

			<div class="tab-content">
				<?php
				switch ( $active_tab ) {
					case 'features':
						$this->render_pricing_tab();
						break;
					case 'dashboard':
						$this->render_dashboard_tab();
						break;
					case 'health':
						$this->render_health_tab( $connection_configured );
						break;
					case 'settings':
						$this->render_settings_tab( $connection_configured );
						break;
					case 'products':
						$this->render_subtab_nav(
							'products',
							self::resolve_subtab( 'products', $connection_configured ),
							$connection_configured,
							__( 'Products', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
						);
						do_action( 'erp7sync_settings_render_tab_products' );
						break;
					case 'customers':
						do_action( 'erp7sync_settings_render_tab_customers' );
						break;
					case 'orders':
						$this->render_orders_tab();
						break;
					case 'field-mapping':
						$this->render_field_mapping_tab();
						break;
					case 'import':
						$this->render_import_tab();
						break;
					case 'export':
						$this->render_export_tab();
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
	/**
	 * Sub-tabs for a merged top-level tab.
	 *
	 * The first entry is the default. `requires_config` marks a screen that
	 * cannot do anything useful without saved credentials — the Cache table is
	 * filled over AJAX from Odoo, and the Configuration form lists values read
	 * from it — so those are held back rather than rendered empty.
	 *
	 * @param string $tab Top-level tab slug.
	 * @return array slug => array{label:string,requires_config:bool}
	 */
	public static function get_subtabs( $tab ) {
		$map = array(
			'health'   => array(
				'overview' => array(
					'label'           => __( 'Overview', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'requires_config' => false,
				),
				'logs'     => array(
					'label'           => __( 'Sync Logs', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'requires_config' => false,
				),
				'cache'    => array(
					'label'           => __( 'Cache', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'requires_config' => true,
				),
				// Open before Odoo is connected. A brand new store is the one
				// most likely to be importing a configuration, and requiring
				// a connection hid the screen from exactly that merchant.
				//
				// Nearly every setting in a file means the same thing with or
				// without Odoo. Only the handful naming an Odoo record need a
				// connection to check, and there is already an answer for when
				// they cannot be: they are carried as they are, and listed, so
				// the merchant knows to look at them once connected.
				'transfer' => array(
					'label'           => __( 'Move settings', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'requires_config' => false,
				),
				// Reads Odoo, so it waits for a connection.
				'compare'  => array(
					'label'           => __( 'Compare with Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'requires_config' => true,
				),
			),
			'products' => array(
				'sync'      => array(
					'label'           => __( 'Product Sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'requires_config' => false,
				),
				'inventory' => array(
					'label'           => __( 'Inventory', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'requires_config' => false,
				),
				'media'     => array(
					'label'           => __( 'Media', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'requires_config' => false,
				),
			),
			'settings' => array(
				'connection'    => array(
					'label'           => __( 'Connection', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'requires_config' => false,
				),
				'configuration' => array(
					'label'           => __( 'Sync defaults', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'requires_config' => true,
				),
			),
		);

		return isset( $map[ $tab ] ) ? $map[ $tab ] : array();
	}

	/**
	 * Where a settings save lands (QA BUG-18).
	 *
	 * Setup hands the admin on: a connection that works leads to Sync defaults,
	 * and the first Sync defaults save leads to the Dashboard. Those steps kept
	 * firing on every later save, so changing one field sent the admin
	 * somewhere else each time. Once setup is done, a save returns to its tab.
	 *
	 * @param string $form       'connection' or 'configuration'.
	 * @param bool   $connected  Whether the connection works now.
	 * @param bool   $setup_done Whether Sync defaults had been saved before.
	 * @return array{0:string,1:string} Tab and sub-tab.
	 */
	public static function after_save_destination( $form, $connected, $setup_done ) {
		if ( 'configuration' === $form ) {
			return ( $connected && ! $setup_done ) ? array( 'dashboard', '' ) : array( 'settings', 'configuration' );
		}
		return ( $connected && ! $setup_done ) ? array( 'settings', 'configuration' ) : array( 'settings', 'connection' );
	}

	/**
	 * Has this store saved Sync defaults at least once?
	 *
	 * sku_mapping is written by that form and by nothing else, so stores set up
	 * before this check existed count as set up too.
	 *
	 * @param mixed $settings Saved integration settings.
	 * @return bool
	 */
	public static function sync_defaults_saved( $settings ) {
		return is_array( $settings ) && array_key_exists( 'sku_mapping', $settings );
	}

	/**
	 * The Odoo language to show as selected.
	 *
	 * A saved choice always wins. A store that already saved its settings and
	 * never chose keeps Odoo's default: with a language set, Odoo matches and
	 * writes names in it, which must not change under an existing store. Only
	 * a new install starts on the site's language, and only when Odoo has it.
	 *
	 * @param string $saved      Saved code, '' when none.
	 * @param bool   $setup_done Whether the store has saved its settings before.
	 * @param array  $codes      Language codes installed in Odoo.
	 * @param string $locale     The site's locale, e.g. fr_FR.
	 * @return string
	 */
	public static function odoo_lang_preselect( $saved, $setup_done, $codes, $locale ) {
		if ( '' !== (string) $saved ) {
			return (string) $saved;
		}
		if ( $setup_done ) {
			return '';
		}
		return in_array( (string) $locale, array_map( 'strval', (array) $codes ), true ) ? (string) $locale : '';
	}

	/**
	 * Act on a changed Odoo language. Returns whether it changed.
	 *
	 * The connector learns the language at login, so the token is dropped and
	 * the next call logs in with the new one. The Odoo lists cached in the old
	 * language are dropped too.
	 *
	 * @param string $before Code before saving.
	 * @param string $after  Code after saving.
	 * @return bool
	 */
	public static function odoo_lang_changed( $before, $after ) {
		if ( (string) $before === (string) $after ) {
			return false;
		}
		delete_option( 'erp7sync_api_token' );
		if ( class_exists( 'ERP7Sync_Cache_Manager' ) ) {
			ERP7Sync_Cache_Manager::clear_cache( null );
		}
		if ( function_exists( 'erp7sync_flush_product_field_caches' ) ) {
			erp7sync_flush_product_field_caches();
		}
		return true;
	}

	/**
	 * Which sub-tab to render, from the URL but never trusting it.
	 *
	 * @param string $tab                   Top-level tab slug.
	 * @param bool   $connection_configured Whether credentials are saved.
	 * @return string Sub-tab slug, always one this tab actually has.
	 */
	public static function resolve_subtab( $tab, $connection_configured ) {
		$subtabs = self::get_subtabs( $tab );
		if ( empty( $subtabs ) ) {
			return '';
		}

		$default = (string) key( $subtabs );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin routing; value sanitized and allow-listed below.
		$requested = isset( $_GET['subtab'] ) ? sanitize_key( wp_unslash( $_GET['subtab'] ) ) : '';

		if ( '' === $requested || ! isset( $subtabs[ $requested ] ) ) {
			return $default;
		}

		if ( ! empty( $subtabs[ $requested ]['requires_config'] ) && ! $connection_configured ) {
			return $default;
		}

		return $requested;
	}

	/**
	 * Header row for a merged tab: title on the left, sub-tabs on the right.
	 *
	 * @param string $tab                   Top-level tab slug.
	 * @param string $active_subtab         Resolved sub-tab slug.
	 * @param bool   $connection_configured Whether credentials are saved.
	 * @param string $title                 Heading text.
	 * @param string $meta                  Optional markup shown beside the title.
	 * @return void
	 */
	private function render_subtab_nav( $tab, $active_subtab, $connection_configured, $title, $meta = '' ) {
		$subtabs = self::get_subtabs( $tab );
		if ( empty( $subtabs ) ) {
			return;
		}

		// The heading names the screen you are actually on, not the tab that
		// contains it: on Products → Inventory it reads "Inventory", not
		// "Products". $title stays the tab-level name and still labels the
		// sub-tab nav, where it describes the whole group rather than one entry.
		$heading = isset( $subtabs[ $active_subtab ]['label'] ) ? $subtabs[ $active_subtab ]['label'] : $title;
		?>
		<div class="erp7sync-subhead">
			<div class="erp7sync-subhead__title">
				<h2><?php echo esc_html( $heading ); ?></h2>
				<?php
				if ( '' !== $meta ) {
					// Caller-built markup, escaped at the point each part is assembled.
					echo $meta; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				}
				?>
			</div>
			<nav class="nav-tab-wrapper erp7sync-subnav" aria-label="<?php echo esc_attr( $title ); ?>">
				<?php
				foreach ( $subtabs as $slug => $entry ) {
					$classes = array( 'nav-tab' );
					if ( $slug === $active_subtab ) {
						$classes[] = 'nav-tab-active';
					}
					// Same class the primary nav uses, so admin.js unlocks these
					// live once a connection test succeeds.
					if ( ! empty( $entry['requires_config'] ) && ! $connection_configured ) {
						$classes[] = 'nav-tab-disabled';
					}
					?>
					<a href="<?php echo esc_url( erp7sync_admin_tab_url( $tab, $slug ) ); ?>"
					   class="<?php echo esc_attr( implode( ' ', $classes ) ); ?>"
					   <?php echo $slug === $active_subtab ? 'aria-current="page"' : ''; ?>>
						<?php echo esc_html( $entry['label'] ); ?>
					</a>
					<?php
				}
				?>
			</nav>
		</div>
		<?php
	}

	/**
	 * Health tab: connection state, sync logs and cache in one place.
	 *
	 * @param bool $connection_configured Whether credentials are saved.
	 * @return void
	 */
	private function render_health_tab( $connection_configured ) {
		$subtab = self::resolve_subtab( 'health', $connection_configured );

		$status = class_exists( 'ERP7Sync_Connection_Validator' )
			? ERP7Sync_Connection_Validator::get_connection_status()
			: array( 'is_valid' => false, 'has_settings' => false, 'last_test' => '' );

		$healthy = ! empty( $status['is_valid'] ) && ! empty( $status['has_settings'] );

		$meta  = '<span class="erp7sync-health-badge ' . ( $healthy ? 'is-ok' : 'is-warn' ) . '">';
		$meta .= $healthy
			? esc_html__( 'All systems OK', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
			: esc_html__( 'Needs attention', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		$meta .= '</span>';

		if ( ! empty( $status['last_test'] ) ) {
			// last_test already reads "3 days ago" — don't append a second "ago".
			$meta .= '<span class="erp7sync-subhead__meta">' . sprintf(
				/* translators: %s: how long ago the connection was last tested, e.g. "3 days ago". */
				esc_html__( 'Last checked %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				esc_html( $status['last_test'] )
			) . '</span>';
		}

		$this->render_subtab_nav(
			'health',
			$subtab,
			$connection_configured,
			__( 'Health', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			$meta
		);

		if ( 'logs' === $subtab ) {
			$this->render_logs_tab();
			return;
		}

		if ( 'cache' === $subtab ) {
			$this->render_cache_tab();
			return;
		}

		if ( 'transfer' === $subtab ) {
			$this->render_transfer_tab();
			return;
		}

		if ( 'compare' === $subtab ) {
			$this->render_compare_tab();
			return;
		}

		$this->render_health_overview( $status );
	}

	/**
	 * Settings tab: credentials and sync configuration in one place.
	 *
	 * @param bool $connection_configured Whether credentials are saved.
	 * @return void
	 */
	private function render_settings_tab( $connection_configured ) {
		$subtab = self::resolve_subtab( 'settings', $connection_configured );

		$this->render_subtab_nav(
			'settings',
			$subtab,
			$connection_configured,
			__( 'Settings', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
		);

		if ( 'configuration' === $subtab ) {
			$this->render_configuration_tab();
			return;
		}

		$this->render_connection_tab();
	}

	private function render_dashboard_tab() {
		$this->dashboard->render();
	}

	/**
	 * Queue one failed order for export again, from the dashboard table.
	 *
	 * Lives on the dashboard class; registered here because this constructor
	 * is where every other admin-ajax action for these screens is hooked.
	 */
	public function ajax_retry_order_export() {
		if ( ! is_object( $this->dashboard ) || ! is_callable( array( $this->dashboard, 'ajax_retry_order_export' ) ) ) {
			wp_send_json_error( array( 'message' => __( 'The dashboard is not available. Please reload the page.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
		$this->dashboard->ajax_retry_order_export();
	}

	/**
	 * Render pricing tab (subscription plans and status).
	 */
	private function render_pricing_tab() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view switch.
		$erp7sync_view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '';
		if ( 'billing' === $erp7sync_view && current_user_can( 'manage_options' ) ) {
			$this->render_billing_history_page();
			return;
		}
		if ( 'switch-yearly' === $erp7sync_view && current_user_can( 'manage_options' ) ) {
			$this->render_plan_change_page();
			return;
		}
		if ( in_array( $erp7sync_view, array( 'add-realtime-products', 'remove-realtime-products' ), true ) && current_user_can( 'manage_options' ) ) {
			$this->render_addon_confirm_page( 'add-realtime-products' === $erp7sync_view ? 'add' : 'remove' );
			return;
		}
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
		// The service's own usage verdict wins over local records: a stale
		// local "active" row (e.g. from the legacy billing system) must not
		// paint the Pro card as ACTIVE when the service says this store is on
		// the free tier. Usage unavailable (null) keeps the local fallback.
		if ( $has_active_subscription && function_exists( 'erp7sync_get_usage' ) ) {
			// Re-read live: a cached free snapshot from just before checkout must
			// not veto a subscription the service just confirmed.
			$erp7sync_pricing_usage = erp7sync_get_usage( true );
			if ( is_array( $erp7sync_pricing_usage ) && empty( $erp7sync_pricing_usage['unlimited'] ) ) {
				$has_subscription        = false;
				$has_active_subscription = false;
				$subscription            = null;
			}
		}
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
		// "Try again" from the pricing-unavailable notice: refetch now instead of
		// waiting out the retry window.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce verified on the next line.
		if ( isset( $_GET['erp7sync_reload_plans'] ) && current_user_can( 'manage_options' )
			&& function_exists( 'erp7sync_get_connector_pricing_plans' )
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This IS the verification.
			&& wp_verify_nonce( isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '', 'erp7sync_reload_plans' ) ) {
			erp7sync_get_connector_pricing_plans( true );
		}
		$plans = $subscription_frontend->get_default_plans();
		?>
		<div class="wrap erp7sync-pricing-wrap">
			<div class="erp7sync-card erp7sync-card--single erp7sync-pricing-shell">
			<div class="erp7sync-pricing-header">
				<h1><?php esc_html_e( 'Plans', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h1>
				<p class="erp7sync-pricing-subtitle">
					<?php
					esc_html_e( 'All sync features are included in this plugin. OdooConnector is the external cloud service that connects to your Odoo instance (optional paid plans for higher usage).', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
					?>
				</p>
			</div>

			<?php
			// NOTE: no `.wp-header-end` marker here — the page-level one (rendered
			// after the main settings header) already exists in this DOM. Two markers
			// make WP's notice-relocation JS insert after BOTH targets, which clones
			// every admin notice (duplicate free-plan banner).
			?>
			<?php if ( ! empty( $error ) ) : ?>
				<div class="erp7sync-pricing-alert erp7sync-pricing-alert--error">
					<strong><?php esc_html_e( 'Error', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
					<p><?php echo esc_html( $error ); ?></p>
				</div>
			<?php endif; ?>

			<?php
			// A canceled Stripe checkout returns with canceled=yes AND the leftover
			// notice=subscription_created — the "finalizing" alert would be wrong;
			// the consolation modal (admin_footer) handles that outcome instead.
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only Stripe return flag.
			$erp7sync_checkout_canceled = isset( $_GET['canceled'] ) && 'yes' === sanitize_text_field( wp_unslash( $_GET['canceled'] ) );
			?>
			<?php if ( ! empty( $notice ) && empty( $error ) && ! $erp7sync_checkout_canceled ) : ?>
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
				<?php elseif ( 'reactivated' === $notice ) : ?>
					<div class="erp7sync-pricing-alert erp7sync-pricing-alert--info">
						<strong><?php esc_html_e( 'Subscription reactivated', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
						<p><?php esc_html_e( 'The pending cancellation was removed — billing continues on your existing plan and dates.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
					</div>
				<?php elseif ( 'subscription_exists' === $notice ) : ?>
					<div class="erp7sync-pricing-alert erp7sync-pricing-alert--info">
						<strong><?php esc_html_e( 'Subscription already active', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
						<p><?php esc_html_e( 'This store already has an active service subscription — no new checkout is needed.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
					</div>
				<?php endif; ?>
			<?php endif; ?>

			<?php
			// Fallback for the Stripe checkout return: if the redirect still carries
			// success=yes, the callback handler did not process it (e.g. a checkout
			// URL minted before the return-token was introduced) — the admin must
			// still get an acknowledgement instead of a silent page.
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display of the Stripe return flag; no state change.
			$erp7sync_checkout_returned = isset( $_GET['success'] ) && 'yes' === sanitize_text_field( wp_unslash( $_GET['success'] ) );
			?>
			<?php if ( $erp7sync_checkout_returned && empty( $notice ) && empty( $error ) ) : ?>
				<div class="erp7sync-pricing-alert erp7sync-pricing-alert--info">
					<strong><?php esc_html_e( 'Payment received — thank you!', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
					<p><?php esc_html_e( 'Your subscription is being finalized with the payment provider. The status below updates automatically — reload this page in a moment if it still shows the old plan.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
				</div>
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
			<?php $this->render_addon_card( $has_active_subscription ); ?>
			</div><!-- .erp7sync-pricing-shell -->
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
	/**
	 * Billing history: every payment for this store's subscription.
	 *
	 * Reached from "View all payments" in the Pro plan card. The rows load after
	 * the page has drawn, as they do on the card, so the page opens at once.
	 */
	private function render_billing_history_page() {
		?>
		<div class="erp7sync-pricing-wrap erp7sync-billing-page">
			<a class="erp7sync-billing-page__back" href="<?php echo esc_url( erp7sync_admin_tab_url( 'features' ) ); ?>">
				<span aria-hidden="true">&larr;</span> <?php esc_html_e( 'Back to Plans', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
			</a>
			<section class="erp7sync-billing-history erp7sync-billing-history--page" data-erp7sync-billing-history data-scope="all" aria-labelledby="erp7sync-billing-page-title">
				<h2 id="erp7sync-billing-page-title" class="erp7sync-billing-page__title"><?php esc_html_e( 'Billing history', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h2>
				<p class="erp7sync-billing-page__intro"><?php esc_html_e( 'Every payment for your OdooConnector subscription, newest first. Invoices open on Stripe, where you can download them as a PDF.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
				<div class="erp7sync-billing-history__body" aria-live="polite">
					<p class="erp7sync-billing-history__note"><?php esc_html_e( 'Loading your payments…', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
				</div>
			</section>
		</div>
		<?php
	}

	/**
	 * Switch to yearly: the exact amount first, then the button.
	 *
	 * The price comes from Stripe (a preview of the change), loaded after the
	 * page draws. The yearly plan is worked out here from the connector's plans,
	 * never taken from the URL.
	 */
	private function render_plan_change_page() {
		$pair   = function_exists( 'erp7sync_plan_pair' ) && function_exists( 'erp7sync_get_connector_pricing_plans' )
			? erp7sync_plan_pair( erp7sync_get_connector_pricing_plans() )
			: array( 'yearly' => '' );
		$plans  = admin_url( 'admin.php?page=wc-odoo-settings&tab=features' );
		?>
		<div class="erp7sync-pricing-wrap erp7sync-billing-page">
			<a class="erp7sync-billing-page__back" href="<?php echo esc_url( $plans ); ?>"><span aria-hidden="true">&larr;</span> <?php esc_html_e( 'Back to Plans', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></a>
			<section class="erp7sync-billing-history erp7sync-billing-history--page erp7sync-plan-change" data-erp7sync-plan-change<?php echo '' === $pair['yearly'] ? ' data-erp7sync-unavailable' : ''; ?> aria-labelledby="erp7sync-plan-change-title">
				<h2 id="erp7sync-plan-change-title" class="erp7sync-billing-page__title"><?php esc_html_e( 'Switch to yearly billing', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h2>
				<p class="erp7sync-billing-page__intro"><?php esc_html_e( 'Nothing changes about what syncs. You pay once a year instead of monthly.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
				<div class="erp7sync-plan-change__body" aria-live="polite">
					<?php if ( '' === $pair['yearly'] ) : ?>
						<p class="erp7sync-card-on-file__note"><?php esc_html_e( 'Yearly billing isn’t available at the moment.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
					<?php else : ?>
						<p class="erp7sync-card-on-file__note"><?php esc_html_e( 'Working out the price…', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
					<?php endif; ?>
				</div>
				<p><a href="<?php echo esc_url( $plans ); ?>"><?php esc_html_e( 'Keep paying monthly', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></a></p>
			</section>
		</div>
		<?php
	}

	/**
	 * The Real-Time Product Sync add-on, under the plan cards.
	 *
	 * Shown only to a store with paid access, and only when the connector both
	 * lists the add-on and has said what this store can do with it: an older
	 * connector lists none, and a free store has nothing to add it to. The card
	 * never buys or removes by itself; both open a page that asks first.
	 *
	 * @param bool $has_active_subscription Whether the store has paid access.
	 */
	private function render_addon_card( $has_active_subscription ) {
		if ( ! $has_active_subscription || ! current_user_can( 'manage_options' ) || ! function_exists( 'erp7sync_get_connector_addons' ) ) {
			return;
		}
		$offer = null;
		foreach ( erp7sync_get_connector_addons() as $erp7sync_addon ) {
			if ( 'realtime_products' !== $erp7sync_addon['key'] ) {
				continue;
			}
			// The connector answers one entry for the store's own period when it
			// can be bought, and the PayPal refusal for that period. Any other
			// answer (no paid plan, a plan that cannot carry it) shows nothing.
			if ( true === $erp7sync_addon['available'] || 'card_only' === $erp7sync_addon['reason'] ) {
				$offer = $erp7sync_addon;
				break;
			}
		}
		if ( null === $offer ) {
			return;
		}
		$erp7sync_plans_url = erp7sync_admin_tab_url( 'features' );
		$erp7sync_price     = erp7sync_addon_price_label( $offer['price'], $offer['currency'], $offer['billing_period'] );
		$erp7sync_bought    = true === $offer['available'] && $offer['bought'];
		?>
		<section class="erp7sync-addon-card" aria-labelledby="erp7sync-addon-realtime-products-title">
			<div class="erp7sync-addon-card__main">
				<h3 id="erp7sync-addon-realtime-products-title" class="erp7sync-addon-card__title">
					<span class="dashicons dashicons-update" aria-hidden="true"></span>
					<?php echo esc_html( $offer['name'] ); ?>
					<?php if ( $erp7sync_bought ) : ?>
						<span class="erp7sync-addon-card__badge"><?php esc_html_e( 'On your plan', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
					<?php endif; ?>
				</h3>
				<p class="erp7sync-addon-card__text"><?php esc_html_e( 'Products you create or change in Odoo reach WooCommerce within about 30 seconds, instead of at the next scheduled import.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
				<?php if ( $erp7sync_bought ) : ?>
					<p class="erp7sync-addon-card__text">
						<?php esc_html_e( 'It is switched on and off in Products settings.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						<a href="<?php echo esc_url( erp7sync_admin_tab_url( 'products', 'sync' ) ); ?>"><?php esc_html_e( 'Open Products settings', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></a>
					</p>
				<?php endif; ?>
			</div>
			<div class="erp7sync-addon-card__side">
				<p class="erp7sync-addon-card__price"><?php echo esc_html( $erp7sync_price ); ?></p>
				<?php if ( $erp7sync_bought ) : ?>
					<a class="button erp7sync-addon-card__remove" href="<?php echo esc_url( add_query_arg( 'view', 'remove-realtime-products', $erp7sync_plans_url ) ); ?>"><?php esc_html_e( 'Remove', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></a>
				<?php elseif ( true === $offer['available'] ) : ?>
					<a class="button button-primary erp7sync-addon-card__add" href="<?php echo esc_url( add_query_arg( 'view', 'add-realtime-products', $erp7sync_plans_url ) ); ?>"><?php esc_html_e( 'Add to my plan', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></a>
				<?php else : ?>
					<p class="erp7sync-addon-card__note"><?php esc_html_e( 'Available with card payment', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
				<?php endif; ?>
			</div>
		</section>
		<?php
	}

	/**
	 * Asks before the add-on is bought or removed.
	 *
	 * Adding shows what Stripe will charge now (the part of the period that is
	 * left), read from the connector when this page opens; only its button
	 * buys. Removing needs no price, so it asks the connector nothing until
	 * the merchant confirms.
	 *
	 * @param string $doing 'add' or 'remove'.
	 */
	private function render_addon_confirm_page( $doing ) {
		$plans_url = erp7sync_admin_tab_url( 'features' );
		$problem   = '';
		$charge    = '';
		$trialing  = false;
		$then      = '';
		if ( 'add' === $doing ) {
			$result = function_exists( 'erp7sync_connector_request' )
				? erp7sync_connector_request( 'POST', 'billing/addons/realtime-products/preview', array(), 20 )
				: new WP_Error( 'erp7sync_missing', '' );
			if ( is_wp_error( $result ) ) {
				$problem = __( 'We couldn’t work out the price right now. Try again in a few minutes.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
			} elseif ( 200 !== $result['code'] || ! is_array( $result['data'] ) || ! isset( $result['data']['amount_due'] ) ) {
				$problem = erp7sync_realtime_products_addon_refusal_text( $result['reason'], $result['message'] );
			} else {
				$currency = isset( $result['data']['currency'] ) ? strtoupper( sanitize_key( (string) $result['data']['currency'] ) ) : 'USD';
				$amount   = number_format_i18n( (float) $result['data']['amount_due'], 2 );
				$charge   = 'USD' === $currency ? '$' . $amount . ' USD' : $amount . ' ' . $currency;
				// A newer connector also says whether the plan has yet to make
				// its first card payment (a free trial, or time already paid
				// through PayPal), the add-on's own price and when it is first
				// charged: until then Stripe charges nothing, and "$0.00" alone
				// reads as a broken price. An older connector sends none of these, and the
				// page stays as it was.
				$data      = $result['data'];
				$recurring = isset( $data['recurring_amount'] ) && is_numeric( $data['recurring_amount'] ) ? (float) $data['recurring_amount'] : 0.0;
				$next_at   = isset( $data['next_charge_at'] ) ? strtotime( (string) $data['next_charge_at'] ) : false;
				$period    = isset( $data['billing_period'] ) && 'year' === $data['billing_period'] ? 'year' : 'month';
				if ( $recurring > 0 && $next_at ) {
					$then     = array(
						'price' => erp7sync_addon_price_label( $recurring, isset( $data['currency'] ) ? sanitize_key( (string) $data['currency'] ) : 'usd', $period ),
						'day'   => wp_date( get_option( 'date_format' ), $next_at ),
					);
					$trialing = ! empty( $data['trialing'] ) && 0.0 === (float) $data['amount_due'];
				}
			}
		}
		?>
		<div class="erp7sync-pricing-wrap erp7sync-billing-page">
			<a class="erp7sync-billing-page__back" href="<?php echo esc_url( $plans_url ); ?>"><span aria-hidden="true">&larr;</span> <?php esc_html_e( 'Back to Plans', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></a>
			<section class="erp7sync-billing-history erp7sync-billing-history--page erp7sync-addon-confirm" aria-labelledby="erp7sync-addon-confirm-title">
				<?php if ( 'add' === $doing ) : ?>
					<h2 id="erp7sync-addon-confirm-title" class="erp7sync-billing-page__title"><?php esc_html_e( 'Add Real-Time Product Sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h2>
					<?php if ( '' !== $problem ) : ?>
						<p class="erp7sync-plan-change__problem" role="alert"><?php echo esc_html( $problem ); ?></p>
					<?php else : ?>
						<?php if ( $trialing ) : ?>
							<?php
							// Not "free trial": Stripe reports time a store already paid
							// through PayPal as trialing too, before the card's first payment.
							?>
							<p class="erp7sync-addon-confirm__charge"><?php esc_html_e( 'Nothing to pay now', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
							<p class="erp7sync-billing-page__intro">
								<?php
								/* translators: 1: date of the plan's first card payment, 2: add-on price, e.g. $50/year */
								echo esc_html( sprintf( __( 'Your plan’s first card payment is on %1$s. From then the add-on is %2$s, charged with your plan on the same card. Adding it does not switch it on: you do that in Products settings.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $then['day'], $then['price'] ) );
								?>
							</p>
						<?php else : ?>
							<p class="erp7sync-addon-confirm__charge">
								<?php
								/* translators: %s: amount with currency, e.g. $2.50 USD */
								echo esc_html( sprintf( __( 'You will be charged %s now', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $charge ) );
								?>
							</p>
							<?php if ( $then ) : ?>
								<p class="erp7sync-billing-page__intro">
									<?php
									/* translators: 1: add-on price, e.g. $5/month, 2: date of the next charge */
									echo esc_html( sprintf( __( 'That covers the rest of your current billing period. Then %1$s from %2$s, with your plan, on the same card. Adding it does not switch it on: you do that in Products settings.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $then['price'], $then['day'] ) );
									?>
								</p>
							<?php else : ?>
								<p class="erp7sync-billing-page__intro"><?php esc_html_e( 'That covers the rest of your current billing period. After that the add-on renews with your plan, on the same card. Adding it does not switch it on: you do that in Products settings.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
							<?php endif; ?>
						<?php endif; ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="erp7sync-addon-confirm__form" data-erp7sync-submit-once>
							<input type="hidden" name="action" value="erp7sync_addon_buy" />
							<?php wp_nonce_field( 'erp7sync_addon_buy', 'erp7sync_addon_buy_nonce' ); ?>
							<button type="submit" class="button button-primary erp7sync-plan-cta"><?php echo $trialing ? esc_html__( 'Add to my plan', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) : esc_html__( 'Confirm and pay', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></button>
						</form>
					<?php endif; ?>
					<p><a href="<?php echo esc_url( $plans_url ); ?>"><?php esc_html_e( 'Not now', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></a></p>
				<?php else : ?>
					<h2 id="erp7sync-addon-confirm-title" class="erp7sync-billing-page__title"><?php esc_html_e( 'Remove Real-Time Product Sync?', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h2>
					<p class="erp7sync-billing-page__intro"><?php esc_html_e( 'Products changed in Odoo will reach WooCommerce at the next scheduled import again, and the add-on’s rules are taken out of your Odoo. It stops now, and the unused part of this period is credited to your next invoice. Your plan stays as it is.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="erp7sync-addon-confirm__form" data-erp7sync-submit-once>
						<input type="hidden" name="action" value="erp7sync_addon_cancel" />
						<?php wp_nonce_field( 'erp7sync_addon_cancel', 'erp7sync_addon_cancel_nonce' ); ?>
						<button type="submit" class="button erp7sync-btn-cancel erp7sync-plan-cta"><?php esc_html_e( 'Remove the add-on', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></button>
					</form>
					<p><a href="<?php echo esc_url( $plans_url ); ?>"><?php esc_html_e( 'Keep it', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></a></p>
				<?php endif; ?>
			</section>
		</div>
		<?php
	}

	/**
	 * The priced confirmation for the switch-to-yearly page.
	 */
	public function ajax_plan_change_preview() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ), 403 );
		}
		$pair = erp7sync_plan_pair( erp7sync_get_connector_pricing_plans() );
		if ( '' === $pair['yearly'] ) {
			wp_send_json_success( array( 'html' => erp7sync_render_plan_change( new WP_Error( 'erp7sync_no_yearly', __( 'Yearly billing isn’t available at the moment.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ), '' ) ) );
		}
		$result = erp7sync_connector_request( 'POST', 'billing/change-plan/preview', array( 'plan_slug' => $pair['yearly'] ), 20 );
		if ( is_wp_error( $result ) ) {
			$preview = null;
		} elseif ( 200 !== $result['code'] ) {
			// The connector explains refusals in plain words: a failing payment,
			// a subscription set to end, already yearly.
			$preview = new WP_Error( 'erp7sync_plan_change', '' !== $result['message'] ? $result['message'] : __( 'The switch isn’t possible right now.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		} else {
			$preview = $result['data'];
		}
		wp_send_json_success( array( 'html' => erp7sync_render_plan_change( $preview, $pair['yearly'] ) ) );
	}

	private function render_pricing_tier_cards( $plans, $subscription, $has_active_subscription ) {
		$order_limit     = function_exists( 'erp7sync_get_lite_order_sync_monthly_limit' ) ? erp7sync_get_lite_order_sync_monthly_limit() : 10;
		// What the service actually allows, per bucket, when it has said so. The
		// three are separate settings on the service and need not agree, so one
		// number repeated three times is a claim about two buckets nobody made.
		// The old filterable constant stays as the fallback: this card is a price
		// list, so it has to state something even on a store that has never had
		// an answer.
		$erp7sync_allowance = function_exists( 'erp7sync_free_plan_allowance' ) ? erp7sync_free_plan_allowance() : null;
		if ( ! is_array( $erp7sync_allowance ) ) {
			$erp7sync_allowance = array(
				'orders'    => (int) $order_limit,
				'products'  => (int) $order_limit,
				'customers' => (int) $order_limit,
			);
		}
		// Monthly and yearly side by side. Monthly is the first non-yearly plan —
		// what this card showed before yearly existed. With no yearly plan in the
		// connector, $erp7sync_yearly stays null and the card is unchanged.
		$erp7sync_pair = function_exists( 'erp7sync_plan_pair' ) ? erp7sync_plan_pair( $plans ) : array( 'monthly' => '', 'yearly' => '' );
		$plan_slug     = '';
		$plan          = null;
		// Which plan this card is about. While a store still has paid access the
		// card is about the plan it pays for, even one that is no longer sold to
		// anyone; once it does not, the card is an offer, and the plan on offer is
		// the one the connector lists first.
		//
		// The connector marks the store's own plan current. plan_id names it as
		// well, for a connector too old to send the flag.
		if ( $has_active_subscription ) {
			foreach ( (array) $plans as $erp7sync_slug => $erp7sync_candidate ) {
				if ( is_array( $erp7sync_candidate ) && ! empty( $erp7sync_candidate['current'] ) ) {
					$plan_slug = (string) $erp7sync_slug;
					$plan      = $erp7sync_candidate;
					break;
				}
			}
			$erp7sync_own_slug = is_array( $subscription ) && ! empty( $subscription['plan_id'] ) ? sanitize_key( (string) $subscription['plan_id'] ) : '';
			if ( null === $plan && '' !== $erp7sync_own_slug && isset( $plans[ $erp7sync_own_slug ] ) && is_array( $plans[ $erp7sync_own_slug ] ) ) {
				$plan_slug = $erp7sync_own_slug;
				$plan      = $plans[ $erp7sync_own_slug ];
			}
		}
		if ( null === $plan && '' !== $erp7sync_pair['monthly'] ) {
			$plan_slug = $erp7sync_pair['monthly'];
			$plan      = $plans[ $plan_slug ];
		}
		// A catalogue of nothing but yearly plans still has something to show.
		if ( null === $plan && is_array( $plans ) && ! empty( $plans ) ) {
			$erp7sync_first = (string) array_key_first( $plans );
			if ( is_array( $plans[ $erp7sync_first ] ) ) {
				$plan_slug = $erp7sync_first;
				$plan      = $plans[ $erp7sync_first ];
			}
		}
		$erp7sync_yearly_slug = $erp7sync_pair['yearly'];
		$erp7sync_yearly      = '' !== $erp7sync_yearly_slug ? $plans[ $erp7sync_yearly_slug ] : null;
		$status          = is_array( $subscription ) ? ( $subscription['status'] ?? '' ) : '';
		$can_cancel      = is_array( $subscription ) && in_array( $status, array( 'active', 'paused', 'pending' ), true );
		$is_canceled     = in_array( $status, array( 'canceled', 'cancelled' ), true );
		// Admin-terminated on the service side: no residual access, no reactivation —
		// the store must purchase a new subscription.
		$is_terminated   = ( 'terminated' === $status );
		// The subscription row is the truth about what a store is being charged,
		// and the only source left when the connector cannot be reached — but only
		// while the store still has access. Once it does not, the row describes a
		// plan it can no longer buy, and showing that price above a button that
		// charges a different one is how a terminated store came to be quoted
		// $9.00 for a $15.00 plan.
		$erp7sync_from_row = $has_active_subscription && is_array( $subscription );
		$plan_name       = $erp7sync_from_row && ! empty( $subscription['plan_name'] ) ? $subscription['plan_name'] : ( is_array( $plan ) ? ( $plan['name'] ?? '' ) : '' );
		// Free-trial length for NEW checkouts (managed per plan in the connector
		// admin). Only advertised to stores without an active subscription.
		$erp7sync_trial_days      = ( ! $has_active_subscription && is_array( $plan ) && ! empty( $plan['trial_days'] ) ) ? absint( $plan['trial_days'] ) : 0;
		$erp7sync_subscribe_label = $erp7sync_trial_days > 0
			/* translators: %d: number of free-trial days */
			? sprintf( __( 'Start %d-day free trial', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $erp7sync_trial_days )
			: __( 'Subscribe to OdooConnector service', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		// Beside "Pay with PayPal" the card button names its own way of paying,
		// so the two read as a choice. A free trial keeps saying so.
		$erp7sync_card_label = $erp7sync_trial_days > 0
			? $erp7sync_subscribe_label
			: __( 'Pay with Stripe', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		$plan_price      = $erp7sync_from_row && isset( $subscription['price'] ) ? (float) $subscription['price'] : ( is_array( $plan ) ? (float) ( $plan['price'] ?? 0 ) : 0 );
		$billing_period  = $erp7sync_from_row && ! empty( $subscription['billing_period'] ) ? $subscription['billing_period'] : ( is_array( $plan ) ? ( $plan['billing_period'] ?? 'month' ) : 'month' );

		// Subscription dates for the service card (formatted, empty when absent/zero).
		// Key spelling differs by source: local DB rows use created_at, fresh
		// connector API responses use createdAt (Sequelize) — accept both.
		$has_subscription = is_array( $subscription ) && ! empty( $subscription );
		// A row exists from the moment checkout opens, which is not the same as
		// having something to bill. The payment-method and payments sections key
		// off this instead, so an abandoned checkout stops being offered an
		// "Add card" button for a subscription that does not exist yet.
		$erp7sync_can_bill = function_exists( 'erp7sync_subscription_has_billing_relationship' )
			? erp7sync_subscription_has_billing_relationship( $subscription )
			: $has_subscription;
		// Nothing to sell: say so, rather than drawing a Pro card with no price
		// and no button. 'unreachable' = the connector could not be called;
		// 'none' = it answered, and has no plan for this store.
		$erp7sync_no_plan = '';
		if ( ! $has_active_subscription && ! is_array( $plan ) ) {
			$erp7sync_no_plan = ( function_exists( 'erp7sync_pricing_plans_unavailable' ) && erp7sync_pricing_plans_unavailable() )
				? 'unreachable'
				: 'none';
		}
		$erp7sync_retry_plans_url = wp_nonce_url(
			erp7sync_admin_tab_url( 'features', '', array( 'erp7sync_reload_plans' => 1 ) ),
			'erp7sync_reload_plans'
		);
		// Only when the store is choosing a subscription: a live one shows its own
		// plan, and moving an existing subscriber to yearly is a separate flow.
		$erp7sync_show_switch = ! $has_active_subscription && is_array( $plan ) && is_array( $erp7sync_yearly );
		$erp7sync_periods     = $erp7sync_show_switch
			? array( 'month' => $plan_slug, 'year' => $erp7sync_yearly_slug )
			: array( 'month' => $plan_slug );
		$erp7sync_format_sub_date = static function ( $erp7sync_dt ) {
			$erp7sync_ts = ! empty( $erp7sync_dt ) ? strtotime( (string) $erp7sync_dt ) : 0;
			return ( $erp7sync_ts && $erp7sync_ts > 0 ) ? date_i18n( get_option( 'date_format' ), $erp7sync_ts ) : '';
		};
		$subscription_started_display   = $has_subscription ? $erp7sync_format_sub_date( $subscription['created_at'] ?? $subscription['createdAt'] ?? '' ) : '';
		$subscription_next_bill_display = $has_subscription ? $erp7sync_format_sub_date( $subscription['next_payment_date'] ?? '' ) : '';
		$subscription_end_display       = $has_subscription ? $erp7sync_format_sub_date( $subscription['end_date'] ?? '' ) : '';
		// A granted store has no subscription row, so the cards below offer it the
		// free plan while everything it syncs is unlimited. Say what is actually
		// going on, above the cards, rather than leaving the two to contradict
		// each other.
		$erp7sync_pricing_comp = function_exists( 'erp7sync_comp_access_until' ) ? erp7sync_comp_access_until() : 0;
		if ( $erp7sync_pricing_comp > 0 ) :
			$erp7sync_pricing_comp_days = erp7sync_comp_access_days_left( $erp7sync_pricing_comp );
			?>
			<div class="erp7sync-comp-note">
				<span class="dashicons dashicons-clock" aria-hidden="true"></span>
				<div>
					<strong>
						<?php
						printf(
							/* translators: %s: the date the granted free access ends */
							esc_html__( 'Free access until %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
							esc_html( erp7sync_comp_access_date( $erp7sync_pricing_comp ) )
						);
						?>
					</strong>
					<p>
						<?php
						printf(
							/* translators: %d: whole days of free access left */
							esc_html( _n( 'Support granted this store every paid feature for %d more day. Subscribe before it ends to keep them — until then there is nothing to pay.', 'Support granted this store every paid feature for %d more days. Subscribe before it ends to keep them — until then there is nothing to pay.', $erp7sync_pricing_comp_days, 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ),
							(int) $erp7sync_pricing_comp_days
						);
						?>
					</p>
				</div>
			</div>
			<?php
		endif;
		?>
		<div class="erp7sync-plan-cards<?php echo $has_active_subscription ? ' erp7sync-plan-cards--single' : ''; ?>">
			<?php if ( ! $has_active_subscription ) : ?>
			<article class="erp7sync-pricing-card erp7sync-plan-card--free">
				<header class="erp7sync-pricing-card__header">
					<h2><?php esc_html_e( 'Free', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h2>
					<?php if ( ! $has_active_subscription ) : ?>
						<span class="erp7sync-card__badge erp7sync-card__badge--active"><?php esc_html_e( 'Current plan', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
					<?php endif; ?>
				</header>
				<div class="erp7sync-plan-price">
					<span class="erp7sync-plan-price__amount">$0</span>
					<span class="erp7sync-plan-price__period"><?php esc_html_e( 'forever', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
				</div>
				<ul class="erp7sync-hero__features">
					<li>
						<?php
						printf(
							/* translators: %s: the free monthly allowance, e.g. "10 orders, 10 products and 10 customers" */
							esc_html__( '%s synced per month', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
							esc_html( erp7sync_free_plan_allowance_phrase( $erp7sync_allowance ) )
						);
						?>
					</li>
					<li><?php esc_html_e( 'Invoices, payments & refund sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></li>
					<li><?php esc_html_e( 'Scheduled & real-time automation', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></li>
					<li class="erp7sync-plan-card__feature--no"><?php esc_html_e( 'Inventory & price sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></li>
				</ul>
				<?php $this->render_usage_meters( $has_active_subscription ); ?>
			</article>
			<?php endif; ?>
			<?php
			// The comparison table is captured here and re-emitted inside the
			// collapsed "full comparison" section after the plan cards.
			ob_start();
			$feature_groups = function_exists( 'erp7sync_get_feature_groups' ) ? erp7sync_get_feature_groups() : array();
			$pro_price_sub   = $plan_price > 0
				/* translators: 1: price, 2: billing period */
				? sprintf( __( '$%1$s/%2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), number_format( $plan_price, 2 ), $billing_period )
				: __( 'Unlimited sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
			?>
			<div class="erp7sync-compare-wrap">
				<table class="erp7sync-compare-table">
					<thead>
						<tr>
							<th scope="col" class="erp7sync-compare-table__feature"><?php esc_html_e( 'Feature', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
							<th scope="col">
								<span class="erp7sync-compare-table__plan-name"><?php esc_html_e( 'Free', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
								<span class="erp7sync-compare-table__plan-sub"><?php esc_html_e( '$0 forever', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</th>
							<th scope="col" class="erp7sync-compare-table__pro">
								<span class="erp7sync-compare-table__plan-badge"><?php esc_html_e( 'Most popular', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
								<span class="erp7sync-compare-table__plan-name"><?php esc_html_e( 'Pro', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
								<span class="erp7sync-compare-table__plan-sub"><?php echo esc_html( $pro_price_sub ); ?></span>
							</th>
						</tr>
					</thead>
				<?php foreach ( $feature_groups as $group ) : ?>
						<?php $group_free = ! empty( $group['free'] ); ?>
						<tbody class="erp7sync-compare-group is-collapsed">
							<tr class="erp7sync-compare-table__section">
								<th colspan="3" scope="colgroup">
									<button type="button" class="erp7sync-compare-toggle" aria-expanded="false">
										<span class="dashicons dashicons-<?php echo esc_attr( $group['icon'] ); ?>" aria-hidden="true"></span>
										<?php echo esc_html( $group['title'] ); ?>
										<span class="erp7sync-compare-toggle__count"><?php echo esc_html( number_format_i18n( count( $group['items'] ) ) ); ?></span>
										<span class="dashicons dashicons-arrow-down-alt2 erp7sync-compare-toggle__chevron" aria-hidden="true"></span>
									</button>
								</th>
							</tr>
							<?php foreach ( $group['items'] as $feature ) : ?>
								<tr>
									<th scope="row"><?php echo esc_html( $feature ); ?></th>
									<td>
										<?php if ( $group_free ) : ?>
											<span class="erp7sync-compare-yes" aria-hidden="true">✓</span><span class="screen-reader-text"><?php esc_html_e( 'Included', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
										<?php else : ?>
											<span class="erp7sync-compare-no" aria-hidden="true">—</span><span class="screen-reader-text"><?php esc_html_e( 'Not included', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
										<?php endif; ?>
									</td>
									<td><span class="erp7sync-compare-yes" aria-hidden="true">✓</span><span class="screen-reader-text"><?php esc_html_e( 'Included', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					<?php endforeach; ?>
					<tbody>
						<tr class="erp7sync-compare-table__section">
							<th colspan="3" scope="colgroup">
								<span class="dashicons dashicons-cloud" aria-hidden="true"></span>
								<?php esc_html_e( 'OdooConnector cloud service', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</th>
						</tr>
						<?php
						// Keyed by bucket: each row carries its own allowance, because
						// the service sets the three separately.
						$erp7sync_metered_rows = array(
							'orders'    => __( 'Order syncs (with invoices & payments)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
							'products'  => __( 'Product syncs (import & export)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
							'customers' => __( 'Customer syncs', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						);
						?>
						<?php foreach ( $erp7sync_metered_rows as $erp7sync_bucket => $erp7sync_metered_label ) : ?>
							<tr>
								<th scope="row"><?php echo esc_html( $erp7sync_metered_label ); ?></th>
								<td><span class="erp7sync-limit-chip"><?php
									printf(
										/* translators: %d: free syncs per month */
										esc_html__( '%d/mo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
										(int) $erp7sync_allowance[ $erp7sync_bucket ]
									);
								?></span></td>
								<td><strong><?php esc_html_e( 'Unlimited', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong></td>
							</tr>
						<?php endforeach; ?>
						<tr>
							<th scope="row"><?php esc_html_e( 'Inventory & price sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
							<td><span class="erp7sync-compare-no" aria-hidden="true">—</span><span class="screen-reader-text"><?php esc_html_e( 'Not included', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span></td>
							<td><span class="erp7sync-compare-yes" aria-hidden="true">✓</span><span class="screen-reader-text"><?php esc_html_e( 'Included', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span></td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Email support', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
							<td><span class="erp7sync-compare-no" aria-hidden="true">—</span><span class="screen-reader-text"><?php esc_html_e( 'Not included', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span></td>
							<td><span class="erp7sync-compare-yes" aria-hidden="true">✓</span><span class="screen-reader-text"><?php esc_html_e( 'Included', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span></td>
						</tr>
						<tr class="erp7sync-compare-table__cta">
							<th scope="row"><?php esc_html_e( 'Price', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
							<td><strong><?php esc_html_e( 'Free', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong></td>
							<td>
								<?php if ( $has_active_subscription && $is_canceled ) : ?>
									<span class="sync-status sync-status-muted"><?php esc_html_e( 'Canceled — active until term ends', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
								<?php elseif ( $has_active_subscription ) : ?>
									<span class="erp7sync-card__badge erp7sync-card__badge--active"><?php esc_html_e( 'Current plan', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
								<?php elseif ( is_array( $plan ) && '' !== $plan_slug ) : ?>
									<?php $this->render_subscribe_forms( $erp7sync_periods, __( 'Upgrade to Pro', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>
									<p class="erp7sync-trust-mini">
										<span class="dashicons dashicons-lock" aria-hidden="true"></span>
										<?php esc_html_e( 'Secure checkout by Stripe', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
									</p>
								<?php endif; ?>
							</td>
						</tr>
					</tbody>
				</table>
			</div>
			<?php $erp7sync_compare_html = ob_get_clean(); ?>

		<aside class="erp7sync-pricing-card erp7sync-pricing-card--hero">
			<span class="erp7sync-plan-card__popular"><?php esc_html_e( 'Most popular', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
			<header class="erp7sync-pricing-card__header erp7sync-hero__header">
				<h2><?php esc_html_e( 'OdooConnector Pro', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h2>
				<?php
				// One place decides this, so the pill cannot say "Active" on a
				// card that is offering a free trial underneath it.
				$erp7sync_pill = function_exists( 'erp7sync_subscription_status_pill' )
					? erp7sync_subscription_status_pill( $status, $has_active_subscription, $is_terminated, $is_canceled )
					: array( 'label' => '', 'class' => '' );
				?>
				<?php if ( '' !== $erp7sync_pill['label'] ) : ?>
					<span class="sync-status <?php echo esc_attr( $erp7sync_pill['class'] ); ?>">
						<?php echo esc_html( $erp7sync_pill['label'] ); ?>
					</span>
				<?php endif; ?>
			</header>
			<?php if ( $erp7sync_show_switch ) : ?>
				<?php $this->render_plan_period_choice( $plan, $erp7sync_yearly ); ?>
			<?php elseif ( $plan_price > 0 || $plan_name ) : ?>
				<div class="erp7sync-plan-price">
					<?php if ( $plan_price > 0 ) : ?>
						<span class="erp7sync-plan-price__amount">$<?php echo esc_html( number_format( $plan_price, 2 ) ); ?></span>
						<span class="erp7sync-plan-price__period">/<?php echo esc_html( $billing_period ); ?></span>
					<?php endif; ?>
					<?php if ( $plan_name ) : ?>
						<span class="erp7sync-plan-price__period"><?php echo $plan_price > 0 ? ' — ' : ''; ?><?php echo esc_html( $plan_name ); ?></span>
					<?php endif; ?>
				</div>
			<?php endif; ?>
			<?php if ( $erp7sync_trial_days > 0 && ! $erp7sync_show_switch ) : ?>
				<div class="erp7sync-trial-badge">
					<span class="dashicons dashicons-clock" aria-hidden="true"></span>
					<?php
					printf(
						/* translators: %d: number of free-trial days */
						esc_html__( 'Try free for %d days — first charge after the trial. Cancel anytime.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						$erp7sync_trial_days
					);
					?>
				</div>
			<?php endif; ?>
			<ul class="erp7sync-hero__features">
				<li><?php esc_html_e( 'Unlimited order, product & customer sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></li>
				<li><?php esc_html_e( 'Inventory & price sync, per warehouse', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></li>
				<li><?php esc_html_e( 'Real-time sync the moment things change', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></li>
				<li><?php esc_html_e( 'Priority email support', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></li>
				<li><?php esc_html_e( 'All features built into this plugin — nothing extra to install', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></li>
			</ul>
			<?php if ( $has_subscription && ( $subscription_started_display || $subscription_next_bill_display || ( ( $is_canceled || $is_terminated ) && $subscription_end_display ) ) ) : ?>
				<dl class="erp7sync-subscription-dates">
					<?php if ( $subscription_started_display ) : ?>
						<div class="erp7sync-subscription-dates__row">
							<dt><?php esc_html_e( 'Activated on', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></dt>
							<dd><?php echo esc_html( $subscription_started_display ); ?></dd>
						</div>
					<?php endif; ?>
					<?php if ( $is_terminated && $subscription_end_display ) : ?>
						<div class="erp7sync-subscription-dates__row">
							<dt><?php esc_html_e( 'Ended on', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></dt>
							<dd><?php echo esc_html( $subscription_end_display ); ?></dd>
						</div>
					<?php elseif ( $is_canceled && $subscription_end_display ) : ?>
						<div class="erp7sync-subscription-dates__row">
							<dt><?php esc_html_e( 'Access until', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></dt>
							<dd><?php echo esc_html( $subscription_end_display ); ?></dd>
						</div>
					<?php elseif ( ! $has_active_subscription && $subscription_end_display ) : ?>
						<?php // The period ran out without the service closing the record. Say
							// when access stopped rather than naming a billing date that has
							// already passed and will never be charged. ?>
						<div class="erp7sync-subscription-dates__row">
							<dt><?php esc_html_e( 'Access ended', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></dt>
							<dd><?php echo esc_html( $subscription_end_display ); ?></dd>
						</div>
					<?php elseif ( $subscription_next_bill_display && $has_active_subscription && ! $is_canceled && ! $is_terminated ) : ?>
						<div class="erp7sync-subscription-dates__row">
							<dt><?php esc_html_e( 'Next billing date', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></dt>
							<dd><?php echo esc_html( $subscription_next_bill_display ); ?></dd>
						</div>
					<?php endif; ?>
					<?php if ( $billing_period && $plan_price > 0 ) : ?>
						<div class="erp7sync-subscription-dates__row">
							<dt><?php esc_html_e( 'Billing cycle', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></dt>
							<dd>
								<?php
								/* translators: %s: billing period, e.g. month */
								echo esc_html( sprintf( __( 'Every %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $billing_period ) );
								?>
							</dd>
						</div>
					<?php endif; ?>
				</dl>
			<?php endif; ?>
			<?php
			// A monthly subscriber can move to yearly in place. Only offered while
			// the subscription is healthy; the connector refuses otherwise anyway.
			$erp7sync_offer_yearly = $has_active_subscription && ! $is_canceled && ! $is_terminated
				&& is_array( $erp7sync_yearly ) && 'month' === strtolower( (string) $billing_period )
				&& current_user_can( 'manage_options' );
			if ( $erp7sync_offer_yearly ) :
				$erp7sync_offer_saving = erp7sync_yearly_saving( $plan_price, $erp7sync_yearly['price'] ?? 0 );
				?>
				<div class="erp7sync-yearly-offer">
					<span class="dashicons dashicons-tag" aria-hidden="true"></span>
					<span class="erp7sync-yearly-offer__text">
						<?php
						echo esc_html(
							$erp7sync_offer_saving['amount'] > 0
								/* translators: 1: yearly price, e.g. $100, 2: twelve monthly payments, e.g. $180, 3: amount saved, e.g. $80 */
								? sprintf( __( 'Pay %1$s a year instead of %2$s — save %3$s by switching to yearly billing.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), '$' . number_format( (float) ( $erp7sync_yearly['price'] ?? 0 ), 0 ), '$' . number_format( $plan_price * 12, 0 ), '$' . number_format( $erp7sync_offer_saving['amount'], 0 ) )
								: __( 'Yearly billing is available.', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
						);
						?>
					</span>
					<a class="erp7sync-yearly-offer__link" href="<?php echo esc_url( erp7sync_admin_tab_url( 'features', '', array( 'view' => 'switch-yearly' ) ) ); ?>"><?php esc_html_e( 'Switch to yearly', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></a>
				</div>
			<?php endif; ?>
			<?php
			// A store paying by card can move the same plan to PayPal. PayPal's
			// first charge falls when the card's paid period ends, and the card
			// subscription is ended only once PayPal has been approved.
			$erp7sync_paypal_move = ( ! $is_canceled && ! $is_terminated && current_user_can( 'manage_options' ) )
				? erp7sync_paypal_move_slug( $subscription, $plans )
				: '';
			if ( '' !== $erp7sync_paypal_move ) :
				?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="erp7sync-yearly-offer erp7sync-paypal-move">
					<span class="dashicons dashicons-money-alt" aria-hidden="true"></span>
					<span class="erp7sync-yearly-offer__text"><?php esc_html_e( 'Rather pay with PayPal? Your plan stays the same, and PayPal’s first charge is when your current period ends.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
					<input type="hidden" name="action" value="subscribe" />
					<input type="hidden" name="plan_slug" value="<?php echo esc_attr( $erp7sync_paypal_move ); ?>" />
					<input type="hidden" name="gateway" value="paypal" />
					<?php wp_nonce_field( 'odoo_subscribe_' . $erp7sync_paypal_move, 'odoo_subscribe_nonce' ); ?>
					<button type="submit" class="erp7sync-yearly-offer__link erp7sync-paypal-move__button"><?php esc_html_e( 'Switch to PayPal', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></button>
				</form>
			<?php endif; ?>
			<?php
			// And a store paying with PayPal can move back to card. The card is
			// first charged when the PayPal period ends; the connector cancels
			// PayPal once the card checkout is finished.
			$erp7sync_card_move = ( ! $is_canceled && ! $is_terminated && current_user_can( 'manage_options' ) )
				? erp7sync_card_move_slug( $subscription, $plans )
				: '';
			if ( '' !== $erp7sync_card_move ) :
				?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="erp7sync-yearly-offer erp7sync-paypal-move">
					<span class="dashicons dashicons-id-alt" aria-hidden="true"></span>
					<span class="erp7sync-yearly-offer__text"><?php esc_html_e( 'Rather pay by card? Your plan stays the same, and the card’s first charge is when your PayPal period ends.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
					<input type="hidden" name="action" value="subscribe" />
					<input type="hidden" name="plan_slug" value="<?php echo esc_attr( $erp7sync_card_move ); ?>" />
					<?php wp_nonce_field( 'odoo_subscribe_' . $erp7sync_card_move, 'odoo_subscribe_nonce' ); ?>
					<button type="submit" class="erp7sync-yearly-offer__link erp7sync-paypal-move__button"><?php esc_html_e( 'Switch to card', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></button>
				</form>
			<?php endif; ?>
			<?php
			// Back from Stripe's card page: one notice, for this admin, once.
			$erp7sync_card_notice = current_user_can( 'manage_options' ) ? get_transient( 'erp7sync_card_notice_' . get_current_user_id() ) : false;
			if ( is_array( $erp7sync_card_notice ) && ! empty( $erp7sync_card_notice['message'] ) ) :
				delete_transient( 'erp7sync_card_notice_' . get_current_user_id() );
				$erp7sync_notice_type = in_array( $erp7sync_card_notice['type'], array( 'success', 'error', 'info' ), true ) ? $erp7sync_card_notice['type'] : 'info';
				?>
				<div class="erp7sync-card-notice is-<?php echo esc_attr( $erp7sync_notice_type ); ?>" role="<?php echo 'error' === $erp7sync_notice_type ? 'alert' : 'status'; ?>">
					<span class="dashicons dashicons-<?php echo 'success' === $erp7sync_notice_type ? 'yes-alt' : ( 'error' === $erp7sync_notice_type ? 'warning' : 'info-outline' ); ?>" aria-hidden="true"></span>
					<?php echo esc_html( $erp7sync_card_notice['message'] ); ?>
				</div>
			<?php endif; ?>
			<?php if ( $erp7sync_can_bill && ! $is_terminated && current_user_can( 'manage_options' ) ) : ?>
				<section class="erp7sync-card-on-file" data-erp7sync-payment-method aria-labelledby="erp7sync-card-on-file-title">
					<h4 id="erp7sync-card-on-file-title" class="erp7sync-billing-history__title"><?php esc_html_e( 'Payment method', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h4>
					<div class="erp7sync-card-on-file__body" aria-live="polite">
						<p class="erp7sync-card-on-file__note"><?php esc_html_e( 'Loading your payment method…', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
					</div>
				</section>
			<?php endif; ?>
			<?php if ( $erp7sync_can_bill && current_user_can( 'manage_options' ) ) : ?>
				<section class="erp7sync-billing-history" data-erp7sync-billing-history aria-labelledby="erp7sync-billing-history-title">
					<h4 id="erp7sync-billing-history-title" class="erp7sync-billing-history__title"><?php esc_html_e( 'Recent payments', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h4>
					<div class="erp7sync-billing-history__body" aria-live="polite">
						<p class="erp7sync-billing-history__note"><?php esc_html_e( 'Loading your payments…', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
					</div>
				</section>
			<?php endif; ?>
			<footer class="erp7sync-pricing-card__footer">
				<?php if ( $has_active_subscription && $can_cancel ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="odoo-cancel-subscription-form"
						data-confirm="<?php echo esc_attr__( 'Cancel your OdooConnector service subscription? Access continues until the end of the billing period.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>">
						<?php wp_nonce_field( 'odoo_cancel_subscription', 'odoo_cancel_subscription_nonce' ); ?>
						<input type="hidden" name="action" value="cancel_subscription" />
						<button type="submit" class="button erp7sync-btn-cancel erp7sync-plan-cta"><?php esc_html_e( 'Cancel service subscription', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></button>
					</form>
					<p class="erp7sync-pricing-card__hint"><?php esc_html_e( 'Canceling keeps your access until the end of the paid period — no questions asked.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
				<?php elseif ( $is_terminated ) : ?>
					<p class="erp7sync-pricing-card__hint"><?php esc_html_e( 'This service subscription was ended by the OdooConnector service and can no longer be reactivated. Subscribe again to continue using the paid service.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
					<?php if ( is_array( $plan ) && '' !== $plan_slug ) : ?>
						<?php $this->render_subscribe_forms( $erp7sync_periods, $erp7sync_subscribe_label, $erp7sync_card_label ); ?>
						<?php $this->render_trust_signals(); ?>
					<?php elseif ( '' !== $erp7sync_no_plan ) : ?>
						<?php
						// Told to subscribe again, with nothing to subscribe to. This
						// branch answers before the no-plan one below, so without this
						// the store was left with the instruction and no explanation.
						$this->render_no_plan_alert( $erp7sync_no_plan, $erp7sync_retry_plans_url );
						?>
					<?php endif; ?>
				<?php elseif ( $has_active_subscription && $is_canceled ) : ?>
					<p class="erp7sync-pricing-card__hint"><?php esc_html_e( 'Service subscription canceled; access continues until the prepaid term ends.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
					<?php
					// PayPal cannot reopen a cancelled subscription, so a PayPal store
					// starts a new one for the same plan, by PayPal or by card. Either
					// starts when the paid period ends.
					$erp7sync_resub_slug = erp7sync_paypal_resubscribe_slug( $subscription, $plans );
					if ( '' !== $erp7sync_resub_slug ) :
						$erp7sync_resub_paypal = in_array( 'paypal', erp7sync_plan_gateways( $plans[ $erp7sync_resub_slug ] ), true );
						?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="odoo-plan-form">
							<?php wp_nonce_field( 'odoo_subscribe_' . $erp7sync_resub_slug, 'odoo_subscribe_nonce' ); ?>
							<input type="hidden" name="action" value="subscribe" />
							<input type="hidden" name="plan_slug" value="<?php echo esc_attr( $erp7sync_resub_slug ); ?>" />
							<?php if ( $erp7sync_resub_paypal ) : ?>
								<button type="submit" name="gateway" value="paypal" class="button button-primary erp7sync-plan-cta"><?php esc_html_e( 'Resubscribe with PayPal — keep my plan', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></button>
								<button type="submit" class="button erp7sync-plan-cta erp7sync-plan-cta--paypal"><?php esc_html_e( 'Resubscribe by card instead', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></button>
							<?php else : ?>
								<button type="submit" class="button button-primary erp7sync-plan-cta"><?php esc_html_e( 'Resubscribe by card — keep my plan', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></button>
							<?php endif; ?>
						</form>
						<p class="erp7sync-pricing-card__hint"><?php esc_html_e( 'Nothing is charged until your paid period ends.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
					<?php else : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="odoo-plan-form">
							<?php wp_nonce_field( 'odoo_reactivate_subscription', 'odoo_reactivate_subscription_nonce' ); ?>
							<input type="hidden" name="action" value="reactivate_subscription" />
							<button type="submit" class="button button-primary erp7sync-plan-cta"><?php esc_html_e( 'Resubscribe — keep my plan', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></button>
						</form>
					<?php endif; ?>
				<?php elseif ( is_array( $plan ) && '' !== $plan_slug ) : ?>
					<?php $this->render_subscribe_forms( $erp7sync_periods, $erp7sync_subscribe_label, $erp7sync_card_label ); ?>
					<?php $this->render_trust_signals(); ?>
				<?php elseif ( '' !== $erp7sync_no_plan ) : ?>
					<?php $this->render_no_plan_alert( $erp7sync_no_plan, $erp7sync_retry_plans_url ); ?>
				<?php endif; ?>
				<?php if ( function_exists( 'erp7sync_render_social_proof' ) ) { erp7sync_render_social_proof(); } ?>
			</footer>
		</aside>
		</div>

		<details class="erp7sync-pricing-card erp7sync-compare-details">
			<summary>
				<span class="dashicons dashicons-list-view" aria-hidden="true"></span>
				<?php esc_html_e( 'See the full Free vs Pro comparison', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
				<span class="dashicons dashicons-arrow-down-alt2 erp7sync-compare-details__chevron" aria-hidden="true"></span>
			</summary>
			<p class="erp7sync-compare-details__sub">
				<?php
				printf(
					/* translators: %s: the free monthly allowance, e.g. "10 orders, 10 products and 10 customers" */
					esc_html__( 'Free includes %s synced per month. Pro removes the limits.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					esc_html( erp7sync_free_plan_allowance_phrase( $erp7sync_allowance ) )
				);
				?>
			</p>
			<?php
			// Buffered plugin-generated markup from above; already escaped at build time.
			echo $erp7sync_compare_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			?>
		</details>
		<?php
	}

	/**
	 * Why there is no plan to buy, and what the merchant can do about it.
	 *
	 * Shared by the two places that can reach it: a store choosing a plan, and
	 * a store the service has terminated. Both are being told to subscribe, so
	 * both have to be told when there is nothing to subscribe to.
	 *
	 * @param string $reason    'unreachable' (the connector could not be called)
	 *                          or 'none' (it answered, and has no plan for this store).
	 * @param string $retry_url Nonced URL that refetches the plans.
	 */
	private function render_no_plan_alert( $reason, $retry_url ) {
		?>
		<div class="erp7sync-pricing-alert erp7sync-pricing-alert--warning">
			<strong><?php esc_html_e( 'Pricing is unavailable right now', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
			<p>
				<?php if ( 'unreachable' === $reason ) : ?>
					<?php esc_html_e( 'We could not reach the OdooConnector service to load the plans. Your sync settings are unaffected — try again in a moment.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
				<?php else : ?>
					<?php esc_html_e( 'The OdooConnector service has no plan available for this store yet. This usually means the store address changed; our team can re-issue your plan.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
				<?php endif; ?>
			</p>
		</div>
		<?php if ( current_user_can( 'manage_options' ) ) : ?>
			<p class="erp7sync-pricing-card__hint">
				<a class="button" href="<?php echo esc_url( $retry_url ); ?>"><?php esc_html_e( 'Try again', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></a>
				<?php if ( function_exists( 'erp7sync_support_email_url' ) ) : ?>
					<a href="<?php echo esc_url( erp7sync_support_email_url() ); ?>"><?php esc_html_e( 'Contact support', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></a>
				<?php endif; ?>
			</p>
		<?php endif;
	}

	/**
	 * Monthly / Yearly switch, and the price and trial for each.
	 *
	 * Both variants are in the page; the admin script shows one. Without the
	 * script the monthly price shows alone, as the card did before yearly.
	 *
	 * @param array $monthly Monthly plan.
	 * @param array $yearly  Yearly plan.
	 */
	private function render_plan_period_choice( $monthly, $yearly ) {
		$saving = erp7sync_yearly_saving( $monthly['price'] ?? 0, $yearly['price'] ?? 0 );
		$variants = array(
			'month' => $monthly,
			'year'  => $yearly,
		);
		?>
		<div class="erp7sync-period-switch" role="radiogroup" aria-label="<?php esc_attr_e( 'Billing period', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>">
			<button type="button" role="radio" aria-checked="true" data-erp7sync-choose-period="month"><?php esc_html_e( 'Monthly', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></button>
			<button type="button" role="radio" aria-checked="false" data-erp7sync-choose-period="year">
				<?php esc_html_e( 'Yearly', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
				<?php if ( '' !== $saving['label'] ) : ?>
					<span class="erp7sync-period-switch__save"><?php echo esc_html( $saving['label'] ); ?></span>
				<?php endif; ?>
			</button>
		</div>
		<?php foreach ( $variants as $period => $variant ) : ?>
			<?php
			$price = (float) ( $variant['price'] ?? 0 );
			$trial = absint( $variant['trial_days'] ?? 0 );
			?>
			<div class="erp7sync-period-variant" data-erp7sync-period="<?php echo esc_attr( $period ); ?>"<?php echo 'year' === $period ? ' hidden' : ''; ?>>
				<div class="erp7sync-plan-price">
					<?php if ( 'year' === $period && $saving['amount'] > 0 ) : ?>
						<?php // The real cost of twelve monthly payments — a comparison, not an invented "was" price. ?>
						<del class="erp7sync-plan-price__was">
							<span class="screen-reader-text"><?php esc_html_e( 'Instead of', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?> </span>$<?php echo esc_html( number_format( (float) ( $monthly['price'] ?? 0 ) * 12, 2 ) ); ?>
						</del>
					<?php endif; ?>
					<span class="erp7sync-plan-price__amount">$<?php echo esc_html( number_format( $price, 2 ) ); ?></span>
					<span class="erp7sync-plan-price__period">/<?php echo esc_html( 'year' === $period ? __( 'year', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) : __( 'month', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?></span>
				</div>
				<p class="erp7sync-period-variant__note<?php echo 'year' === $period && $saving['amount'] > 0 ? ' is-saving' : ''; ?>">
					<?php
					if ( 'year' === $period ) {
						echo esc_html(
							$saving['amount'] > 0
								/* translators: 1: price per month, e.g. $8.33, 2: amount saved, e.g. $80, 3: monthly price, e.g. $15 */
								? sprintf( __( '%1$s/month, billed yearly — you save %2$s on 12 × %3$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), '$' . number_format( $saving['per_month'], 2 ), '$' . number_format( $saving['amount'], 0 ), '$' . number_format( (float) ( $monthly['price'] ?? 0 ), 0 ) )
								: __( 'Billed once a year.', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
						);
					} else {
						echo esc_html(
							$saving['amount'] > 0
								/* translators: %s: amount saved per year, e.g. $80 */
								? sprintf( __( 'Billed monthly. Switch to yearly and save %s.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), '$' . number_format( $saving['amount'], 0 ) )
								: __( 'Billed monthly.', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
						);
					}
					?>
				</p>
				<?php if ( $trial > 0 ) : ?>
					<div class="erp7sync-trial-badge">
						<span class="dashicons dashicons-clock" aria-hidden="true"></span>
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: number of free-trial days, 2: price, e.g. $100.00 a year */
								__( 'Try free for %1$d days, then %2$s. Cancel anytime.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
								$trial,
								'$' . number_format( $price, 2 ) . ( 'year' === $period ? __( ' a year', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) : __( ' a month', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) )
							)
						);
						?>
					</div>
				<?php endif; ?>
			</div>
		<?php endforeach; ?>
		<?php
	}

	/**
	 * Subscribe form(s): one per billing period on offer, each carrying its own
	 * plan and nonce. The one not chosen is hidden, and hidden forms cannot be
	 * submitted by the button in view — so whatever the switch shows is exactly
	 * the plan that is bought.
	 *
	 * @param array  $periods 'month' / 'year' => plan slug.
	 * @param string $label      Button text.
	 * @param string $card_label Card button text when a PayPal button sits beside it.
	 */
	private function render_subscribe_forms( $periods, $label, $card_label = '' ) {
		$erp7sync_all_plans = function_exists( 'erp7sync_get_connector_pricing_plans' ) ? erp7sync_get_connector_pricing_plans() : array();
		foreach ( (array) $periods as $period => $slug ) {
			if ( '' === (string) $slug ) {
				continue;
			}
			$switched = count( $periods ) > 1;
			// A second button when the connector offers PayPal for this plan.
			// It submits the same form, so the plan and nonce are the same ones.
			$erp7sync_offers_paypal = in_array( 'paypal', erp7sync_plan_gateways( isset( $erp7sync_all_plans[ $slug ] ) ? $erp7sync_all_plans[ $slug ] : array() ), true );
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="odoo-plan-form"<?php echo $switched ? ' data-erp7sync-period="' . esc_attr( $period ) . '"' : ''; ?><?php echo $switched && 'year' === $period ? ' hidden' : ''; ?>>
				<input type="hidden" name="action" value="subscribe" />
				<input type="hidden" name="plan_slug" value="<?php echo esc_attr( $slug ); ?>" />
				<?php wp_nonce_field( 'odoo_subscribe_' . $slug, 'odoo_subscribe_nonce' ); ?>
				<?php if ( $erp7sync_offers_paypal && '' !== $card_label ) : ?>
					<?php // Stripe's checkout offers the wallets too, which "Stripe" alone does not tell a merchant. ?>
					<button type="submit" class="button button-primary erp7sync-plan-cta erp7sync-plan-cta--stripe"><span class="erp7sync-plan-cta__label"><?php echo esc_html( $card_label ); ?></span><span class="erp7sync-plan-cta__methods"><?php esc_html_e( 'Card, Apple Pay or Google Pay', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span></button>
				<?php else : ?>
					<button type="submit" class="button button-primary erp7sync-plan-cta"><?php echo esc_html( $label ); ?></button>
				<?php endif; ?>
				<?php if ( $erp7sync_offers_paypal ) : ?>
					<button type="submit" name="gateway" value="paypal" class="button erp7sync-plan-cta erp7sync-plan-cta--paypal"><?php esc_html_e( 'Pay with PayPal', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></button>
				<?php endif; ?>
			</form>
			<?php
		}
	}

	/**
	 * Payment trust signals, rendered beneath every Subscribe CTA.
	 * Checkout is Stripe-hosted: the card form lives on Stripe's own page,
	 * so this panel states exactly that — the single biggest hesitation
	 * before entering card details.
	 */
	private function any_plan_offers_paypal() {
		$plans = function_exists( 'erp7sync_get_connector_pricing_plans' ) ? erp7sync_get_connector_pricing_plans() : array();
		foreach ( (array) $plans as $plan ) {
			if ( in_array( 'paypal', erp7sync_plan_gateways( $plan ), true ) ) {
				return true;
			}
		}
		return false;
	}

	private function render_trust_signals() {
		?>
		<div class="erp7sync-trust">
			<p class="erp7sync-trust__headline">
				<span class="dashicons dashicons-lock" aria-hidden="true"></span>
				<?php esc_html_e( 'Secure checkout powered by Stripe', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
			</p>
			<ul class="erp7sync-trust__items">
				<li><?php esc_html_e( 'Your card details are entered on Stripe’s secure payment page — they never touch this website or our servers.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></li>
				<li><?php esc_html_e( 'PCI-DSS compliant processing · 256-bit TLS encryption.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></li>
				<li><?php esc_html_e( 'Cancel anytime from this page — access continues to the end of the paid period. No long-term contract.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></li>
				<li><?php esc_html_e( 'Promo codes are accepted at checkout.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></li>
				<?php if ( $this->any_plan_offers_paypal() ) : ?>
					<li><?php esc_html_e( 'Prefer PayPal? Pay with PayPal instead: you approve the subscription on PayPal’s own site. Promo codes apply to card payments only.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></li>
				<?php endif; ?>
			</ul>
		</div>
		<?php
	}

	/**
	 * Free-plan usage meters (server-authoritative, three buckets).
	 * Paid stores get an "Unlimited" badge instead; when the service is
	 * unreachable a neutral fallback line renders.
	 *
	 * @param bool $has_active_subscription Whether the paid service is active.
	 */
	private function render_usage_meters( $has_active_subscription ) {
		$usage = function_exists( 'erp7sync_get_usage' ) ? erp7sync_get_usage() : null;

		if ( ( is_array( $usage ) && ! empty( $usage['unlimited'] ) ) || ( null === $usage && $has_active_subscription ) ) {
			$erp7sync_um_comp = function_exists( 'erp7sync_comp_access_until' ) ? erp7sync_comp_access_until( is_array( $usage ) ? $usage : null ) : 0;
			?>
			<div class="erp7sync-usage">
				<span class="erp7sync-usage__unlimited">
					<span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>
					<?php
					if ( $erp7sync_um_comp > 0 ) {
						printf(
							/* translators: %s: the date the granted free access ends */
							esc_html__( 'Unlimited syncs until %s, granted by support', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
							esc_html( erp7sync_comp_access_date( $erp7sync_um_comp ) )
						);
					} else {
						esc_html_e( 'Unlimited syncs included with your plan', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
					}
					?>
				</span>
			</div>
			<?php
			return;
		}

		if ( ! is_array( $usage ) || empty( $usage['buckets'] ) ) {
			?>
			<div class="erp7sync-usage">
				<p class="erp7sync-usage__fallback">
					<?php
					// This arm runs whenever the live /usage call fails, which is
					// not the same as never having had an answer: the last one is
					// remembered, and quoting it beats quoting a number the
					// service may have changed.
					$erp7sync_um_allowance = erp7sync_free_plan_allowance();
					if ( is_array( $erp7sync_um_allowance ) ) {
						printf(
							/* translators: %s: the free monthly allowance, e.g. "10 orders, 10 products and 10 customers" */
							esc_html__( 'Free plan: %s sync at no cost every month. Usage counters will appear here once the store has synced with the service.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
							esc_html( erp7sync_free_plan_allowance_phrase( $erp7sync_um_allowance ) )
						);
					} else {
						esc_html_e( 'Free plan: orders, products and customers sync at no cost every month, up to the plan\'s monthly allowance. Usage counters will appear here once the store has synced with the service.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
					}
					?>
				</p>
			</div>
			<?php
			return;
		}

		$labels = array(
			'orders'    => __( 'Orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'products'  => __( 'Products', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'customers' => __( 'Customers', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		);
		$resets = '';
		if ( ! empty( $usage['resets_at'] ) ) {
			$resets_ts = strtotime( (string) $usage['resets_at'] );
			if ( $resets_ts ) {
				$resets = date_i18n( get_option( 'date_format' ), $resets_ts );
			}
		}
		?>
		<div class="erp7sync-usage">
			<h3 class="erp7sync-usage__title"><?php esc_html_e( 'Your free allowance this month', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h3>
			<?php foreach ( $labels as $bucket => $label ) : ?>
				<?php
				if ( ! isset( $usage['buckets'][ $bucket ]['used'], $usage['buckets'][ $bucket ]['limit'] ) ) {
					continue;
				}
				$used    = (int) $usage['buckets'][ $bucket ]['used'];
				$limit   = max( 1, (int) $usage['buckets'][ $bucket ]['limit'] );
				$percent = min( 100, (int) round( ( $used / $limit ) * 100 ) );
				$state   = $percent >= 100 ? 'full' : ( $percent >= 70 ? 'warn' : 'ok' );
				?>
				<div class="erp7sync-usage__row">
					<span class="erp7sync-usage__label"><?php echo esc_html( $label ); ?></span>
					<span class="erp7sync-usage__bar" role="progressbar" aria-valuenow="<?php echo esc_attr( (string) $used ); ?>" aria-valuemin="0" aria-valuemax="<?php echo esc_attr( (string) $limit ); ?>" aria-label="<?php echo esc_attr( $label ); ?>">
						<span class="erp7sync-usage__fill erp7sync-usage__fill--<?php echo esc_attr( $state ); ?>" style="width: <?php echo esc_attr( (string) $percent ); ?>%;"></span>
					</span>
					<span class="erp7sync-usage__count"><?php echo esc_html( $used . ' / ' . $limit ); ?></span>
				</div>
			<?php endforeach; ?>
			<?php if ( $resets ) : ?>
				<p class="erp7sync-usage__resets">
					<?php
					/* translators: %s: date the free counters reset */
					echo esc_html( sprintf( __( 'Counters reset on %s.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $resets ) );
					?>
				</p>
			<?php endif; ?>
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
				// What is actually saved, without the defaults a fresh install is
				// shown: those include sku_mapping and would read as set up.
				$erp7sync_saved_before = get_option( 'erp7sync_integration_settings', array() );

				// Check if dev mode is enabled.
				$dev_mode = isset( $_GET['devmode'] ) && 'true' === $_GET['devmode'];
				$default_api_url = function_exists( 'erp7sync_get_default_api_base_url' )
					? erp7sync_get_default_api_base_url()
					: ERP7SYNC_MIDDLEWARE_URL;

				// Get API URL from form submission.
				$api_url = esc_url_raw( wp_unslash( $_POST['erp7sync_api_url'] ?? '' ) );

				// Handle API URL based on mode:
				// - In dev mode: Save whatever URL is entered (can be custom or default).
				// - In normal mode: Preserve existing saved URL (hidden input contains saved URL or default).
				// This ensures custom URLs set in dev mode persist even when dev mode is off.
				if ( empty( $api_url ) ) {
					// If empty, use environment default (local on local sites, production otherwise).
					$api_url = $default_api_url;
				}

				// Note: The hidden input in normal mode contains the saved URL (or default),
				// so saving in normal mode preserves the existing URL, not overwrites it.

				$log_level = isset( $_POST['erp7sync_log_level'] ) ? sanitize_text_field( wp_unslash( $_POST['erp7sync_log_level'] ) ) : 'info';
				$log_level = in_array( $log_level, array( 'error', 'warning', 'info', 'debug' ), true ) ? $log_level : 'info';
				// NOTE: 'version' is no longer saved from the form — the Odoo version
				// is auto-detected (see erp7sync_version option / connector probe).
				// Any previously stored value is left untouched for hash stability.
				$settings = array(
					'api_url' => $api_url,
					'odoo_url' => esc_url_raw( wp_unslash( $_POST['erp7sync_odoo_url'] ?? '' ) ),
					'database' => sanitize_text_field( wp_unslash( $_POST['erp7sync_database'] ?? '' ) ),
					'username' => sanitize_text_field( wp_unslash( $_POST['erp7sync_username'] ?? '' ) ),
					'password' => ! empty( $_POST['erp7sync_password'] ) ? sanitize_text_field( wp_unslash( $_POST['erp7sync_password'] ) ) : ( $existing_settings['password'] ?? '' ),
					'debug_mode' => isset( $_POST['erp7sync_debug_mode'] ) ? true : false,
					'log_level' => $log_level,
				);

				// Where account notifications go. Empty means the WordPress admin
				// email, so clearing the field restores the default rather than
				// silencing notifications. An address that is not an address is
				// refused and said so, instead of being saved and never used.
				$erp7sync_notify = isset( $_POST['erp7sync_notification_email'] )
					? trim( sanitize_text_field( wp_unslash( $_POST['erp7sync_notification_email'] ) ) )
					: '';
				if ( '' === $erp7sync_notify || is_email( $erp7sync_notify ) ) {
					$settings['notification_email'] = '' === $erp7sync_notify ? '' : sanitize_email( $erp7sync_notify );
				} else {
					$settings['notification_email'] = (string) ( $existing_settings['notification_email'] ?? '' );
					set_transient( 'erp7sync_notification_email_error', $erp7sync_notify, MINUTE_IN_SECONDS );
				}

				$this->save_unified_settings( $settings );

				// Pointing the plugin at a different Odoo database (or connector)
				// invalidates every cached remote value — token, dropdown metadata,
				// plan/usage/announcement payloads. Refetch happens lazily afterwards.
				self::flush_remote_caches_on_credential_change( $existing_settings, $settings );

				// Clear connection cache on settings update.
				if ( class_exists( 'ERP7Sync_Connection_Validator' ) ) {
					ERP7Sync_Connection_Validator::clear_connection_cache();
					delete_transient( 'erp7sync_connection_test_onload_last' );
				}

				// If the new credentials actually work, move the admin on to
				// Configuration; otherwise leave them here to fix them.
				//
				// This must be a LIVE test. get_connection_status() only reports
				// the cached verdict, and the cache was just cleared two lines
				// above — so it always answered "invalid" and this redirect could
				// never fire.
				if ( class_exists( 'ERP7Sync_Connection_Validator' ) ) {
					// Run the test here rather than via
					// run_connection_test_and_update_cache() so we keep the
					// failure MESSAGE, not just a boolean — the admin needs to be
					// told which field is wrong without hunting for the Test
					// Connection button.
					$erp7sync_test_api    = new ERP7Sync_API();
					$erp7sync_test_result = $erp7sync_test_api->test_connection();

					if ( is_wp_error( $erp7sync_test_result ) ) {
						$erp7sync_connected  = false;
						$erp7sync_test_error = $erp7sync_test_result->get_error_message();
					} else {
						$erp7sync_connected  = ! empty( $erp7sync_test_result['success'] );
						$erp7sync_test_error = $erp7sync_connected ? '' : (string) ( $erp7sync_test_result['message'] ?? '' );
					}

					ERP7Sync_Connection_Validator::update_connection_cache( $erp7sync_connected );
					update_option( 'erp7sync_last_connection_test', current_time( 'timestamp' ) );

					if ( $erp7sync_connected ) {
						delete_transient( 'erp7sync_settings_save_error' );
						$erp7sync_dest = self::after_save_destination( 'connection', true, self::sync_defaults_saved( $erp7sync_saved_before ) );
						wp_safe_redirect( erp7sync_admin_tab_url( $erp7sync_dest[0], $erp7sync_dest[1], array( 'settings-updated' => 'true' ) ) );
						exit;
					}

					// Carry the reason across the redirect so the admin sees it
					// immediately after saving, without clicking Test Connection.
					set_transient(
						'erp7sync_settings_save_error',
						$erp7sync_test_error !== '' ? $erp7sync_test_error : __( 'Could not connect to Odoo with these settings.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						MINUTE_IN_SECONDS
					);
				}

				// Post/Redirect/Get: the nav tabs were already rendered from PRE-save state
				// in this request, so echoing a notice here would leave newly-unlocked tabs
				// looking disabled until a manual refresh. Redirect back so the fresh GET
				// renders everything (tabs, connection panel) from the saved state.
				wp_safe_redirect( erp7sync_admin_tab_url( 'settings', 'connection', array_merge( array( 'settings-updated' => 'true' ), $dev_mode ? array( 'devmode' => 'true' ) : array() ) ) );
				exit;
			}
		}

		// NOTE: no settings-updated notice here — render() already outputs it
		// page-level (line ~414) for every tab; echoing again would duplicate it.

		$unified_settings = $this->get_unified_settings();

		// Warn whenever a saved URL uses plain HTTP: credentials would transit unencrypted.
		$erp7sync_insecure_urls = array();
		foreach ( array( 'api_url' => __( 'Connector API URL', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), 'odoo_url' => __( 'Odoo URL', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) as $erp7sync_url_key => $erp7sync_url_label ) {
			$erp7sync_url_value = (string) ( $unified_settings[ $erp7sync_url_key ] ?? '' );
			if ( '' !== $erp7sync_url_value && 'http' === wp_parse_url( $erp7sync_url_value, PHP_URL_SCHEME ) ) {
				$erp7sync_insecure_urls[] = $erp7sync_url_label;
			}
		}
		if ( ! empty( $erp7sync_insecure_urls ) ) {
			// Plugin message style, NOT .notice — WP admin JS relocates div.notice
			// after the first H1, which wedges it into the flex page header.
			echo '<div class="wc-odoo-message warning" role="status"><span class="dashicons dashicons-warning" aria-hidden="true"></span><div>' . sprintf(
				/* translators: %s: comma-separated list of setting labels using http:// */
				esc_html__( 'Insecure connection: %s uses http://. Your Odoo password/API key and store data will be sent unencrypted. Use an https:// URL unless this is a local development site.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				esc_html( implode( ', ', $erp7sync_insecure_urls ) )
			) . '</div></div>';
		}

		// First-run onboarding: shown until a connection is configured.
		$erp7sync_is_configured = ! empty( $unified_settings['odoo_url'] ) && ! empty( $unified_settings['password'] );
		if ( ! $erp7sync_is_configured ) :
			?>
			<div class="wc-odoo-message info erp7sync-onboarding">
				<div>
					<h3 class="erp7sync-onboarding-title"><?php esc_html_e( 'Get started in three steps', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h3>
					<ol class="erp7sync-onboarding-steps">
						<li><?php esc_html_e( 'Enter your Odoo URL, database name, and username below.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></li>
						<li>
							<?php esc_html_e( 'Enter your account password (Odoo 16–18) or an API key (Odoo 19+).', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							<a href="https://odooconnector.cloud/docs/odoo-api-credentials" target="_blank" rel="noopener noreferrer">
								<?php esc_html_e( 'How to create an Odoo API key', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
								<span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</a>
						</li>
						<li><?php esc_html_e( 'Click "Test Connection", then save. After that, configure what to sync on the Configuration tab.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></li>
					</ol>
				</div>
			</div>
			<?php
		endif;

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
		<?php
		// The free-plan allowance notice was removed here — the usage banner
		// (erp7sync_render_usage_banner) already shows live per-bucket counts.
		$connection_status = class_exists( 'ERP7Sync_Connection_Validator' )
			? ERP7Sync_Connection_Validator::get_connection_status()
			: array(
				'has_settings' => false,
				'is_valid'     => false,
				'status_key'   => 'not_configured',
				'status_text'  => '',
				'last_test'    => '',
			);
		$show_connection_actions = ! empty( $connection_status['has_settings'] );
		?>
		<?php if ( $show_connection_actions ) : ?>
			<?php
			$status_key      = $connection_status['status_key'] ?? 'not_connected';
			$badge_sync_icon = ! empty( $connection_status['is_valid'] ) ? 'yes-alt' : 'warning';
			$status_class    = 'connected' === $status_key ? 'is-connected' : ( 'failed' === $status_key ? 'is-failed' : 'is-pending' );
			if ( 'connected' === $status_key ) {
				$badge_sync_style = 'background: #d4edda; color: #155724; border: 1px solid #c3e6cb;';
			} elseif ( 'failed' === $status_key ) {
				$badge_sync_style = 'background: #f8d7da; color: #721c24; border: 1px solid #f5c6cb;';
			} else {
				$badge_sync_style = 'background: #fff3cd; color: #856404; border: 1px solid #ffeaa7;';
			}
			?>
		<!-- Action Header: shown only after Odoo API credentials are saved -->
		<div class="wc-odoo-action-header erp7sync-connection-panel">
			<div class="erp7sync-connection-panel__row">
				<div class="erp7sync-connection-panel__left">
					<h3 class="erp7sync-connection-panel__title">
						<span class="dashicons dashicons-admin-tools" aria-hidden="true"></span>
						<?php esc_html_e( 'API Connection', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</h3>
					<?php if ( $dev_mode ) : ?>
					<span class="erp7sync-connection-panel__dev"><?php esc_html_e( 'Dev Mode', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
					<?php endif; ?>
					<span class="erp7sync-connection-panel__status <?php echo esc_attr( $status_class ); ?>">
						<span class="dashicons dashicons-<?php echo esc_attr( $badge_sync_icon ); ?>" aria-hidden="true"></span>
						<?php echo esc_html( $connection_status['status_text'] ); ?>
					</span>
					<?php if ( ! empty( $connection_status['last_test'] ) ) : ?>
					<span class="erp7sync-connection-panel__meta" id="erp7sync-panel-last-test">
						<?php
						/* translators: %s: human-readable time ago */
						echo esc_html( sprintf( __( 'Last tested %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $connection_status['last_test'] ) );
						?>
					</span>
					<?php endif; ?>
					<span class="erp7sync-connection-panel__meta erp7sync-connection-panel__version" id="erp7sync-panel-odoo-version" <?php echo empty( $detected_version ) ? 'style="display:none;"' : ''; ?>>
						<span class="dashicons dashicons-database" aria-hidden="true"></span>
						<span class="erp7sync-connection-panel__version-text">
						<?php
						if ( ! empty( $detected_version ) ) {
							/* translators: %s: detected Odoo server version */
							echo esc_html( sprintf( __( 'Odoo %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $detected_version ) );
						}
						?>
						</span>
					</span>
					<p style="display: none;" id="connection-status-data"><?php echo esc_html( wp_json_encode( $connection_status ) ); ?></p>
					<span id="erp7sync-connection-badge-data" style="display:none;"
						data-badge-style="<?php echo esc_attr( $badge_sync_style ); ?>"
						data-badge-icon="<?php echo esc_attr( $badge_sync_icon ); ?>"
						data-badge-text="<?php echo esc_attr( (string) ( $connection_status['status_text'] ?? '' ) ); ?>"
					></span>
				</div>
				<div class="erp7sync-connection-panel__actions">
					<button type="button" id="test-connection-btn" class="button button-secondary">
						<span class="dashicons dashicons-admin-network" aria-hidden="true"></span>
						<?php esc_html_e( 'Test Connection', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</button>
					<?php if ( current_user_can( 'manage_options' ) ) : ?>
						<?php
						$clear_db_url = wp_nonce_url(
							add_query_arg(
								array(
									'page'     => 'wc-odoo-settings',
									'clear_db' => '1',
								),
								admin_url( 'admin.php' )
							),
							'clear_odoo_db'
						);
						?>
						<a href="<?php echo esc_url( $clear_db_url ); ?>"
						   class="button erp7sync-connection-panel__delete"
						   onclick="return confirm('<?php esc_attr_e( 'Are you sure you want to remove the connection and clear ALL plugin data? This will delete all settings, cache, and logs. This action cannot be undone!', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>');">
							<span class="dashicons dashicons-trash" aria-hidden="true"></span>
							<?php esc_html_e( 'Delete Connection', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</a>
					<?php endif; ?>
				</div>
			</div>
			<div id="connection-test-result" class="erp7sync-connection-panel__result" style="display: none;"></div>
		</div>
		<?php endif; ?>

		<form method="post" action="<?php echo esc_url( erp7sync_admin_tab_url( 'settings', 'connection', $dev_mode ? array( 'devmode' => 'true' ) : array() ) ); ?>">
			<?php wp_nonce_field( 'erp7sync_connection_settings', 'erp7sync_connection_nonce' ); ?>

			<div class="erp7sync-card erp7sync-card--single">
				<div class="erp7sync-card__header">
					<h2><?php esc_html_e( 'Odoo credentials', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h2>
				</div>
				<?php
				// Connecting Odoo is where setup most often stalls, so offer a way
				// to reach a human right here rather than only in the page footer.
				if ( function_exists( 'erp7sync_support_inline_links' ) ) {
					echo wp_kses_post( erp7sync_support_inline_links() );
				}
				?>

				<?php
				// The last save failed to connect. Shown inside the card, next to
				// the fields that need correcting, rather than only as a notice at
				// the top of the screen.
				$erp7sync_conn_error = self::$connection_save_error;
				if ( ! empty( $erp7sync_conn_error ) ) :
					$erp7sync_error_lc = strtolower( $erp7sync_conn_error );
					// Which field to point at, so the admin is not left guessing.
					$erp7sync_bad_field = '';
					if ( false !== strpos( $erp7sync_error_lc, 'database' ) ) {
						$erp7sync_bad_field = __( 'Database Name', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
					} elseif ( false !== strpos( $erp7sync_error_lc, 'api key' ) || false !== strpos( $erp7sync_error_lc, 'password' ) || false !== strpos( $erp7sync_error_lc, 'authentication' ) ) {
						$erp7sync_bad_field = __( 'Password / API Key', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
					} elseif ( false !== strpos( $erp7sync_error_lc, 'host' ) || false !== strpos( $erp7sync_error_lc, 'url' ) || false !== strpos( $erp7sync_error_lc, 'unreachable' ) ) {
						$erp7sync_bad_field = __( 'Odoo URL', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
					}
					?>
					<div class="erp7sync-conn-error" role="alert">
						<span class="dashicons dashicons-warning" aria-hidden="true"></span>
						<div>
							<strong><?php esc_html_e( 'Connection failed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
							<?php if ( $erp7sync_bad_field ) : ?>
								<span class="erp7sync-conn-error__field">
									<?php
									printf(
										/* translators: %s: name of the settings field to correct */
										esc_html__( 'Check the %s field below.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
										esc_html( $erp7sync_bad_field )
									);
									?>
								</span>
							<?php endif; ?>
							<p><?php echo nl2br( esc_html( $erp7sync_conn_error ) ); ?></p>
							<?php
							// The service verified this database works with the saved
							// API key, so offer it as a one-click correction.
							$erp7sync_suggested_db = get_transient( 'erp7sync_suggested_database' );
							if ( ! empty( $erp7sync_suggested_db ) ) :
								?>
								<p class="erp7sync-conn-error__fix">
									<button type="button" class="button button-secondary erp7sync-apply-db"
											data-db="<?php echo esc_attr( $erp7sync_suggested_db ); ?>">
										<?php
										printf(
											/* translators: %s: the database name the service verified */
											esc_html__( 'Use "%s"', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
											esc_html( $erp7sync_suggested_db )
										);
										?>
									</button>
									<span class="erp7sync-conn-error__fix-hint"><?php esc_html_e( 'then save to reconnect', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
								</p>
								<script>
								( function() {
									var btn = document.querySelector( '.erp7sync-apply-db' );
									if ( ! btn ) { return; }
									// This block renders ABOVE the form table, so the
									// field does not exist yet — resolve it when the
									// button is actually clicked.
									btn.addEventListener( 'click', function() {
										var db = document.getElementById( 'erp7sync_database' );
										if ( ! db ) { return; }
										db.value = btn.getAttribute( 'data-db' );
										db.focus();
										db.dispatchEvent( new Event( 'input' ) );
										db.scrollIntoView( { block: 'center', behavior: 'smooth' } );
									} );
								} )();
								</script>
							<?php endif; ?>
						</div>
					</div>
				<?php endif; ?>

				<?php
				// Odoo 19+ authenticates with an API key only — the username is
				// never sent. Say so plainly once the version is known, instead of
				// making every admin read the generic 16–18 vs 19+ explanation.
				$erp7sync_major = 0;
				if ( class_exists( 'ERP7Sync_Connection_Validator' ) ) {
					$erp7sync_detected_version = get_option( 'erp7sync_version', '' );
					if ( '' === $erp7sync_detected_version ) {
						$erp7sync_detected_version = $unified_settings['version'] ?? '';
					}
					if ( preg_match( '/(\d{1,2})/', (string) $erp7sync_detected_version, $erp7sync_vm ) ) {
						$erp7sync_major = (int) $erp7sync_vm[1];
					}
				}
				$erp7sync_username_unused = ( $erp7sync_major >= 19 );
				?>

			<div class="erp7sync-field-grid">
				<?php
				// A wp-config override wins over anything saved here, so the field
				// has to say so. Silently ignoring a URL an admin typed and saved
				// is how an afternoon disappears.
				$erp7sync_forced_url = function_exists( 'erp7sync_forced_connector_api_url' ) ? erp7sync_forced_connector_api_url() : '';
				?>
				<?php if ( '' !== $erp7sync_forced_url ) : ?>
					<div class="erp7sync-field erp7sync-field--wide">
						<label for="erp7sync_api_url"><?php esc_html_e( 'Connector Server URL', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						<input type="url" id="erp7sync_api_url_display" value="<?php echo esc_attr( $erp7sync_forced_url ); ?>" readonly disabled />
						<input type="hidden" id="erp7sync_api_url" name="erp7sync_api_url" value="<?php echo esc_attr( $display_api_url ); ?>" />
						<p class="description">
							<strong><?php esc_html_e( 'Set in wp-config.php', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
							&mdash;
							<?php esc_html_e( 'ERP7SYNC_CONNECTOR_API_URL is defined, so every request goes here regardless of what is saved below. Remove that line to go back to the saved URL.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</div>
				<?php elseif ( $dev_mode ) : ?>
					<div class="erp7sync-field erp7sync-field--wide">
						<label for="erp7sync_api_url"><?php esc_html_e( 'Connector Server URL', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						<input type="url" id="erp7sync_api_url" name="erp7sync_api_url"
							   value="<?php echo esc_attr( $display_api_url ); ?>"
							   placeholder="<?php echo esc_url( ERP7SYNC_MIDDLEWARE_URL ); ?>" />
						<p class="description">
							<?php
							/* translators: %s: default connector server URL */
							echo esc_html( sprintf( __( 'URL of your odoo-connector-server instance (e.g., %s)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), ERP7SYNC_MIDDLEWARE_URL ) );
							?>
						</p>
						<p class="description">
							<?php esc_html_e( 'To point this site at a different connector without changing what is saved, define ERP7SYNC_CONNECTOR_API_URL in wp-config.php.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</div>
				<?php else : ?>
					<?php
					// Preserves a custom URL set in dev mode across an ordinary save,
					// and carries the id the Test Connection handler reads — without
					// it the button sees an empty API URL and refuses to run.
					?>
					<input type="hidden" id="erp7sync_api_url" name="erp7sync_api_url" value="<?php echo esc_attr( $display_api_url ); ?>" />
				<?php endif; ?>

				<div class="erp7sync-field">
					<label for="erp7sync_odoo_url"><?php esc_html_e( 'Odoo URL', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
					<input type="url" id="erp7sync_odoo_url" name="erp7sync_odoo_url"
						   value="<?php echo esc_attr( $unified_settings['odoo_url'] ?? get_option( 'erp7sync_odoo_url' ) ); ?>"
						   placeholder="https://your-company.odoo.com" />
					<p class="description">
						<?php esc_html_e( 'Your Odoo instance URL (e.g., https://your-company.odoo.com)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</p>
				</div>

				<div class="erp7sync-field">
					<label for="erp7sync_database"><?php esc_html_e( 'Database name', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						<?php
					$erp7sync_db_value = $unified_settings['database'] ?? get_option( 'erp7sync_database' );
					// On Odoo Online the database is the subdomain, so it can be
					// suggested from the URL the admin already typed. Only for
					// *.odoo.com — a self-hosted database name is arbitrary and a
					// confident wrong guess would be worse than no guess.
					$erp7sync_db_suggestion = erp7sync_suggest_database_from_url( $unified_settings['odoo_url'] ?? get_option( 'erp7sync_odoo_url' ) );
					?>
					<input type="text" id="erp7sync_database" name="erp7sync_database"
						   value="<?php echo esc_attr( $erp7sync_db_value ); ?>"
						   class="regular-text" />
					<p class="description">
						<?php esc_html_e( 'Your Odoo database name', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</p>
					<p class="description erp7sync-db-suggestion"<?php echo $erp7sync_db_suggestion ? '' : ' hidden'; ?>>
						<?php esc_html_e( 'Suggested from your Odoo URL:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						<button type="button" class="button-link erp7sync-db-suggestion__use"><code class="erp7sync-db-suggestion__value"><?php echo esc_html( (string) $erp7sync_db_suggestion ); ?></code></button>
						<span class="erp7sync-db-suggestion__hint"><?php esc_html_e( '(click to use)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
					</p>
					<script>
					( function() {
						var urlField = document.getElementById( 'erp7sync_odoo_url' );
						var dbField  = document.getElementById( 'erp7sync_database' );
						var wrap     = document.querySelector( '.erp7sync-db-suggestion' );
						if ( ! urlField || ! dbField || ! wrap ) { return; }
						var valueEl = wrap.querySelector( '.erp7sync-db-suggestion__value' );
						var useBtn  = wrap.querySelector( '.erp7sync-db-suggestion__use' );

						// Mirrors erp7sync_suggest_database_from_url() in PHP:
						// only *.odoo.com, never www.
						function suggest( url ) {
							url = ( url || '' ).trim();
							if ( ! url ) { return ''; }
							if ( ! /^https?:\/\//i.test( url ) ) { url = 'https://' + url; }
							var host;
							try { host = new URL( url ).hostname.toLowerCase(); } catch ( e ) { return ''; }
							var m = host.match( /^([a-z0-9][a-z0-9-]*)\.odoo\.com$/ );
							if ( ! m || m[1] === 'www' ) { return ''; }
							return m[1];
						}

						function refresh() {
							var s = suggest( urlField.value );
							// Nothing to offer, or they already have it right.
							if ( ! s || s === dbField.value.trim() ) {
								wrap.hidden = true;
								return;
							}
							valueEl.textContent = s;
							wrap.hidden = false;
						}

						useBtn.addEventListener( 'click', function() {
							dbField.value = valueEl.textContent;
							dbField.focus();
							refresh();
						} );
						urlField.addEventListener( 'input', refresh );
						dbField.addEventListener( 'input', refresh );
						refresh();
					} )();
					</script>
				</div>

				<div class="erp7sync-field">
					<label for="erp7sync_password">
						<?php esc_html_e( 'API key', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						<span class="erp7sync-field__hint"><?php esc_html_e( '(Odoo 19+)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
					</label>
					<?php $erp7sync_has_password = ! empty( $unified_settings['password'] ?? get_option( 'erp7sync_password' ) ); ?>
					<input type="password" id="erp7sync_password" name="erp7sync_password"
						   value=""
						   placeholder="<?php echo $erp7sync_has_password ? esc_attr__( '••••••••  (saved — leave blank to keep)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) : ''; ?>"
						   data-saved="<?php echo $erp7sync_has_password ? '1' : '0'; ?>"
						   autocomplete="new-password" />
					<p class="description">
						<?php esc_html_e( 'Odoo 16–18: account password. Odoo 19+: an API key from Odoo → Preferences → Account Security → New API Key (a login password will fail).', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						<?php if ( $erp7sync_has_password ) : ?>
							<br /><?php esc_html_e( 'A credential is saved. Leave this blank to keep it, or enter a new value to replace it.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						<?php endif; ?>
					</p>
				</div>

				<div class="erp7sync-field">
					<label for="erp7sync_username">
						<?php esc_html_e( 'Username', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						<?php if ( $erp7sync_username_unused ) : ?>
							<span class="erp7sync-field__hint">
								<?php
								printf(
									/* translators: %d: detected Odoo major version */
									esc_html__( '(not used on Odoo %d)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
									(int) $erp7sync_major
								);
								?>
							</span>
						<?php endif; ?>
					</label>
					<input type="text" id="erp7sync_username" name="erp7sync_username"
						   value="<?php echo esc_attr( $unified_settings['username'] ?? get_option( 'erp7sync_username' ) ); ?>"
						   <?php echo $erp7sync_username_unused ? 'class="is-muted"' : ''; ?> />
					<p class="description">
						<?php if ( $erp7sync_username_unused ) : ?>
							<?php
							printf(
								/* translators: %d: detected Odoo major version */
								esc_html__( 'Not used on Odoo %d — authentication uses the API key, so this field is ignored. You can leave it blank.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
								(int) $erp7sync_major
							);
							?>
						<?php else : ?>
							<?php esc_html_e( 'Your Odoo username (usually an email address). Required for Odoo 16–18; on Odoo 19+ it can be left empty when using an API key. The version is detected automatically when you connect.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						<?php endif; ?>
					</p>
				</div>

				<div class="erp7sync-field erp7sync-field--wide erp7sync-field--links">
					<a href="https://odooconnector.cloud/docs/odoo-api-credentials" target="_blank" rel="noopener noreferrer">
						<?php esc_html_e( 'How to create an Odoo API key', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						<span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
					</a>
					<?php if ( ! $erp7sync_username_unused ) : ?>
						<span class="description"><?php esc_html_e( 'Odoo 16–18 also needs the username and account password.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
					<?php endif; ?>
				</div>
			</div>

			<div class="erp7sync-toggle-row">
				<div class="erp7sync-toggle-row__text">
					<strong><?php esc_html_e( 'Debug logging', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
					<span><?php esc_html_e( 'Log detailed API requests and responses for troubleshooting — view them under Health → Sync Logs.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
				</div>
				<div class="erp7sync-toggle-row__controls">
					<label class="screen-reader-text" for="erp7sync_log_level"><?php esc_html_e( 'Log level', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
					<select id="erp7sync_log_level" name="erp7sync_log_level">
						<?php
						$erp7sync_level = $unified_settings['log_level'] ?? get_option( 'erp7sync_log_level', 'info' );
						$erp7sync_levels = array(
							'error'   => __( 'Error only', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
							'warning' => __( 'Warning & Error', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
							'info'    => __( 'Info, Warning & Error', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
							'debug'   => __( 'Debug, Info, Warning & Error', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						);
						foreach ( $erp7sync_levels as $erp7sync_lv => $erp7sync_lv_label ) {
							printf(
								'<option value="%s" %s>%s</option>',
								esc_attr( $erp7sync_lv ),
								selected( $erp7sync_level, $erp7sync_lv, false ),
								esc_html( $erp7sync_lv_label )
							);
						}
						?>
					</select>
					<label class="erp7sync-switch">
						<input type="checkbox" name="erp7sync_debug_mode" value="1" <?php checked( $unified_settings['debug_mode'] ?? get_option( 'erp7sync_debug_mode', false ) ); ?> />
						<span class="erp7sync-switch__track" aria-hidden="true"></span>
						<span class="screen-reader-text"><?php esc_html_e( 'Enable debug logging', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
					</label>
				</div>
			</div>

			<div class="erp7sync-toggle-row">
				<div class="erp7sync-toggle-row__text">
					<strong><?php esc_html_e( 'Notification email', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
					<span>
						<?php esc_html_e( 'Optional. The welcome email, payment problems and subscription changes go here. Empty sends them to this site\'s admin email.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						<?php $erp7sync_notify_error = get_transient( 'erp7sync_notification_email_error' ); ?>
						<?php if ( $erp7sync_notify_error ) : ?>
							<?php delete_transient( 'erp7sync_notification_email_error' ); ?>
							<em class="erp7sync-field__error">
								<?php
								printf(
									/* translators: %s: the address that was typed. */
									esc_html__( '“%s” is not an email address, so it was not saved.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
									esc_html( $erp7sync_notify_error )
								);
								?>
							</em>
						<?php endif; ?>
					</span>
				</div>
				<div class="erp7sync-toggle-row__controls">
					<label class="screen-reader-text" for="erp7sync_notification_email"><?php esc_html_e( 'Notification email', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
					<input type="email"
						id="erp7sync_notification_email"
						name="erp7sync_notification_email"
						class="regular-text"
						value="<?php echo esc_attr( $unified_settings['notification_email'] ?? '' ); ?>"
						placeholder="<?php echo esc_attr( sanitize_email( (string) get_option( 'admin_email' ) ) ); ?>" />
				</div>
			</div>

				<div class="erp7sync-submit-row">
					<?php submit_button( __( 'Save changes', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>
				</div>
			</div><!-- .erp7sync-card -->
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
	/**
	 * Sanitize a date setting, normalizing to Y-m-d.
	 *
	 * The inputs post Y-m-d, but a browser without native date support — or a
	 * paste — can send anything, and a value strtotime() cannot read would
	 * silently disable the window rather than be rejected. An unreadable date
	 * therefore becomes an empty one, which means "no limit at this end".
	 *
	 * @param string $value Raw value.
	 * @return string Y-m-d, or ''.
	 */
	public function sanitize_date( $value ) {
		$value = sanitize_text_field( (string) $value );
		if ( '' === trim( $value ) ) {
			return '';
		}
		$ts = strtotime( $value );
		return false === $ts ? '' : gmdate( 'Y-m-d', $ts );
	}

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
	/**
	 * Drop cached remote data when connection settings actually change.
	 *
	 * Everything here is a local delete — no HTTP. The next page load re-runs the
	 * connection test (its throttle transient is cleared) and ERP7Sync_Cache_Manager
	 * refills each dropdown lazily on first access, so the save request stays fast.
	 *
	 * @param array $old Settings before the save.
	 * @param array $new Settings after the save.
	 * @return bool Whether anything was flushed.
	 */
	public static function flush_remote_caches_on_credential_change( $old, $new ) {
		$old = is_array( $old ) ? $old : array();
		$new = is_array( $new ) ? $new : array();

		$erp7sync_changed = array();
		// api_url matters too: a different connector means different plans,
		// usage counters, announcements and subscription state.
		foreach ( array( 'api_url', 'odoo_url', 'database', 'username', 'password' ) as $erp7sync_key ) {
			$erp7sync_old_val = isset( $old[ $erp7sync_key ] ) ? (string) $old[ $erp7sync_key ] : '';
			$erp7sync_new_val = isset( $new[ $erp7sync_key ] ) ? (string) $new[ $erp7sync_key ] : '';
			// An empty submitted password means "keep the saved one", not a change.
			if ( 'password' === $erp7sync_key && '' === $erp7sync_new_val ) {
				continue;
			}
			if ( $erp7sync_old_val !== $erp7sync_new_val ) {
				$erp7sync_changed[] = $erp7sync_key;
			}
		}

		if ( empty( $erp7sync_changed ) ) {
			return false;
		}

		// Force re-authentication and re-registration with the new credentials.
		delete_option( 'erp7sync_api_token' );
		delete_option( 'erp7sync_registered_credentials_hash' );
		delete_transient( 'erp7sync_force_register_throttle' );
		delete_transient( 'erp7sync_middleware_circuit_open' );
		delete_transient( 'erp7sync_middleware_failures' );
		delete_option( 'erp7sync_connection_status_last' );

		// The cached verdict describes the OLD credentials. It lives for 15
		// minutes, so without this the API Settings bar kept reporting
		// "Connected" — and Test Connection kept passing — after the username or
		// password was changed to something invalid.
		delete_transient( 'erp7sync_connection_status' );
		delete_transient( 'erp7sync_last_connection_check' );

		// Odoo-derived facts belong to the old instance.
		if ( array_intersect( $erp7sync_changed, array( 'odoo_url', 'database', 'username' ) ) ) {
			delete_option( 'erp7sync_odoo_uid' );
			delete_option( '_erp7sync_is_multi_company' );
			delete_option( 'erp7sync_version' );
			delete_option( 'erp7sync_odoo_version' );
			delete_transient( 'erp7sync_odoo_ecommerce_fields' );
		}

		// Record links point at ids in a specific Odoo DATABASE. Drop them when
		// that database changes, or when the connection is emptied — otherwise
		// every stored id resolves to nothing, the exporter falls back to a SKU
		// search, and each product is silently recreated in the new database.
		//
		// Keyed on the database name and on disconnection, NOT on odoo_url or
		// the credentials: editing http->https, fixing a hostname or rotating a
		// password all leave the same dataset, and purging there would cause the
		// very duplication this prevents. A URL change alone is reported instead,
		// so the merchant can run Clear Data if it really is a different server.
		$erp7sync_db_now  = trim( (string) ( $new['database'] ?? '' ) );
		$erp7sync_url_now = trim( (string) ( $new['odoo_url'] ?? '' ) );
		$erp7sync_disconnected = ( '' === $erp7sync_db_now && '' === $erp7sync_url_now );

		if ( ( in_array( 'database', $erp7sync_changed, true ) || $erp7sync_disconnected )
			&& function_exists( 'erp7sync_purge_odoo_record_links' ) ) {

			$erp7sync_purged = erp7sync_purge_odoo_record_links();

			if ( class_exists( 'ERP7Sync_Logger' ) ) {
				$erp7sync_purge_logger = new ERP7Sync_Logger();
				$erp7sync_purge_logger->warning(
					sprintf(
						erp7sync_log_text( '%s — cleared Odoo record links: %d product, %d customer, %d category, %d order. Records will be matched afresh on the next sync.' ),
						$erp7sync_disconnected ? 'Connection removed' : 'Odoo database changed',
						$erp7sync_purged['postmeta'] ?? 0,
						$erp7sync_purged['usermeta'] ?? 0,
						$erp7sync_purged['termmeta'] ?? 0,
						$erp7sync_purged['order_meta'] ?? 0
					),
					'api'
				);
			}
		} elseif ( in_array( 'odoo_url', $erp7sync_changed, true ) && class_exists( 'ERP7Sync_Logger' ) ) {
			$erp7sync_url_logger = new ERP7Sync_Logger();
			$erp7sync_url_logger->warning(
				erp7sync_log_text( 'Odoo URL changed but the database name did not. Existing record links were kept — if this is a different Odoo, use Clear Data so records are matched afresh instead of duplicated.' ),
				'api'
			);
		}

		// Companies, warehouses, journals, taxes… plus announcement + pricing plans.
		if ( class_exists( 'ERP7Sync_Cache_Manager' ) ) {
			ERP7Sync_Cache_Manager::clear_cache( null );
		}
		if ( function_exists( 'erp7sync_flush_usage_cache' ) ) {
			erp7sync_flush_usage_cache();
		}

		// A different connector serves different subscription state.
		if ( in_array( 'api_url', $erp7sync_changed, true ) ) {
			delete_transient( 'erp7sync_subscription_' . md5( site_url() ) );
			if ( class_exists( 'ERP7Sync_SaaS_Validator' ) ) {
				$erp7sync_validator = new ERP7Sync_SaaS_Validator();
				$erp7sync_validator->clear_domain_cache( site_url() );
			}
		}

		// Scheduled syncs belong to the connection that was replaced.
		//
		// Leaving them in place means the next tick runs against credentials
		// that no longer exist — and if the fields were emptied to disconnect,
		// it keeps firing against nothing at all. Clearing them also lets the
		// schedules be rebuilt from the current settings: ERP7Sync_Cron and
		// ERP7Sync_Pro_Cron only ever schedule a hook that is not already
		// scheduled, so a stored timestamp otherwise outlives every later
		// change of frequency.
		//
		// Nothing is rescheduled here. schedule_events() runs on the next admin
		// request and returns early while the connection is invalid, so a
		// deleted connection simply stays unscheduled — and a repaired one
		// starts fresh, on the next boundary rather than immediately.
		$erp7sync_sync_hooks = array(
			'erp7sync_sync_products',
			'erp7sync_sync_customers',
			'erp7sync_sync_stock',
			'erp7sync_sync_price',
			'erp7sync_sync_orders',
			'erp7sync_import_orders',
		);
		foreach ( $erp7sync_sync_hooks as $erp7sync_hook ) {
			wp_clear_scheduled_hook( $erp7sync_hook );
		}

		if ( class_exists( 'ERP7Sync_Logger' ) ) {
			$erp7sync_logger = new ERP7Sync_Logger();
			$erp7sync_logger->info( sprintf( erp7sync_log_text( 'Connection settings changed (%s) — cached remote data cleared and scheduled syncs unscheduled.' ), implode( ', ', $erp7sync_changed ) ), 'api' );
		}

		return true;
	}

	public function sanitize_version_slug( $value ) {
		// Odoo versions are dotted ("19.3"); sanitize_key() would strip the dot
		// and turn it into "193", which then fails version validation and gets
		// wiped on every request. Keep digits and dots only.
		$version = preg_replace( '/[^0-9.]/', '', (string) $value );
		$version = trim( (string) $version, '.' );
		return '' !== $version ? $version : '19';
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
			'company_mode' => array(
				'key' => 'erp7sync_company_mode',
				'default' => '',
			),
			'odoo_lang' => array(
				'key' => 'erp7sync_odoo_lang',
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
			// Daily, not hourly. The product import has no "changed since" filter:
			// every run reads the whole Odoo catalogue and queues a job per
			// product, so hourly costs 24x the Odoo traffic for the same writes —
			// the fingerprint already stops unchanged products being rewritten.
			// Stock and price keep their own, faster schedule.
			'product_import_frequency' => array(
				'key' => 'erp7sync_product_import_frequency',
				'default' => 'daily',
			),
			'product_import_batch_size' => array(
				'key' => 'erp7sync_product_import_batch_size',
				'default' => 100,
			),
			'product_import_update' => array(
				'key' => 'erp7sync_product_import_update',
				'default' => 'no',
			),
			// On by default: a store that never saw this keeps getting Odoo's
			// names on update, as it always has.
			'product_import_update_name' => array(
				'key' => 'erp7sync_product_import_update_name',
				'default' => 'yes',
			),
			'inventory_sync_enabled' => array(
				'key' => 'erp7sync_inventory_sync_enabled',
				'default' => 'yes',
			),
			'product_import_update_stocks' => array(
				'key' => 'erp7sync_product_import_update_stocks',
				'default' => 'no',
			),
			// Off until a merchant asks for it, so an upgraded store behaves
			// exactly as it did: stock keeps arriving on the schedule.
			'realtime_stock_enabled' => array(
				'key' => 'erp7sync_realtime_stock_enabled',
				'default' => 'no',
			),
			// The same for products: an upgraded store keeps importing on the
			// schedule only, and the connector's pushes are refused.
			'realtime_products_enabled' => array(
				'key' => 'erp7sync_realtime_products_enabled',
				'default' => 'no',
			),
			'product_import_update_price' => array(
				'key' => 'erp7sync_product_import_update_price',
				'default' => 'no',
			),
			// WordPress role => Odoo price list id. Empty until a merchant pairs
			// one, so every customer keeps seeing the store's normal prices.
			'group_prices' => array(
				'key' => 'erp7sync_group_prices',
				'default' => array(),
			),
			'product_import_categories' => array(
				'key' => 'erp7sync_product_import_categories',
				'default' => 'no',
			),
			// Off by default: a store keeps getting every category on the path,
			// parents included, until it asks for the selected ones alone.
			'product_import_selected_categories_only' => array(
				'key' => 'erp7sync_product_import_selected_categories_only',
				'default' => 'no',
			),
			// The categories picked on a product's eCommerce tab in Odoo. Off by
			// default: a store imports exactly the categories it imports today
			// until somebody asks for these as well.
			'product_import_ecommerce_categories' => array(
				'key' => 'erp7sync_product_import_ecommerce_categories',
				'default' => 'no',
			),
			// The many2many on product.template holding a product's other Odoo
			// categories. Empty by default: which field it is depends on the
			// store, so one that has not named it must ask for nothing.
			'product_import_extra_category_field' => array(
				'key' => 'erp7sync_product_import_extra_category_field',
				'default' => '',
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
			'product_import_image_size' => array(
				'key' => 'erp7sync_product_import_image_size',
				'default' => 'image_1920',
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
			// Customer settings.
			'customer_export_enabled' => array(
				'key' => 'erp7sync_customer_export_enabled',
				'default' => 'no',
			),
			// Finding a customer in Odoo by the number they ordered with, when
			// their email matches nobody. Off by default: a number is a weaker
			// identifier than an address, so no store gets it without asking.
			'customer_match_by_phone' => array(
				'key' => 'erp7sync_customer_match_by_phone',
				'default' => 'no',
			),
			// An order placed without an email, exported by its phone number. Off
			// by default: such orders have always been left out.
			'order_export_without_email' => array(
				'key' => 'erp7sync_order_export_without_email',
				'default' => 'no',
			),
			// An order with a company name invoiced to that company in Odoo.
			// Off by default: it changes who every such invoice is made out to.
			'customer_company_from_billing' => array(
				'key' => 'erp7sync_customer_company_from_billing',
				'default' => 'no',
			),
			// The order field holding the customer's VAT number. Empty sends none.
			'customer_vat_meta_key' => array(
				'key' => 'erp7sync_customer_vat_meta_key',
				'default' => '',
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
			'order_import_create_customer' => array(
				'key' => 'erp7sync_order_import_create_customer',
				// Defaults to off: creating storefront accounts from imported
				// orders is a visible change to a live store, so it is opt-in.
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
			// Off by default: cancelling a confirmed sale order is not
			// reversible from WooCommerce, and a shop that cancels routinely
			// (fraud screening, address checks) may not want Odoo to follow.
			'order_cancel_in_odoo' => array(
				'key' => 'erp7sync_order_cancel_in_odoo',
				'default' => 'no',
			),
			// Off by default: WordPress has no reference counting, so an image
			// parented to this product but also embedded in a page cannot be
			// detected. An orphaned file is untidy; deleting one still in use
			// is not.
			'product_import_delete_replaced_images' => array(
				'key' => 'erp7sync_product_import_delete_replaced_images',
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
				// On: a refund that syncs should land, not wait for someone to
				// pair the credit note with its invoice by hand in Odoo.
				'default' => 'yes',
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
			// Off by default: cancelling a confirmed sale order is not
			// reversible from WooCommerce, and a shop that cancels routinely
			// (fraud screening, address checks) may not want Odoo to follow.
			'order_cancel_in_odoo' => array(
				'key' => 'erp7sync_order_cancel_in_odoo',
				'default' => 'no',
			),
			// Off by default: WordPress has no reference counting, so an image
			// parented to this product but also embedded in a page cannot be
			// detected. An orphaned file is untidy; deleting one still in use
			// is not.
			'product_import_delete_replaced_images' => array(
				'key' => 'erp7sync_product_import_delete_replaced_images',
				'default' => 'no',
			),
			'order_auto_confirm_shipment' => array(
				'key' => 'erp7sync_order_auto_confirm_shipment',
				'default' => 'no',
			),
			'order_invoice_my_account' => array(
				'key' => 'erp7sync_order_invoice_my_account',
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
			// Only orders inside this window sync, in either direction. Empty at
			// either end means no limit there, so a start date alone is "from
			// here on" and both together are a range.
			'order_export_start_date' => array(
				'key' => 'erp7sync_order_export_start_date',
				'default' => '',
			),
			'order_export_end_date' => array(
				'key' => 'erp7sync_order_export_end_date',
				'default' => '',
			),
			'order_import_start_date' => array(
				'key' => 'erp7sync_order_import_start_date',
				'default' => '',
			),
			'order_import_end_date' => array(
				'key' => 'erp7sync_order_import_end_date',
				'default' => '',
			),
			'order_sync_start_date' => array(
				'key' => 'erp7sync_order_sync_start_date',
				'default' => '',
			),
			'order_sync_end_date' => array(
				'key' => 'erp7sync_order_sync_end_date',
				'default' => '',
			),
			'order_sync_tax_included' => array(
				'key' => 'erp7sync_order_sync_tax_included',
				'default' => 'no',
			),
			'order_sync_payment_method_as_line' => array(
				'key' => 'erp7sync_order_sync_payment_method_as_line',
				'default' => 'no',
			),
			// On by default, unlike most new settings: without it the Odoo order
			// is short by the fee and nothing says so, which is the bug this was
			// added for. A shop that keeps fees out of its ERP turns it off.
			'order_export_fees' => array(
				'key' => 'erp7sync_order_export_fees',
				'default' => 'yes',
			),
			'order_default_discount_product' => array(
				'key' => 'erp7sync_order_default_discount_product',
				'default' => '',
			),
			'order_map_discount_to_product_line' => array(
				'key' => 'erp7sync_order_map_discount_to_product_line',
				'default' => 'no',
			),
			'order_line_tax_from_wc' => array(
				'key' => 'erp7sync_order_line_tax_from_wc',
				'default' => 'no',
			),
			'order_tax_rate_map' => array(
				'key' => 'erp7sync_order_tax_rate_map',
				'default' => array(),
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
			// The warehouse new orders ship from. A new key rather than
			// order_default_warehouse: that one was hidden while nothing read it,
			// so a store may hold a value it never meant to apply.
			'order_ship_warehouse' => array(
				'key' => 'erp7sync_order_ship_warehouse',
				'default' => '',
			),
			'order_sales_team' => array(
				'key' => 'erp7sync_order_sales_team',
				'default' => '',
			),
			'order_shipping_carrier_map' => array(
				'key' => 'erp7sync_order_shipping_carrier_map',
				'default' => array(),
			),
			// Off by default: a store may edit the mapped fields in Odoo after the
			// order arrives, and this writes them again.
			'order_resend_fields_on_status' => array(
				'key' => 'erp7sync_order_resend_fields_on_status',
				'default' => 'no',
			),
			'order_tracking_sync' => array(
				'key' => 'erp7sync_order_tracking_sync',
				'default' => 'no',
			),
			'order_tracking_source' => array(
				'key' => 'erp7sync_order_tracking_source',
				'default' => 'auto',
			),
			'order_tracking_meta_keys' => array(
				'key' => 'erp7sync_order_tracking_meta_keys',
				'default' => '',
			),
			'order_tracking_note_line' => array(
				'key' => 'erp7sync_order_tracking_note_line',
				'default' => 'no',
			),
			'order_tracking_validate' => array(
				'key' => 'erp7sync_order_tracking_validate',
				'default' => 'no',
			),
			'order_shipment_import' => array(
				'key' => 'erp7sync_order_shipment_import',
				'default' => 'no',
			),
			'order_shipment_complete' => array(
				'key' => 'erp7sync_order_shipment_complete',
				'default' => 'yes',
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
			// This path persists credentials too — invalidate the same cached
			// remote data the settings-form save does.
			self::flush_remote_caches_on_credential_change( $existing, $merged );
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
			wp_send_json_error( array(
				'message'   => wp_strip_all_tags( $result->get_error_message() ),
				'connected' => false,
			) );
		}

		if ( isset( $result['success'] ) && $result['success'] ) {
			// Extra state so the page can update in place (no reload): the test wrote
			// the detected Odoo version via save_detected_version() before this point.
			wp_send_json_success( array(
				'message'      => $result['message'],
				'connected'    => true,
				'odoo_version' => (string) get_option( 'erp7sync_version', get_option( 'erp7sync_odoo_version', '' ) ),
				'status_text'  => __( 'Connected', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				/* translators: %s: human-readable time ago */
				'last_test'    => sprintf( __( 'Last tested %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), __( 'just now', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ),
			) );
		} else {
			$message = isset( $result['message'] ) ? $result['message'] : __( 'Connection failed', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
			wp_send_json_error( array(
				'message'     => wp_strip_all_tags( $message ),
				'connected'   => false,
				'status_text' => __( 'Connection failed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			) );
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
		 * AJAX handler for getting the languages installed in Odoo.
		 */
	public function ajax_get_languages() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
		$this->get_data_with_cache( 'languages', 'get_languages', __( 'Failed to fetch Odoo languages.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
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
	 * AJAX: Odoo sales teams for the Orders tab dropdown.
	 */
	public function ajax_get_sales_teams() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
		$args = array();
		$company_id = isset( $_POST['company_id'] ) ? absint( wp_unslash( $_POST['company_id'] ) ) : 0;
		if ( $company_id ) {
			$args[] = $company_id;
		}
		$this->get_data_with_cache( 'sales_teams', 'get_sales_teams', __( 'Failed to fetch sales teams.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $args );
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
	 * Render the Field mapping tab: the rules editor for products.
	 *
	 * Everything the editor needs is printed as JSON, including any Odoo field
	 * list already cached, so opening the tab makes no call to Odoo; the editor
	 * asks for a field list only when one is missing or refreshed.
	 */
	private function render_field_mapping_tab() {
		if ( ! function_exists( 'erp7sync_fm_ui_config' ) || ! erp7sync_field_mapping_available() ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Field mapping is not available on this site.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</p></div>';
			return;
		}
		// Which record type this tab is editing. The subnav is three links now,
		// not one live tab and two greyed-out promises.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab selection.
		$erp7sync_fm_entity = erp7sync_fm_entity( isset( $_GET['subtab'] ) ? sanitize_key( wp_unslash( $_GET['subtab'] ) ) : 'product' );
		$erp7sync_fm_config = erp7sync_fm_ui_config( $erp7sync_fm_entity );
		$erp7sync_fm_copy   = array(
			'product'  => array(
				'title' => __( 'Product field mapping', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				'intro' => __( 'Standard product fields already sync without any setup. Add a mapping only for Odoo custom fields, WooCommerce custom fields, ACF fields, extra product images, or a field that should sync only when a condition is met.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			),
			'order'    => array(
				'title' => __( 'Order field mapping', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				'intro' => __( 'Orders already carry their lines, addresses, totals and status between WooCommerce and Odoo. Add a mapping only for an Odoo custom field on the sale order, an order custom field of your own, or a field that should sync only when a condition is met. Totals and tax are computed from the lines, so they can be sent to Odoo but never written back.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			),
			'customer' => array(
				'title' => __( 'Customer field mapping', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				'intro' => __( 'Names, addresses and contact details already sync between WooCommerce customers and Odoo contacts. Add a mapping only for an Odoo custom field on the contact, a customer custom field of your own, or a field that should sync only when a condition is met.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			),
		);
		?>
		<div class="erp7sync-fm">
			<div class="erp7sync-subhead">
				<div class="erp7sync-subhead__title">
					<h2><?php esc_html_e( 'Field mapping', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h2>
				</div>
				<nav class="nav-tab-wrapper erp7sync-subnav" aria-label="<?php esc_attr_e( 'Field mapping', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>">
					<?php foreach ( erp7sync_fm_entities() as $erp7sync_fm_key => $erp7sync_fm_meta ) : ?>
						<?php $erp7sync_fm_is_current = ( $erp7sync_fm_key === $erp7sync_fm_entity ); ?>
						<a class="nav-tab<?php echo $erp7sync_fm_is_current ? ' nav-tab-active' : ''; ?>"
						   href="<?php echo esc_url( erp7sync_admin_tab_url( 'field-mapping', '', array( 'subtab' => $erp7sync_fm_key ) ) ); ?>"
						   <?php echo $erp7sync_fm_is_current ? 'aria-current="page"' : ''; ?>>
							<?php echo esc_html( $erp7sync_fm_meta['label'] ); ?>
						</a>
					<?php endforeach; ?>
				</nav>
			</div>

			<div id="erp7sync-fm-app">
				<div class="erp7sync-subcard erp7sync-fm-card">
					<div class="erp7sync-subcard__header">
						<span class="dashicons dashicons-randomize" aria-hidden="true"></span>
						<h3><?php echo esc_html( $erp7sync_fm_copy[ $erp7sync_fm_entity ]['title'] ); ?></h3>
					</div>
					<p class="erp7sync-subcard__intro"><?php echo esc_html( $erp7sync_fm_copy[ $erp7sync_fm_entity ]['intro'] ); ?></p>
					<div class="erp7sync-fm-content">
						<noscript><p class="erp7sync-fm-empty"><?php esc_html_e( 'The field mapping editor needs JavaScript.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p></noscript>
					</div>
				</div>
				<div class="erp7sync-fm-savebar"></div>
			</div>

			<?php foreach ( $erp7sync_fm_config['levels'] as $erp7sync_fm_level ) : ?>
				<datalist id="erp7sync-fm-meta-<?php echo esc_attr( $erp7sync_fm_level ); ?>">
					<?php foreach ( $erp7sync_fm_config['metaKeys'][ $erp7sync_fm_level ] as $erp7sync_fm_key ) : ?>
						<option value="<?php echo esc_attr( $erp7sync_fm_key ); ?>"></option>
					<?php endforeach; ?>
				</datalist>
			<?php endforeach; ?>
			<script type="application/json" id="erp7sync-fm-config"><?php echo wp_json_encode( $erp7sync_fm_config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?></script>
		</div>
		<?php
	}

	/**
	 * AJAX: save the product mapping rules.
	 */
	public function ajax_fm_save() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ), 403 );
		}
		if ( ! function_exists( 'erp7sync_fm_save_rules' ) || ! erp7sync_field_mapping_available() ) {
			wp_send_json_error( array( 'message' => __( 'Field mapping is not available on this site.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON, every rule is sanitized by erp7sync_fm_normalize_rule().
		$raw = isset( $_POST['rules'] ) ? json_decode( wp_unslash( $_POST['rules'] ), true ) : null;
		if ( ! is_array( $raw ) ) {
			wp_send_json_error( array( 'message' => __( 'The mapping could not be read. Reload the page and try again.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
		$entity  = erp7sync_fm_entity( isset( $_POST['entity'] ) ? sanitize_key( wp_unslash( $_POST['entity'] ) ) : 'product' );
		$saved   = erp7sync_fm_save_rules( $entity, $raw );
		$dropped = count( $raw ) - count( $saved );
		wp_send_json_success(
			array(
				'rules'   => $saved,
				'message' => $dropped > 0
					/* translators: %d: number of rules not saved */
					? sprintf( _n( 'Mapping saved. %d incomplete rule was left out.', 'Mapping saved. %d incomplete rules were left out.', $dropped, 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $dropped )
					: __( 'Mapping saved successfully.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			)
		);
	}

	/**
	 * AJAX: the Odoo field list for one product model, for the field picker.
	 */
	public function ajax_fm_odoo_fields() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ), 403 );
		}
		if ( ! function_exists( 'erp7sync_fm_odoo_field_catalog' ) || ! erp7sync_field_mapping_available() ) {
			wp_send_json_error( array( 'message' => __( 'Field mapping is not available on this site.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
		$model   = erp7sync_fm_known_model( isset( $_POST['model'] ) ? sanitize_text_field( wp_unslash( $_POST['model'] ) ) : '' );
		$refresh = ! empty( $_POST['refresh'] );
		$catalog = $refresh ? null : erp7sync_fm_odoo_field_catalog( $model, 'cache' );
		// A list cached before field types were kept cannot offer media fields.
		if ( null === $catalog || empty( $catalog['typesKnown'] ) ) {
			$catalog = erp7sync_fm_odoo_field_catalog( $model, 'refresh' );
		}
		if ( null === $catalog ) {
			wp_send_json_error( array( 'message' => __( 'Could not read the field list from Odoo. Check the connection and try again.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
		wp_send_json_success( $catalog );
	}

	/**
		 * AJAX handler that re-reads the Odoo product field list.
		 *
		 * The list is cached for an hour, which is right for a field set that
		 * almost never changes — except immediately after a module is installed
		 * in Odoo, when the merchant is looking for the fields it just added.
		 * This is the button that makes them appear without waiting.
		 */
	public function ajax_refresh_odoo_fields() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		if ( ! function_exists( 'erp7sync_get_odoo_fields' ) ) {
			wp_send_json_error( array( 'message' => __( 'Field mapping is not available.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		// Allow-listed against the registered record types: a model name off the
		// wire would otherwise let any caller run fields_get on anything.
		$requested = isset( $_POST['model'] ) ? sanitize_text_field( wp_unslash( $_POST['model'] ) ) : 'product.template';
		$allowed   = wp_list_pluck( erp7sync_field_map_types(), 'model' );
		$model     = in_array( $requested, $allowed, true ) ? $requested : 'product.template';

		$fields = erp7sync_get_odoo_fields( $model, true );

		if ( empty( $fields ) ) {
			// The cached copy is deliberately left alone: an unreachable Odoo is
			// no reason to throw away a list that still describes it correctly.
			wp_send_json_error(
				array(
					'message' => __( 'Could not read the field list from Odoo. Check the connection and try again.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				)
			);
		}

		$groups = erp7sync_get_odoo_field_groups( $model );
		if ( empty( $groups ) ) {
			$groups = array( '' => $fields );
		}

		wp_send_json_success(
			array(
				'fields'  => $fields,
				'groups'  => $groups,
				/* translators: %d: number of Odoo fields found */
				'message' => sprintf( _n( '%d field available for mapping.', '%d fields available for mapping.', count( $fields ), 'erp7-solutions-sync-for-odoo-and-woocommerce' ), count( $fields ) ),
			)
		);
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
	/**
	 * Read the uploaded file out of the request.
	 *
	 * The browser reads the chosen file and posts its text, so there is no
	 * $_FILES handling here at all — the same shape ajax_fm_save() already
	 * takes, and no temp files or MIME guessing to get wrong.
	 *
	 * @return array|WP_Error
	 */
	private function transfer_posted_file() {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON; every value is sanitized by the settings screens on apply.
		$raw = isset( $_POST['file'] ) ? json_decode( wp_unslash( $_POST['file'] ), true ) : null;
		if ( ! is_array( $raw ) ) {
			return new WP_Error(
				'erp7sync_transfer_unreadable',
				__( 'That file could not be read. Choose the .json file exported from the other store.', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
			);
		}
		return $raw;
	}

	/**
	 * Build this store's settings file for download.
	 *
	 * Base64 in a JSON response, turned into a file by the browser — the same
	 * route the log download already takes, so nothing new streams from PHP.
	 */
	public function ajax_transfer_export() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ), 403 );
		}
		if ( ! function_exists( 'erp7sync_transfer_export' ) ) {
			wp_send_json_error( array( 'message' => __( 'Moving settings is not available on this site.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		$file = erp7sync_transfer_export();
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$name = sanitize_file_name( 'erp7sync-settings-' . ( $host ? $host : 'store' ) . '-' . gmdate( 'Y-m-d' ) . '.json' );

		wp_send_json_success(
			array(
				'content'  => base64_encode( (string) wp_json_encode( $file, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Transport for the browser to save as a file, matching ajax_download_logs().
				'filename' => $name,
				'count'    => count( $file['settings'] ),
			)
		);
	}

	/**
	 * Say what applying an uploaded file would do, changing nothing.
	 */
	public function ajax_transfer_preview() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ), 403 );
		}

		$file = $this->transfer_posted_file();
		if ( is_wp_error( $file ) ) {
			wp_send_json_error( array( 'message' => $file->get_error_message() ) );
		}

		$preview = erp7sync_transfer_preview( $file );
		if ( is_wp_error( $preview ) ) {
			wp_send_json_error( array( 'message' => $preview->get_error_message() ) );
		}

		wp_send_json_success( $preview );
	}

	/**
	 * Apply an uploaded file.
	 */
	public function ajax_transfer_apply() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ), 403 );
		}

		$file = $this->transfer_posted_file();
		if ( is_wp_error( $file ) ) {
			wp_send_json_error( array( 'message' => $file->get_error_message() ) );
		}

		$result = erp7sync_transfer_apply( $file );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		$applied = count( $result['changes'] );
		$result['message'] = $applied > 0
			/* translators: %d: number of settings changed */
			? sprintf( _n( '%d setting updated.', '%d settings updated.', $applied, 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $applied )
			: __( 'Nothing to change — this store already matches the file.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );

		wp_send_json_success( $result );
	}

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
	/**
	 * Snooze the upgrade modal for the current admin (7 days).
	 */
	/**
	 * AJAX: every sync currently running, for the global progress widget.
	 * Read-only — this is polled from every admin screen, so it must never
	 * mutate running flags or the queue the way the per-tab pollers do.
	 */
	public function ajax_get_active_syncs() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
		// Retire flags whose run has actually finished, so a completed import
		// stops reading as "in progress" on screens the per-tab pollers never
		// reach, and the widget can report the outcome.
		if ( function_exists( 'erp7sync_finalize_completed_syncs' ) ) {
			erp7sync_finalize_completed_syncs();
		}

		$erp7sync_payload = array(
			'syncs'     => function_exists( 'erp7sync_get_active_syncs' ) ? erp7sync_get_active_syncs() : array(),
			'completed' => function_exists( 'erp7sync_get_recent_completions' ) ? erp7sync_get_recent_completions() : array(),
		);

		// Live console lines, only for the channels the caller asked for. The
		// global widget sends no log_channels, so its payload is unchanged —
		// it polls from every admin screen and must not grow.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified above.
		$erp7sync_requested = isset( $_POST['log_channels'] ) ? sanitize_text_field( wp_unslash( $_POST['log_channels'] ) ) : '';
		if ( '' !== $erp7sync_requested && function_exists( 'erp7sync_sync_log_channels' ) ) {
			$erp7sync_known = erp7sync_sync_log_channels();
			$erp7sync_logs  = array();
			foreach ( array_filter( array_map( 'sanitize_key', explode( ',', $erp7sync_requested ) ) ) as $erp7sync_channel ) {
				if ( ! isset( $erp7sync_known[ $erp7sync_channel ] ) ) {
					continue;
				}
				// Refreshing the watch window is what lets a gated channel
				// accept writes at all — an unwatched run logs nothing.
				erp7sync_sync_log_touch_watch( $erp7sync_channel );
				$erp7sync_logs[ $erp7sync_channel ] = erp7sync_sync_log_read( $erp7sync_channel );
			}
			if ( $erp7sync_logs ) {
				$erp7sync_payload['logs'] = $erp7sync_logs;
			}
		}

		wp_send_json_success( $erp7sync_payload );
	}

	/**
	 * AJAX: stop one running sync, or all of them.
	 * Intentionally not feature-gated: a store must be able to stop work even
	 * if its plan no longer covers that feature.
	 */
	public function ajax_stop_sync() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
		if ( ! function_exists( 'erp7sync_stop_sync_flow' ) ) {
			wp_send_json_error( array( 'message' => __( 'Sync control unavailable', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		$erp7sync_flow = isset( $_POST['flow'] ) ? sanitize_key( wp_unslash( $_POST['flow'] ) ) : '';
		if ( '' === $erp7sync_flow ) {
			wp_send_json_error( array( 'message' => __( 'No sync specified', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		$erp7sync_targets = array();
		if ( 'all' === $erp7sync_flow ) {
			foreach ( array_keys( erp7sync_sync_flows() ) as $erp7sync_key ) {
				if ( erp7sync_sync_flow_running( $erp7sync_key ) ) {
					$erp7sync_targets[] = $erp7sync_key;
				}
			}
		} else {
			$erp7sync_targets[] = $erp7sync_flow;
			// A listed row can cover more than one flow when several drive the
			// same queue (e.g. product_import + realtime_sync in "products"
			// mode). Stop them together, or the folded one keeps running and
			// reappears on the next poll.
			foreach ( erp7sync_get_active_syncs() as $erp7sync_row ) {
				if ( ! empty( $erp7sync_row['keys'] ) && in_array( $erp7sync_flow, (array) $erp7sync_row['keys'], true ) ) {
					$erp7sync_targets = array_values( array_unique( array_merge( $erp7sync_targets, (array) $erp7sync_row['keys'] ) ) );
					break;
				}
			}
		}

		$erp7sync_stopped = array();
		$erp7sync_deleted = 0;
		foreach ( $erp7sync_targets as $erp7sync_key ) {
			$erp7sync_result = erp7sync_stop_sync_flow( $erp7sync_key );
			if ( ! empty( $erp7sync_result['stopped'] ) ) {
				$erp7sync_stopped[] = $erp7sync_result['label'];
				$erp7sync_deleted  += (int) $erp7sync_result['deleted'];
			}
		}

		if ( empty( $erp7sync_stopped ) ) {
			wp_send_json_error( array( 'message' => __( 'Nothing to stop.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		wp_send_json_success(
			array(
				'stopped' => $erp7sync_stopped,
				'message' => sprintf(
					/* translators: 1: sync names, 2: number of cancelled items */
					__( 'Stopped: %1$s. %2$d queued items cancelled.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					implode( ', ', $erp7sync_stopped ),
					$erp7sync_deleted
				),
			)
		);
	}

	/**
	 * AJAX: acknowledge a finished-sync result once it has been shown.
	 *
	 * The completion is kept in a short-lived transient so the widget can report
	 * the outcome. Without this, every page load inside that window replays the
	 * "Sync complete" card, which reads like the run happened again.
	 */
	public function ajax_ack_sync_completion() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
		delete_transient( 'erp7sync_recent_sync_completions' );
		wp_send_json_success( array( 'acknowledged' => true ) );
	}

	/**
	 * AJAX: stop a running customer export.
	 *
	 * Not feature-gated — a store must be able to halt work already in flight
	 * even if its plan no longer covers customer sync.
	 */
	public function ajax_stop_customer_export() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
		if ( ! function_exists( 'erp7sync_stop_sync_flow' ) ) {
			wp_send_json_error( array( 'message' => __( 'Sync control unavailable', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		$erp7sync_result = erp7sync_stop_sync_flow( 'customer_export' );

		wp_send_json_success(
			array(
				'message' => sprintf(
					/* translators: %d: number of cancelled items */
					__( 'Customer export stopped. %d queued items cancelled.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					(int) $erp7sync_result['deleted']
				),
			)
		);
	}

	/**
	 * AJAX: hide the "new version" modal until the version after this one.
	 */
	/**
	 * Recent payments for the Pro plan card, fetched after the page has drawn.
	 *
	 * Only for someone who can manage the subscription: the invoice pages show
	 * the payer's name, email and billing address.
	 */
	/**
	 * The card on file for the Pro plan card, fetched after the page has drawn.
	 */
	public function ajax_payment_method() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ), 403 );
		}
		$status = function_exists( 'erp7sync_get_payment_method' ) ? erp7sync_get_payment_method() : null;
		wp_send_json_success( array( 'html' => erp7sync_render_payment_method( $status ) ) );
	}

	/**
	 * Remove the card details from the plugin for good, and redraw the row.
	 */
	public function ajax_remove_card_details() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ), 403 );
		}
		erp7sync_remove_card_details();
		$status = function_exists( 'erp7sync_get_payment_method' ) ? erp7sync_get_payment_method() : null;
		wp_send_json_success( array( 'html' => erp7sync_render_payment_method( $status ) ) );
	}

	public function ajax_billing_history() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ), 403 );
		}
		$scope = isset( $_POST['scope'] ) ? sanitize_key( wp_unslash( $_POST['scope'] ) ) : 'card';
		if ( 'all' === $scope ) {
			$rows = erp7sync_get_billing_history( false, 100 );
			$html = erp7sync_render_billing_history(
				$rows,
				array(
					'visible' => 100,
					'fetched' => 100,
				)
			);
		} else {
			$rows = erp7sync_get_billing_history( false, 12 );
			$html = erp7sync_render_billing_history(
				$rows,
				array(
					'visible'  => 3,
					'fetched'  => 12,
					'more_url' => erp7sync_admin_tab_url( 'features', '', array( 'view' => 'billing' ) ),
				)
			);
		}
		wp_send_json_success( array( 'html' => $html ) );
	}

	public function ajax_dismiss_update_modal() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified above.
		$version = isset( $_POST['version'] ) ? sanitize_text_field( wp_unslash( $_POST['version'] ) ) : '';
		if ( '' === $version ) {
			wp_send_json_error( array( 'message' => __( 'No version given', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
		update_user_meta( get_current_user_id(), 'erp7sync_update_modal_dismissed', $version );
		wp_send_json_success();
	}

	public function ajax_snooze_upgrade_modal() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
		update_user_meta( get_current_user_id(), 'erp7sync_upgrade_modal_snooze', time() + 7 * DAY_IN_SECONDS );
		wp_send_json_success();
	}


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
		$filterable_types = array( 'journals', 'tax_templates', 'fiscal_positions', 'warehouses', 'price_lists', 'accounts', 'sales_teams' );
		$can_filter_from_cache = in_array( $type, $filterable_types, true ) && ! empty( $args );

		// Explicit refresh (per-field refresh buttons): re-fetch from Odoo and
		// rebuild the stored cache instead of serving the cached copy.
		$force_refresh = isset( $_POST['force_refresh'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['force_refresh'] ) );
		if ( $force_refresh && class_exists( 'ERP7Sync_Cache_Manager' ) ) {
			$refreshed_data = ERP7Sync_Cache_Manager::refresh_cache( $type );
			if ( false !== $refreshed_data && is_array( $refreshed_data ) && ! empty( $refreshed_data ) ) {
				if ( $can_filter_from_cache ) {
					wp_send_json_success( array( 'data' => $this->filter_cached_data( $type, $refreshed_data, $args ) ) );
				} else {
					wp_send_json_success( array( 'data' => $refreshed_data ) );
				}
				return;
			}
			// Refresh from Odoo failed — fall through to the cached copy so the
			// dropdown keeps working instead of going empty.
		}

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

		// Which companies this one may use records from: itself and every
		// company above it. A branch company in Odoo owns its warehouse but
		// shares its parent's journals, taxes and fiscal positions, so
		// comparing the ids alone emptied every accounting dropdown for a
		// branch while its own warehouse was found — which is exactly how the
		// report arrived. Worked out once, not once per row.
		$company_ids = array();
		if ( $company_id > 0 && class_exists( 'ERP7Sync_Company_Helper' ) && method_exists( 'ERP7Sync_Company_Helper', 'company_and_ancestor_ids' ) ) {
			$company_ids = ERP7Sync_Company_Helper::company_and_ancestor_ids( $company_id );
		}
		if ( empty( $company_ids ) ) {
			$company_ids = array( $company_id );
		}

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
				if ( $item_company_id > 0 && ! in_array( $item_company_id, $company_ids, true ) ) {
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
	 * Save a posted field mapping for one record type.
	 *
	 * Each card owns a self-contained form, so this runs per record type and
	 * touches nothing else in the settings blob. Rows arrive indexed, but the
	 * indexes only group each row's inputs — blanks are dropped and the list is
	 * renumbered, so gaps from removed rows are harmless.
	 *
	 * @param string $type Record type.
	 * @return bool Whether a save was performed.
	 */
	private function handle_field_map_save( $type ) {
		$type  = erp7sync_field_map_type( $type );
		$types = erp7sync_field_map_types();
		$model = $types[ $type ]['model'];
		$nonce_action = 'erp7sync_field_map_' . $type;
		$nonce_name   = 'erp7sync_field_map_nonce_' . $type;

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified immediately below.
		if ( ! isset( $_POST[ $nonce_name ] ) ) {
			return false;
		}
		$nonce = sanitize_text_field( wp_unslash( $_POST[ $nonce_name ] ) );
		if ( ! wp_verify_nonce( $nonce, $nonce_action ) ) {
			return false;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above.
		$raw_map = isset( $_POST['erp7sync_field_map'] ) && is_array( $_POST['erp7sync_field_map'] )
			? wp_unslash( $_POST['erp7sync_field_map'] )
			: array();

		$clean = array();
		$seen  = array();
		foreach ( $raw_map as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$odoo_field = sanitize_text_field( (string) ( $row['odoo'] ?? '' ) );
			// Meta keys legitimately start with an underscore, so this is
			// sanitize_text_field and deliberately not sanitize_key().
			$wc_field = sanitize_text_field( (string) ( $row['wc'] ?? '' ) );
			if ( '' === $odoo_field || '' === $wc_field ) {
				continue; // The always-present blank row lands here.
			}
			$source = $row['source'] ?? 'meta';
			if ( ! in_array( $source, array( 'meta', 'acf', 'fixed' ), true ) ) {
				$source = 'meta';
			}

			$dir = $row['direction'] ?? 'both';
			if ( ! in_array( $dir, array( 'both', 'import', 'export' ), true ) ) {
				$dir = 'both';
			}
			// A fixed value only travels outward. Normalising it here means the
			// stored row says what it does, rather than claiming "both ways" and
			// being filtered out later.
			if ( 'fixed' === $source ) {
				$dir = 'export';
			}

			// The mirror of that rule: Odoo silently discards a write to a
			// non-stored field, so such a row can only ever travel inward.
			if ( 'fixed' !== $source && ! erp7sync_odoo_field_writable( $model, $odoo_field ) ) {
				$dir = 'import';
			}
			// One Odoo field cannot travel the same way into two places; the
			// first row wins and later duplicates are dropped rather than
			// fighting each other at sync time.
			$pair = $odoo_field . '|' . $dir;
			if ( isset( $seen[ $pair ] ) ) {
				continue;
			}
			$seen[ $pair ] = true;

			$clean[] = array(
				'odoo'      => $odoo_field,
				'wc'        => $wc_field,
				'source'    => $source,
				'direction' => $dir,
			);
		}

		$settings = get_option( 'erp7sync_integration_settings', array() );
		$settings = is_array( $settings ) ? $settings : array();

		$maps = ( isset( $settings['field_map'] ) && is_array( $settings['field_map'] ) ) ? $settings['field_map'] : array();
		$maps[ $type ] = $clean;
		$settings['field_map'] = $maps;

		$flags = ( isset( $settings['field_map_enabled'] ) && is_array( $settings['field_map_enabled'] ) ) ? $settings['field_map_enabled'] : array();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above.
		$flags[ $type ] = ! empty( $_POST['erp7sync_field_map_enabled'] ) ? 'yes' : 'no';
		$settings['field_map_enabled'] = $flags;

		// The pre-split key is retired once its rows have a home, so the two
		// cannot disagree about what products map.
		if ( 'product' === $type ) {
			unset( $settings['product_field_map'] );
		}

		update_option( 'erp7sync_integration_settings', $settings );

		add_action(
			'admin_notices',
			function () {
				printf(
					'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
					esc_html__( 'Field mapping saved.', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
				);
			}
		);

		return true;
	}

	/**
	 * Render the custom field mapping card for one record type.
	 *
	 * Self-contained: its own form, nonce and submit button. The card is mounted
	 * on three different tabs, two of which are rendered by the Pro add-on, so
	 * depending on a host form's structure would make it fragile in exactly the
	 * places it cannot be tested from here.
	 *
	 * @param string $type Record type.
	 * @return void
	 */
	public function render_field_map_card( $type ) {
		// Off until orders and customers move to the Field mapping tab.
		// See erp7sync_legacy_field_map_available().
		if ( ! erp7sync_legacy_field_map_available() ) {
			return;
		}

		$type = erp7sync_field_map_type( $type );
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// Nothing to map onto when neither direction of this record type syncs.
		// Checked before the save handler so a stale POST cannot write a mapping
		// for a flow that is switched off.
		if ( ! erp7sync_field_map_available( $type ) ) {
			return;
		}

		$this->handle_field_map_save( $type );

		$types      = erp7sync_field_map_types();
		$model      = $types[ $type ]['model'];
		$enabled    = erp7sync_field_map_enabled( $type );
		$field_map  = erp7sync_get_field_map( $type );

		// Only pay for the Odoo read when the card is switched on. A store that
		// never uses mapping should not spend two API calls per settings page.
		$odoo_fields = $enabled ? erp7sync_get_odoo_fields( $model ) : array();
		$odoo_groups = $enabled ? erp7sync_get_odoo_field_groups( $model ) : array();
		// Odoo discards writes to non-stored fields, so those can only be mapped
		// inbound; the picker says so and the row constrains its own direction.
		$odoo_writable = $enabled ? erp7sync_get_odoo_field_writability( $model ) : array();
		if ( empty( $odoo_groups ) && ! empty( $odoo_fields ) ) {
			$odoo_groups = array( '' => $odoo_fields );
		}

		$acf_on     = function_exists( 'erp7sync_acf_active' ) && erp7sync_acf_active();
		$acf_fields = ( $acf_on && 'product' === $type ) ? erp7sync_get_acf_product_fields() : array();

		// Always render one blank row so the table is usable immediately.
		$rows   = $field_map;
		$rows[] = array(
			'odoo'      => '',
			'wc'        => '',
			'source'    => 'meta',
			'direction' => 'both',
		);
		?>
		<form method="post" action="<?php echo esc_url( erp7sync_admin_tab_url( $type . 's' ) ); ?>">
		<?php wp_nonce_field( 'erp7sync_field_map_' . $type, 'erp7sync_field_map_nonce_' . $type ); ?>
		<div class="erp7sync-subcard erp7sync-field-map-card" data-erp7sync-map-type="<?php echo esc_attr( $type ); ?>">
			<div class="erp7sync-subcard__header">
				<span class="dashicons dashicons-randomize" aria-hidden="true"></span>
				<h3><?php esc_html_e( 'Custom field mapping', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h3>
			</div>

			<p class="description" style="margin:0 0 12px">
				<?php
				printf(
					/* translators: %s: Odoo model name, e.g. product.template */
					esc_html__( 'Carry your own fields between Odoo and WooCommerce. Each row links one %s field to one WooCommerce field, and you choose which way it travels.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'<code>' . esc_html( $model ) . '</code>'
				);
				?>
			</p>

			<label class="erp7sync-field-map__switch">
				<input type="checkbox" name="erp7sync_field_map_enabled" value="yes"
					id="erp7sync-field-map-enabled-<?php echo esc_attr( $type ); ?>"
					<?php checked( $enabled ); ?>>
				<span><?php esc_html_e( 'Use custom mapping', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
			</label>
			<p class="description erp7sync-field-map__switch-hint">
				<?php esc_html_e( 'While this is off, the mappings below are kept but not applied to any sync.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
				<br><?php esc_html_e( 'Choose “Fixed value” to send the same constant for every record instead of reading a WooCommerce field.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
			</p>

			<div class="erp7sync-field-map__body" <?php echo $enabled ? '' : 'hidden'; ?>>
				<?php if ( $enabled && empty( $odoo_fields ) ) : ?>
					<p class="description">
						<em><?php esc_html_e( 'Odoo field list unavailable right now — type the technical field name instead (for example x_studio_material). Test the connection, then refresh.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></em>
					</p>
				<?php endif; ?>

				<div class="erp7sync-field-map" id="erp7sync-field-map-<?php echo esc_attr( $type ); ?>" role="table">
					<div class="erp7sync-field-map__head" role="columnheader"><?php esc_html_e( 'Odoo field', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></div>
					<div class="erp7sync-field-map__head" role="columnheader"><?php esc_html_e( 'Direction', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></div>
					<div class="erp7sync-field-map__head erp7sync-field-map__head--wc" role="columnheader"><?php esc_html_e( 'WooCommerce field', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></div>
					<div class="erp7sync-field-map__head" role="columnheader"><span class="screen-reader-text"><?php esc_html_e( 'Remove', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span></div>

					<?php foreach ( $rows as $i => $row ) : ?>
						<?php $erp7sync_is_fixed = ( 'fixed' === ( $row['source'] ?? '' ) ); ?>
						<div class="erp7sync-field-map__row" role="row">
							<div class="erp7sync-field-map__cell" role="cell">
								<?php if ( ! empty( $odoo_fields ) ) : ?>
									<select name="erp7sync_field_map[<?php echo (int) $i; ?>][odoo]" class="erp7sync-map-odoo"
										data-placeholder="<?php esc_attr_e( 'Search Odoo fields…', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>">
										<option value=""><?php esc_html_e( '— select —', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
										<?php foreach ( $odoo_groups as $gname => $gfields ) : ?>
											<?php if ( '' !== $gname ) : ?>
												<optgroup label="<?php echo esc_attr( $gname ); ?>">
											<?php endif; ?>
											<?php foreach ( $gfields as $fname => $flabel ) : ?>
												<?php $erp7sync_wr = ! isset( $odoo_writable[ $fname ] ) || $odoo_writable[ $fname ]; ?>
												<option value="<?php echo esc_attr( $fname ); ?>" data-writable="<?php echo $erp7sync_wr ? '1' : '0'; ?>" <?php selected( $row['odoo'] ?? '', $fname ); ?>>
													<?php
													echo esc_html(
														$erp7sync_wr
															? $fname . ' · ' . $flabel
															/* translators: 1: field name, 2: field label */
															: sprintf( __( '%1$s · %2$s — import only', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $fname, $flabel )
													);
													?>
												</option>
											<?php endforeach; ?>
											<?php if ( '' !== $gname ) : ?>
												</optgroup>
											<?php endif; ?>
										<?php endforeach; ?>
										<?php // A field saved earlier but missing from Odoo now must not vanish silently. ?>
										<?php if ( ! empty( $row['odoo'] ) && ! isset( $odoo_fields[ $row['odoo'] ] ) ) : ?>
											<option value="<?php echo esc_attr( $row['odoo'] ); ?>" selected>
												<?php echo esc_html( $row['odoo'] . ' — ' . __( 'not found in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>
											</option>
										<?php endif; ?>
									</select>
								<?php else : ?>
									<input type="text" name="erp7sync_field_map[<?php echo (int) $i; ?>][odoo]"
										value="<?php echo esc_attr( $row['odoo'] ?? '' ); ?>" placeholder="x_studio_material">
								<?php endif; ?>
							</div>

							<div class="erp7sync-field-map__cell" role="cell">
								<select name="erp7sync_field_map[<?php echo (int) $i; ?>][direction]" class="erp7sync-map-direction">
									<option value="both" <?php selected( $row['direction'] ?? 'both', 'both' ); ?> <?php disabled( $erp7sync_is_fixed ); ?>><?php esc_html_e( 'Both ways', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
									<option value="import" <?php selected( $row['direction'] ?? '', 'import' ); ?> <?php disabled( $erp7sync_is_fixed ); ?>><?php esc_html_e( 'Odoo → WooCommerce', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
									<option value="export" <?php selected( $row['direction'] ?? '', 'export' ); ?>><?php esc_html_e( 'WooCommerce → Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
								</select>
							</div>

							<div class="erp7sync-field-map__cell" role="cell">
								<select name="erp7sync_field_map[<?php echo (int) $i; ?>][source]" class="erp7sync-map-source">
									<option value="meta" <?php selected( $row['source'] ?? 'meta', 'meta' ); ?>><?php esc_html_e( 'Custom field', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
									<?php if ( $acf_on ) : ?>
										<option value="acf" <?php selected( $row['source'] ?? '', 'acf' ); ?>><?php esc_html_e( 'ACF field', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
									<?php endif; ?>
									<option value="fixed" <?php selected( $row['source'] ?? '', 'fixed' ); ?>><?php esc_html_e( 'Fixed value', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
								</select>
							</div>

							<div class="erp7sync-field-map__cell" role="cell">
								<?php // For a fixed row this input holds the literal value, not a key. ?>
								<input <?php echo ! empty( $acf_fields ) ? 'list="erp7sync-acf-fields"' : ''; ?> type="text"
									name="erp7sync_field_map[<?php echo (int) $i; ?>][wc]"
									value="<?php echo esc_attr( $row['wc'] ?? '' ); ?>"
									data-key-placeholder="<?php echo esc_attr( $this->field_map_key_placeholder( $type ) ); ?>"
									data-fixed-placeholder="<?php esc_attr_e( 'e.g. 2 or test wc', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>"
									placeholder="<?php echo esc_attr( $erp7sync_is_fixed ? __( 'e.g. 2 or test wc', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) : $this->field_map_key_placeholder( $type ) ); ?>">
							</div>

							<div class="erp7sync-field-map__cell erp7sync-field-map__cell--action" role="cell">
								<button type="button" class="button-link erp7sync-map-remove" aria-label="<?php esc_attr_e( 'Remove this mapping', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>">
									<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
								</button>
							</div>
						</div>
					<?php endforeach; ?>
				</div>

				<?php if ( ! empty( $acf_fields ) ) : ?>
					<datalist id="erp7sync-acf-fields">
						<?php foreach ( $acf_fields as $akey => $alabel ) : ?>
							<option value="<?php echo esc_attr( $akey ); ?>"><?php echo esc_html( $alabel ); ?></option>
						<?php endforeach; ?>
					</datalist>
				<?php endif; ?>

				<div class="erp7sync-field-map__actions">
					<button type="button" class="button erp7sync-field-map-add"><?php esc_html_e( 'Add mapping', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></button>
					<button type="button" class="button erp7sync-refresh-odoo-fields" data-model="<?php echo esc_attr( $model ); ?>">
						<span class="dashicons dashicons-update" aria-hidden="true"></span>
						<span><?php esc_html_e( 'Refresh Odoo fields', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
					</button>
					<span class="description erp7sync-odoo-fields-status" role="status" aria-live="polite"></span>
					<?php if ( ! $acf_on && 'product' === $type ) : ?>
						<span class="description"><?php esc_html_e( 'Install Advanced Custom Fields to map ACF fields as well as custom fields.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
					<?php endif; ?>
				</div>

				<p class="description erp7sync-field-map__hint">
					<?php
					printf(
						/* translators: %s: Odoo model name */
						esc_html__( 'The list covers the fields that the modules installed on your Odoo database add to %s, and is cached for 24 hours. Install a module in Odoo, then use Refresh Odoo fields to pick up its fields straight away.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						'<code>' . esc_html( $model ) . '</code>'
					);
					?>
				</p>
			</div>

			<p class="submit" style="margin:16px 0 0">
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Save field mapping', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></button>
			</p>
		</div>
		</form>
		<?php
	}

	/**
	 * Placeholder showing the shape of meta key each record type expects.
	 *
	 * @param string $type Record type.
	 * @return string
	 */
	private function field_map_key_placeholder( $type ) {
		switch ( $type ) {
			case 'order':
				return '_my_order_meta';
			case 'customer':
				return 'my_user_meta';
			default:
				return '_my_meta_key';
		}
	}

	/**
	 * Mount points for the three cards.
	 *
	 * @return void
	 */
	public function render_product_field_map() {
		$this->render_field_map_card( 'product' );
	}

	/**
	 * @return void
	 */
	public function render_order_field_map() {
		$this->render_field_map_card( 'order' );
	}

	/**
	 * @return void
	 */
	public function render_customer_field_map() {
		$this->render_field_map_card( 'customer' );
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
		// Languages too: saving a new Odoo language drops every cached list, and
		// without this the language list came back empty, showing a bare code.
		$common_types = array( 'companies', 'warehouses', 'price_lists', 'journals', 'tax_templates', 'fiscal_positions', 'languages' );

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

				$erp7sync_company_mode = sanitize_key( wp_unslash( $_POST['erp7sync_company_mode'] ?? '' ) );
				$settings = array(
					'company_mode' => 'selected' === $erp7sync_company_mode ? 'selected' : 'default',
					'company' => absint( wp_unslash( $_POST['erp7sync_company'] ?? 0 ) ),
					'warehouse' => sanitize_text_field( wp_unslash( $_POST['erp7sync_warehouse'] ?? '' ) ),
					'price_list' => sanitize_text_field( wp_unslash( $_POST['erp7sync_price_list'] ?? '' ) ),
					'invoice_journal' => sanitize_text_field( wp_unslash( $_POST['erp7sync_invoice_journal'] ?? '' ) ),
					'default_tax' => sanitize_text_field( wp_unslash( $_POST['erp7sync_default_tax'] ?? '' ) ),
					'shipping_tax' => sanitize_text_field( wp_unslash( $_POST['erp7sync_shipping_tax'] ?? '' ) ),
					'use_fiscal_positions' => isset( $_POST['erp7sync_use_fiscal_positions'] ) ? true : false,
					'fiscal_position' => sanitize_text_field( wp_unslash( $_POST['erp7sync_fiscal_position'] ?? '' ) ),
					'sku_mapping' => sanitize_text_field( wp_unslash( $_POST['erp7sync_sku_mapping'] ?? 'default_code' ) ),
					'odoo_lang' => erp7sync_odoo_lang_code( sanitize_text_field( wp_unslash( $_POST['erp7sync_odoo_lang'] ?? '' ) ) ),
				);

				// The connector holds calls to the company it was told at login.
				// A changed choice must not wait for the token to run out, so drop
				// the token and let the next call log in with the new one.
				$erp7sync_company_before = class_exists( 'ERP7Sync_Company_Helper' ) ? ERP7Sync_Company_Helper::get_restricted_company_id() : 0;
				$erp7sync_setup_done     = self::sync_defaults_saved( get_option( 'erp7sync_integration_settings', array() ) );
				$erp7sync_lang_before    = erp7sync_get_odoo_lang();
				$this->save_unified_settings( $settings );
				if ( class_exists( 'ERP7Sync_Company_Helper' ) && ERP7Sync_Company_Helper::get_restricted_company_id() !== $erp7sync_company_before ) {
					delete_option( 'erp7sync_api_token' );
				}
				if ( self::odoo_lang_changed( $erp7sync_lang_before, erp7sync_get_odoo_lang() ) ) {
					set_transient( 'erp7sync_odoo_lang_changed_notice', 1, 10 * MINUTE_IN_SECONDS );
				}

				// Configuration is the last step of setup, so hand the admin on to
				// the Dashboard rather than leaving them on a form they have
				// finished with. Post/Redirect/Get also stops a refresh from
				// re-submitting.
				$erp7sync_cfg_status = class_exists( 'ERP7Sync_Connection_Validator' )
					? ERP7Sync_Connection_Validator::get_connection_status()
					: array();
				$erp7sync_cfg_valid = ! empty( $erp7sync_cfg_status['is_valid'] );

				$erp7sync_dest = self::after_save_destination( 'configuration', $erp7sync_cfg_valid, $erp7sync_setup_done );
				wp_safe_redirect( erp7sync_admin_tab_url( $erp7sync_dest[0], $erp7sync_dest[1], array( 'settings-updated' => 'true' ) ) );
				exit;
			}
		}

		$unified_settings = $this->get_unified_settings();

		$selected_company      = absint( $unified_settings['company'] ?? 0 );
		$company_mode          = class_exists( 'ERP7Sync_Company_Helper' ) ? ERP7Sync_Company_Helper::get_company_mode() : 'default';
		$selected_warehouse    = $unified_settings['warehouse'] ?? '';
		$selected_price_list   = $unified_settings['price_list'] ?? '';
		$selected_journal      = $unified_settings['invoice_journal'] ?? '';
		$selected_tax          = $unified_settings['default_tax'] ?? '';
		$selected_shipping_tax = $unified_settings['shipping_tax'] ?? '';
		$use_fiscal_positions  = (bool) ( $unified_settings['use_fiscal_positions'] ?? false );
		$selected_fiscal       = $unified_settings['fiscal_position'] ?? '';
		$sku_mapping           = $unified_settings['sku_mapping'] ?? 'default_code';
		$odoo_lang_items       = $this->get_cached_data_items( 'languages' );
		$odoo_lang_options     = array();
		foreach ( $odoo_lang_items as $erp7sync_lang_item ) {
			$erp7sync_lang_code = erp7sync_odoo_lang_code( isset( $erp7sync_lang_item['code'] ) ? $erp7sync_lang_item['code'] : '' );
			if ( '' !== $erp7sync_lang_code ) {
				$odoo_lang_options[ $erp7sync_lang_code ] = isset( $erp7sync_lang_item['name'] ) && '' !== $erp7sync_lang_item['name'] ? $erp7sync_lang_item['name'] : $erp7sync_lang_code;
			}
		}
		$site_locale           = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
		$selected_odoo_lang    = self::odoo_lang_preselect(
			erp7sync_get_odoo_lang(),
			self::sync_defaults_saved( get_option( 'erp7sync_integration_settings', array() ) ),
			array_keys( $odoo_lang_options ),
			$site_locale
		);

		$company_options       = $this->get_cached_company_options();
		$warehouse_options     = $selected_company ? $this->get_cached_warehouse_options( $selected_company ) : array();
		$price_list_options    = $selected_company ? $this->get_cached_price_list_options( $selected_company ) : array();
		$journal_options       = $selected_company ? $this->get_cached_journal_options( $selected_company ) : array();
		$tax_options           = $selected_company ? $this->get_cached_tax_options( $selected_company, 'sale' ) : array();
		$shipping_tax_options  = $selected_company ? $this->get_cached_tax_options( $selected_company, 'sale' ) : array();
		$fiscal_position_options = $selected_company ? $this->get_cached_fiscal_position_options( $selected_company ) : array();
		?>
		<form method="post" action="<?php echo esc_url( erp7sync_admin_tab_url( 'settings', 'configuration' ) ); ?>">
			<?php wp_nonce_field( 'erp7sync_config_settings', 'erp7sync_config_nonce' ); ?>

			<div class="erp7sync-card erp7sync-card--single">
				<div class="erp7sync-card__header">
					<h2><?php esc_html_e( 'Defaults used when syncing', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h2>
				</div>
				<p class="description"><?php esc_html_e( 'Company, warehouse and accounting values applied to every synced record.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
				<div class="erp7sync-sidebar-layout erp7sync-sidebar-layout--in-card">
				<div class="erp7sync-sidebar-layout__main">

			<table class="form-table erp7sync-config-grid">
				<tr>
					<th scope="row">
						<?php esc_html_e( 'Company access', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</th>
					<td>
						<fieldset>
							<legend class="screen-reader-text"><?php esc_html_e( 'Company access', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></legend>
							<label style="display: block; margin-bottom: 8px;">
								<input type="radio" name="erp7sync_company_mode" value="default" <?php checked( $company_mode, 'default' ); ?>>
								<?php esc_html_e( "Use the Odoo user's default company", 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</label>
							<label style="display: block;">
								<input type="radio" name="erp7sync_company_mode" value="selected" <?php checked( $company_mode, 'selected' ); ?>>
								<?php esc_html_e( 'Only the company selected below', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</label>
						</fieldset>
						<?php if ( 'selected' === ( $unified_settings['company_mode'] ?? '' ) && ! $selected_company ) : ?>
							<div class="notice notice-warning inline"><p>
								<?php esc_html_e( "No company is selected, so syncing still uses the Odoo user's default company. Select a company below.", 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</p></div>
						<?php endif; ?>
						<p class="description">
							<?php esc_html_e( "Default company: Odoo decides. New records go to the Odoo user's default company, and searches cover every company that user can access.", 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
						<p class="description">
							<?php esc_html_e( "Selected company: every product, customer and order is read from and written to the selected company only. Records shared across companies (no company set in Odoo) stay visible.", 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="erp7sync_company"><?php esc_html_e( 'Company', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
					</th>
					<td>
						<div class="erp7sync-flex-row">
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
								<span class="dashicons dashicons-update" aria-hidden="true"></span>
								<span class="screen-reader-text"><?php esc_html_e( 'Refresh options from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</button>
						</div>
						<p class="description">
								<?php esc_html_e( 'The Odoo company whose warehouses, journals and taxes are listed below. With "Only the company selected below", syncing is limited to it.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="erp7sync_warehouse"><?php esc_html_e( 'Warehouse', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
					</th>
					<td>
						<div class="erp7sync-flex-row">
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
								<span class="dashicons dashicons-update" aria-hidden="true"></span>
								<span class="screen-reader-text"><?php esc_html_e( 'Refresh options from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</button>
						</div>
						<p class="description">
								<?php esc_html_e( 'Select the default Odoo warehouse for inventory management.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="erp7sync_price_list"><?php esc_html_e( 'Price list', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
					</th>
					<td>
						<div class="erp7sync-flex-row">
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
								<span class="dashicons dashicons-update" aria-hidden="true"></span>
								<span class="screen-reader-text"><?php esc_html_e( 'Refresh options from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</button>
						</div>
						<p class="description">
								<?php esc_html_e( 'Select the default Odoo price list for pricing synchronization.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="erp7sync_sku_mapping"><?php esc_html_e( 'SKU mapping', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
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
						<label for="erp7sync_odoo_lang"><?php esc_html_e( 'Odoo language', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
					</th>
					<td>
						<?php if ( get_transient( 'erp7sync_odoo_lang_changed_notice' ) ) : ?>
							<?php delete_transient( 'erp7sync_odoo_lang_changed_notice' ); ?>
							<div class="notice notice-info inline"><p>
								<?php esc_html_e( 'Odoo language changed. The lists on this screen are fetched again in the new language. Products already in WooCommerce keep their names until they are next imported.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</p></div>
						<?php endif; ?>
						<div class="erp7sync-flex-row">
						<select id="erp7sync_odoo_lang" name="erp7sync_odoo_lang" class="regular-text"
							data-source="languages"
							data-value-field="code"
							data-preloaded="<?php echo ! empty( $odoo_lang_options ) ? 'true' : 'false'; ?>"
							data-current-value="<?php echo esc_attr( $selected_odoo_lang ); ?>">
							<option value="" <?php selected( $selected_odoo_lang, '' ); ?>><?php esc_html_e( "Odoo's default language", 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
							<?php foreach ( $odoo_lang_options as $erp7sync_lang_code => $erp7sync_lang_label ) : ?>
								<option value="<?php echo esc_attr( $erp7sync_lang_code ); ?>" <?php selected( $selected_odoo_lang, $erp7sync_lang_code ); ?>><?php echo esc_html( $erp7sync_lang_label ); ?></option>
							<?php endforeach; ?>
							<?php if ( '' !== $selected_odoo_lang && ! isset( $odoo_lang_options[ $selected_odoo_lang ] ) ) : ?>
								<option value="<?php echo esc_attr( $selected_odoo_lang ); ?>" selected><?php echo esc_html( $selected_odoo_lang ); ?></option>
							<?php endif; ?>
						</select>
							<button type="button" id="refresh-odoo-lang-btn" class="button button-secondary">
								<span class="dashicons dashicons-update" aria-hidden="true"></span>
								<span class="screen-reader-text"><?php esc_html_e( 'Refresh options from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</button>
						</div>
						<p class="description">
							<?php esc_html_e( 'The language names are read from and written to Odoo in: sales teams, warehouses and the other lists here, and product, category and attribute names on import and export. Choose the language your team uses in Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
						<?php if ( ! isset( $odoo_lang_options[ $site_locale ] ) && ! empty( $odoo_lang_options ) ) : ?>
							<p class="description">
								<?php
								/* translators: %s: the site's language code, e.g. fr_FR */
								echo esc_html( sprintf( __( 'Your site language (%s) is not installed in Odoo. To use it, add it in Odoo under Settings → Languages, then refresh this list.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $site_locale ) );
								?>
							</p>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="erp7sync_invoice_journal"><?php esc_html_e( 'Sale invoice journal', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
					</th>
					<td>
						<div class="erp7sync-flex-row">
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
								<span class="dashicons dashicons-update" aria-hidden="true"></span>
								<span class="screen-reader-text"><?php esc_html_e( 'Refresh options from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</button>
						</div>
						<p class="description">
								<?php esc_html_e( 'Choose the sale journal for invoices created in Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="erp7sync_default_tax"><?php esc_html_e( 'Order tax', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
					</th>
					<td>
						<div class="erp7sync-flex-row">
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
								<span class="dashicons dashicons-update" aria-hidden="true"></span>
								<span class="screen-reader-text"><?php esc_html_e( 'Refresh options from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</button>
						</div>
						<p class="description">
								<?php esc_html_e( 'Default tax rate applied to order line items.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="erp7sync_shipping_tax"><?php esc_html_e( 'Shipping tax', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
					</th>
					<td>
						<div class="erp7sync-flex-row">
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
								<span class="dashicons dashicons-update" aria-hidden="true"></span>
								<span class="screen-reader-text"><?php esc_html_e( 'Refresh options from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</button>
						</div>
						<p class="description">
								<?php esc_html_e( 'Tax rate applied to shipping lines.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>
				<tr id="erp7sync-fiscal-toggle-row" class="erp7sync-config-grid__setting">
					<th scope="row">
						<label for="erp7sync_use_fiscal_positions"><?php esc_html_e( 'Fiscal positions', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
					</th>
					<td>
						<div class="erp7sync-toggle-row erp7sync-toggle-row--flush">
							<div class="erp7sync-toggle-row__text">
								<span><?php esc_html_e( 'Enable fiscal position mapping for invoices.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</div>
							<label class="erp7sync-switch">
								<input type="checkbox" id="erp7sync_use_fiscal_positions" name="erp7sync_use_fiscal_positions" value="1" <?php checked( $use_fiscal_positions ); ?> />
								<span class="erp7sync-switch__track" aria-hidden="true"></span>
								<span class="screen-reader-text"><?php esc_html_e( 'Enable fiscal position mapping for invoices', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
						</div>
					</td>
				</tr>
				<?php // Only meaningful once fiscal positions are switched on; hidden
				// server-side too so it does not flash in before the JS runs. ?>
				<tr id="erp7sync-fiscal-position-row"<?php echo $use_fiscal_positions ? '' : ' style="display:none;"'; ?>>
					<th scope="row">
						<label for="erp7sync_fiscal_position"><?php esc_html_e( 'Fiscal position', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
					</th>
					<td>
						<div class="erp7sync-flex-row">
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
								<span class="dashicons dashicons-update" aria-hidden="true"></span>
								<span class="screen-reader-text"><?php esc_html_e( 'Refresh options from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</button>
						</div>
						<p class="description">
								<?php esc_html_e( 'Default fiscal position to apply when enabled above.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>
			</table>

				<div class="erp7sync-submit-row">
					<?php submit_button(); ?>
				</div>
				</div><!-- .erp7sync-sidebar-layout__main -->
				<?php
				if ( function_exists( 'erp7sync_render_upgrade_sidebar' ) ) {
					erp7sync_render_upgrade_sidebar();
				}
				?>
				</div><!-- .erp7sync-sidebar-layout -->
			</div><!-- .erp7sync-card -->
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
	/**
	 * WooCommerce's tax rates, labelled for the tax mapping table.
	 *
	 * @return array<int,string> Rate id => "Country · State · Name · 20%".
	 */
	private function get_wc_tax_rates_for_mapping() {
		global $wpdb;
		if ( ! function_exists( 'wc_tax_enabled' ) || ! wc_tax_enabled() ) {
			return array();
		}
		$rows = $wpdb->get_results( "SELECT tax_rate_id, tax_rate_country, tax_rate_state, tax_rate, tax_rate_name, tax_rate_class FROM {$wpdb->prefix}woocommerce_tax_rates ORDER BY tax_rate_class, tax_rate_order, tax_rate_id LIMIT 200", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WooCommerce has no API listing every rate across classes.
		$rates = array();
		foreach ( (array) $rows as $row ) {
			$parts = array_filter(
				array(
					'' !== (string) $row['tax_rate_country'] ? $row['tax_rate_country'] : __( 'All countries', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					(string) $row['tax_rate_state'],
					(string) $row['tax_rate_name'],
					'' !== (string) $row['tax_rate_class'] ? $row['tax_rate_class'] : '',
					rtrim( rtrim( number_format( (float) $row['tax_rate'], 4, '.', '' ), '0' ), '.' ) . '%',
				),
				'strlen'
			);
			$rates[ absint( $row['tax_rate_id'] ) ] = implode( ' · ', $parts );
		}
		return $rates;
	}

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
	/**
	 * Sales team options for the Orders tab.
	 *
	 * Unlike warehouses, a crm.team may have no company set — those are shared
	 * across companies in Odoo, so excluding them would hide the default "Sales"
	 * team from every store that has one company.
	 *
	 * @param int $company_id Company to filter by.
	 * @return array<int,string> id => label
	 */
	private function get_cached_sales_team_options( $company_id ) {
		$results = array();

		// Warm the cache on first use.
		//
		// get_cached_data_items() peeks: it returns what is already cached and
		// never fetches. The older dropdowns get away with that because their
		// entities have been cached for a long time, but a newly added one is
		// cold, so the field rendered empty with no hint that anything was
		// wrong — it just looked like Odoo had no sales teams. Fetch once, and
		// the transient serves every later render.
		$items = $this->get_cached_data_items( 'sales_teams' );
		if ( empty( $items ) && class_exists( 'ERP7Sync_Cache_Manager' ) ) {
			$fetched = ERP7Sync_Cache_Manager::get_data( 'sales_teams' );
			if ( is_array( $fetched ) ) {
				$items = $fetched;
			}
		}

		foreach ( $items as $item ) {
			$id = isset( $item['id'] ) ? absint( $item['id'] ) : 0;
			if ( ! $id ) {
				continue;
			}
			$item_company = $this->extract_many2one_id( isset( $item['company'] ) ? $item['company'] : null );
			if ( $company_id && $item_company && $company_id !== $item_company ) {
				continue;
			}
			/* translators: %d: Sales team ID */
			$results[ $id ] = isset( $item['name'] ) && '' !== $item['name']
				? $item['name']
				: sprintf( __( 'Sales team #%d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $id );
		}
		return $results;
	}

	/**
	 * Shipping carrier options for the Orders tab, read from Odoo once and
	 * then served from the cache like the other Odoo lists. A carrier with no
	 * company is shared by all companies in Odoo, so it is always offered.
	 *
	 * @param int $company_id Company to filter by.
	 * @return array<int,string> id => label
	 */
	private function get_cached_shipping_carrier_options( $company_id ) {
		$results = array();
		$items   = $this->get_cached_data_items( 'shipping_carriers' );
		if ( empty( $items ) && class_exists( 'ERP7Sync_Cache_Manager' ) ) {
			$fetched = ERP7Sync_Cache_Manager::get_data( 'shipping_carriers' );
			if ( is_array( $fetched ) ) {
				$items = $fetched;
			}
		}
		foreach ( $items as $item ) {
			$id = isset( $item['id'] ) ? absint( $item['id'] ) : 0;
			if ( ! $id ) {
				continue;
			}
			$item_company = $this->extract_many2one_id( isset( $item['company'] ) ? $item['company'] : null );
			if ( $company_id && $item_company && $company_id !== $item_company ) {
				continue;
			}
			/* translators: %d: Odoo carrier ID */
			$results[ $id ] = isset( $item['name'] ) && '' !== $item['name'] ? $item['name'] : sprintf( __( 'Carrier #%d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $id );
		}
		return $results;
	}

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
	/**
	 * Move settings: download this store's configuration, or apply another's.
	 *
	 * Two halves on one screen, because they are two ends of one job and the
	 * merchant does them on two different stores a few minutes apart.
	 *
	 * The import shows what it would change before it changes anything. A
	 * settings screen that silently rewrote 120 values would be one nobody
	 * dared use.
	 */
	private function render_transfer_tab() {
		?>
		<div class="erp7sync-subcard">
			<div class="erp7sync-subcard__header">
				<span class="dashicons dashicons-migrate" aria-hidden="true"></span>
				<h3><?php esc_html_e( 'Move settings between stores', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h3>
			</div>
			<p class="erp7sync-subcard__intro">
				<?php esc_html_e( 'Finished setting up on a test store? Download its settings here and apply them on the live one, instead of typing them all again.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
			</p>

			<h4><?php esc_html_e( 'Download', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h4>
			<p class="description">
				<?php esc_html_e( 'Saves a .json file of everything that can be moved. Your Odoo address, database, username and API key are not in it, and neither is the service this store talks to — those belong to this store and stay here.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
			</p>
			<p>
				<button type="button" class="button" id="erp7sync-transfer-export">
					<span class="dashicons dashicons-download" aria-hidden="true"></span>
					<?php esc_html_e( 'Download settings', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
				</button>
			</p>

			<hr />

			<h4><?php esc_html_e( 'Apply a file', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h4>
			<p class="description">
				<?php esc_html_e( 'Choose a file downloaded from another store. You will see exactly what would change before anything is written.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
			</p>
			<p>
				<input type="file" id="erp7sync-transfer-file" accept="application/json,.json" />
			</p>
			<div id="erp7sync-transfer-preview"></div>
			<p id="erp7sync-transfer-actions" style="display:none">
				<button type="button" class="button button-primary" id="erp7sync-transfer-apply">
					<?php esc_html_e( 'Apply these settings', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
				</button>
			</p>
			<div id="erp7sync-transfer-result"></div>
		</div>
		<?php
	}

	/**
	 * Health → Compare with Odoo.
	 *
	 * The screen only explains and offers the button: nothing is read from
	 * Odoo until the merchant asks, so opening the tab costs no connector call.
	 */
	private function render_compare_tab() {
		$switches = function_exists( 'erp7sync_compare_switches' ) ? erp7sync_compare_switches() : array( 'stock' => false, 'price' => false );
		$what     = array();
		if ( $switches['stock'] ) {
			$what[] = __( 'stock', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		}
		if ( $switches['price'] ) {
			$what[] = __( 'prices', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		}
		$inventory_url = add_query_arg(
			array(
				'page'   => 'wc-odoo-settings',
				'tab'    => 'products',
				'subtab' => 'inventory',
			),
			admin_url( 'admin.php' )
		);
		?>
		<div class="erp7sync-subcard erp7sync-compare">
			<div class="erp7sync-subcard__header">
				<span class="dashicons dashicons-image-flip-horizontal" aria-hidden="true"></span>
				<h3><?php esc_html_e( 'Compare with Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h3>
			</div>
			<p class="erp7sync-subcard__intro">
				<?php esc_html_e( 'Checks every synced product against Odoo and lists the ones whose stock or price differ from what the next sync would set. Nothing is changed until you press Fix.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
			</p>
			<?php if ( function_exists( 'erp7sync_can_use_feature' ) && ! erp7sync_can_use_feature( 'inventory' ) ) : ?>
				<div class="notice notice-info inline"><p>
					<?php esc_html_e( 'Comparing with Odoo reads stock and prices, which come with a paid plan.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					<a href="<?php echo esc_url( add_query_arg( array( 'page' => 'wc-odoo-settings', 'tab' => 'features' ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'See plans', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></a>
				</p></div>
			<?php elseif ( empty( $what ) ) : ?>
				<div class="notice notice-info inline"><p>
					<?php esc_html_e( 'Stock sync and price sync are both off, so the sync changes nothing and there is nothing to compare.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					<a href="<?php echo esc_url( $inventory_url ); ?>"><?php esc_html_e( 'Inventory settings', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></a>
				</p></div>
			<?php else : ?>
				<p class="description">
					<?php
					printf(
						/* translators: %s: "stock and prices", "stock" or "prices" */
						esc_html__( 'Compares %s, as set in your inventory settings, for products that are synced with Odoo. Products excluded from sync are left out.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						esc_html( implode( __( ' and ', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $what ) )
					);
					?>
				</p>
				<p class="erp7sync-compare__actions">
					<button type="button" class="button button-primary" id="erp7sync-compare-run">
						<span class="dashicons dashicons-search" aria-hidden="true"></span>
						<?php esc_html_e( 'Compare now', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</button>
					<button type="button" class="button" id="erp7sync-compare-fix-all" style="display:none">
						<?php esc_html_e( 'Fix all', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</button>
				</p>
				<p id="erp7sync-compare-status" class="erp7sync-compare__status" role="status" aria-live="polite"></p>
				<div id="erp7sync-compare-results"></div>
			<?php endif; ?>
		</div>
		<?php
	}

	private function render_cache_tab() {
		?>
		<div class="wc-odoo-cache-management">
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

		// Clear all logs (non-AJAX — more reliable than admin-ajax).
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce verified below.
		if ( isset( $_GET['clear_logs'] ) && isset( $_GET['_wpnonce'] ) ) {
			$nonce = sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) );
			if ( wp_verify_nonce( $nonce, 'erp7sync_clear_logs' ) && current_user_can( 'manage_options' ) ) {
				$cleared = $logger->clear_logs();
				$redirect = remove_query_arg( array( 'clear_logs', '_wpnonce', 'logs_cleared', 'logs_clear_failed' ) );
				$redirect = add_query_arg( $cleared ? 'logs_cleared' : 'logs_clear_failed', '1', $redirect );
				wp_safe_redirect( $redirect );
				exit;
			}
		}

		if ( isset( $_GET['logs_cleared'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only flag after redirect.
			echo '<div class="notice notice-success is-dismissible"><p>';
			echo esc_html__( 'Logs cleared successfully.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
			echo '</p></div>';
		} elseif ( isset( $_GET['logs_clear_failed'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only flag after redirect.
			echo '<div class="notice notice-error is-dismissible"><p>';
			echo esc_html__( 'Failed to clear logs. Check database permissions for the odoo_logs table.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
			echo '</p></div>';
		}

		$page = isset( $_GET['paged'] ) ? absint( wp_unslash( $_GET['paged'] ) ) : 1;
		$filter_type = isset( $_GET['log_type'] ) ? sanitize_text_field( wp_unslash( $_GET['log_type'] ) ) : '';
		$filter_context = isset( $_GET['log_context'] ) ? sanitize_text_field( wp_unslash( $_GET['log_context'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display preference.
		$erp7sync_logs_per_page = isset( $_GET['per_page'] ) ? absint( wp_unslash( $_GET['per_page'] ) ) : 20;
		if ( ! in_array( $erp7sync_logs_per_page, array( 20, 50, 100 ), true ) ) {
			$erp7sync_logs_per_page = 20;
		}
		$logs_data = $logger->get_logs( $page, $erp7sync_logs_per_page, $filter_type, $filter_context );

		?>
		<div class="wc-odoo-logs">
			
			<div class="tablenav top">
				<div class="alignleft actions">
					<button type="button" class="button" id="download-logs-btn">
						<span class="dashicons dashicons-download"></span>
					<?php esc_html_e( 'Download Logs', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</button>
					<?php
					// Built off the CURRENT url rather than an absolute one, so the
					// active sub-tab (and any filter or page the admin is looking
					// at) survives the round trip.
					$clear_logs_url = wp_nonce_url(
						add_query_arg( 'clear_logs', '1' ),
						'erp7sync_clear_logs'
					);
					?>
					<a href="<?php echo esc_url( $clear_logs_url ); ?>"
						class="button"
						id="clear-logs-btn"
						onclick="return confirm('<?php echo esc_js( __( 'Are you sure you want to clear all logs? This action cannot be undone.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');">
						<span class="dashicons dashicons-trash" aria-hidden="true"></span>
						<?php esc_html_e( 'Clear Logs', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</a>
					<select id="log-filter-type" class="button erp7sync-toolbar-select">
						<option value="" <?php selected( $filter_type, '' ); ?>><?php esc_html_e( 'All Types', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
						<option value="info" <?php selected( $filter_type, 'info' ); ?>><?php esc_html_e( 'Info', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
						<option value="activity" <?php selected( $filter_type, 'activity' ); ?>><?php esc_html_e( 'Sync activity', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
						<option value="success" <?php selected( $filter_type, 'success' ); ?>><?php esc_html_e( 'Success', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
						<option value="failed" <?php selected( $filter_type, 'failed' ); ?>><?php esc_html_e( 'Failed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
						<option value="error" <?php selected( $filter_type, 'error' ); ?>><?php esc_html_e( 'Error', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
						<option value="warning" <?php selected( $filter_type, 'warning' ); ?>><?php esc_html_e( 'Warning', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
					</select>
					<select id="log-filter-context" class="button erp7sync-toolbar-select">
						<option value="" <?php selected( $filter_context, '' ); ?>><?php esc_html_e( 'All Contexts', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
						<?php
						// Offer exactly the contexts that exist in this store's log table,
						// labeled with their friendly names.
						global $wpdb;
						$erp7sync_log_table = esc_sql( erp7sync_db_table( 'odoo_logs' ) );
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Read-only distinct list from the plugin's own escaped table.
						$erp7sync_log_contexts = $wpdb->get_col( "SELECT DISTINCT log_context FROM `{$erp7sync_log_table}` ORDER BY log_context ASC" );
						$erp7sync_log_contexts = is_array( $erp7sync_log_contexts ) ? $erp7sync_log_contexts : array();
						foreach ( $erp7sync_log_contexts as $erp7sync_log_ctx ) :
							if ( '' === (string) $erp7sync_log_ctx ) {
								continue;
							}
							?>
							<option value="<?php echo esc_attr( $erp7sync_log_ctx ); ?>" <?php selected( $filter_context, $erp7sync_log_ctx ); ?>><?php echo esc_html( erp7sync_humanize_log_context( $erp7sync_log_ctx ) ); ?></option>
						<?php endforeach; ?>
					</select>
					<button type="button" class="button button-primary" id="apply-log-filter-btn">
					<?php esc_html_e( 'Apply Filter', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</button>
					<?php
					// The list is server-rendered, so refreshing means reloading with
					// the current filters and page intact — not jumping back to page 1.
					// A link rather than a JS reload so it also works middle-clicked.
					?>
					<a href="<?php echo esc_url( add_query_arg( 'erp7sync_r', time() ) ); ?>" class="button" id="erp7sync-refresh-logs-btn">
						<span class="dashicons dashicons-update" aria-hidden="true"></span>
						<?php esc_html_e( 'Refresh', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</a>
				<?php if ( ! empty( $filter_type ) || ! empty( $filter_context ) ) : ?>
					<a href="<?php echo esc_url( remove_query_arg( array( 'log_type', 'log_context', 'paged' ) ) ); ?>" class="button">
						<?php esc_html_e( 'Clear Filter', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</a>
					<?php endif; ?>
				</div>
				<div class="alignright">
					<label for="erp7sync-logs-per-page" class="screen-reader-text"><?php esc_html_e( 'Log entries per page', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
					<select id="erp7sync-logs-per-page" class="button erp7sync-toolbar-select">
						<?php foreach ( array( 20, 50, 100 ) as $erp7sync_pp_option ) : ?>
							<option value="<?php echo esc_attr( $erp7sync_pp_option ); ?>" <?php selected( $erp7sync_logs_per_page, $erp7sync_pp_option ); ?>>
								<?php
								/* translators: %d: rows per page */
								echo esc_html( sprintf( __( '%d per page', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $erp7sync_pp_option ) );
								?>
							</option>
						<?php endforeach; ?>
					</select>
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
								<?php $this->render_log_row( $log ); ?>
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
						<nav class="erp7sync-pager" aria-label="<?php esc_attr_e( 'Log pages', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>">
							<?php if ( $current_page > 1 ) : ?>
								<a class="erp7sync-pager__nav" href="<?php echo esc_url( add_query_arg( 'paged', max( 1, $current_page - 1 ), $base_url ) ); ?>">
									<span class="screen-reader-text"><?php esc_html_e( 'Previous page', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
									<span aria-hidden="true">&lsaquo;</span>
								</a>
							<?php endif; ?>
							<?php
							// Numbered pages with a window: 1 … c-1 c c+1 … N.
							$erp7sync_pager_pages = array();
							for ( $erp7sync_pg = 1; $erp7sync_pg <= $total_pages; $erp7sync_pg++ ) {
								if ( 1 === $erp7sync_pg || $total_pages === $erp7sync_pg || abs( $erp7sync_pg - $current_page ) <= 1 ) {
									$erp7sync_pager_pages[] = $erp7sync_pg;
								} elseif ( end( $erp7sync_pager_pages ) !== '…' ) {
									$erp7sync_pager_pages[] = '…';
								}
							}
							foreach ( $erp7sync_pager_pages as $erp7sync_pg ) :
								if ( '…' === $erp7sync_pg ) :
									?>
									<span class="erp7sync-pager__gap" aria-hidden="true">…</span>
								<?php elseif ( $erp7sync_pg === $current_page ) : ?>
									<span class="erp7sync-pager__page is-current" aria-current="page"><?php echo esc_html( number_format_i18n( $erp7sync_pg ) ); ?></span>
								<?php else : ?>
									<a class="erp7sync-pager__page" href="<?php echo esc_url( add_query_arg( 'paged', $erp7sync_pg, $base_url ) ); ?>"><?php echo esc_html( number_format_i18n( $erp7sync_pg ) ); ?></a>
								<?php endif; ?>
							<?php endforeach; ?>
							<?php if ( $current_page < $total_pages ) : ?>
								<a class="erp7sync-pager__nav" href="<?php echo esc_url( add_query_arg( 'paged', min( $total_pages, $current_page + 1 ), $base_url ) ); ?>">
									<span class="screen-reader-text"><?php esc_html_e( 'Next page', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
									<span aria-hidden="true">&rsaquo;</span>
								</a>
							<?php endif; ?>
						</nav>
					</div>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * One row of the sync log table.
	 *
	 * Shared by the Sync Logs sub-tab and the Health Overview's recent activity
	 * list so the two cannot drift apart.
	 *
	 * @param object $log          Log row.
	 * @param bool   $with_details Whether to include the collapsible raw payload.
	 * @return void
	 */
	private function render_log_row( $log, $with_details = true ) {
		$erp7sync_log_ts   = strtotime( (string) $log->log_time );
		$erp7sync_message  = function_exists( 'erp7sync_humanize_log_message' )
			? erp7sync_humanize_log_message( $log->log_message )
			: array(
				'text' => $log->log_message,
				'raw'  => null,
			);
		$erp7sync_ctx_name = function_exists( 'erp7sync_humanize_log_context' )
			? erp7sync_humanize_log_context( $log->log_context )
			: ucfirst( $log->log_context );
		?>
		<tr>
			<td class="erp7sync-log-time">
				<?php if ( $erp7sync_log_ts ) : ?>
					<span>
					<?php
					/* translators: %s: human-readable time difference */
					echo esc_html( sprintf( __( '%s ago', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), human_time_diff( $erp7sync_log_ts, current_time( 'timestamp' ) ) ) );
					?>
					</span>
					<small><?php echo esc_html( date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $erp7sync_log_ts ) ); ?></small>
				<?php else : ?>
					<?php echo esc_html( $log->log_time ); ?>
				<?php endif; ?>
			</td>
			<td><span class="sync-status sync-status-<?php echo esc_attr( $log->log_type ); ?>"><?php echo esc_html( ucfirst( $log->log_type ) ); ?></span></td>
			<td><span class="sync-type-badge sync-type-<?php echo esc_attr( $log->log_context ); ?>"><?php echo esc_html( $erp7sync_ctx_name ); ?></span></td>
			<td class="erp7sync-log-message">
				<?php echo esc_html( $erp7sync_message['text'] ); ?>
				<?php
				// A failure names the Odoo record that needs fixing; link straight
				// to it, so an admin is not searching Odoo by id for every row.
				$erp7sync_odoo_link = ( in_array( $log->log_type, array( 'failed', 'error', 'warning' ), true ) && function_exists( 'erp7sync_log_odoo_link' ) )
					? erp7sync_log_odoo_link( $log->log_message )
					: null;
				?>
				<?php if ( $erp7sync_odoo_link ) : ?>
					<a class="erp7sync-log-odoo-link" href="<?php echo esc_url( $erp7sync_odoo_link['url'] ); ?>" target="_blank" rel="noopener noreferrer">
						<?php echo esc_html( $erp7sync_odoo_link['label'] ); ?>
						<span class="dashicons dashicons-external" aria-hidden="true"></span>
						<span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
					</a>
				<?php endif; ?>
				<?php if ( $with_details && ! empty( $erp7sync_message['raw'] ) ) : ?>
					<details class="erp7sync-log-raw">
						<summary><?php esc_html_e( 'Technical details', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></summary>
						<code><?php echo esc_html( $erp7sync_message['raw'] ); ?></code>
					</details>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	private function render_health_overview( $connection_status = null ) {
		if ( ! is_array( $connection_status ) ) {
			$connection_status = ERP7Sync_Connection_Validator::get_connection_status();
		}
		$has_issues = ! $connection_status['is_valid'] || ! $connection_status['has_settings'];

		// One query answers both the "Log Entries" card and the recent activity
		// list — get_logs() returns the unfiltered total alongside the page.
		$erp7sync_logger    = new ERP7Sync_Logger();
		$erp7sync_recent    = $erp7sync_logger->get_logs( 1, 5 );
		$erp7sync_log_total = isset( $erp7sync_recent['total'] ) ? (int) $erp7sync_recent['total'] : 0;

		$erp7sync_cache_info = class_exists( 'ERP7Sync_Cache_Manager' )
			? ERP7Sync_Cache_Manager::get_cache_size_info()
			: array( 'total_types' => 0, 'total_items' => 0, 'available_types' => 0 );

		$erp7sync_last_sync = function_exists( 'erp7sync_get_last_sync_label' )
			? erp7sync_get_last_sync_label()
			: __( 'Unknown', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		?>
		<div class="wc-odoo-issues erp7sync-card erp7sync-card--single">
			<div class="erp7sync-card__header">
				<span class="dashicons dashicons-sos" aria-hidden="true"></span>
				<h2><?php esc_html_e( 'Connection status', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h2>
			</div>
			<p class="description"><?php esc_html_e( 'Automatic health checks for your Odoo connection and configuration.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>

			<?php if ( ! $has_issues ) : ?>
				<div class="wc-odoo-message wc-odoo-message--block success" role="status">
					<span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>
					<div>
						<strong><?php esc_html_e( 'All systems OK', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
						<p><?php esc_html_e( 'Your Odoo integration is configured properly and working correctly.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
					</div>
				</div>
				<p>
					<button type="button" class="button" id="erp7sync-health-test-connection" data-use-saved="1">
						<?php esc_html_e( 'Test Connection', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</button>
					<a href="<?php echo esc_url( erp7sync_admin_tab_url( 'health', 'logs' ) ); ?>" class="button">
						<?php esc_html_e( 'View Sync Logs', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</a>
				</p>
				<div id="connection-test-result" class="erp7sync-connection-panel__result" style="display:none;"></div>
			<?php else : ?>
				<?php if ( ! $connection_status['has_settings'] ) : ?>
					<div class="erp7sync-note">
						<strong class="erp7sync-note-label">
							<span class="dashicons dashicons-warning" aria-hidden="true"></span>
							<?php esc_html_e( 'Configuration Required', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</strong>
						<p><?php esc_html_e( 'API connection settings are not configured yet.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						<p>
							<strong><?php esc_html_e( 'Solution:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
							<?php esc_html_e( 'Open Settings → API Settings and enter your Odoo connection details.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</p>
						<p>
							<a href="<?php echo esc_url( erp7sync_admin_tab_url( 'settings', 'connection' ) ); ?>" class="button button-primary">
								<?php esc_html_e( 'Configure Now', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</a>
						</p>
					</div>
				<?php endif; ?>

				<?php if ( $connection_status['has_settings'] && ! $connection_status['is_valid'] ) : ?>
					<div class="erp7sync-note erp7sync-note--error">
						<strong class="erp7sync-note-label">
							<span class="dashicons dashicons-dismiss" aria-hidden="true"></span>
							<?php esc_html_e( 'Connection Failed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</strong>
						<p><?php esc_html_e( 'Unable to connect to Odoo. Please verify your connection settings.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						<p><strong><?php esc_html_e( 'Possible Solutions:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong></p>
						<ul class="erp7sync-issues-list">
							<li><?php esc_html_e( 'Verify your Odoo URL is correct and accessible', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></li>
							<li><?php esc_html_e( 'Check your username and password', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></li>
							<li><?php esc_html_e( 'Ensure the OdooConnector service is reachable', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></li>
							<li><?php esc_html_e( 'Check firewall and network connectivity', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></li>
						</ul>
						<p>
							<a href="<?php echo esc_url( erp7sync_admin_tab_url( 'settings', 'connection' ) ); ?>" class="button button-primary">
								<?php esc_html_e( 'Check Settings', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</a>
						</p>
					</div>
				<?php endif; ?>
			<?php endif; ?>
		</div>

		<div class="wc-odoo-stats-container wc-odoo-stats-container--3">
			<div class="wc-odoo-stat-card">
				<h3><?php echo esc_html( $erp7sync_last_sync ); ?></h3>
				<p><?php esc_html_e( 'Last sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
			</div>
			<div class="wc-odoo-stat-card">
				<h3><?php echo esc_html( number_format_i18n( $erp7sync_log_total ) ); ?></h3>
				<p><?php esc_html_e( 'Log entries', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
				<p class="erp7sync-stat-link">
					<a href="<?php echo esc_url( erp7sync_admin_tab_url( 'health', 'logs' ) ); ?>"><?php esc_html_e( 'View all', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></a>
				</p>
			</div>
			<div class="wc-odoo-stat-card">
				<h3>
					<?php
					printf(
						/* translators: %s: number of cached items. */
						esc_html( _n( '%s item', '%s items', (int) $erp7sync_cache_info['total_items'], 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ),
						esc_html( number_format_i18n( (int) $erp7sync_cache_info['total_items'] ) )
					);
					?>
				</h3>
				<p>
					<?php
					printf(
						/* translators: 1: number of cached data types, 2: total data types available. */
						esc_html__( 'Cached across %1$d of %2$d types', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						(int) $erp7sync_cache_info['total_types'],
						(int) $erp7sync_cache_info['available_types']
					);
					?>
				</p>
				<p class="erp7sync-stat-link">
					<a href="<?php echo esc_url( erp7sync_admin_tab_url( 'health', 'cache' ) ); ?>"><?php esc_html_e( 'Manage cache', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></a>
				</p>
			</div>
		</div>

		<?php $erp7sync_last_health = get_option( 'erp7sync_last_health_check', null ); ?>
		<div class="erp7sync-card erp7sync-card--single erp7sync-health-check">
			<div class="erp7sync-card__header">
				<h2><?php esc_html_e( 'Health check', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h2>
			</div>
			<p class="description"><?php esc_html_e( 'Checks everything a sync needs: this site\'s address and scheduler, the OdooConnector service, Odoo access and company, and whether results from Odoo can reach this site. Each problem comes with how to fix it.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
			<p>
				<button type="button" class="button button-primary" id="erp7sync-run-health-check"><?php esc_html_e( 'Run health check', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></button>
			</p>
			<div id="erp7sync-health-check-results" aria-live="polite">
				<?php
				if ( is_array( $erp7sync_last_health ) && class_exists( 'ERP7Sync_Health_Check' ) ) {
					echo ERP7Sync_Health_Check::render( $erp7sync_last_health ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render() escapes every value.
				}
				?>
			</div>
		</div>

		<div class="erp7sync-card erp7sync-card--single">
			<div class="erp7sync-card__header">
				<h2><?php esc_html_e( 'Recent activity', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h2>
				<a class="erp7sync-card__action" href="<?php echo esc_url( erp7sync_admin_tab_url( 'health', 'logs' ) ); ?>">
					<?php esc_html_e( 'View all logs', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
				</a>
			</div>
			<div class="wc-odoo-table-container">
				<table class="wp-list-table widefat fixed striped">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Time', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Type', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Context', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Message', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php if ( ! empty( $erp7sync_recent['logs'] ) ) : ?>
							<?php foreach ( $erp7sync_recent['logs'] as $erp7sync_row ) : ?>
								<?php $this->render_log_row( $erp7sync_row, false ); ?>
							<?php endforeach; ?>
						<?php else : ?>
							<tr>
								<td colspan="4" class="wc-odoo-empty-state"><?php esc_html_e( 'No activity logged yet.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></td>
							</tr>
						<?php endif; ?>
					</tbody>
				</table>
			</div>
		</div>
			<?php
	}

		/**
		 * Render Orders Tab.
		 */
	private function render_orders_tab() {
		if ( function_exists( 'erp7sync_render_quota_progress_note' ) ) {
			erp7sync_render_quota_progress_note( 'orders' );
		}
		// Handle form submission.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified below
		if ( isset( $_POST['submit'] ) && isset( $_POST['erp7sync_order_settings_nonce'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified below
			$nonce = isset( $_POST['erp7sync_order_settings_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['erp7sync_order_settings_nonce'] ) ) : '';
			if ( wp_verify_nonce( $nonce, 'erp7sync_order_settings' ) ) {

				// One switch, one meaning. "Export orders" on the card face is the
				// only control a merchant sees, so it now sets order_sync_enabled
				// too. Previously the two were separate and the second lived
				// collapsed inside "Show advanced mappings" — so a store could
				// show Export orders ON while every enqueue was refused, because
				// erp7sync_flow_enabled('order_export') needs both.
				$order_sync_enabled = isset( $_POST['erp7sync_order_wc_to_odoo_enabled'] ) ? 'yes' : 'no';
				$settings = array(
					'order_wc_to_odoo_enabled' => isset( $_POST['erp7sync_order_wc_to_odoo_enabled'] ) ? 'yes' : 'no',
					'order_odoo_to_wc_enabled' => isset( $_POST['erp7sync_order_odoo_to_wc_enabled'] ) ? 'yes' : 'no',
					'order_import_enabled' => isset( $_POST['erp7sync_order_import_enabled'] ) ? 'yes' : 'no',
					'order_import_frequency' => sanitize_text_field( wp_unslash( $_POST['erp7sync_order_import_frequency'] ?? 'hourly' ) ),
					'order_import_batch_size' => absint( wp_unslash( $_POST['erp7sync_order_import_batch_size'] ?? 50 ) ),
					'order_import_create_customer' => isset( $_POST['erp7sync_order_import_create_customer'] ) ? 'yes' : 'no',
					'order_export_on_checkout' => isset( $_POST['erp7sync_order_export_on_checkout'] ) ? 'yes' : 'no',
					'order_resend_fields_on_status' => isset( $_POST['erp7sync_order_resend_fields_on_status'] ) ? 'yes' : 'no',
					'order_export_cron_enabled' => isset( $_POST['erp7sync_order_export_cron_enabled'] ) ? 'yes' : 'no',
					'order_export_frequency' => in_array( sanitize_text_field( wp_unslash( $_POST['erp7sync_order_export_frequency'] ?? 'hourly' ) ), array( 'hourly', 'twicedaily', 'daily', 'weekly' ), true ) ? sanitize_text_field( wp_unslash( $_POST['erp7sync_order_export_frequency'] ?? 'hourly' ) ) : 'hourly',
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
					// The In Payment list no longer has its own inputs — the form posts a
					// single payment-status list. Clear the old key on save so the two
					// cannot drift apart; the merged list above is the one that counts.
					'order_invoice_in_payment_for_statuses' => array(),
					// Auto-Register Payment is gone from the UI: it did exactly what
					// ticking every status in the list above does, and the two could
					// contradict each other (auto on, no statuses ticked, everything
					// still paid). Anyone who had it on keeps the behaviour, expressed
					// as statuses they can now see and change.
					'order_auto_register_payment' => 'no',
					'order_refund_sync_enabled' => isset( $_POST['erp7sync_order_refund_sync_enabled'] ) ? 'yes' : 'no',
					'order_refund_auto_post' => isset( $_POST['erp7sync_order_refund_auto_post'] ) ? 'yes' : 'no',
					'order_refund_auto_reconcile' => isset( $_POST['erp7sync_order_refund_auto_reconcile'] ) ? 'yes' : 'no',
					'order_status_sync_enabled' => isset( $_POST['erp7sync_order_status_sync_enabled'] ) ? 'yes' : 'no',
					'order_status_sync_fulfillment' => isset( $_POST['erp7sync_order_status_sync_fulfillment'] ) ? 'yes' : 'no',
					'order_status_sync_cancel' => isset( $_POST['erp7sync_order_status_sync_cancel'] ) ? 'yes' : 'no',
					'order_status_sync_payment' => isset( $_POST['erp7sync_order_status_sync_payment'] ) ? 'yes' : 'no',
					'order_auto_validate' => isset( $_POST['erp7sync_order_auto_validate'] ) ? 'yes' : 'no',
					'order_auto_confirm_shipment' => isset( $_POST['erp7sync_order_auto_confirm_shipment'] ) ? 'yes' : 'no',
					'order_force_invoice_date_to_order_date' => isset( $_POST['erp7sync_order_force_invoice_date_to_order_date'] ) ? 'yes' : 'no',
					'order_invoice_my_account' => isset( $_POST['erp7sync_order_invoice_my_account'] ) ? 'yes' : 'no',
					'order_creation_state' => sanitize_text_field( wp_unslash( $_POST['erp7sync_order_creation_state'] ?? 'quotation' ) ),
					'order_export_start_date' => $this->sanitize_date( wp_unslash( $_POST['erp7sync_order_export_start_date'] ?? '' ) ),
					'order_export_end_date' => $this->sanitize_date( wp_unslash( $_POST['erp7sync_order_export_end_date'] ?? '' ) ),
					'order_import_start_date' => $this->sanitize_date( wp_unslash( $_POST['erp7sync_order_import_start_date'] ?? '' ) ),
					'order_import_end_date' => $this->sanitize_date( wp_unslash( $_POST['erp7sync_order_import_end_date'] ?? '' ) ),
					'order_sync_tax_included' => isset( $_POST['erp7sync_order_sync_tax_included'] ) ? 'yes' : 'no',
					'order_sync_payment_method_as_line' => isset( $_POST['erp7sync_order_sync_payment_method_as_line'] ) ? 'yes' : 'no',
					'order_export_fees' => isset( $_POST['erp7sync_order_export_fees'] ) ? 'yes' : 'no',
					'order_default_discount_product' => sanitize_text_field( wp_unslash( $_POST['erp7sync_order_default_discount_product'] ?? '' ) ),
					'order_map_discount_to_product_line' => isset( $_POST['erp7sync_order_map_discount_to_product_line'] ) ? 'yes' : 'no',
					'order_line_tax_from_wc' => isset( $_POST['erp7sync_order_line_tax_from_wc'] ) ? 'yes' : 'no',
					'order_default_shipping_product' => sanitize_text_field( wp_unslash( $_POST['erp7sync_order_default_shipping_product'] ?? '' ) ),
					'order_map_to_single_customer' => isset( $_POST['erp7sync_order_map_to_single_customer'] ) ? 'yes' : 'no',
					'order_single_customer_type' => sanitize_text_field( wp_unslash( $_POST['erp7sync_order_single_customer_type'] ?? 'guest_only' ) ),
					'order_single_customer_email' => sanitize_email( wp_unslash( $_POST['erp7sync_order_single_customer_email'] ?? '' ) ),
					'order_map_customer_by_tag' => isset( $_POST['erp7sync_order_map_customer_by_tag'] ) ? 'yes' : 'no',
					'order_tag_customer_mappings' => isset( $_POST['erp7sync_order_tag_customer_mappings'] ) && is_array( $_POST['erp7sync_order_tag_customer_mappings'] ) ? $this->sanitize_tag_customer_mappings( wp_unslash( $_POST['erp7sync_order_tag_customer_mappings'] ) ) : array(), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized via sanitize_tag_customer_mappings().
					'order_sales_team' => sanitize_text_field( wp_unslash( $_POST['erp7sync_order_sales_team'] ?? '' ) ),
					'order_ship_warehouse' => (string) absint( wp_unslash( $_POST['erp7sync_order_ship_warehouse'] ?? 0 ) ) === '0' ? '' : (string) absint( wp_unslash( $_POST['erp7sync_order_ship_warehouse'] ?? 0 ) ),
					'order_shipping_carrier_map' => erp7sync_sanitize_shipping_carrier_map( isset( $_POST['erp7sync_order_shipping_carrier_map'] ) ? wp_unslash( $_POST['erp7sync_order_shipping_carrier_map'] ) : array() ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by erp7sync_sanitize_shipping_carrier_map().

					'order_tracking_sync' => isset( $_POST['erp7sync_order_tracking_sync'] ) ? 'yes' : 'no',
					'order_tracking_note_line' => isset( $_POST['erp7sync_order_tracking_note_line'] ) ? 'yes' : 'no',
					'order_tracking_validate' => isset( $_POST['erp7sync_order_tracking_validate'] ) ? 'yes' : 'no',
					'order_shipment_import' => isset( $_POST['erp7sync_order_shipment_import'] ) ? 'yes' : 'no',
					'order_shipment_complete' => isset( $_POST['erp7sync_order_shipment_complete'] ) ? 'yes' : 'no',
					'order_tracking_source' => class_exists( 'ERP7Sync_Shipment_Tracking' ) && array_key_exists( sanitize_key( wp_unslash( $_POST['erp7sync_order_tracking_source'] ?? 'auto' ) ), ERP7Sync_Shipment_Tracking::sources() ) ? sanitize_key( wp_unslash( $_POST['erp7sync_order_tracking_source'] ) ) : 'auto',
					'order_tracking_meta_keys' => implode( ', ', array_filter( array_map( static function ( $key ) {
						$key = trim( $key );
						return 1 === preg_match( '/^[A-Za-z0-9_\-]{1,100}$/', $key ) ? $key : '';
					}, explode( ',', sanitize_text_field( wp_unslash( $_POST['erp7sync_order_tracking_meta_keys'] ?? '' ) ) ) ) ) ),
					'order_status_mapping' => isset( $_POST['erp7sync_order_status_mapping'] ) && is_array( $_POST['erp7sync_order_status_mapping'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['erp7sync_order_status_mapping'] ) ) : array(),
				);

				// Only when the field was on the page. It is hidden by default (see the
				// erp7sync_show_order_default_warehouse filter), and a missing key is left
				// as stored by save_unified_settings(), so a save never blanks it.
				if ( isset( $_POST['erp7sync_order_default_warehouse'] ) ) {
					$settings['order_default_warehouse'] = sanitize_text_field( wp_unslash( $_POST['erp7sync_order_default_warehouse'] ) );
				}

				// The tax mapping table is only drawn when WooCommerce has tax rates;
				// without it on the page the saved mapping is left alone.
				if ( isset( $_POST['erp7sync_order_tax_rate_map'] ) && is_array( $_POST['erp7sync_order_tax_rate_map'] ) ) {
					$erp7sync_tax_map = array();
					foreach ( wp_unslash( $_POST['erp7sync_order_tax_rate_map'] ) as $erp7sync_rate_id => $erp7sync_tax_id ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each key and value is passed through absint().
						if ( absint( $erp7sync_rate_id ) && absint( $erp7sync_tax_id ) ) {
							$erp7sync_tax_map[ absint( $erp7sync_rate_id ) ] = absint( $erp7sync_tax_id );
						}
					}
					$settings['order_tax_rate_map'] = $erp7sync_tax_map;
				}

				$this->save_unified_settings( $settings );

				// Its own option rather than a key in the blob, because that is
				// where the cron and the legacy Import screen already read it
				// from. Saved here so the switch works from the tab the button
				// is on.
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by the caller.
				update_option( 'erp7sync_import_refunds', isset( $_POST['erp7sync_import_refunds_toggle'] ) ? 1 : 0, false );

				// Checkout export statuses: standalone option consumed only by the
				// checkout-hook path in ERP7Sync_Order_Sync. Whitelisted against real
				// WC statuses; empty selection falls back to the default.
				$erp7sync_valid_status_slugs = array_map(
					static function ( $erp7sync_wc_status_key ) {
						return str_replace( 'wc-', '', $erp7sync_wc_status_key );
					},
					array_keys( wc_get_order_statuses() )
				);
				$erp7sync_posted_checkout_statuses = isset( $_POST['erp7sync_checkout_export_statuses'] ) && is_array( $_POST['erp7sync_checkout_export_statuses'] )
					? array_values( array_intersect( array_map( 'sanitize_key', wp_unslash( $_POST['erp7sync_checkout_export_statuses'] ) ), $erp7sync_valid_status_slugs ) )
					: array();
				if ( empty( $erp7sync_posted_checkout_statuses ) ) {
					$erp7sync_posted_checkout_statuses = array( 'processing', 'completed' );
				}
				update_option( 'erp7sync_checkout_export_statuses', $erp7sync_posted_checkout_statuses );

				// The general export list, same whitelist. Unlike the checkout list
				// an empty selection is honoured rather than reset to the default:
				// "export nothing on a status change" is a real choice, and silently
				// restoring processing + completed is how an admin ends up with
				// orders in Odoo they thought they had switched off.
				$erp7sync_posted_export_statuses = isset( $_POST['erp7sync_export_order_status'] ) && is_array( $_POST['erp7sync_export_order_status'] )
					? array_values( array_intersect( array_map( 'sanitize_key', wp_unslash( $_POST['erp7sync_export_order_status'] ) ), $erp7sync_valid_status_slugs ) )
					: array();
				update_option( 'erp7sync_export_order_status', $erp7sync_posted_export_statuses );

				// Log settings change.
				$logger = new ERP7Sync_Logger();
				$logger->info( erp7sync_log_text( 'Order settings saved successfully' ), 'order' );

				// Reschedule order import cron if master (Odoo → WC) and order import are enabled
				$odoo_to_wc = ( $settings['order_odoo_to_wc_enabled'] ?? 'no' ) === 'yes';
				if ( $odoo_to_wc && isset( $settings['order_import_enabled'] ) && 'yes' === $settings['order_import_enabled'] ) {
					wp_clear_scheduled_hook( 'erp7sync_import_orders' );
					$cron = new ERP7Sync_Cron();
					$cron->schedule_events();
					$logger->info( sprintf( erp7sync_log_text( 'Order import cron rescheduled with frequency: %s' ), $settings['order_import_frequency'] ?? 'hourly' ), 'order' );
				} else {
					wp_clear_scheduled_hook( 'erp7sync_import_orders' );
				}

				// Reschedule crons (includes queue cleanup)
				$cron = new ERP7Sync_Cron();
				$cron->schedule_events();

				// Scheduled Export: reschedule the export sweep per the user's settings.
				// (Previously this unconditionally cleared the hook, which silently
				// killed scheduled exports after any Orders-tab save.)
				wp_clear_scheduled_hook( 'erp7sync_sync_orders' );
				$erp7sync_export_cron_on = ( $settings['order_export_cron_enabled'] ?? 'no' ) === 'yes'
					&& ( $settings['order_wc_to_odoo_enabled'] ?? 'no' ) === 'yes';
				if ( $erp7sync_export_cron_on ) {
					wp_schedule_event( erp7sync_next_schedule_start( $settings['order_export_frequency'] ?? 'hourly' ), $settings['order_export_frequency'] ?? 'hourly', 'erp7sync_sync_orders' );
					$logger->info( sprintf( erp7sync_log_text( 'Scheduled order export enabled (frequency: %s)' ), $settings['order_export_frequency'] ?? 'hourly' ), 'order' );
				} else {
					$logger->info( erp7sync_log_text( 'Scheduled order export disabled' ), 'order' );
				}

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
		$order_wc_to_odoo_enabled = ( $unified_settings['order_wc_to_odoo_enabled'] ?? 'no' ) === 'yes';
		$order_odoo_to_wc_enabled = ( $unified_settings['order_odoo_to_wc_enabled'] ?? 'no' ) === 'yes';
		$order_import_enabled = ( $unified_settings['order_import_enabled'] ?? 'no' ) === 'yes';
		$order_import_frequency = $unified_settings['order_import_frequency'] ?? 'hourly';
		$order_import_batch_size = absint( $unified_settings['order_import_batch_size'] ?? 50 );
		$order_import_create_customer = ( $unified_settings['order_import_create_customer'] ?? 'no' ) === 'yes';
		$order_export_cron_enabled = ( $unified_settings['order_export_cron_enabled'] ?? 'no' ) === 'yes';
		$order_export_frequency = function_exists( 'erp7sync_normalize_order_export_frequency' )
			? erp7sync_normalize_order_export_frequency( $unified_settings['order_export_frequency'] ?? 'hourly' )
			: ( $unified_settings['order_export_frequency'] ?? 'hourly' );
		$export_on_checkout = ( $unified_settings['order_export_on_checkout'] ?? 'no' ) === 'yes';
		$resend_fields_on_status = ( $unified_settings['order_resend_fields_on_status'] ?? 'no' ) === 'yes';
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
		$order_force_invoice_date_to_order_date = ( $unified_settings['order_force_invoice_date_to_order_date'] ?? 'no' ) === 'yes';
		$order_invoice_my_account = ( $unified_settings['order_invoice_my_account'] ?? 'no' ) === 'yes';
		// Statuses worth offering. Invoicing a cancelled, failed, refunded or
		// draft order is a mistake in every store we have seen, and listing them
		// invites the tick. Filterable for the store that disagrees.
		$erp7sync_invoiceable_statuses = apply_filters(
			'erp7sync_invoiceable_order_statuses',
			array_intersect_key(
				wc_get_order_statuses(),
				array_flip( array( 'wc-pending', 'wc-processing', 'wc-on-hold', 'wc-completed' ) )
			)
		);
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

		// Auto-Register Payment used to mean "pay every invoice, whatever the
		// status". The control is gone; a store that had it on sees every offered
		// status ticked instead — same behaviour, now visible and editable.
		//
		// This must run AFTER the back-compat block above, which re-reads the
		// status lists straight from the settings and would otherwise undo it.
		if ( $order_auto_register_payment ) {
			$order_mark_invoice_paid = true;
			$order_invoice_paid_for_statuses = array_keys( $erp7sync_invoiceable_statuses );
		}

		$order_refund_sync_enabled = ( $unified_settings['order_refund_sync_enabled'] ?? 'no' ) === 'yes';
		$order_refund_auto_post = ( $unified_settings['order_refund_auto_post'] ?? 'yes' ) === 'yes';
		$order_refund_auto_reconcile = ( $unified_settings['order_refund_auto_reconcile'] ?? 'yes' ) === 'yes';
		$order_status_sync_enabled = ( $unified_settings['order_status_sync_enabled'] ?? 'no' ) === 'yes';
		$order_status_sync_fulfillment = ( $unified_settings['order_status_sync_fulfillment'] ?? 'no' ) === 'yes';
		$order_status_sync_cancel = ( $unified_settings['order_status_sync_cancel'] ?? 'no' ) === 'yes';
		$order_status_sync_payment = ( $unified_settings['order_status_sync_payment'] ?? 'no' ) === 'yes';
		$order_auto_validate = ( $unified_settings['order_auto_validate'] ?? 'no' ) === 'yes';
		$order_auto_confirm_shipment = ( $unified_settings['order_auto_confirm_shipment'] ?? 'no' ) === 'yes';
		$order_creation_state = $unified_settings['order_creation_state'] ?? 'quotation';
		// Read through the migration, so a store upgrading mid-session sees its
		// existing window on both cards rather than two empty pairs.
		if ( function_exists( 'erp7sync_migrate_order_date_window' ) ) {
			erp7sync_migrate_order_date_window();
			$unified_settings = get_option( 'erp7sync_integration_settings', $unified_settings );
		}
		$order_export_start_date = (string) ( $unified_settings['order_export_start_date'] ?? '' );
		$order_export_end_date   = (string) ( $unified_settings['order_export_end_date'] ?? '' );
		$order_import_start_date = (string) ( $unified_settings['order_import_start_date'] ?? '' );
		$order_import_end_date   = (string) ( $unified_settings['order_import_end_date'] ?? '' );
		$order_sync_tax_included = ( $unified_settings['order_sync_tax_included'] ?? 'no' ) === 'yes';
		$order_sync_payment_method_as_line = ( $unified_settings['order_sync_payment_method_as_line'] ?? 'no' ) === 'yes';
		$order_export_fees = ( $unified_settings['order_export_fees'] ?? 'yes' ) === 'yes';
		$order_default_discount_product = $unified_settings['order_default_discount_product'] ?? '';
		$order_map_discount_to_product_line = ( $unified_settings['order_map_discount_to_product_line'] ?? 'no' ) === 'yes';
		$order_line_tax_from_wc             = ( $unified_settings['order_line_tax_from_wc'] ?? 'no' ) === 'yes';
		$order_tax_rate_map                 = function_exists( 'erp7sync_tax_rate_map' ) ? erp7sync_tax_rate_map() : array();
		$order_wc_tax_rates                 = $this->get_wc_tax_rates_for_mapping();
		$order_odoo_tax_company             = absint( $unified_settings['company'] ?? 0 );
		$order_odoo_tax_options             = $order_odoo_tax_company ? $this->get_cached_tax_options( $order_odoo_tax_company, 'sale' ) : array();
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
		$order_ship_warehouse = (string) ( $unified_settings['order_ship_warehouse'] ?? '' );
		$order_tracking_sync      = 'yes' === ( $unified_settings['order_tracking_sync'] ?? 'no' );
		$order_tracking_source    = $unified_settings['order_tracking_source'] ?? 'auto';
		$order_tracking_meta_keys = $unified_settings['order_tracking_meta_keys'] ?? '';
		$order_tracking_note_line = 'yes' === ( $unified_settings['order_tracking_note_line'] ?? 'no' );
		$order_tracking_validate  = 'yes' === ( $unified_settings['order_tracking_validate'] ?? 'no' );
		$order_shipment_import    = 'yes' === ( $unified_settings['order_shipment_import'] ?? 'no' );
		$order_shipment_complete  = 'yes' === ( $unified_settings['order_shipment_complete'] ?? 'yes' );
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
		$sales_team_options = $this->get_cached_sales_team_options( $selected_company );
		$shipping_carrier_map     = erp7sync_sanitize_shipping_carrier_map( $unified_settings['order_shipping_carrier_map'] ?? array() );
		$shipping_method_choices  = erp7sync_shipping_method_choices();
		$shipping_carrier_options = empty( $shipping_method_choices ) ? array() : $this->get_cached_shipping_carrier_options( $selected_company );

		// Get progress.
		$is_running = erp7sync_order_export_running();
		// Rows still going out mean the run is going out, whatever the flag says:
		// the flag has proven easy to lose, and the Stop button hung on it.
		if ( ! $is_running && function_exists( 'erp7sync_queue_outstanding' ) && erp7sync_queue_outstanding( ERP7Sync_Api_Queue::TYPE_ORDER_EXPORT ) > 0 ) {
			$is_running = true;
		}
		$total = (int) get_option( 'erp7sync_order_export_count', 0 );
		$remaining = (int) get_option( 'erp7sync_order_export_remaining', 0 );
		$completed = $total - $remaining;
		// The counters above are written by the callbacks and lag behind the
		// queue. The widget reads the queue, so the page opened saying "5 / 3942
		// (0%)" beside a widget already showing 59 done. One source for both.
		if ( function_exists( 'erp7sync_get_active_syncs' ) ) {
			foreach ( erp7sync_get_active_syncs() as $erp7sync_run ) {
				if ( in_array( 'order_export', isset( $erp7sync_run['keys'] ) ? (array) $erp7sync_run['keys'] : array(), true ) ) {
					$total     = (int) $erp7sync_run['total'];
					$completed = (int) $erp7sync_run['completed'];
					$remaining = (int) $erp7sync_run['remaining'];
					break;
				}
			}
		}
		$progress = $total > 0 ? round( ( $completed / $total ) * 100 ) : 0;
		$last_sync = get_option( 'erp7sync_order_export_completed_at', '' );
		
		// If export is marked running but nothing remains, consider it completed.
		if ( $is_running && $total > 0 && $remaining <= 0 ) {
			erp7sync_set_order_export_running( false );
			if ( empty( $last_sync ) ) {
				update_option( 'erp7sync_order_export_completed_at', current_time( 'mysql' ) );
			}
			$is_running = false;
		}
		
		// Clear export status if it's been completed for more than 5 minutes (to avoid stale progress display)
		if ( ! $is_running && $last_sync ) {
			$last_sync_time = strtotime( $last_sync );
			$current_time = current_time( 'timestamp' );
			// Only when the queue agrees the run is over. Clearing on the clock
			// alone wiped a live run's numbers: the panel read "0 / 0 (0%)" while
			// 124 orders were still going out.
			$erp7sync_export_left = function_exists( 'erp7sync_queue_outstanding' ) ? erp7sync_queue_outstanding( ERP7Sync_Api_Queue::TYPE_ORDER_EXPORT ) : 0;
			if ( ( $current_time - $last_sync_time ) > 300 && 0 === $erp7sync_export_left ) {
				// Clear stale export status
				delete_option( 'erp7sync_order_export_count' );
				delete_option( 'erp7sync_order_export_remaining' );
				$total = 0;
				$completed = 0;
				$progress = 0;
			}
		}

		// Manual order import running state (keep Stop visible after refresh).
		$order_import_is_running = (bool) get_option( 'erp7sync_order_import_running', false );
		$order_import_remaining  = (int) get_option( 'erp7sync_order_import_remaining', 0 );
		$order_import_total      = (int) get_option( 'erp7sync_order_import_count', 0 );
		$order_import_queue_active = false;
		if ( class_exists( 'ERP7Sync_Api_Queue' ) ) {
			$order_import_api_queue = new ERP7Sync_Api_Queue();
			// Pending BY STATUS, not count_pending(): the latter only sees rows
			// available right now, so a run whose rows are all in retry backoff
			// reads as inactive and the flag below is cleared mid-run.
			$order_import_queue_active = (
				$order_import_api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT, ERP7Sync_Api_Queue::STATUS_PENDING ) > 0
				|| $order_import_api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT, ERP7Sync_Api_Queue::STATUS_AWAITING_WEBHOOK ) > 0
				|| $order_import_api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT, ERP7Sync_Api_Queue::STATUS_PROCESSING ) > 0
				|| $order_import_api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT, ERP7Sync_Api_Queue::STATUS_WEBHOOK_RECEIVED ) > 0
			);
		}
		if ( $order_import_is_running && ! $order_import_queue_active && $order_import_remaining <= 0 ) {
			update_option( 'erp7sync_order_import_running', false );
			$order_import_is_running = false;
		} elseif ( ! $order_import_is_running && $order_import_queue_active ) {
			$order_import_is_running = true;
		}

		// Queue Management: hidden — export progress is already surfaced by the progress bar above.
		$queue_management_section_enabled = false;
		$queue_management_visible = $queue_management_section_enabled && ( $is_running || ( class_exists( 'ERP7Sync_Queue' ) && ERP7Sync_Queue::size( 'orders' ) > 0 ) );

		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=wc-odoo-settings&tab=orders' ) ); ?>">
		<?php wp_nonce_field( 'erp7sync_order_settings', 'erp7sync_order_settings_nonce' ); ?>
			
			<!-- Queue Management Section (auto-shown while the orders queue/export has activity) -->
			<div id="wc-odoo-queue-management-wrap" data-queue-section-enabled="<?php echo $queue_management_section_enabled ? '1' : '0'; ?>" style="<?php echo $queue_management_visible ? '' : 'display: none;'; ?>">
			<div class="wc-odoo-dashboard-section">
				<div class="erp7sync-card__header">
					<span class="dashicons dashicons-list-view" aria-hidden="true"></span>
					<h2><?php esc_html_e( 'Queue Management', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h2>
				</div>
				<p class="erp7sync-muted"><?php esc_html_e( 'Manage and monitor the queue system. Process jobs manually or view batch progress.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>

				<div class="erp7sync-flex-row">
					<button type="button" id="wc-odoo-run-queue-now-btn" class="button button-primary">
						<span class="dashicons dashicons-controls-play" aria-hidden="true"></span>
						<?php esc_html_e( 'Run Queue Now', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</button>
					<button type="button" id="wc-odoo-clear-all-queues-btn" class="button erp7sync-button-danger">
						<span class="dashicons dashicons-dismiss" aria-hidden="true"></span>
						<?php esc_html_e( 'Clear All Queues', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</button>
				</div>

				<div id="wc-odoo-queue-status" class="erp7sync-subpanel" style="display: none;">
					<p id="wc-odoo-queue-status-message"></p>
				</div>

				<!-- Unified Queue Monitoring (Orders tab: only orders queue; product import is not shown here) -->
				<div id="wc-odoo-unified-queue-monitor" data-queue-filter="orders" class="erp7sync-subpanel">
					<h3><?php esc_html_e( 'Queue Status & Batch Progress', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h3>

					<!-- Process ID -->
					<div id="wc-odoo-queue-process-id" class="erp7sync-choice-tile" style="display: none;">
						<strong class="erp7sync-muted"><?php esc_html_e( 'Process ID', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>:</strong>
						<span id="wc-odoo-process-id-value" class="erp7sync-code" title="<?php esc_attr_e( 'Click to copy', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>"></span>
						<button type="button" class="button button-small" id="wc-odoo-copy-process-id"><?php esc_html_e( 'Copy', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></button>
					</div>

					<!-- Summary Metrics -->
					<div id="wc-odoo-queue-summary">
						<div class="wc-odoo-stats-container">
							<div class="wc-odoo-stat-card">
								<h3 id="wc-odoo-queue-pending">0</h3>
								<p><?php esc_html_e( 'Pending Jobs', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
							</div>
							<div class="wc-odoo-stat-card">
								<h3 id="wc-odoo-queue-active-batches">0</h3>
								<p><?php esc_html_e( 'Active Batches', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
							</div>
							<div class="wc-odoo-stat-card">
								<h3 id="wc-odoo-queue-completed">0</h3>
								<p><?php esc_html_e( 'Completed Jobs', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
							</div>
							<div class="wc-odoo-stat-card">
								<h3 id="wc-odoo-queue-failed">0</h3>
								<p><?php esc_html_e( 'Failed Jobs', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
							</div>
						</div>

						<!-- Overall Progress Bar -->
						<div id="wc-odoo-overall-progress" class="erp7sync-choice-tile" style="display: none;">
							<div class="erp7sync-progress-fluid">
								<div class="erp7sync-flex-row">
									<strong class="erp7sync-muted"><?php esc_html_e( 'Overall Progress', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
									<span id="wc-odoo-overall-progress-text">0%</span>
								</div>
								<div class="wc-odoo-progress-bar erp7sync-progress-fluid">
									<div id="wc-odoo-overall-progress-bar" class="wc-odoo-progress-fill" style="width: 0%;">
										<span id="wc-odoo-overall-progress-inner-text" class="erp7sync-progress-inner"></span>
									</div>
								</div>
								<div id="wc-odoo-overall-progress-details" class="wc-odoo-progress-text">
									<span id="wc-odoo-overall-progress-completed">0</span> / <span id="wc-odoo-overall-progress-total">0</span> <?php esc_html_e( 'jobs processed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
								</div>
							</div>
						</div>
					</div>

					<!-- Batch Progress Table -->
					<div>
						<h4><?php esc_html_e( 'Batch Details', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h4>
						<div class="wc-odoo-table-container erp7sync-table-scroll">
							<table class="wp-list-table widefat fixed striped" id="wc-odoo-batches-table">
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
										<td colspan="9">
											<div class="wc-odoo-empty-state">
												<span class="spinner is-active"></span>
												<p><?php esc_html_e( 'Loading batch data...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
											</div>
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
			<div class="erp7sync-two-col">

				<!-- Left Column: WooCommerce → Odoo (Export) -->
				<div class="erp7sync-card erp7sync-card--export">
					<?php
					// The card title names the job ("Export orders") with the
					// direction as a subtitle, so the two cards are told apart by
					// what they do rather than by an arrow the eye has to parse.
					// The master switch moves onto the title line: it governs the
					// whole card, so it belongs at the top of it rather than as the
					// first of several identical-looking rows.
					?>
					<div class="erp7sync-card__header erp7sync-card__header--direction">
						<div class="erp7sync-card__heading">
							<h2><?php esc_html_e( 'Export orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h2>
							<span class="erp7sync-card__direction"><?php esc_html_e( 'WooCommerce → Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
						</div>
						<label class="erp7sync-row-switch" title="<?php esc_attr_e( 'Master switch: allow order export and sync from WooCommerce to Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>">
							<input type="checkbox" id="erp7sync_order_wc_to_odoo_enabled" name="erp7sync_order_wc_to_odoo_enabled" value="1" <?php checked( $order_wc_to_odoo_enabled ); ?>>
							<span class="screen-reader-text"><?php esc_html_e( 'Enable order export from WooCommerce to Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
						</label>
					</div>
					<div id="wc-odoo-wc-to-odoo-content" class="wc-odoo-wc-to-odoo-content<?php echo $order_wc_to_odoo_enabled ? '' : ' erp7sync-disabled'; ?>">

				<!-- Manual Export Button -->
				<div class="erp7sync-subpanel erp7sync-subpanel--export">
					<?php
					// The manual run sits in a footer row rather than under its own
					// heading: it is one action, and a heading plus a paragraph gave
					// it more weight on the page than the settings it belongs to.
					// The note carries what the heading used to say.
					?>
					<div class="erp7sync-manual-row">
						<span class="erp7sync-manual-row__note"><?php esc_html_e( 'Manual: process all unsynced orders now', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
						<span class="erp7sync-manual-row__actions">
							<?php
							// The marker and the idle label are what let the global
							// sync widget hand this button back when the run ends.
							// Without them a page opened mid-run kept a disabled
							// button reading "Export Running..." until a reload,
							// because the widget only ever re-enables what it
							// disabled itself.
							?>
							<button type="button" id="wc-odoo-export-orders-btn" class="button erp7sync-sync-btn button-primary" data-erp7sync-idle-label="<?php esc_attr_e( 'Start Export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>" <?php echo $is_running ? 'disabled data-erp7sync-lock="1"' : ''; ?>>
								<span class="dashicons dashicons-upload" aria-hidden="true"></span>
								<?php echo $is_running ? esc_html__( 'Export Running...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) : esc_html__( 'Start Export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</button>
							<button type="button" id="wc-odoo-stop-order-export-btn" class="button erp7sync-sync-btn erp7sync-button-danger" style="<?php echo $is_running ? '' : 'display: none;'; ?>">
								<span class="dashicons dashicons-dismiss" aria-hidden="true"></span>
								<?php esc_html_e( 'Stop Export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</button>
						</span>
					</div>

					<div id="wc-odoo-order-export-progress" class="erp7sync-progress-panel" style="<?php echo $is_running ? '' : 'display: none;'; ?>">
						<h3><?php esc_html_e( 'Export Progress', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h3>
						<div class="wc-odoo-progress-bar erp7sync-progress-fluid">
							<div id="wc-odoo-order-export-progress-fill" class="wc-odoo-progress-fill" style="width: <?php echo esc_attr( $progress ); ?>%;"></div>
						</div>
						<p>
							<strong><?php esc_html_e( 'Status:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
							<span id="wc-odoo-order-export-status">
								<?php echo $is_running ? esc_html__( 'Running', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) : esc_html__( 'Completed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</span>
						</p>
						<p id="wc-odoo-order-export-progress-line">
							<strong><?php esc_html_e( 'Progress:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
							<span id="wc-odoo-order-export-count"><?php echo esc_html( $completed ); ?></span> /
							<span id="wc-odoo-order-export-total"><?php echo esc_html( $total ); ?></span>
							(<span id="wc-odoo-order-export-percent"><?php echo esc_html( $progress ); ?></span>%)
						</p>
						<div id="wc-odoo-order-export-log" class="erp7sync-log-console" role="log" aria-live="polite" hidden></div>
						<?php
						$erp7sync_oe_quota_skipped = (int) get_option( 'erp7sync_order_export_quota_skipped', 0 );
						$erp7sync_oe_batch_total   = (int) get_option( 'erp7sync_order_export_batch_total', 0 );
						if ( $erp7sync_oe_quota_skipped > 0 ) :
							?>
							<div class="erp7sync-quota-note">
								<span class="dashicons dashicons-info-outline" aria-hidden="true"></span>
								<span>
									<?php
									printf(
										/* translators: 1: syncing count, 2: total found, 3: skipped count */
										esc_html__( 'Syncing %1$d of %2$d — free plan limit; %3$d skipped until upgrade or monthly reset.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
										(int) $total,
										$erp7sync_oe_batch_total,
										$erp7sync_oe_quota_skipped
									);
									?>
								</span>
							</div>
						<?php endif; ?>
						<?php if ( $last_sync ) : ?>
						<p>
							<strong><?php esc_html_e( 'Last Completed:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
							<?php echo esc_html( $last_sync ); ?>
						</p>
						<?php endif; ?>
					</div>
				</div>

				<!-- Export Settings -->
				<?php
				// Flattened out of a "Basics" accordion into plain rows: with only
				// three of them, the accordion hid the card's main settings behind
				// a click while adding a heading that said nothing the rows did not.
				// Settings that genuinely are secondary keep their disclosures below.
				?>
				<div class="erp7sync-setting-row">
					<div class="erp7sync-setting-row__text">
						<span class="erp7sync-setting-row__label"><?php esc_html_e( 'Real-time export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
						<span class="erp7sync-setting-row__desc"><?php esc_html_e( 'Send orders to Odoo at checkout', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
					</div>
					<div class="erp7sync-setting-row__control">
						<label class="erp7sync-row-switch" title="<?php esc_attr_e( 'Automatically export orders to Odoo when customers complete checkout', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>">
							<input type="checkbox" id="erp7sync_order_export_on_checkout" name="erp7sync_order_export_on_checkout" value="1" <?php checked( $export_on_checkout ); ?>>
							<span class="screen-reader-text"><?php esc_html_e( 'Export orders to Odoo at checkout', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
						</label>
					</div>
				</div>
				<div id="erp7sync_checkout_statuses_row" class="erp7sync-setting-row__nested" <?php echo $export_on_checkout ? '' : 'style="display: none;"'; ?>>
					<table class="form-table">
						<tr>
							<th scope="row">
								<?php esc_html_e( 'Checkout Export Statuses', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</th>
							<td>
							<?php
							$erp7sync_checkout_statuses = get_option( 'erp7sync_checkout_export_statuses', array( 'processing', 'completed' ) );
							if ( ! is_array( $erp7sync_checkout_statuses ) ) {
								$erp7sync_checkout_statuses = array( 'processing', 'completed' );
							}
							?>
							<fieldset id="erp7sync_checkout_export_statuses" class="erp7sync-status-checkbox-box">
								<?php foreach ( wc_get_order_statuses() as $erp7sync_status_key => $erp7sync_status_label ) : ?>
									<?php $erp7sync_status_slug = str_replace( 'wc-', '', $erp7sync_status_key ); ?>
									<label class="erp7sync-check-label">
										<input type="checkbox" name="erp7sync_checkout_export_statuses[]" value="<?php echo esc_attr( $erp7sync_status_slug ); ?>" <?php checked( in_array( $erp7sync_status_slug, $erp7sync_checkout_statuses, true ) ); ?>>
										<?php echo esc_html( $erp7sync_status_label ); ?>
									</label>
								<?php endforeach; ?>
							</fieldset>
							<p class="description"><?php esc_html_e( 'Applies to "Export on Checkout" only: a new order is exported at checkout when it lands in one of these statuses. The status depends on the payment method — e.g. Processing for paid orders, On hold for bank transfer or COD.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
				</table>
			</div>

			<?php
			// The OTHER status list, and the one that was invisible.
			//
			// Checkout Export Statuses above governs one route: the hook that fires
			// as an order is placed. Every other route into Odoo — a later status
			// change, the scheduled export, the Export Orders button — reads
			// erp7sync_export_order_status, which defaults to processing +
			// completed and had no field on this page. Its only UI lived on
			// render_export_tab(), reachable at ?tab=export and absent from the
			// navigation, so an admin who restricted the visible list still had
			// in-progress orders arriving in Odoo by a door they could not see.
			//
			// Deliberately NOT inside erp7sync_checkout_statuses_row: that block
			// hides when export-on-checkout is off, and this list still applies.
			$erp7sync_export_statuses = get_option( 'erp7sync_export_order_status', array( 'processing', 'completed' ) );
			if ( ! is_array( $erp7sync_export_statuses ) ) {
				$erp7sync_export_statuses = array( 'processing', 'completed' );
			}
			?>
			<div class="erp7sync-setting-row erp7sync-setting-row--stacked">
				<div class="erp7sync-setting-row__text">
					<span class="erp7sync-setting-row__label"><?php esc_html_e( 'Export order statuses', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
					<span class="erp7sync-setting-row__desc"><?php esc_html_e( 'An order is sent to Odoo when it has one of these statuses. This covers every route after checkout — a later status change, the scheduled export, and the Export Orders button.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
				</div>
				<div class="erp7sync-setting-row__control">
					<fieldset id="erp7sync_export_order_status_box" class="erp7sync-status-checkbox-box">
						<?php foreach ( wc_get_order_statuses() as $erp7sync_status_key => $erp7sync_status_label ) : ?>
							<?php $erp7sync_status_slug = str_replace( 'wc-', '', $erp7sync_status_key ); ?>
							<label class="erp7sync-check-label">
								<input type="checkbox" name="erp7sync_export_order_status[]" value="<?php echo esc_attr( $erp7sync_status_slug ); ?>" <?php checked( in_array( $erp7sync_status_slug, $erp7sync_export_statuses, true ) ); ?>>
								<?php echo esc_html( $erp7sync_status_label ); ?>
							</label>
						<?php endforeach; ?>
					</fieldset>
				</div>
			</div>

			<div class="erp7sync-setting-row">
				<div class="erp7sync-setting-row__text">
					<span class="erp7sync-setting-row__label"><?php esc_html_e( 'Update Odoo when the status changes', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
					<span class="erp7sync-setting-row__desc"><?php esc_html_e( 'Each time the status of an order already in Odoo changes, send the fields mapped under Field Mapping → Orders again, the status among them if you mapped it. Any status counts, including ones a payment plugin adds. A mapped field edited in Odoo is overwritten.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
				</div>
				<div class="erp7sync-setting-row__control">
					<label class="erp7sync-row-switch">
						<input type="checkbox" id="erp7sync_order_resend_fields_on_status" name="erp7sync_order_resend_fields_on_status" value="1" <?php checked( $resend_fields_on_status ); ?>>
						<span class="screen-reader-text"><?php esc_html_e( 'Update Odoo when the status changes', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
					</label>
				</div>
			</div>

			<?php
			// Scheduled export: the switch and its frequency share one row. "How
			// often" is meaningless while the schedule is off, and splitting it onto
			// its own line made it read as a separate decision.
			$erp7sync_order_export_next = wp_next_scheduled( 'erp7sync_sync_orders' );
			?>
			<div class="erp7sync-setting-row">
				<div class="erp7sync-setting-row__text">
					<span class="erp7sync-setting-row__label"><?php esc_html_e( 'Scheduled export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
					<span class="erp7sync-setting-row__desc">
						<?php
						if ( $order_export_cron_enabled && $erp7sync_order_export_next ) {
							printf(
								/* translators: %s: next scheduled run time */
								esc_html__( 'Next run: %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
								esc_html( wp_date( 'M j, g:i a', $erp7sync_order_export_next ) )
							);
						} else {
							esc_html_e( 'Export unsynced orders on a schedule', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
						}
						?>
					</span>
				</div>
				<div class="erp7sync-setting-row__control">
					<label class="erp7sync-row-switch" title="<?php esc_attr_e( 'Automatically export unsynced orders from the last 30 days to Odoo on a scheduled basis', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>">
						<input type="checkbox" id="erp7sync_order_export_cron_enabled" name="erp7sync_order_export_cron_enabled" value="1" <?php checked( $order_export_cron_enabled ); ?>>
						<span class="screen-reader-text"><?php esc_html_e( 'Enable scheduled order export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
					</label>
					<select id="erp7sync_order_export_frequency" name="erp7sync_order_export_frequency" class="erp7sync-row-select" aria-label="<?php esc_attr_e( 'Export frequency', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>">
						<option value="hourly" <?php selected( $order_export_frequency, 'hourly' ); ?>><?php esc_html_e( 'Hourly', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
						<option value="twicedaily" <?php selected( $order_export_frequency, 'twicedaily' ); ?>><?php esc_html_e( 'Twice Daily', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
						<option value="daily" <?php selected( $order_export_frequency, 'daily' ); ?>><?php esc_html_e( 'Daily', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
						<option value="weekly" <?php selected( $order_export_frequency, 'weekly' ); ?>><?php esc_html_e( 'Weekly', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
					</select>
				</div>
			</div>

			<div class="erp7sync-setting-row">
				<div class="erp7sync-setting-row__text">
					<span class="erp7sync-setting-row__label"><?php esc_html_e( 'Keep WooCommerce order number', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
					<span class="erp7sync-setting-row__desc"><?php esc_html_e( "Use it in Odoo instead of Odoo's sequence", 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
				</div>
				<div class="erp7sync-setting-row__control">
					<label class="erp7sync-row-switch">
						<input type="checkbox" id="erp7sync_order_use_wc_order_number" name="erp7sync_order_use_wc_order_number" value="1" <?php checked( $order_use_wc_order_number ); ?>>
						<span class="screen-reader-text"><?php esc_html_e( 'Use the WooCommerce order number in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
					</label>
				</div>
			</div>
			<div id="erp7sync_order_number_prefix_suffix" class="erp7sync-setting-row__nested" style="<?php echo $order_use_wc_order_number ? '' : 'display: none;'; ?>">
				<table class="form-table">
					<tr>
						<th scope="row"><label for="erp7sync_order_wc_number_prefix"><?php esc_html_e( 'Prefix (optional)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label></th>
						<td>
							<input type="text" id="erp7sync_order_wc_number_prefix" name="erp7sync_order_wc_number_prefix" value="<?php echo esc_attr( $order_wc_number_prefix ); ?>" class="regular-text" placeholder="WC-">
							<p class="description"><?php esc_html_e( 'Add a prefix to WooCommerce order numbers (e.g., "WC-")', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="erp7sync_order_wc_number_suffix"><?php esc_html_e( 'Suffix (optional)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label></th>
						<td>
							<input type="text" id="erp7sync_order_wc_number_suffix" name="erp7sync_order_wc_number_suffix" value="<?php echo esc_attr( $order_wc_number_suffix ); ?>" class="regular-text" placeholder="-WC">
							<p class="description"><?php esc_html_e( 'Add a suffix to WooCommerce order numbers (e.g., "-WC")', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
				</table>
			</div>

				<!-- Scheduled Export -->
			<div id="erp7sync-order-export-schedule-detail" class="erp7sync-setting-row__nested" style="<?php echo $order_export_cron_enabled ? '' : 'display: none;'; ?>">
				<table class="form-table">
						<tr class="wc-odoo-order-export-setting-row" style="<?php echo $order_export_cron_enabled ? '' : 'display: none;'; ?>">
							<th scope="row">
								<?php esc_html_e( 'Last Sync Information', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</th>
							<td>
								<?php
								$erp7sync_export_last_result = get_option( 'erp7sync_order_export_last_result', array() );
								$erp7sync_export_last_sync   = get_option( 'erp7sync_order_export_last_sync', '' );
								if ( is_array( $erp7sync_export_last_result ) && ! empty( $erp7sync_export_last_result['completed_at'] ) ) {
									?>
									<p>
										<strong><?php esc_html_e( 'Last Run:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
										<?php echo esc_html( $erp7sync_export_last_result['completed_at'] ); ?>
									</p>
									<p>
										<strong><?php esc_html_e( 'Result:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
										<?php
										echo esc_html( sprintf(
											/* translators: 1: exported count, 2: skipped/failed count, 3: total count */
											__( '%1$d exported, %2$d skipped or failed (of %3$d total)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
											(int) ( $erp7sync_export_last_result['successful'] ?? 0 ),
											(int) ( $erp7sync_export_last_result['skipped'] ?? 0 ),
											(int) ( $erp7sync_export_last_result['total'] ?? 0 )
										) );
										?>
									</p>
									<?php
								} elseif ( ! empty( $erp7sync_export_last_sync ) ) {
									?>
									<p>
										<strong><?php esc_html_e( 'Last Export:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
										<?php echo esc_html( $erp7sync_export_last_sync ); ?>
									</p>
									<?php
								} else {
									?>
									<p class="description" style="color: #d63638;">
										<?php esc_html_e( 'No scheduled export has run yet. The first run will export unsynced orders from the last 30 days.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
									</p>
									<?php
								}
								?>
							</td>
						</tr>
						<?php
						$erp7sync_next_export = wp_next_scheduled( 'erp7sync_sync_orders' );
						?>
						<tr class="wc-odoo-order-export-setting-row" style="<?php echo $order_export_cron_enabled ? '' : 'display: none;'; ?>">
							<th scope="row">
								<?php esc_html_e( 'Next Scheduled Export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</th>
							<td>
								<?php if ( $erp7sync_next_export ) : ?>
									<p>
										<strong><?php esc_html_e( 'Next Run:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
										<?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $erp7sync_next_export ) ); ?>
									</p>
									<p class="description"><?php esc_html_e( 'The cron job is scheduled and will run automatically.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
								<?php elseif ( $order_export_cron_enabled ) : ?>
									<p class="description" style="color: #d63638;">
										<?php esc_html_e( 'Not scheduled yet — save the settings to schedule it. If it still does not appear, WordPress cron may not be running on this site.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
									</p>
								<?php else : ?>
									<p class="description"><?php esc_html_e( 'Scheduled export is disabled.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
								<?php endif; ?>
							</td>
						</tr>
					</table>
			</div>


				<?php // Closed by default, like the Products advanced link — an advanced
				// section that springs open because a setting inside happens to be on
				// re-adds the height the disclosure exists to remove. ?>
				<details class="erp7sync-advanced">
					<summary><?php esc_html_e( 'Show invoicing &amp; payments — invoice creation, paid status, refunds', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></summary>
					<div class="erp7sync-details__body">
				<table class="form-table">
					<tr>
						<th scope="row">
							<label for="erp7sync_order_export_invoice"><?php esc_html_e( 'Export Invoice', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label class="erp7sync-check-label">
								<input type="checkbox" id="erp7sync_order_export_invoice" name="erp7sync_order_export_invoice" value="1" <?php checked( $order_export_invoice ); ?>>
								<span class="description erp7sync-desc-inline"><?php esc_html_e( 'Create an invoice in Odoo when a WooCommerce order reaches one of these statuses. Orders that came from Odoo are left alone.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
							<div id="erp7sync_order_invoice_create_for_options" style="margin-top: 10px; <?php echo $order_export_invoice ? '' : 'display: none;'; ?>">
								<?php
								$order_statuses = $erp7sync_invoiceable_statuses;
								?>
								<fieldset>
									<legend class="screen-reader-text"><?php esc_html_e( 'Create Invoice For Order Statuses', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></legend>
									<div class="erp7sync-scroll-box erp7sync-check-list">
										<?php foreach ( $order_statuses as $status_key => $status_label ) : ?>
											<label>
												<input type="checkbox" name="erp7sync_order_invoice_create_for[]" value="<?php echo esc_attr( $status_key ); ?>" <?php checked( in_array( $status_key, $order_invoice_create_for, true ) ); ?>>
												<?php echo esc_html( $status_label ); ?>
											</label>
										<?php endforeach; ?>
									</div>
									<p class="description">
										<?php esc_html_e( 'Select which WooCommerce order statuses should trigger invoice creation in Odoo. Invoices will only be created for orders with the selected statuses.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
									</p>
									<p class="description">
										<?php esc_html_e( 'Odoo decides what can be invoiced. A product set to invoice on delivered quantities cannot be invoiced until it ships — those orders are skipped and the reason is recorded in the log.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
									</p>
									<label class="erp7sync-check-label" style="margin-top: 10px;">
										<input type="checkbox" id="erp7sync_order_force_invoice_date_to_order_date" name="erp7sync_order_force_invoice_date_to_order_date" value="1" <?php checked( $order_force_invoice_date_to_order_date ); ?>>
										<span class="description erp7sync-desc-inline"><?php esc_html_e( 'Date the invoice with the order date instead of today', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
									</label>
								</fieldset>
							</div>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_order_invoice_my_account"><?php esc_html_e( 'Invoices in My Account', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label class="erp7sync-check-label">
								<input type="checkbox" id="erp7sync_order_invoice_my_account" name="erp7sync_order_invoice_my_account" value="1" <?php checked( $order_invoice_my_account ); ?>>
								<span class="description erp7sync-desc-inline"><?php esc_html_e( 'Let customers download their Odoo invoice from My Account', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
							<p class="description"><?php esc_html_e( 'A Download invoice button appears on orders that are in Odoo and invoiced, or completed — in the My Account orders list and on the order page. The PDF comes from your Odoo when the customer asks for it: the official one Odoo kept when the invoice was sent or printed there, or, for an invoice never sent from Odoo, the copy Odoo\'s portal shows, titled Proforma Invoice. Only the order\'s own logged-in customer can download it. Odoo\'s customer portal must not be switched off, because the PDF is read through the invoice\'s portal link.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr id="erp7sync_register_payment_row" style="<?php echo $order_export_invoice ? '' : 'display: none;'; ?>">
						<th scope="row">
							<label for="erp7sync_order_mark_invoice_paid"><?php esc_html_e( 'Register Payment', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label class="erp7sync-check-label">
								<input type="checkbox" id="erp7sync_order_mark_invoice_paid" name="erp7sync_order_mark_invoice_paid" value="1" <?php checked( $order_mark_invoice_paid ); ?>>
								<span class="description erp7sync-desc-inline"><?php esc_html_e( 'Register a payment against the invoice in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
							<div id="erp7sync_order_invoice_paid_for_options" style="margin-top: 10px; <?php echo $order_mark_invoice_paid ? '' : 'display: none;'; ?>">
								<?php
								// One list, not two.
								//
								// This used to offer "Mark as Paid" and "Mark as In Payment" as
								// separate status lists, but Odoo has only one action —
								// registering a payment — and decides the resulting state
								// itself: In Payment until the payment is reconciled with a
								// bank statement, Paid afterwards. Two lists promised a choice
								// the system cannot make, so a store ticking "Paid" could get
								// an invoice reading "In Payment" and think the setting was
								// broken. Values saved under either old list still apply.
								$erp7sync_pay_statuses = array_values( array_unique( array_merge(
									is_array( $order_invoice_paid_for_statuses ) ? $order_invoice_paid_for_statuses : array(),
									is_array( $order_invoice_in_payment_for_statuses ) ? $order_invoice_in_payment_for_statuses : array()
								) ) );
								?>
								<fieldset>
									<legend class="screen-reader-text"><?php esc_html_e( 'Register Payment For Order Statuses', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></legend>
									<label style="display: block; font-weight: 600; margin-bottom: 8px;">
										<?php esc_html_e( 'Register the payment when an order reaches these statuses:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
									</label>
									<div class="erp7sync-scroll-box erp7sync-check-list">
										<?php foreach ( $order_statuses as $status_key => $status_label ) : ?>
											<label>
												<input type="checkbox" name="erp7sync_order_invoice_paid_for_statuses[]" value="<?php echo esc_attr( $status_key ); ?>" <?php checked( in_array( $status_key, $erp7sync_pay_statuses, true ) ); ?>>
												<?php echo esc_html( $status_label ); ?>
											</label>
										<?php endforeach; ?>
									</div>
									<p class="description">
										<?php esc_html_e( 'Odoo shows the invoice as "In Payment" until the payment is reconciled against a bank statement, and "Paid" after. That step happens in Odoo, not here.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
									</p>
								</fieldset>
							</div>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_order_refund_sync_enabled"><?php esc_html_e( 'Enable Refund Order Sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label class="erp7sync-check-label">
								<input type="checkbox" id="erp7sync_order_refund_sync_enabled" name="erp7sync_order_refund_sync_enabled" value="1" <?php checked( $order_refund_sync_enabled ); ?>>
								<span class="description erp7sync-desc-inline"><?php esc_html_e( 'Sync refunds/credit notes from WooCommerce to Odoo (and optionally back). Supports partial/full refunds with automatic credit note creation', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
							<div id="erp7sync_order_refund_options" style="margin-top: 15px; <?php echo $order_refund_sync_enabled ? '' : 'display: none;'; ?>">
								<label style="display: block; margin-bottom: 10px;">
									<input type="checkbox" id="erp7sync_order_refund_auto_post" name="erp7sync_order_refund_auto_post" value="1" <?php checked( $order_refund_auto_post ); ?>>
									<span class="description erp7sync-desc-inline"><?php esc_html_e( 'Automatically post credit notes after creation (change from draft to posted)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
								</label>
								<?php
								// Hidden until it reconciles anything. The handler logs two
								// lines and returns — the second of them saying the feature
								// "requires additional implementation", which was also the
								// parenthetical in the label. A developer's note is not a
								// thing to put in front of a merchant, and a switch that can
								// be turned on for no effect is worse than no switch.
								//
								// Reconciling means matching the credit note against the
								// original invoice so the invoice's outstanding balance
								// actually drops. Posted but unreconciled leaves the invoice
								// showing as owed, and somebody matches them by hand in Odoo.
								// The payment side already does this properly, through Odoo's
								// account.payment.register wizard; credit notes need the
								// equivalent before this control means anything.
								// Shown again now that it does the work: the credit note's
								// receivable line is reconciled against the invoice's, which
								// is what Odoo's own "Add credit note" button does.
								$erp7sync_show_auto_reconcile = (bool) apply_filters( 'erp7sync_show_refund_auto_reconcile', true );
								?>
								<?php if ( $erp7sync_show_auto_reconcile ) : ?>
									<label style="display: block;">
										<input type="checkbox" id="erp7sync_order_refund_auto_reconcile" name="erp7sync_order_refund_auto_reconcile" value="1" <?php checked( $order_refund_auto_reconcile ); ?>>
										<span class="description erp7sync-desc-inline"><?php esc_html_e( 'Automatically reconcile credit notes with original invoices', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
									</label>
								<?php elseif ( $order_refund_auto_reconcile ) : ?>
									<?php // Keep a stored "yes" through a save; see the status sync block. ?>
									<input type="hidden" name="erp7sync_order_refund_auto_reconcile" value="1">
								<?php endif; ?>
							</div>
						</td>
					</tr>
				</table>
					</div>
				</details>

			<!-- Order export date window. Placed after Scheduled export because that is
			     where the question arises, but OUTSIDE the schedule detail block
			     above, which hides itself when scheduling is off — the window
			     also governs the manual button, so it must stay visible whether
			     or not anything is scheduled. -->
			<div class="erp7sync-setting-row">
				<div class="erp7sync-setting-row__text">
					<span class="erp7sync-setting-row__label"><?php esc_html_e( 'Export date range', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
					<span class="erp7sync-setting-row__desc"><?php esc_html_e( 'Only orders dated inside this window are exported to Odoo — the scheduled export, the real-time export on checkout, and the manual button. Leave both empty to export everything. A "from" date alone is the usual choice when going live: older orders stay in WooCommerce. The "to" date includes that whole day.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
				</div>
				<div class="erp7sync-setting-row__control" style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
					<label style="display:inline-flex;align-items:center;gap:6px;">
						<span class="description"><?php esc_html_e( 'From', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
						<input type="date" id="erp7sync_order_export_start_date" name="erp7sync_order_export_start_date" value="<?php echo esc_attr( $order_export_start_date ); ?>">
					</label>
					<label style="display:inline-flex;align-items:center;gap:6px;">
						<span class="description"><?php esc_html_e( 'To', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
						<input type="date" id="erp7sync_order_export_end_date" name="erp7sync_order_export_end_date" value="<?php echo esc_attr( $order_export_end_date ); ?>">
					</label>
				</div>
			</div>

				<!-- Advanced Export Settings -->
				<details class="erp7sync-advanced">
					<summary><?php esc_html_e( 'Show advanced mappings — order state, tax, discount &amp; shipping products, warehouse, sales team', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></summary>
					<div class="erp7sync-details__body">
					<table class="form-table">

					<?php
					// The separate "Enable Order Sync" checkbox that used to sit
					// here is gone: it duplicated the card's own master switch,
					// and being collapsed inside a section about tax and warehouse
					// mappings meant a store could have Export orders visibly ON
					// while order_sync_enabled stayed off and every enqueue was
					// silently refused. The card master now writes both keys, so
					// there is nothing to render here.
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
							<label for="erp7sync_order_sync_payment_method_as_line"><?php esc_html_e( 'Sync Payment Method as Line Item', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label class="erp7sync-check-label">
								<input type="checkbox" id="erp7sync_order_sync_payment_method_as_line" name="erp7sync_order_sync_payment_method_as_line" value="1" <?php checked( $order_sync_payment_method_as_line ); ?>>
								<span class="description erp7sync-desc-inline"><?php esc_html_e( 'Add payment fees/gateways as separate order lines if applicable', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_order_export_fees"><?php esc_html_e( 'Send Fees to Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label class="erp7sync-check-label">
								<input type="checkbox" id="erp7sync_order_export_fees" name="erp7sync_order_export_fees" value="1" <?php checked( $order_export_fees ); ?>>
								<span class="description erp7sync-desc-inline"><?php esc_html_e( 'Shipping protection, gift wrap, handling and any other checkout fee reach Odoo as their own order lines, so the Odoo total matches what the customer paid. Turn it off and the sale order is the products alone, short by the fee.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row" colspan="2" style="padding-bottom: 0;">
							<?php esc_html_e( 'Shipping and discounts', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							<p class="description" style="font-weight: 400; margin-top: 4px;">
								<?php esc_html_e( 'An Odoo sale order has no field for shipping or a coupon — both have to become order lines against a real product. Name those products here to control which ones are used; left empty, the plugin creates service products in Odoo as it needs them, named after the WooCommerce shipping method or fee.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</p>
						</th>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_order_default_shipping_product"><?php esc_html_e( 'Shipping product', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<input type="text" id="erp7sync_order_default_shipping_product" name="erp7sync_order_default_shipping_product" value="<?php echo esc_attr( $order_default_shipping_product ); ?>" class="regular-text" placeholder="SHIP-001">
							<p class="description">
								<?php esc_html_e( 'Internal Reference of the Odoo product that carries the shipping cost. Leave empty and the plugin creates a service product named after the order\'s shipping method instead — so the charge still reaches Odoo, but your product list grows one entry per method.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_order_default_discount_product"><?php esc_html_e( 'Discount product', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<input type="text" id="erp7sync_order_default_discount_product" name="erp7sync_order_default_discount_product" value="<?php echo esc_attr( $order_default_discount_product ); ?>" class="regular-text" placeholder="DISC-001">
							<p class="description">
								<?php esc_html_e( 'Internal Reference of the Odoo product that carries a coupon, as a negative line. Leave empty and the plugin creates one with the Internal Reference wc-discount, so the coupon still reaches Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_order_map_discount_to_product_line"><?php esc_html_e( 'Discount the product lines instead', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<?php
							// Naming a discount product wins over this switch, in code:
							// prepare_order_data() forces map_discount_to_product_line off
							// whenever the product is set, so that a coupon is not taken off
							// twice — once from the line prices and again as its own line.
							// The switch used to stay clickable and show as on while doing
							// nothing, which is the worst of both.
							$erp7sync_discount_line_wins = ! empty( $order_default_discount_product );
							?>
							<?php if ( $erp7sync_discount_line_wins && $order_map_discount_to_product_line ) : ?>
								<?php
								// A disabled checkbox posts nothing, and the save reads
								// isset($_POST[...]) — so saving this page while the switch is
								// greyed out would quietly clear a preference the admin still
								// holds, and they would find it off when they later cleared the
								// discount product. Carry it through instead.
								?>
								<input type="hidden" name="erp7sync_order_map_discount_to_product_line" value="1">
							<?php endif; ?>
							<label class="erp7sync-check-label">
								<input type="checkbox" id="erp7sync_order_map_discount_to_product_line" name="erp7sync_order_map_discount_to_product_line" value="1" <?php checked( $order_map_discount_to_product_line ); ?> <?php disabled( $erp7sync_discount_line_wins ); ?>>
								<span class="description erp7sync-desc-inline"><?php esc_html_e( 'Reduce each product line instead of adding a discount line', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
							<p class="description" id="erp7sync-discount-switch-unused"<?php echo $erp7sync_discount_line_wins ? '' : ' style="display:none;"'; ?>>
								<strong><?php esc_html_e( 'Not in use.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
								<?php esc_html_e( 'A discount product is set above, so coupons go to Odoo as their own line. Clear that field to discount the product lines instead.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</p>
							<p class="description" id="erp7sync-discount-switch-help"<?php echo $erp7sync_discount_line_wins ? ' style="display:none;"' : ''; ?>>
								<?php esc_html_e( 'The order total is the same either way — this only changes whether Odoo shows the coupon as a line of its own.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</p>
							<script>
							// Grey the switch as soon as a discount product is typed, not only
							// after saving (QA 19 Oct). A disabled checkbox posts nothing, so its
							// value is carried in a hidden field, as the server does on render.
							( function () {
								var field  = document.getElementById( 'erp7sync_order_default_discount_product' );
								var box    = document.getElementById( 'erp7sync_order_map_discount_to_product_line' );
								var unused = document.getElementById( 'erp7sync-discount-switch-unused' );
								var help   = document.getElementById( 'erp7sync-discount-switch-help' );
								if ( ! field || ! box ) {
									return;
								}
								var carry = document.querySelector( 'input[type="hidden"][name="erp7sync_order_map_discount_to_product_line"]' );
								var sync = function () {
									var wins = '' !== field.value.trim();
									box.disabled = wins;
									if ( unused ) { unused.style.display = wins ? '' : 'none'; }
									if ( help ) { help.style.display = wins ? 'none' : ''; }
									if ( wins && box.checked && ! carry ) {
										carry = document.createElement( 'input' );
										carry.type = 'hidden';
										carry.name = box.name;
										carry.value = '1';
										box.parentNode.appendChild( carry );
									} else if ( ! wins && carry ) {
										carry.parentNode.removeChild( carry );
										carry = null;
									}
								};
								field.addEventListener( 'input', sync );
							}() );
							</script>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_order_line_tax_from_wc"><?php esc_html_e( 'VAT from WooCommerce on each line', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label class="erp7sync-check-label">
								<input type="checkbox" id="erp7sync_order_line_tax_from_wc" name="erp7sync_order_line_tax_from_wc" value="1" <?php checked( $order_line_tax_from_wc ); ?>>
								<span class="description erp7sync-desc-inline"><?php esc_html_e( 'Give each order line the Odoo sales tax matching the rate WooCommerce charged', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
							<p class="description">
								<?php esc_html_e( 'On: each line gets the Odoo sales tax matching the rate WooCommerce charged — a 5.5% line your 5.5% tax, an untaxed line no tax — ahead of the order tax in Sync defaults and the product\'s own tax. A rate with no matching sales tax in Odoo falls back as below, and the sync log says so.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</p>
							<p class="description">
								<?php esc_html_e( 'Off, orders exported as they happen take, in this order: the Order tax set in Sync defaults (every line); otherwise the Odoo sales tax matching WooCommerce\'s rate; otherwise the product\'s own tax. Orders sent with Export Orders take the product\'s own tax.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</p>
							<p class="description">
								<?php esc_html_e( 'Coupon discount lines always carry the WooCommerce rate of the lines they discount, whether this is on or off.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</p>
						</td>
					</tr>
					<?php if ( ! empty( $order_wc_tax_rates ) ) : ?>
					<tr>
						<th scope="row">
							<?php esc_html_e( 'Odoo tax for each WooCommerce rate', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</th>
						<td>
							<?php // Always posted with the table, so a save that clears every row clears the mapping; id 0 is ignored. ?>
							<input type="hidden" name="erp7sync_order_tax_rate_map[0]" value="">
							<div class="erp7sync-map-grid">
								<span class="erp7sync-map-grid__head"><?php esc_html_e( 'WooCommerce tax rate', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
								<span class="erp7sync-map-grid__head"><?php esc_html_e( 'Odoo sales tax', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
								<?php foreach ( $order_wc_tax_rates as $erp7sync_rate_id => $erp7sync_rate_label ) : ?>
									<?php $erp7sync_mapped_tax = isset( $order_tax_rate_map[ $erp7sync_rate_id ] ) ? (string) $order_tax_rate_map[ $erp7sync_rate_id ] : ''; ?>
									<span class="erp7sync-map-grid__state"><?php echo esc_html( $erp7sync_rate_label ); ?></span>
									<span class="erp7sync-map-grid__control">
										<label class="screen-reader-text" for="erp7sync_order_tax_rate_map_<?php echo esc_attr( $erp7sync_rate_id ); ?>">
											<?php
											printf(
												/* translators: %s: WooCommerce tax rate, e.g. "FR · TVA · 20%" */
												esc_html__( 'Odoo sales tax for %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
												esc_html( $erp7sync_rate_label )
											);
											?>
										</label>
										<select id="erp7sync_order_tax_rate_map_<?php echo esc_attr( $erp7sync_rate_id ); ?>" name="erp7sync_order_tax_rate_map[<?php echo esc_attr( $erp7sync_rate_id ); ?>]">
											<option value=""><?php esc_html_e( '-- Match by rate --', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
											<?php foreach ( $order_odoo_tax_options as $erp7sync_tax_id => $erp7sync_tax_label ) : ?>
												<option value="<?php echo esc_attr( $erp7sync_tax_id ); ?>" <?php selected( $erp7sync_mapped_tax, (string) $erp7sync_tax_id ); ?>><?php echo esc_html( $erp7sync_tax_label ); ?></option>
											<?php endforeach; ?>
											<?php if ( '' !== $erp7sync_mapped_tax && ! isset( $order_odoo_tax_options[ $erp7sync_mapped_tax ] ) ) : ?>
												<option value="<?php echo esc_attr( $erp7sync_mapped_tax ); ?>" selected>
													<?php
													/* translators: %s: Odoo tax ID */
													echo esc_html( sprintf( __( 'Current selection (ID %s)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $erp7sync_mapped_tax ) );
													?>
												</option>
											<?php endif; ?>
										</select>
									</span>
								<?php endforeach; ?>
							</div>
							<?php if ( empty( $order_odoo_tax_options ) ) : ?>
								<p class="description"><?php esc_html_e( 'No Odoo sales taxes are loaded yet. Choose the company in Settings → Configuration, then click Refresh on the Cache tab.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
							<?php endif; ?>
							<p class="description">
								<?php esc_html_e( 'Use this when two Odoo taxes share a rate — goods and services both at 20%, or a reverse-charge 0% — and matching by rate picks the wrong one. A mapped rate gets the Odoo tax you choose; a rate left on "Match by rate" is matched by its percentage as before.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</p>
							<p class="description">
								<?php esc_html_e( 'Used where WooCommerce\'s rate is used: on every line with "VAT from WooCommerce on each line" on, on coupon discount lines, and on orders exported as they happen when no Order tax is set.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</p>
						</td>
					</tr>
					<?php endif; ?>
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
								<span class="description erp7sync-desc-inline"><?php esc_html_e( 'Enable mapping orders to a single Odoo customer', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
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
					// "Default Warehouse to Sync Order Delivery" is sent with every order,
					// but the connector never reads it: Odoo picks the warehouse itself, from
					// the connecting user's Default Warehouse or else the company's first one.
					// A dropdown that changes nothing is worse than none, so it is hidden.
					// Restore it with this filter once the connector sets the order's warehouse.
					$erp7sync_show_order_warehouse = (bool) apply_filters( 'erp7sync_show_order_default_warehouse', false );
					?>
					<?php if ( $erp7sync_show_order_warehouse ) : ?>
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
					<?php endif; ?>
					<tr>
						<th scope="row">
							<label for="erp7sync_order_ship_warehouse"><?php esc_html_e( 'Warehouse that ships orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<select id="erp7sync_order_ship_warehouse" name="erp7sync_order_ship_warehouse" class="regular-text">
								<option value=""><?php esc_html_e( 'Let Odoo choose', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
								<?php foreach ( $warehouse_options as $warehouse_id => $label ) : ?>
									<option value="<?php echo esc_attr( $warehouse_id ); ?>" <?php selected( $order_ship_warehouse, (string) $warehouse_id ); ?>>
										<?php echo esc_html( $label ); ?>
									</option>
								<?php endforeach; ?>
								<?php if ( '' !== $order_ship_warehouse && ! isset( $warehouse_options[ (int) $order_ship_warehouse ] ) ) : ?>
									<option value="<?php echo esc_attr( $order_ship_warehouse ); ?>" selected>
										<?php echo esc_html( sprintf( /* translators: %s: previously saved warehouse id */ __( '%s (not found in Odoo)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $order_ship_warehouse ) ); ?>
									</option>
								<?php endif; ?>
							</select>
							<p class="description"><?php esc_html_e( 'The Odoo warehouse new orders are delivered from. Leave it on "Let Odoo choose" to keep Odoo\'s own choice: the salesperson\'s default warehouse, or else the company\'s first.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_order_sales_team"><?php esc_html_e( 'Sales Team Mapping', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<select id="erp7sync_order_sales_team" name="erp7sync_order_sales_team" class="regular-text">
								<option value=""><?php esc_html_e( 'No sales team', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
								<?php foreach ( $sales_team_options as $team_id => $team_label ) : ?>
									<option value="<?php echo esc_attr( $team_id ); ?>" <?php selected( (string) $order_sales_team, (string) $team_id ); ?>>
										<?php echo esc_html( $team_label ); ?>
									</option>
								<?php endforeach; ?>
								<?php if ( '' !== $order_sales_team && ! isset( $sales_team_options[ (int) $order_sales_team ] ) ) : ?>
									<?php /* A previously saved value that is not in the list — usually a team NAME typed into the old free-text box, which Odoo never accepted. Keep it visible so it can be seen and corrected rather than vanishing silently. */ ?>
									<option value="<?php echo esc_attr( $order_sales_team ); ?>" selected>
										<?php echo esc_html( sprintf( /* translators: %s: previously saved sales team value */ __( '%s (not found in Odoo)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $order_sales_team ) ); ?>
									</option>
								<?php endif; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Assign exported orders to an Odoo sales team. Odoo matches on the team id, so this must be chosen from the list — a typed name is ignored.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Shipping carriers', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
						<td>
							<?php if ( empty( $shipping_method_choices ) ) : ?>
								<p class="description"><?php esc_html_e( 'No shipping methods are set up in WooCommerce yet. Add them under WooCommerce → Settings → Shipping, then map each one to an Odoo carrier here.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
							<?php else : ?>
								<table class="erp7sync-carrier-map" role="presentation">
									<?php foreach ( $shipping_method_choices as $erp7sync_method_key => $erp7sync_method_label ) : ?>
										<?php $erp7sync_field_id = 'erp7sync_carrier_' . sanitize_html_class( str_replace( ':', '_', $erp7sync_method_key ) ); ?>
										<tr>
											<td><label for="<?php echo esc_attr( $erp7sync_field_id ); ?>"><?php echo esc_html( $erp7sync_method_label ); ?></label></td>
											<td>
												<select id="<?php echo esc_attr( $erp7sync_field_id ); ?>" name="erp7sync_order_shipping_carrier_map[<?php echo esc_attr( $erp7sync_method_key ); ?>]">
													<option value=""><?php esc_html_e( 'No carrier', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
													<?php foreach ( $shipping_carrier_options as $erp7sync_carrier_id => $erp7sync_carrier_label ) : ?>
														<option value="<?php echo esc_attr( $erp7sync_carrier_id ); ?>" <?php selected( (int) ( $shipping_carrier_map[ $erp7sync_method_key ] ?? 0 ), (int) $erp7sync_carrier_id ); ?>><?php echo esc_html( $erp7sync_carrier_label ); ?></option>
													<?php endforeach; ?>
													<?php if ( ! empty( $shipping_carrier_map[ $erp7sync_method_key ] ) && ! isset( $shipping_carrier_options[ $shipping_carrier_map[ $erp7sync_method_key ] ] ) ) : ?>
														<?php /* A saved carrier Odoo no longer lists: shown so it can be seen and changed, and left off orders until it is. */ ?>
														<option value="<?php echo esc_attr( $shipping_carrier_map[ $erp7sync_method_key ] ); ?>" selected><?php echo esc_html( sprintf( /* translators: %d: Odoo carrier ID */ __( 'Carrier #%d (not found in Odoo)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $shipping_carrier_map[ $erp7sync_method_key ] ) ); ?></option>
													<?php endif; ?>
												</select>
											</td>
										</tr>
									<?php endforeach; ?>
								</table>
								<?php if ( empty( $shipping_carrier_options ) ) : ?>
									<p class="description"><?php esc_html_e( 'No carriers were found in Odoo. Carriers come with Odoo\'s Delivery app; once it is installed, refresh the list under Health → Cache.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
								<?php endif; ?>
							<?php endif; ?>
							<p class="description"><?php esc_html_e( 'The Odoo carrier each shipping method ships with. Exported orders carry it, and Odoo puts it on the delivery, so the warehouse can pick and print labels by carrier. A method left on "No carrier" is exported as before.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_order_tracking_sync"><?php esc_html_e( 'Send shipment tracking to Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label class="erp7sync-check-label">
								<input type="checkbox" id="erp7sync_order_tracking_sync" name="erp7sync_order_tracking_sync" value="1" <?php checked( $order_tracking_sync ); ?>>
								<span class="description erp7sync-desc-inline"><?php esc_html_e( 'Put tracking numbers on the order\'s delivery in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
							<p class="description">
								<?php esc_html_e( 'When a tracking number is added to an order already in Odoo, or its shipment status changes, it is written into the delivery\'s Tracking Reference and noted on the delivery with the carrier, link and status. Tracking Reference needs Odoo\'s Delivery app; without it, the number goes in the note. Only changes are sent.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</p>
						</td>
					</tr>
					<tr id="erp7sync_order_tracking_note_line_row" style="<?php echo $order_tracking_sync ? '' : 'display: none;'; ?>">
						<th scope="row">
							<label for="erp7sync_order_tracking_note_line"><?php esc_html_e( 'Tracking as a note line', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label class="erp7sync-check-label">
								<input type="checkbox" id="erp7sync_order_tracking_note_line" name="erp7sync_order_tracking_note_line" value="1" <?php checked( $order_tracking_note_line ); ?>>
								<span class="description erp7sync-desc-inline"><?php esc_html_e( 'Also add each new tracking number as a note line on the Odoo sales order', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
							<p class="description">
								<?php esc_html_e( 'A note line has no price, so the order total does not change. One line per new number, with carrier and link; status changes go in the order\'s notes. Note lines can also appear on the invoice. If Odoo has locked the confirmed order, the line is skipped and the notes still go.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</p>
						</td>
					</tr>
					<tr id="erp7sync_order_tracking_validate_row" style="<?php echo $order_tracking_sync ? '' : 'display: none;'; ?>">
						<th scope="row">
							<label for="erp7sync_order_tracking_validate"><?php esc_html_e( 'Mark the Odoo delivery done', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label class="erp7sync-check-label">
								<input type="checkbox" id="erp7sync_order_tracking_validate" name="erp7sync_order_tracking_validate" value="1" <?php checked( $order_tracking_validate ); ?>>
								<span class="description erp7sync-desc-inline"><?php esc_html_e( 'Validate the Odoo delivery when every package on the order is delivered', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
							<p class="description">
								<?php esc_html_e( 'Validating takes the stock out in Odoo, with the full quantities ordered. Leave this off if your team validates deliveries in Odoo, or if Export Stock also sends stock to Odoo. A delivery Odoo refuses (for example one needing lot numbers) is noted on the order to validate in Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</p>
						</td>
					</tr>
					<tr id="erp7sync_order_tracking_source_row" style="<?php echo $order_tracking_sync ? '' : 'display: none;'; ?>">
						<th scope="row">
							<label for="erp7sync_order_tracking_source"><?php esc_html_e( 'Tracking comes from', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<select id="erp7sync_order_tracking_source" name="erp7sync_order_tracking_source" class="regular-text">
								<?php foreach ( ( class_exists( 'ERP7Sync_Shipment_Tracking' ) ? ERP7Sync_Shipment_Tracking::sources() : array() ) as $erp7sync_src_key => $erp7sync_src_label ) : ?>
									<option value="<?php echo esc_attr( $erp7sync_src_key ); ?>" <?php selected( $order_tracking_source, $erp7sync_src_key ); ?>><?php echo esc_html( $erp7sync_src_label ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description">
								<?php esc_html_e( 'Automatic reads WooCommerce Shipment Tracking, Advanced Shipment Tracking, AfterShip, YITH Order Tracking, Germanized and the fields many other shipping plugins use. Choose one if two plugins hold different numbers.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</p>
						</td>
					</tr>
					<tr id="erp7sync_order_tracking_meta_keys_row" style="<?php echo $order_tracking_sync ? '' : 'display: none;'; ?>">
						<th scope="row">
							<label for="erp7sync_order_tracking_meta_keys"><?php esc_html_e( 'Custom tracking fields', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<input type="text" id="erp7sync_order_tracking_meta_keys" name="erp7sync_order_tracking_meta_keys" class="regular-text" value="<?php echo esc_attr( $order_tracking_meta_keys ); ?>" placeholder="_my_tracking_number">
							<p class="description">
								<?php esc_html_e( 'For a shipping plugin not listed above: the order meta key(s) it saves the tracking number in, comma separated. Your shipping plugin\'s documentation, or its developer, can tell you the key.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_order_shipment_import"><?php esc_html_e( 'Get shipping status from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label class="erp7sync-check-label">
								<input type="checkbox" id="erp7sync_order_shipment_import" name="erp7sync_order_shipment_import" value="1" <?php checked( $order_shipment_import ); ?>>
								<span class="description erp7sync-desc-inline"><?php esc_html_e( 'When you ship from Odoo, show it on the WooCommerce order', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
							<p class="description">
								<?php esc_html_e( 'Every hour, open orders that are in Odoo are checked. When all of an order\'s Odoo deliveries are validated, its tracking numbers are added to the order (in your shipment tracking plugin when one is installed, otherwise in the order emails) with a note.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</p>
						</td>
					</tr>
					<tr id="erp7sync_order_shipment_complete_row" style="<?php echo $order_shipment_import ? '' : 'display: none;'; ?>">
						<th scope="row">
							<label for="erp7sync_order_shipment_complete"><?php esc_html_e( 'Complete shipped orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label class="erp7sync-check-label">
								<input type="checkbox" id="erp7sync_order_shipment_complete" name="erp7sync_order_shipment_complete" value="1" <?php checked( $order_shipment_complete ); ?>>
								<span class="description erp7sync-desc-inline"><?php esc_html_e( 'Mark the order Completed when Odoo ships it', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
							<p class="description">
								<?php esc_html_e( 'WooCommerce then sends the customer its "order complete" email, with the tracking.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</p>
						</td>
					</tr>
					</table>
					</div>
				</details>
					</div><!-- #wc-odoo-wc-to-odoo-content -->
				</div>

				<!-- Right Column: Odoo → WooCommerce (Import) -->
				<div class="erp7sync-card erp7sync-card--import">
					<?php // Mirrors the export card's header — see the note there. ?>
					<div class="erp7sync-card__header erp7sync-card__header--direction">
						<div class="erp7sync-card__heading">
							<h2><?php esc_html_e( 'Import orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h2>
							<span class="erp7sync-card__direction"><?php esc_html_e( 'Odoo → WooCommerce', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
						</div>
						<label class="erp7sync-row-switch" title="<?php esc_attr_e( 'Master switch: allow order import and status sync from Odoo to WooCommerce', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>">
							<input type="checkbox" id="erp7sync_order_odoo_to_wc_enabled" name="erp7sync_order_odoo_to_wc_enabled" value="1" <?php checked( $order_odoo_to_wc_enabled ); ?>>
							<span class="screen-reader-text"><?php esc_html_e( 'Enable order import from Odoo to WooCommerce', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
						</label>
					</div>
					<div id="wc-odoo-odoo-to-wc-content" class="wc-odoo-odoo-to-wc-content<?php echo $order_odoo_to_wc_enabled ? '' : ' erp7sync-disabled'; ?>">

					<!-- Manual Import Button -->
					<div class="erp7sync-subpanel erp7sync-subpanel--import">
						<?php // Mirrors the export card's footer row — see the note there. ?>
						<div class="erp7sync-manual-row">
							<span class="erp7sync-manual-row__note"><?php esc_html_e( 'Manual: creates missing products if needed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							<span class="erp7sync-manual-row__actions">
								<button type="button" id="wc-odoo-import-all-orders-btn" class="button erp7sync-sync-btn button-primary" <?php echo $order_import_is_running ? 'disabled' : ''; ?>>
									<span class="dashicons dashicons-download" aria-hidden="true"></span>
									<?php echo $order_import_is_running ? esc_html__( 'Import Running...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) : esc_html__( 'Import Orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
								</button>
								<button type="button" id="wc-odoo-stop-order-import-btn" class="button erp7sync-sync-btn erp7sync-button-danger" style="<?php echo $order_import_is_running ? '' : 'display: none;'; ?>">
									<span class="dashicons dashicons-dismiss" aria-hidden="true"></span>
									<?php esc_html_e( 'Stop', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
								</button>
								<span id="wc-odoo-import-orders-message"></span>
							</span>
						</div>
						<?php
						// Refund import had no control at all: it ran on a cron,
						// behind two settings, and said nothing anywhere, so
						// whether it had ever run was unknowable from the screen.
						//
						// It belongs on this card rather than with the product
						// buttons where it first landed: a credit note becoming a
						// refund is an order coming back from Odoo, which is what
						// everything else here does.
						$erp7sync_refunds_last = (int) get_option( 'erp7sync_import_refunds_last_run', 0 );
						?>
						<?php
						// Hidden when the feature is off, rather than shown and
						// refusing: a button whose only outcome is "that is
						// switched off" is a button that should not be there.
						// The switch is two rows up, so there is nowhere to get
						// lost between seeing this and turning it on.
						$erp7sync_refunds_enabled = (bool) get_option( 'erp7sync_import_refunds', false );
						?>
						<div class="erp7sync-manual-row" id="wc-odoo-import-refunds-btn-wrap"<?php echo $erp7sync_refunds_enabled ? '' : ' style="display: none;"'; ?>>
							<span class="erp7sync-manual-row__note">
								<?php
								if ( $erp7sync_refunds_last ) {
									printf(
										/* translators: %s: human-readable time difference, e.g. "5 minutes" */
										esc_html__( 'Runs with the scheduled order import. Last run %s ago.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
										esc_html( human_time_diff( $erp7sync_refunds_last ) )
									);
								} else {
									esc_html_e( 'Runs with the scheduled order import. Not run yet.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
								}
								?>
							</span>
							<span class="erp7sync-manual-row__actions">
								<button type="button" id="wc-odoo-import-refunds-btn" class="button erp7sync-sync-btn">
									<span class="dashicons dashicons-undo" aria-hidden="true"></span>
									<?php esc_html_e( 'Import Refunds', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
								</button>
								<span id="wc-odoo-import-refunds-message"></span>
							</span>
						</div>
						<div id="wc-odoo-import-all-progress" class="erp7sync-progress-panel" style="<?php echo $order_import_is_running ? '' : 'display: none;'; ?>">
							<?php
							$order_import_done     = max( 0, $order_import_total - $order_import_remaining );
							$order_import_progress = ( $order_import_total > 0 ) ? round( ( $order_import_done / $order_import_total ) * 100 ) : 0;
							?>
							<div class="wc-odoo-progress-bar erp7sync-progress-fluid">
								<div id="wc-odoo-import-all-progress-bar" class="wc-odoo-progress-fill" style="width: <?php echo esc_attr( $order_import_progress ); ?>%;"></div>
							</div>
							<p id="wc-odoo-import-all-status">
								<?php
								if ( $order_import_is_running ) {
									printf(
										/* translators: 1: remaining count, 2: total count */
										esc_html__( 'Import running… %1$d remaining of %2$d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
										(int) $order_import_remaining,
										(int) $order_import_total
									);
								}
								?>
							</p>
							<div id="wc-odoo-order-import-log" class="erp7sync-log-console" role="log" aria-live="polite" hidden></div>
						</div>
					</div>
					
					<?php
					// Card level, not inside the scheduled-import block: this
					// applies to every import, manual runs included. Nested under
					// the schedule it was invisible to any store that imports on
					// demand — which is how it was missed on first look.
					?>
					<div class="erp7sync-setting-row">
						<div class="erp7sync-setting-row__text">
							<span class="erp7sync-setting-row__label"><?php esc_html_e( 'Create customer accounts', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							<span class="erp7sync-setting-row__desc"><?php esc_html_e( 'When the order email has no account yet — otherwise the order arrives as a guest', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
						</div>
						<div class="erp7sync-setting-row__control">
							<label class="erp7sync-row-switch" title="<?php esc_attr_e( 'An order whose email already has an account is always attached to it. No signup email is sent for accounts created here.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>">
								<input type="checkbox" id="erp7sync_order_import_create_customer" name="erp7sync_order_import_create_customer" value="1" <?php checked( $order_import_create_customer ); ?>>
								<span class="screen-reader-text"><?php esc_html_e( 'Create customer accounts on import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
						</div>
					</div>

			<?php
			// The switch lived only on render_import_tab(), which is reachable at
			// ?tab=import and absent from the navigation — so the button below
			// could refuse with "turn on Import refunds" and leave a merchant
			// hunting for a control on a page they cannot get to.
			$erp7sync_refunds_on = (bool) get_option( 'erp7sync_import_refunds', false );
			?>
			<div class="erp7sync-setting-row">
				<div class="erp7sync-setting-row__text">
					<span class="erp7sync-setting-row__label"><?php esc_html_e( 'Import refunds', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
					<span class="erp7sync-setting-row__desc"><?php esc_html_e( 'Credit notes posted in Odoo become refunds on the matching WooCommerce order. Runs with the order import, on the schedule set below.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
				</div>
				<div class="erp7sync-setting-row__control">
					<label class="erp7sync-row-switch" title="<?php esc_attr_e( 'Import Odoo credit notes as WooCommerce refunds', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>">
						<input type="checkbox" id="erp7sync_import_refunds_toggle" name="erp7sync_import_refunds_toggle" value="1" <?php checked( $erp7sync_refunds_on ); ?>>
						<span class="screen-reader-text"><?php esc_html_e( 'Enable refund import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
					</label>
				</div>
			</div>
					<!-- Import Settings -->
			<div class="erp7sync-setting-row">
				<div class="erp7sync-setting-row__text">
					<span class="erp7sync-setting-row__label"><?php esc_html_e( 'Scheduled import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
					<span class="erp7sync-setting-row__desc"><?php esc_html_e( 'Only new orders since last sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
				</div>
				<div class="erp7sync-setting-row__control">
					<label class="erp7sync-row-switch" title="<?php esc_attr_e( 'Automatically import orders from Odoo on a scheduled basis', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>">
						<input type="checkbox" id="erp7sync_order_import_enabled" name="erp7sync_order_import_enabled" value="1" <?php checked( $order_import_enabled ); ?>>
						<span class="screen-reader-text"><?php esc_html_e( 'Enable scheduled order import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
					</label>
				</div>
			</div>
			<div id="erp7sync-order-import-schedule-detail" class="erp7sync-setting-row__nested" style="<?php echo $order_import_enabled ? '' : 'display: none;'; ?>">
				<table class="form-table">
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
										<?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $next_scheduled ) ); ?>
									</p>
									<p class="description"><?php esc_html_e( 'The cron job is scheduled and will run automatically.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
								</td>
							</tr>
							<?php
						}
						?>
					</table>
			</div>

			<?php
			// Moved here from the export card, where it never belonged: this only
			// affects orders coming FROM Odoo. Its old label — "Import prices as
			// tax-inclusive (from WooCommerce)" — described the other direction
			// entirely, sat under export settings, and did nothing there.
			//
			// It is also now a fallback rather than the main path. When Odoo sends
			// price_subtotal and price_total per line, the tax is the difference
			// between them and this switch is not consulted at all. It matters only
			// for a payload without those figures.
			?>
			<div class="erp7sync-setting-row erp7sync-setting-row--stacked">
				<div class="erp7sync-setting-row__text">
					<span class="erp7sync-setting-row__label"><?php esc_html_e( 'Odoo prices include tax', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
					<span class="erp7sync-setting-row__desc"><?php esc_html_e( 'Turn this on if your Odoo taxes are set to "Included in Price", so the tax is divided back out when the WooCommerce order is created. Only used when Odoo does not send a per-line tax figure; when it does, that figure is used and this setting is ignored.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
				</div>
				<div class="erp7sync-setting-row__control">
					<label class="erp7sync-row-switch">
						<input type="checkbox" id="erp7sync_order_sync_tax_included" name="erp7sync_order_sync_tax_included" value="1" <?php checked( $order_sync_tax_included ); ?>>
						<span class="screen-reader-text"><?php esc_html_e( 'Odoo prices include tax', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
					</label>
				</div>
			</div>

			<!-- Order import date window. Placed after Scheduled import because that is
			     where the question arises, but OUTSIDE the schedule detail block
			     above, which hides itself when scheduling is off — the window
			     also governs the manual button, so it must stay visible whether
			     or not anything is scheduled. -->
			<div class="erp7sync-setting-row">
				<div class="erp7sync-setting-row__text">
					<span class="erp7sync-setting-row__label"><?php esc_html_e( 'Import date range', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
					<span class="erp7sync-setting-row__desc"><?php esc_html_e( 'Only orders dated inside this window are imported from Odoo — the scheduled import and the Import Orders button. Leave both empty to import everything. A "from" date alone is the usual choice when going live: older Odoo orders stay there. The "to" date includes that whole day.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
				</div>
				<div class="erp7sync-setting-row__control" style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
					<label style="display:inline-flex;align-items:center;gap:6px;">
						<span class="description"><?php esc_html_e( 'From', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
						<input type="date" id="erp7sync_order_import_start_date" name="erp7sync_order_import_start_date" value="<?php echo esc_attr( $order_import_start_date ); ?>">
					</label>
					<label style="display:inline-flex;align-items:center;gap:6px;">
						<span class="description"><?php esc_html_e( 'To', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
						<input type="date" id="erp7sync_order_import_end_date" name="erp7sync_order_import_end_date" value="<?php echo esc_attr( $order_import_end_date ); ?>">
					</label>
				</div>
			</div>

				<?php // Closed by default too: "Configure" is an invitation, not a state
				// report, and springing open because status sync is on defeats it. ?>
				<details class="erp7sync-details">
					<summary class="erp7sync-setting-row erp7sync-setting-row--summary">
					<span class="erp7sync-setting-row__text">
						<span class="erp7sync-setting-row__label"><?php esc_html_e( 'Status sync &amp; mapping', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
						<span class="erp7sync-setting-row__desc"><?php esc_html_e( 'Map Odoo statuses to Woo statuses', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
					</span>
					<span class="erp7sync-setting-row__control erp7sync-configure-link"><?php esc_html_e( 'Configure', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
				</summary>
					<div class="erp7sync-details__body">
					<?php
					// The same row pattern as the rest of the card: label and description on
					// the left, switch right-aligned. It was a form-table row with the switch
					// inline before a run-on sentence, which made it the third layout in one
					// panel. Dropping the form-table also puts this panel out of reach of the
					// card's descendant tr/td rules for good.
					?>
					<?php
					// Visible again, because the feature behind them now exists.
					//
					// These four switches were hidden while they were read by nothing:
					// no pass updated the status of an order already in WooCommerce
					// when its Odoo state changed, yet the panel told the admin "the
					// system will check Odoo order status and update WooCommerce
					// accordingly". A control that promises that and does nothing is
					// worse than no control, so they were hidden rather than left
					// lying, with saved values carried through hidden inputs.
					//
					// The import now applies the mapping to an order it already has
					// (erp7sync_apply_odoo_order_status), so the promise is kept and
					// a store that had these switched on gets the choice it made.
					// The filter remains, inverted, for anyone who wants them hidden.
					$erp7sync_show_status_sync = (bool) apply_filters( 'erp7sync_show_order_status_sync_controls', true );
					?>
					<?php if ( $erp7sync_show_status_sync ) : ?>
					<div class="erp7sync-setting-row">
						<div class="erp7sync-setting-row__text">
							<span class="erp7sync-setting-row__label"><?php esc_html_e( 'Sync order status from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							<span class="erp7sync-setting-row__desc"><?php esc_html_e( 'Update the WooCommerce order when its status changes in Odoo — on the scheduled import and the Import Orders button', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
						</div>
						<div class="erp7sync-setting-row__control">
							<label class="erp7sync-row-switch" title="<?php esc_attr_e( 'Update the WooCommerce order status when it changes in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>">
								<input type="checkbox" id="erp7sync_order_status_sync_enabled" name="erp7sync_order_status_sync_enabled" value="1" <?php checked( $order_status_sync_enabled ); ?>>
								<span class="screen-reader-text"><?php esc_html_e( 'Sync order status from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
						</div>
					</div>
					<?php else : ?>
						<?php foreach ( array(
							'erp7sync_order_status_sync_enabled'     => $order_status_sync_enabled,
							'erp7sync_order_status_sync_fulfillment' => $order_status_sync_fulfillment,
							'erp7sync_order_status_sync_cancel'      => $order_status_sync_cancel,
							'erp7sync_order_status_sync_payment'     => $order_status_sync_payment,
						) as $erp7sync_hidden_name => $erp7sync_hidden_on ) : ?>
							<?php if ( $erp7sync_hidden_on ) : ?>
								<input type="hidden" name="<?php echo esc_attr( $erp7sync_hidden_name ); ?>" value="1">
							<?php endif; ?>
						<?php endforeach; ?>
					<?php endif; ?>


					<div class="erp7sync-map-section">
								<h4 class="wc-odoo-status-mapping-heading"><?php esc_html_e( 'Odoo Order Status to WooCommerce Status Mapping', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h4>
								<p class="description"><?php esc_html_e( 'Map Odoo order states to WooCommerce order statuses when importing orders.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
								<?php // Styling lives in admin.css so the narrow-screen rules can
								// reach it; inline styles cannot be overridden by a media query. ?>
								<?php
								// A CSS grid rather than a <table>. This sits inside the card's own
								// .form-table, whose rules restyle EVERY descendant tr/td (rows to
								// grid, select-only cells to display:contents). A nested data table
								// had to fight those with !important just to render; a grid is not
								// matched by them at all, so the conflict disappears rather than
								// being overridden.
								//
								// Column headings are left-aligned over their own column so a
								// heading and the control beneath it share an edge -- centring them
								// over a wide column is what left labels and selects looking
								// unrelated.
								$odoo_states = array(
									'draft'  => __( 'Draft / Quotation', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
									'sent'   => __( 'Quotation Sent', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
									'sale'   => __( 'Sales Order (Confirmed)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
									'done'   => __( 'Locked / Delivered', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
									'cancel' => __( 'Cancelled', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
								);
								?>
								<div class="erp7sync-map-grid">
									<span class="erp7sync-map-grid__head"><?php esc_html_e( 'Odoo state', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
									<span class="erp7sync-map-grid__head"><?php esc_html_e( 'WooCommerce status', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
									<?php foreach ( $odoo_states as $odoo_state => $odoo_label ) : ?>
										<?php
										// wc_get_order_statuses() keys carry the wc- prefix; the mapping
										// is saved without it. Comparing the two as they stand matched
										// nothing, so every row rendered as "Use Default (Pending)" even
										// with a mapping saved — and saving the screen in that state
										// posted empties and wiped it.
										$mapped_status = isset( $order_status_mapping[ $odoo_state ] )
											? str_replace( 'wc-', '', (string) $order_status_mapping[ $odoo_state ] )
											: '';
										?>
										<span class="erp7sync-map-grid__state">
											<?php echo esc_html( $odoo_label ); ?>
											<code class="erp7sync-map-grid__code"><?php echo esc_html( $odoo_state ); ?></code>
										</span>
										<span class="erp7sync-map-grid__control">
											<label class="screen-reader-text" for="erp7sync_order_status_mapping_<?php echo esc_attr( $odoo_state ); ?>">
												<?php
												printf(
													/* translators: %s: Odoo order state name */
													esc_html__( 'WooCommerce status for %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
													esc_html( $odoo_label )
												);
												?>
											</label>
											<select id="erp7sync_order_status_mapping_<?php echo esc_attr( $odoo_state ); ?>" name="erp7sync_order_status_mapping[<?php echo esc_attr( $odoo_state ); ?>]">
												<option value=""><?php esc_html_e( '-- Use Default (Pending) --', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
												<?php foreach ( $wc_order_statuses as $status_key => $status_label ) : ?>
													<?php $erp7sync_status_value = str_replace( 'wc-', '', (string) $status_key ); ?>
													<option value="<?php echo esc_attr( $erp7sync_status_value ); ?>" <?php selected( $mapped_status, $erp7sync_status_value ); ?>>
														<?php echo esc_html( $status_label ); ?>
													</option>
												<?php endforeach; ?>
											</select>
										</span>
									<?php endforeach; ?>
								</div>
								<p class="description"><?php esc_html_e( 'When importing orders from Odoo, the order status will be set based on this mapping. If no mapping is set for an Odoo state, the order will default to "Pending payment".', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
					</div>

						</div>
					</details>
					</div><!-- #wc-odoo-odoo-to-wc-content -->
				</div>
			</div>

			<div class="erp7sync-submit-row">
				<?php submit_button( __( 'Save Settings', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>
			</div>
		</form>
		
		<?php
		// Orders-tab JS lives in assets/js/orders-tab.js (extracted from a former
		// 1,070-line inline block); dynamic values and strings are localized below.
		$erp7sync_orders_js_path = ERP7SYNC_PLUGIN_DIR . 'assets/js/orders-tab.js';
		wp_enqueue_script(
			'erp7sync-orders-tab',
			ERP7SYNC_PLUGIN_URL . 'assets/js/orders-tab.js',
			array( 'jquery', 'erp7sync-admin' ),
			ERP7SYNC_VERSION . '.' . (string) filemtime( $erp7sync_orders_js_path ),
			true
		);
		wp_localize_script(
			'erp7sync-orders-tab',
			'erp7syncOrdersData',
			array(
				'isRunning' => (bool) $is_running,
			)
		);
		wp_localize_script(
			'erp7sync-orders-tab',
			'erp7syncOrdersI18n',
		array(
			'processing' => __( 'Processing...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'orders_queue' => __( 'Orders queue:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'remaining' => __( 'remaining', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'default_queue' => __( 'Default queue:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'an_error_occurred' => __( 'An error occurred', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'network_error_occurred' => __( 'Network error occurred', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'request_timed_out_jobs_may_still_be_proc' => __( 'Request timed out. Jobs may still be processing.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'are_you_sure_you_want_to_clear_all_queue' => __( 'Are you sure you want to clear all queues and stop all running processes? This action cannot be undone.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'clearing' => __( 'Clearing...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'all_queues_and_running_processes_have_be' => __( 'All queues and running processes have been cleared successfully.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'failed_to_clear_queues' => __( 'Failed to clear queues', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'error' => __( 'Error: ', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'error_clearing_queues' => __( 'Error clearing queues: ', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'imported' => __( 'Imported', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'skipped' => __( 'Skipped', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'failed' => __( 'Failed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'total' => __( 'Total', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'import_running' => __( 'Import Running...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'completed' => __( 'Completed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'checking_odoo' => __( 'Checking Odoo…', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'could_not_import_refunds' => __( 'Could not import refunds.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'could_not_reach_site' => __( 'Could not reach the site to import refunds.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'save_to_enable_refunds' => __( 'Save settings to run this.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'pending' => __( 'Pending', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'bulk_import_completed' => __( 'Bulk import completed!', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'import_all_orders' => __( 'Import Orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'import_completed' => __( 'Import completed!', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'import_is_already_running_processing_wil' => __( 'Import is already running. Processing will continue in the background.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'queued' => __( 'Queued', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'orders_processing' => __( 'orders. Processing...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			/* translators: %d: number of orders queued */
			'queued_orders_processing' => __( 'Queued: %d orders. Processing...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'bulk_import_encountered_an_error' => __( 'Bulk import encountered an error', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'network_error_or_timeout_occurred_progre' => __( 'Network error or timeout occurred. Progress has been saved. Continuing in background...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'request_timed_out_progress_saved_continu' => __( 'Request timed out. Progress saved. Continuing in background...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'continuing_in_background_progress_saved' => __( 'Continuing in background. Progress saved.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'resuming' => __( 'Resuming...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'importing' => __( 'Importing...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'starting_bulk_import' => __( 'Starting bulk import...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'stopped_by_user_pending_orders_were_canc' => __( 'Stopped by user. Pending orders were cancelled.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'import_stopped_you_can_start_a_new_impor' => __( 'Import stopped. You can start a new import anytime.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'failed_to_stop_import_try_again_or_check' => __( 'Failed to stop import. Try again or check logs.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'no_batches_found' => __( 'No batches found', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'cancelled' => __( 'Cancelled', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'processing_2' => __( 'Processing', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'copy_full_batch_id' => __( 'Copy full Batch ID', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'copy' => __( 'Copy', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'copied' => __( 'Copied!', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'export_running' => __( 'Export Running...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'running' => __( 'Running', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'export_completed_successfully' => __( 'Export completed successfully', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'export_failed' => __( 'Export failed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'start_export' => __( 'Start Export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'error_during_export' => __( 'Error during export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'export_timed_out_the_export_may_still_be' => __( 'Export timed out. The export may still be processing. Please check the logs.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			/* translators: 1: total records found, 2: records being synced */
			'quota_capped_note' => __( 'Total %1$s found — syncing %2$s (free plan limit). Upgrade to sync all.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'error_2' => __( 'Error', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'stopping' => __( 'Stopping...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'failed_to_stop_export' => __( 'Failed to stop export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'stop_export' => __( 'Stop Export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'error_stopping_export' => __( 'Error stopping export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'progress' => __( 'Progress:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		)
		);

	
		// Mapping sits at the end of the tab, in its own form, so an order-field
		// change never rides along with a queue or sync-settings save.
		$this->render_field_map_card( 'order' );
	}

	/**
	 * AJAX: Import Orders
	 *
	 * Same flow as product import: fetch all order IDs, enqueue to API queue, schedule cron.
	 * Handled by start_order_import_process().
	 */
	public function ajax_import_all_orders() {
		// Bulk order import may exceed the default PHP time limit.
		erp7sync_set_time_limit( 300 );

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
			wp_send_json_error(
				array(
					'message' => $result->get_error_message(),
					'code'    => $result->get_error_code(),
				)
			);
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
			// Rows whose webhook arrived but whose background apply has not run
			// yet — omitting them made Total shrink mid-run as rows passed
			// through this status, so the progress numbers jumped around.
			$deferred      = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT, ERP7Sync_Api_Queue::STATUS_WEBHOOK_RECEIVED );
			$completed     = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT, ERP7Sync_Api_Queue::STATUS_COMPLETED );
			$failed        = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT, ERP7Sync_Api_Queue::STATUS_FAILED );
			$total         = (int) ( $pending + $processing + $awaiting + $deferred + $completed + $failed );
			$total_pending = $pending + $processing + $awaiting + $deferred;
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
						'batch_total'   => (int) get_option( 'erp7sync_order_import_batch_total', 0 ),
						'quota_skipped' => (int) get_option( 'erp7sync_order_import_quota_skipped', 0 ),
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
		$logger->info( erp7sync_log_text( 'Manual queue worker execution triggered by admin' ), 'queue' );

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
				erp7sync_log_text( 'Manual queue worker: Processed %d order jobs and %d default jobs (Total: %d)' ), 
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
				// Restrict instantiable classes to known job types (payloads hold scalars only).
				$job = @unserialize(
					$row['payload'],
					array(
						'allowed_classes' => array(
							'ERP7Sync_Import_Single_Order_Job',
							'ERP7Sync_Import_Single_Product_Job',
							'Import_Single_Order_Job',
							'Import_Single_Product_Job',
						),
					)
				);
				if ( $job instanceof ERP7Sync_Job && ! empty( $job->batch_id ) ) {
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

		$order_export_running = erp7sync_order_export_running();
		$order_export_total    = (int) get_option( 'erp7sync_order_export_count', 0 );
		$order_export_remaining = (int) get_option( 'erp7sync_order_export_remaining', 0 );
		$order_export_completed = $order_export_total > 0 ? $order_export_total - $order_export_remaining : 0;

		// Auto-clear stuck "running" when export queue is done (e.g. process crashed without complete())
		if ( $order_export_running && $order_export_total > 0 && $order_export_remaining <= 0 ) {
			erp7sync_set_order_export_running( false );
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

		$odoo_order_id = absint( $odoo_order_id );
		if ( $odoo_order_id <= 0 ) {
			return new WP_Error( 'invalid_id', __( 'Invalid Odoo order ID', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		// An order this store deliberately unlinked must not be imported again
		// as a second WooCommerce order. Asked before the duplicate check below
		// — which reads the link meta the unlink destroyed — and before the
		// order is fetched from Odoo, so a tombstoned order costs no connector
		// call either.
		$unlinked_order = function_exists( 'erp7sync_order_unlinked_from_odoo' )
			? erp7sync_order_unlinked_from_odoo( $odoo_order_id )
			: null;
		if ( $unlinked_order ) {
			$logger->info(
				sprintf(
					erp7sync_log_text( 'Order import: Odoo order %1$d was unlinked from WC order %2$d on %3$s, leaving it alone' ),
					$odoo_order_id,
					$unlinked_order->get_id(),
					(string) $unlinked_order->get_meta( '_erp7sync_unlinked_at', true )
				),
				'order-import'
			);
			return array(
				'skipped' => true,
				'wc_order_id' => $unlinked_order->get_id(),
				'reason' => 'unlinked_here',
			);
		}

		// Check if order already exists (idempotent check)
		$args = array(
			'limit' => 1,
			'meta_query' => array(
				'relation' => 'OR',
				array(
					'key' => '_erp7sync_order_id',
					'value' => $odoo_order_id,
					'compare' => '=',
				),
				array(
					'key' => '_odoo_order_id',
					'value' => $odoo_order_id,
					'compare' => '=',
				),
			),
			'return' => 'ids',
		);
		$existing_orders = wc_get_orders( $args );

		if ( ! empty( $existing_orders ) ) {
			$existing_order_id = absint( $existing_orders[0] );
			$logger->info( sprintf( erp7sync_log_text( 'Order %d already exists as WC order %d, skipping' ), $odoo_order_id, $existing_order_id ), 'order-import' );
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

		// Import using existing method. Built here rather than at the top: this
		// constructor registers the whole settings screen and builds the
		// dashboard, and none of the returns above need any of it.
		$settings = new self();

		return $settings->import_single_order_data( $odoo_order_id, $order_data['data'], $api, $logger );
	}

	/**
	 * Import a single order from Odoo data, without WooCommerce's order emails and
	 * stock changes — the order already happened in Odoo. See
	 * erp7sync_without_order_side_effects().
	 *
	 * @param int             $odoo_order_id Odoo order ID.
	 * @param array           $odoo_order    Odoo order data.
	 * @param ERP7Sync_API    $api           API instance.
	 * @param ERP7Sync_Logger $logger        Logger instance.
	 * @return array|WP_Error Result with 'wc_order_id' or 'skipped', or WP_Error on failure.
	 */
	public function import_single_order_data( $odoo_order_id, $odoo_order, $api, $logger ) {
		return erp7sync_without_order_side_effects(
			function () use ( $odoo_order_id, $odoo_order, $api, $logger ) {
				return $this->import_single_order_data_now( $odoo_order_id, $odoo_order, $api, $logger );
			}
		);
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
	private function import_single_order_data_now( $odoo_order_id, $odoo_order, $api, $logger ) {
		unset( $api ); // Raw Odoo path no longer calls product import API; kept for callers / BC.
		try {
			// The bulk path needs the same guard as the single one, and for the
			// same reason: the duplicate check below reads link meta that a
			// deliberate unlink destroyed, so without this the scheduled import
			// re-creates the order. Returning rather than falling into the
			// "already exists" branch keeps the severed order unwritten to.
			$unlinked_order = function_exists( 'erp7sync_order_unlinked_from_odoo' )
				? erp7sync_order_unlinked_from_odoo( $odoo_order_id )
				: null;
			if ( $unlinked_order ) {
				$logger->info(
					sprintf(
						erp7sync_log_text( 'Bulk import: Odoo order %1$d was unlinked from WC order %2$d on %3$s, leaving it alone' ),
						$odoo_order_id,
						$unlinked_order->get_id(),
						(string) $unlinked_order->get_meta( '_erp7sync_unlinked_at', true )
					),
					'order-import'
				);
				return array(
					'skipped' => true,
					'wc_order_id' => $unlinked_order->get_id(),
					'reason' => 'unlinked_here',
				);
			}

			// Check if order already exists (either sync-marker family).
			$args = array(
				'limit' => 1,
				'meta_query' => array(
					'relation' => 'OR',
					array(
						'key' => '_erp7sync_order_id',
						'value' => $odoo_order_id,
						'compare' => '=',
					),
					array(
						'key' => '_odoo_order_id',
						'value' => $odoo_order_id,
						'compare' => '=',
					),
				),
				'return' => 'ids',
			);
			$existing_orders = wc_get_orders( $args );

			if ( ! empty( $existing_orders ) ) {
				$existing_order_id = absint( $existing_orders[0] );

				// Already here — but "already here" is not the same as "unchanged".
				// A team that ships or cancels an order in Odoo expects WooCommerce
				// to follow, and this early return is why it never did: the status
				// mapping further down only runs when the order is created.
				// Status alone is applied; everything else stays as WooCommerce
				// has it, so a merchant's own edits are not reverted hourly.
				$status_updated = false;
				$existing_order = wc_get_order( $existing_order_id );
				if ( $existing_order && function_exists( 'erp7sync_apply_odoo_order_status' ) ) {
					$status_updated = erp7sync_apply_odoo_order_status(
						$existing_order,
						isset( $odoo_order['state'] ) ? $odoo_order['state'] : '',
						$logger,
						'order-import'
					);
				}

				$logger->info(
					sprintf(
						erp7sync_log_text( 'Bulk import: Order %1$d already exists as WC order %2$d, %3$s' ),
						$odoo_order_id,
						$existing_order_id,
						$status_updated ? 'status updated from Odoo' : 'nothing to update'
					),
					'order-import'
				);
				return array(
					'skipped' => true,
					'status_updated' => $status_updated,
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
			// order_line can arrive as bare ids; the detailed read carries the
			// per-line figures this method needs.
			if ( ! empty( $odoo_order['order_line_details'] ) && is_array( $odoo_order['order_line_details'] ) ) {
				$order_lines = $odoo_order['order_line_details'];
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
				
				// Odoo's own figures for this line, when it sent them.
				//
				// price_subtotal is the line net and price_total the line gross, both
				// after any discount, so the tax is the difference — exact, and right
				// for a line whatever rate it carries. Everything below fell back on
				// amount_tax / amount_untaxed, a single blended rate for the whole
				// order: on an order mixing 20% and 5.5% (goods and food, routine in
				// France) every line got 12.75%, so no line was right even though the
				// order total was. The errors cancel, which is why it stayed hidden.
				$erp7sync_line_net   = isset( $line['price_subtotal'] ) ? floatval( $line['price_subtotal'] ) : null;
				$erp7sync_line_gross = isset( $line['price_total'] ) ? floatval( $line['price_total'] ) : null;
				$erp7sync_exact_line = ( null !== $erp7sync_line_net && null !== $erp7sync_line_gross );

				// Handle tax-inclusive pricing
				$price_exclusive = $price;
				if ( $erp7sync_exact_line ) {
					// Derive the unit price from the net, so a line discount Odoo
					// applied is carried across rather than recomputed.
					$price_exclusive = $quantity > 0 ? ( $erp7sync_line_net / $quantity ) : $erp7sync_line_net;
				} elseif ( $order_sync_tax_included && $tax_percentage > 0 ) {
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
						if ( $erp7sync_exact_line ) {
							// The line's own tax, at the line's own rate.
							$line_subtotal_tax = $erp7sync_line_gross - $erp7sync_line_net;
							$line_total_tax = $line_subtotal_tax;
						} elseif ( $order_sync_tax_included && $tax_percentage > 0 ) {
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
				// S00015, which is what people look for (QA BUG-21).
				$erp7sync_odoo_name = (string) ( $odoo_order['name'] ?? ( $odoo_order['number'] ?? '' ) );
				if ( '' !== $erp7sync_odoo_name ) {
					erp7sync_update_order_meta( $wc_order, '_erp7sync_order_name', sanitize_text_field( $erp7sync_odoo_name ) );
				}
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
					$logger->info( sprintf( erp7sync_log_text( 'Bulk import: Set order status to "%s" based on Odoo state "%s"' ), $mapped_status, $odoo_state ), 'order-import' );
				} else {
					// No mapping found, use default (pending payment)
					$default_status = 'pending';
					/* translators: %s: Odoo order state */
					$wc_order->update_status( $default_status, sprintf( __( 'Order status defaulted (no mapping for Odoo state: %s)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $odoo_state ) );
					$logger->info( sprintf( erp7sync_log_text( 'Bulk import: No status mapping found for Odoo state "%s", using default "%s"' ), $odoo_state, $default_status ), 'order-import' );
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
			$logger->info( erp7sync_log_text( 'Order import: start_order_import_process invoked' ), 'order-import' );
			if ( empty( $nonce ) || ( ! wp_verify_nonce( $nonce, 'erp7sync_nonce' ) && ! wp_verify_nonce( $nonce, 'wp_rest' ) ) ) {
				$logger->warning( erp7sync_log_text( 'Order import: Nonce failed validation' ), 'order-import' );
				return new WP_Error( 'security_check_failed', __( 'Security check failed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			}

			if ( ! current_user_can( 'manage_options' ) ) {
				$logger->error( sprintf( erp7sync_log_text( 'Order import: Permission denied for user %s' ), get_current_user_id() ), 'order-import' );
				return new WP_Error( 'permission_denied', __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			}

			// One order flow at a time. Both directions share the Odoo request
			// budget, and an export mid-flight is sending the very orders this
			// would import back.
			if ( function_exists( 'erp7sync_order_flow_busy' )
				&& ERP7Sync_Api_Queue::TYPE_ORDER_EXPORT === erp7sync_order_flow_busy( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT ) ) {
				$logger->info( erp7sync_log_text( 'Order import: an order export is running' ), 'order-import' );
				return new WP_Error(
					'other_flow_running',
					__( 'An order export is running. Wait for it to finish, or stop it first.', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
				);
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
					$logger->info( sprintf( erp7sync_log_text( 'Order import: Already running with %d pending, %d awaiting webhook, %d remaining' ), $queue_size, $awaiting, $remaining ), 'order-import' );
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
				$logger->warning( erp7sync_log_text( 'Order import: Marked as running but no jobs in queue, cleaning up' ), 'order-import' );
				update_option( 'erp7sync_order_import_running', false );
				update_option( 'erp7sync_order_import_count', 0 );
				update_option( 'erp7sync_order_import_remaining', 0 );
			}

			$logger->info( erp7sync_log_text( 'Order import: Starting import process' ), 'order-import' );

			$api_url = erp7sync_get_setting( 'api_url', '' );
			if ( empty( $api_url ) ) {
				$logger->error( erp7sync_log_text( 'Order import: API URL is not configured' ), 'order-import' );
				return new WP_Error( 'missing_api_url', __( 'API URL is not configured. Please configure it in the API Settings tab.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			}

			$unified_settings         = get_option( 'erp7sync_integration_settings', array() );
			$order_odoo_to_wc_enabled = ( $unified_settings['order_odoo_to_wc_enabled'] ?? 'no' ) === 'yes';
			if ( ! $order_odoo_to_wc_enabled ) {
				$logger->error( erp7sync_log_text( 'Order import: Odoo → WooCommerce is disabled in settings' ), 'order-import' );
				return new WP_Error( 'import_disabled', __( 'Odoo → WooCommerce is disabled in settings. Enable it in Orders settings.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			}

			if ( ! class_exists( 'ERP7Sync_API' ) ) {
				$logger->error( erp7sync_log_text( 'Order import: ERP7Sync_API class not found' ), 'order-import' );
				return new WP_Error( 'api_unavailable', __( 'API class not available', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			}

			$api        = new ERP7Sync_API();
			$conditions = array( array( 'state', 'in', array( 'cancel', 'done', 'draft', 'sale', 'sent' ) ) );

			// The manual "Import Orders" button must respect the same window
			// as the scheduled import. Without this, the setting looks like it
			// works — the cron honours it — right up until someone clicks the
			// button and pulls in years of history anyway.
			if ( function_exists( 'erp7sync_order_sync_date_window' ) ) {
				$erp7sync_window = erp7sync_order_sync_date_window( 'import' );
				if ( ! empty( $erp7sync_window['from'] ) ) {
					$conditions[] = array( 'date_order', '>=', $erp7sync_window['from'] );
				}
				if ( ! empty( $erp7sync_window['to'] ) ) {
					$conditions[] = array( 'date_order', '<=', $erp7sync_window['to'] );
				}
			}
			$batch_size = isset( $unified_settings['order_import_batch_size'] ) ? absint( $unified_settings['order_import_batch_size'] ) : 50;
			$batch_size = max( 1, min( 250, $batch_size ) );

			$logger->info( erp7sync_log_text( 'Order import: Fetching order IDs from Odoo (same flow as product import)' ), 'order-import' );

			// Fetch all order IDs. Prefer a single-call fetch (limit=0) when supported,
			// otherwise fall back to paginated fetching.
			$all_order_ids = array();
			$single_call_ok = false;
			if ( method_exists( $api, 'get_sale_order_ids_for_import' ) ) {
				$single = $api->get_sale_order_ids_for_import( $conditions, 0, 0 );
				if ( is_wp_error( $single ) ) {
					$logger->warning( sprintf( erp7sync_log_text( 'Order import: Single-call order ID fetch failed, falling back to paginated fetch - %s' ), $single->get_error_message() ), 'order-import' );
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
						$logger->error( sprintf( erp7sync_log_text( 'Order import: Failed to fetch order IDs - %s' ), $order_ids->get_error_message() ), 'order-import' );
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
				$logger->info( erp7sync_log_text( 'Order import: No orders found in Odoo' ), 'order-import' );
				return new WP_Error( 'no_orders', __( 'No orders found in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			}

			// Free plan: every imported order consumes one order credit — cap the
			// batch at the remaining allowance (fail open when quota unknown).
			$erp7sync_oi_batch_total   = count( $all_order_ids );
			$erp7sync_oi_quota_skipped = 0;
			$erp7sync_oi_quota_cap     = function_exists( 'erp7sync_get_quota_remaining' ) ? erp7sync_get_quota_remaining( 'orders' ) : null;
			if ( null !== $erp7sync_oi_quota_cap && $erp7sync_oi_batch_total > $erp7sync_oi_quota_cap ) {
				if ( 0 === $erp7sync_oi_quota_cap ) {
					$logger->warning( sprintf( erp7sync_log_text( 'Order import blocked: monthly free order sync limit reached (%d orders found).' ), $erp7sync_oi_batch_total ), 'order-import' );
					return new WP_Error(
						'quota_exceeded',
						function_exists( 'erp7sync_service_quota_exceeded_message' )
							? wp_strip_all_tags( erp7sync_service_quota_exceeded_message( 'orders' ) )
							: __( 'Monthly free order sync limit reached. Upgrade for unlimited sync.', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
					);
				}
				$all_order_ids             = array_slice( $all_order_ids, 0, $erp7sync_oi_quota_cap );
				$erp7sync_oi_quota_skipped = $erp7sync_oi_batch_total - $erp7sync_oi_quota_cap;
				$logger->warning( sprintf( erp7sync_log_text( 'Order import capped at %1$d of %2$d orders (free plan limit; %3$d skipped).' ), count( $all_order_ids ), $erp7sync_oi_batch_total, $erp7sync_oi_quota_skipped ), 'order-import' );
			}
			update_option( 'erp7sync_order_import_batch_total', $erp7sync_oi_batch_total );
			update_option( 'erp7sync_order_import_quota_skipped', $erp7sync_oi_quota_skipped );

			$total = count( $all_order_ids );
			$logger->info( sprintf( erp7sync_log_text( 'Order import: Found %d order IDs to import (queue mode)' ), $total ), 'order-import' );

			if ( ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
				$logger->error( erp7sync_log_text( 'Order import: ERP7Sync_Api_Queue class not found' ), 'order-import' );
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
							erp7sync_log_text( 'Order import: removed %d completed/failed queue row(s) before new batch.' ),
							(int) $cleared
						),
						'order-import'
					);
				}
			}
			// Stamp the run before its first row exists: progress counts rows from
			// here on, so an interrupted earlier run's leftovers cannot join this
			// one's totals. Order export has done this since the 3,942-order
			// export that opened at 3,996.
			update_option( 'erp7sync_order_import_started_at', current_time( 'mysql' ), false );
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
				$logger->warning( erp7sync_log_text( 'Order import: No valid order IDs enqueued' ), 'order-import' );
				return new WP_Error( 'no_valid_orders', __( 'No valid orders to import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			}

			erp7sync_sync_log_reset( 'order_import' );
			update_option( 'erp7sync_order_import_running', true );
			update_option( 'erp7sync_order_import_count', $enqueued );
			update_option( 'erp7sync_order_import_remaining', $enqueued );

			if ( ! wp_next_scheduled( 'erp7sync_process_api_queue_all' ) ) {
				wp_schedule_single_event( time() + 5, 'erp7sync_process_api_queue_all' );
			}
			if ( ! defined( 'DOING_CRON' ) && ! defined( 'WP_INSTALLING' ) ) {
				spawn_cron();
			}

			$erp7sync_oi_message = $erp7sync_oi_quota_skipped > 0
				? sprintf(
					/* translators: 1: queued count, 2: total found, 3: skipped count */
					__( 'Importing %1$d of %2$d orders — free plan limit reached, %3$d skipped. Upgrade for unlimited sync.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					$enqueued,
					$erp7sync_oi_batch_total,
					$erp7sync_oi_quota_skipped
				)
				/* translators: %d: number of orders queued */
				: sprintf( __( 'Queued %d orders for import. Processing in background...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $enqueued );

			return array(
				'message'   => $erp7sync_oi_message,
				'batch_total' => $erp7sync_oi_batch_total,
				'quota_skipped' => $erp7sync_oi_quota_skipped,
				'queued'    => $enqueued,
				'count'     => $enqueued,
				'remaining' => $enqueued,
			);
		} catch ( Exception $e ) {
			$logger->error( sprintf( erp7sync_log_text( 'Order import: Exception - %s' ), $e->getMessage() ), 'order-import' );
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
				$logger->error( sprintf( erp7sync_log_text( 'Order export: Permission denied for user %s' ), get_current_user_id() ), 'order-export' );
				}
				wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
				return;
			}

			erp7sync_ajax_deny_unless_feature( 'orders' );

			// Master switch: WooCommerce → Odoo must be enabled.
			$unified_settings = get_option( 'erp7sync_integration_settings', array() );
			$order_wc_to_odoo_enabled = ( $unified_settings['order_wc_to_odoo_enabled'] ?? 'no' ) === 'yes';
			if ( ! $order_wc_to_odoo_enabled ) {
				if ( $logger ) {
					$logger->warning( erp7sync_log_text( 'Order export: WooCommerce → Odoo is disabled in Orders settings' ), 'order-export' );
				}
				wp_send_json_error( array( 'message' => __( 'Order export to Odoo is disabled. Enable "WooCommerce → Odoo" in Orders settings.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
				return;
			}

			// Check if already running.
			if ( erp7sync_order_export_running() ) {
				$logger->warning( erp7sync_log_text( 'Order export: Already running' ), 'order-export' );
				wp_send_json_error( array( 'message' => __( 'Export is already running', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			}

			// One order flow at a time: both use the same Odoo request budget, and
			// an import creating orders mid-export works against it.
			if ( function_exists( 'erp7sync_order_flow_busy' )
				&& ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT === erp7sync_order_flow_busy( ERP7Sync_Api_Queue::TYPE_ORDER_EXPORT ) ) {
				$logger->warning( erp7sync_log_text( 'Order export: an order import is running' ), 'order-export' );
				wp_send_json_error(
					array(
						'message'     => __( 'An order import is running. Wait for it to finish, or stop it first.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						'code'        => 'other_flow_running',
						'other_flow'  => 'order_import',
					)
				);
			}

			if ( $logger ) {
			$logger->info( erp7sync_log_text( 'Order export: Starting export process' ), 'order-export' );
			}

			// Check if WooCommerce is active
			if ( ! class_exists( 'WooCommerce' ) ) {
				$error_msg = __( 'WooCommerce is not active', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				if ( $logger ) {
					$logger->error( sprintf( erp7sync_log_text( 'Order export: %s' ), $error_msg ), 'order-export' );
				}
				wp_send_json_error( array( 'message' => $error_msg ) );
				return;
			}

			// Check API URL is configured.
			if ( ! function_exists( 'erp7sync_get_setting' ) ) {
				$error_msg = __( 'Plugin helper functions not loaded. Please refresh the page.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				if ( $logger ) {
					$logger->error( sprintf( erp7sync_log_text( 'Order export: %s' ), $error_msg ), 'order-export' );
				}
				wp_send_json_error( array( 'message' => $error_msg ) );
				return;
			}
			
			$api_url = erp7sync_get_setting( 'api_url', '' );
			if ( empty( $api_url ) ) {
				$error_msg = __( 'API URL is not configured. Please configure it in the API Settings tab.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				if ( $logger ) {
				$logger->error( sprintf( erp7sync_log_text( 'Order export: %s' ), $error_msg ), 'order-export' );
				}
				wp_send_json_error( array( 'message' => $error_msg ) );
				return;
			}

			// Get unsynced orders.
			// IMPORTANT: Only include orders that do NOT have an Odoo order ID yet.
			// This prevents recreating duplicate Odoo orders on repeated manual exports.
			$args = array(
				'limit' => 1000, // Increased from 500 to handle larger batches
				// Orders only. Without a type wc_get_orders() returns refunds too,
				// which carry a "completed" status of their own: the queue then
				// failed each one with "Order not found" and the run counted it
				// as a failed order.
				'type' => 'shop_order',
				// Only the statuses the Orders tab exports. Without this the button
				// queued cancelled, refunded and failed orders as well — 1,029 of
				// 5,000 on one store — and sent them all to Odoo.
				'status' => erp7sync_export_order_statuses(),
				// Ids, not order objects. Each object drags its items, meta and
				// caches along: a store with 5,000 unsynced orders reached 380 MB
				// and the request died with "Internal Server Error" on the fifth
				// page. The ids alone are all this handler queues.
				'return' => 'ids',
				// Removed 30-day limit to allow syncing all orders
				'orderby' => 'date',
				'order' => 'ASC',
				'meta_query' => array(
					'relation' => 'AND',
					array(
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
					array(
						'relation' => 'OR',
						array(
							'key' => '_odoo_order_id',
							'compare' => 'NOT EXISTS',
						),
						array(
							'key' => '_odoo_order_id',
							'value' => '',
							'compare' => '=',
						),
					),
				),
			);

			// The export date range, as the scheduled export applies it. Without
			// it this button exported every unsynced order, including ones the
			// store had chosen to leave out.
			$erp7sync_window = function_exists( 'erp7sync_order_sync_date_window' )
				? erp7sync_order_sync_date_window( 'export' )
				: array( 'from_ts' => null, 'to_ts' => null );
			if ( null !== $erp7sync_window['from_ts'] && null !== $erp7sync_window['to_ts'] ) {
				$args['date_created'] = $erp7sync_window['from_ts'] . '...' . $erp7sync_window['to_ts'];
			} elseif ( null !== $erp7sync_window['from_ts'] ) {
				$args['date_created'] = '>=' . $erp7sync_window['from_ts'];
			} elseif ( null !== $erp7sync_window['to_ts'] ) {
				$args['date_created'] = '<=' . $erp7sync_window['to_ts'];
			}

			// Get all unsynced orders in batches (handle more than 1000 orders)
			$all_order_ids = array();
			$batch_size = 1000;
			$page = 1;
			
			do {
				$args['limit'] = $batch_size;
				$args['paged'] = $page;
				
				$orders = wc_get_orders( $args );

				if ( ! empty( $orders ) && is_array( $orders ) ) {
					$all_order_ids = array_merge( $all_order_ids, array_map( 'absint', $orders ) );
					$page++;
				} else {
					break;
				}
			} while ( count( $orders ) === $batch_size );
			
			$order_ids = array_unique( $all_order_ids ); // Remove duplicates

			if ( 0 === count( $order_ids ) ) {
				if ( $logger ) {
					$logger->info( erp7sync_log_text( 'Order export: No unsynced orders found' ), 'order-export' );
				}
				// The code lets the Orders tab tell "nothing left" from a failure:
				// without it the panel read "Status: Failed  0 / 0".
				wp_send_json_error(
					array(
						'message' => __( 'No orders to export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						'code'    => 'nothing_to_export',
					)
				);
				return;
			}

			if ( $logger ) {
				$logger->info( sprintf( erp7sync_log_text( 'Order export: Found %s unsynced orders to export' ), count( $order_ids ) ), 'order-export' );
			}

			// Enqueue each order to API queue table for background processing.
			if ( ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
				$error_msg = __( 'API queue not found. Please reinstall the plugin.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				if ( $logger ) {
					$logger->error( sprintf( erp7sync_log_text( 'Order export: %s' ), $error_msg ), 'order-export' );
				}
				wp_send_json_error( array( 'message' => $error_msg ) );
				return;
			}

			// Free plan: only send what the remaining allowance can accept — the
			// overflow would be rejected by the service anyway. Fail open when
			// the quota is unknown; paid stores are never capped.
			$batch_total   = count( $order_ids );
			$quota_skipped = 0;
			$quota_cap     = function_exists( 'erp7sync_get_quota_remaining' ) ? erp7sync_get_quota_remaining( 'orders' ) : null;
			if ( null !== $quota_cap && $batch_total > $quota_cap ) {
				if ( 0 === $quota_cap ) {
					wp_send_json_error(
						array(
							'message' => function_exists( 'erp7sync_service_quota_exceeded_message' )
								? wp_strip_all_tags( erp7sync_service_quota_exceeded_message( 'orders' ) )
								: __( 'Monthly free order sync limit reached. Upgrade for unlimited sync.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
							'code'    => 'quota_exceeded',
						)
					);
					return;
				}
				$order_ids     = array_slice( $order_ids, 0, $quota_cap );
				$quota_skipped = $batch_total - $quota_cap;
			}

			// Refuse before starting rather than reporting a run that cannot move.
			// The queue declines work for a disabled flow, so without this the
			// button reported "Queued N orders" and left the progress bar at 0/N
			// for ever, with Stop as the only way out.
			if ( function_exists( 'erp7sync_flow_enabled' ) && ! erp7sync_flow_enabled( ERP7Sync_Api_Queue::TYPE_ORDER_EXPORT ) ) {
				wp_send_json_error(
					array(
						'message' => __( 'Order export is switched off. Turn on "Export orders" on this tab, save, then try again.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						'code'    => 'flow_disabled',
					)
				);
				return;
			}

			$api_queue = new ERP7Sync_Api_Queue();
			// Stamp the run before its first row exists: progress counts rows from
			// here on, so an earlier run's leftovers cannot join this one's totals.
			update_option( 'erp7sync_order_export_started_at', current_time( 'mysql' ), false );
			// One duplicate lookup and a handful of inserts, instead of two
			// queries per order: queueing 5,000 orders one at a time was most of
			// this request's work.
			$erp7sync_payloads = array();
			foreach ( $order_ids as $order_id ) {
				$erp7sync_payloads[] = array( 'order_id' => absint( $order_id ) );
			}
			$erp7sync_enqueued = $api_queue->enqueue_many( ERP7Sync_Api_Queue::TYPE_ORDER_EXPORT, $erp7sync_payloads );
			// Rows already queued for these orders count too: they are in flight,
			// and the progress bar follows them to the same finish.
			$queued = (int) $erp7sync_enqueued['inserted'] + (int) $erp7sync_enqueued['skipped'];

			if ( 0 === $queued ) {
				erp7sync_set_order_export_running( false );
				wp_send_json_error(
					array(
						'message' => __( 'Nothing was queued — the export could not accept these orders. Check the sync log for the reason.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						'code'    => 'nothing_queued',
					)
				);
				return;
			}

			$total = $queued;
			erp7sync_set_order_export_running( true );
			update_option( 'erp7sync_order_export_count', $total );
			update_option( 'erp7sync_order_export_remaining', $total );
			update_option( 'erp7sync_order_export_successful', 0 );
			update_option( 'erp7sync_order_export_batch_total', $batch_total );
			update_option( 'erp7sync_order_export_quota_skipped', $quota_skipped );
			delete_option( 'erp7sync_order_export_stop' );

			// Trigger API queue dispatcher (cron) so export starts within seconds.
			wp_schedule_single_event( time() + 5, 'erp7sync_process_api_queue_all' );
			if ( ! defined( 'DOING_CRON' ) && ! defined( 'WP_INSTALLING' ) ) {
				spawn_cron();
			}

			if ( $logger ) {
				$logger->info( sprintf( erp7sync_log_text( 'Order export: Queued %s orders in API queue for background export%s' ), $total, ( $quota_skipped > 0 ? sprintf( ' (%d of %d skipped — free plan limit)', $quota_skipped, $batch_total ) : '' ) ), 'order-export' );
			}

			$erp7sync_start_message = $quota_skipped > 0
				? sprintf(
					/* translators: 1: queued count, 2: total found, 3: skipped count */
					__( 'Export started: syncing %1$d of %2$d orders — free plan limit reached, %3$d skipped. Upgrade for unlimited sync.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					$total,
					$batch_total,
					$quota_skipped
				)
				: sprintf(
					/* translators: %d: number of orders */
					__( 'Export started in background. %d orders queued. Progress will update below.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					$total
				);

			wp_send_json_success(
				array(
					'message' => $erp7sync_start_message,
					'successful' => 0,
					'skipped' => 0,
					'failed' => 0,
					'total' => $total,
					'batch_total' => $batch_total,
					'quota_skipped' => $quota_skipped,
					'count' => $total,
					'background' => true,
				)
			);

		} catch ( Exception $e ) {
			$error_msg = $e->getMessage();
			$error_file = $e->getFile();
			$error_line = $e->getLine();
			if ( $logger ) {
				$logger->error( sprintf( erp7sync_log_text( 'Order export: Exception in %s:%d - %s | Trace: %s' ), $error_file, $error_line, $error_msg, $e->getTraceAsString() ), 'order-export' );
			} else {
				$this->log_error( sprintf( 'ERP7 Sync: Order export exception in %s:%d - %s', $error_file, $error_line, $error_msg ) );
			}
			erp7sync_set_order_export_running( false );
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
				$logger->error( sprintf( erp7sync_log_text( 'Order export: Fatal error in %s:%d - %s' ), $error_file, $error_line, $error_msg ), 'order-export' );
			} else {
				$this->log_error( sprintf( 'ERP7 Sync: Order export fatal error in %s:%d - %s', $error_file, $error_line, $error_msg ) );
			}
			erp7sync_set_order_export_running( false );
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
				$logger->error( sprintf( erp7sync_log_text( 'Order export: Throwable error in %s:%d - %s' ), $error_file, $error_line, $error_msg ), 'order-export' );
			} else {
				$this->log_error( sprintf( 'ERP7 Sync: Order export throwable error in %s:%d - %s', $error_file, $error_line, $error_msg ) );
			}
			erp7sync_set_order_export_running( false );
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
		if ( ! erp7sync_order_export_running() ) {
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
			// And the batches already handed to the connector.
			erp7sync_stop_connector_work( 'order_export' );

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
			erp7sync_set_order_export_running( false );
			update_option( 'erp7sync_order_export_remaining', 0 );
			update_option( 'erp7sync_order_export_count', 0 );
			update_option( 'erp7sync_order_export_successful', 0 );
			update_option( 'erp7sync_order_export_completed_at', current_time( 'mysql' ) );
			delete_option( 'erp7sync_order_export_stop' );

			$logger->info( sprintf( erp7sync_log_text( 'Order export stopped. Cleared %d API queue row(s), %d legacy batch(es).' ), $deleted_api_queue, $deleted_batches ), 'order-export' );

			wp_send_json_success(
				array(
					'message' => __( 'Order export stopped and queue cleared.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				)
			);
		} catch ( Exception $e ) {
			$logger->error( sprintf( erp7sync_log_text( 'Order export stop: Exception - %s' ), $e->getMessage() ), 'order-export' );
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
				$running = erp7sync_order_export_running();
				
				// Auto-fix stale running flag when there is nothing left to process.
				if ( $running && $total > 0 && $remaining <= 0 ) {
					erp7sync_set_order_export_running( false );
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

		// Free-plan capping context: the original batch size and how many
		// items were skipped for quota (0 = uncapped).
		$erp7sync_quota_option_prefixes = array(
			'order_export'    => 'erp7sync_order_export',
			'order_import'    => 'erp7sync_order_import',
			'product_import'  => 'erp7sync_product_import',
			'customer_export' => 'erp7sync_customer_export',
		);
		if ( isset( $erp7sync_quota_option_prefixes[ $type ] ) ) {
			$erp7sync_prefix        = $erp7sync_quota_option_prefixes[ $type ];
			$data['batch_total']    = (int) get_option( $erp7sync_prefix . '_batch_total', 0 );
			$data['quota_skipped']  = (int) get_option( $erp7sync_prefix . '_quota_skipped', 0 );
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
			if ( class_exists( 'ERP7Sync_Product_Import' ) || ( function_exists( 'erp7sync_ensure_class' ) && erp7sync_ensure_class( 'ERP7Sync_Product_Import' ) ) ) {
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
			erp7sync_set_order_export_running( false );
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
			if ( class_exists( 'ERP7Sync_Realtime_Sync' ) || ( function_exists( 'erp7sync_ensure_class' ) && erp7sync_ensure_class( 'ERP7Sync_Realtime_Sync' ) ) ) {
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
				
				$logger->info( erp7sync_log_text( 'Queue system tables cleared' ), 'queue' );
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
			$logger->info( sprintf( erp7sync_log_text( 'All queues and running processes cleared: %s' ), $summary ), 'system' );
			
			wp_send_json_success(
				array(
					'message' => __( 'All queues and running processes have been cleared successfully.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'details' => $cleared_items,
				)
			);

			// phpcs:enable
			
		} catch ( Exception $e ) {
			$logger->error( sprintf( erp7sync_log_text( 'Clear all queues: Exception - %s' ), $e->getMessage() ), 'system' );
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

		// A SKU can be held by wc_product_meta_lookup rows whose product was
		// deleted without going through wp_delete_post(). Unhandled, that throws
		// out of an order import over an index row rather than a real conflict.
		try {
			$product->save();
		} catch ( Exception $e ) {
			if ( '' === $sku
				|| ! function_exists( 'erp7sync_is_orphan_sku_lookup_error' )
				|| ! erp7sync_is_orphan_sku_lookup_error( $e->getMessage() )
				|| erp7sync_clear_orphan_sku_lookup( $sku ) < 1
			) {
				return false;
			}
			try {
				$product->save();
			} catch ( Exception $retry_error ) {
				return false;
			}
		}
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
						<td><?php echo $class_exists ? '<span class="erp7sync-ok">✓ YES</span>' : '<span class="erp7sync-fail">✗ NO</span>'; ?></td>
					</tr>
					<tr>
						<td><strong><?php esc_html_e( 'Plugin instance exists', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>:</strong></td>
						<td><?php echo $plugin_instance ? '<span class="erp7sync-ok">✓ YES</span>' : '<span class="erp7sync-fail">✗ NO</span>'; ?></td>
					</tr>
					<tr>
						<td><strong><?php esc_html_e( 'API exists', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>:</strong></td>
						<td><?php echo $api_exists ? '<span class="erp7sync-ok">✓ YES</span>' : '<span class="erp7sync-fail">✗ NO</span>'; ?></td>
					</tr>
					<tr>
						<td><strong><?php esc_html_e( 'Logger exists', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>:</strong></td>
						<td><?php echo $logger_exists ? '<span class="erp7sync-ok">✓ YES</span>' : '<span class="erp7sync-fail">✗ NO</span>'; ?></td>
					</tr>
					<tr>
						<td><strong><?php esc_html_e( 'Order sync instance exists', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>:</strong></td>
						<td>
							<?php 
							if ( $instance_exists ) {
								echo '<span class="erp7sync-ok">✓ YES</span>';
							} else {
								echo '<span class="erp7sync-fail">✗ NO</span>';
								if ( $init_called ) {
									echo ' <span class="erp7sync-warn">(Attempted to initialize)</span>';
								}
							}
							?>
						</td>
					</tr>
					<tr>
						<td><strong><?php esc_html_e( 'Hooks registered (static flag)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>:</strong></td>
						<td><?php echo $hooks_registered_static ? '<span class="erp7sync-ok">✓ YES</span>' : '<span class="erp7sync-fail">✗ NO</span>'; ?></td>
					</tr>
					<tr>
						<td><strong><?php esc_html_e( 'Invoice Settings', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>:</strong></td>
						<td>
							<?php
							$invoice_enabled = ( $unified_settings['order_export_invoice'] ?? 'no' ) === 'yes';
							$invoice_statuses = $unified_settings['order_invoice_create_for'] ?? array();
							echo $invoice_enabled ? '<span class="erp7sync-ok">✓ Enabled</span>' : '<span class="erp7sync-fail">✗ Disabled</span>';
							echo '<br>';
							if ( $invoice_enabled ) {
								if ( empty( $invoice_statuses ) ) {
									echo '<span class="erp7sync-warn">⚠ No statuses selected</span>';
								} else {
									echo '<span class="erp7sync-ok">Statuses: ' . esc_html( implode( ', ', $invoice_statuses ) ) . '</span>';
								}
							}
							?>
						</td>
					</tr>
					<tr>
						<td><strong><?php esc_html_e( 'Our hook found in WordPress', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>:</strong></td>
						<td><?php echo $our_hook_found ? '<span class="erp7sync-ok">✓ YES</span>' : '<span class="erp7sync-fail">✗ NO</span>'; ?></td>
					</tr>
					<tr>
						<td><strong><?php esc_html_e( 'Settings', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>:</strong></td>
						<td>
							<ul style="margin: 0;">
								<li>order_sync_enabled: <?php echo $order_sync_enabled ? '<span class="erp7sync-ok">YES</span>' : '<span class="erp7sync-fail">NO</span>'; ?></li>
								<li>order_auto_sync: <?php echo $order_auto_sync ? '<span class="erp7sync-ok">YES</span>' : '<span class="erp7sync-fail">NO</span>'; ?></li>
								<li>auto_sync_orders: <?php echo $auto_sync_orders ? '<span class="erp7sync-ok">YES</span>' : '<span class="erp7sync-fail">NO</span>'; ?></li>
							</ul>
						</td>
					</tr>
					<tr>
						<td><strong><?php esc_html_e( 'Invoice Settings', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>:</strong></td>
						<td>
							<?php
							$invoice_enabled = ( $unified_settings['order_export_invoice'] ?? 'no' ) === 'yes';
							$invoice_statuses = $unified_settings['order_invoice_create_for'] ?? array();
							echo $invoice_enabled ? '<span class="erp7sync-ok">✓ Enabled</span>' : '<span class="erp7sync-fail">✗ Disabled</span>';
							echo '<br>';
							if ( $invoice_enabled ) {
								if ( empty( $invoice_statuses ) ) {
									echo '<span class="erp7sync-warn">⚠ No statuses selected</span>';
								} else {
									echo '<span class="erp7sync-ok">Statuses: ' . esc_html( implode( ', ', $invoice_statuses ) ) . '</span>';
								}
							}
							?>
						</td>
					</tr>
					<tr>
						<td><strong><?php esc_html_e( 'All hooks on woocommerce_order_status_changed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>:</strong></td>
						<td>
							<?php if ( empty( $all_hooks ) ) : ?>
								<span class="erp7sync-fail"><?php esc_html_e( 'NONE FOUND!', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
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
							woocommerce_order_edit_status: <?php echo $admin_hook_registered ? '<span class="erp7sync-ok">✓ Registered</span>' : '<span class="erp7sync-warn">⚠ Not found</span>'; ?><br>
							save_post_shop_order: <?php echo $save_post_hook_registered ? '<span class="erp7sync-ok">✓ Registered</span>' : '<span class="erp7sync-warn">⚠ Not found</span>'; ?>
						</td>
					</tr>
				</tbody>
			</table>
			<p>
				<a href="<?php echo esc_url( erp7sync_admin_tab_url( 'health', 'logs' ) ); ?>" class="button">
					<?php esc_html_e( 'Refresh', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
				</a>
			</p>
		</div>
		<?php
	}

	/**
	 * Clear customer export status and queue (for stuck export or reset).
	 * Folded in from the retired Pro add-on so "Clear All Queues" works
	 * without it (the call site above always referenced this method).
	 */
	public function clear_customer_export_status() {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Clear background-process batch options.

		$customer_export_identifier = 'wp_odoo_wc_customer_export';
		$key_pattern = $wpdb->esc_like( $customer_export_identifier . '_batch_' ) . '%';
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $key_pattern ) );
		delete_site_transient( $customer_export_identifier . '_process_lock' );
		delete_option( 'erp7sync_customer_export_running' );
		delete_option( 'erp7sync_customer_export_started_at' );
		delete_option( 'erp7sync_customer_export_count' );
		delete_option( 'erp7sync_customer_export_remaining' );
		delete_option( 'erp7sync_customer_export_stop' );
		delete_option( 'erp7sync_customer_export_last_sync' );
		delete_option( 'erp7sync_customer_export_completed_at' );
		delete_option( 'erp7sync_customer_export_batch_total' );
		delete_option( 'erp7sync_customer_export_quota_skipped' );
		wp_clear_scheduled_hook( $customer_export_identifier . '_cron' );
		// Clear API queue customer export rows and cron.
		if ( class_exists( 'ERP7Sync_Api_Queue' ) ) {
			$api_queue = new ERP7Sync_Api_Queue();
			$api_queue->delete_pending_by_type( ERP7Sync_Api_Queue::TYPE_CUSTOMER_EXPORT );
			wp_clear_scheduled_hook( 'erp7sync_process_api_queue_all' );
		}
		if ( class_exists( 'ERP7Sync_Customer_Export' ) ) {
			$processor = new ERP7Sync_Customer_Export();
			if ( method_exists( $processor, 'cancel_process' ) ) {
				$processor->cancel_process();
			}
		}

		// phpcs:enable
	}
}
