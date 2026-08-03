<?php
/**
 * Helper functions
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Build a custom table name (prefix + sanitized suffix).
 *
 * Callers that interpolate into SQL must wrap with esc_sql() so Plugin Check
 * can see the escaping at the assignment site.
 *
 * @param string $suffix Table suffix after $wpdb->prefix (e.g. 'odoo_logs').
 * @return string
 */
function erp7sync_db_table( $suffix ) {
	global $wpdb;
	$suffix = preg_replace( '/[^a-zA-Z0-9_]/', '', (string) $suffix );
	return $wpdb->prefix . $suffix;
}

/**
 * Prefixed post/user/order meta keys (with legacy _odoo_* aliases for reads).
 *
 * @return array<string,string> New key => legacy key.
 */
function erp7sync_meta_key_map() {
	return array(
		'_erp7sync_product_id'            => '_odoo_product_id',
		'_erp7sync_synced'                => '_odoo_synced',
		'_erp7sync_synced_date'           => '_odoo_synced_date',
		'_erp7sync_imported'              => '_odoo_imported',
		'_erp7sync_import_source'         => '_odoo_import_source',
		'_erp7sync_imported_from_order_id'=> '_odoo_imported_from_order_id',
		'_erp7sync_order_id'              => '_odoo_order_id',
		'_erp7sync_customer_id'           => '_odoo_customer_id',
		'_erp7sync_variation_id'          => '_odoo_variation_id',
		'_erp7sync_sale_line_id'          => '_odoo_sale_line_id',
		'_erp7sync_sync_error'            => '_odoo_sync_error',
		'_erp7sync_sync_error_date'       => '_odoo_sync_error_date',
		'_erp7sync_invoice_id'            => '_odoo_invoice_id',
		'_erp7sync_previous_status'       => '_odoo_previous_status',
		'_erp7sync_status_before_save'    => '_odoo_status_before_save',
		'_erp7sync_syncing'               => '_odoo_syncing',
		'_erp7sync_refund_id'             => '_odoo_refund_id',
		'_erp7sync_refund_sync_error'     => '_odoo_refund_sync_error',
		'_erp7sync_refund_synced'         => '_odoo_refund_synced',
		'_erp7sync_refund_synced_date'    => '_odoo_refund_synced_date',
	);
}

/**
 * Resolve a meta key to the current erp7sync-prefixed key.
 *
 * @param string $key Requested key (new or legacy).
 * @return string
 */
function erp7sync_normalize_meta_key( $key ) {
	$key = (string) $key;
	$map = erp7sync_meta_key_map();
	if ( isset( $map[ $key ] ) ) {
		return $key;
	}
	$flip = array_flip( $map );
	if ( isset( $flip[ $key ] ) ) {
		return $flip[ $key ];
	}
	return $key;
}

/**
 * Legacy alias for a normalized meta key, if any.
 *
 * @param string $key Normalized or raw key.
 * @return string Empty if none.
 */
function erp7sync_legacy_meta_key( $key ) {
	$key = erp7sync_normalize_meta_key( $key );
	$map = erp7sync_meta_key_map();
	return isset( $map[ $key ] ) ? $map[ $key ] : '';
}

/**
 * Get post meta with erp7sync prefix + legacy _odoo_* fallback.
 *
 * @param int    $post_id Post ID.
 * @param string $key     Meta key (new or legacy).
 * @param bool   $single  Single value.
 * @return mixed
 */
function erp7sync_get_post_meta( $post_id, $key, $single = true ) {
	$new_key = erp7sync_normalize_meta_key( $key );
	$value   = get_post_meta( $post_id, $new_key, $single );
	if ( ( $single && '' !== $value && false !== $value && null !== $value ) || ( ! $single && ! empty( $value ) ) ) {
		return $value;
	}
	$legacy = erp7sync_legacy_meta_key( $new_key );
	if ( $legacy ) {
		return get_post_meta( $post_id, $legacy, $single );
	}
	return $value;
}

/**
 * Update post meta using erp7sync-prefixed key (writes new key only).
 *
 * @param int    $post_id Post ID.
 * @param string $key     Meta key (new or legacy).
 * @param mixed  $value   Value.
 * @return int|bool
 */
function erp7sync_update_post_meta( $post_id, $key, $value ) {
	return update_post_meta( $post_id, erp7sync_normalize_meta_key( $key ), $value );
}

