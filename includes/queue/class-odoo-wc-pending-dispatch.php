<?php
/**
 * Pending Dispatch Class
 *
 * Handles job dispatch with delay and queue options
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pending Dispatch
 */
class ERP7Sync_Pending_Dispatch {

	/**
	 * Job instance
	 *
	 * @var ERP7Sync_Job
	 */
	protected $job;

	/**
	 * Queue name
	 *
	 * @var string
	 */
	protected $queue;

	/**
	 * Delay in seconds
	 *
	 * @var int
	 */
	protected $delay = 0;

	/**
	 * Constructor
	 *
	 * @param ERP7Sync_Job $job Job instance.
	 * @param string       $queue Queue name.
	 */
	public function __construct( $job, $queue = 'default' ) {
		$this->job   = $job;
		$this->queue = $queue;
	}

	/**
	 * Set delay for job execution
	 *
	 * @param int $seconds Delay in seconds.
	 * @return ERP7Sync_Pending_Dispatch
	 */
	public function delay( $seconds ) {
		$this->delay = absint( $seconds );
		return $this;
	}

	/**
	 * Dispatch the job to the queue
	 *
	 * @param bool $trigger_worker Whether to trigger worker immediately. Default true for single jobs, false for batches.
	 * @return int Job ID
	 */
	public function dispatch( $trigger_worker = true ) {
		$connection = new ERP7Sync_Queue_Connection();
		$job_id = $connection->push( $this->job, $this->queue, $this->delay );

		// Trigger worker immediately if requested and job is available now (no delay)
		// Batches pass false to prevent multiple triggers, then trigger once after all jobs
		if ( $trigger_worker && $this->delay === 0 ) {
			ERP7Sync_Queue::triggerWorker();
		}

		return $job_id;
	}

	/**
	 * Dispatch the job synchronously (immediately)
	 *
	 * @return mixed Job result
	 */
	public function dispatchSync() {
		return $this->job->handle();
	}
}
