<?php
/**
 * Abstract Job Class
 *
 * Base class for all queue jobs
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Abstract Job
 */
abstract class ERP7Sync_Job {

	/**
	 * Job ID
	 *
	 * @var int
	 */
	public $job_id;

	/**
	 * Number of attempts
	 *
	 * @var int
	 */
	public $attempts = 0;

	/**
	 * Batch ID if part of a batch
	 *
	 * @var string|null
	 */
	public $batch_id = null;

	/**
	 * Queue name
	 *
	 * @var string
	 */
	public $queue = 'default';

	/**
	 * Maximum number of attempts
	 *
	 * @var int
	 */
	public $maxAttempts = 3;

	/**
	 * Timeout in seconds
	 *
	 * @var int
	 */
	public $timeout = 60;

	/**
	 * Handle the job
	 *
	 * @return mixed
	 */
	abstract public function handle();

	/**
	 * Determine the time at which the job should timeout
	 *
	 * @return \DateTime
	 */
	public function retryUntil() {
		return new DateTime( '+1 hour' );
	}

	/**
	 * Calculate the number of seconds to wait before retrying the job
	 *
	 * @return array|int
	 */
	public function backoff() {
		return array( 1, 5, 10 );
	}

	/**
	 * Handle a job failure
	 *
	 * @param \Exception $exception Exception that caused the failure.
	 * @return void
	 */
	public function failed( $exception ) {
		// Override in child class if needed
	}

	/**
	 * Get the number of seconds to wait before retrying the job
	 *
	 * @return int
	 */
	public function getBackoffDelay() {
		$backoff = $this->backoff();

		if ( is_array( $backoff ) ) {
			$attempt_index = min( $this->attempts - 1, count( $backoff ) - 1 );
			return isset( $backoff[ $attempt_index ] ) ? $backoff[ $attempt_index ] : end( $backoff );
		}

		return $backoff;
	}

	/**
	 * Determine if the job should be retried
	 *
	 * @return bool
	 */
	public function shouldRetry() {
		return $this->attempts < $this->maxAttempts;
	}
}