/**
 * Get user meta with erp7sync prefix + legacy fallback.
 *
 * @param int    $user_id User ID.
 * @param string $key     Meta key.
 * @param bool   $single  Single value.
 * @return mixed
 */
function erp7sync_get_user_meta( $user_id, $key, $single = true ) {
	$new_key = erp7sync_normalize_meta_key( $key );
	$value   = get_user_meta( $user_id, $new_key, $single );
	if ( ( $single && '' !== $value && false !== $value && null !== $value ) || ( ! $single && ! empty( $value ) ) ) {
		return $value;
	}
	$legacy = erp7sync_legacy_meta_key( $new_key );
	if ( $legacy ) {
		return get_user_meta( $user_id, $legacy, $single );
	}
	return $value;
}

/**
 * Update user meta using erp7sync-prefixed key.
 *
 * @param int    $user_id User ID.
 * @param string $key     Meta key.
 * @param mixed  $value   Value.
 * @return int|bool
 */
function erp7sync_update_user_meta( $user_id, $key, $value ) {
	return update_user_meta( $user_id, erp7sync_normalize_meta_key( $key ), $value );
}

/**
 * Get product/post meta with erp7sync prefix + legacy fallback.
 *
 * @param int|WC_Product $product Product object or post ID.
 * @param string         $key     Meta key.
 * @param bool           $single  Single value.
 * @return mixed
 */
function erp7sync_get_product_meta( $product, $key, $single = true ) {
	$product_id = is_object( $product ) && method_exists( $product, 'get_id' ) ? (int) $product->get_id() : absint( $product );
	if ( $product_id <= 0 ) {
		return $single ? '' : array();
	}
	return erp7sync_get_post_meta( $product_id, $key, $single );
}

/**
 * Update product/post meta using erp7sync-prefixed key.
 *
 * @param int|WC_Product $product Product object or post ID.
 * @param string         $key     Meta key.
 * @param mixed          $value   Meta value.
 * @return int|bool
 */
function erp7sync_update_product_meta( $product, $key, $value ) {
	$product_id = is_object( $product ) && method_exists( $product, 'get_id' ) ? (int) $product->get_id() : absint( $product );
	if ( $product_id <= 0 ) {
		return false;
	}
	return erp7sync_update_post_meta( $product_id, $key, $value );
}

/**
 * Whether an order export run is currently marked in progress.
 *
 * Backed by a TTL transient so a crashed export cannot wedge the flag on
 * forever (the old non-expiring option required a manual reset).
 *
 * @return bool
 */
function erp7sync_order_export_running() {
	return (bool) get_transient( 'erp7sync_order_export_running' );
}

/**
 * Mark an order export run as started/finished.
 *
 * Call with true again from long-running work to refresh the TTL.
 *
 * @param bool $running Whether an export is in progress.
 */
function erp7sync_set_order_export_running( $running ) {
	if ( $running ) {
		set_transient( 'erp7sync_order_export_running', 1, 30 * MINUTE_IN_SECONDS );
	} else {
		delete_transient( 'erp7sync_order_export_running' );
	}
}

/**
 * Format price for Odoo using the store currency's decimal precision
 * (0 for JPY, 3 for KWD/BHD, etc.).
 *
 * @param float|string $price Price to format.
 * @return float Formatted price.
 */
function erp7sync_format_price( $price ) {
	$decimals = function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2;
	return floatval( number_format( (float) $price, $decimals, '.', '' ) );
}

/**
 * Check if a product is exportable (has required SKU).
 *
 * A product is considered exportable if:
 * - Simple product: has a SKU
 * - Variable product: parent doesn't need SKU, but ALL variations must have SKU
 *
 * @param int $product_id The ID of the product to check.
 * @return bool Returns true if the product is exportable, false otherwise.
 */
