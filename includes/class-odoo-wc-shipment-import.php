<?php
/**
 * Shipping status from Odoo to WooCommerce.
 *
 * Stores that ship from Odoo (labels printed there, deliveries validated
 * there) want the WooCommerce order to show it. With "Get shipping status
 * from Odoo" on, open orders that are in Odoo are checked hourly, in one
 * connector request per batch; an order whose Odoo deliveries are all done
 * gets its tracking numbers (through WooCommerce Shipment Tracking or
 * Advanced Shipment Tracking when installed, otherwise shown in the order
 * emails), a private note, and is marked Completed unless the store turned
 * that off.
 *
 * @package ERP7Sync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Imports shipped status and tracking from Odoo.
 */
class ERP7Sync_Shipment_Import {

	const HOOK         = 'erp7sync_import_shipments';
	const SHIPPED_META = '_erp7sync_odoo_shipped';
	const TRACKING_META = '_erp7sync_odoo_tracking';

	/**
	 * Hooks: the schedule, the job, and the order emails.
	 */
	public static function register_hooks() {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( 'init', array( __CLASS__, 'maintain_schedule' ) );
		add_action( 'woocommerce_email_order_meta', array( __CLASS__, 'email_tracking' ), 20, 4 );
	}

	/**
	 * Whether the store asked for it.
	 *
	 * @return bool
	 */
	public static function enabled() {
		return 'yes' === erp7sync_get_setting( 'order_shipment_import', 'no' );
	}

	/**
	 * Keep the hourly job scheduled exactly while the setting is on.
	 */
	public static function maintain_schedule() {
		$next = wp_next_scheduled( self::HOOK );
		if ( self::enabled() && ! $next ) {
			wp_schedule_event( time() + 300, 'hourly', self::HOOK );
		} elseif ( ! self::enabled() && $next ) {
			wp_clear_scheduled_hook( self::HOOK );
		}
	}

	/**
	 * Check open orders in Odoo and apply what shipped.
	 *
	 * @return int Orders marked shipped.
	 */
	public static function run() {
		if ( ! self::enabled() ) {
			return 0;
		}
		$ids = wc_get_orders(
			array(
				'type'         => 'shop_order',
				'status'       => array( 'processing', 'on-hold' ),
				'limit'        => 100,
				'return'       => 'ids',
				'date_created' => '>' . strtotime( '-60 days' ),
				'meta_query'   => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one bounded batch per hour.
					'relation' => 'AND',
					array( 'key' => '_erp7sync_order_id', 'compare' => 'EXISTS' ),
					array( 'key' => self::SHIPPED_META, 'compare' => 'NOT EXISTS' ),
				),
			)
		);
		$by_odoo = array();
		foreach ( (array) $ids as $id ) {
			$odoo_id = absint( erp7sync_get_order_meta( wc_get_order( $id ), '_erp7sync_order_id', true ) );
			if ( $odoo_id ) {
				// A list: two WooCommerce orders can point at one Odoo order.
				$by_odoo[ $odoo_id ][] = (int) $id;
			}
		}
		if ( empty( $by_odoo ) ) {
			return 0;
		}

		$response = erp7sync_connector_request( 'POST', 'orders/delivery-status', array( 'order_ids' => array_keys( $by_odoo ) ), 30 );
		$logger   = class_exists( 'ERP7Sync_Logger' ) ? new ERP7Sync_Logger() : null;
		if ( is_wp_error( $response ) || (int) ( $response['code'] ?? 0 ) >= 300 || ! is_array( $response['data']['orders'] ?? null ) ) {
			if ( $logger ) {
				$reason = is_wp_error( $response ) ? $response->get_error_message() : ( $response['message'] ?? '' );
				$logger->warning( sprintf( erp7sync_log_text_fallback( 'Shipping status from Odoo could not be read: %s' ), $reason ), 'order' );
			}
			return 0;
		}

