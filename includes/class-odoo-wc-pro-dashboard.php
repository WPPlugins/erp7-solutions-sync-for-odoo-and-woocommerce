<?php
/**
 * Pro dashboard stat cards (products / customers).
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ERP7Sync_Pro_Dashboard {

	public function __construct() {
		add_action( 'erp7sync_dashboard_stat_cards', array( $this, 'render_stat_cards' ) );
	}

	/**
	 * @param array $stats Stats from Lite (orders/last_sync). Product/customer computed here.
	 */
	public function render_stat_cards( $stats ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$products_total = $wpdb->get_var(
			"SELECT COUNT(DISTINCT pm.post_id)
            FROM {$wpdb->postmeta} pm
            INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
            WHERE pm.meta_key IN ('_odoo_product_id', '_odoo_synced', '_exclude_from_odoo')
            AND p.post_type = 'product'"
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$products_synced = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*)
                FROM {$wpdb->postmeta} pm
                INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
                WHERE pm.meta_key = %s AND pm.meta_value = %s
                AND p.post_type = 'product'",
				'_odoo_synced',
				'yes'
			)
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$customers_synced = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->usermeta}
                WHERE meta_key = %s AND meta_value = %s",
				'_odoo_synced',
				'yes'
			)
		);
		?>
		<div class="wc-odoo-stat-card">
			<div style="display: flex; align-items: center; justify-content: space-between;">
				<div>
					<h3 id="total-customers-synced"><?php echo esc_html( (string) $customers_synced ); ?></h3>
					<p><?php esc_html_e( 'Total Customers Synced', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
				</div>
				<div class="wc-odoo-stat-icon customers">
					<span class="dashicons dashicons-groups" style="font-size: 24px;"></span>
				</div>
			</div>
		</div>
		<div class="wc-odoo-stat-card">
			<div style="display: flex; align-items: center; justify-content: space-between;">
				<div>
					<h3 id="total-products-synced"><?php echo esc_html( (string) (int) $products_synced . ' / ' . (int) $products_total ); ?></h3>
					<p><?php esc_html_e( 'Products Synced', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
				</div>
				<div class="wc-odoo-stat-icon inventory">
					<span class="dashicons dashicons-products" style="font-size: 24px;"></span>
				</div>
			</div>
		</div>
		<?php
	}
}