function erp7sync_is_product_exportable( $product_id ) {
	$product = wc_get_product( $product_id );
	
	if ( ! $product ) {
		return false;
	}

	// Initialize logger for error logging.
	$logger = class_exists( 'ERP7Sync_Logger' ) ? new ERP7Sync_Logger() : null;

	// Handle variation products (check parent's variations).
	if ( $product->is_type( 'variation' ) ) {
		$parent_product = wc_get_product( $product->get_parent_id() );
		
		if ( ! $parent_product ) {
			return false;
		}

		$variations = $parent_product->get_children();

		// Check each variation has SKU.
		foreach ( $variations as $variation_id ) {
			$variation = wc_get_product( $variation_id );

			if ( ! $variation || ! $variation->get_sku() ) {
				$error_message = sprintf(
					'Product variant "%s" (ID: %d) of variable product "%s" (ID: %d) has missing/invalid SKU. This product will not be exported.',
					$variation ? $variation->get_name() : 'Unknown',
					$variation_id,
					$parent_product->get_name(),
					$parent_product->get_id()
				);

				if ( $logger ) {
					$logger->error( $error_message, 'product' );
				}

				// Store error in product meta.
				update_post_meta( $parent_product->get_id(), '_odoo_sync_error', $error_message );
				update_post_meta( $parent_product->get_id(), '_odoo_sync_error_date', current_time( 'mysql' ) );

				return false;
			}
		}

		// All variations have SKU.
		return true;
	}

	// Handle variable products (check all variations).
	if ( $product->is_type( 'variable' ) ) {
		$variations = $product->get_children();

		// Check each variation has SKU.
		foreach ( $variations as $variation_id ) {
			$variation = wc_get_product( $variation_id );
			$variation_sku = $variation ? $variation->get_sku() : '';

			// Variation must exist and have SKU (and SKU must be different from parent if parent has one).
			if ( ! $variation || ! $variation_sku || $variation_sku === $product->get_sku() ) {
				$error_message = sprintf(
					'Product variant "%s" (ID: %d) of variable product "%s" (ID: %d) has missing/invalid SKU. This product will not be exported.',
					$variation ? $variation->get_name() : 'Unknown',
					$variation_id,
					$product->get_name(),
					$product->get_id()
				);

				if ( $logger ) {
					$logger->error( $error_message, 'product' );
				}

				// Store error in product meta.
				update_post_meta( $product->get_id(), '_odoo_sync_error', $error_message );
				update_post_meta( $product->get_id(), '_odoo_sync_error_date', current_time( 'mysql' ) );

				return false;
			}
		}

		// All variations have SKU.
		return true;
	}

	// Handle simple products (must have SKU).
	if ( $product->get_sku() ) {
		return true;
	}

	// Simple product without SKU.
	$error_message = sprintf(
		'Product "%s" (ID: %d) has missing/invalid SKU. This product will not be exported.',
		$product->get_name(),
		$product_id
	);

	if ( $logger ) {
		$logger->error( $error_message, 'product' );
	}

	// Store error in product meta.
	update_post_meta( $product_id, '_odoo_sync_error', $error_message );
	update_post_meta( $product_id, '_odoo_sync_error_date', current_time( 'mysql' ) );

	return false;
}

/**
 * Whether the current site has an active ERP7 Sync subscription.
 *
 * @return bool
 */
function erp7sync_has_active_subscription() {
	if ( ! class_exists( 'ERP7Sync_SaaS_Validator' ) ) {
		return true;
	}
	$status = ERP7Sync_SaaS_Validator::get_instance()->get_subscription_status();
	return ! empty( $status['has_active'] );
}

/**
 * Relative path of the Pro plugin main file under wp-content/plugins.
 *
 * @return string
 */
function erp7sync_get_pro_plugin_basename() {
	return apply_filters( 'erp7sync_pro_plugin_basename', 'erp7-solutions-sync-for-odoo-and-woocommerce-pro/erp7-solutions-sync-for-odoo-and-woocommerce-pro.php' );
}

/**
 * Whether the Pro add-on plugin files are installed (active or not).
 *
 * @return bool
 */
function erp7sync_is_pro_installed() {
	$basename = erp7sync_get_pro_plugin_basename();
	$path     = WP_PLUGIN_DIR . '/' . $basename;
	if ( file_exists( $path ) ) {
		return true;
	}
	return (bool) apply_filters( 'erp7sync_is_pro_installed', false );
}

/**
 * Whether the Pro add-on plugin is active.
 *
 * @return bool
 */
