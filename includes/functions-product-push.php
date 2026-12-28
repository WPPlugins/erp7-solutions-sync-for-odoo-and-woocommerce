<?php
/**
 * Products pushed in from Odoo, as they change.
 *
 * Products have always arrived by the scheduled import: a name or a price
 * changed in Odoo stays wrong on the shop until the next run, which on the
 * default schedule is the next day. With Real-Time Product Sync an automation
 * rule in the merchant's Odoo fires on the save, the connector collects the
 * changed template ids for a few seconds, and posts them here.
 *
 * Only the ids arrive. The products are read back from Odoo by the queue
 * worker, through the same search, read and import the scheduled import uses,
 * so a product is never written from anything but what Odoo holds now, and
 * the store's import settings decide what happens to it exactly as they do
 * on the schedule. The scheduled import keeps running as the safety net:
 * Odoo's webhooks have no retries.
 *
 * @package ERP7Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Queue the templates the connector says changed in Odoo.
 *
 * Answers at once and imports nothing itself: a product import takes seconds
 * per product, and the connector is waiting on this answer with a timeout.
 * The rows are worked by the queue dispatcher, which is started as soon as
 * the response has gone out.
 *
 * @param WP_REST_Request $request The request.
 * @return WP_REST_Response
 */
function erp7sync_handle_product_push( $request ) {
	$erp7sync_reply = static function ( array $body, $status ) {
		$response = new WP_REST_Response( $body, $status );
		$response->header( 'Content-Type', 'application/json' );
		return $response;
	};

	// Who is calling, before anything else happens. Nothing is logged, read
	// or queued until the secret matches, for the same reasons as on the
	// stock route: an unauthenticated caller must not reach a database write,
	// nor fill the log of a store somebody is diagnosing.
	$erp7sync_secret = function_exists( 'erp7sync_ensure_order_sync_webhook_secret' )
		? erp7sync_ensure_order_sync_webhook_secret()
		: (string) get_option( 'erp7sync_order_sync_webhook_secret', '' );
	if ( '' === $erp7sync_secret ) {
		return $erp7sync_reply( array( 'success' => false, 'message' => 'Webhook secret is not configured', 'error' => 'no_secret' ), 403 );
	}

	$erp7sync_header_val = (string) $request->get_header( 'X-Odoo-Webhook-Secret' );
	$erp7sync_body       = $request->get_json_params();
	if ( ! is_array( $erp7sync_body ) ) {
		$erp7sync_body = (array) $request->get_body_params();
	}
	$erp7sync_body_val = isset( $erp7sync_body['webhook_secret'] ) ? (string) $erp7sync_body['webhook_secret'] : '';
	$erp7sync_provided = '' !== $erp7sync_header_val ? $erp7sync_header_val : $erp7sync_body_val;
	if ( '' === $erp7sync_provided || ! hash_equals( $erp7sync_secret, $erp7sync_provided ) ) {
		return $erp7sync_reply( array( 'success' => false, 'message' => 'Invalid or missing webhook secret', 'error' => 'invalid_secret' ), 403 );
	}

	// Authenticated. Only now may anything be logged or written.
	$erp7sync_logger = class_exists( 'ERP7Sync_Logger' ) ? new ERP7Sync_Logger() : null;

	if ( 'yes' !== (string) erp7sync_get_setting( 'realtime_products_enabled', 'no' ) ) {
		// A rule in the merchant's Odoo is still firing for a feature this
		// store has switched off, or never turned on. Said plainly, with a code
		// the connector logs, rather than quietly accepted and dropped.
		if ( $erp7sync_logger ) {
			$erp7sync_logger->info( erp7sync_log_text( 'Real-time products push refused: Real-Time Product Sync is switched off on this store.' ), 'product-import' );
		}
		return $erp7sync_reply(
			array(
				'success' => false,
				'code'    => 'realtime_products_disabled',
				'reason'  => 'realtime_products_disabled',
				'error'   => 'realtime_products_disabled',
				'message' => 'Real-Time Product Sync is not enabled on this store.',
			),
			409
		);
	}

	$erp7sync_data = isset( $erp7sync_body['data'] ) && is_array( $erp7sync_body['data'] ) ? $erp7sync_body['data'] : array();
	$erp7sync_ids  = erp7sync_product_push_template_ids( isset( $erp7sync_data['template_ids'] ) ? $erp7sync_data['template_ids'] : array() );
	if ( is_wp_error( $erp7sync_ids ) ) {
		return $erp7sync_reply(
			array(
				'success' => false,
				'code'    => $erp7sync_ids->get_error_code(),
				'error'   => $erp7sync_ids->get_error_code(),
				'message' => $erp7sync_ids->get_error_message(),
			),
			400
		);
	}

	if ( empty( $erp7sync_ids ) ) {
		return $erp7sync_reply( array( 'success' => true, 'queued' => 0, 'message' => 'Nothing to queue.' ), 202 );
	}

	// One row per template, skipping any that is still waiting. A single Save
	// in Odoo fires several events, and the worker reads Odoo afresh anyway.
	// Only pending rows count: a row being imported right now may have read
	// Odoo before the change that sent this push, so that template is queued
	// again rather than missed.
	$erp7sync_queue  = new ERP7Sync_Api_Queue();
	$erp7sync_result = $erp7sync_queue->enqueue_many(
		ERP7Sync_Api_Queue::TYPE_PRODUCT_REALTIME,
		array_map(
			static function ( $id ) {
				return array( 'template_id' => $id );
			},
			$erp7sync_ids
		),
		array( ERP7Sync_Api_Queue::STATUS_PENDING )
	);

	if ( $erp7sync_logger ) {
		$erp7sync_logger->info(
			sprintf(
				/* translators: 1: products queued, 2: products already waiting. */
				erp7sync_log_text( 'Real-time products from Odoo: %1$d queued, %2$d already waiting' ),
				(int) $erp7sync_result['inserted'],
				(int) $erp7sync_result['skipped']
			),
			'product-import'
		);
	}

	// Start the worker once this answer has gone out, as the order and stock
	// callbacks do, rather than leave the rows for the next dispatcher tick.
	if ( $erp7sync_result['inserted'] > 0 && function_exists( 'erp7sync_nudge_queue_after_callback' ) ) {
		erp7sync_nudge_queue_after_callback();
	}

	return $erp7sync_reply(
		array(
			'success' => true,
			'queued'  => (int) $erp7sync_result['inserted'],
			'skipped' => (int) $erp7sync_result['skipped'],
		),
		202
	);
}

