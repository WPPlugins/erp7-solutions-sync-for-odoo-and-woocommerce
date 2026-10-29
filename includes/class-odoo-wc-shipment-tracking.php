<?php
/**
 * Shipment tracking from WooCommerce to the order's delivery in Odoo.
 *
 * WooCommerce has no tracking field of its own: each shipping plugin stores
 * tracking its own way. Readers for the common plugins turn their storage into
 * one shape; a list of meta keys many smaller plugins use catches more; a
 * setting names any other key; and the erp7sync_order_tracking_items filter
 * lets any plugin hand trackings over itself. Only changes are sent, to the
 * connector's /orders/:id/tracking, which puts the numbers on the Odoo
 * delivery and notes what is new there and on the sales order; a private
 * note on the WooCommerce order says where it went.
 *
 * @package ERP7Sync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads trackings from shipping plugins and sends changes to Odoo.
 */
class ERP7Sync_Shipment_Tracking {

	/**
	 * Order meta holding what was last sent: number => status.
	 */
	const SENT_META = '_erp7sync_tracking_sent';

	/**
	 * Cron hook that sends one order's tracking in the background.
	 */
	const SEND_HOOK = 'erp7sync_send_order_tracking';

	/**
	 * Meta keys smaller plugins commonly store a tracking number under, with
	 * the keys they keep the carrier and link in.
	 *
	 * @var array<string, array{provider: string, url: string}>
	 */
	const COMMON_KEYS = array(
		'_tracking_number'          => array( 'provider' => '_tracking_provider', 'url' => '_tracking_url' ),
		'tracking_number'           => array( 'provider' => 'tracking_provider', 'url' => 'tracking_url' ),
		'_shipping_tracking_number' => array( 'provider' => '_shipping_provider', 'url' => '_shipping_tracking_url' ),
		'_tracking_code'            => array( 'provider' => '_tracking_carrier', 'url' => '_tracking_link' ),
	);

	/**
	 * Carrier slugs (as WooCommerce Shipment Tracking and AST save them) and their names.
	 *
	 * @var array<string, string>
	 */
	const CARRIER_NAMES = array(
		'dhl'         => 'DHL',
		'dhl-express' => 'DHL Express',
		'ups'         => 'UPS',
		'fedex'       => 'FedEx',
		'usps'        => 'USPS',
		'tnt'         => 'TNT',
		'dpd'         => 'DPD',
		'gls'         => 'GLS',
		'colissimo'   => 'Colissimo',
		'chronopost'  => 'Chronopost',
		'royal-mail'  => 'Royal Mail',
		'correos'     => 'Correos',
		'seur'        => 'SEUR',
		'postnl'      => 'PostNL',
		'bpost'       => 'bpost',
		'australia-post' => 'Australia Post',
		'canada-post' => 'Canada Post',
		'india-post'  => 'India Post',
		'bluedart'    => 'Blue Dart',
		'delhivery'   => 'Delhivery',
	);

