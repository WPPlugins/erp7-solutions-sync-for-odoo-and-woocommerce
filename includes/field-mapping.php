<?php
/**
 * Field mapping rules for products.
 *
 * Which Odoo field fills which WooCommerce field, in which direction, and when.
 * Modelled on the Shopify app's field mapping so both behave alike: every rule
 * has its own on/off switch, a direction, a WooCommerce level (product or
 * variation) and field type (standard field, custom field, ACF field or product
 * media), an Odoo model (template or variant) and field, and an optional
 * condition.
 *
 * Rules live in their own option rather than in the settings array, so they do
 * not ride along with every settings read.
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Option holding every rule, keyed by record type.
 *
 * @return string
 */
function erp7sync_fm_option_name() {
	return 'erp7sync_field_mapping_rules';
}

/**
 * The record types a mapping rule can be written for.
 *
 * Each entity names the WooCommerce levels it has and the Odoo model each level
 * maps onto. Everything entity-shaped reads this one table — the tabs, the rule
 * validator, the field vocabularies, the apply hooks — so the difference
 * between a product rule and an order rule is data, not a branch in six places.
 *
 * Orders and customers were built into the sync paths and then parked behind
 * the older cards; this is where they come back.
 *
 * @return array<string,array{label:string,levels:array<string,string>}>
 */
function erp7sync_fm_entities() {
	$td = 'erp7-solutions-sync-for-odoo-and-woocommerce';
	return array(
		'product'  => array(
			'label'  => __( 'Products', $td ),
			'levels' => array(
				'product'   => 'product.template',
				'variation' => 'product.product',
			),
		),
		'order'    => array(
			'label'  => __( 'Orders', $td ),
			'levels' => array( 'order' => 'sale.order' ),
		),
		'customer' => array(
			'label'  => __( 'Customers', $td ),
			'levels' => array( 'customer' => 'res.partner' ),
		),
	);
}

/**
 * Normalise an entity name, falling back to products.
 *
 * @param string $entity Candidate.
 * @return string
 */
function erp7sync_fm_entity( $entity ) {
	$entity = sanitize_key( (string) $entity );
	return isset( erp7sync_fm_entities()[ $entity ] ) ? $entity : 'product';
}

/**
 * Which entity a WooCommerce level belongs to.
 *
 * @param string $level 'product', 'variation', 'order' or 'customer'.
 * @return string
 */
function erp7sync_fm_entity_for_level( $level ) {
	foreach ( erp7sync_fm_entities() as $erp7sync_entity => $erp7sync_config ) {
		if ( isset( $erp7sync_config['levels'][ $level ] ) ) {
			return $erp7sync_entity;
		}
	}
	return 'product';
}

/**
 * The Odoo model a level maps onto, or '' when the level is unknown.
 *
 * @param string $level WooCommerce level.
 * @return string
 */
function erp7sync_fm_model_for_level( $level ) {
	foreach ( erp7sync_fm_entities() as $erp7sync_config ) {
		if ( isset( $erp7sync_config['levels'][ $level ] ) ) {
			return $erp7sync_config['levels'][ $level ];
		}
	}
	return '';
}

/**
 * WooCommerce standard fields a rule can read or write, per level.
 *
 * Stock is deliberately absent: the inventory sync owns quantities, and a
 * mapping that also wrote them would fight it on every run.
 *
 * @param string $level 'product' or 'variation'.
 * @return array<string,array{label:string,type:string}>
 */
function erp7sync_fm_standard_fields( $level = 'product' ) {
	$td     = 'erp7-solutions-sync-for-odoo-and-woocommerce';
	$common = array(
		'sku'              => array( 'label' => __( 'SKU', $td ), 'type' => 'char' ),
		'global_unique_id' => array( 'label' => __( 'GTIN, UPC, EAN or ISBN', $td ), 'type' => 'char' ),
		'description'      => array( 'label' => __( 'Description', $td ), 'type' => 'html' ),
		'regular_price'    => array( 'label' => __( 'Regular price', $td ), 'type' => 'float' ),
		'sale_price'       => array( 'label' => __( 'Sale price', $td ), 'type' => 'float' ),
		'weight'           => array( 'label' => __( 'Weight', $td ), 'type' => 'float' ),
		'length'           => array( 'label' => __( 'Length', $td ), 'type' => 'float' ),
		'width'            => array( 'label' => __( 'Width', $td ), 'type' => 'float' ),
		'height'           => array( 'label' => __( 'Height', $td ), 'type' => 'float' ),
		'menu_order'       => array( 'label' => __( 'Menu order', $td ), 'type' => 'integer' ),
		'tax_class'        => array( 'label' => __( 'Tax class', $td ), 'type' => 'char' ),
		'shipping_class'   => array( 'label' => __( 'Shipping class (slug)', $td ), 'type' => 'char' ),
		'low_stock_amount' => array( 'label' => __( 'Low stock threshold', $td ), 'type' => 'integer' ),
		'backorders'       => array( 'label' => __( 'Backorders (no, notify or yes)', $td ), 'type' => 'selection' ),
	);

	if ( 'order' === $level ) {
		return erp7sync_fm_order_standard_fields();
	}
	if ( 'customer' === $level ) {
		return erp7sync_fm_customer_standard_fields();
	}

	if ( 'variation' === $level ) {
		$common['status'] = array( 'label' => __( 'Enabled (publish or private)', $td ), 'type' => 'selection' );
		return $common;
	}

	return array_merge(
		array(
			'name' => array( 'label' => __( 'Name', $td ), 'type' => 'char' ),
			'slug' => array( 'label' => __( 'Slug', $td ), 'type' => 'char' ),
		),
		$common,
		array(
			'short_description'  => array( 'label' => __( 'Short description', $td ), 'type' => 'html' ),
			'purchase_note'      => array( 'label' => __( 'Purchase note', $td ), 'type' => 'text' ),
			'status'             => array( 'label' => __( 'Status (publish, draft, pending or private)', $td ), 'type' => 'selection' ),
			'catalog_visibility' => array( 'label' => __( 'Catalog visibility', $td ), 'type' => 'selection' ),
			'featured'           => array( 'label' => __( 'Featured', $td ), 'type' => 'boolean' ),
			'tax_status'         => array( 'label' => __( 'Tax status', $td ), 'type' => 'selection' ),
			'sold_individually'  => array( 'label' => __( 'Sold individually', $td ), 'type' => 'boolean' ),
			'categories'         => array( 'label' => __( 'Categories (comma-separated names)', $td ), 'type' => 'list' ),
			'tags'               => array( 'label' => __( 'Tags (comma-separated names)', $td ), 'type' => 'list' ),
		)
	);
}

/**
 * Order fields a rule can read or write.
 *
 * `read_only` marks the ones a mapping may send to Odoo but must never write
 * back: totals and tax are computed from the line items, and a rule that set
 * them would leave an order whose header disagrees with its own lines. Dates
 * and the order number are the store's own record of what happened.
 *
 * @return array<string,array{label:string,type:string,read_only?:bool}>
 */
function erp7sync_fm_order_standard_fields() {
	$td = 'erp7-solutions-sync-for-odoo-and-woocommerce';
	return array(
		'number'               => array( 'label' => __( 'Order number', $td ), 'type' => 'char', 'read_only' => true ),
		'status'               => array( 'label' => __( 'Status (processing, completed, …)', $td ), 'type' => 'selection' ),
		'currency'             => array( 'label' => __( 'Currency', $td ), 'type' => 'char', 'read_only' => true ),
		'total'                => array( 'label' => __( 'Order total', $td ), 'type' => 'float', 'read_only' => true ),
		'total_tax'            => array( 'label' => __( 'Tax total', $td ), 'type' => 'float', 'read_only' => true ),
		'discount_total'       => array( 'label' => __( 'Discount total', $td ), 'type' => 'float', 'read_only' => true ),
		'shipping_total'       => array( 'label' => __( 'Shipping total', $td ), 'type' => 'float', 'read_only' => true ),
		'customer_note'        => array( 'label' => __( 'Customer note', $td ), 'type' => 'text' ),
		'payment_method'       => array( 'label' => __( 'Payment method (slug)', $td ), 'type' => 'char' ),
		'payment_method_title' => array( 'label' => __( 'Payment method title', $td ), 'type' => 'char' ),
		'transaction_id'       => array( 'label' => __( 'Transaction ID', $td ), 'type' => 'char' ),
		'date_created'         => array( 'label' => __( 'Date created', $td ), 'type' => 'datetime', 'read_only' => true ),
		'date_paid'            => array( 'label' => __( 'Date paid', $td ), 'type' => 'datetime' ),
		'date_completed'       => array( 'label' => __( 'Date completed', $td ), 'type' => 'datetime' ),
		'billing_first_name'   => array( 'label' => __( 'Billing first name', $td ), 'type' => 'char' ),
		'billing_last_name'    => array( 'label' => __( 'Billing last name', $td ), 'type' => 'char' ),
		'billing_company'      => array( 'label' => __( 'Billing company', $td ), 'type' => 'char' ),
		'billing_address_1'    => array( 'label' => __( 'Billing address line 1', $td ), 'type' => 'char' ),
		'billing_address_2'    => array( 'label' => __( 'Billing address line 2', $td ), 'type' => 'char' ),
		'billing_city'         => array( 'label' => __( 'Billing city', $td ), 'type' => 'char' ),
		'billing_state'        => array( 'label' => __( 'Billing state', $td ), 'type' => 'char' ),
		'billing_postcode'     => array( 'label' => __( 'Billing postcode', $td ), 'type' => 'char' ),
		'billing_country'      => array( 'label' => __( 'Billing country', $td ), 'type' => 'char' ),
		'billing_email'        => array( 'label' => __( 'Billing email', $td ), 'type' => 'char' ),
		'billing_phone'        => array( 'label' => __( 'Billing phone', $td ), 'type' => 'char' ),
		'shipping_first_name'  => array( 'label' => __( 'Shipping first name', $td ), 'type' => 'char' ),
		'shipping_last_name'   => array( 'label' => __( 'Shipping last name', $td ), 'type' => 'char' ),
		'shipping_company'     => array( 'label' => __( 'Shipping company', $td ), 'type' => 'char' ),
		'shipping_address_1'   => array( 'label' => __( 'Shipping address line 1', $td ), 'type' => 'char' ),
		'shipping_address_2'   => array( 'label' => __( 'Shipping address line 2', $td ), 'type' => 'char' ),
		'shipping_city'        => array( 'label' => __( 'Shipping city', $td ), 'type' => 'char' ),
		'shipping_state'       => array( 'label' => __( 'Shipping state', $td ), 'type' => 'char' ),
		'shipping_postcode'    => array( 'label' => __( 'Shipping postcode', $td ), 'type' => 'char' ),
		'shipping_country'     => array( 'label' => __( 'Shipping country', $td ), 'type' => 'char' ),
		'shipping_phone'       => array( 'label' => __( 'Shipping phone', $td ), 'type' => 'char' ),
	);
}

