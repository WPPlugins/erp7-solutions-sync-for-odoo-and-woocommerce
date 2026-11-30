<?php
/**
 * Stock pushed in from Odoo, as it changes.
 *
 * Stock has always arrived by polling: a cron asks the connector for
 * quantities, and a sale in Odoo stays invisible to the storefront until the
 * next run. This is the other direction — an automation rule in the merchant's
 * own Odoo fires when a quantity changes, the connector collects those events,
 * and the result lands here within seconds.
 *
 * The scheduled sync is untouched and still runs. Odoo's webhooks have no
 * retries and fail silently, so the poll stays the safety net that repairs
 * anything a lost event dropped.
 *
 * @package ERP7Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * GET on the push endpoint: enough for support to see it is there.
 *
 * Deliberately says nothing about the store. It needs no secret, so anyone who
 * can reach the site can read it.
 *
 * @return WP_REST_Response
 */
function erp7sync_rest_stock_push_health() {
	return new WP_REST_Response(
		array(
			'success'  => true,
			'endpoint' => 'stock-push',
			'message'  => 'Real-time stock endpoint is active. Use POST with the webhook secret.',
			'methods'  => array( 'GET', 'POST' ),
		),
		200
	);
}

/**
 * Apply a batch of stock figures the connector pushed.
 *
 * A new route rather than a branch inside erp7sync_handle_order_sync_webhook():
 * that handler is built entirely around looking a job_id up in the API queue
 * and soft-acknowledging anything it cannot match, and a pushed event has no
 * queue row of its own. The existing route is left exactly as it was.
 *
 * @param WP_REST_Request $request The request.
 * @return WP_REST_Response
 */
