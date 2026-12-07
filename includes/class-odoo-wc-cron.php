<?php
/**
 * Cron Handler Class
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cron Handler Class
 *
 * Handles scheduled synchronization tasks.
 */
class ERP7Sync_Cron {

	/**
	 * Option holding the drain lock (expiry timestamp). Autoloaded 'no'.
	 */
	const API_QUEUE_LOCK_OPTION = 'erp7sync_api_queue_lock';

	/**
	 * Deadline of the drain pass currently running, as a microtime float.
	 *
	 * Published so nested per-flow budgets can clamp themselves to the run
	 * rather than each opening their own. 0.0 when no run is in progress.
	 *
	 * @var float
	 */
	public static $run_deadline = 0.0;

	/**
	 * Logger instance.
	 *
	 * @var ERP7Sync_Logger
	 */
	private $logger;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->logger = new ERP7Sync_Logger();

		add_action( 'erp7sync_sync_orders', array( $this, 'sync_orders' ) );
		add_action( 'erp7sync_import_orders', array( $this, 'sync_orders_import' ) );
		// Credit notes raised in Odoo, brought back as WooCommerce refunds.
		add_action( 'erp7sync_import_refunds', array( $this, 'sync_refunds_import' ) );

		// Queue worker cron
		add_action( 'erp7sync_process_queue', array( $this, 'process_queue' ) );

		// API request queue (order export, etc.)
		add_action( 'erp7sync_process_api_queue', array( $this, 'process_api_queue' ) );
		// API request queue (order import)
		add_action( 'erp7sync_process_api_queue_order_import', array( $this, 'process_api_queue_order_import' ) );
		// Unified API queue dispatcher (preferred single entry point).
		add_action( 'erp7sync_process_api_queue_all', array( $this, 'process_api_queue_all' ) );
		// On-demand boost. A separate hook name so it can be scheduled even
		// while the recurring dispatcher above is registered.
		add_action( 'erp7sync_process_api_queue_boost', array( $this, 'process_api_queue_all' ) );

		// Queue cleanup cron
		add_action( 'erp7sync_cleanup_queue', array( $this, 'cleanup_old_queue_records' ) );
		// API queue cleanup cron (wp_odoo_api_queue)
		add_action( 'erp7sync_cleanup_api_queue', array( $this, 'cleanup_old_api_queue_records' ) );
		// Log pruning cron (odoo_logs grows unbounded otherwise)
		add_action( 'erp7sync_cleanup_logs', array( $this, 'cleanup_old_logs' ) );

		// Add custom cron intervals.
		add_filter( 'cron_schedules', array( $this, 'add_cron_intervals' ) );

		// After WooCommerce + Action Scheduler init, register dispatcher via AS if wp_loaded was too early.
		add_action( 'woocommerce_init', array( $this, 'schedule_api_queue_dispatcher_if_missing' ), 20 );

