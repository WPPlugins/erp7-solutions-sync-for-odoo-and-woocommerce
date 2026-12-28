<?php
/**
 * Where each setting lives on the plugin's own settings screens.
 *
 * The connector shows a store's reported settings to support, and a flat list
 * of 300 option names is not something you can read next to a merchant saying
 * "imports stopped last Tuesday". This map lets that view be laid out the way
 * the merchant's own screen is — same tabs, same sub-tabs, same sections, same
 * labels — so the two people on the call are looking at the same thing.
 *
 * It travels with the settings rather than living in the connector, because the
 * screens it describes are here. A setting moved between tabs would otherwise
 * keep rendering in its old place until somebody noticed, which for a support
 * tool means nobody notices.
 *
 * The keys are FORM FIELD NAMES, which is what identifies a setting on screen.
 * How the value is stored is a separate question the connector answers by
 * looking in the settings blob, in the standalone option, and finally at the
 * `_has_…` presence flag for a credential.
 *
 * Kept in step by tests/suites/settings-layout.php, which fails when a field
 * is rendered by a settings screen and not described here.
 *
 * @package ERP7Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The settings screens, in the order the plugin renders them.
 *
 * @return array[] key => array( tab, subtab, section, label )
 */
function erp7sync_settings_layout() {
	$import = __( 'Import from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
	$export = __( 'Export to Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' );

	$layout = array();

	// A field is usually stored under its own name minus the prefix, so only the
	// handful that are not say where their value lives: pass array( label,
	// storage key ) instead of a plain label. Guessing would be worse than
	// saying nothing — a value shown against the wrong label is a support
	// answer that is confidently wrong.
	$add = static function ( $tab, $subtab, $section, array $fields ) use ( &$layout ) {
		foreach ( $fields as $key => $label ) {
			$entry = array(
				'tab'     => $tab,
				'subtab'  => $subtab,
				'section' => $section,
				'label'   => is_array( $label ) ? $label[0] : $label,
			);
			if ( is_array( $label ) && isset( $label[1] ) ) {
				$entry['key'] = $label[1];
			}
			$layout[ $key ] = $entry;
		}
	};

	$add( 'Products', 'Product Sync', $import, array(
		'erp7sync_product_sync_enabled'                 => __( 'Enable Product Import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_realtime_products_enabled'            => __( 'Real-Time Product Sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_product_import_enabled'               => __( 'Enable Product Import Cron', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		// Written as product_import_frequency; the field kept its older name.
		'erp7sync_product_sync_frequency'               => array( __( 'Sync Frequency', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), 'product_import_frequency' ),
		'erp7sync_product_import_batch_size'            => __( 'Batch Size', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_product_import_update'                => __( 'Update Products', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_product_import_update_name'           => __( 'Update Product Names', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_product_import_update_fields'         => __( 'Fields to Update', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_product_import_hide_zero_price'       => __( 'Hide Products Priced 0', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_product_import_inactive'              => __( 'Import Archived Products', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_product_import_categories'            => __( 'Import Categories', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_product_import_selected_categories_only' => __( 'Only the Selected Categories', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_product_import_ecommerce_categories'  => __( 'Import eCommerce Categories', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_product_import_extra_category_field'  => __( 'Extra Category Field', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_product_import_tags'                  => __( 'Import Tags', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_product_import_extra_tags'            => __( 'Add Tags on Import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_product_import_exclude_tags'          => __( 'Exclude Products by Tags', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_product_import_attributes_as'         => __( 'Import Variant Attributes as', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_product_import_include_description'   => __( 'Include Description', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_product_import_include_other_data'    => __( 'Include Other Product Data', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_product_import_internal_notes'        => __( 'Publish Odoo internal notes', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_product_import_ecommerce_description' => __( 'Import eCommerce Description', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_product_import_translations'          => __( 'Translations', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_product_import_translation_langs'     => __( 'Translation languages', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_product_import_exclude_categories'    => __( 'Exclude Products by Categories', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_product_import_exclude_template_ids'  => __( 'Exclude Products by Odoo ID', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_product_import_ready_field'           => __( 'Only import products marked ready in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
	) );

	$add( 'Products', 'Product Sync', $export, array(
		'erp7sync_auto_sync_products'                => __( 'Enable Product Export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_product_export_on_save'            => __( 'Export as products are saved', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_product_export_price'              => __( 'Export Price', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_product_export_update_price'       => __( 'Update price on existing products', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_product_export_inactive'           => __( 'Export Unpublished Products', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_product_export_categories'         => __( 'Export Product Categories', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_product_export_tags'               => __( 'Export Product Tags', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_product_export_extra_tags'         => __( 'Add Tags on Export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_product_export_exclude_tags'       => __( 'Exclude Products by Tags', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_product_export_exclude_categories' => __( 'Exclude Products by Categories', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_product_export_exclude_ids'        => __( 'Exclude Products by ID', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
	) );

	$add( 'Products', 'Inventory', $import, array(
		'erp7sync_inventory_sync_enabled'        => __( 'Enable Inventory Sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_product_import_update_stocks'  => __( 'Enable Stock Sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_realtime_stock_enabled'        => __( 'Real-Time Stock', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_product_import_update_price'   => __( 'Enable Price Sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_group_prices'                  => __( 'Prices by customer group', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		// One control saves both stock_update_frequency and price_update_frequency.
		'erp7sync_inventory_sync_frequency'      => array( __( 'Sync Frequency', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), 'stock_update_frequency' ),
		'erp7sync_inventory_sync_quantity_type'  => __( 'Choose Quantity Type to Sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_inventory_sync_skip_zero_qty'  => __( 'Do not sync Zero Qty', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_inventory_sync_categories'     => __( 'Sync Inventory by Category', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_inventory_sync_warehouses'     => __( 'Select Warehouses', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_inventory_update_stock_status' => __( 'Update Stock Status', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		// Rendered on this screen but stored by WooCommerce, under its own
		// option name — so it says where its value lives rather than letting
		// support look for an erp7sync option that does not exist.
		'erp7sync_hide_out_of_stock_items'       => array(
			__( 'Hide Out of Stock Products', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'woocommerce_hide_out_of_stock_items',
		),
		'erp7sync_inventory_backorder_status'    => __( 'Backorder Status', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_stock_override_manage_stock'   => __( 'Override Manage Stock', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_stock_let_odoo_decide'         => __( 'Let Odoo Decide Availability', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
	) );

	$add( 'Products', 'Inventory', $export, array(
		'erp7sync_product_export_stock' => __( 'Export Stock', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
	) );

	$add( 'Products', 'Media', $import, array(
		'erp7sync_product_import_include_images'    => __( 'Include Images', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_product_import_image_size'        => __( 'Image size', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_product_import_ecommerce_gallery' => __( 'Import eCommerce Media (product gallery)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
	) );

	$add( 'Products', 'Media', $export, array(
		'erp7sync_product_export_images'        => __( 'Export Product Images', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_product_export_gallery'       => __( 'Export Product Gallery', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_product_export_images_update' => __( 'Update Images on Re-export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
	) );

	// Labels for the checkbox GROUPS say what the group is for. On screen each
	// box carries only its own status name ("Pending payment"), which read on
	// its own in a support view would describe the wrong thing entirely.
	$add( 'Orders', '', __( 'Export orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), array(
		'erp7sync_order_wc_to_odoo_enabled'               => __( 'Enable order export from WooCommerce to Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_export_on_checkout'               => __( 'Export orders to Odoo at checkout', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_checkout_export_statuses'               => __( 'Order statuses exported at checkout', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_export_order_status'                    => __( 'Order statuses exported to Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_resend_fields_on_status'          => __( 'Update Odoo when the status changes', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_export_cron_enabled'              => __( 'Enable scheduled order export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_export_frequency'                 => __( 'Scheduled export frequency', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_use_wc_order_number'              => __( 'Use the WooCommerce order number in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_wc_number_prefix'                 => __( 'Order number prefix', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_wc_number_suffix'                 => __( 'Order number suffix', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_export_invoice'                   => __( 'Export Invoice', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_invoice_create_for'               => __( 'Create an invoice for these order statuses', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_force_invoice_date_to_order_date' => __( 'Date the invoice with the order date instead of today', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_invoice_my_account'               => __( 'Invoices in My Account', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_mark_invoice_paid'                => __( 'Register Payment', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_invoice_paid_for_statuses'        => __( 'Register payment for these order statuses', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_refund_sync_enabled'              => __( 'Enable Refund Order Sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_refund_auto_post'                 => __( 'Automatically post credit notes after creation', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_refund_auto_reconcile'            => __( 'Automatically reconcile credit notes with original invoices', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_export_start_date'                => __( 'Export orders from', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_export_end_date'                  => __( 'Export orders to', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_creation_state'                   => __( 'Odoo Order Creation State', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_sync_payment_method_as_line'      => __( 'Sync Payment Method as Line Item', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_export_fees'                     => __( 'Send Fees to Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_default_shipping_product'         => __( 'Shipping product', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_default_discount_product'         => __( 'Discount product', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_map_discount_to_product_line'     => __( 'Discount the product lines instead', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_line_tax_from_wc'                 => __( 'VAT from WooCommerce on each line', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_tax_rate_map'                     => __( 'Odoo tax for each WooCommerce rate', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_map_to_single_customer'           => __( 'Map Orders to Single Odoo Customer', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_single_customer_type'             => __( 'Which orders to map to that customer', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_single_customer_email'            => __( 'Odoo Customer Email', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_ship_warehouse'                   => __( 'Warehouse that ships orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_sales_team'                       => __( 'Sales Team Mapping', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_shipping_carrier_map'             => __( 'Shipping carriers', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_tracking_sync'                    => __( 'Send shipment tracking to Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_tracking_source'                  => __( 'Tracking comes from', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_tracking_meta_keys'               => __( 'Custom tracking fields', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_tracking_note_line'               => __( 'Tracking as a note line', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_tracking_validate'                => __( 'Mark the Odoo delivery done', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_shipment_import'                  => __( 'Get shipping status from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_shipment_complete'                => __( 'Complete shipped orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
	) );

	$add( 'Orders', '', __( 'Import orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), array(
		'erp7sync_order_odoo_to_wc_enabled'      => __( 'Enable order import from Odoo to WooCommerce', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_import_create_customer'  => __( 'Create customer accounts on import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_import_enabled'          => __( 'Enable scheduled order import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_import_frequency'        => __( 'Import Frequency', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_import_batch_size'       => __( 'Batch Size', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_sync_tax_included'       => __( 'Odoo prices include tax', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_import_start_date'       => __( 'Import orders from', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_import_end_date'         => __( 'Import orders to', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_status_sync_enabled'     => __( 'Sync order status from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_status_mapping'          => __( 'Odoo status → WooCommerce status', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		// Kept in its own option, which is where the cron and the older
		// Import screen read it from; this tab is just where it is switched.
		'erp7sync_import_refunds_toggle'         => array( __( 'Import refunds', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), 'erp7sync_import_refunds' ),
	) );

	// The import half had a flow since August and no screen at all; its switch
	// and interval were only on the hidden Import tab until they were surfaced
	// here, so the support view should show them under Customers now.
	$add( 'Customers', '', __( 'Customer import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), array(
		'erp7sync_import_customers_toggle'  => array( __( 'Enable Customer Import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), 'erp7sync_import_customers' ),
		'erp7sync_import_customers_interval' => __( 'Import Frequency', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_customer_import_addresses' => __( 'Import addresses', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		// Not a control — state. Support asking "why has it stopped finding
		// customers?" wants to see how far the walk has got.
		'erp7sync_customer_import_cursor'    => __( 'Imported up to Odoo partner id (read-only)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
	) );

	$add( 'Customers', '', __( 'Customer export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), array(
		'erp7sync_customer_export_enabled'              => __( 'Enable Customer Export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_customer_match_by_phone'              => __( 'Match Customers by Phone', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_export_without_email'           => __( 'Export Orders Without an Email', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_customer_company_from_billing'        => __( 'Invoice the billing company', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_customer_vat_meta_key'                => __( 'VAT number field', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_customer_update_to_odoo_on_wc_update' => __( 'Update Odoo when customer is updated', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_customer_export_roles'                => __( 'Customer roles to export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_customer_export_guest'                => __( 'Export guest customers', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		// The same switch under its older option name, which some stores still
		// carry. Labelled apart so two identical rows do not look like a bug.
		'erp7sync_export_guest_customers'               => __( 'Export guest customers (legacy option)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
	) );

	$add( 'Settings', 'Connection', __( 'Odoo credentials', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), array(
		'erp7sync_odoo_url'           => __( 'Odoo URL', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_database'           => __( 'Database name', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_password'           => __( 'API key (Odoo 19+)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_username'           => __( 'Username (not used on Odoo 20)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_log_level'          => __( 'Log level', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_debug_mode'         => __( 'Enable debug logging', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_notification_email' => __( 'Notification email', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_api_url'            => __( 'Connector URL', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
	) );

	$add( 'Settings', 'Configuration', __( 'Defaults used when syncing', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), array(
		'erp7sync_company_mode'         => __( 'Company access', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_company'              => __( 'Company', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_warehouse'            => __( 'Warehouse', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_price_list'           => __( 'Price list', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_sku_mapping'          => __( 'SKU mapping', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_odoo_lang'            => __( 'Odoo language', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_invoice_journal'      => __( 'Sale invoice journal', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_default_tax'          => __( 'Order tax', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_shipping_tax'         => __( 'Shipping tax', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_use_fiscal_positions' => __( 'Fiscal positions', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_fiscal_position'      => __( 'Fiscal position', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
	) );

	// Two screens that are reachable at ?tab=import and ?tab=export but absent
	// from the navigation. Their settings are still read by the cron, so a store
	// can be behaving according to a page its own admin cannot find — which is
	// precisely the sort of thing support is called about, and precisely why
	// they are shown here rather than left out as legacy.
	$hidden = __( 'Reachable by URL, not in the plugin navigation', 'erp7-solutions-sync-for-odoo-and-woocommerce' );

	$add( 'Hidden screens', 'Import', $hidden, array(
		'erp7sync_auto_import_products'          => __( 'Automatically import products from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_import_interval'               => __( 'Import Interval', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_import_batch_size'             => __( 'Batch Size', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_import_update_price'           => __( 'Synchronize product prices from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_import_update_stock'           => __( 'Synchronize product stock levels from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_import_exclude_description'    => __( 'Do not import product descriptions', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_import_exclude_categories'     => __( 'Exclude Categories', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_import_categories'             => __( 'Import product categories from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_import_categories_interval'    => __( 'Category Sync Frequency', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_import_attributes'             => __( 'Import product attributes from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_import_attributes_interval'    => __( 'Attribute Sync Frequency', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_import_order_status'           => __( 'Update WooCommerce order statuses from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_import_order_status_interval'  => __( 'Order Status Sync Frequency', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_import_customers'              => __( 'Import customers from Odoo to WooCommerce', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_import_customers_interval'     => __( 'Customer Sync Frequency', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_import_refunds'                => __( 'Import refunded orders from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_import_refunds_interval'       => __( 'Refund Sync Frequency (unused — refunds run with the order import)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_import_coupons'                => __( 'Import coupons from Odoo to WooCommerce', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_import_coupons_interval'       => __( 'Coupon Sync Frequency', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
	) );

	$add( 'Hidden screens', 'Export', $hidden, array(
		'erp7sync_auto_export_orders'       => __( 'Automatically export orders to Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_auto_export_customers'    => __( 'Automatically export customers to Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'erp7sync_order_default_warehouse'  => __( 'Default warehouse for exported orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
	) );

	// One checkbox rendered on each Field mapping tab, stored as a map of
	// record type to yes/no. Support needs it because the mapping rows are kept
	// while it is off and simply not applied — a store whose mapped field
	// "stopped working" is usually this, and without it the support view showed
	// the rules with nothing saying whether they run.
	$add( 'Field mapping', '', __( 'Custom field mapping', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), array(
		'erp7sync_field_map_enabled' => array(
			__( 'Use custom mapping (per record type)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'field_map_enabled',
		),
	) );

	/**
	 * Filter the settings layout sent for support.
	 *
	 * @param array $layout key => array( tab, subtab, section, label ).
	 */
	return (array) apply_filters( 'erp7sync_settings_layout', $layout );
}