function erp7sync_handle_stock_push( $request ) {
	$erp7sync_reply = static function ( array $body, $status ) {
		$response = new WP_REST_Response( $body, $status );
		$response->header( 'Content-Type', 'application/json' );
		return $response;
	};

	// Who is calling, before anything else happens.
	//
	// Nothing is logged and nothing is written until the secret matches. The
	// order matters for the same reason it matters on the order-sync route: an
	// unauthenticated caller must not be able to reach a database write, nor to
	// fill the log of a store somebody is in the middle of diagnosing.
	$erp7sync_secret = function_exists( 'erp7sync_ensure_order_sync_webhook_secret' )
		? erp7sync_ensure_order_sync_webhook_secret()
		: (string) get_option( 'erp7sync_order_sync_webhook_secret', '' );
	if ( '' === $erp7sync_secret ) {
		return $erp7sync_reply( array( 'success' => false, 'message' => 'Webhook secret is not configured' ), 403 );
	}

	$erp7sync_header_val = (string) $request->get_header( 'X-Odoo-Webhook-Secret' );
	$erp7sync_body       = $request->get_json_params();
	if ( ! is_array( $erp7sync_body ) ) {
		$erp7sync_body = (array) $request->get_body_params();
	}
	$erp7sync_body_val = isset( $erp7sync_body['webhook_secret'] ) ? (string) $erp7sync_body['webhook_secret'] : '';
	$erp7sync_provided = '' !== $erp7sync_header_val ? $erp7sync_header_val : $erp7sync_body_val;
	if ( '' === $erp7sync_provided || ! hash_equals( $erp7sync_secret, $erp7sync_provided ) ) {
		return $erp7sync_reply( array( 'success' => false, 'message' => 'Invalid or missing webhook secret' ), 403 );
	}

	// Authenticated. Only now may anything be logged or written.
	$erp7sync_logger = class_exists( 'ERP7Sync_Logger' ) ? new ERP7Sync_Logger() : null;

	$erp7sync_gate = erp7sync_stock_push_refusal();
	if ( '' !== $erp7sync_gate ) {
		// A rule in the merchant's Odoo is firing for something they have since
		// switched off. Said plainly rather than quietly discarded, so the
		// connector can stop pushing and the reason reaches a support log.
		if ( $erp7sync_logger ) {
			$erp7sync_logger->info(
				sprintf( erp7sync_log_text( 'Real-time stock push refused: %s' ), $erp7sync_gate ),
				'inventory'
			);
		}
		return $erp7sync_reply(
			array( 'success' => false, 'reason' => $erp7sync_gate, 'message' => 'Real-time stock is not enabled on this store.' ),
			409
		);
	}

	// A pushed quantity is applied even while a full inventory run is going on.
	//
	// This used to stand aside for erp7sync_product_flow_busy(), on the reasoning
	// that a batch run was about to publish the same figures anyway. That was
	// wrong in the one way that matters: part of what that helper reports is the
	// erp7sync_realtime_sync_running option, a flag known to stick — it has its
	// own watchdog for exactly that reason. A store carrying a stale flag got
	// HTTP 200 and "deferred" for every push, forever, so real-time stock was
	// silently dead and nothing said so. Found on a store whose flag had been
	// set for an hour with every queue row long completed.
	//
	// Applying regardless is safe: both paths write a figure read from the same
	// Odoo, through this same function, one product at a time, and the later
	// write wins. The worst case is a product briefly showing one Odoo figure
	// instead of another equally current one, which the next event or the next
	// scheduled run settles. A feature that quietly stops is much worse.

	$erp7sync_index = function_exists( 'erp7sync_index_inventory_bulk_callback' )
		? erp7sync_index_inventory_bulk_callback( isset( $erp7sync_body['data'] ) && is_array( $erp7sync_body['data'] ) ? $erp7sync_body['data'] : $erp7sync_body )
		: array( 'ok' => array(), 'err' => array(), 'notes' => array() );

	if ( function_exists( 'erp7sync_report_inventory_notes' ) ) {
		erp7sync_report_inventory_notes( isset( $erp7sync_body['data'] ) && is_array( $erp7sync_body['data'] ) ? $erp7sync_body['data'] : $erp7sync_body );
	}

	$erp7sync_ok = isset( $erp7sync_index['ok'] ) && is_array( $erp7sync_index['ok'] ) ? $erp7sync_index['ok'] : array();
	if ( empty( $erp7sync_ok ) ) {
		return $erp7sync_reply(
			array( 'success' => true, 'applied' => 0, 'failed' => 0, 'message' => 'Nothing to apply.' ),
			200
		);
	}

	erp7sync_prime_stock_push_maps( $erp7sync_ok );

	$erp7sync_applied = 0;
	$erp7sync_failed  = 0;
	$erp7sync_errors  = array();

	foreach ( $erp7sync_ok as $erp7sync_key => $erp7sync_record ) {
		$erp7sync_template_id = absint( $erp7sync_key );
		if ( ! $erp7sync_template_id || ! is_array( $erp7sync_record ) ) {
			continue;
		}

		// Stock only. A price is not what changed, and writing one from a stock
		// event would overwrite whatever the store's price settings decided.
		$erp7sync_result = function_exists( 'erp7sync_apply_inventory_sync_data' )
			? erp7sync_apply_inventory_sync_data( $erp7sync_template_id, $erp7sync_record, true, false )
			: new WP_Error( 'no_handler', 'Inventory apply handler unavailable' );

		if ( is_wp_error( $erp7sync_result ) ) {
			$erp7sync_failed++;
			$erp7sync_errors[ (string) $erp7sync_template_id ] = $erp7sync_result->get_error_code();
			continue;
		}
		$erp7sync_applied++;
	}

	if ( $erp7sync_logger ) {
		$erp7sync_logger->info(
			sprintf(
				/* translators: 1: number of products updated, 2: number that failed. */
				erp7sync_log_text( 'Real-time stock from Odoo: %1$d updated, %2$d failed' ),
				$erp7sync_applied,
				$erp7sync_failed
			),
			'inventory'
		);
	}

	return $erp7sync_reply(
		array(
			'success' => true,
			'applied' => $erp7sync_applied,
			'failed'  => $erp7sync_failed,
			'errors'  => $erp7sync_errors,
		),
		200
	);
}

