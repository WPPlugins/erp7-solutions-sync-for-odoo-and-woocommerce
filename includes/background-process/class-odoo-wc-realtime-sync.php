<?php
/**
 * Real-Time Sync Background Process
 * Handles real-time synchronization of products and inventory
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Ensure WP_Background_Process is available.
//
// The library ships with WooCommerce, which has historically loaded it for us as
// a side effect of WC_Background_Emailer — deprecated in WC 10.8.0, so load it
// explicitly rather than rely on that. wp-background-process.php declares
// `extends WP_Async_Request`, so its parent has to be required FIRST or the
// require is itself the fatal it was meant to prevent.
//
// The old first branch required WooCommerce's own abstract instead, which could
// never run: WC_Background_Process extends WP_Background_Process, so whenever
// that class existed the outer check above was already false.
if ( ! class_exists( 'WP_Background_Process' ) ) {
	$erp7sync_wc_abspath = defined( 'WC_ABSPATH' ) ? WC_ABSPATH : ( defined( 'WC_PLUGIN_FILE' ) ? dirname( WC_PLUGIN_FILE ) . '/' : '' );
	if ( $erp7sync_wc_abspath ) {
		if ( ! class_exists( 'WP_Async_Request' ) && file_exists( $erp7sync_wc_abspath . 'includes/libraries/wp-async-request.php' ) ) {
			require_once $erp7sync_wc_abspath . 'includes/libraries/wp-async-request.php';
		}
		if ( class_exists( 'WP_Async_Request' ) && file_exists( $erp7sync_wc_abspath . 'includes/libraries/wp-background-process.php' ) ) {
			require_once $erp7sync_wc_abspath . 'includes/libraries/wp-background-process.php';
		}
	}
}

// Still nothing to extend: WooCommerce is not here, or no longer ships the
// library. Declaring the class anyway is a fatal on EVERY request, wp-admin
// included — the admin cannot even reach the screen that would deactivate us.
// Standing down instead leaves the feature unavailable, which every caller
// already tests for with class_exists().
if ( ! class_exists( 'WP_Background_Process' ) ) {
	return;
}

/**
 * Real-Time Sync Background Process Class
 */

if ( class_exists( 'ERP7Sync_Realtime_Sync' ) ) {
	// Another copy (e.g. the Pro add-on's) already loaded — skip redeclaration.
	return;
}

class ERP7Sync_Realtime_Sync extends WP_Background_Process {

	/**
	 * Action identifier
	 *
	 * @var string
	 */
	protected $action = 'odoo_wc_realtime_sync';

	/**
	 * Logger instance
	 *
	 * @var ERP7Sync_Logger
	 */
	private $logger;

	/**
	 * API instance
	 *
	 * @var ERP7Sync_API
	 */
	private $api;

	/**
	 * Constructor
	 */
	public function __construct() {
		parent::__construct();
		$this->logger = new ERP7Sync_Logger();
		$this->api = new ERP7Sync_API();
	}

	/**
	 * Task: process one item without sending its writes back to Odoo.
	 *
	 * Every item here brings data in from Odoo (a product import, an inventory
	 * or a price update) and saves products, and a product save triggers the
	 * product export. See erp7sync_inbound_product_write_depth().
	 *
	 * @param mixed $item Sync item with type and id.
	 * @return bool|mixed False to remove from queue, or item to retry
	 */
	protected function task( $item ) {
		// Stopped: a worker still holding a batch drops its items instead of
		// working through them.
		if ( get_transient( 'erp7sync_realtime_sync_cancelled' ) ) {
			return false;
		}
		// Group prices for a batch of products, queued by the scheduled stock and
		// price run. Not a product, so the run's counters are left alone.
		if ( is_array( $item ) && isset( $item['type'] ) && 'group_prices' === $item['type'] ) {
			if ( function_exists( 'erp7sync_group_prices_refresh' ) ) {
				$erp7sync_group = erp7sync_group_prices_refresh( isset( $item['ids'] ) ? (array) $item['ids'] : array() );
				if ( is_wp_error( $erp7sync_group ) ) {
					$this->logger->warning( sprintf( erp7sync_log_text( 'Group prices were not updated: %s' ), $erp7sync_group->get_error_message() ), 'inventory-sync' );
				}
			}
			return false;
		}
		if ( ! function_exists( 'erp7sync_without_product_export' ) ) {
			return $this->run_task( $item );
		}
		return erp7sync_without_product_export(
			function () use ( $item ) {
				return $this->run_task( $item );
			}
		);
	}