/**
 * Customer fields a rule can read or write.
 *
 * The login name is read-only: WordPress treats it as an identifier, and a
 * mapping that rewrote it would lock the customer out of their own account.
 *
 * @return array<string,array{label:string,type:string,read_only?:bool}>
 */
function erp7sync_fm_customer_standard_fields() {
	$td  = 'erp7-solutions-sync-for-odoo-and-woocommerce';
	$out = array(
		'username'     => array( 'label' => __( 'Username', $td ), 'type' => 'char', 'read_only' => true ),
		'email'        => array( 'label' => __( 'Email', $td ), 'type' => 'char' ),
		'first_name'   => array( 'label' => __( 'First name', $td ), 'type' => 'char' ),
		'last_name'    => array( 'label' => __( 'Last name', $td ), 'type' => 'char' ),
		'display_name' => array( 'label' => __( 'Display name', $td ), 'type' => 'char' ),
		'role'         => array( 'label' => __( 'Role', $td ), 'type' => 'char', 'read_only' => true ),
	);
	foreach ( array(
		'first_name' => __( 'first name', $td ),
		'last_name'  => __( 'last name', $td ),
		'company'    => __( 'company', $td ),
		'address_1'  => __( 'address line 1', $td ),
		'address_2'  => __( 'address line 2', $td ),
		'city'       => __( 'city', $td ),
		'state'      => __( 'state', $td ),
		'postcode'   => __( 'postcode', $td ),
		'country'    => __( 'country', $td ),
		'phone'      => __( 'phone', $td ),
		'email'      => __( 'email', $td ),
	) as $erp7sync_part => $erp7sync_name ) {
		$out[ 'billing_' . $erp7sync_part ] = array(
			/* translators: %s: the part of the address, e.g. "city" */
			'label' => sprintf( __( 'Billing %s', $td ), $erp7sync_name ),
			'type'  => 'char',
		);
		if ( 'email' === $erp7sync_part ) {
			continue;
		}
		$out[ 'shipping_' . $erp7sync_part ] = array(
			/* translators: %s: the part of the address, e.g. "city" */
			'label' => sprintf( __( 'Shipping %s', $td ), $erp7sync_name ),
			'type'  => 'char',
		);
	}
	return $out;
}

/**
 * Where a product media rule puts, or takes, its image.
 *
 * @param string $level 'product' or 'variation'.
 * @return array<string,string>
 */
function erp7sync_fm_media_targets( $level = 'product' ) {
	$td = 'erp7-solutions-sync-for-odoo-and-woocommerce';
	// Orders and customers have nowhere to put an image.
	if ( 'product' !== erp7sync_fm_entity_for_level( $level ) ) {
		return array();
	}
	if ( 'variation' === $level ) {
		return array( 'variation_image' => __( 'Variation image', $td ) );
	}
	return array(
		'featured' => __( 'Featured image (product image)', $td ),
		'gallery'  => __( 'Gallery image (added to the product gallery)', $td ),
	);
}

/**
 * Condition operators, as the Shopify app names them.
 *
 * @return array<string,string>
 */
function erp7sync_fm_operators() {
	$td = 'erp7-solutions-sync-for-odoo-and-woocommerce';
	return array(
		'eq'        => __( 'equals', $td ),
		'neq'       => __( 'not equals', $td ),
		'in'        => __( 'in list', $td ),
		'contains'     => __( 'contains', $td ),
		'not_contains' => __( 'does not contain', $td ),
		'gt'           => __( 'greater than', $td ),
		'lt'           => __( 'less than', $td ),
		'empty'        => __( 'empty', $td ),
		'not_empty'    => __( 'not empty', $td ),
	);
}

/**
 * Clean one rule, or null when it cannot be acted on.
 *
 * @param mixed $raw Rule as stored or posted.
 * @return array|null
 */
function erp7sync_fm_normalize_rule( $raw ) {
	if ( ! is_array( $raw ) ) {
		return null;
	}

	$direction = in_array( $raw['direction'] ?? '', array( 'import', 'export' ), true ) ? $raw['direction'] : 'import';
	// The level decides the entity, the Odoo model and the vocabulary, so an
	// unknown one falls back to the product level rather than being invented.
	$level = sanitize_key( (string) ( $raw['wc_level'] ?? '' ) );
	if ( '' === erp7sync_fm_model_for_level( $level ) ) {
		$level = 'product';
	}
	$wc_kind   = in_array( $raw['wc_kind'] ?? '', array( 'standard', 'meta', 'acf', 'media', 'fixed' ), true ) ? $raw['wc_kind'] : 'meta';
	// Meta keys legitimately start with an underscore: sanitize_text_field, not sanitize_key.
	$wc_key     = trim( sanitize_text_field( (string) ( $raw['wc_key'] ?? '' ) ) );
	$odoo_field = preg_replace( '/[^a-z0-9_]/', '', strtolower( (string) ( $raw['odoo_field'] ?? '' ) ) );

	if ( '' === $wc_key || '' === $odoo_field ) {
		return null;
	}
	$erp7sync_standard = erp7sync_fm_standard_fields( $level );
	if ( 'standard' === $wc_kind && ! isset( $erp7sync_standard[ $wc_key ] ) ) {
		return null;
	}
	// A field WooCommerce computes, or treats as an identifier, may be sent to
	// Odoo but never written back: an order total that disagrees with its own
	// lines, or a renamed login, is worse than no mapping at all.
	if ( 'standard' === $wc_kind && 'import' === $direction && ! empty( $erp7sync_standard[ $wc_key ]['read_only'] ) ) {
		return null;
	}
	if ( 'media' === $wc_kind && ! isset( erp7sync_fm_media_targets( $level )[ $wc_key ] ) ) {
		return null;
	}

	// The model follows the level: a variation is a product.product, an order a
	// sale.order, a customer a res.partner. A product-level rule may still name
	// product.product explicitly, to read a field off the first variant.
	$odoo_model = erp7sync_fm_model_for_level( $level );
	if ( 'product' === $level && 'product.product' === ( $raw['odoo_model'] ?? '' ) ) {
		$odoo_model = 'product.product';
	}

	// A fixed value is a constant sent to Odoo: nothing on the WooCommerce side receives it.
	if ( 'fixed' === $wc_kind ) {
		$direction = 'export';
	}

	// Text put in front of a copied value, such as "WRC-" before the order
	// number. Only where a value is copied out to Odoo: a fixed value is typed
	// whole, and an image or an import has nothing to put it in front of. Not
	// trimmed, so "Order " keeps its space.
	$prefix = '';
	if ( 'export' === $direction && in_array( $wc_kind, array( 'standard', 'meta', 'acf' ), true ) ) {
		$prefix = preg_replace( '/[\x00-\x1F\x7F]/u', '', wp_kses( (string) ( $raw['prefix'] ?? '' ), array() ) );
		$prefix = function_exists( 'mb_substr' ) ? mb_substr( (string) $prefix, 0, 64 ) : substr( (string) $prefix, 0, 64 );
	}

	$id = preg_replace( '/[^A-Za-z0-9_-]/', '', (string) ( $raw['id'] ?? '' ) );
	if ( '' === $id ) {
		$id = 'r' . substr( md5( wp_json_encode( array( $direction, $level, $wc_kind, $wc_key, $odoo_model, $odoo_field ) ) . microtime() . wp_rand() ), 0, 12 );
	}

	return array(
		'id'         => $id,
		'enabled'    => ! empty( $raw['enabled'] ),
		'direction'  => $direction,
		'entity'     => erp7sync_fm_entity_for_level( $level ),
		'wc_level'   => $level,
		'wc_kind'    => $wc_kind,
		'wc_key'     => $wc_key,
		'odoo_model' => $odoo_model,
		// Odoo's own convention: fields added by users and Studio start with x_.
		'odoo_kind'  => 0 === strpos( $odoo_field, 'x_' ) ? 'custom' : 'standard',
		'odoo_field' => $odoo_field,
		'odoo_ttype' => sanitize_key( (string) ( $raw['odoo_ttype'] ?? '' ) ),
		'condition'  => erp7sync_fm_normalize_condition( $raw['condition'] ?? null ),
		'prefix'     => (string) $prefix,
		// Sent when Odoo's record is created, never when it is updated, so a
		// value people change in Odoo afterwards is not put back on every sync.
		// Rules saved before this existed have no such key and are sent every time.
		'create_only' => 'export' === $direction && in_array( $raw['create_only'] ?? false, array( true, 1, '1', 'yes', 'on', 'true' ), true ),
	);
}

/**
 * Clean a condition into the Shopify app's shape: {op, clauses[{path, cmp, value}]}.
 *
 * Accepts a single clause as well as the full shape, so a one-line editor can post one.
 *
 * @param mixed $raw Condition.
 * @return array|null
 */
function erp7sync_fm_normalize_condition( $raw ) {
	if ( ! is_array( $raw ) ) {
		return null;
	}
	$clauses = ( isset( $raw['clauses'] ) && is_array( $raw['clauses'] ) ) ? $raw['clauses'] : array( $raw );
	$ops     = erp7sync_fm_operators();
	$clean   = array();
	foreach ( $clauses as $clause ) {
		if ( ! is_array( $clause ) ) {
			continue;
		}
		$path = preg_replace( '/[^A-Za-z0-9_.:\-]/', '', (string) ( $clause['path'] ?? '' ) );
		if ( '' === $path ) {
			continue;
		}
		$cmp   = isset( $ops[ $clause['cmp'] ?? '' ] ) ? $clause['cmp'] : 'eq';
		$value = $clause['value'] ?? '';
		if ( 'in' === $cmp ) {
			$value = is_array( $value ) ? $value : explode( ',', (string) $value );
			$value = array_values( array_filter( array_map( 'trim', array_map( 'strval', $value ) ), 'strlen' ) );
		} elseif ( 'empty' === $cmp || 'not_empty' === $cmp ) {
			$value = '';
		} else {
			$value = sanitize_text_field( is_scalar( $value ) ? (string) $value : '' );
		}
		$clean[] = array(
			'path'  => $path,
			'cmp'   => $cmp,
			'value' => $value,
		);
	}
	if ( empty( $clean ) ) {
		return null;
	}
	return array(
		'op'      => 'or' === ( $raw['op'] ?? 'and' ) ? 'or' : 'and',
		'clauses' => $clean,
	);
}

