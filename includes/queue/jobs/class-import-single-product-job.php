<?php
/**
 * Import Single Product Job
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Import Single Product Job
 */
class ERP7Sync_Import_Single_Product_Job extends ERP7Sync_Job {

	/**
	 * Odoo product template ID
	 *
	 * @var int
	 */
	protected $product_template_id;

	/**
	 * Constructor
	 *
	 * @param int $product_template_id Odoo product template ID.
	 */
	public function __construct( $product_template_id ) {
		$this->product_template_id = absint( $product_template_id );
	}

	/**
	 * Handle the job
	 *
	 * @return array|WP_Error
	 */
	public function handle() {
		$logger = new ERP7Sync_Logger();
		$api = new ERP7Sync_API();

		$logger->info( sprintf( erp7sync_log_text( 'Queue: Importing product template %d from Odoo' ), $this->product_template_id ), 'queue' );

		// Check if product already exists.
		//
		// get_posts(), not wc_get_products(): WC_Product_Query only understands
		// the keys it maps itself and silently DROPS a raw meta_query, so this
		// check returned the newest products in the store for every template id.
		// The first product in the catalogue therefore matched every queued
		// import, and each one was skipped as "already exists" against a product
		// it had nothing to do with — after the first, queued imports did nothing.
		//
		// post_status 'any' because get_posts() defaults to 'publish' and a
		// draft or private product still owns its Odoo link.
		$existing_products = get_posts(
			array(
				'post_type'      => 'product',
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Indexed lookup by Odoo id; this is the link.
					array(
						'key'     => '_odoo_product_id',
						'value'   => $this->product_template_id,
						'compare' => '=',
					),
				),
			)
		);

		if ( ! empty( $existing_products ) ) {
			$logger->info( sprintf( erp7sync_log_text( 'Queue: Product template %d already exists, skipping' ), $this->product_template_id ), 'queue' );
			return array( 'skipped' => true, 'product_id' => $existing_products[0] );
		}

		// Fetch product from Odoo (using import_product which returns formatted response)
		$product_response = $api->import_product( $this->product_template_id );

		if ( is_wp_error( $product_response ) ) {
			throw new Exception( esc_html( sprintf( 'Failed to fetch product from Odoo: %s', $product_response->get_error_message() ) ) );
		}

		if ( ! isset( $product_response['success'] ) || ! $product_response['success'] || ! isset( $product_response['data'] ) ) {
			$reason = isset( $product_response['message'] ) ? $product_response['message'] : 'Invalid product data response';
			throw new Exception( esc_html( sprintf( 'Invalid product data from Odoo: %s', $reason ) ) );
		}

		// Same gate as the order job: outside admin/cron/REST this class is not
		// loaded, and `new` on a missing class is an Error, not an Exception.
		if ( ! erp7sync_ensure_class( 'ERP7Sync_Product_Sync' ) ) {
			throw new Exception( esc_html__( 'Product import is unavailable: the product sync class could not be loaded.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		// Import the product to WooCommerce
		$product_sync = new ERP7Sync_Product_Sync();
		$wc_product_id = $product_sync->import_from_odoo( $product_response['data'] );

		if ( is_wp_error( $wc_product_id ) ) {
			throw new Exception( esc_html( sprintf( 'Failed to import product: %s', $wc_product_id->get_error_message() ) ) );
		}

		if ( ! $wc_product_id || ! is_numeric( $wc_product_id ) ) {
			throw new Exception( 'Product import returned no valid product ID' );
		}

		// Check if variants were created
		$variants_count = 0;
		$variants_count = (int) get_post_meta( $wc_product_id, '_odoo_variants_created', true );

		// Logged as activity, not info: info rows are dropped unless the store
		// turns on debug logging, so an import that worked left no trace on the
		// Sync Logs screen. Only the failures persisted, which made a healthy
		// run read as a wall of problems and gave the store owner no record of
		// what actually synced — the case the 'activity' level exists for.
		if ( $variants_count > 0 ) {
			$logger->activity(
				sprintf(
					/* translators: 1: product name, 2: WooCommerce product id, 3: number of variations */
					__( 'Product imported from Odoo: %1$s → WooCommerce #%2$d, with %3$d variation(s).', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					get_the_title( $wc_product_id ),
					$wc_product_id,
					$variants_count
				),
				'product-import'
			);
		} else {
			$logger->activity(
				sprintf(
					/* translators: 1: product name, 2: WooCommerce product id */
					__( 'Product imported from Odoo: %1$s → WooCommerce #%2$d.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					get_the_title( $wc_product_id ),
					$wc_product_id
				),
				'product-import'
			);
		}

		return array(
			'product_id' => $wc_product_id,
			'template_id' => $this->product_template_id,
		);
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
			sprintf( erp7sync_log_text( 'Queue: Failed to import product template %d: %s' ), $this->product_template_id, $exception->getMessage() ),
			'queue'
		);
	}
}

// Legacy class name for unserialize BC.
class_alias( 'ERP7Sync_Import_Single_Product_Job', 'Import_Single_Product_Job' );
