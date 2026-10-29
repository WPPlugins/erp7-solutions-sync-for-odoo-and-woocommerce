<?php
/**
 * Queue Worker Class
 *
 * Processes jobs from the queue
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Queue Worker
 */
class ERP7Sync_Worker {

	/**
	 * Logger instance
	 *
	 * @var ERP7Sync_Logger
	 */
	protected $logger;

	/**
	 * Connection instance
	 *
	 * @var ERP7Sync_Queue_Connection
	 */
	protected $connection;

	/**
	 * Maximum number of jobs to process
	 *
	 * @var int
	 */
	protected $max_jobs = 10;

	/**
	 * Worker lock key
	 *
	 * @var string
	 */
	const LOCK_KEY = 'erp7sync_queue_worker_lock';

	/**
	 * Lock timeout (seconds)
	 *
	 * @var int
	 */
	const LOCK_TIMEOUT = 300; // 5 minutes

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->logger = new ERP7Sync_Logger();
		$this->connection = new ERP7Sync_Queue_Connection();
	}

	/**
	 * Process jobs from the queue
	 *
	 * @param string $queue Queue name.
	 * @param int    $max_jobs Maximum jobs to process.
	 * @return int Number of jobs processed
	 */
	public function work( $queue = 'default', $max_jobs = 10 ) {
		// Check for worker lock
		if ( ! $this->acquireLock() ) {
			$this->logger->debug( 'Queue worker already running, skipping', 'queue' );
			return 0;
		}

		$this->max_jobs = $max_jobs;
		$processed = 0;
		$queue_size_before = ERP7Sync_Queue::size( $queue );

		$this->logger->info( 
			sprintf( erp7sync_log_text( 'Queue worker started: queue=%s, max_jobs=%d, queued_jobs=%d' ), $queue, $max_jobs, $queue_size_before ), 
			'queue' 
		);

		try {
			while ( $processed < $this->max_jobs ) {
				$job_data = $this->connection->pop( $queue );

				if ( ! $job_data ) {
					break; // No more jobs
				}

				$job = $job_data['job'];
				$job_id = $job_data['id'];

				try {
					// Check if job is part of a cancelled batch
					if ( $job->batch_id ) {
						$batch = ERP7Sync_Batch::find( $job->batch_id );
						if ( $batch && $batch->cancelled ) {
							$this->connection->complete( $job_id );
							$this->logger->debug( 
								sprintf( 'Job %d skipped (batch %s cancelled)', $job_id, $job->batch_id ), 
								'queue' 
							);
							continue;
						}
					}

					$this->logger->debug( 
						sprintf( 'Job %d picked up from queue %s (attempt %d/%d)', $job_id, $queue, $job->attempts, $job->maxAttempts ), 
						'queue' 
					);

					// Execute job
					$result = $this->runJob( $job );
					$this->connection->complete( $job_id );
					if ( $job->batch_id ) {
						ERP7Sync_Batch::markJobCompleted( $job->batch_id );
					}
					$this->logger->debug( sprintf( 'Job %d completed successfully', $job_id ), 'queue' );
					$processed++;
				} catch ( Throwable $e ) {
					// Throwable, not Exception: the failures that actually happen out
					// here are Errors — a class the context never loaded, a WP_Error
					// read as an array. Catching only Exception let those kill the
					// whole worker run with the job still claimed, so the queue
					// stopped instead of failing one job and moving on.
					$this->handleJobException( $job, $job_id, $e );
				}
			}
		} finally {
			$this->releaseLock();
		}

		if ( $processed > 0 ) {
			$this->logger->info( 
				sprintf( erp7sync_log_text( 'Queue worker finished: queue=%s, processed=%d, remaining=%d' ), $queue, $processed, ERP7Sync_Queue::size( $queue ) ), 
				'queue' 
			);
		}

		return $processed;
	}

	/**
	 * Run a job
	 *
	 * @param ERP7Sync_Job $job Job instance.
	 * @return mixed
	 */
	protected function runJob( $job ) {
		$start_time = time();

		// Set timeout
		if ( $job->timeout > 0 ) {
			erp7sync_set_time_limit( $job->timeout );
		}

		// Execute job
		$result = $job->handle();

		$duration = time() - $start_time;
		$this->logger->debug(
			sprintf( 'Job %s completed in %d seconds', get_class( $job ), $duration ),
			'queue'
		);

		return $result;
	}

	/**
	 * Handle job exception
	 *
	 * @param ERP7Sync_Job $job Job instance.
	 * @param int         $job_id Job ID.
	 * @param Exception   $exception Exception.
	 * @return void
	 */
	protected function handleJobException( $job, $job_id, $exception ) {
		$job->attempts++;

		// Call job's failed method
		$job->failed( $exception );

		// Check if should retry
		if ( $job->shouldRetry() ) {
			$delay = $job->getBackoffDelay();
			$this->connection->release( $job_id, $delay );

			$this->logger->warning(
				sprintf(
					erp7sync_log_text( 'Job %s failed (attempt %d/%d), retrying in %d seconds: %s' ),
					get_class( $job ),
					$job->attempts,
					$job->maxAttempts,
					$delay,
					$exception->getMessage()
				),
				'queue'
			);
		} else {
			// Max attempts reached, mark as failed
			$this->connection->fail( $job_id, $exception->getMessage() );

			// Update batch if applicable
			if ( $job->batch_id ) {
				ERP7Sync_Batch::markJobFailed( $job->batch_id );
			}

			$this->logger->error(
				sprintf(
					erp7sync_log_text( 'Job %s failed after %d attempts: %s' ),
					get_class( $job ),
					$job->attempts,
					$exception->getMessage()
				),
				'queue'
			);
		}
	}


	/**
	 * Acquire worker lock
	 *
	 * @return bool
	 */
	protected function acquireLock() {
		$lock = get_transient( self::LOCK_KEY );
		if ( $lock ) {
			return false; // Lock already exists
		}

		set_transient( self::LOCK_KEY, time(), self::LOCK_TIMEOUT );
		return true;
	}

	/**
	 * Release worker lock
	 *
	 * @return void
	 */
	protected function releaseLock() {
		delete_transient( self::LOCK_KEY );
	}
}
