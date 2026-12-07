<?php
/**
 * API Service Class - Facade/Router for Backend Implementations
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * API Service Class
 *
 * Acts as a facade/router that delegates to the appropriate backend implementation
 * (legacy connector or JSON-2 direct API) based on Odoo version and configuration.
 */
class ERP7Sync_API {

	const BACKEND_LEGACY = 'legacy_connector';
	const BACKEND_JSON2  = 'json2_direct';

	/**
	 * Logger instance.
	 *
	 * @var ERP7Sync_Logger
	 */
	private $logger;

	/**
	 * Cached settings array.
	 *
	 * @var array
	 */
	private $settings;

	/**
	 * Cached backend selection.
	 *
	 * @var string|null
	 */
	private $resolved_backend = null;

	/**
	 * Backend instance (lazy-loaded).
	 *
	 * @var ERP7Sync_API_Base|null
	 */
	private $backend_instance = null;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->logger = new ERP7Sync_Logger();
	}

	/**
	 * Get cached settings (single place to pull unified settings).
	 *
	 * @return array
	 */
	private function get_settings() {
		if ( null === $this->settings ) {
			$this->settings = erp7sync_get_settings();
		}

		return $this->settings;
	}

	/**
	 * Normalize version string to "major.minor".
	 *
	 * @param string $version Raw version string.
	 * @return array { normalized: string, major: int }
	 */
	private function normalize_version( $version ) {
		$normalized = '';
		$major = 0;

		if ( empty( $version ) ) {
			return array(
				'normalized' => '',
				'major'      => 0,
			);
		}

		if ( is_numeric( $version ) ) {
			$version_int = absint( $version );
			// Validate reasonable version range (Odoo versions are typically 8-25)
			if ( $version_int >= 8 && $version_int <= 25 ) {
				$normalized = $version_int . '.0';
				$major      = $version_int;
			}
		} elseif ( is_string( $version ) ) {
			// Odoo Online reports its rolling releases as "saas~19.4".
			$version = preg_replace( '/^\s*saas~/i', '', $version );
			// First try to match standard version format: X.Y or X.Y.Z
			if ( preg_match( '/^(\\d{1,2})\\.(\\d{1,2})(?:\\.(\\d+))?/', $version, $matches ) ) {
				$major_int = absint( $matches[1] );
				// Validate reasonable version range
				if ( $major_int >= 8 && $major_int <= 25 ) {
					$major      = $major_int;
					$normalized = $matches[1] . '.' . $matches[2];
				}
			} elseif ( preg_match( '/^(\\d{1,2})(?![\\d\\.])/', $version, $matches ) ) {
				// Match standalone version number (not part of larger number)
				// e.g., "19" but not "300" or "19.0.1" (already handled above)
				$major_int = absint( $matches[1] );
				if ( $major_int >= 8 && $major_int <= 25 ) {
					$major      = $major_int;
					$normalized = $matches[1] . '.0';
				}
			}
		}

		return array(
			'normalized' => $normalized,
			'major'      => $major,
		);
	}

	/**
	 * Get effective Odoo version (detected preferred, fallback to configured).
	 *
	 * @return array { detected: string, configured: string, normalized: string, major: int }
	 */
	private function get_effective_odoo_version() {
		$settings           = $this->get_settings();
		$configured_version = isset( $settings['version'] ) ? $settings['version'] : '';
		$detected_version   = get_option( 'erp7sync_version', '' );

		if ( empty( $detected_version ) ) {
			// Backward compatible key name.
			$detected_version = get_option( 'erp7sync_odoo_version', '' );
		}

		// Try detected version first, but validate it
		$version_to_use = $configured_version; // Default to configured
		$detected_normalized = null;
		$valid_detected_version = ''; // Only store valid detected versions
		
		if ( ! empty( $detected_version ) ) {
			$detected_normalized = $this->normalize_version( $detected_version );
			// Only use detected version if it's valid (has normalized value and reasonable major version)
			if ( ! empty( $detected_normalized['normalized'] ) && $detected_normalized['major'] >= 8 && $detected_normalized['major'] <= 25 ) {
				$version_to_use = $detected_version;
				$valid_detected_version = $detected_version; // Store valid version
			} else {
				// Invalid detected version - log, clear it, and fall back to configured
				$this->logger->warning( sprintf( erp7sync_log_text( 'Invalid detected version "%s" (normalized: %s, major: %d). Clearing invalid version and using configured version instead.' ), $detected_version, $detected_normalized['normalized'] ?? 'empty', $detected_normalized['major'] ?? 0 ), 'api' );
				// Clear invalid detected versions from database
				delete_option( 'erp7sync_version' );
				delete_option( 'erp7sync_odoo_version' );
			}
		}

		// Normalize the version we're actually using
		$normalized = $this->normalize_version( $version_to_use );
		
		// If configured version is also invalid, try to use it anyway but log a warning
		if ( empty( $normalized['normalized'] ) && ! empty( $configured_version ) ) {
			$this->logger->warning( sprintf( erp7sync_log_text( 'Configured version "%s" could not be normalized. Backend selection may default to legacy.' ), $configured_version ), 'api' );
		}

		return array(
			'detected'   => $valid_detected_version ? $valid_detected_version : '', // Only return valid detected version
			'configured' => $configured_version,
			'normalized' => $normalized['normalized'],
			'major'      => $normalized['major'],
		);
	}

	/**
	 * Determine which backend to use.
	 *
	 * Odoo Unified Connector: always use the JSON-2 / middleware implementation so Odoo version
	 * differences are handled by the Node connector, not split PHP backends.
	 *
	 * @return string One of BACKEND_* constants.
	 */
	public function get_connection_backend() {
		if ( null !== $this->resolved_backend ) {
			return $this->resolved_backend;
		}

		$version = $this->get_effective_odoo_version();
		$backend = self::BACKEND_JSON2;

		$backend = apply_filters( 'erp7sync_connection_backend', $backend, $version );
		$this->resolved_backend = $backend;

		$this->logger->debug(
			sprintf(
				'Unified connector: backend %s (Odoo version hint — detected: %s, configured: %s, normalized: %s, major: %d)',
				$backend,
				$version['detected'] ? $version['detected'] : 'none',
				$version['configured'] ? $version['configured'] : 'none',
				$version['normalized'] ? $version['normalized'] : 'none',
				$version['major']
			),
			'api'
		);

		return $backend;
	}

	/**
	 * Get the backend instance (lazy initialization).
	 *
	 * Public so Pro can call catalog methods on the JSON2 Pro backend, e.g.
	 * `$api->get_backend()->sync_products( ... )`.
	 *
	 * @return ERP7Sync_API_Base Backend instance.
	 */
	/**
	 * Forward calls for methods this facade does not wrap to the backend.
	 *
	 * The Pro add-on's backend (ERP7Sync_API_JSON2_Pro) adds catalog methods
	 * (e.g. get_product_template_ids_for_import) that callers invoke through
	 * this facade; without forwarding, those calls fatal with
	 * "Call to undefined method ERP7Sync_API::...".
	 *
	 * @param string $name Method name.
	 * @param array  $args Arguments.
	 * @return mixed|WP_Error WP_Error when the backend lacks the method too.
	 */
	public function __call( $name, $args ) {
		$backend = $this->get_backend();
		if ( $backend && method_exists( $backend, $name ) ) {
			return call_user_func_array( array( $backend, $name ), $args );
		}
		return new WP_Error(
			'unknown_api_method',
			sprintf(
				/* translators: %s: method name */
				__( 'API method "%s" is not available on the active backend.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				$name
			)
		);
	}

	public function get_backend() {
		if ( null !== $this->backend_instance ) {
			return $this->backend_instance;
		}

		// Unified connector: always JSON2/middleware (Odoo version handled by connector server).
		// Pro add-on may replace with ERP7Sync_API_JSON2_Pro (catalog sync methods).
		$this->resolved_backend = self::BACKEND_JSON2;
		$class                 = apply_filters( 'erp7sync_api_json2_class', 'ERP7Sync_API_JSON2' );
		if ( ! is_string( $class ) || ! class_exists( $class ) ) {
			$class = 'ERP7Sync_API_JSON2';
		}
		$this->backend_instance = new $class();

		return $this->backend_instance;
	}

	/**
	 * Clear backend cache (useful when settings change).
	 */
	public function clear_backend_cache() {
		$this->resolved_backend = null;
		$this->backend_instance = null;
	}

	/**
	 * Test API connection.
	 *
	 * @return array Connection test result with success status and message.
	 */
	public function test_connection() {
		// For JSON-2 connections (Odoo 19+), try to fetch version first to get accurate backend selection
		$settings = $this->get_settings();
		$configured_version = isset( $settings['version'] ) ? trim( $settings['version'] ) : '';
		
		// If configured version is 19+, try JSON-2 first by fetching version directly from Odoo
		if ( ! empty( $configured_version ) ) {
			$configured_normalized = $this->normalize_version( $configured_version );
			if ( $configured_normalized['major'] >= 19 ) {
				// Try to fetch version from Odoo to get accurate detection
				// This will be done by the JSON-2 backend's test_connection method
				$this->resolved_backend = null; // Clear cache to force re-evaluation
			}
		}
		
		return $this->get_backend()->test_connection();
	}

	/**
	 * Authenticate with the API.
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure.
	 */
	public function authenticate() {
		return $this->get_backend()->authenticate();
	}

	/**
	 * Register with the API (legacy only).
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure.
	 */
	public function register() {
		$backend = $this->get_connection_backend();
		if ( self::BACKEND_JSON2 === $backend ) {
			// JSON-2 doesn't use registration, just return true
			return true;
		}
		// Legacy backend has register method
		if ( method_exists( $this->get_backend(), 'register' ) ) {
			return $this->get_backend()->register();
		}
		return true;
	}

	/**
	 * Make API request.
	 *
	 * @param string $method HTTP method.
	 * @param string $endpoint API endpoint.
	 * @param array  $data Request data.
	 * @param int    $retry_count Current retry count.
	 * @return array|WP_Error Response data or WP_Error on failure.
	 */
	public function request( $method, $endpoint, $data = array(), $retry_count = 0 ) {
		return $this->get_backend()->request( $method, $endpoint, $data, $retry_count );
	}

	/**
	 * Sync order to Odoo.
	 *
	 * @param int|WC_Order $order Order ID or WC_Order object.
	 * @return array|WP_Error Response data or WP_Error on failure.
	 */
	public function sync_order( $order ) {
		return $this->get_backend()->sync_order( $order );
	}

	/**
	 * Sync refund/credit note to Odoo.
	 *
	 * @param array $refund_data Refund data array.
	 * @return array|WP_Error Response data or WP_Error on failure.
	 */
	public function sync_refund( $refund_data ) {
		return $this->get_backend()->sync_refund( $refund_data );
	}

	/**
	 * Execute generic callmethod requests
	 *
	 * @param string $model Odoo model name.
	 * @param string $method Method name.
	 * @param array  $params Method parameters.
	 * @param array  $options Additional options.
	 * @return array|WP_Error Response data or WP_Error on failure.
	 */
	public function call_method( $model, $method, $params = array(), $options = array() ) {
		return $this->get_backend()->call_method( $model, $method, $params, $options );
	}

	/**
	 * Legacy search endpoint (matches odoo-connector-server used by master plugin).
	 *
	 * @param string $model Odoo model name.
	 * @param array  $conditions Search conditions.
	 * @param int    $limit Result limit.
	 * @param int    $offset Result offset.
	 * @param array  $fields Fields to return.
	 * @return array|WP_Error Response data or WP_Error on failure.
	 */
	public function search_legacy( $model, $conditions = array(), $limit = 0, $offset = 0, $fields = array() ) {
		$backend = $this->get_connection_backend();
		if ( self::BACKEND_JSON2 === $backend ) {
			// JSON-2 backend doesn't have search_legacy, use search_records instead
			return $this->search_records( $model, $conditions, $limit, $offset );
		}
		// Legacy backend has search_legacy method
		if ( method_exists( $this->get_backend(), 'search_legacy' ) ) {
			return $this->get_backend()->search_legacy( $model, $conditions, $limit, $offset, $fields );
		}
		return $this->search_records( $model, $conditions, $limit, $offset );
	}

	/**
	 * Legacy search_count endpoint.
	 *
	 * @param string $model Odoo model name.
	 * @param array  $conditions Search conditions.
	 * @return int|WP_Error Count or WP_Error on failure.
	 */
	public function search_count_legacy( $model, $conditions = array() ) {
		$backend = $this->get_connection_backend();
		if ( self::BACKEND_JSON2 === $backend ) {
			// JSON-2 backend doesn't have search_count_legacy, use search_records and count
			$ids = $this->search_records( $model, $conditions );
			if ( is_wp_error( $ids ) ) {
				return $ids;
			}
			return count( $ids );
		}
		// Legacy backend has search_count_legacy method
		if ( method_exists( $this->get_backend(), 'search_count_legacy' ) ) {
			return $this->get_backend()->search_count_legacy( $model, $conditions );
		}
		// Fallback: use search_records and count
		$ids = $this->search_records( $model, $conditions );
		if ( is_wp_error( $ids ) ) {
			return $ids;
		}
		return count( $ids );
	}

	/**
	 * Get sale order IDs for import (same flow as product import: uses connector search).
	 * Legacy: search_legacy (POST /odoo/search). JSON2: search_records. No custom endpoint needed.
	 *
	 * @param array $conditions Search conditions (e.g. [ ['state', 'in', ['cancel','done','draft','sale','sent']] ]).
	 * @param int   $limit      Max number of IDs to return.
	 * @param int   $offset     Pagination offset.
	 * @return array|WP_Error Array of order IDs or WP_Error on failure.
	 */
	public function get_sale_order_ids_for_import( $conditions = array(), $limit = 50, $offset = 0 ) {
		if ( method_exists( $this->get_backend(), 'get_sale_order_ids_for_import' ) ) {
			return $this->get_backend()->get_sale_order_ids_for_import( $conditions, $limit, $offset );
		}
		$result = $this->search_records( 'sale.order', $conditions, $limit, $offset );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return is_array( $result ) ? array_map( 'absint', array_filter( $result ) ) : array();
	}

	/**
	 * Run a search query.
	 *
	 * @param string $model Odoo model name.
	 * @param array  $conditions Search conditions.
	 * @param int    $limit Result limit.
	 * @param int    $offset Result offset.
	 * @return array|WP_Error Array of IDs or WP_Error on failure.
	 */
	public function search_records( $model, $conditions = array(), $limit = 0, $offset = 0 ) {
		return $this->get_backend()->search_records( $model, $conditions, $limit, $offset );
	}

	/**
	 * Fetch sale order IDs from Odoo for import (via connector API when available, else search_records).
	 * Used when starting order import: connector fetches orders from Odoo, plugin then creates the queue.
	 *
	 * @param int   $limit  Max number of order IDs to return.
	 * @param int   $offset Pagination offset.
	 * @param array $states Sale order states (e.g. ['cancel', 'done', 'draft', 'sale', 'sent']).
	 * @return array|WP_Error Array of order IDs or WP_Error on failure.
	 */
	public function fetch_orders_for_import( $limit = 50, $offset = 0, $states = array() ) {
		if ( empty( $states ) ) {
			$states = array( 'cancel', 'done', 'draft', 'sale', 'sent' );
		}
		if ( method_exists( $this->get_backend(), 'fetch_orders_for_import' ) ) {
			$order_ids = $this->get_backend()->fetch_orders_for_import( $limit, $offset, $states );
			// If connector doesn't have the endpoint (e.g. 404), fall back to search so import still works.
			if ( is_wp_error( $order_ids ) ) {
				$this->logger->info(
					sprintf( erp7sync_log_text( 'fetch_orders_for_import failed (%s), falling back to search_records' ), $order_ids->get_error_message() ),
					'api'
				);
			} else {
				return $order_ids;
			}
		}
		$conditions = array( array( 'state', 'in', $states ) );
		$result = $this->search_records( 'sale.order', $conditions, $limit, $offset );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return is_array( $result ) ? array_map( 'absint', $result ) : array();
	}

	/**
	 * Search and retrieve records.
	 *
	 * @param string $model Odoo model name.
	 * @param array  $conditions Search conditions.
	 * @param array  $fields Fields to return.
	 * @param int    $limit Result limit.
	 * @param int    $offset Result offset.
	 * @param string $order Sort order.
	 * @return array|WP_Error Array of records or WP_Error on failure.
	 */
	public function search_read( $model, $conditions = array(), $fields = array(), $limit = 100, $offset = 0, $order = '' ) {
		return $this->get_backend()->search_read( $model, $conditions, $fields, $limit, $offset, $order );
	}

	/**
	 * Create a record.
	 *
	 * @param string $model Odoo model name.
	 * @param array  $data Record data.
	 * @return int|WP_Error Created record ID or WP_Error on failure.
	 */
	public function create_record( $model, $data ) {
		return $this->get_backend()->create_record( $model, $data );
	}

	/**
	 * Update records.
	 *
	 * @param string    $model Odoo model name.
	 * @param int|array $ids Record ID(s).
	 * @param array     $data Update data.
	 * @return array|WP_Error Updated record count or WP_Error on failure.
	 */
	public function update_record( $model, $ids, $data ) {
		return $this->get_backend()->update_record( $model, $ids, $data );
	}

	/**
	 * Delete records.
	 *
	 * @param string    $model Odoo model name.
	 * @param int|array $ids Record ID(s).
	 * @return array|WP_Error Deleted record count or WP_Error on failure.
	 */
	public function delete_record( $model, $ids ) {
		return $this->get_backend()->delete_record( $model, $ids );
	}

	/**
	 * Import a single order from Odoo by sale order ID.
	 *
	 * @param int $order_id Sale order ID from Odoo.
	 * @return array|WP_Error Order data or error.
	 */
	public function import_order( $order_id ) {
		return $this->get_backend()->import_order( $order_id );
	}

	/**
	 * Import minimal order data from Odoo (for product checking).
	 *
	 * @param int $order_id Sale order ID from Odoo.
	 * @return array|WP_Error Minimal order data or error.
	 */
	public function import_order_minimal( $order_id ) {
		if ( method_exists( $this->get_backend(), 'import_order_minimal' ) ) {
			return $this->get_backend()->import_order_minimal( $order_id );
		}
		// Fallback: return full order data if minimal method doesn't exist
		return $this->get_backend()->import_order( $order_id );
	}

	/**
	 * Fetch list of companies from Odoo.
	 *
	 * @return array|WP_Error Array of companies or WP_Error on failure.
	 */
	public function get_companies() {
		return $this->get_backend()->get_companies();
	}

	/**
	 * Fetch warehouses.
	 *
	 * @param int|null $company_id Company ID to filter by.
	 * @return array|WP_Error Array of warehouses or WP_Error on failure.
	 */
	public function get_warehouses( $company_id = null ) {
		return $this->get_backend()->get_warehouses( $company_id );
	}

	/**
	 * Fetch price lists.
	 *
	 * @param int|null $company_id Company ID to filter by.
	 * @return array|WP_Error Array of price lists or WP_Error on failure.
	 */
	public function get_price_lists( $company_id = null ) {
		return $this->get_backend()->get_price_lists( $company_id );
	}

	/**
	 * Fetch currencies.
	 *
	 * @return array|WP_Error Array of currencies or WP_Error on failure.
	 */
	public function get_currencies() {
		return $this->get_backend()->get_currencies();
	}

	/**
	 * Fetch accounts.
	 *
	 * @param int|null $company_id Company ID to filter by.
	 * @param array    $types Account types to filter by.
	 * @return array|WP_Error Array of accounts or WP_Error on failure.
	 */
	public function get_accounts( $company_id = null, $types = array() ) {
		return $this->get_backend()->get_accounts( $company_id, $types );
	}

	/**
	 * Fetch Odoo shipping carriers (delivery.carrier). Here as well as on the
	 * backend because the cache manager resolves entities against this class.
	 *
	 * @param int|null $company_id Company ID to filter by.
	 * @return array|WP_Error
	 */
	public function get_shipping_carriers( $company_id = null ) {
		$backend = $this->get_backend();
		if ( ! method_exists( $backend, 'get_shipping_carriers' ) ) {
			return new WP_Error( 'unsupported', __( 'Shipping carriers are not available on this connection.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}
		return $backend->get_shipping_carriers( $company_id );
	}

	/**
	 * Fetch Odoo sales teams (crm.team).
	 *
	 * The cache manager resolves entities against THIS class, not the backend,
	 * so a backend-only method leaves the entity permanently uncached and its
	 * dropdown empty.
	 *
	 * @param int|null $company_id Company ID to filter by.
	 * @return array|WP_Error Array of sales teams or WP_Error on failure.
	 */
	public function get_sales_teams( $company_id = null ) {
		$backend = $this->get_backend();
		if ( ! method_exists( $backend, 'get_sales_teams' ) ) {
			return new WP_Error( 'unsupported', __( 'Sales teams are not available on this connection.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}
		return $backend->get_sales_teams( $company_id );
	}

	/**
	 * Fetch the languages installed in Odoo (res.lang).
	 *
	 * @return array|WP_Error Array of languages or WP_Error on failure.
	 */
	/**
	 * Every country Odoo knows, through whichever backend this connection uses.
	 *
	 * @since 2.3.7
	 *
	 * @return array|WP_Error
	 */
	public function get_countries() {
		$backend = $this->get_backend();
		if ( ! method_exists( $backend, 'get_countries' ) ) {
			return new WP_Error( 'unsupported', __( 'Odoo countries are not available on this connection.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}
		return $backend->get_countries();
	}

	public function get_languages() {
		$backend = $this->get_backend();
		if ( ! method_exists( $backend, 'get_languages' ) ) {
			return new WP_Error( 'unsupported', __( 'Odoo languages are not available on this connection.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}
		return $backend->get_languages();
	}

	/**
	 * Fetch analytic accounts/cost centers.
	 *
	 * @param int|null $company_id Company ID to filter by.
	 * @return array|WP_Error Array of cost centers or WP_Error on failure.
	 */
	public function get_cost_centers( $company_id = null ) {
		return $this->get_backend()->get_cost_centers( $company_id );
	}

	/**
	 * Fetch taxes.
	 *
	 * @param int|null $company_id Company ID to filter by.
	 * @param string   $usage Tax usage type (sale, purchase, etc.).
	 * @return array|WP_Error Array of taxes or WP_Error on failure.
	 */
	public function get_tax_templates( $company_id = null, $usage = 'sale' ) {
		return $this->get_backend()->get_tax_templates( $company_id, $usage );
	}

	/**
	 * Fetch territories (states).
	 *
	 * @return array|WP_Error Array of territories or WP_Error on failure.
	 */
	public function get_territories() {
		return $this->get_backend()->get_territories();
	}

	/**
	 * Fetch customer groups.
	 *
	 * @return array|WP_Error Array of customer groups or WP_Error on failure.
	 */
	public function get_customer_groups() {
		return $this->get_backend()->get_customer_groups();
	}

	/**
	 * Fetch item/product categories.
	 *
	 * @return array|WP_Error Array of product categories or WP_Error on failure.
	 */
	public function get_item_groups() {
		return $this->get_backend()->get_item_groups();
	}

	/**
	 * Fetch units of measure.
	 *
	 * @return array|WP_Error Array of UOMs or WP_Error on failure.
	 */
	public function get_uoms() {
		return $this->get_backend()->get_uoms();
	}

	/**
	 * Fetch fiscal positions.
	 *
	 * @param int|null $company_id Company ID to filter by.
	 * @return array|WP_Error Array of fiscal positions or WP_Error on failure.
	 */
	public function get_fiscal_positions( $company_id = null ) {
		return $this->get_backend()->get_fiscal_positions( $company_id );
	}

	/**
	 * Fetch journals.
	 *
	 * @param int|null $company_id Company ID to filter by.
	 * @param string   $type Journal type.
	 * @return array|WP_Error Array of journals or WP_Error on failure.
	 */
	public function get_journals( $company_id = null, $type = 'sale' ) {
		return $this->get_backend()->get_journals( $company_id, $type );
	}

	/**
	 * Fetch payment terms.
	 *
	 * @return array|WP_Error Array of payment terms or WP_Error on failure.
	 */
	public function get_payment_terms() {
		return $this->get_backend()->get_payment_terms();
	}
}