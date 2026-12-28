<?php
/**
 * Middleware API Client
 *
 * Handles communication with the middleware server for subscription management.
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Middleware API Client Class
 */
class ERP7Sync_Middleware_API {

	/**
	 * Logger instance.
	 *
	 * @var ERP7Sync_Logger
	 */
	private $logger;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->logger = new ERP7Sync_Logger();
	}

	/**
	 * Get middleware base URL.
	 *
	 * @return string
	 */
	public function get_middleware_url() {
		if ( function_exists( 'erp7sync_get_connector_api_url' ) ) {
			$url = erp7sync_get_connector_api_url();
			return '' !== $url ? untrailingslashit( $url ) : '';
		}

		if ( ! defined( 'ERP7SYNC_MIDDLEWARE_URL' ) || ! ERP7SYNC_MIDDLEWARE_URL ) {
			return '';
		}

		$url = is_string( ERP7SYNC_MIDDLEWARE_URL ) ? trim( ERP7SYNC_MIDDLEWARE_URL ) : '';
		return untrailingslashit( $url );
	}


	/**
	 * Get middleware webhook URL.
	 *
	 * @return string
	 */
	public function get_webhook_url() {
		$base_url = $this->get_middleware_url();
		if ( empty( $base_url ) ) {
			return '';
		}

		return $base_url . '/api/webhooks/billing';
	}

	/**
	 * Get middleware return URL for WooCommerce checkout redirects.
	 *
	 * @param string $admin_url WordPress admin URL to return to.
	 * @return string
	 */
	public function get_return_url( $admin_url = '' ) {
		$base_url = $this->get_middleware_url();
		if ( empty( $base_url ) ) {
			return '';
		}

		$admin_url = is_string( $admin_url ) ? trim( $admin_url ) : '';
		$admin_url = $admin_url ? esc_url_raw( $admin_url ) : '';

		$return_url = $base_url . '/pricing/return';
		if ( ! empty( $admin_url ) ) {
			$return_url = add_query_arg( array( 'admin_url' => $admin_url ), $return_url );
		}

		return $return_url;
	}

	/**
	 * Get subscription status from middleware.
	 *
	 * @param string $domain Site domain or URL.
	 * @return array|WP_Error
	 */
	/**
	 * Subscription status for a domain.
	 *
	 * @param string $domain  Site domain.
	 * @param int    $timeout Seconds. The default 5 suits routine polling; the
	 *                        checkout return passes more, because the service
	 *                        reconciles the Stripe session on that call and a
	 *                        timeout there leaves the store looking unpaid.
	 * @return array|WP_Error
	 */
	public function get_subscription_status( $domain, $timeout = 5 ) {
		$params = array(
			'action' => 'subscription_exist',
			'domain' => $domain,
		);

		return $this->get( '/pricing/subscription', $params, max( 1, (int) $timeout ) );
	}

	/**
	 * List checkout-ready pricing plans from the connector.
	 *
	 * @return array|WP_Error Decoded middleware response.
	 */
	/**
	 * Announcement this store should currently show (or null payload).
	 * Public endpoint — the connector targets by domain and plan tier.
	 *
	 * @return array|WP_Error
	 */
	public function get_announcement() {
		return $this->get( '/pricing/announcement', array( 'domain' => get_site_url() ), 5 );
	}

	/**
	 * The social-proof card, as the connector currently has it.
	 *
	 * Short timeout: this is decoration on an admin page, and a slow connector
	 * must not hold the page up for it.
	 */
	public function get_social_proof() {
		return $this->get( '/pricing/social-proof', array( 'domain' => get_site_url() ), 5 );
	}

	/**
	 * Whether stores should be asked for a review, and after how many days.
	 *
	 * Same short timeout and same reasoning as the social-proof card: this
	 * decorates an admin page, and a slow connector must not hold it up.
	 */
	public function get_review_prompt() {
		return $this->get( '/pricing/review-prompt', array(), 5 );
	}

	/**
	 * The reasons a deactivating store should offer.
	 *
	 * Read from the Plugins screen of a store on its way out, so the timeout is
	 * short: the question has a list it ships, and waiting on the network is
	 * worse than asking with that one.
	 *
	 * @return array|WP_Error
	 */
	public function get_deactivation_reasons() {
		return $this->get( '/pricing/deactivation-reasons', array(), 5 );
	}

	/**
	 * The plans and add-ons on sale to this store.
	 *
	 * @param int $timeout Seconds.
	 * @return array|WP_Error
	 */
	public function get_pricing_plans( $timeout = 20 ) {
		// Send the site domain so the connector can filter plans by billing
		// mode (live stores only see plans with a live-mode Stripe price).
		return $this->get( '/pricing/plans', array( 'domain' => get_site_url() ), $timeout );
	}

	/**
	 * Create or update a subscription via middleware.
	 *
	 * @param array $params Query params for middleware.
	 * @return array|WP_Error
	 */
	public function create_or_update_subscription( $params ) {
		return $this->get( '/pricing/checkout', $params );
	}

	/**
	 * Cancel a subscription via middleware.
	 *
	 * @param string $contract_id Contract ID.
	 * @param string $domain Site domain or URL.
	 * @param string $admin_url Admin URL.
	 * @param string $redirect_url Redirect URL.
	 * @return array|WP_Error
	 */
	public function cancel_subscription( $contract_id, $domain, $admin_url = '', $redirect_url = '' ) {
		$params = array(
			'contract_id' => $contract_id,
			'is_cancel' => 'yes',
			'domain' => $domain,
			'admin_url' => $admin_url,
			'redirect_url' => $redirect_url,
		);

		return $this->create_or_update_subscription( $params );
	}

	/**
	 * Reactivate a canceled-at-period-end subscription via middleware.
	 *
	 * @param string $contract_id Contract ID.
	 * @param string $domain Site domain or URL.
	 * @return array|WP_Error
	 */
	public function reactivate_subscription( $contract_id, $domain ) {
		$params = array(
			'contract_id'   => $contract_id,
			'is_reactivate' => 'yes',
			'domain'        => $domain,
		);

		return $this->create_or_update_subscription( $params );
	}

	/**
	 * Perform a GET request to the middleware.
	 *
	 * @param string $path    Endpoint path.
	 * @param array  $params  Query params.
	 * @param int    $timeout Request timeout in seconds.
	 * @return array|WP_Error
	 */
	private function get( $path, $params, $timeout = 20 ) {
		$base_url = $this->get_middleware_url();
		if ( empty( $base_url ) ) {
			return new WP_Error( 'missing_middleware_url', __( 'Middleware URL is not configured.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		// Circuit breaker: after repeated connector outages, fail fast for a cooldown
		// period instead of stalling every request on a dead middleware.
		if ( get_transient( 'erp7sync_middleware_circuit_open' ) ) {
			return new WP_Error(
				'middleware_circuit_open',
				__( 'Connector service is temporarily unreachable; skipping request until the cooldown expires.', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
			);
		}

		$url = $base_url . $path;
		// http_build_query, NOT add_query_arg. WordPress builds query strings via
		// build_query(), which does not URL-encode values — so redirect_url and
		// admin_url, which are themselves URLs carrying "&tab=...&erp7sync_cb=...",
		// went onto the wire raw. The connector then parsed those inner params as
		// its own and dropped them, so Stripe's success_url came back missing both
		// the tab and the CSRF token. The checkout callback then failed its token
		// check on every return: no success notice, no cache bust, and the store
		// kept reporting the free plan until someone opened the Plans tab.
		$query = http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
		if ( '' !== $query ) {
			$url .= ( false === strpos( $url, '?' ) ? '?' : '&' ) . $query;
		}

		$response = wp_remote_get(
			$url,
			array(
				'timeout' => max( 1, (int) $timeout ),
				'sslverify' => true,
			)
		);

		if ( is_wp_error( $response ) ) {
			$this->record_circuit_failure();
			$this->logger->error( sprintf( erp7sync_log_text( 'Middleware API request failed: %s' ), $response->get_error_message() ), 'billing' );
			return $response;
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		if ( $status_code >= 500 ) {
			$this->record_circuit_failure();
		} else {
			// Any response below 500 proves the middleware is alive.
			delete_transient( 'erp7sync_middleware_failures' );
		}

		if ( $status_code >= 400 ) {
			$message = is_array( $data ) && isset( $data['message'] ) ? $data['message'] : __( 'Middleware API request failed.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
			$this->logger->error( sprintf( erp7sync_log_text( 'Middleware API error: %s' ), $message ), 'billing' );
			return new WP_Error( 'middleware_error', $message, array( 'status' => $status_code ) );
		}

		if ( null === $data ) {
			$this->logger->error( erp7sync_log_text( 'Middleware API returned invalid JSON.' ), 'billing' );
			return new WP_Error( 'invalid_response', __( 'Invalid response from middleware.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		if ( isset( $data['status'] ) ) {
			$status = $data['status'];
			if ( false === $status || '400' === (string) $status || '500' === (string) $status ) {
				$message = isset( $data['message'] ) ? $data['message'] : __( 'Middleware API request failed.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				return new WP_Error( 'middleware_error', $message );
			}
		}

		return $data;
	}

	/**
	 * Count a connector outage (transport error or 5xx); open the circuit for a
	 * 5-minute cooldown after 5 consecutive failures within 10 minutes.
	 */
	private function record_circuit_failure() {
		$failures = (int) get_transient( 'erp7sync_middleware_failures' ) + 1;
		if ( $failures >= 5 ) {
			set_transient( 'erp7sync_middleware_circuit_open', 1, 5 * MINUTE_IN_SECONDS );
			delete_transient( 'erp7sync_middleware_failures' );
			$this->logger->warning( erp7sync_log_text( 'Middleware circuit breaker opened after 5 consecutive failures; skipping connector requests for 5 minutes.' ), 'billing' );
			return;
		}
		set_transient( 'erp7sync_middleware_failures', $failures, 10 * MINUTE_IN_SECONDS );
	}
}
