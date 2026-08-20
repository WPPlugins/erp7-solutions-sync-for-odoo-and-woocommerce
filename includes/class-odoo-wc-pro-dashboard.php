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

		// "x / y products synced" has to compare like with like.
		//
		// The denominator used to be "products carrying any plugin meta", which
		// is not the catalogue — it grew as products synced, so both halves moved
		// at once and the ratio never meant much. The numerator counted only
		// _odoo_synced, which only the PRODUCT importer writes; products linked
		// by order import carry _erp7sync_* instead and were missing from it. A
		// store could show "99 / 663" while 663 products held an Odoo id.
		//
		// Now: how many of the store's products are linked to Odoo, out of every
		// product that is meant to be. Products explicitly excluded from sync are
		// left out of both halves — they are not pending work.
		$excluded_sql = "SELECT ex.post_id FROM {$wpdb->postmeta} ex
			WHERE ex.meta_key = '_exclude_from_odoo' AND ex.meta_value = 'yes'";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$products_total = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$wpdb->posts} p
			WHERE p.post_type = 'product' AND p.post_status = 'publish'
			AND p.ID NOT IN ( {$excluded_sql} )"
		);

		// Linked = has an Odoo id under either key the plugin has used. Order
		// import writes _erp7sync_product_id, product import _odoo_product_id.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$products_synced = (int) $wpdb->get_var(
			"SELECT COUNT(DISTINCT pm.post_id)
			FROM {$wpdb->postmeta} pm
			INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
			WHERE pm.meta_key IN ( '_odoo_product_id', '_erp7sync_product_id' )
			AND pm.meta_value <> '' AND pm.meta_value <> '0'
			AND p.post_type = 'product' AND p.post_status = 'publish'
			AND p.ID NOT IN ( {$excluded_sql} )"
		);

		// A product can be linked while the catalogue count lags (a draft, say);
		// never render more synced than total.
		$products_synced = min( $products_synced, $products_total );
		$products_linked = $products_synced;

		// Products the queue could not sync. Without this the card reads as
		// "everything is fine, just not finished yet" while rows sit failed —
		// the ratio alone cannot distinguish work still to do from work that
		// gave up. Counted per product, not per row: a product that failed on
		// import and again on export is one product to look at.
		$products_failed = 0;
		if ( class_exists( 'ERP7Sync_Api_Queue' ) ) {
			$erp7sync_queue_table = $wpdb->prefix . 'odoo_api_queue';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$erp7sync_queue_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $erp7sync_queue_table ) );
			if ( $erp7sync_queue_exists === $erp7sync_queue_table ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$products_failed = (int) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT COUNT(DISTINCT COALESCE(
							JSON_UNQUOTE( JSON_EXTRACT( payload, '$.product_id' ) ),
							JSON_UNQUOTE( JSON_EXTRACT( payload, '$.template_id' ) ),
							id
						))
						FROM {$erp7sync_queue_table}
						WHERE status = %s AND type IN ( %s, %s )",
						ERP7Sync_Api_Queue::STATUS_FAILED,
						ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT,
						ERP7Sync_Api_Queue::TYPE_PRODUCT_EXPORT
					)
				);
			}
		}

		// Make the card add up: the two numbers should read as one sentence —
		// "1010 of 1015 synced, 5 failed" — rather than a ratio and a footnote
		// that seem to contradict each other.
		//
		// Whichever is lower wins. A store mid-import shows what is actually
		// linked (500 / 1015 stays 500, not 1015 minus nothing), and a finished
		// one has its failures subtracted instead of reporting a clean sweep.
		if ( $products_failed > 0 ) {
			$products_synced = min( $products_linked, max( 0, $products_total - $products_failed ) );
		}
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
					<?php if ( $products_failed > 0 ) : ?>
						<p class="wc-odoo-stat-failed">
							<a href="<?php echo esc_url( add_query_arg( array( 'page' => 'wc-odoo-settings', 'tab' => 'logs', 'log_type' => 'failed' ), admin_url( 'admin.php' ) ) ); ?>">
								<?php
								printf(
									/* translators: %s: number of products that failed to sync */
									esc_html( _n( '%s failed', '%s failed', $products_failed, 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ),
									esc_html( number_format_i18n( $products_failed ) )
								);
								?>
							</a>
						</p>
					<?php endif; ?>
				</div>
				<div class="wc-odoo-stat-icon inventory">
					<span class="dashicons dashicons-products" style="font-size: 24px;"></span>
				</div>
			</div>
		</div>
		<?php
	}
}
