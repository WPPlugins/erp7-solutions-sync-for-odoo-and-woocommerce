<?php
/**
 * Cache Manager for Odoo Data
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cache Manager for Odoo Data
 *
 * Handles caching of Odoo API data to reduce API calls.
 */
class ERP7Sync_Cache_Manager {

	/**
	 * Cache expiration time (24 hours)
	 */
	const CACHE_EXPIRATION = DAY_IN_SECONDS;

	/**
	 * Cache key prefix
	 */
	const CACHE_PREFIX = 'erp7sync_wc_cache_';

	/**
	 * Transient holding id => parent id for the Odoo companies, read from the
	 * company list. Kept outside $cache_types because nothing shows it or
	 * refreshes it on its own: it is cleared with the companies it came from.
	 */
	const COMPANY_PARENTS_TRANSIENT = 'erp7sync_company_parents';

	/**
	 * Option holding type => expiry timestamp, written by set_data().
	 */
	const EXPIRY_OPTION = 'erp7sync_wc_cache_expiry';

	/**
	 * Available cache types
	 *
	 * @var array
	 */
	private static $cache_types = array(
		'companies',
		'warehouses',
		'price_lists',
		'currencies',
		'sales_teams',
		'shipping_carriers',
		'tax_templates',
		'item_groups',
		'fiscal_positions',
		'journals',
		'payment_terms',
		'languages',
		// Countries belong with the rest: they describe the Odoo this store
		// talks to, not anything about the records being synced, and the answer
		// has not changed in years. Registered here so the Cache tab can show
		// and clear them like every other lookup.
		'countries',
		// 'cost_centers', 'territories', 'customer_groups' and 'uoms' were
		// listed here and nothing in the plugin ever read them. They are
		// ERPNext vocabulary left over from the code this started as, and the
		// only thing they did was appear on the Cache tab as data types to
		// refresh — inviting an operator to fetch and clear things that do not
		// exist for this integration. The fetchers stay on the API classes;
		// only the cache registry stops advertising them.
	);

	/**
	 * Get cached data
	 *
	 * @param string $type Cache type.
	 * @param bool   $auto_refresh Whether to auto-refresh if cache doesn't exist. Default true.
	 * @return mixed|false Cached data or false if not found
	 */
	public static function get_data( $type, $auto_refresh = true ) {
		if ( ! in_array( $type, self::$cache_types, true ) ) {
			return false;
		}

		$cache_key = self::CACHE_PREFIX . $type;
		$cached_data = get_transient( $cache_key );

		if ( false !== $cached_data ) {
			return $cached_data;
		}

		// Only auto-refresh if requested
		if ( $auto_refresh ) {
			return self::refresh_cache( $type );
		}

		return false;
	}

	/**
	 * Peek cached data without triggering a refresh.
	 *
	 * @param string $type Cache type.
	 * @return mixed|false Cached data or false if not found
	 */
	public static function peek_cache( $type ) {
		if ( ! in_array( $type, self::$cache_types, true ) ) {
			return false;
		}

		$cache_key = self::CACHE_PREFIX . $type;
		$cached_data = get_transient( $cache_key );

		return false !== $cached_data ? $cached_data : false;
	}

	/**
	 * Set cached data
	 *
	 * @param string $type Cache type.
	 * @param mixed  $data Data to cache.
	 * @return bool True on success, false on failure
	 */
	public static function set_data( $type, $data ) {
		if ( ! in_array( $type, self::$cache_types, true ) ) {
			return false;
		}

		$cache_key = self::CACHE_PREFIX . $type;
		$stored    = set_transient( $cache_key, $data, self::CACHE_EXPIRATION );

		// Every company list Odoo answers passes through here, so this is
		// where the plugin learns which company is a branch of which. A sync
		// lookup needs that and cannot wait for an admin screen to ask Odoo
		// again, so it is kept somewhere a cache flush cannot take it.
		if ( 'companies' === $type && class_exists( 'ERP7Sync_Company_Helper' ) && method_exists( 'ERP7Sync_Company_Helper', 'remember_parent_map' ) ) {
			ERP7Sync_Company_Helper::remember_parent_map( $data );
		}

		// Our own note of when this expires, for the Cache tab. WordPress only
		// writes a `_transient_timeout_` option when transients live in the
		// database; with a persistent object cache there is none, and every
		// type read as "Expired" however recently it was refreshed.
		if ( $stored ) {
			$expiry          = get_option( self::EXPIRY_OPTION, array() );
			$expiry          = is_array( $expiry ) ? $expiry : array();
			$expiry[ $type ] = time() + self::CACHE_EXPIRATION;
			update_option( self::EXPIRY_OPTION, $expiry, false );
		}

		return $stored;
	}