function erp7sync_is_pro_active() {
	if ( defined( 'ERP7SYNC_PRO_ACTIVE' ) && ERP7SYNC_PRO_ACTIVE ) {
		return true;
	}
	if ( ! function_exists( 'is_plugin_active' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	if ( function_exists( 'is_plugin_active' ) && is_plugin_active( erp7sync_get_pro_plugin_basename() ) ) {
		return true;
	}
	return (bool) apply_filters( 'erp7sync_is_pro_active', false );
}

/**
 * Admin URL to open/activate Pro.
 *
 * @return string
 */
function erp7sync_get_pro_admin_url() {
	if ( erp7sync_is_pro_active() ) {
		return admin_url( 'admin.php?page=wc-odoo-settings&tab=products' );
	}
	if ( erp7sync_is_pro_installed() ) {
		return admin_url( 'plugins.php?s=ERP7+Sync+for+Odoo+Pro' );
	}
	return erp7sync_get_pro_purchase_url();
}

/**
 * All feature keys shipped in this plugin (WordPress.org Guideline 5: fully functional).
 *
 * @return string[]
 */
function erp7sync_get_plugin_features() {
	$defaults = array(
		'connection',
		'products',
		'product_import',
		'product_export',
		'product_sync',
		'inventory',
		'realtime_products',
		'orders',
		'customers',
	);
	return apply_filters( 'erp7sync_plugin_features', $defaults );
}

/**
 * Backward-compatible alias.
 *
 * @return string[]
 */
function erp7sync_get_lite_features() {
	return erp7sync_get_plugin_features();
}

/**
 * Backward-compatible alias (no separate Pro feature list in .org plugin).
 *
 * @return string[]
 */
function erp7sync_get_pro_features() {
	return array();
}

/**
 * Backward-compatible alias.
 *
 * @return string[]
 */
function erp7sync_get_free_features() {
	return erp7sync_get_plugin_features();
}

/**
 * Human-readable labels for the Features tab.
 *
 * @return string[]
 */
/**
 * URL where subscribers download the Pro plugin zip (hosted on the main site).
 *
 * @return string
 */
function erp7sync_get_pro_download_url() {
	return apply_filters( 'erp7sync_pro_download_url', 'https://wp.odooconnector.cloud/pro-plugin' );
}

/**
 * Full plugin feature set grouped by area, for the Features tab showcase.
 * Everything listed ships in the WordPress.org plugin with no feature lock.
 *
 * @return array<string, array{icon: string, title: string, items: string[]}>
 */
function erp7sync_get_feature_groups() {
	$groups = array(
		'products' => array(
			'icon'  => 'products',
			'free'  => false,
			'title' => __( 'Products', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'items' => array(
				__( 'Product import & export with variations', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'Stock & price synchronization', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'SKU mapping with automatic generation', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'Product images and descriptions', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'Real-time updates via webhooks', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			),
		),
		'orders' => array(
			'icon'  => 'cart',
			'free'  => true,
			'title' => __( 'Orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'items' => array(
				__( 'Two-way order sync (WooCommerce ↔ Odoo)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'Export on checkout or on a schedule', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'Scheduled order import from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'Order status mapping & status sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'Keep WooCommerce order numbers in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'Background queue with batch progress', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			),
		),
		'invoicing' => array(
			'icon'  => 'media-spreadsheet',
			'free'  => true,
			'title' => __( 'Invoicing & Payments', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'items' => array(
				__( 'Invoice creation by order status', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'Mark invoices paid or in payment', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'Automatic payment registration', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'Payment gateway → journal mapping', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'Refund sync with credit notes', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			),
		),
		'customers' => array(
			'icon'  => 'groups',
			'free'  => false,
			'title' => __( 'Customers', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'items' => array(
				__( 'Customer export (WooCommerce → Odoo)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'Real-time customer export on account changes', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'Guest order support', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'Default customer mapping', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			),
		),
		'platform' => array(
			'icon'  => 'admin-tools',
			'free'  => true,
			'title' => __( 'Platform', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'items' => array(
				__( 'HPOS (High-Performance Order Storage) compatible', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'Multi-company, warehouse & fiscal positions', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'Authenticated webhook callbacks', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'Sync logs & connection monitoring', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'Supports Odoo 16–19', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			),
		),
	);
	return apply_filters( 'erp7sync_feature_groups', $groups );
}

function erp7sync_get_free_feature_labels() {
	$labels = array(
		__( 'API connection & connection test', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		__( 'Order import & export (with invoicing)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		__( 'Scheduled automation & logging', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
	);
	return apply_filters( 'erp7sync_free_feature_labels', $labels );
}

/**
 * Backward-compatible alias (no premium-only plugin features).
 *
 * @return string[]
 */
function erp7sync_get_premium_feature_labels() {
	return array();
}

/**
 * Whether a feature requires a paid unlock in plugin code (always false on WordPress.org).
 *
 * @param string $feature Feature key.
 * @return bool
 */
function erp7sync_feature_requires_subscription( $feature ) {
	unset( $feature );
	return false;
}

/**
 * Lite monthly order sync allowance.
 *
 * @return int
 */
function erp7sync_get_lite_order_sync_monthly_limit() {
	return (int) apply_filters( 'erp7sync_lite_order_sync_monthly_limit', 10 );
}

/**
 * Current calendar month key (site timezone).
 *
 * @return string Y-m
 */
function erp7sync_get_order_sync_month_key() {
	return gmdate( 'Y-m', current_time( 'timestamp' ) );
}

/**
 * Ensure monthly order counter is for the current month; reset if needed.
 *
 * @return int Used count this month.
 */
function erp7sync_get_order_sync_count_this_month() {
	$month = erp7sync_get_order_sync_month_key();
	$stored_month = (string) get_option( 'erp7sync_order_sync_month', '' );
	if ( $stored_month !== $month ) {
		update_option( 'erp7sync_order_sync_month', $month, false );
		update_option( 'erp7sync_order_sync_count', 0, false );
		return 0;
	}
	return absint( get_option( 'erp7sync_order_sync_count', 0 ) );
}

/**
 * Remaining Lite order syncs this month (from local usage hint; service enforces the real limit).
 *
 * Returns null when Pro is active or a paid middleware plan is confirmed (unlimited UI).
 *
 * @return int|null
 */
function erp7sync_get_order_sync_remaining_this_month() {
	if ( erp7sync_is_pro_active() ) {
		return null;
	}
	$limit = erp7sync_get_lite_order_sync_monthly_limit();
	$used  = erp7sync_get_order_sync_count_this_month();
	return max( 0, $limit - $used );
}

/**
 * Order sync is never hard-blocked in the plugin (Guideline 5).
 *
 * Kept for backward-compatible callers; always returns true. OdooConnector enforces
 * the free monthly allowance (Guideline 6).
 *
 * @return bool
 */
function erp7sync_can_sync_order_this_month() {
	return true;
}

/**
 * Increment successful order sync counter (Lite dashboard hint only).
 *
 * @return int New count.
 */
function erp7sync_increment_order_sync_count() {
	$used = erp7sync_get_order_sync_count_this_month();
	$next = $used + 1;
	update_option( 'erp7sync_order_sync_count', $next, false );
	update_option( 'erp7sync_order_sync_month', erp7sync_get_order_sync_month_key(), false );
	return $next;
}

/**
 * Whether the current site may use a feature (always true — Guideline 5).
 *
 * OdooConnector may enforce service plan limits; this plugin does not lock built-in code.
 *
 * @param string $feature Feature key.
 * @return bool
 */
function erp7sync_can_use_feature( $feature ) {
	// This plugin ships no feature lock (default true). The Pro add-on filters
	// this to mirror the OdooConnector service's plan entitlement in the UI,
	// so users see a clear "requires a plan" panel instead of raw API errors.
	return (bool) apply_filters( 'erp7sync_can_use_feature', true, (string) $feature );
}

/**
 * External URL to get the Pro add-on.
 *
 * @return string
 */
function erp7sync_get_pro_purchase_url() {
	$url = 'https://odooconnector.cloud/pricing';
	return apply_filters( 'erp7sync_pro_purchase_url', $url );
}

/**
 * Message when a sync action failed (not a plugin feature lock).
 *
 * @return string
 */
function erp7sync_premium_subscription_message() {
	return sprintf(
		/* translators: %s: Features tab link */
		__( 'Sync could not complete. Check your connection and OdooConnector service plan on the %s tab.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'<a href="' . esc_url( admin_url( 'admin.php?page=wc-odoo-settings&tab=features' ) ) . '">' . esc_html__( 'Features', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</a>'
	);
}

/**
 * Human-friendly label for a log context slug.
 *
 * @param string $context Context slug (e.g. 'product-import').
 * @return string
 */
function erp7sync_humanize_log_context( $context ) {
	$map = array(
		'api'             => __( 'Odoo API', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'order'           => __( 'Orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'order_sync'      => __( 'Orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'order-import'    => __( 'Order import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'order-export'    => __( 'Order export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'product'         => __( 'Products', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'product-import'  => __( 'Product import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'product-export'  => __( 'Product export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'customer'        => __( 'Customers', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'customer-export' => __( 'Customer export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'customer-import' => __( 'Customer import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'inventory'       => __( 'Inventory', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'connection'      => __( 'Connection', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'billing'         => __( 'Billing', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'subscription'    => __( 'Subscription', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'queue'           => __( 'Sync queue', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'cache'           => __( 'Cache', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'cron'            => __( 'Scheduler', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'bootstrap'       => __( 'Plugin startup', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
	);
	$context = (string) $context;
	if ( isset( $map[ $context ] ) ) {
		return $map[ $context ];
	}
	return ucwords( str_replace( array( '-', '_' ), ' ', $context ) );
}

/**
 * Translate a technical log message into a plain-language summary.
 *
 * Returns the friendly text plus the original message when a rewrite happened
 * (so the UI can keep the technical detail available), or the original text
 * unchanged when no pattern matched.
 *
 * @param string $message Raw log message.
 * @return array { text: string, raw: string|null }
 */
function erp7sync_humanize_log_message( $message ) {
	$message  = (string) $message;
	$patterns = array(
		array(
			'/^JSON-2 got (\d+) for ([\w\.]+)\/(\w+)\. Retrying in \d+s \(attempt (\d+)\/(\d+)\)/',
			/* translators: 1: HTTP status, 2: Odoo action description, 3: attempt, 4: max attempts */
			__( 'Odoo returned a temporary error (HTTP %1$s) during "%2$s" — retrying automatically (attempt %3$s of %4$s).', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			array( 1, 'action:2:3', 4, 5 ),
		),
		array(
			'/^JSON-2 error (\d+) for ([\w\.]+)\/(\w+):/',
			/* translators: 1: HTTP status, 2: Odoo action description */
			__( 'Odoo rejected a request (HTTP %1$s) during "%2$s". The order/record may still have synced — check the related entry above.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			array( 1, 'action:2:3' ),
		),
		array(
			'/cURL error 7: Failed to connect/',
			__( 'Could not reach the OdooConnector service — it appears to be offline or unreachable from this server.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			array(),
		),
		array(
			'/cURL error 28|Operation timed out/',
			__( 'The OdooConnector service took too long to respond (timeout). It may be busy — the operation will be retried.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			array(),
		),
		array(
			'/^Registration failed:/',
			__( 'Could not sign this store in to the OdooConnector service. Check the connection settings and that the service is reachable.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			array(),
		),
		array(
			'/quota_exceeded|used the free allowance/',
			__( 'The free plan\'s monthly order-sync allowance is used up. Further orders will sync next month, or upgrade on the Features tab.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			array(),
		),
		array(
			'/subscription_required/',
			__( 'This feature needs an active paid plan — the service declined the request. See the Features tab.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			array(),
		),
		array(
			'/^Webhook callback: unsupported queue type/',
			__( 'A sync result arrived for a feature that is not installed (usually the Pro add-on is missing or inactive).', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			array(),
		),
	);

	// Odoo model/method → readable action phrases.
	$action_names = array(
		'sale.order/create'            => __( 'creating the order in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'sale.order/write'             => __( 'updating the order in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'sale.order.line/search_read'  => __( 'reading order lines from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'account.move/create'          => __( 'creating the invoice in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'account.move/action_post'     => __( 'posting the invoice in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'res.partner/create'           => __( 'creating the customer in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'res.partner/write'            => __( 'updating the customer in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'product.product/create'       => __( 'creating the product in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'product.product/search_read'  => __( 'looking up products in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'product.template/search_read' => __( 'looking up products in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
	);

	foreach ( $patterns as $entry ) {
		list( $regex, $template, $arg_spec ) = $entry;
		if ( ! preg_match( $regex, $message, $m ) ) {
			continue;
		}
		$args = array();
		foreach ( $arg_spec as $spec ) {
			if ( is_int( $spec ) ) {
				$args[] = $m[ $spec ] ?? '';
			} elseif ( 0 === strpos( (string) $spec, 'action:' ) ) {
				$parts  = explode( ':', (string) $spec );
				$key    = ( $m[ (int) $parts[1] ] ?? '' ) . '/' . ( $m[ (int) $parts[2] ] ?? '' );
				$args[] = $action_names[ $key ] ?? $key;
			}
		}
		$text = $args ? vsprintf( $template, $args ) : $template;
		return array(
			'text' => $text,
			'raw'  => $message,
		);
	}

	return array(
		'text' => $message,
		'raw'  => null,
	);
}

/**
 * Enqueue the Zoho SalesIQ support chat widget on the plugin's admin settings
 * pages (all customers, free and Pro, can reach support).
 *
 * Loads ONLY on the plugin's own settings screen and is disclosed in the
 * readme "External services" section (wordpress.org requirement for remote
 * scripts). The handle matches the one older Pro builds used, so having both
 * plugins active never loads the widget twice.
 *
 * @param string $hook Current admin page hook (unused; page checked directly).
 * @return void
 */
function erp7sync_enqueue_zoho_salesiq_admin( $hook ) {
	unset( $hook );
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin page check.
	$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';
	if ( 'wc-odoo-settings' !== $page ) {
		return;
	}

	$widget_url = apply_filters(
		'erp7sync_salesiq_widget_url',
		'https://salesiq.zohopublic.in/widget?wc=siqbd0fb293ea018cb26292edffe2d11b48117525ffc989124701cf21f602bc5c74'
	);
	if ( empty( $widget_url ) ) {
		return;
	}

	wp_enqueue_script(
		'erp7sync-pro-zoho-salesiq', // Same handle as legacy Pro builds: prevents double-loading.
		esc_url_raw( $widget_url ),
		array(),
		null, // External widget; Zoho controls versioning.
		true
	);
}
add_action( 'admin_enqueue_scripts', 'erp7sync_enqueue_zoho_salesiq_admin', 20 );

/**
 * Info message about OdooConnector service allowance (not a plugin lock).
 *
 * @return string
 */
function erp7sync_free_tier_info_message() {
	$remaining = erp7sync_get_order_sync_remaining_this_month();
	$limit     = erp7sync_get_lite_order_sync_monthly_limit();
	if ( null === $remaining ) {
		return sprintf(
			/* translators: %s: Features tab link */
			__( 'Manage your OdooConnector service plan on the %s tab.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'<a href="' . esc_url( admin_url( 'admin.php?page=wc-odoo-settings&tab=features' ) ) . '">' . esc_html__( 'Features', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</a>'
		);
	}
	return sprintf(
		/* translators: 1: estimated remaining, 2: monthly service limit, 3: Features tab link */
		__( 'OdooConnector free plan: order sync (with invoicing) — about %1$d of %2$d order syncs left this month. Product, inventory & customer sync require a Pro plan (limits enforced by the service, not disabled in this plugin). See %3$s.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		(int) $remaining,
		(int) $limit,
		'<a href="' . esc_url( admin_url( 'admin.php?page=wc-odoo-settings&tab=features' ) ) . '">' . esc_html__( 'Features', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</a>'
	);
}

/**
 * Message when the OdooConnector service reports free order allowance exhausted.
 *
 * @return string
 */
function erp7sync_service_quota_exceeded_message() {
	return sprintf(
		/* translators: 1: monthly limit, 2: Features tab link */
		__( 'OdooConnector reports you have used the free allowance of %1$d order syncs for this month. Subscribe on the %2$s tab for a paid service plan, or wait until next month.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		erp7sync_get_lite_order_sync_monthly_limit(),
		'<a href="' . esc_url( admin_url( 'admin.php?page=wc-odoo-settings&tab=features' ) ) . '">' . esc_html__( 'Features', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</a>'
	);
}

/**
 * Whether the middleware API confirms an active paid subscription for this site.
 *
 * Unlike erp7sync_has_active_subscription(), this does not use local DB fallback so auth
 * can still send plan_type "free" when WordPress has stale billing data.
 *
 * @return bool
 */
function erp7sync_has_middleware_confirmed_subscription() {
	if ( ! class_exists( 'ERP7Sync_Middleware_API' ) || ! class_exists( 'ERP7Sync_Subscription_Manager' ) ) {
		return false;
	}
	$middleware_api = new ERP7Sync_Middleware_API();
	$manager = new ERP7Sync_Subscription_Manager();
	$response = $middleware_api->get_subscription_status( site_url() );
	$data = $manager->normalize_subscription_data( $response );
	if ( empty( $data['contract_id'] ) ) {
		return false;
	}
	return $manager->is_subscription_active( $data );
}

/**
 * Plan type sent to the middleware on auth when no paid subscription is active.
 *
 * @return string Empty when paid/Pro; otherwise typically "free".
 */
function erp7sync_get_auth_plan_type() {
	if ( erp7sync_is_pro_active() || erp7sync_has_middleware_confirmed_subscription() ) {
		return '';
	}
	return apply_filters( 'erp7sync_auth_plan_type', 'free' );
}

/**
 * User-facing message when middleware requires a subscription before connecting.
 *
 * @param string $middleware_url Connector server URL shown in the error.
 * @return string
 */
function erp7sync_subscription_required_message( $middleware_url = '' ) {
	$middleware_url = is_string( $middleware_url ) ? trim( $middleware_url ) : '';
	if ( '' === $middleware_url && function_exists( 'erp7sync_get_connector_api_url' ) ) {
		$middleware_url = erp7sync_get_connector_api_url();
	}
	if ( '' === $middleware_url && defined( 'ERP7SYNC_MIDDLEWARE_URL' ) ) {
		$middleware_url = ERP7SYNC_MIDDLEWARE_URL;
	}
	return sprintf(
		/* translators: 1: connector server URL, 2: Features tab link */
		__( 'The connector server (%1$s) rejected authentication. Check your connection settings or manage billing on the %2$s tab.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		$middleware_url ? $middleware_url : __( 'connector server', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'<a href="' . esc_url( admin_url( 'admin.php?page=wc-odoo-settings&tab=features' ) ) . '">' . esc_html__( 'Features', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</a>'
	);
}

/**
 * Stop an AJAX handler when the requested feature is not available.
 *
 * @param string $feature Feature key.
 * @return void
 */
function erp7sync_ajax_deny_unless_feature( $feature ) {
	// No lock in this plugin's own code (erp7sync_can_use_feature defaults to
	// true); the Pro add-on filters the check to mirror service entitlement.
	if ( erp7sync_can_use_feature( $feature ) ) {
		return;
	}
	wp_send_json_error(
		array(
			'message' => __( 'This feature requires an active OdooConnector plan. See the Features tab to subscribe.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'code'    => 'subscription_required',
		),
		403
	);
}

/**
 * Whether a WP_Error / message indicates order sync quota exhaustion.
 *
 * @param mixed $error WP_Error, array, or string.
 * @return bool
 */
function erp7sync_is_service_quota_error( $error ) {
	$code    = '';
	$message = '';
	if ( is_wp_error( $error ) ) {
		$code    = (string) $error->get_error_code();
		$message = (string) $error->get_error_message();
		$data    = $error->get_error_data();
		if ( is_array( $data ) ) {
			if ( ! empty( $data['code'] ) ) {
				$code = (string) $data['code'];
			}
			if ( ! empty( $data['error'] ) ) {
				$code = (string) $data['error'];
			}
		}
	} elseif ( is_array( $error ) ) {
		$code    = isset( $error['code'] ) ? (string) $error['code'] : ( isset( $error['error'] ) ? (string) $error['error'] : '' );
		$message = isset( $error['message'] ) ? (string) $error['message'] : '';
	} elseif ( is_string( $error ) ) {
		$message = $error;
	}
	$haystack = strtolower( $code . ' ' . $message );
	return false !== strpos( $haystack, 'quota_exceeded' )
		|| false !== strpos( $haystack, 'free order sync' )
		|| false !== strpos( $haystack, 'order sync quota' )
		|| false !== strpos( $haystack, 'lite order sync' );
}

/**
 * Build a link to a record in the Odoo web UI.
 *
 * Odoo 17+ uses the new-style /odoo/{app}/{id} URLs for sale orders; older
 * versions (and unknown versions) use the /web#id= form URL, which modern
 * Odoo still redirects correctly.
 *
 * @param int    $record_id Odoo record id.
 * @param string $model     Odoo model, e.g. 'sale.order'.
 * @return string URL, or '' when the Odoo URL is not configured or the id is invalid.
 */
function erp7sync_get_odoo_record_url( $record_id, $model = 'sale.order' ) {
	$record_id = absint( $record_id );
	$base      = untrailingslashit( trim( (string) erp7sync_get_setting( 'odoo_url' ) ) );

	if ( ! $record_id || '' === $base ) {
		return '';
	}

	$version_raw = (string) erp7sync_get_setting( 'version' );
	if ( '' === $version_raw ) {
		$version_raw = (string) get_option( 'erp7sync_version', get_option( 'erp7sync_odoo_version', '' ) );
	}
	$version = (float) $version_raw;

	if ( $version >= 17 && 'sale.order' === $model ) {
		$url = $base . '/odoo/sales/' . $record_id;
	} else {
		$url = $base . '/web#id=' . $record_id . '&model=' . rawurlencode( $model ) . '&view_type=form';
	}

	/**
	 * Filter the Odoo web UI URL for a record.
	 *
	 * @param string $url       Built URL.
	 * @param int    $record_id Odoo record id.
	 * @param string $model     Odoo model.
	 */
	return apply_filters( 'erp7sync_odoo_record_url', $url, $record_id, $model );
}
