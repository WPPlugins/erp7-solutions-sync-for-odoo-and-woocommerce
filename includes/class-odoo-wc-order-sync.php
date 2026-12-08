<?php
/**
 * Order Sync Class
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Order Sync Class
 *
 * Handles synchronization of WooCommerce orders to Odoo.
 */
class ERP7Sync_Order_Sync {

	/**
	 * API handler instance.
	 *
	 * @var ERP7Sync_API
	 */
	private $api;

	/**
	 * Logger instance.
	 *
	 * @var ERP7Sync_Logger
	 */
	private $logger;

	/**
	 * Track if hooks have been registered to prevent duplicate registrations.
	 *
	 * @var bool
	 */
	public static $hooks_registered = false;

	/**
	 * Track orders currently being queued to prevent duplicate queueing.
	 *
	 * @var array
	 */
	private static $queuing_orders = array();

	/**
	 * Orders being sent to Odoo right now in this request, by id.
	 *
	 * @var array<int, bool>
	 */
	private static $sending_orders = array();

	/**
	 * Log a debug message when log level permits.
	 *
	 * @param string $message Log message.
	 */
	private function debug_log( $message ) {
		$this->logger->debug( $message, 'order_sync' );
	}

	/**
	 * Constructor.
	 */
	public function __construct() {
		// Odoo id column on the orders list. Deliberately before — and outside —
		// every sync-enabled branch below: an order that synced while the flow
		// was on still has an Odoo record worth linking to after it is switched
		// off, and the column is read-only either way.
		if ( is_admin() ) {
			// HPOS list table.
			add_filter( 'manage_woocommerce_page_wc-orders_columns', array( $this, 'add_odoo_id_column' ) );
			add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( $this, 'render_odoo_id_column' ), 10, 2 );
			// Legacy post-based list table.
			add_filter( 'manage_edit-shop_order_columns', array( $this, 'add_odoo_id_column' ) );
			add_action( 'manage_shop_order_posts_custom_column', array( $this, 'render_odoo_id_column' ), 10, 2 );

			// Beside the column that shows the link, the action that removes it.
			// Registered for both list tables for the same reason the column is:
			// a store may be on HPOS or still on posts, and the screen it is not
			// using simply never fires.
			add_filter( 'bulk_actions-woocommerce_page_wc-orders', array( $this, 'add_unlink_bulk_action' ) );
			add_filter( 'handle_bulk_actions-woocommerce_page_wc-orders', array( $this, 'handle_unlink_bulk_action' ), 10, 3 );
			add_filter( 'bulk_actions-edit-shop_order', array( $this, 'add_unlink_bulk_action' ) );
			add_filter( 'handle_bulk_actions-edit-shop_order', array( $this, 'handle_unlink_bulk_action' ), 10, 3 );
			add_action( 'admin_notices', array( $this, 'print_unlink_bulk_notice' ) );

			// The order's own screen. Products have had an Odoo panel for a
			// long time; orders never did, so the Odoo id an order is linked to
			// was visible in the list column and nowhere on the order itself.
			add_action( 'add_meta_boxes', array( $this, 'add_order_metabox' ) );
			add_action( 'wp_ajax_erp7sync_unlink_order', array( $this, 'ajax_unlink_order' ) );
			add_action( 'wp_ajax_erp7sync_relink_order', array( $this, 'ajax_relink_order' ) );
		}

		$this->api = new ERP7Sync_API();
		$this->logger = new ERP7Sync_Logger();

		// Only register hooks once (prevent duplicate registrations on multiple instantiations).
		if ( self::$hooks_registered ) {
			return;
		}

		// Check if order sync is enabled (support both new and old setting keys).
		$unified_settings = get_option( 'erp7sync_integration_settings', array() );
		$order_sync_enabled = ( $unified_settings['order_sync_enabled'] ?? $unified_settings['order_export_enabled'] ?? 'no' ) === 'yes';
		$order_wc_to_odoo_enabled = ( $unified_settings['order_wc_to_odoo_enabled'] ?? 'no' ) === 'yes';
		$order_auto_sync = ( $unified_settings['order_auto_sync'] ?? ( $order_sync_enabled ? 'yes' : 'no' ) ) === 'yes';
		// Backward compatibility: also check old auto_sync_orders setting.
		$auto_sync_orders = 'yes' === erp7sync_get_setting( 'auto_sync_orders', 'yes' );

