<?php
/**
 * Pro Cron — product/customer/inventory scheduled sync and API queues.
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pro cron handlers for catalog sync.
 */
class ERP7Sync_Pro_Cron {

	/**
	 * Logger.
	 *
	 * @var ERP7Sync_Logger
	 */
	private $logger;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->logger = class_exists( 'ERP7Sync_Logger' ) ? new ERP7Sync_Logger() : null;

		add_action( 'erp7sync_sync_products', array( $this, 'sync_products' ) );
		add_action( 'erp7sync_sync_customers', array( $this, 'sync_customers' ) );
		add_action( 'erp7sync_sync_stock', array( $this, 'sync_stock' ) );
		add_action( 'erp7sync_sync_price', array( $this, 'sync_price' ) );
		add_action( 'erp7sync_process_api_queue_products', array( $this, 'process_api_queue_products' ) );
		add_action( 'erp7sync_process_api_queue_product_import', array( $this, 'process_api_queue_product_import' ) );
		add_action( 'erp7sync_process_api_queue_inventory_sync', array( $this, 'process_api_queue_inventory_sync' ) );
		add_action( 'erp7sync_process_api_queue_customers', array( $this, 'process_api_queue_customers' ) );

		// Hook into Lite unified dispatcher to process Pro queues.
		add_filter( 'erp7sync_process_api_queue_all_pro', array( $this, 'process_pro_queues_in_dispatcher' ), 10, 1 );
		add_action( 'erp7sync_schedule_pro_cron_events', array( $this, 'schedule_events' ) );
	}

	/**
	 * Process Pro queue types; return whether more work remains.
	 *
	 * @param bool $has_more Accumulated flag from Lite.
	 * @return bool
	 */
	public function process_pro_queues_in_dispatcher( $has_more ) {
		$has_more = $this->process_api_queue_products( false ) || $has_more;
		$has_more = $this->process_api_queue_product_import( false ) || $has_more;
		$has_more = $this->process_api_queue_inventory_sync( false ) || $has_more;
		$has_more = $this->process_api_queue_customers( false ) || $has_more;
		return $has_more;
	}

	/**
	 * Schedule Pro sync crons (called from Lite schedule_events via action).
	 *
	 * @param string $interval          Default sync interval.
	 * @param array  $unified_settings  Unified settings array.
	 */
	public function schedule_events( $interval = 'hourly', $unified_settings = array() ) {
		if ( ! is_array( $unified_settings ) ) {
			$unified_settings = get_option( 'erp7sync_integration_settings', array() );
		}
		if ( empty( $interval ) ) {
			$interval = erp7sync_get_setting( 'sync_interval', 'hourly' );
		}

		$product_sync_enabled = ( $unified_settings['product_sync_enabled'] ?? 'yes' ) === 'yes';
		$inventory_master     = ( $unified_settings['inventory_sync_enabled'] ?? 'yes' ) === 'yes';
		$stock_frequency      = $unified_settings['stock_update_frequency'] ?? 'hourly';
		$price_frequency      = $unified_settings['price_update_frequency'] ?? 'hourly';

		if ( ! $product_sync_enabled ) {
			wp_clear_scheduled_hook( 'erp7sync_sync_products' );
		} elseif ( ! wp_next_scheduled( 'erp7sync_sync_products' ) ) {
			wp_schedule_event( time(), $interval, 'erp7sync_sync_products' );
		}

		if ( ! $inventory_master ) {
			wp_clear_scheduled_hook( 'erp7sync_sync_stock' );
			wp_clear_scheduled_hook( 'erp7sync_sync_price' );
		} else {
			if ( 'yes' !== erp7sync_get_setting( 'product_import_update_stocks', 'no' ) ) {
				wp_clear_scheduled_hook( 'erp7sync_sync_stock' );
			}
			if ( 'yes' !== erp7sync_get_setting( 'product_import_update_price', 'no' ) ) {
				wp_clear_scheduled_hook( 'erp7sync_sync_price' );
			}
		}

		if ( ! wp_next_scheduled( 'erp7sync_sync_customers' ) ) {
			wp_schedule_event( time(), $interval, 'erp7sync_sync_customers' );
		}

		if ( $inventory_master && 'yes' === erp7sync_get_setting( 'product_import_update_stocks', 'no' ) ) {
			if ( ! wp_next_scheduled( 'erp7sync_sync_stock' ) ) {
				wp_schedule_event( time(), $stock_frequency, 'erp7sync_sync_stock' );
			}
		}

		if ( $inventory_master && 'yes' === erp7sync_get_setting( 'product_import_update_price', 'no' ) ) {
			if ( ! wp_next_scheduled( 'erp7sync_sync_price' ) ) {
				wp_schedule_event( time(), $price_frequency, 'erp7sync_sync_price' );
			}
		}
	}

	/**
	 * Extract middleware job id from queued API response.
	 *
	 * @param array|WP_Error $result API result.
	 * @return string
	 */
	private function get_queued_job_id( $result ) {
		if ( ! empty( $result['job']['id'] ) ) {
			return is_numeric( $result['job']['id'] ) ? (string) $result['job']['id'] : sanitize_text_field( (string) $result['job']['id'] );
		}
		if ( isset( $result['jobId'] ) && $result['jobId'] !== '' ) {
			return is_numeric( $result['jobId'] ) ? (string) $result['jobId'] : sanitize_text_field( (string) $result['jobId'] );
		}
		if ( isset( $result['job_id'] ) && $result['job_id'] !== '' ) {
			return is_numeric( $result['job_id'] ) ? (string) $result['job_id'] : sanitize_text_field( (string) $result['job_id'] );
		}
		// Some middleware versions only send queued=true without a job id.
		if ( ! empty( $result['queued'] ) ) {
			return null;
		}
		return null;
	}

	/**
	 * Ask Lite cron to schedule the unified API queue dispatcher.
	 *
	 * @param int $delay_seconds Delay.
	 */
	private function schedule_api_queue_all( $delay_seconds = 5 ) {
		if ( class_exists( 'ERP7Sync_Integration' ) ) {
			$plugin = ERP7Sync_Integration::get_instance();
			// is_callable(), not method_exists(): the latter reports true for a
			// private method, so a visibility change turns this guarded delegation
			// into a fatal instead of falling through to the direct schedule below.
			if ( $plugin && isset( $plugin->cron ) && is_object( $plugin->cron ) && is_callable( array( $plugin->cron, 'schedule_api_queue_all' ) ) ) {
				$plugin->cron->schedule_api_queue_all( $delay_seconds );
				return;
			}
		}
		if ( ! wp_next_scheduled( 'erp7sync_process_api_queue_all' ) ) {
			wp_schedule_single_event( time() + max( 1, (int) $delay_seconds ), 'erp7sync_process_api_queue_all' );
		}
	}

	/**
	 * Process API request queue for product export.
	 *
	 * Uses the same wp_odoo_api_queue table with type=product_export.
	 * Sends product data to middleware; if middleware returns queued job_id, we wait for webhook.
	 */
	public function process_api_queue_products( $reschedule = true ) {
		if ( ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
			return false;
		}

		$api_queue  = new ERP7Sync_Api_Queue();
		// Default unchanged; throughput now comes from more passes per run.
		$batch_size = max( 1, min( 50, (int) apply_filters( 'erp7sync_product_export_per_tick', 10 ) ) );

		if ( ! class_exists( 'ERP7Sync_API_JSON2' ) ) {
			$this->logger->error( 'Product export API queue: ERP7Sync_API_JSON2 not loaded', 'product' );
			return false;
		}
		$middleware_api = new ERP7Sync_API_JSON2();

		$rows = $api_queue->reserve_next( ERP7Sync_Api_Queue::TYPE_PRODUCT_EXPORT, $batch_size );
		if ( empty( $rows ) ) {
			// Count pending BY STATUS, not count_pending(): the latter only sees
			// rows available right now, so a run whose rows are all in retry
			// backoff reads as finished and the flag is cleared mid-run. Under a
			// rate limit that is the normal state, and the progress panel and
			// widget would vanish while the run was still very much alive.
			$pending = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_EXPORT, ERP7Sync_Api_Queue::STATUS_PENDING );
			$awaiting = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_EXPORT, ERP7Sync_Api_Queue::STATUS_AWAITING_WEBHOOK );

			// If nothing left to send and nothing awaiting webhook, finalize realtime progress if it was running.
			//
			// Only when the active realtime run is actually the export. The
			// erp7sync_realtime_* options are shared by the products, inventory
			// and export variants, so without this type check an idle export
			// worker — which runs on every dispatcher pass — finalised whatever
			// run was live. An inventory sync of 1,737 products was marked
			// finished seconds after starting: flag cleared, remaining zeroed,
			// progress panel and widget gone, while the queue kept working.
			if ( 0 === $pending && 0 === $awaiting
				&& 'export' === get_option( 'erp7sync_realtime_sync_type', '' )
				&& get_option( 'erp7sync_realtime_sync_running', false ) ) {
				update_option( 'erp7sync_realtime_sync_running', false );
				update_option( 'erp7sync_realtime_sync_remaining', 0 );
				update_option( 'erp7sync_realtime_sync_completed_at', current_time( 'mysql' ) );
				$erp7sync_pe_skipped = (int) get_option( 'erp7sync_product_export_quota_skipped', 0 );
				if ( $erp7sync_pe_skipped > 0 ) {
					$erp7sync_pe_total = (int) get_option( 'erp7sync_product_export_batch_total', 0 );
					$this->logger->warning( sprintf( 'Product export capped at %1$d of %2$d products (free plan limit).', max( 0, $erp7sync_pe_total - $erp7sync_pe_skipped ), $erp7sync_pe_total ), 'product' );
				}
			}
			return false;
		}

		// Logs are stored as an array of entries {time,message,type}.
		$logs = get_option( 'erp7sync_realtime_sync_logs', array() );
		if ( ! is_array( $logs ) ) {
			$logs = array();
		}

		foreach ( $rows as $row ) {
			$product_id = isset( $row['payload']['product_id'] ) ? absint( $row['payload']['product_id'] ) : 0;
			if ( ! $product_id ) {
				$api_queue->mark_failed( $row['id'], __( 'Invalid product_id in payload', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
				$logs[] = array( 'time' => current_time( 'mysql' ), 'message' => '✗ Invalid product_id in payload', 'type' => 'error' );
				continue;
			}

			$product = wc_get_product( $product_id );
			if ( ! $product || ! is_a( $product, 'WC_Product' ) ) {
				$api_queue->mark_failed( $row['id'], __( 'Product not found', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
				$logs[] = array( 'time' => current_time( 'mysql' ), 'message' => sprintf( '✗ Product %d not found', $product_id ), 'type' => 'error' );
				// Count as processed (final).
				$this->increment_realtime_processed_and_decrement_remaining();
				continue;
			}

			$this->logger->info( sprintf( 'Product export queue: sending product %d to middleware (connector)', $product_id ), 'product' );
			$logs[] = array( 'time' => current_time( 'mysql' ), 'message' => sprintf( 'Sending product %d to middleware...', $product_id ), 'type' => 'info' );
			// Use legacy bulk endpoint in queued mode to get a middleware job id (+ X-Queue: 1).
			$result = $middleware_api->sync_products_bulk_sync_queued( array( $product ) );

			if ( is_wp_error( $result ) ) {
				$err_msg = $result->get_error_message();
				$this->logger->error( sprintf( 'Product export API queue: product %d - %s', $product_id, $err_msg ), 'product' );
				$api_queue->release_for_retry( $row['id'], (int) pow( 2, (int) $row['attempts'] + 1 ) );
				$logs[] = array( 'time' => current_time( 'mysql' ), 'message' => sprintf( '✗ Product %d error: %s (will retry)', $product_id, $err_msg ), 'type' => 'error' );
				continue;
			}

			// Middleware queued the job: save job_id and wait for webhook to update product/meta and progress.
			$job_id = $this->get_queued_job_id( $result );
			if ( $job_id ) {
				if ( $api_queue->mark_awaiting_webhook( $row['id'], $job_id ) ) {
					$this->logger->info( sprintf( 'Product export queue: product %d queued on middleware (job_id: %s). waiting for response.', $product_id, $job_id ), 'product' );
					$logs[] = array( 'time' => current_time( 'mysql' ), 'message' => sprintf( 'Queued on middleware (job_id: %s). Waiting for callback...', $job_id ), 'type' => 'info' );
				} else {
					$api_queue->release_for_retry( $row['id'], (int) pow( 2, (int) $row['attempts'] + 1 ) );
				}
				continue;
			}

			// Synchronous response: finalize now.
			if ( isset( $result['success'] ) && $result['success'] ) {
				$api_queue->mark_completed( $row['id'] );
				update_post_meta( $product_id, '_odoo_synced', 'yes' );
				update_post_meta( $product_id, '_odoo_synced_date', current_time( 'mysql' ) );
				if ( isset( $result['data']['odoo_product_id'] ) ) {
					update_post_meta( $product_id, '_odoo_product_id', sanitize_text_field( (string) $result['data']['odoo_product_id'] ) );
				}
				if ( function_exists( 'erp7sync_apply_variant_mappings_from_product_export_webhook' ) && ! empty( $result['data'] ) && is_array( $result['data'] ) ) {
					erp7sync_apply_variant_mappings_from_product_export_webhook( $product_id, $result['data'], $result );
				}
				delete_post_meta( $product_id, '_odoo_sync_error' );
				delete_post_meta( $product_id, '_odoo_sync_error_date' );
				$logs[] = array( 'time' => current_time( 'mysql' ), 'message' => sprintf( '✓ Product %d exported', $product_id ), 'type' => 'info' );
			} else {
				$err_msg = isset( $result['message'] ) ? (string) $result['message'] : __( 'Middleware returned error', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				$this->logger->error( sprintf( 'Product export API queue: product %d - %s', $product_id, $err_msg ), 'product' );
				$api_queue->mark_failed( $row['id'], sanitize_text_field( $err_msg ) );
				update_post_meta( $product_id, '_odoo_sync_error', sanitize_text_field( $err_msg ) );
				update_post_meta( $product_id, '_odoo_sync_error_date', current_time( 'mysql' ) );
				$logs[] = array( 'time' => current_time( 'mysql' ), 'message' => sprintf( '✗ Product %d failed: %s', $product_id, $err_msg ), 'type' => 'error' );
			}

			$this->increment_realtime_processed_and_decrement_remaining();
		}

		// Keep only last 200 log entries.
		if ( count( $logs ) > 200 ) {
			$logs = array_slice( $logs, -200 );
		}
		update_option( 'erp7sync_realtime_sync_logs', $logs );

		$pending = $api_queue->count_pending( ERP7Sync_Api_Queue::TYPE_PRODUCT_EXPORT );
		if ( $reschedule && $pending > 0 ) {
			$this->schedule_api_queue_all( 5 );
		}
		return $pending > 0;
	}


	/**
	 * Process API request queue for product import (Odoo -> WooCommerce).
	 *
	 * Queue rows: type=product_import, payload={template_id: <odoo product.template id>}
	 * Worker sends request to middleware; if middleware queues, we wait for webhook with final product data.
	 */
	public function process_api_queue_product_import( $reschedule = true ) {
		if ( ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
			return false;
		}
		$api_queue  = new ERP7Sync_Api_Queue();
		$unified_settings = get_option( 'erp7sync_integration_settings', array() );
		$batch_size       = absint( $unified_settings['product_import_batch_size'] ?? 25 );
		$batch_size       = max( 1, min( 250, $batch_size ) );
		$import_per_tick  = (int) apply_filters( 'erp7sync_product_import_webhook_process_per_tick', 5 );
		$import_per_tick  = max( 1, min( 25, $import_per_tick ) );
		// Dispatching is cheap locally — an HTTP POST that returns a job id — but
		// each one becomes several Odoo reads service-side, and Odoo Online
		// throttles bursts hard. 20 produced 7k+ 429s on a 1.2k-product import,
		// so the default stays conservative; the service paces itself and the
		// filter is there for stores whose Odoo can take more.
		$dispatch_per_tick = (int) apply_filters( 'erp7sync_product_import_dispatch_per_tick', 10 );
		$dispatch_per_tick = max( 1, min( max( 50, $batch_size ), $dispatch_per_tick ) );
		$did_work         = false;

		$stop = (bool) get_option( 'erp7sync_product_import_stop', false );
		if ( $stop ) {
			if ( function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
				erp7sync_append_realtime_sync_log( __( 'Product import stopped by user (queue cleared).', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), 'warning' );
			}
			$api_queue->delete_pending_by_type( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT );
			update_option( 'erp7sync_product_import_running', false );
			update_option( 'erp7sync_product_import_remaining', 0 );
			delete_transient( 'erp7sync_import_in_progress' );
			delete_option( 'erp7sync_product_import_stop' );
			return false;
		}

		// Background import: apply received webhook payloads. Drain within a
		// time budget instead of one small batch per tick — cron ticks are not
		// reliable (Local/wp-cron races), and relying on the NEXT tick left
		// dozens of rows parked in webhook_received indefinitely.
		if ( function_exists( 'erp7sync_process_product_import_queue_row' ) ) {
			// Clamp to the dispatcher's run budget. Six flows each opening their
			// own 10s budget would blow a 45s run wide open; outside a run the
			// helper returns PHP_FLOAT_MAX, so behaviour is unchanged.
			$apply_deadline = min(
				microtime( true ) + (float) apply_filters( 'erp7sync_product_import_apply_time_budget', 10 ),
				erp7sync_api_queue_run_deadline()
			);
			do {
				if ( get_option( 'erp7sync_product_import_stop', false ) ) {
					break;
				}
				$webhook_rows = $api_queue->reserve_webhook_received( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, $import_per_tick );
				if ( empty( $webhook_rows ) ) {
					break;
				}
				$did_work = true;
				foreach ( $webhook_rows as $webhook_row ) {
					if ( get_option( 'erp7sync_product_import_stop', false ) ) {
						break 2;
					}
					erp7sync_process_product_import_queue_row( $webhook_row );
				}
			} while ( microtime( true ) < $apply_deadline );
		}

		// Back-pressure. Dispatching puts a row into awaiting_webhook and starts
		// its timeout clock, but the service may be pacing itself against Odoo's
		// rate limit and take far longer than that clock to get to it. Firing the
		// whole catalogue at once therefore times out rows the service was going
		// to handle — 320 of 1201 in one run, every one of them waiting the full
		// window without ever being attempted.
		//
		// Only keep a bounded number of rows in flight, so each is dispatched
		// close to when it will actually be processed. This paces the plugin to
		// whatever throughput the service is achieving, automatically.
		$in_flight = (int) $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, ERP7Sync_Api_Queue::STATUS_AWAITING_WEBHOOK )
			+ (int) $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, ERP7Sync_Api_Queue::STATUS_WEBHOOK_RECEIVED );
		$max_in_flight = max( 1, (int) apply_filters( 'erp7sync_product_import_max_in_flight', 60 ) );
		if ( $in_flight >= $max_in_flight ) {
			// Work remains, but it is the service's turn — come back next pass.
			return true;
		}
		$dispatch_per_tick = min( $dispatch_per_tick, $max_in_flight - $in_flight );

		$rows = $api_queue->reserve_next( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, $dispatch_per_tick );
		if ( empty( $rows ) ) {
			if ( ! $did_work ) {
				// Rows whose middleware webhook never arrived (dead job, undeliverable
				// callback) must not block completion forever: time them out as failed.
				if ( method_exists( $api_queue, 'fail_stale_awaiting_webhook' ) ) {
					// Must exceed the longest the service may hold a job. When Odoo
					// rate limits, the service defers that host's jobs for up to
					// 5 minutes before even attempting them, so a 5-minute window
					// here would time out work that is still perfectly alive —
					// failing rows the service was about to complete.
					$stale_minutes = (int) apply_filters( 'erp7sync_product_import_webhook_timeout_minutes', 15 );
					$timed_out     = $api_queue->fail_stale_awaiting_webhook( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, $stale_minutes );
					if ( $timed_out > 0 ) {
						for ( $i = 0; $i < $timed_out; $i++ ) {
							$this->decrement_product_import_remaining();
						}
						$this->logger->warning( sprintf( '[Product Import] %d job(s) timed out waiting for the middleware webhook; marked failed so the run can complete.', $timed_out ), 'product-import' );
						if ( function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
							/* translators: %d: number of timed-out jobs */
							erp7sync_append_realtime_sync_log( sprintf( __( '%d job(s) timed out waiting for the middleware webhook — marked failed.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $timed_out ), 'warning' );
						}
					}
				}
				// By status, not count_pending() — see the note in the product
				// export worker: backing-off rows would otherwise mark the run
				// complete while it is still going.
				$pending    = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, ERP7Sync_Api_Queue::STATUS_PENDING );
				$awaiting   = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, ERP7Sync_Api_Queue::STATUS_AWAITING_WEBHOOK );
				$received   = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, ERP7Sync_Api_Queue::STATUS_WEBHOOK_RECEIVED );
				$processing = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, ERP7Sync_Api_Queue::STATUS_PROCESSING );
				if ( 0 === $pending && 0 === $awaiting && 0 === $received && 0 === $processing && get_option( 'erp7sync_product_import_running', false ) ) {
					update_option( 'erp7sync_product_import_running', false );
					update_option( 'erp7sync_product_import_completed_at', current_time( 'mysql' ) );
					update_option( 'erp7sync_product_import_remaining', 0 );
					delete_transient( 'erp7sync_import_in_progress' );
					$completed_count = (int) $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, ERP7Sync_Api_Queue::STATUS_COMPLETED );
					$failed_count    = (int) $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, ERP7Sync_Api_Queue::STATUS_FAILED );
					if ( method_exists( $this->logger, 'success' ) && 0 === $failed_count ) {
						$this->logger->success( sprintf( 'Product import completed: %d imported, %d failed.', $completed_count, $failed_count ), 'product-import' );
					} else {
						$this->logger->warning( sprintf( 'Product import completed: %d imported, %d failed.', $completed_count, $failed_count ), 'product-import' );
					}
					if ( 'products' === get_option( 'erp7sync_realtime_sync_type', '' ) ) {
						if ( function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
							/* translators: 1: imported count, 2: failed count */
							erp7sync_append_realtime_sync_log( sprintf( __( 'Product import completed: %1$d imported, %2$d failed.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $completed_count, $failed_count ), $failed_count > 0 ? 'warning' : 'info' );
						}
						update_option( 'erp7sync_realtime_sync_running', false );
						update_option( 'erp7sync_realtime_sync_remaining', 0 );
					}
				}
			}
			if ( $did_work ) {
				$pending    = $api_queue->count_pending( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT );
				$processing = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, ERP7Sync_Api_Queue::STATUS_PROCESSING );
				$awaiting   = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, ERP7Sync_Api_Queue::STATUS_AWAITING_WEBHOOK );
				$received   = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, ERP7Sync_Api_Queue::STATUS_WEBHOOK_RECEIVED );
				if ( $reschedule && ( $pending > 0 || $processing > 0 || $awaiting > 0 || $received > 0 ) ) {
					$this->schedule_api_queue_all( 5 );
				}
				return ( $pending > 0 || $processing > 0 || $awaiting > 0 || $received > 0 );
			}
			return false;
		}

		$did_work = true;

		if ( ! class_exists( 'ERP7Sync_API' ) ) {
			$this->logger->error( 'Product import API queue: ERP7Sync_API not loaded', 'product-import' );
			return false;
		}
		if ( ! class_exists( 'ERP7Sync_Product_Sync' ) ) {
			// The product-sync class file is in the Lite loader's admin/cron-only
			// list, but this apply loop can also run on REST requests (webhook
			// receipt triggers immediate processing). Lazy-load it here — the
			// resolver prefers the Pro copy of the file automatically.
			if ( function_exists( 'erp7sync_resolve_include_path' ) ) {
				$erp7sync_product_sync_file = erp7sync_resolve_include_path( 'class-odoo-wc-product-sync.php' );
				if ( $erp7sync_product_sync_file ) {
					require_once $erp7sync_product_sync_file;
				}
			}
		}
		if ( ! class_exists( 'ERP7Sync_Product_Sync' ) ) {
			$this->logger->error( 'Product import API queue: ERP7Sync_Product_Sync not loaded', 'product-import' );
			return false;
		}

		$api          = new ERP7Sync_API();
		$product_sync = new ERP7Sync_Product_Sync();

		foreach ( $rows as $row ) {
			
			if ( get_option( 'erp7sync_product_import_stop', false ) ) {
				$api_queue->mark_failed( $row['id'], __( 'Stopped by user', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
				if ( function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
					erp7sync_append_realtime_sync_log( __( 'Row skipped: import stopped by user.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), 'warning' );
				}
				$this->decrement_product_import_remaining();
				continue;
			}

			$template_id = isset( $row['payload']['template_id'] ) ? absint( $row['payload']['template_id'] ) : 0;
			if ( ! $template_id ) {
				$api_queue->mark_failed( $row['id'], __( 'Invalid template_id in payload', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
				if ( function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
					erp7sync_append_realtime_sync_log( __( 'Invalid template ID in queue row — marked failed.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), 'error' );
				}
				$this->decrement_product_import_remaining();
				continue;
			}
			
			$this->logger->info( sprintf( 'Product import queue: requesting template %d from middleware', $template_id ), 'product-import' );
			erp7sync_log_item(
				'product-import',
				/* translators: %d: Odoo product template id */
				sprintf( __( 'Product import STARTED: Odoo template %d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $template_id ),
				'started'
			);
			if ( function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
				erp7sync_append_realtime_sync_log(
					sprintf(
						/* translators: %d: Odoo product.template ID */
						__( 'Requesting product template %d from middleware…', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						$template_id
					),
					'info'
				);
			}
			$backend = $api->get_backend();
			$result = $backend->import_product( $template_id );
			
			if ( is_wp_error( $result ) ) {
				$err_msg = $result->get_error_message();
				erp7sync_log_item(
					'product-import',
					/* translators: 1: Odoo product template id, 2: failure reason */
					sprintf( __( 'Product import FAILED: Odoo template %1$d — %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $template_id, $err_msg ),
					'failed'
				);
				if ( function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
					erp7sync_append_realtime_sync_log(
						sprintf(
							/* translators: 1: template id, 2: error */
							__( 'Template %1$d: API error — %2$s (will retry)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
							$template_id,
							$err_msg
						),
						'warning'
					);
				}
				$api_queue->release_for_retry( $row['id'], (int) pow( 2, (int) $row['attempts'] + 1 ) );
				continue;
			}

			// Middleware queued the job: save job_id and wait for webhook to import product into WooCommerce.
			$job_id = $this->get_queued_job_id( $result );
			
			if ( $job_id ) {
				if ( $api_queue->mark_awaiting_webhook( $row['id'], $job_id ) ) {
					$this->logger->info( sprintf( 'Product import queue: template %d queued on middleware (job_id: %s). waiting for response.', $template_id, $job_id ), 'product-import' );
					if ( function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
						erp7sync_append_realtime_sync_log(
							sprintf(
								/* translators: 1: template id, 2: middleware job id */
								__( 'Template %1$d: queued on middleware (job %2$s) — waiting for response…', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
								$template_id,
								$job_id
							),
							'info'
						);
					}
				} else {
					if ( function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
						erp7sync_append_realtime_sync_log(
							sprintf(
								/* translators: %d: template id */
								__( 'Template %d: could not mark awaiting webhook — will retry', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
								$template_id
							),
							'warning'
						);
					}
					$api_queue->release_for_retry( $row['id'], (int) pow( 2, (int) $row['attempts'] + 1 ) );
				}
				continue;
			}

			// Synchronous response: import into WooCommerce now.
			if ( isset( $result['success'] ) && $result['success'] && ! empty( $result['data'] ) && is_array( $result['data'] ) ) {
				$imported_id = $product_sync->import_from_odoo( $result['data'] );
				if ( is_wp_error( $imported_id ) ) {
					$api_queue->mark_failed( $row['id'], $imported_id->get_error_message() );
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
				} else {
					$api_queue->mark_completed( $row['id'] );
					update_option( 'erp7sync_product_import_last_sync', current_time( 'mysql' ) );
					if ( function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
						erp7sync_append_realtime_sync_log(
							sprintf(
								/* translators: 1: Odoo template id, 2: WooCommerce product id */
								__( 'Template %1$d: imported → WooCommerce product #%2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
								$template_id,
								(string) $imported_id
							),
							'info'
						);
					}
				}
				$this->decrement_product_import_remaining();
			} else {
				$err_msg = isset( $result['message'] ) ? (string) $result['message'] : __( 'Middleware returned error', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				$api_queue->mark_failed( $row['id'], sanitize_text_field( $err_msg ) );
				if ( function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
					erp7sync_append_realtime_sync_log(
						sprintf(
							/* translators: 1: template id, 2: message */
							__( 'Template %1$d: middleware error — %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
							$template_id,
							$err_msg
						),
						'error'
					);
				}
				$this->decrement_product_import_remaining();
			}
		}

		$pending    = $api_queue->count_pending( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT );
		$processing = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, ERP7Sync_Api_Queue::STATUS_PROCESSING );
		$awaiting   = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, ERP7Sync_Api_Queue::STATUS_AWAITING_WEBHOOK );
		$received   = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, ERP7Sync_Api_Queue::STATUS_WEBHOOK_RECEIVED );
		if ( $reschedule && ( $pending > 0 || $processing > 0 || $awaiting > 0 || $received > 0 ) ) {
			$this->schedule_api_queue_all( 5 );
		}
		return ( $pending > 0 || $processing > 0 || $awaiting > 0 || $received > 0 );
	}


	/**
	 * Process API request queue for inventory sync (Odoo -> WooCommerce stock/price updates).
	 *
	 * Queue rows: type=inventory_sync, payload={template_id, update_stock, update_price, warehouses, quantity_type}
	 * Worker sends request to middleware; if middleware queues, we wait for webhook with final product data.
	 */
	public function process_api_queue_inventory_sync( $reschedule = true ) {
		if ( ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
			return false;
		}
		$api_queue  = new ERP7Sync_Api_Queue();
		// Raised: inventory rows are the cheapest in the system (stock/price meta
		// writes) and the highest-volume recurring flow.
		$batch_size = max( 1, min( 100, (int) apply_filters( 'erp7sync_inventory_sync_per_tick', 25 ) ) );

		$rows = $api_queue->reserve_next( ERP7Sync_Api_Queue::TYPE_INVENTORY_SYNC, $batch_size );
		if ( empty( $rows ) ) {
			return false;
		}

		if ( ! class_exists( 'ERP7Sync_API' ) ) {
			$this->logger->error( 'Inventory sync API queue: ERP7Sync_API not loaded', 'inventory-sync' );
			return false;
		}

		$api = new ERP7Sync_API();

		foreach ( $rows as $row ) {
			$template_id   = isset( $row['payload']['template_id'] ) ? absint( $row['payload']['template_id'] ) : 0;
			$update_stock  = isset( $row['payload']['update_stock'] ) ? (bool) $row['payload']['update_stock'] : true;
			$update_price  = isset( $row['payload']['update_price'] ) ? (bool) $row['payload']['update_price'] : true;
			$warehouses    = isset( $row['payload']['warehouses'] ) && is_array( $row['payload']['warehouses'] ) ? array_map( 'absint', $row['payload']['warehouses'] ) : array();
			$quantity_type = isset( $row['payload']['quantity_type'] ) ? sanitize_text_field( (string) $row['payload']['quantity_type'] ) : 'available';

			if ( ! $template_id ) {
				$api_queue->mark_failed( $row['id'], __( 'Invalid template_id in payload', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
				continue;
			}

			$this->logger->info( sprintf( 'Inventory sync queue: requesting template %d from middleware', $template_id ), 'inventory-sync' );
			// Console + Logs tab. The console helper defaults to products-only, so
			// an inventory run must name its own type or every line is dropped.
			erp7sync_append_realtime_sync_log(
				/* translators: %d: Odoo product template id */
				sprintf( __( 'Template %d: requesting stock/price from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $template_id ),
				'info',
				'inventory'
			);
			erp7sync_log_item(
				'inventory-sync',
				/* translators: %d: Odoo product template id */
				sprintf( __( 'Inventory sync STARTED: Odoo template %d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $template_id ),
				'started'
			);
			$backend = $api->get_backend();
			$result = method_exists( $backend, 'import_inventory' ) ? $backend->import_inventory( $template_id, $warehouses, $quantity_type ) : $backend->import_product( $template_id, $warehouses, $quantity_type );

			if ( is_wp_error( $result ) ) {
				$api_queue->release_for_retry( $row['id'], (int) pow( 2, (int) $row['attempts'] + 1 ) );
				continue;
			}

			$job_id = $this->get_queued_job_id( $result );
			if ( $job_id ) {
				if ( ! $api_queue->mark_awaiting_webhook( $row['id'], $job_id ) ) {
					$api_queue->release_for_retry( $row['id'], (int) pow( 2, (int) $row['attempts'] + 1 ) );
				}
				continue;
			}

			if ( isset( $result['success'] ) && $result['success'] && ! empty( $result['data'] ) && is_array( $result['data'] ) ) {
				$applied = erp7sync_apply_inventory_sync_data( $template_id, $result['data'], $update_stock, $update_price );
				if ( is_wp_error( $applied ) ) {
					$api_queue->mark_failed( $row['id'], $applied->get_error_message() );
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
				// Update realtime sync counters for inventory runs (so UI progress moves).
				$this->increment_realtime_processed_and_decrement_remaining();
			} else {
				$err_msg = isset( $result['message'] ) ? (string) $result['message'] : __( 'Middleware returned error', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				$api_queue->mark_failed( $row['id'], sanitize_text_field( $err_msg ) );
				erp7sync_append_realtime_sync_log(
					/* translators: 1: template id, 2: failure reason */
					sprintf( __( 'Template %1$d: failed — %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $template_id, $err_msg ),
					'error',
					'inventory'
				);
				erp7sync_log_item(
					'inventory-sync',
					/* translators: 1: template id, 2: failure reason */
					sprintf( __( 'Inventory sync FAILED: Odoo template %1$d — %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $template_id, $err_msg ),
					'failed'
				);
				// Finalized (failed) - still count as processed so UI doesn't stick at 0%.
				$this->increment_realtime_processed_and_decrement_remaining();
				$failed = (int) get_option( 'erp7sync_realtime_sync_failed', 0 );
				update_option( 'erp7sync_realtime_sync_failed', $failed + 1 );
			}
		}

		$pending = $api_queue->count_pending( ERP7Sync_Api_Queue::TYPE_INVENTORY_SYNC );
		if ( $reschedule && $pending > 0 ) {
			$this->schedule_api_queue_all( 5 );
		}
		return $pending > 0;
	}


	/**
	 * Process API request queue for customer export (WooCommerce -> Odoo).
	 *
	 * Queue rows: type=customer_export, payload={customer_id: <user id>}
	 * Worker sends customer to middleware; if middleware queues, we wait for webhook to update user meta.
	 */
	public function process_api_queue_customers( $reschedule = true ) {
		if ( ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
			return false;
		}
		$api_queue  = new ERP7Sync_Api_Queue();
		// Default unchanged; throughput now comes from more passes per run.
		$batch_size = max( 1, min( 50, (int) apply_filters( 'erp7sync_customer_export_per_tick', 10 ) ) );

		$rows = $api_queue->reserve_next( ERP7Sync_Api_Queue::TYPE_CUSTOMER_EXPORT, $batch_size );
		if ( empty( $rows ) ) {
			// By status, not count_pending() — backing-off rows must keep the
			// run alive, or the export reads as finished under a rate limit.
			$pending  = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_CUSTOMER_EXPORT, ERP7Sync_Api_Queue::STATUS_PENDING );
			$awaiting = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_CUSTOMER_EXPORT, ERP7Sync_Api_Queue::STATUS_AWAITING_WEBHOOK );
			if ( 0 === $pending && 0 === $awaiting && get_option( 'erp7sync_customer_export_running', false ) ) {
				$remaining = (int) get_option( 'erp7sync_customer_export_remaining', 0 );
				if ( 0 === $remaining ) {
					update_option( 'erp7sync_customer_export_running', false );
					update_option( 'erp7sync_customer_export_completed_at', current_time( 'mysql' ) );
					$this->logger->info( '[Customer Export] API queue empty. Completed.', 'customer-export' );
				}
			}
			return false;
		}

		if ( ! class_exists( 'ERP7Sync_API_JSON2' ) ) {
			$this->logger->error( 'Customer export API queue: ERP7Sync_API_JSON2 not loaded', 'customer-export' );
			return false;
		}
		$middleware_api = new ERP7Sync_API_JSON2();

		foreach ( $rows as $row ) {
			$customer_id = isset( $row['payload']['customer_id'] ) ? absint( $row['payload']['customer_id'] ) : 0;
			if ( ! $customer_id ) {
				$api_queue->mark_failed( $row['id'], __( 'Invalid customer_id in payload', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
				$this->decrement_customer_export_remaining();
				continue;
			}

			try {
				$customer = new WC_Customer( $customer_id );
			} catch ( Exception $e ) {
				$this->logger->error( sprintf( 'Customer export API queue: customer %d - %s', $customer_id, $e->getMessage() ), 'customer-export' );
				$api_queue->mark_failed( $row['id'], $e->getMessage() );
				$this->decrement_customer_export_remaining();
				continue;
			}
			if ( ! $customer || ! is_a( $customer, 'WC_Customer' ) ) {
				$api_queue->mark_failed( $row['id'], __( 'Customer not found', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
				$this->decrement_customer_export_remaining();
				continue;
			}

			$this->logger->info( sprintf( 'Customer export queue: sending customer %d to middleware', $customer_id ), 'customer-export' );
			$erp7sync_cu = get_userdata( (int) $customer_id );
			erp7sync_log_item(
				'customer-export',
				/* translators: %s: customer email or id */
				sprintf(
					__( 'Customer export STARTED: %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					( $erp7sync_cu && ! empty( $erp7sync_cu->user_email ) ) ? $erp7sync_cu->user_email : sprintf( '#%d', (int) $customer_id )
				),
				'started'
			);
			$result = $middleware_api->sync_customers( array( $customer ) );

			if ( is_wp_error( $result ) ) {
				$err_msg = $result->get_error_message();
				$this->logger->error( sprintf( 'Customer export API queue: customer %d - %s', $customer_id, $err_msg ), 'customer-export' );
				$api_queue->release_for_retry( $row['id'], (int) pow( 2, (int) $row['attempts'] + 1 ) );
				continue;
			}

			// Middleware queued the job: save job_id and wait for webhook.
			$job_id = $this->get_queued_job_id( $result );
			if ( $job_id ) {
				if ( $api_queue->mark_awaiting_webhook( $row['id'], $job_id ) ) {
					$this->logger->info( sprintf( 'Customer export queue: customer %d queued on middleware (job_id: %s). waiting for response.', $customer_id, $job_id ), 'customer-export' );
				} else {
					$api_queue->release_for_retry( $row['id'], (int) pow( 2, (int) $row['attempts'] + 1 ) );
				}
				continue;
			}

			// Synchronous response: finalize now.
			if ( isset( $result['success'] ) && $result['success'] ) {
				$api_queue->mark_completed( $row['id'] );
				update_option( 'erp7sync_customer_export_last_sync', current_time( 'mysql' ) );
				update_user_meta( $customer_id, '_odoo_synced', 'yes' );
				update_user_meta( $customer_id, '_odoo_synced_date', current_time( 'mysql' ) );
				if ( ! empty( $result['data']['odoo_customer_id'] ) ) {
					update_user_meta( $customer_id, '_odoo_customer_id', absint( $result['data']['odoo_customer_id'] ) );
				}
				$this->logger->info( sprintf( 'Customer export queue: customer %d exported', $customer_id ), 'customer-export' );
			} else {
				$err_msg = isset( $result['message'] ) ? (string) $result['message'] : __( 'Middleware returned error', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				$this->logger->error( sprintf( 'Customer export API queue: customer %d - %s', $customer_id, $err_msg ), 'customer-export' );
				$api_queue->mark_failed( $row['id'], sanitize_text_field( $err_msg ) );
			}
			$this->decrement_customer_export_remaining();
		}

		$pending = $api_queue->count_pending( ERP7Sync_Api_Queue::TYPE_CUSTOMER_EXPORT );
		if ( $reschedule && $pending > 0 ) {
			$this->schedule_api_queue_all( 5 );
		}
		return $pending > 0;
	}


	public function decrement_customer_export_remaining() {
		$remaining = (int) get_option( 'erp7sync_customer_export_remaining', 0 );
		if ( $remaining > 0 ) {
			update_option( 'erp7sync_customer_export_remaining', max( 0, $remaining - 1 ) );
		}
	}


	public function decrement_product_import_remaining() {
		$remaining = (int) get_option( 'erp7sync_product_import_remaining', 0 );
		if ( $remaining > 0 ) {
			update_option( 'erp7sync_product_import_remaining', max( 0, $remaining - 1 ) );
		}
	}


	/**
	 * Update realtime sync counters when an item is finalized (completed/failed).
	 */
	public function increment_realtime_processed_and_decrement_remaining() {
		$processed  = (int) get_option( 'erp7sync_realtime_sync_processed', 0 );
		$remaining  = (int) get_option( 'erp7sync_realtime_sync_remaining', 0 );
		update_option( 'erp7sync_realtime_sync_processed', $processed + 1 );
		if ( $remaining > 0 ) {
			update_option( 'erp7sync_realtime_sync_remaining', max( 0, $remaining - 1 ) );
		}
	}


	/**
	 * Unified sync for products and inventory from Odoo.
	 * Handles both product import and inventory sync in a single cron job.
	 */
	public function sync_products() {
		if ( function_exists( 'erp7sync_can_use_feature' ) && ! erp7sync_can_use_feature( 'products' ) ) {
			return; // Plan inactive: skip instead of spamming the service with denied requests.
		}
		$pro_active = ( defined( 'ERP7SYNC_PRO_ACTIVE' ) && ERP7SYNC_PRO_ACTIVE )
			|| ( function_exists( 'erp7sync_is_pro_active' ) && erp7sync_is_pro_active() );
		if ( ! $pro_active ) {
			return;
		}

		$unified_settings = get_option( 'erp7sync_integration_settings', array() );
		$product_sync_enabled = ( $unified_settings['product_sync_enabled'] ?? 'yes' ) === 'yes';
		$product_import_enabled = ( $unified_settings['product_import_enabled'] ?? 'no' ) === 'yes';
		$inventory_master = ( $unified_settings['inventory_sync_enabled'] ?? 'yes' ) === 'yes';
		$stock_sync_on = ( $unified_settings['product_import_update_stocks'] ?? 'no' ) === 'yes';
		$price_sync_on = ( $unified_settings['product_import_update_price'] ?? 'no' ) === 'yes';

		// If nothing is enabled for this job, skip (product import gated by master; inventory gated by inventory master).
		$run_import = $product_sync_enabled && $product_import_enabled;
		$run_inventory = $inventory_master && ( $stock_sync_on || $price_sync_on );
		if ( ! $run_import && ! $run_inventory ) {
			return;
		}

		// Handle product import only when master and product import are both enabled.
		if ( $run_import ) {
			$this->sync_products_import();
		}

		// Handle inventory/price sync when enabled (independent of product import master).
		if ( $run_inventory ) {
			$this->sync_inventory_and_price();
		}
	}


	/**
	 * Sync products import from Odoo.
	 */
	public function sync_products_import() {
		// Check if process is already running.
		if ( get_option( 'erp7sync_product_import_running', false ) ) {
			$this->logger->info( 'Product import already running, skipping', 'cron' );
			return;
		}

		$this->logger->info( 'Starting scheduled product import from Odoo', 'cron' );

		// Get batch size from settings.
		$unified_settings = get_option( 'erp7sync_integration_settings', array() );
		$batch_size = absint( $unified_settings['product_import_batch_size'] ?? 25 );
		// Ensure batch size doesn't exceed 250.
		if ( $batch_size > 250 ) {
			$batch_size = 250;
		}
		// Ensure batch size is one of the allowed values.
		$allowed_batch_sizes = array( 50, 100, 150, 200, 250 );
		if ( ! in_array( $batch_size, $allowed_batch_sizes, true ) ) {
			$batch_size = 100; // Default.
		}

		// Get product template IDs to import from Odoo (NOT product.product/variants).
		// Use the proper method that fetches product.template IDs only.
		$api = new ERP7Sync_API();
		// Conditions will be normalized in get_product_template_ids_for_import to ensure sale_ok and active filters
		$conditions = array(
			array( 'sale_ok', '=', 1 ),
			array( 'active', '=', 1 ),
		);
		
		$this->logger->info( 'Fetching product template IDs from Odoo (saleable and active templates only)', 'cron' );
		$product_template_ids = $api->get_product_template_ids_for_import( $conditions );

		if ( is_wp_error( $product_template_ids ) ) {
			$this->logger->error( 'Failed to fetch product templates from Odoo for import: ' . $product_template_ids->get_error_message(), 'cron' );
			return;
		}

		if ( empty( $product_template_ids ) || ! is_array( $product_template_ids ) ) {
			$this->logger->info( 'No product templates found in Odoo to import', 'cron' );
			return;
		}

		$this->logger->info(
			sprintf( 'Found %d product template IDs from Odoo (before batch limit)', count( $product_template_ids ) ),
			'cron'
		);

		// Apply batch size limit to template IDs — and on the free plan, also
		// the remaining monthly product allowance (fail open when unknown).
		$erp7sync_sched_cap = $batch_size;
		$erp7sync_quota_rem = function_exists( 'erp7sync_get_quota_remaining' ) ? erp7sync_get_quota_remaining( 'products' ) : null;
		if ( null !== $erp7sync_quota_rem ) {
			if ( 0 === $erp7sync_quota_rem ) {
				$this->logger->warning( 'Scheduled product import skipped: monthly free product sync limit reached.', 'cron' );
				return;
			}
			if ( $erp7sync_quota_rem < $erp7sync_sched_cap ) {
				$erp7sync_sched_cap = $erp7sync_quota_rem;
				$this->logger->warning( sprintf( 'Scheduled product import capped at %d (free plan limit).', $erp7sync_sched_cap ), 'cron' );
			}
		}
		$product_template_ids = array_slice( $product_template_ids, 0, $erp7sync_sched_cap );

		$this->logger->info(
			sprintf( 'After applying batch size limit (%d): %d product template IDs to queue', $batch_size, count( $product_template_ids ) ),
			'cron'
		);

		// Enqueue product templates into API queue (wp_odoo_api_queue) so middleware_job_id/webhook flow works.
		if ( ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
			$this->logger->error( 'Product import cron: ERP7Sync_Api_Queue not loaded', 'cron' );
			return;
		}
		$api_queue = new ERP7Sync_Api_Queue();
		if ( method_exists( $api_queue, 'delete_completed_and_failed_for_type' ) ) {
			$cleared = $api_queue->delete_completed_and_failed_for_type( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT );
			if ( $cleared ) {
				$this->logger->info( sprintf( 'Scheduled product import: removed %d completed/failed queue row(s) before new batch.', (int) $cleared ), 'cron' );
			}
		}
		$enqueued  = 0;
		foreach ( $product_template_ids as $template_id ) {
			$template_id = absint( $template_id );
			if ( $template_id <= 0 ) {
				continue;
			}
			// enqueue() de-dupes pending rows with same type+payload.
			if ( false !== $api_queue->enqueue( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, array( 'template_id' => $template_id ) ) ) {
				$enqueued++;
			}
		}

		if ( $enqueued > 0 ) {
			$this->logger->info( sprintf( 'Queued %d product template IDs for import into API queue', $enqueued ), 'cron' );

			// Update status (keeps existing UI/progress behavior).
			update_option( 'erp7sync_product_import_running', true );
			set_transient( 'erp7sync_import_in_progress', true, 3600 );
			update_option( 'erp7sync_product_import_count', $enqueued );
			update_option( 'erp7sync_product_import_remaining', $enqueued );

			// Kick unified dispatcher so processing starts quickly.
			if ( method_exists( $this, 'schedule_api_queue_all' ) ) {
				$this->schedule_api_queue_all( 5 );
			}
		}
	}


	/**
	 * Sync customers to Odoo.
	 */
	public function sync_customers() {
		if ( function_exists( 'erp7sync_can_use_feature' ) && ! erp7sync_can_use_feature( 'customers' ) ) {
			return; // Plan inactive: skip instead of spamming the service with denied requests.
		}
		$pro_active = ( defined( 'ERP7SYNC_PRO_ACTIVE' ) && ERP7SYNC_PRO_ACTIVE )
			|| ( function_exists( 'erp7sync_is_pro_active' ) && erp7sync_is_pro_active() );
		if ( ! $pro_active ) {
			return;
		}

		if ( ! erp7sync_can_use_feature( 'customers' ) ) {
			return;
		}

		// Customer Export to Odoo.
		if ( 'yes' !== erp7sync_get_setting( 'customer_export_enabled', 'no' ) ) {
			return;
		}

		// Check if process is already running.
		if ( get_option( 'erp7sync_customer_export_running', false ) ) {
			$this->logger->info( 'Customer export already running, skipping', 'cron' );
			return;
		}

		$this->logger->info( 'Starting scheduled customer export to Odoo', 'cron' );

		// Get selected roles from settings.
		$unified_settings = get_option( 'erp7sync_integration_settings', array() );
		$export_roles = $unified_settings['customer_export_roles'] ?? array();
		if ( ! is_array( $export_roles ) ) {
			$export_roles = array();
		}

		// If no roles selected, skip export.
		if ( empty( $export_roles ) ) {
			$this->logger->warning( 'Customer export: No user roles selected. Please select at least one user role in Customer Export settings.', 'cron' );
			return;
		}

		$this->logger->info( 'Customer export: Exporting users with roles: ' . implode( ', ', $export_roles ), 'cron' );

		// Get users with selected roles who are not yet synced.
		$users = array();
		foreach ( $export_roles as $role ) {
			$role_users = get_users(
				array(
					'role' => sanitize_text_field( $role ),
					'number' => 500,
					// Both synced-marker families count as exported (see
					// ajax_export_customers) — re-export would duplicate.
					'meta_query' => array(
						'relation' => 'AND',
						array(
							'key' => '_odoo_synced',
							'compare' => 'NOT EXISTS',
						),
						array(
							'key' => '_erp7sync_synced',
							'compare' => 'NOT EXISTS',
						),
					),
				)
			);
			$users = array_merge( $users, $role_users );
		}

		// Remove duplicates (users can have multiple roles).
		$unique_users = array();
		$user_ids_seen = array();
		foreach ( $users as $user ) {
			if ( ! in_array( $user->ID, $user_ids_seen, true ) ) {
				$unique_users[] = $user;
				$user_ids_seen[] = $user->ID;
			}
		}
		$users = $unique_users;

		$customer_ids = array_map(
			function ( $user ) {
				return $user->ID;
			},
			$users
		);

		if ( empty( $customer_ids ) ) {
			$this->logger->info( 'No customers found to export to Odoo', 'cron' );
			return;
		}

		// Free plan: cap the batch at the remaining customer allowance.
		$erp7sync_cust_batch_total = count( $customer_ids );
		$erp7sync_cust_skipped     = 0;
		$erp7sync_cust_cap         = function_exists( 'erp7sync_get_quota_remaining' ) ? erp7sync_get_quota_remaining( 'customers' ) : null;
		if ( null !== $erp7sync_cust_cap && $erp7sync_cust_batch_total > $erp7sync_cust_cap ) {
			if ( 0 === $erp7sync_cust_cap ) {
				$this->logger->warning( sprintf( 'Scheduled customer export skipped: monthly free customer sync limit reached (%d customers waiting).', $erp7sync_cust_batch_total ), 'cron' );
				return;
			}
			$customer_ids          = array_slice( $customer_ids, 0, $erp7sync_cust_cap );
			$erp7sync_cust_skipped = $erp7sync_cust_batch_total - $erp7sync_cust_cap;
			$this->logger->warning( sprintf( 'Scheduled customer export capped at %1$d of %2$d (free plan limit; %3$d skipped).', count( $customer_ids ), $erp7sync_cust_batch_total, $erp7sync_cust_skipped ), 'cron' );
		}

		// Queue customers for background export.
		$processor = new ERP7Sync_Customer_Export();

		foreach ( $customer_ids as $customer_id ) {
			$processor->push_to_queue( $customer_id );
		}

		$processor->save()->dispatch();

		// Update status.
		erp7sync_sync_log_reset( 'customer_export' );
		update_option( 'erp7sync_customer_export_running', true );
		update_option( 'erp7sync_customer_export_count', count( $customer_ids ) );
		update_option( 'erp7sync_customer_export_remaining', count( $customer_ids ) );
		update_option( 'erp7sync_customer_export_batch_total', $erp7sync_cust_batch_total );
		update_option( 'erp7sync_customer_export_quota_skipped', $erp7sync_cust_skipped );

		$this->logger->info(
			sprintf( 'Queued %d customers for export to Odoo', count( $customer_ids ) ),
			'cron'
		);
	}


	/**
	 * Unified inventory and price sync from Odoo.
	 */
	public function sync_inventory_and_price() {
		$unified_settings = get_option( 'erp7sync_integration_settings', array() );
		$inventory_master = ( $unified_settings['inventory_sync_enabled'] ?? 'yes' ) === 'yes';
		if ( ! $inventory_master ) {
			return;
		}
		$inventory_sync_enabled = ( $unified_settings['product_import_update_stocks'] ?? 'no' ) === 'yes';
		$price_sync_enabled = ( $unified_settings['product_import_update_price'] ?? 'no' ) === 'yes';

		// Check if process is already running.
		if ( get_option( 'erp7sync_realtime_sync_running', false ) ) {
			$this->logger->info( 'Inventory/Price sync skipped - real-time sync already running', 'cron' );
			return;
		}

		$update_price_with_stock = ( $unified_settings['stock_sync_update_price'] ?? 'no' ) === 'yes';
		
		// Determine what to sync
		$sync_inventory = $inventory_sync_enabled;
		$sync_price = $price_sync_enabled || ( $inventory_sync_enabled && $update_price_with_stock );

		// If neither sync is enabled, skip
		if ( ! $sync_inventory && ! $sync_price ) {
			$this->logger->info( 'Scheduled inventory/price sync skipped - both "Enable Stock Sync" and "Enable Price Sync" are disabled', 'cron' );
			return;
		}

		if ( $sync_inventory ) {
			$this->logger->info( 'Starting scheduled inventory sync from Odoo', 'cron' );
		}
		if ( $sync_price ) {
			$this->logger->info( 'Starting scheduled price sync from Odoo', 'cron' );
		}

		// Get filter settings
		$inventory_sync_categories = $unified_settings['inventory_sync_categories'] ?? array();
		$inventory_sync_category_ids = array_map( 'intval', $inventory_sync_categories );
		$warehouses = $unified_settings['inventory_sync_warehouses'] ?? array();
		$quantity_type = $unified_settings['inventory_sync_quantity_type'] ?? 'available';

		// Get all synced products.
		$args = array(
			'limit' => -1,
			'status' => 'publish',
			'meta_query' => array(
				array(
					'key' => '_odoo_synced',
					'value' => 'yes',
					'compare' => '=',
				),
			),
		);

		$products = wc_get_products( $args );
		$product_ids = array();
		$filtered_count = 0;

		foreach ( $products as $product ) {
			$odoo_id = get_post_meta( $product->get_id(), '_odoo_product_id', true );
			if ( ! $odoo_id ) {
				continue;
			}

			// Filter by category if setting is configured
			if ( ! empty( $inventory_sync_category_ids ) ) {
				$odoo_category_id = get_post_meta( $product->get_id(), '_odoo_category_id', true );
				
				// If category ID not in meta, try to get from Odoo (optional - can skip if not found)
				if ( ! $odoo_category_id ) {
					// Skip products without category if filtering is enabled
					$filtered_count++;
					continue;
				}
				
				// Check if product category is in selected categories
				if ( ! in_array( (int) $odoo_category_id, $inventory_sync_category_ids, true ) ) {
					$filtered_count++;
					continue; // Skip products not in selected categories
				}
			}

			$product_ids[] = $odoo_id;
		}

		if ( ! empty( $inventory_sync_category_ids ) && $filtered_count > 0 ) {
			$this->logger->info( 
				sprintf( 'Category filter applied: %d products filtered out, %d products will be synced', 
					$filtered_count, 
					count( $product_ids ) 
				), 
				'cron' 
			);
		}

		if ( empty( $product_ids ) ) {
			$this->logger->info( 'No synced products found for stock sync' . ( ! empty( $inventory_sync_categories ) ? ' (after category filtering)' : '' ), 'cron' );
			return;
		}

		// Queue for background processing.
		if ( ! class_exists( 'ERP7Sync_Realtime_Sync' ) ) {
			require_once ERP7SYNC_PLUGIN_DIR . 'includes/background-process/class-odoo-wc-realtime-sync.php';
		}

		$processor = new ERP7Sync_Realtime_Sync();

		foreach ( $product_ids as $odoo_id ) {
			$sync_type = 'inventory';
			if ( $sync_price && ! $sync_inventory ) {
				$sync_type = 'price';
			}
			$processor->push_to_queue( array( 
				'type' => $sync_type, 
				'id' => $odoo_id, 
				'update_stock' => $sync_inventory, // Pass stock sync enabled flag
				'update_price' => $sync_price,
				'warehouses' => $warehouses,
				'quantity_type' => $quantity_type,
			) );
		}

		$processor->save()->dispatch();

		// Update status.
		update_option( 'erp7sync_realtime_sync_running', true );
		update_option( 'erp7sync_realtime_sync_type', 'inventory' );
		update_option( 'erp7sync_realtime_sync_count', count( $product_ids ) );
		update_option( 'erp7sync_realtime_sync_remaining', count( $product_ids ) );
		update_option( 'erp7sync_realtime_sync_logs', array() );

		$sync_types = array();
		if ( $sync_inventory ) {
			$sync_types[] = 'inventory';
		}
		if ( $sync_price ) {
			$sync_types[] = 'price';
		}
		
		$this->logger->info(
			sprintf( 'Queued %d products for %s sync', count( $product_ids ), implode( ' and ', $sync_types ) ),
			'cron'
		);
	}


	/**
	 * Sync stock from Odoo (backward compatibility - calls unified sync).
	 */
	public function sync_stock() {
		if ( function_exists( 'erp7sync_can_use_feature' ) && ! erp7sync_can_use_feature( 'inventory' ) ) {
			return; // Plan inactive: skip instead of spamming the service with denied requests.
		}
		$pro_active = ( defined( 'ERP7SYNC_PRO_ACTIVE' ) && ERP7SYNC_PRO_ACTIVE )
			|| ( function_exists( 'erp7sync_is_pro_active' ) && erp7sync_is_pro_active() );
		if ( ! $pro_active ) {
			return;
		}

		$unified_settings = get_option( 'erp7sync_integration_settings', array() );
		$inventory_master = ( $unified_settings['inventory_sync_enabled'] ?? 'yes' ) === 'yes';
		$stock_sync_on = ( $unified_settings['product_import_update_stocks'] ?? 'no' ) === 'yes';
		if ( ! $inventory_master || ! $stock_sync_on ) {
			return;
		}
		$this->sync_inventory_and_price();
	}


	/**
	 * Sync price from Odoo (backward compatibility - calls unified sync).
	 */
	public function sync_price() {
		if ( function_exists( 'erp7sync_can_use_feature' ) && ! erp7sync_can_use_feature( 'inventory' ) ) {
			return; // Plan inactive: skip instead of spamming the service with denied requests.
		}
		$pro_active = ( defined( 'ERP7SYNC_PRO_ACTIVE' ) && ERP7SYNC_PRO_ACTIVE )
			|| ( function_exists( 'erp7sync_is_pro_active' ) && erp7sync_is_pro_active() );
		if ( ! $pro_active ) {
			return;
		}

		$unified_settings = get_option( 'erp7sync_integration_settings', array() );
		$inventory_master = ( $unified_settings['inventory_sync_enabled'] ?? 'yes' ) === 'yes';
		$price_sync_on = ( $unified_settings['product_import_update_price'] ?? 'no' ) === 'yes';
		if ( ! $inventory_master || ! $price_sync_on ) {
			return;
		}
		$this->sync_inventory_and_price();
	}


}