/**
 * Every saved rule for a record type, enabled or not.
 *
 * The first read on a store that still has rules from the old mapping table
 * converts them, so nobody has to rebuild a working mapping.
 *
 * @param string $entity Record type. Only 'product' uses rules so far.
 * @return array[]
 */
function erp7sync_fm_get_rules( $entity = 'product' ) {
	$all = get_option( erp7sync_fm_option_name(), null );
	if ( null === $all ) {
		$all = erp7sync_fm_migrate_legacy();
	}
	$rules = ( is_array( $all ) && isset( $all[ $entity ] ) && is_array( $all[ $entity ] ) ) ? $all[ $entity ] : array();
	return array_values( array_filter( array_map( 'erp7sync_fm_normalize_rule', $rules ) ) );
}

/**
 * Replace the rules for a record type.
 *
 * @param string $entity Record type.
 * @param array  $rules  Rules as posted.
 * @return array[] The rules as saved.
 */
function erp7sync_fm_save_rules( $entity, array $rules ) {
	// Was hardcoded to 'product' while orders and customers had no editor: a
	// rule saved for either would have landed in the product bucket.
	$entity = erp7sync_fm_entity( $entity );
	$clean  = array();
	$seen   = array();
	foreach ( array_values( $rules ) as $i => $raw ) {
		$rule = erp7sync_fm_normalize_rule( $raw );
		if ( ! $rule ) {
			continue;
		}
		// A rule belongs to the bucket its own level names. Without this an
		// order rule posted to the product tab would be stored as a product
		// rule and then applied to products.
		if ( $rule['entity'] !== $entity ) {
			continue;
		}
		if ( isset( $seen[ $rule['id'] ] ) ) {
			$rule['id'] .= '-' . $i;
		}
		$seen[ $rule['id'] ] = true;
		$clean[]             = $rule;
	}
	$all            = get_option( erp7sync_fm_option_name(), array() );
	$all            = is_array( $all ) ? $all : array();
	$all[ $entity ] = $clean;
	update_option( erp7sync_fm_option_name(), $all, false );
	return $clean;
}

/**
 * Convert the old product mapping table into rules, once.
 *
 * An old "both ways" row becomes two rules; a fixed value stays export only;
 * the old table-wide switch becomes each rule's own.
 *
 * @return array All rules, keyed by record type.
 */
function erp7sync_fm_migrate_legacy() {
	$all = array();

	// All three record types, not products alone. Orders and customers had a
	// working mapping on the older cards before those cards were parked; a
	// merchant who set one up should find it here rather than rebuild it.
	foreach ( erp7sync_fm_entities() as $entity => $config ) {
		$legacy = function_exists( 'erp7sync_get_field_map' ) ? erp7sync_get_field_map( $entity ) : array();
		$on     = function_exists( 'erp7sync_field_map_enabled' ) && erp7sync_field_map_enabled( $entity );
		$level  = (string) array_key_first( $config['levels'] );
		$model  = $config['levels'][ $level ];
		$rules  = array();

		foreach ( $legacy as $i => $row ) {
			$source = $row['source'] ?? 'meta';
			$dir    = $row['direction'] ?? 'both';
			$dirs   = ( 'fixed' === $source ) ? array( 'export' ) : ( 'both' === $dir ? array( 'import', 'export' ) : array( $dir ) );
			foreach ( $dirs as $d ) {
				$rules[] = array(
					'id'         => 'legacy' . $entity . (int) $i . $d,
					'enabled'    => $on,
					'direction'  => $d,
					'wc_level'   => $level,
					'wc_kind'    => in_array( $source, array( 'acf', 'fixed' ), true ) ? $source : 'meta',
					'wc_key'     => $row['wc'] ?? '',
					'odoo_model' => $model,
					'odoo_field' => $row['odoo'] ?? '',
				);
			}
		}

		$all[ $entity ] = array_values( array_filter( array_map( 'erp7sync_fm_normalize_rule', $rules ) ) );
	}

	update_option( erp7sync_fm_option_name(), $all, false );
	return $all;
}

/**
 * Enabled product rules that apply to one direction, optionally narrowed.
 *
 * Nothing applies while the feature itself is switched off.
 *
 * @param string      $direction  'import' or 'export'.
 * @param string|null $wc_level   'product', 'variation' or null for both.
 * @param string|null $odoo_model 'product.template', 'product.product' or null.
 * @param bool|null   $media      true for media rules only, false to exclude them, null for all.
 * @return array[]
 */
function erp7sync_fm_active_rules( $direction, $wc_level = null, $odoo_model = null, $media = null ) {
	if ( ! function_exists( 'erp7sync_field_mapping_available' ) || ! erp7sync_field_mapping_available() ) {
		return array();
	}
	// The level names the entity, so the bucket to read follows from it. Asked
	// for everything, every bucket is searched — the model and level filters
	// below still keep a product rule away from an order.
	$entities = ( null === $wc_level )
		? array_keys( erp7sync_fm_entities() )
		: array( erp7sync_fm_entity_for_level( $wc_level ) );

	$rules = array();
	foreach ( $entities as $erp7sync_entity ) {
		$rules = array_merge( $rules, erp7sync_fm_get_rules( $erp7sync_entity ) );
	}

	$out = array();
	foreach ( $rules as $rule ) {
		if ( ! $rule['enabled'] || $rule['direction'] !== $direction ) {
			continue;
		}
		if ( null !== $wc_level && $rule['wc_level'] !== $wc_level ) {
			continue;
		}
		if ( null !== $odoo_model && $rule['odoo_model'] !== $odoo_model ) {
			continue;
		}
		if ( null !== $media && ( 'media' === $rule['wc_kind'] ) !== $media ) {
			continue;
		}
		$out[] = $rule;
	}
	return $out;
}

/**
 * Whether a rule's condition holds.
 *
 * A path reads the record the rule starts from: the WooCommerce product when
 * exporting, the Odoo record when importing. Prefix it with "wc." or "odoo." to
 * read the other one. Comparisons ignore case.
 *
 * @param array|null $condition      Normalized condition.
 * @param array      $context        ['wc' => array, 'odoo' => array], and
 *                                   'wc_entity' naming what the WooCommerce record is.
 * @param string     $default_source 'wc' or 'odoo'.
 * @return bool
 */
function erp7sync_fm_condition_met( $condition, array $context, $default_source ) {
	if ( ! is_array( $condition ) || empty( $condition['clauses'] ) ) {
		return true;
	}
	$results = array();
	foreach ( $condition['clauses'] as $clause ) {
		$path   = (string) $clause['path'];
		$source = $default_source;
		$parts  = explode( '.', $path, 2 );
		if ( 2 === count( $parts ) && in_array( $parts[0], array( 'wc', 'odoo' ), true ) ) {
			$source = $parts[0];
			$path   = $parts[1];
		}
		$data  = isset( $context[ $source ] ) && is_array( $context[ $source ] ) ? $context[ $source ] : array();
		$value = erp7sync_fm_path_value( $data, $path );
		if ( null === $value && 'wc' === $source ) {
			$value = erp7sync_fm_bare_meta_value( $data, $path, (string) ( $context['wc_entity'] ?? '' ) );
		}
		$results[] = erp7sync_fm_compare( $value, $clause['cmp'], $clause['value'] );
	}
	return 'or' === ( $condition['op'] ?? 'and' ) ? in_array( true, $results, true ) : ! in_array( false, $results, true );
}

/**
 * An order's custom field named in a condition without "meta." in front.
 *
 * People type the key as the order's Custom Fields box shows it, the way a
 * meta mapping names its field, and the condition then never matched: custom
 * fields sit under "meta". Only a name that is not one of the order's own
 * fields is looked up there, so "status" still means the order's status.
 * Product conditions are left as they were.
 *
 * @param array  $record WooCommerce record the condition reads.
 * @param string $path   Path as written in the condition.
 * @param string $entity Entity the record belongs to.
 * @return mixed|null
 */
function erp7sync_fm_bare_meta_value( array $record, $path, $entity ) {
	if ( 'order' !== $entity || ! isset( $record['meta'] ) || ! is_array( $record['meta'] ) ) {
		return null;
	}
	$first = explode( '.', (string) $path, 2 )[0];
	if ( in_array( $first, array( 'id', 'meta', 'items' ), true ) || isset( erp7sync_fm_standard_fields( 'order' )[ $first ] ) ) {
		return null;
	}
	return array_key_exists( $path, $record['meta'] ) ? $record['meta'][ $path ] : null;
}

/**
 * Value at a dot path, or null when the path does not exist.
 *
 * @param mixed  $data Record.
 * @param string $path Dot path; numeric segments index lists.
 * @return mixed
 */
function erp7sync_fm_path_value( $data, $path ) {
	foreach ( explode( '.', (string) $path ) as $segment ) {
		if ( is_array( $data ) && array_key_exists( $segment, $data ) ) {
			$data = $data[ $segment ];
		} elseif ( is_array( $data ) && ctype_digit( $segment ) && array_key_exists( (int) $segment, $data ) ) {
			$data = $data[ (int) $segment ];
		} else {
			return null;
		}
	}
	return $data;
}

/**
 * Compare a value with a condition's expectation.
 *
 * @param mixed  $actual   Value found at the path.
 * @param string $cmp      Operator.
 * @param mixed  $expected Expected value (list for 'in').
 * @return bool
 */
function erp7sync_fm_compare( $actual, $cmp, $expected ) {
	if ( 'empty' === $cmp ) {
		return erp7sync_fm_is_empty( $actual );
	}
	if ( 'not_empty' === $cmp ) {
		return ! erp7sync_fm_is_empty( $actual );
	}
	$candidates = erp7sync_fm_comparable( $actual );
	switch ( $cmp ) {
		case 'eq':
			return in_array( erp7sync_fm_lower( $expected ), $candidates, true );
		case 'neq':
			return ! in_array( erp7sync_fm_lower( $expected ), $candidates, true );
		case 'in':
			foreach ( (array) $expected as $one ) {
				if ( in_array( erp7sync_fm_lower( trim( (string) $one ) ), $candidates, true ) ) {
					return true;
				}
			}
			return false;
		case 'contains':
			return '' === (string) $expected || false !== strpos( implode( ',', $candidates ), erp7sync_fm_lower( $expected ) );
		case 'not_contains':
			return ! erp7sync_fm_compare( $actual, 'contains', $expected );
		case 'gt':
		case 'lt':
			// Numbers only: compared as text, "9" would be greater than "10".
			// A value that is not a number is neither greater nor less.
			if ( ! is_numeric( $expected ) ) {
				return false;
			}
			foreach ( $candidates as $one ) {
				if ( is_numeric( $one ) && ( 'gt' === $cmp ? (float) $one > (float) $expected : (float) $one < (float) $expected ) ) {
					return true;
				}
			}
			return false;
	}
	return false;
}

