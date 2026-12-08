<?php
/**
 * Mapped order fields, sent to Odoo again when an order's status changes.
 *
 * The export fills in the fields mapped on the Field Mapping tab as it creates
 * the order in Odoo, and nothing sent them after that: a store that maps the
 * order's status saw in Odoo only the status the order had that day.
 *
 * @package ERP7Sync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Sends an order's mapped fields to the order it already has in Odoo.
 */
class ERP7Sync_Order_Fields {

	/**
	 * Cron hook that sends one order's fields in the background.
	 */
	const SEND_HOOK = 'erp7sync_send_order_fields';

	/**
	 * How many times to wait for an order that is on its way to Odoo.
	 */
	const MAX_WAITS = 5;

	/**
	 * Fields the export works out from the order itself, or that Odoo moves
	 * through its own steps. Mapping onto one of them must not change an order
	 * that people are already working on in Odoo.
	 */
	const RESERVED = array(
		'partner_id',
		'partner_invoice_id',
		'partner_shipping_id',
		'date_order',
		'origin',
		'client_order_ref',
		'state',
		'team_id',
		'carrier_id',
		'note',
		'name',
		'company_id',
		'order_line',
	);

	/**
	 * Hook into status changes.
	 */
	public static function register_hooks() {
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_status_change' ), 20, 1 );
		add_action( self::SEND_HOOK, array( __CLASS__, 'send' ), 10, 2 );
	}

	/**
	 * Whether the store asked for this, and sends orders to Odoo at all.
	 *
	 * @return bool
	 */
	public static function enabled() {
		return 'yes' === erp7sync_get_setting( 'order_resend_fields_on_status', 'no' )
			&& erp7sync_flow_enabled( 'order_export' );
	}

	/**
	 * A status changed: send the order's fields shortly.
	 *
	 * In the background, because a status changes inside the customer's checkout
	 * and inside a payment gateway's callback, and neither should wait for Odoo.
	 *
	 * Every status counts. The export statuses choose which orders go to Odoo,
	 * and this one is already there.
	 *
	 * @param int $order_id Order id.
	 */
	public static function on_status_change( $order_id ) {
		$order_id = absint( $order_id );
		if ( ! $order_id || ! self::enabled() ) {
			return;
		}
		// Asked now, not when it is sent: by then an import has ended and would
		// no longer say that this status came from Odoo.
		if ( '' !== erp7sync_order_export_blocked_reason( $order_id ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		// Not in Odoo yet: its export will send whatever status it has by then.
		// Unless that export is already under way, and has read the old one.
		if ( ! self::odoo_id( $order ) && ! self::on_its_way( $order_id ) ) {
			return;
		}
		self::schedule( $order_id, 0, 15 );
	}

	/**
	 * Send one order's mapped fields to Odoo.
	 *
	 * @param int                     $order_id Order id.
	 * @param int                     $waited   How often this has waited for the order to reach Odoo.
	 * @param ERP7Sync_API_JSON2|null $api      Backend to send with; the store's own when null.
	 * @return bool Whether the fields were sent.
	 */
	public static function send( $order_id, $waited = 0, $api = null ) {
		$order_id = absint( $order_id );
		$order    = $order_id && self::enabled() ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof WC_Order || 'yes' === erp7sync_get_order_meta( $order, '_exclude_from_odoo', true ) ) {
			return false;
		}

		$odoo_id = self::odoo_id( $order );
		if ( ! $odoo_id ) {
			if ( (int) $waited < self::MAX_WAITS && self::on_its_way( $order_id ) ) {
				self::schedule( $order_id, (int) $waited + 1, 2 * MINUTE_IN_SECONDS );
			}
			return false;
		}

		$fields = erp7sync_order_mapped_fields( $order, self::RESERVED );
		if ( empty( $fields ) ) {
			return false;
		}

		$api    = $api ? $api : new ERP7Sync_API_JSON2();
		$logger = new ERP7Sync_Logger();
		// Never replayed: after a timeout Odoo may have carried it out, and a
		// rule in Odoo that acts on the field would act twice.
		$result = $api->write_record_once( 'sale.order', $odoo_id, $fields );
		if ( is_wp_error( $result ) ) {
			$logger->error( sprintf( erp7sync_log_text( 'Order %1$d: status %2$s was not sent to Odoo - %3$s' ), $order_id, $order->get_status(), $result->get_error_message() ), 'order' );
			$order->add_order_note(
				sprintf(
					/* translators: 1: WooCommerce order status, 2: reason */
					__( 'Odoo may not have this order\'s new status, %1$s: %2$s. It is sent again when the status next changes.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					wc_get_order_status_name( $order->get_status() ),
					rtrim( $result->get_error_message(), '.' )
				)
			);
			return false;
		}

		$logger->activity( sprintf( erp7sync_log_text( 'Order %1$d: status changed to %2$s, so %3$d mapped field(s) were sent to Odoo order %4$d.' ), $order_id, $order->get_status(), count( $fields ), $odoo_id ), 'order' );
		return true;
	}

	/**
	 * The order's id in Odoo, or 0.
	 *
	 * @param WC_Order $order Order.
	 * @return int
	 */
	private static function odoo_id( $order ) {
		return absint( erp7sync_get_order_meta( $order, '_erp7sync_order_id', true ) );
	}

	/**
	 * Whether the order is being sent to Odoo at this moment.
	 *
	 * @param int $order_id Order id.
	 * @return bool
	 */
	private static function on_its_way( $order_id ) {
		if ( get_transient( 'erp7sync_order_sync_' . $order_id ) ) {
			return true;
		}
		return erp7sync_ensure_class( 'ERP7Sync_Api_Queue' )
			&& ( new ERP7Sync_Api_Queue() )->find_active_duplicate( ERP7Sync_Api_Queue::TYPE_ORDER_EXPORT, array( 'order_id' => $order_id ) ) > 0;
	}

	/**
	 * Send an order's fields later, once.
	 *
	 * @param int $order_id Order id.
	 * @param int $waited   As send().
	 * @param int $delay    Seconds from now.
	 */
	private static function schedule( $order_id, $waited, $delay ) {
		$args = array( $order_id, $waited );
		if ( ! wp_next_scheduled( self::SEND_HOOK, $args ) ) {
			wp_schedule_single_event( time() + $delay, self::SEND_HOOK, $args );
		}
	}
}

ERP7Sync_Order_Fields::register_hooks();
