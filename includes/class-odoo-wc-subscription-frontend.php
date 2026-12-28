<?php
/**
 * Subscription Handler Class
 *
 * Handles admin pricing tab actions and subscription creation.
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Subscription Frontend Class
 */
class ERP7Sync_Subscription_Frontend {

	private $subscription_manager;

	public function __construct() {
		$this->subscription_manager = new ERP7Sync_Subscription_Manager();
		add_action( 'admin_post_subscribe', array( $this, 'handle_subscription_signup' ) );
		add_action( 'admin_post_erp7sync_start_checkout', array( $this, 'handle_direct_checkout' ) );
		add_action( 'admin_post_cancel_subscription', array( $this, 'handle_cancel_subscription' ) );
		add_action( 'admin_post_reactivate_subscription', array( $this, 'handle_reactivate_subscription' ) );
		add_action( 'admin_post_erp7sync_update_card', array( $this, 'handle_update_card' ) );
		add_action( 'admin_post_erp7sync_change_plan', array( $this, 'handle_change_plan' ) );
		add_action( 'admin_post_erp7sync_addon_buy', array( $this, 'handle_addon_buy' ) );
		add_action( 'admin_post_erp7sync_addon_cancel', array( $this, 'handle_addon_cancel' ) );
		add_action( 'admin_init', array( $this, 'handle_card_return' ) );
	}

