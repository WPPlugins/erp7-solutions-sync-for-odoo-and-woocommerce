<?php
/**
 * Pro batch sync AJAX (products / customers).
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ERP7Sync_Pro_Batch_Processor {

	public function __construct() {
		add_action( 'wp_ajax_erp7sync_batch_sync_products', array( $this, 'ajax_batch_sync_products' ) );
		add_action( 'wp_ajax_erp7sync_batch_sync_customers', array( $this, 'ajax_batch_sync_customers' ) );
	}

	public function ajax_batch_sync_products() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
		if ( ! class_exists( 'ERP7Sync_Product_Sync' ) ) {
			wp_send_json_error( array( 'message' => __( 'Product sync unavailable', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
		$product_sync = new ERP7Sync_Product_Sync();
		$results = $product_sync->sync_all_products();
		wp_send_json_success( array( 'results' => $results ) );
	}

	public function ajax_batch_sync_customers() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
		if ( ! class_exists( 'ERP7Sync_Customer_Sync' ) ) {
			wp_send_json_error( array( 'message' => __( 'Customer sync unavailable', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
		$customer_sync = new ERP7Sync_Customer_Sync();
		$customer_ids = isset( $_POST['customer_ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['customer_ids'] ) ) : array();
		$results = $customer_sync->batch_sync_customers( $customer_ids );
		wp_send_json_success( array( 'results' => $results ) );
	}
}
