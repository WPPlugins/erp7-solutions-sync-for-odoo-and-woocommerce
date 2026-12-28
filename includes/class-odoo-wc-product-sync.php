<?php
/**
 * Product Sync Class
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Product Sync Class
 *
 * Handles synchronization of WooCommerce products to and from Odoo.
 */

if ( class_exists( 'ERP7Sync_Product_Sync' ) ) {
	// Another copy (e.g. the Pro add-on's) already loaded — skip redeclaration.
	return;
}

class ERP7Sync_Product_Sync {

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
	 * Whether the products-list column hooks have been registered.
	 *
	 * @var bool
	 */
	private static $list_column_hooked = false;

	/**
	 * Constructor.
	 */
	/**
	 * True while import_from_odoo() runs anywhere in this request; sync_product()
	 * checks it so an import can never trigger its own export write-back.
	 *
	 * @var bool
	 */
	public static $importing = false;

	public function __construct() {
		// Odoo template id column on the products list. Registered outside every
		// sync-enabled branch below, for the same reason as the orders column: a
		// product that already synced still has an Odoo record worth linking to
		// after the flow is switched off, and the column is read-only either way.
		//
		// Guarded by a static because this class is constructed per job, per cron
		// run and per AJAX handler. Without it the render callback would fire once
		// per live instance and print the id repeatedly in a single cell.
		if ( is_admin() && ! self::$list_column_hooked ) {
			self::$list_column_hooked = true;
			// manage_edit-{screen}_columns runs after manage_{post_type}_posts_columns,
			// which is the one WooCommerce uses — so the SKU column this inserts
			// itself beside is already present, whatever order the plugins loaded in.
			add_filter( 'manage_edit-product_columns', array( $this, 'add_odoo_id_column' ) );
			add_action( 'manage_product_posts_custom_column', array( $this, 'render_odoo_id_column' ), 10, 2 );
			add_action( 'admin_head-edit.php', array( $this, 'print_odoo_id_column_style' ) );

			// Beside the column that shows the link, the action that removes it.
			// A wrong mapping points stock and order lines at the wrong Odoo
			// record, and until now the only way to clear one was SQL against
			// wp_postmeta — which is not something to talk a merchant through.
			add_filter( 'bulk_actions-edit-product', array( $this, 'add_unlink_bulk_action' ) );
			add_filter( 'handle_bulk_actions-edit-product', array( $this, 'handle_unlink_bulk_action' ), 10, 3 );
			add_action( 'admin_notices', array( $this, 'print_unlink_bulk_notice' ) );
		}

		$this->api = new ERP7Sync_API();
		$this->logger = new ERP7Sync_Logger();

		// Saving a product sends it to Odoo only when the shop has asked for
		// that specifically.
		//
		// "Enable Product Export" used to register these hooks itself, so the
		// master switch for the feature was also a commitment to export on
		// every single save. Anything that saves products in bulk — a CSV
		// import, a bulk edit, another plugin — then produced one request to
		// Odoo per product with no pacing, which is a burst the connector has
		// to absorb and a likely source of the timeouts seen during imports.
		//
		// The master now means what it says: products may be exported. This
		// decides whether a save is one of the things that exports them. Off by
		// default, and subordinate — with export switched off entirely, saving a
		// product sends nothing whatever this says.
		if ( 'yes' === erp7sync_get_setting( 'auto_sync_products', 'no' )
			&& 'yes' === erp7sync_get_setting( 'product_export_on_save', 'no' ) ) {
			add_action( 'woocommerce_update_product', array( $this, 'sync_product_action' ), 10, 1 );
			add_action( 'woocommerce_new_product', array( $this, 'sync_product_action' ), 10, 1 );
		}
	}

	/**
	 * Products saved on the edit screen, waiting for the end of the request.
	 *
	 * @var int[]
	 */
	private static $export_after_request = array();

	/**
	 * Export a product that has just been saved.
	 *
	 * On the product edit screen WooCommerce saves a product more than once for
	 * one press of a button: the product data and then the gallery for Update,
	 * the product before its sizes and again after them for the sizes. Exported
	 * on each save, one Update went to Odoo twice, and the first time with the
	 * gallery or the size prices from before the edit. There the product is
	 * exported once, at the end of the request, when it is whole.
	 *
	 * Everywhere else it is exported at once, as before. A CSV import saves many
	 * products in one request and stops by the time they have taken; left for
	 * the end, all of them would be sent after it had stopped counting.
	 *
	 * @param int $product_id Product ID.
	 * @return void
	 */
	public function sync_product_action( $product_id ) {
		$product_id = absint( $product_id );
		if ( isset( self::$export_after_request[ $product_id ] ) ) {
			return;
		}
		if ( ! $product_id || ! ( doing_action( 'woocommerce_process_product_meta' )
			|| doing_action( 'wp_ajax_woocommerce_save_variations' )
			|| doing_action( 'wp_ajax_woocommerce_bulk_edit_variations' ) ) ) {
			$this->sync_product( $product_id );
			return;
		}
		// Asked now, not at the end: by then the sync that saved the product
		// with Odoo's own data is over and would no longer say so.
		if ( $this->export_held_by_import() ) {
			return;
		}
		if ( empty( self::$export_after_request ) ) {
			// After 10, where WooCommerce saves a product whose sizes were saved.
			add_action( 'shutdown', array( $this, 'export_saved_products' ), 20 );
		}
		self::$export_after_request[ $product_id ] = $product_id;
	}

	/**
	 * Export the products saved on the edit screen, now that they are whole.
	 *
	 * @return void
	 */
	public function export_saved_products() {
		$product_ids                = self::$export_after_request;
		self::$export_after_request = array();
		remove_action( 'shutdown', array( $this, 'export_saved_products' ), 20 );
		foreach ( $product_ids as $product_id ) {
			$this->sync_product( $product_id );
		}
	}

	/**
	 * Whether products are being saved with what an import or a sync brought.
	 *
	 * @return bool
	 */
	private function export_held_by_import() {
		return self::$importing ||
			( function_exists( 'erp7sync_product_export_suppressed' ) && erp7sync_product_export_suppressed() ) ||
			get_option( 'erp7sync_product_import_running', false ) ||
			get_transient( 'erp7sync_import_in_progress' ) ||
			// An order import creates products for lines it cannot match; those
			// are Odoo's own and must not go back while it runs.
			( function_exists( 'erp7sync_importing_orders' ) && erp7sync_importing_orders() > 0 );
	}

	/**
	 * Log SKU error with consistent format.
	 *
	 * @param int    $product_id Product ID.
	 * @param string $product_name Product name.
	 * @param string $reason Error reason.
	 * @param string $context Context (export/import).
	 * @return void
	 */
	private function log_sku_error( $product_id, $product_name, $reason, $context = 'export' ) {
		$edit_url = admin_url( 'post.php?post=' . $product_id . '&action=edit' );
		$error_message = sprintf(
			'Product "%s" (ID: %d) has missing/invalid SKU. This product will not be %s. Reason: %s',
			$product_name,
			$product_id,
			'export' === $context ? 'exported' : 'imported',
			$reason
		);

		$this->logger->error( $error_message, 'product' );

		// Store error in product meta.
		update_post_meta( $product_id, '_odoo_sync_error', sanitize_text_field( $error_message ) );
		update_post_meta( $product_id, '_odoo_sync_error_date', current_time( 'mysql' ) );
	}

