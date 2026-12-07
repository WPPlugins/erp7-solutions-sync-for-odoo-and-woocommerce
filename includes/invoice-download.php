<?php
/**
 * "Download invoice" in My Account: the Odoo invoice of a customer's order.
 *
 * Stores create invoices in Odoo, and their customers could not get them: the
 * PDF lives in Odoo, which customers never see. With "Invoices in My Account"
 * on (Orders tab), an order that is in Odoo and invoiced, or completed, offers
 * the invoice in My Account. The PDF comes from the connector, which fetches
 * it from the store's Odoo; nothing about Odoo reaches the customer's browser
 * but the file.
 *
 * @package ERP7Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Whether the current visitor can download this order's invoice.
 *
 * Off unless the store turned it on; then only for the order's own logged-in
 * customer, only for an order in Odoo, and only once it is invoiced (by the
 * plugin) or completed (whose invoice may have been made in Odoo itself).
 *
 * @param WC_Order|false|null $order Order.
 * @return bool
 */
function erp7sync_invoice_download_available( $order ) {
	if ( ! $order || ! is_a( $order, 'WC_Order' ) || ! is_user_logged_in() ) {
		return false;
	}
	$settings = get_option( 'erp7sync_integration_settings', array() );
	if ( 'yes' !== ( is_array( $settings ) && isset( $settings['order_invoice_my_account'] ) ? $settings['order_invoice_my_account'] : 'no' ) ) {
		return false;
	}
	if ( (int) $order->get_customer_id() !== get_current_user_id() ) {
		return false;
	}
	if ( absint( erp7sync_get_order_meta( $order, '_erp7sync_order_id', true ) ) < 1 ) {
		return false;
	}
	return absint( erp7sync_get_order_meta( $order, '_erp7sync_invoice_id', true ) ) > 0 || $order->has_status( 'completed' );
}

/**
 * The download link for an order's invoice: the customer's own My Account
 * orders page, with the order and a nonce tied to that order and customer.
 *
 * @param WC_Order $order Order.
 * @return string
 */
function erp7sync_invoice_download_url( $order ) {
	$base = function_exists( 'wc_get_account_endpoint_url' ) ? wc_get_account_endpoint_url( 'orders' ) : home_url( '/' );
	return add_query_arg(
		array(
			'erp7sync_invoice' => $order->get_id(),
			'_wpnonce'         => wp_create_nonce( 'erp7sync_invoice_' . $order->get_id() ),
		),
		$base
	);
}

/**
 * Ask the connector for the order's invoice PDF.
 *
 * @param WC_Order $order Order.
 * @return array{data:string,filename:string}|WP_Error
 */