/**
 * The template ids a push carries, checked.
 *
 * Positive whole numbers only, at most fifty: what the connector sends. A
 * push that breaks either rule is refused whole rather than partly queued,
 * because it did not come from a connector working as it should.
 *
 * @param mixed $raw The template_ids field.
 * @return int[]|WP_Error Unique ids in the order sent.
 */
function erp7sync_product_push_template_ids( $raw ) {
	if ( ! is_array( $raw ) ) {
		return new WP_Error( 'invalid_template_ids', 'template_ids must be a list of Odoo product template ids.' );
	}

	$max = 50;
	if ( count( $raw ) > $max ) {
		return new WP_Error( 'too_many_template_ids', sprintf( 'At most %d template ids may be sent in one push.', $max ) );
	}

	$ids = array();
	foreach ( $raw as $value ) {
		$ok = ( is_int( $value ) && $value > 0 )
			|| ( is_string( $value ) && ctype_digit( $value ) && (int) $value > 0 );
		if ( ! $ok ) {
			return new WP_Error( 'invalid_template_ids', 'Every template id must be a positive whole number.' );
		}
		$ids[ (int) $value ] = (int) $value;
	}

	return array_values( $ids );
}

/**
 * Bring a batch of pushed templates up to date in WooCommerce.
 *
 * The same rules as the scheduled import, asked in the same order:
 *  - a product ticked "Exclude from Odoo sync" is left alone, without asking
 *    Odoo about it;
 *  - a template the store has never imported is only created when the store
 *    imports new products on a schedule anyway;
 *  - what is left goes through the scheduled import's own search, so the skip
 *    lists, the ready field, "saleable" and the archived switch all apply;
 *  - what the search keeps is read in one batch and imported one by one with
 *    import_product() and import_from_odoo(), as the scheduled import does,
 *    until the dispatcher's deadline;
 *  - a linked product archived in Odoo goes to draft when imports may change
 *    its status; an archived template the store never had is not created;
 *  - then the price, through the price sync's own write, when the store syncs
 *    prices.
 *
 * Nothing is written to Odoo.
 *
 * @param int[] $template_ids Odoo product.template ids.
 * @return array|WP_Error Per template id: a short outcome string ('deferred'
 *                        when the run's deadline came first), or a WP_Error
 *                        for that product. WP_Error for the whole batch when
 *                        Odoo could not be searched, which is worth retrying.
 */
