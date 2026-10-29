<?php
/**
 * Queue Manager Class
 *
 * Laravel-inspired queue system for WordPress
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom queue tables use $wpdb->prefix.

/**
 * Queue Manager
 *
 * Handles job dispatching, batching, and queue management
 */
class ERP7Sync_Queue {

	/**
	 * Default queue name
	 *
	 * @var string
	 */
	const DEFAULT_QUEUE = 'default';

	/**
	 * Dispatch a job to the queue
	 *
	 * @param ERP7Sync_Job $job Job instance.
	 * @param string       $queue Queue name.
	 * @return ERP7Sync_Pending_Dispatch
	 */
	public static function dispatch( $job, $queue = self::DEFAULT_QUEUE ) {
		return new ERP7Sync_Pending_Dispatch( $job, $queue );
	}

	/**
	 * Dispatch a job to a specific queue
	 *
	 * @param ERP7Sync_Job $job Job instance.
	 * @param string       $queue Queue name.
	 * @return ERP7Sync_Pending_Dispatch
	 */
	public static function onQueue( $job, $queue ) {
		return static::dispatch( $job, $queue );
	}

	/**
	 * Create a new batch of jobs
	 *
	 * @param array $jobs Array of job instances.
	 * @return ERP7Sync_Batch
	 */
	public static function batch( $jobs ) {
		return ERP7Sync_Batch::create( $jobs );
	}

	/**
	 * Get queue connection
	 *
	 * @return ERP7Sync_Queue_Connection
	 */
	public static function connection() {
		return new ERP7Sync_Queue_Connection();
	}

	/**
	 * Get the size of the queue
	 *
	 * @param string $queue Queue name.
	 * @return int
	 */
	public static function size( $queue = self::DEFAULT_QUEUE ) {
		global $wpdb;
		$table_name = esc_sql( erp7sync_db_table( 'odoo_wc_jobs' ) );

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM `{$table_name}` WHERE queue = %s AND reserved_at IS NULL",
				$queue
			)
		);
	}

	/**
	 * Trigger queue worker immediately (non-blocking)
	 *
	 * Ensures WP-Cron is scheduled and triggers it immediately
	 * to start processing jobs without waiting for the next scheduled run.
	 *
	 * Uses a transient lock to prevent multiple simultaneous triggers
	 * in the same request cycle.
	 *
	 * Self-healing: Automatically schedules cron if missing.
	 *
	 * @return void
	 */
	public static function triggerWorker() {
		$logger = new ERP7Sync_Logger();

		// Self-healing: Ensure worker cron is scheduled
		$cron_scheduled = wp_next_scheduled( 'erp7sync_process_queue' );
		if ( ! $cron_scheduled ) {
			wp_schedule_event( time() + 10, 'every_minute', 'erp7sync_process_queue' );
			$logger->info( erp7sync_log_text( 'Queue worker cron scheduled (self-healing)' ), 'queue' );
		}

		// Prevent duplicate triggers in the same request (use transient lock)
		$lock_key = 'erp7sync_queue_worker_trigger_lock';
		if ( get_transient( $lock_key ) ) {
			return; // Already triggered in this request cycle
		}

		// Set lock (expires in 5 seconds to prevent stale locks)
		set_transient( $lock_key, time(), 5 );

		// Trigger WP-Cron immediately (non-blocking, async)
		// This ensures jobs start processing right away
		if ( ! defined( 'DOING_CRON' ) && ! defined( 'WP_INSTALLING' ) ) {
			// Use spawn_cron for immediate, non-blocking execution
			// spawn_cron() has its own locking mechanism, so it's safe to call
			spawn_cron();
			$logger->debug( 'Queue worker cron triggered immediately (spawn_cron)', 'queue' );
		}
	}
}
// phpcs:enable