	/**
	 * Refresh cache for a specific type
	 *
	 * @param string $type Cache type.
	 * @return mixed|false Refreshed data or false on failure
	 */
	public static function refresh_cache( $type ) {
		if ( ! in_array( $type, self::$cache_types, true ) ) {
			return false;
		}

		try {
			$api = new ERP7Sync_API();
			$method_map = array(
				'companies' => 'get_companies',
				'warehouses' => 'get_warehouses',
				'price_lists' => 'get_price_lists',
				'currencies' => 'get_currencies',
				'sales_teams' => 'get_sales_teams',
				'shipping_carriers' => 'get_shipping_carriers',
				'tax_templates' => 'get_tax_templates',
				'customer_groups' => 'get_customer_groups',
				'item_groups' => 'get_item_groups',
				'uoms' => 'get_uoms',
				'fiscal_positions' => 'get_fiscal_positions',
				'journals' => 'get_journals',
				'payment_terms' => 'get_payment_terms',
				'languages' => 'get_languages',
				'countries' => 'get_countries',
			);

			if ( ! isset( $method_map[ $type ] ) ) {
				return false;
			}

			$method = $method_map[ $type ];
			if ( ! method_exists( $api, $method ) ) {
				return false;
			}

			// Always use the API method to ensure proper data formatting.
			// The API methods format the data with proper id/name structure.
			$result = $api->$method();

			if ( is_wp_error( $result ) ) {
				if ( class_exists( 'ERP7Sync_Logger' ) ) {
					( new ERP7Sync_Logger() )->warning( 'Odoo Cache Manager: ' . $result->get_error_message(), 'cache' );
				}
				return false;
			}

			$items = array();
			if ( $result && isset( $result['data'] ) ) {
				$items = $result['data'];
			} elseif ( is_array( $result ) ) {
				$items = $result;
			}

			if ( ! empty( $items ) ) {
				self::set_data( $type, $items );
				return $items;
			}

			return false;
		} catch ( Exception $e ) {
			if ( class_exists( 'ERP7Sync_Logger' ) ) {
				( new ERP7Sync_Logger() )->warning( 'Odoo Cache Manager: Error refreshing cache for ' . $type . ': ' . $e->getMessage(), 'cache' );
			}
			return false;
		}
	}

	/**
	 * Refresh all caches
	 *
	 * @return array Results for each cache type
	 */
	public static function refresh_all_caches() {
		$results = array();

		foreach ( self::$cache_types as $type ) {
			$results[ $type ] = self::refresh_cache( $type );
		}

		return $results;
	}

	/**
	 * Clear cache for a specific type or all types
	 *
	 * @param string|null $type Cache type or null for all.
	 * @return bool True on success, false on failure
	 */
	public static function clear_cache( $type = null ) {
		if ( null === $type ) {
			// Clear all caches.
			foreach ( self::$cache_types as $cache_type ) {
				$cache_key = self::CACHE_PREFIX . $cache_type;
				delete_transient( $cache_key );
			}
			// Service-provided content shares the same "refresh everything" intent.
			if ( function_exists( 'erp7sync_flush_announcement_cache' ) ) {
				erp7sync_flush_announcement_cache();
			}
			delete_transient( 'erp7sync_connector_pricing_plans' );
			// Also the "a plans fetch just failed" back-off, so clearing caches
			// really does retry the connector instead of serving the last list.
			delete_transient( 'erp7sync_connector_pricing_plans_retry' );
			delete_transient( 'erp7sync_connector_pricing_addons' );
			delete_transient( 'erp7sync_social_proof' );
			// The product field lists are cached outside $cache_types, but a
			// merchant clearing every cache means them too — this is the lever
			// they reach for after changing something in Odoo.
			if ( function_exists( 'erp7sync_flush_product_field_caches' ) ) {
				erp7sync_flush_product_field_caches();
			}
			self::forget_company_hierarchy();
			return true;
		}

		if ( ! in_array( $type, self::$cache_types, true ) ) {
			return false;
		}

		$cache_key = self::CACHE_PREFIX . $type;
		delete_transient( $cache_key );
		if ( 'companies' === $type ) {
			self::forget_company_hierarchy();
		}
		return true;
	}

