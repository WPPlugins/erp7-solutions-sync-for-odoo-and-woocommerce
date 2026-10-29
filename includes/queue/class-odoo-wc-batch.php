<?php
/**
 * Batch Class
 *
 * Handles batch job processing
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom batch tables use $wpdb->prefix.

/**
 * Batch
 */
class ERP7Sync_Batch {

	/**
	 * Batch ID
	 *
	 * @var string
	 */
	public $id;

	/**
	 * Total jobs in batch
	 *
	 * @var int
	 */
	public $total_jobs = 0;

	/**
	 * Pending jobs count
	 *
	 * @var int
	 */
	public $pending_jobs = 0;

	/**
	 * Failed jobs count
	 *
	 * @var int
	 */
	public $failed_jobs = 0;

	/**
	 * Completed jobs count
	 *
	 * @var int
	 */
	public $completed_jobs = 0;

	/**
	 * Cancelled flag
	 *
	 * @var bool
	 */
	public $cancelled = false;

	/**
	 * Created at timestamp
	 *
	 * @var string
	 */
	public $created_at;

	/**
	 * Callbacks
	 *
	 * @var array
	 */
	protected $callbacks = array(
		'then'    => array(),
		'catch'   => array(),
		'finally' => array(),
	);

	/**
	 * Create a new batch
	 *
	 * @param array $jobs Array of job instances.
	 * @return ERP7Sync_Batch
	 */
	public static function create( $jobs ) {
		global $wpdb;
		$table_name = esc_sql( erp7sync_db_table( 'odoo_wc_batches' ) );

		$batch_id = wp_generate_uuid4();

		$wpdb->insert(
			$table_name,
			array(
				'id'            => $batch_id,
				'total_jobs'    => count( $jobs ),
				'pending_jobs'  => count( $jobs ),
				'failed_jobs'  => 0,
				'completed_jobs' => 0,
				'cancelled'     => 0,
				'created_at'    => current_time( 'mysql' ),
			),
			array( '%s', '%d', '%d', '%d', '%d', '%d', '%s' )
		);

		$batch = new self();
		$batch->id = $batch_id;
		$batch->total_jobs = count( $jobs );
		$batch->pending_jobs = count( $jobs );
		$batch->created_at = current_time( 'mysql' );

		// Dispatch all jobs with batch ID
		// Note: Don't trigger worker per job - trigger once after all jobs are dispatched
		foreach ( $jobs as $job ) {
			$job->batch_id = $batch_id;
			$pending = ERP7Sync_Queue::dispatch( $job );
			// Dispatch without triggering worker (batch will trigger once at the end)
			$pending->dispatch( false );
		}

		$logger = new ERP7Sync_Logger();
		$logger->info( 
			sprintf( erp7sync_log_text( 'Batch %s created: %d jobs queued' ), $batch_id, count( $jobs ) ), 
			'queue' 
		);

		// Trigger worker immediately to start processing batch jobs (non-blocking)
		// This ensures all jobs in the batch are queued before worker starts
		ERP7Sync_Queue::triggerWorker();

		return $batch;
	}

	/**
	 * Find batch by ID
	 *
	 * @param string $batch_id Batch ID.
	 * @return ERP7Sync_Batch|null
	 */
	public static function find( $batch_id ) {
		global $wpdb;
		$table_name = esc_sql( erp7sync_db_table( 'odoo_wc_batches' ) );

		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM `{$table_name}` WHERE id = %s", $batch_id ),
			ARRAY_A
		);

		if ( ! $row ) {
			return null;
		}

		$batch = new self();
		$batch->id = $row['id'];
		$batch->total_jobs = (int) $row['total_jobs'];
		$batch->pending_jobs = (int) $row['pending_jobs'];
		$batch->failed_jobs = (int) $row['failed_jobs'];
		$batch->completed_jobs = (int) $row['completed_jobs'];
		$batch->cancelled = (bool) $row['cancelled'];
		$batch->created_at = $row['created_at'];

