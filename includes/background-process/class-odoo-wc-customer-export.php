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
if ( ! class_exists( 'WP_Background_Process' ) ) {
	$erp7sync_wc_abspath = defined( 'WC_ABSPATH' ) ? WC_ABSPATH : ( defined( 'WC_PLUGIN_FILE' ) ? dirname( WC_PLUGIN_FILE ) . '/' : '' );
	if ( class_exists( 'WC_Background_Process' ) && $erp7sync_wc_abspath ) {
		require_once $erp7sync_wc_abspath . 'includes/abstracts/class-wc-background-process.php';
	} elseif ( $erp7sync_wc_abspath && file_exists( $erp7sync_wc_abspath . 'includes/libraries/wp-background-process.php' ) ) {
		require_once $erp7sync_wc_abspath . 'includes/libraries/wp-background-process.php';
	}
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
			$this->logger->warning( 'Invalid customer ID in export queue', 'customer-export' );
			return false;
		}

		try {
			// Update remaining count.
			$remaining = (int) get_option( 'erp7sync_customer_export_remaining', 0 );
			if ( $remaining > 0 ) {
				update_option( 'erp7sync_customer_export_remaining', max( 0, $remaining - 1 ) );
				update_option( 'erp7sync_customer_export_last_sync', current_time( 'mysql' ) );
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
					sprintf( 'Successfully exported customer %d to Odoo', $customer_id ),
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
				sprintf( 'Exception exporting customer %d: %s', $customer_id, $e->getMessage() ),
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
				'[Customer Export] Completed: %d customers exported successfully out of %d total',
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