	/**
	 * Forget which company is a branch of which.
	 *
	 * The hierarchy is worked out from the company list and kept beside it, so
	 * it goes whenever that list does. A merchant who has just added a branch
	 * in Odoo reaches for one of the clear buttons, and a stale hierarchy
	 * would leave the tax and journal dropdowns looking exactly as wrong as
	 * they did before it was pressed.
	 *
	 * @return void
	 */
	private static function forget_company_hierarchy() {
		delete_transient( self::COMPANY_PARENTS_TRANSIENT );
	}

	/**
	 * Get cache status for all types
	 *
	 * @return array Cache status information
	 */
	public static function get_cache_status() {
		$status = array();
		$expiry = get_option( self::EXPIRY_OPTION, array() );
		$expiry = is_array( $expiry ) ? $expiry : array();

		foreach ( self::$cache_types as $type ) {
			$cache_key = self::CACHE_PREFIX . $type;
			$cached_data = get_transient( $cache_key );
			$timeout = (int) get_option( '_transient_timeout_' . $cache_key );
			if ( ! $timeout && false !== $cached_data ) {
				$timeout = isset( $expiry[ $type ] ) ? (int) $expiry[ $type ] : 0;
			}

			$status[ $type ] = array(
				'label' => self::get_cache_type_label( $type ),
				'exists' => false !== $cached_data,
				'count' => false !== $cached_data ? ( is_array( $cached_data ) ? count( $cached_data ) : 1 ) : 0,
				'expires_in' => $timeout ? max( 0, $timeout - time() ) : 0,
				'expires_at' => $timeout ? date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timeout ) : '',
			);
		}

		return $status;
	}

	/**
	 * The name of a cached list, as the Cache tab shows it.
	 *
	 * @param string $type Cache type.
	 * @return string
	 */
	public static function get_cache_type_label( $type ) {
		$labels = array(
			'companies'        => __( 'Companies', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'warehouses'       => __( 'Warehouses', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'price_lists'      => __( 'Price lists', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'currencies'       => __( 'Currencies', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'sales_teams'      => __( 'Sales teams', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'shipping_carriers' => __( 'Shipping carriers', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'tax_templates'    => __( 'Taxes', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'item_groups'      => __( 'Product categories', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'fiscal_positions' => __( 'Fiscal positions', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'journals'         => __( 'Journals', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'payment_terms'    => __( 'Payment terms', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'languages'        => __( 'Languages', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		);
		return isset( $labels[ $type ] ) ? $labels[ $type ] : ucwords( str_replace( '_', ' ', (string) $type ) );
	}

	/**
	 * Get cache size information
	 *
	 * @return array Cache size information
	 */
	public static function get_cache_size_info() {
		$total_items = 0;
		$total_types = 0;

		foreach ( self::$cache_types as $type ) {
			$cache_key = self::CACHE_PREFIX . $type;
			$cached_data = get_transient( $cache_key );

			if ( false !== $cached_data ) {
				$total_types++;
				$total_items += is_array( $cached_data ) ? count( $cached_data ) : 1;
			}
		}

		return array(
			'total_types' => $total_types,
			'total_items' => $total_items,
			'available_types' => count( self::$cache_types ),
		);
	}

	/**
	 * Schedule daily cache refresh
	 */
	public static function schedule_cache_refresh() {
		// Throttle: only hit DB at most once per hour to avoid wp_next_scheduled on every request.
		$checked = get_transient( 'erp7sync_cache_refresh_scheduled' );
		if ( false !== $checked ) {
			return;
		}
		if ( ! wp_next_scheduled( 'erp7sync_daily_cache_refresh' ) ) {
			wp_schedule_event( time(), 'daily', 'erp7sync_daily_cache_refresh' );
		}
		set_transient( 'erp7sync_cache_refresh_scheduled', time(), 3600 );
	}

	/**
	 * Handle daily cache refresh
	 */
	public static function handle_daily_cache_refresh() {
		self::refresh_all_caches();
	}

	/**
	 * Get available cache types
	 *
	 * @return array Available cache types
	 */
	public static function get_cache_types() {
		return self::$cache_types;
	}
}
