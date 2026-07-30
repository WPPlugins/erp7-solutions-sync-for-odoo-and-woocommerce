<?php
/**
 * Dashboard Class
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Dashboard Class
 *
 * Handles rendering of the ERP7 Sync dashboard.
 */
class ERP7Sync_Dashboard {

	/**
	 * Render the dashboard page.
	 */
	public function render() {
		$connection_status = ERP7Sync_Connection_Validator::get_connection_status();
		$is_connected = $connection_status['is_valid'] ?? false;
		
		// Redirect to connection tab if not connected (safeguard)
		if ( ! $is_connected ) {
			wp_safe_redirect( admin_url( 'admin.php?page=wc-odoo-settings&tab=connection' ) );
			exit;
		}
		
		$stats = $this->get_stats();
		$recent_syncs = $this->get_recent_sync_history();
		?>
		<div class="wc-odoo-dashboard">
			<!-- Statistics Cards -->
			<div class="wc-odoo-stats-container">
				<div class="wc-odoo-stat-card">
					<div style="display: flex; align-items: center; justify-content: space-between;">
						<div>
							<h3 id="total-orders-synced"><?php echo esc_html( $stats['orders']['synced'] ); ?></h3>
							<p><?php esc_html_e( 'Total Orders Synced', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</div>
						<div class="wc-odoo-stat-icon">
							<span class="dashicons dashicons-cart" style="font-size: 24px;"></span>
						</div>
					</div>
				</div>

				<?php do_action( 'erp7sync_dashboard_stat_cards', $stats ); ?>

				<div class="wc-odoo-stat-card">
					<div style="display: flex; align-items: center; justify-content: space-between;">
						<div>
							<h3 id="last-sync-time"><?php echo esc_html( $stats['last_sync'] ); ?></h3>
							<p><?php esc_html_e( 'Last Sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</div>
						<div class="wc-odoo-stat-icon" style="background: #ff6b35;">
							<span class="dashicons dashicons-clock" style="font-size: 24px;"></span>
						</div>
					</div>
				</div>
			</div>

			<!-- Order Sync History -->
			<div class="wc-odoo-table-container">
				<h3><?php esc_html_e( 'Order Sync History', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h3>
				
				<table class="wp-list-table widefat fixed striped">
					<thead>
						<tr>
							<th style="width: 20%;"><?php esc_html_e( 'Date & Time', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
							<th style="width: 15%;"><?php esc_html_e( 'Type', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
							<th style="width: 20%;"><?php esc_html_e( 'Object', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
							<th style="width: 15%;"><?php esc_html_e( 'Status', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
							<th style="width: 30%;"><?php esc_html_e( 'Message', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php if ( ! empty( $recent_syncs ) ) : ?>
							<?php foreach ( $recent_syncs as $sync ) : ?>
								<tr>
									<td><?php echo esc_html( $sync->log_time ); ?></td>
									<td><span class="sync-type-badge sync-type-<?php echo esc_attr( $sync->log_context ); ?>"><?php echo esc_html( ucfirst( $sync->log_context ) ); ?></span></td>
									<td><?php echo esc_html( $this->format_log_context( $sync ) ); ?></td>
									<td><span class="sync-status sync-status-<?php echo esc_attr( $sync->log_type ); ?>"><?php echo esc_html( ucfirst( $sync->log_type ) ); ?></span></td>
									<td><?php echo esc_html( $this->truncate_message( $sync->log_message, 80 ) ); ?></td>
								</tr>
							<?php endforeach; ?>
						<?php else : ?>
							<tr>
								<td colspan="5" style="text-align: center; padding: 40px; vertical-align: middle;">
									<div style="display: block; width: 100%;">
										<div style="display: block; margin-bottom: 20px; line-height: 1;">
											<span class="dashicons dashicons-info" style="font-size: 48px; opacity: 0.3; display: inline-block; vertical-align: middle; line-height: 1;"></span>
										</div>
										<p style="margin: 0; padding: 0; color: #666; display: block; line-height: 1.5;"><?php esc_html_e( 'No sync history available yet. Start syncing to see activity here.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
									</div>
								</td>
							</tr>
						<?php endif; ?>
					</tbody>
				</table>

				<?php if ( ! empty( $recent_syncs ) ) : ?>
					<div style="margin-top: 15px; text-align: right;">
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-odoo-settings&tab=logs' ) ); ?>" class="button">
							<?php esc_html_e( 'View All Logs', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</a>
					</div>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Get dashboard statistics.
	 *
	 * @return array Statistics array with products, orders, customers, and last_sync.
	 */
	private function get_stats() {
		global $wpdb;

		if ( erp7sync_is_hpos_enabled() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$orders_synced = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(DISTINCT order_id) FROM {$wpdb->prefix}wc_orders_meta
                    WHERE meta_key = %s AND meta_value = %s",
					'_odoo_synced',
					'yes'
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$orders_synced = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->postmeta} pm
                    INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
                    WHERE pm.meta_key = %s AND pm.meta_value = %s
                    AND p.post_type = %s",
					'_odoo_synced',
					'yes',
					'shop_order'
				)
			);
		}

		// Get last sync time — only from actual sync activity (orders, products,
		// customers, inventory). Connection tests, cache refreshes, and bootstrap
		// logs must not count: a freshly connected store has never synced.
		$sync_contexts = apply_filters(
			'erp7sync_dashboard_sync_log_contexts',
			array(
				'order',
				'order-import',
				'order-export',
				'product',
				'product-import',
				'product-export',
				'customer',
				'customer-import',
				'customer-export',
				'inventory',
				'stock',
				'price',
			)
		);
		$log_table            = esc_sql( erp7sync_db_table( 'odoo_logs' ) );
		$context_placeholders = implode( ', ', array_fill( 0, count( $sync_contexts ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Read-only query on the plugin's own escaped log table; placeholders built from a fixed list.
		$last_sync_time = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT MAX(log_time) FROM `{$log_table}` WHERE log_type != 'debug' AND log_context IN ( {$context_placeholders} )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$sync_contexts
			)
		);
		$last_sync = $last_sync_time
			? human_time_diff( strtotime( $last_sync_time ), current_time( 'timestamp' ) ) . ' ' . __( 'ago', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
			: __( 'Never', 'erp7-solutions-sync-for-odoo-and-woocommerce' );

		return array(
			'orders' => array(
				'synced' => (int) $orders_synced,
			),
			'last_sync' => $last_sync,
		);
	}

	/**
	 * Get recent sync history from logs.
	 *
	 * @return array Array of recent log entries.
	 */
	private function get_recent_sync_history() {
		global $wpdb;
		$table = esc_sql( erp7sync_db_table( 'odoo_logs' ) );

		// Order activity spans several log contexts ('order' for export,
		// 'order-import' for imports, plus order lines under 'queue'); a strict
		// context='order' filter left this table empty while syncs were clearly
		// happening. Skip debug rows — they are noise at dashboard altitude.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Read-only dashboard query on the plugin's own escaped log table.
		$logs = $wpdb->get_results(
			"SELECT log_time, log_type, log_context, log_message
			FROM `{$table}`
			WHERE log_context IN ( 'order', 'order-import', 'order-export' )
			AND log_type != 'debug'
			ORDER BY log_time DESC
			LIMIT 10"
		);

		return is_array( $logs ) ? $logs : array();
	}

	/**
	 * Format log context for display.
	 *
	 * @param object $log Log object.
	 * @return string Formatted context string.
	 */
	private function format_log_context( $log ) {
		$context = ucfirst( $log->log_context );

		// Try to extract ID from message.
		if ( preg_match( '/#(\d+)/', $log->log_message, $matches ) ) {
			return $context . ' #' . $matches[1];
		}

		return $context;
	}

	/**
	 * Truncate message to specified length.
	 *
	 * @param string $message Message to truncate.
	 * @param int    $length Maximum length.
	 * @return string Truncated message.
	 */
	private function truncate_message( $message, $length = 80 ) {
		if ( strlen( $message ) <= $length ) {
			return $message;
		}

		return substr( $message, 0, $length ) . '...';
	}
}