function erp7sync_invoice_download_fetch( $order ) {
	$odoo_order = absint( erp7sync_get_order_meta( $order, '_erp7sync_order_id', true ) );
	$result     = erp7sync_connector_request( 'POST', 'orders/invoice-pdf', array( 'odoo_order_id' => $odoo_order ), 45 );
	$not_ready  = __( 'Your invoice is not ready yet. Please check again later.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
	if ( is_wp_error( $result ) ) {
		return new WP_Error( 'unavailable', __( 'Your invoice could not be fetched right now. Please try again in a few minutes.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
	}
	if ( 404 === (int) $result['code'] ) {
		return new WP_Error( 'no_invoice', $not_ready );
	}
	$data   = is_array( $result['data'] ) ? $result['data'] : array();
	$binary = isset( $data['content_base64'] ) ? base64_decode( (string) $data['content_base64'], true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- The PDF arrives base64-encoded in JSON.
	if ( 200 !== (int) $result['code'] || ! is_string( $binary ) || 0 !== strpos( $binary, '%PDF' ) ) {
		return new WP_Error( 'unavailable', __( 'Your invoice could not be fetched right now. Please try again in a few minutes.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
	}
	$filename = isset( $data['filename'] ) ? sanitize_file_name( (string) $data['filename'] ) : '';
	if ( '' === $filename || '.pdf' !== strtolower( substr( $filename, -4 ) ) ) {
		/* translators: %s: order number */
		$filename = sanitize_file_name( sprintf( __( 'invoice-%s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $order->get_order_number() ) ) . '.pdf';
	}
	return array(
		'data'     => $binary,
		'filename' => $filename,
	);
}

/**
 * The Download invoice button in the My Account orders list.
 *
 * @param array    $actions Row actions.
 * @param WC_Order $order   Order.
 * @return array
 */
function erp7sync_invoice_download_order_action( $actions, $order ) {
	if ( erp7sync_invoice_download_available( $order ) ) {
		$actions['erp7sync-invoice'] = array(
			'url'  => erp7sync_invoice_download_url( $order ),
			'name' => __( 'Download invoice', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		);
		erp7sync_invoice_download_seen( 'actions', $order->get_id(), true );
	}
	return $actions;
}
add_filter( 'woocommerce_my_account_my_orders_actions', 'erp7sync_invoice_download_order_action', 10, 2 );

/**
 * What this request has seen of an order's invoice button.
 *
 * WooCommerce 9+ lists an order's actions, ours included, in an Actions row
 * of the order's own page: its template asks for them just before the order
 * table. Older WooCommerce, and themes with their own copy of the template,
 * have no such row and need the button after the table. 'actions' notes that
 * the actions were asked for; 'table' that it happened for the table now
 * being shown.
 *
 * @param string    $what     'actions' or 'table'.
 * @param int       $order_id Order ID.
 * @param bool|null $value    New value, or null to read.
 * @return bool
 */
function erp7sync_invoice_download_seen( $what, $order_id, $value = null ) {
	static $seen = array();
	if ( null !== $value ) {
		$seen[ $what ][ $order_id ] = (bool) $value;
	}
	return ! empty( $seen[ $what ][ $order_id ] );
}

/**
 * Before the order table: whether its template has just listed the invoice
 * with the order's actions. Cleared, so a later table of the same order is
 * judged by what its own template does.
 *
 * @param WC_Order $order Order.
 * @return void
 */
function erp7sync_invoice_download_before_table( $order ) {
	if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
		return;
	}
	erp7sync_invoice_download_seen( 'table', $order->get_id(), erp7sync_invoice_download_seen( 'actions', $order->get_id() ) );
	erp7sync_invoice_download_seen( 'actions', $order->get_id(), false );
}
add_action( 'woocommerce_order_details_before_order_table', 'erp7sync_invoice_download_before_table', 1 );

/**
 * The same button on the order's own page, where the table above it does
 * not already list it.
 *
 * @param WC_Order $order Order.
 * @return void
 */
function erp7sync_invoice_download_order_button( $order ) {
	if ( ! erp7sync_invoice_download_available( $order ) || erp7sync_invoice_download_seen( 'table', $order->get_id() ) ) {
		return;
	}
	echo '<p class="erp7sync-invoice-download"><a class="woocommerce-button button" href="' . esc_url( erp7sync_invoice_download_url( $order ) ) . '">'
		. esc_html__( 'Download invoice', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</a></p>';
}
add_action( 'woocommerce_order_details_after_order_table', 'erp7sync_invoice_download_order_button', 20 );

/**
 * Serve the PDF when the customer follows the link. Checked in this order:
 * the nonce (a link this site made for this customer and order), then that
 * the customer may have this order's invoice at all.
 *
 * @return void
 */
function erp7sync_invoice_download_handle() {
	if ( ! isset( $_GET['erp7sync_invoice'] ) ) {
		return;
	}
	$order_id = absint( wp_unslash( $_GET['erp7sync_invoice'] ) );
	$nonce    = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
	$back     = function_exists( 'wc_get_account_endpoint_url' ) ? wc_get_account_endpoint_url( 'orders' ) : home_url( '/' );
	if ( ! $order_id || ! wp_verify_nonce( $nonce, 'erp7sync_invoice_' . $order_id ) ) {
		wp_safe_redirect( $back );
		exit;
	}
	$order = wc_get_order( $order_id );
	if ( ! erp7sync_invoice_download_available( $order ) ) {
		wp_safe_redirect( $back );
		exit;
	}
	$pdf = erp7sync_invoice_download_fetch( $order );
	if ( is_wp_error( $pdf ) ) {
		if ( function_exists( 'wc_add_notice' ) ) {
			wc_add_notice( $pdf->get_error_message(), 'error' );
		}
		wp_safe_redirect( $order->get_view_order_url() );
		exit;
	}
	nocache_headers();
	header( 'Content-Type: application/pdf' );
	header( 'Content-Disposition: attachment; filename="' . $pdf['filename'] . '"' );
	header( 'Content-Length: ' . strlen( $pdf['data'] ) );
	header( 'X-Content-Type-Options: nosniff' );
	echo $pdf['data']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary PDF, checked to start with %PDF.
	exit;
}
add_action( 'template_redirect', 'erp7sync_invoice_download_handle' );
