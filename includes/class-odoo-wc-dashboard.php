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
	 * Rows per page the order table offers; the first is the default.
	 */
	const PAGE_SIZES = array( 10, 25, 50 );

	/**
	 * Render the dashboard page.
	 */
	public function render() {
		$connection_status = ERP7Sync_Connection_Validator::get_connection_status();
		$is_connected = $connection_status['is_valid'] ?? false;
		
		// Redirect to connection tab if not connected (safeguard)
		if ( ! $is_connected ) {
			wp_safe_redirect( erp7sync_admin_tab_url( 'settings', 'connection' ) );
			exit;
		}
		
		$stats = $this->get_stats();
		$erp7sync_view = $this->get_order_sync_view();
		$erp7sync_kpis = $this->get_kpis();
		?>
		<div class="wc-odoo-dashboard">
			<?php
			// Service news, above the metrics.
			if ( function_exists( 'erp7sync_render_announcement_bar' ) ) {
				erp7sync_render_announcement_bar();
			}

			// The review ask, under the news rather than above it: the service
			// has something to tell this store, and we have a favour to ask.
			if ( function_exists( 'erp7sync_render_review_prompt' ) ) {
				erp7sync_render_review_prompt();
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
					<?php
					// One pill per area rather than a row each. The descriptions and
					// the Set up / Review buttons collapse into the pill itself: the
					// whole chip is the link, and its state carries the action, so
					// three configured areas take one line instead of a stacked list.
					// The description survives as the accessible name, which is where
					// it belongs once the visible text is just the label.
					?>
					<ul class="erp7sync-setup__pills">
						<?php foreach ( $erp7sync_steps as $erp7sync_i => $erp7sync_step ) : ?>
							<?php
							$erp7sync_is_done = ! empty( $erp7sync_step['done'] );
							$erp7sync_is_next = $erp7sync_next && $erp7sync_next['key'] === $erp7sync_step['key'];
							$erp7sync_action  = $erp7sync_is_done
								? __( 'Review', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
								: __( 'Set up', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
							?>
							<li class="erp7sync-setup__pill-item">
								<a href="<?php echo esc_url( $erp7sync_step['url'] ); ?>"
								   class="erp7sync-setup__pill <?php echo $erp7sync_is_done ? 'is-done' : ''; ?> <?php echo $erp7sync_is_next ? 'is-next' : ''; ?>"
								   title="<?php echo esc_attr( $erp7sync_step['desc'] ); ?>"
								   aria-label="<?php echo esc_attr( sprintf( '%1$s — %2$s. %3$s', $erp7sync_step['label'], $erp7sync_action, $erp7sync_step['desc'] ) ); ?>">
									<span class="erp7sync-setup__marker" aria-hidden="true">
										<?php if ( $erp7sync_is_done ) : ?>
											<span class="dashicons dashicons-yes"></span>
										<?php else : ?>
											<?php echo (int) ( $erp7sync_i + 1 ); ?>
										<?php endif; ?>
									</span>
									<span class="erp7sync-setup__pill-label"><?php echo esc_html( $erp7sync_step['label'] ); ?></span>
									<?php if ( ! $erp7sync_is_done ) : ?>
										<span class="erp7sync-setup__pill-cta"><?php echo esc_html( $erp7sync_action ); ?></span>
									<?php endif; ?>
								</a>
							</li>
						<?php endforeach; ?>
					</ul>
				</details>
			<?php endif; ?>
			<?php
			// Soonest data sync, or a warning when WordPress is not running scheduled work.
			$erp7sync_next_run    = $this->get_next_scheduled_sync();
			$erp7sync_failed_url  = $this->dashboard_url( $erp7sync_view, array( 'status' => 'failed', 's' => '', 'paged' => 1 ) );
			$erp7sync_date_format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
			$erp7sync_attempts_30 = $erp7sync_kpis['synced_30'] + $erp7sync_kpis['failed_30'];
			?>
			<div class="erp7sync-dash">
				<div class="erp7sync-dash__kpis">
					<div class="erp7sync-dash__kpi">
						<p class="erp7sync-dash__kpi-label"><?php esc_html_e( 'Total Orders Synced', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						<p class="erp7sync-dash__kpi-value" id="total-orders-synced"><?php echo esc_html( number_format_i18n( $erp7sync_kpis['synced'] ) ); ?></p>
					</div>

					<div class="erp7sync-dash__kpi">
						<p class="erp7sync-dash__kpi-label"><?php esc_html_e( 'Failed Orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						<p class="erp7sync-dash__kpi-value<?php echo $erp7sync_kpis['failed'] > 0 ? ' is-bad' : ''; ?>" id="total-orders-failed">
							<?php echo esc_html( number_format_i18n( $erp7sync_kpis['failed'] ) ); ?>
							<?php if ( $erp7sync_kpis['failed'] > 0 ) : ?>
								<span class="erp7sync-dash__kpi-note"><a href="<?php echo esc_url( $erp7sync_failed_url ); ?>"><?php esc_html_e( 'View in Not Synced', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></a></span>
							<?php endif; ?>
						</p>
					</div>

					<div class="erp7sync-dash__kpi">
						<p class="erp7sync-dash__kpi-label"><?php esc_html_e( 'Sync Success Rate', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						<p class="erp7sync-dash__kpi-value">
							<?php if ( $erp7sync_attempts_30 > 0 ) : ?>
								<?php echo esc_html( number_format_i18n( floor( ( $erp7sync_kpis['synced_30'] / $erp7sync_attempts_30 ) * 100 ) ) . '%' ); ?>
								<span class="erp7sync-dash__kpi-note">
									<?php
									printf(
										/* translators: 1: orders synced, 2: orders attempted */
										esc_html__( '%1$s of %2$s · last 30 days', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
										esc_html( number_format_i18n( $erp7sync_kpis['synced_30'] ) ),
										esc_html( number_format_i18n( $erp7sync_attempts_30 ) )
									);
									?>
								</span>
							<?php else : ?>
								&mdash;
								<span class="erp7sync-dash__kpi-note"><?php esc_html_e( 'No orders sent in the last 30 days', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							<?php endif; ?>
						</p>
					</div>

					<div class="erp7sync-dash__kpi">
						<p class="erp7sync-dash__kpi-label"><?php esc_html_e( 'Last Order Synced', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						<p class="erp7sync-dash__kpi-value">
							<?php if ( '' !== $erp7sync_kpis['last_synced'] && strtotime( $erp7sync_kpis['last_synced'] ) ) : ?>
								<?php echo esc_html( date_i18n( $erp7sync_date_format, strtotime( $erp7sync_kpis['last_synced'] ) ) ); ?>
							<?php else : ?>
								<?php esc_html_e( 'Never', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							<?php endif; ?>
						</p>
					</div>

					<div class="erp7sync-dash__kpi">
						<p class="erp7sync-dash__kpi-label"><?php esc_html_e( 'Inventory Last Synced', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						<p class="erp7sync-dash__kpi-value">
							<?php if ( '' !== $erp7sync_kpis['inventory_last'] && strtotime( $erp7sync_kpis['inventory_last'] ) ) : ?>
								<?php echo esc_html( date_i18n( $erp7sync_date_format, strtotime( $erp7sync_kpis['inventory_last'] ) ) ); ?>
							<?php else : ?>
								<?php esc_html_e( 'Not yet', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
								<span class="erp7sync-dash__kpi-note">
									<?php
									if ( function_exists( 'erp7sync_can_use_feature' ) && ! erp7sync_can_use_feature( 'inventory' ) ) {
										esc_html_e( 'Inventory sync needs a paid plan', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
									} else {
										esc_html_e( 'Shown after the next inventory run', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
									}
									?>
								</span>
							<?php endif; ?>
						</p>
					</div>

					<?php
					// Products Synced and Customers Synced tiles.
					do_action( 'erp7sync_dashboard_stat_cards', $stats );
					?>

					<div class="erp7sync-dash__kpi">
						<p class="erp7sync-dash__kpi-label"><?php esc_html_e( 'Next Scheduled Sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						<p class="erp7sync-dash__kpi-value<?php echo $erp7sync_next_run['warn'] ? ' is-bad' : ''; ?>" id="next-sync-time">
							<?php echo esc_html( $erp7sync_next_run['when'] ); ?>
							<?php if ( '' !== $erp7sync_next_run['detail'] ) : ?>
								<span class="erp7sync-dash__kpi-note"><?php echo esc_html( $erp7sync_next_run['detail'] ); ?></span>
							<?php endif; ?>
						</p>
					</div>
				</div>

				<?php $this->render_upgrade_card(); ?>

				<?php
				$erp7sync_from = $erp7sync_view['total'] > 0 ? ( ( $erp7sync_view['paged'] - 1 ) * $erp7sync_view['per'] ) + 1 : 0;
				$erp7sync_to   = min( $erp7sync_view['total'], $erp7sync_view['paged'] * $erp7sync_view['per'] );
				$erp7sync_tabs = array(
					'all'    => __( 'All', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'synced' => __( 'Synced', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'failed' => __( 'Not Synced', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				);
				?>
				<div class="erp7sync-dash__orders" id="erp7sync-order-syncs">
					<div class="erp7sync-dash__toolbar">
						<form class="erp7sync-dash__toolbar-left" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) . '#erp7sync-order-syncs' ); ?>">
							<?php foreach ( $this->view_args( $erp7sync_view, array( 'per' => null, 'paged' => null ) ) as $erp7sync_arg => $erp7sync_value ) : ?>
								<input type="hidden" name="<?php echo esc_attr( $erp7sync_arg ); ?>" value="<?php echo esc_attr( $erp7sync_value ); ?>" />
							<?php endforeach; ?>
							<label for="erp7sync-dash-per"><?php esc_html_e( 'Show', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
							<select id="erp7sync-dash-per" class="erp7sync-dash__per" name="erp7sync_per">
								<?php foreach ( self::PAGE_SIZES as $erp7sync_size ) : ?>
									<option value="<?php echo esc_attr( $erp7sync_size ); ?>" <?php selected( $erp7sync_view['per'], $erp7sync_size ); ?>><?php echo esc_html( $erp7sync_size ); ?></option>
								<?php endforeach; ?>
							</select>
							<noscript><button type="submit" class="erp7sync-dash__btn"><?php esc_html_e( 'Apply', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></button></noscript>
							<span class="erp7sync-dash__showing">
								<?php
								if ( $erp7sync_view['total'] > 0 ) {
									printf(
										/* translators: 1: first row shown, 2: last row shown, 3: total orders */
										esc_html( _n( 'Showing %1$s–%2$s of %3$s order', 'Showing %1$s–%2$s of %3$s orders', $erp7sync_view['total'], 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ),
										esc_html( number_format_i18n( $erp7sync_from ) ),
										esc_html( number_format_i18n( $erp7sync_to ) ),
										esc_html( number_format_i18n( $erp7sync_view['total'] ) )
									);
								} else {
									esc_html_e( 'No orders to show', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
								}
								?>
							</span>
						</form>
						<div class="erp7sync-dash__actions">
							<button type="button" class="erp7sync-dash__btn" data-erp7sync-export>
								<span class="dashicons dashicons-upload" aria-hidden="true"></span>
								<?php esc_html_e( 'Export Orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</button>
							<a class="erp7sync-dash__btn is-primary" href="<?php echo esc_url( $this->dashboard_url( $erp7sync_view ) ); ?>">
								<span class="dashicons dashicons-update" aria-hidden="true"></span>
								<?php esc_html_e( 'Refresh', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</a>
						</div>
					</div>

					<div class="erp7sync-dash__notice" role="status" aria-live="polite" hidden></div>

					<div class="erp7sync-dash__tabs-row">
						<nav class="erp7sync-dash__tabs" aria-label="<?php esc_attr_e( 'Filter orders by sync status', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>">
							<?php foreach ( $erp7sync_tabs as $erp7sync_tab_key => $erp7sync_tab_label ) : ?>
								<?php $erp7sync_is_current = $erp7sync_tab_key === $erp7sync_view['status']; ?>
								<a class="erp7sync-dash__tab<?php echo $erp7sync_is_current ? ' is-active' : ''; ?>"
								   href="<?php echo esc_url( $this->dashboard_url( $erp7sync_view, array( 'status' => $erp7sync_tab_key, 'paged' => 1 ) ) ); ?>"
								   <?php echo $erp7sync_is_current ? 'aria-current="page"' : ''; ?>>
									<?php echo esc_html( $erp7sync_tab_label ); ?>
									<span class="erp7sync-dash__tab-count"><?php echo esc_html( number_format_i18n( $erp7sync_view['counts'][ $erp7sync_tab_key ] ) ); ?></span>
								</a>
							<?php endforeach; ?>
						</nav>
						<div class="erp7sync-dash__tools">
							<form class="erp7sync-dash__search" id="erp7sync-dash-search-form" method="get" role="search" action="<?php echo esc_url( admin_url( 'admin.php' ) . '#erp7sync-order-syncs' ); ?>" <?php echo '' === $erp7sync_view['search'] ? 'hidden' : ''; ?>>
								<?php foreach ( $this->view_args( $erp7sync_view, array( 's' => null, 'paged' => null ) ) as $erp7sync_arg => $erp7sync_value ) : ?>
									<input type="hidden" name="<?php echo esc_attr( $erp7sync_arg ); ?>" value="<?php echo esc_attr( $erp7sync_value ); ?>" />
								<?php endforeach; ?>
								<label class="screen-reader-text" for="erp7sync-dash-search"><?php esc_html_e( 'Search orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
								<input type="search" id="erp7sync-dash-search" name="erp7sync_s" value="<?php echo esc_attr( $erp7sync_view['search'] ); ?>" placeholder="<?php esc_attr_e( 'Order or Odoo number', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>" />
								<button type="submit" class="erp7sync-dash__btn"><?php esc_html_e( 'Search', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></button>
								<?php if ( '' !== $erp7sync_view['search'] ) : ?>
									<a class="erp7sync-dash__btn" href="<?php echo esc_url( $this->dashboard_url( $erp7sync_view, array( 's' => '', 'paged' => 1 ) ) ); ?>"><?php esc_html_e( 'Clear', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></a>
								<?php endif; ?>
							</form>
							<button type="button" class="erp7sync-dash__icon-btn" data-erp7sync-search-toggle aria-controls="erp7sync-dash-search-form" aria-expanded="<?php echo '' === $erp7sync_view['search'] ? 'false' : 'true'; ?>" title="<?php esc_attr_e( 'Search', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>">
								<span class="dashicons dashicons-search" aria-hidden="true"></span>
								<span class="screen-reader-text"><?php esc_html_e( 'Search orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</button>
							<?php
							$erp7sync_sort_label = 'desc' === $erp7sync_view['order']
								? __( 'Newest first — show oldest first', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
								: __( 'Oldest first — show newest first', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
							?>
							<a class="erp7sync-dash__icon-btn" href="<?php echo esc_url( $this->dashboard_url( $erp7sync_view, array( 'order' => 'desc' === $erp7sync_view['order'] ? 'asc' : 'desc', 'paged' => 1 ) ) ); ?>" title="<?php echo esc_attr( $erp7sync_sort_label ); ?>">
								<span class="dashicons dashicons-sort" aria-hidden="true"></span>
								<span class="screen-reader-text"><?php echo esc_html( $erp7sync_sort_label ); ?></span>
							</a>
						</div>
					</div>

					<?php $this->render_order_table( $erp7sync_view, $erp7sync_date_format ); ?>

					<div class="erp7sync-dash__pager">
						<a class="erp7sync-dash__logs-link" href="<?php echo esc_url( erp7sync_admin_tab_url( 'health', 'logs' ) ); ?>"><?php esc_html_e( 'View all logs', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></a>
						<?php if ( $erp7sync_view['pages'] > 1 ) : ?>
							<?php
							$erp7sync_has_prev = $erp7sync_view['paged'] > 1;
							$erp7sync_has_next = $erp7sync_view['paged'] < $erp7sync_view['pages'];
							?>
							<nav class="erp7sync-dash__pager-nav" aria-label="<?php esc_attr_e( 'Order pages', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>">
								<a class="erp7sync-dash__icon-btn<?php echo $erp7sync_has_prev ? '' : ' is-disabled'; ?>" href="<?php echo esc_url( $this->dashboard_url( $erp7sync_view, array( 'paged' => max( 1, $erp7sync_view['paged'] - 1 ) ) ) ); ?>" <?php echo $erp7sync_has_prev ? '' : 'aria-disabled="true" tabindex="-1"'; ?>>
									<span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span>
									<span class="screen-reader-text"><?php esc_html_e( 'Previous page', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
								</a>
								<span>
									<?php
									printf(
										/* translators: 1: current page, 2: number of pages */
										esc_html__( 'Page %1$s of %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
										esc_html( number_format_i18n( $erp7sync_view['paged'] ) ),
										esc_html( number_format_i18n( $erp7sync_view['pages'] ) )
									);
									?>
								</span>
								<a class="erp7sync-dash__icon-btn<?php echo $erp7sync_has_next ? '' : ' is-disabled'; ?>" href="<?php echo esc_url( $this->dashboard_url( $erp7sync_view, array( 'paged' => min( $erp7sync_view['pages'], $erp7sync_view['paged'] + 1 ) ) ) ); ?>" <?php echo $erp7sync_has_next ? '' : 'aria-disabled="true" tabindex="-1"'; ?>>
									<span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span>
									<span class="screen-reader-text"><?php esc_html_e( 'Next page', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
								</a>
							</nav>
						<?php endif; ?>
					</div>
				</div>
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
			// Imports run on schedules of their own. Without them a store whose
			// only schedule was an import read "Not scheduled", and saving the
			// settings changed nothing (QA BUG-19).
			'erp7sync_import_orders'    => __( 'Order import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'erp7sync_import_customers' => __( 'Customer import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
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

	/**
	 * Free access granted by support: what the store has, and until when.
	 *
	 * Deliberately quiet while there is time left and insistent in the last
	 * week, which is when the date starts to matter to the merchant.
	 *
	 * @param int $until Timestamp the grant runs out.
	 */
	private function render_comp_access_card( $until ) {
		$days    = erp7sync_comp_access_days_left( $until );
		$ending  = $days <= 7;
		$plans_url = admin_url( 'admin.php?page=wc-odoo-settings&tab=features' );
		?>
		<div class="erp7sync-dash-upsell erp7sync-dash-upsell--comp<?php echo $ending ? ' erp7sync-dash-upsell--comp-ending' : ''; ?>">
			<div class="erp7sync-dash-upsell__info">
				<span class="erp7sync-dash-upsell__eyebrow"><?php esc_html_e( 'Free access', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
				<h3 class="erp7sync-dash-upsell__title">
					<?php
					printf(
						/* translators: %s: the date the granted free access ends */
						esc_html__( 'Every paid feature, free until %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						esc_html( erp7sync_comp_access_date( $until ) )
					);
					?>
				</h3>
				<p class="erp7sync-dash-upsell__sub">
					<?php
					printf(
						/* translators: %d: whole days of free access left */
						esc_html( _n( '%d day left. Subscribe before it ends to keep unlimited syncing, inventory and price sync.', '%d days left. Subscribe before it ends to keep unlimited syncing, inventory and price sync.', $days, 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ),
						(int) $days
					);
					?>
				</p>
			</div>
			<div class="erp7sync-dash-upsell__cta">
				<a class="button button-primary" href="<?php echo esc_url( $plans_url ); ?>">
					<?php esc_html_e( 'See plans', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
				</a>
			</div>
		</div>
		<?php
	}

	private function render_upgrade_card() {
		$usage   = function_exists( 'erp7sync_get_usage' ) ? erp7sync_get_usage() : null;
		$buckets = ( is_array( $usage ) && ! empty( $usage['buckets'] ) && is_array( $usage['buckets'] ) ) ? $usage['buckets'] : array();

		// Server usage verdict wins: a paid store reports unlimited buckets.
		// Only when usage is unavailable do we fall back to the local
		// subscription flag (which fails open when the validator is missing).
		if ( is_array( $usage ) ) {
			if ( ! empty( $usage['unlimited'] ) ) {
				// Unlimited because support granted it, not because the store is
				// paying: the upsell stays away, but the dashboard says when the
				// access ends. Without this the first sign of the grant running
				// out is a store back on the free allowance, wondering why.
				$erp7sync_uc_comp = function_exists( 'erp7sync_comp_access_until' ) ? erp7sync_comp_access_until( $usage ) : 0;
				if ( $erp7sync_uc_comp > 0 ) {
					$this->render_comp_access_card( $erp7sync_uc_comp );
				}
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
				<p class="erp7sync-dash-upsell__sub">
					<?php
					$erp7sync_uc_allowance = erp7sync_free_plan_allowance();
					if ( is_array( $erp7sync_uc_allowance ) ) {
						printf(
							/* translators: %s: the free monthly allowance, e.g. "10 orders, 10 products and 10 customers" */
							esc_html__( 'The free plan includes %s synced each month. Go Pro for unlimited syncs plus inventory & price sync.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
							esc_html( erp7sync_free_plan_allowance_phrase( $erp7sync_uc_allowance ) )
						);
					} else {
						esc_html_e( 'The free plan includes a monthly allowance of orders, products and customers. Go Pro for unlimited syncs plus inventory & price sync.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
					}
					?>
				</p>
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
				<?php $erp7sync_proof = function_exists( 'erp7sync_social_proof' ) ? erp7sync_social_proof() : array( 'enabled' => false ); ?>
				<?php if ( ! empty( $erp7sync_proof['enabled'] ) ) : ?>
				<a class="erp7sync-dash-upsell__proof" href="<?php echo esc_url( $erp7sync_proof['url'] ); ?>" target="_blank" rel="noopener noreferrer">
					<img src="<?php echo esc_url( ERP7SYNC_PLUGIN_URL . 'assets/images/shopify-app-icon.png' ); ?>" alt="" width="20" height="20" />
					<span aria-hidden="true">★★★★★</span>
					<?php
					printf(
						/* translators: 1: star rating, e.g. 5.0; 2: store name, e.g. Shopify App Store */
						esc_html__( 'Rated %1$s on the %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						esc_html( number_format_i18n( (float) $erp7sync_proof['rating'], 1 ) ),
						esc_html( $erp7sync_proof['badge'] )
					);
					?>
					<span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
				</a>
				<?php endif; ?>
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

		$last_sync = function_exists( 'erp7sync_get_last_sync_label' )
			? erp7sync_get_last_sync_label()
			: __( 'Never', 'erp7-solutions-sync-for-odoo-and-woocommerce' );

		// Which sync produced that timestamp. "58 minutes ago" alone cannot
		// distinguish a full product import from a single order going up.
		$last_sync_event = function_exists( 'erp7sync_get_last_sync_context_label' )
			? erp7sync_get_last_sync_context_label()
			: '';

		return array(
			'orders' => array(
				'synced' => (int) $orders_synced,
			),
			'last_sync' => $last_sync,
			'last_sync_event' => $last_sync_event,
		);
	}

	/**
	 * The order table: one row per order that synced or failed.
	 *
	 * @param array  $erp7sync_view        Result of get_order_sync_view().
	 * @param string $erp7sync_date_format Date and time format for the date cells.
	 */
	private function render_order_table( array $erp7sync_view, $erp7sync_date_format ) {
		?>
		<div class="erp7sync-dash__table-wrap">
			<table class="erp7sync-dash__table">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Order', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Odoo Order', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Order Date', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Last Sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Sync Status', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Action', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $erp7sync_view['rows'] ) ) : ?>
						<tr>
							<td colspan="6" class="erp7sync-dash__empty">
								<?php
								if ( '' !== $erp7sync_view['search'] ) {
									/* translators: %s: the search text */
									echo esc_html( sprintf( __( 'No orders match “%s”.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $erp7sync_view['search'] ) );
								} elseif ( 'failed' === $erp7sync_view['status'] ) {
									esc_html_e( 'No failed orders. Every order sent to Odoo got there.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
								} elseif ( 'synced' === $erp7sync_view['status'] ) {
									esc_html_e( 'No orders have synced yet.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
								} else {
									esc_html_e( 'No order syncs recorded yet. Orders appear here once they are sent to Odoo or imported from it.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
								}
								?>
							</td>
						</tr>
					<?php else : ?>
						<?php foreach ( $erp7sync_view['rows'] as $erp7sync_row ) : ?>
							<?php
							$erp7sync_row_order = wc_get_order( (int) $erp7sync_row->order_id );
							$erp7sync_is_failed = 'failed' === $erp7sync_row->status;
							$erp7sync_odoo_id   = absint( $erp7sync_row->odoo_id );
							// Odoo's own reference — S00042, or WC-40244 when the
							// store sends its WooCommerce number. The row id is a
							// database key that appears nowhere in Odoo's interface,
							// so it was a number nobody could look up. Older orders
							// were exported before the reference was recorded and
							// still fall back to it.
							$erp7sync_odoo_name = $erp7sync_row_order
								? (string) erp7sync_get_order_meta( $erp7sync_row_order, '_erp7sync_order_name', true )
								: '';
							$erp7sync_odoo_label = '' !== $erp7sync_odoo_name
								? $erp7sync_odoo_name
								: ( $erp7sync_odoo_id ? '#' . $erp7sync_odoo_id : '' );
							$erp7sync_odoo_url  = $erp7sync_odoo_id ? erp7sync_get_odoo_record_url( $erp7sync_odoo_id ) : '';
							// When the order was sent to Odoo, or last failed to be. The order's
							// own date has a column of its own: with one column headed "Date",
							// November orders exported in December read as December orders,
							// outside a store's export date range.
							$erp7sync_row_date  = $erp7sync_is_failed ? (string) $erp7sync_row->error_date : (string) $erp7sync_row->synced_date;
							$erp7sync_created   = $erp7sync_row_order ? $erp7sync_row_order->get_date_created() : null;
							$erp7sync_number    = $erp7sync_row_order ? $erp7sync_row_order->get_order_number() : (string) $erp7sync_row->order_id;
							$erp7sync_error     = (string) $erp7sync_row->error_message;
							?>
							<tr>
								<td>
									<?php if ( $erp7sync_row_order ) : ?>
										<a class="erp7sync-dash__order" href="<?php echo esc_url( $erp7sync_row_order->get_edit_order_url() ); ?>">#<?php echo esc_html( $erp7sync_number ); ?></a>
									<?php else : ?>
										#<?php echo esc_html( $erp7sync_number ); ?>
									<?php endif; ?>
								</td>
								<td>
									<?php if ( '' !== $erp7sync_odoo_url ) : ?>
										<a class="erp7sync-dash__odoo" href="<?php echo esc_url( $erp7sync_odoo_url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $erp7sync_odoo_label ); ?></a>
									<?php elseif ( $erp7sync_odoo_id ) : ?>
										<span class="erp7sync-dash__odoo"><?php echo esc_html( $erp7sync_odoo_label ); ?></span>
									<?php else : ?>
										<span class="erp7sync-dash__odoo">&mdash;</span>
									<?php endif; ?>
								</td>
								<td class="erp7sync-dash__date">
									<?php echo $erp7sync_created ? esc_html( $erp7sync_created->date_i18n( $erp7sync_date_format ) ) : '&mdash;'; ?>
								</td>
								<td class="erp7sync-dash__date">
									<?php echo strtotime( $erp7sync_row_date ) ? esc_html( date_i18n( $erp7sync_date_format, strtotime( $erp7sync_row_date ) ) ) : '&mdash;'; ?>
								</td>
								<td>
									<div class="erp7sync-dash__status">
										<?php if ( $erp7sync_is_failed ) : ?>
											<span class="erp7sync-dash__badge is-failed"><?php esc_html_e( 'Failed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
											<?php if ( '' !== $erp7sync_error ) : ?>
												<span class="dashicons dashicons-warning erp7sync-dash__err" title="<?php echo esc_attr( $erp7sync_error ); ?>" aria-hidden="true"></span>
												<span class="screen-reader-text"><?php echo esc_html( $erp7sync_error ); ?></span>
											<?php endif; ?>
										<?php else : ?>
											<span class="erp7sync-dash__badge is-success"><?php esc_html_e( 'Synced', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
										<?php endif; ?>
										<?php if ( absint( $erp7sync_row->invoice_id ) ) : ?>
											<span class="erp7sync-dash__tag"><?php esc_html_e( 'Invoiced', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
										<?php endif; ?>
									</div>
								</td>
								<td>
									<div class="erp7sync-dash__row-actions">
										<?php if ( $erp7sync_row_order ) : ?>
											<a class="erp7sync-dash__icon-btn" href="<?php echo esc_url( $erp7sync_row_order->get_edit_order_url() ); ?>" title="<?php esc_attr_e( 'Open in WooCommerce', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>">
												<span class="dashicons dashicons-cart" aria-hidden="true"></span>
												<span class="screen-reader-text">
													<?php
													/* translators: %s: WooCommerce order number */
													echo esc_html( sprintf( __( 'Open order #%s in WooCommerce', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $erp7sync_number ) );
													?>
												</span>
											</a>
										<?php endif; ?>
										<?php if ( '' !== $erp7sync_odoo_url ) : ?>
											<a class="erp7sync-dash__icon-btn" href="<?php echo esc_url( $erp7sync_odoo_url ); ?>" target="_blank" rel="noopener noreferrer" title="<?php esc_attr_e( 'Open in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>">
												<span class="dashicons dashicons-external" aria-hidden="true"></span>
												<span class="screen-reader-text"><?php esc_html_e( 'Open in Odoo (opens in a new tab)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
											</a>
										<?php endif; ?>
										<?php if ( $erp7sync_is_failed && $erp7sync_row_order ) : ?>
											<button type="button" class="erp7sync-dash__icon-btn" data-erp7sync-retry="<?php echo esc_attr( (int) $erp7sync_row->order_id ); ?>" title="<?php esc_attr_e( 'Retry export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>">
												<span class="dashicons dashicons-controls-repeat" aria-hidden="true"></span>
												<span class="screen-reader-text">
													<?php
													/* translators: %s: WooCommerce order number */
													echo esc_html( sprintf( __( 'Retry export of order #%s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $erp7sync_number ) );
													?>
												</span>
											</button>
										<?php endif; ?>
									</div>
								</td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Every order that has synced or failed, one row each, as a derived table.
	 *
	 * An order's sync state is spread over several meta rows, each under the
	 * current key or its legacy _odoo_* alias. Pivoting them in one place gives
	 * the tiles, the tab counts and the table a single definition of "synced"
	 * and "failed", so the numbers on the page cannot disagree with each other.
	 *
	 * The latest event wins: an error newer than the last success is a failure
	 * (success deletes the error meta, but rows written before that may hold
	 * both).
	 *
	 * @return string SQL selecting order_id, synced_date, error_date, odoo_id,
	 *                error_message, invoice_id, status and event_date.
	 */
	private function order_sync_derived_sql() {
		global $wpdb;

		$groups = array(
			'synced_date'   => '_erp7sync_synced_date',
			'error_date'    => '_erp7sync_sync_error_date',
			'odoo_id'       => '_erp7sync_order_id',
			'error_message' => '_erp7sync_sync_error',
			'invoice_id'    => '_erp7sync_invoice_id',
		);

		$all_keys = array();
		$pivots   = array();
		foreach ( $groups as $alias => $key ) {
			$keys       = array_filter( array( $key, erp7sync_legacy_meta_key( $key ) ) );
			$list       = "'" . implode( "', '", array_map( 'esc_sql', $keys ) ) . "'";
			$all_keys[] = $list;
			// NULLIF: an empty meta value means "not set", not a date of ''.
			$pivots[] = "NULLIF( MAX( CASE WHEN m.meta_key IN ( {$list} ) THEN m.meta_value END ), '' ) AS {$alias}";
		}
		$all_keys = implode( ', ', $all_keys );
		$pivots   = implode( ', ', $pivots );

		if ( erp7sync_is_hpos_enabled() ) {
			$grouped = "SELECT o.id AS order_id, {$pivots}
				FROM {$wpdb->prefix}wc_orders o
				INNER JOIN {$wpdb->prefix}wc_orders_meta m ON m.order_id = o.id
				WHERE o.type = 'shop_order' AND o.status <> 'trash' AND m.meta_key IN ( {$all_keys} )
				GROUP BY o.id
				HAVING synced_date IS NOT NULL OR error_date IS NOT NULL";
		} else {
			$grouped = "SELECT p.ID AS order_id, {$pivots}
				FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID
				WHERE p.post_type = 'shop_order' AND p.post_status <> 'trash' AND m.meta_key IN ( {$all_keys} )
				GROUP BY p.ID
				HAVING synced_date IS NOT NULL OR error_date IS NOT NULL";
		}

		return "SELECT g.*,
				CASE WHEN g.error_date IS NOT NULL AND g.error_date >= COALESCE( g.synced_date, '' ) THEN 'failed' ELSE 'synced' END AS status,
				GREATEST( COALESCE( g.synced_date, '' ), COALESCE( g.error_date, '' ) ) AS event_date
			FROM ( {$grouped} ) g";
	}

	/**
	 * The order table as the URL describes it: tab, search, sort, page size, page.
	 *
	 * Everything lives in GET parameters, so each view has a link, Refresh keeps
	 * it, and the table works without JavaScript.
	 *
	 * @return array{rows:array, total:int, counts:array, status:string, search:string, order:string, per:int, paged:int, pages:int}
	 */
	private function get_order_sync_view() {
		global $wpdb;

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only view filters.
		$status = isset( $_GET['erp7sync_status'] ) ? sanitize_key( wp_unslash( $_GET['erp7sync_status'] ) ) : 'all';
		$search = isset( $_GET['erp7sync_s'] ) ? trim( sanitize_text_field( wp_unslash( $_GET['erp7sync_s'] ) ) ) : '';
		$order  = ( isset( $_GET['erp7sync_order'] ) && 'asc' === sanitize_key( wp_unslash( $_GET['erp7sync_order'] ) ) ) ? 'asc' : 'desc';
		$per    = isset( $_GET['erp7sync_per'] ) ? absint( wp_unslash( $_GET['erp7sync_per'] ) ) : self::PAGE_SIZES[0];
		$paged  = isset( $_GET['erp7sync_paged'] ) ? max( 1, absint( wp_unslash( $_GET['erp7sync_paged'] ) ) ) : 1;
		// phpcs:enable

		if ( ! in_array( $status, array( 'all', 'synced', 'failed' ), true ) ) {
			$status = 'all';
		}
		if ( ! in_array( $per, self::PAGE_SIZES, true ) ) {
			$per = self::PAGE_SIZES[0];
		}

		$derived = $this->order_sync_derived_sql();
		$where   = array();
		$params  = array();

		// Search takes a WooCommerce or an Odoo number. Digits only, so "#102315",
		// "WC-102315-WC" and "S00961" all find what they name.
		if ( '' !== $search ) {
			$number = absint( preg_replace( '/\D+/', '', $search ) );
			if ( $number > 0 ) {
				$where[]  = '( s.order_id = %d OR s.odoo_id = %s )';
				$params[] = $number;
				$params[] = (string) $number;
			} else {
				$where[] = '1 = 0';
			}
		}

		// Tab counts follow the search but not the tab itself.
		$search_sql = $where ? 'WHERE ' . implode( ' AND ', $where ) : '';
		$count_sql  = "SELECT s.status, COUNT(*) AS n FROM ( {$derived} ) s {$search_sql} GROUP BY s.status";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Key lists are escaped literals; user input is bound when present.
		$count_rows = $wpdb->get_results( $params ? $wpdb->prepare( $count_sql, $params ) : $count_sql );

		$counts = array( 'all' => 0, 'synced' => 0, 'failed' => 0 );
		foreach ( (array) $count_rows as $count_row ) {
			if ( isset( $counts[ $count_row->status ] ) ) {
				$counts[ $count_row->status ] = (int) $count_row->n;
			}
		}
		$counts['all'] = $counts['synced'] + $counts['failed'];

		$total = $counts[ $status ];
		$pages = max( 1, (int) ceil( $total / $per ) );
		$paged = min( $paged, $pages );
		$rows  = array();

		if ( $total > 0 ) {
			if ( 'all' !== $status ) {
				$where[]  = 's.status = %s';
				$params[] = $status;
			}
			$where_sql = $where ? 'WHERE ' . implode( ' AND ', $where ) : '';
			$direction = 'asc' === $order ? 'ASC' : 'DESC';
			$params[]  = $per;
			$params[]  = ( $paged - 1 ) * $per;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Key lists are escaped literals; direction is one of two constants.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT s.* FROM ( {$derived} ) s {$where_sql} ORDER BY s.event_date {$direction}, s.order_id {$direction} LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$params
				)
			);
			$rows = is_array( $rows ) ? $rows : array();
		}

		return compact( 'rows', 'total', 'counts', 'status', 'search', 'order', 'per', 'paged', 'pages' );
	}

	/**
	 * Figures for the order tiles, from the same rows the table lists.
	 *
	 * @return array{synced:int, failed:int, synced_30:int, failed_30:int, last_synced:string, inventory_last:string}
	 */
	private function get_kpis() {
		global $wpdb;

		// Sync dates are stored in site time (current_time( 'mysql' )), so the
		// window is measured in site time too.
		$since   = wp_date( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
		$derived = $this->order_sync_derived_sql();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
					COALESCE( SUM( s.status = 'synced' ), 0 ) AS synced,
					COALESCE( SUM( s.status = 'failed' ), 0 ) AS failed,
					COALESCE( SUM( s.status = 'synced' AND s.synced_date >= %s ), 0 ) AS synced_30,
					COALESCE( SUM( s.status = 'failed' AND s.error_date >= %s ), 0 ) AS failed_30,
					MAX( s.synced_date ) AS last_synced
				FROM ( {$derived} ) s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$since,
				$since
			)
		);

		return array(
			'synced'         => $row ? (int) $row->synced : 0,
			'failed'         => $row ? (int) $row->failed : 0,
			'synced_30'      => $row ? (int) $row->synced_30 : 0,
			'failed_30'      => $row ? (int) $row->failed_30 : 0,
			'last_synced'    => $row ? (string) $row->last_synced : '',
			'inventory_last' => (string) get_option( 'erp7sync_inventory_last_synced_at', '' ),
		);
	}

	/**
	 * Query args for a dashboard view, with defaults left out of the URL.
	 *
	 * @param array $view    Result of get_order_sync_view().
	 * @param array $changes Overrides by short name (status, s, order, per, paged); null drops one.
	 * @return array
	 */
	private function view_args( array $view, array $changes = array() ) {
		$state = array_merge(
			array(
				'status' => $view['status'],
				's'      => $view['search'],
				'order'  => $view['order'],
				'per'    => $view['per'],
				'paged'  => $view['paged'],
			),
			$changes
		);
		$defaults = array(
			'status' => 'all',
			's'      => '',
			'order'  => 'desc',
			'per'    => self::PAGE_SIZES[0],
			'paged'  => 1,
		);

		$args = array(
			'page' => 'wc-odoo-settings',
			'tab'  => 'dashboard',
		);
		foreach ( $state as $name => $value ) {
			if ( null === $value || ! array_key_exists( $name, $defaults ) || (string) $defaults[ $name ] === (string) $value ) {
				continue;
			}
			$args[ 'erp7sync_' . $name ] = (string) $value;
		}

		return $args;
	}

	/**
	 * Link to a dashboard view, landing on the order table.
	 *
	 * @param array $view    Result of get_order_sync_view().
	 * @param array $changes See view_args().
	 * @return string Unescaped URL.
	 */
	private function dashboard_url( array $view, array $changes = array() ) {
		return add_query_arg( array_map( 'rawurlencode', $this->view_args( $view, $changes ) ), admin_url( 'admin.php' ) ) . '#erp7sync-order-syncs';
	}

	/**
	 * AJAX: queue one failed order for export again.
	 *
	 * Goes through the API queue like every other export, so the export
	 * statuses, the date range and the duplicate guard all still apply.
	 */
	public function ajax_retry_order_export() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ), 403 );
		}

		erp7sync_ajax_deny_unless_feature( 'orders' );

		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;
		$order    = $order_id ? wc_get_order( $order_id ) : false;
		if ( ! $order ) {
			wp_send_json_error( array( 'message' => __( 'That order no longer exists.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		// Nothing to retry on an order that is in Odoo and whose last attempt did
		// not fail. The table only offers retry on failures; this covers a stale page.
		$odoo_id    = absint( erp7sync_get_order_meta( $order, '_erp7sync_order_id', true ) );
		$error_date = (string) erp7sync_get_order_meta( $order, '_erp7sync_sync_error_date', true );
		if ( $odoo_id && '' === $error_date ) {
			wp_send_json_error( array( 'message' => __( 'This order is already in Odoo. Refresh to see its current status.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		if ( ! class_exists( 'ERP7Sync_Api_Queue' ) && function_exists( 'erp7sync_ensure_class' ) ) {
			erp7sync_ensure_class( 'ERP7Sync_Api_Queue' );
		}
		if ( ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
			wp_send_json_error( array( 'message' => __( 'The sync queue is not available. Please reload the page.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		$queued = ( new ERP7Sync_Api_Queue() )->enqueue( ERP7Sync_Api_Queue::TYPE_ORDER_EXPORT, array( 'order_id' => $order_id ) );
		if ( ! $queued ) {
			$message = ( function_exists( 'erp7sync_flow_enabled' ) && ! erp7sync_flow_enabled( ERP7Sync_Api_Queue::TYPE_ORDER_EXPORT ) )
				? __( 'Order export to Odoo is switched off. Turn on "WooCommerce → Odoo" in Orders settings first.', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
				: __( 'The order could not be queued. Health → Logs has the details.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
			wp_send_json_error( array( 'message' => $message ) );
		}

		// Start the queue now rather than on the next dispatcher tick.
		$plugin = class_exists( 'ERP7Sync_Integration' ) ? ERP7Sync_Integration::get_instance() : null;
		if ( $plugin && isset( $plugin->cron ) && is_object( $plugin->cron ) && is_callable( array( $plugin->cron, 'schedule_api_queue_all' ) ) ) {
			$plugin->cron->schedule_api_queue_all( 1 );
		}

		if ( class_exists( 'ERP7Sync_Logger' ) ) {
			( new ERP7Sync_Logger() )->info( sprintf( 'Order export: order #%d queued again from the dashboard', $order_id ), 'order-export' );
		}

		wp_send_json_success(
			array(
				/* translators: %s: WooCommerce order number */
				'message' => sprintf( __( 'Order #%s is queued for export. It shows as Synced once Odoo confirms it.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $order->get_order_number() ),
				'status'  => 'queued',
			)
		);
	}
}
