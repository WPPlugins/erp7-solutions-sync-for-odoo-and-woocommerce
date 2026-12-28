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

	/**
	 * Drop every cached "free plan" verdict after a checkout return.
	 * These caches (usage summary, validator domain/user caches, the normalized
	 * subscription transient, and the middleware circuit breaker) otherwise keep
	 * serving pre-checkout state for up to 15 minutes.
	 *
	 * @param string $domain Site domain.
	 * @param int    $user_id Optional user whose validator cache to clear.
	 * @return void
	 */
	private function clear_subscription_state_caches( $domain, $user_id = 0 ) {
		if ( function_exists( 'erp7sync_flush_usage_cache' ) ) {
			// Back from Stripe: the remembered summary is from before the
			// purchase, so drop it too rather than show it one more time.
			erp7sync_flush_usage_cache( true );
		}
		// Payment is done on Stripe's side; the service may take a few seconds
		// more. Keep re-asking until it reports the upgrade instead of caching
		// a "free" answer for five minutes.
		if ( function_exists( 'erp7sync_mark_subscription_recheck' ) ) {
			erp7sync_mark_subscription_recheck( 3 * MINUTE_IN_SECONDS );
		}
		delete_transient( 'erp7sync_subscription_' . md5( $domain ) );
		// The add-on list from before the payment says this store has no paid
		// plan, which hid Real-Time Product Sync from the Plans tab until it ran
		// out, up to six minutes later.
		if ( function_exists( 'erp7sync_forget_plan_answers' ) ) {
			erp7sync_forget_plan_answers();
		}
		// How the store pays and what it has paid change with a checkout too, a
		// move from card to PayPal most of all; kept, they showed the old card.
		delete_transient( 'erp7sync_payment_method' );
		delete_transient( 'erp7sync_billing_history' );
		delete_transient( 'erp7sync_billing_history_100' );
		delete_transient( 'erp7sync_middleware_circuit_open' );
		delete_transient( 'erp7sync_middleware_failures' );
		if ( class_exists( 'ERP7Sync_SaaS_Validator' ) ) {
			$validator = new ERP7Sync_SaaS_Validator();
			$validator->clear_domain_cache( $domain );
			if ( ! empty( $user_id ) ) {
				$validator->clear_cache( $user_id );
			}
		}
	}

	/**
	 * Re-check the subscription shortly after a checkout return, so a late
	 * webhook converges without the admin reloading the page.
	 *
	 * @return void
	 */
	private function schedule_subscription_recheck() {
		if ( ! class_exists( 'ERP7Sync_Subscription_Sync' ) ) {
			return;
		}
		foreach ( array( 30, 120 ) as $erp7sync_delay ) {
			wp_schedule_single_event( time() + $erp7sync_delay, ERP7Sync_Subscription_Sync::CRON_HOOK );
		}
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
		// The connector marks the return from approving a plan change (PayPal's
		// switch to yearly) with switched=yes. The store was already paying, so
		// it is told what changed rather than celebrated as a new subscriber.
		$erp7sync_plan_change = isset( $_GET['switched'] ) && 'yes' === sanitize_text_field( wp_unslash( $_GET['switched'] ) );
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
		// Generous timeout: this call makes the service reconcile the Stripe
		// checkout session, which costs several Stripe round trips.
		$raw_response = $middleware_api->get_subscription_status( $domain, 20 );
		$response = $this->subscription_manager->normalize_subscription_data( $raw_response );

		$contract_id_from_response = ( is_array( $response ) && ! empty( $response['contract_id'] ) ) ? $response['contract_id'] : '';
		$status = ( is_array( $response ) && ! empty( $response['status'] ) ) ? $response['status'] : '';

		// A contract id that is still a Stripe Checkout Session id (cs_...) means the
		// service has not finished reconciling the payment. Persisting it would create
		// a phantom pending row that later outranks the real subscription, so treat it
		// exactly like "not ready yet".
		$erp7sync_not_ready = ( '' === $contract_id_from_response ) || ( 0 === strpos( (string) $contract_id_from_response, 'cs_' ) );

		if ( $erp7sync_not_ready ) {
			// Webhook hasn't landed yet; the periodic status check will finalize shortly.
			set_transient( 'erp7sync_subscription_callback_notice', __( 'Payment received. Your subscription is being finalized — this can take a moment.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), MINUTE_IN_SECONDS );
			set_transient( 'erp7sync_subscription_callback_notice_type', 'info', MINUTE_IN_SECONDS );
			// Payment completed — celebrate on the next page load (the clean
			// redirect strips query params, so a transient carries the outcome).
			if ( ! $erp7sync_plan_change ) {
				set_transient( 'erp7sync_checkout_outcome_' . get_current_user_id(), 'success', 2 * MINUTE_IN_SECONDS );
			}
			// Drop every cached "this store is free" verdict, otherwise the banners
			// and the Plans tab keep rendering the pre-checkout state until the
			// transients expire. Also clear the circuit breaker so the retries below
			// are not short-circuited by the timeout that got us here.
			$this->clear_subscription_state_caches( $domain );
			$this->schedule_subscription_recheck();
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

		if ( ! empty( $user_id ) ) {
			// The session is reconciled either way — stop offering "complete payment".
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

		// Bust every cached access decision so the newly active subscription is
		// reflected immediately (otherwise free-plan banners persist until the
		// cache TTLs expire).
		$this->clear_subscription_state_caches( $domain, $user_id );

		$this->record_return_outcome( $status, $erp7sync_plan_change, $contract_id_from_response, $response );
		wp_safe_redirect( $redirect_to );
		exit;
	}

	/**
	 * What the store is told on the page it lands on after the checkout return.
	 *
	 * @param string $status      Subscription status from the connector.
	 * @param bool   $plan_change Whether this was the approval of a plan change.
	 * @param string $contract_id Subscription id.
	 * @param array  $response    Normalized subscription data from the connector.
	 * @return void
	 */
	private function record_return_outcome( $status, $plan_change, $contract_id, $response ) {
		if ( $plan_change ) {
			// PayPal starts the new price at the next renewal; nothing is unlocked
			// and no activation email is due.
			set_transient( 'erp7sync_subscription_callback_notice', __( 'Plan change approved — your new plan starts at your next renewal. Until then nothing changes.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), MINUTE_IN_SECONDS );
			set_transient( 'erp7sync_subscription_callback_notice_type', 'success', MINUTE_IN_SECONDS );
			return;
		}
		if ( 'active' === $status ) {
			set_transient(
				'erp7sync_subscription_callback_notice',
				__( 'Subscription activated — your OdooConnector plan is live and Pro features are now enabled for this store.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				MINUTE_IN_SECONDS
			);
			set_transient( 'erp7sync_subscription_callback_notice_type', 'success', MINUTE_IN_SECONDS );
			$this->maybe_send_activation_email( $contract_id, $response );
		} else {
			set_transient( 'erp7sync_subscription_callback_notice', __( 'Payment received. Your subscription is being finalized.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), MINUTE_IN_SECONDS );
			set_transient( 'erp7sync_subscription_callback_notice_type', 'info', MINUTE_IN_SECONDS );
		}
		// Payment completed — celebration modal on the next page load.
		set_transient( 'erp7sync_checkout_outcome_' . get_current_user_id(), 'success', 2 * MINUTE_IN_SECONDS );
	}

	/**
	 * Email the site admin once per contract when a subscription becomes active.
	 *
	 * Guarded by an option so repeated callbacks / status re-syncs for the same
	 * contract don't re-send. Uses wp_mail (site mail configuration).
	 *
	 * @param string $contract_id Contract ID the activation belongs to.
	 * @param array  $response    Normalized subscription data from the connector.
	 * @return void
	 */
	private function maybe_send_activation_email( $contract_id, $response ) {
		if ( empty( $contract_id ) ) {
			return;
		}
		$sent_flag = 'erp7sync_activation_mail_' . md5( (string) $contract_id );
		if ( get_option( $sent_flag ) ) {
			return;
		}

		$admin_email = function_exists( 'erp7sync_notification_email' )
			? erp7sync_notification_email()
			: sanitize_email( get_option( 'admin_email' ) );
		if ( empty( $admin_email ) ) {
			return;
		}

		$plan_name      = ! empty( $response['plan_name'] ) ? sanitize_text_field( (string) $response['plan_name'] ) : __( 'OdooConnector plan', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		$price          = isset( $response['price'] ) ? (float) $response['price'] : 0;
		$billing_period = ! empty( $response['billing_period'] ) ? sanitize_text_field( (string) $response['billing_period'] ) : 'month';
		// The service names the period in English; say the ones it uses in the site's language.
		$billing_periods = array(
			'month' => __( 'month', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'year'  => __( 'year', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		);
		$billing_period  = isset( $billing_periods[ strtolower( $billing_period ) ] ) ? $billing_periods[ strtolower( $billing_period ) ] : $billing_period;
		$features_url   = admin_url( 'admin.php?page=wc-odoo-settings&tab=features' );

		/* translators: %s: site name */
		$subject = sprintf( __( '[%s] OdooConnector subscription activated', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );

		$lines   = array();
		$lines[] = __( 'Good news — your OdooConnector service subscription is now active.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		$lines[] = '';
		/* translators: %s: plan name */
		$lines[] = sprintf( __( 'Plan: %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $plan_name );
		if ( $price > 0 ) {
			/* translators: 1: price, 2: billing period */
			$lines[] = sprintf( __( 'Price: $%1$s / %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), number_format( $price, 2 ), $billing_period );
		}
		/* translators: %s: site URL */
		$lines[] = sprintf( __( 'Store: %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), site_url() );
		$lines[] = '';
		$lines[] = __( 'Product, inventory, and customer sync are now enabled, along with unlimited order syncs.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		/* translators: %s: Features tab URL */
		$lines[] = sprintf( __( 'Manage your subscription: %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $features_url );

		$mail_sent = wp_mail( $admin_email, $subject, implode( "\n", $lines ) );
		if ( $mail_sent ) {
			update_option( $sent_flag, time(), false );
		}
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
