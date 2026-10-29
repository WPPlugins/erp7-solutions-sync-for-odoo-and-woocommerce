<?php
/**
 * Customer Export Background Process
 * Exports customers from WooCommerce to Odoo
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
 * Customer Export Background Process Class
 */

if ( class_exists( 'ERP7Sync_Customer_Export' ) ) {
	// Another copy (e.g. the Pro add-on's) already loaded — skip redeclaration.
	return;
}

class ERP7Sync_Customer_Export extends WP_Background_Process {

	/**
	 * Action identifier
	 *
	 * @var string
	 */
	protected $action = 'odoo_wc_customer_export';

	/**
	 * Logger instance
	 *
	 * @var ERP7Sync_Logger
	 */
	private $logger;

	/**
	 * Constructor
	 */
	public function __construct() {
		parent::__construct();
		$this->logger = new ERP7Sync_Logger();
	}

	/**
	 * Task: Export a single customer to Odoo
	 *
	 * @param mixed $item Customer ID from WooCommerce.
	 * @return bool|mixed False to remove from queue, or item to retry
	 */
	protected function task( $item ) {
		$customer_id = absint( $item );

		if ( ! $customer_id ) {
			$this->logger->warning( erp7sync_log_text( 'Invalid customer ID in export queue' ), 'customer-export' );
			return false;
		}

		try {
			// Update remaining count.
			$remaining = (int) get_option( 'erp7sync_customer_export_remaining', 0 );
			if ( $remaining > 0 ) {
				update_option( 'erp7sync_customer_export_remaining', max( 0, $remaining - 1 ) );
				update_option( 'erp7sync_customer_export_last_sync', current_time( 'mysql' ) );
			}

			// A role the store no longer exports (changed after this run was
			// queued) is skipped, and said so — never reported as a failure.
			if ( function_exists( 'erp7sync_customer_role_allowed' ) && ! erp7sync_customer_role_allowed( $customer_id ) ) {
				erp7sync_log_item(
					'customer-export',
					/* translators: %d: customer id */
					sprintf( __( 'Customer export SKIPPED: #%d — their role is not selected for export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $customer_id ),
					'skipped'
				);
				return false; // Remove from queue.
			}

			// Export customer to Odoo.
			$customer_sync = new ERP7Sync_Customer_Sync();
			$result = $customer_sync->sync_customer( $customer_id );

			// Plain-language line for the Logs tab: the email is what a store
			// owner recognises, not the WordPress user id.
			$erp7sync_cust      = get_userdata( (int) $customer_id );
			$erp7sync_cust_name = ( $erp7sync_cust && ! empty( $erp7sync_cust->user_email ) )
				? $erp7sync_cust->user_email
				: sprintf( '#%d', (int) $customer_id );

			if ( true === $result ) {
				$this->logger->info(
					sprintf( erp7sync_log_text( 'Successfully exported customer %d to Odoo' ), $customer_id ),
					'customer-export'
				);
				erp7sync_log_item(
					'customer-export',
					/* translators: %s: customer email or id */
					sprintf( __( 'Customer export SUCCESS: %s → Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $erp7sync_cust_name ),
					'success'
				);
			} else {
				erp7sync_log_item(
					'customer-export',
					/* translators: %s: customer email or id */
					sprintf( __( 'Customer export FAILED: %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $erp7sync_cust_name ),
					'failed'
				);
			}

			return false; // Remove from queue.

		} catch ( Exception $e ) {
			$this->logger->error(
				sprintf( erp7sync_log_text( 'Exception exporting customer %d: %s' ), $customer_id, $e->getMessage() ),
				'customer-export'
			);
			return false;
		}
	}

	/**
	 * Complete: Called when queue is empty
	 */
	protected function complete() {
		parent::complete();

		$total = (int) get_option( 'erp7sync_customer_export_count', 0 );
		$remaining = (int) get_option( 'erp7sync_customer_export_remaining', 0 );
		$success = $total - $remaining;

		update_option( 'erp7sync_customer_export_running', false );
		update_option( 'erp7sync_customer_export_completed_at', current_time( 'mysql' ) );
		delete_option( 'erp7sync_customer_export_started_at' );

		$this->logger->info(
			sprintf(
				erp7sync_log_text( '[Customer Export] Completed: %d customers exported successfully out of %d total' ),
				$success,
				$total
			),
			'customer-export'
		);

		// Clear any stop flag.
		delete_option( 'erp7sync_customer_export_stop' );
	}

	/**
	 * Cancel process
	 */
	public function cancel_process() {
		delete_option( 'erp7sync_customer_export_stop' );
		update_option( 'erp7sync_customer_export_running', false );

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
		return (bool) get_option( 'erp7sync_customer_export_stop', false );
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

		wp_die();
	}
}
