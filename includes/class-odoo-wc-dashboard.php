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
		$recent_syncs = $this->get_recent_order_syncs();
		?>
		<div class="wc-odoo-dashboard">
			<?php
			// Service news, above the metrics.
			if ( function_exists( 'erp7sync_render_announcement_bar' ) ) {
				erp7sync_render_announcement_bar();
			}

			// Setup guidance: connecting Odoo is only step one — nothing syncs
			// until products, orders and customers are configured. Show what is
			// left, in order, with a direct link to each.
			if ( function_exists( 'erp7sync_setup_steps' ) ) :
				$erp7sync_steps     = erp7sync_setup_steps();
				$erp7sync_done      = array_values( array_filter( $erp7sync_steps, function ( $s ) { return ! empty( $s['done'] ); } ) );
				$erp7sync_pending   = array_values( array_filter( $erp7sync_steps, function ( $s ) { return empty( $s['done'] ); } ) );
				$erp7sync_total     = count( $erp7sync_steps );
				$erp7sync_done_n    = count( $erp7sync_done );
				$erp7sync_next      = $erp7sync_pending[0] ?? null;
				?>
				<details class="erp7sync-setup <?php echo $erp7sync_next ? '' : 'is-complete'; ?>" data-erp7sync-setup-state="<?php echo $erp7sync_next ? 'pending' : 'complete'; ?>" <?php echo $erp7sync_next ? 'open' : ''; ?>>
					<summary class="erp7sync-setup__head">
						<h2>
							<?php if ( $erp7sync_next ) : ?>
								<?php esc_html_e( 'Finish setting up your sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							<?php else : ?>
								<span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>
								<?php esc_html_e( 'Setup complete', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							<?php endif; ?>
						</h2>
						<span class="erp7sync-setup__intro">
							<?php if ( $erp7sync_next ) : ?>
								<?php
								printf(
									/* translators: 1: name of the next setup step, e.g. "Product sync" */
									esc_html__( 'Your store is connected to Odoo. Next, set up %1$s — nothing syncs until each area is configured.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
									'<strong>' . esc_html( $erp7sync_next['label'] ) . '</strong>'
								);
								?>
							<?php else : ?>
								<?php esc_html_e( 'Product, order and customer sync are all switched on. You can change any of these at any time.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							<?php endif; ?>
						</span>
						<span class="erp7sync-setup__count">
							<?php
							printf(
								/* translators: 1: number of sync areas switched on, 2: total areas */
								esc_html__( '%1$d of %2$d enabled', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
								(int) $erp7sync_done_n,
								(int) $erp7sync_total
							);
							?>
						</span>
						<span class="erp7sync-setup__chevron dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
					</summary>
					<ol class="erp7sync-setup__steps">
						<?php foreach ( $erp7sync_steps as $erp7sync_i => $erp7sync_step ) : ?>
							<li class="erp7sync-setup__step <?php echo ! empty( $erp7sync_step['done'] ) ? 'is-done' : ''; ?> <?php echo ( $erp7sync_next && $erp7sync_next['key'] === $erp7sync_step['key'] ) ? 'is-next' : ''; ?>">
								<span class="erp7sync-setup__marker" aria-hidden="true">
									<?php if ( ! empty( $erp7sync_step['done'] ) ) : ?>
										<span class="dashicons dashicons-yes"></span>
									<?php else : ?>
										<?php echo (int) ( $erp7sync_i + 1 ); ?>
									<?php endif; ?>
								</span>
								<span class="erp7sync-setup__body">
									<a href="<?php echo esc_url( $erp7sync_step['url'] ); ?>" class="erp7sync-setup__link"><?php echo esc_html( $erp7sync_step['label'] ); ?></a>
									<span class="erp7sync-setup__desc"><?php echo esc_html( $erp7sync_step['desc'] ); ?></span>
								</span>
								<span class="erp7sync-setup__action">
									<?php if ( ! empty( $erp7sync_step['done'] ) ) : ?>
										<a href="<?php echo esc_url( $erp7sync_step['url'] ); ?>" class="button button-small"><?php esc_html_e( 'Review', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></a>
									<?php else : ?>
										<a href="<?php echo esc_url( $erp7sync_step['url'] ); ?>" class="button button-primary button-small"><?php esc_html_e( 'Set up', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></a>
									<?php endif; ?>
								</span>
							</li>
						<?php endforeach; ?>
					</ol>
				</details>
			<?php endif; ?>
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

				<?php
				// Next scheduled run. Scheduled syncs are invisible otherwise: when
				// nothing appears to be happening there is no way to tell "waiting for
				// the next run" from "broken", which is the single most common reading
				// of a quiet sync screen.
				$erp7sync_next = $this->get_next_scheduled_sync();
				?>
				<div class="wc-odoo-stat-card">
					<div style="display: flex; align-items: center; justify-content: space-between;">
						<div>
							<h3 id="next-sync-time"><?php echo esc_html( $erp7sync_next['when'] ); ?></h3>
							<p>
								<?php esc_html_e( 'Next Scheduled Sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
								<?php if ( '' !== $erp7sync_next['detail'] ) : ?>
									<br /><small><?php echo esc_html( $erp7sync_next['detail'] ); ?></small>
								<?php endif; ?>
							</p>
						</div>
						<div class="wc-odoo-stat-icon" style="background: <?php echo esc_attr( $erp7sync_next['warn'] ? '#d63638' : '#2271b1' ); ?>;">
							<span class="dashicons <?php echo esc_attr( $erp7sync_next['warn'] ? 'dashicons-warning' : 'dashicons-calendar-alt' ); ?>" style="font-size: 24px;"></span>
						</div>
					</div>
				</div>
			</div>

			<?php $this->render_upgrade_card(); ?>

			<!-- Recent Order Syncs -->
			<div class="wc-odoo-table-container">
				<h3><?php esc_html_e( 'Recent Order Syncs', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h3>

				<table class="wp-list-table widefat fixed striped">
					<thead>
						<tr>
							<th style="width: 18%;"><?php esc_html_e( 'Date', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
							<th style="width: 17%;"><?php esc_html_e( 'Order', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
							<th style="width: 13%;"><?php esc_html_e( 'Status', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
							<th style="width: 20%;"><?php esc_html_e( 'Odoo Order', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
							<th style="width: 32%;"><?php esc_html_e( 'Message', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php if ( ! empty( $recent_syncs ) ) : ?>
							<?php foreach ( $recent_syncs as $sync ) : ?>
								<?php
								$erp7sync_row_order = wc_get_order( $sync->order_id );
								$erp7sync_odoo_url  = ( 'success' === $sync->sync_status && $sync->odoo_id )
									? erp7sync_get_odoo_record_url( $sync->odoo_id )
									: '';
								?>
								<tr>
									<td><?php echo esc_html( date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $sync->sync_date ) ) ); ?></td>
									<td>
										<?php if ( $erp7sync_row_order ) : ?>
											<a href="<?php echo esc_url( $erp7sync_row_order->get_edit_order_url() ); ?>">#<?php echo esc_html( $erp7sync_row_order->get_order_number() ); ?></a>
										<?php else : ?>
											#<?php echo esc_html( $sync->order_id ); ?>
										<?php endif; ?>
									</td>
									<td>
										<?php if ( 'success' === $sync->sync_status ) : ?>
											<span class="sync-status sync-status-success"><?php esc_html_e( 'Synced', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
										<?php else : ?>
											<span class="sync-status sync-status-error"><?php esc_html_e( 'Failed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
										<?php endif; ?>
									</td>
									<td>
										<?php if ( '' !== $erp7sync_odoo_url ) : ?>
											<a href="<?php echo esc_url( $erp7sync_odoo_url ); ?>" target="_blank" rel="noopener noreferrer">
												<?php
												/* translators: %d: Odoo sale order id */
												echo esc_html( sprintf( __( 'Sale order #%d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $sync->odoo_id ) );
												?>
												<span class="dashicons dashicons-external" aria-hidden="true"></span>
											</a>
										<?php elseif ( 'success' === $sync->sync_status && $sync->odoo_id ) : ?>
											<?php
											/* translators: %d: Odoo sale order id */
											echo esc_html( sprintf( __( 'Sale order #%d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $sync->odoo_id ) );
											?>
										<?php else : ?>
											&mdash;
										<?php endif; ?>
									</td>
									<td>
										<?php if ( 'error' === $sync->sync_status && '' !== $sync->error_message ) : ?>
											<span title="<?php echo esc_attr( $sync->error_message ); ?>"><?php echo esc_html( $this->truncate_message( $sync->error_message, 80 ) ); ?></span>
										<?php else : ?>
											&mdash;
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
						<?php else : ?>
							<tr>
								<td colspan="5" style="text-align: center; padding: 40px; vertical-align: middle;">
									<div style="display: block; width: 100%;">
										<div style="display: block; margin-bottom: 20px; line-height: 1;">
											<span class="dashicons dashicons-info" style="font-size: 48px; opacity: 0.3; display: inline-block; vertical-align: middle; line-height: 1;"></span>
										</div>
										<p style="margin: 0; padding: 0; color: #666; display: block; line-height: 1.5;"><?php esc_html_e( 'No order syncs recorded yet. Start syncing to see activity here.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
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
	/**
	 * Upgrade card shown to free stores between the stats and recent syncs:
	 * usage meters for the three monthly buckets + a CTA to the Plans tab.
	 */
	/**
	 * Soonest upcoming scheduled sync, described for the dashboard.
	 *
	 * WordPress has no real scheduler: due events only fire when someone loads a
	 * page. On a quiet store that can be a long time, and the sync screen then
	 * looks broken rather than idle. Reporting an overdue event as overdue —
	 * instead of a time that has already passed — is the difference between "it
	 * is waiting for traffic" and "something is wrong".
	 *
	 * @return array{when:string, detail:string, warn:bool}
	 */
	private function get_next_scheduled_sync() {
		// Data syncs only. erp7sync_process_queue is deliberately excluded: it runs
		// every minute, so it would always be the soonest and the card would read
		// "Queue drain, in 44 seconds" forever — never answering the question an
		// admin is actually asking, which is when their products and orders move.
		// That hook is used below as the health signal instead.
		$hooks = array(
			'erp7sync_sync_products'  => __( 'Product sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'erp7sync_sync_orders'    => __( 'Order sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'erp7sync_sync_stock'     => __( 'Stock sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'erp7sync_sync_customers' => __( 'Customer sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'erp7sync_sync_price'     => __( 'Price sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		);

		$soonest = 0;
		$label   = '';
		foreach ( $hooks as $hook => $hook_label ) {
			$ts = wp_next_scheduled( $hook );
			if ( ! $ts ) {
				continue;
			}
			if ( 0 === $soonest || $ts < $soonest ) {
				$soonest = (int) $ts;
				$label   = $hook_label;
			}
		}

		// The every-minute drain is the honest indicator of whether WordPress is
		// running scheduled work at all. If that is badly overdue, nothing else
		// will run on time either, whatever the next sync claims.
		$drain = wp_next_scheduled( 'erp7sync_process_queue' );
		if ( $drain && $drain < ( time() - 300 ) ) {
			return array(
				'when'   => __( 'Cron not running', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				/* translators: %s: how long the queue drain has been overdue */
				'detail' => sprintf(
					__( 'Queue drain overdue by %s — WordPress cron only runs when your site gets traffic, so scheduled syncs are stalled', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					human_time_diff( $drain, time() )
				),
				'warn'   => true,
			);
		}

		if ( 0 === $soonest ) {
			return array(
				'when'   => __( 'Not scheduled', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				'detail' => __( 'No sync is scheduled — save settings to reschedule', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				'warn'   => true,
			);
		}

		$now  = time();
		// wp_date(), not date_i18n(): wp_next_scheduled() returns a real Unix
		// timestamp, and date_i18n() expects one that already has the site offset
		// applied — feeding it a true UTC value prints UTC no matter what timezone
		// the store is set to.
		$time = wp_date( get_option( 'time_format' ), $soonest );

		// Overdue by more than a couple of minutes means the scheduler is not
		// running, not that the event is imminent.
		if ( $soonest < ( $now - 120 ) ) {
			return array(
				'when'   => __( 'Overdue', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				/* translators: 1: sync name, 2: how long it has been due */
				'detail' => sprintf(
					__( '%1$s due %2$s ago — WordPress cron only runs when your site gets traffic', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					$label,
					human_time_diff( $soonest, $now )
				),
				'warn'   => true,
			);
		}

		return array(
			'when' => $time,
			/* translators: 1: sync name, 2: time until it runs */
			'detail' => sprintf(
				__( '%1$s, in %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				$label,
				human_time_diff( $now, max( $soonest, $now ) )
			),
			'warn' => false,
		);
	}

	private function render_upgrade_card() {
		$usage   = function_exists( 'erp7sync_get_usage' ) ? erp7sync_get_usage() : null;
		$buckets = ( is_array( $usage ) && ! empty( $usage['buckets'] ) && is_array( $usage['buckets'] ) ) ? $usage['buckets'] : array();

		// Server usage verdict wins: a paid store reports unlimited buckets.
		// Only when usage is unavailable do we fall back to the local
		// subscription flag (which fails open when the validator is missing).
		if ( is_array( $usage ) ) {
			if ( ! empty( $usage['unlimited'] ) ) {
				return;
			}
		} elseif ( function_exists( 'erp7sync_has_active_subscription' ) && erp7sync_has_active_subscription() ) {
			return;
		}

		$bucket_labels = array(
			'orders'    => __( 'Orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'products'  => __( 'Products', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'customers' => __( 'Customers', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		);
		$plans_url = admin_url( 'admin.php?page=wc-odoo-settings&tab=features' );

		// Any exhausted bucket flips the card into the urgent variant.
		$erp7sync_exceeded = false;
		foreach ( $buckets as $erp7sync_check_bucket ) {
			if ( is_array( $erp7sync_check_bucket ) && isset( $erp7sync_check_bucket['remaining'] ) && 0 === (int) $erp7sync_check_bucket['remaining'] ) {
				$erp7sync_exceeded = true;
				break;
			}
		}
		?>
		<div class="erp7sync-dash-upsell<?php echo $erp7sync_exceeded ? ' erp7sync-dash-upsell--exceeded' : ''; ?>">
			<div class="erp7sync-dash-upsell__info">
				<span class="erp7sync-dash-upsell__eyebrow"><?php esc_html_e( 'Free plan', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
				<h3 class="erp7sync-dash-upsell__title">
					<?php
					if ( $erp7sync_exceeded ) {
						esc_html_e( 'Free limit reached — upgrade for unlimited sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
					} else {
						esc_html_e( 'Unlock unlimited syncing', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
					}
					?>
				</h3>
				<p class="erp7sync-dash-upsell__sub"><?php esc_html_e( 'The free plan includes 10 order, 10 product and 10 customer syncs each month. Go Pro for unlimited syncs plus inventory & price sync.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
				<ul class="erp7sync-dash-upsell__perks">
					<li><span class="dashicons dashicons-yes" aria-hidden="true"></span><?php esc_html_e( 'Unlimited orders, products & customers', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></li>
					<li><span class="dashicons dashicons-yes" aria-hidden="true"></span><?php esc_html_e( 'Inventory & price sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></li>
					<li><span class="dashicons dashicons-yes" aria-hidden="true"></span><?php esc_html_e( 'Priority support', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></li>
				</ul>
			</div>
			<?php if ( ! empty( $buckets ) ) : ?>
				<div class="erp7sync-dash-upsell__meters">
					<?php foreach ( $bucket_labels as $erp7sync_bucket_key => $erp7sync_bucket_label ) : ?>
						<?php
						if ( empty( $buckets[ $erp7sync_bucket_key ] ) || ! is_array( $buckets[ $erp7sync_bucket_key ] ) ) {
							continue;
						}
						$erp7sync_b_used  = isset( $buckets[ $erp7sync_bucket_key ]['used'] ) ? (int) $buckets[ $erp7sync_bucket_key ]['used'] : 0;
						$erp7sync_b_limit = isset( $buckets[ $erp7sync_bucket_key ]['limit'] ) ? (int) $buckets[ $erp7sync_bucket_key ]['limit'] : 10;
						$erp7sync_b_pct   = $erp7sync_b_limit > 0 ? min( 100, round( ( $erp7sync_b_used / $erp7sync_b_limit ) * 100 ) ) : 0;
						?>
						<div class="erp7sync-dash-upsell__meter">
							<div class="erp7sync-dash-upsell__meter-head">
								<span><?php echo esc_html( $erp7sync_bucket_label ); ?></span>
								<span><?php echo esc_html( $erp7sync_b_used . '/' . $erp7sync_b_limit ); ?></span>
							</div>
							<div class="erp7sync-dash-upsell__meter-track" role="progressbar" aria-valuenow="<?php echo esc_attr( $erp7sync_b_used ); ?>" aria-valuemin="0" aria-valuemax="<?php echo esc_attr( $erp7sync_b_limit ); ?>" aria-label="<?php echo esc_attr( $erp7sync_bucket_label ); ?>">
								<div class="erp7sync-dash-upsell__meter-fill <?php echo $erp7sync_b_used >= $erp7sync_b_limit ? 'is-full' : ( $erp7sync_b_pct >= 70 ? 'is-warn' : '' ); ?>" style="width: <?php echo esc_attr( $erp7sync_b_pct ); ?>%;"></div>
							</div>
						</div>
					<?php endforeach; ?>
					<p class="erp7sync-dash-upsell__meter-note"><?php esc_html_e( 'Used this month', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
				</div>
			<?php endif; ?>
			<div class="erp7sync-dash-upsell__cta">
				<a href="<?php echo esc_url( function_exists( 'erp7sync_upgrade_cta_href' ) ? erp7sync_upgrade_cta_href( $plans_url ) : $plans_url ); ?>" class="button button-hero erp7sync-dash-upsell__btn"><?php echo esc_html( function_exists( 'erp7sync_upgrade_cta_label' ) ? erp7sync_upgrade_cta_label( __( 'Upgrade to Pro', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) : __( 'Upgrade to Pro', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?></a>
				<span class="erp7sync-dash-upsell__trust">
					<span class="dashicons dashicons-lock" aria-hidden="true"></span>
					<?php esc_html_e( 'Secure checkout via Stripe', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
				</span>
				<a class="erp7sync-dash-upsell__proof" href="https://apps.shopify.com/odoo-integrator" target="_blank" rel="noopener noreferrer">
					<img src="<?php echo esc_url( ERP7SYNC_PLUGIN_URL . 'assets/images/shopify-app-icon.png' ); ?>" alt="" width="20" height="20" />
					<span aria-hidden="true">★★★★★</span>
					<?php esc_html_e( 'Rated 5.0 on the Shopify App Store', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					<span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
				</a>
			</div>
		</div>
		<?php
	}

	private function get_stats() {
		global $wpdb;

		// Match the canonical key and the legacy alias — current writes use
		// _erp7sync_synced; orders synced by older versions carry _odoo_synced.
		if ( erp7sync_is_hpos_enabled() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$orders_synced = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(DISTINCT order_id) FROM {$wpdb->prefix}wc_orders_meta
                    WHERE meta_key IN ( %s, %s ) AND meta_value = %s",
					'_erp7sync_synced',
					'_odoo_synced',
					'yes'
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$orders_synced = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(DISTINCT pm.post_id) FROM {$wpdb->postmeta} pm
                    INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
                    WHERE pm.meta_key IN ( %s, %s ) AND pm.meta_value = %s
                    AND p.post_type = %s",
					'_erp7sync_synced',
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
	 * Get the most recent order syncs (successes and failures) from order meta.
	 *
	 * Each row carries structured ids for both link targets: the WC order id
	 * and the Odoo sale order id (`_erp7sync_order_id`). Canonical and legacy
	 * (`_odoo_*`) meta keys are both matched so orders synced by older plugin
	 * versions still appear.
	 *
	 * @param int $limit Maximum number of rows.
	 * @return array Array of objects { order_id, odoo_id, error_message, sync_date, sync_status }.
	 */
	private function get_recent_order_syncs( $limit = 10 ) {
		global $wpdb;

		// Meta keys, canonical + legacy alias per group.
		$keys = array(
			'synced_date' => array( '_erp7sync_synced_date', erp7sync_legacy_meta_key( '_erp7sync_synced_date' ) ),
			'error_date'  => array( '_erp7sync_sync_error_date', erp7sync_legacy_meta_key( '_erp7sync_sync_error_date' ) ),
			'odoo_id'     => array( '_erp7sync_order_id', erp7sync_legacy_meta_key( '_erp7sync_order_id' ) ),
			'error_msg'   => array( '_erp7sync_sync_error', erp7sync_legacy_meta_key( '_erp7sync_sync_error' ) ),
		);
		$in = static function ( $group ) use ( $keys ) {
			return "'" . implode( "', '", array_map( 'esc_sql', $keys[ $group ] ) ) . "'";
		};
		$all_keys = "{$in('synced_date')}, {$in('error_date')}, {$in('odoo_id')}, {$in('error_msg')}";

		$pivots = "
			MAX(CASE WHEN m.meta_key IN ( {$in('synced_date')} ) THEN m.meta_value END) AS synced_date,
			MAX(CASE WHEN m.meta_key IN ( {$in('error_date')} ) THEN m.meta_value END) AS error_date,
			MAX(CASE WHEN m.meta_key IN ( {$in('odoo_id')} ) THEN m.meta_value END) AS odoo_id,
			MAX(CASE WHEN m.meta_key IN ( {$in('error_msg')} ) THEN m.meta_value END) AS error_message";
		$order_limit = "
			HAVING synced_date IS NOT NULL OR error_date IS NOT NULL
			ORDER BY GREATEST(COALESCE(synced_date, '0000-00-00'), COALESCE(error_date, '0000-00-00')) DESC
			LIMIT %d";

		if ( erp7sync_is_hpos_enabled() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Read-only dashboard query; key lists are escaped literals from the plugin's own meta-key map.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT o.id AS order_id, {$pivots}
					FROM {$wpdb->prefix}wc_orders o
					INNER JOIN {$wpdb->prefix}wc_orders_meta m ON m.order_id = o.id
					WHERE o.type = 'shop_order' AND m.meta_key IN ( {$all_keys} )
					GROUP BY o.id
					{$order_limit}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$limit
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Read-only dashboard query; key lists are escaped literals from the plugin's own meta-key map.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT p.ID AS order_id, {$pivots}
					FROM {$wpdb->posts} p
					INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID
					WHERE p.post_type = 'shop_order' AND m.meta_key IN ( {$all_keys} )
					GROUP BY p.ID
					{$order_limit}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$limit
				)
			);
		}

		if ( ! is_array( $rows ) ) {
			return array();
		}

		$syncs = array();
		foreach ( $rows as $row ) {
			$synced_ts = ! empty( $row->synced_date ) ? strtotime( (string) $row->synced_date ) : 0;
			$error_ts  = ! empty( $row->error_date ) ? strtotime( (string) $row->error_date ) : 0;

			// The most recent event wins: a fresh error outranks an old success
			// (success clears error meta, but pre-migration rows may hold both).
			$is_error = $error_ts > 0 && $error_ts >= $synced_ts;

			$syncs[] = (object) array(
				'order_id'      => (int) $row->order_id,
				'odoo_id'       => absint( $row->odoo_id ),
				'error_message' => (string) $row->error_message,
				'sync_date'     => $is_error ? (string) $row->error_date : (string) $row->synced_date,
				'sync_status'   => $is_error ? 'error' : 'success',
			);
		}

		return $syncs;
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