	/**
	 * Task: Process a single sync item
	 *
	 * @param mixed $item Sync item with type and id.
	 * @return bool|mixed False to remove from queue, or item to retry
	 */
	private function run_task( $item ) {
		if ( ! is_array( $item ) || ! isset( $item['type'] ) || ! isset( $item['id'] ) ) {
			$this->logger->warning( erp7sync_log_text( 'Invalid sync item in real-time sync queue' ), 'product' );
			return false;
		}

		$type = $item['type'];
		$id = absint( $item['id'] );
		$update_price = isset( $item['update_price'] ) ? (bool) $item['update_price'] : false;

		// Get current logs.
		$logs = get_option( 'erp7sync_realtime_sync_logs', array() );
		if ( ! is_array( $logs ) ) {
			$logs = array();
		}

		// Get queue stats - use processed counter for accurate tracking.
		$total = (int) get_option( 'erp7sync_realtime_sync_count', 0 );
		$remaining = (int) get_option( 'erp7sync_realtime_sync_remaining', 0 );
		
		// Get and increment processed counter (more reliable than calculating from remaining).
		$processed = (int) get_option( 'erp7sync_realtime_sync_processed', 0 );
		$processed++;
		update_option( 'erp7sync_realtime_sync_processed', $processed );
		
		// Calculate current item number.
		$current_item = min( $processed, $total );
		
		// Update remaining count.
		if ( $remaining > 0 ) {
			update_option( 'erp7sync_realtime_sync_remaining', max( 0, $remaining - 1 ) );
			update_option( 'erp7sync_realtime_sync_last_sync', current_time( 'mysql' ) );
		}

		try {
			if ( 'product' === $type ) {
				// Sync product from Odoo - only log start, errors, and success.
				$this->add_log( $logs, sprintf( '[%d/%d] Processing product ID: %d', $current_item, $total, $id ) );

				$product_data = $this->api->import_product( $id );
				if ( is_wp_error( $product_data ) ) {
					$this->add_log( $logs, sprintf( '  ✗ Error: Failed to fetch product %d: %s', $id, $product_data->get_error_message() ), 'error' );
					update_option( 'erp7sync_realtime_sync_logs', $logs );
					return false;
				}

				if ( ! isset( $product_data['success'] ) || ! $product_data['success'] ) {
					$message = isset( $product_data['message'] ) ? $product_data['message'] : 'Unknown error';
					$this->add_log( $logs, sprintf( '  ✗ Error: Product %d sync failed: %s', $id, $message ), 'error' );
					update_option( 'erp7sync_realtime_sync_logs', $logs );
					return false;
				}

				// Import product to WooCommerce.
				$product_sync = new ERP7Sync_Product_Sync();
				$result = $product_sync->import_from_odoo( $product_data['data'] );

				if ( is_wp_error( $result ) ) {
					$error_msg = $result->get_error_message();
					$this->add_log( $logs, sprintf( '  ✗ Error: Failed to import product %d: %s', $id, $error_msg ), 'error' );
					update_option( 'erp7sync_realtime_sync_logs', $logs );
					return false;
				}

				// Check if variants were created.
				$variants_count = 0;
				if ( $result && is_numeric( $result ) ) {
					$variants_count = (int) get_post_meta( $result, '_odoo_variants_created', true );
				}

				if ( $variants_count > 0 ) {
					$this->add_log( $logs, sprintf( '  ✓ Success: Product %d synced (WooCommerce ID: %d) with %d variant(s)', $id, $result, $variants_count ), 'info' );
				} else {
					$this->add_log( $logs, sprintf( '  ✓ Success: Product %d synced (WooCommerce ID: %d)', $id, $result ), 'info' );
				}
				update_option( 'erp7sync_realtime_sync_logs', $logs );

			} elseif ( 'inventory' === $type || 'price' === $type ) {
				// Sync inventory (stock and optionally price) - only log start, errors, and success.
				//
				// 'price' is what the scheduled sync queues when Price Sync is on and
				// Stock Sync is off. It had no branch here, so every one was dropped
				// without a word: the run logged "Completed: 0 items processed" and
				// no price ever changed. The item carries update_stock = false, so
				// this branch writes the price and leaves the stock alone.
				$this->add_log( $logs, sprintf( '[%d/%d] Updating inventory for product ID: %d', $current_item, $total, $id ) );

				// Get settings for warehouses, quantity type, skip zero qty, and category filtering
				$unified_settings = get_option( 'erp7sync_integration_settings', array() );
				$warehouses = isset( $item['warehouses'] ) ? $item['warehouses'] : ( $unified_settings['inventory_sync_warehouses'] ?? array() );
				$quantity_type = isset( $item['quantity_type'] ) ? $item['quantity_type'] : ( $unified_settings['inventory_sync_quantity_type'] ?? 'available' );
				$skip_zero_qty = ( $unified_settings['inventory_sync_skip_zero_qty'] ?? 'no' ) === 'yes';
				$backorder_status = $unified_settings['inventory_backorder_status'] ?? 'no';
				
				// Check if stock sync is enabled (from item or settings)
				$update_stock = isset( $item['update_stock'] ) ? $item['update_stock'] : ( ( $unified_settings['product_import_update_stocks'] ?? 'no' ) === 'yes' );

				// Get product data from Odoo with warehouses and quantity type.
				$product_data = $this->api->import_product( $id, $warehouses, $quantity_type );
				if ( is_wp_error( $product_data ) ) {
					$this->add_log( $logs, sprintf( '  ✗ Error: Failed to fetch product %d: %s', $id, $product_data->get_error_message() ), 'error' );
					update_option( 'erp7sync_realtime_sync_logs', $logs );
					$this->note_not_read( $id, $product_data->get_error_message() );
					return false;
				}

				if ( ! isset( $product_data['success'] ) || ! $product_data['success'] || ! isset( $product_data['data'] ) ) {
					$message = isset( $product_data['message'] ) ? $product_data['message'] : 'Unknown error';
					$this->add_log( $logs, sprintf( '  ✗ Error: Product %d fetch failed: %s', $id, $message ), 'error' );
					update_option( 'erp7sync_realtime_sync_logs', $logs );
					$this->note_not_read( $id, $message );
					return false;
				}

				// Find WooCommerce product by Odoo ID.
				// Use product data we already fetched to help with fallback search
				$odoo_data_for_search = isset( $product_data['data'] ) ? $product_data['data'] : null;
				$odoo_product_name = isset( $odoo_data_for_search['name'] ) ? $odoo_data_for_search['name'] : 'Unknown';
				$odoo_sku = isset( $odoo_data_for_search['default_code'] ) ? $odoo_data_for_search['default_code'] : ( isset( $odoo_data_for_search['barcode'] ) ? $odoo_data_for_search['barcode'] : '' );
				
				$this->add_log( $logs, sprintf( '  Searching for Odoo product: Template ID %d, Name: "%s", SKU: "%s"', $id, $odoo_product_name, $odoo_sku ? $odoo_sku : '(empty)' ), 'info' );
				
				$wc_product_id = $this->find_product_by_odoo_id( $id, $odoo_data_for_search );
				if ( ! $wc_product_id ) {
					$this->add_log( $logs, sprintf( '  ⚠ Warning: Product %d (Odoo template ID: %d, Name: "%s") not found in WooCommerce, skipping', $id, $id, $odoo_product_name ), 'warning' );
					update_option( 'erp7sync_realtime_sync_logs', $logs );
					return false;
				}
				
				// Verify we found the correct product
				$found_product = wc_get_product( $wc_product_id );
				$found_odoo_id = get_post_meta( $wc_product_id, '_odoo_product_id', true );
				$found_sku = $found_product ? $found_product->get_sku() : '';
				
				$this->add_log( $logs, sprintf( '  Found WooCommerce product: ID %d, Name: "%s", SKU: "%s", _odoo_product_id: %s', 
					$wc_product_id, 
					$found_product ? $found_product->get_name() : 'N/A',
					$found_sku ? $found_sku : '(empty)',
					$found_odoo_id ? $found_odoo_id : '(not set)'
				), 'info' );
				
				// Double-check: If _odoo_product_id is set, it should match
				if ( ! empty( $found_odoo_id ) && (int) $found_odoo_id !== (int) $id ) {
					$this->add_log( $logs, sprintf( '  ✗ ERROR: Product mismatch! Expected Odoo ID %d but found %d. Skipping to prevent wrong update.', $id, $found_odoo_id ), 'error' );
					update_option( 'erp7sync_realtime_sync_logs', $logs );
					return false;
				}

				$product = wc_get_product( $wc_product_id );
				if ( ! $product ) {
					$this->add_log( $logs, sprintf( '  ✗ Error: WooCommerce product %d not found', $wc_product_id ), 'error' );
					update_option( 'erp7sync_realtime_sync_logs', $logs );
					return false;
				}

				// Update stock and price - only log errors, batch log updates.
				$odoo_data = $product_data['data'];
				$update_messages = array();
				
				// Check quantity
				$qty = isset( $odoo_data['qty_available'] ) ? floatval( $odoo_data['qty_available'] ) : 0;
				
				// Log quantity found for debugging
				$this->add_log( $logs, sprintf( '  Found quantity: %s for WooCommerce product %d', $qty, $wc_product_id ), 'info' );
				
				// Skip if zero quantity and setting enabled (only if stock sync is enabled)
				if ( $update_stock && $skip_zero_qty && $qty <= 0 ) {
					$this->add_log( $logs, sprintf( '  ⚠ Skipped: Product %d has zero quantity (skip zero qty enabled)', $wc_product_id ), 'warning' );
					update_option( 'erp7sync_realtime_sync_logs', $logs );
					return false; // Remove from queue without updating
				}
				
				// Fixed: Handle variable products - update each variation individually
				$is_variable = $product->is_type( 'variable' );
				$variants_updated = 0;
				// Items the guard below skipped because Odoo sent what the store
				// already had. Counted so "nothing to write" can be told apart from
				// "nothing happened", which are the same thing to $update_messages
				// and very much not the same thing to whoever reads the log.
				$erp7sync_unchanged = 0;
				$variants_price_updated = 0;
				$variants_stock_updated = 0;
				
				if ( $is_variable ) {
					if ( isset( $odoo_data['product_variants'] ) && is_array( $odoo_data['product_variants'] ) && ! empty( $odoo_data['product_variants'] ) ) {
						// Handle variable product - update each variation
						$variants = $odoo_data['product_variants'];
						$this->add_log( $logs, sprintf( '  Processing %d variant(s) for variable product %d', count( $variants ), $wc_product_id ), 'info' );
						
						foreach ( $variants as $variant_data ) {
						$variant_odoo_id = isset( $variant_data['id'] ) ? absint( $variant_data['id'] ) : 0;
						if ( ! $variant_odoo_id ) {
							continue;
						}
						
						// Find WooCommerce variation by _odoo_variation_id
						$wc_variation_id = $this->find_variation_by_odoo_variant_id( $variant_odoo_id, $wc_product_id );
						if ( ! $wc_variation_id ) {
							$this->add_log( $logs, sprintf( '    ⚠ Variation not found: Odoo variant ID %d', $variant_odoo_id ), 'warning' );
							continue;
						}
						
						$variation = wc_get_product( $wc_variation_id );
						if ( ! $variation || ! $variation->is_type( 'variation' ) ) {
							continue;
						}
						
						$variant_updated = false;
						$needs_stock_update = false;
						$needs_price_update = false;
						$variant_qty = 0;
						$variant_price = 0;
						$old_variant_qty = null;
						$old_variant_price = null;

						// Update stock for variation.
						if ( $update_stock && isset( $variant_data['qty_available'] ) ) {
							$variant_qty = floatval( $variant_data['qty_available'] );
							$old_variant_qty = $variation->get_stock_quantity();
							$variation->set_manage_stock( true );
							$variation->set_stock_quantity( $variant_qty );
							// Always set stock status from quantity: stock <= 0 → out of stock.
							if ( erp7sync_may_update_stock_status() ) {
								$variation->set_stock_status( $variant_qty > 0 ? 'instock' : 'outofstock' );
							}

							$needs_stock_update = true;
						}

						// Update price for variation - use pricelist_price if available (since list_price is now 1).
						if ( $update_price ) {
							if ( isset( $variant_data['pricelist_price'] ) && $variant_data['pricelist_price'] > 0 ) {
								$variant_price = floatval( $variant_data['pricelist_price'] );
							} elseif ( isset( $variant_data['lst_price'] ) && $variant_data['lst_price'] > 0 ) {
								// The variant's own sales price: the template's list_price
								// plus this variant's price_extra. On product.product,
								// list_price is the TEMPLATE's price, the same for every
								// variant, so taking it set a size with an extra (M at 370)
								// back to the base price (320) on every scheduled run, after
								// Import Inventories/Prices had set it right. That button's
								// data comes from the connector, which already gives each
								// variant its lst_price, and the import prefers lst_price
								// too: a size's price must not depend on which sync ran last.
								$variant_price = floatval( $variant_data['lst_price'] );
							} elseif ( isset( $variant_data['list_price'] ) && $variant_data['list_price'] > 1 ) {
								// Fallback to list_price if it's > 1 (shouldn't happen for variants, but handle it).
								$variant_price = floatval( $variant_data['list_price'] );
							}

							if ( $variant_price > 0 ) {
								$old_variant_price = $variation->get_regular_price();
								$variation->set_regular_price( $variant_price );
								$needs_price_update = true;
							} else {
								$this->add_log( $logs, sprintf( '    ⚠ Variant %d: No pricelist price found', $variant_odoo_id ), 'warning' );
							}
						}

						// Nothing to write when the payload matched what the store
						// already had. WooCommerce records a prop only when the value
						// actually differs, so get_changes() is the store's own answer
						// to whether this save is a no-op — no reimplemented comparison,
						// and none of the float-versus-string traps that come with one.
						//
						// A save that changes nothing still rewrites meta, updates the
						// lookup tables, clears product transients and fires
						// woocommerce_update_product: about fifty queries each. A
						// recurring stock sync mostly re-sends what is already there,
						// so most of that work was for nothing — and the run reported
						// it as "updated", which is why the log was full of
						// "Price 57 (was: 57)".
						if ( ( $needs_stock_update || $needs_price_update ) && ! $variation->get_changes() ) {
							$needs_stock_update = false;
							$needs_price_update = false;
							$erp7sync_unchanged++;
							$this->add_log( $logs, sprintf( '    · Variant %d: already up to date', $variant_odoo_id ), 'info' );
						}

						if ( $needs_stock_update && $needs_price_update ) {
							$save_result = $variation->save();
							if ( ! is_wp_error( $save_result ) ) {
								$variants_stock_updated++;
								$variants_price_updated++;
								$variant_updated = true;
								$this->add_log( $logs, sprintf( '    ✓ Variant %d: Stock %s (was: %s)', $variant_odoo_id, $variant_qty, $old_variant_qty !== null ? $old_variant_qty : 'N/A' ), 'info' );
								$this->add_log( $logs, sprintf( '    ✓ Variant %d: Price %s (was: %s)', $variant_odoo_id, $variant_price, $old_variant_price ? $old_variant_price : 'N/A' ), 'info' );
							} else {
								// Fallback to separate saves to preserve behavior.
								$variation->set_regular_price( $old_variant_price );
								$stock_result = $variation->save();
								if ( ! is_wp_error( $stock_result ) ) {
									$variants_stock_updated++;
									$variant_updated = true;
									$this->add_log( $logs, sprintf( '    ✓ Variant %d: Stock %s (was: %s)', $variant_odoo_id, $variant_qty, $old_variant_qty !== null ? $old_variant_qty : 'N/A' ), 'info' );
								}

								$variation->set_regular_price( $variant_price );
								$price_result = $variation->save();
								if ( ! is_wp_error( $price_result ) ) {
									$variants_price_updated++;
									$variant_updated = true;
									$this->add_log( $logs, sprintf( '    ✓ Variant %d: Price %s (was: %s)', $variant_odoo_id, $variant_price, $old_variant_price ? $old_variant_price : 'N/A' ), 'info' );
								}
							}
						} elseif ( $needs_stock_update ) {
							$save_result = $variation->save();
							if ( ! is_wp_error( $save_result ) ) {
								$variants_stock_updated++;
								$variant_updated = true;
								$this->add_log( $logs, sprintf( '    ✓ Variant %d: Stock %s (was: %s)', $variant_odoo_id, $variant_qty, $old_variant_qty !== null ? $old_variant_qty : 'N/A' ), 'info' );
							}
						} elseif ( $needs_price_update ) {
							$save_result = $variation->save();
							if ( ! is_wp_error( $save_result ) ) {
								$variants_price_updated++;
								$variant_updated = true;
								$this->add_log( $logs, sprintf( '    ✓ Variant %d: Price %s (was: %s)', $variant_odoo_id, $variant_price, $old_variant_price ? $old_variant_price : 'N/A' ), 'info' );
							}
						}

						if ( $variant_updated ) {
							$variants_updated++;
						}
						}
						
						// Update summary message
						if ( $variants_updated > 0 ) {
							$variant_summary = array();
							if ( $variants_stock_updated > 0 ) {
								$variant_summary[] = sprintf( '%d variant(s) stock updated', $variants_stock_updated );
							}
							if ( $variants_price_updated > 0 ) {
								$variant_summary[] = sprintf( '%d variant(s) price updated', $variants_price_updated );
							}
							if ( ! empty( $variant_summary ) ) {
								$update_messages[] = implode( ', ', $variant_summary );
							}
						}
					} else {
						// Variable product but no variant data available
						$this->add_log( $logs, sprintf( '  ⚠ Warning: Variable product %d has no variant data available', $wc_product_id ), 'warning' );
					}
				} else {
					// Handle simple product - update parent product directly
					$needs_stock_update = false;
					$needs_price_update = false;
					$old_qty = null;
					$old_price = null;
					$old_sale_price = null;
					$new_price = null;
					$new_sale_price = null;
					$has_sale_price = false;
					$erp7sync_published = false;
					$erp7sync_visibility = '';

					// Update stock quantity only if stock sync is enabled.
					if ( $update_stock && isset( $odoo_data['qty_available'] ) ) {
						$old_qty = $product->get_stock_quantity();
						$product->set_stock_quantity( $qty );
						// Always set stock status from quantity: stock <= 0 → out of stock.
						if ( erp7sync_may_update_stock_status() ) {
							$product->set_stock_status( $qty > 0 ? 'instock' : 'outofstock' );
						}

						// Update backorder status if setting is configured.
						if ( in_array( $backorder_status, array( 'no', 'notify', 'yes' ), true ) ) {
							$product->set_backorders( $backorder_status );
						}

						// Override manage stock if setting enabled.
						$stock_override_manage_stock = ( $unified_settings['stock_override_manage_stock'] ?? 'no' ) === 'yes';
						if ( $stock_override_manage_stock ) {
							$product->set_manage_stock( true );
						}

						$needs_stock_update = true;
					} elseif ( $update_stock ) {
						$this->add_log( $logs, sprintf( '  ⚠ Warning: qty_available not found in Odoo data for product %d', $wc_product_id ), 'warning' );
					} elseif ( ! $update_stock ) {
						$this->add_log( $logs, sprintf( '  ⚠ Info: Stock sync disabled - skipping stock update for product %d', $wc_product_id ), 'info' );
					}

					// Update price if enabled (for simple products only).
					if ( $update_price && isset( $odoo_data['list_price'] ) ) {
						$old_price = $product->get_regular_price();
						$old_sale_price = $product->get_sale_price();
						$new_price = floatval( $odoo_data['list_price'] );
						$product->set_regular_price( $new_price );

						if ( isset( $odoo_data['sale_price'] ) && $odoo_data['sale_price'] > 0 ) {
							$new_sale_price = floatval( $odoo_data['sale_price'] );
							$product->set_sale_price( $new_sale_price );
							$has_sale_price = true;
						}

						$needs_price_update = true;
						$erp7sync_published = function_exists( 'erp7sync_publish_held_draft' ) && erp7sync_publish_held_draft( $product );
						// "Hide Products Priced 0": hidden from the shop while
						// the price is 0, shown again once it has one.
						$erp7sync_visibility = function_exists( 'erp7sync_zero_price_visibility' ) ? erp7sync_zero_price_visibility( $product, $odoo_data['list_price'] ) : '';
					} elseif ( $update_price && ! isset( $odoo_data['list_price'] ) ) {
						$this->add_log( $logs, sprintf( '  ⚠ Warning: list_price not found in Odoo data for product %d', $wc_product_id ), 'warning' );
					} elseif ( ! $update_price ) {
						$this->add_log( $logs, sprintf( '  ⚠ Info: Price sync disabled - skipping price update for product %d', $wc_product_id ), 'info' );
					}

					// Nothing to write when the payload matched what the store
					// already had. WooCommerce records a prop only when the value
					// actually differs, so get_changes() is the store's own answer
					// to whether this save is a no-op — no reimplemented comparison,
					// and none of the float-versus-string traps that come with one.
					//
					// A save that changes nothing still rewrites meta, updates the
					// lookup tables, clears product transients and fires
					// woocommerce_update_product: about fifty queries each. A
					// recurring stock sync mostly re-sends what is already there,
					// so most of that work was for nothing — and the run reported
					// it as "updated", which is why the log was full of
					// "Price 57 (was: 57)".
					if ( ( $needs_stock_update || $needs_price_update ) && ! $product->get_changes() ) {
						$needs_stock_update = false;
						$needs_price_update = false;
						$erp7sync_unchanged++;
					}

					if ( $needs_stock_update && $needs_price_update ) {
						$save_result = $product->save();
						if ( ! is_wp_error( $save_result ) ) {
							$update_messages[] = sprintf( 'Stock: %s (was: %s)', $qty, $old_qty !== null ? $old_qty : 'N/A' );
							$update_messages[] = sprintf( 'Price: %s (was: %s)', $new_price, $old_price ? $old_price : 'N/A' );
						} else {
							// Fallback to separate saves to preserve behavior.
							$product->set_regular_price( $old_price );
							if ( $has_sale_price ) {
								$product->set_sale_price( $old_sale_price );
							}

							$stock_result = $product->save();
							if ( is_wp_error( $stock_result ) ) {
								$this->add_log( $logs, sprintf( '  ✗ Error: Failed to save product %d: %s', $wc_product_id, $stock_result->get_error_message() ), 'error' );
							} else {
								$update_messages[] = sprintf( 'Stock: %s (was: %s)', $qty, $old_qty !== null ? $old_qty : 'N/A' );
							}

							$product->set_regular_price( $new_price );
							if ( $has_sale_price ) {
								$product->set_sale_price( $new_sale_price );
							}

							$price_result = $product->save();
							if ( is_wp_error( $price_result ) ) {
								$this->add_log( $logs, sprintf( '  ✗ Error: Failed to save price for product %d: %s', $wc_product_id, $price_result->get_error_message() ), 'error' );
							} else {
								$update_messages[] = sprintf( 'Price: %s (was: %s)', $new_price, $old_price ? $old_price : 'N/A' );
							}
						}
					} elseif ( $needs_stock_update ) {
						$save_result = $product->save();
						if ( is_wp_error( $save_result ) ) {
							$this->add_log( $logs, sprintf( '  ✗ Error: Failed to save product %d: %s', $wc_product_id, $save_result->get_error_message() ), 'error' );
						} else {
							$update_messages[] = sprintf( 'Stock: %s (was: %s)', $qty, $old_qty !== null ? $old_qty : 'N/A' );
						}
					} elseif ( $needs_price_update ) {
						$save_result = $product->save();
						if ( is_wp_error( $save_result ) ) {
							$this->add_log( $logs, sprintf( '  ✗ Error: Failed to save price for product %d: %s', $wc_product_id, $save_result->get_error_message() ), 'error' );
						} else {
							$update_messages[] = sprintf( 'Price: %s (was: %s)', $new_price, $old_price ? $old_price : 'N/A' );
						}
					}
				}

				// Log success with all updates in one message.
				if ( ! empty( $erp7sync_published ) ) {
					$update_messages[] = 'published: it now has a price';
				}
				if ( ! empty( $erp7sync_visibility ) ) {
					$update_messages[] = 'hidden' === $erp7sync_visibility ? 'hidden from the shop and search: price is 0' : 'shown in the shop and search again';
				}
				if ( ! empty( $update_messages ) ) {
					$this->add_log( $logs, sprintf( '  ✓ Inventory updated for product %d (%s)', $wc_product_id, implode( ', ', $update_messages ) ), 'info' );
					$this->count_outcome( 'updated' );
				} else {
					$reason_parts = array();
					// A switch that is off explains an empty result only when it
					// left nothing else to do. On a price-only run Stock Sync is off
					// by design, and every product whose price was already right
					// read "No updates applied (stock sync disabled)", as a warning.
					if ( ! $update_stock && ! $update_price ) {
						$reason_parts[] = 'stock sync disabled';
						$reason_parts[] = 'price sync disabled';
					}
					if ( ! isset( $odoo_data['qty_available'] ) && $update_stock ) {
						$reason_parts[] = 'qty_available not set';
					}
					if ( ! isset( $odoo_data['list_price'] ) && $update_price ) {
						$reason_parts[] = 'list_price not set';
					}
					
					if ( $erp7sync_unchanged > 0 && empty( $reason_parts ) ) {
						// Everything Odoo sent matched what was already stored. That is
						// the normal state of a recurring stock sync, not a problem, and
						// reporting it as "No updates applied (unknown reason)" made a
						// healthy run look broken.
						$this->add_log(
							$logs,
							sprintf(
								/* translators: 1: WooCommerce product id, 2: number of items already current */
								'  · Product %1$d already up to date (%2$d item(s) unchanged)',
								$wc_product_id,
								$erp7sync_unchanged
							),
							'info'
						);
						$this->count_outcome( 'unchanged' );
					} else {
						$reason = ! empty( $reason_parts ) ? implode( ', ', $reason_parts ) : 'unknown reason';
						$this->add_log( $logs, sprintf( '  ⚠ Warning: No updates applied for product %d (%s)', $wc_product_id, $reason ), 'warning' );
					}
				}
				update_option( 'erp7sync_realtime_sync_logs', $logs );
			}

			return false; // Remove from queue.

		} catch ( Exception $e ) {
			$this->add_log( $logs, sprintf( 'Exception: %s', $e->getMessage() ), 'error' );
			update_option( 'erp7sync_realtime_sync_logs', $logs );
			return false;
		}
	}

