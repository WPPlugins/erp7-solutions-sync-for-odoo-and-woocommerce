<?php
/**
 * Prices by customer group: each logged-in customer pays the prices of the
 * Odoo price list paired with their WordPress role.
 *
 * B2B stores keep a wholesale or trade price list in Odoo and sort customers
 * into roles in WordPress (B2B plugins such as Wholesale Suite and B2BKing do
 * exactly that). The plugin could read only one price list for the whole shop,
 * so those customers saw the retail price. With roles paired to price lists on
 * Products -> Inventory, the inventory sync asks the connector for each paired
 * list's prices along with stock, keeps them on the product, and the shop
 * shows them to customers in that role. Guests and every other role see the
 * shop exactly as before.
 *
 * The connector works the prices out from the list's rules (fixed, percentage
 * and formula, on a product, a category or everything), because Odoo's own
 * price calculation cannot be called from outside. Orders need nothing extra:
 * the connector keeps each line at the price WooCommerce charged.
 *
 * @package ERP7Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** How many role and price list pairs a store can make. */
define( 'ERP7SYNC_GROUP_PRICES_MAX', 5 );

/** Product meta holding the paired lists' prices: price list id => price. */
define( 'ERP7SYNC_GROUP_PRICES_META', '_erp7sync_group_prices' );

/**
 * Dropdown labels for Odoo price lists, told apart when names repeat.
 *
 * Turning Pricelists on in Odoo makes a list called "Default" in every
 * company, so a dropdown of names alone offered "Default" more than once with
 * nothing to say which was which. A unique name is shown as it is; a shared
 * one gets its company ("All companies" when Odoo shares it) and currency,
 * and its id when even that is the same. The Refresh button rebuilds the
 * dropdown in the browser with the same rule (priceListLabels in admin.js).
 *
 * @param array $items Price lists as the plugin caches them: id, name, company, currency.
 * @return array<int,string> Price list id => label.
 */
