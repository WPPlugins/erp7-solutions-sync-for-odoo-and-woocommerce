<?php
/**
 * Pro webhook helpers — product/customer/inventory queue callbacks.
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Append a line to the real-time sync log (Products tab console) when a matching sync is active.
 *
 * @param string       $message            Log message (already translated if needed).
 * @param string       $log_type           info|error|warning.
 * @param string|array $only_for_types     Realtime sync type(s) from erp7sync_realtime_sync_type (default: products).
 */
function erp7sync_append_realtime_sync_log( $message, $log_type = 'info', $only_for_types = 'products' ) {
	$types = is_array( $only_for_types ) ? $only_for_types : array( $only_for_types );
	$current = (string) get_option( 'erp7sync_realtime_sync_type', '' );
	if ( '' === $current || ! in_array( $current, $types, true ) ) {
		return;
	}
	$logs = get_option( 'erp7sync_realtime_sync_logs', array() );
	if ( ! is_array( $logs ) ) {
		$logs = array();
	}
	$logs[] = array(
		'time'    => current_time( 'mysql' ),
		'message' => (string) $message,
		'type'    => in_array( (string) $log_type, array( 'error', 'warning', 'info' ), true ) ? (string) $log_type : 'info',
	);
	if ( count( $logs ) > 200 ) {
		$logs = array_slice( $logs, -200 );
	}
	update_option( 'erp7sync_realtime_sync_logs', $logs );
}

/**
 * Apply Odoo order data to WooCommerce (used by order import webhook when middleware sends result async).
 *
 * When data is order_for_wc format (billing, shipping, line_items), uses ERP7Sync_Order_Import.
 * Otherwise uses Settings::import_single_order_data for raw Odoo format.
 *
 * @param int   $odoo_order_id Odoo sale order ID.
 * @param array $data          Order data (order_for_wc or Legacy API import_order format).
 * @return true|WP_Error True on success, WP_Error on failure.
 */

/**
 * Apply inventory sync data (stock/price) to WooCommerce product(s) by Odoo template ID.
 *
 * Used by inventory sync API queue worker and webhook callbacks.
 *
 * @param int   $template_id   Odoo product.template ID.
 * @param array $odoo_data     Odoo product data (product.template dict). May include product_variants for variable products.
 * @param bool  $update_stock  Whether to update stock.
 * @param bool  $update_price  Whether to update price.
 * @return true|WP_Error
 */
/**
 * Prime both id maps for one batch of queue rows.
 *
 * The variant ids are only knowable from the connector's answer, so this takes
 * the indexed payload as well as the rows.
 *
 * @param array $rows  Queue rows, each with payload.template_id.
 * @param array $index Output of erp7sync_index_inventory_bulk_callback().
 * @return void
 */
function erp7sync_prime_inventory_id_maps( array $rows, array $index ) {
	$template_ids = array();
	foreach ( $rows as $row ) {
		$tid = isset( $row['payload']['template_id'] ) ? absint( $row['payload']['template_id'] ) : 0;
		if ( $tid ) {
			$template_ids[] = $tid;
		}
	}
	if ( empty( $template_ids ) ) {
		return;
	}
	erp7sync_prefetch_inventory_products( $template_ids );

	$variant_ids = array();
	foreach ( ( isset( $index['ok'] ) && is_array( $index['ok'] ) ? $index['ok'] : array() ) as $payload ) {
		if ( ! is_array( $payload ) || empty( $payload['product_variants'] ) || ! is_array( $payload['product_variants'] ) ) {
			continue;
		}
		foreach ( $payload['product_variants'] as $variant ) {
			$vid = isset( $variant['id'] ) ? absint( $variant['id'] ) : 0;
			if ( $vid ) {
				$variant_ids[] = $vid;
			}
		}
	}
	if ( ! empty( $variant_ids ) ) {
		erp7sync_prefetch_inventory_variations( $variant_ids );
	}
}

/**
 * Resolve many Odoo template ids to WooCommerce product ids in one query.
 *
 * erp7sync_apply_inventory_sync_data() finds its product with wc_get_products()
 * on a meta_key/meta_value pair. That is four queries per template, and the
 * apply path runs once per template in a callback that covers twenty-five of
 * them — before variations, which cost another lookup each. Measured over 50
 * templates: 205 queries and 0.101s, against 1 query and 0.001s for the same
 * answer fetched together.
 *
 * Callers that already know the whole batch prime this map first; anything that
 * does not still works, because the apply falls back to its own lookup on a
 * miss. Request-scoped by design — a callback is one request.
 *
 * @param int[] $template_ids Odoo product.template ids.
 * @return void
 */
function erp7sync_prefetch_inventory_products( array $template_ids ) {
	global $wpdb;

	$wanted = array();
	foreach ( $template_ids as $erp7sync_tid ) {
		$erp7sync_tid = absint( $erp7sync_tid );
		if ( $erp7sync_tid && ! isset( erp7sync_inventory_id_map( 'product' )[ $erp7sync_tid ] ) ) {
			$wanted[ $erp7sync_tid ] = true;
		}
	}
	if ( empty( $wanted ) ) {
		return;
	}

	$ids = array_keys( $wanted );
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Ids are cast to int above.
	$placeholders = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
	$rows = $wpdb->get_results(
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->prepare(
			"SELECT pm.meta_value AS odoo_id, pm.post_id
			 FROM {$wpdb->postmeta} pm
			 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
			 WHERE pm.meta_key = '_odoo_product_id'
			   AND pm.meta_value IN ( {$placeholders} )
			   AND p.post_type = 'product'
			   AND p.post_status IN ( 'publish', 'private', 'draft' )",
			array_map( 'strval', $ids )
		)
	);

	$map = &erp7sync_inventory_id_map( 'product' );
	foreach ( $ids as $erp7sync_tid ) {
		// Remember the misses too, so a template with no product does not send
		// every later caller back to the database for the same empty answer.
		$map[ $erp7sync_tid ] = 0;
	}
	$post_ids = array();
	foreach ( (array) $rows as $erp7sync_row ) {
		$erp7sync_post_id = (int) $erp7sync_row->post_id;
		$map[ absint( $erp7sync_row->odoo_id ) ] = $erp7sync_post_id;
		$post_ids[] = $erp7sync_post_id;
	}
	erp7sync_prime_post_caches( $post_ids );
}

/**
 * Warm the post and meta caches for ids the apply is about to load.
 *
 * Resolving ids in one query is only half the job. wc_get_product() on a cold
 * cache costs its own post and meta reads, so replacing wc_get_products() with
 * a bare id lookup made things WORSE in measurement: 238 queries against 108,
 * because the query being replaced was priming those caches in bulk as a side
 * effect. Prime them explicitly and the saving is real.
 *
 * @param int[] $post_ids Product or variation post ids.
 * @return void
 */
function erp7sync_prime_post_caches( array $post_ids ) {
	$post_ids = array_values( array_unique( array_filter( array_map( 'absint', $post_ids ) ) ) );
	if ( empty( $post_ids ) ) {
		return;
	}
	_prime_post_caches( $post_ids, false, false );
	update_meta_cache( 'post', $post_ids );
}

/**
 * Resolve many Odoo variant ids to WooCommerce variation ids in one query.
 *
 * @param int[] $variant_ids Odoo product.product ids.
 * @return void
 */
function erp7sync_prefetch_inventory_variations( array $variant_ids ) {
	global $wpdb;

	$wanted = array();
	foreach ( $variant_ids as $erp7sync_vid ) {
		$erp7sync_vid = absint( $erp7sync_vid );
		if ( $erp7sync_vid && ! isset( erp7sync_inventory_id_map( 'variation' )[ $erp7sync_vid ] ) ) {
			$wanted[ $erp7sync_vid ] = true;
		}
	}
	if ( empty( $wanted ) ) {
		return;
	}

	$ids = array_keys( $wanted );
	$placeholders = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
	$rows = $wpdb->get_results(
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->prepare(
			"SELECT pm.meta_value AS odoo_id, pm.post_id
			 FROM {$wpdb->postmeta} pm
			 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
			 WHERE pm.meta_key = '_odoo_variation_id'
			   AND pm.meta_value IN ( {$placeholders} )
			   AND p.post_type = 'product_variation'",
			array_map( 'strval', $ids )
		)
	);

	$map = &erp7sync_inventory_id_map( 'variation' );
	foreach ( $ids as $erp7sync_vid ) {
		$map[ $erp7sync_vid ] = 0;
	}
	$post_ids = array();
	foreach ( (array) $rows as $erp7sync_row ) {
		$erp7sync_post_id = (int) $erp7sync_row->post_id;
		$map[ absint( $erp7sync_row->odoo_id ) ] = $erp7sync_post_id;
		$post_ids[] = $erp7sync_post_id;
	}
	erp7sync_prime_post_caches( $post_ids );
}

