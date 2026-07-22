<?php
/**
 * Company Helper for Odoo Integration
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Company Helper Class
 *
 * Handles company ID retrieval and multi-company detection (OPMC-style).
 */
class ERP7Sync_Company_Helper {

	/**
	 * Get current company ID from settings
	 *
	 * @return int|string Company ID or empty string if not set
	 */
	public static function get_current_company_id() {
		$settings = erp7sync_get_settings();
		return isset( $settings['company'] ) && ! empty( $settings['company'] )
			? absint( $settings['company'] )
			: '';
	}

	/**
	 * Get company condition for search operations (OPMC-style)
	 *
	 * @param int $multi_company Multi-company flag (1 = enabled, 0 = disabled).
	 * @return array Company condition array or empty array
	 */
	public static function get_company_condition( $multi_company ) {
		$conditions = array();

		if ( 1 == $multi_company ) {
			$company_id = self::get_current_company_id();
			if ( ! empty( $company_id ) ) {
				$conditions = array(
					'field_key'   => 'company_id',
					'field_value' => (int) $company_id,
					'operator'    => '=',
				);
			}
		}

		return $conditions;
	}

	/**
	 * Detect and store multi-company flag
	 *
	 * @return bool True if multi-company enabled, false otherwise
	 */
	public static function detect_multi_company() {
		$api = new ERP7Sync_API();
		$companies_result = $api->get_companies();

		if ( is_wp_error( $companies_result ) || empty( $companies_result['data'] ) ) {
			return false;
		}

		$companies = $companies_result['data'];
		$company_count = count( $companies );

		// Store multi-company flag (similar to OPMC)
		if ( $company_count > 1 ) {
			update_option( '_erp7sync_is_multi_company', 1 );
			return true;
		} else {
			update_option( '_erp7sync_is_multi_company', 0 );
			return false;
		}
	}
}

