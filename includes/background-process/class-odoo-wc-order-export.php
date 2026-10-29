<?php
/**
 * Order Export Background Process
 * Exports orders from WooCommerce to Odoo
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
 * Order Export Background Process Class
 */
class ERP7Sync_Order_Export extends WP_Background_Process {

	/**
	 * Action identifier
	 *
	 * @var string
	 */
	protected $action = 'odoo_wc_order_export';

	/**
	 * Logger instance
	 *
	 * @var ERP7Sync_Logger
	 */
	private $logger;

	/**
	 * Constructor
	 */
	/**
	 * Cron interval in minutes (fallback when non-blocking dispatch doesn't run; default in parent is 5).
	 *
	 * @var int
	 */
	protected $cron_interval = 1;

	public function __construct() {
		parent::__construct();
		$this->logger = new ERP7Sync_Logger();
	}

	/**
	 * Task: Export a single order to Odoo.
	 *
	 * @param mixed $item Order ID from WooCommerce.
	 * @return bool|mixed False to remove from queue, or item to retry.
	 */
	protected function task( $item ) {
		$order_id = absint( $item );

		if ( ! $order_id ) {
			$this->logger->warning( erp7sync_log_text( 'Invalid order ID in export queue' ), 'order' );
			return false;
		}

		// Refresh the overlap flag's TTL while the export is genuinely progressing.
		erp7sync_set_order_export_running( true );

		try {
			$this->logger->debug( "Background processor: Starting export for order {$order_id}", 'order' );

			// Check if order is already synced before attempting sync.
			$order = wc_get_order( $order_id );
			$already_synced = false;
			if ( $order ) {
				$already_synced = 'yes' === erp7sync_get_order_meta( $order, '_erp7sync_synced', true );
			}

			// Outside the export date range? Leave it, as the scheduled export
			// and live orders do. The Export Orders button queued every unsynced
			// order regardless of the range, and this sent each one straight to
			// Odoo, so an order the store had chosen to leave alone was exported
			// anyway. Checked here too, not only where orders are picked, so an
			// order queued before the range was set is not sent either.
			if ( $order && function_exists( 'erp7sync_order_within_sync_window' ) ) {
				$erp7sync_created = $order->get_date_created();
				$erp7sync_ts      = $erp7sync_created ? $erp7sync_created->getTimestamp() : 0;
				if ( $erp7sync_ts && ! erp7sync_order_within_sync_window( $erp7sync_ts, 'export' ) ) {
					$remaining = (int) get_option( 'erp7sync_order_export_remaining', 0 );
					if ( $remaining > 0 ) {
						update_option( 'erp7sync_order_export_remaining', max( 0, $remaining - 1 ) );
					}
					$this->logger->info(
						sprintf( erp7sync_log_text( 'Order %1$d (%2$s) is outside the export date range; not exported.' ), $order_id, gmdate( 'Y-m-d', $erp7sync_ts ) ),
						'order'
					);
					return false;
				}
			}

			// Export order to Odoo FIRST, then update count only on success.
			$order_sync = new ERP7Sync_Order_Sync();
			$result = $order_sync->sync_order( $order_id );

			// Verify the order was actually synced by checking the meta.
			// sync_order may return true even if the order was skipped (e.g., pending status).
			$order_after = wc_get_order( $order_id );
			$was_synced = false;
			if ( $order_after ) {
				$was_synced = 'yes' === erp7sync_get_order_meta( $order_after, '_erp7sync_synced', true );
			}

			// Decrement remaining count for all processed orders (success, skipped, or failed).
			$remaining = (int) get_option( 'erp7sync_order_export_remaining', 0 );
			if ( $remaining > 0 ) {
				update_option( 'erp7sync_order_export_remaining', max( 0, $remaining - 1 ) );
			}

			// Only count as success if:
			// 1. sync_order returned true AND
			// 2. The order was not already synced AND
			// 3. The order is now marked as synced (was actually exported, not skipped).
			if ( true === $result && ! $already_synced && $was_synced ) {
				// Increment successful export count.
				$successful = (int) get_option( 'erp7sync_order_export_successful', 0 );
				update_option( 'erp7sync_order_export_successful', $successful + 1 );
				update_option( 'erp7sync_order_export_last_sync', current_time( 'mysql' ) );

				// Update customer count if customer was synced with order.
				if ( $order_after ) {
					$customer_id = $order_after->get_customer_id();
					if ( $customer_id ) {
						$customer_synced = function_exists( 'erp7sync_get_user_meta' ) ? erp7sync_get_user_meta( $customer_id, '_erp7sync_synced', true ) : get_user_meta( $customer_id, '_erp7sync_synced', true );
						if ( 'yes' === $customer_synced ) {
							// Customer was synced, trigger dashboard update.
							// The dashboard will refresh on next page load.
							// phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedIf -- Intentional placeholder for future dashboard update trigger
						}
					}
				}

				$this->logger->info(
					sprintf( erp7sync_log_text( 'Successfully exported order %d to Odoo' ), $order_id ),
					'order'
				);
				erp7sync_log_item(
					'order-export',
					/* translators: %d: WooCommerce order number */
					sprintf( __( 'Order export SUCCESS: #%d → Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $order_id ),
					'success'
				);
			} elseif ( $already_synced ) {
				// Order was already synced, don't count as new export.
				$this->logger->info(
					sprintf( erp7sync_log_text( 'Order %d was already synced to Odoo, skipping' ), $order_id ),
					'order'
				);
			} else {
				// Order was skipped or failed. Determine the specific reason.
				$order_after = wc_get_order( $order_id );
				$skip_reason = 'Unknown reason';
				
				if ( $order_after ) {
					$order_status = $order_after->get_status();
					$sync_error = erp7sync_get_order_meta( $order_after, '_erp7sync_sync_error', true );
					
					if ( in_array( $order_status, array( 'pending', 'failed', 'cancelled' ), true ) ) {
						$skip_reason = sprintf( 'Order status is "%s" — not enabled in the export status settings (Orders tab)', $order_status );
					} elseif ( ! empty( $sync_error ) ) {
						$skip_reason = sprintf( 'Sync error: %s', $sync_error );
					} elseif ( $result === false ) {
						$skip_reason = 'sync_order() returned false (sync failed)';
					} else {
						$skip_reason = 'Order was not marked as synced (may have no valid line items or validation failed)';
					}
				} else {
					$skip_reason = 'Order not found after sync attempt';
				}
				
				$this->logger->warning(
					sprintf( erp7sync_log_text( 'Order %d was skipped or failed to export: %s' ), $order_id, $skip_reason ),
					'order'
				);
			}

			return false; // Remove from queue.

		} catch ( Exception $e ) {
			$this->logger->error(
				sprintf( erp7sync_log_text( 'Exception exporting order %d: %s' ), $order_id, $e->getMessage() ),
				'order'
			);
			return false;
		}
	}

	/**
	 * Complete: Called when queue is empty
	 */
	protected function complete() {
		parent::complete();

		$total = (int) get_option( 'erp7sync_order_export_count', 0 );
		$successful = (int) get_option( 'erp7sync_order_export_successful', 0 );
		$remaining = (int) get_option( 'erp7sync_order_export_remaining', 0 );
		// These counters are shared: the connector queue adds to "successful",
		// and a stop or reset puts the total back to 0 while orders can still
		// finish. Subtracting them as they stood printed "1 exported, -1
		// skipped or failed (of 0 total)" (QA BUG-16). A run covers at least
		// what it exported, and nothing it skipped is negative.
		$total   = max( $total, $successful + $remaining );
		$skipped = max( 0, $total - $successful - $remaining );

		erp7sync_set_order_export_running( false );
		update_option( 'erp7sync_order_export_completed_at', current_time( 'mysql' ) );

		$quota_skipped = (int) get_option( 'erp7sync_order_export_quota_skipped', 0 );

		// Persist this run's result BEFORE resetting counters, so the Orders tab
		// (Scheduled Export → Last Sync Information) can show run totals.
		update_option(
			'erp7sync_order_export_last_result',
			array(
				'total'         => $total,
				'successful'    => $successful,
				'skipped'       => max( 0, $skipped ),
				'quota_skipped' => $quota_skipped,
				'completed_at'  => current_time( 'mysql' ),
			),
			false
		);

		// Reset the run's counters for the next one. The total was left behind,
		// so a single live order later finished as "1 exported, 4 skipped or
		// failed (of 5 total)" — the previous batch's total (QA 19 Oct).
		update_option( 'erp7sync_order_export_successful', 0 );
		update_option( 'erp7sync_order_export_count', 0 );
		update_option( 'erp7sync_order_export_remaining', 0 );
		delete_option( 'erp7sync_order_export_counted_ids' );

		$this->logger->success(
			sprintf(
				erp7sync_log_text( 'Order export completed: %d exported, %d skipped or failed (of %d total).' ),
				$successful,
				$skipped,
				$total
			) . ( $quota_skipped > 0 ? sprintf( ' %d more orders were not sent — free plan limit.', $quota_skipped ) : '' ),
			'order-export'
		);

		// Clear any stop flag.
		delete_option( 'erp7sync_order_export_stop' );
	}

	/**
	 * Cancel process and clear all queued batches
	 */
	public function cancel_process() {
		delete_option( 'erp7sync_order_export_stop' );
		erp7sync_set_order_export_running( false );

		// Clear ALL batches from queue (not just one)
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Clear background-process batch options.
		$key_pattern = $wpdb->esc_like( $this->identifier . '_batch_' ) . '%';
		
		// Delete all batch options
		$deleted = $wpdb->query( $wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
			$key_pattern
		) );
		
		if ( $deleted > 0 ) {
			$this->logger->info( sprintf( erp7sync_log_text( 'Order export: Deleted %d batch(es) from queue' ), $deleted ), 'order-export' );
		}

		// phpcs:enable
		
		// Clear process lock
		delete_site_transient( $this->identifier . '_process_lock' );
		
		// Clear scheduled cron events
		wp_clear_scheduled_hook( $this->cron_hook_identifier );
		$timestamp = wp_next_scheduled( $this->cron_hook_identifier );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, $this->cron_hook_identifier );
		}

