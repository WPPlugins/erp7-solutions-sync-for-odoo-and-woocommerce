<?php
/**
 * Health → Compare with Odoo.
 *
 * Lists the products whose stock or price in WooCommerce differs from what the
 * stock and price sync would write from Odoo, and fixes them on request.
 *
 * It answers support's first question ("do the store and Odoo disagree, and
 * about what?") from the store's own screen. Nothing is invented here: Odoo is
 * read with the sync's own request, and the differences come from the sync's
 * own apply run without saving, so the screen can never disagree with what the
 * next sync would do.
 *
 * @package ERP7Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Whether the stock and the price are synced, as the scheduled run decides it.
 *
 * @return array{stock:bool,price:bool}
 */
function erp7sync_compare_switches() {
	$settings = get_option( 'erp7sync_integration_settings', array() );
	$settings = is_array( $settings ) ? $settings : array();
	$stock    = ( $settings['product_import_update_stocks'] ?? 'no' ) === 'yes';
	$price    = ( $settings['product_import_update_price'] ?? 'no' ) === 'yes'
		|| ( $stock && ( $settings['stock_sync_update_price'] ?? 'no' ) === 'yes' );
	return array(
		'stock' => $stock,
		'price' => $price,
	);
}

/**
 * The products the stock and price sync covers, by Odoo template.
 *
 * The same set the scheduled run picks: synced products (and drafts held for a
 * price), narrowed by "Sync Inventory by Category". Products the merchant
 * excluded from sync are left out and counted: the sync leaves them alone on
 * purpose, so a difference there is not something to fix.
 *
 * @return array{targets:array<int,int>,excluded:int,filtered:int} targets maps template id to product id.
 */
function erp7sync_compare_targets() {
	$settings = get_option( 'erp7sync_integration_settings', array() );
	$settings = is_array( $settings ) ? $settings : array();
	$cats     = array_values( array_filter( array_map( 'intval', (array) ( $settings['inventory_sync_categories'] ?? array() ) ) ) );
	$ids      = function_exists( 'erp7sync_inventory_sync_product_ids' ) ? erp7sync_inventory_sync_product_ids() : array();

	// One query for every product's meta instead of three per product.
	if ( ! empty( $ids ) ) {
		update_meta_cache( 'post', $ids );
	}

	$targets  = array();
	$excluded = 0;
	$filtered = 0;
	foreach ( $ids as $product_id ) {
		$template_id = absint( get_post_meta( $product_id, '_odoo_product_id', true ) );
		if ( ! $template_id ) {
			continue;
		}
		if ( ! empty( $cats ) ) {
			$category = (int) get_post_meta( $product_id, '_odoo_category_id', true );
			if ( ! $category || ! in_array( $category, $cats, true ) ) {
				$filtered++;
				continue;
			}
		}
		if ( 'yes' === get_post_meta( $product_id, '_exclude_from_odoo', true ) ) {
			$excluded++;
			continue;
		}
		if ( ! isset( $targets[ $template_id ] ) ) {
			$targets[ $template_id ] = (int) $product_id;
		}
	}

	return array(
		'targets'  => $targets,
		'excluded' => $excluded,
		'filtered' => $filtered,
	);
}

/**
 * A field's name, as the screen shows it.
 *
 * @param string $field WooCommerce product prop.
 * @return string
 */