		// Checkout hooks are registered whenever WC→Odoo is enabled — NOT gated on
		// "Enable Order Sync". "Export on Checkout" must work standalone (sync at
		// checkout only, no background auto-sync); the per-hook gating happens
		// inside queue_order_for_sync().
		if ( $order_wc_to_odoo_enabled ) {
			// Hook into order completion - use background processing.
			// IMPORTANT: Use woocommerce_thankyou (fires AFTER order received page loads) to avoid blocking checkout.
			add_action( 'woocommerce_thankyou', array( $this, 'queue_order_for_sync' ), 10, 1 );

			// Also hook into checkout completion events (some checkouts may not hit thankyou reliably)
			add_action( 'woocommerce_checkout_order_processed', array( $this, 'queue_order_for_sync' ), 10, 1 );

			// WooCommerce Blocks / Store API checkout (if available in this WC version)
			add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'queue_order_for_sync' ), 10, 1 );
		}

		if ( $order_sync_enabled && $order_wc_to_odoo_enabled && $order_auto_sync && $auto_sync_orders ) {
			// Also hook into order status changes for completed orders.
			add_action( 'woocommerce_order_status_changed', array( $this, 'sync_order_status_change' ), 10, 3 );


			// Fallback hook for admin status changes (WooCommerce 4.7.0+ bug workaround)
			// This hook fires when status is changed via admin edit page
			add_action( 'woocommerce_order_edit_status', array( $this, 'sync_order_status_change_admin' ), 10, 2 );

			// Additional fallback: save_post_shop_order for HPOS compatibility
			add_action( 'save_post_shop_order', array( $this, 'check_status_change_on_save' ), 20, 3 );

			// More aggressive hooks to catch status changes
			add_action( 'woocommerce_update_order', array( $this, 'check_status_change_on_update' ), 20, 2 );
			
			add_action( 'woocommerce_process_shop_order_meta', array( $this, 'check_status_change_on_process_meta' ), 50, 2 );

			// HPOS compatibility: Hook into order save for HPOS
			if ( function_exists( 'wc_get_container' ) && class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) ) {
				// Check if HPOS is enabled
				if ( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
					// HPOS: Hook into order save via different mechanism
					add_action( 'woocommerce_after_order_object_save', array( $this, 'check_status_change_hpos' ), 20, 1 );
					
					// Also hook into before save to capture old status
					add_action( 'woocommerce_before_order_object_save', array( $this, 'capture_status_before_save' ), 10, 1 );
				}
			}

			// Universal hook: Hook into order save regardless of HPOS status
			// NOTE: Only register if HPOS is NOT enabled, to avoid duplicate hooks
			if ( ! ( function_exists( 'wc_get_container' ) && class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) ) {
				add_action( 'woocommerce_before_order_object_save', array( $this, 'capture_status_before_save' ), 10, 1 );
				add_action( 'woocommerce_after_order_object_save', array( $this, 'check_status_change_after_save' ), 20, 1 );
			}

			// Also hook into the specific status transition hooks - these fire BEFORE woocommerce_order_status_changed
			add_action( 'woocommerce_order_status_processing', array( $this, 'handle_specific_status_change' ), 5, 2 );
			add_action( 'woocommerce_order_status_completed', array( $this, 'handle_specific_status_change' ), 5, 2 );
			add_action( 'woocommerce_order_status_pending', array( $this, 'handle_specific_status_change' ), 5, 2 );
			add_action( 'woocommerce_order_status_on-hold', array( $this, 'handle_specific_status_change' ), 5, 2 );
			add_action( 'woocommerce_order_status_cancelled', array( $this, 'handle_specific_status_change' ), 5, 2 );
			add_action( 'woocommerce_order_status_refunded', array( $this, 'handle_specific_status_change' ), 5, 2 );
			add_action( 'woocommerce_order_status_failed', array( $this, 'handle_specific_status_change' ), 5, 2 );

			// Hook into status transition hooks (these fire for specific transitions)
			add_action( 'woocommerce_order_status_pending_to_processing', array( $this, 'handle_status_transition' ), 10, 2 );
			add_action( 'woocommerce_order_status_pending_to_completed', array( $this, 'handle_status_transition' ), 10, 2 );
			add_action( 'woocommerce_order_status_processing_to_completed', array( $this, 'handle_status_transition' ), 10, 2 );
			add_action( 'woocommerce_order_status_on-hold_to_processing', array( $this, 'handle_status_transition' ), 10, 2 );
			add_action( 'woocommerce_order_status_on-hold_to_completed', array( $this, 'handle_status_transition' ), 10, 2 );

			// Hook into WooCommerce core AJAX status change (this is a WC action name, not a custom plugin prefix).
			add_action( 'wp_ajax_woocommerce_mark_order_status', array( $this, 'handle_ajax_status_change' ), 5 );

			// Hook into refunds if refund sync is enabled.
			$order_refund_sync_enabled = ( $unified_settings['order_refund_sync_enabled'] ?? 'no' ) === 'yes';
			if ( $order_refund_sync_enabled ) {
				add_action( 'woocommerce_order_refunded', array( $this, 'sync_order_refund' ), 10, 2 );
			}

			// When an already-synced order is updated (e.g. shipping/billing changed), queue to push new invoice/delivery contacts to Odoo.
			add_action( 'woocommerce_after_order_object_save', array( $this, 'maybe_queue_order_for_address_update' ), 30, 1 );

			// Log only once when hooks are first registered.
			self::$hooks_registered = true;

			// NOTE: We keep woocommerce_thankyou as the primary hook, but also listen to checkout processed hooks
			// because some gateways/flows may not land on the thankyou page.
		}
	}

	/**
	 * Orders waiting for the end of the request before they are queued.
	 *
	 * @var int[]
	 */
	private static $queue_after_request = array();

	/**
	 * Queue an order for export once the request that created it has finished.
	 *
	 * An order is saved before it is complete. The REST API saves a new order,
	 * then works out its totals, applies coupons and adds shipping, then saves
	 * again; an admin building an order by hand does much the same. Queuing on
	 * that first save exported an order with no discount line and shipping at
	 * 0 — 75.87 in Odoo for a 123.28 order (QA BUG-06) — and nothing sent the
	 * lines again. At shutdown the order is whole.
	 *
	 * @param int $order_id Order id.
	 * @return void
	 */
	public function queue_order_after_request( $order_id ) {
		$order_id = absint( $order_id );
		if ( ! $order_id ) {
			return;
		}
		// Asked now, not at shutdown: by then an order import has ended and
		// would no longer say so.
		if ( function_exists( 'erp7sync_order_export_blocked_reason' ) && '' !== erp7sync_order_export_blocked_reason( $order_id ) ) {
			return;
		}
		if ( empty( self::$queue_after_request ) ) {
			add_action( 'shutdown', array( $this, 'flush_queue_after_request' ), 5 );
		}
		self::$queue_after_request[ $order_id ] = $order_id;
	}

	/**
	 * Orders waiting for the end of the request (for tests and diagnostics).
	 *
	 * @return int[]
	 */
	public static function orders_waiting_for_request_end() {
		return array_values( self::$queue_after_request );
	}

	/**
	 * Queue the orders the request created, now that they are complete.
	 *
	 * Each is read again: by now it may have been exported by a status hook,
	 * moved to a status that is not exported, or still be a draft.
	 *
	 * @return void
	 */
	public function flush_queue_after_request() {
		$order_ids                 = self::$queue_after_request;
		self::$queue_after_request = array();
		remove_action( 'shutdown', array( $this, 'flush_queue_after_request' ), 5 );

		$allowed = get_option( 'erp7sync_export_order_status', array( 'processing', 'completed' ) );
		$allowed = is_array( $allowed ) ? $allowed : array( 'processing', 'completed' );
		foreach ( $order_ids as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				continue;
			}
			$status = $order->get_status();
			if ( in_array( $status, array( 'checkout-draft', 'auto-draft', 'draft' ), true ) || ! in_array( $status, $allowed, true ) ) {
				continue;
			}
			if ( '' !== (string) erp7sync_get_order_meta( $order, '_erp7sync_order_id', true )
				|| 'yes' === (string) erp7sync_get_order_meta( $order, '_erp7sync_synced', true ) ) {
				continue;
			}
			$this->queue_order_for_sync( $order_id );
		}
	}

	/**
	 * Count a live order into the export run it lands in.
	 *
	 * Once per order per run: the same order can be queued twice (its status
	 * hook and the end-of-request queue), and counting both read "1 exported,
	 * 0 skipped or failed (of 2 total)".
	 *
	 * An order that starts a run starts the count from 0. The "exported"
	 * counter is shared with the connector queue, which adds to it for every
	 * order it exports, so a live order after three queued exports logged
	 * "4 exported … (of 4 total)" (QA 19 Oct). An order that joins a run already
	 * going — Export Orders, the schedule, another live order — is added to it.
	 *
	 * @param int $order_id WooCommerce order id.
	 * @return void
	 */
	public static function count_order_into_export_run( $order_id ) {
		$order_id = (int) $order_id;
		$counted  = get_option( 'erp7sync_order_export_counted_ids', array() );
		$counted  = is_array( $counted ) ? $counted : array();
		if ( in_array( $order_id, $counted, true ) ) {
			return;
		}
		$running = function_exists( 'erp7sync_order_export_running' ) && erp7sync_order_export_running();
		if ( ! $running && empty( $counted ) ) {
			update_option( 'erp7sync_order_export_count', 0 );
			update_option( 'erp7sync_order_export_remaining', 0 );
			update_option( 'erp7sync_order_export_successful', 0 );
		}
		$counted[] = $order_id;
		update_option( 'erp7sync_order_export_counted_ids', $counted, false );
		update_option( 'erp7sync_order_export_count', 1 + (int) get_option( 'erp7sync_order_export_count', 0 ) );
		update_option( 'erp7sync_order_export_remaining', 1 + (int) get_option( 'erp7sync_order_export_remaining', 0 ) );
	}

	/**
	 * Queue order for background sync
	 *
	 * @param int  $order_id          Order ID.
	 * @param bool $for_address_update When true, allow already-synced orders to be queued so Odoo invoice/shipping contacts are updated.
	 */
	public function queue_order_for_sync( $order_id, $for_address_update = false ) {
		// The Store API checkout hook (block checkout) passes a WC_Order object;
		// the classic checkout and thank-you hooks pass an integer ID. Normalize
		// before the ID is used as an array key / transient name below.
		if ( is_object( $order_id ) && method_exists( $order_id, 'get_id' ) ) {
			$order_id = $order_id->get_id();
		}
		$order_id = absint( $order_id );
		if ( ! $order_id ) {
			return;
		}

		// Never queue an order that came from Odoo and is not linked to it yet:
		// that is how an imported order went back as a duplicate.
		if ( function_exists( 'erp7sync_order_export_blocked_reason' ) ) {
			$erp7sync_blocked = erp7sync_order_export_blocked_reason( $order_id );
			if ( '' !== $erp7sync_blocked ) {
				$this->logger->debug( "Order {$order_id} not queued for export: {$erp7sync_blocked}", 'order' );
				return;
			}
		}

		try {
			// Prevent duplicate queueing from multiple hooks firing simultaneously (same request).
			if ( isset( self::$queuing_orders[ $order_id ] ) ) {
				$this->logger->debug( "Order {$order_id} is already being queued, skipping duplicate call from hook: " . current_filter(), 'order' );
				return;
			}

			// Throttle: do not re-queue the same order within 60s to avoid DB log spam and duplicate jobs
			// when woocommerce_after_order_object_save fires repeatedly (e.g. after background processor saves).
			$throttle_key = 'erp7sync_queued_' . $order_id;
			if ( get_transient( $throttle_key ) ) {
				$this->logger->debug( "Order {$order_id} was already queued recently, skipping (throttle).", 'order' );
				return;
			}
			
			// Mark order as being queued (expires after 5 seconds to prevent stale locks)
			self::$queuing_orders[ $order_id ] = time();
			
			// Clean up old entries (older than 5 seconds)
			foreach ( self::$queuing_orders as $oid => $timestamp ) {
				if ( time() - $timestamp > 5 ) {
					unset( self::$queuing_orders[ $oid ] );
				}
			}
			
			$this->logger->debug( "Queue order for sync called for order ID: {$order_id}, Hook: " . current_filter(), 'order' );

			// Check if order sync is enabled (support both new and old setting keys).
			$unified_settings = get_option( 'erp7sync_integration_settings', array() );
			$order_sync_enabled = ( $unified_settings['order_sync_enabled'] ?? $unified_settings['order_export_enabled'] ?? 'no' ) === 'yes';
			$order_wc_to_odoo_enabled = ( $unified_settings['order_wc_to_odoo_enabled'] ?? 'no' ) === 'yes';
			$order_auto_sync = ( $unified_settings['order_auto_sync'] ?? ( $order_sync_enabled ? 'yes' : 'no' ) ) === 'yes';
			$auto_sync_orders = 'yes' === erp7sync_get_setting( 'auto_sync_orders', 'yes' );

			if ( ! $order_wc_to_odoo_enabled ) {
				$this->logger->debug( "WooCommerce → Odoo is disabled in Orders settings, skipping order {$order_id}", 'order' );
				unset( self::$queuing_orders[ $order_id ] );
				return;
			}

			$export_on_checkout = ( $unified_settings['order_export_on_checkout'] ?? 'no' ) === 'yes';
			$current_hook       = current_filter();

			$checkout_hooks = array(
				'woocommerce_thankyou',
				'woocommerce_checkout_order_processed',
				'woocommerce_store_api_checkout_order_processed',
			);

			$is_checkout_hook = in_array( $current_hook, $checkout_hooks, true );

			if ( $is_checkout_hook ) {
				// Checkout path: governed solely by "Export on Checkout" — it must
				// work even when background auto-sync is disabled.
				if ( ! $export_on_checkout ) {
					$this->logger->debug( "Export on checkout is disabled, skipping order {$order_id}", 'order' );
					unset( self::$queuing_orders[ $order_id ] );
					return;
				}
			} else {
				// Non-checkout paths (status changes, saves): require auto-sync.
				if ( ! $order_sync_enabled ) {
					$this->logger->debug( "Order sync is disabled in settings, skipping order {$order_id}", 'order' );
					unset( self::$queuing_orders[ $order_id ] );
					return;
				}
				if ( ! $order_auto_sync || ! $auto_sync_orders ) {
					$this->logger->debug( "Auto sync is disabled in settings, skipping order {$order_id}", 'order' );
					unset( self::$queuing_orders[ $order_id ] );
					return;
				}
			}

			// Basic validation.
			$order = wc_get_order( $order_id );
			if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
				$this->logger->error( sprintf( erp7sync_log_text( 'Invalid order ID: %s' ), $order_id ), 'order' );
				unset( self::$queuing_orders[ $order_id ] );
				return;
			}

			// Check order status against allowed statuses (skip for address-only update on already-synced orders).
			// Checkout hooks have their own user-facing status list ("Checkout Export
			// Statuses" on the Orders tab); other paths keep the general export list.
			$order_status = $order->get_status();
			$allowed_statuses = $is_checkout_hook
				? get_option( 'erp7sync_checkout_export_statuses', array( 'processing', 'completed' ) )
				: get_option( 'erp7sync_export_order_status', array( 'processing', 'completed' ) );

			if ( ! is_array( $allowed_statuses ) ) {
				$allowed_statuses = array( 'processing', 'completed' );
			}

			if ( ! $for_address_update && ! in_array( $order_status, $allowed_statuses, true ) ) {
				$this->logger->debug( "Order {$order_id} status '{$order_status}' is not in allowed " . ( $is_checkout_hook ? 'checkout ' : '' ) . 'export statuses: ' . implode( ', ', $allowed_statuses ), 'order' );
				unset( self::$queuing_orders[ $order_id ] );
				return;
			}

			// Outside the configured sync window? Never queue it.
			//
			// The bulk export filters by date when it selects orders, but a
			// live order arrives here one at a time from a checkout hook, so
			// without this an admin who set "sync from 1 September" would still
			// see older orders exported the moment anything touched them — a
			// status change, an address edit, a bulk action. The window has to
			// be enforced where orders enter the queue, not only where they are
			// selected in batches.
			if ( ! $for_address_update && function_exists( 'erp7sync_order_within_sync_window' ) ) {
				$erp7sync_order_date = $order->get_date_created();
				$erp7sync_order_ts   = $erp7sync_order_date ? $erp7sync_order_date->getTimestamp() : 0;
				if ( $erp7sync_order_ts && ! erp7sync_order_within_sync_window( $erp7sync_order_ts, 'export' ) ) {
					$this->logger->debug(
						sprintf( 'Order %d (%s) is outside the configured sync window; not queued.', $order_id, gmdate( 'Y-m-d', $erp7sync_order_ts ) ),
						'order'
					);
					unset( self::$queuing_orders[ $order_id ] );
					return;
				}
			}

			// Check if order is already queued or synced (skip this for address update so we can push new shipping/billing to Odoo).
			$odoo_order_id = erp7sync_get_order_meta( $order, '_erp7sync_order_id', true );
			if ( ! $for_address_update && ! empty( $odoo_order_id ) ) {
				$this->logger->debug( "Order {$order_id} already synced to Odoo (Odoo ID: {$odoo_order_id})", 'order' );
				unset( self::$queuing_orders[ $order_id ] );
				return;
			}

			if ( $for_address_update && empty( $odoo_order_id ) ) {
				$this->logger->debug( "Order {$order_id} has no Odoo ID, skipping address-update queue", 'order' );
				unset( self::$queuing_orders[ $order_id ] );
				return;
			}

			// Do not re-queue orders that recently failed (stops log/DB flood when sync keeps failing).
			$sync_error = erp7sync_get_order_meta( $order, '_erp7sync_sync_error', true );
			$sync_error_date = erp7sync_get_order_meta( $order, '_erp7sync_sync_error_date', true );
			if ( ! empty( $sync_error ) && ! empty( $sync_error_date ) ) {
				$failed_ago = erp7sync_seconds_since( $sync_error_date );
				if ( null !== $failed_ago && $failed_ago < 300 ) {
					$this->logger->debug( "Order {$order_id} recently failed sync, skipping re-queue for 5 minutes.", 'order' );
					unset( self::$queuing_orders[ $order_id ] );
					return;
				}
			}

			// Validate order has email before queueing (to prevent queueing invalid orders).
			$email = $order->get_billing_email();
			
			// Check if customer mapping is enabled and get mapped email
			$order_map_to_single_customer = ( $unified_settings['order_map_to_single_customer'] ?? 'no' ) === 'yes';
			$order_map_customer_by_tag = ( $unified_settings['order_map_customer_by_tag'] ?? 'no' ) === 'yes';
			
			// If mapping is enabled, try to get mapped email (same logic as sync so auto-queue and manual export behave the same).
			if ( ( $order_map_to_single_customer || $order_map_customer_by_tag ) && class_exists( 'ERP7Sync_API' ) ) {
				try {
					$api = new ERP7Sync_API();
					$reflection = new ReflectionClass( $api );
					$get_backend_method = $reflection->getMethod( 'get_backend' );
					$get_backend_method->setAccessible( true );
					$api_backend = $get_backend_method->invoke( $api );
					
					if ( $api_backend && method_exists( $api_backend, 'get_mapped_customer_email' ) ) {
						$mapped_email = $api_backend->get_mapped_customer_email( $order );
						if ( ! empty( $mapped_email ) && is_email( $mapped_email ) ) {
							$email = $mapped_email;
						}
					}
				} catch ( Exception $e ) {
					// If reflection fails, continue with original email
					$this->logger->debug( sprintf( 'Order %d: Could not access backend for email mapping: %s', $order_id, $e->getMessage() ), 'order' );
				}
			}

			// When "Map to single customer" (all orders) is on and billing email is empty, use the configured single-customer email so queueing is allowed (consistent with manual export).
			if ( ( empty( $email ) || ! is_email( $email ) ) && $order_map_to_single_customer ) {
				$order_single_customer_type = $unified_settings['order_single_customer_type'] ?? 'guest_only';
				$order_single_customer_email = $unified_settings['order_single_customer_email'] ?? '';
				if ( 'all' === $order_single_customer_type && ! empty( $order_single_customer_email ) && is_email( $order_single_customer_email ) ) {
					$email = $order_single_customer_email;
					$this->logger->debug( sprintf( 'Order %d: Using single-customer email for queue (billing empty)', $order_id ), 'order' );
				}
			}
			
			// Validate email before queueing
			if ( ( empty( $email ) || ! is_email( $email ) ) && ! erp7sync_order_goes_by_phone( $order, $email ) ) {
				$this->logger->warning( erp7sync_order_export_without_email() ? erp7sync_order_no_customer_message( $order_id ) : sprintf( erp7sync_log_text( 'Order %s has invalid or missing email, skipping queue. Email: %s' ), $order_id, ( $email ? $email : 'empty' ) ), 'order' );
				unset( self::$queuing_orders[ $order_id ] );
				return;
			}

			// For address update, use a separate throttle to avoid flooding when order is edited repeatedly.
			if ( $for_address_update ) {
				$address_throttle_key = 'erp7sync_address_update_queued_' . $order_id;
				if ( get_transient( $address_throttle_key ) ) {
					$this->logger->debug( "Order {$order_id} address update already queued recently, skipping", 'order' );
					unset( self::$queuing_orders[ $order_id ] );
					return;
				}
				set_transient( $address_throttle_key, 1, 60 );
			} else {
				set_transient( $throttle_key, 1, 60 );
			}

			// Queue for background processing.
			if ( ! class_exists( 'ERP7Sync_Order_Export' ) ) {
				$this->logger->error( erp7sync_log_text( 'Order export background processor not found' ), 'order' );
				unset( self::$queuing_orders[ $order_id ] );
				return;
			}

			$processor = new ERP7Sync_Order_Export();
			$processor->push_to_queue( $order_id );
			// A live order is part of the run it lands in, so the closing line
			// reads "1 exported … (of 1 total)".
			if ( ! $for_address_update ) {
				self::count_order_into_export_run( $order_id );
			}
			$processor->save()->dispatch();

			$this->logger->debug( "Order {$order_id} queued for background sync" . ( $for_address_update ? ' (address update)' : '' ) . " (Status: {$order_status})", 'order' );
			
			// Remove from queuing tracking after successful queue
			unset( self::$queuing_orders[ $order_id ] );

		} catch ( Throwable $e ) {
			// Throwable (not just Exception): this runs inside the customer's
			// checkout request — a TypeError here must never break a purchase.
			$this->logger->error( sprintf( erp7sync_log_text( 'Failed to queue order %s for sync: %s' ), $order_id, $e->getMessage() ), 'order' );
			// Remove from queuing tracking on error
			unset( self::$queuing_orders[ $order_id ] );
		}
	}

	/**
	 * When an already-synced order is saved (e.g. shipping or billing changed), queue it so Odoo invoice/delivery contacts are updated.
	 *
	 * @param WC_Order $order Order object.
	 */
	public function maybe_queue_order_for_address_update( $order ) {
		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			return;
		}

		$order_id = $order->get_id();
		if ( ! $order_id ) {
			return;
		}

		// Do not run when we are saving the order during our own sync (would re-queue unnecessarily).
		if ( 'yes' === erp7sync_get_order_meta( $order, '_erp7sync_syncing', true ) ) {
			return;
		}

		// Only push address updates for orders that are already in Odoo.
		$odoo_order_id = erp7sync_get_order_meta( $order, '_erp7sync_order_id', true );
		if ( empty( $odoo_order_id ) ) {
			return;
		}

		// Sending an order saves it, several times over.
		if ( isset( self::$sending_orders[ $order_id ] ) ) {
			return;
		}

		// Avoid re-queueing right after we synced (e.g. within last 60 seconds).
		$synced_ago = erp7sync_seconds_since( erp7sync_get_order_meta( $order, '_erp7sync_synced_date', true ) );
		if ( null !== $synced_ago && $synced_ago < 60 ) {
			return;
		}

		// Master switch: WC → Odoo must be enabled.
		$unified_settings = get_option( 'erp7sync_integration_settings', array() );
		$order_wc_to_odoo_enabled = ( $unified_settings['order_wc_to_odoo_enabled'] ?? 'no' ) === 'yes';
		if ( ! $order_wc_to_odoo_enabled ) {
			return;
		}

		// Saved is not changed. WooCommerce, other plugins and this one save orders
		// for their own reasons, and each save used to rewrite the order in Odoo.
		// An order sent before this was remembered has none, and is sent as before.
		$sent = (string) erp7sync_get_order_meta( $order, '_erp7sync_sent_fingerprint', true );
		if ( '' !== $sent && erp7sync_order_fingerprint( $order ) === $sent ) {
			return;
		}

		$this->logger->debug( "Order {$order_id}: address/order updated and already synced to Odoo; queuing to update invoice/shipping contacts", 'order' );
		$this->queue_order_for_sync( $order_id, true );
	}

	/**
	 * Sync a single order to Odoo.
	 *
	 * @param int $order_id Order ID.
	 * @return bool True on success, false on failure.
	 * @throws Exception If sync fails.
	 */
	public function sync_order( $order_id ) {
		$sending = absint( $order_id );

		self::$sending_orders[ $sending ] = true;
		try {
			return $this->sync_order_now( $order_id );
		} finally {
			unset( self::$sending_orders[ $sending ] );
		}
	}

	/**
	 * Sync a single order to Odoo. See sync_order().
	 *
	 * @param int $order_id Order ID.
	 * @return bool True on success, false on failure.
	 * @throws Exception If sync fails.
	 */
	private function sync_order_now( $order_id ) {
		$this->logger->debug( "Starting sync for order ID: {$order_id}", 'order' );

		// Validate order ID.
		if ( empty( $order_id ) || ! is_numeric( $order_id ) ) {
			$this->logger->error( erp7sync_log_text( 'Invalid order ID provided for sync' ), 'order' );
			return false;
		}

		$order_id = absint( $order_id );

		// As in queue_order_for_sync(): an order from Odoo without its link is
		// never exported. True, like the lock below, so callers count it as
		// skipped rather than failed.
		if ( function_exists( 'erp7sync_order_export_blocked_reason' ) ) {
			$erp7sync_blocked = erp7sync_order_export_blocked_reason( $order_id );
			if ( '' !== $erp7sync_blocked ) {
				$this->logger->info( sprintf( erp7sync_log_text( 'Order %s not exported: %s' ), $order_id, $erp7sync_blocked ), 'order' );
				return true;
			}
		}

		// Prevent multiple simultaneous sync attempts for the same order.
		$sync_lock_key = 'erp7sync_order_sync_' . $order_id;
		if ( get_transient( $sync_lock_key ) ) {
			$this->logger->debug( "Order {$order_id} sync already in progress, skipping", 'order' );
			return true; // Return true to avoid triggering errors.
		}

		// Set sync lock for 30 seconds to prevent rapid-fire syncs.
		set_transient( $sync_lock_key, true, 30 );

		// One export path at a time for a first export. A queued export (the
		// Export button, the scheduled run, a retry) creates the order through the
		// connector; this direct path creates it through the plugin. Run together,
		// each asks Odoo before the other's create has landed and both create: one
		// WooCommerce order became two Odoo orders in testing. Once the order has
		// an Odoo id this path only updates it, which cannot duplicate anything.
		if ( ! class_exists( 'ERP7Sync_Api_Queue' ) && function_exists( 'erp7sync_ensure_class' ) ) {
			erp7sync_ensure_class( 'ERP7Sync_Api_Queue' );
		}
		$erp7sync_this_order = class_exists( 'ERP7Sync_Api_Queue' ) ? wc_get_order( $order_id ) : false;
		if ( $erp7sync_this_order
			&& ! erp7sync_get_order_meta( $erp7sync_this_order, '_erp7sync_order_id', true )
			&& ( new ERP7Sync_Api_Queue() )->find_active_duplicate( ERP7Sync_Api_Queue::TYPE_ORDER_EXPORT, array( 'order_id' => $order_id ) ) ) {
			$this->logger->info( sprintf( erp7sync_log_text( 'Order %s: a queued export is already sending it to Odoo; skipping the direct export' ), $order_id ), 'order' );
			delete_transient( $sync_lock_key );
			return true;
		}

		// Master switch: do not export when WooCommerce → Odoo is disabled.
		$unified_settings = get_option( 'erp7sync_integration_settings', array() );
		$order_wc_to_odoo_enabled = ( $unified_settings['order_wc_to_odoo_enabled'] ?? 'no' ) === 'yes';
		if ( ! $order_wc_to_odoo_enabled ) {
			$this->logger->debug( "WooCommerce → Odoo is disabled in Orders settings, skipping sync for order {$order_id}", 'order' );
			delete_transient( $sync_lock_key );
			return false;
		}

		// Memory constraints are handled by background processes, not individual syncs.

		try {
			$order = wc_get_order( $order_id );

			if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
				throw new Exception( sprintf( 'Invalid order ID: %d', $order_id ) );
			}

			$order_status = $order->get_status();
			$this->logger->debug( "Processing order {$order_id} with status: {$order_status}", 'order' );

			// Basic order validation - similar to reference plugin approach.

			// Skip sync for orders that are still pending or failed — let them stabilize
			// first — UNLESS the merchant explicitly allowed that status in the
			// Checkout Export Statuses or Export Order Statuses settings. Their
			// selection must win over this safety default (e.g. exporting Pending
			// payment orders for bank-transfer stores).
			$erp7sync_unstable_statuses = array( 'pending', 'failed', 'cancelled' );
			if ( in_array( $order_status, $erp7sync_unstable_statuses, true ) ) {
				$erp7sync_user_allowed_statuses = array_merge(
					(array) get_option( 'erp7sync_checkout_export_statuses', array() ),
					(array) get_option( 'erp7sync_export_order_status', array() )
				);
				if ( ! in_array( $order_status, $erp7sync_user_allowed_statuses, true ) ) {
					$this->logger->debug( "Order {$order_id} has status '{$order_status}', skipping sync (not in allowed export statuses)", 'order' );
					delete_transient( $sync_lock_key );
					return true;
				}
			}

			// Check if order is excluded from sync.
			if ( 'yes' === erp7sync_get_order_meta( $order, '_exclude_from_odoo', true ) ) {
				$this->logger->debug( "Order {$order_id} excluded from sync", 'order' );
				delete_transient( $sync_lock_key );
				return true;
			}

			// Validate order has email (check mapped email first if settings are configured).
			$email = $order->get_billing_email();
			
			// Check if customer mapping is enabled and get mapped email
			$unified_settings = get_option( 'erp7sync_integration_settings', array() );
			$order_map_to_single_customer = ( $unified_settings['order_map_to_single_customer'] ?? 'no' ) === 'yes';
			$order_map_customer_by_tag = ( $unified_settings['order_map_customer_by_tag'] ?? 'no' ) === 'yes';
			
			// If mapping is enabled, try to get mapped email
			if ( $order_map_to_single_customer || $order_map_customer_by_tag ) {
				// Access backend using reflection (get_backend is private)
				try {
					$reflection = new ReflectionClass( $this->api );
					$get_backend_method = $reflection->getMethod( 'get_backend' );
					$get_backend_method->setAccessible( true );
					$api_backend = $get_backend_method->invoke( $this->api );
					
					if ( $api_backend && method_exists( $api_backend, 'get_mapped_customer_email' ) ) {
						$mapped_email = $api_backend->get_mapped_customer_email( $order );
						if ( ! empty( $mapped_email ) && is_email( $mapped_email ) ) {
							$email = $mapped_email;
							$this->logger->debug( sprintf( 'Order %d: Using mapped customer email for validation: %s (original: %s)', 
								$order_id, 
								$email,
								$order->get_billing_email()
							), 'order' );
						}
					}
				} catch ( Exception $e ) {
					// If reflection fails, log warning but continue with original email
					$this->logger->warning( sprintf( erp7sync_log_text( 'Order %d: Could not access backend for email mapping: %s' ), $order_id, $e->getMessage() ), 'order' );
				}
			}
			
			// Final validation: email must be valid, unless the order may go by its phone number.
			if ( ( empty( $email ) || ! is_email( $email ) ) && ! erp7sync_order_goes_by_phone( $order, $email ) ) {
				throw new Exception( erp7sync_order_export_without_email() ? erp7sync_order_no_customer_message( $order_id ) : sprintf( 'Order %d has invalid or missing email', $order_id ) );
			}

			// Validate order has items.
			$items = $order->get_items();
			if ( empty( $items ) ) {
				throw new Exception( sprintf( 'Order %d has no items', $order_id ) );
			}

			$this->logger->debug( "Order {$order_id} validation passed. Email: {$email}, Items: " . count( $items ), 'order' );

			// Sync customer first if exists (optimize: skip if already synced).
			// IMPORTANT: Only sync customer if customer export is enabled.
			$customer_id = $order->get_customer_id();
			if ( $customer_id && $customer_id > 0 ) {
				// Check customer export settings.
				// Try unified settings first, then fallback to direct option.
				$unified_settings = get_option( 'erp7sync_integration_settings', array() );
				$customer_export_enabled = ( $unified_settings['customer_export_enabled'] ?? get_option( 'erp7sync_customer_export_enabled', 'no' ) ) === 'yes';
				$export_guest_customers = ( $unified_settings['customer_export_guest'] ?? get_option( 'erp7sync_customer_export_guest', 'no' ) ) === 'yes';

				// Check if this is a guest customer.
				$is_guest = 0 === $order->get_customer_id() || ! $order->get_user();

				// DEBUG: Log the settings for troubleshooting.
				$this->logger->debug( "Customer sync check for order {$order_id}: customer_id={$customer_id}, is_guest=" . ( $is_guest ? 'yes' : 'no' ) . ', customer_export_enabled=' . ( $customer_export_enabled ? 'yes' : 'no' ) . ', export_guest_customers=' . ( $export_guest_customers ? 'yes' : 'no' ), 'order' );

				// Only sync if customer export is enabled.
				// For logged-in customers: only sync if customer_export_enabled is true.
				// For guest customers: only sync if customer_export_enabled is true AND export_guest_customers is true.
				if ( $customer_export_enabled ) {
					// For logged-in customers, always sync if export is enabled.
					// For guest customers, only sync if guest export is also enabled.
					if ( ! $is_guest || ( $is_guest && $export_guest_customers ) ) {
						try {
							// Check if customer is already synced to avoid redundant sync.
							$already_synced = 'yes' === erp7sync_get_user_meta( $customer_id, '_erp7sync_synced', true );
							$odoo_customer_id = erp7sync_get_user_meta( $customer_id, '_erp7sync_customer_id', true );

							if ( $already_synced && ! empty( $odoo_customer_id ) ) {
								$this->logger->debug( "Customer {$customer_id} already synced (Odoo ID: {$odoo_customer_id}), skipping customer sync for order {$order_id}", 'order' );
							} elseif ( class_exists( 'ERP7Sync_Customer_Sync' ) ) {
								$this->logger->debug( "Syncing customer {$customer_id} for order {$order_id}", 'order' );
								$customer_sync = new ERP7Sync_Customer_Sync();
								$customer_result = $customer_sync->sync_customer( $customer_id );
								if ( $customer_result ) {
									$this->logger->debug( "Customer {$customer_id} synced successfully for order {$order_id}", 'order' );
								} else {
									$this->logger->warning( sprintf( erp7sync_log_text( 'Customer %s sync returned false for order %s' ), $customer_id, $order_id ), 'order' );
								}
							}
						} catch ( Exception $e ) {
							$this->logger->warning( sprintf( erp7sync_log_text( 'Failed to sync customer %s for order %s: %s' ), $customer_id, $order_id, $e->getMessage() ), 'order' );
							// Continue with order sync even if customer sync fails.
						}
					} else {
						$this->logger->debug( "Guest customer export is disabled, skipping guest customer sync for order {$order_id}", 'order' );
					}
				} else {
					$this->logger->debug( "Customer export is disabled, skipping customer sync for order {$order_id}", 'order' );
				}
			} else {
				$this->logger->debug( "Order {$order_id} has no customer ID (guest checkout)", 'order' );
			}

			$this->logger->debug( "Sending order {$order_id} to connector server", 'order' );
			$result = $this->api->sync_order( $order );

			if ( is_wp_error( $result ) ) {
				$error_msg = $result->get_error_message();
				$this->logger->error( sprintf( erp7sync_log_text( 'API error for order %s: %s' ), $order_id, $error_msg ), 'order' );
				throw new Exception( $error_msg );
			}

			if ( isset( $result['success'] ) && $result['success'] ) {
				$odoo_order_id = isset( $result['data']['odoo_order_id'] ) ? $result['data']['odoo_order_id'] : 'unknown';

				// Batch all meta updates together and save once to avoid infinite loops
				// Use update_meta_data directly without save to prevent triggering hooks
				$order->update_meta_data( '_erp7sync_synced', 'yes' );
				$order->update_meta_data( '_erp7sync_synced_date', current_time( 'mysql' ) );

				if ( isset( $result['data']['odoo_order_id'] ) ) {
					$order->update_meta_data( '_erp7sync_order_id', sanitize_text_field( $result['data']['odoo_order_id'] ) );
				}

				// Store customer ID from order sync response (if provided).
				if ( isset( $result['data']['odoo_customer_id'] ) && $customer_id && $customer_id > 0 ) {
					$odoo_customer_id = absint( $result['data']['odoo_customer_id'] );
					erp7sync_update_user_meta( $customer_id, '_erp7sync_customer_id', $odoo_customer_id );
					erp7sync_update_user_meta( $customer_id, '_erp7sync_synced', 'yes' );
					erp7sync_update_user_meta( $customer_id, '_erp7sync_synced_date', current_time( 'mysql' ) );

					// Clear any previous customer sync errors.
					delete_user_meta( $customer_id, '_erp7sync_sync_error' );
					delete_user_meta( $customer_id, '_erp7sync_sync_error' );
					delete_user_meta( $customer_id, '_erp7sync_sync_error_date' );
					delete_user_meta( $customer_id, '_erp7sync_sync_error_date' );

					$this->logger->debug( "Stored Odoo customer ID {$odoo_customer_id} for customer {$customer_id} from order sync", 'order' );
				}

				// Clear any previous sync errors.
				$order->delete_meta_data( '_erp7sync_sync_error' );
				$order->delete_meta_data( '_erp7sync_sync_error' );
				$order->delete_meta_data( '_erp7sync_sync_error_date' );
				$order->delete_meta_data( '_erp7sync_sync_error_date' );

				// What was sent, so that the next save can tell whether it changed.
				// From the order as it was read for sending: a change made in the
				// shop meanwhile is not in it, and is sent.
				$order->update_meta_data( '_erp7sync_sent_fingerprint', erp7sync_order_fingerprint( $order ) );

				// Save all meta changes at once to avoid triggering hooks multiple times
				// Use a flag to prevent our hooks from processing during this save
				$order->update_meta_data( '_erp7sync_syncing', 'yes' );
				$order->save();
				$order->delete_meta_data( '_erp7sync_syncing' );
				$order->save(); // Final save to remove the flag

				// The connector's export creates the sale order only, so the
				// invoice settings are acted on here rather than never.
				if ( function_exists( 'erp7sync_invoice_exported_order' ) ) {
					erp7sync_invoice_exported_order( $order );
				}

				$this->logger->info( sprintf( erp7sync_log_text( 'Order %s synced successfully to Odoo (Odoo Order ID: %s)' ), $order_id, $odoo_order_id ), 'order' );
				delete_transient( $sync_lock_key );
				return true;
			} else {
				$error_msg = isset( $result['message'] ) ? $result['message'] : 'Unknown error';
				$this->logger->error( sprintf( erp7sync_log_text( 'Order sync failed for %s: %s' ), $order_id, $error_msg ), 'order' );
				throw new Exception( 'Sync failed: ' . $error_msg );
			}
		} catch ( Exception $e ) {
			$this->logger->error( sprintf( erp7sync_log_text( 'Order sync failed for %s: %s' ), $order_id, $e->getMessage() ), 'order' );
			if ( isset( $order ) && is_a( $order, 'WC_Order' ) ) {
				// Use update_meta_data directly to avoid infinite loops
				$order->update_meta_data( '_erp7sync_sync_error', sanitize_text_field( $e->getMessage() ) );
				$order->update_meta_data( '_erp7sync_sync_error_date', current_time( 'mysql' ) );
				$order->update_meta_data( '_erp7sync_syncing', 'yes' );
				$order->save();
				$order->delete_meta_data( '_erp7sync_syncing' );
				$order->save();
			}
			delete_transient( $sync_lock_key );
			return false;
		}
	}

	/**
	 * Sync order when status changes.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $old_status Old order status.
	 * @param string $new_status New order status.
	 */
	public function sync_order_status_change( $order_id, $old_status, $new_status ) {
		// Prevent duplicate processing if called multiple times
		static $processed = array();
		$key = $order_id . '_' . $old_status . '_' . $new_status;
		if ( isset( $processed[ $key ] ) ) {
			$this->debug_log( sprintf( '[ERP7 Sync] Order %d status change already processed, skipping duplicate', $order_id ) );
			return;
		}
		$processed[ $key ] = true;

		// Log immediately to ensure hook is firing - use multiple methods to ensure we catch it
		$this->debug_log( sprintf( '[ERP7 Sync] ========== ORDER STATUS CHANGE HOOK FIRED ==========' ) );
		$this->debug_log( sprintf( '[ERP7 Sync] Order ID: %d, Old Status: %s, New Status: %s', $order_id, $old_status, $new_status ) );
		$this->debug_log( sprintf( '[ERP7 Sync] Hook fired at: %s', current_time( 'mysql' ) ) );
		
		
		$this->logger->info( erp7sync_log_text( "========== ORDER STATUS CHANGE HOOK FIRED ==========" ), 'order' );
		$this->logger->info( sprintf( erp7sync_log_text( 'Order status changed for order %s: %s -> %s' ), $order_id, $old_status, $new_status ), 'order' );

		// Store previous status for next time (for save_post fallback)
		// Note: We don't save here to avoid infinite loops - the status will be saved by the hooks that detect changes
		$order = wc_get_order( $order_id );
		if ( $order && is_a( $order, 'WC_Order' ) ) {
			// Use update_meta_data without save to avoid triggering save hooks
			$order->update_meta_data( '_erp7sync_previous_status', $new_status );
			// Schedule save for later to avoid triggering hooks
			add_action( 'shutdown', function() use ( $order ) {
				if ( $order && is_a( $order, 'WC_Order' ) ) {
					$order->save();
				}
			}, 999 );
		}

		// A status that came from Odoo is not acted on in Odoo. The export is
		// held back during an import, but the steps below are not exports: they
		// invoice the order, pay its invoice or cancel it. Importing completed
		// orders would invoice every one that was sold in the shop. After
		// the previous status is stored above, so that a later save does not
		// find this change and take it for one made here.
		if ( function_exists( 'erp7sync_importing_orders' ) && erp7sync_importing_orders() > 0 ) {
			$this->logger->info( sprintf( erp7sync_log_text( 'Order %1$d: status %2$s came from Odoo, so nothing is sent back' ), $order_id, $new_status ), 'order' );
			return;
		}

		// Check if order sync is enabled (support both new and old setting keys).
		$unified_settings = get_option( 'erp7sync_integration_settings', array() );
		$this->debug_log( sprintf( '[ERP7 Sync] Unified settings keys: %s', implode( ', ', array_keys( $unified_settings ) ) ) );
		
		$order_sync_enabled = ( $unified_settings['order_sync_enabled'] ?? $unified_settings['order_export_enabled'] ?? 'no' ) === 'yes';
		$order_wc_to_odoo_enabled = ( $unified_settings['order_wc_to_odoo_enabled'] ?? 'no' ) === 'yes';
		$order_auto_sync = ( $unified_settings['order_auto_sync'] ?? ( $order_sync_enabled ? 'yes' : 'no' ) ) === 'yes';
		$auto_sync_orders = 'yes' === erp7sync_get_setting( 'auto_sync_orders', 'yes' );
		
		$this->debug_log( sprintf( '[ERP7 Sync] Settings check - order_sync_enabled: %s, order_wc_to_odoo_enabled: %s, order_auto_sync: %s, auto_sync_orders: %s', 
			$order_sync_enabled ? 'yes' : 'no',
			$order_wc_to_odoo_enabled ? 'yes' : 'no',
			$order_auto_sync ? 'yes' : 'no',
			$auto_sync_orders ? 'yes' : 'no'
		) );
		$this->logger->info( sprintf( erp7sync_log_text( 'Settings check - order_sync_enabled: %s, order_wc_to_odoo_enabled: %s, order_auto_sync: %s, auto_sync_orders: %s' ), 
			$order_sync_enabled ? 'yes' : 'no',
			$order_wc_to_odoo_enabled ? 'yes' : 'no',
			$order_auto_sync ? 'yes' : 'no',
			$auto_sync_orders ? 'yes' : 'no'
		), 'order' );

		if ( ! $order_sync_enabled || ! $order_wc_to_odoo_enabled || ! $order_auto_sync || ! $auto_sync_orders ) {
			$this->debug_log( sprintf( '[ERP7 Sync] Order sync is disabled, skipping status change sync for order %d', $order_id ) );
			$this->logger->info( sprintf( erp7sync_log_text( 'Order sync is disabled, skipping status change sync for order %s' ), $order_id ), 'order' );
			return;
		}

		// Cancelling in WooCommerce can cancel the sale order in Odoo.
		//
		// Handled before the export-status gate below, because `cancelled` is
		// deliberately not an export status: there is nothing to export, there
		// is something to undo. Without this the two systems simply disagreed —
		// the shop showed Cancelled while Odoo kept a confirmed, invoiced order
		// that someone would go on to fulfil.
		//
		// Off by default. Cancelling a confirmed order is not reversible from
		// here, and a shop that cancels routinely (fraud screening, address
		// checks) may not want Odoo following every one of them.
		if ( 'cancelled' === $new_status ) {
			$this->maybe_cancel_odoo_order( $order_id );
			return;
		}

		// Paying an invoice the order already has depends only on "mark invoice
		// paid" for this status — not on the export statuses below, and not on
		// what the status was before. Asked first, so neither gate can skip it.
		if ( function_exists( 'erp7sync_pay_existing_invoice_for_status' ) ) {
			$erp7sync_order_now = wc_get_order( $order_id );
			if ( $erp7sync_order_now && absint( erp7sync_get_order_meta( $erp7sync_order_now, '_erp7sync_invoice_id', true ) ) > 0 ) {
				$erp7sync_paid = erp7sync_pay_existing_invoice_for_status( $erp7sync_order_now, $new_status );
				$this->logger->info( sprintf( erp7sync_log_text( 'Order %1$d → %2$s: invoice payment: %3$s' ), $order_id, $new_status, $erp7sync_paid['reason'] ), 'order' );
			}
		}

		// Check allowed export statuses.
		$allowed_statuses = get_option( 'erp7sync_export_order_status', array( 'processing', 'completed' ) );
		if ( ! is_array( $allowed_statuses ) ) {
			$allowed_statuses = array( 'processing', 'completed' );
		}
		$this->debug_log( sprintf( '[ERP7 Sync] Allowed export statuses: %s', implode( ', ', $allowed_statuses ) ) );
		$this->logger->info( sprintf( erp7sync_log_text( 'Allowed export statuses: %s' ), implode( ', ', $allowed_statuses ) ), 'order' );

		// Only sync when status changes to an allowed status.
		if ( ! in_array( $new_status, $allowed_statuses, true ) ) {
			$this->debug_log( sprintf( '[ERP7 Sync] Order %d status "%s" is not in allowed export statuses, skipping sync', $order_id, $new_status ) );
			$this->logger->info( sprintf( erp7sync_log_text( 'Order %s status \'%s\' is not in allowed export statuses, skipping sync' ), $order_id, $new_status ), 'order' );
			return;
		}

		// When old status was also allowed (e.g. completed -> completed), avoid duplicate sync but still sync if order is not in Odoo yet.
		if ( in_array( $old_status, $allowed_statuses, true ) ) {
			$order = wc_get_order( $order_id );
			if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
				$this->debug_log( sprintf( '[ERP7 Sync] ERROR: Could not load order %d', $order_id ) );
				$this->logger->error( sprintf( erp7sync_log_text( 'Could not load order %d' ), $order_id ), 'order' );
				return;
			}

			$existing_odoo_order_id = erp7sync_get_order_meta( $order, '_erp7sync_order_id', true );
			$this->debug_log( sprintf( '[ERP7 Sync] Order %d Odoo order ID: %s', $order_id, $existing_odoo_order_id ? $existing_odoo_order_id : 'NOT FOUND' ) );

			if ( ! empty( $existing_odoo_order_id ) ) {
				// Order already in Odoo: skip full sync, only check invoice creation for this status.
				$this->debug_log( sprintf( '[ERP7 Sync] Skipping order %d full sync - status change between allowed statuses: %s -> %s', $order_id, $old_status, $new_status ) );
				$this->logger->info( sprintf( erp7sync_log_text( 'Skipping order %s full sync - status change between allowed statuses: %s -> %s' ), $order_id, $old_status, $new_status ), 'order' );
				$this->logger->info( sprintf( erp7sync_log_text( 'Order %s exists in Odoo (ID: %s), checking if invoice should be created for status \'%s\'' ), $order_id, $existing_odoo_order_id, $new_status ), 'order' );
				$this->maybe_create_invoice_for_status_change( $order, $new_status );
				return;
			}

			// Order has allowed status (e.g. completed) but is not in Odoo yet — queue so it syncs.
			$this->logger->info( sprintf( erp7sync_log_text( 'Order %s has allowed status \'%s\' but is not in Odoo yet. Queuing for export.' ), $order_id, $new_status ), 'order' );
			$this->queue_order_for_sync( $order_id );
			return;
		}

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			$this->debug_log( sprintf( '[ERP7 Sync] Order %d status changed to allowed status "%s", queuing for export', $order_id, $new_status ) );
		}
		// An order already in Odoo is not exported again — queuing it did
		// nothing — but its new status may still want an invoice.
		$erp7sync_existing = wc_get_order( $order_id );
		if ( $erp7sync_existing && '' !== (string) erp7sync_get_order_meta( $erp7sync_existing, '_erp7sync_order_id', true ) ) {
			$this->maybe_create_invoice_for_status_change( $erp7sync_existing, $new_status );
			return;
		}
		$this->logger->debug( "Order {$order_id} status changed to allowed status '{$new_status}', queuing for background export", 'order' );
		// Queue for background process so sync only runs in cron/export context, not inline on every status change.
		$this->queue_order_for_sync( $order_id );
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			$this->debug_log( sprintf( '[ERP7 Sync] ========== ORDER STATUS CHANGE HOOK COMPLETED ==========' ) );
		}
	}

	/**
	 * Check and create invoice for status change (when order already exists in Odoo).
	 *
	 * @param WC_Order $order Order object.
	 * @param string   $new_status New order status.
	 */
	private function maybe_create_invoice_for_status_change( $order, $new_status ) {
		$order_id = $order->get_id();
		$this->debug_log( sprintf( '[ERP7 Sync] ========== CHECKING INVOICE CREATION FOR STATUS CHANGE ==========' ) );
		$this->debug_log( sprintf( '[ERP7 Sync] Order %d: Checking invoice creation for status "%s"', $order_id, $new_status ) );
		$this->logger->info( sprintf( erp7sync_log_text( '========== CHECKING INVOICE CREATION FOR STATUS CHANGE ==========' ) ), 'order' );
		$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Checking invoice creation for status "%s"' ), $order_id, $new_status ), 'order' );
		
		// Skip invoice creation for orders imported from Odoo (they already exist in Odoo with invoices)
		$odoo_imported = erp7sync_get_order_meta( $order, '_erp7sync_imported', true );
		if ( 'yes' === $odoo_imported ) {
			$this->debug_log( sprintf( '[ERP7 Sync] Order %d: Skipping invoice creation - order was imported from Odoo', $order_id ) );
			$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Skipping invoice creation - order was imported from Odoo' ), $order_id ), 'order' );
			return;
		}

		// An order invoiced earlier only needs its invoice paid, which is
		// decided by "mark invoice paid", not by the statuses that create one.
		if ( absint( erp7sync_get_order_meta( $order, '_erp7sync_invoice_id', true ) ) > 0 && function_exists( 'erp7sync_pay_existing_invoice_for_status' ) ) {
			$erp7sync_paid = erp7sync_pay_existing_invoice_for_status( $order, $new_status );
			$this->logger->info( sprintf( erp7sync_log_text( 'Order %1$d: invoice already in Odoo; payment for "%2$s": %3$s' ), $order_id, $new_status, $erp7sync_paid['reason'] ), 'order' );
			return;
		}
		
		try {
			$unified_settings = get_option( 'erp7sync_integration_settings', array() );
			$this->debug_log( sprintf( '[ERP7 Sync] Order %d: Loaded unified settings, keys: %s', $order_id, implode( ', ', array_keys( $unified_settings ) ) ) );
			
			// Check if invoice creation is enabled
			$order_export_invoice = ( $unified_settings['order_export_invoice'] ?? 'no' ) === 'yes';
			$this->debug_log( sprintf( '[ERP7 Sync] Order %d: Invoice creation enabled setting: %s', $order_id, $order_export_invoice ? 'yes' : 'no' ) );
			$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Invoice creation enabled setting: %s' ), $order_id, $order_export_invoice ? 'yes' : 'no' ), 'order' );
			
			if ( ! $order_export_invoice ) {
				$this->debug_log( sprintf( '[ERP7 Sync] Order %d: Invoice creation is disabled in settings', $order_id ) );
				$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Invoice creation is disabled in settings' ), $order_id ), 'order' );
				return;
			}
			
			// Check if invoice should be created for this status
			$order_invoice_create_for = $unified_settings['order_invoice_create_for'] ?? array();
			$this->debug_log( sprintf( '[ERP7 Sync] Order %d: Invoice create for statuses: %s', $order_id, is_array( $order_invoice_create_for ) ? implode( ', ', $order_invoice_create_for ) : 'NOT ARRAY' ) );
			$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Invoice create for statuses: %s' ), $order_id, is_array( $order_invoice_create_for ) ? implode( ', ', $order_invoice_create_for ) : 'NOT ARRAY' ), 'order' );
			
			if ( empty( $order_invoice_create_for ) ) {
				$this->debug_log( sprintf( '[ERP7 Sync] Order %d: No statuses selected for invoice creation', $order_id ) );
				$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: No statuses selected for invoice creation' ), $order_id ), 'order' );
				return;
			}
			
			$status_key = 'wc-' . $new_status;
			$should_create_invoice = false;
			$status_found = false;
			
			if ( in_array( $status_key, $order_invoice_create_for, true ) ) {
				$should_create_invoice = true;
				$status_found = true;
				$this->debug_log( sprintf( '[ERP7 Sync] Order %d: Status key "%s" found in invoice create for list', $order_id, $status_key ) );
			} elseif ( in_array( $new_status, $order_invoice_create_for, true ) ) {
				$should_create_invoice = true;
				$status_found = true;
				$this->debug_log( sprintf( '[ERP7 Sync] Order %d: Status "%s" found in invoice create for list (without wc- prefix)', $order_id, $new_status ) );
			} else {
				$this->debug_log( sprintf( '[ERP7 Sync] Order %d: Status "%s" (key: "%s") NOT found in invoice create for list', $order_id, $new_status, $status_key ) );
			}
			
			if ( $should_create_invoice ) {
				$this->debug_log( sprintf( '[ERP7 Sync] Order %d: Invoice creation enabled for status "%s"', $order_id, $new_status ) );
				$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Invoice creation enabled for status "%s"' ), $order_id, $new_status ), 'order' );
			} else {
				$this->debug_log( sprintf( '[ERP7 Sync] Order %d: Status "%s" is not selected for invoice creation', $order_id, $new_status ) );
				$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Status "%s" is not selected for invoice creation' ), $order_id, $new_status ), 'order' );
				return;
			}
			
			// Check if invoice already exists
			$existing_invoice_id = erp7sync_get_order_meta( $order, '_erp7sync_invoice_id', true );
			$this->debug_log( sprintf( '[ERP7 Sync] Order %d: Existing invoice ID: %s', $order_id, $existing_invoice_id ? $existing_invoice_id : 'NONE' ) );
			
			if ( ! empty( $existing_invoice_id ) ) {
				$this->debug_log( sprintf( '[ERP7 Sync] Order %d: Invoice already exists in Odoo (Invoice ID: %d), skipping creation', $order_id, $existing_invoice_id ) );
				$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Invoice already exists in Odoo (Invoice ID: %d), skipping creation' ), $order_id, $existing_invoice_id ), 'order' );
				return;
			}
			
			// Get Odoo order ID
			$odoo_order_id = erp7sync_get_order_meta( $order, '_erp7sync_order_id', true );
			$this->debug_log( sprintf( '[ERP7 Sync] Order %d: Odoo order ID: %s', $order_id, $odoo_order_id ? $odoo_order_id : 'NOT FOUND' ) );
			
			if ( empty( $odoo_order_id ) ) {
				$this->debug_log( sprintf( '[ERP7 Sync] Order %d: Cannot create invoice - order does not exist in Odoo', $order_id ) );
				$this->logger->warning( sprintf( erp7sync_log_text( 'Order %d: Cannot create invoice - order does not exist in Odoo' ), $order_id ), 'order' );
				return;
			}
			
			// Use API to create invoice
			$this->debug_log( sprintf( '[ERP7 Sync] Order %d: Creating invoice in Odoo for status change to "%s"...', $order_id, $new_status ) );
			$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Creating invoice in Odoo for status change to "%s"...' ), $order_id, $new_status ), 'order' );
			
			// Get the API backend instance (JSON2) - use reflection to access private method
			try {
				$this->debug_log( sprintf( '[ERP7 Sync] Order %d: Attempting to get API backend via reflection...', $order_id ) );
				$reflection = new ReflectionClass( $this->api );
				$get_backend_method = $reflection->getMethod( 'get_backend' );
				$get_backend_method->setAccessible( true );
				$api_backend = $get_backend_method->invoke( $this->api );
				
				$this->debug_log( sprintf( '[ERP7 Sync] Order %d: API backend class: %s', $order_id, $api_backend ? get_class( $api_backend ) : 'NULL' ) );
				
				if ( $api_backend && method_exists( $api_backend, 'create_invoice_for_order' ) ) {
					$this->debug_log( sprintf( '[ERP7 Sync] Order %d: Calling create_invoice_for_order method...', $order_id ) );
					$result = $api_backend->create_invoice_for_order( $order, $odoo_order_id, $new_status );
					
					if ( is_wp_error( $result ) ) {
						$this->debug_log( sprintf( '[ERP7 Sync] Order %d: Failed to create invoice: %s', $order_id, $result->get_error_message() ) );
						$this->logger->error( sprintf( erp7sync_log_text( 'Order %d: Failed to create invoice: %s' ), $order_id, $result->get_error_message() ), 'order' );
					} else {
						$this->debug_log( sprintf( '[ERP7 Sync] Order %d: ✓ Invoice created successfully via status change', $order_id ) );
						$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: ✓ Invoice created successfully via status change' ), $order_id ), 'order' );
					}
				} else {
					$this->debug_log( sprintf( '[ERP7 Sync] Order %d: API backend does not support create_invoice_for_order method. Backend: %s', $order_id, $api_backend ? get_class( $api_backend ) : 'NULL' ) );
					$this->logger->error( sprintf( erp7sync_log_text( 'Order %d: API backend does not support create_invoice_for_order method' ), $order_id ), 'order' );
				}
			} catch ( Exception $e ) {
				$this->debug_log( sprintf( '[ERP7 Sync] Order %d: Exception while accessing API backend: %s', $order_id, $e->getMessage() ) );
				$this->logger->error( sprintf( erp7sync_log_text( 'Order %d: Failed to access API backend: %s' ), $order_id, $e->getMessage() ), 'order' );
			}
		} catch ( Exception $e ) {
			$this->debug_log( sprintf( '[ERP7 Sync] Order %d: Exception while creating invoice for status change: %s', $order_id, $e->getMessage() ) );
			$this->logger->error( sprintf( erp7sync_log_text( 'Order %d: Exception while creating invoice for status change: %s' ), $order_id, $e->getMessage() ), 'order' );
		}
		
		$this->debug_log( sprintf( '[ERP7 Sync] ========== INVOICE CREATION CHECK COMPLETED ==========' ) );
	}

	/**
	 * Fallback hook for admin status changes (WooCommerce 4.7.0+ bug workaround).
	 * This hook may fire when status is changed via admin edit page.
	 * Note: This hook may not exist in all WooCommerce versions.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $new_status New order status.
	 */
	public function sync_order_status_change_admin( $order_id, $new_status ) {
		$this->debug_log( sprintf( '[ERP7 Sync] ========== ADMIN STATUS CHANGE HOOK FIRED (woocommerce_order_edit_status) ==========' ) );
		$this->debug_log( sprintf( '[ERP7 Sync] Order ID: %d, New Status: %s', $order_id, $new_status ) );
		
		
		$order = wc_get_order( $order_id );
		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			$this->debug_log( sprintf( '[ERP7 Sync] Could not load order %d', $order_id ) );
			return;
		}

		// Get the previous status from order meta (we store it)
		$old_status = erp7sync_get_order_meta( $order, '_erp7sync_previous_status', true );
		
		// If no previous status stored, try to get from WooCommerce's status transition
		if ( empty( $old_status ) ) {
			// Check if order has status_transition property (set during set_status)
			if ( isset( $order->status_transition ) && ! empty( $order->status_transition['from'] ) ) {
				$old_status = $order->status_transition['from'];
				$this->debug_log( sprintf( '[ERP7 Sync] Got old status from status_transition: %s', $old_status ) );
			} else {
				// Last resort: use current status (but this means no real change detected)
				$current_status = $order->get_status();
				if ( $current_status === $new_status ) {
					$this->debug_log( sprintf( '[ERP7 Sync] WARNING: Cannot determine old status for order %d, status appears unchanged', $order_id ) );
					return; // Don't process if we can't determine old status
				}
				$old_status = $current_status;
				$this->debug_log( sprintf( '[ERP7 Sync] Using current status as old status fallback: %s', $old_status ) );
			}
		}

		// Don't process if old and new are the same
		if ( $old_status === $new_status ) {
			$this->debug_log( sprintf( '[ERP7 Sync] Status unchanged (%s -> %s), skipping', $old_status, $new_status ) );
			return;
		}

		$this->debug_log( sprintf( '[ERP7 Sync] Admin status change: %s -> %s', $old_status, $new_status ) );
		
		// Update stored status for next time - use update_meta_data without save to avoid infinite loop
		$order->update_meta_data( '_erp7sync_previous_status', $new_status );
		// Schedule save for later to avoid triggering hooks
		add_action( 'shutdown', function() use ( $order ) {
			if ( $order && is_a( $order, 'WC_Order' ) ) {
				$order->save();
			}
		}, 999 );
		
		// Call the main status change handler
		$this->sync_order_status_change( $order_id, $old_status, $new_status );
	}

	/**
	 * Fallback hook for save_post to catch status changes (HPOS compatibility).
	 *
	 * @param int      $post_id Post ID.
	 * @param WP_Post  $post Post object.
	 * @param bool     $update Whether this is an update.
	 */
	public function check_status_change_on_save( $post_id, $post, $update ) {
		// Log that this hook fired
		$this->debug_log( sprintf( '[ERP7 Sync] save_post_shop_order hook fired for post %d, update: %s', $post_id, $update ? 'yes' : 'no' ) );
		

		// Only process updates, not new posts
		if ( ! $update ) {
			return;
		}

		// Skip autosaves
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			$this->debug_log( sprintf( '[ERP7 Sync] Skipping autosave for post %d', $post_id ) );
			return;
		}

		// Only process shop_order post type
		if ( 'shop_order' !== $post->post_type ) {
			return;
		}

		$order = wc_get_order( $post_id );
		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			$this->debug_log( sprintf( '[ERP7 Sync] Could not load order %d in save_post hook', $post_id ) );
			return;
		}

		// Get current status
		$new_status = $order->get_status();
		$this->debug_log( sprintf( '[ERP7 Sync] save_post: Order %d current status: %s', $post_id, $new_status ) );
		
		// Get previous status from meta (we store it)
		$old_status = erp7sync_get_order_meta( $order, '_erp7sync_previous_status', true );
		$this->debug_log( sprintf( '[ERP7 Sync] save_post: Order %d previous status: %s', $post_id, $old_status ? $old_status : 'NONE' ) );
		
		// If no previous status stored, this might be the first time - skip to avoid false positives
		if ( empty( $old_status ) ) {
			// Store current status for next time - use update_meta_data without save to avoid infinite loop
			$order->update_meta_data( '_erp7sync_previous_status', $new_status );
			// Schedule save for later to avoid triggering hooks
			add_action( 'shutdown', function() use ( $order ) {
				if ( $order && is_a( $order, 'WC_Order' ) ) {
					$order->save();
				}
			}, 999 );
			$this->debug_log( sprintf( '[ERP7 Sync] save_post: Order %d - no previous status, storing current status for next time', $post_id ) );
			return;
		}

		// Check if status actually changed
		if ( $old_status === $new_status ) {
			$this->debug_log( sprintf( '[ERP7 Sync] save_post: Order %d - status unchanged (%s)', $post_id, $new_status ) );
			return; // No change
		}

		$this->debug_log( sprintf( '[ERP7 Sync] ========== SAVE_POST STATUS CHANGE DETECTED (FALLBACK) ==========' ) );
		$this->debug_log( sprintf( '[ERP7 Sync] Order ID: %d, Old Status: %s, New Status: %s', $post_id, $old_status, $new_status ) );

		// Update stored status - use update_meta_data without save to avoid infinite loop
		$order->update_meta_data( '_erp7sync_previous_status', $new_status );
		// Schedule save for later to avoid triggering hooks
		add_action( 'shutdown', function() use ( $order ) {
			if ( $order && is_a( $order, 'WC_Order' ) ) {
				$order->save();
			}
		}, 999 );

		// Call the main status change handler
		$this->sync_order_status_change( $post_id, $old_status, $new_status );
	}

	/**
	 * Fallback hook for woocommerce_update_order to catch status changes.
	 *
	 * @param int      $order_id Order ID.
	 * @param WC_Order $order Order object.
	 */
	public function check_status_change_on_update( $order_id, $order ) {
		// Only process in admin
		if ( ! is_admin() ) {
			return;
		}

		// Prevent infinite loop
		static $processing_update = array();
		if ( isset( $processing_update[ $order_id ] ) ) {
			return;
		}
		$processing_update[ $order_id ] = true;

		$this->debug_log( sprintf( '[ERP7 Sync] ========== woocommerce_update_order HOOK FIRED ==========' ) );
		$this->debug_log( sprintf( '[ERP7 Sync] Order ID: %d', $order_id ) );
		

		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			unset( $processing_update[ $order_id ] );
			return;
		}

		$new_status = $order->get_status();
		$old_status = $order->get_meta( '_erp7sync_previous_status', true );

		if ( empty( $old_status ) || $old_status === $new_status ) {
			// Store current status for next time - use update_meta_data without save
			$order->update_meta_data( '_erp7sync_previous_status', $new_status );
			// Schedule save for later to avoid triggering hooks
			add_action( 'shutdown', function() use ( $order ) {
				if ( $order && is_a( $order, 'WC_Order' ) ) {
					$order->save();
				}
			}, 999 );
			unset( $processing_update[ $order_id ] );
			return;
		}

		$this->debug_log( sprintf( '[ERP7 Sync] UPDATE HOOK: Status change detected %s -> %s', $old_status, $new_status ) );
		// Use update_meta_data without save to avoid infinite loop
		$order->update_meta_data( '_erp7sync_previous_status', $new_status );
		// Schedule save for later to avoid triggering hooks
		add_action( 'shutdown', function() use ( $order ) {
			if ( $order && is_a( $order, 'WC_Order' ) ) {
				$order->save();
			}
		}, 999 );
		
		unset( $processing_update[ $order_id ] );
		$this->sync_order_status_change( $order_id, $old_status, $new_status );
	}

	/**
	 * Fallback hook for woocommerce_process_shop_order_meta to catch status changes.
	 *
	 * @param int $post_id Post ID.
	 * @param WP_Post $post Post object.
	 */
	public function check_status_change_on_process_meta( $post_id, $post ) {
		// Only process shop_order post type
		if ( 'shop_order' !== $post->post_type ) {
			return;
		}

		$this->debug_log( sprintf( '[ERP7 Sync] ========== woocommerce_process_shop_order_meta HOOK FIRED ==========' ) );
		$this->debug_log( sprintf( '[ERP7 Sync] Order ID: %d', $post_id ) );
		

		$order = wc_get_order( $post_id );
		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			return;
		}

		$new_status = $order->get_status();
		$old_status = erp7sync_get_order_meta( $order, '_erp7sync_previous_status', true );

		if ( empty( $old_status ) || $old_status === $new_status ) {
			// Store current status for next time - use update_meta_data without save to avoid infinite loop
			$order->update_meta_data( '_erp7sync_previous_status', $new_status );
			// Schedule save for later to avoid triggering hooks
			add_action( 'shutdown', function() use ( $order ) {
				if ( $order && is_a( $order, 'WC_Order' ) ) {
					$order->save();
				}
			}, 999 );
			return;
		}

		$this->debug_log( sprintf( '[ERP7 Sync] PROCESS META HOOK: Status change detected %s -> %s', $old_status, $new_status ) );
		// Use update_meta_data without save to avoid infinite loop
		$order->update_meta_data( '_erp7sync_previous_status', $new_status );
		// Schedule save for later to avoid triggering hooks
		add_action( 'shutdown', function() use ( $order ) {
			if ( $order && is_a( $order, 'WC_Order' ) ) {
				$order->save();
			}
		}, 999 );
		$this->sync_order_status_change( $post_id, $old_status, $new_status );
	}

	/**
	 * Capture status before order save (HPOS and universal).
	 *
	 * @param WC_Order $order Order object.
	 */
	public function capture_status_before_save( $order ) {
		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			return;
		}

		$order_id = $order->get_id();
		if ( ! $order_id ) {
			return; // New order, not saved yet
		}

		// Skip if order is being synced (to prevent infinite loops)
		if ( 'yes' === $order->get_meta( '_erp7sync_syncing', true ) ) {
			return;
		}

		// Prevent infinite loop - use update_meta_data without save to avoid triggering hooks again
		static $processing = array();
		if ( isset( $processing[ $order_id ] ) ) {
			return;
		}
		$processing[ $order_id ] = true;

		// Store current status before save - use update_meta_data directly to avoid triggering save hooks
		$current_status = $order->get_status();
		$order->update_meta_data( '_erp7sync_status_before_save', $current_status );
		// Don't call save() here - it will be saved by WooCommerce
		$this->debug_log( sprintf( '[ERP7 Sync] BEFORE SAVE: Order %d, Status: %s', $order_id, $current_status ) );
		
		unset( $processing[ $order_id ] );
	}

	/**
	 * HPOS fallback: Hook into woocommerce_after_order_object_save for HPOS compatibility.
	 *
	 * @param WC_Order $order Order object.
	 */
	public function check_status_change_hpos( $order ) {
		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			return;
		}

		$order_id = $order->get_id();
		
		// Skip if order is being synced (to prevent infinite loops)
		if ( 'yes' === $order->get_meta( '_erp7sync_syncing', true ) ) {
			return;
		}
		
		// Prevent duplicate processing - use timestamp to auto-expire after 2 seconds
		static $processing_hpos = array();
		$current_time = time();
		
		// Clean up old entries (older than 2 seconds)
		foreach ( $processing_hpos as $oid => $timestamp ) {
			if ( $current_time - $timestamp > 2 ) {
				unset( $processing_hpos[ $oid ] );
			}
		}
		
		// Check if already processing this order
		if ( isset( $processing_hpos[ $order_id ] ) ) {
			return;
		}
		$processing_hpos[ $order_id ] = $current_time;

		// Early check: If order is already synced, skip immediately without logging
		$existing_odoo_order_id = erp7sync_get_order_meta( $order, '_erp7sync_order_id', true );
		if ( ! empty( $existing_odoo_order_id ) ) {
			// Only log once per order per minute to reduce log spam
			$log_key = 'erp7sync_hpos_synced_log_' . $order_id;
			$last_logged = get_transient( $log_key );
			if ( false === $last_logged ) {
				$this->logger->debug( sprintf( 'Order %d: Already synced to Odoo (ID: %s), skipping queue in check_status_change_hpos', $order_id, $existing_odoo_order_id ), 'order' );
				set_transient( $log_key, true, 60 ); // Log max once per minute
			}
			unset( $processing_hpos[ $order_id ] );
			return;
		}

		$new_status = $order->get_status();
		$old_status = $order->get_meta( '_erp7sync_status_before_save', true );
		
		if ( empty( $old_status ) ) {
			$old_status = $order->get_meta( '_erp7sync_previous_status', true );
		}

		if ( empty( $old_status ) || $old_status === $new_status ) {
			// NEW ORDER / FIRST SAVE CASE:
			// Orders created in wp-admin often don't have a "status change" event yet, so they never get queued.
			// If the order is not synced and is already in an allowed export status, queue it now.
			
			// Reload order from database to avoid cache/stale data issues
			$fresh_order = wc_get_order( $order_id );
			if ( ! $fresh_order || ! is_a( $fresh_order, 'WC_Order' ) ) {
				unset( $processing_hpos[ $order_id ] );
				return;
			}
			
			// Double-check synced status after reload
			$existing_odoo_order_id = erp7sync_get_order_meta( $fresh_order, '_erp7sync_order_id', true );
			$odoo_synced = erp7sync_get_order_meta( $fresh_order, '_erp7sync_synced', true );
			
			// Only queue if order is truly not synced (no Odoo ID AND not marked as synced)
			if ( empty( $existing_odoo_order_id ) && 'yes' !== $odoo_synced ) {
				$unified_settings = get_option( 'erp7sync_integration_settings', array() );
				$order_sync_enabled = ( $unified_settings['order_sync_enabled'] ?? $unified_settings['order_export_enabled'] ?? 'no' ) === 'yes';
				$order_auto_sync = ( $unified_settings['order_auto_sync'] ?? ( $order_sync_enabled ? 'yes' : 'no' ) ) === 'yes';
				$auto_sync_orders = 'yes' === erp7sync_get_setting( 'auto_sync_orders', 'yes' );

				if ( $order_sync_enabled && $order_auto_sync && $auto_sync_orders ) {
					$allowed_statuses = get_option( 'erp7sync_export_order_status', array( 'processing', 'completed' ) );
					if ( ! is_array( $allowed_statuses ) ) {
						$allowed_statuses = array( 'processing', 'completed' );
					}

					if ( in_array( $new_status, $allowed_statuses, true ) ) {
						$this->logger->debug( sprintf( 'Order %d: First save detected with allowed status "%s" and not yet synced. Queuing for export once the request has finished building it.', $order_id, $new_status ), 'order' );
						$this->queue_order_after_request( $order_id );
					}
				}
			}

			// Use update_meta_data without save to avoid infinite loop
			$order->update_meta_data( '_erp7sync_previous_status', $new_status );
			$order->delete_meta_data( '_erp7sync_status_before_save' );
			// Schedule save for later to avoid triggering hooks
			add_action( 'shutdown', function() use ( $order ) {
				if ( $order && is_a( $order, 'WC_Order' ) ) {
					$order->save();
				}
			}, 999 );
			unset( $processing_hpos[ $order_id ] );
			return;
		}

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			$this->debug_log( sprintf( '[ERP7 Sync] HPOS HOOK: Status change detected %s -> %s', $old_status, $new_status ) );
		}
		// Use update_meta_data without save to avoid infinite loop
		$order->update_meta_data( '_erp7sync_previous_status', $new_status );
		$order->delete_meta_data( '_erp7sync_status_before_save' );
		// Schedule save for later to avoid triggering hooks
		add_action( 'shutdown', function() use ( $order ) {
			if ( $order && is_a( $order, 'WC_Order' ) ) {
				$order->save();
			}
		}, 999 );
		
		unset( $processing_hpos[ $order_id ] );
		$this->sync_order_status_change( $order_id, $old_status, $new_status );
	}

	/**
	 * Universal hook: Check status change after order save.
	 *
	 * @param WC_Order $order Order object.
	 */
	public function check_status_change_after_save( $order ) {
		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			return;
		}

		$order_id = $order->get_id();
		if ( ! $order_id ) {
			return;
		}

		// Skip if order is being synced (to prevent infinite loops)
		if ( 'yes' === $order->get_meta( '_erp7sync_syncing', true ) ) {
			return;
		}

		// Prevent infinite loop
		static $processing_after = array();
		if ( isset( $processing_after[ $order_id ] ) ) {
			return;
		}
		$processing_after[ $order_id ] = true;

		$this->debug_log( sprintf( '[ERP7 Sync] ========== AFTER ORDER SAVE HOOK FIRED ==========' ) );
		$this->debug_log( sprintf( '[ERP7 Sync] Order ID: %d', $order_id ) );
		

		$new_status = $order->get_status();
		$old_status = $order->get_meta( '_erp7sync_status_before_save', true );
		
		if ( empty( $old_status ) ) {
			$old_status = $order->get_meta( '_erp7sync_previous_status', true );
		}

		if ( empty( $old_status ) || $old_status === $new_status ) {
			// For first save or no status change, check if order needs to be queued
			// Reload order from database to avoid cache/stale data issues
			$fresh_order = wc_get_order( $order_id );
			if ( $fresh_order && is_a( $fresh_order, 'WC_Order' ) ) {
				$existing_odoo_order_id = erp7sync_get_order_meta( $fresh_order, '_erp7sync_order_id', true );
				$odoo_synced = erp7sync_get_order_meta( $fresh_order, '_erp7sync_synced', true );
				
				// Only queue if order is truly not synced (no Odoo ID AND not marked as synced)
				if ( empty( $existing_odoo_order_id ) && 'yes' !== $odoo_synced ) {
					$unified_settings = get_option( 'erp7sync_integration_settings', array() );
					$order_sync_enabled = ( $unified_settings['order_sync_enabled'] ?? $unified_settings['order_export_enabled'] ?? 'no' ) === 'yes';
					$order_auto_sync = ( $unified_settings['order_auto_sync'] ?? ( $order_sync_enabled ? 'yes' : 'no' ) ) === 'yes';
					$auto_sync_orders = 'yes' === erp7sync_get_setting( 'auto_sync_orders', 'yes' );

					if ( $order_sync_enabled && $order_auto_sync && $auto_sync_orders ) {
						$allowed_statuses = get_option( 'erp7sync_export_order_status', array( 'processing', 'completed' ) );
						if ( ! is_array( $allowed_statuses ) ) {
							$allowed_statuses = array( 'processing', 'completed' );
						}

						if ( in_array( $new_status, $allowed_statuses, true ) ) {
							$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: First save detected in check_status_change_after_save with allowed status "%s" and not yet synced. Queuing for export once the request has finished building it.' ), $order_id, $new_status ), 'order' );
							$this->queue_order_after_request( $order_id );
						}
					}
				}
			}
			
			// Use update_meta_data without save to avoid infinite loop
			$order->update_meta_data( '_erp7sync_previous_status', $new_status );
			$order->delete_meta_data( '_erp7sync_status_before_save' );
			// Schedule save for later to avoid triggering hooks
			add_action( 'shutdown', function() use ( $order ) {
				if ( $order && is_a( $order, 'WC_Order' ) ) {
					$order->save();
				}
			}, 999 );
			unset( $processing_after[ $order_id ] );
			return;
		}

		$this->debug_log( sprintf( '[ERP7 Sync] AFTER SAVE HOOK: Status change detected %s -> %s', $old_status, $new_status ) );
		// Use update_meta_data without save to avoid infinite loop
		$order->update_meta_data( '_erp7sync_previous_status', $new_status );
		$order->delete_meta_data( '_erp7sync_status_before_save' );
		// Schedule save for later to avoid triggering hooks
		add_action( 'shutdown', function() use ( $order ) {
			if ( $order && is_a( $order, 'WC_Order' ) ) {
				$order->save();
			}
		}, 999 );
		
		unset( $processing_after[ $order_id ] );
		$this->sync_order_status_change( $order_id, $old_status, $new_status );
	}

	/**
	 * Handle specific status change hooks (woocommerce_order_status_*).
	 *
	 * @param int      $order_id Order ID.
	 * @param WC_Order $order Order object.
	 */
	public function handle_specific_status_change( $order_id, $order ) {
		$current_filter = current_filter();
		$new_status = str_replace( 'woocommerce_order_status_', '', $current_filter );
		
		$this->debug_log( sprintf( '[ERP7 Sync] ========== SPECIFIC STATUS HOOK FIRED: %s ==========', $current_filter ) );
		$this->debug_log( sprintf( '[ERP7 Sync] Order ID: %d, New Status: %s', $order_id, $new_status ) );
		

		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			$order = wc_get_order( $order_id );
		}

		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			return;
		}

		$old_status = erp7sync_get_order_meta( $order, '_erp7sync_previous_status', true );
		
		if ( empty( $old_status ) ) {
			// Try to get from order's current status before the change
			// This is a fallback - the order might already have the new status
			$old_status = 'unknown';
		}

		$this->debug_log( sprintf( '[ERP7 Sync] SPECIFIC STATUS HOOK: %s -> %s', $old_status, $new_status ) );
		// Use update_meta_data without save to avoid infinite loop
		$order->update_meta_data( '_erp7sync_previous_status', $new_status );
		// Schedule save for later to avoid triggering hooks
		add_action( 'shutdown', function() use ( $order ) {
			if ( $order && is_a( $order, 'WC_Order' ) ) {
				$order->save();
			}
		}, 999 );
		
		// Call the main status change handler
		$this->sync_order_status_change( $order_id, $old_status, $new_status );
	}

	/**
	 * Handle status transition hooks (woocommerce_order_status_*_to_*).
	 *
	 * @param int      $order_id Order ID.
	 * @param WC_Order $order Order object.
	 */
	public function handle_status_transition( $order_id, $order ) {
		$current_filter = current_filter();
		// Extract old and new status from hook name: woocommerce_order_status_OLD_to_NEW
		$parts = explode( '_to_', str_replace( 'woocommerce_order_status_', '', $current_filter ) );
		$old_status = isset( $parts[0] ) ? $parts[0] : 'unknown';
		$new_status = isset( $parts[1] ) ? $parts[1] : 'unknown';
		
		$this->debug_log( sprintf( '[ERP7 Sync] ========== STATUS TRANSITION HOOK FIRED: %s ==========', $current_filter ) );
		$this->debug_log( sprintf( '[ERP7 Sync] Order ID: %d, Old Status: %s, New Status: %s', $order_id, $old_status, $new_status ) );
		

		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			$order = wc_get_order( $order_id );
		}

		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			return;
		}

		$this->debug_log( sprintf( '[ERP7 Sync] TRANSITION HOOK: %s -> %s', $old_status, $new_status ) );
		// Use update_meta_data without save to avoid infinite loop
		$order->update_meta_data( '_erp7sync_previous_status', $new_status );
		// Schedule save for later to avoid triggering hooks
		add_action( 'shutdown', function() use ( $order ) {
			if ( $order && is_a( $order, 'WC_Order' ) ) {
				$order->save();
			}
		}, 999 );
		
		// Call the main status change handler
		$this->sync_order_status_change( $order_id, $old_status, $new_status );
	}

	/**
	 * Handle AJAX status change (wp_ajax_woocommerce_mark_order_status).
	 * This fires when status is changed via admin UI using AJAX.
	 */
	public function handle_ajax_status_change() {
		// Check nonce
		if ( ! isset( $_REQUEST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) ), 'woocommerce-mark-order-status' ) ) {
			return; // Let WooCommerce handle the nonce check
		}

		// Match WooCommerce's own capability requirement for marking order status.
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}

		$order_id = isset( $_REQUEST['order_id'] ) ? absint( $_REQUEST['order_id'] ) : 0;
		$new_status = isset( $_REQUEST['status'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['status'] ) ) : '';

		if ( ! $order_id || ! $new_status ) {
			return;
		}

		$this->debug_log( sprintf( '[ERP7 Sync] ========== AJAX STATUS CHANGE HOOK FIRED ==========' ) );
		$this->debug_log( sprintf( '[ERP7 Sync] Order ID: %d, New Status: %s', $order_id, $new_status ) );
		

		$order = wc_get_order( $order_id );
		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			return;
		}

		$old_status = erp7sync_get_order_meta( $order, '_erp7sync_previous_status', true );
		if ( empty( $old_status ) ) {
			$old_status = $order->get_status();
		}

		if ( $old_status === $new_status ) {
			return;
		}

		$this->debug_log( sprintf( '[ERP7 Sync] AJAX HOOK: Status change detected %s -> %s', $old_status, $new_status ) );
		// Use update_meta_data without save to avoid infinite loop
		$order->update_meta_data( '_erp7sync_previous_status', $new_status );
		// Schedule save for later to avoid triggering hooks
		add_action( 'shutdown', function() use ( $order ) {
			if ( $order && is_a( $order, 'WC_Order' ) ) {
				$order->save();
			}
		}, 999 );
		
		// Use a delayed action to ensure order is saved first
		add_action( 'shutdown', function() use ( $order_id, $old_status, $new_status ) {
			$this->sync_order_status_change( $order_id, $old_status, $new_status );
		}, 999 );
	}

	/**
	 * Sync order refund to Odoo.
	 *
	 * @param int $order_id Order ID.
	 * @param int $refund_id Refund ID.
	 */
	public function sync_order_refund( $order_id, $refund_id ) {
		// A refund the IMPORT just created is not news for Odoo — Odoo is where
		// it came from. Nothing checked, so an imported credit note was sent
		// back as a new one: the order was credited twice in Odoo, once by the
		// finance team and once by this.
		//
		// Two signals, because one is not enough. The depth counter covers the
		// synchronous hook, which fires inside wc_create_refund() before the
		// importer can mark anything. The marker covers a later pass over the
		// same refund, where the counter is long gone — it was being written
		// for exactly this and never read.
		if ( function_exists( 'erp7sync_refund_export_suppressed' ) && erp7sync_refund_export_suppressed() ) {
			$this->logger->debug( "Refund {$refund_id} came from Odoo, not exporting it back", 'order' );
			return;
		}
		$erp7sync_refund = wc_get_order( $refund_id );
		if ( $erp7sync_refund && 'yes' === (string) $erp7sync_refund->get_meta( '_erp7sync_refund_imported' ) ) {
			$this->logger->info( sprintf( erp7sync_log_text( 'Refund %s was imported from Odoo, skipping export back to Odoo' ), $refund_id ), 'order' );
			return;
		}

		$this->logger->info( sprintf( erp7sync_log_text( 'Order refund created for order %s, refund %s' ), $order_id, $refund_id ), 'order' );

		// Check if refund sync is enabled.
		$unified_settings = get_option( 'erp7sync_integration_settings', array() );
		$order_refund_sync_enabled = ( $unified_settings['order_refund_sync_enabled'] ?? 'no' ) === 'yes';

		if ( ! $order_refund_sync_enabled ) {
			$this->logger->info( sprintf( erp7sync_log_text( 'Refund sync is disabled, skipping refund %s for order %s' ), $refund_id, $order_id ), 'order' );
			return;
		}

		try {
			$order = wc_get_order( $order_id );
			$refund = wc_get_order( $refund_id );

			if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
				$this->logger->error( sprintf( erp7sync_log_text( 'Invalid order ID: %s' ), $order_id ), 'order' );
				return;
			}

			if ( ! $refund || ! is_a( $refund, 'WC_Order_Refund' ) ) {
				$this->logger->error( sprintf( erp7sync_log_text( 'Invalid refund ID: %s' ), $refund_id ), 'order' );
				return;
			}

			// Check if order is synced to Odoo.
			$odoo_order_id = erp7sync_get_order_meta( $order, '_erp7sync_order_id', true );
			if ( empty( $odoo_order_id ) ) {
				$this->logger->info( sprintf( erp7sync_log_text( 'Order %s not synced to Odoo yet, skipping refund sync' ), $order_id ), 'order' );
				return;
			}

			// Prepare refund data.
			$refund_data = array(
				'woo_order_id' => $order_id,
				'woo_refund_id' => $refund_id,
				'odoo_order_id' => $odoo_order_id,
				'amount' => erp7sync_format_price( abs( $refund->get_amount() ) ),
				'reason' => sanitize_text_field( $refund->get_reason() ),
				'refunded_by' => absint( $refund->get_refunded_by() ),
				'date_created' => $this->format_odoo_datetime( $refund->get_date_created() ),
				'line_items' => array(),
			);

			// Get refund line items.
			foreach ( $refund->get_items() as $item ) {
				if ( ! is_a( $item, 'WC_Order_Item_Product' ) ) {
					continue;
				}

				$product = $item->get_product();
				$refund_data['line_items'][] = array(
					'product_id' => absint( $item->get_product_id() ),
					'variation_id' => absint( $item->get_variation_id() ),
					'name' => sanitize_text_field( $item->get_name() ),
					'quantity' => absint( $item->get_quantity() ),
					'total' => erp7sync_format_price( abs( $item->get_total() ) ),
					'subtotal' => erp7sync_format_price( abs( $item->get_subtotal() ) ),
				);
			}

			// Send refund to connector server via API.
			$result = $this->api->sync_refund( $refund_data );

			if ( is_wp_error( $result ) ) {
				$error_msg = $result->get_error_message();
				$this->logger->error( sprintf( erp7sync_log_text( 'Refund %s sync failed for order %s: %s' ), $refund_id, $order_id, $error_msg ), 'order' );
				erp7sync_update_order_meta( $refund, '_erp7sync_refund_sync_error', sanitize_text_field( $error_msg ) );
			} elseif ( isset( $result['success'] ) && $result['success'] ) {
				$odoo_refund_id = isset( $result['data']['odoo_refund_id'] ) ? $result['data']['odoo_refund_id'] : 'unknown';
				erp7sync_update_order_meta( $refund, '_erp7sync_refund_id', sanitize_text_field( $odoo_refund_id ) );
				erp7sync_update_order_meta( $refund, '_erp7sync_refund_synced', 'yes' );
				erp7sync_update_order_meta( $refund, '_erp7sync_refund_synced_date', current_time( 'mysql' ) );
				$this->logger->info( sprintf( erp7sync_log_text( 'Refund %s synced successfully to Odoo (Odoo Refund ID: %s)' ), $refund_id, $odoo_refund_id ), 'order' );
			} else {
				$error_msg = isset( $result['message'] ) ? $result['message'] : 'Unknown error';
				$this->logger->error( sprintf( erp7sync_log_text( 'Refund %s sync failed for order %s: %s' ), $refund_id, $order_id, $error_msg ), 'order' );
				erp7sync_update_order_meta( $refund, '_erp7sync_refund_sync_error', sanitize_text_field( $error_msg ) );
			}
		} catch ( Exception $e ) {
			$this->logger->error( sprintf( erp7sync_log_text( 'Exception syncing refund %s for order %s: %s' ), $refund_id, $order_id, $e->getMessage() ), 'order' );
		}
	}

	/**
	 * Format datetime for Odoo, which stores every time in UTC.
	 *
	 * @param WC_DateTime|null $date Date object.
	 * @return string Formatted date string.
	 */
	private function format_odoo_datetime( $date ) {
		if ( $date instanceof WC_DateTime ) {
			return gmdate( 'Y-m-d H:i:s', $date->getTimestamp() );
		}
		return gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * Batch sync multiple orders.
	 *
	 * @param array $order_ids Array of order IDs.
	 * @return array Sync results with success, failed, skipped counts and errors.
	 */
	public function batch_sync_orders( $order_ids ) {
		if ( empty( $order_ids ) || ! is_array( $order_ids ) ) {
			$this->logger->error( erp7sync_log_text( 'Invalid order IDs provided for batch sync' ), 'order' );
			return array(
				'success' => 0,
				'failed' => 0,
				'skipped' => 0,
				'errors' => array(),
			);
		}

		$results = array(
			'success' => 0,
			'failed' => 0,
			'skipped' => 0,
			'errors' => array(),
		);

		foreach ( $order_ids as $order_id ) {
			if ( ! is_numeric( $order_id ) || $order_id <= 0 ) {
				$results['skipped']++;
				$this->logger->warning( sprintf( erp7sync_log_text( 'Skipped invalid order ID: %s' ), $order_id ), 'order' );
				continue;
			}

			$sync_result = $this->sync_order( $order_id );

			if ( true === $sync_result ) {
				$results['success']++;
			} else {
				$results['failed']++;
				$order = wc_get_order( $order_id );
				$error = $order ? erp7sync_get_order_meta( $order, '_erp7sync_sync_error', true ) : '';
				if ( empty( $error ) ) {
					$error = 'Unknown error';
				}
				$results['errors'][] = array(
					'order_id' => $order_id,
					'error' => $error,
				);
			}
		}

		$this->logger->info(
			sprintf(
				erp7sync_log_text( 'Batch sync completed: %d success, %d failed, %d skipped' ),
				$results['success'],
				$results['failed'],
				$results['skipped']
			),
			'order'
		);

		return $results;
	}

	/**
	 * Sync recent orders
	 *
	 * @param int $days Number of days to look back.
	 * @return array Sync results
	 */
	public function sync_recent_orders( $days = 30 ) {
		try {
			$days = absint( $days );
			if ( $days <= 0 ) {
				$days = 30;
			}

			// Collect IDs in pages instead of loading every order object at once.
			$per_page  = 500;
			$page      = 1;
			$order_ids = array();

			do {
				$batch_ids = wc_get_orders(
					array(
						'limit'        => $per_page,
						'page'         => $page,
						// Refunds are orders to an untyped lookup; sending one
						// as a sale order can only fail.
						'type'         => 'shop_order',
						'date_created' => '>' . ( time() - ( $days * DAY_IN_SECONDS ) ),
						'return'       => 'ids',
					)
				);

				$order_ids = array_merge( $order_ids, $batch_ids );
				$page++;
			} while ( count( $batch_ids ) === $per_page );

			if ( empty( $order_ids ) ) {
				$this->logger->info( sprintf( erp7sync_log_text( 'No orders found in the last %d days' ), $days ), 'order' );
				/* translators: %d: Number of days */
				return array(
					'success' => 0,
					'failed' => 0,
					'skipped' => 0,
					'errors' => array(),
					'message' => sprintf(
						/* translators: %d: Number of days */
						__( 'No orders found in the last %d days', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						$days
					),
				);
			}

			$this->logger->info( sprintf( erp7sync_log_text( 'Starting sync of %d orders from last %d days' ), count( $order_ids ), $days ), 'order' );

			return $this->batch_sync_orders( $order_ids );
		} catch ( Exception $e ) {
			$this->logger->error( sprintf( erp7sync_log_text( 'Failed to sync recent orders: %s' ), $e->getMessage() ), 'order' );
			return array(
				'success' => 0,
				'failed' => 0,
				'skipped' => 0,
				'errors' => array( array( 'error' => $e->getMessage() ) ),
			);
		}
	}

	/**
	 * Add the Odoo panel to the order edit screen.
	 *
	 * Registered for both screens because a store may be on HPOS or still on
	 * posts, and the one it is not using never fires. The HPOS id is asked of
	 * WooCommerce rather than hard-coded: it has changed between releases.
	 *
	 * @return void
	 */
	public function add_order_metabox() {
		$screens = array( 'shop_order' );
		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$screens[] = wc_get_page_screen_id( 'shop-order' );
		}

		foreach ( array_unique( array_filter( $screens ) ) as $erp7sync_screen ) {
			add_meta_box(
				'erp7sync_order',
				__( 'Odoo Connector', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				array( $this, 'render_order_metabox' ),
				$erp7sync_screen,
				'side',
				'default'
			);
		}
	}

	/**
	 * Show which Odoo order this one is linked to, and offer to forget it.
	 *
	 * @param WP_Post|WC_Order $post_or_order The order being edited.
	 * @return void
	 */
	public function render_order_metabox( $post_or_order ) {
		// Under HPOS the callback is handed the order; on posts it is handed a
		// WP_Post. Normalise rather than assume, or this is a fatal on one of
		// the two storage modes and fine on the other.
		$order = is_a( $post_or_order, 'WC_Abstract_Order' ) ? $post_or_order : wc_get_order( $post_or_order->ID );
		if ( ! $order ) {
			return;
		}

		$erp7sync_odoo_id   = (string) $order->get_meta( '_erp7sync_order_id', true );
		$erp7sync_odoo_name = (string) $order->get_meta( '_erp7sync_order_name', true );
		if ( '' === $erp7sync_odoo_id ) {
			$erp7sync_odoo_id = (string) $order->get_meta( '_odoo_order_id', true );
		}
		$erp7sync_synced = (string) $order->get_meta( '_erp7sync_synced', true );

		// What a deliberate unlink left behind. Shown whenever it is there,
		// because it is the reason an Odoo order the merchant can see is not
		// arriving in WooCommerce — and the order screen is where they come
		// looking for that.
		$erp7sync_gone_id   = (string) $order->get_meta( '_erp7sync_unlinked_odoo_order_id', true );
		$erp7sync_gone_name = (string) $order->get_meta( '_erp7sync_unlinked_odoo_order_name', true );
		$erp7sync_gone_when = (string) $order->get_meta( '_erp7sync_unlinked_at', true );

		echo '<div class="erp7sync-order-metabox">';

		if ( '' === $erp7sync_odoo_id ) {
			echo '<p class="description" style="color:#646970;">'
				. esc_html__( 'This order is not linked to Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
				. '</p>';
			if ( '' !== $erp7sync_gone_id ) {
				$this->render_order_relink( $order, $erp7sync_gone_id, $erp7sync_gone_name, $erp7sync_gone_when );
			}
			echo '</div>';
			return;
		}

		printf(
			'<p class="description" style="margin:8px 0;"><strong>%s:</strong><br><code>%s</code>%s</p>',
			esc_html__( 'Odoo order', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			esc_html( $erp7sync_odoo_id ),
			'' !== $erp7sync_odoo_name ? ' <code>' . esc_html( $erp7sync_odoo_name ) . '</code>' : ''
		);

		if ( 'yes' === $erp7sync_synced ) {
			printf(
				'<p class="sync-status success"><span class="dashicons dashicons-yes-alt"></span> %s</p>',
				esc_html__( 'Synced', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
			);
		}

		// A live link and a tombstone at once: the order was unlinked and
		// something linked it again, probably an export. Said plainly rather
		// than hidden, because the tombstone is still blocking an import.
		if ( '' !== $erp7sync_gone_id ) {
			printf(
				'<p class="description" style="color:#646970;">%s</p>',
				esc_html(
					sprintf(
						/* translators: 1: Odoo order id, 2: date and time */
						__( 'Odoo order %1$s was unlinked from this order on %2$s and is still held back from order imports.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						$erp7sync_gone_id,
						'' !== $erp7sync_gone_when ? $erp7sync_gone_when : '-'
					)
				)
			);
		}

		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			echo '</div>';
			return;
		}

		$erp7sync_auto = (bool) get_option( 'erp7sync_auto_export_orders', true );
		// The warning is not boilerplate. Unlike a product, nothing will ever
		// reconnect this order to the Odoo order it came from, and with
		// automatic export on the next status change can send it again as a
		// new order. Said before the button, not after it.
		$erp7sync_warn = $erp7sync_auto
			? __( 'Nothing will reconnect this order to Odoo afterwards, and automatic order export is on — so the next status change can create a second order in Odoo for this sale. The Odoo id above is written to the sync log first.', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
			: __( 'Nothing will reconnect this order to Odoo afterwards. The Odoo id above is written to the sync log first, so it can be reconnected by hand.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );

		?>
		<hr style="margin:12px 0;">
		<p>
			<label for="erp7sync-unlink-remember" style="display:block;margin-bottom:8px;">
				<input type="checkbox" id="erp7sync-unlink-remember" checked>
				<?php esc_html_e( "Don't import this Odoo order again", 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
			</label>
			<button type="button" class="button button-link-delete" id="erp7sync-unlink-order"
				data-order="<?php echo esc_attr( (int) $order->get_id() ); ?>">
				<?php esc_html_e( 'Remove Odoo link', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
			</button>
			<span id="erp7sync-unlink-order-status" style="display:block;margin-top:6px;"></span>
		</p>
		<p class="description" style="color:#646970;"><?php echo esc_html( $erp7sync_warn ); ?></p>
		<p class="description" style="color:#646970;">
			<?php esc_html_e( 'Leave the box ticked and the Odoo id above is remembered, so an order import will not bring this sale back as a second WooCommerce order. Untick it and the next import re-creates the order.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
		</p>
		<script>
		jQuery( function ( $ ) {
			$( '#erp7sync-unlink-order' ).on( 'click', function () {
				var $btn = $( this ), $out = $( '#erp7sync-unlink-order-status' );
				if ( ! window.confirm( <?php echo wp_json_encode( __( "Remove this order's link to Odoo?\n\nNothing will reconnect it afterwards, and the order can be sent to Odoo again as a NEW order. Its Odoo id is written to the sync log first.", 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?> ) ) {
					return;
				}
				$btn.prop( 'disabled', true );
				$out.text( <?php echo wp_json_encode( __( 'Removing…', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?> );
				$.post( ajaxurl, {
					action: 'erp7sync_unlink_order',
					// Minted here: window.erp7sync_ajax is localised only on the
					// plugin's own settings page, so on an order screen it does
					// not exist and every call would come back -1.
					nonce: <?php echo wp_json_encode( wp_create_nonce( 'erp7sync_nonce' ) ); ?>,
					order_id: $btn.data( 'order' ),
					remember: $( '#erp7sync-unlink-remember' ).is( ':checked' ) ? 1 : 0
				} ).done( function ( res ) {
					if ( res && res.success && res.data ) {
						$out.text( res.data.message || '' );
						$btn.remove();
					} else {
						$out.text( ( res && res.data && res.data.message ) || <?php echo wp_json_encode( __( 'The Odoo link could not be removed.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?> );
						$btn.prop( 'disabled', false );
					}
				} ).fail( function () {
					$out.text( <?php echo wp_json_encode( __( 'The Odoo link could not be removed.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?> );
					$btn.prop( 'disabled', false );
				} );
			} );
		} );
		</script>
		<?php
		echo '</div>';
	}

	/**
	 * Say which Odoo order was unlinked, and offer to point back at it.
	 *
	 * The way back from an unlink that should not have happened. Without it the
	 * Odoo id lives only in the sync log and the order's own meta, and putting
	 * it back means editing the database by hand.
	 *
	 * @param WC_Abstract_Order $order     The order being edited.
	 * @param string            $odoo_id   Odoo order id the tombstone holds.
	 * @param string            $odoo_name Odoo order reference, if it was known.
	 * @param string            $when      When it was unlinked.
	 * @return void
	 */
	private function render_order_relink( $order, $odoo_id, $odoo_name, $when ) {
		printf(
			'<hr style="margin:12px 0;"><p class="description" style="margin:8px 0;"><strong>%s:</strong><br><code>%s</code>%s</p>',
			esc_html__( 'Unlinked from Odoo order', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			esc_html( $odoo_id ),
			'' !== $odoo_name ? ' <code>' . esc_html( $odoo_name ) . '</code>' : ''
		);

		printf(
			'<p class="description" style="color:#646970;">%s</p>',
			esc_html(
				sprintf(
					/* translators: %s: date and time */
					__( 'Unlinked on %s. Order imports leave this Odoo order alone, so it will not arrive as a second WooCommerce order. To import it as a fresh order instead, move this order to the trash.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'' !== $when ? $when : '-'
				)
			)
		);

		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}

		?>
		<p>
			<button type="button" class="button" id="erp7sync-relink-order"
				data-order="<?php echo esc_attr( (int) $order->get_id() ); ?>">
				<?php esc_html_e( 'Re-link to Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
			</button>
			<span id="erp7sync-relink-order-status" style="display:block;margin-top:6px;"></span>
		</p>
		<script>
		jQuery( function ( $ ) {
			$( '#erp7sync-relink-order' ).on( 'click', function () {
				var $btn = $( this ), $out = $( '#erp7sync-relink-order-status' );
				$btn.prop( 'disabled', true );
				$out.text( <?php echo wp_json_encode( __( 'Re-linking…', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?> );
				$.post( ajaxurl, {
					action: 'erp7sync_relink_order',
					// Minted here for the same reason the unlink button mints
					// its own: window.erp7sync_ajax exists only on the plugin's
					// settings page, not on an order screen.
					nonce: <?php echo wp_json_encode( wp_create_nonce( 'erp7sync_nonce' ) ); ?>,
					order_id: $btn.data( 'order' )
				} ).done( function ( res ) {
					if ( res && res.success && res.data ) {
						$out.text( res.data.message || '' );
						$btn.remove();
					} else {
						$out.text( ( res && res.data && res.data.message ) || <?php echo wp_json_encode( __( 'The Odoo link could not be restored.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?> );
						$btn.prop( 'disabled', false );
					}
				} ).fail( function () {
					$out.text( <?php echo wp_json_encode( __( 'The Odoo link could not be restored.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?> );
					$btn.prop( 'disabled', false );
				} );
			} );
		} );
		</script>
		<?php
	}

	/**
	 * AJAX: remove one order's Odoo link.
	 *
	 * @return void
	 */
	public function ajax_unlink_order() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
		if ( ! function_exists( 'erp7sync_unlink_order_from_odoo' ) ) {
			wp_send_json_error( array( 'message' => __( 'Unlink helper unavailable.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified above.
		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;

		// Remembering is the safe side, so only an explicit "no" turns it off:
		// a request that does not mention it at all — an older screen still
		// open in a tab, or another caller — gets the protection.
		$remember = true;
		if ( isset( $_POST['remember'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified above.
			$remember = ! in_array(
				strtolower( trim( (string) wp_unslash( $_POST['remember'] ) ) ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified above.
				array( '0', 'false', 'no', 'off', '' ),
				true
			);
		}

		$result = erp7sync_unlink_order_from_odoo( $order_id, $remember );

		if ( ! $result['ok'] ) {
			$messages = array(
				'busy'         => __( 'An order sync is running. Wait for it to finish, or press Stop, then try again.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				'not_an_order' => __( 'That order could not be found.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			);
			wp_send_json_error(
				array(
					'message' => isset( $messages[ $result['reason'] ] ) ? $messages[ $result['reason'] ] : __( 'The Odoo link could not be removed.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'code'    => $result['reason'],
				)
			);
		}

		wp_send_json_success(
			array_merge(
				$result,
				array(
					'message' => sprintf(
						/* translators: 1: Odoo order id, 2: Odoo order reference, 3: a sentence about re-import */
						__( 'Odoo link removed. It was Odoo order %1$s (%2$s) — recorded in Health → Sync Logs so it can be reconnected by hand. %3$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						'' !== $result['odoo_order_id'] ? $result['odoo_order_id'] : '-',
						'' !== $result['odoo_order_name'] ? $result['odoo_order_name'] : '-',
						$result['remembered']
							? __( 'Order imports will leave that Odoo order alone; reload this screen for the Re-link button.', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
							: __( 'It was not remembered, so an order import can bring that Odoo order in again as a new WooCommerce order.', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
					),
				)
			)
		);
	}

	/**
	 * AJAX: point an unlinked order back at the Odoo order it came from.
	 *
	 * @return void
	 */
	public function ajax_relink_order() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
		if ( ! function_exists( 'erp7sync_relink_order_to_odoo' ) ) {
			wp_send_json_error( array( 'message' => __( 'Re-link helper unavailable.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified above.
		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;

		$result = erp7sync_relink_order_to_odoo( $order_id );

		if ( ! $result['ok'] ) {
			$messages = array(
				'busy'             => __( 'An order sync is running. Wait for it to finish, or press Stop, then try again.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				'not_an_order'     => __( 'That order could not be found.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				'not_unlinked'     => __( 'This order does not remember an Odoo order to go back to.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				'linked_elsewhere' => __( 'This order is already linked to a different Odoo order, so it was left alone.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			);
			wp_send_json_error(
				array(
					'message' => isset( $messages[ $result['reason'] ] ) ? $messages[ $result['reason'] ] : __( 'The Odoo link could not be restored.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'code'    => $result['reason'],
				)
			);
		}

		wp_send_json_success(
			array_merge(
				$result,
				array(
					'message' => sprintf(
						/* translators: 1: Odoo order id, 2: Odoo order reference */
						__( 'Linked to Odoo order %1$s (%2$s) again. It reads as linked but not yet synced; the next order sync settles that. Reload this screen to see it.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						$result['odoo_order_id'],
						'' !== $result['odoo_order_name'] ? $result['odoo_order_name'] : '-'
					),
				)
			)
		);
	}

	/**
	 * Offer "Remove Odoo link" in the orders list bulk menu.
	 *
	 * @param array $actions Existing bulk actions.
	 * @return array
	 */
	public function add_unlink_bulk_action( $actions ) {
		if ( ! is_array( $actions ) ) {
			return $actions;
		}
		$actions['erp7sync_unlink_odoo_order'] = __( 'Remove Odoo link', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		return $actions;
	}

	/**
	 * Remove the Odoo link from the selected orders.
	 *
	 * WordPress has verified the bulk nonce before this runs; what is left is
	 * who is asking. edit_shop_orders rather than manage_options, to match the
	 * capability WooCommerce itself requires to be on this screen at all.
	 *
	 * @param string $redirect Redirect URL.
	 * @param string $action   Bulk action being performed.
	 * @param array  $order_ids Selected order ids.
	 * @return string
	 */
	public function handle_unlink_bulk_action( $redirect, $action, $order_ids ) {
		if ( 'erp7sync_unlink_odoo_order' !== $action ) {
			return $redirect;
		}
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			return $redirect;
		}
		if ( ! function_exists( 'erp7sync_unlink_order_from_odoo' ) ) {
			return $redirect;
		}

		$unlinked   = 0;
		$busy       = false;
		$exports    = false;
		$remembered = 0;

		foreach ( (array) $order_ids as $order_id ) {
			// Always remembered here. The bulk menu is one dropdown and has
			// nowhere to put a per-order choice, so it takes the safe side:
			// none of these Odoo orders is imported again, and an order that
			// should come back is re-linked, or trashed, from its own screen.
			$result = erp7sync_unlink_order_from_odoo( (int) $order_id, true );
			if ( ! $result['ok'] ) {
				// One blocked order means an order flow is running and the rest
				// would block for the same reason. Stop, rather than report a
				// half-done run.
				if ( 'busy' === $result['reason'] ) {
					$busy = true;
					break;
				}
				continue;
			}
			if ( $result['cleared'] ) {
				$unlinked++;
			}
			if ( $result['remembered'] ) {
				$remembered++;
			}
			$exports = $exports || $result['auto_export'];
		}

		return add_query_arg(
			array(
				'erp7sync_o_unlinked'   => $unlinked,
				'erp7sync_o_busy'       => $busy ? 1 : 0,
				'erp7sync_o_exports'    => $exports ? 1 : 0,
				'erp7sync_o_remembered' => $remembered,
			),
			$redirect
		);
	}

	/**
	 * Say what the bulk unlink did, and what it now risks.
	 *
	 * The warning is the point. An unlinked order is not a waiting order — it
	 * is an order the plugin no longer knows it has sent, and with automatic
	 * order export on (the default) the next status change can put the same
	 * sale into Odoo a second time. The merchant has to read that here, not
	 * discover it in their accounts.
	 *
	 * @return void
	 */
	public function print_unlink_bulk_notice() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only notice; values are counts this plugin put in its own redirect, cast to int.
		if ( ! isset( $_REQUEST['erp7sync_o_unlinked'] ) && empty( $_REQUEST['erp7sync_o_busy'] ) ) {
			return;
		}

		if ( ! empty( $_REQUEST['erp7sync_o_busy'] ) ) {
			printf(
				'<div class="notice notice-error is-dismissible"><p>%s</p></div>',
				esc_html__( 'Nothing was unlinked: an order sync is running. Wait for it to finish, or press Stop, then try again.', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
			);
			return;
		}

		$unlinked   = isset( $_REQUEST['erp7sync_o_unlinked'] ) ? absint( $_REQUEST['erp7sync_o_unlinked'] ) : 0;
		$exports    = ! empty( $_REQUEST['erp7sync_o_exports'] );
		$remembered = isset( $_REQUEST['erp7sync_o_remembered'] ) ? absint( $_REQUEST['erp7sync_o_remembered'] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! $unlinked ) {
			printf(
				'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
				esc_html__( 'None of the selected orders were linked to Odoo, so there was nothing to remove.', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
			);
			return;
		}

		printf(
			'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
			sprintf(
				/* translators: %d: number of orders */
				esc_html__( 'Removed the Odoo link from %d order(s). The Odoo order id each one had is recorded in Health → Sync Logs, in case you need to reconnect them by hand.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				$unlinked
			)
		);

		// The bulk action has no room to ask, so it says afterwards what it
		// decided. An Odoo-originated order whose link is simply gone comes
		// back as a second WooCommerce order on the next import, unattended,
		// so the choice is made for the merchant and stated here.
		if ( $remembered ) {
			printf(
				'<div class="notice notice-info is-dismissible"><p>%s</p></div>',
				sprintf(
					/* translators: %d: number of orders */
					// "Those", not "each": an order with no Odoo id to remember
					// gets no tombstone and so has no button either.
					esc_html__( 'The Odoo order id is remembered for %d of them, so an order import will not bring those sales back into WooCommerce as new orders. Those orders have a "Re-link to Odoo" button on their own screens, and moving an order to the trash lets the next import bring in a fresh copy.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					$remembered
				)
			);
		}

		if ( $exports ) {
			printf(
				'<div class="notice notice-warning is-dismissible"><p><strong>%s</strong> %s</p></div>',
				esc_html__( 'These orders can now be sent to Odoo again, as new orders.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				esc_html__( 'Unlike a product, an order has no SKU to match on, so nothing will reconnect it to the Odoo order it came from. Automatic order export is switched on, which means the next status change on one of these orders can create a second order in Odoo for the same sale.', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
			);
		}
	}

	/**
	 * Add an "Odoo" column to the orders list.
	 *
	 * Inserted before the order total so it reads with the order's own data
	 * rather than trailing after the actions column.
	 *
	 * @param array $columns Existing columns.
	 * @return array
	 */
	public function add_odoo_id_column( $columns ) {
		if ( ! is_array( $columns ) || isset( $columns['erp7sync_odoo_id'] ) ) {
			return $columns;
		}

		$new = array();
		foreach ( $columns as $key => $label ) {
			if ( 'order_total' === $key ) {
				$new['erp7sync_odoo_id'] = __( 'Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
			}
			$new[ $key ] = $label;
		}

		// No order_total column on this screen — fall back to appending.
		if ( ! isset( $new['erp7sync_odoo_id'] ) ) {
			$new['erp7sync_odoo_id'] = __( 'Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		}

		return $new;
	}

	/**
	 * Render the Odoo id for one row.
	 *
	 * HPOS passes the order object as the second argument; the legacy list table
	 * passes a post id. Both are handled so the column works either way.
	 *
	 * @param string     $column Column key.
	 * @param mixed      $order  WC_Order (HPOS) or post id (legacy).
	 * @return void
	 */
	public function render_odoo_id_column( $column, $order = null ) {
		if ( 'erp7sync_odoo_id' !== $column ) {
			return;
		}

		if ( ! $order instanceof WC_Abstract_Order ) {
			$order = wc_get_order( $order );
		}
		if ( ! $order ) {
			return;
		}

		$odoo_id = function_exists( 'erp7sync_get_order_meta' )
			? erp7sync_get_order_meta( $order, '_erp7sync_order_id', true )
			: $order->get_meta( '_erp7sync_order_id', true );
		$odoo_id = absint( $odoo_id );

		if ( ! $odoo_id ) {
			echo '<span class="erp7sync-odoo-col erp7sync-odoo-col--none" aria-label="' . esc_attr__( 'Not synced to Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '">&mdash;</span>';
			return;
		}

		$url      = function_exists( 'erp7sync_get_odoo_record_url' ) ? erp7sync_get_odoo_record_url( $odoo_id, 'sale.order' ) : '';
		$imported = 'yes' === ( function_exists( 'erp7sync_get_order_meta' )
			? erp7sync_get_order_meta( $order, '_erp7sync_imported', true )
			: $order->get_meta( '_erp7sync_imported', true ) );

		/* translators: %d: Odoo sale order id */
		$title = sprintf(
			$imported
				/* translators: %d: Odoo sale order id */
				? __( 'Imported from Odoo sale order #%d', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
				/* translators: %d: Odoo sale order id */
				: __( 'Exported to Odoo sale order #%d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			$odoo_id
		);

		// The order's name (S00015) where Odoo gave one: it is what people
		// search Odoo for. The database id (#15) only when it did not.
		$erp7sync_name = (string) ( function_exists( 'erp7sync_get_order_meta' )
			? erp7sync_get_order_meta( $order, '_erp7sync_order_name', true )
			: $order->get_meta( '_erp7sync_order_name', true ) );
		$label = '' !== $erp7sync_name ? $erp7sync_name : '#' . $odoo_id;

		if ( $url ) {
			printf(
				'<a class="erp7sync-odoo-col" href="%s" target="_blank" rel="noopener noreferrer" title="%s">%s</a>',
				esc_url( $url ),
				esc_attr( $title ),
				esc_html( $label )
			);
			return;
		}

		// Odoo URL not configured: still show the id, just not as a link.
		printf( '<span class="erp7sync-odoo-col" title="%s">%s</span>', esc_attr( $title ), esc_html( $label ) );
	}

	/**
	 * Cancel this order's sale order in Odoo, when the shop asked for that.
	 *
	 * Deliberately quiet about the two cases that are not failures:
	 *   - the order was never exported, so there is nothing to cancel;
	 *   - Odoo already has it cancelled.
	 *
	 * And deliberately loud about the one that needs a person: a sale order
	 * with a posted invoice cannot just be cancelled, because the invoice is a
	 * legal document that has to be credited. The connector answers 409 for
	 * that, and the reason is written to the order so whoever cancelled it can
	 * see what still needs doing in Odoo.
	 *
	 * @param int $order_id WooCommerce order id.
	 * @return void
	 */
	private function maybe_cancel_odoo_order( $order_id ) {
		// Asked through the control a merchant can see: Cancelled among the
		// statuses that are exported. order_cancel_in_odoo has no control on any
		// settings screen, so it was 'no' on every store and a cancel in
		// WooCommerce never reached Odoo, whatever the export statuses said
		// (QA BUG-07). It still turns cancelling on where it was set.
		$erp7sync_export_statuses = get_option( 'erp7sync_export_order_status', array( 'processing', 'completed' ) );
		$erp7sync_cancel_selected = is_array( $erp7sync_export_statuses ) && in_array( 'cancelled', $erp7sync_export_statuses, true );
		if ( ! $erp7sync_cancel_selected && 'yes' !== erp7sync_get_setting( 'order_cancel_in_odoo', 'no' ) ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		$odoo_order_id = absint( erp7sync_get_order_meta( $order, '_erp7sync_order_id', true ) );
		if ( ! $odoo_order_id ) {
			return; // never exported; nothing to undo
		}

		if ( ! function_exists( 'erp7sync_connector_request' ) ) {
			return;
		}

		$response = erp7sync_connector_request(
			'POST',
			'/orders/' . $odoo_order_id . '/cancel',
			array()
		);

		if ( is_wp_error( $response ) ) {
			$this->logger->warning(
				sprintf( erp7sync_log_text( 'Order %1$d: could not cancel Odoo sale order %2$d — %3$s' ), $order_id, $odoo_order_id, $response->get_error_message() ),
				'order'
			);
			$order->add_order_note(
				sprintf(
					/* translators: 1: Odoo sale order id, 2: reason */
					__( 'Odoo sale order %1$d was not cancelled: %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					$odoo_order_id,
					$response->get_error_message()
				)
			);
			return;
		}

		$message = isset( $response['message'] ) ? (string) $response['message'] : '';

		// erp7sync_connector_request() normalises every reply to
		// { code, data, message }: there is no 'success' key to read. Testing
		// one meant the check was always true, so a cancel that Odoo had
		// carried out was logged as "Odoo refused", the order was noted as not
		// cancelled, and _erp7sync_cancelled_in_odoo was never set. The HTTP
		// code is what the rest of this plugin judges a connector reply by.
		$erp7sync_code = isset( $response['code'] ) ? (int) $response['code'] : 0;
		if ( 200 !== $erp7sync_code ) {
			$this->logger->warning(
				sprintf( erp7sync_log_text( 'Order %1$d: Odoo refused to cancel sale order %2$d — %3$s' ), $order_id, $odoo_order_id, $message ),
				'order'
			);
			$order->add_order_note(
				sprintf(
					/* translators: %s: reason from Odoo */
					__( 'Odoo did not cancel this order: %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					$message
				)
			);
			return;
		}

		erp7sync_update_order_meta( $order, '_erp7sync_cancelled_in_odoo', 'yes' );
		$this->logger->success(
			sprintf( erp7sync_log_text( 'Order %1$d: Odoo sale order %2$d cancelled.' ), $order_id, $odoo_order_id ),
			'order'
		);
		$erp7sync_data = isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : array();
		if ( empty( $erp7sync_data['already_cancelled'] ) ) {
			$order->add_order_note( $message ? $message : __( 'Cancelled in Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}
	}
}
