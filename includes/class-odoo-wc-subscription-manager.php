<?php
/**
 * Subscription Manager Helper Class
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom subscription table uses $wpdb->prefix.

/**
 * Subscription Manager Class
 */
class ERP7Sync_Subscription_Manager {

	private $middleware_api;
	private $logger;

	public function __construct() {
		$this->middleware_api = new ERP7Sync_Middleware_API();
		$this->logger = new ERP7Sync_Logger();
	}

	public function create_subscription_for_user( $user_id, $plan_name, $price, $billing_period = 'month', $billing_interval = 1, $return_url = '', $plan_id = '', $gateway = '' ) {
		// erp7sync_cb authenticates the post-checkout browser redirect (see handle_callback()).
		$admin_url = add_query_arg( 'erp7sync_cb', $this->get_return_token(), admin_url( 'admin.php?page=wc-odoo-settings&tab=features' ) );
		if ( empty( $return_url ) ) {
			$return_url = add_query_arg( array( 'notice' => 'subscription_created' ), $admin_url );
		} else {
			// The connector uses redirect_url (not admin_url) as the Stripe
			// return target — the token must ride on it or handle_callback()
			// bails and the success is never persisted.
			$return_url = add_query_arg( 'erp7sync_cb', $this->get_return_token(), $return_url );
		}
		// Stripe Checkout returns the browser directly to this WP admin URL (with
		// success=yes&session_id=...), so the callback handler runs on return. We no longer
		// route through the connector's /pricing/return hop, which required a contract_id
		// that isn't known until the checkout.session.completed webhook is processed.
		$existing_subscription = $this->get_user_subscription( $user_id );
		// The plan this checkout replaces. It is not cancelled before the new
		// one is paid: cancelling first, as this did until 2.3.15, left a store
		// whose checkout was abandoned on the free plan once its paid month ran
		// out. The connector is told which plan is replaced and ends it when
		// the checkout completes.
		// Moving to PayPal keeps the current subscription until PayPal has
		// taken over: the connector ends it then, at the end of its paid period.
		// The same holds moving off PayPal to card: the connector cancels PayPal
		// once the card checkout is finished.
		$replaces = '';
		if ( $existing_subscription && 'paypal' !== $gateway ) {
			$existing_status = isset( $existing_subscription['status'] ) ? $existing_subscription['status'] : '';
			$existing_contract_id = isset( $existing_subscription['contract_id'] ) ? $existing_subscription['contract_id'] : '';
			if ( in_array( $existing_status, array( 'active', 'pending', 'paused' ), true ) && ! empty( $existing_contract_id ) && ! erp7sync_is_paypal_subscription_id( $existing_contract_id ) ) {
				$replaces = sanitize_text_field( $existing_contract_id );
			}
		}
		$params = array(
			'plan_type' => sanitize_text_field( $plan_id ? $plan_id : $plan_name ),
			'plan_cost' => floatval( $price ),
			'plan_period' => sanitize_text_field( $billing_period ),
			'billing_interval' => absint( $billing_interval ),
			'domain' => site_url(),
			'admin_url' => $admin_url,
			'redirect_url' => esc_url_raw( $return_url ),
			'channel' => 'odoo',
		);
		// Only sent for PayPal: without it every connector, old or new, gives
		// the card checkout.
		if ( 'paypal' === $gateway ) {
			$params['gateway'] = 'paypal';
		}
		// Optional: a connector that does not know it ignores it.
		if ( '' !== $replaces ) {
			$params['replaces_contract_id'] = $replaces;
		}
		$result = $this->middleware_api->create_or_update_subscription( $params );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		// A connector from before replaces_contract_id would leave the old plan
		// billing beside the new one, so for it the old plan is still cancelled,
		// as it always was, but only once the new checkout exists.
		if ( '' !== $replaces && ! $this->connector_replaces_on_payment( $result ) && $this->extract_confirmation_url( $result, 'subscription_create' ) ) {
			$cancel_result = $this->middleware_api->cancel_subscription( $replaces, site_url(), $admin_url, home_url() );
			if ( ! is_wp_error( $cancel_result ) ) {
				$this->logger->info( sprintf( erp7sync_log_text( 'Billing API: Canceled existing subscription %s for a new checkout (the connector does not end it on payment).' ), $replaces ), 'billing' );
			}
		}
		$contract_id = '';
		if ( is_array( $result ) ) {
			if ( isset( $result['contract_id'] ) ) {
				$contract_id = $result['contract_id'];
			} elseif ( isset( $result['data']['contract_id'] ) ) {
				$contract_id = $result['data']['contract_id'];
			}
		}
		if ( ! empty( $contract_id ) ) {
			update_user_meta( $user_id, 'erp7sync_contract_id', $contract_id );
			$confirmation_url = $this->extract_confirmation_url( $result, 'subscription_create' );
			if ( $confirmation_url ) {
				update_user_meta( $user_id, 'erp7sync_pending_checkout_url_' . $contract_id, $confirmation_url );
				set_transient( 'erp7sync_checkout_url_' . $contract_id, $confirmation_url, 7 * DAY_IN_SECONDS );
			}
			$this->upsert_subscription_record( array(
				'contract_id' => $contract_id,
				'user_id' => $user_id,
				'plan_id' => $plan_id,
				'plan_name' => $plan_name,
				'price' => floatval( $price ),
				'billing_period' => $billing_period,
				'billing_interval' => absint( $billing_interval ),
				'status' => 'pending',
				'created_at' => current_time( 'mysql' ),
			) );
			$this->clear_subscription_cache();
		}
		return $result;
	}