/**
 * Lower-cased string form of a scalar.
 *
 * @param mixed $value Scalar.
 * @return string
 */
function erp7sync_fm_lower( $value ) {
	return function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $value ) : strtolower( (string) $value );
}

/**
 * Whether a value counts as empty: null, '', false (Odoo's "not set") or [].
 *
 * @param mixed $value Value.
 * @return bool
 */
function erp7sync_fm_is_empty( $value ) {
	return null === $value || '' === $value || false === $value || array() === $value;
}

/**
 * Every string a value can be matched as.
 *
 * A many2one ([id, "Name"]) matches its id or its name; a list matches any
 * element; a number matches however it was written ("10", "10.00").
 *
 * @param mixed $value Value.
 * @return string[]
 */
function erp7sync_fm_comparable( $value ) {
	if ( null === $value ) {
		return array();
	}
	if ( is_bool( $value ) ) {
		return $value ? array( '1', 'true', 'yes' ) : array( '0', 'false', 'no', '' );
	}
	if ( is_array( $value ) ) {
		$out = array();
		foreach ( $value as $item ) {
			if ( is_scalar( $item ) || null === $item ) {
				$out = array_merge( $out, erp7sync_fm_comparable( $item ) );
			}
		}
		return array_values( array_unique( $out ) );
	}
	$out = array( erp7sync_fm_lower( $value ) );
	if ( is_numeric( $value ) ) {
		$out[] = (string) ( 0 + $value );
	}
	return array_values( array_unique( $out ) );
}

/**
 * Cast a WooCommerce value for an Odoo field type.
 *
 * Null means "do not send": a value that cannot become this type is skipped
 * rather than blanking what Odoo holds.
 *
 * @param mixed  $value WooCommerce value.
 * @param string $ttype Odoo field type; empty when unknown (rules from the old table).
 * @return mixed|null
 */
function erp7sync_fm_cast_for_odoo( $value, $ttype ) {
	if ( null === $value ) {
		return null;
	}
	if ( is_array( $value ) ) {
		$value = implode( ', ', array_map( 'strval', array_filter( $value, 'is_scalar' ) ) );
	}
	switch ( (string) $ttype ) {
		case 'boolean':
			return is_bool( $value ) ? $value : in_array( erp7sync_fm_lower( trim( (string) $value ) ), array( '1', 'true', 'yes', 'on' ), true );
		case 'integer':
			return is_numeric( $value ) ? (int) $value : null;
		case 'many2one':
			return ( is_numeric( $value ) && (int) $value > 0 ) ? (int) $value : null;
		case 'float':
		case 'monetary':
			return is_numeric( $value ) ? (float) $value : null;
		case 'many2many':
		case 'one2many':
			return null;
		case 'binary':
			return ( is_string( $value ) && '' !== $value ) ? $value : null;
		case '':
			return function_exists( 'erp7sync_normalise_mapped_value' ) ? erp7sync_normalise_mapped_value( $value ) : $value;
		default:
			if ( is_bool( $value ) ) {
				return $value ? '1' : '';
			}
			return '' === (string) $value ? null : (string) $value;
	}
}

/**
 * The WooCommerce side of a product as plain data, for conditions.
 *
 * @param WC_Product $product Product or variation.
 * @param bool       $with_parent Include the parent product of a variation.
 * @return array
 */
function erp7sync_fm_wc_record( $product, $with_parent = true ) {
	$erp7sync_entity = erp7sync_fm_object_entity( $product );
	if ( 'order' === $erp7sync_entity || 'customer' === $erp7sync_entity ) {
		return erp7sync_fm_wc_record_generic( $product, $erp7sync_entity );
	}
	if ( ! $product instanceof WC_Product ) {
		return array();
	}
	$names = static function ( $ids, $taxonomy ) {
		$out = array();
		foreach ( (array) $ids as $term_id ) {
			$term = get_term( (int) $term_id, $taxonomy );
			if ( $term && ! is_wp_error( $term ) ) {
				$out[] = $term->name;
			}
		}
		return $out;
	};
	$record = array(
		'id'                 => $product->get_id(),
		'type'               => $product->get_type(),
		'name'               => $product->get_name(),
		'slug'               => $product->get_slug(),
		'sku'                => $product->get_sku(),
		'status'             => $product->get_status(),
		'regular_price'      => $product->get_regular_price(),
		'sale_price'         => $product->get_sale_price(),
		'price'              => $product->get_price(),
		'weight'             => $product->get_weight(),
		'length'             => $product->get_length(),
		'width'              => $product->get_width(),
		'height'             => $product->get_height(),
		'stock_status'       => $product->get_stock_status(),
		'stock_quantity'     => $product->get_stock_quantity(),
		'featured'           => $product->get_featured(),
		'catalog_visibility' => $product->get_catalog_visibility(),
		'tax_class'          => $product->get_tax_class(),
		'shipping_class'     => $product->get_shipping_class(),
		'categories'         => $names( $product->get_category_ids(), 'product_cat' ),
		'tags'               => $names( $product->get_tag_ids(), 'product_tag' ),
		'attributes'         => array(),
		'meta'               => array(),
	);
	foreach ( $product->get_attributes() as $key => $attribute ) {
		if ( $attribute instanceof WC_Product_Attribute ) {
			$label = wc_attribute_label( $attribute->get_name() );
			$record['attributes'][ sanitize_title( $label ) ] = $attribute->is_taxonomy()
				? wc_get_product_terms( $product->get_id(), $attribute->get_name(), array( 'fields' => 'names' ) )
				: $attribute->get_options();
		} else {
			$record['attributes'][ sanitize_title( str_replace( 'pa_', '', (string) $key ) ) ] = $attribute;
		}
	}
	foreach ( $product->get_meta_data() as $meta ) {
		$data                             = $meta->get_data();
		$record['meta'][ $data['key'] ] = $data['value'];
	}
	if ( $with_parent && $product->is_type( 'variation' ) && $product->get_parent_id() ) {
		$parent = wc_get_product( $product->get_parent_id() );
		if ( $parent ) {
			$record['parent'] = erp7sync_fm_wc_record( $parent, false );
		}
	}
	return $record;
}

/**
 * The record a condition reads when the rule is about an order or a customer.
 *
 * Every standard field of that entity, plus its meta, under the same shape the
 * product record uses — so "billing_country eq DE" is written the same way
 * whichever tab the rule was made on.
 *
 * @param WC_Order|WC_Customer $object Order or customer.
 * @param string               $entity Its entity.
 * @return array
 */
function erp7sync_fm_wc_record_generic( $object, $entity ) {
	$record = array( 'id' => (int) $object->get_id(), 'meta' => array() );

	foreach ( erp7sync_fm_standard_fields( $entity ) as $key => $field ) {
		$value = erp7sync_fm_read_standard_generic( $object, $key );
		if ( null !== $value ) {
			$record[ $key ] = $value;
		}
	}

	if ( method_exists( $object, 'get_meta_data' ) ) {
		foreach ( $object->get_meta_data() as $meta ) {
			$data = $meta->get_data();
			if ( isset( $data['key'] ) ) {
				$record['meta'][ $data['key'] ] = $data['value'];
			}
		}
	}

	// The lines an order is made of, for conditions like "any line's SKU is X".
	if ( 'order' === $entity && $object instanceof WC_Order ) {
		$record['items'] = array();
		foreach ( $object->get_items() as $item ) {
			$erp7sync_product = method_exists( $item, 'get_product' ) ? $item->get_product() : null;
			$record['items'][] = array(
				'name'     => $item->get_name(),
				'quantity' => method_exists( $item, 'get_quantity' ) ? $item->get_quantity() : null,
				'sku'      => $erp7sync_product ? $erp7sync_product->get_sku() : '',
			);
		}
	}

	return $record;
}

/**
 * Every Odoo model an entity maps onto.
 *
 * @return string[]
 */
function erp7sync_fm_models() {
	$models = array();
	foreach ( erp7sync_fm_entities() as $erp7sync_config ) {
		foreach ( $erp7sync_config['levels'] as $erp7sync_model ) {
			$models[ $erp7sync_model ] = true;
		}
	}
	return array_keys( $models );
}

/**
 * Narrow a model name to one this plugin maps, defaulting to product.template.
 *
 * The picker and the catalog cache both take a model from a request, so the
 * name is checked against the entity table rather than trusted.
 *
 * @param string $model Candidate model.
 * @return string
 */
function erp7sync_fm_known_model( $model ) {
	$model = (string) $model;
	return in_array( $model, erp7sync_fm_models(), true ) ? $model : 'product.template';
}

/**
 * Which entity a WooCommerce object belongs to.
 *
 * WC_Order and WC_Customer are both WC_Data, like WC_Product, so meta, ids and
 * the CRUD getters work the same on all three. Only the handful of genuinely
 * product-shaped fields — categories, the gallery — need to know the difference.
 *
 * @param mixed $object WooCommerce object.
 * @return string 'product', 'order', 'customer', or '' when it is none of them.
 */
function erp7sync_fm_object_entity( $object ) {
	if ( $object instanceof WC_Order ) {
		return 'order';
	}
	if ( $object instanceof WC_Customer ) {
		return 'customer';
	}
	if ( $object instanceof WC_Product ) {
		return 'product';
	}
	return '';
}

/**
 * The id ACF wants for this object: a user needs the "user_123" form.
 *
 * @param mixed $object WooCommerce object.
 * @return int|string|null
 */
function erp7sync_fm_acf_target( $object ) {
	$id = method_exists( $object, 'get_id' ) ? (int) $object->get_id() : 0;
	if ( ! $id ) {
		return null;
	}
	return 'customer' === erp7sync_fm_object_entity( $object ) ? 'user_' . $id : $id;
}

/**
 * Read the WooCommerce value a rule exports.
 *
 * @param array      $rule    Normalized rule.
 * @param WC_Product $product Product or variation.
 * @return mixed|null Null when there is nothing to send.
 */
