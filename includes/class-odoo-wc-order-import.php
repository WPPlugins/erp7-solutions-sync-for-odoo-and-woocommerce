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
	public function create_order_from_order_for_wc( $odoo_order_id, $order, $logger ) {
		try {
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
				$logger->info( sprintf( 'Order import (order_for_wc): Odoo order %d already exists as WC order %d, skipping', $odoo_order_id, $existing_id ), 'order-import' );
				return array(
					'skipped'     => true,
					'wc_order_id' => $existing_id,
					'reason'      => 'already_exists',
				);
			}

			$wc_order = wc_create_order();
			if ( is_wp_error( $wc_order ) || ! $wc_order || ! is_a( $wc_order, 'WC_Order' ) ) {
				return new WP_Error( 'order_creation_failed', __( 'Failed to create WooCommerce order', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			}

			$billing  = isset( $order['billing'] ) && is_array( $order['billing'] ) ? $order['billing'] : array();
			$shipping = isset( $order['shipping'] ) && is_array( $order['shipping'] ) ? $order['shipping'] : array();
			$customer_data = isset( $order['customer'] ) && is_array( $order['customer'] ) ? $order['customer'] : array();

			// Customer: attach existing WP user by email only; otherwise keep as guest (customer_id = 0).
			if ( ! empty( $billing['email'] ) && is_email( $billing['email'] ) ) {
				$user = get_user_by( 'email', $billing['email'] );
				if ( $user ) {
					$wc_order->set_customer_id( $user->ID );
				} else {
					$wc_order->set_customer_id( 0 );
					$logger->info( sprintf( 'Order import: no WP user for %s; creating guest order', sanitize_email( $billing['email'] ) ), 'order-import' );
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
			foreach ( $line_items as $line ) {
				if ( ! is_array( $line ) ) {
					continue;
				}
				$product = $this->get_product_for_line( $line );
				if ( ! $product ) {
					$product = $this->create_product_from_line( $line, $logger, $odoo_order_id );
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
						$item->set_subtotal_tax( 0 );
						$item->set_total_tax( 0 );
						$this->apply_odoo_meta_to_order_line_item( $item, $line, $odoo_order_id );
						$item->save();
						$items_added++;

						// Keep catalog price aligned when order import brought a different unit price.
						if ( $price > 0 && abs( (float) $product->get_regular_price() - $price ) > 0.001 ) {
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
				erp7sync_update_order_meta( $wc_order, '_erp7sync_synced', 'yes' );
				erp7sync_update_order_meta( $wc_order, '_erp7sync_synced_date', current_time( 'mysql' ) );
				erp7sync_update_order_meta( $wc_order, '_erp7sync_imported', 'yes' );
			} else {
				$wc_order->update_meta_data( '_erp7sync_order_id', $odoo_order_id );
				$wc_order->update_meta_data( '_erp7sync_synced', 'yes' );
				$wc_order->update_meta_data( '_erp7sync_synced_date', current_time( 'mysql' ) );
				$wc_order->update_meta_data( '_erp7sync_imported', 'yes' );
				$wc_order->save();
			}

			$status = isset( $order['status'] ) ? sanitize_text_field( $order['status'] ) : '';
			if ( $status ) {
				$status = str_replace( 'wc-', '', $status );
				if ( in_array( $status, array( 'pending', 'processing', 'on-hold', 'completed', 'cancelled', 'refunded', 'failed' ), true ) ) {
					$wc_order->update_status( $status, __( 'Order status from Odoo import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
				}
			}

			$logger->success( sprintf( 'Order imported from Odoo: sale order %d → WooCommerce order #%s.', $odoo_order_id, $wc_order_id ), 'order-import' );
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

		// 2. Odoo product ID (meta _erp7sync_variation_id or _erp7sync_product_id) — before wc_get_product( product_id ).
		if ( $meta_odoo_id > 0 ) {
			$args = array(
				'post_type'      => array( 'product', 'product_variation' ),
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_query'     => array(
					'relation' => 'OR',
					array( 'key' => '_erp7sync_variation_id', 'value' => $meta_odoo_id, 'compare' => '=' ),
					array( 'key' => '_odoo_variation_id', 'value' => $meta_odoo_id, 'compare' => '=' ),
					array( 'key' => '_erp7sync_product_id', 'value' => $meta_odoo_id, 'compare' => '=' ),
					array( 'key' => '_odoo_product_id', 'value' => $meta_odoo_id, 'compare' => '=' ),
				),
			);
			$posts = get_posts( $args );
			if ( ! empty( $posts ) ) {
				return wc_get_product( absint( $posts[0] ) );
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
	 * Save Odoo linkage + import flags on a product created or matched during order import.
	 *
	 * @param WC_Product      $product       Product.
	 * @param array           $line          Line item from order_for_wc.
	 * @param int             $odoo_order_id Parent Odoo sale.order id.
	 */
	private function apply_odoo_meta_to_imported_product( $product, $line, $odoo_order_id = 0 ) {
		if ( ! $product || ! is_a( $product, 'WC_Product' ) ) {
			return;
		}
		$odoo_id = isset( $line['odoo_product_id'] ) ? absint( $line['odoo_product_id'] ) : ( isset( $line['product_id'] ) ? absint( $line['product_id'] ) : 0 );
		if ( $odoo_id > 0 ) {
			if ( function_exists( 'erp7sync_update_product_meta' ) ) {
				erp7sync_update_product_meta( $product, '_erp7sync_product_id', $odoo_id );
			} else {
				$product->update_meta_data( '_erp7sync_product_id', $odoo_id );
			}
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
				$this->apply_odoo_meta_to_imported_product( $product, $line, $odoo_order_id );
				return $product;
			}
			return false;
		}

		$price = isset( $line['price'] ) ? floatval( $line['price'] ) : 0;

		$product = new WC_Product_Simple();
		$product->set_name( $title );
		if ( $sku !== '' ) {
			$product->set_sku( $sku );
		}
		$product->set_status( 'publish' );
		$product->set_catalog_visibility( 'visible' );
		$product->set_regular_price( (string) $price );
		$product->set_price( (string) $price );
		$product->save();

		$this->apply_odoo_meta_to_imported_product( $product, $line, $odoo_order_id );

		$logger->info( sprintf( 'Order import: created WC product %d from line (SKU: %s, Odoo ID: %d)', $product->get_id(), $sku, $odoo_id ), 'order-import' );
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
}