	/**
	 * Complete: Called when queue is empty
	 */
	/**
	 * Nothing queued, and nothing working on it.
	 *
	 * is_queue_empty() and is_process_running() are protected on
	 * WP_Background_Process, so a watchdog outside this class cannot ask. It
	 * has to ask, because complete() is the ONLY thing that clears the run
	 * flag for an inventory sweep — and complete() never runs if the dispatch
	 * chain dies mid-run (a fatal, a timeout, a worker pool that was full when
	 * the last batch tried to hand off). The run then shows as in progress
	 * forever, at 100%, with a Stop button that has nothing to stop.
	 *
	 * This is the processor's own state, not a count of API-queue rows. That
	 * distinction matters: a watchdog keyed on those counts once finalised a
	 * live inventory run of 1,737 products seconds after it started, because
	 * they say nothing about a background process.
	 *
	 * @return bool
	 */
	public function is_idle() {
		return $this->is_queue_empty() && ! $this->is_process_running();
	}

	protected function complete() {
		parent::complete();

		$total = (int) get_option( 'erp7sync_realtime_sync_count', 0 );
		$remaining = (int) get_option( 'erp7sync_realtime_sync_remaining', 0 );
		
		// Ensure remaining is 0 when queue is empty (all items processed)
		if ( $remaining > 0 ) {
			update_option( 'erp7sync_realtime_sync_remaining', 0 );
			$remaining = 0;
		}
		
		// Reset processed counter for next sync.
		update_option( 'erp7sync_realtime_sync_processed', 0 );
		$type = get_option( 'erp7sync_realtime_sync_type', '' );

		// Calculate actual statistics by checking logs for success/error messages.
		$products_created = 0;
		$products_failed = 0;
		$total_variants = 0;
		$skipped_products = array(); // Track skipped products with reasons
		$processed_product_ids = array(); // Track which products we've already counted
		
		$logs = get_option( 'erp7sync_realtime_sync_logs', array() );
		if ( ! is_array( $logs ) ) {
			$logs = array();
		}
		
		// Count actual successes, failures, and variants from logs.
		// Process logs in order to match "Processing" with "Success" or "Error" messages.
		foreach ( $logs as $log_entry ) {
			if ( ! is_array( $log_entry ) || ! isset( $log_entry['message'] ) ) {
				continue;
			}
			
			$message = $log_entry['message'];
			
			// Extract product ID from success or error messages.
			// Check for product import success
			if ( preg_match( '/✓ Success: Product (\d+)/', $message, $success_matches ) ) {
				$product_id = (int) $success_matches[1];
				// Count each product only once.
				if ( ! isset( $processed_product_ids[ $product_id ] ) ) {
					$products_created++;
					$processed_product_ids[ $product_id ] = 'success';
					// Extract variant count from message if present.
					if ( preg_match( '/with (\d+) variant\(s\)/', $message, $variant_matches ) ) {
						$total_variants += (int) $variant_matches[1];
					}
				}
			} elseif ( preg_match( '/✓ Inventory updated for product (\d+)/', $message, $inventory_success_matches ) ) {
				// Check for inventory sync success
				$product_id = (int) $inventory_success_matches[1];
				// Count each product only once.
				if ( ! isset( $processed_product_ids[ $product_id ] ) ) {
					$products_created++;
					$processed_product_ids[ $product_id ] = 'success';
				}
			} elseif ( preg_match( '/✗ Error: Failed to import product (\d+)/', $message, $error_matches ) ) {
				$product_id = (int) $error_matches[1];
				// Count each product only once.
				if ( ! isset( $processed_product_ids[ $product_id ] ) ) {
					$products_failed++;
					$processed_product_ids[ $product_id ] = 'failed';
					// Extract error reason for skipped products (missing SKU).
					if ( preg_match( '/has missing\/invalid SKU|has variations missing SKU/', $message ) ) {
						// Extract Odoo template ID from error message for proper grouping.
						if ( preg_match( '/\(Odoo ID: (\d+)\)/', $message, $odoo_id_matches ) ) {
							$odoo_template_id = (int) $odoo_id_matches[1];
							// Only store once per template ID to avoid duplicates.
							if ( ! isset( $skipped_products[ $odoo_template_id ] ) ) {
								$skipped_products[ $odoo_template_id ] = $message;
							}
						} else {
							$skipped_products[ $product_id ] = $message;
						}
					}
				}
			}
		}
		
		// Use actual counts from logs.
		$success = $products_created;
		$failed = $products_failed;

		// Only declare the run finished when the work is actually gone.
		//
		// The parent calls complete() whenever the queue looks empty at that
		// instant. With overlapping workers — easy here, since one variable
		// product can take ~5s and the process lock expires under a long batch —
		// a worker that has just emptied its own batch fires complete() while
		// another is still grinding through one. The flag then reads "idle" for
		// the rest of a live run, the admin UI shows nothing, and guards
		// elsewhere let a SECOND sync start on top of the first. That is how a
		// 2,234 product catalogue ended up with 12,386 items queued, and how a
		// run stamped completed_at on 21 Aug kept going for four days.
		$erp7sync_batches_left = function_exists( 'erp7sync_background_batches_pending' )
			? erp7sync_background_batches_pending( $this->action )
			: 0;

		if ( $erp7sync_batches_left > 0 ) {
			$this->add_log(
				$logs,
				sprintf(
					/* translators: %d: number of batches still queued */
					__( 'Queue reported empty but %d batch(es) remain — another worker is still running; leaving the sync marked active.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					$erp7sync_batches_left
				),
				'warning'
			);
			update_option( 'erp7sync_realtime_sync_logs', $logs );
			return;
		}

		update_option( 'erp7sync_realtime_sync_running', false );
		update_option( 'erp7sync_realtime_sync_remaining', 0 );
		update_option( 'erp7sync_realtime_sync_completed_at', current_time( 'mysql' ) );

		// A stock and price run counts its products as it goes (count_outcome()).
		// Counting "Inventory updated" lines in the run log, as an import still
		// does above, missed most of them: the log keeps only its last 100
		// lines, a product writes several, so on a 27-product run the one price
		// that changed was long gone and the run ended "Completed: 0 items
		// processed successfully out of 27 total". A product already up to date
		// was processed successfully too, and is counted as such.
		$erp7sync_stock_run = ( 'inventory' === $type );
		$erp7sync_updated   = 0;
		$erp7sync_unchanged = 0;
		$erp7sync_not_read  = array();
		if ( $erp7sync_stock_run ) {
			$erp7sync_updated   = max( $products_created, (int) get_option( 'erp7sync_realtime_sync_updated', 0 ) );
			$erp7sync_unchanged = (int) get_option( 'erp7sync_realtime_sync_unchanged', 0 );
			$success            = $erp7sync_updated + $erp7sync_unchanged;
			// Products Odoo did not answer for (see note_not_read()). A stock run
			// counted no failures at all before: its log has no "Failed to import"
			// lines, which are what the count above looks for.
			$erp7sync_not_read = get_option( 'erp7sync_realtime_sync_not_read', array() );
			$erp7sync_not_read = is_array( $erp7sync_not_read ) ? $erp7sync_not_read : array();
			$failed           += count( $erp7sync_not_read );
		}

		$this->add_log( $logs, '━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━', 'info' );
		$this->add_log( $logs, '✓ Queue processing completed!', 'info' );
		$this->add_log( $logs, sprintf( '  Total products from Odoo: %d', $total ), 'info' );
		if ( $erp7sync_stock_run ) {
			$this->add_log( $logs, sprintf( '  Products updated: %d', $erp7sync_updated ), 'info' );
			$this->add_log( $logs, sprintf( '  Already up to date: %d', $erp7sync_unchanged ), 'info' );
			if ( $total > $success ) {
				$this->add_log( $logs, sprintf( '  Not updated: %d (see the warnings and errors above)', $total - $success ), 'warning' );
			}
			if ( ! empty( $erp7sync_not_read ) ) {
				$this->add_log( $logs, sprintf( '  Could not read from Odoo: %d (Odoo IDs: %s)', count( $erp7sync_not_read ), $this->id_list( array_keys( $erp7sync_not_read ) ) ), 'warning' );
			}
		} else {
			$this->add_log( $logs, sprintf( '  Products created: %d', $success ), 'info' );
		}
		if ( $total_variants > 0 ) {
			$this->add_log( $logs, sprintf( '  Total variants created: %d', $total_variants ), 'info' );
		}
		if ( $failed > 0 ) {
			$this->add_log( $logs, sprintf( '  Products skipped/failed: %d', $failed ), 'warning' );
			// Show details of skipped products with missing SKU.
			if ( ! empty( $skipped_products ) ) {
				$this->add_log( $logs, '  Skipped products (missing SKU):', 'warning' );
				foreach ( $skipped_products as $product_key => $error_msg ) {
					// Extract product name and reason from error message.
					if ( preg_match( '/(?:Variable product|Product) "([^"]+)" \(Odoo ID: (\d+)\)/', $error_msg, $matches ) ) {
						$product_name = $matches[1];
						$odoo_id = $matches[2];
						if ( preg_match( '/has variations missing SKU.*?: (.+?)\./', $error_msg, $var_matches ) ) {
							$this->add_log( $logs, sprintf( '    - "%s" (Odoo ID: %s) - Variable product with missing SKU in variations: %s', $product_name, $odoo_id, $var_matches[1] ), 'warning' );
						} else {
							$this->add_log( $logs, sprintf( '    - "%s" (Odoo ID: %s) - Missing/invalid SKU', $product_name, $odoo_id ), 'warning' );
						}
					}
				}
			}
		}
		$this->add_log( $logs, sprintf( '  Completion time: %s', current_time( 'mysql' ) ), 'info' );
		update_option( 'erp7sync_realtime_sync_logs', $logs );
		
		// Store summary for frontend display.
		if ( $erp7sync_stock_run ) {
			// No products_created: a stock and price run creates nothing, and the
			// progress widget labels that number "created". Without it the widget
			// shows `success` as the number processed.
			update_option( 'erp7sync_realtime_sync_summary', array(
				'total'              => $total,
				'success'            => $success,
				'products_updated'   => $erp7sync_updated,
				'products_unchanged' => $erp7sync_unchanged,
				'variants_created'   => $total_variants,
				'failed'             => $failed,
				'skipped_products'   => $skipped_products,
				// Odoo id => what the read answered.
				'not_read'           => $erp7sync_not_read,
			) );

			if ( ! empty( $erp7sync_not_read ) ) {
				$this->logger->warning(
					sprintf(
						erp7sync_log_text( '[Real-Time Sync %1$s] %2$d product(s) could not be read from Odoo and were not updated: Odoo ID %3$s' ),
						$type,
						count( $erp7sync_not_read ),
						$this->id_list( array_keys( $erp7sync_not_read ) )
					),
					'product'
				);
			}

			$this->logger->info(
				sprintf(
					erp7sync_log_text( '[Real-Time Sync %1$s] Completed: %2$d items processed successfully out of %3$d total (%4$d updated, %5$d already up to date)' ),
					$type,
					$success,
					$total,
					$erp7sync_updated,
					$erp7sync_unchanged
				),
				'product'
			);
		} else {
			update_option( 'erp7sync_realtime_sync_summary', array(
				'total' => $total,
				'products_created' => $success,
				'variants_created' => $total_variants,
				'failed' => $failed,
				'skipped_products' => $skipped_products,
			) );

			$this->logger->info(
				sprintf(
					erp7sync_log_text( '[Real-Time Sync %s] Completed: %d items processed successfully out of %d total' ),
					$type,
					$success,
					$total
				),
				'product'
			);
		}

		// Clear stop flag.
		delete_option( 'erp7sync_realtime_sync_stop' );
	}

	/**
	 * Cancel process
	 */
	public function cancel_process() {
		delete_option( 'erp7sync_realtime_sync_stop' );
		update_option( 'erp7sync_realtime_sync_running', false );

		// Every batch, not the first one: a run queued several times over kept
		// going after Stop. The marker stops a worker that is mid-batch from
		// saving its batch back, and from working through what it holds.
		set_transient( 'erp7sync_realtime_sync_cancelled', 1, 10 * MINUTE_IN_SECONDS );
		if ( function_exists( 'erp7sync_delete_background_batches' ) ) {
			erp7sync_delete_background_batches( $this->action );
		}
		wp_clear_scheduled_hook( $this->cron_hook_identifier );

		parent::cancel_process();
	}

	/**
	 * Save a batch's remaining items — unless the run was stopped meanwhile.
	 *
	 * @param string $key  Batch key.
	 * @param array  $data Items left.
	 * @return $this
	 */
	public function update( $key, $data ) {
		if ( get_transient( 'erp7sync_realtime_sync_cancelled' ) ) {
			$this->delete( $key );
			return $this;
		}
		return parent::update( $key, $data );
	}

	/**
	 * Check if process should stop
	 *
	 * @return bool
	 */
	protected function should_stop() {
		return (bool) get_option( 'erp7sync_realtime_sync_stop', false );
	}

	/**
	 * Find WooCommerce product by Odoo ID
	 *
	 * @param int   $odoo_id Odoo product template ID.
	 * @param array $odoo_data Optional product data from Odoo (to avoid duplicate API calls).
	 * @return int|false WooCommerce product ID or false if not found
	 */
	private function find_product_by_odoo_id( $odoo_id, $odoo_data = null ) {
		// First try: Search by _odoo_product_id meta key using direct database query
		// This is more reliable than wc_get_products() meta_query which may have caching issues
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Product lookup by Odoo ID meta.
		
		$odoo_id = absint( $odoo_id );
		
		// Check for duplicate _odoo_product_id values (data integrity issue)
		// Fixed: Only count parent products, not variations
		$duplicate_count = $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(DISTINCT pm.post_id) FROM {$wpdb->postmeta} pm
			INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
			WHERE pm.meta_key = '_odoo_product_id' 
			AND pm.meta_value = %s
			AND p.post_type = 'product'
			AND p.post_status = 'publish'",
			$odoo_id
		) );
		