function erp7sync_fm_read_wc_value( array $rule, $product ) {
	$empty = static function ( $value ) {
		return ( null === $value || '' === $value || array() === $value ) ? null : $value;
	};
	switch ( $rule['wc_kind'] ) {
		case 'fixed':
			return $rule['wc_key'];
		case 'meta':
			return $empty( $product->get_meta( $rule['wc_key'], true ) );
		case 'acf':
			if ( ! function_exists( 'erp7sync_acf_active' ) || ! erp7sync_acf_active() ) {
				return null;
			}
			$erp7sync_target = erp7sync_fm_acf_target( $product );
			return null === $erp7sync_target ? null : $empty( get_field( $rule['wc_key'], $erp7sync_target ) );
		case 'standard':
			return erp7sync_fm_read_standard( $product, $rule['wc_key'] );
		case 'media':
			return erp7sync_fm_read_media_base64( $product, $rule['wc_key'] );
	}
	return null;
}

/**
 * Read a standard WooCommerce field.
 *
 * @param WC_Product $product Product or variation.
 * @param string     $key     Field key from erp7sync_fm_standard_fields().
 * @return mixed|null
 */
function erp7sync_fm_read_standard( $product, $key ) {
	if ( 'product' !== erp7sync_fm_object_entity( $product ) ) {
		return erp7sync_fm_read_standard_generic( $product, $key );
	}
	switch ( $key ) {
		case 'categories':
		case 'tags':
			$record = erp7sync_fm_wc_record( $product, false );
			return empty( $record[ $key ] ) ? null : implode( ', ', $record[ $key ] );
		case 'shipping_class':
			$slug = $product->get_shipping_class();
			return '' === $slug ? null : $slug;
		case 'featured':
			return (bool) $product->get_featured();
		case 'sold_individually':
			return (bool) $product->get_sold_individually();
	}
	$getter = 'get_' . $key;
	if ( ! is_callable( array( $product, $getter ) ) ) {
		return null;
	}
	$value = $product->{$getter}( 'edit' );
	return ( null === $value || '' === $value ) ? null : $value;
}

/**
 * Read a standard field off an order or a customer.
 *
 * Both are WC_Data, so the CRUD getter is the whole mechanism; the only thing
 * that needs saying is what an empty value is. A date is sent as Odoo expects
 * to read it rather than as a WC_DateTime nobody downstream can serialise.
 *
 * @param WC_Order|WC_Customer $object Order or customer.
 * @param string               $key    Field key.
 * @return mixed|null
 */
function erp7sync_fm_read_standard_generic( $object, $key ) {
	if ( 'role' === $key ) {
		$user = $object instanceof WC_Customer ? get_userdata( (int) $object->get_id() ) : null;
		return ( $user && ! empty( $user->roles ) ) ? (string) reset( $user->roles ) : null;
	}

	$getter = 'get_' . $key;
	if ( ! is_callable( array( $object, $getter ) ) ) {
		return null;
	}
	$value = $object->{$getter}( 'edit' );

	if ( $value instanceof WC_DateTime ) {
		return $value->date( 'Y-m-d H:i:s' );
	}
	if ( is_bool( $value ) ) {
		return $value;
	}
	return ( null === $value || '' === $value || array() === $value ) ? null : $value;
}

/**
 * Base64 of the image a media rule exports, or null.
 *
 * @param WC_Product $product Product or variation.
 * @param string     $target  featured, gallery or variation_image.
 * @return string|null
 */