function erp7sync_price_list_labels( array $items ) {
	$many2one_name = static function ( $value ) {
		if ( is_array( $value ) && isset( $value['name'] ) ) {
			return (string) $value['name'];
		}
		if ( is_array( $value ) && isset( $value[1] ) ) {
			return (string) $value[1];
		}
		return '';
	};

	$lists = array();
	foreach ( $items as $item ) {
		$id = isset( $item['id'] ) ? absint( $item['id'] ) : 0;
		if ( ! $id ) {
			continue;
		}
		$name = isset( $item['name'] ) ? trim( (string) $item['name'] ) : '';
		if ( '' === $name ) {
			/* translators: %d: Price list ID */
			$name = sprintf( __( 'Price List #%d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $id );
		}
		$company = $many2one_name( $item['company'] ?? null );
		$details = array( '' !== $company ? $company : __( 'All companies', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		$currency = $many2one_name( $item['currency'] ?? null );
		if ( '' !== $currency ) {
			$details[] = $currency;
		}
		$lists[ $id ] = array(
			'name'   => $name,
			'detail' => $name . ' — ' . implode( ', ', $details ),
		);
	}

	$name_count   = array_count_values( wp_list_pluck( $lists, 'name' ) );
	$detail_count = array_count_values( wp_list_pluck( $lists, 'detail' ) );
	$labels       = array();
	foreach ( $lists as $id => $list ) {
		if ( 1 === $name_count[ $list['name'] ] ) {
			$labels[ $id ] = $list['name'];
		} elseif ( 1 === $detail_count[ $list['detail'] ] ) {
			$labels[ $id ] = $list['detail'];
		} else {
			$labels[ $id ] = $list['detail'] . ' (#' . $id . ')';
		}
	}
	return $labels;
}

/**
 * The store's pairs, as role => price list id. Empty unless the merchant made one.
 *
 * @return array<string,int>
 */
function erp7sync_group_prices_pairs() {
	$settings = get_option( 'erp7sync_integration_settings', array() );
	$raw      = is_array( $settings ) && isset( $settings['group_prices'] ) && is_array( $settings['group_prices'] ) ? $settings['group_prices'] : array();
	return erp7sync_group_prices_clean_pairs( $raw );
}

/**
 * Keep only real pairs: a role this site has, a price list id, five at most.
 *
 * @param array $raw role => price list id.
 * @return array<string,int>
 */
function erp7sync_group_prices_clean_pairs( $raw ) {
	$roles = function_exists( 'wp_roles' ) ? wp_roles()->get_names() : array();
	$pairs = array();
	foreach ( (array) $raw as $role => $list_id ) {
		$role    = sanitize_key( (string) $role );
		$list_id = absint( $list_id );
		if ( '' === $role || ! $list_id || ! isset( $roles[ $role ] ) ) {
			continue;
		}
		$pairs[ $role ] = $list_id;
		if ( count( $pairs ) >= ERP7SYNC_GROUP_PRICES_MAX ) {
			break;
		}
	}
	return $pairs;
}

/**
 * The pairs submitted from the settings screen, as rows of role and price list.
 *
 * @param mixed $rows $_POST['erp7sync_group_prices'], already unslashed.
 * @return array<string,int>
 */
function erp7sync_group_prices_from_form( $rows ) {
	$raw = array();
	foreach ( is_array( $rows ) ? $rows : array() as $row ) {
		if ( ! is_array( $row ) ) {
			continue;
		}
		$role = isset( $row['role'] ) ? sanitize_key( (string) $row['role'] ) : '';
		// A role paired twice keeps its first price list, the one listed higher.
		if ( '' !== $role && ! isset( $raw[ $role ] ) ) {
			$raw[ $role ] = isset( $row['pricelist'] ) ? absint( $row['pricelist'] ) : 0;
		}
	}
	return erp7sync_group_prices_clean_pairs( $raw );
}

/**
 * Whether the inventory sync should fetch group prices: price sync on, and at
 * least one pair made.
 *
 * @return bool
 */
function erp7sync_group_prices_enabled() {
	$settings = get_option( 'erp7sync_integration_settings', array() );
	$settings = is_array( $settings ) ? $settings : array();
	if ( 'yes' !== ( $settings['product_import_update_price'] ?? 'no' ) || 'no' === ( $settings['inventory_sync_enabled'] ?? 'yes' ) ) {
		return false;
	}
	return ! empty( erp7sync_group_prices_pairs() );
}

/**
 * Fetch the paired lists' prices for a batch of Odoo templates and keep them
 * on the matching products and variations.
 *
 * One connector request per batch, which costs Odoo four reads however many
 * products are in it.
 *
 * @param int[] $template_ids Odoo product.template ids.
 * @return array{updated:int}|WP_Error
 */
function erp7sync_group_prices_refresh( $template_ids ) {
	$template_ids = array_values( array_filter( array_unique( array_map( 'absint', (array) $template_ids ) ) ) );
	$pairs        = erp7sync_group_prices_pairs();
	if ( empty( $template_ids ) || empty( $pairs ) ) {
		return array( 'updated' => 0 );
	}
	$list_ids = array_values( array_unique( array_values( $pairs ) ) );

	$result = erp7sync_connector_request(
		'POST',
		'products/group-prices',
		array(
			'pricelist_ids' => $list_ids,
			'template_ids'  => $template_ids,
		),
		45
	);
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	// An older connector has no such route. The section on the settings
	// screen says so; the stock and price sync carries on regardless.
	if ( 404 === (int) $result['code'] ) {
		update_option( 'erp7sync_group_prices_status', array( 'state' => 'needs_connector', 'at' => time() ), false );
		return new WP_Error( 'erp7sync_group_prices_old_connector', __( 'Prices by customer group need the latest connector.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
	}
	if ( 200 !== (int) $result['code'] || ! is_array( $result['data'] ) ) {
		$message = '' !== $result['message'] ? $result['message'] : __( 'The connector did not send group prices.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		return new WP_Error( 'erp7sync_group_prices_failed', $message );
	}

	$data      = $result['data'];
	$lists     = isset( $data['pricelists'] ) && is_array( $data['pricelists'] ) ? $data['pricelists'] : array();
	$prices    = isset( $data['prices'] ) && is_array( $data['prices'] ) ? $data['prices'] : array();
	$variants  = isset( $data['variants'] ) && is_array( $data['variants'] ) ? $data['variants'] : array();
	$currency  = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '';
	$usable    = array();
	$notes     = array();
	foreach ( $list_ids as $list_id ) {
		$list = isset( $lists[ $list_id ] ) && is_array( $lists[ $list_id ] ) ? $lists[ $list_id ] : array();
		if ( empty( $list['found'] ) ) {
			/* translators: %d: Odoo price list id */
			$notes[] = sprintf( __( 'Price list %d is not in Odoo any more; its customers see the normal prices.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $list_id );
			continue;
		}
		// A list in another currency would be read as the shop's own money.
		if ( '' !== $currency && ! empty( $list['currency'] ) && strtoupper( (string) $list['currency'] ) !== strtoupper( $currency ) ) {
			/* translators: 1: price list name, 2: its currency, 3: the shop's currency */
			$notes[] = sprintf( __( 'Price list %1$s is in %2$s and the shop sells in %3$s, so its prices are not used.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), (string) $list['name'], (string) $list['currency'], $currency );
			continue;
		}
		$usable[ $list_id ] = isset( $prices[ $list_id ] ) && is_array( $prices[ $list_id ] ) ? $prices[ $list_id ] : array();
		$skipped            = isset( $list['skipped'] ) && is_array( $list['skipped'] ) ? $list['skipped'] : array();
		if ( ! empty( $skipped['other_pricelist'] ) || ! empty( $skipped['quantity_break'] ) ) {
			/* translators: 1: price list name, 2: rules based on another list, 3: quantity breaks */
			$notes[] = sprintf( __( 'Price list %1$s: %2$d rule(s) based on another price list and %3$d quantity break(s) are not used in the shop.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), (string) $list['name'], absint( $skipped['other_pricelist'] ?? 0 ), absint( $skipped['quantity_break'] ?? 0 ) );
		}
		if ( ! empty( $skipped['zero_price'] ) ) {
			/* translators: 1: price list name, 2: number of products */
			$notes[] = sprintf( __( 'Price list %1$s: %2$d product(s) came to a price of 0, usually a rule based on a cost that is not filled in. They keep your normal price.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), (string) $list['name'], absint( $skipped['zero_price'] ) );
		}
	}

	$updated = 0;
	foreach ( erp7sync_group_prices_targets( $template_ids ) as $target ) {
		$variant_id = $target['variant_id'];
		if ( ! $variant_id ) {
			// A simple product: its template has one variant.
			$ids        = isset( $variants[ $target['template_id'] ] ) ? (array) $variants[ $target['template_id'] ] : array();
			$variant_id = 1 === count( $ids ) ? absint( reset( $ids ) ) : 0;
		}
		$keep = array();
		if ( $variant_id ) {
			foreach ( $usable as $list_id => $by_variant ) {
				if ( ! isset( $by_variant[ $variant_id ] ) || ! is_numeric( $by_variant[ $variant_id ] ) ) {
					continue;
				}
				// Odoo rounds a price list's result to the currency on the order
				// (10% off 12.99 is charged as 11.69), so the shop does the same.
				$price = wc_format_decimal( (float) $by_variant[ $variant_id ], wc_get_price_decimals(), true );
				// Never a price of 0, from any connector: the shop would give the
				// product away. The product keeps its normal price instead.
				if ( (float) $price > 0 ) {
					$keep[ $list_id ] = $price;
				}
			}
		}
		$before = get_post_meta( $target['post_id'], ERP7SYNC_GROUP_PRICES_META, true );
		if ( empty( $keep ) ) {
			if ( '' !== $before ) {
				delete_post_meta( $target['post_id'], ERP7SYNC_GROUP_PRICES_META );
				erp7sync_group_prices_flush( $target );
			}
			continue;
		}
		if ( $before !== $keep ) {
			update_post_meta( $target['post_id'], ERP7SYNC_GROUP_PRICES_META, $keep );
			erp7sync_group_prices_flush( $target );
			++$updated;
		}
	}

	update_option(
		'erp7sync_group_prices_status',
		array(
			'state' => 'ok',
			'at'    => time(),
			'notes' => array_slice( $notes, 0, 10 ),
		),
		false
	);
	if ( $notes && class_exists( 'ERP7Sync_Logger' ) ) {
		$logger = new ERP7Sync_Logger();
		foreach ( $notes as $note ) {
			$logger->warning( $note, 'inventory-sync' );
		}
	}

	return array( 'updated' => $updated );
}

/**
 * The products and variations a batch of templates covers, read in two queries.
 *
 * @param int[] $template_ids Odoo template ids.
 * @return array<int,array{post_id:int,parent_id:int,template_id:int,variant_id:int}>
 */
function erp7sync_group_prices_targets( $template_ids ) {
	global $wpdb;
	$template_ids = array_values( array_filter( array_map( 'absint', (array) $template_ids ) ) );
	if ( empty( $template_ids ) ) {
		return array();
	}
	$in = implode( ',', array_fill( 0, count( $template_ids ), '%s' ) );
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One batched lookup by Odoo template id; $in holds only placeholders.
	$parents = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT pm.post_id, pm.meta_value FROM {$wpdb->postmeta} pm
			INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
			WHERE pm.meta_key = '_odoo_product_id' AND p.post_type = 'product' AND pm.meta_value IN ($in)",
			array_map( 'strval', $template_ids )
		),
		ARRAY_A
	);
	$targets   = array();
	$parent_of = array();
	foreach ( (array) $parents as $row ) {
		$post_id                = absint( $row['post_id'] );
		$parent_of[ $post_id ]  = absint( $row['meta_value'] );
		$targets[ $post_id ]    = array(
			'post_id'     => $post_id,
			'parent_id'   => 0,
			'template_id' => absint( $row['meta_value'] ),
			'variant_id'  => 0,
		);
	}
	if ( $parent_of ) {
		$pin       = implode( ',', array_fill( 0, count( $parent_of ), '%d' ) );
		$children  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_parent, pm.meta_value FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_odoo_variation_id'
				WHERE p.post_type = 'product_variation' AND p.post_parent IN ($pin)",
				array_keys( $parent_of )
			),
			ARRAY_A
		);
		foreach ( (array) $children as $row ) {
			$parent = absint( $row['post_parent'] );
			// A variable product's own row carries no price; its variations do.
			unset( $targets[ $parent ] );
			$targets[ absint( $row['ID'] ) ] = array(
				'post_id'     => absint( $row['ID'] ),
				'parent_id'   => $parent,
				'template_id' => $parent_of[ $parent ],
				'variant_id'  => absint( $row['meta_value'] ),
			);
		}
	}
	// phpcs:enable
	return array_values( $targets );
}

/**
 * Forget what WooCommerce cached about a product's prices.
 *
 * @param array $target A row from erp7sync_group_prices_targets().
 */
function erp7sync_group_prices_flush( $target ) {
	if ( function_exists( 'wc_delete_product_transients' ) ) {
		wc_delete_product_transients( $target['parent_id'] ? $target['parent_id'] : $target['post_id'] );
	}
}

/**
 * The price lists the current customer's roles are paired with.
 *
 * @return int[]
 */
function erp7sync_group_prices_current_lists() {
	static $cache = array();
	if ( ! is_user_logged_in() ) {
		return array();
	}
	$user_id = get_current_user_id();
	if ( isset( $cache[ $user_id ] ) ) {
		return $cache[ $user_id ];
	}
	$pairs = erp7sync_group_prices_pairs();
	$lists = array();
	$user  = wp_get_current_user();
	foreach ( (array) $user->roles as $role ) {
		if ( isset( $pairs[ $role ] ) ) {
			$lists[] = $pairs[ $role ];
		}
	}
	$cache[ $user_id ] = array_values( array_unique( $lists ) );
	return $cache[ $user_id ];
}

/**
 * The current customer's group price for a product, or null for none.
 *
 * A customer in two paired roles gets the lower of the two prices.
 *
 * @param WC_Product $product Product or variation.
 * @return float|null
 */
function erp7sync_group_price_for( $product ) {
	if ( ! $product instanceof WC_Product ) {
		return null;
	}
	$lists = erp7sync_group_prices_current_lists();
	if ( empty( $lists ) ) {
		return null;
	}
	$stored = get_post_meta( $product->get_id(), ERP7SYNC_GROUP_PRICES_META, true );
	if ( ! is_array( $stored ) ) {
		return null;
	}
	$best = null;
	foreach ( $lists as $list_id ) {
		if ( isset( $stored[ $list_id ] ) && is_numeric( $stored[ $list_id ] ) ) {
			$price = (float) $stored[ $list_id ];
			$best  = null === $best ? $price : min( $best, $price );
		}
	}
	return $best;
}

/**
 * What the customer pays: their group price, unless the shop's own price is
 * lower at the moment (a sale), in which case they get that.
 *
 * @param string|float $price   The shop's price.
 * @param WC_Product   $product Product.
 * @return string|float
 */
function erp7sync_group_prices_filter_price( $price, $product ) {
	$group = erp7sync_group_price_for( $product );
	if ( null === $group ) {
		return $price;
	}
	if ( '' !== $price && null !== $price && is_numeric( $price ) && (float) $price < $group ) {
		return $price;
	}
	return wc_format_decimal( $group );
}

/**
 * The variation price range on a variable product is built from cached
 * figures, through filters of its own.
 *
 * @param string|float         $price     Price.
 * @param WC_Product_Variation $variation Variation.
 * @return string|float
 */
function erp7sync_group_prices_filter_variation_range_price( $price, $variation ) {
	return erp7sync_group_prices_filter_price( $price, $variation );
}

/**
 * Keep the cached variation price range apart for each set of price lists,
 * so one group's prices are never shown to another, or to a guest.
 *
 * @param array $hash Hash parts.
 * @return array
 */
function erp7sync_group_prices_variation_hash( $hash ) {
	$lists = erp7sync_group_prices_current_lists();
	if ( $lists ) {
		sort( $lists );
		$hash[] = 'erp7sync_group_prices_' . implode( '_', $lists );
	}
	return $hash;
}

// Only the price is changed, never the sale price: a group price is what that
// customer pays, not a promotion, so it is shown plainly, without the normal
// price struck through or a Sale badge. A real sale the shop runs still shows.
add_filter( 'woocommerce_product_get_price', 'erp7sync_group_prices_filter_price', 20, 2 );
add_filter( 'woocommerce_product_variation_get_price', 'erp7sync_group_prices_filter_price', 20, 2 );
add_filter( 'woocommerce_variation_prices_price', 'erp7sync_group_prices_filter_variation_range_price', 20, 2 );
add_filter( 'woocommerce_get_variation_prices_hash', 'erp7sync_group_prices_variation_hash', 20 );

/**
 * The group prices on the product's edit screen, read-only: they come from Odoo.
 *
 * @param int $post_id Product or variation id.
 */
function erp7sync_group_prices_render_admin( $post_id ) {
	$stored = get_post_meta( $post_id, ERP7SYNC_GROUP_PRICES_META, true );
	$pairs  = erp7sync_group_prices_pairs();
	if ( empty( $pairs ) ) {
		return;
	}
	$roles = wp_roles()->get_names();
	echo '<p class="form-field erp7sync-group-prices"><label>' . esc_html__( 'Group prices from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</label><span>';
	$lines = array();
	foreach ( $pairs as $role => $list_id ) {
		$price   = is_array( $stored ) && isset( $stored[ $list_id ] ) ? wc_price( (float) $stored[ $list_id ] ) : esc_html__( 'normal price', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		$lines[] = esc_html( translate_user_role( $roles[ $role ] ?? $role ) ) . ': ' . wp_kses_post( $price );
	}
	echo implode( '<br>', $lines ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each part escaped above.
	echo '</span></p>';
}

add_action(
	'woocommerce_product_options_pricing',
	static function () {
		global $post;
		if ( $post ) {
			erp7sync_group_prices_render_admin( $post->ID );
		}
	}
);
add_action(
	'woocommerce_variation_options_pricing',
	static function ( $loop, $variation_data, $variation ) {
		erp7sync_group_prices_render_admin( $variation->ID );
	},
	10,
	3
);
