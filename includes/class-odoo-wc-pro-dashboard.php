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

		// Split the linked products by which way they travelled, so the card
		// answers "where did my catalogue come from?" and not just "how much of
		// it is linked?".
		//
		// Split by ORIGIN, not by activity, so the two halves add up to the
		// total. A product imported from Odoo and later re-exported carries both
		// markers; counting it in both columns would make the parts exceed the
		// whole, so the import marker wins — that is where the product came from.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$products_imported = (int) $wpdb->get_var(
			"SELECT COUNT(DISTINCT pm.post_id)
			FROM {$wpdb->postmeta} pm
			INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
			INNER JOIN {$wpdb->postmeta} link ON link.post_id = p.ID
				AND link.meta_key IN ( '_odoo_product_id', '_erp7sync_product_id' )
				AND link.meta_value <> '' AND link.meta_value <> '0'
			WHERE pm.meta_key IN ( '_erp7sync_imported', '_odoo_imported' )
			AND pm.meta_value = 'yes'
			AND p.post_type = 'product' AND p.post_status = 'publish'
			AND p.ID NOT IN ( {$excluded_sql} )"
		);
		// Never more than the tile's own numerator, or the sub-line contradicts
		// the figure above it — "96 imported" under "92 / 96".
		$products_imported = min( $products_imported, $products_linked );

		// Count exports as WORK DONE, not as leftover origin.
		//
		// Two earlier versions of this were wrong in opposite ways. Subtracting
		// imports from linked turned every half-finished import into an "export"
		// on stores that had never exported. Requiring "no import marker" then
		// made the figure permanently 0 for the common case: a catalogue pulled
		// from Odoo and pushed back keeps its import origin for ever, so running
		// a full export moved nothing and the card looked broken.
		//
		// _erp7sync_export_hash is only written once Odoo has confirmed the push
		// (see erp7sync product export webhook handling), so it means exactly
		// "this product was successfully sent up" — regardless of where it began.
		//
		// The two halves therefore describe activity, not slices of one pie, and
		// may legitimately overlap on a store that imports and re-exports. The
		// tooltips say so; making them sum was what produced both earlier bugs.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$products_exported = (int) $wpdb->get_var(
			"SELECT COUNT(DISTINCT p.ID)
			FROM {$wpdb->posts} p
			INNER JOIN {$wpdb->postmeta} ex ON ex.post_id = p.ID
				AND ex.meta_key = '_erp7sync_export_hash'
				AND ex.meta_value <> ''
			WHERE p.post_type = 'product' AND p.post_status = 'publish'
			AND p.ID NOT IN ( {$excluded_sql} )"
		);

		// A direction the store does not use should not occupy space with a zero.
		// Showing "0 exported" on an import-only store reads as a broken export,
		// not as an unused feature. Real figures are never hidden: a count above
		// zero always renders, even if that direction has since been switched off.
		$erp7sync_import_on = ! function_exists( 'erp7sync_flow_enabled' ) || erp7sync_flow_enabled( 'product_import' );
		$erp7sync_export_on = ! function_exists( 'erp7sync_flow_enabled' ) || erp7sync_flow_enabled( 'product_export' );
		$erp7sync_show_imported = ( $products_imported > 0 ) || $erp7sync_import_on;
		$erp7sync_show_exported = ( $products_exported > 0 ) || $erp7sync_export_on;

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
		// When a run has reported its own outcome, show the run.
		//
		// The tile used to subtract queue failures from the catalogue coverage —
		// "92 / 96" beside "96 imported", three numbers from three sources that
		// looked like they should add up and did not. What a merchant wants after
		// a run is what the run did: 100 records fetched, 4 failed, 96 synced.
		//
		// These two options are written when a run finishes, while its queue rows
		// still exist, so they survive the next run deleting them.
		$erp7sync_run_ok     = get_option( 'erp7sync_product_import_successful', null );
		$erp7sync_run_failed = get_option( 'erp7sync_product_import_failed', null );
		if ( null !== $erp7sync_run_ok && null !== $erp7sync_run_failed ) {
			$erp7sync_run_ok     = max( 0, (int) $erp7sync_run_ok );
			$erp7sync_run_failed = max( 0, (int) $erp7sync_run_failed );
			$erp7sync_run_total  = $erp7sync_run_ok + $erp7sync_run_failed;
			if ( $erp7sync_run_total > 0 ) {
				$products_synced = $erp7sync_run_ok;
				$products_total  = $erp7sync_run_total;
				$products_failed = $erp7sync_run_failed;
				// The sub-line is capped earlier against the catalogue figure, so
				// bring it back under whatever the tile now reports: "96 imported"
				// beneath "5 / 5" is the same contradiction in the other
				// direction.
				$products_imported = min( $products_imported, $products_synced );
			}
		} elseif ( $products_failed > 0 ) {
			// No run on record: fall back to catalogue coverage, and leave the
			// failures as the note beside it rather than subtracting them from a
			// count they were never part of.
			$products_synced = min( $products_synced, $products_total );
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
		<div class="erp7sync-dash__kpi">
			<p class="erp7sync-dash__kpi-label"><?php esc_html_e( 'Products Synced', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
			<p class="erp7sync-dash__kpi-value" id="total-products-synced">
				<?php echo esc_html( number_format_i18n( $products_synced ) . ' / ' . number_format_i18n( $products_total ) ); ?>
				<?php if ( $products_failed > 0 ) : ?>
					<span class="erp7sync-dash__kpi-note is-bad">
						<a href="<?php echo esc_url( erp7sync_admin_tab_url( 'health', 'logs', array( 'log_type' => 'failed' ) ) ); ?>">
							<?php
							printf(
								/* translators: %s: number of products that failed to sync */
								esc_html( _n( '%s failed', '%s failed', $products_failed, 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ),
								esc_html( number_format_i18n( $products_failed ) )
							);
							?>
						</a>
					</span>
				<?php endif; ?>
			</p>
			<?php if ( $products_linked > 0 && ( $erp7sync_show_imported || $erp7sync_show_exported ) ) : ?>
				<p class="erp7sync-dash__kpi-note erp7sync-dash__kpi-split">
					<?php if ( $erp7sync_show_imported ) : ?>
						<span title="<?php esc_attr_e( 'Products created in WooCommerce by importing them from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>">
							<span class="dashicons dashicons-arrow-down-alt" aria-hidden="true"></span>
							<?php
							printf(
								/* translators: %s: number of products imported from Odoo */
								esc_html__( '%s imported', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
								esc_html( number_format_i18n( $products_imported ) )
							);
							?>
						</span>
					<?php endif; ?>
					<?php if ( $erp7sync_show_exported ) : ?>
						<span title="<?php esc_attr_e( 'Products successfully sent up to Odoo. A product imported from Odoo and later exported is counted in both figures, so these do not add up to the total.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>">
							<span class="dashicons dashicons-arrow-up-alt" aria-hidden="true"></span>
							<?php
							printf(
								/* translators: %s: number of products exported to Odoo */
								esc_html__( '%s exported', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
								esc_html( number_format_i18n( $products_exported ) )
							);
							?>
						</span>
					<?php endif; ?>
				</p>
			<?php endif; ?>
		</div>
		<div class="erp7sync-dash__kpi">
			<p class="erp7sync-dash__kpi-label"><?php esc_html_e( 'Customers Synced', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
			<p class="erp7sync-dash__kpi-value" id="total-customers-synced"><?php echo esc_html( number_format_i18n( $customers_synced ) ); ?></p>
		</div>
		<?php
	}
}