	public function get_subscription_by_contract_id( $contract_id, $use_fallback = true ) {
		if ( empty( $contract_id ) ) {
			return false;
		}
		$this->ensure_subscription_table();
		global $wpdb;
		$table = esc_sql( erp7sync_db_table( 'odoo_subscriptions' ) );
		$subscription = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM `{$table}` WHERE contract_id = %s LIMIT 1", $contract_id ),
			ARRAY_A
		);
		if ( $subscription ) {
			return $subscription;
		}
		if ( $use_fallback ) {
			return get_option( 'erp7sync_subscription_' . sanitize_key( $contract_id ), false );
		}
		return false;
	}

	/**
	 * The newest local subscription row, but only when it belongs to THIS site.
	 *
	 * The table records a contract, a plan, a price and dates. It has never
	 * recorded which SITE any of that is for, and both local reads took the
	 * newest row with no domain condition — so a database copied to a staging
	 * host handed the copy the original's subscription. A merchant who cloned
	 * their shop to test the integration saw an active subscription on the
	 * dashboard, complete with real billing dates, while the service (asked
	 * about the staging hostname, which it had never heard of) refused every
	 * sync as Free Plan. Worse, checkout then refused too, with "this store
	 * already has an active service subscription" — so the one screen that
	 * could have sold them a subscription for the new domain would not.
	 *
	 * @param int $user_id WordPress user id, or 0 for any row.
	 * @return array|false
	 */
	private function get_local_subscription_row( $user_id ) {
		$this->ensure_subscription_table();
		global $wpdb;
		$table   = esc_sql( erp7sync_db_table( 'odoo_subscriptions' ) );
		$user_id = (int) $user_id;
		if ( $user_id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Local subscription lookup.
			$subscription = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE user_id = %d ORDER BY updated_at DESC LIMIT 1", $user_id ), ARRAY_A );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Local subscription lookup.
			$subscription = $wpdb->get_row( "SELECT * FROM `{$table}` ORDER BY updated_at DESC LIMIT 1", ARRAY_A );
		}
		if ( ! $subscription ) {
			return false;
		}
		if ( ! $this->local_subscription_is_this_site() ) {
			$this->logger->info(
				sprintf(
					erp7sync_log_text( 'Ignoring a local subscription record: it was fetched for %1$s and this site is %2$s, so it belongs to another store. Subscribe this site to give it a subscription of its own.' ),
					(string) get_option( 'erp7sync_billing_domain', '' ),
					site_url()
				),
				'subscription'
			);
			return false;
		}
		return $subscription;
	}

	/**
	 * Whether the local subscription data was fetched for the site reading it.
	 *
	 * erp7sync_billing_domain is written every time the service answers about a
	 * subscription, so a mismatch is proof the rows are another site's. An
	 * EMPTY one is proof of nothing: rows written before that option existed
	 * carry none, and refusing those would take the subscription away from
	 * stores that really have one the moment they upgrade. So only a domain
	 * that is present AND different counts against the rows.
	 *
	 * @return bool
	 */
	private function local_subscription_is_this_site() {
		$stored = $this->subscription_host( (string) get_option( 'erp7sync_billing_domain', '' ) );
		if ( '' === $stored ) {
			return true;
		}
		$current = $this->subscription_host( site_url() );
		if ( '' === $current ) {
			return true;
		}
		return $stored === $current;
	}

	/**
	 * The comparable host of a domain or URL.
	 *
	 * www and the bare domain are one site, not two: a shop that moved between
	 * them must not lose the subscription it is paying for.
	 *
	 * @param string $value Domain or URL.
	 * @return string Lowercased host without a leading www., or ''.
	 */
	private function subscription_host( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return '';
		}
		if ( false === strpos( $value, '//' ) ) {
			$value = 'https://' . $value;
		}
		$host = strtolower( (string) wp_parse_url( $value, PHP_URL_HOST ) );
		return 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : $host;
	}

	public function get_user_subscription( $user_id, $require_fresh = false ) {
		return $this->get_subscription_for_domain( site_url(), $require_fresh, (int) $user_id );
	}

	public function get_subscription_for_domain( $domain, $require_fresh = false, $user_id = 0 ) {
		$domain = is_string( $domain ) ? trim( $domain ) : '';
		if ( '' === $domain ) {
			return false;
		}
		$cache_key = 'erp7sync_subscription_' . md5( $domain );
		if ( ! $require_fresh ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				$this->sync_contract_id_to_user( $user_id, $cached );
				return $cached;
			}
			// Cache-only path: fall back to local DB without a blocking middleware call.
			$subscription = $this->get_local_subscription_row( $user_id );
			if ( $subscription ) {
				$this->sync_contract_id_to_user( $user_id, $subscription );
				return $subscription;
			}
			return false;
		}
		$response = $this->middleware_api->get_subscription_status( $domain );
		$data = $this->normalize_subscription_data( $response );
		if ( ! empty( $data ) ) {
			set_transient( $cache_key, $data, 5 * MINUTE_IN_SECONDS );
			$this->sync_contract_id_to_user( $user_id, $data );
			$this->remember_billing_domain( $domain );
			$this->upsert_subscription_record( array(
				'contract_id' => $data['contract_id'] ?? '',
				'user_id' => $user_id,
				'plan_id' => $data['plan_id'] ?? '',
				'plan_name' => $data['plan_name'] ?? '',
				'price' => $data['price'] ?? 0,
				'billing_period' => $data['billing_period'] ?? '',
				'billing_interval' => $data['billing_interval'] ?? 1,
				'status' => $data['status'] ?? '',
				'next_payment_date' => $data['next_payment_date'] ?? null,
				'end_date' => $data['end_date'] ?? null,
			) );
			$this->record_subscription_verification( $domain, $this->get_verification_status( $data ) );
			return $data;
		}
		// The connector answered but reported no subscription. That answer is
		// authoritative (it serves canceled-but-still-paid subscriptions too),
		// so purge stale local records instead of resurrecting them — otherwise
		// a leftover dev/test row keeps showing a phantom subscription forever.
		if ( ! is_wp_error( $response ) && is_array( $response ) ) {
			$this->purge_local_subscription_state( $domain, $user_id );
			return false;
		}

		// Middleware unreachable (network error): fall back to local DB so a
		// transient outage does not downgrade a paying site mid-session.
		$subscription = $this->get_local_subscription_row( $user_id );
		if ( $subscription ) {
			$this->sync_contract_id_to_user( $user_id, $subscription );
			return $subscription;
		}
		return false;
	}

	/**
	 * Remove locally cached/stored subscription state for this site.
	 *
	 * Called when the connector authoritatively reports no subscription for the
	 * domain. Recent 'pending' rows are preserved so the checkout → webhook race
	 * window (subscription created but not yet finalized server-side) survives.
	 *
	 * @param string $domain  Domain used for the middleware lookup.
	 * @param int    $user_id Optional user whose contract meta to clear.
	 */
	public function purge_local_subscription_state( $domain, $user_id = 0 ) {
		delete_transient( 'erp7sync_subscription_' . md5( $domain ) );

		$this->ensure_subscription_table();
		global $wpdb;
		$table = esc_sql( erp7sync_db_table( 'odoo_subscriptions' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Authoritative purge of stale local subscription rows.
		$wpdb->query(
			"DELETE FROM `{$table}` WHERE NOT ( status = 'pending' AND updated_at > ( NOW() - INTERVAL 1 HOUR ) )"
		);

		// Per-contract snapshot options written by the checkout callback.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cleanup of stale per-contract snapshot options.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name NOT LIKE %s",
				$wpdb->esc_like( 'erp7sync_subscription_' ) . '%',
				$wpdb->esc_like( '_transient' ) . '%'
			)
		);

		if ( $user_id > 0 ) {
			delete_user_meta( $user_id, 'erp7sync_contract_id' );
		}

		$this->clear_subscription_cache();

		if ( class_exists( 'ERP7Sync_SaaS_Validator' ) ) {
			$validator = ERP7Sync_SaaS_Validator::get_instance();
			$validator->clear_domain_cache( $domain );
		}
	}

	/**
	 * Resolve contract ID for cancellation and other user-scoped billing actions.
	 *
	 * Pricing UI reads subscription by domain (middleware/cache/DB), but cancel previously
	 * only checked user meta — sync whenever we have a subscription record.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return string Contract ID or empty string.
	 */
	public function resolve_contract_id_for_user( $user_id ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return '';
		}
		$contract_id = get_user_meta( $user_id, 'erp7sync_contract_id', true );
		if ( ! empty( $contract_id ) ) {
			return sanitize_text_field( $contract_id );
		}
		$subscription = $this->get_user_subscription( $user_id, true );
		if ( is_array( $subscription ) && ! empty( $subscription['contract_id'] ) ) {
			$contract_id = sanitize_text_field( $subscription['contract_id'] );
			update_user_meta( $user_id, 'erp7sync_contract_id', $contract_id );
			return $contract_id;
		}
		return '';
	}

	/**
	 * Persist contract_id from a subscription record to user meta when available.
	 *
	 * @param int   $user_id      WordPress user ID.
	 * @param array $subscription Subscription data.
	 */
	private function sync_contract_id_to_user( $user_id, $subscription ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 || ! is_array( $subscription ) || empty( $subscription['contract_id'] ) ) {
			return;
		}
		update_user_meta( $user_id, 'erp7sync_contract_id', sanitize_text_field( $subscription['contract_id'] ) );
	}

	public function normalize_subscription_data( $response ) {
		if ( is_wp_error( $response ) || ! is_array( $response ) ) {
			return array();
		}
		$data = array();
		if ( isset( $response['data'] ) && is_array( $response['data'] ) && ! empty( $response['data'] ) ) {
			$data = $response['data'];
		} elseif ( isset( $response['subscription'] ) && is_array( $response['subscription'] ) && ! empty( $response['subscription'] ) ) {
			$data = $response['subscription'];
		} else {
			$status = isset( $response['status'] ) ? $response['status'] : '';
			$valid_statuses = array( 'active', 'pending', 'paused', 'canceled', 'cancelled', 'expired', 'refunded', 'inactive' );
			$has_contract = ! empty( $response['contract_id'] ) || ! empty( $response['id'] );
			if ( $has_contract || ( is_string( $status ) && in_array( $status, $valid_statuses, true ) ) ) {
				$data = $response;
			}
		}
		if ( empty( $data ) || ! is_array( $data ) ) {
			return array();
		}
		if ( empty( $data['contract_id'] ) && ! empty( $data['id'] ) ) {
			$data['contract_id'] = $data['id'];
		}
		if ( empty( $data['status'] ) && ! empty( $data['plan_status'] ) ) {
			$data['status'] = $data['plan_status'];
		}
		if ( empty( $data['plan_id'] ) && ! empty( $data['plan_type'] ) ) {
			$data['plan_id'] = $data['plan_type'];
		}
		if ( empty( $data['plan_name'] ) && ! empty( $data['plan_type'] ) ) {
			$data['plan_name'] = $data['plan_type'];
		}
		if ( ! isset( $data['price'] ) && isset( $data['plan_cost'] ) ) {
			$data['price'] = $data['plan_cost'];
		}
		if ( empty( $data['billing_period'] ) && ! empty( $data['plan_period'] ) ) {
			$data['billing_period'] = $data['plan_period'];
		}
		if ( ! isset( $data['billing_interval'] ) && isset( $data['interval'] ) ) {
			$data['billing_interval'] = $data['interval'];
		}
		if ( isset( $data['status'] ) && 'cancelled' === $data['status'] ) {
			$data['status'] = 'canceled';
		}
		return $data;
	}

	public function cancel_user_subscription( $user_id ) {
		$user_id = (int) $user_id;
		$this->clear_subscription_cache();

		$live_subscription = $this->fetch_live_middleware_subscription();
		$contract_id = '';
		$preferred_domain = '';

		if ( is_array( $live_subscription ) ) {
			$contract_id = ! empty( $live_subscription['contract_id'] ) ? sanitize_text_field( $live_subscription['contract_id'] ) : '';
			$preferred_domain = ! empty( $live_subscription['billing_domain'] ) ? $live_subscription['billing_domain'] : '';
			if ( $user_id > 0 ) {
				$this->sync_contract_id_to_user( $user_id, $live_subscription );
			}
		}

		if ( empty( $contract_id ) ) {
			$contract_id = $this->resolve_contract_id_for_user( $user_id );
		}

		if ( empty( $contract_id ) ) {
			return new WP_Error( 'no_subscription', __( 'User does not have an active subscription', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		$domains = $this->get_billing_domain_candidates( $preferred_domain );
		$admin_url = admin_url( 'admin.php?page=wc-odoo-settings&tab=features' );
		$redirect_url = home_url();
		$last_error = null;

		foreach ( $domains as $domain ) {
			$result = $this->middleware_api->cancel_subscription(
				$contract_id,
				$domain,
				$admin_url,
				$redirect_url
			);
			if ( ! is_wp_error( $result ) ) {
				$this->mark_subscription_canceled_locally( $contract_id, $user_id );
				$this->clear_subscription_cache();
				return true;
			}
			$last_error = $result;
			if ( ! $this->is_subscription_not_found_error( $result ) ) {
				return $result;
			}
		}

		// Middleware has no record for this site; clear stale local billing data.
		if ( ! is_array( $live_subscription ) ) {
			$this->mark_subscription_canceled_locally( $contract_id, $user_id );
			$this->clear_subscription_cache();
			$this->logger->warning(
				sprintf( erp7sync_log_text( 'Billing API: No remote subscription found for contract %s; marked local record canceled.' ), $contract_id ),
				'billing'
			);
			return true;
		}

		return $last_error ? $last_error : new WP_Error(
			'cancel_failed',
			__( 'Unable to cancel subscription. Please contact support.', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
		);
	}

	/**
	 * Reactivate the user's canceled-at-period-end subscription (undo cancel).
	 *
	 * @param int $user_id User ID.
	 * @return true|WP_Error
	 */
	public function reactivate_user_subscription( $user_id ) {
		$contract_id      = '';
		$preferred_domain = '';

		$live_subscription = $this->fetch_live_middleware_subscription();
		if ( is_array( $live_subscription ) ) {
			$contract_id      = ! empty( $live_subscription['contract_id'] ) ? sanitize_text_field( $live_subscription['contract_id'] ) : '';
			$preferred_domain = ! empty( $live_subscription['billing_domain'] ) ? $live_subscription['billing_domain'] : '';
		}
		if ( empty( $contract_id ) ) {
			$contract_id = $this->resolve_contract_id_for_user( $user_id );
		}
		if ( empty( $contract_id ) ) {
			return new WP_Error( 'no_subscription', __( 'No subscription found to reactivate.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		$domains    = $this->get_billing_domain_candidates( $preferred_domain );
		$last_error = null;

		foreach ( $domains as $domain ) {
			$result = $this->middleware_api->reactivate_subscription( $contract_id, $domain );
			if ( ! is_wp_error( $result ) ) {
				// Reflect the reactivation locally right away (the connector is authoritative;
				// the next status sync would fix this anyway, but the UI should not lag).
				global $wpdb;
				$table = erp7sync_db_table( 'odoo_subscriptions' );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->query( $wpdb->prepare(
					"UPDATE `{$table}` SET status = 'active', end_date = NULL, updated_at = NOW() WHERE contract_id = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned escaped table name.
					$contract_id
				) );
				$this->clear_subscription_cache();
				return true;
			}
			$last_error = $result;
			if ( ! $this->is_subscription_not_found_error( $result ) ) {
				return $result;
			}
		}

		return $last_error ? $last_error : new WP_Error(
			'reactivate_failed',
			__( 'Unable to reactivate subscription. Please contact support.', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
		);
	}

	/**
	 * Fetch the live subscription record from middleware across domain variants.
	 *
	 * @return array|false Subscription data with billing_domain key, or false.
	 */
	private function fetch_live_middleware_subscription() {
		foreach ( $this->get_billing_domain_candidates() as $domain ) {
			$response = $this->middleware_api->get_subscription_status( $domain );
			$data = $this->normalize_subscription_data( $response );
			if ( empty( $data['contract_id'] ) ) {
				continue;
			}
			$data['billing_domain'] = $domain;
			$this->remember_billing_domain( $domain );
			return $data;
		}
		return false;
	}

	/**
	 * Domain values that may have been used when the subscription was created.
	 *
	 * @param string $preferred_domain Domain to try first.
	 * @return string[]
	 */
	private function get_billing_domain_candidates( $preferred_domain = '' ) {
		$candidates = array();
		if ( is_string( $preferred_domain ) && '' !== trim( $preferred_domain ) ) {
			$candidates[] = trim( $preferred_domain );
		}
		$stored_domain = get_option( 'erp7sync_billing_domain', '' );
		if ( is_string( $stored_domain ) && '' !== trim( $stored_domain ) ) {
			$candidates[] = trim( $stored_domain );
		}
		$candidates[] = site_url();
		$candidates[] = home_url();
		$candidates[] = get_site_url();
		if ( function_exists( 'erp7sync_get_setting' ) ) {
			$configured_domain = erp7sync_get_setting( 'domain', '' );
			if ( is_string( $configured_domain ) && '' !== trim( $configured_domain ) ) {
				$candidates[] = trim( $configured_domain );
			}
		}
		foreach ( $candidates as $url ) {
			$parsed = wp_parse_url( $url );
			if ( empty( $parsed['host'] ) ) {
				continue;
			}
			$host = $parsed['host'];
			$candidates[] = $host;
			if ( ! empty( $parsed['scheme'] ) ) {
				$origin = $parsed['scheme'] . '://' . $host;
				if ( ! empty( $parsed['port'] ) ) {
					$origin .= ':' . $parsed['port'];
				}
				$candidates[] = $origin;
				$candidates[] = rtrim( $origin, '/' ) . '/';
			}
		}
		return array_values( array_unique( array_filter( array_map( 'trim', $candidates ) ) ) );
	}

	/**
	 * Remember the domain value middleware accepted for billing lookups.
	 *
	 * @param string $domain Domain or site URL.
	 */
	private function remember_billing_domain( $domain ) {
		$domain = is_string( $domain ) ? trim( $domain ) : '';
		if ( '' === $domain ) {
			return;
		}
		update_option( 'erp7sync_billing_domain', $domain, false );
	}

	/**
	 * Whether a middleware error indicates the remote subscription record is missing.
	 *
	 * @param WP_Error $error Error object.
	 * @return bool
	 */
	public function is_subscription_not_found_error( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return false;
		}
		$message = strtolower( $error->get_error_message() );
		return false !== strpos( $message, 'not found' )
			|| false !== strpos( $message, 'no subscription' )
			|| false !== strpos( $message, 'does not have an active subscription' );
	}

	/**
	 * Update local WP subscription storage after cancellation.
	 *
	 * @param string $contract_id Contract ID.
	 * @param int    $user_id     WordPress user ID.
	 */
	private function mark_subscription_canceled_locally( $contract_id, $user_id ) {
		$record = $this->get_subscription_by_contract_id( $contract_id, false );
		if ( ! is_array( $record ) ) {
			$record = array();
		}
		$record['contract_id'] = $contract_id;
		$record['user_id'] = $user_id > 0 ? $user_id : ( isset( $record['user_id'] ) ? (int) $record['user_id'] : 0 );
		$record['status'] = 'canceled';
		$this->upsert_subscription_record( $record );
		$this->record_subscription_verification( site_url(), 'canceled' );
		if ( class_exists( 'ERP7Sync_SaaS_Validator' ) ) {
			ERP7Sync_SaaS_Validator::get_instance()->clear_domain_cache( site_url() );
			if ( $user_id > 0 ) {
				ERP7Sync_SaaS_Validator::get_instance()->clear_cache( $user_id );
			}
		}
	}

	public function user_has_active_subscription( $user_id, $require_fresh = false ) {
		$subscription = $this->get_user_subscription( $user_id, $require_fresh );
		return $this->is_subscription_active( $subscription );
	}

	public function is_subscription_active( $subscription ) {
		if ( ! is_array( $subscription ) ) {
			return false;
		}
		$status = isset( $subscription['status'] ) ? $subscription['status'] : '';
		$end_date = isset( $subscription['end_date'] ) ? $subscription['end_date'] : '';
		$end_timestamp = ! empty( $end_date ) ? strtotime( $end_date ) : false;
		$now = time();
		if ( false !== $end_timestamp && $end_timestamp > 0 && $end_timestamp <= $now ) {
			return false;
		}
		if ( 'active' === $status ) {
			return true;
		}
		if ( in_array( $status, array( 'canceled', 'cancelled' ), true ) ) {
			return false !== $end_timestamp && $end_timestamp > $now;
		}
		return false;
	}

	public function upsert_subscription_record( $record ) {
		if ( empty( $record['contract_id'] ) ) {
			return false;
		}
		$this->ensure_subscription_table();
		global $wpdb;
		$table = esc_sql( erp7sync_db_table( 'odoo_subscriptions' ) );
		$existing = $this->get_subscription_by_contract_id( $record['contract_id'], false );
		if ( is_array( $existing ) ) {
			$record = wp_parse_args( $record, $existing );
		}
		if ( empty( $record['user_id'] ) && ! empty( $record['contract_id'] ) ) {
			if ( $existing && ! empty( $existing['user_id'] ) && $existing['user_id'] > 0 ) {
				$record['user_id'] = (int) $existing['user_id'];
			} else {
				$user_id = $wpdb->get_var( $wpdb->prepare( "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = 'erp7sync_contract_id' AND meta_value = %s LIMIT 1", $record['contract_id'] ) );
				if ( $user_id && $user_id > 0 ) {
					$record['user_id'] = (int) $user_id;
				}
			}
		}
		$now = current_time( 'mysql' );
		$record['created_at'] = empty( $record['created_at'] ) ? ( $existing && ! empty( $existing['created_at'] ) ? $existing['created_at'] : $now ) : $record['created_at'];
		$record['updated_at'] = $now;
		$data = array(
			'contract_id' => $record['contract_id'],
			'user_id' => isset( $record['user_id'] ) ? (int) $record['user_id'] : 0,
			'plan_id' => isset( $record['plan_id'] ) ? $record['plan_id'] : '',
			'plan_name' => isset( $record['plan_name'] ) ? $record['plan_name'] : '',
			'price' => isset( $record['price'] ) ? (float) $record['price'] : 0,
			'billing_period' => isset( $record['billing_period'] ) ? $record['billing_period'] : '',
			'billing_interval' => isset( $record['billing_interval'] ) ? (int) $record['billing_interval'] : 1,
			'status' => isset( $record['status'] ) ? $record['status'] : '',
			'next_payment_date' => isset( $record['next_payment_date'] ) ? $record['next_payment_date'] : null,
			'end_date' => isset( $record['end_date'] ) ? $record['end_date'] : null,
			'created_at' => $record['created_at'],
			'updated_at' => $record['updated_at'],
		);
		$formats = array( '%s', '%d', '%s', '%s', '%f', '%s', '%d', '%s', '%s', '%s', '%s', '%s' );
		$result = $wpdb->replace( $table, $data, $formats );
		if ( false === $result ) {
			// This used to fail in silence. A contract id too long for the column
			// (a checkout session id against the old varchar(64)) was dropped
			// here, leaving the store with no record of its own subscription and
			// no clue why — so say it, with the length that would not fit.
			$this->logger->error(
				sprintf(
					erp7sync_log_text( 'Could not save subscription record for contract %1$s (%2$d chars): %3$s' ),
					$data['contract_id'],
					strlen( (string) $data['contract_id'] ),
					$wpdb->last_error ? $wpdb->last_error : 'unknown database error'
				),
				'billing'
			);
		}
		if ( ! empty( $data['user_id'] ) && $data['user_id'] > 0 ) {
			update_user_meta( $data['user_id'], 'erp7sync_contract_id', $data['contract_id'] );
			if ( class_exists( 'ERP7Sync_SaaS_Validator' ) ) {
				ERP7Sync_SaaS_Validator::get_instance()->clear_cache( (int) $data['user_id'] );
			}
		}
		if ( class_exists( 'ERP7Sync_SaaS_Validator' ) ) {
			ERP7Sync_SaaS_Validator::get_instance()->clear_domain_cache( site_url() );
		}
		$this->clear_subscription_cache();
		return false !== $result;
	}

	public function record_subscription_verification( $domain, $status ) {
		if ( empty( $domain ) ) {
			return;
		}
		update_option( 'erp7sync_subscription_last_verified_' . md5( $domain ), time() );
		update_option( 'erp7sync_subscription_last_status_' . md5( $domain ), sanitize_text_field( $status ) );
	}

	public function get_verification_status( $subscription ) {
		if ( ! is_array( $subscription ) ) {
			return '';
		}
		$status = isset( $subscription['status'] ) ? $subscription['status'] : '';
		if ( $this->is_subscription_active( $subscription ) && ! in_array( $status, array( 'active', 'pending', 'paused' ), true ) ) {
			return 'active';
		}
		return $status;
	}

	private function is_subscription_within_grace( $domain ) {
		$hours = (int) apply_filters( 'erp7sync_subscription_grace_hours', 24 );
		if ( $hours <= 0 ) {
			return false;
		}
		$last_verified = (int) get_option( 'erp7sync_subscription_last_verified_' . md5( $domain ), 0 );
		return $last_verified > 0 && ( time() - $last_verified ) <= ( $hours * HOUR_IN_SECONDS );
	}

	private function can_use_grace_period( $domain ) {
		if ( ! $this->is_subscription_within_grace( $domain ) ) {
			return false;
		}
		$status = get_option( 'erp7sync_subscription_last_status_' . md5( $domain ), '' );
		return in_array( $status, array( 'active', 'pending', 'paused' ), true );
	}

	private function clear_subscription_cache() {
		delete_transient( 'erp7sync_subscription_' . md5( site_url() ) );
	}

	private function ensure_subscription_table() {
		global $wpdb;
		$table = esc_sql( erp7sync_db_table( 'odoo_subscriptions' ) );
		$table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		if ( ! $table_exists && function_exists( 'erp7sync_create_tables' ) ) {
			erp7sync_create_tables();
		}
	}

	/**
	 * Get (minting if needed) the token that authenticates the browser's return
	 * from Stripe Checkout to the admin callback.
	 *
	 * A WP nonce cannot be used here: the return URL is handed to the external
	 * checkout and stays valid for up to 7 days, beyond nonce lifetime.
	 *
	 * @return string Token to append to the checkout return URL.
	 */
	public function get_return_token() {
		$stored = get_option( 'erp7sync_subscription_return_token', array() );
		if ( is_array( $stored ) && ! empty( $stored['token'] ) && ! empty( $stored['expires'] ) && time() < (int) $stored['expires'] ) {
			return (string) $stored['token'];
		}
		$token = wp_generate_password( 32, false, false );
		update_option(
			'erp7sync_subscription_return_token',
			array(
				'token'   => $token,
				'expires' => time() + 7 * DAY_IN_SECONDS,
			),
			false
		);
		return $token;
	}

	/**
	 * Verify a checkout-return token from the callback request.
	 *
	 * @param string $token Token from the request.
	 * @return bool Whether the token matches the stored, unexpired token.
	 */
	public function verify_return_token( $token ) {
		$stored = get_option( 'erp7sync_subscription_return_token', array() );
		if ( ! is_array( $stored ) || empty( $stored['token'] ) || empty( $stored['expires'] ) || time() >= (int) $stored['expires'] ) {
			return false;
		}
		return is_string( $token ) && '' !== $token && hash_equals( (string) $stored['token'], $token );
	}

	public function get_checkout_url( $contract_id, $user_id = 0 ) {
		if ( empty( $contract_id ) ) {
			return false;
		}
		$url = get_transient( 'erp7sync_checkout_url_' . $contract_id );
		if ( ! empty( $url ) ) {
			return esc_url_raw( $url );
		}
		if ( $user_id > 0 ) {
			$url = get_user_meta( $user_id, 'erp7sync_pending_checkout_url_' . $contract_id, true );
			if ( ! empty( $url ) ) {
				return esc_url_raw( $url );
			}
		}
		return false;
	}

	public function clear_checkout_url( $contract_id, $user_id = 0 ) {
		if ( empty( $contract_id ) ) {
			return;
		}
		delete_transient( 'erp7sync_checkout_url_' . $contract_id );
		if ( $user_id > 0 ) {
			delete_user_meta( $user_id, 'erp7sync_pending_checkout_url_' . $contract_id );
		}
	}

	/**
	 * Whether the connector said it ends the replaced plan once the new
	 * checkout is paid. Older connectors never say so.
	 *
	 * @param array $response The checkout answer.
	 * @return bool
	 */
	private function connector_replaces_on_payment( $response ) {
		if ( ! is_array( $response ) ) {
			return false;
		}
		if ( ! empty( $response['replaces_on_payment'] ) ) {
			return true;
		}
		return isset( $response['data'] ) && is_array( $response['data'] ) && ! empty( $response['data']['replaces_on_payment'] );
	}

	public function extract_confirmation_url( $response, $context = 'subscription' ) {
		if ( is_wp_error( $response ) || ! is_array( $response ) ) {
			return false;
		}
		$paths = array( 'confirmation_url', 'data.confirmation_url', 'subscription.confirmation_url', 'contract.confirmation_url', 'data.subscription.confirmation_url', 'data.contract.confirmation_url' );
		foreach ( $paths as $path ) {
			$keys = explode( '.', $path );
			$value = $response;
			$found = true;
			foreach ( $keys as $key ) {
				if ( isset( $value[ $key ] ) ) {
					$value = $value[ $key ];
				} else {
					$found = false;
					break;
				}
			}
			if ( $found && is_string( $value ) && ! empty( $value ) ) {
				return esc_url_raw( $value );
			}
		}
		return false;
	}
}
// phpcs:enable
