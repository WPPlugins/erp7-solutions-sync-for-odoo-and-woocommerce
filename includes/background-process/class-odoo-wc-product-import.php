<?php
/**
 * Product Import Background Process
 * Imports products from Odoo to WooCommerce
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Ensure WP_Background_Process is available.
if ( ! class_exists( 'WP_Background_Process' ) ) {
	$erp7sync_wc_abspath = defined( 'WC_ABSPATH' ) ? WC_ABSPATH : ( defined( 'WC_PLUGIN_FILE' ) ? dirname( WC_PLUGIN_FILE ) . '/' : '' );
	if ( class_exists( 'WC_Background_Process' ) && $erp7sync_wc_abspath ) {
		// WooCommerce provides WP_Background_Process.
		require_once $erp7sync_wc_abspath . 'includes/abstracts/class-wc-background-process.php';
	} elseif ( $erp7sync_wc_abspath && file_exists( $erp7sync_wc_abspath . 'includes/libraries/wp-background-process.php' ) ) {
		// Fallback: try to load from WooCommerce libraries.
		require_once $erp7sync_wc_abspath . 'includes/libraries/wp-background-process.php';
	}
}

/**
 * Product Import Background Process Class
 */

if ( class_exists( 'ERP7Sync_Product_Import' ) ) {
	// Another copy (e.g. the Pro add-on's) already loaded — skip redeclaration.
	return;
}

class ERP7Sync_Product_Import extends WP_Background_Process {

	/**
	 * Action identifier
	 *
	 * @var string
	 */
	protected $action = 'odoo_wc_product_import';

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
	 * Task: Import a single product from Odoo
	 *
	 * @param mixed $item Product template ID from Odoo.
	 * @return bool|mixed False to remove from queue, or item to retry
	 */
	protected function task( $item ) {
		$template_id = absint( $item );

		if ( ! $template_id ) {
			$this->logger->warning( 'Invalid product template ID in import queue', 'product-import' );
			return false;
		}

		$this->logger->debug( sprintf( 'Processing product template ID: %d', $template_id ), 'product-import' );

		try {
			// Update remaining count BEFORE processing (so UI shows progress).
			$remaining = (int) get_option( 'erp7sync_product_import_remaining', 0 );
			if ( $remaining > 0 ) {
				update_option( 'erp7sync_product_import_remaining', max( 0, $remaining - 1 ) );
				update_option( 'erp7sync_product_import_last_sync', current_time( 'mysql' ) );
			}

			$this->logger->debug( sprintf( 'Fetching product data for template ID: %d', $template_id ), 'product-import' );

			// Fetch product data from Odoo via connector.
			$product_data = $this->api->import_product( $template_id );

			if ( is_wp_error( $product_data ) ) {
				$error_msg = $product_data->get_error_message();
				$this->logger->error(
					sprintf( 'Failed to fetch product data for template %d: %s', $template_id, $error_msg ),
					'product-import'
				);

				// Check for common error types and provide more actionable messages.
				if ( false !== strpos( $error_msg, '401' ) || false !== strpos( $error_msg, 'authentication' ) ) {
					$this->logger->error( 'Authentication failed - please check API credentials', 'product-import' );
				} elseif ( false !== strpos( $error_msg, '404' ) ) {
					$this->logger->error( 'Product not found in Odoo - template may have been deleted', 'product-import' );
				} elseif ( false !== strpos( $error_msg, 'timeout' ) ) {
					$this->logger->error( 'Request timeout - Odoo server may be slow or unresponsive', 'product-import' );
				}

				return false;
			}

			if ( ! isset( $product_data['success'] ) || ! $product_data['success'] ) {
				$message = isset( $product_data['message'] ) ? $product_data['message'] : 'Unknown API response error';

				// Provide more specific error messages based on the response.
				if ( false !== strpos( $message, 'not found' ) ) {
					$this->logger->error(
						sprintf( 'Product template %d not found in Odoo: %s', $template_id, $message ),
						'product-import'
					);
				} elseif ( false !== strpos( $message, 'permission' ) || false !== strpos( $message, 'access' ) ) {
					$this->logger->error(
						sprintf( 'Permission denied accessing product %d: %s', $template_id, $message ),
						'product-import'
					);
				} else {
					$this->logger->error(
						sprintf( 'Product import failed for template %d: %s', $template_id, $message ),
						'product-import'
					);
				}

				return false;
			}

			if ( ! isset( $product_data['data'] ) ) {
				$this->logger->error(
					sprintf( 'Product data missing for template ID %d', $template_id ),
					'product-import'
				);
				return false;
			}

			$this->logger->debug( sprintf( 'Importing product to WooCommerce for template ID: %d', $template_id ), 'product-import' );

			// Import product to WooCommerce.
			$product_sync = new ERP7Sync_Product_Sync();
			$result = $product_sync->import_from_odoo( $product_data['data'] );

			if ( is_wp_error( $result ) ) {
				$this->logger->error(
					sprintf(
						'Failed to create WooCommerce product for Odoo ID %d: %s',
						$template_id,
						$result->get_error_message()
					),
					'product-import'
				);
				return false;
			}

			$this->logger->debug(
				sprintf( 'Successfully imported product %d (WooCommerce ID: %d)', $template_id, $result ),
				'product-import'
			);

			return false; // Remove from queue.

		} catch ( Exception $e ) {
			$this->logger->error(
				sprintf(
					'Exception importing product %d: %s. Stack trace: %s',
					$template_id,
					$e->getMessage(),
					$e->getTraceAsString()
				),
				'product-import'
			);
			return false;
		}
	}