function erp7sync_fm_read_media_base64( $product, $target ) {
	if ( 'gallery' === $target ) {
		$ids           = $product->get_gallery_image_ids();
		$attachment_id = empty( $ids ) ? 0 : (int) reset( $ids );
	} else {
		$attachment_id = (int) $product->get_image_id();
	}
	if ( ! $attachment_id ) {
		return null;
	}
	$file = get_attached_file( $attachment_id );
	if ( ! $file || ! is_readable( $file ) ) {
		return null;
	}
	/**
	 * Largest image, in bytes, a media rule sends to Odoo.
	 *
	 * @param int $bytes Default 5 MB.
	 */
	$max = (int) apply_filters( 'erp7sync_field_mapping_media_max_bytes', 5 * MB_IN_BYTES );
	if ( filesize( $file ) > $max ) {
		return null;
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local attachment file.
	$binary = file_get_contents( $file );
	return ( false === $binary || '' === $binary ) ? null : base64_encode( $binary );
}

/**
 * A copied value with its rule's prefix in front.
 *
 * Only for a text field, or one whose type is not known: a number, date or
 * relation with text in front of it is a value Odoo refuses. A value that is
 * empty stays empty, so the field is left alone rather than set to the prefix.
 *
 * @param mixed  $value  WooCommerce value.
 * @param string $prefix The rule's prefix.
 * @param string $ttype  Odoo field type.
 * @return mixed
 */
function erp7sync_fm_with_prefix( $value, $prefix, $ttype ) {
	if ( '' === (string) $prefix || null === $value || is_bool( $value ) || ! in_array( (string) $ttype, array( '', 'char', 'text', 'html' ), true ) ) {
		return $value;
	}
	if ( is_array( $value ) ) {
		$value = implode( ', ', array_map( 'strval', array_filter( $value, 'is_scalar' ) ) );
	}
	if ( ! is_scalar( $value ) || '' === (string) $value ) {
		return null;
	}
	return $prefix . $value;
}

/**
 * Odoo fields the export rules of one model and level send only when Odoo's
 * record is created.
 *
 * Every enabled create-only rule counts, whether or not its condition holds
 * for a given record: when the record exists the field is not written at all,
 * by any rule, so a second rule for the same field cannot put it back.
 *
 * @param string $odoo_model Odoo model.
 * @param string $wc_level   WooCommerce level.
 * @return string[]
 */
function erp7sync_fm_create_only_keys( $odoo_model, $wc_level ) {
	$keys = array();
	foreach ( erp7sync_fm_active_rules( 'export', $wc_level, $odoo_model ) as $rule ) {
		if ( ! empty( $rule['create_only'] ) ) {
			$keys[ $rule['odoo_field'] ] = true;
		}
	}
	return array_keys( $keys );
}

/**
 * Odoo values for the export rules of one model and level.
 *
 * @param WC_Product $product    Product or variation.
 * @param string     $odoo_model 'product.template' or 'product.product'.
 * @param string     $wc_level   'product' or 'variation'.
 * @return array<string,mixed> Odoo field => value.
 */
function erp7sync_fm_export_fields( $product, $odoo_model, $wc_level ) {
	if ( '' === erp7sync_fm_object_entity( $product ) ) {
		return array();
	}
	$rules = erp7sync_fm_active_rules( 'export', $wc_level, $odoo_model );
	if ( empty( $rules ) ) {
		return array();
	}
	$context = array(
		'wc'        => erp7sync_fm_wc_record( $product ),
		'wc_entity' => erp7sync_fm_object_entity( $product ),
	);
	$out = array();
	foreach ( $rules as $rule ) {
		// One Odoo field, one value: the first matching rule wins.
		if ( array_key_exists( $rule['odoo_field'], $out ) ) {
			continue;
		}
		if ( ! erp7sync_fm_condition_met( $rule['condition'], $context, 'wc' ) ) {
			continue;
		}
		$ttype = 'media' === $rule['wc_kind'] ? 'binary' : $rule['odoo_ttype'];
		$value = erp7sync_fm_with_prefix( erp7sync_fm_read_wc_value( $rule, $product ), $rule['prefix'] ?? '', $ttype );
		$value = erp7sync_fm_cast_for_odoo( $value, $ttype );
		if ( null !== $value ) {
			$out[ $rule['odoo_field'] ] = $value;
		}
	}
	return $out;
}

/**
 * Odoo fields an import has to read for its rules.
 *
 * Includes Odoo fields named in conditions. Media fields are base64 and are
 * read by the import extras step instead, never inside the import callback.
 *
 * @param string $odoo_model 'product.template' or 'product.product'.
 * @param bool   $media      true for the media rules' fields, false for the rest.
 * @return string[]
 */
function erp7sync_fm_import_fields( $odoo_model, $media = false ) {
	$fields = array();
	foreach ( erp7sync_fm_active_rules( 'import', null, $odoo_model, (bool) $media ) as $rule ) {
		$fields[ $rule['odoo_field'] ] = true;
		if ( is_array( $rule['condition'] ) ) {
			foreach ( $rule['condition']['clauses'] as $clause ) {
				$path = (string) $clause['path'];
				if ( 0 === strpos( $path, 'wc.' ) ) {
					continue;
				}
				$first = explode( '.', 0 === strpos( $path, 'odoo.' ) ? substr( $path, 5 ) : $path );
				$name  = preg_replace( '/[^a-z0-9_]/', '', strtolower( $first[0] ) );
				if ( '' !== $name ) {
					$fields[ $name ] = true;
				}
			}
		}
	}
	return array_keys( $fields );
}

/**
 * Apply the import rules of one model and level to a product or variation.
 *
 * Writes to the object; the caller saves it. A field Odoo did not return is
 * skipped, never blanked.
 *
 * @param WC_Product $product     Product or variation.
 * @param array      $odoo_record Odoo record as read.
 * @param string     $odoo_model  'product.template' or 'product.product'.
 * @param string     $wc_level    'product' or 'variation'.
 * @return int Rules applied.
 */
function erp7sync_fm_apply_import( $product, array $odoo_record, $odoo_model, $wc_level ) {
	if ( '' === erp7sync_fm_object_entity( $product ) ) {
		return 0;
	}
	$rules = erp7sync_fm_active_rules( 'import', $wc_level, $odoo_model, false );
	if ( empty( $rules ) ) {
		return 0;
	}
	$context = array(
		'odoo'      => $odoo_record,
		'wc'        => erp7sync_fm_wc_record( $product ),
		'wc_entity' => erp7sync_fm_object_entity( $product ),
	);
	$applied = 0;
	$filled  = array();
	foreach ( $rules as $rule ) {
		$slot = $rule['wc_kind'] . '|' . $rule['wc_key'];
		if ( isset( $filled[ $slot ] ) || ! array_key_exists( $rule['odoo_field'], $odoo_record ) ) {
			continue;
		}
		if ( ! erp7sync_fm_condition_met( $rule['condition'], $context, 'odoo' ) ) {
			continue;
		}
		if ( erp7sync_fm_write_wc_value( $rule, $product, $odoo_record[ $rule['odoo_field'] ] ) ) {
			$filled[ $slot ] = true;
			$applied++;
		}
	}
	return $applied;
}

/**
 * An Odoo value as WooCommerce stores it.
 *
 * @param mixed $value Odoo value.
 * @return mixed
 */
function erp7sync_fm_value_from_odoo( $value ) {
	// Odoo sends false for an empty field of any type.
	if ( false === $value || null === $value ) {
		return '';
	}
	if ( is_array( $value ) ) {
		// A binary field on Odoo 20 arrives as { content, size, filename }.
		if ( isset( $value['content'] ) && is_string( $value['content'] ) && array_key_exists( 'size', $value ) ) {
			return $value['content'];
		}
		// many2one arrives as [id, "Display name"]; the name is what a store shows.
		if ( 2 === count( $value ) && isset( $value[0], $value[1] ) && is_numeric( $value[0] ) && is_string( $value[1] ) ) {
			return $value[1];
		}
		return implode( ', ', array_map( 'strval', array_filter( $value, 'is_scalar' ) ) );
	}
	return $value;
}

/**
 * Write an imported value into WooCommerce.
 *
 * @param array      $rule    Normalized rule.
 * @param WC_Product $product Product or variation.
 * @param mixed      $raw     Odoo value.
 * @return bool Whether anything was written.
 */
function erp7sync_fm_write_wc_value( array $rule, $product, $raw ) {
	$value = erp7sync_fm_value_from_odoo( $raw );
	switch ( $rule['wc_kind'] ) {
		case 'meta':
			$product->update_meta_data( $rule['wc_key'], $value );
			return true;
		case 'acf':
			if ( ! function_exists( 'erp7sync_acf_active' ) || ! erp7sync_acf_active() ) {
				return false;
			}
			$erp7sync_target = erp7sync_fm_acf_target( $product );
			if ( null === $erp7sync_target ) {
				return false;
			}
			update_field( $rule['wc_key'], $value, $erp7sync_target );
			return true;
		case 'standard':
			return erp7sync_fm_write_standard( $product, $rule['wc_key'], $value );
	}
	// Media comes through the import extras step; a fixed value has no WooCommerce side.
	return false;
}

/**
 * Write a standard WooCommerce field.
 *
 * @param WC_Product $product Product or variation.
 * @param string     $key     Field key.
 * @param mixed      $value   Value as WooCommerce stores it.
 * @return bool
 */
function erp7sync_fm_write_standard( $product, $key, $value ) {
	if ( 'product' !== erp7sync_fm_object_entity( $product ) ) {
		return erp7sync_fm_write_standard_generic( $product, $key, $value );
	}
	try {
		switch ( $key ) {
			case 'categories':
			case 'tags':
				$ids = erp7sync_fm_term_ids( 'categories' === $key ? 'product_cat' : 'product_tag', $value );
				if ( 'categories' === $key ) {
					$product->set_category_ids( $ids );
				} else {
					$product->set_tag_ids( $ids );
				}
				return true;
			case 'shipping_class':
				$term = '' === (string) $value ? null : get_term_by( 'slug', sanitize_title( (string) $value ), 'product_shipping_class' );
				$product->set_shipping_class_id( ( $term && ! is_wp_error( $term ) ) ? (int) $term->term_id : 0 );
				return true;
			case 'featured':
			case 'sold_individually':
				$product->{'set_' . $key}( (bool) erp7sync_fm_cast_for_odoo( $value, 'boolean' ) );
				return true;
			case 'regular_price':
			case 'sale_price':
			case 'weight':
			case 'length':
			case 'width':
			case 'height':
				if ( '' !== (string) $value && ! is_numeric( $value ) ) {
					return false;
				}
				$product->{'set_' . $key}( '' === (string) $value ? '' : wc_format_decimal( $value ) );
				return true;
			case 'menu_order':
				$product->set_menu_order( (int) $value );
				return true;
			case 'low_stock_amount':
				$product->set_low_stock_amount( '' === (string) $value ? '' : (int) $value );
				return true;
			case 'status':
				$status = erp7sync_fm_lower( trim( (string) $value ) );
				if ( $product->is_type( 'variation' ) ) {
					if ( in_array( $status, array( '1', 'true', 'yes', 'enabled' ), true ) ) {
						$status = 'publish';
					} elseif ( in_array( $status, array( '0', 'false', 'no', 'disabled' ), true ) ) {
						$status = 'private';
					}
					$allowed = array( 'publish', 'private' );
				} else {
					$allowed = array( 'publish', 'draft', 'pending', 'private' );
				}
				if ( ! in_array( $status, $allowed, true ) ) {
					return false;
				}
				$product->set_status( $status );
				return true;
			case 'description':
			case 'short_description':
				$product->{'set_' . $key}( wp_kses_post( (string) $value ) );
				return true;
		}
		$setter = 'set_' . $key;
		if ( ! is_callable( array( $product, $setter ) ) ) {
			return false;
		}
		$product->{$setter}( is_scalar( $value ) ? (string) $value : '' );
		return true;
	} catch ( WC_Data_Exception $e ) {
		// A duplicate SKU, an invalid status: skip this field, keep the rest of the import.
		return false;
	}
}

/**
 * Write a standard field onto an order or a customer.
 *
 * Narrower than the product writer on purpose. An order status is the one field
 * with real consequences — it fires WooCommerce's own transition hooks, which
 * send customer email — so it is checked against the statuses this store
 * actually has, and `wc-` is accepted either way because Odoo holds it both
 * ways depending on who wrote the mapping.
 *
 * Nothing here saves. The caller saves once, after applying every rule, so one
 * import writes one row rather than one per mapped field.
 *
 * @param WC_Order|WC_Customer $object Order or customer.
 * @param string               $key    Field key.
 * @param mixed                $value  Value from Odoo.
 * @return bool
 */
function erp7sync_fm_write_standard_generic( $object, $key, $value ) {
	$fields = erp7sync_fm_standard_fields( erp7sync_fm_object_entity( $object ) );
	if ( ! isset( $fields[ $key ] ) || ! empty( $fields[ $key ]['read_only'] ) ) {
		return false;
	}

	try {
		if ( 'status' === $key && $object instanceof WC_Order ) {
			$status = erp7sync_fm_lower( trim( (string) $value ) );
			$status = 0 === strpos( $status, 'wc-' ) ? substr( $status, 3 ) : $status;
			if ( '' === $status || ! array_key_exists( 'wc-' . $status, wc_get_order_statuses() ) ) {
				return false;
			}
			$object->set_status( $status );
			return true;
		}

		$setter = 'set_' . $key;
		if ( ! is_callable( array( $object, $setter ) ) ) {
			return false;
		}

		if ( in_array( $key, array( 'date_paid', 'date_completed' ), true ) ) {
			$stamp = is_numeric( $value ) ? (int) $value : strtotime( (string) $value );
			$object->{$setter}( $stamp ? $stamp : null );
			return true;
		}

		$object->{$setter}( is_scalar( $value ) ? (string) $value : '' );
		return true;
	} catch ( WC_Data_Exception $e ) {
		// An address WooCommerce refuses, a status it does not have: skip the
		// field and let the rest of the import stand.
		return false;
	}
}

/**
 * Term ids for comma-separated names, creating terms that do not exist yet.
 *
 * @param string $taxonomy Taxonomy.
 * @param mixed  $value    Comma-separated names.
 * @return int[]
 */
function erp7sync_fm_term_ids( $taxonomy, $value ) {
	$ids = array();
	foreach ( array_filter( array_map( 'trim', explode( ',', (string) $value ) ), 'strlen' ) as $name ) {
		$term = get_term_by( 'name', $name, $taxonomy );
		if ( ! $term ) {
			$created = wp_insert_term( $name, $taxonomy );
			if ( is_wp_error( $created ) ) {
				continue;
			}
			$ids[] = (int) $created['term_id'];
			continue;
		}
		$ids[] = (int) $term->term_id;
	}
	return array_values( array_unique( $ids ) );
}

/**
 * Put an imported image where a media rule points.
 *
 * The image is uploaded once: the hash of what Odoo sent is kept per rule, and
 * the same image arriving again reuses its attachment.
 *
 * @param WC_Product $product Product or variation.
 * @param array      $rule    Normalized media rule.
 * @param mixed      $b64     Base64 from Odoo; false when Odoo has none.
 * @return bool|WP_Error Whether anything changed.
 */
function erp7sync_fm_set_media( $product, array $rule, $b64 ) {
	// Odoo 20 reads a binary field as { content, size, filename }; earlier
	// versions as a base64 string.
	$b64 = erp7sync_odoo_binary_base64( $b64 );
	// Odoo has no image here: leave whatever WooCommerce shows.
	if ( '' === $b64 ) {
		return false;
	}
	$meta_key = '_erp7sync_fm_media_' . substr( md5( $rule['id'] ), 0, 12 );
	$hash     = md5( $b64 );
	$previous = explode( '|', (string) $product->get_meta( $meta_key, true ) );
	$prev_att = isset( $previous[1] ) ? (int) $previous[1] : 0;

	if ( $previous[0] === $hash && $prev_att && get_post( $prev_att ) ) {
		$attachment_id = $prev_att;
	} else {
		$attachment_id = erp7sync_sideload_base64_image(
			$b64,
			'odoo-' . $rule['odoo_field'] . '-' . $product->get_id() . '.jpg',
			$product->get_id(),
			$product->get_name()
		);
		if ( is_wp_error( $attachment_id ) ) {
			return $attachment_id;
		}
	}

	if ( 'gallery' === $rule['wc_key'] ) {
		$ids = array_map( 'intval', $product->get_gallery_image_ids() );
		if ( $prev_att && $prev_att !== (int) $attachment_id ) {
			$ids = array_values( array_diff( $ids, array( $prev_att ) ) );
		}
		if ( ! in_array( (int) $attachment_id, $ids, true ) ) {
			$ids[] = (int) $attachment_id;
		}
		$product->set_gallery_image_ids( $ids );
	} else {
		$product->set_image_id( (int) $attachment_id );
	}
	$product->update_meta_data( $meta_key, $hash . '|' . (int) $attachment_id );
	return true;
}

/**
 * Import the media rules for one product, reading Odoo through a callback.
 *
 * Runs from the import extras step, never inside the import callback: media is
 * base64 and would make that callback too large for many servers.
 *
 * @param WC_Product $product     Parent product.
 * @param int        $template_id Odoo product.template ID.
 * @param callable   $read        function( string $model, array $domain, array $fields ): array|WP_Error.
 * @return true|WP_Error
 */
function erp7sync_fm_import_media( $product, $template_id, callable $read ) {
	$rules = erp7sync_fm_active_rules( 'import', null, null, true );
	if ( empty( $rules ) || ! $product instanceof WC_Product ) {
		return true;
	}
	$template_id = absint( $template_id );

	$by_model = array(
		'product.template' => array(),
		'product.product'  => array(),
	);
	foreach ( $rules as $rule ) {
		$by_model[ $rule['odoo_model'] ][] = $rule;
	}

	$apply = static function ( $target, array $rule, array $row ) {
		if ( ! erp7sync_fm_condition_met( $rule['condition'], array( 'odoo' => $row, 'wc' => erp7sync_fm_wc_record( $target ) ), 'odoo' ) ) {
			return false;
		}
		return erp7sync_fm_set_media( $target, $rule, $row[ $rule['odoo_field'] ] ?? false );
	};

	if ( ! empty( $by_model['product.template'] ) ) {
		$fields = array_values( array_unique( array_merge( array( 'id' ), wp_list_pluck( $by_model['product.template'], 'odoo_field' ) ) ) );
		$rows   = $read( 'product.template', array( array( 'id', '=', $template_id ) ), $fields );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		$row = ( is_array( $rows ) && isset( $rows[0] ) && is_array( $rows[0] ) ) ? $rows[0] : array();
		foreach ( $by_model['product.template'] as $rule ) {
			if ( 'product' !== $rule['wc_level'] ) {
				continue;
			}
			$result = $apply( $product, $rule, $row );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}
	}

	if ( ! empty( $by_model['product.product'] ) ) {
		$fields = array_values( array_unique( array_merge( array( 'id' ), wp_list_pluck( $by_model['product.product'], 'odoo_field' ) ) ) );
		$rows   = $read( 'product.product', array( array( 'product_tmpl_id', '=', $template_id ) ), $fields );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		$rows = is_array( $rows ) ? $rows : array();

		$variations = array();
		if ( $product->is_type( 'variable' ) ) {
			foreach ( $product->get_children() as $child_id ) {
				$odoo_variant = absint( get_post_meta( $child_id, '_odoo_variation_id', true ) );
				if ( $odoo_variant ) {
					$variations[ $odoo_variant ] = $child_id;
				}
			}
		}

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || empty( $row['id'] ) ) {
				continue;
			}
			foreach ( $by_model['product.product'] as $rule ) {
				if ( 'variation' === $rule['wc_level'] ) {
					if ( ! isset( $variations[ (int) $row['id'] ] ) ) {
						continue;
					}
					$variation = wc_get_product( $variations[ (int) $row['id'] ] );
					if ( ! $variation ) {
						continue;
					}
					$result = $apply( $variation, $rule, $row );
					if ( is_wp_error( $result ) ) {
						return $result;
					}
					if ( $result && $variation->get_changes() ) {
						$variation->save();
					} elseif ( $result ) {
						$variation->save_meta_data();
					}
				} elseif ( ! $product->is_type( 'variable' ) ) {
					// A simple product is its one variant.
					$result = $apply( $product, $rule, $row );
					if ( is_wp_error( $result ) ) {
						return $result;
					}
				}
			}
		}
	}

	if ( $product->get_changes() ) {
		$product->save();
	} else {
		$product->save_meta_data();
	}
	return true;
}