	/**
	 * Sync a single product to Odoo.
	 *
	 * @param int $product_id Product ID.
	 * @return bool True on success, false on failure.
	 * @throws Exception If product sync fails.
	 */
	public function sync_product( $product_id ) {
		// Skip outbound sync while an Odoo import is running, BEFORE taking the
		// duplicate-sync lock.
		//
		// Importing a product fires woocommerce_new_product, which lands here, so
		// every imported product used to write a lock transient and immediately
		// delete it — two wp_options writes each, for work that was always going
		// to be discarded. On a catalogue import that is thousands of pointless
		// row locks, and it is where the "Deadlock found when trying to get lock"
		// errors on wp_options came from. Answering the cheap question first
		// costs nothing and removes both.
		// Also while an inventory or price sync is saving products: exporting then
		// sends Odoo's own figures back to it. See erp7sync_inbound_product_write_depth().
		if ( $this->export_held_by_import() ) {
			$this->logger->debug( "Skipping product export for {$product_id} because import is running", 'product' );
			return true;
		}

		// A WPML or Polylang translation of a product is the same product in
		// another language, not a new one: Odoo has it already, as the
		// original. Exporting it would create a second product in Odoo.
		if ( function_exists( 'erp7sync_ml_is_translation' ) && erp7sync_ml_is_translation( $product_id ) ) {
			$this->logger->debug( "Skipping product export for {$product_id}: it is a translation of another product", 'product' );
			return true;
		}

		// Excluded by the merchant: never leaves WooCommerce. Asked before the
		// lock for the same reason the import check above is — answering the
		// cheap question first saves two option writes per product.
		if ( function_exists( 'erp7sync_product_export_excluded' ) && erp7sync_product_export_excluded( $product_id ) ) {
			$this->logger->info( sprintf( erp7sync_log_text( 'Skipping product export for %s: excluded from export by its ID or category' ), $product_id ), 'product' );
			return true;
		}

		// A placeholder the order import made for an Odoo product it had not
		// imported is a partial copy of something Odoo already has. Exporting it
		// created a second Odoo template from it (QA BUG-05: "Zip-Up Hoodie - L,
		// Charcoal", SKU odoo-64). The queued export already refused these;
		// the save hooks did not.
		if ( function_exists( 'erp7sync_is_partial_order_import_product' ) && erp7sync_is_partial_order_import_product( $product_id ) ) {
			$this->logger->info( sprintf( erp7sync_log_text( 'Skipping product export for %s: it is a placeholder from order import, already in Odoo' ), $product_id ), 'product' );
			return true;
		}

		// Prevent duplicate syncs within 5 seconds (both hooks might fire).
		$sync_lock_key = 'erp7sync_sync_lock_' . $product_id;
		if ( get_transient( $sync_lock_key ) ) {
			$this->logger->info( sprintf( erp7sync_log_text( 'Skipping duplicate product export for %s (sync already in progress)' ), $product_id ), 'product' );
			return true;
		}
		set_transient( $sync_lock_key, true, 5 ); // Lock for 5 seconds.

		// Skip if this product was just imported from Odoo (check recent import timestamp).
		$last_import = get_option( 'erp7sync_product_import_last_sync', '' );
		if ( ! empty( $last_import ) ) {
			$import_time = strtotime( $last_import );
			$current_time = current_time( 'timestamp' );
			// Skip export for products that were imported in the last 30 seconds.
			if ( ( $current_time - $import_time ) < 30 ) {
				delete_transient( $sync_lock_key );
				$this->logger->info( sprintf( erp7sync_log_text( 'Skipping product export for %s - recently imported' ), $product_id ), 'product' );
				return true;
			}
		}

		// Validate product ID.
		if ( empty( $product_id ) || ! is_numeric( $product_id ) ) {
			delete_transient( $sync_lock_key );
			$this->logger->error( erp7sync_log_text( 'Invalid product ID provided for sync' ), 'product' );
			return false;
		}

		$product_id = absint( $product_id );

		try {
			$product = wc_get_product( $product_id );

			if ( ! $product || ! is_a( $product, 'WC_Product' ) ) {
				throw new Exception( sprintf( 'Invalid product ID: %d', $product_id ) );
			}

			// Check if product is excluded from sync.
			if ( 'yes' === get_post_meta( $product_id, '_exclude_from_odoo', true ) ) {
				delete_transient( $sync_lock_key );
				$this->logger->info( sprintf( erp7sync_log_text( 'Product %s excluded from sync' ), $product_id ), 'product' );
				return true;
			}

			// Check if product has required data.
			if ( empty( $product->get_name() ) ) {
				throw new Exception( sprintf( 'Product %d has no name', $product_id ) );
			}

			// Validate SKU requirements before export.
			if ( ! erp7sync_is_product_exportable( $product_id ) ) {
				$error_message = sprintf(
					'Product "%s" (ID: %d) has missing/invalid SKU. This product will not be exported.',
					$product->get_name(),
					$product_id
				);
				$this->logger->error( $error_message, 'product' );
				update_post_meta( $product_id, '_odoo_sync_error', sanitize_text_field( $error_message ) );
				update_post_meta( $product_id, '_odoo_sync_error_date', current_time( 'mysql' ) );
				delete_transient( $sync_lock_key );
				return false;
			}

			$backend = $this->api->get_backend();
			if ( ! method_exists( $backend, 'sync_products' ) ) {
				throw new Exception( __( 'Product export is not available on the current API backend.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			}
			$result = $backend->sync_products( array( $product ) );

			if ( is_wp_error( $result ) ) {
				throw new Exception( $result->get_error_message() );
			}

			if ( isset( $result['success'] ) && $result['success'] ) {
				update_post_meta( $product_id, '_odoo_synced', 'yes' );
				update_post_meta( $product_id, '_odoo_synced_date', current_time( 'mysql' ) );

				// Store Odoo product ID if provided.
				//
				// Prefer the explicit template id: this meta means TEMPLATE, and a
				// simple product is created in Odoo as a product.product, so the
				// service's odoo_product_id can be a VARIANT id on older builds.
				if ( isset( $result['data']['odoo_template_id'] ) && absint( $result['data']['odoo_template_id'] ) > 0 ) {
					update_post_meta( $product_id, '_odoo_product_id', sanitize_text_field( (string) absint( $result['data']['odoo_template_id'] ) ) );
					if ( isset( $result['data']['odoo_variant_id'] ) && absint( $result['data']['odoo_variant_id'] ) > 0 ) {
						update_post_meta( $product_id, '_odoo_variation_id', sanitize_text_field( (string) absint( $result['data']['odoo_variant_id'] ) ) );
					}
				} elseif ( isset( $result['data']['odoo_product_id'] ) ) {
					update_post_meta( $product_id, '_odoo_product_id', sanitize_text_field( $result['data']['odoo_product_id'] ) );
				}

				$this->logger->info( sprintf( erp7sync_log_text( 'Product %s synced successfully' ), $product_id ), 'product' );
				delete_transient( $sync_lock_key );
				return true;
			} else {
				// sync_products_json2() reports failures in 'errors' and never sets
				// 'message', so reading only 'message' turned every real reason —
				// a 401, a required Odoo field, a rejected payload — into
				// "Unknown sync error" and threw the useful part away.
				$error_message = '';
				if ( isset( $result['message'] ) && '' !== (string) $result['message'] ) {
					$error_message = (string) $result['message'];
				} elseif ( ! empty( $result['errors'] ) && is_array( $result['errors'] ) ) {
					$error_message = implode( '; ', array_map( 'strval', $result['errors'] ) );
				} elseif ( ! empty( $result['error'] ) ) {
					$error_message = (string) $result['error'];
				}
				if ( '' === $error_message ) {
					// Nothing usable came back. Say what the response actually was,
					// so the next person is not left guessing the way we were.
					$error_message = sprintf(
						/* translators: %s: keys present in the connector response */
						__( 'the service reported failure without a reason (response keys: %s)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						is_array( $result ) && $result ? implode( ', ', array_keys( $result ) ) : 'none'
					);
				}

				// Provide user-friendly error messages.
				if ( false !== strpos( $error_message, '401' ) || false !== strpos( $error_message, 'authentication' ) ) {
					$user_message = 'Authentication failed. Please check your Odoo API credentials in the settings.';
				} elseif ( false !== strpos( $error_message, '404' ) || false !== strpos( $error_message, 'not found' ) ) {
					$user_message = 'Product not found in Odoo. It may have been deleted or you may not have permission to access it.';
				} elseif ( false !== strpos( $error_message, 'timeout' ) || false !== strpos( $error_message, 'connection' ) ) {
					$user_message = 'Connection to Odoo failed. Please check your internet connection and Odoo server status.';
				} elseif ( false !== strpos( $error_message, 'duplicate' ) || false !== strpos( $error_message, 'already exists' ) ) {
					$user_message = 'This product already exists in Odoo. The sync may have already completed.';
				} else {
					$user_message = 'Sync failed: ' . $error_message;
				}

				throw new Exception( $user_message );
			}
		} catch ( Exception $e ) {
			$this->logger->error( sprintf( erp7sync_log_text( 'Product sync failed for %s: %s' ), $product_id, $e->getMessage() ), 'product' );
			update_post_meta( $product_id, '_odoo_sync_error', sanitize_text_field( $e->getMessage() ) );
			update_post_meta( $product_id, '_odoo_sync_error_date', current_time( 'mysql' ) );
			delete_transient( $sync_lock_key );
			return false;
		}
	}

	/**
	 * Batch sync multiple products.
	 *
	 * @param array $product_ids Array of product IDs.
	 * @return array Sync results with success, failed, skipped counts and errors.
	 */
	public function batch_sync_products( $product_ids ) {
		if ( empty( $product_ids ) || ! is_array( $product_ids ) ) {
			$this->logger->error( erp7sync_log_text( 'Invalid product IDs provided for batch sync' ), 'product' );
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

		foreach ( $product_ids as $product_id ) {
			if ( ! is_numeric( $product_id ) || $product_id <= 0 ) {
				$results['skipped']++;
				$this->logger->warning( sprintf( erp7sync_log_text( 'Skipped invalid product ID: %s' ), $product_id ), 'product' );
				continue;
			}

			// Validate SKU before sync.
			if ( ! erp7sync_is_product_exportable( $product_id ) ) {
				$product = wc_get_product( $product_id );
				$product_name = $product ? $product->get_name() : 'Unknown';
				$results['skipped']++;
				$error = get_post_meta( $product_id, '_odoo_sync_error', true );
				if ( empty( $error ) ) {
					$error = sprintf( 'Product "%s" (ID: %d) has missing/invalid SKU', $product_name, $product_id );
				}
				$results['errors'][] = array(
					'product_id' => $product_id,
					'error' => $error,
				);
				continue;
			}

			$sync_result = $this->sync_product( $product_id );

			if ( true === $sync_result ) {
				$results['success']++;
			} else {
				$results['failed']++;
				$error = get_post_meta( $product_id, '_odoo_sync_error', true );
				if ( empty( $error ) ) {
					$error = 'Unknown error';
				}
				$results['errors'][] = array(
					'product_id' => $product_id,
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
			'product'
		);

		return $results;
	}

	/**
	 * Sync all products.
	 *
	 * @return array Sync results with success, failed, skipped counts and errors.
	 */
	public function sync_all_products() {
		try {
			// Collect IDs in pages instead of loading every product object at once.
			$per_page    = 500;
			$page        = 1;
			$product_ids = array();

			do {
				$batch_ids = wc_get_products(
					array(
						'status' => 'publish',
						'limit'  => $per_page,
						'page'   => $page,
						'return' => 'ids',
					)
				);

				$product_ids = array_merge( $product_ids, $batch_ids );
				$page++;
			} while ( count( $batch_ids ) === $per_page );

			if ( empty( $product_ids ) ) {
				$this->logger->warning( erp7sync_log_text( 'No products found to sync' ), 'product' );
				return array(
					'success' => 0,
					'failed' => 0,
					'skipped' => 0,
					'errors' => array(),
					'message' => __( 'No products found to sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				);
			}

			$this->logger->info( sprintf( erp7sync_log_text( 'Starting sync of %d products' ), count( $product_ids ) ), 'product' );

			return $this->batch_sync_products( $product_ids );
		} catch ( Exception $e ) {
			$this->logger->error( sprintf( erp7sync_log_text( 'Failed to sync all products: %s' ), $e->getMessage() ), 'product' );
			return array(
				'success' => 0,
				'failed' => 0,
				'skipped' => 0,
				'errors' => array( array( 'error' => $e->getMessage() ) ),
			);
		}
	}

	/**
	 * Import product from Odoo data.
	 *
	 * @param array  $odoo_product_data Product data from Odoo.
	 * @param string $context Import context (e.g., 'order_import' to auto-generate SKU if missing).
	 * @return int|WP_Error WooCommerce product ID or error.
	 */
	public function import_from_odoo( $odoo_product_data, $context = '', $retrying_sku = false ) {
		if ( empty( $odoo_product_data ) || ! is_array( $odoo_product_data ) ) {
			return new WP_Error( 'invalid_data', __( 'Invalid product data from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		// Every save below fires woocommerce_update_product(_variation); with the
		// export master on, those hooks ran sync_product() and pushed each freshly
		// imported product straight back to Odoo — measured at 45 HTTP round trips
		// to import ONE 4-variation product. The erp7sync_import_in_progress
		// transient only covers the cron and manual entry points, not the
		// webhook-queue apply path, so the suppression lives here, where every
		// path converges. Saved/restored (not set/cleared) because the SKU-retry
		// path re-enters this function, and restored in a finally because the
		// body only catches Exception — an escaping TypeError would otherwise
		// leave the flag stuck true and silently suppress every later export in
		// the request (the batch runner swallows Errors and keeps going).
		$erp7sync_was_importing = self::$importing;
		self::$importing        = true;
		try {
			$erp7sync_result = $this->import_from_odoo_body( $odoo_product_data, $context, $retrying_sku );
			// The same product in the shop's other languages, for a store that
			// runs WPML or Polylang and asked for translations. Inside the flag,
			// so saving the translations exports nothing.
			if ( ! is_wp_error( $erp7sync_result ) && is_numeric( $erp7sync_result ) && (int) $erp7sync_result > 0 && ! empty( $odoo_product_data['translations'] ) && function_exists( 'erp7sync_ml_apply_import_translations' ) ) {
				try {
					erp7sync_ml_apply_import_translations( (int) $erp7sync_result, $odoo_product_data );
				} catch ( \Throwable $erp7sync_ml_error ) {
					// A translation that fails costs the translation, not the import.
					$this->logger->warning( sprintf( erp7sync_log_text( 'Product %1$d: translations were not written: %2$s' ), (int) $erp7sync_result, $erp7sync_ml_error->getMessage() ), 'product-import' );
				}
			}
			return $erp7sync_result;
		} finally {
			// Every variation save queues a deferred PARENT sync that WooCommerce
			// runs on the shutdown hook — after this flag is restored, which
			// re-opened the export loopback for the parent (measured: a
			// product.template.create fired at shutdown and duplicated the
			// just-imported product in Odoo). Drain the queue here, while exports
			// are still suppressed; the shutdown hook then finds it empty.
			if ( class_exists( 'WC_Post_Data' ) && is_callable( array( 'WC_Post_Data', 'do_deferred_product_sync' ) ) ) {
				try {
					WC_Post_Data::do_deferred_product_sync();
				} catch ( \Throwable $erp7sync_defer_error ) {
					// A parent-sync failure must not replace the import's result.
					$this->logger->warning( sprintf( erp7sync_log_text( 'Deferred parent sync during import failed: %s' ), $erp7sync_defer_error->getMessage() ), 'product-import' );
				}
				// WooCommerce's walker does NOT empty the queue it just processed
				// (class-wc-post-data.php: do_deferred_product_sync walks the global
				// and leaves it populated), so without this the shutdown hook re-ran
				// the same parent syncs a second time — outside the flag window,
				// which is precisely the leak the drain above exists to close.
				// Everything queued has just been synced, so clearing loses nothing.
				$GLOBALS['wc_deferred_product_sync'] = array();
			}
			self::$importing = $erp7sync_was_importing;
		}
	}

	/**
	 * Body of import_from_odoo(), split out so the export-suppression flag is
	 * restored on every exit path.
	 *
	 * @param array  $odoo_product_data Odoo payload.
	 * @param string $context           Import context label.
	 * @param bool   $retrying_sku      Internal retry marker.
	 * @return int|WP_Error
	 */
	private function import_from_odoo_body( $odoo_product_data, $context = '', $retrying_sku = false ) {

		try {
			// Get settings.
			$update_products = erp7sync_get_setting( 'product_import_update', 'no' ) === 'yes';
			$update_stocks = erp7sync_get_setting( 'product_import_update_stocks', 'no' ) === 'yes';
			$update_price = erp7sync_get_setting( 'product_import_update_price', 'no' ) === 'yes';
			// Fix: Use include_description setting correctly (not exclude_description).
			$include_description = erp7sync_get_setting( 'product_import_include_description', 'yes' ) === 'yes';
			$include_images = erp7sync_get_setting( 'product_import_include_images', 'yes' ) === 'yes';
			$include_other_data = erp7sync_get_setting( 'product_import_include_other_data', 'yes' ) === 'yes';
			// Last line of defence, for products that arrive by callback rather
			// than through a filtered search. Reads the same place the form saves.
			$exclude_categories = erp7sync_product_import_excluded_categories();

			// Category from callback payload (preferred), fallback to legacy categ_id field.
			$odoo_category_details = isset( $odoo_product_data['categ_id_details'] ) && is_array( $odoo_product_data['categ_id_details'] )
				? $odoo_product_data['categ_id_details']
				: array();
			// The product's other Odoo categories, when the store named the field
			// holding them and the connector is new enough to send them. Absent
			// means "not asked, or not known" — which is not the same as an empty
			// list, and is why this is never defaulted to one: an import that
			// assumed "none" would take back categories it assigned last time.
			$odoo_extra_category_details = isset( $odoo_product_data['extra_categ_details'] ) && is_array( $odoo_product_data['extra_categ_details'] )
				? $odoo_product_data['extra_categ_details']
				: array();

			// A store that never named an extra category field knows there are
			// none, so the usual removal applies. One that did, and got nothing
			// back, knows only that nobody answered.
			$odoo_extra_known = ! function_exists( 'erp7sync_product_import_extra_category_field' )
				|| '' === erp7sync_product_import_extra_category_field()
				|| array_key_exists( 'extra_categ_details', (array) $odoo_product_data );
			$odoo_category_id = 0;
			if ( ! empty( $odoo_category_details['id'] ) ) {
				$odoo_category_id = absint( $odoo_category_details['id'] );
			} elseif ( isset( $odoo_product_data['categ_id'] ) ) {
				$odoo_category_id = is_array( $odoo_product_data['categ_id'] ) ? absint( $odoo_product_data['categ_id'][0] ) : absint( $odoo_product_data['categ_id'] );
			}

			// Check if product should be excluded by category.
			if ( $odoo_category_id && in_array( $odoo_category_id, $exclude_categories, true ) ) {
				$this->logger->info(
					sprintf( erp7sync_log_text( 'Product %d excluded by category %d' ), $odoo_product_data['id'] ?? 0, $odoo_category_id ),
					'product-import'
				);
				return new WP_Error( 'excluded_category', __( 'Product excluded by category setting', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			}

			// …or tagged with something the store does not want. Read from the
			// payload: this guard runs on the callback path too.
			$erp7sync_tag_field = erp7sync_odoo_product_tag_field();
			if ( ! empty( erp7sync_product_excluded_tags( 'import' ) ) && isset( $odoo_product_data[ $erp7sync_tag_field ] ) ) {
				$erp7sync_incoming_tags = $this->payload_tag_names( (array) $odoo_product_data[ $erp7sync_tag_field ], $odoo_product_data['id'] ?? 0 );
				if ( erp7sync_product_tags_excluded( $erp7sync_incoming_tags, 'import' ) ) {
					$this->logger->info(
						sprintf( erp7sync_log_text( 'Product %1$d excluded: tagged %2$s in Odoo' ), $odoo_product_data['id'] ?? 0, implode( ', ', $erp7sync_incoming_tags ) ),
						'product-import'
					);
					return new WP_Error( 'excluded_tag', __( 'Product excluded by the Odoo tag skip list', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
				}
			}

			// …or named outright. Same last line of defence: a callback carries
			// the product straight here without passing the filtered search, so
			// a template the merchant excluded would otherwise arrive anyway.
			$erp7sync_excluded_templates = erp7sync_product_import_excluded_template_ids();
			$erp7sync_template_id        = isset( $odoo_product_data['id'] ) ? absint( $odoo_product_data['id'] ) : 0;
			if ( $erp7sync_template_id && in_array( $erp7sync_template_id, $erp7sync_excluded_templates, true ) ) {
				$this->logger->info(
					sprintf( erp7sync_log_text( 'Product %d excluded: its Odoo template id is on the skip list' ), $erp7sync_template_id ),
					'product-import'
				);
				return new WP_Error( 'excluded_template', __( 'Product excluded by the Odoo product ID skip list', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			}

			// …or no longer marked ready. The run chose it when it built its list,
			// and someone may have unticked it since: importing it anyway put a
			// page the merchant had taken down back on the shop. An order import
			// is left alone, as before: the product has been sold, and the order
			// needs it.
			if ( 'order_import' !== $context && erp7sync_product_import_marked_not_ready( $odoo_product_data ) ) {
				$this->logger->info(
					sprintf( erp7sync_log_text( 'Product %1$d skipped: it is no longer marked ready in Odoo (%2$s)' ), $odoo_product_data['id'] ?? 0, erp7sync_product_import_ready_field() ),
					'product-import'
				);
				return new WP_Error( 'not_ready', __( 'Product skipped: it is not marked ready in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			}

			// Get SKU mapping setting (default_code or barcode).
			$sku_mapping = erp7sync_get_setting( 'sku_mapping', 'default_code' );
			$sku_field = ( 'barcode' === $sku_mapping ) ? 'barcode' : 'default_code';

			// Check if product already exists by SKU or Odoo ID.
			$odoo_id = isset( $odoo_product_data['id'] ) ? absint( $odoo_product_data['id'] ) : 0;
			$sku = isset( $odoo_product_data[ $sku_field ] ) ? sanitize_text_field( $odoo_product_data[ $sku_field ] ) : '';

			// Validate SKU for simple products.
			$has_attribute_lines = ! empty( $odoo_product_data['attribute_line_ids'] );
			$odoo_is_variant     = ! empty( $odoo_product_data['is_variant'] );
			// Node.js middleware may send variants under `variants` instead of `product_variants`.
			$variations = array();
			if ( isset( $odoo_product_data['product_variants'] ) && is_array( $odoo_product_data['product_variants'] ) ) {
				$variations = $odoo_product_data['product_variants'];
			} elseif ( isset( $odoo_product_data['variants'] ) && is_array( $odoo_product_data['variants'] ) ) {
				$variations = $odoo_product_data['variants'];
			}
			$variations_count   = is_array( $variations ) ? count( $variations ) : 0;

			// One variant makes a variable product only when that variant has an
			// attribute value to tell it apart (Size: Unica). An attribute line on
			// its own is not enough: an attribute set to "never create variants"
			// in Odoo (a brand, a spec used for website filters) is a line on the
			// template and never a value on the variant. Counting it took the SKU
			// off a simple product for a variation that could not be created, so
			// every update emptied the SKU the store matches products on.
			$is_variable = ( isset( $odoo_product_data['product_variant_count'] ) && (int) $odoo_product_data['product_variant_count'] > 1 )
				|| ( $has_attribute_lines && $variations_count > 0 && $this->variants_carry_attribute_values( $variations ) )
				|| $variations_count > 1;

			$sku_was_generated = false;

			// If SKU is missing and this is called from order import, generate a SKU automatically
			if ( ! $is_variable && empty( $sku ) ) {
				if ( 'order_import' === $context ) {
					// Deterministic SKU from the Odoo ID so re-imports resolve to the same
					// product instead of minting a new SKU (and product) every run.
					$product_name = isset( $odoo_product_data['name'] ) ? sanitize_text_field( $odoo_product_data['name'] ) : 'Unknown';
					$generated_sku = 'ODOO-' . $odoo_id;

					// If another WooCommerce product already carries this SKU it is almost
					// certainly this Odoo product from a previous import — keep the SKU so
					// the match below finds it. Only disambiguate (deterministically) when
					// the holder maps to a different Odoo product.
					$existing_by_sku = wc_get_product_id_by_sku( $generated_sku );
					if ( $existing_by_sku ) {
						$holder_odoo_id = absint( get_post_meta( $existing_by_sku, '_odoo_product_id', true ) );
						if ( $holder_odoo_id && $holder_odoo_id !== $odoo_id ) {
							$generated_sku = 'ODOO-' . $odoo_id . '-X' . $existing_by_sku;
						}
					}

					$sku = $generated_sku;
					$sku_was_generated = true;
					$odoo_product_data[ $sku_field ] = $sku;
					
					$this->logger->info(
						sprintf( erp7sync_log_text( 'Generated SKU "%s" for product "%s" (Odoo ID: %d) during order import' ), $sku, $product_name, $odoo_id ),
						'product-import'
					);
				} else {
					// For regular imports, reject products without SKU
					$product_name = isset( $odoo_product_data['name'] ) ? sanitize_text_field( $odoo_product_data['name'] ) : 'Unknown';
					$error_message = sprintf(
						'Product "%s" (Odoo ID: %d) has missing/invalid SKU (field: %s). This product will not be imported.',
						$product_name,
						$odoo_id,
						$sku_field
					);
					// Counted, not shouted. A catalogue where 34 products have no
					// barcode produced 34 FAILED lines on every run — one fixable
					// cause with one answer, logged as if it were 34 unrelated
					// failures. The run summary reports the total; the per-product
					// line stays for anyone who needs to know which ones, at a
					// level that does not read as a plugin fault.
					if ( function_exists( 'erp7sync_count_import_outcome' ) ) {
						erp7sync_count_import_outcome( 'no_sku' );
					}
					$error_log_key = 'odoo_err_' . $odoo_id;
					if ( ! get_transient( $error_log_key ) ) {
						$this->logger->info( $error_message, 'product-import' );
						set_transient( $error_log_key, true, 3600 ); // 1 hour
					}
					return new WP_Error( 'missing_sku', $error_message );
				}
			}

			// For variable products, check all variations have SKU before proceeding.
			if ( $is_variable && ! empty( $variations ) ) {
				$variations_without_sku = array();
				foreach ( $variations as $index => $variation_data ) {
					$variation_sku = isset( $variation_data[ $sku_field ] ) ? sanitize_text_field( $variation_data[ $sku_field ] ) : '';
					if ( empty( $variation_sku ) ) {
						if ( 'order_import' === $context ) {
							// Generate SKU for variation during order import
							$variation_id = isset( $variation_data['id'] ) ? absint( $variation_data['id'] ) : 0;
							if ( $variation_id > 0 ) {
								// Deterministic SKU (see parent-product comment above): reuse on
								// re-import; disambiguate only against a different Odoo variation.
								$generated_sku = 'ODOO-VAR-' . $variation_id;
								$existing_by_sku = wc_get_product_id_by_sku( $generated_sku );
								if ( $existing_by_sku ) {
									$holder_variation_id = absint( get_post_meta( $existing_by_sku, '_odoo_variation_id', true ) );
									if ( $holder_variation_id && $holder_variation_id !== $variation_id ) {
										$generated_sku = 'ODOO-VAR-' . $variation_id . '-X' . $existing_by_sku;
									}
								}
								$variations[ $index ][ $sku_field ] = $generated_sku;
								$this->logger->info(
									sprintf( erp7sync_log_text( 'Generated SKU "%s" for variation ID %d during order import' ), $generated_sku, $variation_id ),
									'product-import'
								);
							} else {
								$variation_name = isset( $variation_data['display_name'] ) ? $variation_data['display_name'] : ( isset( $variation_data['name'] ) ? $variation_data['name'] : 'Unknown' );
								$variations_without_sku[] = sprintf( '"%s"', $variation_name );
							}
						} else {
							$variation_name = isset( $variation_data['display_name'] ) ? $variation_data['display_name'] : ( isset( $variation_data['name'] ) ? $variation_data['name'] : 'Unknown' );
							$variation_id = isset( $variation_data['id'] ) ? absint( $variation_data['id'] ) : 0;
							$variations_without_sku[] = sprintf( '"%s" (ID: %d)', $variation_name, $variation_id );
						}
					}
				}

				if ( ! empty( $variations_without_sku ) && 'order_import' !== $context ) {
					$product_name = isset( $odoo_product_data['name'] ) ? sanitize_text_field( $odoo_product_data['name'] ) : 'Unknown';
					$error_message = sprintf(
						'Variable product "%s" (Odoo ID: %d) has variations missing SKU (field: %s): %s. This product will not be imported.',
						$product_name,
						$odoo_id,
						$sku_field,
						implode( ', ', $variations_without_sku )
					);
					// Prevent duplicate error logging for the same product within 1 hour.
					// Use shorter transient name and longer timeout to reduce database clutter.
					$error_log_key = 'odoo_err_' . $odoo_id;
					if ( ! get_transient( $error_log_key ) ) {
						$this->logger->error( $error_message, 'product-import' );
						set_transient( $error_log_key, true, 3600 ); // 1 hour
					}
					return new WP_Error( 'missing_variation_sku', $error_message );
				}
				
				// Update the variations array with generated SKUs
				if ( 'order_import' === $context ) {
					$odoo_product_data['product_variants'] = $variations;
					$odoo_product_data['variants']        = $variations; // keep callback shape compatible
				}
			}

			$existing_product_id = 0;

			// Search by SKU first.
			if ( ! empty( $sku ) ) {
				$existing_product_id = wc_get_product_id_by_sku( $sku );
			}

			// If not found by SKU, search by Odoo ID meta.
			if ( ! $existing_product_id && $odoo_id ) {
				$args = array(
					'post_type' => 'product',
					// 'any', not the get_posts() default of 'publish'. A product
					// this importer marked draft (Odoo inactive) was invisible to
					// its own lookup, so the next run created a second copy. It
					// bites variable products hardest: their Odoo template has no
					// default_code — that field is related to the single variant
					// and is empty once there are two — so the SKU branch above
					// never matches and this is the only thing preventing a
					// duplicate.
					'post_status' => 'any',
					'meta_query' => array(
						array(
							'key' => '_odoo_product_id',
							'value' => $odoo_id,
							'compare' => '=',
						),
					),
					'posts_per_page' => 1,
					'fields' => 'ids',
				);
				$products = get_posts( $args );
				if ( ! empty( $products ) ) {
					$existing_product_id = $products[0];
				}
			}

			// Still nothing, and this is a variable product: match on a VARIANT
			// SKU and take its parent. Odoo keeps the SKUs on the variants, so
			// this re-links a parent whose _odoo_product_id was lost — after a
			// reconnection, a restore, or a manual edit — instead of importing
			// the whole product a second time.
			if ( ! $existing_product_id && ! empty( $variations ) && is_array( $variations ) ) {
				foreach ( $variations as $erp7sync_variant ) {
					$erp7sync_vsku = '';
					if ( is_array( $erp7sync_variant ) ) {
						$erp7sync_vsku = (string) ( $erp7sync_variant['default_code'] ?? $erp7sync_variant['sku'] ?? '' );
					}
					$erp7sync_vsku = trim( $erp7sync_vsku );
					if ( '' === $erp7sync_vsku ) {
						continue;
					}

					$erp7sync_vid = wc_get_product_id_by_sku( $erp7sync_vsku );
					if ( ! $erp7sync_vid ) {
						continue;
					}

					$erp7sync_parent = wp_get_post_parent_id( $erp7sync_vid );
					$erp7sync_candidate = $erp7sync_parent ? (int) $erp7sync_parent : (int) $erp7sync_vid;
					if ( 'product' !== get_post_type( $erp7sync_candidate ) ) {
						continue;
					}

					// Only claim it when it is unclaimed or already ours — never
					// steal a product that belongs to a different Odoo template.
					$erp7sync_claimed = absint( get_post_meta( $erp7sync_candidate, '_odoo_product_id', true ) );
					if ( $erp7sync_claimed && $erp7sync_claimed !== absint( $odoo_id ) ) {
						continue;
					}

					$existing_product_id = $erp7sync_candidate;
					$this->logger->info(
						sprintf( erp7sync_log_text( 'Product import: matched Odoo template %d to WooCommerce #%d via variation SKU %s' ), absint( $odoo_id ), $existing_product_id, $erp7sync_vsku ),
						'product-import'
					);
					break;
				}
			}

			// If product exists and update is disabled, skip.
			if ( $existing_product_id && ! $update_products ) {
				// Record the link even though nothing else is updated. Matching
				// and then discarding the result left a product with no
				// _odoo_product_id, and a variable product has no template SKU
				// to match on either — so the next import found nothing and
				// created a second copy. Persisting it here makes the match
				// durable, which is the whole point of having made it.
				$this->remember_odoo_link( $existing_product_id, $odoo_id );
				$this->logger->info(
					sprintf( erp7sync_log_text( 'Product %d already exists and update is disabled' ), $existing_product_id ),
					'product-import'
				);
				if ( function_exists( 'erp7sync_count_import_outcome' ) ) {
					erp7sync_count_import_outcome( 'skipped', $existing_product_id );
				}
				$this->maybe_queue_ecommerce_extras( $existing_product_id, $odoo_id, $odoo_product_data );
				return $existing_product_id;
			}

			// Odoo stamps write_date on every change. If it has not moved since the
			// last import of this product, re-applying the same values would only
			// burn a WooCommerce product save — which is the expensive half of an
			// import: term updates, lookup-table writes and cache invalidation.
			//
			// Deliberately does not touch which records are fetched from Odoo; this
			// only avoids the local write.
			if ( $existing_product_id && (bool) apply_filters( 'erp7sync_import_skip_unchanged', true ) ) {
				// Compare what an import would WRITE, not when Odoo last touched
				// the template.
				//
				// write_date belongs to product.template. Editing a variant's SKU
				// writes product.product and leaves the template's timestamp
				// alone, so this check skipped the very change the merchant had
				// just made — a reported bug: the new SKU never arrived. The
				// reverse was equally wrong: a stock move or pricelist touch bumps
				// write_date and rewrote the product in full for a change the
				// store had not asked to import.
				//
				// A missing fingerprint (first run after upgrade) counts as
				// changed, so the store is rewritten once and correct thereafter.
				$erp7sync_incoming_print = erp7sync_product_import_fingerprint( $odoo_product_data );
				if ( '' !== $erp7sync_incoming_print ) {
					$erp7sync_last_print = (string) get_post_meta( $existing_product_id, '_erp7sync_odoo_payload_hash', true );
					// A simple product that has no SKU while Odoo sends one is not
					// up to date, whatever the fingerprint says. Imports before
					// 2.3.11 emptied the SKU of one-variant products with an
					// attribute line and recorded the fingerprint all the same, so
					// without this a re-import would skip them and never put the
					// SKU back. Not for a store that keeps its own SKUs: the import
					// would not write one, so the product would be rewritten every run.
					$erp7sync_sku_missing = ! $is_variable && '' !== (string) $sku
						&& erp7sync_product_update_field_on( 'sku' )
						&& '' === (string) get_post_meta( $existing_product_id, '_sku', true );
					if ( '' !== $erp7sync_last_print && $erp7sync_last_print === $erp7sync_incoming_print && ! $erp7sync_sku_missing ) {
						// "Hide Products Priced 0" still applies. The fingerprint
						// leaves the price out on a store that does not sync
						// prices, and a product imported at 0 before the switch
						// was on has nothing new to import: skipped here, either
						// would stay on sale. Saved only when the visibility
						// changed.
						if ( ! $is_variable && function_exists( 'erp7sync_zero_price_visibility' ) ) {
							$erp7sync_zero_product = wc_get_product( $existing_product_id );
							$erp7sync_zero_odoo_price = erp7sync_odoo_price_is_shop_price() ? ( $odoo_product_data['list_price'] ?? null ) : null;
							if ( $erp7sync_zero_product && '' !== erp7sync_zero_price_visibility( $erp7sync_zero_product, $erp7sync_zero_odoo_price, 'product-import' ) ) {
								$erp7sync_zero_product->save();
							}
						}
						// Same reasoning as the update-disabled branch above: the
						// match is worth keeping even when the product itself
						// needs no write.
						$this->remember_odoo_link( $existing_product_id, $odoo_id );
						$this->logger->info(
							sprintf( erp7sync_log_text( 'Product %d: nothing this import would write has changed in Odoo — no WooCommerce update needed' ), $existing_product_id ),
							'product-import'
						);
						if ( function_exists( 'erp7sync_count_import_outcome' ) ) {
							erp7sync_count_import_outcome( 'skipped', $existing_product_id );
						}
						// The image is still asked about, because the fingerprint
						// above deliberately does not include it: a base64 blob is
						// expensive to hash and the image keeps its own checksum.
						// That left the two halves each assuming the other looked —
						// so a product whose only change in Odoo was its picture
						// kept the old one for good. Verified against Odoo 20:
						// replacing the image changed nothing until this ran.
						//
						// Cheap to call: it hashes the image it was handed and
						// returns immediately when that matches what is stored.
						if ( $include_images ) {
							$this->maybe_set_featured_image_from_odoo( $existing_product_id, $odoo_id, $odoo_product_data, $existing_product_id, $update_products && erp7sync_product_update_field_on( 'images' ) );
						}
						$this->maybe_queue_ecommerce_extras( $existing_product_id, $odoo_id, $odoo_product_data );
						return $existing_product_id;
					}
				}
			}

			// Prepare product data.
			$product_name = isset( $odoo_product_data['name'] ) ? sanitize_text_field( $odoo_product_data['name'] ) : '';
			if ( empty( $product_name ) ) {
				return new WP_Error( 'missing_name', __( 'Product name is required', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			}

			// Create or update product.
			if ( $existing_product_id ) {
				$product = wc_get_product( $existing_product_id );
				// Convert to variable if needed.
				if ( $is_variable && ! $product->is_type( 'variable' ) ) {
					wp_set_object_terms( $existing_product_id, 'variable', 'product_type' );
					$product = wc_get_product( $existing_product_id );
				}
			} elseif ( $is_variable ) {
					$product = new WC_Product_Variable();
			} else {
				$product = new WC_Product();
			}

			// Which fields an update may change is the store's choice (Settings →
			// Products → Update Products), so a name, text or category it edits in
			// WooCommerce is not replaced on the next run. A new product has
			// nothing of its own yet and takes every field from Odoo.
			$erp7sync_writes = static function ( $field ) use ( $existing_product_id ) {
				return ! $existing_product_id || erp7sync_product_update_field_on( $field );
			};

			if ( $erp7sync_writes( 'name' ) ) {
				$product->set_name( $product_name );
			}

			// Which SKU the PARENT gets, which for a variable product is usually
			// none at all.
			//
			// A variable product in WooCommerce is a container: stock, price and
			// the SKU belong to the variations under it, and a SKU may exist on
			// one product or variation, never two. Odoo's
			// product.template.default_code is a related field pointing at the
			// single variant, so a template with ONE variant reports that
			// variant's reference as its own — a store importing a product with
			// a single-value attribute (Size: Unica) had MOC-NEG-TU written to
			// the parent, and WooCommerce then refused the variation that
			// actually carried it. That throw comes from set_sku() rather than
			// save(), so the try/catch around the variation save never saw it:
			// it escaped the whole import and left a variable product with no
			// variations, no price and nothing the import does after that step,
			// failing again on every run.
			//
			// A template with two or more variants has no default_code at all,
			// which is why only single-variant templates were affected.
			$erp7sync_parent_sku = $sku;
			if ( $is_variable && $this->sku_belongs_to_a_variant( $sku, $variations, $sku_field ) ) {
				$erp7sync_parent_sku = '';
			}

			/**
			 * The SKU written to an imported product, before it is written.
			 *
			 * Return the Odoo SKU to put a variant's reference back on the
			 * variable parent as earlier versions did, or any other string to
			 * give the parent a reference of its own. An empty string leaves
			 * the parent without one.
			 *
			 * @param string $erp7sync_parent_sku What the import would write ('' for none).
			 * @param string $sku                 The SKU Odoo reports for the template.
			 * @param bool   $is_variable         Whether this is a variable product.
			 * @param array  $odoo_product_data   The Odoo payload.
			 */
			$erp7sync_parent_sku = (string) apply_filters( 'erp7sync_import_parent_sku', $erp7sync_parent_sku, $sku, $is_variable, $odoo_product_data );

			if ( '' !== $erp7sync_parent_sku && ( ! $existing_product_id || $update_products ) && $erp7sync_writes( 'sku' ) ) {
				// Never replace an existing product's real SKU with an auto-generated one
				// (matched-by-Odoo-ID products may carry a merchant-assigned SKU).
				$current_sku = $existing_product_id ? (string) $product->get_sku() : '';
				if ( ! ( $sku_was_generated && '' !== $current_sku && $current_sku !== $sku ) ) {
					$product->set_sku( $erp7sync_parent_sku );
				}
			}

			// A product imported before this was fixed is sitting at zero
			// variations with the variant's SKU on its parent. Leaving that
			// alone would keep it that way for ever, because the variation can
			// never be created while the parent holds what it needs — so the
			// parent lets go of it here, whatever "update existing products"
			// says: the import is about to create the variation it belongs to.
			//
			// Only that exact SKU, so a reference the store put on the parent
			// itself is never taken away.
			if ( $is_variable && '' === $erp7sync_parent_sku && $existing_product_id && '' !== (string) $sku ) {
				if ( (string) $product->get_sku() === (string) $sku ) {
					$product->set_sku( '' );
					$this->logger->info(
						sprintf( erp7sync_log_text( 'Released SKU %1$s from variable product %2$d so its variation can carry it' ), $sku, $existing_product_id ),
						'product-import'
					);
				}
			}

			// Price is not written here. The product import brings the catalogue —
			// names, SKUs, descriptions, images, categories, variants — and the
			// inventory sync owns price and stock, on its own schedule or on
			// demand (erp7sync_apply_inventory_sync_data). Writing them in both
			// places meant a product import could overwrite a figure the
			// inventory run had just corrected, and could replace a price a
			// merchant had set by hand in WooCommerce.

			// Set description if included.
			//
			// Odoo keeps two of these and they are not interchangeable:
			// `description` is the INTERNAL note, which staff use for picking
			// instructions, supplier remarks and anything else nobody outside
			// the company should read; `description_sale` is the text Odoo
			// itself puts in front of customers on quotations and invoices.
			//
			// This imported the internal note into WooCommerce's long
			// description — the main body of the public product page. Whatever
			// was in Odoo's internal notes was published to the storefront, and
			// nothing on either side said so.
			//
			// The customer-facing text is now what reaches the public page. A
			// store that genuinely wants the internal note there can ask for it,
			// which also restores exactly what this used to do.
			if ( $include_description ) {
				$erp7sync_targets = erp7sync_import_description_targets(
					$odoo_product_data,
					'yes' === erp7sync_get_setting( 'product_import_internal_notes', 'no' )
				);
				if ( null !== $erp7sync_targets['long'] && $erp7sync_writes( 'description' ) ) {
					$product->set_description( wp_kses_post( $erp7sync_targets['long'] ) );
				}
				if ( null !== $erp7sync_targets['short'] && $erp7sync_writes( 'short_description' ) ) {
					$product->set_short_description( wp_kses_post( $erp7sync_targets['short'] ) );
				}
			}

			// Stock: a NEW product is created tracked and empty; an existing one is
			// never touched.
			//
			// New products need a defined stock state — WooCommerce treats an
			// untracked product as always in stock, so importing a catalogue
			// without one would put every item on sale at a quantity nobody has
			// confirmed. Zero and out-of-stock is the safe starting point: the
			// inventory sync sets the real figure on its next run, and until then
			// nothing can be oversold.
			//
			// Existing products are left exactly as they are. Their stock is
			// whatever the inventory sync or the merchant last set, and a
			// catalogue re-import must not reset that to zero.
			if ( ! $existing_product_id && ! $is_variable ) {
				if ( function_exists( 'erp7sync_stock_untracked_mode' ) && erp7sync_stock_untracked_mode() ) {
					// Odoo decides availability. Created untracked and out of
					// stock, not in stock: an untracked product with no status
					// is purchasable, and nothing has confirmed there is any of
					// it yet. The first inventory sync sets the real status.
					$product->set_manage_stock( false );
					$product->set_stock_status( 'outofstock' );
				} else {
					$product->set_manage_stock( true );
					$product->set_stock_quantity( 0 );
					$product->set_stock_status( 'outofstock' );
				}
			}

			// Set status.
			$is_active = isset( $odoo_product_data['active'] ) ? (bool) $odoo_product_data['active'] : true;
			$erp7sync_status = $is_active ? 'publish' : 'draft';

			// Held by an earlier import and still waiting for its price. The rule
			// below was asked about new products only, so the next import that had
			// anything to write published these without one. A price of 0 does not
			// end the wait, as in erp7sync_publish_held_draft().
			$erp7sync_still_held = $existing_product_id && 'draft' === $product->get_status()
				&& 'yes' === (string) $product->get_meta( '_erp7sync_awaiting_price' );

			// A new product with no price is not published yet.
			//
			// Price belongs to the inventory and price sync, which runs on its
			// own schedule — so a catalogue import put products on the
			// storefront published, out of stock and with no price, and left
			// them that way until the next price run. On a daily schedule that
			// is a day of shop a customer can neither buy from nor judge.
			//
			// Held as a draft instead, and published by the price sync as soon
			// as it has a price. Only on creation, or while it is still held: a
			// product the shop has published is never unpublished by an import.
			//
			// And only when something will actually publish it later. The price
			// sync is what does that, and "Update prices" is off by default —
			// so holding a product back on a store that never runs it meant the
			// whole imported catalogue sat in draft for good. That is worse
			// than the problem: an unpriced product on the shelf is at least
			// visible and fixable, an invisible one is neither. Reported after
			// an import left every product a draft.
			// Asked of the same helper the cron schedules by: "Update prices"
			// alone is not enough, the inventory sync switch must be on too.
			$erp7sync_price_sync_will_run = erp7sync_price_sync_will_run();
			if ( ( ! $existing_product_id || $erp7sync_still_held ) && ! $is_variable && 'publish' === $erp7sync_status
				&& $erp7sync_price_sync_will_run ) {
				$erp7sync_price_now = $product->get_price( 'edit' );
				if ( '' === $erp7sync_price_now || null === $erp7sync_price_now || ( $erp7sync_still_held && (float) $erp7sync_price_now <= 0 ) ) {
					$erp7sync_status = 'draft';
					$product->update_meta_data( '_erp7sync_awaiting_price', 'yes' );
					$this->logger->info(
						sprintf(
							$erp7sync_still_held
								? erp7sync_log_text( 'Product "%1$s" (Odoo %2$d) stays a draft: it still has no price. The inventory and price sync publishes it once Odoo gives it one.' )
								: erp7sync_log_text( 'Product "%1$s" (Odoo %2$d) created as a draft: it has no price yet. The inventory and price sync publishes it once Odoo gives it one.' ),
							isset( $odoo_product_data['name'] ) ? $odoo_product_data['name'] : '',
							(int) $odoo_id
						),
						'product-import'
					);
				}
			}

			if ( $erp7sync_writes( 'status' ) ) {
				$product->set_status( $erp7sync_status );
			}

			// Save product.
			$erp7sync_was_new = ! $existing_product_id;
			$product_id = $product->save();

			if ( ! $product_id ) {
				return new WP_Error( 'save_failed', __( 'Failed to save product', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			}

			// "Hide Products Priced 0". The import never writes the price, but
			// it has Odoo's, and a product Odoo has at 0 is hidden from the shop
			// now rather than left on sale until the price sync runs. After the
			// save, so a new product's log line has its id; saved again only
			// when the visibility changed. Odoo's price counts only where it is
			// the shop's price; otherwise the WooCommerce price alone decides.
			if ( ! $is_variable && function_exists( 'erp7sync_zero_price_visibility' )
				&& '' !== erp7sync_zero_price_visibility( $product, erp7sync_odoo_price_is_shop_price() ? ( $odoo_product_data['list_price'] ?? null ) : null, 'product-import' ) ) {
				$product->save();
			}

			// Recorded here rather than inferred later: this is the only place
			// that knows whether a product was new, and the summary has been
			// reporting completed queue rows as creations for want of it.
			if ( function_exists( 'erp7sync_count_import_outcome' ) ) {
				erp7sync_count_import_outcome( $erp7sync_was_new ? 'created' : 'updated', $product_id );
			}

			// The eCommerce description arrives in a later step, which fills a new
			// product even when the store keeps its own descriptions on update.
			if ( $erp7sync_was_new && ! erp7sync_product_update_field_on( 'description' ) ) {
				update_post_meta( $product_id, '_erp7sync_created_from_odoo', '1' );
			}

			// Store Odoo product ID (template ID) - always set for parent products
			// Fixed: Ensure parent products always have _odoo_product_id set, even on updates
			if ( $odoo_id ) {
				update_post_meta( $product_id, '_odoo_product_id', $odoo_id );
				// Clean up any incorrect _odoo_variation_id on parent products (should only be on variations)
				if ( $is_variable ) {
					delete_post_meta( $product_id, '_odoo_variation_id' );
				}
			}

			// Additional Product Data: Other product fields (meta only).
			if ( $include_other_data ) {
				if ( isset( $odoo_product_data['barcode'] ) ) {
					update_post_meta( $product_id, '_odoo_barcode', sanitize_text_field( (string) $odoo_product_data['barcode'] ) );
				}
				if ( isset( $odoo_product_data['standard_price'] ) ) {
					update_post_meta( $product_id, '_odoo_standard_price', (string) floatval( $odoo_product_data['standard_price'] ) );
				}
				if ( isset( $odoo_product_data['type'] ) ) {
					update_post_meta( $product_id, '_odoo_product_type', sanitize_text_field( (string) $odoo_product_data['type'] ) );
				}
			}

			// Additional Product Data: Images (featured image).
			if ( $include_images ) {
				$this->maybe_set_featured_image_from_odoo( $product_id, $odoo_id, $odoo_product_data, $existing_product_id, $update_products && $erp7sync_writes( 'images' ) );
			}

			// Tags: Odoo's, or the store's own additions, or both.
			if ( function_exists( 'erp7sync_product_tag_sync_enabled' ) && $erp7sync_writes( 'tags' ) ) {
				$this->import_product_tags( $product_id, $odoo_product_data );
			}

			// Handle categories if setting allows.
			if ( erp7sync_get_setting( 'product_import_categories', 'no' ) === 'yes' && $erp7sync_writes( 'categories' ) ) {
				if ( ! empty( $odoo_category_details ) && ! empty( $odoo_category_details['id'] ) ) {
					$this->import_product_category_from_details( $product_id, $odoo_category_details, $odoo_extra_category_details, $odoo_extra_known );
				} elseif ( $odoo_category_id ) {
					// Do not query Odoo for category details in callback flow.
					$this->logger->warning(
						sprintf(
							erp7sync_log_text( 'Category import skipped for product %d: categ_id_details missing (categ_id=%d).' ),
							$product_id,
							$odoo_category_id
						),
						'product-import'
					);
				}
			}

			// Handle attributes: local (product-only) or global (create WC taxonomies).
			$attributes_as = erp7sync_get_setting( 'product_import_attributes_as', 'local' );
			// Backward compat: old yes/no setting.
			if ( ! in_array( $attributes_as, array( 'local', 'global' ), true ) ) {
				$attributes_as = erp7sync_get_setting( 'product_import_attributes', 'no' ) === 'yes' ? 'global' : 'local';
			}
			$variants_created = 0;
			if ( $attributes_as === 'local' || $attributes_as === 'global' ) {
				if ( $is_variable && ! empty( $variations ) ) {
					$variants_created = $this->create_product_variations( $product_id, $variations, $odoo_product_data, $update_stocks, $update_price, $attributes_as, $include_other_data );
				} else {
					$this->set_product_attributes( $product_id, $odoo_product_data, $attributes_as );
				}
			}

			// Field mapping rules, Odoo -> WooCommerce. Written before the sync
			// markers below so a mapping failure cannot leave a product marked synced
			// with its mapped fields missing. A simple product is its one variant, so
			// its variant rules read that variant's record. Inbound: the save must not
			// send these values straight back to Odoo.
			if ( function_exists( 'erp7sync_fm_apply_import' ) ) {
				$erp7sync_mapped = wc_get_product( $product_id );
				if ( $erp7sync_mapped ) {
					$erp7sync_applied = erp7sync_fm_apply_import( $erp7sync_mapped, $odoo_product_data, 'product.template', 'product' );
					if ( ! $erp7sync_mapped->is_type( 'variable' ) ) {
						$erp7sync_variant_rows = ! empty( $odoo_product_data['product_variants'] ) && is_array( $odoo_product_data['product_variants'] )
							? $odoo_product_data['product_variants']
							: ( ( ! empty( $odoo_product_data['variants'] ) && is_array( $odoo_product_data['variants'] ) ) ? $odoo_product_data['variants'] : array() );
						$erp7sync_first_variant = ( isset( $erp7sync_variant_rows[0] ) && is_array( $erp7sync_variant_rows[0] ) ) ? $erp7sync_variant_rows[0] : array();
						$erp7sync_applied      += erp7sync_fm_apply_import( $erp7sync_mapped, $erp7sync_first_variant, 'product.product', 'product' );
					}
					if ( $erp7sync_applied > 0 ) {
						$erp7sync_save_mapped = static function () use ( $erp7sync_mapped ) {
							$erp7sync_mapped->save();
						};
						if ( function_exists( 'erp7sync_without_product_export' ) ) {
							erp7sync_without_product_export( $erp7sync_save_mapped );
						} else {
							$erp7sync_save_mapped();
						}
					}
				}
			}

			// Store sync metadata.
			update_post_meta( $product_id, '_odoo_synced', 'yes' );
			update_post_meta( $product_id, '_odoo_synced_date', current_time( 'mysql' ) );

			// The local copy is now complete, so it is safe to export again. Order
			// import marks the placeholders it creates, and the export worker
			// refuses those — otherwise a parent holding one of four variants
			// would replace the template's attribute lines in Odoo and destroy
			// the rest.
			if ( function_exists( 'erp7sync_clear_partial_order_import_flag' ) ) {
				erp7sync_clear_partial_order_import_flag( $product_id );
			}

			// Log import with variant count if applicable.
			if ( $is_variable && $variants_created > 0 ) {
				$this->logger->info(
					sprintf( erp7sync_log_text( 'Imported product from Odoo: %s (WC ID: %d) with %d variant(s)' ), $product_name, $product_id, $variants_created ),
					'product-import'
				);
			} else {
				$this->logger->info(
					sprintf( erp7sync_log_text( 'Imported product from Odoo: %s (WC ID: %d)' ), $product_name, $product_id ),
					'product-import'
				);
			}

			// Store variant count in product meta for summary tracking.
			if ( $variants_created > 0 ) {
				update_post_meta( $product_id, '_odoo_variants_created', $variants_created );
			}

			// Baseline for the next import. Recorded only here, after the product
			// has actually been written, so a failure part-way cannot make the
			// product look up to date and get skipped forever.
			// The fingerprint the next run compares against. Written after the
			// import, so a run that failed part way does not claim the product is
			// up to date.
			$erp7sync_written_print = erp7sync_product_import_fingerprint( $odoo_product_data );
			if ( '' !== $erp7sync_written_print ) {
				update_post_meta( $product_id, '_erp7sync_odoo_payload_hash', $erp7sync_written_print );
			}

			// Kept for support and for the image-checksum path that reads it.
			if ( isset( $odoo_product_data['write_date'] ) && '' !== trim( (string) $odoo_product_data['write_date'] ) ) {
				update_post_meta( $product_id, '_erp7sync_odoo_write_date', trim( (string) $odoo_product_data['write_date'] ) );
			}

			$this->maybe_queue_ecommerce_extras( $product_id, $odoo_id, $odoo_product_data );

			return $product_id;

		} catch ( Exception $e ) {
			// WooCommerce rejects a SKU that is already in wc_product_meta_lookup.
			// When the matching product still exists that is a genuine duplicate,
			// but the row can also outlive the product — deleting products without
			// going through wp_delete_post() leaves the lookup table behind, and
			// every future import of that SKU then fails permanently against a
			// product that is not there. Clear the orphans and try once more.
			$erp7sync_sku = isset( $odoo_product_data['default_code'] ) ? (string) $odoo_product_data['default_code'] : '';
			if ( '' !== $erp7sync_sku
				&& ! $retrying_sku
				&& erp7sync_is_orphan_sku_lookup_error( $e->getMessage() )
			) {
				$erp7sync_cleared = erp7sync_clear_orphan_sku_lookup( $erp7sync_sku );
				if ( $erp7sync_cleared > 0 ) {
					$this->logger->warning(
						sprintf(
							erp7sync_log_text( 'SKU %1$s was held by %2$d stale lookup row(s) for deleted product(s); cleared and retrying import.' ),
							$erp7sync_sku,
							$erp7sync_cleared
						),
						'product-import'
					);
					return $this->import_from_odoo( $odoo_product_data, $context, true );
				}
			}

			$this->logger->error(
				sprintf( erp7sync_log_text( 'Error importing product from Odoo: %s' ), $e->getMessage() ),
				'product-import'
			);
			return new WP_Error( 'import_exception', $e->getMessage() );
		}
	}


	/**
	 * The tag names a product payload carries, for the skip list.
	 *
	 * Odoo sends tags as bare ids, which the skip list compared as names only
	 * and so never refused a product. Ids become names through the tag names
	 * held for the request: one Odoo read for a whole run, not one per product.
	 *
	 * @param array $entries Odoo tag field value: ids, [id, name] pairs or names.
	 * @param int   $odoo_id Odoo template id, for the log.
	 * @return string[]
	 */
	private function payload_tag_names( array $entries, $odoo_id ) {
		$names = array();
		$ids   = array();
		foreach ( $entries as $entry ) {
			if ( is_array( $entry ) && isset( $entry[1] ) ) {
				$names[] = (string) $entry[1];
			} elseif ( is_numeric( $entry ) ) {
				$ids[] = (int) $entry;
			} elseif ( is_string( $entry ) ) {
				$names[] = $entry;
			}
		}

		$api = ! empty( $ids ) && function_exists( 'erp7sync_make_api_json2' ) ? erp7sync_make_api_json2() : null;
		if ( ! $api || ! is_callable( array( $api, 'read_product_tag_names' ) ) ) {
			return $names;
		}

		$resolved = $api->read_product_tag_names( $ids );
		if ( is_wp_error( $resolved ) ) {
			// The Odoo search has already left these products out, so a failed
			// read lets the product through rather than stopping an import over
			// a backstop.
			$this->logger->warning(
				sprintf( erp7sync_log_text( 'Product %1$d: could not read Odoo tag names to check the skip list — %2$s' ), (int) $odoo_id, $resolved->get_error_message() ),
				'product-import'
			);
			return $names;
		}

		return array_merge( $names, (array) $resolved );
	}

	/**
	 * Set featured image for a Woo product from Odoo base64 image.
	 *
	 * Expects Odoo to provide `image_1920` on product.template read (base64 string).
	 * Safe no-op if image is missing or upload fails.
	 *
	 * @param int   $product_id          Woo product ID.
	 * @param int   $odoo_id             Odoo product.template ID.
	 * @param array $odoo_product_data   Product data from Odoo.
	 * @param int   $existing_product_id Existing Woo product ID (0 for new).
	 * @param bool  $update_products     Whether updates are allowed.
	 * @return void
	 */
	private function maybe_set_featured_image_from_odoo( $product_id, $odoo_id, $odoo_product_data, $existing_product_id, $update_products ) {
		$image_b64 = function_exists( 'erp7sync_odoo_row_image_base64' ) ? erp7sync_odoo_row_image_base64( $odoo_product_data ) : ( isset( $odoo_product_data['image_1920'] ) ? erp7sync_odoo_binary_base64( $odoo_product_data['image_1920'] ) : '' );
		if ( '' === $image_b64 ) {
			return;
		}

		// If updating is disabled and product already has an image, don't touch it.
		if ( $existing_product_id && ! $update_products && has_post_thumbnail( $product_id ) ) {
			return;
		}

		// The import extras step skips a product whose image it has read at this
		// Odoo write_date, so an image that arrived inline records it too.
		$odoo_write_date = ( isset( $odoo_product_data['write_date'] ) && is_string( $odoo_product_data['write_date'] ) ) ? trim( $odoo_product_data['write_date'] ) : '';
		$hash = md5( $image_b64 );
		// sha1 of the image bytes: the checksum Odoo keeps on the attachment.
		$checksum = sha1( (string) base64_decode( $image_b64 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Odoo image data, hashed only.
		$prev = (string) get_post_meta( $product_id, '_odoo_image_hash', true );
		if ( $prev && hash_equals( $prev, $hash ) ) {
			update_post_meta( $product_id, '_erp7sync_image_checksum', $checksum );
			if ( '' !== $odoo_write_date ) {
				update_post_meta( $product_id, '_erp7sync_image_write_date', $odoo_write_date );
			}
			return;
		}

		$filename  = 'odoo-product-' . ( $odoo_id ? absint( $odoo_id ) : absint( $product_id ) ) . '.jpg';
		$title     = 'Odoo Product ' . ( $odoo_id ? absint( $odoo_id ) : absint( $product_id ) );
		// Noted before the replacement: afterwards the product points at the
		// new file and the old id is unrecoverable.
		$erp7sync_prev_image = absint( get_post_thumbnail_id( $product_id ) );
		$attach_id = erp7sync_sideload_base64_image( $image_b64, $filename, $product_id, $title );
		if ( is_wp_error( $attach_id ) ) {
			return;
		}

		set_post_thumbnail( $product_id, $attach_id );
		update_post_meta( $product_id, '_erp7sync_exported_image_id', (int) $attach_id );
		if ( function_exists( 'erp7sync_delete_replaced_product_image' ) ) {
			erp7sync_delete_replaced_product_image( $product_id, $erp7sync_prev_image, (int) $attach_id );
		}
		update_post_meta( $product_id, '_odoo_image_hash', $hash );
		update_post_meta( $product_id, '_erp7sync_image_checksum', $checksum );
		if ( function_exists( 'erp7sync_product_import_image_field' ) ) {
			update_post_meta( $product_id, '_erp7sync_image_size', erp7sync_product_import_image_field() );
		}
		if ( '' !== $odoo_write_date ) {
			update_post_meta( $product_id, '_erp7sync_image_write_date', $odoo_write_date );
		}
	}

	/**
	 * Queue the Odoo eCommerce description + gallery for this product.
	 *
	 * Runs as its own queue row rather than inline: the eCommerce gallery is
	 * base64 and would otherwise make every import wait on megabytes of image
	 * data. Called from every successful exit of import_from_odoo(), including
	 * the two skip paths, so switching the settings on backfills a catalogue
	 * that has already been imported.
	 *
	 * @param int $product_id WooCommerce product ID.
	 * @param int $odoo_id    Odoo product.template ID.
	 * @return void
	 */
	private function maybe_queue_ecommerce_extras( $product_id, $odoo_id, $odoo_product_data = null ) {
		if ( ! function_exists( 'erp7sync_queue_product_import_extras' ) ) {
			return;
		}

		$product_id = absint( $product_id );
		$odoo_id    = absint( $odoo_id );
		if ( ! $odoo_id && $product_id ) {
			$odoo_id = absint( get_post_meta( $product_id, '_odoo_product_id', true ) );
		}

		if ( ! $product_id || ! $odoo_id ) {
			return;
		}

		// The import data tells the queue whether Odoo has a new image to fetch.
		erp7sync_queue_product_import_extras( $product_id, $odoo_id, $odoo_product_data );
	}

	/**
	 * Import product category from Odoo
	 *
	 * @param int $product_id WooCommerce product ID.
	 * @param int $odoo_category_id Odoo category ID.
	 * @return void
	 */
	/**
	 * Import product category from Odoo (recursively handles parent categories).
	 *
	 * @param int $product_id WooCommerce product ID.
	 * @param int $odoo_category_id Odoo category ID.
	 * @return void
	 */
	/**
	 * Drop WooCommerce's default category once a real one has been assigned.
	 *
	 * WooCommerce puts every product with no category into the default term
	 * ("Uncategorized"). A product is created before its Odoo category is known,
	 * so it lands there first; the category import then APPENDS, which is
	 * deliberate — replacing would wipe categories a shop owner set by hand.
	 * The side effect is that the placeholder stays alongside the real category,
	 * and the product shows up under Uncategorized in the storefront and admin.
	 *
	 * Only removed when a real category was actually assigned, and never when
	 * Odoo's own category genuinely maps to the default term.
	 *
	 * @param int   $product_id Product ID.
	 * @param array $term_ids   Term IDs just assigned.
	 * @return void
	 */
	private function remove_default_category_if_categorised( $product_id, $term_ids ) {
		$default_id = (int) get_option( 'default_product_cat', 0 );
		if ( ! $default_id || empty( $term_ids ) ) {
			return;
		}

		$term_ids = array_map( 'absint', (array) $term_ids );
		if ( in_array( $default_id, $term_ids, true ) ) {
			// Odoo really did map to this term; leave it alone.
			return;
		}

		$current = wp_get_object_terms( $product_id, 'product_cat', array( 'fields' => 'ids' ) );
		if ( is_wp_error( $current ) || ! in_array( $default_id, array_map( 'absint', $current ), true ) ) {
			return;
		}

		wp_remove_object_terms( $product_id, $default_id, 'product_cat' );
		$this->logger->debug(
			sprintf( 'Removed default category from product %d after assigning Odoo categories', $product_id ),
			'product-import'
		);
	}

	/**
	 * Put Odoo's tags on the WooCommerce product.
	 *
	 * Odoo sends a many2many as a list of ids, or — when the read was asked for
	 * details — as [id, name] pairs. Both shapes are accepted, so this works on
	 * the callback path as well as the direct read.
	 *
	 * The field being absent means the import was not asked for tags, or this
	 * Odoo has none: either way the product's existing WooCommerce tags are left
	 * exactly as they are. An empty array is different — it means Odoo has this
	 * product tagged with nothing, and the store should match.
	 *
	 * @param int   $product_id WooCommerce product id.
	 * @param array $odoo_data  The template row from Odoo.
	 * @return void
	 */
	private function import_product_tags( $product_id, $odoo_data ) {
		$extra = function_exists( 'erp7sync_product_extra_tags' ) ? erp7sync_product_extra_tags( 'import' ) : array();
		$sync  = erp7sync_product_tag_sync_enabled( 'import' );

		// Nothing wanted in either sense: leave the product's tags alone.
		if ( ! $sync && empty( $extra ) ) {
			return;
		}

		$field = erp7sync_odoo_product_tag_field();
		$have  = $sync && is_array( $odoo_data ) && array_key_exists( $field, $odoo_data );

		// Only the store's own tags to add, so add them: appending leaves
		// whatever the product already carries exactly where it is.
		if ( ! $have ) {
			if ( ! empty( $extra ) ) {
				$this->apply_product_tags( $product_id, $extra, true );
			}
			return;
		}

		$raw   = $odoo_data[ $field ];
		$names = array();
		$ids   = array();

		foreach ( (array) $raw as $entry ) {
			if ( is_array( $entry ) && isset( $entry[1] ) ) {
				$names[] = (string) $entry[1];
			} elseif ( is_numeric( $entry ) ) {
				$ids[] = (int) $entry;
			} elseif ( is_string( $entry ) && '' !== trim( $entry ) ) {
				$names[] = trim( $entry );
			}
		}

		// Ids on their own need one read to become names.
		if ( ! empty( $ids ) ) {
			$api = function_exists( 'erp7sync_make_api_json2' ) ? erp7sync_make_api_json2() : null;
			if ( $api && is_callable( array( $api, 'read_product_tag_names' ) ) ) {
				$resolved = $api->read_product_tag_names( $ids );
				if ( is_wp_error( $resolved ) ) {
					$this->logger->warning(
						sprintf( erp7sync_log_text( 'Product %1$d: could not read Odoo tag names — %2$s' ), $product_id, $resolved->get_error_message() ),
						'product-import'
					);
					return;
				}
				$names = array_merge( $names, (array) $resolved );
			} else {
				return;
			}
		}

		// Odoo's tags plus the store's own, as one set.
		$this->apply_product_tags( $product_id, array_merge( $names, $extra ), false );
	}

	/**
	 * Put a set of tag names on a product.
	 *
	 * @param int      $product_id WooCommerce product id.
	 * @param string[] $names      Tag names.
	 * @param bool     $append     True adds to what is there; false makes the
	 *                             product's tags exactly this set.
	 * @return void
	 */
	private function apply_product_tags( $product_id, array $names, $append ) {
		// Unique by case, so "Summer" and "summer" do not become two terms.
		$unique = array();
		foreach ( $names as $name ) {
			$name = trim( (string) $name );
			$key  = erp7sync_fm_lower( $name );
			if ( '' !== $name && ! isset( $unique[ $key ] ) ) {
				$unique[ $key ] = $name;
			}
		}
		$unique = array_values( $unique );

		$result = wp_set_object_terms( $product_id, $unique, 'product_tag', (bool) $append );
		if ( is_wp_error( $result ) ) {
			$this->logger->warning(
				sprintf( erp7sync_log_text( 'Product %1$d: could not set tags — %2$s' ), $product_id, $result->get_error_message() ),
				'product-import'
			);
			return;
		}

		$this->logger->info(
			sprintf(
				erp7sync_log_text( 'Product %1$d: %2$s %3$d tag(s) — %4$s' ),
				$product_id,
				$append ? 'added' : 'set to',
				count( $unique ),
				$unique ? implode( ', ', $unique ) : 'none'
			),
			'product-import'
		);
	}

	private function import_product_category( $product_id, $odoo_category_id ) {
		if ( empty( $odoo_category_id ) || $odoo_category_id <= 0 ) {
			$this->logger->warning(
				sprintf( erp7sync_log_text( 'Invalid Odoo category ID %d for product %d' ), $odoo_category_id, $product_id ),
				'product-import'
			);
			return;
		}

		// Get or create category recursively (handles parent categories).
		$term_ids = $this->get_or_create_category_recursive( $odoo_category_id );

		if ( empty( $term_ids ) || ! is_array( $term_ids ) ) {
			$this->logger->warning(
				sprintf( erp7sync_log_text( 'Failed to get/create category %d for product %d' ), $odoo_category_id, $product_id ),
				'product-import'
			);
			return;
		}

		// Assign all categories (parent and child) to product.
		$assign_result = wp_set_object_terms( $product_id, $term_ids, 'product_cat', false );
		if ( is_wp_error( $assign_result ) ) {
			$this->logger->error(
				sprintf( erp7sync_log_text( 'Failed to assign categories to product %d: %s' ), $product_id, $assign_result->get_error_message() ),
				'product-import'
			);
			return;
		}

		update_post_meta( $product_id, '_odoo_category_id', $odoo_category_id );
		$this->logger->info(
			sprintf( erp7sync_log_text( 'Assigned categories %s to product %d' ), implode( ', ', $term_ids ), $product_id ),
			'product-import'
		);
	}

	/**
	 * Which terms of one category chain the product goes in.
	 *
	 * Every level of the path is still created, so the tree in WooCommerce
	 * keeps its shape. "Only the Selected Categories" then puts the product in
	 * the last one alone, as it is in Odoo, rather than in each parent above it
	 * as well. Parents this import assigned before are taken back like any
	 * other category it no longer sends.
	 *
	 * @param int[] $chain Term ids, outermost first.
	 * @return int[]
	 */
	private function categories_to_assign( array $chain ) {
		if ( 'yes' === erp7sync_get_setting( 'product_import_selected_categories_only', 'no' ) ) {
			return array_slice( $chain, -1 );
		}
		return $chain;
	}

	/**
	 * Build one category's chain in WooCommerce and return its term ids.
	 *
	 * Odoo names a category by its whole path - "Furniture / Office" - and that
	 * path is the only thing that says where it belongs, so every level is
	 * created or matched in order, each under the one before it. Only the leaf
	 * carries the Odoo id: the parents are Odoo categories too, but this payload
	 * does not name their ids, and a wrong id is worse than none.
	 *
	 * @param array $category_details One {id, name, parent_id, complete_name}.
	 * @return int[] Term ids, outermost first. Empty when the details are unusable.
	 */
	private function import_category_chain( $category_details ) {
		if ( empty( $category_details ) || ! is_array( $category_details ) ) {
			return array();
		}

		$odoo_category_id = isset( $category_details['id'] ) ? absint( $category_details['id'] ) : 0;
		$category_name = isset( $category_details['name'] ) ? sanitize_text_field( (string) $category_details['name'] ) : '';
		$complete_name = isset( $category_details['complete_name'] ) ? sanitize_text_field( (string) $category_details['complete_name'] ) : $category_name;

		// The Odoo model this category came out of, when the connector says so.
		// Older connectors send no model and could only ever read ordinary
		// product categories, so their silence means product.category.
		$erp7sync_model = isset( $category_details['model'] ) ? sanitize_text_field( (string) $category_details['model'] ) : '';

		if ( $odoo_category_id <= 0 || '' === $category_name ) {
			return array();
		}

		$names_chain = preg_split( '/\s*\/\s*/', $complete_name );
		$names_chain = array_values( array_filter( array_map( 'trim', $names_chain ) ) );

		if ( empty( $names_chain ) ) {
			$names_chain = array( $category_name );
		}

		$term_ids = array();
		$parent_term_id = 0;

		foreach ( $names_chain as $index => $name ) {
			$name = sanitize_text_field( $name );
			if ( empty( $name ) ) {
				continue;
			}

			// Only the last item is the category this payload is about.
			$current_odoo_id = ( $index === count( $names_chain ) - 1 ) ? $odoo_category_id : 0;

			$term_id = $this->get_or_create_wc_category(
				$current_odoo_id,
				$name,
				implode( ' / ', array_slice( $names_chain, 0, $index + 1 ) ),
				$parent_term_id,
				$erp7sync_model
			);

			if ( $term_id ) {
				$term_ids[] = (int) $term_id;
				$parent_term_id = (int) $term_id;
			}
		}

		return $term_ids;
	}

	/**
	 * Import product categories using callback payload details.
	 *
	 * Expected shape:
	 * categ_id_details: {
	 *   id: 5,
	 *   name: "Office",
	 *   parent_id: [4, "Furniture"],
	 *   complete_name: "Furniture / Office"
	 * }
	 *
	 * An Odoo product belongs to one category. A store whose products belong to
	 * several names the Odoo field holding the rest, and they arrive the same
	 * way in $extra_details - every one of them placed in its own chain, so a
	 * product in "Mujer / Chalecos" and "Rebajas" ends up in both, each under
	 * the right parent.
	 *
	 * @param int   $product_id WooCommerce product ID.
	 * @param array $category_details Main category details from callback payload.
	 * @param array $extra_details    The product's other categories, same shape.
	 * @param bool  $extra_known      Whether the payload could say anything about
	 *                                the extra categories at all. False when this
	 *                                store asked for them and the connector sent
	 *                                none — an older connector, or an Odoo that
	 *                                does not have the field. Then nothing is
	 *                                removed, because "not told" is not "none".
	 * @return void
	 */
	private function import_product_category_from_details($product_id, $category_details, $extra_details = array(), $extra_known = true)
	{
		if (empty($category_details) || !is_array($category_details)) {
			return;
		}

		$odoo_category_id = isset($category_details['id']) ? absint($category_details['id']) : 0;
		$category_name = isset($category_details['name']) ? sanitize_text_field((string) $category_details['name']) : '';

		if ($odoo_category_id <= 0 || '' === $category_name) {
			$this->logger->warning(
				sprintf(erp7sync_log_text( 'Invalid category_details for product %d: %s' ), $product_id, wp_json_encode($category_details)),
				'product-import'
			);
			return;
		}

		// The main category first, so when two of them share a parent the parent
		// is created under the main one's path rather than an extra's.
		$term_ids = $this->categories_to_assign( $this->import_category_chain( $category_details ) );

		$erp7sync_paths = array( isset( $category_details['complete_name'] ) ? (string) $category_details['complete_name'] : $category_name );

		if ( is_array( $extra_details ) ) {
			foreach ( $extra_details as $erp7sync_extra ) {
				$erp7sync_chain = $this->import_category_chain( $erp7sync_extra );
				if ( empty( $erp7sync_chain ) ) {
					continue;
				}
				$term_ids = array_merge( $term_ids, $this->categories_to_assign( $erp7sync_chain ) );
				$erp7sync_paths[] = isset( $erp7sync_extra['complete_name'] )
					? (string) $erp7sync_extra['complete_name']
					: (string) ( $erp7sync_extra['name'] ?? '' );
			}
		}

		// A shared parent appears in more than one chain; it is one term.
		$term_ids = array_values( array_unique( array_map( 'absint', $term_ids ) ) );

		if (empty($term_ids)) {
			return;
		}

		// Appended, so a category the shop added by hand is never wiped by a
		// sync — but then nothing could ever be removed either, and a category
		// this import got wrong stayed on the product for good. The reporter was
		// correcting the same seven products after every sync.
		//
		// So the chain this import assigns is recorded, and the next one takes
		// back only what it put there and no longer sends. A category added in
		// WooCommerce is untouched because it was never in this list.
		$previous = get_post_meta($product_id, '_erp7sync_assigned_cats', true);
		$previous = is_array($previous) ? array_values(array_filter(array_map('absint', $previous))) : array();

		$assign_result = wp_set_object_terms($product_id, $term_ids, 'product_cat', true);

		if (is_wp_error($assign_result)) {
			$this->logger->error(
				sprintf(erp7sync_log_text( 'Failed assigning categories to product %d: %s' ), $product_id, $assign_result->get_error_message()),
				'product-import'
			);
			return;
		}

		// Removal is only safe when this import knows what the product's
		// categories ARE. A store that named an extra category field and got
		// nothing back was not told the product has none; it was not told
		// anything. Stripping on that would undo last run's work every time the
		// connector was older than the plugin or the field name had a typo.
		$stale = $extra_known ? array_values(array_diff($previous, $term_ids)) : array();
		if ( ! $extra_known ) {
			// Keep what was assigned before, so the next run that CAN read the
			// field still knows which terms are this import's to take back.
			$term_ids = array_values( array_unique( array_merge( $term_ids, $previous ) ) );
		}
		if (!empty($stale)) {
			wp_remove_object_terms($product_id, $stale, 'product_cat');
			$this->logger->info(
				sprintf(
					count( $stale ) > 1
						? erp7sync_log_text( 'Removed categories this import had assigned and no longer sends from product %1$d: %2$s' )
						: erp7sync_log_text( 'Removed a category this import had assigned and no longer sends from product %1$d: %2$s' ),
					$product_id,
					implode(', ', $stale)
				),
				'product-import'
			);
		}

		update_post_meta($product_id, '_erp7sync_assigned_cats', $term_ids);

		$this->remove_default_category_if_categorised($product_id, $term_ids);

		// Still the MAIN category, whatever else the product is in. Everything
		// downstream reads this as "the Odoo category of this product" —
		// category exclusion among them — so its meaning must not change.
		update_post_meta($product_id, '_odoo_category_id', $odoo_category_id);

		$this->logger->info(
			sprintf(
				count( $erp7sync_paths ) > 1
					? erp7sync_log_text( 'Assigned category chains "%1$s" to product %2$d' )
					: erp7sync_log_text( 'Assigned category chain "%1$s" to product %2$d' ),
				implode( '", "', array_map( 'sanitize_text_field', $erp7sync_paths ) ),
				$product_id
			),
			'product-import'
		);
	}

	/**
	 * Get or create category recursively, handling parent categories.
	 *
	 * @param int $odoo_category_id Odoo category ID.
	 * @return array Array of WooCommerce term IDs (parent first, then child).
	 */
	private function get_or_create_category_recursive( $odoo_category_id ) {
		$api = new ERP7Sync_API();
		$categories = $api->search_read(
			'product.category',
			array( array( 'id', '=', $odoo_category_id ) ),
			array( 'id', 'name', 'complete_name', 'parent_id' ),
			1
		);

		if ( is_wp_error( $categories ) || empty( $categories ) || ! is_array( $categories ) ) {
			return array();
		}

		$odoo_category = $categories[0];
		$category_name = isset( $odoo_category['name'] ) ? sanitize_text_field( $odoo_category['name'] ) : '';
		$complete_name = isset( $odoo_category['complete_name'] ) ? sanitize_text_field( $odoo_category['complete_name'] ) : $category_name;
		$parent_id = isset( $odoo_category['parent_id'] ) ? ( is_array( $odoo_category['parent_id'] ) ? absint( $odoo_category['parent_id'][0] ) : absint( $odoo_category['parent_id'] ) ) : 0;

		if ( empty( $category_name ) ) {
			return array();
		}

		$term_ids = array();

		// If category has a parent, recursively get/create parent first.
		if ( $parent_id > 0 ) {
			$parent_term_ids = $this->get_or_create_category_recursive( $parent_id );
			if ( ! empty( $parent_term_ids ) ) {
				$term_ids = array_merge( $term_ids, $parent_term_ids );
			}
		}

		// Get or create the current category.
		$term_id = $this->get_or_create_wc_category( $odoo_category_id, $category_name, $complete_name, $parent_id > 0 ? end( $term_ids ) : 0 );

		if ( $term_id ) {
			$term_ids[] = $term_id;
		}

		return $term_ids;
	}

	/**
	 * Get or create a WooCommerce category.
	 *
	 * @param int    $odoo_category_id Odoo category ID.
	 * @param string $category_name Category name.
	 * @param string $complete_name Complete category name (with parent path).
	 * @param int    $parent_term_id Parent WooCommerce term ID.
	 * @return int|false WooCommerce term ID or false on failure.
	 */
	private function get_or_create_wc_category($odoo_category_id, $category_name, $complete_name, $parent_term_id = 0, $odoo_model = '')
	{
		global $wpdb;

		// Which Odoo model the id belongs to. An id identifies a category only
		// together with its model: with the eCommerce app installed, website
		// category 5 ("Activewear") and ordinary category 5 ("Deliveries") are
		// different records that share a number, and matching on the number
		// alone filed products under whichever one this store met first.
		//
		// A category recorded before this was stored knows no model, and every
		// category this plugin could import then came from product.category, so
		// that is what a missing marker means. Nothing has to be migrated.
		$erp7sync_model = '' !== (string) $odoo_model ? (string) $odoo_model : 'product.category';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Category lookup by Odoo ID term meta.

		// 1. Match by Odoo ID.
		//
		// This lookup is not scoped to the parent, and nothing keeps
		// _odoo_category_id one-to-one, so more than one term can carry the
		// same id. It used to take whichever row MySQL returned first — the
		// oldest termmeta row — and then re-parent it.
		//
		// Reported by a store running 2.2.5 and still on 2.3.2: products in
		// "Mujer / Chalecos" came out of every sync with "Calzado" attached as
		// well, and products in "Hombre / Cortavientos" with "Camisetas". Same
		// seven products, same wrong pairing, every run — because the row order
		// never changes. In each case the wrong term was a SIBLING of the right
		// one that happened to be older.
		//
		// The position in the chain is the thing that disambiguates, so it is
		// used: a candidate sitting under the parent we are building under is
		// the one meant. A single candidate in the wrong place is still moved,
		// because that is the repair this branch exists for. Several candidates
		// and none of them under the expected parent is genuine ambiguity: say
		// so and let the name-and-parent match below decide.
		if ($odoo_category_id > 0) {
			$candidate_ids = $wpdb->get_col($wpdb->prepare(
				"SELECT term_id FROM $wpdb->termmeta WHERE meta_key = '_odoo_category_id' AND meta_value = %s",
				$odoo_category_id
			));

			$candidates = array();
			foreach ($candidate_ids as $tid) {
				$term = get_term($tid, 'product_cat');
				if ($term && !is_wp_error($term)) {
					// A WPML or Polylang translation is not the category itself.
					if (function_exists('erp7sync_ml_term_is_translation') && erp7sync_ml_term_is_translation((int) $tid)) {
						continue;
					}
					// Same number, other model: not this category at all.
					$erp7sync_term_model = (string) get_term_meta((int) $tid, '_erp7sync_category_model', true);
					if ('' === $erp7sync_term_model) {
						$erp7sync_term_model = 'product.category';
					}
					if ($erp7sync_term_model !== $erp7sync_model) {
						continue;
					}
					$candidates[] = $term;
				}
			}

			$name_matches = static function ($term) use ($category_name) {
				return 0 === strcasecmp(trim((string) $term->name), trim((string) $category_name));
			};

			// Name AND position: the only pair that identifies one category when
			// the id does not. Both of the reporter's siblings sat under the
			// expected parent, so the parent alone settled nothing.
			foreach ($candidates as $term) {
				if ($name_matches($term) && (int) $term->parent === (int) $parent_term_id) {
					return (int) $term->term_id;
				}
			}

			// Right name, wrong place: one category, filed somewhere else. Move
			// it, which is the repair this branch was written for.
			foreach ($candidates as $term) {
				if ($name_matches($term)) {
					if ($parent_term_id > 0 && (int) $term->parent !== (int) $parent_term_id) {
						wp_update_term($term->term_id, 'product_cat', [
							'parent' => $parent_term_id,
						]);
					}
					return (int) $term->term_id;
				}
			}

			// One candidate under a different name is a category renamed in
			// Odoo — still the same record, so it is kept and moved if needed.
			if (1 === count($candidates)) {
				$term = $candidates[0];
				if ($parent_term_id > 0 && (int) $term->parent !== (int) $parent_term_id) {
					wp_update_term($term->term_id, 'product_cat', [
						'parent' => $parent_term_id,
					]);
				}
				return (int) $term->term_id;
			}

			if (count($candidates) > 1) {
				$this->logger->warning(
					sprintf(
						erp7sync_log_text( 'Category mapping is ambiguous: Odoo category %1$d is recorded against %2$d WooCommerce categories (%3$s). Matching "%4$s" by name under its parent instead. Run the category mapping repair to make this one-to-one.' ),
						$odoo_category_id,
						count($candidates),
						implode(', ', array_map(static function ($t) {
							return sprintf('%s (%d)', $t->name, $t->term_id);
						}, $candidates)),
						$category_name
					),
					'product-import'
				);
			}
		}

		// phpcs:enable

		// 🔥 2. STRICT match by name + parent (NO loose matching)
		$terms = get_terms([
			'taxonomy' => 'product_cat',
			'hide_empty' => false,
			'parent' => $parent_term_id,
			// Every language: Polylang would otherwise hold the list to the
			// language of the page that started the import.
			'lang' => '',
		]);

		if (!is_wp_error($terms) && !empty($terms)) {
			foreach ($terms as $term) {
				// A translation in another language is not the category, however
				// alike the names: Odoo's category names often are not translated.
				if (function_exists('erp7sync_ml_term_is_translation') && erp7sync_ml_term_is_translation((int) $term->term_id)) {
					continue;
				}
				// Case-insensitive EXACT match
				if (strcasecmp(trim($term->name), trim($category_name)) === 0) {

					$term_id = (int) $term->term_id;

					// A term already spoken for by another Odoo model is not
					// this category, however alike the names are. Taking it
					// would overwrite the id that other model recorded and
					// leave both categories pointing at one term.
					//
					// Only when this payload has an id of its own to record.
					// The parents in a chain carry no id, and a parent is
					// shared by whichever trees pass through it — skipping one
					// would try to create a second term of the same name under
					// the same parent, which WooCommerce refuses.
					if ($odoo_category_id > 0) {
						$erp7sync_held_model = (string) get_term_meta($term_id, '_erp7sync_category_model', true);
						$erp7sync_held_id    = (int) get_term_meta($term_id, '_odoo_category_id', true);
						if ('' === $erp7sync_held_model && $erp7sync_held_id > 0) {
							$erp7sync_held_model = 'product.category';
						}
						if ('' !== $erp7sync_held_model && $erp7sync_held_model !== $erp7sync_model) {
							continue;
						}
					}

					// Attach Odoo ID if missing
					if ($odoo_category_id > 0) {
						update_term_meta($term_id, '_odoo_category_id', $odoo_category_id);
						update_term_meta($term_id, '_erp7sync_category_model', $erp7sync_model);
					}

					return $term_id;
				}
			}
		}

		// 🔥 3. CREATE new category (safe)
		$slug = sanitize_title($category_name);

		$term_data = wp_insert_term(
			$category_name,
			'product_cat',
			[
				'description' => $complete_name,
				'parent' => $parent_term_id,
				'slug' => $slug,
			]
		);

		if (is_wp_error($term_data)) {
			// Two Odoo categories of the same name in the same place - one
			// ordinary, one from the website tree - cannot both be a term here,
			// because WooCommerce allows one name per parent. The product still
			// belongs in that category, so the existing term is used rather
			// than the product losing it; its Odoo id and model are left alone,
			// so the category that recorded them keeps them.
			$erp7sync_clash = $term_data->get_error_data('term_exists');
			if ($erp7sync_clash) {
				$this->logger->info(
					sprintf(
						erp7sync_log_text( 'Category "%1$s" already exists here under another Odoo category; the product is filed under the existing one (term %2$d).' ),
						$category_name,
						(int) $erp7sync_clash
					),
					'product-import'
				);
				return (int) $erp7sync_clash;
			}

			$this->logger->error(
				sprintf(erp7sync_log_text( 'Failed creating category "%s": %s' ), $category_name, $term_data->get_error_message()),
				'product-import'
			);
			return false;
		}

		$term_id = (int) $term_data['term_id'];

		// Save Odoo ID, and the model it belongs to, so the next import can tell
		// this category from another model's category of the same number.
		if ($odoo_category_id > 0) {
			update_term_meta($term_id, '_odoo_category_id', $odoo_category_id);
			update_term_meta($term_id, '_erp7sync_category_model', $erp7sync_model);
		}

		$this->logger->info(
			sprintf(erp7sync_log_text( 'Created category "%s" (ID: %d)' ), $category_name, $term_id),
			'product-import'
		);

		return $term_id;
	}

	private function find_or_create_attribute_term( $taxonomy, $term_name, $odoo_value_id = 0 ) {
		static $term_cache = array(
			'odoo' => array(),
			'name' => array(),
		);

		$term_name = is_string( $term_name ) ? trim( wp_strip_all_tags( $term_name ) ) : '';
		$odoo_value_id = absint( $odoo_value_id );

		if ( empty( $taxonomy ) || '' === $term_name ) {
			return false;
		}

		$cache_key = strtolower( $taxonomy . '|' . $term_name );
		if ( isset( $term_cache['name'][ $cache_key ] ) ) {
			return $term_cache['name'][ $cache_key ];
		}

		if ( $odoo_value_id ) {
			if ( isset( $term_cache['odoo'][ $taxonomy ][ $odoo_value_id ] ) ) {
				return $term_cache['odoo'][ $taxonomy ][ $odoo_value_id ];
			}

			$terms = get_terms(
				array(
					'taxonomy' => $taxonomy,
					'hide_empty' => false,
					'number' => 1,
					'meta_query' => array(
						array(
							'key' => '_odoo_attribute_value_id',
							'value' => (string) $odoo_value_id,
							'compare' => '=',
						),
					),
				)
			);

			if ( ! is_wp_error( $terms ) && ! empty( $terms ) ) {
				return $terms[0];
			}
		}

		$term = term_exists( $term_name, $taxonomy );
		if ( ! $term ) {
			$term_slug = sanitize_title( $term_name );
			if ( $term_slug ) {
				$term = term_exists( $term_slug, $taxonomy );
				if ( ! $term ) {
					$term = get_term_by( 'slug', $term_slug, $taxonomy );
				}
			}
		}

		if ( ! $term ) {
			$term_args = array();
			$term_slug = sanitize_title( $term_name );
			if ( $term_slug ) {
				$term_args['slug'] = $term_slug;
			}
			$term = wp_insert_term( $term_name, $taxonomy, $term_args );
		}

		if ( is_wp_error( $term ) ) {
			if ( 'term_exists' === $term->get_error_code() ) {
				$existing_term_id = (int) $term->get_error_data();
				if ( $existing_term_id > 0 ) {
					$term = get_term_by( 'id', $existing_term_id, $taxonomy );
				} else {
					$term_slug = sanitize_title( $term_name );
					$term = $term_slug ? get_term_by( 'slug', $term_slug, $taxonomy ) : false;
				}
			}
		}

		if ( is_wp_error( $term ) ) {
			return $term;
		}

		$term_obj = null;
		if ( is_object( $term ) && isset( $term->term_id ) ) {
			$term_obj = $term;
		} else {
			$term_id = 0;
			if ( is_array( $term ) && isset( $term['term_id'] ) ) {
				$term_id = (int) $term['term_id'];
			} elseif ( is_numeric( $term ) ) {
				$term_id = (int) $term;
			}

			if ( $term_id > 0 ) {
				$term_obj = get_term_by( 'id', $term_id, $taxonomy );
			}
		}

		if ( $term_obj && ! is_wp_error( $term_obj ) && $odoo_value_id ) {
			update_term_meta( $term_obj->term_id, '_odoo_attribute_value_id', $odoo_value_id );
		}

		if ( $term_obj && ! is_wp_error( $term_obj ) ) {
			$term_cache['name'][ $cache_key ] = $term_obj;
			if ( $odoo_value_id ) {
				$term_cache['odoo'][ $taxonomy ][ $odoo_value_id ] = $term_obj;
			}
		}

		return $term_obj ?: false;
	}

	/**
	 * Set product attributes for simple products
	 *
	 * @param int    $product_id   Product ID.
	 * @param array  $product_data Main product data from Odoo.
	 * @param string $attributes_as 'local' = product-only attributes; 'global' = create WC taxonomies.
	 * @return void
	 */
	private function set_product_attributes( $product_id, $product_data, $attributes_as = 'local' ) {
		if ( empty( $product_data ) || ! is_array( $product_data ) ) {
			return;
		}

		$attribute_line_values = isset( $product_data['attribute_line_values'] ) ? $product_data['attribute_line_values'] : array();
		$attr_value_map = array();
		foreach ( $attribute_line_values as $attr_val ) {
			if ( isset( $attr_val['id'] ) && isset( $attr_val['name'] ) ) {
				$attr_value_map[ $attr_val['id'] ] = array(
					'name' => $attr_val['name'],
					'attribute_id' => isset( $attr_val['attribute_id'] ) ? ( is_array( $attr_val['attribute_id'] ) ? absint( $attr_val['attribute_id'][0] ) : absint( $attr_val['attribute_id'] ) ) : 0,
					'slug' => sanitize_title( $attr_val['name'] ),
				);
			}
		}

		$attribute_lines = isset( $product_data['attribute_line_ids'] ) ? $product_data['attribute_line_ids'] : array();
		if ( empty( $attribute_lines ) ) {
			return;
		}

		$attributes = array();
		$position = 0;

		if ( $attributes_as === 'local' ) {
			// Local: attribute and value on product only (no global taxonomies).
			foreach ( $attribute_lines as $attr_line ) {
				if ( ! isset( $attr_line['attribute_id'] ) || ! isset( $attr_line['value_ids'] ) ) {
					continue;
				}
				$attr_name = is_array( $attr_line['attribute_id'] ) ? $attr_line['attribute_id'][1] : '';
				if ( empty( $attr_name ) ) {
					continue;
				}
				$value_ids = is_array( $attr_line['value_ids'] ) ? $attr_line['value_ids'] : array();
				$option_names = array();
				foreach ( $value_ids as $val_id ) {
					if ( isset( $attr_value_map[ $val_id ] ) ) {
						$option_names[] = $attr_value_map[ $val_id ]['name'];
					}
				}
				if ( empty( $option_names ) ) {
					continue;
				}
				$attribute_obj = new WC_Product_Attribute();
				$attribute_obj->set_id( 0 );
				$attribute_obj->set_name( $attr_name );
				$attribute_obj->set_options( $option_names );
				$attribute_obj->set_position( $position );
				$attribute_obj->set_visible( true );
				$attribute_obj->set_variation( false );
				$attributes[ $attr_name ] = $attribute_obj;
				$position++;
			}
		} else {
			// Global: create attribute taxonomies and terms in WC.
			foreach ( $attribute_lines as $attr_line ) {
				if ( ! isset( $attr_line['attribute_id'] ) || ! isset( $attr_line['value_ids'] ) ) {
					continue;
				}
				$attr_id = is_array( $attr_line['attribute_id'] ) ? $attr_line['attribute_id'][0] : $attr_line['attribute_id'];
				$attr_name = is_array( $attr_line['attribute_id'] ) ? $attr_line['attribute_id'][1] : '';
				if ( empty( $attr_name ) ) {
					continue;
				}
				$value_ids = is_array( $attr_line['value_ids'] ) ? $attr_line['value_ids'] : array();
				$option_map = array();
				foreach ( $value_ids as $val_id ) {
					if ( isset( $attr_value_map[ $val_id ] ) ) {
						$option_map[ $val_id ] = $attr_value_map[ $val_id ]['name'];
					}
				}
				if ( empty( $option_map ) ) {
					continue;
				}
				$taxonomy = wc_attribute_taxonomy_name( sanitize_title( $attr_name ) );
				if ( ! taxonomy_exists( $taxonomy ) ) {
					$attribute_id = wc_create_attribute(
						array(
							'name' => $attr_name,
							'slug' => sanitize_title( $attr_name ),
							'type' => 'select',
							'order_by' => 'menu_order',
							'has_archives' => false,
						)
					);
					if ( is_wp_error( $attribute_id ) ) {
						continue;
					}
					register_taxonomy(
						$taxonomy,
						array( 'product' ),
						array(
							'labels' => array( 'name' => $attr_name ),
							'hierarchical' => false,
							'show_ui' => false,
							'query_var' => true,
							'rewrite' => false,
						)
					);
				}
				$term_ids = array();
				foreach ( $option_map as $val_id => $option ) {
					$term_obj = $this->find_or_create_attribute_term( $taxonomy, $option, $val_id );
					if ( is_wp_error( $term_obj ) || ! $term_obj ) {
						continue;
					}
					$term_ids[] = (int) $term_obj->term_id;
				}
				$term_ids = array_values( array_unique( $term_ids ) );
				if ( ! empty( $term_ids ) ) {
					$attribute_obj = new WC_Product_Attribute();
					$attribute_obj->set_id( wc_attribute_taxonomy_id_by_name( $attr_name ) );
					$attribute_obj->set_name( $taxonomy );
					$attribute_obj->set_options( $term_ids );
					$attribute_obj->set_position( $position );
					$attribute_obj->set_visible( true );
					$attribute_obj->set_variation( false );
					$attributes[ $taxonomy ] = $attribute_obj;
					$position++;
				}
			}
		}

		if ( ! empty( $attributes ) ) {
			$product = wc_get_product( $product_id );
			if ( $product ) {
				$product->set_attributes( $attributes );
				$product->save();
				$this->logger->info(
					sprintf( erp7sync_log_text( 'Set %d attributes on product %d (%s)' ), count( $attributes ), $product_id, $attributes_as ),
					'product-import'
				);
			}
		}
	}

	/**
	 * Create product variations for variable product
	 *
	 * @param int   $product_id Parent product ID.
	 * @param array $variations Variations data from Odoo.
	 * @param array $product_data Main product data.
	 * @param bool  $update_stocks Whether to update stocks.
	 * @param bool  $update_price Whether to update prices.
	 * @return void
	 */
	/**
	 * Create product variations from Odoo data.
	 *
	 * @param int    $product_id    Product ID.
	 * @param array  $variations    Variations data.
	 * @param array  $product_data  Product data.
	 * @param bool   $update_stocks Whether to update stocks.
	 * @param bool   $update_price  Whether to update prices.
	 * @param string $attributes_as 'local' = product-only attributes; 'global' = create WC taxonomies.
	 * @return int Number of variants created/updated.
	 */
	/**
	 * Is this SKU one that a variant under the template carries?
	 *
	 * Odoo relates a one-variant template's default_code to that variant, so
	 * the template and its variant report the same reference. That is the
	 * reference the variation has to be created with, and WooCommerce allows it
	 * in one place only — so the answer here decides whether the parent may
	 * have it.
	 *
	 * @param string $sku        The SKU Odoo reports for the template.
	 * @param array  $variations Variant rows from the payload.
	 * @param string $sku_field  Which Odoo field the store maps to the SKU.
	 * @return bool
	 */
	private function sku_belongs_to_a_variant( $sku, $variations, $sku_field ) {
		$sku = trim( (string) $sku );
		if ( '' === $sku || empty( $variations ) || ! is_array( $variations ) ) {
			return false;
		}

		foreach ( $variations as $erp7sync_variant ) {
			if ( ! is_array( $erp7sync_variant ) ) {
				continue;
			}
			// `sku` as well as the mapped field: the connector has sent variants
			// under either name, and the variation creation reads the mapped
			// field with the same fallback.
			$erp7sync_candidate = isset( $erp7sync_variant[ $sku_field ] ) ? (string) $erp7sync_variant[ $sku_field ] : '';
			if ( '' === trim( $erp7sync_candidate ) && isset( $erp7sync_variant['sku'] ) ) {
				$erp7sync_candidate = (string) $erp7sync_variant['sku'];
			}
			if ( trim( $erp7sync_candidate ) === $sku ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Does any of these Odoo variants carry an attribute value?
	 *
	 * Both import paths send a variant's values as
	 * product_template_attribute_value_ids, and the connector also resolves
	 * them into `attributes`. Either one is enough.
	 *
	 * A payload that sends none of these fields cannot say, so it answers yes
	 * and the product is treated as it always was: only variants that were
	 * read and came back without values make a simple product.
	 *
	 * @param array $variations Variant rows from the payload.
	 * @return bool
	 */
	private function variants_carry_attribute_values( $variations ) {
		$erp7sync_asked = false;
		foreach ( (array) $variations as $erp7sync_variant ) {
			if ( ! is_array( $erp7sync_variant ) ) {
				continue;
			}
			foreach ( array( 'attributes', 'product_template_attribute_value_ids', 'product_template_variant_value_ids' ) as $erp7sync_key ) {
				if ( ! array_key_exists( $erp7sync_key, $erp7sync_variant ) ) {
					continue;
				}
				$erp7sync_asked = true;
				if ( ! empty( $erp7sync_variant[ $erp7sync_key ] ) && is_array( $erp7sync_variant[ $erp7sync_key ] ) ) {
					return true;
				}
			}
		}
		return ! $erp7sync_asked;
	}

	private function create_product_variations($product_id, $variations, $product_data, $update_stocks = true, $update_price = true, $attributes_as = 'global', $include_other_data = true ) {
		if ( empty( $variations ) || ! is_array( $variations ) ) {
			return 0;
		}

		// Get SKU mapping setting (default_code or barcode).
		$sku_mapping = erp7sync_get_setting( 'sku_mapping', 'default_code' );
		$sku_field = ( 'barcode' === $sku_mapping ) ? 'barcode' : 'default_code';

		// Fallback: Node.js middleware may not provide structured `attribute_line_values` /
		// `attribute_line_ids` for the parent. In that case, derive them from
		// variants[*].attributes (color/legs/etc) so WC can set variation attributes.
		$attribute_line_values_is_valid = isset( $product_data['attribute_line_values'] ) && is_array( $product_data['attribute_line_values'] ) && ! empty( $product_data['attribute_line_values'] );
		$attribute_line_ids = isset( $product_data['attribute_line_ids'] ) ? $product_data['attribute_line_ids'] : array();
		$attribute_line_ids_is_structured = false;
		if ( is_array( $attribute_line_ids ) && ! empty( $attribute_line_ids ) ) {
			$first = $attribute_line_ids[0];
			$attribute_line_ids_is_structured = is_array( $first ) && isset( $first['attribute_id'] ) && isset( $first['value_ids'] );
		}

		if ( ! $attribute_line_values_is_valid || ! $attribute_line_ids_is_structured ) {
			$fallback_attrs = array(); // odoo attribute id => ['name'=>..., 'values'=>[value_id => value_name]]
			foreach ( $variations as $variation_data ) {
				if ( empty( $variation_data['attributes'] ) || ! is_array( $variation_data['attributes'] ) ) {
					continue;
				}
				foreach ( $variation_data['attributes'] as $odoo_attr ) {
					$attr_id = isset( $odoo_attr['id'] ) ? absint( $odoo_attr['id'] ) : 0;
					$attr_name = isset( $odoo_attr['name'] ) ? sanitize_text_field( (string) $odoo_attr['name'] ) : '';
					if ( $attr_id <= 0 || '' === $attr_name ) {
						continue;
					}
					if ( empty( $odoo_attr['values'] ) || ! is_array( $odoo_attr['values'] ) ) {
						continue;
					}
					foreach ( $odoo_attr['values'] as $odoo_val ) {
						$val_id = isset( $odoo_val['id'] ) ? absint( $odoo_val['id'] ) : 0;
						$val_name = isset( $odoo_val['name'] ) ? sanitize_text_field( (string) $odoo_val['name'] ) : '';
						if ( $val_id <= 0 || '' === $val_name ) {
							continue;
						}
						if ( ! isset( $fallback_attrs[ $attr_id ] ) ) {
							$fallback_attrs[ $attr_id ] = array(
								'name' => $attr_name,
								'values' => array(),
							);
						}
						$fallback_attrs[ $attr_id ]['name'] = $attr_name;
						$fallback_attrs[ $attr_id ]['values'][ $val_id ] = $val_name;
					}
				}
			}

			if ( ! empty( $fallback_attrs ) ) {
				$fallback_attribute_line_values = array(); // product.attribute.value records
				$fallback_attribute_line_ids = array(); // parent attribute lines: attribute_id + value_ids

				foreach ( $fallback_attrs as $attr_id => $info ) {
					$value_ids = array_keys( $info['values'] );
					$fallback_attribute_line_ids[] = array(
						'attribute_id' => array( $attr_id, $info['name'] ),
						'value_ids' => array_values( $value_ids ),
					);

					foreach ( $info['values'] as $val_id => $val_name ) {
						$fallback_attribute_line_values[] = array(
							'id' => (int) $val_id,
							'name' => $val_name,
							'attribute_id' => (int) $attr_id,
						);
					}
				}

				$product_data['attribute_line_values'] = $fallback_attribute_line_values;
				$product_data['attribute_line_ids']    = $fallback_attribute_line_ids;
			}
		}

		// Get attribute line values from product data.
		// Note: attribute_line_values contains product.attribute.value records.
		$attribute_line_values = isset( $product_data['attribute_line_values'] ) ? $product_data['attribute_line_values'] : array();
		$attr_value_map = array(); // product.attribute.value id => ['name' => ..., 'attribute_id' => int, 'slug' => ''].
		foreach ( $attribute_line_values as $attr_val ) {
			if ( isset( $attr_val['id'] ) && isset( $attr_val['name'] ) ) {
				$attr_value_map[ $attr_val['id'] ] = array(
					'name' => $attr_val['name'],
					'attribute_id' => isset( $attr_val['attribute_id'] ) ? ( is_array( $attr_val['attribute_id'] ) ? absint( $attr_val['attribute_id'][0] ) : absint( $attr_val['attribute_id'] ) ) : 0,
					'slug' => sanitize_title( $attr_val['name'] ),
				);
			}
		}

		// CRITICAL: Variations use product.template.attribute.value IDs, not product.attribute.value IDs!
		// We need to fetch product.template.attribute.value records to map variation attribute values.
		$template_value_ids = array();
		foreach ( $variations as $variation_data ) {
			if ( isset( $variation_data['product_template_attribute_value_ids'] ) && is_array( $variation_data['product_template_attribute_value_ids'] ) ) {
				$template_value_ids = array_merge( $template_value_ids, $variation_data['product_template_attribute_value_ids'] );
			}
		}
		// array_values(): array_unique() and array_filter() both PRESERVE keys, so
		// this list came out with gaps (0,1,3,4,8...). wp_json_encode() writes a
		// gapped PHP array as a JSON *object*, and Odoo rejected the call with
		// "Invalid falsy real id" because the missing indices read as false.
		$template_value_ids = array_values( array_unique( array_filter( $template_value_ids ) ) );

		// Map product.template.attribute.value IDs to product.attribute.value IDs and names.
		$template_value_map = array(); // product.template.attribute.value id => ['name' => ..., 'attribute_id' => int, 'product_attribute_value_id' => int].
		if ( ! empty( $template_value_ids ) ) {
			$api = new ERP7Sync_API();
			// read(), not search_read(): the ids are already known, so searching
			// for them asks a question we have the answer to. It also matters on
			// the free plan — the service classes an id-less bulk search over a
			// product model as a paid catalogue read and refuses it with 403,
			// which left every variation on a free store unable to be chosen.
			// Reading named ids is the same records, one call, and allowed.
			$template_values = $api->call_method(
				'product.template.attribute.value',
				'read',
				array(
					array( $template_value_ids ),
					array( 'fields' => array( 'id', 'name', 'product_attribute_value_id', 'attribute_id' ) ),
				)
			);

			if ( ! is_wp_error( $template_values ) && ! empty( $template_values ) && is_array( $template_values ) ) {
				foreach ( $template_values as $template_val ) {
					$template_id = isset( $template_val['id'] ) ? absint( $template_val['id'] ) : 0;
					$template_name = isset( $template_val['name'] ) ? $template_val['name'] : '';
					$product_attr_value_id = isset( $template_val['product_attribute_value_id'] ) 
						? ( is_array( $template_val['product_attribute_value_id'] ) ? absint( $template_val['product_attribute_value_id'][0] ) : absint( $template_val['product_attribute_value_id'] ) )
						: 0;
					$attribute_id = isset( $template_val['attribute_id'] )
						? ( is_array( $template_val['attribute_id'] ) ? absint( $template_val['attribute_id'][0] ) : absint( $template_val['attribute_id'] ) )
						: 0;
					// attribute_id is a many2one, so the read already carries the
					// attribute's own name beside its id. It is the only place the
					// name appears when the parent's lines were never expanded.
					$attribute_name = ( isset( $template_val['attribute_id'] ) && is_array( $template_val['attribute_id'] ) && isset( $template_val['attribute_id'][1] ) )
						? sanitize_text_field( (string) $template_val['attribute_id'][1] )
						: '';

					if ( $template_id && $template_name ) {
						$template_value_map[ $template_id ] = array(
							'name' => $template_name,
							'attribute_id' => $attribute_id,
							'attribute_name' => $attribute_name,
							'product_attribute_value_id' => $product_attr_value_id,
							'slug' => sanitize_title( $template_name ),
						);
					}
				}
			} else {
				$this->logger->warning(
					sprintf( erp7sync_log_text( 'Failed to fetch product.template.attribute.value records for %d IDs' ), count( $template_value_ids ) ),
					'product-import'
				);
			}
		}

		// The parent's attribute lines are expanded by the import before they get
		// here: product.template.attribute_line_ids is a one2many, so a read
		// returns bare ids, and ERP7Sync_API_JSON2 reads the lines and their
		// values to attach attribute_line_values. When that expansion did not
		// happen — a refused read, an Odoo that answered with nothing — the lines
		// are still bare ids and there are no values, so every line below finds
		// no options and is skipped. The parent then gets no attributes at all
		// and the variations under it cannot be chosen in the shop.
		//
		// The fallback near the top of this method covers the same gap from
		// variants[*].attributes, which only the XML-RPC payload carries; on
		// JSON-2 it never finds anything. What a JSON-2 variant does carry is
		// product_template_attribute_value_ids, just read above into
		// $template_value_map — and those rows name both the attribute and the
		// value, which is everything a line needs.
		$erp7sync_lines_are_expanded = false;
		if ( ! empty( $product_data['attribute_line_ids'] ) && is_array( $product_data['attribute_line_ids'] ) ) {
			$erp7sync_first_line = reset( $product_data['attribute_line_ids'] );
			$erp7sync_lines_are_expanded = is_array( $erp7sync_first_line )
				&& isset( $erp7sync_first_line['attribute_id'] )
				&& isset( $erp7sync_first_line['value_ids'] );
		}

		if ( ( ! $erp7sync_lines_are_expanded || empty( $attr_value_map ) ) && ! empty( $template_value_map ) ) {
			$erp7sync_rebuilt = array(); // Odoo attribute id => ['name' => ..., 'values' => [value id => name]].
			foreach ( $template_value_map as $erp7sync_tpl_value_id => $erp7sync_tpl_value ) {
				$erp7sync_attr_id   = absint( $erp7sync_tpl_value['attribute_id'] );
				$erp7sync_attr_name = isset( $erp7sync_tpl_value['attribute_name'] ) ? (string) $erp7sync_tpl_value['attribute_name'] : '';
				$erp7sync_value_name = isset( $erp7sync_tpl_value['name'] ) ? (string) $erp7sync_tpl_value['name'] : '';
				// The value is keyed by its product.attribute.value id, because
				// that is what an expanded line lists and what the variation loop
				// looks values up by. An Odoo that did not return it leaves the
				// template value's own id, which names the same option.
				$erp7sync_value_id = absint( $erp7sync_tpl_value['product_attribute_value_id'] );
				if ( $erp7sync_value_id <= 0 ) {
					$erp7sync_value_id = absint( $erp7sync_tpl_value_id );
				}

				if ( $erp7sync_attr_id <= 0 || '' === $erp7sync_attr_name || $erp7sync_value_id <= 0 || '' === $erp7sync_value_name ) {
					continue;
				}

				if ( ! isset( $erp7sync_rebuilt[ $erp7sync_attr_id ] ) ) {
					$erp7sync_rebuilt[ $erp7sync_attr_id ] = array(
						'name'   => $erp7sync_attr_name,
						'values' => array(),
					);
				}
				$erp7sync_rebuilt[ $erp7sync_attr_id ]['values'][ $erp7sync_value_id ] = $erp7sync_value_name;
			}

			if ( ! empty( $erp7sync_rebuilt ) ) {
				$erp7sync_new_lines = array();
				foreach ( $erp7sync_rebuilt as $erp7sync_attr_id => $erp7sync_info ) {
					$erp7sync_new_lines[] = array(
						'attribute_id' => array( $erp7sync_attr_id, $erp7sync_info['name'] ),
						'value_ids'    => array_keys( $erp7sync_info['values'] ),
					);
					foreach ( $erp7sync_info['values'] as $erp7sync_value_id => $erp7sync_value_name ) {
						// Anything Odoo did expand wins: this only fills the gaps.
						if ( isset( $attr_value_map[ $erp7sync_value_id ] ) ) {
							continue;
						}
						$attr_value_map[ $erp7sync_value_id ] = array(
							'name'         => $erp7sync_value_name,
							'attribute_id' => $erp7sync_attr_id,
							'slug'         => sanitize_title( $erp7sync_value_name ),
						);
					}
				}

				$product_data['attribute_line_ids'] = $erp7sync_new_lines;
				$this->logger->info(
					sprintf(
						erp7sync_log_text( 'Parent %1$d: Odoo sent %2$d attribute line(s) unexpanded, so they were rebuilt from the variants — %3$d attribute(s) from %4$d value(s).' ),
						$product_id,
						count( $erp7sync_new_lines ),
						count( $erp7sync_rebuilt ),
						count( $template_value_map )
					),
					'product-import'
				);
			}
		}

		// Get attribute lines to create attributes.
		$attribute_lines = isset( $product_data['attribute_line_ids'] ) ? $product_data['attribute_line_ids'] : array();

		// Create attributes: local (product-only) or global (WC taxonomies).
		$attributes = array();
		$attribute_tax_map = array(); // odoo attribute id => taxonomy (global only).
		$attribute_name_map = array(); // odoo attribute id => attribute name (local and global).
		$attr_term_map = array();     // odoo value id => term slug (global only).
		$position = 0;

		if ( $attributes_as === 'local' ) {
			// Local: parent attributes as product-only (id 0, name, options as strings), set_variation(true).
			foreach ( $attribute_lines as $attr_line ) {
				if ( ! isset( $attr_line['attribute_id'] ) || ! isset( $attr_line['value_ids'] ) ) {
					continue;
				}
				$attr_id = is_array( $attr_line['attribute_id'] ) ? $attr_line['attribute_id'][0] : $attr_line['attribute_id'];
				$attr_name = is_array( $attr_line['attribute_id'] ) ? $attr_line['attribute_id'][1] : '';
				if ( empty( $attr_name ) ) {
					continue;
				}
					// WooCommerce local attribute keys are stored using sanitized slugs (e.g. `color`).
					$attr_key = sanitize_title( $attr_name );
				$attribute_name_map[ $attr_id ] = $attr_name;
				$value_ids = is_array( $attr_line['value_ids'] ) ? $attr_line['value_ids'] : array();
				$option_names = array();
				foreach ( $value_ids as $val_id ) {
					if ( isset( $attr_value_map[ $val_id ] ) ) {
						$option_names[] = $attr_value_map[ $val_id ]['name'];
					}
				}
				if ( empty( $option_names ) ) {
					continue;
				}
				$attribute_obj = new WC_Product_Attribute();
				$attribute_obj->set_id( 0 );
				$attribute_obj->set_name( $attr_name );
				$attribute_obj->set_options( $option_names );
				$attribute_obj->set_position( $position );
				$attribute_obj->set_visible( true );
				$attribute_obj->set_variation( true );
					$attributes[ $attr_key ] = $attribute_obj;
				$position++;
			}
		} else {
		foreach ( $attribute_lines as $attr_line ) {
			if ( ! isset( $attr_line['attribute_id'] ) || ! isset( $attr_line['value_ids'] ) ) {
				continue;
			}

			$attr_id = is_array( $attr_line['attribute_id'] ) ? $attr_line['attribute_id'][0] : $attr_line['attribute_id'];
			$attr_name = is_array( $attr_line['attribute_id'] ) ? $attr_line['attribute_id'][1] : '';

			if ( empty( $attr_name ) ) {
				continue;
			}

			// Get attribute values.
			$value_ids = is_array( $attr_line['value_ids'] ) ? $attr_line['value_ids'] : array();
			$option_map = array();

			foreach ( $value_ids as $val_id ) {
				if ( isset( $attr_value_map[ $val_id ] ) ) {
					$option_map[ $val_id ] = $attr_value_map[ $val_id ]['name'];
				}
			}

			if ( empty( $option_map ) ) {
				continue;
			}

			// Create or get attribute taxonomy.
			$taxonomy = wc_attribute_taxonomy_name( sanitize_title( $attr_name ) );

			// Check if attribute exists.
			if ( ! taxonomy_exists( $taxonomy ) ) {
				// Create attribute.
				$attribute_id = wc_create_attribute(
					array(
						'name' => $attr_name,
						'slug' => sanitize_title( $attr_name ),
						'type' => 'select',
						'order_by' => 'menu_order',
						'has_archives' => false,
					)
				);

				if ( is_wp_error( $attribute_id ) ) {
					continue;
				}

				// Register taxonomy.
				register_taxonomy(
					$taxonomy,
					array( 'product' ),
					array(
						'labels' => array(
							'name' => $attr_name,
						),
						'hierarchical' => false,
						'show_ui' => false,
						'query_var' => true,
						'rewrite' => false,
					)
				);
			}

			// Create terms for attribute values.
			$term_ids = array();
			$term_slugs = array();
			foreach ( $option_map as $val_id => $option ) {
				$term_obj = $this->find_or_create_attribute_term( $taxonomy, $option, $val_id );
				if ( is_wp_error( $term_obj ) || ! $term_obj ) {
					continue;
				}

				$term_ids[] = (int) $term_obj->term_id;
				$term_slugs[] = $term_obj->slug;
				// Map back to Odoo value id for faster lookup.
				$val_name = $attr_value_map[ $val_id ]['name'];
				if ( $val_name === $term_obj->name || sanitize_title( $val_name ) === $term_obj->slug ) {
					$attr_term_map[ $val_id ] = $term_obj->slug;
				}
			}
			$term_ids = array_values( array_unique( $term_ids ) );
			$term_slugs = array_values( array_unique( $term_slugs ) );

			// Create attribute object.
			$attribute_obj = new WC_Product_Attribute();
			$attribute_obj->set_id( wc_attribute_taxonomy_id_by_name( $attr_name ) );
			$attribute_obj->set_name( $taxonomy );
			$attribute_obj->set_options( $term_ids );
			$attribute_obj->set_position( $position );
			$attribute_obj->set_visible( true );
			$attribute_obj->set_variation( true );

			$attributes[ $taxonomy ] = $attribute_obj;
			$attribute_tax_map[ $attr_id ] = $taxonomy;
			$attribute_name_map[ $attr_id ] = $attr_name;
			$position++;
		}
		}

		$product = wc_get_product( $product_id );
		if ( $product && is_a( $product, 'WC_Product_Variable' ) ) {
			// Set attributes to product.
			if ( ! empty( $attributes ) ) {
				$product->set_attributes( $attributes );
				$product->save();
			}
		} else {
			return 0;
		}

		$existing_variations = $product->get_children();
		$existing_variations_by_sku = array();
		$existing_variations_by_odoo_id = array();
		
		// Fixed: Clean up any incorrect _odoo_product_id from all existing variations
		// This handles edge cases and race conditions where variations might have incorrect meta
		foreach ( $existing_variations as $var_id ) {
			$sku = get_post_meta( $var_id, '_sku', true );
			if ( ! empty( $sku ) ) {
				$existing_variations_by_sku[ $sku ] = $var_id;
			}

			$var_odoo_id = get_post_meta( $var_id, '_odoo_variation_id', true );
			if ( ! empty( $var_odoo_id ) ) {
				$existing_variations_by_odoo_id[ absint( $var_odoo_id ) ] = $var_id;
			}
			
			// Clean up incorrect _odoo_product_id from variations (should only be on parent)
			$incorrect_odoo_product_id = get_post_meta( $var_id, '_odoo_product_id', true );
			if ( ! empty( $incorrect_odoo_product_id ) ) {
				delete_post_meta( $var_id, '_odoo_product_id' );
				$this->logger->debug(
					sprintf( 
						'Cleaned up: Removed incorrect _odoo_product_id (%s) from variation %d (bulk cleanup)', 
						$incorrect_odoo_product_id,
						$var_id
					),
					'product-import'
				);
			}
		}

		$erp7sync_variation_taxonomies = array();
		$missing_template_value_ids = array();
		$missing_taxonomy_attr_ids = array();
		$missing_term_values = array();
		$missing_term_count = 0;
		$no_attribute_variations = 0;

		// Track valid variations (with SKU).
		$valid_variations_count = 0;
		$skipped_variations_count = 0;
		$variants_created_count = 0;
		$variants_updated_count = 0;

		// Create or update variations.
		foreach ( $variations as $variation_data ) {
			// Get SKU using mapped field (default_code or barcode).
			$variation_sku = isset( $variation_data[ $sku_field ] ) ? sanitize_text_field( $variation_data[ $sku_field ] ) : '';
			$variation_odoo_id = isset( $variation_data['id'] ) ? absint( $variation_data['id'] ) : 0;

			// Skip variations without SKU.
			if ( empty( $variation_sku ) ) {
				$variation_name = isset( $variation_data['display_name'] ) ? $variation_data['display_name'] : ( isset( $variation_data['name'] ) ? $variation_data['name'] : 'Unknown' );
				$this->logger->debug(
					sprintf(
						'Variation "%s" (Odoo ID: %d) of product "%s" (WC ID: %d) has missing/invalid SKU (field: %s). Skipping variation.',
						$variation_name,
						$variation_odoo_id,
						$product->get_name(),
						$product_id,
						$sku_field
					),
					'product-import'
				);
				$skipped_variations_count++;
				continue;
			}

			$valid_variations_count++;

			// Find existing variation by SKU or Odoo ID.
			$existing_variation_id = 0;

			if ( ! empty( $variation_sku ) && isset( $existing_variations_by_sku[ $variation_sku ] ) ) {
				$existing_variation_id = $existing_variations_by_sku[ $variation_sku ];
			}

			if ( ! $existing_variation_id && $variation_odoo_id && isset( $existing_variations_by_odoo_id[ $variation_odoo_id ] ) ) {
				$existing_variation_id = $existing_variations_by_odoo_id[ $variation_odoo_id ];
			}

			// Create or update variation.
			$is_new_variation = false;
			if ( $existing_variation_id ) {
				$variation = wc_get_product( $existing_variation_id );
				$variants_updated_count++;
				
				// Fixed: Clean up any incorrect _odoo_product_id from existing variations
				// Variations should ONLY have _odoo_variation_id, NOT _odoo_product_id
				$existing_odoo_product_id = get_post_meta( $existing_variation_id, '_odoo_product_id', true );
				if ( ! empty( $existing_odoo_product_id ) ) {
					delete_post_meta( $existing_variation_id, '_odoo_product_id' );
					$this->logger->info(
						sprintf( 
							erp7sync_log_text( 'Cleaned up: Removed incorrect _odoo_product_id (%s) from existing variation %d during import' ), 
							$existing_odoo_product_id,
							$existing_variation_id
						),
						'product-import'
					);
				}
			} else {
				$variation = new WC_Product_Variation();
				$is_new_variation = true;
				$variants_created_count++;
			}

			// Set parent.
			$variation->set_parent_id( $product_id );

			// Set SKU.
			if ( ! empty( $variation_sku ) ) {
				$variation->set_sku( $variation_sku );
			}

			// Set attributes - local (name => value) or global (taxonomy => term slug).
			$variation_attributes = array();
			$assigned_attribute_ids = array();
			// Clear possible stale meta keys from earlier runs (e.g. `attribute_Color` vs `attribute_pa_color`).
			$variation_attribute_meta_keys_to_clear = array();

			if ( $attributes_as === 'local' ) {
				// Local: attribute name => value name (string) on the product only.
				if ( isset( $variation_data['product_template_attribute_value_ids'] ) && is_array( $variation_data['product_template_attribute_value_ids'] ) ) {
					foreach ( $variation_data['product_template_attribute_value_ids'] as $template_value_id ) {
						if ( ! isset( $template_value_map[ $template_value_id ] ) ) {
							continue;
						}
						$template_info = $template_value_map[ $template_value_id ];
						$attribute_id = $template_info['attribute_id'];
						$attr_name = isset( $attribute_name_map[ $attribute_id ] ) ? $attribute_name_map[ $attribute_id ] : '';
						if ( empty( $attr_name ) ) {
							continue;
						}
						$attr_key = sanitize_title( $attr_name );
						$attr_value_name = '';
						if ( isset( $template_info['product_attribute_value_id'] ) && isset( $attr_value_map[ $template_info['product_attribute_value_id'] ] ) ) {
							$attr_value_name = $attr_value_map[ $template_info['product_attribute_value_id'] ]['name'];
						}
						if ( empty( $attr_value_name ) ) {
							$attr_value_name = $template_info['name'];
						}
						if ( ! empty( $attr_value_name ) ) {
							$variation_attributes[ $attr_key ] = $attr_value_name;
							// Clear both possible meta key formats before writing.
							$variation_attribute_meta_keys_to_clear[] = 'attribute_' . $attr_key;
							$variation_attribute_meta_keys_to_clear[] = 'attribute_' . wc_attribute_taxonomy_name( $attr_key );
							$assigned_attribute_ids[] = $attribute_id;
						}
					}
				}
				// Single-value attributes for local mode.
				foreach ( $attribute_lines as $attr_line ) {
					if ( ! isset( $attr_line['attribute_id'] ) || ! isset( $attr_line['value_ids'] ) ) {
						continue;
					}
					$attr_id = is_array( $attr_line['attribute_id'] ) ? $attr_line['attribute_id'][0] : $attr_line['attribute_id'];
					if ( in_array( $attr_id, $assigned_attribute_ids, true ) ) {
						continue;
					}
					$attr_name = isset( $attribute_name_map[ $attr_id ] ) ? $attribute_name_map[ $attr_id ] : '';
					if ( empty( $attr_name ) ) {
						continue;
					}
					$attr_key = sanitize_title( $attr_name );
					$value_ids = is_array( $attr_line['value_ids'] ) ? $attr_line['value_ids'] : array();
					if ( count( $value_ids ) === 1 && isset( $attr_value_map[ $value_ids[0] ] ) ) {
						$variation_attributes[ $attr_key ] = $attr_value_map[ $value_ids[0] ]['name'];
						$variation_attribute_meta_keys_to_clear[] = 'attribute_' . $attr_key;
						$variation_attribute_meta_keys_to_clear[] = 'attribute_' . wc_attribute_taxonomy_name( $attr_key );
					}
				}
			} else {
				// Global: taxonomy => term slug (create attributes in WC).
			if ( isset( $variation_data['product_template_attribute_value_ids'] ) && is_array( $variation_data['product_template_attribute_value_ids'] ) ) {
				foreach ( $variation_data['product_template_attribute_value_ids'] as $template_value_id ) {
					if ( ! isset( $template_value_map[ $template_value_id ] ) ) {
						$missing_template_value_ids[ $template_value_id ] = $template_value_id;
						continue;
					}

					$template_info = $template_value_map[ $template_value_id ];
					$attribute_id = $template_info['attribute_id'];
					$taxonomy = isset( $attribute_tax_map[ $attribute_id ] ) ? $attribute_tax_map[ $attribute_id ] : '';

					if ( empty( $taxonomy ) ) {
						$missing_taxonomy_attr_ids[ $attribute_id ] = $attribute_id;
						continue;
					}

					$assigned_attribute_ids[] = $attribute_id;

					$product_attribute_value_id = isset( $template_info['product_attribute_value_id'] ) ? absint( $template_info['product_attribute_value_id'] ) : 0;
					$attr_value_name = '';
					if ( $product_attribute_value_id && isset( $attr_value_map[ $product_attribute_value_id ] ) ) {
						$attr_value_name = $attr_value_map[ $product_attribute_value_id ]['name'];
					}
					if ( empty( $attr_value_name ) ) {
						$attr_value_name = $template_info['name'];
					}
					if ( empty( $attr_value_name ) ) {
						continue;
					}

					if ( $product_attribute_value_id && isset( $attr_term_map[ $product_attribute_value_id ] ) ) {
						$variation_attributes[ $taxonomy ] = $attr_term_map[ $product_attribute_value_id ];
						continue;
					}

					$term = $this->find_or_create_attribute_term( $taxonomy, $attr_value_name, $product_attribute_value_id );
					if ( $term && ! is_wp_error( $term ) ) {
						$variation_attributes[ $taxonomy ] = $term->slug;
					} else {
						$error_msg = is_wp_error( $term ) ? $term->get_error_message() : 'Term not found';
						$missing_term_count++;
						if ( count( $missing_term_values ) < 5 ) {
							$missing_term_values[] = sprintf( '%s (%s)', $attr_value_name, $error_msg );
						}
					}
				}
			}

			foreach ( $attribute_lines as $attr_line ) {
				if ( ! isset( $attr_line['attribute_id'] ) || ! isset( $attr_line['value_ids'] ) ) {
					continue;
				}

				$attr_id = is_array( $attr_line['attribute_id'] ) ? $attr_line['attribute_id'][0] : $attr_line['attribute_id'];
				$taxonomy = isset( $attribute_tax_map[ $attr_id ] ) ? $attribute_tax_map[ $attr_id ] : '';

				if ( in_array( $attr_id, $assigned_attribute_ids, true ) || empty( $taxonomy ) ) {
					continue;
				}

				$value_ids = is_array( $attr_line['value_ids'] ) ? $attr_line['value_ids'] : array();
				if ( count( $value_ids ) === 1 ) {
					$single_value_id = $value_ids[0];
					$attr_value_name = '';

					if ( isset( $attr_term_map[ $single_value_id ] ) ) {
						$variation_attributes[ $taxonomy ] = $attr_term_map[ $single_value_id ];
						continue;
					}

					if ( isset( $attr_value_map[ $single_value_id ] ) ) {
						$attr_value_name = $attr_value_map[ $single_value_id ]['name'];
					} else {
						foreach ( $template_value_map as $template_val_id => $template_info ) {
							if ( isset( $template_info['product_attribute_value_id'] ) && $template_info['product_attribute_value_id'] === $single_value_id ) {
								$attr_value_name = $template_info['name'];
								break;
							}
						}
					}

					if ( ! empty( $attr_value_name ) ) {
						$term = $this->find_or_create_attribute_term( $taxonomy, $attr_value_name, $single_value_id );
						if ( $term && ! is_wp_error( $term ) ) {
							$variation_attributes[ $taxonomy ] = $term->slug;
						}
					}
				}
			}
			}

			// Node.js payload also contains a simple, per-variation attribute mapping:
			// variation_data['attributes'] = [{ id, name, values:[{id,name}, ...] }, ...]
			//
			// Even if the "product_template_attribute_value_ids" mapping fails or doesn't
			// align with how WC stored parent attributes, we can always use this shape
			// to force correct variation selections.
			if ( isset( $variation_data['attributes'] ) && is_array( $variation_data['attributes'] ) ) {
				foreach ( $variation_data['attributes'] as $odoo_attr ) {
					$attr_name = isset( $odoo_attr['name'] ) ? sanitize_text_field( (string) $odoo_attr['name'] ) : '';
					$attr_id = isset( $odoo_attr['id'] ) ? absint( $odoo_attr['id'] ) : 0;

					if ( empty( $attr_name ) || $attr_id <= 0 ) {
						continue;
					}

					if ( empty( $odoo_attr['values'] ) || ! is_array( $odoo_attr['values'] ) ) {
						continue;
					}

					// Variations usually have exactly one value per attribute.
					$first_val = reset( $odoo_attr['values'] );
					if ( empty( $first_val ) || ! is_array( $first_val ) ) {
						continue;
					}

					$val_name = isset( $first_val['name'] ) ? sanitize_text_field( (string) $first_val['name'] ) : '';
					$val_id = isset( $first_val['id'] ) ? absint( $first_val['id'] ) : 0;
					if ( empty( $val_name ) || $val_id <= 0 ) {
						continue;
					}

					// Set in the key format Woo expects for the configured mode.
					if ( 'local' === $attributes_as ) {
						$attr_key = sanitize_title( $attr_name );
						$variation_attributes[ $attr_key ] = $val_name;

						// Clear both possible meta key formats.
						$variation_attribute_meta_keys_to_clear[] = 'attribute_' . $attr_key;
						$variation_attribute_meta_keys_to_clear[] = 'attribute_' . wc_attribute_taxonomy_name( $attr_key );
						continue;
					}

					// Global mode: taxonomy => term slug.
					$taxonomy = wc_attribute_taxonomy_name( sanitize_title( $attr_name ) );
					$variation_attribute_meta_keys_to_clear[] = 'attribute_' . $attr_name;
					$variation_attribute_meta_keys_to_clear[] = 'attribute_' . $taxonomy;

					if ( ! taxonomy_exists( $taxonomy ) ) {
						$attribute_id = wc_create_attribute(
							array(
								'name' => $attr_name,
								'slug' => sanitize_title( $attr_name ),
								'type' => 'select',
								'order_by' => 'menu_order',
								'has_archives' => false,
							)
						);
						if ( is_wp_error( $attribute_id ) ) {
							continue;
						}
						register_taxonomy(
							$taxonomy,
							array( 'product' ),
							array(
								'labels' => array(
									'name' => $attr_name,
								),
								'hierarchical' => false,
								'show_ui' => false,
								'query_var' => true,
								'rewrite' => false,
							)
						);
					}

					$term = $this->find_or_create_attribute_term( $taxonomy, $val_name, $val_id );
					if ( $term && ! is_wp_error( $term ) ) {
						$variation_attributes[ $taxonomy ] = $term->slug;
					}
				}
			}

			// Set attributes on variation before saving.
			if ( ! empty( $variation_attributes ) ) {
				foreach ( array_keys( $variation_attributes ) as $erp7sync_vt ) {
					$erp7sync_variation_taxonomies[ (string) $erp7sync_vt ] = true;
				}
				$variation->set_attributes( $variation_attributes );
				// Only log at debug level to reduce log noise.
				$this->logger->debug(
					sprintf( 'Setting attributes on variation (Odoo ID: %d): %s', $variation_odoo_id, json_encode( $variation_attributes ) ),
					'product-import'
				);
			} else {
				$no_attribute_variations++;
			}

			// Set price - check pricelist setting first, then fallback to sales price
			$variant_price = 0;
			$price_source = '';

			// The whole resolution below exists to decide a price, and nothing
			// writes one any more — the inventory sync owns pricing. It still runs
			// when the payload carries pricing, because its warnings tell a
			// merchant why a price could not be determined. When the payload has
			// no pricing at all (the import no longer asks the connector for it),
			// every one of those warnings would fire for every variation and say
			// only "the fields you did not request are missing".
			$erp7sync_has_pricing = isset( $variation_data['lst_price'] )
				|| isset( $variation_data['list_price'] )
				|| isset( $variation_data['price_extra'] )
				|| isset( $variation_data['standard_price'] )
				|| isset( $variation_data['pricelist_price'] );
			if ( $erp7sync_has_pricing ) {
			
			// Get pricelist setting
			$unified_settings = get_option( 'erp7sync_integration_settings', array() );
			$selected_pricelist = isset( $unified_settings['price_list'] ) ? $unified_settings['price_list'] : '';
			// Treat "Default", empty, or pricelist ID "1" (Odoo's default pricelist) as no pricelist configured - use sales price instead
			$is_default_pricelist = empty( $selected_pricelist ) || 
			                         strtolower( trim( $selected_pricelist ) ) === 'default' ||
			                         absint( $selected_pricelist ) === 1;
			$has_pricelist_setting = ! $is_default_pricelist;
			
			// Debug: Log all available price fields for this variation
			$this->logger->debug(
				sprintf( 
					'Variation %d (Odoo ID: %d, SKU: %s) price fields - lst_price: %s, list_price: %s, price_extra: %s, price: %s, pricelist_price: %s, standard_price: %s. Pricelist setting: %s (has_pricelist: %s)',
					$variation_odoo_id,
					$variation_odoo_id,
					$variation_sku,
					isset( $variation_data['lst_price'] ) ? $variation_data['lst_price'] : 'not set',
					isset( $variation_data['list_price'] ) ? $variation_data['list_price'] : 'not set',
					isset( $variation_data['price_extra'] ) ? $variation_data['price_extra'] : 'not set',
					isset( $variation_data['price'] ) ? $variation_data['price'] : 'not set',
					isset( $variation_data['pricelist_price'] ) ? $variation_data['pricelist_price'] : 'not set',
					isset( $variation_data['standard_price'] ) ? $variation_data['standard_price'] : 'not set',
					$selected_pricelist ? $selected_pricelist : 'empty/Default',
					$has_pricelist_setting ? 'yes' : 'no'
				),
				'product-import'
			);
			
			// Priority logic: Separate logic for pricelist vs no pricelist
			$variant_has_own_price = false;
			$variant_price = 0;
			$price_source = '';
			
			if ( $has_pricelist_setting ) {
				// PRICELIST IS CONFIGURED: Use ONLY pricelist prices, never product sales prices
				// Priority 1: Variant's pricelist_price
				if ( isset( $variation_data['pricelist_price'] ) && $variation_data['pricelist_price'] > 0 ) {
					$variant_price = floatval( $variation_data['pricelist_price'] );
					$price_source = 'pricelist_price';
					$variant_has_own_price = true;
					$this->logger->info(
						sprintf( 
							erp7sync_log_text( 'Using variation pricelist_price %.2f for variation %d (Odoo ID: %d, SKU: %s) - pricelist %s configured' ),
							$variant_price,
							$variation_odoo_id,
							$variation_odoo_id,
							$variation_sku,
							$selected_pricelist
						),
						'product-import'
					);
				}
				// Priority 2: Template's pricelist_price (if variant doesn't have pricelist entry)
				elseif ( isset( $product_data['pricelist_price'] ) && $product_data['pricelist_price'] > 0 ) {
					$variant_price = floatval( $product_data['pricelist_price'] );
					$price_source = 'template_pricelist_price';
					$variant_has_own_price = true;
					$this->logger->info(
						sprintf( 
							erp7sync_log_text( 'Variation %d (Odoo ID: %d, SKU: %s) has no pricelist_price. Using template pricelist_price %.2f (pricelist %s configured)' ),
							$variation_odoo_id,
							$variation_odoo_id,
							$variation_sku,
							$variant_price,
							$selected_pricelist
						),
						'product-import'
					);
				}
				// Priority 3: Template's list_price (last resort when pricelist has no entry)
				elseif ( isset( $product_data['list_price'] ) && $product_data['list_price'] > 0 ) {
					$variant_price = floatval( $product_data['list_price'] );
					$price_source = 'template_list_price';
					$variant_has_own_price = true;
					$this->logger->warning(
						sprintf( 
							erp7sync_log_text( 'No pricelist price found for variation %d (Odoo ID: %d, SKU: %s). Using template list_price %.2f as last resort (pricelist %s configured but no pricelist entry found)' ),
							$variation_odoo_id,
							$variation_odoo_id,
							$variation_sku,
							$variant_price,
							$selected_pricelist
						),
						'product-import'
					);
				} else {
					$this->logger->error(
						sprintf( 
							erp7sync_log_text( 'No price found for variation %d (Odoo ID: %d, SKU: %s) with pricelist %s configured. Pricelist price not available and template price also not available.' ),
							$variation_odoo_id,
							$variation_odoo_id,
							$variation_sku,
							$selected_pricelist
						),
						'product-import'
					);
				}
			} else {
				// NO PRICELIST CONFIGURED: Use variant's own sales price (lst_price), never template price
				// Priority 1: Variant's lst_price (computed sales price = list_price + price_extra)
				if ( isset( $variation_data['lst_price'] ) && $variation_data['lst_price'] > 0 ) {
					$variant_price = floatval( $variation_data['lst_price'] );
					$price_source = 'lst_price';
					$variant_has_own_price = true;
					$list_price = isset( $variation_data['list_price'] ) ? $variation_data['list_price'] : 0;
					$price_extra = isset( $variation_data['price_extra'] ) ? $variation_data['price_extra'] : 0;
					$this->logger->info(
						sprintf( 
							erp7sync_log_text( 'Using variation lst_price (computed sales price) %.2f for variation %d (Odoo ID: %d, SKU: %s) - no pricelist configured. Breakdown: list_price=%.2f, price_extra=%.2f' ),
							$variant_price,
							$variation_odoo_id,
							$variation_odoo_id,
							$variation_sku,
							$list_price,
							$price_extra
						),
						'product-import'
					);
				}
				// Priority 2: Compute lst_price manually if not available: list_price + price_extra
				elseif ( isset( $variation_data['list_price'] ) || isset( $variation_data['price_extra'] ) ) {
					$list_price_val = isset( $variation_data['list_price'] ) ? floatval( $variation_data['list_price'] ) : 0;
					$price_extra_val = isset( $variation_data['price_extra'] ) ? floatval( $variation_data['price_extra'] ) : 0;
					$computed_lst_price = $list_price_val + $price_extra_val;
					
					if ( $computed_lst_price > 0 ) {
						$variant_price = $computed_lst_price;
						$price_source = 'computed_lst_price';
						$variant_has_own_price = true;
						$this->logger->info(
							sprintf( 
								erp7sync_log_text( 'Using computed lst_price (list_price + price_extra) %.2f for variation %d (Odoo ID: %d, SKU: %s) - no pricelist configured. Breakdown: list_price=%.2f, price_extra=%.2f' ),
								$variant_price,
								$variation_odoo_id,
								$variation_odoo_id,
								$variation_sku,
								$list_price_val,
								$price_extra_val
							),
							'product-import'
						);
					}
				}
				// Priority 3: Variant's list_price (base price)
				if ( ! $variant_has_own_price && isset( $variation_data['list_price'] ) && $variation_data['list_price'] > 0 ) {
					$variant_price = floatval( $variation_data['list_price'] );
					$price_source = 'list_price';
					$variant_has_own_price = true;
					$this->logger->info(
						sprintf( 
							erp7sync_log_text( 'Using variation list_price (base price) %.2f for variation %d (Odoo ID: %d, SKU: %s) - no pricelist configured, lst_price not available' ),
							$variant_price,
							$variation_odoo_id,
							$variation_odoo_id,
							$variation_sku
						),
						'product-import'
					);
				}
				// Priority 4: Variant's price field
				if ( ! $variant_has_own_price && isset( $variation_data['price'] ) && $variation_data['price'] > 0 ) {
					$variant_price = floatval( $variation_data['price'] );
					$price_source = 'price';
					$variant_has_own_price = true;
					$this->logger->info(
						sprintf( 
							erp7sync_log_text( 'Using variation price field %.2f for variation %d (Odoo ID: %d, SKU: %s) - no pricelist configured' ),
							$variant_price,
							$variation_odoo_id,
							$variation_odoo_id,
							$variation_sku
						),
						'product-import'
					);
				}
				// If still no price found, log warning (never use template price when no pricelist)
				if ( ! $variant_has_own_price ) {
					$this->logger->warning(
						sprintf( 
							erp7sync_log_text( 'Variation %d (Odoo ID: %d, SKU: %s) has no own price and no pricelist is configured. Cannot use template price - variant must have its own price. Available fields: lst_price=%s, list_price=%s, price_extra=%s, price=%s' ),
							$variation_odoo_id,
							$variation_odoo_id,
							$variation_sku,
							isset( $variation_data['lst_price'] ) ? $variation_data['lst_price'] : 'not set',
							isset( $variation_data['list_price'] ) ? $variation_data['list_price'] : 'not set',
							isset( $variation_data['price_extra'] ) ? $variation_data['price_extra'] : 'not set',
							isset( $variation_data['price'] ) ? $variation_data['price'] : 'not set'
						),
						'product-import'
					);
					$variant_price = 0;
				}
			}
			
			// Last resort: standard_price (cost price)
			if ( $variant_price <= 0 && isset( $variation_data['standard_price'] ) && $variation_data['standard_price'] > 0 ) {
				$variant_price = floatval( $variation_data['standard_price'] );
				$price_source = 'standard_price';
				$this->logger->warning(
					sprintf( 
						erp7sync_log_text( 'Using standard_price (cost) %.2f as last resort for variation %d (Odoo ID: %d, SKU: %s)' ),
						$variant_price,
						$variation_odoo_id,
						$variation_odoo_id,
						$variation_sku
					),
					'product-import'
				);
			}

			} // end of the price resolution — skipped when the payload carries no pricing

			// No price is written for a variation: the inventory sync owns pricing,
			// for variations exactly as for simple products. The resolution above
			// still runs when pricing IS present, because the warnings it emits
			// explain why a price could not be determined — but it writes nothing.
			$should_set_price = false;

			// Stock follows the same rule as simple products: a NEW variation is
			// created tracked and empty so it cannot be oversold before the
			// inventory sync gives it a real figure; an existing one keeps
			// whatever stock it already has.
			if ( ! $existing_variation_id ) {
				if ( function_exists( 'erp7sync_stock_untracked_mode' ) && erp7sync_stock_untracked_mode() ) {
					$variation->set_manage_stock( false );
					$variation->set_stock_status( 'outofstock' );
				} else {
					$variation->set_manage_stock( true );
					$variation->set_stock_quantity( 0 );
					$variation->set_stock_status( 'outofstock' );
				}
			}

			// Set status.
			$is_active = isset( $variation_data['active'] ) ? (bool) $variation_data['active'] : true;
			$variation->set_status( $is_active ? 'publish' : 'private' );

			// Field mapping rules for variations, applied before the save so the
			// variation is written once.
			if ( function_exists( 'erp7sync_fm_apply_import' ) ) {
				erp7sync_fm_apply_import( $variation, $variation_data, 'product.product', 'variation' );
			}

			// Save variation.
			//
			// Same orphan-SKU hazard as products: WooCommerce checks uniqueness
			// against wc_product_meta_lookup, which can retain rows for deleted
			// variations. Left unhandled this throws out of the whole variable
			// product, losing every remaining variation with it.
			try {
				$variation_id = $variation->save();
			} catch ( Exception $variation_error ) {
				$variation_id = 0;
				if ( '' !== (string) $variation_sku
					&& function_exists( 'erp7sync_is_orphan_sku_lookup_error' )
					&& erp7sync_is_orphan_sku_lookup_error( $variation_error->getMessage() )
					&& erp7sync_clear_orphan_sku_lookup( $variation_sku ) > 0
				) {
					$this->logger->warning(
						sprintf( erp7sync_log_text( 'Variation SKU %s was held by stale lookup rows for deleted variations; cleared and retrying.' ), $variation_sku ),
						'product-import'
					);
					try {
						$variation_id = $variation->save();
					} catch ( Exception $variation_retry_error ) {
						$this->logger->error(
							sprintf( erp7sync_log_text( 'Failed saving variation (SKU: %1$s) after clearing stale lookup rows: %2$s' ), $variation_sku, $variation_retry_error->getMessage() ),
							'product-import'
						);
						continue;
					}
				} else {
					$this->logger->error(
						sprintf( erp7sync_log_text( 'Failed saving variation (SKU: %1$s): %2$s' ), $variation_sku, $variation_error->getMessage() ),
						'product-import'
					);
					continue;
				}
			}

			if ( $variation_id ) {
				// Additional Product Data: store variation meta (barcode/cost) when enabled.
				if ( $include_other_data ) {
					if ( isset( $variation_data['barcode'] ) ) {
						update_post_meta( $variation_id, '_odoo_barcode', sanitize_text_field( (string) $variation_data['barcode'] ) );
					}
					if ( isset( $variation_data['standard_price'] ) ) {
						update_post_meta( $variation_id, '_odoo_standard_price', (string) floatval( $variation_data['standard_price'] ) );
					}
				}

				// Post-save price check, at EVERY log level. Third-party save hooks
				// (multi-currency, B2B pricing) can rewrite variation price meta
				// behind the object layer; the old code detected that on every
				// import and force-repaired it, and dropping detection to
				// debug-only would have silenced it on production configs. Kept:
				// one meta read per variation. Dropped: the object reload and the
				// second save the old repair paid — the repair is two meta writes,
				// only on mismatch, and it respects a live sale price instead of
				// flattening _price to the regular price as the old block did.
				if ( $variant_price > 0 && $should_set_price ) {
					$saved_price = get_post_meta( $variation_id, '_regular_price', true );
					if ( empty( $saved_price ) || abs( floatval( $saved_price ) - $variant_price ) > 0.01 ) {
						update_post_meta( $variation_id, '_regular_price', (string) $variant_price );
						$erp7sync_live_sale = get_post_meta( $variation_id, '_sale_price', true );
						$erp7sync_effective = ( '' !== (string) $erp7sync_live_sale && floatval( $erp7sync_live_sale ) < $variant_price )
							? (string) $erp7sync_live_sale
							: (string) $variant_price;
						update_post_meta( $variation_id, '_price', $erp7sync_effective );
						$this->logger->warning(
							sprintf( erp7sync_log_text( 'Price repair: variation %d had _regular_price "%s", expected %.2f — re-asserted' ), $variation_id, (string) $saved_price, $variant_price ),
							'product-import'
						);
					}
				} elseif ( $variant_price > 0 && ! $should_set_price ) {
					// Price was found but not set - log why
					$this->logger->warning(
						sprintf( 
							erp7sync_log_text( 'Price %.2f found but NOT SET for variation %d (Odoo ID: %d, SKU: %s) - should_set_price=false, existing=%s, update_price=%s, has_pricelist=%s' ),
							$variant_price,
							$variation_id,
							$variation_odoo_id,
							$variation_sku,
							$existing_variation_id ? 'yes' : 'no',
							$update_price ? 'yes' : 'no',
							$has_pricelist_setting ? 'yes' : 'no'
						),
						'product-import'
					);
				}
				
				// Store Odoo variation ID (product.product ID).
				if ( $variation_odoo_id ) {
					update_post_meta( $variation_id, '_odoo_variation_id', $variation_odoo_id );
				}

				// Stale attribute meta is WooCommerce's job now: set_attributes()
				// before the save marks the attributes prop dirty, and the variation
				// data store both writes the new attribute_* meta and deletes keys no
				// longer in the set. The manual delete loop that lived here ran AFTER
				// the save and wiped the freshly written meta — it only appeared to
				// work because a second manual rewrite (since removed) repaired the
				// damage on every import.
				
				// Fixed: Clean up any incorrect _odoo_product_id from variations
				// Variations should ONLY have _odoo_variation_id, NOT _odoo_product_id
				// This prevents data integrity issues where multiple products share the same _odoo_product_id
				$existing_odoo_product_id = get_post_meta( $variation_id, '_odoo_product_id', true );
				if ( ! empty( $existing_odoo_product_id ) ) {
					delete_post_meta( $variation_id, '_odoo_product_id' );
					$this->logger->info(
						sprintf( 
							erp7sync_log_text( 'Cleaned up: Removed incorrect _odoo_product_id (%s) from variation %d during import (variations should only have _odoo_variation_id)' ), 
							$existing_odoo_product_id,
							$variation_id
						),
						'product-import'
					);
				}

					// Attribute persistence is WooCommerce's job (set_attributes()
					// before the save; the data store writes and prunes attribute_*
					// meta). The failure class worth watching lives on the PARENT —
					// attributes missing from _product_attributes or not flagged for
					// variations, which makes every variation unselectable — and that
					// is checked once per product after this loop, at every log level.
			}

			if ( $variation_id && $is_new_variation ) {
				if ( ! empty( $variation_sku ) ) {
					$existing_variations_by_sku[ $variation_sku ] = $variation_id;
				}
				if ( $variation_odoo_id ) {
					$existing_variations_by_odoo_id[ $variation_odoo_id ] = $variation_id;
				}
			}
		}

		// One cheap check per product: every taxonomy the variations use must be
		// registered on the parent and flagged for variations, or the storefront
		// renders every variation as unselectable ("Any ..."). The old code paid a
		// full wc_get_product() reload per variation to detect this; one parent
		// meta read catches the same class of failure, at every log level.
		if ( ! empty( $erp7sync_variation_taxonomies ) ) {
			$erp7sync_parent_attrs = get_post_meta( $product_id, '_product_attributes', true );
			$erp7sync_parent_attrs = is_array( $erp7sync_parent_attrs ) ? $erp7sync_parent_attrs : array();
			foreach ( array_keys( $erp7sync_variation_taxonomies ) as $erp7sync_vt ) {
				$erp7sync_vt_key = sanitize_title( $erp7sync_vt );
				if ( empty( $erp7sync_parent_attrs[ $erp7sync_vt_key ]['is_variation'] ) ) {
					$this->logger->warning(
						sprintf( erp7sync_log_text( 'Parent %d attribute "%s" is missing or not flagged for variations — its variations will be unselectable on the storefront' ), $product_id, $erp7sync_vt ),
						'product-import'
					);
				}
			}
		}

		if ( ! empty( $missing_template_value_ids ) ) {
			$missing_ids = array_slice( array_values( $missing_template_value_ids ), 0, 10 );
			$this->logger->warning(
				sprintf(
					erp7sync_log_text( 'Missing %d template value ID(s) for product %d. Sample: %s' ),
					count( $missing_template_value_ids ),
					$product_id,
					implode( ', ', $missing_ids )
				),
				'product-import'
			);
		}

		if ( ! empty( $missing_taxonomy_attr_ids ) ) {
			$missing_ids = array_slice( array_values( $missing_taxonomy_attr_ids ), 0, 10 );
			$this->logger->warning(
				sprintf(
					erp7sync_log_text( 'Missing taxonomy for %d attribute ID(s) on product %d. Sample: %s' ),
					count( $missing_taxonomy_attr_ids ),
					$product_id,
					implode( ', ', $missing_ids )
				),
				'product-import'
			);
		}

		if ( $missing_term_count > 0 ) {
			$sample = '';
			if ( ! empty( $missing_term_values ) ) {
				$sample = implode( ', ', $missing_term_values );
			}
			$this->logger->warning(
				sprintf(
					erp7sync_log_text( 'Could not create %d attribute term(s) on product %d. Sample: %s' ),
					$missing_term_count,
					$product_id,
					$sample
				),
				'product-import'
			);
		}

		if ( $no_attribute_variations > 0 ) {
			$this->logger->warning(
				sprintf(
					erp7sync_log_text( '%d variation(s) on product %d have no attributes set and may show as "Any".' ),
					$no_attribute_variations,
					$product_id
				),
				'product-import'
			);
		}

		// Log variation creation summary.
		if ( $variants_created_count > 0 || $variants_updated_count > 0 ) {
			$this->logger->info(
				sprintf(
					erp7sync_log_text( 'Variable product "%s" (WC ID: %d): Created %d variant(s), Updated %d variant(s), Skipped %d variant(s)' ),
					$product->get_name(),
					$product_id,
					$variants_created_count,
					$variants_updated_count,
					$skipped_variations_count
				),
				'product-import'
			);
		}

		// If all variations were skipped, log warning.
		if ( $skipped_variations_count > 0 && $valid_variations_count === 0 ) {
			$this->logger->warning(
				sprintf(
					erp7sync_log_text( 'All variations of variable product "%s" (WC ID: %d, Odoo ID: %d) were skipped due to missing SKU. Product creation skipped.' ),
					$product->get_name(),
					$product_id,
					$product_data['id'] ?? 0
				),
				'product-import'
			);
		}

		// Return total variants created/updated.
		return $variants_created_count + $variants_updated_count;
	}

	/**
	 * Persist the WooCommerce -> Odoo template link on a matched product.
	 *
	 * Cheap and idempotent: writes only when the stored value differs, so the
	 * early-return paths can call it without turning a skipped import into a
	 * database write on every run.
	 *
	 * @param int $product_id WooCommerce product id.
	 * @param int $odoo_id    Odoo product.template id.
	 * @return void
	 */
	private function remember_odoo_link( $product_id, $odoo_id ) {
		$product_id = absint( $product_id );
		$odoo_id    = absint( $odoo_id );
		if ( ! $product_id || ! $odoo_id ) {
			return;
		}

		$current = absint( get_post_meta( $product_id, '_odoo_product_id', true ) );
		if ( $current === $odoo_id ) {
			return;
		}

		// A product already linked to a DIFFERENT template is not ours to claim.
		// This runs after a match, and a match can come from the SKU — so two
		// Odoo templates sharing one SKU would otherwise hand the product back
		// and forth between them on every run, each import silently re-pointing
		// the link the last one wrote. That is a data conflict to report, not to
		// resolve. Matches made on the id itself never reach here: they compare
		// equal above.
		if ( $current ) {
			$this->logger->warning(
				sprintf(
					erp7sync_log_text( 'Product import: WooCommerce #%d is already linked to Odoo template %d; leaving it alone rather than re-pointing it at %d. Two Odoo products may share one SKU.' ),
					$product_id,
					$current,
					$odoo_id
				),
				'product-import'
			);
			return;
		}

		update_post_meta( $product_id, '_odoo_product_id', $odoo_id );
		$this->logger->debug(
			sprintf( 'Product import: linked WooCommerce #%d to Odoo template %d', $product_id, $odoo_id ),
			'product-import'
		);
	}

	/**
	 * Offer "Remove Odoo link" in the products list bulk menu.
	 *
	 * @param array $actions Existing bulk actions.
	 * @return array
	 */
	public function add_unlink_bulk_action( $actions ) {
		if ( ! is_array( $actions ) ) {
			return $actions;
		}
		$actions['erp7sync_unlink_odoo'] = __( 'Remove Odoo link', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		return $actions;
	}

	/**
	 * Remove the Odoo link from the selected products.
	 *
	 * WordPress has already checked the bulk nonce before this filter runs, so
	 * what is left to check is who is asking.
	 *
	 * @param string $redirect Redirect URL.
	 * @param string $action   Bulk action being performed.
	 * @param array  $post_ids Selected product ids.
	 * @return string
	 */
	public function handle_unlink_bulk_action( $redirect, $action, $post_ids ) {
		if ( 'erp7sync_unlink_odoo' !== $action ) {
			return $redirect;
		}
		if ( ! current_user_can( 'edit_products' ) ) {
			return $redirect;
		}
		if ( ! function_exists( 'erp7sync_unlink_product_from_odoo' ) ) {
			return $redirect;
		}

		$unlinked   = 0;
		$variations = 0;
		$skuless    = 0;
		$busy       = false;

		foreach ( (array) $post_ids as $post_id ) {
			$result = erp7sync_unlink_product_from_odoo( (int) $post_id );
			if ( ! $result['ok'] ) {
				// One blocked product means a sync is running, and the rest
				// would be blocked for the same reason. Stop and say so rather
				// than reporting a half-done run.
				if ( 'busy' === $result['reason'] ) {
					$busy = true;
					break;
				}
				continue;
			}
			$unlinked   += $result['products'];
			$variations += $result['variations'];
			$skuless    += count( $result['skuless'] );
		}

		return add_query_arg(
			array(
				'erp7sync_unlinked'   => $unlinked,
				'erp7sync_unlinked_v' => $variations,
				'erp7sync_unlinked_s' => $skuless,
				'erp7sync_unlink_busy' => $busy ? 1 : 0,
			),
			$redirect
		);
	}

	/**
	 * Say what the bulk unlink did, and what has to happen next.
	 *
	 * The "next" half is not decoration. An unlinked product receives no stock
	 * and no price until a product import re-links it, so a notice that only
	 * counts what was removed would leave the merchant with a quietly frozen
	 * catalogue and no idea why.
	 *
	 * @return void
	 */
	public function print_unlink_bulk_notice() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only notice; values are counts this plugin put in its own redirect, and are cast to int.
		if ( ! isset( $_REQUEST['erp7sync_unlinked'] ) && empty( $_REQUEST['erp7sync_unlink_busy'] ) ) {
			return;
		}

		if ( ! empty( $_REQUEST['erp7sync_unlink_busy'] ) ) {
			printf(
				'<div class="notice notice-error is-dismissible"><p>%s</p></div>',
				esc_html__( 'Nothing was unlinked: a product or inventory sync is running. Wait for it to finish, or press Stop, then try again.', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
			);
			return;
		}

		$unlinked   = isset( $_REQUEST['erp7sync_unlinked'] ) ? absint( $_REQUEST['erp7sync_unlinked'] ) : 0;
		$variations = isset( $_REQUEST['erp7sync_unlinked_v'] ) ? absint( $_REQUEST['erp7sync_unlinked_v'] ) : 0;
		$skuless    = isset( $_REQUEST['erp7sync_unlinked_s'] ) ? absint( $_REQUEST['erp7sync_unlinked_s'] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! $unlinked && ! $variations ) {
			printf(
				'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
				esc_html__( 'None of the selected products were linked to Odoo, so there was nothing to remove.', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
			);
			return;
		}

		$message = sprintf(
			/* translators: 1: number of products, 2: number of variations */
			esc_html__( 'Removed the Odoo link from %1$d product(s) and %2$d variation(s).', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			$unlinked,
			$variations
		);
		$next = esc_html__( 'Run a product import to link them again. Until you do, they receive no stock or price from Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );

		printf(
			'<div class="notice notice-success is-dismissible"><p><strong>%s</strong> %s</p></div>',
			$message, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
			$next // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
		);

		if ( $skuless ) {
			printf(
				'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
				sprintf(
					/* translators: %d: number of variations with no SKU */
					esc_html__( '%d variation(s) have no SKU. A product import matches variations by SKU, so those cannot be linked again automatically — give them a SKU that matches Odoo before importing.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					$skuless
				)
			);
		}
	}

	/**
	 * Add an "Odoo" column to the products list.
	 *
	 * Placed immediately after SKU: both answer "which record is this?", and a
	 * product with no SKU is exactly the case where the Odoo id is the only
	 * identifier the row has.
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
			$new[ $key ] = $label;
			if ( 'sku' === $key ) {
				$new['erp7sync_odoo_id'] = __( 'Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
			}
		}

		// No SKU column on this screen — fall back to appending.
		if ( ! isset( $new['erp7sync_odoo_id'] ) ) {
			$new['erp7sync_odoo_id'] = __( 'Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		}

		return $new;
	}

	/**
	 * Render the Odoo template id for one product row.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Product post id.
	 * @return void
	 */
	public function render_odoo_id_column( $column, $post_id = 0 ) {
		if ( 'erp7sync_odoo_id' !== $column ) {
			return;
		}

		$odoo_id = absint( get_post_meta( absint( $post_id ), '_odoo_product_id', true ) );

		if ( ! $odoo_id ) {
			echo '<span class="erp7sync-odoo-col erp7sync-odoo-col--none" aria-label="' . esc_attr__( 'Not linked to Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '">&mdash;</span>';
			return;
		}

		$url = function_exists( 'erp7sync_get_odoo_record_url' )
			? erp7sync_get_odoo_record_url( $odoo_id, 'product.template' )
			: '';

		/* translators: %d: Odoo product template id */
		$title = sprintf( __( 'Odoo product template #%d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $odoo_id );
		$label = '#' . $odoo_id;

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
	 * Give the Odoo column a width on the products list.
	 *
	 * WooCommerce assigns fixed widths to its own product columns (name 22%,
	 * sku 10%, price 10ch and so on), which leaves nothing for a column added
	 * afterwards: it collapsed to about one character wide, wrapping the header
	 * to "O d o o" down the page and spilling the id over the Stock column.
	 *
	 * Printed inline on this screen only rather than added to the plugin's
	 * stylesheet, which is enqueued on the settings pages and not here.
	 *
	 * @return void
	 */
	public function print_odoo_id_column_style() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'product' !== $screen->post_type ) {
			return;
		}

		echo '<style>.post-type-product .wp-list-table .column-erp7sync_odoo_id{width:9ch;white-space:nowrap}</style>';
	}
}
