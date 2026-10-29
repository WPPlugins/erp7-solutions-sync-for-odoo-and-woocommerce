<?php
/**
 * Customer Sync Class
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Customer Sync Class
 *
 * Handles synchronization of WooCommerce customers to Odoo.
 */

if ( class_exists( 'ERP7Sync_Customer_Sync' ) ) {
	// Another copy (e.g. the Pro add-on's) already loaded — skip redeclaration.
	return;
}

class ERP7Sync_Customer_Sync {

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
	 * Constructor.
	 */
	public function __construct() {
		$this->api = new ERP7Sync_API();
		$this->logger = new ERP7Sync_Logger();

		// IMPORTANT: Check customer_export_enabled and customer_update_to_odoo_on_wc_update settings.
		$unified_settings = get_option( 'erp7sync_integration_settings', array() );
		$customer_export_enabled = ( $unified_settings['customer_export_enabled'] ?? get_option( 'erp7sync_customer_export_enabled', 'no' ) ) === 'yes';
		$update_to_odoo_on_wc_update = ( $unified_settings['customer_update_to_odoo_on_wc_update'] ?? get_option( 'erp7sync_customer_update_to_odoo_on_wc_update', 'yes' ) ) === 'yes';

		if ( $customer_export_enabled ) {
			add_action( 'woocommerce_new_customer', array( $this, 'sync_customer_action' ), 10, 1 );
			// Sync to Odoo when customer is updated in WC. Use multiple hooks because WC fires different ones in different flows.
			if ( $update_to_odoo_on_wc_update ) {
				add_action( 'woocommerce_update_customer', array( $this, 'sync_customer_action' ), 10, 1 );
				// My Account: "Account details" form save (name, email, etc.) – does not fire woocommerce_update_customer.
				add_action( 'woocommerce_save_account_details', array( $this, 'sync_customer_action' ), 20, 1 );
				// My Account / Admin: billing or shipping address save – does not fire woocommerce_update_customer.
				add_action( 'woocommerce_customer_save_address', array( $this, 'sync_customer_action' ), 20, 1 );
			}
			// Store API compatibility - fires during checkout.
			add_action( 'woocommerce_store_api_customer_persisted', array( $this, 'sync_customer_action' ), 10, 1 );
		}
	}

	/**
	 * Action callback wrapper for sync_customer (void return for action hooks).
	 *
	 * @param int $customer_id Customer ID.
	 * @return void
	 */
	public function sync_customer_action( $customer_id ) {
		// A user whose role is not exported is not a customer this flow serves,
		// so it is passed over without a word. These hooks fire on every save of
		// a WooCommerce customer — for an administrator in wp-admin that is every
		// few seconds — and each one logged "not selected for export — skipping"
		// into the customer export's log, where it read as a record the export
		// had counted.
		// Not even at debug level: on a store logging at Debug that line came
		// back every few seconds, which is the noise this exists to stop.
		if ( function_exists( 'erp7sync_customer_role_allowed' ) && ! erp7sync_customer_role_allowed( $customer_id ) ) {
			return;
		}

		// On the storefront these hooks fire during checkout — a new account, the
		// address saved with the order, the Store API persisting the customer —
		// and sending the customer here made the shopper wait 15–30 seconds for
		// Odoo (QA BUG-15). Queue it for the background worker instead, once
		// however many hooks fire. wp-admin saves still go at once.
		if ( ! is_admin() && ! wp_doing_cron() && $this->queue_customer_export( $customer_id ) ) {
			return;
		}

		$this->sync_customer( $customer_id );
	}

	/**
	 * Queue a customer for the background export, unless already queued.
	 *
	 * @param int $customer_id Customer ID.
	 * @return bool True when the customer is (now) queued; false to send it now.
	 */
	private function queue_customer_export( $customer_id ) {
		$customer_id = absint( $customer_id );
		if ( ! $customer_id || ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
			return false;
		}
		$queue   = new ERP7Sync_Api_Queue();
		$payload = array( 'customer_id' => $customer_id );
		if ( method_exists( $queue, 'find_active_duplicate' ) && $queue->find_active_duplicate( ERP7Sync_Api_Queue::TYPE_CUSTOMER_EXPORT, $payload ) ) {
			return true;
		}
		return (bool) $queue->enqueue( ERP7Sync_Api_Queue::TYPE_CUSTOMER_EXPORT, $payload );
	}

