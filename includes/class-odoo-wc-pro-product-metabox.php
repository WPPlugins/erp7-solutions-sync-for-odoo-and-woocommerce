<?php
/**
 * Pro product metabox (Odoo sync status / exclude).
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Product metabox for catalog sync.
 */
class ERP7Sync_Pro_Product_Metabox {

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'add_meta_boxes', array( $this, 'add_product_metabox' ) );
		add_action( 'save_post_product', array( $this, 'save_product_metabox' ), 10, 2 );
		add_action( 'save_post_product_variation', array( $this, 'save_product_metabox' ), 10, 2 );
	}

	/**
	 * Add product metabox
	 *
	 * @since 1.0.0
	 */
	public function add_product_metabox() {
		add_meta_box(
			'erp7sync_product',
			__( 'Odoo Connector', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			array( $this, 'render_product_metabox' ),
			array( 'product', 'product_variation' ),
			'side',
			'high'
		);
	}

	/**
	 * Render product metabox
	 *
	 * @param WP_Post $post Post object.
	 */
	public function render_product_metabox( $post ) {
		wp_nonce_field( 'erp7sync_product_metabox', 'erp7sync_product_nonce' );

		$exclude = get_post_meta( $post->ID, '_exclude_from_odoo', true );
		$synced = get_post_meta( $post->ID, '_odoo_synced', true );
		$synced_date = get_post_meta( $post->ID, '_odoo_synced_date', true );
		$odoo_template_id = get_post_meta( $post->ID, '_odoo_product_id', true );
		$odoo_variant_id  = get_post_meta( $post->ID, '_odoo_variation_id', true );

		?>
		<div class="wc-odoo-product-metabox">
			<p>
				<label>
					<input type="checkbox" name="_exclude_from_odoo" value="yes" <?php checked( $exclude, 'yes' ); ?> />
					<?php esc_html_e( 'Exclude from Odoo sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
				</label>
			</p>

			<?php if ( $odoo_template_id !== '' && $odoo_template_id !== null && (string) $odoo_template_id !== '0' ) : ?>
				<p class="description" style="margin: 8px 0;">
					<strong><?php esc_html_e( 'Odoo product (template)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>:</strong><br />
					<code><?php echo esc_html( (string) $odoo_template_id ); ?></code>
				</p>
			<?php endif; ?>

			<?php if ( $odoo_variant_id !== '' && $odoo_variant_id !== null && (string) $odoo_variant_id !== '0' ) : ?>
				<p class="description" style="margin: 8px 0;">
					<strong><?php esc_html_e( 'Odoo variant (product)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>:</strong><br />
					<code><?php echo esc_html( (string) $odoo_variant_id ); ?></code>
				</p>
			<?php endif; ?>

			<?php if ( ( $odoo_template_id === '' || $odoo_template_id === null || (string) $odoo_template_id === '0' ) && ( $odoo_variant_id === '' || $odoo_variant_id === null || (string) $odoo_variant_id === '0' ) ) : ?>
				<p class="description" style="margin: 8px 0; color: #646970;">
					<?php esc_html_e( 'No Odoo product ID linked yet.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
				</p>
			<?php endif; ?>
			
			<?php if ( 'yes' === $synced ) : ?>
				<p class="sync-status success">
					<span class="dashicons dashicons-yes-alt"></span>
					<?php esc_html_e( 'Synced', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					<?php if ( $synced_date ) : ?>
						<br><small><?php echo esc_html( $synced_date ); ?></small>
					<?php endif; ?>
				</p>
			<?php else : ?>
				<p class="sync-status pending">
					<span class="dashicons dashicons-warning"></span>
					<?php esc_html_e( 'Not synced', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Save product metabox
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post Post object.
	 */
	public function save_product_metabox( $post_id, $post ) {
		// Verify nonce.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified below
		if ( ! isset( $_POST['erp7sync_product_nonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['erp7sync_product_nonce'] ) ), 'erp7sync_product_metabox' ) ) {
			return;
		}

		// Check autosave.
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		// Check permissions.
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		// Save exclude setting.
		if ( isset( $_POST['_exclude_from_odoo'] ) ) {
			update_post_meta( $post_id, '_exclude_from_odoo', 'yes' );
		} else {
			delete_post_meta( $post_id, '_exclude_from_odoo' );
		}
	}

}