	/**
	 * Update card: ask the connector for a Stripe page (Checkout, setup mode)
	 * and send the browser there. The card is typed into Stripe, never here.
	 */
	public function handle_update_card() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage subscriptions.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}
		check_admin_referer( 'erp7sync_update_card', 'erp7sync_update_card_nonce' );

		$plans = admin_url( 'admin.php?page=wc-odoo-settings&tab=features' );
		// Stripe sends the browser back here. A WP nonce cannot survive that
		// external redirect, so it carries the same stored token the checkout
		// return does (see ERP7Sync_Subscription_Callback).
		$return_url = add_query_arg( 'erp7sync_cb', $this->subscription_manager->get_return_token(), $plans );

		$result = function_exists( 'erp7sync_connector_request' )
			? erp7sync_connector_request( 'POST', 'billing/card-update-session', array( 'return_url' => $return_url ), 20 )
			: new WP_Error( 'erp7sync_missing', '' );
		$url = ( ! is_wp_error( $result ) && 200 === $result['code'] && is_array( $result['data'] ) && ! empty( $result['data']['url'] ) )
			? (string) $result['data']['url']
			: '';

		// Only ever to Stripe's own checkout host, where a card is typed, or to
		// PayPal's own site for a store that pays with PayPal.
		if ( ! erp7sync_is_billing_redirect_host( $url ) ) {
			$this->set_card_notice( 'error', __( 'We couldn’t open the card page. Try again in a moment, or contact support if it keeps happening.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			wp_safe_redirect( $plans );
			exit;
		}
		$erp7sync_card_host = (string) wp_parse_url( $url, PHP_URL_HOST );
		add_filter(
			'allowed_redirect_hosts',
			static function ( $hosts ) use ( $erp7sync_card_host ) {
				$hosts[] = $erp7sync_card_host;
				return $hosts;
			}
		);
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Back from Stripe's card page: make the new card the one paid with (and
	 * retry a failing payment), then land on a clean Plans URL with a notice.
	 */
	public function handle_card_return() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The erp7sync_cb token below is the CSRF check for this external redirect.
		if ( ! isset( $_GET['page'], $_GET['erp7sync_card'] ) || 'wc-odoo-settings' !== $_GET['page'] ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$outcome = sanitize_key( wp_unslash( $_GET['erp7sync_card'] ) );
		$token   = isset( $_GET['erp7sync_cb'] ) ? sanitize_text_field( wp_unslash( $_GET['erp7sync_cb'] ) ) : '';
		$session = isset( $_GET['card_session'] ) ? sanitize_text_field( wp_unslash( $_GET['card_session'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$plans = admin_url( 'admin.php?page=wc-odoo-settings&tab=features' );

		if ( ! $this->subscription_manager->verify_return_token( $token ) ) {
			wp_safe_redirect( $plans );
			exit;
		}

		if ( 'canceled' === $outcome ) {
			$this->set_card_notice( 'info', __( 'Your card wasn’t changed.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		} elseif ( 'updated' === $outcome && 0 === strpos( $session, 'cs_' ) ) {
			$result = erp7sync_connector_request( 'POST', 'billing/card-update-complete', array( 'session_id' => $session ), 30 );
			delete_transient( 'erp7sync_payment_method' );
			delete_transient( 'erp7sync_billing_history' );
			delete_transient( 'erp7sync_billing_history_100' );
			delete_transient( 'erp7sync_usage_summary' );

			if ( is_wp_error( $result ) || 200 !== $result['code'] || ! is_array( $result['data'] ) ) {
				$this->set_card_notice( 'error', __( 'Stripe saved your card, but we couldn’t confirm it here yet. It will show up within a few minutes.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			} else {
				$data  = $result['data'];
				$label = ! empty( $data['card'] ) && function_exists( 'erp7sync_card_label' ) && ! erp7sync_card_details_removed() ? erp7sync_card_label( $data['card'] ) : '';
				$base  = '' !== $label
					/* translators: %s: card, e.g. Visa •••• 4242 */
					? sprintf( __( 'Card updated. Future payments use %s.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $label )
					: __( 'Card updated.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				$retry = isset( $data['retry'] ) ? (string) $data['retry'] : '';
				if ( 'paid' === $retry ) {
					$this->set_card_notice( 'success', $base . ' ' . __( 'Your overdue payment went through, and Pro continues as normal.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
				} elseif ( 'failed' === $retry ) {
					$reason = ! empty( $data['retry_message'] ) ? ' ' . (string) $data['retry_message'] : '';
					$this->set_card_notice( 'error', $base . ' ' . __( 'But the overdue payment was declined on this card too.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . $reason );
				} else {
					$this->set_card_notice( 'success', $base );
				}
			}
		}
		wp_safe_redirect( $plans );
		exit;
	}

	/**
	 * Switch to yearly, after the admin has seen the amount on the confirmation
	 * page. The connector charges the difference and changes the subscription
	 * all or nothing: a declined charge leaves it on monthly.
	 */
	public function handle_change_plan() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage subscriptions.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}
		check_admin_referer( 'erp7sync_change_plan', 'erp7sync_change_plan_nonce' );
		$plans = admin_url( 'admin.php?page=wc-odoo-settings&tab=features' );

		// The plan is worked out again here, not taken from the form: only the
		// yearly plan this store is offered can be switched to.
		$pair   = erp7sync_plan_pair( erp7sync_get_connector_pricing_plans() );
		$posted = isset( $_POST['plan_slug'] ) ? sanitize_key( wp_unslash( $_POST['plan_slug'] ) ) : '';
		if ( '' === $pair['yearly'] || $posted !== $pair['yearly'] ) {
			$this->set_card_notice( 'error', __( 'Yearly billing isn’t available at the moment. Nothing was changed.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			wp_safe_redirect( $plans );
			exit;
		}

		// A PayPal subscription changes plan once the buyer approves it on
		// PayPal, which then sends them back here; the token lets the return in,
		// as for a checkout. A Stripe one ignores the return URL.
		$return_url = add_query_arg( 'erp7sync_cb', $this->subscription_manager->get_return_token(), $plans );
		$result     = erp7sync_connector_request( 'POST', 'billing/change-plan', array( 'plan_slug' => $pair['yearly'], 'return_url' => $return_url ), 45 );
		erp7sync_clear_subscription_caches( get_current_user_id() );

		$approve = ( ! is_wp_error( $result ) && 200 === $result['code'] && is_array( $result['data'] ) && ! empty( $result['data']['confirmation_url'] ) )
			? (string) $result['data']['confirmation_url']
			: '';
		if ( '' !== $approve && erp7sync_is_billing_redirect_host( $approve ) ) {
			$erp7sync_approve_host = (string) wp_parse_url( $approve, PHP_URL_HOST );
			add_filter(
				'allowed_redirect_hosts',
				static function ( $hosts ) use ( $erp7sync_approve_host ) {
					$hosts[] = $erp7sync_approve_host;
					return $hosts;
				}
			);
			$this->set_card_notice( 'info', __( 'Your yearly plan starts at your next renewal, once PayPal confirms it.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			wp_safe_redirect( $approve );
			exit;
		}

		if ( is_wp_error( $result ) ) {
			$this->set_card_notice( 'error', __( 'We couldn’t reach the billing service, so nothing was changed. Try again in a moment.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		} elseif ( 200 !== $result['code'] || ! is_array( $result['data'] ) ) {
			$why = '' !== $result['message'] ? ' ' . $result['message'] : '';
			$this->set_card_notice( 'error', __( 'The switch didn’t go through, and you’re still on monthly billing.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . $why );
		} else {
			$data  = $result['data'];
			$when  = ! empty( $data['renews_at'] ) ? date_i18n( get_option( 'date_format' ), (int) $data['renews_at'] ) : '';
			$price = isset( $data['price'] ) ? erp7sync_format_billing_amount( $data['price'], 'usd' ) : '';
			$this->set_card_notice(
				'success',
				'' !== $when
					/* translators: 1: yearly price, 2: date */
					? sprintf( __( 'You’re now on yearly billing: %1$s a year, next on %2$s.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $price, $when )
					: __( 'You’re now on yearly billing.', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
			);
		}
		wp_safe_redirect( $plans );
		exit;
	}

	/**
	 * Add Real-Time Product Sync to the plan, from the page that showed the
	 * price. The connector charges the rest of the period on the card and adds
	 * the item all or nothing: a declined card adds nothing.
	 */
	public function handle_addon_buy() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage subscriptions.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}
		check_admin_referer( 'erp7sync_addon_buy', 'erp7sync_addon_buy_nonce' );

		// Sent once. A buy that timed out may still have gone through, so it is
		// never repeated here; the merchant is asked to look before trying again.
		$result = erp7sync_connector_request( 'POST', 'billing/addons/realtime-products', array(), 45 );
		$this->forget_addon_state();

		if ( is_wp_error( $result ) ) {
			$this->set_card_notice( 'error', __( 'We couldn’t confirm the purchase with the billing service. Check this page again in a minute before trying again.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		} elseif ( 200 !== $result['code'] || ! is_array( $result['data'] ) || empty( $result['data']['bought'] ) ) {
			$this->set_card_notice( 'error', erp7sync_realtime_products_addon_refusal_text( $result['reason'], $result['message'], 'buy' ) );
		} else {
			$this->set_card_notice( 'success', __( 'Real-Time Product Sync is now part of your plan. Buying it does not switch it on: go to Products settings, Product Sync, and switch it on there.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}
		wp_safe_redirect( erp7sync_admin_tab_url( 'features' ) );
		exit;
	}

	/**
	 * Remove Real-Time Product Sync from the plan, after the merchant agreed.
	 * The connector takes the item off the subscription and the rules out of
	 * Odoo; when Odoo cannot be reached it removes the rules later.
	 */
	public function handle_addon_cancel() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage subscriptions.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}
		check_admin_referer( 'erp7sync_addon_cancel', 'erp7sync_addon_cancel_nonce' );

		$result = erp7sync_connector_request( 'POST', 'billing/addons/realtime-products/cancel', array(), 45 );
		$this->forget_addon_state();

		if ( is_wp_error( $result ) ) {
			$this->set_card_notice( 'error', __( 'We couldn’t confirm the removal with the billing service. Check this page again in a minute before trying again.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		} elseif ( 200 !== $result['code'] || ! is_array( $result['data'] ) || empty( $result['data']['cancelled'] ) ) {
			$this->set_card_notice( 'error', erp7sync_realtime_products_addon_refusal_text( $result['reason'], $result['message'], 'remove' ) );
		} else {
			// The connector switched the feature off with the add-on, and the
			// store's own switch would otherwise go on saying "on" until the
			// Products tab was next opened. Its status says what is true now; a
			// store that also has the add-on another way stays on.
			$status = erp7sync_realtime_products_status( true );
			if ( ! ( is_array( $status ) && isset( $status['enabled'] ) && true === $status['enabled'] ) ) {
				$settings = get_option( 'erp7sync_integration_settings', array() );
				$settings = is_array( $settings ) ? $settings : array();
				if ( 'no' !== ( $settings['realtime_products_enabled'] ?? 'no' ) ) {
					$settings['realtime_products_enabled'] = 'no';
					update_option( 'erp7sync_integration_settings', $settings );
				}
			}
			$message = __( 'Real-Time Product Sync was removed from your plan. Products changed in Odoo reach WooCommerce at the next scheduled import again.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
			if ( ! empty( $result['data']['rules_pending'] ) ) {
				$message .= ' ' . __( 'Your Odoo could not be reached just now, so its rules will be removed from Odoo shortly.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
			}
			$this->set_card_notice( 'success', $message );
		}
		wp_safe_redirect( erp7sync_admin_tab_url( 'features' ) );
		exit;
	}

	/**
	 * Drop what this site remembers about the add-on, so the Plans card and the
	 * Products-tab switch both show the new state on their next load instead of
	 * a cached one for up to five minutes.
	 */
	private function forget_addon_state() {
		erp7sync_clear_subscription_caches( get_current_user_id() );
	}

	/**
	 * A one-time notice for the next Plans tab view, for this user only.
	 *
	 * @param string $type    success | error | info.
	 * @param string $message Plain text.
	 */
	private function set_card_notice( $type, $message ) {
		set_transient(
			'erp7sync_card_notice_' . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			5 * MINUTE_IN_SECONDS
		);
	}

	public function get_default_plans() {
		$connector_plans = function_exists( 'erp7sync_get_connector_pricing_plans' )
			? erp7sync_get_connector_pricing_plans()
			: array();

		if ( ! empty( $connector_plans ) ) {
			return apply_filters( 'erp7sync_subscription_plans', $connector_plans );
		}

		if ( function_exists( 'erp7sync_should_show_paid_subscription' ) && ! erp7sync_should_show_paid_subscription() ) {
			return array();
		}

		$plans = array(
			'monthly' => array(
				'name' => __( 'Monthly Plan', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				'slug' => 'monthly',
				'price' => 15.00,
				'billing_period' => 'month',
				'billing_interval' => 1,
				'tagline' => __( 'Perfect for getting started', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				'features_intro' => __( 'What you get:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				'features' => array(
					__( 'WooCommerce and Odoo integration (Products, Inventory, Orders, Invoices)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					__( 'Real-time and scheduled sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					__( 'Automatic stock updates between WooCommerce and Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					__( 'Order and invoice sync without manual work', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					__( 'Email support', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					__( 'Easy setup and configuration', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					__( 'Secure and reliable data transfer', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					__( 'No long-term commitment - cancel anytime', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				),
				'audience' => __( 'Best for testing, short-term projects, or small stores', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			),
		);
		return apply_filters( 'erp7sync_subscription_plans', $plans );
	}

	private function get_plan_by_slug( $plan_slug ) {
		if ( '' === (string) $plan_slug ) {
			return false;
		}
		$plans = $this->get_default_plans();
		foreach ( $plans as $plan ) {
			if ( isset( $plan['slug'] ) && $plan_slug === $plan['slug'] ) {
				return $plan;
			}
		}
		return false;
	}

	/**
	 * GET entry point used by banner/modal CTAs: start checkout for the first
	 * available plan immediately, so "Start free trial" lands on Stripe's
	 * payment page instead of the Plans tab. Delegates to the regular signup
	 * handler with a self-minted nonce after verifying its own.
	 */
	public function handle_direct_checkout() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage subscriptions.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified below.
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'erp7sync_direct_checkout' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}
		$plans = $this->get_default_plans();
		$slug  = ( is_array( $plans ) && ! empty( $plans ) ) ? (string) array_key_first( $plans ) : '';
		if ( '' === $slug ) {
			wp_safe_redirect( esc_url_raw( admin_url( 'admin.php?page=wc-odoo-settings&tab=features' ) ) );
			exit;
		}
		$_POST['plan_slug']            = $slug;
		$_POST['odoo_subscribe_nonce'] = wp_create_nonce( 'odoo_subscribe_' . $slug );
		$this->handle_subscription_signup();
	}

	public function handle_subscription_signup() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage subscriptions.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}
		if ( ! isset( $_POST['odoo_subscribe_nonce'] ) ) {
			wp_die( esc_html__( 'Security check failed.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}
		$nonce = isset( $_POST['odoo_subscribe_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['odoo_subscribe_nonce'] ) ) : '';
		$plan_slug = isset( $_POST['plan_slug'] ) ? sanitize_text_field( wp_unslash( $_POST['plan_slug'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'odoo_subscribe_' . $plan_slug ) ) {
			wp_die( esc_html__( 'Security check failed.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}
		$plan = $this->get_plan_by_slug( $plan_slug );
		if ( ! $plan ) {
			wp_safe_redirect( esc_url_raw( add_query_arg( array( 'error' => urlencode( __( 'Invalid plan selected.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) ), admin_url( 'admin.php?page=wc-odoo-settings&tab=features' ) ) ) );
			exit;
		}
		$plan_name = $plan['name'];
		$plan_price = (float) $plan['price'];
		$plan_period = $plan['billing_period'];
		$plan_interval = (int) $plan['billing_interval'];
		if ( empty( $plan_name ) || $plan_price <= 0 ) {
			wp_safe_redirect( esc_url_raw( add_query_arg( array( 'error' => urlencode( __( 'Invalid plan selected.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) ), admin_url( 'admin.php?page=wc-odoo-settings&tab=features' ) ) ) );
			exit;
		}
		// PayPal when that button was pressed and the plan offers it; card otherwise.
		$gateway = isset( $_POST['gateway'] ) ? erp7sync_requested_gateway( wp_unslash( $_POST['gateway'] ) ) : '';
		if ( 'paypal' === $gateway && ! in_array( 'paypal', erp7sync_plan_gateways( $plan ), true ) ) {
			$gateway = '';
		}
		$user_id = get_current_user_id();
		// Ask the connector, never the local mirror. This gate decides whether the
		// admin is allowed to pay at all, so it must not run on a cached or stale
		// row: a subscription canceled or terminated service-side leaves the local
		// record reading 'active' until the next sync, and the admin is then locked
		// out of resubscribing with "Subscription already active". The fresh lookup
		// also rewrites the local row, so the stale state is corrected in passing.
		$existing_subscription = $this->subscription_manager->get_user_subscription( $user_id, true );
		if ( $existing_subscription ) {
			$existing_status = $existing_subscription['status'] ?? '';
			$existing_contract_id = $existing_subscription['contract_id'] ?? '';
			$existing_plan = $existing_subscription['plan_name'] ?? '';
			// Only a subscription that actually exists at Stripe blocks a new one.
			//
			// `pending` covers two different things: a card that is failing on a
			// real subscription, and a checkout that was started and never
			// finished — the latter keyed by a session id (cs_…) rather than a
			// subscription id. The second grants no access at all, so a merchant
			// whose trial checkout fell through was told "Subscription already
			// active" by the one button that could have fixed it, with no trial to
			// show for it. `paused` is a lapsed trial with no payment method, which
			// is likewise not something to protect from a fresh checkout.
			//
			// A genuinely active subscription still blocks, so nobody buys twice,
			// and the plan a new checkout replaces is ended once it is paid.
			$erp7sync_is_real_sub = erp7sync_is_billed_subscription_id( $existing_contract_id );
			// Moving the same plan from card to PayPal is not buying it twice:
			// the connector starts PayPal when the card's paid period ends.
			$erp7sync_moving_to_paypal = 'paypal' === $gateway && 0 === strpos( (string) $existing_contract_id, 'sub_' );
			// And back: from PayPal to card, the card starting when PayPal's
			// paid period ends.
			$erp7sync_moving_to_card = 'paypal' !== $gateway && erp7sync_is_paypal_subscription_id( $existing_contract_id );
			if ( 'active' === $existing_status && $erp7sync_is_real_sub && $existing_plan === $plan_name && ! $erp7sync_moving_to_paypal && ! $erp7sync_moving_to_card ) {
				wp_safe_redirect( esc_url_raw( add_query_arg( array( 'notice' => 'subscription_exists', 'contract_id' => $existing_contract_id ), admin_url( 'admin.php?page=wc-odoo-settings&tab=features' ) ) ) );
				exit;
			}
			// Monthly to yearly on a live card plan is changed in place, on the
			// page that shows the amount first and switches only once it is paid.
			// A second checkout here would put the store on two plans at once
			// until one of them was ended.
			if ( erp7sync_subscribe_is_yearly_switch( $existing_subscription, $plan_slug, $gateway, $this->get_default_plans() ) ) {
				wp_safe_redirect( esc_url_raw( erp7sync_admin_tab_url( 'features', '', array( 'view' => 'switch-yearly' ) ) ) );
				exit;
			}
		}
		$transient_key = 'erp7sync_subscription_creating_' . $user_id;
		if ( get_transient( $transient_key ) ) {
			wp_safe_redirect( esc_url_raw( add_query_arg( array( 'error' => urlencode( __( 'A subscription is already being created. Please wait a moment.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) ), admin_url( 'admin.php?page=wc-odoo-settings&tab=features' ) ) ) );
			exit;
		}
		set_transient( $transient_key, true, 30 );
		$return_url = add_query_arg( array( 'notice' => 'subscription_created' ), admin_url( 'admin.php?page=wc-odoo-settings&tab=features' ) );
		$result = $this->subscription_manager->create_subscription_for_user( $user_id, $plan_name, $plan_price, $plan_period, $plan_interval, $return_url, $plan_slug, $gateway );
		delete_transient( $transient_key );
		if ( is_wp_error( $result ) ) {
			wp_safe_redirect( esc_url_raw( add_query_arg( array( 'error' => urlencode( $result->get_error_message() ) ), admin_url( 'admin.php?page=wc-odoo-settings&tab=features' ) ) ) );
			exit;
		}
		$confirmation_url = $this->subscription_manager->extract_confirmation_url( $result, 'subscription_create' );
		if ( $confirmation_url ) {
			$confirmation_host = wp_parse_url( $confirmation_url, PHP_URL_HOST );
			if ( $confirmation_host ) {
				add_filter( 'allowed_redirect_hosts', function( $hosts ) use ( $confirmation_host ) {
					$hosts[] = $confirmation_host;
					return $hosts;
				} );
			}
			wp_safe_redirect( $confirmation_url );
			exit;
		}
		wp_safe_redirect( esc_url_raw( add_query_arg( array( 'error' => urlencode( __( 'Subscription created but no confirmation URL received.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) ), admin_url( 'admin.php?page=wc-odoo-settings&tab=features' ) ) ) );
		exit;
	}

	public function handle_cancel_subscription() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage subscriptions.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}
		if ( ! isset( $_POST['odoo_cancel_subscription_nonce'] ) ) {
			wp_die( esc_html__( 'Security check failed.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}
		$nonce = isset( $_POST['odoo_cancel_subscription_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['odoo_cancel_subscription_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'odoo_cancel_subscription' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}
		if ( ! is_user_logged_in() ) {
			wp_safe_redirect( wp_login_url( admin_url( 'admin.php?page=wc-odoo-settings&tab=features' ) ) );
			exit;
		}
		$user_id = get_current_user_id();
		$result = $this->subscription_manager->cancel_user_subscription( $user_id );
		if ( is_wp_error( $result ) ) {
			wp_safe_redirect( esc_url_raw( add_query_arg( array( 'error' => urlencode( $result->get_error_message() ) ), admin_url( 'admin.php?page=wc-odoo-settings&tab=features' ) ) ) );
			exit;
		}
		wp_safe_redirect( esc_url_raw( add_query_arg( array( 'notice' => 'cancel_requested' ), admin_url( 'admin.php?page=wc-odoo-settings&tab=features' ) ) ) );
		exit;
	}

	public function handle_reactivate_subscription() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage subscriptions.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}
		$nonce = isset( $_POST['odoo_reactivate_subscription_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['odoo_reactivate_subscription_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'odoo_reactivate_subscription' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}
		if ( ! is_user_logged_in() ) {
			wp_safe_redirect( wp_login_url( admin_url( 'admin.php?page=wc-odoo-settings&tab=features' ) ) );
			exit;
		}
		$user_id = get_current_user_id();
		$result  = $this->subscription_manager->reactivate_user_subscription( $user_id );
		if ( is_wp_error( $result ) ) {
			wp_safe_redirect( esc_url_raw( add_query_arg( array( 'error' => urlencode( $result->get_error_message() ) ), admin_url( 'admin.php?page=wc-odoo-settings&tab=features' ) ) ) );
			exit;
		}
		wp_safe_redirect( esc_url_raw( add_query_arg( array( 'notice' => 'reactivated' ), admin_url( 'admin.php?page=wc-odoo-settings&tab=features' ) ) ) );
		exit;
	}
}