function erp7sync_process_realtime_product_batch( array $template_ids ) {
	$ids = array_values( array_unique( array_filter( array_map( 'absint', $template_ids ) ) ) );
	if ( empty( $ids ) ) {
		return array();
	}

	$outcomes = array();

	// Which of these the store already has, in one query. Same lookup as the
	// import's own: any status but the trash.
	global $wpdb;
	$linked = array();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT pm.meta_value AS odoo_id, pm.post_id FROM {$wpdb->postmeta} pm
			INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
			WHERE pm.meta_key = '_odoo_product_id' AND p.post_type = 'product' AND p.post_status <> 'trash'
			AND pm.meta_value IN (" . implode( ',', array_fill( 0, count( $ids ), '%s' ) ) . ')',
			array_map( 'strval', $ids )
		)
	);
	foreach ( (array) $rows as $row ) {
		$linked[ absint( $row->odoo_id ) ] = (int) $row->post_id;
	}

	$scheduled_import_on = 'yes' === (string) erp7sync_get_setting( 'product_sync_enabled', 'yes' )
		&& 'yes' === (string) erp7sync_get_setting( 'product_import_enabled', 'no' );

	$ask = array();
	foreach ( $ids as $id ) {
		if ( isset( $linked[ $id ] ) ) {
			if ( function_exists( 'erp7sync_product_excluded_from_sync' ) && erp7sync_product_excluded_from_sync( $linked[ $id ] ) ) {
				$outcomes[ $id ] = 'excluded';
				continue;
			}
		} elseif ( ! $scheduled_import_on ) {
			// New products reach this store only by a run somebody started, or
			// by the scheduled import. A save in Odoo is not the merchant asking
			// for a product the store has chosen not to take on its own.
			$outcomes[ $id ] = 'not_imported';
			continue;
		}
		$ask[] = $id;
	}

	if ( empty( $ask ) ) {
		return $outcomes;
	}

	/**
	 * The connector API object the real-time worker reads Odoo through.
	 *
	 * For tests, which answer it with a stand-in; null builds the real one.
	 *
	 * @param object|null $api API object.
	 */
	$api = apply_filters( 'erp7sync_realtime_product_api', null );
	if ( ! is_object( $api ) ) {
		if ( ! class_exists( 'ERP7Sync_API' ) ) {
			return new WP_Error( 'no_api', 'The connector API is not loaded.' );
		}
		$api = new ERP7Sync_API();
	}
	if ( ! class_exists( 'ERP7Sync_Pro_Cron' ) || ! is_callable( array( 'ERP7Sync_Pro_Cron', 'scheduled_product_import_conditions' ) ) ) {
		return new WP_Error( 'no_conditions', 'The scheduled import is not loaded.' );
	}
	if ( ! class_exists( 'ERP7Sync_Product_Sync' ) && ( ! function_exists( 'erp7sync_ensure_class' ) || ! erp7sync_ensure_class( 'ERP7Sync_Product_Sync' ) ) ) {
		return new WP_Error( 'no_product_sync', 'The product import is not loaded.' );
	}

	// A product archived in Odoo is the one change the scheduled import never
	// sees, because it only reads live products. Here it is seen, and a linked
	// product goes to draft, but only on a store whose imports may change a
	// product's status: that switch, not "Import Archived Products", is the
	// merchant saying whether Odoo decides what is on sale. Where it is off,
	// archived templates are left out of the search as before.
	$drafts_archived = 'yes' === (string) erp7sync_get_setting( 'product_import_update', 'no' )
		&& erp7sync_product_update_field_on( 'status' )
		&& array_intersect( $ask, array_keys( $linked ) );

	// One search, with the scheduled import's conditions and these ids, its
	// archived switch replaced by the rule above.
	$conditions = array( array( 'id', 'in', $ask ) );
	foreach ( ERP7Sync_Pro_Cron::scheduled_product_import_conditions() as $term ) {
		if ( is_array( $term ) && isset( $term[0] ) && 'active' === $term[0] ) {
			continue;
		}
		$conditions[] = $term;
	}
	$conditions[] = $drafts_archived ? array( 'active', 'in', array( true, false ) ) : array( 'active', '=', true );
	$kept         = $api->get_product_template_ids_for_import( $conditions );
	if ( is_wp_error( $kept ) ) {
		return $kept;
	}
	$kept = array_values( array_intersect( $ask, array_map( 'absint', (array) $kept ) ) );

	foreach ( array_diff( $ask, $kept ) as $id ) {
		// Archived, not saleable, on a skip list or not marked ready: the
		// scheduled import would not take it either, so neither does this.
		$outcomes[ $id ] = 'not_matched';
	}
	if ( empty( $kept ) ) {
		return $outcomes;
	}

	// The read, batched as the background import batches it: templates and
	// their variants for the whole set, so import_product() below is served
	// from what is already in hand rather than asking Odoo per product.
	$backend = method_exists( $api, 'get_backend' ) ? $api->get_backend() : $api;
	if ( is_object( $backend ) && method_exists( $backend, 'prefetch_templates' ) ) {
		$images  = 'yes' === erp7sync_get_setting( 'product_import_include_images', 'yes' );
		$fields  = method_exists( $backend, 'get_product_import_template_fields' ) ? $backend->get_product_import_template_fields() : array();
		$options = method_exists( $backend, 'get_import_call_options' ) ? $backend->get_import_call_options() : array();
		$backend->prefetch_templates( $kept, $fields, $images, $options );
		if ( method_exists( $backend, 'prefetch_variants_for_batch' ) ) {
			$variant_fields = method_exists( $backend, 'get_product_import_variant_fields' ) ? $backend->get_product_import_variant_fields() : array();
			$backend->prefetch_variants_for_batch( $variant_fields, $options );
		}
	}

	$product_sync = new ERP7Sync_Product_Sync();
	$write_price  = function_exists( 'erp7sync_price_sync_will_run' ) && erp7sync_price_sync_will_run()
		&& function_exists( 'erp7sync_apply_inventory_sync_data' );
	$logger       = class_exists( 'ERP7Sync_Logger' ) ? new ERP7Sync_Logger() : null;

	// The dispatcher's run has a deadline shared with every other flow, and a
	// product save takes a second or more. Products not reached by then are
	// handed back for the next pass rather than overrunning it.
	$deadline = function_exists( 'erp7sync_api_queue_run_deadline' ) ? erp7sync_api_queue_run_deadline() : PHP_FLOAT_MAX;
	$started  = 0;

	try {
		foreach ( $kept as $id ) {
			// At least one per pass, so a pass that starts late still moves on.
			if ( $started > 0 && microtime( true ) >= $deadline ) {
				$outcomes[ $id ] = 'deferred';
				continue;
			}
			$started++;

			$read = $api->import_product( $id );
			if ( is_wp_error( $read ) ) {
				$outcomes[ $id ] = $read;
				continue;
			}
			if ( empty( $read['success'] ) || empty( $read['data'] ) || ! is_array( $read['data'] ) ) {
				$outcomes[ $id ] = new WP_Error( 'read_failed', isset( $read['message'] ) ? (string) $read['message'] : 'Odoo returned no product data' );
				continue;
			}
			// The search let archived templates through for linked products;
			// one the store never had is not created from an archive.
			if ( ! isset( $linked[ $id ] ) && array_key_exists( 'active', $read['data'] ) && ! $read['data']['active'] ) {
				$outcomes[ $id ] = 'not_matched';
				continue;
			}

			$imported = $product_sync->import_from_odoo( $read['data'], 'realtime' );
			if ( is_wp_error( $imported ) ) {
				// The import's own last-line exclusions (category, tag, template
				// id) are the store's choice, not a failure.
				$outcomes[ $id ] = in_array( $imported->get_error_code(), array( 'excluded_category', 'excluded_tag', 'excluded_template' ), true )
					? 'excluded'
					: $imported;
				continue;
			}

			// The import leaves prices to the price sync, which on a default
			// schedule runs next hour. The point of a push is that a price
			// changed in Odoo shows now, so the price sync's own write runs
			// here, with stock left to the stock sync.
			if ( $write_price ) {
				erp7sync_apply_inventory_sync_data( $id, erp7sync_realtime_product_price_data( $read['data'] ), false, true );
			}
			$outcomes[ $id ] = 'imported';
		}
	} finally {
		if ( is_object( $backend ) && method_exists( $backend, 'clear_template_prefetch' ) ) {
			$backend->clear_template_prefetch();
		}
	}

	if ( $logger ) {
		$counts = array_count_values(
			array_map(
				static function ( $outcome ) {
					return is_wp_error( $outcome ) ? 'failed' : (string) $outcome;
				},
				$outcomes
			)
		);
		$imported_n = isset( $counts['imported'] ) ? (int) $counts['imported'] : 0;
		$failed_n   = isset( $counts['failed'] ) ? (int) $counts['failed'] : 0;
		$deferred_n = isset( $counts['deferred'] ) ? (int) $counts['deferred'] : 0;
		$logger->info(
			sprintf(
				/* translators: 1: imported, 2: left alone, 3: failed, 4: left for the next pass. */
				erp7sync_log_text( 'Real-time products from Odoo: %1$d updated, %2$d left alone by the import settings, %3$d failed, %4$d left for the next pass' ),
				$imported_n,
				count( $outcomes ) - $imported_n - $failed_n - $deferred_n,
				$failed_n,
				$deferred_n
			),
			'product-import'
		);
	}

	return $outcomes;
}