	/**
	 * Sync a single customer to Odoo.
	 *
	 * @param int $customer_id Customer ID.
	 * @return bool True on success, false on failure.
	 * @throws Exception If sync fails.
	 */
	public function sync_customer( $customer_id ) {
		// Validate customer ID.
		if ( empty( $customer_id ) || ! is_numeric( $customer_id ) ) {
			$this->logger->error( erp7sync_log_text( 'Invalid customer ID provided for sync' ), 'customer' );
			return false;
		}

		$customer_id = absint( $customer_id );

		// IMPORTANT: Double-check customer export settings before syncing.
		// This prevents sync even if hooks were registered (e.g., if settings changed).
		$unified_settings = get_option( 'erp7sync_integration_settings', array() );
		$customer_export_enabled = ( $unified_settings['customer_export_enabled'] ?? get_option( 'erp7sync_customer_export_enabled', 'no' ) ) === 'yes';
		$export_guest_customers = ( $unified_settings['customer_export_guest'] ?? get_option( 'erp7sync_customer_export_guest', 'no' ) ) === 'yes';

		if ( ! $customer_export_enabled ) {
			$this->logger->info( sprintf( erp7sync_log_text( 'Customer export is disabled, skipping customer sync for customer %s' ), $customer_id ), 'customer' );
			return false;
		}

		// "Only users with the selected roles are exported" — which was true of
		// the manual and scheduled exports and not of this path, so a store that
		// had selected no roles exported nothing in bulk while every customer
		// created or edited went to Odoo one at a time. A registered user is
		// checked against the list; a guest has no role and is governed by the
		// guest switch instead.
		if ( function_exists( 'erp7sync_customer_role_allowed' ) && ! erp7sync_customer_role_allowed( $customer_id ) ) {
			$erp7sync_user       = get_userdata( $customer_id );
			$erp7sync_user_roles = ( $erp7sync_user && is_array( $erp7sync_user->roles ) ) ? $erp7sync_user->roles : array();
			$this->logger->info(
				empty( $unified_settings['customer_export_roles'] )
					? "No customer export roles are selected, skipping customer sync for customer {$customer_id}"
					: sprintf( 'Customer %d has role(s) %s, which are not selected for export — skipping', $customer_id, implode( ', ', $erp7sync_user_roles ) ),
				'customer'
			);
			return false;
		}

		// Prevent multiple simultaneous sync attempts for the same customer.
		$sync_lock_key = 'erp7sync_customer_sync_' . $customer_id;
		if ( get_transient( $sync_lock_key ) ) {
			$this->logger->info( sprintf( erp7sync_log_text( 'Customer %s sync already in progress, skipping' ), $customer_id ), 'customer' );
			return true;
		}

		// Set sync lock for 30 seconds to prevent rapid-fire syncs.
		set_transient( $sync_lock_key, true, 30 );

		try {
			$customer = new WC_Customer( $customer_id );

			if ( ! $customer || ! $customer->get_id() ) {
				throw new Exception( sprintf( 'Invalid customer ID: %d', $customer_id ) );
			}

			// Check if customer is excluded from sync.
			if ( 'yes' === get_user_meta( $customer_id, '_exclude_from_odoo', true ) ) {
				$this->logger->info( sprintf( erp7sync_log_text( 'Customer %s excluded from sync' ), $customer_id ), 'customer' );
				return true;
			}

			// Check if this is a guest customer and guest export is disabled.
			$user_id = $customer->get_id();
			$is_guest = 0 === $customer_id || 0 === $user_id;
			if ( $is_guest && ! $export_guest_customers ) {
				$this->logger->info( sprintf( erp7sync_log_text( 'Guest customer export is disabled, skipping guest customer sync for customer %s' ), $customer_id ), 'customer' );
				delete_transient( $sync_lock_key );
				return false;
			}

			// Validate customer email.
			$email = $customer->get_email();
			if ( empty( $email ) || ! is_email( $email ) ) {
				throw new Exception( sprintf( 'Customer %d has invalid or missing email', $customer_id ) );
			}

			$backend = $this->api->get_backend();
			if ( ! method_exists( $backend, 'sync_customers' ) ) {
				throw new Exception( __( 'Customer export is not available on the current API backend.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			}
			$result = $backend->sync_customers( array( $customer ) );

			if ( is_wp_error( $result ) ) {
				throw new Exception( $result->get_error_message() );
			}

			if ( isset( $result['success'] ) && $result['success'] ) {
				update_user_meta( $customer_id, '_odoo_synced', 'yes' );
				update_user_meta( $customer_id, '_odoo_synced_date', current_time( 'mysql' ) );

				// Store Odoo customer ID if provided (API returns data as array of results; single sync => data[0]['odoo_id']).
				$first = isset( $result['data'][0] ) ? $result['data'][0] : ( isset( $result['data'] ) && is_array( $result['data'] ) ? reset( $result['data'] ) : null );
				if ( $first && isset( $first['odoo_id'] ) ) {
					update_user_meta( $customer_id, '_odoo_customer_id', absint( $first['odoo_id'] ) );
				}

				// Clear any previous sync errors.
				delete_user_meta( $customer_id, '_odoo_sync_error' );
				delete_user_meta( $customer_id, '_odoo_sync_error_date' );

				$this->logger->info( sprintf( erp7sync_log_text( 'Customer %s synced successfully' ), $customer_id ), 'customer' );
				delete_transient( $sync_lock_key );
				return true;
			} else {
				$error_message = isset( $result['message'] ) ? $result['message'] : 'Unknown error';
				throw new Exception( 'Sync failed: ' . $error_message );
			}
		} catch ( Exception $e ) {
			$this->logger->error( sprintf( erp7sync_log_text( 'Customer sync failed for %s: %s' ), $customer_id, $e->getMessage() ), 'customer' );
			update_user_meta( $customer_id, '_odoo_sync_error', sanitize_text_field( $e->getMessage() ) );
			update_user_meta( $customer_id, '_odoo_sync_error_date', current_time( 'mysql' ) );
			delete_transient( $sync_lock_key );
			return false;
		}
	}

	/**
	 * Batch sync multiple customers.
	 *
	 * @param array $customer_ids Array of customer IDs.
	 * @return array Sync results with success, failed, skipped counts and errors.
	 */
	public function batch_sync_customers( $customer_ids ) {
		if ( empty( $customer_ids ) || ! is_array( $customer_ids ) ) {
			$this->logger->error( erp7sync_log_text( 'Invalid customer IDs provided for batch sync' ), 'customer' );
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

		foreach ( $customer_ids as $customer_id ) {
			if ( ! is_numeric( $customer_id ) || $customer_id <= 0 ) {
				$results['skipped']++;
				$this->logger->warning( sprintf( erp7sync_log_text( 'Skipped invalid customer ID: %s' ), $customer_id ), 'customer' );
				continue;
			}

			// Skipped, not failed: a role the store does not export is a choice,
			// not an error to report.
			if ( function_exists( 'erp7sync_customer_role_allowed' ) && ! erp7sync_customer_role_allowed( $customer_id ) ) {
				$results['skipped']++;
				continue;
			}

			$sync_result = $this->sync_customer( $customer_id );

			if ( true === $sync_result ) {
				$results['success']++;
			} else {
				$results['failed']++;
				$error = get_user_meta( $customer_id, '_odoo_sync_error', true );
				if ( empty( $error ) ) {
					$error = 'Unknown error';
				}
				$results['errors'][] = array(
					'customer_id' => $customer_id,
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
			'customer'
		);

		return $results;
	}

	/**
	 * Sync all customers
	 *
	 * @return array Sync results
	 */
	public function sync_all_customers() {
		try {
			// Collect IDs in pages instead of loading every user object at once.
			$per_page     = 500;
			$paged        = 1;
			$customer_ids = array();

			do {
				$batch_ids = get_users(
					array(
						'role'   => 'customer',
						'number' => $per_page,
						'paged'  => $paged,
						'fields' => 'ID',
					)
				);

				$customer_ids = array_merge( $customer_ids, array_map( 'intval', $batch_ids ) );
				$paged++;
			} while ( count( $batch_ids ) === $per_page );

			if ( empty( $customer_ids ) ) {
				$this->logger->warning( erp7sync_log_text( 'No customers found to sync' ), 'customer' );
				return array(
					'success' => 0,
					'failed' => 0,
					'skipped' => 0,
					'errors' => array(),
					'message' => __( 'No customers found to sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				);
			}

			$this->logger->info( sprintf( erp7sync_log_text( 'Starting sync of %d customers' ), count( $customer_ids ) ), 'customer' );

			return $this->batch_sync_customers( $customer_ids );
		} catch ( Exception $e ) {
			$this->logger->error( sprintf( erp7sync_log_text( 'Failed to sync all customers: %s' ), $e->getMessage() ), 'customer' );
			return array(
				'success' => 0,
				'failed' => 0,
				'skipped' => 0,
				'errors' => array( array( 'error' => $e->getMessage() ) ),
			);
		}
	}
}
