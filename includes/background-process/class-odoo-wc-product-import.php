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
	/**
	 * Warm the API client's template cache for everything in this batch.
	 *
	 * Chunked so one enormous batch does not ask Odoo for a single vast
	 * response; 50 templates per call keeps payloads sane while still turning
	 * 2N round trips into 2 per chunk.
	 *
	 * @param array $items Queue items (template ids).
	 * @return void
	 */
	protected function prefetch_batch( $items ) {
		if ( ! is_array( $items ) || count( $items ) < 2 ) {
			return; // nothing to save on a single item
		}
		// Resolve the backend explicitly. $this->api is the ERP7Sync_API facade,
		// which forwards unknown calls through __call — and method_exists() does
		// not see magic methods, so probing the facade always said "no" and this
		// prefetch silently never ran. Ask the object that actually has it.
		$backend = method_exists( $this->api, 'get_backend' ) ? $this->api->get_backend() : $this->api;
		if ( ! is_object( $backend ) || ! method_exists( $backend, 'prefetch_templates' ) ) {
			return; // older backend: per-product reads still work
		}

		$ids = array_values( array_unique( array_filter( array_map( 'absint', $items ) ) ) );
		if ( count( $ids ) < 2 ) {
			return;
		}

		// Read where the settings screen saves it; the old option name never has
		// this key, so it always read as "on" and fetched images nobody used.
		$images   = 'yes' === erp7sync_get_setting( 'product_import_include_images', 'yes' );
		$fields   = method_exists( $backend, 'get_product_import_template_fields' )
			? $backend->get_product_import_template_fields()
			: array();
		$options  = method_exists( $backend, 'get_import_call_options' )
			? $backend->get_import_call_options()
			: array();

		foreach ( array_chunk( $ids, 50 ) as $chunk ) {
			if ( $this->should_stop() ) {
				return;
			}
			$backend->prefetch_templates( $chunk, $fields, $images, $options );

			// With the templates in hand their variant ids are known, so fetch
			// every variant for the chunk in one call too. After the template
			// reads were batched these became the bulk of what was left: 80 of
			// the 85 calls a 40-template import still made.
			if ( method_exists( $backend, 'prefetch_variants_for_batch' ) ) {
				$variant_fields = method_exists( $backend, 'get_product_import_variant_fields' )
					? $backend->get_product_import_variant_fields()
					: array();
				$backend->prefetch_variants_for_batch( $variant_fields, $options );
			}
		}
	}

	protected function task( $item ) {
		$template_id = absint( $item );

		if ( ! $template_id ) {
			$this->logger->warning( erp7sync_log_text( 'Invalid product template ID in import queue' ), 'product-import' );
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
					sprintf( erp7sync_log_text( 'Failed to fetch product data for template %d: %s' ), $template_id, $error_msg ),
					'product-import'
				);

				// Check for common error types and provide more actionable messages.
				if ( false !== strpos( $error_msg, '401' ) || false !== strpos( $error_msg, 'authentication' ) ) {
					$this->logger->error( erp7sync_log_text( 'Authentication failed - please check API credentials' ), 'product-import' );
				} elseif ( false !== strpos( $error_msg, '404' ) ) {
					$this->logger->error( erp7sync_log_text( 'Product not found in Odoo - template may have been deleted' ), 'product-import' );
				} elseif ( false !== strpos( $error_msg, 'timeout' ) ) {
					$this->logger->error( erp7sync_log_text( 'Request timeout - Odoo server may be slow or unresponsive' ), 'product-import' );
				}

				return false;
			}

			if ( ! isset( $product_data['success'] ) || ! $product_data['success'] ) {
				$message = isset( $product_data['message'] ) ? $product_data['message'] : 'Unknown API response error';

				// Provide more specific error messages based on the response.
				if ( false !== strpos( $message, 'not found' ) ) {
					$this->logger->error(
						sprintf( erp7sync_log_text( 'Product template %d not found in Odoo: %s' ), $template_id, $message ),
						'product-import'
					);
				} elseif ( false !== strpos( $message, 'permission' ) || false !== strpos( $message, 'access' ) ) {
					$this->logger->error(
						sprintf( erp7sync_log_text( 'Permission denied accessing product %d: %s' ), $template_id, $message ),
						'product-import'
					);
				} else {
					$this->logger->error(
						sprintf( erp7sync_log_text( 'Product import failed for template %d: %s' ), $template_id, $message ),
						'product-import'
					);
				}

				return false;
			}

			if ( ! isset( $product_data['data'] ) ) {
				$this->logger->error(
					sprintf( erp7sync_log_text( 'Product data missing for template ID %d' ), $template_id ),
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
						erp7sync_log_text( 'Failed to create WooCommerce product for Odoo ID %d: %s' ),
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
					erp7sync_log_text( 'Exception importing product %d: %s. Stack trace: %s' ),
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
		$erp7sync_backend = is_object( $this->api ) && method_exists( $this->api, 'get_backend' )
			? $this->api->get_backend()
			: $this->api;
		if ( is_object( $erp7sync_backend ) && method_exists( $erp7sync_backend, 'clear_template_prefetch' ) ) {
			$erp7sync_backend->clear_template_prefetch();
		}

		parent::complete();

		$total = (int) get_option( 'erp7sync_product_import_count', 0 );
		$remaining = (int) get_option( 'erp7sync_product_import_remaining', 0 );
		$success = $total - $remaining;

		update_option( 'erp7sync_product_import_running', false );
		delete_transient( 'erp7sync_import_in_progress' );
		update_option( 'erp7sync_product_import_completed_at', current_time( 'mysql' ) );

		$this->logger->info(
			sprintf(
				erp7sync_log_text( '[Product Import] Completed: %d products imported successfully out of %d total' ),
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

			// Fetch the whole batch in two calls before touching it one by one.
			// Each per-product read used to pay its own TLS handshake to the
			// connector — on a live store that was 36 seconds for 66 calls, of
			// which Odoo accounted for about 12. Prefetch is best-effort: a miss
			// falls through to the original per-product read.
			$this->prefetch_batch( $batch->data );

			foreach ( $batch->data as $key => $value ) {
				if ( $this->should_stop() ) {
					$this->logger->info( erp7sync_log_text( 'Process stopped during batch processing' ), 'product-import' );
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
					$this->logger->info( erp7sync_log_text( 'Time or memory limit exceeded, stopping batch' ), 'product-import' );
					break;
				}
			}

			if ( ! empty( $batch->data ) ) {
				$this->update( $batch->key, $batch->data );
				$this->logger->info( sprintf( erp7sync_log_text( 'Updated batch, %d items remaining' ), count( $batch->data ) ), 'product-import' );
			} else {
				$this->delete( $batch->key );
				$this->logger->info( erp7sync_log_text( 'Batch completed and deleted' ), 'product-import' );
			}
		} while ( ! $this->time_exceeded() && ! $this->memory_exceeded() && ! $this->is_queue_empty() );

		$this->unlock_process();

		$this->logger->info( sprintf( erp7sync_log_text( 'Processed %d items in this batch' ), $processed_count ), 'product-import' );

		if ( ! $this->is_queue_empty() && ! $this->should_stop() ) {
			$this->logger->info( erp7sync_log_text( 'Queue not empty, dispatching next batch' ), 'product-import' );
			$this->dispatch();
		} else {
			$this->logger->info( erp7sync_log_text( 'Queue empty or stopped, completing process' ), 'product-import' );
			$this->complete();
		}

		wp_die();
	}
}