		// When WP-Cron / Action Scheduler runners do not fire (common on localhost), drain queue on normal page loads.
		add_action( 'shutdown', array( $this, 'maybe_run_api_queue_on_shutdown' ), 999 );
	}

	/**
	 * Process queue jobs
	 *
	 * @return void
	 */
	public function process_queue() {
		if ( ! class_exists( 'ERP7Sync_Worker' ) ) {
			return;
		}

		$this->logger->info( erp7sync_log_text( 'Queue worker started' ), 'queue' );

		$worker = new ERP7Sync_Worker();
		
		// Process orders queue first (higher priority)
		// Process more jobs per run to handle large imports faster
		$processed_orders = $worker->work( 'orders', 50 );
		
		// Then process default queue (where product imports go)
		// Process more jobs per run to handle large imports faster
		$processed_default = $worker->work( 'default', 50 );

		// Update last successful worker run timestamp
		update_option( 'erp7sync_queue_last_run', time() );

		// Check if there are more jobs to process
		$orders_queue_size = ERP7Sync_Queue::size( 'orders' );
		$default_queue_size = ERP7Sync_Queue::size( 'default' );

		if ( $processed_orders > 0 || $processed_default > 0 ) {
			$this->logger->info( 
				sprintf( erp7sync_log_text( 'Queue worker processed %d order jobs and %d default jobs (remaining: %d orders, %d default)' ), 
					$processed_orders, 
					$processed_default,
					$orders_queue_size,
					$default_queue_size
				), 
				'queue' 
			);
			
			// If there are more jobs, trigger another run immediately (non-blocking)
			if ( $orders_queue_size > 0 || $default_queue_size > 0 ) {
				// Check if there's already a scheduled run soon
				$next_scheduled = wp_next_scheduled( 'erp7sync_process_queue' );
				$time_until_next = $next_scheduled ? ( $next_scheduled - time() ) : 999;
				
				// If next scheduled run is more than 30 seconds away, schedule one sooner
				if ( $time_until_next > 30 ) {
					// Schedule another run in 10 seconds to continue processing
					// DISABLED with the queue-worker cron below.
					// wp_schedule_single_event( time() + 10, 'erp7sync_process_queue' );
					if ( ! defined( 'DOING_CRON' ) && ! defined( 'WP_INSTALLING' ) ) {
						spawn_cron();
					}
					$this->logger->debug( 'Queue worker: More jobs remaining, scheduled immediate follow-up run', 'queue' );
				}
			}
		} else {
			$this->logger->debug( 'Queue worker: No jobs to process', 'queue' );
		}
	}

	/**
	 * Action Scheduler group for the API queue dispatcher (WooCommerce → Status → Scheduled Actions).
	 *
	 * @return string
	 */
	private function get_api_queue_dispatcher_as_group() {
		return (string) apply_filters( 'erp7sync_api_queue_dispatcher_as_group', 'odoo-connector-api-queue' );
	}

	/**
	 * Whether the dispatcher already has a next run (WP-Cron and/or Action Scheduler).
	 *
	 * @return bool
	 */
	public function is_api_queue_dispatcher_scheduled() {
		if ( wp_next_scheduled( 'erp7sync_process_api_queue_all' ) ) {
			return true;
		}
		if ( function_exists( 'as_next_scheduled_action' ) ) {
			$next = as_next_scheduled_action( 'erp7sync_process_api_queue_all', array(), $this->get_api_queue_dispatcher_as_group() );
			if ( $next ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Register recurring API queue dispatcher: prefer Action Scheduler (same runner as WooCommerce) so it
	 * actually runs when WP-Cron is disabled or no traffic; fallback to WP-Cron.
	 *
	 * Uses a 60s interval (not 5s) so admin page loads are not kept busy by Action Scheduler.
	 *
	 * @return void
	 */
	public function schedule_api_queue_dispatcher_if_missing() {
		$this->maybe_cleanup_legacy_api_queue_scheduler();
		// Before the early return below, or a store that already has a
		// dispatcher would never pick up a changed interval.
		$this->maybe_reschedule_api_queue_dispatcher();

		if ( $this->is_api_queue_dispatcher_scheduled() ) {
			return;
		}

		$group   = $this->get_api_queue_dispatcher_as_group();
		$used_as = false;
		$interval = $this->get_api_queue_dispatcher_interval();

		if ( function_exists( 'as_schedule_recurring_action' ) ) {
			$action_id = (int) as_schedule_recurring_action(
				time() + $interval,
				$interval,
				'erp7sync_process_api_queue_all',
				array(),
				$group,
				true
			);
			if ( $action_id > 0 ) {
				$used_as = true;
				wp_clear_scheduled_hook( 'erp7sync_process_api_queue_all' );
				$this->logger->info(
					sprintf( erp7sync_log_text( 'API queue dispatcher: recurring via Action Scheduler (every %ss, group %s)' ), $interval, $group ),
					'queue'
				);
			}
		}

		if ( ! $used_as ) {
			wp_schedule_event( time() + $interval, 'erp7sync_api_queue_dispatcher', 'erp7sync_process_api_queue_all' );
			$this->logger->info(
				sprintf( erp7sync_log_text( 'API queue dispatcher: recurring via WP-Cron (every %ds)' ), $interval ),
				'queue'
			);
		}
		// Do not spawn_cron() here — Local loopback / admin UI stalls when AS/cron is kicked mid-request.
	}

	/**
	 * Remove orphaned legacy AS hooks and migrate off the old every-5-seconds schedule.
	 *
	 * @return void
	 */
	private function maybe_cleanup_legacy_api_queue_scheduler() {
		if ( get_option( 'erp7sync_cleaned_legacy_as_queue_v3' ) ) {
			return;
		}

		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'wc_odoo_process_api_queue_all' );
			as_unschedule_all_actions( 'erp7sync_process_api_queue_all', array(), $this->get_api_queue_dispatcher_as_group() );
			as_unschedule_all_actions( 'erp7sync_process_api_queue_all' );
		}

		wp_clear_scheduled_hook( 'wc_odoo_process_api_queue_all' );
		wp_clear_scheduled_hook( 'erp7sync_process_api_queue_all' );

		update_option( 'erp7sync_cleaned_legacy_as_queue_v3', 1, false );
	}

	/**
	 * How often the recurring dispatcher wakes.
	 *
	 * This is the floor on how long the queue can sit idle, not the rate work
	 * moves at: a callback re-arms the dispatcher as soon as it frees in-flight
	 * slots, so on a healthy run this timer rarely fires at all. It matters when
	 * a callback is lost, when a run is skipped, and for the first tick after
	 * rows are queued.
	 *
	 * @return int Seconds, never below 30.
	 */
	private function get_api_queue_dispatcher_interval() {
		$interval = (int) apply_filters( 'erp7sync_api_queue_dispatcher_interval', 45 );
		return $interval < 30 ? 30 : $interval;
	}

	/**
	 * Move an existing dispatcher onto the current interval.
	 *
	 * Action Scheduler stores the interval with the recurring action, and
	 * schedule_api_queue_dispatcher_if_missing() returns early when one is
	 * already scheduled — so changing the default alone would leave every store
	 * that has run this plugin before on whatever interval it first registered,
	 * forever. Compare against what was actually scheduled and re-register when
	 * they differ.
	 *
	 * @return void
	 */
	private function maybe_reschedule_api_queue_dispatcher() {
		$wanted    = $this->get_api_queue_dispatcher_interval();
		$scheduled = (int) get_option( 'erp7sync_api_queue_dispatcher_interval_scheduled', 0 );

		if ( $scheduled === $wanted ) {
			return;
		}
		// Nothing scheduled yet: let the normal path register it and record the
		// interval, rather than unscheduling something that does not exist.
		if ( $scheduled > 0 ) {
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( 'erp7sync_process_api_queue_all', array(), $this->get_api_queue_dispatcher_as_group() );
			}
			wp_clear_scheduled_hook( 'erp7sync_process_api_queue_all' );
			$this->logger->info(
				sprintf( erp7sync_log_text( 'API queue dispatcher: interval %ds -> %ds, re-registering' ), $scheduled, $wanted ),
				'queue'
			);
		}
		update_option( 'erp7sync_api_queue_dispatcher_interval_scheduled', $wanted, false );
	}

	/**
	 * Register recurring API queue dispatcher if missing (once per HTTP request).
	 *
	 * @return void
	 */
	public function ensure_api_queue_dispatcher_cron() {
		static $checked = false;
		if ( $checked ) {
			return;
		}
		$checked = true;
		$this->schedule_api_queue_dispatcher_if_missing();
	}

	/**
	 * Process API queue once at end of request when rows are pending (fallback when cron never runs).
	 *
	 * Throttled so normal traffic is not hammered. Disable: `add_filter( 'erp7sync_api_queue_shutdown_runner', '__return_false' );`
	 *
	 * @return void
	 */
	public function maybe_run_api_queue_on_shutdown() {
		if ( defined( 'DOING_CRON' ) && DOING_CRON ) {
			return;
		}
		if ( defined( 'WP_INSTALLING' ) && WP_INSTALLING ) {
			return;
		}
		// Never touch the queue during admin UI — plugins.php must stay responsive.
		if ( is_admin() && ! ( defined( 'DOING_AJAX' ) && DOING_AJAX ) ) {
			return;
		}
		// ...and never from the read-only progress pollers. Those fire every few
		// seconds while an admin watches a sync, and each one that starts a drain
		// occupies a PHP worker for up to the foreground budget. Shared hosts and
		// local dev commonly run pm.max_children = 2, so two overlapping drains
		// leave nothing to serve the page the admin is trying to open — which
		// presents as the whole site hanging. This runner exists as a no-cron
		// fallback for ordinary traffic; a progress bar must never trigger work.
		if ( defined( 'DOING_AJAX' ) && DOING_AJAX ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Reading the action name only, to decide whether to do background work.
			$erp7sync_action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
			$erp7sync_readonly_actions = apply_filters(
				'erp7sync_api_queue_shutdown_skip_actions',
				array(
					'erp7sync_get_active_syncs',
					'erp7sync_get_realtime_sync_progress',
					'erp7sync_get_sync_progress',
					'erp7sync_get_batch_progress',
					'erp7sync_get_queue_status',
					'erp7sync_check_import_status',
					'erp7sync_ack_sync_completion',
					'heartbeat',
				)
			);
			if ( in_array( $erp7sync_action, $erp7sync_readonly_actions, true ) ) {
				return;
			}
		}
		if ( ! apply_filters( 'erp7sync_api_queue_shutdown_runner', true ) ) {
			return;
		}
		if ( ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
			return;
		}
		// How long before another front-end request may spend time on the queue.
		// Raised from 12s: with a large backlog the old value meant a busy site
		// ran a foreground drain roughly every twelfth request, which is a lot of
		// borrowed workers for a job cron is already doing.
		$throttle = max( 5, (int) apply_filters( 'erp7sync_api_queue_shutdown_runner_throttle_seconds', 30 ) );
		if ( get_transient( 'erp7sync_api_queue_shutdown_throttle' ) ) {
			return;
		}
		$api_queue = new ERP7Sync_Api_Queue();
		$pending   = $api_queue->count_pending();
		if ( $pending < 1 ) {
			set_transient( 'erp7sync_api_queue_shutdown_throttle', 1, $throttle );
			return;
		}
		// Ask cron to drain; do NOT drain here.
		//
		// Flushing the response first meant the visitor was not kept waiting, but
		// the PHP worker still was — and a single connector call has a 60 second
		// timeout, far beyond the foreground budget, which is only checked
		// between operations. During a bulk sync every worker in the pool ended
		// up parked in network I/O, nginx queued the rest, and the site stopped
		// answering: 30 second timeouts on a page that does no sync work at all.
		//
		// A front-end request now only schedules the drain. The work happens in
		// the cron request WordPress spawns anyway, in its own process, where a
		// slow connector delays sync work instead of the storefront. Throughput
		// is unchanged — the same dispatcher, the same budget, a different
		// process — and the queue still moves on a low-traffic site, which is the
		// only reason this runner exists.
		//
		// Set erp7sync_api_queue_shutdown_runner_inline to true to restore the
		// old behaviour on a site where cron genuinely never fires.
		if ( apply_filters( 'erp7sync_api_queue_shutdown_runner_inline', false ) ) {
			$this->close_request_before_background_work();
			$this->logger->debug( sprintf( 'API queue: draining inline on shutdown (%d pending)', $pending ), 'queue' );
			$this->process_api_queue_all();
		} else {
			$this->schedule_api_queue_all( 1 );
			$this->logger->debug( sprintf( 'API queue: %d pending, asked cron to drain (front-end request not used)', $pending ), 'queue' );
		}
		// Set the throttle AFTER the run, not before: a run can now last longer
		// than the throttle window, and starting the clock up front meant the
		// window had already expired by the time the run finished — so the next
		// request would start another one immediately.
		set_transient( 'erp7sync_api_queue_shutdown_throttle', 1, $throttle );
	}

	/**
	 * Ask for a drain pass as soon as possible.
	 *
	 * This used to schedule 'erp7sync_process_api_queue_all' and bail out
	 * whenever that hook already had a recurring schedule — which it always
	 * does. Every "kick" after enqueueing work was therefore a no-op, and the
	 * queue drained at the recurring interval no matter how deep the backlog
	 * was. Scheduling a DIFFERENT hook sidesteps that: the recurring dispatcher
	 * and the on-demand boost can coexist.
	 *
	 * Kept under the original method name so the ~25 existing call sites across
	 * the plugin start working without being touched.
	 *
	 * @param int $delay_seconds Seconds to wait before the boost runs.
	 * @return void
	 */
	/**
	 * Flush and close the client connection so background work does not keep a
	 * visitor's browser waiting.
	 *
	 * Only meaningful on PHP-FPM (fastcgi_finish_request) or LiteSpeed. On other
	 * SAPIs this is a no-op and the foreground time budget is the only guard —
	 * which is why that budget stays small.
	 *
	 * Called at shutdown priority 999, so the page output has already been
	 * produced; anything a later shutdown callback tries to print would be
	 * discarded, which is why this only runs when there is queue work to do.
	 *
	 * @return void
	 * Public because the webhook callback drains from outside this class: see
	 * erp7sync_boost_queue_if_work_remains(), which sends the next batch from
	 * the callback request itself.
	 */
	public function close_request_before_background_work() {
		if ( 'cli' === PHP_SAPI ) {
			return;
		}
		if ( ! apply_filters( 'erp7sync_api_queue_close_connection_early', true ) ) {
			return;
		}
		// Push whatever is buffered out to the client first.
		while ( ob_get_level() > 0 ) {
			@ob_end_flush(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A closed buffer must not fatal here.
		}
		@flush(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		}
	}

	/**
	 * Schedule a boost pass over the API queue.
	 *
	 * Public because ERP7Sync_Pro_Cron delegates its own kick to this instance
	 * via $plugin->cron. It was private, which made that cross-class call a
	 * fatal — and method_exists() at the call site returns true for private
	 * methods, so the guard there never caught it.
	 *
	 * @param int $delay_seconds Delay before the boost runs.
	 * @return void
	 */
	public function schedule_api_queue_all( $delay_seconds = 5 ) {
		$delay_seconds = max( 1, min( 60, absint( $delay_seconds ) ) );

		// One pending boost is enough, however many rows were just enqueued.
		if ( get_transient( 'erp7sync_api_queue_boost_pending' ) ) {
			return;
		}

		if ( function_exists( 'as_schedule_single_action' ) && function_exists( 'as_next_scheduled_action' ) ) {
			$group = $this->get_api_queue_dispatcher_as_group();
			if ( as_next_scheduled_action( 'erp7sync_process_api_queue_boost', array(), $group ) ) {
				return;
			}
			as_schedule_single_action( time() + $delay_seconds, 'erp7sync_process_api_queue_boost', array(), $group );
		} elseif ( ! wp_next_scheduled( 'erp7sync_process_api_queue_boost' ) ) {
			wp_schedule_single_event( time() + $delay_seconds, 'erp7sync_process_api_queue_boost' );
			// Avoid spawn_cron() on admin UI — it can stall Local loopback; cron will pick this up.
			if ( ! is_admin() && ! defined( 'DOING_CRON' ) && ! defined( 'WP_INSTALLING' ) ) {
				spawn_cron();
			}
		}

		// Short on purpose. Two other layers already prevent a pile-up:
		// as_next_scheduled_action() refuses a duplicate while one is pending,
		// and try_lock_api_queue() refuses a second concurrent drain. All this
		// transient has to do is collapse a burst of schedule() calls arriving
		// in the same moment — a batch of callbacks landing together.
		//
		// It used to hold for delay + 30 seconds, which meant a callback that
		// freed every in-flight slot could not ask for the next batch for half a
		// minute. The queue then waited for the recurring sixty-second
		// dispatcher, so throughput was capped by a timer rather than by how
		// fast the service could answer.
		$erp7sync_boost_window = (int) apply_filters( 'erp7sync_api_queue_boost_window_seconds', $delay_seconds + 5 );
		set_transient( 'erp7sync_api_queue_boost_pending', 1, max( 2, $erp7sync_boost_window ) );
	}

	/**
	 * Claim the right to run a drain pass.
	 *
	 * add_option() is used rather than a transient because it compiles to an
	 * INSERT that fails when the row exists — genuinely atomic. A
	 * get_transient()/set_transient() pair is check-then-act and races, which is
	 * exactly the situation here: the Action Scheduler loopback, WP-Cron and the
	 * shutdown runner can all fire within the same second.
	 *
	 * The stored value is an expiry timestamp, so a lock orphaned by a PHP fatal
	 * heals itself rather than blocking the queue forever.
	 *
	 * @return bool True when this process owns the run.
	 */
	private function acquire_api_queue_lock() {
		$ttl = max( 60, (int) apply_filters( 'erp7sync_api_queue_lock_ttl', 5 * MINUTE_IN_SECONDS ) );

		if ( add_option( self::API_QUEUE_LOCK_OPTION, time() + $ttl, '', 'no' ) ) {
			return true;
		}

		$expires = (int) get_option( self::API_QUEUE_LOCK_OPTION, 0 );
		if ( $expires > 0 && $expires < time() ) {
			delete_option( self::API_QUEUE_LOCK_OPTION );
			return (bool) add_option( self::API_QUEUE_LOCK_OPTION, time() + $ttl, '', 'no' );
		}

		return false;
	}

	/**
	 * Release the drain lock. Safe to call when not held.
	 *
	 * @return void
	 */
	private function release_api_queue_lock() {
		delete_option( self::API_QUEUE_LOCK_OPTION );
	}

	/**
	 * Unified dispatcher: process all API queue types in one cron event.
	 *
	 * This avoids scheduling multiple per-type events. It runs each worker once (batch),
	 * then re-schedules itself if any pending rows remain.
	 *
	 * @return void
	 */
	public function process_api_queue_all() {
		// One drainer at a time. Without this, a run that outlives the tick
		// interval would overlap the next one and both would hold PHP workers.
		if ( ! $this->acquire_api_queue_lock() ) {
			return;
		}

		// Ensure legacy per-type events don't keep firing alongside the dispatcher.
		wp_clear_scheduled_hook( 'erp7sync_process_api_queue' );
		wp_clear_scheduled_hook( 'erp7sync_process_api_queue_products' );
		wp_clear_scheduled_hook( 'erp7sync_process_api_queue_product_import' );
		wp_clear_scheduled_hook( 'erp7sync_process_api_queue_inventory_sync' );
		wp_clear_scheduled_hook( 'erp7sync_process_api_queue_customers' );
		wp_clear_scheduled_hook( 'erp7sync_process_api_queue_order_import' );

		// A fatal bypasses finally; make sure the lock still goes.
		register_shutdown_function( array( $this, 'release_api_queue_lock_on_shutdown' ) );

		$budget          = $this->get_api_queue_run_budget();
		$deadline        = microtime( true ) + $budget;
		self::$run_deadline = $deadline;
		$hit_deadline    = false;
		$passes          = 0;

		// Reused across passes; the signature is one grouped query, so building
		// a queue object per pass would cost more than the check saves.
		$erp7sync_signature_queue = null;
		if ( class_exists( 'ERP7Sync_Api_Queue' ) ) {
			$erp7sync_signature_queue = new ERP7Sync_Api_Queue();
			if ( ! method_exists( $erp7sync_signature_queue, 'state_signature' ) ) {
				$erp7sync_signature_queue = null;
			}
		}

		try {
			do {
				if ( $this->api_queue_is_cooling_off() ) {
					$this->logger->debug( 'API queue: rate limited upstream, ending run early', 'queue' );
					break;
				}
				if ( $this->api_queue_memory_pressure_high() ) {
					$this->logger->debug( 'API queue: memory pressure, ending run early', 'queue' );
					break;
				}

				$erp7sync_before = $erp7sync_signature_queue ? $erp7sync_signature_queue->state_signature() : '';

				$has_more = $this->run_api_queue_pass();
				$passes++;

				if ( ! $has_more ) {
					break;
				}

				// "Has more" is not "can do more".
				//
				// A flow reports work remaining whenever rows exist in ANY state,
				// including awaiting_webhook — rows already sent to the service
				// and waiting on its reply. The in-flight cap then refuses to
				// send more, so the pass does nothing, says "still work to do",
				// and the loop runs again immediately. Runs of 7,700 passes were
				// observed on a live import: ~90,000 COUNT queries in one
				// request, achieving nothing, holding a PHP worker for the whole
				// budget. That is most of what "the site is slow during a sync"
				// was.
				//
				// So compare the queue's state across the pass. Unchanged means
				// this pass moved nothing and the next one cannot either — the
				// webhook or the next tick will move it. Stop and give the
				// worker back.
				if ( '' !== $erp7sync_before ) {
					$erp7sync_after = $erp7sync_signature_queue->state_signature();
					if ( $erp7sync_after === $erp7sync_before ) {
						$this->logger->debug(
							sprintf( 'API queue: pass %d changed nothing (waiting on the service), ending run', $passes ),
							'queue'
						);
						break;
					}
				}

				// Never start a pass we cannot finish: rows reserved and then
				// abandoned sit in "processing" until the stale sweep.
				if ( ( $deadline - microtime( true ) ) < 5.0 ) {
					$hit_deadline = true;
					break;
				}
			} while ( true );
			// Rows whose callback never arrived. Inside the lock on purpose: the
			// sweep releases rows back to pending, and doing that while another
			// drainer runs would hand it rows mid-flight.
			$this->sweep_stale_awaiting_webhook();
		} finally {
			self::$run_deadline = 0.0;
			$this->release_api_queue_lock();
		}

		if ( $passes > 1 ) {
			$this->logger->debug( sprintf( 'API queue: drained %d passes in one run', $passes ), 'queue' );
		}

		// Work remains and we ran out of budget: continue in a fresh request
		// rather than holding this one open.
		if ( $hit_deadline && $this->extend_api_queue_chain() ) {
			$this->schedule_api_queue_all( $this->get_api_queue_chain_gap() );
		} else {
			delete_transient( 'erp7sync_api_queue_chain' );
		}
	}

	/**
	 * How long to wait before the next link in a drain chain.
	 *
	 * Chained drains are what keep a long import moving, but back-to-back links
	 * mean a PHP worker is occupied almost continuously for the whole run. On
	 * WordPress's default loopback cron that worker is the same pool serving the
	 * site, and small pools are common — so a 1,800-product import made the
	 * admin sluggish from start to finish.
	 *
	 * Be greedy only when the work is genuinely free (WP-CLI or a real system
	 * crontab): there, nothing is competing. On loopback cron, leave as much
	 * idle time as the drain itself takes, halving the footprint. Imports take
	 * proportionally longer in that configuration — the fix for that is a real
	 * cron, which then also unlocks the much larger drain budget.
	 *
	 * @return int Seconds before the next chained run.
	 */
	private function get_api_queue_chain_gap() {
		$is_cron            = ( defined( 'DOING_CRON' ) && DOING_CRON )
			|| ( function_exists( 'did_action' ) && did_action( 'action_scheduler_before_execute' ) > 0 );
		$is_free_background = ( defined( 'WP_CLI' ) && WP_CLI )
			|| ( $is_cron && defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON );

		return (int) apply_filters(
			'erp7sync_api_queue_chain_gap_seconds',
			$is_free_background ? 5 : 15,
			$is_free_background
		);
	}

	/**
	 * Release the lock from a shutdown handler (fatals bypass finally).
	 *
	 * @return void
	 */
	public function release_api_queue_lock_on_shutdown() {
		if ( self::$run_deadline > 0.0 ) {
			$this->release_api_queue_lock();
			self::$run_deadline = 0.0;
		}
	}

	/**
	 * One drain pass over every flow, in priority order.
	 *
	 * @return bool True when at least one flow still has work.
	 */
	private function run_api_queue_pass() {
		$has_more = false;
		$has_more = $this->process_api_queue( false ) || $has_more; // order export
		// Pro catalog queues (products/customers/inventory) — only when Pro is loaded.
		$has_more = (bool) apply_filters( 'erp7sync_process_api_queue_all_pro', $has_more );
		$has_more = $this->process_api_queue_order_import( false ) || $has_more; // order import
		return $has_more;
	}

	/**
	 * How long this run may spend draining.
	 *
	 * Background contexts get a generous budget; a run triggered from a live
	 * front-end request gets a small one, because it is holding a PHP-FPM worker
	 * that a visitor may be waiting on. Always clamped to whatever the host's
	 * max_execution_time actually allows, rather than calling set_time_limit().
	 *
	 * @return float Seconds.
	 */
	private function get_api_queue_run_budget() {
		$is_cron = ( defined( 'DOING_CRON' ) && DOING_CRON )
			|| ( function_exists( 'did_action' ) && did_action( 'action_scheduler_before_execute' ) > 0 );

		// Only WP-CLI and a real system crontab are genuinely free: nothing is
		// holding a web server process. WordPress's default cron is a loopback
		// HTTP request to wp-cron.php, which occupies a PHP-FPM worker for the
		// whole run exactly like a page view — and shared hosts and local dev
		// commonly allow only 2. A 45s drain there leaves a single worker for
		// the entire site, which is why the admin appears to hang mid-import.
		// Loopback cron therefore gets a short budget and relies on the existing
		// chain to continue in a fresh request: same throughput, spread over
		// more, shorter requests instead of monopolising a worker.
		$is_free_background = ( defined( 'WP_CLI' ) && WP_CLI )
			|| ( $is_cron && defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON );

		if ( $is_free_background ) {
			$default = 45.0;
		} elseif ( $is_cron ) {
			$default = 15.0;
		} else {
			// Foreground: this runs on shutdown of an ordinary front-end request,
			// holding that PHP worker after the page has been sent. Eight seconds
			// was too generous — during a bulk sync a handful of visitors was
			// enough to occupy every worker in a small pool, and the site stopped
			// answering while the queue drained.
			//
			// Two seconds still moves the queue along on a low-traffic site, which
			// is the only reason this runner exists, and the dispatcher chains
			// into a fresh request when work remains, so throughput is unchanged —
			// it is spread over more, shorter requests instead of monopolising a
			// worker.
			$default = 2.0;
		}

		$budget = (float) apply_filters(
			'erp7sync_api_queue_run_time_budget',
			$default,
			$is_free_background || $is_cron
		);
		$budget = max( 3.0, min( 120.0, $budget ) );

		$max_exec = (int) ini_get( 'max_execution_time' );
		if ( $max_exec > 0 ) {
			if ( defined( 'WP_START_TIMESTAMP' ) ) {
				$started = (float) WP_START_TIMESTAMP;
			} elseif ( isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ) {
				$started = (float) $_SERVER['REQUEST_TIME_FLOAT'];
			} else {
				$started = microtime( true );
			}
			$remaining = $max_exec - ( microtime( true ) - $started ) - 5.0;
			$budget    = min( $budget, max( 2.0, $remaining ) );
		}

		return $budget;
	}

	/**
	 * Whether the service told us to back off recently.
	 *
	 * @return bool
	 */
	private function api_queue_is_cooling_off() {
		$until = (int) get_transient( 'erp7sync_api_rate_limited_until' );
		return $until > 0 && $until > time();
	}

	/**
	 * Whether we are close enough to the memory limit to stop draining.
	 *
	 * @return bool
	 */
	private function api_queue_memory_pressure_high() {
		$limit = wp_convert_hr_to_bytes( ini_get( 'memory_limit' ) );
		return $limit > 0 && memory_get_usage( true ) > ( $limit * 0.80 );
	}

	/**
	 * Bounded continuation across requests.
	 *
	 * Each link is its own short, individually bounded request — no long-lived
	 * process for a host to kill — but the chain has to end, or a permanently
	 * backed-up queue would boost forever.
	 *
	 * @return bool True when another link may be scheduled.
	 */
	private function extend_api_queue_chain() {
		$max  = max( 1, min( 200, (int) apply_filters( 'erp7sync_api_queue_max_chain', 40 ) ) );
		$used = (int) get_transient( 'erp7sync_api_queue_chain' );
		if ( $used >= $max ) {
			$this->logger->debug( sprintf( 'API queue: chain limit (%d) reached, falling back to the normal schedule', $max ), 'queue' );
			return false;
		}
		set_transient( 'erp7sync_api_queue_chain', $used + 1, 10 * MINUTE_IN_SECONDS );
		return true;
	}

	/**
	 * Process API request queue (order export, etc.)
	 */
	public function process_api_queue( $reschedule = true ) {
		// Nothing runs while the flow is switched off — not the timer, not the
		// queue. Rows already banked stay put; re-enabling resumes them.
		if ( function_exists( 'erp7sync_flow_enabled' )
			&& ! erp7sync_flow_enabled( ERP7Sync_Api_Queue::TYPE_ORDER_EXPORT ) ) {
			return false;
		}

		if ( ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
			return false;
		}
		$api_queue = new ERP7Sync_Api_Queue();
		// Default unchanged: these rows do real WooCommerce work, and throughput
		// now comes from the dispatcher running many passes per run rather than
		// from a fatter batch. Filterable for stores that want to push harder.
		$batch_size = max( 1, min( 50, (int) apply_filters( 'erp7sync_order_export_per_tick', 10 ) ) );
		// A batch request carries up to 25 orders, so reserve at least that many:
		// reserving ten meant every "batch" was ten orders at most, and the pass
		// paid a full round trip for it.
		$batch_size = max( $batch_size, $this->order_export_bulk_size() );
		$stop = (bool) get_option( 'erp7sync_order_export_stop', false );
		if ( $stop ) {
			$api_queue->delete_pending_by_type( ERP7Sync_Api_Queue::TYPE_ORDER_EXPORT );
			erp7sync_set_order_export_running( false );
			delete_option( 'erp7sync_order_export_stop' );
			return false;
		}
		$rows = $api_queue->reserve_next( ERP7Sync_Api_Queue::TYPE_ORDER_EXPORT, $batch_size );
		if ( empty( $rows ) ) {
			// By status, not count_pending() — backing-off rows keep the run alive.
			$pending  = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_ORDER_EXPORT, ERP7Sync_Api_Queue::STATUS_PENDING );
			$awaiting = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_ORDER_EXPORT, ERP7Sync_Api_Queue::STATUS_AWAITING_WEBHOOK );
			if ( 0 === $pending && 0 === $awaiting && erp7sync_order_export_running() ) {
				$remaining = (int) get_option( 'erp7sync_order_export_remaining', 0 );
				if ( 0 === $remaining ) {
					erp7sync_set_order_export_running( false );
					update_option( 'erp7sync_order_export_completed_at', current_time( 'mysql' ) );
					$success = (int) get_option( 'erp7sync_order_export_successful', 0 );
					$this->logger->info( sprintf( erp7sync_log_text( '[Order Export] API queue empty. Completed: %d successful' ), $success ), 'order-export' );
				}
			}
			return false;
		}

		// Unified middleware API (same path for all Odoo versions).
		if ( ! class_exists( 'ERP7Sync_API_JSON2' ) ) {
			$this->logger->error( erp7sync_log_text( 'Order export API queue: ERP7Sync_API_JSON2 not loaded' ), 'order-export' );
			return false;
		}
		// The run is working: keep its flag alive, or a run longer than the flag's
		// thirty minutes disappears from the widget mid-flight.
		if ( function_exists( 'erp7sync_touch_order_export_running' ) ) {
			erp7sync_touch_order_export_running();
		}

		$middleware_api = erp7sync_make_api_json2();

		// A batch of orders per connector request. What it could not send that
		// way — a connector without the batch route, or an answer without a job
		// id — goes through the one-order path below.
		$rows = $this->dispatch_order_export_bulk( $rows, $middleware_api, $api_queue );

		foreach ( $rows as $row ) {
			if ( get_option( 'erp7sync_order_export_stop', false ) ) {
				$api_queue->mark_failed( $row['id'], __( 'Stopped by user', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
				$this->decrement_order_export_remaining();
				continue;
			}
			$order_id = isset( $row['payload']['order_id'] ) ? absint( $row['payload']['order_id'] ) : 0;
			if ( ! $order_id ) {
				$api_queue->mark_failed( $row['id'], __( 'Invalid order_id in payload', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
				$this->decrement_order_export_remaining();
				continue;
			}

			$order = wc_get_order( $order_id );
			if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
				$api_queue->mark_failed( $row['id'], __( 'Order not found', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
				$this->decrement_order_export_remaining();
				continue;
			}

			// The status can change between queueing and sending — an order
			// cancelled in the meantime must not reach Odoo. Not a failure: there
			// is nothing wrong with the order, it simply is not for export.
			$erp7sync_statuses = function_exists( 'erp7sync_export_order_statuses' ) ? erp7sync_export_order_statuses() : array();
			if ( ! empty( $erp7sync_statuses ) && ! in_array( $order->get_status(), $erp7sync_statuses, true ) ) {
				$api_queue->mark_completed( $row['id'] );
				$this->decrement_order_export_remaining();
				$this->logger->info( sprintf( erp7sync_log_text( 'Order export queue: order %1$d skipped — status "%2$s" is not in Export order statuses' ), $order_id, $order->get_status() ), 'order-export' );
				continue;
			}

			// Likewise an order outside the export date range: the Export Orders
			// button queued every unsynced order regardless of it, and a row
			// queued before the range was set is still here.
			$erp7sync_created = $order->get_date_created();
			$erp7sync_ts      = $erp7sync_created ? $erp7sync_created->getTimestamp() : 0;
			if ( $erp7sync_ts && function_exists( 'erp7sync_order_within_sync_window' ) && ! erp7sync_order_within_sync_window( $erp7sync_ts, 'export' ) ) {
				$api_queue->mark_completed( $row['id'] );
				$this->decrement_order_export_remaining();
				$this->logger->info( sprintf( erp7sync_log_text( 'Order export queue: order %1$d skipped — dated %2$s, outside the export date range' ), $order_id, gmdate( 'Y-m-d', $erp7sync_ts ) ), 'order-export' );
				continue;
			}

			// The direct export (sync_order(), started by checkout or a status change)
			// holds this lock while it creates the order through the plugin. Sending
			// the same first export to the connector now would race it into a second
			// Odoo order, so wait for it. Once the order has an Odoo id there is
			// nothing to race, and the connector adopts the existing order.
			if ( get_transient( 'erp7sync_order_sync_' . $order_id )
				&& ! erp7sync_get_order_meta( $order, '_erp7sync_order_id', true )
				&& $api_queue->release_for_retry( $row['id'], 45, __( 'Waiting for a direct export of this order to finish', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), false ) ) {
				$this->logger->info( sprintf( erp7sync_log_text( 'Order export queue: order %d is being exported directly; trying again in 45s' ), $order_id ), 'order-export' );
				continue;
			}

			// Send order to middleware: POST /orders/sync with X-Queue: 1 (job_id + webhook), not JSON-RPC sync_order_json2.
			$this->logger->info( sprintf( erp7sync_log_text( 'Sending order #%d to Odoo…' ), $order_id ), 'order-export' );
			erp7sync_log_item(
				'order-export',
				/* translators: %d: WooCommerce order number */
				sprintf( __( 'Order export STARTED: #%d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $order_id ),
				'started'
			);
			$result = $middleware_api->sync_order_middleware_queued( $order );

			if ( is_wp_error( $result ) ) {
				$err_msg = $result->get_error_message();
				erp7sync_log_item(
					'order-export',
					/* translators: 1: WooCommerce order number, 2: failure reason */
					sprintf( __( 'Order export FAILED: #%1$d — %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $order_id, $err_msg ),
					'failed'
				);
				// Retry only what a retry could fix. An order whose products were
				// deleted will never grow line items back, yet it burned all five
				// attempts and wrote a log row for each — 478 such orders produced
				// ~2,400 pointless attempts. Rate limits and timeouts still retry.
				$erp7sync_can_retry = ! function_exists( 'erp7sync_is_transient_sync_failure' )
					|| erp7sync_is_transient_sync_failure( $err_msg );
				$final_attempt = ! $erp7sync_can_retry
					|| ( (int) $row['attempts'] + 1 ) >= (int) $row['max_attempts'];
				if ( $erp7sync_can_retry ) {
					$api_queue->release_for_retry( $row['id'], (int) pow( 2, (int) $row['attempts'] + 1 ), $err_msg );
				} else {
					$api_queue->mark_failed( $row['id'], $err_msg );
				}
				// If max attempts is reached here, no webhook will arrive, so the UI progress must move forward too.
				if ( $final_attempt ) {
					$this->decrement_order_export_remaining();
				}
				continue;
			}

			// Middleware queued the job: save job_id and wait for webhook to update order and decrement remaining.
			$job_id = $this->get_queued_job_id( $result );
			if ( $job_id ) {
				if ( $api_queue->mark_awaiting_webhook( $row['id'], $job_id ) ) {
					$this->logger->info( sprintf( erp7sync_log_text( 'Order #%d sent to Odoo — waiting for Odoo to answer.' ), $order_id ), 'order-export' );
					$this->logger->debug( sprintf( 'Order #%1$d: connector job %2$s', $order_id, $job_id ), 'order-export' );
				} else {
					$final_attempt = ( (int) $row['attempts'] + 1 ) >= (int) $row['max_attempts'];
					$api_queue->release_for_retry( $row['id'], (int) pow( 2, (int) $row['attempts'] + 1 ) );
					// If we couldn't mark awaiting_webhook and max attempts is reached, treat it as finalized.
					if ( $final_attempt ) {
						$this->decrement_order_export_remaining();
					}
				}
				continue;
			}

			// Synchronous success: update order, mark completed, decrement remaining.
			if ( isset( $result['success'] ) && $result['success'] ) {
				$api_queue->mark_completed( $row['id'] );
				$success = (int) get_option( 'erp7sync_order_export_successful', 0 );
				update_option( 'erp7sync_order_export_successful', $success + 1 );
				update_option( 'erp7sync_order_export_last_sync', current_time( 'mysql' ) );
				$order->update_meta_data( '_erp7sync_synced', 'yes' );
				$order->update_meta_data( '_erp7sync_synced_date', current_time( 'mysql' ) );
				if ( isset( $result['data']['odoo_order_id'] ) ) {
					$order->update_meta_data( '_erp7sync_order_id', sanitize_text_field( $result['data']['odoo_order_id'] ) );
				}
				$order->save();
				erp7sync_invoice_exported_order( $order );
				$customer_id = $order->get_customer_id();
				if ( $customer_id && isset( $result['data']['odoo_customer_id'] ) ) {
					erp7sync_update_user_meta( $customer_id, '_erp7sync_customer_id', absint( $result['data']['odoo_customer_id'] ) );
					erp7sync_update_user_meta( $customer_id, '_erp7sync_synced', 'yes' );
					erp7sync_update_user_meta( $customer_id, '_erp7sync_synced_date', current_time( 'mysql' ) );
				}
				$this->decrement_order_export_remaining();
			} else {
				$err_msg = isset( $result['message'] ) ? $result['message'] : __( 'Middleware returned error', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				erp7sync_log_item(
					'order-export',
					/* translators: 1: WooCommerce order number, 2: failure reason */
					sprintf( __( 'Order export FAILED: #%1$d — %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $order_id, $err_msg ),
					'failed'
				);
				// Retry only what a retry could fix. An order whose products were
				// deleted will never grow line items back, yet it burned all five
				// attempts and wrote a log row for each — 478 such orders produced
				// ~2,400 pointless attempts. Rate limits and timeouts still retry.
				$erp7sync_can_retry = ! function_exists( 'erp7sync_is_transient_sync_failure' )
					|| erp7sync_is_transient_sync_failure( $err_msg );
				$final_attempt = ! $erp7sync_can_retry
					|| ( (int) $row['attempts'] + 1 ) >= (int) $row['max_attempts'];
				if ( $erp7sync_can_retry ) {
					$api_queue->release_for_retry( $row['id'], (int) pow( 2, (int) $row['attempts'] + 1 ), $err_msg );
				} else {
					$api_queue->mark_failed( $row['id'], $err_msg );
				}
				// No webhook will arrive on final failure.
				if ( $final_attempt ) {
					$this->decrement_order_export_remaining();
				}
			}
		}
		$pending = $api_queue->count_pending( ERP7Sync_Api_Queue::TYPE_ORDER_EXPORT );
		if ( $reschedule && $pending > 0 ) {
			$this->schedule_api_queue_all( 5 );
		}
		return $pending > 0;
	}

	/**
	 * Process API request queue for order import (Odoo -> WooCommerce).
	 *
	 * Queue rows: type=order_import, payload={odoo_order_id: <sale.order id>}
	 * Worker fetches order via Legacy API; if middleware returns queued job_id we wait for webhook with order data.
	 */
	public function process_api_queue_order_import( $reschedule = true ) {
		// Nothing runs while the flow is switched off — not the timer, not the
		// queue. Rows already banked stay put; re-enabling resumes them.
		if ( function_exists( 'erp7sync_flow_enabled' )
			&& ! erp7sync_flow_enabled( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT ) ) {
			return false;
		}

		if ( ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
			return false;
		}
		$api_queue  = new ERP7Sync_Api_Queue();
		$unified_settings = get_option( 'erp7sync_integration_settings', array() );
		$batch_size       = isset( $unified_settings['order_import_batch_size'] ) ? absint( $unified_settings['order_import_batch_size'] ) : 10;
		// Keep a sane cap for a single cron tick.
		$batch_size = max( 1, min( 100, $batch_size ) );

		// Apply deferred webhook payloads first (fast webhook ACK → background WC create).
		$deferred_rows = $api_queue->reserve_webhook_received( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT, $batch_size );

		// Term counts are recalculated on every product insert, and this loop can
		// create several products per order. Defer them so the recount happens
		// once for the whole batch instead of once per product.
		$erp7sync_defer_terms = ! empty( $deferred_rows ) && function_exists( 'wp_defer_term_counting' );
		if ( $erp7sync_defer_terms ) {
			wp_defer_term_counting( true );
		}

		foreach ( $deferred_rows as $row ) {
			$odoo_order_id = isset( $row['payload']['odoo_order_id'] ) ? absint( $row['payload']['odoo_order_id'] ) : 0;
			$order_data    = ( isset( $row['payload']['order_data'] ) && is_array( $row['payload']['order_data'] ) )
				? $row['payload']['order_data']
				: null;
			if ( ! $odoo_order_id || ! $order_data ) {
				$api_queue->mark_failed( $row['id'], __( 'Invalid deferred order import payload', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
				$this->decrement_order_import_remaining();
				continue;
			}
			$apply_result = function_exists( 'erp7sync_apply_order_import_data' )
				? erp7sync_apply_order_import_data( $odoo_order_id, $order_data )
				: $this->apply_order_import_data( $odoo_order_id, $order_data );
			if ( is_wp_error( $apply_result ) ) {
				$api_queue->mark_failed( $row['id'], $apply_result->get_error_message() );
				erp7sync_log_item(
					'order-import',
					/* translators: 1: Odoo sale order id, 2: failure reason */
					sprintf(
						__( 'Order import FAILED: Odoo sale order %1$d — %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						$odoo_order_id,
						$apply_result->get_error_message()
					),
					'failed'
				);
			} else {
				$api_queue->mark_completed( $row['id'] );
				update_option( 'erp7sync_order_import_last_sync_date', current_time( 'mysql' ) );
				update_option( 'erp7sync_order_import_last_sync_order_id', $odoo_order_id );
				$this->logger->info( sprintf( erp7sync_log_text( 'Order import deferred apply: order %d imported' ), $odoo_order_id ), 'order-import' );
				// The importer returns the WooCommerce order id; use it rather than
				// re-querying, which finds nothing this soon after the write.
				$erp7sync_wc_id = ( is_array( $apply_result ) && ! empty( $apply_result['wc_order_id'] ) )
					? absint( $apply_result['wc_order_id'] )
					: 0;
				erp7sync_log_item(
					'order-import',
					$erp7sync_wc_id
						/* translators: 1: Odoo sale order id, 2: WooCommerce order number */
						? sprintf( __( 'Order import SUCCESS: Odoo sale order %1$d → WooCommerce #%2$d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $odoo_order_id, $erp7sync_wc_id )
						/* translators: %d: Odoo sale order id */
						: sprintf( __( 'Order import SUCCESS: Odoo sale order %d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $odoo_order_id ),
					'success'
				);
			}
			$this->decrement_order_import_remaining();
		}

		// One recount for the batch, then back to normal so nothing else in the
		// request inherits the deferral.
		if ( $erp7sync_defer_terms ) {
			wp_defer_term_counting( false );
		}

		// Back-pressure. Dispatching starts a row's webhook timeout, but the
		// service drains its own queue at a fixed concurrency: firing a 1,000-order
		// run in twenty seconds puts every row on a 15-minute clock for work that
		// will not be reached for an hour, so they time out en masse on jobs the
		// service then completes successfully. Bounding what is in flight paces
		// the run to whatever throughput the service is achieving.
		$in_flight = (int) $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT, ERP7Sync_Api_Queue::STATUS_AWAITING_WEBHOOK )
			+ (int) $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT, ERP7Sync_Api_Queue::STATUS_WEBHOOK_RECEIVED );
		$max_in_flight = max( 1, (int) apply_filters( 'erp7sync_order_import_max_in_flight', 100 ) );
		if ( $in_flight >= $max_in_flight ) {
			// Work remains, but it is the service's turn — come back next pass.
			return true;
		}
		// Several orders per connector request when the connector supports it: reserve
		// at least a full group per pass.
		$batch_size = min( max( $batch_size, $this->order_import_bulk_size() ), $max_in_flight - $in_flight );

		$rows = $api_queue->reserve_next( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT, $batch_size );
		if ( empty( $rows ) && empty( $deferred_rows ) ) {
			// By status, not count_pending(): rows in retry backoff are not
			// available now but the run is not finished either.
			$pending   = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT, ERP7Sync_Api_Queue::STATUS_PENDING );
			$awaiting  = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT, ERP7Sync_Api_Queue::STATUS_AWAITING_WEBHOOK );
			$deferred  = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT, ERP7Sync_Api_Queue::STATUS_WEBHOOK_RECEIVED );
			// If the queue table is empty (nothing pending/awaiting/deferred), the run must be finished.
			// Sometimes `erp7sync_order_import_remaining` can get out of sync (e.g. cleanup ran or rows were deleted),
			// which would otherwise keep the UI in "Running" forever.
			if ( 0 === $pending && 0 === $awaiting && 0 === $deferred && get_option( 'erp7sync_order_import_running', false ) ) {
				update_option( 'erp7sync_order_import_remaining', 0 );
				update_option( 'erp7sync_order_import_running', false );
				update_option( 'erp7sync_order_import_completed_at', current_time( 'mysql' ) );
				if ( function_exists( 'erp7sync_flush_usage_cache' ) ) {
					erp7sync_flush_usage_cache();
				}
				$imported_count = (int) $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT, ERP7Sync_Api_Queue::STATUS_COMPLETED );
				$failed_count   = (int) $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT, ERP7Sync_Api_Queue::STATUS_FAILED );
				$erp7sync_order_summary = function_exists( 'erp7sync_sync_summary_message' )
					? erp7sync_sync_summary_message( __( 'Order import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $imported_count, $failed_count )
					: sprintf( 'Order import completed: %d imported, %d failed.', $imported_count, $failed_count );
				if ( method_exists( $this->logger, 'success' ) && 0 === $failed_count ) {
					$this->logger->success( $erp7sync_order_summary, 'order-import' );
				} else {
					$this->logger->warning( $erp7sync_order_summary, 'order-import' );
				}
			}
			return false;
		}

		if ( empty( $rows ) ) {
			$pending  = $api_queue->count_pending( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT );
			$deferred = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT, ERP7Sync_Api_Queue::STATUS_WEBHOOK_RECEIVED );
			if ( $reschedule && ( $pending > 0 || $deferred > 0 ) ) {
				$this->schedule_api_queue_all( 5 );
			}
			return ( $pending > 0 || $deferred > 0 );
		}

		if ( ! class_exists( 'ERP7Sync_API_JSON2' ) ) {
			$this->logger->error( erp7sync_log_text( 'Order import API queue: ERP7Sync_API_JSON2 not loaded' ), 'order-import' );
			return false;
		}
		$middleware_api = erp7sync_make_api_json2();

		// A group of orders per connector request. What it could not send that way — a
		// connector without the bulk read, or an answer without a job id — goes through
		// the one-order path below.
		$rows = $this->dispatch_order_import_bulk( $rows, $middleware_api, $api_queue );

		foreach ( $rows as $row ) {
			$odoo_order_id = isset( $row['payload']['odoo_order_id'] ) ? absint( $row['payload']['odoo_order_id'] ) : 0;
			if ( ! $odoo_order_id ) {
				$api_queue->mark_failed( $row['id'], __( 'Invalid odoo_order_id in payload', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
				$this->decrement_order_import_remaining();
				continue;
			}

			$this->logger->info( sprintf( erp7sync_log_text( 'Order import queue: queueing sale.order.read for %d (X-Queue:1)' ), $odoo_order_id ), 'order-import' );
			erp7sync_log_item(
				'order-import',
				/* translators: %d: Odoo sale order id */
				sprintf( __( 'Order import STARTED: Odoo sale order %d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $odoo_order_id ),
				'started'
			);
			// We only queue the initial sale.order.read.
			// The webhook will then apply the full order using the existing import_order() method.
			$result = $middleware_api->import_order_sale_order_read_queued( $odoo_order_id );

			if ( is_wp_error( $result ) ) {
				$err_msg = $result->get_error_message();
				$this->logger->error( sprintf( erp7sync_log_text( 'Order import API queue: order %d - %s' ), $odoo_order_id, $err_msg ), 'order-import' );
				$api_queue->release_for_retry( $row['id'], (int) pow( 2, (int) $row['attempts'] + 1 ) );
				continue;
			}

			// Middleware queued the job: save job_id and wait for webhook.
			$job_id = $this->get_queued_job_id( $result );
			if ( $job_id ) {
				if ( $api_queue->mark_awaiting_webhook( $row['id'], $job_id ) ) {
					$this->logger->info( sprintf( erp7sync_log_text( 'Asked Odoo for sale order %d — waiting for its answer.' ), $odoo_order_id ), 'order-import' );
					$this->logger->debug( sprintf( 'Odoo sale order %1$d: connector job %2$s', $odoo_order_id, $job_id ), 'order-import' );
				} else {
					$api_queue->release_for_retry( $row['id'], (int) pow( 2, (int) $row['attempts'] + 1 ) );
				}
				continue;
			}

			// Fallback: apply order data to WooCommerce synchronously (if middleware didn't queue).
			$sync_result = $middleware_api->import_order( $odoo_order_id );

			// import_order() returns array|WP_Error, and reading a WP_Error with
			// array syntax is an Error ("Cannot use object of type WP_Error as
			// array") — not an Exception, so the catch around this loop never saw
			// it. One deleted order in Odoo took down the whole import run and left
			// the row claimed, so the queue stopped moving.
			if ( is_wp_error( $sync_result ) ) {
				$api_queue->mark_failed( $row['id'], $sync_result->get_error_message() );
				$this->logger->error(
					sprintf(
						erp7sync_log_text( 'Order import API queue: order %1$d - %2$s' ),
						$odoo_order_id,
						$sync_result->get_error_message()
					),
					'order-import'
				);
				$this->decrement_order_import_remaining();
				continue;
			}

			if ( isset( $sync_result['success'] ) && $sync_result['success'] && ! empty( $sync_result['data'] ) && is_array( $sync_result['data'] ) ) {
				$apply_error = $this->apply_order_import_data( $odoo_order_id, $sync_result['data'] );
				if ( is_wp_error( $apply_error ) ) {
					$api_queue->mark_failed( $row['id'], $apply_error->get_error_message() );
					$this->logger->error(
						sprintf(
							erp7sync_log_text( 'Order import API queue: order %d apply failed - %s' ),
							$odoo_order_id,
							$apply_error->get_error_message()
						),
						'order-import'
					);
				} else {
					$api_queue->mark_completed( $row['id'] );
					update_option( 'erp7sync_order_import_last_sync_date', current_time( 'mysql' ) );
					update_option( 'erp7sync_order_import_last_sync_order_id', $odoo_order_id );
					$this->logger->info( sprintf( erp7sync_log_text( 'Order import queue: order %d imported' ), $odoo_order_id ), 'order-import' );
				}
				$this->decrement_order_import_remaining();
			} else {
				$err_msg = isset( $sync_result['message'] ) ? (string) $sync_result['message'] : __( 'Failed to fetch order from Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				$api_queue->mark_failed( $row['id'], sanitize_text_field( $err_msg ) );
				$this->logger->error( sprintf( erp7sync_log_text( 'Order import API queue: order %d - %s' ), $odoo_order_id, $err_msg ), 'order-import' );
				$this->decrement_order_import_remaining();
			}
		}

		$pending  = $api_queue->count_pending( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT );
		$deferred = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT, ERP7Sync_Api_Queue::STATUS_WEBHOOK_RECEIVED );
		if ( $reschedule && ( $pending > 0 || $deferred > 0 ) ) {
			$this->schedule_api_queue_all( 5 );
		}
		return ( $pending > 0 || $deferred > 0 );
	}

	/**
	 * Apply Odoo order data to WooCommerce (create or update order).
	 *
	 * @param int   $odoo_order_id Odoo sale order ID.
	 * @param array $data          Order data from Odoo (format returned by Legacy API import_order).
	 * @return true|WP_Error True on success, WP_Error on failure.
	 */
	private function apply_order_import_data( $odoo_order_id, array $data ) {
		// This is the apply half of the order-import queue, so it runs wherever the
		// dispatcher runs — including WP-CLI, where the settings class is not in the
		// loaded set. It used to give up here and fail the row; now it loads it.
		if ( ! erp7sync_ensure_class( 'ERP7Sync_Settings' ) ) {
			return new WP_Error( 'settings_missing', __( 'Settings class not loaded', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}
		$settings = new ERP7Sync_Settings();
		$result   = $settings->import_single_order_data( $odoo_order_id, $data, erp7sync_make_api_json2(), $this->logger );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return true;
	}

	/**
	 * Extract middleware job ID from API result (queued response).
	 * Accepts: result['job']['id'], result['jobId'], result['job_id'].
	 *
	 * @param array $result Decoded JSON response from middleware.
	 * @return string|null Job ID or null if not queued / no job id.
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
	 * Orders per connector request for the order import.
	 *
	 * @return int 1 while the connector has shown it has no bulk order read.
	 */
	private function order_import_bulk_size() {
		if ( get_transient( 'erp7sync_order_import_bulk_unsupported' ) ) {
			return 1;
		}
		return max( 1, min( 50, (int) apply_filters( 'erp7sync_order_import_bulk_size', 25 ) ) );
	}

	/**
	 * Send order import rows to the connector a group at a time.
	 *
	 * Each order used to be its own connector job, reading the order, its lines,
	 * customer, countries, products, attributes and templates separately — about
	 * eight Odoo calls per order, all waiting on the connector's per-Odoo request
	 * rate. One request per group reads each of those once for the whole group,
	 * and the callback hands every row its own order. Rows keep their own status,
	 * retries and log lines.
	 *
	 * @param array              $rows      Reserved order_import rows.
	 * @param object             $api       Backend with import_orders_bulk().
	 * @param ERP7Sync_Api_Queue $api_queue Queue.
	 * @return array Rows still to send one at a time.
	 */
	private function dispatch_order_import_bulk( array $rows, $api, $api_queue ) {
		$size = $this->order_import_bulk_size();
		if ( $size < 2 || ! is_object( $api ) || ! is_callable( array( $api, 'import_orders_bulk' ) ) ) {
			return $rows;
		}

		$valid = array();
		foreach ( $rows as $row ) {
			$odoo_order_id = isset( $row['payload']['odoo_order_id'] ) ? absint( $row['payload']['odoo_order_id'] ) : 0;
			if ( ! $odoo_order_id ) {
				$api_queue->mark_failed( $row['id'], __( 'Invalid odoo_order_id in payload', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
				$this->decrement_order_import_remaining();
				continue;
			}
			$valid[] = array(
				'row'           => $row,
				'odoo_order_id' => $odoo_order_id,
			);
		}

		$left_over = array();
		$chunks    = array_chunk( $valid, $size );
		foreach ( $chunks as $index => $chunk ) {
			$ids     = wp_list_pluck( $chunk, 'odoo_order_id' );
			$row_ids = array();
			foreach ( $chunk as $entry ) {
				$row_ids[] = (int) $entry['row']['id'];
			}

			$result = $api->import_orders_bulk( $ids );
			if ( is_wp_error( $result ) ) {
				$error_data = $result->get_error_data();
				if ( is_array( $error_data ) && isset( $error_data['status'] ) && 404 === (int) $error_data['status'] ) {
					// A connector from before the bulk read: one order per request, and
					// do not ask again for a while.
					set_transient( 'erp7sync_order_import_bulk_unsupported', 1, HOUR_IN_SECONDS );
					$this->logger->info( erp7sync_log_text( 'Order import: the connector has no bulk order read; sending one order per request.' ), 'order-import' );
					foreach ( array_slice( $chunks, $index ) as $rest ) {
						foreach ( $rest as $entry ) {
							$left_over[] = $entry['row'];
						}
					}
					return $left_over;
				}
				foreach ( $chunk as $entry ) {
					$api_queue->release_for_retry( (int) $entry['row']['id'], (int) pow( 2, (int) $entry['row']['attempts'] + 1 ), $result->get_error_message() );
				}
				$this->logger->error( sprintf( erp7sync_log_text( 'Order import: request for %1$d order(s) failed - %2$s' ), count( $ids ), $result->get_error_message() ), 'order-import' );
				continue;
			}

			$job_id = $this->get_queued_job_id( $result );
			if ( ! $job_id ) {
				foreach ( $chunk as $entry ) {
					$left_over[] = $entry['row'];
				}
				continue;
			}
			if ( (int) $api_queue->mark_awaiting_webhook_bulk( $row_ids, $job_id ) !== count( $row_ids ) ) {
				// A partial transition would strand the rest in processing.
				foreach ( $chunk as $entry ) {
					$api_queue->release_for_retry( (int) $entry['row']['id'], (int) pow( 2, (int) $entry['row']['attempts'] + 1 ) );
				}
				continue;
			}
			foreach ( $ids as $odoo_order_id ) {
				erp7sync_log_item(
					'order-import',
					/* translators: %d: Odoo sale order id */
					sprintf( __( 'Order import STARTED: Odoo sale order %d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $odoo_order_id ),
					'started'
				);
			}
			$this->logger->info( sprintf( erp7sync_log_text( 'Asked Odoo for %d orders — waiting for their details.' ), count( $ids ) ), 'order-import' );
			$this->logger->debug( sprintf( 'Order import batch of %1$d: connector job %2$s', count( $ids ), $job_id ), 'order-import' );
		}

		return $left_over;
	}

	private function decrement_order_import_remaining() {
		$remaining = (int) get_option( 'erp7sync_order_import_remaining', 0 );
		if ( $remaining > 0 ) {
			update_option( 'erp7sync_order_import_remaining', max( 0, $remaining - 1 ) );
		}
	}

	/**
	 * Decrement order export remaining count.
	 */
	/**
	 * Orders per connector request for the export.
	 *
	 * @return int 1 while the connector has shown it has no batch route.
	 */
	private function order_export_bulk_size() {
		if ( get_transient( 'erp7sync_order_export_bulk_unsupported' ) ) {
			return 1;
		}
		return max( 1, min( 50, (int) apply_filters( 'erp7sync_order_export_bulk_size', 25 ) ) );
	}

	/**
	 * Send order export rows to the connector a batch at a time.
	 *
	 * @param array              $rows      Reserved order_export rows.
	 * @param object             $api       Backend with sync_orders_middleware_queued_bulk().
	 * @param ERP7Sync_Api_Queue $api_queue Queue.
	 * @return array Rows still to send one at a time.
	 */
	private function dispatch_order_export_bulk( array $rows, $api, $api_queue ) {
		$size = $this->order_export_bulk_size();
		if ( $size < 2 || ! is_object( $api ) || ! is_callable( array( $api, 'sync_orders_middleware_queued_bulk' ) ) ) {
			return $rows;
		}
		if ( get_option( 'erp7sync_order_export_stop', false ) ) {
			return $rows;
		}

		$erp7sync_statuses = function_exists( 'erp7sync_export_order_statuses' ) ? erp7sync_export_order_statuses() : array();
		$valid             = array();
		foreach ( $rows as $row ) {
			$order_id = isset( $row['payload']['order_id'] ) ? absint( $row['payload']['order_id'] ) : 0;
			$order    = $order_id ? wc_get_order( $order_id ) : null;
			if ( ! $order_id || ! $order || ! is_a( $order, 'WC_Order' ) ) {
				// Left to the one-order path, which reports precisely what is wrong.
				return $rows;
			}
			// The status may have changed since queueing; it is checked there too.
			if ( ! empty( $erp7sync_statuses ) && ! in_array( $order->get_status(), $erp7sync_statuses, true ) ) {
				return $rows;
			}
			// A direct export holding this order's lock must not be raced.
			if ( get_transient( 'erp7sync_order_sync_' . $order_id ) && ! erp7sync_get_order_meta( $order, '_erp7sync_order_id', true ) ) {
				return $rows;
			}
			$valid[] = array(
				'row'      => $row,
				'order'    => $order,
				'order_id' => $order_id,
			);
		}

		$left_over = array();
		$chunks    = array_chunk( $valid, $size );
		foreach ( $chunks as $index => $chunk ) {
			$orders  = wp_list_pluck( $chunk, 'order' );
			$ids     = wp_list_pluck( $chunk, 'order_id' );
			$row_ids = array();
			foreach ( $chunk as $entry ) {
				$row_ids[] = (int) $entry['row']['id'];
			}

			$erp7sync_sent     = array();
			$erp7sync_rejected = array();
			$result            = $api->sync_orders_middleware_queued_bulk( $orders, $erp7sync_sent, $erp7sync_rejected );
			if ( is_wp_error( $result ) ) {
				$error_data = $result->get_error_data();
				if ( is_array( $error_data ) && isset( $error_data['status'] ) && 404 === (int) $error_data['status'] ) {
					set_transient( 'erp7sync_order_export_bulk_unsupported', 1, HOUR_IN_SECONDS );
					$this->logger->info( erp7sync_log_text( 'Order export: the connector has no batch route; sending one order per request.' ), 'order-export' );
					foreach ( array_slice( $chunks, $index ) as $rest ) {
						foreach ( $rest as $entry ) {
							$left_over[] = $entry['row'];
						}
					}
					return $left_over;
				}
				foreach ( $chunk as $entry ) {
					$api_queue->release_for_retry( (int) $entry['row']['id'], (int) pow( 2, (int) $entry['row']['attempts'] + 1 ), $result->get_error_message() );
				}
				$this->logger->error( sprintf( erp7sync_log_text( 'Order export: batch of %1$d failed - %2$s' ), count( $ids ), $result->get_error_message() ), 'order-export' );
				continue;
			}

			$job_id = $this->get_queued_job_id( $result );
			if ( ! $job_id ) {
				foreach ( $chunk as $entry ) {
					$left_over[] = $entry['row'];
				}
				continue;
			}
			// An order whose payload could not be built never left this site, so it
			// must not wait for a reply that cannot come: it fails here with its
			// reason, exactly as the one-order path reports it. A batch of five
			// once marked all five as sent when only one had been.
			$erp7sync_sent_ids = array_map( 'absint', is_array( $erp7sync_sent ) ? $erp7sync_sent : array() );
			$row_ids           = array();
			$ids               = array();
			foreach ( $chunk as $entry ) {
				$erp7sync_order_id = (int) $entry['order_id'];
				if ( in_array( $erp7sync_order_id, $erp7sync_sent_ids, true ) ) {
					$row_ids[] = (int) $entry['row']['id'];
					$ids[]     = $erp7sync_order_id;
					continue;
				}
				$erp7sync_reason = ( isset( $erp7sync_rejected[ $erp7sync_order_id ] ) && '' !== $erp7sync_rejected[ $erp7sync_order_id ] )
					? (string) $erp7sync_rejected[ $erp7sync_order_id ]
					: __( 'The order could not be prepared for export', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				$api_queue->mark_failed( (int) $entry['row']['id'], $erp7sync_reason );
				$this->decrement_order_export_remaining();
				erp7sync_log_item(
					'order-export',
					/* translators: 1: WooCommerce order number, 2: failure reason */
					sprintf( __( 'Order export FAILED: #%1$d — %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $erp7sync_order_id, $erp7sync_reason ),
					'failed'
				);
			}
			if ( empty( $row_ids ) ) {
				continue;
			}

			if ( (int) $api_queue->mark_awaiting_webhook_bulk( $row_ids, $job_id ) !== count( $row_ids ) ) {
				foreach ( $row_ids as $erp7sync_row_id ) {
					$api_queue->release_for_retry( (int) $erp7sync_row_id, 60 );
				}
				continue;
			}
			foreach ( $ids as $order_id ) {
				erp7sync_log_item(
					'order-export',
					/* translators: %d: WooCommerce order number */
					sprintf( __( 'Order export STARTED: #%d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $order_id ),
					'started'
				);
			}
			$this->logger->info( sprintf( erp7sync_log_text( 'Sent %d orders to Odoo — waiting for Odoo to answer.' ), count( $ids ) ), 'order-export' );
			$this->logger->debug( sprintf( 'Order export batch of %1$d: connector job %2$s', count( $ids ), $job_id ), 'order-export' );
		}

		return $left_over;
	}

	private function decrement_order_export_remaining() {
		$remaining = (int) get_option( 'erp7sync_order_export_remaining', 0 );
		if ( $remaining > 0 ) {
			update_option( 'erp7sync_order_export_remaining', max( 0, $remaining - 1 ) );
		}
	}

	/**
	 * Add custom cron intervals
	 *
	 * @param array $schedules Existing cron schedules.
	 * @return array Modified schedules.
	 */
	public function add_cron_intervals( $schedules ) {
		// WP_Background_Process health-check intervals.
		//
		// The base class registers these from its own constructor, so the
		// schedule only exists on requests where the process object happens to
		// be built. On a cron request where it is not, wp_schedule_event() fails
		// with invalid_schedule: the health check never gets a next run, WP
		// treats it as permanently overdue, and it fires on EVERY tick instead
		// of every five minutes — restarting the queue it is meant to be gently
		// watching. A stale realtime-sync run from four days earlier was
		// resurrected that way for days, hammering Odoo until it returned 502s.
		//
		// Registering them here, unconditionally at plugin load, makes the
		// schedule exist whether or not the process was instantiated.
		// The dispatcher's own schedule, so the WP-Cron fallback runs at the same
		// interval Action Scheduler uses. It was pinned to every_minute, which
		// meant the filter and the default only ever affected half the stores —
		// whichever half had Action Scheduler available.
		$erp7sync_dispatcher_interval = $this->get_api_queue_dispatcher_interval();
		$schedules['erp7sync_api_queue_dispatcher'] = array(
			'interval' => $erp7sync_dispatcher_interval,
			'display'  => sprintf(
				/* translators: %d: seconds between runs */
				__( 'Every %d seconds (Odoo sync queue dispatcher)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				$erp7sync_dispatcher_interval
			),
		);

		foreach ( array(
			'wp_odoo_wc_realtime_sync_cron_interval',
			'wp_odoo_wc_order_export_cron_interval',
			'wp_odoo_wc_customer_export_cron_interval',
		) as $erp7sync_bg_interval ) {
			if ( ! isset( $schedules[ $erp7sync_bg_interval ] ) ) {
				$schedules[ $erp7sync_bg_interval ] = array(
					'interval' => 5 * MINUTE_IN_SECONDS,
					'display'  => __( 'Every 5 Minutes (background process health check)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				);
			}
		}

		// Add 5-second interval for fast API queue processing.
		if ( ! isset( $schedules['every_5_seconds'] ) ) {
			$schedules['every_5_seconds'] = array(
				'interval' => 5,
				'display'  => __( 'Every 5 Seconds', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			);
		}

		// Add 5-minute interval.
		if ( ! isset( $schedules['every_5_minutes'] ) ) {
			$schedules['every_5_minutes'] = array(
				'interval' => 300, // 5 minutes in seconds.
				'display' => __( 'Every 5 Minutes', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			);
		}

		// Add 15-minute interval.
		if ( ! isset( $schedules['every_15_minutes'] ) ) {
			$schedules['every_15_minutes'] = array(
				'interval' => 900, // 15 minutes in seconds.
				'display' => __( 'Every 15 Minutes', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			);
		}

		// Add 1-minute interval for queue worker.
		if ( ! isset( $schedules['every_minute'] ) ) {
			$schedules['every_minute'] = array(
				'interval' => 60, // 1 minute in seconds.
				'display' => __( 'Every Minute', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			);
		}

		// Add 2-hour interval for queue cleanup.
		if ( ! isset( $schedules['every_2_hours'] ) ) {
			$schedules['every_2_hours'] = array(
				'interval' => 7200, // 2 hours in seconds.
				'display' => __( 'Every 2 Hours', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			);
		}

		return $schedules;
	}

	/**
	 * Schedule cron events.
	 */
	public function schedule_events() {
		if ( ! ERP7Sync_Connection_Validator::is_connection_valid() ) {
			return;
		}

		$interval = erp7sync_get_setting( 'sync_interval', 'hourly' );
		$unified_settings = get_option( 'erp7sync_integration_settings', array() );
		do_action( 'erp7sync_schedule_pro_cron_events', $interval, $unified_settings );

		// Scheduled order export sweep: user-facing "Scheduled Export" group on the
		// Orders tab. Enabled by default; frequency setting wins over the legacy
		// global sync_interval. Reschedule when the frequency changed.
		// Defaults off — see sync_orders().
		$order_export_cron_enabled = ( $unified_settings['order_export_cron_enabled'] ?? 'no' ) === 'yes';
		$order_wc_to_odoo_enabled  = ( $unified_settings['order_wc_to_odoo_enabled'] ?? 'no' ) === 'yes';
		if ( $order_export_cron_enabled && $order_wc_to_odoo_enabled ) {
			$order_export_frequency = $unified_settings['order_export_frequency'] ?? $interval;
			// A store that saved a now-removed interval must not keep running it.
			if ( function_exists( 'erp7sync_normalize_order_export_frequency' ) ) {
				$order_export_frequency = erp7sync_normalize_order_export_frequency( $order_export_frequency );
			}
			$export_next            = wp_next_scheduled( 'erp7sync_sync_orders' );
			$export_schedule        = false;
			if ( $export_next ) {
				$crons = _get_cron_array();
				if ( $crons ) {
					foreach ( $crons as $timestamp => $cron ) {
						if ( isset( $cron['erp7sync_sync_orders'] ) ) {
							$hook_data = reset( $cron['erp7sync_sync_orders'] );
							if ( isset( $hook_data['schedule'] ) ) {
								$export_schedule = $hook_data['schedule'];
							}
							break;
						}
					}
				}
			}
			if ( ! $export_next || $export_schedule !== $order_export_frequency ) {
				wp_clear_scheduled_hook( 'erp7sync_sync_orders' );
				wp_schedule_event( erp7sync_next_schedule_start( $order_export_frequency ), $order_export_frequency, 'erp7sync_sync_orders' );
				$this->logger->info( sprintf( erp7sync_log_text( 'Scheduled order export cron with frequency: %s' ), $order_export_frequency ), 'cron' );
			}
		} else {
			wp_clear_scheduled_hook( 'erp7sync_sync_orders' );
		}

		// Schedule order import from Odoo if master (Odoo → WC) and order import are enabled.
		$order_odoo_to_wc_enabled = ( $unified_settings['order_odoo_to_wc_enabled'] ?? 'no' ) === 'yes';
		$order_import_enabled = ( $unified_settings['order_import_enabled'] ?? 'no' ) === 'yes';
		if ( $order_odoo_to_wc_enabled && $order_import_enabled ) {
			$order_import_frequency = $unified_settings['order_import_frequency'] ?? 'hourly';
			$next_scheduled = wp_next_scheduled( 'erp7sync_import_orders' );
			
			// Get current schedule to check if frequency changed
			$current_schedule = false;
			if ( $next_scheduled ) {
				$crons = _get_cron_array();
				if ( $crons ) {
					foreach ( $crons as $timestamp => $cron ) {
						if ( isset( $cron['erp7sync_import_orders'] ) ) {
							$hook_data = reset( $cron['erp7sync_import_orders'] );
							if ( isset( $hook_data['schedule'] ) ) {
								$current_schedule = $hook_data['schedule'];
							}
							break;
						}
					}
				}
			}
			
			// Reschedule if not scheduled or frequency changed
			if ( ! $next_scheduled || $current_schedule !== $order_import_frequency ) {
				wp_clear_scheduled_hook( 'erp7sync_import_orders' );
				wp_schedule_event( erp7sync_next_schedule_start( $order_import_frequency ), $order_import_frequency, 'erp7sync_import_orders' );
				$this->logger->info( sprintf( erp7sync_log_text( 'Scheduled order import cron with frequency: %s' ), $order_import_frequency ), 'cron' );
			}
		} else {
			// Unschedule if disabled
			wp_clear_scheduled_hook( 'erp7sync_import_orders' );
		}

		// Credit notes ride with the order import rather than on a clock of
		// their own — see sync_orders_import(), which calls the refund pass
		// directly. Any event left over from when this had its own schedule is
		// cleared here, so a site that upgrades stops running it twice.
		if ( wp_next_scheduled( 'erp7sync_import_refunds' ) ) {
			wp_clear_scheduled_hook( 'erp7sync_import_refunds' );
			$this->logger->info( erp7sync_log_text( 'Refund import now runs with the order import; its separate schedule has been removed.' ), 'cron' );
		}

		// DISABLED: the legacy job worker has no producers left — wp_odoo_wc_jobs,
		// _batches and _failed_jobs are all empty and every flow it could run
		// (order_import, product_import) goes through wp_odoo_api_queue now. It was
		// waking every minute, finding nothing, and logging "Queue worker started".
		// Handler and classes are left in place so this is a one-line revert.
		// if ( ! wp_next_scheduled( 'erp7sync_process_queue' ) ) {
		// 	wp_schedule_event( time(), 'every_minute', 'erp7sync_process_queue' );
		// 	$this->logger->info( erp7sync_log_text( 'Queue worker cron scheduled (every minute)' ), 'queue' );
		// }
		wp_clear_scheduled_hook( 'erp7sync_process_queue' );

		// Schedule unified API queue dispatcher (every 5 seconds) — Action Scheduler when WooCommerce is present.
		$this->schedule_api_queue_dispatcher_if_missing();

		// Schedule queue cleanup (every 2 hours) - always on; deletes records older than 2 hours
		if ( ! wp_next_scheduled( 'erp7sync_cleanup_queue' ) ) {
			wp_schedule_event( time(), 'every_2_hours', 'erp7sync_cleanup_queue' );
			$this->logger->info( erp7sync_log_text( 'Queue cleanup cron scheduled (every 2 hours)' ), 'queue' );
		}

		// Schedule API queue cleanup (every 2 hours) - deletes completed/failed API queue rows older than 2 hours
		if ( ! wp_next_scheduled( 'erp7sync_cleanup_api_queue' ) ) {
			wp_schedule_event( time(), 'every_2_hours', 'erp7sync_cleanup_api_queue' );
			$this->logger->info( erp7sync_log_text( 'API queue cleanup cron scheduled (every 2 hours)' ), 'queue' );
		}

		// Schedule log pruning (daily) — default keep 7 days.
		if ( ! wp_next_scheduled( 'erp7sync_cleanup_logs' ) ) {
			wp_schedule_event( time(), 'daily', 'erp7sync_cleanup_logs' );
			$this->logger->info( erp7sync_log_text( 'Log pruning cron scheduled (daily)' ), 'cron' );
		}

		// Auto-recovery: Check if cron has failed (only if queue classes exist)
		if ( class_exists( 'ERP7Sync_Queue' ) ) {
			$this->check_cron_health();
		}
	}

	/**
	 * Unschedule all cron events.
	 */
	public static function unschedule_events() {
		wp_clear_scheduled_hook( 'erp7sync_sync_products' );
		wp_clear_scheduled_hook( 'erp7sync_sync_orders' );
		wp_clear_scheduled_hook( 'erp7sync_sync_customers' );
		wp_clear_scheduled_hook( 'erp7sync_import_customers' );
		wp_clear_scheduled_hook( 'erp7sync_sync_stock' );
		wp_clear_scheduled_hook( 'erp7sync_sync_price' );
		wp_clear_scheduled_hook( 'erp7sync_import_orders' );
		wp_clear_scheduled_hook( 'erp7sync_process_queue' );
		wp_clear_scheduled_hook( 'erp7sync_process_api_queue_all' );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			$g = (string) apply_filters( 'erp7sync_api_queue_dispatcher_as_group', 'odoo-connector-api-queue' );
			as_unschedule_all_actions( 'erp7sync_process_api_queue_all', array(), $g );
		}
		wp_clear_scheduled_hook( 'erp7sync_cleanup_queue' );
		wp_clear_scheduled_hook( 'erp7sync_cleanup_api_queue' );
		
		// Log unscheduling (create logger instance since this is static)
		$logger = new ERP7Sync_Logger();
		$logger->info( erp7sync_log_text( 'Queue worker cron unscheduled' ), 'queue' );
	}

	/**
	 * Check cron health and auto-recover if needed
	 *
	 * Monitors the last successful worker run and ensures cron is scheduled
	 * if it has been too long since the last run.
	 *
	 * @return void
	 */
	private function check_cron_health() {
		$last_run = get_option( 'erp7sync_queue_last_run', 0 );
		$recovery_threshold = apply_filters( 'erp7sync_queue_recovery_threshold', 10 * MINUTE_IN_SECONDS ); // Default 10 minutes

		// If no last run recorded, initialize it
		if ( $last_run === 0 ) {
			update_option( 'erp7sync_queue_last_run', time() );
			return;
		}

		$time_since_last_run = time() - $last_run;

		// Check if cron is scheduled
		$cron_scheduled = wp_next_scheduled( 'erp7sync_process_queue' );

		// If cron hasn't run for too long and there are pending jobs
		if ( $time_since_last_run > $recovery_threshold ) {
			$orders_queue_size = ERP7Sync_Queue::size( 'orders' );
			$default_queue_size = ERP7Sync_Queue::size( 'default' );

			if ( $orders_queue_size > 0 || $default_queue_size > 0 ) {
				// Log warning
				$this->logger->warning(
					sprintf(
						erp7sync_log_text( 'Queue worker has not run for %d minutes. Last run: %s. Auto-recovering...' ),
						round( $time_since_last_run / 60 ),
						gmdate( 'Y-m-d H:i:s', $last_run )
					),
					'queue'
				);

				// Re-schedule cron if not scheduled
				// DISABLED with the queue-worker cron.
				// if ( ! $cron_scheduled ) {
				// 	wp_schedule_event( time() + 10, 'every_minute', 'erp7sync_process_queue' );
				// 	$this->logger->info( erp7sync_log_text( 'Queue worker cron re-scheduled due to auto-recovery' ), 'queue' );
				// }

				// Trigger cron immediately
				if ( ! defined( 'DOING_CRON' ) && ! defined( 'WP_INSTALLING' ) ) {
					spawn_cron();
					$this->logger->info( erp7sync_log_text( 'Queue worker cron triggered immediately via auto-recovery' ), 'queue' );
				}
			}
		}
	}

	/**
	 * Sync orders to Odoo.
	 */
	public function sync_orders() {
		// Order Export to Odoo - check new setting key with backward compatibility.
		$unified_settings = get_option( 'erp7sync_integration_settings', array() );
		$order_sync_enabled = ( $unified_settings['order_sync_enabled'] ?? $unified_settings['order_export_enabled'] ?? 'no' ) === 'yes';
		$order_auto_sync = ( $unified_settings['order_auto_sync'] ?? ( $order_sync_enabled ? 'yes' : 'no' ) ) === 'yes';
		// Off unless the store turns it on. A scheduled sweep that exports every
		// unsynced order of the last 30 days is not something an install should
		// start doing on its own.
		$order_export_cron_enabled = ( $unified_settings['order_export_cron_enabled'] ?? 'no' ) === 'yes';

		if ( ! $order_sync_enabled || ! $order_auto_sync || ! $order_export_cron_enabled ) {
			return;
		}

		// Check if process is already running.
		if ( erp7sync_order_export_running() ) {
			$this->logger->info( erp7sync_log_text( 'Order export already running, skipping' ), 'cron' );
			return;
		}

		// And wait for the other direction: both use the same Odoo request budget,
		// and an order import mid-flight can create the very orders this is sending.
		if ( function_exists( 'erp7sync_order_flow_busy' ) && '' !== erp7sync_order_flow_busy( ERP7Sync_Api_Queue::TYPE_ORDER_EXPORT ) ) {
			$this->logger->info( erp7sync_log_text( 'Order export postponed: an order import is still running; it will start when that finishes.' ), 'cron' );
			return;
		}

		$this->logger->info( erp7sync_log_text( 'Starting scheduled order export to Odoo' ), 'cron' );

		// Get orders to export (not yet synced under either marker family —
		// legacy-synced orders must not be re-exported as duplicates).
		$args = array(
			'limit' => 500,
			// Refunds are orders too as far as this query is concerned: without
			// a type, wc_get_orders() hands back shop_order_refund objects, which
			// the exporter rejects as "Invalid order ID". They never get a synced
			// marker either, so every refund in the store came back on every
			// sweep, erroring forever.
			'type'  => 'shop_order',
			// Default look-back, replaced below when the admin has set a window.
			'date_created' => '>' . strtotime( '-30 days' ),
			'meta_query' => array(
				'relation' => 'AND',
				array(
					'key' => '_erp7sync_synced',
					'compare' => 'NOT EXISTS',
				),
				array(
					'key' => '_odoo_synced',
					'compare' => 'NOT EXISTS',
				),
				array(
					'key' => '_odoo_order_id',
					'compare' => 'NOT EXISTS',
				),
			),
		);

		// Honour the configured sync window. wc_get_orders takes a date_created
		// string: '>=X' for an open start, '>=X...<=Y' for a range. Set, it
		// REPLACES the 30-day look-back rather than narrowing it — an admin who
		// asks for orders since 1 September means since then, not "since then,
		// but only if also within the last month".
		$erp7sync_window = function_exists( 'erp7sync_order_sync_date_window' )
			? erp7sync_order_sync_date_window( 'export' )
			: array( 'from_ts' => null, 'to_ts' => null );
		if ( null !== $erp7sync_window['from_ts'] || null !== $erp7sync_window['to_ts'] ) {
			if ( null !== $erp7sync_window['from_ts'] && null !== $erp7sync_window['to_ts'] ) {
				$args['date_created'] = $erp7sync_window['from_ts'] . '...' . $erp7sync_window['to_ts'];
			} elseif ( null !== $erp7sync_window['from_ts'] ) {
				$args['date_created'] = '>=' . $erp7sync_window['from_ts'];
			} else {
				$args['date_created'] = '<=' . $erp7sync_window['to_ts'];
			}
			$this->logger->debug( sprintf( 'Order export: date window applied (%s)', $args['date_created'] ), 'order' );
		}

		$orders = wc_get_orders( $args );
		$order_ids = array_map(
			function ( $order ) {
				return $order->get_id();
			},
			$orders
		);

		if ( empty( $order_ids ) ) {
			$this->logger->info( erp7sync_log_text( 'No orders found to export to Odoo' ), 'cron' );
			return;
		}

		// Free plan: cap the batch at the remaining monthly allowance — the
		// overflow would only be rejected by the service. Fails open when the
		// quota is unknown; paid stores are never capped.
		$batch_total   = count( $order_ids );
		$quota_skipped = 0;
		$quota_cap     = function_exists( 'erp7sync_get_quota_remaining' ) ? erp7sync_get_quota_remaining( 'orders' ) : null;
		if ( null !== $quota_cap && $batch_total > $quota_cap ) {
			if ( 0 === $quota_cap ) {
				$this->logger->warning( sprintf( erp7sync_log_text( 'Scheduled order export skipped: monthly free order sync limit reached (%d orders waiting).' ), $batch_total ), 'cron' );
				return;
			}
			$order_ids     = array_slice( $order_ids, 0, $quota_cap );
			$quota_skipped = $batch_total - $quota_cap;
			$this->logger->warning( sprintf( erp7sync_log_text( 'Scheduled order export capped at %1$d of %2$d orders (free plan limit; %3$d skipped).' ), count( $order_ids ), $batch_total, $quota_skipped ), 'cron' );
		}

		// Queue orders for background export.
		$processor = new ERP7Sync_Order_Export();

		foreach ( $order_ids as $order_id ) {
			$processor->push_to_queue( $order_id );
		}

		$processor->save()->dispatch();

		// Update status.
		erp7sync_set_order_export_running( true );
		update_option( 'erp7sync_order_export_count', count( $order_ids ) );
		update_option( 'erp7sync_order_export_remaining', count( $order_ids ) );
		// These orders are counted; one queued again live must not be counted twice.
		update_option( 'erp7sync_order_export_counted_ids', array_map( 'intval', array_values( $order_ids ) ), false );
		// Its own count from 0, as the manual export starts: otherwise every
		// order the connector queue exported since the last run is counted in.
		update_option( 'erp7sync_order_export_successful', 0 );
		update_option( 'erp7sync_order_export_batch_total', $batch_total );
		update_option( 'erp7sync_order_export_quota_skipped', $quota_skipped );

		$this->logger->info(
			sprintf( erp7sync_log_text( 'Queued %d orders for export to Odoo' ), count( $order_ids ) ),
			'cron'
		);
	}

	/**
	 * Import orders from Odoo (cron job).
	 * Fetches only new orders since last sync date.
	 */
	public function sync_orders_import() {
		$unified_settings = get_option( 'erp7sync_integration_settings', array() );
		$order_odoo_to_wc_enabled = ( $unified_settings['order_odoo_to_wc_enabled'] ?? 'no' ) === 'yes';
		if ( ! $order_odoo_to_wc_enabled ) {
			$this->logger->info( erp7sync_log_text( 'Order import is disabled (Odoo → WooCommerce master setting is off)' ), 'cron' );
			return;
		}
		$order_import_enabled = ( $unified_settings['order_import_enabled'] ?? 'no' ) === 'yes';
		
		if ( ! $order_import_enabled ) {
			$this->logger->info( erp7sync_log_text( 'Order import is disabled, skipping cron' ), 'cron' );
			return;
		}

		// Check if process is already running.
		$lock_key = 'erp7sync_order_import_cron_running';
		if ( get_transient( $lock_key ) ) {
			$this->logger->info( erp7sync_log_text( 'Order import cron already running, skipping' ), 'cron' );
			return;
		}

		// And wait for the other direction. Switching the import on while an
		// export was running started 8,730 imports beside it, and both crawled.
		if ( function_exists( 'erp7sync_order_flow_busy' ) && '' !== erp7sync_order_flow_busy( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT ) ) {
			$this->logger->info( erp7sync_log_text( 'Order import postponed: an order export is still running; it will start when that finishes.' ), 'cron' );
			return;
		}

		// Credit notes come back with the orders, on this schedule rather than
		// one of their own. A refund is a change to an order, so "import orders
		// from Odoo" is the thing a merchant turns on when they want it, and a
		// second clock for it was a second thing to configure and a second thing
		// to be silently not running.
		//
		// Before the enqueue below, not after: that enqueue makes
		// erp7sync_order_flow_busy() report order-import work, and the refund
		// pass would then stand down on every tick that had anything to do. The
		// credit notes it finds attach to orders already in WooCommerce; orders
		// arriving on this tick get theirs on the next one.
		if ( get_option( 'erp7sync_import_refunds', false ) ) {
			$this->sync_refunds_import( true );
		}

		// Set lock (expires in 30 minutes to prevent stuck locks)
		set_transient( $lock_key, true, 30 * MINUTE_IN_SECONDS );

		try {
			$this->logger->info( erp7sync_log_text( 'Starting scheduled order import from Odoo' ), 'cron' );

			// Check API URL is configured
			$api_url = erp7sync_get_setting( 'api_url', '' );
			if ( empty( $api_url ) ) {
				$this->logger->error( erp7sync_log_text( 'Order import cron: API URL is not configured' ), 'cron' );
				delete_transient( $lock_key );
				return;
			}

			$api = new ERP7Sync_API();

			// Get last sync date (stored as timestamp or datetime string)
			$last_sync_date = get_option( 'erp7sync_order_import_last_sync_date', '' );
			$last_sync_order_id = get_option( 'erp7sync_order_import_last_sync_order_id', 0 );

			// Build conditions for fetching orders
			// Fetch orders with multiple states: cancel, draft, sale, sent
			$conditions = array(
				array( 'state', 'in', array( 'cancel', 'done', 'draft', 'sale', 'sent' ) ),
			);

			// Add date filter if we have last sync date
			if ( ! empty( $last_sync_date ) ) {
				// Convert to Odoo datetime format (YYYY-MM-DD HH:MM:SS)
				if ( is_numeric( $last_sync_date ) ) {
					$last_sync_datetime = gmdate( 'Y-m-d H:i:s', $last_sync_date );
				} else {
					$last_sync_datetime = $last_sync_date;
				}
				
				// Fetch orders created/updated after last sync date
				// Using date_order (order date) or write_date (last modification date)
				// Odoo domain format: ['|', ('date_order', '>=', date), ('write_date', '>=', date)]
				$conditions[] = '|';
				$conditions[] = array( 'date_order', '>=', $last_sync_datetime );
				$conditions[] = array( 'write_date', '>=', $last_sync_datetime );
				
				$this->logger->info( sprintf( erp7sync_log_text( 'Order import cron: Fetching orders after %s' ), $last_sync_datetime ), 'cron' );
			} else {
				// First run: fetch orders from last 7 days to avoid importing too many at once
				$seven_days_ago = gmdate( 'Y-m-d H:i:s', strtotime( '-7 days' ) );
				$conditions[] = '|';
				$conditions[] = array( 'date_order', '>=', $seven_days_ago );
				$conditions[] = array( 'write_date', '>=', $seven_days_ago );
				
				$this->logger->info( sprintf( erp7sync_log_text( 'Order import cron: First run - fetching orders from last 7 days (after %s)' ), $seven_days_ago ), 'cron' );
			}

			// Constrain to the configured sync window.
			//
			// Added as plain AND conditions on date_order, alongside whatever
			// incremental filter was chosen above: the incremental one answers
			// "what changed since we last looked", this one answers "what is the
			// admin willing to import at all". A store going live on 1 September
			// does not want three years of history the first time the cron runs.
			//
			// Only date_order is bounded, not write_date: an old order edited
			// yesterday is still an old order, and importing it because someone
			// touched it in Odoo is exactly what the setting exists to prevent.
			$erp7sync_window = function_exists( 'erp7sync_order_sync_date_window' )
				? erp7sync_order_sync_date_window( 'import' )
				: array( 'from' => null, 'to' => null );
			if ( ! empty( $erp7sync_window['from'] ) ) {
				$conditions[] = array( 'date_order', '>=', $erp7sync_window['from'] );
			}
			if ( ! empty( $erp7sync_window['to'] ) ) {
				$conditions[] = array( 'date_order', '<=', $erp7sync_window['to'] );
			}
			if ( ! empty( $erp7sync_window['from'] ) || ! empty( $erp7sync_window['to'] ) ) {
				$this->logger->info( sprintf(
					erp7sync_log_text( 'Order import: restricted to the configured window (%s .. %s)' ),
					$erp7sync_window['from'] ? $erp7sync_window['from'] : 'any',
					$erp7sync_window['to'] ? $erp7sync_window['to'] : 'any'
				), 'cron' );
			}

			// Get batch size from settings
			$batch_size = isset( $unified_settings['order_import_batch_size'] ) ? absint( $unified_settings['order_import_batch_size'] ) : 50;
			if ( $batch_size > 100 ) {
				$batch_size = 100; // Limit to 100 for cron jobs
			}
			if ( $batch_size < 1 ) {
				$batch_size = 50;
			}

			// Fetch order IDs from Odoo
			$order_ids = array();
			if ( method_exists( $api, 'get_sale_order_ids_for_import' ) ) {
				$order_ids = $api->get_sale_order_ids_for_import( $conditions, $batch_size, 0 );
			} else {
				// Fallback: use search_records
				$order_records = $api->search_records( 'sale.order', $conditions, $batch_size, 0 );
				if ( ! is_wp_error( $order_records ) && is_array( $order_records ) ) {
					foreach ( $order_records as $record ) {
						if ( is_array( $record ) && isset( $record['id'] ) ) {
							$order_ids[] = absint( $record['id'] );
						} elseif ( is_numeric( $record ) ) {
							$order_ids[] = absint( $record );
						}
					}
				}
			}

			if ( is_wp_error( $order_ids ) ) {
				$this->logger->error( sprintf( erp7sync_log_text( 'Order import cron: Failed to fetch order IDs: %s' ), $order_ids->get_error_message() ), 'cron' );
				delete_transient( $lock_key );
				return;
			}

			if ( empty( $order_ids ) || ! is_array( $order_ids ) ) {
				$this->logger->info( erp7sync_log_text( 'Order import cron: No new orders found to import' ), 'cron' );
				delete_transient( $lock_key );
				return;
			}

			// Extract IDs if they're in array format
			$extracted_order_ids = array();
			foreach ( $order_ids as $order_id ) {
				if ( is_array( $order_id ) ) {
					$id = isset( $order_id[0] ) ? absint( $order_id[0] ) : ( isset( $order_id['id'] ) ? absint( $order_id['id'] ) : 0 );
					if ( $id > 0 ) {
						$extracted_order_ids[] = $id;
					}
				} elseif ( is_numeric( $order_id ) ) {
					$extracted_order_ids[] = absint( $order_id );
				}
			}

			if ( empty( $extracted_order_ids ) ) {
				$this->logger->info( erp7sync_log_text( 'Order import cron: No valid order IDs found' ), 'cron' );
				delete_transient( $lock_key );
				return;
			}

			// Free plan: cap at the remaining order allowance (fail open when unknown).
			$erp7sync_oi_cron_total = count( $extracted_order_ids );
			$erp7sync_oi_cron_cap   = function_exists( 'erp7sync_get_quota_remaining' ) ? erp7sync_get_quota_remaining( 'orders' ) : null;
			if ( null !== $erp7sync_oi_cron_cap && $erp7sync_oi_cron_total > $erp7sync_oi_cron_cap ) {
				if ( 0 === $erp7sync_oi_cron_cap ) {
					$this->logger->warning( sprintf( erp7sync_log_text( 'Order import cron skipped: monthly free order sync limit reached (%d orders waiting).' ), $erp7sync_oi_cron_total ), 'cron' );
					delete_transient( $lock_key );
					return;
				}
				$extracted_order_ids = array_slice( $extracted_order_ids, 0, $erp7sync_oi_cron_cap );
				$this->logger->warning( sprintf( erp7sync_log_text( 'Order import cron capped at %1$d of %2$d orders (free plan limit).' ), count( $extracted_order_ids ), $erp7sync_oi_cron_total ), 'cron' );
			}
			update_option( 'erp7sync_order_import_batch_total', $erp7sync_oi_cron_total );
			update_option( 'erp7sync_order_import_quota_skipped', max( 0, $erp7sync_oi_cron_total - count( $extracted_order_ids ) ) );

			$this->logger->info( sprintf( erp7sync_log_text( 'Order import cron: Found %d orders to queue' ), count( $extracted_order_ids ) ), 'cron' );

			// Current approach: enqueue into API queue (wp_odoo_api_queue) so middleware_job_id/webhook flow works.
			if ( ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
				$this->logger->error( erp7sync_log_text( 'Order import cron: ERP7Sync_Api_Queue class not found' ), 'cron' );
				delete_transient( $lock_key );
				return;
			}
			$api_queue = new ERP7Sync_Api_Queue();
			// Mirror product import approach: clear completed/failed rows before enqueuing new order import batch.
			if ( method_exists( $api_queue, 'delete_completed_and_failed_for_type' ) ) {
				$cleared = $api_queue->delete_completed_and_failed_for_type( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT );
				if ( $cleared ) {
					$this->logger->info(
						sprintf(
							erp7sync_log_text( 'Order import cron: removed %d completed/failed queue row(s) before new batch.' ),
							(int) $cleared
						),
						'cron'
					);
				}
			}
			$enqueued  = 0;
			foreach ( $extracted_order_ids as $odoo_order_id ) {
				$odoo_order_id = absint( $odoo_order_id );
				if ( $odoo_order_id <= 0 ) {
					continue;
				}
				if ( false !== $api_queue->enqueue( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT, array( 'odoo_order_id' => $odoo_order_id ) ) ) {
					$enqueued++;
				}
			}

			// Kick the unified dispatcher so the first batch starts quickly.
			if ( $enqueued > 0 && method_exists( $this, 'schedule_api_queue_all' ) ) {
				$this->schedule_api_queue_all( 5 );
			}

			$this->logger->info( sprintf( erp7sync_log_text( 'Order import cron: Enqueued %d orders into API queue. Dispatcher will process them.' ), $enqueued ), 'cron' );

		} catch ( Throwable $e ) {
			// Throwable: an Error here (a class the context never loaded, a
			// WP_Error read as an array) used to leave the run with no log line at
			// all, which is the one thing that makes these reports unanswerable.
			$this->logger->error( sprintf( erp7sync_log_text( 'Order import cron: Exception - %s (File: %s, Line: %d)' ), $e->getMessage(), $e->getFile(), $e->getLine() ), 'cron' );
		} finally {
			// Always remove lock
			delete_transient( $lock_key );
		}
	}

	/**
	 * Clean up old queue records
	 * Deletes completed jobs, failed jobs, and completed batches older than configured time
	 *
	 * @return void
	 */
	public function cleanup_old_queue_records() {
		// Requeue API queue rows stuck in "processing" (WP fatal/timeout recovery).
		if ( class_exists( 'ERP7Sync_Api_Queue' ) ) {
			$api_queue = new ERP7Sync_Api_Queue();
			$requeued  = $api_queue->requeue_stale_processing( 15, null );
			if ( ! empty( $requeued['requeued'] ) || ! empty( $requeued['failed'] ) ) {
				$this->logger->warning(
					sprintf(
						erp7sync_log_text( 'API queue recovery: requeued %d stale processing rows, marked %d as failed (cutoff: 15 minutes)' ),
						(int) ( $requeued['requeued'] ?? 0 ),
						(int) ( $requeued['failed'] ?? 0 )
					),
					'queue'
				);
				// Kick dispatcher so recovered rows get processed quickly.
				if ( method_exists( $this, 'schedule_api_queue_all' ) ) {
					$this->schedule_api_queue_all( 5 );
				}
			}
		}

		// Fixed: delete records older than 2 hours (no settings UI)
		$cleanup_hours = 2;

		$cutoff_time = time() - ( $cleanup_hours * HOUR_IN_SECONDS );
		$cutoff_date = gmdate( 'Y-m-d H:i:s', $cutoff_time );

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Queue cleanup deletes stale rows from custom tables.

		$deleted_count = 0;

		// Delete old pending jobs (stuck jobs that were never processed)
		// These are jobs that are old but never got reserved (stuck in queue)
		$jobs_table = esc_sql( erp7sync_db_table( 'odoo_wc_jobs' ) );
		$deleted_jobs = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM `{$jobs_table}` WHERE reserved_at IS NULL AND created_at < %s",
				$cutoff_date
			)
		);
		if ( $deleted_jobs !== false ) {
			$deleted_count += $deleted_jobs;
		}

		// Recover stuck reserved jobs (worker crashed or timed out mid-job) instead of
		// silently deleting them: release for retry, or dead-letter after too many attempts.
		// Cutoff uses current_time() to match the local-time timestamps the queue writes.
		$failed_table = esc_sql( erp7sync_db_table( 'odoo_wc_failed_jobs' ) );
		$stale_cutoff = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - ( 30 * MINUTE_IN_SECONDS ) );
		$stale_jobs   = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, job_class, payload, queue, attempts FROM `{$jobs_table}` WHERE reserved_at IS NOT NULL AND reserved_at < %s",
				$stale_cutoff
			),
			ARRAY_A
		);

		$released      = 0;
		$dead_lettered = 0;
		foreach ( $stale_jobs as $stale_job ) {
			if ( (int) $stale_job['attempts'] >= 3 ) {
				$wpdb->insert(
					$failed_table,
					array(
						'job_class' => $stale_job['job_class'],
						'payload'   => $stale_job['payload'],
						'queue'     => $stale_job['queue'],
						'exception' => 'Abandoned: reservation stale for over 30 minutes (worker crash or timeout).',
						'failed_at' => current_time( 'mysql' ),
					),
					array( '%s', '%s', '%s', '%s', '%s' )
				);
				$wpdb->delete( $jobs_table, array( 'id' => (int) $stale_job['id'] ), array( '%d' ) );
				$dead_lettered++;
			} else {
				$wpdb->update(
					$jobs_table,
					array(
						'reserved_at'  => null,
						'available_at' => current_time( 'mysql' ),
						'attempts'     => (int) $stale_job['attempts'] + 1,
					),
					array( 'id' => (int) $stale_job['id'] ),
					array( '%s', '%s', '%d' ),
					array( '%d' )
				);
				$released++;
			}
		}

		if ( $released > 0 || $dead_lettered > 0 ) {
			$this->logger->warning(
				sprintf( erp7sync_log_text( 'Queue recovery: released %d stale reserved jobs for retry, dead-lettered %d to failed jobs' ), $released, $dead_lettered ),
				'queue'
			);
		}

		// Delete failed jobs older than cutoff
		$deleted_failed = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM `{$failed_table}` WHERE failed_at < %s",
				$cutoff_date
			)
		);
		if ( $deleted_failed !== false ) {
			$deleted_count += $deleted_failed;
		}

		// Delete completed batches older than cutoff (only if all jobs are completed/failed),
		// plus any batch older than 24 hours regardless — reaped jobs can leave counters
		// stuck above zero, and those rows would otherwise linger forever.
		$batches_table = esc_sql( erp7sync_db_table( 'odoo_wc_batches' ) );
		$batch_hard_cutoff = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - DAY_IN_SECONDS );
		$deleted_batches = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM `{$batches_table}` WHERE ( pending_jobs = 0 AND created_at < %s ) OR created_at < %s",
				$cutoff_date,
				$batch_hard_cutoff
			)
		);
		if ( $deleted_batches !== false ) {
			$deleted_count += $deleted_batches;
		}

		if ( $deleted_count > 0 ) {
			$this->logger->info(
				sprintf(
					erp7sync_log_text( 'Queue cleanup: Deleted %d old records (pending/stuck jobs: %d, failed: %d, batches: %d) older than %d hours' ),
					$deleted_count,
					$deleted_jobs !== false ? $deleted_jobs : 0,
					$deleted_failed !== false ? $deleted_failed : 0,
					$deleted_batches !== false ? $deleted_batches : 0,
					$cleanup_hours
				),
				'queue'
			);
		} else {
			$this->logger->debug(
				sprintf( 'Queue cleanup: No records found older than %d hours', $cleanup_hours ),
				'queue'
			);
		}

		// phpcs:enable
	}

	/**
	 * Prune old rows from the odoo_logs table (daily cron).
	 *
	 * @return void
	 */
	public function cleanup_old_logs() {
		$days = (int) apply_filters( 'erp7sync_log_retention_days', 7 );
		if ( $days < 1 ) {
			$days = 7;
		}
		$deleted = $this->logger->clear_old_logs( $days );
		if ( $deleted ) {
			$this->logger->info(
				sprintf( erp7sync_log_text( 'Log pruning: deleted %d log entries older than %d days' ), (int) $deleted, $days ),
				'cron'
			);
		}
	}

	/**
	 * Import credit notes raised in Odoo as WooCommerce refunds.
	 *
	 * Runs on its own schedule, set by "Refund Sync Frequency" on the Import
	 * tab — the setting that existed for a long time with nothing behind it.
	 *
	 * @return void
	 */
	/**
	 * Import Odoo credit notes as WooCommerce refunds.
	 *
	 * Runs as part of the scheduled order import rather than on a clock of its
	 * own — see sync_orders_import(). Still a separate method because the button
	 * on the Orders tab calls the same work, and because the two have different
	 * ideas of what counts as "busy".
	 *
	 * @param bool $within_order_import True when called from the order import
	 *                                  tick, which tolerates its own queue rows.
	 * @return void
	 */
	public function sync_refunds_import( $within_order_import = false ) {
		if ( ! function_exists( 'erp7sync_import_odoo_credit_notes' ) ) {
			return;
		}

		// One order flow at a time, as everywhere else: an import that runs
		// beside an export competes for the same Odoo request budget.
		//
		// Called from the order import tick, order-import rows are this run's
		// own work and not a reason to stand down — without the exemption the
		// refund pass would postpone on every tick that enqueued anything,
		// which is every tick that had something to do.
		$erp7sync_except = $within_order_import && class_exists( 'ERP7Sync_Api_Queue' )
			? ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT
			: '';
		if ( function_exists( 'erp7sync_order_flow_busy' ) && '' !== erp7sync_order_flow_busy( $erp7sync_except ) ) {
			$this->logger->info( erp7sync_log_text( 'Refund import postponed: another order sync is running.' ), 'cron' );
			return;
		}

		$lock = 'erp7sync_refund_import_running';
		if ( get_transient( $lock ) ) {
			return;
		}
		set_transient( $lock, true, 10 * MINUTE_IN_SECONDS );

		try {
			$result = erp7sync_import_odoo_credit_notes( 25 );
			// Recorded for both paths, or the "last run" shown beside the button
			// would only ever reflect manual runs and read as "never ran" on a
			// site where the cron is working perfectly well.
			update_option( 'erp7sync_import_refunds_last_run', time(), false );
			if ( ! empty( $result['imported'] ) || ! empty( $result['failed'] ) ) {
				$this->logger->info( sprintf( erp7sync_log_text( 'Refund import: %s' ), $result['message'] ), 'cron' );
			}
		} catch ( Throwable $e ) {
			// Also releases the lock below: an Error escaping here skipped the
			// delete_transient() and wedged refund import until it expired.
			$this->logger->error( sprintf( erp7sync_log_text( 'Refund import failed: %s' ), $e->getMessage() ), 'cron' );
		}

		delete_transient( $lock );
	}

	/**
	 * Clean up old API queue records (wp_odoo_api_queue).
	 *
	 * Deletes completed/failed rows older than 2 hours, except those of a sync
	 * that is still running: the progress widget counts a run by its rows.
	 *
	 * @return void
	 */
	public function cleanup_old_api_queue_records() {
		if ( ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
			return;
		}
		$api_queue = new ERP7Sync_Api_Queue();
		$running   = function_exists( 'erp7sync_running_queue_types' ) ? erp7sync_running_queue_types() : array();
		$deleted   = $api_queue->delete_old_processed( 2, $running );
		if ( $deleted > 0 ) {
			$this->logger->info( sprintf( erp7sync_log_text( 'API queue cleanup: deleted %d completed/failed rows older than 2 hours' ), $deleted ), 'queue' );
		}
	}

	/**
	 * Check and disable crons if connection is invalid.
	 */
	public function check_and_disable_crons_if_needed() {
		if ( ! ERP7Sync_Connection_Validator::is_connection_valid() ) {
			self::unschedule_events();
		}
	}

	/**
	 * Resolve queue rows whose callback never arrived.
	 *
	 * A row parks in awaiting_webhook when the middleware accepts its job, and
	 * the callback normally moves it on within seconds. When that callback dies
	 * — a fatal on the store during delivery, a WAF, a connector restart — the
	 * row used to wait forever, and the store owner saw a sync that simply never
	 * finished. Every delivery bug found so far (the plain-permalink 404s, the
	 * nonce mismatch, the fatal-erroring store) was a different way for that to
	 * happen; this catches the class rather than the instances.
	 *
	 * For each stale row the connector is asked what became of the job:
	 *
	 *  - still running        -> leave the row alone
	 *  - its callback could not reach this site -> apply the result the
	 *    connector hands back, as if the callback had arrived (a site behind a
	 *    login or a firewall gets its results this way, a few minutes late)
	 *  - its callback is still being tried -> leave the row alone
	 *  - failed               -> mark the row failed with the connector's reason
	 *  - finished or vanished -> release the row for retry; the request is
	 *    re-sent, which is safe because every import and export path matches
	 *    before it creates. release_for_retry() counts the attempt, so a row
	 *    that keeps losing its callback becomes a visible failure at
	 *    max_attempts instead of retrying forever.
	 *
	 * Throttled to one pass per five minutes, and each pass touches at most ten
	 * rows more than five minutes old — on a healthy store this is one indexed
	 * query that returns nothing.
	 *
	 * @return void
	 */
	private function sweep_stale_awaiting_webhook() {
		if ( get_transient( 'erp7sync_awaiting_sweep_ran' ) ) {
			return;
		}

		if ( ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
			return;
		}
		$api_queue = new ERP7Sync_Api_Queue();
		if ( ! method_exists( $api_queue, 'stale_awaiting_webhook' ) ) {
			return;
		}

		// Recover in proportion to the damage.
		//
		// A trickle of ten rows every five minutes is right for the occasional
		// lost callback, and far too slow for the case that actually matters: a
		// store that was unreachable for a while and now has a hundred rows
		// stranded. Those rows also hold the dispatcher's in-flight budget, so
		// until they clear NOTHING new is sent — the sync stops dead, and at ten
		// per five minutes a hundred stuck rows means the best part of an hour
		// of doing nothing.
		//
		// So: size the sweep to the backlog, and come back sooner while it is
		// large. Each row still costs one cheap job-status GET.
		$erp7sync_stuck = method_exists( $api_queue, 'count_all_by_status' )
			? (int) $api_queue->count_all_by_status( ERP7Sync_Api_Queue::STATUS_AWAITING_WEBHOOK )
			: 0;
		$erp7sync_big   = $erp7sync_stuck > 25;
		$erp7sync_limit = (int) apply_filters(
			'erp7sync_awaiting_sweep_limit',
			$erp7sync_big ? 50 : 10,
			$erp7sync_stuck
		);
		$erp7sync_wait  = (int) apply_filters(
			'erp7sync_awaiting_sweep_interval',
			$erp7sync_big ? MINUTE_IN_SECONDS : 5 * MINUTE_IN_SECONDS,
			$erp7sync_stuck
		);
		set_transient( 'erp7sync_awaiting_sweep_ran', 1, max( 30, $erp7sync_wait ) );

		$rows = $api_queue->stale_awaiting_webhook( 5 * MINUTE_IN_SECONDS, max( 1, $erp7sync_limit ) );
		if ( empty( $rows ) ) {
			delete_option( 'erp7sync_connector_stalled' );
			return;
		}

		$backend = null;
		if ( class_exists( 'ERP7Sync_API' ) ) {
			$api     = new ERP7Sync_API();
			$backend = method_exists( $api, 'get_backend' ) ? $api->get_backend() : null;
		}
		if ( ! $backend || ! method_exists( $backend, 'get_middleware_job' ) ) {
			return;
		}

		// Jobs the connector accepted but has not started. A short wait is a
		// queue doing its job; half an hour means nothing is taking jobs off it
		// (QA, 23 Oct: the connector's worker was not running, and Import
		// Products sat at 0% with nothing in the log).
		$erp7sync_stall_after = (int) apply_filters( 'erp7sync_connector_stall_after', 30 * MINUTE_IN_SECONDS );
		$erp7sync_now         = strtotime( current_time( 'mysql' ) );
		$erp7sync_stalled     = array();
		$erp7sync_checked     = 0;

		// A batched job covers several rows; its result is applied once.
		$erp7sync_applied = array();

		foreach ( $rows as $row ) {
			$row_id = (int) $row['id'];
			$job_id = isset( $row['middleware_job_id'] ) ? trim( (string) $row['middleware_job_id'] ) : '';
			if ( '' !== $job_id && isset( $erp7sync_applied[ $job_id ] ) ) {
				continue;
			}

			// No job id means the send itself never completed; re-sending is the
			// only way forward.
			if ( '' === $job_id ) {
				$api_queue->release_for_retry( $row_id, 60, 'awaiting_webhook with no job id' );
				continue;
			}

			$status = $backend->get_middleware_job( $job_id );

			// Could not reach the connector: leave the row exactly as it is and
			// let a later sweep ask again. Guessing here would turn an outage
			// into data decisions.
			if ( is_wp_error( $status ) ) {
				$this->logger->debug(
					sprintf( 'Awaiting sweep: could not check job %s (%s); leaving row %d for the next pass', $job_id, $status->get_error_message(), $row_id ),
					'queue'
				);
				continue;
			}

			$state = isset( $status['state'] ) ? $status['state'] : '';
			++$erp7sync_checked;

			if ( in_array( $state, array( 'active', 'waiting', 'delayed', 'paused', 'prioritized', 'waiting-children' ), true ) ) {
				// Still queued or running, so the row stays as it is: re-sending a
				// job that is only waiting would queue it twice. One that has
				// waited too long without starting is said out loud below.
				$erp7sync_since = isset( $row['reserved_at'] ) ? strtotime( (string) $row['reserved_at'] ) : false;
				if ( 'active' !== $state && $erp7sync_since && ( $erp7sync_now - $erp7sync_since ) >= $erp7sync_stall_after ) {
					$erp7sync_stalled[] = array(
						'type'  => (string) $row['type'],
						'since' => (int) $erp7sync_since,
						'state' => $state,
					);
				}
				continue;
			}

			if ( 'completed' === $state || 'failed' === $state ) {
				if ( $this->apply_undelivered_callback( $job_id, $status ) ) {
					$erp7sync_applied[ $job_id ] = true;
					$this->logger->info(
						sprintf( erp7sync_log_text( 'Awaiting sweep: the result of job %s could not be delivered to this site, so it was fetched from the connector and applied (row %d)' ), $job_id, $row_id ),
						'queue'
					);
					continue;
				}
				// The connector is still trying to deliver it: re-sending now would
				// do the work twice. The next pass looks again.
				$erp7sync_cb_state = isset( $status['callback']['state'] ) ? (string) $status['callback']['state'] : '';
				if ( in_array( $erp7sync_cb_state, array( 'active', 'waiting', 'delayed', 'paused', 'prioritized', 'waiting-children' ), true ) ) {
					continue;
				}
			}

			if ( 'failed' === $state ) {
				$reason = '' !== $status['failed_reason']
					? $status['failed_reason']
					: __( 'The connector reported this job as failed.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				$api_queue->mark_failed( $row_id, sanitize_text_field( $reason ) );
				$this->logger->warning(
					sprintf( erp7sync_log_text( 'Awaiting sweep: job %s failed on the connector — %s (row %d)' ), $job_id, $reason, $row_id ),
					'queue'
				);
				continue;
			}

			// completed (callback produced but lost) or not_found (job expired
			// before anyone asked). Either way the result is not coming;
			// re-sending is idempotent and bounded by max_attempts.
			$api_queue->release_for_retry(
				$row_id,
				60,
				sprintf( 'callback never arrived (connector state: %s)', '' !== $state ? $state : 'unknown' )
			);
			$this->logger->info(
				sprintf( erp7sync_log_text( 'Awaiting sweep: job %s ended as "%s" but its callback never arrived; row %d re-queued' ), $job_id, $state, $row_id ),
				'queue'
			);
		}

		$this->record_connector_stall( $erp7sync_stalled, $erp7sync_checked, $erp7sync_now );
	}

	/**
	 * Apply a result the connector could not deliver to this site.
	 *
	 * Results normally arrive as a POST from the connector. A site behind a
	 * staging login, a firewall or a broken /wp-json/ never receives it: an
	 * import sat at "0 of 3" while every Odoo call succeeded, and this sweep
	 * re-sent it until it gave up. A connector that has given up delivering
	 * hands the body back with the job's status, asked for with this site's
	 * own token, and it goes through the same handler as the POST would have.
	 *
	 * Only once delivery has failed for good, so a callback still on its way
	 * is never applied twice, and only for the job this row is waiting on.
	 *
	 * @param string $job_id Connector job id the row holds.
	 * @param array  $status get_middleware_job() answer.
	 * @return bool True when the result was applied.
	 */
	private function apply_undelivered_callback( $job_id, array $status ) {
		$callback = isset( $status['callback'] ) && is_array( $status['callback'] ) ? $status['callback'] : array();
		$body     = isset( $callback['body'] ) && is_array( $callback['body'] ) ? $callback['body'] : null;
		if ( 'failed' !== ( isset( $callback['state'] ) ? $callback['state'] : '' ) || null === $body ) {
			return false;
		}
		$body_job = isset( $body['job_id'] ) ? (string) $body['job_id'] : '';
		if ( '' === $body_job || $body_job !== (string) $job_id || ! function_exists( 'erp7sync_handle_order_sync_webhook' ) ) {
			return false;
		}
		$secret = function_exists( 'erp7sync_ensure_order_sync_webhook_secret' )
			? erp7sync_ensure_order_sync_webhook_secret()
			: (string) get_option( 'erp7sync_order_sync_webhook_secret', '' );
		if ( '' === $secret ) {
			return false;
		}

		$this->warn_callbacks_blocked( isset( $callback['failed_reason'] ) ? (string) $callback['failed_reason'] : '' );

		$request = new WP_REST_Request( 'POST', '/odoo-connector/v1/order-sync-callback' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_header( 'X-Odoo-Webhook-Secret', $secret );
		$request->set_body( wp_json_encode( $body ) );
		$response = erp7sync_handle_order_sync_webhook( $request );
		$code     = $response instanceof WP_REST_Response ? (int) $response->get_status() : 500;
		return $code >= 200 && $code < 300;
	}

	/**
	 * Say, once an hour, that results cannot reach this site and how to fix it.
	 *
	 * Fetching them keeps syncs moving, but minutes late, and the store owner
	 * would otherwise never learn why. The usual cause is a staging login or a
	 * security rule in front of the REST API.
	 *
	 * @param string $reason What the connector got when it tried, if it said.
	 * @return void
	 */
	private function warn_callbacks_blocked( $reason ) {
		if ( get_transient( 'erp7sync_callbacks_blocked_warned' ) ) {
			return;
		}
		set_transient( 'erp7sync_callbacks_blocked_warned', 1, HOUR_IN_SECONDS );
		$this->logger->warning(
			sprintf(
				/* translators: 1: what the connector's request got, 2: REST path, 3: plain-permalink form */
				__( 'The OdooConnector service could not deliver sync results to this site (%1$s). They are being fetched instead, which takes a few minutes longer. To get them straight away, let POST requests to %2$s (or %3$s) through without a login or firewall block; they are checked against this site\'s webhook secret.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				'' !== $reason ? sanitize_text_field( $reason ) : __( 'no reason given', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				esc_url_raw( rest_url( 'odoo-connector/v1/' ) ),
				esc_url_raw( add_query_arg( 'rest_route', '/odoo-connector/v1/', home_url( '/' ) ) )
			),
			'queue'
		);
	}

	/**
	 * Remember, and say once an hour, that the connector is not starting jobs.
	 *
	 * The widget reads the option to explain a run that is not moving; the log
	 * line is what support and the store owner see. A pass that checked jobs
	 * and found none stalled clears it. A pass that could not ask the connector
	 * at all leaves it as it was, since that says nothing either way.
	 *
	 * @param array $stalled Rows found stalled: type, since (timestamp), state.
	 * @param int   $checked How many jobs the connector answered for.
	 * @param int   $now     Site-local timestamp of this pass.
	 * @return void
	 */
	private function record_connector_stall( array $stalled, $checked, $now ) {
		if ( empty( $stalled ) ) {
			if ( $checked > 0 ) {
				delete_option( 'erp7sync_connector_stalled' );
			}
			return;
		}

		$oldest  = min( array_column( $stalled, 'since' ) );
		$minutes = max( 1, (int) floor( ( $now - $oldest ) / MINUTE_IN_SECONDS ) );
		update_option(
			'erp7sync_connector_stalled',
			array(
				'count'      => count( $stalled ),
				'types'      => array_values( array_unique( array_column( $stalled, 'type' ) ) ),
				'oldest'     => (int) $oldest,
				'minutes'    => $minutes,
				'checked_at' => time(),
			),
			false
		);

		if ( get_transient( 'erp7sync_connector_stall_warned' ) ) {
			return;
		}
		set_transient( 'erp7sync_connector_stall_warned', 1, HOUR_IN_SECONDS );
		$this->logger->warning(
			sprintf(
				/* translators: 1: number of jobs, 2: minutes, 3: comma-separated sync types */
				__( '%1$d sync job(s) have waited over %2$d minutes for the OdooConnector service to start them (%3$s). Nothing is lost: they run as soon as the service picks them up. If this lasts, contact support.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				count( $stalled ),
				$minutes,
				implode( ', ', array_unique( array_column( $stalled, 'type' ) ) )
			),
			'queue'
		);
	}

}