	/**
	 * Complete: Called when queue is empty
	 */
	protected function complete() {
		parent::complete();

		$total = (int) get_option( 'erp7sync_product_import_count', 0 );
		$remaining = (int) get_option( 'erp7sync_product_import_remaining', 0 );
		$success = $total - $remaining;

		update_option( 'erp7sync_product_import_running', false );
		delete_transient( 'erp7sync_import_in_progress' );
		update_option( 'erp7sync_product_import_completed_at', current_time( 'mysql' ) );

		$this->logger->info(
			sprintf(
				'[Product Import] Completed: %d products imported successfully out of %d total',
				$success,
				$total
			),
			'product-import'
		);

		// Clear any stop flag.
		delete_option( 'erp7sync_product_import_stop' );
	}

	/**
	 * Cancel process
	 */
	public function cancel_process() {
		delete_option( 'erp7sync_product_import_stop' );
		delete_transient( 'erp7sync_import_in_progress' );
		update_option( 'erp7sync_product_import_running', false );

		if ( ! $this->is_queue_empty() ) {
			$batch = $this->get_batch();
			if ( $batch ) {
				$this->delete( $batch->key );
			}
			wp_clear_scheduled_hook( $this->cron_hook_identifier );
		}

		parent::cancel_process();
	}

	/**
	 * Check if process should stop
	 *
	 * @return bool
	 */
	protected function should_stop() {
		return (bool) get_option( 'erp7sync_product_import_stop', false );
	}

	/**
	 * Override handle to check stop flag
	 */
	public function handle() {
		$this->logger->debug( 'Background process handle() called', 'product-import' );

		$this->lock_process();

		$processed_count = 0;
		do {
			if ( $this->should_stop() ) {
			$this->logger->debug( 'Process stopped by stop flag', 'product-import' );
				$this->cancel_process();
				break;
			}

			$batch = $this->get_batch();

			if ( empty( $batch->data ) ) {
			$this->logger->debug( 'No batch data found, queue may be empty', 'product-import' );
				break;
			}

		$this->logger->debug( sprintf( 'Processing batch with %d items', count( $batch->data ) ), 'product-import' );

			foreach ( $batch->data as $key => $value ) {
				if ( $this->should_stop() ) {
					$this->logger->info( 'Process stopped during batch processing', 'product-import' );
					break;
				}

				$task = $this->task( $value );
				$processed_count++;

				if ( false !== $task ) {
					$batch->data[ $key ] = $task;
				} else {
					unset( $batch->data[ $key ] );
				}

				if ( $this->time_exceeded() || $this->memory_exceeded() ) {
					$this->logger->info( 'Time or memory limit exceeded, stopping batch', 'product-import' );
					break;
				}
			}

			if ( ! empty( $batch->data ) ) {
				$this->update( $batch->key, $batch->data );
				$this->logger->info( sprintf( 'Updated batch, %d items remaining', count( $batch->data ) ), 'product-import' );
			} else {
				$this->delete( $batch->key );
				$this->logger->info( 'Batch completed and deleted', 'product-import' );
			}
		} while ( ! $this->time_exceeded() && ! $this->memory_exceeded() && ! $this->is_queue_empty() );

		$this->unlock_process();

		$this->logger->info( sprintf( 'Processed %d items in this batch', $processed_count ), 'product-import' );

		if ( ! $this->is_queue_empty() && ! $this->should_stop() ) {
			$this->logger->info( 'Queue not empty, dispatching next batch', 'product-import' );
			$this->dispatch();
		} else {
			$this->logger->info( 'Queue empty or stopped, completing process', 'product-import' );
			$this->complete();
		}

		wp_die();
	}
}
