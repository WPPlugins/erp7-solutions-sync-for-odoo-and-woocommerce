<?php
/**
 * Subscription Sync Handler
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Subscription Sync Class
 */
class ERP7Sync_Subscription_Sync {

	const CRON_HOOK = 'erp7sync_subscription_sync';

	private $logger;
	private $middleware_api;
	private $subscription_manager;

	public function __construct() {
		$this->logger = new ERP7Sync_Logger();
		$this->middleware_api = new ERP7Sync_Middleware_API();
		$this->subscription_manager = new ERP7Sync_Subscription_Manager();
		add_action( self::CRON_HOOK, array( $this, 'sync_all_subscriptions' ) );
		$this->schedule_sync();
	}

	private function schedule_sync() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 300, 'hourly', self::CRON_HOOK );
		}
	}

	public function sync_all_subscriptions() {
		$domain = site_url();
		$response = $this->middleware_api->get_subscription_status( $domain );

		// "This store has no subscription" is an answer, not a failure, and it is
		// the one this job most needs to act on. It arrives two ways: a 200 that
		// normalizes to nothing, and a not-found error. Ignoring it left a local
		// row claiming a plan the service had never heard of — a leftover from a
		// different connector, or from a subscription moved to another store — so
		// the header said "Pro plan active" while the page below offered a free
		// trial, and free-plan usage went uncounted because the metering asks the
		// same question. The purge keeps recent 'pending' rows, so a checkout
		// still waiting on its webhook is not swept away.
		$not_found = is_wp_error( $response ) && $this->subscription_manager->is_subscription_not_found_error( $response );
		if ( is_wp_error( $response ) && ! $not_found ) {
			$this->logger->warning( sprintf( erp7sync_log_text( 'Subscription sync failed: %s' ), $response->get_error_message() ), 'billing' );
			return;
		}

		$data = $not_found ? array() : $this->subscription_manager->normalize_subscription_data( $response );
		if ( empty( $data ) ) {
			$this->subscription_manager->purge_local_subscription_state( $domain, get_current_user_id() );
			$this->logger->info( erp7sync_log_text( 'Connector reports no subscription for this store; cleared local subscription state.' ), 'billing' );
		} else {
			$this->update_local_subscription( $data );
		}

		// The banners and meters read a cached usage summary; without this the
		// DB is updated but the UI keeps showing the old plan.
		if ( function_exists( 'erp7sync_flush_usage_cache' ) ) {
			// This job runs because the plan may have changed, so the remembered
			// summary cannot be trusted to describe it either.
			erp7sync_flush_usage_cache( true );
		}
	}

	private function update_local_subscription( $data ) {
		if ( empty( $data['contract_id'] ) ) {
			return false;
		}
		update_option( 'erp7sync_subscription_' . sanitize_key( $data['contract_id'] ), $data );
		$user_id = get_current_user_id();
		if ( empty( $user_id ) && ! empty( $data['contract_id'] ) ) {
			$existing_subscription = $this->subscription_manager->get_subscription_by_contract_id( $data['contract_id'], false );
			if ( $existing_subscription && ! empty( $existing_subscription['user_id'] ) && $existing_subscription['user_id'] > 0 ) {
				$user_id = (int) $existing_subscription['user_id'];
			} else {
				global $wpdb;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lookup contract owner in usermeta.
				$user_id = $wpdb->get_var( $wpdb->prepare( "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = 'erp7sync_contract_id' AND meta_value = %s LIMIT 1", $data['contract_id'] ) );
				$user_id = $user_id ? (int) $user_id : 0;
			}
		}
		$this->subscription_manager->upsert_subscription_record( array(
			'contract_id' => $data['contract_id'],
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
		$this->subscription_manager->record_subscription_verification( site_url(), $this->subscription_manager->get_verification_status( $data ) );
		return true;
	}
}