		// Check for variations that incorrectly have _odoo_product_id set (cleanup needed)
		$variations_with_odoo_id = $wpdb->get_results( $wpdb->prepare(
			"SELECT pm.post_id FROM {$wpdb->postmeta} pm
			INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
			WHERE pm.meta_key = '_odoo_product_id' 
			AND pm.meta_value = %s
			AND p.post_type = 'product_variation'
			AND p.post_status = 'publish'",
			$odoo_id
		) );
		
		// Clean up variations that have _odoo_product_id (they should only have _odoo_variation_id)
		if ( ! empty( $variations_with_odoo_id ) ) {
			foreach ( $variations_with_odoo_id as $variation ) {
				delete_post_meta( $variation->post_id, '_odoo_product_id' );
				$this->logger->info( 
					sprintf( 
						erp7sync_log_text( 'Cleaned up: Removed _odoo_product_id from variation %d (variations should not have _odoo_product_id)' ), 
						$variation->post_id
					), 
					'product' 
				);
			}
		}
		
		if ( $duplicate_count > 1 ) {
			$this->logger->error( 
				sprintf( 
					erp7sync_log_text( 'Data integrity issue: Found %d parent products with _odoo_product_id = %d. Only the first will be used.' ), 
					$duplicate_count, 
					$odoo_id 
				), 
				'product' 
			);
		}
		