		parent::cancel_process();
	}

	/**
	 * Check if process should stop
	 *
	 * @return bool
	 */
	protected function should_stop() {
		return (bool) get_option( 'erp7sync_order_export_stop', false );
	}

	/**
	 * Override handle to check stop flag
	 */
	public function handle() {
		$this->lock_process();

		do {
			if ( $this->should_stop() ) {
				$this->cancel_process();
				break;
			}

			$batch = $this->get_batch();

			if ( empty( $batch->data ) ) {
				break;
			}

			foreach ( $batch->data as $key => $value ) {
				if ( $this->should_stop() ) {
					break;
				}

				$task = $this->task( $value );

				if ( false !== $task ) {
					$batch->data[ $key ] = $task;
				} else {
					unset( $batch->data[ $key ] );
				}

				if ( $this->time_exceeded() || $this->memory_exceeded() ) {
					break;
				}
			}

			if ( ! empty( $batch->data ) ) {
				$this->update( $batch->key, $batch->data );
			} else {
				$this->delete( $batch->key );
			}
		} while ( ! $this->time_exceeded() && ! $this->memory_exceeded() && ! $this->is_queue_empty() );

		$this->unlock_process();

		if ( ! $this->is_queue_empty() && ! $this->should_stop() ) {
			$this->dispatch();
		} else {
			$this->complete();
		}

		if ( ! defined( 'ERP7SYNC_ORDER_EXPORT_SKIP_DIE' ) || ! ERP7SYNC_ORDER_EXPORT_SKIP_DIE ) {
			wp_die();
		}
	}

	/**
	 * Run one batch of the queue (for direct invocation from wake handler when loopback fails).
	 * Caller may set ERP7SYNC_ORDER_EXPORT_SKIP_DIE to true before calling so handle() returns instead of wp_die().
	 */
	public function run_handle() {
		if ( $this->is_process_running() || $this->is_queue_empty() ) {
			return;
		}
		$this->handle();
	}
}
