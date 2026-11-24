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
		add_action( 'wp_ajax_erp7sync_unlink_product', array( $this, 'ajax_unlink_product' ) );
	}

	/**
	 * AJAX: remove one product's Odoo link.
	 *
	 * @return void
	 */
	public function ajax_unlink_product() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
		if ( function_exists( 'erp7sync_ajax_deny_unless_feature' ) ) {
			erp7sync_ajax_deny_unless_feature( 'products' );
		}
		if ( ! function_exists( 'erp7sync_unlink_product_from_odoo' ) ) {
			wp_send_json_error( array( 'message' => __( 'Unlink helper unavailable.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified above.
		$product_id = isset( $_POST['product_id'] ) ? absint( wp_unslash( $_POST['product_id'] ) ) : 0;

		$result = erp7sync_unlink_product_from_odoo( $product_id );

		if ( ! $result['ok'] ) {
			$messages = array(
				'busy'          => __( 'A product or inventory sync is running. Wait for it to finish, or press Stop, then try again.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				'not_a_product' => __( 'That product could not be found.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			);
			wp_send_json_error(
				array(
					'message' => isset( $messages[ $result['reason'] ] ) ? $messages[ $result['reason'] ] : __( 'The Odoo link could not be removed.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'code'    => $result['reason'],
				)
			);
		}

		$message = sprintf(
			/* translators: %d: number of variations */
			__( 'Odoo link removed, with %d variation(s). Run a product import to link it again — until you do, it receives no stock or price from Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			(int) $result['variations']
		);
		if ( ! empty( $result['skuless'] ) ) {
			$message .= ' ' . sprintf(
				/* translators: %d: number of variations with no SKU */
				__( '%d variation(s) have no SKU and cannot be linked again automatically.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				count( $result['skuless'] )
			);
		}

		wp_send_json_success( array_merge( $result, array( 'message' => $message ) ) );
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

			<?php
			// Shown only when there is a link to remove. A wrong Odoo id points
			// this product's stock, price and order lines at a different record
			// in Odoo, and the right id cannot be worked out here — so the fix
			// is to forget it and let the next import match on SKU.
			$erp7sync_has_link = ( '' !== (string) $odoo_template_id && '0' !== (string) $odoo_template_id )
				|| ( '' !== (string) $odoo_variant_id && '0' !== (string) $odoo_variant_id );
			if ( $erp7sync_has_link && current_user_can( 'manage_options' ) ) :
				?>
				<hr style="margin: 12px 0;">
				<p>
					<button type="button" class="button button-link-delete" id="erp7sync-unlink-product"
						data-product="<?php echo esc_attr( (int) $post->ID ); ?>">
						<?php esc_html_e( 'Remove Odoo link', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</button>
					<span id="erp7sync-unlink-status" style="display:block; margin-top: 6px;"></span>
				</p>
				<p class="description" style="color: #646970;">
					<?php esc_html_e( 'Use this when the Odoo id above is wrong. The product keeps everything imported from Odoo, and is linked again by the next product import, which matches on SKU.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
				</p>
				<script>
				jQuery( function ( $ ) {
					$( '#erp7sync-unlink-product' ).on( 'click', function () {
						var $btn = $( this ), $out = $( '#erp7sync-unlink-status' );
						// Named consequences, not "are you sure?". The second
						// sentence is the one merchants need: an unlinked
						// product stops receiving stock until they import.
						if ( ! window.confirm( <?php echo wp_json_encode( __( 'Remove this product\'s link to Odoo?\n\nIt will stop receiving stock and price from Odoo until you run a product import, which will link it again by SKU.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?> ) ) {
							return;
						}
						$btn.prop( 'disabled', true );
						$out.text( <?php echo wp_json_encode( __( 'Removing…', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?> );
						$.post( ajaxurl, {
							action: 'erp7sync_unlink_product',
							// Minted here rather than read from window.erp7sync_ajax:
							// that object is localised only on the plugin's own
							// settings page (the enqueue returns early unless the
							// hook contains wc-odoo-settings), so on the product
							// screen it does not exist and every call would come
							// back -1.
							nonce: <?php echo wp_json_encode( wp_create_nonce( 'erp7sync_nonce' ) ); ?>,
							product_id: $btn.data( 'product' )
						} ).done( function ( res ) {
							if ( res && res.success && res.data ) {
								$out.text( res.data.message || '' );
								$btn.remove();
							} else {
								$out.text( ( res && res.data && res.data.message ) || <?php echo wp_json_encode( __( 'The Odoo link could not be removed.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?> );
								$btn.prop( 'disabled', false );
							}
						} ).fail( function () {
							$out.text( <?php echo wp_json_encode( __( 'The Odoo link could not be removed.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?> );
							$btn.prop( 'disabled', false );
						} );
					} );
				} );
				</script>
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
