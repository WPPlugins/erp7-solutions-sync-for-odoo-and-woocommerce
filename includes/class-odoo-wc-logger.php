<?php
/**
 * Logger Class
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom odoo_logs table from $wpdb->prefix.

/**
 * Logger Class
 *
 * Handles logging of Odoo integration activities.
 */
class ERP7Sync_Logger {

	/**
	 * Constructor
	 */
	public function __construct() {
	}

	/**
	 * Log table name, looked up on each use.
	 *
	 * It used to be read once, here in the constructor, so a logger built when
	 * the plugin loaded kept writing to the table it saw then. Looked up each
	 * time, every logger follows erp7sync_db_table() — which is how the test
	 * runner keeps the suites' lines out of the site's Sync Logs.
	 *
	 * @return string
	 */
	private function table_name() {
		return esc_sql( erp7sync_db_table( 'odoo_logs' ) );
	}

	/**
	 * Log a message
	 *
	 * @param string $message Log message.
	 * @param string $type Log type (info, error, warning, debug).
	 * @param string $context Context (product, order, customer, etc.).
	 */
	public function log( $message, $type = 'info', $context = '' ) {
		global $wpdb;

		// Mirror into the live admin console before the level filter and the
		// dedupe throttle below. The console is not the DB log: it must show
		// per-item info lines that never persist at the default log level.
		if ( function_exists( 'erp7sync_sync_log_capture' ) ) {
			erp7sync_sync_log_capture( $message, $type, $context );
		}

		// Get log level setting (unified settings or legacy option).
		$log_level = function_exists( 'erp7sync_get_setting' ) ? erp7sync_get_setting( 'log_level', 'info' ) : get_option( 'erp7sync_log_level', 'info' );
		if ( ! in_array( $log_level, array( 'debug', 'info', 'warning', 'error' ), true ) ) {
			$log_level = 'info';
		}

		// Define log level priorities ('success' and 'activity' rank like 'info').
		// 'failed' ranks with 'error' on purpose: it is a different KIND of event
		// (an item the store could not sync, not a fault in the plugin), but it
		// still has to survive a store that has turned the log level down to
		// errors only — otherwise import failures become invisible.
		$levels = array(
			'debug'    => 0,
			'info'     => 1,
			'success'  => 1,
			'activity' => 1,
			'warning'  => 2,
			'failed'   => 3,
			'error'    => 3,
		);
		if ( ! isset( $levels[ $type ] ) ) {
			$type = 'info';
		}

		// Only log if type priority is >= setting priority.
		if ( $levels[ $type ] < $levels[ $log_level ] ) {
			return;
		}

		// Persist to DB: success/warning/error always — customers must see key
		// outcomes (e.g. "Order exported") at the default log level, not only
		// problems. Plain info/debug rows persist only when log_level is 'debug'.
		// 'activity' is the plain-language per-item trail ("Order #1234 exported").
		// It ranks like info so it is not noisy, but it must persist at the
		// default log level — otherwise a store owner who has not enabled debug
		// sees only a single "completed: N imported" line and no record of what
		// actually synced.
		$persist_to_db = in_array( $type, array( 'success', 'activity', 'warning', 'failed', 'error' ), true )
			|| ( 'debug' === $log_level && in_array( $type, array( 'info', 'debug' ), true ) );
		if ( ! $persist_to_db ) {
			return;
		}

		// Rate limit: do not insert the same message more than once per 60 seconds
		// to avoid flood.
		$dedupe_key = md5( $type . '|' . $context . '|' . $message );
		if ( $this->recently_logged( $dedupe_key ) ) {
			return;
		}

		if ( ! $this->ensure_log_table() ) {
			if ( class_exists( 'WC_Logger' ) ) {
				$wc_logger = wc_get_logger();
				$wc_logger->error( "Odoo logs table doesn't exist: {$this->table_name()}. Message: {$message}", array( 'source' => 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			}
			return;
		}

		$result = $wpdb->insert(
			$this->table_name(),
			array(
				'log_message' => $message,
				'log_type' => $type,
				'log_context' => $context,
				'log_time' => current_time( 'mysql' ),
			),
			array( '%s', '%s', '%s', '%s' )
		);

		if ( false !== $result ) {
			$this->remember_logged( $dedupe_key );
			if ( function_exists( 'erp7sync_touch_last_sync' ) ) {
				erp7sync_touch_last_sync( $context, $type );
			}
		}

		// Check if insert failed.
		if ( false === $result ) {
			// Log to WooCommerce logger as fallback.
			if ( class_exists( 'WC_Logger' ) ) {
				$wc_logger = wc_get_logger();
				$error_msg = $wpdb->last_error ? $wpdb->last_error : 'Unknown database error';
				$wc_logger->error( "Failed to insert log into {$this->table_name()}: {$error_msg}. Message: {$message}", array( 'source' => 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			}
		}

		// Mirror into WooCommerce's own log files — but only with debug mode on.
		//
		// This used to copy every error row unconditionally. A store's own data
		// problems (a variant with no internal reference, a SKU already taken)
		// are reported in this plugin's Logs tab, where the owner is looking;
		// duplicating each one into wc-logs writes a second file per day that
		// nobody reads and that nothing prunes. On a large import that is tens
		// of thousands of lines of disk for no added information.
		//
		// The WooCommerce mirror is a debugging aid — for the times a developer
		// needs plugin logs alongside WooCommerce's own — so it follows the
		// debug-mode switch. Note the fallbacks above deliberately stay
		// unconditional: those fire when this table is unusable, and dropping
		// them would mean losing the message entirely.
		if ( in_array( $type, array( 'error', 'failed' ), true )
			&& class_exists( 'WC_Logger' )
			&& $this->is_debug_mode() ) {
			$wc_logger = wc_get_logger();
			$wc_logger->error( $message, array( 'source' => 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}
	}

	/**
	 * Confirm the logs table exists (and is migrated) without SHOW TABLES on every insert.
	 *
	 * @return bool
	 */
	private function ensure_log_table() {
		static $ready = null;
		if ( true === $ready ) {
			return true;
		}
		if ( get_transient( 'erp7sync_odoo_logs_table_ok' ) ) {
			$ready = true;
			return true;
		}

		global $wpdb;

		$table_exists = $wpdb->get_var(
			$wpdb->prepare(
				'SHOW TABLES LIKE %s',
				$this->table_name()
			)
		);

		if ( ! $table_exists ) {
			if ( function_exists( 'erp7sync_create_tables' ) ) {
				erp7sync_create_tables();
			}
			$table_exists = $wpdb->get_var(
				$wpdb->prepare(
					'SHOW TABLES LIKE %s',
					$this->table_name()
				)
			);
		} elseif ( function_exists( 'erp7sync_migrate_logs_table' ) ) {
			erp7sync_migrate_logs_table();
		}

		if ( ! $table_exists ) {
			$ready = false;
			return false;
		}

		set_transient( 'erp7sync_odoo_logs_table_ok', 1, DAY_IN_SECONDS );
		$ready = true;
		return true;
	}

	/**
	 * Whether the store has debug mode switched on.
	 *
	 * @return bool
	 */
	private function is_debug_mode() {
		if ( function_exists( 'erp7sync_get_setting' ) ) {
			return (bool) erp7sync_get_setting( 'debug_mode', false );
		}
		$settings = get_option( 'erp7sync_integration_settings', array() );
		if ( is_array( $settings ) && isset( $settings['debug_mode'] ) ) {
			return (bool) $settings['debug_mode'];
		}
		return (bool) get_option( 'erp7sync_debug_mode', false );
	}

	/**
	 * Log info message
	 *
	 * @param string $message Log message.
	 * @param string $context Log context.
	 */
	public function info( $message, $context = '' ) {
		$this->log( $message, 'info', $context );
	}

	/**
	 * Log success message (green badge in the Logs tab; the "Success" filter
	 * option matches these rows).
	 *
	 * @param string $message Log message.
	 * @param string $context Log context.
	 */
	public function success( $message, $context = '' ) {
		$this->log( $message, 'success', $context );
	}

	/**
	 * Plain-language record of one item syncing, for store owners.
	 *
	 * Persists at the default log level, unlike info(). Volume is one row per
	 * item, so it is filterable for very large catalogues — see
	 * erp7sync_log_item().
	 *
	 * @param string $message Human-readable message.
	 * @param string $context Log context slug.
	 * @return void
	 */
	public function activity( $message, $context = '' ) {
		$this->log( $message, 'activity', $context );
	}

	/**
	 * Log error message
	 *
	 * @param string $message Log message.
	 * @param string $context Log context.
	 */
	public function error( $message, $context = '' ) {
		$this->log( $message, 'error', $context );
	}

	/**
	 * Record one item the store could not sync.
	 *
	 * Distinct from error(): nothing is broken here. The connection worked, the
	 * data came back, and this one product/order simply cannot be applied — an
	 * Odoo variant with no internal reference, a SKU already taken. Store owners
	 * read those as "fix this record", not "the plugin is failing", and a Logs
	 * tab that paints them the same red as a dead connection buries the
	 * failures that do need attention.
	 *
	 * @param string $message Log message.
	 * @param string $context Log context.
	 */
	public function failed( $message, $context = '' ) {
		$this->log( $message, 'failed', $context );
	}

	/**
	 * Log warning message
	 *
	 * @param string $message Log message.
	 * @param string $context Log context.
	 */
	public function warning( $message, $context = '' ) {
		$this->log( $message, 'warning', $context );
	}

	/**
	 * Log debug message
	 *
	 * @param string $message Log message.
	 * @param string $context Log context.
	 */
	public function debug( $message, $context = '' ) {
		$this->log( $message, 'debug', $context );
	}

	/**
	 * Get logs with pagination
	 *
	 * @param int    $page Page number.
	 * @param int    $per_page Items per page.
	 * @param string $type Filter by type.
	 * @param string $context Filter by context.
	 * @return array
	 */
	public function get_logs( $page = 1, $per_page = 50, $type = '', $context = '' ) {
		global $wpdb;

		// Check if table exists first.
		$table_exists = $wpdb->get_var(
			$wpdb->prepare(
				'SHOW TABLES LIKE %s',
				$this->table_name()
			)
		);

		if ( ! $table_exists ) {
			// Try to create it.
			if ( function_exists( 'erp7sync_create_tables' ) ) {
				erp7sync_create_tables();
			}
			// Return empty result if table still doesn't exist.
			return array(
				'logs' => array(),
				'total' => 0,
				'page' => $page,
				'per_page' => $per_page,
				'total_pages' => 0,
			);
		}

		$offset = ( $page - 1 ) * $per_page;
		$where = array( '1=1' );
		$values = array();

		if ( ! empty( $type ) ) {
			$where[] = 'log_type = %s';
			$values[] = $type;
		}

		if ( ! empty( $context ) ) {
			$where[] = 'log_context = %s';
			$values[] = $context;
		}

		$where_clause = implode( ' AND ', $where );

		// Get total count.
		$total_query = "SELECT COUNT(*) FROM `{$this->table_name()}` WHERE {$where_clause}";
		if ( ! empty( $values ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query is prepared with placeholders
			$total_query = $wpdb->prepare( $total_query, $values );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared above; table name set via esc_sql in constructor.
		$total = (int) $wpdb->get_var( $total_query );

		// Get logs.
		$logs_query = "SELECT * FROM `{$this->table_name()}` WHERE {$where_clause} ORDER BY log_time DESC LIMIT %d OFFSET %d";
		$query_values = $values;
		$query_values[] = $per_page;
		$query_values[] = $offset;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared with placeholders; table name set via esc_sql in constructor.
		$logs = $wpdb->get_results( $wpdb->prepare( $logs_query, $query_values ) );

		// Check for query errors.
		if ( $wpdb->last_error ) {
			// Log error to WooCommerce logger as fallback.
			if ( class_exists( 'WC_Logger' ) ) {
				$wc_logger = wc_get_logger();
				$wc_logger->error( "Error fetching logs from {$this->table_name()}: {$wpdb->last_error}", array( 'source' => 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			}
		}

		return array(
			'logs' => $logs ? $logs : array(),
			'total' => $total,
			'page' => $page,
			'per_page' => $per_page,
			'total_pages' => $total > 0 ? ceil( $total / $per_page ) : 0,
		);
	}

	/**
	 * Clear logs older than X days
	 *
	 * @param int $days Days to keep.
	 * @return int|false Number of rows deleted, or false on error.
	 */
	public function clear_old_logs( $days = 7 ) {
		global $wpdb;

		$date = gmdate( 'Y-m-d H:i:s', strtotime( "-{$days} days" ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is safe, cannot use placeholder
		return $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$this->table_name()} WHERE log_time < %s",
				$date
			)
		);
	}

	/**
	 * Get all logs (no pagination)
	 *
	 * @return array
	 */
	public function get_all_logs() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is safe, cannot use placeholder
		return $wpdb->get_results(
			"SELECT * FROM {$this->table_name()} ORDER BY log_time DESC"
		);
	}

	/**
	 * Clear logs (alias for clear_all_logs for compatibility)
	 *
	 * @return bool
	 */
	public function clear_logs() {
		return $this->clear_all_logs();
	}

	/**
	 * Clear all logs
	 *
	 * @return bool True when cleared (or table missing); false on DB error.
	 */
	public function clear_all_logs() {
		global $wpdb;

		$table = erp7sync_db_table( 'odoo_logs' );

		// Underscores are wildcards in LIKE — use esc_like so the real table is found.
		$table_exists = $wpdb->get_var(
			$wpdb->prepare(
				'SHOW TABLES LIKE %s',
				$wpdb->esc_like( $table )
			)
		);

		if ( ! $table_exists ) {
			return true;
		}

		// Prefer DELETE (works without DROP privilege). Backticks avoid reserved-name issues.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from erp7sync_db_table().
		$result = $wpdb->query( "DELETE FROM `{$table}`" );

		if ( false === $result && $wpdb->last_error ) {
			// Fallback for locked/large tables or privilege quirks.
			$wpdb->last_error = '';
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from erp7sync_db_table().
			$result = $wpdb->query( "TRUNCATE TABLE `{$table}`" );
		}

		if ( false === $result && $wpdb->last_error ) {
			if ( class_exists( 'WC_Logger' ) ) {
				$wc_logger = wc_get_logger();
				$wc_logger->error(
					"Failed to clear logs from {$table}: {$wpdb->last_error}",
					array( 'source' => 'erp7-solutions-sync-for-odoo-and-woocommerce' )
				);
			}
			return false;
		}

		// 0 rows deleted is still success.
		return true;
	}

	/**
	 * Test if logging is working
	 *
	 * @return array Test result with status and message
	 */
	public function test_logging() {
		global $wpdb;

		$result = array(
			'table_exists' => false,
			'insert_works' => false,
			'read_works' => false,
			'message' => '',
			'errors' => array(),
		);

		// Check if table exists.
		$table_exists = $wpdb->get_var(
			$wpdb->prepare(
				'SHOW TABLES LIKE %s',
				$this->table_name()
			)
		);

		if ( ! $table_exists ) {
			// Try to create it.
			if ( function_exists( 'erp7sync_create_tables' ) ) {
				erp7sync_create_tables();
				$table_exists = $wpdb->get_var(
					$wpdb->prepare(
						'SHOW TABLES LIKE %s',
						$this->table_name()
					)
				);
			}
		} elseif ( function_exists( 'erp7sync_migrate_logs_table' ) ) {
			// Table exists, check if it needs migration.
			erp7sync_migrate_logs_table();
		}

		$result['table_exists'] = (bool) $table_exists;

		if ( ! $table_exists ) {
			$result['message'] = "Table {$this->table_name()} does not exist and could not be created";
			$result['errors'][] = "Table missing: {$this->table_name()}";
			return $result;
		}

		// Check if log_context column exists.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is safe, cannot use placeholder
		$column_exists = $wpdb->get_results(
			$wpdb->prepare(
				"SHOW COLUMNS FROM {$this->table_name()} LIKE %s",
				'log_context'
			)
		);

		if ( empty( $column_exists ) ) {
			// Try to migrate.
			if ( function_exists( 'erp7sync_migrate_logs_table' ) ) {
				erp7sync_migrate_logs_table();
				// Check again.
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is safe, cannot use placeholder
				$column_exists = $wpdb->get_results(
					$wpdb->prepare(
						"SHOW COLUMNS FROM {$this->table_name()} LIKE %s",
						'log_context'
					)
				);
			}

			if ( empty( $column_exists ) ) {
				$result['message'] = 'Table exists but log_context column is missing';
				$result['errors'][] = 'Column missing: log_context. Migration may have failed. Error: ' . ( $wpdb->last_error ? $wpdb->last_error : 'Unknown error' );
				return $result;
			}
		}

		// Test insert.
		$test_message = 'Logger test - ' . current_time( 'mysql' );
		$insert_result = $wpdb->insert(
			$this->table_name(),
			array(
				'log_message' => $test_message,
				'log_type' => 'info',
				'log_context' => 'system',
				'log_time' => current_time( 'mysql' ),
			),
			array( '%s', '%s', '%s', '%s' )
		);

		if ( false === $insert_result ) {
			$result['errors'][] = $wpdb->last_error ? $wpdb->last_error : 'Insert failed with unknown error';
			$result['message'] = 'Insert test failed';
			return $result;
		}

		$result['insert_works'] = true;
		$insert_id = $wpdb->insert_id;

		// Test read.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is safe, cannot use placeholder
		$read_result = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$this->table_name()} WHERE id = %d",
				$insert_id
			)
		);

		if ( $read_result && $read_result->log_message === $test_message ) {
			$result['read_works'] = true;
			$result['message'] = 'Logger is working correctly';
		} else {
			$result['errors'][] = 'Read test failed - inserted log not found';
			$result['message'] = 'Insert works but read failed';
		}

		// Clean up test log.
		$wpdb->delete( $this->table_name(), array( 'id' => $insert_id ), array( '%d' ) );

		return $result;
	}

	/**
	 * Seconds a message is suppressed for after being written.
	 */
	const DEDUPE_TTL = 60;

	/**
	 * Cache group / option name for the flood-control marks.
	 */
	const DEDUPE_GROUP  = 'erp7sync_log_dedupe';
	const DEDUPE_OPTION = 'erp7sync_log_dedupe';

	/**
	 * Let this exact message be written again, even within the minute.
	 *
	 * For lines that close a run: two runs a few seconds apart end with the
	 * same words, and the second one's verdict was dropped as a repeat, so the
	 * log showed no end to it at all (QA 19 Oct).
	 *
	 * @param string $type    Log type.
	 * @param string $context Log context.
	 * @param string $message Message.
	 * @return void
	 */
	public function allow_repeat( $type, $context, $message ) {
		$key = md5( $type . '|' . $context . '|' . $message );
		if ( wp_using_ext_object_cache() ) {
			wp_cache_delete( $key, self::DEDUPE_GROUP );
			return;
		}
		$marks = get_option( self::DEDUPE_OPTION, array() );
		if ( is_array( $marks ) && isset( $marks[ $key ] ) ) {
			unset( $marks[ $key ] );
			update_option( self::DEDUPE_OPTION, $marks, false );
		}
	}

	/**
	 * Has this exact message been written in the last minute?
	 *
	 * Uses the object cache when one is persistent, so flood control costs no
	 * database work at all. Otherwise it falls back to ONE row holding every
	 * mark, rather than a transient per message: a message is unique per
	 * type+context+text, so a large import minted thousands of two-row
	 * transients that nothing ever read again and only WordPress's daily sweep
	 * removed — 13,700 of them on this store.
	 *
	 * @param string $key Message hash.
	 * @return bool
	 */
	private function recently_logged( $key ) {
		if ( wp_using_ext_object_cache() ) {
			return (bool) wp_cache_get( $key, self::DEDUPE_GROUP );
		}

		$marks = get_option( self::DEDUPE_OPTION, array() );
		if ( ! is_array( $marks ) || ! isset( $marks[ $key ] ) ) {
			return false;
		}

		return (int) $marks[ $key ] > time();
	}

	/**
	 * Record that this message was just written.
	 *
	 * The fallback prunes expired marks on every write, so the single row stays
	 * proportional to the messages actually in flight rather than growing with
	 * everything the store has ever logged.
	 *
	 * A lost race here costs one duplicate log line, which is why this does not
	 * lock: correctness of the log outweighs perfect flood control.
	 *
	 * @param string $key Message hash.
	 * @return void
	 */
	private function remember_logged( $key ) {
		if ( wp_using_ext_object_cache() ) {
			wp_cache_set( $key, 1, self::DEDUPE_GROUP, self::DEDUPE_TTL );
			return;
		}

		$marks = get_option( self::DEDUPE_OPTION, array() );
		$marks = is_array( $marks ) ? $marks : array();
		$now   = time();

		foreach ( $marks as $existing => $expires ) {
			if ( (int) $expires <= $now ) {
				unset( $marks[ $existing ] );
			}
		}

		$marks[ $key ] = $now + self::DEDUPE_TTL;

		// autoload 'no': this is written constantly and read only when logging.
		update_option( self::DEDUPE_OPTION, $marks, false );
	}
}