/**
 * The Odoo fields of one product model, for the field picker.
 *
 * @param string $model 'product.template' or 'product.product'.
 * @param string $mode  'cache' reads the cached list only (no Odoo call); 'load'
 *                      reads Odoo on a cache miss; 'refresh' always reads Odoo.
 * @return array|null {fields: list, binary: list, typesKnown: bool}, or null when unavailable.
 */
function erp7sync_fm_odoo_field_catalog( $model, $mode = 'cache' ) {
	// Any model an entity maps onto, not products alone — the picker on the
	// Orders tab reads sale.order, and Customers reads res.partner.
	$model = erp7sync_fm_known_model( $model );
	if ( 'cache' !== $mode && function_exists( 'erp7sync_get_odoo_fields' ) ) {
		erp7sync_get_odoo_fields( $model, 'refresh' === $mode );
	}
	if ( ! function_exists( 'erp7sync_odoo_fields_cache_key' ) ) {
		return null;
	}
	$cached      = get_transient( erp7sync_odoo_fields_cache_key( $model ) );
	$fingerprint = function_exists( 'erp7sync_odoo_connection_fingerprint' ) ? erp7sync_odoo_connection_fingerprint() : null;
	if ( ! is_array( $cached ) || empty( $cached['fields'] ) || ! is_array( $cached['fields'] )
		|| ( null !== $fingerprint && ( $cached['fingerprint'] ?? null ) !== $fingerprint ) ) {
		return null;
	}
	$types    = ( isset( $cached['types'] ) && is_array( $cached['types'] ) ) ? $cached['types'] : array();
	$writable = ( isset( $cached['writable'] ) && is_array( $cached['writable'] ) ) ? $cached['writable'] : array();
	$areas    = ( isset( $cached['areas'] ) && is_array( $cached['areas'] ) ) ? $cached['areas'] : array();
	$fields   = array();
	foreach ( $cached['fields'] as $name => $label ) {
		$fields[] = array(
			'name'     => (string) $name,
			'label'    => (string) $label,
			'ttype'    => (string) ( $types[ $name ] ?? '' ),
			'writable' => ! array_key_exists( $name, $writable ) || (bool) $writable[ $name ],
			'group'    => (string) ( $areas[ $name ] ?? '' ),
		);
	}
	$binary = array();
	foreach ( (array) ( $cached['binary'] ?? array() ) as $name => $label ) {
		$binary[] = array(
			'name'     => (string) $name,
			'label'    => (string) $label,
			'ttype'    => 'binary',
			'writable' => true,
			'group'    => '',
		);
	}
	return array(
		'fields'     => $fields,
		'binary'     => $binary,
		'typesKnown' => isset( $cached['types'] ),
	);
}

/**
 * Custom field keys already used on products or variations, for suggestions.
 *
 * WooCommerce's own keys and this plugin's sync markers are left out: those
 * are standard fields or bookkeeping, not something to map.
 *
 * @param string $level 'product' or 'variation'.
 * @return string[]
 */
function erp7sync_fm_wc_meta_keys( $level = 'product' ) {
	// Orders and customers keep their meta somewhere else entirely: an order in
	// its own table under HPOS, a customer in usermeta. Each has its own reader.
	if ( 'order' === $level ) {
		return erp7sync_fm_order_meta_keys();
	}
	if ( 'customer' === $level ) {
		return erp7sync_fm_user_meta_keys();
	}

	$post_type = 'variation' === $level ? 'product_variation' : 'product';
	$cache_key = 'erp7sync_fm_meta_keys_' . $post_type;
	$cached    = get_transient( $cache_key );
	if ( is_array( $cached ) ) {
		return $cached;
	}
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cached below for ten minutes.
	$keys = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT DISTINCT pm.meta_key FROM {$wpdb->postmeta} pm
			 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
			 WHERE p.post_type = %s
			 ORDER BY pm.meta_key
			 LIMIT 600",
			$post_type
		)
	);
	$skip = array(
		'_edit_lock', '_edit_last', '_wp_old_slug', '_wp_old_date', '_thumbnail_id', '_product_image_gallery',
		'_price', '_regular_price', '_sale_price', '_sale_price_dates_from', '_sale_price_dates_to', '_sku',
		'_global_unique_id', '_stock', '_stock_status', '_manage_stock', '_backorders', '_low_stock_amount',
		'_weight', '_length', '_width', '_height', '_visibility', '_featured', '_tax_status', '_tax_class',
		'_downloadable', '_virtual', '_downloadable_files', '_download_limit', '_download_expiry',
		'_product_attributes', '_default_attributes', '_product_version', '_wc_average_rating',
		'_wc_review_count', '_wc_rating_count', 'total_sales', '_sold_individually', '_purchase_note',
		'_crosssell_ids', '_upsell_ids', '_variation_description', '_children', '_product_url', '_button_text',
	);
	$out = array();
	foreach ( (array) $keys as $key ) {
		$key = (string) $key;
		if ( in_array( $key, $skip, true ) || 0 === strpos( $key, '_erp7sync_' ) || 0 === strpos( $key, '_odoo_' )
			|| 0 === strpos( $key, 'attribute_' ) || 0 === strpos( $key, '_transient' ) ) {
			continue;
		}
		$out[] = $key;
	}
	$out = array_slice( $out, 0, 300 );
	set_transient( $cache_key, $out, 10 * MINUTE_IN_SECONDS );
	return $out;
}

/**
 * Custom field keys already on this store's orders.
 *
 * Reads the HPOS meta table when the store is on HPOS and postmeta when it is
 * not, so the suggestions match where the orders actually live. The plugin's
 * own bookkeeping keys are left out: they are not for a merchant to map.
 *
 * @return string[]
 */
function erp7sync_fm_order_meta_keys() {
	$cached = get_transient( 'erp7sync_fm_meta_keys_order' );
	if ( is_array( $cached ) ) {
		return $cached;
	}

	global $wpdb;
	$hpos  = $wpdb->prefix . 'wc_orders_meta';
	$table = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $hpos ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

	if ( $table ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from $wpdb->prefix, checked above.
		$keys = $wpdb->get_col( "SELECT DISTINCT meta_key FROM `{$hpos}` ORDER BY meta_key LIMIT 600" );
	} else {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$keys = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT pm.meta_key FROM {$wpdb->postmeta} pm
				 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				 WHERE p.post_type = %s
				 ORDER BY pm.meta_key
				 LIMIT 600",
				'shop_order'
			)
		);
	}

	$out = erp7sync_fm_filter_meta_keys( $keys, array( '_billing_', '_shipping_', '_order_', '_customer_', '_payment_', '_recorded_', '_cart_', '_download_', '_new_order_email_sent', '_edit_lock', '_edit_last' ) );
	set_transient( 'erp7sync_fm_meta_keys_order', $out, 10 * MINUTE_IN_SECONDS );
	return $out;
}

/**
 * Custom field keys already on this store's customers.
 *
 * @return string[]
 */
