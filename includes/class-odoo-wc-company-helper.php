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
	 * Which company the store works in: the Odoo user's default, or the one it selected.
	 *
	 * 'default' leaves the choice to Odoo: new records go to the API user's
	 * default company, and searches cover every company that user can reach.
	 * 'selected' holds every call to the company chosen in Configuration.
	 *
	 * A store that has never made the choice keeps what it had before there
	 * was one: a company already selected was being stamped on records, so it
	 * reads as 'selected'; no company reads as 'default'.
	 *
	 * @return string 'default' or 'selected'.
	 */
	public static function get_company_mode() {
		$settings = erp7sync_get_settings();
		$mode     = isset( $settings['company_mode'] ) ? (string) $settings['company_mode'] : '';
		if ( 'default' === $mode || 'selected' === $mode ) {
			return $mode;
		}
		return ! empty( $settings['company'] ) ? 'selected' : 'default';
	}

	/**
	 * Get current company ID from settings
	 *
	 * Empty when the store uses the Odoo user's default company: nothing is
	 * stamped or filtered by company then, and Odoo decides.
	 *
	 * @return int|string Company ID or empty string if not set
	 */
	public static function get_current_company_id() {
		if ( 'selected' !== self::get_company_mode() ) {
			return '';
		}
		$settings = erp7sync_get_settings();
		return isset( $settings['company'] ) && ! empty( $settings['company'] )
			? absint( $settings['company'] )
			: '';
	}

	/**
	 * The company the connector should hold every Odoo call to, or 0 for none.
	 *
	 * Sent on login and register. Only on a multi-company Odoo: with a single
	 * company there is nothing to hold a call to, and a stale id would make
	 * Odoo refuse every call as an "unauthorized or invalid company".
	 *
	 * @return int
	 */
	public static function get_restricted_company_id() {
		if ( 1 !== (int) get_option( '_erp7sync_is_multi_company', 0 ) ) {
			return 0;
		}
		return (int) self::get_current_company_id();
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