/**
 * Why this store will not apply a pushed stock figure, if it will not.
 *
 * Three switches have to be on. The store's own master inventory switch and its
 * "Enable Stock Sync" choice both already decide whether stock from Odoo may
 * touch WooCommerce at all, and a push is still stock from Odoo — honouring
 * them is what keeps an upgraded store behaving as it did. The third is the
 * real-time switch itself, which is off until a merchant asks for it.
 *
 * @return string Empty when the push may be applied, else a short reason.
 */
function erp7sync_stock_push_refusal() {
	$erp7sync_on = static function ( $key, $default ) {
		return 'yes' === (string) erp7sync_get_setting( $key, $default );
	};

	if ( ! $erp7sync_on( 'realtime_stock_enabled', 'no' ) ) {
		return 'realtime_disabled';
	}
	if ( ! $erp7sync_on( 'inventory_sync_enabled', 'yes' ) ) {
		return 'inventory_sync_disabled';
	}
	if ( ! $erp7sync_on( 'product_import_update_stocks', 'no' ) ) {
		return 'stock_sync_disabled';
	}
	return '';
}

/**
 * Resolve every product and variation this push touches, in two queries.
 *
 * Left alone, the apply does four queries per template and four more per
 * variation, all inside the one request holding a PHP worker. These live in
 * functions-pro-webhooks.php, which the bootstrap skips entirely while the
 * retired Pro add-on is active — so their absence has to cost queries rather
 * than correctness, exactly as it does on the polled path.
 *
 * @param array $indexed Keyed template_id => Odoo record.
 * @return void
 */
function erp7sync_prime_stock_push_maps( array $indexed ) {
	if ( ! function_exists( 'erp7sync_prefetch_inventory_products' ) ) {
		return;
	}

	$erp7sync_template_ids = array();
	$erp7sync_variant_ids  = array();

	foreach ( $indexed as $erp7sync_key => $erp7sync_record ) {
		$erp7sync_tid = absint( $erp7sync_key );
		if ( $erp7sync_tid ) {
			$erp7sync_template_ids[] = $erp7sync_tid;
		}
		if ( ! is_array( $erp7sync_record ) || empty( $erp7sync_record['product_variants'] ) || ! is_array( $erp7sync_record['product_variants'] ) ) {
			continue;
		}
		foreach ( $erp7sync_record['product_variants'] as $erp7sync_variant ) {
			$erp7sync_vid = isset( $erp7sync_variant['id'] ) ? absint( $erp7sync_variant['id'] ) : 0;
			if ( $erp7sync_vid ) {
				$erp7sync_variant_ids[] = $erp7sync_vid;
			}
		}
	}

	if ( ! empty( $erp7sync_template_ids ) ) {
		erp7sync_prefetch_inventory_products( $erp7sync_template_ids );
	}
	if ( ! empty( $erp7sync_variant_ids ) && function_exists( 'erp7sync_prefetch_inventory_variations' ) ) {
		erp7sync_prefetch_inventory_variations( $erp7sync_variant_ids );
	}
}

/**
 * Say, in the merchant's own terms, why Odoo could not be set up.
 *
 * The connector answers with a short code. A merchant cannot act on
 * "odoo_version", but they can act on "your Odoo is version 16".
 *
 * @param string $code     The connector's reason code.
 * @param string $fallback The connector's own message, used when the code is new.
 * @return string
 */