/**
 * The import's record in the shape the price sync's write reads.
 *
 * The price sync gives each variant its own price (list price plus the
 * variant's extra) under list_price; the import's read keeps that as
 * lst_price, with list_price the template's. Moved across here so a
 * variation is priced the same whichever sync last touched it.
 *
 * @param array $data Template record from import_product().
 * @return array
 */
function erp7sync_realtime_product_price_data( array $data ) {
	$key = isset( $data['product_variants'] ) && is_array( $data['product_variants'] ) ? 'product_variants' : '';
	if ( '' === $key && isset( $data['variants'] ) && is_array( $data['variants'] ) ) {
		// Older connector shape; the price write reads product_variants.
		$data['product_variants'] = $data['variants'];
		$key                      = 'product_variants';
	}
	if ( '' !== $key ) {
		foreach ( $data[ $key ] as $i => $variant ) {
			if ( is_array( $variant ) && isset( $variant['lst_price'] ) && (float) $variant['lst_price'] > 0 ) {
				$data[ $key ][ $i ]['list_price'] = (float) $variant['lst_price'];
			}
		}
	}
	return $data;
}

/**
 * Where this store stands with Real-Time Product Sync, as the connector says.
 *
 * Read by the Product Sync screen to decide whether the switch can be pressed
 * at all: the feature is a paid add-on, and a button that only fails when
 * pressed tells the merchant nothing about how to get it. Cached for five
 * minutes so the screen does not ask on every load, and for two after a
 * failure so an unreachable service does not slow every load either. The
 * switch clears it, because its answer may have changed what this says.
 *
 * Five seconds at most: the Product Sync screen waits on this answer.
 *
 * A connector from before this feature has no such route and answers 404.
 * That is remembered as 'unsupported' and returned as such, so the screen can
 * say the service needs its update instead of offering a switch that fails.
 *
 * @param bool $force_refresh Skip the cache.
 * @return array|string|null { enabled, available, addon, reason? }; 'unsupported'
 *                           for an older connector; null when it could not be read.
 */