		// Fixed: Only search for parent products (post_type = 'product'), not variations
		$post_id = $wpdb->get_var( $wpdb->prepare(
			"SELECT pm.post_id FROM {$wpdb->postmeta} pm
			INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
			WHERE pm.meta_key = '_odoo_product_id' 
			AND pm.meta_value = %s 
			AND p.post_type = 'product'
			AND p.post_status IN ( 'publish', 'private', 'draft' )
			ORDER BY FIELD( p.post_status, 'publish', 'private', 'draft' )
			LIMIT 1",
			$odoo_id
		) );

		// phpcs:enable
		
		if ( $post_id ) {
			$found_id = absint( $post_id );
			// Verify the product exists and get its actual meta value
			// Use get_post_meta with single=false to check for multiple values
			$all_odoo_ids = get_post_meta( $found_id, '_odoo_product_id', false );
			$actual_odoo_id = get_post_meta( $found_id, '_odoo_product_id', true );
			
			if ( count( $all_odoo_ids ) > 1 ) {
				$this->logger->error( 
					sprintf( 
						erp7sync_log_text( 'Data integrity issue: WC product %d has MULTIPLE _odoo_product_id values: %s. This will cause conflicts!' ), 
						$found_id, 
						implode( ', ', $all_odoo_ids ) 
					), 
					'product' 
				);
			}
			
			if ( (int) $actual_odoo_id === (int) $odoo_id ) {
				$this->logger->info( sprintf( erp7sync_log_text( 'Found product by _odoo_product_id: WC ID %d for Odoo template ID %d' ), $found_id, $odoo_id ), 'product' );
				return $found_id;
			} else {
				$this->logger->warning( 
					sprintf( 
						erp7sync_log_text( 'Database query found WC ID %d but meta value mismatch: expected %d, found %s (all values: %s)' ), 
						$found_id, 
						$odoo_id, 
						$actual_odoo_id,
						implode( ', ', $all_odoo_ids )
					), 
					'product' 
				);
				// Don't return false here - let it try SKU fallback
			}
		}