function erp7sync_realtime_stock_reason_text( $code, $fallback = '' ) {
	switch ( (string) $code ) {
		case 'odoo_version':
			return __( 'Real-time stock needs Odoo 17 or newer — older versions cannot send webhooks. The scheduled sync keeps working.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		case 'no_automation':
			return __( 'Your Odoo does not have Automation Rules installed, so it has no way to tell the store when stock changes. Install the "Automation Rules" app in Odoo (Apps → search for Automation), then turn this on again. The scheduled sync keeps working meanwhile.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		case 'no_inventory':
			return __( 'This Odoo has no Inventory app, so it has no stock quantities to send.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		case 'missing_fields':
		case 'restricted_fields':
			return __( 'This Odoo will not share the stock fields that are needed. Ask whoever administers it to give the connector user access to Inventory.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		case 'odoo_refused':
			return __( 'Odoo refused to create the automation rule. The connector user usually needs Settings access to do that.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		case 'no_url':
			return __( 'The service could not build an address for your Odoo to send to. Please contact support.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		case 'subscription_required':
			return __( 'Real-time stock is part of the paid plan. The scheduled sync keeps working.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		case 'operator_approval_required':
			// Not a fault, and said so: the store's Odoo passed every check, and
			// the only thing left is us looking at it. A merchant who reads this
			// as a failure goes looking for something to fix in Odoo.
			return __( 'Your Odoo is ready, and your request for real-time stock has been sent. Real-time stock is switched on for one store at a time, so we look at each one before it starts pushing: we will be in touch, and after that you can turn it on and off here yourself. The scheduled sync keeps working meanwhile.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		case 'operator_refused':
			return __( 'Real-time stock was not enabled for this store. The scheduled sync keeps working.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
	}

	$fallback = trim( (string) $fallback );
	return '' !== $fallback
		? $fallback
		: __( 'Odoo could not be set up for real-time stock.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
}

/**
 * Where this store stands with real-time stock, as the service last said.
 *
 * Real-time stock is released store by store: the merchant presses the button,
 * their Odoo is checked, and if it passes and this store has not been allowed
 * yet, the service records the request and answers with 'operator_approval_required'.
 * That answer arrives once, inside an AJAX call — so it is kept here, or the
 * merchant's next page load would show them the button as though they had never
 * pressed it, with nothing saying a request is waiting.
 *
 * An option of its own rather than a setting: nobody configures this, the
 * service owns it, and it has no place on a settings screen's save handler.
 *
 * @return array{status:string,reason:string,asked_at:int}
 */
function erp7sync_realtime_stock_access() {
	$erp7sync_stored = get_option( 'erp7sync_realtime_stock_access', array() );
	if ( ! is_array( $erp7sync_stored ) ) {
		$erp7sync_stored = array();
	}
	return array(
		'status'   => isset( $erp7sync_stored['status'] ) ? (string) $erp7sync_stored['status'] : '',
		'reason'   => isset( $erp7sync_stored['reason'] ) ? (string) $erp7sync_stored['reason'] : '',
		'asked_at' => isset( $erp7sync_stored['asked_at'] ) ? (int) $erp7sync_stored['asked_at'] : 0,
	);
}

/**
 * Remember what the service last said about this store's access.
 *
 * @param string $status One of 'pending', 'refused', 'allowed' or '' to forget.
 * @param string $reason The words to show the merchant, when there are any.
 * @return void
 */
function erp7sync_set_realtime_stock_access( $status, $reason = '' ) {
	$status = (string) $status;
	if ( '' === $status ) {
		delete_option( 'erp7sync_realtime_stock_access' );
		return;
	}

	$erp7sync_before = erp7sync_realtime_stock_access();
	update_option(
		'erp7sync_realtime_stock_access',
		array(
			'status'   => $status,
			'reason'   => (string) $reason,
			// The date the request was first made, kept across presses so the
			// screen can say how long it has been waiting rather than resetting
			// the clock every time the merchant looks.
			'asked_at' => ( 'pending' === $status && $erp7sync_before['asked_at'] > 0 )
				? $erp7sync_before['asked_at']
				: time(),
		),
		false
	);
}

/**
 * What to tell the merchant under the button while the feature is off.
 *
 * Only the two states they have to act on, or wait through, say anything of
 * their own; every other state falls through to the normal description.
 *
 * @return string
 */
function erp7sync_realtime_stock_access_notice() {
	$erp7sync_access = erp7sync_realtime_stock_access();
	if ( 'pending' === $erp7sync_access['status'] ) {
		return erp7sync_realtime_stock_reason_text( 'operator_approval_required' );
	}
	if ( 'refused' === $erp7sync_access['status'] ) {
		$erp7sync_words = trim( $erp7sync_access['reason'] );
		return '' !== $erp7sync_words
			? sprintf(
				/* translators: %s: the reason the service gave, in its own words. */
				__( 'Real-time stock was not enabled for this store: %s The scheduled sync keeps working.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				$erp7sync_words
			)
			: erp7sync_realtime_stock_reason_text( 'operator_refused' );
	}
	return '';
}