function erp7sync_compare_field_label( $field ) {
	$labels = array(
		'regular_price'  => __( 'Price', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'sale_price'     => __( 'Sale price', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'stock_quantity' => __( 'Stock', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'stock_status'   => __( 'Stock status', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'manage_stock'   => __( 'Track stock', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'backorders'     => __( 'Backorders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'status'         => __( 'Published', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
	);
	return isset( $labels[ $field ] ) ? $labels[ $field ] : $field;
}

/**
 * A field's value, as the screen shows it.
 *
 * @param string $field WooCommerce product prop.
 * @param string $value Raw value.
 * @return string Plain text.
 */
function erp7sync_compare_value_text( $field, $value ) {
	$value = (string) $value;
	if ( '' === $value ) {
		return '—';
	}
	switch ( $field ) {
		case 'regular_price':
		case 'sale_price':
			return is_numeric( $value ) && function_exists( 'wc_price' )
				? html_entity_decode( wp_strip_all_tags( wc_price( (float) $value ) ), ENT_QUOTES, 'UTF-8' )
				: $value;
		case 'stock_quantity':
			return is_numeric( $value ) ? (string) ( 0 + $value ) : $value;
		case 'stock_status':
			$options = function_exists( 'wc_get_product_stock_status_options' ) ? wc_get_product_stock_status_options() : array();
			return isset( $options[ $value ] ) ? $options[ $value ] : $value;
		case 'backorders':
			$options = function_exists( 'wc_get_product_backorder_options' ) ? wc_get_product_backorder_options() : array();
			return isset( $options[ $value ] ) ? $options[ $value ] : $value;
		case 'manage_stock':
			return 'yes' === $value ? __( 'Yes', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) : __( 'No', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		case 'status':
			return 'publish' === $value ? __( 'Yes', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) : __( 'No (draft)', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
	}
	return $value;
}

/**
 * Compare (or fix) a batch of templates against Odoo.
 *
 * One request to the connector for the whole batch, answered at once rather
 * than queued, so the screen has its answer when the request returns. A fix
 * reads Odoo again rather than trusting the figures on screen, which may be
 * minutes old, writes through the sync's own apply, then compares once more so
 * the answer says what is still different.
 *
 * @param int[]  $template_ids Odoo product.template ids.
 * @param string $mode         'compare' or 'fix'.
 * @return array|WP_Error {items, problems, notes, fixed}
 */
function erp7sync_compare_templates( array $template_ids, $mode = 'compare' ) {
	$switches = erp7sync_compare_switches();
	if ( ! $switches['stock'] && ! $switches['price'] ) {
		return new WP_Error(
			'erp7sync_compare_nothing_synced',
			__( 'Stock sync and price sync are both off, so the sync would change nothing. Turn one on under Products → Inventory to compare.', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
		);
	}

	$template_ids = array_values( array_unique( array_filter( array_map( 'absint', $template_ids ) ) ) );
	if ( empty( $template_ids ) ) {
		return array( 'items' => array(), 'problems' => array(), 'notes' => array(), 'fixed' => array() );
	}

	$backend = class_exists( 'ERP7Sync_API' ) ? ( new ERP7Sync_API() )->get_backend() : null;
	if ( ! $backend || ! method_exists( $backend, 'import_inventory_bulk' ) ) {
		return new WP_Error( 'erp7sync_compare_no_backend', __( 'The connection to Odoo is not set up.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
	}

	$settings   = get_option( 'erp7sync_integration_settings', array() );
	$settings   = is_array( $settings ) ? $settings : array();
	$warehouses = isset( $settings['inventory_sync_warehouses'] ) && is_array( $settings['inventory_sync_warehouses'] ) ? $settings['inventory_sync_warehouses'] : array();
	$qty_type   = isset( $settings['inventory_sync_quantity_type'] ) ? (string) $settings['inventory_sync_quantity_type'] : 'available';

	$result = $backend->import_inventory_bulk( $template_ids, $warehouses, $qty_type, 0 );
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	if ( ! empty( $result['queued'] ) ) {
		return new WP_Error( 'erp7sync_compare_queued', __( 'The OdooConnector service queued the request instead of answering it. Try again in a minute.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
	}

	$data  = isset( $result['data'] ) && is_array( $result['data'] ) ? $result['data'] : array();
	$index = erp7sync_index_inventory_bulk_callback( $data );

	$rows = array();
	foreach ( $template_ids as $template_id ) {
		$rows[] = array( 'payload' => array( 'template_id' => $template_id ) );
	}
	erp7sync_prime_inventory_id_maps( $rows, $index );
	$product_map = erp7sync_inventory_id_map( 'product' );

	$items    = array();
	$problems = array();
	$fixed    = array();
	foreach ( $template_ids as $template_id ) {
		$key        = (string) $template_id;
		$product_id = isset( $product_map[ $template_id ] ) ? (int) $product_map[ $template_id ] : 0;
		$name       = $product_id ? wp_strip_all_tags( get_the_title( $product_id ) ) : '';

		if ( isset( $index['ok'][ $key ] ) ) {
			if ( 'fix' === $mode ) {
				$applied = erp7sync_apply_inventory_sync_data( $template_id, $index['ok'][ $key ], $switches['stock'], $switches['price'] );
				if ( is_wp_error( $applied ) ) {
					$problems[] = erp7sync_compare_problem( $template_id, $product_id, $name, $applied->get_error_message() );
					continue;
				}
				$fixed[] = $template_id;
			}
			$pending = erp7sync_apply_inventory_sync_data_unguarded( $template_id, $index['ok'][ $key ], $switches['stock'], $switches['price'], true );
			if ( is_wp_error( $pending ) ) {
				$problems[] = erp7sync_compare_problem( $template_id, $product_id, $name, $pending->get_error_message() );
				continue;
			}
			if ( ! empty( $pending ) ) {
				foreach ( $pending as &$change ) {
					$change['label']      = erp7sync_compare_field_label( $change['field'] );
					$change['store_text'] = erp7sync_compare_value_text( $change['field'], $change['store'] );
					$change['odoo_text']  = erp7sync_compare_value_text( $change['field'], $change['odoo'] );
				}
				unset( $change );
				$items[] = array(
					'template_id' => $template_id,
					'product_id'  => $product_id,
					'name'        => $name,
					'edit_url'    => $product_id ? (string) get_edit_post_link( $product_id, 'raw' ) : '',
					'changes'     => $pending,
				);
			}
		} elseif ( isset( $index['err'][ $key ] ) ) {
			/* translators: %s: the error Odoo gave */
			$problems[] = erp7sync_compare_problem( $template_id, $product_id, $name, sprintf( __( 'Odoo: %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), sanitize_text_field( $index['err'][ $key ] ) ) );
		} else {
			$problems[] = erp7sync_compare_problem( $template_id, $product_id, $name, __( 'Odoo sent no stock or price for this product.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}
	}

	return array(
		'items'    => $items,
		'problems' => $problems,
		'notes'    => isset( $index['notes'] ) ? array_values( array_map( 'sanitize_text_field', (array) $index['notes'] ) ) : array(),
		'fixed'    => $fixed,
	);
}

/**
 * One product the check could not compare, and why.
 *
 * @param int    $template_id Odoo template id.
 * @param int    $product_id  WooCommerce product id, or 0.
 * @param string $name        Product name.
 * @param string $message     Why.
 * @return array
 */
function erp7sync_compare_problem( $template_id, $product_id, $name, $message ) {
	return array(
		'template_id' => (int) $template_id,
		'product_id'  => (int) $product_id,
		'name'        => (string) $name,
		'edit_url'    => $product_id ? (string) get_edit_post_link( $product_id, 'raw' ) : '',
		'message'     => (string) $message,
	);
}

/**
 * One page of the comparison, as the screen asks for it.
 *
 * The screen walks the catalogue a batch at a time, so a large store is never
 * one long request that a host's time limit would cut off.
 *
 * @param int $offset Where this page starts in the list of products.
 * @param int $limit  Products per page.
 * @return array|WP_Error The batch's answer plus total, checked, next, excluded, filtered.
 */
function erp7sync_compare_page( $offset, $limit = 0 ) {
	$limit = (int) $limit > 0 ? (int) $limit : max( 1, min( 200, (int) apply_filters( 'erp7sync_inventory_sync_batch_size', 50 ) ) );
	$found = erp7sync_compare_targets();
	$all   = array_keys( $found['targets'] );
	$total = count( $all );
	$slice = array_slice( $all, max( 0, (int) $offset ), $limit );

	$answer = empty( $slice )
		? array( 'items' => array(), 'problems' => array(), 'notes' => array(), 'fixed' => array() )
		: erp7sync_compare_templates( $slice );
	if ( is_wp_error( $answer ) ) {
		return $answer;
	}

	$checked = min( $total, max( 0, (int) $offset ) + count( $slice ) );
	return array_merge(
		$answer,
		array(
			'total'    => $total,
			'checked'  => $checked,
			'next'     => $checked < $total ? $checked : null,
			'excluded' => $found['excluded'],
			'filtered' => $found['filtered'],
		)
	);
}

/**
 * Whether the current user may run the check, with the answer the screen shows.
 *
 * @return true|WP_Error
 */
function erp7sync_compare_allowed() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return new WP_Error( 'erp7sync_compare_denied', __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
	}
	if ( function_exists( 'erp7sync_can_use_feature' ) && ! erp7sync_can_use_feature( 'inventory' ) ) {
		return new WP_Error( 'erp7sync_compare_plan', __( 'Comparing with Odoo reads stock and prices, which come with a paid plan.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
	}
	return true;
}

/**
 * AJAX: one page of the comparison.
 */
function erp7sync_ajax_compare_with_odoo() {
	check_ajax_referer( 'erp7sync_nonce', 'nonce' );
	$allowed = erp7sync_compare_allowed();
	if ( is_wp_error( $allowed ) ) {
		wp_send_json_error( array( 'message' => $allowed->get_error_message() ) );
	}
	$offset = isset( $_POST['offset'] ) ? absint( wp_unslash( $_POST['offset'] ) ) : 0;
	$page   = erp7sync_compare_page( $offset );
	if ( is_wp_error( $page ) ) {
		wp_send_json_error( array( 'message' => $page->get_error_message() ) );
	}
	wp_send_json_success( $page );
}
add_action( 'wp_ajax_erp7sync_compare_with_odoo', 'erp7sync_ajax_compare_with_odoo' );

/**
 * AJAX: fix the products the merchant picked (at most one batch).
 */
function erp7sync_ajax_compare_fix() {
	check_ajax_referer( 'erp7sync_nonce', 'nonce' );
	$allowed = erp7sync_compare_allowed();
	if ( is_wp_error( $allowed ) ) {
		wp_send_json_error( array( 'message' => $allowed->get_error_message() ) );
	}
	$raw = isset( $_POST['template_ids'] ) ? (array) wp_unslash( $_POST['template_ids'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each id is passed through absint below.
	$ids = array_slice( array_values( array_unique( array_filter( array_map( 'absint', $raw ) ) ) ), 0, 200 );
	if ( empty( $ids ) ) {
		wp_send_json_error( array( 'message' => __( 'No products were chosen to fix.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
	}
	$answer = erp7sync_compare_templates( $ids, 'fix' );
	if ( is_wp_error( $answer ) ) {
		wp_send_json_error( array( 'message' => $answer->get_error_message() ) );
	}
	wp_send_json_success( $answer );
}
add_action( 'wp_ajax_erp7sync_compare_fix', 'erp7sync_ajax_compare_fix' );
