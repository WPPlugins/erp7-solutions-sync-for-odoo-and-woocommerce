<?php
/**
 * Order Import Class
 *
 * Creates WooCommerce orders from Odoo/middleware data (e.g. order_for_wc webhook payload).
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles creating WC orders from Odoo order data (import / webhook).
 */
class ERP7Sync_Order_Import {

	/**
	 * Create a WooCommerce order from middleware order_for_wc payload, without
	 * WooCommerce's order emails and stock changes — the order already happened in
	 * Odoo. See erp7sync_without_order_side_effects().
	 *
	 * @param int             $odoo_order_id Odoo sale order ID.
	 * @param array           $order         order_for_wc structure (billing, shipping, line_items).
	 * @param ERP7Sync_Logger $logger        Logger instance.
	 * @return array|WP_Error Result with wc_order_id and imported, or WP_Error on failure.
	 */
	public function create_order_from_order_for_wc( $odoo_order_id, $order, $logger ) {
		return erp7sync_without_order_side_effects(
			function () use ( $odoo_order_id, $order, $logger ) {
				return $this->create_order_from_order_for_wc_now( $odoo_order_id, $order, $logger );
			}
		);
	}

	/**
	 * Create a WooCommerce order from middleware order_for_wc payload.
	 *
	 * Used by the order-import webhook when middleware sends billing, shipping, line_items
	 * with WC product IDs. Idempotent: skips if order already exists by _odoo_order_id.
	 *
	 * @param int              $odoo_order_id Odoo sale order ID.
	 * @param array            $order         order_for_wc structure (billing, shipping, line_items).
	 * @param ERP7Sync_Logger   $logger        Logger instance.
	 * @return array|WP_Error Result with wc_order_id and imported, or WP_Error on failure.
	 */
	private function create_order_from_order_for_wc_now( $odoo_order_id, $order, $logger ) {
		try {
			// An order whose Odoo link this store removed on purpose must not
			// come back as a second WooCommerce order. The duplicate check
			// below cannot see it — the unlink destroyed the very meta it reads
			// — so the tombstone the unlink left behind is asked first.
			//
			// Returning here rather than falling into the "already exists"
			// branch is the point: that branch applies Odoo's status and the
			// import field mappings to the order it finds, and an order
			// someone severed must not be written to at all.
			$unlinked = function_exists( 'erp7sync_order_unlinked_from_odoo' )
				? erp7sync_order_unlinked_from_odoo( $odoo_order_id )
				: null;
			if ( $unlinked ) {
				$logger->info(
					sprintf(
						erp7sync_log_text( 'Order import (order_for_wc): Odoo order %1$d was unlinked from WC order %2$d on %3$s, leaving it alone' ),
						$odoo_order_id,
						$unlinked->get_id(),
						(string) $unlinked->get_meta( '_erp7sync_unlinked_at', true )
					),
					'order-import'
				);
				return array(
					'skipped'     => true,
					'wc_order_id' => $unlinked->get_id(),
					'reason'      => 'unlinked_here',
				);
			}

			// Idempotency: skip if already imported (either sync-marker family).
			$args = array(
				'limit'      => 1,
				'meta_query' => array(
					'relation' => 'OR',
					array(
						'key'   => '_erp7sync_order_id',
						'value' => $odoo_order_id,
						'compare' => '=',
					),
					array(
						'key'   => '_odoo_order_id',
						'value' => $odoo_order_id,
						'compare' => '=',
					),
				),
				'return' => 'ids',
			);
			$existing = wc_get_orders( $args );
			if ( ! empty( $existing ) ) {
				$existing_id = absint( $existing[0] );

				// Skipping kept callbacks from creating the same order twice, and
				// that still holds — but it also meant a status change made in
				// Odoo never reached an order WooCommerce already had. Status is
				// applied here; the rest of the payload is still ignored, so a
				// repeated callback cannot rewrite line items or addresses.
				$status_updated = false;
				$existing_order = wc_get_order( $existing_id );
				if ( $existing_order && function_exists( 'erp7sync_apply_odoo_order_status' ) ) {
					$status_updated = erp7sync_apply_odoo_order_status(
						$existing_order,
						erp7sync_order_for_wc_status_value( $order ),
						$logger,
						'order-import'
					);
				}

				// Mapped fields reach an existing order too, under the same
				// switch as the status above. The payload is still otherwise
				// ignored — a repeated callback must not rewrite lines or
				// addresses — but a mapping writes only the keys its own rules
				// name, and a rule may not target a field WooCommerce computes.
				// Without this an import mapping worked exactly once, on the
				// run that created the order, and never again.
				$mapped = 0;
				if ( $existing_order && function_exists( 'erp7sync_fm_apply_import' ) && is_array( $order )
					&& 'yes' === erp7sync_get_setting( 'order_status_sync_enabled', 'no' ) ) {
					$mapped = erp7sync_fm_apply_import( $existing_order, $order, 'sale.order', 'order' );
					if ( $mapped > 0 ) {
						$existing_order->save();
					}
				}

				$logger->info(
					sprintf(
						erp7sync_log_text( 'Order import (order_for_wc): Odoo order %1$d already exists as WC order %2$d, %3$s%4$s' ),
						$odoo_order_id,
						$existing_id,
						$status_updated ? 'status updated from Odoo' : 'nothing to update',
						$mapped > 0 ? sprintf( ', %d mapped field(s) applied', $mapped ) : ''
					),
					'order-import'
				);
				return array(
					'skipped'        => true,
					'status_updated' => $status_updated,
					'mapped_fields'  => $mapped,
					'wc_order_id'    => $existing_id,
					'reason'         => ( $status_updated || $mapped > 0 ) ? 'status_updated' : 'already_exists',
				);
			}

			$wc_order = wc_create_order();
			if ( is_wp_error( $wc_order ) || ! $wc_order || ! is_a( $wc_order, 'WC_Order' ) ) {
				return new WP_Error( 'order_creation_failed', __( 'Failed to create WooCommerce order', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			}

			$billing  = isset( $order['billing'] ) && is_array( $order['billing'] ) ? $order['billing'] : array();
			$shipping = isset( $order['shipping'] ) && is_array( $order['shipping'] ) ? $order['shipping'] : array();
			$customer_data = isset( $order['customer'] ) && is_array( $order['customer'] ) ? $order['customer'] : array();

			// Customer: always attach to an existing WP user with this email. When
			// there is none, the "Customer accounts" setting on the Orders tab
			// decides between creating one and leaving the order as a guest
			// (customer_id = 0). Guest is the default, because creating
			// storefront accounts from imported records is a visible change to a
			// live store — Odoo contacts include suppliers and internal people,
			// not only buyers.
			if ( ! empty( $billing['email'] ) && is_email( $billing['email'] ) ) {
				$user = get_user_by( 'email', $billing['email'] );
				if ( $user ) {
					$wc_order->set_customer_id( $user->ID );
				} else {
					$erp7sync_new_id = self::maybe_create_customer( $billing, $logger );
					$wc_order->set_customer_id( $erp7sync_new_id );
					if ( ! $erp7sync_new_id ) {
						$logger->info( sprintf( erp7sync_log_text( 'Order import: no WP user for %s; creating guest order' ), sanitize_email( $billing['email'] ) ), 'order-import' );
					}
				}
			} else {
				$wc_order->set_customer_id( 0 );
			}

			// Order date.
			$date_str = isset( $order['date_created'] ) ? $order['date_created'] : ( isset( $order['date_order'] ) ? $order['date_order'] : '' );
			if ( $date_str && class_exists( 'WC_DateTime' ) ) {
				try {
					$wc_order->set_date_created( new WC_DateTime( $date_str ) );
				} catch ( Exception $e ) {
					// Ignore.
				}
			}

			// Billing.
			$wc_order->set_billing_first_name( isset( $billing['first_name'] ) ? sanitize_text_field( $billing['first_name'] ) : '' );
			$wc_order->set_billing_last_name( isset( $billing['last_name'] ) ? sanitize_text_field( $billing['last_name'] ) : '' );
			$wc_order->set_billing_company( isset( $billing['company'] ) ? sanitize_text_field( $billing['company'] ) : '' );
			$wc_order->set_billing_address_1( isset( $billing['address_1'] ) ? sanitize_text_field( $billing['address_1'] ) : '' );
			$wc_order->set_billing_address_2( isset( $billing['address_2'] ) ? sanitize_text_field( $billing['address_2'] ) : '' );
			$wc_order->set_billing_city( isset( $billing['city'] ) ? sanitize_text_field( $billing['city'] ) : '' );
			$wc_order->set_billing_country( $this->resolve_country_code( isset( $billing['country'] ) ? $billing['country'] : '' ) );
			$wc_order->set_billing_state( $this->resolve_state_code( isset( $billing['state'] ) ? $billing['state'] : '', $wc_order->get_billing_country() ) );
			$wc_order->set_billing_postcode( isset( $billing['postcode'] ) ? sanitize_text_field( $billing['postcode'] ) : '' );
			$wc_order->set_billing_email( isset( $billing['email'] ) ? sanitize_email( $billing['email'] ) : '' );
			$wc_order->set_billing_phone( isset( $billing['phone'] ) ? sanitize_text_field( $billing['phone'] ) : '' );

			// Shipping.
			$wc_order->set_shipping_first_name( isset( $shipping['first_name'] ) ? sanitize_text_field( $shipping['first_name'] ) : '' );
			$wc_order->set_shipping_last_name( isset( $shipping['last_name'] ) ? sanitize_text_field( $shipping['last_name'] ) : '' );
			$wc_order->set_shipping_company( isset( $shipping['company'] ) ? sanitize_text_field( $shipping['company'] ) : '' );
			$wc_order->set_shipping_address_1( isset( $shipping['address_1'] ) ? sanitize_text_field( $shipping['address_1'] ) : '' );
			$wc_order->set_shipping_address_2( isset( $shipping['address_2'] ) ? sanitize_text_field( $shipping['address_2'] ) : '' );
			$wc_order->set_shipping_city( isset( $shipping['city'] ) ? sanitize_text_field( $shipping['city'] ) : '' );
			$wc_order->set_shipping_country( $this->resolve_country_code( isset( $shipping['country'] ) ? $shipping['country'] : '' ) );
			$wc_order->set_shipping_state( $this->resolve_state_code( isset( $shipping['state'] ) ? $shipping['state'] : '', $wc_order->get_shipping_country() ) );
			$wc_order->set_shipping_postcode( isset( $shipping['postcode'] ) ? sanitize_text_field( $shipping['postcode'] ) : '' );
			$wc_order->set_shipping_phone( isset( $shipping['phone'] ) ? sanitize_text_field( $shipping['phone'] ) : '' );

			// Line items: resolve product (existing or create from line if missing in WC).
			// Flow: WC order exists first; each line looks up/creates product, then adds to order.
			$line_items  = isset( $order['line_items'] ) && is_array( $order['line_items'] ) ? $order['line_items'] : array();
			$items_added = 0;
			$erp7sync_rate_totals = array();
			foreach ( $line_items as $line ) {
				if ( ! is_array( $line ) ) {
					continue;
				}
				$product = $this->get_product_for_line( $line );
				$erp7sync_product_is_new = false;
				if ( ! $product ) {
					$product = $this->create_product_from_line( $line, $logger, $odoo_order_id );
					$erp7sync_product_is_new = (bool) $product;
				}
				if ( ! $product ) {
					continue;
				}
				$quantity = isset( $line['quantity'] ) ? max( 1, absint( $line['quantity'] ) ) : 1;
				if ( isset( $line['price'] ) ) {
					$price = floatval( $line['price'] );
				} elseif ( isset( $line['price_unit'] ) ) {
					$price = floatval( $line['price_unit'] );
				} else {
					$price = (float) $product->get_price();
				}
				$item_id  = $wc_order->add_product( $product, $quantity );
				if ( $item_id ) {
					$item = $wc_order->get_item( $item_id );
					if ( $item ) {
						$item->set_subtotal( $price * $quantity );
						$item->set_total( $price * $quantity );
						// The line's own tax, from Odoo's totals without and with
						// tax. It was 0 on every line, with the tax only on the
						// order, so per-line tax in WooCommerce reads 0 (QA retest #2).
						$erp7sync_line_tax = 0.0;
						if ( isset( $line['total'], $line['subtotal'] ) && is_numeric( $line['total'] ) && is_numeric( $line['subtotal'] ) ) {
							$erp7sync_line_tax = max( 0.0, round( (float) $line['total'] - (float) $line['subtotal'], wc_get_price_decimals() ) );
						}
						// WooCommerce derives a line's tax from its per-rate
						// breakdown whenever the order is read, so a bare amount
						// read back as 0. Booked against the WooCommerce rate with
						// Odoo's percentage, when the shop has one.
						$erp7sync_rate_id = 0;
						if ( $erp7sync_line_tax > 0 && $price * $quantity > 0 ) {
							$erp7sync_rate_id = $this->wc_tax_rate_for_percent( $erp7sync_line_tax / ( $price * $quantity ) * 100 );
						}
						$item->set_taxes(
							array(
								'total'    => $erp7sync_line_tax > 0 ? array( $erp7sync_rate_id => $erp7sync_line_tax ) : array(),
								'subtotal' => $erp7sync_line_tax > 0 ? array( $erp7sync_rate_id => $erp7sync_line_tax ) : array(),
							)
						);
						if ( $erp7sync_line_tax > 0 ) {
							$erp7sync_rate_totals[ $erp7sync_rate_id ] = ( $erp7sync_rate_totals[ $erp7sync_rate_id ] ?? 0 ) + $erp7sync_line_tax;
						}
						$this->apply_odoo_meta_to_order_line_item( $item, $line, $odoo_order_id );
						$item->save();
						$items_added++;

						// Seed the catalogue price on a product this import just
						// created — it has none otherwise.
						//
						// Deliberately NOT for products that already existed. A sale
						// line records what was charged at the time, so an import of
						// last year's orders was rewriting today's prices, one line
						// at a time, and paying a full product save for each. On a
						// 1,000-order backfill that is thousands of writes to undo
						// the catalogue. Prices belong to the product import.
						if ( $erp7sync_product_is_new
							&& $price > 0
							&& abs( (float) $product->get_regular_price() - $price ) > 0.001 ) {
							$product->set_regular_price( (string) $price );
							$product->set_price( (string) $price );
							$product->save();
						}
					}
				}
			}
			if ( $items_added === 0 ) {
				$wc_order->delete( true );
				return new WP_Error( 'no_items', __( 'No valid items could be added to order', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			}

			$wc_order->save();
			// Reload so totals use persisted line amounts (add_product initially stamps catalog price).
			$wc_order_id = $wc_order->get_id();
			$wc_order    = wc_get_order( $wc_order_id );
			if ( ! $wc_order ) {
				return new WP_Error( 'order_reload_failed', __( 'Failed to reload WooCommerce order after import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			}

			$line_sum = 0.0;
			foreach ( $wc_order->get_items( 'line_item' ) as $item ) {
				$line_sum += (float) $item->get_total();
			}

			$amount_total = isset( $order['amount_total'] ) ? floatval( $order['amount_total'] ) : ( isset( $order['total'] ) ? floatval( $order['total'] ) : 0 );
			$amount_tax   = isset( $order['amount_tax'] ) ? floatval( $order['amount_tax'] ) : ( isset( $order['total_tax'] ) ? floatval( $order['total_tax'] ) : 0 );

			// Prefer Odoo total when present and coherent; otherwise sum of imported line items.
			if ( $amount_total <= 0 || ( $line_sum > 0 && $amount_total + 0.01 < $line_sum ) ) {
				$amount_total = $line_sum + max( 0, $amount_tax );
			}

			// One tax line per rate, so the order's tax shows per rate as a
			// shop sale's does — only for rates the shop actually has.
			foreach ( $erp7sync_rate_totals as $erp7sync_rid => $erp7sync_amount ) {
				if ( $erp7sync_rid > 0 ) {
					$erp7sync_tax_item = new WC_Order_Item_Tax();
					$erp7sync_tax_item->set_rate( $erp7sync_rid );
					$erp7sync_tax_item->set_tax_total( $erp7sync_amount );
					$erp7sync_tax_item->set_shipping_tax_total( 0 );
					$wc_order->add_item( $erp7sync_tax_item );
				}
			}
			$wc_order->set_cart_tax( $amount_tax );
			$wc_order->set_shipping_total( 0 );
			$wc_order->set_shipping_tax( 0 );
			$wc_order->set_discount_total( 0 );
			$wc_order->set_discount_tax( 0 );
			$wc_order->set_total( $amount_total );
			$wc_order->save();
			// Avoid calculate_totals() here — it can overwrite Odoo line prices with stale catalog prices.
			if ( function_exists( 'erp7sync_update_order_meta' ) ) {
				erp7sync_update_order_meta( $wc_order, '_erp7sync_order_id', $odoo_order_id );
				if ( ! empty( $order['number'] ) ) {
					erp7sync_update_order_meta( $wc_order, '_erp7sync_order_name', sanitize_text_field( (string) $order['number'] ) );
				}
				erp7sync_update_order_meta( $wc_order, '_erp7sync_synced', 'yes' );
				erp7sync_update_order_meta( $wc_order, '_erp7sync_synced_date', current_time( 'mysql' ) );
				erp7sync_update_order_meta( $wc_order, '_erp7sync_imported', 'yes' );
			} else {
				$wc_order->update_meta_data( '_erp7sync_order_id', $odoo_order_id );
				if ( ! empty( $order['number'] ) ) {
					$wc_order->update_meta_data( '_erp7sync_order_name', sanitize_text_field( (string) $order['number'] ) );
				}
				$wc_order->update_meta_data( '_erp7sync_synced', 'yes' );
				$wc_order->update_meta_data( '_erp7sync_synced_date', current_time( 'mysql' ) );
				$wc_order->update_meta_data( '_erp7sync_imported', 'yes' );
				$wc_order->save();
			}

			// Store-defined field mappings, Odoo -> WooCommerce. Written before
			// the status change below so a mapping failure cannot leave an order
			// transitioned with its custom fields missing.
			if ( function_exists( 'erp7sync_get_field_map_for' ) ) {
				foreach ( erp7sync_get_field_map_for( 'order', 'import' ) as $erp7sync_row ) {
					$erp7sync_odoo_key = $erp7sync_row['odoo'];
					// Odoo omits fields it was not asked for; absent is not empty,
					// so skip rather than blanking what WooCommerce already holds.
					if ( ! is_array( $order ) || ! array_key_exists( $erp7sync_odoo_key, $order ) ) {
						continue;
					}
					erp7sync_write_mapped_value(
						'order',
						$wc_order->get_id(),
						$erp7sync_row['wc'],
						$order[ $erp7sync_odoo_key ],
						$erp7sync_row['source']
					);
				}
			}

			// Field mapping rules, the same engine products use. Written before
			// the status change below for the same reason as the rows above, and
			// saved once rather than per field.
			if ( function_exists( 'erp7sync_fm_apply_import' ) && is_array( $order ) ) {
				$erp7sync_fm_applied = erp7sync_fm_apply_import( $wc_order, $order, 'sale.order', 'order' );
				if ( $erp7sync_fm_applied > 0 ) {
					$wc_order->save();
					if ( $logger ) {
						$logger->info(
							sprintf( erp7sync_log_text( 'Order %d: applied %d mapped field(s) from Odoo' ), $wc_order->get_id(), $erp7sync_fm_applied ),
							'order-import'
						);
					}
				}
			}

			// An Odoo state goes through the store's mapping; a WooCommerce
			// status from the connector is checked as it always was below.
			$status = sanitize_text_field( erp7sync_order_for_wc_status_value( $order ) );
			if ( $status && ! in_array( str_replace( 'wc-', '', $status ), array( 'pending', 'processing', 'on-hold', 'completed', 'cancelled', 'refunded', 'failed' ), true ) ) {
				$status = erp7sync_resolve_import_order_status( $status );
			}
			if ( $status ) {
				$status = str_replace( 'wc-', '', $status );
				if ( in_array( $status, array( 'pending', 'processing', 'on-hold', 'completed', 'cancelled', 'refunded', 'failed' ), true ) ) {
					$erp7sync_from = $wc_order->get_status();
					if ( erp7sync_order_status_may_change( $erp7sync_from, $status ) ) {
						$wc_order->update_status( $status, __( 'Order status from Odoo import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
					} elseif ( $logger && $erp7sync_from !== $status ) {
						$logger->info(
							sprintf(
								erp7sync_log_text( 'Order %1$d: left as %2$s; Odoo reports %3$s, which would move it backwards.' ),
								$wc_order->get_id(),
								$erp7sync_from,
								$status
							),
							'order-import'
						);
					}
				}
			}

			$logger->success( sprintf( erp7sync_log_text( 'Order imported from Odoo: sale order %d → WooCommerce order #%s.' ), $odoo_order_id, $wc_order_id ), 'order-import' );
			return array( 'wc_order_id' => $wc_order_id, 'imported' => true );
		} catch ( Exception $e ) {
			/* translators: %s: exception error message */
			return new WP_Error( 'import_exception', sprintf( __( 'Exception importing order: %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $e->getMessage() ) );
		}
	}

	/**
	 * Get WooCommerce product for a line item. Middleware may send product_id as WC ID or Odoo product ID; also supports SKU.
	 *
	 * @param array $line Line item (product_id, odoo_product_id, sku, etc.).
	 * @return WC_Product|false
	 */
	private function get_product_for_line( $line ) {
		$product_id = isset( $line['product_id'] ) ? absint( $line['product_id'] ) : 0;
		$odoo_id    = isset( $line['odoo_product_id'] ) ? absint( $line['odoo_product_id'] ) : 0;
		// When only product_id is sent (Odoo ID), use it for meta lookup; do not treat as WC ID until last.
		$meta_odoo_id = $odoo_id > 0 ? $odoo_id : $product_id;
		$had_explicit_odoo = array_key_exists( 'odoo_product_id', $line );
		$sku          = isset( $line['sku'] ) && is_string( $line['sku'] ) ? trim( $line['sku'] ) : '';

		// 1. SKU (reliable when middleware sends Odoo-style product_id that collides with WP post IDs).
		if ( $sku !== '' ) {
			$wc_id = wc_get_product_id_by_sku( $sku );
			if ( $wc_id ) {
				$product = wc_get_product( $wc_id );
				if ( $product && ( $product->is_type( 'simple' ) || $product->is_type( 'variable' ) || $product->is_type( 'variation' ) ) ) {
					return $product;
				}
			}
		}

		// 2. Match on Odoo ids — but each id against its OWN meta.
		//
		// A sale line's product_id is a product.product: a VARIANT. This used to
		// search that number against the template keys too, so an order line for
		// variant 4 matched a completely unrelated product whose TEMPLATE was 4 —
		// on a real order, two units of a shirt arrived as two units of a
		// discount product. The two id spaces are independent; matching across
		// them is guesswork that happens to succeed often enough to hide.
		$variant_odoo_id  = $meta_odoo_id;
		$template_odoo_id = isset( $line['product_tmpl_id'] ) ? absint( $line['product_tmpl_id'] ) : 0;

		if ( $variant_odoo_id > 0 ) {
			$posts = get_posts(
				array(
					'post_type'      => array( 'product', 'product_variation' ),
					'posts_per_page' => 1,
					'fields'         => 'ids',
					'meta_query'     => array(
						'relation' => 'OR',
						array( 'key' => '_erp7sync_variation_id', 'value' => $variant_odoo_id, 'compare' => '=' ),
						array( 'key' => '_odoo_variation_id', 'value' => $variant_odoo_id, 'compare' => '=' ),
					),
				)
			);
			if ( ! empty( $posts ) ) {
				return wc_get_product( absint( $posts[0] ) );
			}
		}

		// Only a template id may match the template meta, and only when the
		// product is not variable — a variable parent cannot be an order line.
		if ( $template_odoo_id > 0 ) {
			$posts = get_posts(
				array(
					'post_type'      => array( 'product' ),
					'posts_per_page' => 1,
					'fields'         => 'ids',
					'meta_query'     => array(
						'relation' => 'OR',
						array( 'key' => '_erp7sync_product_id', 'value' => $template_odoo_id, 'compare' => '=' ),
						array( 'key' => '_odoo_product_id', 'value' => $template_odoo_id, 'compare' => '=' ),
					),
				)
			);
			if ( ! empty( $posts ) ) {
				$candidate = wc_get_product( absint( $posts[0] ) );
				if ( $candidate && ! $candidate->is_type( 'variable' ) ) {
					return $candidate;
				}
			}
		}

		// 3. product_id as WC post ID when payload does not declare odoo_product_id (avoids WC post collision with Odoo IDs).
		if ( $product_id && ! $had_explicit_odoo ) {
			$product = wc_get_product( $product_id );
			if ( $product && ( $product->is_type( 'simple' ) || $product->is_type( 'variable' ) || $product->is_type( 'variation' ) ) ) {
				return $product;
			}
		}

		return false;
	}

	/**
	 * The WooCommerce tax rate with this percentage, or 0 when the shop has none.
	 *
	 * @param float $percent Rate, e.g. 10 for 10%.
	 * @return int Tax rate id.
	 */
	private function wc_tax_rate_for_percent( $percent ) {
		global $wpdb;
		static $cache = array();
		$key = number_format( (float) $percent, 2, '.', '' );
		if ( isset( $cache[ $key ] ) ) {
			return $cache[ $key ];
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one small lookup per rate, cached above.
		$id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT tax_rate_id FROM {$wpdb->prefix}woocommerce_tax_rates WHERE ABS( tax_rate - %f ) < 0.01 ORDER BY tax_rate_order, tax_rate_id LIMIT 1",
				(float) $percent
			)
		);
		$cache[ $key ] = $id;
		return $id;
	}

	/**
	 * Save Odoo linkage + import flags on a product created or matched during order import.
	 *
	 * @param WC_Product      $product       Product.
	 * @param array           $line          Line item from order_for_wc.
	 * @param int             $odoo_order_id Parent Odoo sale.order id.
	 * @param ERP7Sync_Logger|null $logger   Logger, when the caller has one.
	 */
	private function apply_odoo_meta_to_imported_product( $product, $line, $odoo_order_id = 0, $logger = null ) {
		if ( ! $product || ! is_a( $product, 'WC_Product' ) ) {
			return;
		}
		// A sale line's product_id is a product.product — a VARIANT id. Writing it
		// to _erp7sync_product_id, the key that means TEMPLATE everywhere else,
		// made every consumer of that key wrong: variant 1127 was read as
		// template 1127, and a variation of one product was attached to another
		// product that happened to share the number.
		//
		// Variant id goes to the variant key. The template id is written only
		// when the service actually told us what it is.
		$odoo_id  = isset( $line['odoo_product_id'] ) ? absint( $line['odoo_product_id'] ) : ( isset( $line['product_id'] ) ? absint( $line['product_id'] ) : 0 );
		$odoo_tpl = isset( $line['product_tmpl_id'] ) ? absint( $line['product_tmpl_id'] ) : 0;

		if ( $odoo_id > 0 ) {
			$product->update_meta_data( '_erp7sync_variation_id', (string) $odoo_id );
		}

		if ( $odoo_tpl > 0 ) {
			if ( function_exists( 'erp7sync_update_product_meta' ) ) {
				erp7sync_update_product_meta( $product, '_erp7sync_product_id', $odoo_tpl );
			} else {
				$product->update_meta_data( '_erp7sync_product_id', $odoo_tpl );
			}

			// The product importer matches on _odoo_product_id, and the variable
			// parent built by this same import already writes it. A simple
			// product created here did not, so it stayed invisible to the
			// importer: the next product run found nothing to match and created
			// a second copy of a product this store already had.
			//
			// Not on a variation — there the template id belongs to the parent,
			// and the variant id is kept in _erp7sync_variation_id above.
			// Never re-point an existing link. This method also runs on the
			// SKU-collision branch, where the product it lands on may already
			// belong to a different Odoo template — overwriting there would
			// hand one product's identity to another, and the product importer
			// trusts this key. An empty link is safe to fill; a conflicting one
			// is a data problem to report, not to silently resolve.
			if ( ! $product->is_type( 'variation' ) ) {
				$erp7sync_existing_link = absint( $product->get_meta( '_odoo_product_id' ) );
				if ( ! $erp7sync_existing_link ) {
					$product->update_meta_data( '_odoo_product_id', (string) $odoo_tpl );
				} elseif ( $erp7sync_existing_link !== $odoo_tpl && $logger ) {
					$logger->warning(
						sprintf(
							erp7sync_log_text( 'Order import: product %d is already linked to Odoo template %d; leaving it alone rather than re-pointing it at %d.' ),
							$product->get_id(),
							$erp7sync_existing_link,
							$odoo_tpl
						),
						'order-import'
					);
				}
			}
		} elseif ( $odoo_id > 0 && ! $product->get_meta( '_erp7sync_product_id' ) ) {
			// No template id available (older service build). Better to leave the
			// template key empty than to fill it with a variant id.
			$product->delete_meta_data( '_erp7sync_product_id' );
		}
		$product->update_meta_data( '_erp7sync_synced', 'yes' );
		$product->update_meta_data( '_erp7sync_synced_date', current_time( 'mysql' ) );
		$product->update_meta_data( '_erp7sync_imported', 'yes' );
		$product->update_meta_data( '_erp7sync_import_source', 'order_import' );
		if ( $odoo_order_id > 0 ) {
			$product->update_meta_data( '_erp7sync_imported_from_order_id', (string) $odoo_order_id );
		}
		$product->save();
	}

	/**
	 * Store Odoo ids on the WC order line item (sale.order.line id is per-line, not on catalog product).
	 *
	 * @param WC_Order_Item_Product $item          Order line item.
	 * @param array                 $line          Line from order_for_wc.
	 * @param int                   $odoo_order_id Odoo sale.order id.
	 */
	private function apply_odoo_meta_to_order_line_item( $item, $line, $odoo_order_id = 0 ) {
		if ( ! $item || ! is_a( $item, 'WC_Order_Item' ) ) {
			return;
		}
		$odoo_pid = isset( $line['odoo_product_id'] ) ? absint( $line['odoo_product_id'] ) : ( isset( $line['product_id'] ) ? absint( $line['product_id'] ) : 0 );
		if ( $odoo_pid > 0 ) {
			$item->update_meta_data( '_erp7sync_product_id', $odoo_pid );
		}
		if ( isset( $line['id'] ) && absint( $line['id'] ) > 0 ) {
			$item->update_meta_data( '_erp7sync_sale_line_id', absint( $line['id'] ) );
		}
		if ( $odoo_order_id > 0 ) {
			$item->update_meta_data( '_erp7sync_order_id', (string) $odoo_order_id );
		}
	}

	/**
	 * Create the variation an order line refers to, under its variable parent.
	 *
	 * The parent is keyed on the Odoo TEMPLATE id, so every line of the same
	 * product lands under one variable product instead of scattering a simple
	 * product per size. Attribute names and keys follow the same convention the
	 * product importer uses (local attributes, `sanitize_title()` keys), so a
	 * later full import of that template matches these rows rather than fighting
	 * them for the SKU.
	 *
	 * @param array           $line          Line item from the middleware.
	 * @param ERP7Sync_Logger $logger        Logger.
	 * @param int             $odoo_order_id Parent Odoo sale.order id.
	 * @param int             $template_id   Odoo product.template id.
	 * @param array           $attributes    [{id, name, values:[{id, name}]}]
	 * @param string          $sku           Variant SKU.
	 * @param string          $title         Line title (fallback parent name).
	 * @param float           $price         Unit price.
	 * @param int             $variant_id    Odoo product.product id.
	 * @return WC_Product_Variation|false
	 */
	private function create_variation_from_line( $line, $logger, $odoo_order_id, $template_id, $attributes, $sku, $title, $price, $variant_id ) {
		// One value per attribute — this line is a single variant.
		$wanted = array();
		foreach ( $attributes as $attribute ) {
			$attr_name = isset( $attribute['name'] ) ? sanitize_text_field( (string) $attribute['name'] ) : '';
			$values    = ( isset( $attribute['values'] ) && is_array( $attribute['values'] ) ) ? $attribute['values'] : array();
			$first     = reset( $values );
			$val_name  = ( is_array( $first ) && isset( $first['name'] ) ) ? sanitize_text_field( (string) $first['name'] ) : '';
			if ( '' === $attr_name || '' === $val_name ) {
				continue;
			}
			$wanted[ $attr_name ] = $val_name;
		}
		if ( empty( $wanted ) ) {
			return false;
		}

		$parent = $this->find_or_create_variable_parent( $template_id, $line, $title, $logger );
		if ( ! $parent ) {
			return false;
		}

		// The parent must advertise every value its variations use, or
		// WooCommerce shows the variation but will not let anyone pick it.
		$parent_attributes = $parent->get_attributes();
		$changed           = false;
		$position          = count( $parent_attributes );
		foreach ( $wanted as $attr_name => $val_name ) {
			$key = sanitize_title( $attr_name );
			if ( isset( $parent_attributes[ $key ] ) ) {
				$options = $parent_attributes[ $key ]->get_options();
				if ( ! in_array( $val_name, $options, true ) ) {
					$options[] = $val_name;
					$parent_attributes[ $key ]->set_options( $options );
					$changed = true;
				}
				continue;
			}
			$attribute_obj = new WC_Product_Attribute();
			$attribute_obj->set_id( 0 );
			$attribute_obj->set_name( $attr_name );
			$attribute_obj->set_options( array( $val_name ) );
			$attribute_obj->set_position( $position++ );
			$attribute_obj->set_visible( true );
			$attribute_obj->set_variation( true );
			$parent_attributes[ $key ] = $attribute_obj;
			$changed                   = true;
		}
		if ( $changed ) {
			$parent->set_attributes( $parent_attributes );
			$parent->save();
		}

		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		if ( '' !== $sku ) {
			$variation->set_sku( $sku );
		}
		$variation->set_regular_price( (string) $price );
		$variation->set_price( (string) $price );
		$variation->set_status( 'publish' );

		$variation_attributes = array();
		foreach ( $wanted as $attr_name => $val_name ) {
			$variation_attributes[ sanitize_title( $attr_name ) ] = $val_name;
		}
		$variation->set_attributes( $variation_attributes );

		// Same stale-lookup handling as the simple path: a SKU can be held by
		// index rows whose product is long gone.
		try {
			$variation->save();
		} catch ( Exception $e ) {
			if ( '' === $sku
				|| ! function_exists( 'erp7sync_is_orphan_sku_lookup_error' )
				|| ! erp7sync_is_orphan_sku_lookup_error( $e->getMessage() )
				|| erp7sync_clear_orphan_sku_lookup( $sku ) < 1
			) {
				$logger->error( sprintf( erp7sync_log_text( 'Order import: could not create variation for SKU %s — %s' ), $sku, $e->getMessage() ), 'order-import' );
				return false;
			}
			try {
				$variation->save();
			} catch ( Exception $retry_error ) {
				$logger->error( sprintf( erp7sync_log_text( 'Order import: could not create variation for SKU %s after clearing stale lookup rows — %s' ), $sku, $retry_error->getMessage() ), 'order-import' );
				return false;
			}
		}

		$variation_id = $variation->get_id();
		if ( $variant_id > 0 ) {
			// Both keys: the importer reads one, the exporter the other.
			update_post_meta( $variation_id, '_odoo_variation_id', (string) $variant_id );
			update_post_meta( $variation_id, '_erp7sync_variation_id', (string) $variant_id );
		}
		update_post_meta( $variation_id, '_erp7sync_imported', 'yes' );
		update_post_meta( $variation_id, '_erp7sync_import_source', 'order_import' );
		if ( $odoo_order_id > 0 ) {
			update_post_meta( $variation_id, '_erp7sync_imported_from_order_id', (string) $odoo_order_id );
		}

		// Flushing the parent's transients and re-syncing its price range on every
		// variation is wasted work when an order adds several variations of the
		// same product, and doubly so across a run. Queue it and let WooCommerce
		// do it once per parent at shutdown.
		if ( function_exists( 'wc_deferred_product_sync' ) ) {
			wc_deferred_product_sync( $parent->get_id() );
		} elseif ( function_exists( 'wc_delete_product_transients' ) ) {
			wc_delete_product_transients( $parent->get_id() );
		}

		$logger->info(
			sprintf(
				erp7sync_log_text( 'Order import: created WC variation %d of product %d from line (SKU: %s, Odoo variant: %d, template: %d, %s)' ),
				$variation_id,
				$parent->get_id(),
				$sku,
				$variant_id,
				$template_id,
				wp_json_encode( $wanted )
			),
			'order-import'
		);

		return wc_get_product( $variation_id );
	}

	/**
	 * Find the variable product for an Odoo template, or create an empty one.
	 *
	 * Matching is on the Odoo template id under either meta key the plugin has
	 * used, so a parent created by the product importer is reused rather than
	 * duplicated.
	 *
	 * @param int             $template_id Odoo product.template id.
	 * @param array           $line        Line item (for the template name).
	 * @param string          $title       Fallback name.
	 * @param ERP7Sync_Logger $logger      Logger.
	 * @return WC_Product_Variable|false
	 */
	private function find_or_create_variable_parent( $template_id, $line, $title, $logger ) {
		global $wpdb;

		// An order with four lines of the same product asks for the same parent
		// four times, and a run of 900 orders repeats that across every batch.
		// The lookup is a postmeta scan (meta_value is not indexed), so caching
		// it per request removes most of the queries this path costs.
		static $erp7sync_parent_cache = array();
		if ( isset( $erp7sync_parent_cache[ $template_id ] ) ) {
			$cached = wc_get_product( $erp7sync_parent_cache[ $template_id ] );
			if ( $cached && $cached->is_type( 'variable' ) ) {
				return $cached;
			}
			unset( $erp7sync_parent_cache[ $template_id ] );
		}

		// Match on _odoo_product_id ONLY. That key has always meant "Odoo
		// template", and only the product importer writes it.
		//
		// _erp7sync_product_id is deliberately not trusted: order import used to
		// write VARIANT ids into it, so a lookup for template 1127 matched a
		// product whose real template was 408 but which carried variant 1127 —
		// and promoting that to variable attached one product's variation to a
		// different product. New writes are correct now, but historic rows still
		// hold the bad value, so the key stays untrusted here.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- targeted id lookup; no cache exists for it.
		$existing_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT pm.post_id FROM {$wpdb->postmeta} pm
				INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_type = 'product'
				WHERE pm.meta_key = '_odoo_product_id' AND pm.meta_value = %s
				ORDER BY pm.post_id ASC LIMIT 1",
				(string) $template_id
			)
		);

		if ( $existing_id ) {
			$product = wc_get_product( $existing_id );
			if ( ! $product ) {
				return false;
			}
			if ( ! $product->is_type( 'variable' ) ) {
				// Promote only a placeholder. The match above proves this product
				// IS this template, but a real simple product that a shop owner
				// maintains must not be silently converted to variable.
				if ( 'order_import' !== $product->get_meta( '_erp7sync_import_source' ) ) {
					$logger->warning(
						sprintf( erp7sync_log_text( 'Order import: product %d is the store copy of Odoo template %d but is not a variable product; leaving it unchanged.' ), $existing_id, $template_id ),
						'order-import'
					);
					return false;
				}
				wp_set_object_terms( $existing_id, 'variable', 'product_type' );
				$product = wc_get_product( $existing_id );
			}
			if ( $product && $product->is_type( 'variable' ) ) {
				$erp7sync_parent_cache[ $template_id ] = $existing_id;
				return $product;
			}
			return false;
		}

		$name = isset( $line['template_name'] ) && '' !== trim( (string) $line['template_name'] )
			? sanitize_text_field( (string) $line['template_name'] )
			: $title;

		$parent = new WC_Product_Variable();
		$parent->set_name( $name );
		$parent->set_status( 'publish' );
		$parent->set_catalog_visibility( 'visible' );
		try {
			$parent->save();
		} catch ( Exception $e ) {
			$logger->error( sprintf( erp7sync_log_text( 'Order import: could not create variable parent for Odoo template %d — %s' ), $template_id, $e->getMessage() ), 'order-import' );
			return false;
		}

		$parent_id = $parent->get_id();
		update_post_meta( $parent_id, '_odoo_product_id', (string) $template_id );
		update_post_meta( $parent_id, '_erp7sync_product_id', (string) $template_id );
		update_post_meta( $parent_id, '_erp7sync_imported', 'yes' );
		update_post_meta( $parent_id, '_erp7sync_import_source', 'order_import' );

		$logger->info( sprintf( erp7sync_log_text( 'Order import: created variable product %d for Odoo template %d (%s)' ), $parent_id, $template_id, $name ), 'order-import' );

		$erp7sync_parent_cache[ $template_id ] = $parent_id;

		return wc_get_product( $parent_id );
	}

	/**
	 * Create a simple WooCommerce product from order line when product does not exist in WC.
	 *
	 * @param array           $line            Line item (name, sku, price, odoo_product_id, etc.).
	 * @param ERP7Sync_Logger  $logger          Logger instance.
	 * @param int             $odoo_order_id   Parent Odoo sale.order id (for product meta).
	 * @return WC_Product|false Created product or false on failure.
	 */
	private function create_product_from_line( $line, $logger, $odoo_order_id = 0 ) {
		$name = isset( $line['name'] ) && is_string( $line['name'] ) ? trim( $line['name'] ) : '';
		if ( $name === '' ) {
			return false;
		}
		// Use first line as product title (name can contain newlines/description).
		$title = preg_replace( '/\s*[\r\n].*$/s', '', $name );
		// Odoo writes a sale line as "[internal reference] name", and that
		// reference became part of the shop's product name ("[QA-ODOO-W] QA
		// Odoo-only Widget"). The reference is the SKU, kept separately.
		$title = preg_replace( '/^\[[^\]]*\]\s*/', '', (string) $title );
		$title = sanitize_text_field( substr( $title, 0, 255 ) );
		if ( $title === '' ) {
			$title = __( 'Imported product', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		}

		$odoo_id = isset( $line['odoo_product_id'] ) ? absint( $line['odoo_product_id'] ) : ( isset( $line['product_id'] ) ? absint( $line['product_id'] ) : 0 );
		$sku     = isset( $line['sku'] ) && is_string( $line['sku'] ) ? trim( $line['sku'] ) : '';
		if ( $sku === '' && $odoo_id > 0 ) {
			$sku = 'odoo-' . $odoo_id;
		}
		if ( $sku !== '' && wc_get_product_id_by_sku( $sku ) ) {
			// SKU already exists (race or duplicate) — fetch, sync Odoo meta, return.
			$existing_id = wc_get_product_id_by_sku( $sku );
			$product     = wc_get_product( $existing_id );
			if ( $product && ( $product->is_type( 'simple' ) || $product->is_type( 'variable' ) || $product->is_type( 'variation' ) ) ) {
				$this->apply_odoo_meta_to_imported_product( $product, $line, $odoo_order_id, $logger );
				return $product;
			}
			return false;
		}

		$price = isset( $line['price'] ) ? floatval( $line['price'] ) : 0;

		// A sale line points at a product.product, which for a variable product
		// is one VARIANT. Creating that as a standalone simple product gives the
		// variant's SKU to something that is not a variation — and the later
		// product import for the same template then throws on the duplicate SKU
		// and loses the variation entirely. Build the variation instead, under a
		// variable parent keyed to the Odoo template.
		//
		// Only when the template genuinely has more than one variant: a
		// single-variant template is how Odoo writes a simple product, and it
		// should stay simple here too.
		$erp7sync_template_id  = isset( $line['product_tmpl_id'] ) ? absint( $line['product_tmpl_id'] ) : 0;
		$erp7sync_variant_cnt  = isset( $line['variant_count'] ) ? absint( $line['variant_count'] ) : 0;
		$erp7sync_line_attrs   = ( isset( $line['attributes'] ) && is_array( $line['attributes'] ) ) ? $line['attributes'] : array();

		// Only in local-attribute mode. The product importer builds `pa_*`
		// taxonomy attributes when the store chose global, and a local attribute
		// created here would be a different attribute entirely — the parent would
		// carry both, and the variation's meta key would not match the one the
		// importer writes. Under global, keep the old simple-product behaviour
		// until this path can create taxonomy terms the same way.
		$erp7sync_attr_mode = erp7sync_get_setting( 'product_import_attributes_as', 'local' );
		if ( ! in_array( $erp7sync_attr_mode, array( 'local', 'global' ), true ) ) {
			$erp7sync_attr_mode = 'local';
		}

		if ( 'local' === $erp7sync_attr_mode && $erp7sync_template_id > 0 && $erp7sync_variant_cnt > 1 && ! empty( $erp7sync_line_attrs ) ) {
			$erp7sync_variation = $this->create_variation_from_line(
				$line,
				$logger,
				$odoo_order_id,
				$erp7sync_template_id,
				$erp7sync_line_attrs,
				$sku,
				$title,
				$price,
				$odoo_id
			);
			if ( $erp7sync_variation ) {
				return $erp7sync_variation;
			}
			// Fall through to the simple product: recording the order with a
			// placeholder beats failing the import outright.
			$logger->warning(
				sprintf( erp7sync_log_text( 'Order import: could not build variation for SKU %s (Odoo template %d); falling back to a simple product.' ), $sku, $erp7sync_template_id ),
				'order-import'
			);
		}

		$product = new WC_Product_Simple();
		$product->set_name( $title );
		if ( $sku !== '' ) {
			$product->set_sku( $sku );
		}
		$product->set_status( 'publish' );
		$product->set_catalog_visibility( 'visible' );
		$product->set_regular_price( (string) $price );
		$product->set_price( (string) $price );
		// Marked before the first save, not after: that save fires the product
		// export hooks, and an unmarked placeholder went to Odoo as a new
		// template (QA BUG-05).
		$product->update_meta_data( '_erp7sync_imported', 'yes' );
		$product->update_meta_data( '_erp7sync_import_source', 'order_import' );

		// WooCommerce checks SKU uniqueness against wc_product_meta_lookup, which
		// can hold rows for products that no longer exist. An order arriving for
		// such a SKU would otherwise throw here and fail the whole order import —
		// a customer-facing failure caused by a stale index row. Clear the orphans
		// and save once more; a SKU held by a real product still throws, as it must.
		try {
			$product->save();
		} catch ( Exception $e ) {
			if ( '' === $sku
				|| ! function_exists( 'erp7sync_is_orphan_sku_lookup_error' )
				|| ! erp7sync_is_orphan_sku_lookup_error( $e->getMessage() )
				|| erp7sync_clear_orphan_sku_lookup( $sku ) < 1
			) {
				$logger->error( sprintf( erp7sync_log_text( 'Order import: could not create product for SKU %s — %s' ), $sku, $e->getMessage() ), 'order-import' );
				return false;
			}
			$logger->warning( sprintf( erp7sync_log_text( 'Order import: SKU %s was held by stale lookup rows for deleted products; cleared and retrying.' ), $sku ), 'order-import' );
			try {
				$product->save();
			} catch ( Exception $retry_error ) {
				$logger->error( sprintf( erp7sync_log_text( 'Order import: could not create product for SKU %s after clearing stale lookup rows — %s' ), $sku, $retry_error->getMessage() ), 'order-import' );
				return false;
			}
		}

		$this->apply_odoo_meta_to_imported_product( $product, $line, $odoo_order_id, $logger );

		$logger->info( sprintf( erp7sync_log_text( 'Order import: created WC product %d from line (SKU: %s, Odoo ID: %d)' ), $product->get_id(), $sku, $odoo_id ), 'order-import' );
		return $product;
	}

	/**
	 * Resolve country to 2-char ISO code (order_for_wc may send [id, name] or string).
	 *
	 * @param mixed $country Country value from order_for_wc.
	 * @return string Two-letter country code.
	 */
	private function resolve_country_code( $country ) {
		if ( is_array( $country ) ) {
			$name = isset( $country[1] ) ? $country[1] : ( isset( $country[0] ) ? $country[0] : '' );
			if ( is_string( $name ) && strlen( $name ) === 2 ) {
				return strtoupper( $name );
			}
			if ( is_string( $name ) && function_exists( 'WC' ) && WC()->countries ) {
				$countries = WC()->countries->get_countries();
				$code      = array_search( $name, $countries, true );
				if ( false !== $code ) {
					return (string) $code;
				}
			}
			return '';
		}
		if ( is_string( $country ) && strlen( $country ) >= 2 ) {
			return strlen( $country ) === 2 ? strtoupper( $country ) : substr( $country, 0, 2 );
		}
		return '';
	}

	/**
	 * Resolve state/province code from order_for_wc (may be [id, "Alabama (US)"] or string).
	 *
	 * @param mixed  $state        State value from order_for_wc.
	 * @param string $country_code Two-letter country code.
	 * @return string State code or sanitized label.
	 */
	private function resolve_state_code( $state, $country_code = '' ) {
		$label = '';
		if ( is_array( $state ) ) {
			$label = isset( $state[1] ) ? (string) $state[1] : ( isset( $state[0] ) ? (string) $state[0] : '' );
		} elseif ( is_string( $state ) || is_numeric( $state ) ) {
			$label = (string) $state;
		}
		$label = trim( $label );
		if ( '' === $label ) {
			return '';
		}
		// Already a short code (e.g. AL, CA).
		if ( strlen( $label ) <= 3 && preg_match( '/^[A-Za-z0-9]+$/', $label ) ) {
			return strtoupper( $label );
		}
		// Odoo-style "Alabama (US)" → try match WC states for country.
		$name = $label;
		if ( preg_match( '/^(.+?)\s*\(([A-Z]{2})\)\s*$/', $label, $m ) ) {
			$name = trim( $m[1] );
			if ( '' === $country_code && ! empty( $m[2] ) ) {
				$country_code = $m[2];
			}
		}
		if ( $country_code && function_exists( 'WC' ) && WC()->countries ) {
			$states = WC()->countries->get_states( $country_code );
			if ( is_array( $states ) && ! empty( $states ) ) {
				$code = array_search( $name, $states, true );
				if ( false !== $code ) {
					return (string) $code;
				}
				foreach ( $states as $scode => $sname ) {
					if ( 0 === strcasecmp( (string) $sname, $name ) ) {
						return (string) $scode;
					}
				}
			}
		}
		return sanitize_text_field( $label );
	}

	/**
	 * Create a customer account for an imported order, when the store asks for it.
	 *
	 * Returns the new user id, or 0 to leave the order as a guest — so a caller
	 * can pass the result straight to set_customer_id() either way.
	 *
	 * Deliberately uses wp_insert_user() rather than wc_create_new_customer():
	 * the latter can send WooCommerce's "your account has been created" email,
	 * and a bulk import would mail every historical customer at once. The
	 * account gets a random password nobody holds; the customer sets one through
	 * "lost password" if they ever sign in.
	 *
	 * @param array  $billing Billing block from the Odoo payload.
	 * @param object $logger  Plugin logger.
	 * @return int User id, or 0 for a guest order.
	 */
	private static function maybe_create_customer( $billing, $logger ) {
		if ( function_exists( 'erp7sync_get_setting' ) ) {
			$enabled = 'yes' === erp7sync_get_setting( 'order_import_create_customer', 'no' );
		} else {
			$settings = get_option( 'erp7sync_integration_settings', array() );
			$enabled  = is_array( $settings ) && 'yes' === ( $settings['order_import_create_customer'] ?? 'no' );
		}
		if ( ! $enabled ) {
			return 0;
		}

		$email = sanitize_email( $billing['email'] ?? '' );
		if ( ! $email || ! is_email( $email ) ) {
			return 0;
		}
		// Re-check under the setting: another import in the same run may have
		// created this account a moment ago.
		$existing = get_user_by( 'email', $email );
		if ( $existing ) {
			return (int) $existing->ID;
		}

		$base  = sanitize_user( current( explode( '@', $email ) ), true );
		$login = $base !== '' ? $base : 'customer';
		$i     = 1;
		while ( username_exists( $login ) ) {
			$login = $base . '-' . ++$i;
		}

		$user_id = wp_insert_user(
			array(
				'user_login'   => $login,
				'user_email'   => $email,
				'user_pass'    => wp_generate_password( 24, true ),
				'first_name'   => sanitize_text_field( $billing['first_name'] ?? '' ),
				'last_name'    => sanitize_text_field( $billing['last_name'] ?? '' ),
				'display_name' => trim( sanitize_text_field( ( $billing['first_name'] ?? '' ) . ' ' . ( $billing['last_name'] ?? '' ) ) ),
				'role'         => 'customer',
			)
		);

		if ( is_wp_error( $user_id ) ) {
			$logger->warning(
				sprintf( erp7sync_log_text( 'Order import: could not create a customer for %s (%s); importing as a guest order' ), $email, $user_id->get_error_message() ),
				'order-import'
			);
			return 0;
		}

		// Billing details on the account, so the customer sees them prefilled.
		foreach ( array(
			'billing_first_name' => $billing['first_name'] ?? '',
			'billing_last_name'  => $billing['last_name'] ?? '',
			'billing_company'    => $billing['company'] ?? '',
			'billing_email'      => $email,
			'billing_phone'      => $billing['phone'] ?? '',
			'billing_address_1'  => $billing['address_1'] ?? '',
			'billing_address_2'  => $billing['address_2'] ?? '',
			'billing_city'       => $billing['city'] ?? '',
			'billing_state'      => $billing['state'] ?? '',
			'billing_postcode'   => $billing['postcode'] ?? '',
			'billing_country'    => $billing['country'] ?? '',
		) as $meta_key => $meta_value ) {
			if ( '' !== $meta_value ) {
				update_user_meta( $user_id, $meta_key, sanitize_text_field( $meta_value ) );
			}
		}
		update_user_meta( $user_id, '_erp7sync_created_by_import', 'yes' );

		$logger->info( sprintf( erp7sync_log_text( 'Order import: created customer #%d for %s' ), $user_id, $email ), 'order-import' );

		return (int) $user_id;
	}
}
