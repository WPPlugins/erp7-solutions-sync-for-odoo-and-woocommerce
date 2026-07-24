<?php
/**
 * Subscription Callback Handler
 *
 * Handles subscription callbacks from middleware after checkout.
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Subscription Callback Handler Class
 */
class ERP7Sync_Subscription_Callback {

	private $logger;
	private $subscription_manager;

	public function __construct() {
		$this->logger = new ERP7Sync_Logger();
		$this->subscription_manager = new ERP7Sync_Subscription_Manager();
		add_action( 'admin_init', array( $this, 'handle_callback' ) );
		add_action( 'admin_notices', array( $this, 'maybe_show_notice' ) );
	}

	public function handle_callback() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Stripe checkout browser redirect uses GET params, not a WP form nonce.
		if ( empty( $_GET['success'] ) || 'yes' !== $_GET['success'] ) {
			return;
		}
		// Only act on a genuine post-checkout return. Stripe Checkout returns with a
		// session_id; older/other flows may send contract_id/subscription_id/charge_id.
		$hint_id = '';
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Stripe redirect query params; sanitized below.
		foreach ( array( 'contract_id', 'subscription_id', 'charge_id', 'session_id' ) as $key ) {
			if ( ! empty( $_GET[ $key ] ) ) {
				$hint_id = sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
				break;
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( empty( $hint_id ) ) {
			return;
		}

		// CSRF guard: the checkout return URL carries a stored random token
		// (erp7sync_cb, minted when the checkout was created) because a WP nonce
		// cannot survive the external Stripe redirect. Reject requests without it.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Token below is the CSRF check for this external redirect.
		$return_token = isset( $_GET['erp7sync_cb'] ) ? sanitize_text_field( wp_unslash( $_GET['erp7sync_cb'] ) ) : '';
		if ( ! $this->subscription_manager->verify_return_token( $return_token ) ) {
			// Not a checkout return we issued; the periodic status check will
			// still pick up any genuine subscription change.
			return;
		}

		$domain = site_url();
		$redirect_to = add_query_arg( array( 'page' => 'wc-odoo-settings', 'tab' => 'features' ), admin_url( 'admin.php' ) );

		// Verify by domain — the connector is the source of truth. Its subscription id
		// (contract_id) only becomes known once the checkout.session.completed webhook is
		// processed, which may race with this browser redirect, so tolerate a not-yet-ready state.
		$middleware_api = new ERP7Sync_Middleware_API();
		$raw_response = $middleware_api->get_subscription_status( $domain );
		$response = $this->subscription_manager->normalize_subscription_data( $raw_response );

		$contract_id_from_response = ( is_array( $response ) && ! empty( $response['contract_id'] ) ) ? $response['contract_id'] : '';
		$status = ( is_array( $response ) && ! empty( $response['status'] ) ) ? $response['status'] : '';

		if ( empty( $contract_id_from_response ) ) {
			// Webhook hasn't landed yet; the periodic status check will finalize shortly.
			set_transient( 'erp7sync_subscription_callback_notice', __( 'Payment received. Your subscription is being finalized — this can take a moment.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), MINUTE_IN_SECONDS );
			set_transient( 'erp7sync_subscription_callback_notice_type', 'info', MINUTE_IN_SECONDS );
			wp_safe_redirect( $redirect_to );
			exit;
		}

		update_option( 'erp7sync_subscription_' . sanitize_key( $contract_id_from_response ), $response );

		$user_id = get_current_user_id();
		if ( empty( $user_id ) ) {
			$existing_subscription = $this->subscription_manager->get_subscription_by_contract_id( $contract_id_from_response, false );
			if ( $existing_subscription && ! empty( $existing_subscription['user_id'] ) && $existing_subscription['user_id'] > 0 ) {
				$user_id = (int) $existing_subscription['user_id'];
			} else {
				global $wpdb;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lookup contract owner in usermeta after Stripe redirect.
				$user_id = $wpdb->get_var( $wpdb->prepare( "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = 'erp7sync_contract_id' AND meta_value = %s LIMIT 1", $contract_id_from_response ) );
				$user_id = $user_id ? (int) $user_id : 0;
			}
		}

		// Persist the contract id so cancel/switch can reference it later.
		if ( ! empty( $user_id ) ) {
			update_user_meta( $user_id, 'erp7sync_contract_id', $contract_id_from_response );
		}

		if ( 'active' === $status && ! empty( $user_id ) ) {
			$this->subscription_manager->clear_checkout_url( $contract_id_from_response, $user_id );
		}
		$this->subscription_manager->upsert_subscription_record( array(
			'contract_id' => $contract_id_from_response,
			'user_id' => $user_id,
			'plan_id' => $response['plan_id'] ?? '',
			'plan_name' => $response['plan_name'] ?? '',
			'price' => $response['price'] ?? 0,
			'billing_period' => $response['billing_period'] ?? '',
			'billing_interval' => $response['billing_interval'] ?? 1,
			'status' => $response['status'] ?? '',
			'next_payment_date' => $response['next_payment_date'] ?? '',
			'end_date' => $response['end_date'] ?? '',
		) );
		$this->subscription_manager->record_subscription_verification( $domain, $this->subscription_manager->get_verification_status( array( 'status' => $response['status'] ?? '', 'end_date' => $response['end_date'] ?? '' ) ) );

		// Bust the cached access decision so the newly active subscription is reflected immediately
		// (otherwise the "Subscription required" banner can persist until the cache TTL expires).
		if ( class_exists( 'ERP7Sync_SaaS_Validator' ) ) {
			$validator = new ERP7Sync_SaaS_Validator();
			$validator->clear_domain_cache( $domain );
			if ( ! empty( $user_id ) ) {
				$validator->clear_cache( $user_id );
			}
		}

		if ( 'active' === $status ) {
			set_transient( 'erp7sync_subscription_callback_notice', __( 'Subscription updated successfully.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), MINUTE_IN_SECONDS );
			set_transient( 'erp7sync_subscription_callback_notice_type', 'success', MINUTE_IN_SECONDS );
		} else {
			set_transient( 'erp7sync_subscription_callback_notice', __( 'Payment received. Your subscription is being finalized.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), MINUTE_IN_SECONDS );
			set_transient( 'erp7sync_subscription_callback_notice_type', 'info', MINUTE_IN_SECONDS );
		}
		wp_safe_redirect( $redirect_to );
		exit;
	}

	public function maybe_show_notice() {
		$notice = get_transient( 'erp7sync_subscription_callback_notice' );
		if ( empty( $notice ) ) {
			return;
		}
		delete_transient( 'erp7sync_subscription_callback_notice' );
		$type = get_transient( 'erp7sync_subscription_callback_notice_type' );
		delete_transient( 'erp7sync_subscription_callback_notice_type' );
		$type = $type ? sanitize_key( $type ) : 'success';
		if ( ! in_array( $type, array( 'success', 'error', 'warning', 'info' ), true ) ) {
			$type = 'success';
		}
		printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $type ), esc_html( $notice ) );
	}
}