		return $batch;
	}

	/**
	 * Validate callback is serializable (not a closure)
	 *
	 * @param mixed $callback Callback to validate.
	 * @return bool True if serializable, false if closure.
	 */
	protected function is_serializable_callback( $callback ) {
		// Closures cannot be serialized in WordPress
		if ( class_exists( 'Closure' ) && $callback instanceof Closure ) {
			return false;
		}
		// Only allow strings, arrays, or objects with __invoke (but not closures)
		return is_string( $callback ) || is_array( $callback );
	}

	/**
	 * Log a queue warning through the plugin logger.
	 *
	 * @param string $message Log message.
	 */
	private static function log_queue_warning( $message ) {
		if ( class_exists( 'ERP7Sync_Logger' ) ) {
			( new ERP7Sync_Logger() )->warning( $message, 'queue' );
		}
	}

	/**
	 * Add callback for when batch completes
	 *
	 * @param callable $callback Callback function. Must be serializable (no closures).
	 * @return ERP7Sync_Batch
	 */
	public function then( $callback ) {
		// Validate callback is serializable (not a closure)
		if ( ! $this->is_serializable_callback( $callback ) ) {
			self::log_queue_warning( 'Odoo Queue: Closures cannot be used as batch callbacks. Use static method references like [ClassName::class, "method"]' );
			return $this;
		}
		$this->callbacks['then'][] = $callback;
		return $this;
	}

	/**
	 * Add callback for when batch fails
	 *
	 * @param callable $callback Callback function. Must be serializable (no closures).
	 * @return ERP7Sync_Batch
	 */
	public function catch( $callback ) {
		// Validate callback is serializable (not a closure)
		if ( ! $this->is_serializable_callback( $callback ) ) {
			self::log_queue_warning( 'Odoo Queue: Closures cannot be used as batch callbacks. Use static method references like [ClassName::class, "method"]' );
			return $this;
		}
		$this->callbacks['catch'][] = $callback;
		return $this;
	}

	/**
	 * Add callback that always runs
	 *
	 * @param callable $callback Callback function. Must be serializable (no closures).
	 * @return ERP7Sync_Batch
	 */
	public function finally( $callback ) {
		// Validate callback is serializable (not a closure)
		if ( ! $this->is_serializable_callback( $callback ) ) {
			self::log_queue_warning( 'Odoo Queue: Closures cannot be used as batch callbacks. Use static method references like [ClassName::class, "method"]' );
			return $this;
		}
		$this->callbacks['finally'][] = $callback;
		return $this;
	}


	/**
	 * Cancel the batch
	 *
	 * @return void
	 */
	public function cancel() {
		global $wpdb;
		$table_name = esc_sql( erp7sync_db_table( 'odoo_wc_batches' ) );

		$wpdb->update(
			$table_name,
			array( 'cancelled' => 1 ),
			array( 'id' => $this->id ),
			array( '%d' ),
			array( '%s' )
		);

		$this->cancelled = true;
	}

	/**
	 * Check if batch is finished (all jobs completed or failed)
	 *
	 * @return bool True if batch is finished, false otherwise.
	 */
	public function finished() {
		return $this->pending_jobs === 0;
	}

	/**
	 * Mark job as completed in batch
	 *
	 * @param string $job_id Job ID.
	 * @return void
	 */
	public static function markJobCompleted( $batch_id ) {
		global $wpdb;
		$table_name = esc_sql( erp7sync_db_table( 'odoo_wc_batches' ) );

		$wpdb->query(
			$wpdb->prepare(
				"UPDATE `{$table_name}` 
				SET completed_jobs = completed_jobs + 1, 
				    pending_jobs = pending_jobs - 1 
				WHERE id = %s",
				$batch_id
			)
		);

		// Check if batch is complete
		$batch = self::find( $batch_id );
		if ( $batch && $batch->pending_jobs === 0 && $batch->failed_jobs === 0 ) {
			self::fireCallbacks( $batch_id, 'then', $batch );
			self::fireCallbacks( $batch_id, 'finally', $batch );
		}
	}

	/**
	 * Mark job as failed in batch
	 *
	 * @param string $batch_id Batch ID.
	 * @return void
	 */
	public static function markJobFailed( $batch_id ) {
		global $wpdb;
		$table_name = esc_sql( erp7sync_db_table( 'odoo_wc_batches' ) );

		$wpdb->query(
			$wpdb->prepare(
				"UPDATE `{$table_name}` 
				SET failed_jobs = failed_jobs + 1, 
				    pending_jobs = pending_jobs - 1 
				WHERE id = %s",
				$batch_id
			)
		);

		// Check if batch should fire catch callbacks
		$batch = self::find( $batch_id );
		if ( $batch ) {
			$logger = new ERP7Sync_Logger();
			$logger->warning( 
				sprintf( erp7sync_log_text( 'Batch %s: Job failed (%d failed, %d completed, %d pending)' ), $batch_id, $batch->failed_jobs, $batch->completed_jobs, $batch->pending_jobs ), 
				'queue' 
			);

			if ( $batch->failed_jobs > 0 ) {
				self::fireCallbacks( $batch_id, 'catch', $batch );
			}

			// Check if batch is complete (all jobs done, even if some failed)
			if ( $batch->pending_jobs === 0 ) {
				$logger->info( 
					sprintf( erp7sync_log_text( 'Batch %s: All jobs finished (%d completed, %d failed)' ), $batch_id, $batch->completed_jobs, $batch->failed_jobs ), 
					'queue' 
				);
				self::fireCallbacks( $batch_id, 'finally' );
			}
		}
	}

	/**
	 * Fire batch callbacks
	 *
	 * @param string $batch_id Batch ID.
	 * @param string $type Callback type.
	 * @param mixed  $batch Batch instance.
	 * @return void
	 */
	protected static function fireCallbacks( $batch_id, $type, $batch = null ) {
		// Callbacks are stored in transients
		$callback_key = 'erp7sync_batch_callbacks_' . $batch_id;
		$callbacks = get_transient( $callback_key );

		if ( $callbacks && isset( $callbacks[ $type ] ) ) {
			foreach ( $callbacks[ $type ] as $callback ) {
				// Validate callback is serializable (not a closure)
				// Note: This should never happen if validation worked, but defensive check
				if ( class_exists( 'Closure' ) && $callback instanceof Closure ) {
					self::log_queue_warning( sprintf( 'Odoo Queue: Cannot execute closure callback for batch %s. Use static method references.', $batch_id ) );
					continue;
				}

				// Validate callback is callable
				if ( is_callable( $callback ) ) {
					try {
						if ( $batch ) {
							call_user_func( $callback, $batch );
						} else {
							call_user_func( $callback );
						}
					} catch ( Exception $e ) {
						self::log_queue_warning( sprintf( 'Odoo Queue: Error executing batch callback for batch %s: %s', $batch_id, $e->getMessage() ) );
					} catch ( Error $e ) {
						self::log_queue_warning( sprintf( 'Odoo Queue: Fatal error executing batch callback for batch %s: %s', $batch_id, $e->getMessage() ) );
					}
				} else {
					self::log_queue_warning( sprintf( 'Odoo Queue: Invalid callback for batch %s (type: %s). Callback: %s', $batch_id, $type, is_string( $callback ) ? $callback : gettype( $callback ) ) );
				}
			}
		}
	}

	/**
	 * Save callbacks for later execution
	 *
	 * @return void
	 */
	public function saveCallbacks() {
		// Filter out any closures that might have slipped through
		$serializable_callbacks = array();
		foreach ( $this->callbacks as $type => $callbacks_list ) {
			$serializable_callbacks[ $type ] = array();
			foreach ( $callbacks_list as $callback ) {
				// Only save serializable callbacks (not closures)
				if ( $this->is_serializable_callback( $callback ) ) {
					$serializable_callbacks[ $type ][] = $callback;
				}
			}
		}

		$callback_key = 'erp7sync_batch_callbacks_' . $this->id;
		set_transient( $callback_key, $serializable_callbacks, DAY_IN_SECONDS );
	}

	/**
	 * Dispatch the batch (saves callbacks automatically)
	 *
	 * @return ERP7Sync_Batch
	 */
	public function dispatch() {
		// Validate all callbacks are serializable before saving
		foreach ( $this->callbacks as $type => $callbacks_list ) {
			foreach ( $callbacks_list as $key => $callback ) {
				if ( ! $this->is_serializable_callback( $callback ) ) {
					self::log_queue_warning( sprintf( 'Odoo Queue: Cannot save closure callback for batch %s. Use static method references like [ClassName::class, "method"]', $this->id ) );
					// Remove closure from callbacks
					unset( $this->callbacks[ $type ][ $key ] );
				}
			}
		}

		// Save callbacks for later execution
		$this->saveCallbacks();

		// Trigger worker immediately to start processing batch jobs
		// Note: Jobs are already dispatched in create(), but we trigger here
		// to ensure worker starts if batch was created without dispatch()
		ERP7Sync_Queue::triggerWorker();

		// Jobs are already dispatched in create()
		return $this;
	}
}
// phpcs:enable