function erp7sync_realtime_products_status( $force_refresh = false ) {
	$cached = get_transient( 'erp7sync_realtime_products_status' );
	// "No paid plan", saved before this store paid for one, is asked for again.
	$outdated = ! $force_refresh && is_array( $cached ) && erp7sync_plan_answer_outdated( isset( $cached['reason'] ) ? $cached['reason'] : '' );
	if ( ! $force_refresh && false !== $cached && ! $outdated ) {
		if ( 'unsupported' === $cached ) {
			return 'unsupported';
		}
		return is_array( $cached ) ? $cached : null;
	}
	if ( ! function_exists( 'erp7sync_connector_request' ) ) {
		return null;
	}
	$result = erp7sync_connector_request( 'GET', 'products/realtime', null, 5 );
	if ( ! is_wp_error( $result ) && 404 === (int) $result['code'] ) {
		set_transient( 'erp7sync_realtime_products_status', 'unsupported', 5 * MINUTE_IN_SECONDS );
		return 'unsupported';
	}
	if ( is_wp_error( $result ) || 200 !== (int) $result['code'] || ! is_array( $result['data'] ) ) {
		set_transient( 'erp7sync_realtime_products_status', 'unavailable', 2 * MINUTE_IN_SECONDS );
		return null;
	}
	set_transient( 'erp7sync_realtime_products_status', $result['data'], 5 * MINUTE_IN_SECONDS );
	return $result['data'];
}