function erp7sync_fm_user_meta_keys() {
	$cached = get_transient( 'erp7sync_fm_meta_keys_user' );
	if ( is_array( $cached ) ) {
		return $cached;
	}

	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$keys = $wpdb->get_col( "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} ORDER BY meta_key LIMIT 600" );

	$out = erp7sync_fm_filter_meta_keys(
		$keys,
		array( 'billing_', 'shipping_', 'wp_', $wpdb->prefix, 'session_tokens', 'nickname', 'rich_editing', 'syntax_highlighting', 'comment_shortcuts', 'admin_color', 'use_ssl', 'show_admin_bar_front', 'locale', 'dismissed_wp_pointers', 'last_update', 'wc_last_active', 'closedpostboxes_', 'metaboxhidden_', 'meta-box-order_', 'screen_layout_', 'manageedit-' )
	);
	set_transient( 'erp7sync_fm_meta_keys_user', $out, 10 * MINUTE_IN_SECONDS );
	return $out;
}

/**
 * Drop the keys a merchant has no business mapping, and cap the list.
 *
 * @param array    $keys     Raw meta keys.
 * @param string[] $prefixes Prefixes, or exact keys, to leave out.
 * @return string[]
 */
function erp7sync_fm_filter_meta_keys( $keys, array $prefixes ) {
	$out = array();
	foreach ( (array) $keys as $key ) {
		$key = (string) $key;
		if ( '' === $key || 0 === strpos( $key, '_erp7sync_' ) || 0 === strpos( $key, '_odoo_' ) || 0 === strpos( $key, '_transient' ) ) {
			continue;
		}
		foreach ( $prefixes as $prefix ) {
			if ( $key === $prefix || 0 === strpos( $key, $prefix ) ) {
				continue 2;
			}
		}
		$out[] = $key;
	}
	return array_slice( $out, 0, 300 );
}

/**
 * Everything the Field mapping editor needs, printed once as JSON.
 *
 * @return array
 */
function erp7sync_fm_ui_config( $entity = 'product' ) {
	$td         = 'erp7-solutions-sync-for-odoo-and-woocommerce';
	$entity     = erp7sync_fm_entity( $entity );
	$entities   = erp7sync_fm_entities();
	$levels     = array_keys( $entities[ $entity ]['levels'] );
	$acf_active = function_exists( 'erp7sync_acf_active' ) && erp7sync_acf_active();
	$catalogs   = array();
	foreach ( array_values( $entities[ $entity ]['levels'] ) as $model ) {
		$catalog = erp7sync_fm_odoo_field_catalog( $model, 'cache' );
		if ( null !== $catalog && ! empty( $catalog['typesKnown'] ) ) {
			$catalog['status']  = 'ready';
			$catalogs[ $model ] = $catalog;
		}
	}

	return array(
		'entity'         => $entity,
		'levels'         => $levels,
		'models'         => $entities[ $entity ]['levels'],
		'rules'          => erp7sync_fm_get_rules( $entity ),
		'standardFields' => array_combine( $levels, array_map( 'erp7sync_fm_standard_fields', $levels ) ),
		'mediaTargets'   => array_combine( $levels, array_map( 'erp7sync_fm_media_targets', $levels ) ),
		'operators'      => erp7sync_fm_operators(),
		'acfActive'      => $acf_active,
		'acfFields'      => ( $acf_active && 'product' === $entity && function_exists( 'erp7sync_get_acf_product_fields' ) ) ? (object) erp7sync_get_acf_product_fields() : (object) array(),
		'metaKeys'       => array_combine( $levels, array_map( 'erp7sync_fm_wc_meta_keys', $levels ) ),
		'odooCatalogs'   => (object) $catalogs,
		'strings'        => array(
			'loadFailed'           => __( 'The field mapping editor could not start. Reload the page.', $td ),
			'enabled'              => __( 'Enabled', $td ),
			'off'                  => __( 'Off', $td ),
			'dirImport'            => __( 'Odoo → WooCommerce', $td ),
			'dirExport'            => __( 'WooCommerce → Odoo', $td ),
			'kindBadge'            => array(
				'standard' => __( 'Standard', $td ),
				'meta'     => __( 'Custom field', $td ),
				'acf'      => __( 'ACF field', $td ),
				'media'    => __( 'Media', $td ),
				'fixed'    => __( 'Fixed value', $td ),
			),
			'badgeVariation'       => __( 'WooCommerce variation', $td ),
			'badgeOdooCustom'      => __( 'Odoo custom', $td ),
			'edit'                 => __( 'Edit', $td ),
			'remove'               => __( 'Remove', $td ),
			'newMapping'           => __( 'New mapping', $td ),
			'editMapping'          => __( 'Edit mapping', $td ),
			'done'                 => __( 'Done', $td ),
			'cancel'               => __( 'Cancel', $td ),
			'discard'              => __( 'Discard', $td ),
			'syncDirection'        => __( 'Sync direction', $td ),
			'wcLevel'              => __( 'WooCommerce level', $td ),
			'levelProduct'         => __( 'Product', $td ),
			'levelVariation'       => __( 'Product variation', $td ),
			// Keyed by level and by model, so the editor can label whichever
			// entity it was opened for without a branch per record type.
			'levelLabels'          => array(
				'product'   => __( 'Product', $td ),
				'variation' => __( 'Product variation', $td ),
				'order'     => __( 'Order', $td ),
				'customer'  => __( 'Customer', $td ),
			),
			'modelLabels'          => array(
				'product.template' => __( 'Template (product.template)', $td ),
				'product.product'  => __( 'Variant (product.product)', $td ),
				'sale.order'       => __( 'Sale order (sale.order)', $td ),
				'res.partner'      => __( 'Contact (res.partner)', $td ),
			),
			'wcFieldType'          => __( 'WooCommerce field type', $td ),
			'kindStandard'         => __( 'Standard fields', $td ),
			'kindMeta'             => __( 'Custom fields (meta)', $td ),
			'kindAcf'              => __( 'ACF fields', $td ),
			'kindMedia'            => __( 'Product media', $td ),
			'hasMedia'             => ! empty( array_filter( array_combine( $levels, array_map( 'erp7sync_fm_media_targets', $levels ) ) ) ),
			'kindFixed'            => __( 'Fixed value (export only)', $td ),
			'wcField'              => __( 'WooCommerce field', $td ),
			'mediaTarget'          => __( 'WooCommerce media target', $td ),
			'acfField'             => __( 'ACF field', $td ),
			'fixedValue'           => __( 'Fixed value', $td ),
			'fixedPlaceholder'     => __( 'e.g. 2 or Online store', $td ),
			'fixedHelp'            => __( 'Sent with every record, or only with those that meet the condition below. For a field that points to another Odoo record, type that record\'s ID.', $td ),
			'prefix'               => __( 'Prefix (optional)', $td ),
			'prefixHelp'           => __( 'Put in front of the value for a text field in Odoo, for example WRC- before the order number. Nothing is sent when the value is empty.', $td ),
			/* translators: %s: the text put in front of the value, e.g. "WRC-" */
			'prefixTag'            => __( 'Prefix: %s', $td ),
			'createOnly'           => __( 'Only when the record is created in Odoo', $td ),
			'createOnlyHelp'       => __( 'Not sent again when the record is updated, so a change made in Odoo stays. No rule writes this Odoo field on an update.', $td ),
			'badgeCreateOnly'      => __( 'On create only', $td ),
			'conditionMatch'       => __( 'Apply when', $td ),
			'matchAll'             => __( 'All conditions are met', $td ),
			'matchAny'             => __( 'Any condition is met', $td ),
			'joinAnd'              => _x( 'and', 'joins two field mapping conditions', $td ),
			'joinOr'               => _x( 'or', 'joins two field mapping conditions', $td ),
			'addCondition'         => __( 'Add condition', $td ),
			'removeCondition'      => __( 'Remove condition', $td ),
			'metaKey'              => __( 'Custom field key', $td ),
			'odooModel'            => __( 'Odoo model', $td ),
			'modelTemplate'        => __( 'Template (product.template)', $td ),
			'modelVariant'         => __( 'Variant (product.product)', $td ),
			'odooFieldType'        => __( 'Odoo field type', $td ),
			'odooKindStandard'     => __( 'Default fields', $td ),
			'odooKindCustom'       => __( 'Custom fields (x_*)', $td ),
			'odooField'            => __( 'Odoo field', $td ),
			'odooImageField'       => __( 'Odoo image field', $td ),
			'loadingFields'        => __( 'Loading fields from Odoo…', $td ),
			'fieldsUnavailable'    => __( 'The Odoo field list is not available right now. Type the technical field name, or refresh.', $td ),
			'refreshFields'        => __( 'Refresh Odoo fields', $td ),
			'importOnly'           => __( 'import only', $td ),
			'notFoundInOdoo'       => __( 'not found in Odoo', $td ),
			'noCustomFields'       => __( 'No custom fields on this model', $td ),
			'noFields'             => __( 'No fields of this type', $td ),
			'selectPlaceholder'    => __( 'Select…', $td ),
			'emptySlot'            => __( '—', $td ),
			'odoo'                 => __( 'Odoo', $td ),
			'wooCommerce'          => __( 'WooCommerce', $td ),
			'to'                   => __( 'to', $td ),
			'optionalCondition'    => __( 'Apply only when a condition is met', $td ),
			'conditionPath'        => __( 'Field path', $td ),
			'operator'             => __( 'Operator', $td ),
			'value'                => __( 'Value', $td ),
			'valuesCommaSeparated' => __( 'Values (comma-separated)', $td ),
			'conditionHelpImport'  => __( 'Paths read the Odoo record, for example categ_id or x_studio_channel. Start with wc. to read the WooCommerce product instead.', $td ),
			'conditionHelpExport'  => __( 'Paths read the WooCommerce product, for example categories, tags, attributes.color or meta._brand.', $td ),
			/* translators: %s: condition, e.g. "categories in list Chairs, Desks" */
			'conditionLabel'       => __( 'Condition: %s', $td ),
			'emptyRules'           => __( 'No field mappings yet. Products sync their standard fields as usual.', $td ),
			'addAnotherHint'       => __( 'Choose both fields in the open mapping before adding another.', $td ),
			'addMapping'           => __( 'Add mapping', $td ),
			'unsaved'              => __( 'You have unsaved changes.', $td ),
			'discardChanges'       => __( 'Discard changes', $td ),
			'save'                 => __( 'Save mapping', $td ),
			'preview'              => __( 'Preview', $td ),
			'saving'               => __( 'Saving…', $td ),
			'saved'                => __( 'Mapping saved successfully.', $td ),
			'saveFailed'           => __( 'The mapping could not be saved. Try again.', $td ),
			'leaveWarning'         => __( 'You have unsaved field mapping changes.', $td ),
		),
	);
}
