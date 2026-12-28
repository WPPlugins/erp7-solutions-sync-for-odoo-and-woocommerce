<?php
/**
 * Helper functions
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Build a custom table name (prefix + sanitized suffix).
 *
 * Callers that interpolate into SQL must wrap with esc_sql() so Plugin Check
 * can see the escaping at the assignment site.
 *
 * @param string $suffix Table suffix after $wpdb->prefix (e.g. 'odoo_logs').
 * @return string
 */
function erp7sync_db_table( $suffix ) {
	global $wpdb;
	$suffix = preg_replace( '/[^a-zA-Z0-9_]/', '', (string) $suffix );
	// Filterable so the test runner can give the suites a log table of their
	// own (tests/bootstrap.php); whatever comes back is held to a table name.
	$table = (string) apply_filters( 'erp7sync_db_table', $wpdb->prefix . $suffix, $suffix );
	return preg_replace( '/[^a-zA-Z0-9_]/', '', $table );
}

/**
 * Prefixed post/user/order meta keys (with legacy _odoo_* aliases for reads).
 *
 * @return array<string,string> New key => legacy key.
 */
function erp7sync_meta_key_map() {
	return array(
		'_erp7sync_product_id'            => '_odoo_product_id',
		'_erp7sync_synced'                => '_odoo_synced',
		'_erp7sync_synced_date'           => '_odoo_synced_date',
		'_erp7sync_imported'              => '_odoo_imported',
		'_erp7sync_import_source'         => '_odoo_import_source',
		'_erp7sync_imported_from_order_id'=> '_odoo_imported_from_order_id',
		'_erp7sync_order_id'              => '_odoo_order_id',
		'_erp7sync_customer_id'           => '_odoo_customer_id',
		'_erp7sync_variation_id'          => '_odoo_variation_id',
		'_erp7sync_sale_line_id'          => '_odoo_sale_line_id',
		'_erp7sync_sync_error'            => '_odoo_sync_error',
		'_erp7sync_sync_error_date'       => '_odoo_sync_error_date',
		'_erp7sync_invoice_id'            => '_odoo_invoice_id',
		'_erp7sync_previous_status'       => '_odoo_previous_status',
		'_erp7sync_status_before_save'    => '_odoo_status_before_save',
		'_erp7sync_syncing'               => '_odoo_syncing',
		'_erp7sync_refund_id'             => '_odoo_refund_id',
		'_erp7sync_refund_sync_error'     => '_odoo_refund_sync_error',
		'_erp7sync_refund_synced'         => '_odoo_refund_synced',
		'_erp7sync_refund_synced_date'    => '_odoo_refund_synced_date',
	);
}

/**
 * Resolve a meta key to the current erp7sync-prefixed key.
 *
 * @param string $key Requested key (new or legacy).
 * @return string
 */
function erp7sync_normalize_meta_key( $key ) {
	$key = (string) $key;
	$map = erp7sync_meta_key_map();
	if ( isset( $map[ $key ] ) ) {
		return $key;
	}
	$flip = array_flip( $map );
	if ( isset( $flip[ $key ] ) ) {
		return $flip[ $key ];
	}
	return $key;
}

/**
 * Legacy alias for a normalized meta key, if any.
 *
 * @param string $key Normalized or raw key.
 * @return string Empty if none.
 */
function erp7sync_legacy_meta_key( $key ) {
	$key = erp7sync_normalize_meta_key( $key );
	$map = erp7sync_meta_key_map();
	return isset( $map[ $key ] ) ? $map[ $key ] : '';
}

/**
 * Get post meta with erp7sync prefix + legacy _odoo_* fallback.
 *
 * @param int    $post_id Post ID.
 * @param string $key     Meta key (new or legacy).
 * @param bool   $single  Single value.
 * @return mixed
 */
function erp7sync_get_post_meta( $post_id, $key, $single = true ) {
	$new_key = erp7sync_normalize_meta_key( $key );
	$value   = get_post_meta( $post_id, $new_key, $single );
	if ( ( $single && '' !== $value && false !== $value && null !== $value ) || ( ! $single && ! empty( $value ) ) ) {
		return $value;
	}
	$legacy = erp7sync_legacy_meta_key( $new_key );
	if ( $legacy ) {
		return get_post_meta( $post_id, $legacy, $single );
	}
	return $value;
}

/**
 * Update post meta using erp7sync-prefixed key (writes new key only).
 *
 * @param int    $post_id Post ID.
 * @param string $key     Meta key (new or legacy).
 * @param mixed  $value   Value.
 * @return int|bool
 */
function erp7sync_update_post_meta( $post_id, $key, $value ) {
	return update_post_meta( $post_id, erp7sync_normalize_meta_key( $key ), $value );
}

/**
 * Get user meta with erp7sync prefix + legacy fallback.
 *
 * @param int    $user_id User ID.
 * @param string $key     Meta key.
 * @param bool   $single  Single value.
 * @return mixed
 */
function erp7sync_get_user_meta( $user_id, $key, $single = true ) {
	$new_key = erp7sync_normalize_meta_key( $key );
	$value   = get_user_meta( $user_id, $new_key, $single );
	if ( ( $single && '' !== $value && false !== $value && null !== $value ) || ( ! $single && ! empty( $value ) ) ) {
		return $value;
	}
	$legacy = erp7sync_legacy_meta_key( $new_key );
	if ( $legacy ) {
		return get_user_meta( $user_id, $legacy, $single );
	}
	return $value;
}

/**
 * Update user meta using erp7sync-prefixed key.
 *
 * @param int    $user_id User ID.
 * @param string $key     Meta key.
 * @param mixed  $value   Value.
 * @return int|bool
 */
function erp7sync_update_user_meta( $user_id, $key, $value ) {
	return update_user_meta( $user_id, erp7sync_normalize_meta_key( $key ), $value );
}

/**
 * Get product/post meta with erp7sync prefix + legacy fallback.
 *
 * @param int|WC_Product $product Product object or post ID.
 * @param string         $key     Meta key.
 * @param bool           $single  Single value.
 * @return mixed
 */
function erp7sync_get_product_meta( $product, $key, $single = true ) {
	$product_id = is_object( $product ) && method_exists( $product, 'get_id' ) ? (int) $product->get_id() : absint( $product );
	if ( $product_id <= 0 ) {
		return $single ? '' : array();
	}
	return erp7sync_get_post_meta( $product_id, $key, $single );
}

/**
 * Update product/post meta using erp7sync-prefixed key.
 *
 * @param int|WC_Product $product Product object or post ID.
 * @param string         $key     Meta key.
 * @param mixed          $value   Meta value.
 * @return int|bool
 */
function erp7sync_update_product_meta( $product, $key, $value ) {
	$product_id = is_object( $product ) && method_exists( $product, 'get_id' ) ? (int) $product->get_id() : absint( $product );
	if ( $product_id <= 0 ) {
		return false;
	}
	return erp7sync_update_post_meta( $product_id, $key, $value );
}

/**
 * Whether an order export run is currently marked in progress.
 *
 * Backed by a TTL transient so a crashed export cannot wedge the flag on
 * forever (the old non-expiring option required a manual reset).
 *
 * @return bool
 */
function erp7sync_order_export_running() {
	return (bool) get_transient( 'erp7sync_order_export_running' );
}

/**
 * Mark an order export run as started/finished.
 *
 * Call with true again from long-running work to refresh the TTL.
 *
 * @param bool $running Whether an export is in progress.
 */
/**
 * Keep a working export's flag alive.
 *
 * The flag is a transient with a 30-minute life, which is shorter than a real
 * export: a 3,800-order run passed the half hour and the flag simply expired.
 * The widget stopped showing the run, the Orders tab read "not running", and
 * the five-minute idle rule then cleared the run's counters — all while orders
 * were still going out.
 *
 * Deliberately not erp7sync_set_order_export_running( true ): that treats a
 * missing flag as the start of a new run and resets the run's console log.
 *
 * @return void
 */
function erp7sync_touch_order_export_running() {
	set_transient( 'erp7sync_order_export_running', 1, 30 * MINUTE_IN_SECONDS );
}

function erp7sync_set_order_export_running( $running ) {
	if ( $running ) {
		// Only a not-running -> running transition starts a new run. This is
		// also called mid-run to refresh the TTL, and resetting the console
		// log there would wipe the run's history every few seconds.
		if ( ! get_transient( 'erp7sync_order_export_running' ) && function_exists( 'erp7sync_sync_log_reset' ) ) {
			erp7sync_sync_log_reset( 'order_export' );
		}
		set_transient( 'erp7sync_order_export_running', 1, 30 * MINUTE_IN_SECONDS );
	} else {
		delete_transient( 'erp7sync_order_export_running' );
	}
}

/**
 * Registry of long-running sync flows.
 *
 * One entry per user-visible operation. The three realtime variants (product
 * export, inventory sync, realtime product import) share a single set of
 * options and are discriminated at read time by erp7sync_realtime_sync_type,
 * so they collapse into one dynamic entry.
 *
 * @return array<string, array>
 */
function erp7sync_sync_flows() {
	return array(
		'order_export'    => array(
			'label'      => __( 'Order export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'flag'       => 'erp7sync_order_export_running',
			'flag_type'  => 'transient',
			'prefix'     => 'erp7sync_order_export',
			'queue_type' => 'order_export',
		),
		'order_import'    => array(
			'label'      => __( 'Order import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'flag'       => 'erp7sync_order_import_running',
			'flag_type'  => 'option',
			'prefix'     => 'erp7sync_order_import',
			'queue_type' => 'order_import',
		),
		'product_import'  => array(
			'label'      => __( 'Product import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'flag'       => 'erp7sync_product_import_running',
			'flag_type'  => 'option',
			'prefix'     => 'erp7sync_product_import',
			'queue_type' => 'product_import',
		),
		'product_import_extras' => array(
			'label'      => __( 'Importing media', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'flag'       => 'erp7sync_product_import_extras_running',
			'flag_type'  => 'option',
			'prefix'     => 'erp7sync_product_import_extras',
			'queue_type' => 'product_import_extras',
		),
		'customer_export' => array(
			'label'      => __( 'Customer export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'flag'       => 'erp7sync_customer_export_running',
			'flag_type'  => 'option',
			'prefix'     => 'erp7sync_customer_export',
			'queue_type' => 'customer_export',
		),
		// Absent from this registry until now, which is why a customer import
		// reported nothing anywhere: the global sync widget and every progress
		// panel read this list. The queue rows were always there to count.
		'customer_import' => array(
			'label'      => __( 'Customer import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'flag'       => 'erp7sync_customer_import_running',
			'flag_type'  => 'option',
			'prefix'     => 'erp7sync_customer_import',
			'queue_type' => 'customer_import',
		),
		'realtime_sync'   => array(
			'label'      => __( 'Product sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'flag'       => 'erp7sync_realtime_sync_running',
			'flag_type'  => 'option',
			'prefix'     => 'erp7sync_realtime_sync',
			'queue_type' => '', // Depends on erp7sync_realtime_sync_type; resolved at run time.
		),
	);
}

/**
 * Where this store's notifications should go.
 *
 * Everything the service sends about the account — the welcome mail, payment
 * problems, subscription changes — went to WordPress's own admin email, which
 * on plenty of stores is one person's inbox, or a no-reply address nobody
 * reads. The Notification email field overrides it; left empty, nothing
 * changes and the admin email is still used.
 *
 * Applied to what this plugin sends AND to what it tells the connector to
 * send, so one field covers both sides.
 *
 * @return string An email address; never empty unless the site has none.
 */
function erp7sync_notification_email() {
	$settings = get_option( 'erp7sync_integration_settings', array() );
	$custom   = is_array( $settings ) ? trim( (string) ( $settings['notification_email'] ?? '' ) ) : '';
	if ( '' !== $custom && is_email( $custom ) ) {
		return sanitize_email( $custom );
	}
	return sanitize_email( (string) get_option( 'admin_email' ) );
}

/**
 * Whether the invoice settings ask for an invoice at this order status.
 *
 * @param string     $status   WooCommerce status, with or without the wc- prefix.
 * @param array|null $settings Unified settings; read from the option when null.
 * @return string '' when an invoice is wanted, otherwise why it is not.
 */
function erp7sync_invoice_wanted_for_status( $status, $settings = null ) {
	if ( null === $settings ) {
		$settings = get_option( 'erp7sync_integration_settings', array() );
	}
	if ( ! is_array( $settings ) || 'yes' !== ( $settings['order_export_invoice'] ?? 'no' ) ) {
		return 'disabled';
	}

	$statuses = $settings['order_invoice_create_for'] ?? array();
	if ( ! is_array( $statuses ) || empty( $statuses ) ) {
		return 'no_statuses';
	}

	// A status is written both ways: "completed" on the order, "wc-completed" in
	// the saved settings. Match either, from either side.
	$plain = ( 0 === strpos( (string) $status, 'wc-' ) ) ? substr( (string) $status, 3 ) : (string) $status;
	if ( in_array( $plain, $statuses, true ) || in_array( 'wc-' . $plain, $statuses, true ) ) {
		return '';
	}

	return 'status_not_selected';
}

/**
 * Pay the Odoo invoice an order already has, when its new status says so.
 *
 * "Mark invoice paid" for a status (Completed, say) was only ever applied
 * while creating the invoice. An order is usually invoiced first (on
 * Processing) and completed later, and by then the invoice existed — so the
 * status change found it and did nothing, and the invoice stayed unpaid in
 * Odoo (QA BUG-08). The connector pays an existing invoice when asked, so
 * this asks.
 *
 * @param WC_Order $order  Order.
 * @param string   $status New status, with or without the wc- prefix.
 * @return array { paid: bool, reason: string }
 */
function erp7sync_pay_existing_invoice_for_status( $order, $status ) {
	if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
		return array( 'paid' => false, 'reason' => 'no_order' );
	}
	if ( 'yes' === erp7sync_get_order_meta( $order, '_erp7sync_imported', true ) ) {
		return array( 'paid' => false, 'reason' => 'imported_from_odoo' );
	}
	if ( absint( erp7sync_get_order_meta( $order, '_erp7sync_invoice_id', true ) ) < 1 ) {
		return array( 'paid' => false, 'reason' => 'no_invoice' );
	}
	if ( 'yes' === erp7sync_get_order_meta( $order, '_erp7sync_invoice_paid', true ) ) {
		return array( 'paid' => false, 'reason' => 'already_paid' );
	}
	$odoo_order_id = absint( erp7sync_get_order_meta( $order, '_erp7sync_order_id', true ) );
	if ( ! $odoo_order_id ) {
		return array( 'paid' => false, 'reason' => 'not_in_odoo' );
	}

	$settings = get_option( 'erp7sync_integration_settings', array() );
	$settings = is_array( $settings ) ? $settings : array();
	if ( 'yes' !== ( $settings['order_mark_invoice_paid'] ?? 'no' ) ) {
		return array( 'paid' => false, 'reason' => 'mark_paid_off' );
	}
	$raw = (string) $status;
	if ( 0 === strpos( $raw, 'wc-' ) ) {
		$raw = substr( $raw, 3 );
	}
	$listed = false;
	foreach ( array( 'order_invoice_paid_for_statuses', 'order_invoice_in_payment_for_statuses' ) as $key ) {
		$list = isset( $settings[ $key ] ) && is_array( $settings[ $key ] ) ? $settings[ $key ] : array();
		if ( in_array( 'wc-' . $raw, $list, true ) || in_array( $raw, $list, true ) ) {
			$listed = true;
			break;
		}
	}
	if ( ! $listed ) {
		return array( 'paid' => false, 'reason' => 'status_not_marked_paid' );
	}

	if ( ! class_exists( 'ERP7Sync_API' ) ) {
		return array( 'paid' => false, 'reason' => 'no_api' );
	}
	$backend = ( new ERP7Sync_API() )->get_backend();
	if ( ! $backend || ! method_exists( $backend, 'pay_existing_invoice' ) ) {
		return array( 'paid' => false, 'reason' => 'backend_cannot_pay' );
	}
	$result = $backend->pay_existing_invoice( $order, $odoo_order_id );
	if ( is_wp_error( $result ) ) {
		$order->add_order_note(
			sprintf(
				/* translators: %s: reason */
				__( 'The Odoo invoice could not be marked paid: %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				$result->get_error_message()
			)
		);
		return array( 'paid' => false, 'reason' => $result->get_error_code() );
	}

	erp7sync_update_order_meta( $order, '_erp7sync_invoice_paid', 'yes' );
	$order->add_order_note( __( 'Payment registered on the Odoo invoice.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
	return array( 'paid' => true, 'reason' => 'paid' );
}

/**
 * Invoice an order that has just been exported to Odoo.
 *
 * Invoicing lived in two places, and every export missed both. The plugin's own
 * export path invoices as it creates the sale order, but nothing uses it now:
 * exports go to the connector (POST /orders/sync), which creates the sale order
 * and knows nothing about invoices. The only other route was a later status
 * change, which fires solely when an order ALREADY in Odoo moves between two
 * exportable statuses — so an order exported while Completed, which is most of
 * them, never invoiced at all. A store that ticked "Export Invoice" got sale
 * orders and no invoices, silently, with nothing in the log to say why.
 *
 * So invoice here, at the one moment every path passes through: an export that
 * came back with an Odoo order id. The work itself is unchanged — it is the
 * same create_invoice_for_order() the status-change path calls, which asks the
 * connector to drive Odoo's own invoicing wizard, honours the invoice date and
 * payment settings, and stores the invoice id.
 *
 * Never throws and never fails the export: an order that reached Odoo has
 * synced, whatever the accounting step then says.
 *
 * @param WC_Order|int $order         Order, or its id.
 * @param int|string   $odoo_order_id Odoo sale order id; read from the order when omitted.
 * @return array{invoiced:bool,reason:string}
 */
function erp7sync_invoice_exported_order( $order, $odoo_order_id = 0 ) {
	if ( ! $order instanceof WC_Order ) {
		$order = wc_get_order( $order );
	}
	if ( ! $order instanceof WC_Order ) {
		return array( 'invoiced' => false, 'reason' => 'no_order' );
	}

	$odoo_order_id = absint( $odoo_order_id );
	if ( ! $odoo_order_id ) {
		$odoo_order_id = absint( erp7sync_get_order_meta( $order, '_erp7sync_order_id', true ) );
	}
	if ( ! $odoo_order_id ) {
		return array( 'invoiced' => false, 'reason' => 'not_in_odoo' );
	}

	// Orders that came FROM Odoo are invoiced there; the settings page says so.
	if ( 'yes' === erp7sync_get_order_meta( $order, '_erp7sync_imported', true ) ) {
		return array( 'invoiced' => false, 'reason' => 'imported_from_odoo' );
	}

	// Already invoiced — by an earlier export, a status change, or a retry of
	// this same job. Asking again would be a second invoice for one order.
	if ( absint( erp7sync_get_order_meta( $order, '_erp7sync_invoice_id', true ) ) > 0 ) {
		return array( 'invoiced' => false, 'reason' => 'already_invoiced' );
	}

	$status = $order->get_status();
	$wanted = erp7sync_invoice_wanted_for_status( $status );
	if ( '' !== $wanted ) {
		return array( 'invoiced' => false, 'reason' => $wanted );
	}

	$logger = class_exists( 'ERP7Sync_Logger' ) ? new ERP7Sync_Logger() : null;

	if ( ! class_exists( 'ERP7Sync_API' ) ) {
		return array( 'invoiced' => false, 'reason' => 'no_api' );
	}

	try {
		$backend = ( new ERP7Sync_API() )->get_backend();
		if ( ! $backend || ! method_exists( $backend, 'create_invoice_for_order' ) ) {
			if ( $logger ) {
				$logger->warning( sprintf( erp7sync_log_text( 'Order %d: invoicing is not supported by this Odoo backend' ), $order->get_id() ), 'order' );
			}
			return array( 'invoiced' => false, 'reason' => 'backend_cannot_invoice' );
		}

		$result = $backend->create_invoice_for_order( $order, $odoo_order_id, $status );
		if ( is_wp_error( $result ) ) {
			// Odoo refusing is an answer, not a failure of the export: a product
			// invoiced on delivered quantities cannot be invoiced until it ships.
			if ( $logger ) {
				$logger->warning(
					sprintf( erp7sync_log_text( 'Order #%1$s: no invoice created — %2$s' ), $order->get_order_number(), $result->get_error_message() ),
					'order'
				);
			}
			return array( 'invoiced' => false, 'reason' => $result->get_error_code() );
		}
	} catch ( Exception $e ) {
		if ( $logger ) {
			$logger->error( sprintf( erp7sync_log_text( 'Order %1$d: invoicing failed — %2$s' ), $order->get_id(), $e->getMessage() ), 'order' );
		}
		return array( 'invoiced' => false, 'reason' => 'exception' );
	}

	return array( 'invoiced' => true, 'reason' => '' );
}

/**
 * Queue types whose sync is running right now.
 *
 * The queue clean-up leaves these alone. It deleted finished rows older than
 * two hours whatever was running, so an import longer than that shrank in the
 * widget as it went: a 20,000 product run read 12,074/14,454.
 *
 * @return string[]
 */
function erp7sync_running_queue_types() {
	$types = array();
	foreach ( erp7sync_sync_flows() as $key => $config ) {
		if ( ! erp7sync_sync_flow_running( $key ) ) {
			continue;
		}
		$type = 'realtime_sync' === $key ? erp7sync_realtime_queue_type() : (string) $config['queue_type'];
		if ( '' !== $type ) {
			$types[] = $type;
		}
	}
	// Still being started: the IDs are being queued and the flag is not set yet.
	if ( erp7sync_product_import_preparing() ) {
		$types[] = 'product_import';
	}
	return array_values( array_unique( $types ) );
}

/**
 * Whether a product import is still being started.
 *
 * Starting a run reads every product ID from Odoo and queues them, and only
 * then marks the run as running — on a large catalogue that is a long wait in
 * which no other admin page knew anything had started. The request that starts
 * the run sets this marker first and removes it when it returns.
 *
 * @return bool
 */
function erp7sync_product_import_preparing() {
	return (bool) get_transient( 'erp7sync_product_import_preparing' );
}

/**
 * Which realtime sync is still being started, if any.
 *
 * The Product sync and Import Inventories/Prices buttons collect their products
 * and queue a row for each before they set the realtime flag. The request that
 * starts the run sets this marker first and removes it when it ends.
 *
 * @return string 'products', 'inventory', 'media', or '' when none is starting.
 */
function erp7sync_realtime_sync_preparing() {
	$type = get_transient( 'erp7sync_realtime_sync_preparing' );
	return in_array( $type, array( 'products', 'inventory', 'media' ), true ) ? $type : '';
}

/**
 * Mark a run as preparing, and clear the console it is about to write to.
 *
 * Collecting what a run will work on happens before anything is queued, and
 * the console was only cleared once queueing had succeeded. A run that was
 * stopped — or that never finished collecting — therefore left the previous
 * run's lines on screen beneath a bar reading 0%, which reads as a run already
 * well under way rather than one that has not started. The lines are cleared
 * here instead, at the first moment there is a new run to speak for.
 *
 * @param string $type Realtime run type: products | inventory | media.
 * @return void
 */
function erp7sync_begin_realtime_preparing( $type ) {
	$type = in_array( $type, array( 'products', 'inventory', 'media' ), true ) ? $type : 'products';
	set_transient( 'erp7sync_realtime_sync_preparing', $type, 10 * MINUTE_IN_SECONDS );

	// A new run is a new answer. Whatever stopped the last one — a plan that
	// did not cover it, since upgraded — must not keep explaining this one.
	if ( function_exists( 'erp7sync_set_sync_blocked_reason' ) ) {
		foreach ( array( 'product_import', 'product_export', 'inventory_sync' ) as $erp7sync_flow ) {
			erp7sync_set_sync_blocked_reason( $erp7sync_flow, '' );
		}
	}

	$notes = array(
		'media'     => __( 'Collecting products to import images for…', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'inventory' => __( 'Collecting products to sync stock and price for…', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'products'  => __( 'Collecting products from Odoo…', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
	);
	update_option(
		'erp7sync_realtime_sync_logs',
		array(
			array(
				'time'    => current_time( 'mysql' ),
				'message' => $notes[ $type ],
				'type'    => 'info',
			),
		),
		false
	);
	update_option( 'erp7sync_realtime_sync_processed', 0, false );
	update_option( 'erp7sync_realtime_sync_failed', 0, false );
	update_option( 'erp7sync_realtime_sync_count', 0, false );
	update_option( 'erp7sync_realtime_sync_remaining', 0, false );
}

/**
 * Whether a given flow is currently running.
 *
 * @param string $flow Flow key from erp7sync_sync_flows().
 * @return bool
 */
function erp7sync_sync_flow_running( $flow ) {
	$flows = erp7sync_sync_flows();
	if ( ! isset( $flows[ $flow ] ) ) {
		return false;
	}
	$config = $flows[ $flow ];
	$flagged = 'transient' === $config['flag_type']
		? (bool) get_transient( $config['flag'] )
		: (bool) get_option( $config['flag'], false );

	// The flag alone is not evidence. WP_Background_Process calls complete()
	// whenever the queue looks empty at that instant, and with a worker holding
	// the last batch in memory that can happen mid-run — clearing the flag while
	// the sync carries on. Observed live: running='1' with 809 items left, then
	// running='' seven minutes later with 604 still to go.
	//
	// Undetected, that let a second run start on top of a live one: a 2,234
	// product catalogue once had 12,386 items queued against it.
	//
	// So a pending batch counts as running whatever the flag says.
	if ( ! $flagged && 'realtime_sync' !== $flow && ! empty( $config['queue_type'] ) && class_exists( 'ERP7Sync_Api_Queue' ) ) {
		// A flag is a single option or a transient with a lifetime; the rows are
		// the work itself. An order export outlived its 30-minute flag and
		// vanished from the widget while it was still sending orders.
		$erp7sync_queue = new ERP7Sync_Api_Queue();
		if ( method_exists( $erp7sync_queue, 'count_live_work' ) && (int) $erp7sync_queue->count_live_work( $config['queue_type'] ) > 0 ) {
			return true;
		}
	}

	if ( ! $flagged && 'realtime_sync' === $flow ) {
		if ( erp7sync_background_batches_pending( 'odoo_wc_realtime_sync' ) > 0 ) {
			return true;
		}
		// Rows still in flight on the run's API queue are running too. The start
		// buttons already refuse on them, so reading the flag alone left the widget
		// showing nothing while the buttons said a sync was running.
		//
		// In flight, not merely present. Rows a dead run abandoned used to keep
		// this true for ever, so once the watchdog had cleared the run flag the
		// buttons went on refusing anyway and the merchant had no way to start a
		// sync at all — the one thing left to try when the schedule has stopped
		// working. erp7sync_queue_work_in_progress() decides it on movement.
		$erp7sync_rt_queue = function_exists( 'erp7sync_realtime_queue_type' ) ? erp7sync_realtime_queue_type() : '';
		return '' !== $erp7sync_rt_queue && erp7sync_queue_work_in_progress( $erp7sync_rt_queue );
	}

	return $flagged;
}

/**
 * Count queued ITEMS (not batches) for a WP_Background_Process action.
 *
 * A batch is an array of items, so batch count says "is anything left" but not
 * "how much". Progress needs the item count — and it is the only honest source:
 * the erp7sync_realtime_sync_processed option accumulates across runs, so it
 * cannot be compared against a per-run total without reporting nonsense.
 *
 * @param string $action Background process action id.
 * @return int Items still queued across all batches.
 */
function erp7sync_background_items_pending( $action ) {
	global $wpdb;

	$action = preg_replace( '/[^a-z0-9_]/i', '', (string) $action );
	if ( '' === $action ) {
		return 0;
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live state.
	$rows = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT option_value FROM {$wpdb->options} WHERE option_name LIKE %s",
			$wpdb->esc_like( 'wp_' . $action . '_batch_' ) . '%'
		)
	);

	$items = 0;
	foreach ( (array) $rows as $row ) {
		$data = maybe_unserialize( $row );
		if ( is_array( $data ) ) {
			$items += count( $data );
		}
	}

	return $items;
}

/**
 * Delete every queued batch of a WP_Background_Process action.
 *
 * WP_Background_Process::cancel_process() deletes one batch. A run that was
 * queued several times over — the scheduled stock run once stacked eight full
 * catalogues — kept working through the rest after Stop.
 *
 * @param string $action Background process action id, e.g. 'odoo_wc_realtime_sync'.
 * @return int Batches deleted.
 */
function erp7sync_delete_background_batches( $action ) {
	global $wpdb;

	$action = preg_replace( '/[^a-z0-9_]/i', '', (string) $action );
	if ( '' === $action ) {
		return 0;
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live state.
	$names = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
			$wpdb->esc_like( 'wp_' . $action . '_batch_' ) . '%'
		)
	);
	foreach ( (array) $names as $name ) {
		delete_option( $name );
	}
	return count( (array) $names );
}

/**
 * Count queued batches for a WP_Background_Process action.
 *
 * The batches are the work itself, stored as `wp_{action}_batch_*` options, so
 * they are the honest answer to "is this still going?" — unlike a status flag,
 * which is a single option several call sites write to.
 *
 * @param string $action Background process action id, e.g. 'odoo_wc_realtime_sync'.
 * @return int Number of pending batch rows.
 */
function erp7sync_background_batches_pending( $action ) {
	global $wpdb;

	$action = preg_replace( '/[^a-z0-9_]/i', '', (string) $action );
	if ( '' === $action ) {
		return 0;
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live state; caching would defeat the point.
	return (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s",
			$wpdb->esc_like( 'wp_' . $action . '_batch_' ) . '%'
		)
	);
}

/**
 * Items of a queue type still waiting to finish.
 *
 * Counts pending BY STATUS so rows in retry backoff still count as outstanding.
 * Use this to decide "is this flow busy?" rather than trusting a running flag:
 * flags are single options shared by several flows and have proven easy to
 * clear by accident, which let a second run start on top of a live one and
 * double-queue every item.
 *
 * @param string $queue_type One of the ERP7Sync_Api_Queue::TYPE_* values.
 * @return int Rows queued, in flight, or awaiting a webhook.
 */
function erp7sync_queue_outstanding( $queue_type ) {
	if ( ! $queue_type || ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
		return 0;
	}
	$queue = new ERP7Sync_Api_Queue();
	$total = 0;
	foreach ( array(
		ERP7Sync_Api_Queue::STATUS_PENDING,
		ERP7Sync_Api_Queue::STATUS_PROCESSING,
		ERP7Sync_Api_Queue::STATUS_AWAITING_WEBHOOK,
		ERP7Sync_Api_Queue::STATUS_WEBHOOK_RECEIVED,
	) as $status ) {
		$total += (int) $queue->count_by_status( $queue_type, $status );
	}
	return $total;
}

/**
 * Whether a queue type's outstanding rows are still work in progress.
 *
 * erp7sync_queue_outstanding() answers "are there rows", which is a different
 * question. A row that never finishes keeps that count above zero for ever — a
 * callback that never arrived, rows left in flight when a flow was switched
 * off, a worker killed between reserving and reporting — and everything that
 * reads the count as "this flow is busy" then waits on a run that will never
 * end. That is how one row silenced a store's hourly inventory and price sync
 * for five days: the stall watchdog returned early on the count, so the run
 * flag it exists to clear stayed set, and both the inventory sync and the
 * product sync logged "already running" every hour with nothing on any screen
 * saying why.
 *
 * So this asks whether the queue is MOVING, by two independent signals, either
 * of which means the work is live:
 *
 *  - Something happened on this type recently. The newest of created_at,
 *    available_at, reserved_at and processed_at across every row of the type,
 *    finished ones included, is the last time the queue did anything at all. A
 *    run grinding through 20,000 pending rows queued hours ago sets
 *    processed_at on each row it finishes, so it still reads as live even
 *    though every row still waiting is old.
 *  - The outstanding set changed since the previous pass. This covers a flow
 *    whose rows are deleted rather than marked when they finish, where no
 *    timestamp survives to prove the work happened. It also means the first
 *    look after any change always reads as live: a wedge is only ever declared
 *    by a second look that finds the queue identical.
 *
 * Only a queue that fails both — untouched for the whole window, and the same
 * rows as last time — stops counting as in progress. Callers that then finalise
 * a run keep their own protections on top; see reconcile_stalled_realtime_run().
 *
 * @param string $queue_type One of the ERP7Sync_Api_Queue::TYPE_* values.
 * @return bool True while the type has work that counts as in progress.
 */
function erp7sync_queue_work_in_progress( $queue_type ) {
	global $wpdb;

	$queue_type = sanitize_text_field( (string) $queue_type );
	if ( '' === $queue_type || ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
		return false;
	}

	// Spelled out as ERP7Sync_Api_Queue spells it, so the two can never read
	// different tables.
	$table = $wpdb->prefix . 'odoo_api_queue';

	// One pass over the type's rows for both signals: the outstanding set as a
	// signature, and the last time anything on the type moved. The (type,
	// status) index covers the filter, and this runs once per dispatcher pass
	// per flow — the four count queries it replaces cost more.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live queue state; caching would defeat the point.
	$row = $wpdb->get_row(
		$wpdb->prepare(
			"SELECT
				SUM( CASE WHEN status IN (%s, %s, %s, %s) THEN 1 ELSE 0 END ) AS rows_out,
				SUM( CASE WHEN status IN (%s, %s, %s, %s) THEN attempts ELSE 0 END ) AS tries,
				MAX( CASE WHEN status IN (%s, %s, %s, %s) THEN id ELSE 0 END ) AS top_id,
				MAX( GREATEST( created_at, available_at, COALESCE( reserved_at, created_at ), COALESCE( processed_at, created_at ) ) ) AS last_moved
			FROM {$table} WHERE type = %s",
			ERP7Sync_Api_Queue::STATUS_PENDING,
			ERP7Sync_Api_Queue::STATUS_PROCESSING,
			ERP7Sync_Api_Queue::STATUS_AWAITING_WEBHOOK,
			ERP7Sync_Api_Queue::STATUS_WEBHOOK_RECEIVED,
			ERP7Sync_Api_Queue::STATUS_PENDING,
			ERP7Sync_Api_Queue::STATUS_PROCESSING,
			ERP7Sync_Api_Queue::STATUS_AWAITING_WEBHOOK,
			ERP7Sync_Api_Queue::STATUS_WEBHOOK_RECEIVED,
			ERP7Sync_Api_Queue::STATUS_PENDING,
			ERP7Sync_Api_Queue::STATUS_PROCESSING,
			ERP7Sync_Api_Queue::STATUS_AWAITING_WEBHOOK,
			ERP7Sync_Api_Queue::STATUS_WEBHOOK_RECEIVED,
			$queue_type
		),
		ARRAY_A
	);

	$outstanding = is_array( $row ) ? (int) $row['rows_out'] : 0;
	if ( $outstanding < 1 ) {
		// Nothing waiting, so nothing to remember about it either.
		erp7sync_forget_queue_progress( $queue_type );
		return false;
	}

	// Signal one: has anything on this type moved inside the window.
	//
	// Generous on purpose. A row may legitimately sit untouched while the
	// connector works its own queue against Odoo's rate limit, and the flows
	// that time such a row out allow it fifteen minutes before they do. The
	// window has to be comfortably longer than that, or this would call a run
	// dead while the service is still working on it. Filterable for a store
	// with an unusually slow connector, never below fifteen minutes.
	$window = (int) apply_filters( 'erp7sync_queue_wedged_seconds', 30 * MINUTE_IN_SECONDS, $queue_type );
	$window = max( 15 * MINUTE_IN_SECONDS, $window );

	// Site-local wall clock: the queue's datetime columns are written with
	// current_time( 'mysql' ), and a UTC comparison here would be wrong by the
	// site's offset in whichever direction the offset runs.
	$now        = strtotime( current_time( 'mysql' ) );
	$last_moved = ( is_array( $row ) && ! empty( $row['last_moved'] ) ) ? (int) strtotime( (string) $row['last_moved'] ) : 0;
	if ( $last_moved > 0 && ( $now - $last_moved ) < $window ) {
		erp7sync_remember_queue_progress( $queue_type, $row );
		return true;
	}

	// Signal two: did the outstanding set change since the last look. A row
	// reserved, retried, finished or added moves at least one of the three.
	$signature = sprintf( '%d:%d:%d', $outstanding, (int) $row['tries'], (int) $row['top_id'] );
	$known     = get_option( 'erp7sync_queue_progress', array() );
	$known     = is_array( $known ) ? $known : array();
	$previous  = isset( $known[ $queue_type ] ) ? (string) $known[ $queue_type ] : '';

	erp7sync_remember_queue_progress( $queue_type, $row, $signature );

	// An unrecognised queue has not been watched yet, so there is nothing to
	// compare against and no basis for calling it dead.
	return '' === $previous || $previous !== $signature;
}

/**
 * Record a queue type's outstanding set, for the next pass to compare against.
 *
 * Written only when it has changed: erp7sync_queue_work_in_progress() is asked
 * several times per request on some screens, and an option write per call would
 * be pure cost.
 *
 * @param string      $queue_type Queue type.
 * @param array|null  $row        Aggregate row from erp7sync_queue_work_in_progress().
 * @param string      $signature  Pre-computed signature, when the caller has one.
 * @return void
 */
function erp7sync_remember_queue_progress( $queue_type, $row, $signature = '' ) {
	if ( '' === $signature ) {
		if ( ! is_array( $row ) ) {
			return;
		}
		$signature = sprintf( '%d:%d:%d', (int) $row['rows_out'], (int) $row['tries'], (int) $row['top_id'] );
	}

	$known = get_option( 'erp7sync_queue_progress', array() );
	$known = is_array( $known ) ? $known : array();
	if ( isset( $known[ $queue_type ] ) && (string) $known[ $queue_type ] === $signature ) {
		return;
	}
	$known[ $queue_type ] = $signature;
	update_option( 'erp7sync_queue_progress', $known, false );
}

/**
 * Drop what was remembered about a queue type that has nothing outstanding.
 *
 * Without this the next run of that flow would be compared against the set the
 * last run ended with, and a first batch that happened to match it would read
 * as a queue that had not moved.
 *
 * @param string $queue_type Queue type.
 * @return void
 */
function erp7sync_forget_queue_progress( $queue_type ) {
	$known = get_option( 'erp7sync_queue_progress', array() );
	if ( ! is_array( $known ) || ! isset( $known[ $queue_type ] ) ) {
		return;
	}
	unset( $known[ $queue_type ] );
	update_option( 'erp7sync_queue_progress', $known, false );
}

/**
 * Products linked to Odoo by variant id but missing their template id.
 *
 * Order-line auto-creation records only the product.product id, because that is
 * what sale.order.line needs. Inventory sync reads product.template, so those
 * products are invisible to it — see erp7sync_backfill_odoo_template_ids().
 *
 * @param int $limit Maximum rows to return; 0 for the count only.
 * @return array{count:int, items:array<int,int>} WooCommerce id => Odoo variant id.
 */
function erp7sync_find_products_missing_template_id( $limit = 0 ) {
	global $wpdb;

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off maintenance scan over the plugin's own meta.
	$count = (int) $wpdb->get_var(
		"SELECT COUNT(*) FROM {$wpdb->posts} p
		JOIN {$wpdb->postmeta} v ON v.post_id = p.ID AND v.meta_key = '_odoo_variation_id'
		LEFT JOIN {$wpdb->postmeta} t ON t.post_id = p.ID AND t.meta_key = '_odoo_product_id'
		WHERE p.post_type = 'product' AND t.post_id IS NULL AND v.meta_value <> ''"
	);

	$items = array();
	if ( $limit > 0 ) {
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID AS wc_id, v.meta_value AS variant_id
				FROM {$wpdb->posts} p
				JOIN {$wpdb->postmeta} v ON v.post_id = p.ID AND v.meta_key = '_odoo_variation_id'
				LEFT JOIN {$wpdb->postmeta} t ON t.post_id = p.ID AND t.meta_key = '_odoo_product_id'
				WHERE p.post_type = 'product' AND t.post_id IS NULL AND v.meta_value <> ''
				ORDER BY p.ID ASC LIMIT %d",
				$limit
			),
			ARRAY_A
		);
		foreach ( (array) $rows as $row ) {
			$variant = absint( $row['variant_id'] );
			if ( $variant > 0 ) {
				$items[ (int) $row['wc_id'] ] = $variant;
			}
		}
	}
	// phpcs:enable

	return array( 'count' => $count, 'items' => $items );
}

/**
 * Give variant-linked products their Odoo template id.
 *
 * Reads product.product in batches and writes product_tmpl_id to
 * _odoo_product_id, which is the key inventory sync matches on. Deliberately a
 * one-off action the admin triggers, not an automatic migration: it costs one
 * Odoo read per batch and rewrites product meta.
 *
 * @param int $batch Products to resolve in one call.
 * @return array{checked:int, updated:int, remaining:int, message:string}
 */
function erp7sync_backfill_odoo_template_ids( $batch = 100 ) {
	$batch = max( 1, min( 200, absint( $batch ) ) );
	$found = erp7sync_find_products_missing_template_id( $batch );

	if ( empty( $found['items'] ) ) {
		return array(
			'checked'   => 0,
			'updated'   => 0,
			'remaining' => 0,
			'message'   => __( 'Nothing to backfill — every Odoo-linked product already has its template id.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		);
	}

	if ( ! class_exists( 'ERP7Sync_API' ) ) {
		return array(
			'checked'   => 0,
			'updated'   => 0,
			'remaining' => $found['count'],
			'message'   => __( 'Odoo API is not available.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		);
	}

	$api     = new ERP7Sync_API();
	$backend = $api->get_backend();
	if ( ! $backend || ! method_exists( $backend, 'search_read' ) ) {
		return array(
			'checked'   => 0,
			'updated'   => 0,
			'remaining' => $found['count'],
			'message'   => __( 'Odoo backend does not support the lookup this needs.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		);
	}

	$variant_ids = array_values( array_unique( array_map( 'absint', $found['items'] ) ) );
	$records     = $backend->search_read(
		'product.product',
		array( array( 'id', 'in', $variant_ids ) ),
		array( 'id', 'product_tmpl_id' ),
		count( $variant_ids )
	);

	if ( is_wp_error( $records ) ) {
		return array(
			'checked'   => count( $variant_ids ),
			'updated'   => 0,
			'remaining' => $found['count'],
			/* translators: %s: error message from Odoo */
			'message'   => sprintf( __( 'Odoo lookup failed: %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $records->get_error_message() ),
		);
	}

	// variant id => template id. Odoo returns product_tmpl_id as [id, name].
	$template_by_variant = array();
	foreach ( (array) $records as $record ) {
		$variant_id = isset( $record['id'] ) ? absint( $record['id'] ) : 0;
		$tmpl       = isset( $record['product_tmpl_id'] ) ? $record['product_tmpl_id'] : null;
		$tmpl_id    = is_array( $tmpl ) ? absint( reset( $tmpl ) ) : absint( $tmpl );
		if ( $variant_id > 0 && $tmpl_id > 0 ) {
			$template_by_variant[ $variant_id ] = $tmpl_id;
		}
	}

	$updated = 0;
	foreach ( $found['items'] as $wc_id => $variant_id ) {
		if ( empty( $template_by_variant[ $variant_id ] ) ) {
			continue;
		}
		update_post_meta( $wc_id, '_odoo_product_id', (string) $template_by_variant[ $variant_id ] );
		++$updated;
	}

	$remaining = max( 0, $found['count'] - $updated );

	if ( class_exists( 'ERP7Sync_Logger' ) ) {
		$logger = new ERP7Sync_Logger();
		$logger->activity(
			sprintf(
				/* translators: 1: products updated, 2: products still missing a template id */
				__( 'Backfill: linked %1$d product(s) to their Odoo template; %2$d still to do.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				$updated,
				$remaining
			),
			'product'
		);
	}

	return array(
		'checked'   => count( $found['items'] ),
		'updated'   => $updated,
		'remaining' => $remaining,
		'message'   => sprintf(
			/* translators: 1: products updated, 2: products checked, 3: products remaining */
			__( 'Linked %1$d of %2$d checked. %3$d still missing a template id.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			$updated,
			count( $found['items'] ),
			$remaining
		),
	);
}

/**
 * The meta keys that make up a product's link to Odoo.
 *
 * One list, so the bulk action, the product screen and the tests cannot drift
 * apart about what "unlinked" means.
 *
 * Three families, and the third is the one that is easy to miss:
 *
 *  - the mapping itself, in both the current and the legacy spelling;
 *  - the sync status that says this record came from Odoo;
 *  - the skip-unchanged fingerprints. erp7sync_purge_odoo_record_links() makes
 *    the point for the store-wide case: without clearing them a product can be
 *    skipped as "already exported" to a database that has never seen it. The
 *    import side is worse — _erp7sync_odoo_payload_hash is read before an
 *    import writes anything, so leaving it behind means the re-link we are
 *    telling the merchant to run never happens and the feature does nothing.
 *
 * NOT cleared, deliberately: _odoo_barcode, _odoo_standard_price,
 * _odoo_category_id, _odoo_product_type and the image/gallery keys. Those are
 * values imported FROM Odoo rather than the link to it, and dropping them buys
 * a re-download of every image for no gain. Nor _exclude_from_odoo, which is
 * the merchant's own instruction and has nothing to do with the link —
 * erp7sync_purge_odoo_record_links() preserves it for the same reason.
 *
 * @return string[]
 */
function erp7sync_odoo_link_meta_keys() {
	return array(
		// The mapping, current and legacy spellings. Most of the product code
		// writes the _odoo_* pair directly; the order-import path writes the
		// _erp7sync_* twins. Both have to go or the survivor re-points a lookup.
		'_odoo_product_id',
		'_erp7sync_product_id',
		'_odoo_variation_id',
		'_erp7sync_variation_id',
		// Sync status.
		'_odoo_synced',
		'_odoo_synced_date',
		'_odoo_sync_error',
		'_odoo_sync_error_date',
		'_erp7sync_imported',
		'_erp7sync_import_source',
		'_erp7sync_imported_from_order_id',
		'_erp7sync_awaiting_price',
		// Skip-unchanged fingerprints.
		'_erp7sync_odoo_payload_hash',
		'_erp7sync_odoo_write_date',
		'_erp7sync_export_hash',
		'_erp7sync_export_hash_pending',
		'_erp7sync_export_sent_values',
		'_erp7sync_exported_image_id',
		'_erp7sync_exported_gallery',
		'_erp7sync_exported_gallery_pending',
	);
}

/**
 * Start a duplicated product without the original's link to Odoo.
 *
 * WooCommerce's Duplicate copies all of a product's meta, the link among it. The
 * copy then stood for the original's product in Odoo, and exporting it would
 * have overwritten that one's name, price and stock. Runs once for the product
 * and once for each of its variations, before the copy is saved.
 *
 * @param WC_Product $duplicate The copy.
 */
function erp7sync_duplicate_without_odoo_link( $duplicate ) {
	if ( ! $duplicate instanceof WC_Product ) {
		return;
	}
	$keys = erp7sync_odoo_link_meta_keys();
	foreach ( $duplicate->get_meta_data() as $meta ) {
		// One key per exported field, so they cannot be listed.
		if ( 0 === strpos( (string) $meta->key, '_erp7sync_exported_' ) ) {
			$keys[] = $meta->key;
		}
	}
	foreach ( array_unique( $keys ) as $key ) {
		$duplicate->delete_meta_data( $key );
	}
}
add_action( 'woocommerce_product_duplicate_before_save', 'erp7sync_duplicate_without_odoo_link' );

/**
 * Forget a product's link to Odoo, so the next import can re-make it.
 *
 * The mapping meta is what every later stock, price and order-line lookup
 * resolves against. A wrong value silently targets an unrelated Odoo record and
 * an empty one is skipped, and neither can be corrected from here: the right
 * Odoo id is not knowable locally. So the link is removed rather than rewritten
 * — the same choice, for the same reason, as erp7sync_repair_variation_odoo_ids().
 *
 * What makes that safe is the importer, which matches an existing product by
 * SKU before it looks at any stored id, and for a variable product will even
 * find a parent through one of its variations' SKUs.
 *
 * Two things the caller has to tell the merchant, because this function cannot:
 *
 *  - the product receives no stock and no price until a product import runs.
 *    Both inventory paths select on _odoo_synced and then require
 *    _odoo_product_id, and the variation path has no SKU fallback at all;
 *  - on a store that exports to Odoo, a product with no mapping whose SKU Odoo
 *    does not recognise is CREATED there as a new record. Unlinking something
 *    that was never really linked can therefore duplicate it in Odoo.
 *
 * @param int $product_id Parent product id.
 * @return array{ok:bool,reason:string,products:int,variations:int,skuless:int[]}
 */
function erp7sync_unlink_product_from_odoo( $product_id ) {
	$result = array( 'ok' => false, 'reason' => '', 'products' => 0, 'variations' => 0, 'skuless' => array() );

	$product_id = absint( $product_id );
	$product    = $product_id && function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
	if ( ! $product ) {
		$result['reason'] = 'not_a_product';
		return $result;
	}

	// A run in flight is writing the very mapping this would remove. Checked
	// through the queue rather than a status flag, because the flags have
	// proven easy to clear by accident.
	if ( function_exists( 'erp7sync_product_flow_busy' ) ) {
		$busy = erp7sync_product_flow_busy();
		if ( '' !== $busy ) {
			$result['reason'] = 'busy';
			return $result;
		}
	}

	$targets = array( $product_id );
	foreach ( (array) $product->get_children() as $erp7sync_child_id ) {
		$targets[] = (int) $erp7sync_child_id;
	}

	$keys = erp7sync_odoo_link_meta_keys();

	$erp7sync_clear = static function () use ( $targets, $keys, $product_id, &$result ) {
		global $wpdb;

		foreach ( $targets as $erp7sync_target ) {
			$erp7sync_hit = false;

			// Export baselines are written one meta key per field
			// (_erp7sync_exported_price, _erp7sync_exported_stock, and whatever
			// a future field adds), so they cannot be named in a list. Read the
			// keys this product actually has rather than guessing at them.
			$erp7sync_dynamic = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE %s",
					$erp7sync_target,
					$wpdb->esc_like( '_erp7sync_exported_' ) . '%'
				)
			);

			foreach ( array_merge( $keys, (array) $erp7sync_dynamic ) as $erp7sync_key ) {
				// delete_post_meta(), never a bulk DELETE: a raw query leaves
				// WordPress's meta cache holding the value just removed, and
				// the import that follows would read ids that no longer exist.
				if ( metadata_exists( 'post', $erp7sync_target, $erp7sync_key ) ) {
					delete_post_meta( $erp7sync_target, $erp7sync_key );
					$erp7sync_hit = true;
				}
			}

			if ( ! $erp7sync_hit ) {
				continue;
			}
			if ( (int) $erp7sync_target === (int) $product_id ) {
				$result['products']++;
			} else {
				$result['variations']++;
			}
		}
	};

	// Belt and braces. Deleting meta does not itself fire the product-save
	// hooks, but anything this grows into that touches the CRUD layer would,
	// and on a store with export-on-save that would push the product to Odoo as
	// a side effect of unlinking it — the guard whose comment records one test
	// run rewriting 118 Odoo stock records.
	if ( function_exists( 'erp7sync_without_product_export' ) ) {
		erp7sync_without_product_export( $erp7sync_clear );
	} else {
		$erp7sync_clear();
	}

	// A variation with no SKU can never be re-linked: the importer skips
	// SKU-less variations outright, so it is not matched and not recreated.
	// Reported rather than refused — the parent and its other variations are
	// still worth unlinking — but the caller must be able to say which.
	foreach ( (array) $product->get_children() as $erp7sync_child_id ) {
		$erp7sync_child = wc_get_product( $erp7sync_child_id );
		// 'edit' context, because the default context lets a variation inherit
		// its parent's SKU. The importer matches on the variation's OWN SKU, so
		// an inherited one is not something it can find this variation by.
		if ( $erp7sync_child && '' === trim( (string) $erp7sync_child->get_sku( 'edit' ) ) ) {
			$result['skuless'][] = (int) $erp7sync_child_id;
		}
	}

	$result['ok'] = true;

	if ( class_exists( 'ERP7Sync_Logger' ) ) {
		$erp7sync_logger = new ERP7Sync_Logger();
		// activity(), not info(): a plain info row only reaches the database
		// when the store has turned logging up to debug, and a merchant-driven
		// action that stops a product syncing has to be visible to whoever
		// looks at the log afterwards.
		$erp7sync_logger->activity(
			sprintf(
				/* translators: 1: product name, 2: product id, 3: number of variations */
				__( 'Removed the Odoo link from "%1$s" (#%2$d) and %3$d variation(s). It will be linked again by the next product import, and receives no stock or price until then.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				$product->get_name(),
				$product_id,
				$result['variations']
			),
			'product'
		);
	}

	return $result;
}

/**
 * The meta keys that make up an order's link to Odoo.
 *
 * Both spellings: orders written by current builds carry _erp7sync_*, older
 * ones carry the _odoo_* twins, and erp7sync_get_post_meta() reads either — so
 * clearing one family and leaving the other behind would leave the link
 * working through the survivor.
 *
 * NOT included, deliberately: _erp7sync_previous_status and
 * _erp7sync_status_before_save. Those are WooCommerce status bookkeeping that
 * happens to live under our prefix; they say nothing about an Odoo record, and
 * removing them changes how a later status change is judged. Nor the line-item
 * mappings (_erp7sync_sale_line_id and friends on order items), which are read
 * by the credit-note matcher — and that already falls back to SKU when an id
 * is missing, so clearing them would buy nothing and lose a match.
 *
 * @return string[]
 */
function erp7sync_odoo_order_link_meta_keys() {
	return array(
		'_erp7sync_order_id',
		'_odoo_order_id',
		'_erp7sync_order_name',
		'_odoo_order_name',
		'_erp7sync_synced',
		'_odoo_synced',
		'_erp7sync_synced_date',
		'_odoo_synced_date',
		'_erp7sync_sync_error',
		'_odoo_sync_error',
		'_erp7sync_sync_error_date',
		'_odoo_sync_error_date',
		'_erp7sync_syncing',
		'_odoo_syncing',
		'_erp7sync_sent_fingerprint',
		'_erp7sync_invoice_id',
		'_odoo_invoice_id',
		'_erp7sync_refund_id',
		'_odoo_refund_id',
		'_erp7sync_refund_synced',
		'_odoo_refund_synced',
		'_erp7sync_refund_synced_date',
		'_odoo_refund_synced_date',
		'_erp7sync_refund_sync_error',
		'_odoo_refund_sync_error',
		'_erp7sync_refund_imported',
		'_erp7sync_imported',
		'_odoo_imported',
		'_erp7sync_import_source',
		'_odoo_import_source',
	);
}

/**
 * The meta keys that remember a link this store severed on purpose.
 *
 * Deliberately shaped unlike the live keys above, and deliberately not in that
 * list. Anything that reads like a link — _erp7sync_order_id, _odoo_order_id,
 * _erp7sync_synced — is read by the exporter, the credit-note matcher, the
 * invoice flow and the orders list column, so a surviving link-shaped key
 * would leave the order half-linked: the very failure clearing both spellings
 * at once exists to prevent. These three are read by exactly two things, the
 * duplicate guard in the importers (erp7sync_order_unlinked_from_odoo()) and
 * the Re-link button, and by nothing else.
 *
 * They are also not cleared by a later unlink, so an order unlinked twice
 * still remembers the last Odoo order it was pointing at.
 *
 * @return string[]
 */
function erp7sync_unlinked_order_meta_keys() {
	return array(
		'_erp7sync_unlinked_odoo_order_id',
		'_erp7sync_unlinked_odoo_order_name',
		'_erp7sync_unlinked_at',
	);
}

/**
 * Forget an order's link to Odoo.
 *
 * This is NOT the product case, and the difference is worth stating before
 * anyone reuses the pattern. A product re-links itself: the importer matches on
 * SKU, so a cleared mapping is rebuilt by the next import and the worst case is
 * a product that waits. An order has no such key. Clearing _erp7sync_order_id
 * does not orphan a lookup — it makes the plugin believe the sale was never
 * sent, so the next export can create a SECOND sales order in Odoo for the same
 * money. Auto-export of orders is on by default, which means that can happen
 * without anyone pressing anything.
 *
 * Nothing here can prevent that; it is the consequence the merchant is asking
 * for. What this does instead is make it recoverable: the Odoo order id and
 * name are written to the log BEFORE they are removed, so whoever has to
 * reconnect the two records by hand can still find out which they were. The
 * caller gets the same pair back, and a flag saying whether auto-export is on,
 * so the warning it shows can be specific rather than general.
 *
 * The other direction is the one $remember covers. An order that came FROM
 * Odoo has its _erp7sync_order_id read by the importers as their only
 * duplicate check, so clearing it does not merely let the order be exported
 * again — it lets the scheduled import create a SECOND WooCommerce order for
 * the same Odoo sale, unattended, the next time anyone edits it in Odoo. So by
 * default the Odoo id is left behind as a tombstone the importers read, and
 * the order is not brought back. $remember = false is the old behaviour
 * exactly: nothing is remembered, and the next import re-creates the order.
 *
 * @param int  $order_id WooCommerce order id.
 * @param bool $remember Leave a tombstone so the importers do not bring this
 *                       Odoo order back as a new WooCommerce order.
 * @return array{ok:bool,reason:string,cleared:int,odoo_order_id:string,odoo_order_name:string,auto_export:bool,remembered:bool}
 */
function erp7sync_unlink_order_from_odoo( $order_id, $remember = true ) {
	$result = array(
		'ok'              => false,
		'reason'          => '',
		'cleared'         => 0,
		'odoo_order_id'   => '',
		'odoo_order_name' => '',
		'auto_export'     => (bool) get_option( 'erp7sync_auto_export_orders', true ),
		'remembered'      => false,
	);

	$order_id = absint( $order_id );
	// wc_get_order(), never the posts table: orders live in their own tables
	// under HPOS and a post-meta read would silently find nothing there.
	$order = $order_id && function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
	if ( ! $order || ! is_a( $order, 'WC_Abstract_Order' ) ) {
		$result['reason'] = 'not_an_order';
		return $result;
	}

	if ( function_exists( 'erp7sync_order_flow_busy' ) ) {
		$busy = erp7sync_order_flow_busy();
		if ( '' !== $busy ) {
			$result['reason'] = 'busy';
			return $result;
		}
	}

	// Read the link before removing it; this is the only record of it that will
	// survive, and without it reconnecting the two sides by hand is guesswork.
	foreach ( array( '_erp7sync_order_id', '_odoo_order_id' ) as $erp7sync_id_key ) {
		$erp7sync_val = (string) $order->get_meta( $erp7sync_id_key, true );
		if ( '' !== $erp7sync_val ) {
			$result['odoo_order_id'] = $erp7sync_val;
			break;
		}
	}
	foreach ( array( '_erp7sync_order_name', '_odoo_order_name' ) as $erp7sync_name_key ) {
		$erp7sync_val = (string) $order->get_meta( $erp7sync_name_key, true );
		if ( '' !== $erp7sync_val ) {
			$result['odoo_order_name'] = $erp7sync_val;
			break;
		}
	}

	$erp7sync_clear = static function () use ( $order, &$result, $remember ) {
		foreach ( erp7sync_odoo_order_link_meta_keys() as $erp7sync_key ) {
			if ( '' === (string) $order->get_meta( $erp7sync_key, true ) ) {
				continue;
			}
			$order->delete_meta_data( $erp7sync_key );
			$result['cleared']++;
		}

		// The tombstone is written in the same save that destroys the link, so
		// there is no moment — and no half-finished save — where the order is
		// unlinked and nothing remembers which Odoo order it was.
		if ( $remember && '' !== $result['odoo_order_id'] ) {
			$order->update_meta_data( '_erp7sync_unlinked_odoo_order_id', $result['odoo_order_id'] );
			$order->update_meta_data( '_erp7sync_unlinked_odoo_order_name', $result['odoo_order_name'] );
			$order->update_meta_data( '_erp7sync_unlinked_at', current_time( 'mysql' ) );
			$result['remembered'] = true;
		}

		if ( $result['cleared'] || $result['remembered'] ) {
			$order->save();
		}
	};

	// Saving an order fires WooCommerce's own machinery and ours. The wrapper
	// suppresses the sale-time behaviour (stock moves, customer emails) and
	// bumps the importing-orders counter, which erp7sync_order_export_blocked_reason()
	// already treats as "do not export" — so unlinking an order cannot be the
	// thing that pushes it to Odoo.
	if ( function_exists( 'erp7sync_without_order_side_effects' ) ) {
		erp7sync_without_order_side_effects( $erp7sync_clear );
	} else {
		$erp7sync_clear();
	}

	$result['ok'] = true;

	if ( class_exists( 'ERP7Sync_Logger' ) ) {
		$erp7sync_logger = new ERP7Sync_Logger();
		$erp7sync_logger->activity(
			sprintf(
				/* translators: 1: WooCommerce order id, 2: Odoo order id, 3: Odoo order reference, 4: a sentence about re-import */
				__( 'Removed the Odoo link from order #%1$d. It was linked to Odoo order id %2$s (%3$s) — noted here because nothing else will remember it. Exporting this order again will create a new order in Odoo. %4$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				$order_id,
				'' !== $result['odoo_order_id'] ? $result['odoo_order_id'] : '-',
				'' !== $result['odoo_order_name'] ? $result['odoo_order_name'] : '-',
				$result['remembered']
					? __( 'That Odoo order will not be imported into WooCommerce again; the order screen has a "Re-link" button if you change your mind.', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
					: __( 'That Odoo order was not remembered, so an order import can bring it in again as a new WooCommerce order.', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
			),
			'order'
		);
	}

	return $result;
}

/**
 * The WooCommerce order whose link to this Odoo order was severed on purpose.
 *
 * This is the importers' second duplicate check, and the only one that can see
 * a deliberately unlinked order: the first one reads _erp7sync_order_id /
 * _odoo_order_id, which the unlink destroyed. Without it the scheduled import
 * creates a second WooCommerce order for the same Odoo sale — the import
 * domain is "changed since the cursor", so it happens unattended the next time
 * anyone touches the order in Odoo.
 *
 * Status is deliberately not passed, which means wc_get_orders() uses its own
 * default and TRASHED orders are not found. That is the escape hatch, and it
 * is the documented way back: trash the WooCommerce order and the next import
 * brings a fresh copy.
 *
 * @param int|string $odoo_order_id Odoo sale order id.
 * @return WC_Order|WC_Abstract_Order|null The order carrying the tombstone, newest first, or null.
 */
function erp7sync_order_unlinked_from_odoo( $odoo_order_id ) {
	$erp7sync_needle = trim( (string) $odoo_order_id );
	if ( '' === $erp7sync_needle || '0' === $erp7sync_needle || ! function_exists( 'wc_get_orders' ) ) {
		return null;
	}

	// Newest first: if several orders were unlinked from the same Odoo order
	// over time, the most recent decision is the one that stands.
	$erp7sync_found = wc_get_orders(
		array(
			'limit'      => 1,
			'orderby'    => 'ID',
			'order'      => 'DESC',
			'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Same shape as the duplicate check beside it.
				array(
					'key'     => '_erp7sync_unlinked_odoo_order_id',
					'value'   => $erp7sync_needle,
					'compare' => '=',
				),
			),
			'return'     => 'ids',
		)
	);

	if ( empty( $erp7sync_found ) ) {
		return null;
	}

	$erp7sync_order = wc_get_order( absint( $erp7sync_found[0] ) );

	return $erp7sync_order ? $erp7sync_order : null;
}

/**
 * Point an unlinked order back at the Odoo order it came from.
 *
 * The way back from an unlink that should not have happened. Only the id and
 * the reference are restored, not the sync flags: whether this order and the
 * Odoo one still agree is not something a button can know, so the order reads
 * as linked but not yet synced and the next ordinary sync settles it.
 *
 * @param int $order_id WooCommerce order id.
 * @return array{ok:bool,reason:string,odoo_order_id:string,odoo_order_name:string}
 */
function erp7sync_relink_order_to_odoo( $order_id ) {
	$result = array(
		'ok'              => false,
		'reason'          => '',
		'odoo_order_id'   => '',
		'odoo_order_name' => '',
	);

	$order_id = absint( $order_id );
	$order    = $order_id && function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
	if ( ! $order || ! is_a( $order, 'WC_Abstract_Order' ) ) {
		$result['reason'] = 'not_an_order';
		return $result;
	}

	if ( function_exists( 'erp7sync_order_flow_busy' ) ) {
		$erp7sync_busy = erp7sync_order_flow_busy();
		if ( '' !== $erp7sync_busy ) {
			$result['reason'] = 'busy';
			return $result;
		}
	}

	$result['odoo_order_id']   = (string) $order->get_meta( '_erp7sync_unlinked_odoo_order_id', true );
	$result['odoo_order_name'] = (string) $order->get_meta( '_erp7sync_unlinked_odoo_order_name', true );

	if ( '' === $result['odoo_order_id'] ) {
		$result['reason'] = 'not_unlinked';
		return $result;
	}

	// Something has linked this order to a different Odoo order since it was
	// unlinked — an export, most likely. Overwriting that id would point the
	// order at a record it is no longer the counterpart of, so refuse and let
	// someone look.
	$erp7sync_live = (string) $order->get_meta( '_erp7sync_order_id', true );
	if ( '' === $erp7sync_live ) {
		$erp7sync_live = (string) $order->get_meta( '_odoo_order_id', true );
	}
	if ( '' !== $erp7sync_live && $erp7sync_live !== $result['odoo_order_id'] ) {
		$result['reason'] = 'linked_elsewhere';
		return $result;
	}

	$erp7sync_restore = static function () use ( $order, $result ) {
		$order->update_meta_data( '_erp7sync_order_id', $result['odoo_order_id'] );
		if ( '' !== $result['odoo_order_name'] ) {
			$order->update_meta_data( '_erp7sync_order_name', $result['odoo_order_name'] );
		}
		foreach ( erp7sync_unlinked_order_meta_keys() as $erp7sync_key ) {
			$order->delete_meta_data( $erp7sync_key );
		}
		$order->save();
	};

	// Same wrapper as the unlink, for the same reason: saving an order fires
	// WooCommerce's sale-time behaviour and ours, and restoring a link must not
	// be the thing that emails the customer or pushes the order to Odoo.
	if ( function_exists( 'erp7sync_without_order_side_effects' ) ) {
		erp7sync_without_order_side_effects( $erp7sync_restore );
	} else {
		$erp7sync_restore();
	}

	$result['ok'] = true;

	if ( class_exists( 'ERP7Sync_Logger' ) ) {
		$erp7sync_logger = new ERP7Sync_Logger();
		$erp7sync_logger->activity(
			sprintf(
				/* translators: 1: WooCommerce order id, 2: Odoo order id, 3: Odoo order reference */
				__( 'Order #%1$d is linked to Odoo order id %2$s (%3$s) again. It reads as linked but not yet synced, and order imports will treat it as an order WooCommerce already has.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				$order_id,
				$result['odoo_order_id'],
				'' !== $result['odoo_order_name'] ? $result['odoo_order_name'] : '-'
			),
			'order'
		);
	}

	return $result;
}

/**
 * Record one item's sync in plain language, for the Logs tab.
 *
 * These are the lines a store owner reads: "Order #1042 exported to Odoo",
 * "Product import failed: Blue Shirt — Access denied". They persist at the
 * default log level, unlike the technical info() lines beside them, which need
 * debug turned on.
 *
 * One row per item, so a 2,000-product import writes roughly 4,000 rows (start
 * + outcome). Rows are pruned after 30 days. Stores that would rather not carry
 * that can turn it off:
 *
 *     add_filter( 'erp7sync_log_item_activity', '__return_false' );
 *
 * or drop just the "started" half:
 *
 *     add_filter( 'erp7sync_log_item_started', '__return_false' );
 *
 * @param string $context Log context slug, e.g. 'product-import'.
 * @param string $message Human-readable message.
 * @param string $outcome 'started' | 'success' | 'failed'.
 * @return void
 */
function erp7sync_log_item( $context, $message, $outcome = 'success' ) {
	if ( ! apply_filters( 'erp7sync_log_item_activity', true, $context, $outcome ) ) {
		return;
	}
	if ( 'started' === $outcome && ! apply_filters( 'erp7sync_log_item_started', true, $context ) ) {
		return;
	}
	if ( ! class_exists( 'ERP7Sync_Logger' ) ) {
		return;
	}
	static $logger = null;
	if ( null === $logger ) {
		$logger = new ERP7Sync_Logger();
	}
	// Per-item failures get their own type rather than 'error'. They rank the
	// same, so they still persist at every log level, but the Logs tab can tell
	// "this product could not be imported" apart from "the plugin broke".
	if ( 'failed' === $outcome ) {
		$logger->failed( $message, $context );
		return;
	}
	$logger->activity( $message, $context );
}

/**
 * Live sync-log channels.
 *
 * One channel per admin console. Entries are always { time, message, type },
 * so a single renderer serves all four.
 *
 * The 'products' channel deliberately keeps the legacy option name: about
 * twenty places already read and write erp7sync_realtime_sync_logs directly,
 * and renaming it would mean touching every one of them for no user-visible
 * gain. The other three are new, and are transients so they can never be
 * autoloaded and cost nothing on an object-cache store.
 *
 * @return array<string, array> Channel key => descriptor.
 */
function erp7sync_sync_log_channels() {
	return array(
		'products'        => array(
			'storage' => 'option',
			'key'     => 'erp7sync_realtime_sync_logs',
			'flows'   => array( 'realtime_sync', 'product_import' ),
			// Products accumulates whether or not anyone is looking, which is
			// what makes "open the tab mid-import and see the history" work.
			'gated'   => false,
		),
		'order_export'    => array(
			'storage' => 'transient',
			'key'     => 'erp7sync_synclog_order_export',
			'flows'   => array( 'order_export' ),
			'gated'   => true,
		),
		'order_import'    => array(
			'storage' => 'transient',
			'key'     => 'erp7sync_synclog_order_import',
			'flows'   => array( 'order_import' ),
			'gated'   => true,
		),
		'customer_export' => array(
			'storage' => 'transient',
			'key'     => 'erp7sync_synclog_customer_export',
			'flows'   => array( 'customer_export' ),
			'gated'   => true,
		),
		'customer_import' => array(
			'storage' => 'transient',
			'key'     => 'erp7sync_synclog_customer_import',
			'flows'   => array( 'customer_import' ),
			'gated'   => true,
		),
	);
}

/**
 * Maximum entries retained per channel.
 */
const ERP7SYNC_SYNC_LOG_MAX = 200;

/**
 * How long a gated channel keeps accepting writes after the last poll.
 */
const ERP7SYNC_SYNC_LOG_WATCH_TTL = 45;

/**
 * Read a channel's entries.
 *
 * @param string $channel Channel key.
 * @return array List of { time, message, type }.
 */
function erp7sync_sync_log_read( $channel ) {
	$channels = erp7sync_sync_log_channels();
	if ( ! isset( $channels[ $channel ] ) ) {
		return array();
	}
	$config  = $channels[ $channel ];
	$entries = 'transient' === $config['storage']
		? get_transient( $config['key'] )
		: get_option( $config['key'], array() );

	return is_array( $entries ) ? array_values( $entries ) : array();
}

/**
 * Mark a channel as being watched by an open admin tab.
 *
 * Gated channels only accept writes while this is set, so an unattended cron
 * run pays a cached read per item instead of rewriting a 200-entry buffer.
 *
 * @param string $channel Channel key.
 * @return void
 */
function erp7sync_sync_log_touch_watch( $channel ) {
	if ( isset( erp7sync_sync_log_channels()[ $channel ] ) ) {
		set_transient( 'erp7sync_synclog_watch_' . $channel, 1, ERP7SYNC_SYNC_LOG_WATCH_TTL );
	}
}

/**
 * Whether an admin tab is currently reading this channel.
 *
 * @param string $channel Channel key.
 * @return bool
 */
function erp7sync_sync_log_is_watched( $channel ) {
	return (bool) get_transient( 'erp7sync_synclog_watch_' . $channel );
}

/**
 * Append one entry to a channel.
 *
 * @param string $channel Channel key.
 * @param string $message Human-readable line.
 * @param string $type    info|success|warning|error.
 * @return void
 */
function erp7sync_sync_log_append( $channel, $message, $type = 'info' ) {
	$channels = erp7sync_sync_log_channels();
	if ( ! isset( $channels[ $channel ] ) ) {
		return;
	}
	$config = $channels[ $channel ];
	if ( ! empty( $config['gated'] ) && ! erp7sync_sync_log_is_watched( $channel ) ) {
		return;
	}

	// Strip markup at the source: these lines carry Odoo-supplied names, and
	// defence here means a renderer bug cannot become script execution.
	$message = trim( wp_strip_all_tags( (string) $message ) );
	if ( '' === $message ) {
		return;
	}
	if ( strlen( $message ) > 300 ) {
		$message = substr( $message, 0, 297 ) . '...';
	}

	$entries   = erp7sync_sync_log_read( $channel );
	$entries[] = array(
		'time'    => current_time( 'mysql' ),
		'message' => $message,
		'type'    => in_array( $type, array( 'info', 'success', 'warning', 'error' ), true ) ? $type : 'info',
	);
	if ( count( $entries ) > ERP7SYNC_SYNC_LOG_MAX ) {
		$entries = array_slice( $entries, -ERP7SYNC_SYNC_LOG_MAX );
	}

	if ( 'transient' === $config['storage'] ) {
		set_transient( $config['key'], $entries, 30 * MINUTE_IN_SECONDS );
		return;
	}
	// Third argument pins autoload off. This option reached ~25KB and was
	// autoloaded into every page load of the entire site, front end included.
	update_option( $config['key'], $entries, false );
}

/**
 * Clear a channel at the start of a run.
 *
 * @param string $channel Channel key.
 * @return void
 */
function erp7sync_sync_log_reset( $channel ) {
	$channels = erp7sync_sync_log_channels();
	if ( ! isset( $channels[ $channel ] ) ) {
		return;
	}
	$config = $channels[ $channel ];
	if ( 'transient' === $config['storage'] ) {
		delete_transient( $config['key'] );
		return;
	}
	update_option( $config['key'], array(), false );
}

/**
 * Route a plugin log line into the matching live console.
 *
 * Called from ERP7Sync_Logger::log(). Order export, order import and customer
 * export already emit good per-item lines through that single funnel, so this
 * tap gives all three consoles a live log without adding a call site to any
 * worker. Product contexts are deliberately absent — that channel has its own
 * writers, and tapping it as well would duplicate every line.
 *
 * @param string $message Log message.
 * @param string $type    Log type.
 * @param string $context Log context slug.
 * @return void
 */
function erp7sync_sync_log_capture( $message, $type, $context ) {
	// Order export debug-logs every single order; that is not console material.
	if ( 'debug' === $type ) {
		return;
	}

	$map = array(
		'order'           => 'order_export',
		'order-export'    => 'order_export',
		'order-import'    => 'order_import',
		'customer'        => 'customer_export',
		'customer-export' => 'customer_export',
	);
	if ( ! isset( $map[ $context ] ) ) {
		return;
	}
	$channel = $map[ $context ];

	// Only while that flow is actually running — otherwise a realtime
	// single-order sync would write to the console forever.
	$running = false;
	foreach ( erp7sync_sync_log_channels()[ $channel ]['flows'] as $flow ) {
		if ( erp7sync_sync_flow_running( $flow ) ) {
			$running = true;
			break;
		}
	}
	if ( ! $running ) {
		return;
	}

	erp7sync_sync_log_append( $channel, $message, $type );
}

/**
 * Queue type currently backing the realtime flow.
 *
 * @return string One of the ERP7Sync_Api_Queue::TYPE_* values, or ''.
 */
function erp7sync_realtime_queue_type() {
	switch ( (string) get_option( 'erp7sync_realtime_sync_type', '' ) ) {
		case 'export':
			return 'product_export';
		case 'inventory':
			return 'inventory_sync';
		case 'products':
			return 'product_import';
		case 'media':
			return 'product_import_extras';
		default:
			return '';
	}
}

/**
 * Label for a flow, resolving the realtime flow's shared label at read time.
 *
 * @param string $key    Flow key.
 * @param array  $config Flow config.
 * @return string
 */
function erp7sync_flow_label( $key, $config ) {
	if ( 'realtime_sync' === $key ) {
		return erp7sync_realtime_flow_label();
	}
	return isset( $config['label'] ) ? (string) $config['label'] : '';
}

/**
 * Human label for whatever the realtime flow is currently running.
 *
 * The realtime options are shared by three different runs, so a fixed label
 * mislabels two of them — an inventory run reported itself as "Product sync" in
 * the progress widget, which reads as the wrong sync being active.
 *
 * @return string Translated label.
 */
function erp7sync_realtime_flow_label() {
	switch ( (string) get_option( 'erp7sync_realtime_sync_type', '' ) ) {
		case 'export':
			return __( 'Product export', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		case 'inventory':
			return __( 'Inventory sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		case 'products':
			return __( 'Product import', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		case 'media':
			return __( 'Importing media', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		default:
			return __( 'Product sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
	}
}

/**
 * Guess the Odoo database name from an instance URL.
 *
 * Odoo Online serves one database per subdomain, so https://acme.odoo.com is
 * almost always database "acme" — the single most common setup mistake is
 * mistyping it. Deliberately returns nothing for self-hosted instances, where
 * the database name is arbitrary and a confident wrong guess would send the
 * admin down the wrong path.
 *
 * @param string $url Odoo instance URL.
 * @return string Suggested database name, or '' when it cannot be inferred.
 */
function erp7sync_suggest_database_from_url( $url ) {
	$url = trim( (string) $url );
	if ( '' === $url ) {
		return '';
	}
	if ( ! preg_match( '#^https?://#i', $url ) ) {
		$url = 'https://' . $url;
	}
	$host = wp_parse_url( $url, PHP_URL_HOST );
	if ( ! $host ) {
		return '';
	}
	$host = strtolower( $host );

	// Only *.odoo.com (and odoo.sh style subdomains) are predictable.
	if ( ! preg_match( '/^([a-z0-9][a-z0-9-]*)\.odoo\.com$/', $host, $matches ) ) {
		return '';
	}
	// "www.odoo.com" is the marketing site, not a customer instance.
	if ( 'www' === $matches[1] ) {
		return '';
	}
	return $matches[1];
}

/**
 * Deadline of the API-queue drain pass currently running.
 *
 * Lets per-flow time budgets clamp themselves to the enclosing run instead of
 * each opening their own. Returns PHP_FLOAT_MAX outside a run, so callers can
 * min() against it unconditionally.
 *
 * @return float microtime deadline.
 */
/**
 * First-run timestamp for a scheduled sync, aligned to the next boundary.
 *
 * WordPress schedules from whatever timestamp you hand it, and passing time()
 * means the run is due immediately — so saving settings kicked off a full sync
 * on the next page load. That surprises people: choosing "hourly" reads as
 * "every hour from the top of the hour", not "right now, then hourly".
 *
 * The boundary is measured from local midnight, so the cadence lines up with
 * the clock a store owner reads:
 *
 *   hourly      -> the next full hour        (17:22 -> 18:00)
 *   twicedaily  -> the next 00:00 or 12:00   (17:22 -> 00:00)
 *   daily       -> tomorrow at 00:00
 *
 * Only user-facing sync schedules use this. The queue dispatcher and the
 * cleanup jobs still start immediately: those are plumbing, and delaying them
 * would strand work that is already queued.
 *
 * @param string $recurrence WP schedule name (hourly, twicedaily, daily, ...).
 * @return int Unix timestamp for the first run.
 */
/**
 * Whether a sync flow is switched on at all.
 *
 * The master switch, not the schedule. A store that turns a flow off expects
 * nothing to sync — but only the cron handlers checked, so the queue worker
 * carried on dispatching rows every minute for flows the store had disabled.
 *
 * Cron-only settings (order_export_cron_enabled, order_import_enabled) are
 * deliberately NOT consulted here: those govern whether the flow runs on a
 * timer, so a manual "sync now" must still work while they are off.
 *
 * @param string $type Queue type constant, e.g. ERP7Sync_Api_Queue::TYPE_ORDER_EXPORT.
 * @return bool True when work of this type may be queued and processed.
 */
/**
 * WooCommerce order statuses the store exports to Odoo.
 *
 * The Orders tab calls this "Export order statuses", and says it covers every
 * route after checkout. The Export Orders button did not read it: it queued
 * every unsynced order, cancelled and failed ones included.
 *
 * @return string[] Status slugs without the wc- prefix.
 */
function erp7sync_export_order_statuses() {
	$statuses = get_option( 'erp7sync_export_order_status', array( 'processing', 'completed' ) );
	if ( ! is_array( $statuses ) || empty( $statuses ) ) {
		$statuses = array( 'processing', 'completed' );
	}
	$clean = array();
	foreach ( $statuses as $status ) {
		$status = sanitize_key( (string) $status );
		if ( '' !== $status ) {
			$clean[] = 'wc-' === substr( $status, 0, 3 ) ? substr( $status, 3 ) : $status;
		}
	}
	return array_values( array_unique( $clean ) );
}

/**
 * Is each exported order line given WooCommerce's own VAT rate?
 *
 * Off by default: every store that predates it keeps Odoo choosing the tax
 * from the product (and its fiscal positions). A store whose Odoo product
 * taxes cannot be trusted to match — mixed rates, a 5.5% book next to a 20%
 * gift card — turns it on, and each line carries the rate WooCommerce charged.
 *
 * @return bool
 */
function erp7sync_order_line_tax_from_wc() {
	return 'yes' === erp7sync_get_setting( 'order_line_tax_from_wc', 'no' )
		&& function_exists( 'wc_tax_enabled' ) && wc_tax_enabled();
}

/**
 * The VAT rates WooCommerce charged on an order item, as percentages.
 *
 * @param WC_Order_Item $item Product, shipping or fee item.
 * @return float[]|null Rates (empty for an untaxed item), or null when the
 *                      store has not asked for them.
 */
function erp7sync_order_item_tax_rates( $item ) {
	if ( ! erp7sync_order_line_tax_from_wc() ) {
		return null;
	}
	return erp7sync_wc_item_charged_rates( $item );
}

/**
 * The tax rates an order item was taxed at, by rate id.
 *
 * Read from the total, and from the subtotal too: a coupon that makes a line
 * free (a free gift) leaves its total tax at zero, but the line was still
 * taxed at that rate before the coupon. Read from the total alone, the free
 * line and its coupon went to Odoo untaxed while Odoo taxed the gift by its
 * product, so the order came out higher by the gift's VAT. Shipping and fees
 * have no subtotal and read as before.
 *
 * @param WC_Order_Item $item Product, shipping or fee item.
 * @return array<int|string,float> Rate id => tax, only rates with tax.
 */
function erp7sync_wc_item_taxed_rate_amounts( $item ) {
	$taxes = $item->get_taxes();
	$found = array();
	foreach ( array( 'total', 'subtotal' ) as $part ) {
		foreach ( ( isset( $taxes[ $part ] ) && is_array( $taxes[ $part ] ) ? $taxes[ $part ] : array() ) as $rate_id => $amount ) {
			if ( '' === $amount || abs( (float) $amount ) < 0.00001 || isset( $found[ $rate_id ] ) ) {
				continue;
			}
			$found[ $rate_id ] = (float) $amount;
		}
	}
	return $found;
}

/**
 * The VAT rates WooCommerce charged on an order item, whatever the settings.
 *
 * @param WC_Order_Item $item Product, shipping or fee item.
 * @return float[] Rates, empty for an untaxed item.
 */
function erp7sync_wc_item_charged_rates( $item ) {
	if ( ! is_object( $item ) || ! method_exists( $item, 'get_taxes' ) || ! class_exists( 'WC_Tax' ) ) {
		return array();
	}
	$rates = array();
	foreach ( erp7sync_wc_item_taxed_rate_amounts( $item ) as $rate_id => $amount ) {
		$row = WC_Tax::_get_tax_rate( absint( $rate_id ) );
		if ( is_array( $row ) && isset( $row['tax_rate'] ) ) {
			$rates[] = (float) $row['tax_rate'];
		}
	}
	$rates = array_values( array_unique( $rates ) );
	sort( $rates );
	return $rates;
}

/**
 * The store's own tax mapping: WooCommerce tax rate id => Odoo sales tax id.
 *
 * Matching by percentage cannot choose between two Odoo taxes with the same
 * rate (goods and services both at 20%, a reverse-charge 0%), so a merchant
 * can say which Odoo tax each WooCommerce rate means. Empty for every store
 * that has not filled it in, which then matches by rate as before.
 *
 * @return array<int,int>
 */
function erp7sync_tax_rate_map() {
	$raw = erp7sync_get_setting( 'order_tax_rate_map', array() );
	$map = array();
	foreach ( is_array( $raw ) ? $raw : array() as $rate_id => $tax_id ) {
		if ( absint( $rate_id ) && absint( $tax_id ) ) {
			$map[ absint( $rate_id ) ] = absint( $tax_id );
		}
	}
	return $map;
}

/**
 * The WooCommerce tax rate ids charged on an order item.
 *
 * @param WC_Order_Item $item Product, shipping or fee item.
 * @return int[] Sorted, empty for an untaxed item.
 */
function erp7sync_wc_item_charged_rate_ids( $item ) {
	if ( ! is_object( $item ) || ! method_exists( $item, 'get_taxes' ) ) {
		return array();
	}
	$ids = array();
	foreach ( erp7sync_wc_item_taxed_rate_amounts( $item ) as $rate_id => $amount ) {
		if ( absint( $rate_id ) ) {
			$ids[] = absint( $rate_id );
		}
	}
	$ids = array_values( array_unique( $ids ) );
	sort( $ids );
	return $ids;
}

/**
 * The Odoo taxes the store mapped a set of WooCommerce rates to.
 *
 * All or nothing: when one of the rates has no mapping the line is matched by
 * rate as before, rather than getting part of its tax.
 *
 * @param int[] $rate_ids WooCommerce tax rate ids.
 * @return int[]|null Null when nothing applies.
 */
function erp7sync_mapped_tax_ids_for_rates( $rate_ids ) {
	$map = erp7sync_tax_rate_map();
	if ( empty( $map ) || empty( $rate_ids ) ) {
		return null;
	}
	$ids = array();
	foreach ( (array) $rate_ids as $rate_id ) {
		if ( ! isset( $map[ absint( $rate_id ) ] ) ) {
			return null;
		}
		$ids[] = $map[ absint( $rate_id ) ];
	}
	return array_values( array_unique( $ids ) );
}

/**
 * The mapped Odoo taxes for an exported order line, sent beside its rates.
 *
 * Only where the rates themselves are sent ("VAT from WooCommerce on each
 * line"), so turning the setting off still leaves Odoo choosing the tax.
 *
 * @param WC_Order_Item $item Order item.
 * @return int[]|null
 */
function erp7sync_order_item_mapped_tax_ids( $item ) {
	if ( ! erp7sync_order_line_tax_from_wc() ) {
		return null;
	}
	return erp7sync_mapped_tax_ids_for_rates( erp7sync_wc_item_charged_rate_ids( $item ) );
}

/**
 * The mapped Odoo taxes for an order's shipping, as for a line.
 *
 * @param WC_Order $order Order.
 * @return int[]|null
 */
function erp7sync_order_shipping_mapped_tax_ids( $order ) {
	if ( ! erp7sync_order_line_tax_from_wc() || ! is_object( $order ) ) {
		return null;
	}
	$rate_ids = array();
	foreach ( $order->get_items( 'shipping' ) as $shipping_item ) {
		$rate_ids = array_merge( $rate_ids, erp7sync_wc_item_charged_rate_ids( $shipping_item ) );
	}
	return erp7sync_mapped_tax_ids_for_rates( array_values( array_unique( $rate_ids ) ) );
}

/**
 * An order's coupon discount, split by the VAT rate of the lines it came off.
 *
 * WooCommerce takes a coupon off each line before tax, so the tax goes down
 * with it. One untaxed discount line in Odoo left the tax on the full price
 * (QA 19 Oct: Odoo 56.47 against WooCommerce 55.80). One line per rate, each
 * carrying that rate, takes the tax down by what WooCommerce took off.
 *
 * @param WC_Order $order Order.
 * @return array<int,array{rates:float[],amount:float,odoo_tax_ids?:int[]}>|null Null when the
 *         store does not calculate tax: one untaxed line is right then.
 */
function erp7sync_order_discount_by_rate( $order ) {
	$groups = erp7sync_order_discount_by_rate_with_tax( $order );
	if ( null === $groups ) {
		return null;
	}
	return array_map(
		static function ( $group ) {
			unset( $group['amount_incl_tax'] );
			return $group;
		},
		$groups
	);
}

/**
 * The same groups, each also saying what the coupon took off with tax.
 *
 * Needed where Odoo's tax on the discount line is "included in price": the
 * line then has to carry the amount with tax, as the product lines do (see
 * erp7sync_line_prices_with_tax()).
 *
 * @param WC_Order $order Order.
 * @return array<int,array{rates:float[],amount:float,amount_incl_tax:float,odoo_tax_ids?:int[]}>|null
 */
function erp7sync_order_discount_by_rate_with_tax( $order ) {
	if ( ! is_object( $order ) || ! function_exists( 'wc_tax_enabled' ) || ! wc_tax_enabled() ) {
		return null;
	}
	$groups = array();
	foreach ( $order->get_items( 'line_item' ) as $item ) {
		$off = (float) $item->get_subtotal() - (float) $item->get_total();
		if ( $off < 0.005 ) {
			continue;
		}
		$rates  = erp7sync_wc_item_charged_rates( $item );
		$mapped = erp7sync_mapped_tax_ids_for_rates( erp7sync_wc_item_charged_rate_ids( $item ) );
		// Grouped by the mapped taxes too: two rates of the same percentage
		// mapped to different Odoo taxes are different discounts. Without a
		// mapping the key is the rates alone, as before.
		$key = implode( '+', $rates ) . ( null === $mapped ? '' : '|' . implode( ',', $mapped ) );
		if ( ! isset( $groups[ $key ] ) ) {
			$groups[ $key ] = array( 'rates' => $rates, 'amount' => 0.0, 'amount_incl_tax' => 0.0 ) + ( null === $mapped ? array() : array( 'odoo_tax_ids' => $mapped ) );
		}
		$groups[ $key ]['amount']          += $off;
		$groups[ $key ]['amount_incl_tax'] += ( (float) $item->get_subtotal() + (float) $item->get_subtotal_tax() ) - ( (float) $item->get_total() + (float) $item->get_total_tax() );
	}
	foreach ( $groups as $key => $group ) {
		$groups[ $key ]['amount']          = round( $group['amount'], 2 );
		$groups[ $key ]['amount_incl_tax'] = round( $group['amount_incl_tax'], 2 );
	}
	return array_values( array_filter( $groups, static function ( $g ) { return $g['amount'] >= 0.01; } ) );
}

/**
 * The tax_rates key for an exported order line, or nothing when not asked for.
 *
 * Absent rather than empty when the setting is off: the connector reads an
 * empty list as "WooCommerce charged no tax here" and untaxes the line.
 *
 * @param WC_Order_Item $item Order item.
 * @return array
 */
function erp7sync_order_line_tax_field( $item ) {
	$rates = erp7sync_order_item_tax_rates( $item );
	if ( null === $rates ) {
		return array();
	}
	$mapped = erp7sync_order_item_mapped_tax_ids( $item );
	return array( 'tax_rates' => $rates ) + ( null === $mapped ? array() : array( 'odoo_tax_ids' => $mapped ) );
}

/**
 * An exported line's unit prices with WooCommerce's tax, for the connector.
 *
 * Lines go to Odoo at WooCommerce's price without tax. Where Odoo's tax on a
 * line is "included in price", Odoo takes the tax out of that price again and
 * the order comes out short by the VAT: 1,160 charged, 1,000 in Odoo
 * (tenganimanje.shop, Odoo 19.4). The connector gives such a line these
 * prices instead. A line WooCommerce did not tax gets neither key, and a
 * connector that predates them ignores them.
 *
 * @param float $total        Line total after any coupon, without tax.
 * @param float $total_tax    Its tax.
 * @param float $subtotal     Line total before any coupon, without tax.
 * @param float $subtotal_tax Its tax.
 * @param int   $quantity     Units on the line.
 * @return array{price_incl_tax?:float,price_before_discount_incl_tax?:float}
 */
function erp7sync_line_prices_with_tax( $total, $total_tax, $subtotal, $subtotal_tax, $quantity ) {
	if ( abs( (float) $total_tax ) < 0.00001 && abs( (float) $subtotal_tax ) < 0.00001 ) {
		return array();
	}
	$quantity = max( 1, absint( $quantity ) );
	return array(
		'price_incl_tax'                 => erp7sync_format_price( ( (float) $total + (float) $total_tax ) / $quantity ),
		'price_before_discount_incl_tax' => erp7sync_format_price( ( (float) $subtotal + (float) $subtotal_tax ) / $quantity ),
	);
}

/**
 * The prices with tax of an order item: product, fee or shipping.
 *
 * Fees and shipping have no coupon, so their price before it is the same.
 *
 * @param WC_Order_Item $item     Order item.
 * @param int           $quantity Units on the line.
 * @return array
 */
function erp7sync_order_item_prices_with_tax( $item, $quantity = 1 ) {
	if ( ! is_object( $item ) || ! method_exists( $item, 'get_total' ) || ! method_exists( $item, 'get_total_tax' ) ) {
		return array();
	}
	$has_subtotal = method_exists( $item, 'get_subtotal' ) && method_exists( $item, 'get_subtotal_tax' );
	return erp7sync_line_prices_with_tax(
		$item->get_total(),
		$item->get_total_tax(),
		$has_subtotal ? $item->get_subtotal() : $item->get_total(),
		$has_subtotal ? $item->get_subtotal_tax() : $item->get_total_tax(),
		$quantity
	);
}

/**
 * Does an order's discount travel to Odoo as a line of its own?
 *
 * Both the export and the "Update Odoo Order" button have to answer this the
 * same way: the answer decides whether a product line carries a discount
 * percentage or goes out at its full price with a compensating line beside it.
 * Answered in two places it drifted, and a line added later would then have the
 * discount taken off twice — or not at all.
 *
 * A named discount product wins over the switch, as the Orders tab promises.
 *
 * @param array|null $settings Unified settings, read when not supplied.
 * @return bool True when the discount is its own line.
 */
function erp7sync_order_discount_as_own_line( $settings = null ) {
	if ( ! is_array( $settings ) ) {
		$settings = get_option( 'erp7sync_integration_settings', array() );
		$settings = is_array( $settings ) ? $settings : array();
	}
	if ( '' !== trim( (string) ( $settings['order_default_discount_product'] ?? '' ) ) ) {
		return true;
	}
	return 'yes' !== ( $settings['order_map_discount_to_product_line'] ?? 'no' );
}

/**
 * Which of the two order-screen update buttons this order may use.
 *
 * Asked by the metabox to decide what to show and by each AJAX handler to
 * decide what to allow, so a button can never be shown that the handler would
 * refuse, nor a hidden one reached by a hand-made request.
 *
 * Both need an order already linked to Odoo: one with no sale order has
 * nothing to update in either direction — the ordinary export is what it
 * wants — and each follows its own direction switch on the Orders tab.
 *
 * @param WC_Order|int|null $order    Order or id.
 * @param array|null        $settings Unified settings, read when not supplied.
 * @return array{odoo:bool,wc:bool,odoo_order_id:int}
 */
function erp7sync_order_update_buttons( $order, $settings = null ) {
	$none = array(
		'odoo'          => false,
		'wc'            => false,
		'odoo_order_id' => 0,
	);

	if ( ! is_object( $order ) ) {
		$order = $order ? wc_get_order( absint( $order ) ) : false;
	}
	if ( ! is_a( $order, 'WC_Order' ) ) {
		return $none;
	}

	$odoo_order_id = absint( erp7sync_get_order_meta( $order, '_erp7sync_order_id', true ) );
	if ( $odoo_order_id <= 0 ) {
		return $none;
	}

	if ( ! is_array( $settings ) ) {
		$settings = get_option( 'erp7sync_integration_settings', array() );
		$settings = is_array( $settings ) ? $settings : array();
	}

	return array(
		'odoo'          => 'yes' === ( $settings['order_wc_to_odoo_enabled'] ?? 'no' ),
		'wc'            => 'yes' === ( $settings['order_odoo_to_wc_enabled'] ?? 'no' ),
		'odoo_order_id' => $odoo_order_id,
	);
}

/**
 * May an Odoo sale order be changed from WooCommerce?
 *
 * Returns '' when it may, or the reason it may not, phrased for an admin to
 * read. A cancelled order is not the order the shop is looking at any more, and
 * a locked one Odoo will refuse to write anyway — better to say so before
 * sending anything than to show the merchant Odoo's own error.
 *
 * Odoo 17+ reports locking in a `locked` boolean with the state left at 'sale';
 * up to 16 it moves the state to 'done'. Both are covered. When `locked` could
 * not be read, Odoo still refuses the write and that error is reported.
 *
 * @param string $state  sale.order state.
 * @param bool   $locked Whether Odoo reports the order locked.
 * @return string Empty when the order may be changed.
 */
function erp7sync_odoo_order_update_blocked_reason( $state, $locked = false ) {
	$state = is_string( $state ) ? strtolower( trim( $state ) ) : '';

	if ( '' === $state ) {
		return __( 'the sale order could not be read from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
	}
	if ( 'cancel' === $state ) {
		return __( 'the sale order is cancelled in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
	}
	if ( $locked || 'done' === $state ) {
		return __( 'the sale order is locked in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
	}
	return '';
}

/**
 * Which of an order's WooCommerce lines have no line in Odoo yet.
 *
 * Matched on the Odoo product id and by count, not one id per line: an order
 * with two lines of the same product, and one such line in Odoo, is missing
 * one — an exact id match would call it complete and leave the shortfall.
 *
 * Lines Odoo has that WooCommerce does not are left alone and not reported.
 * The export adds shipping, discount and fee lines of its own, and someone may
 * have added a line in Odoo by hand; none of that is this function's business,
 * which only ever answers "what is missing".
 *
 * A WooCommerce line whose Odoo product is not known comes back under 'unknown'
 * rather than 'missing'. It may well already be in Odoo under an id this store
 * never recorded, and adding it blind would duplicate it.
 *
 * @param array $wc_lines   line_items from prepare_order_data(), keyed as given.
 * @param array $odoo_lines sale.order.line rows carrying product_id.
 * @return array{missing:int[],unknown:int[]} Keys of $wc_lines.
 */
function erp7sync_missing_odoo_order_lines( array $wc_lines, array $odoo_lines ) {
	$have = array();
	foreach ( $odoo_lines as $odoo_line ) {
		if ( ! is_array( $odoo_line ) || ! isset( $odoo_line['product_id'] ) ) {
			continue;
		}
		// Odoo sends a many2one as [id, label]; a bare id arrives from JSON-2.
		$product_id = is_array( $odoo_line['product_id'] )
			? absint( $odoo_line['product_id'][0] ?? 0 )
			: absint( $odoo_line['product_id'] );
		if ( $product_id > 0 ) {
			$have[ $product_id ] = isset( $have[ $product_id ] ) ? $have[ $product_id ] + 1 : 1;
		}
	}

	$missing = array();
	$unknown = array();
	foreach ( $wc_lines as $key => $wc_line ) {
		$product_id = is_array( $wc_line ) ? absint( $wc_line['product_id'] ?? 0 ) : 0;
		if ( $product_id <= 0 ) {
			$unknown[] = $key;
			continue;
		}
		if ( ! empty( $have[ $product_id ] ) ) {
			--$have[ $product_id ];
			continue;
		}
		$missing[] = $key;
	}

	return array(
		'missing' => $missing,
		'unknown' => $unknown,
	);
}

/**
 * The VAT rates WooCommerce charged on an order's shipping.
 *
 * @param WC_Order $order Order.
 * @return float[]|null As erp7sync_order_item_tax_rates().
 */
function erp7sync_order_shipping_tax_rates( $order ) {
	if ( ! erp7sync_order_line_tax_from_wc() || ! is_object( $order ) ) {
		return null;
	}
	$rates = array();
	foreach ( $order->get_items( 'shipping' ) as $shipping_item ) {
		$rates = array_merge( $rates, (array) erp7sync_order_item_tax_rates( $shipping_item ) );
	}
	return array_values( array_unique( $rates ) );
}

/**
 * What the current product export run left alone, for the progress panel.
 *
 * Unchanged products complete without being sent, and order-import
 * placeholders are left out on purpose; the panel's closing line names both,
 * as the log's "Product export finished" line does (QA BUG-17).
 *
 * @return array{unchanged:int,left_out:int}
 */
function erp7sync_product_export_run_counts() {
	$left = get_option( 'erp7sync_realtime_sync_left_out', array() );
	return array(
		'unchanged' => max( 0, (int) get_option( 'erp7sync_realtime_sync_skipped', 0 ) ),
		'left_out'  => is_array( $left ) ? count( $left ) : 0,
	);
}

/**
 * Will exporting stock count sold goods twice in Odoo? (QA BUG-10)
 *
 * Export Stock writes WooCommerce's quantity into Odoo as on-hand. When orders
 * are exported too, Odoo already holds an open delivery for everything sold,
 * and validating it takes the same goods off a second time. The stock settings
 * use this to warn while both are on.
 *
 * @return bool
 */
function erp7sync_stock_export_counts_orders_twice() {
	return 'yes' === erp7sync_get_setting( 'product_export_stock', 'yes' )
		&& erp7sync_flow_enabled( 'order_export' );
}

function erp7sync_flow_enabled( $type ) {
	$settings = get_option( 'erp7sync_integration_settings', array() );
	$settings = is_array( $settings ) ? $settings : array();

	$on = static function ( $key, $default ) use ( $settings ) {
		return ( isset( $settings[ $key ] ) ? $settings[ $key ] : $default ) === 'yes';
	};

	switch ( (string) $type ) {
		case 'order_export':
			// Master direction switch, then the order-sync feature itself.
			$enabled = $on( 'order_wc_to_odoo_enabled', 'no' )
				&& ( $on( 'order_sync_enabled', 'no' ) || $on( 'order_export_enabled', 'no' ) );
			break;

		case 'order_import':
			$enabled = $on( 'order_odoo_to_wc_enabled', 'no' );
			break;

		case 'customer_export':
			$enabled = $on( 'customer_export_enabled', 'no' );
			break;

		case 'customer_import':
			// Its own switch, and a legacy standalone option rather than a key in
			// the unified settings — that is where the Import tab writes it.
			//
			// Compared against a list rather than cast: (bool) 'no' is TRUE in
			// PHP, so the previous `|| (bool) get_option(...)` fallback reported
			// this flow as enabled whenever the option held the string "no" —
			// i.e. whenever a merchant had explicitly turned it off. The list
			// still accepts the legacy boolean/1 the fallback was there for.
			$erp7sync_customer_import_raw = get_option( 'erp7sync_import_customers', 'no' );
			$enabled = in_array( $erp7sync_customer_import_raw, array( 'yes', '1', 1, true ), true );
			break;

		case 'product_export':
		case 'product_export_extras':
			// The export direction has its own master. This used to read
			// product_sync_enabled — which the UI now labels "Enable Product
			// Import" — so an export-only store could queue an export that the
			// dispatcher then refused to drain, for ever, because a switch about
			// imports was off. The only producer of these rows is the manual
			// Export Products button, so this gate is a kill-switch for work a
			// human started, not a policy about automatic syncing.
			$enabled = $on( 'auto_sync_products', 'no' );
			break;

		case 'product_import':
			$enabled = $on( 'product_sync_enabled', 'yes' );
			break;

		case 'product_import_extras':
			// Images-only on Media queues extras without the product-import master.
			$enabled = $on( 'product_sync_enabled', 'yes' )
				|| ( function_exists( 'erp7sync_image_import_run' ) && erp7sync_image_import_run() );
			break;

		case 'inventory_sync':
			$enabled = $on( 'inventory_sync_enabled', 'yes' );
			break;

		case 'product_realtime':
			// Its own switch, off until the merchant turns the add-on on. Not
			// tied to the product import master: a store may keep products
			// current from Odoo without running the scheduled import at all.
			$enabled = $on( 'realtime_products_enabled', 'no' );
			break;

		default:
			// Unknown types are not the place to invent policy.
			$enabled = true;
			break;
	}

	/**
	 * Filter whether a sync flow is enabled.
	 *
	 * @param bool   $enabled Whether the flow may run.
	 * @param string $type    Queue type.
	 */
	return (bool) apply_filters( 'erp7sync_flow_enabled', $enabled, $type );
}

/**
 * Whether a product is an order-import placeholder that must not be exported.
 *
 * Order import creates a product when a sale line references something
 * WooCommerce does not have. For a variable product that copy is partial by
 * construction — it holds the one variant the order mentioned, not the four
 * Odoo has. Sending it back replaces the template's attribute lines in Odoo and
 * destroys the variants that never reached WooCommerce.
 *
 * A full product import of the template clears the flag (see
 * erp7sync_clear_partial_order_import_flag), because at that point the local
 * copy is complete.
 *
 * @param int $product_id WooCommerce product id.
 * @return bool
 */
function erp7sync_is_partial_order_import_product( $product_id ) {
	$product_id = absint( $product_id );
	if ( ! $product_id ) {
		return false;
	}

	$source = get_post_meta( $product_id, '_erp7sync_import_source', true );
	if ( 'order_import' !== $source ) {
		return false;
	}

	/**
	 * Filter the partial-copy verdict.
	 *
	 * A store that deliberately curates these products in WooCommerce may want
	 * them exported anyway.
	 *
	 * @param bool $is_partial  Whether the product is an incomplete copy.
	 * @param int  $product_id  WooCommerce product id.
	 */
	return (bool) apply_filters( 'erp7sync_is_partial_order_import_product', true, $product_id );
}

/**
 * Mark a product as complete after a full import, so it may be exported again.
 *
 * @param int $product_id WooCommerce product id.
 * @return void
 */
function erp7sync_clear_partial_order_import_flag( $product_id ) {
	$product_id = absint( $product_id );
	if ( ! $product_id ) {
		return;
	}
	if ( 'order_import' === get_post_meta( $product_id, '_erp7sync_import_source', true ) ) {
		update_post_meta( $product_id, '_erp7sync_import_source', 'product_import' );
	}
}

function erp7sync_next_schedule_start( $recurrence ) {
	$schedules = wp_get_schedules();
	$interval  = isset( $schedules[ $recurrence ]['interval'] ) ? (int) $schedules[ $recurrence ]['interval'] : 0;

	// Unknown schedule: an hour is a safer guess than "now".
	if ( $interval < 1 ) {
		return time() + HOUR_IN_SECONDS;
	}

	$now = time();

	try {
		$midnight = new DateTimeImmutable( 'today', wp_timezone() );
		$start    = $midnight->getTimestamp();
	} catch ( Exception $e ) {
		return $now + $interval;
	}

	// Sub-minute schedules have no meaningful boundary to wait for.
	if ( $interval < MINUTE_IN_SECONDS ) {
		return $now + $interval;
	}

	$elapsed = max( 0, $now - $start );
	$next    = $start + ( ( (int) floor( $elapsed / $interval ) + 1 ) * $interval );

	// Guard against a clock/DST edge putting the boundary in the past.
	while ( $next <= $now ) {
		$next += $interval;
	}

	return $next;
}

function erp7sync_api_queue_run_deadline() {
	if ( class_exists( 'ERP7Sync_Cron' ) && ERP7Sync_Cron::$run_deadline > 0.0 ) {
		return (float) ERP7Sync_Cron::$run_deadline;
	}
	return PHP_FLOAT_MAX;
}

/**
 * Whether a failure message describes a temporary condition worth retrying.
 *
 * Rate limiting is the important case: Odoo Online and the service in front of
 * it throttle bulk runs, and a throttled item is not a broken item. Anything
 * not matched here is treated as a real failure, so genuine data errors still
 * fail fast rather than looping.
 *
 * @param string $message Failure message reported by the service.
 * @return bool
 */
/**
 * Remove wc_product_meta_lookup rows for a SKU whose product no longer exists.
 *
 * WooCommerce enforces SKU uniqueness against that lookup table, not against the
 * posts table. Deleting products by any route that skips wp_delete_post() —
 * a direct SQL delete, some bulk-delete plugins — leaves the lookup rows behind,
 * and every later attempt to create a product with one of those SKUs fails
 * permanently against a product that is not there.
 *
 * Only orphans are removed: a row survives whenever its product_id still
 * resolves to a post, so a SKU held by a real product is never freed and genuine
 * duplicates keep failing as they should.
 *
 * @param string $sku Product or variation SKU.
 * @return int Rows removed.
 */
function erp7sync_clear_orphan_sku_lookup( $sku ) {
	global $wpdb;
	$sku = trim( (string) $sku );
	if ( '' === $sku ) {
		return 0;
	}

	$table = $wpdb->prefix . 'wc_product_meta_lookup';

	// phpcs:disable WordPress.DB.DirectDatabaseQuery -- targeted repair of a WooCommerce lookup table; nothing caches it.
	$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
	if ( $exists !== $table ) {
		return 0;
	}

	$deleted = $wpdb->query(
		$wpdb->prepare(
			"DELETE l FROM {$table} l
			LEFT JOIN {$wpdb->posts} p ON p.ID = l.product_id
			WHERE l.sku = %s AND p.ID IS NULL",
			$sku
		)
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery

	return false === $deleted ? 0 : (int) $deleted;
}

/**
 * Whether a save failed because a SKU is held by rows for deleted products.
 *
 * @param string $message Exception message from a WooCommerce save.
 * @return bool
 */
function erp7sync_is_orphan_sku_lookup_error( $message ) {
	return '' !== (string) $message && false !== stripos( (string) $message, 'already present in the lookup table' );
}

/**
 * How many order imports are running in this request (0 when none).
 *
 * Read by the order export, which must never send an order back to Odoo while
 * it is being created or updated from Odoo. The import sets the order's Odoo
 * link only after its first save, and that save already fires the export
 * hooks — so the first order of an import was being exported back as a new
 * Odoo order (QA BUG-04: S00014 came back as S00018).
 *
 * @param int $delta +1 when an import starts, -1 when it ends, 0 to read.
 * @return int
 */
function erp7sync_importing_orders( $delta = 0 ) {
	static $running = 0;
	$running = max( 0, $running + (int) $delta );
	return $running;
}

/**
 * Seconds since a time this plugin stored with current_time( 'mysql' ).
 *
 * Those are in the site's time zone, and PHP runs in UTC under WordPress: read
 * with strtotime() and taken from time(), they are off by the site's offset. So
 * the same clock is read for both.
 *
 * @param mixed $mysql_local Stored time.
 * @return int|null Seconds, or null when there is no time to read.
 */
function erp7sync_seconds_since( $mysql_local ) {
	$then = is_string( $mysql_local ) && '' !== $mysql_local ? strtotime( $mysql_local ) : false;

	return false === $then ? null : strtotime( current_time( 'mysql' ) ) - $then;
}

/**
 * A short code for everything in an order that Odoo could be sent.
 *
 * Two saves of an order with the same code changed nothing worth sending. All of
 * the order counts, other plugins' fields too, because a field mapping can carry
 * any of them; only what WooCommerce and this plugin keep for themselves is left
 * out.
 *
 * @param WC_Order $order Order.
 * @return string
 */
function erp7sync_order_fingerprint( $order ) {
	$own = static function ( $key ) {
		return 1 === preg_match( '/^_(erp7sync|odoo|edit)_/', (string) $key );
	};
	// Amounts are text or numbers depending on where the order came from, and
	// "10.00" from the database is the 10 that was just calculated.
	$plain = static function ( $value ) use ( &$plain ) {
		if ( $value instanceof DateTimeInterface ) {
			return $value->getTimestamp();
		}
		if ( is_object( $value ) ) {
			$value = $value instanceof JsonSerializable ? $value->jsonSerialize() : get_object_vars( $value );
		}
		if ( is_array( $value ) ) {
			return array_map( $plain, $value );
		}
		if ( is_bool( $value ) || null === $value ) {
			return $value ? '1' : '';
		}
		return is_numeric( $value ) ? (string) round( (float) $value, 6 ) : (string) $value;
	};
	$meta = static function ( $object ) use ( $own, $plain ) {
		$pairs = array();
		foreach ( $object->get_meta_data() as $entry ) {
			$data = $entry->get_data();
			if ( ! $own( $data['key'] ) ) {
				$pairs[] = array( $data['key'], $plain( $data['value'] ) );
			}
		}
		return $pairs;
	};

	$types = array( 'line_item', 'shipping', 'fee', 'tax', 'coupon' );
	$data  = array_diff_key(
		$order->get_data(),
		array_flip(
			array(
				'meta_data', 'line_items', 'shipping_lines', 'fee_lines', 'tax_lines', 'coupon_lines',
				'date_modified', 'version', 'recorded_sales', 'recorded_coupon_usage_counts', 'order_stock_reduced',
				'download_permissions_granted', 'new_order_email_sent',
			)
		)
	);
	$items = array();
	foreach ( $order->get_items( $types ) as $id => $item ) {
		$items[] = array( $id, $plain( array_diff_key( $item->get_data(), array( 'meta_data' => 1 ) ) ), $meta( $item ) );
	}

	return md5( (string) wp_json_encode( array( $plain( $data ), $meta( $order ), $items ) ) );
}

/**
 * Why an order must not be exported to Odoo, or '' when it may be.
 *
 * An order that came from Odoo is only ever updated there through its Odoo
 * link. Without that link — mid-import, or an import that failed before
 * saving it — exporting would create a second Odoo order for the same sale.
 *
 * @param WC_Order|int $order Order or order id.
 * @return string Reason, or '' when the order may be exported.
 */
function erp7sync_order_export_blocked_reason( $order ) {
	if ( erp7sync_importing_orders() > 0 ) {
		return 'an order import from Odoo is running';
	}
	$order = is_numeric( $order ) ? wc_get_order( (int) $order ) : $order;
	if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
		return '';
	}
	if ( 'yes' === (string) erp7sync_get_order_meta( $order, '_erp7sync_imported', true )
		&& '' === (string) erp7sync_get_order_meta( $order, '_erp7sync_order_id', true ) ) {
		return 'it came from Odoo and has no Odoo link, so exporting it would create a duplicate';
	}
	return '';
}

/**
 * Run an order import without WooCommerce's order side effects.
 *
 * Creating an imported order and setting its status (Processing, Completed…)
 * fires what WooCommerce does for a sale made in the shop: the new-order and
 * customer order emails go out, and the ordered quantities come off stock. For
 * an order that already happened in Odoo neither is wanted — customers were
 * emailed about old orders, and stock Odoo had already deducted (and the
 * inventory sync owns) was deducted again — and every email is a mail send
 * inside the import, often the slowest thing it does.
 *
 * Both are off for the duration of the callback and restored after, including
 * when it throws. Nested calls keep them off until the outermost one ends.
 *
 * @param callable $callback Work that creates or updates imported orders.
 * @return mixed What the callback returns.
 */
function erp7sync_without_order_side_effects( callable $callback ) {
	static $depth     = 0;
	static $email_ids = array();

	$switches = array(
		'woocommerce_can_reduce_order_stock'                 => '__return_false',
		'woocommerce_payment_complete_reduce_order_stock'    => '__return_false',
		'woocommerce_can_restore_order_stock'                => '__return_false',
		'woocommerce_prevent_adjust_line_item_product_stock' => '__return_true',
		// Deferred emails are sent at shutdown, after the switch is off again.
		'woocommerce_defer_transactional_emails'             => '__return_false',
	);

	if ( 0 === $depth ) {
		$email_ids = array();
		if ( function_exists( 'WC' ) && WC() && is_callable( array( WC(), 'mailer' ) ) ) {
			$erp7sync_mailer = WC()->mailer();
			if ( $erp7sync_mailer && is_callable( array( $erp7sync_mailer, 'get_emails' ) ) ) {
				foreach ( (array) $erp7sync_mailer->get_emails() as $erp7sync_email ) {
					if ( is_object( $erp7sync_email ) && ! empty( $erp7sync_email->id ) ) {
						$email_ids[] = (string) $erp7sync_email->id;
					}
				}
			}
		}
		foreach ( $switches as $erp7sync_hook => $erp7sync_fn ) {
			add_filter( $erp7sync_hook, $erp7sync_fn, 999 );
		}
		foreach ( $email_ids as $erp7sync_id ) {
			add_filter( 'woocommerce_email_enabled_' . $erp7sync_id, '__return_false', 999 );
		}
	}

	++$depth;
	erp7sync_importing_orders( 1 );
	try {
		return $callback();
	} finally {
		erp7sync_importing_orders( -1 );
		--$depth;
		if ( 0 === $depth ) {
			foreach ( $switches as $erp7sync_hook => $erp7sync_fn ) {
				remove_filter( $erp7sync_hook, $erp7sync_fn, 999 );
			}
			foreach ( $email_ids as $erp7sync_id ) {
				remove_filter( 'woocommerce_email_enabled_' . $erp7sync_id, '__return_false', 999 );
			}
		}
	}
}

function erp7sync_is_transient_sync_failure( $message ) {
	$message = strtolower( trim( (string) $message ) );
	if ( '' === $message ) {
		return false;
	}
	$patterns = array(
		// An expired or missing session is recoverable by re-authenticating, which
		// middleware_request now does on 401. Anything that still reaches here —
		// a token that aged out between the check and the send, say — deserves
		// another attempt rather than a permanent FAILED against the order: a long
		// export can easily outlive its token, and 789 orders were written off for
		// exactly that reason.
		'token has expired',
		'token is missing',
		'jwt expired',
		'please login again',
		'too many requests',
		'rate limit',
		'rate-limited',
		'429',
		'timed out',
		'timeout',
		'temporarily unavailable',
		'service unavailable',
		'503',
		'502',
		'504',
		'connection reset',
		'econnreset',
		'etimedout',
		// The connector lost the job rather than rejecting it: a worker restart,
		// deploy or crash makes the queue reclaim it as "stalled". That says
		// nothing about the product, but it was treated as a permanent failure —
		// restarting the connector mid-run silently killed 20 valid products at
		// attempts=0, with no retry.
		'stalled',
		'econnrefused',
		'failed to connect',
		'socket hang up',
		'epipe',
		// DNS. A momentary resolver failure says nothing about the product, but
		// it failed 193 valid rows outright in one two-minute blip because the
		// message did not match anything above.
		'enotfound',
		'getaddrinfo',
		'eai_again',
		'dns',
		// TLS/network transients worth another go.
		'ehostunreach',
		'enetunreach',
		'econnaborted',
	);
	foreach ( $patterns as $pattern ) {
		if ( false !== strpos( $message, $pattern ) ) {
			return true;
		}
	}
	return false;
}

/**
 * How long to wait before retrying a transient failure.
 *
 * Rate limits get a longer pause than a one-off timeout — retrying a throttled
 * request too soon simply earns another 429.
 *
 * @param string $message Failure message reported by the service.
 * @return int Seconds.
 */
function erp7sync_transient_retry_delay( $message ) {
	$message = strtolower( (string) $message );
	$is_rate_limited = ( false !== strpos( $message, 'too many requests' ) )
		|| ( false !== strpos( $message, 'rate limit' ) )
		|| ( false !== strpos( $message, '429' ) );
	/**
	 * Filter the retry delay applied to a temporary sync failure.
	 *
	 * @param int    $delay   Seconds to wait.
	 * @param string $message Failure message.
	 */
	return (int) apply_filters( 'erp7sync_transient_retry_delay', $is_rate_limited ? 120 : 30, $message );
}

/**
 * Clear the running flag for flows that have actually finished, and remember
 * them briefly so the widget can report the outcome.
 *
 * A run leaves its flag set until something reconciles it. The per-tab pollers
 * and cron do that, but neither necessarily fires while the admin sits on an
 * unrelated screen — so a finished import shows as "in progress" indefinitely.
 * This is the one place the widget is allowed to mutate state, and only when
 * there is provably no outstanding work left in the queue.
 *
 * @return array<int, array> Flows finalized on this call.
 */
function erp7sync_finalize_completed_syncs() {
	$just_done = array();

	// Two flows can drive the same queue — product_import alongside
	// realtime_sync in "products" mode. erp7sync_get_active_syncs() already
	// folds those into one row while the run is live; without the same folding
	// here, finishing announced the run twice: once from the counters the run
	// recorded ("24 of 54 synced · 30 failed") and once from a recount of the
	// same queue ("24 of 24 synced"). Keep one completion per queue.
	$erp7sync_seen_queues = array();

	foreach ( erp7sync_sync_flows() as $key => $config ) {
		if ( ! erp7sync_sync_flow_running( $key ) ) {
			continue;
		}

		$queue_type = ( 'realtime_sync' === $key ) ? erp7sync_realtime_queue_type() : $config['queue_type'];
		if ( ! $queue_type || ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
			continue;
		}

		$queue       = new ERP7Sync_Api_Queue();
		$outstanding = (int) $queue->count_by_status( $queue_type, ERP7Sync_Api_Queue::STATUS_PENDING )
			+ (int) $queue->count_by_status( $queue_type, ERP7Sync_Api_Queue::STATUS_PROCESSING )
			+ (int) $queue->count_by_status( $queue_type, ERP7Sync_Api_Queue::STATUS_AWAITING_WEBHOOK )
			+ (int) $queue->count_by_status( $queue_type, ERP7Sync_Api_Queue::STATUS_WEBHOOK_RECEIVED );
		if ( $outstanding > 0 ) {
			continue;
		}
		// The scheduled stock run works on the background processor, not the queue:
		// an empty queue says nothing about it while its batches remain. Clearing the
		// flag then did nothing — the batches keep the flow running — except announce
		// a completion that had not happened.
		if ( 'realtime_sync' === $key && erp7sync_background_batches_pending( 'odoo_wc_realtime_sync' ) > 0 ) {
			continue;
		}

		// Rows of THIS run, the same way the live progress bar counts them.
		//
		// The recount below used the whole queue table. Most flows hide that,
		// because each run deletes the previous run's finished rows before it
		// queues anything — the media import does not, since its rows are
		// queued one product at a time by the product import and there is no
		// single place that opens the run. So a store importing fifteen
		// products was told "Importing media 15/15", then 30/30, then 45/45,
		// one run's worth added each time, until the queue's own two-hour
		// cleanup caught up. Reported from testing after five runs showed 75.
		//
		// A flow with no start stamp counts the whole queue as before:
		// count_by_status_since() falls back on an empty or unusable value.
		$erp7sync_run_since = (string) get_option( $config['prefix'] . '_started_at', '' );
		$erp7sync_tally     = function ( $status ) use ( $queue, $queue_type, $erp7sync_run_since ) {
			return '' !== $erp7sync_run_since && method_exists( $queue, 'count_by_status_since' )
				? (int) $queue->count_by_status_since( $queue_type, $status, $erp7sync_run_since )
				: (int) $queue->count_by_status( $queue_type, $status );
		};
		$done   = $erp7sync_tally( ERP7Sync_Api_Queue::STATUS_COMPLETED );
		$failed = $erp7sync_tally( ERP7Sync_Api_Queue::STATUS_FAILED );

		// The counters the run itself recorded win over a recount of the queue.
		//
		// Failed rows are deleted when the next scheduled run starts, and the
		// widget reads the queue later than the run that finished. Recounting
		// then returned failed=0, so a 54-item run that synced 22 and failed 32
		// was announced as "22 of 22 synced" — the failures vanished and the
		// total shrank to match. The log line was right because it counted at
		// the moment of finalisation; this makes the widget use those same
		// numbers instead of re-deriving them from a queue that gets cleaned.
		$erp7sync_run_done   = get_option( $config['prefix'] . '_successful', null );
		$erp7sync_run_failed = get_option( $config['prefix'] . '_failed', null );
		$erp7sync_has_record = false;
		if ( null !== $erp7sync_run_done && '' !== $erp7sync_run_done ) {
			$done                = (int) $erp7sync_run_done;
			$erp7sync_has_record = true;
		}
		if ( null !== $erp7sync_run_failed && '' !== $erp7sync_run_failed ) {
			$failed              = (int) $erp7sync_run_failed;
			$erp7sync_has_record = true;
		}

		if ( 0 === $done + $failed ) {
			// Nothing queued at all: this flag never had a run behind it, so
			// there is no outcome worth announcing. Just clear it.
			if ( 'transient' === $config['flag_type'] ) {
				delete_transient( $config['flag'] );
			} else {
				update_option( $config['flag'], false );
			}
			continue;
		}

		if ( 'transient' === $config['flag_type'] ) {
			delete_transient( $config['flag'] );
		} else {
			update_option( $config['flag'], false );
		}
		update_option( $config['prefix'] . '_remaining', 0 );
		update_option( $config['prefix'] . '_completed_at', current_time( 'mysql' ) );

		$erp7sync_entry = array(
			'key'    => $key,
			'label'  => erp7sync_flow_label( $key, $config ),
			'total'  => $done + $failed,
			'synced' => $done,
			'failed' => $failed,
		);

		// Same queue as a flow already finalized on this pass. Keep whichever
		// entry the run itself recorded — a recount of a queue whose failed
		// rows have been cleaned reports fewer items and no failures, so
		// letting it win would lose exactly the numbers worth reporting.
		if ( $queue_type && isset( $erp7sync_seen_queues[ $queue_type ] ) ) {
			$erp7sync_at = $erp7sync_seen_queues[ $queue_type ];
			if ( $erp7sync_has_record && $erp7sync_entry['total'] >= $just_done[ $erp7sync_at ]['total'] ) {
				$erp7sync_entry['label']    = $just_done[ $erp7sync_at ]['label'];
				$just_done[ $erp7sync_at ] = $erp7sync_entry;
			}
			continue;
		}

		if ( $queue_type ) {
			$erp7sync_seen_queues[ $queue_type ] = count( $just_done );
		}
		$just_done[] = $erp7sync_entry;
	}

	if ( ! empty( $just_done ) ) {
		set_transient( 'erp7sync_recent_sync_completions', $just_done, MINUTE_IN_SECONDS );
	}

	return $just_done;
}

/**
 * Completions from the last minute, for the widget's "finished" state.
 *
 * @return array<int, array>
 */
function erp7sync_get_recent_completions() {
	$recent = get_transient( 'erp7sync_recent_sync_completions' );
	return is_array( $recent ) ? $recent : array();
}

/**
 * Snapshot of every sync currently running, normalized for the UI.
 *
 * Read-only by design: unlike the per-tab progress endpoints, this never
 * flips running flags or touches the queue, because it is polled from every
 * admin screen.
 *
 * @return array<int, array>
 */
function erp7sync_get_active_syncs() {
	$active = array();

	// Quota-skip counters are written by capped free-plan runs and then linger in
	// the options table. On an unlimited plan they are stale by definition, so
	// never surface a "free plan limit" note to a paying store.
	//
	// Cached read only. This function runs on admin_footer of every admin screen
	// (via the sync widget) and on every progress poll; erp7sync_get_usage()
	// blocks on a 10s HTTP call once its cache expires, which made an ordinary
	// page load wait on the connector. The comment here used to claim this was
	// already a cached read. It was not.
	$usage     = function_exists( 'erp7sync_get_usage_cached' ) ? erp7sync_get_usage_cached() : null;
	$unlimited = is_array( $usage ) && ! empty( $usage['unlimited'] );

	// Two flows can drive the SAME queue — most often product_import together
	// with realtime_sync in "products" mode. They read identical counters, so
	// listing both shows the run twice with the same numbers. Keep one row per
	// queue and remember the other keys so Stop can halt all of them.
	$seen_queue_types = array();

	foreach ( erp7sync_sync_flows() as $key => $config ) {
		if ( ! erp7sync_sync_flow_running( $key ) ) {
			continue;
		}

		$label      = erp7sync_flow_label( $key, $config );
		$queue_type = $config['queue_type'];
		if ( 'realtime_sync' === $key ) {
			$queue_type   = erp7sync_realtime_queue_type();
			$realtime_map = array(
				'product_export'         => __( 'Product export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				'inventory_sync'         => __( 'Inventory sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				'product_import'         => __( 'Product import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				'product_import_extras'  => __( 'Importing media', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			);
			if ( isset( $realtime_map[ $queue_type ] ) ) {
				$label = $realtime_map[ $queue_type ];
			}
		}

		// Already listed under another flow driving the same queue: fold this
		// key into that row rather than repeating it.
		if ( $queue_type && isset( $seen_queue_types[ $queue_type ] ) ) {
			$active[ $seen_queue_types[ $queue_type ] ]['keys'][] = $key;
			continue;
		}

		$total     = (int) get_option( $config['prefix'] . '_count', 0 );
		$remaining = (int) get_option( $config['prefix'] . '_remaining', 0 );
		$failed    = (int) get_option( $config['prefix'] . '_failed', 0 );

		// A realtime run on the background processor — the scheduled stock run — is
		// measured by the items still in its batches. It has no queue rows, so the
		// queue counts below were an earlier, finished Import Inventories run: every
		// row done, none remaining, and the widget showed "19999/19999" with a Stop
		// button for a run that was still working, or had stalled.
		$erp7sync_batches = ( 'realtime_sync' === $key ) ? erp7sync_background_batches_pending( 'odoo_wc_realtime_sync' ) : 0;
		if ( $erp7sync_batches > 0 ) {
			$remaining = max( $erp7sync_batches, erp7sync_background_items_pending( 'odoo_wc_realtime_sync' ) );
			if ( $total < $remaining ) {
				$total = $remaining + max( 0, (int) get_option( $config['prefix'] . '_processed', 0 ) );
			}
		} elseif ( $queue_type && class_exists( 'ERP7Sync_Api_Queue' ) ) {
			// Queue counts are the source of truth when rows exist — the options
			// drift when a run is interrupted.
			$queue = new ERP7Sync_Api_Queue();
			// count_pending() ignores rows in retry backoff (available_at in the
			// future); count them by status instead so a backing-off run doesn't
			// read as finished.
			// Rows of THIS run when the flow stamped its start. Without it, an
			// earlier run's completed and failed rows joined the totals: a 3,942
			// order export opened as "3,996", with 16 failures from an hour before.
			$erp7sync_since = (string) get_option( $config['prefix'] . '_started_at', '' );
			$erp7sync_count = function ( $status ) use ( $queue, $queue_type, $erp7sync_since ) {
				return '' !== $erp7sync_since && method_exists( $queue, 'count_by_status_since' )
					? (int) $queue->count_by_status_since( $queue_type, $status, $erp7sync_since )
					: (int) $queue->count_by_status( $queue_type, $status );
			};
			$pending    = $erp7sync_count( ERP7Sync_Api_Queue::STATUS_PENDING );
			$processing = $erp7sync_count( ERP7Sync_Api_Queue::STATUS_PROCESSING );
			$awaiting   = $erp7sync_count( ERP7Sync_Api_Queue::STATUS_AWAITING_WEBHOOK );
			$deferred   = $erp7sync_count( ERP7Sync_Api_Queue::STATUS_WEBHOOK_RECEIVED );
			$done       = $erp7sync_count( ERP7Sync_Api_Queue::STATUS_COMPLETED );
			$queue_fail = $erp7sync_count( ERP7Sync_Api_Queue::STATUS_FAILED );
			$queue_all  = $pending + $processing + $awaiting + $deferred + $done + $queue_fail;
			if ( $queue_all > 0 ) {
				$total     = $queue_all;
				$remaining = $pending + $processing + $awaiting + $deferred;
				$failed    = $queue_fail;
			}
		}

		$completed = max( 0, $total - $remaining );
		$percent   = $total > 0 ? min( 100, (int) round( ( $completed / $total ) * 100 ) ) : 0;

		if ( $queue_type ) {
			$seen_queue_types[ $queue_type ] = count( $active );
		}

		// The eCommerce flow deliberately stands aside while any product flow is
		// still moving, so listing it then would park a 0% bar under the import
		// for its whole run. Stay out of the widget until it can actually work;
		// the flag is untouched, so it still finalizes normally afterwards.
		$note = '';
		if ( 'product_import_extras' === $key ) {
			$blocking = function_exists( 'erp7sync_product_flow_busy' )
				? erp7sync_product_flow_busy( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT_EXTRAS )
				: '';
			if ( '' !== $blocking ) {
				continue;
			}
			$note = (string) get_option( 'erp7sync_product_import_extras_activity', '' );
		}

		// Jobs the OdooConnector service accepted and has not started for a
		// long time (see ERP7Sync_Cron::record_connector_stall()). Without
		// this the bar sat at 0% with nothing to say why.
		$erp7sync_stall = get_option( 'erp7sync_connector_stalled', array() );
		if ( is_array( $erp7sync_stall ) && $queue_type && in_array( $queue_type, (array) ( $erp7sync_stall['types'] ?? array() ), true )
			&& ( time() - (int) ( $erp7sync_stall['checked_at'] ?? 0 ) ) < HOUR_IN_SECONDS ) {
			$erp7sync_stall_note = sprintf(
				/* translators: %d: minutes */
				__( 'Waiting for the OdooConnector service: nothing has started for %d minutes. See Sync Logs.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				max( 1, (int) ( $erp7sync_stall['minutes'] ?? 0 ) )
			);
			$note = '' === $note ? $erp7sync_stall_note : $note . ' · ' . $erp7sync_stall_note;
		}

		$active[] = array(
			'key'           => $key,
			'keys'          => array( $key ),
			'label'         => $label,
			'note'          => $note,
			'total'         => $total,
			'completed'     => $completed,
			'remaining'     => $remaining,
			'failed'        => $failed,
			'percent'       => $percent,
			'batch_total'   => (int) get_option( $config['prefix'] . '_batch_total', 0 ),
			'quota_skipped' => $unlimited ? 0 : (int) get_option( $config['prefix'] . '_quota_skipped', 0 ),
		);
	}

	// A product import still being started is listed too, so a page loaded while
	// the IDs are read and queued shows the run instead of nothing.
	if ( ! isset( $seen_queue_types['product_import'] ) && erp7sync_product_import_preparing() ) {
		$active[] = array(
			'key'           => 'product_import',
			'keys'          => array( 'product_import' ),
			'label'         => __( 'Product import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'note'          => __( 'Preparing — reading products from Odoo…', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'preparing'     => true,
			'total'         => 0,
			'completed'     => 0,
			'remaining'     => 0,
			'failed'        => 0,
			'percent'       => 0,
			'batch_total'   => 0,
			'quota_skipped' => 0,
		);
	}

	// The same for the Product sync and Import Inventories/Prices buttons.
	$erp7sync_rt_preparing = erp7sync_realtime_sync_preparing();
	if ( '' !== $erp7sync_rt_preparing ) {
		$erp7sync_rt_listed = false;
		foreach ( $active as $erp7sync_row ) {
			$erp7sync_row_keys = isset( $erp7sync_row['keys'] ) ? (array) $erp7sync_row['keys'] : array();
			if ( in_array( 'realtime_sync', $erp7sync_row_keys, true )
				|| ( 'products' === $erp7sync_rt_preparing && in_array( 'product_import', $erp7sync_row_keys, true ) ) ) {
				$erp7sync_rt_listed = true;
				break;
			}
		}
		if ( ! $erp7sync_rt_listed ) {
			$active[] = array(
				'key'           => 'realtime_sync',
				'keys'          => array( 'realtime_sync' ),
				'label'         => 'inventory' === $erp7sync_rt_preparing
					? __( 'Inventory sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
					: ( 'media' === $erp7sync_rt_preparing
						? __( 'Importing media', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
						: __( 'Product import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ),
				'note'          => 'media' === $erp7sync_rt_preparing
					? __( 'Preparing — finding products to import images for…', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
					: __( 'Preparing — collecting products…', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				'preparing'     => true,
				'total'         => 0,
				'completed'     => 0,
				'remaining'     => 0,
				'failed'        => 0,
				'percent'       => 0,
				'batch_total'   => 0,
				'quota_skipped' => 0,
			);
		}
	}

	return $active;
}

/**
 * Ask the connector to drop the work of one kind it has queued for this store.
 *
 * Stop cleared only this site's queue; the batches already handed to the
 * connector ran to their last record, so a stopped export went on writing to
 * Odoo for minutes. Best effort: an older connector has no such request and
 * answers 404, and an unreachable one must not spoil the Stop, so either
 * counts as nothing dropped.
 *
 * @param string $queue_type This site's queue type for the stopped work.
 * @return int Batches the connector dropped.
 */
function erp7sync_stop_connector_work( $queue_type ) {
	$groups = array(
		'product_export'  => 'product_export',
		'inventory_sync'  => 'inventory',
		'order_export'    => 'order_export',
		'customer_export' => 'customer_export',
		'product_import'  => 'product_import',
		'order_import'    => 'order_import',
	);
	$queue_type = (string) $queue_type;
	if ( ! isset( $groups[ $queue_type ] ) ) {
		return 0;
	}
	if ( ! class_exists( 'ERP7Sync_API_JSON2' ) && ! ( function_exists( 'erp7sync_ensure_class' ) && erp7sync_ensure_class( 'ERP7Sync_API_JSON2' ) ) ) {
		return 0;
	}
	$api    = new ERP7Sync_API_JSON2();
	$answer = $api->cancel_connector_work( array( $groups[ $queue_type ] ) );
	if ( is_wp_error( $answer ) ) {
		$status = $answer->get_error_data();
		$status = is_array( $status ) && isset( $status['status'] ) ? (int) $status['status'] : 0;
		if ( 404 !== $status && class_exists( 'ERP7Sync_Logger' ) ) {
			$logger = new ERP7Sync_Logger();
			$logger->warning( sprintf( erp7sync_log_text( 'Stop could not reach the connector, so batches it had already received may still run: %s' ), $answer->get_error_message() ), 'api' );
		}
		return 0;
	}
	return (int) $answer;
}

/**
 * Stop one running sync flow.
 *
 * Canonical implementation used by the global progress widget. It closes three
 * gaps the per-tab stop buttons have:
 *  - customer export had no stop path at all;
 *  - the realtime "products" variant deleted no queue rows, so work continued
 *    after the UI said stopped;
 *  - every stop cleared erp7sync_process_api_queue_all, the dispatcher shared
 *    by ALL queue flows, starving any other sync still running.
 *
 * @param string $flow Flow key from erp7sync_sync_flows().
 * @return array{stopped:bool,deleted:int,label:string,connector_removed?:int}
 */
function erp7sync_stop_sync_flow( $flow ) {
	$flows = erp7sync_sync_flows();
	if ( ! isset( $flows[ $flow ] ) ) {
		return array(
			'stopped' => false,
			'deleted' => 0,
			'label'   => '',
		);
	}

	$config     = $flows[ $flow ];
	$queue_type = ( 'realtime_sync' === $flow ) ? erp7sync_realtime_queue_type() : $config['queue_type'];
	$deleted    = 0;

	// Drop queued work for this flow only.
	if ( $queue_type && class_exists( 'ERP7Sync_Api_Queue' ) ) {
		$queue   = new ERP7Sync_Api_Queue();
		$deleted = (int) $queue->delete_pending_by_type( $queue_type );
	}
	// And what this site had already handed to the connector.
	$connector_removed = erp7sync_stop_connector_work( $queue_type );

	// Cancel the matching WP background process, when the flow uses one.
	$processors = array(
		'order_export'    => 'ERP7Sync_Order_Export',
		'order_import'    => '',
		'product_import'  => 'ERP7Sync_Product_Import',
		'customer_export' => 'ERP7Sync_Customer_Export',
		'realtime_sync'   => 'ERP7Sync_Realtime_Sync',
	);
	// erp7sync_ensure_class(), not class_exists(): the realtime and product import
	// processors load lazily and are not loaded on the Stop request, so a bare
	// class_exists() was false, cancel_process() never ran, and Stop left every
	// background batch working — then refused the next run as "already running".
	if ( ! empty( $processors[ $flow ] )
		&& ( class_exists( $processors[ $flow ] ) || ( function_exists( 'erp7sync_ensure_class' ) && erp7sync_ensure_class( $processors[ $flow ] ) ) ) ) {
		$processor = new $processors[ $flow ]();
		if ( method_exists( $processor, 'cancel_process' ) ) {
			$processor->cancel_process();
		}
	}
	if ( 'realtime_sync' === $flow ) {
		// Whether or not the processor could be loaded: no batch may survive Stop,
		// and a worker holding one must not save it back.
		set_transient( 'erp7sync_realtime_sync_cancelled', 1, 10 * MINUTE_IN_SECONDS );
		$deleted += erp7sync_delete_background_batches( 'odoo_wc_realtime_sync' );
	}
	if ( in_array( $flow, array( 'realtime_sync', 'product_import' ), true ) ) {
		// A run stopped while it was still collecting products from Odoo had
		// queued nothing yet, so everything above found nothing to cancel and
		// this marker was left behind. It outlives the flag it accompanies by
		// ten minutes, and the active-sync list synthesises a "Preparing —
		// collecting products…" row from it on its own: the widget went on
		// saying "Sync in progress" and Stop could be pressed all afternoon
		// without changing anything.
		delete_transient( 'erp7sync_realtime_sync_preparing' );
	}

	// Mark the store as just-stopped. A batch the connector was already in the
	// middle of still reports the records it sent, and results already on their
	// way keep arriving for a while, with no queue row left to match — expected
	// after a Stop, and not worth a warning each time. This suppresses those NEW
	// entries only; nothing already logged is removed.
	set_transient( 'erp7sync_recently_stopped', 1, 10 * MINUTE_IN_SECONDS );

	// Close out the live console before the flag goes, while the append guard
	// still passes. Deliberately not a reset: the admin has just stopped this
	// run and the log is the record of what it managed to do.
	foreach ( erp7sync_sync_log_channels() as $erp7sync_channel => $erp7sync_config ) {
		if ( in_array( $flow, $erp7sync_config['flows'], true ) ) {
			erp7sync_sync_log_append(
				$erp7sync_channel,
				sprintf(
					/* translators: %d: number of queued items cancelled. */
					__( 'Stopped by admin — %d queued items cancelled.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					(int) $deleted
				),
				'warning'
			);
			if ( $connector_removed > 0 ) {
				erp7sync_sync_log_append(
					$erp7sync_channel,
					sprintf(
						/* translators: %d: number of batches the connector dropped. */
						__( 'The connector also dropped %d batches it had not started.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						(int) $connector_removed
					),
					'warning'
				);
			}
			break;
		}
	}

	// Reset the flow's own state.
	if ( 'transient' === $config['flag_type'] ) {
		delete_transient( $config['flag'] );
	} else {
		update_option( $config['flag'], false );
	}
	update_option( $config['prefix'] . '_remaining', 0 );
	update_option( $config['prefix'] . '_count', 0 );
	// A stop, not a completion. Writing _completed_at here made every "Last …
	// completed at" line show the moment of the Stop, and for inventory it also
	// moved the inventory timestamp: a sync stopped at 0 of 40 read as done.
	update_option( $config['prefix'] . '_stopped_at', current_time( 'mysql' ), false );

	if ( 'product_import_extras' === $queue_type || 'media' === (string) get_option( 'erp7sync_realtime_sync_type', '' ) ) {
		delete_option( 'erp7sync_image_import_run' );
	}

	// Batch-cap bookkeeping is keyed by queue type for the realtime variants and
	// by flow prefix elsewhere; clear both so the next run doesn't inherit a
	// stale "capped at N — free plan limit" message.
	$stale_prefixes = array_unique( array_filter( array( $config['prefix'], $queue_type ? 'erp7sync_' . $queue_type : '' ) ) );
	foreach ( $stale_prefixes as $stale_prefix ) {
		delete_option( $stale_prefix . '_batch_total' );
		delete_option( $stale_prefix . '_quota_skipped' );
	}

	// WP_Background_Process leftovers: queued batches, the process lock and the
	// per-flow cron. Without this a "stopped" run resumes on the next tick.
	$identifiers = array(
		'order_export'    => 'wp_odoo_wc_order_export',
		'product_import'  => 'wp_odoo_wc_product_import',
		'customer_export' => 'wp_odoo_wc_customer_export',
		'realtime_sync'   => 'wp_odoo_wc_realtime_sync',
	);
	if ( ! empty( $identifiers[ $flow ] ) ) {
		global $wpdb;
		$identifier = $identifiers[ $flow ];
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Targeted cleanup of this plugin's background-process rows.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $identifier . '_batch_' ) . '%' ) );
		delete_site_transient( $identifier . '_process_lock' );
		wp_clear_scheduled_hook( $identifier . '_cron' );
	}

	// The dispatcher is shared: only leave it cleared when nothing else runs.
	$others_running = false;
	foreach ( array_keys( $flows ) as $other ) {
		if ( $other !== $flow && erp7sync_sync_flow_running( $other ) ) {
			$others_running = true;
			break;
		}
	}
	if ( $others_running ) {
		if ( ! wp_next_scheduled( 'erp7sync_process_api_queue_all' ) ) {
			wp_schedule_single_event( time() + 5, 'erp7sync_process_api_queue_all' );
		}
	} else {
		wp_clear_scheduled_hook( 'erp7sync_process_api_queue_all' );
	}

	if ( class_exists( 'ERP7Sync_Logger' ) ) {
		$logger = new ERP7Sync_Logger();
		$logger->warning( sprintf( erp7sync_log_text( 'Sync stopped by admin: %s (%d queued items cancelled).' ), erp7sync_flow_label( $flow, $config ), $deleted ), 'queue' );
	}

	return array(
		'stopped'           => true,
		'deleted'           => $deleted,
		'label'             => erp7sync_flow_label( $flow, $config ),
		'connector_removed' => $connector_removed,
	);
}

/**
 * Format price for Odoo using the store currency's decimal precision
 * (0 for JPY, 3 for KWD/BHD, etc.).
 *
 * @param float|string $price Price to format.
 * @return float Formatted price.
 */
function erp7sync_format_price( $price ) {
	$decimals = function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2;
	return floatval( number_format( (float) $price, $decimals, '.', '' ) );
}

/**
 * Check if a product is exportable (has required SKU).
 *
 * A product is considered exportable if:
 * - Simple product: has a SKU
 * - Variable product: parent doesn't need SKU, but ALL variations must have SKU
 *
 * @param int $product_id The ID of the product to check.
 * @return bool Returns true if the product is exportable, false otherwise.
 */
function erp7sync_is_product_exportable( $product_id ) {
	$product = wc_get_product( $product_id );
	
	if ( ! $product ) {
		return false;
	}

	// Initialize logger for error logging.
	$logger = class_exists( 'ERP7Sync_Logger' ) ? new ERP7Sync_Logger() : null;

	// Handle variation products (check parent's variations).
	if ( $product->is_type( 'variation' ) ) {
		$parent_product = wc_get_product( $product->get_parent_id() );
		
		if ( ! $parent_product ) {
			return false;
		}

		$variations = $parent_product->get_children();

		// Check each variation has SKU.
		foreach ( $variations as $variation_id ) {
			$variation = wc_get_product( $variation_id );

			if ( ! $variation || ! $variation->get_sku() ) {
				$error_message = sprintf(
					'Product variant "%s" (ID: %d) of variable product "%s" (ID: %d) has missing/invalid SKU. This product will not be exported.',
					$variation ? $variation->get_name() : 'Unknown',
					$variation_id,
					$parent_product->get_name(),
					$parent_product->get_id()
				);

				if ( $logger ) {
					$logger->error( $error_message, 'product' );
				}

				// Store error in product meta.
				update_post_meta( $parent_product->get_id(), '_odoo_sync_error', $error_message );
				update_post_meta( $parent_product->get_id(), '_odoo_sync_error_date', current_time( 'mysql' ) );

				return false;
			}
		}

		// All variations have SKU.
		return true;
	}

	// Handle variable products (check all variations).
	if ( $product->is_type( 'variable' ) ) {
		$variations = $product->get_children();

		// Check each variation has SKU.
		foreach ( $variations as $variation_id ) {
			$variation = wc_get_product( $variation_id );
			$variation_sku = $variation ? $variation->get_sku() : '';

			// Variation must exist and have SKU (and SKU must be different from parent if parent has one).
			if ( ! $variation || ! $variation_sku || $variation_sku === $product->get_sku() ) {
				$error_message = sprintf(
					'Product variant "%s" (ID: %d) of variable product "%s" (ID: %d) has missing/invalid SKU. This product will not be exported.',
					$variation ? $variation->get_name() : 'Unknown',
					$variation_id,
					$product->get_name(),
					$product->get_id()
				);

				if ( $logger ) {
					$logger->error( $error_message, 'product' );
				}

				// Store error in product meta.
				update_post_meta( $product->get_id(), '_odoo_sync_error', $error_message );
				update_post_meta( $product->get_id(), '_odoo_sync_error_date', current_time( 'mysql' ) );

				return false;
			}
		}

		// All variations have SKU.
		return true;
	}

	// Handle simple products (must have SKU).
	if ( $product->get_sku() ) {
		return true;
	}

	// Simple product without SKU.
	$error_message = sprintf(
		'Product "%s" (ID: %d) has missing/invalid SKU. This product will not be exported.',
		$product->get_name(),
		$product_id
	);

	if ( $logger ) {
		$logger->error( $error_message, 'product' );
	}

	// Store error in product meta.
	update_post_meta( $product_id, '_odoo_sync_error', $error_message );
	update_post_meta( $product_id, '_odoo_sync_error_date', current_time( 'mysql' ) );

	return false;
}

/**
 * The status pill shown beside the plan name on the Plans card.
 *
 * A subscription row can still read "active" long after its paid period ended:
 * a cancel-at-period-end leaves the row alone and waits for the service to
 * close it, and when that closing event never arrives the row keeps the word
 * for ever. The card printed the raw status, so a merchant saw a green ACTIVE
 * pill directly above a button offering them a free trial, beside a "next
 * billing date" weeks in the past.
 *
 * The date decides, as it already does everywhere else on that screen —
 * is_subscription_active() is what the rest of the card reasons with. Keeping
 * the decision here means the pill cannot drift away from the page around it.
 *
 * A cancellation keeps saying "Canceled" whether or not its term has run out:
 * that is the more specific truth, and the merchant already knows they
 * cancelled.
 *
 * @param string $status        Raw subscription status from the record.
 * @param bool   $is_active     Whether the subscription is active, date included.
 * @param bool   $is_terminated Whether it was force-ended by an operator.
 * @param bool   $is_canceled   Whether the merchant cancelled it.
 * @return array{label:string,class:string} Empty label when there is nothing to show.
 */
function erp7sync_subscription_status_pill( $status, $is_active, $is_terminated = false, $is_canceled = false ) {
	$status = is_scalar( $status ) ? trim( (string) $status ) : '';
	if ( '' === $status ) {
		return array(
			'label' => '',
			'class' => '',
		);
	}

	if ( $is_terminated ) {
		$class = 'sync-status-error';
	} elseif ( $is_canceled ) {
		$class = 'sync-status-muted';
	} elseif ( 'active' === $status ) {
		// The row says active; only the date can contradict it.
		$class = $is_active ? 'sync-status-success' : 'sync-status-muted';
	} else {
		$class = 'sync-status-warning';
	}

	// Never the word "active" on a subscription this screen has already decided
	// is not. Why it ended does not change that: the connector guards against a
	// terminated row whose status a later webhook rewrites back to "active",
	// and that is precisely the state that would otherwise paint a red ACTIVE
	// on a store that has been cut off.
	$label = ucfirst( $status );
	if ( 'active' === $status && ! $is_active ) {
		$label = __( 'Ended', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
	}

	return array(
		'label' => $label,
		'class' => $class,
	);
}

/**
 * Whether the current site has an active ERP7 Sync subscription.
 *
 * @return bool
 */
function erp7sync_has_active_subscription() {
	// The service's own verdict wins, as it does on every banner, meter and
	// sidebar: it is the only party that knows what this store is paying for.
	// Reading the local row first is what let the header show "Pro plan active"
	// from a leftover row while the page below offered a free trial.
	if ( function_exists( 'erp7sync_get_usage_cached' ) ) {
		$erp7sync_usage = erp7sync_get_usage_cached();
		if ( is_array( $erp7sync_usage ) && isset( $erp7sync_usage['unlimited'] ) ) {
			return (bool) $erp7sync_usage['unlimited'];
		}
	}

	// No verdict to read: fall back to the local record, loading the validator
	// on demand — it is included only for admin, cron and REST requests, and a
	// bare class_exists() made every other context answer "paid" by default.
	if ( ! function_exists( 'erp7sync_ensure_class' ) || ! erp7sync_ensure_class( 'ERP7Sync_SaaS_Validator' ) ) {
		// Genuinely unknown. Stay generous rather than metering a paying store
		// against the free limits because a class could not be loaded.
		return true;
	}
	$status = ERP7Sync_SaaS_Validator::get_instance()->get_subscription_status();
	return ! empty( $status['has_active'] );
}

/**
 * Relative path of the Pro plugin main file under wp-content/plugins.
 *
 * @return string
 */
function erp7sync_get_pro_plugin_basename() {
	return apply_filters( 'erp7sync_pro_plugin_basename', 'erp7-solutions-sync-for-odoo-and-woocommerce-pro/erp7-solutions-sync-for-odoo-and-woocommerce-pro.php' );
}

/**
 * Whether the Pro add-on plugin files are installed (active or not).
 *
 * @return bool
 */
function erp7sync_is_pro_installed() {
	$basename = erp7sync_get_pro_plugin_basename();
	$path     = WP_PLUGIN_DIR . '/' . $basename;
	if ( file_exists( $path ) ) {
		return true;
	}
	return (bool) apply_filters( 'erp7sync_is_pro_installed', false );
}

/**
 * Whether the Pro add-on plugin is active.
 *
 * @return bool
 */
function erp7sync_is_pro_active() {
	if ( defined( 'ERP7SYNC_PRO_ACTIVE' ) && ERP7SYNC_PRO_ACTIVE ) {
		return true;
	}
	if ( ! function_exists( 'is_plugin_active' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	if ( function_exists( 'is_plugin_active' ) && is_plugin_active( erp7sync_get_pro_plugin_basename() ) ) {
		return true;
	}
	return (bool) apply_filters( 'erp7sync_is_pro_active', false );
}

/**
 * Admin URL to open/activate Pro.
 *
 * @return string
 */
/**
 * URL for one of the plugin's admin tabs, and optionally a sub-tab.
 *
 * Central so that a tab being merged or renamed is a one-line change here
 * rather than a hunt through every caller. Built as a plain function, not a
 * method, because the dashboards and the root plugin file link to tabs without
 * loading the settings class.
 *
 * @param string $tab    Top-level tab slug.
 * @param string $subtab Optional sub-tab slug.
 * @param array  $args   Extra query args (filters, flags).
 * @return string
 */
function erp7sync_admin_tab_url( $tab, $subtab = '', $args = array() ) {
	$query = array(
		'page' => 'wc-odoo-settings',
		'tab'  => sanitize_key( $tab ),
	);

	if ( '' !== $subtab ) {
		$query['subtab'] = sanitize_key( $subtab );
	}

	if ( ! empty( $args ) && is_array( $args ) ) {
		$query = array_merge( $query, $args );
	}

	return add_query_arg( $query, admin_url( 'admin.php' ) );
}

function erp7sync_get_pro_admin_url() {
	if ( erp7sync_is_pro_active() ) {
		return admin_url( 'admin.php?page=wc-odoo-settings&tab=products' );
	}
	if ( erp7sync_is_pro_installed() ) {
		return admin_url( 'plugins.php?s=ERP7+Sync+for+Odoo+Pro' );
	}
	return erp7sync_get_pro_purchase_url();
}

/**
 * All feature keys shipped in this plugin (WordPress.org Guideline 5: fully functional).
 *
 * @return string[]
 */
function erp7sync_get_plugin_features() {
	$defaults = array(
		'connection',
		'products',
		'product_import',
		'product_export',
		'product_sync',
		'inventory',
		'realtime_products',
		'orders',
		'customers',
	);
	return apply_filters( 'erp7sync_plugin_features', $defaults );
}

/**
 * Backward-compatible alias.
 *
 * @return string[]
 */
function erp7sync_get_lite_features() {
	return erp7sync_get_plugin_features();
}

/**
 * Backward-compatible alias (no separate Pro feature list in .org plugin).
 *
 * @return string[]
 */
function erp7sync_get_pro_features() {
	return array();
}

/**
 * Backward-compatible alias.
 *
 * @return string[]
 */
function erp7sync_get_free_features() {
	return erp7sync_get_plugin_features();
}

/**
 * Human-readable labels for the Features tab.
 *
 * @return string[]
 */
/**
 * URL where subscribers download the Pro plugin zip (hosted on the main site).
 *
 * @return string
 */
function erp7sync_get_pro_download_url() {
	return apply_filters( 'erp7sync_pro_download_url', 'https://wp.odooconnector.cloud/pro-plugin' );
}

/**
 * Full plugin feature set grouped by area, for the Features tab showcase.
 * Everything listed ships in the WordPress.org plugin with no feature lock.
 *
 * @return array<string, array{icon: string, title: string, items: string[]}>
 */
function erp7sync_get_feature_groups() {
	$groups = array(
		'products' => array(
			'icon'  => 'products',
			'free'  => true,
			'title' => __( 'Products', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'items' => array(
				__( 'Product import & export with variations', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'Stock & price synchronization', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'SKU mapping with automatic generation', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'Product images and descriptions', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'Real-time updates via webhooks', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			),
		),
		'orders' => array(
			'icon'  => 'cart',
			'free'  => true,
			'title' => __( 'Orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'items' => array(
				__( 'Two-way order sync (WooCommerce ↔ Odoo)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'Export on checkout or on a schedule', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'Scheduled order import from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'Order status mapping & status sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'Keep WooCommerce order numbers in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'Background queue with batch progress', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			),
		),
		'invoicing' => array(
			'icon'  => 'media-spreadsheet',
			'free'  => true,
			'title' => __( 'Invoicing & Payments', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'items' => array(
				__( 'Invoice creation by order status', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'Mark invoices paid or in payment', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'Automatic payment registration', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'Payment gateway → journal mapping', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'Refund sync with credit notes', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			),
		),
		'customers' => array(
			'icon'  => 'groups',
			'free'  => true,
			'title' => __( 'Customers', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'items' => array(
				__( 'Customer export (WooCommerce → Odoo)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'Real-time customer export on account changes', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'Customer import (Odoo → WooCommerce)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'Guest order support', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'Default customer mapping', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			),
		),
		'platform' => array(
			'icon'  => 'admin-tools',
			'free'  => true,
			'title' => __( 'Platform', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'items' => array(
				__( 'HPOS (High-Performance Order Storage) compatible', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'Multi-company, warehouse & fiscal positions', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'Authenticated webhook callbacks', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'Custom field mapping, both directions, with conditions', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'Sync logs & connection monitoring', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				__( 'Supports Odoo 16 to 20', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			),
		),
	);
	return apply_filters( 'erp7sync_feature_groups', $groups );
}

function erp7sync_get_free_feature_labels() {
	$labels = array(
		__( 'API connection & connection test', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		__( 'Order import & export (with invoicing)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		__( 'Scheduled automation & logging', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
	);
	return apply_filters( 'erp7sync_free_feature_labels', $labels );
}

/**
 * Backward-compatible alias (no premium-only plugin features).
 *
 * @return string[]
 */
function erp7sync_get_premium_feature_labels() {
	return array();
}

/**
 * Whether a feature requires a paid unlock in plugin code (always false on WordPress.org).
 *
 * @param string $feature Feature key.
 * @return bool
 */
function erp7sync_feature_requires_subscription( $feature ) {
	unset( $feature );
	return false;
}

/**
 * Lite monthly order sync allowance.
 *
 * @return int
 */
function erp7sync_get_lite_order_sync_monthly_limit() {
	return (int) apply_filters( 'erp7sync_lite_order_sync_monthly_limit', 10 );
}

/**
 * Current calendar month key (site timezone).
 *
 * @return string Y-m
 */
function erp7sync_get_order_sync_month_key() {
	return gmdate( 'Y-m', current_time( 'timestamp' ) );
}

/**
 * Ensure monthly order counter is for the current month; reset if needed.
 *
 * @return int Used count this month.
 */
function erp7sync_get_order_sync_count_this_month() {
	$month = erp7sync_get_order_sync_month_key();
	$stored_month = (string) get_option( 'erp7sync_order_sync_month', '' );
	if ( $stored_month !== $month ) {
		update_option( 'erp7sync_order_sync_month', $month, false );
		update_option( 'erp7sync_order_sync_count', 0, false );
		return 0;
	}
	return absint( get_option( 'erp7sync_order_sync_count', 0 ) );
}

/**
 * Remaining Lite order syncs this month (from local usage hint; service enforces the real limit).
 *
 * Returns null when Pro is active or a paid middleware plan is confirmed (unlimited UI).
 *
 * @return int|null
 */
function erp7sync_get_order_sync_remaining_this_month() {
	if ( erp7sync_is_pro_active() ) {
		return null;
	}
	$limit = erp7sync_get_lite_order_sync_monthly_limit();
	$used  = erp7sync_get_order_sync_count_this_month();
	return max( 0, $limit - $used );
}

/**
 * Order sync is never hard-blocked in the plugin (Guideline 5).
 *
 * Kept for backward-compatible callers; always returns true. OdooConnector enforces
 * the free monthly allowance (Guideline 6).
 *
 * @return bool
 */
function erp7sync_can_sync_order_this_month() {
	return true;
}

/**
 * Increment successful order sync counter (Lite dashboard hint only).
 *
 * @return int New count.
 */
function erp7sync_increment_order_sync_count() {
	$used = erp7sync_get_order_sync_count_this_month();
	$next = $used + 1;
	update_option( 'erp7sync_order_sync_count', $next, false );
	update_option( 'erp7sync_order_sync_month', erp7sync_get_order_sync_month_key(), false );
	return $next;
}

/**
 * Whether the current site may use a feature (always true — Guideline 5).
 *
 * OdooConnector may enforce service plan limits; this plugin does not lock built-in code.
 *
 * @param string $feature Feature key.
 * @return bool
 */
function erp7sync_can_use_feature( $feature ) {
	// This plugin ships no feature lock (default true). The Pro add-on filters
	// this to mirror the OdooConnector service's plan entitlement in the UI,
	// so users see a clear "requires a plan" panel instead of raw API errors.
	return (bool) apply_filters( 'erp7sync_can_use_feature', true, (string) $feature );
}

/**
 * External URL to get the Pro add-on.
 *
 * @return string
 */
function erp7sync_get_pro_purchase_url() {
	$url = 'https://odooconnector.cloud/pricing';
	return apply_filters( 'erp7sync_pro_purchase_url', $url );
}

/**
 * Message when a sync action failed (not a plugin feature lock).
 *
 * @return string
 */
function erp7sync_premium_subscription_message() {
	return sprintf(
		/* translators: %s: Features tab link */
		__( 'Sync could not complete. Check your connection and OdooConnector service plan on the %s tab.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'<a href="' . esc_url( admin_url( 'admin.php?page=wc-odoo-settings&tab=features' ) ) . '">' . esc_html__( 'Plans', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</a>'
	);
}

/**
 * Human-friendly label for a log context slug.
 *
 * @param string $context Context slug (e.g. 'product-import').
 * @return string
 */
function erp7sync_humanize_log_context( $context ) {
	$map = array(
		'api'             => __( 'Odoo API', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'order'           => __( 'Orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'order_sync'      => __( 'Orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'order-import'    => __( 'Order import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'order-export'    => __( 'Order export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'product'         => __( 'Products', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'product-import'  => __( 'Product import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'product-export'  => __( 'Product export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'customer'        => __( 'Customers', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'customer-export' => __( 'Customer export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'customer-import' => __( 'Customer import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'inventory'       => __( 'Inventory', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'connection'      => __( 'Connection', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'billing'         => __( 'Billing', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'subscription'    => __( 'Subscription', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'queue'           => __( 'Sync queue', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'cache'           => __( 'Cache', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'cron'            => __( 'Scheduler', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'bootstrap'       => __( 'Plugin startup', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
	);
	$context = (string) $context;
	if ( isset( $map[ $context ] ) ) {
		return $map[ $context ];
	}
	return ucwords( str_replace( array( '-', '_' ), ' ', $context ) );
}

/**
 * Translate a technical log message into a plain-language summary.
 *
 * Returns the friendly text plus the original message when a rewrite happened
 * (so the UI can keep the technical detail available), or the original text
 * unchanged when no pattern matched.
 *
 * @param string $message Raw log message.
 * @return array { text: string, raw: string|null }
 */
function erp7sync_humanize_log_message( $message ) {
	$message  = (string) $message;
	$patterns = array(
		array(
			'/^JSON-2 got (\d+) for ([\w\.]+)\/(\w+)\. Retrying in \d+s \(attempt (\d+)\/(\d+)\)/',
			/* translators: 1: HTTP status, 2: Odoo action description, 3: attempt, 4: max attempts */
			__( 'Odoo returned a temporary error (HTTP %1$s) during "%2$s" — retrying automatically (attempt %3$s of %4$s).', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			array( 1, 'action:2:3', 4, 5 ),
		),
		array(
			'/^JSON-2 error (\d+) for ([\w\.]+)\/(\w+):/',
			/* translators: 1: HTTP status, 2: Odoo action description */
			__( 'Odoo rejected a request (HTTP %1$s) during "%2$s". The order/record may still have synced — check the related entry above.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			array( 1, 'action:2:3' ),
		),
		array(
			'/cURL error 7: Failed to connect/',
			__( 'Could not reach the OdooConnector service — it appears to be offline or unreachable from this server.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			array(),
		),
		array(
			'/cURL error 28|Operation timed out/',
			__( 'The OdooConnector service took too long to respond (timeout). It may be busy — the operation will be retried.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			array(),
		),
		array(
			'/^Registration failed:/',
			__( 'Could not sign this store in to the OdooConnector service. Check the connection settings and that the service is reachable.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			array(),
		),
		array(
			'/quota_exceeded|used the free allowance/',
			__( 'The free plan\'s monthly order-sync allowance is used up. Further orders will sync next month, or upgrade on the Plans tab.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			array(),
		),
		array(
			'/subscription_required/',
			__( 'This feature needs an active paid plan — the service declined the request. See the Plans tab.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			array(),
		),
		array(
			'/^Webhook callback: unsupported queue type/',
			__( 'A sync result arrived for a feature that is not installed (usually the Pro add-on is missing or inactive).', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			array(),
		),
	);

	// Odoo model/method → readable action phrases.
	$action_names = array(
		'sale.order/create'            => __( 'creating the order in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'sale.order/write'             => __( 'updating the order in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'sale.order.line/search_read'  => __( 'reading order lines from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'account.move/create'          => __( 'creating the invoice in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'account.move/action_post'     => __( 'posting the invoice in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'res.partner/create'           => __( 'creating the customer in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'res.partner/write'            => __( 'updating the customer in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'product.product/create'       => __( 'creating the product in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'product.product/search_read'  => __( 'looking up products in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'product.template/search_read' => __( 'looking up products in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
	);

	foreach ( $patterns as $entry ) {
		list( $regex, $template, $arg_spec ) = $entry;
		if ( ! preg_match( $regex, $message, $m ) ) {
			continue;
		}
		$args = array();
		foreach ( $arg_spec as $spec ) {
			if ( is_int( $spec ) ) {
				$args[] = $m[ $spec ] ?? '';
			} elseif ( 0 === strpos( (string) $spec, 'action:' ) ) {
				$parts  = explode( ':', (string) $spec );
				$key    = ( $m[ (int) $parts[1] ] ?? '' ) . '/' . ( $m[ (int) $parts[2] ] ?? '' );
				$args[] = $action_names[ $key ] ?? $key;
			}
		}
		$text = $args ? vsprintf( $template, $args ) : $template;
		return array(
			'text' => $text,
			'raw'  => $message,
		);
	}

	return array(
		'text' => $message,
		'raw'  => null,
	);
}

/**
 * Enqueue the Zoho SalesIQ support chat widget on the plugin's admin settings
 * pages (all customers, free and Pro, can reach support).
 *
 * Loads ONLY on the plugin's own settings screen and is disclosed in the
 * readme "External services" section (wordpress.org requirement for remote
 * scripts). The handle matches the one older Pro builds used, so having both
 * plugins active never loads the widget twice.
 *
 * @param string $hook Current admin page hook (unused; page checked directly).
 * @return void
 */
function erp7sync_enqueue_zoho_salesiq_admin( $hook ) {
	unset( $hook );
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin page check.
	$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';
	if ( 'wc-odoo-settings' !== $page ) {
		return;
	}

	$widget_url = apply_filters(
		'erp7sync_salesiq_widget_url',
		'https://salesiq.zohopublic.in/widget?wc=siqbd0fb293ea018cb26292edffe2d11b48117525ffc989124701cf21f602bc5c74'
	);
	if ( empty( $widget_url ) ) {
		return;
	}

	wp_enqueue_script(
		'erp7sync-pro-zoho-salesiq', // Same handle as legacy Pro builds: prevents double-loading.
		esc_url_raw( $widget_url ),
		array(),
		null, // External widget; Zoho controls versioning.
		true
	);
}
add_action( 'admin_enqueue_scripts', 'erp7sync_enqueue_zoho_salesiq_admin', 20 );

/**
 * Info message about OdooConnector service allowance (not a plugin lock).
 *
 * @return string
 */
function erp7sync_free_tier_info_message() {
	// Server-reported per-bucket usage is authoritative; check it FIRST (the
	// local order counter goes null whenever catalog features are active).
	$usage = function_exists( 'erp7sync_get_usage_cached' ) ? erp7sync_get_usage_cached() : null;
	if ( is_array( $usage ) && ! empty( $usage['unlimited'] ) ) {
		return sprintf(
			/* translators: %s: Features tab link */
			__( 'Manage your OdooConnector service plan on the %s tab.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'<a href="' . esc_url( admin_url( 'admin.php?page=wc-odoo-settings&tab=features' ) ) . '">' . esc_html__( 'Plans', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</a>'
		);
	}

	$remaining = erp7sync_get_order_sync_remaining_this_month();
	$limit     = erp7sync_get_lite_order_sync_monthly_limit();
	if ( null === $remaining && ! is_array( $usage ) ) {
		return sprintf(
			/* translators: %s: Features tab link */
			__( 'Manage your OdooConnector service plan on the %s tab.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'<a href="' . esc_url( admin_url( 'admin.php?page=wc-odoo-settings&tab=features' ) ) . '">' . esc_html__( 'Plans', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</a>'
		);
	}
	if ( is_array( $usage ) && ! empty( $usage['buckets']['orders'] ) ) {
		$b = $usage['buckets'];
		return sprintf(
			/* translators: 1,3,5: remaining orders/products/customers; 2,4,6: each one's monthly allowance; 7: Features tab link */
			__( 'OdooConnector free plan: %1$d of %2$d orders, %3$d of %4$d products and %5$d of %6$d customers left this month (limits enforced by the service, not disabled in this plugin). See %7$s.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			(int) ( $b['orders']['remaining'] ?? 0 ),
			(int) ( $b['orders']['limit'] ?? 0 ),
			(int) ( $b['products']['remaining'] ?? 0 ),
			(int) ( $b['products']['limit'] ?? 0 ),
			(int) ( $b['customers']['remaining'] ?? 0 ),
			(int) ( $b['customers']['limit'] ?? 0 ),
			'<a href="' . esc_url( admin_url( 'admin.php?page=wc-odoo-settings&tab=features' ) ) . '">' . esc_html__( 'Plans', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</a>'
		);
	}

	// With no per-bucket answer to hand, say what is known about orders and
	// describe the allowance from the last answer the service gave rather than
	// repeating the order figure as though it covered products and customers.
	$erp7sync_allowance = erp7sync_free_plan_allowance();
	if ( ! is_array( $erp7sync_allowance ) ) {
		$erp7sync_allowance = array(
			'orders'    => (int) $limit,
			'products'  => (int) $limit,
			'customers' => (int) $limit,
		);
	}
	return sprintf(
		/* translators: 1: estimated remaining order syncs, 2: the monthly allowance, e.g. "10 orders, 10 products and 10 customers", 3: Features tab link */
		__( 'OdooConnector free plan: about %1$d order syncs left this month. The monthly allowance is %2$s, enforced by the service and not disabled in this plugin. See %3$s.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		(int) $remaining,
		erp7sync_free_plan_allowance_phrase( $erp7sync_allowance ),
		'<a href="' . esc_url( admin_url( 'admin.php?page=wc-odoo-settings&tab=features' ) ) . '">' . esc_html__( 'Plans', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</a>'
	);
}

/**
 * Message when the OdooConnector service reports free order allowance exhausted.
 *
 * @return string
 */
function erp7sync_service_quota_exceeded_message( $bucket = 'orders' ) {
	$erp7sync_bucket_labels = array(
		'orders'    => __( 'order', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'products'  => __( 'product', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'customers' => __( 'customer', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
	);
	$erp7sync_bucket_label = isset( $erp7sync_bucket_labels[ $bucket ] ) ? $erp7sync_bucket_labels[ $bucket ] : $erp7sync_bucket_labels['orders'];
	// The bucket that ran out has its own allowance; the shared constant is only
	// the fallback for a store the service has not answered yet.
	$erp7sync_allowance    = erp7sync_free_plan_allowance();
	$erp7sync_bucket_limit = ( is_array( $erp7sync_allowance ) && isset( $erp7sync_allowance[ $bucket ] ) )
		? (int) $erp7sync_allowance[ $bucket ]
		: erp7sync_get_lite_order_sync_monthly_limit();
	return sprintf(
		/* translators: 1: that bucket's monthly limit, 2: Features tab link, 3: bucket label (order/product/customer) */
		__( 'OdooConnector reports you have used the free allowance of %1$d %3$s syncs for this month. Subscribe on the %2$s tab for a paid service plan, or wait until next month.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		$erp7sync_bucket_limit,
		'<a href="' . esc_url( admin_url( 'admin.php?page=wc-odoo-settings&tab=features' ) ) . '">' . esc_html__( 'Plans', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</a>',
		$erp7sync_bucket_label
	);
}

/**
 * Whether the middleware API confirms an active paid subscription for this site.
 *
 * Unlike erp7sync_has_active_subscription(), this does not use local DB fallback so auth
 * can still send plan_type "free" when WordPress has stale billing data.
 *
 * @return bool
 */
function erp7sync_has_middleware_confirmed_subscription() {
	if ( ! class_exists( 'ERP7Sync_Middleware_API' ) || ! class_exists( 'ERP7Sync_Subscription_Manager' ) ) {
		return false;
	}
	$middleware_api = new ERP7Sync_Middleware_API();
	$manager = new ERP7Sync_Subscription_Manager();
	$response = $middleware_api->get_subscription_status( site_url() );
	$data = $manager->normalize_subscription_data( $response );
	if ( empty( $data['contract_id'] ) ) {
		return false;
	}
	return $manager->is_subscription_active( $data );
}

/**
 * Plan type sent to the middleware on auth when no paid subscription is active.
 *
 * @return string Empty when paid/Pro; otherwise typically "free".
 */
function erp7sync_get_auth_plan_type() {
	if ( erp7sync_is_pro_active() || erp7sync_has_middleware_confirmed_subscription() ) {
		return '';
	}
	return apply_filters( 'erp7sync_auth_plan_type', 'free' );
}

/**
 * User-facing message when middleware requires a subscription before connecting.
 *
 * @param string $middleware_url Connector server URL shown in the error.
 * @return string
 */
function erp7sync_subscription_required_message( $middleware_url = '' ) {
	$middleware_url = is_string( $middleware_url ) ? trim( $middleware_url ) : '';
	if ( '' === $middleware_url && function_exists( 'erp7sync_get_connector_api_url' ) ) {
		$middleware_url = erp7sync_get_connector_api_url();
	}
	if ( '' === $middleware_url && defined( 'ERP7SYNC_MIDDLEWARE_URL' ) ) {
		$middleware_url = ERP7SYNC_MIDDLEWARE_URL;
	}
	return sprintf(
		/* translators: 1: connector server URL, 2: Features tab link */
		__( 'The connector server (%1$s) rejected authentication. Check your connection settings or manage billing on the %2$s tab.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		$middleware_url ? $middleware_url : __( 'connector server', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'<a href="' . esc_url( admin_url( 'admin.php?page=wc-odoo-settings&tab=features' ) ) . '">' . esc_html__( 'Plans', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</a>'
	);
}

/**
 * Stop an AJAX handler when the requested feature is not available.
 *
 * @param string $feature Feature key.
 * @return void
 */
function erp7sync_ajax_deny_unless_feature( $feature ) {
	// No lock in this plugin's own code (erp7sync_can_use_feature defaults to
	// true); the Pro add-on filters the check to mirror service entitlement.
	if ( erp7sync_can_use_feature( $feature ) ) {
		return;
	}
	wp_send_json_error(
		array(
			'message' => __( 'This feature requires an active OdooConnector plan. See the Plans tab to subscribe.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'code'    => 'subscription_required',
		),
		403
	);
}

/**
 * Whether a WP_Error / message indicates order sync quota exhaustion.
 *
 * @param mixed $error WP_Error, array, or string.
 * @return bool
 */
function erp7sync_is_service_quota_error( $error ) {
	$code    = '';
	$message = '';
	if ( is_wp_error( $error ) ) {
		$code    = (string) $error->get_error_code();
		$message = (string) $error->get_error_message();
		$data    = $error->get_error_data();
		if ( is_array( $data ) ) {
			if ( ! empty( $data['code'] ) ) {
				$code = (string) $data['code'];
			}
			if ( ! empty( $data['error'] ) ) {
				$code = (string) $data['error'];
			}
		}
	} elseif ( is_array( $error ) ) {
		$code    = isset( $error['code'] ) ? (string) $error['code'] : ( isset( $error['error'] ) ? (string) $error['error'] : '' );
		$message = isset( $error['message'] ) ? (string) $error['message'] : '';
	} elseif ( is_string( $error ) ) {
		$message = $error;
	}
	$haystack = strtolower( $code . ' ' . $message );
	return false !== strpos( $haystack, 'quota_exceeded' )
		|| false !== strpos( $haystack, 'free order sync' )
		|| false !== strpos( $haystack, 'order sync quota' )
		|| false !== strpos( $haystack, 'lite order sync' );
}

/**
 * Note a product an export left out on purpose: a placeholder the order import
 * made, which stands for something Odoo already has.
 *
 * Counted apart from failures. These were reported as failed ("31 of 33 synced
 * · 2 failed") though nothing went wrong, and not named, so the summary sent
 * people looking for an error that was not there (QA retest #3).
 *
 * @param int    $product_id Product id.
 * @param string $name       Product name.
 * @return void
 */
function erp7sync_note_export_left_out( $product_id, $name ) {
	$left_out = get_option( 'erp7sync_realtime_sync_left_out', array() );
	$left_out = is_array( $left_out ) ? $left_out : array();
	$left_out[ absint( $product_id ) ] = sanitize_text_field( (string) $name );
	update_option( 'erp7sync_realtime_sync_left_out', $left_out, false );
}

/**
 * One-line summary of a finished sync run.
 *
 * "100 imported, 1 failed" leaves the reader to add up what the run was
 * supposed to do. Stating the total makes the shortfall obvious at a glance,
 * and matches the progress the store watched while it ran:
 *
 *   Product import finished: 100 of 101 synced · 1 failed
 *   Order import finished: 1000 of 1000 synced
 *
 * @param string $label  Flow name, already translated, e.g. "Product import".
 * @param int    $done   Items that synced.
 * @param int    $failed Items that failed.
 * @return string
 */
function erp7sync_sync_summary_message( $label, $done, $failed, $skipped = 0 ) {
	$done    = max( 0, (int) $done );
	$failed  = max( 0, (int) $failed );
	$skipped = max( 0, (int) $skipped );
	$total   = $done + $failed;

	// `$done` counts rows that finished, and a record skipped because nothing
	// changed finishes without touching Odoo. Reporting those as "synced"
	// overstates the run: on a stable catalogue almost every product is skipped,
	// so the line would claim a thousand syncs for a few minutes of no work.
	if ( $skipped > 0 ) {
		$synced = max( 0, $done - $skipped );
		if ( $failed < 1 ) {
			return sprintf(
				/* translators: 1: flow name, 2: number actually synced, 3: number unchanged, 4: total */
				__( '%1$s finished: %2$d synced, %3$d unchanged (of %4$d)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				$label,
				$synced,
				$skipped,
				$total
			);
		}
		return sprintf(
			/* translators: 1: flow name, 2: number synced, 3: number unchanged, 4: total, 5: number failed */
			__( '%1$s finished: %2$d synced, %3$d unchanged (of %4$d) · %5$d failed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			$label,
			$synced,
			$skipped,
			$total,
			$failed
		);
	}

	if ( $failed < 1 ) {
		return sprintf(
			/* translators: 1: flow name, 2: number synced, 3: total */
			__( '%1$s finished: %2$d of %3$d synced', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			$label,
			$done,
			$total
		);
	}

	return sprintf(
		/* translators: 1: flow name, 2: number synced, 3: total, 4: number failed */
		_n(
			'%1$s finished: %2$d of %3$d synced · %4$d failed',
			'%1$s finished: %2$d of %3$d synced · %4$d failed',
			$failed,
			'erp7-solutions-sync-for-odoo-and-woocommerce'
		),
		$label,
		$done,
		$total,
		$failed
	);
}

/**
 * Find the Odoo record a log line is about, and link to it.
 *
 * "Product import FAILED: Odoo template 895 — 4 of 4 variant(s) have no
 * internal reference" tells an admin what is wrong but leaves them to search
 * Odoo for record 895 by hand, for every failure in the list. The id is right
 * there in the message; this turns it into a link.
 *
 * Ids are read from the message rather than stored per row so it works for
 * every line already in the log, not only ones written from now on.
 *
 * @param string $message Log message.
 * @return array{url: string, label: string}|null Link, or null when there is nothing to link to.
 */
function erp7sync_log_odoo_link( $message ) {
	$message = (string) $message;
	if ( '' === $message ) {
		return null;
	}

	// Most specific first: a line naming a variant should link to the variant.
	$patterns = array(
		array( '/\bOdoo variant:?\s*(\d+)/i', 'product.product', __( 'Open variant in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ),
		array( '/\bvariant\s+(\d+)\b/i', 'product.product', __( 'Open variant in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ),
		array( '/\bOdoo template\s+(\d+)/i', 'product.template', __( 'Open product in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ),
		array( '/\btemplate\s+(\d+)\b/i', 'product.template', __( 'Open product in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ),
		array( '/\b(?:Odoo )?sale order\s+(\d+)/i', 'sale.order', __( 'Open order in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ),
		array( '/\(Odoo ID:\s*(\d+)\)/i', 'product.template', __( 'Open product in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ),
	);

	foreach ( $patterns as $pattern ) {
		if ( preg_match( $pattern[0], $message, $matches ) ) {
			$url = erp7sync_get_odoo_record_url( absint( $matches[1] ), $pattern[1] );
			if ( '' !== $url ) {
				return array(
					'url'   => $url,
					'label' => $pattern[2],
				);
			}
			return null;
		}
	}

	return null;
}

/**
 * Build a link to a record in the Odoo web UI.
 *
 * Odoo 17+ uses the new-style /odoo/{app}/{id} URLs for sale orders; older
 * versions (and unknown versions) use the /web#id= form URL, which modern
 * Odoo still redirects correctly.
 *
 * @param int    $record_id Odoo record id.
 * @param string $model     Odoo model, e.g. 'sale.order'.
 * @return string URL, or '' when the Odoo URL is not configured or the id is invalid.
 */
function erp7sync_get_odoo_record_url( $record_id, $model = 'sale.order' ) {
	$record_id = absint( $record_id );
	$base      = untrailingslashit( trim( (string) erp7sync_get_setting( 'odoo_url' ) ) );

	if ( ! $record_id || '' === $base ) {
		return '';
	}

	$version_raw = (string) erp7sync_get_setting( 'version' );
	if ( '' === $version_raw ) {
		$version_raw = (string) get_option( 'erp7sync_version', get_option( 'erp7sync_odoo_version', '' ) );
	}
	$version = (float) $version_raw;

	if ( $version >= 17 && 'sale.order' === $model ) {
		$url = $base . '/odoo/sales/' . $record_id;
	} elseif ( $version >= 17 && 'product.template' === $model ) {
		$url = $base . '/odoo/products/' . $record_id;
	} elseif ( $version >= 17 && 'product.product' === $model ) {
		// Variants have no /odoo/... route of their own; the form URL opens the
		// variant record directly and modern Odoo honours it.
		$url = $base . '/web#id=' . $record_id . '&model=product.product&view_type=form';
	} else {
		$url = $base . '/web#id=' . $record_id . '&model=' . rawurlencode( $model ) . '&view_type=form';
	}

	/**
	 * Filter the Odoo web UI URL for a record.
	 *
	 * @param string $url       Built URL.
	 * @param int    $record_id Odoo record id.
	 * @param string $model     Odoo model.
	 */
	return apply_filters( 'erp7sync_odoo_record_url', $url, $record_id, $model );
}

/**
 * Fetch the store's service usage summary (per-bucket free-tier counters).
 *
 * Server-authoritative: GET {connector}/usage with the store's API token.
 * Cached in a transient (5 min; 2 min negative cache) so settings pages don't
 * hit the service on every load.
 *
 * @param bool $force_refresh Skip the cache.
 * @return array|null Summary array or null when unavailable.
 */
function erp7sync_get_usage( $force_refresh = false ) {
	$cached = get_transient( 'erp7sync_usage_summary' );
	// Just after a checkout the service may still be finalizing the payment, so
	// a cached "free" verdict can be a few seconds out of date. During that
	// short window re-ask on every read until the answer flips to unlimited —
	// otherwise the store looks free until the cache expires.
	$erp7sync_awaiting_upgrade = ( ! $force_refresh && false !== $cached && ( ! is_array( $cached ) || empty( $cached['unlimited'] ) ) )
		? (bool) get_transient( 'erp7sync_subscription_recheck' )
		: false;

	if ( ! $force_refresh && ! $erp7sync_awaiting_upgrade && false !== $cached ) {
		return is_array( $cached ) ? $cached : null;
	}

	$token = get_option( 'erp7sync_api_token', '' );
	$settings = function_exists( 'erp7sync_get_settings' ) ? erp7sync_get_settings() : array();
	$api_url = isset( $settings['api_url'] ) ? trailingslashit( (string) $settings['api_url'] ) : '';

	if ( '' === $token || '' === $api_url ) {
		set_transient( 'erp7sync_usage_summary', 'unavailable', 2 * MINUTE_IN_SECONDS );
		return null;
	}

	$erp7sync_usage_fetch = static function ( $token ) use ( $api_url ) {
		return wp_remote_get(
			$api_url . 'usage',
			array(
				'timeout' => 10,
				'headers' => array( 'Authorization' => 'Bearer ' . $token ),
			)
		);
	};

	$response = $erp7sync_usage_fetch( $token );
	$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );

	// Expired token (30-min JWTs): re-authenticate once and retry.
	if ( 401 === $code && class_exists( 'ERP7Sync_API' ) ) {
		$erp7sync_api = new ERP7Sync_API();
		if ( method_exists( $erp7sync_api, 'authenticate' ) ) {
			$erp7sync_api->authenticate();
			$token = get_option( 'erp7sync_api_token', '' );
			if ( '' !== $token ) {
				$response = $erp7sync_usage_fetch( $token );
				$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			}
		}
	}

	if ( 200 !== $code ) {
		set_transient( 'erp7sync_usage_summary', 'unavailable', 2 * MINUTE_IN_SECONDS );
		return null;
	}

	$body = json_decode( wp_remote_retrieve_body( $response ), true );
	$data = is_array( $body ) && isset( $body['data'] ) && is_array( $body['data'] ) ? $body['data'] : null;
	if ( null === $data || empty( $data['buckets'] ) ) {
		set_transient( 'erp7sync_usage_summary', 'unavailable', 2 * MINUTE_IN_SECONDS );
		return null;
	}

	// The upgrade landed — stop the post-checkout re-check window.
	if ( ! empty( $data['unlimited'] ) ) {
		delete_transient( 'erp7sync_subscription_recheck' );
	}

	set_transient( 'erp7sync_usage_summary', $data, 5 * MINUTE_IN_SECONDS );
	// Keep the last good answer past the cache window so the polled paths have
	// something to show without going to the network. Not autoloaded: it is
	// read on admin screens only.
	update_option( 'erp7sync_usage_summary_last', $data, false );
	return $data;
}

/**
 * This store's recent payments, from the connector.
 *
 * Read with the store's own token: the connector answers for the store the
 * token belongs to and nothing else. A Stripe invoice page shows the payer's
 * name, email and billing address, so this never goes through the /pricing
 * endpoints, which answer for whatever domain they are handed.
 *
 * Cached for ten minutes; a payment is not something that changes by the second,
 * and the Plans tab should not wait on Stripe's data each time it opens.
 *
 * @param bool $force_refresh Skip the cache.
 * @param int  $limit         How many rows, newest first (1–100).
 * @return array|null Rows newest first, or null when unavailable.
 */
function erp7sync_get_billing_history( $force_refresh = false, $limit = 12 ) {
	$limit     = max( 1, min( 100, (int) $limit ) );
	// The card and the full Billing history page ask for different amounts;
	// each keeps its own cache so one never serves the other a short list.
	$cache_key = 12 === $limit ? 'erp7sync_billing_history' : 'erp7sync_billing_history_' . $limit;
	$cached    = get_transient( $cache_key );
	if ( ! $force_refresh && false !== $cached ) {
		return is_array( $cached ) ? $cached : null;
	}

	$token    = get_option( 'erp7sync_api_token', '' );
	$settings = function_exists( 'erp7sync_get_settings' ) ? erp7sync_get_settings() : array();
	$api_url  = isset( $settings['api_url'] ) ? trailingslashit( (string) $settings['api_url'] ) : '';
	if ( '' === $token || '' === $api_url ) {
		set_transient( $cache_key, 'unavailable', 2 * MINUTE_IN_SECONDS );
		return null;
	}

	// $limit belongs in the closure too: without it the request went out as
	// "?limit=" and the page's choice of how many rows to show never left the
	// store — every caller silently got the service's default.
	$fetch = static function ( $token ) use ( $api_url, $limit ) {
		return wp_remote_get(
			$api_url . 'billing/transactions?limit=' . $limit,
			array(
				'timeout' => 10,
				'headers' => array( 'Authorization' => 'Bearer ' . $token ),
			)
		);
	};

	$response = $fetch( $token );
	$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );

	// Expired token (30-min JWTs): re-authenticate once and retry.
	if ( 401 === $code && class_exists( 'ERP7Sync_API' ) ) {
		$erp7sync_api = new ERP7Sync_API();
		if ( method_exists( $erp7sync_api, 'authenticate' ) ) {
			$erp7sync_api->authenticate();
			$token = get_option( 'erp7sync_api_token', '' );
			if ( '' !== $token ) {
				$response = $fetch( $token );
				$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			}
		}
	}

	if ( 200 !== $code ) {
		set_transient( $cache_key, 'unavailable', 2 * MINUTE_IN_SECONDS );
		return null;
	}

	$body = json_decode( wp_remote_retrieve_body( $response ), true );
	if ( ! is_array( $body ) || ! isset( $body['data'] ) || ! is_array( $body['data'] ) ) {
		set_transient( $cache_key, 'unavailable', 2 * MINUTE_IN_SECONDS );
		return null;
	}

	set_transient( $cache_key, $body['data'], 10 * MINUTE_IN_SECONDS );
	return $body['data'];
}

/**
 * The monthly and yearly Pro plans offered side by side on the Plans tab.
 *
 * Monthly is the first plan that does not bill yearly — the same plan the card
 * showed before yearly billing existed, since the connector lists plans
 * cheapest first. Yearly is the first plan billed once a year. No yearly plan
 * means no switch: the card is exactly what it was.
 *
 * @param array $plans Slug => plan, as the connector lists them.
 * @return array { monthly: string, yearly: string } Slugs, '' when absent.
 */
function erp7sync_plan_pair( $plans ) {
	$pair = array(
		'monthly' => '',
		'yearly'  => '',
	);
	foreach ( (array) $plans as $slug => $plan ) {
		$period   = is_array( $plan ) && isset( $plan['billing_period'] ) ? strtolower( (string) $plan['billing_period'] ) : 'month';
		$interval = is_array( $plan ) && isset( $plan['billing_interval'] ) ? (int) $plan['billing_interval'] : 1;
		if ( 'year' === $period ) {
			if ( '' === $pair['yearly'] && $interval <= 1 ) {
				$pair['yearly'] = (string) $slug;
			}
		} elseif ( '' === $pair['monthly'] ) {
			$pair['monthly'] = (string) $slug;
		}
	}
	return $pair;
}

/**
 * Whether pressing a plan's subscribe button is the move from monthly to
 * yearly on a live card subscription, which the Switch to yearly page does in
 * place (billing/change-plan) instead of through a second checkout.
 *
 * Only for the card: the PayPal button keeps its own move. Only for a plan
 * that is active at Stripe (sub_…): a cancelled or failing one cannot be
 * changed in place and still gets the checkout.
 *
 * @param array|false $existing  The store's subscription, as the connector reports it.
 * @param string      $plan_slug The plan pressed.
 * @param string      $gateway   '' for the card, 'paypal'.
 * @param array       $plans     Slug => plan, as the connector lists them.
 * @return bool
 */
function erp7sync_subscribe_is_yearly_switch( $existing, $plan_slug, $gateway, $plans ) {
	if ( '' !== (string) $gateway || ! is_array( $existing ) ) {
		return false;
	}
	$status   = isset( $existing['status'] ) ? (string) $existing['status'] : '';
	$contract = isset( $existing['contract_id'] ) ? (string) $existing['contract_id'] : '';
	$period   = isset( $existing['billing_period'] ) ? strtolower( (string) $existing['billing_period'] ) : '';
	if ( 'active' !== $status || 0 !== strpos( $contract, 'sub_' ) || 'year' === $period ) {
		return false;
	}
	$pair = erp7sync_plan_pair( $plans );
	return '' !== $pair['yearly'] && (string) $plan_slug === $pair['yearly'];
}

/**
 * How a plan can be paid for, as the connector lists it.
 *
 * Card (Stripe) always. A connector too old to send `gateways` sold by card
 * only, so a missing or empty list means exactly that.
 *
 * @param array $plan One plan from erp7sync_get_connector_pricing_plans().
 * @return string[] 'stripe', and 'paypal' when offered.
 */
function erp7sync_plan_gateways( $plan ) {
	$listed   = ( is_array( $plan ) && isset( $plan['gateways'] ) && is_array( $plan['gateways'] ) ) ? $plan['gateways'] : array();
	$gateways = array( 'stripe' );
	if ( in_array( 'paypal', $listed, true ) ) {
		$gateways[] = 'paypal';
	}
	return $gateways;
}

/**
 * The payment gateway a Subscribe button asked for: 'paypal', or '' for the
 * card checkout every store had before. Anything else is treated as card.
 *
 * @param mixed $value Posted value.
 * @return string
 */
function erp7sync_requested_gateway( $value ) {
	return 'paypal' === sanitize_key( (string) $value ) ? 'paypal' : '';
}

/**
 * Whether a contract id names a subscription that exists at a payment
 * gateway: a Stripe subscription (sub_…) or a PayPal one (I-…). A Stripe
 * Checkout Session (cs_…) is only a checkout that was started.
 *
 * @param string $contract_id Contract id.
 * @return bool
 */
function erp7sync_is_billed_subscription_id( $contract_id ) {
	$contract_id = (string) $contract_id;
	return 0 === strpos( $contract_id, 'sub_' ) || 1 === preg_match( '/^I-[A-Z0-9]+$/', $contract_id );
}

/**
 * Whether the browser may be sent to this URL to pay or change how it pays:
 * Stripe's checkout or PayPal's own site, over https, and nowhere else.
 *
 * @param string $url URL from the connector.
 * @return bool
 */
function erp7sync_is_billing_redirect_host( $url ) {
	$url = (string) $url;
	if ( '' === $url || 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) ) {
		return false;
	}
	$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
	return in_array( $host, array( 'checkout.stripe.com', 'www.paypal.com', 'www.sandbox.paypal.com' ), true );
}

/**
 * The plan a store paying by card may move to PayPal, or '' when it may not.
 *
 * Offered only to a healthy Stripe subscription (not cancelled, failing or
 * already on PayPal) whose own plan the connector offers with PayPal. The
 * store keeps its plan; only how it pays changes, from the end of the period
 * it has already paid for.
 *
 * @param array|false $subscription The store's subscription, as the connector reports it.
 * @param array       $plans        Slug => plan, from erp7sync_get_connector_pricing_plans().
 * @return string Plan slug.
 */
function erp7sync_paypal_move_slug( $subscription, $plans ) {
	if ( ! is_array( $subscription ) || 'active' !== ( isset( $subscription['status'] ) ? (string) $subscription['status'] : '' ) ) {
		return '';
	}
	if ( 0 !== strpos( isset( $subscription['contract_id'] ) ? (string) $subscription['contract_id'] : '', 'sub_' ) ) {
		return '';
	}
	$slug = isset( $subscription['plan_id'] ) ? sanitize_key( (string) $subscription['plan_id'] ) : '';
	if ( '' === $slug || ! isset( $plans[ $slug ] ) ) {
		return '';
	}
	return in_array( 'paypal', erp7sync_plan_gateways( $plans[ $slug ] ), true ) ? $slug : '';
}

/**
 * Whether a subscription id is a PayPal subscription (I-…).
 *
 * @param string $id Contract id from the connector.
 * @return bool
 */
function erp7sync_is_paypal_subscription_id( $id ) {
	return 1 === preg_match( '/^I-[A-Z0-9]+$/', (string) $id );
}

/**
 * The plan a store paying with PayPal may move back to card, or '' when it may not.
 *
 * Offered to a healthy PayPal subscription whose plan is still sold. Every plan
 * can be paid by card. The card is first charged when the PayPal period ends,
 * and the connector cancels PayPal once the card is in place.
 *
 * @param array|false $subscription The store's subscription, as the connector reports it.
 * @param array       $plans        Slug => plan, from erp7sync_get_connector_pricing_plans().
 * @return string Plan slug.
 */
function erp7sync_card_move_slug( $subscription, $plans ) {
	if ( ! is_array( $subscription ) || 'active' !== ( isset( $subscription['status'] ) ? (string) $subscription['status'] : '' ) ) {
		return '';
	}
	if ( ! erp7sync_is_paypal_subscription_id( isset( $subscription['contract_id'] ) ? $subscription['contract_id'] : '' ) ) {
		return '';
	}
	$slug = isset( $subscription['plan_id'] ) ? sanitize_key( (string) $subscription['plan_id'] ) : '';
	return ( '' !== $slug && isset( $plans[ $slug ] ) ) ? $slug : '';
}

/**
 * The plan a cancelled PayPal subscription resubscribes to, or '' when this is
 * not one.
 *
 * PayPal cannot reopen a cancelled subscription, so resubscribing starts a new
 * one for the same plan, by PayPal or by card. The connector starts it when
 * the paid period ends, so nothing is charged twice.
 *
 * @param array|false $subscription The store's subscription, as the connector reports it.
 * @param array       $plans        Slug => plan, from erp7sync_get_connector_pricing_plans().
 * @return string Plan slug.
 */
function erp7sync_paypal_resubscribe_slug( $subscription, $plans ) {
	if ( ! is_array( $subscription ) || ! in_array( isset( $subscription['status'] ) ? (string) $subscription['status'] : '', array( 'canceled', 'cancelled' ), true ) ) {
		return '';
	}
	if ( ! erp7sync_is_paypal_subscription_id( isset( $subscription['contract_id'] ) ? $subscription['contract_id'] : '' ) ) {
		return '';
	}
	$slug = isset( $subscription['plan_id'] ) ? sanitize_key( (string) $subscription['plan_id'] ) : '';
	return ( '' !== $slug && isset( $plans[ $slug ] ) ) ? $slug : '';
}

/**
 * What paying yearly saves over twelve monthly payments.
 *
 * "2 months free" only when that is exactly what it is; otherwise the real
 * percentage, worked out from the prices set in the connector — never a
 * number written into the plugin.
 *
 * @param float $monthly Price per month.
 * @param float $yearly  Price per year.
 * @return array { amount: float, percent: int, per_month: float, label: string } — label '' when there is no saving.
 */
function erp7sync_yearly_saving( $monthly, $yearly ) {
	$monthly = (float) $monthly;
	$yearly  = (float) $yearly;
	$twelve  = $monthly * 12;
	$saved   = round( $twelve - $yearly, 2 );
	$result  = array(
		'amount'    => max( 0, $saved ),
		'percent'   => 0,
		'per_month' => $yearly > 0 ? round( $yearly / 12, 2 ) : 0,
		'label'     => '',
	);
	if ( $monthly <= 0 || $yearly <= 0 || $saved <= 0 ) {
		return $result;
	}
	$result['percent'] = (int) round( $saved / $twelve * 100 );
	$free_months       = $saved / $monthly;
	if ( abs( $free_months - round( $free_months ) ) < 0.005 && round( $free_months ) >= 1 ) {
		$months          = (int) round( $free_months );
		/* translators: %d: number of months */
		$result['label'] = sprintf( _n( '%d month free', '%d months free', $months, 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $months );
	} elseif ( $result['percent'] >= 1 ) {
		/* translators: %d: percentage saved, e.g. 17 */
		$result['label'] = sprintf( __( 'Save %d%%', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $result['percent'] );
	}
	return $result;
}

/**
 * Forget what the connector said this store is on and can buy: the plans, the
 * add-ons that came with them, and where the Real-Time Product Sync switch
 * stands. All three change the moment a plan or an add-on is bought or changed.
 *
 * @return void
 */
function erp7sync_forget_plan_answers() {
	delete_transient( 'erp7sync_connector_pricing_plans' );
	delete_transient( 'erp7sync_connector_pricing_addons' );
	delete_transient( 'erp7sync_realtime_products_status' );
}

/**
 * Whether a saved answer says "no paid plan" about a store that has one.
 *
 * The answers are saved for minutes, and a payment can be confirmed after the
 * store is already back from checkout, or without it ever coming back. Until
 * the saved answer ran out, a store that had just paid was not offered the
 * add-on. When this says yes the saved answers are already dropped, so the
 * caller asks again. Once a minute at most: a connector that keeps saying so is
 * not asked on every page load.
 *
 * @param string $reason The connector's reason in the saved answer.
 * @return bool
 */
function erp7sync_plan_answer_outdated( $reason ) {
	if ( 'subscription_required' !== (string) $reason
		|| get_transient( 'erp7sync_plan_answer_reread' )
		|| ! erp7sync_has_active_subscription() ) {
		return false;
	}
	set_transient( 'erp7sync_plan_answer_reread', 1, MINUTE_IN_SECONDS );
	erp7sync_forget_plan_answers();
	return true;
}

/**
 * Forget every cached answer about this store's subscription, so the Plans tab
 * shows the change it just made rather than what was true a minute ago.
 *
 * @param int $user_id Admin whose validator cache to clear.
 * @return void
 */
function erp7sync_clear_subscription_caches( $user_id = 0 ) {
	$domain = site_url();
	erp7sync_forget_plan_answers();
	if ( function_exists( 'erp7sync_flush_usage_cache' ) ) {
		erp7sync_flush_usage_cache();
	}
	foreach ( array( 'erp7sync_subscription_' . md5( $domain ), 'erp7sync_payment_method', 'erp7sync_billing_history', 'erp7sync_billing_history_100', 'erp7sync_usage_summary' ) as $key ) {
		delete_transient( $key );
	}
	if ( class_exists( 'ERP7Sync_SaaS_Validator' ) ) {
		$validator = new ERP7Sync_SaaS_Validator();
		$validator->clear_domain_cache( $domain );
		if ( $user_id ) {
			$validator->clear_cache( $user_id );
		}
	}
}

/**
 * The confirmation for switching to yearly: what is charged today, the credit
 * for the unused part of the month, and when it renews — then the button.
 *
 * @param array|WP_Error|null $preview   From the connector, or why it could not be priced.
 * @param string              $plan_slug The yearly plan.
 * @return string HTML.
 */
function erp7sync_render_plan_change( $preview, $plan_slug ) {
	if ( is_wp_error( $preview ) ) {
		return '<p class="erp7sync-plan-change__problem" role="alert">' . esc_html( $preview->get_error_message() ) . '</p>';
	}
	if ( ! is_array( $preview ) ) {
		return '<p class="erp7sync-card-on-file__note">' . esc_html__( 'We couldn’t price the switch right now. Try again in a few minutes.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</p>';
	}
	if ( isset( $preview['gateway'] ) && 'paypal' === $preview['gateway'] ) {
		return erp7sync_render_paypal_plan_change( $preview, $plan_slug );
	}
	$currency = isset( $preview['currency'] ) ? (string) $preview['currency'] : 'usd';
	$due      = (float) ( $preview['due_now'] ?? 0 );
	$credit   = (float) ( $preview['credit'] ?? 0 );
	$price    = (float) ( $preview['new_price'] ?? 0 );
	$renews   = ! empty( $preview['renews_at'] ) ? date_i18n( get_option( 'date_format' ), (int) $preview['renews_at'] ) : '';
	$in_trial = ! empty( $preview['in_trial'] );

	$rows  = '<div class="erp7sync-subscription-dates__row"><dt>' . esc_html__( 'Yearly plan', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</dt><dd>' . esc_html( erp7sync_format_billing_amount( $price, $currency ) ) . '</dd></div>';
	if ( $credit > 0 ) {
		$rows .= '<div class="erp7sync-subscription-dates__row"><dt>' . esc_html__( 'Credit for the unused part of this month', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</dt><dd>−' . esc_html( erp7sync_format_billing_amount( $credit, $currency ) ) . '</dd></div>';
	}
	// Every step Stripe applies, so what is shown adds up to what is charged.
	$adjust  = round( (float) ( $preview['adjustments'] ?? 0 ), 2 );
	$balance = round( (float) ( $preview['balance_applied'] ?? 0 ), 2 );
	if ( abs( $adjust ) >= 0.01 ) {
		$rows .= '<div class="erp7sync-subscription-dates__row"><dt>' . esc_html__( 'Tax and adjustments', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</dt><dd>' . ( $adjust < 0 ? '−' : '' ) . esc_html( erp7sync_format_billing_amount( abs( $adjust ), $currency ) ) . '</dd></div>';
	}
	if ( $balance >= 0.01 ) {
		$rows .= '<div class="erp7sync-subscription-dates__row"><dt>' . esc_html__( 'Credit already on your account', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</dt><dd>−' . esc_html( erp7sync_format_billing_amount( $balance, $currency ) ) . '</dd></div>';
	}
	$rows .= '<div class="erp7sync-subscription-dates__row erp7sync-plan-change__total"><dt>' . esc_html__( 'Due today', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</dt><dd>' . esc_html( erp7sync_format_billing_amount( $due, $currency ) ) . '</dd></div>';

	$then = $in_trial
		? ( '' !== $renews
			/* translators: 1: yearly price, 2: date */
			? sprintf( __( 'Your free trial continues. The first yearly charge of %1$s is on %2$s.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), erp7sync_format_billing_amount( $price, $currency ), $renews )
			: __( 'Your free trial continues. The first yearly charge is when it ends.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) )
		: ( '' !== $renews
			/* translators: 1: yearly price, 2: date */
			? sprintf( __( 'Then %1$s a year, next on %2$s. Your monthly billing stops.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), erp7sync_format_billing_amount( $price, $currency ), $renews )
			: __( 'Then billed yearly. Your monthly billing stops.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );

	$label = $due > 0
		/* translators: %s: amount charged today, e.g. $90.00 */
		? sprintf( __( 'Switch to yearly and pay %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), erp7sync_format_billing_amount( $due, $currency ) )
		: __( 'Switch to yearly', 'erp7-solutions-sync-for-odoo-and-woocommerce' );

	return '<dl class="erp7sync-subscription-dates erp7sync-plan-change__breakdown">' . $rows . '</dl>'
		. '<p class="erp7sync-plan-change__then">' . esc_html( $then ) . '</p>'
		. '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="erp7sync-plan-change__form">'
		. '<input type="hidden" name="action" value="erp7sync_change_plan" />'
		. '<input type="hidden" name="plan_slug" value="' . esc_attr( $plan_slug ) . '" />'
		. wp_nonce_field( 'erp7sync_change_plan', 'erp7sync_change_plan_nonce', true, false )
		. '<button type="submit" class="button button-primary erp7sync-card-on-file__primary">' . esc_html( $label ) . '</button>'
		. '</form>'
		. '<p class="erp7sync-card-on-file__hint">' . esc_html__( 'Charged to the card on file. If the payment doesn’t go through, nothing changes and you stay on monthly.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</p>';
}

/**
 * The switch-to-yearly confirmation for a store paying with PayPal.
 *
 * PayPal changes the plan only once the buyer approves it on PayPal, does not
 * prorate, and starts the new price at the next renewal. So nothing is due
 * today, there is no credit, and the button goes to PayPal.
 *
 * @param array  $preview   From the connector.
 * @param string $plan_slug The yearly plan.
 * @return string HTML.
 */
function erp7sync_render_paypal_plan_change( $preview, $plan_slug ) {
	$currency = isset( $preview['currency'] ) ? (string) $preview['currency'] : 'usd';
	$price    = erp7sync_format_billing_amount( (float) ( $preview['new_price'] ?? 0 ), $currency );
	$renews   = ! empty( $preview['renews_at'] ) ? date_i18n( get_option( 'date_format' ), (int) $preview['renews_at'] ) : '';
	$rows     = '<div class="erp7sync-subscription-dates__row"><dt>' . esc_html__( 'Yearly plan', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</dt><dd>' . esc_html( $price ) . '</dd></div>'
		. '<div class="erp7sync-subscription-dates__row erp7sync-plan-change__total"><dt>' . esc_html__( 'Due today', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</dt><dd>' . esc_html( erp7sync_format_billing_amount( 0, $currency ) ) . '</dd></div>';
	$then     = '' !== $renews
		/* translators: 1: yearly price, 2: date */
		? sprintf( __( 'Yearly billing starts at your next renewal, on %2$s: %1$s a year from then. Until then you stay on monthly.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $price, $renews )
		/* translators: %s: yearly price */
		: sprintf( __( 'Yearly billing starts at your next renewal: %s a year from then. Until then you stay on monthly.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $price );

	return '<dl class="erp7sync-subscription-dates erp7sync-plan-change__breakdown">' . $rows . '</dl>'
		. '<p class="erp7sync-plan-change__then">' . esc_html( $then ) . '</p>'
		. '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="erp7sync-plan-change__form">'
		. '<input type="hidden" name="action" value="erp7sync_change_plan" />'
		. '<input type="hidden" name="plan_slug" value="' . esc_attr( $plan_slug ) . '" />'
		. wp_nonce_field( 'erp7sync_change_plan', 'erp7sync_change_plan_nonce', true, false )
		. '<button type="submit" class="button button-primary erp7sync-card-on-file__primary">' . esc_html__( 'Continue to PayPal', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</button>'
		. '</form>'
		. '<p class="erp7sync-card-on-file__hint">' . esc_html__( 'You approve the change on PayPal. If you don’t, nothing changes and you stay on monthly.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</p>';
}

/**
 * JSON for a request body, with decimals written short (QA BUG-24).
 *
 * PHP writes floats using serialize_precision, and many hosts still set it to
 * 17 in php.ini. Then 25.99, which no float holds exactly, goes out as
 * 25.989999999999998, and rounding first cannot help — it is the same float.
 * -1 writes the shortest form that reads back as the same number. Otherwise
 * identical to wp_json_encode(), and the host's setting is put back after.
 *
 * @param mixed $data    Data to encode.
 * @param int   $options json_encode() options.
 * @return string|false
 */
function erp7sync_json_encode( $data, $options = 0 ) {
	$was = ini_get( 'serialize_precision' );
	if ( '-1' !== (string) $was ) {
		ini_set( 'serialize_precision', '-1' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Restored below.
	}
	try {
		return wp_json_encode( $data, $options );
	} finally {
		if ( '-1' !== (string) $was && false !== $was ) {
			ini_set( 'serialize_precision', (string) $was ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Restoring the host's value.
		}
	}
}

/**
 * One call to the connector's /api, as this store.
 *
 * Carries the store's token, and re-authenticates once when a 30-minute JWT has
 * expired. The connector answers for the store the token belongs to, so these
 * calls can only ever read or change this store's own billing.
 *
 * @param string     $method  GET or POST.
 * @param string     $path    Relative to the API base, e.g. 'billing/payment-method'.
 * @param array|null $body    JSON body for POST.
 * @param int        $timeout Seconds.
 * @return array|WP_Error { code: int, data: mixed, message: string }
 */
function erp7sync_connector_request( $method, $path, $body = null, $timeout = 15 ) {
	$settings = function_exists( 'erp7sync_get_settings' ) ? erp7sync_get_settings() : array();
	$api_url  = isset( $settings['api_url'] ) ? trailingslashit( (string) $settings['api_url'] ) : '';
	if ( '' === $api_url ) {
		return new WP_Error( 'erp7sync_not_connected', __( 'This store is not connected to the OdooConnector service.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
	}

	// No token is not the same as not connected: it is cleared when it expires
	// and when the company is changed in Sync defaults. Refusing here left a
	// connected store unable to cancel its Odoo order until some other call
	// fetched a new token. Log in first, as a 401 below already does.
	if ( '' === (string) get_option( 'erp7sync_api_token', '' ) && class_exists( 'ERP7Sync_API' ) ) {
		$erp7sync_login = new ERP7Sync_API();
		if ( method_exists( $erp7sync_login, 'authenticate' ) ) {
			$erp7sync_logged_in = $erp7sync_login->authenticate();
			if ( is_wp_error( $erp7sync_logged_in ) ) {
				return $erp7sync_logged_in;
			}
		}
	}
	if ( '' === (string) get_option( 'erp7sync_api_token', '' ) ) {
		return new WP_Error( 'erp7sync_not_connected', __( 'This store is not connected to the OdooConnector service.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
	}

	$send = static function () use ( $method, $path, $body, $timeout, $api_url ) {
		$args = array(
			'method'  => strtoupper( $method ),
			'timeout' => $timeout,
			'headers' => array(
				'Authorization' => 'Bearer ' . get_option( 'erp7sync_api_token', '' ),
				'Content-Type'  => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['body'] = erp7sync_json_encode( $body );
		}
		return wp_remote_request( $api_url . ltrim( $path, '/' ), $args );
	};

	$response = $send();
	if ( ! is_wp_error( $response ) && 401 === (int) wp_remote_retrieve_response_code( $response ) && class_exists( 'ERP7Sync_API' ) ) {
		$erp7sync_api = new ERP7Sync_API();
		if ( method_exists( $erp7sync_api, 'authenticate' ) ) {
			$erp7sync_api->authenticate();
			$response = $send();
		}
	}
	if ( is_wp_error( $response ) ) {
		return $response;
	}

	$decoded = json_decode( wp_remote_retrieve_body( $response ), true );

	// 'code' here has always been the HTTP status, and callers compare it as a
	// number, so it keeps that meaning. The connector also sends a reason of its
	// own at the top level of the body - 'no_automation', 'odoo_version' - which
	// this function used to drop on the floor: every caller looked for it under
	// 'data', where it has never been, so a store told exactly why its Odoo
	// could not be set up showed the merchant a generic sentence instead. It is
	// carried through beside the rest, under a name that cannot collide with the
	// status, along with the detail that goes with it.
	return array(
		'code'    => (int) wp_remote_retrieve_response_code( $response ),
		'data'    => is_array( $decoded ) && array_key_exists( 'data', $decoded ) ? $decoded['data'] : null,
		'message' => is_array( $decoded ) && isset( $decoded['message'] ) ? (string) $decoded['message'] : '',
		'reason'  => is_array( $decoded ) && isset( $decoded['code'] ) && ! is_array( $decoded['code'] ) ? (string) $decoded['code'] : '',
		'detail'  => is_array( $decoded ) && isset( $decoded['detail'] ) && ! is_array( $decoded['detail'] ) ? (string) $decoded['detail'] : '',
	);
}

/**
 * The card this store pays with, and whether a payment is failing.
 *
 * Cached for ten minutes, and cleared the moment the card is changed.
 *
 * @param bool $force_refresh Skip the cache.
 * @return array|null { card, renewal_at, expires_before_renewal, payment_failed }, or null.
 */
function erp7sync_get_payment_method( $force_refresh = false ) {
	$cached = get_transient( 'erp7sync_payment_method' );
	if ( ! $force_refresh && false !== $cached ) {
		return is_array( $cached ) ? $cached : null;
	}
	$result = erp7sync_connector_request( 'GET', 'billing/payment-method', null, 10 );
	if ( is_wp_error( $result ) || 200 !== $result['code'] || ! is_array( $result['data'] ) ) {
		set_transient( 'erp7sync_payment_method', 'unavailable', 2 * MINUTE_IN_SECONDS );
		return null;
	}
	$status = erp7sync_card_details_removed() ? erp7sync_strip_card_details( $result['data'] ) : $result['data'];
	set_transient( 'erp7sync_payment_method', $status, 10 * MINUTE_IN_SECONDS );
	return $status;
}

/**
 * Whether the store has removed its card details from the plugin.
 *
 * Removal is for good: nothing in the plugin shows them again. The card stays
 * with Stripe and is charged as before. Shown until a store removes them, as
 * they always were.
 *
 * @return bool
 */
function erp7sync_card_details_removed() {
	return 'yes' === get_option( 'erp7sync_card_details_removed', 'no' );
}

/**
 * Remove the card details from the plugin, and the copy it kept of them.
 *
 * @return void
 */
function erp7sync_remove_card_details() {
	update_option( 'erp7sync_card_details_removed', 'yes', false );
	delete_transient( 'erp7sync_payment_method' );
}

/**
 * The connector's payment status without the card's details, for a store that
 * removed them: whether something is on file and whether it needs attention,
 * which is all the plan page then uses.
 *
 * @param array $status From the connector.
 * @return array
 */
function erp7sync_strip_card_details( array $status ) {
	if ( ! empty( $status['card'] ) ) {
		$status['card'] = array( 'on_file' => true );
	}
	if ( ! empty( $status['payment_method'] ) && is_array( $status['payment_method'] ) ) {
		$status['payment_method'] = array(
			'type'    => isset( $status['payment_method']['type'] ) ? (string) $status['payment_method']['type'] : '',
			'on_file' => true,
		);
	}
	return $status;
}

/**
 * The payment method row for a store that pays with PayPal.
 *
 * "Manage in PayPal" goes through the same form as Update card; the connector
 * answers it with PayPal's automatic payments page instead of a Stripe one.
 *
 * @param array|null $method { type, label } from the connector.
 * @param array|null $failed The failed payment, if any.
 * @param bool       $hidden Whether the store removed its payment details from the plugin.
 * @return string HTML.
 */
function erp7sync_render_paypal_payment_method( $method, $failed, $hidden ) {
	$label = ( ! $hidden && is_array( $method ) && ! empty( $method['label'] ) ) ? (string) $method['label'] : 'PayPal';
	$html  = '';
	if ( $failed ) {
		$amount = erp7sync_format_billing_amount( isset( $failed['amount'] ) ? $failed['amount'] : 0, isset( $failed['currency'] ) ? $failed['currency'] : 'usd' );
		$html  .= '<div class="erp7sync-card-on-file__alert" role="alert"><strong>'
			/* translators: %s: amount, e.g. $15.00 */
			. esc_html( sprintf( __( 'Your %s payment failed.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $amount ) )
			. '</strong> '
			. esc_html__( 'Check the card or bank account your PayPal pays with. PayPal tries again by itself; if the payment can’t be collected, your store moves to the Free plan.', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
			. '</div>';
	}
	$html .= '<div class="erp7sync-card-on-file__row ' . ( $failed ? 'is-failed' : 'is-ok' ) . '">';
	$html .= '<span class="dashicons dashicons-' . ( $failed ? 'warning' : 'money-alt' ) . '" aria-hidden="true"></span>';
	$html .= '<div class="erp7sync-card-on-file__details"><span class="erp7sync-card-on-file__card">' . esc_html( $label ) . '</span>';
	if ( $failed ) {
		$html .= '<span class="erp7sync-card-on-file__sub">' . esc_html__( 'Declined', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</span>';
	}
	$html .= '</div>';
	$html .= erp7sync_update_card_form( __( 'Manage in PayPal', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $failed ? 'button button-primary' : 'button' );
	$html .= '</div>';
	$html .= '<p class="erp7sync-card-on-file__hint"><span class="dashicons dashicons-lock" aria-hidden="true"></span> '
		. esc_html__( 'Paid through your PayPal account. No payment details are stored on your site.', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
		. '</p>';
	return $html;
}

/**
 * "Visa •••• 4242" — the only card detail this plugin ever shows or holds.
 *
 * @param array $card { brand, last4 }.
 * @return string
 */
function erp7sync_card_label( $card ) {
	$names = array(
		'visa'       => 'Visa',
		'mastercard' => 'Mastercard',
		'amex'       => 'American Express',
		'discover'   => 'Discover',
		'jcb'        => 'JCB',
		'diners'     => 'Diners Club',
		'unionpay'   => 'UnionPay',
	);
	$brand = isset( $card['brand'] ) ? strtolower( (string) $card['brand'] ) : '';
	$name  = isset( $names[ $brand ] ) ? $names[ $brand ] : ( '' !== $brand ? ucfirst( $brand ) : __( 'Card', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
	$last4 = isset( $card['last4'] ) ? preg_replace( '/\D/', '', (string) $card['last4'] ) : '';
	return '' !== $last4 ? $name . ' •••• ' . $last4 : $name;
}

/**
 * The payment method row in the Pro plan card.
 *
 * Three states: the card on file (with Update card); a card that will not
 * survive to the next renewal (warned before it fails); and a payment that has
 * failed (a banner, and the button becomes the main action, retrying at once).
 *
 * @param array|null $status From erp7sync_get_payment_method().
 * @return string HTML.
 */
function erp7sync_render_payment_method( $status ) {
	if ( ! is_array( $status ) ) {
		return '<p class="erp7sync-card-on-file__note">' . esc_html__( 'Your payment method isn’t available right now. Try again in a few minutes.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</p>';
	}

	$card    = isset( $status['card'] ) && is_array( $status['card'] ) ? $status['card'] : null;
	// Whatever is on file, card or not. A store that paid with Link has no card
	// details, and was told "No card on file" straight after paying.
	$method  = isset( $status['payment_method'] ) && is_array( $status['payment_method'] ) ? $status['payment_method'] : null;
	$failed  = isset( $status['payment_failed'] ) && is_array( $status['payment_failed'] ) ? $status['payment_failed'] : null;
	$expires = ! $failed && ! empty( $status['expires_before_renewal'] );
	$format  = get_option( 'date_format' );
	$hidden  = erp7sync_card_details_removed();
	// A PayPal subscription is paid and managed in the buyer's PayPal account:
	// there is no card here to update, and nothing of it was entered on Stripe.
	$paypal  = ( isset( $status['gateway'] ) && 'paypal' === $status['gateway'] )
		|| ( is_array( $method ) && isset( $method['type'] ) && 'paypal' === $method['type'] );
	if ( $paypal ) {
		return erp7sync_render_paypal_payment_method( $method, $failed, $hidden );
	}

	$html = '';
	if ( $failed ) {
		$amount = erp7sync_format_billing_amount( isset( $failed['amount'] ) ? $failed['amount'] : 0, isset( $failed['currency'] ) ? $failed['currency'] : 'usd' );
		$when   = ! empty( $failed['failed_at'] ) ? date_i18n( $format, (int) $failed['failed_at'] ) : '';
		$next   = ! empty( $failed['next_attempt'] ) ? date_i18n( $format, (int) $failed['next_attempt'] ) : '';
		$html  .= '<div class="erp7sync-card-on-file__alert" role="alert"><strong>'
			. esc_html(
				'' !== $when
					/* translators: 1: amount, e.g. $15.00, 2: date */
					? sprintf( __( 'Your %1$s payment failed on %2$s.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $amount, $when )
					/* translators: %s: amount, e.g. $15.00 */
					: sprintf( __( 'Your %s payment failed.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $amount )
			)
			. '</strong> '
			. esc_html(
				'' !== $next
					/* translators: %s: date of the next payment attempt */
					? sprintf( __( 'Update your card to keep Pro. We’ll try again on %s; if that fails too, your store moves to the Free plan.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $next )
					: __( 'Update your card to keep Pro. If the payment can’t be collected, your store moves to the Free plan.', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
			)
			. '</div>';
	}

	$state = $failed ? 'is-failed' : ( $expires ? 'is-expiring' : 'is-ok' );
	$html .= '<div class="erp7sync-card-on-file__row ' . esc_attr( $state ) . '">';
	$html .= '<span class="dashicons dashicons-' . ( $failed ? 'warning' : 'id-alt' ) . '" aria-hidden="true"></span>';
	$html .= '<div class="erp7sync-card-on-file__details">';
	if ( $card ) {
		$html .= '<span class="erp7sync-card-on-file__card">' . esc_html( $hidden ? __( 'Card on file', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) : erp7sync_card_label( $card ) ) . '</span>';
		$expiry = ( ! empty( $card['exp_month'] ) && ! empty( $card['exp_year'] ) )
			? sprintf( '%02d/%d', (int) $card['exp_month'], (int) $card['exp_year'] )
			: '';
		if ( $failed ) {
			$sub = __( 'Declined', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		} elseif ( $expires && $hidden ) {
			// Still warned, so the renewal does not fail unannounced; only the
			// expiry date is left out.
			$renewal = ! empty( $status['renewal_at'] ) ? date_i18n( $format, (int) $status['renewal_at'] ) : '';
			$sub     = '' !== $renewal
				/* translators: %s: renewal date */
				? sprintf( __( 'Expires before your %s renewal', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $renewal )
				: __( 'Expires before your next renewal', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		} elseif ( $hidden ) {
			$sub = '';
		} elseif ( $expires ) {
			$renewal = ! empty( $status['renewal_at'] ) ? date_i18n( $format, (int) $status['renewal_at'] ) : '';
			$sub     = '' !== $renewal
				/* translators: 1: card expiry, e.g. 08/2026, 2: renewal date */
				? sprintf( __( 'Expires %1$s — your %2$s renewal will fail', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $expiry, $renewal )
				/* translators: %s: card expiry, e.g. 08/2026 */
				: sprintf( __( 'Expires %s — before your next renewal', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $expiry );
		} else {
			/* translators: %s: card expiry, e.g. 08/2028 */
			$sub = '' !== $expiry ? sprintf( __( 'Expires %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $expiry ) : '';
		}
		if ( '' !== $sub ) {
			$html .= '<span class="erp7sync-card-on-file__sub">' . esc_html( $sub ) . '</span>';
		}
	} elseif ( $method ) {
		// A Link email or a bank's last digits are details too.
		$html .= '<span class="erp7sync-card-on-file__card">' . esc_html( $hidden ? __( 'Payment method on file', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) : erp7sync_payment_method_label( $method ) ) . '</span>';
		if ( $failed ) {
			$html .= '<span class="erp7sync-card-on-file__sub">' . esc_html__( 'Declined', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</span>';
		}
	} else {
		$html .= '<span class="erp7sync-card-on-file__card">' . esc_html__( 'No payment method on file', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</span>';
	}
	$html .= '</div>';
	if ( ! $failed ) {
		// The Stripe page collects a card, so the button says what it will do.
		$label = $card
			? __( 'Update card', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
			: ( $method ? __( 'Use a card instead', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) : __( 'Add card', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		$html .= erp7sync_update_card_form( $label, 'button' );
	}
	$html .= '</div>';

	if ( $failed ) {
		$html .= erp7sync_update_card_form( __( 'Update card and retry payment', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), 'button button-primary erp7sync-card-on-file__primary' );
	}
	$html .= '<p class="erp7sync-card-on-file__hint"><span class="dashicons dashicons-lock" aria-hidden="true"></span> '
		. esc_html__( 'Card details are entered on Stripe and never stored on your site.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
	if ( ( $card || $method ) && ! $hidden ) {
		$html .= ' <button type="button" class="button-link erp7sync-card-on-file__remove" data-erp7sync-remove-card-details data-confirm="'
			. esc_attr__( 'Remove your card details from the plugin? Your card stays saved with Stripe and keeps paying for your plan, but its details will not be shown here again.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '">'
			. esc_html__( 'Remove card details', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
			. '</button>';
	}
	$html .= '</p>';
	return $html;
}

/**
 * A payment method that is not necessarily a card: "Link (you@shop.com)",
 * "STRIPE TEST BANK •••• 6789", or a card as erp7sync_card_label() writes it.
 *
 * @param array $method { type, label, last4 } from the connector.
 * @return string
 */
function erp7sync_payment_method_label( $method ) {
	$type  = isset( $method['type'] ) ? (string) $method['type'] : '';
	$label = isset( $method['label'] ) ? (string) $method['label'] : '';
	$last4 = isset( $method['last4'] ) ? preg_replace( '/\D/', '', (string) $method['last4'] ) : '';
	if ( 'card' === $type ) {
		return erp7sync_card_label( array( 'brand' => $label, 'last4' => $last4 ) );
	}
	$label = '' !== $label ? $label : __( 'Payment method', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
	return '' !== $last4 ? $label . ' •••• ' . $last4 : $label;
}

/**
 * The Update card button: a POST to admin-post, which asks the connector for a
 * Stripe page and sends the browser there.
 *
 * @param string $label Button text.
 * @param string $class Button classes.
 * @return string HTML.
 */
function erp7sync_update_card_form( $label, $class ) {
	return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="erp7sync-card-on-file__form">'
		. '<input type="hidden" name="action" value="erp7sync_update_card" />'
		. wp_nonce_field( 'erp7sync_update_card', 'erp7sync_update_card_nonce', true, false )
		. '<button type="submit" class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button>'
		. '</form>';
}

/**
 * An amount in the currency it was charged in.
 *
 * @param float  $amount   Major units (dollars, not cents).
 * @param string $currency ISO code, any case.
 * @return string
 */
function erp7sync_format_billing_amount( $amount, $currency ) {
	$symbols  = array(
		'usd' => '$',
		'eur' => '€',
		'gbp' => '£',
		'inr' => '₹',
		'aud' => 'A$',
		'cad' => 'C$',
	);
	$currency = strtolower( (string) $currency );
	$number   = number_format_i18n( (float) $amount, 2 );
	return isset( $symbols[ $currency ] ) ? $symbols[ $currency ] . $number : $number . ' ' . strtoupper( $currency );
}

/**
 * Payment rows for the Pro plan card, or the full Billing history page.
 *
 * The card shows the newest three and links to the full page when there are
 * more; the page shows every row it was given.
 *
 * @param array|null $rows From erp7sync_get_billing_history().
 * @param array      $args {
 *     @type int    $visible  Rows to show. Default 3.
 *     @type string $more_url Where "View all" goes when rows are left over.
 *     @type int    $fetched  How many rows were asked for, to tell an exact
 *                            count from a list that may go further back.
 *
 * }
 * @return string HTML.
 */
function erp7sync_render_billing_history( $rows, $args = array() ) {
	$args = wp_parse_args(
		$args,
		array(
			'visible'  => 3,
			'more_url' => '',
			'fetched'  => 12,
		)
	);

	if ( ! is_array( $rows ) ) {
		return '<p class="erp7sync-billing-history__note">' . esc_html__( 'Your payment history isn’t available right now. Try again in a few minutes.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</p>';
	}
	if ( empty( $rows ) ) {
		return '<p class="erp7sync-billing-history__note">' . esc_html__( 'No payments yet. Your first charge will appear here.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</p>';
	}

	$labels = array(
		'paid'               => array( __( 'Paid', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), 'is-paid' ),
		'failed'             => array( __( 'Failed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), 'is-failed' ),
		'refunded'           => array( __( 'Refunded', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), 'is-refunded' ),
		'partially_refunded' => array( __( 'Part refunded', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), 'is-refunded' ),
	);
	$visible = max( 1, (int) $args['visible'] );

	$html = '<ul class="erp7sync-billing-history__list">';
	foreach ( array_slice( array_values( $rows ), 0, $visible ) as $row ) {
		$row      = is_array( $row ) ? $row : array();
		$status   = isset( $row['status'], $labels[ $row['status'] ] ) ? $row['status'] : 'paid';
		$currency = isset( $row['currency'] ) ? (string) $row['currency'] : 'usd';
		$time     = isset( $row['date'] ) ? strtotime( (string) $row['date'] ) : false;
		$date     = $time ? date_i18n( get_option( 'date_format' ), $time ) : '—';
		$amount   = erp7sync_format_billing_amount( isset( $row['amount'] ) ? $row['amount'] : 0, $currency );
		$label    = $labels[ $status ][0];
		if ( 'partially_refunded' === $status && ! empty( $row['refunded_amount'] ) ) {
			/* translators: %s: amount refunded, e.g. $5.00 */
			$label = sprintf( __( '%s refunded', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), erp7sync_format_billing_amount( $row['refunded_amount'], $currency ) );
		}
		$url = isset( $row['invoice_url'] ) ? esc_url( (string) $row['invoice_url'], array( 'https' ) ) : '';

		$html .= '<li class="erp7sync-billing-history__row">';
		$html .= '<span class="erp7sync-billing-history__date">' . esc_html( $date ) . '</span>';
		$html .= '<span class="erp7sync-billing-history__amount">' . esc_html( $amount ) . '</span>';
		$html .= '<span class="erp7sync-billing-history__status ' . esc_attr( $labels[ $status ][1] ) . '">' . esc_html( $label ) . '</span>';
		$html .= '' !== $url
			? '<a class="erp7sync-billing-history__invoice" href="' . $url . '" target="_blank" rel="noopener noreferrer">'
				. '<span class="dashicons dashicons-media-text" aria-hidden="true"></span>' . esc_html__( 'Invoice', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
				. '<span class="screen-reader-text"> ' . esc_html( $date ) . ' ' . esc_html__( '(opens in a new tab)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</span></a>'
			: '<span class="erp7sync-billing-history__invoice is-none" aria-hidden="true">—</span>';
		$html .= '</li>';
	}
	$html .= '</ul>';

	$extra = count( $rows ) - $visible;
	if ( $extra > 0 && '' !== (string) $args['more_url'] ) {
		// An exact total only when the list came back short of what was asked
		// for; a full page may well have more behind it.
		$label = count( $rows ) < (int) $args['fetched']
			/* translators: %d: total number of payments */
			? sprintf( _n( 'View all %d payment', 'View all %d payments', count( $rows ), 'erp7-solutions-sync-for-odoo-and-woocommerce' ), count( $rows ) )
			: __( 'View all payments', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		$html .= '<a class="erp7sync-billing-history__more" href="' . esc_url( $args['more_url'] ) . '">' . esc_html( $label )
			. ' <span aria-hidden="true">&rarr;</span></a>';
	}
	return $html;
}

/**
 * When this store's unlimited access was granted rather than bought.
 *
 * Support can give a store every paid feature for a number of days, with no
 * subscription and no card. The service reports it beside the usage summary as
 * comp_until, and the store looks "paid" to everything that asks — which is
 * right, except that nothing told the merchant the access ends, or when.
 *
 * Zero whenever there is no grant, which is also the answer for a connector too
 * old to send the field and for a date that has passed: both leave every screen
 * reading exactly as it did before.
 *
 * @param array|null $usage Usage summary, or null to read the cached one.
 * @return int Unix timestamp the grant runs out, or 0.
 */
function erp7sync_comp_access_until( $usage = null ) {
	if ( ! is_array( $usage ) ) {
		$usage = function_exists( 'erp7sync_get_usage_cached' ) ? erp7sync_get_usage_cached() : null;
	}
	if ( ! is_array( $usage ) || empty( $usage['unlimited'] ) || empty( $usage['comp_until'] ) ) {
		return 0;
	}
	$erp7sync_until = strtotime( (string) $usage['comp_until'] );
	if ( ! $erp7sync_until || $erp7sync_until <= time() ) {
		return 0;
	}
	return (int) $erp7sync_until;
}

/**
 * The granted access as a date a merchant reads, in the site's own format.
 *
 * @param int $until Timestamp from erp7sync_comp_access_until().
 * @return string Formatted date, or '' when there is no grant.
 */
function erp7sync_comp_access_date( $until ) {
	$until = (int) $until;
	return $until > 0 ? date_i18n( get_option( 'date_format' ), $until ) : '';
}

/**
 * Whole days left on a granted access, rounded up.
 *
 * Rounded up so a grant with six hours on it says "1 day", not "0 days".
 *
 * @param int $until Timestamp from erp7sync_comp_access_until().
 * @return int Days left, or 0 when there is no grant.
 */
function erp7sync_comp_access_days_left( $until ) {
	$until = (int) $until;
	if ( $until <= time() ) {
		return 0;
	}
	return (int) ceil( ( $until - time() ) / DAY_IN_SECONDS );
}

/**
 * The usage summary, without ever going to the network.
 *
 * erp7sync_get_usage() blocks on a 10s HTTP call whenever its 5-minute cache
 * has expired — twice that if the token needs refreshing first. That is fine
 * on a page the admin opened to see billing state, and wrong everywhere else:
 * it was being called from admin_footer on EVERY admin screen (via the sync
 * widget) and from the progress poller, so an ordinary page load could stall
 * for ten seconds on a connector that was busy serving that store's own sync.
 *
 * This returns the cached value, falling back to the last good answer, and
 * asks for a refresh in the background when both are stale. Callers that
 * genuinely need current data still call erp7sync_get_usage() directly.
 *
 * @return array|null Summary array, or null when nothing has ever been fetched.
 */
function erp7sync_get_usage_cached() {
	$cached = get_transient( 'erp7sync_usage_summary' );
	if ( is_array( $cached ) ) {
		return $cached;
	}

	// 'unavailable' is the negative cache: the service was asked recently and
	// could not answer. Do not ask again here, and do not schedule a refresh.
	if ( false !== $cached ) {
		$last = get_option( 'erp7sync_usage_summary_last', null );
		return is_array( $last ) ? $last : null;
	}

	erp7sync_schedule_usage_refresh();

	$last = get_option( 'erp7sync_usage_summary_last', null );
	return is_array( $last ) ? $last : null;
}

/**
 * The free plan's monthly allowance, as the service last reported it.
 *
 * The limit stopped being a number the plugin knows: it is a setting on the
 * service, changeable without a plugin release, and three screens used to say
 * "10 orders, 10 products and 10 customers" regardless. What the service
 * actually allows arrives on every /usage answer as buckets.<name>.limit, and
 * erp7sync_get_usage_cached() keeps the last one — which is what makes this
 * usable on the very screens that run when the live call has failed.
 *
 * Returns null, not a guess, when there is nothing to go on: a store the
 * service calls unlimited has no free allowance to quote, and a store whose
 * first answer has not arrived has not been told one. Callers word themselves
 * without a number in that case rather than printing a 10 that may be wrong.
 *
 * @return array|null array( 'orders' => int, 'products' => int, 'customers' => int ), or null when unknown.
 */
function erp7sync_free_plan_allowance() {
	$usage = function_exists( 'erp7sync_get_usage_cached' ) ? erp7sync_get_usage_cached() : null;
	if ( ! is_array( $usage ) || ! empty( $usage['unlimited'] ) || empty( $usage['buckets'] ) ) {
		return null;
	}

	$allowance = array();
	foreach ( array( 'orders', 'products', 'customers' ) as $bucket ) {
		if ( ! isset( $usage['buckets'][ $bucket ] ) || ! is_array( $usage['buckets'][ $bucket ] ) ) {
			return null;
		}
		$limit = $usage['buckets'][ $bucket ];
		// An unlimited bucket carries limit => null. Casting that to int gives
		// 0, which reads as "nothing syncs free" — the opposite of the truth.
		if ( ! empty( $limit['unlimited'] ) || ! isset( $limit['limit'] ) || null === $limit['limit'] ) {
			return null;
		}
		$allowance[ $bucket ] = max( 0, (int) $limit['limit'] );
	}

	return $allowance;
}

/**
 * The free allowance as a phrase: "10 orders, 10 products and 10 customers".
 *
 * The three buckets are set separately on the service, so each is named with
 * its own number; one figure would be wrong about the other two. A bucket set
 * to nothing reads "no products" rather than "0 products".
 *
 * @param array $allowance From erp7sync_free_plan_allowance().
 * @return string
 */
function erp7sync_free_plan_allowance_phrase( $allowance ) {
	$part = static function ( $count, $singular, $plural ) {
		$count = (int) $count;
		if ( $count < 1 ) {
			/* translators: %s: plural name of a sync type, e.g. products */
			return sprintf( __( 'no %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $plural );
		}
		/* translators: 1: a count, 2: name of a sync type, singular or plural as the count needs */
		return sprintf( __( '%1$d %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $count, 1 === $count ? $singular : $plural );
	};

	return sprintf(
		/* translators: 1: orders allowance, 2: products allowance, 3: customers allowance — each already "10 products" or "no products" */
		__( '%1$s, %2$s and %3$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		$part( $allowance['orders'], __( 'order', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), __( 'orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ),
		$part( $allowance['products'], __( 'product', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), __( 'products', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ),
		$part( $allowance['customers'], __( 'customer', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), __( 'customers', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) )
	);
}

/**
 * Ask for the usage summary to be refreshed out of band.
 *
 * Throttled, because every admin page load and every progress poll reaches
 * this once the cache expires and one refresh serves all of them.
 *
 * @return void
 */
function erp7sync_schedule_usage_refresh() {
	if ( get_transient( 'erp7sync_usage_refresh_pending' ) ) {
		return;
	}
	set_transient( 'erp7sync_usage_refresh_pending', 1, MINUTE_IN_SECONDS );

	if ( function_exists( 'as_schedule_single_action' ) && function_exists( 'as_next_scheduled_action' ) ) {
		if ( ! as_next_scheduled_action( 'erp7sync_refresh_usage', array(), 'odoo-connector' ) ) {
			as_schedule_single_action( time() + 5, 'erp7sync_refresh_usage', array(), 'odoo-connector' );
		}
		return;
	}
	if ( ! wp_next_scheduled( 'erp7sync_refresh_usage' ) ) {
		wp_schedule_single_event( time() + 5, 'erp7sync_refresh_usage' );
	}
}
add_action( 'erp7sync_refresh_usage', 'erp7sync_get_usage' );

/**
 * Open a short window in which a cached "free plan" verdict is never trusted.
 * Called right after a checkout return so the UI flips to paid as soon as the
 * service finishes finalizing, without the admin reloading the page.
 *
 * @param int $seconds How long to keep re-checking.
 * @return void
 */
function erp7sync_mark_subscription_recheck( $seconds = 180 ) {
	set_transient( 'erp7sync_subscription_recheck', 1, max( 30, (int) $seconds ) );
}

/**
 * Drop the cached usage summary (call after syncs or quota errors).
 *
 * @param bool $forget_last Also discard the last good summary. Pass true only
 *                          when the plan itself is known to have changed — a
 *                          finished checkout, a subscription sync. The last
 *                          good answer is what the meters fall back on while a
 *                          refresh is in flight, and after an upgrade that
 *                          fallback is the stale "you're on the free plan"
 *                          banner the merchant sees on the page they land on
 *                          straight from Stripe.
 */
function erp7sync_flush_usage_cache( $forget_last = false ) {
	delete_transient( 'erp7sync_usage_summary' );
	if ( $forget_last ) {
		delete_option( 'erp7sync_usage_summary_last' );
	}
}

/**
 * Upgrade banner on the plugin's own settings pages (all tabs).
 * Shows the remaining free allowance per bucket + a subscribe CTA.
 * Hidden entirely for stores with an unlimited (paid) plan.
 */
function erp7sync_render_usage_banner() {
	// Plugin settings pages only — never site-wide.
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page check.
	$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';
	if ( 'wc-odoo-settings' !== $page ) {
		return;
	}
	// The Issues and Logs tabs show the richer hero banner instead (see
	// erp7sync_render_wp_dashboard_banner) — avoid stacking both.
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab check.
	if ( isset( $_GET['tab'] ) && in_array( sanitize_text_field( wp_unslash( $_GET['tab'] ) ), array( 'issues', 'logs', 'cache' ), true ) ) {
		return;
	}
	// The service's own verdict wins (it knows the real plan); local
	// subscription state is only the fallback when the service is unreachable.
	$usage = function_exists( 'erp7sync_get_usage_cached' ) ? erp7sync_get_usage_cached() : null;
	if ( is_array( $usage ) ) {
		if ( ! empty( $usage['unlimited'] ) ) {
			return;
		}
	} elseif ( function_exists( 'erp7sync_has_active_subscription' ) && erp7sync_has_active_subscription() ) {
		return;
	}

	$features_url = admin_url( 'admin.php?page=wc-odoo-settings&tab=features' );
	$chips = array();
	if ( is_array( $usage ) && ! empty( $usage['buckets'] ) ) {
		$labels = array(
			'orders'    => __( 'Orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'products'  => __( 'Products', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'customers' => __( 'Customers', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		);
		foreach ( $labels as $bucket => $label ) {
			if ( ! isset( $usage['buckets'][ $bucket ]['remaining'], $usage['buckets'][ $bucket ]['limit'] ) ) {
				continue;
			}
			$remaining = (int) $usage['buckets'][ $bucket ]['remaining'];
			$limit     = max( 1, (int) $usage['buckets'][ $bucket ]['limit'] );
			$state     = 0 === $remaining ? 'full' : ( ( $remaining / $limit ) <= 0.3 ? 'warn' : 'ok' );
			$chips[]   = array(
				'label'     => $label,
				'remaining' => $remaining,
				'limit'     => $limit,
				'state'     => $state,
			);
		}
	}

	$resets = '';
	if ( is_array( $usage ) && ! empty( $usage['resets_at'] ) ) {
		$resets_ts = strtotime( (string) $usage['resets_at'] );
		if ( $resets_ts ) {
			$resets = date_i18n( get_option( 'date_format' ), $resets_ts );
		}
	}

	// Exceeded state: any bucket fully consumed flips the banner to urgent.
	$exhausted = array();
	foreach ( $chips as $chip ) {
		if ( 'full' === $chip['state'] ) {
			$exhausted[] = $chip['label'];
		}
	}
	$is_exceeded = ! empty( $exhausted );
	?>
	<div class="notice erp7sync-usage-banner<?php echo $is_exceeded ? ' erp7sync-usage-banner--exceeded' : ''; ?>">
		<div class="erp7sync-usage-banner__main">
			<span class="erp7sync-usage-banner__icon dashicons <?php echo $is_exceeded ? 'dashicons-warning' : 'dashicons-unlock'; ?>" aria-hidden="true"></span>
			<div class="erp7sync-usage-banner__text">
				<strong class="erp7sync-usage-banner__title">
					<?php
					if ( $is_exceeded ) {
						printf(
							/* translators: %s: comma-separated list of exhausted sync types */
							esc_html__( 'Free limit reached for %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
							esc_html( implode( ', ', $exhausted ) )
						);
					} else {
						esc_html_e( 'You’re on the free plan', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
					}
					?>
				</strong>
				<?php if ( ! empty( $chips ) ) : ?>
					<span class="erp7sync-usage-banner__lead"><?php esc_html_e( 'Left this month:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
					<span class="erp7sync-usage-banner__chips">
						<?php foreach ( $chips as $chip ) : ?>
							<span class="erp7sync-usage-banner__chip erp7sync-usage-banner__chip--<?php echo esc_attr( $chip['state'] ); ?>">
								<?php echo esc_html( $chip['label'] ); ?>
								<strong><?php echo esc_html( $chip['remaining'] . '/' . $chip['limit'] ); ?></strong>
							</span>
						<?php endforeach; ?>
					</span>
					<?php if ( $resets ) : ?>
						<span class="erp7sync-usage-banner__resets">
							<?php
							/* translators: %s: date the free counters reset */
							echo esc_html( sprintf( __( 'Resets %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $resets ) );
							?>
						</span>
					<?php endif; ?>
				<?php else : ?>
					<?php
					// No counters to show means the service has not told this store
					// its allowance, so the sentence names no number. On the rare
					// path where one is known, it is quoted rather than guessed.
					$erp7sync_ub_allowance = erp7sync_free_plan_allowance();
					?>
					<span class="erp7sync-usage-banner__lead">
						<?php
						if ( is_array( $erp7sync_ub_allowance ) ) {
							printf(
								/* translators: %s: the free monthly allowance, e.g. "10 orders, 10 products and 10 customers" */
								esc_html__( '%s sync free every month.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
								esc_html( erp7sync_free_plan_allowance_phrase( $erp7sync_ub_allowance ) )
							);
						} else {
							esc_html_e( 'Orders, products and customers sync free every month, up to the free plan\'s monthly allowance.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
						}
						?>
					</span>
				<?php endif; ?>
			</div>
		</div>
		<?php $erp7sync_ub_resume = erp7sync_get_pending_checkout_url(); ?>
		<a href="<?php echo esc_url( '' !== $erp7sync_ub_resume ? $erp7sync_ub_resume : erp7sync_upgrade_cta_href( $features_url ) ); ?>" class="button button-primary erp7sync-usage-banner__cta">
			<?php
			echo esc_html(
				'' !== $erp7sync_ub_resume
					? __( 'Complete your payment', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
					: erp7sync_upgrade_cta_label( __( 'Upgrade for unlimited sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) )
			);
			?>
		</a>
	</div>
	<?php
}
add_action( 'admin_notices', 'erp7sync_render_usage_banner' );

/**
 * Welcome-panel-style upgrade banner on the main WP dashboard (index.php),
 * shown to admins of free stores. Dismissing hides it for that user (30 days,
 * user meta) so it never becomes a nag. Styles are inlined because the
 * plugin's admin CSS is not enqueued on the core dashboard screen.
 */
function erp7sync_render_wp_dashboard_banner() {
	if ( ! function_exists( 'get_current_screen' ) || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$erp7sync_screen = get_current_screen();
	// WP dashboard plus the screens whose content the plugin syncs: products
	// list, orders list (HPOS and legacy), and the users/customers list.
	$erp7sync_banner_screens = array( 'dashboard', 'edit-product', 'edit-shop_order', 'woocommerce_page_wc-orders', 'users' );
	// Also the plugin's own Issues and Logs tabs (the slim usage banner is
	// suppressed there in favour of this richer panel).
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab check.
	$erp7sync_hero_tab      = isset( $_GET['tab'] ) ? sanitize_text_field( wp_unslash( $_GET['tab'] ) ) : '';
	$erp7sync_on_issues_tab = $erp7sync_screen && 'woocommerce_page_wc-odoo-settings' === $erp7sync_screen->id && in_array( $erp7sync_hero_tab, array( 'issues', 'logs', 'cache' ), true );
	if ( ! $erp7sync_screen || ( ! in_array( $erp7sync_screen->id, $erp7sync_banner_screens, true ) && ! $erp7sync_on_issues_tab ) ) {
		return;
	}
	$erp7sync_dismissed_until = (int) get_user_meta( get_current_user_id(), 'erp7sync_wp_dash_banner_dismissed', true );
	if ( $erp7sync_dismissed_until > time() ) {
		return;
	}

	// Server usage verdict wins; local subscription flag only as fallback.
	$usage = function_exists( 'erp7sync_get_usage_cached' ) ? erp7sync_get_usage_cached() : null;
	if ( is_array( $usage ) ) {
		if ( ! empty( $usage['unlimited'] ) ) {
			return;
		}
	} elseif ( erp7sync_has_active_subscription() ) {
		return;
	}

	$buckets       = ( is_array( $usage ) && ! empty( $usage['buckets'] ) && is_array( $usage['buckets'] ) ) ? $usage['buckets'] : array();
	$bucket_labels = array(
		'orders'    => __( 'Orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'products'  => __( 'Products', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'customers' => __( 'Customers', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
	);
	$plans_url     = admin_url( 'admin.php?page=wc-odoo-settings&tab=features' );
	$settings_url  = admin_url( 'admin.php?page=wc-odoo-settings&tab=dashboard' );
	?>
	<style>
		/* The `notice` class makes core JS relocate the panel below the page
		   heading, inside .wrap — same slot/width as the WP welcome panel.
		   Override the default notice chrome the class brings along. */
		.erp7sync-wpdash-banner.notice { position: relative; margin: 20px 0 4px; padding: 0; background: #fff; border: 1px solid #dcc9d7; border-left: 1px solid #dcc9d7; border-radius: 12px; overflow: hidden; box-shadow: 0 1px 3px rgba(113, 75, 103, 0.12); }
		.erp7sync-wpdash-banner__hero { background: linear-gradient(120deg, #5d3d55 0%, #714B67 60%, #86597a 100%); color: #fff; padding: 28px 32px 24px; }
		.erp7sync-wpdash-banner__hero h2 { margin: 0 0 8px; color: #fff; font-size: 24px; line-height: 1.25; }
		.erp7sync-wpdash-banner__hero p { margin: 0; color: #ecdfe9; font-size: 14px; max-width: 720px; }
		.erp7sync-wpdash-banner__chips { display: flex; gap: 8px; flex-wrap: wrap; margin-top: 14px; }
		.erp7sync-wpdash-banner__chip { display: inline-flex; align-items: center; gap: 6px; padding: 3px 12px; border-radius: 999px; background: rgba(255,255,255,0.14); color: #fff; font-size: 12px; font-weight: 600; }
		.erp7sync-wpdash-banner__chip.is-full { background: rgba(179, 45, 46, 0.55); }
		.erp7sync-wpdash-banner__footer { display: flex; align-items: center; gap: 14px; flex-wrap: wrap; background: #fff; padding: 16px 32px; }
		.erp7sync-wpdash-banner__btn.button-primary { background: #714B67; border-color: #5d3d55; font-weight: 600; }
		.erp7sync-wpdash-banner__btn.button-primary:hover, .erp7sync-wpdash-banner__btn.button-primary:focus { background: #5d3d55; border-color: #5d3d55; }
		.erp7sync-wpdash-banner__note { font-size: 12px; color: #787c82; display: inline-flex; align-items: center; gap: 5px; }
		.erp7sync-wpdash-banner__note .dashicons { color: #714B67; font-size: 15px; width: 15px; height: 15px; }
		.erp7sync-wpdash-banner__proof { display: inline-flex; align-items: center; gap: 6px; font-size: 12px; color: #50575e; font-weight: 600; text-decoration: none; }
		.erp7sync-wpdash-banner__proof:hover { color: #714B67; }
		.erp7sync-wpdash-banner__proof img { width: 22px; height: 22px; border-radius: 5px; display: block; }
		.erp7sync-wpdash-banner__stars { color: #dba617; letter-spacing: 1px; }
		.erp7sync-wpdash-banner__dismiss { position: absolute; top: 14px; right: 16px; background: none; border: 0; color: #ecdfe9; cursor: pointer; font-size: 12px; display: inline-flex; align-items: center; gap: 4px; padding: 4px; }
		.erp7sync-wpdash-banner__dismiss:hover { color: #fff; }
	</style>
	<div class="notice erp7sync-wpdash-banner" id="erp7sync-wpdash-banner">
		<button type="button" class="erp7sync-wpdash-banner__dismiss" id="erp7sync-wpdash-dismiss">
			<span class="dashicons dashicons-no-alt" aria-hidden="true"></span><?php esc_html_e( 'Dismiss', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
		</button>
		<div class="erp7sync-wpdash-banner__hero">
			<h2><?php esc_html_e( 'Sync WooCommerce with Odoo — go unlimited with Pro', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h2>
			<p>
				<?php
				$erp7sync_wb_allowance = erp7sync_free_plan_allowance();
				if ( is_array( $erp7sync_wb_allowance ) ) {
					printf(
						/* translators: %s: the free monthly allowance, e.g. "10 orders, 10 products and 10 customers" */
						esc_html__( 'Your free plan includes %s synced each month. Upgrade for unlimited syncs plus inventory & price sync.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						esc_html( erp7sync_free_plan_allowance_phrase( $erp7sync_wb_allowance ) )
					);
				} else {
					esc_html_e( 'Your free plan has a monthly allowance of orders, products and customers. Upgrade for unlimited syncs plus inventory & price sync.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				}
				?>
				<?php $erp7sync_wb_trial = erp7sync_get_plan_trial_days(); ?>
				<?php if ( $erp7sync_wb_trial > 0 ) : ?>
					<strong>
						<?php
						printf(
							/* translators: %d: number of free-trial days */
							esc_html__( 'Try Pro free for %d days — first charge after the trial, cancel anytime.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
							$erp7sync_wb_trial
						);
						?>
					</strong>
				<?php endif; ?>
			</p>
			<?php if ( ! empty( $buckets ) ) : ?>
				<div class="erp7sync-wpdash-banner__chips">
					<?php foreach ( $bucket_labels as $erp7sync_wb_key => $erp7sync_wb_label ) : ?>
						<?php
						if ( empty( $buckets[ $erp7sync_wb_key ] ) || ! is_array( $buckets[ $erp7sync_wb_key ] ) ) {
							continue;
						}
						$erp7sync_wb_used  = isset( $buckets[ $erp7sync_wb_key ]['used'] ) ? (int) $buckets[ $erp7sync_wb_key ]['used'] : 0;
						$erp7sync_wb_limit = isset( $buckets[ $erp7sync_wb_key ]['limit'] ) ? (int) $buckets[ $erp7sync_wb_key ]['limit'] : 10;
						?>
						<span class="erp7sync-wpdash-banner__chip <?php echo $erp7sync_wb_used >= $erp7sync_wb_limit ? 'is-full' : ''; ?>">
							<?php echo esc_html( sprintf( '%1$s %2$d/%3$d', $erp7sync_wb_label, $erp7sync_wb_used, $erp7sync_wb_limit ) ); ?>
						</span>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>
		</div>
		<div class="erp7sync-wpdash-banner__footer">
			<?php $erp7sync_wb_resume = erp7sync_get_pending_checkout_url(); ?>
			<?php if ( '' !== $erp7sync_wb_resume ) : ?>
				<a href="<?php echo esc_url( $erp7sync_wb_resume ); ?>" class="button button-primary erp7sync-wpdash-banner__btn"><?php esc_html_e( 'Complete your payment', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></a>
			<?php else : ?>
				<a href="<?php echo esc_url( erp7sync_upgrade_cta_href( $plans_url ) ); ?>" class="button button-primary erp7sync-wpdash-banner__btn"><?php echo esc_html( erp7sync_upgrade_cta_label( __( 'Upgrade to Pro', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) ); ?></a>
			<?php endif; ?>
			<a href="<?php echo esc_url( $settings_url ); ?>" class="button"><?php esc_html_e( 'Open Odoo Connector', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></a>
			<span class="erp7sync-wpdash-banner__note">
				<span class="dashicons dashicons-lock" aria-hidden="true"></span>
				<?php esc_html_e( 'Secure checkout via Stripe · Cancel anytime', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
			</span>
			<?php $erp7sync_proof = erp7sync_social_proof(); ?>
			<?php if ( ! empty( $erp7sync_proof['enabled'] ) ) : ?>
			<a class="erp7sync-wpdash-banner__proof" href="<?php echo esc_url( $erp7sync_proof['url'] ); ?>" target="_blank" rel="noopener noreferrer">
				<img src="<?php echo esc_url( ERP7SYNC_PLUGIN_URL . 'assets/images/shopify-app-icon.png' ); ?>" alt="" width="22" height="22" />
				<span class="erp7sync-wpdash-banner__stars" aria-hidden="true"><?php echo esc_html( erp7sync_social_proof_stars( $erp7sync_proof['rating'] ) ); ?></span>
				<?php
				printf(
					/* translators: 1: star rating, e.g. 5.0; 2: store name, e.g. Shopify App Store */
					esc_html__( 'From the team behind our %1$s-rated app on the %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					esc_html( number_format_i18n( $erp7sync_proof['rating'], 1 ) ),
					esc_html( $erp7sync_proof['badge'] )
				);
				?>
			</a>
			<?php endif; ?>
		</div>
	</div>
	<script>
	( function() {
		var btn = document.getElementById( 'erp7sync-wpdash-dismiss' );
		if ( ! btn ) { return; }
		btn.addEventListener( 'click', function() {
			var banner = document.getElementById( 'erp7sync-wpdash-banner' );
			if ( banner ) { banner.style.display = 'none'; }
			var data = new FormData();
			data.append( 'action', 'erp7sync_dismiss_wp_dash_banner' );
			data.append( 'nonce', '<?php echo esc_js( wp_create_nonce( 'erp7sync_wpdash_banner' ) ); ?>' );
			fetch( '<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>', { method: 'POST', credentials: 'same-origin', body: data } );
		} );
	} )();
	</script>
	<?php
}
add_action( 'admin_notices', 'erp7sync_render_wp_dashboard_banner' );

/**
 * Announcement bar (authored in the connector admin) for the plugin dashboard.
 * Not dismissible by design: the service controls what stores see, and an
 * announcement disappears only when the admin disables, schedules out or
 * deletes it in the connector.
 */
function erp7sync_render_announcement_bar() {
	if ( ! function_exists( 'erp7sync_get_announcements' ) ) {
		return;
	}
	// A store can be shown more than one: an announcement written for it, and
	// the general one it would otherwise have missed while that was running.
	$erp7sync_announcements = erp7sync_get_announcements();
	if ( empty( $erp7sync_announcements ) ) {
		return;
	}

	foreach ( $erp7sync_announcements as $announcement ) {
		if ( empty( $announcement['id'] ) ) {
			continue;
		}
		erp7sync_render_one_announcement( $announcement );
	}
}

/**
 * One announcement bar. Split out of the loop above so each is drawn the same
 * way, whatever a store happens to be shown.
 *
 * @param array $announcement id, title, message, type, link_url, link_label.
 */
function erp7sync_render_one_announcement( $announcement ) {
	$icons = array(
		'info'     => 'megaphone',
		'success'  => 'yes-alt',
		'warning'  => 'warning',
		'critical' => 'dismiss',
	);
	$icon = isset( $icons[ $announcement['type'] ] ) ? $icons[ $announcement['type'] ] : 'megaphone';
	?>
	<div class="erp7sync-announcement erp7sync-announcement--<?php echo esc_attr( $announcement['type'] ); ?>"
		id="erp7sync-announcement-<?php echo esc_attr( $announcement['id'] ); ?>" data-announcement-id="<?php echo esc_attr( $announcement['id'] ); ?>">
		<span class="erp7sync-announcement__icon dashicons dashicons-<?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span>
		<div class="erp7sync-announcement__body">
			<?php if ( '' !== $announcement['title'] ) : ?>
				<strong class="erp7sync-announcement__title"><?php echo esc_html( $announcement['title'] ); ?></strong>
			<?php endif; ?>
			<span class="erp7sync-announcement__text"><?php echo esc_html( $announcement['message'] ); ?></span>
		</div>
		<?php if ( '' !== $announcement['link_url'] ) : ?>
			<a class="erp7sync-announcement__cta" href="<?php echo esc_url( $announcement['link_url'] ); ?>" target="_blank" rel="noopener noreferrer">
				<?php
				echo esc_html( '' !== $announcement['link_label'] ? $announcement['link_label'] : __( 'Learn more', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
				?>
				<span class="dashicons dashicons-external" aria-hidden="true"></span>
			</a>
		<?php endif; ?>
	</div>
	<?php
}

/**
 * Support mailto with a pre-filled subject and the diagnostics we always end
 * up asking for (site, versions, plan). The admin sees and can edit it all in
 * their mail client before sending — nothing is transmitted by the plugin.
 *
 * @return string
 */
function erp7sync_support_email_url() {
	$email = defined( 'ERP7SYNC_SUPPORT_EMAIL' ) ? ERP7SYNC_SUPPORT_EMAIL : '';
	if ( '' === $email ) {
		return '';
	}
	$subject = __( 'Odoo Integration for WooCommerce — support request', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
	$body    = implode(
		"\n",
		array(
			__( 'Describe the issue here:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'',
			'',
			'---',
			__( 'Diagnostics (edit or remove before sending):', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'Site: ' . site_url(),
			'Plugin: ' . ( defined( 'ERP7SYNC_VERSION' ) ? ERP7SYNC_VERSION : '' ),
			'WordPress: ' . get_bloginfo( 'version' ),
			'WooCommerce: ' . ( defined( 'WC_VERSION' ) ? WC_VERSION : 'n/a' ),
			'PHP: ' . PHP_VERSION,
			'Odoo: ' . (string) get_option( 'erp7sync_version', get_option( 'erp7sync_odoo_version', 'unknown' ) ),
		)
	);
	return 'mailto:' . $email . '?subject=' . rawurlencode( $subject ) . '&body=' . rawurlencode( $body );
}

/**
 * Persistent "Get help" menu in the settings page header — the one support
 * surface visible on every tab without nagging. Uses <details> so it works
 * without JavaScript; admin.js only adds click-outside closing.
 */
function erp7sync_render_help_menu() {
	$erp7sync_call_url = defined( 'ERP7SYNC_SUPPORT_CALL_URL' ) ? ERP7SYNC_SUPPORT_CALL_URL : '';
	$erp7sync_mail_url = erp7sync_support_email_url();
	?>
	<details class="erp7sync-help">
		<summary class="erp7sync-help__trigger">
			<span class="dashicons dashicons-sos" aria-hidden="true"></span>
			<?php esc_html_e( 'Get help', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
			<span class="dashicons dashicons-arrow-down-alt2 erp7sync-help__chevron" aria-hidden="true"></span>
		</summary>
		<div class="erp7sync-help__menu">
			<p class="erp7sync-help__intro"><?php esc_html_e( 'Stuck on a sync or setting up Odoo? We answer every message ourselves.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></p>
			<?php if ( '' !== $erp7sync_mail_url ) : ?>
				<a class="erp7sync-help__item" href="<?php echo esc_url( $erp7sync_mail_url ); ?>">
					<span class="dashicons dashicons-email-alt" aria-hidden="true"></span>
					<span>
						<strong><?php esc_html_e( 'Email support', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
						<small><?php echo esc_html( ERP7SYNC_SUPPORT_EMAIL ); ?></small>
					</span>
				</a>
			<?php endif; ?>
			<?php if ( '' !== $erp7sync_call_url ) : ?>
				<a class="erp7sync-help__item" href="<?php echo esc_url( $erp7sync_call_url ); ?>" target="_blank" rel="noopener noreferrer">
					<span class="dashicons dashicons-calendar-alt" aria-hidden="true"></span>
					<span>
						<strong><?php esc_html_e( 'Schedule a call', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
						<small><?php esc_html_e( '15 minutes, screen share, free', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></small>
					</span>
				</a>
			<?php endif; ?>
			<a class="erp7sync-help__item" href="<?php echo esc_url( erp7sync_admin_tab_url( 'health', 'overview' ) ); ?>">
				<span class="dashicons dashicons-sos" aria-hidden="true"></span>
				<span>
					<strong><?php esc_html_e( 'Run diagnostics', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
					<small><?php esc_html_e( 'Check the connection and common issues', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></small>
				</span>
			</a>
			<a class="erp7sync-help__item" href="<?php echo esc_url( erp7sync_admin_tab_url( 'health', 'logs' ) ); ?>">
				<span class="dashicons dashicons-list-view" aria-hidden="true"></span>
				<span>
					<strong><?php esc_html_e( 'View sync logs', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></strong>
					<small><?php esc_html_e( 'See exactly what synced and why', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></small>
				</span>
			</a>
		</div>
	</details>
	<?php
}

/**
 * Setup checklist for the dashboard: what is configured, and what is next.
 *
 * A step counts as done once its tab has been saved — the keys below only exist
 * in the unified settings after a save, so "never visited" is distinguishable
 * from "visited and turned off". Turning a sync off is a decision, not an
 * incomplete step, so it still counts as done.
 *
 * @return array<int, array>
 */
function erp7sync_setup_steps() {
	// Read the unified settings option directly. erp7sync_get_settings() returns
	// a narrow legacy-shaped view (connection fields plus a few config keys) and
	// does NOT carry the per-area flags below, so checking it reported every
	// step as untouched no matter what had been saved.
	$settings = (array) get_option( 'erp7sync_integration_settings', array() );

	// Presence is not a usable signal: these keys are seeded with 'no' before
	// anyone visits the tab, so "key exists" marked every area complete. Use the
	// value — an area counts once it is actually switched on.
	$enabled = function ( $key ) use ( $settings ) {
		$value = $settings[ $key ] ?? '';
		return in_array( $value, array( 'yes', '1', 1, true ), true );
	};

	return array(
		array(
			'key'   => 'products',
			'label' => __( 'Product sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'desc'  => __( 'Choose how products and stock move between Odoo and WooCommerce.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'url'   => admin_url( 'admin.php?page=wc-odoo-settings&tab=products' ),
			'done'  => $enabled( 'product_sync_enabled' ) || $enabled( 'inventory_sync_enabled' ),
		),
		array(
			'key'   => 'orders',
			'label' => __( 'Order sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'desc'  => __( 'Decide when orders are sent to Odoo and whether they come back.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'url'   => admin_url( 'admin.php?page=wc-odoo-settings&tab=orders' ),
			'done'  => $enabled( 'order_sync_enabled' ),
		),
		array(
			'key'   => 'customers',
			'label' => __( 'Customer sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'desc'  => __( 'Pick which customer roles are exported to Odoo, and when.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'url'   => admin_url( 'admin.php?page=wc-odoo-settings&tab=customers' ),
			'done'  => $enabled( 'customer_export_enabled' ),
		),
	);
}

/**
 * Support links for use inside a settings card.
 *
 * Same destinations as the admin-footer line, but placed where people actually
 * get stuck — connecting Odoo is where setup most often stalls, and the footer
 * is easy to miss.
 *
 * @return string HTML.
 */
function erp7sync_support_inline_links() {
	$parts = array(
		'<a href="' . esc_url( erp7sync_support_email_url() ) . '">' . esc_html( ERP7SYNC_SUPPORT_EMAIL ) . '</a>',
		'<a href="' . esc_url( ERP7SYNC_SUPPORT_CALL_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Schedule a call', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</a>',
	);
	return '<p class="erp7sync-card-support"><span class="dashicons dashicons-sos" aria-hidden="true"></span> '
		. '<strong>' . esc_html__( 'Need help?', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</strong> '
		. implode( ' <span class="erp7sync-card-support__sep">·</span> ', $parts )
		. '</p>';
}

/**
 * Quiet support line in the admin footer of the plugin's own pages.
 *
 * @param string $text Existing footer text.
 * @return string
 */
function erp7sync_admin_footer_support( $text ) {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page check.
	$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';
	if ( 'wc-odoo-settings' !== $page ) {
		return $text;
	}
	$parts = array(
		'<a href="' . esc_url( erp7sync_support_email_url() ) . '">' . esc_html( ERP7SYNC_SUPPORT_EMAIL ) . '</a>',
		'<a href="' . esc_url( ERP7SYNC_SUPPORT_CALL_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Schedule a call', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</a>',
		'<a href="' . esc_url( erp7sync_admin_tab_url( 'health', 'overview' ) ) . '">' . esc_html__( 'Troubleshooting', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</a>',
	);
	return '<span class="erp7sync-footer-support">' . esc_html__( 'Need help?', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . ' ' . implode( ' <span class="erp7sync-footer-support__sep">·</span> ', $parts ) . '</span>';
}
add_filter( 'admin_footer_text', 'erp7sync_admin_footer_support' );

/**
 * Free-trial days offered by the connector's first plan (0 = no trial).
 * Used to make every upgrade CTA trial-aware from one source of truth.
 *
 * @return int
 */
function erp7sync_get_plan_trial_days() {
	$plans = function_exists( 'erp7sync_get_connector_pricing_plans' ) ? erp7sync_get_connector_pricing_plans() : array();
	$first = ( is_array( $plans ) && ! empty( $plans ) ) ? reset( $plans ) : null;
	return ( is_array( $first ) && ! empty( $first['trial_days'] ) ) ? absint( $first['trial_days'] ) : 0;
}

/**
 * Direct Stripe-checkout URL for the first available plan (nonce-protected
 * admin-post GET). Trial CTAs use this so one click lands on the payment page.
 *
 * @return string
 */
function erp7sync_direct_checkout_url() {
	return wp_nonce_url( admin_url( 'admin-post.php?action=erp7sync_start_checkout' ), 'erp7sync_direct_checkout' );
}

/**
 * Upgrade CTA target: resume an unfinished checkout when one exists, start
 * checkout directly when a trial is offered, otherwise the given fallback
 * (normally the Plans tab).
 *
 * @param string $fallback URL when no trial/pending checkout applies.
 * @return string
 */
function erp7sync_upgrade_cta_href( $fallback ) {
	$erp7sync_resume = erp7sync_get_pending_checkout_url();
	if ( '' !== $erp7sync_resume ) {
		return $erp7sync_resume;
	}
	if ( erp7sync_get_plan_trial_days() > 0 ) {
		return erp7sync_direct_checkout_url();
	}
	return $fallback;
}

/**
 * Upgrade CTA label: advertises the free trial when the plan has one.
 *
 * @param string $fallback Label when no trial is configured.
 * @return string
 */
function erp7sync_upgrade_cta_label( $fallback ) {
	$erp7sync_days = erp7sync_get_plan_trial_days();
	if ( $erp7sync_days > 0 ) {
		/* translators: %d: number of free-trial days */
		return sprintf( __( 'Start %d-day free trial', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $erp7sync_days );
	}
	return $fallback;
}

/**
 * Vertical upgrade sidebar for settings tabs (free stores only).
 * Renders nothing for paid stores — callers can wrap content in
 * .erp7sync-sidebar-layout unconditionally; the main column stretches
 * to full width when this aside is absent.
 */
function erp7sync_render_upgrade_sidebar() {
	// Server usage verdict wins; local subscription flag only as fallback.
	$usage = function_exists( 'erp7sync_get_usage_cached' ) ? erp7sync_get_usage_cached() : null;
	if ( is_array( $usage ) ) {
		if ( ! empty( $usage['unlimited'] ) ) {
			return;
		}
	} elseif ( erp7sync_has_active_subscription() ) {
		return;
	}

	$buckets       = ( is_array( $usage ) && ! empty( $usage['buckets'] ) && is_array( $usage['buckets'] ) ) ? $usage['buckets'] : array();
	$bucket_labels = array(
		'orders'    => __( 'Orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'products'  => __( 'Products', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'customers' => __( 'Customers', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
	);
	$plans_url     = admin_url( 'admin.php?page=wc-odoo-settings&tab=features' );
	?>
	<aside class="erp7sync-upgrade-sidebar">
		<span class="erp7sync-upgrade-sidebar__eyebrow"><?php esc_html_e( 'Free plan', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
		<h3 class="erp7sync-upgrade-sidebar__title"><?php esc_html_e( 'Go unlimited with Pro', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h3>
		<p class="erp7sync-upgrade-sidebar__sub">
			<?php
			$erp7sync_us_allowance = erp7sync_free_plan_allowance();
			if ( is_array( $erp7sync_us_allowance ) ) {
				printf(
					/* translators: %s: the free monthly allowance, e.g. "10 orders, 10 products and 10 customers" */
					esc_html__( '%s per month on Free. Pro removes every limit.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					esc_html( erp7sync_free_plan_allowance_phrase( $erp7sync_us_allowance ) )
				);
			} else {
				esc_html_e( 'A monthly allowance of orders, products and customers on Free. Pro removes every limit.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
			}
			?>
		</p>
		<?php if ( ! empty( $buckets ) ) : ?>
			<div class="erp7sync-upgrade-sidebar__meters">
				<?php foreach ( $bucket_labels as $erp7sync_us_key => $erp7sync_us_label ) : ?>
					<?php
					if ( empty( $buckets[ $erp7sync_us_key ] ) || ! is_array( $buckets[ $erp7sync_us_key ] ) ) {
						continue;
					}
					$erp7sync_us_used  = isset( $buckets[ $erp7sync_us_key ]['used'] ) ? (int) $buckets[ $erp7sync_us_key ]['used'] : 0;
					$erp7sync_us_limit = isset( $buckets[ $erp7sync_us_key ]['limit'] ) ? (int) $buckets[ $erp7sync_us_key ]['limit'] : 10;
					$erp7sync_us_pct   = $erp7sync_us_limit > 0 ? min( 100, round( ( $erp7sync_us_used / $erp7sync_us_limit ) * 100 ) ) : 0;
					$erp7sync_us_state = $erp7sync_us_used >= $erp7sync_us_limit ? 'is-full' : ( $erp7sync_us_pct >= 70 ? 'is-warn' : '' );
					?>
					<div class="erp7sync-upgrade-sidebar__meter">
						<div class="erp7sync-upgrade-sidebar__meter-head">
							<span><?php echo esc_html( $erp7sync_us_label ); ?></span>
							<span><?php echo esc_html( $erp7sync_us_used . '/' . $erp7sync_us_limit ); ?></span>
						</div>
						<div class="erp7sync-upgrade-sidebar__meter-track" role="progressbar" aria-valuenow="<?php echo esc_attr( $erp7sync_us_used ); ?>" aria-valuemin="0" aria-valuemax="<?php echo esc_attr( $erp7sync_us_limit ); ?>" aria-label="<?php echo esc_attr( $erp7sync_us_label ); ?>">
							<div class="erp7sync-upgrade-sidebar__meter-fill <?php echo esc_attr( $erp7sync_us_state ); ?>" style="width: <?php echo esc_attr( $erp7sync_us_pct ); ?>%;"></div>
						</div>
					</div>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>
		<ul class="erp7sync-upgrade-sidebar__perks">
			<li><span class="dashicons dashicons-yes" aria-hidden="true"></span><?php esc_html_e( 'Unlimited syncs', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></li>
			<li><span class="dashicons dashicons-yes" aria-hidden="true"></span><?php esc_html_e( 'Inventory & price sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></li>
			<li><span class="dashicons dashicons-yes" aria-hidden="true"></span><?php esc_html_e( 'Priority support', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></li>
		</ul>
		<a href="<?php echo esc_url( erp7sync_upgrade_cta_href( $plans_url ) ); ?>" class="button button-primary erp7sync-upgrade-sidebar__cta"><?php echo esc_html( erp7sync_upgrade_cta_label( __( 'Upgrade to Pro', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) ); ?></a>
		<span class="erp7sync-upgrade-sidebar__trust">
			<span class="dashicons dashicons-lock" aria-hidden="true"></span>
			<?php esc_html_e( 'Secure checkout via Stripe', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
		</span>
		<?php $erp7sync_proof = erp7sync_social_proof(); ?>
		<?php if ( ! empty( $erp7sync_proof['enabled'] ) ) : ?>
		<a class="erp7sync-upgrade-sidebar__proof" href="<?php echo esc_url( $erp7sync_proof['url'] ); ?>" target="_blank" rel="noopener noreferrer">
			<img src="<?php echo esc_url( ERP7SYNC_PLUGIN_URL . 'assets/images/shopify-app-icon.png' ); ?>" alt="" width="20" height="20" />
			<span aria-hidden="true"><?php echo esc_html( erp7sync_social_proof_stars( $erp7sync_proof['rating'] ) ); ?></span>
			<?php
			printf(
				/* translators: 1: star rating; 2: store name */
				esc_html__( '%1$s on %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				esc_html( number_format_i18n( $erp7sync_proof['rating'], 1 ) ),
				esc_html( $erp7sync_proof['badge'] )
			);
			?>
		</a>
		<?php endif; ?>
	</aside>
	<?php
}

/**
 * Resume URL for a Stripe checkout the admin started but never finished.
 * Returns '' unless the local subscription record is still `pending`, a
 * stored checkout URL exists, and the Stripe session is younger than 24h
 * (sessions expire after a day — no dead links).
 *
 * @return string
 */
function erp7sync_get_pending_checkout_url() {
	$user_id = get_current_user_id();
	if ( ! $user_id ) {
		return '';
	}
	$contract_id = (string) get_user_meta( $user_id, 'erp7sync_contract_id', true );
	if ( '' === $contract_id ) {
		return '';
	}
	global $wpdb;
	$table = esc_sql( erp7sync_db_table( 'odoo_subscriptions' ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin's own escaped table.
	$status = $wpdb->get_var( $wpdb->prepare( "SELECT status FROM `{$table}` WHERE contract_id = %s LIMIT 1", $contract_id ) );
	if ( 'pending' !== $status ) {
		return '';
	}
	$url = get_transient( 'erp7sync_checkout_url_' . $contract_id );
	if ( empty( $url ) ) {
		$url = get_user_meta( $user_id, 'erp7sync_pending_checkout_url_' . $contract_id, true );
	}
	if ( empty( $url ) ) {
		return '';
	}
	// The transient is minted at checkout start with a 7-day TTL — derive the
	// session age from its expiry and drop anything past Stripe's 24h window.
	$expiry = (int) get_option( '_transient_timeout_erp7sync_checkout_url_' . $contract_id, 0 );
	if ( $expiry > 0 && ( time() - ( $expiry - 7 * DAY_IN_SECONDS ) ) > DAY_IN_SECONDS ) {
		return '';
	}
	return esc_url_raw( $url );
}

/**
 * Post-checkout outcome modal on the Plans tab:
 * - success (payment completed): celebration — everything is already in this
 *   plugin, so the CTA goes straight to syncing (no Pro download step).
 * - canceled (Stripe checkout abandoned): consolation with a retry CTA.
 * The success outcome travels via a one-shot transient set by
 * ERP7Sync_Subscription_Callback::handle_callback(); cancel is read from the
 * Stripe return params directly.
 */
function erp7sync_render_checkout_outcome_modal() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only page/tab/Stripe-return checks.
	// Any plugin settings tab: older checkout sessions carry cancel URLs
	// without a tab param, so a features-only gate misses those returns.
	$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';
	if ( 'wc-odoo-settings' !== $page ) {
		return;
	}

	$erp7sync_outcome_key = 'erp7sync_checkout_outcome_' . get_current_user_id();
	$erp7sync_outcome     = get_transient( $erp7sync_outcome_key );
	$erp7sync_resume_url  = '';
	if ( 'success' === $erp7sync_outcome ) {
		delete_transient( $erp7sync_outcome_key );
	} elseif ( isset( $_GET['canceled'] ) && 'yes' === sanitize_text_field( wp_unslash( $_GET['canceled'] ) ) ) {
		$erp7sync_outcome    = 'canceled';
		$erp7sync_resume_url = erp7sync_get_pending_checkout_url();
	} else {
		// No explicit return params — but a checkout started earlier may still
		// be open (tab closed, browser Back). Nudge to complete the payment.
		$erp7sync_resume_url = erp7sync_get_pending_checkout_url();
		if ( '' === $erp7sync_resume_url ) {
			return;
		}
		$erp7sync_outcome = 'incomplete';
	}
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	$erp7sync_is_success = ( 'success' === $erp7sync_outcome );
	?>
	<div class="erp7sync-upgrade-modal-overlay erp7sync-outcome-overlay" id="erp7sync-outcome-modal-overlay" aria-hidden="true">
		<div class="erp7sync-upgrade-modal erp7sync-outcome-modal <?php echo $erp7sync_is_success ? 'erp7sync-outcome-modal--celebrate' : 'erp7sync-outcome-modal--missed'; ?>" role="dialog" aria-modal="true" aria-labelledby="erp7sync-outcome-headline" tabindex="-1">
			<button type="button" class="erp7sync-upgrade-modal__close" aria-label="<?php esc_attr_e( 'Close', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>">&times;</button>
			<div class="erp7sync-outcome-modal__emoji" aria-hidden="true"><?php echo $erp7sync_is_success ? '🎉' : '😕'; ?></div>
			<h2 class="erp7sync-upgrade-modal__headline" id="erp7sync-outcome-headline">
				<?php
				if ( $erp7sync_is_success ) {
					esc_html_e( 'Woohoo! You’ve just unlocked unlimited sync with Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				} elseif ( 'incomplete' === $erp7sync_outcome ) {
					esc_html_e( 'Complete your payment — unlimited sync is one step away', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				} else {
					esc_html_e( 'Ohh no — you missed the chance to unlock unlimited sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				}
				?>
			</h2>
			<p class="erp7sync-upgrade-modal__sub">
				<?php
				if ( $erp7sync_is_success ) {
					esc_html_e( 'Every order, product and customer now syncs without limits — plus inventory & price sync. It’s all live in this plugin, nothing extra to install.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				} elseif ( 'incomplete' === $erp7sync_outcome ) {
					// Stripe or PayPal: the open checkout may be either.
					esc_html_e( 'Your secure checkout is still open. Finish it to unlock unlimited syncs, inventory & price sync and priority support.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				} else {
					esc_html_e( 'Grow your business with unlimited syncs, inventory & price sync and priority support — your plan is one click away.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				}
				?>
			</p>
			<?php if ( $erp7sync_is_success ) : ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-odoo-settings&tab=orders' ) ); ?>" class="button button-primary erp7sync-upgrade-modal__cta"><?php esc_html_e( 'Start syncing', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></a>
				<button type="button" class="erp7sync-upgrade-modal__later"><?php esc_html_e( 'Close', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></button>
			<?php elseif ( '' !== $erp7sync_resume_url ) : ?>
				<a href="<?php echo esc_url( $erp7sync_resume_url ); ?>" class="button button-primary erp7sync-upgrade-modal__cta"><?php esc_html_e( 'Complete payment', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></a>
				<button type="button" class="erp7sync-upgrade-modal__later"><?php esc_html_e( 'Maybe later', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></button>
			<?php else : ?>
				<button type="button" class="button button-primary erp7sync-upgrade-modal__cta" id="erp7sync-outcome-retry"><?php esc_html_e( 'Get unlimited sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></button>
				<button type="button" class="erp7sync-upgrade-modal__later"><?php esc_html_e( 'Maybe later', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></button>
			<?php endif; ?>
		</div>
	</div>
	<script>
	( function() {
		var overlay = document.getElementById( 'erp7sync-outcome-modal-overlay' );
		if ( ! overlay ) { return; }
		// The "complete payment" nudge re-renders on every plugin page while a
		// checkout is pending — snooze per browser session once dismissed.
		var isIncomplete = <?php echo 'incomplete' === $erp7sync_outcome ? 'true' : 'false'; ?>;
		if ( isIncomplete && window.sessionStorage && sessionStorage.getItem( 'erp7syncPayLater' ) ) { return; }
		var close = function() {
			overlay.classList.remove( 'open' );
			overlay.setAttribute( 'aria-hidden', 'true' );
			if ( isIncomplete && window.sessionStorage ) { sessionStorage.setItem( 'erp7syncPayLater', '1' ); }
		};
		setTimeout( function() {
			overlay.classList.add( 'open' );
			overlay.setAttribute( 'aria-hidden', 'false' );
			var dialog = overlay.querySelector( '.erp7sync-upgrade-modal' );
			if ( dialog ) { dialog.focus(); }
		}, 400 );
		overlay.addEventListener( 'click', function( e ) {
			if ( e.target === overlay ) { close(); }
		} );
		overlay.querySelectorAll( '.erp7sync-upgrade-modal__close, .erp7sync-upgrade-modal__later' ).forEach( function( el ) {
			el.addEventListener( 'click', close );
		} );
		document.addEventListener( 'keydown', function( e ) {
			if ( 'Escape' === e.key && overlay.classList.contains( 'open' ) ) { close(); }
		} );
		var retry = document.getElementById( 'erp7sync-outcome-retry' );
		if ( retry ) {
			retry.addEventListener( 'click', function() {
				close();
				var cta = document.querySelector( '.erp7sync-pricing-card--hero .erp7sync-plan-cta' );
				if ( cta ) {
					cta.scrollIntoView( { behavior: 'smooth', block: 'center' } );
					cta.focus();
				}
			} );
		}
		// Don't re-trigger the cancel modal on refresh.
		if ( window.history && window.history.replaceState ) {
			var url = new URL( window.location.href );
			[ 'canceled', 'success', 'notice', 'session_id' ].forEach( function( p ) { url.searchParams.delete( p ); } );
			window.history.replaceState( null, '', url.toString() );
		}
	} )();
	</script>
	<?php
}
add_action( 'admin_footer', 'erp7sync_render_checkout_outcome_modal' );

/**
 * Floating progress widget for running imports/exports, on every admin screen.
 *
 * Renders nothing at all unless a sync is running. Deciding that costs a few
 * option reads and, on a free plan, a cached usage lookup — never a remote
 * call, which is the whole reason erp7sync_get_active_syncs() uses
 * erp7sync_get_usage_cached(). Styles and JS are inline because the plugin's
 * admin assets are not enqueued outside its own pages.
 */
function erp7sync_render_sync_widget() {
	if ( ! current_user_can( 'manage_options' ) || ! function_exists( 'erp7sync_get_active_syncs' ) ) {
		return;
	}

	$erp7sync_syncs = erp7sync_get_active_syncs();
	// Also render for a run that finished moments ago, so its result is
	// reported even if the page loaded just after it completed.
	$erp7sync_recent = function_exists( 'erp7sync_get_recent_completions' ) ? erp7sync_get_recent_completions() : array();
	if ( empty( $erp7sync_syncs ) && empty( $erp7sync_recent ) ) {
		return;
	}
	$erp7sync_settings_url = admin_url( 'admin.php?page=wc-odoo-settings' );
	?>
	<style>
		#erp7sync-sync-widget { position: fixed; right: 20px; bottom: 40px; z-index: 99998; width: 320px; max-width: calc(100vw - 40px); background: #fff; border: 1px solid #dcc9d7; border-top: 3px solid #714B67; border-radius: 10px; box-shadow: 0 6px 24px rgba(0,0,0,.16); font-size: 13px; color: #1d2327; transition: bottom .2s ease; }
		/* The support chat launcher sits bottom-right on the plugin's own pages. */
		#erp7sync-sync-widget.has-chat-launcher { bottom: 110px; }
		#erp7sync-sync-widget[hidden] { display: none; }
		.erp7sync-sw__track.is-preparing { overflow: hidden; }
		.erp7sync-sw__track.is-preparing .erp7sync-sw__fill { width: 30% !important; animation: erp7sync-sw-slide 1.2s ease-in-out infinite; }
		@keyframes erp7sync-sw-slide { 0% { margin-left: -30%; } 100% { margin-left: 100%; } }
		.erp7sync-sw__head { display: flex; align-items: center; gap: 8px; padding: 10px 12px; border-bottom: 1px solid #f0f0f1; }
		.erp7sync-sw__title { font-weight: 600; flex: 1; display: inline-flex; align-items: center; gap: 6px; }
		.erp7sync-sw__spin { width: 12px; height: 12px; border: 2px solid #dcc9d7; border-top-color: #714B67; border-radius: 50%; animation: erp7sync-sw-spin .9s linear infinite; }
		@keyframes erp7sync-sw-spin { to { transform: rotate(360deg); } }
		@media (prefers-reduced-motion: reduce) { .erp7sync-sw__spin { animation: none; } }
		.erp7sync-sw__toggle { background: none; border: 0; cursor: pointer; color: #787c82; font-size: 16px; line-height: 1; padding: 2px 4px; }
		.erp7sync-sw__toggle:hover { color: #1d2327; }
		.erp7sync-sw__body { padding: 4px 12px 10px; max-height: 50vh; overflow-y: auto; }
		.erp7sync-sw.is-collapsed .erp7sync-sw__body, .erp7sync-sw.is-collapsed .erp7sync-sw__foot { display: none; }
		.erp7sync-sw__row { padding: 8px 0; border-bottom: 1px solid #f6f7f7; }
		.erp7sync-sw__row:last-child { border-bottom: 0; }
		.erp7sync-sw__label { display: flex; justify-content: space-between; gap: 8px; font-weight: 600; margin-bottom: 5px; }
		.erp7sync-sw__count { font-weight: 400; color: #646970; white-space: nowrap; }
		.erp7sync-sw__track { height: 7px; background: #e6dfe4; border-radius: 999px; overflow: hidden; }
		.erp7sync-sw__fill { height: 100%; background: #714B67; border-radius: 999px; transition: width .3s ease; }
		.erp7sync-sw__fill.is-done { background: #2f8f5b; }
		#erp7sync-sync-widget.is-done { border-top-color: #2f8f5b; }
		.erp7sync-sw.is-done .erp7sync-sw__spin { border: 2px solid #2f8f5b; border-radius: 50%; animation: none; }
		.erp7sync-sw__meta { display: flex; justify-content: space-between; align-items: center; gap: 8px; margin-top: 5px; font-size: 11.5px; color: #646970; }
		.erp7sync-sw__stop { background: none; border: 0; color: #b32d2e; cursor: pointer; font-size: 11.5px; font-weight: 600; padding: 0; }
		.erp7sync-sw__stop:hover { text-decoration: underline; }
		.erp7sync-sw__foot { display: flex; justify-content: space-between; align-items: center; gap: 8px; padding: 8px 12px; border-top: 1px solid #f0f0f1; font-size: 11.5px; }
		.erp7sync-sw__foot a { color: #714B67; font-weight: 600; text-decoration: none; }
		.erp7sync-sw__stop-all { color: #b32d2e; background: none; border: 0; cursor: pointer; font-weight: 600; font-size: 11.5px; padding: 0; }
		@media (max-width: 782px) { #erp7sync-sync-widget { right: 10px; bottom: 10px; width: auto; left: 10px; } }
	</style>
	<div id="erp7sync-sync-widget" class="erp7sync-sw" role="status" aria-live="polite">
		<div class="erp7sync-sw__head">
			<span class="erp7sync-sw__title"><span class="erp7sync-sw__spin" aria-hidden="true"></span> <span id="erp7sync-sw-heading"><?php esc_html_e( 'Sync in progress', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span></span>
			<button type="button" class="erp7sync-sw__toggle" id="erp7sync-sw-toggle" aria-label="<?php esc_attr_e( 'Collapse', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>">&minus;</button>
		</div>
		<div class="erp7sync-sw__body" id="erp7sync-sw-body"></div>
		<div class="erp7sync-sw__foot">
			<a href="<?php echo esc_url( $erp7sync_settings_url ); ?>"><?php esc_html_e( 'Open Odoo Connector', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></a>
			<button type="button" class="erp7sync-sw__stop-all" id="erp7sync-sw-stop-all" hidden><?php esc_html_e( 'Stop all', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></button>
		</div>
	</div>
	<script>
	( function() {
		var el = document.getElementById( 'erp7sync-sync-widget' );
		if ( ! el ) { return; }
		var ajaxUrl = <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;
		var nonce = <?php echo wp_json_encode( wp_create_nonce( 'erp7sync_nonce' ) ); ?>;
		var i18n = <?php
		echo wp_json_encode(
			array(
				'one'        => __( 'Sync in progress', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				/* translators: %d: number of syncs currently running. */
				'many'       => __( '%d syncs in progress', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				'stop'       => __( 'Stop', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				/* translators: %s: name of the sync being stopped, e.g. "Product import". */
				'confirm'    => __( 'Stop “%s”? Items already synced stay synced; the rest are cancelled.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				'confirmAll' => __( 'Stop all running syncs? Items already synced stay synced; the rest are cancelled.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				/* translators: %d: number of items skipped because the free plan limit was reached. */
				'skipped'    => __( '%d skipped — free plan limit', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				/* translators: %d: number of items that failed to sync. */
				'failed'     => __( '%d failed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				'done'       => __( 'Sync complete', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				/* translators: %d: number of syncs that just finished. */
				'doneMany'   => __( '%d syncs complete', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				/* translators: 1: items synced successfully, 2: items processed in total. */
				'doneDetail' => __( '%1$d of %2$d synced', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				/* translators: %s: name of the sync currently running, e.g. "Product import". */
				'locked'     => __( 'Unavailable while “%s” is running. Stop it first, or wait for it to finish.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			)
		);
		?>;
		var body = document.getElementById( 'erp7sync-sw-body' );
		var heading = document.getElementById( 'erp7sync-sw-heading' );
		var stopAll = document.getElementById( 'erp7sync-sw-stop-all' );
		// Reschedule after each response rather than on a fixed interval. This
		// widget renders on every admin screen, and during a sync it polls while
		// the page is already competing for PHP workers: with setInterval a poll
		// that outlasts the gap does not delay the next one, so on a slow host
		// requests stack and each holds a worker — the site gets slower the
		// slower it already is. 'polling' tracks the loop, 'timer' only the
		// pending tick, so a request in flight is never mistaken for an idle loop.
		var POLL_MS = 10000;
		var timer = null, polling = false, inFlight = false;
		// A run still being started turns into a real one within seconds; look
		// again sooner so the counts replace "Preparing" promptly.
		var PREPARING_MS = 3000, preparing = false;

		function esc( s ) {
			var d = document.createElement( 'div' );
			d.textContent = String( s == null ? '' : s );
			return d.innerHTML;
		}

		function post( action, extra ) {
			var data = new FormData();
			data.append( 'action', action );
			data.append( 'nonce', nonce );
			Object.keys( extra || {} ).forEach( function( k ) { data.append( k, extra[ k ] ); } );
			return fetch( ajaxUrl, { method: 'POST', credentials: 'same-origin', body: data } ).then( function( r ) { return r.json(); } );
		}

		var ackSent = false;

		// Buttons that kick off a new sweep, mapped to the area they touch. A
		// running sync locks only its OWN area: re-running a product import
		// while one is in flight would double-queue the same products, but it
		// is no reason to stop someone exporting orders. '*' marks an action
		// that is destructive for every flow, so any running sync locks it.
		var TRIGGERS = {
			'manual-import-products':              'products',
			'wc-odoo-realtime-sync-products-btn':  'products',
			'wc-odoo-import-images-btn':           'products',
			'wc-odoo-export-products-btn':         'products',
			'wc-odoo-realtime-sync-inventory-btn': 'products',
			'wc-odoo-import-all-orders-btn':       'orders',
			'wc-odoo-export-orders-btn':           'orders',
			'wc-odoo-export-customers-btn':        'customers',
			'wc-odoo-clear-all-queues-btn':        '*'
		};

		// Sync flow key -> area. Mirrors erp7sync_sync_flows(); an unrecognised
		// key locks nothing but still counts as "something is running" for '*'.
		var FLOW_AREA = {
			product_import:         'products',
			product_import_extras:  'products',
			realtime_sync:          'products',
			order_import:    'orders',
			order_export:    'orders',
			customer_export: 'customers'
		};

		// Only ever re-enable what we disabled: a button may also be disabled by
		// its own handler or by a quota limit, and clearing that would hand the
		// admin a button that fails when clicked.
		function setTriggersLocked( syncs ) {
			var holders = {};
			var anyLabel = null;
			( syncs || [] ).forEach( function( s ) {
				var area = FLOW_AREA[ s.key ];
				if ( area && ! holders[ area ] ) { holders[ area ] = s.label; }
				if ( ! anyLabel ) { anyLabel = s.label; }
			} );

			Object.keys( TRIGGERS ).forEach( function( id ) {
				var b = document.getElementById( id );
				if ( ! b ) { return; }
				var area = TRIGGERS[ id ];
				var holder = ( '*' === area ) ? anyLabel : ( holders[ area ] || null );
				if ( holder ) {
					if ( ! b.disabled ) {
						b.disabled = true;
						b.setAttribute( 'data-erp7sync-lock', '1' );
						b.setAttribute( 'data-erp7sync-title', b.title || '' );
						b.title = i18n.locked.replace( '%s', holder );
					}
				} else if ( b.getAttribute( 'data-erp7sync-lock' ) === '1' ) {
					b.disabled = false;
					b.title = b.getAttribute( 'data-erp7sync-title' ) || '';
					b.removeAttribute( 'data-erp7sync-lock' );
					b.removeAttribute( 'data-erp7sync-title' );
					// Re-enabling a button still labelled "Export Running..." reads
					// as a run that never ends. Only the trailing text node is
					// replaced: these buttons open with a dashicon span.
					var idle = b.getAttribute( 'data-erp7sync-idle-label' );
					if ( idle ) {
						var last = b.lastChild;
						while ( last && last.nodeType !== 3 ) { last = last.previousSibling; }
						if ( last ) { last.nodeValue = ' ' + idle; }
					}
				}
			} );
		}

		function renderDone( done ) {
			el.hidden = false;
			el.classList.add( 'is-done' );
			// Consume the result the first time it is shown, so navigating or
			// refreshing inside the retention window doesn't replay it.
			if ( ! ackSent ) {
				ackSent = true;
				post( 'erp7sync_ack_sync_completion' ).catch( function() {} );
			}
			heading.textContent = done.length > 1 ? i18n.doneMany.replace( '%d', done.length ) : i18n.done;
			stopAll.hidden = true;
			body.innerHTML = done.map( function( d ) {
				var detail = i18n.doneDetail.replace( '%1$d', d.synced ).replace( '%2$d', d.total );
				if ( d.failed > 0 ) { detail += ' · ' + i18n.failed.replace( '%d', d.failed ); }
				return '<div class="erp7sync-sw__row">' +
					'<div class="erp7sync-sw__label"><span>' + esc( d.label ) + '</span>' +
					'<span class="erp7sync-sw__count">' + d.synced + '/' + d.total + '</span></div>' +
					'<div class="erp7sync-sw__track"><div class="erp7sync-sw__fill is-done" style="width:100%"></div></div>' +
					'<div class="erp7sync-sw__meta"><span>' + esc( detail ) + '</span></div>' +
					'</div>';
			} ).join( '' );
			// Finished: nothing left to poll for. Let the result sit long enough
			// to read, then get out of the way.
			stop();
			setTimeout( function() { el.hidden = true; }, 10000 );
		}

		function render( syncs, completed ) {
			// Server truth drives the lock on every poll, so a sync that ends,
			// is stopped, or dies unlocks its area without a page reload.
			setTriggersLocked( syncs );
			preparing = syncs.some( function( s ) { return !! s.preparing; } );
			if ( ! syncs.length ) {
				if ( completed && completed.length ) { renderDone( completed ); return; }
				el.hidden = true;
				stop();
				return;
			}
			el.classList.remove( 'is-done' );
			el.hidden = false;
			heading.textContent = syncs.length > 1 ? i18n.many.replace( '%d', syncs.length ) : i18n.one;
			stopAll.hidden = syncs.length < 2;
			body.innerHTML = syncs.map( function( s ) {
				var notes = [];
				if ( s.note ) { notes.push( s.note ); }
				if ( s.failed > 0 ) { notes.push( i18n.failed.replace( '%d', s.failed ) ); }
				if ( s.quota_skipped > 0 ) { notes.push( i18n.skipped.replace( '%d', s.quota_skipped ) ); }
				return '<div class="erp7sync-sw__row">' +
					'<div class="erp7sync-sw__label"><span>' + esc( s.label ) + '</span>' +
					'<span class="erp7sync-sw__count">' + ( s.preparing ? '' : s.completed + '/' + s.total ) + '</span></div>' +
					'<div class="erp7sync-sw__track' + ( s.preparing ? ' is-preparing' : '' ) + '" role="progressbar" aria-valuenow="' + s.completed + '" aria-valuemin="0" aria-valuemax="' + s.total + '">' +
					'<div class="erp7sync-sw__fill" style="width:' + s.percent + '%"></div></div>' +
					'<div class="erp7sync-sw__meta"><span>' + esc( notes.join( ' · ' ) ) + '</span>' +
					( s.preparing ? '' : '<button type="button" class="erp7sync-sw__stop" data-flow="' + esc( s.key ) + '" data-label="' + esc( s.label ) + '">' + esc( i18n.stop ) + '</button>' ) + '</div>' +
					'</div>';
			} ).join( '' );
		}

		// The support chat loads asynchronously, so re-check as we poll and lift
		// the card above its launcher when it turns up.
		function avoidChatLauncher() {
			var chat = document.querySelector( '.zsiq_floatmain, [id^="zsiq_float"], #zsiqwidget' );
			el.classList.toggle( 'has-chat-launcher', !! chat );
		}

		function schedule( ms ) {
			if ( ! polling ) { return; }
			if ( timer ) { clearTimeout( timer ); }
			timer = setTimeout( tick, ms );
		}

		function tick() {
			timer = null;
			if ( ! polling ) { return; }
			// A background tab still costs a worker per poll and nobody is
			// looking at the result. Keep the loop alive, skip the request.
			if ( document.hidden ) { schedule( POLL_MS ); return; }
			poll();
		}

		function poll() {
			if ( inFlight ) { schedule( POLL_MS ); return; }
			inFlight = true;
			avoidChatLauncher();
			post( 'erp7sync_get_active_syncs' ).then( function( res ) {
				if ( res && res.success && res.data ) { render( res.data.syncs || [], res.data.completed || [] ); }
			} ).catch( function() { /* transient failure: try again next tick */ } ).then( function() {
				// render() may have called stop(); schedule() honours that.
				inFlight = false;
				schedule( preparing ? PREPARING_MS : POLL_MS );
			} );
		}

		function stop() {
			polling = false;
			if ( timer ) { clearTimeout( timer ); timer = null; }
		}

		function start() {
			if ( polling ) { return; }
			polling = true;
			schedule( 0 );
		}

		// Polling stops once nothing is running, so a sync started afterwards on
		// this page would go unnoticed and the buttons would stay unlocked.
		// Restart on any trigger click and re-poll once the request has had time
		// to register the run. Deliberately no optimistic disable here: the click
		// must reach the button's own handler untouched, and a sync that fails to
		// start would otherwise leave the buttons stuck until the next poll.
		document.addEventListener( 'click', function( e ) {
			var t = e.target && e.target.closest ? e.target.closest( 'button, a.button' ) : null;
			if ( ! t || ! t.id || ! TRIGGERS.hasOwnProperty( t.id ) ) { return; }
			start();
			// The request that starts the run may not have registered it when
			// start()'s first poll goes out, so take a second look just after.
			setTimeout( function() { schedule( 0 ); }, 800 );
		} );

		body.addEventListener( 'click', function( e ) {
			var btn = e.target.closest( '.erp7sync-sw__stop' );
			if ( ! btn ) { return; }
			if ( ! window.confirm( i18n.confirm.replace( '%s', btn.getAttribute( 'data-label' ) ) ) ) { return; }
			btn.disabled = true;
			post( 'erp7sync_stop_sync', { flow: btn.getAttribute( 'data-flow' ) } ).then( poll );
		} );

		stopAll.addEventListener( 'click', function() {
			if ( ! window.confirm( i18n.confirmAll ) ) { return; }
			stopAll.disabled = true;
			post( 'erp7sync_stop_sync', { flow: 'all' } ).then( function() { stopAll.disabled = false; poll(); } );
		} );

		var toggle = document.getElementById( 'erp7sync-sw-toggle' );
		if ( window.sessionStorage && sessionStorage.getItem( 'erp7syncSyncWidgetCollapsed' ) === '1' ) {
			el.classList.add( 'is-collapsed' );
			toggle.textContent = '+';
		}
		toggle.addEventListener( 'click', function() {
			var collapsed = el.classList.toggle( 'is-collapsed' );
			toggle.textContent = collapsed ? '+' : '−';
			if ( window.sessionStorage ) { sessionStorage.setItem( 'erp7syncSyncWidgetCollapsed', collapsed ? '1' : '0' ); }
		} );

		window.addEventListener( 'beforeunload', stop );
		start();
	} )();
	</script>
	<?php
}
add_action( 'admin_footer', 'erp7sync_render_sync_widget' );

/**
 * AJAX: dismiss the WP-dashboard upgrade banner for 30 days (per user).
 */
function erp7sync_ajax_dismiss_wp_dash_banner() {
	check_ajax_referer( 'erp7sync_wpdash_banner', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error();
	}
	update_user_meta( get_current_user_id(), 'erp7sync_wp_dash_banner_dismissed', time() + 30 * DAY_IN_SECONDS );
	wp_send_json_success();
}
add_action( 'wp_ajax_erp7sync_dismiss_wp_dash_banner', 'erp7sync_ajax_dismiss_wp_dash_banner' );

/**
 * Upgrade modal for free stores on the working tabs (Products / Orders /
 * Customers). Centered dialog, shown by JS after a short delay; dismissing
 * snoozes it for 7 days (user meta) so it never becomes a nag. The headline
 * turns usage-aware once any free bucket is ≥70% consumed.
 */
/**
 * The update WordPress has already found for this plugin, if any.
 *
 * Read from the transient WordPress fills twice a day — the same data behind
 * the "update available" line on the Plugins screen — so this can never claim
 * a version WordPress does not offer. A site running a hand-built zip has no
 * update source, and gets nothing.
 *
 * @return array{version:string,basename:string,details_url:string}|null
 */
function erp7sync_available_plugin_update() {
	$basename = plugin_basename( ERP7SYNC_PLUGIN_FILE );
	$updates  = get_site_transient( 'update_plugins' );
	if ( ! is_object( $updates ) || empty( $updates->response[ $basename ] ) ) {
		return null;
	}

	$offer   = $updates->response[ $basename ];
	$version = isset( $offer->new_version ) ? (string) $offer->new_version : '';
	if ( '' === $version || ! version_compare( $version, ERP7SYNC_VERSION, '>' ) ) {
		return null;
	}

	return array(
		'version'  => $version,
		'basename' => $basename,
	);
}

/**
 * Tell an admin that an update is waiting.
 *
 * The Plugins screen says so too, but a shop owner living on the sync tabs can
 * go weeks without opening it. Closing it clears it for the page; starting the
 * update settles that version for good, so a failed or abandoned update run
 * does not bring the same modal straight back.
 *
 * @return void
 */
function erp7sync_render_update_modal() {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only page check.
	$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';
	// phpcs:enable
	if ( 'wc-odoo-settings' !== $page ) {
		return;
	}

	// Only someone who can actually do the update should be asked to.
	if ( ! current_user_can( 'update_plugins' ) ) {
		return;
	}

	$update = erp7sync_available_plugin_update();
	if ( ! $update ) {
		return;
	}

	// One modal at a time: the upgrade offer and a checkout outcome both live
	// in the footer, and two dialogs at once is nobody's idea of an upgrade.
	if ( function_exists( 'erp7sync_get_pending_checkout_url' ) && '' !== erp7sync_get_pending_checkout_url() ) {
		return;
	}

	$dismissed = (string) get_user_meta( get_current_user_id(), 'erp7sync_update_modal_dismissed', true );
	if ( '' !== $dismissed && version_compare( $dismissed, $update['version'], '>=' ) ) {
		return;
	}

	$update_url = wp_nonce_url(
		self_admin_url( 'update.php?action=upgrade-plugin&plugin=' . rawurlencode( $update['basename'] ) ),
		'upgrade-plugin_' . $update['basename']
	);
	?>
	<div id="erp7sync-update-modal-overlay" class="erp7sync-upgrade-modal-overlay" aria-hidden="true" data-erp7sync-update-version="<?php echo esc_attr( $update['version'] ); ?>">
		<div class="erp7sync-upgrade-modal" role="dialog" aria-modal="true" aria-labelledby="erp7sync-update-modal-title" tabindex="-1">
			<button type="button" class="erp7sync-upgrade-modal__close" aria-label="<?php esc_attr_e( 'Close', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>">&times;</button>
			<h2 id="erp7sync-update-modal-title" class="erp7sync-upgrade-modal__headline">
				<?php
				printf(
					/* translators: %s: the new plugin version, e.g. 2.2.8 */
					esc_html__( 'Version %s is available', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					esc_html( $update['version'] )
				);
				?>
			</h2>
			<p class="erp7sync-upgrade-modal__sub">
				<?php
				printf(
					/* translators: 1: installed version, 2: new version */
					esc_html__( 'This store runs %1$s. Updating to %2$s takes a moment and keeps your syncs on the fixes released since.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					esc_html( ERP7SYNC_VERSION ),
					esc_html( $update['version'] )
				);
				?>
			</p>
			<a href="<?php echo esc_url( $update_url ); ?>" class="button button-primary erp7sync-upgrade-modal__cta erp7sync-update-modal__cta">
				<?php esc_html_e( 'Update now', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
			</a>
		</div>
	</div>
	<?php
}
add_action( 'admin_footer', 'erp7sync_render_update_modal' );

function erp7sync_render_upgrade_modal() {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only page/tab check.
	$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';
	$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
	// phpcs:enable
	if ( 'wc-odoo-settings' !== $page || ! in_array( $tab, array( 'products', 'orders', 'customers' ), true ) ) {
		return;
	}

	$snooze_until = (int) get_user_meta( get_current_user_id(), 'erp7sync_upgrade_modal_snooze', true );
	if ( $snooze_until > time() ) {
		return;
	}

	// A started-but-unpaid checkout takes priority: the "complete payment"
	// outcome modal renders instead — never both at once.
	if ( function_exists( 'erp7sync_get_pending_checkout_url' ) && '' !== erp7sync_get_pending_checkout_url() ) {
		return;
	}

	// The service's own verdict wins (same rule as the usage banner); local
	// subscription state is only the fallback when the service is unreachable.
	$usage = function_exists( 'erp7sync_get_usage_cached' ) ? erp7sync_get_usage_cached() : null;
	if ( is_array( $usage ) ) {
		if ( ! empty( $usage['unlimited'] ) ) {
			return;
		}
	} elseif ( function_exists( 'erp7sync_has_active_subscription' ) && erp7sync_has_active_subscription() ) {
		return;
	}

	// Usage-aware headline: urgency once any bucket is ≥70% consumed.
	$headline = __( 'Enjoy unlimited monthly sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
	$bucket_names = array(
		'orders'    => __( 'order', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'products'  => __( 'product', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'customers' => __( 'customer', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
	);
	if ( is_array( $usage ) && ! empty( $usage['buckets'] ) ) {
		$top_ratio = 0;
		$top_bucket = '';
		foreach ( $bucket_names as $bucket => $noun ) {
			if ( ! isset( $usage['buckets'][ $bucket ]['used'], $usage['buckets'][ $bucket ]['limit'] ) ) {
				continue;
			}
			$limit = max( 1, (int) $usage['buckets'][ $bucket ]['limit'] );
			$ratio = ( (int) $usage['buckets'][ $bucket ]['used'] ) / $limit;
			if ( $ratio > $top_ratio ) {
				$top_ratio  = $ratio;
				$top_bucket = $bucket;
			}
		}
		if ( $top_ratio >= 0.7 && '' !== $top_bucket ) {
			$headline = sprintf(
				/* translators: 1: used count, 2: monthly limit, 3: sync type (order/product/customer) */
				__( 'You’ve used %1$d of %2$d free %3$s syncs this month', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				(int) $usage['buckets'][ $top_bucket ]['used'],
				(int) $usage['buckets'][ $top_bucket ]['limit'],
				$bucket_names[ $top_bucket ]
			);
		}
	}

	$resets = '';
	if ( is_array( $usage ) && ! empty( $usage['resets_at'] ) ) {
		$resets_ts = strtotime( (string) $usage['resets_at'] );
		if ( $resets_ts ) {
			$resets = date_i18n( get_option( 'date_format' ), $resets_ts );
		}
	}

	$features_url = admin_url( 'admin.php?page=wc-odoo-settings&tab=features' );
	$app_icon     = ERP7SYNC_PLUGIN_URL . 'assets/images/shopify-app-icon.png';
	?>
	<div id="erp7sync-upgrade-modal-overlay" class="erp7sync-upgrade-modal-overlay" aria-hidden="true">
		<div class="erp7sync-upgrade-modal" role="dialog" aria-modal="true" aria-labelledby="erp7sync-upgrade-modal-title" tabindex="-1">
			<button type="button" class="erp7sync-upgrade-modal__close" aria-label="<?php esc_attr_e( 'Close', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>">&times;</button>
			<h2 id="erp7sync-upgrade-modal-title" class="erp7sync-upgrade-modal__headline"><?php echo esc_html( $headline ); ?></h2>
			<p class="erp7sync-upgrade-modal__sub">
				<?php
				$erp7sync_um_allowance = erp7sync_free_plan_allowance();
				if ( is_array( $erp7sync_um_allowance ) ) {
					printf(
						/* translators: %s: the free monthly allowance, e.g. "10 orders, 10 products and 10 customers" */
						esc_html__( 'The free plan includes %s synced per month. Upgrade to Pro for unlimited sync of everything, plus inventory & price sync and priority support.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						esc_html( erp7sync_free_plan_allowance_phrase( $erp7sync_um_allowance ) )
					);
				} else {
					esc_html_e( 'The free plan includes a monthly allowance of orders, products and customers. Upgrade to Pro for unlimited sync of everything, plus inventory & price sync and priority support.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				}
				?>
				<?php if ( $resets ) : ?>
					<?php
					/* translators: %s: date the free counters reset */
					echo esc_html( sprintf( __( 'Free counters reset on %s.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $resets ) );
					?>
				<?php endif; ?>
			</p>
			<a href="<?php echo esc_url( erp7sync_upgrade_cta_href( $features_url ) ); ?>" class="button button-primary erp7sync-upgrade-modal__cta"><?php echo esc_html( erp7sync_upgrade_cta_label( __( 'Upgrade to Pro — unlimited sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) ); ?></a>
			<button type="button" class="erp7sync-upgrade-modal__later">
				<?php esc_html_e( 'Maybe later', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
				<span class="erp7sync-upgrade-modal__tooltip" role="tooltip"><?php esc_html_e( 'Hides this reminder for 7 days', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
			</button>
			<div class="erp7sync-upgrade-modal__footer">
				<span class="erp7sync-upgrade-modal__trust">
					<span class="dashicons dashicons-lock" aria-hidden="true"></span>
					<?php esc_html_e( 'Secure checkout by Stripe', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
				</span>
				<?php $erp7sync_proof = erp7sync_social_proof(); ?>
				<?php if ( ! empty( $erp7sync_proof['enabled'] ) ) : ?>
				<span class="erp7sync-upgrade-modal__proof">
					<img src="<?php echo esc_url( $app_icon ); ?>" alt="" width="24" height="24" />
					<span class="erp7sync-upgrade-modal__stars" aria-hidden="true"><?php echo esc_html( erp7sync_social_proof_stars( $erp7sync_proof['rating'] ) ); ?></span>
					<?php
					printf(
						/* translators: 1: star rating; 2: store name */
						esc_html__( '%1$s on %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						esc_html( number_format_i18n( $erp7sync_proof['rating'], 1 ) ),
						esc_html( $erp7sync_proof['badge'] )
					);
					?>
				</span>
				<?php endif; ?>
			</div>
		</div>
	</div>
	<?php
}
add_action( 'admin_footer', 'erp7sync_render_upgrade_modal' );

/**
 * Limit-reached modal (hidden). Rendered on every plugin settings page for
 * free stores; admin.js shows it when the admin clicks an import/export
 * action whose free bucket is already exhausted — intercepting the doomed
 * request with a clear explanation instead of a failed sync.
 */
function erp7sync_render_limit_modal() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page check.
	$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';
	if ( 'wc-odoo-settings' !== $page ) {
		return;
	}
	$usage = function_exists( 'erp7sync_get_usage_cached' ) ? erp7sync_get_usage_cached() : null;
	if ( ! is_array( $usage ) || ! empty( $usage['unlimited'] ) ) {
		return; // Unlimited or unknown: JS fails open, no modal needed.
	}

	$features_url = admin_url( 'admin.php?page=wc-odoo-settings&tab=features' );
	$resets       = '';
	if ( ! empty( $usage['resets_at'] ) ) {
		$resets_ts = strtotime( (string) $usage['resets_at'] );
		if ( $resets_ts ) {
			$resets = date_i18n( get_option( 'date_format' ), $resets_ts );
		}
	}
	?>
	<div id="erp7sync-limit-modal-overlay" class="erp7sync-upgrade-modal-overlay" aria-hidden="true">
		<div class="erp7sync-upgrade-modal erp7sync-upgrade-modal--limit" role="dialog" aria-modal="true" aria-labelledby="erp7sync-limit-modal-title" tabindex="-1">
			<button type="button" class="erp7sync-upgrade-modal__close" aria-label="<?php esc_attr_e( 'Close', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>">&times;</button>
			<span class="erp7sync-limit-modal__icon dashicons dashicons-warning" aria-hidden="true"></span>
			<h2 id="erp7sync-limit-modal-title" class="erp7sync-upgrade-modal__headline" data-template="<?php esc_attr_e( 'Monthly free limit reached for %s syncs', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>"><?php esc_html_e( 'Monthly free limit reached', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h2>
			<p class="erp7sync-upgrade-modal__sub">
				<?php esc_html_e( 'You’ve used this month’s free syncs of this type. Upgrade to Pro for unlimited sync of orders, products and customers — or wait for the monthly reset.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
				<?php if ( $resets ) : ?>
					<?php
					/* translators: %s: date the free counters reset */
					echo esc_html( sprintf( __( 'Free counters reset on %s.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $resets ) );
					?>
				<?php endif; ?>
			</p>
			<a href="<?php echo esc_url( erp7sync_upgrade_cta_href( $features_url ) ); ?>" class="button button-primary erp7sync-upgrade-modal__cta"><?php echo esc_html( erp7sync_upgrade_cta_label( __( 'Upgrade to Pro — unlimited sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) ); ?></a>
			<button type="button" class="erp7sync-upgrade-modal__later"><?php esc_html_e( 'Not now', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></button>
			<div class="erp7sync-upgrade-modal__footer">
				<span class="erp7sync-upgrade-modal__trust">
					<span class="dashicons dashicons-lock" aria-hidden="true"></span>
					<?php esc_html_e( 'Secure checkout by Stripe', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
				</span>
				<?php $erp7sync_proof = erp7sync_social_proof(); ?>
				<?php if ( ! empty( $erp7sync_proof['enabled'] ) ) : ?>
				<span class="erp7sync-upgrade-modal__proof">
					<img src="<?php echo esc_url( ERP7SYNC_PLUGIN_URL . 'assets/images/shopify-app-icon.png' ); ?>" alt="" width="24" height="24" />
					<span class="erp7sync-upgrade-modal__stars" aria-hidden="true"><?php echo esc_html( erp7sync_social_proof_stars( $erp7sync_proof['rating'] ) ); ?></span>
					<?php
					printf(
						/* translators: 1: star rating; 2: store name */
						esc_html__( '%1$s on %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						esc_html( number_format_i18n( $erp7sync_proof['rating'], 1 ) ),
						esc_html( $erp7sync_proof['badge'] )
					);
					?>
				</span>
				<?php endif; ?>
			</div>
		</div>
	</div>
	<?php
}
add_action( 'admin_footer', 'erp7sync_render_limit_modal' );

/**
 * Quota context note for sync progress panels (free stores only).
 * Batches larger than the remaining free allowance will partially fail —
 * this tells the admin up front instead of letting the numbers confuse them.
 *
 * @param string $bucket orders|products|customers.
 */
function erp7sync_render_quota_progress_note( $bucket ) {
	$usage = function_exists( 'erp7sync_get_usage_cached' ) ? erp7sync_get_usage_cached() : null;
	if ( ! is_array( $usage ) || ! empty( $usage['unlimited'] ) ) {
		return;
	}
	if ( ! isset( $usage['buckets'][ $bucket ]['remaining'], $usage['buckets'][ $bucket ]['limit'] ) ) {
		return;
	}
	$remaining = (int) $usage['buckets'][ $bucket ]['remaining'];
	$limit     = (int) $usage['buckets'][ $bucket ]['limit'];
	$nouns     = array(
		'orders'    => __( 'order', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'products'  => __( 'product', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'customers' => __( 'customer', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
	);
	$noun = isset( $nouns[ $bucket ] ) ? $nouns[ $bucket ] : $nouns['orders'];
	$features_url = admin_url( 'admin.php?page=wc-odoo-settings&tab=features' );
	?>
	<div class="erp7sync-quota-note<?php echo 0 === $remaining ? ' erp7sync-quota-note--exhausted' : ''; ?>">
		<span class="dashicons <?php echo 0 === $remaining ? 'dashicons-warning' : 'dashicons-info-outline'; ?>" aria-hidden="true"></span>
		<span>
			<?php
			if ( 0 === $remaining ) {
				printf(
					/* translators: 1: monthly limit, 2: sync type noun */
					esc_html__( 'Free plan: you have used all %1$d free %2$s syncs for this month — further items will fail until the monthly reset.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					$limit,
					esc_html( $noun )
				);
			} else {
				printf(
					/* translators: 1: remaining count, 2: monthly limit, 3: sync type noun */
					esc_html__( 'Free plan: %1$d of %2$d free %3$s syncs left this month — items beyond that will fail until the monthly reset.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					$remaining,
					$limit,
					esc_html( $noun )
				);
			}
			?>
			<a href="<?php echo esc_url( $features_url ); ?>"><?php esc_html_e( 'Upgrade for unlimited sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></a>
		</span>
	</div>
	<?php
}

/**
 * Remaining free-quota for a bucket, or null when no cap applies
 * (a paid/unlimited plan).
 *
 * When the service cannot be asked, the last answer it gave is used. Failing
 * open on an unanswered question was how a free store queued its whole
 * catalogue: one GET /usage answered 401 while a token was being refreshed,
 * the cap was skipped, and 18,988 products went into the queue under a banner
 * still reading "Products 0/10". A store whose plan has never been read at all
 * is treated as free — the free allowance is small and one more run finishes
 * the job, while the alternative is an unbounded import nobody asked for.
 *
 * @param string $bucket orders|products|customers.
 * @return int|null
 */
function erp7sync_get_quota_remaining( $bucket ) {
	// The one usage read here that is NOT cached. Every other caller in this
	// file is decoration; this one decides how many records a run may touch,
	// and it is reached from cron and from the plugin's own settings screens,
	// where a blocking call is affordable and a stale cap is not.
	$usage = function_exists( 'erp7sync_get_usage' ) ? erp7sync_get_usage() : null;

	if ( ! is_array( $usage ) ) {
		// Unanswered, not unlimited. Fall back to the last answer the service
		// gave: a paid store stays uncapped, a free one stays capped.
		$last = get_option( 'erp7sync_usage_summary_last', null );
		$usage = is_array( $last ) ? $last : null;
	}

	if ( ! is_array( $usage ) ) {
		// Never answered. Assume the plan every store starts on.
		$erp7sync_free_default = (int) apply_filters( 'erp7sync_unknown_plan_quota', 10, $bucket );
		return max( 0, $erp7sync_free_default );
	}

	if ( ! empty( $usage['unlimited'] ) ) {
		return null;
	}
	if ( ! isset( $usage['buckets'][ $bucket ]['remaining'] ) ) {
		return null;
	}
	return max( 0, (int) $usage['buckets'][ $bucket ]['remaining'] );
}

/**
 * Clear every trace of the previous realtime run before starting a new one.
 *
 * The progress panel reads a family of shared options. Starting a run reset some
 * of them but not all, so a new run inherited the last one's completion time,
 * failure count, summary and — worst — its stop flag, which cancels the new run
 * the instant it starts. The visible symptom was a full progress bar and the
 * previous run's log lines on a run that had not sent anything yet.
 *
 * @param string $type       Realtime run type: export | products | inventory | media | customers.
 * @param string $started_at Optional run start, 'Y-m-d H:i:s' in site time. Pass the
 *                           moment BEFORE the first row was queued when the caller
 *                           enqueues first and resets afterwards. Progress is scoped
 *                           to rows with created_at >= this stamp, so a stamp taken
 *                           after enqueueing silently drops every row queued in the
 *                           preceding second(s): a 1,029-row import stamped one second
 *                           late counted 111 rows, none of them finished, and the bar
 *                           sat at 0% for the whole run.
 * @return void
 */
function erp7sync_reset_realtime_run( $type = '', $started_at = '' ) {
	$started_at = is_string( $started_at ) && '' !== $started_at ? $started_at : current_time( 'mysql' );
	update_option( 'erp7sync_realtime_sync_started_at', $started_at, false );
	update_option( 'erp7sync_realtime_sync_logs', array(), false );
	update_option( 'erp7sync_realtime_sync_processed', 0, false );
	update_option( 'erp7sync_realtime_sync_failed', 0, false );
	update_option( 'erp7sync_realtime_sync_skipped', 0, false );
	// What a stock and price run did with each product; its summary is built from these.
	update_option( 'erp7sync_realtime_sync_updated', 0, false );
	update_option( 'erp7sync_realtime_sync_unchanged', 0, false );
	update_option( 'erp7sync_realtime_sync_left_out', array(), false );
	update_option( 'erp7sync_realtime_sync_not_read', array(), false );
	update_option( 'erp7sync_realtime_sync_summary', array(), false );

	// Leftovers that actively break the new run rather than just misreport it.
	delete_option( 'erp7sync_realtime_sync_stop' );
	delete_option( 'erp7sync_realtime_sync_completed_at' );

	if ( '' !== $type ) {
		update_option( 'erp7sync_realtime_sync_type', sanitize_key( $type ), false );
	}
}

/**
 * Whether another product-side flow is mid-run, so a scheduled one should wait.
 *
 * Product export, product import and inventory sync all move the same records
 * through the same connector and the same Odoo rate budget. Running two at once
 * does not just halve the throughput: an import can overwrite a product the
 * export has not finished sending, and both compete for the request ceiling, so
 * both finish slower than either would alone.
 *
 * A scheduled run has no deadline — it can simply wait for the next tick. A
 * manual run cannot, so the cron yields to it rather than the other way round.
 *
 * Counts queue rows rather than reading a running flag: the flags are shared
 * options and have proven easy to leave stale.
 *
 * @param string $except Queue type to ignore, so a flow never blocks itself.
 * @return string Queue type that is busy, or '' when the coast is clear.
 */
/**
 * Whether the other order flow is mid-run, so this one should wait.
 *
 * Export and import move the same orders through the same connector and the
 * same Odoo request budget. Running both at once does not halve the time: each
 * one's calls make the other's wait, and Odoo starts answering "Too Many
 * Requests" to both. Worse, they can work against each other — an import
 * creating an order the export is mid-way through sending.
 *
 * Seen live: an export with 275 orders left was joined by a scheduled import of
 * 8,730, and the widget showed "2 syncs in progress" with neither moving.
 *
 * @param string $except Queue type to ignore, so a flow never blocks itself.
 * @return string Queue type that is busy, or '' when the way is clear.
 */
function erp7sync_order_flow_busy( $except = '' ) {
	if ( ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
		return '';
	}
	$types = array(
		ERP7Sync_Api_Queue::TYPE_ORDER_EXPORT,
		ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT,
	);
	$queue = new ERP7Sync_Api_Queue();
	foreach ( $types as $type ) {
		if ( $type === $except ) {
			continue;
		}
		// Work that is moving, not rows a stopped run abandoned mid-pass: three
		// of those had each side telling the shop owner the other was running.
		$busy = method_exists( $queue, 'count_live_work' )
			? (int) $queue->count_live_work( $type )
			: erp7sync_queue_outstanding( $type );
		if ( $busy > 0 ) {
			return $type;
		}
	}

	// A run that has queued nothing yet still counts as in progress.
	if ( ERP7Sync_Api_Queue::TYPE_ORDER_EXPORT !== $except && erp7sync_order_export_running() ) {
		return ERP7Sync_Api_Queue::TYPE_ORDER_EXPORT;
	}
	if ( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT !== $except && get_option( 'erp7sync_order_import_running', false ) ) {
		return ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT;
	}

	return '';
}

/**
 * Whether another product-side flow is mid-run, so a scheduled one should wait.
 */
function erp7sync_product_flow_busy( $except = '' ) {
	if ( ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
		return '';
	}
	$types = array(
		ERP7Sync_Api_Queue::TYPE_PRODUCT_EXPORT,
		ERP7Sync_Api_Queue::TYPE_PRODUCT_EXPORT_EXTRAS,
		ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT,
		ERP7Sync_Api_Queue::TYPE_INVENTORY_SYNC,
	);
	foreach ( $types as $type ) {
		if ( $type === $except ) {
			continue;
		}
		// Work that is moving, not rows that exist. This counted outstanding rows,
		// so one row that never finished blocked every scheduled product-side run
		// from then on: a store's log filled with "erp7sync_sync_products skipped:
		// inventory_sync is still running" every hour for five days, next to the
		// inventory sync refusing for the same reason. The order side already
		// reads its queues this way (erp7sync_order_flow_busy).
		if ( erp7sync_queue_work_in_progress( $type ) ) {
			return $type;
		}
	}

	// A manual run that has queued nothing yet still counts as in progress.
	if ( get_option( 'erp7sync_realtime_sync_running', false ) ) {
		$realtime = function_exists( 'erp7sync_realtime_queue_type' ) ? erp7sync_realtime_queue_type() : '';
		if ( $realtime && $realtime !== $except ) {
			return $realtime;
		}
	}

	return '';
}

/**
 * Hash the *content* of an export payload, ignoring Odoo identity fields.
 *
 * The payload carries the Odoo ids a product maps to, and those ids arrive from
 * Odoo *after* the first successful export — the webhook writes them back. So a
 * hash taken over the whole payload changes the moment the export succeeds, and
 * the very next run sees every product as modified even though nothing about it
 * changed. Every product got one free re-export, and a first-time sync of a
 * catalogue cost two full passes instead of one.
 *
 * The ids say where the record lives in Odoo, not what we are telling Odoo about
 * it, so they are excluded here. They are still sent — only the comparison
 * ignores them.
 *
 * @param array $prepared Payload from prepare_product_data().
 * @return string md5 of the content-only payload.
 */
function erp7sync_export_payload_hash( array $prepared ) {
	unset( $prepared['odoo_template_id'], $prepared['odoo_variant_id'] );

	// Price and stock are left out of the payload when they have not changed
	// since they were last sent, so the same product is shaped differently on
	// the run after a price or stock went out — and was sent again for it
	// (QA retest #4). Hash what they are, not whether they were sent.
	$current = isset( $prepared['woo_id'] ) && function_exists( 'erp7sync_export_current_values' )
		? erp7sync_export_current_values( (int) $prepared['woo_id'] )
		: null;
	if ( is_array( $current ) ) {
		unset( $prepared['price'], $prepared['sale_price'], $prepared['stock_quantity'], $prepared['manage_stock'] );
		$prepared['current_values'] = $current;
	}

	if ( isset( $prepared['variations'] ) && is_array( $prepared['variations'] ) ) {
		foreach ( $prepared['variations'] as $i => $variation ) {
			if ( is_array( $variation ) ) {
				unset( $variation['odoo_variation_id'] );
				$prepared['variations'][ $i ] = $variation;
			}
		}
	}

	$encoded = wp_json_encode( $prepared );
	return false === $encoded ? '' : md5( $encoded );
}

/**
 * The price and stock a product holds now, as the export would send them.
 *
 * Recorded by prepare_product_data() whether or not they made it into the
 * payload, and read back by erp7sync_export_payload_hash().
 *
 * @param int        $product_id WooCommerce product id.
 * @param array|null $values     Values to record; null to read.
 * @return array|null The recorded values, or null when none were recorded.
 */
function erp7sync_export_current_values( $product_id, $values = null ) {
	static $by_product = array();
	$product_id = (int) $product_id;
	if ( null !== $values ) {
		$by_product[ $product_id ] = (array) $values;
	}
	return isset( $by_product[ $product_id ] ) ? $by_product[ $product_id ] : null;
}

/**
 * Queue post-export category + featured-image work after a product has an Odoo template id.
 *
 * Independent of `_erp7sync_export_hash`: skip-unchanged product bodies still
 * enqueue extras so a re-run backfills images/categories the old exporter skipped.
 *
 * @param int  $product_id           WooCommerce product ID.
 * @param int  $template_id          Odoo product.template ID.
 * @param bool $template_was_created Whether Odoo just created this template.
 * @return int|false Queue row ID or false.
 */
function erp7sync_queue_product_export_extras( $product_id, $template_id, $template_was_created = false ) {
	$product_id  = absint( $product_id );
	$template_id = absint( $template_id );
	if ( ! $product_id || ! $template_id || ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
		return false;
	}

	$api_queue = new ERP7Sync_Api_Queue();
	$row_id    = $api_queue->enqueue(
		ERP7Sync_Api_Queue::TYPE_PRODUCT_EXPORT_EXTRAS,
		array(
			'product_id'           => $product_id,
			'template_id'          => $template_id,
			'template_was_created' => $template_was_created ? 1 : 0,
		)
	);

	if ( $row_id && ! wp_next_scheduled( 'erp7sync_process_api_queue_all' ) ) {
		wp_schedule_single_event( time() + 5, 'erp7sync_process_api_queue_all' );
	}

	return $row_id;
}

/**
 * Whether exports send the product gallery, not only the featured image.
 *
 * Off until a store turns it on: the first run after that uploads every gallery
 * once, and Odoo needs the eCommerce (Website Sale) module to hold them.
 *
 * @return bool
 */
function erp7sync_gallery_export_enabled() {
	return 'yes' === erp7sync_get_setting( 'product_export_images', 'yes' )
		&& 'yes' === erp7sync_get_setting( 'product_export_gallery', 'no' );
}

/**
 * Ask Odoo about its eCommerce module again, if it was missing last time.
 *
 * The answer is remembered so that a run does not ask for every product. Someone
 * who has just installed the module and presses Import, Export or Test Connection
 * should not have to wait for that to expire. A module that was found stays found.
 *
 * @return void
 */
function erp7sync_recheck_missing_ecommerce_module() {
	$found = get_transient( 'erp7sync_odoo_ecommerce_fields' );
	if ( is_array( $found ) && '' === (string) ( $found['gallery'] ?? '' ) ) {
		delete_transient( 'erp7sync_odoo_ecommerce_fields' );
		delete_transient( 'erp7sync_gallery_export_no_module' );
	}
}

/**
 * Whether either half of the Odoo eCommerce import is switched on.
 *
 * Both halves need the Odoo eCommerce (Website Sale) module, so they are opt-in
 * and default to off.
 *
 * @return bool
 */
function erp7sync_ecommerce_import_enabled() {
	$settings = get_option( 'erp7sync_integration_settings', array() );
	$settings = is_array( $settings ) ? $settings : array();

	$description = ( isset( $settings['product_import_ecommerce_description'] ) ? $settings['product_import_ecommerce_description'] : 'no' ) === 'yes';
	$gallery     = ( isset( $settings['product_import_ecommerce_gallery'] ) ? $settings['product_import_ecommerce_gallery'] : 'no' ) === 'yes';

	return $description || $gallery;
}

/**
 * Whether product images travel inside the bulk import callback.
 *
 * Off by default: an image-laden callback is several megabytes and is turned
 * away by nginx's default client_max_body_size or a low post_max_size before
 * WordPress sees it. The import extras step fetches the image instead.
 *
 * @return bool
 */
function erp7sync_import_images_inline() {
	/**
	 * Filters whether images ride inside the bulk import callback.
	 *
	 * @param bool $inline Default false.
	 */
	return (bool) apply_filters( 'erp7sync_import_images_inline', false );
}

/**
 * Whether the main product image is imported by the import extras step.
 *
 * @return bool
 */
function erp7sync_deferred_image_import_enabled() {
	$settings = get_option( 'erp7sync_integration_settings', array() );
	$settings = is_array( $settings ) ? $settings : array();
	$images   = ( isset( $settings['product_import_include_images'] ) ? $settings['product_import_include_images'] : 'yes' ) === 'yes';
	return $images && ! erp7sync_import_images_inline();
}

/**
 * Whether a Media-tab "Import Images" run is in flight.
 *
 * Featured-image extras normally skip an existing thumbnail when "Update
 * existing products" is off. This run is images on purpose, so that skip
 * (and the extras flow-enabled gate) must not apply.
 *
 * @return bool
 */
function erp7sync_image_import_run() {
	return (bool) get_option( 'erp7sync_image_import_run', false );
}

/**
 * The products a stock and price run reads from Odoo.
 *
 * Shared by the hourly run (ERP7Sync_Pro_Cron::sync_inventory_and_price) and
 * the "Import Inventories/Prices" button (ERP7Sync_Pro_Settings), which had a
 * copy of this query each. Both asked for published products only — and the
 * product import deliberately holds a NEW product back as a draft when Odoo has
 * no price for it yet, precisely so that this run can price it and publish it.
 * So the run could not see the products it exists to rescue: a store whose
 * catalogue arrived without prices was left with every simple product in draft
 * for good, and pressing the button by hand did not help either, because it
 * asked the same question. One test import left fifteen products there.
 *
 * A held product is recognised by the marker the import leaves on it, not by
 * being a draft: a draft the shop made itself is still left out of the run, as
 * it always has been.
 *
 * get_posts(), not wc_get_products(): WC_Product_Query silently drops a raw
 * meta_query, so this returned EVERY published product rather than only the
 * synced ones — inventory runs then worked through products that had never
 * been synced to Odoo at all.
 *
 * @return int[] Product ids, published ones first.
 */
function erp7sync_inventory_sync_product_ids() {
	$erp7sync_live = get_posts(
		array(
			'post_type'      => 'product',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Selects the synced set; this is the filter.
				array(
					'key'     => '_odoo_synced',
					'value'   => 'yes',
					'compare' => '=',
				),
			),
		)
	);

	$erp7sync_held = get_posts(
		array(
			'post_type'      => 'product',
			'post_status'    => 'draft',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Selects the held set; this is the filter.
				'relation' => 'AND',
				array(
					'key'     => '_odoo_synced',
					'value'   => 'yes',
					'compare' => '=',
				),
				array(
					'key'     => '_erp7sync_awaiting_price',
					'value'   => 'yes',
					'compare' => '=',
				),
			),
		)
	);

	$erp7sync_ids = array_merge( array_map( 'absint', (array) $erp7sync_live ), array_map( 'absint', (array) $erp7sync_held ) );

	return array_values( array_unique( array_filter( $erp7sync_ids ) ) );
}

/**
 * Publish a product the import held back for want of a price, if it now has one.
 *
 * The import creates a new product as a draft when it has no price, and marks
 * it with `_erp7sync_awaiting_price`. Every run that writes prices from Odoo
 * calls this after setting the regular price, so the product goes live
 * whichever run brings the price: the "Import Inventories/Prices" button and
 * Odoo's callbacks, and the scheduled stock and price run. That last one used
 * to write the price and stop, so a store's held products stayed drafts.
 *
 * Only products carrying the marker: a draft the shop made itself is left
 * alone. The regular price, not get_price(): WooCommerce only derives the
 * active price when the product is saved, so right after set_regular_price()
 * get_price() still answers ''. Above zero, not merely set: Odoo answers 0.00
 * for a product nobody has priced, and publishing on that put a free product
 * on sale. The caller saves the product.
 *
 * @param WC_Product $product Product whose price was just written.
 * @return bool Whether it was published.
 */
function erp7sync_publish_held_draft( $product ) {
	if ( ! $product instanceof WC_Product || 'draft' !== $product->get_status() || 'yes' !== (string) $product->get_meta( '_erp7sync_awaiting_price' ) ) {
		return false;
	}
	$erp7sync_now = $product->get_regular_price( 'edit' );
	if ( '' === $erp7sync_now || null === $erp7sync_now || (float) $erp7sync_now <= 0 ) {
		return false;
	}
	$product->set_status( 'publish' );
	$product->delete_meta_data( '_erp7sync_awaiting_price' );
	if ( class_exists( 'ERP7Sync_Logger' ) ) {
		$erp7sync_log = new ERP7Sync_Logger();
		$erp7sync_log->info(
			sprintf(
				'Product %1$d published: it now has a price (%2$s) from Odoo.',
				$product->get_id(),
				$erp7sync_now
			),
			'inventory'
		);
	}
	return true;
}

/**
 * Hide a product priced 0 from the shop and search, and show it again once it has a price.
 *
 * Odoo answers 0.00 for a product nobody priced, and the scheduled price sync
 * copies it, so a published product went on sale for nothing. With "Hide
 * Products Priced 0" on, such a product's catalog visibility is set to hidden
 * until it has a price. Off until the store turns it on: a store that sells
 * products at 0 on purpose, or keeps its prices in WooCommerce while Odoo has
 * 0, would otherwise find them gone from the shop after an update. While it is
 * off this only ever undoes what it hid before.
 *
 * Priced 0 means Odoo's price is 0, or the WooCommerce price is. Odoo's
 * counts even where the shop's is kept: Import Products never writes the
 * price, and Import Inventories/Prices keeps the shop's on a 0 from Odoo, so
 * judging by the shop's price alone left a product Odoo had at 0 on sale after
 * either, and nothing said why. Callers pass Odoo's price only where it is the
 * shop's price (see erp7sync_odoo_price_is_shop_price()).
 *
 * The visibility the product had is kept in `_erp7sync_zero_price_hidden` and
 * put back, so a product shown in search only goes back to search only. A
 * product the shop hid itself carries no marker and is never shown by this.
 * Simple products only: a variable product's visibility belongs to the parent,
 * and the sync never writes 0 to a variation. The caller saves the product.
 *
 * @param WC_Product $product    Product the sync or import just handled.
 * @param mixed      $odoo_price Odoo's price for it, or null when not known.
 * @param string     $context    Log context.
 * @return string 'hidden' or 'shown' when the visibility changed, else ''.
 */
function erp7sync_zero_price_visibility( $product, $odoo_price = null, $context = 'inventory' ) {
	if ( ! $product instanceof WC_Product || ! $product->is_type( 'simple' ) ) {
		return '';
	}
	$erp7sync_price   = (string) $product->get_regular_price( 'edit' );
	$erp7sync_is_zero = ( '' !== $erp7sync_price && (float) $erp7sync_price <= 0 )
		|| ( is_numeric( $odoo_price ) && (float) $odoo_price <= 0 );
	$erp7sync_was     = (string) $product->get_meta( '_erp7sync_zero_price_hidden' );
	$erp7sync_now     = $product->get_catalog_visibility( 'edit' );

	if ( $erp7sync_is_zero && 'yes' === erp7sync_get_setting( 'product_import_hide_zero_price', 'no' ) ) {
		if ( 'hidden' === $erp7sync_now ) {
			return '';
		}
		$product->update_meta_data( '_erp7sync_zero_price_hidden', $erp7sync_now );
		$product->set_catalog_visibility( 'hidden' );
		if ( class_exists( 'ERP7Sync_Logger' ) ) {
			$erp7sync_log = new ERP7Sync_Logger();
			$erp7sync_log->warning(
				sprintf(
					erp7sync_log_text( 'Product %1$d hidden from the shop and search: its price is 0. It shows again once it has a price.' ),
					$product->get_id()
				),
				$context
			);
		}
		return 'hidden';
	}

	if ( '' === $erp7sync_was ) {
		return '';
	}
	$product->delete_meta_data( '_erp7sync_zero_price_hidden' );
	// Shown again only if it is still hidden: a visibility the shop chose in
	// the meantime is theirs.
	if ( 'hidden' !== $erp7sync_now ) {
		return '';
	}
	$product->set_catalog_visibility( in_array( $erp7sync_was, array( 'visible', 'catalog', 'search' ), true ) ? $erp7sync_was : 'visible' );
	if ( class_exists( 'ERP7Sync_Logger' ) ) {
		$erp7sync_log = new ERP7Sync_Logger();
		$erp7sync_log->info(
			sprintf(
				erp7sync_log_text( 'Product %1$d shown in the shop and search again.' ),
				$product->get_id()
			),
			$context
		);
	}
	return 'shown';
}

/**
 * Whether a product's own Odoo price is what the shop charges for it.
 *
 * Only when the store takes its prices from Odoo ("Update prices" on) and from
 * the products' sales prices rather than a pricelist. A store that keeps its
 * prices in WooCommerce often leaves them at 0 in Odoo, and a pricelist store's
 * price is the pricelist's: in either, an Odoo price of 0 says nothing about
 * the shop's price, and Import Products hid products that were on sale at a
 * real price.
 *
 * @return bool
 */
function erp7sync_odoo_price_is_shop_price() {
	return 'yes' === erp7sync_get_setting( 'product_import_update_price', 'no' )
		&& ! erp7sync_odoo_pricelist_chosen();
}

/**
 * Whether the store has chosen an Odoo pricelist to price from.
 *
 * The same rule as the product import: nothing chosen, "Default", or id 1
 * (Odoo's own default pricelist) all mean the products' sales prices.
 *
 * @return bool
 */
function erp7sync_odoo_pricelist_chosen() {
	$erp7sync_settings = get_option( 'erp7sync_integration_settings', array() );
	$erp7sync_selected = is_array( $erp7sync_settings ) && isset( $erp7sync_settings['price_list'] ) ? $erp7sync_settings['price_list'] : '';
	return ! ( empty( $erp7sync_selected )
		|| 'default' === strtolower( trim( (string) $erp7sync_selected ) )
		|| 1 === absint( $erp7sync_selected ) );
}

/**
 * A variant's own sales price from Odoo, for the runs that write prices.
 *
 * On product.product, list_price is the template's price, so every variant
 * reports the same number. lst_price is list_price plus the variant's
 * price_extra: the price Odoo shows for that variant. The import picks
 * lst_price when no pricelist is chosen; the scheduled stock and price run
 * took list_price, so a store had every variation of a product put at the
 * template's price by the next hourly run.
 *
 * 0 when a pricelist is chosen, whose rules are left as they were, or when
 * Odoo sent no lst_price. The caller then falls back as it always did.
 *
 * @param array $variant_data One variant from the Odoo payload.
 * @return float
 */
function erp7sync_odoo_variant_sales_price( array $variant_data ) {
	if ( ! isset( $variant_data['lst_price'] ) || erp7sync_odoo_pricelist_chosen() ) {
		return 0.0;
	}
	$erp7sync_price = (float) $variant_data['lst_price'];
	return $erp7sync_price > 0 ? $erp7sync_price : 0.0;
}

/**
 * WooCommerce products already linked to an Odoo template, for images-only import.
 *
 * @return array<int, array{product_id:int, template_id:int}>
 */
function erp7sync_linked_products_for_image_import( $only_missing = true ) {
	global $wpdb;

	// Only the products that need an image.
	//
	// This queued every linked product, so a 20,000-product catalogue produced
	// 20,000 media jobs on every run — and almost all of them ended in the apply
	// step deciding the image was already current and doing nothing. The work
	// was real: a job row, a dispatcher slot and an Odoo read each.
	//
	// A product that already has a featured image AND a recorded checksum has
	// had its image fetched before, so it is left alone. Pass false to sweep the
	// whole catalogue when an image has changed in Odoo and has to be re-read.
	$erp7sync_skip_done = '';
	if ( $only_missing ) {
		$erp7sync_skip_done = $wpdb->prepare(
			" AND NOT EXISTS (
				SELECT 1 FROM {$wpdb->postmeta} thumb
				WHERE thumb.post_id = pm.post_id AND thumb.meta_key = '_thumbnail_id' AND thumb.meta_value <> ''
			   )
			 AND NOT EXISTS (
				SELECT 1 FROM {$wpdb->postmeta} sum2
				WHERE sum2.post_id = pm.post_id AND sum2.meta_key = %s AND sum2.meta_value <> ''
			   )",
			'_erp7sync_image_checksum'
		);
	}

	// One query for both halves of the answer. This used to ask for the ids and
	// then read _odoo_product_id back one product at a time: on a catalogue of
	// 19,829 products that is 19,829 further queries inside a single admin
	// request, which is long enough to be cut off by a request timeout. The run
	// then died before it queued anything or cleared the console, leaving the
	// previous run's lines on screen under a bar at 0% — and, until the Stop
	// path learned to clear it, a "preparing" marker nothing could shift.
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT pm.post_id AS product_id, pm.meta_value AS template_id
			 FROM {$wpdb->postmeta} pm
			 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
			 WHERE pm.meta_key = %s
			   AND p.post_type = 'product'
			   AND p.post_status IN ( 'publish', 'draft', 'pending', 'private' )",
			'_odoo_product_id'
		) . $erp7sync_skip_done,
		ARRAY_A
	);

	$payloads = array();
	foreach ( (array) $rows as $row ) {
		$product_id  = isset( $row['product_id'] ) ? absint( $row['product_id'] ) : 0;
		$template_id = isset( $row['template_id'] ) ? absint( $row['template_id'] ) : 0;
		if ( $product_id && $template_id > 0 ) {
			$payloads[] = array(
				'product_id'  => $product_id,
				'template_id' => $template_id,
			);
		}
	}

	return $payloads;
}

/**
 * Odoo product.template image fields the import can fetch.
 *
 * Odoo keeps the original as image_1920 and computes the smaller copies from it.
 *
 * @return array<string,string> Field name => label.
 */
function erp7sync_product_import_image_sizes() {
	return array(
		'image_128'  => __( '128 px', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'image_256'  => __( '256 px', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'image_512'  => __( '512 px', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'image_1024' => __( '1024 px', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'image_1920' => __( '1920 px (original)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
	);
}

/**
 * Which Odoo image field the product import should read.
 *
 * @return string One of the keys from erp7sync_product_import_image_sizes().
 */
function erp7sync_product_import_image_field() {
	$field   = (string) erp7sync_get_setting( 'product_import_image_size', 'image_1920' );
	$allowed = array_keys( erp7sync_product_import_image_sizes() );
	return in_array( $field, $allowed, true ) ? $field : 'image_1920';
}

/**
 * Base64 of a template's main image from an Odoo read row.
 *
 * Reads the size the Media tab selected, and falls back to image_1920 when a
 * connector or Odoo reply only sent the original.
 *
 * @param array $row product.template read row.
 * @return string Empty when the row has no image.
 */
function erp7sync_odoo_row_image_base64( $row ) {
	if ( ! is_array( $row ) ) {
		return '';
	}
	$field = erp7sync_product_import_image_field();
	if ( isset( $row[ $field ] ) ) {
		$b64 = erp7sync_odoo_binary_base64( $row[ $field ] );
		if ( '' !== $b64 ) {
			return $b64;
		}
	}
	if ( 'image_1920' !== $field && isset( $row['image_1920'] ) ) {
		return erp7sync_odoo_binary_base64( $row['image_1920'] );
	}
	return '';
}

/**
 * Whether any enabled field mapping rule imports product media.
 *
 * @return bool
 */
function erp7sync_fm_media_import_enabled() {
	return function_exists( 'erp7sync_fm_active_rules' ) && ! empty( erp7sync_fm_active_rules( 'import', null, null, true ) );
}

/**
 * Whether the import says a product's main image has to be downloaded.
 *
 * A connector that supports it gives each imported product image_checksum: the
 * checksum Odoo keeps for its main image, or false when it has none. With that a
 * product whose image is missing, kept, or already imported needs no extras row.
 *
 * @param int        $product_id WooCommerce product ID.
 * @param array|null $odoo_data  The product's data from the import.
 * @return bool|null null when the import carried no checksum (an older connector).
 */
function erp7sync_import_image_fetch_needed( $product_id, $odoo_data ) {
	if ( ! is_array( $odoo_data ) || ! array_key_exists( 'image_checksum', $odoo_data ) ) {
		return null;
	}
	$checksum = is_string( $odoo_data['image_checksum'] ) ? strtolower( trim( $odoo_data['image_checksum'] ) ) : '';
	if ( '' === $checksum ) {
		// Odoo has no image: nothing to fetch, and a WooCommerce image stays.
		return false;
	}
	$product_id = absint( $product_id );
	if ( ! $product_id || ! has_post_thumbnail( $product_id ) ) {
		return true;
	}
	if ( ( 'yes' !== erp7sync_get_setting( 'product_import_update', 'no' ) || ! erp7sync_product_update_field_on( 'images' ) )
		&& ! ( function_exists( 'erp7sync_image_import_run' ) && erp7sync_image_import_run() ) ) {
		return false;
	}
	$wanted_size = function_exists( 'erp7sync_product_import_image_field' ) ? erp7sync_product_import_image_field() : 'image_1920';
	$stored_size = (string) get_post_meta( $product_id, '_erp7sync_image_size', true );
	if ( '' === $stored_size ) {
		$stored_size = 'image_1920';
	}
	if ( $stored_size !== $wanted_size ) {
		return true;
	}
	return ! hash_equals( (string) get_post_meta( $product_id, '_erp7sync_image_checksum', true ), $checksum );
}

/**
 * Queue the Odoo eCommerce description + gallery import for a product.
 *
 * The eCommerce gallery is base64 and can run to several megabytes per product,
 * so it must never ride along inside the product import itself. This defers it
 * to its own queue row, drained after the import queue has emptied.
 *
 * Deliberately independent of `_erp7sync_odoo_write_date`: products the main
 * import skips as unchanged still enqueue, so switching either setting on
 * backfills a catalogue that was already imported.
 *
 * @param int $product_id  WooCommerce product ID.
 * @param int $template_id Odoo product.template ID.
 * @param array|null $odoo_data Optional. The product's import data; its image_checksum can make the row unnecessary.
 * @return int|false Queue row ID, or false when nothing was queued.
 */
function erp7sync_queue_product_import_extras( $product_id, $template_id, $odoo_data = null ) {
	$product_id  = absint( $product_id );
	$template_id = absint( $template_id );
	if ( ! $product_id || ! $template_id || ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
		return false;
	}

	if ( ! erp7sync_ecommerce_import_enabled() && ! erp7sync_deferred_image_import_enabled() && ! erp7sync_fm_media_import_enabled() ) {
		return false;
	}

	// Only the main image is left to fetch, and the import already said whether
	// Odoo has one and which: a missing, kept or already imported image needs no
	// row. Without that information the row is queued as before.
	if ( ! erp7sync_ecommerce_import_enabled() && ! erp7sync_fm_media_import_enabled()
		&& false === erp7sync_import_image_fetch_needed( $product_id, $odoo_data ) ) {
		return false;
	}

	$api_queue = new ERP7Sync_Api_Queue();
	// Read before the insert: the stamp bounds the run's rows, and the counts
	// take created_at >= stamp. Taken afterwards it can land a second late, and
	// the first row of the run then falls outside the run's own window.
	$erp7sync_stamp = current_time( 'mysql' );
	$row_id         = $api_queue->enqueue(
		ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT_EXTRAS,
		array(
			'product_id'  => $product_id,
			'template_id' => $template_id,
		)
	);

	if ( $row_id ) {
		// The first row of a run stamps its start, so the widget's totals count
		// this run's rows and not every extras row the site has ever queued.
		// These rows arrive one product at a time from the import, so there is no
		// single place that opens the run — the flag's own transition is it.
		if ( ! get_option( 'erp7sync_product_import_extras_running' ) ) {
			update_option( 'erp7sync_product_import_extras_started_at', $erp7sync_stamp, false );
		}
		// Lights up the global sync widget. Cleared generically by
		// erp7sync_finalize_completed_syncs() once the queue drains.
		update_option( 'erp7sync_product_import_extras_running', 1, false );
	}

	if ( $row_id && ! wp_next_scheduled( 'erp7sync_process_api_queue_all' ) ) {
		wp_schedule_single_event( time() + 5, 'erp7sync_process_api_queue_all' );
	}

	return $row_id;
}

/**
 * Report what the eCommerce import is doing right now, for the sync widget.
 *
 * One option write per queue row rather than per image: the detail is for a
 * human watching a progress bar, and a per-image write would be real churn on
 * a large catalogue for something nobody could read at that speed.
 *
 * @param string $text Short human-readable activity, or '' to clear.
 * @return void
 */
function erp7sync_set_import_extras_activity( $text ) {
	$text = sanitize_text_field( (string) $text );
	if ( '' === $text ) {
		delete_option( 'erp7sync_product_import_extras_activity' );
		return;
	}
	update_option( 'erp7sync_product_import_extras_activity', $text, false );
}

/**
 * Rename an image file to match the format its bytes actually are.
 *
 * Falls back to the supplied name whenever the format cannot be read, or when
 * WordPress would not accept the detected extension as an upload.
 *
 * @param string $binary   Decoded image bytes.
 * @param string $filename Proposed file name.
 * @return string File name, possibly with a corrected extension.
 */
function erp7sync_retype_image_filename( $binary, $filename ) {
	$signatures = array(
		'jpg'  => "\xFF\xD8\xFF",
		'png'  => "\x89PNG\r\n\x1A\n",
		'gif'  => 'GIF8',
		'bmp'  => 'BM',
	);

	$extension = '';
	foreach ( $signatures as $candidate => $magic ) {
		if ( 0 === strncmp( $binary, $magic, strlen( $magic ) ) ) {
			$extension = $candidate;
			break;
		}
	}

	// RIFF containers name their format at byte 8.
	if ( '' === $extension && 0 === strncmp( $binary, 'RIFF', 4 ) && 'WEBP' === substr( $binary, 8, 4 ) ) {
		$extension = 'webp';
	}

	// ISO base media (AVIF/HEIC) declare their brand at byte 4.
	if ( '' === $extension && 'ftyp' === substr( $binary, 4, 4 ) ) {
		$brand = substr( $binary, 8, 4 );
		if ( 'avif' === $brand ) {
			$extension = 'avif';
		} elseif ( in_array( $brand, array( 'heic', 'heix', 'mif1' ), true ) ) {
			$extension = 'heic';
		}
	}

	if ( '' === $extension ) {
		return $filename;
	}

	$renamed = preg_replace( '/\.[A-Za-z0-9]+$/', '', $filename ) . '.' . $extension;

	// Only adopt it if WordPress will actually take that extension; otherwise
	// the upload fails outright, which is worse than a mislabelled file.
	$checked = wp_check_filetype( $renamed );

	return empty( $checked['type'] ) ? $filename : $renamed;
}

/**
 * Base64 of an Odoo binary field, whatever shape it arrived in.
 *
 * Odoo 19 and earlier read a binary field as a base64 string. Odoo 20 reads it
 * as an object — { content, size, filename } — and still sends false when the
 * field is empty. Image reads go through here so both work.
 *
 * @param mixed $value Binary field value as read from Odoo.
 * @return string Base64, or '' when there is no data.
 */
function erp7sync_odoo_binary_base64( $value ) {
	if ( is_string( $value ) ) {
		return $value;
	}
	if ( is_array( $value ) && isset( $value['content'] ) && is_string( $value['content'] ) ) {
		return $value['content'];
	}
	return '';
}

/**
 * Turn an Odoo base64 image into a WordPress attachment.
 *
 * Extracted from the featured-image import so the eCommerce gallery can reuse
 * exactly the same decode/upload/attach sequence rather than repeating it.
 *
 * @param string $image_b64      Base64 payload straight from Odoo.
 * @param string $filename       Desired file name, including extension.
 * @param int    $parent_post_id Post the attachment is parented to.
 * @param string $title          Attachment title; defaults to the file name.
 * @return int|WP_Error Attachment ID, or WP_Error on failure.
 */
function erp7sync_sideload_base64_image( $image_b64, $filename, $parent_post_id, $title = '' ) {
	$image_b64 = erp7sync_odoo_binary_base64( $image_b64 );
	if ( '' === $image_b64 ) {
		return new WP_Error( 'empty_image', __( 'No image data supplied.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
	}

	$binary = base64_decode( $image_b64, true );
	if ( false === $binary || '' === $binary ) {
		return new WP_Error( 'undecodable_image', __( 'Odoo image data could not be decoded.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
	}

	// Odoo hands back whatever was uploaded to it — very often WebP or PNG, not
	// JPEG. Naming the file from the caller's guess produced a WebP called .jpg
	// served as image/jpeg, which browsers sniff past but CDNs, image
	// optimisers and WordPress's own mime checks do not.
	$filename = erp7sync_retype_image_filename( $binary, $filename );

	if ( ! function_exists( 'wp_upload_bits' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}
	if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
		require_once ABSPATH . 'wp-admin/includes/image.php';
	}

	$upload = wp_upload_bits( $filename, null, $binary );
	if ( ! empty( $upload['error'] ) ) {
		return new WP_Error( 'upload_failed', (string) $upload['error'] );
	}

	$file_path = isset( $upload['file'] ) ? $upload['file'] : '';
	if ( '' === $file_path || ! file_exists( $file_path ) ) {
		return new WP_Error( 'upload_missing', __( 'Uploaded image file could not be found.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
	}

	$filetype   = wp_check_filetype( basename( $file_path ), null );
	$attachment = array(
		'post_mime_type' => ! empty( $filetype['type'] ) ? $filetype['type'] : 'image/jpeg',
		'post_title'     => '' !== (string) $title
			? sanitize_text_field( $title )
			: sanitize_file_name( pathinfo( $file_path, PATHINFO_FILENAME ) ),
		'post_content'   => '',
		'post_status'    => 'inherit',
	);

	$attach_id = wp_insert_attachment( $attachment, $file_path, absint( $parent_post_id ) );
	if ( is_wp_error( $attach_id ) || ! $attach_id ) {
		return is_wp_error( $attach_id )
			? $attach_id
			: new WP_Error( 'attachment_failed', __( 'Could not create the WordPress attachment.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
	}

	// Thumbnail generation is the single most expensive part of importing a
	// product, and it is pure CPU on the store's own server: every registered
	// size is a separate decode-resize-encode. A default WooCommerce install
	// registers nine, and the largest of them (2048x2048, 1536x1536, large)
	// cost far more than the ones a shop actually displays. On a thousand-product
	// import that is the difference between minutes and tens of minutes.
	//
	// So during import we generate the sizes the storefront and admin really
	// use and skip the oversized extras. Nothing is lost permanently: the
	// skipped sizes can be produced later by any regenerate-thumbnails tool,
	// and a site that wants them all can return an empty array from the filter.
	$erp7sync_skip_sizes = apply_filters(
		'erp7sync_import_skip_image_sizes',
		array( '1536x1536', '2048x2048', 'large', 'medium_large' )
	);
	$erp7sync_size_filter = null;
	if ( ! empty( $erp7sync_skip_sizes ) && is_array( $erp7sync_skip_sizes ) ) {
		$erp7sync_size_filter = static function ( $sizes ) use ( $erp7sync_skip_sizes ) {
			if ( ! is_array( $sizes ) ) {
				return $sizes;
			}
			foreach ( $erp7sync_skip_sizes as $erp7sync_size_name ) {
				unset( $sizes[ $erp7sync_size_name ] );
			}
			return $sizes;
		};
		add_filter( 'intermediate_image_sizes_advanced', $erp7sync_size_filter, 999 );
	}

	try {
		$attach_data = wp_generate_attachment_metadata( $attach_id, $file_path );
		wp_update_attachment_metadata( $attach_id, $attach_data );
	} finally {
		if ( null !== $erp7sync_size_filter ) {
			// Removed straight away: this must never leak into media uploads the
			// site makes for its own reasons.
			remove_filter( 'intermediate_image_sizes_advanced', $erp7sync_size_filter, 999 );
		}
	}

	return (int) $attach_id;
}

/**
 * Normalize a stored order-export frequency to one still offered.
 *
 * "Every 5 minutes" and "Every 15 minutes" were removed as choices: a
 * scheduled export that often gives WP-Cron almost no gap between runs, and on
 * a store with any real order volume the previous run is frequently still
 * draining when the next fires. Hourly is the shortest interval that behaves.
 *
 * Removing them from the dropdown does not change what a store already saved,
 * and that value is what the cron actually schedules from — so a store that
 * picked five minutes would have gone on running every five minutes for ever,
 * with no way to see why. Anything no longer offered therefore reads as hourly.
 *
 * @param string $frequency Stored frequency.
 * @return string A frequency the plugin still offers.
 */
function erp7sync_normalize_order_export_frequency( $frequency ) {
	$frequency = sanitize_key( (string) $frequency );
	$offered   = array( 'hourly', 'twicedaily', 'daily', 'weekly' );
	if ( in_array( $frequency, $offered, true ) ) {
		return $frequency;
	}
	return 'hourly';
}

/**
 * The date window orders must fall inside to be synced, in either direction.
 *
 * Two optional settings, both plain Y-m-d as the admin typed them:
 *
 *   order_sync_start_date  only orders on or after this date are synced
 *   order_sync_end_date    only orders on or before this date are synced
 *
 * Either may be empty, which means "no limit at that end", so a start date
 * alone is the common case: a store going live says "1 September 2026" and
 * years of history stays where it is. Both together give a range, which is
 * what a merchant wants when back-filling one month they know went wrong.
 *
 * The end date is inclusive of the whole day — an admin who types 30 September
 * means the 30th, not midnight at its start.
 *
 * Returned as a single source of truth so the export filter, the import domain
 * and the real-time gate cannot drift apart; each of them applying its own
 * interpretation is exactly how "why did THAT order sync?" tickets happen.
 *
 * @param bool $refresh Re-read the settings instead of the memoized value.
 * @return array{from: ?string, to: ?string, from_ts: ?int, to_ts: ?int}
 *         MySQL-format datetimes and their timestamps, or null where unset.
 */
function erp7sync_order_sync_date_window( $direction = 'export', $refresh = false ) {
	static $erp7sync_windows = array();

	$direction = ( 'import' === $direction ) ? 'import' : 'export';
	if ( ! $refresh && isset( $erp7sync_windows[ $direction ] ) ) {
		return $erp7sync_windows[ $direction ];
	}

	// $refresh re-reads everything, the migration included — otherwise a caller
	// asking for fresh values could still be answered from a stale one.
	erp7sync_migrate_order_date_window( $refresh );

	$normalize = static function ( $value, $end_of_day ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return null;
		}
		// Accept what a date input gives (Y-m-d); tolerate a full datetime.
		$ts = strtotime( $value );
		if ( false === $ts ) {
			return null;
		}
		return $end_of_day
			? gmdate( 'Y-m-d 23:59:59', $ts )
			: gmdate( 'Y-m-d 00:00:00', $ts );
	};

	$from = $normalize( erp7sync_get_setting( 'order_' . $direction . '_start_date', '' ), false );
	$to   = $normalize( erp7sync_get_setting( 'order_' . $direction . '_end_date', '' ), true );

	// A range the wrong way round would silently match nothing, which looks
	// exactly like a broken sync. Treat it as unset and say so.
	if ( null !== $from && null !== $to && strtotime( $to ) < strtotime( $from ) ) {
		if ( function_exists( 'erp7sync_get_logger' ) ) {
			$logger = erp7sync_get_logger();
			if ( is_object( $logger ) && method_exists( $logger, 'warning' ) ) {
				$logger->warning( sprintf( erp7sync_log_text( 'Order %s date range ends (%s) before it starts (%s); ignoring both.' ), $direction, $to, $from ), 'order' );
			}
		}
		$from = null;
		$to   = null;
	}

	$erp7sync_windows[ $direction ] = array(
		'from'    => $from,
		'to'      => $to,
		'from_ts' => null !== $from ? strtotime( $from ) : null,
		'to_ts'   => null !== $to ? strtotime( $to ) : null,
	);
	return $erp7sync_windows[ $direction ];
}

/**
 * Carry a store's single date window onto the per-direction pair.
 *
 * The window used to be one setting governing both directions. Splitting it
 * without this would silently switch that store's window off — the new keys
 * would be empty, every gate would read "no window", and orders the admin had
 * deliberately excluded would start syncing again. Copying the old value to
 * both sides preserves exactly the behaviour they configured; they can then
 * narrow either side.
 *
 * Runs once per store and leaves the legacy keys in place, so rolling the
 * plugin back does not lose the setting either.
 *
 * @return void
 */
function erp7sync_migrate_order_date_window( $force = false ) {
	// Once per request in normal use: this is reached from every gate, and the
	// answer cannot change mid-request unless someone saves the settings.
	static $done = false;
	if ( $done && ! $force ) {
		return;
	}
	$done = true;

	if ( get_option( 'erp7sync_order_date_window_split_v1' ) ) {
		return;
	}

	$legacy_from = (string) erp7sync_get_setting( 'order_sync_start_date', '' );
	$legacy_to   = (string) erp7sync_get_setting( 'order_sync_end_date', '' );

	if ( '' !== $legacy_from || '' !== $legacy_to ) {
		$settings = get_option( 'erp7sync_integration_settings', array() );
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}
		foreach ( array( 'export', 'import' ) as $erp7sync_dir ) {
			// Never overwrite a value already set for a direction: a store that
			// has been on the split build could otherwise have its narrower
			// window replaced by the older shared one.
			if ( '' === (string) ( $settings[ 'order_' . $erp7sync_dir . '_start_date' ] ?? '' ) ) {
				$settings[ 'order_' . $erp7sync_dir . '_start_date' ] = $legacy_from;
			}
			if ( '' === (string) ( $settings[ 'order_' . $erp7sync_dir . '_end_date' ] ?? '' ) ) {
				$settings[ 'order_' . $erp7sync_dir . '_end_date' ] = $legacy_to;
			}
		}
		update_option( 'erp7sync_integration_settings', $settings );
	}

	update_option( 'erp7sync_order_date_window_split_v1', 1, false );
}

/**
 * Record when an inventory run — and only an inventory run — finished.
 *
 * erp7sync_realtime_sync_completed_at is shared by product imports, inventory
 * syncs and product exports, so a dashboard "Inventory last synced" built on it
 * would show whichever of those happened to run last. Stamping a dedicated
 * option at the moment the shared one is written, while the run type still says
 * which flow it was, keeps the dashboard honest without touching the six places
 * that finish a run.
 *
 * @return void
 */
function erp7sync_stamp_inventory_completion() {
	if ( 'inventory' === (string) get_option( 'erp7sync_realtime_sync_type', '' ) ) {
		update_option( 'erp7sync_inventory_last_synced_at', current_time( 'mysql' ), false );
	}
}
add_action( 'add_option_erp7sync_realtime_sync_completed_at', 'erp7sync_stamp_inventory_completion' );
add_action( 'update_option_erp7sync_realtime_sync_completed_at', 'erp7sync_stamp_inventory_completion' );

/**
 * Give a WooCommerce tax rate row the keys the export code reads.
 *
 * WC_Tax::_get_tax_rate() returns tax_rate / tax_rate_name; the export read
 * rate / name. Adds the short keys without discarding the originals.
 *
 * @param mixed $row Result of WC_Tax::_get_tax_rate().
 * @return array|null
 */
function erp7sync_normalize_wc_tax_rate( $row ) {
	if ( ! is_array( $row ) || empty( $row ) ) {
		return null;
	}
	if ( ! isset( $row['rate'] ) && isset( $row['tax_rate'] ) ) {
		$row['rate'] = $row['tax_rate'];
	}
	if ( ! isset( $row['name'] ) && isset( $row['tax_rate_name'] ) ) {
		$row['name'] = $row['tax_rate_name'];
	}
	return isset( $row['rate'] ) ? $row : null;
}

/**
 * Whether the sync may set a product in or out of stock.
 *
 * The "Update Stock Status" switch saved and was read by nothing: stock status
 * was set unconditionally in four places. So a stored 'no' cannot be an
 * informed choice — nobody ever saw it take effect — and honouring it on
 * upgrade would quietly stop products going out of stock when Odoo says zero,
 * which is an overselling risk rather than a setting change.
 *
 * Any stored 'no' is therefore lifted once, so the control starts working from
 * the behaviour the store already had. Turning it off after that is a decision
 * somebody made with the switch actually connected.
 *
 * @return bool
 */
function erp7sync_may_update_stock_status() {
	if ( ! get_option( 'erp7sync_stock_status_switch_wired_v1' ) ) {
		$erp7sync_settings = get_option( 'erp7sync_integration_settings', array() );
		if ( is_array( $erp7sync_settings )
			&& 'yes' !== ( $erp7sync_settings['inventory_update_stock_status'] ?? '' ) ) {
			$erp7sync_settings['inventory_update_stock_status'] = 'yes';
			update_option( 'erp7sync_integration_settings', $erp7sync_settings );
		}
		update_option( 'erp7sync_stock_status_switch_wired_v1', 1, false );
	}

	return 'yes' === ( erp7sync_get_setting( 'inventory_update_stock_status', 'yes' ) );
}

/**
 * Whether an order's date falls inside the configured sync window.
 *
 * @param string|int $order_date Order date (any strtotime-able form).
 * @param string     $direction  export (WooCommerce to Odoo) or import.
 * @param bool       $refresh    Re-read the setting.
 * @return bool True when it may sync, or when no window is configured.
 */
function erp7sync_order_within_sync_window( $order_date, $direction = 'export', $refresh = false ) {
	$window = erp7sync_order_sync_date_window( $direction, $refresh );
	if ( null === $window['from_ts'] && null === $window['to_ts'] ) {
		return true;
	}
	$ts = is_numeric( $order_date ) ? (int) $order_date : strtotime( (string) $order_date );
	if ( ! $ts ) {
		// An order with no readable date is not the place to enforce a window.
		return true;
	}
	if ( null !== $window['from_ts'] && $ts < $window['from_ts'] ) {
		return false;
	}
	if ( null !== $window['to_ts'] && $ts > $window['to_ts'] ) {
		return false;
	}
	return true;
}

/**
 * Count the WooCommerce records that carry an Odoo id.
 *
 * Reported to the connector so its admin can show per-store totals. The
 * connector cannot work these out for itself: its sync_logs table counts API
 * calls, not records, and one product read a hundred times is still one
 * product. Only WordPress knows how many of its own rows are actually mapped.
 *
 * Both the current `_erp7sync_*` keys and their legacy `_odoo_*` aliases are
 * matched, because a store upgraded from an older version carries a mix.
 *
 * Cached, since this runs on every token refresh and the totals move slowly.
 *
 * @param bool $force Recount instead of using the cached value.
 * @return array{products:int,orders:int,customers:int}
 */
function erp7sync_get_synced_record_counts( $force = false ) {
	$cache_key = 'erp7sync_synced_record_counts';

	if ( ! $force ) {
		$cached = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
	}

	global $wpdb;

	// Products: linked under either key the plugin has used — order import
	// writes _erp7sync_product_id, product import _odoo_product_id.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$products = (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(DISTINCT pm.post_id)
			FROM {$wpdb->postmeta} pm
			INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
			WHERE pm.meta_key IN ( %s, %s )
			AND pm.meta_value <> '' AND pm.meta_value <> '0'
			AND p.post_type IN ( %s, %s )
			AND p.post_status <> %s",
			'_erp7sync_product_id',
			'_odoo_product_id',
			'product',
			'product_variation',
			'trash'
		)
	);

	// Orders: HPOS moves order meta to its own table, so the join differs.
	if ( erp7sync_is_hpos_enabled() ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$orders = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT m.order_id)
				FROM {$wpdb->prefix}wc_orders_meta m
				INNER JOIN {$wpdb->prefix}wc_orders o ON o.id = m.order_id
				WHERE m.meta_key IN ( %s, %s )
				AND m.meta_value <> '' AND m.meta_value <> '0'
				AND o.status <> %s",
				'_erp7sync_order_id',
				'_odoo_order_id',
				'trash'
			)
		);
	} else {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$orders = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT pm.post_id)
				FROM {$wpdb->postmeta} pm
				INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
				WHERE pm.meta_key IN ( %s, %s )
				AND pm.meta_value <> '' AND pm.meta_value <> '0'
				AND p.post_type = %s
				AND p.post_status <> %s",
				'_erp7sync_order_id',
				'_odoo_order_id',
				'shop_order',
				'trash'
			)
		);
	}

	// Customers: WordPress users carrying an Odoo partner id. Guests who
	// ordered without an account are counted by their order, not here.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$customers = (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(DISTINCT um.user_id)
			FROM {$wpdb->usermeta} um
			WHERE um.meta_key IN ( %s, %s )
			AND um.meta_value <> '' AND um.meta_value <> '0'",
			'_erp7sync_customer_id',
			'_odoo_customer_id'
		)
	);

	$counts = array(
		'products'  => $products,
		'orders'    => $orders,
		'customers' => $customers,
	);

	set_transient( $cache_key, $counts, HOUR_IN_SECONDS );

	return $counts;
}

/**
 * Whether an error is the service saying this store's plan does not cover it.
 *
 * A 403 from the connector is not a transient failure: the token is valid and
 * the permission is what is missing, so the same call will be refused every
 * time. Retried anyway, it filled one store's log with the same five rows
 * requeued every two hours for six days, while the progress bar sat at 50%
 * with nothing saying why.
 *
 * @param WP_Error|mixed $error
 * @return bool
 */
function erp7sync_is_plan_refusal( $error ) {
	if ( ! is_wp_error( $error ) ) {
		return false;
	}
	if ( 'api_forbidden' === $error->get_error_code() ) {
		return true;
	}
	$data = $error->get_error_data();
	if ( is_array( $data ) && isset( $data['status'] ) && 403 === (int) $data['status'] ) {
		return true;
	}
	// Older connectors answered 200 with the message in the body.
	return (bool) preg_match( '/active OdooConnector plan is required|Feature gate denied/i', (string) $error->get_error_message() );
}

/**
 * Whether a message from the service says the plan's limit stops the sync.
 *
 * A refusal that arrives by callback has no HTTP status to go by, only the
 * service's words: the free allowance used up ("You have used the 25 free
 * product syncs this month…", "Monthly free product sync limit (25)
 * reached…", "The OdooConnector free plan includes no product syncs…"), or a
 * feature the plan does not cover.
 *
 * @param string $message Message from the service.
 * @return bool
 */
function erp7sync_is_plan_limit_message( $message ) {
	return (bool) preg_match(
		'/free \w+ syncs? this month|Monthly free \w+ sync limit|free plan includes no \w+ syncs|active OdooConnector plan is required|Feature gate denied/i',
		(string) $message
	);
}

/**
 * Record why a sync stopped, so the progress panel can say so.
 *
 * A run that halts because the plan does not cover it looks identical to one
 * that is merely slow: the bar stops and nothing explains it. The store owner
 * reads that as a broken sync, and support hears "stuck at 50%".
 *
 * @param string $flow   product_import | product_export | inventory_sync | …
 * @param string $reason Message to show; '' clears it.
 * @return void
 */
function erp7sync_set_sync_blocked_reason( $flow, $reason ) {
	$flow = sanitize_key( $flow );
	if ( '' === $flow ) {
		return;
	}
	if ( '' === (string) $reason ) {
		delete_option( 'erp7sync_sync_blocked_' . $flow );
		return;
	}
	update_option(
		'erp7sync_sync_blocked_' . $flow,
		array(
			'reason' => sanitize_text_field( (string) $reason ),
			'at'     => current_time( 'mysql' ),
		),
		false
	);
}

/**
 * Why a sync stopped, if it did.
 *
 * @param string $flow
 * @return array{reason:string,at:string}|null
 */
function erp7sync_get_sync_blocked_reason( $flow ) {
	$stored = get_option( 'erp7sync_sync_blocked_' . sanitize_key( $flow ), null );
	if ( ! is_array( $stored ) || empty( $stored['reason'] ) ) {
		return null;
	}
	return array(
		'reason' => (string) $stored['reason'],
		'at'     => isset( $stored['at'] ) ? (string) $stored['at'] : '',
	);
}

/**
 * Bring credit notes raised in Odoo back to WooCommerce as refunds.
 *
 * The other direction has worked for a long time: refund in WooCommerce and a
 * credit note appears in Odoo. This one did not exist at all — the Import
 * Refunds setting was registered, shown and saved, and nothing ever read it —
 * so a refund issued by whoever does the accounting stayed invisible to the
 * store. The order still looked fully payable, and the two systems disagreed
 * about money with nothing to say so.
 *
 * A credit note is matched to its order through the invoice it reverses, which
 * is the only link that survives: the store knows which Odoo invoice belongs to
 * which WooCommerce order because it recorded it when the invoice was created.
 *
 * Only ever ADDS a refund. Nothing here edits or removes one, so a refund made
 * in WooCommerce is never overwritten by this.
 *
 * @param int  $limit How many credit notes to take in one pass.
 * @param bool $force Ignore the "since" cursor and look at everything recent.
 * @return array{checked:int,imported:int,skipped:int,failed:int,message:string}
 */
function erp7sync_import_odoo_credit_notes( $limit = 25, $force = false ) {
	$result = array( 'checked' => 0, 'imported' => 0, 'skipped' => 0, 'failed' => 0, 'message' => '' );

	$settings = get_option( 'erp7sync_integration_settings', array() );
	$settings = is_array( $settings ) ? $settings : array();
	if ( 'yes' !== ( $settings['order_odoo_to_wc_enabled'] ?? 'no' ) ) {
		$result['message'] = __( 'Odoo → WooCommerce is switched off.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		return $result;
	}
	if ( ! get_option( 'erp7sync_import_refunds', false ) ) {
		$result['message'] = __( 'Import Refunds is switched off.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		return $result;
	}
	if ( ! class_exists( 'ERP7Sync_API' ) || ! function_exists( 'wc_create_refund' ) ) {
		$result['message'] = __( 'WooCommerce or the Odoo API is not available.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		return $result;
	}

	$logger  = class_exists( 'ERP7Sync_Logger' ) ? new ERP7Sync_Logger() : null;
	$backend = ( new ERP7Sync_API() )->get_backend();
	if ( ! $backend || ! method_exists( $backend, 'call_method' ) ) {
		$result['message'] = __( 'This Odoo backend cannot read credit notes.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		return $result;
	}

	// Posted customer credit notes only: a draft is not a refund yet, and a
	// vendor credit note is not this store's business.
	$domain = array(
		array( 'move_type', '=', 'out_refund' ),
		array( 'state', '=', 'posted' ),
	);
	$since = $force ? '' : (string) get_option( 'erp7sync_refund_import_last_sync', '' );
	if ( '' === $since ) {
		// First run looks back a week rather than importing a history of credit
		// notes as fresh refunds against orders that were settled long ago.
		$since = gmdate( 'Y-m-d H:i:s', strtotime( '-7 days' ) );
	}
	$domain[] = array( 'write_date', '>=', $since );

	$notes = $backend->call_method(
		'account.move',
		'search_read',
		array(
			$domain,
			array(
				'fields' => array( 'id', 'name', 'amount_total', 'amount_untaxed', 'amount_tax', 'reversed_entry_id', 'invoice_origin', 'ref', 'write_date' ),
				'limit'  => max( 1, absint( $limit ) ),
				'order'  => 'id asc',
			),
		)
	);
	if ( is_wp_error( $notes ) ) {
		$result['failed']  = 1;
		$result['message'] = $notes->get_error_message();
		if ( $logger ) {
			$logger->error( sprintf( erp7sync_log_text( 'Refund import: could not read credit notes from Odoo — %s' ), $notes->get_error_message() ), 'order-import' );
		}
		return $result;
	}

	$notes            = is_array( $notes ) ? $notes : array();
	$result['checked'] = count( $notes );
	$newest            = $since;

	foreach ( $notes as $note ) {
		$note_id = isset( $note['id'] ) ? absint( $note['id'] ) : 0;
		if ( ! $note_id ) {
			continue;
		}
		if ( ! empty( $note['write_date'] ) && $note['write_date'] > $newest ) {
			$newest = (string) $note['write_date'];
		}

		$outcome = erp7sync_apply_odoo_credit_note( $note, $logger );
		if ( 'imported' === $outcome ) {
			++$result['imported'];
		} elseif ( 'failed' === $outcome ) {
			++$result['failed'];
		} else {
			++$result['skipped'];
		}
	}

	// Move the cursor only as far as what was actually read, so a credit note
	// posted during this pass is picked up by the next one.
	update_option( 'erp7sync_refund_import_last_sync', $newest, false );

	$result['message'] = sprintf(
		/* translators: 1: credit notes read, 2: refunds created, 3: skipped, 4: failed */
		__( '%1$d credit note(s) read: %2$d imported, %3$d skipped, %4$d failed.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		$result['checked'],
		$result['imported'],
		$result['skipped'],
		$result['failed']
	);
	if ( $logger && $result['checked'] > 0 ) {
		$logger->info( sprintf( erp7sync_log_text( 'Refund import: %s' ), $result['message'] ), 'order-import' );
	}

	return $result;
}

/**
 * One credit note, as a WooCommerce refund.
 *
 * @param array                $note   Odoo account.move row.
 * @param ERP7Sync_Logger|null $logger
 * @return string imported | skipped | failed
 */
/**
 * The order a credit note belongs to, found through its lines.
 *
 * Last resort, after the invoice link and the document name. A note raised
 * straight against a sale order — no invoice reversed, no invoice_origin — still
 * has lines, and an invoice line made from a sale order keeps `sale_line_ids`
 * pointing back at it. That is a real link rather than a guess: matching on
 * partner and amount instead would eventually refund the wrong order, which is
 * far worse than leaving a refund for someone to enter by hand.
 *
 * Two extra Odoo reads, made only for a note nothing else could place.
 *
 * @param int    $note_id Odoo account.move id.
 * @param object $logger  Optional logger.
 * @return WC_Order|null
 */
function erp7sync_find_order_from_credit_note_lines( $note_id, $logger = null ) {
	$note_id = absint( $note_id );
	if ( ! $note_id || ! class_exists( 'ERP7Sync_API' ) ) {
		return null;
	}

	$api = new ERP7Sync_API();

	$lines = $api->call_method(
		'account.move.line',
		'search_read',
		array(
			array( array( 'move_id', '=', $note_id ), array( 'sale_line_ids', '!=', false ) ),
			array( 'fields' => array( 'id', 'sale_line_ids' ), 'limit' => 20 ),
		)
	);
	if ( is_wp_error( $lines ) || empty( $lines ) ) {
		return null;
	}

	$sale_line_ids = array();
	foreach ( (array) $lines as $line ) {
		foreach ( (array) ( $line['sale_line_ids'] ?? array() ) as $sale_line_id ) {
			$sale_line_ids[] = absint( $sale_line_id );
		}
	}
	$sale_line_ids = array_values( array_filter( array_unique( $sale_line_ids ) ) );
	if ( empty( $sale_line_ids ) ) {
		return null;
	}

	$sale_lines = $api->call_method(
		'sale.order.line',
		'read',
		array( $sale_line_ids, array( 'fields' => array( 'order_id' ) ) )
	);
	if ( is_wp_error( $sale_lines ) || empty( $sale_lines ) ) {
		return null;
	}

	foreach ( (array) $sale_lines as $sale_line ) {
		$order_ref = $sale_line['order_id'] ?? null;
		$odoo_order_id = is_array( $order_ref ) ? absint( $order_ref[0] ) : absint( $order_ref );
		if ( ! $odoo_order_id ) {
			continue;
		}
		$order = erp7sync_find_order_by_meta( '_erp7sync_order_id', $odoo_order_id );
		if ( $order ) {
			if ( $logger ) {
				$logger->info( sprintf( erp7sync_log_text( 'Refund import: credit note %1$d matched order #%2$s through its sale order lines.' ), $note_id, $order->get_order_number() ), 'order-import' );
			}
			return $order;
		}
	}

	return null;
}

function erp7sync_apply_odoo_credit_note( array $note, $logger = null ) {
	$note_id = absint( $note['id'] ?? 0 );
	$amount  = round( (float) ( $note['amount_total'] ?? 0 ), 2 );
	if ( $amount <= 0 ) {
		return 'skipped';
	}

	// The invoice this credits is the only reliable way back to the order: the
	// store recorded that invoice id when it created it.
	$invoice = $note['reversed_entry_id'] ?? null;
	$invoice = is_array( $invoice ) ? absint( $invoice[0] ) : absint( $invoice );

	$order = $invoice ? erp7sync_find_order_by_meta( '_erp7sync_invoice_id', $invoice ) : null;
	if ( ! $order && ! empty( $note['invoice_origin'] ) ) {
		// Credit notes raised against a sale order rather than by reversing an
		// invoice carry the order's name instead.
		$order = erp7sync_find_order_by_odoo_order_name( (string) $note['invoice_origin'] );
	}
	if ( ! $order && ! empty( $note['ref'] ) ) {
		// Some setups put the source document in `ref` and leave invoice_origin
		// empty. It is already read, and costs one lookup to try.
		$order = erp7sync_find_order_by_odoo_order_name( (string) $note['ref'] );
	}
	if ( ! $order ) {
		// Nothing named the document. Its lines may still point back at the sale
		// order they were invoiced from — the case where a store exports orders
		// but has invoice creation switched off, so there is no invoice id here
		// to reverse.
		$order = erp7sync_find_order_from_credit_note_lines( $note_id, $logger );
	}
	if ( ! $order ) {
		if ( $logger ) {
			$logger->info( sprintf( erp7sync_log_text( 'Refund import: credit note %1$s (%2$d) belongs to no order in this store; skipped.' ), $note['name'] ?? '?', $note_id ), 'order-import' );
		}
		return 'skipped';
	}

	// Already here — by this import, or because WooCommerce raised it and the
	// other direction created this very credit note.
	$already = 0.0;
	foreach ( $order->get_refunds() as $existing ) {
		if ( (int) erp7sync_get_order_meta( $existing, '_erp7sync_refund_id', true ) === $note_id ) {
			return 'skipped';
		}
		$already += (float) $existing->get_amount();
	}

	// Never refund more than the order still has to give.
	//
	// Counted from the refunds themselves, not only get_total_refunded(): that
	// figure is cached, and a second credit note arriving in the same pass as
	// the first read it as still zero — so an 80.00 order could take 120.00 of
	// refunds. Whichever total is larger is the one to trust.
	$refunded  = max( (float) $order->get_total_refunded(), $already );
	$remaining = round( (float) $order->get_total() - $refunded, 2 );
	if ( $remaining <= 0 ) {
		if ( $logger ) {
			$logger->warning( sprintf( erp7sync_log_text( 'Refund import: order #%1$s is already fully refunded; credit note %2$s not applied.' ), $order->get_order_number(), $note['name'] ?? $note_id ), 'order-import' );
		}
		return 'skipped';
	}
	if ( $amount > $remaining ) {
		// Odoo credited more than WooCommerce still has to give — usually a
		// credit note covering several orders, or one raised against an order
		// already partly refunded here. Refund what is left, and say so: a
		// quietly smaller refund is a discrepancy nobody would find.
		if ( $logger ) {
			$logger->warning(
				sprintf(
					erp7sync_log_text( 'Refund import: credit note %1$s is %2$s but order #%3$s has only %4$s left to refund; refunding that.' ),
					$note['name'] ?? $note_id,
					erp7sync_format_price( $amount ),
					$order->get_order_number(),
					erp7sync_format_price( $remaining )
				),
				'order-import'
			);
		}
		$amount = $remaining;
	}

	// Line by line where the credit note's lines are order items — that is what
	// puts "-1" beside the item, and what every per-product report needs. Where
	// they are not, the amount alone still refunds the right money.
	$line_items = null;
	if ( $amount === round( (float) ( $note['amount_total'] ?? 0 ), 2 ) ) {
		$lines = erp7sync_credit_note_lines( $note_id );
		if ( ! empty( $lines ) ) {
			$line_items = erp7sync_credit_note_line_items( $order, $lines, $logger );
		}
	}

	// The refund export is switched off for this write.
	//
	// wc_create_refund() fires woocommerce_order_refunded synchronously, so the
	// export ran before the markers below existed and sent the credit note
	// straight back to Odoo as a NEW one. Seen on an Odoo-originated order: the
	// import succeeded and the export logged "No invoice found in Odoo for this
	// order" a line above it. It only failed because that order's invoice was
	// raised in Odoo and the plugin had no id for it — on a store where the id
	// is known, every imported refund would be credited a second time.
	$refund = erp7sync_without_refund_export(
		function () use ( $order, $amount, $note, $note_id, $line_items ) {
			return erp7sync_without_order_side_effects(
		function () use ( $order, $amount, $note, $note_id, $line_items ) {
			$args = array(
				'order_id'       => $order->get_id(),
				'amount'         => $amount,
				/* translators: 1: Odoo credit note name */
				'reason'         => sprintf( __( 'Credit note %s in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $note['name'] ?? $note_id ),
				// Stock is Odoo's to decide: a credit note says money was
				// returned, not that goods came back to this store's shelves.
				'restock_items'  => false,
			);
			if ( ! empty( $line_items ) ) {
				$args['line_items'] = $line_items;
			}
			return wc_create_refund( $args );
		}
	);
		}
	);

	if ( is_wp_error( $refund ) || ! $refund ) {
		if ( $logger ) {
			$logger->error(
				sprintf(
					erp7sync_log_text( 'Refund import: could not refund order #%1$s for credit note %2$s — %3$s' ),
					$order->get_order_number(),
					$note['name'] ?? $note_id,
					is_wp_error( $refund ) ? $refund->get_error_message() : __( 'unknown error', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
				),
				'order-import'
			);
		}
		return 'failed';
	}

	// The same markers the other direction writes, so neither creates work for
	// the other: this refund already has its credit note.
	//
	// Written straight onto the object rather than through
	// erp7sync_update_order_meta(): that helper takes WC_Order, and a refund is
	// a WC_Order_Refund — a sibling, not a subclass — so it silently declines
	// and the refund comes back unmarked. The export path writes refund meta
	// the same way, for the same reason.
	$refund->update_meta_data( '_erp7sync_refund_id', (string) $note_id );
	$refund->update_meta_data( '_erp7sync_refund_synced', 'yes' );
	$refund->update_meta_data( '_erp7sync_refund_imported', 'yes' );
	$refund->update_meta_data( '_erp7sync_refund_synced_date', current_time( 'mysql' ) );
	$refund->save();

	if ( $logger ) {
		$logger->success(
			sprintf(
				erp7sync_log_text( 'Refund imported from Odoo: credit note %1$s → WooCommerce order #%2$s, %3$s.' ),
				$note['name'] ?? $note_id,
				$order->get_order_number(),
				erp7sync_format_price( $amount )
			),
			'order-import'
		);
	}

	return 'imported';
}

/**
 * The product lines of one credit note.
 *
 * Section and note rows are not products and would map to nothing, so only
 * lines Odoo itself calls product lines are read.
 *
 * @param int $note_id Odoo account.move id.
 * @return array Rows, or empty when they cannot be read.
 */
function erp7sync_credit_note_lines( $note_id ) {
	if ( ! class_exists( 'ERP7Sync_API' ) ) {
		return array();
	}
	$backend = ( new ERP7Sync_API() )->get_backend();
	if ( ! $backend || ! method_exists( $backend, 'call_method' ) ) {
		return array();
	}
	$rows = $backend->call_method(
		'account.move.line',
		'search_read',
		array(
			array(
				array( 'move_id', '=', absint( $note_id ) ),
				array( 'display_type', '=', 'product' ),
			),
			array( 'fields' => array( 'id', 'product_id', 'quantity', 'price_unit', 'price_subtotal', 'price_total' ) ),
		)
	);
	return is_wp_error( $rows ) ? array() : (array) $rows;
}

/**
 * A credit note's lines, as WooCommerce refund line items.
 *
 * An amount-only refund shows the money and nothing else: the item still reads
 * as fully sold, and every per-product report is wrong by the quantity that
 * came back. A line-level refund is what puts "-1" beside the item, the way a
 * refund made in WooCommerce does.
 *
 * Mapping can legitimately fail — a credit note may carry a goodwill discount,
 * a shipping charge or a service line that was never an order item, and Odoo
 * can credit an amount with no quantity at all. So this is all or nothing: map
 * every line or return null, and let the caller fall back to the amount, which
 * always works.
 *
 * @param WC_Order             $order   The order being refunded.
 * @param array                $lines   Odoo account.move.line rows (product lines only).
 * @param ERP7Sync_Logger|null $logger
 * @return array|null WooCommerce line_items, or null when any line cannot be mapped.
 */
function erp7sync_credit_note_line_items( $order, array $lines, $logger = null ) {
	if ( empty( $lines ) ) {
		return null;
	}

	// Odoo product id -> the order item it belongs to. Matched on the stored
	// Odoo link first, then on SKU, which is what survives a re-import.
	$items = array();
	foreach ( $order->get_items() as $item_id => $item ) {
		$product = $item->get_product();
		if ( ! $product ) {
			continue;
		}
		$keys = array();
		foreach ( array( '_odoo_variation_id', '_erp7sync_variation_id', '_odoo_product_id', '_erp7sync_product_id' ) as $meta ) {
			$value = absint( $product->get_meta( $meta ) );
			if ( $value ) {
				$keys[] = 'odoo:' . $value;
			}
		}
		$sku = trim( (string) $product->get_sku() );
		if ( '' !== $sku ) {
			$keys[] = 'sku:' . strtolower( $sku );
		}
		foreach ( $keys as $key ) {
			if ( ! isset( $items[ $key ] ) ) {
				$items[ $key ] = $item_id;
			}
		}
	}

	$line_items = array();
	foreach ( $lines as $line ) {
		$product = isset( $line['product_id'] ) ? $line['product_id'] : null;
		$odoo_id = is_array( $product ) ? absint( $product[0] ) : absint( $product );
		// Odoo's display name carries the SKU in brackets: "[SKU] Name".
		$label = is_array( $product ) && isset( $product[1] ) ? (string) $product[1] : '';
		$sku   = ( preg_match( '/^\[([^\]]+)\]/', $label, $m ) ) ? strtolower( trim( $m[1] ) ) : '';

		$item_id = 0;
		if ( $odoo_id && isset( $items[ 'odoo:' . $odoo_id ] ) ) {
			$item_id = $items[ 'odoo:' . $odoo_id ];
		} elseif ( '' !== $sku && isset( $items[ 'sku:' . $sku ] ) ) {
			$item_id = $items[ 'sku:' . $sku ];
		}
		if ( ! $item_id ) {
			if ( $logger ) {
				$logger->info( sprintf( erp7sync_log_text( 'Refund import: credit note line "%s" matches no item on order #%s; refunding by amount instead.' ), $label ?: '?', $order->get_order_number() ), 'order-import' );
			}
			return null;
		}

		$item = $order->get_item( $item_id );
		$qty  = abs( (float) ( $line['quantity'] ?? 0 ) );
		$net  = round( abs( (float) ( $line['price_subtotal'] ?? 0 ) ), 2 );
		if ( $qty <= 0 || $net <= 0 ) {
			// A credit with no quantity — a goodwill discount, say — is money, not
			// a returned item, and belongs on the refund as an amount.
			return null;
		}

		// Never refund more of a line than it still has: WooCommerce rejects it,
		// and a second credit note for the same goods would otherwise do so.
		$qty_left = (int) $item->get_quantity() - absint( $order->get_qty_refunded_for_item( $item_id ) );
		$net_left = round( (float) $item->get_total() - abs( (float) $order->get_total_refunded_for_item( $item_id ) ), 2 );
		if ( $qty_left <= 0 || $net_left <= 0 ) {
			return null;
		}
		// WooCommerce counts refunded items in whole units. Odoo can credit 2.5
		// of something sold by weight, and rounding that would quietly refund a
		// different quantity than the credit note says — so hand those to the
		// amount-only path, where the money is still exactly right.
		if ( abs( $qty - round( $qty ) ) > 0.001 ) {
			return null;
		}
		$qty = (int) min( (int) round( $qty ), $qty_left );
		$net = min( $net, $net_left );

		// Tax, in WooCommerce's terms: its own rate ids, shared out in the same
		// proportion as the amount being refunded. Odoo's tax ids mean nothing
		// here, and a refund whose tax is not keyed by rate is silently untaxed.
		$refund_tax = array();
		$taxes      = $item->get_taxes();
		$item_total = (float) $item->get_total();
		if ( ! empty( $taxes['total'] ) && $item_total > 0 ) {
			$share = $net / $item_total;
			foreach ( (array) $taxes['total'] as $rate_id => $tax_amount ) {
				$refund_tax[ (int) $rate_id ] = round( (float) $tax_amount * $share, 2 );
			}
		}

		$line_items[ $item_id ] = array(
			'qty'          => $qty,
			'refund_total' => $net,
			'refund_tax'   => $refund_tax,
		);
	}

	return empty( $line_items ) ? null : $line_items;
}

/**
 * Keep our order searches filtered on stores using the older order storage.
 *
 * WooCommerce honours `meta_query` in wc_get_orders() only with HPOS on. With it
 * off the argument is dropped without a word, and the search runs unfiltered:
 * "orders not synced yet" was every order, so the scheduled export rewrote them
 * all in Odoo each hour, and "the order with this Odoo id" was the newest one
 * in the store. Put back here, where every search passes, rather than at each
 * one, so the next search added is covered too.
 *
 * Only for searches on our own keys: another plugin's are left as WooCommerce
 * has them.
 *
 * @param array $query      WP_Query arguments WooCommerce built.
 * @param array $query_vars Arguments wc_get_orders() was given.
 * @return array
 */
function erp7sync_keep_order_meta_query( $query, $query_vars ) {
	$wanted = is_array( $query_vars ) && isset( $query_vars['meta_query'] ) ? $query_vars['meta_query'] : array();
	if ( ! is_array( $wanted ) || ! erp7sync_meta_query_is_ours( $wanted ) ) {
		return $query;
	}
	$query['meta_query'] = empty( $query['meta_query'] ) // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- What the caller asked for.
		? $wanted
		: array(
			'relation' => 'AND',
			$query['meta_query'],
			$wanted,
		);
	return $query;
}
add_filter( 'woocommerce_order_data_store_cpt_get_orders_query', 'erp7sync_keep_order_meta_query', 10, 2 );

/**
 * Whether a meta_query searches this plugin's order meta and nothing else.
 *
 * @param array $clauses meta_query, or a group within one.
 * @return bool
 */
function erp7sync_meta_query_is_ours( array $clauses ) {
	$found = false;
	foreach ( $clauses as $clause ) {
		if ( ! is_array( $clause ) ) {
			continue; // 'relation'.
		}
		if ( isset( $clause['key'] ) ) {
			if ( ! is_string( $clause['key'] ) || ! preg_match( '/^_(erp7sync|odoo)_/', $clause['key'] ) ) {
				return false;
			}
		} elseif ( ! erp7sync_meta_query_is_ours( $clause ) ) {
			return false;
		}
		$found = true;
	}
	return $found;
}

/**
 * The order carrying a given Odoo id in a given meta key.
 *
 * @param string $key   Meta key.
 * @param int    $value Odoo id.
 * @return WC_Order|null
 */
function erp7sync_find_order_by_meta( $key, $value ) {
	$orders = wc_get_orders(
		array(
			'limit'      => 1,
			'type'       => 'shop_order',
			'meta_query' => array(
				array(
					'key'     => $key,
					'value'   => (string) $value,
					'compare' => '=',
				),
			),
		)
	);
	$order = ( is_array( $orders ) && ! empty( $orders[0] ) ) ? $orders[0] : null;
	return ( $order instanceof WC_Order ) ? $order : null;
}

/**
 * The order behind an Odoo sale order NAME, e.g. "S00011".
 *
 * @param string $name
 * @return WC_Order|null
 */
function erp7sync_find_order_by_odoo_order_name( $name ) {
	$name = trim( (string) $name );
	if ( '' === $name || ! class_exists( 'ERP7Sync_API' ) ) {
		return null;
	}
	$backend = ( new ERP7Sync_API() )->get_backend();
	if ( ! $backend || ! method_exists( $backend, 'call_method' ) ) {
		return null;
	}
	$rows = $backend->call_method(
		'sale.order',
		'search_read',
		array( array( array( 'name', '=', $name ) ), array( 'fields' => array( 'id' ), 'limit' => 1 ) )
	);
	if ( is_wp_error( $rows ) || empty( $rows[0]['id'] ) ) {
		return null;
	}
	return erp7sync_find_order_by_meta( '_erp7sync_order_id', absint( $rows[0]['id'] ) );
}

/**
 * The social-proof card, as the connector currently has it.
 *
 * The rating, review count and wording were literals in five places in this
 * plugin. Changing "58 reviews" meant a release, and every store kept the old
 * number until it updated — so the figure on screen was only ever right by
 * accident. The connector holds it now: typed once, switched off without
 * shipping anything, and targetable at free stores only.
 *
 * Decoration on an admin page, so it fails quiet and fast: a connector that is
 * slow, down or says nothing leaves `enabled` false and every caller renders
 * nothing. There is deliberately no built-in fallback — a hardcoded rating is
 * the problem this replaces.
 *
 * @param bool $force Skip the cache.
 * @return array{enabled:bool,rating:float,reviews:int,url:string,badge:string,text:string}
 */
function erp7sync_social_proof( $force = false ) {
	$off = array( 'enabled' => false, 'rating' => 0.0, 'reviews' => 0, 'url' => '', 'badge' => '', 'text' => '' );

	$cached = get_transient( 'erp7sync_social_proof' );
	if ( ! $force && false !== $cached ) {
		// 'none' is the negative-cache sentinel; a real card is an array.
		return is_array( $cached ) ? $cached : $off;
	}

	if ( ! class_exists( 'ERP7Sync_Middleware_API' ) ) {
		return $off;
	}

	$response = ( new ERP7Sync_Middleware_API() )->get_social_proof();
	if ( is_wp_error( $response ) ) {
		// Short negative cache: a connector that is briefly unreachable should
		// not cost every admin page a five-second wait.
		set_transient( 'erp7sync_social_proof', 'none', 5 * MINUTE_IN_SECONDS );
		return $off;
	}

	$card = ( is_array( $response ) && isset( $response['data'] ) && is_array( $response['data'] ) ) ? $response['data'] : array();

	// A card with nothing to say is not a card. Rating and link are what make
	// it a recommendation; without them there is nothing worth showing.
	$rating = isset( $card['rating'] ) ? (float) $card['rating'] : 0.0;
	$url    = isset( $card['url'] ) ? esc_url_raw( (string) $card['url'] ) : '';
	if ( empty( $card['enabled'] ) || $rating <= 0 || '' === $url ) {
		set_transient( 'erp7sync_social_proof', 'none', 10 * MINUTE_IN_SECONDS );
		return $off;
	}

	$proof = array(
		'enabled' => true,
		'rating'  => min( 5.0, round( $rating, 1 ) ),
		'reviews' => isset( $card['reviews'] ) ? absint( $card['reviews'] ) : 0,
		'url'     => $url,
		'badge'   => isset( $card['badge'] ) ? sanitize_text_field( (string) $card['badge'] ) : '',
		'text'    => isset( $card['text'] ) ? sanitize_text_field( (string) $card['text'] ) : '',
	);

	// Ten minutes: a change made in the connector should reach stores while
	// whoever made it is still looking, without every admin page asking.
	set_transient( 'erp7sync_social_proof', $proof, 10 * MINUTE_IN_SECONDS );
	return $proof;
}

/**
 * The card itself, rendered wherever an upgrade is offered.
 *
 * Nothing at all when the connector has no card or has it switched off — the
 * space simply closes up, which is why this returns early rather than
 * rendering an empty shell.
 *
 * @param array|null $proof Pre-fetched card, to avoid asking twice on one page.
 * @return void
 */
function erp7sync_render_social_proof( $proof = null ) {
	$proof = is_array( $proof ) ? $proof : erp7sync_social_proof();
	if ( empty( $proof['enabled'] ) ) {
		return;
	}
	$icon = ERP7SYNC_PLUGIN_URL . 'assets/images/shopify-app-icon.png';
	?>
	<a class="erp7sync-social-proof" href="<?php echo esc_url( $proof['url'] ); ?>" target="_blank" rel="noopener noreferrer">
		<?php if ( '' !== $proof['badge'] ) : ?>
			<span class="erp7sync-social-proof__badge"><?php echo esc_html( $proof['badge'] ); ?></span>
		<?php endif; ?>
		<img class="erp7sync-social-proof__icon" src="<?php echo esc_url( $icon ); ?>" alt="" width="44" height="44" />
		<span class="erp7sync-social-proof__body">
			<span class="erp7sync-social-proof__rating">
				<span class="erp7sync-social-proof__stars" aria-hidden="true"><?php echo esc_html( erp7sync_social_proof_stars( $proof['rating'] ) ); ?></span>
				<strong class="erp7sync-social-proof__score"><?php echo esc_html( number_format_i18n( $proof['rating'], 1 ) ); ?></strong>
				<?php if ( $proof['reviews'] > 0 ) : ?>
					<span class="erp7sync-social-proof__count">
					<?php
					printf(
						/* translators: %s: number of reviews */
						esc_html__( '(%s reviews)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						esc_html( number_format_i18n( $proof['reviews'] ) )
					);
					?>
					</span>
				<?php endif; ?>
			</span>
			<?php if ( '' !== $proof['text'] ) : ?>
				<span class="erp7sync-social-proof__text">
					<?php echo esc_html( $proof['text'] ); ?>
					<span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
				</span>
			<?php endif; ?>
		</span>
	</a>
	<?php
}

/**
 * Five stars, filled to the rating. A 4.5 shows four and a half, not five —
 * printing five stars beside "4.5" is the kind of detail that makes a real
 * rating look invented.
 *
 * @param float $rating 0–5.
 * @return string
 */
function erp7sync_social_proof_stars( $rating ) {
	$rating = max( 0, min( 5, (float) $rating ) );
	$full   = (int) floor( $rating );
	$half   = ( $rating - $full ) >= 0.25 && ( $rating - $full ) < 0.75;
	if ( ( $rating - $full ) >= 0.75 ) {
		++$full;
	}
	return str_repeat( '★', $full ) . ( $half ? '⯨' : '' ) . str_repeat( '☆', max( 0, 5 - $full - ( $half ? 1 : 0 ) ) );
}

/**
 * When this store installed the plugin.
 *
 * Activation records it, so every install from now on has an exact date. A
 * store that installed before this existed has no such option, and pretending
 * it installed today would make every long-standing store look brand new — so
 * fall back to the oldest thing the plugin wrote about itself, its first log
 * line, which is the earliest moment it is known to have run. Stored once, so
 * the estimate does not drift as logs are pruned.
 *
 * @return string 'Y-m-d H:i:s' in UTC, or '' when nothing can be established.
 */
function erp7sync_installed_at() {
	$stored = (string) get_option( 'erp7sync_installed_at', '' );
	if ( '' !== $stored ) {
		return $stored;
	}

	global $wpdb;
	$table = $wpdb->prefix . 'odoo_logs';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
	if ( $exists !== $table ) {
		return '';
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$oldest = $wpdb->get_var( "SELECT MIN(log_time) FROM {$table}" );
	if ( ! $oldest ) {
		return '';
	}

	$estimated = gmdate( 'Y-m-d H:i:s', strtotime( (string) $oldest ) );
	update_option( 'erp7sync_installed_at', $estimated, false );
	return $estimated;
}

/**
 * How many records went each way, as the store itself can count them.
 *
 * The mapped totals next to these say how much of the store is linked to Odoo;
 * they do not say which way the work went. A store that imported a catalogue
 * and one that exported the same catalogue report identical figures, and the
 * connector cannot tell them apart — its own logs count API calls, and one
 * batched create carrying fifty orders is a single call.
 *
 * Direction comes from the markers each path leaves:
 *  - imported: the import marker, which is where the record came FROM;
 *  - exported: the marker a path writes only once Odoo has accepted the push.
 *
 * The two may overlap on a store that imports a catalogue and pushes it back,
 * so they describe activity rather than slices of one total, exactly as the
 * plugin's own dashboard reports them.
 *
 * @param bool $force Skip the cache.
 * @return array{products_imported:int,products_exported:int,orders_imported:int,orders_exported:int,customers_exported:int}
 */
function erp7sync_get_directional_record_counts( $force = false ) {
	$cache_key = 'erp7sync_directional_record_counts';
	if ( ! $force ) {
		$cached = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
	}

	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$products_imported = (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(DISTINCT pm.post_id)
			FROM {$wpdb->postmeta} pm
			INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
			WHERE pm.meta_key IN ( %s, %s )
			AND pm.meta_value = %s
			AND p.post_type IN ( %s, %s )
			AND p.post_status <> %s",
			'_erp7sync_imported',
			'_odoo_imported',
			'yes',
			'product',
			'product_variation',
			'trash'
		)
	);

	// Written only once Odoo has accepted the product, so it means "sent up",
	// whatever the product's origin was.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$products_exported = (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(DISTINCT pm.post_id)
			FROM {$wpdb->postmeta} pm
			INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
			WHERE pm.meta_key = %s AND pm.meta_value <> ''
			AND p.post_type IN ( %s, %s )
			AND p.post_status <> %s",
			'_erp7sync_export_hash',
			'product',
			'product_variation',
			'trash'
		)
	);

	// Orders: HPOS keeps its meta in its own table, so the join differs. An
	// order carries the import marker only when Odoo created it; everything
	// else linked to Odoo got there by being exported.
	if ( erp7sync_is_hpos_enabled() ) {
		$orders_table = $wpdb->prefix . 'wc_orders';
		$meta_table   = $wpdb->prefix . 'wc_orders_meta';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$orders_imported = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT m.order_id)
				FROM {$meta_table} m
				INNER JOIN {$orders_table} o ON o.id = m.order_id
				WHERE m.meta_key IN ( %s, %s ) AND m.meta_value = %s
				AND o.status <> %s",
				'_erp7sync_imported',
				'_odoo_imported',
				'yes',
				'trash'
			)
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$orders_exported = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT m.order_id)
				FROM {$meta_table} m
				INNER JOIN {$orders_table} o ON o.id = m.order_id
				LEFT JOIN {$meta_table} im ON im.order_id = m.order_id
					AND im.meta_key IN ( %s, %s ) AND im.meta_value = %s
				WHERE m.meta_key IN ( %s, %s )
				AND m.meta_value <> '' AND m.meta_value <> '0'
				AND im.order_id IS NULL
				AND o.status <> %s",
				'_erp7sync_imported',
				'_odoo_imported',
				'yes',
				'_erp7sync_order_id',
				'_odoo_order_id',
				'trash'
			)
		);
	} else {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$orders_imported = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT pm.post_id)
				FROM {$wpdb->postmeta} pm
				INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
				WHERE pm.meta_key IN ( %s, %s ) AND pm.meta_value = %s
				AND p.post_type = %s AND p.post_status <> %s",
				'_erp7sync_imported',
				'_odoo_imported',
				'yes',
				'shop_order',
				'trash'
			)
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$orders_exported = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT pm.post_id)
				FROM {$wpdb->postmeta} pm
				INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
				LEFT JOIN {$wpdb->postmeta} im ON im.post_id = pm.post_id
					AND im.meta_key IN ( %s, %s ) AND im.meta_value = %s
				WHERE pm.meta_key IN ( %s, %s )
				AND pm.meta_value <> '' AND pm.meta_value <> '0'
				AND im.post_id IS NULL
				AND p.post_type = %s AND p.post_status <> %s",
				'_erp7sync_imported',
				'_odoo_imported',
				'yes',
				'_erp7sync_order_id',
				'_odoo_order_id',
				'shop_order',
				'trash'
			)
		);
	}

	// Customers only ever travel upwards: a WordPress user carrying an Odoo
	// partner id was exported, or was matched to one during an export.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$customers_exported = (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(DISTINCT um.user_id)
			FROM {$wpdb->usermeta} um
			WHERE um.meta_key IN ( %s, %s )
			AND um.meta_value <> '' AND um.meta_value <> '0'",
			'_erp7sync_customer_id',
			'_odoo_customer_id'
		)
	);

	$counts = array(
		'products_imported'  => $products_imported,
		'products_exported'  => $products_exported,
		'orders_imported'    => $orders_imported,
		'orders_exported'    => $orders_exported,
		'customers_exported' => $customers_exported,
	);

	set_transient( $cache_key, $counts, HOUR_IN_SECONDS );

	return $counts;
}

/**
 * Product meta-field mapping.
 *
 * Maps an Odoo product.template field to a WooCommerce meta key in either
 * direction, so stores can carry their own data across without a code change.
 * The WooCommerce side may be a plain post meta key or an ACF field; ACF is
 * detected at runtime and simply absent when the plugin is not installed.
 */

/** Whether ACF (or ACF Pro) is active in a usable state. */
function erp7sync_acf_active() {
	return function_exists( 'acf_get_field_groups' ) && function_exists( 'get_field_object' );
}

/**
 * ACF field types this feature supports.
 *
 * Deliberately limited to types that map onto a single Odoo scalar. Repeaters,
 * flexible content and relationship fields have no clean equivalent, so they
 * are hidden from the picker rather than offered and silently mis-saved.
 *
 * @return string[]
 */
function erp7sync_acf_supported_types() {
	return apply_filters(
		'erp7sync_acf_supported_types',
		array( 'text', 'textarea', 'number', 'range', 'select', 'radio', 'button_group', 'true_false', 'date_picker', 'date_time_picker', 'time_picker', 'url', 'email', 'password', 'color_picker' )
	);
}

/**
 * ACF fields attached to products, as key => label.
 *
 * Only field groups whose location rules mention products are considered, so
 * the picker does not list every field on the site.
 *
 * @return array<string,string>
 */
function erp7sync_get_acf_product_fields() {
	if ( ! erp7sync_acf_active() ) {
		return array();
	}
	$cached = get_transient( 'erp7sync_acf_product_fields' );
	if ( is_array( $cached ) ) {
		return $cached;
	}

	$supported = erp7sync_acf_supported_types();
	$fields    = array();

	foreach ( (array) acf_get_field_groups() as $group ) {
		// Location rules are an OR of ANDs; any rule naming a product counts.
		$relevant = false;
		foreach ( (array) ( $group['location'] ?? array() ) as $or_group ) {
			foreach ( (array) $or_group as $rule ) {
				$param = $rule['param'] ?? '';
				$value = (string) ( $rule['value'] ?? '' );
				if ( in_array( $param, array( 'post_type', 'post_taxonomy' ), true )
					&& in_array( $value, array( 'product', 'product_variation' ), true ) ) {
					$relevant = true;
					break 2;
				}
			}
		}
		if ( ! $relevant || ! function_exists( 'acf_get_fields' ) ) {
			continue;
		}
		foreach ( (array) acf_get_fields( $group ) as $field ) {
			$type = $field['type'] ?? '';
			$name = $field['name'] ?? '';
			if ( '' === $name || ! in_array( $type, $supported, true ) ) {
				continue;
			}
			$fields[ $name ] = sprintf(
				/* translators: 1: ACF field label, 2: field type */
				__( '%1$s (%2$s)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				$field['label'] ?? $name,
				$type
			);
		}
	}

	set_transient( 'erp7sync_acf_product_fields', $fields, 10 * MINUTE_IN_SECONDS );
	return $fields;
}

/**
 * Whether product field mapping is available.
 *
 * On for every store: the Field mapping tab shows, and enabled rules apply to
 * product import and export. A site that needs it gone can still switch it off:
 *   add_filter( 'erp7sync_field_mapping_enabled', '__return_false' );
 *
 * When this returns false the tab does not render and no rule is applied to any
 * sync, whatever is stored in the settings.
 *
 * @return bool
 */
function erp7sync_field_mapping_available() {
	/**
	 * Filters whether product field mapping is available.
	 *
	 * @param bool $enabled Whether the feature is switched on. Default true.
	 */
	return (bool) apply_filters( 'erp7sync_field_mapping_enabled', true );
}

/**
 * Whether the older order and customer mapping cards are available.
 *
 * Off: those cards are a separate table-style editor that orders and customers
 * will move off, onto the Field mapping tab, the way products already have. The
 * tab tells users that is coming, so showing the old cards meanwhile would give
 * the same job two different screens. Until then no stored order or customer
 * mapping is applied to any sync.
 *
 * @return bool
 */
function erp7sync_legacy_field_map_available() {
	/**
	 * Filters whether the order and customer mapping cards are available.
	 *
	 * @param bool $enabled Default false.
	 */
	return (bool) apply_filters( 'erp7sync_legacy_field_map_enabled', false );
}

/**
 * The record types that can carry a custom field mapping.
 *
 * Each entry names the Odoo model the picker reads its fields from and the
 * WordPress store the WooCommerce side writes to. Everything else about the
 * feature — the card, the picker, the cache, the save handler — is driven from
 * this one table, so adding a fourth type is a matter of adding a row.
 *
 * @return array<string,array<string,string>>
 */
function erp7sync_field_map_types() {
	return array(
		'product'  => array(
			'model' => 'product.template',
			'store' => 'post',
			'label' => __( 'Products', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		),
		'order'    => array(
			'model' => 'sale.order',
			'store' => 'order',
			'label' => __( 'Orders', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		),
		'customer' => array(
			'model' => 'res.partner',
			'store' => 'user',
			'label' => __( 'Customers', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		),
	);
}

/**
 * Normalises a record type, falling back to products.
 *
 * @param string $type Candidate type.
 * @return string
 */
function erp7sync_field_map_type( $type ) {
	$types = erp7sync_field_map_types();
	return isset( $types[ $type ] ) ? $type : 'product';
}

/**
 * Whether the mapping card has any sync to attach itself to.
 *
 * Mapping only does something when records of this type actually move. With
 * both directions off there is nothing for a mapping to apply to, so the card
 * would be configuring a sync that cannot run — hidden rather than shown as an
 * option that silently does nothing.
 *
 * Saved rows are untouched by this: turn a direction back on and the mapping
 * reappears exactly as it was.
 *
 * @param string $type Record type.
 * @return bool
 */
function erp7sync_field_map_available( $type ) {
	$type = erp7sync_field_map_type( $type );

	if ( ! function_exists( 'erp7sync_flow_enabled' ) ) {
		return true;
	}

	return erp7sync_flow_enabled( $type . '_import' ) || erp7sync_flow_enabled( $type . '_export' );
}

/**
 * Whether custom mapping is switched on for a record type.
 *
 * Off is the default and the safe state: a store that has never opened the card
 * gets exactly the sync behaviour it had before the feature existed. Rows stay
 * saved while the switch is off, so turning it back on restores the mapping
 * rather than asking the merchant to rebuild it.
 *
 * @param string $type Record type.
 * @return bool
 */
function erp7sync_field_map_enabled( $type ) {
	$type     = erp7sync_field_map_type( $type );
	$settings = get_option( 'erp7sync_integration_settings', array() );
	$flags    = ( is_array( $settings ) && isset( $settings['field_map_enabled'] ) && is_array( $settings['field_map_enabled'] ) )
		? $settings['field_map_enabled']
		: array();

	return isset( $flags[ $type ] ) && 'yes' === $flags[ $type ];
}

/**
 * Saved field mappings for one record type, whether or not they are in use.
 *
 * Shape: list of array{ odoo: string, wc: string, source: 'meta'|'acf', direction: 'import'|'export'|'both' }
 *
 * @param string $type Record type.
 * @return array<int,array<string,string>>
 */
function erp7sync_get_field_map( $type = 'product' ) {
	$type     = erp7sync_field_map_type( $type );
	$settings = get_option( 'erp7sync_integration_settings', array() );
	$maps     = ( is_array( $settings ) && isset( $settings['field_map'] ) && is_array( $settings['field_map'] ) )
		? $settings['field_map']
		: array();

	$map = isset( $maps[ $type ] ) && is_array( $maps[ $type ] ) ? $maps[ $type ] : array();

	// Rows saved before mapping was split per record type lived under their own
	// key and were products by definition. Read them so an existing mapping
	// keeps working without the merchant re-entering it.
	if ( empty( $map ) && 'product' === $type && is_array( $settings ) && ! empty( $settings['product_field_map'] ) && is_array( $settings['product_field_map'] ) ) {
		$map = $settings['product_field_map'];
	}

	return array_values( array_filter( $map, 'erp7sync_is_valid_field_map_row' ) );
}

/**
 * Saved product field mappings.
 *
 * @deprecated Use erp7sync_get_field_map( 'product' ).
 * @return array<int,array<string,string>>
 */
function erp7sync_get_product_field_map() {
	return erp7sync_get_field_map( 'product' );
}

/**
 * Whether one mapping row is complete enough to act on.
 *
 * @param mixed $row Candidate row.
 * @return bool
 */
function erp7sync_is_valid_field_map_row( $row ) {
	return is_array( $row )
		&& '' !== trim( (string) ( $row['odoo'] ?? '' ) )
		&& '' !== trim( (string) ( $row['wc'] ?? '' ) );
}

/**
 * Mappings actually in force for one record type and direction.
 *
 * The enable switch is honoured here rather than at each call site, so every
 * sync path goes dark together when a merchant turns mapping off. A call site
 * that filtered rows itself would keep applying them.
 *
 * @param string $type      Record type.
 * @param string $direction 'import' or 'export'.
 * @return array<int,array<string,string>>
 */
function erp7sync_get_field_map_for( $type, $direction ) {
	// Feature gate first: while the order and customer cards are off, no sync
	// path may apply a mapping stored through them.
	if ( ! erp7sync_legacy_field_map_available() ) {
		return array();
	}

	$type = erp7sync_field_map_type( $type );
	if ( ! erp7sync_field_map_enabled( $type ) ) {
		return array();
	}

	$direction = ( 'import' === $direction ) ? 'import' : 'export';
	$types     = erp7sync_field_map_types();
	$model     = $types[ $type ]['model'];

	return array_values( array_filter(
		erp7sync_get_field_map( $type ),
		static function ( $row ) use ( $direction, $model ) {
			// A fixed value is a constant this store sends to Odoo. There is
			// nothing to import into, so it never applies inbound however the
			// row was saved.
			if ( 'fixed' === ( $row['source'] ?? '' ) && 'import' === $direction ) {
				return false;
			}
			// Odoo discards a write to a non-stored field and reports success, so
			// exporting to one is a silent no-op. Refused here as well as in the
			// picker, so a row saved before this rule existed stops wasting a
			// field slot on every sync.
			if ( 'export' === $direction && ! empty( $row['odoo'] ) && ! erp7sync_odoo_field_writable( $model, (string) $row['odoo'] ) ) {
				return false;
			}
			$dir = $row['direction'] ?? 'both';
			return 'both' === $dir || $dir === $direction;
		}
	) );
}

/**
 * Product mappings in force for one direction.
 *
 * @deprecated Use erp7sync_get_field_map_for( 'product', $direction ).
 * @param string $direction 'import' or 'export'.
 * @return array<int,array<string,string>>
 */
function erp7sync_get_product_field_map_for( $direction ) {
	return erp7sync_get_field_map_for( 'product', $direction );
}

/**
 * Read a mapped value off a WooCommerce product, for export.
 *
 * @param int    $product_id Product or variation id.
 * @param string $key        Meta key or ACF field name.
 * @param string $source     'meta' or 'acf'.
 * @return mixed Scalar value, or null when there is nothing to send.
 */
function erp7sync_read_mapped_product_value( $product_id, $key, $source = 'meta' ) {
	return erp7sync_read_mapped_value( 'product', $product_id, $key, $source );
}

/**
 * Read a mapped value off a WooCommerce record, for export.
 *
 * @param string $type      Record type.
 * @param int    $object_id Product, order or user id.
 * @param string $key       Meta key or ACF field name.
 * @param string $source    'meta' or 'acf'.
 * @return mixed Scalar value, or null when there is nothing to send.
 */
function erp7sync_read_mapped_value( $type, $object_id, $key, $source = 'meta' ) {
	$type      = erp7sync_field_map_type( $type );
	$types     = erp7sync_field_map_types();
	$store     = $types[ $type ]['store'];
	$object_id = (int) $object_id;
	$value     = null;

	// A fixed mapping carries its value in the key column: there is no lookup
	// to do, and the same literal goes to Odoo for every record.
	if ( 'fixed' === $source ) {
		return erp7sync_normalise_mapped_value( $key );
	}

	if ( 'acf' === $source && erp7sync_acf_active() ) {
		// ACF addresses users and terms with a prefixed id rather than a bare
		// integer; a bare one would silently read the post with that id.
		$value = get_field( $key, 'user' === $store ? 'user_' . $object_id : $object_id );
	} elseif ( 'order' === $store ) {
		// HPOS keeps order meta out of wp_postmeta, so the CRUD object is the
		// only correct reader — get_post_meta() returns nothing on an HPOS store.
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $object_id ) : null;
		$value = ( $order instanceof WC_Order || $order instanceof WC_Abstract_Order ) ? $order->get_meta( $key, true ) : null;
	} elseif ( 'user' === $store ) {
		$value = get_user_meta( $object_id, $key, true );
	} else {
		$value = get_post_meta( $object_id, $key, true );
	}

	return erp7sync_normalise_mapped_value( $value );
}

/**
 * The Odoo fields a store's mapping fills in for an order, for export.
 *
 * The rows of the older mapping card first, then the Field Mapping rules, which
 * never replace one of those.
 *
 * @param WC_Order $order     Order.
 * @param string[] $reserved  Odoo fields a mapping may not set.
 * @param bool     $is_update The fields go onto an order Odoo already has, so
 *                            the ones marked "only when creating" are left out.
 * @return array<string,mixed> Odoo field => value.
 */
function erp7sync_order_mapped_fields( $order, array $reserved, $is_update = false ) {
	$reserved = array_flip( $reserved );
	$fields   = array();

	foreach ( erp7sync_get_field_map_for( 'order', 'export' ) as $row ) {
		$odoo_field = (string) ( $row['odoo'] ?? '' );
		if ( '' === $odoo_field || isset( $reserved[ $odoo_field ] ) ) {
			continue;
		}
		$value = erp7sync_read_mapped_value( 'order', $order->get_id(), (string) ( $row['wc'] ?? '' ), (string) ( $row['source'] ?? 'meta' ) );
		// null means the store has nothing for this field. Sending it would
		// blank whatever Odoo already holds.
		if ( null !== $value ) {
			$fields[ $odoo_field ] = $value;
		}
	}

	if ( function_exists( 'erp7sync_fm_export_fields' ) ) {
		$fields += array_diff_key( erp7sync_fm_export_fields( $order, 'sale.order', 'order' ), $reserved );
		if ( $is_update ) {
			$fields = array_diff_key( $fields, array_flip( erp7sync_fm_create_only_keys( 'sale.order', 'order' ) ) );
		}
	}

	return $fields;
}

/**
 * Coerces a value into something Odoo will accept on a scalar field.
 *
 * Shared by every source so a fixed "2" and a meta "2" arrive identically —
 * a numeric string becomes a number, an array is joined rather than dropped,
 * and nothing at all becomes null so the caller can skip the field instead of
 * blanking what Odoo already holds.
 *
 * @param mixed $value Raw value.
 * @return mixed|null
 */
function erp7sync_normalise_mapped_value( $value ) {
	if ( is_array( $value ) ) {
		$value = implode( ', ', array_filter( array_map( 'strval', $value ) ) );
	}
	if ( is_bool( $value ) ) {
		return $value;
	}
	if ( null === $value || '' === $value ) {
		return null;
	}
	return is_numeric( $value ) ? $value + 0 : (string) $value;
}

/**
 * Write a mapped value onto a WooCommerce product, for import.
 *
 * @param int    $product_id Product or variation id.
 * @param string $key        Meta key or ACF field name.
 * @param mixed  $value      Value from Odoo.
 * @param string $source     'meta' or 'acf'.
 * @return void
 */
function erp7sync_write_mapped_product_value( $product_id, $key, $value, $source = 'meta' ) {
	erp7sync_write_mapped_value( 'product', $product_id, $key, $value, $source );
}

/**
 * Write a mapped value onto a WooCommerce record, for import.
 *
 * @param string $type      Record type.
 * @param int    $object_id Product, order or user id.
 * @param string $key       Meta key or ACF field name.
 * @param mixed  $value     Value from Odoo.
 * @param string $source    'meta' or 'acf'.
 * @return void
 */
function erp7sync_write_mapped_value( $type, $object_id, $key, $value, $source = 'meta' ) {
	$type      = erp7sync_field_map_type( $type );
	$types     = erp7sync_field_map_types();
	$store     = $types[ $type ]['store'];
	$object_id = (int) $object_id;

	// A fixed value is a constant sent to Odoo; there is no WooCommerce field
	// behind it to write into. Guarded here as well as in the import filter so
	// a hand-edited setting cannot create meta named after a literal.
	if ( 'fixed' === $source ) {
		return;
	}

	// Odoo sends false for an empty field of any type; storing that literal
	// would put "0" in a text field on the storefront.
	if ( false === $value || null === $value ) {
		$value = '';
	}
	if ( is_array( $value ) ) {
		// many2one arrives as [id, "Display name"]; the name is what a store wants.
		$value = isset( $value[1] ) ? (string) $value[1] : implode( ', ', array_map( 'strval', $value ) );
	}

	if ( 'acf' === $source && erp7sync_acf_active() ) {
		update_field( $key, $value, 'user' === $store ? 'user_' . $object_id : $object_id );
		return;
	}

	if ( 'order' === $store ) {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $object_id ) : null;
		if ( $order instanceof WC_Order || $order instanceof WC_Abstract_Order ) {
			$order->update_meta_data( $key, $value );
			$order->save_meta_data();
		}
		return;
	}

	if ( 'user' === $store ) {
		update_user_meta( $object_id, $key, $value );
		return;
	}

	update_post_meta( $object_id, $key, $value );
}

/**
 * Odoo product.template fields available for mapping, as name => label.
 *
 * Read from Odoo with fields_get and cached, so the picker shows real fields
 * rather than a hardcoded list. fields_get reports the model as the installed
 * modules have actually built it, so whatever Sales, Inventory, eCommerce,
 * Studio or a third-party module contributed to product.template on that
 * database is in the answer — including a store's own x_studio_* fields — and
 * fields belonging to uninstalled modules are absent rather than offered and
 * then rejected at sync time.
 *
 * Cached for 24 hours — the same lifetime as every other Odoo dataset — and
 * against the connection it was read from. Installing a module in Odoo is the
 * case where the cache is wrong before it expires, so the mapping card carries
 * a refresh button that passes $force.
 *
 * @param bool $force Bypass the cache.
 * @return array<string,string> Empty when Odoo cannot be reached; the UI then
 *                              falls back to typing the field name.
 */
function erp7sync_get_odoo_product_fields( $force = false ) {
	return erp7sync_get_odoo_fields( 'product.template', $force );
}

/**
 * Odoo fields on one model, available for mapping, as name => label.
 *
 * @param string $model Odoo model, e.g. product.template or sale.order.
 * @param bool   $force Bypass the cache.
 * @return array<string,string>
 */
function erp7sync_get_odoo_fields( $model = 'product.template', $force = false ) {
	$model       = (string) $model;
	$cache_key   = erp7sync_odoo_fields_cache_key( $model );
	$fingerprint = erp7sync_odoo_connection_fingerprint();

	if ( ! $force ) {
		$cached = get_transient( $cache_key );
		// Tied to the connection it was read from. A field list belonging to a
		// different Odoo instance is worse than no list at all: it offers fields
		// that do not exist on the store now connected, and a mapping saved
		// against one of them fails silently at sync time.
		if ( is_array( $cached ) && isset( $cached['fingerprint'], $cached['fields'] )
			&& $cached['fingerprint'] === $fingerprint
			&& is_array( $cached['fields'] ) ) {
			return $cached['fields'];
		}
	}
	if ( ! function_exists( 'erp7sync_make_api_json2' ) ) {
		return array();
	}

	$api = erp7sync_make_api_json2();
	if ( ! is_object( $api ) || ! method_exists( $api, 'call_method' ) ) {
		return array();
	}

	$result = $api->call_method(
		$model,
		'fields_get',
		array( array(), array( 'attributes' => array( 'string', 'type', 'readonly', 'store', 'relation' ) ) )
	);
	if ( is_wp_error( $result ) || ! is_array( $result ) ) {
		return array();
	}

	// Scalar types only. relation/binary fields need their own handling and are
	// left out rather than offered and mis-written.
	$allowed  = array( 'char', 'text', 'html', 'integer', 'float', 'monetary', 'boolean', 'date', 'datetime', 'selection', 'many2one' );
	$fields   = array();
	$writable = array();
	$types     = array();
	$binary    = array();
	$many2many = array();
	foreach ( $result as $name => $meta ) {
		$type = is_array( $meta ) ? ( $meta['type'] ?? '' ) : '';
		if ( ! in_array( $type, $allowed, true ) ) {
			// Binary fields are kept apart for product media mapping rules. The
			// resized copies Odoo computes from image_1920 are left out: nobody
			// uploads those, and writing one is discarded.
			if ( 'binary' === $type && ! preg_match( '/^image_(1024|512|256|128)$/', (string) $name ) ) {
				$binary[ (string) $name ] = is_array( $meta ) ? ( $meta['string'] ?? $name ) : $name;
			}
			// Many2many fields are kept apart too, for the Extra Category Field
			// box: a merchant should be able to pick the field holding their
			// other categories out of the ones their own Odoo has, rather than
			// knowing its technical name. They are still not offered as mapping
			// rules, for the reason above - the mapper writes a value, and a
			// many2many is a set of records.
			if ( 'many2many' === $type ) {
				$many2many[ (string) $name ] = array(
					'label'    => is_array( $meta ) ? ( $meta['string'] ?? $name ) : $name,
					'relation' => is_array( $meta ) ? (string) ( $meta['relation'] ?? '' ) : '',
				);
			}
			continue;
		}
		$types[ (string) $name ] = $type;
		// Just the human label. The type still decides what is offered at all
		// (see $allowed above), but neither it nor the read-only flag is shown:
		// the option already carries the technical name, and the annotations
		// were noise next to 90 entries.
		$fields[ (string) $name ] = is_array( $meta ) ? ( $meta['string'] ?? $name ) : $name;

		// Not writable means computed with no way back: NOT stored, AND readonly.
		// Odoo accepts a write to such a field, returns true and discards it, so
		// an export mapped to one fails silently and looks like a sync bug.
		//
		// Both flags are needed. store=false alone is wrong: `barcode` is a
		// related field on product.template — unstored, but writable, because
		// the write passes through to the variant (verified against live Odoo).
		// readonly=true alone is also wrong: it is a UI attribute, and the ORM
		// happily writes stored readonly fields.
		$erp7sync_unstored = is_array( $meta ) && array_key_exists( 'store', $meta ) && false === $meta['store'];
		$erp7sync_readonly = is_array( $meta ) && ! empty( $meta['readonly'] );
		$writable[ (string) $name ] = ! ( $erp7sync_unstored && $erp7sync_readonly );
	}
	ksort( $fields );

	$areas = erp7sync_read_odoo_field_areas( $api, $fields, $model );

	// Drop everything outside the mappable areas. Only when Odoo actually told
	// us who declares what — with no attribution the safe move is to offer the
	// full list rather than guess and hide fields the store needs.
	if ( ! empty( $areas ) ) {
		$allowed = erp7sync_odoo_allowed_field_areas();
		foreach ( $fields as $erp7sync_fname => $erp7sync_unused ) {
			$area = isset( $areas[ $erp7sync_fname ] ) ? $areas[ $erp7sync_fname ] : '';
			if ( '' === $area || ! in_array( $area, $allowed, true ) ) {
				unset( $fields[ $erp7sync_fname ], $areas[ $erp7sync_fname ] );
			}
		}
	}

	if ( ! empty( $fields ) ) {
		// Same 24 hours as every other Odoo dataset, read from the cache manager
		// so the two cannot drift apart. A product model's fields change when
		// someone installs a module, not on a schedule, so a short TTL bought
		// nothing: the refresh button and the connection fingerprint are what
		// actually keep this honest.
		$lifetime = class_exists( 'ERP7Sync_Cache_Manager' ) ? ERP7Sync_Cache_Manager::CACHE_EXPIRATION : DAY_IN_SECONDS;

		set_transient(
			$cache_key,
			array(
				'fingerprint' => $fingerprint,
				'fields'      => $fields,
				'areas'       => $areas,
				'writable'    => array_intersect_key( $writable, $fields ),
				'types'       => array_intersect_key( $types, $fields ),
				'binary'      => $binary,
				'many2many'   => $many2many,
			),
			$lifetime
		);
	}
	return $fields;
}

/**
 * Asks Odoo which module declares each product field, as name => group label.
 *
 * ir.model.fields carries the module attribution that fields_get does not, so
 * this is one extra read on a cache miss to turn a flat 117-entry dropdown into
 * grouped one. Failure is not fatal: an empty result means the picker renders
 * ungrouped, which is exactly how it behaved before.
 *
 * @param object               $api    Live JSON-2 client.
 * @param array<string,string> $fields Fields already accepted for mapping.
 * @return array<string,string>
 */
function erp7sync_read_odoo_field_areas( $api, $fields, $model = 'product.template' ) {
	if ( ! is_object( $api ) || ! method_exists( $api, 'call_method' ) || empty( $fields ) ) {
		return array();
	}

	$rows = $api->call_method(
		'ir.model.fields',
		'search_read',
		array(
			array( array( 'model', '=', (string) $model ) ),
			array( 'name', 'modules' ),
		)
	);

	if ( is_wp_error( $rows ) || ! is_array( $rows ) ) {
		return array();
	}

	$areas = array();
	foreach ( $rows as $row ) {
		if ( ! is_array( $row ) || empty( $row['name'] ) ) {
			continue;
		}
		$name = (string) $row['name'];
		if ( ! isset( $fields[ $name ] ) ) {
			continue;
		}
		$modules = isset( $row['modules'] ) && is_string( $row['modules'] ) ? $row['modules'] : '';
		$areas[ $name ] = erp7sync_odoo_field_area( $name, $modules, $model );
	}

	return $areas;
}

/**
 * Odoo product fields arranged into groups, ready for <optgroup> rendering.
 *
 * Returns group label => ( field name => field label ). Groups run in the order
 * a merchant is likeliest to want them, with System last. When Odoo could not
 * supply module attribution every field lands in one unnamed group, so a caller
 * can render the same markup either way.
 *
 * @param bool $force Bypass the cache.
 * @return array<string,array<string,string>>
 */
function erp7sync_get_odoo_product_field_groups( $force = false ) {
	return erp7sync_get_odoo_field_groups( 'product.template', $force );
}

/**
 * Odoo fields on one model, arranged into groups for <optgroup> rendering.
 *
 * @param string $model Odoo model.
 * @param bool   $force Bypass the cache.
 * @return array<string,array<string,string>>
 */
function erp7sync_get_odoo_field_groups( $model = 'product.template', $force = false ) {
	$fields = erp7sync_get_odoo_fields( $model, $force );
	if ( empty( $fields ) ) {
		return array();
	}

	$cached = get_transient( erp7sync_odoo_fields_cache_key( $model ) );
	$areas  = ( is_array( $cached ) && isset( $cached['areas'] ) && is_array( $cached['areas'] ) ) ? $cached['areas'] : array();

	if ( empty( $areas ) ) {
		return array( '' => $fields );
	}

	$grouped = array();
	foreach ( $fields as $name => $label ) {
		// A field Odoo did not attribute still has to appear somewhere.
		$group = isset( $areas[ $name ] ) ? $areas[ $name ] : __( 'Other', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		$grouped[ $group ][ $name ] = $label;
	}

	$home      = erp7sync_odoo_model_home( $model );
	$preferred = array(
		__( 'Custom fields', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		$home['label'],
		__( 'Product', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		__( 'Sales', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		__( 'Inventory', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		__( 'eCommerce', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		__( 'Purchase', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		__( 'Accounting', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		__( 'Manufacturing', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		__( 'Point of Sale', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
	);
	$last = array(
		__( 'Other', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		__( 'System', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
	);

	$ordered = array();
	foreach ( $preferred as $group ) {
		if ( isset( $grouped[ $group ] ) ) {
			$ordered[ $group ] = $grouped[ $group ];
			unset( $grouped[ $group ] );
		}
	}

	// Whatever is left is a module this build does not know by name — alphabetical
	// keeps it findable, and it sits above the two catch-alls.
	$tail = array();
	foreach ( $last as $group ) {
		if ( isset( $grouped[ $group ] ) ) {
			$tail[ $group ] = $grouped[ $group ];
			unset( $grouped[ $group ] );
		}
	}
	ksort( $grouped );

	return $ordered + $grouped + $tail;
}

/**
 * The modules that define a model itself, and what to call their fields.
 *
 * Every model has a handful of modules that simply *are* that model — product
 * for product.template, sale for sale.order, base and contacts for res.partner.
 * Without this, one shared module map labels a customer's own fields "Product"
 * because res.partner is declared in base, which is nonsense on the screen.
 *
 * @param string $model Odoo model.
 * @return array{label:string,modules:string[]}
 */
function erp7sync_odoo_model_home( $model ) {
	$homes = array(
		'product.template' => array(
			'label'   => __( 'Product', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'modules' => array( 'product', 'uom', 'base' ),
		),
		'sale.order'       => array(
			'label'   => __( 'Order', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'modules' => array( 'sale', 'sale_stock', 'sale_project', 'sale_planning', 'base' ),
		),
		'res.partner'      => array(
			'label'   => __( 'Customer', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'modules' => array( 'base', 'contacts', 'crm' ),
		),
	);

	return isset( $homes[ $model ] )
		? $homes[ $model ]
		: array(
			'label'   => __( 'Fields', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'modules' => array( 'base' ),
		);
}

/**
 * The only field areas offered for mapping.
 *
 * product.template carries a lot that has no business in a WooCommerce field
 * map — accounting properties, localisation fields, and the mail/activity
 * mixin every Odoo model inherits. Restricting the picker to what a store
 * actually syncs keeps it short enough to read.
 *
 * "Custom fields" is on the list because a store's own Studio fields are the
 * main reason this feature exists. Filterable so an integrator can re-admit an
 * area (or a third-party module's own group) without patching the plugin.
 *
 * @return string[]
 */
function erp7sync_odoo_allowed_field_areas() {
	$allowed = array(
		__( 'Custom fields', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		__( 'Product', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		__( 'Order', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		__( 'Customer', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		__( 'Sales', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		__( 'Inventory', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		// Website Sale describes the storefront side of a product — exactly the
		// data a WooCommerce store syncs — so it belongs here whenever the store
		// has the module. Absent that module Odoo declares none of these fields
		// and the group simply never appears.
		__( 'eCommerce', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
	);

	/**
	 * Filters which Odoo field areas may be mapped.
	 *
	 * @param string[] $allowed Group labels offered in the field picker.
	 */
	return (array) apply_filters( 'erp7sync_odoo_allowed_field_areas', $allowed );
}

/**
 * Which functional area an Odoo product field belongs to.
 *
 * Odoo attributes every field to the module(s) that declare it, which is the
 * honest grouping — but raw technical module names ("sale_project",
 * "stock_account") are not what a merchant is looking for. Known modules are
 * folded into the area a merchant would look under; anything unrecognised keeps
 * its module name, so a third-party or industry module gets its own group
 * rather than being dumped into a catch-all.
 *
 * A field declared by several modules is filed under the most specific one:
 * nearly everything on product.template also lists "product", so preferring it
 * would collapse most of the list into one group.
 *
 * @param string $field_name Technical field name.
 * @param string $modules    Comma-separated module list from ir.model.fields.
 * @param string $model      Odoo model the field belongs to.
 * @return string Group label.
 */
function erp7sync_odoo_field_area( $field_name, $modules, $model = 'product.template' ) {
	// The mail/activity mixin is inherited by almost every Odoo model, so these
	// land under "product" despite having nothing to do with products. Caught by
	// name first, and sorted last, so they stop crowding the top of the picker.
	$system_prefixes = array( 'activity_', 'message_', 'my_activity_', 'website_message_', 'rating_', 'access_' );
	foreach ( $system_prefixes as $prefix ) {
		if ( 0 === strpos( $field_name, $prefix ) ) {
			return __( 'System', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		}
	}

	// ORM plumbing every Odoo model carries. Odoo attributes these to whichever
	// modules touch the model, so they read as ordinary product fields, but the
	// record id and audit stamps are not data a store maps.
	$system_fields = array( 'id', 'display_name', 'create_uid', 'create_date', 'write_uid', 'write_date', '__last_update', 'has_message' );
	if ( in_array( $field_name, $system_fields, true ) ) {
		return __( 'System', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
	}

	// Studio and hand-added fields are the ones a merchant most often came here
	// for, so they get their own group regardless of declaring module.
	if ( 0 === strpos( $field_name, 'x_' ) ) {
		return __( 'Custom fields', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
	}

	$areas = array(
		'website_sale'    => __( 'eCommerce', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'website'         => __( 'eCommerce', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'stock'           => __( 'Inventory', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'stock_account'   => __( 'Inventory', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'purchase'        => __( 'Purchase', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'sale'            => __( 'Sales', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'sale_stock'      => __( 'Sales', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'sale_project'    => __( 'Sales', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'sale_planning'   => __( 'Sales', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'account'         => __( 'Accounting', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'contacts'        => __( 'Customer', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'crm'             => __( 'Customer', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'mrp'             => __( 'Manufacturing', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'point_of_sale'   => __( 'Point of Sale', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'uom'             => __( 'Product', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'product'         => __( 'Product', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'base'            => __( 'Product', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'mail'            => __( 'System', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'calendar'        => __( 'System', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'sms'             => __( 'System', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'rating'          => __( 'System', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'documents'       => __( 'System', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
	);

	$home = erp7sync_odoo_model_home( $model );

	// Most specific wins. "product" sits near the bottom because it declares the
	// model itself and would otherwise absorb almost everything.
	$rank = array(
		__( 'eCommerce', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		__( 'Manufacturing', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		__( 'Point of Sale', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		__( 'Inventory', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		__( 'Purchase', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		__( 'Sales', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		__( 'Accounting', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		$home['label'],
		__( 'Product', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		__( 'System', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
	);

	$modules = is_string( $modules ) ? $modules : '';
	$found   = array();
	$unknown = '';

	foreach ( array_filter( array_map( 'trim', explode( ',', $modules ) ) ) as $module ) {
		if ( in_array( $module, $home['modules'], true ) ) {
			$found[] = $home['label'];
			continue;
		}
		if ( isset( $areas[ $module ] ) ) {
			$found[] = $areas[ $module ];
			continue;
		}
		// An unrecognised module keeps its own name, prettified. First one wins.
		if ( '' === $unknown ) {
			$unknown = ucwords( str_replace( '_', ' ', $module ) );
		}
	}

	$ranked = array();
	foreach ( $rank as $area ) {
		if ( in_array( $area, $found, true ) ) {
			$ranked[] = $area;
		}
	}

	// Prefer an area that can actually be mapped, ahead of both "most specific"
	// and any third-party name. Odoo's own `description` and `description_sale`
	// are declared by product AND website_sale, so ranking eCommerce higher
	// silently deleted two ordinary product fields from the picker the moment
	// the eCommerce module was installed — an unrelated install must not shrink
	// what a store can map.
	$allowed = erp7sync_odoo_allowed_field_areas();
	foreach ( $ranked as $area ) {
		if ( in_array( $area, $allowed, true ) ) {
			return $area;
		}
	}

	// Nothing mappable claims it. A named third-party module is still more
	// informative than "Product" for a field only that module declares.
	if ( '' !== $unknown ) {
		return $unknown;
	}

	if ( ! empty( $ranked ) ) {
		return $ranked[0];
	}

	return __( 'Other', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
}

/**
 * Which of a model's offered fields can actually receive a write.
 *
 * Returns field name => bool. An unknown field is treated as writable: the map
 * is a refinement, and a missing entry must not silently disable a mapping that
 * was working.
 *
 * @param string $model Odoo model.
 * @return array<string,bool>
 */
function erp7sync_get_odoo_field_writability( $model = 'product.template' ) {
	erp7sync_get_odoo_fields( $model );
	$cached = get_transient( erp7sync_odoo_fields_cache_key( $model ) );

	return ( is_array( $cached ) && isset( $cached['writable'] ) && is_array( $cached['writable'] ) )
		? $cached['writable']
		: array();
}

/**
 * Whether one Odoo field can be exported to.
 *
 * @param string $model Odoo model.
 * @param string $field Technical field name.
 * @return bool
 */
function erp7sync_odoo_field_writable( $model, $field ) {
	$map = erp7sync_get_odoo_field_writability( $model );
	return ! array_key_exists( $field, $map ) || (bool) $map[ $field ];
}

/**
 * Identifies the Odoo instance the cached field list was read from.
 *
 * Everything that decides which Odoo answers a call: the server URL and the
 * database on it, plus the connector endpoint and the domain it authenticates
 * this store as. Change any of them and the cached list is stale by definition,
 * whatever its age says — two databases on one Odoo server routinely differ in
 * which modules are installed.
 *
 * @return string
 */
function erp7sync_odoo_connection_fingerprint() {
	if ( ! function_exists( 'erp7sync_get_setting' ) ) {
		return 'unknown';
	}

	$parts = array(
		untrailingslashit( trim( (string) erp7sync_get_setting( 'odoo_url', '' ) ) ),
		trim( (string) erp7sync_get_setting( 'odoo_database', '' ) ),
		untrailingslashit( trim( (string) erp7sync_get_setting( 'api_url', '' ) ) ),
		trim( (string) erp7sync_get_setting( 'domain', '' ) ),
	);

	return md5( implode( '|', $parts ) );
}

/**
 * Drops the cached Odoo and ACF product field lists.
 *
 * Called when the field list can no longer be trusted: an explicit refresh, a
 * cache clear, or a connection change. Cheap to call — the next read re-fetches.
 *
 * @return void
 */
function erp7sync_flush_product_field_caches() {
	foreach ( erp7sync_field_map_types() as $erp7sync_type ) {
		delete_transient( erp7sync_odoo_fields_cache_key( $erp7sync_type['model'] ) );
	}
	// The pre-split key, so an upgrade does not strand the old entry.
	delete_transient( 'erp7sync_odoo_product_fields' );
	delete_transient( 'erp7sync_acf_product_fields' );
}

/**
 * Transient key holding one Odoo model's field list.
 *
 * product.template keeps its original key so an existing cache survives the
 * upgrade; anything else is hashed, because a model name contains a dot and is
 * not bounded the way a hand-written key is.
 *
 * @param string $model Odoo model.
 * @return string
 */
function erp7sync_odoo_fields_cache_key( $model ) {
	$model = (string) $model;
	if ( 'product.template' === $model || '' === $model ) {
		return 'erp7sync_odoo_product_fields';
	}
	return 'erp7sync_odoo_fields_' . md5( $model );
}

/**
 * How deep we are inside an inbound write from Odoo that saves products.
 *
 * Saving a product fires woocommerce_update_product, and the product export
 * listens there. During an inventory or price sync that sends the figures just
 * read from Odoo straight back to it: the sync writes the available quantity
 * (on hand minus reserved) into WooCommerce, the export writes that into Odoo
 * as on hand, and every run takes the reserved quantity off again. One test
 * run rewrote 118 Odoo stock records this way.
 *
 * A depth counter rather than a flag, so nested applies unwind correctly.
 *
 * @param int $delta 1 to enter, -1 to leave, 0 to read.
 * @return int Current depth.
 */
function erp7sync_inbound_product_write_depth( $delta = 0 ) {
	static $depth = 0;
	$depth = max( 0, $depth + (int) $delta );
	return $depth;
}

/**
 * Run a callback with the product export switched off for its saves.
 *
 * @param callable $callback Work that saves products with data from Odoo.
 * @return mixed The callback's return value.
 */
function erp7sync_without_product_export( callable $callback ) {
	erp7sync_inbound_product_write_depth( 1 );
	try {
		return $callback();
	} finally {
		erp7sync_inbound_product_write_depth( -1 );
	}
}

/**
 * Whether product saves right now carry data that came from Odoo.
 *
 * @return bool
 */
function erp7sync_product_export_suppressed() {
	return erp7sync_inbound_product_write_depth() > 0;
}

/**
 * Depth of refund writes that carry a credit note from Odoo.
 *
 * Same shape as erp7sync_inbound_product_write_depth(), for the same reason:
 * wc_create_refund() fires woocommerce_order_refunded synchronously, so the
 * refund export runs before the importer has had a chance to mark the refund
 * as one it created.
 *
 * @param int $delta +1 on the way in, -1 on the way out.
 * @return int
 */
function erp7sync_inbound_refund_write_depth( $delta = 0 ) {
	static $depth = 0;
	$depth = max( 0, $depth + (int) $delta );
	return $depth;
}

/**
 * Run a callback with the refund export switched off for its writes.
 *
 * @param callable $callback Work that creates refunds from Odoo credit notes.
 * @return mixed The callback's return value.
 */
function erp7sync_without_refund_export( callable $callback ) {
	erp7sync_inbound_refund_write_depth( 1 );
	try {
		return $callback();
	} finally {
		erp7sync_inbound_refund_write_depth( -1 );
	}
}

/**
 * Whether the refund being written right now came from Odoo.
 *
 * @return bool
 */
function erp7sync_refund_export_suppressed() {
	return erp7sync_inbound_refund_write_depth() > 0;
}

/**
 * Raise the execution time limit, where the host allows it.
 *
 * set_time_limit() and ini_set() sit in disable_functions on plenty of shared
 * hosts. To PHP 8 a disabled function is an UNDEFINED one, and `@` suppresses
 * diagnostics, not Errors — so `@set_time_limit( 300 )` is a fatal on those
 * hosts rather than the no-op it looks like.
 *
 * @param int $seconds Seconds to allow (0 for no limit).
 * @return void
 */
function erp7sync_set_time_limit( $seconds ) {
	$seconds = (int) $seconds;

	if ( function_exists( 'set_time_limit' ) ) {
		// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Long-running sync work needs more than the default.
		@set_time_limit( $seconds );
	}

	if ( function_exists( 'ini_set' ) ) {
		// phpcs:ignore WordPress.PHP.IniSet.Risky -- Same reason, and only where the host permits it.
		@ini_set( 'max_execution_time', (string) $seconds );
	}
}

/**
 * Categories the merchant has excluded from product import.
 *
 * The Product Sync form saves this into the unified settings option, and for a
 * long time three readers went looking for a standalone
 * `erp7sync_product_import_exclude_categories` option that save_unified_settings()
 * explicitly never writes ("Save ONLY to unified option key"). The screen showed
 * the merchant's selection back to them while every import ignored it — so a
 * store that excluded all but one category still imported its whole catalogue,
 * and "Update existing products" then rewrote products the merchant had
 * deliberately kept out.
 *
 * The legacy option is still read as a fallback: a store that set its exclusions
 * before the unified migration has them there and nowhere else.
 *
 * @return int[] Odoo category ids, empty when nothing is excluded.
 */
function erp7sync_product_import_excluded_categories() {
	$excluded = erp7sync_get_setting( 'product_import_exclude_categories', array() );

	if ( empty( $excluded ) ) {
		$excluded = get_option( 'erp7sync_product_import_exclude_categories', array() );
	}

	if ( ! is_array( $excluded ) ) {
		return array();
	}

	// Ints throughout: the per-product guard compares with strict in_array(), and
	// a list of numeric strings would quietly match nothing there.
	$excluded = array_values( array_unique( array_map( 'absint', $excluded ) ) );

	return array_filter( $excluded );
}

/**
 * The Odoo search condition for those categories, ready to append.
 *
 * Returned in the tuple shape; normalize_product_import_conditions() accepts
 * both shapes and preserves the operator, so `not in` survives to Odoo.
 *
 * @return array[] Zero or one condition.
 */
function erp7sync_product_import_exclude_conditions() {
	$conditions = array();

	$categories = erp7sync_product_import_excluded_categories();
	if ( ! empty( $categories ) ) {
		$conditions[] = array( 'categ_id', 'not in', $categories );
	}

	// Named templates, for the products a category cannot describe: the sample
	// that must never reach the shop, the kit that is assembled in Odoo only.
	$templates = erp7sync_product_import_excluded_template_ids();
	if ( ! empty( $templates ) ) {
		$conditions[] = array( 'id', 'not in', $templates );
	}

	// And by tag. Written as NOT(has one of these tags), never as
	// ('product_tag_ids.name', 'not in', …).
	//
	// A negative operator on a to-many relation is one of Odoo's sharper edges:
	// it reads as "has a tag, and that tag is not one of these", so a product
	// with no tags at all fails it and is excluded too. Measured against a real
	// Odoo with three templates, one of them tagged:
	//
	//   ('product_tag_ids.name', 'not in', ['Clearance'])  ->  0 templates
	//   '!', ('product_tag_ids.name', 'in', ['Clearance'])  ->  2 templates
	//
	// The first would have emptied the catalogue for any store that used this.
	// Odoo walks the relation itself from the name, so neither form needs a
	// lookup of tag ids before the search is built.
	$tags = erp7sync_product_excluded_tags( 'import' );
	if ( ! empty( $tags ) ) {
		$conditions[] = '!';
		$conditions[] = array( 'product_tag_ids.name', 'in', array_values( $tags ) );
	}

	return $conditions;
}

/**
 * A string safe to send to Odoo as a field name, or '' when it is not one.
 *
 * The name is typed by a merchant and goes straight into a domain, so it has
 * to look like an Odoo field and nothing else. Odoo's own rule: lower case,
 * starting with a letter, then letters, digits and underscores — which is what
 * both a hand-written field and a Studio one (x_studio_…) look like.
 *
 * Anything else reads as "not set" rather than being cleaned up into something
 * the merchant did not type. Guessing at a name and asking Odoo for it is how
 * a search gets refused and a whole import lost.
 *
 * @param mixed $raw Candidate name.
 * @return string
 */
function erp7sync_odoo_field_name( $raw ) {
	$raw = is_string( $raw ) ? trim( $raw ) : '';

	return preg_match( '/^[a-z][a-z0-9_]*$/', $raw ) ? $raw : '';
}

/**
 * The Odoo field a template must have set before the import takes it.
 *
 * Free text, because the field belongs to the merchant's own Odoo: it is a
 * boolean they added themselves to say a product is finished enough for the
 * website. Empty on every store that has not set one, which is what keeps an
 * upgrade from changing what anybody imports.
 *
 * @return string Field name, or '' when the store imports everything.
 */
function erp7sync_product_import_ready_field() {
	$raw = erp7sync_get_setting( 'product_import_ready_field', '' );
	if ( '' === $raw || null === $raw ) {
		$raw = get_option( 'erp7sync_product_import_ready_field', '' );
	}

	return erp7sync_odoo_field_name( $raw );
}

/**
 * Whether product.template in this Odoo has a field, as far as we can tell.
 *
 * Three answers, not two: a field Odoo does not have fails the entire search
 * it appears in, so "we could not ask" has to be distinguishable from "it is
 * not there". Asked once and kept for twelve hours — this is consulted on
 * every import run, and the answer does not change between them.
 *
 * Asked of Odoo directly rather than of erp7sync_get_odoo_fields(): that cache
 * is a filtered subset, and a field missing from it is not a field missing
 * from Odoo.
 *
 * @param string $field Field name.
 * @return bool|null True present, false absent, null unknown.
 */
function erp7sync_odoo_has_product_template_field( $field ) {
	$field = erp7sync_odoo_field_name( $field );
	if ( '' === $field ) {
		return null;
	}

	$key    = 'erp7sync_tpl_field_' . md5( $field );
	$cached = get_transient( $key );
	if ( false !== $cached ) {
		return 'yes' === $cached;
	}

	$api = function_exists( 'erp7sync_make_api_json2' ) ? erp7sync_make_api_json2() : null;
	if ( ! $api || ! is_callable( array( $api, 'call_method' ) ) ) {
		return null;
	}

	$result = $api->call_method( 'product.template', 'fields_get', array( array( $field ), array( 'type' ) ) );

	if ( is_wp_error( $result ) ) {
		// Unknown, and deliberately not cached: remembering a timeout for
		// twelve hours as "this field is gone" would stop a store importing
		// anything for half a day over a network blip.
		return null;
	}

	$has = is_array( $result ) && isset( $result[ $field ] );
	set_transient( $key, $has ? 'yes' : 'no', 12 * HOUR_IN_SECONDS );

	return $has;
}

/**
 * The condition that keeps unfinished products off the website.
 *
 * Everything else about narrowing an import is an exclusion — a category, a
 * template id, a tag — and none of those describe "this product is ready".
 * Stores answer that with a boolean of their own, and this reads it.
 *
 * @return array Odoo domain terms; empty when the store imports everything.
 */
function erp7sync_product_import_include_conditions() {
	$field = erp7sync_product_import_ready_field();
	if ( '' === $field ) {
		return array();
	}

	// The name is checked against Odoo when it is saved, so a field that is
	// missing now was removed afterwards. Importing everything instead would
	// publish the drafts this setting exists to hold back — on a live shop,
	// with placeholder prices — so the run brings back nothing and says why.
	// Unknown is not absent: a failed check trusts the saved name and lets
	// Odoo refuse the search itself, loudly, if the field really has gone.
	if ( false === erp7sync_odoo_has_product_template_field( $field ) ) {
		if ( class_exists( 'ERP7Sync_Logger' ) ) {
			$logger = new ERP7Sync_Logger();
			$logger->error(
				sprintf(
					/* translators: %s: Odoo field name saved in the settings */
					erp7sync_log_text( 'Product import stopped: Odoo has no field "%s" on product.template any more. It is the field named under "Only import products marked ready in Odoo", so nothing was imported rather than importing products that were being held back. Clear that setting, or add the field back in Odoo.' ),
					$field
				),
				'product'
			);
		}

		return array( array( 'id', '=', 0 ) );
	}

	return array( array( $field, '=', true ) );
}

/**
 * The ready field each product read must ask Odoo for, or '' for none.
 *
 * The search above decides which templates a run lists, but a run takes a
 * while to work through its list, and a product unticked in the meantime was
 * imported anyway. Reading the field with the product lets the importer judge
 * it again at the moment it writes. Left out when Odoo has said the field is
 * gone, because a field Odoo does not have fails the whole read it is in.
 *
 * @return string
 */
function erp7sync_product_import_ready_field_to_read() {
	$field = erp7sync_product_import_ready_field();
	if ( '' === $field || false === erp7sync_odoo_has_product_template_field( $field ) ) {
		return '';
	}

	return $field;
}

/**
 * Whether a product read from Odoo says it is not ready for the website.
 *
 * Only a payload that carries the field can say so. One without it, from a
 * connector that predates asking for it, was chosen by the run's search and
 * imports as it always has.
 *
 * @param array $odoo_product_data Template data from Odoo.
 * @return bool
 */
function erp7sync_product_import_marked_not_ready( $odoo_product_data ) {
	$field = erp7sync_product_import_ready_field();
	if ( '' === $field || ! is_array( $odoo_product_data ) || ! array_key_exists( $field, $odoo_product_data ) ) {
		return false;
	}

	return empty( $odoo_product_data[ $field ] );
}

/**
 * Whether product tags travel in this direction.
 *
 * Off by default, both ways. Tags are the one taxonomy a store is most likely
 * to curate for its own shop — "summer", "gift idea", "staff pick" — and an
 * import that assumed otherwise would overwrite that from an Odoo field most
 * merchants have never filled in.
 *
 * @param string $direction 'import' or 'export'.
 * @return bool
 */
function erp7sync_product_tag_sync_enabled( $direction ) {
	$key = ( 'export' === $direction ) ? 'product_export_tags' : 'product_import_tags';

	return 'yes' === erp7sync_get_setting( $key, 'no' );
}

/**
 * Whether WooCommerce should stop counting stock and let Odoo decide availability.
 *
 * WooCommerce decrements stock on every order while Odoo is the master of it.
 * Between syncs the shop's number drifts from Odoo's and the shop wins, so a
 * figure nobody in the warehouse recognises can sit on the product page for an
 * hour. With this on the shop never counts: products are untracked, and whether
 * they can be bought comes only from Odoo's quantity, written as a stock status
 * on each sync.
 *
 * The cost is real and the settings page says so: an untracked product cannot
 * be prevented from overselling between syncs, because nothing is counting.
 *
 * Off by default, and ignored while "Override Manage Stock" is on — that one
 * forces tracking, so the two would fight over every product.
 *
 * @return bool
 */
function erp7sync_stock_untracked_mode() {
	if ( 'yes' === erp7sync_get_setting( 'stock_override_manage_stock', 'no' ) ) {
		return false;
	}

	return 'yes' === erp7sync_get_setting( 'stock_let_odoo_decide', 'no' );
}

/**
 * Whether products that are not live should travel in this direction.
 *
 * Off by default, both ways. An Odoo product is archived to get it out of the
 * way; a WooCommerce product is a draft because nobody has finished it. Neither
 * is normally something the other system wants, and a store that turned this on
 * by accident would find its catalogue doubled by things it had deliberately
 * put aside.
 *
 * @param string $direction 'import' or 'export'.
 * @return bool
 */
function erp7sync_sync_inactive_products( $direction ) {
	$key = ( 'export' === $direction ) ? 'product_export_inactive' : 'product_import_inactive';

	return 'yes' === erp7sync_get_setting( $key, 'no' );
}

/**
 * The `active` term the product import search should carry.
 *
 * Odoo hides archived records unless the domain mentions `active` at all, so
 * "both" has to be said out loud — leaving the term out entirely would quietly
 * return only the live ones, which is the opposite of what this option is for.
 *
 * @return array The domain tuple.
 */
function erp7sync_product_import_active_condition() {
	return erp7sync_sync_inactive_products( 'import' )
		? array( 'active', 'in', array( true, false ) )
		: array( 'active', '=', true );
}

/**
 * WooCommerce post statuses the product export may send.
 *
 * @return string[]
 */
function erp7sync_product_export_statuses() {
	$statuses = erp7sync_sync_inactive_products( 'export' )
		? array( 'publish', 'draft', 'pending', 'private' )
		: array( 'publish' );

	/**
	 * Filters which WooCommerce statuses the product export includes.
	 *
	 * @param string[] $statuses Post statuses.
	 */
	return (array) apply_filters( 'erp7sync_product_export_statuses', $statuses );
}

/**
 * Tags whose products this store does not want, per direction.
 *
 * The third way to skip a product, beside its category and its id. Tags are how
 * most shops actually mark the things they never want in the other system —
 * "clearance", "internal", "do-not-publish" — and a tag is the one of the three
 * a merchant can set in bulk from the product list.
 *
 * @param string $direction 'import' or 'export'.
 * @return string[]
 */
function erp7sync_product_excluded_tags( $direction ) {
	$key = ( 'export' === $direction ) ? 'product_export_exclude_tags' : 'product_import_exclude_tags';

	return erp7sync_parse_tag_list( erp7sync_get_setting( $key, '' ) );
}

/**
 * Whether any of these tag names is on the excluded list for this direction.
 *
 * Compared without case, because "Clearance" in Odoo and "clearance" in
 * WooCommerce are the same tag to everyone except a database.
 *
 * @param string[] $names     Tags the product carries.
 * @param string   $direction 'import' or 'export'.
 * @return bool
 */
function erp7sync_product_tags_excluded( array $names, $direction ) {
	$excluded = erp7sync_product_excluded_tags( $direction );
	if ( empty( $excluded ) || empty( $names ) ) {
		return false;
	}

	$excluded = array_map( 'erp7sync_fm_lower', $excluded );
	foreach ( $names as $name ) {
		if ( in_array( erp7sync_fm_lower( (string) $name ), $excluded, true ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Tags this store adds to every product travelling in this direction.
 *
 * Independent of the tag sync switches above, because the two answer different
 * questions. Tag sync is "should Odoo's tags and WooCommerce's be the same?".
 * This is "mark everything that came through here" — a merchant tagging every
 * imported product `from-odoo` so they can find them in WooCommerce, or every
 * exported one `from-webshop` so the warehouse can.
 *
 * So these apply whether or not tag sync is on, and they are added, never
 * substituted: with sync off, nothing a product already has is removed.
 *
 * @param string $direction 'import' or 'export'.
 * @return string[] Tag names, trimmed and unique.
 */
function erp7sync_product_extra_tags( $direction ) {
	$key = ( 'export' === $direction ) ? 'product_export_extra_tags' : 'product_import_extra_tags';
	$raw = erp7sync_get_setting( $key, '' );

	return erp7sync_parse_tag_list( $raw );
}

/**
 * The Odoo field holding a product's other categories, when the store has one.
 *
 * An Odoo product belongs to one category, `categ_id`. A store whose products
 * belong to several keeps the rest in a many2many: `public_categ_ids` where the
 * eCommerce app is installed, which is the Categories box on a product's
 * eCommerce tab, or a field their own module added. Which one it is cannot be
 * assumed, so it is named here, and the connector asks Odoo which table that
 * field's ids belong to before reading them.
 *
 * Empty for every store that has not set it, which is the behaviour this
 * plugin has always had: the main category and nothing else.
 *
 * A store that only wants Odoo's own eCommerce categories ticks the switch
 * instead of knowing the field name; a field typed in the box wins over it,
 * because somebody typed it on purpose.
 *
 * @return string Field name, or '' when none is configured.
 */
function erp7sync_product_import_extra_category_field() {
	$erp7sync_field = sanitize_key( (string) erp7sync_get_setting( 'product_import_extra_category_field', '' ) );

	// categ_id is already read, and is not a many2many: naming it would ask
	// Odoo for the same field twice and tell the import it had extras it has not.
	if ( 'categ_id' === $erp7sync_field ) {
		$erp7sync_field = '';
	}

	if ( '' === $erp7sync_field && erp7sync_product_import_ecommerce_categories() ) {
		return ERP7SYNC_ODOO_ECOMMERCE_CATEGORY_FIELD;
	}

	return $erp7sync_field;
}

/**
 * Whether the categories picked on a product's eCommerce tab come across.
 *
 * Off unless the store turns it on, so an existing store imports exactly the
 * categories it imports today. It is the same mechanism as the Extra Category
 * Field box - these categories are a many2many like any other - but a merchant
 * should not have to know `public_categ_ids` to ask for the categories they can
 * see on their own product form.
 *
 * @return bool
 */
function erp7sync_product_import_ecommerce_categories() {
	return 'yes' === erp7sync_get_setting( 'product_import_ecommerce_categories', 'no' );
}

/**
 * The many2many fields of an Odoo model, for the Extra Category Field picker.
 *
 * Read from the field list the mapping screens already cache, and never asked
 * of Odoo here: this runs while a settings screen renders, and a store that has
 * not connected Odoo - or has not opened field mapping yet - must not make the
 * page wait on a call. An empty list simply means there is nothing to offer
 * yet, and the box stays a box.
 *
 * @param string $model Odoo model.
 * @return array<string, array{label: string, relation: string}>
 */
function erp7sync_get_odoo_many2many_fields( $model = 'product.template' ) {
	if ( ! function_exists( 'erp7sync_odoo_fields_cache_key' ) ) {
		return array();
	}

	$erp7sync_cached      = get_transient( erp7sync_odoo_fields_cache_key( (string) $model ) );
	$erp7sync_fingerprint = function_exists( 'erp7sync_odoo_connection_fingerprint' ) ? erp7sync_odoo_connection_fingerprint() : null;
	if ( ! is_array( $erp7sync_cached ) || empty( $erp7sync_cached['many2many'] ) || ! is_array( $erp7sync_cached['many2many'] ) ) {
		return array();
	}
	// A list read from another Odoo offers fields this one does not have, which
	// is the same reason the mapping picker checks this.
	if ( null !== $erp7sync_fingerprint && ( $erp7sync_cached['fingerprint'] ?? null ) !== $erp7sync_fingerprint ) {
		return array();
	}

	$erp7sync_out = array();
	foreach ( $erp7sync_cached['many2many'] as $erp7sync_name => $erp7sync_meta ) {
		$erp7sync_out[ (string) $erp7sync_name ] = array(
			'label'    => (string) ( is_array( $erp7sync_meta ) ? ( $erp7sync_meta['label'] ?? $erp7sync_name ) : $erp7sync_meta ),
			'relation' => (string) ( is_array( $erp7sync_meta ) ? ( $erp7sync_meta['relation'] ?? '' ) : '' ),
		);
	}
	ksort( $erp7sync_out );

	return $erp7sync_out;
}

/**
 * Whether a customer may be found in Odoo by the number they ordered with.
 *
 * Off unless the store turned it on. A phone number is a weaker identifier
 * than an email address - two people can share a line - so no store gets this
 * without asking for it, and one that has not asked keeps matching on email
 * exactly as it always has.
 *
 * @return bool
 */
function erp7sync_customer_match_by_phone() {
	return 'yes' === erp7sync_get_setting( 'customer_match_by_phone', 'no' );
}

/**
 * Whether orders placed without an email may go to Odoo.
 *
 * Off unless the store turned it on: such an order's customer is known by their
 * phone number alone, which is weaker evidence than an email.
 *
 * @return bool
 */
function erp7sync_order_export_without_email() {
	return 'yes' === erp7sync_get_setting( 'order_export_without_email', 'no' );
}

/**
 * Whether an order's customer is to be found in Odoo by phone number alone.
 *
 * One answer for the queue, the direct export and the Export button, so an
 * order one of them accepts is not refused by the next.
 *
 * @param WC_Order $order Order.
 * @param mixed    $email The email the order would go by: the customer it is
 *                        mapped to, or its billing email.
 * @return bool
 */
function erp7sync_order_goes_by_phone( $order, $email ) {
	return ! is_email( (string) $email )
		&& erp7sync_order_export_without_email()
		&& '' !== erp7sync_phone_suffix( $order->get_billing_phone() );
}

/**
 * Why an order with nothing to identify its customer by is not exported.
 *
 * @param int $order_id Order id.
 * @return string
 */
function erp7sync_order_no_customer_message( $order_id ) {
	return erp7sync_order_export_without_email()
		/* translators: %d: Order ID. */
		? sprintf( __( 'Order %d has no email, and no phone number to find its customer by', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $order_id )
		/* translators: %d: Order ID. */
		: sprintf( __( 'Order %d has invalid or missing email', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $order_id );
}

/**
 * Whether an order placed for a company is invoiced to that company in Odoo.
 *
 * With it on, an order whose "Company name" is filled in finds or creates the
 * company in Odoo, files the person under it as its contact, and gives the
 * company the invoice. Off unless the store turned it on: every store that
 * has not asked keeps creating the person as a private customer, as before.
 *
 * @return bool
 */
function erp7sync_customer_company_from_billing() {
	return 'yes' === erp7sync_get_setting( 'customer_company_from_billing', 'no' );
}

/**
 * The VAT number an order carries, from the order field the store named.
 *
 * WooCommerce has no VAT field of its own, so each shop keeps it wherever its
 * checkout plugin puts it — mrc_btw on one store, _billing_vat on another.
 * Nothing is guessed: an unnamed field means no VAT number is sent.
 *
 * @param WC_Order $order Order.
 * @return string The number as typed, or ''.
 */
function erp7sync_order_billing_vat( $order ) {
	$key = trim( (string) erp7sync_get_setting( 'customer_vat_meta_key', '' ) );
	if ( '' === $key || ! $order instanceof WC_Order ) {
		return '';
	}
	$value = $order->get_meta( $key, true );
	return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
}

/**
 * The VAT number a customer account carries, from the same field the store
 * named for orders.
 *
 * Checkout plugins that ask for a VAT number usually save it on the customer
 * too, under the same key, so the Customers export can file the company with
 * its number. Nothing is guessed: no named field, or nothing saved on the
 * account, means no VAT number is sent.
 *
 * @param WC_Customer $customer Customer.
 * @return string The number as typed, or ''.
 */
function erp7sync_customer_billing_vat( $customer ) {
	$key = trim( (string) erp7sync_get_setting( 'customer_vat_meta_key', '' ) );
	if ( '' === $key || ! $customer instanceof WC_Customer || ! $customer->get_id() ) {
		return '';
	}
	$value = get_user_meta( $customer->get_id(), $key, true );
	return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
}

/**
 * Just the digits of a phone number.
 *
 * "+33 6 12-34-56-78" and "0033612345678" are one number to the person who
 * gave it and two strings to Odoo, so nothing can be compared until the
 * separators are gone.
 *
 * @param mixed $raw A number as a shop or Odoo spells it.
 * @return string
 */
function erp7sync_phone_digits( $raw ) {
	return preg_replace( '/\D+/', '', (string) $raw );
}

/**
 * The part of a number worth comparing, or '' when there is too little of it.
 *
 * Six digits is the floor. "000" and "123" are what people type to get past a
 * required field, and matching on one would hand a customer's order to whoever
 * else gave up on the same box. Nine digits from the end is what survives a
 * country code that the shop writes and Odoo does not, or the other way round.
 *
 * @param mixed $raw A number as a shop or Odoo spells it.
 * @return string
 */
function erp7sync_phone_suffix( $raw ) {
	$digits = erp7sync_phone_digits( $raw );
	if ( strlen( $digits ) < 6 ) {
		return '';
	}
	return strlen( $digits ) > 9 ? substr( $digits, -9 ) : $digits;
}

/**
 * Every spelling of a number worth asking an exact-match column for.
 *
 * Odoo's phone column holds whatever was typed into it, so the only way to
 * find "0612345678" from "+33 6 12 34 56 78" without the sanitized column is
 * to ask for each plausible spelling at once.
 *
 * @param mixed $raw A number as a shop spells it.
 * @return string[] Empty when the number is too short to identify anybody.
 */
function erp7sync_phone_variants( $raw ) {
	$text   = trim( (string) $raw );
	$suffix = erp7sync_phone_suffix( $text );
	if ( '' === $suffix ) {
		return array();
	}

	$out = array( $text, erp7sync_phone_digits( $text ), $suffix, '0' . $suffix );
	if ( 0 === strpos( $suffix, '0' ) ) {
		// 612345678 stored as 0612345678, and the other way round.
		$out[] = substr( $suffix, 1 );
	}

	return array_values(
		array_unique(
			array_filter(
				$out,
				static function ( $value ) {
					return '' !== $value;
				}
			)
		)
	);
}

/**
 * Turn a free-text list of tag names into clean, unique names.
 *
 * Commas and new lines separate; a comma cannot appear inside a tag name, which
 * is also true of the WooCommerce tag box itself.
 *
 * @param mixed $raw Comma or newline separated names, or an array.
 * @return string[]
 */
function erp7sync_parse_tag_list( $raw ) {
	$parts = is_array( $raw ) ? $raw : preg_split( '/[,\r\n]+/', (string) $raw );

	$names = array();
	foreach ( (array) $parts as $part ) {
		$part = trim( wp_strip_all_tags( (string) $part ) );
		$key  = erp7sync_fm_lower( $part );
		// First spelling wins: a list ending "From-Odoo, from-odoo" means one
		// tag, and the one typed first is the one to keep.
		if ( '' !== $part && ! isset( $names[ $key ] ) ) {
			$names[ $key ] = $part;
		}
	}

	return array_values( $names );
}

/**
 * The Odoo field holding a template's tags.
 *
 * Its own function because the name is Odoo's, not ours, and because a store on
 * an Odoo too old to have it should get no tag sync rather than a failed write.
 *
 * @return string
 */
function erp7sync_odoo_product_tag_field() {
	return (string) apply_filters( 'erp7sync_odoo_product_tag_field', 'product_tag_ids' );
}

/**
 * Whether this Odoo has the tag field at all.
 *
 * product.tag arrived in Odoo 17. On anything older the field is absent, and
 * asking Odoo to write it fails the whole product rather than just the tags.
 *
 * @return bool
 */
function erp7sync_odoo_supports_product_tags() {
	$cached = get_transient( 'erp7sync_odoo_has_product_tags' );
	if ( false !== $cached ) {
		return 'yes' === $cached;
	}

	// Asked of Odoo directly. The plugin's own field cache is a filtered subset
	// — 117 of product.template's 195 fields on a current Odoo — and
	// product_tag_ids is not in it, so reading that cache answered "no" on an
	// Odoo that has tags perfectly well.
	$api = function_exists( 'erp7sync_make_api_json2' ) ? erp7sync_make_api_json2() : null;
	if ( ! $api || ! is_callable( array( $api, 'call_method' ) ) ) {
		return false;
	}

	$field  = erp7sync_odoo_product_tag_field();
	$result = $api->call_method( 'product.template', 'fields_get', array( array( $field ), array( 'type' ) ) );

	if ( is_wp_error( $result ) ) {
		// Unknown, not absent: do not cache a network blip as "this Odoo is too
		// old", which would switch tag sync off for twelve hours.
		return false;
	}

	$has = is_array( $result ) && isset( $result[ $field ] );
	set_transient( 'erp7sync_odoo_has_product_tags', $has ? 'yes' : 'no', 12 * HOUR_IN_SECONDS );

	return $has;
}

/**
 * WooCommerce product ids the merchant has told the export to leave alone.
 *
 * The export's own side of the import skip list. The key differs because the
 * records do: inbound names Odoo templates, outbound names WooCommerce
 * products, and asking a merchant to look up the other system's id for a
 * product sitting in front of them would be the wrong question.
 *
 * @return int[]
 */
function erp7sync_product_export_excluded_ids() {
	$raw = erp7sync_get_setting( 'product_export_exclude_ids', '' );
	if ( '' === $raw || null === $raw ) {
		$raw = get_option( 'erp7sync_product_export_exclude_ids', '' );
	}

	return erp7sync_parse_id_list( $raw );
}

/**
 * WooCommerce product categories the export leaves alone.
 *
 * @return int[]
 */
function erp7sync_product_export_excluded_categories() {
	$excluded = erp7sync_get_setting( 'product_export_exclude_categories', array() );
	if ( empty( $excluded ) ) {
		$excluded = get_option( 'erp7sync_product_export_exclude_categories', array() );
	}

	return erp7sync_parse_id_list( $excluded );
}

/**
 * Whether this product is one the merchant has excluded from export.
 *
 * Asked in two places, which is the whole point: before a product is queued for
 * a bulk export, so it is never counted or sent, and again when one product is
 * saved, because that path does not go through the queue at all. An exclusion
 * only one of them honours is not an exclusion — the category import bug was
 * exactly this shape.
 *
 * A variation is judged by its parent: categories live on the parent, and
 * nobody excludes a product expecting its variants to go anyway.
 *
 * @param int|WC_Product $product Product, variation, or an id.
 * @return bool
 */
function erp7sync_product_export_excluded( $product ) {
	$product = is_object( $product ) ? $product : wc_get_product( absint( $product ) );
	if ( ! $product instanceof WC_Product ) {
		return false;
	}

	// The checkbox on the product's own page — "Exclude from Odoo sync" — read
	// here as well as at the two call sites that already knew about it, so one
	// function is the whole answer. It also closes a gap: the meta lives on the
	// parent, so a variation saved on its own was never excluded by a tick on
	// the product it belongs to.
	$erp7sync_pe_owner = (int) $product->get_parent_id() ? (int) $product->get_parent_id() : (int) $product->get_id();
	if ( 'yes' === get_post_meta( $erp7sync_pe_owner, '_exclude_from_odoo', true ) ) {
		return true;
	}

	// A WPML or Polylang translation is the same product in another language;
	// Odoo has it already, as the original.
	if ( function_exists( 'erp7sync_ml_is_translation' ) && erp7sync_ml_is_translation( $erp7sync_pe_owner ) ) {
		return true;
	}

	$ids        = erp7sync_product_export_excluded_ids();
	$categories = erp7sync_product_export_excluded_categories();
	if ( empty( $ids ) && empty( $categories ) && empty( erp7sync_product_excluded_tags( 'export' ) ) ) {
		return false;
	}

	$product_id = (int) $product->get_id();
	$parent_id  = (int) $product->get_parent_id();

	if ( in_array( $product_id, $ids, true ) || ( $parent_id && in_array( $parent_id, $ids, true ) ) ) {
		return true;
	}

	$owner = $parent_id ? wc_get_product( $parent_id ) : $product;
	if ( ! $owner instanceof WC_Product ) {
		return false;
	}

	foreach ( (array) $owner->get_category_ids() as $category_id ) {
		if ( in_array( (int) $category_id, $categories, true ) ) {
			return true;
		}
	}

	// By tag. Read from the parent for the same reason categories are: a
	// variation carries neither.
	if ( ! empty( erp7sync_product_excluded_tags( 'export' ) ) ) {
		$erp7sync_tag_names = wp_get_post_terms( $owner->get_id(), 'product_tag', array( 'fields' => 'names' ) );
		if ( ! is_wp_error( $erp7sync_tag_names ) && erp7sync_product_tags_excluded( (array) $erp7sync_tag_names, 'export' ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Every WooCommerce product id excluded from export, from either control.
 *
 * What the settings field shows: the ids typed into it, plus the products
 * ticked on their own page. One list, because two lists in two places is how a
 * merchant ends up believing nothing is excluded while three products quietly
 * are.
 *
 * @return int[] Sorted, unique.
 */
function erp7sync_product_export_excluded_ids_all() {
	$ids = array_merge(
		erp7sync_product_export_excluded_ids(),
		array_keys( erp7sync_products_excluded_on_their_page( 500 ) )
	);

	$ids = array_values( array_unique( array_map( 'absint', $ids ) ) );
	sort( $ids );

	return $ids;
}

/**
 * Save the field's list, reconciling it with the per-product checkboxes.
 *
 * The field shows both sources, so it has to be able to change both: a product
 * removed from the list is no longer excluded, however it came to be there. A
 * ticked product that stays in the list keeps its tick and is not copied into
 * the stored list as well, so the two never drift into disagreeing.
 *
 * @param int[] $submitted Ids as the merchant left them.
 * @return int[] The ids stored in the setting itself.
 */
function erp7sync_save_product_export_excluded_ids( array $submitted ) {
	$submitted = erp7sync_parse_id_list( $submitted );
	$ticked    = array_keys( erp7sync_products_excluded_on_their_page( 500 ) );

	// Gone from the list means no longer excluded: untick it on the product.
	foreach ( $ticked as $erp7sync_ticked_id ) {
		if ( ! in_array( (int) $erp7sync_ticked_id, $submitted, true ) ) {
			delete_post_meta( (int) $erp7sync_ticked_id, '_exclude_from_odoo' );
		}
	}

	// Still ticked and still listed: the checkbox already excludes it, so it
	// does not also belong in the stored list.
	$erp7sync_still_ticked = array_keys( erp7sync_products_excluded_on_their_page( 500 ) );

	return array_values( array_diff( $submitted, array_map( 'absint', $erp7sync_still_ticked ) ) );
}

/**
 * Products excluded one at a time, from their own product page.
 *
 * The settings field is the bulk control; the checkbox on a product is the
 * per-product one. Both end up excluding the product, so the settings page
 * shows what the checkbox has caught as well — otherwise a merchant reads an
 * empty field and concludes nothing is excluded.
 *
 * Deliberately not merged into the field itself: editing a list of ids should
 * never silently untick a checkbox somebody set on the product.
 *
 * @param int $limit Most to return.
 * @return array<int,string> Product id => name.
 */
function erp7sync_products_excluded_on_their_page( $limit = 50 ) {
	global $wpdb;

	$limit = max( 1, min( 200, (int) $limit ) );

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Admin screen, read once per page load.
	$ids = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT pm.post_id FROM {$wpdb->postmeta} pm
			 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
			 WHERE pm.meta_key = '_exclude_from_odoo' AND pm.meta_value = 'yes'
			   AND p.post_type = 'product' AND p.post_status <> 'trash'
			 ORDER BY pm.post_id DESC
			 LIMIT %d",
			$limit + 1
		)
	);

	$out = array();
	foreach ( (array) $ids as $id ) {
		$out[ (int) $id ] = get_the_title( (int) $id );
	}

	return $out;
}

/**
 * How many products are excluded from their own page.
 *
 * @return int
 */
function erp7sync_products_excluded_on_their_page_count() {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Admin screen, read once per page load.
	return (int) $wpdb->get_var(
		"SELECT COUNT(*) FROM {$wpdb->postmeta} pm
		 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
		 WHERE pm.meta_key = '_exclude_from_odoo' AND pm.meta_value = 'yes'
		   AND p.post_type = 'product' AND p.post_status <> 'trash'"
	);
}

/**
 * How often the inventory sync may be told to run.
 *
 * One list, read by the dropdown that offers these and by the save handler
 * that accepts them. Two lists drift, and a frequency that renders but is
 * refused on save looks to a merchant like a setting that will not stick.
 *
 * Shortest first, which is the order a frequency list is read in. Every key
 * has to be a schedule WordPress actually knows — wp_schedule_event() refuses
 * one it does not, so an option that is not registered would be choosable and
 * then never run.
 *
 * @return array<string,string> Schedule name => label.
 */
function erp7sync_inventory_sync_frequencies() {
	return array(
		'every_15_minutes' => __( 'Every 15 minutes', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'hourly'           => __( 'Hourly', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'twicedaily'       => __( 'Twice Daily', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'daily'            => __( 'Daily', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
	);
}

/**
 * A sync frequency this plugin will act on, or the fallback.
 *
 * The default is the caller's to pass: the inventory screen falls back to
 * hourly, the product import to daily, and a full-catalogue read every hour is
 * the wrong default for all but a small store.
 *
 * @param mixed  $value   Submitted or stored value.
 * @param string $default Frequency to use when the value is not one.
 * @return string
 */
function erp7sync_sanitize_sync_frequency( $value, $default = 'hourly' ) {
	$value = is_string( $value ) ? trim( $value ) : '';

	return array_key_exists( $value, erp7sync_inventory_sync_frequencies() ) ? $value : $default;
}

/**
 * Odoo product.template ids the merchant has told the import to leave alone.
 *
 * Entered as free text, because the alternative — a picker over a catalogue of
 * twenty thousand — is not a control anybody would use. Commas, spaces and new
 * lines all separate, so pasting a column out of a spreadsheet works.
 *
 * @return int[]
 */
function erp7sync_product_import_excluded_template_ids() {
	$raw = erp7sync_get_setting( 'product_import_exclude_template_ids', '' );
	if ( '' === $raw || null === $raw ) {
		$raw = get_option( 'erp7sync_product_import_exclude_template_ids', '' );
	}

	return erp7sync_parse_id_list( $raw );
}

/**
 * Turn a free-text list of ids into unique positive integers.
 *
 * Accepts an array as well as a string, so a value saved before this was text
 * still reads. Ints throughout: the per-product guard compares strictly, and a
 * list of numeric strings would quietly match nothing there.
 *
 * @param mixed $raw Comma, space or newline separated ids, or an array.
 * @return int[]
 */
function erp7sync_parse_id_list( $raw ) {
	if ( is_array( $raw ) ) {
		$parts = $raw;
	} else {
		// Whole numbers, with the sign attached. Splitting on "not a digit"
		// instead would read "-5" as the id 5, inventing a product the merchant
		// never named.
		preg_match_all( '/-?\d+/', (string) $raw, $matches );
		$parts = $matches[0];
	}

	$ids = array();
	foreach ( (array) $parts as $part ) {
		$part = is_string( $part ) ? trim( $part ) : $part;
		if ( ! is_numeric( $part ) || $part <= 0 ) {
			continue;
		}
		$ids[] = (int) $part;
	}

	return array_values( array_unique( $ids ) );
}

/**
 * Keys that say nothing about what an import would write.
 *
 * @return string[]
 */
function erp7sync_import_fingerprint_ignored_keys() {
	return array(
		// Odoo's own timestamps. write_date is the reason this fingerprint
		// exists: a variant edit moves product.product's timestamp and leaves
		// product.template's alone, so comparing it skipped the very change the
		// merchant had just made.
		'write_date',
		'create_date',
		'__last_update',
		// Image payloads are base64 blobs, often megabytes. Hashing them would
		// cost more than the write it saves, and images already have their own
		// checksum (_erp7sync_image_checksum) that decides whether to re-fetch.
		'image_1920',
		'image_1024',
		'image_512',
		'image_256',
		'image_128',
		'image',
		'images',
	);
}

/**
 * A fingerprint of everything an import would actually write for this product.
 *
 * The import used to decide "nothing changed" by comparing Odoo's write_date on
 * the product TEMPLATE. Editing a variant's SKU writes product.product, which
 * does not move the template's timestamp, so the import skipped and the new SKU
 * never reached WooCommerce. The reverse was just as wrong: a stock move or a
 * pricelist touch in Odoo bumps write_date, and the product was rewritten in
 * full — name, description, attributes, every variation — for a change the
 * store had not asked to import.
 *
 * Hashing the values instead answers the question the skip is actually asking.
 * Fields the store has switched OFF are left out, so a price change cannot
 * trigger a rewrite on a store that does not import prices.
 *
 * @param array $data Product payload from Odoo.
 * @return string Fingerprint, or '' when there is nothing to fingerprint.
 */
function erp7sync_product_import_fingerprint( $data ) {
	if ( ! is_array( $data ) || empty( $data ) ) {
		return '';
	}

	$ignored = erp7sync_import_fingerprint_ignored_keys();

	// Settings decide what an import writes, so they decide what counts as a
	// change. Reading them once here keeps the fingerprint honest without the
	// caller having to think about it.
	if ( 'yes' !== erp7sync_get_setting( 'product_import_update_price', 'no' ) ) {
		$ignored = array_merge( $ignored, array( 'list_price', 'lst_price', 'standard_price', 'price_extra', 'pricelist_price' ) );
	}
	if ( 'yes' !== erp7sync_get_setting( 'product_import_update_stocks', 'no' ) ) {
		$ignored = array_merge( $ignored, array( 'qty_available', 'virtual_available', 'free_qty', 'incoming_qty', 'outgoing_qty' ) );
	}
	if ( 'yes' !== erp7sync_get_setting( 'product_import_include_description', 'yes' ) ) {
		$ignored = array_merge( $ignored, array( 'description', 'description_sale', 'description_purchase' ) );
	}

	$normalized = erp7sync_normalize_for_fingerprint( $data, array_flip( $ignored ) );

	// The settings are the other half of "what an import would write", and
	// leaving them out meant a settings change never reached products already
	// imported.
	//
	// Reported from testing: turning on Import Categories left a variable
	// product Uncategorized, because categ_id is in the payload either way —
	// the hash matched, the product was skipped, and the only way to apply the
	// new setting was to change the product in Odoo.
	//
	// Folding the settings in means one deliberate rewrite the first time a
	// setting changes, then quiet again. That is the behaviour a merchant
	// expects from a switch labelled "import categories".
	return md5( (string) wp_json_encode( $normalized ) . '|' . erp7sync_product_import_settings_fingerprint() );
}

/**
 * The product fields a store can choose to have updated from Odoo.
 *
 * Only what the import writes on an existing product and a merchant may want
 * to own in WooCommerce. Variations, stock and price are not here: variations
 * are the product's structure, and stock and price belong to the inventory
 * sync, which has its own switches.
 *
 * @return array<string,string> Field key => label, in screen order.
 */
function erp7sync_product_update_field_choices() {
	$td = 'erp7-solutions-sync-for-odoo-and-woocommerce';
	return array(
		'name'              => __( 'Name', $td ),
		'sku'               => __( 'SKU', $td ),
		'description'       => __( 'Description', $td ),
		'short_description' => __( 'Short description', $td ),
		'status'            => __( 'Published / draft status', $td ),
		'images'            => __( 'Images', $td ),
		'categories'        => __( 'Categories', $td ),
		'tags'              => __( 'Tags', $td ),
	);
}

/**
 * The fields an update from Odoo may change on an existing product.
 *
 * A store that never saved the list gets every field, which is what an update
 * has always done, except the name when it turned "Update Product Names" off
 * before the list existed. A saved empty list means none.
 *
 * @return string[] Field keys, in screen order.
 */
function erp7sync_product_update_fields() {
	$choices = array_keys( erp7sync_product_update_field_choices() );
	$saved   = erp7sync_get_setting( 'product_import_update_fields', null );

	if ( ! is_array( $saved ) ) {
		if ( 'no' === erp7sync_get_setting( 'product_import_update_name', 'yes' ) ) {
			return array_values( array_diff( $choices, array( 'name' ) ) );
		}
		return $choices;
	}

	return array_values( array_intersect( $choices, array_map( 'strval', $saved ) ) );
}

/**
 * Whether an update from Odoo may change this field on an existing product.
 *
 * Says nothing about "Update Products" itself, which callers check as they
 * always have; a new product is written in full whatever this says.
 *
 * @param string $field A key from erp7sync_product_update_field_choices().
 * @return bool
 */
function erp7sync_product_update_field_on( $field ) {
	return in_array( (string) $field, erp7sync_product_update_fields(), true );
}

/**
 * A fingerprint of the settings that decide what a product import writes.
 *
 * Scoped deliberately: unrelated settings — cron frequency, logging, export
 * options — must not invalidate every product's fingerprint and trigger a
 * catalogue-wide rewrite for a change that writes nothing different.
 *
 * Field-mapping rules are included because they are settings in every sense
 * that matters here: changing one changes what lands on the product.
 *
 * @return string
 */
function erp7sync_product_import_settings_fingerprint() {
	static $erp7sync_print = null;
	if ( null !== $erp7sync_print ) {
		return $erp7sync_print;
	}

	$keys = array(
		'product_import_update',
		'product_import_update_name',
		'product_import_update_fields',
		'product_import_update_price',
		'product_import_update_stocks',
		'product_import_categories',
		'product_import_selected_categories_only',
		// Changes which categories a product gets, so a product already
		// imported has to be rewritten when it changes.
		'product_import_extra_category_field',
		'product_import_ecommerce_categories',
		'product_import_attributes',
		'product_import_attributes_as',
		'product_import_include_description',
		// Chooses whether the long description is Odoo's internal note or its
		// sales text, so it decides what an import writes. Left out, turning it
		// on changed nothing on products already imported — the same complaint
		// this fingerprint exists to answer, for a setting added later.
		'product_import_internal_notes',
		'product_import_include_images',
		'product_import_include_other_data',
		'product_import_image_size',
		'product_import_exclude_categories',
		'product_import_exclude_template_ids',
	);

	$state = array();
	foreach ( $keys as $key ) {
		// Some of these are lists (excluded categories, excluded template ids),
		// and casting an array to string is both a notice and a value that
		// cannot tell two different lists apart.
		$value = erp7sync_get_setting( $key, '' );
		$state[ $key ] = is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value );
	}

	if ( function_exists( 'erp7sync_product_tag_sync_enabled' ) ) {
		$state['tag_sync'] = erp7sync_product_tag_sync_enabled( 'import' ) ? '1' : '0';
	}
	if ( function_exists( 'erp7sync_product_excluded_tags' ) ) {
		$state['excluded_tags'] = wp_json_encode( erp7sync_product_excluded_tags( 'import' ) );
	}
	if ( function_exists( 'erp7sync_sync_inactive_products' ) ) {
		$state['inactive'] = erp7sync_sync_inactive_products( 'import' ) ? '1' : '0';
	}
	if ( function_exists( 'erp7sync_stock_untracked_mode' ) ) {
		$state['untracked_stock'] = erp7sync_stock_untracked_mode() ? '1' : '0';
	}
	if ( function_exists( 'erp7sync_fm_get_rules' ) ) {
		$state['field_mapping'] = md5( (string) wp_json_encode( erp7sync_fm_get_rules( 'product' ) ) );
	}

	// The languages written into WPML or Polylang translations: turning them on
	// has to reach products already imported. Only when on, so a store that
	// never uses them keeps the fingerprint it has and nothing is rewritten.
	if ( function_exists( 'erp7sync_ml_language_pairs' ) ) {
		$erp7sync_ml_pairs = erp7sync_ml_language_pairs();
		if ( ! empty( $erp7sync_ml_pairs ) ) {
			ksort( $erp7sync_ml_pairs );
			$state['translations'] = (string) wp_json_encode( $erp7sync_ml_pairs ) . '|' . ( erp7sync_ml_products_translatable() ? 'p' : '' );
		}
	}

	ksort( $state );
	$erp7sync_print = md5( (string) wp_json_encode( $state ) );

	return $erp7sync_print;
}

/**
 * Sort and strip a payload so equal content always hashes the same.
 *
 * Odoo does not promise key or row order between reads, and an unsorted hash
 * would report a change every time the order shifted — which is worse than the
 * bug it replaces, because it rewrites everything forever.
 *
 * @param mixed $value   Payload node.
 * @param array $ignored Keys to drop, as a lookup map.
 * @param int   $depth   Recursion guard.
 * @return mixed
 */
function erp7sync_normalize_for_fingerprint( $value, $ignored, $depth = 0 ) {
	if ( $depth > 10 || ! is_array( $value ) ) {
		// Floats are formatted so 10 and 10.0 do not look like a change.
		if ( is_float( $value ) ) {
			return rtrim( rtrim( number_format( $value, 4, '.', '' ), '0' ), '.' );
		}
		return is_scalar( $value ) || null === $value ? $value : '';
	}

	$out = array();
	foreach ( $value as $key => $item ) {
		if ( is_string( $key ) && isset( $ignored[ $key ] ) ) {
			continue;
		}
		$out[ $key ] = erp7sync_normalize_for_fingerprint( $item, $ignored, $depth + 1 );
	}

	if ( erp7sync_is_list_array( $out ) ) {
		// A list of rows (variants, attribute lines): order is not meaningful, so
		// sort by encoded content to make it stable.
		usort(
			$out,
			static function ( $a, $b ) {
				return strcmp( (string) wp_json_encode( $a ), (string) wp_json_encode( $b ) );
			}
		);
		return $out;
	}

	ksort( $out );

	return $out;
}

/**
 * Is this a plain list (0..n) rather than a keyed map?
 *
 * @param array $value Array to test.
 * @return bool
 */
function erp7sync_is_list_array( $value ) {
	if ( ! is_array( $value ) ) {
		return false;
	}
	if ( function_exists( 'array_is_list' ) ) {
		return array_is_list( $value );
	}
	return array_keys( $value ) === range( 0, count( $value ) - 1 );
}

/**
 * Valid WooCommerce order statuses an import may set.
 *
 * @return string[]
 */
function erp7sync_importable_order_statuses() {
	return array( 'pending', 'processing', 'on-hold', 'completed', 'cancelled', 'refunded', 'failed' );
}

/**
 * Turn whatever the import is holding into a WooCommerce status.
 *
 * Two import paths arrive with different things: the sale-order payload carries
 * an Odoo state (`sale`, `done`, `cancel`), the order_for_wc payload carries a
 * WooCommerce status already. Both end here.
 *
 * @param string $value Odoo state or WooCommerce status.
 * @return string A WooCommerce status, or '' when it maps to nothing we accept.
 */
function erp7sync_resolve_import_order_status( $value ) {
	$value = trim( (string) $value );
	if ( '' === $value ) {
		return '';
	}

	$mapping = erp7sync_get_setting( 'order_status_mapping', array() );
	if ( is_array( $mapping ) && ! empty( $mapping[ $value ] ) ) {
		$value = (string) $mapping[ $value ];
	}

	$value = str_replace( 'wc-', '', $value );

	return in_array( $value, erp7sync_importable_order_statuses(), true ) ? $value : '';
}

/**
 * What an order_for_wc import takes its status from: the Odoo state, when the
 * store's mapping can place it, else the WooCommerce status the connector
 * worked out.
 *
 * The connector sends both. Taking its status first meant the mapping on the
 * Orders screen was never asked for these orders, so mapping "Sales Order" to
 * Completed left them Processing. An older connector, or a state the mapping
 * has no row for, still gets the connector's status.
 *
 * `effective_state` is the connector saying a confirmed order is finished: locked
 * or fully delivered, which Odoo 17 and later no longer have a state for. It is
 * not used while "Get shipping status from Odoo" is on. That check completes a
 * shipped order with its tracking and the customer's email, and looks only at
 * open orders, so an import completing it first would lose the customer both.
 *
 * @param array $order order_for_wc payload.
 * @return string Odoo state or WooCommerce status, '' when there is neither.
 */
function erp7sync_order_for_wc_status_value( $order ) {
	$state     = is_array( $order ) && isset( $order['state'] ) ? trim( (string) $order['state'] ) : '';
	$status    = is_array( $order ) && isset( $order['status'] ) ? trim( (string) $order['status'] ) : '';
	$effective = is_array( $order ) && isset( $order['effective_state'] ) ? trim( (string) $order['effective_state'] ) : '';
	if ( '' !== $effective && 'yes' !== erp7sync_get_setting( 'order_shipment_import', 'no' ) ) {
		$state = $effective;
	}
	if ( '' !== $state && '' !== erp7sync_resolve_import_order_status( $state ) ) {
		return $state;
	}
	return $status;
}

/**
 * Apply an Odoo status change to an order WooCommerce already has.
 *
 * Both importers are create-or-skip: they find the order by its Odoo id and
 * return, so the status mapping below them only ever ran when the order was
 * first created. A merchant who shipped an order in Odoo saw nothing change in
 * WooCommerce, however the "Sync order status from Odoo" toggle was set — the
 * toggle was read nowhere at all.
 *
 * One switch, one mapping table. Which Odoo state becomes which WooCommerce
 * status is the mapping's job, so there is nothing else to configure here —
 * three further switches for fulfillment, payment and cancellation only
 * duplicated the table in a vaguer form.
 *
 * Status is the only thing updated. Line items, totals and addresses stay as
 * WooCommerce has them: an hourly job that silently reverted a merchant's own
 * edits would be a worse bug than the one it fixes.
 *
 * Both routes in reach it: the manual Import Orders button and the scheduled
 * import enqueue the same order_import jobs, drained by the same dispatcher.
 *
 * Runs inside erp7sync_without_order_side_effects(), which holds back stock
 * movements and WooCommerce's customer emails, matching how the rest of the
 * import behaves. A store that wants the customer told can return true from
 * `erp7sync_status_sync_send_emails`.
 *
 * @param WC_Order $wc_order   The order to update.
 * @param string   $odoo_value Odoo state or status from the payload.
 * @param object   $logger     Optional logger.
 * @param string   $context    Log context.
 * @return bool True when the status actually changed.
 */
function erp7sync_apply_odoo_order_status( $wc_order, $odoo_value, $logger = null, $context = 'order-import' ) {
	if ( ! is_object( $wc_order ) || ! method_exists( $wc_order, 'get_status' ) ) {
		return false;
	}

	if ( 'yes' !== erp7sync_get_setting( 'order_status_sync_enabled', 'no' ) ) {
		return false;
	}

	$target = erp7sync_resolve_import_order_status( $odoo_value );
	if ( '' === $target ) {
		return false;
	}

	$current = str_replace( 'wc-', '', (string) $wc_order->get_status() );
	if ( $current === $target ) {
		return false;
	}

	// Ask the direction rule here too. This is the branch that runs for an
	// order WooCommerce already has — the only kind that can be dragged
	// backwards — and it was applying Odoo's status unconditionally. The guard
	// was called only where an order is created, where there is no earlier
	// status to protect, so the reported 2.3.2 behaviour survived its own fix:
	// a Completed order went back to Processing and a Cancelled one reopened.
	if ( ! erp7sync_order_status_may_change( $current, $target ) ) {
		if ( $logger ) {
			$logger->info(
				sprintf(
					erp7sync_log_text( 'Order %1$d: left as %2$s; Odoo reports %3$s, which would move it backwards.' ),
					$wc_order->get_id(),
					$current,
					$target
				),
				$context
			);
		}
		return false;
	}

	$note = sprintf(
		/* translators: %s: Odoo order state */
		__( 'Status updated from Odoo (%s)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		(string) $odoo_value
	);

	$send_emails = (bool) apply_filters( 'erp7sync_status_sync_send_emails', false, $wc_order, $target );

	$apply = static function () use ( $wc_order, $target, $note ) {
		$wc_order->update_status( $target, $note );
	};

	// Read before the status changes: WooCommerce's own cancel handler runs
	// inside the wrapper below, skips the restore (it is switched off there)
	// and still clears this flag — so asking afterwards always said "nothing
	// to restore".
	$erp7sync_stock_was_reduced = 'cancelled' === $target
		&& method_exists( $wc_order, 'get_data_store' )
		&& (bool) $wc_order->get_data_store()->get_stock_reduced( $wc_order->get_id() );

	if ( $send_emails ) {
		// The emails are wanted; sending the status back to Odoo still is not.
		erp7sync_importing_orders( 1 );
		try {
			$apply();
		} finally {
			erp7sync_importing_orders( -1 );
		}
	} else {
		// Also keeps the status write from firing the export hooks that would
		// send this same order straight back to Odoo.
		erp7sync_without_order_side_effects( $apply );
	}

	// A cancel from Odoo puts the stock back, as a cancel made in WooCommerce
	// does. The status was written inside the wrapper above, which switches
	// stock restoring off, so the sold quantities stayed deducted (QA BUG-09:
	// 2 Yoga Mat and 1 Mug). WooCommerce's own helper only restores stock that
	// this order actually reduced (each line records what it took), so an
	// order imported from Odoo — which never reduced any — is left alone, and
	// nothing is restored twice.
	if ( $erp7sync_stock_was_reduced && function_exists( 'wc_increase_stock_levels' ) ) {
		// Import Orders runs this whole function inside the same wrapper, which
		// keeps restoring switched off until the import ends — so the restore
		// was refused there too (QA retest #2: stock stayed at 95). Allowed for
		// this one call, after the wrapper's filter, and taken away again.
		add_filter( 'woocommerce_can_restore_order_stock', '__return_true', 1000 );
		try {
			wc_increase_stock_levels( $wc_order->get_id() );
		} finally {
			remove_filter( 'woocommerce_can_restore_order_stock', '__return_true', 1000 );
		}
		$wc_order->get_data_store()->set_stock_reduced( $wc_order->get_id(), false );
	}

	if ( $logger ) {
		$logger->info( sprintf( erp7sync_log_text( 'Order %d: status %s → %s from Odoo' ), $wc_order->get_id(), $current, $target ), $context );
	}

	return true;
}

/**
 * Whether an order status coming from Odoo may replace the one WooCommerce has.
 *
 * Odoo's sale order state is coarser than WooCommerce's: `sale` means
 * "confirmed" and maps to processing, with no equivalent of completed. So a
 * shop that confirmed, picked, packed and completed an order still reads as
 * `sale` in Odoo, and importing it again handed back "processing".
 *
 * Reported from testing: orders marked Completed in WooCommerce returned to
 * Processing after Import Orders, and a Cancelled order reopened — which is
 * the dangerous one, because a reopened order gets picked and shipped.
 *
 * The rule is that an import may carry an order FORWARD, never backward:
 *
 *   pending → on-hold → processing → completed
 *
 * with cancelled, refunded and failed treated as endings. Odoo genuinely
 * cancelling or refunding an order is still honoured — that direction is the
 * point of the feature — but "Odoo has not caught up yet" never undoes work
 * the shop has already done.
 *
 * @param string $current Status WooCommerce currently holds (no wc- prefix).
 * @param string $incoming Status the import wants to set.
 * @return bool
 */
function erp7sync_order_status_may_change( $current, $incoming ) {
	// Strip the wc- PREFIX. Not ltrim(): its second argument is a character
	// mask, so ltrim('completed', 'wc-') returns 'ompleted' and every rule
	// below silently stops matching.
	$erp7sync_unprefix = static function ( $value ) {
		$value = (string) $value;
		return ( 0 === strpos( $value, 'wc-' ) ) ? substr( $value, 3 ) : $value;
	};
	$current  = $erp7sync_unprefix( $current );
	$incoming = $erp7sync_unprefix( $incoming );

	if ( '' === $incoming || $current === $incoming ) {
		return false;
	}

	// Odoo saying an order ended is always worth hearing.
	$endings = array( 'cancelled', 'refunded', 'failed' );
	if ( in_array( $incoming, $endings, true ) ) {
		// …except over an ending the shop already recorded, where the shop's
		// own record is the more specific one (refunded is not re-cancelled).
		$allow = ! in_array( $current, $endings, true );
		/** This filter documents itself through the arguments it is given. */
		return (bool) apply_filters( 'erp7sync_order_status_may_change', $allow, $current, $incoming );
	}

	// An order the shop has already ended is not reopened by an import.
	if ( in_array( $current, $endings, true ) ) {
		return (bool) apply_filters( 'erp7sync_order_status_may_change', false, $current, $incoming );
	}

	$rank = array(
		'pending'    => 1,
		'on-hold'    => 2,
		'processing' => 3,
		'completed'  => 4,
	);
	$from = isset( $rank[ $current ] ) ? $rank[ $current ] : 0;
	$to   = isset( $rank[ $incoming ] ) ? $rank[ $incoming ] : 0;

	// An unknown status on either side is left to the caller's judgement rather
	// than silently blocked: a custom status should not freeze the integration.
	$allow = ( 0 === $from || 0 === $to ) ? true : ( $to > $from );

	return (bool) apply_filters( 'erp7sync_order_status_may_change', $allow, $current, $incoming );
}

/**
 * Whether the merchant ticked "Exclude from Odoo sync" on the product itself.
 *
 * Deliberately narrower than erp7sync_product_export_excluded(): that one also
 * folds in the export-direction skip lists (ids, categories, tags), which are
 * about what leaves the shop. The checkbox on the product page is not
 * direction-specific — it reads as "leave this product alone" — so it is the
 * part that applies to an import as well.
 *
 * The meta lives on the parent, so a variation is excluded by a tick on the
 * product it belongs to.
 *
 * @param int|WC_Product $product Product or id.
 * @return bool
 */
function erp7sync_product_excluded_from_sync( $product ) {
	$product = is_object( $product ) ? $product : wc_get_product( absint( $product ) );
	if ( ! $product instanceof WC_Product ) {
		return false;
	}
	$owner = (int) $product->get_parent_id() ? (int) $product->get_parent_id() : (int) $product->get_id();

	return 'yes' === get_post_meta( $owner, '_exclude_from_odoo', true );
}

/**
 * Whether this store has a real billing relationship worth showing a card for.
 *
 * The billing card used to gate its "Payment method" and "Recent payments"
 * sections on a subscription ROW existing. A row exists from the moment someone
 * opens checkout, so an abandoned checkout — or a plan cancelled long ago —
 * left a store looking at "No payment method on file", an "Add card" button and
 * "We couldn't open the card page", directly above a button offering the free
 * trial. Nothing there could work: there is no subscription at Stripe to
 * attach a card to.
 *
 * Deliberately broader than is_subscription_active(): a past_due, unpaid or
 * incomplete subscription is exactly when someone needs the card form most, and
 * a cancelled one still has payments worth reading. What is excluded is a
 * subscription that does not exist at Stripe yet:
 *
 *   - status `pending` — checkout was opened and never completed
 *   - a contract id still holding a Checkout Session (`cs_…`) rather than a
 *     subscription (`sub_…`), which is the same state before the webhook or
 *     reconciliation has rewritten it
 *
 * @param array|mixed $subscription Subscription row as the settings page has it.
 * @return bool
 */
function erp7sync_subscription_has_billing_relationship( $subscription ) {
	if ( ! is_array( $subscription ) || empty( $subscription ) ) {
		return false;
	}

	$status = isset( $subscription['status'] ) ? (string) $subscription['status'] : '';
	if ( '' === $status || 'pending' === $status ) {
		return false;
	}

	$contract = isset( $subscription['contract_id'] ) ? (string) $subscription['contract_id'] : '';
	if ( 0 === strpos( $contract, 'cs_' ) ) {
		// A Checkout Session, not a subscription: nothing to bill or manage yet.
		return false;
	}

	return true;
}

/**
 * Remove the image a product has just stopped using, when the shop asked.
 *
 * Gallery images were already tidied by delete_superseded_gallery_attachments(),
 * but that skips whatever is currently the featured image — correctly, since
 * deleting the live thumbnail would blank the product. The main image therefore
 * never got cleaned: every re-import of a product whose Odoo picture changed
 * left the previous file in the Media Library forever.
 *
 * This runs AFTER the replacement, when the old attachment is no longer the
 * thumbnail, and applies the same guards that cleanup uses:
 *
 *   - it must still exist and be an attachment;
 *   - it must not be the product's current thumbnail (i.e. the replacement
 *     genuinely happened);
 *   - its post_parent must be this product, so media uploaded by hand or
 *     shared with another product is never touched.
 *
 * WordPress has no reference counting, so an attachment parented to this
 * product but also embedded in a page cannot be detected. That is why this is
 * off by default: the orphan is untidy, deleting something still in use is not.
 *
 * @param int $product_id    WooCommerce product id.
 * @param int $previous_id   Attachment id the product used before the import.
 * @param int $replacement_id Attachment id it uses now.
 * @return bool True when an attachment was deleted.
 */
function erp7sync_delete_replaced_product_image( $product_id, $previous_id, $replacement_id ) {
	$product_id     = absint( $product_id );
	$previous_id    = absint( $previous_id );
	$replacement_id = absint( $replacement_id );

	if ( ! $product_id || ! $previous_id || $previous_id === $replacement_id ) {
		return false;
	}

	if ( 'yes' !== erp7sync_get_setting( 'product_import_delete_replaced_images', 'no' ) ) {
		return false;
	}

	if ( 'attachment' !== get_post_type( $previous_id ) ) {
		return false;
	}

	// The replacement must actually be in place; never delete a live thumbnail.
	if ( absint( get_post_thumbnail_id( $product_id ) ) === $previous_id ) {
		return false;
	}

	// Only media this product owns. An image uploaded in the Media Library, or
	// attached to a different product, is not ours to remove.
	if ( absint( wp_get_post_parent_id( $previous_id ) ) !== $product_id ) {
		return false;
	}

	return (bool) wp_delete_attachment( $previous_id, true );
}

/**
 * Whether an export may change the price of a product Odoo already has.
 *
 * A shop where Odoo owns pricing wants its catalogue in Odoo — names, SKUs,
 * categories, stock — without WooCommerce ever touching a price that someone
 * set in Odoo. Off, an export still creates a product with its price, because
 * a product being created has no price to protect; what it will not do is
 * change the price of one that already exists.
 *
 * The mirror of "Update prices" on the import side, which has governed the
 * other direction all along.
 *
 * @return bool
 */
function erp7sync_export_updates_existing_price() {
	return 'yes' === erp7sync_get_setting( 'product_export_update_price', 'yes' );
}

/**
 * Whether a value the shop is about to export has actually changed here.
 *
 * Reported from testing: with import and export both on, pressing Update on a
 * product WITHOUT editing anything pushed WooCommerce's values back to Odoo —
 * price 549 → 499, stock 24 → 20. Nothing in the shop had changed; the export
 * simply sent whatever WooCommerce held, and what it held was stale because
 * the product import deliberately does not write price (the inventory sync
 * owns pricing, for simple products and variations alike).
 *
 * So the shop was overwriting Odoo with a number Odoo had given it, minus the
 * updates it had not been told about.
 *
 * The rule is narrow on purpose: a field is sent when it differs from what this
 * store last sent for it, and withheld when it does not. A merchant editing a
 * price in WooCommerce still exports it — that is a change. A merchant pressing
 * Update on an untouched product no longer rewrites Odoo.
 *
 * A product that has never been exported has no baseline, so everything is sent
 * and the first export behaves exactly as before.
 *
 * @param int    $product_id WooCommerce product id.
 * @param string $field      Short field name, e.g. 'price' or 'stock'.
 * @param mixed  $value      Value about to be exported.
 * @return bool True when the value should be sent.
 */
function erp7sync_export_value_changed( $product_id, $field, $value ) {
	$product_id = absint( $product_id );
	if ( ! $product_id ) {
		return true;
	}

	/**
	 * Send every field on every export, as before this guard existed.
	 *
	 * @param bool   $always     Whether to skip the comparison entirely.
	 * @param int    $product_id WooCommerce product id.
	 * @param string $field      Field being considered.
	 */
	if ( (bool) apply_filters( 'erp7sync_export_always_send', false, $product_id, $field ) ) {
		return true;
	}

	$key  = '_erp7sync_exported_' . sanitize_key( $field );
	$last = get_post_meta( $product_id, $key, true );

	// Never exported this field before: no baseline, so send it.
	if ( '' === $last || null === $last ) {
		return true;
	}

	// Compare numbers as numbers. The baseline is stored as the formatted
	// string the export sent ("499.00"), but callers may hold a float, and
	// (string) 499.00 is "499" — which would read as a change on every single
	// export and defeat the whole guard.
	if ( is_numeric( $last ) && is_numeric( $value ) ) {
		return abs( (float) $last - (float) $value ) > 0.00001;
	}

	return (string) $last !== (string) $value;
}

/**
 * Record what was exported, so the next export can tell what changed.
 *
 * Written only once the service has accepted the payload: storing it at
 * dispatch would let a failed export mark a value as "already sent", and the
 * next run would withhold it — leaving Odoo permanently behind.
 *
 * @param int   $product_id WooCommerce product id.
 * @param array $values     field => value pairs that were sent.
 * @return void
 */
function erp7sync_remember_exported_values( $product_id, array $values ) {
	$product_id = absint( $product_id );
	if ( ! $product_id ) {
		return;
	}
	foreach ( $values as $field => $value ) {
		update_post_meta( $product_id, '_erp7sync_exported_' . sanitize_key( $field ), (string) $value );
	}
}

/**
 * Tally what a product import actually did, so the summary can stop guessing.
 *
 * Reported from testing: "Products Created: 37" when three products had been
 * created. The number was never a count of creations — the screen falls back to
 * completed queue rows, and a row completes whether the product was created,
 * updated, or skipped because nothing had changed. Thirty-seven rows finished;
 * three products were new.
 *
 * The import knows which of the three happened at the moment it happens. This
 * records it, scoped to the run so a new import does not inherit the last one's
 * figures.
 *
 * @param string $outcome 'created', 'updated' or 'skipped'.
 * @return void
 */
function erp7sync_count_import_outcome( $outcome, $product_id = 0 ) {
	$outcome = in_array( $outcome, array( 'created', 'updated', 'skipped', 'no_sku' ), true ) ? $outcome : 'skipped';

	// Remembered for the rest of this request so the lines written afterwards
	// can say what happened. The import returns only a product id, and it
	// returns one whether the product was created or skipped — which is why a
	// skipped product was being logged as "imported →".
	if ( $product_id ) {
		erp7sync_remember_import_outcome( (int) $product_id, $outcome );
	}

	$tally = get_option( 'erp7sync_product_import_outcomes', array() );
	$tally = is_array( $tally ) ? $tally : array();

	// Scoped to the run that is in progress. Without this the counts would be
	// cumulative across every import the store has ever done.
	$run = (string) get_option( 'erp7sync_realtime_sync_started_at', '' );
	if ( ! isset( $tally['run'] ) || $tally['run'] !== $run ) {
		$tally = array( 'run' => $run, 'created' => 0, 'updated' => 0, 'skipped' => 0, 'no_sku' => 0 );
	}

	$tally[ $outcome ] = isset( $tally[ $outcome ] ) ? (int) $tally[ $outcome ] + 1 : 1;
	update_option( 'erp7sync_product_import_outcomes', $tally, false );
}

/**
 * What the current import run has done so far.
 *
 * @return array{created:int,updated:int,skipped:int}
 */
function erp7sync_import_outcomes() {
	$tally = get_option( 'erp7sync_product_import_outcomes', array() );
	$tally = is_array( $tally ) ? $tally : array();
	$run   = (string) get_option( 'erp7sync_realtime_sync_started_at', '' );

	// A tally from a previous run describes nothing about this one.
	if ( ! isset( $tally['run'] ) || $tally['run'] !== $run ) {
		return array( 'created' => 0, 'updated' => 0, 'skipped' => 0, 'no_sku' => 0 );
	}

	return array(
		'created' => (int) ( $tally['created'] ?? 0 ),
		'updated' => (int) ( $tally['updated'] ?? 0 ),
		'skipped' => (int) ( $tally['skipped'] ?? 0 ),
		// Products Odoo holds that carry nothing in the field this store matches
		// on. Counted separately because it is one fixable cause with one
		// answer, not a scatter of unrelated failures.
		'no_sku'  => (int) ( $tally['no_sku'] ?? 0 ),
	);
}

/**
 * Remember, for this request, what an import did to one product.
 *
 * @param int    $product_id WooCommerce product id.
 * @param string $outcome    'created', 'updated' or 'skipped'.
 * @return void
 */
function erp7sync_remember_import_outcome( $product_id, $outcome ) {
	$map = erp7sync_import_outcome_map();
	$map[ (int) $product_id ] = (string) $outcome;
	erp7sync_import_outcome_map( $map );
}

/**
 * What the import did to this product in this request, if it said.
 *
 * @param int $product_id WooCommerce product id.
 * @return string 'created', 'updated', 'skipped', or '' when unrecorded.
 */
function erp7sync_last_import_outcome( $product_id ) {
	$map = erp7sync_import_outcome_map();

	return isset( $map[ (int) $product_id ] ) ? $map[ (int) $product_id ] : '';
}

/**
 * Request-scoped store for per-product import outcomes.
 *
 * Deliberately not persisted: it exists to let the lines written immediately
 * after an import describe it accurately, and a stale value from an earlier
 * request would be worse than none.
 *
 * @param array|null $set Replacement map, or null to read.
 * @return array
 */
function erp7sync_import_outcome_map( $set = null ) {
	static $map = array();
	if ( is_array( $set ) ) {
		$map = $set;
	}

	return $map;
}

/**
 * Which Odoo text belongs in which WooCommerce description.
 *
 * Odoo keeps two and they are not interchangeable. `description` is the
 * INTERNAL note — picking instructions, supplier remarks, margins, whatever
 * staff write for each other. `description_sale` is the text Odoo itself puts
 * in front of customers on quotations and invoices.
 *
 * The import put the internal one into WooCommerce's long description, which is
 * the body of the public product page, so whatever was in Odoo's internal notes
 * was published to the storefront.
 *
 * Extracted from the import loop so the choice can be tested without an Odoo
 * connection and a product: it is a privacy rule, and a privacy rule asserted
 * only by reading the source is one nobody checks again.
 *
 * @param array $odoo_data      Product payload from Odoo.
 * @param bool  $want_internal  Whether the store opted into publishing the note.
 * @return array{long:?string,short:?string} Null means "leave what WooCommerce has".
 */
function erp7sync_import_description_targets( array $odoo_data, $want_internal = false ) {
	$sale     = array_key_exists( 'description_sale', $odoo_data ) ? $odoo_data['description_sale'] : null;
	$internal = array_key_exists( 'description', $odoo_data ) ? $odoo_data['description'] : null;

	if ( $want_internal ) {
		// Exactly what this used to do, for a store that asks for it back.
		return array( 'long' => $internal, 'short' => $sale );
	}

	// One text, one place: the same paragraph in both prints twice on the page.
	return array( 'long' => $sale, 'short' => null );
}

/**
 * Whether this customer's role is one the store exports.
 *
 * "Only users with the selected roles are exported" was true of the scheduled
 * run and the Start Export button, and not of the live update when a customer
 * is saved — which read no roles at all. A store with none selected exported
 * nothing in bulk while every customer edit went to Odoo one at a time.
 *
 * A guest has no WordPress user and is governed by the guest switch instead, so
 * "not a user" is not the same answer as "wrong role" and this returns true for
 * it rather than blocking a path it does not own.
 *
 * @param int        $user_id       WordPress user id, or 0 for a guest.
 * @param array|null $export_roles  Selected roles; read from settings when null.
 * @return bool
 */
function erp7sync_customer_role_allowed( $user_id, $export_roles = null ) {
	if ( null === $export_roles ) {
		$settings      = get_option( 'erp7sync_integration_settings', array() );
		$export_roles  = is_array( $settings ) && isset( $settings['customer_export_roles'] ) && is_array( $settings['customer_export_roles'] )
			? $settings['customer_export_roles']
			: array();
	}
	$export_roles = is_array( $export_roles ) ? $export_roles : array();

	$user = $user_id ? get_userdata( (int) $user_id ) : false;
	if ( ! $user ) {
		// Not a registered customer: the guest setting decides, not this.
		return true;
	}

	if ( empty( $export_roles ) ) {
		return false;
	}

	$roles = is_array( $user->roles ) ? $user->roles : array();

	return (bool) array_intersect( $export_roles, $roles );
}

/**
 * The price an export should send: what a customer actually pays.
 *
 * WooCommerce keeps a regular price and an optional sale price, and the active
 * price is the sale price whenever one is set. Odoo's product.template has one
 * list_price, so something has to decide which number goes there.
 *
 * Reported from testing: a product on sale at 150 with a regular price of 200
 * arrived in Odoo as 200, while the field's help text said regular and sale
 * price are both sent. The variation path already resolved this the same way —
 * it has always preferred the sale price when there is one — so simple products
 * were the inconsistent case rather than a deliberate decision.
 *
 * @param array $product_data Export payload holding 'price' and 'sale_price'.
 * @return float
 */
function erp7sync_effective_export_price( array $product_data ) {
	$sale = isset( $product_data['sale_price'] ) ? (float) $product_data['sale_price'] : 0.0;
	if ( $sale > 0 ) {
		return round( $sale, 2 );
	}

	$regular = isset( $product_data['price'] ) ? (float) $product_data['price'] : 0.0;

	return round( max( 0, $regular ), 2 );
}

/**
 * Cap the values inside one settings array, rather than dropping the array.
 *
 * Same limits as the sweep that calls it — an oversized list or string is
 * reported as omitted — applied per entry so that one long value cannot take
 * every setting beside it with it.
 *
 * @param array $values Settings, already stripped of credentials.
 * @return array
 */
function erp7sync_cap_support_value_list( array $values ) {
	$capped = array();
	foreach ( $values as $key => $value ) {
		if ( is_object( $value ) ) {
			$capped[ $key ] = '(object)';
			continue;
		}
		if ( is_array( $value ) ) {
			$encoded        = wp_json_encode( $value );
			$capped[ $key ] = ( is_string( $encoded ) && strlen( $encoded ) <= 4000 )
				? $value
				: array( '_omitted' => 'too large', '_items' => count( $value ) );
			continue;
		}
		if ( is_string( $value ) && strlen( $value ) > 4000 ) {
			$capped[ $key ] = '(' . strlen( $value ) . ' characters, omitted)';
			continue;
		}
		$capped[ $key ] = $value;
	}
	return $capped;
}

/**
 * The store's settings, safe to send to the service for support.
 *
 * Answers "how was this store configured when that run happened?" without
 * asking the merchant for access to their site — which is the whole reason it
 * exists. Every setting that changes behaviour is included, because the ones
 * that look irrelevant are exactly the ones that turn out to matter.
 *
 * SECRETS ARE REMOVED, not obscured:
 *
 *   - the Odoo password or API key, which the service already holds encrypted
 *     and must never be readable in a support view;
 *   - the username, which is a credential half;
 *   - the API token and webhook secret, which authenticate this store.
 *
 * Their PRESENCE is reported instead, because "is a key saved at all?" is a
 * real support question and the answer needs no secret to give.
 *
 * @param bool $with_layout Include the map of where each setting sits on the
 *                          plugin's screens. On by default, because the push
 *                          is the connector's only copy; a live diagnostics
 *                          read turns it off, since the connector already
 *                          holds a layout and sending 18KB of it on every log
 *                          read would be waste.
 * @return array
 */
function erp7sync_settings_for_support( $with_layout = true ) {
	global $wpdb;

	// Every setting this plugin stores, found rather than listed. A hand-kept
	// list of option names is the version of this that goes stale: the setting
	// added last month is the one support ends up asking the merchant about.
	$rows = $wpdb->get_results(
		"SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'erp7sync%'",
		ARRAY_A
	);
	$rows = is_array( $rows ) ? $rows : array();

	// Named explicitly rather than pattern-matched: a regex over key names
	// would quietly start leaking the day someone adds `odoo_secret_2`.
	$secret_options = array(
		'erp7sync_password',
		'erp7sync_username',
		'erp7sync_api_token',
		'erp7sync_order_sync_webhook_secret',
		'erp7sync_subscription_return_token',
		'erp7sync_registered_credentials_hash',
	);

	// Bulk, not configuration. These hold recorded activity that the service
	// already has its own copy of, and sending them would turn a settings
	// snapshot into a log shipment.
	$bulk_options = array(
		'erp7sync_realtime_sync_logs',
		'erp7sync_connector_pricing_plans_last',
	);

	// Same rules, for the keys inside the settings blob.
	$secret_keys = array( 'password', 'odoo_password', 'username', 'odoo_username', 'api_token', 'token', 'webhook_secret', 'secret' );

	$safe = array();

	// Seeded first, so a credential that has never been saved reports "no"
	// rather than vanishing from the snapshot — support asking "is a key set?"
	// should get an answer, not silence.
	foreach ( $secret_options as $secret_option ) {
		$safe[ '_has_' . $secret_option ] = 'no';
	}
	$safe['_has_odoo_credential'] = 'no';
	$safe['_has_odoo_username']   = 'no';

	foreach ( $rows as $row ) {
		$name = isset( $row['option_name'] ) ? $row['option_name'] : '';
		if ( '' === $name || in_array( $name, $bulk_options, true ) ) {
			continue;
		}
		if ( in_array( $name, $secret_options, true ) ) {
			// Presence, never content.
			$safe[ '_has_' . $name ] = ( '' !== (string) $row['option_value'] ) ? 'yes' : 'no';
			continue;
		}

		$value = maybe_unserialize( $row['option_value'] );

		if ( 'erp7sync_integration_settings' === $name ) {
			$value = is_array( $value ) ? $value : array();
			$safe['_has_odoo_credential'] = ! empty( $value['password'] ) ? 'yes' : 'no';
			$safe['_has_odoo_username']   = ! empty( $value['username'] ) ? 'yes' : 'no';
			foreach ( $secret_keys as $secret_key ) {
				unset( $value[ $secret_key ] );
			}
		}

		if ( is_object( $value ) ) {
			// Objects do not survive the trip as anything useful, and their
			// properties are not settings.
			$safe[ $name ] = '(object)';
			continue;
		}

		if ( is_array( $value ) ) {
			// The unified settings blob is not one value: it is the option most
			// of the settings actually live in. Measuring it whole put it over
			// the cap, so all 125 of them were replaced by "too large" and the
			// support view could only show the handful that also exist as
			// standalone options — the opposite of what this is for. Cap its
			// entries one at a time instead, so an oversized list inside it is
			// the only thing dropped.
			if ( 'erp7sync_integration_settings' === $name ) {
				$safe[ $name ] = erp7sync_cap_support_value_list( $value );
				continue;
			}
			$encoded = wp_json_encode( $value );
			if ( ! is_string( $encoded ) || strlen( $encoded ) > 4000 ) {
				$safe[ $name ] = array( '_omitted' => 'too large', '_items' => count( $value ) );
				continue;
			}
		} elseif ( is_string( $value ) && strlen( $value ) > 4000 ) {
			$safe[ $name ] = '(' . strlen( $value ) . ' characters, omitted)';
			continue;
		}

		$safe[ $name ] = $value;
	}

	// Where the store runs, which is half of most support answers and is not
	// stored in any option.
	// A WooCommerce setting the plugin's own Inventory screen renders. The
	// sweep above only collects erp7sync% options, so without this support
	// would see the field named in the settings layout and no value against
	// it — and this is the answer to "stock syncs but sold-out products are
	// still on the shop", which is a question support actually gets.
	$safe['woocommerce_hide_out_of_stock_items'] = (string) get_option( 'woocommerce_hide_out_of_stock_items', 'no' );

	$safe['_plugin_version'] = defined( 'ERP7SYNC_VERSION' ) ? ERP7SYNC_VERSION : '';
	$safe['_wc_version']     = defined( 'WC_VERSION' ) ? WC_VERSION : '';
	$safe['_wp_version']     = get_bloginfo( 'version' );
	$safe['_php_version']    = PHP_VERSION;
	$safe['_wp_cron_disabled'] = ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) ? 'yes' : 'no';
	$safe['_wp_debug']       = ( defined( 'WP_DEBUG' ) && WP_DEBUG ) ? 'yes' : 'no';
	$safe['_hpos_enabled']   = ( class_exists( '\\Automattic\\WooCommerce\\Utilities\\OrderUtil' )
		&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) ? 'yes' : 'no';
	$safe['_memory_limit']   = (string) ini_get( 'memory_limit' );
	$safe['_max_execution_time'] = (string) ini_get( 'max_execution_time' );
	$safe['_timezone']       = wp_timezone_string();
	$safe['_reported_at']    = gmdate( 'c' );

	// Which of this plugin's own schedules are actually armed. "The cron is on
	// in settings" and "WordPress has an event for it" are different facts, and
	// the gap between them is a recurring support answer.
	$scheduled = array();
	foreach ( array(
		'erp7sync_sync_products',
		'erp7sync_sync_price',
		'erp7sync_sync_stock',
		'erp7sync_sync_orders',
		'erp7sync_sync_customers',
		'erp7sync_import_orders',
		'erp7sync_import_customers',
		'erp7sync_import_refunds',
		'erp7sync_process_api_queue',
		'erp7sync_process_api_queue_all',
		'erp7sync_process_api_queue_products',
		'erp7sync_process_api_queue_product_import',
		'erp7sync_process_api_queue_order_import',
		'erp7sync_process_api_queue_inventory_sync',
		'erp7sync_process_api_queue_customers',
		'erp7sync_process_queue',
		'erp7sync_connection_monitor',
		'erp7sync_daily_cache_refresh',
		'erp7sync_refresh_usage',
		'erp7sync_cleanup_logs',
		'erp7sync_cleanup_api_queue',
	) as $hook ) {
		$next = wp_next_scheduled( $hook );
		if ( $next ) {
			$scheduled[ $hook ] = gmdate( 'c', $next );
		}
	}
	$safe['_scheduled'] = $scheduled;

	// The connection form writes the Odoo credentials into the settings blob, but
	// the plugin also has standalone options of the same name from an earlier
	// layout. Both are reported as presence flags above, and a store using the
	// blob would otherwise be told its API key is NOT SET — which is worse than
	// saying nothing, because an operator would act on it. So the field-named
	// flag answers "is this credential set anywhere".
	if ( 'yes' === $safe['_has_odoo_credential'] ) {
		$safe['_has_erp7sync_password'] = 'yes';
	}
	if ( 'yes' === $safe['_has_odoo_username'] ) {
		$safe['_has_erp7sync_username'] = 'yes';
	}

	// Where each setting sits on the plugin's own screens, so the support view
	// can be laid out the way the merchant's is. Loaded here rather than on
	// every request: nothing else reads it.
	if ( $with_layout ) {
		$layout_file = defined( 'ERP7SYNC_PLUGIN_DIR' ) ? ERP7SYNC_PLUGIN_DIR . 'includes/settings-layout.php' : __DIR__ . '/settings-layout.php';
		if ( ! function_exists( 'erp7sync_settings_layout' ) && file_exists( $layout_file ) ) {
			require_once $layout_file;
		}
		if ( function_exists( 'erp7sync_settings_layout' ) ) {
			$safe['_layout'] = erp7sync_settings_layout();
		}
	}

	/**
	 * Filter what a store reports about itself for support.
	 *
	 * @param array $safe Redacted settings.
	 * @param array $rows The raw option rows, for reference.
	 */
	return (array) apply_filters( 'erp7sync_settings_for_support', $safe, $rows );
}

/**
 * The review-prompt policy, as the connector currently has it.
 *
 * Cached like the announcements beside it, with the same negative-cache
 * sentinel: a connector that cannot be reached, or an older one with no such
 * endpoint, must not be asked again on every page load.
 *
 * The default is off. A store whose connector says nothing behaves exactly as
 * it did before this existed — which is the rule for every new setting here.
 *
 * @return array{enabled:bool,min_days:int,url:string}
 */
function erp7sync_review_prompt_policy() {
	$erp7sync_off = array( 'enabled' => false, 'min_days' => 10, 'url' => '' );

	$cached = get_transient( 'erp7sync_review_prompt_policy' );
	if ( false !== $cached ) {
		return is_array( $cached ) ? $cached : $erp7sync_off;
	}

	if ( ! erp7sync_ensure_class( 'ERP7Sync_Middleware_API' ) ) {
		return $erp7sync_off;
	}

	$api    = new ERP7Sync_Middleware_API();
	$result = $api->get_review_prompt();
	if ( is_wp_error( $result ) || ! is_array( $result ) || ! isset( $result['data'] ) || ! is_array( $result['data'] ) ) {
		// 'none' rather than the array, so a failure is remembered briefly and
		// a store with an older connector does not call it every page load.
		set_transient( 'erp7sync_review_prompt_policy', 'none', 15 * MINUTE_IN_SECONDS );
		return $erp7sync_off;
	}

	$data  = $result['data'];
	$days  = isset( $data['min_days'] ) ? absint( $data['min_days'] ) : 10;
	$url   = isset( $data['url'] ) ? trim( (string) $data['url'] ) : '';
	$policy = array(
		'enabled'  => ! empty( $data['enabled'] ),
		'min_days' => min( 365, max( 1, $days ) ),
		// Opened in the merchant's browser, so https or nothing.
		'url'      => ( 0 === stripos( $url, 'https://' ) ) ? esc_url_raw( $url ) : '',
	);

	set_transient( 'erp7sync_review_prompt_policy', $policy, HOUR_IN_SECONDS );
	return $policy;
}

/**
 * Where "Leave a review" goes.
 *
 * The plugin's own WordPress.org page unless the connector names another, so
 * the link keeps working on a store that has never connected.
 *
 * @return string
 */
function erp7sync_review_url_default() {
	return 'https://wordpress.org/support/plugin/erp7-solutions-sync-for-odoo-and-woocommerce/reviews/#new-post';
}

/**
 * The same link, allowing for a connector override.
 *
 * Reads the policy, so it reaches the network on a cold cache — only call it
 * somewhere that has already decided this store is being asked. The footer
 * link uses erp7sync_review_url_default() instead, precisely because it is
 * drawn on every screen.
 *
 * @return string
 */
function erp7sync_review_url() {
	$policy = erp7sync_review_prompt_policy();
	if ( ! empty( $policy['url'] ) ) {
		return $policy['url'];
	}
	return erp7sync_review_url_default();
}

/**
 * Should this store be asked to leave a review?
 *
 * Asked once, ever. Every condition has to hold, and the one that matters most
 * is that the plugin has visibly worked: a store whose syncs are failing is the
 * one most likely to answer with one star, and asking it is both bad for the
 * rating and rude.
 *
 * @return bool
 */
function erp7sync_should_ask_for_review() {
	// Answered already — whichever way. Checked first because it is the common
	// case and costs nothing.
	if ( get_option( 'erp7sync_review_done' ) ) {
		return false;
	}

	// Who may see it is a question about the viewer, and is asked where the
	// card is drawn. This function answers only whether the STORE has earned
	// the ask, so it can be reasoned about without a logged-in user.
	//
	// EVERY local condition is settled before the connector is asked anything.
	// Reading the policy is an HTTP call, and this runs on the Dashboard of
	// every store on every load: a store that cannot qualify must cost nothing.
	// WordPress.org's rule, and this plugin's, is that nothing reaches the
	// service before the merchant has connected Odoo — and a store that has
	// never synced has never connected.
	$installed = function_exists( 'erp7sync_installed_at' ) ? erp7sync_installed_at() : (string) get_option( 'erp7sync_installed_at', '' );
	if ( '' === $installed ) {
		return false;
	}
	$since = strtotime( $installed );
	if ( ! $since ) {
		return false;
	}

	// Has it ever actually worked? Any flow counts: a store that imports
	// products and never exports an order has still been served. This is also
	// the condition that keeps an unconnected store off the network, so it is
	// checked before the policy rather than after.
	$erp7sync_done = 0;
	foreach ( array( 'erp7sync_order_export_successful', 'erp7sync_product_export_successful', 'erp7sync_product_import_successful', 'erp7sync_customer_export_successful' ) as $erp7sync_counter ) {
		$erp7sync_done += (int) get_option( $erp7sync_counter, 0 );
	}
	if ( $erp7sync_done < 1 ) {
		return false;
	}

	// Only now, for a store that has connected Odoo and seen it work.
	$policy = erp7sync_review_prompt_policy();
	if ( empty( $policy['enabled'] ) ) {
		return false;
	}

	if ( ( time() - $since ) < ( (int) $policy['min_days'] * DAY_IN_SECONDS ) ) {
		return false;
	}

	return true;
}

/**
 * Mark the ask as answered, whichever button was pressed.
 *
 * One ask, ever: leaving a review, saying you already have, and dismissing all
 * end here. There is no snooze — the footer link below is the way back for
 * anyone who changes their mind.
 */
function erp7sync_review_mark_done() {
	update_option( 'erp7sync_review_done', '1', false );
}

/**
 * The permanent review link in the footer of this plugin's own screens.
 *
 * The card can be dismissed for good, so without this there would be no route
 * left for a merchant who decides later. A plain link: it asks the connector
 * nothing, respects no gate, and works on a store that has never connected.
 *
 * Only on this plugin's screens — replacing WordPress's footer line across
 * wp-admin is not ours to do.
 *
 * @param string $text The footer text WordPress is about to print.
 * @return string
 */
function erp7sync_review_footer_link( $text ) {
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( ! $screen || false === strpos( (string) $screen->id, 'erp7sync' ) ) {
		return $text;
	}

	return sprintf(
		/* translators: 1: plugin name and version, 2: link to leave a review */
		'%1$s &nbsp;&nbsp; %2$s',
		esc_html( sprintf( 'ERP7 Sync for Odoo %s', defined( 'ERP7SYNC_VERSION' ) ? ERP7SYNC_VERSION : '' ) ),
		sprintf(
			/* translators: %s: link to leave a review on WordPress.org */
			esc_html__( 'Finding it useful? %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			sprintf(
				'<a href="%1$s" target="_blank" rel="noopener noreferrer"><strong>%2$s</strong></a>',
				esc_url( erp7sync_review_url_default() ),
				esc_html__( 'Leave a review', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
			)
		)
	);
}
add_filter( 'admin_footer_text', 'erp7sync_review_footer_link' );

/**
 * The review card, drawn under any connector announcement on the Dashboard.
 *
 * Deliberately not an admin_notices banner: nothing of this plugin's runs on
 * every admin page load, and a review ask is the last thing that should be the
 * exception.
 */
function erp7sync_render_review_prompt() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}
	if ( ! erp7sync_should_ask_for_review() ) {
		return;
	}

	// What the plugin has actually done for this store. The ask is only
	// defensible because of these numbers, so they are in the sentence.
	$erp7sync_orders   = (int) get_option( 'erp7sync_order_export_successful', 0 );
	$erp7sync_products = (int) get_option( 'erp7sync_product_export_successful', 0 ) + (int) get_option( 'erp7sync_product_import_successful', 0 );
	?>
	<div class="erp7sync-card erp7sync-review-prompt" id="erp7sync-review-prompt">
		<button type="button" class="erp7sync-review-prompt__close" aria-label="<?php esc_attr_e( 'Dismiss', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>" data-erp7sync-review="dismiss">&times;</button>
		<h2><?php esc_html_e( 'Is the Odoo sync doing its job?', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h2>
		<p>
			<?php
			printf(
				/* translators: 1: number of orders sent to Odoo, 2: number of products */
				esc_html__( 'You have sent %1$s and %2$s to Odoo since installing this plugin. If it has saved you some re-keying, a review on WordPress.org helps other shops find it.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				'<strong>' . esc_html( sprintf( _n( '%s order', '%s orders', $erp7sync_orders, 'erp7-solutions-sync-for-odoo-and-woocommerce' ), number_format_i18n( $erp7sync_orders ) ) ) . '</strong>',
				'<strong>' . esc_html( sprintf( _n( '%s product', '%s products', $erp7sync_products, 'erp7-solutions-sync-for-odoo-and-woocommerce' ), number_format_i18n( $erp7sync_products ) ) ) . '</strong>'
			);
			?>
		</p>
		<p class="erp7sync-review-prompt__actions">
			<a class="button button-primary" href="<?php echo esc_url( erp7sync_review_url() ); ?>" target="_blank" rel="noopener noreferrer" data-erp7sync-review="done"><?php esc_html_e( 'Leave a review', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></a>
			<button type="button" class="button-link" data-erp7sync-review="done"><?php esc_html_e( 'I already did', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></button>
		</p>
	</div>
	<?php
}

/**
 * Remember that the ask was answered. Any of the three buttons lands here.
 */
function erp7sync_ajax_review_done() {
	check_ajax_referer( 'erp7sync_nonce', 'nonce' );
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
	}
	erp7sync_review_mark_done();
	wp_send_json_success();
}
add_action( 'wp_ajax_erp7sync_review_done', 'erp7sync_ajax_review_done' );

/**
 * What to tell the merchant about a line whose order came back from Odoo untaxed.
 *
 * Odoo answering with no tax has two causes that want different answers, and
 * one warning described only the first: it said the line "has tax_ids %s but
 * tax amount is 0. Check if tax IDs are valid in Odoo." That was printed for
 * every line whenever the order total carried no tax, whether or not the line
 * had any ids. On a line with none the list came out empty — "has tax_ids
 * but tax amount is 0" — and sent whoever was reading the log to go and
 * validate ids that had never been sent, past the earlier warnings that name
 * the real cause: no Odoo tax matched the rate WooCommerce charged.
 *
 * Ids Odoo declined to apply are worth checking. No ids at all is the mapping
 * having found nothing, so the thing to say is that the order went out
 * untaxed and where to fix it.
 *
 * @since 2.3.7
 *
 * @param int   $line_id sale.order.line id the warning is about.
 * @param array $tax_ids Tax ids the line carries, as Odoo returned them.
 * @return string The warning, without the "Order N: " prefix its caller adds.
 */
function erp7sync_zero_tax_line_notice( $line_id, $tax_ids = array() ) {
	// tax_ids comes straight off an Odoo read, so it can hold strings; and a
	// caller with no tax_ids field wraps a missing tax_id as array( '' ),
	// which is no ids rather than an id named "".
	$ids = array_values( array_filter( array_map( 'absint', (array) $tax_ids ) ) );

	if ( empty( $ids ) ) {
		return sprintf(
			erp7sync_log_text( 'Line %d carries no tax, so Odoo had none to calculate and the line went out untaxed. Set a default tax in the plugin settings, or add the tax matching your WooCommerce rate in Odoo.' ),
			absint( $line_id )
		);
	}

	return sprintf(
		erp7sync_log_text( 'Line %1$d has tax ids %2$s but the tax came back 0. Check that those ids are valid and active in Odoo.' ),
		absint( $line_id ),
		implode( ', ', $ids )
	);
}

/**
 * The reasons a deactivating store is offered, as the plugin ships them.
 *
 * This list is the fallback, and it is not a placeholder: it is the only
 * wording WordPress.org translates, so a French or German store sees the
 * question in its own language whenever the connector has no list of its own.
 * A connector list replaces it whole rather than adding to it.
 *
 * @since 2.3.7
 *
 * @return array[] Each entry: array( 'key' => string, 'label' => string ).
 */
function erp7sync_deactivation_default_reasons() {
	return array(
		array( 'key' => 'sync_not_working', 'label' => __( 'The sync did not work properly', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ),
		array( 'key' => 'too_slow', 'label' => __( 'It was too slow', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ),
		array( 'key' => 'missing_feature', 'label' => __( 'A feature I need is missing', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ),
		array( 'key' => 'too_complicated', 'label' => __( 'It was too complicated to set up', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ),
		array( 'key' => 'price', 'label' => __( 'The price did not suit me', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ),
		array( 'key' => 'found_another', 'label' => __( 'I switched to another plugin', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ),
		array( 'key' => 'temporary', 'label' => __( 'This is temporary — I will switch it back on', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ),
		array( 'key' => 'other', 'label' => __( 'Something else', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ),
	);
}

/**
 * One reason row, normalised, or null when it is not a reason.
 *
 * The connector serves this list, so every row here arrived over HTTP and is
 * about to be printed on an admin page and stored: a row without both a
 * slug-shaped key and a label is dropped rather than half-used.
 *
 * @since 2.3.7
 *
 * @param mixed $row A row as the connector sent it.
 * @return array|null array( 'key' => string, 'label' => string ), or null.
 */
function erp7sync_deactivation_reason_row( $row ) {
	if ( ! is_array( $row ) ) {
		return null;
	}
	// Not sanitize_key() on its own: it DELETES a space rather than replacing
	// it, so "Too Slow" came out as "tooslow" here while the connector, which
	// replaces runs of punctuation with an underscore, stored "too_slow". The
	// same text has to produce the same key on both sides or the answers to one
	// reason arrive under two.
	$key   = isset( $row['key'] ) ? strtolower( (string) $row['key'] ) : '';
	$key   = trim( preg_replace( '/[^a-z0-9]+/', '_', $key ), '_' );
	$key   = sanitize_key( substr( $key, 0, 64 ) );
	$label = isset( $row['label'] ) ? sanitize_text_field( (string) $row['label'] ) : '';
	$label = trim( $label );
	if ( '' === $key || '' === $label ) {
		return null;
	}
	return array( 'key' => $key, 'label' => mb_substr( $label, 0, 200 ) );
}

/**
 * The reasons to offer, the connector's list when it has one.
 *
 * Cached like the review-prompt policy beside it, with the same negative-cache
 * sentinel: a connector that cannot be reached, or an older one that has never
 * heard of this, must not be asked again every time the Plugins screen is
 * opened.
 *
 * Only call this once a caller has decided this store is going to be asked.
 * It reaches the network on a cold cache, and the Plugins screen is not the
 * place to spend a request on a merchant who is only passing through.
 *
 * @since 2.3.7
 *
 * @return array[] The shipped list, or the connector's.
 */
function erp7sync_deactivation_reasons() {
	$erp7sync_shipped = erp7sync_deactivation_default_reasons();

	$cached = get_transient( 'erp7sync_deactivation_reasons' );
	if ( false !== $cached ) {
		return ( is_array( $cached ) && ! empty( $cached ) ) ? $cached : $erp7sync_shipped;
	}

	if ( ! function_exists( 'erp7sync_ensure_class' ) || ! erp7sync_ensure_class( 'ERP7Sync_Middleware_API' ) ) {
		return $erp7sync_shipped;
	}

	$api    = new ERP7Sync_Middleware_API();
	$result = $api->get_deactivation_reasons();
	if ( is_wp_error( $result ) || ! is_array( $result ) || ! isset( $result['data'] ) || ! is_array( $result['data'] ) ) {
		// 'none' rather than the list, so a failure is remembered briefly and a
		// store on an older connector does not call it every time.
		set_transient( 'erp7sync_deactivation_reasons', 'none', 15 * MINUTE_IN_SECONDS );
		return $erp7sync_shipped;
	}

	$rows  = isset( $result['data']['reasons'] ) && is_array( $result['data']['reasons'] ) ? $result['data']['reasons'] : array();
	$clean = array();
	$seen  = array();
	foreach ( $rows as $row ) {
		$reason = erp7sync_deactivation_reason_row( $row );
		if ( null === $reason || isset( $seen[ $reason['key'] ] ) ) {
			continue;
		}
		$seen[ $reason['key'] ] = true;
		$clean[]                = $reason;
		if ( count( $clean ) >= 12 ) {
			break;
		}
	}

	// An empty answer is the connector's normal state until someone configures
	// a list, and it means "use the wording you ship" — so it is cached as the
	// answer it is, and the shipped list is what gets returned.
	set_transient( 'erp7sync_deactivation_reasons', empty( $clean ) ? 'none' : $clean, HOUR_IN_SECONDS );
	return empty( $clean ) ? $erp7sync_shipped : $clean;
}

/**
 * Should this store be asked why it is deactivating?
 *
 * Only a store that has connected: the answer travels on the goodbye ping,
 * which needs the connector token, so asking a store we cannot hear from would
 * collect an answer and drop it. That is also WordPress.org's rule and this
 * plugin's — nothing reaches the service before the merchant has connected
 * Odoo.
 *
 * @since 2.3.7
 *
 * @return bool
 */
function erp7sync_should_ask_why_deactivating() {
	$token = get_option( 'erp7sync_api_token', '' );
	return is_string( $token ) && '' !== $token;
}

/**
 * Every WooCommerce shipping method, as "method_id:instance_id" => label, for
 * the shipping method to carrier mapping on the Orders tab. Each zone's
 * methods are listed with the zone's name, since two zones often have a
 * "Flat rate" each that ship with different carriers.
 *
 * @return array<string,string>
 */
function erp7sync_shipping_method_choices() {
	$choices = array();
	if ( ! class_exists( 'WC_Shipping_Zones' ) || ! class_exists( 'WC_Shipping_Zone' ) ) {
		return $choices;
	}
	$zones = array();
	foreach ( WC_Shipping_Zones::get_zones() as $zone_data ) {
		if ( isset( $zone_data['id'] ) ) {
			$zones[] = new WC_Shipping_Zone( (int) $zone_data['id'] );
		}
	}
	// Zone 0 holds the methods for places no other zone covers.
	$zones[] = new WC_Shipping_Zone( 0 );
	foreach ( $zones as $zone ) {
		$zone_name = 0 === (int) $zone->get_id()
			? __( 'Locations not covered by your other zones', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
			: $zone->get_zone_name();
		foreach ( $zone->get_shipping_methods() as $method ) {
			$instance = isset( $method->instance_id ) ? absint( $method->instance_id ) : 0;
			if ( ! $instance || empty( $method->id ) ) {
				continue;
			}
			$title = method_exists( $method, 'get_title' ) ? (string) $method->get_title() : (string) $method->id;
			$choices[ sanitize_key( $method->id ) . ':' . $instance ] = $zone_name . ' — ' . $title;
		}
	}
	return $choices;
}

/**
 * The shipping method to carrier mapping as it may be saved: keys of the form
 * "method_id:instance_id", values positive Odoo carrier ids. "No carrier" and
 * anything else are dropped.
 *
 * @param mixed $raw Posted map.
 * @return array<string,int>
 */
function erp7sync_sanitize_shipping_carrier_map( $raw ) {
	$clean = array();
	foreach ( is_array( $raw ) ? $raw : array() as $key => $carrier ) {
		$key = (string) $key;
		if ( ! preg_match( '/^[a-z0-9_\-]+:[1-9][0-9]*$/', $key ) ) {
			continue;
		}
		$carrier = is_scalar( $carrier ) && ctype_digit( (string) $carrier ) ? absint( $carrier ) : 0;
		if ( $carrier > 0 ) {
			$clean[ $key ] = $carrier;
		}
	}
	return $clean;
}

/**
 * The Odoo carrier an order ships with, from its first shipping method and
 * the mapping on the Orders tab; 0 when the method is not mapped or the order
 * has no shipping.
 *
 * @param WC_Order $order Order.
 * @return int
 */
function erp7sync_order_shipping_carrier_id( $order ) {
	if ( ! $order || ! is_callable( array( $order, 'get_shipping_methods' ) ) ) {
		return 0;
	}
	$settings = get_option( 'erp7sync_integration_settings', array() );
	$map      = erp7sync_sanitize_shipping_carrier_map( is_array( $settings ) && isset( $settings['order_shipping_carrier_map'] ) ? $settings['order_shipping_carrier_map'] : array() );
	if ( empty( $map ) ) {
		return 0;
	}
	foreach ( $order->get_shipping_methods() as $item ) {
		$key = sanitize_key( (string) $item->get_method_id() ) . ':' . absint( $item->get_instance_id() );
		return isset( $map[ $key ] ) ? (int) $map[ $key ] : 0;
	}
	return 0;
}
