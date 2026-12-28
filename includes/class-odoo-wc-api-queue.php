<?php
/**
 * API Request Queue
 *
 * Stores API requests (e.g. order export) in a DB table for background processing.
 * Workers process pending rows and perform the actual API calls.
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom API queue table; names use $wpdb->prefix.

/**
 * ERP7Sync_Api_Queue
 */
class ERP7Sync_Api_Queue {

	const TYPE_ORDER_EXPORT = 'order_export';
	const TYPE_ORDER_IMPORT = 'order_import';
	const TYPE_PRODUCT_EXPORT = 'product_export';
	const TYPE_PRODUCT_EXPORT_EXTRAS = 'product_export_extras';
	const TYPE_PRODUCT_IMPORT = 'product_import';
	const TYPE_PRODUCT_IMPORT_EXTRAS = 'product_import_extras';
	const TYPE_INVENTORY_SYNC = 'inventory_sync';
	const TYPE_CUSTOMER_EXPORT = 'customer_export';
	const TYPE_CUSTOMER_IMPORT = 'customer_import';
	// Templates the connector says changed in Odoo, pushed in as they change.
	// A type of its own so that stopping a product import, which deletes that
	// run's rows by type, leaves these alone.
	const TYPE_PRODUCT_REALTIME = 'product_realtime';

	const STATUS_PENDING          = 'pending';
	const STATUS_PROCESSING       = 'processing';
	const STATUS_AWAITING_WEBHOOK = 'awaiting_webhook';
	const STATUS_WEBHOOK_RECEIVED = 'webhook_received';
	const STATUS_COMPLETED         = 'completed';
	const STATUS_FAILED           = 'failed';

	/**
	 * Table name (with prefix).
	 *
	 * @var string
	 */
	private $table;

	/**
	 * Constructor.
	 */
	public function __construct() {
		global $wpdb;
		$this->table = $wpdb->prefix . 'odoo_api_queue';
	}

