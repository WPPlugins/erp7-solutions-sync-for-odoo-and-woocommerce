<?php
/**
 * Pro Cron — product/customer/inventory scheduled sync and API queues.
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pro cron handlers for catalog sync.
 */
class ERP7Sync_Pro_Cron {

	/**
	 * Logger.
	 *
	 * @var ERP7Sync_Logger
	 */
	private $logger;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->logger = class_exists( 'ERP7Sync_Logger' ) ? new ERP7Sync_Logger() : null;

		add_action( 'erp7sync_sync_products', array( $this, 'sync_products' ) );
		add_action( 'erp7sync_sync_customers', array( $this, 'sync_customers' ) );
		add_action( 'erp7sync_import_customers', array( $this, 'import_customers' ) );
		add_action( 'erp7sync_sync_stock', array( $this, 'sync_stock' ) );
		add_action( 'erp7sync_sync_price', array( $this, 'sync_price' ) );
		add_action( 'erp7sync_process_api_queue_products', array( $this, 'process_api_queue_products' ) );
		add_action( 'erp7sync_process_api_queue_product_import', array( $this, 'process_api_queue_product_import' ) );
		add_action( 'erp7sync_process_api_queue_inventory_sync', array( $this, 'process_api_queue_inventory_sync' ) );
		add_action( 'erp7sync_process_api_queue_customers', array( $this, 'process_api_queue_customers' ) );

