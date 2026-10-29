<?php
/**
 * Batch Callback Handler
 *
 * Handles batch callbacks without closures (WordPress-safe)
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Batch Callback Handler
 *
 * Static methods for batch callbacks that can be serialized
 */
class ERP7Sync_Batch_Callbacks {

	/**
	 * Handle order import batch completion
	 *
	 * @param ERP7Sync_Batch $batch Batch instance.
	 * @return void
	 */
	public static function orders_completed( $batch ) {
		$logger = new ERP7Sync_Logger();
		$logger->info(
			sprintf( erp7sync_log_text( 'Queue Batch %s: Completed - %d jobs succeeded' ), $batch->id, $batch->completed_jobs ),
			'order-import'
		);
	}

	/**
	 * Handle order import batch failures
	 *
	 * @param ERP7Sync_Batch $batch Batch instance.
	 * @return void
	 */
	public static function orders_failed( $batch ) {
		$logger = new ERP7Sync_Logger();
		$logger->warning(
			sprintf( erp7sync_log_text( 'Queue Batch %s: Had %d failures out of %d jobs' ), $batch->id, $batch->failed_jobs, $batch->total_jobs ),
			'order-import'
		);
	}

	/**
	 * Handle order import batch finally (always runs)
	 *
	 * @param ERP7Sync_Batch $batch Batch instance.
	 * @return void
	 */
	public static function orders_finally( $batch ) {
		// This runs after batch completes (success or failure)
		// Can be used for cleanup or final logging
	}

	/**
	 * Handle cron order import batch completion
	 * Updates last sync date when batch completes successfully
	 *
	 * @param ERP7Sync_Batch $batch Batch instance.
	 * @return void
	 */
	public static function cron_orders_completed( $batch ) {
		$logger = new ERP7Sync_Logger();
		$logger->info(
			sprintf( erp7sync_log_text( 'Cron Queue Batch %s: Completed - %d jobs succeeded' ), $batch->id, $batch->completed_jobs ),
			'cron'
		);

		// Update last sync date when batch completes
		// Note: We can't access order IDs from here, so we update based on current time
		// The actual order ID tracking happens in individual jobs if needed
		update_option( 'erp7sync_order_import_last_sync_date', time() );
	}

	/**
	 * Handle cron order import batch failures
	 *
	 * @param ERP7Sync_Batch $batch Batch instance.
	 * @return void
	 */
	public static function cron_orders_failed( $batch ) {
		$logger = new ERP7Sync_Logger();
		$logger->warning(
			sprintf( erp7sync_log_text( 'Cron Queue Batch %s: Had %d failures out of %d jobs' ), $batch->id, $batch->failed_jobs, $batch->total_jobs ),
			'cron'
		);
	}

	/**
	 * Handle product import batch completion
	 *
	 * @param ERP7Sync_Batch $batch Batch instance.
	 * @return void
	 */
	public static function products_completed( $batch ) {
		if ( ! class_exists( 'ERP7Sync_Batch' ) ) {
			return;
		}

		$logger = new ERP7Sync_Logger();
		$logger->info(
			sprintf( erp7sync_log_text( 'Queue Batch %s: Product import completed - %d jobs succeeded' ), $batch->id, $batch->completed_jobs ),
			'product-import'
		);

		// Update remaining count
		$remaining = (int) get_option( 'erp7sync_product_import_remaining', 0 );
		$new_remaining = max( 0, $remaining - $batch->completed_jobs );
		update_option( 'erp7sync_product_import_remaining', $new_remaining );
		update_option( 'erp7sync_product_import_last_sync', current_time( 'mysql' ) );

		// Check if all batches are complete
		$total = (int) get_option( 'erp7sync_product_import_count', 0 );
		$batch_ids = get_option( 'erp7sync_product_import_batch_ids', array() );
		
		// Verify all batches are actually complete
		$all_batches_complete = true;
		if ( ! empty( $batch_ids ) && is_array( $batch_ids ) ) {
			foreach ( $batch_ids as $batch_id ) {
				$batch = ERP7Sync_Batch::find( $batch_id );
				if ( $batch && ! $batch->finished() ) {
					$all_batches_complete = false;
					break;
				}
			}
		}
		
		if ( ( $new_remaining <= 0 && $total > 0 ) || ( $all_batches_complete && $total > 0 ) ) {
			// All products processed
			update_option( 'erp7sync_product_import_running', false );
			delete_transient( 'erp7sync_import_in_progress' );
			update_option( 'erp7sync_product_import_completed_at', current_time( 'mysql' ) );
			delete_option( 'erp7sync_product_import_batch_ids' ); // Clean up
			$logger->info(
				sprintf( erp7sync_log_text( '[Product Import] All batches completed: %d products imported' ), $total ),
				'product-import'
			);
		}
	}

	/**
	 * Handle product import batch failures
	 *
	 * @param ERP7Sync_Batch $batch Batch instance.
	 * @return void
	 */
	public static function products_failed( $batch ) {
		if ( ! class_exists( 'ERP7Sync_Batch' ) ) {
			return;
		}

		$logger = new ERP7Sync_Logger();
		$logger->warning(
			sprintf( erp7sync_log_text( 'Queue Batch %s: Product import had %d failures out of %d jobs' ), $batch->id, $batch->failed_jobs, $batch->total_jobs ),
			'product-import'
		);

		// Update remaining count (failed jobs are still "processed")
		$remaining = (int) get_option( 'erp7sync_product_import_remaining', 0 );
		$processed = $batch->completed_jobs + $batch->failed_jobs;
		$new_remaining = max( 0, $remaining - $processed );
		update_option( 'erp7sync_product_import_remaining', $new_remaining );

		// Check if all batches are complete
		$total = (int) get_option( 'erp7sync_product_import_count', 0 );
		$batch_ids = get_option( 'erp7sync_product_import_batch_ids', array() );
		
		// Verify all batches are actually complete
		$all_batches_complete = true;
		if ( ! empty( $batch_ids ) && is_array( $batch_ids ) ) {
			foreach ( $batch_ids as $batch_id ) {
				$batch_check = ERP7Sync_Batch::find( $batch_id );
				if ( $batch_check && ! $batch_check->finished() ) {
					$all_batches_complete = false;
					break;
				}
			}
		}
		
		if ( ( $new_remaining <= 0 && $total > 0 ) || ( $all_batches_complete && $total > 0 ) ) {
			// All products processed (some may have failed)
			update_option( 'erp7sync_product_import_running', false );
			delete_transient( 'erp7sync_import_in_progress' );
			update_option( 'erp7sync_product_import_completed_at', current_time( 'mysql' ) );
			delete_option( 'erp7sync_product_import_batch_ids' ); // Clean up
			$logger->info(
				sprintf( erp7sync_log_text( '[Product Import] All batches completed: %d succeeded, %d failed' ), $batch->completed_jobs, $batch->failed_jobs ),
				'product-import'
			);
		}
	}
}