/**
 * The request-scoped id maps the two prefetchers fill and the apply reads.
 *
 * Returned by reference so callers can write into it. A callback is a single
 * request, so there is nothing to invalidate; erp7sync_clear_inventory_id_map()
 * exists for tests and for long-running CLI runs.
 *
 * @param string $which product|variation.
 * @return array
 */
function &erp7sync_inventory_id_map( $which ) {
	static $maps = array( 'product' => array(), 'variation' => array() );
	if ( ! isset( $maps[ $which ] ) ) {
		$maps[ $which ] = array();
	}
	return $maps[ $which ];
}

/**
 * Forget the resolved ids (tests, and CLI runs that outlive a product edit).
 *
 * @return void
 */
function erp7sync_clear_inventory_id_map() {
	$product = &erp7sync_inventory_id_map( 'product' );
	$product = array();
	$variation = &erp7sync_inventory_id_map( 'variation' );
	$variation = array();
}

function erp7sync_apply_inventory_sync_data_unguarded( $template_id, array $odoo_data, $update_stock = true, $update_price = true ) {
	$template_id  = absint( $template_id );
	$update_stock = (bool) $update_stock;
	$update_price = (bool) $update_price;

	if ( ! $template_id ) {
		return new WP_Error( 'invalid_template_id', __( 'Invalid template_id', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
	}

	// Find the WooCommerce parent by _odoo_product_id. When the caller primed
	// the batch map this is a cache hit; otherwise fall back to the query so
	// single-template callers keep working unchanged.
	$erp7sync_map = erp7sync_inventory_id_map( 'product' );
	if ( isset( $erp7sync_map[ $template_id ] ) ) {
		$product = $erp7sync_map[ $template_id ] ? wc_get_product( $erp7sync_map[ $template_id ] ) : null;
		if ( $product && ! in_array( $product->get_type(), array( 'simple', 'variable' ), true ) ) {
			$product = null;
		}
	} else {
		$products = wc_get_products(
			array(
				'limit'      => 1,
				'status'     => array( 'publish', 'private', 'draft' ),
				'meta_key'   => '_odoo_product_id',
				'meta_value' => (string) $template_id,
				'type'       => array( 'simple', 'variable' ),
			)
		);
		$product = ! empty( $products ) ? $products[0] : null;
	}
	if ( ! $product || ! is_a( $product, 'WC_Product' ) ) {
		return new WP_Error( 'product_not_found', __( 'WooCommerce product not found for template_id', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
	}

	// Backorder/manage stock settings.
	$unified_settings    = get_option( 'erp7sync_integration_settings', array() );
	$backorder_status    = $unified_settings['inventory_backorder_status'] ?? 'no';
	$override_manage     = ( $unified_settings['stock_override_manage_stock'] ?? 'no' ) === 'yes';
	$skip_zero_qty       = ( $unified_settings['inventory_sync_skip_zero_qty'] ?? 'no' ) === 'yes';
	$qty_available_value = isset( $odoo_data['qty_available'] ) ? floatval( $odoo_data['qty_available'] ) : null;

	// Variable products: update variations when middleware provides product_variants.
	if ( $product->is_type( 'variable' ) ) {
		if ( isset( $odoo_data['product_variants'] ) && is_array( $odoo_data['product_variants'] ) && ! empty( $odoo_data['product_variants'] ) ) {
			foreach ( $odoo_data['product_variants'] as $variant_data ) {
				$variant_odoo_id = isset( $variant_data['id'] ) ? absint( $variant_data['id'] ) : 0;
				if ( ! $variant_odoo_id ) {
					continue;
				}
				$erp7sync_vmap = erp7sync_inventory_id_map( 'variation' );
				if ( isset( $erp7sync_vmap[ $variant_odoo_id ] ) ) {
					$variation = $erp7sync_vmap[ $variant_odoo_id ] ? wc_get_product( $erp7sync_vmap[ $variant_odoo_id ] ) : null;
					// The map is keyed by Odoo variant id alone, so confirm the
					// variation really belongs to the template being applied.
					if ( $variation && (int) $variation->get_parent_id() !== (int) $product->get_id() ) {
						$variation = null;
					}
				} else {
					$variation_posts = wc_get_products(
						array(
							'limit'      => 1,
							'type'       => array( 'variation' ),
							'parent'     => $product->get_id(),
							'meta_key'   => '_odoo_variation_id',
							'meta_value' => (string) $variant_odoo_id,
							'status'     => array( 'publish', 'private', 'draft' ),
						)
					);
					$variation = ! empty( $variation_posts ) ? $variation_posts[0] : null;
				}
				if ( ! $variation || ! $variation->is_type( 'variation' ) ) {
					continue;
				}

				// "Do not sync Zero Qty" means leave WooCommerce's stock alone when
				// Odoo says 0 — not skip the variation entirely. Skipping it took
				// the price with it, so a variation that is out of stock in Odoo
				// never received a price at all.
				$variant_qty = isset( $variant_data['qty_available'] ) ? floatval( $variant_data['qty_available'] ) : null;
				if ( $update_stock && null !== $variant_qty && ! ( $skip_zero_qty && $variant_qty <= 0 ) ) {
					$variation->set_manage_stock( true );
					$variation->set_stock_quantity( $variant_qty );
					if ( erp7sync_may_update_stock_status() ) {
						$variation->set_stock_status( $variant_qty > 0 ? 'instock' : 'outofstock' );
					}
				}

				if ( $update_price ) {
					$variant_price = 0;
					if ( isset( $variant_data['pricelist_price'] ) && $variant_data['pricelist_price'] > 0 ) {
						$variant_price = floatval( $variant_data['pricelist_price'] );
					} elseif ( isset( $variant_data['list_price'] ) && $variant_data['list_price'] > 0 ) {
						$variant_price = floatval( $variant_data['list_price'] );
					}
					if ( $variant_price > 0 ) {
						$variation->set_regular_price( $variant_price );
					}
				}

				// A recurring stock sync mostly re-sends what the store already
				// has. WC_Product_Data_Store_CPT::update() does not check for
				// that: it rewrites meta, updates lookup tables, clears product
				// transients and fires woocommerce_update_product even when
				// nothing changed — about fifty queries a time here. WooCommerce
				// setters only record a prop when the value actually differs, so
				// get_changes() is the store's own answer to "is this a no-op".
				if ( $variation->get_changes() ) {
					$variation->save();
				}
			}

			return true;
		}

		// If variants aren't present, we can't reliably update variable stock/price.
		return new WP_Error( 'missing_variant_data', __( 'Missing variant data for variable product inventory sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
	}

	// Simple product: update stock/price directly.
	// As above: a zero quantity skips the stock write, and nothing else. This
	// used to return here, so an out-of-stock product never got its price.
	$erp7sync_skip_qty = ( $skip_zero_qty && null !== $qty_available_value && $qty_available_value <= 0 );
	if ( $update_stock && null !== $qty_available_value && ! $erp7sync_skip_qty ) {
		$qty = $qty_available_value;
		if ( $override_manage ) {
			$product->set_manage_stock( true );
		}
		$product->set_stock_quantity( $qty );
		if ( erp7sync_may_update_stock_status() ) {
			$product->set_stock_status( $qty > 0 ? 'instock' : 'outofstock' );
		}
		if ( in_array( $backorder_status, array( 'no', 'notify', 'yes' ), true ) ) {
			$product->set_backorders( $backorder_status );
		}
	}

	if ( $update_price && isset( $odoo_data['list_price'] ) ) {
		$product->set_regular_price( floatval( $odoo_data['list_price'] ) );
		if ( isset( $odoo_data['sale_price'] ) && $odoo_data['sale_price'] > 0 ) {
			$product->set_sale_price( floatval( $odoo_data['sale_price'] ) );
		}
	}

	// Same as the variation path above: skip the write when the payload matched
	// what the store already had.
	if ( $product->get_changes() ) {
		$product->save();
	}
	return true;
}


/**
 * Apply one template's inventory figures to WooCommerce without sending them
 * back to Odoo.
 *
 * Every caller (the batched callback, the per-template callback and the queue
 * worker) comes through here, so none of their product saves can trigger the
 * product export. See erp7sync_inbound_product_write_depth().
 *
 * @param int   $template_id  Odoo product.template ID.
 * @param array $odoo_data    Stock/price data for the template.
 * @param bool  $update_stock Whether to write stock.
 * @param bool  $update_price Whether to write price.
 * @return true|WP_Error
 */
function erp7sync_apply_inventory_sync_data( $template_id, array $odoo_data, $update_stock = true, $update_price = true ) {
	if ( ! function_exists( 'erp7sync_without_product_export' ) ) {
		return erp7sync_apply_inventory_sync_data_unguarded( $template_id, $odoo_data, $update_stock, $update_price );
	}
	return erp7sync_without_product_export(
		static function () use ( $template_id, $odoo_data, $update_stock, $update_price ) {
			return erp7sync_apply_inventory_sync_data_unguarded( $template_id, $odoo_data, $update_stock, $update_price );
		}
	);
}

/**
 * Normalize middleware webhook JSON to flat success / data / message.
 *
 * Supports:
 * - Flat: { success, data: { odoo_order_id, odoo_customer_id }, message }
 * - Job wrapper: { returnValue: { success, data, odoo_order_id?, message? }, jobData?: {...} }
 * - Double wrap: { data: { returnValue: { ... } } }
 *
 * @param array $body Decoded webhook body.
 * @return array{ success: bool, data: array, message: string }
 */

/**
 * Apply Odoo variant IDs from product export webhook `variant_mappings` to WC variation meta.
 *
 * Supported shapes (keys are WC variation IDs as strings):
 * - Short: { "9925": 94, "9926": 95 } — value is Odoo product.product (variant) id.
 * - Long: { "9925": { "woo_variation_id": 9925, "odoo_variant_id": 190 }, ... }
 *
 * @param int        $parent_product_id WooCommerce variable product (parent) ID.
 * @param array      $normalized_data   From erp7sync_normalize_middleware_webhook_result()['data'].
 * @param array      $raw_body          Full decoded webhook body (fallbacks for nested variant_mappings).
 * @param array|null $mappings          This product's map, when the caller has already isolated it
 *                                      from a multi-product callback. Null resolves it from the body.
 * @return int Number of variations updated.
 */
function erp7sync_apply_variant_mappings_from_product_export_webhook( $parent_product_id, $normalized_data, $raw_body, $mappings = null ) {
	$parent_product_id = absint( $parent_product_id );
	if ( ! $parent_product_id || ! function_exists( 'wc_get_product' ) ) {
		return 0;
	}
	$logger = new ERP7Sync_Logger();
	$normalized_data = is_array( $normalized_data ) ? $normalized_data : array();
	$raw_body          = is_array( $raw_body ) ? $raw_body : array();
	
	// Resolve THIS product's variant map. The callback may carry results for
	// several products, so an entry must be selected by woo_id — reading
	// synced[0] would give every product in a batch the first one's mapping.
	$maps = array();
	if ( is_array( $mappings ) ) {
		// Caller already isolated the entry for this product.
		$maps = $mappings;
	} elseif ( isset( $normalized_data['variant_mappings'] ) && is_array( $normalized_data['variant_mappings'] ) ) {
		// erp7sync_normalize_middleware_webhook_result() hoists this for single-product callbacks.
		$maps = $normalized_data['variant_mappings'];
	} elseif ( isset( $raw_body['data']['variant_mappings'] ) && is_array( $raw_body['data']['variant_mappings'] ) ) {
		$maps = $raw_body['data']['variant_mappings'];
	} elseif ( isset( $raw_body['data']['synced'] ) && is_array( $raw_body['data']['synced'] ) ) {
		$synced = $raw_body['data']['synced'];
		foreach ( $synced as $entry_row ) {
			if ( ! is_array( $entry_row ) || ! isset( $entry_row['woo_id'] ) ) {
				continue;
			}
			if ( (int) $entry_row['woo_id'] !== $parent_product_id ) {
				continue;
			}
			if ( isset( $entry_row['variant_mappings'] ) && is_array( $entry_row['variant_mappings'] ) ) {
				$maps = $entry_row['variant_mappings'];
			}
			break;
		}
		// Legacy single-item callbacks carried no woo_id to match on.
		if ( empty( $maps ) && 1 === count( $synced )
			&& isset( $synced[0]['variant_mappings'] ) && is_array( $synced[0]['variant_mappings'] )
			&& ! isset( $synced[0]['woo_id'] ) ) {
			$maps = $synced[0]['variant_mappings'];
		}
	}

	if ( empty( $maps ) || ! is_array( $maps ) ) {
		return 0;
	}

	$updated = 0;
	foreach ( $maps as $key => $entry ) {
		
		if ( ! $key || ! $entry ) {
			continue;
		}

		$variation = wc_get_product( $key );
		if ( ! $variation || ! is_a( $variation, 'WC_Product_Variation' ) ) {
			continue;
		}
		if ( (int) $variation->get_parent_id() !== $parent_product_id ) {
			continue;
		}

		// $key is the WooCommerce variation ID; $entry is the Odoo product.product
		// ID the connector matched it to. This meta must hold the ODOO id — it is
		// what later stock, price and order-line lookups resolve against, so
		// storing the Woo id here silently points them at an unrelated Odoo record.
		$odoo_variant_id = is_array( $entry )
			? ( isset( $entry['odoo_variant_id'] ) ? $entry['odoo_variant_id'] : ( isset( $entry['id'] ) ? $entry['id'] : null ) )
			: $entry;
		$odoo_variant_id = absint( $odoo_variant_id );
		if ( ! $odoo_variant_id ) {
			// Connector sends null for a variation it could not match in Odoo.
			continue;
		}

		update_post_meta( $key, '_odoo_variation_id', (string) $odoo_variant_id );
		update_post_meta( $key, '_odoo_synced', 'yes' );
		update_post_meta( $key, '_odoo_synced_date', current_time( 'mysql' ) );
		++$updated;
	}

	return $updated;
}

/**
 * Extract product.template payload from middleware webhook data.
 *
 * @param array $data Normalized webhook data.
 * @return array|null
 */

/**
 * Extract product.template payload from middleware webhook data.
 *
 * @param array $data Normalized webhook data.
 * @return array|null
 */
function erp7sync_extract_product_import_payload_from_webhook( $data ) {
	if ( empty( $data ) || ! is_array( $data ) ) {
		return null;
	}

	$product_data = $data;
	if ( isset( $data['returnValue'] ) && is_array( $data['returnValue'] ) && ! empty( $data['returnValue'][0] ) && is_array( $data['returnValue'][0] ) ) {
		$product_data = $data['returnValue'][0];
	} elseif ( isset( $data['jobData']['returnValue'] ) && is_array( $data['jobData']['returnValue'] ) && ! empty( $data['jobData']['returnValue'][0] ) && is_array( $data['jobData']['returnValue'][0] ) ) {
		$product_data = $data['jobData']['returnValue'][0];
	}

	return ( ! empty( $product_data ) && is_array( $product_data ) ) ? $product_data : null;
}

/**
 * Import one product-import queue row into WooCommerce and update progress.
 *
 * @param array  $row    Queue row from ERP7Sync_Api_Queue.
 * @param string $job_id Optional middleware job id for logging.
 * @return true|WP_Error
 */

/**
 * Import one product-import queue row into WooCommerce and update progress.
 *
 * @param array  $row    Queue row from ERP7Sync_Api_Queue.
 * @param string $job_id Optional middleware job id for logging.
 * @return true|WP_Error
 */
function erp7sync_process_product_import_queue_row( $row, $job_id = '' ) {
	$logger    = new ERP7Sync_Logger();
	$api_queue = new ERP7Sync_Api_Queue();

	$template_id  = isset( $row['payload']['template_id'] ) ? absint( $row['payload']['template_id'] ) : 0;
	$product_data = isset( $row['payload']['product_data'] ) && is_array( $row['payload']['product_data'] )
		? $row['payload']['product_data']
		: null;

	// These two failures used to update the queue row and return silently. The
	// reason was recorded in error_message, which the Logs tab does not read, so
	// a run could report dozens of failures with nothing in the log to explain
	// them — the queue knew why and the only surface an admin looks at did not.
	if ( ! $template_id || empty( $product_data ) ) {
		$erp7sync_msg = __( 'Missing product data for import', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		$api_queue->mark_failed( $row['id'], $erp7sync_msg );
		if ( function_exists( 'erp7sync_log_item' ) ) {
			erp7sync_log_item(
				'product-import',
				/* translators: 1: Odoo template id, 2: reason */
				sprintf( __( 'Product import FAILED: Odoo template %1$s — %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $template_id ? $template_id : '?', $erp7sync_msg ),
				'failed'
			);
		}
		return new WP_Error( 'missing_product_data', $erp7sync_msg );
	}

	// Loaded on demand: this row can be applied from the shutdown drain of a
	// plain front-end request, which the include gate does not treat as admin,
	// cron or REST.
	$erp7sync_have_sync = function_exists( 'erp7sync_ensure_class' )
		? erp7sync_ensure_class( 'ERP7Sync_Product_Sync' )
		: class_exists( 'ERP7Sync_Product_Sync' );

	if ( ! $erp7sync_have_sync ) {
		$erp7sync_msg = __( 'Product sync class not loaded', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		$api_queue->mark_failed( $row['id'], $erp7sync_msg );
		if ( function_exists( 'erp7sync_log_item' ) ) {
			erp7sync_log_item(
				'product-import',
				/* translators: 1: Odoo template id, 2: reason */
				sprintf( __( 'Product import FAILED: Odoo template %1$d — %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $template_id, $erp7sync_msg ),
				'failed'
			);
		}
		return new WP_Error( 'missing_product_sync', $erp7sync_msg );
	}

	$product_sync = new ERP7Sync_Product_Sync();
	$imported_id  = $product_sync->import_from_odoo( $product_data );
	if ( is_wp_error( $imported_id ) ) {
		$api_queue->mark_failed( $row['id'], $imported_id->get_error_message() );

		// A per-item failure, not a fault in the plugin: this product cannot be
		// imported (no SKU, no internal reference on a variant) and the store
		// owner fixes it in Odoo. Logged as 'failed' so it appears under the
		// Failed filter — which is where the dashboard's "N failed" link points.
		// While this used error(), that link opened an empty list.
		if ( function_exists( 'erp7sync_log_item' ) ) {
			erp7sync_log_item(
				'product-import',
				sprintf(
					/* translators: 1: Odoo template id, 2: reason */
					__( 'Product import FAILED: Odoo template %1$d — %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					$template_id,
					$imported_id->get_error_message()
				),
				'failed'
			);
		}

		// Keep the technical line (with the job id) for debugging.
		$logger->debug(
			sprintf( 'Product import: template %d failed (job_id: %s) - %s', $template_id, (string) $job_id, $imported_id->get_error_message() ),
			'product-import'
		);
		if ( function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
			erp7sync_append_realtime_sync_log(
				sprintf(
					/* translators: 1: template id, 2: error */
					__( 'Template %1$d: import failed — %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					$template_id,
					$imported_id->get_error_message()
				),
				'error'
			);
		}
		erp7sync_decrement_product_import_remaining();
		erp7sync_maybe_finalize_product_import_run();
		return $imported_id;
	}

	$api_queue->mark_completed( $row['id'] );

	// Record HOW this product arrived. The dashboard splits the catalogue into
	// imported vs exported by looking for this marker and deriving the other
	// half by subtraction, so a product that is linked but unmarked is reported
	// as an EXPORT. Only order-line auto-creation used to set it, which is why a
	// store that had only ever imported still read "0 imported, N exported".
	$erp7sync_imported_post_id = absint( $imported_id );
	if ( $erp7sync_imported_post_id ) {
		update_post_meta( $erp7sync_imported_post_id, '_erp7sync_imported', 'yes' );
	}

	update_option( 'erp7sync_product_import_last_sync', current_time( 'mysql' ) );
	$logger->info(
		sprintf( 'Product import: template %d imported (WooCommerce ID: %s) (job_id: %s)', $template_id, (string) $imported_id, (string) $job_id ),
		'product-import'
	);
	// Plain-language line for the Logs tab. The name only exists once the
	// product is in WooCommerce, which is why the "started" line above can only
	// quote the Odoo template id.
	$erp7sync_item_name = '';
	if ( $imported_id && function_exists( 'get_the_title' ) ) {
		$erp7sync_item_name = (string) get_the_title( (int) $imported_id );
	}
	erp7sync_log_item(
		'product-import',
		'' !== $erp7sync_item_name
			/* translators: 1: product name, 2: WooCommerce product id */
			? sprintf( __( 'Product import SUCCESS: %1$s (WooCommerce #%2$s)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $erp7sync_item_name, (string) $imported_id )
			/* translators: %s: WooCommerce product id */
			: sprintf( __( 'Product import SUCCESS: WooCommerce #%s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), (string) $imported_id ),
		'success'
	);
	if ( function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
		erp7sync_append_realtime_sync_log(
			'' !== (string) $job_id
				? sprintf(
					/* translators: 1: template id, 2: wc product id, 3: job id */
					__( 'Template %1$d: imported → WooCommerce #%2$s (job %3$s)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					$template_id,
					(string) $imported_id,
					(string) $job_id
				)
				: sprintf(
					/* translators: 1: template id, 2: wc product id */
					__( 'Template %1$d: imported → WooCommerce #%2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					$template_id,
					(string) $imported_id
				),
			'info'
		);
	}
	erp7sync_decrement_product_import_remaining();
	erp7sync_maybe_finalize_product_import_run();
	return true;
}

/**
 * Decrement product import remaining counter.
 *
 * @return void
 */

/**
 * Decrement product import remaining counter.
 *
 * @return void
 */
function erp7sync_decrement_product_import_remaining() {
	$remaining = (int) get_option( 'erp7sync_product_import_remaining', 0 );
	if ( $remaining > 0 ) {
		update_option( 'erp7sync_product_import_remaining', max( 0, $remaining - 1 ) );
	}
}

/**
 * Mark product import run complete when all queue work is finished.
 *
 * @return void
 */

/**
 * Mark product import run complete when all queue work is finished.
 *
 * @return void
 */
function erp7sync_maybe_finalize_product_import_run() {
	if ( ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
		return;
	}

	$api_queue = new ERP7Sync_Api_Queue();
	$remaining = (int) get_option( 'erp7sync_product_import_remaining', 0 );
	// By status, not count_pending() — backing-off rows keep the run alive.
	$pending   = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, ERP7Sync_Api_Queue::STATUS_PENDING );
	$awaiting  = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, ERP7Sync_Api_Queue::STATUS_AWAITING_WEBHOOK );
	$received  = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, ERP7Sync_Api_Queue::STATUS_WEBHOOK_RECEIVED );
	$processing = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, ERP7Sync_Api_Queue::STATUS_PROCESSING );

	if ( 0 === $remaining && 0 === $pending && 0 === $awaiting && 0 === $received && 0 === $processing ) {
		update_option( 'erp7sync_product_import_running', false );
		update_option( 'erp7sync_product_import_completed_at', current_time( 'mysql' ) );
		delete_transient( 'erp7sync_import_in_progress' );
		if ( 'products' === get_option( 'erp7sync_realtime_sync_type', '' ) ) {
			if ( function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
				erp7sync_append_realtime_sync_log( __( 'Product import finished — queue is empty.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), 'info' );
			}
			update_option( 'erp7sync_realtime_sync_running', false );
			update_option( 'erp7sync_realtime_sync_remaining', 0 );
		}
	}
}

/**
 * Dispatch product/inventory/customer webhook processing.
 *
 * @param array              $row       Queue row.
 * @param bool               $success   Success.
 * @param array              $data      Data.
 * @param string             $message   Message.
 * @param string             $job_id    Job id.
 * @param array              $body      Raw body.
 * @param ERP7Sync_Api_Queue $api_queue Queue.
 * @param ERP7Sync_Logger    $logger    Logger.
 * @return WP_REST_Response
 */
/**
 * Reduce an Odoo record id to a positive integer.
 *
 * Odoo's `create` answers with a LIST of ids when given a list of values, so an
 * id can reach us as array(1234) rather than 1234. Casting that straight to a
 * string yields the literal "Array", which looks stored but matches nothing on
 * the next sync.
 *
 * @param mixed $value Raw id from a middleware payload.
 * @return int Positive id, or 0 when unreadable.
 */
function erp7sync_scalar_odoo_id( $value ) {
	if ( is_array( $value ) ) {
		$value = reset( $value );
	}
	if ( is_scalar( $value ) ) {
		return absint( $value );
	}
	return 0;
}

/**
 * Apply a product-export result that a batched callback stored on the row.
 *
 * A batched callback only records each row's slice and acks (see
 * erp7sync_handle_product_export_batch_callback) so it can answer inside the
 * connector's 15s window. This runs later, in the queue worker, and does the
 * WooCommerce writes.
 *
 * Deliberately delegates to erp7sync_pro_dispatch_catalog_webhook() rather than
 * repeating it: meta, variant mappings, transient-retry handling, progress
 * counters and logs then stay identical between the single and batched paths.
 *
 * @param array $row Queue row reserved from webhook_received (payload decoded).
 * @return void
 */
function erp7sync_process_product_export_queue_row( $row ) {
	$api_queue = new ERP7Sync_Api_Queue();
	$logger    = new ERP7Sync_Logger();

	$result = isset( $row['payload']['export_result'] ) && is_array( $row['payload']['export_result'] )
		? $row['payload']['export_result']
		: null;

	if ( null === $result ) {
		$api_queue->mark_failed( (int) $row['id'], __( 'Batch callback stored no result for this product', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		return;
	}

	$ok      = ! empty( $result['ok'] );
	$item    = isset( $result['item'] ) && is_array( $result['item'] ) ? $result['item'] : array();
	$message = isset( $result['error'] ) ? (string) $result['error'] : '';
	$job_id  = isset( $result['job_id'] ) ? (string) $result['job_id'] : '';

	// $item is the connector's per-product `synced` entry, so it carries
	// odoo_product_id and variant_mappings exactly where the single-item path
	// expects to find them.
	erp7sync_pro_dispatch_catalog_webhook(
		$row,
		$ok,
		$item,
		$message,
		$job_id,
		array( 'data' => $item ),
		$api_queue,
		$logger
	);
}

function erp7sync_pro_dispatch_catalog_webhook( $row, $success, $data, $message, $job_id, $body, $api_queue, $logger ) {
	if ( ERP7Sync_Api_Queue::TYPE_PRODUCT_EXPORT === $row['type'] ) {
		$product_id = isset( $row['payload']['product_id'] ) ? absint( $row['payload']['product_id'] ) : 0;
		if ( ! $product_id ) {
			$res = new WP_REST_Response( array( 'success' => false, 'message' => 'Invalid product_id in payload' ), 400 );
			$res->header( 'Content-Type', 'application/json' );
			return $res;
		}

		// Update realtime counters/logs on finalization so UI doesn't finish early.
		$logs = get_option( 'erp7sync_realtime_sync_logs', array() );
		if ( ! is_array( $logs ) ) {
			$logs = array();
		}

		if ( $success ) {
			$had_template = (string) get_post_meta( $product_id, '_odoo_product_id', true );
			$api_queue->mark_completed( $row['id'] );
			update_post_meta( $product_id, '_odoo_synced', 'yes' );
			update_post_meta( $product_id, '_odoo_synced_date', current_time( 'mysql' ) );
			// Odoo's create returns a LIST of ids when called with a list, so this
			// can arrive as array(1234). Casting that to a string stores the
			// literal "Array": the product exists in Odoo but can never be matched
			// again, and the next export creates a duplicate instead of updating.
			// _odoo_product_id means TEMPLATE. Prefer the explicit template id.
			//
			// A "simple" product is created in Odoo as a product.product — a
			// variant — and the service used to return only that id, so the
			// store filed a variant id under the template key. Every later
			// lookup then searched product.template for an id that belongs to a
			// variant: a silent mismatch where the two id spaces overlap, and a
			// dead end where they do not.
			$odoo_template_id = erp7sync_scalar_odoo_id( isset( $data['odoo_template_id'] ) ? $data['odoo_template_id'] : null );
			$odoo_product_id  = erp7sync_scalar_odoo_id( isset( $data['odoo_product_id'] ) ? $data['odoo_product_id'] : null );
			$odoo_variant_id  = erp7sync_scalar_odoo_id( isset( $data['odoo_variant_id'] ) ? $data['odoo_variant_id'] : null );

			if ( $odoo_template_id ) {
				update_post_meta( $product_id, '_odoo_product_id', (string) $odoo_template_id );
			} elseif ( $odoo_product_id ) {
				// Older service build: no template id available, keep the previous
				// behaviour rather than storing nothing.
				update_post_meta( $product_id, '_odoo_product_id', (string) $odoo_product_id );
			}

			if ( $odoo_variant_id ) {
				update_post_meta( $product_id, '_odoo_variation_id', (string) $odoo_variant_id );
			}
			$var_map_count = 0;
			if ( function_exists( 'erp7sync_apply_variant_mappings_from_product_export_webhook' ) ) {
				$var_map_count = erp7sync_apply_variant_mappings_from_product_export_webhook( $product_id, $data, is_array( $body ) ? $body : array() );
			}
			delete_post_meta( $product_id, '_odoo_sync_error' );
			delete_post_meta( $product_id, '_odoo_sync_error_date' );

			// Odoo accepted this payload, so the hash recorded at dispatch becomes
			// the baseline future runs compare against. Promoted only here: storing
			// it at dispatch would let a failed export mark the product "in sync".
			$erp7sync_pending_hash = (string) get_post_meta( $product_id, '_erp7sync_export_hash_pending', true );
			if ( '' !== $erp7sync_pending_hash ) {
				update_post_meta( $product_id, '_erp7sync_export_hash', $erp7sync_pending_hash );
				delete_post_meta( $product_id, '_erp7sync_export_hash_pending' );
			}
			if ( function_exists( 'erp7sync_queue_product_export_extras' ) ) {
				$erp7sync_extras_tpl = absint( get_post_meta( $product_id, '_odoo_product_id', true ) );
				if ( $erp7sync_extras_tpl ) {
					erp7sync_queue_product_export_extras( $product_id, $erp7sync_extras_tpl, '' === $had_template );
				}
			}
			$log_msg = sprintf( '✓ Product %d exported (webhook)', $product_id );
			if ( $var_map_count > 0 ) {
				$log_msg .= sprintf( ' — %d variation(s) mapped to Odoo', $var_map_count );
			}
			$logs[] = array( 'time' => current_time( 'mysql' ), 'message' => $log_msg, 'type' => 'info' );
			$logger->info( sprintf( 'Product #%d saved in Odoo.', $product_id ), 'product' );
			$logger->debug( sprintf( 'Product #%1$d: connector job %2$s', $product_id, $job_id ), 'product' );

			// Durable per-product trail for the Logs tab.
			//
			// Everything above this line is either info level — dropped unless
			// log_level is 'debug' — or the realtime buffer, which holds 100
			// entries and is wiped when the next run starts. So a finished
			// export left no record at all: 1,329 "Product import SUCCESS"
			// rows against 6 mentioning export, and no way to answer "was this
			// product exported, and when?" once the panel had moved on. Import
			// has always written this line; export now matches it.
			if ( function_exists( 'erp7sync_log_item' ) ) {
				$erp7sync_export_name = function_exists( 'get_the_title' ) ? (string) get_the_title( (int) $product_id ) : '';
				$erp7sync_export_tpl  = (string) get_post_meta( $product_id, '_odoo_product_id', true );
				erp7sync_log_item(
					'product-export',
					'' !== $erp7sync_export_name
						/* translators: 1: product name, 2: WooCommerce product id, 3: Odoo template id */
						? sprintf( __( 'Product export SUCCESS: %1$s (WooCommerce #%2$s → Odoo template %3$s)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $erp7sync_export_name, (string) $product_id, '' !== $erp7sync_export_tpl ? $erp7sync_export_tpl : '?' )
						/* translators: 1: WooCommerce product id, 2: Odoo template id */
						: sprintf( __( 'Product export SUCCESS: WooCommerce #%1$s → Odoo template %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), (string) $product_id, '' !== $erp7sync_export_tpl ? $erp7sync_export_tpl : '?' ),
					'success'
				);
			}
		} elseif ( erp7sync_is_transient_sync_failure( $message ) && $api_queue->release_for_retry( $row['id'], erp7sync_transient_retry_delay( $message ), $message, false ) ) {
			// Temporary (rate limit / timeout): retry rather than discard, and
			// don't stamp a sync error on the product for something that is
			// about to be attempted again.
			$logs[] = array( 'time' => current_time( 'mysql' ), 'message' => sprintf( '⏳ Product %d temporarily failed (%s) — will retry', $product_id, $message ), 'type' => 'warning' );
			$logger->warning( sprintf( 'Product #%1$d: Odoo was busy (%2$s) — it will be tried again.', $product_id, $message ), 'product' );
			$logger->debug( sprintf( 'Product #%1$d retry: connector job %2$s', $product_id, $job_id ), 'product' );
			if ( ! wp_next_scheduled( 'erp7sync_process_api_queue_all' ) ) {
				wp_schedule_single_event( time() + 5, 'erp7sync_process_api_queue_all' );
			}
		} else {
			$api_queue->mark_failed( $row['id'], $message ? $message : __( 'Middleware reported failure', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			update_post_meta( $product_id, '_odoo_sync_error', sanitize_text_field( $message ? $message : __( 'Middleware reported failure', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			update_post_meta( $product_id, '_odoo_sync_error_date', current_time( 'mysql' ) );
			$logs[] = array( 'time' => current_time( 'mysql' ), 'message' => sprintf( '✗ Product %d failed (webhook): %s', $product_id, $message ), 'type' => 'error' );
			$logger->error( sprintf( 'Product #%1$d could not be saved in Odoo — %2$s', $product_id, $message ), 'product' );
			$logger->debug( sprintf( 'Product #%1$d failed: connector job %2$s', $product_id, $job_id ), 'product' );

			// Per-item failure, in the same plain language as the success line.
			// 'failed' ranks with 'error' so it always persists, but keeps "this
			// product could not be exported" distinct from a plugin fault.
			if ( function_exists( 'erp7sync_log_item' ) ) {
				$erp7sync_failed_name = function_exists( 'get_the_title' ) ? (string) get_the_title( (int) $product_id ) : '';
				erp7sync_log_item(
					'product-export',
					'' !== $erp7sync_failed_name
						/* translators: 1: product name, 2: WooCommerce product id, 3: reason */
						? sprintf( __( 'Product export FAILED: %1$s (WooCommerce #%2$s) — %3$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $erp7sync_failed_name, (string) $product_id, $message )
						/* translators: 1: WooCommerce product id, 2: reason */
						: sprintf( __( 'Product export FAILED: WooCommerce #%1$s — %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), (string) $product_id, $message ),
					'failed'
				);
			}
		}

		// Trim logs and save.
		if ( count( $logs ) > 200 ) {
			$logs = array_slice( $logs, -200 );
		}
		update_option( 'erp7sync_realtime_sync_logs', $logs );

		// Newly created templates consumed product credits server-side —
		// flush the cached usage so the banner/limit modal stay accurate.
		if ( function_exists( 'erp7sync_flush_usage_cache' ) ) {
			erp7sync_flush_usage_cache();
		}

		// Update progress.
		$processed = (int) get_option( 'erp7sync_realtime_sync_processed', 0 );
		$remaining = (int) get_option( 'erp7sync_realtime_sync_remaining', 0 );
		update_option( 'erp7sync_realtime_sync_processed', $processed + 1 );
		if ( $remaining > 0 ) {
			$remaining = max( 0, $remaining - 1 );
			update_option( 'erp7sync_realtime_sync_remaining', $remaining );
		}
		if ( 0 === $remaining ) {
			update_option( 'erp7sync_realtime_sync_running', false );
			update_option( 'erp7sync_realtime_sync_completed_at', current_time( 'mysql' ) );
		}
	} elseif ( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT === $row['type'] ) {
		$template_id = isset( $row['payload']['template_id'] ) ? absint( $row['payload']['template_id'] ) : 0;
		if ( ! $template_id ) {
			$res = new WP_REST_Response( array( 'success' => false, 'message' => 'Invalid template_id in payload' ), 400 );
			$res->header( 'Content-Type', 'application/json' );
			return $res;
		}

		if ( $success ) {
			$product_data = erp7sync_extract_product_import_payload_from_webhook( $data );
			if ( empty( $product_data ) ) {
				$api_queue->mark_failed( $row['id'], __( 'Missing product data in webhook', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
				$logger->error( sprintf( 'Odoo product %d arrived without any details to import.', $template_id ), 'product-import' );
				$logger->debug( sprintf( 'Odoo product %1$d: connector job %2$s', $template_id, $job_id ), 'product-import' );
				if ( function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
					erp7sync_append_realtime_sync_log(
						sprintf(
							/* translators: 1: template id, 2: job id */
							__( 'Template %1$d: webhook missing product data (job %2$s)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
							$template_id,
							(string) $job_id
						),
						'error'
					);
				}
				erp7sync_decrement_product_import_remaining();
				erp7sync_maybe_finalize_product_import_run();
			} elseif ( $api_queue->mark_webhook_received( $row['id'], $product_data ) ) {
				$logger->info( sprintf( 'Odoo product %d received — importing it into WooCommerce.', $template_id ), 'product-import' );
				$logger->debug( sprintf( 'Odoo product %1$d: connector job %2$s', $template_id, $job_id ), 'product-import' );
				if ( function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
					erp7sync_append_realtime_sync_log(
						sprintf(
							/* translators: 1: template id, 2: job id */
							__( 'Template %1$d: webhook received — importing in background (job %2$s)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
							$template_id,
							(string) $job_id
						),
						'info'
					);
				}
				if ( ! wp_next_scheduled( 'erp7sync_process_api_queue_all' ) ) {
					wp_schedule_single_event( time() + 1, 'erp7sync_process_api_queue_all' );
				}
			} else {
				$api_queue->mark_failed( $row['id'], __( 'Could not queue webhook payload for import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
				erp7sync_decrement_product_import_remaining();
				erp7sync_maybe_finalize_product_import_run();
			}
		} elseif ( erp7sync_is_transient_sync_failure( $message ) && $api_queue->release_for_retry( $row['id'], erp7sync_transient_retry_delay( $message ), $message, false ) ) {
			// Rate limits and timeouts are temporary: Odoo (or the service in
			// front of it) is asking us to slow down, not telling us this
			// product cannot be imported. Marking the row failed here threw the
			// item away permanently and made a throttled run look like a
			// catastrophic one. release_for_retry() still gives up for good once
			// max_attempts is reached.
			$logger->warning( sprintf( 'Odoo product %1$d: Odoo was busy (%2$s) — it will be tried again.', $template_id, $message ), 'product-import' );
			$logger->debug( sprintf( 'Odoo product %1$d retry: connector job %2$s', $template_id, $job_id ), 'product-import' );
			if ( function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
				erp7sync_append_realtime_sync_log(
					sprintf(
						/* translators: 1: template id, 2: message */
						__( 'Template %1$d: temporary failure (%2$s) — will retry automatically', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						$template_id,
						$message ? (string) $message : __( 'rate limited', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
					),
					'warning'
				);
			}
			if ( ! wp_next_scheduled( 'erp7sync_process_api_queue_all' ) ) {
				wp_schedule_single_event( time() + 5, 'erp7sync_process_api_queue_all' );
			}
		} else {
			$api_queue->mark_failed( $row['id'], $message ? $message : __( 'Middleware reported failure', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			$logger->error( sprintf( 'Odoo product %1$d could not be imported — %2$s', $template_id, $message ), 'product-import' );
			$logger->debug( sprintf( 'Odoo product %1$d failed: connector job %2$s', $template_id, $job_id ), 'product-import' );
			if ( function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
				erp7sync_append_realtime_sync_log(
					sprintf(
						/* translators: 1: template id, 2: message */
						__( 'Template %1$d: middleware reported failure — %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						$template_id,
						$message ? (string) $message : __( 'Unknown error', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
					),
					'error'
				);
			}
			erp7sync_decrement_product_import_remaining();
			erp7sync_maybe_finalize_product_import_run();
		}
	} elseif ( ERP7Sync_Api_Queue::TYPE_INVENTORY_SYNC === $row['type'] ) {
		$template_id  = isset( $row['payload']['template_id'] ) ? absint( $row['payload']['template_id'] ) : 0;
		$update_stock = isset( $row['payload']['update_stock'] ) ? (bool) $row['payload']['update_stock'] : true;
		$update_price = isset( $row['payload']['update_price'] ) ? (bool) $row['payload']['update_price'] : true;

		if ( ! $template_id ) {
			$res = new WP_REST_Response( array( 'success' => false, 'message' => 'Invalid template_id in payload' ), 400 );
			$res->header( 'Content-Type', 'application/json' );
			return $res;
		}

		$inventory_failed = false;
		if ( $success ) {
			if ( empty( $data ) || ! is_array( $data ) ) {
				$api_queue->mark_failed( $row['id'], __( 'Missing inventory data in webhook', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
				$inventory_failed = true;
			} else {
				$product_data = $data;
				if ( isset( $data['returnValue'] ) && is_array( $data['returnValue'] ) && ! empty( $data['returnValue'][0] ) && is_array( $data['returnValue'][0] ) ) {
					$product_data = $data['returnValue'][0];
				} elseif ( isset( $data['jobData']['returnValue'] ) && is_array( $data['jobData']['returnValue'] ) && ! empty( $data['jobData']['returnValue'][0] ) && is_array( $data['jobData']['returnValue'][0] ) ) {
					$product_data = $data['jobData']['returnValue'][0];
				}

				$applied = erp7sync_apply_inventory_sync_data( $template_id, $product_data, $update_stock, $update_price );
				if ( is_wp_error( $applied ) ) {
					$api_queue->mark_failed( $row['id'], $applied->get_error_message() );
					$inventory_failed = true;
					erp7sync_append_realtime_sync_log(
						/* translators: 1: template id, 2: failure reason */
						sprintf( __( 'Template %1$d: failed — %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $template_id, $applied->get_error_message() ),
						'error',
						'inventory'
					);
					erp7sync_log_item(
						'inventory-sync',
						/* translators: 1: template id, 2: failure reason */
						sprintf( __( 'Inventory sync FAILED: Odoo template %1$d — %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $template_id, $applied->get_error_message() ),
						'failed'
					);
				} else {
					$api_queue->mark_completed( $row['id'] );
					// This is where a queued inventory run actually lands — the
					// worker only dispatches, the result arrives here by webhook.
					erp7sync_append_realtime_sync_log(
						/* translators: %d: Odoo product template id */
						sprintf( __( 'Template %d: stock/price updated', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $template_id ),
						'info',
						'inventory'
					);
					erp7sync_log_item(
						'inventory-sync',
						/* translators: %d: Odoo product template id */
						sprintf( __( 'Inventory sync SUCCESS: Odoo template %d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $template_id ),
						'success'
					);
				}
			}
		} elseif ( erp7sync_is_transient_sync_failure( $message ) && $api_queue->release_for_retry( $row['id'], erp7sync_transient_retry_delay( $message ), $message, false ) ) {
			// Temporary: retry instead of counting it as a failed item.
			if ( ! wp_next_scheduled( 'erp7sync_process_api_queue_all' ) ) {
				wp_schedule_single_event( time() + 5, 'erp7sync_process_api_queue_all' );
			}
		} else {
			$api_queue->mark_failed( $row['id'], $message ? $message : __( 'Middleware reported failure', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			$inventory_failed = true;
		}

		// Update realtime sync progress counters for inventory runs (same as product export).
		$processed = (int) get_option( 'erp7sync_realtime_sync_processed', 0 );
		$remaining = (int) get_option( 'erp7sync_realtime_sync_remaining', 0 );
		update_option( 'erp7sync_realtime_sync_processed', $processed + 1 );
		if ( $remaining > 0 ) {
			$remaining = max( 0, $remaining - 1 );
			update_option( 'erp7sync_realtime_sync_remaining', $remaining );
		}
		if ( 0 === $remaining ) {
			update_option( 'erp7sync_realtime_sync_running', false );
			update_option( 'erp7sync_realtime_sync_completed_at', current_time( 'mysql' ) );
		}
		if ( $inventory_failed ) {
			$failed = (int) get_option( 'erp7sync_realtime_sync_failed', 0 );
			update_option( 'erp7sync_realtime_sync_failed', $failed + 1 );
		}
	} elseif ( ERP7Sync_Api_Queue::TYPE_CUSTOMER_EXPORT === $row['type'] ) {
		$customer_id = isset( $row['payload']['customer_id'] ) ? absint( $row['payload']['customer_id'] ) : 0;
		if ( ! $customer_id ) {
			$res = new WP_REST_Response( array( 'success' => false, 'message' => 'Invalid customer_id in payload' ), 400 );
			$res->header( 'Content-Type', 'application/json' );
			return $res;
		}
		if ( $success ) {
			$api_queue->mark_completed( $row['id'] );
			update_option( 'erp7sync_customer_export_last_sync', current_time( 'mysql' ) );
			update_user_meta( $customer_id, '_odoo_synced', 'yes' );
			update_user_meta( $customer_id, '_odoo_synced_date', current_time( 'mysql' ) );
			if ( ! empty( $data['odoo_customer_id'] ) ) {
				update_user_meta( $customer_id, '_odoo_customer_id', absint( $data['odoo_customer_id'] ) );
			}
			$logger->info( sprintf( 'Customer #%d saved in Odoo.', $customer_id ), 'customer-export' );
			$logger->debug( sprintf( 'Customer #%1$d: connector job %2$s', $customer_id, $job_id ), 'customer-export' );
		} else {
			$api_queue->mark_failed( $row['id'], $message ? $message : __( 'Middleware reported failure', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			$logger->error( sprintf( 'Customer #%1$d could not be saved in Odoo — %2$s', $customer_id, $message ), 'customer-export' );
			$logger->debug( sprintf( 'Customer #%1$d failed: connector job %2$s', $customer_id, $job_id ), 'customer-export' );
		}
		$remaining = (int) get_option( 'erp7sync_customer_export_remaining', 0 );
		if ( $remaining > 0 ) {
			update_option( 'erp7sync_customer_export_remaining', max( 0, $remaining - 1 ) );
		}
		// By status, not count_pending() — backing-off rows keep the run alive.
		$pending  = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_CUSTOMER_EXPORT, ERP7Sync_Api_Queue::STATUS_PENDING );
		$awaiting = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_CUSTOMER_EXPORT, ERP7Sync_Api_Queue::STATUS_AWAITING_WEBHOOK );
		if ( 0 === $remaining && 0 === $pending && 0 === $awaiting ) {
			update_option( 'erp7sync_customer_export_running', false );
			update_option( 'erp7sync_customer_export_completed_at', current_time( 'mysql' ) );
		}
	}

	$res = new WP_REST_Response( array( 'success' => true, 'received' => true ), 200 );
	$res->header( 'Content-Type', 'application/json' );
	return $res;
}

/**
 * Filter callback for Lite webhook — handle Pro queue types.
 *
 * @param WP_REST_Response|null $response Prior response.
 * @return WP_REST_Response|null
 */
function erp7sync_pro_handle_catalog_webhook( $response, $row, $success, $data, $message, $job_id, $body, $api_queue, $logger ) {
	if ( $response instanceof WP_REST_Response ) {
		return $response;
	}
	if ( empty( $row['type'] ) ) {
		return $response;
	}
	$pro_types = array(
		ERP7Sync_Api_Queue::TYPE_PRODUCT_EXPORT,
		ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT,
		ERP7Sync_Api_Queue::TYPE_INVENTORY_SYNC,
		ERP7Sync_Api_Queue::TYPE_CUSTOMER_EXPORT,
	);
	if ( ! in_array( $row['type'], $pro_types, true ) ) {
		return $response;
	}
	return erp7sync_pro_dispatch_catalog_webhook( $row, $success, $data, $message, $job_id, $body, $api_queue, $logger );
}

// Two dispatch points exist for catalog rows: 'erp7sync_handle_catalog_webhook_row'
// fires FIRST (and falls back to a no-op "ignored in Lite" handler that marks the
// row completed/failed), 'erp7sync_handle_pro_webhook_row' fires later. Register on
// both so this handler always wins — otherwise the fallback finalizes the row before
// the real import runs, and every result is logged twice.
add_filter( 'erp7sync_handle_catalog_webhook_row', 'erp7sync_pro_handle_catalog_webhook', 10, 9 );
add_filter( 'erp7sync_handle_pro_webhook_row', 'erp7sync_pro_handle_catalog_webhook', 10, 9 );

/**
 * Create or update a WooCommerce customer from an Odoo partner.
 *
 * Matched on email, which is the only field both systems agree on: a partner
 * without one is skipped rather than guessed at, and an existing user is
 * updated in place so a re-run never duplicates people.
 *
 * Odoo keeps delivery and invoice addresses as child contacts rather than
 * columns on the partner, so WooCommerce's shipping address comes from the
 * `delivery` child when one exists and falls back to the contact's own address
 * when it does not — which is what a shop expects: ship to where they told you.
 *
 * @param int   $partner_id Odoo res.partner id.
 * @param array $partner    Partner record.
 * @param array $children   Child contacts (delivery / invoice), if any.
 * @return int|WP_Error WordPress user id.
 */
function erp7sync_apply_customer_import_data( $partner_id, array $partner, array $children = array() ) {
	$partner_id = absint( $partner_id );
	$email      = isset( $partner['email'] ) ? sanitize_email( (string) $partner['email'] ) : '';

	if ( ! $partner_id ) {
		return new WP_Error( 'invalid_partner', __( 'Invalid Odoo partner id', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
	}
	if ( '' === $email || ! is_email( $email ) ) {
		return new WP_Error( 'no_email', __( 'Odoo partner has no usable email address', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
	}

	$name       = isset( $partner['name'] ) ? sanitize_text_field( (string) $partner['name'] ) : '';
	$parts      = preg_split( '/\s+/', trim( $name ), 2 );
	$first_name = $parts[0] ?? '';
	$last_name  = $parts[1] ?? '';

	// Existing user first: by the Odoo id we stored last time, then by email.
	$existing = get_users(
		array(
			'meta_key'   => '_erp7sync_partner_id',
			'meta_value' => (string) $partner_id,
			'number'     => 1,
			'fields'     => 'ID',
		)
	);
	$user_id = ! empty( $existing ) ? (int) $existing[0] : 0;

	if ( ! $user_id ) {
		$by_email = get_user_by( 'email', $email );
		$user_id  = $by_email ? (int) $by_email->ID : 0;
	}

	if ( ! $user_id ) {
		$login = sanitize_user( current( explode( '@', $email ) ), true );
		if ( '' === $login || username_exists( $login ) ) {
			$login = $login . '-' . $partner_id;
		}
		$user_id = wp_insert_user(
			array(
				'user_login' => $login,
				'user_email' => $email,
				'user_pass'  => wp_generate_password( 20 ),
				'first_name' => $first_name,
				'last_name'  => $last_name,
				'role'       => 'customer',
			)
		);
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}
	} else {
		wp_update_user(
			array(
				'ID'         => $user_id,
				'first_name' => $first_name,
				'last_name'  => $last_name,
			)
		);
	}

	$user_id = (int) $user_id;

	// Pick the source for each WooCommerce address. Odoo's `type` on a child
	// contact says what it is for: 'invoice' -> billing, 'delivery' -> shipping.
	$invoice_src  = $partner;
	$delivery_src = $partner;
	foreach ( $children as $child ) {
		if ( ! is_array( $child ) ) {
			continue;
		}
		$type = isset( $child['type'] ) ? (string) $child['type'] : '';
		if ( 'invoice' === $type ) {
			$invoice_src = $child;
		} elseif ( 'delivery' === $type ) {
			$delivery_src = $child;
		}
	}

	erp7sync_write_customer_address( $user_id, 'billing', $invoice_src, $first_name, $last_name, $email );
	erp7sync_write_customer_address( $user_id, 'shipping', $delivery_src, $first_name, $last_name, '' );

	update_user_meta( $user_id, '_erp7sync_partner_id', (string) $partner_id );
	update_user_meta( $user_id, '_odoo_customer_id', (string) $partner_id );
	update_user_meta( $user_id, '_erp7sync_imported', 'yes' );
	update_user_meta( $user_id, '_erp7sync_synced_date', current_time( 'mysql' ) );

	return $user_id;
}

/**
 * Write one WooCommerce address block from an Odoo partner-shaped record.
 *
 * Country and state arrive from Odoo as display names ("India", "Gujarat") but
 * WooCommerce stores codes. Writing the name into a code field leaves an
 * address that looks right in the admin and fails at checkout and in tax
 * lookups, so a value that does not resolve is left unset instead.
 *
 * @param int    $user_id    WordPress user id.
 * @param string $prefix     'billing' or 'shipping'.
 * @param array  $src        Partner or child-contact record.
 * @param string $first_name First name.
 * @param string $last_name  Last name.
 * @param string $email      Email, billing only (WooCommerce has no shipping email).
 * @return void
 */
function erp7sync_write_customer_address( $user_id, $prefix, array $src, $first_name, $last_name, $email = '' ) {
	$prefix = ( 'shipping' === $prefix ) ? 'shipping' : 'billing';

	$fields = array(
		$prefix . '_first_name' => $first_name,
		$prefix . '_last_name'  => $last_name,
		$prefix . '_address_1'  => isset( $src['street'] ) && $src['street'] ? sanitize_text_field( (string) $src['street'] ) : '',
		$prefix . '_address_2'  => isset( $src['street2'] ) && $src['street2'] ? sanitize_text_field( (string) $src['street2'] ) : '',
		$prefix . '_city'       => isset( $src['city'] ) && $src['city'] ? sanitize_text_field( (string) $src['city'] ) : '',
		$prefix . '_postcode'   => isset( $src['zip'] ) && $src['zip'] ? sanitize_text_field( (string) $src['zip'] ) : '',
		$prefix . '_phone'      => isset( $src['phone'] ) && $src['phone'] ? sanitize_text_field( (string) $src['phone'] ) : '',
	);
	if ( 'billing' === $prefix && '' !== $email ) {
		$fields['billing_email'] = $email;
	}

	foreach ( $fields as $key => $value ) {
		if ( '' !== $value ) {
			update_user_meta( $user_id, $key, $value );
		}
	}

	$country = ( isset( $src['country_id'] ) && is_array( $src['country_id'] ) ) ? (string) $src['country_id'][1] : '';
	$state   = ( isset( $src['state_id'] ) && is_array( $src['state_id'] ) ) ? (string) $src['state_id'][1] : '';

	if ( '' === $country || ! function_exists( 'WC' ) ) {
		return;
	}

	$code = array_search( $country, WC()->countries->get_countries(), true );
	if ( ! $code ) {
		return;
	}
	update_user_meta( $user_id, $prefix . '_country', $code );

	if ( '' === $state ) {
		return;
	}
	$states = WC()->countries->get_states( $code );
	if ( ! is_array( $states ) || empty( $states ) ) {
		return;
	}

	$state_code = erp7sync_match_state_code( $state, $states );
	if ( $state_code ) {
		update_user_meta( $user_id, $prefix . '_state', $state_code );
	}
}

/**
 * Resolve an Odoo state name to a WooCommerce state code.
 *
 * Odoo's display name carries the country: "Gujarat (IN)". WooCommerce lists it
 * as "Gujarat", so an exact match finds nothing and the address arrives with no
 * state — which breaks tax rates and shipping zones that key on it.
 *
 * Tried in order: exact name, name with the trailing "(XX)" stripped, the code
 * itself (some records store "GJ"), then a case-insensitive comparison.
 *
 * @param string $state  State name or code from Odoo.
 * @param array  $states code => name map from WooCommerce.
 * @return string|false State code, or false when nothing matches.
 */
function erp7sync_match_state_code( $state, array $states ) {
	$state = trim( (string) $state );
	if ( '' === $state ) {
		return false;
	}

	$exact = array_search( $state, $states, true );
	if ( $exact ) {
		return $exact;
	}

	// "Gujarat (IN)" -> "Gujarat"
	$stripped = trim( preg_replace( '/\s*\([A-Za-z]{2,3}\)$/', '', $state ) );
	if ( '' !== $stripped && $stripped !== $state ) {
		$hit = array_search( $stripped, $states, true );
		if ( $hit ) {
			return $hit;
		}
	}

	// Already a code?
	if ( isset( $states[ strtoupper( $state ) ] ) ) {
		return strtoupper( $state );
	}

	$needle = strtolower( $stripped ?: $state );
	foreach ( $states as $code => $name ) {
		if ( strtolower( (string) $name ) === $needle ) {
			return $code;
		}
	}

	return false;
}