		// Hook into Lite unified dispatcher to process Pro queues.
		add_filter( 'erp7sync_process_api_queue_all_pro', array( $this, 'process_pro_queues_in_dispatcher' ), 10, 1 );
		// 2 accepted args, or WordPress passes only the first and schedule_events()
		// never receives the settings it schedules from. Without this the Products
		// and Inventory frequency dropdowns did nothing: every value fell back to
		// its default, so a store that chose "daily" kept running hourly, and a
		// product sync switched off stayed scheduled.
		add_action( 'erp7sync_schedule_pro_cron_events', array( $this, 'schedule_events' ), 10, 2 );
	}

	/**
	 * Process Pro queue types; return whether more work remains.
	 *
	 * @param bool $has_more Accumulated flag from Lite.
	 * @return bool
	 */
	public function process_pro_queues_in_dispatcher( $has_more ) {
		$this->reconcile_stalled_realtime_run();
		$this->release_deferred_runs();
		$has_more = $this->process_api_queue_products( false ) || $has_more;
		$has_more = $this->process_api_queue_product_export_extras( false ) || $has_more;
		$has_more = $this->process_api_queue_product_import( false ) || $has_more;
		$has_more = $this->process_api_queue_product_import_extras( false ) || $has_more;
		$has_more = $this->process_api_queue_inventory_sync( false ) || $has_more;
		$has_more = $this->process_api_queue_product_realtime( false ) || $has_more;
		$has_more = $this->process_api_queue_customers( false ) || $has_more;
		$has_more = $this->process_api_queue_customer_import( false ) || $has_more;
		return $has_more;
	}

	/**
	 * Schedule Pro sync crons (called from Lite schedule_events via action).
	 *
	 * @param string $interval          Default sync interval.
	 * @param array  $unified_settings  Unified settings array.
	 */
	/**
	 * Schedule a recurring hook, moving it if its interval has changed.
	 *
	 * wp_schedule_event() is a no-op when the hook already has a next run, so
	 * every schedule here was written as `if ( ! wp_next_scheduled( ... ) )` and
	 * therefore only ever applied on a store that had none. Change the frequency
	 * in the settings afterwards and nothing moved: the dropdown showed Daily
	 * while the event kept running hourly, with no way to tell from the admin.
	 *
	 * WordPress records the schedule name against the event, so comparing it
	 * against what the settings now say is enough to know whether to re-register.
	 *
	 * @param string $hook     Cron hook.
	 * @param string $interval Schedule name, e.g. hourly, twicedaily, daily.
	 * @return void
	 */
	private function schedule_or_reschedule( $hook, $interval ) {
		$interval = (string) $interval;
		if ( '' === $interval ) {
			return;
		}

		// wp_schedule_event() refuses a schedule WordPress does not know and
		// returns false, which left the hook with no next run at all — the sync
		// simply stopped, with nothing to say so. Every interval here used to
		// come from a dropdown, so nobody met it; a value can also arrive in a
		// settings file moved from another store, or from a schedule a plugin
		// registered and later removed. Falling back keeps the sync running.
		if ( ! array_key_exists( $interval, wp_get_schedules() ) ) {
			$this->logger->warning(
				sprintf(
					/* translators: %1$s: cron hook, %2$s: the unknown schedule name */
					erp7sync_log_text( '%1$s: WordPress has no schedule called "%2$s", so it was scheduled hourly instead. Choose a sync frequency again on the settings screen.' ),
					$hook,
					$interval
				),
				'cron'
			);
			$interval = 'hourly';
		}

		$erp7sync_next = wp_next_scheduled( $hook );
		if ( $erp7sync_next ) {
			$erp7sync_event = wp_get_scheduled_event( $hook );
			$erp7sync_now   = ( $erp7sync_event && isset( $erp7sync_event->schedule ) ) ? (string) $erp7sync_event->schedule : '';
			if ( $erp7sync_now === $interval ) {
				return;
			}
			wp_clear_scheduled_hook( $hook );
			$this->logger->info(
				sprintf( erp7sync_log_text( '%s: schedule %s -> %s, re-registering' ), $hook, $erp7sync_now ? $erp7sync_now : 'unknown', $interval ),
				'cron'
			);
		}

		wp_schedule_event( erp7sync_next_schedule_start( $interval ), $interval, $hook );
	}

	public function schedule_events( $interval = 'hourly', $unified_settings = array() ) {
		// Empty counts as missing. A store always has settings, so an empty array
		// means they were not passed — and reading schedules out of it silently
		// yields every default instead of what the merchant chose.
		if ( ! is_array( $unified_settings ) || empty( $unified_settings ) ) {
			$unified_settings = get_option( 'erp7sync_integration_settings', array() );
		}
		if ( empty( $interval ) ) {
			$interval = erp7sync_get_setting( 'sync_interval', 'hourly' );
		}

		// The Products tab has its own "Sync Frequency" dropdown, saved as
		// product_import_frequency. Nothing read it: the product sync was
		// scheduled from sync_interval, a different setting on a different
		// screen. So the dropdown displayed a schedule that was not the
		// schedule. Prefer it when set, and fall back to sync_interval for a
		// store that has never touched it.
		$erp7sync_product_interval = (string) ( $unified_settings['product_import_frequency'] ?? '' );
		if ( '' === $erp7sync_product_interval ) {
			// Daily rather than the legacy global sync_interval: a full-catalogue
			// read every hour is the wrong default for any store but a small one.
			$erp7sync_product_interval = 'daily';
		}

		$product_sync_enabled = ( $unified_settings['product_sync_enabled'] ?? 'yes' ) === 'yes';
		$inventory_master     = ( $unified_settings['inventory_sync_enabled'] ?? 'yes' ) === 'yes';
		$stock_frequency      = $unified_settings['stock_update_frequency'] ?? 'hourly';
		$price_frequency      = $unified_settings['price_update_frequency'] ?? 'hourly';

		if ( ! $product_sync_enabled ) {
			wp_clear_scheduled_hook( 'erp7sync_sync_products' );
		} else {
			$this->schedule_or_reschedule( 'erp7sync_sync_products', $erp7sync_product_interval );
		}

		if ( ! $inventory_master ) {
			wp_clear_scheduled_hook( 'erp7sync_sync_stock' );
			wp_clear_scheduled_hook( 'erp7sync_sync_price' );
		} else {
			if ( 'yes' !== erp7sync_get_setting( 'product_import_update_stocks', 'no' ) ) {
				wp_clear_scheduled_hook( 'erp7sync_sync_stock' );
			}
			if ( 'yes' !== erp7sync_get_setting( 'product_import_update_price', 'no' ) ) {
				wp_clear_scheduled_hook( 'erp7sync_sync_price' );
			}
		}

		// Gated like every other flow. This was scheduled unconditionally, so a
		// fresh install created an hourly customer sync even though
		// customer_export_enabled defaults to 'no' — and nothing removed it when
		// a store turned customer export off. The handler bails on the same
		// setting, so the run did nothing; it was a wake-up per hour, forever,
		// for work the store had declined.
		$customer_export_enabled = 'yes' === erp7sync_get_setting( 'customer_export_enabled', 'no' );
		if ( ! $customer_export_enabled ) {
			wp_clear_scheduled_hook( 'erp7sync_sync_customers' );
		} else {
			$this->schedule_or_reschedule( 'erp7sync_sync_customers', $interval );
		}

		// Customer import, Odoo -> WooCommerce. Its own switch and interval on the
		// Import tab; both were rendered long before anything acted on them.
		$customer_import_enabled = function_exists( 'erp7sync_flow_enabled' )
			&& erp7sync_flow_enabled( ERP7Sync_Api_Queue::TYPE_CUSTOMER_IMPORT );
		$customer_import_interval = (string) get_option( 'erp7sync_import_customers_interval', 'daily' );
		if ( ! array_key_exists( $customer_import_interval, wp_get_schedules() ) ) {
			$customer_import_interval = 'daily';
		}
		if ( ! $customer_import_enabled ) {
			wp_clear_scheduled_hook( 'erp7sync_import_customers' );
		} else {
			$this->schedule_or_reschedule( 'erp7sync_import_customers', $customer_import_interval );
		}

		if ( $inventory_master && 'yes' === erp7sync_get_setting( 'product_import_update_stocks', 'no' ) ) {
			$this->schedule_or_reschedule( 'erp7sync_sync_stock', $stock_frequency );
		}

		if ( erp7sync_price_sync_will_run( $unified_settings ) ) {
			$this->schedule_or_reschedule( 'erp7sync_sync_price', $price_frequency );
		}
	}

	/**
	 * Extract middleware job id from queued API response.
	 *
	 * @param array|WP_Error $result API result.
	 * @return string
	 */
	private function get_queued_job_id( $result ) {
		if ( ! empty( $result['job']['id'] ) ) {
			return is_numeric( $result['job']['id'] ) ? (string) $result['job']['id'] : sanitize_text_field( (string) $result['job']['id'] );
		}
		if ( isset( $result['jobId'] ) && $result['jobId'] !== '' ) {
			return is_numeric( $result['jobId'] ) ? (string) $result['jobId'] : sanitize_text_field( (string) $result['jobId'] );
		}
		if ( isset( $result['job_id'] ) && $result['job_id'] !== '' ) {
			return is_numeric( $result['job_id'] ) ? (string) $result['job_id'] : sanitize_text_field( (string) $result['job_id'] );
		}
		// Some middleware versions only send queued=true without a job id.
		if ( ! empty( $result['queued'] ) ) {
			return null;
		}
		return null;
	}

	/**
	 * Remember that a scheduled run wanted to go, and could not.
	 *
	 * The alternative people reach for is making the cron WAIT — sit in a loop
	 * until the other flow finishes. That must not happen here. A cron run is a
	 * PHP-FPM worker, and a catalogue import can take an hour; holding a worker
	 * for that is the exact failure this plugin spent a long time removing from
	 * the storefront path. So the run returns immediately and is re-fired later,
	 * from a fresh request, once the way is clear.
	 *
	 * @param string $hook Scheduled hook that was skipped.
	 * @param string $busy Flow that blocked it, for the log.
	 * @return void
	 */
	/**
	 * Note on level: these messages are warnings, not info.
	 *
	 * A plain info row does not reach the database unless the store has turned
	 * log level up to debug — only success, activity, warning, failed and error
	 * persist at the default level. Every "this run did not happen" message in
	 * this file used to be info, so the whole class of them was invisible to the
	 * merchant who needed them, and a store could watch an hourly cron fire all
	 * day against an empty log. A scheduled run declining to run is exactly the
	 * kind of thing the default level exists to show.
	 */
	private function defer_run( $hook, $busy ) {
		// Skip, unless a store asks for the catch-up.
		//
		// A blocked run is skipped either way — the question is only when it tries
		// again. Skipping waits for the next scheduled slot, which is the plainer
		// behaviour: a run happens on its schedule or not at all, and nothing
		// starts at a time nobody chose.
		//
		// Deferring exists because that costs a whole interval. For an hourly
		// flow that is an hour; for the daily product import it is a day, so a
		// store that is busy at its daily slot imports nothing until tomorrow.
		// Stores that would rather have the catch-up can switch it back on.
		if ( ! (bool) apply_filters( 'erp7sync_defer_blocked_runs', false, $hook, $busy ) ) {
			$this->logger->warning(
				sprintf( erp7sync_log_text( '%1$s skipped: %2$s is still running. It will run again at its next scheduled time.' ), $hook, $busy ),
				'cron'
			);
			return;
		}

		$erp7sync_deferred = get_option( 'erp7sync_deferred_runs', array() );
		if ( ! is_array( $erp7sync_deferred ) ) {
			$erp7sync_deferred = array();
		}
		// First skip wins the timestamp: it is how long the run has been waiting,
		// not when it last tried, so an expiry cannot be pushed back forever by
		// repeated attempts.
		if ( ! isset( $erp7sync_deferred[ $hook ] ) ) {
			$erp7sync_deferred[ $hook ] = time();
			update_option( 'erp7sync_deferred_runs', $erp7sync_deferred, false );
		}

		$this->logger->info(
			sprintf( erp7sync_log_text( '%s deferred: %s is still running; it will start when that finishes' ), $hook, $busy ),
			'cron'
		);
	}

	/**
	 * Start a deferred run now that nothing is in its way.
	 *
	 * Checked on the dispatcher pass rather than hooked to the end of whichever
	 * flow was blocking: a run can finish in a callback, in complete(), or via
	 * the stall watchdog, and hanging this off all three would mean a flow that
	 * ends some fourth way never releases what it was blocking.
	 *
	 * @return void
	 */
	private function release_deferred_runs() {
		$erp7sync_deferred = get_option( 'erp7sync_deferred_runs', array() );
		if ( ! is_array( $erp7sync_deferred ) || empty( $erp7sync_deferred ) ) {
			return;
		}
		if ( ! function_exists( 'erp7sync_product_flow_busy' ) ) {
			return;
		}

		// A deferral is a promise to run soon. Kept indefinitely it becomes a
		// surprise: a sync firing days later because something was busy once.
		$erp7sync_ttl     = max( HOUR_IN_SECONDS, (int) apply_filters( 'erp7sync_deferred_run_ttl', DAY_IN_SECONDS ) );
		$erp7sync_changed = false;

		foreach ( $erp7sync_deferred as $erp7sync_hook => $erp7sync_since ) {
			if ( ( time() - (int) $erp7sync_since ) > $erp7sync_ttl ) {
				unset( $erp7sync_deferred[ $erp7sync_hook ] );
				$erp7sync_changed = true;
				$this->logger->warning(
					sprintf( erp7sync_log_text( '%s was deferred for over %ds and has been dropped; its next scheduled run stands.' ), $erp7sync_hook, $erp7sync_ttl ),
					'cron'
				);
				continue;
			}

			// Ask the same question the skip asked, so a run cannot be released
			// into the very thing it was waiting for.
			$erp7sync_except = ( 'erp7sync_sync_stock' === $erp7sync_hook ) ? ERP7Sync_Api_Queue::TYPE_INVENTORY_SYNC : '';
			if ( '' !== erp7sync_product_flow_busy( $erp7sync_except ) ) {
				continue;
			}

			// Clear the marker BEFORE running. do_action() runs the handler
			// inline, and that handler can defer again — with the marker still
			// present it would find its own entry and never make progress.
			unset( $erp7sync_deferred[ $erp7sync_hook ] );
			$erp7sync_changed = true;
			update_option( 'erp7sync_deferred_runs', $erp7sync_deferred, false );

			$this->logger->info(
				sprintf( erp7sync_log_text( '%s starting now: the flow it was waiting for has finished' ), $erp7sync_hook ),
				'cron'
			);
			do_action( $erp7sync_hook );

			// One per pass. Releasing both at once would start the two flows
			// that the busy check exists to keep apart.
			return;
		}

		if ( $erp7sync_changed ) {
			update_option( 'erp7sync_deferred_runs', $erp7sync_deferred, false );
		}
	}

	/**
	 * Finish a background run whose completion handler never fired.
	 *
	 * ERP7Sync_Realtime_Sync::complete() clears the run flag, and for an
	 * inventory or product sweep it is the only thing that does — the finaliser
	 * further up is gated to 'export' on purpose, because it reads API-queue
	 * counts and those say nothing about a background process. So when the
	 * dispatch chain dies mid-run (a fatal, a timeout, a full worker pool when
	 * the last batch tried to hand off), complete() never runs and the store is
	 * left showing "Sync in progress" at 100%, with a Stop button that has
	 * nothing to stop, until somebody clears an option by hand.
	 *
	 * Two things keep this from repeating the mistake it exists to fix. It asks
	 * the processor's own state rather than counting queue rows, so a run with
	 * work still queued is never idle. And it requires that state to hold
	 * across two passes several minutes apart, so the moment between
	 * push_to_queue() and save() cannot be mistaken for a finished run.
	 *
	 * @return void
	 */
	private function reconcile_stalled_realtime_run() {
		if ( ! get_option( 'erp7sync_realtime_sync_running', false ) ) {
			delete_option( 'erp7sync_realtime_sync_idle_since' );
			return;
		}

		// Every kind of run, including one whose type says nothing at all. The
		// type used to decide whether to look here, which meant an export - or a
		// flag left behind with no type - was never reconciled: the option stayed
		// true and silenced every scheduled inventory and price sync from then
		// on, with nothing on any screen saying why. A store watched its stock
		// stop following Odoo for five hours that way.
		//
		// What keeps a LIVE run safe was never the type. It is the two checks
		// below - rows still moving on the run's own queue, and the idle state
		// having to hold across two passes a grace period apart - and both of
		// those apply whatever kind of run this is.
		$erp7sync_type = (string) get_option( 'erp7sync_realtime_sync_type', '' );
		// Most realtime runs go through the API queue — every product sync and the
		// Import Inventories/Prices button — and never touch the background
		// processor, which therefore reads idle from their first second. Asking it
		// closed live runs a few minutes in: the widget vanished while the start
		// buttons still refused with "already running". The rows still in flight
		// on the run's queue decide first; the processor is asked only about the
		// runs that use it.
		//
		// Whether rows are MOVING, not whether rows exist. This asked
		// erp7sync_queue_outstanding(), which counts by status with no age or
		// progress check, so a single row that never finished held this run flag
		// open for ever — and that is this watchdog's own failure reached by
		// another route: a store logged "Inventory/Price sync skipped - real-time
		// sync already running" every hour for five days, with the product sync
		// refusing alongside it, because one row was waiting on a callback that
		// was never going to arrive. erp7sync_queue_work_in_progress() says why a
		// queue counts as alive, and what a run still working through an old
		// backlog looks like.
		$erp7sync_queue_type = function_exists( 'erp7sync_realtime_queue_type' ) ? erp7sync_realtime_queue_type() : '';
		if ( '' !== $erp7sync_queue_type && function_exists( 'erp7sync_queue_work_in_progress' ) && erp7sync_queue_work_in_progress( $erp7sync_queue_type ) ) {
			// Work is still moving; forget any earlier observation.
			delete_option( 'erp7sync_realtime_sync_idle_since' );
			return;
		}
		if ( 'products' !== $erp7sync_type && 'media' !== $erp7sync_type ) {
			// erp7sync_ensure_class(), not class_exists(): the background classes are
			// loaded lazily, so a bare class_exists() is false on any pass that has
			// not already pulled this one in — and the watchdog would quietly never
			// run, which is the failure it exists to catch.
			if ( ! function_exists( 'erp7sync_ensure_class' ) || ! erp7sync_ensure_class( 'ERP7Sync_Realtime_Sync' ) ) {
				return;
			}

			$erp7sync_processor = new ERP7Sync_Realtime_Sync();
			if ( ! is_callable( array( $erp7sync_processor, 'is_idle' ) ) || ! $erp7sync_processor->is_idle() ) {
				// Work is still moving; forget any earlier observation.
				delete_option( 'erp7sync_realtime_sync_idle_since' );
				return;
			}
		}

		$erp7sync_since = (int) get_option( 'erp7sync_realtime_sync_idle_since', 0 );
		if ( ! $erp7sync_since ) {
			update_option( 'erp7sync_realtime_sync_idle_since', time(), false );
			return;
		}

		$erp7sync_grace = max( 60, (int) apply_filters( 'erp7sync_realtime_stall_grace_seconds', 3 * MINUTE_IN_SECONDS ) );
		if ( ( time() - $erp7sync_since ) < $erp7sync_grace ) {
			return;
		}

		$erp7sync_total     = (int) get_option( 'erp7sync_realtime_sync_count', 0 );
		$erp7sync_remaining = (int) get_option( 'erp7sync_realtime_sync_remaining', 0 );

		update_option( 'erp7sync_realtime_sync_running', false );
		update_option( 'erp7sync_realtime_sync_remaining', 0 );
		update_option( 'erp7sync_realtime_sync_completed_at', current_time( 'mysql' ) );
		delete_option( 'erp7sync_realtime_sync_idle_since' );
		if ( 'products' === $erp7sync_type ) {
			// The import's own flag as well, or the widget keeps listing a run that
			// has nothing left to do.
			update_option( 'erp7sync_product_import_running', false );
			update_option( 'erp7sync_product_import_remaining', 0 );
			update_option( 'erp7sync_product_import_completed_at', current_time( 'mysql' ) );
			delete_transient( 'erp7sync_import_in_progress' );
		}

		$this->logger->warning(
			sprintf(
				erp7sync_log_text( '%s sync finalised by the watchdog: the queue was empty and idle for %ds, but the run never reported completion (%d of %d still counted as remaining).' ),
				ucfirst( $erp7sync_type ),
				$erp7sync_grace,
				$erp7sync_remaining,
				$erp7sync_total
			),
			'queue'
		);

		if ( function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
			erp7sync_append_realtime_sync_log(
				__( 'Run finished, but its completion was never reported — closed by the watchdog.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				'warning',
				array( 'inventory', 'products' )
			);
		}
	}

	/**
	 * Ask Lite cron to schedule the unified API queue dispatcher.
	 *
	 * @param int $delay_seconds Delay.
	 */
	private function schedule_api_queue_all( $delay_seconds = 5 ) {
		if ( class_exists( 'ERP7Sync_Integration' ) ) {
			$plugin = ERP7Sync_Integration::get_instance();
			// is_callable(), not method_exists(): the latter reports true for a
			// private method, so a visibility change turns this guarded delegation
			// into a fatal instead of falling through to the direct schedule below.
			if ( $plugin && isset( $plugin->cron ) && is_object( $plugin->cron ) && is_callable( array( $plugin->cron, 'schedule_api_queue_all' ) ) ) {
				$plugin->cron->schedule_api_queue_all( $delay_seconds );
				return;
			}
		}
		if ( ! wp_next_scheduled( 'erp7sync_process_api_queue_all' ) ) {
			wp_schedule_single_event( time() + max( 1, (int) $delay_seconds ), 'erp7sync_process_api_queue_all' );
		}
	}

	/**
	 * Send reserved product-import rows to the service in batches.
	 *
	 * Rows stay one-per-template — only the read is grouped — so per-row retry,
	 * progress counting and error reporting are unchanged. The rows of a batch
	 * share one middleware job id and the callback fans back out by template_id.
	 *
	 * @param array              $rows      Reserved queue rows.
	 * @param object             $backend   API backend.
	 * @param ERP7Sync_Api_Queue $api_queue Queue.
	 * @param int                $bulk_size Templates per request.
	 * @return bool True when the batched path handled the rows.
	 */
	private function dispatch_product_import_batches( $rows, $backend, $api_queue, $bulk_size ) {
		$pending_rows = array();
		foreach ( $rows as $row ) {
			$template_id = isset( $row['payload']['template_id'] ) ? absint( $row['payload']['template_id'] ) : 0;
			if ( ! $template_id ) {
				$api_queue->mark_failed( $row['id'], __( 'Invalid template_id in payload', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
				continue;
			}
			$pending_rows[] = array( 'row' => $row, 'template_id' => $template_id );
		}

		if ( empty( $pending_rows ) ) {
			return false;
		}

		$handled = false;
		foreach ( array_chunk( $pending_rows, $bulk_size ) as $chunk ) {
			$template_ids = array();
			$row_ids      = array();
			foreach ( $chunk as $entry ) {
				$template_ids[] = $entry['template_id'];
				$row_ids[]      = (int) $entry['row']['id'];
			}

			$result  = $backend->import_products_bulk( $template_ids );
			$handled = true;

			if ( is_wp_error( $result ) ) {
				// A plan refusal is final. Retrying it requeued the same rows every
				// couple of hours for days on one store, while the progress bar sat
				// at 50% and said nothing — so fail them with the service's own
				// words and stop the run rather than looping on a settled answer.
				if ( function_exists( 'erp7sync_is_plan_refusal' ) && erp7sync_is_plan_refusal( $result ) ) {
					$erp7sync_reason = $result->get_error_message();
					foreach ( $chunk as $entry ) {
						$api_queue->mark_failed( (int) $entry['row']['id'], $erp7sync_reason );
						erp7sync_decrement_product_import_remaining();
					}
					$this->logger->error( sprintf( erp7sync_log_text( 'Product import stopped: %s' ), $erp7sync_reason ), 'product-import' );
					if ( function_exists( 'erp7sync_set_sync_blocked_reason' ) ) {
						erp7sync_set_sync_blocked_reason( 'product_import', $erp7sync_reason );
					}
					if ( function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
						erp7sync_append_realtime_sync_log( $erp7sync_reason, 'error', 'products' );
					}
					// Nothing else in this run can succeed either.
					$api_queue->delete_pending_by_type( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT );
					erp7sync_maybe_finalize_product_import_run();
					return true;
				}
				foreach ( $chunk as $entry ) {
					$api_queue->release_for_retry( (int) $entry['row']['id'], (int) pow( 2, (int) $entry['row']['attempts'] + 1 ) );
				}
				$this->logger->error( sprintf( erp7sync_log_text( 'Product import: batch of %d failed - %s' ), count( $template_ids ), $result->get_error_message() ), 'product-import' );
				continue;
			}

			$job_id = $this->get_queued_job_id( $result );
			if ( $job_id ) {
				$updated = $api_queue->mark_awaiting_webhook_bulk( $row_ids, $job_id );
				if ( $updated !== count( $row_ids ) ) {
					// A partial transition would strand the remainder in processing.
					foreach ( $chunk as $entry ) {
						$api_queue->release_for_retry( (int) $entry['row']['id'], (int) pow( 2, (int) $entry['row']['attempts'] + 1 ) );
					}
					continue;
				}
				$this->logger->info( sprintf( erp7sync_log_text( 'Asked Odoo for %d products — waiting for their details.' ), count( $template_ids ) ), 'product-import' );
				$this->logger->debug( sprintf( 'Product import batch of %1$d: connector job %2$s', count( $template_ids ), $job_id ), 'product-import' );
				if ( function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
					erp7sync_append_realtime_sync_log(
						/* translators: %d: number of product templates */
						sprintf( __( 'Requested %d product(s) from Odoo…', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), count( $template_ids ) ),
						'info',
						'products'
					);
				}
				continue;
			}

			// Synchronous answer (queue disabled on the service): store each row's
			// slice so the existing apply pass finalizes it, exactly as the callback
			// path does.
			$data = isset( $result['data'] ) && is_array( $result['data'] ) ? $result['data'] : array();

			// Through the callback's own handler, so a product the service turned
			// away is named in the panel and Sync Logs, and a plan limit is said
			// once, the same on both paths. Passed as a success: a row neither
			// imported, skipped nor errored is retried here, as it always was,
			// rather than failed.
			if ( function_exists( 'erp7sync_handle_product_import_bulk_callback' ) ) {
				erp7sync_handle_product_import_bulk_callback(
					wp_list_pluck( $chunk, 'row' ),
					true,
					$data,
					isset( $result['message'] ) ? (string) $result['message'] : '',
					'',
					$api_queue,
					$this->logger
				);
				continue;
			}

			$index = function_exists( 'erp7sync_index_product_import_bulk_callback' )
				? erp7sync_index_product_import_bulk_callback( $data )
				: array( 'ok' => array(), 'skip' => array(), 'err' => array() );

			foreach ( $chunk as $entry ) {
				$key    = (string) $entry['template_id'];
				$row_id = (int) $entry['row']['id'];
				if ( isset( $index['ok'][ $key ] ) ) {
					$api_queue->mark_webhook_received( $row_id, $index['ok'][ $key ], 'product_data' );
				} elseif ( isset( $index['skip'][ $key ] ) ) {
					$api_queue->mark_failed( $row_id, sanitize_text_field( $index['skip'][ $key ] ) );
				} elseif ( isset( $index['err'][ $key ] ) ) {
					$api_queue->mark_failed( $row_id, sanitize_text_field( $index['err'][ $key ] ) );
				} else {
					$api_queue->release_for_retry( $row_id, 30 );
				}
			}
		}

		return $handled;
	}

	/**
	 * Send reserved inventory rows to the service in batches.
	 *
	 * Rows keep their one-row-per-template shape — only the dispatch is grouped,
	 * so per-row retry, progress counting and error reporting are unchanged. The
	 * rows of a batch share one middleware job id and the callback fans back out
	 * across them by template_id.
	 *
	 * Batches are split by warehouse/quantity_type as well as size, because those
	 * are request-level parameters: mixing rows that asked for different
	 * warehouses into one call would silently answer some of them with the wrong
	 * numbers.
	 *
	 * @param array              $rows      Reserved queue rows.
	 * @param object             $backend   API backend.
	 * @param ERP7Sync_Api_Queue $api_queue Queue.
	 * @param int                $bulk_size Templates per request.
	 * @return bool True when the batched path handled the rows.
	 */
	private function dispatch_inventory_sync_batches( $rows, $backend, $api_queue, $bulk_size ) {
		$groups = array();
		foreach ( $rows as $row ) {
			$template_id = isset( $row['payload']['template_id'] ) ? absint( $row['payload']['template_id'] ) : 0;
			if ( ! $template_id ) {
				$api_queue->mark_failed( $row['id'], __( 'Invalid template_id in payload', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
				continue;
			}
			$warehouses    = isset( $row['payload']['warehouses'] ) && is_array( $row['payload']['warehouses'] ) ? array_map( 'absint', $row['payload']['warehouses'] ) : array();
			$quantity_type = isset( $row['payload']['quantity_type'] ) ? sanitize_text_field( (string) $row['payload']['quantity_type'] ) : 'available';
			sort( $warehouses );
			$key = $quantity_type . '|' . implode( ',', $warehouses );
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array(
					'warehouses'    => $warehouses,
					'quantity_type' => $quantity_type,
					'rows'          => array(),
				);
			}
			$groups[ $key ]['rows'][] = array( 'row' => $row, 'template_id' => $template_id );
		}

		if ( empty( $groups ) ) {
			return false;
		}

		$handled = false;
		foreach ( $groups as $group ) {
			foreach ( array_chunk( $group['rows'], $bulk_size ) as $chunk ) {
				$template_ids = array();
				$row_ids      = array();
				foreach ( $chunk as $entry ) {
					$template_ids[] = $entry['template_id'];
					$row_ids[]      = (int) $entry['row']['id'];
				}

				$result  = $backend->import_inventory_bulk( $template_ids, $group['warehouses'], $group['quantity_type'] );
				$handled = true;

				// Group prices ride along with the price sync: one more request
				// per batch, and its failure leaves the stock and prices alone.
				if ( ! is_wp_error( $result ) && function_exists( 'erp7sync_group_prices_enabled' ) && erp7sync_group_prices_enabled() ) {
					$erp7sync_group = erp7sync_group_prices_refresh( $template_ids );
					if ( is_wp_error( $erp7sync_group ) ) {
						$this->logger->warning( sprintf( erp7sync_log_text( 'Group prices were not updated: %s' ), $erp7sync_group->get_error_message() ), 'inventory-sync' );
					}
				}

				if ( is_wp_error( $result ) ) {
					if ( function_exists( 'erp7sync_is_plan_refusal' ) && erp7sync_is_plan_refusal( $result ) ) {
						$erp7sync_reason = $result->get_error_message();
						foreach ( $chunk as $entry ) {
							$api_queue->mark_failed( (int) $entry['row']['id'], $erp7sync_reason );
						}
						$this->logger->error( sprintf( erp7sync_log_text( 'Inventory sync stopped: %s' ), $erp7sync_reason ), 'inventory-sync' );
						if ( function_exists( 'erp7sync_set_sync_blocked_reason' ) ) {
							erp7sync_set_sync_blocked_reason( 'inventory_sync', $erp7sync_reason );
						}
						if ( function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
							erp7sync_append_realtime_sync_log( $erp7sync_reason, 'error', 'inventory' );
						}
						$api_queue->delete_pending_by_type( ERP7Sync_Api_Queue::TYPE_INVENTORY_SYNC );
						return true;
					}
					foreach ( $chunk as $entry ) {
						$api_queue->release_for_retry( (int) $entry['row']['id'], (int) pow( 2, (int) $entry['row']['attempts'] + 1 ) );
					}
					$this->logger->error( sprintf( erp7sync_log_text( 'Inventory sync: batch of %d failed - %s' ), count( $template_ids ), $result->get_error_message() ), 'inventory-sync' );
					continue;
				}

				$job_id = $this->get_queued_job_id( $result );
				if ( $job_id ) {
					$updated = $api_queue->mark_awaiting_webhook_bulk( $row_ids, $job_id );
					if ( $updated !== count( $row_ids ) ) {
						// A partial transition would strand the remainder in
						// processing, where nothing reserves or times them out.
						foreach ( $chunk as $entry ) {
							$api_queue->release_for_retry( (int) $entry['row']['id'], (int) pow( 2, (int) $entry['row']['attempts'] + 1 ) );
						}
						continue;
					}
					$this->logger->info( sprintf( erp7sync_log_text( 'Asked Odoo for the stock and price of %d products.' ), count( $template_ids ) ), 'inventory-sync' );
					$this->logger->debug( sprintf( 'Inventory batch of %1$d: connector job %2$s', count( $template_ids ), $job_id ), 'inventory-sync' );
					if ( function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
						erp7sync_append_realtime_sync_log(
							/* translators: %d: number of product templates */
							sprintf( __( 'Requested stock/price for %d products from Odoo…', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), count( $template_ids ) ),
							'info',
							'inventory'
						);
					}
					continue;
				}

				// Synchronous answer (queue disabled on the service): apply now,
				// through the same per-item indexing the callback uses.
				$this->apply_inventory_bulk_result( $result, $chunk, $api_queue );
			}
		}

		return $handled;
	}

	/**
	 * Apply a synchronous bulk stock response to the rows it covers.
	 *
	 * @param array              $result    Connector response.
	 * @param array              $chunk     Entries of {row, template_id}.
	 * @param ERP7Sync_Api_Queue $api_queue Queue.
	 * @return void
	 */
	private function apply_inventory_bulk_result( $result, $chunk, $api_queue ) {
		$data    = isset( $result['data'] ) && is_array( $result['data'] ) ? $result['data'] : array();
		$index   = function_exists( 'erp7sync_index_inventory_bulk_callback' ) ? erp7sync_index_inventory_bulk_callback( $data ) : array( 'ok' => array(), 'err' => array() );
		if ( function_exists( 'erp7sync_report_inventory_notes' ) ) {
			erp7sync_report_inventory_notes( $data );
		}

		// Two queries for the whole chunk instead of eight per template; see
		// erp7sync_prefetch_inventory_products().
		if ( function_exists( 'erp7sync_prime_inventory_id_maps' ) ) {
			$rows_for_prime = array();
			foreach ( $chunk as $entry ) {
				$rows_for_prime[] = $entry['row'];
			}
			erp7sync_prime_inventory_id_maps( $rows_for_prime, $index );
		}

		foreach ( $chunk as $entry ) {
			$row     = $entry['row'];
			$tid     = (string) $entry['template_id'];
			$payload = isset( $row['payload'] ) && is_array( $row['payload'] ) ? $row['payload'] : array();
			$us      = isset( $payload['update_stock'] ) ? (bool) $payload['update_stock'] : true;
			$up      = isset( $payload['update_price'] ) ? (bool) $payload['update_price'] : true;

			if ( isset( $index['ok'][ $tid ] ) ) {
				$applied = erp7sync_apply_inventory_sync_data( (int) $entry['template_id'], $index['ok'][ $tid ], $us, $up );
				if ( is_wp_error( $applied ) ) {
					$api_queue->mark_failed( (int) $row['id'], $applied->get_error_message() );
				} else {
					$api_queue->mark_completed( (int) $row['id'] );
				}
			} elseif ( isset( $index['err'][ $tid ] ) ) {
				$api_queue->mark_failed( (int) $row['id'], sanitize_text_field( $index['err'][ $tid ] ) );
			} else {
				$api_queue->release_for_retry( (int) $row['id'], 30 );
			}
		}
	}

	/**
	 * Queue rows waiting on a given product id.
	 *
	 * @param array $row_by_product Map of product id => rows.
	 * @param int   $product_id     Product id.
	 * @return array
	 */
	private function export_rows_for_product( $row_by_product, $product_id ) {
		$product_id = absint( $product_id );
		return isset( $row_by_product[ $product_id ] ) ? $row_by_product[ $product_id ] : array();
	}

	/**
	 * Handle a transport-level failure for a whole export chunk.
	 *
	 * Quota and payload-size refusals are permanent for this request: retrying
	 * resends an identical body that cannot succeed, burning every attempt before
	 * failing anyway. Everything else gets the normal per-row backoff.
	 *
	 * @param WP_Error           $error      Error from the request.
	 * @param array              $chunk_rows Rows in the chunk.
	 * @param array              $chunk_ids  Product ids in the chunk.
	 * @param ERP7Sync_Api_Queue $api_queue  Queue.
	 * @param array              $logs       Realtime log buffer, by reference.
	 * @return void
	 */
	private function handle_product_export_chunk_error( $error, $chunk_rows, $chunk_ids, $api_queue, &$logs ) {
		$err_msg   = $error->get_error_message();
		$err_code  = $error->get_error_code();
		$err_data  = $error->get_error_data();
		$status    = is_array( $err_data ) && isset( $err_data['status'] ) ? (int) $err_data['status'] : 0;
		// A plan refusal belongs here too: the token is valid and the permission
		// is what is missing, so every retry is refused identically.
		$permanent = ( 'quota_exceeded' === $err_code || 413 === $status
			|| ( function_exists( 'erp7sync_is_plan_refusal' ) && erp7sync_is_plan_refusal( $error ) ) );

		$this->logger->error(
			sprintf( erp7sync_log_text( 'Product export API queue: batch of %d - %s' ), count( $chunk_ids ), $err_msg ),
			'product'
		);

		foreach ( $chunk_rows as $chunk_row ) {
			if ( $permanent ) {
				$api_queue->mark_failed( $chunk_row['id'], sanitize_text_field( $err_msg ) );
				$this->increment_realtime_processed_and_decrement_remaining();
			} else {
				$api_queue->release_for_retry( $chunk_row['id'], (int) pow( 2, (int) $chunk_row['attempts'] + 1 ) );
			}
		}

		$logs[] = array(
			'time'    => current_time( 'mysql' ),
			'message' => $permanent
				? sprintf( '✗ %d product(s) failed: %s', count( $chunk_ids ), $err_msg )
				: sprintf( '✗ %d product(s) error: %s (will retry)', count( $chunk_ids ), $err_msg ),
			'type'    => 'error',
		);
	}

	/**
	 * Finalize a chunk the connector answered synchronously.
	 *
	 * Uses the same per-item index as the batched callback, so a product's verdict
	 * comes from `synced`/`errors` rather than the top-level success flag — one bad
	 * item in a batch flips that flag while the rest succeeded.
	 *
	 * @param array              $result     Connector response.
	 * @param array              $chunk_rows Rows in the chunk.
	 * @param ERP7Sync_Api_Queue $api_queue  Queue.
	 * @param array              $logs       Realtime log buffer, by reference.
	 * @return void
	 */
	private function finalize_product_export_chunk_sync( $result, $chunk_rows, $api_queue, &$logs ) {
		$data    = isset( $result['data'] ) && is_array( $result['data'] ) ? $result['data'] : array();
		$success = ! empty( $result['success'] );
		$message = isset( $result['message'] ) ? (string) $result['message'] : __( 'Middleware returned error', 'erp7-solutions-sync-for-odoo-and-woocommerce' );

		$index = function_exists( 'erp7sync_index_product_export_callback' )
			? erp7sync_index_product_export_callback( $data, $result )
			: array( 'ok' => array(), 'err' => array(), 'shaped' => false );

		foreach ( $chunk_rows as $chunk_row ) {
			$product_id = isset( $chunk_row['payload']['product_id'] ) ? absint( $chunk_row['payload']['product_id'] ) : 0;
			$key        = (string) $product_id;

			if ( ! $index['shaped'] ) {
				$row_ok   = $success;
				$row_item = $data;
				$row_err  = $message;
			} elseif ( isset( $index['ok'][ $key ] ) ) {
				$row_ok   = true;
				$row_item = $index['ok'][ $key ];
				$row_err  = '';
			} elseif ( isset( $index['err'][ $key ] ) ) {
				$row_ok   = false;
				$row_item = array();
				$row_err  = $index['err'][ $key ];
			} else {
				// No verdict for this product: retry rather than guess.
				$api_queue->release_for_retry( $chunk_row['id'], 30 );
				continue;
			}

			// Store the slice and apply it through the shared path, so the
			// synchronous and callback routes write products identically.
			$chunk_row['payload']['export_result'] = array(
				'ok'    => $row_ok,
				'item'  => $row_item,
				'error' => $row_err,
			);
			if ( function_exists( 'erp7sync_process_product_export_queue_row' ) ) {
				erp7sync_process_product_export_queue_row( $chunk_row );
			}

			$logs[] = array(
				'time'    => current_time( 'mysql' ),
				'message' => $row_ok
					? sprintf( '✓ Product %d exported', $product_id )
					: sprintf( '✗ Product %d failed: %s', $product_id, $row_err ),
				'type'    => $row_ok ? 'info' : 'error',
			);
		}
	}

	/**
	 * Process API request queue for product export.
	 *
	 * Uses the same wp_odoo_api_queue table with type=product_export.
	 * Sends product data to middleware; if middleware returns queued job_id, we wait for webhook.
	 */
	public function process_api_queue_products( $reschedule = true ) {
		// Nothing runs while the flow is switched off — not the timer, not the
		// queue. Rows already banked stay put; re-enabling resumes them.
		if ( function_exists( 'erp7sync_flow_enabled' )
			&& ! erp7sync_flow_enabled( ERP7Sync_Api_Queue::TYPE_PRODUCT_EXPORT ) ) {

			// ...but say so. This returned silently, so an export blocked by the
			// master looked identical to an export with nothing left to do: the
			// rows just sat there and no log line ever explained why. The import
			// drainer already announces this; the export one has to as well, or
			// the only symptom is a queue that never moves.
			if ( class_exists( 'ERP7Sync_Api_Queue' ) && isset( $this->logger ) ) {
				$erp7sync_pe_blocked = 0;
				$erp7sync_pe_queue   = new ERP7Sync_Api_Queue();
				if ( method_exists( $erp7sync_pe_queue, 'count_pending' ) ) {
					$erp7sync_pe_blocked = (int) $erp7sync_pe_queue->count_pending( ERP7Sync_Api_Queue::TYPE_PRODUCT_EXPORT );
				}
				// Only when there is something to block, and only once per
				// transition, so a switched-off flow does not log on every pass.
				if ( $erp7sync_pe_blocked > 0 && ! get_transient( 'erp7sync_product_export_blocked_notified' ) ) {
					set_transient( 'erp7sync_product_export_blocked_notified', 1, HOUR_IN_SECONDS );
					$this->logger->warning(
						sprintf(
							/* translators: %d: number of queued rows left in place */
							__( 'Product export is switched off, so %d queued item(s) cannot run. They are kept and will resume when “Enable Product Export” is turned back on.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
							$erp7sync_pe_blocked
						),
						'product'
					);
				}
			}
			return false;
		}
		delete_transient( 'erp7sync_product_export_blocked_notified' );

		if ( ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
			return false;
		}

		$api_queue  = new ERP7Sync_Api_Queue();
		// Default unchanged; throughput now comes from more passes per run.
		$batch_size = max( 1, min( 50, (int) apply_filters( 'erp7sync_product_export_per_tick', 10 ) ) );

		if ( ! class_exists( 'ERP7Sync_API_JSON2' ) ) {
			$this->logger->error( erp7sync_log_text( 'Product export API queue: ERP7Sync_API_JSON2 not loaded' ), 'product' );
			return false;
		}
		$middleware_api = new ERP7Sync_API_JSON2();

		$did_work = false;

		if ( ! $this->maybe_refresh_product_category_mappings( $middleware_api ) ) {
			return true;
		}

		// Apply results a batched callback stored on rows. The callback only
		// records each row's slice so it can ack inside the connector's 15s
		// window; the WooCommerce writes happen here. Same split product import
		// already uses.
		if ( function_exists( 'erp7sync_process_product_export_queue_row' ) ) {
			$apply_deadline = min(
				microtime( true ) + (float) apply_filters( 'erp7sync_product_export_apply_time_budget', 10 ),
				function_exists( 'erp7sync_api_queue_run_deadline' ) ? erp7sync_api_queue_run_deadline() : PHP_FLOAT_MAX
			);
			do {
				$webhook_rows = $api_queue->reserve_webhook_received( ERP7Sync_Api_Queue::TYPE_PRODUCT_EXPORT, $batch_size );
				if ( empty( $webhook_rows ) ) {
					break;
				}
				$did_work = true;
				foreach ( $webhook_rows as $webhook_row ) {
					erp7sync_process_product_export_queue_row( $webhook_row );
				}
			} while ( microtime( true ) < $apply_deadline );
		}

		// Back-pressure, mirroring the product import worker. Dispatching starts a
		// row's webhook timeout clock, and a batch starts N of them at once, so
		// without a cap a large run can time out rows the service had not reached
		// yet. Counts ITEMS, not batches.
		$in_flight = (int) $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_EXPORT, ERP7Sync_Api_Queue::STATUS_AWAITING_WEBHOOK )
			+ (int) $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_EXPORT, ERP7Sync_Api_Queue::STATUS_WEBHOOK_RECEIVED );
		$max_in_flight = max( 1, (int) apply_filters( 'erp7sync_product_export_max_in_flight', 60 ) );
		if ( $in_flight >= $max_in_flight ) {
			// Work remains, but it is the service's turn.
			return true;
		}
		$batch_size = min( $batch_size, $max_in_flight - $in_flight );

		$rows = $api_queue->reserve_next( ERP7Sync_Api_Queue::TYPE_PRODUCT_EXPORT, $batch_size );
		// Rows taken means a run is under way, so it owes a closing line. Armed
		// only by the outstanding-work check below, a run of unchanged products
		// never owed one: each row completes in the pass that takes it, so no
		// pass ever saw work outstanding, and the run ended in silence (QA
		// retest #5).
		if ( ! empty( $rows ) && ! get_option( 'erp7sync_product_export_summary_armed', false ) ) {
			update_option( 'erp7sync_product_export_summary_armed', 1, false );
		}
		if ( empty( $rows ) ) {
			// Rows whose callback never arrived must not hold the run open forever.
			if ( ! $did_work ) {
				$timed_out = $api_queue->fail_stale_awaiting_webhook(
					ERP7Sync_Api_Queue::TYPE_PRODUCT_EXPORT,
					(int) apply_filters( 'erp7sync_product_export_webhook_timeout_minutes', 15 )
				);
				if ( $timed_out > 0 ) {
					$this->logger->warning( sprintf( erp7sync_log_text( 'Product export: %d products got no answer from Odoo in time.' ), $timed_out ), 'product' );
				}
			}
			// Count pending BY STATUS, not count_pending(): the latter only sees
			// rows available right now, so a run whose rows are all in retry
			// backoff reads as finished and the flag is cleared mid-run. Under a
			// rate limit that is the normal state, and the progress panel and
			// widget would vanish while the run was still very much alive.
			$pending = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_EXPORT, ERP7Sync_Api_Queue::STATUS_PENDING );
			$awaiting = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_EXPORT, ERP7Sync_Api_Queue::STATUS_AWAITING_WEBHOOK );
			// Batched callbacks park results here until the apply pass runs. Without
			// it the run reports finished while products are still being written.
			$received = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_EXPORT, ERP7Sync_Api_Queue::STATUS_WEBHOOK_RECEIVED );

			// Arm the end-of-run summary while work is outstanding, so the verdict
			// is owed by the queue itself rather than by the progress UI's flag.
			// That flag gets cleared before the last rows finish applying, and the
			// summary used to hang off it: a 1,017-product run drained completely
			// and logged no verdict at all, leaving only per-product lines.
			if ( $pending > 0 || $awaiting > 0 || $received > 0 ) {
				if ( ! get_option( 'erp7sync_product_export_summary_armed', false ) ) {
					update_option( 'erp7sync_product_export_summary_armed', 1, false );
				}
			} elseif ( get_option( 'erp7sync_product_export_summary_armed', false ) ) {
				delete_option( 'erp7sync_product_export_summary_armed' );

				$erp7sync_run_since = (string) get_option( 'erp7sync_realtime_sync_started_at', '' );
				$erp7sync_pe_done   = (int) $api_queue->count_by_status_since( ERP7Sync_Api_Queue::TYPE_PRODUCT_EXPORT, ERP7Sync_Api_Queue::STATUS_COMPLETED, $erp7sync_run_since );
				$erp7sync_pe_failed = (int) $api_queue->count_by_status_since( ERP7Sync_Api_Queue::TYPE_PRODUCT_EXPORT, ERP7Sync_Api_Queue::STATUS_FAILED, $erp7sync_run_since );
				$erp7sync_pe_skipped = (int) get_option( 'erp7sync_realtime_sync_skipped', 0 );
				$erp7sync_pe_left    = get_option( 'erp7sync_realtime_sync_left_out', array() );
				$erp7sync_pe_left    = is_array( $erp7sync_pe_left ) ? $erp7sync_pe_left : array();
				if ( function_exists( 'erp7sync_sync_summary_message' ) && ( $erp7sync_pe_done > 0 || $erp7sync_pe_failed > 0 ) ) {
					// Left-out rows complete without being sent: counted with the
					// unchanged ones for "synced", then named on their own.
					$erp7sync_pe_msg = erp7sync_sync_summary_message( __( 'Product export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $erp7sync_pe_done - count( $erp7sync_pe_left ), $erp7sync_pe_failed, $erp7sync_pe_skipped );
					if ( $erp7sync_pe_left ) {
						$erp7sync_pe_msg .= ' · ' . sprintf(
							/* translators: 1: number left out, 2: product names */
							_n( '%1$d left out (order-import placeholder: %2$s)', '%1$d left out (order-import placeholders: %2$s)', count( $erp7sync_pe_left ), 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
							count( $erp7sync_pe_left ),
							implode( ', ', $erp7sync_pe_left )
						);
					}
					// Each run owes its own closing line, even when the last one
					// said the same words a moment ago.
					if ( method_exists( $this->logger, 'allow_repeat' ) ) {
						$this->logger->allow_repeat( $erp7sync_pe_failed > 0 ? 'warning' : 'success', 'product', $erp7sync_pe_msg );
					}
					if ( $erp7sync_pe_failed > 0 ) {
						$this->logger->warning( $erp7sync_pe_msg, 'product' );
					} elseif ( method_exists( $this->logger, 'success' ) ) {
						$this->logger->success( $erp7sync_pe_msg, 'product' );
					} else {
						$this->logger->info( $erp7sync_pe_msg, 'product' );
					}
				}
			}

			// If nothing left to send and nothing awaiting webhook, finalize realtime progress if it was running.
			//
			// Only when the active realtime run is actually the export. The
			// erp7sync_realtime_* options are shared by the products, inventory
			// and export variants, so without this type check an idle export
			// worker — which runs on every dispatcher pass — finalised whatever
			// run was live. An inventory sync of 1,737 products was marked
			// finished seconds after starting: flag cleared, remaining zeroed,
			// progress panel and widget gone, while the queue kept working.
			if ( 0 === $pending && 0 === $awaiting && 0 === $received
				&& 'export' === get_option( 'erp7sync_realtime_sync_type', '' )
				&& get_option( 'erp7sync_realtime_sync_running', false ) ) {
				update_option( 'erp7sync_realtime_sync_running', false );
				update_option( 'erp7sync_realtime_sync_remaining', 0 );
				update_option( 'erp7sync_realtime_sync_completed_at', current_time( 'mysql' ) );

				// The verdict itself is emitted by the armed check above, which does
				// not depend on this flag still being set.
				$erp7sync_pe_skipped = (int) get_option( 'erp7sync_product_export_quota_skipped', 0 );
				if ( $erp7sync_pe_skipped > 0 ) {
					$erp7sync_pe_total = (int) get_option( 'erp7sync_product_export_batch_total', 0 );
					$this->logger->warning( sprintf( erp7sync_log_text( 'Product export capped at %1$d of %2$d products (free plan limit).' ), max( 0, $erp7sync_pe_total - $erp7sync_pe_skipped ), $erp7sync_pe_total ), 'product' );
				}
			}
			// The apply pass above may have done work even with nothing to dispatch.
			return $did_work;
		}

		// Logs are stored as an array of entries {time,message,type}.
		$logs = get_option( 'erp7sync_realtime_sync_logs', array() );
		if ( ! is_array( $logs ) ) {
			$logs = array();
		}

		// Pre-flight. Rows that cannot be sent are finalized here, exactly as
		// before, and never enter a batch.
		$row_by_product = array();
		$products       = array();
		foreach ( $rows as $row ) {
			$product_id = isset( $row['payload']['product_id'] ) ? absint( $row['payload']['product_id'] ) : 0;
			if ( ! $product_id ) {
				$api_queue->mark_failed( $row['id'], __( 'Invalid product_id in payload', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
				$logs[] = array( 'time' => current_time( 'mysql' ), 'message' => '✗ Invalid product_id in payload', 'type' => 'error' );
				continue;
			}

			$product = wc_get_product( $product_id );
			if ( ! $product || ! is_a( $product, 'WC_Product' ) ) {
				$api_queue->mark_failed( $row['id'], __( 'Product not found', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
				$logs[] = array( 'time' => current_time( 'mysql' ), 'message' => sprintf( '✗ Product %d not found', $product_id ), 'type' => 'error' );
				// Count as processed (final).
				$this->increment_realtime_processed_and_decrement_remaining();
				continue;
			}

			// Never export a product the order import built as a placeholder.
			//
			// Those parents hold only the variants that happened to appear on an
			// order — one of four sizes, say — while Odoo has them all. Exporting
			// one is not a partial update: the service replaces the template's
			// attribute lines wholesale ([5, 0, 0] unlinks every existing line),
			// so Odoo would lose the variants WooCommerce has never seen.
			//
			// The flag is cleared by a full product import of that template,
			// which is the point at which the WooCommerce copy is complete and
			// safe to send back.
			if ( function_exists( 'erp7sync_is_partial_order_import_product' )
				&& erp7sync_is_partial_order_import_product( $product_id ) ) {
				// Done, not failed: leaving it out is the right outcome.
				$api_queue->mark_completed( $row['id'] );
				if ( function_exists( 'erp7sync_note_export_left_out' ) ) {
					erp7sync_note_export_left_out( $product_id, $product->get_name() );
				}
				$logs[] = array(
					'time'    => current_time( 'mysql' ),
					/* translators: 1: product id, 2: product name */
					'message' => sprintf( __( '⚠ Product %1$d (%2$s) skipped — incomplete copy from order import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $product_id, $product->get_name() ),
					'type'    => 'warning',
				);
				if ( function_exists( 'erp7sync_log_item' ) ) {
					erp7sync_log_item(
						'product',
						/* translators: 1: product name, 2: product id */
						sprintf( __( 'Product export SKIPPED: %1$s (#%2$d) — created by order import; run a product import for it first', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $product->get_name(), $product_id ),
						'skipped'
					);
				}
				$this->increment_realtime_processed_and_decrement_remaining();
				continue;
			}

			// Keyed by product id, holding a LIST of rows: two active rows for the
			// same product must both be finalized, but the product is only sent once.
			if ( ! isset( $row_by_product[ $product_id ] ) ) {
				$row_by_product[ $product_id ] = array();
				$products[]                    = $product;
			}
			$row_by_product[ $product_id ][] = $row;
		}

		if ( ! empty( $products ) ) {
			// One request per chunk instead of one per product. Chunks close on
			// item count or encoded size — see prepare_product_export_chunks().
			$per_request = max( 1, min( 50, (int) apply_filters( 'erp7sync_product_export_batch_size', 10 ) ) );
			$max_bytes   = max( 0, (int) apply_filters( 'erp7sync_product_export_max_request_bytes', 4194304 ) );
			$prepared    = $middleware_api->prepare_product_export_chunks( $products, $per_request, $max_bytes );

			// Products the API layer could not prepare would otherwise leave their
			// rows reserved with nothing explaining the silence.
			// Unchanged since the last accepted export: nothing to send, so the row
			// is done rather than failed. Costs zero Odoo requests.
			foreach ( ( isset( $prepared['unchanged'] ) ? $prepared['unchanged'] : array() ) as $unchanged_id => $unchanged_hash ) {
				foreach ( $this->export_rows_for_product( $row_by_product, $unchanged_id ) as $unchanged_row ) {
					$api_queue->mark_completed( $unchanged_row['id'] );
					$logs[] = array(
						'time'    => current_time( 'mysql' ),
						'message' => sprintf( '↷ Product %d unchanged since last sync — skipped', $unchanged_id ),
						'type'    => 'info',
					);
					$this->queue_product_export_extras_for_mapped_product( (int) $unchanged_id, false );
					// Counted separately so the closing line can say how much of the
					// run was real work. These rows complete without touching Odoo,
					// so reporting them as "synced" overstates what happened.
					update_option( 'erp7sync_realtime_sync_skipped', 1 + (int) get_option( 'erp7sync_realtime_sync_skipped', 0 ), false );
					$this->increment_realtime_processed_and_decrement_remaining();
					$did_work = true;
				}
			}

			foreach ( ( isset( $prepared['left_out'] ) ? $prepared['left_out'] : array() ) as $left_out_id => $left_out_name ) {
				foreach ( $this->export_rows_for_product( $row_by_product, $left_out_id ) as $left_out_row ) {
					$api_queue->mark_completed( $left_out_row['id'] );
					if ( function_exists( 'erp7sync_note_export_left_out' ) ) {
						erp7sync_note_export_left_out( $left_out_id, $left_out_name );
					}
					/* translators: 1: product id, 2: product name */
					$logs[] = array( 'time' => current_time( 'mysql' ), 'message' => sprintf( __( '⚠ Product %1$d (%2$s) left out — a placeholder from order import, already in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $left_out_id, $left_out_name ), 'type' => 'warning' );
					$this->increment_realtime_processed_and_decrement_remaining();
				}
			}

			foreach ( $prepared['skipped'] as $skipped_id => $reason ) {
				foreach ( $this->export_rows_for_product( $row_by_product, $skipped_id ) as $skipped_row ) {
					$api_queue->mark_failed( $skipped_row['id'], sanitize_text_field( (string) $reason ) );
					$logs[] = array( 'time' => current_time( 'mysql' ), 'message' => sprintf( '✗ Product %d could not be prepared: %s', $skipped_id, $reason ), 'type' => 'error' );
					$this->increment_realtime_processed_and_decrement_remaining();
				}
			}

			foreach ( $prepared['chunks'] as $chunk ) {
				$chunk_ids  = array();
				$chunk_rows = array();
				foreach ( $chunk as $entry ) {
					$entry_id = isset( $entry['woo_id'] ) ? absint( $entry['woo_id'] ) : 0;
					if ( ! $entry_id ) {
						continue;
					}
					$chunk_ids[] = $entry_id;
					foreach ( $this->export_rows_for_product( $row_by_product, $entry_id ) as $chunk_row ) {
						$chunk_rows[] = $chunk_row;
					}
				}
				if ( empty( $chunk_rows ) ) {
					continue;
				}

				$this->logger->info( sprintf( erp7sync_log_text( 'Sending %d products to Odoo…' ), count( $chunk_ids ) ), 'product' );
				$logs[] = array( 'time' => current_time( 'mysql' ), 'message' => sprintf( 'Sending %d product(s) to middleware...', count( $chunk_ids ) ), 'type' => 'info' );

				$result = $middleware_api->sync_prepared_products_bulk_sync_queued( $chunk );

				if ( is_wp_error( $result ) ) {
					$this->handle_product_export_chunk_error( $result, $chunk_rows, $chunk_ids, $api_queue, $logs );
					continue;
				}

				// Queued: one job id covers the whole chunk. The callback fans it
				// back out across these rows by woo_id.
				$job_id = $this->get_queued_job_id( $result );
				if ( $job_id ) {
					$row_ids = array_map( function ( $r ) { return (int) $r['id']; }, $chunk_rows );
					$updated = $api_queue->mark_awaiting_webhook_bulk( $row_ids, $job_id );
					if ( $updated === count( $row_ids ) ) {
						$this->logger->info( sprintf( erp7sync_log_text( 'Sent %d products to Odoo — waiting for Odoo to answer.' ), count( $chunk_ids ) ), 'product' );
						$this->logger->debug( sprintf( 'Product export batch of %1$d: connector job %2$s', count( $chunk_ids ), $job_id ), 'product' );
						$logs[] = array( 'time' => current_time( 'mysql' ), 'message' => sprintf( 'Queued %d product(s) on middleware (job_id: %s). Waiting for callback...', count( $chunk_ids ), $job_id ), 'type' => 'info' );
					} else {
						// Partial transition would strand the rest in processing.
						foreach ( $chunk_rows as $chunk_row ) {
							$api_queue->release_for_retry( $chunk_row['id'], (int) pow( 2, (int) $chunk_row['attempts'] + 1 ) );
						}
					}
					continue;
				}

				// Synchronous response (queue disabled or Redis down): the connector
				// answered with per-item results, so finalize them here through the
				// same indexer the callback uses.
				$this->finalize_product_export_chunk_sync( $result, $chunk_rows, $api_queue, $logs );
			}
		}

		// Keep only last 200 log entries.
		if ( count( $logs ) > 200 ) {
			$logs = array_slice( $logs, -200 );
		}
		update_option( 'erp7sync_realtime_sync_logs', $logs );

		$pending = $api_queue->count_pending( ERP7Sync_Api_Queue::TYPE_PRODUCT_EXPORT );
		// Results parked by a batched callback still need applying, and they are
		// not "pending" — without counting them the dispatcher stops chaining and
		// the apply pass waits for the next scheduled tick.
		$to_apply = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_EXPORT, ERP7Sync_Api_Queue::STATUS_WEBHOOK_RECEIVED );
		if ( $reschedule && ( $pending > 0 || $to_apply > 0 ) ) {
			$this->schedule_api_queue_all( 5 );
		}
		return ( $pending > 0 || $to_apply > 0 );
	}

	/**
	 * One-time-per-run Odoo category tree refresh. False means retry next tick and do not dispatch products.
	 *
	 * @param ERP7Sync_API_JSON2 $api API client.
	 * @return bool
	 */
	private function maybe_refresh_product_category_mappings( $api ) {
		if ( ! get_option( 'erp7sync_product_export_category_refresh_pending', false ) ) {
			return true;
		}
		if ( function_exists( 'erp7sync_get_setting' ) && 'yes' !== erp7sync_get_setting( 'product_export_categories', 'yes' ) ) {
			delete_option( 'erp7sync_product_export_category_refresh_pending' );
			return true;
		}
		if ( ! $api || ! method_exists( $api, 'refresh_product_category_mappings' ) ) {
			return true;
		}

		$lock = 'erp7sync_product_export_category_refresh_lock';
		if ( get_transient( $lock ) ) {
			return false;
		}
		set_transient( $lock, 1, 120 );

		try {
			$result = $api->refresh_product_category_mappings();
		} catch ( Throwable $e ) {
			delete_transient( $lock );
			if ( $this->logger ) {
				$this->logger->warning( sprintf( erp7sync_log_text( 'Category mapping refresh exception: %s' ), $e->getMessage() ), 'product' );
			}
			return false;
		}
		delete_transient( $lock );

		if ( is_wp_error( $result ) ) {
			// A plan refusal here is what a stuck export actually looks like: the
			// category read is the first call of every export tick, so a settled
			// 403 made the worker return "work remains" for ever. One store spent
			// six days requeueing the same rows every couple of hours, logging
			// "API refused product.category/search_read with 403" and showing the
			// merchant nothing at all. Stop the run and say why instead.
			if ( function_exists( 'erp7sync_is_plan_refusal' ) && erp7sync_is_plan_refusal( $result ) ) {
				$erp7sync_reason = $result->get_error_message();
				delete_option( 'erp7sync_product_export_category_refresh_pending' );
				if ( class_exists( 'ERP7Sync_Api_Queue' ) ) {
					$erp7sync_pe_queue = new ERP7Sync_Api_Queue();
					if ( method_exists( $erp7sync_pe_queue, 'fail_pending_by_type' ) ) {
						$erp7sync_pe_queue->fail_pending_by_type( ERP7Sync_Api_Queue::TYPE_PRODUCT_EXPORT, $erp7sync_reason );
					}
				}
				if ( function_exists( 'erp7sync_set_sync_blocked_reason' ) ) {
					erp7sync_set_sync_blocked_reason( 'product_export', $erp7sync_reason );
				}
				if ( function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
					erp7sync_append_realtime_sync_log( $erp7sync_reason, 'error', 'export' );
				}
				if ( $this->logger ) {
					$this->logger->error( sprintf( erp7sync_log_text( 'Product export stopped: %s' ), $erp7sync_reason ), 'product' );
				}
				// Only the export run is over; another flow may own the shared flag.
				if ( 'export' === (string) get_option( 'erp7sync_realtime_sync_type', '' ) ) {
					update_option( 'erp7sync_realtime_sync_running', false );
				}
				return false;
			}
			if ( $this->logger ) {
				$this->logger->warning( sprintf( erp7sync_log_text( 'Category mapping refresh failed: %s' ), $result->get_error_message() ), 'product' );
			}
			return false;
		}

		delete_option( 'erp7sync_product_export_category_refresh_pending' );
		if ( $this->logger ) {
			$this->logger->info( sprintf( erp7sync_log_text( 'Category mapping refresh complete: %d WooCommerce term(s) mapped.' ), (int) $result ), 'product' );
		}
		return true;
	}

	/**
	 * Enqueue extras for a product that already has `_odoo_product_id`.
	 *
	 * @param int  $product_id           Woo product ID.
	 * @param bool $template_was_created Whether the Odoo template was just created.
	 * @return void
	 */
	private function queue_product_export_extras_for_mapped_product( $product_id, $template_was_created = false ) {
		$product_id  = absint( $product_id );
		$template_id = $product_id ? absint( get_post_meta( $product_id, '_odoo_product_id', true ) ) : 0;
		if ( ! $template_id || ! function_exists( 'erp7sync_queue_product_export_extras' ) ) {
			return;
		}
		erp7sync_queue_product_export_extras( $product_id, $template_id, $template_was_created );
	}

	/**
	 * Process post-export extras (categ_id + featured image). JSON-2 writes, queue=0.
	 *
	 * @param bool $reschedule Whether to chain another dispatcher tick.
	 * @return bool Whether more extras work remains.
	 */
	public function process_api_queue_product_export_extras( $reschedule = true ) {
		if ( function_exists( 'erp7sync_flow_enabled' )
			&& ! erp7sync_flow_enabled( ERP7Sync_Api_Queue::TYPE_PRODUCT_EXPORT_EXTRAS ) ) {
			return false;
		}
		if ( ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
			return false;
		}

		$api_queue  = new ERP7Sync_Api_Queue();
		$batch_size = max( 1, min( 20, (int) apply_filters( 'erp7sync_product_export_extras_per_tick', 5 ) ) );
		$rows       = $api_queue->reserve_next( ERP7Sync_Api_Queue::TYPE_PRODUCT_EXPORT_EXTRAS, $batch_size );
		if ( empty( $rows ) ) {
			$pending = (int) $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_EXPORT_EXTRAS, ERP7Sync_Api_Queue::STATUS_PENDING );
			return $pending > 0;
		}

		if ( ! class_exists( 'ERP7Sync_API_JSON2' ) ) {
			if ( $this->logger ) {
				$this->logger->error( erp7sync_log_text( 'Product export extras: ERP7Sync_API_JSON2 not loaded' ), 'product' );
			}
			return false;
		}
		$api = new ERP7Sync_API_JSON2();

		foreach ( $rows as $row ) {
			$product_id            = isset( $row['payload']['product_id'] ) ? absint( $row['payload']['product_id'] ) : 0;
			$template_id           = isset( $row['payload']['template_id'] ) ? absint( $row['payload']['template_id'] ) : 0;
			$template_was_created  = ! empty( $row['payload']['template_was_created'] );

			if ( ! $product_id || ! $template_id ) {
				$api_queue->mark_failed( $row['id'], __( 'Invalid product_id or template_id in extras payload', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
				continue;
			}

			$product = wc_get_product( $product_id );
			if ( ! $product || ! is_a( $product, 'WC_Product' ) ) {
				$api_queue->mark_failed( $row['id'], __( 'Product not found for export extras', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
				continue;
			}

			$result = $api->apply_product_export_extras( $product, $template_id, $template_was_created );
			if ( is_wp_error( $result ) ) {
				$message = $result->get_error_message();
				if ( $this->logger ) {
					$this->logger->warning(
						sprintf( erp7sync_log_text( 'Product export extras: product %d template %d — %s' ), $product_id, $template_id, $message ),
						'product'
					);
				}
				if ( function_exists( 'erp7sync_is_transient_sync_failure' ) && erp7sync_is_transient_sync_failure( $message ) ) {
					$api_queue->release_for_retry( $row['id'], (int) pow( 2, (int) $row['attempts'] + 1 ), $message, false );
				} else {
					$api_queue->release_for_retry( $row['id'], (int) pow( 2, (int) $row['attempts'] + 1 ), $message, true );
				}
				continue;
			}

			$api_queue->mark_completed( $row['id'] );
			if ( $this->logger ) {
				$this->logger->info(
					sprintf( erp7sync_log_text( 'Product export extras completed for product %d (template %d).' ), $product_id, $template_id ),
					'product'
				);
			}
		}

		$pending = (int) $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_EXPORT_EXTRAS, ERP7Sync_Api_Queue::STATUS_PENDING );
		if ( $reschedule && $pending > 0 ) {
			$this->schedule_api_queue_all( 5 );
		}
		return $pending > 0;
	}

	/**
	 * Process the deferred Odoo eCommerce import (description + gallery).
	 *
	 * Deliberately asymmetric with the export-extras worker: this type is NOT a
	 * member of erp7sync_product_flow_busy(), so outstanding rows here can never
	 * hold up a product import — but the reverse gate below means these rows sit
	 * still until the import, export and inventory queues have drained. That is
	 * what makes the eCommerce work run *after* the product import rather than
	 * competing with it for the Odoo rate budget.
	 *
	 * @param bool $reschedule Whether to chain another dispatcher tick.
	 * @return bool Whether more eCommerce import work remains.
	 */
	public function process_api_queue_product_import_extras( $reschedule = true ) {
		if ( function_exists( 'erp7sync_flow_enabled' )
			&& ! erp7sync_flow_enabled( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT_EXTRAS ) ) {
			return false;
		}
		if ( ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
			return false;
		}

		$api_queue = new ERP7Sync_Api_Queue();
		$pending   = (int) $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT_EXTRAS, ERP7Sync_Api_Queue::STATUS_PENDING );

		// Stand aside while any product flow is still moving.
		if ( function_exists( 'erp7sync_product_flow_busy' ) ) {
			$busy = erp7sync_product_flow_busy( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT_EXTRAS );
			if ( '' !== $busy ) {
				return $pending > 0;
			}
		}

		$batch_size = max( 1, min( 100, (int) apply_filters( 'erp7sync_product_import_extras_per_tick', 50 ) ) );
		$rows       = $api_queue->reserve_next( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT_EXTRAS, $batch_size );
		if ( empty( $rows ) ) {
			return $pending > 0;
		}

		if ( ! class_exists( 'ERP7Sync_API_JSON2' ) ) {
			if ( $this->logger ) {
				$this->logger->error( erp7sync_log_text( 'Product import extras: ERP7Sync_API_JSON2 not loaded' ), 'product-import' );
			}
			return false;
		}
		$api = new ERP7Sync_API_JSON2();

		// One read tells us which of this batch have anything worth fetching.
		// On a typical catalogue almost none do, and those get closed out below
		// without a single further Odoo call.
		$batch_templates = array();
		foreach ( $rows as $row ) {
			$tid = isset( $row['payload']['template_id'] ) ? absint( $row['payload']['template_id'] ) : 0;
			if ( $tid ) {
				$batch_templates[] = $tid;
			}
		}

		$needs_extras = $api->filter_templates_needing_import_extras( $batch_templates );
		if ( is_wp_error( $needs_extras ) ) {
			// Detection failed: fall back to the per-product path rather than
			// wrongly closing rows that may well have content.
			if ( $this->logger ) {
				$this->logger->warning(
					sprintf( erp7sync_log_text( 'Product import extras: batch detection failed, falling back per product — %s' ), $needs_extras->get_error_message() ),
					'product-import'
				);
			}
			$needs_extras = array();
		}

		// Main images a few per Odoo call instead of one per product. Only for
		// products that will actually read one: an existing image is kept while
		// updates are off, and a template the check cleared needs nothing.
		if ( is_callable( array( $api, 'plan_featured_image_reads' ) ) ) {
			$erp7sync_update_images = 'yes' === erp7sync_get_setting( 'product_import_update', 'no' )
				|| ( function_exists( 'erp7sync_image_import_run' ) && erp7sync_image_import_run() );
			$erp7sync_image_reads   = array();
			foreach ( $rows as $row ) {
				$erp7sync_pid = isset( $row['payload']['product_id'] ) ? absint( $row['payload']['product_id'] ) : 0;
				$erp7sync_tid = isset( $row['payload']['template_id'] ) ? absint( $row['payload']['template_id'] ) : 0;
				if ( ! $erp7sync_pid || ! $erp7sync_tid || ( isset( $needs_extras[ $erp7sync_tid ] ) && false === $needs_extras[ $erp7sync_tid ] ) ) {
					continue;
				}
				if ( ! $erp7sync_update_images && has_post_thumbnail( $erp7sync_pid ) ) {
					continue;
				}
				$erp7sync_image_reads[] = $erp7sync_tid;
			}
			$api->plan_featured_image_reads( $erp7sync_image_reads );
		}

		foreach ( $rows as $row ) {
			$product_id  = isset( $row['payload']['product_id'] ) ? absint( $row['payload']['product_id'] ) : 0;
			$template_id = isset( $row['payload']['template_id'] ) ? absint( $row['payload']['template_id'] ) : 0;

			if ( ! $product_id || ! $template_id ) {
				$api_queue->mark_failed( $row['id'], __( 'Invalid product_id or template_id in eCommerce import payload', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
				continue;
			}

			$product = wc_get_product( $product_id );
			if ( ! $product || ! is_a( $product, 'WC_Product' ) ) {
				$api_queue->mark_failed( $row['id'], __( 'Product not found for eCommerce import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
				continue;
			}

			// Odoo has nothing for this product. Skip unless a previous run left
			// a gallery here — that has to be cleared, and clearing is local.
			if ( isset( $needs_extras[ $template_id ] ) && false === $needs_extras[ $template_id ]
				&& '' === (string) get_post_meta( $product_id, '_erp7sync_gallery_signature', true ) ) {
				$api_queue->mark_completed( $row['id'] );
				continue;
			}

			if ( function_exists( 'erp7sync_set_import_extras_activity' ) ) {
				erp7sync_set_import_extras_activity(
					sprintf(
						/* translators: %s: product name. */
						__( 'Importing "%s"', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						$product->get_name()
					)
				);
			}

			// Inbound: the image and the description save the product, and a product
			// save must not send what Odoo just gave us straight back to Odoo.
			$result = function_exists( 'erp7sync_without_product_export' )
				? erp7sync_without_product_export(
					function () use ( $api, $product, $template_id ) {
						return $api->apply_product_import_extras( $product, $template_id );
					}
				)
				: $api->apply_product_import_extras( $product, $template_id );
			if ( is_wp_error( $result ) ) {
				$message = $result->get_error_message();
				if ( $this->logger ) {
					$this->logger->warning(
						sprintf( erp7sync_log_text( 'Product import extras: product %d template %d — %s' ), $product_id, $template_id, $message ),
						'product-import'
					);
				}
				if ( function_exists( 'erp7sync_is_transient_sync_failure' ) && erp7sync_is_transient_sync_failure( $message ) ) {
					$api_queue->release_for_retry( $row['id'], (int) pow( 2, (int) $row['attempts'] + 1 ), $message, false );
				} else {
					$api_queue->release_for_retry( $row['id'], (int) pow( 2, (int) $row['attempts'] + 1 ), $message, true );
				}
				continue;
			}

			$api_queue->mark_completed( $row['id'] );
			if ( $this->logger ) {
				$this->logger->info(
					sprintf( erp7sync_log_text( 'Media import row completed for product %d (template %d).' ), $product_id, $template_id ),
					'product-import'
				);
			}
		}

		$pending = (int) $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT_EXTRAS, ERP7Sync_Api_Queue::STATUS_PENDING );
		if ( 0 === $pending ) {
			if ( function_exists( 'erp7sync_set_import_extras_activity' ) ) {
				erp7sync_set_import_extras_activity( '' );
			}
			// Only when a run was actually in progress: the Media tab shows this
			// as "Last image import completed at", and stamping it every time
			// the queue is found empty would date a run that never happened.
			if ( get_option( 'erp7sync_image_import_run' ) ) {
				update_option( 'erp7sync_media_import_completed_at', current_time( 'mysql' ), false );
			}
			delete_option( 'erp7sync_image_import_run' );
		}
		if ( $reschedule && $pending > 0 ) {
			$this->schedule_api_queue_all( 5 );
		}
		return $pending > 0;
	}

	/**
	 * Process API request queue for product import (Odoo -> WooCommerce).
	 *
	 * Queue rows: type=product_import, payload={template_id: <odoo product.template id>}
	 * Worker sends request to middleware; if middleware queues, we wait for webhook with final product data.
	 */
	public function process_api_queue_product_import( $reschedule = true ) {
		// Nothing runs while the flow is switched off — not the timer, not the
		// queue. Rows already banked stay put; re-enabling resumes them.
		if ( function_exists( 'erp7sync_flow_enabled' )
			&& ! erp7sync_flow_enabled( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT ) ) {

			// ...but the run FLAG must not stay set, or the progress widget reports
			// "Sync in progress — 0/100" forever for work that cannot start. The
			// rows are deliberately kept; only the claim that something is
			// happening is withdrawn, and once, so a disabled flow does not write
			// an option on every dispatcher pass.
			if ( get_option( 'erp7sync_product_import_running' ) ) {
				update_option( 'erp7sync_product_import_running', false );
				if ( isset( $this->logger ) ) {
					$this->logger->warning(
						sprintf(
							/* translators: %d: number of queued rows left in place */
							__( 'Product import is switched off, so %d queued item(s) cannot run. They are kept and will resume when the master switch is turned back on.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
							(int) get_option( 'erp7sync_product_import_remaining', 0 )
						),
						'product-import'
					);
				}
			}
			return false;
		}

		if ( ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
			return false;
		}
		$api_queue  = new ERP7Sync_Api_Queue();
		$unified_settings = get_option( 'erp7sync_integration_settings', array() );
		$batch_size       = absint( $unified_settings['product_import_batch_size'] ?? 25 );
		$batch_size       = max( 1, min( 250, $batch_size ) );
		$import_per_tick  = (int) apply_filters( 'erp7sync_product_import_webhook_process_per_tick', 5 );
		$import_per_tick  = max( 1, min( 25, $import_per_tick ) );
		// Dispatching is cheap locally — an HTTP POST that returns a job id — but
		// each one becomes several Odoo reads service-side, and Odoo Online
		// throttles bursts hard. 20 produced 7k+ 429s on a 1.2k-product import,
		// so the default stays conservative; the service paces itself and the
		// filter is there for stores whose Odoo can take more.
		$dispatch_per_tick = (int) apply_filters( 'erp7sync_product_import_dispatch_per_tick', 10 );
		$dispatch_per_tick = max( 1, min( max( 50, $batch_size ), $dispatch_per_tick ) );
		$did_work         = false;

		$stop = (bool) get_option( 'erp7sync_product_import_stop', false );
		if ( $stop ) {
			if ( function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
				erp7sync_append_realtime_sync_log( __( 'Product import stopped by user (queue cleared).', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), 'warning' );
			}
			$api_queue->delete_pending_by_type( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT );
			update_option( 'erp7sync_product_import_running', false );
			update_option( 'erp7sync_product_import_remaining', 0 );
			delete_transient( 'erp7sync_import_in_progress' );
			delete_option( 'erp7sync_product_import_stop' );
			return false;
		}

		// Background import: apply received webhook payloads. Drain within a
		// time budget instead of one small batch per tick — cron ticks are not
		// reliable (Local/wp-cron races), and relying on the NEXT tick left
		// dozens of rows parked in webhook_received indefinitely.
		if ( function_exists( 'erp7sync_process_product_import_queue_row' ) ) {
			// Clamp to the dispatcher's run budget. Six flows each opening their
			// own 10s budget would blow a 45s run wide open; outside a run the
			// helper returns PHP_FLOAT_MAX, so behaviour is unchanged.
			$apply_deadline = min(
				microtime( true ) + (float) apply_filters( 'erp7sync_product_import_apply_time_budget', 10 ),
				erp7sync_api_queue_run_deadline()
			);
			do {
				if ( get_option( 'erp7sync_product_import_stop', false ) ) {
					break;
				}
				$webhook_rows = $api_queue->reserve_webhook_received( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, $import_per_tick );
				if ( empty( $webhook_rows ) ) {
					break;
				}
				$did_work = true;
				foreach ( $webhook_rows as $webhook_row ) {
					if ( get_option( 'erp7sync_product_import_stop', false ) ) {
						break 2;
					}
					erp7sync_process_product_import_queue_row( $webhook_row, isset( $webhook_row['middleware_job_id'] ) ? (string) $webhook_row['middleware_job_id'] : '' );
				}
			} while ( microtime( true ) < $apply_deadline );
		}

		// Back-pressure. Dispatching puts a row into awaiting_webhook and starts
		// its timeout clock, but the service may be pacing itself against Odoo's
		// rate limit and take far longer than that clock to get to it. Firing the
		// whole catalogue at once therefore times out rows the service was going
		// to handle — 320 of 1201 in one run, every one of them waiting the full
		// window without ever being attempted.
		//
		// Only keep a bounded number of rows in flight, so each is dispatched
		// close to when it will actually be processed. This paces the plugin to
		// whatever throughput the service is achieving, automatically.
		$in_flight = (int) $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, ERP7Sync_Api_Queue::STATUS_AWAITING_WEBHOOK )
			+ (int) $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, ERP7Sync_Api_Queue::STATUS_WEBHOOK_RECEIVED );
		$max_in_flight = max( 1, (int) apply_filters( 'erp7sync_product_import_max_in_flight', 60 ) );
		if ( $in_flight >= $max_in_flight ) {
			// Work remains, but it is the service's turn — come back next pass.
			return true;
		}
		$dispatch_per_tick = min( $dispatch_per_tick, $max_in_flight - $in_flight );

		$rows = $api_queue->reserve_next( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, $dispatch_per_tick );
		if ( empty( $rows ) ) {
			if ( ! $did_work ) {
				// Rows whose middleware webhook never arrived (dead job, undeliverable
				// callback) must not block completion forever: time them out as failed.
				if ( method_exists( $api_queue, 'fail_stale_awaiting_webhook' ) ) {
					// Must exceed the longest the service may hold a job. When Odoo
					// rate limits, the service defers that host's jobs for up to
					// 5 minutes before even attempting them, so a 5-minute window
					// here would time out work that is still perfectly alive —
					// failing rows the service was about to complete.
					$stale_minutes = (int) apply_filters( 'erp7sync_product_import_webhook_timeout_minutes', 15 );
					$timed_out     = $api_queue->fail_stale_awaiting_webhook( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, $stale_minutes );
					if ( $timed_out > 0 ) {
						for ( $i = 0; $i < $timed_out; $i++ ) {
							$this->decrement_product_import_remaining();
						}
						$this->logger->warning( sprintf( erp7sync_log_text( 'Product import: %d products got no answer from Odoo in time; they are marked failed so the run can finish.' ), $timed_out ), 'product-import' );
						if ( function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
							/* translators: %d: number of timed-out jobs */
							erp7sync_append_realtime_sync_log( sprintf( __( '%d job(s) timed out waiting for the middleware webhook — marked failed.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $timed_out ), 'warning' );
						}
					}
				}
				// By status, not count_pending() — see the note in the product
				// export worker: backing-off rows would otherwise mark the run
				// complete while it is still going.
				$pending    = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, ERP7Sync_Api_Queue::STATUS_PENDING );
				$awaiting   = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, ERP7Sync_Api_Queue::STATUS_AWAITING_WEBHOOK );
				$received   = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, ERP7Sync_Api_Queue::STATUS_WEBHOOK_RECEIVED );
				$processing = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, ERP7Sync_Api_Queue::STATUS_PROCESSING );
				if ( 0 === $pending && 0 === $awaiting && 0 === $received && 0 === $processing && get_option( 'erp7sync_product_import_running', false ) ) {
					update_option( 'erp7sync_product_import_running', false );
					update_option( 'erp7sync_product_import_completed_at', current_time( 'mysql' ) );
					update_option( 'erp7sync_product_import_remaining', 0 );
					delete_transient( 'erp7sync_import_in_progress' );
					$completed_count = (int) $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, ERP7Sync_Api_Queue::STATUS_COMPLETED );
					$failed_count    = (int) $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, ERP7Sync_Api_Queue::STATUS_FAILED );

					// Record the outcome now, while the rows still exist. The
					// widget reads these instead of recounting: the next
					// scheduled run deletes completed/failed rows, so a later
					// recount reported the failures as zero and shrank the total
					// to match ("22 of 22" for a 54-item run).
					update_option( 'erp7sync_product_import_successful', $completed_count );
					update_option( 'erp7sync_product_import_failed', $failed_count );
					$erp7sync_summary = function_exists( 'erp7sync_sync_summary_message' )
						? erp7sync_sync_summary_message( __( 'Product import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $completed_count, $failed_count )
						: sprintf( 'Product import completed: %d imported, %d failed.', $completed_count, $failed_count );
					if ( method_exists( $this->logger, 'success' ) && 0 === $failed_count ) {
						$this->logger->success( $erp7sync_summary, 'product-import' );
					} else {
						$this->logger->warning( $erp7sync_summary, 'product-import' );
					}
					if ( 'products' === get_option( 'erp7sync_realtime_sync_type', '' ) ) {
						if ( function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
							/* translators: 1: imported count, 2: failed count */
							erp7sync_append_realtime_sync_log( $erp7sync_summary, $failed_count > 0 ? 'warning' : 'info' );
						}
						update_option( 'erp7sync_realtime_sync_running', false );
						update_option( 'erp7sync_realtime_sync_remaining', 0 );
					}
				}
			}
			if ( $did_work ) {
				$pending    = $api_queue->count_pending( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT );
				$processing = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, ERP7Sync_Api_Queue::STATUS_PROCESSING );
				$awaiting   = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, ERP7Sync_Api_Queue::STATUS_AWAITING_WEBHOOK );
				$received   = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, ERP7Sync_Api_Queue::STATUS_WEBHOOK_RECEIVED );
				if ( $reschedule && ( $pending > 0 || $processing > 0 || $awaiting > 0 || $received > 0 ) ) {
					$this->schedule_api_queue_all( 5 );
				}
				return ( $pending > 0 || $processing > 0 || $awaiting > 0 || $received > 0 );
			}
			return false;
		}

		$did_work = true;

		if ( ! class_exists( 'ERP7Sync_API' ) ) {
			$this->logger->error( erp7sync_log_text( 'Product import API queue: ERP7Sync_API not loaded' ), 'product-import' );
			return false;
		}
		// The product-sync class file is in the Lite loader's admin/cron-only
		// list, but this runs on REST requests (webhook receipt triggers
		// immediate processing) and on the front-end shutdown drain too.
		if ( function_exists( 'erp7sync_ensure_class' ) ) {
			erp7sync_ensure_class( 'ERP7Sync_Product_Sync' );
		}
		if ( ! class_exists( 'ERP7Sync_Product_Sync' ) ) {
			$this->logger->error( erp7sync_log_text( 'Product import API queue: ERP7Sync_Product_Sync not loaded' ), 'product-import' );
			return false;
		}

		$api          = new ERP7Sync_API();
		$product_sync = new ERP7Sync_Product_Sync();

		// Batched read: one request covers many templates and the service answers
		// them from two Odoo calls instead of ~8 per product. Set the batch size to
		// 1 to fall back to the per-template path below, which is the rollback lever.
		$erp7sync_import_bulk = max( 1, min( 100, (int) apply_filters( 'erp7sync_product_import_batch_read_size', 25 ) ) );
		$erp7sync_backend     = $api->get_backend();
		if ( $erp7sync_import_bulk > 1
			&& ! get_option( 'erp7sync_product_import_stop', false )
			&& method_exists( $erp7sync_backend, 'import_products_bulk' )
			&& $this->dispatch_product_import_batches( $rows, $erp7sync_backend, $api_queue, $erp7sync_import_bulk )
		) {
			$pending = $api_queue->count_pending( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT );
			if ( $reschedule && $pending > 0 ) {
				$this->schedule_api_queue_all( 5 );
			}
			return true;
		}

		foreach ( $rows as $row ) {

			if ( get_option( 'erp7sync_product_import_stop', false ) ) {
				$api_queue->mark_failed( $row['id'], __( 'Stopped by user', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
				if ( function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
					erp7sync_append_realtime_sync_log( __( 'Row skipped: import stopped by user.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), 'warning' );
				}
				$this->decrement_product_import_remaining();
				continue;
			}

			$template_id = isset( $row['payload']['template_id'] ) ? absint( $row['payload']['template_id'] ) : 0;
			if ( ! $template_id ) {
				$api_queue->mark_failed( $row['id'], __( 'Invalid template_id in payload', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
				if ( function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
					erp7sync_append_realtime_sync_log( __( 'Invalid template ID in queue row — marked failed.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), 'error' );
				}
				$this->decrement_product_import_remaining();
				continue;
			}
			
			$this->logger->info( sprintf( erp7sync_log_text( 'Asking Odoo for product %d…' ), $template_id ), 'product-import' );
			erp7sync_log_item(
				'product-import',
				/* translators: %d: Odoo product template id */
				sprintf( __( 'Product import STARTED: Odoo template %d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $template_id ),
				'started'
			);
			if ( function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
				erp7sync_append_realtime_sync_log(
					sprintf(
						/* translators: %d: Odoo product.template ID */
						__( 'Requesting product template %d from middleware…', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						$template_id
					),
					'info'
				);
			}
			$backend = $api->get_backend();
			$result = $backend->import_product( $template_id );
			
			if ( is_wp_error( $result ) ) {
				$err_msg = $result->get_error_message();
				erp7sync_log_item(
					'product-import',
					/* translators: 1: Odoo product template id, 2: failure reason */
					sprintf( __( 'Product import FAILED: Odoo template %1$d — %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $template_id, $err_msg ),
					'failed'
				);
				if ( function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
					erp7sync_append_realtime_sync_log(
						sprintf(
							/* translators: 1: template id, 2: error */
							__( 'Template %1$d: API error — %2$s (will retry)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
							$template_id,
							$err_msg
						),
						'warning'
					);
				}
				$api_queue->release_for_retry( $row['id'], (int) pow( 2, (int) $row['attempts'] + 1 ) );
				continue;
			}

			// Middleware queued the job: save job_id and wait for webhook to import product into WooCommerce.
			$job_id = $this->get_queued_job_id( $result );
			
			if ( $job_id ) {
				if ( $api_queue->mark_awaiting_webhook( $row['id'], $job_id ) ) {
					$this->logger->info( sprintf( erp7sync_log_text( 'Asked Odoo for product %d — waiting for its details.' ), $template_id ), 'product-import' );
					$this->logger->debug( sprintf( 'Odoo product %1$d: connector job %2$s', $template_id, $job_id ), 'product-import' );
					if ( function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
						erp7sync_append_realtime_sync_log(
							sprintf(
								/* translators: 1: template id, 2: middleware job id */
								__( 'Template %1$d: queued on middleware (job %2$s) — waiting for response…', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
								$template_id,
								$job_id
							),
							'info'
						);
					}
				} else {
					if ( function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
						erp7sync_append_realtime_sync_log(
							sprintf(
								/* translators: %d: template id */
								__( 'Template %d: could not mark awaiting webhook — will retry', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
								$template_id
							),
							'warning'
						);
					}
					$api_queue->release_for_retry( $row['id'], (int) pow( 2, (int) $row['attempts'] + 1 ) );
				}
				continue;
			}

			// Synchronous response: import into WooCommerce now.
			if ( isset( $result['success'] ) && $result['success'] && ! empty( $result['data'] ) && is_array( $result['data'] ) ) {
				$imported_id = $product_sync->import_from_odoo( $result['data'] );
				if ( is_wp_error( $imported_id ) ) {
					$api_queue->mark_failed( $row['id'], $imported_id->get_error_message() );
					if ( function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
						erp7sync_append_realtime_sync_log(
							sprintf(
								/* translators: 1: template id, 2: error */
								__( 'Template %1$d: import failed — %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
								$template_id,
								$imported_id->get_error_message()
							),
							'error'
						);
					}
				} else {
					$api_queue->mark_completed( $row['id'] );
					update_option( 'erp7sync_product_import_last_sync', current_time( 'mysql' ) );
					if ( function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
						erp7sync_append_realtime_sync_log(
							sprintf(
								/* translators: 1: Odoo template id, 2: WooCommerce product id */
								__( 'Template %1$d: imported → WooCommerce product #%2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
								$template_id,
								(string) $imported_id
							),
							'info'
						);
					}
				}
				$this->decrement_product_import_remaining();
			} else {
				$err_msg = isset( $result['message'] ) ? (string) $result['message'] : __( 'Middleware returned error', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				$api_queue->mark_failed( $row['id'], sanitize_text_field( $err_msg ) );
				if ( function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
					erp7sync_append_realtime_sync_log(
						sprintf(
							/* translators: 1: template id, 2: message */
							__( 'Template %1$d: middleware error — %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
							$template_id,
							$err_msg
						),
						'error'
					);
				}
				$this->decrement_product_import_remaining();
			}
		}

		$pending    = $api_queue->count_pending( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT );
		$processing = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, ERP7Sync_Api_Queue::STATUS_PROCESSING );
		$awaiting   = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, ERP7Sync_Api_Queue::STATUS_AWAITING_WEBHOOK );
		$received   = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, ERP7Sync_Api_Queue::STATUS_WEBHOOK_RECEIVED );
		if ( $reschedule && ( $pending > 0 || $processing > 0 || $awaiting > 0 || $received > 0 ) ) {
			$this->schedule_api_queue_all( 5 );
		}
		return ( $pending > 0 || $processing > 0 || $awaiting > 0 || $received > 0 );
	}


	/**
	 * Process API request queue for inventory sync (Odoo -> WooCommerce stock/price updates).
	 *
	 * Queue rows: type=inventory_sync, payload={template_id, update_stock, update_price, warehouses, quantity_type}
	 * Worker sends request to middleware; if middleware queues, we wait for webhook with final product data.
	 */
	public function process_api_queue_inventory_sync( $reschedule = true ) {
		// Nothing runs while the flow is switched off — not the timer, not the
		// queue. Rows already banked stay put; re-enabling resumes them.
		if ( function_exists( 'erp7sync_flow_enabled' )
			&& ! erp7sync_flow_enabled( ERP7Sync_Api_Queue::TYPE_INVENTORY_SYNC ) ) {
			return false;
		}

		if ( ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
			return false;
		}
		$api_queue  = new ERP7Sync_Api_Queue();
		// Raised: inventory rows are the cheapest in the system (stock/price meta
		// writes) and the highest-volume recurring flow.
		$batch_size = max( 1, min( 100, (int) apply_filters( 'erp7sync_inventory_sync_per_tick', 25 ) ) );

		// Back-pressure, as the product import worker has. Dispatching starts a
		// row's webhook timeout, but the service works its own queue at a fixed
		// concurrency: sending a 1,700-template run in ten seconds puts every row
		// on a 15-minute clock for work that will not be reached for an hour, so
		// they time out en masse on jobs the service then completes successfully.
		// Keep only a bounded number in flight and the run paces itself to
		// whatever throughput the service is actually achieving.
		// Rows whose callback never arrived must not hold their in-flight slots
		// forever. Product import and product export both time these out; this
		// flow did not, and the omission is what turns one undeliverable
		// callback into a stalled run.
		//
		// Seen on a 12,000-product catalogue: the service completed the Odoo
		// work and then could not deliver the result (the shop had two PHP
		// workers and answered a trivial request in 65s, so every callback hit
		// its 60s timeout). Each dead job held 25 of the 100 in-flight slots.
		// Once four had accumulated the dispatcher reserved nothing at all, and
		// the run sat at 74% with no error and no way forward.
		//
		// Timed out rows are marked failed, which frees the slot; the run
		// finishes and reports what did not land, instead of hanging.
		if ( method_exists( $api_queue, 'fail_stale_awaiting_webhook' ) ) {
			// Must exceed the longest the service may legitimately hold a job:
			// when Odoo rate limits, it defers that host for up to 5 minutes
			// before the first attempt, so a shorter window would fail work
			// that is still alive.
			$erp7sync_inv_stale = (int) apply_filters( 'erp7sync_inventory_sync_webhook_timeout_minutes', 15 );
			$erp7sync_inv_dead  = (int) $api_queue->fail_stale_awaiting_webhook( ERP7Sync_Api_Queue::TYPE_INVENTORY_SYNC, $erp7sync_inv_stale );
			if ( $erp7sync_inv_dead > 0 ) {
				$this->logger->warning(
					sprintf(
						erp7sync_log_text( 'Inventory sync: %d row(s) got no callback within %d minutes; marked failed so the run can continue.' ),
						$erp7sync_inv_dead,
						$erp7sync_inv_stale
					),
					'inventory-sync'
				);
				if ( function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
					erp7sync_append_realtime_sync_log(
						sprintf(
							/* translators: %d: number of timed-out rows */
							__( '%d product(s) timed out waiting for the middleware callback — marked failed.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
							$erp7sync_inv_dead
						),
						'warning',
						'inventory'
					);
				}
			}
		}

		$in_flight = (int) $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_INVENTORY_SYNC, ERP7Sync_Api_Queue::STATUS_AWAITING_WEBHOOK )
			+ (int) $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_INVENTORY_SYNC, ERP7Sync_Api_Queue::STATUS_WEBHOOK_RECEIVED );
		$max_in_flight = max( 1, (int) apply_filters( 'erp7sync_inventory_sync_max_in_flight', 100 ) );
		if ( $in_flight >= $max_in_flight ) {
			// Work remains, but it is the service's turn.
			return true;
		}
		$batch_size = min( $batch_size, $max_in_flight - $in_flight );

		$rows = $api_queue->reserve_next( ERP7Sync_Api_Queue::TYPE_INVENTORY_SYNC, $batch_size );
		if ( empty( $rows ) ) {
			return false;
		}

		if ( ! class_exists( 'ERP7Sync_API' ) ) {
			$this->logger->error( erp7sync_log_text( 'Inventory sync API queue: ERP7Sync_API not loaded' ), 'inventory-sync' );
			return false;
		}

		$api = new ERP7Sync_API();

		// Batched dispatch: one request covers many templates, and the service
		// answers all of them from a single Odoo read. Set the batch size to 1 to
		// fall back to the per-template path below, which is the rollback lever.
		$bulk_size = max( 1, min( 200, (int) apply_filters( 'erp7sync_inventory_sync_batch_size', 50 ) ) );
		$backend   = $api->get_backend();
		if ( $bulk_size > 1 && method_exists( $backend, 'import_inventory_bulk' ) ) {
			$dispatched = $this->dispatch_inventory_sync_batches( $rows, $backend, $api_queue, $bulk_size );
			if ( $dispatched ) {
				$pending = $api_queue->count_pending( ERP7Sync_Api_Queue::TYPE_INVENTORY_SYNC );
				if ( $reschedule && $pending > 0 ) {
					$this->schedule_api_queue_all( 5 );
				}
				return true;
			}
		}

		foreach ( $rows as $row ) {
			$template_id   = isset( $row['payload']['template_id'] ) ? absint( $row['payload']['template_id'] ) : 0;
			$update_stock  = isset( $row['payload']['update_stock'] ) ? (bool) $row['payload']['update_stock'] : true;
			$update_price  = isset( $row['payload']['update_price'] ) ? (bool) $row['payload']['update_price'] : true;
			$warehouses    = isset( $row['payload']['warehouses'] ) && is_array( $row['payload']['warehouses'] ) ? array_map( 'absint', $row['payload']['warehouses'] ) : array();
			$quantity_type = isset( $row['payload']['quantity_type'] ) ? sanitize_text_field( (string) $row['payload']['quantity_type'] ) : 'available';

			if ( ! $template_id ) {
				$api_queue->mark_failed( $row['id'], __( 'Invalid template_id in payload', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
				continue;
			}

			$this->logger->info( sprintf( erp7sync_log_text( 'Asking Odoo for the stock and price of product %d…' ), $template_id ), 'inventory-sync' );
			// Console + Logs tab. The console helper defaults to products-only, so
			// an inventory run must name its own type or every line is dropped.
			erp7sync_append_realtime_sync_log(
				/* translators: %d: Odoo product template id */
				sprintf( __( 'Template %d: requesting stock/price from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $template_id ),
				'info',
				'inventory'
			);
			erp7sync_log_item(
				'inventory-sync',
				/* translators: %d: Odoo product template id */
				sprintf( __( 'Inventory sync STARTED: Odoo template %d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $template_id ),
				'started'
			);
			$backend = $api->get_backend();
			$result = method_exists( $backend, 'import_inventory' ) ? $backend->import_inventory( $template_id, $warehouses, $quantity_type ) : $backend->import_product( $template_id, $warehouses, $quantity_type );

			if ( is_wp_error( $result ) ) {
				$api_queue->release_for_retry( $row['id'], (int) pow( 2, (int) $row['attempts'] + 1 ) );
				continue;
			}

			$job_id = $this->get_queued_job_id( $result );
			if ( $job_id ) {
				if ( ! $api_queue->mark_awaiting_webhook( $row['id'], $job_id ) ) {
					$api_queue->release_for_retry( $row['id'], (int) pow( 2, (int) $row['attempts'] + 1 ) );
				}
				continue;
			}

			if ( isset( $result['success'] ) && $result['success'] && ! empty( $result['data'] ) && is_array( $result['data'] ) ) {
				$applied = erp7sync_apply_inventory_sync_data( $template_id, $result['data'], $update_stock, $update_price );
				if ( is_wp_error( $applied ) ) {
					$api_queue->mark_failed( $row['id'], $applied->get_error_message() );
					erp7sync_append_realtime_sync_log(
						/* translators: 1: template id, 2: failure reason */
						sprintf( __( 'Template %1$d: failed — %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $template_id, $applied->get_error_message() ),
						'error',
						'inventory'
					);
					erp7sync_log_item(
						'inventory-sync',
						/* translators: 1: template id, 2: failure reason */
						sprintf( __( 'Inventory sync FAILED: Odoo template %1$d — %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $template_id, $applied->get_error_message() ),
						'failed'
					);
				} else {
					$api_queue->mark_completed( $row['id'] );
					erp7sync_append_realtime_sync_log(
						/* translators: %d: Odoo product template id */
						sprintf( __( 'Template %d: stock/price updated', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $template_id ),
						'info',
						'inventory'
					);
					erp7sync_log_item(
						'inventory-sync',
						/* translators: %d: Odoo product template id */
						sprintf( __( 'Inventory sync SUCCESS: Odoo template %d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $template_id ),
						'success'
					);
				}
				// Update realtime sync counters for inventory runs (so UI progress moves).
				$this->increment_realtime_processed_and_decrement_remaining();
			} else {
				$err_msg = isset( $result['message'] ) ? (string) $result['message'] : __( 'Middleware returned error', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				$api_queue->mark_failed( $row['id'], sanitize_text_field( $err_msg ) );
				erp7sync_append_realtime_sync_log(
					/* translators: 1: template id, 2: failure reason */
					sprintf( __( 'Template %1$d: failed — %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $template_id, $err_msg ),
					'error',
					'inventory'
				);
				erp7sync_log_item(
					'inventory-sync',
					/* translators: 1: template id, 2: failure reason */
					sprintf( __( 'Inventory sync FAILED: Odoo template %1$d — %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $template_id, $err_msg ),
					'failed'
				);
				// Finalized (failed) - still count as processed so UI doesn't stick at 0%.
				$this->increment_realtime_processed_and_decrement_remaining();
				$failed = (int) get_option( 'erp7sync_realtime_sync_failed', 0 );
				update_option( 'erp7sync_realtime_sync_failed', $failed + 1 );
			}
		}

		$pending = $api_queue->count_pending( ERP7Sync_Api_Queue::TYPE_INVENTORY_SYNC );
		if ( $reschedule && $pending > 0 ) {
			$this->schedule_api_queue_all( 5 );
		}
		return $pending > 0;
	}


	/**
	 * Import the products the connector pushed as changed in Odoo.
	 *
	 * Queue rows: type=product_realtime, payload={template_id}. A batch of rows
	 * is one search and one read of Odoo through the connector, not one per
	 * row; erp7sync_process_realtime_product_batch() does the work. Nothing is
	 * ever written to Odoo from here.
	 *
	 * @param bool $reschedule Schedule another dispatcher pass while work remains.
	 * @return bool Whether rows are still waiting.
	 */
	public function process_api_queue_product_realtime( $reschedule = true ) {
		// Switched off: rows already queued stay where they are, and resume if
		// the merchant turns it back on. The import path itself is what a store
		// with the add-on lapsed must not reach.
		if ( ! class_exists( 'ERP7Sync_Api_Queue' ) || ! function_exists( 'erp7sync_process_realtime_product_batch' )
			|| ( function_exists( 'erp7sync_flow_enabled' ) && ! erp7sync_flow_enabled( ERP7Sync_Api_Queue::TYPE_PRODUCT_REALTIME ) ) ) {
			return false;
		}

		$api_queue = new ERP7Sync_Api_Queue();
		// Ten by default: each is a product save of a second or more, and a
		// pass shares the dispatcher's run with every other flow. At most fifty,
		// the most the connector sends in one push and one batched read.
		$rows = $api_queue->reserve_next( ERP7Sync_Api_Queue::TYPE_PRODUCT_REALTIME, max( 1, min( 50, (int) apply_filters( 'erp7sync_realtime_products_per_tick', 10 ) ) ) );
		if ( empty( $rows ) ) {
			return false;
		}

		$by_template = array();
		foreach ( $rows as $row ) {
			$template_id = isset( $row['payload']['template_id'] ) ? absint( $row['payload']['template_id'] ) : 0;
			if ( ! $template_id ) {
				$api_queue->mark_failed( $row['id'], __( 'Invalid template_id in payload', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
				continue;
			}
			$by_template[ $template_id ][] = $row;
		}

		$outcomes = empty( $by_template ) ? array() : erp7sync_process_realtime_product_batch( array_keys( $by_template ) );

		if ( is_wp_error( $outcomes ) ) {
			// Odoo or the connector did not answer the read. A read is safe to
			// ask again, so the rows wait and retry; nothing was written.
			foreach ( $by_template as $template_rows ) {
				foreach ( $template_rows as $row ) {
					$api_queue->release_for_retry( (int) $row['id'], (int) pow( 2, (int) $row['attempts'] + 1 ) * 30, $outcomes->get_error_message() );
				}
			}
			$this->logger->warning(
				sprintf( erp7sync_log_text( 'Real-time products: Odoo could not be read (%s); %d product(s) will be tried again.' ), $outcomes->get_error_message(), count( $by_template ) ),
				'product-import'
			);
		} else {
			foreach ( $by_template as $template_id => $template_rows ) {
				$outcome = isset( $outcomes[ $template_id ] ) ? $outcomes[ $template_id ] : null;
				foreach ( $template_rows as $row ) {
					if ( 'deferred' === $outcome ) {
						// The run's deadline came before this product did.
						// Nothing failed, so no attempt is spent.
						$api_queue->release_for_retry( (int) $row['id'], 0, '', false );
					} elseif ( is_wp_error( $outcome ) ) {
						$api_queue->mark_failed( (int) $row['id'], sanitize_text_field( $outcome->get_error_message() ) );
					} else {
						$api_queue->mark_completed( (int) $row['id'] );
					}
				}
			}
		}

		$pending = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_PRODUCT_REALTIME, ERP7Sync_Api_Queue::STATUS_PENDING );
		if ( $reschedule && $pending > 0 ) {
			$this->schedule_api_queue_all( 5 );
		}
		return $pending > 0;
	}


	/**
	 * Process API request queue for customer export (WooCommerce -> Odoo).
	 *
	 * Queue rows: type=customer_export, payload={customer_id: <user id>}
	 * Worker sends customer to middleware; if middleware queues, we wait for webhook to update user meta.
	 */
	public function process_api_queue_customers( $reschedule = true ) {
		// Nothing runs while the flow is switched off — not the timer, not the
		// queue. Rows already banked stay put; re-enabling resumes them.
		if ( function_exists( 'erp7sync_flow_enabled' )
			&& ! erp7sync_flow_enabled( ERP7Sync_Api_Queue::TYPE_CUSTOMER_EXPORT ) ) {
			return false;
		}

		if ( ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
			return false;
		}
		$api_queue  = new ERP7Sync_Api_Queue();
		// Default unchanged; throughput now comes from more passes per run.
		$batch_size = max( 1, min( 50, (int) apply_filters( 'erp7sync_customer_export_per_tick', 10 ) ) );

		$rows = $api_queue->reserve_next( ERP7Sync_Api_Queue::TYPE_CUSTOMER_EXPORT, $batch_size );
		if ( empty( $rows ) ) {
			// By status, not count_pending() — backing-off rows must keep the
			// run alive, or the export reads as finished under a rate limit.
			$pending  = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_CUSTOMER_EXPORT, ERP7Sync_Api_Queue::STATUS_PENDING );
			$awaiting = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_CUSTOMER_EXPORT, ERP7Sync_Api_Queue::STATUS_AWAITING_WEBHOOK );
			if ( 0 === $pending && 0 === $awaiting && get_option( 'erp7sync_customer_export_running', false ) ) {
				$remaining = (int) get_option( 'erp7sync_customer_export_remaining', 0 );
				if ( 0 === $remaining ) {
					update_option( 'erp7sync_customer_export_running', false );
					update_option( 'erp7sync_customer_export_completed_at', current_time( 'mysql' ) );
					$erp7sync_ce_done   = (int) $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_CUSTOMER_EXPORT, ERP7Sync_Api_Queue::STATUS_COMPLETED );
					$erp7sync_ce_failed = (int) $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_CUSTOMER_EXPORT, ERP7Sync_Api_Queue::STATUS_FAILED );
					$erp7sync_ce_summary = function_exists( 'erp7sync_sync_summary_message' )
						? erp7sync_sync_summary_message( __( 'Customer export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $erp7sync_ce_done, $erp7sync_ce_failed )
						: '[Customer Export] API queue empty. Completed.';
					if ( $erp7sync_ce_failed > 0 ) {
						$this->logger->warning( $erp7sync_ce_summary, 'customer-export' );
					} elseif ( method_exists( $this->logger, 'success' ) ) {
						$this->logger->success( $erp7sync_ce_summary, 'customer-export' );
					} else {
						$this->logger->info( $erp7sync_ce_summary, 'customer-export' );
					}
				}
			}
			return false;
		}

		if ( ! class_exists( 'ERP7Sync_API_JSON2' ) ) {
			$this->logger->error( erp7sync_log_text( 'Customer export API queue: ERP7Sync_API_JSON2 not loaded' ), 'customer-export' );
			return false;
		}
		$middleware_api = new ERP7Sync_API_JSON2();

		foreach ( $rows as $row ) {
			$customer_id = isset( $row['payload']['customer_id'] ) ? absint( $row['payload']['customer_id'] ) : 0;
			if ( ! $customer_id ) {
				$api_queue->mark_failed( $row['id'], __( 'Invalid customer_id in payload', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
				$this->decrement_customer_export_remaining();
				continue;
			}

			// A customer whose role the store stopped exporting after this run
			// was queued is not part of the run: the row is removed and the
			// run's totals shrink with it, so it is counted neither as done nor
			// as failed.
			if ( function_exists( 'erp7sync_customer_role_allowed' ) && ! erp7sync_customer_role_allowed( $customer_id ) ) {
				$api_queue->delete_row( $row['id'] );
				foreach ( array( 'erp7sync_customer_export_count', 'erp7sync_customer_export_batch_total' ) as $erp7sync_total_key ) {
					$erp7sync_total = (int) get_option( $erp7sync_total_key, 0 );
					if ( $erp7sync_total > 0 ) {
						update_option( $erp7sync_total_key, $erp7sync_total - 1 );
					}
				}
				$this->decrement_customer_export_remaining();
				$this->logger->debug( sprintf( 'Customer export queue: customer %d left out, their role is not selected for export', $customer_id ), 'customer-export' );
				continue;
			}

			try {
				$customer = new WC_Customer( $customer_id );
			} catch ( Throwable $e ) {
				// Per-customer: one bad row fails itself and the loop carries on,
				// instead of an Error ending the run with this row still claimed.
				$this->logger->error( sprintf( erp7sync_log_text( 'Customer export API queue: customer %d - %s' ), $customer_id, $e->getMessage() ), 'customer-export' );
				$api_queue->mark_failed( $row['id'], $e->getMessage() );
				$this->decrement_customer_export_remaining();
				continue;
			}
			if ( ! $customer || ! is_a( $customer, 'WC_Customer' ) ) {
				$api_queue->mark_failed( $row['id'], __( 'Customer not found', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
				$this->decrement_customer_export_remaining();
				continue;
			}

			$this->logger->info( sprintf( erp7sync_log_text( 'Sending customer #%d to Odoo…' ), $customer_id ), 'customer-export' );
			$erp7sync_cu = get_userdata( (int) $customer_id );
			erp7sync_log_item(
				'customer-export',
				/* translators: %s: customer email or id */
				sprintf(
					__( 'Customer export STARTED: %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					( $erp7sync_cu && ! empty( $erp7sync_cu->user_email ) ) ? $erp7sync_cu->user_email : sprintf( '#%d', (int) $customer_id )
				),
				'started'
			);
			$result = $middleware_api->sync_customers( array( $customer ) );

			if ( is_wp_error( $result ) ) {
				$err_msg = $result->get_error_message();
				$this->logger->error( sprintf( erp7sync_log_text( 'Customer export API queue: customer %d - %s' ), $customer_id, $err_msg ), 'customer-export' );
				$api_queue->release_for_retry( $row['id'], (int) pow( 2, (int) $row['attempts'] + 1 ) );
				continue;
			}

			// Middleware queued the job: save job_id and wait for webhook.
			$job_id = $this->get_queued_job_id( $result );
			if ( $job_id ) {
				if ( $api_queue->mark_awaiting_webhook( $row['id'], $job_id ) ) {
					$this->logger->info( sprintf( erp7sync_log_text( 'Customer #%d sent to Odoo — waiting for Odoo to answer.' ), $customer_id ), 'customer-export' );
					$this->logger->debug( sprintf( 'Customer #%1$d: connector job %2$s', $customer_id, $job_id ), 'customer-export' );
				} else {
					$api_queue->release_for_retry( $row['id'], (int) pow( 2, (int) $row['attempts'] + 1 ) );
				}
				continue;
			}

			// Synchronous response: finalize now.
			if ( isset( $result['success'] ) && $result['success'] ) {
				$api_queue->mark_completed( $row['id'] );
				update_option( 'erp7sync_customer_export_last_sync', current_time( 'mysql' ) );
				update_user_meta( $customer_id, '_odoo_synced', 'yes' );
				update_user_meta( $customer_id, '_odoo_synced_date', current_time( 'mysql' ) );
				if ( ! empty( $result['data']['odoo_customer_id'] ) ) {
					update_user_meta( $customer_id, '_odoo_customer_id', absint( $result['data']['odoo_customer_id'] ) );
				}
				$this->logger->info( sprintf( erp7sync_log_text( 'Customer export queue: customer %d exported' ), $customer_id ), 'customer-export' );
			} else {
				$err_msg = isset( $result['message'] ) ? (string) $result['message'] : __( 'Middleware returned error', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				$this->logger->error( sprintf( erp7sync_log_text( 'Customer export API queue: customer %d - %s' ), $customer_id, $err_msg ), 'customer-export' );
				$api_queue->mark_failed( $row['id'], sanitize_text_field( $err_msg ) );
			}
			$this->decrement_customer_export_remaining();
		}

		$pending = $api_queue->count_pending( ERP7Sync_Api_Queue::TYPE_CUSTOMER_EXPORT );
		if ( $reschedule && $pending > 0 ) {
			$this->schedule_api_queue_all( 5 );
		}
		return $pending > 0;
	}


	public function decrement_customer_export_remaining() {
		$remaining = (int) get_option( 'erp7sync_customer_export_remaining', 0 );
		if ( $remaining > 0 ) {
			update_option( 'erp7sync_customer_export_remaining', max( 0, $remaining - 1 ) );
		}
	}


	public function decrement_product_import_remaining() {
		$remaining = (int) get_option( 'erp7sync_product_import_remaining', 0 );
		if ( $remaining > 0 ) {
			update_option( 'erp7sync_product_import_remaining', max( 0, $remaining - 1 ) );
		}
	}


	/**
	 * Update realtime sync counters when an item is finalized (completed/failed).
	 */
	public function increment_realtime_processed_and_decrement_remaining() {
		$processed  = (int) get_option( 'erp7sync_realtime_sync_processed', 0 );
		$remaining  = (int) get_option( 'erp7sync_realtime_sync_remaining', 0 );
		update_option( 'erp7sync_realtime_sync_processed', $processed + 1 );
		if ( $remaining > 0 ) {
			update_option( 'erp7sync_realtime_sync_remaining', max( 0, $remaining - 1 ) );
		}
	}


	/**
	 * Unified sync for products and inventory from Odoo.
	 * Handles both product import and inventory sync in a single cron job.
	 */
	public function sync_products() {
		if ( function_exists( 'erp7sync_can_use_feature' ) && ! erp7sync_can_use_feature( 'products' ) ) {
			return; // Plan inactive: skip instead of spamming the service with denied requests.
		}

		// Yield to any product-side run already in progress. Export, import and
		// inventory share the connector and the Odoo rate budget, and an import
		// landing mid-export can overwrite records the export has not finished
		// sending. A scheduled run loses nothing by waiting for the next tick.
		if ( function_exists( 'erp7sync_product_flow_busy' ) ) {
			$erp7sync_busy = erp7sync_product_flow_busy( '' );
			if ( '' !== $erp7sync_busy ) {
				// Deferred, not dropped. Skipping alone meant waiting for the next
				// scheduled slot: a two-hour import made an hourly stock run two
				// hours stale, and a flow that keeps overlapping could be skipped
				// indefinitely without anything saying so.
				$this->defer_run( 'erp7sync_sync_products', $erp7sync_busy );
				return;
			}
		}

		$pro_active = ( defined( 'ERP7SYNC_PRO_ACTIVE' ) && ERP7SYNC_PRO_ACTIVE )
			|| ( function_exists( 'erp7sync_is_pro_active' ) && erp7sync_is_pro_active() );
		if ( ! $pro_active ) {
			return;
		}

		$unified_settings = get_option( 'erp7sync_integration_settings', array() );
		$product_sync_enabled = ( $unified_settings['product_sync_enabled'] ?? 'yes' ) === 'yes';
		$product_import_enabled = ( $unified_settings['product_import_enabled'] ?? 'no' ) === 'yes';
		$inventory_master = ( $unified_settings['inventory_sync_enabled'] ?? 'yes' ) === 'yes';
		$stock_sync_on = ( $unified_settings['product_import_update_stocks'] ?? 'no' ) === 'yes';
		$price_sync_on = ( $unified_settings['product_import_update_price'] ?? 'no' ) === 'yes';

		// If nothing is enabled for this job, skip (product import gated by master; inventory gated by inventory master).
		$run_import = $product_sync_enabled && $product_import_enabled;
		$run_inventory = $inventory_master && ( $stock_sync_on || $price_sync_on );
		if ( ! $run_import && ! $run_inventory ) {
			return;
		}

		// Handle product import only when master and product import are both enabled.
		if ( $run_import ) {
			$this->sync_products_import();
		}

		// Inventory belongs to its own schedule.
		//
		// This job runs on the product import's interval — hourly by default — and
		// used to run the inventory sync too, whatever the Inventory tab's Sync
		// Frequency said: a store set to twice a day watched it run every hour.
		// When stock or price has a job of its own, leave the work to it; only
		// carry it here when nothing else is scheduled to do it.
		if ( $run_inventory ) {
			$erp7sync_own_schedule = wp_next_scheduled( 'erp7sync_sync_stock' ) || wp_next_scheduled( 'erp7sync_sync_price' );
			if ( $erp7sync_own_schedule ) {
				$this->logger->debug( 'Product job: inventory left to its own schedule', 'cron' );
			} else {
				$this->sync_inventory_and_price();
			}
		}
	}


	/**
	 * The Odoo search conditions a scheduled product import runs with.
	 *
	 * Shared with Real-Time Product Sync, which reads a pushed template back
	 * through the same search: a product the scheduled import would not take
	 * must not reach the shop by being saved in Odoo instead.
	 *
	 * Normalized in get_product_template_ids_for_import(), which adds nothing
	 * the caller already said.
	 *
	 * @return array Odoo domain terms.
	 */
	public static function scheduled_product_import_conditions() {
		$conditions = array(
			array( 'sale_ok', '=', 1 ),
			// Live products only, unless the store syncs archived ones too.
			// Passed here rather than left to the normaliser: a condition
			// supplied by the caller is never overridden, so hardcoding it
			// would make the setting do nothing.
			erp7sync_product_import_active_condition(),
		);
		// Same exclusion the manual import applies: a scheduled run that ignored
		// it would undo, every hour, exactly what the merchant excluded.
		$conditions = array_merge( $conditions, erp7sync_product_import_exclude_conditions() );
		// And the same for the ready field. This one matters most here: a
		// scheduled run is the one nobody is watching, so a product the
		// merchant is still finishing would appear on the shop overnight.
		return array_merge( $conditions, erp7sync_product_import_include_conditions() );
	}

	/**
	 * Sync products import from Odoo.
	 */
	public function sync_products_import() {
		// Check if process is already running.
		if ( get_option( 'erp7sync_product_import_running', false ) ) {
			$this->logger->info( erp7sync_log_text( 'Product import already running, skipping' ), 'cron' );
			return;
		}

		$this->logger->info( erp7sync_log_text( 'Starting scheduled product import from Odoo' ), 'cron' );

		// Get batch size from settings.
		$unified_settings = get_option( 'erp7sync_integration_settings', array() );
		$batch_size = absint( $unified_settings['product_import_batch_size'] ?? 25 );
		// Ensure batch size doesn't exceed 250.
		if ( $batch_size > 250 ) {
			$batch_size = 250;
		}
		// Ensure batch size is one of the allowed values.
		$allowed_batch_sizes = array( 50, 100, 150, 200, 250 );
		if ( ! in_array( $batch_size, $allowed_batch_sizes, true ) ) {
			$batch_size = 100; // Default.
		}

		// Get product template IDs to import from Odoo (NOT product.product/variants).
		// Use the proper method that fetches product.template IDs only.
		$api        = new ERP7Sync_API();
		$conditions = self::scheduled_product_import_conditions();

		$this->logger->info( erp7sync_log_text( 'Fetching product template IDs from Odoo (saleable and active templates only)' ), 'cron' );
		// Batch size is the Odoo read page, not a cap on what may be queued: the
		// catalogue arrives a page at a time so memory stays flat on a large one.
		$product_template_ids = $api->get_product_template_ids_for_import( $conditions, $batch_size );

		if ( is_wp_error( $product_template_ids ) ) {
			$this->logger->error( sprintf( erp7sync_log_text( 'Failed to fetch product templates from Odoo for import: %s' ), $product_template_ids->get_error_message() ), 'cron' );
			return;
		}

		if ( empty( $product_template_ids ) || ! is_array( $product_template_ids ) ) {
			$this->logger->info( erp7sync_log_text( 'No product templates found in Odoo to import' ), 'cron' );
			return;
		}

		$this->logger->info(
			sprintf( erp7sync_log_text( 'Found %d product template IDs from Odoo (before batch limit)' ), count( $product_template_ids ) ),
			'cron'
		);

		// Apply batch size limit to template IDs — and on the free plan, also
		// the remaining monthly product allowance (fail open when unknown).
		$erp7sync_quota_rem = function_exists( 'erp7sync_get_quota_remaining' ) ? erp7sync_get_quota_remaining( 'products' ) : null;
		if ( null !== $erp7sync_quota_rem ) {
			if ( 0 === $erp7sync_quota_rem ) {
				$this->logger->warning( erp7sync_log_text( 'Scheduled product import skipped: monthly free product sync limit reached.' ), 'cron' );
				return;
			}
			if ( $erp7sync_quota_rem < count( $product_template_ids ) ) {
				$this->logger->warning( sprintf( erp7sync_log_text( 'Scheduled product import capped at %d (free plan limit).' ), $erp7sync_quota_rem ), 'cron' );
			}
		}
		$erp7sync_found_total = count( $product_template_ids );

		// The whole catalogue goes in, exactly as the Import Products button does.
		//
		// It used to be sliced to the batch size, with a notice promising "the
		// next scheduled run continues with the rest". There was no cursor: the
		// next run read the same ordered ids from Odoo and sliced the same first
		// N, so on any catalogue larger than the batch size the remainder was
		// never imported at all — quietly, because the first N kept succeeding.
		//
		// Slicing here bought nothing anyway: the queue is what paces the work,
		// a few jobs per dispatcher tick. The batch size still governs how much
		// is read from Odoo per API call; it is not a cap on what may be queued.
		//
		// The free-plan quota cap below is a real limit and still applies.
		if ( null !== $erp7sync_quota_rem && $erp7sync_quota_rem < $erp7sync_found_total ) {
			$product_template_ids = array_slice( $product_template_ids, 0, $erp7sync_quota_rem );
		}

		$this->logger->info(
			sprintf( erp7sync_log_text( 'Read in pages of %1$d: %2$d product template ID(s) to queue' ), $batch_size, count( $product_template_ids ) ),
			'cron'
		);

		// Say so in the UI, not just the log. "0/100" against a 1,200-product
		// catalogue reads as a failure; without this the only way to learn that
		// the cap is a setting — and that the rest arrives on the next run — is
		// to read the code.
		//
		// Name the trigger explicitly. This function runs only from the hourly
		// schedule, never from the Import Products button, and the two behave
		// differently: the button queues the whole catalogue and ignores the
		// batch size entirely. Without saying which one is speaking, a run the
		// admin did not start looks like their click behaving unpredictably.
		if ( function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
			if ( $erp7sync_found_total > count( $product_template_ids ) ) {
				erp7sync_append_realtime_sync_log(
					sprintf(
						/* translators: 1: products queued now, 2: products found in Odoo */
						__( 'Scheduled import — queuing %1$d of %2$d products. The rest are beyond this month\'s free plan allowance and arrive after it resets, or on a paid plan.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						count( $product_template_ids ),
						$erp7sync_found_total
					),
					'info',
					'products'
				);
			} else {
				erp7sync_append_realtime_sync_log(
					sprintf(
						/* translators: %d: number of products */
						__( 'Scheduled import — queuing %d product(s) from Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						count( $product_template_ids )
					),
					'info',
					'products'
				);
			}
		}

		// Enqueue product templates into API queue (wp_odoo_api_queue) so middleware_job_id/webhook flow works.
		if ( ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
			$this->logger->error( erp7sync_log_text( 'Product import cron: ERP7Sync_Api_Queue not loaded' ), 'cron' );
			return;
		}
		$api_queue = new ERP7Sync_Api_Queue();
		if ( method_exists( $api_queue, 'delete_completed_and_failed_for_type' ) ) {
			$cleared = $api_queue->delete_completed_and_failed_for_type( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT );
			if ( $cleared ) {
				$this->logger->info( sprintf( erp7sync_log_text( 'Scheduled product import: removed %d completed/failed queue row(s) before new batch.' ), (int) $cleared ), 'cron' );
			}
		}
		$enqueued          = 0;
		$erp7sync_payloads = array();
		foreach ( $product_template_ids as $template_id ) {
			$template_id = absint( $template_id );
			if ( $template_id <= 0 ) {
				continue;
			}
			$erp7sync_payloads[] = array( 'template_id' => $template_id );
		}

		// One batched insert, as the Import Products button does — a row at a
		// time meant 10,000 separate INSERTs on a large catalogue. enqueue_many()
		// de-dupes against pending rows the same way enqueue() did; `skipped`
		// counts payloads an earlier run already queued, which still belong in
		// the total the progress bar shows.
		if ( ! empty( $erp7sync_payloads ) ) {
			$erp7sync_queued = $api_queue->enqueue_many( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT, $erp7sync_payloads );
			$enqueued        = (int) $erp7sync_queued['inserted'] + (int) $erp7sync_queued['skipped'];
		}

		if ( $enqueued > 0 ) {
			$this->logger->info( sprintf( erp7sync_log_text( 'Queued %d product template IDs for import into API queue' ), $enqueued ), 'cron' );

			// Update status (keeps existing UI/progress behavior).
			// A new run must not inherit the previous run's outcome, or the
			// widget would announce stale numbers the moment it starts.
			delete_option( 'erp7sync_product_import_successful' );
			delete_option( 'erp7sync_product_import_failed' );

			// Mark the run the way the Import Products button does.
			//
			// The progress screen counts queue rows created since
			// erp7sync_realtime_sync_started_at and takes its totals from the
			// realtime options. A scheduled run set none of them, so the screen
			// went on showing whatever the last manual run had left behind — its
			// log lines, its counts, its "sync in progress" — while this run
			// proceeded invisibly beside it. Starting the job from a cron manager
			// makes that plain, because there is no recent manual run for it to be
			// mistaken for.
			if ( function_exists( 'erp7sync_reset_realtime_run' ) ) {
				erp7sync_reset_realtime_run( 'products' );
			}
			update_option( 'erp7sync_realtime_sync_running', true );
			update_option( 'erp7sync_realtime_sync_count', $enqueued );
			update_option( 'erp7sync_realtime_sync_remaining', $enqueued );

			update_option( 'erp7sync_product_import_running', true );
			set_transient( 'erp7sync_import_in_progress', true, 3600 );
			update_option( 'erp7sync_product_import_count', $enqueued );
			update_option( 'erp7sync_product_import_remaining', $enqueued );

			// Kick unified dispatcher so processing starts quickly.
			if ( method_exists( $this, 'schedule_api_queue_all' ) ) {
				$this->schedule_api_queue_all( 5 );
			}
		}
	}


	/**
	 * Sync customers to Odoo.
	 */
	public function sync_customers() {
		if ( function_exists( 'erp7sync_can_use_feature' ) && ! erp7sync_can_use_feature( 'customers' ) ) {
			return; // Plan inactive: skip instead of spamming the service with denied requests.
		}
		$pro_active = ( defined( 'ERP7SYNC_PRO_ACTIVE' ) && ERP7SYNC_PRO_ACTIVE )
			|| ( function_exists( 'erp7sync_is_pro_active' ) && erp7sync_is_pro_active() );
		if ( ! $pro_active ) {
			return;
		}

		if ( ! erp7sync_can_use_feature( 'customers' ) ) {
			return;
		}

		// Customer Export to Odoo.
		if ( 'yes' !== erp7sync_get_setting( 'customer_export_enabled', 'no' ) ) {
			return;
		}

		// Check if process is already running.
		if ( get_option( 'erp7sync_customer_export_running', false ) ) {
			$this->logger->info( erp7sync_log_text( 'Customer export already running, skipping' ), 'cron' );
			return;
		}

		$this->logger->info( erp7sync_log_text( 'Starting scheduled customer export to Odoo' ), 'cron' );

		// Get selected roles from settings.
		$unified_settings = get_option( 'erp7sync_integration_settings', array() );
		$export_roles = $unified_settings['customer_export_roles'] ?? array();
		if ( ! is_array( $export_roles ) ) {
			$export_roles = array();
		}

		// If no roles selected, skip export.
		if ( empty( $export_roles ) ) {
			$this->logger->warning( erp7sync_log_text( 'Customer export: No user roles selected. Please select at least one user role in Customer Export settings.' ), 'cron' );
			return;
		}

		$this->logger->info( sprintf( erp7sync_log_text( 'Customer export: Exporting users with roles: %s' ), implode( ', ', $export_roles ) ), 'cron' );

		// Get users with selected roles who are not yet synced.
		$users = array();
		foreach ( $export_roles as $role ) {
			$role_users = get_users(
				array(
					'role' => sanitize_text_field( $role ),
					'number' => 500,
					// Both synced-marker families count as exported (see
					// ajax_export_customers) — re-export would duplicate.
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

		$customer_ids = array_map(
			function ( $user ) {
				return $user->ID;
			},
			$users
		);

		if ( empty( $customer_ids ) ) {
			$this->logger->info( erp7sync_log_text( 'No customers found to export to Odoo' ), 'cron' );
			return;
		}

		// Free plan: cap the batch at the remaining customer allowance.
		$erp7sync_cust_batch_total = count( $customer_ids );
		$erp7sync_cust_skipped     = 0;
		$erp7sync_cust_cap         = function_exists( 'erp7sync_get_quota_remaining' ) ? erp7sync_get_quota_remaining( 'customers' ) : null;
		if ( null !== $erp7sync_cust_cap && $erp7sync_cust_batch_total > $erp7sync_cust_cap ) {
			if ( 0 === $erp7sync_cust_cap ) {
				$this->logger->warning( sprintf( erp7sync_log_text( 'Scheduled customer export skipped: monthly free customer sync limit reached (%d customers waiting).' ), $erp7sync_cust_batch_total ), 'cron' );
				return;
			}
			$customer_ids          = array_slice( $customer_ids, 0, $erp7sync_cust_cap );
			$erp7sync_cust_skipped = $erp7sync_cust_batch_total - $erp7sync_cust_cap;
			$this->logger->warning( sprintf( erp7sync_log_text( 'Scheduled customer export capped at %1$d of %2$d (free plan limit; %3$d skipped).' ), count( $customer_ids ), $erp7sync_cust_batch_total, $erp7sync_cust_skipped ), 'cron' );
		}

		// Queue customers for background export.
		$processor = new ERP7Sync_Customer_Export();

		foreach ( $customer_ids as $customer_id ) {
			$processor->push_to_queue( $customer_id );
		}

		$processor->save()->dispatch();

		// Update status.
		erp7sync_sync_log_reset( 'customer_export' );
		update_option( 'erp7sync_customer_export_running', true );
		update_option( 'erp7sync_customer_export_count', count( $customer_ids ) );
		update_option( 'erp7sync_customer_export_remaining', count( $customer_ids ) );
		update_option( 'erp7sync_customer_export_batch_total', $erp7sync_cust_batch_total );
		update_option( 'erp7sync_customer_export_quota_skipped', $erp7sync_cust_skipped );

		$this->logger->info(
			sprintf( erp7sync_log_text( 'Queued %d customers for export to Odoo' ), count( $customer_ids ) ),
			'cron'
		);
	}


	/**
	 * Unified inventory and price sync from Odoo.
	 */
	public function sync_inventory_and_price() {
		$unified_settings = get_option( 'erp7sync_integration_settings', array() );
		$inventory_master = ( $unified_settings['inventory_sync_enabled'] ?? 'yes' ) === 'yes';
		if ( ! $inventory_master ) {
			return;
		}
		$inventory_sync_enabled = ( $unified_settings['product_import_update_stocks'] ?? 'no' ) === 'yes';
		$price_sync_enabled = ( $unified_settings['product_import_update_price'] ?? 'no' ) === 'yes';

		// Check if process is already running.
		if ( get_option( 'erp7sync_realtime_sync_running', false ) ) {
			$this->logger->warning( erp7sync_log_text( 'Inventory/Price sync skipped - real-time sync already running' ), 'cron' );
			return;
		}
		// The flag alone let an hourly run start on top of the last one's batches —
		// a 19,999-product catalogue ended up queued eight times. Batches still
		// queued mean the previous run is not finished.
		$erp7sync_batches_left = erp7sync_background_batches_pending( 'odoo_wc_realtime_sync' );
		if ( $erp7sync_batches_left > 0 ) {
			$this->logger->warning( sprintf( erp7sync_log_text( 'Inventory/Price sync skipped - the previous run still has %d batch(es) queued' ), $erp7sync_batches_left ), 'cron' );
			return;
		}

		$update_price_with_stock = ( $unified_settings['stock_sync_update_price'] ?? 'no' ) === 'yes';
		
		// Determine what to sync
		$sync_inventory = $inventory_sync_enabled;
		$sync_price = $price_sync_enabled || ( $inventory_sync_enabled && $update_price_with_stock );

		// If neither sync is enabled, skip
		if ( ! $sync_inventory && ! $sync_price ) {
			$this->logger->warning( erp7sync_log_text( 'Scheduled inventory/price sync skipped - both "Enable Stock Sync" and "Enable Price Sync" are disabled' ), 'cron' );
			return;
		}

		if ( $sync_inventory ) {
			$this->logger->info( erp7sync_log_text( 'Starting scheduled inventory sync from Odoo' ), 'cron' );
		}
		if ( $sync_price ) {
			$this->logger->info( erp7sync_log_text( 'Starting scheduled price sync from Odoo' ), 'cron' );
		}

		// Get filter settings
		$inventory_sync_categories = $unified_settings['inventory_sync_categories'] ?? array();
		$inventory_sync_category_ids = array_map( 'intval', $inventory_sync_categories );
		$warehouses = $unified_settings['inventory_sync_warehouses'] ?? array();
		$quantity_type = $unified_settings['inventory_sync_quantity_type'] ?? 'available';

		// Get all synced products: the live ones, plus the drafts the import is
		// holding until this run gives them a price. The "Import
		// Inventories/Prices" button asks the same helper, so the two cannot
		// drift apart again.
		$erp7sync_synced_ids = erp7sync_inventory_sync_product_ids();

		// Back to product objects: everything downstream calls $product->get_id().
		$products = array_values( array_filter( array_map( 'wc_get_product', $erp7sync_synced_ids ) ) );
		$product_ids = array();
		$filtered_count = 0;

		foreach ( $products as $product ) {
			$odoo_id = get_post_meta( $product->get_id(), '_odoo_product_id', true );
			if ( ! $odoo_id ) {
				continue;
			}

			// Filter by category if setting is configured
			if ( ! empty( $inventory_sync_category_ids ) ) {
				$odoo_category_id = get_post_meta( $product->get_id(), '_odoo_category_id', true );
				
				// If category ID not in meta, try to get from Odoo (optional - can skip if not found)
				if ( ! $odoo_category_id ) {
					// Skip products without category if filtering is enabled
					$filtered_count++;
					continue;
				}
				
				// Check if product category is in selected categories
				if ( ! in_array( (int) $odoo_category_id, $inventory_sync_category_ids, true ) ) {
					$filtered_count++;
					continue; // Skip products not in selected categories
				}
			}

			$product_ids[] = $odoo_id;
		}

		if ( ! empty( $inventory_sync_category_ids ) && $filtered_count > 0 ) {
			$this->logger->info( 
				sprintf( erp7sync_log_text( 'Category filter applied: %d products filtered out, %d products will be synced' ), 
					$filtered_count, 
					count( $product_ids ) 
				), 
				'cron' 
			);
		}

		if ( empty( $product_ids ) ) {
			$this->logger->info( sprintf( erp7sync_log_text( 'No synced products found for stock sync%s' ), ( ! empty( $inventory_sync_categories ) ? ' (after category filtering)' : '' ) ), 'cron' );
			return;
		}

		// Queue for background processing.
		if ( ! class_exists( 'ERP7Sync_Realtime_Sync' ) ) {
			require_once ERP7SYNC_PLUGIN_DIR . 'includes/background-process/class-odoo-wc-realtime-sync.php';
		}

		$processor = new ERP7Sync_Realtime_Sync();

		foreach ( $product_ids as $odoo_id ) {
			$sync_type = 'inventory';
			if ( $sync_price && ! $sync_inventory ) {
				$sync_type = 'price';
			}
			$processor->push_to_queue( array( 
				'type' => $sync_type, 
				'id' => $odoo_id, 
				'update_stock' => $sync_inventory, // Pass stock sync enabled flag
				'update_price' => $sync_price,
				'warehouses' => $warehouses,
				'quantity_type' => $quantity_type,
			) );
		}

		// Group prices ride along with the price sync: one request per 200
		// products, queued behind the products themselves.
		if ( $sync_price && function_exists( 'erp7sync_group_prices_enabled' ) && erp7sync_group_prices_enabled() ) {
			foreach ( array_chunk( array_values( array_unique( array_map( 'absint', $product_ids ) ) ), 200 ) as $erp7sync_group_ids ) {
				$processor->push_to_queue(
					array(
						'type' => 'group_prices',
						'id'   => 0,
						'ids'  => $erp7sync_group_ids,
					)
				);
			}
		}

		// Mark the run as started BEFORE starting its worker, as the scheduled
		// product import does. These lines came after dispatch(), and a worker
		// with little to do could finish first: its complete() cleared the flag
		// and logged "Completed: 0 items processed successfully out of 0 total",
		// and then these lines set the flag again with no work left to clear it.
		// The run then read as running until the watchdog closed it about five
		// minutes later, and meanwhile the Import Inventories/Prices button
		// refused to start and other scheduled syncs skipped themselves.
		update_option( 'erp7sync_realtime_sync_running', true );
		update_option( 'erp7sync_realtime_sync_type', 'inventory' );
		update_option( 'erp7sync_realtime_sync_count', count( $product_ids ) );
		update_option( 'erp7sync_realtime_sync_remaining', count( $product_ids ) );
		update_option( 'erp7sync_realtime_sync_logs', array() );

		// A fresh run: the realtime_* options are shared with every earlier run.
		// `processed` in particular was never reset here, so it kept counting from
		// the last run and every console line read "[19999/19999]" from the first
		// product on.
		if ( function_exists( 'erp7sync_reset_realtime_run' ) ) {
			erp7sync_reset_realtime_run( 'inventory' );
		}
		delete_transient( 'erp7sync_realtime_sync_cancelled' );

		$processor->save()->dispatch();

		$sync_types = array();
		if ( $sync_inventory ) {
			$sync_types[] = 'inventory';
		}
		if ( $sync_price ) {
			$sync_types[] = 'price';
		}
		
		$this->logger->info(
			sprintf( erp7sync_log_text( 'Queued %d products for %s sync' ), count( $product_ids ), implode( ' and ', $sync_types ) ),
			'cron'
		);
	}


	/**
	 * Sync stock from Odoo (backward compatibility - calls unified sync).
	 */
	public function sync_stock() {
		// Yield to any product-side run already in progress. Export, import and
		// inventory share the connector and the Odoo rate budget, and an import
		// landing mid-export can overwrite records the export has not finished
		// sending. A scheduled run loses nothing by waiting for the next tick.
		if ( function_exists( 'erp7sync_product_flow_busy' ) ) {
			$erp7sync_busy = erp7sync_product_flow_busy( ERP7Sync_Api_Queue::TYPE_INVENTORY_SYNC );
			if ( '' !== $erp7sync_busy ) {
				$this->defer_run( 'erp7sync_sync_stock', $erp7sync_busy );
				return;
			}
		}

		// Each of the three refusals below says which one it was.
		//
		// They used to return in silence, and everything PAST them logs — both
		// "skipped" branches and the deferral above. So a store in one of these
		// cases saw the WP-Cron event firing hourly, a passing health check, and
		// not one line in the sync log. Reported by a store that proved the cron
		// was running, the licence active and the warehouse saved before anyone
		// thought to check the second switch. A scheduled job that declines to
		// run and will not say why costs more support time than the fault does.
		//
		// The logger suppresses a message it wrote recently, so an hourly store
		// gets one line per reason, not one per tick.
		if ( function_exists( 'erp7sync_can_use_feature' ) && ! erp7sync_can_use_feature( 'inventory' ) ) {
			// Plan inactive: skip instead of spamming the service with denied requests.
			$this->logger->warning(
				erp7sync_log_text( 'Scheduled stock sync skipped: the current plan does not include inventory sync.' ),
				'cron'
			);
			return;
		}
		$pro_active = ( defined( 'ERP7SYNC_PRO_ACTIVE' ) && ERP7SYNC_PRO_ACTIVE )
			|| ( function_exists( 'erp7sync_is_pro_active' ) && erp7sync_is_pro_active() );
		if ( ! $pro_active ) {
			$this->logger->warning(
				erp7sync_log_text( 'Scheduled stock sync skipped: the Pro add-on is not active on this site.' ),
				'cron'
			);
			return;
		}

		$unified_settings = get_option( 'erp7sync_integration_settings', array() );
		$inventory_master = ( $unified_settings['inventory_sync_enabled'] ?? 'yes' ) === 'yes';
		$stock_sync_on = ( $unified_settings['product_import_update_stocks'] ?? 'no' ) === 'yes';
		if ( ! $inventory_master ) {
			$this->logger->warning(
				erp7sync_log_text( 'Scheduled stock sync skipped: "Enable Inventory Sync" is off on Products -> Inventory.' ),
				'cron'
			);
			return;
		}
		if ( ! $stock_sync_on ) {
			// Named separately from the master switch on purpose. These are two
			// controls one line apart on the same screen, and a merchant who has
			// turned the master on reads "inventory sync is enabled" and stops
			// looking. Saying which one is off is the whole value of the line.
			$this->logger->warning(
				erp7sync_log_text( 'Scheduled stock sync skipped: "Enable Stock Sync" is off on Products -> Inventory. "Enable Inventory Sync" alone is not enough.' ),
				'cron'
			);
			return;
		}
		$this->sync_inventory_and_price();
	}


	/**
	 * Sync price from Odoo (backward compatibility - calls unified sync).
	 */
	public function sync_price() {
		// Same reasoning as sync_stock() above: a refusal names itself.
		if ( function_exists( 'erp7sync_can_use_feature' ) && ! erp7sync_can_use_feature( 'inventory' ) ) {
			// Plan inactive: skip instead of spamming the service with denied requests.
			$this->logger->warning(
				erp7sync_log_text( 'Scheduled price sync skipped: the current plan does not include inventory sync.' ),
				'cron'
			);
			return;
		}
		$pro_active = ( defined( 'ERP7SYNC_PRO_ACTIVE' ) && ERP7SYNC_PRO_ACTIVE )
			|| ( function_exists( 'erp7sync_is_pro_active' ) && erp7sync_is_pro_active() );
		if ( ! $pro_active ) {
			$this->logger->warning(
				erp7sync_log_text( 'Scheduled price sync skipped: the Pro add-on is not active on this site.' ),
				'cron'
			);
			return;
		}

		$unified_settings = get_option( 'erp7sync_integration_settings', array() );
		$inventory_master = ( $unified_settings['inventory_sync_enabled'] ?? 'yes' ) === 'yes';
		$price_sync_on = ( $unified_settings['product_import_update_price'] ?? 'no' ) === 'yes';
		if ( ! $inventory_master ) {
			$this->logger->warning(
				erp7sync_log_text( 'Scheduled price sync skipped: "Enable Inventory Sync" is off on Products -> Inventory.' ),
				'cron'
			);
			return;
		}
		if ( ! $price_sync_on ) {
			$this->logger->warning(
				erp7sync_log_text( 'Scheduled price sync skipped: "Enable Price Sync" is off on Products -> Inventory.' ),
				'cron'
			);
			return;
		}
		$this->sync_inventory_and_price();
	}



	/**
	 * Import customers from Odoo into WooCommerce.
	 *
	 * The Import tab has carried an "Import Customers" checkbox and a frequency
	 * dropdown since before this method existed — with nothing behind them. A
	 * store could tick the box, save, and wait forever. This is the flow those
	 * settings always described.
	 *
	 * Rows carry { partner_id }. One WordPress user per Odoo partner, matched on
	 * email: an existing user is updated, never duplicated, and a partner with no
	 * email is skipped rather than guessed at.
	 *
	 * @param bool $reschedule Whether to schedule another pass when work remains.
	 * @return bool True when work remains.
	 */
	public function process_api_queue_customer_import( $reschedule = true ) {
		// Nothing runs while the flow is switched off — not the timer, not the
		// queue. Rows already banked stay put; re-enabling resumes them.
		if ( function_exists( 'erp7sync_flow_enabled' )
			&& ! erp7sync_flow_enabled( ERP7Sync_Api_Queue::TYPE_CUSTOMER_IMPORT ) ) {
			return false;
		}

		if ( ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
			return false;
		}

		$api_queue  = new ERP7Sync_Api_Queue();
		$batch_size = max( 1, min( 50, (int) apply_filters( 'erp7sync_customer_import_per_tick', 10 ) ) );
		$rows       = $api_queue->reserve_next( ERP7Sync_Api_Queue::TYPE_CUSTOMER_IMPORT, $batch_size );

		if ( empty( $rows ) ) {
			$pending = $api_queue->count_pending( ERP7Sync_Api_Queue::TYPE_CUSTOMER_IMPORT );
			if ( 0 === $pending && get_option( 'erp7sync_customer_import_running', false ) ) {
				update_option( 'erp7sync_customer_import_running', false );
				update_option( 'erp7sync_customer_import_completed_at', current_time( 'mysql' ) );
				$done   = (int) $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_CUSTOMER_IMPORT, ERP7Sync_Api_Queue::STATUS_COMPLETED );
				$failed = (int) $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_CUSTOMER_IMPORT, ERP7Sync_Api_Queue::STATUS_FAILED );
				$summary = function_exists( 'erp7sync_sync_summary_message' )
					? erp7sync_sync_summary_message( __( 'Customer import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $done, $failed )
					: sprintf( 'Customer import finished: %d imported, %d failed', $done, $failed );
				if ( $failed > 0 ) {
					$this->logger->warning( $summary, 'customer-import' );
				} elseif ( method_exists( $this->logger, 'success' ) ) {
					$this->logger->success( $summary, 'customer-import' );
				}
			}
			return false;
		}

		$api = erp7sync_make_api_json2();

		// Read the whole tick's contacts in one call, and their address
		// children in one more.
		//
		// Odoo's read takes a list of ids and always did; this reserved ten rows
		// and then asked for them one at a time, so a thousand customers cost
		// two thousand calls — around eight minutes at the four a second Odoo
		// Online settles at. Two calls per tick instead of twenty makes the same
		// import a minute's work.
		$erp7sync_want_addresses = 'no' !== erp7sync_get_setting( 'customer_import_addresses', 'yes' );
		$erp7sync_wanted         = array();
		foreach ( $rows as $row ) {
			$erp7sync_pid = isset( $row['payload']['partner_id'] ) ? absint( $row['payload']['partner_id'] ) : 0;
			if ( $erp7sync_pid ) {
				$erp7sync_wanted[] = $erp7sync_pid;
			}
		}

		$erp7sync_partners = array();
		if ( $erp7sync_wanted ) {
			$erp7sync_read = $api->call_method(
				'res.partner',
				'read',
				array(
					array_values( array_unique( $erp7sync_wanted ) ),
					// child_ids carries Odoo's separate delivery/invoice addresses,
					// which is where a shipping address lives when it differs from
					// the contact's own.
					// is_company, not company_type: Odoo 20 removed company_type, and
					// is_company carries the same answer on every version.
					// parent_id and type say which company a person is filed under,
					// which becomes their WooCommerce company.
					array( 'id', 'name', 'email', 'phone', 'street', 'street2', 'city', 'zip', 'state_id', 'country_id', 'vat', 'is_company', 'child_ids', 'parent_id', 'type' ),
				)
			);
			if ( ! is_wp_error( $erp7sync_read ) && is_array( $erp7sync_read ) ) {
				foreach ( $erp7sync_read as $erp7sync_rec ) {
					if ( ! empty( $erp7sync_rec['id'] ) ) {
						$erp7sync_partners[ (int) $erp7sync_rec['id'] ] = $erp7sync_rec;
					}
				}
			}
		}

		// Every child of every contact in this tick, indexed by parent. One call
		// whatever the batch size, rather than one per contact.
		$erp7sync_children = array();
		if ( $erp7sync_want_addresses && $erp7sync_partners ) {
			$erp7sync_child_ids = array();
			foreach ( $erp7sync_partners as $erp7sync_rec ) {
				foreach ( (array) ( $erp7sync_rec['child_ids'] ?? array() ) as $erp7sync_cid ) {
					$erp7sync_child_ids[] = absint( $erp7sync_cid );
				}
			}
			$erp7sync_child_ids = array_values( array_filter( array_unique( $erp7sync_child_ids ) ) );
			if ( $erp7sync_child_ids ) {
				$erp7sync_child_read = $api->call_method(
					'res.partner',
					'read',
					array(
						$erp7sync_child_ids,
						array( 'id', 'name', 'type', 'street', 'street2', 'city', 'zip', 'state_id', 'country_id', 'phone', 'parent_id' ),
					)
				);
				if ( ! is_wp_error( $erp7sync_child_read ) && is_array( $erp7sync_child_read ) ) {
					foreach ( $erp7sync_child_read as $erp7sync_child ) {
						$erp7sync_parent = isset( $erp7sync_child['parent_id'] ) && is_array( $erp7sync_child['parent_id'] )
							? (int) $erp7sync_child['parent_id'][0]
							: 0;
						if ( $erp7sync_parent ) {
							$erp7sync_children[ $erp7sync_parent ][] = $erp7sync_child;
						}
					}
				}
			}
		}

		foreach ( $rows as $row ) {
			$row_id     = (int) $row['id'];
			$partner_id = isset( $row['payload']['partner_id'] ) ? absint( $row['payload']['partner_id'] ) : 0;

			if ( ! $partner_id ) {
				$api_queue->mark_failed( $row_id, __( 'Invalid partner_id in payload', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
				continue;
			}

			// A contact missing from the batch read was deleted in Odoo between
			// being queued and being read, which is a per-row failure and not a
			// reason to abandon the other nine.
			$partner = isset( $erp7sync_partners[ $partner_id ] )
				? array( $erp7sync_partners[ $partner_id ] )
				: new WP_Error( 'not_found', __( 'Partner not found in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );

			if ( is_wp_error( $partner ) || empty( $partner[0] ) ) {
				$erp7sync_reason = is_wp_error( $partner ) ? $partner->get_error_message() : __( 'Partner not found in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				$api_queue->mark_failed( $row_id, $erp7sync_reason );
				if ( function_exists( 'erp7sync_sync_log_append' ) ) {
					/* translators: 1: Odoo partner id, 2: reason */
					erp7sync_sync_log_append( 'customer_import', sprintf( __( 'Partner %1$d failed: %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $partner_id, $erp7sync_reason ), 'error' );
				}
				if ( function_exists( 'erp7sync_log_item' ) ) {
					erp7sync_log_item(
						'customer-import',
						/* translators: 1: Odoo partner id, 2: reason */
						sprintf( __( 'Customer import FAILED: Odoo partner %1$d — %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $partner_id, $erp7sync_reason ),
						'failed'
					);
				}
				continue;
			}

			// The delivery and invoice contacts, from the one read done for the
			// whole tick above. Empty when the store is not importing addresses,
			// in which case they were never fetched.
			$children = isset( $erp7sync_children[ $partner_id ] ) ? $erp7sync_children[ $partner_id ] : array();

			$result = erp7sync_apply_customer_import_data( $partner_id, $partner[0], $children );

			if ( is_wp_error( $result ) ) {
				$api_queue->mark_failed( $row_id, $result->get_error_message() );
				if ( function_exists( 'erp7sync_sync_log_append' ) ) {
					/* translators: 1: Odoo partner id, 2: reason */
					erp7sync_sync_log_append( 'customer_import', sprintf( __( 'Partner %1$d skipped: %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $partner_id, $result->get_error_message() ), 'warning' );
				}
				if ( function_exists( 'erp7sync_log_item' ) ) {
					erp7sync_log_item(
						'customer-import',
						/* translators: 1: Odoo partner id, 2: reason */
						sprintf( __( 'Customer import FAILED: Odoo partner %1$d — %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $partner_id, $result->get_error_message() ),
						'failed'
					);
				}
				continue;
			}

			$api_queue->mark_completed( $row_id );
			$erp7sync_who = $partner[0]['name'] ?? ( '#' . $partner_id );
			if ( function_exists( 'erp7sync_log_item' ) ) {
				erp7sync_log_item(
					'customer-import',
					/* translators: 1: customer name, 2: WordPress user id */
					sprintf( __( 'Customer imported from Odoo: %1$s (WordPress user #%2$d)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $erp7sync_who, (int) $result ),
					'success'
				);
			}
			// The live console on the Customers tab, so a run shows names as it
			// goes rather than a bar with no detail behind it.
			if ( function_exists( 'erp7sync_sync_log_append' ) ) {
				/* translators: %s: customer name */
				erp7sync_sync_log_append( 'customer_import', sprintf( __( 'Imported %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $erp7sync_who ), 'success' );
			}
		}

		$pending = $api_queue->count_pending( ERP7Sync_Api_Queue::TYPE_CUSTOMER_IMPORT );
		if ( $reschedule && $pending > 0 ) {
			$this->schedule_api_queue_all( 5 );
		}
		return $pending > 0;
	}

	/**
	 * Queue every Odoo customer for import. Runs on the scheduled hook.
	 *
	 * @return void
	 */
	public function import_customers() {
		if ( function_exists( 'erp7sync_flow_enabled' )
			&& ! erp7sync_flow_enabled( ERP7Sync_Api_Queue::TYPE_CUSTOMER_IMPORT ) ) {
			return;
		}
		if ( get_option( 'erp7sync_customer_import_running', false ) ) {
			$this->logger->info( erp7sync_log_text( 'Customer import already running, skipping' ), 'cron' );
			return;
		}

		$api = erp7sync_make_api_json2();

		// A run queues EVERY Odoo customer it can see, not a first instalment.
		//
		// Queueing is cheap — one search per page and a row each — so capping it
		// only ever meant a merchant pressing the button again. The expensive
		// part, reading each contact and building the WooCommerce customer, is
		// already spread across ticks by the queue worker.
		//
		// The walk is still by id, past a cursor, because that is what makes it
		// resumable: on a database large enough to exhaust the time budget
		// below, the next run carries on instead of starting again.
		$erp7sync_page    = max( 1, (int) apply_filters( 'erp7sync_customer_import_limit', 500 ) );
		$erp7sync_ceiling = max( $erp7sync_page, (int) apply_filters( 'erp7sync_customer_import_max', 50000 ) );
		// Leaves room under a 30s PHP limit for the queueing itself and the
		// response. Hit only by very large catalogues, which then continue on
		// the next run rather than timing out halfway and losing their place.
		$erp7sync_budget  = max( 5, (int) apply_filters( 'erp7sync_customer_import_seconds', 20 ) );
		$erp7sync_started = microtime( true );
		$erp7sync_cursor  = (int) get_option( 'erp7sync_customer_import_cursor', 0 );

		$api_queue        = new ERP7Sync_Api_Queue();
		$queued           = 0;
		$erp7sync_read    = 0;
		$erp7sync_highest = $erp7sync_cursor;
		$erp7sync_more    = false;
		$erp7sync_failed_read = false;

		while ( true ) {
			// Contacts a customer would recognise: partners flagged as customers.
			// company_type is left open so both individuals and companies come over.
			$erp7sync_domain = array(
				array( 'customer_rank', '>', 0 ),
				array( 'email', '!=', false ),
			);
			if ( $erp7sync_highest > 0 ) {
				$erp7sync_domain[] = array( 'id', '>', $erp7sync_highest );
			}

			$partners = $api->search_read( 'res.partner', $erp7sync_domain, array( 'id' ), $erp7sync_page, 0, 'id asc' );

			if ( is_wp_error( $partners ) ) {
				// Everything queued so far stands, and the cursor has moved with
				// it, so a failure part-way is a pause rather than a loss.
				$this->logger->error( sprintf( erp7sync_log_text( 'Customer import: could not read partners from Odoo — %s' ), $partners->get_error_message() ), 'customer-import' );
				$erp7sync_failed_read = true;
				$erp7sync_more        = true;
				break;
			}
			if ( empty( $partners ) ) {
				break;
			}

			foreach ( $partners as $p ) {
				$erp7sync_pid = absint( $p['id'] );
				if ( $api_queue->enqueue( ERP7Sync_Api_Queue::TYPE_CUSTOMER_IMPORT, array( 'partner_id' => $erp7sync_pid ) ) ) {
					$queued++;
				}
				// Moved for every partner read, queued or not: one that could not
				// be queued is not a reason to read it again on the next run and
				// stall there forever.
				$erp7sync_highest = max( $erp7sync_highest, $erp7sync_pid );
				$erp7sync_read++;
			}
			update_option( 'erp7sync_customer_import_cursor', $erp7sync_highest, false );

			// A short page means Odoo has nothing else past the cursor.
			if ( count( $partners ) < $erp7sync_page ) {
				break;
			}
			if ( $erp7sync_read >= $erp7sync_ceiling ) {
				$erp7sync_more = true;
				$this->logger->info( sprintf( erp7sync_log_text( 'Customer import: stopped at %d contacts this run; more remain.' ), $erp7sync_read ), 'customer-import' );
				break;
			}
			if ( ( microtime( true ) - $erp7sync_started ) > $erp7sync_budget ) {
				$erp7sync_more = true;
				$this->logger->info( sprintf( erp7sync_log_text( 'Customer import: queued %d contacts before running out of time this run; more remain.' ), $erp7sync_read ), 'customer-import' );
				break;
			}
		}

		update_option( 'erp7sync_customer_import_more', $erp7sync_more ? 1 : 0, false );

		if ( 0 === $queued ) {
			if ( ! $erp7sync_failed_read ) {
				// Nothing past the cursor. Said plainly, because "no customers to
				// import" on a database full of them reads as a broken connection.
				$this->logger->info(
					$erp7sync_cursor > 0
						? sprintf( 'Customer import: every Odoo customer up to partner %d has been imported; nothing new.', $erp7sync_cursor )
						: 'Customer import: Odoo returned no customers to import',
					'customer-import'
				);
			}
			return;
		}

		update_option( 'erp7sync_customer_import_running', true );
		update_option( 'erp7sync_customer_import_count', $queued, false );
		update_option( 'erp7sync_customer_import_remaining', $queued );
		// Scopes the progress counts to THIS run. Without it an earlier run's
		// completed and failed rows join the totals, which is how a 3,942-order
		// export once opened at 3,996 — see erp7sync_get_active_syncs().
		update_option( 'erp7sync_customer_import_started_at', current_time( 'mysql' ), false );
		// Shown on the Customers tab as "Last run N ago". Recorded here so the
		// scheduled run counts, not only the button — otherwise a site whose
		// cron works perfectly would read as never having run.
		update_option( 'erp7sync_customer_import_last_run', time(), false );

		if ( function_exists( 'erp7sync_sync_log_reset' ) ) {
			erp7sync_sync_log_reset( 'customer_import' );
		}
		// Open the watch window before the first append. The channel is gated —
		// it only accepts writes while an admin tab is reading it — and a short
		// run finishes before the first poll, so every line of it was dropped
		// and the console sat empty on exactly the runs that end quickest.
		if ( function_exists( 'erp7sync_sync_log_touch_watch' ) ) {
			erp7sync_sync_log_touch_watch( 'customer_import' );
		}
		if ( function_exists( 'erp7sync_sync_log_append' ) ) {
			erp7sync_sync_log_append(
				'customer_import',
				/* translators: %d: number of Odoo contacts queued */
				sprintf( _n( '%d contact queued from Odoo.', '%d contacts queued from Odoo.', $queued, 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $queued ),
				'info'
			);
		}
		$this->logger->info( sprintf( erp7sync_log_text( 'Customer import: queued %d customer(s) from Odoo' ), $queued ), 'customer-import' );
	}

}
