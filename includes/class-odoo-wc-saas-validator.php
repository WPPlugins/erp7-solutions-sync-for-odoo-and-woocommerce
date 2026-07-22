<?php
/**
 * SaaS Validator Class
 *
 * Centralized subscription validation logic with caching.
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * SaaS Validator Class
 *
 * Handles subscription validation and caching.
 */
class ERP7Sync_SaaS_Validator {

	/**
	 * Instance of this class.
	 *
	 * @var ERP7Sync_SaaS_Validator
	 */
	private static $instance = null;

	/**
	 * Cache TTL in seconds (15 minutes).
	 *
	 * @var int
	 */
	private $cache_ttl = 900;

	/**
	 * Get instance of this class.
	 *
	 * @return ERP7Sync_SaaS_Validator
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Check if current user has active subscription (cached).
	 *
	 * @param int|null $user_id User ID. If null, uses current user.
	 * @return bool True if active subscription exists, false otherwise.
	 */
	public function has_active_subscription( $user_id = null ) {
		$domain = site_url();
		return $this->has_active_subscription_for_domain( $domain );
	}

	/**
	 * Get detailed subscription status.
	 *
	 * @param int|null $user_id User ID. If null, uses current user.
	 * @return array Subscription status array with keys:
	 *               - has_active: bool
	 *               - has_subscription: bool
	 *               - status: string (active, expired, canceled, paused, pending, or empty)
	 *               - subscription: array|false Subscription data or false
	 */
	public function get_subscription_status( $user_id = null ) {
		$domain = site_url();
		return $this->get_subscription_status_for_domain( $domain );
	}

	/**
	 * Read cached subscription status only (no middleware / DB refresh).
	 *
	 * Used by admin notices so plugins.php never blocks on a remote call.
	 *
	 * @return array|null Cached status array, or null when no cache exists.
	 */
	public function get_cached_subscription_status() {
		$domain = site_url();
		$domain = is_string( $domain ) ? trim( $domain ) : '';
		if ( '' === $domain ) {
			return null;
		}
		$cached = get_transient( 'erp7sync_subscription_status_domain_' . md5( $domain ) );
		if ( false !== $cached && is_array( $cached ) ) {
			return $cached;
		}
		return null;
	}

	/**
	 * Clear cached subscription status.
	 *
	 * @param int|null $user_id User ID. If null, clears for all users.
	 * @return void
	 */
	public function clear_cache( $user_id = null ) {
		if ( null === $user_id ) {
			global $wpdb;
			$patterns = array(
				'_transient_erp7sync_subscription_active_',
				'_transient_timeout_erp7sync_subscription_active_',
				'_transient_erp7sync_subscription_status_',
				'_transient_timeout_erp7sync_subscription_status_',
				'_transient_erp7sync_subscription_active_domain_',
				'_transient_timeout_erp7sync_subscription_active_domain_',
				'_transient_erp7sync_subscription_status_domain_',
				'_transient_timeout_erp7sync_subscription_status_domain_',
			);
			foreach ( $patterns as $pattern ) {
				$like = $wpdb->esc_like( $pattern ) . '%';
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Clear subscription transients by option name prefix.
				$wpdb->query(
					$wpdb->prepare(
						"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
						$like
					)
				);
			}
		} else {
			delete_transient( 'erp7sync_subscription_active_' . $user_id );
			delete_transient( 'erp7sync_subscription_status_' . $user_id );
		}
	}

	/**
	 * Check if a domain has an active subscription (cached).
	 *
	 * @param string $domain Site domain or URL.
	 * @return bool
	 */
	public function has_active_subscription_for_domain( $domain ) {
		$domain = is_string( $domain ) ? trim( $domain ) : '';
		if ( '' === $domain ) {
			return false;
		}
		$cache_key = 'erp7sync_subscription_active_domain_' . md5( $domain );
		$cached = get_transient( $cache_key );
		if ( false !== $cached ) {
			return (bool) $cached;
		}
		$status = $this->get_subscription_status_for_domain( $domain );
		$has_active = $status['has_active'];
		set_transient( $cache_key, $has_active ? 1 : 0, $this->cache_ttl );
		return $has_active;
	}

	/**
	 * Get subscription status for a domain.
	 *
	 * @param string $domain Site domain or URL.
	 * @return array
	 */
	public function get_subscription_status_for_domain( $domain ) {
		$domain = is_string( $domain ) ? trim( $domain ) : '';
		if ( '' === $domain ) {
			return array(
				'has_active' => false,
				'has_subscription' => false,
				'status' => '',
				'subscription' => false,
			);
		}
		$cache_key = 'erp7sync_subscription_status_domain_' . md5( $domain );
		$cached = get_transient( $cache_key );
		if ( false !== $cached && is_array( $cached ) ) {
			return $cached;
		}
		if ( ! class_exists( 'ERP7Sync_Subscription_Manager' ) ) {
			return array(
				'has_active' => false,
				'has_subscription' => false,
				'status' => '',
				'subscription' => false,
			);
		}
		$subscription_manager = new ERP7Sync_Subscription_Manager();
		// Use cached/local data so admin notices and gates never block on a live middleware call.
		$subscription = $subscription_manager->get_subscription_for_domain( $domain, false );
		$has_subscription = ! empty( $subscription );
		$status = $has_subscription ? ( $subscription['status'] ?? '' ) : '';
		$has_active = $has_subscription ? $subscription_manager->is_subscription_active( $subscription ) : false;
		$result = array(
			'has_active' => $has_active,
			'has_subscription' => $has_subscription,
			'status' => $status,
			'subscription' => $subscription,
		);
		if ( $has_active ) {
			delete_transient( 'erp7sync_subscription_check_failed' );
		}
		set_transient( $cache_key, $result, $this->cache_ttl );
		return $result;
	}

	/**
	 * Clear cached subscription status for a domain.
	 *
	 * @param string $domain Site domain or URL.
	 * @return void
	 */
	public function clear_domain_cache( $domain ) {
		$domain = is_string( $domain ) ? trim( $domain ) : '';
		if ( '' === $domain ) {
			return;
		}
		delete_transient( 'erp7sync_subscription_active_domain_' . md5( $domain ) );
		delete_transient( 'erp7sync_subscription_status_domain_' . md5( $domain ) );
	}

	/**
	 * Validate subscription.
	 *
	 * @param int|null $user_id User ID. If null, uses current user.
	 * @return bool
	 */
	public function is_subscription_valid( $user_id = null ) {
		return $this->has_active_subscription( $user_id );
	}
}
