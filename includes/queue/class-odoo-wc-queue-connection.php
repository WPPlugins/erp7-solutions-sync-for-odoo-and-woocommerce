<?php
/**
 * Queue Connection Class
 *
 * Handles database operations for the queue
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom queue tables use erp7sync_db_table().

/**
 * Queue Connection
 */
class ERP7Sync_Queue_Connection {

	/**
	 * Push a job to the queue
	 *
	 * @param ERP7Sync_Job $job Job instance.
	 * @param string       $queue Queue name.
	 * @param int          $delay Delay in seconds.
	 * @return int Job ID
	 */
	public function push( $job, $queue = 'default', $delay = 0 ) {
		global $wpdb;
		$table_name = esc_sql( erp7sync_db_table( 'odoo_wc_jobs' ) );

		$payload = array(
			'job_class' => get_class( $job ),
			'payload'    => serialize( $job ),
			'queue'      => $queue,
			'attempts'  => 0,
			'created_at' => current_time( 'mysql' ),
		);

		if ( $delay > 0 ) {
			$payload['available_at'] = gmdate( 'Y-m-d H:i:s', time() + $delay );
		} else {
			$payload['available_at'] = current_time( 'mysql' );
		}

		$wpdb->insert( $table_name, $payload );

		return $wpdb->insert_id;
	}

	/**
	 * Pop a job from the queue
	 *
	 * @param string $queue Queue name.
	 * @return array|null Array with 'job' and 'id' keys, or null
	 */
	public function pop( $queue = 'default' ) {
		global $wpdb;
		$table_name = esc_sql( erp7sync_db_table( 'odoo_wc_jobs' ) );

		// Use transaction to lock the row
		$wpdb->query( 'START TRANSACTION' );

		$job = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM `{$table_name}` 
				WHERE queue = %s 
				AND reserved_at IS NULL 
				AND available_at <= %s 
				ORDER BY id ASC 
				LIMIT 1 
				FOR UPDATE",
				$queue,
				current_time( 'mysql' )
			),
			ARRAY_A
		);

		if ( ! $job ) {
			$wpdb->query( 'COMMIT' );
			return null;
		}

		// Reserve the job
		$wpdb->update(
			$table_name,
			array(
				'reserved_at' => current_time( 'mysql' ),
			),
			array( 'id' => $job['id'] ),
			array( '%s' ),
			array( '%d' )
		);

		$wpdb->query( 'COMMIT' );

		// Unserialize and return job with ID
		$job_class = $job['job_class'];
		if ( 'Import_Single_Order_Job' === $job_class ) {
			$job_class = 'ERP7Sync_Import_Single_Order_Job';
		} elseif ( 'Import_Single_Product_Job' === $job_class && class_exists( 'ERP7Sync_Import_Single_Product_Job' ) ) {
			$job_class = 'ERP7Sync_Import_Single_Product_Job';
		}
		if ( class_exists( $job_class ) ) {
			// Restrict instantiable classes to known job types (payloads hold scalars only).
			$job_instance = unserialize(
				$job['payload'],
				array(
					'allowed_classes' => array(
						'ERP7Sync_Import_Single_Order_Job',
						'ERP7Sync_Import_Single_Product_Job',
						'Import_Single_Order_Job',
						'Import_Single_Product_Job',
					),
				)
			);
			if ( $job_instance instanceof ERP7Sync_Job ) {
				$job_instance->job_id = (int) $job['id'];
				$job_instance->attempts = (int) $job['attempts'];
				return array(
					'job' => $job_instance,
					'id'  => (int) $job['id'],
				);
			}
		}

		return null;
	}

	/**
	 * Mark job as completed
	 *
	 * @param int $job_id Job ID.
	 * @return void
	 */
	public function complete( $job_id ) {
		global $wpdb;
		$table_name = esc_sql( erp7sync_db_table( 'odoo_wc_jobs' ) );

		$wpdb->delete( $table_name, array( 'id' => $job_id ), array( '%d' ) );
	}

	/**
	 * Mark job as failed
	 *
	 * @param int    $job_id Job ID.
	 * @param string $exception Exception message.
	 * @return void
	 */
	public function fail( $job_id, $exception ) {
		global $wpdb;
		$jobs_table = esc_sql( erp7sync_db_table( 'odoo_wc_jobs' ) );
		$failed_table = esc_sql( erp7sync_db_table( 'odoo_wc_failed_jobs' ) );

		// Get job data
		$job = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM `{$jobs_table}` WHERE id = %d", $job_id ),
			ARRAY_A
		);

		if ( ! $job ) {
			return;
		}

		// Move to failed jobs table
		$wpdb->insert(
			$failed_table,
			array(
				'job_class'  => $job['job_class'],
				'payload'    => $job['payload'],
				'queue'      => $job['queue'],
				'exception'  => $exception,
				'failed_at'  => current_time( 'mysql' ),
			),
			array( '%s', '%s', '%s', '%s', '%s' )
		);

		// Delete from jobs table
		$wpdb->delete( $jobs_table, array( 'id' => $job_id ), array( '%d' ) );
	}

	/**
	 * Release job back to queue
	 *
	 * @param int $job_id Job ID.
	 * @param int $delay Delay in seconds.
	 * @return void
	 */
	public function release( $job_id, $delay = 0 ) {
		global $wpdb;
		$table_name = esc_sql( erp7sync_db_table( 'odoo_wc_jobs' ) );

		$data = array(
			'reserved_at' => null,
			'attempts'    => $wpdb->get_var( $wpdb->prepare( "SELECT attempts FROM `{$table_name}` WHERE id = %d", $job_id ) ) + 1,
		);

		if ( $delay > 0 ) {
			$data['available_at'] = gmdate( 'Y-m-d H:i:s', time() + $delay );
		}

		$wpdb->update(
			$table_name,
			$data,
			array( 'id' => $job_id ),
			array( '%s', '%d', '%s' ),
			array( '%d' )
		);
	}
}
// phpcs:enable
