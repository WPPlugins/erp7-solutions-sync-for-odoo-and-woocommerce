<?php
/**
 * Import Single Order Job
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Import Single Order Job
 */
class ERP7Sync_Import_Single_Order_Job extends ERP7Sync_Job {

	/**
	 * Odoo order ID
	 *
	 * @var int
	 */
	protected $odoo_order_id;

	/**
	 * Constructor
	 *
	 * @param int $odoo_order_id Odoo order ID.
	 */
	public function __construct( $odoo_order_id ) {
		$this->odoo_order_id = absint( $odoo_order_id );
		$this->queue = 'orders';
		$this->maxAttempts = 3;
		$this->timeout = 120; // 2 minutes per order
	}

	/**
	 * Handle the job
	 *
	 * @return array|WP_Error
	 * @throws Exception On failure.
	 */
	public function handle() {
		$logger = new ERP7Sync_Logger();

		$logger->info( sprintf( erp7sync_log_text( 'Queue: Importing order %d from Odoo (batch_id: %s)' ), $this->odoo_order_id, $this->batch_id ? $this->batch_id : 'none' ), 'queue' );

		// ERP7Sync_Settings is loaded for admin, cron and REST only. A job running
		// anywhere else (WP-CLI, most plainly) found no class and died with an
		// Error the worker could not catch. Load it, and if it genuinely cannot be
		// loaded, fail THIS job rather than the whole run.
		if ( ! erp7sync_ensure_class( 'ERP7Sync_Settings' ) ) {
			throw new Exception( esc_html__( 'Order import is unavailable: the settings class could not be loaded.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		// Use the extracted static method for idempotent import
		$result = ERP7Sync_Settings::import_single_order_from_odoo( $this->odoo_order_id );

		if ( is_wp_error( $result ) ) {
			throw new Exception( esc_html( $result->get_error_message() ) );
		}

		if ( isset( $result['skipped'] ) && $result['skipped'] ) {
			$logger->info( sprintf( erp7sync_log_text( 'Queue: Order %d already exists (WC Order %d), skipped' ), $this->odoo_order_id, $result['wc_order_id'] ), 'queue' );
			return $result;
		}

		if ( isset( $result['wc_order_id'] ) ) {
			$logger->info( sprintf( erp7sync_log_text( 'Queue: Successfully imported order %d -> WC Order %d (batch_id: %s)' ), $this->odoo_order_id, $result['wc_order_id'], $this->batch_id ? $this->batch_id : 'none' ), 'queue' );
			return $result;
		}

		throw new Exception( 'Order import returned no result' );
	}

	/**
	 * Handle job failure
	 *
	 * @param Exception $exception Exception.
	 * @return void
	 */
	public function failed( $exception ) {
		$logger = new ERP7Sync_Logger();
		$logger->error(
			sprintf( erp7sync_log_text( 'Queue: Failed to import order %d after %d attempts: %s (batch_id: %s)' ), $this->odoo_order_id, $this->attempts, $exception->getMessage(), $this->batch_id ? $this->batch_id : 'none' ),
			'queue'
		);
	}
}

// Legacy class name for unserialize BC.
class_alias( 'ERP7Sync_Import_Single_Order_Job', 'Import_Single_Order_Job' );
