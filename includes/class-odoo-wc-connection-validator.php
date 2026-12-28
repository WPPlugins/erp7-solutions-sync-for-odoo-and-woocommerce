<?php
/**
 * Connection Validator Class
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Connection Validator Class
 *
 * Handles validation and monitoring of Odoo API connections.
 */
class ERP7Sync_Connection_Validator {

	/**
	 * Check if connection is valid (cached only — does not run a live API test).
	 *
	 * Uses transient first; when empty, uses last-known status from option so UI shows
	 * correct state on load (e.g. "Connected" after a previous successful test).
	 *
	 * @return bool True if connection is valid, false otherwise.
	 */
	public static function is_connection_valid() {
		$status = get_transient( 'erp7sync_connection_status' );
		if ( false !== $status ) {
			return (bool) $status;
		}
		// Use last-known status so page load shows Connected/Failed instead of "Not Connected".
		$last = get_option( 'erp7sync_connection_status_last', false );
		return (bool) $last;
	}

	/**
	 * Validate connection to Odoo API.
	 *
	 * @return bool True if connection is valid, false otherwise.
	 */
	public static function validate_connection() {
		// Check if we're rate-limited (prevent excessive calls).
		$last_check = get_transient( 'erp7sync_last_connection_check' );
		if ( false !== $last_check ) {
			$time_since_last = time() - $last_check;
			// Don't check more than once per minute.
			if ( $time_since_last < 60 ) {
				$cached_status = get_transient( 'erp7sync_connection_status' );
				if ( false !== $cached_status ) {
					return $cached_status;
				}
				return false;
			}
		}

		set_transient( 'erp7sync_last_connection_check', time(), 60 );

		$api = new ERP7Sync_API();
		$result = $api->test_connection();

		if ( is_wp_error( $result ) ) {
			return false;
		}

		return isset( $result['success'] ) && $result['success'];
	}

	/**
	 * Get connection status information.
	 *
	 * @return array Connection status array with has_settings, is_valid, status_text, and last_test.
	 */
	public static function get_connection_status() {
		$settings = erp7sync_get_settings();

		$major_version = self::get_major_version( $settings );
		// Require saved Odoo credentials only (connector URL always has a runtime default).
		$has_settings  = ! empty( $settings['odoo_url'] ) &&
						! empty( $settings['odoo_database'] ) &&
						! empty( $settings['odoo_password'] );

		// Legacy backend requires username; JSON-2 (19+) only needs URL/DB/password.
		// Unknown version (0, pre-detection) is treated leniently: the connector
		// auto-detects the version on first contact and returns a clear error if a
		// 16-18 site is missing the username.
		if ( $major_version > 0 && $major_version < 19 ) {
			$has_settings = $has_settings && ! empty( $settings['odoo_username'] );
		}

		// Cache stores 1 (ok) or 0 (failed). Transient false = missing/expired → use last-known option.
		$cached = get_transient( 'erp7sync_connection_status' );
		if ( false === $cached ) {
			$cached = get_option( 'erp7sync_connection_status_last', null );
		}

		$is_valid       = $has_settings && ( 1 === (int) $cached );
		$last_test_time = (int) get_option( 'erp7sync_last_connection_test', 0 );
		$has_test       = null !== $cached || $last_test_time > 0;

		if ( ! $has_settings ) {
			$status_key  = 'not_configured';
			$status_text = __( 'Not Configured', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		} elseif ( $is_valid ) {
			$status_key  = 'connected';
			$status_text = __( 'Connected', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		} elseif ( $has_test ) {
			$status_key  = 'failed';
			$status_text = __( 'Connection Failed', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		} else {
			$status_key  = 'not_connected';
			$status_text = __( 'Not Connected', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		}

		$last_test = '';
		if ( $last_test_time ) {
			/* translators: %s: a time span, e.g. 5 mins */
			$last_test = sprintf( __( '%s ago', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), human_time_diff( $last_test_time, current_time( 'timestamp' ) ) );
		}

		return array(
			'has_settings' => $has_settings,
			'is_valid'      => $is_valid,
			'status_key'   => $status_key,
			'status_text'  => $status_text,
			'last_test'    => $last_test,
		);
	}

	/**
	 * Schedule connection monitoring cron job.
	 */
	public static function schedule_connection_monitoring() {
		// Throttle: only hit DB at most once per hour.
		$checked = get_transient( 'erp7sync_connection_monitor_scheduled' );
		if ( false !== $checked ) {
			return;
		}
		if ( ! wp_next_scheduled( 'erp7sync_connection_monitor' ) ) {
			wp_schedule_event( time(), 'hourly', 'erp7sync_connection_monitor' );
		}
		set_transient( 'erp7sync_connection_monitor_scheduled', time(), 3600 );
	}

	/**
	 * Monitor connection status (called by cron).
	 * Does not run a live connection test — test runs only on page load, Test Connection, or import/export.
	 */
	public static function monitor_connection_status() {
		// No-op: connection test is only run on explicit actions (Test Connection, import, export).
		return;
	}

	/**
	 * Update connection cache after an explicit test (e.g. Test Connection button or import/export).
	 *
	 * @param bool $is_valid Whether the connection test succeeded.
	 */
	public static function update_connection_cache( $is_valid ) {
		$value = $is_valid ? 1 : 0;
		set_transient( 'erp7sync_connection_status', $value, 900 );
		set_transient( 'erp7sync_last_connection_check', time(), 60 );
		update_option( 'erp7sync_connection_status_last', $value );

		// Export, Import Images and Test Connection all come through here.
		if ( $is_valid ) {
			erp7sync_recheck_missing_ecommerce_module();
		}
	}

	/**
	 * Run a live connection test and update the cache. Use only on page load, Test Connection, or import/export.
	 *
	 * @return bool True if connection is valid, false otherwise.
	 */
	public static function run_connection_test_and_update_cache() {
		$api    = new ERP7Sync_API();
		$result = $api->test_connection();
		$valid  = ! is_wp_error( $result ) && isset( $result['success'] ) && $result['success'];
		self::update_connection_cache( $valid );
		return $valid;
	}

	/**
	 * Clear connection cache (e.g. after settings change). Does not clear last-known option so UI still shows previous state until next test.
	 */
	public static function clear_connection_cache() {
		delete_transient( 'erp7sync_connection_status' );
		delete_transient( 'erp7sync_last_connection_check' );
	}

	/**
	 * Normalize major version from detected or configured values.
	 *
	 * @param array $settings Settings array.
	 * @return int
	 */
	private static function get_major_version( $settings ) {
		$detected   = get_option( 'erp7sync_version', '' );
		if ( empty( $detected ) ) {
			$detected = get_option( 'erp7sync_odoo_version', '' );
		}

		$configured = isset( $settings['version'] ) ? $settings['version'] : '';
		$value      = ! empty( $detected ) ? $detected : $configured;

		if ( is_numeric( $value ) ) {
			return absint( $value );
		}

		if ( preg_match( '/(\\d+)/', (string) $value, $matches ) ) {
			return absint( $matches[1] );
		}

		return 0;
	}
}
