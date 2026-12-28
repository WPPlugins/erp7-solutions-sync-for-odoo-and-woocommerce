<?php
/**
 * Pro Settings — Products/Customers tabs and catalog AJAX.
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pro admin settings for catalog sync (products, customers, inventory, realtime).
 */
class ERP7Sync_Pro_Settings {

	/**
	 * Constructor — register tabs, AJAX, REST.
	 */
	public function __construct() {
		add_filter( 'erp7sync_settings_tabs', array( $this, 'register_tabs' ) );
		add_action( 'erp7sync_settings_render_tab_products', array( $this, 'render_products_tab' ) );
		add_action( 'erp7sync_settings_render_tab_customers', array( $this, 'render_customers_tab' ) );

		add_action( 'wp_ajax_erp7sync_sync_products', array( $this, 'ajax_sync_products' ) );
		add_action( 'wp_ajax_erp7sync_sync_customers', array( $this, 'ajax_sync_customers' ) );
		add_action( 'wp_ajax_erp7sync_import_products', array( $this, 'ajax_import_products' ) );
		add_action( 'wp_ajax_erp7sync_export_customers', array( $this, 'ajax_export_customers' ) );
		add_action( 'wp_ajax_erp7sync_stop_product_import', array( $this, 'ajax_stop_product_import' ) );
		add_action( 'wp_ajax_erp7sync_realtime_sync_products', array( $this, 'ajax_realtime_sync_products' ) );
		add_action( 'wp_ajax_erp7sync_realtime_sync_inventory', array( $this, 'ajax_realtime_sync_inventory' ) );
		add_action( 'wp_ajax_erp7sync_toggle_realtime_stock', array( $this, 'ajax_toggle_realtime_stock' ) );
		add_action( 'wp_ajax_erp7sync_toggle_realtime_products', array( $this, 'ajax_toggle_realtime_products' ) );
		add_action( 'wp_ajax_erp7sync_realtime_sync_products_inventory', array( $this, 'ajax_realtime_sync_products_inventory' ) );
		add_action( 'wp_ajax_erp7sync_import_images', array( $this, 'ajax_import_images' ) );
		add_action( 'wp_ajax_erp7sync_import_refunds_now', array( $this, 'ajax_import_refunds_now' ) );
		add_action( 'wp_ajax_erp7sync_import_customers_now', array( $this, 'ajax_import_customers_now' ) );
		add_action( 'wp_ajax_erp7sync_get_realtime_sync_progress', array( $this, 'ajax_get_realtime_sync_progress' ) );
		add_action( 'wp_ajax_erp7sync_stop_realtime_sync', array( $this, 'ajax_stop_realtime_sync' ) );
		add_action( 'wp_ajax_erp7sync_clear_realtime_logs', array( $this, 'ajax_clear_realtime_logs' ) );
		add_action( 'wp_ajax_erp7sync_export_products', array( $this, 'ajax_export_products' ) );
		add_action( 'wp_ajax_erp7sync_backfill_template_ids', array( $this, 'ajax_backfill_template_ids' ) );
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );

		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_pro_admin_assets' ) );
	}

	/**
	 * Register Products/Customers tabs.
	 *
	 * @param array $tabs Existing tabs.
	 * @return array
	 */
	public function register_tabs( $tabs ) {
		$tabs['products']  = __( 'Products', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		$tabs['customers'] = __( 'Customers', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		return $tabs;
	}

	/**
	 * Enqueue Pro admin JS (product/customer sync handlers).
	 *
	 * @param string $hook Admin page hook.
	 */
	public function enqueue_pro_admin_assets( $hook ) {
		if ( false === strpos( (string) $hook, 'wc-odoo' ) && false === strpos( (string) $hook, 'erp7' ) ) {
			// Also match connector settings page slug variants.
			if ( empty( $_GET['page'] ) || 'wc-odoo-settings' !== $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				return;
			}
		}
		$js = ERP7SYNC_PLUGIN_URL . 'assets/js/pro-admin.js';
		$path = ERP7SYNC_PLUGIN_DIR . 'assets/js/pro-admin.js';
		if ( file_exists( $path ) ) {
			wp_enqueue_script(
				'erp7sync-pro-admin',
				$js,
				array( 'jquery', 'erp7sync-admin' ),
				ERP7SYNC_VERSION,
				true
			);
		}
	}

	/**
	 * Debug logger helper (moved from Settings).
	 *
	 * @param string $message Message.
	 */
	private function log_debug( $message ) {
		if ( class_exists( 'ERP7Sync_Logger' ) ) {
			( new ERP7Sync_Logger() )->debug( $message, 'settings' );
		}
	}

	/**
	 * Error logger helper.
	 *
	 * @param string $message Message.
	 */
	private function log_error( $message ) {
		if ( class_exists( 'ERP7Sync_Logger' ) ) {
			( new ERP7Sync_Logger() )->error( $message, 'settings' );
		}
	}

	/**
	 * Unified settings helper (mirrors Lite Settings::get_unified_settings).
	 *
	 * @return array
	 */
	private function get_unified_settings() {
		// Read the raw unified option — NOT erp7sync_get_settings(), which
		// remaps to a fixed whitelist of connection keys and silently drops
		// every product_*/customer_* setting (saves appeared to not stick
		// because the re-render never saw the saved keys).
		$settings = get_option( 'erp7sync_integration_settings', array() );
		return is_array( $settings ) ? $settings : array();
	}

	/**
	 * Merge and persist settings into the unified option (Pro port of the Lite
	 * helper — the tab save handlers call this on $this).
	 *
	 * @param array $settings Key/value settings to merge in.
	 * @return void
	 */
	private function save_unified_settings( $settings ) {
		$existing_settings = get_option( 'erp7sync_integration_settings', array() );
		$merged_settings   = array_merge( $existing_settings, is_array( $settings ) ? $settings : array() );
		update_option( 'erp7sync_integration_settings', $merged_settings );
		// Clear the cron reschedule throttle so the next admin load reschedules
		// crons against the new settings (mirrors the Lite implementation).
		delete_transient( 'erp7sync_cron_reschedule_last' );
	}


		/**
		 * AJAX handler for syncing products.
		 */
	public function ajax_sync_products() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		erp7sync_ajax_deny_unless_feature( 'products' );

		$plugin = ERP7Sync_Integration::get_instance();

		if ( ! isset( $plugin->product_sync ) || ! $plugin->product_sync ) {
			wp_send_json_error( array( 'message' => __( 'Product sync handler not available.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			return;
		}

		try {
			$result = $plugin->product_sync->sync_all_products();

			if ( $result ) {
				wp_send_json_success( array( 'message' => __( 'Products synced successfully!', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			} else {
				wp_send_json_error( array( 'message' => __( 'Product sync failed. Please check the logs.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			}
		} catch ( Exception $e ) {
			wp_send_json_error( array( 'message' => __( 'Product sync failed: ', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . $e->getMessage() ) );
		}
	}


		/**
		 * AJAX handler for syncing customers.
		 */
	public function ajax_sync_customers() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		erp7sync_ajax_deny_unless_feature( 'customers' );

		$plugin = ERP7Sync_Integration::get_instance();

		if ( ! isset( $plugin->customer_sync ) || ! $plugin->customer_sync ) {
			wp_send_json_error( array( 'message' => __( 'Customer sync handler not available.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			return;
		}

		try {
			$result = $plugin->customer_sync->sync_all_customers();

			if ( $result ) {
				wp_send_json_success( array( 'message' => __( 'Customers synced successfully!', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			} else {
				wp_send_json_error( array( 'message' => __( 'Customer sync failed. Please check the logs.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			}
		} catch ( Exception $e ) {
			wp_send_json_error( array( 'message' => __( 'Customer sync failed: ', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . $e->getMessage() ) );
		}
	}


	/**
	 * Read a cached Odoo dataset without triggering a refresh.
	 *
	 * @param string $type Cache key (e.g. 'warehouses').
	 * @return array
	 */
	private function get_cached_data_items( $type ) {
		if ( ! class_exists( 'ERP7Sync_Cache_Manager' ) ) {
			return array();
		}
		if ( method_exists( 'ERP7Sync_Cache_Manager', 'peek_cache' ) ) {
			$data = ERP7Sync_Cache_Manager::peek_cache( $type );
		} else {
			$data = ERP7Sync_Cache_Manager::get_data( $type );
		}
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Extract the ID from an Odoo many2one value ([id, name], {id,name}, or scalar).
	 *
	 * @param mixed $value Many2one value.
	 * @return int
	 */
	private function extract_many2one_id( $value ) {
		if ( false === $value || null === $value || empty( $value ) ) {
			return 0;
		}
		if ( is_array( $value ) && isset( $value['id'] ) ) {
			return absint( $value['id'] );
		}
		if ( is_array( $value ) && isset( $value[0] ) && is_numeric( $value[0] ) ) {
			return absint( $value[0] );
		}
		if ( is_numeric( $value ) ) {
			return absint( $value );
		}
		return 0;
	}

	/**
	 * Warehouse options for a company from the cached warehouse list.
	 *
	 * @param int $company_id Company ID.
	 * @return array Warehouse ID => label.
	 */
	private function get_cached_warehouse_options( $company_id ) {
		$results = array();
		if ( ! $company_id ) {
			return $results;
		}
		foreach ( $this->get_cached_data_items( 'warehouses' ) as $item ) {
			$id = isset( $item['id'] ) ? absint( $item['id'] ) : 0;
			if ( ! $id ) {
				continue;
			}
			$company_val = isset( $item['company'] ) ? $item['company'] : null;
			if ( $company_id !== $this->extract_many2one_id( $company_val ) ) {
				continue;
			}
			/* translators: %d: Warehouse ID */
			$label = isset( $item['name'] ) ? $item['name'] : sprintf( __( 'Warehouse #%d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $id );
			$results[ $id ] = $label;
		}
		return $results;
	}

	/**
	 * The Real-Time Product Sync switch, a row on the Product Sync screen.
	 *
	 * One button, like real-time stock: the rules are set up in the merchant's
	 * Odoo when it is pressed on and removed when it is pressed off. It is a
	 * paid add-on, so a store without it sees the button locked with the way to
	 * the Plans tab, rather than a button that only fails when pressed. Turning
	 * it off is never locked: the rules stay in Odoo until it is.
	 *
	 * @param array $unified_settings Current settings.
	 */
	private function render_realtime_products_row( $unified_settings ) {
		$erp7sync_rp_on     = ( $unified_settings['realtime_products_enabled'] ?? 'no' ) === 'yes';
		$erp7sync_rp_status = function_exists( 'erp7sync_realtime_products_status' ) ? erp7sync_realtime_products_status() : null;

		// The connector switches the feature off on its own when the add-on is
		// removed or ends, and nothing tells this store. Its status does: when
		// it says off, the setting follows, so the row stops claiming it is on
		// and the push route refuses. An unreadable status changes nothing.
		if ( $erp7sync_rp_on && is_array( $erp7sync_rp_status ) && array_key_exists( 'enabled', $erp7sync_rp_status ) && false === $erp7sync_rp_status['enabled'] ) {
			$erp7sync_rp_saved                              = $this->get_unified_settings();
			$erp7sync_rp_saved['realtime_products_enabled'] = 'no';
			$this->save_unified_settings( $erp7sync_rp_saved );
			$erp7sync_rp_on = false;
		}

		$erp7sync_rp_unsupported = 'unsupported' === $erp7sync_rp_status;
		$erp7sync_rp_locked      = ! $erp7sync_rp_on
			&& function_exists( 'erp7sync_realtime_products_locked' )
			&& erp7sync_realtime_products_locked( $erp7sync_rp_status );
		$erp7sync_rp_reason      = is_array( $erp7sync_rp_status ) && isset( $erp7sync_rp_status['reason'] ) ? (string) $erp7sync_rp_status['reason'] : '';
		?>
		<tr id="erp7sync-realtime-products-row">
			<th scope="row">
				<label for="erp7sync-realtime-products-toggle"><?php esc_html_e( 'Real-Time Product Sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
			</th>
			<td>
				<button type="button" class="button" id="erp7sync-realtime-products-toggle" data-on="<?php echo $erp7sync_rp_on ? '1' : '0'; ?>"<?php echo $erp7sync_rp_locked ? ' disabled' : ''; ?>>
					<?php echo $erp7sync_rp_on
						? esc_html__( 'Turn off Real-Time Product Sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
						: esc_html__( 'Turn on Real-Time Product Sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
				</button>
				<a id="erp7sync-realtime-products-plans-link" class="button button-primary" href="<?php echo esc_url( erp7sync_admin_tab_url( 'features' ) ); ?>"<?php echo $erp7sync_rp_locked && ! $erp7sync_rp_unsupported ? '' : ' style="display: none;"'; ?>>
					<?php esc_html_e( 'Add Real-Time Product Sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
				</a>
				<?php // Locked for want of the plan or the add-on: highlighted, because a grey line was missed. ?>
				<p class="description<?php echo $erp7sync_rp_locked && ! $erp7sync_rp_unsupported ? ' erp7sync-addon-offer' : ''; ?>" id="erp7sync-realtime-products-status">
					<?php if ( $erp7sync_rp_locked && $erp7sync_rp_unsupported ) : ?>
						<?php esc_html_e( 'Needs the OdooConnector service update. The scheduled product import keeps working.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					<?php elseif ( $erp7sync_rp_locked ) : ?>
						<?php echo esc_html( erp7sync_realtime_products_offer_text( $erp7sync_rp_reason ) ); ?>
					<?php elseif ( $erp7sync_rp_on ) : ?>
						<?php esc_html_e( 'Odoo is sending product changes as they happen. The scheduled product import keeps running as a safety net.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					<?php endif; ?>
				</p>
				<p class="description">
					<?php esc_html_e( 'Products already linked to Odoo are updated here shortly after they are saved in Odoo, following this store\'s import settings. It works on its own: Enable Product Import does not have to be on for linked products to update. New Odoo products are created here only when the scheduled import is on (Enable Product Import and Enable Product Import Cron). Needs Odoo 17 or newer.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
				</p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Locked panel shown when the OdooConnector plan does not cover a feature.
	 *
	 * @param string $feature_label Human label for the locked feature.
	 */
	private function render_locked_panel( $feature_label ) {
		?>
		<div class="erp7sync-card erp7sync-card--single">
			<div class="erp7sync-card__header">
				<span class="dashicons dashicons-lock" aria-hidden="true"></span>
				<h2><?php echo esc_html( $feature_label ); ?></h2>
			</div>
			<p class="description">
				<?php esc_html_e( 'This feature runs on the OdooConnector cloud service and requires an active plan. Your Pro plugin is installed and ready — it will unlock automatically as soon as your subscription is active.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
			</p>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=wc-odoo-settings&tab=features' ) ); ?>">
					<?php esc_html_e( 'View plans & subscribe', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
				</a>
			</p>
		</div>
		<?php
	}

		/**
		 * Render Products Tab.
		 */
	/**
	 * The Translations row of the import card, for a shop running WPML or
	 * Polylang: which Odoo language each of the shop's other languages takes
	 * its product and category text from. Nothing is shown on a shop with
	 * neither. Odoo's languages come from the cache only, so the page makes no
	 * connector call.
	 *
	 * @param array $unified_settings Saved settings.
	 */
	private function render_import_translations_row( $unified_settings ) {
		if ( ! function_exists( 'erp7sync_ml_provider' ) || '' === erp7sync_ml_provider() ) {
			return;
		}
		$provider_label = erp7sync_ml_provider_label();
		$enabled        = 'yes' === ( $unified_settings['product_import_translations'] ?? 'no' );
		$saved          = isset( $unified_settings['product_import_translation_langs'] ) && is_array( $unified_settings['product_import_translation_langs'] ) ? $unified_settings['product_import_translation_langs'] : array();
		$odoo_options   = array();
		$cached         = class_exists( 'ERP7Sync_Cache_Manager' ) && method_exists( 'ERP7Sync_Cache_Manager', 'peek_cache' ) ? ERP7Sync_Cache_Manager::peek_cache( 'languages' ) : array();
		foreach ( is_array( $cached ) ? $cached : array() as $item ) {
			$code = erp7sync_odoo_lang_code( isset( $item['code'] ) ? $item['code'] : '' );
			if ( '' !== $code ) {
				$odoo_options[ $code ] = isset( $item['name'] ) && '' !== $item['name'] ? $item['name'] : $code;
			}
		}
		$own  = erp7sync_get_odoo_lang();
		$rows = erp7sync_ml_settings_rows( $saved, array_keys( $odoo_options ) );
		?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Translations', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
						<td>
							<input type="hidden" name="erp7sync_ml_present" value="1">
							<fieldset>
								<label style="display: inline-flex; align-items: center; gap: 8px;">
									<input type="checkbox" id="erp7sync_product_import_translations" name="erp7sync_product_import_translations" value="1" <?php checked( $enabled ); ?>>
									<?php /* translators: %s: WPML or Polylang. */ ?>
									<span><?php echo esc_html( sprintf( __( 'Import Odoo\'s translations into %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $provider_label ) ); ?></span>
								</label>
								<p class="description"><?php esc_html_e( 'Each product import also brings the product name and descriptions, and the category names, in the languages below, and writes them into the product\'s and category\'s translations. Products are never sent back to Odoo from a translation.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
								<?php if ( ! erp7sync_ml_products_translatable() ) : ?>
									<p class="description" style="margin-top: 4px; color: #996800;">
										<?php
										echo esc_html(
											'wpml' === erp7sync_ml_provider()
												? __( 'Only category names are translated: product translations need WooCommerce Multilingual, which keeps price, stock and SKU the same in every language.', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
												: __( 'Only category names are translated: product translations need Polylang for WooCommerce, which keeps price, stock and SKU the same in every language.', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
										);
										?>
									</p>
								<?php endif; ?>
								<?php if ( empty( $rows ) ) : ?>
									<?php /* translators: %s: WPML or Polylang. */ ?>
									<p class="description" style="margin-top: 4px;"><?php echo esc_html( sprintf( __( '%s has no language other than the default one yet.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $provider_label ) ); ?></p>
								<?php else : ?>
									<table class="erp7sync-ml-langs" style="margin-top: 10px; border-collapse: collapse; max-width: 100%;">
										<?php foreach ( $rows as $row ) : ?>
											<?php $field_id = 'erp7sync_ml_lang_' . sanitize_key( $row['code'] ); ?>
											<tr>
												<td style="padding: 4px 12px 4px 0;"><label for="<?php echo esc_attr( $field_id ); ?>"><?php echo esc_html( $row['name'] ); ?></label></td>
												<td style="padding: 4px 0;">
													<select id="<?php echo esc_attr( $field_id ); ?>" name="erp7sync_product_import_translation_langs[<?php echo esc_attr( $row['code'] ); ?>]" style="max-width: 100%;">
														<option value=""><?php esc_html_e( '— Not translated —', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
														<?php
														$options = $odoo_options;
														if ( '' !== $row['odoo'] && ! isset( $options[ $row['odoo'] ] ) ) {
															$options[ $row['odoo'] ] = $row['odoo'];
														}
														foreach ( $options as $code => $label ) :
															if ( $code === $own ) {
																continue;
															}
															?>
															<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $row['odoo'], $code ); ?>><?php echo esc_html( $label === $code ? $code : $label . ' (' . $code . ')' ); ?></option>
														<?php endforeach; ?>
													</select>
												</td>
											</tr>
										<?php endforeach; ?>
									</table>
									<?php if ( empty( $odoo_options ) ) : ?>
										<p class="description" style="margin-top: 4px;"><?php esc_html_e( 'Odoo\'s languages are not loaded yet: refresh them next to Odoo language on the Configuration tab, then come back.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
									<?php endif; ?>
									<p class="description" style="margin-top: 4px;"><?php esc_html_e( 'The language must be active in Odoo (Settings → Languages). Text Odoo has not translated arrives in Odoo\'s own language.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
								<?php endif; ?>
							</fieldset>
						</td>
					</tr>
		<?php
	}

	public function render_products_tab() {
		if ( function_exists( 'erp7sync_can_use_feature' ) && ! erp7sync_can_use_feature( 'products' ) ) {
			$this->render_locked_panel( __( 'Product & Inventory Sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			return;
		}
		if ( function_exists( 'erp7sync_render_quota_progress_note' ) ) {
			erp7sync_render_quota_progress_note( 'products' );
		}
		// Handle form submission - check for either submit button
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified below
		if ( ( isset( $_POST['submit_product_sync'] ) || isset( $_POST['submit_inventory_sync'] ) || isset( $_POST['submit_product_media'] ) ) && isset( $_POST['erp7sync_product_settings_nonce'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified below
			$nonce = isset( $_POST['erp7sync_product_settings_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['erp7sync_product_settings_nonce'] ) ) : '';
			if ( wp_verify_nonce( $nonce, 'erp7sync_product_settings' ) ) {

				$unified_settings = $this->get_unified_settings();
				$is_product_sync_submit = isset( $_POST['submit_product_sync'] );
				$is_inventory_sync_submit = isset( $_POST['submit_inventory_sync'] );
				$is_media_submit = isset( $_POST['submit_product_media'] );

				// Master toggles, each written only by the form that renders it.
				//
				// Product Sync and Inventory are separate sub-tabs with separate
				// save buttons, but one handler. An unchecked checkbox posts
				// nothing — and so does a checkbox that is not on the submitted
				// page at all. Writing both toggles on every save therefore read
				// the *absence* of the other tab's checkbox as the merchant
				// having unticked it, so saving Inventory silently switched
				// product import off, and vice versa. That also stopped the
				// scheduled product import, which product_sync_enabled gates.
				if ( $is_product_sync_submit ) {
					$unified_settings['product_sync_enabled'] = isset( $_POST['erp7sync_product_sync_enabled'] ) ? 'yes' : 'no';
					// realtime_products_enabled is not saved here. Its button
					// switches it through the connector, because the store's
					// Odoo changes with it, and its handler is the only writer:
					// a tab left open from before a removal would otherwise post
					// back a state the connector has since changed.
				}
				if ( $is_inventory_sync_submit ) {
					$unified_settings['inventory_sync_enabled'] = isset( $_POST['erp7sync_inventory_sync_enabled'] ) ? 'yes' : 'no';
				}

				// Anything the merchant typed that could not be saved. Shown
				// beside the success notice, because a form that reports
				// "saved" while quietly dropping one field is worse than one
				// that says which field it kept out.
				$erp7sync_setting_errors = array();

				// Handle product sync settings
				if ( $is_product_sync_submit ) {
				$exclude_categories = array();
				// Free-text list of Odoo template ids to leave alone. Stored
				// normalised, so what the next page load shows is what the
				// import will actually use.
				$erp7sync_exclude_ids = isset( $_POST['erp7sync_product_import_exclude_template_ids'] )
					? erp7sync_parse_id_list( sanitize_textarea_field( wp_unslash( $_POST['erp7sync_product_import_exclude_template_ids'] ) ) )
					: array();
				$unified_settings['product_import_exclude_template_ids'] = implode( ', ', $erp7sync_exclude_ids );

				// The Odoo field that says a product is finished. Checked against
				// Odoo here rather than only when an import runs: a typo saved
				// quietly would stop every import later, with the reason nowhere
				// near the screen the merchant was last on. A name Odoo does not
				// have is refused, and the previous value kept.
				$erp7sync_ready_typed = isset( $_POST['erp7sync_product_import_ready_field'] )
					? trim( sanitize_text_field( wp_unslash( $_POST['erp7sync_product_import_ready_field'] ) ) )
					: '';
				$erp7sync_ready_field = erp7sync_odoo_field_name( $erp7sync_ready_typed );

				if ( '' === $erp7sync_ready_typed ) {
					$unified_settings['product_import_ready_field'] = '';
				} elseif ( '' === $erp7sync_ready_field ) {
					/* translators: %s: the field name the merchant typed */
					$erp7sync_setting_errors[] = sprintf( __( '"%s" is not an Odoo field name, so products marked ready are still not being filtered. An Odoo field is lower case and uses letters, digits and underscores, for example gama_web_ready.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $erp7sync_ready_typed );
				} else {
					// Ask Odoo before trusting it. Unknown passes: a store saving
					// settings while Odoo is unreachable should not be told its
					// field does not exist.
					delete_transient( 'erp7sync_tpl_field_' . md5( $erp7sync_ready_field ) );
					if ( false === erp7sync_odoo_has_product_template_field( $erp7sync_ready_field ) ) {
						/* translators: %s: the field name the merchant typed */
						$erp7sync_setting_errors[] = sprintf( __( 'Odoo has no field "%s" on product.template, so it was not saved. Check the spelling in Odoo under Settings → Technical → Fields.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $erp7sync_ready_field );
					} else {
						$unified_settings['product_import_ready_field'] = $erp7sync_ready_field;
					}
				}

				// The export's own skip list: WooCommerce ids and categories.
				// The field shows the ticked products too, so saving it has to be
				// able to untick one the merchant deleted from the list.
				$erp7sync_pe_ids = erp7sync_save_product_export_excluded_ids(
					isset( $_POST['erp7sync_product_export_exclude_ids'] )
						? erp7sync_parse_id_list( sanitize_textarea_field( wp_unslash( $_POST['erp7sync_product_export_exclude_ids'] ) ) )
						: array()
				);
				$unified_settings['product_export_exclude_ids'] = implode( ', ', $erp7sync_pe_ids );
				$unified_settings['product_export_exclude_categories'] = isset( $_POST['erp7sync_product_export_exclude_categories'] ) && is_array( $_POST['erp7sync_product_export_exclude_categories'] )
					? erp7sync_parse_id_list( wp_unslash( $_POST['erp7sync_product_export_exclude_categories'] ) )
					: array();

				if ( isset( $_POST['erp7sync_product_import_exclude_categories'] ) && is_array( $_POST['erp7sync_product_import_exclude_categories'] ) ) {
					$exclude_categories = array_map( 'absint', wp_unslash( $_POST['erp7sync_product_import_exclude_categories'] ) );
				}

				$batch_size = absint( wp_unslash( $_POST['erp7sync_product_import_batch_size'] ?? 25 ) );
				// Ensure batch size doesn't exceed 250.
				if ( $batch_size > 250 ) {
					$batch_size = 250;
				}
				// Ensure batch size is one of the allowed values.
				$allowed_batch_sizes = array( 50, 100, 150, 200, 250 );
				if ( ! in_array( $batch_size, $allowed_batch_sizes, true ) ) {
					$batch_size = 100; // Default.
				}

					$product_sync_frequency = sanitize_text_field( wp_unslash( $_POST['erp7sync_product_sync_frequency'] ?? 'daily' ) );
					
					$unified_settings['product_import_enabled'] = isset( $_POST['erp7sync_product_import_enabled'] ) ? 'yes' : 'no';
					$unified_settings['product_import_frequency'] = $product_sync_frequency;
					$unified_settings['product_import_batch_size'] = $batch_size;
					$unified_settings['product_import_update'] = isset( $_POST['erp7sync_product_import_update'] ) ? 'yes' : 'no';
					// Only when the list was on the form: unticking every field sends
					// no values at all, which must still save as "none".
					if ( isset( $_POST['erp7sync_product_import_update_fields_sent'] ) ) {
						$erp7sync_update_fields = isset( $_POST['erp7sync_product_import_update_fields'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['erp7sync_product_import_update_fields'] ) ) : array();
						$unified_settings['product_import_update_fields'] = array_values( array_intersect( array_keys( erp7sync_product_update_field_choices() ), $erp7sync_update_fields ) );
						// Kept in step for anything that still reads the name switch.
						$unified_settings['product_import_update_name'] = in_array( 'name', $unified_settings['product_import_update_fields'], true ) ? 'yes' : 'no';
					}
					$unified_settings['product_import_categories'] = isset( $_POST['erp7sync_product_import_categories'] ) ? 'yes' : 'no';
					$unified_settings['product_import_selected_categories_only'] = isset( $_POST['erp7sync_product_import_selected_categories_only'] ) ? 'yes' : 'no';
					$unified_settings['product_import_ecommerce_categories'] = isset( $_POST['erp7sync_product_import_ecommerce_categories'] ) ? 'yes' : 'no';
					$unified_settings['product_import_extra_category_field'] = sanitize_key( wp_unslash( $_POST['erp7sync_product_import_extra_category_field'] ?? '' ) );
					$unified_settings['product_import_tags']       = isset( $_POST['erp7sync_product_import_tags'] ) ? 'yes' : 'no';
					$unified_settings['product_import_inactive']   = isset( $_POST['erp7sync_product_import_inactive'] ) ? 'yes' : 'no';
					$unified_settings['product_import_hide_zero_price'] = isset( $_POST['erp7sync_product_import_hide_zero_price'] ) ? 'yes' : 'no';
					$unified_settings['product_import_extra_tags'] = implode( ', ', erp7sync_parse_tag_list( isset( $_POST['erp7sync_product_import_extra_tags'] ) ? sanitize_textarea_field( wp_unslash( $_POST['erp7sync_product_import_extra_tags'] ) ) : '' ) );
					$unified_settings['product_import_exclude_tags'] = implode( ', ', erp7sync_parse_tag_list( isset( $_POST['erp7sync_product_import_exclude_tags'] ) ? sanitize_textarea_field( wp_unslash( $_POST['erp7sync_product_import_exclude_tags'] ) ) : '' ) );
					$attributes_as = isset( $_POST['erp7sync_product_import_attributes_as'] ) ? sanitize_text_field( wp_unslash( $_POST['erp7sync_product_import_attributes_as'] ) ) : 'local';
					$unified_settings['product_import_attributes_as'] = in_array( $attributes_as, array( 'local', 'global' ), true ) ? $attributes_as : 'local';
					$unified_settings['product_import_include_description'] = isset( $_POST['erp7sync_product_import_include_description'] ) ? 'yes' : 'no';
					$unified_settings['product_import_internal_notes'] = isset( $_POST['erp7sync_product_import_internal_notes'] ) ? 'yes' : 'no';
					// Only when the Translations row was on the page: it is shown only
					// while WPML or Polylang is active, and saving the tab without
					// it must not switch off what the merchant chose.
					if ( isset( $_POST['erp7sync_ml_present'] ) && function_exists( 'erp7sync_ml_sanitize_pairs' ) ) {
						$unified_settings['product_import_translations']      = isset( $_POST['erp7sync_product_import_translations'] ) ? 'yes' : 'no';
						$unified_settings['product_import_translation_langs'] = erp7sync_ml_sanitize_pairs( isset( $_POST['erp7sync_product_import_translation_langs'] ) ? wp_unslash( $_POST['erp7sync_product_import_translation_langs'] ) : array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each value is sanitized in erp7sync_ml_sanitize_pairs().
					}
					$unified_settings['product_import_include_other_data'] = isset( $_POST['erp7sync_product_import_include_other_data'] ) ? 'yes' : 'no';
					$unified_settings['product_import_ecommerce_description'] = isset( $_POST['erp7sync_product_import_ecommerce_description'] ) ? 'yes' : 'no';
					$unified_settings['product_import_exclude_categories'] = $exclude_categories;
					$unified_settings['auto_sync_products'] = isset( $_POST['erp7sync_auto_sync_products'] ) ? 'yes' : 'no';
					update_option( 'erp7sync_auto_sync_products', $unified_settings['auto_sync_products'] );
					$unified_settings['product_export_on_save'] = isset( $_POST['erp7sync_product_export_on_save'] ) ? 'yes' : 'no';
					update_option( 'erp7sync_product_export_on_save', $unified_settings['product_export_on_save'] );
					$unified_settings['product_export_update_price'] = isset( $_POST['erp7sync_product_export_update_price'] ) ? 'yes' : 'no';
					update_option( 'erp7sync_product_export_update_price', $unified_settings['product_export_update_price'] );
					$unified_settings['product_export_categories'] = isset( $_POST['erp7sync_product_export_categories'] ) ? 'yes' : 'no';
					$unified_settings['product_export_tags']       = isset( $_POST['erp7sync_product_export_tags'] ) ? 'yes' : 'no';
					$unified_settings['product_export_inactive']   = isset( $_POST['erp7sync_product_export_inactive'] ) ? 'yes' : 'no';
					$unified_settings['product_export_extra_tags'] = implode( ', ', erp7sync_parse_tag_list( isset( $_POST['erp7sync_product_export_extra_tags'] ) ? sanitize_textarea_field( wp_unslash( $_POST['erp7sync_product_export_extra_tags'] ) ) : '' ) );
					$unified_settings['product_export_exclude_tags'] = implode( ', ', erp7sync_parse_tag_list( isset( $_POST['erp7sync_product_export_exclude_tags'] ) ? sanitize_textarea_field( wp_unslash( $_POST['erp7sync_product_export_exclude_tags'] ) ) : '' ) );
					// Defaults to 'yes' on read, so an existing store that has never seen
					// this control keeps sending price exactly as before.
					$unified_settings['product_export_price'] = isset( $_POST['erp7sync_product_export_price'] ) ? 'yes' : 'no';

					// Update cron schedule for product sync
				wp_clear_scheduled_hook( 'erp7sync_sync_products' );
				// Only schedule if master product sync is enabled AND product import cron is enabled.
				if ( isset( $_POST['erp7sync_product_sync_enabled'] ) && isset( $_POST['erp7sync_product_import_enabled'] ) ) {
						wp_schedule_event( erp7sync_next_schedule_start( $product_sync_frequency ), $product_sync_frequency, 'erp7sync_sync_products' );
					}
				}

				// Handle inventory sync settings
				if ( $is_inventory_sync_submit ) {
					// Checked against the same list the dropdown is built from, so a
					// value this screen cannot offer is never stored. Saved
					// unchecked, an unknown schedule reached wp_schedule_event(),
					// which refuses it — and the sync stopped having a next run.
					$inventory_sync_frequency = erp7sync_sanitize_sync_frequency(
						sanitize_text_field( wp_unslash( $_POST['erp7sync_inventory_sync_frequency'] ?? '' ) )
					);
					
					// Handle multiple warehouses
					$selected_warehouses = array();
					if ( isset( $_POST['erp7sync_inventory_sync_warehouses'] ) && is_array( $_POST['erp7sync_inventory_sync_warehouses'] ) ) {
						$selected_warehouses = array_map( 'absint', wp_unslash( $_POST['erp7sync_inventory_sync_warehouses'] ) );
					}
					
					// Handle inventory sync categories
					$inventory_sync_categories = array();
					if ( isset( $_POST['erp7sync_inventory_sync_categories'] ) && is_array( $_POST['erp7sync_inventory_sync_categories'] ) ) {
						$inventory_sync_categories = array_map( 'absint', wp_unslash( $_POST['erp7sync_inventory_sync_categories'] ) );
					}
					
					// Stock EXPORT lives on this sub-tab (Inventory -> Export to Odoo), so it
					// must be saved by the inventory submit. It was previously written in the
					// product-sync branch; leaving it there while rendering the control here
					// would tick the box, save, and change nothing.
					$unified_settings['product_export_stock'] = isset( $_POST['erp7sync_product_export_stock'] ) ? 'yes' : 'no';
					$unified_settings['product_import_update_stocks'] = isset( $_POST['erp7sync_product_import_update_stocks'] ) ? 'yes' : 'no';
					// Read from the hidden field the button keeps up to date, not
					// from a checkbox: the button turns this on and off through the
					// connector, because switching it needs the store's Odoo changed
					// too. Saving the page must carry the state, never decide it.
					$unified_settings['realtime_stock_enabled'] = ( isset( $_POST['erp7sync_realtime_stock_enabled'] ) && 'yes' === sanitize_text_field( wp_unslash( $_POST['erp7sync_realtime_stock_enabled'] ) ) ) ? 'yes' : 'no';
					$unified_settings['product_import_update_price'] = isset( $_POST['erp7sync_product_import_update_price'] ) ? 'yes' : 'no';
					// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each row is sanitized by erp7sync_group_prices_from_form().
					$unified_settings['group_prices'] = function_exists( 'erp7sync_group_prices_from_form' ) ? erp7sync_group_prices_from_form( isset( $_POST['erp7sync_group_prices'] ) ? wp_unslash( $_POST['erp7sync_group_prices'] ) : array() ) : array();
					$unified_settings['stock_override_manage_stock'] = isset( $_POST['erp7sync_stock_override_manage_stock'] ) ? 'yes' : 'no';
					$unified_settings['stock_let_odoo_decide']       = isset( $_POST['erp7sync_stock_let_odoo_decide'] ) ? 'yes' : 'no';
					$unified_settings['stock_update_frequency'] = $inventory_sync_frequency;
					$unified_settings['price_update_frequency'] = $inventory_sync_frequency;
					$unified_settings['inventory_sync_warehouses'] = $selected_warehouses;
					$unified_settings['inventory_sync_quantity_type'] = sanitize_text_field( wp_unslash( $_POST['erp7sync_inventory_sync_quantity_type'] ?? 'available' ) );
					$unified_settings['inventory_sync_skip_zero_qty'] = isset( $_POST['erp7sync_inventory_sync_skip_zero_qty'] ) ? 'yes' : 'no';
					$unified_settings['inventory_sync_categories'] = $inventory_sync_categories;
					$unified_settings['inventory_update_stock_status'] = isset( $_POST['erp7sync_inventory_update_stock_status'] ) ? 'yes' : 'no';
					// WooCommerce's option, not ours, so it is written straight back
					// rather than kept in the settings blob. Inside the inventory
					// branch because that is the only tab rendering the checkbox: an
					// unchecked box and a box that is not on the submitted page look
					// identical in $_POST, so writing this on every save would clear
					// it whenever the merchant saved Product Sync or Media.
					update_option(
						'woocommerce_hide_out_of_stock_items',
						isset( $_POST['erp7sync_hide_out_of_stock_items'] ) ? 'yes' : 'no'
					);
					$unified_settings['inventory_backorder_status'] = sanitize_text_field( wp_unslash( $_POST['erp7sync_inventory_backorder_status'] ?? 'no' ) );

					// Update cron schedule for inventory/price sync (gated by inventory master)
					wp_clear_scheduled_hook( 'erp7sync_sync_stock' );
					wp_clear_scheduled_hook( 'erp7sync_sync_price' );
					if ( isset( $_POST['erp7sync_inventory_sync_enabled'] ) && ( isset( $_POST['erp7sync_product_import_update_stocks'] ) || isset( $_POST['erp7sync_product_import_update_price'] ) ) ) {
						wp_schedule_event( erp7sync_next_schedule_start( $inventory_sync_frequency ), $inventory_sync_frequency, 'erp7sync_sync_stock' );
					}
				}

				// Image import/export lives on Products → Media. Saving Product
				// Sync without those checkboxes would otherwise store them as
				// off, the same way Inventory used to switch product import off.
				if ( $is_media_submit ) {
					$unified_settings['product_import_include_images'] = isset( $_POST['erp7sync_product_import_include_images'] ) ? 'yes' : 'no';
					$image_sizes = function_exists( 'erp7sync_product_import_image_sizes' ) ? array_keys( erp7sync_product_import_image_sizes() ) : array( 'image_1920' );
					$image_size  = isset( $_POST['erp7sync_product_import_image_size'] ) ? sanitize_key( wp_unslash( $_POST['erp7sync_product_import_image_size'] ) ) : 'image_1920';
					$unified_settings['product_import_image_size'] = in_array( $image_size, $image_sizes, true ) ? $image_size : 'image_1920';
					$unified_settings['product_import_ecommerce_gallery'] = isset( $_POST['erp7sync_product_import_ecommerce_gallery'] ) ? 'yes' : 'no';
					$unified_settings['product_export_images'] = isset( $_POST['erp7sync_product_export_images'] ) ? 'yes' : 'no';
					$unified_settings['product_export_gallery'] = isset( $_POST['erp7sync_product_export_gallery'] ) ? 'yes' : 'no';
					$unified_settings['product_export_images_update'] = isset( $_POST['erp7sync_product_export_images_update'] ) ? 'yes' : 'no';
				}

				$this->save_unified_settings( $unified_settings );

				if ( $is_inventory_sync_submit ) {
					$this->push_realtime_stock_scope( $unified_settings );
				}

				if ( $is_product_sync_submit ) {
					$message = esc_html__( 'Product sync settings saved successfully!', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				} elseif ( $is_inventory_sync_submit ) {
					$message = esc_html__( 'Inventory sync settings saved successfully!', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				} else {
					$message = esc_html__( 'Media settings saved successfully!', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				}
				echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $message ) . '</p></div>';

				// A form that reports "saved" while quietly dropping one field
				// is worse than one that says which field it kept out.
				foreach ( $erp7sync_setting_errors as $erp7sync_setting_error ) {
					echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $erp7sync_setting_error ) . '</p></div>';
				}
			}
		}

		$unified_settings = $this->get_unified_settings();

		// Master toggle for product import. Default to enabled for backward compatibility.
		$product_sync_enabled = ( $unified_settings['product_sync_enabled'] ?? 'yes' ) === 'yes';
		// Master toggle for inventory (stock/price) sync. Default to enabled for backward compatibility.
		$inventory_sync_enabled = ( $unified_settings['inventory_sync_enabled'] ?? 'yes' ) === 'yes';

		$import_enabled = ( $unified_settings['product_import_enabled'] ?? 'no' ) === 'yes';
		// Matches the stored default; see the option map in class-odoo-wc-settings.
		$product_sync_frequency = $unified_settings['product_import_frequency'] ?? 'daily';
		$inventory_sync_frequency = $unified_settings['stock_update_frequency'] ?? 'hourly';
		$batch_size = isset( $unified_settings['product_import_batch_size'] ) ? absint( $unified_settings['product_import_batch_size'] ) : 25;
		// Ensure batch size is valid.
		$allowed_batch_sizes = array( 50, 100, 150, 200, 250 );
		if ( ! in_array( $batch_size, $allowed_batch_sizes, true ) ) {
			$batch_size = 100;
		}
		$import_update = ( $unified_settings['product_import_update'] ?? 'no' ) === 'yes';
		$import_update_stocks = ( $unified_settings['product_import_update_stocks'] ?? 'no' ) === 'yes';
		$import_update_price = ( $unified_settings['product_import_update_price'] ?? 'no' ) === 'yes';
		// Manual Operations is scoped to the sub-tab in view: the Inventory sub-tab
		// shows inventory runs and their progress, Product Sync shows product runs.
		// It used to show both sets of buttons on both sub-tabs, so a page about
		// inventory offered "Import Products" and streamed whichever sync happened
		// to be running — which made it impossible to tell what you were watching.
		// Media has no run buttons of its own.
		//
		// $erp7sync_show_inventory is resolved further down, so the sub-tab is read
		// directly here.
		$erp7sync_subtab_now = class_exists( 'ERP7Sync_Settings' )
			? ERP7Sync_Settings::resolve_subtab( 'products', true )
			: 'sync';
		$erp7sync_on_inventory_subtab = ( 'inventory' === $erp7sync_subtab_now );
		$erp7sync_on_media_subtab     = ( 'media' === $erp7sync_subtab_now );
		$erp7sync_on_product_sync_subtab = ( 'sync' === $erp7sync_subtab_now );

		// The export master. Gates the woocommerce_update_product hook that
		// pushes a saved product to Odoo; defaults off, as it always has.
		// Read here rather than further down because the button gating needs it.
		$auto_export_products = ( $unified_settings['auto_sync_products'] ?? get_option( 'erp7sync_auto_sync_products', 'no' ) ) === 'yes';
		$export_on_save       = ( $unified_settings['product_export_on_save'] ?? get_option( 'erp7sync_product_export_on_save', 'no' ) ) === 'yes';
		$export_update_price  = ( $unified_settings['product_export_update_price'] ?? get_option( 'erp7sync_product_export_update_price', 'yes' ) ) === 'yes';

		// Each direction has its own master, so each gates its own button. Both
		// buttons used to hang off the import master, which meant a store running
		// export only saw the "enable a master" notice and no way to run an export
		// — even though its master was on.
		$show_product_import_manual = $product_sync_enabled && $erp7sync_on_product_sync_subtab;
		$show_product_export_manual = $auto_export_products && $erp7sync_on_product_sync_subtab;
		$show_product_manual   = $show_product_import_manual || $show_product_export_manual;
		$show_inventory_manual = $inventory_sync_enabled && $erp7sync_on_inventory_subtab;
		$show_media_manual     = $erp7sync_on_media_subtab;
		$show_manual_operations = $show_product_manual || $show_inventory_manual || $show_media_manual;

		// Product Sync, Inventory and Media are separate sub-tabs. They still
		// share one form, because each half has its own submit button, so only
		// one save handler ever fires regardless of which half is on screen.
		$erp7sync_subtab = class_exists( 'ERP7Sync_Settings' )
			? ERP7Sync_Settings::resolve_subtab( 'products', true )
			: 'sync';
		$erp7sync_show_sync      = ( 'sync' === $erp7sync_subtab );
		$erp7sync_show_inventory = ( 'inventory' === $erp7sync_subtab );
		$erp7sync_show_media     = ( 'media' === $erp7sync_subtab );
		$stock_override_manage_stock = ( $unified_settings['stock_override_manage_stock'] ?? 'no' ) === 'yes';
		$stock_let_odoo_decide       = ( $unified_settings['stock_let_odoo_decide'] ?? 'no' ) === 'yes';
		$import_categories = ( $unified_settings['product_import_categories'] ?? 'no' ) === 'yes';
		$import_ecommerce_categories = ( $unified_settings['product_import_ecommerce_categories'] ?? 'no' ) === 'yes';
		// The box shows what was typed into it, not the field the import ends up
		// using: with the eCommerce switch on, the helper answers
		// public_categ_ids, and showing that here would save it into the box the
		// next time anyone pressed Save - turning the switch into a field name
		// the merchant never typed and could not then turn off.
		$import_extra_category_field = sanitize_key( (string) ( $unified_settings['product_import_extra_category_field'] ?? '' ) );
		$import_many2many_fields     = function_exists( 'erp7sync_get_odoo_many2many_fields' ) ? erp7sync_get_odoo_many2many_fields( 'product.template' ) : array();
		$import_tags       = ( $unified_settings['product_import_tags'] ?? 'no' ) === 'yes';
		$import_extra_tags = implode( ', ', erp7sync_product_extra_tags( 'import' ) );
		$import_skip_tags  = implode( ', ', erp7sync_product_excluded_tags( 'import' ) );
		$import_inactive   = erp7sync_sync_inactive_products( 'import' );
		// Off until saved on, as the sync reads it.
		$import_hide_zero_price = ( $unified_settings['product_import_hide_zero_price'] ?? 'no' ) === 'yes';
		// Backward compat: old product_import_attributes 'yes' = global.
		$import_attributes_as = $unified_settings['product_import_attributes_as'] ?? ( ( $unified_settings['product_import_attributes'] ?? 'no' ) === 'yes' ? 'global' : 'local' );
		$exclude_categories = $unified_settings['product_import_exclude_categories'] ?? array();
		$exclude_template_ids = implode( ', ', erp7sync_product_import_excluded_template_ids() );
		$ready_field          = erp7sync_product_import_ready_field();
		$erp7sync_export_exclude_ids  = implode( ', ', erp7sync_product_export_excluded_ids_all() );
		$erp7sync_export_exclude_cats = erp7sync_product_export_excluded_categories();
		$erp7sync_wc_categories       = array();
		foreach ( (array) get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false, 'number' => 500 ) ) as $erp7sync_term ) {
			if ( $erp7sync_term instanceof WP_Term ) {
				$erp7sync_wc_categories[ (int) $erp7sync_term->term_id ] = $erp7sync_term->name;
			}
		}
		$include_description = ( $unified_settings['product_import_include_description'] ?? 'yes' ) === 'yes';
		$include_images = ( $unified_settings['product_import_include_images'] ?? 'yes' ) === 'yes';
		$import_image_size = function_exists( 'erp7sync_product_import_image_field' ) ? erp7sync_product_import_image_field() : 'image_1920';
		$import_ecommerce_description = ( $unified_settings['product_import_ecommerce_description'] ?? 'no' ) === 'yes';
		$import_ecommerce_gallery = ( $unified_settings['product_import_ecommerce_gallery'] ?? 'no' ) === 'yes';
		// Written by the eCommerce import job's fields_get probe. Absent means it has
		// not run yet, which is not the same as the module being missing.
		$ecommerce_probe = get_transient( 'erp7sync_odoo_ecommerce_fields' );
		$ecommerce_module_missing = is_array( $ecommerce_probe )
			&& '' === ( $ecommerce_probe['description'] ?? '' )
			&& '' === ( $ecommerce_probe['gallery'] ?? '' );
		$export_images = ( $unified_settings['product_export_images'] ?? 'yes' ) === 'yes';
		$export_images_update = ( $unified_settings['product_export_images_update'] ?? 'yes' ) === 'yes';
		$export_gallery = ( $unified_settings['product_export_gallery'] ?? 'no' ) === 'yes';
		$gallery_module_missing = is_array( $ecommerce_probe ) && '' === ( $ecommerce_probe['gallery'] ?? '' );
		$export_categories = ( $unified_settings['product_export_categories'] ?? 'yes' ) === 'yes';
		$export_tags       = ( $unified_settings['product_export_tags'] ?? 'no' ) === 'yes';
		$export_extra_tags = implode( ', ', erp7sync_product_extra_tags( 'export' ) );
		$export_skip_tags  = implode( ', ', erp7sync_product_excluded_tags( 'export' ) );
		$export_inactive   = erp7sync_sync_inactive_products( 'export' );
		$export_price = ( $unified_settings['product_export_price'] ?? 'yes' ) === 'yes';
		$export_stock = ( $unified_settings['product_export_stock'] ?? 'yes' ) === 'yes';

		// Inventory sync specific settings
		$inventory_sync_warehouses = $unified_settings['inventory_sync_warehouses'] ?? array();
		$inventory_sync_quantity_type = $unified_settings['inventory_sync_quantity_type'] ?? 'available';
		$inventory_sync_skip_zero_qty = ( $unified_settings['inventory_sync_skip_zero_qty'] ?? 'no' ) === 'yes';
		$inventory_sync_categories = $unified_settings['inventory_sync_categories'] ?? array();
		$inventory_update_stock_status = ( $unified_settings['inventory_update_stock_status'] ?? 'yes' ) === 'yes';
		$inventory_backorder_status = $unified_settings['inventory_backorder_status'] ?? 'no';

		// Get Odoo categories for exclude dropdown and inventory sync.
		$odoo_categories = array();
		if ( class_exists( 'ERP7Sync_Cache_Manager' ) ) {
			$cached_categories = ERP7Sync_Cache_Manager::get_data( 'item_groups' );
			if ( is_array( $cached_categories ) ) {
				foreach ( $cached_categories as $cat ) {
					if ( isset( $cat['id'] ) && isset( $cat['name'] ) ) {
						$odoo_categories[ $cat['id'] ] = $cat['name'];
					}
				}
			}
		}
		
		// Get warehouses for inventory sync
		$selected_company = absint( $unified_settings['company'] ?? 0 );
		$warehouse_options = $selected_company ? $this->get_cached_warehouse_options( $selected_company ) : array();

		// Get progress.
		$is_running = get_option( 'erp7sync_product_import_running', false );
		$total = (int) get_option( 'erp7sync_product_import_count', 0 );
		$remaining = (int) get_option( 'erp7sync_product_import_remaining', 0 );
		$completed = $total - $remaining;
		$progress = $total > 0 ? round( ( $completed / $total ) * 100 ) : 0;
		$last_sync = get_option( 'erp7sync_product_import_completed_at', '' );

		// Ensure worker continues processing if import is running and jobs are pending
		if ( $is_running && class_exists( 'ERP7Sync_Queue' ) ) {
			$queue_size = ERP7Sync_Queue::size( 'default' );
			if ( $queue_size > 0 || $remaining > 0 ) {
				// Ensure cron is scheduled
				// DISABLED with the queue-worker cron in class-odoo-wc-cron.php.
				// if ( ! wp_next_scheduled( 'erp7sync_process_queue' ) ) {
				// 	wp_schedule_event( time() + 5, 'every_minute', 'erp7sync_process_queue' );
				// }
				
				// Trigger worker to continue processing jobs immediately
				ERP7Sync_Queue::triggerWorker();
				
				// Also schedule an immediate run if there are many jobs
				if ( $queue_size > 20 ) {
					// DISABLED with the queue-worker cron.
					// wp_schedule_single_event( time() + 5, 'erp7sync_process_queue' );
					if ( ! defined( 'DOING_CRON' ) && ! defined( 'WP_INSTALLING' ) ) {
						spawn_cron();
					}
				}
			} elseif ( $queue_size === 0 && $remaining === 0 && ! $this->product_import_has_queue_work() ) {
				// No jobs and no remaining - clean up.
				//
				// The two checks above only know about the legacy ERP7Sync_Queue
				// and the _remaining option. Imports now run on the API queue,
				// where _remaining is known to drift (it is why the progress
				// helper trusts queue counts over the options). Without the
				// third check, merely opening this tab during a live import
				// marked the run finished — killing the progress panel and the
				// global widget while the queue kept working.
				update_option( 'erp7sync_product_import_running', false );
				delete_transient( 'erp7sync_import_in_progress' );
			}
		}

		?>
		<form method="post" action="<?php echo esc_url( erp7sync_admin_tab_url( 'products', $erp7sync_subtab ) ); ?>">
			<?php wp_nonce_field( 'erp7sync_product_settings', 'erp7sync_product_settings_nonce' ); ?>
			
			<!-- Real-Time Sync & Manual Operations - Moved to Top -->
			<div id="wc-odoo-manual-operations-section" class="wc-odoo-settings-section" style="margin: 20px 0; padding: 20px; background: linear-gradient(135deg, #f0f0f5 0%, #ffffff 100%); border: 2px solid #8c8f94; border-left: 5px solid #8c8f94; border-radius: 4px; box-shadow: 0 2px 4px rgba(140, 143, 148, 0.1); <?php echo $show_manual_operations ? '' : 'display: none;'; ?>">
				<div style="display: flex; align-items: center; gap: 10px; margin-bottom: 12px;">
					<span class="dashicons dashicons-update" style="font-size: 24px; color: #8c8f94; width: 24px; height: 24px;"></span>
					<h2 style="margin: 0; color: #8c8f94;"><?php
					if ( $erp7sync_on_media_subtab ) {
						esc_html_e( 'Import images', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
					} elseif ( $erp7sync_on_inventory_subtab ) {
						esc_html_e( 'Inventory sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
					} else {
						esc_html_e( 'Product sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
					}
					?></h2>
				</div>
				<p style="color: #666; margin-bottom: 20px;"><?php
					if ( $erp7sync_on_media_subtab ) {
						esc_html_e( 'Import featured and gallery images for products already linked to Odoo. Product data is not re-imported.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
					} elseif ( $erp7sync_on_inventory_subtab ) {
						esc_html_e( 'Run an inventory sync now, and watch its progress below.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
					} else {
						esc_html_e( 'Run a product sync now, and watch progress below.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
					}
					?></p>
				
				<div class="erp7sync-sync-actions">
					<?php // One wrapper per direction: each is shown by its own master, so a
					// store running export only gets the Export button and nothing else. ?>
					<span id="wc-odoo-product-import-btn-wrap" style="<?php echo $show_product_import_manual ? '' : 'display: none;'; ?>">
					<?php
					// data-saved-on: whether "Enable Product Import" is SAVED on. Ticking
					// the switch shows this button before the change is saved, so the
					// click handler reads this to say "not saved yet" instead of starting
					// an import the server would refuse.
					?>
					<button type="button" id="wc-odoo-realtime-sync-products-btn" class="button erp7sync-sync-btn button-primary" data-saved-on="<?php echo $product_sync_enabled ? '1' : '0'; ?>"
						<?php echo $is_running ? 'disabled data-erp7sync-lock="1"' : ''; ?>
						<?php if ( $is_running ) : ?>
							title="<?php esc_attr_e( 'Sync is currently running', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>"
						<?php endif; ?>>
						<span class="dashicons dashicons-download" aria-hidden="true"></span>
						<?php esc_html_e( 'Import Products', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</button>
					</span>
					<span id="wc-odoo-product-export-btn-wrap" style="<?php echo $show_product_export_manual ? '' : 'display: none;'; ?>">
					<?php
					// data-saved-on: whether "Enable Product Export" is SAVED on. Ticking
					// the switch shows this button before the change is saved, so the
					// click handler reads this to say "not saved yet" instead of starting
					// an export the server would refuse.
					?>
					<button type="button" id="wc-odoo-export-products-btn" class="button erp7sync-sync-btn button-primary" data-saved-on="<?php echo $auto_export_products ? '1' : '0'; ?>"
						<?php echo $is_running ? 'disabled data-erp7sync-lock="1"' : ''; ?>
						<?php if ( $is_running ) : ?>
							title="<?php esc_attr_e( 'Sync is currently running', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>"
						<?php endif; ?>>
						<span class="dashicons dashicons-upload" aria-hidden="true"></span>
						<?php esc_html_e( 'Export Products', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</button>
					</span>
					<span id="wc-odoo-inventory-manual-btn-wrap" style="<?php echo $show_inventory_manual ? '' : 'display: none;'; ?>">
					<button type="button" id="wc-odoo-realtime-sync-inventory-btn" class="button erp7sync-sync-btn button-primary" 
						<?php echo $is_running ? 'disabled data-erp7sync-lock="1"' : ''; ?>
						<?php if ( $is_running ) : ?>
							title="<?php esc_attr_e( 'Sync is currently running', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>"
						<?php endif; ?>>
						<span class="dashicons dashicons-download" aria-hidden="true"></span>
						<?php esc_html_e( 'Import Inventories/Prices', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</button>
					</span>
					<span id="wc-odoo-import-images-btn-wrap" style="<?php echo $show_media_manual ? '' : 'display: none;'; ?>">
					<button type="button" id="wc-odoo-import-images-btn" class="button erp7sync-sync-btn button-primary"
						<?php echo $is_running ? 'disabled data-erp7sync-lock="1"' : ''; ?>
						<?php if ( $is_running ) : ?>
							title="<?php esc_attr_e( 'Sync is currently running', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>"
						<?php endif; ?>>
						<span class="dashicons dashicons-download" aria-hidden="true"></span>
						<?php esc_html_e( 'Import Images', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</button>
					<?php
					// Normally only products with no image are queued: a sweep of
					// a 20,000-product catalogue queues 20,000 jobs to discover
					// that almost none of them have anything to fetch.
					//
					// That is the right default and the wrong only option — an
					// image replaced in Odoo on a product that already has one
					// was unreachable, so the button looked like it ignored the
					// change. The server has always accepted this flag; nothing
					// sent it.
					?>
					<label id="wc-odoo-import-images-all-wrap" for="wc-odoo-import-images-all" class="erp7sync-inline-check">
						<input type="checkbox" id="wc-odoo-import-images-all" value="1">
						<?php esc_html_e( 'Re-check every product, not only those missing an image', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						<span class="description" style="display:block;">
							<?php esc_html_e( 'Slower: every linked product is checked against Odoo. Use after replacing images in Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</span>
					</label>
					</span>
					<?php // Import Refunds lives on the Orders tab, with the other
					// Odoo-to-WooCommerce order actions — see render_orders_tab().
					// It sat here because this is where the manual buttons were,
					// not because a refund is a product. ?>
					<button type="button" id="wc-odoo-stop-realtime-sync-btn" class="button erp7sync-sync-btn erp7sync-button-danger" style="display:none;">
						<span class="dashicons dashicons-dismiss" aria-hidden="true"></span>
						<?php esc_html_e( 'Stop Sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</button>
				</div>
				
				<?php
				// Products auto-created from order lines only ever recorded the Odoo
				// variant id, so inventory sync (which matches on the template)
				// skips them silently. Offer a one-click repair, and only when
				// there is actually something to repair.
				$erp7sync_unlinked = ( $erp7sync_on_media_subtab || ! function_exists( 'erp7sync_find_products_missing_template_id' ) )
					? array( 'count' => 0 )
					: erp7sync_find_products_missing_template_id( 0 );
				if ( ! empty( $erp7sync_unlinked['count'] ) ) :
					?>
					<div class="notice notice-warning inline erp7sync-backfill-notice" style="margin: 0 0 15px;">
						<p>
							<strong><?php esc_html_e( 'Some products are not being inventory-synced', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong><br>
							<?php
							printf(
								/* translators: %d: number of products missing their Odoo template id */
								esc_html__( '%d product(s) came from Odoo via an order, but only their variant id was recorded. Inventory sync matches on the Odoo template, so these are skipped. Linking them is safe and can be re-run.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
								(int) $erp7sync_unlinked['count']
							);
							?>
						</p>
						<p>
							<button type="button" class="button button-secondary" id="erp7sync-backfill-template-ids-btn"
								data-remaining="<?php echo esc_attr( (int) $erp7sync_unlinked['count'] ); ?>">
								<?php esc_html_e( 'Link these products to Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</button>
							<span id="erp7sync-backfill-status" style="margin-left: 8px;"></span>
						</p>
					</div>
				<?php endif; ?>

				<?php
				// Where a failed action says what happened.
				//
				// Every button on this tab used to write its error into the log
				// console inside the progress panel below — and then call
				// slideUp() on that very panel. The message was rendered into
				// something hidden and immediately animated shut, so pressing
				// "Import Images" with nothing to import looked like the button
				// did nothing at all. This sits outside the panel so it survives.
				?>
				<div id="erp7sync-action-notice" class="notice notice-warning inline" style="display:none;" role="status" aria-live="polite">
					<p></p>
				</div>

				<div id="wc-odoo-realtime-sync-progress" class="erp7sync-progress-panel" style="display:none;">
					<?php
					// The panel is shared by product import and export — read the
					// capping context of whichever flow is active.
					$erp7sync_pi_quota_prefix  = ( 'export' === get_option( 'erp7sync_realtime_sync_type', '' ) ) ? 'erp7sync_product_export' : 'erp7sync_product_import';
					$erp7sync_pi_quota_skipped = ( 'media' === get_option( 'erp7sync_realtime_sync_type', '' ) ) ? 0 : (int) get_option( $erp7sync_pi_quota_prefix . '_quota_skipped', 0 );
					$erp7sync_pi_batch_total   = (int) get_option( $erp7sync_pi_quota_prefix . '_batch_total', 0 );
					?>
					<div id="erp7sync-realtime-quota-note" class="erp7sync-quota-note" style="<?php echo $erp7sync_pi_quota_skipped > 0 ? '' : 'display:none;'; ?>">
						<span class="dashicons dashicons-info-outline" aria-hidden="true"></span>
						<span class="erp7sync-quota-note__text">
							<?php
							if ( $erp7sync_pi_quota_skipped > 0 ) {
								printf(
									/* translators: 1: syncing count, 2: total found, 3: skipped count */
									esc_html__( 'Syncing %1$d of %2$d — free plan limit; %3$d skipped until upgrade or monthly reset.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
									max( 0, $erp7sync_pi_batch_total - $erp7sync_pi_quota_skipped ),
									$erp7sync_pi_batch_total,
									$erp7sync_pi_quota_skipped
								);
							}
							?>
						</span>
					</div>
					<?php
					$erp7sync_blocked = function_exists( 'erp7sync_get_sync_blocked_reason' )
						? erp7sync_get_sync_blocked_reason( ( 'export' === get_option( 'erp7sync_realtime_sync_type', '' ) ) ? 'product_export' : 'product_import' )
						: null;
					?>
					<div id="erp7sync-realtime-blocked-note" class="erp7sync-blocked-note" style="<?php echo $erp7sync_blocked ? '' : 'display:none;'; ?>">
						<span class="dashicons dashicons-warning" aria-hidden="true"></span>
						<span class="erp7sync-blocked-note__text"><?php echo $erp7sync_blocked ? esc_html( $erp7sync_blocked['reason'] ) : ''; ?></span>
					</div>
					<h3><?php esc_html_e( 'Sync Progress', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h3>
					<div class="wc-odoo-progress-bar erp7sync-progress-fluid">
						<div id="wc-odoo-realtime-progress-bar" class="wc-odoo-progress-fill" style="width: 0%;"></div>
					</div>
					<p class="wc-odoo-progress-text"><span id="wc-odoo-realtime-progress-text">0%</span></p>
					<div id="wc-odoo-realtime-sync-logs" class="erp7sync-log-console">
						<div style="color: #858585;"><?php esc_html_e( 'Waiting for sync to start...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></div>
					</div>
				</div>

				<?php
				// Each sub-tab reports its OWN last run. This line read the
				// product import's timestamp on all three, so Inventory and
				// Media claimed an import had just completed when what had run
				// was the product import — on Media, often days earlier and
				// about something else entirely.
				$erp7sync_last_label = __( 'Last import completed at:', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				$erp7sync_last_value = $last_sync;
				if ( $erp7sync_on_inventory_subtab ) {
					$erp7sync_last_label = __( 'Last inventory sync completed at:', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
					$erp7sync_last_value = (string) get_option( 'erp7sync_inventory_last_synced_at', '' );
				} elseif ( $erp7sync_on_media_subtab ) {
					$erp7sync_last_label = __( 'Last image import completed at:', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
					$erp7sync_last_value = (string) get_option( 'erp7sync_media_import_completed_at', '' );
				}
				?>
				<?php if ( ! $is_running && $erp7sync_last_value ) : ?>
					<div style="margin-top:10px;">
						<strong><?php echo esc_html( $erp7sync_last_label ); ?></strong>
						<?php echo esc_html( $erp7sync_last_value ); ?>
					</div>
				<?php endif; ?>
			</div>
			
			<div id="wc-odoo-manual-operations-notice" class="notice notice-info" style="margin: 20px 0; <?php echo $show_manual_operations ? 'display: none;' : ''; ?>">
				<?php // Name only the switches that live on the sub-tab in view. Telling
				// someone on Product Sync to enable Inventory Sync sends them to a
				// different screen for a button that would not appear on this one. ?>
				<p><?php
				if ( $erp7sync_on_inventory_subtab ) {
					esc_html_e( 'Turn on “Enable Inventory Sync” to get the inventory run button.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				} elseif ( $erp7sync_on_media_subtab ) {
					esc_html_e( 'Save Media settings, then use Import Images above.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				} else {
					esc_html_e( 'Turn on “Enable Product Import” or “Enable Product Export” to get the matching Manual Operations button.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				}
				?></p>
			</div>
			
			<!-- Sync Settings - Two Column Layout -->
			<div style="display: flex; gap: 20px; flex-wrap: wrap; margin: 20px 0;">
				<!-- Product Sync Column -->
				<?php if ( $erp7sync_show_sync ) : ?>
				<div class="erp7sync-sync-column">
				<div id="wc-odoo-product-import-settings">
				<div class="erp7sync-direction-grid">
				<div class="erp7sync-subcard">
					<div class="erp7sync-subcard__header">
						<span class="dashicons dashicons-download" aria-hidden="true"></span>
						<h3><?php esc_html_e( 'Import from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h3>
					</div>
					<p class="erp7sync-subcard__intro"><?php esc_html_e( 'What the plugin pulls out of Odoo and writes into WooCommerce.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
				<table class="form-table">
					<tr class="erp7sync-master-row">
						<th scope="row">
							<label for="erp7sync_product_sync_enabled"><?php esc_html_e( 'Enable Product Import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_product_sync_enabled" name="erp7sync_product_sync_enabled" value="1" <?php checked( $product_sync_enabled ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Master switch: allow product import from Odoo to WooCommerce', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
						</td>
					</tr>
					<?php
					// Outside the part the master switch folds away: real-time
					// updates work whether or not the scheduled import is on.
					$this->render_realtime_products_row( $unified_settings );
					?>
				</table>
				<div id="wc-odoo-product-import-body"<?php echo $product_sync_enabled ? '' : ' style="display: none;"'; ?>>
				<table class="form-table">
					<tr>
						<th scope="row">
							<label for="erp7sync_product_import_enabled"><?php esc_html_e( 'Enable Product Import Cron', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_product_import_enabled" name="erp7sync_product_import_enabled" value="1" <?php checked( $import_enabled ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Automatically import products from Odoo to WooCommerce', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
						</td>
					</tr>
					<tr id="wc-odoo-sync-frequency-row" style="<?php echo $import_enabled ? '' : 'display: none;'; ?>">
						<th scope="row">
							<label for="erp7sync_product_sync_frequency"><?php esc_html_e( 'Sync Frequency', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<select id="erp7sync_product_sync_frequency" name="erp7sync_product_sync_frequency">
								<option value="hourly" <?php selected( $product_sync_frequency, 'hourly' ); ?>><?php esc_html_e( 'Hourly', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
								<option value="twicedaily" <?php selected( $product_sync_frequency, 'twicedaily' ); ?>><?php esc_html_e( 'Twice Daily', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
								<option value="daily" <?php selected( $product_sync_frequency, 'daily' ); ?>><?php esc_html_e( 'Daily', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'How often to synchronize products from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_product_import_batch_size"><?php esc_html_e( 'Batch Size', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<select id="erp7sync_product_import_batch_size" name="erp7sync_product_import_batch_size">
								<option value="10" <?php selected( $batch_size, 10 ); ?>>10</option>
								<option value="25" <?php selected( $batch_size, 25 ); ?>>25</option>
								<option value="50" <?php selected( $batch_size, 50 ); ?>>50</option>
								<option value="100" <?php selected( $batch_size, 100 ); ?>>100</option>
								<option value="150" <?php selected( $batch_size, 150 ); ?>>150</option>
								<option value="200" <?php selected( $batch_size, 200 ); ?>>200</option>
								<option value="250" <?php selected( $batch_size, 250 ); ?>>250</option>
							</select>
							<p class="description"><?php esc_html_e( 'Total products per import run. The worker dispatches a few at a time to keep the site responsive.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_product_import_update"><?php esc_html_e( 'Update Products', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_product_import_update" name="erp7sync_product_import_update" value="1" <?php checked( $import_update ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Update existing products from Odoo to WooCommerce', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
						</td>
					</tr>
					<tr id="erp7sync-update-fields-row"<?php echo $import_update ? '' : ' hidden'; ?>>
						<th scope="row">
							<span id="erp7sync-update-fields-label"><?php esc_html_e( 'Fields to Update', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
						</th>
						<td>
							<input type="hidden" name="erp7sync_product_import_update_fields_sent" value="1">
							<div class="erp7sync-update-fields" role="group" aria-labelledby="erp7sync-update-fields-label">
								<?php
								$erp7sync_update_fields_on = erp7sync_product_update_fields();
								foreach ( erp7sync_product_update_field_choices() as $erp7sync_field_key => $erp7sync_field_label ) :
									?>
									<label>
										<input type="checkbox" name="erp7sync_product_import_update_fields[]" value="<?php echo esc_attr( $erp7sync_field_key ); ?>" <?php checked( in_array( $erp7sync_field_key, $erp7sync_update_fields_on, true ) ); ?>>
										<?php echo esc_html( $erp7sync_field_label ); ?>
									</label>
								<?php endforeach; ?>
							</div>
							<p class="description" style="margin-top: 8px; color: #646970;"><?php esc_html_e( 'Only the ticked fields change when an existing product is updated from Odoo; untick a field to keep what you set in WooCommerce. New products always get every field. Stock and price follow the Inventory settings.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_product_import_hide_zero_price"><?php esc_html_e( 'Hide Products Priced 0', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_product_import_hide_zero_price" name="erp7sync_product_import_hide_zero_price" value="1" <?php checked( $import_hide_zero_price ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Hide a product from the shop and search results while its price is 0', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
							<p class="description" style="margin-top: 4px; color: #646970;"><?php esc_html_e( 'Sets the product\'s catalog visibility to Hidden when its price in WooCommerce is 0, or its price in Odoo is 0 and prices come from Odoo, on Import Products, Import Inventories/Prices and the automatic price sync, and puts back the visibility it had once it has a price. Products you hid yourself are left hidden. Simple products only.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
				</table>
				<details class="erp7sync-advanced">
					<summary><?php esc_html_e( 'Show advanced options — categories, variant attributes, eCommerce data, exclusions', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></summary>
				<table class="form-table">
					<tr>
						<th scope="row">
							<label for="erp7sync_product_import_inactive"><?php esc_html_e( 'Import Archived Products', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_product_import_inactive" name="erp7sync_product_import_inactive" value="1" <?php checked( $import_inactive ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Also import products archived in Odoo. They arrive as WooCommerce drafts, so nothing archived goes on sale.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
							<p class="description" style="margin-top: 4px; color: #646970;"><?php esc_html_e( 'Off by default: a product is archived in Odoo to get it out of the way, and most shops do not want it back.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_product_import_categories"><?php esc_html_e( 'Import Categories', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_product_import_categories" name="erp7sync_product_import_categories" value="1" <?php checked( $import_categories ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Import product categories from Odoo to WooCommerce', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_product_import_selected_categories_only"><?php esc_html_e( 'Only the Selected Categories', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_product_import_selected_categories_only" name="erp7sync_product_import_selected_categories_only" value="1" <?php checked( ( $unified_settings['product_import_selected_categories_only'] ?? 'no' ) === 'yes' ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Put each product only in the categories selected in Odoo, not in the parent categories above them', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
							<p class="description" style="margin-top: 4px; color: #646970;"><?php esc_html_e( 'The parent categories are still created, so your category tree keeps its shape. Off, a product in "Tools / Trowels" is also put in "Tools". Categories you add to a product in WooCommerce are never removed. Needs Import Categories on.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_product_import_ecommerce_categories"><?php esc_html_e( 'Import eCommerce Categories', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_product_import_ecommerce_categories" name="erp7sync_product_import_ecommerce_categories" value="1" <?php checked( $import_ecommerce_categories ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Also put products in the categories picked on their eCommerce tab in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
							<p class="description" style="margin-top: 4px; color: #646970;"><?php esc_html_e( 'A product in Odoo has one ordinary category, and with the eCommerce app installed as many website categories as you pick on its eCommerce tab. Off, the main category is the only one that comes across, which is how every store starts. Needs Import Categories on, and the matching connector update.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_product_import_extra_category_field"><?php esc_html_e( 'Extra Category Field', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<input type="text" id="erp7sync_product_import_extra_category_field" name="erp7sync_product_import_extra_category_field"
								class="regular-text" style="width: 100%;"
								value="<?php echo esc_attr( $import_extra_category_field ); ?>"
								list="erp7sync_product_import_extra_category_field_options"
								placeholder="<?php esc_attr_e( 'e.g. public_categ_ids', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>">
							<?php if ( ! empty( $import_many2many_fields ) ) : ?>
								<datalist id="erp7sync_product_import_extra_category_field_options">
									<?php foreach ( $import_many2many_fields as $erp7sync_m2m_name => $erp7sync_m2m ) : ?>
										<option value="<?php echo esc_attr( $erp7sync_m2m_name ); ?>" label="<?php echo esc_attr( '' !== $erp7sync_m2m['relation'] ? $erp7sync_m2m['label'] . ' - ' . $erp7sync_m2m['relation'] : $erp7sync_m2m['label'] ); ?>"></option>
									<?php endforeach; ?>
								</datalist>
							<?php endif; ?>
							<p class="description"><?php esc_html_e( 'An Odoo product belongs to one category. If yours belong to several, held in a second field on the product, name that field here and every category comes across, each in the right place in your category tree.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
							<?php if ( ! empty( $import_many2many_fields ) ) : ?>
								<p class="description" style="margin-top: 4px; color: #646970;"><?php esc_html_e( 'Leave it empty if the switch above is all you need - that already asks for public_categ_ids. Name a field here only where your own Odoo keeps those categories somewhere else; the box offers the many-to-many fields read from your Odoo, so you can pick one rather than type it. A name your Odoo does not have is ignored, and the main category still comes across. Needs Import Categories on, and the matching connector update.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
							<?php else : ?>
								<p class="description" style="margin-top: 4px; color: #646970;"><?php esc_html_e( 'Leave it empty if the switch above is all you need - that already asks for public_categ_ids. Name a field here only where your own Odoo keeps those categories somewhere else. Open Settings -> Field mapping once and the box will offer the fields read from your Odoo instead. A name your Odoo does not have is ignored, and the main category still comes across. Needs Import Categories on, and the matching connector update.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_product_import_tags"><?php esc_html_e( 'Import Tags', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_product_import_tags" name="erp7sync_product_import_tags" value="1" <?php checked( $import_tags ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Replace each product\'s WooCommerce tags with its Odoo tags. Off leaves tags you curate in WooCommerce alone.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
							<p class="description" style="margin-top: 4px; color: #646970;"><?php esc_html_e( 'Needs Odoo 17 or newer, which is where product tags were introduced.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_product_import_extra_tags"><?php esc_html_e( 'Add Tags on Import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<input type="text" id="erp7sync_product_import_extra_tags" name="erp7sync_product_import_extra_tags"
								class="regular-text" style="width: 100%;"
								value="<?php echo esc_attr( $import_extra_tags ); ?>"
								placeholder="<?php esc_attr_e( 'e.g. from-odoo, warehouse', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>">
							<p class="description"><?php esc_html_e( 'WooCommerce tags added to every product this import touches, separated by commas. Useful for finding everything that came from Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
							<p class="description" style="margin-top: 4px; color: #646970;"><?php esc_html_e( 'Works whether or not Import Tags is on. With it off, these are added and the product keeps the tags it already has.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_product_import_exclude_tags"><?php esc_html_e( 'Exclude Products by Tags', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<input type="text" id="erp7sync_product_import_exclude_tags" name="erp7sync_product_import_exclude_tags"
								class="regular-text" style="width: 100%;"
								value="<?php echo esc_attr( $import_skip_tags ); ?>"
								placeholder="<?php esc_attr_e( 'e.g. internal, do-not-publish', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>">
							<p class="description"><?php esc_html_e( 'Odoo tag names, separated by commas. A product carrying any of them is never imported.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
							<p class="description" style="margin-top: 4px; color: #646970;"><?php esc_html_e( 'Spell them as Odoo does: the search Odoo runs matches the name exactly. Needs Odoo 17 or newer.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_product_import_attributes_as"><?php esc_html_e( 'Import Variant Attributes as', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<select id="erp7sync_product_import_attributes_as" name="erp7sync_product_import_attributes_as">
								<option value="local" <?php selected( $import_attributes_as, 'local' ); ?>><?php esc_html_e( 'Local Attributes', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
								<option value="global" <?php selected( $import_attributes_as, 'global' ); ?>><?php esc_html_e( 'Global Attributes', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'Local: use attribute and value on the product only (no global taxonomies). Global: create attributes in WooCommerce (shared taxonomies, required for variable products).', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Additional Product Data', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
						<td>
							<fieldset>
								<label style="display: inline-flex; align-items: center; gap: 8px; margin-bottom: 10px;">
									<input type="checkbox" id="erp7sync_product_import_include_description" name="erp7sync_product_import_include_description" value="1" <?php checked( $include_description ); ?>>
									<span><?php esc_html_e( 'Include Description', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
								</label><br>
								<label style="display: inline-flex; align-items: center; gap: 8px;">
									<input type="checkbox" id="erp7sync_product_import_include_other_data" name="erp7sync_product_import_include_other_data" value="1" <?php checked( ( $unified_settings['product_import_include_other_data'] ?? 'yes' ) === 'yes' ); ?>>
									<span><?php esc_html_e( 'Include Other Product Data', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
								</label>
								<br>
								<label style="display: inline-flex; align-items: center; gap: 8px; margin-top: 10px;">
									<input type="checkbox" id="erp7sync_product_import_internal_notes" name="erp7sync_product_import_internal_notes" value="1" <?php checked( ( $unified_settings['product_import_internal_notes'] ?? 'no' ) === 'yes' ); ?>>
									<span><?php esc_html_e( 'Publish Odoo internal notes', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
								</label>
								<p class="description"><?php esc_html_e( 'Off: the public product description comes from Odoo\'s Sales Description, the text Odoo shows customers. On: it comes from Odoo\'s internal Description instead — picking instructions and supplier remarks included. Leave off unless you know that field holds customer-facing copy.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
								<p class="description"><?php esc_html_e( 'Select which additional product details to include during sync. Image import and export are on the Media tab.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
							</fieldset>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Odoo eCommerce Data', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></th>
						<td>
							<fieldset>
								<label style="display: inline-flex; align-items: center; gap: 8px;">
									<input type="checkbox" id="erp7sync_product_import_ecommerce_description" name="erp7sync_product_import_ecommerce_description" value="1" <?php checked( $import_ecommerce_description ); ?>>
									<span><?php esc_html_e( 'Import eCommerce Description', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
								</label>
								<p class="description"><?php esc_html_e( 'Requires the eCommerce (Website Sale) module in Odoo. The description replaces the WooCommerce long description. Product gallery import is on the Media tab.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
								<?php if ( $ecommerce_module_missing ) : ?>
									<p class="description" style="margin-top: 4px; color: #d63638;"><?php esc_html_e( 'This Odoo database has no eCommerce description or product media fields — the eCommerce (Website Sale) module does not look installed. This setting is skipped until it is.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
								<?php endif; ?>
							</fieldset>
						</td>
					</tr>
					<?php $this->render_import_translations_row( $unified_settings ); ?>
					<tr>
						<th scope="row">
							<label for="erp7sync_product_import_exclude_categories"><?php esc_html_e( 'Exclude Products by Categories', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<select id="erp7sync_product_import_exclude_categories" name="erp7sync_product_import_exclude_categories[]" multiple="multiple" style="width: 100%; min-height: 100px;">
							<?php foreach ( $odoo_categories as $cat_id => $cat_name ) : ?>
									<option value="<?php echo esc_attr( $cat_id ); ?>" <?php selected( in_array( $cat_id, $exclude_categories ) ); ?>>
										<?php echo esc_html( $cat_name ); ?>
									</option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Select categories to exclude from product import. Products in these categories will not be imported.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
							<p class="description" style="margin-top: 4px; color: #646970;"><?php esc_html_e( 'Tip: Use Ctrl+click (Windows/Linux) or Cmd+click (Mac) to select or deselect multiple items.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_product_import_exclude_template_ids"><?php esc_html_e( 'Exclude Products by Odoo ID', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<textarea id="erp7sync_product_import_exclude_template_ids"
								name="erp7sync_product_import_exclude_template_ids"
								rows="3" style="width: 100%;"
								placeholder="<?php esc_attr_e( 'e.g. 1042, 1043, 2011', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>"><?php echo esc_textarea( $exclude_template_ids ); ?></textarea>
							<p class="description"><?php esc_html_e( 'Odoo product template IDs that should never be imported. Separate them with commas, spaces or new lines — pasting a column from a spreadsheet works.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
							<p class="description" style="margin-top: 4px; color: #646970;"><?php esc_html_e( 'The ID is the number in the Odoo product URL, after id=. Use this for the handful a category cannot describe; use the categories above for a whole group.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_product_import_ready_field"><?php esc_html_e( 'Only import products marked ready in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<input type="text" id="erp7sync_product_import_ready_field"
								name="erp7sync_product_import_ready_field"
								class="regular-text"
								value="<?php echo esc_attr( $ready_field ); ?>"
								placeholder="<?php esc_attr_e( 'e.g. gama_web_ready', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>" />
							<p class="description"><?php esc_html_e( 'The name of a Yes/No field you have added to the product template in Odoo. Only products where it is ticked will be imported. Leave empty to import every product, which is what happens on a store that has never set this.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
							<p class="description" style="margin-top: 4px; color: #646970;"><?php esc_html_e( 'Use this to keep half-finished products off the website: tick the field in Odoo once a product has its description, images and price. The field name is checked against Odoo when you save. If the field is later removed in Odoo, imports stop rather than publishing the products you were holding back, and the sync log says so.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
				</table>
				</details>
				</div><!-- #wc-odoo-product-import-body -->
				</div><!-- .erp7sync-subcard (import) -->

				<div class="erp7sync-subcard">
					<div class="erp7sync-subcard__header">
						<span class="dashicons dashicons-upload" aria-hidden="true"></span>
						<h3><?php esc_html_e( 'Export to Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h3>
					</div>
					<p class="erp7sync-subcard__intro"><?php esc_html_e( 'What the plugin sends from WooCommerce back to Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
				<table class="form-table">
					<tr class="erp7sync-master-row">
						<th scope="row">
							<label for="erp7sync_auto_sync_products"><?php esc_html_e( 'Enable Product Export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_auto_sync_products" name="erp7sync_auto_sync_products" value="1" <?php checked( $auto_export_products ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Master switch: allow products to be sent to Odoo. Use the Export Products button, or turn on the setting below to send each product as it is saved', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
						</td>
					</tr>
				</table>
				<div id="wc-odoo-product-export-body"<?php echo $auto_export_products ? '' : ' style="display: none;"'; ?>>
				<table class="form-table">
					<tr>
						<th scope="row">
							<label for="erp7sync_product_export_on_save"><?php esc_html_e( 'Export as products are saved', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_product_export_on_save" name="erp7sync_product_export_on_save" value="1" <?php checked( $export_on_save ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Send each product to Odoo the moment it is saved', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
							<p class="description">
								<?php esc_html_e( 'Off by default. With this on, anything that saves products in bulk — a CSV import, a bulk edit, another plugin — sends one request to Odoo per product, which is the usual cause of timeouts during an import. Leave it off and use the Export Products button instead.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_product_export_price"><?php esc_html_e( 'Export Price', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_product_export_price" name="erp7sync_product_export_price" value="1" <?php checked( $export_price ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Send the WooCommerce price to Odoo when a product is exported — the sale price while a sale is running, otherwise the regular price. Odoo keeps one sales price per product, so only the price a customer actually pays is sent. Off leaves the Odoo price untouched, so pricing stays owned by Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_product_export_update_price"><?php esc_html_e( 'Update price on existing products', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_product_export_update_price" name="erp7sync_product_export_update_price" value="1" <?php checked( $export_update_price ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Change the price in Odoo for products it already has', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
							<p class="description">
								<?php esc_html_e( 'Off, an export still gives a NEW product its price — there is nothing to preserve — but never changes the price of one Odoo already has. Leave it off where Odoo owns pricing, so a sync can carry names, SKUs, categories and stock without touching a price someone set in Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_product_export_inactive"><?php esc_html_e( 'Export Unpublished Products', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_product_export_inactive" name="erp7sync_product_export_inactive" value="1" <?php checked( $export_inactive ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Also export drafts, pending and private products. Anything not published is archived in Odoo, so the two stay in step.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
							<p class="description" style="margin-top: 4px; color: #646970;"><?php esc_html_e( 'Off by default. With it on, publishing a product in WooCommerce un-archives it in Odoo, and unpublishing archives it again.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_product_export_categories"><?php esc_html_e( 'Export Product Categories', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_product_export_categories" name="erp7sync_product_export_categories" value="1" <?php checked( $export_categories ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Create missing Odoo categories from WooCommerce (including parents) and set the product\'s Odoo category after export. Off leaves Odoo categories untouched.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_product_export_tags"><?php esc_html_e( 'Export Product Tags', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_product_export_tags" name="erp7sync_product_export_tags" value="1" <?php checked( $export_tags ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Create missing Odoo tags from WooCommerce and set the product\'s Odoo tags to match. Off leaves Odoo tags untouched.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
							<p class="description" style="margin-top: 4px; color: #646970;"><?php esc_html_e( 'Needs Odoo 17 or newer. Removing every tag in WooCommerce clears the Odoo tags too.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_product_export_extra_tags"><?php esc_html_e( 'Add Tags on Export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<input type="text" id="erp7sync_product_export_extra_tags" name="erp7sync_product_export_extra_tags"
								class="regular-text" style="width: 100%;"
								value="<?php echo esc_attr( $export_extra_tags ); ?>"
								placeholder="<?php esc_attr_e( 'e.g. from-webshop, online', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>">
							<p class="description"><?php esc_html_e( 'Odoo tags added to every product this store exports, separated by commas. Created in Odoo if they do not exist yet.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
							<p class="description" style="margin-top: 4px; color: #646970;"><?php esc_html_e( 'Works whether or not Export Product Tags is on. With it off, these are added and nothing Odoo already has is removed.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_product_export_exclude_tags"><?php esc_html_e( 'Exclude Products by Tags', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<input type="text" id="erp7sync_product_export_exclude_tags" name="erp7sync_product_export_exclude_tags"
								class="regular-text" style="width: 100%;"
								value="<?php echo esc_attr( $export_skip_tags ); ?>"
								placeholder="<?php esc_attr_e( 'e.g. draft, not-for-odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>">
							<p class="description"><?php esc_html_e( 'WooCommerce tag names, separated by commas. A product carrying any of them is never sent to Odoo, and neither are its variations.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
							<p class="description" style="margin-top: 4px; color: #646970;"><?php esc_html_e( 'Case does not matter here: "Draft" and "draft" are the same tag.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_product_export_exclude_categories"><?php esc_html_e( 'Exclude Products by Categories', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<select id="erp7sync_product_export_exclude_categories" name="erp7sync_product_export_exclude_categories[]" multiple="multiple" style="width: 100%; min-height: 100px;">
								<?php foreach ( $erp7sync_wc_categories as $erp7sync_term_id => $erp7sync_term_name ) : ?>
									<option value="<?php echo esc_attr( $erp7sync_term_id ); ?>" <?php selected( in_array( (int) $erp7sync_term_id, $erp7sync_export_exclude_cats, true ) ); ?>>
										<?php echo esc_html( $erp7sync_term_name ); ?>
									</option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'WooCommerce categories to keep out of Odoo. Products in these categories are never exported, and neither are their variations.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
							<p class="description" style="margin-top: 4px; color: #646970;"><?php esc_html_e( 'Tip: Use Ctrl+click (Windows/Linux) or Cmd+click (Mac) to select or deselect multiple items.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_product_export_exclude_ids"><?php esc_html_e( 'Exclude Products by ID', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<textarea id="erp7sync_product_export_exclude_ids"
								name="erp7sync_product_export_exclude_ids"
								rows="3" style="width: 100%;"
								placeholder="<?php esc_attr_e( 'e.g. 1042, 1043, 2011', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>"><?php echo esc_textarea( $erp7sync_export_exclude_ids ); ?></textarea>
							<p class="description"><?php esc_html_e( 'WooCommerce product IDs that should never be sent to Odoo. Separate them with commas, spaces or new lines.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
							<p class="description" style="margin-top: 4px; color: #646970;"><?php esc_html_e( 'These are WooCommerce IDs, not Odoo ones — the number in the product edit URL after post=. Excluding a product excludes its variations too.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
							<?php
							// The field carries both sources now, so the note explains
							// what deleting a line does rather than listing the products
							// a second time.
							$erp7sync_pp_total = erp7sync_products_excluded_on_their_page_count();
							if ( $erp7sync_pp_total > 0 ) :
								?>
								<p class="description" style="margin-top: 6px; color: #646970;">
									<?php
									printf(
										/* translators: %d: number of products excluded from their own product page */
										esc_html( _n( '%d of these is ticked as "Exclude from Odoo sync" on its own product page. Removing it from this list unticks it there.', '%d of these are ticked as "Exclude from Odoo sync" on their own product pages. Removing one from this list unticks it there.', $erp7sync_pp_total, 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ),
										(int) $erp7sync_pp_total
									);
									?>
								</p>
							<?php endif; ?>
						</td>
					</tr>
				</table>
				</div><!-- #wc-odoo-product-export-body -->
				</div><!-- .erp7sync-subcard (export) -->
				</div><!-- .erp7sync-direction-grid -->

				</div>

				<?php submit_button( __( 'Save Product Sync Settings', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), 'primary', 'submit_product_sync', false ); ?>
			</div>
				<?php endif; ?>

				<!-- Media Column -->
				<?php if ( $erp7sync_show_media ) : ?>
				<div id="wc-odoo-product-media-column" class="erp7sync-sync-column">
				<div class="erp7sync-direction-grid">
				<div class="erp7sync-subcard">
					<div class="erp7sync-subcard__header">
						<span class="dashicons dashicons-format-image" aria-hidden="true"></span>
						<h3><?php esc_html_e( 'Import from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h3>
					</div>
					<p class="erp7sync-subcard__intro"><?php esc_html_e( 'Which images the plugin pulls from Odoo into WooCommerce. Import Images above uses these settings and does not re-import product data.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
				<table class="form-table">
					<tr>
						<th scope="row">
							<label for="erp7sync_product_import_include_images"><?php esc_html_e( 'Include Images', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_product_import_include_images" name="erp7sync_product_import_include_images" value="1" <?php checked( $include_images ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Import the Odoo product image as the WooCommerce featured image.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
							<p class="description"><?php esc_html_e( 'Images are added right after the products are imported, in a separate step, so large photos can never hold up or break the import.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr id="erp7sync-import-image-size-row"<?php echo $include_images ? '' : ' style="display: none;"'; ?>>
						<th scope="row">
							<label for="erp7sync_product_import_image_size"><?php esc_html_e( 'Image size', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<select id="erp7sync_product_import_image_size" name="erp7sync_product_import_image_size">
								<?php
								$erp7sync_image_sizes = function_exists( 'erp7sync_product_import_image_sizes' ) ? erp7sync_product_import_image_sizes() : array( 'image_1920' => __( '1920 px (original)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
								foreach ( $erp7sync_image_sizes as $erp7sync_size_field => $erp7sync_size_label ) :
									?>
									<option value="<?php echo esc_attr( $erp7sync_size_field ); ?>" <?php selected( $import_image_size, $erp7sync_size_field ); ?>><?php echo esc_html( $erp7sync_size_label ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Which Odoo image to import for the featured image and the eCommerce gallery. Larger sizes slow the import because each photo is bigger to download.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_product_import_ecommerce_gallery"><?php esc_html_e( 'Import eCommerce Media (product gallery)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_product_import_ecommerce_gallery" name="erp7sync_product_import_ecommerce_gallery" value="1" <?php checked( $import_ecommerce_gallery ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Replace the WooCommerce product gallery with Odoo eCommerce media, in Odoo\'s order, using the image size above. The featured image still comes from the product image.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
							<p class="description"><?php esc_html_e( 'Requires the eCommerce (Website Sale) module in Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
							<?php if ( $ecommerce_module_missing ) : ?>
								<p class="description" style="margin-top: 4px; color: #d63638;"><?php esc_html_e( 'This Odoo database has no eCommerce product media fields — the eCommerce (Website Sale) module does not look installed. This setting is skipped until it is.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
				</table>
				</div><!-- .erp7sync-subcard (media import) -->

				<div class="erp7sync-subcard">
					<div class="erp7sync-subcard__header">
						<span class="dashicons dashicons-upload" aria-hidden="true"></span>
						<h3><?php esc_html_e( 'Export to Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h3>
					</div>
					<p class="erp7sync-subcard__intro"><?php esc_html_e( 'Which images the plugin sends from WooCommerce back to Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
				<table class="form-table">
					<tr>
						<th scope="row">
							<label for="erp7sync_product_export_images"><?php esc_html_e( 'Export Product Images', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_product_export_images" name="erp7sync_product_export_images" value="1" <?php checked( $export_images ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Send the WooCommerce featured image to Odoo when exporting products (sent as a separate call after the product itself)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_product_export_gallery"><?php esc_html_e( 'Export Product Gallery', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_product_export_gallery" name="erp7sync_product_export_gallery" value="1" <?php checked( $export_gallery ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Also send the product gallery to Odoo\'s extra product images, in the same order', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
							<p class="description"><?php esc_html_e( 'Works with Export Product Images on, for products that have a featured image. Each picture is uploaded once; an unchanged gallery is not sent again. An image you remove from the gallery is removed from Odoo too, but images added in Odoo are never deleted. Requires the eCommerce (Website Sale) module in Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
							<?php if ( $gallery_module_missing ) : ?>
								<p class="description" style="margin-top: 4px; color: #d63638;"><?php esc_html_e( 'This Odoo database has no extra product images — the eCommerce (Website Sale) module does not look installed. Galleries are not sent until it is.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_product_export_images_update"><?php esc_html_e( 'Update Images on Re-export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_product_export_images_update" name="erp7sync_product_export_images_update" value="1" <?php checked( $export_images_update ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Also refresh the Odoo image when a product is exported again. When off, images are only set for newly created Odoo products (Odoo-side image edits are preserved).', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
						</td>
					</tr>
				</table>
				</div><!-- .erp7sync-subcard (media export) -->
				</div><!-- .erp7sync-direction-grid -->

				<?php submit_button( __( 'Save Media Settings', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), 'primary', 'submit_product_media', false ); ?>
				</div>
				<?php endif; ?>
			
				<!-- Inventory Sync Column -->
				<?php if ( $erp7sync_show_inventory ) : ?>
				<div id="wc-odoo-inventory-sync-column" class="erp7sync-sync-column">
					<div class="erp7sync-direction-grid">
					<div class="erp7sync-subcard">
						<div class="erp7sync-subcard__header">
							<span class="dashicons dashicons-download" aria-hidden="true"></span>
							<h3><?php esc_html_e( 'Import from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h3>
						</div>
						<p class="erp7sync-subcard__intro"><?php esc_html_e( 'Stock levels and prices pulled out of Odoo and written onto WooCommerce products.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
					<table class="form-table">
						<tr class="erp7sync-master-row">
							<th scope="row">
								<label for="erp7sync_inventory_sync_enabled"><?php esc_html_e( 'Enable Inventory Sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
							</th>
							<td>
								<label style="display: inline-flex; align-items: center; gap: 8px;">
									<input type="checkbox" id="erp7sync_inventory_sync_enabled" name="erp7sync_inventory_sync_enabled" value="1" <?php checked( $inventory_sync_enabled ); ?>>
									<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Master switch for all inventory-related settings (stock sync, price sync).', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
								</label>
							</td>
						</tr>
					</table>
					<div id="wc-odoo-inventory-sync-settings" style="<?php echo $inventory_sync_enabled ? '' : 'display: none;'; ?>">
					<table class="form-table">
						<tr>
							<th scope="row">
								<label for="erp7sync_product_import_update_stocks"><?php esc_html_e( 'Enable Stock Sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
							</th>
							<td>
								<label style="display: inline-flex; align-items: center; gap: 8px;">
									<input type="checkbox" id="erp7sync_product_import_update_stocks" name="erp7sync_product_import_update_stocks" value="1" <?php checked( $import_update_stocks ); ?>>
									<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Sync stock quantities from Odoo to WooCommerce, on the schedule above and when you run an inventory sync by hand.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
								</label>
							</td>
						</tr>
						<tr>
							<th scope="row">
								<label><?php esc_html_e( 'Real-Time Stock', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
							</th>
							<td>
								<?php
								// One button. Everything in Odoo is set up for the
								// merchant when they press it, and removed again when
								// they press it off, so there is nothing for them to
								// configure over there.
								$erp7sync_rt_on = ( $unified_settings['realtime_stock_enabled'] ?? 'no' ) === 'yes';
								?>
								<button type="button" class="button" id="erp7sync-realtime-stock-toggle" data-on="<?php echo $erp7sync_rt_on ? '1' : '0'; ?>">
									<?php echo $erp7sync_rt_on
										? esc_html__( 'Turn off real-time stock', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
										: esc_html__( 'Turn on real-time stock', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
								</button>
								<?php
								// Carries the current state through a save of this tab.
								// The button owns the setting, so without this the form
								// would read "no checkbox submitted" and switch the
								// feature off every time the merchant saved the page.
								?>
								<input type="hidden" id="erp7sync_realtime_stock_enabled" name="erp7sync_realtime_stock_enabled" value="<?php echo $erp7sync_rt_on ? 'yes' : 'no'; ?>">
								<?php
								// A rule can be live in the merchant's Odoo while this
								// store throws away everything it sends, because stock
								// from Odoo is switched off above. Saying "Odoo is
								// sending stock changes as they happen" in that state is
								// how a merchant spends an afternoon wondering why
								// nothing moves: the events really do arrive, and the
								// store really does discard them.
								$erp7sync_rt_refusal = ( $erp7sync_rt_on && function_exists( 'erp7sync_stock_push_refusal' ) )
									? erp7sync_stock_push_refusal()
									: '';
								?>
								<?php
								// Real-time stock is switched on for one store at a
								// time: a store whose Odoo passes every check still
								// waits for the service to allow it. That answer came
								// back inside an AJAX call, so it is read from the
								// store's own record here — otherwise this page would
								// offer the button again with nothing saying a request
								// is already waiting.
								$erp7sync_rt_access = ( ! $erp7sync_rt_on && function_exists( 'erp7sync_realtime_stock_access_notice' ) )
									? erp7sync_realtime_stock_access_notice()
									: '';
								?>
								<p class="description" id="erp7sync-realtime-stock-status">
									<?php if ( $erp7sync_rt_on && '' !== $erp7sync_rt_refusal ) : ?>
										<?php esc_html_e( 'Odoo is sending stock changes, but this store is ignoring them: Enable Inventory Sync and Enable Stock Sync both have to be on before a pushed quantity is written.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
									<?php elseif ( '' !== $erp7sync_rt_access ) : ?>
										<?php echo esc_html( $erp7sync_rt_access ); ?>
									<?php elseif ( $erp7sync_rt_on ) : ?>
										<?php esc_html_e( 'Odoo is sending stock changes as they happen. The scheduled sync keeps running as a safety net.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
									<?php else : ?>
										<?php esc_html_e( 'Stock is read on the schedule above. Turn this on and Odoo will tell the store the moment a quantity changes. Needs Odoo 17 or newer.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
									<?php endif; ?>
								</p>
							</td>
						</tr>
						<tr>
							<th scope="row">
								<label for="erp7sync_product_import_update_price"><?php esc_html_e( 'Enable Price Sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
							</th>
							<td>
								<label style="display: inline-flex; align-items: center; gap: 8px;">
									<input type="checkbox" id="erp7sync_product_import_update_price" name="erp7sync_product_import_update_price" value="1" <?php checked( $import_update_price ); ?>>
									<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Sync prices from Odoo to WooCommerce, on the schedule above and when you run an inventory sync by hand.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
								</label>
							</td>
						</tr>
						<tr>
							<th scope="row"></th>
							<td style="padding-top: 0;">
								<p class="description" style="margin: 0;">
									<strong><?php esc_html_e( 'These two apply to both the scheduled sync and a sync you run by hand.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
									<?php esc_html_e( 'Turn Enable Price Sync off and your WooCommerce prices are left alone either way, so stock can be pulled from Odoo without touching them. Product import never sets price or stock — the inventory sync owns them.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
								</p>
							</td>
						</tr>
						<?php
						$erp7sync_gp_pairs  = function_exists( 'erp7sync_group_prices_pairs' ) ? erp7sync_group_prices_pairs() : array();
						$erp7sync_gp_roles  = wp_roles()->get_names();
						unset( $erp7sync_gp_roles['administrator'] );
						$erp7sync_gp_shown  = array();
						foreach ( $this->get_cached_data_items( 'price_lists' ) as $erp7sync_gp_item ) {
							$erp7sync_gp_id = isset( $erp7sync_gp_item['id'] ) ? absint( $erp7sync_gp_item['id'] ) : 0;
							$erp7sync_gp_co = $this->extract_many2one_id( $erp7sync_gp_item['company'] ?? null );
							// The store's company's lists, and the ones Odoo shares with every company.
							if ( $erp7sync_gp_id && ( ! $selected_company || ! $erp7sync_gp_co || $erp7sync_gp_co === $selected_company ) ) {
								$erp7sync_gp_shown[] = $erp7sync_gp_item;
							}
						}
						// Names alone repeat ("Default" in every company), so lists that
						// share one are told apart by company and currency.
						$erp7sync_gp_lists = function_exists( 'erp7sync_price_list_labels' ) ? erp7sync_price_list_labels( $erp7sync_gp_shown ) : array();
						$erp7sync_gp_rows   = array();
						foreach ( $erp7sync_gp_pairs as $erp7sync_gp_role => $erp7sync_gp_list ) {
							$erp7sync_gp_rows[] = array( $erp7sync_gp_role, $erp7sync_gp_list );
						}
						while ( count( $erp7sync_gp_rows ) < ERP7SYNC_GROUP_PRICES_MAX ) {
							$erp7sync_gp_rows[] = array( '', 0 );
						}
						$erp7sync_gp_status = get_option( 'erp7sync_group_prices_status', array() );
						?>
						<tr id="erp7sync-group-prices-row">
							<th scope="row">
								<label for="erp7sync_group_prices_0_role"><?php esc_html_e( 'Prices by customer group', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
							</th>
							<td>
								<p class="description" style="margin-top: 0;"><?php esc_html_e( 'Pair a WordPress role with an Odoo price list, and logged-in customers with that role see and pay that list\'s prices. Everyone else, guests included, sees your normal prices. A customer pays the lower price when your shop\'s own price is on sale below it. Group prices are read from Odoo with the price sync above, and shown as the customer\'s own price, not as a sale.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
								<table class="erp7sync-group-prices" style="border-collapse: collapse; max-width: 100%;">
									<?php foreach ( $erp7sync_gp_rows as $erp7sync_gp_i => $erp7sync_gp_row ) : ?>
									<?php // Unused pairs are marked so the screen can fold them away behind "Add another group". ?>
									<tr data-erp7sync-gp-empty="<?php echo ( '' === $erp7sync_gp_row[0] && ! $erp7sync_gp_row[1] ) ? '1' : '0'; ?>">
										<td style="padding: 6px 12px 6px 0; vertical-align: top;">
											<label class="erp7sync-gp-label" style="display: block; font-size: 12px; color: #50575e; margin-bottom: 2px;" for="erp7sync_group_prices_<?php echo esc_attr( $erp7sync_gp_i ); ?>_role"><?php esc_html_e( 'Role', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
											<select id="erp7sync_group_prices_<?php echo esc_attr( $erp7sync_gp_i ); ?>_role" name="erp7sync_group_prices[<?php echo esc_attr( $erp7sync_gp_i ); ?>][role]" style="max-width: 100%;">
												<option value=""><?php esc_html_e( 'Choose a role...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
												<?php foreach ( $erp7sync_gp_roles as $erp7sync_gp_slug => $erp7sync_gp_name ) : ?>
												<option value="<?php echo esc_attr( $erp7sync_gp_slug ); ?>" <?php selected( $erp7sync_gp_row[0], $erp7sync_gp_slug ); ?>><?php echo esc_html( translate_user_role( $erp7sync_gp_name ) ); ?></option>
												<?php endforeach; ?>
											</select>
										</td>
										<td style="padding: 6px 0; vertical-align: top;">
											<label class="erp7sync-gp-label" style="display: block; font-size: 12px; color: #50575e; margin-bottom: 2px;" for="erp7sync_group_prices_<?php echo esc_attr( $erp7sync_gp_i ); ?>_pricelist"><?php esc_html_e( 'Odoo price list', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
											<select id="erp7sync_group_prices_<?php echo esc_attr( $erp7sync_gp_i ); ?>_pricelist" name="erp7sync_group_prices[<?php echo esc_attr( $erp7sync_gp_i ); ?>][pricelist]" style="max-width: 100%;">
												<option value=""><?php esc_html_e( 'Choose a price list...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
												<?php foreach ( $erp7sync_gp_lists as $erp7sync_gp_id => $erp7sync_gp_label ) : ?>
												<option value="<?php echo esc_attr( $erp7sync_gp_id ); ?>" <?php selected( (int) $erp7sync_gp_row[1], (int) $erp7sync_gp_id ); ?>><?php echo esc_html( $erp7sync_gp_label ); ?></option>
												<?php endforeach; ?>
												<?php if ( $erp7sync_gp_row[1] && ! isset( $erp7sync_gp_lists[ $erp7sync_gp_row[1] ] ) ) : ?>
												<option value="<?php echo esc_attr( $erp7sync_gp_row[1] ); ?>" selected>
													<?php
													/* translators: %d: Odoo price list ID */
													echo esc_html( sprintf( __( 'Price list %d (not loaded yet)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), (int) $erp7sync_gp_row[1] ) );
													?>
												</option>
												<?php endif; ?>
											</select>
										</td>
									</tr>
									<?php endforeach; ?>
								</table>
								<p style="margin: 8px 0 0; display: flex; flex-wrap: wrap; align-items: center; gap: 8px 16px;">
									<button type="button" class="button-link" id="erp7sync-group-prices-add" hidden><?php esc_html_e( '+ Add another group', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></button>
									<?php
									// The price lists come from the plugin's cache, refreshed once a day, so a
									// list made in Odoo since then is missing until it is refreshed: here, in
									// place, rather than on another tab.
									?>
									<button type="button" class="button button-secondary" id="erp7sync-group-prices-refresh"
										data-company="<?php echo esc_attr( (string) (int) $selected_company ); ?>"
										data-all-companies="<?php esc_attr_e( 'All companies', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>"
										<?php /* translators: %d: Price list ID */ ?>
										data-unnamed="<?php esc_attr_e( 'Price List #%d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>"
										data-loading="<?php esc_attr_e( 'Refreshing...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>"
										data-done="<?php esc_attr_e( 'Price lists refreshed from Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>"
										data-error="<?php esc_attr_e( 'Could not refresh the price lists. Check the connection on the Health tab.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>"
										<?php /* translators: %d: Odoo price list ID */ ?>
										data-missing="<?php esc_attr_e( 'Price list %d (not loaded yet)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>"><?php esc_html_e( 'Refresh price lists', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></button>
									<span class="description" id="erp7sync-group-prices-refresh-status" aria-live="polite"><?php echo empty( $erp7sync_gp_lists ) ? '' : esc_html__( 'Made a price list in Odoo that is not here yet? Refresh the price lists.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
								</p>
								<?php if ( empty( $erp7sync_gp_lists ) ) : ?>
								<p class="description" id="erp7sync-group-prices-none"><?php esc_html_e( 'No price lists loaded yet. Use Refresh price lists to read them from Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
								<?php endif; ?>
								<?php if ( $erp7sync_gp_pairs && ! $import_update_price ) : ?>
								<p class="description"><?php esc_html_e( 'Turn on Enable Price Sync to read these prices from Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
								<?php endif; ?>
								<?php if ( is_array( $erp7sync_gp_status ) && 'needs_connector' === ( $erp7sync_gp_status['state'] ?? '' ) ) : ?>
								<p class="description" style="color: #b32d2e;"><?php esc_html_e( 'The connector this store uses does not offer group prices yet, so customers see your normal prices.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
								<?php elseif ( is_array( $erp7sync_gp_status ) && ! empty( $erp7sync_gp_status['notes'] ) ) : ?>
									<?php foreach ( (array) $erp7sync_gp_status['notes'] as $erp7sync_gp_note ) : ?>
								<p class="description"><?php echo esc_html( (string) $erp7sync_gp_note ); ?></p>
									<?php endforeach; ?>
								<?php endif; ?>
							</td>
						</tr>
						<tr id="wc-odoo-inventory-frequency-row" style="<?php echo ( $import_update_stocks || $import_update_price ) ? '' : 'display: none;'; ?>">
							<th scope="row">
								<label for="erp7sync_inventory_sync_frequency"><?php esc_html_e( 'Sync Frequency', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
							</th>
							<td>
								<select id="erp7sync_inventory_sync_frequency" name="erp7sync_inventory_sync_frequency" style="width: 200px;">
									<?php foreach ( erp7sync_inventory_sync_frequencies() as $erp7sync_freq => $erp7sync_freq_label ) : ?>
										<option value="<?php echo esc_attr( $erp7sync_freq ); ?>" <?php selected( $inventory_sync_frequency, $erp7sync_freq ); ?>><?php echo esc_html( $erp7sync_freq_label ); ?></option>
									<?php endforeach; ?>
								</select>
								<p class="description"><?php esc_html_e( 'How often to synchronize inventory and prices from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
								<p class="description" style="margin-top: 4px; color: #646970;"><?php esc_html_e( 'Every 15 minutes suits a shop selling the same stock over the counter and online, where an hour is long enough to sell the last one twice. It asks Odoo four times as often, so choose a longer gap on a large catalogue or an Odoo that rate-limits.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row">
								<label for="erp7sync_inventory_sync_quantity_type"><?php esc_html_e( 'Choose Quantity Type to Sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
							</th>
							<td>
								<select id="erp7sync_inventory_sync_quantity_type" name="erp7sync_inventory_sync_quantity_type">
									<option value="available" <?php selected( $inventory_sync_quantity_type, 'available' ); ?>><?php esc_html_e( 'Quantity Available', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
									<option value="on_hand" <?php selected( $inventory_sync_quantity_type, 'on_hand' ); ?>><?php esc_html_e( 'Quantity On Hand', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
								</select>
								<p class="description"><?php esc_html_e( 'Select which quantity type to synchronize from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row">
								<label for="erp7sync_inventory_sync_skip_zero_qty"><?php esc_html_e( 'Do not sync Zero Qty', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
							</th>
							<td>
								<label style="display: inline-flex; align-items: center; gap: 8px;">
									<input type="checkbox" id="erp7sync_inventory_sync_skip_zero_qty" name="erp7sync_inventory_sync_skip_zero_qty" value="1" <?php checked( $inventory_sync_skip_zero_qty ); ?>>
									<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'When checked, products with 0 stock will be skipped. When unchecked, all products including zero stock will be synced.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
								</label>
							</td>
						</tr>
						<tr>
							<th scope="row">
								<label for="erp7sync_inventory_sync_categories"><?php esc_html_e( 'Sync Inventory by Category', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
							</th>
							<td>
								<?php if ( empty( $odoo_categories ) ) : ?>
									<p class="description" style="color: #d63638; margin-bottom: 10px;">
										<?php esc_html_e( 'No categories available on Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
									</p>
									<button type="button" id="refresh-inventory-categories-btn" class="button button-secondary">
										<span class="dashicons dashicons-update"></span>
										<?php esc_html_e( 'Refresh Categories', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
									</button>
								<?php else : ?>
									<div style="display: flex; gap: 8px; align-items: flex-start;">
										<select id="erp7sync_inventory_sync_categories" name="erp7sync_inventory_sync_categories[]" multiple="multiple" style="width: 100%; min-height: 100px;"
											data-source="categories"
											data-preloaded="<?php echo ! empty( $odoo_categories ) ? 'true' : 'false'; ?>">
											<?php foreach ( $odoo_categories as $cat_id => $cat_name ) : ?>
												<option value="<?php echo esc_attr( $cat_id ); ?>" <?php selected( in_array( $cat_id, $inventory_sync_categories ) ); ?>>
													<?php echo esc_html( $cat_name ); ?>
												</option>
											<?php endforeach; ?>
										</select>
										<button type="button" id="refresh-inventory-categories-btn" class="button button-secondary" style="flex-shrink: 0;">
											<span class="dashicons dashicons-update"></span>
										</button>
									</div>
								<?php endif; ?>
								<p class="description"><?php esc_html_e( 'Select specific product categories to sync inventory from Odoo. Leave this option disabled to sync all products.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
								<p class="description" style="margin-top: 4px; color: #646970;"><?php esc_html_e( 'Tip: Use Ctrl+click (Windows/Linux) or Cmd+click (Mac) to select or deselect multiple items.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row">
								<label for="erp7sync_inventory_sync_warehouses"><?php esc_html_e( 'Select Warehouses', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
							</th>
							<td>
								<?php if ( empty( $selected_company ) ) : ?>
									<p class="description" style="color: #d63638;"><?php esc_html_e( 'Please select a company first in the Configurations tab to load warehouses.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
								<?php else : ?>
									<div style="display: flex; gap: 8px; align-items: flex-start;">
										<select id="erp7sync_inventory_sync_warehouses" name="erp7sync_inventory_sync_warehouses[]" multiple="multiple" style="width: 100%; min-height: 100px;"
											data-source="warehouses"
											data-preloaded="<?php echo ! empty( $warehouse_options ) ? 'true' : 'false'; ?>"
											data-company-filter="true"
											data-requires-company-text="<?php esc_attr_e( 'Select a company to load warehouses.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>">
											<?php foreach ( $warehouse_options as $warehouse_id => $warehouse_name ) : ?>
												<option value="<?php echo esc_attr( $warehouse_id ); ?>" <?php selected( in_array( $warehouse_id, $inventory_sync_warehouses ) ); ?>>
													<?php echo esc_html( $warehouse_name ); ?>
												</option>
											<?php endforeach; ?>
										</select>
										<button type="button" id="refresh-inventory-warehouses-btn" class="button button-secondary" style="flex-shrink: 0;">
											<span class="dashicons dashicons-update"></span>
					</button>
				</div>
									<p class="description"><?php esc_html_e( 'Select warehouses to sync inventory from. Leave empty to sync from all warehouses.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
									<p class="description" style="margin-top: 4px; color: #646970;"><?php esc_html_e( 'Tip: Use Ctrl+click (Windows/Linux) or Cmd+click (Mac) to select or deselect multiple items.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
								<?php endif; ?>
							</td>
						</tr>
						<tr>
							<th scope="row">
								<label for="erp7sync_inventory_update_stock_status"><?php esc_html_e( 'Update Stock Status', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
							</th>
							<td>
								<label style="display: inline-flex; align-items: center; gap: 8px;">
									<input type="checkbox" id="erp7sync_inventory_update_stock_status" name="erp7sync_inventory_update_stock_status" value="1" <?php checked( $inventory_update_stock_status ); ?>>
									<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Update product stock status (in stock/out of stock) based on inventory quantity. If stock <= 0, product status will be set to out of stock.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
								</label>
							</td>
						</tr>
						<tr>
							<th scope="row">
								<label for="erp7sync_hide_out_of_stock_items"><?php esc_html_e( 'Hide Out of Stock Products', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
							</th>
							<td>
								<?php
								// WooCommerce's own "Out of stock visibility", shown here
								// because this is where the setting that creates an
								// out-of-stock product lives. A merchant who switches
								// stock sync on and watches sold-out products stay on the
								// shop has no reason to look for the answer on a
								// different settings screen under a different name.
								//
								// Deliberately NOT a setting of this plugin's own: it is
								// read from and written to WooCommerce's option, so the
								// two screens can never disagree about it, and removing
								// this plugin leaves the shop behaving exactly as the
								// merchant last set it.
								?>
								<label style="display: inline-flex; align-items: center; gap: 8px;">
									<input type="checkbox" id="erp7sync_hide_out_of_stock_items" name="erp7sync_hide_out_of_stock_items" value="1" <?php checked( 'yes', get_option( 'woocommerce_hide_out_of_stock_items', 'no' ) ); ?>>
									<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Hide products from the shop, search and category pages while they are out of stock. They stay published, so their links keep working, and they come back as soon as Odoo reports stock again.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
								</label>
								<p class="description" style="margin-top: 4px; color: #646970;"><?php esc_html_e( 'This is WooCommerce\'s own "Out of stock visibility" setting, under WooCommerce → Settings → Products → Inventory. Changing it here changes it there.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row">
								<label for="erp7sync_inventory_backorder_status"><?php esc_html_e( 'Backorder Status', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
							</th>
							<td>
								<select id="erp7sync_inventory_backorder_status" name="erp7sync_inventory_backorder_status">
									<option value="no" <?php selected( $inventory_backorder_status, 'no' ); ?>><?php esc_html_e( 'Do not allow', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
									<option value="notify" <?php selected( $inventory_backorder_status, 'notify' ); ?>><?php esc_html_e( 'Allow, but notify customer', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
									<option value="yes" <?php selected( $inventory_backorder_status, 'yes' ); ?>><?php esc_html_e( 'Allow', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></option>
								</select>
								<p class="description"><?php esc_html_e( 'Set backorder status for products when stock is low or out of stock', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row">
								<label for="erp7sync_stock_override_manage_stock"><?php esc_html_e( 'Override Manage Stock', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
							</th>
							<td>
								<label style="display: inline-flex; align-items: center; gap: 8px;">
									<input type="checkbox" id="erp7sync_stock_override_manage_stock" name="erp7sync_stock_override_manage_stock" value="1" <?php checked( $stock_override_manage_stock ); ?>>
									<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Override WooCommerce "Manage Stock" setting and enable stock management for synced products', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
								</label>
							</td>
						</tr>
						<tr>
							<th scope="row">
								<label for="erp7sync_stock_let_odoo_decide"><?php esc_html_e( 'Let Odoo Decide Availability', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
							</th>
							<td>
								<label style="display: inline-flex; align-items: flex-start; gap: 8px;">
									<input type="checkbox" id="erp7sync_stock_let_odoo_decide" name="erp7sync_stock_let_odoo_decide" value="1" <?php checked( $stock_let_odoo_decide ); ?> <?php disabled( $stock_override_manage_stock ); ?>>
									<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Do not count stock in WooCommerce. Products are left untracked, and whether they can be bought comes only from Odoo\'s quantity on each sync.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
								</label>
								<p class="description" style="margin-top: 6px;"><?php esc_html_e( 'Use this when Odoo is the only place stock is counted. WooCommerce normally decrements on every order, so between syncs its number drifts from Odoo\'s and the shop wins.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
								<p class="description" style="margin-top: 4px; color: #b32d2e;"><?php esc_html_e( 'The trade-off: nothing is counting, so WooCommerce cannot prevent overselling between syncs. Not for a store with low stock and fast turnover.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
								<?php if ( $stock_override_manage_stock ) : ?>
									<p class="description" style="margin-top: 4px; color: #646970;"><?php esc_html_e( 'Unavailable while "Override Manage Stock" is on — that forces tracking, so the two would fight over every product.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
								<?php endif; ?>
							</td>
						</tr>
					</table>
					</div>
					
					</div><!-- .erp7sync-subcard (inventory import) -->

					<div class="erp7sync-subcard">
						<div class="erp7sync-subcard__header">
							<span class="dashicons dashicons-upload" aria-hidden="true"></span>
							<h3><?php esc_html_e( 'Export to Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h3>
						</div>
						<p class="erp7sync-subcard__intro"><?php esc_html_e( 'What WooCommerce sends back to Odoo for stock.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						<table class="form-table">
							<tr class="erp7sync-master-row">
								<th scope="row">
									<label for="erp7sync_product_export_stock"><?php esc_html_e( 'Export Stock', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
								</th>
								<td>
									<label style="display: inline-flex; align-items: center; gap: 8px;">
										<input type="checkbox" id="erp7sync_product_export_stock" name="erp7sync_product_export_stock" value="1" <?php checked( $export_stock ); ?>>
										<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Write the WooCommerce stock quantity into Odoo as an inventory adjustment when a product is exported. Off leaves Odoo\'s on-hand quantity untouched.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
									</label>
									<?php
									// Shown only while it applies, and hidden at once when the box is
									// unticked, so the advice and the switch never disagree.
									$erp7sync_stock_twice = function_exists( 'erp7sync_stock_export_counts_orders_twice' ) && erp7sync_stock_export_counts_orders_twice();
									if ( function_exists( 'erp7sync_flow_enabled' ) && erp7sync_flow_enabled( 'order_export' ) ) :
										?>
										<div id="erp7sync-stock-double-count-warning" class="notice notice-warning inline" style="margin: 10px 0 0;<?php echo $erp7sync_stock_twice ? '' : ' display: none;'; ?>">
											<p>
												<strong><?php esc_html_e( 'Order export is on, so Odoo can count sold items twice.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
												<?php esc_html_e( 'Each exported order already creates a delivery in Odoo. Writing WooCommerce\'s quantity as on-hand takes those items off once, and validating the delivery takes them off again, so Odoo ends up lower than WooCommerce. Turn Export Stock off and let Odoo own stock: Import below brings Odoo\'s quantity into WooCommerce.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
											</p>
										</div>
										<script>
										( function () {
											var box = document.getElementById( 'erp7sync_product_export_stock' );
											var tip = document.getElementById( 'erp7sync-stock-double-count-warning' );
											if ( box && tip ) {
												box.addEventListener( 'change', function () { tip.style.display = box.checked ? '' : 'none'; } );
											}
										}() );
										</script>
									<?php endif; ?>
								</td>
							</tr>
						</table>
						<div class="erp7sync-subcard__empty">
							<p class="description">
								<?php esc_html_e( 'Stock is exported as part of PRODUCT export — on product save when Product export is on, or via Export Products. There is no separate stock-export schedule.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</p>
							<p class="description">
								<?php esc_html_e( 'Leave this off when Odoo owns stock. Import above pulls stock down every hour, so having both directions on lets the two overwrite each other.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
							</p>
						</div>
					</div><!-- .erp7sync-subcard (inventory export) -->
					</div><!-- .erp7sync-direction-grid -->

					<?php submit_button( __( 'Save Inventory Sync Settings', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), 'primary', 'submit_inventory_sync', false ); ?>
					</div>
				<?php endif; ?>
			</div>
		</form>

		<?php ob_start(); ?>
		jQuery(document).ready(function($) {
			// Texts the scripts below build messages from, translated in PHP.
			var erp7ProductsI18n = <?php echo wp_json_encode( array(
				'export_finished' => __( 'Export finished', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				'sent_to_odoo' => /* translators: %d: number of products */ __( 'Sent to Odoo: %d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				'unchanged' => /* translators: %d: number of products */ __( 'Unchanged: %d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				'left_out' => /* translators: %d: number of products */ __( 'Left out: %d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				'failed' => /* translators: %d: number of products */ __( 'Failed: %d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				'of_total' => /* translators: %d: number of products */ __( '(of %d)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				'sync_completed' => __( 'Sync Completed!', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				'total_from_odoo' => /* translators: %d: number of products */ __( 'Total Products from Odoo: %d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				'created' => /* translators: %d: number of products */ __( 'Created: %d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				'updated' => /* translators: %d: number of products */ __( 'Updated: %d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				'processed' => /* translators: %d: number of products */ __( 'Processed: %d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				'variants_created' => /* translators: %d: number of products */ __( 'Total Variants Created: %d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				'skipped_failed' => /* translators: %d: number of products */ __( 'Products Skipped/Failed: %d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				'error_prefix' => __( 'ERROR:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			) ); ?>;
			function erp7Count(text, n) { return String(text).replace('%d', n); }
			// Manual Operations visible when Product Sync master OR (Inventory Sync master + stock/price) is enabled (saved values)
			var showManualOperations = <?php echo $show_manual_operations ? 'true' : 'false'; ?>;
			// Which sub-tab this page is. The master toggles below re-show their own
			// button group; without this they would re-introduce the other sub-tab's
			// buttons that PHP deliberately left hidden.
			var onInventorySubtab = <?php echo $erp7sync_on_inventory_subtab ? 'true' : 'false'; ?>;
			var onMediaSubtab = <?php echo $erp7sync_on_media_subtab ? 'true' : 'false'; ?>;
			var savedProductSyncEnabled = <?php echo $product_sync_enabled ? 'true' : 'false'; ?>;

			function erp7syncEscapeHtml(str) {
				var div = document.createElement('div');
				div.textContent = (str === null || str === undefined) ? '' : String(str);
				return div.innerHTML;
			}

			function initializeManualOperations() {
				if (onMediaSubtab) {
					$('#wc-odoo-manual-operations-section').show();
					$('#wc-odoo-manual-operations-notice').hide();
					return;
				}
				// Section shows when product sync is on OR inventory sync (with stock/price) is on
				if (showManualOperations) {
					$('#wc-odoo-manual-operations-section').show();
					$('#wc-odoo-manual-operations-notice').hide();
				} else {
					$('#wc-odoo-manual-operations-section').hide();
					$('#wc-odoo-manual-operations-notice').show();
				}
			}
			
			// Each master shows only its own button, so export-only and import-only
			// stores each get exactly the one run button that applies to them.
			function erp7syncUpdateProductManualButtons() {
				if (onInventorySubtab || onMediaSubtab) { return; }
				var importOn = $('#erp7sync_product_sync_enabled').is(':checked');
				var exportOn = $('#erp7sync_auto_sync_products').is(':checked');
				$('#wc-odoo-product-import-btn-wrap').toggle(importOn);
				$('#wc-odoo-product-export-btn-wrap').toggle(exportOn);
				// Whichever button is alone is the primary action on the panel, so
				// Export is promoted when Import is not on screen beside it.
				$('#wc-odoo-export-products-btn')
					.toggleClass('button-secondary', importOn)
					.toggleClass('button-primary', !importOn);
			}

			// Toggle Product Import Settings and the Import Products button (Inventory Sync is separate)
			function toggleProductImportSettings() {
				var productSyncEnabled = $('#erp7sync_product_sync_enabled').is(':checked');
				if (productSyncEnabled) {
					$('#wc-odoo-product-import-body').slideDown();
				} else {
					$('#wc-odoo-product-import-body').slideUp();
				}
				erp7syncUpdateProductManualButtons();
				updateManualOperationsSectionVisibility();
			}
			
			// Initialize Manual Operations on page load based on saved value
			initializeManualOperations();
			
			// Initialize Product Import Settings on page load based on checkbox state
			toggleProductImportSettings();
			
			// Bind change event to product sync enabled checkbox
			$('#erp7sync_product_sync_enabled').on('change', function() {
				toggleProductImportSettings();
			});

			// Export master collapses its own card body, the same way the import
			// master does. Kept separate so one direction never hides the other.
			function toggleProductExportSettings() {
				if ($('#erp7sync_auto_sync_products').is(':checked')) {
					$('#wc-odoo-product-export-body').slideDown();
				} else {
					$('#wc-odoo-product-export-body').slideUp();
				}
				erp7syncUpdateProductManualButtons();
				updateManualOperationsSectionVisibility();
			}

			toggleProductExportSettings();

			$('#erp7sync_auto_sync_products').on('change', function() {
				toggleProductExportSettings();
			});

			// Toggle Inventory Sync Settings and Import Inventories/Prices button based on Enable Inventory Sync checkbox
			function toggleInventorySyncSettings() {
				var inventorySyncEnabled = $('#erp7sync_inventory_sync_enabled').is(':checked');
				if (inventorySyncEnabled) {
					$('#wc-odoo-inventory-sync-settings').slideDown();
					if (onInventorySubtab) { $('#wc-odoo-inventory-manual-btn-wrap').show(); }
				} else {
					$('#wc-odoo-inventory-sync-settings').slideUp();
					$('#wc-odoo-inventory-manual-btn-wrap').hide();
				}
				updateManualOperationsSectionVisibility();
			}
			// Show Manual Operations section when at least one master is on; hide when both are off
			function updateManualOperationsSectionVisibility() {
				if (onMediaSubtab) {
					$('#wc-odoo-manual-operations-section').show();
					$('#wc-odoo-manual-operations-notice').hide();
					return;
				}
				// Export counts too — gating the panel on the import master alone is
				// what hid the Export button from export-only stores.
				var productOn = $('#erp7sync_product_sync_enabled').is(':checked')
					|| $('#erp7sync_auto_sync_products').is(':checked');
				var inventoryOn = $('#erp7sync_inventory_sync_enabled').is(':checked');
				if (productOn || inventoryOn) {
					$('#wc-odoo-manual-operations-section').show();
					$('#wc-odoo-manual-operations-notice').hide();
				} else {
					$('#wc-odoo-manual-operations-section').hide();
					$('#wc-odoo-manual-operations-notice').show();
				}
			}
			toggleInventorySyncSettings();
			$('#erp7sync_inventory_sync_enabled').on('change', function() {
				toggleInventorySyncSettings();
			});

			function toggleImportImageSizeRow() {
				var imagesOn = $('#erp7sync_product_import_include_images').is(':checked');
				$('#erp7sync-import-image-size-row').toggle(imagesOn);
			}
			toggleImportImageSizeRow();
			$('#erp7sync_product_import_include_images').on('change', toggleImportImageSizeRow);
			
			// Toggle Sync Frequency visibility based on "Enable Product Import Cron" checkbox
			function toggleSyncFrequency() {
				var importCronEnabled = $('#erp7sync_product_import_enabled').is(':checked');
				
				if (importCronEnabled) {
					$('#wc-odoo-sync-frequency-row').slideDown();
				} else {
					$('#wc-odoo-sync-frequency-row').slideUp();
				}
			}
			
			// Initialize Sync Frequency visibility on page load
			toggleSyncFrequency();
			
			// Bind change event to product import enabled checkbox
			$('#erp7sync_product_import_enabled').on('change', function() {
				toggleSyncFrequency();
			});
			
			// Show/hide frequency settings based on stock sync or price sync checkbox state
			function toggleInventoryFrequency() {
				var stockSyncEnabled = $('#erp7sync_product_import_update_stocks').is(':checked');
				var priceSyncEnabled = $('#erp7sync_product_import_update_price').is(':checked');
				
				if (stockSyncEnabled || priceSyncEnabled) {
					$('#wc-odoo-inventory-frequency-row').slideDown();
				} else {
					$('#wc-odoo-inventory-frequency-row').slideUp();
				}
			}
			
			// Toggle button states based on settings
			function updateButtonStates() {
				// NB: this infers "running" from whether the Stop button is
				// visible, which is false while the page is still initialising.
				// A product import already in flight is therefore invisible to
				// it, and it would re-enable buttons the server rendered
				// disabled. data-erp7sync-lock is the authoritative signal —
				// set server-side at render and maintained by the global sync
				// widget — so it wins here and keeps its own tooltip.
				var isRunning = $('#wc-odoo-stop-realtime-sync-btn').is(':visible');
				var runningTitle = '<?php echo esc_js( __( 'Sync is currently running', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>';

				var locked = function( $b ) { return $b.attr('data-erp7sync-lock') === '1'; };

				$.each({
					products:  $('#wc-odoo-realtime-sync-products-btn'),
					inventory: $('#wc-odoo-realtime-sync-inventory-btn'),
					exportBtn: $('#wc-odoo-export-products-btn'),
					images:    $('#wc-odoo-import-images-btn')
				}, function( _key, $btn ) {
					if ( ! $btn.length ) { return; }
					$btn.prop('disabled', isRunning || locked($btn));
					if (isRunning) {
						$btn.attr('title', runningTitle);
					} else if ( ! locked($btn) ) {
						$btn.removeAttr('title');
					}
				});
			}
			
			$('#erp7sync_product_import_update_stocks').on('change', function() {
				toggleInventoryFrequency();
			});
			$('#erp7sync_product_import_update_price').on('change', function() {
				toggleInventoryFrequency();
			});
			
			// Initialize on page load
			toggleInventoryFrequency();
			updateButtonStates();

			// Real-time stock: one button, and it waits for the answer.
			//
			// The label only changes once the connector confirms the store's Odoo
			// was actually changed. Flipping it optimistically would tell a
			// merchant the feature is on while their Odoo knows nothing about it.
			$('#erp7sync-realtime-stock-toggle').on('click', function(e) {
				e.preventDefault();
				var $btn = $(this);
				var $status = $('#erp7sync-realtime-stock-status');
				var turningOn = $btn.attr('data-on') !== '1';
				// The second press. The first only asked what would happen; this
				// is the one that lets the plugin write to the merchant's Odoo.
				var confirming = $btn.attr('data-confirm') === '1';
				var busyText = !turningOn
					? '<?php echo esc_js( __( 'Switching off…', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>'
					: (confirming
						? '<?php echo esc_js( __( 'Adding the rule to Odoo…', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>'
						: '<?php echo esc_js( __( 'Checking your Odoo…', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');

				$btn.prop('disabled', true).text(busyText);

				$.post(ajaxurl, {
					action: 'erp7sync_toggle_realtime_stock',
					nonce: '<?php echo esc_js( wp_create_nonce( 'erp7sync_nonce' ) ); ?>',
					enabled: turningOn ? '1' : '0',
					confirm: confirming ? '1' : '0'
				}).done(function(response) {
					// Odoo is ready but nothing has been added to it yet. Say what
					// would be added and let the merchant decide; the button becomes
					// the one that agrees to it.
					if (response && response.success && response.data && response.data.would_create) {
						$btn.attr('data-confirm', '1').text('<?php echo esc_js( __( 'Add the rule to Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
						$status.text(response.data.message || '');
						$btn.prop('disabled', false);
						return;
					}
					$btn.removeAttr('data-confirm');
					if (response && response.success) {
						var nowOn = !!(response.data && response.data.enabled);
						$btn.attr('data-on', nowOn ? '1' : '0').text(nowOn
							? '<?php echo esc_js( __( 'Turn off real-time stock', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>'
							: '<?php echo esc_js( __( 'Turn on real-time stock', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
						$('#erp7sync_realtime_stock_enabled').val(nowOn ? 'yes' : 'no');
						var text = (response.data && response.data.message) || '';
						if (response.data && response.data.notice) {
							text = text + ' ' + response.data.notice;
						}
						$status.text(text);
					} else {
						// Left exactly as it was: nothing changed in Odoo, so the
						// button must not suggest otherwise.
						$status.text((response && response.data && response.data.message)
							|| '<?php echo esc_js( __( 'Odoo could not be set up for real-time stock.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
						$btn.text(turningOn
							? '<?php echo esc_js( __( 'Turn on real-time stock', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>'
							: '<?php echo esc_js( __( 'Turn off real-time stock', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
					}
				}).fail(function() {
					$status.text('<?php echo esc_js( __( 'The service could not be reached. Nothing was changed.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
					$btn.text(turningOn
						? '<?php echo esc_js( __( 'Turn on real-time stock', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>'
						: '<?php echo esc_js( __( 'Turn off real-time stock', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
				}).always(function() {
					$btn.prop('disabled', false);
				});
			});

			// Real-Time Product Sync: the same one button as real-time stock. The
			// label changes only once the connector says Odoo was changed. Every
			// message goes in with .text(), so nothing the connector sends is
			// read as markup.
			$('#erp7sync-realtime-products-toggle').on('click', function(e) {
				e.preventDefault();
				var $btn = $(this);
				var $status = $('#erp7sync-realtime-products-status');
				var $plans = $('#erp7sync-realtime-products-plans-link');
				var turningOn = $btn.attr('data-on') !== '1';
				var confirming = $btn.attr('data-confirm') === '1';
				var onText = '<?php echo esc_js( __( 'Turn on Real-Time Product Sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>';
				var offText = '<?php echo esc_js( __( 'Turn off Real-Time Product Sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>';
				var busyText = !turningOn
					? '<?php echo esc_js( __( 'Switching off…', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>'
					: (confirming ? '<?php echo esc_js( __( 'Adding the rules to Odoo…', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>' : '<?php echo esc_js( __( 'Checking your Odoo…', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');

				$btn.prop('disabled', true).text(busyText);

				$.post(ajaxurl, {
					action: 'erp7sync_toggle_realtime_products',
					nonce: '<?php echo esc_js( wp_create_nonce( 'erp7sync_nonce' ) ); ?>',
					enabled: turningOn ? '1' : '0',
					confirm: confirming ? '1' : '0'
				}).done(function(response) {
					var data = (response && response.data) || {};
					if (response && response.success && data.would_create) {
						// The second press is the one that agrees to the rules.
						$btn.attr('data-confirm', '1').text('<?php echo esc_js( __( 'Add the rules to Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
						$status.text(data.message || '');
						return;
					}
					$btn.removeAttr('data-confirm');
					if (response && response.success) {
						var nowOn = !!data.enabled;
						$btn.attr('data-on', nowOn ? '1' : '0').text(nowOn ? offText : onText);
						$plans.hide();
						$status.text(data.message || '');
						return;
					}
					// Refused: nothing changed, so the button says what it said.
					$status.text(data.message || '<?php echo esc_js( __( 'Odoo could not be set up for Real-Time Product Sync.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
					$btn.text(turningOn ? onText : offText);
					if (turningOn && data.locked) {
						$plans.show();
						$status.addClass('erp7sync-addon-offer');
						$btn.attr('data-locked', '1');
					}
				}).fail(function() {
					$status.text('<?php echo esc_js( __( 'The service could not be reached. Nothing was changed.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
					$btn.removeAttr('data-confirm').text(turningOn ? onText : offText);
				}).always(function() {
					$btn.prop('disabled', $btn.attr('data-locked') === '1' && $btn.attr('data-on') !== '1');
				});
			});

			// Refresh inventory warehouses button
			$('#refresh-inventory-warehouses-btn').on('click', function(e) {
				e.preventDefault();
				if (typeof OdooAdmin !== 'undefined' && OdooAdmin.loadSelectOptions) {
					OdooAdmin.loadSelectOptions($('#erp7sync_inventory_sync_warehouses'), true);
				}
			});

			// Refresh inventory categories button handler
			function handleRefreshCategories(e) {
				if (e) {
					e.preventDefault();
				}
				var $button = $('#refresh-inventory-categories-btn');
				var $select = $('#erp7sync_inventory_sync_categories');
				var $td = $button.closest('td');
				
				// Save currently selected values for multiple select
				var selectedValues = [];
				if ($select.length > 0) {
					selectedValues = $select.val() || [];
				}
				
				// If select doesn't exist (empty state), create it first
				if ($select.length === 0) {
					var $errorMsg = $td.find('p.description[style*="color: #d63638"]').first();
					var $selectWrapper = $('<div style="display: flex; gap: 8px; align-items: flex-start;"></div>');
					$select = $('<select id="erp7sync_inventory_sync_categories" name="erp7sync_inventory_sync_categories[]" multiple="multiple" style="width: 100%; min-height: 100px;" data-source="categories" data-preloaded="false"></select>');
					$selectWrapper.append($select);
					
					// Update button to icon-only version
					var $newButton = $button.clone();
					$newButton.attr('id', 'refresh-inventory-categories-btn').html('<span class="dashicons dashicons-update"></span>');
					$selectWrapper.append($newButton);
					
					// Replace error message and standalone button with wrapper
					if ($errorMsg.length) {
						$errorMsg.replaceWith($selectWrapper);
					} else {
						$button.replaceWith($selectWrapper);
					}
					
					// Re-bind the click handler to the new button
					$('#refresh-inventory-categories-btn').off('click').on('click', handleRefreshCategories);
					$select = $('#erp7sync_inventory_sync_categories');
					$button = $('#refresh-inventory-categories-btn');
				}
				
				var originalHtml = $button.html();
				$button.prop('disabled', true).html('<span class="dashicons dashicons-update"></span> ' + (erp7sync_ajax.strings.loading || 'Loading...'));
				
				// Direct AJAX call to refresh categories
				$.ajax({
					url: erp7sync_ajax.ajax_url,
					type: 'POST',
					data: {
						action: 'erp7sync_get_categories',
						nonce: erp7sync_ajax.nonce
					},
					success: function(response) {
						$button.prop('disabled', false).html(originalHtml);
						
						if (response.success && response.data && response.data.length > 0) {
							// Clear and populate select
							$select.empty();
							$.each(response.data, function(index, cat) {
								var value = String(cat.id || '');
								var label = cat.name || cat.label || cat.display_name || ('Category #' + value);
								var isSelected = selectedValues.indexOf(value) !== -1 || selectedValues.indexOf(parseInt(value)) !== -1;
								$select.append($('<option></option>').attr('value', value).prop('selected', isSelected).text(label));
							});
							
							// Restore selected values
							if (selectedValues.length > 0) {
								$select.val(selectedValues);
							}
							
							// Show success message temporarily
							var $successMsg = $('<p class="description" style="color: #00a32a; margin-top: 8px;"></p>').text('<?php echo esc_js( __( 'Categories refreshed successfully.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
							$td.find('p.description').last().after($successMsg);
							setTimeout(function() {
								$successMsg.fadeOut(function() {
									$(this).remove();
								});
							}, 3000);
						} else {
							// No categories available
							$select.html('<option value=""><?php echo esc_js( __( 'No categories available', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?></option>');
							var $errorMsg = $('<p class="description" style="color: #d63638; margin-top: 8px;"></p>').text('<?php echo esc_js( __( 'No categories available on Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
							$td.find('p.description').last().after($errorMsg);
							setTimeout(function() {
								$errorMsg.fadeOut(function() {
									$(this).remove();
								});
							}, 5000);
						}
					},
					error: function(xhr, status, error) {
						$button.prop('disabled', false).html(originalHtml);
						var $errorMsg = $('<p class="description" style="color: #d63638; margin-top: 8px;"></p>').text('<?php echo esc_js( __( 'Failed to fetch categories from Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
						$td.find('p.description').last().after($errorMsg);
						setTimeout(function() {
							$errorMsg.fadeOut(function() {
								$(this).remove();
							});
						}, 5000);
					}
				});
			}
			
			$('#refresh-inventory-categories-btn').on('click', handleRefreshCategories);
			
			// Initialize warehouse select dropdown - it will be handled by bindConfigurationDropdowns
			// The select has data-source="warehouses" attribute, so it will be picked up automatically

			// Real-Time Sync Polling
			var realtimeSyncInterval = null;
			// True from the moment a run is requested until a poll confirms it is
			// actually running. Polling starts on click, but the start request is
			// still collecting products, so the first poll answers about the
			// PREVIOUS run — finished, total > 0 — and the bar jumped to 100%.
			var erp7AwaitingRunStart = false;
			// Set once a poll reports a live run, so the completion branch can
			// tell "the run I watched just finished" from "counters left over
			// from a previous run on a tab that was idle when it loaded".
			var sawRealtimeRunning = false;
			// The last run's result, drawn again after each log refresh: every
			// poll rewrites the log box from the server's lines, which wiped the
			// "Export finished" block a moment after it appeared (QA 19 Oct).
			var erp7LastCompletion = '';
			// Bumped by each start, so a loop from an earlier start stops
			// rescheduling itself instead of polling beside the new one.
			var erp7PollGen = 0;
			// Adaptive polling. Every poll is an HTTP request that occupies a PHP
			// worker, and hosts commonly allow very few. Polling every 3s on an
			// idle tab — as this did at first — is pure waste that competes with
			// the sync itself. Fast only while something is actually running,
			// slow otherwise, and nothing at all while the tab is in the
			// background.
			var ERP7_POLL_ACTIVE = 5000, ERP7_POLL_IDLE = 20000;
			function erp7RealtimePollDelay() {
				return sawRealtimeRunning ? ERP7_POLL_ACTIVE : ERP7_POLL_IDLE;
			}
			function startRealtimeSyncPolling() {
				// A new run owns the panel: clear the previous run's bar rather
				// than leaving it at 100% until the first poll lands.
				erp7AwaitingRunStart = true;
				erp7LastCompletion = '';
				$('#wc-odoo-realtime-progress-bar').css('width', '2%');
				$('#wc-odoo-realtime-progress-text').text('0%');

				// A new run restarts the loop at once. Returning here left an idle
				// loop asking every 20 seconds, so a quick second run was over
				// before anything looked at it.
				if (realtimeSyncInterval) {
					clearTimeout(realtimeSyncInterval);
					realtimeSyncInterval = null;
				}
				var pollGen = ++erp7PollGen;
				// Self-scheduling rather than setInterval, so the delay can change
				// as the run starts and finishes.
				realtimeSyncInterval = setTimeout(function tick() {
					if (pollGen !== erp7PollGen) {
						return; // a newer start owns the panel
					}
					if (document.hidden) {
						realtimeSyncInterval = setTimeout(tick, erp7RealtimePollDelay());
						return;
					}
					$.ajax({
						url: erp7sync_ajax.ajax_url,
						type: 'POST',
						data: {
							action: 'erp7sync_get_realtime_sync_progress',
							nonce: erp7sync_ajax.nonce,
							log_channels: 'products'
						},
						success: function(response) {
							if (response.success && response.data) {
								var data = response.data;
								var progress = data.progress || 0;
								
								// A run that has begun clears the guard; until then a
								// "not running" answer describes the PREVIOUS run and must
								// not be drawn as this one's completion.
								if (data.running) {
									erp7AwaitingRunStart = false;
								}
								// When completed (not running, total > 0), show 100% so user sees completion
								if (!data.running && (data.total || 0) > 0) {
									progress = erp7AwaitingRunStart ? 0 : 100;
								}
								// Update progress bar
								var progressWidth = progress > 0 ? progress + '%' : '2%';
								$('#wc-odoo-realtime-progress-bar').css('width', progressWidth);
								$('#wc-odoo-realtime-progress-text').text(progress + '%');

								// Why the run stopped, when it stopped for good. Shown in
								// place of a bar that would otherwise just sit there.
								if (data.blocked && data.blocked.reason) {
									$('#erp7sync-realtime-blocked-note .erp7sync-blocked-note__text').text(data.blocked.reason);
									$('#erp7sync-realtime-blocked-note').show();
								} else {
									$('#erp7sync-realtime-blocked-note').hide();
								}

								// Free-plan cap note: "Syncing X of Y — free plan limit".
								if (data.quota_skipped > 0 && data.batch_total > 0) {
									var quotaNoteTemplate = <?php echo wp_json_encode( __( 'Syncing %1$s of %2$s — free plan limit; %3$s skipped until upgrade or monthly reset.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>;
									$('#erp7sync-realtime-quota-note .erp7sync-quota-note__text').text(
										quotaNoteTemplate
											.replace('%1$s', Math.max(0, data.batch_total - data.quota_skipped))
											.replace('%2$s', data.batch_total)
											.replace('%3$s', data.quota_skipped)
									);
									$('#erp7sync-realtime-quota-note').show();
								}
								
								// A run is under way — reveal the panel and the way out
								// of it. Covers scheduled imports (which never click
								// a button) and Export Products, whose own handler
								// never showed the Stop button.
								if (data.running) {
									sawRealtimeRunning = true;
									$('#wc-odoo-realtime-sync-progress').show();
									$('#wc-odoo-stop-realtime-sync-btn').show();
									if (data.flow) {
										$('#wc-odoo-stop-realtime-sync-btn').attr('data-flow', data.flow);
									}
								}

								// Update logs - show all logs, not just when array exists
								var logsHtml = '';
								if (data.logs && Array.isArray(data.logs) && data.logs.length > 0) {
									data.logs.forEach(function(log) {
										var color = '#858585'; // Default gray
										if (log.type === 'error') color = '#f48771'; // Red for errors
										else if (log.type === 'warning') color = '#dcdcaa'; // Yellow for warnings
										else if (log.type === 'info') color = '#4ec9b0'; // Cyan for info
										else if (log.message && log.message.toLowerCase().indexOf('success') !== -1) color = '#6a9955'; // Green for success
										var timeStr = log.time ? log.time.split(' ')[1] : new Date().toLocaleTimeString();
										// Escaped: these messages carry Odoo-supplied
										// product names and went into .html() raw.
										logsHtml += '<div style="color: ' + color + '; margin-bottom: 3px; padding: 2px 0;">[' + erp7syncEscapeHtml(timeStr) + '] ' + erp7syncEscapeHtml(log.message) + '</div>';
									});
								}
								if (logsHtml) {
									$('#wc-odoo-realtime-sync-logs').html(logsHtml + (!data.running && erp7LastCompletion ? erp7LastCompletion : ''));
									// Auto-scroll to bottom
									var logsContainer = $('#wc-odoo-realtime-sync-logs')[0];
									if (logsContainer) {
										logsContainer.scrollTop = logsContainer.scrollHeight;
									}
								}
								
								// Check if completed. Requires having actually seen the
								// run: polling now starts unconditionally, so an idle
								// tab with leftover counters would otherwise play the
								// completion animation on its very first response.
								if (!data.running && (data.total || 0) > 0 && sawRealtimeRunning) {
									// Drop back to the idle cadence rather than stopping:
									// the loop must stay alive to notice the next run, but
									// there is no reason to keep asking every 3 seconds.
									sawRealtimeRunning = false;
									$('#wc-odoo-stop-realtime-sync-btn').hide();
										// Ensure progress shows 100% before hiding
									$('#wc-odoo-realtime-progress-bar').css('width', '100%');
									$('#wc-odoo-realtime-progress-text').text('100%');
									// The panel stays open: the result is written into its log box
									// below, and sliding the panel up took the result with it, so a
									// finished run showed nothing at all (QA BUG-17). Starting the
									// next run resets it.
									// Update button states based on settings
									updateButtonStates();
									
									// Calculate actual stats - when sync completes, remaining should be 0
									var total = data.total || 0;
									var remaining = data.remaining || 0;
									
									// When sync is complete (not running), ensure remaining is 0
									// This matches the server-side fix
									if (!data.running && remaining > 0) {
										remaining = 0;
									}
									
									// Calculate completed: total - remaining
									var completed = total - remaining;
									
									// Ensure completed doesn't exceed total
									if (completed > total) {
										completed = total;
									}
									
									var failed = (data.failed !== undefined && data.failed !== null) ? (parseInt(data.failed, 10) || 0) : (total - completed);
									
									// Add completion message only if not already added
									if ($('#wc-odoo-realtime-sync-logs').find('.sync-completion-msg').length === 0) {
										// Get summary data if available
										var summary = data.summary || {};
										// Only a real count of creations may be called one. Falling
										// back to completed rows reported skips and updates as new
										// products — the reported "Products Created: 37" for three.
										var productsCreated = summary.products_created;
										var productsUpdated = summary.products_updated;
										var productsSkipped = summary.products_skipped;
										var variantsCreated = summary.variants_created !== undefined ? summary.variants_created : (summary.variants || 0);
										var productsFailed = summary.failed !== undefined ? summary.failed : failed;
										
										var completionMsg = '<div class="sync-completion-msg" style="color: #6a9955; margin-top: 10px; padding: 10px; background: #1e1e1e; border-left: 3px solid #6a9955;">';
										if ('export' === data.type) {
											// An export, said as one: what went to Odoo, what was left alone.
											var exportCounts = data.export_counts || {};
											var unchangedCount = parseInt(exportCounts.unchanged, 10) || 0;
											var leftOutCount = parseInt(exportCounts.left_out, 10) || 0;
											var sentCount = Math.max(0, completed - unchangedCount - leftOutCount);
											completionMsg += '<strong>[' + new Date().toLocaleTimeString() + '] ' + erp7syncEscapeHtml(erp7ProductsI18n.export_finished) + '</strong><br>';
											completionMsg += erp7syncEscapeHtml(erp7Count(erp7ProductsI18n.sent_to_odoo, sentCount)) + ' | ' + erp7syncEscapeHtml(erp7Count(erp7ProductsI18n.unchanged, unchangedCount));
											if (leftOutCount > 0) { completionMsg += ' | ' + erp7syncEscapeHtml(erp7Count(erp7ProductsI18n.left_out, leftOutCount)); }
											if (failed > 0) { completionMsg += ' | ' + erp7syncEscapeHtml(erp7Count(erp7ProductsI18n.failed, failed)); }
											completionMsg += ' ' + erp7syncEscapeHtml(erp7Count(erp7ProductsI18n.of_total, total)) + '</div>';
											erp7LastCompletion = completionMsg;
											$('#wc-odoo-realtime-sync-logs').append(completionMsg);
											var exportLogs = $('#wc-odoo-realtime-sync-logs')[0];
											if (exportLogs) {
												exportLogs.scrollTop = exportLogs.scrollHeight;
											}
											return;
										}
										completionMsg += '<strong>[' + new Date().toLocaleTimeString() + '] ' + erp7syncEscapeHtml(erp7ProductsI18n.sync_completed) + '</strong><br>';
										completionMsg += erp7syncEscapeHtml(erp7Count(erp7ProductsI18n.total_from_odoo, total));
										if (productsCreated !== undefined) {
											completionMsg += ' | ' + erp7syncEscapeHtml(erp7Count(erp7ProductsI18n.created, productsCreated));
											if (productsUpdated) { completionMsg += ' | ' + erp7syncEscapeHtml(erp7Count(erp7ProductsI18n.updated, productsUpdated)); }
											if (productsSkipped) { completionMsg += ' | ' + erp7syncEscapeHtml(erp7Count(erp7ProductsI18n.unchanged, productsSkipped)); }
										} else {
											// No outcome tally — say what this number IS rather than
											// labelling it as something it is not.
											completionMsg += ' | ' + erp7syncEscapeHtml(erp7Count(erp7ProductsI18n.processed, completed));
										}
										if (variantsCreated > 0) {
											completionMsg += ' | ' + erp7syncEscapeHtml(erp7Count(erp7ProductsI18n.variants_created, variantsCreated));
										}
										if (productsFailed > 0) {
											completionMsg += ' | ' + erp7syncEscapeHtml(erp7Count(erp7ProductsI18n.skipped_failed, productsFailed));
										}
										completionMsg += '</div>';
										erp7LastCompletion = completionMsg;
										$('#wc-odoo-realtime-sync-logs').append(completionMsg);
										var logsContainer = $('#wc-odoo-realtime-sync-logs')[0];
										if (logsContainer) {
											logsContainer.scrollTop = logsContainer.scrollHeight;
										}
									}
								}
							}
						}
					,
						complete: function() {
							// Reschedule only after the response lands, so a slow
							// host never stacks overlapping requests — and only if
							// no newer start has taken over.
							if (pollGen === erp7PollGen) {
								realtimeSyncInterval = setTimeout(tick, erp7RealtimePollDelay());
							}
						}
					});
				// First tick fires immediately: a run already under way (or one
				// started from cron) must show up on load, not 20 seconds later.
				}, 0);
			}

			// Real-Time Sync Products
			$('#wc-odoo-realtime-sync-products-btn').on('click', function() {
				var $btn = $(this);
				var $inventoryBtn = $('#wc-odoo-realtime-sync-inventory-btn');
				var $exportBtn = $('#wc-odoo-export-products-btn');
				var $imagesBtn = $('#wc-odoo-import-images-btn');
				var $stopBtn = $('#wc-odoo-stop-realtime-sync-btn');
				var $progressDiv = $('#wc-odoo-realtime-sync-progress');
				var $logsDiv = $('#wc-odoo-realtime-sync-logs');

				// "Enable Product Import" ticked but not saved yet. The import reads
				// the saved setting, so say that, rather than start a run the
				// server would refuse as "switched off" about a switch that shows on.
				if ('1' !== String($btn.attr('data-saved-on'))) {
					erp7syncShowActionNotice(<?php echo wp_json_encode( self::product_import_unsaved_message() ); ?>, 'warning');
					return;
				}

				$btn.prop('disabled', true);
				$inventoryBtn.prop('disabled', true);
				$exportBtn.prop('disabled', true);
				$imagesBtn.prop('disabled', true);
				$stopBtn.show();
				$progressDiv.slideDown();
				$('#wc-odoo-realtime-progress-bar').css('width', '0%');
				$('#wc-odoo-realtime-progress-text').text('0%');
				$logsDiv.html('<div style="color: #858585;"><?php echo esc_js( __( 'Starting product sync...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?></div>');
				
				$.ajax({
					url: erp7sync_ajax.ajax_url,
					type: 'POST',
					data: {
						action: 'erp7sync_realtime_sync_products_inventory',
						nonce: erp7sync_ajax.nonce,
						type: 'products'
					},
					// The server has established this run by the time it answers, so
					// a later "not running" is genuine completion, not the last run.
					complete: function() { erp7AwaitingRunStart = false; },
					success: function(response) {
						if (response.success) {
							var message = response.data && response.data.message ? response.data.message : '<?php echo esc_js( __( 'Sync started successfully', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>';
							erp7syncClearActionNotice();
							$logsDiv.html('<div style="color: #4ec9b0;">[' + new Date().toLocaleTimeString() + '] ' + erp7syncEscapeHtml(message) + '</div>');
							// Start polling for progress
							startRealtimeSyncPolling();
						} else {
							// Refused because a run is already under way: follow it rather than
							// hiding the progress area beside an error.
							if (response.data && response.data.already_running) {
								$logsDiv.html('<div style="color: #dcdcaa;">[' + new Date().toLocaleTimeString() + '] ' + erp7syncEscapeHtml(response.data.message || '') + '</div>');
								erp7syncShowActionNotice(response.data.message || '', 'warning');
								startRealtimeSyncPolling();
								return;
							}
							var errorMsg = response.data && response.data.message ? response.data.message : '<?php echo esc_js( __( 'Failed to start sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>';
							// Free-plan quota: the upgrade modal is the primary message.
							if (response.data && response.data.code === 'quota_exceeded' && typeof window.erp7syncShowLimitModal === 'function') {
								window.erp7syncShowLimitModal('products');
							}
							$logsDiv.html('<div style="color: #f48771;">[' + new Date().toLocaleTimeString() + '] ' + erp7syncEscapeHtml(erp7ProductsI18n.error_prefix) + ' ' + erp7syncEscapeHtml(errorMsg) + '</div>');
							erp7syncShowActionNotice(errorMsg, 'error');
							$stopBtn.hide();
							// Hide sync progress section when sync fails
							$progressDiv.slideUp();
							// Update button states based on settings
							updateButtonStates();
						}
					},
					error: function(xhr, status, error) {
						var errorMsg = '<?php echo esc_js( __( 'Error starting sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>';
						console.error('Real-time sync AJAX error:', {xhr: xhr, status: status, error: error, response: xhr.responseText});
						
						if (xhr.responseJSON) {
							if (xhr.responseJSON.data && xhr.responseJSON.data.message) {
								errorMsg = xhr.responseJSON.data.message;
							} else if (xhr.responseJSON.message) {
								errorMsg = xhr.responseJSON.message;
							}
						} else if (xhr.responseText) {
							// Try to parse response text
							try {
								var parsed = JSON.parse(xhr.responseText);
								if (parsed.data && parsed.data.message) {
									errorMsg = parsed.data.message;
								} else if (parsed.message) {
									errorMsg = parsed.message;
								}
							} catch(e) {
								// Not JSON, show status
								errorMsg += ' (HTTP ' + xhr.status + ': ' + status + ')';
							}
						} else {
							errorMsg += ' (HTTP ' + xhr.status + ': ' + status + ')';
						}
						
						$logsDiv.html('<div style="color: #f48771;">[' + new Date().toLocaleTimeString() + '] ' + erp7syncEscapeHtml(erp7ProductsI18n.error_prefix) + ' ' + erp7syncEscapeHtml(errorMsg) + '</div>');
							erp7syncShowActionNotice(errorMsg, 'error');
						$stopBtn.hide();
						// Hide sync progress section when sync fails
						$progressDiv.slideUp();
						// Update button states based on settings
						updateButtonStates();
					}
				});
			});

			// Real-Time Sync Inventory
			$('#wc-odoo-realtime-sync-inventory-btn').on('click', function() {
				var $btn = $(this);
				var $productsBtn = $('#wc-odoo-realtime-sync-products-btn');
				var $exportBtn = $('#wc-odoo-export-products-btn');
				var $imagesBtn = $('#wc-odoo-import-images-btn');
				var $stopBtn = $('#wc-odoo-stop-realtime-sync-btn');
				var $progressDiv = $('#wc-odoo-realtime-sync-progress');
				var $logsDiv = $('#wc-odoo-realtime-sync-logs');
				
				$btn.prop('disabled', true);
				$productsBtn.prop('disabled', true);
				$exportBtn.prop('disabled', true);
				$imagesBtn.prop('disabled', true);
				$stopBtn.show();
				$progressDiv.slideDown();
				$('#wc-odoo-realtime-progress-bar').css('width', '0%');
				$('#wc-odoo-realtime-progress-text').text('0%');
				// Clear old logs when starting new sync
				$logsDiv.html('<div style="color: #858585;"><?php echo esc_js( __( 'Starting inventory sync...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?></div>');
				
				$.ajax({
					url: erp7sync_ajax.ajax_url,
					type: 'POST',
					data: {
						action: 'erp7sync_realtime_sync_products_inventory',
						nonce: erp7sync_ajax.nonce,
						type: 'inventory'
					},
					complete: function() { erp7AwaitingRunStart = false; },
					success: function(response) {
						if (response.success) {
							var message = response.data && response.data.message ? response.data.message : '<?php echo esc_js( __( 'Inventory sync started successfully', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>';
							erp7syncClearActionNotice();
							$logsDiv.html('<div style="color: #4ec9b0;">[' + new Date().toLocaleTimeString() + '] ' + erp7syncEscapeHtml(message) + '</div>');
							// Start polling for progress
							startRealtimeSyncPolling();
						} else {
							// Refused because a run is already under way: follow it rather than
							// hiding the progress area beside an error.
							if (response.data && response.data.already_running) {
								$logsDiv.html('<div style="color: #dcdcaa;">[' + new Date().toLocaleTimeString() + '] ' + erp7syncEscapeHtml(response.data.message || '') + '</div>');
								erp7syncShowActionNotice(response.data.message || '', 'warning');
								startRealtimeSyncPolling();
								return;
							}
							var errorMsg = response.data && response.data.message ? response.data.message : '<?php echo esc_js( __( 'Failed to start inventory sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>';
							$logsDiv.html('<div style="color: #f48771;">[' + new Date().toLocaleTimeString() + '] ' + erp7syncEscapeHtml(erp7ProductsI18n.error_prefix) + ' ' + erp7syncEscapeHtml(errorMsg) + '</div>');
							erp7syncShowActionNotice(errorMsg, 'error');
							$stopBtn.hide();
							// Hide sync progress section when sync fails
							$progressDiv.slideUp();
							// Update button states based on settings
							updateButtonStates();
						}
					},
					error: function(xhr, status, error) {
						var errorMsg = '<?php echo esc_js( __( 'Error starting inventory sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>';
						console.error('Real-time inventory sync AJAX error:', {xhr: xhr, status: status, error: error, response: xhr.responseText});
						
						if (xhr.responseJSON) {
							if (xhr.responseJSON.data && xhr.responseJSON.data.message) {
								errorMsg = xhr.responseJSON.data.message;
							} else if (xhr.responseJSON.message) {
								errorMsg = xhr.responseJSON.message;
							}
						} else if (xhr.responseText) {
							try {
								var parsed = JSON.parse(xhr.responseText);
								if (parsed.data && parsed.data.message) {
									errorMsg = parsed.data.message;
								} else if (parsed.message) {
									errorMsg = parsed.message;
								}
							} catch(e) {
								errorMsg += ' (HTTP ' + xhr.status + ': ' + status + ')';
							}
						} else {
							errorMsg += ' (HTTP ' + xhr.status + ': ' + status + ')';
						}
						
						$logsDiv.html('<div style="color: #f48771;">[' + new Date().toLocaleTimeString() + '] ' + erp7syncEscapeHtml(erp7ProductsI18n.error_prefix) + ' ' + erp7syncEscapeHtml(errorMsg) + '</div>');
							erp7syncShowActionNotice(errorMsg, 'error');
						$btn.prop('disabled', false);
						$productsBtn.prop('disabled', false);
						$exportBtn.prop('disabled', false);
						$stopBtn.hide();
						// Hide sync progress section when sync fails
						$progressDiv.slideUp();
					}
				});
			});

			// Import Images — extras queue only, for products already in WooCommerce.
			// Say what went wrong somewhere the person can actually see it.
			// The log console lives inside the progress panel, which is hidden
			// until a run starts and slid shut again on failure — so anything
			// written there on an error was invisible by construction.
			function erp7syncShowActionNotice(message, type) {
				var $notice = $('#erp7sync-action-notice');
				if (!$notice.length || !message) { return; }
				$notice
					.removeClass('notice-warning notice-error notice-success')
					.addClass('notice-' + (type || 'warning'))
					.find('p').text(message);
				$notice.show();
			}
			function erp7syncClearActionNotice() {
				$('#erp7sync-action-notice').hide().find('p').text('');
			}

			$('#wc-odoo-import-images-btn').on('click', function() {
				var $btn = $(this);
				var $productsBtn = $('#wc-odoo-realtime-sync-products-btn');
				var $inventoryBtn = $('#wc-odoo-realtime-sync-inventory-btn');
				var $exportBtn = $('#wc-odoo-export-products-btn');
				var $stopBtn = $('#wc-odoo-stop-realtime-sync-btn');
				var $progressDiv = $('#wc-odoo-realtime-sync-progress');
				var $logsDiv = $('#wc-odoo-realtime-sync-logs');

				$btn.prop('disabled', true);
				$productsBtn.prop('disabled', true);
				$inventoryBtn.prop('disabled', true);
				$exportBtn.prop('disabled', true);
				$stopBtn.show();
				$progressDiv.slideDown();
				$('#wc-odoo-realtime-progress-bar').css('width', '0%');
				$('#wc-odoo-realtime-progress-text').text('0%');
				$logsDiv.html('<div style="color: #858585;"><?php echo esc_js( __( 'Starting image import...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?></div>');

				$.ajax({
					url: erp7sync_ajax.ajax_url,
					type: 'POST',
					data: {
						action: 'erp7sync_import_images',
						all_images: $('#wc-odoo-import-images-all').is(':checked') ? '1' : '0',
						nonce: erp7sync_ajax.nonce
					},
					complete: function() { erp7AwaitingRunStart = false; },
					success: function(response) {
						if (response.success) {
							var message = response.data && response.data.message ? response.data.message : '<?php echo esc_js( __( 'Image import started successfully', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>';
							erp7syncClearActionNotice();
							$logsDiv.html('<div style="color: #4ec9b0;">[' + new Date().toLocaleTimeString() + '] ' + erp7syncEscapeHtml(message) + '</div>');
							startRealtimeSyncPolling();
						} else {
							if (response.data && response.data.already_running) {
								$logsDiv.html('<div style="color: #dcdcaa;">[' + new Date().toLocaleTimeString() + '] ' + erp7syncEscapeHtml(response.data.message || '') + '</div>');
								erp7syncShowActionNotice(response.data.message || '', 'warning');
								startRealtimeSyncPolling();
								return;
							}
							var errorMsg = response.data && response.data.message ? response.data.message : '<?php echo esc_js( __( 'Failed to start image import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>';
							$logsDiv.html('<div style="color: #f48771;">[' + new Date().toLocaleTimeString() + '] ' + erp7syncEscapeHtml(erp7ProductsI18n.error_prefix) + ' ' + erp7syncEscapeHtml(errorMsg) + '</div>');
							erp7syncShowActionNotice(errorMsg, 'error');
							$stopBtn.hide();
							$progressDiv.slideUp();
							updateButtonStates();
						}
					},
					error: function(xhr, status, error) {
						var errorMsg = '<?php echo esc_js( __( 'Error starting image import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>';
						if (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
							errorMsg = xhr.responseJSON.data.message;
						} else {
							errorMsg += ' (HTTP ' + xhr.status + ': ' + status + ')';
						}
						$logsDiv.html('<div style="color: #f48771;">[' + new Date().toLocaleTimeString() + '] ' + erp7syncEscapeHtml(erp7ProductsI18n.error_prefix) + ' ' + erp7syncEscapeHtml(errorMsg) + '</div>');
							erp7syncShowActionNotice(errorMsg, 'error');
						$stopBtn.hide();
						$progressDiv.slideUp();
						updateButtonStates();
					}
				});
			});

			// Stop Real-Time Sync
			$('#wc-odoo-stop-realtime-sync-btn').on('click', function() {
				var $btn = $(this);
				$btn.prop('disabled', true).text('<?php echo esc_js( __( 'Stopping...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
				
				$.ajax({
					url: erp7sync_ajax.ajax_url,
					type: 'POST',
					data: {
						// Canonical stop. erp7sync_stop_realtime_sync only clears
						// erp7sync_realtime_* state, which a scheduled import never
						// sets — the button would report success and the import
						// would carry on. data-flow comes from the poller.
						action: 'erp7sync_stop_sync',
						flow: $btn.attr('data-flow') || 'realtime_sync',
						nonce: erp7sync_ajax.nonce
					},
					success: function(response) {
						if (response.success) {
							if (realtimeSyncInterval) {
								clearInterval(realtimeSyncInterval);
								realtimeSyncInterval = null;
							}
							location.reload();
						} else {
							var errorMsg = response.data && response.data.message ? response.data.message : '<?php echo esc_js( __( 'Failed to stop sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>';
							alert(errorMsg);
							$btn.prop('disabled', false).text('<?php echo esc_js( __( 'Stop Sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
						}
					},
					error: function(xhr) {
						var errorMsg = '<?php echo esc_js( __( 'Error stopping sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>';
						if (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
							errorMsg = xhr.responseJSON.data.message;
						}
						alert(errorMsg);
						$btn.prop('disabled', false).text('<?php echo esc_js( __( 'Stop Sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
					}
				});
			});

			// Export Products
			$('#wc-odoo-export-products-btn').on('click', function() {
				var $btn = $(this);
				var $productsBtn = $('#wc-odoo-realtime-sync-products-btn');
				var $inventoryBtn = $('#wc-odoo-realtime-sync-inventory-btn');
				var $imagesBtn = $('#wc-odoo-import-images-btn');
				var $progressDiv = $('#wc-odoo-realtime-sync-progress');
				var $logsDiv = $('#wc-odoo-realtime-sync-logs');

				// "Enable Product Export" ticked but not saved yet. The export reads
				// the saved setting, so say that, instead of asking "are you sure"
				// about a run that would be refused. Same notice as Import Products.
				if ('1' !== String($btn.attr('data-saved-on'))) {
					erp7syncShowActionNotice(<?php echo wp_json_encode( self::product_export_unsaved_message() ); ?>, 'warning');
					return;
				}

				if (!confirm('<?php echo esc_js( __( 'Are you sure you want to export all products to Odoo?', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>')) {
					return;
				}
				
				$btn.prop('disabled', true);
				$productsBtn.prop('disabled', true);
				$inventoryBtn.prop('disabled', true);
				$imagesBtn.prop('disabled', true);
				$progressDiv.slideDown();
				$logsDiv.html('<div style="color: #858585;"><?php echo esc_js( __( 'Starting product export...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?></div>');
				
				// Start polling for progress updates
				startRealtimeSyncPolling();
				
				$.ajax({
					url: erp7sync_ajax.ajax_url,
					type: 'POST',
					data: {
						action: 'erp7sync_export_products',
						nonce: erp7sync_ajax.nonce
					},
					complete: function() { erp7AwaitingRunStart = false; },
					success: function(response) {
						// The server accepted the run this click started, so the next
						// "not running" answer is its end. A run of unchanged products
						// can finish before the first poll ever sees it running, and
						// the panel then never showed "Export finished" (QA 19 Oct).
						if (response && response.success) {
							sawRealtimeRunning = true;
						}
						// Polling handles running-state UI; errors come back as
						// success:false on HTTP 200 and must stop the panel here.
						if (response && !response.success) {
							if (realtimeSyncInterval) {
								clearInterval(realtimeSyncInterval);
								realtimeSyncInterval = null;
							}
							var errorMsg = (response.data && response.data.message)
								? response.data.message
								: '<?php echo esc_js( __( 'Error exporting products', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>';
							// Free-plan quota: the upgrade modal is the primary message.
							if (response.data && response.data.code === 'quota_exceeded' && typeof window.erp7syncShowLimitModal === 'function') {
								window.erp7syncShowLimitModal('products');
							} else {
								// The log box below is inside the panel that slides shut
								// next, so the refusal also goes where it stays visible.
								erp7syncShowActionNotice(errorMsg, 'error');
							}
							$logsDiv.html('<div style="color: #f48771;">[' + new Date().toLocaleTimeString() + '] ' + erp7syncEscapeHtml(errorMsg) + '</div>');
							$progressDiv.slideUp();
							updateButtonStates();
						}
					},
					error: function(xhr) {
						var errorMsg = '<?php echo esc_js( __( 'Error exporting products', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>';
						if (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
							errorMsg = xhr.responseJSON.data.message;
						}
						$logsDiv.html('<div style="color: #f48771;">[' + new Date().toLocaleTimeString() + '] ' + erp7syncEscapeHtml(erp7ProductsI18n.error_prefix) + ' ' + erp7syncEscapeHtml(errorMsg) + '</div>');
							erp7syncShowActionNotice(errorMsg, 'error');
						// Update button states based on settings
						updateButtonStates();
					}
				});
			});

			// Backfill: link order-created products to their Odoo template so
			// inventory sync can see them. Loops in batches until nothing is left.
			$('#erp7sync-backfill-template-ids-btn').on('click', function () {
				var $btn = $(this);
				var $out = $('#erp7sync-backfill-status');
				var linked = 0;
				$btn.prop('disabled', true);

				function runBatch() {
					$out.text('<?php echo esc_js( __( 'Linking…', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
					$.post(erp7sync_ajax.ajax_url, {
						action: 'erp7sync_backfill_template_ids',
						nonce: erp7sync_ajax.nonce,
						batch: 100
					}).done(function (res) {
						if (!res || !res.success || !res.data) {
							$out.text((res && res.data && res.data.message) ? res.data.message : 'Failed.');
							$btn.prop('disabled', false);
							return;
						}
						linked += (res.data.updated || 0);
						$out.text(res.data.message || '');
						// Stop when a batch links nothing, otherwise an unresolvable
						// product would loop forever.
						if ((res.data.remaining || 0) > 0 && (res.data.updated || 0) > 0) {
							runBatch();
						} else {
							$btn.prop('disabled', false);
							if ((res.data.remaining || 0) === 0) {
								$('.erp7sync-backfill-notice').slideUp();
							}
						}
					}).fail(function () {
						$out.text('<?php echo esc_js( __( 'Request failed.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
						$btn.prop('disabled', false);
					});
				}
				runBatch();
			});

			// Is a product-area run already under way at page load?
			//
			// This used to read erp7sync_realtime_sync_running alone — a flag only
			// the manual buttons set. A scheduled import sets erp7sync_product_import_running
			// instead, so the tab rendered no panel, no log and no Stop while an
			// import was plainly running (and, since the trigger buttons are now
			// disabled during a run, no explanation for why they were greyed out).
			<?php
			$erp7sync_products_running = erp7sync_sync_flow_running( 'realtime_sync' )
				|| erp7sync_sync_flow_running( 'product_import' )
				|| erp7sync_sync_flow_running( 'product_import_extras' );
			if ( $erp7sync_products_running ) :
			?>
			$('#wc-odoo-realtime-sync-progress').show();
			$('#wc-odoo-stop-realtime-sync-btn').show();
			<?php else : ?>
			// Hide sync progress section when sync is not running
			$('#wc-odoo-realtime-sync-progress').hide();
			<?php endif; ?>
			// Poll regardless: a run started from cron, or from another tab, must
			// bring the panel up here without a reload. The poller reveals the
			// panel itself when it sees a live run, and sawRealtimeRunning stops
			// an idle tab replaying an old completion.
			// Button enable/disable is deliberately NOT touched here — the global
			// sync widget owns that via data-erp7sync-lock.
			startRealtimeSyncPolling();

			// Legacy import button - redirect to real-time sync
			$('#wc-odoo-import-products-btn').on('click', function() {
				var $btn = $(this);
				var $stopBtn = $('#wc-odoo-stop-import-btn');
				$btn.prop('disabled', true).text('<?php echo esc_js( __( 'Starting...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
				$stopBtn.show();

				var handleSuccess = function(response) {
					if (response && response.success) {
						// Check if import is already running - don't show alert or reload
						if (response.data && response.data.already_running) {
							// Import is already running, just update UI silently
							$btn.text('<?php echo esc_js( __( 'Import Running...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
							// Don't reload, just show status
							return;
						}
						
						$btn.text('<?php echo esc_js( __( 'Import Started', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
						setTimeout(function() {
							location.reload();
						}, 1000);
					} else {
						var errorMsg = response && response.data && response.data.message 
							? response.data.message 
							: '<?php echo esc_js( __( 'Failed to start import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>';
						if (response && response.data && response.data.error) {
							errorMsg += '\n\nError: ' + response.data.error;
						}
						// Free-plan quota: show the upgrade modal instead of an alert.
						if (response && response.data && response.data.code === 'quota_exceeded' && typeof window.erp7syncShowLimitModal === 'function') {
							window.erp7syncShowLimitModal('products');
						} else if (!response || !response.data || !response.data.already_running) {
							// Only show alert for actual errors, not "already running"
							alert(errorMsg);
						}
						$btn.prop('disabled', false).text('<?php echo esc_js( __( 'Start Import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
						$stopBtn.hide();
						console.error('Product import error:', response);
					}
				};

				var handleError = function(xhr, status, error, isFallback) {
					var errorMsg = '<?php echo esc_js( __( 'Error starting import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>';
					if (xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
						errorMsg = xhr.responseJSON.data.message;
					} else if (error) {
						errorMsg += ': ' + error;
					}

					// Fallback to REST route if admin-ajax is blocked (403)
					if (!isFallback && xhr && xhr.status === 403 && erp7sync_ajax.rest_import_url) {
						$.ajax({
							url: erp7sync_ajax.rest_import_url,
							type: 'POST',
							headers: {
								'X-WP-Nonce': erp7sync_ajax.rest_nonce
							},
							success: handleSuccess,
							error: function(x2, s2, e2) {
								handleError(x2, s2, e2, true);
							}
						});
						return;
					}

					alert(errorMsg);
					$btn.prop('disabled', false).text('<?php echo esc_js( __( 'Start Import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
					$stopBtn.hide();
					console.error('Product import AJAX error:', {xhr: xhr, status: status, error: error});
				};
				
				$.ajax({
					url: erp7sync_ajax.ajax_url,
					type: 'POST',
					data: {
						action: 'erp7sync_import_products',
						nonce: erp7sync_ajax.nonce
					},
					headers: {
						'X-WP-Nonce': erp7sync_ajax.nonce
					},
					success: handleSuccess,
					error: function(xhr, status, error) {
						handleError(xhr, status, error, false);
					}
				});
			});

			$('#wc-odoo-stop-import-btn').on('click', function() {
				var $btn = $(this);
				$btn.prop('disabled', true).text('<?php echo esc_js( __( 'Stopping...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
				$('#wc-odoo-import-products-btn').prop('disabled', true);
				
				$.ajax({
					url: erp7sync_ajax.ajax_url,
					type: 'POST',
					data: {
						action: 'erp7sync_stop_product_import',
						nonce: erp7sync_ajax.nonce
					},
					headers: {
						'X-WP-Nonce': erp7sync_ajax.nonce
					},
					success: function(response) {
						if (response.success) {
							location.reload();
						} else {
							var errorMsg = response.data && response.data.message 
								? response.data.message 
								: '<?php echo esc_js( __( 'Failed to stop import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>';
							alert(errorMsg);
							$btn.prop('disabled', false).text('<?php echo esc_js( __( 'Stop Import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
							$('#wc-odoo-import-products-btn').prop('disabled', false);
						}
					},
					error: function(xhr, status, error) {
						var errorMsg = '<?php echo esc_js( __( 'Error stopping import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>';
						if (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
							errorMsg = xhr.responseJSON.data.message;
						} else if (error) {
							errorMsg += ': ' + error;
						}
						alert(errorMsg);
						$btn.prop('disabled', false).text('<?php echo esc_js( __( 'Stop Import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
						$('#wc-odoo-import-products-btn').prop('disabled', false);
						console.error('Product import stop AJAX error:', {xhr: xhr, status: status, error: error});
					}
				});
			});
			
		});
		<?php
		$erp7sync_products_tab_js = ob_get_clean();
		wp_add_inline_script( 'erp7sync-admin', $erp7sync_products_tab_js );
	}


	/**
	 * Clear customer export status and queue (for stuck export or reset).
	 */
	public function clear_customer_export_status() {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Clear background-process batch options.

		$customer_export_identifier = 'wp_odoo_wc_customer_export';
		$key_pattern = $wpdb->esc_like( $customer_export_identifier . '_batch_' ) . '%';
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $key_pattern ) );
		delete_site_transient( $customer_export_identifier . '_process_lock' );
		delete_option( 'erp7sync_customer_export_running' );
		delete_option( 'erp7sync_customer_export_started_at' );
		delete_option( 'erp7sync_customer_export_count' );
		delete_option( 'erp7sync_customer_export_remaining' );
		delete_option( 'erp7sync_customer_export_stop' );
		delete_option( 'erp7sync_customer_export_last_sync' );
		delete_option( 'erp7sync_customer_export_completed_at' );
		delete_option( 'erp7sync_customer_export_batch_total' );
		delete_option( 'erp7sync_customer_export_quota_skipped' );
		wp_clear_scheduled_hook( $customer_export_identifier . '_cron' );
		// Clear API queue customer export rows and cron.
		if ( class_exists( 'ERP7Sync_Api_Queue' ) ) {
			$api_queue = new ERP7Sync_Api_Queue();
			$api_queue->delete_pending_by_type( ERP7Sync_Api_Queue::TYPE_CUSTOMER_EXPORT );
			wp_clear_scheduled_hook( 'erp7sync_process_api_queue_all' );
		}
		if ( class_exists( 'ERP7Sync_Customer_Export' ) ) {
			$processor = new ERP7Sync_Customer_Export();
			if ( method_exists( $processor, 'cancel_process' ) ) {
				$processor->cancel_process();
			}
		}

		// phpcs:enable
	}


		/**
		 * Render Customers Tab.
		 */
	public function render_customers_tab() {
		if ( function_exists( 'erp7sync_can_use_feature' ) && ! erp7sync_can_use_feature( 'customers' ) ) {
			$this->render_locked_panel( __( 'Customer Sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			return;
		}
		if ( function_exists( 'erp7sync_render_quota_progress_note' ) ) {
			erp7sync_render_quota_progress_note( 'customers' );
		}
		// Handle form submission.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified below
		if ( isset( $_POST['submit'] ) && isset( $_POST['erp7sync_customer_settings_nonce'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified below
			$nonce = isset( $_POST['erp7sync_customer_settings_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['erp7sync_customer_settings_nonce'] ) ) : '';
			if ( wp_verify_nonce( $nonce, 'erp7sync_customer_settings' ) ) {

				$export_roles = isset( $_POST['erp7sync_customer_export_roles'] ) && is_array( $_POST['erp7sync_customer_export_roles'] ) 
					? array_map( 'sanitize_text_field', wp_unslash( $_POST['erp7sync_customer_export_roles'] ) )
					: array();

				$settings = array(
					// Defaults to yes when the field is absent only because this
					// form always renders it; a POST without it means unticked.
					'customer_import_addresses' => isset( $_POST['erp7sync_customer_import_addresses'] ) ? 'yes' : 'no',
					'customer_export_enabled' => isset( $_POST['erp7sync_customer_export_enabled'] ) ? 'yes' : 'no',
					'customer_match_by_phone' => isset( $_POST['erp7sync_customer_match_by_phone'] ) ? 'yes' : 'no',
					'order_export_without_email' => isset( $_POST['erp7sync_order_export_without_email'] ) ? 'yes' : 'no',
					'customer_company_from_billing' => isset( $_POST['erp7sync_customer_company_from_billing'] ) ? 'yes' : 'no',
					// A meta key: letters, digits, _ and -, as WordPress stores them.
					'customer_vat_meta_key' => preg_replace( '/[^A-Za-z0-9_\-]/', '', sanitize_text_field( wp_unslash( $_POST['erp7sync_customer_vat_meta_key'] ?? '' ) ) ),
					'customer_export_roles' => $export_roles,
					'customer_update_to_odoo_on_wc_update' => isset( $_POST['erp7sync_customer_update_to_odoo_on_wc_update'] ) ? 'yes' : 'no',
				);

				$this->save_unified_settings( $settings );

				// Customer import keeps its own standalone options, which is
				// where the cron and the older Import screen already read it
				// from — erp7sync_flow_enabled() reads the same.
				//
				// '1'/'0', not 'yes'/'no'. register_setting() hooks its sanitize
				// callback onto sanitize_option_{$option}, which update_option()
				// runs on EVERY write — not only on Settings API saves. This
				// option is registered with sanitize_bool(), which accepts
				// '1'/1/true/'on' and turns everything else into '0'. Writing
				// 'yes' here was silently stored as '0', so the switch saved
				// itself off every time.
				update_option( 'erp7sync_import_customers', isset( $_POST['erp7sync_import_customers_toggle'] ) ? '1' : '0', false );
				$erp7sync_cust_freq = sanitize_text_field( wp_unslash( $_POST['erp7sync_import_customers_interval'] ?? 'daily' ) );
				if ( ! in_array( $erp7sync_cust_freq, array( 'hourly', 'twicedaily', 'daily' ), true ) ) {
					$erp7sync_cust_freq = 'daily';
				}
				update_option( 'erp7sync_import_customers_interval', $erp7sync_cust_freq, false );

				echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved successfully!', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</p></div>';
			}
		}

		$unified_settings = $this->get_unified_settings();

		$export_enabled = ( $unified_settings['customer_export_enabled'] ?? 'no' ) === 'yes';
		$match_by_phone = erp7sync_customer_match_by_phone();
		$orders_without_email = erp7sync_order_export_without_email();
		$company_from_billing = erp7sync_customer_company_from_billing();
		$vat_meta_key = (string) ( $unified_settings['customer_vat_meta_key'] ?? '' );
		$update_on_wc_update = ( $unified_settings['customer_update_to_odoo_on_wc_update'] ?? get_option( 'erp7sync_customer_update_to_odoo_on_wc_update', 'yes' ) ) === 'yes';
		$export_roles = $unified_settings['customer_export_roles'] ?? array();
		if ( ! is_array( $export_roles ) ) {
			$export_roles = array();
		}

		// Get all WordPress user roles
		$wp_roles = wp_roles();
		$all_roles = $wp_roles->get_names();

		// Handle manual reset of stuck export (e.g. process died before first task).
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce verified before clearing.
		if ( isset( $_GET['erp7sync_reset_customer_export'] ) && '1' === $_GET['erp7sync_reset_customer_export'] && isset( $_GET['_wpnonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'erp7sync_reset_customer_export' ) ) {
			$this->clear_customer_export_status();
			wp_safe_redirect( remove_query_arg( array( 'erp7sync_reset_customer_export', '_wpnonce' ), esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) ) ) );
			exit;
		}

		// Get progress – prefer live numbers from API queue so UI always matches DB.
		$is_running = get_option( 'erp7sync_customer_export_running', false );
		$total      = (int) get_option( 'erp7sync_customer_export_count', 0 );
		$remaining  = (int) get_option( 'erp7sync_customer_export_remaining', 0 );
		// Stored as a MySQL datetime (the progress counts need it that way);
		// older installs may still hold a Unix timestamp, so accept both.
		$erp7sync_started_raw = (string) get_option( 'erp7sync_customer_export_started_at', '' );
		$started_at           = ctype_digit( $erp7sync_started_raw )
			? (int) $erp7sync_started_raw
			: ( '' !== $erp7sync_started_raw ? (int) strtotime( $erp7sync_started_raw ) : 0 );

		$customer_export_failed = 0;
		$completed              = $total - $remaining;

		if ( class_exists( 'ERP7Sync_Api_Queue' ) ) {
			$api_queue = new ERP7Sync_Api_Queue();
			$pending   = $api_queue->count_pending( ERP7Sync_Api_Queue::TYPE_CUSTOMER_EXPORT );
			$awaiting  = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_CUSTOMER_EXPORT, ERP7Sync_Api_Queue::STATUS_AWAITING_WEBHOOK );
			$completed = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_CUSTOMER_EXPORT, ERP7Sync_Api_Queue::STATUS_COMPLETED );
			$customer_export_failed = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_CUSTOMER_EXPORT, ERP7Sync_Api_Queue::STATUS_FAILED );
			$total     = $pending + $awaiting + $completed + $customer_export_failed;
			$remaining = max( 0, $total - $completed - $customer_export_failed );

			// Derive running flag from queue if any work is left.
			if ( $pending + $awaiting === 0 && $remaining <= 0 ) {
				$is_running = false;
			} elseif ( $pending + $awaiting > 0 ) {
				$is_running = true;
			}
		}

		// If export is "running" but has not advanced for 2+ minutes, treat as stuck and clear.
		if ( $is_running && $total > 0 && $remaining === $total && ( $started_at <= 0 || ( time() - $started_at ) > 120 ) ) {
			$this->clear_customer_export_status();
			$is_running = false;
			$remaining  = 0;
		}

		$progress  = $total > 0 ? round( ( $completed / $total ) * 100 ) : 0;
		$last_sync = get_option( 'erp7sync_customer_export_completed_at', '' );

		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=wc-odoo-settings&tab=customers' ) ); ?>">
			<?php wp_nonce_field( 'erp7sync_customer_settings', 'erp7sync_customer_settings_nonce' ); ?>
			
			<!-- Customer Export Section: WooCommerce → Odoo -->
			<div class="wc-odoo-settings-section" style="margin: 20px 0; padding: 20px; background: #fff; border: 1px solid #ccd0d4; border-radius: 4px; box-shadow: 0 1px 1px rgba(0,0,0,.04);">
				<div style="display: flex; align-items: center; gap: 10px; margin-bottom: 12px;">
					<span class="dashicons dashicons-upload" style="font-size: 24px; width: 24px; height: 24px;"></span>
					<h2 style="margin: 0;"><?php esc_html_e( 'Manual Export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h2>
				</div>
				<div style="display: flex; align-items: center; gap: 8px; margin: 8px 0 15px 0; padding: 8px; background: #f6f7f7; border: 1px solid #dcdcde; border-radius: 4px; font-size: 13px;">
					<span style="color: #666; font-weight: 600;"><?php esc_html_e( 'WooCommerce', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
					<span class="dashicons dashicons-arrow-right-alt" style="font-size: 18px;"></span>
					<span style="color: #666; font-weight: 600;"><?php esc_html_e( 'Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
				</div>
				<p style="color: #666; margin-bottom: 15px;"><?php esc_html_e( 'Start a manual customer export to Odoo. This will queue all unsynced customers for export.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
				<button type="button" id="wc-odoo-export-customers-btn" class="button erp7sync-sync-btn button-primary" <?php echo $is_running ? 'disabled' : ''; ?>>
					<span class="dashicons dashicons-upload" aria-hidden="true"></span>
					<?php echo $is_running ? esc_html__( 'Export Running...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) : esc_html__( 'Start Export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
				</button>
				<?php if ( $is_running ) : ?>
					<a href="<?php echo esc_url( wp_nonce_url( add_query_arg( 'erp7sync_reset_customer_export', '1', admin_url( 'admin.php?page=wc-odoo-settings&tab=customers' ) ), 'erp7sync_reset_customer_export' ) ); ?>" class="button" style="margin-left: 8px;"><?php esc_html_e( 'Reset stuck export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></a>
				<?php endif; ?>
				
				<?php // Always rendered, hidden when idle: a scheduled export must be able
				// to reveal this panel without a page reload, and a conditional block
				// that is absent from the DOM can never be shown by JS. ?>
			<div id="wc-odoo-customer-export-progress" class="erp7sync-progress-panel" style="<?php echo $is_running ? '' : 'display: none;'; ?>">
					<h3 style="margin-top: 0;"><?php esc_html_e( 'Export Progress', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h3>
					<div class="wc-odoo-progress-bar erp7sync-progress-fluid">
						<div id="wc-odoo-customer-export-fill" class="wc-odoo-progress-fill" style="width: <?php echo esc_attr( $progress ); ?>%;"></div>
					</div>
					<p>
						<strong><?php esc_html_e( 'Status:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
						<span id="wc-odoo-customer-export-status">
							<?php echo $is_running ? esc_html__( 'Running', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) : esc_html__( 'Completed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</span>
					</p>
					<p>
						<strong><?php esc_html_e( 'Progress:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
						<span id="wc-odoo-customer-export-count"><?php echo esc_html( $completed ); ?></span> /
						<span id="wc-odoo-customer-export-total"><?php echo esc_html( $total ); ?></span>
						(<span id="wc-odoo-customer-export-percent"><?php echo esc_html( $progress ); ?></span>%)
						| <strong><?php esc_html_e( 'Failed:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
						<span id="wc-odoo-customer-export-failed"<?php echo $customer_export_failed > 0 ? ' style="color: #d63638;"' : ''; ?>><?php echo esc_html( $customer_export_failed ); ?></span>
					</p>
					<?php
					$erp7sync_ce_quota_skipped = (int) get_option( 'erp7sync_customer_export_quota_skipped', 0 );
					$erp7sync_ce_batch_total   = (int) get_option( 'erp7sync_customer_export_batch_total', 0 );
					if ( $erp7sync_ce_quota_skipped > 0 ) :
						?>
						<div class="erp7sync-quota-note">
							<span class="dashicons dashicons-info-outline" aria-hidden="true"></span>
							<span>
								<?php
								printf(
									/* translators: 1: syncing count, 2: total found, 3: skipped count */
									esc_html__( 'Syncing %1$d of %2$d — free plan limit; %3$d skipped until upgrade or monthly reset.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
									max( 0, $erp7sync_ce_batch_total - $erp7sync_ce_quota_skipped ),
									$erp7sync_ce_batch_total,
									$erp7sync_ce_quota_skipped
								);
								?>
							</span>
						</div>
					<?php endif; ?>
					<?php if ( $last_sync ) : ?>
					<p>
						<strong><?php esc_html_e( 'Last Completed:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
						<?php echo esc_html( $last_sync ); ?>
					</p>
					<?php endif; ?>
					<div id="wc-odoo-customer-export-log" class="erp7sync-log-console" role="log" aria-live="polite" hidden></div>
					<p>
						<button type="button" id="wc-odoo-stop-customer-export-btn" class="button erp7sync-sync-btn erp7sync-button-danger"<?php echo $is_running ? '' : ' style="display:none;"'; ?>>
							<span class="dashicons dashicons-dismiss" aria-hidden="true"></span>
							<?php esc_html_e( 'Stop Export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</button>
					</p>
				</div>
			</div>
			
			<?php
			// Customer import, Odoo → WooCommerce. The flow has existed since
			// August and ran only if a daily cron fired and only if somebody had
			// set an option on render_import_tab() — reachable at ?tab=import and
			// absent from the navigation. From this screen there was nothing to
			// find, which is why a tester reported the feature as missing.
			$erp7sync_cust_import_on   = function_exists( 'erp7sync_flow_enabled' )
				&& erp7sync_flow_enabled( ERP7Sync_Api_Queue::TYPE_CUSTOMER_IMPORT );
			$erp7sync_cust_import_freq = (string) get_option( 'erp7sync_import_customers_interval', 'daily' );
			$erp7sync_cust_import_last = (int) get_option( 'erp7sync_customer_import_last_run', 0 );
			// Defaults to on: a store already importing customers expects the
			// addresses that have always come with them.
			$erp7sync_cust_import_addr = 'no' !== ( $unified_settings['customer_import_addresses'] ?? 'yes' );
			$erp7sync_cust_import_busy = (bool) get_option( 'erp7sync_customer_import_running', false );
			?>
			<!-- Customer Import Settings Section: Odoo → WooCommerce -->
			<div class="wc-odoo-settings-section erp7sync-subcard">
				<div class="erp7sync-subcard__header">
					<span class="dashicons dashicons-download" aria-hidden="true"></span>
					<h3><?php esc_html_e( 'Customer import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h3>
				</div>
				<p class="erp7sync-subcard__intro"><?php esc_html_e( 'Odoo → WooCommerce', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>

				<table class="form-table">
					<tr>
						<th scope="row">
							<label for="erp7sync_import_customers_toggle"><?php esc_html_e( 'Enable Customer Import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_import_customers_toggle" name="erp7sync_import_customers_toggle" value="1" <?php checked( $erp7sync_cust_import_on ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Create WooCommerce customers from Odoo contacts marked as customers. Only contacts with an email address are imported — WooCommerce has no way to identify a customer without one.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
						</td>
					</tr>
				</table>
				<div id="wc-odoo-customer-import-body"<?php echo $erp7sync_cust_import_on ? '' : ' style="display: none;"'; ?>>
				<table class="form-table">
					<tr>
						<th scope="row">
							<label for="erp7sync_import_customers_interval"><?php esc_html_e( 'Import Frequency', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<select id="erp7sync_import_customers_interval" name="erp7sync_import_customers_interval" class="regular-text">
								<?php foreach ( array(
									'hourly'     => __( 'Hourly', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
									'twicedaily' => __( 'Twice Daily', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
									'daily'      => __( 'Daily', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
								) as $erp7sync_freq_key => $erp7sync_freq_label ) : ?>
									<option value="<?php echo esc_attr( $erp7sync_freq_key ); ?>" <?php selected( $erp7sync_cust_import_freq, $erp7sync_freq_key ); ?>><?php echo esc_html( $erp7sync_freq_label ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'How often to look for new Odoo contacts. A run queues every customer it has not seen before; on a very large Odoo it takes as many as it can and the next run carries on from there.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_customer_import_addresses"><?php esc_html_e( 'Import addresses', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_customer_import_addresses" name="erp7sync_customer_import_addresses" value="1" <?php checked( $erp7sync_cust_import_addr ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Fill the billing and shipping address from Odoo. Odoo\'s invoice contact becomes billing and its delivery contact becomes shipping.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
							<p class="description" style="margin-top: 6px;"><?php esc_html_e( 'Off: only the name, email and phone are imported, and WooCommerce addresses are left alone — useful when customers keep their own addresses at checkout. It is also one fewer Odoo call per contact, so a large import runs faster.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
				</table>
				<div class="erp7sync-manual-row" id="wc-odoo-import-customers-btn-wrap">
					<span class="erp7sync-manual-row__note">
						<?php
						if ( $erp7sync_cust_import_busy ) {
							esc_html_e( 'An import is running. Queued contacts are being processed in the background.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
						} elseif ( $erp7sync_cust_import_last ) {
							printf(
								/* translators: %s: human-readable time difference, e.g. "5 minutes" */
								esc_html__( 'Runs on the schedule above. Last run %s ago.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
								esc_html( human_time_diff( $erp7sync_cust_import_last ) )
							);
						} else {
							esc_html_e( 'Runs on the schedule above. Not run yet.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
						}
						?>
					</span>
					<span class="erp7sync-manual-row__actions">
						<button type="button" id="wc-odoo-import-customers-btn" class="button erp7sync-sync-btn" <?php disabled( $erp7sync_cust_import_busy ); ?>>
							<span class="dashicons dashicons-download" aria-hidden="true"></span>
							<?php esc_html_e( 'Import Customers', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
						</button>
						<span id="wc-odoo-import-customers-message"></span>
					</span>
				</div>
				<div id="wc-odoo-customer-import-progress" class="erp7sync-progress-panel" style="<?php echo $erp7sync_cust_import_busy ? '' : 'display: none;'; ?>">
					<h3 style="margin-top: 0;"><?php esc_html_e( 'Import Progress', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h3>
					<div class="wc-odoo-progress-bar erp7sync-progress-fluid">
						<div id="wc-odoo-customer-import-fill" class="wc-odoo-progress-fill" style="width: 0%;"></div>
					</div>
					<p>
						<strong><?php esc_html_e( 'Status:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
						<span id="wc-odoo-customer-import-status"><?php echo $erp7sync_cust_import_busy ? esc_html__( 'Running', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) : esc_html__( 'Waiting', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
					</p>
					<p>
						<strong><?php esc_html_e( 'Progress:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
						<span id="wc-odoo-customer-import-count">0</span> /
						<span id="wc-odoo-customer-import-total">0</span>
						(<span id="wc-odoo-customer-import-percent">0</span>%)
						| <strong><?php esc_html_e( 'Failed:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
						<span id="wc-odoo-customer-import-failed">0</span>
					</p>
					<div id="wc-odoo-customer-import-log" class="erp7sync-log-console" hidden></div>
				</div>
				</div><!-- #wc-odoo-customer-import-body -->
			</div>

			<!-- Customer Export Settings Section: WooCommerce → Odoo -->
			<div class="wc-odoo-settings-section erp7sync-subcard">
				<div class="erp7sync-subcard__header">
					<span class="dashicons dashicons-upload" aria-hidden="true"></span>
					<h3><?php esc_html_e( 'Customer export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h3>
				</div>
				<p class="erp7sync-subcard__intro"><?php esc_html_e( 'WooCommerce → Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
				
				<table class="form-table">
					<tr>
						<th scope="row">
							<label for="erp7sync_customer_export_enabled"><?php esc_html_e( 'Enable Customer Export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_customer_export_enabled" name="erp7sync_customer_export_enabled" value="1" <?php checked( $export_enabled ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Automatically export customers from WooCommerce to Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_customer_match_by_phone"><?php esc_html_e( 'Match Customers by Phone', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_customer_match_by_phone" name="erp7sync_customer_match_by_phone" value="1" <?php checked( $match_by_phone ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'When a customer\'s email address matches nobody in Odoo, look for their phone number as well.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
							<p class="description" style="margin-top: 4px; color: #646970;"><?php esc_html_e( 'For shops whose customers order by phone and give an address that does not reach them. Without this, each of their orders makes another copy of the same customer in Odoo. Spaces, brackets and country codes are ignored, so +33 6 12 34 56 78 finds 0612345678.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
							<p class="description" style="margin-top: 4px; color: #646970;"><?php esc_html_e( 'The email is always tried first. A number held by two customers in Odoo matches neither of them, and a new customer is created as before: two people really can share a line, and no sync should decide which of them placed the order.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_order_export_without_email"><?php esc_html_e( 'Export Orders Without an Email', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_order_export_without_email" name="erp7sync_order_export_without_email" value="1" <?php checked( $orders_without_email ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Send orders placed without an email address to Odoo, using the phone number to find or create the customer.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
							<p class="description" style="margin-top: 4px; color: #646970;"><?php esc_html_e( 'For shops whose checkout does not ask for an email. An order with neither an email nor a phone number is still not exported. A number held by several customers in Odoo goes to the one with the name on the order; if none has it, a new customer is created.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_customer_company_from_billing"><?php esc_html_e( 'Invoice the billing company', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_customer_company_from_billing" name="erp7sync_customer_company_from_billing" value="1" <?php checked( $company_from_billing ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'When an order has a company name, make the invoice out to that company in Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
							<p class="description" style="margin-top: 4px; color: #646970;"><?php esc_html_e( 'The company is found in Odoo by its VAT number, then by its name, or created. The person who ordered is added as a contact under it, and the company becomes the invoice address of the sales order. Orders without a company name go to Odoo as private customers, as before.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
							<p class="description" style="margin-top: 4px; color: #646970;"><?php esc_html_e( 'Works with Customer export switched off. A customer who already exists in Odoo as a private person keeps that contact; their company orders go to their contact under the company. Orders already in Odoo are not changed.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_customer_vat_meta_key"><?php esc_html_e( 'VAT number field', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<input type="text" class="regular-text" id="erp7sync_customer_vat_meta_key" name="erp7sync_customer_vat_meta_key" value="<?php echo esc_attr( $vat_meta_key ); ?>" placeholder="_billing_vat" style="max-width: 100%;">
							<p class="description" style="margin-top: 4px; color: #646970;"><?php esc_html_e( 'The order field your checkout stores the VAT number in. Its value is set as the company\'s VAT number in Odoo, which Peppol e-invoicing needs. Leave empty to send no VAT number. If Odoo rejects a number as invalid, the company is kept without it and the log says so.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
				</table>
				<div id="wc-odoo-customer-export-body"<?php echo $export_enabled ? '' : ' style="display: none;"'; ?>>
				<table class="form-table">
					<tr>
						<th scope="row">
							<label for="erp7sync_customer_update_to_odoo_on_wc_update"><?php esc_html_e( 'Update Odoo when customer is updated', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<label style="display: inline-flex; align-items: center; gap: 8px;">
								<input type="checkbox" id="erp7sync_customer_update_to_odoo_on_wc_update" name="erp7sync_customer_update_to_odoo_on_wc_update" value="1" <?php checked( $update_on_wc_update ); ?>>
								<span class="description" style="display: inline; margin: 0;"><?php esc_html_e( 'Update customer in Odoo when customer is updated in WooCommerce (profile, billing, shipping)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
							</label>
							<p class="description" style="margin-top: 6px;"><?php esc_html_e( 'Requires "Enable Customer Export" to be on. When enabled, any change to the customer in WooCommerce will sync to their Odoo record.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="erp7sync_customer_export_roles"><?php esc_html_e( 'Sync These User Roles', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></label>
						</th>
						<td>
							<div class="erp7sync-pillset" id="erp7sync_customer_export_roles">
								<?php foreach ( $all_roles as $role_key => $role_name ) : ?>
									<label class="erp7sync-pill">
										<input type="checkbox" name="erp7sync_customer_export_roles[]" value="<?php echo esc_attr( $role_key ); ?>" <?php checked( in_array( $role_key, $export_roles, true ) ); ?>>
										<span><?php echo esc_html( translate_user_role( $role_name ) ); ?></span>
									</label>
								<?php endforeach; ?>
							</div>
							<p class="description"><?php esc_html_e( 'Only users with the selected roles are exported — by the scheduled run, the Start Export button and the live update when a customer is saved. Select none and no registered customer is exported at all. Guests have no role, so they follow the guest setting instead.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
						</td>
					</tr>
				</table>
				</div><!-- #wc-odoo-customer-export-body -->
				
			<?php submit_button( __( 'Save changes', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>
			</div>
		</form>

		<?php ob_start(); ?>
		jQuery(document).ready(function($) {
			// Nothing below the master can run while it is off, so collapse it
			// rather than leaving dead controls interactive.
			function toggleCustomerExportSettings() {
				if ($('#erp7sync_customer_export_enabled').is(':checked')) {
					$('#wc-odoo-customer-export-body').slideDown();
				} else {
					$('#wc-odoo-customer-export-body').slideUp();
				}
			}

			toggleCustomerExportSettings();

			$('#erp7sync_customer_export_enabled').on('change', function() {
				toggleCustomerExportSettings();
			});

			// The import half, same shape. The button is inside the collapsed
			// body, so switching off hides it with everything else.
			//
			// The ajax handler reads the SAVED option, so a body revealed by a
			// switch nobody has saved yet would refuse with the very message
			// that hiding it was meant to avoid. Offered disabled instead,
			// saying what to do.
			var erp7syncCustImportSavedOn = <?php echo $erp7sync_cust_import_on ? 'true' : 'false'; ?>;

			function toggleCustomerImportSettings() {
				var on = $('#erp7sync_import_customers_toggle').is(':checked');
				var $btn = $('#wc-odoo-import-customers-btn');
				var $note = $('#wc-odoo-import-customers-message');

				if (on) {
					$('#wc-odoo-customer-import-body').slideDown();
				} else {
					$('#wc-odoo-customer-import-body').slideUp();
					return;
				}

				if (erp7syncCustImportSavedOn) {
					$note.removeClass('erp7sync-msg--warn').text('');
				} else {
					$btn.prop('disabled', true);
					$note.addClass('erp7sync-msg--warn').text('<?php echo esc_js( __( 'Save changes to run this.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
				}
			}

			toggleCustomerImportSettings();
			$('#erp7sync_import_customers_toggle').on('change', toggleCustomerImportSettings);

			$('#wc-odoo-import-customers-btn').on('click', function() {
				var $btn = $(this);
				var original = $btn.html();
				var $note = $('#wc-odoo-import-customers-message');

				$btn.prop('disabled', true).html('<span class="dashicons dashicons-update" aria-hidden="true"></span> <?php echo esc_js( __( 'Reading Odoo…', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
				$note.removeClass('erp7sync-msg--ok erp7sync-msg--warn erp7sync-msg--error').text('');

				$.post(erp7sync_ajax.ajax_url, {
					action: 'erp7sync_import_customers_now',
					nonce: erp7sync_ajax.nonce
				}).done(function(response) {
					var msg = (response && response.data && response.data.message) ? response.data.message : '';
					if (response && response.success) {
						// Queueing nothing is a real answer, not a failure — and
						// not a success either. A merchant pressing this because
						// customers are missing should not read "done" in green.
						var queued = (response.data && response.data.queued) ? response.data.queued : 0;
						$note.addClass(queued > 0 ? 'erp7sync-msg--ok' : 'erp7sync-msg--warn').text(msg);
						// Seed the panel from the answer we already have. A run of
						// one or two contacts is over before the first poll, and
						// the bar would otherwise read 0 / 0 for the whole of it.
						if (queued > 0) {
							$('#wc-odoo-customer-import-total').text(queued);
							$('#wc-odoo-customer-import-count').text(0);
							$('#wc-odoo-customer-import-percent').text(0);
						}
					} else {
						$note.addClass('erp7sync-msg--error').text(msg || '<?php echo esc_js( __( 'Could not start the customer import.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
						// The click showed the panel optimistically. Nothing
						// started, so take it away rather than leaving a run
						// on screen that does not exist.
						$('#wc-odoo-customer-import-progress').hide();
					}
				}).fail(function(xhr) {
					var msg = (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message)
						? xhr.responseJSON.data.message
						: '<?php echo esc_js( __( 'Could not reach the site to start the import.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>';
					$note.addClass('erp7sync-msg--error').text(msg);
					$('#wc-odoo-customer-import-progress').hide();
				}).always(function() {
					$btn.prop('disabled', false).html(original);
				});
			});

			$('#wc-odoo-export-customers-btn').on('click', function() {
				var $btn = $(this);
				$btn.prop('disabled', true).text('<?php echo esc_js( __( 'Starting...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
				
				$.ajax({
					url: erp7sync_ajax.ajax_url,
					type: 'POST',
					data: {
						action: 'erp7sync_export_customers',
						nonce: erp7sync_ajax.nonce
					},
					success: function(response) {
						if (response.success) {
							$btn.text('<?php echo esc_js( __( 'Export Running...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
							var total = (response.data && response.data.count) ? parseInt(response.data.count, 10) : 0;
							if (total > 0 && $('#wc-odoo-customer-export-progress').length) {
								$('#wc-odoo-customer-export-count').text(0);
								$('#wc-odoo-customer-export-total').text(total);
								$('#wc-odoo-customer-export-progress').closest('.wc-odoo-settings-section').find('#wc-odoo-customer-export-progress').show();
								$('#wc-odoo-customer-export-status').text('<?php echo esc_js( __( 'Running', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
								$('#wc-odoo-customer-export-fill').css('width', '0%');
								$('#wc-odoo-customer-export-percent').text(0);
							}
							setTimeout(function() { location.reload(); }, 800);
						} else {
							var errorMsg = response.data && response.data.message 
								? response.data.message 
								: '<?php echo esc_js( __( 'Failed to start export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>';
							if (response.data && response.data.error) {
								errorMsg += '\n\nError: ' + response.data.error;
							}
							alert(errorMsg);
							$btn.prop('disabled', false).text('<?php echo esc_js( __( 'Start Export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
							console.error('Customer export error:', response);
						}
					},
					error: function(xhr, status, error) {
						var errorMsg = '<?php echo esc_js( __( 'Error starting export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>';
						if (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
							errorMsg = xhr.responseJSON.data.message;
						} else if (error) {
							errorMsg += ': ' + error;
						}
						alert(errorMsg);
						$btn.prop('disabled', false).text('<?php echo esc_js( __( 'Start Export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
						console.error('Customer export AJAX error:', {xhr: xhr, status: status, error: error});
					}
				});
			});
			
			// Customer import console. Same snapshot endpoint as the export one
			// below: registering customer_import in erp7sync_sync_flows() is what
			// made it appear there, and in the global sync widget with it.
			//
			// No Stop button. The run is bounded at 500 contacts and each row is
			// one short Odoo read, so a stop control would mostly be a way to
			// leave the queue half-done.
			(function () {
				var $panel = $('#wc-odoo-customer-import-progress');
				var $log   = $('#wc-odoo-customer-import-log');
				if (!$panel.length) { return; }
				var ciSawRunning = false;

				function ciRenderLog(entries) {
					if (!$log.length || !entries || !entries.length) { return; }
					// Text nodes only: these lines carry customer names from Odoo.
					var el = $log[0];
					var atBottom = (el.scrollHeight - el.scrollTop - el.clientHeight) < 40;
					el.textContent = '';
					entries.forEach(function (entry) {
						var line = document.createElement('div');
						line.className = 'erp7sync-log-console__line is-' + (entry.type || 'info');
						var time = document.createElement('span');
						time.className = 'erp7sync-log-console__time';
						time.textContent = '[' + String(entry.time || '').split(' ').pop() + '] ';
						line.appendChild(time);
						line.appendChild(document.createTextNode(String(entry.message || '')));
						el.appendChild(line);
					});
					$log.prop('hidden', false);
					if (atBottom) { el.scrollTop = el.scrollHeight; }
				}

				// Adaptive, for the same reason as the export console: every poll
				// occupies a PHP worker and hosts commonly allow very few.
				var CI_ACTIVE_MS = 5000, CI_IDLE_MS = 20000, ciTimer = null;
				function ciDelay() { return ciSawRunning ? CI_ACTIVE_MS : CI_IDLE_MS; }
				function ciPoll() {
					if (document.hidden) { ciTimer = setTimeout(ciPoll, ciDelay()); return; }
					$.ajax({
						url: erp7sync_ajax.ajax_url,
						type: 'POST',
						data: {
							action: 'erp7sync_get_active_syncs',
							nonce: erp7sync_ajax.nonce,
							log_channels: 'customer_import'
						},
						success: function (response) {
							if (!response || !response.success || !response.data) { return; }
							var data = response.data;
							var row = null;
							(data.syncs || []).forEach(function (s) {
								if ((s.keys || [s.key]).indexOf('customer_import') !== -1) { row = s; }
							});
							if (data.logs && data.logs.customer_import) { ciRenderLog(data.logs.customer_import); }

							var $bar = $('#wc-odoo-customer-import-fill');
							if (row) {
								ciSawRunning = true;
								$panel.show();
								$('#wc-odoo-customer-import-count').text(row.completed);
								$('#wc-odoo-customer-import-total').text(row.total);
								$('#wc-odoo-customer-import-status').text('<?php echo esc_js( __( 'Running', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
								$('#wc-odoo-customer-import-failed').text(row.failed).css('color', row.failed > 0 ? '#d63638' : '');
								$bar.css('width', Math.max(row.percent || 0, 2) + '%');
								$('#wc-odoo-customer-import-percent').text(row.percent || 0);
							} else if (ciSawRunning) {
								ciSawRunning = false;
								$('#wc-odoo-customer-import-status').text('<?php echo esc_js( __( 'Completed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
								// "0 / 0 (100%)" is not a finished run, it is a run
								// that never had anything to do. Only claim a
								// complete bar when something was actually queued.
								var ciTotal = parseInt($('#wc-odoo-customer-import-total').text(), 10) || 0;
								if (ciTotal > 0) {
									$bar.css('width', '100%');
									$('#wc-odoo-customer-import-percent').text(100);
									// Count follows the bar, or a finished run reads
									// "0 / 1 (100%)" — three numbers, two of which
									// disagree with the one that is right.
									$('#wc-odoo-customer-import-count').text(ciTotal);
								} else {
									$panel.hide();
									return;
								}
								// Left on screen a while: the log is the only record
								// of which contacts were skipped and why.
								setTimeout(function () { $panel.fadeOut(400); }, 20000);
							}
						},
						complete: function () { ciTimer = setTimeout(ciPoll, ciDelay()); }
					});
				}
				ciPoll();

				// Pressing the button starts a run; poll at the fast rate straight
				// away rather than waiting out an idle interval.
				$('#wc-odoo-import-customers-btn').on('click', function () {
					$panel.show();
					$('#wc-odoo-customer-import-status').text('<?php echo esc_js( __( 'Starting…', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
					ciSawRunning = true;
					clearTimeout(ciTimer);
					ciTimer = setTimeout(ciPoll, 1500);
				});
			})();

			// Customer export console: progress + live log + Stop, driven by the
			// flow-agnostic snapshot the global widget already polls. Runs
			// unconditionally so a scheduled export (which never clicks the
			// button) brings the panel up here without a reload.
			(function () {
				var $panel  = $('#wc-odoo-customer-export-progress');
				var $log    = $('#wc-odoo-customer-export-log');
				var $stop   = $('#wc-odoo-stop-customer-export-btn');
				if (!$panel.length) { return; }
				var sawRunning = false;

				function renderLog(entries) {
					if (!$log.length || !entries || !entries.length) { return; }
					// Text nodes only: these lines carry customer names from Odoo.
					var el = $log[0];
					var atBottom = (el.scrollHeight - el.scrollTop - el.clientHeight) < 40;
					el.textContent = '';
					entries.forEach(function (entry) {
						var line = document.createElement('div');
						line.className = 'erp7sync-log-console__line is-' + (entry.type || 'info');
						var time = document.createElement('span');
						time.className = 'erp7sync-log-console__time';
						time.textContent = '[' + String(entry.time || '').split(' ').pop() + '] ';
						line.appendChild(time);
						line.appendChild(document.createTextNode(String(entry.message || '')));
						el.appendChild(line);
					});
					$log.prop('hidden', false);
					if (atBottom) { el.scrollTop = el.scrollHeight; }
				}

				// Adaptive: every poll occupies a PHP worker, and hosts commonly
				// allow very few. Fast only while the export is live, slow
				// otherwise, and nothing while the tab is in the background.
				var ACTIVE_MS = 10000, IDLE_MS = 20000, ceTimer = null;
				function ceDelay() { return sawRunning ? ACTIVE_MS : IDLE_MS; }
				function cePoll() {
					if (document.hidden) { ceTimer = setTimeout(cePoll, ceDelay()); return; }
					$.ajax({
						url: erp7sync_ajax.ajax_url,
						type: 'POST',
						data: {
							action: 'erp7sync_get_active_syncs',
							nonce: erp7sync_ajax.nonce,
							log_channels: 'customer_export'
						},
						success: function (response) {
							if (!response || !response.success || !response.data) { return; }
							var data = response.data;
							var row = null;
							(data.syncs || []).forEach(function (s) {
								if ((s.keys || [s.key]).indexOf('customer_export') !== -1) { row = s; }
							});
							if (data.logs && data.logs.customer_export) { renderLog(data.logs.customer_export); }

							var $bar = $('#wc-odoo-customer-export-fill');
							if (row) {
								sawRunning = true;
								$panel.show();
								$stop.show();
								$('#wc-odoo-customer-export-count').text(row.completed);
								$('#wc-odoo-customer-export-total').text(row.total);
								$('#wc-odoo-customer-export-status').text('<?php echo esc_js( __( 'Running', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
								var $failedEl = $('#wc-odoo-customer-export-failed');
								if ($failedEl.length) {
									$failedEl.text(row.failed).css('color', row.failed > 0 ? '#d63638' : '');
								}
								$bar.css('width', Math.max(row.percent || 0, 2) + '%');
								$('#wc-odoo-customer-export-percent').text(row.percent || 0);
							} else if (sawRunning) {
								sawRunning = false;
								$('#wc-odoo-customer-export-status').text('<?php echo esc_js( __( 'Completed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>');
								$bar.css('width', '100%');
								$('#wc-odoo-customer-export-percent').text(100);
								$stop.hide();
								// Show the completed state briefly, then hide the panel.
								// No reload — the settings form below may have unsaved edits.
								setTimeout(function () { $panel.fadeOut(400); }, 10000);
							}
						},
						// Reschedule after the response, never on a fixed interval.
						complete: function () { ceTimer = setTimeout(cePoll, ceDelay()); }
					});
				}
				cePoll();

				$stop.on('click', function () {
					var $btn = $(this);
					if (!window.confirm('<?php echo esc_js( __( 'Stop the customer export? Customers already exported stay exported; the rest are cancelled.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ); ?>')) { return; }
					$btn.prop('disabled', true);
					$.post(erp7sync_ajax.ajax_url, {
						action: 'erp7sync_stop_sync',
						flow: 'customer_export',
						nonce: erp7sync_ajax.nonce
					}).always(function () { $btn.prop('disabled', false); });
				});
			})();
		});
		<?php
		$erp7sync_customers_tab_js = ob_get_clean();
		wp_add_inline_script( 'erp7sync-admin', $erp7sync_customers_tab_js );
	}


	/**
	 * AJAX: Import Products.
	 */
	public function ajax_import_products() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
		erp7sync_ajax_deny_unless_feature( 'products' );
		$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
		$result = $this->start_product_import_process( $nonce );

		if ( is_wp_error( $result ) ) {
			// Check if it's an "already running" error - if so, return success with status
			if ( $result->get_error_code() === 'already_running' ) {
				$total = (int) get_option( 'erp7sync_product_import_count', 0 );
				$remaining = (int) get_option( 'erp7sync_product_import_remaining', 0 );
				$completed = $total - $remaining;
				
				// Ensure worker continues
				if ( class_exists( 'ERP7Sync_Queue' ) ) {
					ERP7Sync_Queue::triggerWorker();
				}
				
				wp_send_json_success( array(
					'message' => __( 'Import is already running. Processing will continue in the background.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'count' => $total,
					'remaining' => $remaining,
					'completed' => $completed,
					'already_running' => true,
				) );
				return;
			}
			
			wp_send_json_error(
				array(
					'message' => $result->get_error_message(),
					'error' => $result->get_error_message(),
					'code' => $result->get_error_code(),
				)
			);
			return;
		}

		wp_send_json_success( $result );
	}

	/**
	 * AJAX: Import Orders (One at a time) - REMOVED
	 * 
	 * This function has been removed. Use "Import Orders" instead.
	 */
	// Single-order ajax_import_orders removed (used wp_create_user; use bulk import instead).



	/**
	 * AJAX: Export Customers.
	 */
	public function ajax_export_customers() {
		$logger = new ERP7Sync_Logger();

		try {
			// Verify nonce.
			$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
			if ( ! wp_verify_nonce( $nonce, 'erp7sync_nonce' ) ) {
				$logger->error( erp7sync_log_text( 'Customer export: Invalid nonce' ), 'customer-export' );
				wp_send_json_error( array( 'message' => __( 'Security check failed. Please refresh the page and try again.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			}

			// Check permissions.
			if ( ! current_user_can( 'manage_options' ) ) {
				$logger->error( sprintf( erp7sync_log_text( 'Customer export: Permission denied for user %s' ), get_current_user_id() ), 'customer-export' );
				wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			}

			erp7sync_ajax_deny_unless_feature( 'customers' );

			// Check if already running.
			if ( get_option( 'erp7sync_customer_export_running', false ) ) {
				$logger->warning( erp7sync_log_text( 'Customer export: Already running' ), 'customer-export' );
				wp_send_json_error( array( 'message' => __( 'Export is already running', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			}

			$logger->info( erp7sync_log_text( 'Customer export: Starting export process' ), 'customer-export' );

			// Check API URL is configured.
			$api_url = erp7sync_get_setting( 'api_url', '' );
			if ( empty( $api_url ) ) {
				$error_msg = __( 'API URL is not configured. Please configure it in the API Settings tab.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				$logger->error( sprintf( erp7sync_log_text( 'Customer export: %s' ), $error_msg ), 'customer-export' );
				wp_send_json_error( array( 'message' => $error_msg ) );
			}

			// Get customers to export based on selected roles.
			$unified_settings = $this->get_unified_settings();
			$export_roles = $unified_settings['customer_export_roles'] ?? array();
			if ( ! is_array( $export_roles ) ) {
				$export_roles = array();
			}

			// If no roles selected, show error.
			if ( empty( $export_roles ) ) {
				$error_msg = __( 'No user roles selected. Please select at least one user role in Customer Export settings.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				$logger->error( sprintf( erp7sync_log_text( 'Customer export: %s' ), $error_msg ), 'customer-export' );
				wp_send_json_error( array( 'message' => $error_msg ) );
			}

			$logger->info( sprintf( erp7sync_log_text( 'Customer export: Exporting users with roles: %s' ), implode( ', ', $export_roles ) ), 'customer-export' );

			// Get users with selected roles who are not yet synced.
			$users = array();
			foreach ( $export_roles as $role ) {
				$role_users = get_users(
					array(
						'role' => sanitize_text_field( $role ),
						// Every unsynced customer, not the first 500 per role: a store
						// with 1,027 customers had 500 queued and the rest silently
						// left for a run nobody knew to start (QA BUG-12). Ids only,
						// which is all the queue needs, so a large store stays cheap.
						'number' => -1,
						'fields' => array( 'ID' ),
						// Synced markers exist in two families: '_odoo_synced'
						// (Pro/webhook paths) and '_erp7sync_synced' (Lite
						// webhook/cron paths). A customer marked by either has
						// already been exported — re-exporting would create a
						// duplicate partner in Odoo and burn a credit.
						'meta_query' => array(
							'relation' => 'AND',
							array(
								'key' => '_odoo_synced',
								'compare' => 'NOT EXISTS',
							),
							array(
								'key' => '_erp7sync_synced',
								'compare' => 'NOT EXISTS',
							),
						),
					)
				);
				$users = array_merge( $users, $role_users );
			}

			// Remove duplicates (users can have multiple roles).
			$unique_users = array();
			$user_ids_seen = array();
			foreach ( $users as $user ) {
				if ( ! in_array( $user->ID, $user_ids_seen, true ) ) {
					$unique_users[] = $user;
					$user_ids_seen[] = $user->ID;
				}
			}
			$users = $unique_users;

			if ( empty( $users ) ) {
				// Provide diagnostic information for selected roles.
				$total_by_role = array();
				$synced_by_role = array();
				foreach ( $export_roles as $role ) {
					$role_users = get_users( array( 'role' => $role ) );
					$total_by_role[ $role ] = count( $role_users );
					
					$synced_count = 0;
					foreach ( $role_users as $user ) {
						if ( 'yes' === get_user_meta( $user->ID, '_odoo_synced', true ) || 'yes' === get_user_meta( $user->ID, '_erp7sync_synced', true ) ) {
							++$synced_count;
						}
					}
					$synced_by_role[ $role ] = $synced_count;
				}

				$role_info = array();
				foreach ( $export_roles as $role ) {
					$wp_roles = wp_roles();
					$role_name = isset( $wp_roles->role_names[ $role ] ) ? translate_user_role( $wp_roles->role_names[ $role ] ) : $role;
					$role_info[] = sprintf(
						/* translators: 1: Role name, 2: Total users, 3: Synced users */
						__( '%1$s: %2$d total (%3$d synced)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						$role_name,
						$total_by_role[ $role ],
						$synced_by_role[ $role ]
					);
				}

				$logger->info(
					sprintf( erp7sync_log_text( 'Customer export: Diagnostics - %s' ), implode( ', ', $role_info ) ),
					'customer-export'
				);

				$erp7sync_ce_none_msg = sprintf(
					/* translators: %s: Role information */
					__( 'No unsynced customers found for selected roles. %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					implode( ', ', $role_info )
				);
				// Free stores: clarify why the usage banner can still show unused
				// credits — already-synced customers don't consume them.
				if ( function_exists( 'erp7sync_get_quota_remaining' ) && null !== erp7sync_get_quota_remaining( 'customers' ) ) {
					$erp7sync_ce_none_msg .= ' ' . __( 'Already-synced customers stay linked to Odoo and do not use your free monthly sync credits.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				}
				wp_send_json_error(
					array(
						'message' => $erp7sync_ce_none_msg,
					)
				);
			}

			$logger->info( sprintf( erp7sync_log_text( 'Customer export: Found %s customers to export' ), count( $users ) ), 'customer-export' );

			// Free plan: cap at the remaining customer allowance — the overflow
			// would only be rejected by the service (fail open when unknown).
			$erp7sync_cust_batch_total   = count( $users );
			$erp7sync_cust_quota_skipped = 0;
			$erp7sync_cust_quota_cap     = function_exists( 'erp7sync_get_quota_remaining' ) ? erp7sync_get_quota_remaining( 'customers' ) : null;
			if ( null !== $erp7sync_cust_quota_cap && $erp7sync_cust_batch_total > $erp7sync_cust_quota_cap ) {
				if ( 0 === $erp7sync_cust_quota_cap ) {
					wp_send_json_error(
						array(
							'message' => function_exists( 'erp7sync_service_quota_exceeded_message' )
								? wp_strip_all_tags( erp7sync_service_quota_exceeded_message( 'customers' ) )
								: __( 'Monthly free customer sync limit reached. Upgrade for unlimited sync.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
							'code'    => 'quota_exceeded',
						)
					);
				}
				$users                       = array_slice( $users, 0, $erp7sync_cust_quota_cap );
				$erp7sync_cust_quota_skipped = $erp7sync_cust_batch_total - $erp7sync_cust_quota_cap;
				$logger->warning( sprintf( erp7sync_log_text( 'Customer export capped at %1$d of %2$d customers (free plan limit; %3$d skipped).' ), count( $users ), $erp7sync_cust_batch_total, $erp7sync_cust_quota_skipped ), 'customer-export' );
			}
			update_option( 'erp7sync_customer_export_batch_total', $erp7sync_cust_batch_total );
			update_option( 'erp7sync_customer_export_quota_skipped', $erp7sync_cust_quota_skipped );

			// Enqueue customers to API queue (processed by cron; middleware may respond sync or queued + webhook).
			if ( ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
				$logger->error( erp7sync_log_text( 'Customer export: ERP7Sync_Api_Queue class not found' ), 'customer-export' );
				wp_send_json_error( array( 'message' => __( 'Queue not available', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			}

			// The run starts before its rows are written. Progress counts the rows
			// created at or after this moment, so stamping it afterwards left out
			// every row queued in an earlier second: 500 queued, 366 counted, and
			// the bar sat at 0 while those first rows were being exported (QA BUG-12).
			update_option( 'erp7sync_customer_export_started_at', current_time( 'mysql' ) );

			$api_queue    = new ERP7Sync_Api_Queue();
			$customer_ids = array();
			foreach ( $users as $user ) {
				$uid = absint( $user->ID );
				// Counted only when the queue took it: a switched-off flow takes
				// nothing, and the page used to report "Queued N" regardless.
				if ( $api_queue->enqueue( ERP7Sync_Api_Queue::TYPE_CUSTOMER_EXPORT, array( 'customer_id' => $uid ) ) ) {
					$customer_ids[] = $uid;
				}
			}

			if ( 0 === count( $customer_ids ) ) {
				$logger->warning( erp7sync_log_text( 'Customer export: No valid customer IDs found' ), 'customer-export' );
				wp_send_json_error( array( 'message' => __( 'No valid customers to export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			}

			// Update status and schedule cron worker.
			erp7sync_sync_log_reset( 'customer_export' );
			update_option( 'erp7sync_customer_export_running', true );
			update_option( 'erp7sync_customer_export_count', count( $customer_ids ) );
			update_option( 'erp7sync_customer_export_remaining', count( $customer_ids ) );

			if ( ! wp_next_scheduled( 'erp7sync_process_api_queue_all' ) ) {
				wp_schedule_single_event( time() + 5, 'erp7sync_process_api_queue_all' );
				if ( ! defined( 'DOING_CRON' ) && ! defined( 'WP_INSTALLING' ) ) {
					spawn_cron();
				}
			}

			$logger->info( sprintf( erp7sync_log_text( 'Customer export: Queued %s customers for export' ), count( $customer_ids ) ), 'customer-export' );

			$erp7sync_cust_message = $erp7sync_cust_quota_skipped > 0
				? sprintf(
					/* translators: 1: queued count, 2: total found, 3: skipped count */
					__( 'Exporting %1$d of %2$d customers — free plan limit reached, %3$d skipped. Upgrade for unlimited sync.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					count( $customer_ids ),
					$erp7sync_cust_batch_total,
					$erp7sync_cust_quota_skipped
				)
				/* translators: %d: Number of customers */
				: sprintf( __( 'Queued %d customers for export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), count( $customer_ids ) );

			wp_send_json_success(
				array(
					'message' => $erp7sync_cust_message,
					'count' => count( $customer_ids ),
					'batch_total' => $erp7sync_cust_batch_total,
					'quota_skipped' => $erp7sync_cust_quota_skipped,
				)
			);

		} catch ( Exception $e ) {
			$error_msg = $e->getMessage();
			$logger->error( sprintf( erp7sync_log_text( 'Customer export: Exception - %s | Trace: %s' ), $error_msg, $e->getTraceAsString() ), 'customer-export' );
			wp_send_json_error(
				array(
					/* translators: %s: Error message */
					'message' => sprintf( __( 'Export failed: %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $error_msg ),
					'error' => $error_msg,
				)
			);
		}
	}


	/**
	 * Register REST routes for environments where admin-ajax may be blocked (403) by the host.
	 */
	public function register_rest_routes() {
		if ( ! function_exists( 'erp7sync_is_pro_active' ) || ! erp7sync_is_pro_active() ) {
			return;
		}

		register_rest_route(
			'odoo-connector/v1',
			'/import-products',
			array(
				'methods' => 'POST',
				'permission_callback' => function () {
					return current_user_can( 'manage_options' );
				},
				'callback' => function ( WP_REST_Request $request ) {
					if ( function_exists( 'erp7sync_can_use_feature' ) && ! erp7sync_can_use_feature( 'products' ) ) {
						return new WP_REST_Response(
							array(
								'success' => false,
								'message' => function_exists( 'erp7sync_premium_subscription_message' )
									? wp_strip_all_tags( erp7sync_premium_subscription_message() )
									: __( 'Pro required', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
								'pro_required' => true,
							),
							403
						);
					}
					$logger = new ERP7Sync_Logger();
					try {
						$nonce_header = $request->get_header( 'X-WP-Nonce' );
						$nonce = ! empty( $nonce_header ) ? $nonce_header : '';
						$result = $this->start_product_import_process( $nonce );
						if ( is_wp_error( $result ) ) {
							return new WP_REST_Response(
								array(
									'success' => false,
									'message' => $result->get_error_message(),
								),
								400
							);
						}
						return rest_ensure_response( $result );
					} catch ( Exception $e ) {
						$logger->error( sprintf( erp7sync_log_text( 'Product import REST callback exception: %s' ), $e->getMessage() ), 'product-import' );
						return new WP_REST_Response(
							array(
								'success' => false,
								'message' => $e->getMessage(),
							),
							500
						);
					}
				},
			)
		);

		// Webhook routes are registered once from the main plugin file (ERP7Sync_Integration)
		// so middleware callbacks work outside admin. Do not re-register here.
	}


	/**
	 * Shared product import starter so both admin-ajax and REST call the same logic.
	 *
	 * @param string $nonce Nonce value for security verification.
	 * @return array|WP_Error Result of import process.
	 */
	public function start_product_import_process( $nonce = '' ) {
		$logger = new ERP7Sync_Logger();
		$erp7sync_marked_preparing = false;

		try {
			$logger->info( erp7sync_log_text( 'Product import: start_product_import_process invoked' ), 'product-import' );
			// Verify nonce directly in conditional statement.
			if ( empty( $nonce ) || ( ! wp_verify_nonce( $nonce, 'erp7sync_nonce' ) && ! wp_verify_nonce( $nonce, 'wp_rest' ) ) ) {
				$logger->warning( erp7sync_log_text( 'Product import: Nonce failed validation' ), 'product-import' );
				return new WP_Error( 'security_check_failed', __( 'Security check failed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			}

			if ( ! current_user_can( 'manage_options' ) ) {
				$logger->error( sprintf( erp7sync_log_text( 'Product import: Permission denied for user %s' ), get_current_user_id() ), 'product-import' );
				return new WP_Error( 'permission_denied', __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			}
			erp7sync_recheck_missing_ecommerce_module();

			// Check if import is already running - do this BEFORE fetching products to avoid duplicate work.
			$is_running = get_option( 'erp7sync_product_import_running', false );
			$queue_size       = 0;
			$processing_size  = 0;
			$awaiting_webhook = 0;
			$webhook_received = 0;
			if ( class_exists( 'ERP7Sync_Api_Queue' ) ) {
				$api_queue = new ERP7Sync_Api_Queue();
				$queue_size = $api_queue->count_pending( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT );
				$processing_size = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, ERP7Sync_Api_Queue::STATUS_PROCESSING );
				$awaiting_webhook = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, ERP7Sync_Api_Queue::STATUS_AWAITING_WEBHOOK );
				$webhook_received = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, ERP7Sync_Api_Queue::STATUS_WEBHOOK_RECEIVED );
			}

			if ( $is_running ) {
				// Trust the QUEUE, not the stale "remaining" counter: failed rows are
				// terminal and a crashed run never decrements the counter, so gating a
				// restart on it locks imports forever after any failure.
				$active_jobs = $queue_size + $processing_size + $awaiting_webhook + $webhook_received;

				// A run with active rows but no activity for 10+ minutes is dead —
				// typically awaiting_webhook rows whose webhooks will never arrive.
				$stalled = false;
				if ( $active_jobs > 0 && isset( $api_queue ) && method_exists( $api_queue, 'get_last_activity_timestamp' ) ) {
					$last_activity = (int) $api_queue->get_last_activity_timestamp( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT );
					$stalled = $last_activity > 0 && ( current_time( 'timestamp' ) - $last_activity ) > 10 * MINUTE_IN_SECONDS;
				}

				if ( $active_jobs > 0 && ! $stalled ) {
					// Import is genuinely running - return current status
					$remaining = (int) get_option( 'erp7sync_product_import_remaining', 0 );
					$logger->info( sprintf( erp7sync_log_text( 'Product import: Already running with %d pending, %d processing, %d awaiting webhook, %d webhook received' ), $queue_size, $processing_size, $awaiting_webhook, $webhook_received ), 'product-import' );

					// Ensure worker continues
					if ( ! wp_next_scheduled( 'erp7sync_process_api_queue_all' ) ) {
						wp_schedule_single_event( time() + 5, 'erp7sync_process_api_queue_all' );
					}
					if ( ! defined( 'DOING_CRON' ) && ! defined( 'WP_INSTALLING' ) ) {
						spawn_cron();
					}

					return array(
						'message' => __( 'Import is already running. Processing will continue in the background.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						'count' => (int) get_option( 'erp7sync_product_import_count', 0 ),
						'remaining' => $remaining,
						'already_running' => true,
					);
				}

				// Dead run: no active rows left (previous run failed out), or active
				// rows stalled with no progress. Reset so a fresh start is possible.
				if ( $active_jobs > 0 && isset( $api_queue ) ) {
					$purged = $api_queue->delete_pending_by_type( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT );
					$logger->warning( sprintf( erp7sync_log_text( 'Product import: stalled run detected (no queue activity for 10+ minutes); purged %d stuck row(s) and restarting.' ), (int) $purged ), 'product-import' );
				} else {
					$logger->warning( erp7sync_log_text( 'Product import: Marked as running but no jobs in queue, cleaning up' ), 'product-import' );
				}
				update_option( 'erp7sync_product_import_running', false );
				update_option( 'erp7sync_product_import_remaining', 0 );
				delete_transient( 'erp7sync_import_in_progress' );
				delete_option( 'erp7sync_product_import_batch_ids' );
			}

			// Another click is still starting a run. Reading IDs from Odoo and
			// queueing them takes a while on a large catalogue; answer with the run
			// in progress rather than starting it a second time.
			if ( erp7sync_product_import_preparing() ) {
				return array(
					'message'         => __( 'Import is being prepared. Progress will appear shortly.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'count'           => 0,
					'remaining'       => 0,
					'already_running' => true,
					'preparing'       => true,
				);
			}

			// Mark the run as starting before the slow part. The running flag is set
			// only once products are queued, and until then no other admin page could
			// see the run: the progress widget renders for runs it knows about. The
			// marker is removed however this request ends (finally, below), and
			// expires on its own if PHP dies first.
			set_transient( 'erp7sync_product_import_preparing', time(), 10 * MINUTE_IN_SECONDS );
			$erp7sync_marked_preparing = true;

			// A new run is a new answer. The realtime entry point clears the last
			// run's blocked note in erp7sync_begin_realtime_preparing(); this one
			// never did, so a store that upgraded and pressed Import Products
			// again still read "an active plan is required" under a bar that was
			// in fact moving.
			if ( function_exists( 'erp7sync_set_sync_blocked_reason' ) ) {
				erp7sync_set_sync_blocked_reason( 'product_import', '' );
			}

			$logger->info( erp7sync_log_text( 'Product import: Starting import process' ), 'product-import' );

			$api = new ERP7Sync_API();
			$product_sync = new ERP7Sync_Product_Sync();

			$conditions = array(
				array(
					'field_key' => 'sale_ok',
					'field_value' => true,
				),
				array(
					'field_key' => 'active',
					'field_value' => true,
				),
			);

			// Reads the unified settings the Product Sync form writes. This used to
			// read a standalone option that form never writes, so the exclusion was
			// built from an empty list and excluded nothing.
			$conditions = array_merge( $conditions, erp7sync_product_import_exclude_conditions() );
			$conditions = array_merge( $conditions, erp7sync_product_import_include_conditions() );

			$api_url = erp7sync_get_setting( 'api_url', '' );
			if ( empty( $api_url ) ) {
				$error_msg = __( 'API URL is not configured. Please configure it in the API Settings tab.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				$logger->error( sprintf( erp7sync_log_text( 'Product import: %s' ), $error_msg ), 'product-import' );
				return new WP_Error( 'missing_api_url', $error_msg );
			}

			$logger->info( erp7sync_log_text( 'Product import: Fetching product template IDs from Odoo API' ), 'product-import' );

			// Read the option directly: $unified_settings is not in scope here, and
			// `??` on an undefined variable would quietly settle on the default.
			$erp7sync_settings = get_option( 'erp7sync_integration_settings', array() );
			$erp7sync_page     = absint( is_array( $erp7sync_settings ) && isset( $erp7sync_settings['product_import_batch_size'] ) ? $erp7sync_settings['product_import_batch_size'] : 100 );
			$product_ids       = $api->get_product_template_ids_for_import( $conditions, $erp7sync_page );

			if ( is_wp_error( $product_ids ) ) {
				$error_msg = $product_ids->get_error_message();
				$logger->error( sprintf( erp7sync_log_text( 'Product import: API request failed - %s' ), $error_msg ), 'product-import' );
				/* translators: %s: Error message */
				return new WP_Error( 'odoo_fetch_failed', sprintf( __( 'Failed to fetch products from Odoo: %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $error_msg ) );
			}

			if ( empty( $product_ids ) || ! is_array( $product_ids ) ) {
				$logger->info( erp7sync_log_text( 'Product import: No products found in Odoo' ), 'product-import' );
				return new WP_Error( 'no_products', __( 'No products found in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			}

			// Free plan: every imported product consumes one credit — cap the
			// batch at the remaining allowance instead of enqueueing items the
			// service will reject. Fails open when quota is unknown.
			$erp7sync_import_batch_total   = count( $product_ids );
			$erp7sync_import_quota_skipped = 0;
			$erp7sync_import_quota_cap     = function_exists( 'erp7sync_get_quota_remaining' ) ? erp7sync_get_quota_remaining( 'products' ) : null;
			if ( null !== $erp7sync_import_quota_cap && $erp7sync_import_batch_total > $erp7sync_import_quota_cap ) {
				if ( 0 === $erp7sync_import_quota_cap ) {
					$logger->warning( sprintf( erp7sync_log_text( 'Product import blocked: monthly free product sync limit reached (%d products found).' ), $erp7sync_import_batch_total ), 'product-import' );
					return new WP_Error(
						'quota_exceeded',
						function_exists( 'erp7sync_service_quota_exceeded_message' )
							? wp_strip_all_tags( erp7sync_service_quota_exceeded_message( 'products' ) )
							: __( 'Monthly free product sync limit reached. Upgrade for unlimited sync.', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
					);
				}
				$product_ids                   = array_slice( $product_ids, 0, $erp7sync_import_quota_cap );
				$erp7sync_import_quota_skipped = $erp7sync_import_batch_total - $erp7sync_import_quota_cap;
				$logger->warning( sprintf( erp7sync_log_text( 'Product import capped at %1$d of %2$d products (free plan limit; %3$d skipped).' ), count( $product_ids ), $erp7sync_import_batch_total, $erp7sync_import_quota_skipped ), 'product-import' );
			}
			update_option( 'erp7sync_product_import_batch_total', $erp7sync_import_batch_total );
			update_option( 'erp7sync_product_import_quota_skipped', $erp7sync_import_quota_skipped );

			// Honour the Batch Size setting here too. It used to apply only to the
			// scheduled run, so the same setting meant "cap the run" on one trigger
			// and nothing at all on the other — an admin who set 100 could still
			// queue a 1,200-product catalogue by clicking the button.
			$erp7sync_import_unified    = get_option( 'erp7sync_integration_settings', array() );
			$erp7sync_import_batch_size = absint( is_array( $erp7sync_import_unified ) && isset( $erp7sync_import_unified['product_import_batch_size'] ) ? $erp7sync_import_unified['product_import_batch_size'] : 100 );
			if ( ! in_array( $erp7sync_import_batch_size, array( 50, 100, 150, 200, 250 ), true ) ) {
				$erp7sync_import_batch_size = 100;
			}
			// No slice. This path capped the catalogue at the batch size and kept
			// no cursor, so a store with more products than the batch imported the
			// same first N on every run and never reached the rest — the same
			// defect the scheduled run carried, and just as quiet, because those
			// first N kept succeeding. Batch size is the Odoo read page now; the
			// queue paces the work.
			$erp7sync_import_found = count( $product_ids );

			$total = count( $product_ids );
			$logger->info( sprintf( erp7sync_log_text( 'Product import: Found %d product template IDs to import (queue mode)' ), $total ), 'product-import' );

			// Name the trigger. The scheduled run says "Scheduled import"; without a
			// counterpart here, the absence of a label is the only thing telling the
			// two apart, which is easy to miss.
			if ( function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
				erp7sync_append_realtime_sync_log(
					$erp7sync_import_found > $total
						? sprintf(
							/* translators: 1: queued now, 2: found in Odoo, 3: batch size */
							__( 'Manual import — queuing %1$d of %2$d products (batch size %3$d). Run again to continue; products already imported are skipped.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
							$total,
							$erp7sync_import_found,
							$erp7sync_import_batch_size
						)
						: sprintf(
							/* translators: %d: number of products */
							__( 'Manual import — queuing %d product(s) from Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
							$total
						),
					'info',
					'products'
				);
			}

			// API queue mode (middleware may queue job_id + webhook returns final product data)
			if ( ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
				$logger->error( erp7sync_log_text( 'Product import: ERP7Sync_Api_Queue class not found' ), 'product-import' );
				return new WP_Error( 'queue_unavailable', __( 'Queue system not available', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			}

			$api_queue = new ERP7Sync_Api_Queue();
			// Drop prior run’s completed/failed rows so progress = this run only (not old 93 + new 93).
			if ( method_exists( $api_queue, 'delete_completed_and_failed_for_type' ) ) {
				$cleared = $api_queue->delete_completed_and_failed_for_type( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT );
				if ( $cleared ) {
					$logger->info( sprintf( erp7sync_log_text( 'Product import: removed %d completed/failed queue row(s) from previous run(s).' ), (int) $cleared ), 'product-import' );
				}
			}
			// One lookup for rows already queued and one insert per chunk, rather than
			// a duplicate check and an insert per product: on a large catalogue the
			// per-row version was most of the wait before the run showed progress.
			$erp7sync_payloads = array();
			foreach ( $product_ids as $template_id ) {
				$template_id = absint( $template_id );
				if ( $template_id <= 0 ) {
					$logger->warning( erp7sync_log_text( 'Product import: Skipping invalid template ID' ), 'product-import' );
					continue;
				}
				$erp7sync_payloads[] = array( 'template_id' => $template_id );
			}
			$erp7sync_queued    = $api_queue->enqueue_many( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, $erp7sync_payloads );
			$enqueued           = (int) $erp7sync_queued['inserted'];
			$skipped_duplicates = (int) $erp7sync_queued['skipped'];

			if ( $enqueued <= 0 ) {
				$active_remaining = $api_queue->count_pending( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT )
					+ $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, ERP7Sync_Api_Queue::STATUS_PROCESSING )
					+ $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, ERP7Sync_Api_Queue::STATUS_AWAITING_WEBHOOK );
				if ( $active_remaining > 0 || $skipped_duplicates > 0 ) {
					$logger->info( sprintf( erp7sync_log_text( 'Product import: skipped %d duplicate rows; existing queue continues (%d active).' ), $skipped_duplicates, $active_remaining ), 'product-import' );
					if ( ! wp_next_scheduled( 'erp7sync_process_api_queue_all' ) ) {
						wp_schedule_single_event( time() + 5, 'erp7sync_process_api_queue_all' );
					}
					if ( ! defined( 'DOING_CRON' ) && ! defined( 'WP_INSTALLING' ) ) {
						spawn_cron();
					}
					return array(
						'message'         => __( 'Import is already running. Existing queue is still processing.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						'count'           => (int) get_option( 'erp7sync_product_import_count', 0 ),
						'remaining'       => (int) get_option( 'erp7sync_product_import_remaining', 0 ),
						'already_running' => true,
					);
				}
				$logger->warning( erp7sync_log_text( 'Product import: No valid product template IDs to import' ), 'product-import' );
				return new WP_Error( 'no_valid_products', __( 'No valid products to import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			}

			// Update status for progress tracking
			update_option( 'erp7sync_product_import_running', true );
			set_transient( 'erp7sync_import_in_progress', true, 3600 ); // 1 hour for queue processing
			update_option( 'erp7sync_product_import_count', $enqueued );
			update_option( 'erp7sync_product_import_remaining', $enqueued );
			delete_option( 'erp7sync_product_import_batch_ids' );
			delete_option( 'erp7sync_product_import_stop' );

			// Schedule worker immediately to start processing
			if ( ! wp_next_scheduled( 'erp7sync_process_api_queue_all' ) ) {
				wp_schedule_single_event( time() + 5, 'erp7sync_process_api_queue_all' );
			}
			if ( ! defined( 'DOING_CRON' ) && ! defined( 'WP_INSTALLING' ) ) {
				spawn_cron();
			}

			$erp7sync_import_message = $erp7sync_import_quota_skipped > 0
				? sprintf(
					/* translators: 1: queued count, 2: total found, 3: skipped count */
					__( 'Importing %1$d of %2$d products — free plan limit reached, %3$d skipped. Upgrade for unlimited sync.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					$enqueued,
					$erp7sync_import_batch_total,
					$erp7sync_import_quota_skipped
				)
				/* translators: %d: Number of products */
				: sprintf( __( 'Queued %d products for import. Processing in background...', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $enqueued );

			return array(
				'message' => $erp7sync_import_message,
				'batch_total' => $erp7sync_import_batch_total,
				'quota_skipped' => $erp7sync_import_quota_skipped,
				'count' => $enqueued,
				'remaining' => $enqueued,
			);
		} catch ( Exception $e ) {
			$error_msg = $e->getMessage();
			$logger->error( sprintf( erp7sync_log_text( 'Product import: Exception - %s | Trace: %s' ), $error_msg, $e->getTraceAsString() ), 'product-import' );
			/* translators: %s: Error message */
			return new WP_Error( 'import_exception', sprintf( __( 'Import failed: %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $error_msg ) );
		} finally {
			// Started, refused or failed: either way it is no longer being prepared.
			if ( $erp7sync_marked_preparing ) {
				delete_transient( 'erp7sync_product_import_preparing' );
			}
		}
	}


	/**
	 * Process a single product template ID synchronously.
	 *
	 * @param int                  $template_id Product template ID.
	 * @param ERP7Sync_API          $api API instance.
	 * @param ERP7Sync_Product_Sync $product_sync Product sync instance.
	 * @param ERP7Sync_Logger       $logger Logger instance.
	 * @return bool Success status.
	 */
	public function process_single_product_template( $template_id, $api, $product_sync, $logger ) {
		try {
			$logger->info( sprintf( erp7sync_log_text( 'Product import: Fetching template %d' ), $template_id ), 'product-import' );
			$backend = $api->get_backend();
			$product_data = $backend->import_product( $template_id );

			if ( is_wp_error( $product_data ) ) {
				$error_code = $product_data->get_error_code();
				$error_message = $product_data->get_error_message();
				$logger->error(
					sprintf( erp7sync_log_text( 'Product import failed for template %d: [%s] %s' ), $template_id, $error_code, $error_message ),
					'product-import'
				);
				return false;
			}

			if ( ! isset( $product_data['success'] ) || empty( $product_data['data'] ) ) {
				$reason = 'Unknown';
				if ( isset( $product_data['message'] ) ) {
					$reason = $product_data['message'];
				} elseif ( isset( $product_data['data'] ) && empty( $product_data['data'] ) ) {
					$reason = 'Empty product data';
				} elseif ( ! isset( $product_data['success'] ) ) {
					$reason = 'Missing success flag';
				}
				$logger->error(
					sprintf( erp7sync_log_text( 'Product import response incomplete for template %d: %s' ), $template_id, $reason ),
					'product-import'
				);
				return false;
			}

			$result = $product_sync->import_from_odoo( $product_data['data'] );
			if ( is_wp_error( $result ) ) {
				$error_code = $result->get_error_code();
				$error_message = $result->get_error_message();
				$product_name = isset( $product_data['data']['name'] ) ? $product_data['data']['name'] : 'Unknown';
				$logger->error(
					sprintf( erp7sync_log_text( 'Product import could not create Woo product for template %d (%s): [%s] %s' ), $template_id, $product_name, $error_code, $error_message ),
					'product-import'
				);
				return false;
			}

			// Check if variants were created.
			$variants_count = 0;
			if ( $result && is_numeric( $result ) ) {
				$variants_count = (int) get_post_meta( $result, '_odoo_variants_created', true );
			}

			if ( $variants_count > 0 ) {
				$logger->info(
					sprintf( erp7sync_log_text( 'Product import completed for template %d -> Woo ID %d with %d variant(s)' ), $template_id, $result, $variants_count ),
					'product-import'
				);
			} else {
				$logger->info(
					sprintf( erp7sync_log_text( 'Product import completed for template %d -> Woo ID %d' ), $template_id, $result ),
					'product-import'
				);
			}

			return true;
		} catch ( Exception $e ) {
			$logger->error(
				sprintf( erp7sync_log_text( 'Product import exception for template %d: %s | Trace: %s' ), $template_id, $e->getMessage(), $e->getTraceAsString() ),
				'product-import'
			);
			return false;
		}
	}


	/**
	 * AJAX: Stop Product Import (clears queue and resets state)
	 */
	public function ajax_stop_product_import() {
		$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
		if ( empty( $nonce ) || ! wp_verify_nonce( $nonce, 'erp7sync_nonce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		erp7sync_ajax_deny_unless_feature( 'products' );

		if ( class_exists( 'ERP7Sync_Product_Import' ) ) {
			$processor = new ERP7Sync_Product_Import();
			if ( method_exists( $processor, 'cancel_process' ) ) {
				$processor->cancel_process();
			}
		}

		// API queue mode: clear pending/processing/awaiting rows and scheduled worker.
		if ( class_exists( 'ERP7Sync_Api_Queue' ) ) {
			$api_queue = new ERP7Sync_Api_Queue();
			$api_queue->delete_pending_by_type( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT );
			wp_clear_scheduled_hook( 'erp7sync_process_api_queue_all' );
		}
		// And the batches already handed to the connector.
		erp7sync_stop_connector_work( 'product_import' );

		delete_option( 'erp7sync_product_import_stop' );
		update_option( 'erp7sync_product_import_running', false );
		update_option( 'erp7sync_product_import_remaining', 0 );
		update_option( 'erp7sync_product_import_count', 0 );
		update_option( 'erp7sync_product_import_completed_at', current_time( 'mysql' ) );

		wp_send_json_success(
			array(
				'message' => __( 'Product import stopped and queue cleared.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			)
		);
	}


	/**
	 * Add log entry to real-time sync logs
	 *
	 * @param array  $logs Logs array (passed by reference).
	 * @param string $message Log message.
	 * @param string $type Log type (info, error, warning).
	 */
	public function add_realtime_log( &$logs, $message, $type = 'info' ) {
		if ( ! is_array( $logs ) ) {
			$logs = array();
		}
		$logs[] = array(
			'time' => current_time( 'mysql' ),
			'message' => $message,
			'type' => $type,
		);

		// Keep only last 200 log entries.
		if ( count( $logs ) > 200 ) {
			$logs = array_slice( $logs, -200 );
		}
	}


	/**
	 * AJAX: Real-Time Sync Products
	 */
	public function ajax_realtime_sync_products() {
		// Also registered as its own wp_ajax action, so it must verify the nonce
		// itself (re-verifying is harmless when called via the unified handler).
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			return;
		}

		erp7sync_ajax_deny_unless_feature( 'products' );

		// Refuse before asking Odoo for anything. The queue declines every
		// product while the switch is off, so the button searched Odoo, queued
		// nothing and answered "No products to sync", which read as a bug in
		// the import rather than a switch to turn on. The page says "not saved
		// yet" itself when the switch is ticked but unsaved; this answer is for
		// a page opened before the switch was saved off.
		if ( function_exists( 'erp7sync_flow_enabled' ) && ! erp7sync_flow_enabled( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT ) ) {
			wp_send_json_error(
				array(
					'message' => self::product_import_off_message(),
					'code'    => 'flow_disabled',
				)
			);
			return;
		}

		// Same guard as inventory path — otherwise a second click can double-queue and the progress bar had no "running" state.
		// Flag OR real queue contents. The running flag is a single option shared
		// by the products, inventory and export variants and has proven easy to
		// clear by accident — when that happened a second run started on top of a
		// live one and every item was queued twice, doubling the Odoo calls.
		if ( get_option( 'erp7sync_realtime_sync_running', false )
			|| erp7sync_queue_outstanding( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT ) > 0
			|| erp7sync_background_batches_pending( 'odoo_wc_realtime_sync' ) > 0
			|| '' !== erp7sync_realtime_sync_preparing() ) {
			// already_running lets the tab follow the run under way instead of showing
			// an error beside a progress area it then hides.
			wp_send_json_error(
				array(
					'message'         => erp7sync_background_batches_pending( 'odoo_wc_realtime_sync' ) > 0
						? __( 'The scheduled stock sync still has products queued in the background. Press Stop to clear them, then start again.', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
						: __( 'A product sync is already running. Wait for it to finish, or stop it first.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'already_running' => true,
					'preparing'       => '' !== erp7sync_realtime_sync_preparing(),
				)
			);
			return;
		}

		// Collecting and queueing every product takes a while before the running
		// flag is set; mark the run as starting so every admin page shows it
		// meanwhile. Removed when this request ends however it ends — the responses
		// below exit, so a finally block would never run.
		if ( function_exists( 'erp7sync_begin_realtime_preparing' ) ) {
			erp7sync_begin_realtime_preparing( 'products' );
		} else {
			set_transient( 'erp7sync_realtime_sync_preparing', 'products', 10 * MINUTE_IN_SECONDS );
		}
		register_shutdown_function(
			static function () {
				delete_transient( 'erp7sync_realtime_sync_preparing' );
			}
		);

		$logger = new ERP7Sync_Logger();
		$logger->info( erp7sync_log_text( 'Starting real-time product sync' ), 'product' );

		try {
			// Get all product templates from Odoo (NOT product.product/variants).
			$api = new ERP7Sync_API();
			// Conditions will be normalized in get_product_template_ids_for_import to ensure sale_ok and active filters.
			$conditions = array(
				array( 'sale_ok', '=', 1 ),
				// Live products only, unless the store syncs archived ones too.
				// Passed here rather than left to the normaliser: a condition
				// supplied by the caller is never overridden, so hardcoding it
				// would make the setting do nothing.
				erp7sync_product_import_active_condition(),
			);
			// The excluded categories belong here too. Without them this button
			// queued the entire Odoo catalogue however the merchant had set the
			// filter, and "Update existing products" then rewrote products they
			// had deliberately excluded.
			$conditions = array_merge( $conditions, erp7sync_product_import_exclude_conditions() );
			$conditions = array_merge( $conditions, erp7sync_product_import_include_conditions() );
			$logger->info( erp7sync_log_text( 'Fetching product template IDs from Odoo (saleable and active templates only)' ), 'product' );
			$erp7sync_page        = absint( ( get_option( 'erp7sync_integration_settings', array() )['product_import_batch_size'] ?? 100 ) );
			$product_template_ids = $api->get_product_template_ids_for_import( $conditions, $erp7sync_page );

			if ( is_wp_error( $product_template_ids ) ) {
				$logger->error( sprintf( erp7sync_log_text( 'Failed to fetch product templates for real-time sync: %s' ), $product_template_ids->get_error_message() ), 'product' );
				wp_send_json_error( array( 'message' => __( 'Failed to fetch product templates from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			}

			if ( empty( $product_template_ids ) || ! is_array( $product_template_ids ) ) {
				wp_send_json_error( array( 'message' => __( 'No product templates found in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			}

			// Free plan: cap at the remaining product allowance (fail open when unknown).
			$erp7sync_rt_batch_total = count( $product_template_ids );
			$erp7sync_rt_quota_cap   = function_exists( 'erp7sync_get_quota_remaining' ) ? erp7sync_get_quota_remaining( 'products' ) : null;
			if ( null !== $erp7sync_rt_quota_cap && $erp7sync_rt_batch_total > $erp7sync_rt_quota_cap ) {
				if ( 0 === $erp7sync_rt_quota_cap ) {
					wp_send_json_error(
						array(
							'message' => function_exists( 'erp7sync_service_quota_exceeded_message' )
								? wp_strip_all_tags( erp7sync_service_quota_exceeded_message( 'products' ) )
								: __( 'Monthly free product sync limit reached. Upgrade for unlimited sync.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
							'code'    => 'quota_exceeded',
						)
					);
				}
				$product_template_ids = array_slice( $product_template_ids, 0, $erp7sync_rt_quota_cap );
				$logger->warning( sprintf( erp7sync_log_text( 'Real-time product import capped at %1$d of %2$d products (free plan limit).' ), count( $product_template_ids ), $erp7sync_rt_batch_total ), 'product' );
			}
			update_option( 'erp7sync_product_import_batch_total', $erp7sync_rt_batch_total );
			update_option( 'erp7sync_product_import_quota_skipped', max( 0, $erp7sync_rt_batch_total - count( $product_template_ids ) ) );

			$logger->info( sprintf( erp7sync_log_text( 'Found %d product template IDs from Odoo' ), count( $product_template_ids ) ), 'product' );

			// Enqueue product imports into the API queue (same path as scheduled import).
			if ( ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
				require_once ERP7SYNC_PLUGIN_DIR . 'includes/class-odoo-wc-api-queue.php';
			}
			$queue       = new ERP7Sync_Api_Queue();
			$enqueued    = 0;

			if ( method_exists( $queue, 'delete_completed_and_failed_for_type' ) ) {
				$cleared = $queue->delete_completed_and_failed_for_type( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT );
				if ( $cleared ) {
					$logger->info( sprintf( erp7sync_log_text( 'Real-time product import: removed %d completed/failed queue row(s) so progress matches this run.' ), (int) $cleared ), 'product-import' );
				}
			}

			// Progress is scoped to rows created at or after the run's start stamp,
			// and this handler queues first and resets afterwards. Take the stamp
			// now, before the first row exists, or every row written in the
			// intervening second falls outside the run and the bar reads 0%.
			$erp7sync_run_started_at = current_time( 'mysql' );

			// One duplicate lookup and a few inserts instead of two queries per
			// product: on a large catalogue queueing was most of the wait before the
			// run showed any progress.
			$erp7sync_payloads = array();
			foreach ( $product_template_ids as $template_id ) {
				$template_id = absint( $template_id );
				if ( $template_id > 0 ) {
					$erp7sync_payloads[] = array( 'template_id' => $template_id );
				}
			}
			$erp7sync_queued = $queue->enqueue_many( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, $erp7sync_payloads );
			// A payload already queued counted before too: enqueue() answered with the existing row.
			$enqueued = (int) $erp7sync_queued['inserted'] + (int) $erp7sync_queued['skipped'];

			if ( $enqueued > 0 ) {
				// Mirror scheduled import options so progress UI works.
				update_option( 'erp7sync_product_import_running', true );
				update_option( 'erp7sync_product_import_count', $enqueued );
				update_option( 'erp7sync_product_import_remaining', $enqueued );
				// A MySQL datetime, because the progress counts compare it against
				// the queue's created_at column.
				update_option( 'erp7sync_product_import_started_at', current_time( 'mysql' ) );

				// Real-time sync UI polls erp7sync_get_realtime_sync_progress — set these or the bar hides immediately.
				$logs = array();
				/* translators: %d: number of products */
				$this->add_realtime_log( $logs, sprintf( __( 'Started product import for %d products', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $enqueued ), 'info' );
				update_option( 'erp7sync_realtime_sync_type', 'products' );
				// Wipe the previous run's progress, logs and stop flag first: they are
				// shared options, and stale ones show as a full bar with old log lines.
				if ( function_exists( 'erp7sync_reset_realtime_run' ) ) {
					erp7sync_reset_realtime_run( '', $erp7sync_run_started_at );
				}
				update_option( 'erp7sync_realtime_sync_running', true );
				update_option( 'erp7sync_realtime_sync_count', $enqueued );
				update_option( 'erp7sync_realtime_sync_remaining', $enqueued );
				update_option( 'erp7sync_realtime_sync_processed', 0 );
				update_option( 'erp7sync_realtime_sync_failed', 0 );
				update_option( 'erp7sync_realtime_sync_summary', array() );
				update_option( 'erp7sync_realtime_sync_logs', $logs );

				// Ensure the product import queue worker is scheduled soon.
				if ( ! wp_next_scheduled( 'erp7sync_process_api_queue_all' ) ) {
					wp_schedule_single_event( time() + 5, 'erp7sync_process_api_queue_all' );
				}
				if ( ! defined( 'DOING_CRON' ) && ! defined( 'WP_INSTALLING' ) ) {
					spawn_cron();
				}

				$logger->info( sprintf( erp7sync_log_text( 'Queued %d products for API queue import' ), $enqueued ), 'product-import' );

				wp_send_json_success(
					array(
						/* translators: %d: number of products */
						'message' => sprintf( __( 'Started product import for %d products', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $enqueued ),
						'total'   => $enqueued,
					)
				);
			} else {
				wp_send_json_error( array( 'message' => __( 'No products to sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			}
		} catch ( Exception $e ) {
			$logger->error( sprintf( erp7sync_log_text( 'Exception in real-time product sync: %s' ), $e->getMessage() ), 'product' );
			/* translators: %s: error message */
			wp_send_json_error( array( 'message' => sprintf( __( 'Error: %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $e->getMessage() ) ) );
		}
	}


	/**
	 * AJAX: Import images only for WooCommerce products already linked to Odoo.
	 *
	 * Queues product_import_extras without re-importing product bodies.
	 */
	/**
	 * Import Odoo credit notes as WooCommerce refunds, now.
	 *
	 * The import itself has existed and worked for some time, but only on a
	 * cron, behind two settings, with no button and no "last run" anywhere. A
	 * tester posts a credit note in Odoo, waits, sees nothing and reports the
	 * feature broken — correctly, from where they are sitting: on a staging
	 * site WP-Cron often does not fire at all, so it genuinely never ran.
	 *
	 * This runs it on demand and reports the counts it already returns, so
	 * "nothing happened" can be told apart from "it never ran".
	 *
	 * @return void
	 */
	public function ajax_import_refunds_now() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		if ( ! function_exists( 'erp7sync_import_odoo_credit_notes' ) ) {
			wp_send_json_error( array( 'message' => __( 'Refund import is not available in this build.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		// Say which switch is off rather than returning "0 imported", which
		// reads as "Odoo has nothing" and sends people looking in Odoo.
		if ( 'yes' !== erp7sync_get_setting( 'order_odoo_to_wc_enabled', 'no' ) ) {
			wp_send_json_error( array( 'message' => __( 'Order import (Odoo → WooCommerce) is off, and refunds travel with it. Turn it on first.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
		if ( ! get_option( 'erp7sync_import_refunds', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Importing refunds is switched off. Turn on “Import refunds” under Import orders on this tab, then try again.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		// force = true: a manual run should look at credit notes the scheduled
		// run has already seen, which is the whole point of pressing a button.
		$result = erp7sync_import_odoo_credit_notes( 25, true );
		update_option( 'erp7sync_import_refunds_last_run', time(), false );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success(
			array(
				'message' => isset( $result['message'] ) ? $result['message'] : __( 'Refund import finished.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				'counts'  => $result,
			)
		);
	}

	/**
	 * Queue a customer import now, rather than waiting for the schedule.
	 *
	 * The flow has run on a daily cron since August with no way to start it and
	 * nothing on screen to say it had. On a staging site WP-Cron often does not
	 * fire at all, so "it is enabled" and "it has ever run" were different
	 * facts with no way to tell them apart.
	 *
	 * @return void
	 */
	public function ajax_import_customers_now() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		// Say which switch is off rather than returning "0 imported", which
		// reads as "Odoo has nothing" and sends the merchant looking in Odoo.
		if ( function_exists( 'erp7sync_flow_enabled' ) && ! erp7sync_flow_enabled( ERP7Sync_Api_Queue::TYPE_CUSTOMER_IMPORT ) ) {
			wp_send_json_error( array( 'message' => __( 'Customer import is switched off in the saved settings. If the switch above looks on, the change has not been saved yet — press Save changes, then try again.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
		if ( get_option( 'erp7sync_customer_import_running', false ) ) {
			wp_send_json_error( array( 'message' => __( 'A customer import is already running.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
		if ( ! class_exists( 'ERP7Sync_Pro_Cron' ) ) {
			wp_send_json_error( array( 'message' => __( 'Customer import is not available in this build.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		$erp7sync_cron = new ERP7Sync_Pro_Cron();
		$erp7sync_cron->import_customers();

		// import_customers() sets these when it has queued something. Reading
		// them back is how this reports a real number rather than "started".
		$erp7sync_queued = (int) get_option( 'erp7sync_customer_import_remaining', 0 );
		$erp7sync_busy   = (bool) get_option( 'erp7sync_customer_import_running', false );

		if ( ! $erp7sync_busy || $erp7sync_queued < 1 ) {
			// Tell apart "Odoo has none" from "this store has already had them
			// all". Both queue nothing; only one of them is a problem.
			$erp7sync_cursor = (int) get_option( 'erp7sync_customer_import_cursor', 0 );
			wp_send_json_success(
				array(
					'message' => $erp7sync_cursor > 0
						? __( 'Nothing new to import: every Odoo customer contact has already been queued.', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
						: __( 'Nothing to import: Odoo returned no customer contacts with an email address.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'queued'  => 0,
				)
			);
		}

		// A run takes everything it can see, so this is normally the whole set.
		// The exception is a database large enough to exhaust the run's time
		// budget, and then it says so rather than looking finished.
		$erp7sync_more = (bool) get_option( 'erp7sync_customer_import_more', 0 );
		/* translators: %d: number of Odoo contacts queued */
		$erp7sync_msg = sprintf( _n( '%d contact queued. It is being imported in the background.', '%d contacts queued. They are being imported in the background.', $erp7sync_queued, 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $erp7sync_queued );
		if ( $erp7sync_more ) {
			$erp7sync_msg .= ' ' . __( 'That is as many as one run can take; press this again when it finishes, or leave the schedule to collect the rest.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		}

		wp_send_json_success(
			array(
				'message' => $erp7sync_msg,
				'queued'  => $erp7sync_queued,
				'more'    => $erp7sync_more,
			)
		);
	}

	public function ajax_import_images() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			return;
		}

		erp7sync_ajax_deny_unless_feature( 'products' );

		if ( class_exists( 'ERP7Sync_Connection_Validator' ) && ! ERP7Sync_Connection_Validator::run_connection_test_and_update_cache() ) {
			wp_send_json_error( array( 'message' => __( 'Connection to Odoo failed. Please check settings and try Test Connection.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		$include_images = 'yes' === erp7sync_get_setting( 'product_import_include_images', 'yes' );
		$include_gallery = 'yes' === erp7sync_get_setting( 'product_import_ecommerce_gallery', 'no' );
		if ( ! $include_images && ! $include_gallery ) {
			wp_send_json_error( array( 'message' => __( 'Turn on Include Images or eCommerce Media on the Media tab, then save, before importing images.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		if ( get_option( 'erp7sync_realtime_sync_running', false )
			|| erp7sync_queue_outstanding( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT ) > 0
			|| erp7sync_queue_outstanding( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT_EXTRAS ) > 0
			|| erp7sync_background_batches_pending( 'odoo_wc_realtime_sync' ) > 0
			|| ( function_exists( 'erp7sync_product_flow_busy' ) && '' !== erp7sync_product_flow_busy( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT_EXTRAS ) )
			|| '' !== erp7sync_realtime_sync_preparing() ) {
			wp_send_json_error(
				array(
					'message'         => __( 'A product sync is already running. Wait for it to finish, or stop it first.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'already_running' => true,
					'preparing'       => '' !== erp7sync_realtime_sync_preparing(),
				)
			);
			return;
		}

		if ( function_exists( 'erp7sync_begin_realtime_preparing' ) ) {
			erp7sync_begin_realtime_preparing( 'media' );
		} else {
			set_transient( 'erp7sync_realtime_sync_preparing', 'media', 10 * MINUTE_IN_SECONDS );
		}
		register_shutdown_function(
			static function () {
				delete_transient( 'erp7sync_realtime_sync_preparing' );
			}
		);

		$logger = new ERP7Sync_Logger();
		$logger->info( erp7sync_log_text( 'Starting images-only import' ), 'product' );

		try {
			if ( ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
				require_once ERP7SYNC_PLUGIN_DIR . 'includes/class-odoo-wc-api-queue.php';
			}
			$queue = new ERP7Sync_Api_Queue();
			if ( method_exists( $queue, 'delete_completed_and_failed_for_type' ) ) {
				$queue->delete_completed_and_failed_for_type( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT_EXTRAS );
			}

			// Products that still need an image, unless a full sweep is asked for.
			// A re-read of every image is occasionally right — an image changed in
			// Odoo on a product that already has one — but it is the exception, and
			// making it the default meant a 20,000-product catalogue queued 20,000
			// jobs to discover that almost none of them had anything to fetch.
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked at the top of this handler.
			$erp7sync_all_images = isset( $_POST['all_images'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['all_images'] ) );
			$payloads = function_exists( 'erp7sync_linked_products_for_image_import' )
				? erp7sync_linked_products_for_image_import( ! $erp7sync_all_images )
				: array();
			if ( empty( $payloads ) && ! $erp7sync_all_images ) {
				// The message names the way forward, because this is precisely
				// the moment someone is looking for it: an image replaced in
				// Odoo lands here, and "nothing to import" alone reads as the
				// button being broken.
				wp_send_json_error(
					array(
						'message' => __( 'Every linked product already has its image. Nothing to import — tick “Re-check every product” to look for images replaced in Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					)
				);
			}
			if ( empty( $payloads ) ) {
				wp_send_json_error( array( 'message' => __( 'No WooCommerce products linked to Odoo were found. Import products first, then import images.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			}

			// Of those, the ones Odoo has a picture for. Ten products of which
			// four have images should queue four jobs, not ten: the other six are
			// settled by the dispatcher without downloading anything, but they
			// still cost a queue row and a slot apiece on every single run.
			//
			// If Odoo cannot answer, queue them all as before. A failed lookup
			// must not quietly turn "import images" into "import nothing".
			$erp7sync_skipped_no_image = 0;
			$erp7sync_api              = function_exists( 'erp7sync_make_api_json2' ) ? erp7sync_make_api_json2() : null;
			if ( $erp7sync_api && is_callable( array( $erp7sync_api, 'templates_with_images' ) ) ) {
				$erp7sync_with = $erp7sync_api->templates_with_images( wp_list_pluck( $payloads, 'template_id' ) );
				if ( is_wp_error( $erp7sync_with ) ) {
					$logger->warning(
						sprintf( erp7sync_log_text( 'Images-only import: could not ask Odoo which products have images, queueing all linked products — %s' ), $erp7sync_with->get_error_message() ),
						'product-import'
					);
				} else {
					$erp7sync_have  = array_flip( array_map( 'absint', $erp7sync_with ) );
					$erp7sync_total = count( $payloads );
					$payloads       = array_values(
						array_filter(
							$payloads,
							static function ( $erp7sync_payload ) use ( $erp7sync_have ) {
								return isset( $erp7sync_have[ absint( $erp7sync_payload['template_id'] ) ] );
							}
						)
					);
					$erp7sync_skipped_no_image = $erp7sync_total - count( $payloads );
					$logger->info(
						sprintf( erp7sync_log_text( 'Images-only import: %1$d of %2$d linked products have an image in Odoo.' ), count( $payloads ), $erp7sync_total ),
						'product-import'
					);
				}
			}

			if ( empty( $payloads ) ) {
				wp_send_json_error( array( 'message' => __( 'None of the products waiting for an image have one in Odoo. Nothing to import.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			}

			update_option( 'erp7sync_image_import_run', 1, false );

			$erp7sync_run_started_at = current_time( 'mysql' );
			// Both progress readers: the realtime bar (set below) and the global
			// sync widget, which counts this flow's own rows since its start.
			update_option( 'erp7sync_product_import_extras_started_at', $erp7sync_run_started_at, false );
			$queued                  = $queue->enqueue_many( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT_EXTRAS, $payloads );
			$enqueued                = (int) $queued['inserted'] + (int) $queued['skipped'];

			if ( $enqueued < 1 ) {
				delete_option( 'erp7sync_image_import_run' );
				wp_send_json_error( array( 'message' => __( 'No products to import images for', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			}

			$logs = array();
			/* translators: %d: number of products */
			$this->add_realtime_log( $logs, sprintf( __( 'Started image import for %d products', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $enqueued ), 'info' );
			if ( $erp7sync_skipped_no_image > 0 ) {
				// Say it, or "4 products" against a catalogue of 10 reads as a bug.
				$this->add_realtime_log(
					$logs,
					sprintf(
						/* translators: %d: number of products with no image in Odoo */
						_n( '%d product has no image in Odoo and was skipped', '%d products have no image in Odoo and were skipped', $erp7sync_skipped_no_image, 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						$erp7sync_skipped_no_image
					),
					'info'
				);
			}
			if ( function_exists( 'erp7sync_reset_realtime_run' ) ) {
				erp7sync_reset_realtime_run( 'media', $erp7sync_run_started_at );
			} else {
				update_option( 'erp7sync_realtime_sync_type', 'media' );
			}
			update_option( 'erp7sync_realtime_sync_running', true );
			update_option( 'erp7sync_realtime_sync_count', $enqueued );
			update_option( 'erp7sync_realtime_sync_remaining', $enqueued );
			update_option( 'erp7sync_realtime_sync_processed', 0 );
			update_option( 'erp7sync_realtime_sync_failed', 0 );
			update_option( 'erp7sync_realtime_sync_summary', array() );
			update_option( 'erp7sync_realtime_sync_logs', $logs );

			if ( ! wp_next_scheduled( 'erp7sync_process_api_queue_all' ) ) {
				wp_schedule_single_event( time() + 5, 'erp7sync_process_api_queue_all' );
			}
			if ( ! defined( 'DOING_CRON' ) && ! defined( 'WP_INSTALLING' ) ) {
				spawn_cron();
			}

			$logger->info( sprintf( erp7sync_log_text( 'Queued %d products for images-only import' ), $enqueued ), 'product-import' );

			wp_send_json_success(
				array(
					'message'          => $erp7sync_skipped_no_image > 0
						? sprintf(
							/* translators: 1: products being imported, 2: products with no image in Odoo */
							__( 'Started image import for %1$d products. %2$d have no image in Odoo and were skipped.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
							$enqueued,
							$erp7sync_skipped_no_image
						)
						/* translators: %d: number of products */
						: sprintf( __( 'Started image import for %d products', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $enqueued ),
					'total'            => $enqueued,
					'skipped_no_image' => $erp7sync_skipped_no_image,
				)
			);
		} catch ( Exception $e ) {
			delete_option( 'erp7sync_image_import_run' );
			$logger->error( sprintf( erp7sync_log_text( 'Exception in image import: %s' ), $e->getMessage() ), 'product' );
			/* translators: %s: error message */
			wp_send_json_error( array( 'message' => sprintf( __( 'Error: %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $e->getMessage() ) ) );
		}
	}


	/**
	 * AJAX: Real-Time Sync Products or Inventory (Unified Handler)
	 */
	public function ajax_realtime_sync_products_inventory() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		erp7sync_ajax_deny_unless_feature( 'products' );

		// Run connection test on import (updates cache; only explicit actions run the test).
		if ( class_exists( 'ERP7Sync_Connection_Validator' ) && ! ERP7Sync_Connection_Validator::run_connection_test_and_update_cache() ) {
			wp_send_json_error( array( 'message' => __( 'Connection to Odoo failed. Please check settings and try Test Connection.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		// Get sync type from request
		$type = isset( $_POST['type'] ) ? sanitize_text_field( wp_unslash( $_POST['type'] ) ) : 'products';

		// Route to appropriate handler
		if ( 'inventory' === $type ) {
			$this->ajax_realtime_sync_inventory();
		} elseif ( 'media' === $type ) {
			$this->ajax_import_images();
		} else {
			$this->ajax_realtime_sync_products();
		}
	}


	/**
	 * AJAX: Real-Time Sync Inventory
	 */
	/**
	 * The one button: ask the connector to set this store's Odoo up, or undo it.
	 *
	 * Everything that has to happen in Odoo happens on the connector's side,
	 * because that is where the store's Odoo credentials live. All this does is
	 * ask, record the answer, and say what the merchant should see.
	 *
	 * Whether the store may turn it ON is the connector's decision, not a second
	 * opinion formed here: it owns the subscription state, and two checks that
	 * can disagree are worse than one. Turning it OFF is never refused — a
	 * merchant must always be able to stop their own Odoo.
	 *
	 * @return void
	 */
	/**
	 * Tell the connector the store's inventory scope changed.
	 *
	 * The connector decides per event whether the quantity Odoo sent is the
	 * whole figure for a product, and that answer depends on two of the
	 * settings on this tab: which warehouses the store syncs, and whether it
	 * syncs on-hand or available. Those were sent once, when the merchant
	 * pressed the button, and never again — so a store that later added a
	 * warehouse, or switched to on-hand, kept being pushed a figure worked out
	 * under the old answer. Nothing in the UI showed it.
	 *
	 * Sent only when one of the two actually changed, and only while real-time
	 * is on, so an ordinary save of this tab still costs no outside call.
	 *
	 * @param array $settings The settings just saved.
	 * @return void
	 */
	private function push_realtime_stock_scope( $settings ) {
		if ( 'yes' !== ( $settings['realtime_stock_enabled'] ?? 'no' ) ) {
			return;
		}
		if ( ! function_exists( 'erp7sync_connector_request' ) ) {
			return;
		}

		$erp7sync_warehouses = $settings['inventory_sync_warehouses'] ?? array();
		if ( ! is_array( $erp7sync_warehouses ) ) {
			$erp7sync_warehouses = explode( ',', (string) $erp7sync_warehouses );
		}
		$erp7sync_warehouses = array_values( array_filter( array_map( 'absint', $erp7sync_warehouses ) ) );
		sort( $erp7sync_warehouses );

		$erp7sync_scope = array(
			'quantity_type' => (string) ( $settings['inventory_sync_quantity_type'] ?? 'available' ),
			'warehouses'    => $erp7sync_warehouses,
		);

		// What the connector was last told. Compared rather than sent blindly,
		// because this runs on every save of the tab.
		$erp7sync_sent = get_option( 'erp7sync_realtime_stock_scope_sent', null );
		if ( is_array( $erp7sync_sent ) && $erp7sync_sent === $erp7sync_scope ) {
			return;
		}

		$erp7sync_result = erp7sync_connector_request(
			'POST',
			'inventory/realtime-stock',
			array_merge( $erp7sync_scope, array( 'enabled' => true, 'scope_only' => true ) ),
			15
		);

		if ( is_wp_error( $erp7sync_result ) ) {
			return;
		}
		$erp7sync_code = isset( $erp7sync_result['code'] ) ? (int) $erp7sync_result['code'] : 0;
		if ( $erp7sync_code < 200 || $erp7sync_code >= 300 ) {
			return;
		}

		// Recorded only after the connector confirmed it, so a failed call is
		// retried on the next save rather than assumed to have landed.
		update_option( 'erp7sync_realtime_stock_scope_sent', $erp7sync_scope, false );
	}

	public function ajax_toggle_realtime_stock() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			return;
		}

		$erp7sync_enable = isset( $_POST['enabled'] )
			&& '1' === sanitize_text_field( wp_unslash( $_POST['enabled'] ) );

		if ( ! function_exists( 'erp7sync_connector_request' ) ) {
			wp_send_json_error( array( 'message' => __( 'This store is not connected to the OdooConnector service.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			return;
		}

		// The connector decides later whether an event's figure can be trusted or
		// has to be read back from Odoo, and that depends on these two choices.
		// Sent on every toggle so its copy is never behind the store's.
		$erp7sync_warehouses = erp7sync_get_setting( 'inventory_sync_warehouses', array() );
		if ( ! is_array( $erp7sync_warehouses ) ) {
			$erp7sync_warehouses = array_filter( array_map( 'absint', explode( ',', (string) $erp7sync_warehouses ) ) );
		}
		$erp7sync_warehouses = array_values( array_filter( array_map( 'absint', $erp7sync_warehouses ) ) );

		// Turning it on writes an automation rule and a server action into the
		// merchant's own Odoo. That is a change to somebody else's production
		// system, so the first press only asks what would happen; the merchant
		// sees the answer and presses again to agree. Switching off is never
		// made to confirm — it removes a rule rather than writing one, and
		// nobody should have to agree their way out of a feature.
		$erp7sync_confirmed = isset( $_POST['confirm'] )
			&& '1' === sanitize_text_field( wp_unslash( $_POST['confirm'] ) );
		$erp7sync_check_only = $erp7sync_enable && ! $erp7sync_confirmed;

		$erp7sync_body = array(
			'enabled'       => $erp7sync_enable,
			'quantity_type' => (string) erp7sync_get_setting( 'inventory_sync_quantity_type', 'available' ),
			'warehouses'    => $erp7sync_warehouses,
		);
		if ( $erp7sync_check_only ) {
			$erp7sync_body['check_only'] = true;
		}

		$erp7sync_result = erp7sync_connector_request(
			'POST',
			'inventory/realtime-stock',
			$erp7sync_body,
			30
		);

		if ( is_wp_error( $erp7sync_result ) ) {
			wp_send_json_error( array( 'message' => $erp7sync_result->get_error_message() ) );
			return;
		}

		$erp7sync_code = isset( $erp7sync_result['code'] ) ? (int) $erp7sync_result['code'] : 0;
		if ( $erp7sync_code < 200 || $erp7sync_code >= 300 ) {
			// The connector sends its reason at the top level of the body, which
			// arrives as 'reason'. 'data' is read as well because that is where
			// this looked before, and a connector that nests it there has to go
			// on working. Without the first of the two every refusal - a missing
			// Automation Rules app, an Odoo too old, an Odoo user without
			// Inventory access - reached the merchant as one unhelpful sentence.
			$erp7sync_reason = '';
			if ( isset( $erp7sync_result['reason'] ) && '' !== (string) $erp7sync_result['reason'] ) {
				$erp7sync_reason = (string) $erp7sync_result['reason'];
			} elseif ( isset( $erp7sync_result['data']['code'] ) ) {
				$erp7sync_reason = (string) $erp7sync_result['data']['code'];
			}

			// The detail is the connector's own words about this one failure -
			// the fields it was refused, what Odoo said when it rejected the
			// rule. It is logged rather than shown: it names Odoo internals.
			$erp7sync_detail = isset( $erp7sync_result['detail'] ) ? trim( (string) $erp7sync_result['detail'] ) : '';
			if ( '' !== $erp7sync_reason && class_exists( 'ERP7Sync_Logger' ) ) {
				$erp7sync_logger = new ERP7Sync_Logger();
				$erp7sync_logger->warning(
					sprintf(
						erp7sync_log_text( 'Real-time stock setup refused by Odoo: %1$s%2$s' ),
						$erp7sync_reason,
						'' !== $erp7sync_detail ? ' (' . $erp7sync_detail . ')' : ''
					),
					'inventory'
				);
			}

			// Real-time stock is released store by store: a store whose Odoo
			// passes every check but has not been allowed yet has its request
			// recorded by the service, and that answer arrives here. It is kept
			// so the next page load still says a request is waiting instead of
			// offering the button as though nothing had happened.
			//
			// The refusal's own words arrive in 'detail'. They were written for
			// the merchant, so unlike every other detail — which names Odoo
			// internals and is only logged — this one is shown.
			if ( 'operator_approval_required' === $erp7sync_reason ) {
				erp7sync_set_realtime_stock_access( 'pending' );
			} elseif ( 'operator_refused' === $erp7sync_reason ) {
				erp7sync_set_realtime_stock_access( 'refused', $erp7sync_detail );
			}

			$erp7sync_gate_text = ( 'operator_approval_required' === $erp7sync_reason || 'operator_refused' === $erp7sync_reason )
				? erp7sync_realtime_stock_access_notice()
				: '';

			wp_send_json_error(
				array(
					'message' => '' !== $erp7sync_gate_text
						? $erp7sync_gate_text
						: erp7sync_realtime_stock_reason_text(
							$erp7sync_reason,
							isset( $erp7sync_result['message'] ) ? (string) $erp7sync_result['message'] : ''
						),
					'code'    => $erp7sync_reason,
				)
			);
			return;
		}

		// The check came back and a rule still has to be made. Nothing has been
		// written to Odoo and nothing is switched on here either: the merchant
		// is told what would be added and asked to agree. An older connector
		// does not know how to be asked and will have created the rule already,
		// in which case it reports the feature on and this never runs.
		$erp7sync_data = isset( $erp7sync_result['data'] ) && is_array( $erp7sync_result['data'] )
			? $erp7sync_result['data']
			: array();
		if ( $erp7sync_check_only && ! empty( $erp7sync_data['would_create'] ) ) {
			// This store is allowed: the service only offers the rule to a store
			// it has approved, or to one it never gated. Anything remembered
			// from an earlier request is stale now, and leaving a "waiting for
			// approval" line under a button that is asking to go ahead would be
			// the most confusing pair of sentences on the screen.
			erp7sync_set_realtime_stock_access( '' );
			wp_send_json_success(
				array(
					'enabled'      => false,
					'would_create' => true,
					'message'      => __( 'Your Odoo is ready. To finish, the plugin has to add one automation rule and one server action to it, which is what lets Odoo tell this store when a quantity changes. Nothing has been added yet.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				)
			);
			return;
		}

		// Nothing was refused, so whatever this store was once waiting for has
		// been settled — by an approval, or by a connector that does not gate
		// the feature at all.
		erp7sync_set_realtime_stock_access( '' );

		// Only now is the local switch moved, so the page can never claim the
		// feature is on while the store's Odoo knows nothing about it.
		$erp7sync_settings                             = $this->get_unified_settings();
		$erp7sync_settings['realtime_stock_enabled']   = $erp7sync_enable ? 'yes' : 'no';
		$this->save_unified_settings( $erp7sync_settings );

		$erp7sync_notice = '';
		if ( $erp7sync_enable && '' !== erp7sync_stock_push_refusal() ) {
			// The rule is live in Odoo but this store would discard what it sends,
			// because stock from Odoo is switched off above. Better said now than
			// discovered as "real-time is on and nothing happens".
			$erp7sync_notice = __( 'Turn on Enable Inventory Sync and Enable Stock Sync as well, or pushed quantities will be ignored.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		}

		wp_send_json_success(
			array(
				'enabled' => $erp7sync_enable,
				'notice'  => $erp7sync_notice,
				'message' => $erp7sync_enable
					? __( 'Odoo will now send stock changes as they happen.', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
					: __( 'Real-time stock is off. Stock is read on the schedule again.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			)
		);
	}

	/**
	 * The Real-Time Product Sync button.
	 *
	 * The same check-then-confirm as real-time stock: switching on writes
	 * automation rules into the merchant's own Odoo, so the first press only
	 * asks the connector what would happen, and the merchant presses again to
	 * agree. The local switch moves only once the connector has answered 200,
	 * so the page never says the feature is on while Odoo knows nothing of it.
	 * Switching off is never made to confirm and never gated by the plan.
	 */
	public function ajax_toggle_realtime_products() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			return;
		}

		$erp7sync_enable = isset( $_POST['enabled'] )
			&& '1' === sanitize_text_field( wp_unslash( $_POST['enabled'] ) );

		if ( ! function_exists( 'erp7sync_connector_request' ) ) {
			wp_send_json_error( array( 'message' => __( 'This store is not connected to the OdooConnector service.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			return;
		}

		$erp7sync_confirmed  = isset( $_POST['confirm'] )
			&& '1' === sanitize_text_field( wp_unslash( $_POST['confirm'] ) );
		$erp7sync_check_only = $erp7sync_enable && ! $erp7sync_confirmed;

		$erp7sync_body = array( 'enabled' => $erp7sync_enable );
		if ( $erp7sync_check_only ) {
			$erp7sync_body['check_only'] = true;
		}

		$erp7sync_result = erp7sync_connector_request( 'POST', 'products/realtime', $erp7sync_body, 30 );

		// Whatever came back, the status the screen shows may have changed with
		// it: an add-on found missing, rules created or removed.
		delete_transient( 'erp7sync_realtime_products_status' );

		if ( is_wp_error( $erp7sync_result ) ) {
			wp_send_json_error( array( 'message' => $erp7sync_result->get_error_message() ) );
			return;
		}

		$erp7sync_code = isset( $erp7sync_result['code'] ) ? (int) $erp7sync_result['code'] : 0;
		if ( $erp7sync_code < 200 || $erp7sync_code >= 300 ) {
			// The connector's reason arrives as 'reason'. A refusal without
			// one (Odoo unreachable while switching off, the plan unreadable)
			// carries its own sentence, which is shown as it is. Nothing is
			// saved: on a failed switch-off the rules are still in Odoo, so the
			// switch stays on and the merchant can try again.
			$erp7sync_reason = isset( $erp7sync_result['reason'] ) ? (string) $erp7sync_result['reason'] : '';
			$erp7sync_detail = isset( $erp7sync_result['detail'] ) ? trim( (string) $erp7sync_result['detail'] ) : '';
			if ( '' !== $erp7sync_reason && class_exists( 'ERP7Sync_Logger' ) ) {
				// The detail names Odoo internals, so it is logged, not shown.
				$erp7sync_logger = new ERP7Sync_Logger();
				$erp7sync_logger->warning(
					sprintf(
						erp7sync_log_text( 'Real-Time Product Sync refused: %1$s%2$s' ),
						$erp7sync_reason,
						'' !== $erp7sync_detail ? ' (' . $erp7sync_detail . ')' : ''
					),
					'product'
				);
			}
			// The plan or the add-on is missing: the screen locks the button,
			// says what to purchase, and shows the way to the Plans tab.
			$erp7sync_locked = in_array( $erp7sync_reason, array( 'subscription_required', 'addon_required' ), true );
			wp_send_json_error(
				array(
					'message' => $erp7sync_locked
						? erp7sync_realtime_products_offer_text( $erp7sync_reason )
						: erp7sync_realtime_products_reason_text(
							$erp7sync_reason,
							isset( $erp7sync_result['message'] ) ? (string) $erp7sync_result['message'] : ''
						),
					'code'    => $erp7sync_reason,
					'locked'  => $erp7sync_locked,
				)
			);
			return;
		}

		$erp7sync_data = isset( $erp7sync_result['data'] ) && is_array( $erp7sync_result['data'] )
			? $erp7sync_result['data']
			: array();

		// Odoo is ready and the rules still have to be made. Nothing has been
		// written to Odoo and nothing is switched on here: the merchant is told
		// what would be added and asked to agree. A newer connector also adds a
		// rule for attribute value extra prices where this Odoo allows it, and
		// a store switched on before that is asked again for that rule alone,
		// so the text names the rules without counting them.
		if ( $erp7sync_check_only && ! empty( $erp7sync_data['would_create'] ) ) {
			wp_send_json_success(
				array(
					'enabled'      => false,
					'would_create' => true,
					'message'      => __( 'Your Odoo is ready. To finish, the plugin has to add automation rules to it: one for products, one for their variants and, where your Odoo allows it, one for the extra price of an attribute value (such as a larger size), each with the webhook action that tells this store when a product changes. Nothing has been added yet.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				)
			);
			return;
		}

		// A check that found the rules already in place switches the feature on
		// at the connector without anything to agree to, so the answer's own
		// 'enabled' is what is recorded, not what was asked for.
		$erp7sync_now_on = $erp7sync_enable
			? ( ! array_key_exists( 'enabled', $erp7sync_data ) || ! empty( $erp7sync_data['enabled'] ) )
			: false;

		$erp7sync_settings                              = $this->get_unified_settings();
		$erp7sync_settings['realtime_products_enabled'] = $erp7sync_now_on ? 'yes' : 'no';
		$this->save_unified_settings( $erp7sync_settings );

		wp_send_json_success(
			array(
				'enabled' => $erp7sync_now_on,
				'message' => $erp7sync_now_on
					? __( 'Odoo will now send product changes as they happen.', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
					: __( 'Real-Time Product Sync is off. Products are updated by the scheduled import again.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			)
		);
	}

	public function ajax_realtime_sync_inventory() {
		// Also registered as its own wp_ajax action, so it must verify the nonce
		// itself (re-verifying is harmless when called via the unified handler).
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			return;
		}

		erp7sync_ajax_deny_unless_feature( 'inventory' );

		// Flag OR real queue contents. The running flag is a single option shared
		// by the products, inventory and export variants and has proven easy to
		// clear by accident — when that happened a second run started on top of a
		// live one and every item was queued twice, doubling the Odoo calls.
		if ( get_option( 'erp7sync_realtime_sync_running', false )
			|| erp7sync_queue_outstanding( ERP7Sync_Api_Queue::TYPE_INVENTORY_SYNC ) > 0
			|| erp7sync_background_batches_pending( 'odoo_wc_realtime_sync' ) > 0
			|| '' !== erp7sync_realtime_sync_preparing() ) {
			// already_running lets the tab follow the run under way instead of showing
			// an error beside a progress area it then hides.
			wp_send_json_error(
				array(
					'message'         => erp7sync_background_batches_pending( 'odoo_wc_realtime_sync' ) > 0
						? __( 'The scheduled stock sync still has products queued in the background. Press Stop to clear them, then start again.', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
						: __( 'An inventory sync is already running. Wait for it to finish, or stop it first.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'already_running' => true,
					'preparing'       => '' !== erp7sync_realtime_sync_preparing(),
				)
			);
			return;
		}

		// Collecting and queueing every product takes a while before the running
		// flag is set; mark the run as starting so every admin page shows it
		// meanwhile. Removed when this request ends however it ends — the responses
		// below exit, so a finally block would never run.
		if ( function_exists( 'erp7sync_begin_realtime_preparing' ) ) {
			erp7sync_begin_realtime_preparing( 'inventory' );
		} else {
			set_transient( 'erp7sync_realtime_sync_preparing', 'inventory', 10 * MINUTE_IN_SECONDS );
		}
		register_shutdown_function(
			static function () {
				delete_transient( 'erp7sync_realtime_sync_preparing' );
			}
		);

		$logger = new ERP7Sync_Logger();
		$logger->info( erp7sync_log_text( 'Starting real-time inventory sync' ), 'product' );

		try {

		// Get unified settings.
		$unified_settings = $this->get_unified_settings();
		
		// A manual run follows the same two switches the schedule does.
		//
		// It used to force both on, reasoning that the settings were labelled
		// "scheduled (cron)" and so governed the cron alone. The code matched
		// its own documentation and was still wrong: a merchant who keeps
		// prices local, and has turned Enable Price Sync off to say so, had no
		// way to pull stock by hand without Odoo's prices landing on the
		// catalogue. The button overwrote the very thing the switch was set to
		// protect, and the only warning was a sentence on this screen. The
		// labels have been corrected to match.
		$update_stock = ( $unified_settings['product_import_update_stocks'] ?? 'no' ) === 'yes';
		$update_price = ( $unified_settings['product_import_update_price'] ?? 'no' ) === 'yes';

		// Nothing to do, so say so rather than queue a run that writes nothing.
		// Queueing it would reproduce exactly the fault this change removes: a
		// job that looks like it ran and quietly changed nothing.
		if ( ! $update_stock && ! $update_price ) {
			wp_send_json_error(
				array(
					'message' => __( 'Nothing to sync: turn on "Enable Stock Sync" or "Enable Price Sync" above first.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				)
			);
			return;
		}
		
		$warehouses = $unified_settings['inventory_sync_warehouses'] ?? array();
		$quantity_type = $unified_settings['inventory_sync_quantity_type'] ?? 'available';
		$inventory_sync_categories = $unified_settings['inventory_sync_categories'] ?? array();
		$inventory_sync_category_ids = array_map( 'intval', $inventory_sync_categories );

		// Use API request queue (wp_odoo_api_queue) so middleware_job_id/webhook flow works like product import.
		if ( ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
			wp_send_json_error( array( 'message' => __( 'API queue not available', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			return;
		}
		$api_queue = new ERP7Sync_Api_Queue();
		// Clear finished rows from earlier runs first. Progress is derived from
		// the queue table, so leaving them makes the total the sum of every run
		// ("3874/5611" for a 1,737-product catalogue) instead of this one.
		if ( method_exists( $api_queue, 'delete_completed_and_failed_for_type' ) ) {
			$api_queue->delete_completed_and_failed_for_type( ERP7Sync_Api_Queue::TYPE_INVENTORY_SYNC );
		}
		
		// Get all synced products from WooCommerce: the live ones, plus the
		// drafts the import is holding until a price arrives. The hourly run
		// asks the same helper, so a product the button prices is a product the
		// schedule prices too.
		$erp7sync_synced_ids = erp7sync_inventory_sync_product_ids();

		$erp7sync_synced_total = count( $erp7sync_synced_ids );
		$product_ids = array();
		$logs = array();
		$filtered_count = 0;

		// Clear old logs when starting new sync
		update_option( 'erp7sync_realtime_sync_logs', array() );

		// Initialize logs array
		$this->add_realtime_log( $logs, 'Starting real-time inventory sync...', 'info' );
		$this->add_realtime_log( $logs, sprintf( 'Found %d synced products in WooCommerce', $erp7sync_synced_total ), 'info' );
		$this->add_realtime_log( $logs, 'Manual sync: Will update both stock and price (respecting other inventory settings)', 'info' );
		
		if ( ! empty( $warehouses ) ) {
			$this->add_realtime_log( $logs, sprintf( 'Warehouse filter enabled: %d warehouse(s) selected', count( $warehouses ) ), 'info' );
		}
		
		if ( ! empty( $inventory_sync_category_ids ) ) {
			$this->add_realtime_log( $logs, sprintf( 'Category filter enabled: %d category/categories selected', count( $inventory_sync_category_ids ) ), 'info' );
		}
		
		$this->add_realtime_log( $logs, sprintf( 'Quantity type: %s', $quantity_type === 'on_hand' ? 'On Hand' : 'Available' ), 'info' );

		// Collected in chunks, and never as WC_Product objects.
		//
		// This used to hydrate every synced product up front
		// (array_map('wc_get_product', $ids)) and hold them all. Two things grew
		// without bound: the objects themselves (~94MB at 10,782 products) and —
		// larger — WordPress's post/meta/term caches, which keep every row the
		// loop touches (~155MB). Past about 1,500 products that crosses
		// WP_MAX_MEMORY_LIMIT and admin-ajax dies with "Allowed memory size
		// exhausted" mid-collection: nothing is queued, no error reaches the
		// browser, and the progress widget spins on a stale transient until it
		// expires. Discarding the objects alone does NOT fix it; the cache has
		// to be released too, which is what the flush at the end of each chunk
		// is for.
		//
		// Nothing here needs a product object: the ids come from the query, the
		// Odoo id and category come from post meta, and the name and SKU are
		// only ever used in a log line. Priming each chunk costs two queries and
		// makes every read below a cache hit.
		$erp7sync_collect_chunks = array_chunk( $erp7sync_synced_ids, 500 );
		unset( $erp7sync_synced_ids );

		foreach ( $erp7sync_collect_chunks as $erp7sync_chunk ) {
		$erp7sync_inventory_payloads = array();
		_prime_post_caches( $erp7sync_chunk, false, true );

		foreach ( $erp7sync_chunk as $wc_product_id ) {
			$wc_product_id = (int) $wc_product_id;
			$odoo_id = get_post_meta( $wc_product_id, '_odoo_product_id', true );
			$product_sku = (string) get_post_meta( $wc_product_id, '_sku', true );
			$product_name = get_the_title( $wc_product_id );
			
			if ( ! $odoo_id ) {
				$this->add_realtime_log( $logs, sprintf( 'Skipping WC product %d (%s, SKU: %s) - no _odoo_product_id meta', $wc_product_id, $product_name, $product_sku ? $product_sku : '(empty)' ), 'warning' );
				continue;
			}

			// Filter by category if setting is configured
			if ( ! empty( $inventory_sync_category_ids ) ) {
				$odoo_category_id = get_post_meta( $wc_product_id, '_odoo_category_id', true );
				
				if ( ! $odoo_category_id || ! in_array( (int) $odoo_category_id, $inventory_sync_category_ids, true ) ) {
					$filtered_count++;
					$this->add_realtime_log( $logs, sprintf( 'Skipping WC product %d (Odoo ID: %d, Name: %s) - category filter', $wc_product_id, $odoo_id, $product_name ), 'info' );
					continue; // Skip products not in selected categories
				}
			}

			$this->add_realtime_log( $logs, sprintf( 'Queuing: WC product %d → Odoo template ID %d (Name: %s, SKU: %s)', $wc_product_id, $odoo_id, $product_name, $product_sku ? $product_sku : '(empty)' ), 'info' );
			
			// Stamp the run start before the first row exists — progress is scoped
			// to created_at >= started_at, and this handler resets afterwards.
			if ( ! isset( $erp7sync_run_started_at ) ) {
				$erp7sync_run_started_at = current_time( 'mysql' );
			}

			$product_ids[] = $odoo_id;
			$erp7sync_inventory_payloads[] = array(
				'template_id'    => (int) $odoo_id,
				'update_stock'   => (bool) $update_stock,
				'update_price'   => (bool) $update_price,
				'warehouses'     => is_array( $warehouses ) ? array_map( 'absint', $warehouses ) : array(),
				'quantity_type'  => sanitize_text_field( (string) $quantity_type ),
			);
		}

		// One duplicate lookup and one insert per chunk, rather than two queries
		// per product: on a large catalogue queueing was most of the wait before
		// the run showed any progress.
		if ( ! empty( $erp7sync_inventory_payloads ) ) {
			$api_queue->enqueue_many( ERP7Sync_Api_Queue::TYPE_INVENTORY_SYNC, $erp7sync_inventory_payloads );
		}
		unset( $erp7sync_inventory_payloads );

		// The part that actually bounds memory. Without it the caches primed
		// above are never released and the loop grows exactly as it did before,
		// chunked or not.
		wp_cache_flush();
		}
		unset( $erp7sync_collect_chunks );

		if ( ! empty( $product_ids ) ) {
			// Log queue creation
			if ( $filtered_count > 0 ) {
				$this->add_realtime_log( $logs, sprintf( 'Category filter applied: %d products filtered out', $filtered_count ), 'info' );
			}
			$this->add_realtime_log( $logs, sprintf( 'Queuing %d products for inventory update...', count( $product_ids ) ), 'info' );
			
			// Kick the API queue worker.
			if ( ! wp_next_scheduled( 'erp7sync_process_api_queue_all' ) ) {
				wp_schedule_single_event( time() + 5, 'erp7sync_process_api_queue_all' );
				if ( ! defined( 'DOING_CRON' ) && ! defined( 'WP_INSTALLING' ) ) {
					spawn_cron();
				}
			}

			// Update status (reset processed so progress reflects this run).
			// Wipe the previous run's progress, logs and stop flag first: they are
			// shared options, and stale ones show as a full bar with old log lines.
			if ( function_exists( 'erp7sync_reset_realtime_run' ) ) {
				erp7sync_reset_realtime_run( '', isset( $erp7sync_run_started_at ) ? $erp7sync_run_started_at : '' );
			}
			update_option( 'erp7sync_realtime_sync_running', true );
			update_option( 'erp7sync_realtime_sync_type', 'inventory' );
			update_option( 'erp7sync_realtime_sync_count', count( $product_ids ) );
			update_option( 'erp7sync_realtime_sync_remaining', count( $product_ids ) );
			update_option( 'erp7sync_realtime_sync_processed', 0 );
			update_option( 'erp7sync_realtime_sync_failed', 0 );
			update_option( 'erp7sync_realtime_sync_logs', $logs );

			$this->add_realtime_log( $logs, sprintf( 'Queue created successfully. %d products queued for inventory sync.', count( $product_ids ) ), 'info' );
			$this->add_realtime_log( $logs, 'Background process started. Processing queue...', 'info' );
			update_option( 'erp7sync_realtime_sync_logs', $logs );

			$logger->info( sprintf( erp7sync_log_text( 'Queued %d products for real-time inventory sync' ), count( $product_ids ) ), 'product' );

			wp_send_json_success(
				array(
					/* translators: %d: number of products */
					'message' => sprintf( __( 'Started real-time inventory sync for %d products', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), count( $product_ids ) ),
					'total' => count( $product_ids ),
				)
			);
		} else {
			$message = __( 'No synced products found to update inventory', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
			if ( $filtered_count > 0 ) {
				/* translators: %d: number of products filtered out */
				$message = sprintf( __( 'No products found after category filtering (%d products filtered out)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $filtered_count );
			}
			wp_send_json_error( array( 'message' => $message ) );
		}
		} catch ( Exception $e ) {
			$logger->error( sprintf( erp7sync_log_text( 'Exception in real-time inventory sync: %s' ), $e->getMessage() ), 'product' );
			/* translators: %s: error message */
			wp_send_json_error( array( 'message' => sprintf( __( 'Error: %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $e->getMessage() ) ) );
		}
	}


	/**
	 * Whether the API queue still holds product-import work.
	 *
	 * Counts pending BY STATUS rather than via count_pending(), so rows sitting
	 * in retry backoff (available_at in the future) still count as outstanding.
	 * Under a rate limit that is every row, and treating them as absent is what
	 * makes a live run look finished.
	 *
	 * @return bool True while any row is queued, in flight or awaiting a webhook.
	 */
	private function product_import_has_queue_work() {
		if ( ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
			return false;
		}
		$queue    = new ERP7Sync_Api_Queue();
		$statuses = array(
			ERP7Sync_Api_Queue::STATUS_PENDING,
			ERP7Sync_Api_Queue::STATUS_PROCESSING,
			ERP7Sync_Api_Queue::STATUS_AWAITING_WEBHOOK,
			ERP7Sync_Api_Queue::STATUS_WEBHOOK_RECEIVED,
		);
		foreach ( $statuses as $status ) {
			if ( (int) $queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, $status ) > 0 ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * AJAX: link Odoo-created products to their template id.
	 *
	 * Products auto-created from an order line record only the Odoo variant id,
	 * so inventory sync — which matches on the template — never sees them. This
	 * resolves the template for a batch and stores it. Safe to run repeatedly:
	 * it only ever touches products that are still missing the value.
	 *
	 * @return void
	 */
	public function ajax_backfill_template_ids() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
		erp7sync_ajax_deny_unless_feature( 'products' );

		if ( ! function_exists( 'erp7sync_backfill_odoo_template_ids' ) ) {
			wp_send_json_error( array( 'message' => __( 'Backfill helper unavailable.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified above.
		$batch  = isset( $_POST['batch'] ) ? absint( wp_unslash( $_POST['batch'] ) ) : 100;
		$result = erp7sync_backfill_odoo_template_ids( $batch );

		wp_send_json_success( $result );
	}

	/**
	 * AJAX: Get Real-Time Sync Progress
	 */
	public function ajax_get_realtime_sync_progress() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		erp7sync_ajax_deny_unless_feature( 'products' );

		// Retire flags whose run has already finished, before anything below
		// reads them.
		//
		// Only the global widget's endpoint used to do this. The branch that
		// follows trusts erp7sync_product_import_running and answers a flat
		// 'running' => true, then returns — so it never reaches the code that
		// would clear the flag. A finished import left the panel pinned at
		// 100% with "Stop Sync" showing and "Import Products" locked, and the
		// completion summary never printed, until some other screen happened
		// to finalise the run.
		if ( function_exists( 'erp7sync_finalize_completed_syncs' ) ) {
			erp7sync_finalize_completed_syncs();
		}

		// A run still being started has no rows yet. Report it as running, or the
		// panel reads the empty queue as a finished run and stops polling.
		if ( '' !== erp7sync_realtime_sync_preparing() ) {
			wp_send_json_success(
				array(
					'total' => 0,
					'completed' => 0,
					'failed' => 0,
					'remaining' => 0,
					'running' => true,
					'progress' => 0,
					'logs' => get_option( 'erp7sync_realtime_sync_logs', array() ),
					'type' => erp7sync_realtime_sync_preparing(),
					'preparing' => true,
					'summary' => array(),
				)
			);
		}

		// Scheduled imports never touch the erp7sync_realtime_* options — only
		// erp7sync_product_import_running — so everything below reports "not
		// running" and the tab shows nothing while an import is plainly under
		// way. Report from the shared read-only snapshot instead.
		//
		// This branch deliberately writes NO erp7sync_realtime_* option. Doing
		// so would make erp7sync_get_active_syncs() list a second, phantom
		// "Product sync" row alongside the real one in the global widget.
		if ( '' === (string) get_option( 'erp7sync_realtime_sync_type', '' )
			&& ! get_option( 'erp7sync_realtime_sync_running', false )
			&& function_exists( 'erp7sync_sync_flow_running' )
			&& erp7sync_sync_flow_running( 'product_import' ) ) {

			$erp7sync_row = null;
			foreach ( erp7sync_get_active_syncs() as $erp7sync_active ) {
				if ( in_array( 'product_import', (array) $erp7sync_active['keys'], true ) ) {
					$erp7sync_row = $erp7sync_active;
					break;
				}
			}
			if ( $erp7sync_row ) {
				erp7sync_sync_log_touch_watch( 'products' );
				wp_send_json_success(
					array(
						'total'         => (int) $erp7sync_row['total'],
						'completed'     => (int) $erp7sync_row['completed'],
						'failed'        => (int) $erp7sync_row['failed'],
						'remaining'     => (int) $erp7sync_row['remaining'],
						'running'       => true,
						'progress'      => (int) $erp7sync_row['percent'],
						'logs'          => erp7sync_sync_log_read( 'products' ),
						'type'          => 'products',
						'flow'          => $erp7sync_row['key'],
						'summary'       => array(),
						'batch_total'   => (int) $erp7sync_row['batch_total'],
						'quota_skipped' => (int) $erp7sync_row['quota_skipped'],
					)
				);
			}
		}

		$total = (int) get_option( 'erp7sync_realtime_sync_count', 0 );
		$remaining = (int) get_option( 'erp7sync_realtime_sync_remaining', 0 );
		$processed = (int) get_option( 'erp7sync_realtime_sync_processed', 0 );
		$failed = (int) get_option( 'erp7sync_realtime_sync_failed', 0 );
		$running = get_option( 'erp7sync_realtime_sync_running', false );
		$logs = get_option( 'erp7sync_realtime_sync_logs', array() );
		$type = get_option( 'erp7sync_realtime_sync_type', '' );

		// "Import Products" uses API queue (product_import) but this endpoint used to only read erp7sync_realtime_sync_*,
		// so running stayed false and the UI hid immediately. Drive progress from the queue.
		//
		// Resolve the queue from the run type rather than assuming product_import:
		// all three realtime variants share these options, so hardcoding one meant
		// an export or inventory run was measured against an unrelated (usually
		// empty) queue, reported as not running, and then had its `remaining`
		// forced to 0 by the guard below — an empty progress bar while the queue
		// was still full and the start buttons were still locked.
		// ...and only when the run is ACTUALLY queue-driven.
		//
		// The realtime sync has two engines: API-queue rows (product import and
		// export) and WP_Background_Process batches in wp_options (inventory).
		// Reading the queue unconditionally meant a batch-driven inventory run was
		// measured against an empty table, so count, remaining, processed and
		// running were all rewritten to 0 on EVERY poll — a 0% bar and "[0/0]" in
		// the log while the console visibly streamed stock updates, and `running`
		// flapping to false under a live run.
		$erp7sync_bg_batches = function_exists( 'erp7sync_background_batches_pending' )
			? erp7sync_background_batches_pending( 'odoo_wc_realtime_sync' )
			: 0;

		$realtime_queue = function_exists( 'erp7sync_realtime_queue_type' ) ? erp7sync_realtime_queue_type() : '';
		if ( '' !== $realtime_queue && class_exists( 'ERP7Sync_Api_Queue' ) ) {
			$api_queue = new ERP7Sync_Api_Queue();

			// Count only this run's rows. The table keeps finished ones, so counting
			// every completed row of the type made a new run of 50 products open at
			// "1019 of 1069 done" with a full progress bar before it had sent
			// anything — the bar was reporting the previous run.
			$erp7sync_run_since = (string) get_option( 'erp7sync_realtime_sync_started_at', '' );

			$pending        = $api_queue->count_by_status_since( $realtime_queue, ERP7Sync_Api_Queue::STATUS_PENDING, $erp7sync_run_since );
			$processing     = $api_queue->count_by_status_since( $realtime_queue, ERP7Sync_Api_Queue::STATUS_PROCESSING, $erp7sync_run_since );
			$awaiting       = $api_queue->count_by_status_since( $realtime_queue, ERP7Sync_Api_Queue::STATUS_AWAITING_WEBHOOK, $erp7sync_run_since );
			$received       = $api_queue->count_by_status_since( $realtime_queue, ERP7Sync_Api_Queue::STATUS_WEBHOOK_RECEIVED, $erp7sync_run_since );
			$completed_live = $api_queue->count_by_status_since( $realtime_queue, ERP7Sync_Api_Queue::STATUS_COMPLETED, $erp7sync_run_since );
			$failed         = $api_queue->count_by_status_since( $realtime_queue, ERP7Sync_Api_Queue::STATUS_FAILED, $erp7sync_run_since );

			// webhook_received is work in flight too: results are stored but not yet
			// applied, so counting it as finished ends the run early.
			$total     = $pending + $processing + $awaiting + $received + $completed_live + $failed;
			$remaining = $pending + $processing + $awaiting + $received;
			$running   = $remaining > 0;
			$processed = $completed_live + $failed;

			// Rows for this run mean it IS queue-driven, so these figures are the
			// truth. No rows AND no batches means nothing is running, and writing
			// zeros is equally correct — it is how a finished run settles.
			if ( $total > 0 || 0 === $erp7sync_bg_batches ) {
				update_option( 'erp7sync_realtime_sync_count', $total );
				update_option( 'erp7sync_realtime_sync_remaining', $remaining );
				update_option( 'erp7sync_realtime_sync_running', $running );
				update_option( 'erp7sync_realtime_sync_processed', $processed );
				update_option( 'erp7sync_realtime_sync_failed', $failed );

				if ( ! $running && $total > 0 && ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT === $realtime_queue ) {
					update_option( 'erp7sync_product_import_running', false );
					update_option( 'erp7sync_product_import_remaining', 0 );
				}
			} else {
				// Batch-driven: ERP7Sync_Realtime_Sync::task() already maintains
				// count/processed/remaining as it works, so leave those alone —
				// overwriting them from an unrelated queue is the bug. Only assert
				// `running`, which must never read false while batches remain.
				update_option( 'erp7sync_realtime_sync_running', true );

				// The RESPONSE is built from these locals further down, so they have
				// to be re-read from the options too. Leaving them at the queue's
				// zeros fixed the stored values but still sent total:0/running:false
				// to the browser — the bar would have stayed at 0% regardless.
				// Remaining comes from the ITEMS actually queued, not from the
				// remaining option: that option is decremented per item and drifts,
				// and `processed` accumulates across runs, so comparing the two
				// reports a finished run while work is still queued.
				$remaining = function_exists( 'erp7sync_background_items_pending' )
					? erp7sync_background_items_pending( 'odoo_wc_realtime_sync' )
					: (int) get_option( 'erp7sync_realtime_sync_remaining', 0 );
				$processed = (int) get_option( 'erp7sync_realtime_sync_processed', 0 );
				$failed    = (int) get_option( 'erp7sync_realtime_sync_failed', 0 );
				$total     = (int) get_option( 'erp7sync_realtime_sync_count', 0 );
				// A stored total smaller than what is still queued is stale (or was
				// zeroed by the bug this branch exists to fix). Fall back to a
				// denominator that at least cannot be exceeded.
				if ( $total < $remaining ) {
					$total = $processed + $remaining;
				}
				$running = true;
				update_option( 'erp7sync_realtime_sync_remaining', $remaining );
			}
		}

		// These settle guards assume a queue-driven run, where `processed` and
		// `total` describe the same set. A batch-driven run is already accurate
		// above, and `processed` there spans several runs — so applying them would
		// declare it finished the moment the accumulated counter passed the total.
		$erp7sync_settle = ( 0 === $erp7sync_bg_batches );

		// When sync is complete (not running), ensure remaining is 0
		if ( $erp7sync_settle && ! $running && $remaining > 0 ) {
			$remaining = 0;
			update_option( 'erp7sync_realtime_sync_remaining', 0 );
		}

		// All items processed (including skipped): processed >= total means queue is done
		if ( $erp7sync_settle && $total > 0 && $processed >= $total ) {
			$remaining = 0;
			update_option( 'erp7sync_realtime_sync_remaining', 0 );
			$running = false;
			update_option( 'erp7sync_realtime_sync_running', false );
		}

		// When queue is empty (remaining 0) with a non-zero total, treat as completed so UI updates
		if ( $remaining <= 0 && $total > 0 ) {
			$remaining = 0;
			update_option( 'erp7sync_realtime_sync_remaining', 0 );
			$running = false;
			update_option( 'erp7sync_realtime_sync_running', false );
		}

		// Stale state: total 0 but running true (e.g. aborted or options cleared) — stop showing as running
		if ( $total === 0 && $running ) {
			$running = false;
			update_option( 'erp7sync_realtime_sync_running', false );
		}

		$completed = $total - $remaining;
		
		// Ensure completed doesn't exceed total
		if ( $completed > $total ) {
			$completed = $total;
		}
		
		$progress = $total > 0 ? round( ( $completed / $total ) * 100 ) : 0;

		// Get summary data if available (includes variant counts).
		$summary = get_option( 'erp7sync_realtime_sync_summary', array() );
		$summary = is_array( $summary ) ? $summary : array();

		// What the run actually did, counted as it happened. Without this the
		// screen fell back to completed queue rows and called them creations —
		// a row completes whether a product was created, updated or skipped,
		// which is how "Products Created: 37" appeared for three new products.
		if ( function_exists( 'erp7sync_import_outcomes' ) ) {
			$erp7sync_outcomes = erp7sync_import_outcomes();
			if ( array_sum( $erp7sync_outcomes ) > 0 ) {
				$summary['products_created'] = $erp7sync_outcomes['created'];
				$summary['products_updated'] = $erp7sync_outcomes['updated'];
				$summary['products_skipped'] = $erp7sync_outcomes['skipped'];
				// One line for a whole class of skip, with the field to fix named.
				// Previously this arrived as one FAILED log entry per product and
				// nothing on screen at all.
				if ( ! empty( $erp7sync_outcomes['no_sku'] ) ) {
					$erp7sync_sku_field = ( 'barcode' === erp7sync_get_setting( 'sku_mapping', 'default_code' ) )
						? __( 'Barcode', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
						: __( 'Internal Reference', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
					$summary['products_no_sku']      = (int) $erp7sync_outcomes['no_sku'];
					$summary['products_no_sku_note'] = sprintf(
						/* translators: %1$d: number of products, %2$s: the Odoo field this store matches on. */
						__( '%1$d product(s) were skipped because they have no %2$s in Odoo, which is the field this store matches on.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						(int) $erp7sync_outcomes['no_sku'],
						$erp7sync_sku_field
					);
				}
			}
		}
		
		// If sync is complete and we have summary data, use it for accurate counts.
		if ( ! $running && ! empty( $summary ) ) {
			// Support both old format (success) and new format (products_created).
			$completed = isset( $summary['products_created'] ) ? $summary['products_created'] : ( isset( $summary['success'] ) ? $summary['success'] : $completed );
		}

		// Free-plan capping context: original batch size + skipped count for the
		// active flow (export vs import), so the UI can show "Total X — syncing Y".
		$erp7sync_rt_quota_prefix = ( 'export' === $type ) ? 'erp7sync_product_export' : 'erp7sync_product_import';

		wp_send_json_success(
			array(
				'total' => $total,
				'completed' => $completed,
				'failed' => $failed,
				'remaining' => $remaining,
				'running' => (bool) $running,
				'progress' => $progress,
				'logs' => $logs,
				'type' => $type,
				// Which flow key Stop must target. A products run is backed by
				// the product_import queue, so stopping realtime_sync alone
				// would clear realtime_* state and leave the import running.
				'flow' => ( 'products' === $type && erp7sync_sync_flow_running( 'product_import' ) ) ? 'product_import' : 'realtime_sync',
				'summary' => $summary, // Include summary with variant counts.
				'export_counts' => ( 'export' === $type && function_exists( 'erp7sync_product_export_run_counts' ) ) ? erp7sync_product_export_run_counts() : null,
				'batch_total'   => (int) get_option( $erp7sync_rt_quota_prefix . '_batch_total', 0 ),
				'quota_skipped' => (int) get_option( $erp7sync_rt_quota_prefix . '_quota_skipped', 0 ),
				// Why a run stopped, when it stopped for a reason no amount of
				// waiting fixes. Without this the bar simply holds its last
				// position and reads as a broken sync.
				'blocked'       => function_exists( 'erp7sync_get_sync_blocked_reason' )
					? erp7sync_get_sync_blocked_reason( 'products' === $type ? 'product_import' : ( 'inventory' === $type ? 'inventory_sync' : 'product_export' ) )
					: null,
			)
		);
	}


	/**
	 * AJAX: Stop Real-Time Sync
	 */
	public function ajax_stop_realtime_sync() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		// Deliberately not feature-gated: a store that has downgraded must still
		// be able to stop a run that is already in flight, or it stays stuck.

		// Delegate to the canonical stop so all three variants (product export,
		// inventory sync and product import) drop their queued rows, and so the
		// shared erp7sync_process_api_queue_all dispatcher is only cleared when
		// no other flow still needs it.
		erp7sync_stop_sync_flow( 'realtime_sync' );

		delete_option( 'erp7sync_realtime_sync_stop' );

		$logger = new ERP7Sync_Logger();
		$logger->info( erp7sync_log_text( 'Real-time sync stopped by user' ), 'product' );

		wp_send_json_success(
			array(
				'message' => __( 'Real-time sync stopped', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			)
		);
	}


	/**
	 * AJAX: Clear Real-Time Sync Logs
	 */
	public function ajax_clear_realtime_logs() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			return;
		}

		erp7sync_ajax_deny_unless_feature( 'products' );

		// Clear real-time sync logs.
		update_option( 'erp7sync_realtime_sync_logs', array() );

		$logger = new ERP7Sync_Logger();
		$logger->info( erp7sync_log_text( 'Real-time sync logs cleared by user' ), 'product' );

		wp_send_json_success(
			array(
				'message' => __( 'Real-time sync logs cleared', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			)
		);
	}


	/*
	 * What Import Products and Export Products say when their switch is not
	 * saved on.
	 *
	 * Ticking "Enable Product Import" or "Enable Product Export" shows its
	 * button straight away, before the change is saved, while the run itself
	 * reads the saved setting. Two cases, worded apart, because the first used
	 * to be told "switched off" about a switch it could see was on:
	 *
	 * - *_unsaved_message(): the page knows the switch is ticked but not saved
	 *   and says so before calling the server (a warning: nothing failed).
	 * - *_off_message(): the server found the saved switch off. The page only
	 *   gets that far when it was opened before the switch was saved off, so
	 *   it names both possibilities, as the Customers tab does.
	 */

	/**
	 * Export Products, switch ticked but not saved.
	 *
	 * @return string
	 */
	private static function product_export_unsaved_message() {
		return __( '"Enable Product Export" is turned on but not saved yet. Click "Save Product Sync Settings", then run Export Products.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
	}

	/**
	 * Export Products, saved switch off.
	 *
	 * @return string
	 */
	private static function product_export_off_message() {
		return __( 'Product export is off in the saved settings. If "Enable Product Export" is ticked on this page, it has not been saved yet: click "Save Product Sync Settings", then try again.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
	}

	/**
	 * Import Products, switch ticked but not saved.
	 *
	 * @return string
	 */
	private static function product_import_unsaved_message() {
		return __( '"Enable Product Import" is turned on but not saved yet. Click "Save Product Sync Settings", then run Import Products.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
	}

	/**
	 * Import Products, saved switch off.
	 *
	 * @return string
	 */
	private static function product_import_off_message() {
		return __( 'Product import is off in the saved settings. If "Enable Product Import" is ticked on this page, it has not been saved yet: click "Save Product Sync Settings", then try again.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
	}

	/**
	 * AJAX: Export Products to Odoo
	 */
	public function ajax_export_products() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		erp7sync_ajax_deny_unless_feature( 'products' );

		// Refuse before anything else while the saved switch is off. Ticking
		// "Enable Product Export" shows this button at once, before the change
		// is saved, and the queue declines every product while the saved switch
		// says off: the export answered "0 products queued", marked a run as
		// started and left the page at 0% with every button greyed out. The
		// page now says so before calling here; this covers a page opened
		// before the switch was saved off. Refused the way Import Products is.
		if ( function_exists( 'erp7sync_flow_enabled' )
			&& ! erp7sync_flow_enabled( class_exists( 'ERP7Sync_Api_Queue' ) ? ERP7Sync_Api_Queue::TYPE_PRODUCT_EXPORT : 'product_export' ) ) {
			wp_send_json_error(
				array(
					'message' => self::product_export_off_message(),
					'code'    => 'flow_disabled',
				)
			);
			return;
		}

		// Run connection test on export (updates cache; only explicit actions run the test).
		if ( class_exists( 'ERP7Sync_Connection_Validator' ) && ! ERP7Sync_Connection_Validator::run_connection_test_and_update_cache() ) {
			$logger = new ERP7Sync_Logger();
			$logger->error( erp7sync_log_text( 'Product export aborted: Connection to Odoo failed. Check API settings and use Test Connection.' ), 'product' );
			wp_send_json_error( array( 'message' => __( 'Connection to Odoo failed. Please check settings and try Test Connection.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		$logger = new ERP7Sync_Logger();
		$logger->info( erp7sync_log_text( 'Starting product export to Odoo' ), 'product' );

		// Prevent starting a second realtime/export while one is running.
		// Flag OR real queue contents. The running flag is a single option shared
		// by the products, inventory and export variants and has proven easy to
		// clear by accident — when that happened a second run started on top of a
		// live one and every item was queued twice, doubling the Odoo calls.
		if ( get_option( 'erp7sync_realtime_sync_running', false )
			|| erp7sync_queue_outstanding( ERP7Sync_Api_Queue::TYPE_PRODUCT_EXPORT ) > 0 ) {
			wp_send_json_error( array( 'message' => __( 'A sync or export is already running. Wait for it to finish, or stop it first.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		// Clear stale "import is running" flag so manual export is not blocked (e.g. after a previous import or queue run that didn't clear it).
		update_option( 'erp7sync_product_import_running', false );
		delete_transient( 'erp7sync_import_in_progress' );

		// Get all WooCommerce products.
		$args = array(
			'limit'  => -1,
			// Published only, unless the store exports drafts too. Several
			// statuses are passed as an array, which wc_get_products accepts.
			'status' => function_exists( 'erp7sync_product_export_statuses' ) ? erp7sync_product_export_statuses() : 'publish',
		);

		$products = wc_get_products( $args );
		$product_ids = array();

		foreach ( $products as $product ) {
			// Skip if excluded.
			if ( 'yes' === get_post_meta( $product->get_id(), '_exclude_from_odoo', true ) ) {
				continue;
			}
			$product_ids[] = $product->get_id();
		}

		if ( empty( $product_ids ) ) {
			$logger->warning( erp7sync_log_text( 'Product export: No products to export (all may be excluded or none published).' ), 'product' );
			wp_send_json_error( array( 'message' => __( 'No products to export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		// Free plan: send at most the remaining product allowance (fail open
		// when usage is unknown; the server stays the enforcer).
		$erp7sync_pe_batch_total   = count( $product_ids );
		$erp7sync_pe_quota_skipped = 0;
		$erp7sync_pe_quota_cap     = function_exists( 'erp7sync_get_quota_remaining' ) ? erp7sync_get_quota_remaining( 'products' ) : null;
		if ( null !== $erp7sync_pe_quota_cap && $erp7sync_pe_batch_total > $erp7sync_pe_quota_cap ) {
			if ( 0 === $erp7sync_pe_quota_cap ) {
				$logger->warning( sprintf( erp7sync_log_text( 'Product export blocked: monthly free product sync limit reached (%d products waiting).' ), $erp7sync_pe_batch_total ), 'product' );
				wp_send_json_error(
					array(
						'message' => function_exists( 'erp7sync_service_quota_exceeded_message' )
							? erp7sync_service_quota_exceeded_message( 'products' )
							: __( 'Monthly free product sync limit reached. Upgrade for unlimited sync.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						'code'    => 'quota_exceeded',
					)
				);
			}
			$product_ids               = array_slice( $product_ids, 0, $erp7sync_pe_quota_cap );
			$erp7sync_pe_quota_skipped = $erp7sync_pe_batch_total - count( $product_ids );
			$logger->warning( sprintf( erp7sync_log_text( 'Product export capped at %1$d of %2$d products (free plan limit).' ), count( $product_ids ), $erp7sync_pe_batch_total ), 'product' );
		}
		update_option( 'erp7sync_product_export_batch_total', $erp7sync_pe_batch_total );
		update_option( 'erp7sync_product_export_quota_skipped', $erp7sync_pe_quota_skipped );

		// Enqueue products into API queue for background processing (middleware + webhook).
		if ( ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
			wp_send_json_error( array( 'message' => __( 'API queue class not found', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
		$api_queue = new ERP7Sync_Api_Queue();
		// Clear finished rows from earlier runs first. Progress is derived from
		// the queue table, so leaving them makes the total the sum of every run
		// ("3874/5611" for a 1,737-product catalogue) instead of this one.
		if ( method_exists( $api_queue, 'delete_completed_and_failed_for_type' ) ) {
			$api_queue->delete_completed_and_failed_for_type( ERP7Sync_Api_Queue::TYPE_PRODUCT_EXPORT );
		}

		// Drop the excluded products before anything is counted. Filtering later
		// would queue them, count them in the total, and then skip them one by
		// one — a progress bar that says 500 and stops at 460 looks like 40
		// failures.
		$erp7sync_pe_before   = count( $product_ids );
		$product_ids          = array_values( array_filter( $product_ids, static function ( $erp7sync_pe_id ) {
			return ! ( function_exists( 'erp7sync_product_export_excluded' ) && erp7sync_product_export_excluded( $erp7sync_pe_id ) );
		} ) );
		$erp7sync_pe_excluded = $erp7sync_pe_before - count( $product_ids );

		$total     = count( $product_ids );

		$logs = array();
		// Wipe the previous run's progress, logs and stop flag first: they are
		// shared options, and stale ones show as a full bar with old log lines.
		if ( function_exists( 'erp7sync_reset_realtime_run' ) ) {
			erp7sync_reset_realtime_run();
		}
		update_option( 'erp7sync_realtime_sync_running', true );
		update_option( 'erp7sync_realtime_sync_type', 'export' );
		update_option( 'erp7sync_realtime_sync_count', $total );
		update_option( 'erp7sync_realtime_sync_remaining', $total );
		update_option( 'erp7sync_realtime_sync_processed', 0 );
		update_option( 'erp7sync_realtime_sync_logs', array() );
		update_option( 'erp7sync_product_export_category_refresh_pending', 1, false );

		$this->add_realtime_log( $logs, 'Starting product export to Odoo (queued)...', 'info' );
		$this->add_realtime_log( $logs, sprintf( 'Found %d products to export', $total ), 'info' );
		if ( $erp7sync_pe_excluded > 0 ) {
			// Say it, or a total smaller than the catalogue reads as a fault.
			$this->add_realtime_log(
				$logs,
				sprintf(
					/* translators: %d: number of products excluded from export */
					_n( '%d product is excluded from export and was left out', '%d products are excluded from export and were left out', $erp7sync_pe_excluded, 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					$erp7sync_pe_excluded
				),
				'info'
			);
		}

		$queued = 0;
		foreach ( $product_ids as $product_id ) {
			$r = $api_queue->enqueue( ERP7Sync_Api_Queue::TYPE_PRODUCT_EXPORT, array( 'product_id' => absint( $product_id ) ) );
			if ( $r ) {
				$queued++;
			}
		}
		$this->add_realtime_log( $logs, sprintf( 'Queued %d products for background export', $queued ), 'info' );
		update_option( 'erp7sync_realtime_sync_logs', $logs );

		// Schedule the API queue dispatcher.
		if ( ! wp_next_scheduled( 'erp7sync_process_api_queue_all' ) ) {
			wp_schedule_single_event( time() + 5, 'erp7sync_process_api_queue_all' );
			if ( ! defined( 'DOING_CRON' ) && ! defined( 'WP_INSTALLING' ) ) {
				spawn_cron();
			}
		}
		// Process first batch in this request (wp-cron loopback often fails on localhost).
		if ( function_exists( 'erp7sync_run_api_queue_dispatcher_now' ) ) {
			erp7sync_run_api_queue_dispatcher_now();
		}

		if ( $erp7sync_pe_quota_skipped > 0 ) {
			$erp7sync_pe_message = sprintf(
				/* translators: 1: products queued, 2: total found, 3: skipped count */
				__( 'Exporting %1$d of %2$d products — free plan limit; %3$d skipped. Upgrade for unlimited sync.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				$queued,
				$erp7sync_pe_batch_total,
				$erp7sync_pe_quota_skipped
			);
		} else {
			/* translators: %d: number of products queued */
			$erp7sync_pe_message = sprintf( __( 'Product export started in background. %d products queued.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $queued );
		}

		wp_send_json_success(
			array(
				'message'       => $erp7sync_pe_message,
				'queued'        => $queued,
				'batch_total'   => $erp7sync_pe_batch_total,
				'quota_skipped' => $erp7sync_pe_quota_skipped,
			)
		);
	}


	/**
	 * Get existing Odoo product from WooCommerce or import it if missing.
	 *
	 * @param int $odoo_product_id  Odoo product ID (Variant ID).
	 * @param int $odoo_template_id Odoo template ID.
	 * @return WC_Product|false WooCommerce Product object or false on failure.
	 */
	public function get_or_import_odoo_product( $odoo_product_id, $odoo_template_id ) {
		$logger = new ERP7Sync_Logger();
		$api = new ERP7Sync_API();
		
		// 1. Try to find existing product in WooCommerce
		$meta_query = array(
			'relation' => 'OR',
		);
		
		if ( $odoo_product_id > 0 ) {
			$meta_query[] = array(
				'key'     => '_odoo_product_id',
				'value'   => $odoo_product_id,
				'compare' => '=',
			);
			$meta_query[] = array(
				'key'     => '_odoo_variation_id',
				'value'   => $odoo_product_id,
				'compare' => '=',
			);
		}
		
		if ( $odoo_template_id > 0 ) {
			$meta_query[] = array(
				'key'     => '_odoo_product_id',
				'value'   => $odoo_template_id,
				'compare' => '=',
			);
		}
		
		$args = array(
			'post_type'      => array( 'product', 'product_variation' ),
			'meta_query'     => $meta_query,
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'post_status'    => 'any', // Include all statuses (draft, publish, etc.)
		);
		
		$logger->info( sprintf( erp7sync_log_text( 'Order import: Searching for product with meta_query: %s' ), wp_json_encode( $meta_query ) ), 'order-import' );
		$wc_products = get_posts( $args );
		
		if ( empty( $wc_products ) && ( $odoo_product_id > 0 || $odoo_template_id > 0 ) ) {
			// Try a broader search - check all meta keys that might contain these IDs
			$logger->info( sprintf( erp7sync_log_text( 'Order import: Initial search failed, trying broader search for variant: %d, template: %d' ), $odoo_product_id, $odoo_template_id ), 'order-import' );
			
			// Search by SKU if we can get it from Odoo (as fallback)
			// But for now, just log what we're looking for
			$logger->info( sprintf( erp7sync_log_text( 'Order import: No products found with meta_query. Searched for variant ID: %d, template ID: %d' ), $odoo_product_id, $odoo_template_id ), 'order-import' );
		}
		
		if ( ! empty( $wc_products ) ) {
			$wc_product_id = absint( $wc_products[0] );
			$product = wc_get_product( $wc_product_id );
			if ( $product ) {
				$logger->info( sprintf( erp7sync_log_text( 'Order import: Found existing WC product %d (%s) for Odoo product/template %d' ), $wc_product_id, $product->get_name(), $odoo_product_id > 0 ? $odoo_product_id : $odoo_template_id ), 'order-import' );
				return $product;
			}
		}

		// 2. Not found, attempting to import from Odoo
		$logger->info( sprintf( erp7sync_log_text( 'Order import: Product (variant: %d, template: %d) not found in WC, attempting to fetch from Odoo' ), $odoo_product_id, $odoo_template_id ), 'order-import' );
		
		// If template ID is missing, try to fetch it from Odoo using product ID
		if ( $odoo_template_id <= 0 && $odoo_product_id > 0 ) {
			$logger->info( sprintf( erp7sync_log_text( 'Order import: Template ID missing, fetching from variant %d' ), $odoo_product_id ), 'order-import' );
			$result = $api->search_read( 'product.product', array( array( 'id', '=', $odoo_product_id ) ), array( 'product_tmpl_id' ), 1 );
			if ( ! is_wp_error( $result ) && ! empty( $result ) && isset( $result[0]['product_tmpl_id'] ) ) {
				$tmpl_val = $result[0]['product_tmpl_id'];
				$odoo_template_id = is_array( $tmpl_val ) ? absint( $tmpl_val[0] ) : absint( $tmpl_val );
				$logger->info( sprintf( erp7sync_log_text( 'Order import: Fetched missing template ID %d from product %d' ), $odoo_template_id, $odoo_product_id ), 'order-import' );
			} else {
				$logger->warning( sprintf( erp7sync_log_text( 'Order import: Failed to fetch template ID for variant %d' ), $odoo_product_id ), 'order-import' );
			}
		}
		
		// Determine which ID to use for import (prefer template ID)
		$import_id = $odoo_template_id > 0 ? $odoo_template_id : $odoo_product_id;
		if ( $import_id <= 0 ) {
			$logger->error( sprintf( erp7sync_log_text( 'Order import: No valid ID to import product (variant: %d, template: %d)' ), $odoo_product_id, $odoo_template_id ), 'order-import' );
			return false;
		}

		$logger->info( sprintf( erp7sync_log_text( 'Order import: Importing product using ID %d (template: %d, variant: %d)' ), $import_id, $odoo_template_id, $odoo_product_id ), 'order-import' );

		// Fetch product data (import_product handles both template and variant IDs)
		$backend = $api->get_backend();
		$product_data = $backend->import_product( $import_id );
		
		if ( is_wp_error( $product_data ) ) {
			$logger->error( sprintf( erp7sync_log_text( 'Order import: Failed to fetch product data for ID %d: %s' ), $import_id, $product_data->get_error_message() ), 'order-import' );
			return false;
		}

		if ( ! isset( $product_data['success'] ) || ! $product_data['success'] || ! isset( $product_data['data'] ) ) {
			$logger->error( sprintf( erp7sync_log_text( 'Order import: Invalid product data response for ID %d. Success: %s, Has data: %s' ), $import_id, isset( $product_data['success'] ) ? ( $product_data['success'] ? 'yes' : 'no' ) : 'unknown', isset( $product_data['data'] ) ? 'yes' : 'no' ), 'order-import' );
			if ( isset( $product_data['message'] ) ) {
				$logger->error( sprintf( erp7sync_log_text( 'Order import: API Error Message: %s' ), $product_data['message'] ), 'order-import' );
			}
			return false;
		}

		// Log product data structure for debugging
		$product_data_info = $product_data['data'];
		$has_sku = isset( $product_data_info['default_code'] ) && ! empty( $product_data_info['default_code'] );
		$has_name = isset( $product_data_info['name'] ) && ! empty( $product_data_info['name'] );
		$has_id = isset( $product_data_info['id'] ) && ! empty( $product_data_info['id'] );
		$logger->info( sprintf( erp7sync_log_text( 'Order import: Product data received for ID %d - Has ID: %s, Has Name: %s, Has SKU: %s, SKU Value: %s' ), $import_id, $has_id ? 'yes' : 'no', $has_name ? 'yes' : 'no', $has_sku ? 'yes' : 'no', $has_sku ? $product_data_info['default_code'] : 'N/A' ), 'order-import' );

		// Lite / missing Product_Sync: stub only — do not load product-sync.php.
		$pro_active = ( defined( 'ERP7SYNC_PRO_ACTIVE' ) && ERP7SYNC_PRO_ACTIVE )
			|| ( function_exists( 'erp7sync_is_pro_active' ) && erp7sync_is_pro_active() );
		if ( ! $pro_active || ! class_exists( 'ERP7Sync_Product_Sync' ) ) {
			$logger->info( sprintf( erp7sync_log_text( 'Order import: Creating stub product for Odoo ID %d (Product_Sync unavailable in Lite)' ), $import_id ), 'order-import' );
			$line = array(
				'name'         => isset( $product_data_info['name'] ) ? $product_data_info['name'] : '',
				'price_unit'   => isset( $product_data_info['list_price'] ) ? floatval( $product_data_info['list_price'] ) : 0,
				'default_code' => isset( $product_data_info['default_code'] ) ? $product_data_info['default_code'] : '',
			);
			return false;
		}

		// Import to WooCommerce (pass 'order_import' context to allow auto-generation of SKU if missing)
		$product_sync = new ERP7Sync_Product_Sync();
		$logger->info( sprintf( erp7sync_log_text( 'Order import: Calling import_from_odoo for product %d (template: %d, variant: %d)' ), $import_id, $odoo_template_id, $odoo_product_id ), 'order-import' );
		$created_product_id = $product_sync->import_from_odoo( $product_data['data'], 'order_import' );
		
		if ( is_wp_error( $created_product_id ) ) {
			$error_code = $created_product_id->get_error_code();
			$error_message = $created_product_id->get_error_message();
			$logger->error( sprintf( erp7sync_log_text( 'Order import: ❌ FAILED to create product %d - Error Code: %s, Message: %s' ), $import_id, $error_code, $error_message ), 'order-import' );
			
			// Provide specific guidance based on error code
			switch ( $error_code ) {
				case 'missing_sku':
					$logger->error( sprintf( erp7sync_log_text( 'Order import: ⚠️ CRITICAL: Product %d missing SKU. Product needs default_code or barcode in Odoo. Order import will skip this product.' ), $import_id ), 'order-import' );
					break;
				case 'missing_variation_sku':
					$logger->error( sprintf( erp7sync_log_text( 'Order import: ⚠️ CRITICAL: Variable product %d has variations missing SKU. All variations need default_code or barcode in Odoo.' ), $import_id ), 'order-import' );
					break;
				case 'excluded_category':
					$logger->warning( sprintf( erp7sync_log_text( 'Order import: Product %d excluded by category setting. This is intentional based on configuration.' ), $import_id ), 'order-import' );
					break;
				case 'save_failed':
					$logger->error( sprintf( erp7sync_log_text( 'Order import: ⚠️ CRITICAL: Product %d save failed. Check database permissions, WooCommerce hooks, or plugin conflicts.' ), $import_id ), 'order-import' );
					break;
				case 'invalid_data':
					$logger->error( sprintf( erp7sync_log_text( 'Order import: ⚠️ Product %d has invalid data structure from Odoo. Check API response format.' ), $import_id ), 'order-import' );
					break;
				case 'missing_name':
					$logger->error( sprintf( erp7sync_log_text( 'Order import: ⚠️ Product %d missing name. Product must have a name in Odoo.' ), $import_id ), 'order-import' );
					break;
				default:
					$logger->error( sprintf( erp7sync_log_text( 'Order import: ⚠️ Product %d creation failed with error: %s' ), $import_id, $error_message ), 'order-import' );
			}
			return false;
		}
		
		if ( ! $created_product_id || $created_product_id <= 0 ) {
			$logger->error( sprintf( erp7sync_log_text( 'Order import: ❌ Product import returned no ID for Odoo ID %d. Returned: %s (Type: %s). This indicates product->save() failed.' ), $import_id, wp_json_encode( $created_product_id ), gettype( $created_product_id ) ), 'order-import' );
			$logger->error( sprintf( erp7sync_log_text( 'Order import: ⚠️ CRITICAL: Product %d save failed. Possible causes: database error, permission issue, WooCommerce hook blocking save, or invalid product data.' ), $import_id ), 'order-import' );
			return false;
		}
		
		$logger->info( sprintf( erp7sync_log_text( 'Order import: ✓ Product %d created successfully, WC Product ID: %d' ), $import_id, $created_product_id ), 'order-import' );
		
		$created_product = wc_get_product( $created_product_id );
		if ( ! $created_product ) {
			$logger->error( sprintf( erp7sync_log_text( 'Order import: Created product ID %d but could not retrieve product object' ), $created_product_id ), 'order-import' );
			return false;
		}
		
		// Ensure product is published (not draft) so it can be added to orders
		$product_post = get_post( $created_product_id );
		if ( $product_post && $product_post->post_status !== 'publish' ) {
			$logger->info( sprintf( erp7sync_log_text( 'Order import: Product %d status is %s, changing to publish' ), $created_product_id, $product_post->post_status ), 'order-import' );
			wp_update_post( array(
				'ID' => $created_product_id,
				'post_status' => 'publish',
			) );
			// Refresh product object
			$created_product = wc_get_product( $created_product_id );
		}
		
		// Verify and set Odoo meta fields
		$saved_odoo_product_id = get_post_meta( $created_product_id, '_odoo_product_id', true );
		$saved_odoo_variation_id = get_post_meta( $created_product_id, '_odoo_variation_id', true );
		
		// import_from_odoo should have saved _odoo_product_id (template ID), but verify it
		if ( empty( $saved_odoo_product_id ) && $odoo_template_id > 0 ) {
			update_post_meta( $created_product_id, '_odoo_product_id', $odoo_template_id );
			$logger->info( sprintf( erp7sync_log_text( 'Order import: Set _odoo_product_id = %d (template ID) for product %d' ), $odoo_template_id, $created_product_id ), 'order-import' );
		} elseif ( ! empty( $saved_odoo_product_id ) ) {
			$logger->info( sprintf( erp7sync_log_text( 'Order import: Verified _odoo_product_id = %d (template ID) is saved for product %d' ), $saved_odoo_product_id, $created_product_id ), 'order-import' );
		}
		
		// For simple products, also set _odoo_variation_id if we have a variant ID
		if ( $odoo_product_id > 0 ) {
			if ( $created_product && $created_product->is_type( 'simple' ) ) {
				if ( empty( $saved_odoo_variation_id ) || $saved_odoo_variation_id != $odoo_product_id ) {
					update_post_meta( $created_product_id, '_odoo_variation_id', $odoo_product_id );
					$logger->info( sprintf( erp7sync_log_text( 'Order import: Set _odoo_variation_id = %d for simple product %d' ), $odoo_product_id, $created_product_id ), 'order-import' );
				} else {
					$logger->info( sprintf( erp7sync_log_text( 'Order import: Verified _odoo_variation_id = %d is saved for simple product %d' ), $odoo_product_id, $created_product_id ), 'order-import' );
				}
			}
		}
		
		// Verify product is valid and can be purchased
		if ( ! $created_product->is_purchasable() ) {
			$logger->warning( sprintf( erp7sync_log_text( 'Order import: Product %d is not purchasable (status: %s, catalog_visibility: %s)' ), $created_product_id, $created_product->get_status(), $created_product->get_catalog_visibility() ), 'order-import' );
			// Try to make it purchasable by ensuring it's published and visible
			$created_product->set_status( 'publish' );
			$created_product->set_catalog_visibility( 'visible' );
			$created_product->save();
			$logger->info( sprintf( erp7sync_log_text( 'Order import: Updated product %d to be purchasable' ), $created_product_id ), 'order-import' );
		}
		
		// Final verification of meta fields
		$final_odoo_product_id = get_post_meta( $created_product_id, '_odoo_product_id', true );
		$final_odoo_variation_id = get_post_meta( $created_product_id, '_odoo_variation_id', true );
		$logger->info( sprintf( erp7sync_log_text( 'Order import: Successfully created product WC ID %d (%s, status: %s, purchasable: %s, _odoo_product_id: %s, _odoo_variation_id: %s)' ), $created_product_id, $created_product->get_name(), $created_product->get_status(), $created_product->is_purchasable() ? 'yes' : 'no', $final_odoo_product_id ? $final_odoo_product_id : 'not set', $final_odoo_variation_id ? $final_odoo_variation_id : 'not set' ), 'order-import' );
		return $created_product;
	}


}