		// Fallback: Search by SKU if product data is provided
		// This helps if products were imported but meta key wasn't set correctly
		// BUT: Only use SKU if it's unique and the product doesn't already have a different _odoo_product_id
		if ( $odoo_data && is_array( $odoo_data ) ) {
			$sku = isset( $odoo_data['default_code'] ) ? $odoo_data['default_code'] : ( isset( $odoo_data['barcode'] ) ? $odoo_data['barcode'] : '' );
			
			if ( ! empty( $sku ) ) {
				$wc_product_id = wc_get_product_id_by_sku( $sku );
				if ( $wc_product_id ) {
					// CRITICAL: Check if this product already has a different _odoo_product_id
					$existing_odoo_id = get_post_meta( $wc_product_id, '_odoo_product_id', true );
					if ( ! empty( $existing_odoo_id ) && (int) $existing_odoo_id !== (int) $odoo_id ) {
						// Product already linked to a different Odoo ID - don't overwrite!
						$this->logger->warning( 
							sprintf( 
								erp7sync_log_text( 'SKU fallback skipped: WC product %d (SKU: %s) already linked to Odoo ID %d, cannot link to %d' ), 
								$wc_product_id, 
								$sku, 
								$existing_odoo_id, 
								$odoo_id 
							), 
							'product' 
						);
						return false;
					}
					
					// Fixed: Do NOT set _odoo_product_id on variations - only parent variable products should have it
					$product = wc_get_product( $wc_product_id );
					$is_variation = $product && $product->is_type( 'variation' );
					
					// Set the meta key for future lookups (only if not already set and not a variation)
					if ( empty( $existing_odoo_id ) && ! $is_variation ) {
						update_post_meta( $wc_product_id, '_odoo_product_id', $odoo_id );
						$this->logger->info( 
							sprintf( 
								erp7sync_log_text( 'Found product by SKU fallback: WC ID %d for Odoo template ID %d (SKU: %s) - set _odoo_product_id meta' ), 
								$wc_product_id, 
								$odoo_id, 
								$sku 
							), 
							'product' 
						);
					} elseif ( $is_variation ) {
						$this->logger->debug( 
							sprintf( 
								'SKU fallback skipped: WC product %d (SKU: %s) is a variation - variations should not have _odoo_product_id', 
								$wc_product_id, 
								$sku 
							), 
							'product' 
						);
					} else {
						$this->logger->info( 
							sprintf( 
								erp7sync_log_text( 'Found product by SKU fallback: WC ID %d for Odoo template ID %d (SKU: %s) - already has correct _odoo_product_id' ), 
								$wc_product_id, 
								$odoo_id, 
								$sku 
							), 
							'product' 
						);
					}
					return $wc_product_id;
				} else {
					$this->logger->debug( sprintf( 'SKU fallback: No product found with SKU "%s" for Odoo ID %d', $sku, $odoo_id ), 'product' );
				}
			} else {
				$this->logger->debug( sprintf( 'SKU fallback skipped: No SKU/default_code/barcode in Odoo data for template ID %d', $odoo_id ), 'product' );
			}
		}