		$shipped = 0;
		foreach ( $response['data']['orders'] as $odoo_id => $info ) {
			if ( ! is_array( $info ) || empty( $info['shipped'] ) ) {
				continue;
			}
			foreach ( $by_odoo[ (int) $odoo_id ] ?? array() as $order_id ) {
				self::apply_shipped( wc_get_order( $order_id ), $info );
				++$shipped;
			}
		}
		return $shipped;
	}

	/**
	 * Put what Odoo shipped on the WooCommerce order.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $info  The connector's answer for it.
	 */
	public static function apply_shipped( $order, $info ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$carrier   = sanitize_text_field( (string) ( $info['carrier'] ?? '' ) );
		$numbers   = array_values( array_filter( array_map( 'sanitize_text_field', (array) ( $info['tracking'] ?? array() ) ) ) );
		$deliveries = implode( ', ', array_filter( array_map( static function ( $d ) {
			return is_array( $d ) && 'done' === ( $d['state'] ?? '' ) ? sanitize_text_field( (string) $d['name'] ) : '';
		}, (array) ( $info['deliveries'] ?? array() ) ) ) );

		$tracking = array();
		foreach ( $numbers as $number ) {
			$tracking[] = array( 'provider' => $carrier, 'number' => $number );
			// A shipment tracking plugin shows it in its own box and emails.
			if ( function_exists( 'wc_st_add_tracking_number' ) ) {
				wc_st_add_tracking_number( $order->get_id(), $number, $carrier, time() );
			}
		}
		$order = wc_get_order( $order->get_id() ); // The tracking plugin saved its own copy.
		$order->update_meta_data( self::TRACKING_META, $tracking );
		$order->update_meta_data( self::SHIPPED_META, current_time( 'mysql' ) );

		// These numbers came from Odoo: the tracking send must not post them back as new.
		if ( class_exists( 'ERP7Sync_Shipment_Tracking' ) ) {
			$sent = $order->get_meta( ERP7Sync_Shipment_Tracking::SENT_META, true );
			$sent = is_array( $sent ) ? $sent : array();
			foreach ( $numbers as $number ) {
				$sent[ strtolower( $number ) ] = 'shipped';
			}
			$order->update_meta_data( ERP7Sync_Shipment_Tracking::SENT_META, $sent );
		}
		$order->save();

		$list = $numbers ? implode( ', ', $numbers ) . ( $carrier ? ' (' . $carrier . ')' : '' ) : __( 'no tracking number', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		/* translators: 1: Odoo delivery reference(s), 2: tracking numbers with carrier */
		$note = sprintf( __( 'Shipped from Odoo (%1$s): %2$s.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $deliveries ? $deliveries : (string) ( $info['name'] ?? '' ), $list );

		if ( 'yes' === erp7sync_get_setting( 'order_shipment_complete', 'yes' ) && ! $order->has_status( 'completed' ) ) {
			$order->update_status( 'completed', $note );
		} else {
			$order->add_order_note( $note, false, false );
		}
	}

	/**
	 * The tracking in the order emails, when no tracking plugin shows it.
	 *
	 * @param WC_Order $order         Order.
	 * @param bool     $sent_to_admin Whether the email goes to the admin.
	 * @param bool     $plain_text    Plain text email.
	 * @param mixed    $email         The email.
	 */
	public static function email_tracking( $order, $sent_to_admin = false, $plain_text = false, $email = null ) {
		if ( ! $order instanceof WC_Order || function_exists( 'wc_st_add_tracking_number' ) ) {
			return;
		}
		$tracking = $order->get_meta( self::TRACKING_META, true );
		if ( ! is_array( $tracking ) || empty( $tracking ) ) {
			return;
		}
		$lines = array();
		foreach ( $tracking as $item ) {
			$lines[] = trim( ( $item['provider'] ?? '' ) . ' ' . ( $item['number'] ?? '' ) );
		}
		if ( $plain_text ) {
			echo "\n" . esc_html__( 'Tracking', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . ': ' . esc_html( implode( ', ', $lines ) ) . "\n";
			return;
		}
		echo '<h2>' . esc_html__( 'Tracking', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</h2><ul>';
		foreach ( $lines as $line ) {
			echo '<li>' . esc_html( $line ) . '</li>';
		}
		echo '</ul>';
	}
}

/**
 * erp7sync_log_text() where the log translation branch is merged, the text as is before.
 *
 * @param string $text Message.
 * @return string
 */
function erp7sync_log_text_fallback( $text ) {
	return function_exists( 'erp7sync_log_text' ) ? erp7sync_log_text( $text ) : $text;
}

ERP7Sync_Shipment_Import::register_hooks();