/**
 * Whether the connector's status says this store cannot switch the feature on.
 *
 * An unreadable status is not a lock: the button stays pressable and the
 * connector decides when it is pressed. Locking on a guess would hide a
 * feature the merchant has paid for whenever the service is slow.
 *
 * An older connector, which has no such feature, locks it too.
 *
 * @param array|string|null $status From erp7sync_realtime_products_status().
 * @return bool
 */
function erp7sync_realtime_products_locked( $status ) {
	if ( 'unsupported' === $status ) {
		return true;
	}
	if ( ! is_array( $status ) ) {
		return false;
	}
	if ( isset( $status['addon'] ) && 'none' === (string) $status['addon'] ) {
		return true;
	}
	return array_key_exists( 'available', $status ) && false === $status['available'];
}

/**
 * Words for the merchant for each reason the connector can refuse.
 *
 * A code like "odoo_too_old" is not something a merchant can act on. A reason
 * this plugin does not know yet falls back to the connector's own sentence.
 *
 * @param string $code     The connector's reason.
 * @param string $fallback The connector's own message.
 * @return string
 */
function erp7sync_realtime_products_reason_text( $code, $fallback = '' ) {
	switch ( (string) $code ) {
		case 'subscription_required':
			return __( 'Real-Time Product Sync needs a paid plan. The scheduled product import keeps working.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		case 'addon_required':
			// Not "add it": a store paying with PayPal cannot, and the Plans
			// tab says what this store can do.
			return __( 'Real-Time Product Sync is an add-on to paid plans and isn’t part of yours. See the Plans tab.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		case 'odoo_too_old':
		case 'no_webhook_action':
			return __( 'Real-Time Product Sync needs Odoo 17 or newer, which can send webhooks. The scheduled product import keeps working.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		case 'no_automation':
			return __( 'Your Odoo does not have Automation Rules installed, so it has no way to tell the store when a product changes. Install the "Automation Rules" app in Odoo (Apps → search for Automation), then turn this on again.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		case 'no_product_model':
			return __( 'Your Odoo does not show its products to the connector user. Install the Sales or Inventory app, or give that user access to products, then turn this on again.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		case 'odoo_refused':
			return __( 'Odoo refused to create the automation rule. The connector user usually needs Settings access to do that.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		case 'no_url':
			return __( 'The service could not build an address for your Odoo to send to. Please contact support.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
	}

	$fallback = trim( (string) $fallback );
	return '' !== $fallback
		? $fallback
		: __( 'Odoo could not be set up for Real-Time Product Sync.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
}

/**
 * The highlighted line under the locked switch: what to purchase, and its price.
 *
 * The price is the connector's, never one written here. A store that cannot buy
 * the add-on (it pays with PayPal, its plan cannot carry it) is not told to, and
 * a connector that gives no price leaves the plain reason.
 *
 * Five seconds at most: the Product Sync screen waits on this answer.
 *
 * @param string $reason 'subscription_required' or 'addon_required'.
 * @return string
 */
function erp7sync_realtime_products_offer_text( $reason ) {
	$needs_plan = 'subscription_required' === (string) $reason;
	$price      = '';
	foreach ( erp7sync_get_connector_addons( false, 5 ) as $addon ) {
		if ( 'realtime_products' !== $addon['key'] ) {
			continue;
		}
		if ( ! $needs_plan && 'card_only' === $addon['reason'] ) {
			return __( 'Real-Time Product Sync is not included in your plan. It is an add-on available with card payment only, and your plan is paid with PayPal.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		}
		// A store without a plan is sent both prices, and is shown the monthly
		// one. A store with a plan is sent the one for its own period.
		$offered = $needs_plan ? 'month' === $addon['billing_period'] : ( true === $addon['available'] && ! $addon['bought'] );
		if ( $offered && $addon['price'] > 0 ) {
			$price = erp7sync_addon_price_label( $addon['price'], $addon['currency'], $addon['billing_period'] );
			break;
		}
	}
	if ( '' === $price ) {
		return erp7sync_realtime_products_reason_text( $needs_plan ? 'subscription_required' : 'addon_required' );
	}
	return $needs_plan
		/* translators: %s: price, e.g. $5/month */
		? sprintf( __( 'Real-Time Product Sync is a paid add-on (%s) and needs the Pro plan. Purchase it to update products within about 30 seconds of a change in Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $price )
		/* translators: %s: price, e.g. $5/month */
		: sprintf( __( 'Real-Time Product Sync is not included in your plan. Purchase the add-on for %s to turn it on.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $price );
}

/**
 * Words for the merchant when the connector refuses to add or remove the
 * Real-Time Product Sync add-on.
 *
 * The codes are the connector's; the sentences are ours, so a refusal never
 * reads as a code. A declined card is the exception that carries the
 * connector's text, because that is Stripe's own reason and the only useful
 * one. Odoo set-up reasons reuse the switch's sentences.
 *
 * @param string $code     The connector's `code`.
 * @param string $fallback The connector's own message, for a code we do not know.
 * @param string $doing    'buy' or 'remove'.
 * @return string
 */
function erp7sync_realtime_products_addon_refusal_text( $code, $fallback = '', $doing = 'buy' ) {
	$fallback = trim( (string) $fallback );
	switch ( (string) $code ) {
		case 'subscription_required':
			return erp7sync_realtime_products_reason_text( 'subscription_required' );
		case 'card_only':
			return __( 'Real-Time Product Sync is available with card payment only. Your plan is paid with PayPal, so nothing was added.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		case 'already_bought':
		case 'already_included':
			return __( 'Real-Time Product Sync is already part of your plan.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		case 'addon_unavailable':
			return __( 'Real-Time Product Sync isn’t on sale at the moment. Nothing was added.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		case 'plan_not_eligible':
			return __( 'Real-Time Product Sync can be added to a monthly or yearly plan only. Nothing was added.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		case 'card_declined':
			/* translators: %s: the card issuer's reason, from Stripe */
			return sprintf( __( 'Your card was declined: %s Nothing was added to your plan.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), '' !== $fallback ? $fallback : __( 'no reason was given.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		case 'stripe_error':
			// Stripe may have taken the change before it failed to answer,
			// so this cannot say nothing happened.
			if ( 'remove' === $doing ) {
				return __( 'The payment service didn’t answer as expected, so Real-Time Product Sync may or may not have been removed. Check this page again in a minute before trying again.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
			}
			return __( 'The payment service didn’t answer as expected, so Real-Time Product Sync may or may not have been added. Check this page again in a minute before trying again.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		case 'odoo_too_old':
		case 'no_webhook_action':
		case 'no_automation':
		case 'no_product_model':
		case 'odoo_refused':
		case 'no_url':
			return erp7sync_realtime_products_reason_text( $code, $fallback ) . ' ' . __( 'Nothing was added to your plan.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
	}
	if ( 'remove' === $doing ) {
		return __( 'Real-Time Product Sync couldn’t be removed just now. Check this page again in a minute before trying again.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
	}
	return __( 'Real-Time Product Sync couldn’t be added just now. Check this page again in a minute before trying again.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
}

/**
 * The add-on price as the card shows it: "$5/month", "$50/year".
 *
 * @param float  $price          Price.
 * @param string $currency       ISO code.
 * @param string $billing_period month | year.
 * @return string
 */
function erp7sync_addon_price_label( $price, $currency, $billing_period ) {
	$price  = (float) $price;
	$amount = floor( $price ) === $price ? number_format_i18n( $price, 0 ) : number_format_i18n( $price, 2 );
	$amount = 'usd' === strtolower( (string) $currency ) ? '$' . $amount : $amount . ' ' . strtoupper( (string) $currency );
	return 'year' === $billing_period
		/* translators: %s: price, e.g. $50 */
		? sprintf( __( '%s/year', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $amount )
		/* translators: %s: price, e.g. $5 */
		: sprintf( __( '%s/month', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $amount );
}
