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
	 * Cron hook that tries a send again after Odoo did not take it.
	 *
	 * A hook of its own rather than more arguments on SEND_HOOK, so that a send
	 * scheduled by an older version, with two arguments, still runs as before.
	 */
	const RETRY_HOOK = 'erp7sync_retry_order_fields';

	/**
	 * Seconds to wait before each further try. A refusal is often brief (a
	 * rule that holds the order for a moment, Odoo restarting), and one that
	 * lasts hours is better left to the next status change than retried all day.
	 */
	const RETRY_DELAYS = array( 300, 1800, 7200 );

	/**
	 * Action Scheduler group the sends wait in.
	 */
	const GROUP = 'odoo-connector';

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
		add_action( self::RETRY_HOOK, array( __CLASS__, 'retry' ), 10, 3 );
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
		// A try still waiting after a refusal would send this same order again:
		// the send scheduled here carries the newer status, so it replaces that.
		self::clear_retries( $order_id );
		self::schedule( $order_id, 0, 15 );
	}

	/**
	 * Send one order's mapped fields to Odoo.
	 *
	 * @param int                     $order_id Order id.
	 * @param int                     $waited   How often this has waited for the order to reach Odoo.
	 * @param ERP7Sync_API_JSON2|null $api      Backend to send with; the store's own when null.
	 * @param int                     $attempt  0 for a send after a status change, else which retry this is.
	 * @param bool                    $check    Whether the last try may have reached Odoo, so Odoo is read first.
	 * @return bool Whether Odoo has the fields.
	 */
	public static function send( $order_id, $waited = 0, $api = null, $attempt = 0, $check = false ) {
		$order_id = absint( $order_id );
		$attempt  = absint( $attempt );
		$order    = $order_id && self::enabled() ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof WC_Order || 'yes' === erp7sync_get_order_meta( $order, '_exclude_from_odoo', true ) ) {
			return false;
		}

		$odoo_id = self::odoo_id( $order );
		if ( ! $odoo_id ) {
			if ( ! $attempt && (int) $waited < self::MAX_WAITS && self::on_its_way( $order_id ) ) {
				self::schedule( $order_id, (int) $waited + 1, 2 * MINUTE_IN_SECONDS );
			}
			return false;
		}

		// Always an update: the order is already in Odoo, so a field meant only for
		// its creation is not sent again.
		$fields = erp7sync_order_mapped_fields( $order, self::RESERVED, true );
		if ( empty( $fields ) ) {
			return false;
		}

		$api    = $api ? $api : new ERP7Sync_API_JSON2();
		$logger = new ERP7Sync_Logger();

		// A mapped id Odoo does not have would make Odoo refuse the write, and
		// with it the order's other fields.
		if ( method_exists( $api, 'drop_missing_mapped_ids' ) ) {
			$fields = $api->drop_missing_mapped_ids( 'sale.order', array( $order_id => $fields ) )[ $order_id ];
			if ( empty( $fields ) ) {
				return false;
			}
		}

		// The last try got no clear answer, so Odoo may have applied it. Only
		// what Odoo still lacks is written: a rule in Odoo that acts on the field
		// must not act twice. Unreadable means unknown, and unknown is not written.
		if ( $check ) {
			$held = $api->call_method( 'sale.order', 'read', array( array( $odoo_id ), array_keys( $fields ) ) );
			$row  = ( ! is_wp_error( $held ) && is_array( $held ) && isset( $held[0] ) && is_array( $held[0] ) ) ? $held[0] : null;
			if ( null === $row ) {
				$reason = is_wp_error( $held ) ? $held : new WP_Error( 'odoo_read_failed', __( 'The order could not be read in Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
				return self::failed( $order, $reason, $attempt, true, $logger );
			}
			foreach ( $fields as $name => $value ) {
				if ( array_key_exists( $name, $row ) && self::same_in_odoo( $value, $row[ $name ] ) ) {
					unset( $fields[ $name ] );
				}
			}
			if ( empty( $fields ) ) {
				$logger->activity( sprintf( erp7sync_log_text( 'Order %1$d: Odoo order %2$d already has status %3$s; the earlier send reached it, so nothing was written again.' ), $order_id, $odoo_id, $order->get_status() ), 'order' );
				return true;
			}
		}

		// Never replayed by the transport: after a timeout Odoo may have carried
		// it out, and a rule in Odoo that acts on the field would act twice. A
		// later try reads Odoo first in that case; see failed().
		$result = $api->write_record_once( 'sale.order', $odoo_id, $fields );
		if ( is_wp_error( $result ) ) {
			return self::failed( $order, $result, $attempt, ! self::refused_by_odoo( $result ), $logger );
		}

		$logger->activity( sprintf( erp7sync_log_text( 'Order %1$d: status changed to %2$s, so %3$d mapped field(s) were sent to Odoo order %4$d.' ), $order_id, $order->get_status(), count( $fields ), $odoo_id ), 'order' );
		return true;
	}

	/**
	 * Try a send again, from RETRY_HOOK.
	 *
	 * @param int                     $order_id Order id.
	 * @param int                     $attempt  Which retry this is, from 1.
	 * @param int                     $check    1 when Odoo must be read before writing.
	 * @param ERP7Sync_API_JSON2|null $api      Backend to send with; the store's own when null.
	 * @return bool Whether Odoo has the fields.
	 */
	public static function retry( $order_id, $attempt = 1, $check = 0, $api = null ) {
		return self::send( $order_id, 0, $api, max( 1, absint( $attempt ) ), (bool) $check );
	}

	/**
	 * Report a send Odoo did not take, and schedule the next try or give up.
	 *
	 * @param WC_Order        $order   Order.
	 * @param WP_Error        $error   What went wrong.
	 * @param int             $attempt As send().
	 * @param bool            $unsure  Whether Odoo may have applied it after all.
	 * @param ERP7Sync_Logger $logger  Logger.
	 * @return false
	 */
	private static function failed( $order, $error, $attempt, $unsure, $logger ) {
		$order_id = $order->get_id();
		$reason   = rtrim( $error->get_error_message(), '.' );
		$status   = wc_get_order_status_name( $order->get_status() );
		$logger->error( sprintf( erp7sync_log_text( 'Order %1$d: status %2$s was not sent to Odoo - %3$s' ), $order_id, $order->get_status(), $error->get_error_message() ), 'order' );

		// A newer status change already has a send of its own on the way.
		if ( self::waiting( self::SEND_HOOK, array( $order_id, 0 ) ) ) {
			return false;
		}

		$delays = self::RETRY_DELAYS;
		if ( $attempt < count( $delays ) ) {
			$wait = (int) $delays[ $attempt ];
			self::clear_retries( $order_id );
			self::later( time() + $wait, self::RETRY_HOOK, array( $order_id, $attempt + 1, $unsure ? 1 : 0 ) );
			$logger->activity( sprintf( erp7sync_log_text( 'Order %1$d: status %2$s is tried again in %3$d minute(s) (try %4$d of %5$d).' ), $order_id, $order->get_status(), (int) round( $wait / MINUTE_IN_SECONDS ), $attempt + 2, count( $delays ) + 1 ), 'order' );
			// One note when it starts, not one per try.
			if ( ! $attempt ) {
				$order->add_order_note(
					sprintf(
						/* translators: 1: WooCommerce order status, 2: reason, 3: minutes */
						__( 'Odoo may not have this order\'s new status, %1$s: %2$s. It is tried again in %3$d minutes, and up to three times.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						$status,
						$reason,
						(int) round( $wait / MINUTE_IN_SECONDS )
					)
				);
			}
			return false;
		}

		$logger->error( sprintf( erp7sync_log_text( 'Order %1$d: status %2$s was still not sent to Odoo after %3$d tries; it is sent again when the status next changes.' ), $order_id, $order->get_status(), $attempt + 1 ), 'order' );
		$order->add_order_note(
			sprintf(
				/* translators: 1: WooCommerce order status, 2: number of tries, 3: reason */
				__( 'Odoo may not have this order\'s new status, %1$s, after %2$d tries: %3$s. It is sent again when the status next changes.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				$status,
				$attempt + 1,
				$reason
			)
		);
		return false;
	}

	/**
	 * Whether Odoo answered with a refusal, so it certainly did not apply the
	 * write. Anything else (no answer, or a 5xx, which a proxy also gives when
	 * Odoo is still working) leaves it open.
	 *
	 * @param WP_Error $error Error from the backend.
	 * @return bool
	 */
	private static function refused_by_odoo( $error ) {
		$data   = $error->get_error_data();
		$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
		return $status >= 400 && $status < 500;
	}

	/**
	 * Whether Odoo already holds the value a mapping sends.
	 *
	 * Odoo answers a read in its own shapes: a many2one as [id, name], an empty
	 * field as false, numbers as numbers. A value that cannot be compared counts
	 * as different, so it is written rather than lost.
	 *
	 * @param mixed $sent What the mapping sends.
	 * @param mixed $held What Odoo read back.
	 * @return bool
	 */
	private static function same_in_odoo( $sent, $held ) {
		if ( is_array( $held ) && 2 === count( $held ) && isset( $held[0] ) && is_int( $held[0] ) && is_string( $held[1] ?? null ) ) {
			$held = $held[0];
		}
		if ( is_bool( $sent ) || is_bool( $held ) ) {
			return ( false === $held && ( false === $sent || '' === $sent ) ) || ( is_bool( $sent ) && $sent === (bool) $held );
		}
		if ( is_numeric( $sent ) && is_numeric( $held ) ) {
			return abs( (float) $sent - (float) $held ) < 0.000001;
		}
		if ( is_scalar( $sent ) && is_scalar( $held ) ) {
			return trim( (string) $sent ) === trim( (string) $held );
		}
		return false;
	}

	/**
	 * Take off any try still waiting for this order.
	 *
	 * @param int $order_id Order id.
	 */
	private static function clear_retries( $order_id ) {
		// WP-Cron too: a retry an older version scheduled there may still wait.
		foreach ( (array) _get_cron_array() as $hooks ) {
			foreach ( (array) ( $hooks[ self::RETRY_HOOK ] ?? array() ) as $event ) {
				if ( (int) ( $event['args'][0] ?? 0 ) === (int) $order_id ) {
					wp_clear_scheduled_hook( self::RETRY_HOOK, $event['args'] );
				}
			}
		}
		if ( ! self::use_action_scheduler() ) {
			return;
		}
		// A retry's arguments can only be these few, so each is looked up exactly
		// rather than by reading every waiting retry of every order.
		foreach ( array_keys( self::RETRY_DELAYS ) as $index ) {
			foreach ( array( 0, 1 ) as $check ) {
				as_unschedule_all_actions( self::RETRY_HOOK, array( (int) $order_id, $index + 1, $check ), self::GROUP );
			}
		}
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
		$args = array( (int) $order_id, (int) $waited );
		if ( ! self::waiting( self::SEND_HOOK, $args ) ) {
			self::later( time() + $delay, self::SEND_HOOK, $args );
		}
	}

	/**
	 * Whether the sends wait in Action Scheduler rather than in WP-Cron.
	 *
	 * WP-Cron keeps every event in one option that each request reads once, when
	 * it starts, and saves back whole whenever it changes an event. A request that
	 * was already running when the status changed, such as a chunk of the
	 * scheduled price run or wp-cron.php after a long event, saved its older copy
	 * and the send was gone without having run. Action Scheduler keeps each job in
	 * a row of its own, which no other request's copy can overwrite.
	 *
	 * @return bool
	 */
	private static function use_action_scheduler() {
		$available = function_exists( 'as_schedule_single_action' )
			&& function_exists( 'as_get_scheduled_actions' )
			&& function_exists( 'as_unschedule_action' )
			&& class_exists( 'ActionScheduler' )
			&& class_exists( 'ActionScheduler_Store' )
			&& ( ! method_exists( 'ActionScheduler', 'is_initialized' ) || ActionScheduler::is_initialized() );
		/**
		 * Whether a status send waits in Action Scheduler (true) or WP-Cron (false).
		 *
		 * @param bool $available Whether Action Scheduler can take it.
		 */
		return (bool) apply_filters( 'erp7sync_order_fields_use_action_scheduler', $available ) && $available;
	}

	/**
	 * Whether a send or retry with these arguments is waiting to run.
	 *
	 * Both places count: one an older version left in WP-Cron still runs there.
	 * A job Action Scheduler is running right now does not count, as WP-Cron
	 * takes an event off its list before running it: a status change during a
	 * send gets a send of its own, and a send that fails can schedule its retry.
	 *
	 * @param string $hook Hook.
	 * @param array  $args Arguments.
	 * @return bool
	 */
	private static function waiting( $hook, $args ) {
		if ( wp_next_scheduled( $hook, $args ) ) {
			return true;
		}
		if ( ! self::use_action_scheduler() ) {
			return false;
		}
		$found = as_get_scheduled_actions(
			array(
				'hook'     => $hook,
				'args'     => $args,
				'group'    => self::GROUP,
				'status'   => ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 1,
			),
			'ids'
		);
		return ! empty( $found );
	}

	/**
	 * Run a hook later, in Action Scheduler when it is there, else in WP-Cron.
	 *
	 * The hook and its arguments are the same either way, so the same callbacks
	 * run it.
	 *
	 * @param int    $timestamp When.
	 * @param string $hook      Hook.
	 * @param array  $args      Arguments.
	 */
	private static function later( $timestamp, $hook, $args ) {
		if ( self::use_action_scheduler() && as_schedule_single_action( $timestamp, $hook, $args, self::GROUP ) ) {
			return;
		}
		wp_schedule_single_event( $timestamp, $hook, $args );
	}
}

ERP7Sync_Order_Fields::register_hooks();