		$this->logger->warning( 
			sprintf( 
				erp7sync_log_text( 'Product not found: Odoo template ID %d (searched by _odoo_product_id%s). Product may not be imported yet.' ), 
				$odoo_id, 
				$odoo_data ? ' and SKU' : '' 
			), 
			'product' 
		);
		return false;
	}

	/**
	 * Add log entry
	 *
	 * @param array  $logs Logs array (passed by reference).
	 * @param string $message Log message.
	 * @param string $type Log type (info, error, warning).
	 */
	/**
	 * Find WooCommerce variation by Odoo variant ID (product.product ID)
	 * 
	 * @param int $odoo_variant_id Odoo variant ID (product.product ID)
	 * @param int $parent_product_id Parent WooCommerce product ID (optional, for validation)
	 * @return int|false WooCommerce variation ID or false if not found
	 */
	private function find_variation_by_odoo_variant_id( $odoo_variant_id, $parent_product_id = 0 ) {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Variation lookup by Odoo ID meta.
		
		$odoo_variant_id = absint( $odoo_variant_id );
		if ( ! $odoo_variant_id ) {
			return false;
		}
		
		// Search for variation by _odoo_variation_id
		// If parent product ID is provided, validate that the variation belongs to it
		if ( $parent_product_id > 0 ) {
			$variation_id = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT pm.post_id FROM {$wpdb->postmeta} pm
					INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
					WHERE pm.meta_key = '_odoo_variation_id'
					AND pm.meta_value = %s
					AND p.post_type = 'product_variation'
					AND p.post_status = 'publish'
					AND p.post_parent = %d
					LIMIT 1",
					$odoo_variant_id,
					$parent_product_id
				)
			);
		} else {
			$variation_id = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT pm.post_id FROM {$wpdb->postmeta} pm
					INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
					WHERE pm.meta_key = '_odoo_variation_id'
					AND pm.meta_value = %s
					AND p.post_type = 'product_variation'
					AND p.post_status = 'publish'
					LIMIT 1",
					$odoo_variant_id
				)
			);
		}
		
		if ( $variation_id ) {
			return absint( $variation_id );
		}

		// phpcs:enable
		
		return false;
	}

	/**
	 * Count one product's outcome in a stock and price run.
	 *
	 * complete() builds the run's summary from these, not from the run log,
	 * which keeps only its last 100 lines. erp7sync_reset_realtime_run() sets
	 * them back to 0 when a run starts.
	 *
	 * @param string $outcome 'updated' or 'unchanged'.
	 * @return void
	 */
	/**
	 * Note a product a stock or price run could not read from Odoo.
	 *
	 * The run log names it too, but keeps only its last 100 lines, so on a
	 * large catalogue the line is gone by the end of the run and the summary
	 * never said which products were left as they were. Kept apart, as
	 * count_outcome() keeps the counts, and in the plugin log, which outlives
	 * the run.
	 *
	 * @param int    $odoo_id Odoo product template id.
	 * @param string $reason  What the read answered.
	 */
	private function note_not_read( $odoo_id, $reason ) {
		$not_read = get_option( 'erp7sync_realtime_sync_not_read', array() );
		$not_read = is_array( $not_read ) ? $not_read : array();
		$not_read[ absint( $odoo_id ) ] = sanitize_text_field( (string) $reason );
		update_option( 'erp7sync_realtime_sync_not_read', $not_read, false );

		$this->logger->warning(
			sprintf(
				erp7sync_log_text( 'Stock/price sync could not read Odoo product %1$d, so its WooCommerce product was not updated: %2$s. The next run tries it again.' ),
				absint( $odoo_id ),
				sanitize_text_field( (string) $reason )
			),
			'inventory-sync'
		);
	}

	private function count_outcome( $outcome ) {
		$key = 'erp7sync_realtime_sync_' . $outcome;
		update_option( $key, 1 + (int) get_option( $key, 0 ), false );
	}

	/**
	 * Ids for a log line, the first 50 of them, so one line stays readable.
	 *
	 * @param int[] $ids Ids.
	 * @return string
	 */
	private function id_list( $ids ) {
		$ids  = array_map( 'absint', (array) $ids );
		$list = implode( ', ', array_slice( $ids, 0, 50 ) );
		if ( count( $ids ) > 50 ) {
			$list .= sprintf( ' and %d more', count( $ids ) - 50 );
		}
		return $list;
	}

	private function add_log( &$logs, $message, $type = 'info' ) {
		$logs[] = array(
			'time' => current_time( 'mysql' ),
			'message' => $message,
			'type' => $type,
		);

		// Keep only last 100 log entries.
		if ( count( $logs ) > 100 ) {
			$logs = array_slice( $logs, -100 );
		}
	}
}