	/**
	 * The sources a store can choose, and their labels.
	 *
	 * @return array<string, string>
	 */
	public static function sources() {
		return array(
			'auto'                 => __( 'Automatic: every plugin detected', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'wc_shipment_tracking' => __( 'WooCommerce Shipment Tracking / Advanced Shipment Tracking', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'aftership'            => __( 'AfterShip', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'yith'                 => __( 'YITH WooCommerce Order Tracking', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'germanized'           => __( 'Germanized shipments', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'custom'               => __( 'Only the custom meta keys below', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		);
	}

	/**
	 * Hook into order saves and status changes.
	 */
	public static function register_hooks() {
		add_action( 'woocommerce_update_order', array( __CLASS__, 'schedule' ), 20, 1 );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'schedule' ), 20, 1 );
		// Plugins that write tracking straight to post meta never save the order.
		add_action( 'added_post_meta', array( __CLASS__, 'on_post_meta' ), 20, 3 );
		add_action( 'updated_post_meta', array( __CLASS__, 'on_post_meta' ), 20, 3 );
		add_action( self::SEND_HOOK, array( __CLASS__, 'send' ), 10, 1 );
	}

	/**
	 * Whether sending tracking is switched on.
	 *
	 * @return bool
	 */
	public static function enabled() {
		return 'yes' === erp7sync_get_setting( 'order_tracking_sync', 'no' );
	}

	/**
	 * Post meta written for an order: schedule a send if it may be tracking.
	 *
	 * @param int    $meta_id  Meta id.
	 * @param int    $post_id  Post id.
	 * @param string $meta_key Meta key.
	 */
	public static function on_post_meta( $meta_id, $post_id, $meta_key ) {
		if ( self::SENT_META === $meta_key || ! self::enabled() ) {
			return;
		}
		$keys = array_merge( array( '_wc_shipment_tracking_items', '_aftership_tracking_number', 'ywot_tracking_code' ), array_keys( self::COMMON_KEYS ), self::custom_keys() );
		if ( in_array( $meta_key, $keys, true ) && 'shop_order' === get_post_type( $post_id ) ) {
			self::schedule( $post_id );
		}
	}

	/**
	 * Send an order's tracking shortly, in the background, once.
	 *
	 * @param int $order_id Order id.
	 */
	public static function schedule( $order_id ) {
		$order_id = absint( $order_id );
		if ( ! $order_id || ! self::enabled() ) {
			return;
		}
		if ( ! wp_next_scheduled( self::SEND_HOOK, array( $order_id ) ) ) {
			wp_schedule_single_event( time() + 15, self::SEND_HOOK, array( $order_id ) );
		}
	}

	/**
	 * The meta keys a store named in the settings.
	 *
	 * @return string[]
	 */
	public static function custom_keys() {
		$raw  = (string) erp7sync_get_setting( 'order_tracking_meta_keys', '' );
		$keys = array_filter( array_map( 'trim', explode( ',', $raw ) ) );
		return array_values( array_filter( $keys, static function ( $key ) {
			return 1 === preg_match( '/^[A-Za-z0-9_\-]{1,100}$/', $key );
		} ) );
	}

	/**
	 * Every tracking on an order, in one shape, each number once.
	 *
	 * @param WC_Order|int $order Order or id.
	 * @return array<int, array{provider: string, number: string, url: string, status: string}>
	 */
	public static function get_items( $order ) {
		$order = is_numeric( $order ) ? wc_get_order( $order ) : $order;
		if ( ! $order instanceof WC_Order ) {
			return array();
		}
		$source = (string) erp7sync_get_setting( 'order_tracking_source', 'auto' );
		$source = array_key_exists( $source, self::sources() ) ? $source : 'auto';

		$items = array();
		if ( in_array( $source, array( 'auto', 'wc_shipment_tracking' ), true ) ) {
			$items = array_merge( $items, self::read_wc_shipment_tracking( $order ) );
		}
		if ( in_array( $source, array( 'auto', 'aftership' ), true ) ) {
			$items = array_merge( $items, self::read_aftership( $order ) );
		}
		if ( in_array( $source, array( 'auto', 'yith' ), true ) ) {
			$items = array_merge( $items, self::read_yith( $order ) );
		}
		if ( in_array( $source, array( 'auto', 'germanized' ), true ) ) {
			$items = array_merge( $items, self::read_germanized( $order ) );
		}
		if ( 'auto' === $source ) {
			$items = array_merge( $items, self::read_common_keys( $order ) );
		}
		$items = array_merge( $items, self::read_custom_keys( $order ) );

		/**
		 * Trackings for an order, for shipping plugins the connector does not read.
		 *
		 * Add arrays of provider, number, url and status (shipped, in_transit,
		 * out_for_delivery, delivered, failed, returned, exception).
		 *
		 * @param array    $items Trackings found so far.
		 * @param WC_Order $order The order.
		 */
		$items = apply_filters( 'erp7sync_order_tracking_items', $items, $order );

		$out  = array();
		$seen = array();
		foreach ( (array) $items as $item ) {
			$item = self::normalize( $item );
			if ( null === $item || isset( $seen[ strtolower( $item['number'] ) ] ) ) {
				continue;
			}
			$seen[ strtolower( $item['number'] ) ] = true;
			$out[]                                 = $item;
		}
		return $out;
	}

	/**
	 * One tracking in the shape the connector takes, or null.
	 *
	 * @param mixed $item Raw tracking.
	 * @return array|null
	 */
	private static function normalize( $item ) {
		if ( ! is_array( $item ) ) {
			return null;
		}
		$number = trim( sanitize_text_field( (string) ( $item['number'] ?? '' ) ) );
		if ( '' === $number ) {
			return null;
		}
		$provider = trim( sanitize_text_field( (string) ( $item['provider'] ?? '' ) ) );
		$slug     = strtolower( $provider );
		if ( isset( self::CARRIER_NAMES[ $slug ] ) ) {
			$provider = self::CARRIER_NAMES[ $slug ];
		}
		$url = esc_url_raw( (string) ( $item['url'] ?? '' ), array( 'http', 'https' ) );
		return array(
			'provider' => substr( $provider, 0, 64 ),
			'number'   => substr( $number, 0, 64 ),
			'url'      => $url,
			'status'   => self::normalize_status( (string) ( $item['status'] ?? '' ) ),
		);
	}

	/**
	 * A plugin's status word as one of the connector's.
	 *
	 * @param string $status Raw status.
	 * @return string
	 */
	private static function normalize_status( $status ) {
		$status = strtolower( str_replace( array( ' ', '-' ), '_', trim( $status ) ) );
		$map    = array(
			''                 => 'shipped',
			'shipped'          => 'shipped',
			'picked_up'        => 'shipped',
			'pre_transit'      => 'shipped',
			'label_created'    => 'shipped',
			'in_transit'       => 'in_transit',
			'intransit'        => 'in_transit',
			'out_for_delivery' => 'out_for_delivery',
			'outfordelivery'   => 'out_for_delivery',
			'delivered'        => 'delivered',
			'available_for_pickup' => 'out_for_delivery',
			'failure'          => 'failed',
			'failed'           => 'failed',
			'failed_attempt'   => 'failed',
			'attemptfail'      => 'failed',
			'returned'         => 'returned',
			'return_to_sender' => 'returned',
			'exception'        => 'exception',
		);
		return isset( $map[ $status ] ) ? $map[ $status ] : 'unknown';
	}

	/**
	 * A shipment status as the shop reads it.
	 *
	 * @param string $status Status key.
	 * @return string
	 */
	private static function status_label( $status ) {
		$labels = array(
			'shipped'          => __( 'shipped', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'in_transit'       => __( 'in transit', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'out_for_delivery' => __( 'out for delivery', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'delivered'        => __( 'delivered', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'failed'           => __( 'delivery failed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'returned'         => __( 'returned to sender', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'exception'        => __( 'delivery exception', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		);
		return isset( $labels[ $status ] ) ? $labels[ $status ] : '';
	}

	/**
	 * WooCommerce Shipment Tracking and Advanced Shipment Tracking (one list per order).
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	private static function read_wc_shipment_tracking( $order ) {
		$rows = $order->get_meta( '_wc_shipment_tracking_items', true );
		if ( ! is_array( $rows ) ) {
			return array();
		}
		$items = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$items[] = array(
				'provider' => ! empty( $row['custom_tracking_provider'] ) ? $row['custom_tracking_provider'] : ( $row['tracking_provider'] ?? '' ),
				'number'   => $row['tracking_number'] ?? '',
				'url'      => $row['custom_tracking_link'] ?? '',
				'status'   => $row['status'] ?? '',
			);
		}
		return $items;
	}

	/**
	 * AfterShip.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	private static function read_aftership( $order ) {
		$number = (string) $order->get_meta( '_aftership_tracking_number', true );
		if ( '' === $number ) {
			return array();
		}
		return array(
			array(
				'provider' => (string) $order->get_meta( '_aftership_tracking_provider_name', true ),
				'number'   => $number,
				'url'      => (string) $order->get_meta( '_aftership_tracking_url', true ),
				'status'   => (string) $order->get_meta( '_aftership_tracking_status', true ),
			),
		);
	}

	/**
	 * YITH WooCommerce Order Tracking.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	private static function read_yith( $order ) {
		$number = (string) $order->get_meta( 'ywot_tracking_code', true );
		if ( '' === $number ) {
			return array();
		}
		return array(
			array(
				'provider' => (string) $order->get_meta( 'ywot_carrier_name', true ),
				'number'   => $number,
				'url'      => (string) $order->get_meta( 'ywot_carrier_url', true ),
				'status'   => '',
			),
		);
	}

	/**
	 * Germanized shipments (its own tables, one or more shipments per order).
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	private static function read_germanized( $order ) {
		if ( ! function_exists( 'wc_gzd_get_shipments_by_order' ) ) {
			return array();
		}
		$items = array();
		foreach ( (array) wc_gzd_get_shipments_by_order( $order ) as $shipment ) {
			if ( ! is_object( $shipment ) || ! method_exists( $shipment, 'get_tracking_id' ) ) {
				continue;
			}
			$items[] = array(
				'provider' => method_exists( $shipment, 'get_shipping_provider_title' ) ? $shipment->get_shipping_provider_title() : ( method_exists( $shipment, 'get_shipping_provider' ) ? $shipment->get_shipping_provider() : '' ),
				'number'   => $shipment->get_tracking_id(),
				'url'      => method_exists( $shipment, 'get_tracking_url' ) ? $shipment->get_tracking_url() : '',
				'status'   => method_exists( $shipment, 'get_status' ) ? $shipment->get_status() : '',
			);
		}
		return $items;
	}

	/**
	 * Meta keys many smaller plugins use.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	private static function read_common_keys( $order ) {
		$items = array();
		foreach ( self::COMMON_KEYS as $key => $related ) {
			$number = $order->get_meta( $key, true );
			if ( ! is_scalar( $number ) || '' === trim( (string) $number ) ) {
				continue;
			}
			$items[] = array(
				'provider' => (string) $order->get_meta( $related['provider'], true ),
				'number'   => (string) $number,
				'url'      => (string) $order->get_meta( $related['url'], true ),
				'status'   => '',
			);
		}
		return $items;
	}

	/**
	 * The keys a store named in the settings. A value can hold several numbers, comma separated.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	private static function read_custom_keys( $order ) {
		$items = array();
		foreach ( self::custom_keys() as $key ) {
			$value = $order->get_meta( $key, true );
			if ( ! is_scalar( $value ) ) {
				continue;
			}
			foreach ( array_filter( array_map( 'trim', explode( ',', (string) $value ) ) ) as $number ) {
				$items[] = array( 'provider' => '', 'number' => $number, 'url' => '', 'status' => '' );
			}
		}
		return $items;
	}

	/**
	 * Send an order's tracking to Odoo, if it changed since it was last sent.
	 *
	 * @param int $order_id Order id.
	 * @return bool|null True when sent, null when there was nothing to send, false when the connector refused.
	 */
	public static function send( $order_id ) {
		if ( ! self::enabled() ) {
			return null;
		}
		$order = wc_get_order( absint( $order_id ) );
		if ( ! $order instanceof WC_Order ) {
			return null;
		}
		$odoo_order_id = absint( erp7sync_get_order_meta( $order, '_erp7sync_order_id', true ) );
		if ( ! $odoo_order_id ) {
			return null; // Not in Odoo yet; the next save after its export sends it.
		}
		$items = self::get_items( $order );
		if ( empty( $items ) ) {
			return null;
		}

		$sent    = $order->get_meta( self::SENT_META, true );
		$sent    = is_array( $sent ) ? $sent : array();
		$changed = false;
		foreach ( $items as &$item ) {
			$key            = strtolower( $item['number'] );
			$item['is_new'] = ! isset( $sent[ $key ] );
			$item['notify'] = $item['is_new'] || $sent[ $key ] !== $item['status'];
			$changed        = $changed || $item['notify'];
		}
		unset( $item );
		if ( ! $changed ) {
			return null;
		}

		// Every package delivered, and the store asked: have Odoo validate the
		// delivery (stock leaves Odoo then). Once per order.
		$all_delivered = ! empty( $items ) && count( array_filter( $items, static function ( $i ) {
			return 'delivered' === $i['status'];
		} ) ) === count( $items );
		$validate      = $all_delivered
			&& 'yes' === erp7sync_get_setting( 'order_tracking_validate', 'no' )
			&& ! $order->get_meta( '_erp7sync_delivery_validated', true );

		$response = erp7sync_connector_request(
			'POST',
			'orders/' . $odoo_order_id . '/tracking',
			array(
				'items'     => $items,
				// A note line on the Odoo sales order for each new number.
				'note_line' => 'yes' === erp7sync_get_setting( 'order_tracking_note_line', 'no' ),
				'validate'  => $validate,
			)
		);
		$logger   = class_exists( 'ERP7Sync_Logger' ) ? new ERP7Sync_Logger() : null;
		if ( is_wp_error( $response ) || (int) ( $response['code'] ?? 0 ) >= 300 ) {
			$reason = is_wp_error( $response ) ? $response->get_error_message() : ( $response['message'] ?? '' );
			if ( is_object( $logger ) ) {
				$logger->warning( sprintf( erp7sync_log_text( 'Order %1$d: tracking was not sent to Odoo — %2$s' ), $order->get_id(), $reason ), 'order' );
			}
			return false;
		}

		foreach ( $items as $item ) {
			$sent[ strtolower( $item['number'] ) ] = $item['status'];
		}
		$order->update_meta_data( self::SENT_META, $sent );
		$order->save_meta_data();

		// A private note on the order: the shop sees the tracking reached Odoo,
		// and where, without opening Odoo.
		$data  = is_array( $response['data'] ?? null ) ? $response['data'] : array();
		if ( $validate && is_array( $data['validation'] ?? null ) ) {
			$validation = $data['validation'];
			if ( ! empty( $validation['validated'] ) || ! empty( $validation['already_done'] ) ) {
				$order->update_meta_data( '_erp7sync_delivery_validated', current_time( 'mysql' ) );
				$order->save_meta_data();
			}
			if ( ! empty( $validation['validated'] ) ) {
				/* translators: %s: Odoo delivery reference(s) */
				$order->add_order_note( sprintf( __( 'Every package delivered: Odoo delivery %s validated.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), implode( ', ', array_map( 'sanitize_text_field', (array) $validation['validated'] ) ) ), false, false );
			}
			foreach ( (array) ( $validation['failed'] ?? array() ) as $failed ) {
				/* translators: 1: Odoo delivery reference, 2: Odoo's reason */
				$order->add_order_note( sprintf( __( 'Every package delivered, but Odoo did not validate delivery %1$s: %2$s Validate it in Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), sanitize_text_field( (string) ( $failed['name'] ?? '' ) ), sanitize_text_field( (string) ( $failed['reason'] ?? '' ) ) ), false, false );
			}
		}
		$lines = array();
		foreach ( $items as $item ) {
			if ( empty( $item['notify'] ) ) {
				continue;
			}
			$detail  = array_filter( array( $item['provider'], self::status_label( $item['status'] ) ) );
			$lines[] = $item['number'] . ( $detail ? ' (' . implode( ', ', $detail ) . ')' : '' );
		}
		if ( $lines ) {
			$order_name = ! empty( $data['order_name'] ) ? (string) $data['order_name'] : (string) $odoo_order_id;
			if ( ! empty( $data['picking_name'] ) ) {
				/* translators: 1: tracking numbers with carrier and status, 2: Odoo delivery reference, 3: Odoo sales order reference */
				$note = sprintf( __( 'Tracking %1$s sent to Odoo: delivery %2$s, sales order %3$s.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), implode( '; ', $lines ), $data['picking_name'], $order_name );
			} else {
				/* translators: 1: tracking numbers with carrier and status, 2: Odoo sales order reference */
				$note = sprintf( __( 'Tracking %1$s sent to Odoo sales order %2$s (it has no delivery).', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), implode( '; ', $lines ), $order_name );
			}
			$order->add_order_note( $note, false, false );
		}
		if ( is_object( $logger ) ) {
			$where = is_array( $response['data'] ?? null ) && ! empty( $response['data']['picking_name'] ) ? $response['data']['picking_name'] : (string) $odoo_order_id;
			$logger->info( sprintf( erp7sync_log_text( 'Order %1$d: tracking %2$s sent to Odoo delivery %3$s' ), $order->get_id(), implode( ', ', wp_list_pluck( $items, 'number' ) ), $where ), 'order' );
		}
		return true;
	}
}

ERP7Sync_Shipment_Tracking::register_hooks();