	/**
	 * Ensure the API queue table exists (creates it on first use if plugin was updated without reactivation).
	 */
	private function ensure_table_exists() {
		global $wpdb;
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $this->table ) );
		if ( $found && ( $found === $this->table || strtolower( (string) $found ) === strtolower( $this->table ) ) ) {
			return;
		}
		if ( function_exists( 'erp7sync_create_queue_tables' ) ) {
			erp7sync_create_queue_tables();
		}
	}

	/**
	 * Enqueue an API request.
	 *
	 * @param string $type    Request type (e.g. order_export).
	 * @param array  $payload Payload (e.g. ['order_id' => 123]).
	 * @return int|false Row ID or false on failure.
	 */
	public function enqueue( $type, array $payload ) {
		global $wpdb;

		// A disabled flow takes no work. Guarding here rather than only in the
		// worker keeps the table from filling up while a flow is off: checkout
		// hooks, status changes and manual actions all enqueue, and none of them
		// consult the sync settings.
		if ( function_exists( 'erp7sync_flow_enabled' ) && ! erp7sync_flow_enabled( $type ) ) {
			return false;
		}

		$this->ensure_table_exists();
		$now = current_time( 'mysql' );
		$payload_json = wp_json_encode( $payload );

		// De-dupe: if same type+payload is already active, skip creating a duplicate row.
		// Active states = pending, processing, awaiting_webhook.
		$existing_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$this->table}
				WHERE type = %s AND status IN (%s, %s, %s, %s) AND payload = %s
				ORDER BY id DESC
				LIMIT 1",
				$type,
				self::STATUS_PENDING,
				self::STATUS_PROCESSING,
				self::STATUS_AWAITING_WEBHOOK,
				self::STATUS_WEBHOOK_RECEIVED,
				$payload_json
			)
		);
		if ( $existing_id > 0 ) {
			return $existing_id;
		}

		$r   = $wpdb->insert(
			$this->table,
			array(
				'type'         => $type,
				'payload'      => $payload_json,
				'status'       => self::STATUS_PENDING,
				'attempts'     => 0,
				// Transient failures (chiefly Odoo rate limiting) now defer the
				// row instead of discarding it, and each deferral consumes an
				// attempt. At 3 a throttle window outlasted the retries and the
				// row died permanently — 816 of 1201 products in one import.
				'max_attempts' => max( 1, min( 10, (int) apply_filters( 'erp7sync_queue_max_attempts', 5 ) ) ),
				'created_at'   => $now,
				'available_at' => $now,
			),
			array( '%s', '%s', '%s', '%d', '%d', '%s', '%s' )
		);
		if ( ! $r && $wpdb->last_error ) {
			if ( class_exists( 'ERP7Sync_Logger' ) ) {
				( new ERP7Sync_Logger() )->error( 'Odoo API Queue enqueue failed: table=' . $this->table . ' error=' . $wpdb->last_error, 'api_queue' );
			}
		}
		return $r ? (int) $wpdb->insert_id : false;
	}

	/**
	 * Enqueue many requests of one type.
	 *
	 * The same rules as enqueue() — a disabled flow takes nothing, and a payload
	 * already active in the queue is not added again — with one lookup for the
	 * active rows and one INSERT per chunk, instead of two queries per row.
	 *
	 * @param string        $type     Request type (e.g. product_import).
	 * @param array[]       $payloads Payloads (e.g. [['template_id' => 7], ...]).
	 * @param string[]|null $dedupe   Statuses a payload counts as already queued
	 *                                in; null for every active one.
	 * @return array{inserted:int,skipped:int} Rows added, and payloads already queued.
	 */
	public function enqueue_many( $type, array $payloads, $dedupe = null ) {
		global $wpdb;

		$result = array(
			'inserted' => 0,
			'skipped'  => 0,
		);
		if ( empty( $payloads ) ) {
			return $result;
		}
		if ( function_exists( 'erp7sync_flow_enabled' ) && ! erp7sync_flow_enabled( $type ) ) {
			return $result;
		}

		$this->ensure_table_exists();
		$statuses = is_array( $dedupe ) && ! empty( $dedupe )
			? array_values( array_map( 'strval', $dedupe ) )
			: array( self::STATUS_PENDING, self::STATUS_PROCESSING, self::STATUS_AWAITING_WEBHOOK, self::STATUS_WEBHOOK_RECEIVED );
		$active   = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT payload FROM {$this->table} WHERE type = %s AND status IN (" . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ')',
				array_merge( array( $type ), $statuses )
			)
		);
		$seen = array_fill_keys( is_array( $active ) ? $active : array(), true );

		$rows = array();
		foreach ( $payloads as $payload ) {
			$json = wp_json_encode( is_array( $payload ) ? $payload : array() );
			if ( isset( $seen[ $json ] ) ) {
				++$result['skipped'];
				continue;
			}
			$seen[ $json ] = true;
			$rows[]        = $json;
		}

		$now          = current_time( 'mysql' );
		$max_attempts = max( 1, min( 10, (int) apply_filters( 'erp7sync_queue_max_attempts', 5 ) ) );
		$chunk        = max( 1, (int) apply_filters( 'erp7sync_queue_insert_chunk', 500 ) );
		foreach ( array_chunk( $rows, $chunk ) as $slice ) {
			$placeholders = array();
			$values       = array();
			foreach ( $slice as $json ) {
				$placeholders[] = '(%s, %s, %s, %d, %d, %s, %s)';
				array_push( $values, $type, $json, self::STATUS_PENDING, 0, $max_attempts, $now, $now );
			}
			$sql  = "INSERT INTO {$this->table} (type, payload, status, attempts, max_attempts, created_at, available_at) VALUES " . implode( ', ', $placeholders );
			$done = $wpdb->query( $wpdb->prepare( $sql, $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders built above.
			if ( false === $done ) {
				if ( class_exists( 'ERP7Sync_Logger' ) ) {
					( new ERP7Sync_Logger() )->error( 'Odoo API Queue bulk enqueue failed: table=' . $this->table . ' error=' . $wpdb->last_error, 'api_queue' );
				}
				continue;
			}
			$result['inserted'] += (int) $done;
		}

		return $result;
	}

	/**
	 * Check if same type+payload already exists in active queue states.
	 *
	 * @param string $type    Request type.
	 * @param array  $payload Payload to match.
	 * @return int Existing row ID or 0 when not found.
	 */
	public function find_active_duplicate( $type, array $payload ) {
		global $wpdb;
		$this->ensure_table_exists();
		$type         = sanitize_text_field( (string) $type );
		$payload_json = wp_json_encode( $payload );
		if ( '' === $type || '' === $payload_json ) {
			return 0;
		}

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$this->table}
				WHERE type = %s AND status IN (%s, %s, %s, %s) AND payload = %s
				ORDER BY id DESC
				LIMIT 1",
				$type,
				self::STATUS_PENDING,
				self::STATUS_PROCESSING,
				self::STATUS_AWAITING_WEBHOOK,
				self::STATUS_WEBHOOK_RECEIVED,
				$payload_json
			)
		);
	}

	/**
	 * Reserve and return next pending row(s) for a type.
	 *
	 * @param string $type  Request type.
	 * @param int    $limit Max rows to reserve.
	 * @return array List of rows (id, type, payload, attempts).
	 */
	public function reserve_next( $type, $limit = 1 ) {
		global $wpdb;
		$now = current_time( 'mysql' );
		$wpdb->query( 'START TRANSACTION' );
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, type, payload, attempts, max_attempts FROM {$this->table}
				WHERE type = %s AND status = %s AND available_at <= %s
				ORDER BY id ASC
				LIMIT %d
				FOR UPDATE",
				$type,
				self::STATUS_PENDING,
				$now,
				$limit
			),
			ARRAY_A
		);
		if ( empty( $rows ) ) {
			$wpdb->query( 'COMMIT' );
			return array();
		}
		$ids = array_map( function ( $r ) {
			return (int) $r['id'];
		}, $rows );
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$this->table} SET status = %s, reserved_at = %s WHERE id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')',
				array_merge( array( self::STATUS_PROCESSING, $now ), $ids )
			)
		);
		$wpdb->query( 'COMMIT' );
		foreach ( $rows as &$r ) {
			$r['payload'] = json_decode( $r['payload'], true );
			if ( ! is_array( $r['payload'] ) ) {
				$r['payload'] = array();
			}
		}
		unset( $r );
		return $rows;
	}

	/**
	 * Mark a row as awaiting webhook (middleware queued the job; we store job_id and wait for callback).
	 *
	 * @param int    $id     Row ID.
	 * @param string $job_id Middleware job ID.
	 * @return bool
	 */
	public function mark_awaiting_webhook( $id, $job_id ) {
		global $wpdb;
		
		$job_id = sanitize_text_field( $job_id );
		if ( '' === $job_id ) {
			return false;
		}
		return false !== $wpdb->update(
			$this->table,
			array(
				'status'           => self::STATUS_AWAITING_WEBHOOK,
				'middleware_job_id' => $job_id,
			),
			array( 'id' => $id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Attach one middleware job id to several rows and move them all to awaiting_webhook.
	 *
	 * A batched request produces a single job id covering every product in it, so the
	 * rows must transition together — a partial transition would leave rows in
	 * `processing` that nothing reserves and nothing times out.
	 *
	 * @param int[]  $ids    Row IDs.
	 * @param string $job_id Middleware job ID shared by all of them.
	 * @return int Rows updated.
	 */
	public function mark_awaiting_webhook_bulk( array $ids, $job_id ) {
		global $wpdb;

		$job_id = sanitize_text_field( $job_id );
		$ids    = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		if ( '' === $job_id || empty( $ids ) ) {
			return 0;
		}

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$updated      = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$this->table}
				SET status = %s, middleware_job_id = %s
				WHERE id IN ({$placeholders})",
				array_merge( array( self::STATUS_AWAITING_WEBHOOK, $job_id ), $ids )
			)
		);

		return false === $updated ? 0 : (int) $updated;
	}

	/**
	 * Store webhook payload and defer WooCommerce apply to background worker.
	 *
	 * @param int    $id           Row ID.
	 * @param array  $webhook_data Payload from middleware (product or order data).
	 * @param string $payload_key  Key under payload to store data (`product_data` or `order_data`).
	 * @return bool
	 */
	public function mark_webhook_received( $id, array $webhook_data, $payload_key = 'product_data' ) {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, payload FROM {$this->table} WHERE id = %d", $id ), ARRAY_A );
		if ( ! $row ) {
			return false;
		}

		$payload = json_decode( (string) $row['payload'], true );
		if ( ! is_array( $payload ) ) {
			$payload = array();
		}
		$key = sanitize_key( (string) $payload_key );
		if ( '' === $key ) {
			$key = 'product_data';
		}
		$payload[ $key ] = $webhook_data;

		return false !== $wpdb->update(
			$this->table,
			array(
				'status'  => self::STATUS_WEBHOOK_RECEIVED,
				'payload' => wp_json_encode( $payload ),
			),
			array( 'id' => $id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Reserve rows that received webhook payloads and are ready for local import.
	 *
	 * @param string $type  Request type.
	 * @param int    $limit Max rows to reserve.
	 * @return array
	 */
	public function reserve_webhook_received( $type, $limit = 1 ) {
		global $wpdb;
		$now = current_time( 'mysql' );
		$wpdb->query( 'START TRANSACTION' );
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, type, payload, attempts, max_attempts, middleware_job_id FROM {$this->table}
				WHERE type = %s AND status = %s AND available_at <= %s
				ORDER BY id ASC
				LIMIT %d
				FOR UPDATE",
				$type,
				self::STATUS_WEBHOOK_RECEIVED,
				$now,
				$limit
			),
			ARRAY_A
		);
		if ( empty( $rows ) ) {
			$wpdb->query( 'COMMIT' );
			return array();
		}
		$ids = array_map(
			function ( $r ) {
				return (int) $r['id'];
			},
			$rows
		);
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$this->table} SET status = %s, reserved_at = %s WHERE id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')',
				array_merge( array( self::STATUS_PROCESSING, $now ), $ids )
			)
		);
		$wpdb->query( 'COMMIT' );
		foreach ( $rows as &$r ) {
			$r['payload'] = json_decode( $r['payload'], true );
			if ( ! is_array( $r['payload'] ) ) {
				$r['payload'] = array();
			}
		}
		unset( $r );
		return $rows;
	}

	/**
	 * Get a row by middleware job ID (for webhook callback).
	 *
	 * @param string $job_id Middleware job ID.
	 * @param string $type   Optional type filter (e.g. order_export).
	 * @return array|null Row (id, type, payload, status, ...) or null.
	 */
	public function get_row_by_middleware_job_id( $job_id, $type = null ) {
		global $wpdb;
		$job_id = is_numeric( $job_id ) ? (string) $job_id : sanitize_text_field( (string) $job_id );
		if ( '' === $job_id ) {
			return null;
		}
		// Match middleware_job_id as string or int so DB column type doesn't cause misses.
		if ( $type ) {
			$row = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT id, type, payload, status, middleware_job_id FROM {$this->table}
					WHERE type = %s AND ( middleware_job_id = %s OR middleware_job_id = %d )
					LIMIT 1",
					$type,
					$job_id,
					absint( $job_id )
				),
				ARRAY_A
			);
		} else {
			$row = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT id, type, payload, status, middleware_job_id FROM {$this->table}
					WHERE ( middleware_job_id = %s OR middleware_job_id = %d )
					LIMIT 1",
					$job_id,
					absint( $job_id )
				),
				ARRAY_A
			);
		}
		if ( $row && ! empty( $row['payload'] ) ) {
			$row['payload'] = json_decode( $row['payload'], true );
			if ( ! is_array( $row['payload'] ) ) {
				$row['payload'] = array();
			}
		}
		return $row;
	}

	/**
	 * Get every row sharing a middleware job ID.
	 *
	 * A batched request covers N products under one job id, so its callback has to
	 * finalize N rows. `get_row_by_middleware_job_id()` stays the single-row lookup
	 * used by the order flows, which are still one row per job.
	 *
	 * Ordered by id so the first element is deterministic — callers that only need
	 * one row (orders) can keep treating `$rows[0]` as today's LIMIT 1 result.
	 *
	 * @param string      $job_id Middleware job ID.
	 * @param string|null $type   Optional type filter.
	 * @param int         $limit  Safety cap on rows returned.
	 * @return array List of rows with payload decoded; empty when none match.
	 */
	public function get_rows_by_middleware_job_id( $job_id, $type = null, $limit = 200 ) {
		global $wpdb;
		$job_id = is_numeric( $job_id ) ? (string) $job_id : sanitize_text_field( (string) $job_id );
		if ( '' === $job_id ) {
			return array();
		}
		$limit = max( 1, min( 500, (int) $limit ) );

		// Tolerate the column holding a numeric job id written as either type, but
		// ONLY when the job id really is numeric. Comparing a varchar column to an
		// integer makes MySQL cast the column, and every non-numeric value casts to
		// 0 — so an unconditional `= %d` matches every row whose job id is a
		// non-numeric string, not just this one.
		$is_numeric_job = ctype_digit( $job_id );

		$where  = 'middleware_job_id = %s';
		$params = array( $job_id );
		if ( $is_numeric_job ) {
			$where   .= ' OR middleware_job_id = %d';
			$params[] = absint( $job_id );
		}

		if ( $type ) {
			array_unshift( $params, $type );
			$sql = "SELECT id, type, payload, status, attempts, max_attempts, middleware_job_id FROM {$this->table}
				WHERE type = %s AND ( {$where} )
				ORDER BY id ASC
				LIMIT %d";
		} else {
			$sql = "SELECT id, type, payload, status, attempts, max_attempts, middleware_job_id FROM {$this->table}
				WHERE ( {$where} )
				ORDER BY id ASC
				LIMIT %d";
		}
		$params[] = $limit;

		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A );

		if ( ! is_array( $rows ) ) {
			return array();
		}
		foreach ( $rows as &$row ) {
			$row['payload'] = json_decode( (string) $row['payload'], true );
			if ( ! is_array( $row['payload'] ) ) {
				$row['payload'] = array();
			}
		}
		unset( $row );

		return $rows;
	}

	/**
	 * Find an active order_import row by Odoo sale.order id (race: webhook before middleware_job_id saved).
	 *
	 * @param int $odoo_order_id Odoo sale.order ID.
	 * @return array|null
	 */
	public function get_active_order_import_by_odoo_id( $odoo_order_id ) {
		global $wpdb;
		$odoo_order_id = absint( $odoo_order_id );
		if ( $odoo_order_id <= 0 ) {
			return null;
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, type, payload, status, middleware_job_id FROM {$this->table}
				WHERE type = %s AND status IN (%s, %s, %s, %s)
				ORDER BY id DESC
				LIMIT 50",
				self::TYPE_ORDER_IMPORT,
				self::STATUS_PENDING,
				self::STATUS_PROCESSING,
				self::STATUS_AWAITING_WEBHOOK,
				self::STATUS_WEBHOOK_RECEIVED
			),
			ARRAY_A
		);
		if ( empty( $rows ) ) {
			return null;
		}
		foreach ( $rows as $row ) {
			$payload = json_decode( (string) $row['payload'], true );
			if ( ! is_array( $payload ) ) {
				continue;
			}
			$row_odoo_id = isset( $payload['odoo_order_id'] ) ? absint( $payload['odoo_order_id'] ) : 0;
			if ( $row_odoo_id === $odoo_order_id ) {
				$row['payload'] = $payload;
				return $row;
			}
		}
		return null;
	}

	/**
	 * Attach middleware job id without changing status (race recovery).
	 *
	 * @param int    $id     Row ID.
	 * @param string $job_id Middleware job ID.
	 * @return bool
	 */
	public function set_middleware_job_id( $id, $job_id ) {
		global $wpdb;
		$job_id = sanitize_text_field( (string) $job_id );
		if ( '' === $job_id ) {
			return false;
		}
		return false !== $wpdb->update(
			$this->table,
			array( 'middleware_job_id' => $job_id ),
			array( 'id' => absint( $id ) ),
			array( '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Mark a row as completed.
	 *
	 * @param int $id Row ID.
	 * @return bool
	 */
	public function mark_completed( $id ) {
		global $wpdb;
		$now = current_time( 'mysql' );
		return false !== $wpdb->update(
			$this->table,
			array(
				'status'       => self::STATUS_COMPLETED,
				'processed_at' => $now,
				'error_message' => null,
			),
			array( 'id' => $id ),
			array( '%s', '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Rows that sent a request and have waited too long for its callback.
	 *
	 * A row parks in awaiting_webhook when the middleware accepts a job; the
	 * callback normally moves it on within seconds. One that has sat there
	 * beyond $age_seconds has lost its callback — store fatal during delivery,
	 * WAF, connector restart — and nothing else ever looks at it again.
	 *
	 * @param int $age_seconds How long a row may wait before it counts as stale.
	 * @param int $limit       Rows per call.
	 * @return array[] Rows: id, type, middleware_job_id, attempts, max_attempts.
	 */
	public function stale_awaiting_webhook( $age_seconds = 300, $limit = 10 ) {
		global $wpdb;

		$age_seconds = max( 60, (int) $age_seconds );
		$limit       = max( 1, min( 50, (int) $limit ) );

		// reserved_at is stamped when the row is sent to the middleware, so its
		// age is exactly how long the callback has been owed.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, type, middleware_job_id, attempts, max_attempts, reserved_at FROM {$this->table}
				 WHERE status = %s AND reserved_at < %s
				 ORDER BY reserved_at ASC
				 LIMIT %d",
				self::STATUS_AWAITING_WEBHOOK,
				$this->local_mysql( -$age_seconds ),
				$limit
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Mark a row as failed.
	 *
	 * @param int    $id      Row ID.
	 * @param string $message Error message.
	 * @return bool
	 */
	public function mark_failed( $id, $message = '' ) {
		global $wpdb;
		$now = current_time( 'mysql' );
		return false !== $wpdb->update(
			$this->table,
			array(
				'status'        => self::STATUS_FAILED,
				'processed_at'  => $now,
				'error_message' => $message,
			),
			array( 'id' => $id ),
			array( '%s', '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Release row for retry (increment attempts, set available_at, status back to pending).
	 *
	 * @param int $id     Row ID.
	 * @param int $delay_seconds Seconds until available again.
	 * @return bool
	 */
	public function release_for_retry( $id, $delay_seconds = 60, $reason = '', $count_attempt = true ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, attempts, max_attempts, created_at FROM {$this->table} WHERE id = %d", $id ), ARRAY_A );
		if ( ! $row ) {
			return false;
		}

		// A rate limit or a timeout says nothing about whether this row can ever
		// succeed, so it must not spend the attempt budget reserved for real
		// per-item errors. Charging it did: a 1,017-product export lost five
		// perfectly valid products to "Max attempts (5) reached" purely because
		// Odoo throttled them five times.
		//
		// Bounded by age instead of by count, so a permanently throttled row
		// still cannot spin forever.
		if ( ! $count_attempt ) {
			$max_age = (int) apply_filters( 'erp7sync_queue_transient_retry_max_age', 6 * HOUR_IN_SECONDS, $this->table );
			$created = ! empty( $row['created_at'] ) ? strtotime( $row['created_at'] ) : 0;
			if ( $created > 0 && ( time() - $created ) > $max_age ) {
				$reason = trim( (string) $reason );
				return $this->mark_failed(
					$id,
					sprintf(
						/* translators: 1: hours spent retrying, 2: last failure reason */
						__( 'Still failing temporarily after %1$d hours — last error: %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						max( 1, (int) round( $max_age / HOUR_IN_SECONDS ) ),
						'' !== $reason ? $reason : __( 'unknown', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
					)
				);
			}

			$available_at = $this->local_mysql( $delay_seconds );
			return false !== $wpdb->update(
				$this->table,
				array(
					'status'            => self::STATUS_PENDING,
					'reserved_at'       => null,
					'available_at'      => $available_at,
					'middleware_job_id' => null,
				),
				array( 'id' => $id ),
				array( '%s', '%s', '%s', '%s' ),
				array( '%d' )
			);
		}

		$attempts = (int) $row['attempts'] + 1;
		$max      = (int) $row['max_attempts'];
		if ( $attempts >= $max ) {
			// Keep WHY it failed. "Max attempts (5) reached" describes the
			// bookkeeping, not the problem, and it was the only thing left on the
			// row — so a screen showing "478 failed" could not say what went
			// wrong, and the reason had to be dug out of the log.
			$reason  = trim( (string) $reason );
			/* translators: %d: maximum number of attempts */
			$message = sprintf( __( 'Max attempts (%d) reached', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $max );
			if ( '' !== $reason ) {
				/* translators: 1: number of attempts, 2: last failure reason */
				$message = sprintf( __( 'Max attempts (%1$d) reached — last error: %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $max, $reason );
			}
			return $this->mark_failed( $id, $message );
		}
		// Must be on the same clock reserve_next() reads with, or the backoff is
		// either skipped or delayed by the site's UTC offset.
		$available_at = $this->local_mysql( $delay_seconds );
		return false !== $wpdb->update(
			$this->table,
			array(
				'status'       => self::STATUS_PENDING,
				'reserved_at'  => null,
				'attempts'     => $attempts,
				'available_at' => $available_at,
				// Drop the job id with the retry. Keeping it lets a late callback
				// from the abandoned job match this row and complete it, even though
				// the row is now queued for a fresh attempt — and once one job id
				// covers a whole batch, late callbacks stop being rare.
				'middleware_job_id' => null,
			),
			array( 'id' => $id ),
			array( '%s', '%s', '%d', '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Count pending rows for a type (or all types).
	 *
	 * @param string|null $type Optional type filter.
	 * @return int
	 */
	/**
	 * Cheap signature of the whole queue's state.
	 *
	 * One grouped query standing in for "did anything move?". The dispatcher
	 * compares it across a drain pass: identical means the pass achieved
	 * nothing, so looping again would only repeat it.
	 *
	 * Includes attempts, so a row that was retried — same status, new attempt
	 * count — still registers as progress.
	 *
	 * @return string Signature, or '' when the table is unavailable.
	 */
	public function state_signature() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			"SELECT type, status, COUNT(*) AS n, COALESCE( SUM( attempts ), 0 ) AS a
			FROM {$this->table} GROUP BY type, status ORDER BY type, status",
			ARRAY_A
		);
		if ( ! is_array( $rows ) ) {
			return '';
		}
		$parts = array();
		foreach ( $rows as $row ) {
			$parts[] = $row['type'] . ':' . $row['status'] . ':' . $row['n'] . ':' . $row['a'];
		}
		return implode( '|', $parts );
	}

	public function count_pending( $type = null ) {
		global $wpdb;
		if ( $type ) {
			return (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM {$this->table} WHERE type = %s AND status = %s AND available_at <= %s",
				$type,
				self::STATUS_PENDING,
				current_time( 'mysql' )
			) );
		}
		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$this->table} WHERE status = %s AND available_at <= %s",
			self::STATUS_PENDING,
			current_time( 'mysql' )
		) );
	}

	/**
	 * Count rows by status for a given type.
	 *
	 * @param string $type   Request type.
	 * @param string $status Status.
	 * @return int
	 */
	/**
	 * Count rows of a type/status created at or after a moment.
	 *
	 * The progress panel measures a run from the queue table, but the table keeps
	 * finished rows: counting every completed row of the type made a fresh run of
	 * 50 products start at "1019 of 1069 done" and show a full progress bar before
	 * it had sent anything. Scoping to the run's start fixes that without deleting
	 * history.
	 *
	 * @param string $type   Queue type.
	 * @param string $status Row status.
	 * @param string $since  MySQL datetime, site local. Empty means no bound.
	 * @return int
	 */
	public function count_by_status_since( $type, $status, $since = '' ) {
		global $wpdb;
		$type   = sanitize_text_field( (string) $type );
		$status = sanitize_text_field( (string) $status );
		if ( '' === $type || '' === $status ) {
			return 0;
		}
		$since = trim( (string) $since );
		// created_at is a DATETIME. A Unix timestamp here — which two flows used
		// to store — makes MySQL reject the whole query with "Incorrect DATETIME
		// value", so every status came back 0, the run read as having no rows at
		// all, and the widget silently fell back to the option counters this
		// method exists to replace. An unusable value means "no filter", not
		// "no rows".
		if ( '' === $since || ! preg_match( '/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}/', $since ) ) {
			return $this->count_by_status( $type, $status );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$this->table} WHERE type = %s AND status = %s AND created_at >= %s",
			$type,
			$status,
			$since
		) );
	}

	public function count_by_status( $type, $status ) {
		global $wpdb;
		$type   = sanitize_text_field( (string) $type );
		$status = sanitize_text_field( (string) $status );
		if ( '' === $type || '' === $status ) {
			return 0;
		}
		
		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$this->table} WHERE type = %s AND status = %s",
			$type,
			$status
		) );
	}

	/**
	 * How many rows sit in a status across every type.
	 *
	 * count_by_status() requires a type and returns 0 without one, which is
	 * right for per-flow reporting and wrong for the sweep: a callback outage
	 * strands rows of every kind at once, and the recovery has to size itself
	 * to the whole backlog.
	 *
	 * @param string $status Row status.
	 * @return int
	 */
	public function count_all_by_status( $status ) {
		global $wpdb;
		$status = sanitize_text_field( (string) $status );
		if ( '' === $status ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$this->table} WHERE status = %s",
			$status
		) );
	}

	/**
	 * Fail rows stuck in awaiting_webhook longer than the given age. Webhooks
	 * normally arrive within seconds; a row still waiting after several minutes
	 * means the middleware job died or its callback could not be delivered —
	 * leaving it active blocks the run from ever reaching "completed".
	 *
	 * @param string $type          Request type.
	 * @param int    $stale_minutes Age threshold in minutes (default 5).
	 * @return int Number of rows marked failed.
	 */
	/**
	 * Timestamp in the same clock the queue is read with.
	 *
	 * Every read compares against current_time( 'mysql' ) — site-local wall
	 * clock. Writers that used gmdate( ..., time() ) were therefore writing UTC
	 * into a local-clock column: on UTC+ sites retry backoff was skipped
	 * entirely (rows became eligible immediately) and on UTC- sites rows went
	 * invisible for the length of the offset.
	 *
	 * WordPress forces PHP's default timezone to UTC, so
	 * strtotime( current_time( 'mysql' ) ) yields the local wall clock as an
	 * epoch, and gmdate() formats it back without shifting it again.
	 *
	 * @param int $offset_seconds Seconds to add (negative for a past cutoff).
	 * @return string MySQL datetime on the site-local clock.
	 */
	private function local_mysql( $offset_seconds = 0 ) {
		return gmdate( 'Y-m-d H:i:s', strtotime( current_time( 'mysql' ) ) + (int) $offset_seconds );
	}

	public function fail_stale_awaiting_webhook( $type, $stale_minutes = 5 ) {
		global $wpdb;
		$this->ensure_table_exists();
		$type = sanitize_text_field( (string) $type );
		if ( '' === $type ) {
			return 0;
		}
		$stale_minutes = max( 1, absint( $stale_minutes ) );
		$cutoff        = $this->local_mysql( -1 * $stale_minutes * MINUTE_IN_SECONDS );
		$now           = current_time( 'mysql' );

		// A missing webhook usually means the service is pacing itself against
		// Odoo's rate limit, not that the item is unimportable — so send the row
		// back to pending and let it be dispatched again rather than discarding
		// it. Rows that have used up their attempts still fail for good, so a
		// genuinely dead job cannot loop forever.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$requeued = (int) $wpdb->query( $wpdb->prepare(
			"UPDATE {$this->table}
			SET status = %s, attempts = attempts + 1, reserved_at = NULL,
				available_at = %s, middleware_job_id = NULL,
				error_message = %s
			WHERE type = %s AND status = %s
			AND attempts + 1 < max_attempts
			AND COALESCE(processed_at, reserved_at, created_at) < %s",
			self::STATUS_PENDING,
			$now,
			__( 'No webhook within the timeout — re-queued for another attempt.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			$type,
			self::STATUS_AWAITING_WEBHOOK,
			$cutoff
		) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$affected = $wpdb->query( $wpdb->prepare(
			"UPDATE {$this->table}
			SET status = %s, error_message = %s, processed_at = %s
			WHERE type = %s AND status = %s
			AND COALESCE(processed_at, reserved_at, created_at) < %s",
			self::STATUS_FAILED,
			__( 'Timed out waiting for the middleware webhook.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			$now,
			$type,
			self::STATUS_AWAITING_WEBHOOK,
			$cutoff
		) );

		if ( $requeued > 0 && class_exists( 'ERP7Sync_Logger' ) ) {
			$logger = new ERP7Sync_Logger();
			$logger->info( sprintf( erp7sync_log_text( 'Webhook timeout: re-queued %d row(s) for another attempt.' ), $requeued ), 'queue' );
		}

		return false === $affected ? 0 : (int) $affected;
	}

	/**
	 * Latest activity timestamp across a type's ACTIVE rows (pending/processing/
	 * awaiting_webhook/webhook_received). Used to detect dead runs: active rows
	 * whose newest touch is old mean the run stalled (e.g. webhooks never arrived).
	 *
	 * @param string $type Request type.
	 * @return int Unix timestamp in WP local time (rows use current_time), or 0 when no active rows.
	 */
	public function get_last_activity_timestamp( $type ) {
		global $wpdb;
		$this->ensure_table_exists();
		$type = sanitize_text_field( (string) $type );
		if ( '' === $type ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$latest = $wpdb->get_var( $wpdb->prepare(
			"SELECT MAX(GREATEST(created_at, COALESCE(reserved_at, created_at), COALESCE(processed_at, created_at)))
			FROM {$this->table}
			WHERE type = %s AND status IN (%s, %s, %s, %s)",
			$type,
			self::STATUS_PENDING,
			self::STATUS_PROCESSING,
			self::STATUS_AWAITING_WEBHOOK,
			self::STATUS_WEBHOOK_RECEIVED
		) );
		return $latest ? (int) strtotime( $latest ) : 0;
	}

	/**
	 * Remove one row that turned out not to belong in its run.
	 *
	 * For a record the run should never have counted — a customer whose role
	 * the store stopped exporting after the run was queued. Failing it would
	 * report a failure nobody can act on; completing it would claim an export
	 * that did not happen.
	 *
	 * @param int $id Row id.
	 * @return int|false Rows deleted, or false on query failure.
	 */
	public function delete_row( $id ) {
		global $wpdb;
		return $wpdb->delete( $this->table, array( 'id' => absint( $id ) ), array( '%d' ) );
	}

	/**
	 * Delete pending and processing rows for a type (e.g. on "Stop Export").
	 *
	 * @param string $type Request type.
	 * @return int|false Number of rows deleted or false.
	 */
	public function delete_pending_by_type( $type ) {
		global $wpdb;
		return $wpdb->query( $wpdb->prepare(
			"DELETE FROM {$this->table} WHERE type = %s AND status IN (%s, %s, %s, %s)",
			$type,
			self::STATUS_PENDING,
			self::STATUS_PROCESSING,
			self::STATUS_AWAITING_WEBHOOK,
			self::STATUS_WEBHOOK_RECEIVED
		) );
	}

	/**
	 * Fail every unfinished row of a type with one reason.
	 *
	 * For answers that settle the whole run rather than one row — a plan that
	 * does not cover the feature, a blocked site. Deleting them would be
	 * tidier but leaves the store with a queue that emptied itself and no
	 * record of why; failing them keeps the reason beside each row.
	 *
	 * @param string $type   Request type.
	 * @param string $reason Message to record on each row.
	 * @return int|false Number of rows failed, or false on query failure.
	 */
	public function fail_pending_by_type( $type, $reason = '' ) {
		global $wpdb;
		return $wpdb->query( $wpdb->prepare(
			"UPDATE {$this->table} SET status = %s, processed_at = %s, error_message = %s
			 WHERE type = %s AND status IN (%s, %s, %s, %s)",
			self::STATUS_FAILED,
			current_time( 'mysql' ),
			$reason,
			$type,
			self::STATUS_PENDING,
			self::STATUS_PROCESSING,
			self::STATUS_AWAITING_WEBHOOK,
			self::STATUS_WEBHOOK_RECEIVED
		) );
	}

	/**
	 * Delete completed and failed rows for a type.
	 *
	 * Prevents the next import run from mixing prior completed/failed rows into progress totals
	 * (e.g. 93 old completed + 93 new pending showing as 50% on a “new” run).
	 *
	 * @param string $type Request type.
	 * @return int|false Number of rows deleted, or false on query failure.
	 */
	public function delete_completed_and_failed_for_type( $type ) {
		global $wpdb;
		$this->ensure_table_exists();
		$type = sanitize_text_field( (string) $type );
		if ( '' === $type ) {
			return 0;
		}
		$result = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$this->table} WHERE type = %s AND status IN (%s, %s)",
				$type,
				self::STATUS_COMPLETED,
				self::STATUS_FAILED
			)
		);
		return false === $result ? false : (int) $result;
	}

	/**
	 * Requeue rows stuck in "processing" for too long.
	 *
	 * This happens when a PHP fatal/timeout occurs after reserve_next() sets status=processing.
	 * We move those rows back to pending so the worker can retry them.
	 *
	 * If a row is already at/over max_attempts, we mark it failed instead of requeuing.
	 *
	 * @param int         $stale_minutes Minutes a row can stay in processing before considered stale.
	 * @param string|null $type          Optional type filter.
	 * @return array{requeued:int, failed:int} Counts of affected rows.
	 */
	/**
	 * Rows of a type that are actually moving.
	 *
	 * Like count_by_status() over the unfinished statuses, except that a row left
	 * in "processing" by a stopped run only counts while it is fresh. Three rows
	 * abandoned mid-pass by a stopped import read as a live import for the
	 * fifteen minutes until the reaper requeues them — long enough to refuse
	 * every export the shop owner started, each side reporting the other.
	 *
	 * @param string $type           Queue type.
	 * @param int    $fresh_minutes  How recently a reserved row must have been taken.
	 * @return int
	 */
	public function count_live_work( $type, $fresh_minutes = 2 ) {
		global $wpdb;
		$this->ensure_table_exists();

		$type          = sanitize_text_field( (string) $type );
		$fresh_minutes = max( 1, absint( $fresh_minutes ) );
		if ( '' === $type ) {
			return 0;
		}

		$cutoff = gmdate( 'Y-m-d H:i:s', strtotime( current_time( 'mysql' ) ) - ( $fresh_minutes * MINUTE_IN_SECONDS ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live queue state.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$this->table}
				 WHERE type = %s
				   AND ( status IN ( %s, %s, %s )
				         OR ( status = %s AND reserved_at IS NOT NULL AND reserved_at >= %s ) )",
				$type,
				self::STATUS_PENDING,
				self::STATUS_AWAITING_WEBHOOK,
				self::STATUS_WEBHOOK_RECEIVED,
				self::STATUS_PROCESSING,
				$cutoff
			)
		);
	}

	public function requeue_stale_processing( $stale_minutes = 15, $type = null ) {
		global $wpdb;
		$this->ensure_table_exists();

		$stale_minutes = max( 1, absint( $stale_minutes ) );
		$type          = $type ? sanitize_text_field( (string) $type ) : null;

		// reserved_at is written with current_time( 'mysql' ), so the cutoff has
		// to be on that same clock. With a UTC cutoff this compared wrong in both
		// directions: on UTC- sites it matched every in-flight row and yanked it
		// back to pending mid-request (duplicate imports/exports), and on UTC+
		// sites it never matched, so genuinely stuck rows were never recovered.
		$cutoff = $this->local_mysql( -1 * $stale_minutes * MINUTE_IN_SECONDS );
		$now    = current_time( 'mysql' );

		$failed_error = sprintf(
			/* translators: %d: number of minutes a job was stuck in processing */
			__( 'Stuck in processing for > %d minutes (max attempts reached)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			$stale_minutes
		);

		if ( $type ) {
			// First: mark rows that already reached max attempts as failed.
			$failed_count = (int) $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$this->table}
					SET status = %s, processed_at = %s, error_message = %s
					WHERE status = %s AND reserved_at IS NOT NULL AND reserved_at < %s
					AND attempts >= max_attempts AND type = %s",
					self::STATUS_FAILED,
					$now,
					$failed_error,
					self::STATUS_PROCESSING,
					$cutoff,
					$type
				)
			);

			// Then: requeue remaining stale processing rows.
			$requeued_count = (int) $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$this->table}
					SET status = %s, reserved_at = NULL, available_at = %s
					WHERE status = %s AND reserved_at IS NOT NULL AND reserved_at < %s
					AND attempts < max_attempts AND type = %s",
					self::STATUS_PENDING,
					$now,
					self::STATUS_PROCESSING,
					$cutoff,
					$type
				)
			);
		} else {
			// First: mark rows that already reached max attempts as failed.
			$failed_count = (int) $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$this->table}
					SET status = %s, processed_at = %s, error_message = %s
					WHERE status = %s AND reserved_at IS NOT NULL AND reserved_at < %s
					AND attempts >= max_attempts",
					self::STATUS_FAILED,
					$now,
					$failed_error,
					self::STATUS_PROCESSING,
					$cutoff
				)
			);

			// Then: requeue remaining stale processing rows.
			$requeued_count = (int) $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$this->table}
					SET status = %s, reserved_at = NULL, available_at = %s
					WHERE status = %s AND reserved_at IS NOT NULL AND reserved_at < %s
					AND attempts < max_attempts",
					self::STATUS_PENDING,
					$now,
					self::STATUS_PROCESSING,
					$cutoff
				)
			);
		}

		return array(
			'requeued' => max( 0, $requeued_count ),
			'failed'   => max( 0, $failed_count ),
		);
	}

	/**
	 * Delete completed/failed rows older than a given number of hours.
	 *
	 * Uses processed_at when present; falls back to created_at.
	 *
	 * @param int      $hours      Age threshold in hours (default: 2).
	 * @param string[] $keep_types Queue types to leave alone — those of a sync
	 *                             still running. Its finished rows are how the
	 *                             progress widget counts the run.
	 * @return int Number of rows deleted.
	 */
	public function delete_old_processed( $hours = 2, $keep_types = array() ) {
		global $wpdb;
		$this->ensure_table_exists();

		$hours = max( 1, absint( $hours ) );
		// processed_at / created_at are written on the local clock too, so a UTC
		// cutoff either never deleted (UTC+) or deleted completed rows early
		// (UTC-), which corrupts the "X imported, Y failed" run totals.
		$cutoff = $this->local_mysql( -1 * $hours * HOUR_IN_SECONDS );

		// A run that takes longer than $hours lost its oldest finished rows while
		// it was still going, and the widget, which counts the run's rows, showed
		// 12,074/14,454 for a 20,000 product import.
		$keep_types = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', (array) $keep_types ) ) ) );
		$keep_sql   = '';
		$args       = array( self::STATUS_COMPLETED, self::STATUS_FAILED, $cutoff, $cutoff );
		if ( $keep_types ) {
			$keep_sql = ' AND type NOT IN (' . implode( ', ', array_fill( 0, count( $keep_types ), '%s' ) ) . ')';
			$args     = array_merge( $args, $keep_types );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$deleted = (int) $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$this->table}
				WHERE status IN (%s, %s)
				AND (
					( processed_at IS NOT NULL AND processed_at < %s )
					OR ( processed_at IS NULL AND created_at < %s )
				){$keep_sql}",
				$args
			)
		);

		return max( 0, $deleted );
	}
}
// phpcs:enable
