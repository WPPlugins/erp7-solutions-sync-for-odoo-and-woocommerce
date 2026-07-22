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

		$logger->info( sprintf( 'Queue: Importing product template %d from Odoo', $this->product_template_id ), 'queue' );

		// Check if product already exists
		$args = array(
			'limit' => 1,
			'meta_query' => array(
				array(
					'key' => '_odoo_product_id',
					'value' => $this->product_template_id,
					'compare' => '=',
				),
			),
			'return' => 'ids',
		);
		$existing_products = wc_get_products( $args );

		if ( ! empty( $existing_products ) ) {
			$logger->info( sprintf( 'Queue: Product template %d already exists, skipping', $this->product_template_id ), 'queue' );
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

		if ( $variants_count > 0 ) {
			$logger->info( sprintf( 'Queue: Successfully imported product template %d -> WC Product %d with %d variant(s)', $this->product_template_id, $wc_product_id, $variants_count ), 'queue' );
		} else {
			$logger->info( sprintf( 'Queue: Successfully imported product template %d -> WC Product %d', $this->product_template_id, $wc_product_id ), 'queue' );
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
			sprintf( 'Queue: Failed to import product template %d: %s', $this->product_template_id, $exception->getMessage() ),
			'queue'
		);
	}
}

// Legacy class name for unserialize BC.
class_alias( 'ERP7Sync_Import_Single_Product_Job', 'Import_Single_Product_Job' );
