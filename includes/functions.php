<?php
/**
 * Core functions for ERP7 Sync
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Helpers must be available during activation/uninstall (before erp7sync_load_files).
if ( defined( 'ERP7SYNC_PLUGIN_DIR' ) && file_exists( ERP7SYNC_PLUGIN_DIR . 'includes/helpers.php' ) ) {
	require_once ERP7SYNC_PLUGIN_DIR . 'includes/helpers.php';
}
// "Download invoice" in My Account. Loaded with the functions because its hooks
// run on the storefront, where the admin classes are not.
if ( defined( 'ERP7SYNC_PLUGIN_DIR' ) && file_exists( ERP7SYNC_PLUGIN_DIR . 'includes/invoice-download.php' ) ) {
	require_once ERP7SYNC_PLUGIN_DIR . 'includes/invoice-download.php';
}
if ( defined( 'ERP7SYNC_PLUGIN_DIR' ) && file_exists( ERP7SYNC_PLUGIN_DIR . 'includes/group-prices.php' ) ) {
	require_once ERP7SYNC_PLUGIN_DIR . 'includes/group-prices.php';
}
// Translations from Odoo for WPML and Polylang shops. Loaded everywhere: the
// guards in it (orders, exports, meta copying) run on the storefront too.
if ( defined( 'ERP7SYNC_PLUGIN_DIR' ) && file_exists( ERP7SYNC_PLUGIN_DIR . 'includes/multilingual.php' ) ) {
	require_once ERP7SYNC_PLUGIN_DIR . 'includes/multilingual.php';
}

/**
 * Production connector API base URL.
 *
 * @return string
 */
function erp7sync_get_production_connector_api_url() {
	if ( defined( 'ERP7SYNC_PRODUCTION_API_BASE_URL' ) ) {
		return trailingslashit( ERP7SYNC_PRODUCTION_API_BASE_URL );
	}
	return 'https://wp.odooconnector.cloud/api/';
}

/**
 * Former production API bases (migrate saved settings away from these).
 *
 * @return string[]
 */
function erp7sync_get_legacy_production_connector_api_urls() {
	$urls = array(
		'https://odooconector.cloud/api/',
		'https://odoowpconnector.devwork.in/api/',
	);
	/**
	 * Filter legacy production connector API URLs.
	 *
	 * @param string[] $urls Trailing-slash normalized bases.
	 */
	$urls = apply_filters( 'erp7sync_legacy_production_connector_api_urls', $urls );
	return array_values(
		array_filter(
			array_map(
				static function ( $url ) {
					return erp7sync_normalize_connector_api_url( $url );
				},
				(array) $urls
			)
		)
	);
}

/**
 * Local connector API base URL for development.
 *
 * @return string
 */
function erp7sync_get_local_connector_api_url() {
	if ( defined( 'ERP7SYNC_LOCAL_API_BASE_URL' ) ) {
		return trailingslashit( ERP7SYNC_LOCAL_API_BASE_URL );
	}
	return 'http://localhost:7041/api/';
}

/**
 * Whether this WordPress site should use the local connector server.
 *
 * @return bool
 */
/**
 * Base URL the connector should POST webhooks to (no trailing slash).
 * Always https for public sites so connector never follows broken HTTP→HTTPS redirects.
 *
 * @return string
 */
function erp7sync_get_callback_base_url() {
	$url = function_exists( 'home_url' ) ? home_url() : '';
	$url = untrailingslashit( is_string( $url ) ? $url : '' );
	if ( '' === $url ) {
		return '';
	}
	if ( function_exists( 'erp7sync_is_local_dev_site' ) && erp7sync_is_local_dev_site() ) {
		return $url;
	}
	// Force https for production/public callbacks.
	if ( 0 === stripos( $url, 'http://' ) ) {
		$url = 'https://' . substr( $url, 7 );
	}
	return $url;
}

function erp7sync_is_local_dev_site() {
	if ( defined( 'ERP7SYNC_USE_LOCAL_CONNECTOR' ) ) {
		return (bool) ERP7SYNC_USE_LOCAL_CONNECTOR;
	}
	if ( defined( 'WP_ENVIRONMENT_TYPE' ) && in_array( WP_ENVIRONMENT_TYPE, array( 'local', 'development' ), true ) ) {
		return true;
	}
	if ( function_exists( 'wp_get_environment_type' ) ) {
		$env = wp_get_environment_type();
		if ( in_array( $env, array( 'local', 'development' ), true ) ) {
			return true;
		}
	}
	if ( function_exists( 'home_url' ) ) {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( is_string( $host ) ) {
			if ( in_array( $host, array( 'localhost', '127.0.0.1' ), true ) ) {
				return true;
			}
			$local_tlds = array( '.local', '.test', '.localhost' );
			foreach ( $local_tlds as $tld ) {
				if ( strlen( $host ) > strlen( $tld ) && substr( $host, -strlen( $tld ) ) === $tld ) {
					return true;
				}
			}
		}
	}
	return false;
}

/**
 * Fetch active sellable plans from the connector (cached).
 *
 * @return array Plans keyed by slug.
 */
/**
 * Announcement authored in the connector admin, cached locally.
 * Returns array|null. Remote content: every field is sanitized here, and the
 * renderer escapes again on output — this is never trusted markup.
 *
 * @param bool $force_refresh Skip the cache.
 * @return array|null
 */
function erp7sync_get_announcement( $force_refresh = false ) {
	$erp7sync_list = erp7sync_get_announcements( $force_refresh );
	return empty( $erp7sync_list ) ? null : $erp7sync_list[0];
}

/**
 * Every announcement this store should see, in the order to show them.
 *
 * The connector can aim an announcement at particular stores, and a store that
 * had one stopped seeing general announcements, because only one was ever
 * read. It now answers with an `announcements` list: the store's own first,
 * then the newest general one.
 *
 * A connector that has not been updated sends only `data`, which is read as a
 * list of one, so an older service keeps working unchanged.
 *
 * @param bool $force_refresh Skip the cache.
 * @return array List of announcements, each with id, title, message, type,
 *               link_url and link_label. Empty when there is nothing to show.
 */
function erp7sync_get_announcements( $force_refresh = false ) {
	$cached = get_transient( 'erp7sync_connector_announcements' );
	if ( ! $force_refresh && false !== $cached ) {
		// 'none' is the negative-cache sentinel (a real answer is an array).
		return is_array( $cached ) ? $cached : array();
	}

	if ( ! erp7sync_ensure_class( 'ERP7Sync_Middleware_API' ) ) {
		return array();
	}

	$api    = new ERP7Sync_Middleware_API();
	$result = $api->get_announcement();
	if ( is_wp_error( $result ) ) {
		set_transient( 'erp7sync_connector_announcements', 'none', 5 * MINUTE_IN_SECONDS );
		return array();
	}

	// The list when the connector sends one; otherwise the single `data` it
	// has always sent, as a list of one.
	$erp7sync_items = array();
	if ( is_array( $result ) && isset( $result['announcements'] ) && is_array( $result['announcements'] ) ) {
		$erp7sync_items = $result['announcements'];
	} elseif ( is_array( $result ) && isset( $result['data'] ) && is_array( $result['data'] ) ) {
		$erp7sync_items = array( $result['data'] );
	}

	$erp7sync_types = array( 'info', 'success', 'warning', 'critical' );
	$announcements  = array();
	foreach ( $erp7sync_items as $item ) {
		if ( ! is_array( $item ) || empty( $item['id'] ) || empty( $item['message'] ) ) {
			continue;
		}
		$erp7sync_type   = isset( $item['type'] ) ? sanitize_key( (string) $item['type'] ) : 'info';
		$announcements[] = array(
			'id'         => absint( $item['id'] ),
			'title'      => isset( $item['title'] ) ? sanitize_text_field( (string) $item['title'] ) : '',
			'message'    => sanitize_text_field( (string) $item['message'] ),
			'type'       => in_array( $erp7sync_type, $erp7sync_types, true ) ? $erp7sync_type : 'info',
			'link_url'   => ! empty( $item['link_url'] ) ? esc_url_raw( (string) $item['link_url'] ) : '',
			'link_label' => ! empty( $item['link_label'] ) ? sanitize_text_field( (string) $item['link_label'] ) : '',
		);
	}

	if ( empty( $announcements ) ) {
		set_transient( 'erp7sync_connector_announcements', 'none', 5 * MINUTE_IN_SECONDS );
		return array();
	}

	// Short TTL: an announcement edited or deleted in the connector should
	// reach stores within minutes, not an hour.
	set_transient( 'erp7sync_connector_announcements', $announcements, 10 * MINUTE_IN_SECONDS );
	return $announcements;
}

/**
 * Drop the cached announcements so the next read refetches.
 */
function erp7sync_flush_announcement_cache() {
	delete_transient( 'erp7sync_connector_announcements' );
	// The key used before a store could see more than one. Cleared too, so an
	// upgrade does not leave a stale row behind forever.
	delete_transient( 'erp7sync_connector_announcement' );
}

/**
 * The plans the connector sells, for the pricing cards and checkout.
 *
 * A failed fetch is never stored as an answer. An empty list reads as "this
 * connector sells nothing", which blanks the Pro card — no price, no subscribe
 * button — and used to stick for five minutes on every store whose plans call
 * happened to fail once. On failure we keep serving the last plans the
 * connector did give us (in an option, so a transient flush cannot lose them)
 * and retry a minute later.
 *
 * @param bool $force   Skip the cache and refetch now.
 * @param int  $timeout Seconds to wait for the connector.
 * @return array
 */
function erp7sync_get_connector_pricing_plans( $force = false, $timeout = 20 ) {
	if ( $force ) {
		delete_transient( 'erp7sync_connector_pricing_plans' );
		delete_transient( 'erp7sync_connector_pricing_plans_retry' );
		delete_transient( 'erp7sync_connector_pricing_addons' );
	}

	$cached = get_transient( 'erp7sync_connector_pricing_plans' );
	if ( is_array( $cached ) ) {
		return $cached;
	}

	// A fetch failed moments ago: serve the last good list instead of calling a
	// connector that is down on every single admin page load.
	if ( get_transient( 'erp7sync_connector_pricing_plans_retry' ) ) {
		return erp7sync_last_known_pricing_plans();
	}

	// Load the class on demand. The settings/API files are included only for
	// admin, cron and REST requests, so a bare class_exists() made the plans
	// come back empty on every other context — a front-end page view, a queue
	// job, WP-CLI — and empty reads as "this connector sells nothing".
	if ( ! erp7sync_ensure_class( 'ERP7Sync_Middleware_API' ) ) {
		return erp7sync_last_known_pricing_plans();
	}

	$plans  = array();
	$api    = new ERP7Sync_Middleware_API();
	$result = $api->get_pricing_plans( $timeout );
	if ( is_wp_error( $result ) ) {
		set_transient( 'erp7sync_connector_pricing_plans_retry', 1, MINUTE_IN_SECONDS );
		return erp7sync_last_known_pricing_plans();
	}

	$items = array();
	if ( isset( $result['data'] ) && is_array( $result['data'] ) ) {
		$items = $result['data'];
	} elseif ( is_array( $result ) && isset( $result[0] ) && is_array( $result[0] ) ) {
		$items = $result;
	}

	foreach ( $items as $item ) {
		if ( ! is_array( $item ) || empty( $item['slug'] ) ) {
			continue;
		}
		$slug = sanitize_key( (string) $item['slug'] );
		if ( '' === $slug ) {
			continue;
		}
		// A plan with no price is not something a store can be sold, so it never
		// reaches the cards. Worth knowing when a plan the connector lists seems
		// to have gone missing here.
		$price = isset( $item['price'] ) ? (float) $item['price'] : 0;
		if ( $price <= 0 ) {
			continue;
		}
		// Every plan is rebuilt into this shape, so a field the connector starts
		// sending is dropped unless it is named here.
		$plans[ $slug ] = array(
			'name'             => isset( $item['name'] ) ? sanitize_text_field( (string) $item['name'] ) : $slug,
			'slug'             => $slug,
			'price'            => $price,
			'billing_period'   => isset( $item['billing_period'] ) ? sanitize_text_field( (string) $item['billing_period'] ) : 'month',
			'billing_interval' => isset( $item['billing_interval'] ) ? absint( $item['billing_interval'] ) : 1,
			'trial_days'       => isset( $item['trial_days'] ) ? absint( $item['trial_days'] ) : 0,
			// The plan this store is subscribed to, as the connector sees it. A
			// connector too old to send it leaves every plan unmarked, which is
			// the same as a store that is subscribed to nothing.
			'current'          => ! empty( $item['current'] ),
			// How it can be paid for. An older connector sends nothing, which
			// means card only, as it always was.
			'gateways'         => ( isset( $item['gateways'] ) && is_array( $item['gateways'] ) )
				? array_values( array_intersect( array( 'stripe', 'paypal' ), array_map( 'sanitize_key', array_map( 'strval', $item['gateways'] ) ) ) )
				: array( 'stripe' ),
		);
	}

	// The add-ons come in the same answer and are cached beside the plans, not
	// in them: every reader walks the plans list as slug => plan, and an extra
	// entry there would read as a plan. An older connector sends none, which is
	// stored as an empty list so it is not asked again on every load. They are
	// kept a little longer than the plans so they never run out first: a plans
	// fetch always rewrites them, and add-ons missing beside cached plans would
	// cost a second fetch.
	set_transient( 'erp7sync_connector_pricing_addons', erp7sync_sanitize_connector_addons( is_array( $result ) && isset( $result['addons'] ) ? $result['addons'] : array() ), 6 * MINUTE_IN_SECONDS );

	delete_transient( 'erp7sync_connector_pricing_plans_retry' );
	set_transient( 'erp7sync_connector_pricing_plans', $plans, 5 * MINUTE_IN_SECONDS );
	if ( ! empty( $plans ) ) {
		update_option( 'erp7sync_connector_pricing_plans_last', $plans, false );
	} else {
		// The connector answered, and it really has nothing to sell this store —
		// don't keep resurrecting plans it has withdrawn.
		delete_option( 'erp7sync_connector_pricing_plans_last' );
	}
	return $plans;
}

/**
 * The add-ons the connector sells beside the plans, for the Plans tab.
 *
 * Read from the same answer as the plans and cached with them. When the plans
 * are cached but the add-ons are not (the plans were fetched by an older
 * version of this plugin), the plans are fetched once more. While a fetch is
 * failing there are no add-ons: the card is simply not shown, which is safer
 * than offering a purchase on an answer we could not get.
 *
 * A saved list that says "no paid plan" is asked for again when the store has
 * one: see erp7sync_plan_answer_outdated().
 *
 * @param bool $force   Skip the cache and refetch now.
 * @param int  $timeout Seconds to wait for the connector.
 * @return array List of { key, name, price, currency, billing_period, bought, available|null, reason }.
 */
function erp7sync_get_connector_addons( $force = false, $timeout = 20 ) {
	$cached = $force ? false : get_transient( 'erp7sync_connector_pricing_addons' );
	if ( is_array( $cached ) && ! erp7sync_plan_answer_outdated( isset( $cached[0]['reason'] ) ? $cached[0]['reason'] : '' ) ) {
		return $cached;
	}
	if ( ! $force && get_transient( 'erp7sync_connector_pricing_plans_retry' ) ) {
		return array();
	}
	erp7sync_get_connector_pricing_plans( true, $timeout );
	$fetched = get_transient( 'erp7sync_connector_pricing_addons' );
	return is_array( $fetched ) ? $fetched : array();
}

/**
 * The connector's add-on list, in a fixed shape with every value cleaned.
 *
 * `available` is kept as null when the connector did not say: that is not the
 * same as "yes", and the card is only offered on a yes.
 *
 * @param mixed $items The `addons` from /pricing/plans.
 * @return array
 */
function erp7sync_sanitize_connector_addons( $items ) {
	$addons = array();
	if ( ! is_array( $items ) ) {
		return $addons;
	}
	foreach ( $items as $item ) {
		if ( ! is_array( $item ) || empty( $item['key'] ) ) {
			continue;
		}
		$key = sanitize_key( (string) $item['key'] );
		if ( '' === $key ) {
			continue;
		}
		$addons[] = array(
			'key'            => $key,
			'name'           => isset( $item['name'] ) ? sanitize_text_field( (string) $item['name'] ) : $key,
			'price'          => isset( $item['price'] ) ? (float) $item['price'] : 0.0,
			'currency'       => isset( $item['currency'] ) ? sanitize_key( (string) $item['currency'] ) : 'usd',
			'billing_period' => isset( $item['billing_period'] ) ? sanitize_key( (string) $item['billing_period'] ) : '',
			'bought'         => ! empty( $item['bought'] ),
			'available'      => array_key_exists( 'available', $item ) ? (bool) $item['available'] : null,
			'reason'         => isset( $item['reason'] ) ? sanitize_key( (string) $item['reason'] ) : '',
		);
	}
	return $addons;
}

/**
 * The last plans the connector gave this store, used while a fetch is failing.
 *
 * @return array
 */
function erp7sync_last_known_pricing_plans() {
	$last = get_option( 'erp7sync_connector_pricing_plans_last', array() );
	return is_array( $last ) ? $last : array();
}

/**
 * Whether the pricing cards have nothing to show because the connector could
 * not be reached — as opposed to the connector saying it sells nothing.
 *
 * Lets the Plans tab say "pricing is temporarily unavailable, try again"
 * instead of drawing an empty Pro card with no price and no button.
 *
 * @return bool
 */
function erp7sync_pricing_plans_unavailable() {
	if ( ! get_transient( 'erp7sync_connector_pricing_plans_retry' ) ) {
		return false;
	}
	return empty( erp7sync_last_known_pricing_plans() );
}

/**
 * Whether the Features tab should offer paid subscription checkout.
 *
 * Shown only when the connector reports at least one sellable plan.
 *
 * @return bool
 */
function erp7sync_should_show_paid_subscription() {
	if ( defined( 'ERP7SYNC_SHOW_PAID_SUBSCRIPTION' ) ) {
		return (bool) ERP7SYNC_SHOW_PAID_SUBSCRIPTION;
	}
	$plans = erp7sync_get_connector_pricing_plans();
	if ( ! empty( $plans ) ) {
		return true;
	}
	return (bool) apply_filters( 'erp7sync_show_paid_subscription', false );
}

/**
 * Default connector API URL for this environment.
 *
 * @return string
 */
function erp7sync_get_default_api_base_url() {
	if ( defined( 'ERP7SYNC_DEFAULT_API_BASE_URL' ) ) {
		return trailingslashit( ERP7SYNC_DEFAULT_API_BASE_URL );
	}
	if ( erp7sync_is_local_dev_site() ) {
		return erp7sync_get_local_connector_api_url();
	}
	return erp7sync_get_production_connector_api_url();
}

/**
 * Normalize a connector API URL.
 *
 * @param string $url Raw URL.
 * @return string
 */
function erp7sync_normalize_connector_api_url( $url ) {
	$url = is_string( $url ) ? trim( $url ) : '';
	if ( '' === $url ) {
		return '';
	}
	return trailingslashit( esc_url_raw( untrailingslashit( $url ) ) );
}

/**
 * Saved connector URL from options (without local/production resolution).
 *
 * @return string
 */
function erp7sync_get_saved_connector_api_url() {
	$unified_settings = get_option( 'erp7sync_integration_settings', array() );
	if ( is_array( $unified_settings ) && ! empty( $unified_settings['api_url'] ) ) {
		return (string) $unified_settings['api_url'];
	}
	$saved = get_option( 'erp7sync_api_url', '' );
	return is_string( $saved ) ? $saved : '';
}

/**
 * Resolve which connector API URL to use (local dev auto-switch supported).
 *
 * @param string $saved_url Saved URL from settings, if any.
 * @return string
 */
function erp7sync_resolve_connector_api_url( $saved_url = '' ) {
	// A wp-config override beats everything, the saved setting included.
	//
	// Without this there is no way to point a store somewhere else without
	// editing its database or installing a differently-built zip — which is how
	// a staging build ends up on a live site and stays there, because the URL
	// baked into the build is only a DEFAULT and loses to whatever is already
	// saved in settings. One line in wp-config.php now moves any environment to
	// a dev, staging or production connector, and deleting that line puts it
	// back. Nothing is written to the database, so it cannot be forgotten about.
	//
	//   define( 'ERP7SYNC_CONNECTOR_API_URL', 'https://dev.example.com/api/' );
	if ( defined( 'ERP7SYNC_CONNECTOR_API_URL' ) && ERP7SYNC_CONNECTOR_API_URL ) {
		$erp7sync_forced = erp7sync_normalize_connector_api_url( (string) ERP7SYNC_CONNECTOR_API_URL );
		if ( '' !== $erp7sync_forced ) {
			return $erp7sync_forced;
		}
	}

	$saved_url  = erp7sync_normalize_connector_api_url( $saved_url );
	$production = erp7sync_normalize_connector_api_url( erp7sync_get_production_connector_api_url() );
	$local      = erp7sync_normalize_connector_api_url( erp7sync_get_local_connector_api_url() );
	$legacy     = function_exists( 'erp7sync_get_legacy_production_connector_api_urls' )
		? erp7sync_get_legacy_production_connector_api_urls()
		: array();

	// Treat former defaults as "no custom URL" so installs move to the current production base.
	if ( '' !== $saved_url && in_array( $saved_url, $legacy, true ) ) {
		$saved_url = '';
	}

	// Explicitly saved URL always wins (including production on a local WordPress site).
	if ( '' !== $saved_url ) {
		return $saved_url;
	}

	// No saved URL: local sites use localhost connector; others use production default.
	if ( erp7sync_is_local_dev_site() ) {
		return $local;
	}

	return erp7sync_get_default_api_base_url();
}

/**
 * Whether wp-config.php is forcing the connector URL.
 *
 * The settings field has to say so. An admin who types a URL, saves, and sees
 * requests still going somewhere else has no way to work out why.
 *
 * @return string The forced URL, or '' when nothing is overriding.
 */
function erp7sync_forced_connector_api_url() {
	if ( ! defined( 'ERP7SYNC_CONNECTOR_API_URL' ) || ! ERP7SYNC_CONNECTOR_API_URL ) {
		return '';
	}
	return erp7sync_normalize_connector_api_url( (string) ERP7SYNC_CONNECTOR_API_URL );
}

/**
 * Effective connector API URL for all plugin HTTP calls.
 *
 * @return string
 */
function erp7sync_get_connector_api_url() {
	return erp7sync_resolve_connector_api_url( erp7sync_get_saved_connector_api_url() );
}

/**
 * Run the unified API queue dispatcher in the current HTTP request (does not rely on wp-cron.php loopback).
 * Call after enqueueing rows so exports/imports start immediately on Local/staging where cron is unreliable.
 *
 * @return void
 */
function erp7sync_run_api_queue_dispatcher_now() {
	static $depth = 0;
	if ( $depth > 0 ) {
		return;
	}
	if ( ! has_action( 'erp7sync_process_api_queue_all' ) ) {
		return;
	}
	++$depth;
	do_action( 'erp7sync_process_api_queue_all' );
	--$depth;
}

/**
 * Activation hook callback
 */
/**
 * REST routes schema version. Bump when webhook paths change so sites auto-flush rewrites once.
 */
if ( ! defined( 'ERP7SYNC_REST_ROUTES_VERSION' ) ) {
	define( 'ERP7SYNC_REST_ROUTES_VERSION', 6 );
}

/**
 * GET health response for webhook routes (browser / uptime checks).
 * Real callbacks use POST.
 *
 * @return WP_REST_Response
 */
function erp7sync_rest_webhook_health() {
	return new WP_REST_Response(
		array(
			'success' => true,
			'endpoint' => 'order-sync-callback',
			'message'  => 'Webhook endpoint is active. Use POST with job_id and webhook secret.',
			'methods'  => array( 'GET', 'POST' ),
		),
		200
	);
}

/**
 * Register order-sync webhook REST routes early (before init:10 / rest_api_init).
 *
 * Must not depend on ERP7Sync_Integration::get_instance() which runs at init:20 —
 * too late for rest_api_init (fires at init:10), which caused 404 until Permalinks were re-saved.
 */
function erp7sync_register_rest_routes() {
	$get_route = array(
		'methods'             => 'GET',
		'permission_callback' => '__return_true',
		'callback'            => 'erp7sync_rest_webhook_health',
	);
	$post_route = array(
		'methods'             => 'POST',
		'permission_callback' => '__return_true',
		'callback'            => 'erp7sync_handle_order_sync_webhook',
	);

	register_rest_route( 'odoo-connector/v1', '/order-sync-callback', $get_route );
	register_rest_route( 'odoo-connector/v1', '/order-sync-callback', $post_route );
	register_rest_route( 'odoo-connector/v1', '/webhook', $get_route );
	register_rest_route( 'odoo-connector/v1', '/webhook', $post_route );

	// Real-time stock pushed in from the merchant's own Odoo. A route of its
	// own: the callback above is built around matching a job_id to an API queue
	// row and soft-acknowledges anything it cannot find, and a pushed event has
	// no queue row. Same shared secret, checked the same way, before any work.
	$erp7sync_stock_push_file = ERP7SYNC_PLUGIN_DIR . 'includes/functions-stock-push.php';
	if ( ! function_exists( 'erp7sync_handle_stock_push' ) && file_exists( $erp7sync_stock_push_file ) ) {
		require_once $erp7sync_stock_push_file;
	}
	if ( function_exists( 'erp7sync_handle_stock_push' ) ) {
		register_rest_route(
			'odoo-connector/v1',
			'/stock-push',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => 'erp7sync_rest_stock_push_health',
			)
		);
		register_rest_route(
			'odoo-connector/v1',
			'/stock-push',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => 'erp7sync_handle_stock_push',
			)
		);
	}

	// Products changed in Odoo, pushed in by the connector. Like the stock
	// route, a route of its own with the same shared secret checked first; it
	// queues the ids and answers at once, and the queue worker imports them.
	$erp7sync_product_push_file = ERP7SYNC_PLUGIN_DIR . 'includes/functions-product-push.php';
	if ( ! function_exists( 'erp7sync_handle_product_push' ) && file_exists( $erp7sync_product_push_file ) ) {
		require_once $erp7sync_product_push_file;
	}
	if ( function_exists( 'erp7sync_handle_product_push' ) ) {
		register_rest_route(
			'odoo-connector/v1',
			'/product-push',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => 'erp7sync_handle_product_push',
			)
		);
	}

	// Support: the connector's admin asks the store for its own logs and
	// environment, instead of a week of emails asking the merchant for them.
	// Read-only, authenticated with the same shared secret as the callbacks,
	// and only ever answered on request — there is no schedule behind it.
	$erp7sync_diagnostics_file = ERP7SYNC_PLUGIN_DIR . 'includes/functions-diagnostics.php';
	if ( ! function_exists( 'erp7sync_rest_diagnostics' ) && file_exists( $erp7sync_diagnostics_file ) ) {
		require_once $erp7sync_diagnostics_file;
	}
	if ( function_exists( 'erp7sync_rest_diagnostics' ) ) {
		$erp7sync_diagnostics_args = array(
			'limit'   => array( 'type' => 'integer', 'required' => false ),
			'level'   => array( 'type' => 'string', 'required' => false ),
			'context' => array( 'type' => 'string', 'required' => false ),
			'since'   => array( 'type' => 'string', 'required' => false ),
			'search'  => array( 'type' => 'string', 'required' => false ),
			// WordPress's own error log: large, and belongs to the whole site
			// rather than this plugin, so it travels only when asked for.
			'debug_log' => array( 'type' => 'string', 'required' => false ),
			// WordPress's own Site Health report — the "system report" a
			// merchant is otherwise asked to copy out by hand.
			'site_health' => array( 'type' => 'string', 'required' => false ),
		);
		$erp7sync_diagnostics_route = array(
			'methods'             => array( 'GET', 'POST' ),
			'permission_callback' => '__return_true',
			'callback'            => 'erp7sync_rest_diagnostics',
			'args'                => $erp7sync_diagnostics_args,
		);
		register_rest_route( 'odoo-connector/v1', '/diagnostics', $erp7sync_diagnostics_route );
	}
}

/**
 * Flush rewrite rules once when REST route version changes (upload/replace without re-activate).
 */
function erp7sync_maybe_flush_rest_rewrites() {
	$stored = (int) get_option( 'erp7sync_rest_routes_version', 0 );
	if ( $stored === (int) ERP7SYNC_REST_ROUTES_VERSION ) {
		return;
	}
	flush_rewrite_rules( false );
	update_option( 'erp7sync_rest_routes_version', ERP7SYNC_REST_ROUTES_VERSION, false );
}

/**
 * DB schema version. Bump when any custom table definition changes so existing
 * sites run dbDelta once on upgrade (plugin updates do not fire activation hooks).
 */
if ( ! defined( 'ERP7SYNC_DB_VERSION' ) ) {
	// 2: queue timestamps written on the site-local clock (was UTC), plus the
	// type_status_id index and a one-shot repair of already-skewed rows.
	// 3: one-shot repair of _odoo_variation_id rows that stored the WooCommerce
	// variation id instead of the Odoo variant id (see erp7sync_repair_variation_odoo_ids).
	// 4: subscriptions.contract_id widened from 64 to 191, so a Stripe checkout
	// session id fits (see erp7sync_migrate_subscriptions_table).
	// 5: one-shot clearing of _erp7sync_awaiting_price left on products that are
	// already live (see erp7sync_repair_awaiting_price_markers).
	define( 'ERP7SYNC_DB_VERSION', 5 );
}

/**
 * Run dbDelta table creation/upgrade once whenever the schema version changes.
 * erp7sync_create_tables() also creates the queue tables.
 */
function erp7sync_maybe_upgrade_db() {
	$stored = (int) get_option( 'erp7sync_db_version', 0 );
	if ( $stored === (int) ERP7SYNC_DB_VERSION ) {
		return;
	}
	erp7sync_create_tables();
	erp7sync_repair_variation_odoo_ids();
	erp7sync_repair_awaiting_price_markers();
	update_option( 'erp7sync_db_version', ERP7SYNC_DB_VERSION, false );
}

/**
 * Clear `_erp7sync_awaiting_price` from products that are already live.
 *
 * The import marks a product it held back as a draft for want of a price, and
 * that mark is what lets the price sync publish it. Until now only the price
 * sync cleared it, so a product published any other way — by hand, by a bulk
 * edit, by a later import — carried the mark for good, and the price sync would
 * publish it again after a merchant deliberately took it off the storefront.
 * Stores upgrading are already in that state: one test store had the mark on
 * all fifteen of its published products.
 *
 * Only published and private products, matching
 * erp7sync_clear_awaiting_price_marker(): a draft is left alone because it may
 * genuinely still be waiting, and so is one in the trash, which comes back as a
 * draft.
 *
 * Runs once, guarded by its own option so a later schema bump cannot repeat it.
 *
 * @return int Number of products cleared.
 */
function erp7sync_repair_awaiting_price_markers() {
	if ( get_option( 'erp7sync_awaiting_price_markers_repaired' ) ) {
		return 0;
	}

	global $wpdb;
	$cleared  = 0;
	$batch    = 500;
	$max_runs = 200; // Hard stop: 100k products, far past any real catalogue.

	for ( $run = 0; $run < $max_runs; $run++ ) {
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- one-off repair, no cache to use.
		$post_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT pm.post_id
				FROM {$wpdb->postmeta} pm
				INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				WHERE pm.meta_key = %s
					AND p.post_type = %s
					AND p.post_status IN ( 'publish', 'private' )
				LIMIT %d",
				'_erp7sync_awaiting_price',
				'product',
				$batch
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		if ( empty( $post_ids ) ) {
			break;
		}

		foreach ( $post_ids as $post_id ) {
			// delete_post_meta(), not a bulk DELETE, so the post-meta cache is
			// invalidated — a stale cached value would outlive the repair.
			delete_post_meta( (int) $post_id, '_erp7sync_awaiting_price' );
			$cleared++;
		}

		if ( count( $post_ids ) < $batch ) {
			break;
		}
	}

	update_option( 'erp7sync_awaiting_price_markers_repaired', 1, false );

	if ( $cleared > 0 && class_exists( 'ERP7Sync_Logger' ) ) {
		$logger = new ERP7Sync_Logger();
		$logger->info(
			sprintf(
				erp7sync_log_text( 'Cleared the "waiting for a price" marker from %d published product(s); the price sync no longer republishes them after you unpublish one.' ),
				$cleared
			),
			'upgrade'
		);
	}

	return $cleared;
}

/**
 * Clear _odoo_variation_id values that hold the WooCommerce variation id.
 *
 * Product export used to write the Woo variation id into this meta instead of
 * the Odoo product.product id it is supposed to hold. The value looks valid, so
 * later stock, price and order-line lookups resolved it against Odoo and could
 * reach an unrelated record.
 *
 * The correct Odoo ids cannot be recovered locally, so the bad rows are deleted
 * rather than rewritten: an absent mapping falls back to SKU matching and is
 * repopulated by the next sync, while a wrong one keeps mis-targeting silently.
 * Rows where the value coincidentally equals the post id are cleared too — that
 * only forces the same harmless re-resolution.
 *
 * Runs once, guarded by its own option so a later schema bump cannot repeat it.
 *
 * @return int Number of variations cleared.
 */
function erp7sync_repair_variation_odoo_ids() {
	if ( get_option( 'erp7sync_variation_meta_repaired' ) ) {
		return 0;
	}

	global $wpdb;
	$cleared  = 0;
	$batch    = 500;
	$max_runs = 200; // Hard stop: 100k variations, far past any real catalogue.

	for ( $run = 0; $run < $max_runs; $run++ ) {
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- one-off repair, no cache to use.
		$post_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT pm.post_id
				FROM {$wpdb->postmeta} pm
				INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				WHERE pm.meta_key = %s
					AND p.post_type = %s
					AND pm.meta_value = CAST(pm.post_id AS CHAR)
				LIMIT %d",
				'_odoo_variation_id',
				'product_variation',
				$batch
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		if ( empty( $post_ids ) ) {
			break;
		}

		foreach ( $post_ids as $post_id ) {
			// delete_post_meta(), not a bulk DELETE, so the post-meta cache is
			// invalidated — a stale cached value would outlive the repair.
			delete_post_meta( (int) $post_id, '_odoo_variation_id' );
			$cleared++;
		}

		if ( count( $post_ids ) < $batch ) {
			break;
		}
	}

	update_option( 'erp7sync_variation_meta_repaired', 1, false );

	if ( $cleared > 0 && class_exists( 'ERP7Sync_Logger' ) ) {
		$logger = new ERP7Sync_Logger();
		$logger->info(
			sprintf(
				erp7sync_log_text( 'Cleared %d variation(s) whose _odoo_variation_id held the WooCommerce id; they will be re-linked on the next sync.' ),
				$cleared
			),
			'upgrade'
		);
	}

	return $cleared;
}

/**
 * Plugin activation hook callback.
 *
 * Fires when the plugin is activated.
 *
 * @hook register_activation_hook
 */
function erp7sync_activate() {
	// Check if WooCommerce is active.
	$erp7sync_active_plugins = (array) get_option( 'active_plugins', array() );
	if ( is_multisite() ) {
		$erp7sync_active_plugins = array_merge( $erp7sync_active_plugins, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
	}
	if ( ! in_array( 'woocommerce/woocommerce.php', $erp7sync_active_plugins, true ) ) {
		wp_die(
			esc_html__( 'WooCommerce plugin is required. Odoo Integration requires WooCommerce to be installed and active.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			esc_html__( 'Plugin Activation Error', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			array( 'back_link' => true )
		);
	}

	// When this store first installed the plugin.
	//
	// Written once and never overwritten: deactivating, reactivating or
	// updating must not reset it, or "installed 3 days ago" would describe the
	// last update rather than the store's age. Reinstalling after a real
	// uninstall does start it again — uninstall removes the option with
	// everything else, and at that point the store genuinely is new.
	if ( ! get_option( 'erp7sync_installed_at' ) ) {
		update_option( 'erp7sync_installed_at', gmdate( 'Y-m-d H:i:s' ), false );
	}

	// Create database tables.
	erp7sync_create_tables();
	update_option( 'erp7sync_db_version', ERP7SYNC_DB_VERSION, false );

	// Set default options.
	erp7sync_set_default_options();

	// Mandatory webhook secret for middleware callbacks.
	erp7sync_ensure_order_sync_webhook_secret();

	// Ensure /wp-json/ rewrite rules exist so webhook routes resolve without manual Permalinks visit.
	flush_rewrite_rules( false );
	update_option( 'erp7sync_rest_routes_version', ERP7SYNC_REST_ROUTES_VERSION, false );
}

/**
 * Ensure a webhook secret exists for order-sync callbacks.
 *
 * @return string Secret value.
 */
function erp7sync_ensure_order_sync_webhook_secret() {
	$secret = get_option( 'erp7sync_order_sync_webhook_secret', '' );
	if ( is_string( $secret ) && '' !== $secret ) {
		return $secret;
	}
	$secret = wp_generate_password( 48, false, false );
	update_option( 'erp7sync_order_sync_webhook_secret', $secret, false );
	return $secret;
}

/**
 * Deactivation hook callback.
 *
 * Only unschedules cron events. Settings, credentials, and sync data are
 * preserved so deactivate/reactivate is non-destructive; full data removal
 * happens in uninstall.php via erp7sync_delete_plugin_data().
 */
function erp7sync_deactivate() {
	$erp7sync_cron_hooks = array(
		'erp7sync_sync_products',
		'erp7sync_sync_orders',
		'erp7sync_sync_customers',
		'erp7sync_sync_stock',
		'erp7sync_sync_price',
		'erp7sync_import_orders',
		'erp7sync_process_queue',
		'erp7sync_process_api_queue_all',
		'erp7sync_cleanup_queue',
		'erp7sync_cleanup_api_queue',
		'erp7sync_cleanup_logs',
		'erp7sync_connection_monitor',
		'erp7sync_daily_cache_refresh',
		'erp7sync_subscription_sync',
	);

	foreach ( $erp7sync_cron_hooks as $erp7sync_cron_hook ) {
		wp_clear_scheduled_hook( $erp7sync_cron_hook );
	}

	// Tell the connector, fire-and-forget. Deactivation is often temporary
	// (debugging, updates), so the connector only records a timestamp for it —
	// the goodbye email is reserved for a real uninstall.
	erp7sync_send_goodbye_ping( 'deactivated' );

	// Reported, so it is no longer waiting. A store that reactivates and later
	// deactivates again without answering would otherwise send this answer a
	// second time, dated to the wrong departure.
	delete_option( 'erp7sync_deactivation_answer' );
}

/**
 * Tell the connector the plugin was deactivated or uninstalled.
 *
 * The connector owns the goodbye email (it has SMTP and the store record);
 * the store only reports the event. Runs from the deactivation hook and from
 * uninstall.php, so it must work without the full plugin bootstrapped: only
 * options and functions.php (which uninstall.php already requires).
 *
 * Silent on every failure — a dying plugin has no one to show an error to,
 * and an uninstall must never be blocked by an unreachable service.
 *
 * @param string $reason   'deactivated' or 'uninstalled'.
 * @param bool   $blocking Wait for the response. Uninstall passes true, because
 *                         a non-blocking request can be torn down with the
 *                         process before it is ever sent.
 * @return void
 */
/**
 * What the goodbye ping says.
 *
 * The answer to "why are you leaving?" is stored when the merchant submits it
 * on the Plugins screen, which happens before deactivation runs — so by the
 * time this builds the payload it is simply there to read. A merchant who
 * skipped the question, or a store deactivated by WP-CLI or another plugin
 * where no question was ever shown, leaves no option behind and the fields are
 * left out: the connector then keeps whatever that store said last time,
 * rather than having it blanked.
 *
 * @since 2.3.7
 *
 * @param string $reason 'deactivated' or 'uninstalled'.
 * @return array The request body.
 */
function erp7sync_goodbye_payload( $reason ) {
	$payload = array(
		'reason'      => sanitize_key( $reason ),
		'domain'      => site_url(),
		'admin_email' => function_exists( 'erp7sync_notification_email' ) ? erp7sync_notification_email() : get_option( 'admin_email' ),
	);

	$answer = get_option( 'erp7sync_deactivation_answer', array() );
	if ( ! is_array( $answer ) ) {
		return $payload;
	}

	$key     = isset( $answer['reason'] ) ? sanitize_key( (string) $answer['reason'] ) : '';
	$details = isset( $answer['details'] ) ? trim( (string) $answer['details'] ) : '';
	if ( '' === $key && '' === $details ) {
		return $payload;
	}

	// Optional on the server: an older connector ignores both fields, so a new
	// plugin on an old connector reports the event exactly as it did before.
	$payload['feedback_reason']  = $key;
	$payload['feedback_details'] = mb_substr( $details, 0, 2000 );

	return $payload;
}

function erp7sync_send_goodbye_ping( $reason, $blocking = false ) {
	$token = get_option( 'erp7sync_api_token', '' );
	if ( ! is_string( $token ) || '' === $token ) {
		return; // Never registered with the connector — nobody to notify.
	}

	$settings  = get_option( 'erp7sync_integration_settings', array() );
	$saved_url = ( is_array( $settings ) && ! empty( $settings['api_url'] ) ) ? (string) $settings['api_url'] : '';
	$base      = function_exists( 'erp7sync_resolve_connector_api_url' )
		? erp7sync_resolve_connector_api_url( $saved_url )
		: $saved_url;
	if ( ! is_string( $base ) || '' === $base ) {
		return;
	}

	wp_remote_post(
		trailingslashit( $base ) . 'auth/goodbye',
		array(
			'timeout'  => $blocking ? 5 : 2,
			'blocking' => (bool) $blocking,
			'headers'  => array(
				'Authorization' => 'Bearer ' . $token,
				'Content-Type'  => 'application/json',
			),
			'body'     => wp_json_encode( erp7sync_goodbye_payload( $reason ) ),
		)
	);
}

/**
 * Create plugin database tables
 */
function erp7sync_create_tables() {
	global $wpdb;

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin activation creates custom tables via dbDelta.

	$charset_collate = $wpdb->get_charset_collate();
	$table_name = esc_sql( erp7sync_db_table( 'odoo_logs' ) );

	$sql = "CREATE TABLE IF NOT EXISTS `{$table_name}` (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        log_time datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
        log_message text NOT NULL,
        log_type varchar(50) DEFAULT '' NOT NULL,
        log_context varchar(100) DEFAULT '' NOT NULL,
        PRIMARY KEY (id),
        KEY log_type (log_type),
        KEY log_time (log_time)
    ) {$charset_collate};";

	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	dbDelta( $sql );

	// Migrate existing tables - add log_context column if missing.
	erp7sync_migrate_logs_table();

	// Subscription table for SaaS billing. contract_id is 191, not 64: a Stripe
	// checkout session id (cs_test_…, cs_live_…) is 66 characters or more and did
	// not fit, so every pending-checkout row was rejected and silently lost. 191
	// is the widest a utf8mb4 unique key allows.
	$subscription_table = esc_sql( erp7sync_db_table( 'odoo_subscriptions' ) );
	$subscription_sql = "CREATE TABLE IF NOT EXISTS `{$subscription_table}` (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		contract_id varchar(191) NOT NULL,
		user_id bigint(20) unsigned NOT NULL,
		plan_id varchar(100) DEFAULT '' NOT NULL,
		plan_name varchar(191) DEFAULT '' NOT NULL,
		price decimal(10,2) DEFAULT 0 NOT NULL,
		billing_period varchar(20) DEFAULT '' NOT NULL,
		billing_interval int(11) unsigned DEFAULT 1 NOT NULL,
		status varchar(20) DEFAULT '' NOT NULL,
		next_payment_date datetime DEFAULT NULL,
		end_date datetime DEFAULT NULL,
		created_at datetime NOT NULL,
		updated_at datetime NOT NULL,
		PRIMARY KEY (id),
		UNIQUE KEY contract_id (contract_id),
		KEY user_id (user_id),
		KEY status (status)
	) {$charset_collate};";
	dbDelta( $subscription_sql );

	// Widen contract_id on tables created before 191 (dbDelta only creates here).
	erp7sync_migrate_subscriptions_table();

	// Create queue tables
	erp7sync_create_queue_tables();

	// phpcs:enable
}

/**
 * Widen the subscriptions table's contract_id column.
 *
 * It was varchar(64). A Stripe subscription id fits; a checkout session id
 * (cs_test_…, cs_live_…) is 66 characters or more and does not, so $wpdb->replace()
 * returned false and the row was dropped without a word. The store then had no
 * local record of a checkout in progress, and whatever older row happened to be
 * newest — a leftover from another connector, say — went on being treated as
 * this store's subscription.
 */
function erp7sync_migrate_subscriptions_table() {
	if ( '1' === (string) get_option( 'erp7sync_subscriptions_contract_id_191', '' ) ) {
		return;
	}

	global $wpdb;
	$table = esc_sql( erp7sync_db_table( 'odoo_subscriptions' ) );

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Migration for a custom table.
	$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
	if ( ! $exists ) {
		return;
	}

	$column = $wpdb->get_row( "SHOW COLUMNS FROM `{$table}` LIKE 'contract_id'", ARRAY_A );
	if ( is_array( $column ) && false === strpos( strtolower( (string) $column['Type'] ), 'varchar(64)' ) ) {
		update_option( 'erp7sync_subscriptions_contract_id_191', '1', false );
		return;
	}

	$wpdb->query( "ALTER TABLE `{$table}` MODIFY contract_id varchar(191) NOT NULL" );
	// phpcs:enable

	if ( '' === (string) $wpdb->last_error ) {
		update_option( 'erp7sync_subscriptions_contract_id_191', '1', false );
	}
}

/**
 * Migrate logs table to add missing columns
 */
function erp7sync_migrate_logs_table() {
	if ( '1' === (string) get_option( 'erp7sync_logs_context_column', '' ) ) {
		return;
	}

	global $wpdb;
	$table_name = esc_sql( erp7sync_db_table( 'odoo_logs' ) );

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Migration for custom logs table.

	// Check if table exists.
	$table_exists = $wpdb->get_var(
		$wpdb->prepare(
			'SHOW TABLES LIKE %s',
			$table_name
		)
	);

	if ( ! $table_exists ) {
		return; // Table doesn't exist, will be created by dbDelta.
	}

	// Check if log_context column exists.
	// Note: Table name is escaped via erp7sync_db_table().
	$column_exists = $wpdb->get_results(
		$wpdb->prepare(
			"SHOW COLUMNS FROM `{$table_name}` LIKE %s",
			'log_context'
		)
	);

	if ( empty( $column_exists ) ) {
		// Add log_context column.
		$wpdb->query(
			"ALTER TABLE `{$table_name}` ADD COLUMN log_context varchar(100) DEFAULT '' NOT NULL AFTER log_type"
		);
		$column_exists = $wpdb->get_results(
			$wpdb->prepare(
				"SHOW COLUMNS FROM `{$table_name}` LIKE %s",
				'log_context'
			)
		);
	}

	if ( ! empty( $column_exists ) ) {
		update_option( 'erp7sync_logs_context_column', '1', false );
	}

	// phpcs:enable
}

/**
 * Log contexts that count as real sync activity for the Dashboard "Last Sync" card.
 *
 * @return string[]
 */
function erp7sync_dashboard_sync_log_contexts() {
	return apply_filters(
		'erp7sync_dashboard_sync_log_contexts',
		array(
			'order',
			'order-import',
			'order-export',
			'product',
			'product-import',
			'product-export',
			'customer',
			'customer-import',
			'customer-export',
			'inventory',
			'stock',
			'price',
		)
	);
}

/**
 * Record the time of the latest product/order/customer sync for the Dashboard.
 *
 * @param string $context Log context.
 * @param string $type    Log type.
 * @return void
 */
function erp7sync_touch_last_sync( $context = '', $type = '' ) {
	if ( 'debug' === $type || '' === $context ) {
		return;
	}
	if ( ! in_array( $context, erp7sync_dashboard_sync_log_contexts(), true ) ) {
		return;
	}
	update_option( 'erp7sync_last_sync_at', current_time( 'mysql' ), false );
	// Stored beside the timestamp so the Dashboard can say WHAT ran, not just
	// when. The context was already being passed in and discarded.
	update_option( 'erp7sync_last_sync_context', $context, false );
}

/**
 * Human label for a sync log context.
 *
 * @param string $context Log context slug.
 * @return string Empty when the slug has no label, so callers can omit the line.
 */
function erp7sync_sync_context_label( $context ) {
	$labels = array(
		'order'           => __( 'Order sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'order-import'    => __( 'Order import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'order-export'    => __( 'Order export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'product'         => __( 'Product sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'product-import'  => __( 'Product import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'product-export'  => __( 'Product export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'customer'        => __( 'Customer sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'customer-import' => __( 'Customer import', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'customer-export' => __( 'Customer export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'inventory'       => __( 'Inventory sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'stock'           => __( 'Stock sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		'price'           => __( 'Price sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
	);
	$labels = apply_filters( 'erp7sync_sync_context_labels', $labels );
	return isset( $labels[ $context ] ) ? $labels[ $context ] : '';
}

/**
 * Which sync last ran, as a human label.
 *
 * Falls back to the log table when the option has not been written yet, so a
 * store that has been syncing since before this shipped still shows something
 * rather than a blank line under "Last Sync".
 *
 * @return string Empty when nothing is known.
 */
function erp7sync_get_last_sync_context_label() {
	$context = (string) get_option( 'erp7sync_last_sync_context', '' );

	if ( '' === $context ) {
		global $wpdb;
		$contexts = erp7sync_dashboard_sync_log_contexts();
		if ( empty( $contexts ) ) {
			return '';
		}
		$table_name           = esc_sql( erp7sync_db_table( 'odoo_logs' ) );
		$context_placeholders = implode( ', ', array_fill( 0, count( $contexts ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Read-only backfill on the plugin log table.
		$context = (string) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT log_context FROM `{$table_name}`
				WHERE log_type != %s AND log_context IN ( {$context_placeholders} )
				ORDER BY log_time DESC LIMIT 1",
				array_merge( array( 'debug' ), $contexts )
			)
		);
		if ( '' !== $context ) {
			update_option( 'erp7sync_last_sync_context', $context, false );
		}
	}

	return '' === $context ? '' : erp7sync_sync_context_label( $context );
}

/**
 * One-time backfill of erp7sync_last_sync_at from existing log rows.
 *
 * @return string MySQL datetime or empty string.
 */
function erp7sync_backfill_last_sync_from_logs() {
	global $wpdb;

	$stored = get_option( 'erp7sync_last_sync_at', '' );
	if ( ! empty( $stored ) ) {
		return (string) $stored;
	}

	$contexts = erp7sync_dashboard_sync_log_contexts();
	if ( empty( $contexts ) ) {
		return '';
	}

	$table_name           = esc_sql( erp7sync_db_table( 'odoo_logs' ) );
	$context_placeholders = implode( ', ', array_fill( 0, count( $contexts ), '%s' ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Read-only one-time backfill on the plugin log table.
	$last_sync_time = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT MAX(log_time) FROM `{$table_name}` WHERE log_type != %s AND log_context IN ( {$context_placeholders} )",
			array_merge( array( 'debug' ), $contexts )
		)
	);

	if ( ! empty( $last_sync_time ) ) {
		update_option( 'erp7sync_last_sync_at', $last_sync_time, false );
		return (string) $last_sync_time;
	}

	return '';
}

/**
 * Human-readable last sync label for the Dashboard card (no log-table scan).
 *
 * @return string
 */
function erp7sync_get_last_sync_label() {
	$at = (string) get_option( 'erp7sync_last_sync_at', '' );
	if ( '' === $at ) {
		$at = erp7sync_backfill_last_sync_from_logs();
	}
	if ( '' === $at ) {
		return __( 'Never', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
	}
	$ts = strtotime( $at );
	if ( ! $ts ) {
		return __( 'Never', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
	}
	/* translators: %s: a time span, e.g. 5 mins */
	return sprintf( __( '%s ago', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), human_time_diff( $ts, current_time( 'timestamp' ) ) );
}

/**
 * Set default plugin options
 */
function erp7sync_set_default_options() {
	$defaults = array(
		'erp7sync_auto_sync_products' => 'no',
		'erp7sync_auto_sync_orders' => 'yes',
		'erp7sync_auto_sync_customers' => 'yes',
		'erp7sync_sync_interval' => 'hourly',
		'erp7sync_log_level' => 'info',
	);

	foreach ( $defaults as $key => $value ) {
		if ( get_option( $key ) === false ) {
			add_option( $key, $value );
		}
	}

	erp7sync_ensure_order_sync_webhook_secret();
}

/**
 * Initialize plugin
 */
function erp7sync_init() {
	// Check if WooCommerce is active.
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', 'erp7sync_wc_missing_notice' );
		return;
	}

	// Load required files.
	erp7sync_load_files();

	// Register webhook routes on plugins_loaded so they are ready when rest_api_init runs at init:10.
	add_action( 'rest_api_init', 'erp7sync_register_rest_routes' );

	// Auto-flush /wp-json/ rewrites after zip upload / upgrade (no manual Permalinks visit).
	add_action( 'init', 'erp7sync_maybe_flush_rest_rewrites', 99 );

	// Run dbDelta once after upgrade when the schema version changed (cheap option check otherwise).
	add_action( 'init', 'erp7sync_maybe_upgrade_db', 98 );

	// Delay main plugin class instantiation until after init to prevent early WooCommerce translation loading.
	if ( class_exists( 'ERP7Sync_Integration' ) ) {
		add_action( 'init', array( 'ERP7Sync_Integration', 'get_instance' ), 20 );
	}
}

/**
 * Load plugin files
 *
 * Loads core files on every request; loads admin/cron-only files only when
 * is_admin() or DOING_CRON so the plugin does not slow front-end when active.
 */
function erp7sync_load_files() {
	// Core: needed on front-end (checkout, logging, API, queue jobs) and everywhere.
	$core = array(
		'helpers.php',
		'field-mapping.php',
		// Function definitions only, and needed from three different kinds of
		// request: the REST route that receives a push, the admin-ajax handler
		// behind the button, and the settings screen that reads the switch.
		// rest_api_init does not fire on admin-ajax, so loading it with the
		// route alone left the button calling a function that was not there.
		'functions-stock-push.php',
		// The worker that imports pushed products runs from the queue
		// dispatcher, on cron and admin requests as well as REST ones.
		'functions-product-push.php',
		'class-odoo-wc-logger.php',
		'class-odoo-wc-api-queue.php',
		'class-odoo-wc-api-base.php',
		'backends/class-odoo-wc-api-json2.php',
		'class-odoo-wc-api.php',
		'class-odoo-wc-connection-validator.php',
		'class-odoo-wc-cache-manager.php',
		'class-odoo-wc-company-helper.php',
		'class-odoo-wc-order-import.php',
		'background-process/class-odoo-wc-customer-export.php',
		'background-process/class-odoo-wc-order-export.php',
		// Front-end sync surface: checkout hooks (woocommerce_thankyou / Store API)
		// and my-account address changes only ever fire on customer-facing
		// requests, so these classes must load outside admin/cron too. Cron is
		// core so the api-queue dispatcher can be scheduled from front-end hits.
		'class-odoo-wc-order-sync.php',
		'class-odoo-wc-customer-sync.php',
		'class-odoo-wc-order-fields.php',
		'class-odoo-wc-shipment-tracking.php',
		'class-odoo-wc-shipment-import.php',
		'class-odoo-wc-health-check.php',
		'class-odoo-wc-cron.php',
	);

	// Admin/cron only: settings UI, batch, subscription/SaaS.
	$admin_cron = array(
		'class-odoo-wc-middleware-api.php',
		'class-odoo-wc-saas-validator.php',
		'class-odoo-wc-subscription-manager.php',
		'class-odoo-wc-subscription-callback.php',
		'class-odoo-wc-subscription-sync.php',
		'class-odoo-wc-subscription-frontend.php',
		'class-odoo-wc-settings.php',
		'settings-transfer.php',
		'class-odoo-wc-dashboard.php',
		'class-odoo-wc-deactivation-feedback.php',
		'class-odoo-wc-product-sync.php',
		'background-process/class-odoo-wc-product-import.php',
		'background-process/class-odoo-wc-realtime-sync.php',
	);

	// REST counts too. Middleware callbacks arrive as REST requests, and applying
	// one needs ERP7Sync_Product_Sync — which lived behind an admin-or-cron gate,
	// so every product callback that landed outside those contexts failed with
	// "Product sync class not loaded" and the import silently lost that product.
	// wp_is_json_request()/REST_REQUEST are only reliable once the request is
	// underway, so also match the plugin's own callback routes by path.
	$erp7sync_is_rest = ( defined( 'REST_REQUEST' ) && REST_REQUEST )
		|| ( function_exists( 'wp_is_json_request' ) && wp_is_json_request() );
	if ( ! $erp7sync_is_rest && isset( $_SERVER['REQUEST_URI'] ) ) {
		$erp7sync_uri     = esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) );
		$erp7sync_is_rest = ( false !== strpos( $erp7sync_uri, 'odoo-connector/v1' ) )
			|| ( false !== strpos( $erp7sync_uri, 'rest_route=' ) && false !== strpos( $erp7sync_uri, 'odoo-connector' ) );
	}

	$load_admin_cron = is_admin() || ( defined( 'DOING_CRON' ) && DOING_CRON ) || $erp7sync_is_rest;

	$includes = $core;
	if ( $load_admin_cron ) {
		$includes = array_merge( $includes, $admin_cron );
	}
	$includes = array_unique( $includes );

	$profile = is_admin() && isset( $_GET['erp7sync_profile'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin-only profiling flag.
	if ( $profile && ! isset( $GLOBALS['erp7sync_load_times'] ) ) {
		$GLOBALS['erp7sync_load_times'] = array();
	}

	foreach ( $includes as $file ) {
		$filepath = erp7sync_resolve_include_path( $file );
		if ( ! $filepath ) {
			continue;
		}
		if ( $profile ) {
			$t0 = microtime( true );
		}
		require_once $filepath;
		if ( $profile ) {
			$GLOBALS['erp7sync_load_times'][] = array(
				'file' => $file,
				'ms'   => round( ( microtime( true ) - $t0 ) * 1000, 2 ),
			);
		}
	}
}

/**
 * Resolve an includes-relative path from Pro plugin dir (if set) or Lite plugin dir.
 *
 * @param string $file Relative path under includes/.
 * @return string|null Absolute path or null.
 */
function erp7sync_resolve_include_path( $file ) {
	$file = ltrim( (string) $file, '/' );
	if ( defined( 'ERP7SYNC_PRO_PLUGIN_DIR' ) ) {
		$pro = ERP7SYNC_PRO_PLUGIN_DIR . 'includes/' . $file;
		if ( file_exists( $pro ) ) {
			return $pro;
		}
	}
	if ( defined( 'ERP7SYNC_PLUGIN_DIR' ) ) {
		$lite = ERP7SYNC_PLUGIN_DIR . 'includes/' . $file;
		if ( file_exists( $lite ) ) {
			return $lite;
		}
	}
	return null;
}

/**
 * Load one of the admin/cron/REST-only classes on demand.
 *
 * The api-queue drain also runs on the `shutdown` hook of ordinary front-end
 * requests — that is the fallback for stores whose WP-Cron never fires. Such a
 * request is not admin, not cron and not REST, so the include gate above has
 * not loaded ERP7Sync_Product_Sync, and applying a product-import row there
 * failed the row with "Product sync class not loaded". The payload had already
 * arrived from the middleware, so the product was simply lost.
 *
 * Loading on demand keeps these files off the front-end requests that do no
 * sync work, instead of widening the gate for every page view.
 *
 * @param string $class_name Class to make available.
 * @return bool True when the class is loaded.
 */
function erp7sync_ensure_class( $class_name ) {
	if ( class_exists( $class_name ) ) {
		return true;
	}

	$erp7sync_lazy_files = array(
		'ERP7Sync_Product_Sync'   => 'class-odoo-wc-product-sync.php',
		'ERP7Sync_Product_Import' => 'background-process/class-odoo-wc-product-import.php',
		'ERP7Sync_Realtime_Sync'  => 'background-process/class-odoo-wc-realtime-sync.php',
		'ERP7Sync_Middleware_API' => 'class-odoo-wc-middleware-api.php',
		// Queue jobs call ERP7Sync_Settings::import_single_order_from_odoo(), and
		// the settings class is loaded only for admin, cron and REST — so a job
		// run from WP-CLI had nothing to call.
		'ERP7Sync_Settings'       => 'class-odoo-wc-settings.php',
	);

	if ( ! isset( $erp7sync_lazy_files[ $class_name ] ) ) {
		return false;
	}

	$erp7sync_file = erp7sync_resolve_include_path( $erp7sync_lazy_files[ $class_name ] );
	if ( ! $erp7sync_file ) {
		return false;
	}

	require_once $erp7sync_file;

	return class_exists( $class_name );
}

/**
 * Instantiate JSON2 API backend (Pro may replace via filter).
 *
 * @return ERP7Sync_API_JSON2
 */
function erp7sync_make_api_json2() {
	$class = apply_filters( 'erp7sync_api_json2_class', 'ERP7Sync_API_JSON2' );
	if ( ! is_string( $class ) || ! class_exists( $class ) ) {
		$class = 'ERP7Sync_API_JSON2';
	}
	return new $class();
}


/**
 * Display admin notice when WooCommerce is missing
 */
function erp7sync_wc_missing_notice() {
	?>
	<div class="error">
		<p>
			<?php
			printf(
				/* translators: 1: Plugin name, 2: WooCommerce link opening, 3: WooCommerce link closing */
				esc_html__( '%1$s requires %2$sWooCommerce%3$s to be installed and active.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				'<strong>' . esc_html__( 'Odoo Connector', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</strong>',
				'<a href="' . esc_url( admin_url( 'plugin-install.php?tab=search&s=WooCommerce' ) ) . '">',
				'</a>'
			);
			?>
		</p>
	</div>
	<?php
}

/**
 * Get HPOS enabled status
 *
 * @return bool
 */
function erp7sync_is_hpos_enabled() {
	if ( class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class ) ) {
		return \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}
	return false;
}

/**
 * Get order meta data (HPOS compatible)
 *
 * @param int|WC_Order $order Order ID or object.
 * @param string       $key Meta key.
 * @param bool         $single Return single value.
 * @return mixed
 */
function erp7sync_get_order_meta( $order, $key, $single = true ) {
	if ( is_numeric( $order ) ) {
		$order = wc_get_order( $order );
	}

	if ( ! $order ) {
		return $single ? '' : array();
	}

	$new_key = function_exists( 'erp7sync_normalize_meta_key' ) ? erp7sync_normalize_meta_key( $key ) : $key;
	$value   = $order->get_meta( $new_key, $single );
	if ( ( $single && '' !== $value && false !== $value && null !== $value ) || ( ! $single && ! empty( $value ) ) ) {
		return $value;
	}
	$legacy = function_exists( 'erp7sync_legacy_meta_key' ) ? erp7sync_legacy_meta_key( $new_key ) : '';
	if ( $legacy ) {
		return $order->get_meta( $legacy, $single );
	}
	return $value;
}

/**
 * Update order meta data (HPOS compatible)
 *
 * @param int|WC_Order $order Order ID or object.
 * @param string       $key Meta key.
 * @param mixed        $value Meta value.
 * @return bool True on success, false on failure
 */
function erp7sync_update_order_meta( $order, $key, $value ) {
	if ( is_numeric( $order ) ) {
		$order = wc_get_order( $order );
	}

	if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
		return false;
	}

	$new_key = function_exists( 'erp7sync_normalize_meta_key' ) ? erp7sync_normalize_meta_key( $key ) : sanitize_key( $key );

	try {
		$order->update_meta_data( $new_key, $value );
		$order->save();
		return true;
	} catch ( Exception $e ) {
		if ( class_exists( 'ERP7Sync_Logger' ) ) {
			( new ERP7Sync_Logger() )->error( 'ERP7 Sync: Failed to update order meta - ' . $e->getMessage(), 'order_meta' );
		}
		return false;
	}
}

/**
 * Delete order meta data (HPOS compatible)
 *
 * @param int|WC_Order $order Order ID or object.
 * @param string       $key Meta key.
 * @return bool True on success, false on failure
 */
function erp7sync_delete_order_meta( $order, $key ) {
	if ( is_numeric( $order ) ) {
		$order = wc_get_order( $order );
	}

	if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
		return false;
	}

	try {
		$order->delete_meta_data( sanitize_key( $key ) );
		$order->save();
		return true;
	} catch ( Exception $e ) {
		if ( class_exists( 'ERP7Sync_Logger' ) ) {
			( new ERP7Sync_Logger() )->error( 'ERP7 Sync: Failed to delete order meta - ' . $e->getMessage(), 'order_meta' );
		}
		return false;
	}
}

/**
 * Get plugin settings from unified option key
 *
 * @return array
 */
function erp7sync_get_settings() {
	// Get unified settings first.
	$unified_settings = get_option( 'erp7sync_integration_settings', array() );

	// If unified settings exist, use them.
	if ( ! empty( $unified_settings ) ) {
		return array(
			'api_url' => erp7sync_resolve_connector_api_url( $unified_settings['api_url'] ?? '' ),
			'odoo_url' => $unified_settings['odoo_url'] ?? '',
			'odoo_database' => $unified_settings['database'] ?? '',
			'odoo_username' => $unified_settings['username'] ?? '',
			'odoo_password' => $unified_settings['password'] ?? '',
			'database' => $unified_settings['database'] ?? '',
			'username' => $unified_settings['username'] ?? '',
			'password' => $unified_settings['password'] ?? '',
			'version' => $unified_settings['version'] ?? '',
			'debug_mode' => $unified_settings['debug_mode'] ?? false,
			'company' => $unified_settings['company'] ?? '',
			'company_mode' => $unified_settings['company_mode'] ?? '',
			'invoice_journal' => $unified_settings['invoice_journal'] ?? '',
			'fiscal_position' => $unified_settings['fiscal_position'] ?? '',
			'sku_mapping' => $unified_settings['sku_mapping'] ?? 'default_code',
			'default_tax' => $unified_settings['default_tax'] ?? '',
			'shipping_tax' => $unified_settings['shipping_tax'] ?? '',
			'use_fiscal_positions' => $unified_settings['use_fiscal_positions'] ?? false,
			'auto_sync_products' => get_option( 'erp7sync_auto_sync_products', 'no' ),
			'auto_sync_orders' => get_option( 'erp7sync_auto_sync_orders', 'yes' ),
			'auto_sync_customers' => get_option( 'erp7sync_auto_sync_customers', 'yes' ),
			'sync_interval' => get_option( 'erp7sync_sync_interval', 'hourly' ),
		);
	}

	// Fallback to individual options for backward compatibility.
	return array(
		'api_url' => erp7sync_resolve_connector_api_url( get_option( 'erp7sync_api_url', '' ) ),
		'odoo_url' => get_option( 'erp7sync_odoo_url', '' ),
		'odoo_database' => get_option( 'erp7sync_database', '' ),
		'odoo_username' => get_option( 'erp7sync_username', '' ),
		'odoo_password' => get_option( 'erp7sync_password', '' ),
		'database' => get_option( 'erp7sync_database', '' ),
		'username' => get_option( 'erp7sync_username', '' ),
		'password' => get_option( 'erp7sync_password', '' ),
		'version' => get_option( 'erp7sync_version', '' ),
		'debug_mode' => get_option( 'erp7sync_debug_mode', false ),
		'company' => get_option( 'erp7sync_company', '' ),
		'company_mode' => get_option( 'erp7sync_company_mode', '' ),
		'invoice_journal' => get_option( 'erp7sync_invoice_journal', '' ),
		'fiscal_position' => get_option( 'erp7sync_fiscal_position', '' ),
		'sku_mapping' => get_option( 'erp7sync_sku_mapping', 'default_code' ),
		'default_tax' => get_option( 'erp7sync_default_tax', '' ),
		'shipping_tax' => get_option( 'erp7sync_shipping_tax', '' ),
		'use_fiscal_positions' => get_option( 'erp7sync_use_fiscal_positions', false ),
		'auto_sync_products' => get_option( 'erp7sync_auto_sync_products', 'yes' ),
		'auto_sync_orders' => get_option( 'erp7sync_auto_sync_orders', 'yes' ),
		'auto_sync_customers' => get_option( 'erp7sync_auto_sync_customers', 'yes' ),
		'sync_interval' => get_option( 'erp7sync_sync_interval', 'hourly' ),
	);
}

/**
 * Whether the inventory and price sync will run its price pass.
 *
 * The one place that answers it, because two places need the same answer:
 * the cron that schedules the price run, and the import that holds a new,
 * unpriced product as a draft for that run to publish. When they disagreed —
 * the import asked only about "Update prices" while the cron also needed the
 * inventory sync switch on — every product imported on such a store stayed a
 * draft for good.
 *
 * @param array|null $erp7sync_settings Settings being scheduled from; the saved ones when null.
 * @return bool
 */
function erp7sync_price_sync_will_run( $erp7sync_settings = null ) {
	if ( ! is_array( $erp7sync_settings ) || empty( $erp7sync_settings ) ) {
		$erp7sync_settings = get_option( 'erp7sync_integration_settings', array() );
	}
	$erp7sync_settings = is_array( $erp7sync_settings ) ? $erp7sync_settings : array();
	return ( $erp7sync_settings['inventory_sync_enabled'] ?? 'yes' ) === 'yes'
		&& 'yes' === erp7sync_get_setting( 'product_import_update_price', 'no' );
}

/**
 * Get a specific plugin setting from unified option key
 *
 * @param string $key Setting key.
 * @param mixed  $default Default value.
 * @return mixed Setting value or default
 */
function erp7sync_get_setting( $key, $default = '' ) {
	if ( empty( $key ) || ! is_string( $key ) ) {
		return $default;
	}

	// Get unified settings first.
	$unified_settings = get_option( 'erp7sync_integration_settings', array() );

	// Map key names for unified settings.
	$key_mapping = array(
		'api_url' => 'api_url',
		'odoo_url' => 'odoo_url',
		'odoo_database' => 'database',
		'odoo_username' => 'username',
		'odoo_password' => 'password',
		'database' => 'database',
		'username' => 'username',
		'password' => 'password',
		'version' => 'version',
		'debug_mode' => 'debug_mode',
		'log_level' => 'log_level',
		'company' => 'company',
		'invoice_journal' => 'invoice_journal',
		'fiscal_position' => 'fiscal_position',
		'sku_mapping' => 'sku_mapping',
		'default_tax' => 'default_tax',
		'shipping_tax' => 'shipping_tax',
		'use_fiscal_positions' => 'use_fiscal_positions',
	);

	// Check unified settings first.
	if ( ! empty( $unified_settings ) ) {
		$mapped_key = $key_mapping[ $key ] ?? $key;
		if ( isset( $unified_settings[ $mapped_key ] ) ) {
			if ( 'api_url' === $key ) {
				return erp7sync_resolve_connector_api_url( (string) $unified_settings[ $mapped_key ] );
			}
			return $unified_settings[ $mapped_key ];
		}
	}

	// Fallback to individual option for backward compatibility.
	$option_key = 'erp7sync_' . $key;
	$value = get_option( $option_key, null );

	if ( null !== $value ) {
		if ( 'api_url' === $key ) {
			return erp7sync_resolve_connector_api_url( (string) $value );
		}
		return $value;
	}

	// Final fallback to settings array.
	$settings = erp7sync_get_settings();
	if ( 'api_url' === $key ) {
		return erp7sync_get_connector_api_url();
	}
	return isset( $settings[ $key ] ) ? $settings[ $key ] : $default;
}

/**
 * An Odoo language code (fr_FR, es_419, sr@latin), or '' when the value is not one.
 *
 * @param mixed $value Candidate code.
 * @return string
 */
function erp7sync_odoo_lang_code( $value ) {
	$value = is_string( $value ) ? trim( $value ) : '';
	return 1 === preg_match( '/^[a-z]{2,3}(_[A-Z]{2}|_\d{3})?(@[a-z]+)?$/', $value ) ? $value : '';
}

/**
 * The language Odoo reads and writes names in for this store, or '' for Odoo's default.
 *
 * The connector applies it to every call: with a language set, Odoo compares
 * name searches and writes names in that language, so it is one choice for
 * everything, never per call.
 *
 * @return string
 */
function erp7sync_get_odoo_lang() {
	$settings = get_option( 'erp7sync_integration_settings', array() );
	return erp7sync_odoo_lang_code( is_array( $settings ) ? ( $settings['odoo_lang'] ?? '' ) : '' );
}

/**
 * A log message in the site's language.
 *
 * Wrap the literal text of every message the store reads (sprintf() it after,
 * never before). Translating before after_setup_theme makes WordPress 6.7+
 * report the plugin's translations as loaded too early, and some messages
 * are logged that early, so those keep their English. build/i18n.sh extracts
 * these texts for translators alongside __().
 *
 * @param string $text English message, with sprintf() placeholders.
 * @return string
 */
function erp7sync_log_text( $text ) {
	if ( ! did_action( 'after_setup_theme' ) && ! doing_action( 'after_setup_theme' ) ) {
		return $text;
	}
	// phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText -- literals are extracted by build/i18n.sh (xgettext --keyword=erp7sync_log_text).
	return translate( $text, 'erp7-solutions-sync-for-odoo-and-woocommerce' );
}

/**
 * Sanitize settings array
 *
 * @param array $input Raw input.
 * @return array Sanitized settings
 */
function erp7sync_sanitize_settings( $input ) {
	$sanitized = array();

	if ( isset( $input['api_url'] ) ) {
		$sanitized['api_url'] = esc_url_raw( $input['api_url'] );
	}

	if ( isset( $input['odoo_url'] ) ) {
		$sanitized['odoo_url'] = esc_url_raw( $input['odoo_url'] );
	}

	if ( isset( $input['database'] ) ) {
		$sanitized['database'] = sanitize_text_field( $input['database'] );
	}

	if ( isset( $input['username'] ) ) {
		$sanitized['username'] = sanitize_text_field( $input['username'] );
	}

	if ( isset( $input['password'] ) ) {
		$sanitized['password'] = sanitize_text_field( $input['password'] );
	}

	if ( isset( $input['debug_mode'] ) ) {
		$sanitized['debug_mode'] = (bool) $input['debug_mode'];
	}

	if ( isset( $input['auto_sync_products'] ) ) {
		$sanitized['auto_sync_products'] = sanitize_text_field( $input['auto_sync_products'] );
	}

	if ( isset( $input['auto_sync_orders'] ) ) {
		$sanitized['auto_sync_orders'] = sanitize_text_field( $input['auto_sync_orders'] );
	}

	if ( isset( $input['auto_sync_customers'] ) ) {
		$sanitized['auto_sync_customers'] = sanitize_text_field( $input['auto_sync_customers'] );
	}

	if ( isset( $input['sync_interval'] ) ) {
		$sanitized['sync_interval'] = sanitize_text_field( $input['sync_interval'] );
	}

	return $sanitized;
}

/**
 * Delete all plugin data (options, transients, scheduled hooks).
 *
 * @param array $args {
 *     Optional arguments to control cleanup.
 *
 *     @type bool $drop_tables Drop custom plugin tables.
 *     @type bool $clean_meta  Remove related post/user/order meta.
 * }
 * @return int Number of option rows deleted.
 */
function erp7sync_delete_plugin_data( $args = array() ) {
	// On multisite, plugin data lives in every subsite's tables; uninstall.php
	// runs once, so walk the network and purge each blog in turn.
	if ( is_multisite() && function_exists( 'get_sites' ) ) {
		$erp7sync_deleted = 0;
		$erp7sync_sites   = get_sites( array( 'fields' => 'ids', 'number' => 0 ) );
		foreach ( (array) $erp7sync_sites as $erp7sync_blog_id ) {
			switch_to_blog( (int) $erp7sync_blog_id );
			$erp7sync_deleted += (int) erp7sync_delete_plugin_data_for_site( $args );
			restore_current_blog();
		}
		return $erp7sync_deleted;
	}

	return erp7sync_delete_plugin_data_for_site( $args );
}

/**
 * Purge plugin data for the CURRENT site only.
 *
 * @param array $args { drop_tables: bool, clean_meta: bool }.
 * @return int Number of option rows deleted.
 */
function erp7sync_delete_plugin_data_for_site( $args = array() ) {
	global $wpdb;

	$args = wp_parse_args(
		$args,
		array(
			'drop_tables' => false,
			'clean_meta' => false,
		)
	);

	$deleted = 0;

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin data cleanup uses prefixed options and custom tables.

	// Delete option rows that use plugin prefixes.
	// '_erp7sync_' catches leading-underscore options (e.g. _erp7sync_is_multi_company);
	// 'wp_odoo_wc_' catches WP_Background_Process batch state for the export/import queues.
	$option_prefixes = array( 'erp7sync_', 'odoo_wc_', '_erp7sync_', 'wp_odoo_wc_' );
	foreach ( $option_prefixes as $prefix ) {
		$like = $wpdb->esc_like( $prefix ) . '%';
		$result = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
				$like
			)
		);

		if ( false !== $result ) {
			$deleted += (int) $result;
		}
	}

	// Explicitly remove unified settings so they are not recreated unexpectedly.
	$specific_options = array( 'erp7sync_integration_settings' );
	foreach ( $specific_options as $option_key ) {
		if ( delete_option( $option_key ) ) {
			$deleted++;
		}

		if ( is_multisite() ) {
			delete_site_option( $option_key );
		}
	}

	// Remove transients created by the plugin (regular and timeouts).
	$transient_prefixes = array(
		'_transient_erp7sync_',
		'_transient_timeout_erp7sync_',
		'_site_transient_erp7sync_',
		'_site_transient_timeout_erp7sync_',
		'_transient_erp7sync_wc_cache_',
		'_transient_timeout_erp7sync_wc_cache_',
		'_site_transient_erp7sync_wc_cache_',
		'_site_transient_timeout_erp7sync_wc_cache_',
		'_transient_odoo_wc_cache_',
		'_transient_timeout_odoo_wc_cache_',
		'_site_transient_odoo_wc_cache_',
		'_site_transient_timeout_odoo_wc_cache_',
		// Per-product Odoo error markers written during product sync.
		'_transient_odoo_err_',
		'_transient_timeout_odoo_err_',
		// WP_Background_Process locks for the export/import queues.
		'_site_transient_wp_odoo_wc_',
		'_site_transient_timeout_wp_odoo_wc_',
		'_transient_wp_odoo_wc_',
		'_transient_timeout_wp_odoo_wc_',
	);

	foreach ( $transient_prefixes as $prefix ) {
		$like = $wpdb->esc_like( $prefix ) . '%';

		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
				$like
			)
		);

		if ( is_multisite() ) {
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s",
					$like
				)
			);
		}
	}

	// Ensure single transients are flushed.
	$transient_keys = array(
		'erp7sync_clear_db_notice',
		'erp7sync_connection_status',
		'erp7sync_last_connection_check',
	);

	foreach ( $transient_keys as $transient_key ) {
		delete_transient( $transient_key );
		if ( is_multisite() ) {
			delete_site_transient( $transient_key );
		}
	}

	// uninstall.php only loads helpers/functions, so pull these in before use —
	// otherwise both branches below silently never run.
	foreach ( array( 'class-odoo-wc-cache-manager.php', 'class-odoo-wc-logger.php' ) as $erp7sync_cleanup_class ) {
		$erp7sync_cleanup_path = __DIR__ . '/' . $erp7sync_cleanup_class;
		if ( file_exists( $erp7sync_cleanup_path ) ) {
			require_once $erp7sync_cleanup_path;
		}
	}

	// Clear caches and logs if the classes are available.
	if ( class_exists( 'ERP7Sync_Cache_Manager' ) ) {
		ERP7Sync_Cache_Manager::clear_cache( null );
	}

	if ( class_exists( 'ERP7Sync_Logger' ) ) {
		$logger = new ERP7Sync_Logger();
		if ( method_exists( $logger, 'clear_logs' ) ) {
			$logger->clear_logs();
		}
	}

	// Remove scheduled events (including the merged Pro-era hooks).
	$cron_hooks = array(
		'erp7sync_sync_products',
		'erp7sync_sync_orders',
		'erp7sync_sync_customers',
		'erp7sync_connection_monitor',
		'erp7sync_daily_cache_refresh',
		'erp7sync_import_orders',
		'erp7sync_sync_stock',
		'erp7sync_sync_price',
		'erp7sync_process_queue',
		'erp7sync_process_api_queue_all',
		'erp7sync_cleanup_queue',
		'erp7sync_cleanup_logs',
		'erp7sync_cleanup_api_queue',
	);

	foreach ( $cron_hooks as $hook ) {
		wp_clear_scheduled_hook( $hook );
	}

	// Remove legacy debug log left in uploads by older versions.
	$erp7sync_upload_dir = wp_upload_dir();
	if ( empty( $erp7sync_upload_dir['error'] ) ) {
		$erp7sync_legacy_log = trailingslashit( $erp7sync_upload_dir['basedir'] ) . 'erp7-solutions-sync-for-odoo-and-woocommerce/odoo-status-change-test.log';
		if ( file_exists( $erp7sync_legacy_log ) ) {
			wp_delete_file( $erp7sync_legacy_log );
		}
	}

	// Drop custom tables if requested (used during uninstall).
	if ( ! empty( $args['drop_tables'] ) ) {
		$plugin_tables = array(
			erp7sync_db_table( 'odoo_logs' ),
			erp7sync_db_table( 'odoo_subscriptions' ),
			erp7sync_db_table( 'odoo_wc_jobs' ),
			erp7sync_db_table( 'odoo_wc_failed_jobs' ),
			erp7sync_db_table( 'odoo_wc_batches' ),
			$wpdb->prefix . 'odoo_api_queue',
		);

		foreach ( $plugin_tables as $plugin_table ) {
			$table_name = esc_sql( $plugin_table );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Escaped custom table drop on uninstall.
			$wpdb->query( "DROP TABLE IF EXISTS `{$table_name}`" );
		}
	}

	// Clean up any meta data left on posts/users/orders if requested.
	if ( ! empty( $args['clean_meta'] ) ) {
		$odoo_prefix     = $wpdb->esc_like( '_odoo_' ) . '%';
		$erp7sync_prefix = $wpdb->esc_like( '_erp7sync_' ) . '%';
		$exclude_key     = '_exclude_from_odoo';
		$contract_key    = 'erp7sync_contract_id';

		// Delete product/order/refund meta with plugin prefixes (plus exclude flag).
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s OR meta_key LIKE %s OR meta_key = %s",
				$odoo_prefix,
				$erp7sync_prefix,
				$exclude_key
			)
		);

		// Delete customer/admin meta with plugin prefixes (plus exclude flag and
		// contract id). The unprefixed-underscore family covers UI state like
		// erp7sync_upgrade_modal_snooze and erp7sync_pending_checkout_url_*.
		$erp7sync_bare_prefix = $wpdb->esc_like( 'erp7sync_' ) . '%';
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE %s OR meta_key LIKE %s OR meta_key LIKE %s OR meta_key = %s OR meta_key = %s",
				$odoo_prefix,
				$erp7sync_prefix,
				$erp7sync_bare_prefix,
				$exclude_key,
				$contract_key
			)
		);

		// Delete term meta written on product categories mapped to Odoo.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->termmeta} WHERE meta_key LIKE %s OR meta_key LIKE %s",
				$odoo_prefix,
				$erp7sync_prefix
			)
		);

		// Delete order meta from HPOS table when enabled (same plugin prefixes and exclude flag).
		if ( class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class ) &&
			\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$wpdb->prefix}wc_orders_meta WHERE meta_key LIKE %s OR meta_key LIKE %s OR meta_key = %s",
					$odoo_prefix,
					$erp7sync_prefix,
					$exclude_key
				)
			);
		}
	}

	// phpcs:enable

	return $deleted;
}

/**
 * Remove every link between a WooCommerce record and an Odoo record.
 *
 * This is the sync state only — the ids and markers that say "this product is
 * Odoo template 42". It deliberately does NOT touch settings, credentials, or
 * merchant preferences such as `_exclude_from_odoo`, which survive a
 * reconnection because they describe intent rather than a link.
 *
 * Why it exists: a store that repoints at a different Odoo database keeps ids
 * that resolve to nothing there. The exporter then misses, falls back to a SKU
 * search, and creates a duplicate — silently, once per product. On this store
 * that was 2,329 products still carrying ids from a previous database.
 *
 * @return array Counts per table, for logging.
 */
function erp7sync_purge_odoo_record_links() {
	global $wpdb;

	$odoo     = $wpdb->esc_like( '_odoo_' ) . '%';
	$erp7sync = $wpdb->esc_like( '_erp7sync_' ) . '%';
	$counts   = array();

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk cleanup of plugin-owned meta.
	$counts['postmeta'] = (int) $wpdb->query(
		$wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s OR meta_key LIKE %s", $odoo, $erp7sync )
	);
	$counts['usermeta'] = (int) $wpdb->query(
		$wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE %s OR meta_key LIKE %s", $odoo, $erp7sync )
	);
	$counts['termmeta'] = (int) $wpdb->query(
		$wpdb->prepare( "DELETE FROM {$wpdb->termmeta} WHERE meta_key LIKE %s OR meta_key LIKE %s", $odoo, $erp7sync )
	);

	$counts['order_meta'] = 0;
	if ( class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class ) &&
		\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
		$counts['order_meta'] = (int) $wpdb->query(
			$wpdb->prepare( "DELETE FROM {$wpdb->prefix}wc_orders_meta WHERE meta_key LIKE %s OR meta_key LIKE %s", $odoo, $erp7sync )
		);
	}
	// phpcs:enable

	// Skip-unchanged hashes are part of the link: without clearing them a
	// product could be skipped as "already exported" to a database that has
	// never seen it.
	delete_transient( 'erp7sync_synced_record_counts' );

	// These are raw DELETEs, so WordPress's meta caches still hold the values
	// just removed. Anything reading meta later in the same request — the very
	// sync that follows a reconnection — would otherwise act on ids that no
	// longer exist in the database.
	$erp7sync_can_flush_group = function_exists( 'wp_cache_flush_group' )
		&& function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' );

	if ( $erp7sync_can_flush_group ) {
		// 'orders' is WooCommerce's own group: an HPOS order is served from a
		// cached WC_Order object, so deleting its meta rows is invisible to
		// wc_get_order() until that group is dropped too.
		foreach ( array( 'post_meta', 'user_meta', 'term_meta', 'orders' ) as $erp7sync_group ) {
			wp_cache_flush_group( $erp7sync_group );
		}
	} else {
		// No group-level flush available (no persistent object cache, or an old
		// drop-in): clear everything rather than leave stale ids readable.
		wp_cache_flush();
	}

	// WooCommerce keys its order caches by a prefix it can rotate; bumping it
	// retires every cached order object regardless of the object cache in use.
	if ( class_exists( 'WC_Cache_Helper' ) && method_exists( 'WC_Cache_Helper', 'invalidate_cache_group' ) ) {
		WC_Cache_Helper::invalidate_cache_group( 'orders' );
	}

	return $counts;
}

/**
 * Create queue database tables
 */
function erp7sync_create_queue_tables() {
	global $wpdb;

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin activation creates custom queue tables via dbDelta.

	$charset_collate = $wpdb->get_charset_collate();
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';

	// Jobs table
	$jobs_table = esc_sql( erp7sync_db_table( 'odoo_wc_jobs' ) );
	$jobs_sql = "CREATE TABLE IF NOT EXISTS `{$jobs_table}` (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		job_class varchar(255) NOT NULL,
		payload longtext NOT NULL,
		queue varchar(255) NOT NULL DEFAULT 'default',
		attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
		reserved_at datetime NULL,
		available_at datetime NOT NULL,
		created_at datetime NOT NULL,
		PRIMARY KEY (id),
		KEY queue (queue),
		KEY reserved_at (reserved_at),
		KEY available_at (available_at)
	) {$charset_collate};";

	dbDelta( $jobs_sql );

	// Failed jobs table
	$failed_table = esc_sql( erp7sync_db_table( 'odoo_wc_failed_jobs' ) );
	$failed_sql = "CREATE TABLE IF NOT EXISTS `{$failed_table}` (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		job_class varchar(255) NOT NULL,
		payload longtext NOT NULL,
		queue varchar(255) NOT NULL,
		exception longtext NOT NULL,
		failed_at datetime NOT NULL,
		PRIMARY KEY (id),
		KEY failed_at (failed_at)
	) {$charset_collate};";

	dbDelta( $failed_sql );

	// Batches table
	$batches_table = esc_sql( erp7sync_db_table( 'odoo_wc_batches' ) );
	$batches_sql = "CREATE TABLE IF NOT EXISTS `{$batches_table}` (
		id varchar(36) NOT NULL,
		total_jobs int(11) NOT NULL DEFAULT 0,
		pending_jobs int(11) NOT NULL DEFAULT 0,
		failed_jobs int(11) NOT NULL DEFAULT 0,
		completed_jobs int(11) NOT NULL DEFAULT 0,
		cancelled tinyint(1) NOT NULL DEFAULT 0,
		created_at datetime NOT NULL,
		PRIMARY KEY (id),
		KEY created_at (created_at)
	) {$charset_collate};";

		dbDelta( $batches_sql );

	// API request queue (order export, etc.) — processed in background
	$api_queue_table = $wpdb->prefix . 'odoo_api_queue';
	$api_queue_sql   = "CREATE TABLE IF NOT EXISTS {$api_queue_table} (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		type varchar(64) NOT NULL,
		payload longtext NOT NULL,
		status varchar(24) NOT NULL DEFAULT 'pending',
		attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
		max_attempts tinyint(3) unsigned NOT NULL DEFAULT 3,
		created_at datetime NOT NULL,
		available_at datetime NOT NULL,
		reserved_at datetime NULL,
		processed_at datetime NULL,
		error_message text NULL,
		middleware_job_id varchar(64) NULL,
		PRIMARY KEY (id),
		KEY type_status (type, status),
		KEY available_at (available_at),
		KEY status (status),
		KEY middleware_job_id (middleware_job_id)
	) {$charset_collate};";
	dbDelta( $api_queue_sql );

	// NOTE: no composite (type, status, id) index is added here. InnoDB appends
	// the primary key to every secondary index, so KEY type_status (type,
	// status) is already physically (type, status, id) — EXPLAIN on a 5k-row
	// table confirms reserve_next() sorts by id with no filesort using it. An
	// explicit index would duplicate that and only cost write throughput.
	erp7sync_repair_queue_timestamps();

	// phpcs:enable
}

/**
 * One-shot repair for rows written before the queue timestamp fix.
 *
 * Until that fix, available_at / reserved_at cutoffs were written as UTC while
 * every read compares against the site-local clock. The damage differs by sign
 * of the offset, so the repair does too. Runs once, gated by its own option.
 */
function erp7sync_repair_queue_timestamps() {
	if ( get_option( 'erp7sync_api_queue_tz_fix_v1' ) ) {
		return;
	}

	// Runs during activation, before erp7sync_load_files() has loaded the classes.
	if ( ! class_exists( 'ERP7Sync_Api_Queue' ) ) {
		require_once ERP7SYNC_PLUGIN_DIR . 'includes/class-odoo-wc-api-queue.php';
	}
	if ( ! class_exists( 'ERP7Sync_Logger' ) && file_exists( ERP7SYNC_PLUGIN_DIR . 'includes/class-odoo-wc-logger.php' ) ) {
		require_once ERP7SYNC_PLUGIN_DIR . 'includes/class-odoo-wc-logger.php';
	}

	global $wpdb;
	$table = $wpdb->prefix . 'odoo_api_queue';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
		return;
	}

	$offset_hours = (float) get_option( 'gmt_offset', 0 );
	$now          = current_time( 'mysql' );

	if ( $offset_hours < 0 ) {
		// available_at was written ahead of the local clock by |offset|, so these
		// rows are invisible to reserve_next(). Pull forward only rows inside
		// that window — anything deferred further is a genuine future schedule.
		$window_end = gmdate( 'Y-m-d H:i:s', strtotime( $now ) + (int) ( abs( $offset_hours ) * HOUR_IN_SECONDS ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$moved = (int) $wpdb->query( $wpdb->prepare(
			"UPDATE {$table} SET available_at = %s
			WHERE status = %s AND available_at > %s AND available_at <= %s",
			$now,
			ERP7Sync_Api_Queue::STATUS_PENDING,
			$now,
			$window_end
		) );
		if ( $moved > 0 && class_exists( 'ERP7Sync_Logger' ) ) {
			$logger = new ERP7Sync_Logger();
			$logger->info( sprintf( erp7sync_log_text( 'Queue timestamp repair: released %d row(s) stranded by the UTC offset.' ), $moved ), 'queue' );
		}
	} elseif ( $offset_hours > 0 && class_exists( 'ERP7Sync_Api_Queue' ) ) {
		// The stale-processing sweep never matched on these sites, so rows can be
		// parked in "processing" indefinitely. Recover them once.
		$queue    = new ERP7Sync_Api_Queue();
		$requeued = (int) $queue->requeue_stale_processing( 15 );
		if ( $requeued > 0 && class_exists( 'ERP7Sync_Logger' ) ) {
			$logger = new ERP7Sync_Logger();
			$logger->info( sprintf( erp7sync_log_text( 'Queue timestamp repair: recovered %d row(s) stuck in processing.' ), $requeued ), 'queue' );
		}
	}

	update_option( 'erp7sync_api_queue_tz_fix_v1', 1, false );
}

function erp7sync_apply_order_import_data( $odoo_order_id, array $data ) {
	$logger = new ERP7Sync_Logger();

	// order_for_wc format: use dedicated order import class (no Settings needed).
	$is_order_for_wc = isset( $data['line_items'] ) && is_array( $data['line_items'] ) && isset( $data['billing'] ) && is_array( $data['billing'] );
	if ( $is_order_for_wc && class_exists( 'ERP7Sync_Order_Import' ) ) {
		$order_import = new ERP7Sync_Order_Import();
		$result       = $order_import->create_order_from_order_for_wc( $odoo_order_id, $data, $logger );
		// Pass the importer's array through (it carries wc_order_id) instead of
		// flattening to true — the caller logs the WooCommerce order number, and
		// re-querying for it right after the write returns nothing. The only
		// caller checks is_wp_error(), so a truthy array is equivalent.
		return $result;
	}

	// Raw Odoo format: use Settings (requires admin/cron includes).
	$includes_dir = dirname( __FILE__ );
	if ( ! class_exists( 'ERP7Sync_Settings' ) ) {
		if ( file_exists( $includes_dir . '/class-odoo-wc-dashboard.php' ) ) {
			require_once $includes_dir . '/class-odoo-wc-dashboard.php';
		}
		if ( file_exists( $includes_dir . '/class-odoo-wc-settings.php' ) ) {
			require_once $includes_dir . '/class-odoo-wc-settings.php';
		}
	}
	if ( ! class_exists( 'ERP7Sync_Settings' ) ) {
		return new WP_Error( 'settings_missing', __( 'Settings class not available', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
	}
	if ( ! class_exists( 'ERP7Sync_API_JSON2' ) ) {
		return new WP_Error( 'api_missing', __( 'API class not available', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
	}
	$settings = new ERP7Sync_Settings();
	$api      = erp7sync_make_api_json2();
	$result   = $settings->import_single_order_data( $odoo_order_id, $data, $api, $logger );
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	return true;
}

/**
 * Apply one connector answer covering several order imports.
 *
 * The bulk order read returns every order of a group in one callback. Each row
 * takes its own order and goes on to the background apply exactly as a
 * single-order answer would. An order the connector could not read, or did not
 * return, fails with its reason instead of waiting for a timeout; a group that
 * failed on something transient goes back to the queue for another try.
 *
 * @param array              $rows      Queue rows under the job id.
 * @param bool               $success   Whether the connector's job succeeded.
 * @param string             $message   Its message.
 * @param array              $body_data The callback's data: orders, errors.
 * @param string             $job_id    Middleware job id.
 * @param ERP7Sync_Api_Queue $api_queue Queue.
 * @param ERP7Sync_Logger    $logger    Logger.
 * @return array{deferred:int,finished:int}
 */
function erp7sync_apply_order_export_bulk_callback( array $rows, $success, $message, array $body_data, $job_id, $api_queue, $logger ) {
	$synced = array();
	foreach ( ( isset( $body_data['synced'] ) && is_array( $body_data['synced'] ) ) ? $body_data['synced'] : array() as $erp7sync_entry ) {
		if ( is_array( $erp7sync_entry ) && ! empty( $erp7sync_entry['woo_order_id'] ) ) {
			$synced[ absint( $erp7sync_entry['woo_order_id'] ) ] = $erp7sync_entry;
		}
	}
	$errors = array();
	foreach ( ( isset( $body_data['errors'] ) && is_array( $body_data['errors'] ) ) ? $body_data['errors'] : array() as $erp7sync_error ) {
		if ( is_array( $erp7sync_error ) && ! empty( $erp7sync_error['woo_order_id'] ) ) {
			$errors[ absint( $erp7sync_error['woo_order_id'] ) ] = isset( $erp7sync_error['message'] ) ? sanitize_text_field( (string) $erp7sync_error['message'] ) : '';
		}
	}
	$transient = ! $success && function_exists( 'erp7sync_is_transient_sync_failure' ) && erp7sync_is_transient_sync_failure( (string) $message );

	$done     = 0;
	$finished = 0;
	foreach ( $rows as $row ) {
		if ( empty( $row['type'] ) || ERP7Sync_Api_Queue::TYPE_ORDER_EXPORT !== $row['type'] ) {
			continue;
		}
		$order_id = isset( $row['payload']['order_id'] ) ? absint( $row['payload']['order_id'] ) : 0;
		if ( ! $order_id ) {
			$api_queue->mark_failed( $row['id'], __( 'Invalid order_id in payload', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			++$finished;
			continue;
		}

		if ( isset( $synced[ $order_id ] ) ) {
			$api_queue->mark_completed( $row['id'] );
			++$done;
			++$finished;
			$erp7sync_order = wc_get_order( $order_id );
			if ( $erp7sync_order && is_a( $erp7sync_order, 'WC_Order' ) ) {
				$erp7sync_order->update_meta_data( '_erp7sync_synced', 'yes' );
				$erp7sync_order->update_meta_data( '_erp7sync_synced_date', current_time( 'mysql' ) );
				if ( ! empty( $synced[ $order_id ]['odoo_order_id'] ) ) {
					$erp7sync_order->update_meta_data( '_erp7sync_order_id', sanitize_text_field( (string) $synced[ $order_id ]['odoo_order_id'] ) );
				}
				// S00015, which is what people look for (QA BUG-21).
				if ( ! empty( $synced[ $order_id ]['odoo_order_name'] ) ) {
					$erp7sync_order->update_meta_data( '_erp7sync_order_name', sanitize_text_field( (string) $synced[ $order_id ]['odoo_order_name'] ) );
				}
				$erp7sync_order->delete_meta_data( '_erp7sync_sync_error' );
				$erp7sync_order->delete_meta_data( '_erp7sync_sync_error_date' );
				$erp7sync_order->save();
				// The connector creates the sale order and nothing else; invoicing
				// is this side's job, on every path an export can finish by.
				erp7sync_invoice_exported_order( $erp7sync_order );
				$erp7sync_customer = $erp7sync_order->get_customer_id();
				if ( $erp7sync_customer && ! empty( $synced[ $order_id ]['odoo_customer_id'] ) ) {
					erp7sync_update_user_meta( $erp7sync_customer, '_erp7sync_customer_id', absint( $synced[ $order_id ]['odoo_customer_id'] ) );
					erp7sync_update_user_meta( $erp7sync_customer, '_erp7sync_synced', 'yes' );
					erp7sync_update_user_meta( $erp7sync_customer, '_erp7sync_synced_date', current_time( 'mysql' ) );
				}
			}
			erp7sync_log_item(
				'order-export',
				/* translators: %d: WooCommerce order number */
				sprintf( __( 'Order export SUCCESS: #%d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $order_id ),
				'success'
			);
			continue;
		}

		if ( ! $success && $transient ) {
			$api_queue->release_for_retry( (int) $row['id'], (int) pow( 2, (int) ( isset( $row['attempts'] ) ? $row['attempts'] : 0 ) + 1 ), (string) $message );
			continue;
		}

		$reason = ( isset( $errors[ $order_id ] ) && '' !== $errors[ $order_id ] )
			? $errors[ $order_id ]
			: ( $message ? $message : __( 'The connector returned no result for this order', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		// Odoo throttles a busy batch — "Too Many Requests" against one order says
		// nothing about that order. Retried, not failed: 37 orders of one run were
		// written off for it.
		if ( function_exists( 'erp7sync_is_transient_sync_failure' ) && erp7sync_is_transient_sync_failure( $reason )
			&& $api_queue->release_for_retry( (int) $row['id'], function_exists( 'erp7sync_transient_retry_delay' ) ? erp7sync_transient_retry_delay( $reason ) : 60, $reason, false ) ) {
			continue;
		}
		$api_queue->mark_failed( $row['id'], $reason );
		++$finished;
		erp7sync_log_item(
			'order-export',
			/* translators: 1: WooCommerce order number, 2: failure reason */
			sprintf( __( 'Order export FAILED: #%1$d — %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $order_id, $reason ),
			'failed'
		);
		$logger->error( sprintf( erp7sync_log_text( 'Order #%1$d could not be saved in Odoo — %2$s' ), $order_id, $reason ), 'order-export' );
		$logger->debug( sprintf( 'Order #%1$d failed: connector job %2$s', $order_id, $job_id ), 'order-export' );
	}

	if ( $done > 0 ) {
		update_option( 'erp7sync_order_export_successful', (int) get_option( 'erp7sync_order_export_successful', 0 ) + $done );
		update_option( 'erp7sync_order_export_last_sync', current_time( 'mysql' ) );
		if ( function_exists( 'erp7sync_increment_order_sync_count' ) && ! erp7sync_has_active_subscription() ) {
			for ( $i = 0; $i < $done; $i++ ) {
				erp7sync_increment_order_sync_count();
			}
		}
		if ( function_exists( 'erp7sync_flush_usage_cache' ) ) {
			erp7sync_flush_usage_cache();
		}
	}
	$remaining = (int) get_option( 'erp7sync_order_export_remaining', 0 );
	if ( $remaining > 0 && $finished > 0 ) {
		update_option( 'erp7sync_order_export_remaining', max( 0, $remaining - $finished ) );
		$remaining = max( 0, $remaining - $finished );
	}
	$logger->info( sprintf( erp7sync_log_text( 'Odoo answered: %1$d orders saved, %2$d finished.' ), $done, $finished ), 'order-export' );
	$logger->debug( sprintf( 'Order export batch answer: connector job %s', $job_id ), 'order-export' );

	$pending  = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_ORDER_EXPORT, ERP7Sync_Api_Queue::STATUS_PENDING );
	$awaiting = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_ORDER_EXPORT, ERP7Sync_Api_Queue::STATUS_AWAITING_WEBHOOK );
	if ( 0 === $remaining && 0 === $pending && 0 === $awaiting ) {
		erp7sync_set_order_export_running( false );
		update_option( 'erp7sync_order_export_completed_at', current_time( 'mysql' ) );
	}

	return array(
		'exported' => $done,
		'finished' => $finished,
	);
}

function erp7sync_apply_order_import_bulk_callback( array $rows, $success, $message, array $body_data, $job_id, $api_queue, $logger ) {
	$orders = array();
	foreach ( ( isset( $body_data['orders'] ) && is_array( $body_data['orders'] ) ) ? $body_data['orders'] : array() as $erp7sync_order ) {
		if ( is_array( $erp7sync_order ) && ! empty( $erp7sync_order['id'] ) ) {
			$orders[ absint( $erp7sync_order['id'] ) ] = $erp7sync_order;
		}
	}
	$errors = array();
	foreach ( ( isset( $body_data['errors'] ) && is_array( $body_data['errors'] ) ) ? $body_data['errors'] : array() as $erp7sync_error ) {
		if ( is_array( $erp7sync_error ) && ! empty( $erp7sync_error['odoo_order_id'] ) ) {
			$errors[ absint( $erp7sync_error['odoo_order_id'] ) ] = isset( $erp7sync_error['message'] ) ? sanitize_text_field( (string) $erp7sync_error['message'] ) : '';
		}
	}
	$transient = ! $success && function_exists( 'erp7sync_is_transient_sync_failure' ) && erp7sync_is_transient_sync_failure( (string) $message );

	$deferred = 0;
	$finished = 0;
	foreach ( $rows as $row ) {
		if ( empty( $row['type'] ) || ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT !== $row['type'] ) {
			continue;
		}
		$odoo_order_id = isset( $row['payload']['odoo_order_id'] ) ? absint( $row['payload']['odoo_order_id'] ) : 0;
		if ( ! $odoo_order_id ) {
			$api_queue->mark_failed( $row['id'], __( 'Invalid odoo_order_id in payload', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			++$finished;
			continue;
		}

		if ( ! $success ) {
			if ( $transient ) {
				$api_queue->release_for_retry( (int) $row['id'], (int) pow( 2, (int) ( isset( $row['attempts'] ) ? $row['attempts'] : 0 ) + 1 ), (string) $message );
			} else {
				$api_queue->mark_failed( $row['id'], $message ? $message : __( 'Middleware reported failure', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
				++$finished;
			}
			continue;
		}

		if ( isset( $orders[ $odoo_order_id ] ) ) {
			$payload = erp7sync_order_import_payload_from_webhook( array( 'order_for_wc' => $orders[ $odoo_order_id ] ), array(), $odoo_order_id );
			if ( ! is_wp_error( $payload ) && $api_queue->mark_webhook_received( $row['id'], $payload, 'order_data' ) ) {
				++$deferred;
				continue;
			}
			$reason = is_wp_error( $payload ) ? $payload->get_error_message() : __( 'Failed to queue order import for background apply', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		} else {
			$reason = ( isset( $errors[ $odoo_order_id ] ) && '' !== $errors[ $odoo_order_id ] )
				? $errors[ $odoo_order_id ]
				: __( 'The connector returned no data for this order', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		}
		// A rate limit against one order of a group is temporary; retry it.
		if ( function_exists( 'erp7sync_is_transient_sync_failure' ) && erp7sync_is_transient_sync_failure( $reason )
			&& $api_queue->release_for_retry( (int) $row['id'], function_exists( 'erp7sync_transient_retry_delay' ) ? erp7sync_transient_retry_delay( $reason ) : 60, $reason, false ) ) {
			continue;
		}
		$api_queue->mark_failed( $row['id'], $reason );
		$logger->error( sprintf( erp7sync_log_text( 'Odoo sale order %1$d could not be imported — %2$s' ), $odoo_order_id, $reason ), 'order-import' );
		$logger->debug( sprintf( 'Odoo sale order %1$d failed: connector job %2$s', $odoo_order_id, $job_id ), 'order-import' );
		++$finished;
	}

	for ( $i = 0; $i < $finished; $i++ ) {
		$remaining = (int) get_option( 'erp7sync_order_import_remaining', 0 );
		if ( $remaining > 0 ) {
			update_option( 'erp7sync_order_import_remaining', $remaining - 1 );
		}
	}
	$logger->info( sprintf( erp7sync_log_text( 'Odoo answered: %1$d orders ready to import, %2$d finished.' ), $deferred, $finished ), 'order-import' );
	$logger->debug( sprintf( 'Order import batch answer: connector job %s', $job_id ), 'order-import' );

	if ( $deferred > 0 && ! wp_next_scheduled( 'erp7sync_process_api_queue_all' ) ) {
		wp_schedule_single_event( time() + 1, 'erp7sync_process_api_queue_all' );
	}
	// Each imported order consumed one order credit server-side.
	if ( function_exists( 'erp7sync_flush_usage_cache' ) ) {
		erp7sync_flush_usage_cache();
	}

	$pending   = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT, ERP7Sync_Api_Queue::STATUS_PENDING );
	$awaiting  = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT, ERP7Sync_Api_Queue::STATUS_AWAITING_WEBHOOK );
	$received  = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT, ERP7Sync_Api_Queue::STATUS_WEBHOOK_RECEIVED );
	$remaining = (int) get_option( 'erp7sync_order_import_remaining', 0 );
	if ( 0 === $remaining && 0 === $pending && 0 === $awaiting && 0 === $received ) {
		update_option( 'erp7sync_order_import_running', false );
		update_option( 'erp7sync_order_import_completed_at', current_time( 'mysql' ) );
	}

	return array(
		'deferred' => $deferred,
		'finished' => $finished,
	);
}

function erp7sync_normalize_middleware_webhook_result( $body ) {
	// Middleware responses typically include top-level `success`.
	// For queued callmethod jobs, nested returnValue often omits a `success` field,
	// so we must start from the top-level value.
	$success = ! empty( $body['success'] );
	$data    = array();
	$message = isset( $body['message'] ) ? sanitize_text_field( (string) $body['message'] ) : '';

	$candidates = array();
	if ( isset( $body['returnValue'] ) && is_array( $body['returnValue'] ) ) {
		$candidates[] = $body['returnValue'];
	}
	if ( isset( $body['data']['returnValue'] ) && is_array( $body['data']['returnValue'] ) ) {
		$candidates[] = $body['data']['returnValue'];
	}

	foreach ( $candidates as $rv ) {
		if ( array_key_exists( 'success', $rv ) ) {
			$success = ! empty( $rv['success'] );
		}
		if ( isset( $rv['data'] ) && is_array( $rv['data'] ) ) {
			$data = array_merge( $data, $rv['data'] );
		}
		// Queued callmethod jobs may return raw record(s) without `{ data: ... }`.
		// If we didn't collect anything yet, treat the returnValue as the data payload.
		if ( empty( $data ) ) {
			if ( is_array( $rv ) ) {
				// List => take first element if it looks like a record.
				if ( array_values( $rv ) === $rv && ! empty( $rv ) && isset( $rv[0] ) && is_array( $rv[0] ) ) {
					$data = $rv[0];
				} elseif ( array_values( $rv ) !== $rv && ! empty( $rv ) ) {
					$data = $rv;
				}
			}
		}
		if ( ! empty( $rv['odoo_order_id'] ) && empty( $data['odoo_order_id'] ) ) {
			$data['odoo_order_id'] = $rv['odoo_order_id'];
		}
		if ( ! empty( $rv['odoo_customer_id'] ) && empty( $data['odoo_customer_id'] ) ) {
			$data['odoo_customer_id'] = $rv['odoo_customer_id'];
		}
		if ( isset( $rv['message'] ) && (string) $rv['message'] !== '' ) {
			$message = sanitize_text_field( (string) $rv['message'] );
		}
	}

	if ( empty( $candidates ) ) {
		// Flat payloads: { success, data: {...} }
		if ( isset( $body['data'] ) && is_array( $body['data'] ) ) {
			$data = $body['data'];
		}
	}

	// Job-wrapper payloads may have: { data: { jobName, jobData, returnValue } }
	// Ensure we still extract returnValue when candidates did not match.
	if ( empty( $data ) && isset( $body['data']['returnValue'] ) ) {
		$rv = $body['data']['returnValue'];
		if ( is_array( $rv ) ) {
			if ( array_values( $rv ) === $rv && ! empty( $rv ) && isset( $rv[0] ) && is_array( $rv[0] ) ) {
				$data = $rv[0];
			} else {
				$data = $rv;
			}
		}
	}

	// Fallbacks from nested sale.order payload (connector often returns full "order" record).
	if ( ! empty( $data['order'] ) && is_array( $data['order'] ) ) {
		$order_rec = $data['order'];
		if ( empty( $data['odoo_order_id'] ) && ! empty( $order_rec['id'] ) ) {
			$data['odoo_order_id'] = $order_rec['id'];
		}
		if ( empty( $data['odoo_customer_id'] ) && ! empty( $order_rec['partner_id'] ) && is_array( $order_rec['partner_id'] ) && isset( $order_rec['partner_id'][0] ) ) {
			$data['odoo_customer_id'] = absint( $order_rec['partner_id'][0] );
		}
	}

	// Job-wrapper payloads may nest `order_for_wc` (billing, shipping, line_items) alongside
	// `returnValue` (raw sale.order). Normalizing returnValue alone would drop WC-ready fields.
	if ( isset( $body['data']['order_for_wc'] ) && is_array( $body['data']['order_for_wc'] ) ) {
		$data = array_merge( $data, $body['data']['order_for_wc'] );
	}
	if ( isset( $body['data']['odoo_order_id'] ) && empty( $data['odoo_order_id'] ) ) {
		$data['odoo_order_id'] = $body['data']['odoo_order_id'];
	}

	// Product export: variant_mappings may sit only on body.data (not inside returnValue.data).
	if ( isset( $body['data']['variant_mappings'] ) && is_array( $body['data']['variant_mappings'] ) && empty( $data['variant_mappings'] ) ) {
		$data['variant_mappings'] = $body['data']['variant_mappings'];
	}

	return array(
		'success' => (bool) $success,
		'data'    => $data,
		'message' => $message,
	);
}

/**
 * Extract order payload for WC import from webhook only (no import_order() re-fetch).
 *
 * Supported shapes:
 * - order_for_wc: billing + line_items
 * - data.order: nested formatted / Odoo order dict
 * - Root-level import_order-style: order_line, partner, id, …
 * - Single-element list from sale.order read: [ { ... } ]
 * - Raw JSON-RPC: body.result
 *
 * @param array $normalized_data From erp7sync_normalize_middleware_webhook_result()['data'].
 * @param array $raw_body        Full decoded webhook body for fallbacks.
 * @param int   $odoo_order_id   Odoo sale.order ID (for error messages).
 * @return array|WP_Error
 */
function erp7sync_order_import_payload_from_webhook( $normalized_data, $raw_body, $odoo_order_id ) {
	$data     = is_array( $normalized_data ) ? $normalized_data : array();
	$raw_body = is_array( $raw_body ) ? $raw_body : array();

	// Nested middleware shape: data.order_for_wc { billing, line_items, customer, ... }.
	if ( ! empty( $raw_body['data']['order_for_wc'] ) && is_array( $raw_body['data']['order_for_wc'] ) ) {
		$of = $raw_body['data']['order_for_wc'];
		if ( ! empty( $of['line_items'] ) && is_array( $of['line_items'] ) && ! empty( $of['billing'] ) && is_array( $of['billing'] ) ) {
			return $of;
		}
	}
	if ( ! empty( $data['order_for_wc'] ) && is_array( $data['order_for_wc'] ) ) {
		$of = $data['order_for_wc'];
		if ( ! empty( $of['line_items'] ) && is_array( $of['line_items'] ) && ! empty( $of['billing'] ) && is_array( $of['billing'] ) ) {
			return $of;
		}
	}

	// order_for_wc: billing + line_items (after normalize merge, fields are at root).
	if ( ! empty( $data['line_items'] ) && is_array( $data['line_items'] ) && ! empty( $data['billing'] ) && is_array( $data['billing'] ) ) {
		return $data;
	}

	// data.order nested (middleware wraps full order).
	if ( ! empty( $data['order'] ) && is_array( $data['order'] ) ) {
		return $data['order'];
	}

	// import_order()-style formatted record at root.
	if ( isset( $data['order_line'] ) || isset( $data['partner'] ) ) {
		return $data;
	}
	if ( isset( $data['id'] ) && ( isset( $data['name'] ) || isset( $data['date_order'] ) || isset( $data['order_line'] ) ) ) {
		return $data;
	}

	// sale.order read list: [ { id, ... } ].
	if ( isset( $data[0] ) && is_array( $data[0] ) && isset( $data[0]['id'] ) && ! isset( $data['id'] ) ) {
		return $data[0];
	}

	// JSON-RPC style on raw body: result = [ record ] or record.
	if ( ! empty( $raw_body['result'] ) && is_array( $raw_body['result'] ) ) {
		$r = $raw_body['result'];
		if ( isset( $r[0] ) && is_array( $r[0] ) && isset( $r[0]['id'] ) ) {
			return $r[0];
		}
		if ( isset( $r['id'] ) || isset( $r['order_line'] ) ) {
			return $r;
		}
	}

	// returnValue.data.order or full data.
	if ( ! empty( $raw_body['returnValue']['data'] ) && is_array( $raw_body['returnValue']['data'] ) ) {
		$d = $raw_body['returnValue']['data'];
		if ( ! empty( $d['order'] ) && is_array( $d['order'] ) ) {
			return $d['order'];
		}
		if ( isset( $d['order_line'] ) || isset( $d['partner'] ) || isset( $d['line_items'] ) ) {
			return $d;
		}
	}

	return new WP_Error(
		'webhook_missing_order_payload',
		sprintf(
			/* translators: %d: Odoo sale.order id */
			__( 'Webhook has no usable order data for Odoo order %d. Send order_for_wc (billing + line_items), or data.order / formatted order with order_line and partner.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			$odoo_order_id
		)
	);
}

/**
 * Default webhook handler for catalog/customer API queue rows.
 *
 * @param array              $row       Queue row.
 * @param bool               $success   Whether middleware reported success.
 * @param array              $data      Normalized result data.
 * @param string             $message   Error message when failed.
 * @param string             $job_id    Middleware job id.
 * @param ERP7Sync_Api_Queue $api_queue Queue instance.
 * @param ERP7Sync_Logger    $logger    Logger.
 * @return WP_REST_Response|null
 */
function erp7sync_handle_catalog_webhook_row_default( $row, $success, $data, $message, $job_id, $api_queue, $logger ) {
	$type = isset( $row['type'] ) ? (string) $row['type'] : '';
	if ( $success ) {
		$api_queue->mark_completed( $row['id'] );
		$logger->info( sprintf( erp7sync_log_text( 'An answer arrived for "%s", which this site does not handle.' ), $type ), 'queue' );
		$logger->debug( sprintf( 'Unhandled answer for %1$s: connector job %2$s', $type, $job_id ), 'queue' );
	} else {
		$api_queue->mark_failed( $row['id'], $message ? $message : __( 'Middleware reported failure', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		$logger->error( sprintf( erp7sync_log_text( 'An answer arrived for "%1$s", which this site does not handle — %2$s' ), $type, $message ), 'queue' );
		$logger->debug( sprintf( 'Unhandled answer for %1$s: connector job %2$s', $type, $job_id ), 'queue' );
	}
	return null;
}

/**
 * Index a product-export callback so each queue row can find its own result.
 *
 * A batched callback reports on every product in the request via `synced[]` and
 * `errors[]`, both keyed by `woo_id`. Position is useless for matching: results
 * are split across two arrays, so the Nth row is not the Nth entry.
 *
 * The connector derives woo_id as `woo_id || id || sku`, so an entry may be keyed
 * by SKU when the payload carried no id. Keys are stringified for that reason.
 *
 * @param array $data Normalized webhook data.
 * @param array $body Raw decoded webhook body.
 * @return array{ok: array<string,array>, err: array<string,string>, shaped: bool}
 *               shaped is false for legacy single-item callbacks that carry no
 *               synced/errors arrays, which must keep working unchanged.
 */
function erp7sync_index_product_export_callback( $data, $body ) {
	$data = is_array( $data ) ? $data : array();
	$body = is_array( $body ) ? $body : array();

	$synced = array();
	$errors = array();
	if ( isset( $data['synced'] ) && is_array( $data['synced'] ) ) {
		$synced = $data['synced'];
	} elseif ( isset( $body['data']['synced'] ) && is_array( $body['data']['synced'] ) ) {
		$synced = $body['data']['synced'];
	}
	if ( isset( $data['errors'] ) && is_array( $data['errors'] ) ) {
		$errors = $data['errors'];
	} elseif ( isset( $body['data']['errors'] ) && is_array( $body['data']['errors'] ) ) {
		$errors = $body['data']['errors'];
	}

	// array_key_exists, not isset/empty: an empty synced[] is a meaningful answer
	// ("nothing succeeded"), while a missing key means the job never reported.
	$shaped = array_key_exists( 'synced', $data ) || array_key_exists( 'errors', $data )
		|| ( isset( $body['data'] ) && is_array( $body['data'] )
			&& ( array_key_exists( 'synced', $body['data'] ) || array_key_exists( 'errors', $body['data'] ) ) );

	$ok  = array();
	$err = array();
	foreach ( $synced as $entry ) {
		if ( ! is_array( $entry ) || ! isset( $entry['woo_id'] ) ) {
			continue;
		}
		$ok[ (string) $entry['woo_id'] ] = $entry;
	}
	foreach ( $errors as $entry ) {
		if ( ! is_array( $entry ) || ! isset( $entry['woo_id'] ) ) {
			continue;
		}
		$err[ (string) $entry['woo_id'] ] = isset( $entry['message'] ) ? (string) $entry['message'] : '';
	}

	return array( 'ok' => $ok, 'err' => $err, 'shaped' => (bool) $shaped );
}

/**
 * Index a bulk product-import callback by template_id.
 *
 * Three outcomes arrive in one payload: `products` the store can import,
 * `skipped` the service filtered out before building a payload, and `errors`
 * for ids Odoo did not return. All are keyed by template_id — position means
 * nothing once they are split across three arrays.
 *
 * `skip_names` and `skip_reasons` carry the Odoo name and the service's
 * reason code of a skipped template, where it sent them, so the merchant can
 * be told which product it was and why.
 *
 * @param array $data Normalized webhook data.
 * @return array{ok: array<string,array>, skip: array<string,string>, skip_names: array<string,string>, skip_reasons: array<string,string>, err: array<string,string>, bulk: bool}
 */
function erp7sync_index_product_import_bulk_callback( $data ) {
	$data         = is_array( $data ) ? $data : array();
	$ok           = array();
	$skip         = array();
	$skip_names   = array();
	$skip_reasons = array();
	$err          = array();

	foreach ( ( isset( $data['products'] ) && is_array( $data['products'] ) ? $data['products'] : array() ) as $entry ) {
		if ( ! is_array( $entry ) || ! isset( $entry['id'] ) ) {
			continue;
		}
		$ok[ (string) absint( $entry['id'] ) ] = $entry;
	}
	foreach ( ( isset( $data['skipped'] ) && is_array( $data['skipped'] ) ? $data['skipped'] : array() ) as $entry ) {
		if ( ! is_array( $entry ) || ! isset( $entry['template_id'] ) ) {
			continue;
		}
		$count = isset( $entry['variant_ids'] ) && is_array( $entry['variant_ids'] ) ? count( $entry['variant_ids'] ) : 0;
		if ( isset( $entry['name'] ) && is_scalar( $entry['name'] ) && '' !== (string) $entry['name'] ) {
			$skip_names[ (string) absint( $entry['template_id'] ) ] = (string) $entry['name'];
		}
		if ( isset( $entry['reason'] ) && is_scalar( $entry['reason'] ) ) {
			$skip_reasons[ (string) absint( $entry['template_id'] ) ] = (string) $entry['reason'];
		}
		$skip[ (string) absint( $entry['template_id'] ) ] = isset( $entry['message'] ) && '' !== $entry['message']
			? (string) $entry['message']
			: sprintf(
				/* translators: %d: number of variants with no internal reference */
				_n( '%d variant has no internal reference (default_code) in Odoo', '%d variants have no internal reference (default_code) in Odoo', max( 1, $count ), 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				max( 1, $count )
			);
	}
	foreach ( ( isset( $data['errors'] ) && is_array( $data['errors'] ) ? $data['errors'] : array() ) as $entry ) {
		if ( ! is_array( $entry ) || ! isset( $entry['template_id'] ) ) {
			continue;
		}
		$err[ (string) absint( $entry['template_id'] ) ] = isset( $entry['message'] ) ? (string) $entry['message'] : '';
	}

	return array(
		'ok'           => $ok,
		'skip'         => $skip,
		'skip_names'   => $skip_names,
		'skip_reasons' => $skip_reasons,
		'err'          => $err,
		'bulk'         => ! empty( $data['import_bulk'] ) || array_key_exists( 'products', $data ),
	);
}

/**
 * Apply one batched product-import callback across every row sharing its job id.
 *
 * Importable products are stored on their row and applied by the queue worker —
 * creating a product with variations and images is far too much work to do
 * inside a callback the service expects acknowledged within 15 seconds.
 * Skipped and errored templates are finalized here, since that costs nothing.
 *
 * @param array               $rows      Queue rows sharing the job id.
 * @param bool                $success   Top-level flag.
 * @param array               $data      Normalized webhook data.
 * @param string              $message   Top-level message.
 * @param string              $job_id    Middleware job id.
 * @param ERP7Sync_Api_Queue  $api_queue Queue.
 * @param ERP7Sync_Logger     $logger    Logger.
 * @return WP_REST_Response
 */
function erp7sync_handle_product_import_bulk_callback( $rows, $success, $data, $message, $job_id, $api_queue, $logger ) {
	$index   = erp7sync_index_product_import_bulk_callback( $data );
	$stored  = 0;
	$skipped = 0;
	$failed  = 0;
	$retried = 0;

	// Why the plan stopped this batch, if it did. Said once for the batch
	// rather than once per product: fifty lines repeating the same limit hide
	// the one thing the merchant needs to read.
	$erp7sync_plan_limit = '';

	$final = array( ERP7Sync_Api_Queue::STATUS_COMPLETED, ERP7Sync_Api_Queue::STATUS_FAILED, ERP7Sync_Api_Queue::STATUS_WEBHOOK_RECEIVED );

	foreach ( $rows as $row ) {
		$row_id = isset( $row['id'] ) ? (int) $row['id'] : 0;
		if ( ! $row_id ) {
			continue;
		}
		if ( isset( $row['status'] ) && in_array( $row['status'], $final, true ) ) {
			continue;
		}

		$template_id = isset( $row['payload']['template_id'] ) ? absint( $row['payload']['template_id'] ) : 0;
		if ( ! $template_id ) {
			$api_queue->mark_failed( $row_id, __( 'Invalid template_id in payload', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			$failed++;
			continue;
		}

		$key = (string) $template_id;

		if ( isset( $index['ok'][ $key ] ) ) {
			if ( $api_queue->mark_webhook_received( $row_id, $index['ok'][ $key ], 'product_data' ) ) {
				$stored++;
			} else {
				$api_queue->release_for_retry( $row_id, 30 );
				$retried++;
			}
			continue;
		}

		// The plan's allowance ran out. Part-way through a batch the products
		// over it arrive as skipped for the quota; once it is used up the
		// service refuses the whole read and every product arrives as an error
		// carrying the same message.
		$erp7sync_row_reason = '';
		if ( isset( $index['skip'][ $key ] ) ) {
			if ( isset( $index['skip_reasons'][ $key ] ) && 'quota_exceeded' === $index['skip_reasons'][ $key ] ) {
				$erp7sync_row_reason = $index['skip'][ $key ];
			}
		} elseif ( isset( $index['err'][ $key ] ) ) {
			if ( erp7sync_is_plan_limit_message( $index['err'][ $key ] ) ) {
				$erp7sync_row_reason = $index['err'][ $key ];
			}
		} elseif ( ! $success && erp7sync_is_plan_limit_message( $message ) ) {
			$erp7sync_row_reason = (string) $message;
		}
		if ( '' !== $erp7sync_row_reason ) {
			$api_queue->mark_failed( $row_id, sanitize_text_field( $erp7sync_row_reason ) );
			$failed++;
			$erp7sync_plan_limit = $erp7sync_row_reason;
			continue;
		}

		if ( isset( $index['skip'][ $key ] ) ) {
			// Not a transport failure: the product is real, this store just cannot
			// key its variations. Record the reason the service gave rather than a
			// generic message, so the log says what to fix in Odoo.
			$api_queue->mark_failed( $row_id, sanitize_text_field( $index['skip'][ $key ] ) );
			$skipped++;
			if ( function_exists( 'erp7sync_log_item' ) ) {
				erp7sync_log_item(
					'product-import',
					/* translators: 1: Odoo template id, 2: reason */
					sprintf( __( 'Product import SKIPPED: Odoo template %1$d — %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $template_id, $index['skip'][ $key ] ),
					'failed'
				);
			}
			// And on screen. Only products that reached the store were named
			// in the progress panel, so a run of "0 of 8 synced · 8 failed"
			// named three and left the merchant to guess at the other five.
			erp7sync_report_product_import_turned_away(
				$template_id,
				isset( $index['skip_names'][ $key ] ) ? $index['skip_names'][ $key ] : '',
				$index['skip'][ $key ],
				__( 'skipped', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
			);
			continue;
		}

		// A product the service could not read, or a batch it could not read at
		// all. These were failed with the reason kept on the queue row, which no
		// screen shows: nothing in the panel, nothing in Sync Logs.
		if ( isset( $index['err'][ $key ] ) || ! $success ) {
			$erp7sync_reason = isset( $index['err'][ $key ] ) ? $index['err'][ $key ] : (string) $message;
			$api_queue->mark_failed( $row_id, sanitize_text_field( $erp7sync_reason ) );
			$failed++;
			if ( function_exists( 'erp7sync_log_item' ) ) {
				erp7sync_log_item(
					'product-import',
					/* translators: 1: Odoo template id, 2: reason */
					sprintf( __( 'Product import FAILED: Odoo template %1$d — %2$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $template_id, erp7sync_product_import_reason_text( $erp7sync_reason ) ),
					'failed'
				);
			}
			erp7sync_report_product_import_turned_away(
				$template_id,
				'',
				$erp7sync_reason,
				__( 'import failed', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
			);
			continue;
		}

		// Reported in none of the three lists: unresolved, so retry rather than guess.
		$api_queue->release_for_retry( $row_id, 30 );
		$retried++;
	}

	if ( '' !== $erp7sync_plan_limit ) {
		erp7sync_report_product_import_plan_limit( $erp7sync_plan_limit, $logger );
	}

	$logger->info(
		sprintf( erp7sync_log_text( 'Product import bulk callback (job_id: %s): %d stored, %d skipped, %d failed, %d requeued' ), $job_id, $stored, $skipped, $failed, $retried ),
		'product-import'
	);

	$res = new WP_REST_Response( array( 'success' => true, 'received' => true, 'rows' => $stored ), 200 );
	$res->header( 'Content-Type', 'application/json' );
	return $res;
}

/**
 * Say that the plan's limit stopped the product import, once for the run.
 *
 * The direct request path has always done this when the service refused it.
 * A real store takes the queued path, where the refusal comes back by callback
 * as a failure for every product of the batch, and nothing said why: the run
 * ended "0 of 5 synced · 5 failed" with no reason anywhere.
 *
 * Every batch still in flight comes back with the same refusal, so the run is
 * marked blocked with the reason and a batch repeating it adds nothing. Each
 * run clears that mark when it starts, so the next one says it again.
 *
 * Queued rows are left alone, unlike on the direct path: a batch the allowance
 * part covered has products waiting to be imported, already counted against
 * the allowance, and clearing the queue would throw them away.
 *
 * @param string $reason The service's words.
 * @param object $logger Logger.
 * @return void
 */
function erp7sync_report_product_import_plan_limit( $reason, $logger ) {
	$reason = sanitize_text_field( (string) $reason );
	if ( '' === $reason ) {
		return;
	}
	$erp7sync_blocked = function_exists( 'erp7sync_get_sync_blocked_reason' ) ? erp7sync_get_sync_blocked_reason( 'product_import' ) : null;
	if ( is_array( $erp7sync_blocked ) && isset( $erp7sync_blocked['reason'] ) && $erp7sync_blocked['reason'] === $reason ) {
		return;
	}
	if ( function_exists( 'erp7sync_set_sync_blocked_reason' ) ) {
		erp7sync_set_sync_blocked_reason( 'product_import', $reason );
	}
	if ( is_object( $logger ) ) {
		$logger->error( sprintf( erp7sync_log_text( 'Product import stopped: %s' ), $reason ), 'product-import' );
	}
	if ( function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
		erp7sync_append_realtime_sync_log( $reason, 'error', 'products' );
	}
}

/**
 * The reason the service gave, as plain text a merchant can read.
 *
 * @param string $reason Reason from the service, possibly empty.
 * @return string
 */
function erp7sync_product_import_reason_text( $reason ) {
	$reason = sanitize_text_field( (string) $reason );
	return '' !== $reason ? $reason : __( 'the OdooConnector service gave no reason', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
}

/**
 * Name, in the product import's progress panel, a product the service turned
 * away before it reached this store.
 *
 * The line has the shape of the ones the store writes for products it refuses
 * itself ("Template 2014: import failed — …"), so every failure of a run reads
 * the same way wherever it was decided.
 *
 * @param int    $template_id Odoo template id.
 * @param string $name        Odoo product name, when known.
 * @param string $reason      Reason from the service.
 * @param string $outcome     What happened, already translated: "skipped", "import failed".
 * @return void
 */
function erp7sync_report_product_import_turned_away( $template_id, $name, $reason, $outcome ) {
	if ( ! function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
		return;
	}
	$name = sanitize_text_field( (string) $name );
	erp7sync_append_realtime_sync_log(
		'' !== $name
			? sprintf(
				/* translators: 1: Odoo template id, 2: Odoo product name, 3: what happened, 4: reason */
				__( 'Template %1$d (%2$s): %3$s — %4$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				absint( $template_id ),
				$name,
				$outcome,
				erp7sync_product_import_reason_text( $reason )
			)
			: sprintf(
				/* translators: 1: Odoo template id, 2: what happened, 3: reason */
				__( 'Template %1$d: %2$s — %3$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				absint( $template_id ),
				$outcome,
				erp7sync_product_import_reason_text( $reason )
			),
		'error'
	);
}

/**
 * Index a bulk inventory callback by template_id.
 *
 * The service answers a batch with results[] and errors[], both carrying their
 * own template_id — position is meaningless because the two arrays split the
 * batch between them.
 *
 * @param array $data Normalized webhook data (or a synchronous response's data).
 * @return array{ok: array<string,array>, err: array<string,string>, bulk: bool}
 */
function erp7sync_index_inventory_bulk_callback( $data ) {
	$data = is_array( $data ) ? $data : array();
	$ok   = array();
	$err  = array();

	$results = isset( $data['results'] ) && is_array( $data['results'] ) ? $data['results'] : array();
	$errors  = isset( $data['errors'] ) && is_array( $data['errors'] ) ? $data['errors'] : array();

	foreach ( $results as $entry ) {
		if ( ! is_array( $entry ) || ! isset( $entry['template_id'] ) ) {
			continue;
		}
		// The apply helper expects the Odoo record itself, as the per-template
		// endpoint returns it.
		$ok[ (string) absint( $entry['template_id'] ) ] = isset( $entry['stock'] ) && is_array( $entry['stock'] ) ? $entry['stock'] : array();
	}
	foreach ( $errors as $entry ) {
		if ( ! is_array( $entry ) || ! isset( $entry['template_id'] ) ) {
			continue;
		}
		$err[ (string) absint( $entry['template_id'] ) ] = isset( $entry['message'] ) ? (string) $entry['message'] : '';
	}

	$bulk = ! empty( $data['bulk'] ) || array_key_exists( 'results', $data );

	// The connector explains a batch it could not answer fully: warehouses that
	// no longer exist, or an Odoo with no Inventory app and therefore no stock
	// figures at all. Passed on rather than dropped — always an array, so a
	// caller need not care whether the connector is old enough to send them.
	$notes = array();
	if ( isset( $data['notes'] ) && is_array( $data['notes'] ) ) {
		foreach ( $data['notes'] as $note ) {
			if ( is_string( $note ) && '' !== trim( $note ) ) {
				$notes[] = $note;
			}
		}
	}

	return array( 'ok' => $ok, 'err' => $err, 'bulk' => (bool) $bulk, 'notes' => $notes );
}

/**
 * Put the connector's notes about an inventory batch in front of the merchant.
 *
 * Without this they went nowhere. A store whose Odoo has no Inventory app is
 * the case that matters: its product quantities are all zero and there is
 * nothing anywhere saying why, because Odoo is not failing — it simply has no
 * stock figures to give.
 *
 * Reported once per note per hour. A sync of 500 products is fifty batches and
 * every one of them carries the same note, which would bury the run's real
 * output in identical lines.
 *
 * @since 2.3.7
 * @param array $data Connector result or webhook payload.
 * @return void
 */
function erp7sync_report_inventory_notes( $data ) {
	if ( ! is_array( $data ) || empty( $data['notes'] ) || ! is_array( $data['notes'] ) ) {
		return;
	}

	$seen = get_transient( 'erp7sync_inventory_note_seen' );
	$seen = is_array( $seen ) ? $seen : array();

	foreach ( $data['notes'] as $note ) {
		if ( ! is_string( $note ) ) {
			continue;
		}
		// The note is the connector's text on its way to an admin screen, so it
		// is treated as untrusted input like any other remote string.
		$note = sanitize_text_field( $note );
		if ( '' === $note ) {
			continue;
		}

		$key = md5( $note );
		if ( isset( $seen[ $key ] ) ) {
			continue;
		}
		$seen[ $key ] = time();

		if ( function_exists( 'erp7sync_append_realtime_sync_log' ) ) {
			erp7sync_append_realtime_sync_log( $note, 'warning', 'inventory' );
		}
		if ( class_exists( 'ERP7Sync_Logger' ) ) {
			( new ERP7Sync_Logger() )->warning( $note, 'inventory-sync' );
		}
	}

	set_transient( 'erp7sync_inventory_note_seen', $seen, HOUR_IN_SECONDS );
}

/**
 * Apply one batched inventory callback to every row sharing its job id.
 *
 * Unlike product export, the WooCommerce write here is small — stock quantity
 * and price on an already-loaded product — so it is applied inline rather than
 * deferred, keeping the row lifecycle identical to the per-template path.
 *
 * @param array               $rows      Queue rows sharing the job id.
 * @param bool                $success   Top-level flag.
 * @param array               $data      Normalized webhook data.
 * @param string              $message   Top-level message.
 * @param string              $job_id    Middleware job id.
 * @param ERP7Sync_Api_Queue  $api_queue Queue.
 * @param ERP7Sync_Logger     $logger    Logger.
 * @return WP_REST_Response
 */
function erp7sync_handle_inventory_bulk_callback( $rows, $success, $data, $message, $job_id, $api_queue, $logger ) {
	$index     = erp7sync_index_inventory_bulk_callback( $data );
	erp7sync_report_inventory_notes( $data );
	$done      = 0;
	$failed    = 0;
	$retried   = 0;
	$skipped   = 0;

	$final_statuses = array(
		ERP7Sync_Api_Queue::STATUS_COMPLETED,
		ERP7Sync_Api_Queue::STATUS_FAILED,
	);

	// Resolve every product and variation this callback touches in two queries,
	// before the loop. Left to itself the apply does four queries per template
	// and four more per variation, all of them inside the one request that is
	// holding a PHP worker.
	// Lives in functions-pro-webhooks.php, which the bootstrap skips entirely
	// while the retired Pro add-on is active. The priming is an optimisation, so
	// its absence costs queries, not correctness.
	if ( function_exists( 'erp7sync_prime_inventory_id_maps' ) ) {
		erp7sync_prime_inventory_id_maps( $rows, $index );
	}

	foreach ( $rows as $row ) {
		$row_id = isset( $row['id'] ) ? (int) $row['id'] : 0;
		if ( ! $row_id ) {
			continue;
		}
		if ( isset( $row['status'] ) && in_array( $row['status'], $final_statuses, true ) ) {
			$skipped++;
			continue;
		}

		$template_id = isset( $row['payload']['template_id'] ) ? absint( $row['payload']['template_id'] ) : 0;
		if ( ! $template_id ) {
			$api_queue->mark_failed( $row_id, __( 'Invalid template_id in payload', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			$failed++;
			continue;
		}

		$key = (string) $template_id;
		$us  = isset( $row['payload']['update_stock'] ) ? (bool) $row['payload']['update_stock'] : true;
		$up  = isset( $row['payload']['update_price'] ) ? (bool) $row['payload']['update_price'] : true;

		if ( isset( $index['ok'][ $key ] ) ) {
			$applied = function_exists( 'erp7sync_apply_inventory_sync_data' )
				? erp7sync_apply_inventory_sync_data( $template_id, $index['ok'][ $key ], $us, $up )
				: new WP_Error( 'no_handler', __( 'Inventory apply handler unavailable', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			if ( is_wp_error( $applied ) ) {
				$api_queue->mark_failed( $row_id, $applied->get_error_message() );
				$failed++;
			} else {
				$api_queue->mark_completed( $row_id );
				$done++;
			}
		} elseif ( isset( $index['err'][ $key ] ) ) {
			$api_queue->mark_failed( $row_id, sanitize_text_field( $index['err'][ $key ] ) );
			$failed++;
		} elseif ( ! $success ) {
			// Whole-job failure with no per-item detail.
			$api_queue->mark_failed( $row_id, sanitize_text_field( (string) $message ) );
			$failed++;
		} else {
			// Reported on neither list: unresolved, so retry rather than guess.
			$api_queue->release_for_retry( $row_id, 30 );
			$retried++;
		}
	}

	// Progress. The per-template path does a read-modify-write per row; a batch
	// does it ONCE for the whole set — N sequential option writes would be slower
	// and, with two callbacks landing at the same time, would lose increments.
	$settled = $done + $failed;
	if ( $settled > 0 ) {
		$processed = (int) get_option( 'erp7sync_realtime_sync_processed', 0 );
		$remaining = (int) get_option( 'erp7sync_realtime_sync_remaining', 0 );
		update_option( 'erp7sync_realtime_sync_processed', $processed + $settled );
		if ( $remaining > 0 ) {
			$remaining = max( 0, $remaining - $settled );
			update_option( 'erp7sync_realtime_sync_remaining', $remaining );
		}
		if ( 0 === $remaining ) {
			update_option( 'erp7sync_realtime_sync_running', false );
			update_option( 'erp7sync_realtime_sync_completed_at', current_time( 'mysql' ) );
		}
		if ( $failed > 0 ) {
			$prev_failed = (int) get_option( 'erp7sync_realtime_sync_failed', 0 );
			update_option( 'erp7sync_realtime_sync_failed', $prev_failed + $failed );
		}
	}

	if ( function_exists( 'erp7sync_append_realtime_sync_log' ) && $settled > 0 ) {
		erp7sync_append_realtime_sync_log(
			sprintf(
				/* translators: 1: number applied, 2: number failed */
				__( 'Stock/price updated for %1$d product(s), %2$d failed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				$done,
				$failed
			),
			$failed > 0 ? 'warning' : 'info',
			'inventory'
		);
	}

	$logger->info(
		sprintf( erp7sync_log_text( 'Inventory bulk callback (job_id: %s): %d applied, %d failed, %d requeued, %d already final' ), $job_id, $done, $failed, $retried, $skipped ),
		'inventory-sync'
	);

	$res = new WP_REST_Response( array( 'success' => true, 'received' => true, 'applied' => $done ), 200 );
	$res->header( 'Content-Type', 'application/json' );
	return $res;
}

/**
 * Apply one batched product-export callback to every row sharing its job id.
 *
 * Results are only STORED here, not applied to WooCommerce: the connector gives
 * a callback 15 seconds to ack, and writing N products' meta (plus variations)
 * inside the request would overrun that and make it retry — driving duplicate
 * traffic into the fan-out. Rows move to webhook_received and the queue worker
 * applies them, which is exactly how product import already works.
 *
 * @param array               $rows      Queue rows sharing the job id.
 * @param bool                $success   Top-level result flag.
 * @param array               $data      Normalized webhook data.
 * @param string              $message   Top-level message.
 * @param string              $job_id    Middleware job id.
 * @param array               $body      Raw decoded body.
 * @param ERP7Sync_Api_Queue  $api_queue Queue instance.
 * @param ERP7Sync_Logger     $logger    Logger.
 * @return WP_REST_Response
 */
function erp7sync_handle_product_export_batch_callback( $rows, $success, $data, $message, $job_id, $body, $api_queue, $logger ) {
	// Fan-out is several UPDATEs, not one atomic write, so two concurrent
	// deliveries of the same job could interleave. add_option() is atomic on the
	// options table's unique key, which makes it a usable lock.
	$lock_key  = 'erp7sync_wh_lock_' . md5( (string) $job_id );
	$lock_held = add_option( $lock_key, time(), '', 'no' );
	if ( ! $lock_held ) {
		$held_since = (int) get_option( $lock_key, 0 );
		// Take over a lock left behind by a fatal, rather than blocking forever.
		if ( $held_since > 0 && ( time() - $held_since ) > 5 * MINUTE_IN_SECONDS ) {
			delete_option( $lock_key );
			$lock_held = add_option( $lock_key, time(), '', 'no' );
		}
		if ( ! $lock_held ) {
			$logger->debug( sprintf( 'Answer for connector job %s arrived twice at once; the second copy was ignored.', $job_id ), 'queue' );
			$res = new WP_REST_Response( array( 'success' => true, 'received' => true, 'already_processed' => true ), 200 );
			$res->header( 'Content-Type', 'application/json' );
			return $res;
		}
	}

	$index    = erp7sync_index_product_export_callback( $data, $body );
	$stored   = 0;
	$skipped  = 0;
	$retried  = 0;
	$unmatched = array();

	$final_statuses = array(
		ERP7Sync_Api_Queue::STATUS_COMPLETED,
		ERP7Sync_Api_Queue::STATUS_FAILED,
		ERP7Sync_Api_Queue::STATUS_WEBHOOK_RECEIVED,
	);

	foreach ( $rows as $queue_row ) {
		$row_id = isset( $queue_row['id'] ) ? (int) $queue_row['id'] : 0;
		if ( ! $row_id ) {
			continue;
		}
		// Per row, never for the set: a redelivery that finds one row already
		// finalized must still finalize the rest.
		if ( isset( $queue_row['status'] ) && in_array( $queue_row['status'], $final_statuses, true ) ) {
			$skipped++;
			continue;
		}

		$product_id = isset( $queue_row['payload']['product_id'] ) ? absint( $queue_row['payload']['product_id'] ) : 0;
		if ( ! $product_id ) {
			$api_queue->mark_failed( $row_id, __( 'Invalid product_id in payload', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			continue;
		}

		$key = (string) $product_id;
		$sku = '';
		if ( function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $product_id );
			if ( $product ) {
				$sku = (string) $product->get_sku();
			}
		}

		if ( ! $index['shaped'] ) {
			// Whole-job outcome with no per-item detail (job threw, or an old
			// connector). Apply the top-level verdict to every row.
			$result = array( 'ok' => (bool) $success, 'error' => (string) $message );
		} elseif ( isset( $index['ok'][ $key ] ) ) {
			$result = array( 'ok' => true, 'item' => $index['ok'][ $key ] );
		} elseif ( '' !== $sku && isset( $index['ok'][ $sku ] ) ) {
			$result = array( 'ok' => true, 'item' => $index['ok'][ $sku ] );
		} elseif ( isset( $index['err'][ $key ] ) ) {
			$result = array( 'ok' => false, 'error' => $index['err'][ $key ] );
		} elseif ( '' !== $sku && isset( $index['err'][ $sku ] ) ) {
			$result = array( 'ok' => false, 'error' => $index['err'][ $sku ] );
		} else {
			// In neither list: unresolved, not failed. Retry with a short delay —
			// release_for_retry() fails it once attempts run out, so it cannot spin.
			$unmatched[] = $product_id;
			$api_queue->release_for_retry( $row_id, 30 );
			$retried++;
			continue;
		}

		$result['job_id'] = (string) $job_id;
		if ( $api_queue->mark_webhook_received( $row_id, $result, 'export_result' ) ) {
			$stored++;
		} else {
			$api_queue->release_for_retry( $row_id, 30 );
			$retried++;
		}
	}

	delete_option( $lock_key );

	$logger->info(
		sprintf(
			erp7sync_log_text( 'Product export batch callback (job_id: %s): %d stored, %d already final, %d requeued%s' ),
			$job_id,
			$stored,
			$skipped,
			$retried,
			$unmatched ? ' (no result for products: ' . implode( ',', array_slice( $unmatched, 0, 10 ) ) . ')' : ''
		),
		'queue'
	);

	// Ack immediately; the worker applies the stored results.
	$res = new WP_REST_Response(
		array( 'success' => true, 'received' => true, 'rows' => $stored ),
		200
	);
	$res->header( 'Content-Type', 'application/json' );
	return $res;
}

/**
 * After a callback settles rows, ask the dispatcher to send the next batch.
 *
 * Without this the queue idles. A drain run dispatches until the in-flight cap
 * is reached, then a pass changes nothing, the run ends and — because it did
 * not run out of budget — it schedules no follow-up. The callbacks then come
 * back, free every slot, and nothing notices: the queue waits for the recurring
 * sixty-second dispatcher. So a 2,497-template run could not beat 100 records a
 * minute however fast the service answered, and spent most of each minute idle.
 *
 * Registered on shutdown so the callback's own response goes out first, and
 * once per request however many rows the callback covered.
 *
 * @return void
 */
function erp7sync_nudge_queue_after_callback() {
	static $armed = false;
	if ( $armed ) {
		return;
	}
	$armed = true;
	add_action( 'shutdown', 'erp7sync_boost_queue_if_work_remains', 5 );
}

/**
 * Schedule a drain, but only when there is something for it to do.
 *
 * The check matters: a boost with an empty queue is a loopback request holding
 * a PHP worker to discover there is no work, and callbacks arrive in bursts.
 *
 * Two statuses count as work, not one. Inventory callbacks apply their payload
 * inline and complete the row, so for that flow "work" is rows still pending.
 * Product import does not: its callback banks the payload as webhook_received
 * and the DISPATCHER applies it on a later pass. Counting only pending rows
 * therefore missed exactly the case the re-arm exists for — the last callbacks
 * of an import land when nothing is pending any more, and the products they
 * carry would sit unapplied until the 45-second timer came round. Those rows
 * also hold the in-flight budget while they wait, so nothing else moves either.
 *
 * @return void
 */
function erp7sync_boost_queue_if_work_remains() {
	if ( ! class_exists( 'ERP7Sync_Api_Queue' ) || ! class_exists( 'ERP7Sync_Integration' ) ) {
		return;
	}
	$queue = new ERP7Sync_Api_Queue();
	$erp7sync_waiting = (int) $queue->count_all_by_status( ERP7Sync_Api_Queue::STATUS_PENDING )
		+ (int) $queue->count_all_by_status( ERP7Sync_Api_Queue::STATUS_WEBHOOK_RECEIVED );
	if ( $erp7sync_waiting < 1 ) {
		return;
	}
	$plugin = ERP7Sync_Integration::get_instance();
	// is_callable(), not method_exists(): the latter returns true for a private
	// method, which would turn this guarded call into a fatal.
	if ( ! $plugin || ! isset( $plugin->cron ) || ! is_object( $plugin->cron )
		|| ! is_callable( array( $plugin->cron, 'schedule_api_queue_all' ) ) ) {
		return;
	}

	// The fallback. Scheduling alone is not enough here: Action Scheduler only
	// dispatches its async runner from an admin request —
	//
	//   ActionScheduler_QueueRunner::maybe_dispatch_async_request()
	//   if ( is_admin() && ! lock->is_locked( 'async-request-runner' ) ) …
	//
	// — and a webhook callback is a REST request, where is_admin() is false. So
	// a boost scheduled from here waits for the next action_scheduler_run_queue
	// cron tick, which is once a minute. Left at that, asking for the next batch
	// from a callback was slower than the 45-second timer it was meant to beat.
	$plugin->cron->schedule_api_queue_all( 1 );

	// So send it from this request instead. The response has already been
	// produced; close_request_before_background_work() flushes it so the
	// connector is not kept waiting, and the drain then dispatches the next
	// batch in the time it has.
	//
	// Safe to do from every callback: process_api_queue_all() takes a lock, so
	// of three concurrent callbacks exactly one drains and the others return at
	// once. Its budget in this context is the small foreground one, which is
	// ample for what this needs to do — claim rows and post them.
	//
	// add_filter( 'erp7sync_drain_in_callback', '__return_false' ) puts the
	// queue back on the timer, for a host where holding the callback's worker
	// is the greater cost.
	if ( ! apply_filters( 'erp7sync_drain_in_callback', true ) ) {
		return;
	}
	if ( is_callable( array( $plugin->cron, 'close_request_before_background_work' ) ) ) {
		$plugin->cron->close_request_before_background_work();
	}
	$plugin->cron->process_api_queue_all();
}

function erp7sync_handle_order_sync_webhook( $request ) {
	// Whatever this callback turns out to be, if it frees in-flight slots the
	// dispatcher should send the next batch rather than wait for its timer.
	erp7sync_nudge_queue_after_callback();
	$logger = new ERP7Sync_Logger();
	$body   = $request->get_json_params();
	if ( empty( $body ) && $request->get_body() ) {
		$decoded = json_decode( $request->get_body(), true );
		if ( is_array( $decoded ) ) {
			$body = $decoded;
		}
	}
	$job_id_raw = isset( $body['job_id'] ) ? $body['job_id'] : ( isset( $body['jobId'] ) ? $body['jobId'] : '' );
	if ( '' === $job_id_raw && 0 !== $job_id_raw ) {
		$res = new WP_REST_Response( array( 'success' => false, 'message' => 'Missing job_id' ), 400 );
		$res->header( 'Content-Type', 'application/json' );
		return $res;
	}
	$job_id = is_numeric( $job_id_raw ) ? (string) $job_id_raw : sanitize_text_field( (string) $job_id_raw );

	// Who is calling, before anything else happens.
	//
	// This used to log "Webhook received for job_id …" first and compare the
	// secret afterwards, so an unauthenticated caller reached a database write.
	// An info row only persists while log_level is 'debug', which made it
	// harmless on most stores — but a store with debug logging on is a store
	// somebody is diagnosing, and its log is the thing being read. Twenty-five
	// refused calls with twenty-five job ids added twenty-five lines to it; the
	// logger's one-a-minute flood guard keys on the message, so varying the id
	// walked straight past it.
	$secret = function_exists( 'erp7sync_ensure_order_sync_webhook_secret' )
		? erp7sync_ensure_order_sync_webhook_secret()
		: (string) get_option( 'erp7sync_order_sync_webhook_secret', '' );
	if ( '' === $secret ) {
		$res = new WP_REST_Response( array( 'success' => false, 'message' => 'Webhook secret is not configured' ), 403 );
		$res->header( 'Content-Type', 'application/json' );
		return $res;
	}
	$header_val = (string) $request->get_header( 'X-Odoo-Webhook-Secret' );
	$body_val   = isset( $body['webhook_secret'] ) ? (string) $body['webhook_secret'] : '';
	$provided   = '' !== $header_val ? $header_val : $body_val;
	if ( '' === $provided || ! hash_equals( $secret, $provided ) ) {
		$res = new WP_REST_Response( array( 'success' => false, 'message' => 'Invalid or missing webhook secret' ), 403 );
		$res->header( 'Content-Type', 'application/json' );
		return $res;
	}

	// Log webhook receipt (avoid dumping full product payloads — they can include large base64 images).
	$logger->info(
		sprintf( erp7sync_log_text( 'Webhook received for job_id %s' ), (string) $job_id ),
		'queue'
	);

	$normalized = erp7sync_normalize_middleware_webhook_result( is_array( $body ) ? $body : array() );
	$success    = $normalized['success'];
	$data       = $normalized['data'];
	$message    = $normalized['message'];

	$api_queue = new ERP7Sync_Api_Queue();
	// A batched request puts N rows under one job id, so the lookup returns a set.
	// Rows are ordered by id, and every non-batched flow (both order types) still
	// maps one row to one job — for those, $rows[0] is exactly the single row this
	// used to fetch, so the logic below is unchanged for them.
	$rows = $api_queue->get_rows_by_middleware_job_id( $job_id, null );
	$row  = ! empty( $rows ) ? $rows[0] : null;

	// Race: connector may callback before WP finishes mark_awaiting_webhook(job_id).
	// Fall back to active order_import row matching odoo_order_id from payload.
	if ( ( ! $row || empty( $row['type'] ) || empty( $row['payload'] ) || ! is_array( $row['payload'] ) )
		&& class_exists( 'ERP7Sync_Api_Queue' )
	) {
		$odoo_order_id_fallback = 0;
		if ( ! empty( $data['odoo_order_id'] ) ) {
			$odoo_order_id_fallback = absint( $data['odoo_order_id'] );
		} elseif ( ! empty( $body['data']['odoo_order_id'] ) ) {
			$odoo_order_id_fallback = absint( $body['data']['odoo_order_id'] );
		} elseif ( ! empty( $body['data']['order_for_wc']['id'] ) ) {
			$odoo_order_id_fallback = absint( $body['data']['order_for_wc']['id'] );
		}
		if ( $odoo_order_id_fallback > 0 ) {
			$fallback = $api_queue->get_active_order_import_by_odoo_id( $odoo_order_id_fallback );
			if ( $fallback && ! empty( $fallback['type'] ) && ! empty( $fallback['payload'] ) && is_array( $fallback['payload'] ) ) {
				$row  = $fallback;
				$rows = array( $row );
				$api_queue->set_middleware_job_id( (int) $row['id'], $job_id );
				$logger->info(
					sprintf(
						erp7sync_log_text( 'Webhook callback: job_id %s matched order_import via odoo_order_id %d (row %d)' ),
						$job_id,
						$odoo_order_id_fallback,
						(int) $row['id']
					),
					'queue'
				);
			}
		}
	}

	if ( ! $row || empty( $row['type'] ) || empty( $row['payload'] ) || ! is_array( $row['payload'] ) ) {
		// True orphan (Stop cleared queue, or wrong site). Soft-ack so connector does not retry forever.
		//
		// One line per orphan floods the log: stopping a sync, or a batch of
		// results arriving after their rows were cleaned up, produces hundreds of
		// identical rows that bury the readable per-item trail. The dedupe
		// throttle cannot help because each message carries a different job_id.
		// Keep the detail at debug level, and surface a single counted warning at
		// most once every five minutes so a systematic problem is still visible.
		$logger->debug( sprintf( 'Answer for connector job %s matched nothing on this site; ignored.', $job_id ), 'queue' );

		$erp7sync_orphan_count = (int) get_transient( 'erp7sync_orphan_callback_count' ) + 1;
		set_transient( 'erp7sync_orphan_callback_count', $erp7sync_orphan_count, 5 * MINUTE_IN_SECONDS );
		// Right after a Stop these are expected, not a fault: the admin cancelled
		// the run and the connector is still returning work that was already in
		// flight. Say nothing new; everything logged before the Stop stays.
		if ( ! get_transient( 'erp7sync_orphan_callback_notice' ) && ! get_transient( 'erp7sync_recently_stopped' ) ) {
			set_transient( 'erp7sync_orphan_callback_notice', 1, 5 * MINUTE_IN_SECONDS );
			$logger->warning(
				sprintf(
					/* translators: %d: number of ignored webhook callbacks */
					__( 'Webhook callbacks ignored: %d result(s) arrived with no matching queue row. Normal right after stopping a sync, or when results arrive after their rows were cleaned up. Enable debug logging to see each job id.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					$erp7sync_orphan_count
				),
				'queue'
			);
		}
		$res = new WP_REST_Response(
			array(
				'success'  => true,
				'received' => true,
				'ignored'  => true,
				'reason'   => 'job_not_found',
			),
			200
		);
		$res->header( 'Content-Type', 'application/json' );
		return $res;
	}

	// Batched product export: one job id covers several rows, so the single-row
	// idempotency check below cannot decide for the set — one finalized row must
	// not short-circuit the others. Handled separately, and only for this type:
	// both order flows remain one row per job and fall through unchanged.
	// Batched inventory: one job id covers many templates. Entered on the payload
	// shape rather than on row count, so a batch that happens to contain a single
	// template is still read from results[] instead of being mistaken for a
	// per-template response.
	if ( ERP7Sync_Api_Queue::TYPE_INVENTORY_SYNC === $row['type'] ) {
		$inv_index = erp7sync_index_inventory_bulk_callback( $data );
		erp7sync_report_inventory_notes( $data );
		if ( $inv_index['bulk'] ) {
			return erp7sync_handle_inventory_bulk_callback( $rows, $success, $data, $message, $job_id, $api_queue, $logger );
		}
	}

	// Batched product import: one job id covers many templates. Entered on the
	// payload shape rather than row count, so a batch of one is still read from
	// products[]/skipped[] instead of being mistaken for a single-template reply.
	if ( ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT === $row['type'] ) {
		$imp_index = erp7sync_index_product_import_bulk_callback( $data );
		if ( $imp_index['bulk'] ) {
			return erp7sync_handle_product_import_bulk_callback( $rows, $success, $data, $message, $job_id, $api_queue, $logger );
		}
	}

	if ( count( $rows ) > 1 && ERP7Sync_Api_Queue::TYPE_PRODUCT_EXPORT === $row['type'] ) {
		return erp7sync_handle_product_export_batch_callback(
			$rows,
			$success,
			$data,
			$message,
			$job_id,
			is_array( $body ) ? $body : array(),
			$api_queue,
			$logger
		);
	}

	// Idempotency: middleware may retry webhooks; only skip when row is already finalized or deferred.
	// Allow processing even if row is still pending/processing (webhook can arrive before we mark awaiting_webhook).
	if ( in_array(
		$row['status'],
		array(
			ERP7Sync_Api_Queue::STATUS_COMPLETED,
			ERP7Sync_Api_Queue::STATUS_FAILED,
			ERP7Sync_Api_Queue::STATUS_WEBHOOK_RECEIVED,
		),
		true
	) ) {
		$logger->debug( sprintf( 'Answer for connector job %1$s arrived after the item had finished (%2$s); ignored.', $job_id, $row['status'] ), 'queue' );
		$res = new WP_REST_Response( array( 'success' => true, 'received' => true, 'already_processed' => true ), 200 );
		$res->header( 'Content-Type', 'application/json' );
		return $res;
	}

	// Catalog/customer queue types (product export/import, inventory, customer export).
	$catalog_types = array(
		ERP7Sync_Api_Queue::TYPE_PRODUCT_EXPORT,
		ERP7Sync_Api_Queue::TYPE_PRODUCT_IMPORT,
		ERP7Sync_Api_Queue::TYPE_INVENTORY_SYNC,
		ERP7Sync_Api_Queue::TYPE_CUSTOMER_EXPORT,
	);
	if ( in_array( $row['type'], $catalog_types, true ) ) {
		$catalog_response = apply_filters(
			'erp7sync_handle_catalog_webhook_row',
			null,
			$row,
			$success,
			$data,
			$message,
			$job_id,
			is_array( $body ) ? $body : array(),
			$api_queue,
			$logger
		);
		if ( $catalog_response instanceof WP_REST_Response ) {
			return $catalog_response;
		}
		if ( null === $catalog_response ) {
			$catalog_response = erp7sync_handle_catalog_webhook_row_default(
				$row,
				$success,
				$data,
				$message,
				$job_id,
				$api_queue,
				$logger
			);
			if ( $catalog_response instanceof WP_REST_Response ) {
				return $catalog_response;
			}
		}
	}

	// Handle by queue row type.
	if ( ERP7Sync_Api_Queue::TYPE_ORDER_EXPORT === $row['type'] && is_array( $body ) && ! empty( $body['data']['sync_orders_bulk'] ) ) {
		// One answer for a batch of orders: every row under this job takes its own.
		erp7sync_apply_order_export_bulk_callback( $rows, $success, $message, is_array( $body['data'] ) ? $body['data'] : array(), $job_id, $api_queue, $logger );
	} elseif ( ERP7Sync_Api_Queue::TYPE_ORDER_EXPORT === $row['type'] ) {
		$order_id = isset( $row['payload']['order_id'] ) ? absint( $row['payload']['order_id'] ) : 0;
		if ( ! $order_id ) {
			$res = new WP_REST_Response( array( 'success' => false, 'message' => 'Invalid order_id in payload' ), 400 );
			$res->header( 'Content-Type', 'application/json' );
			return $res;
		}
		if ( $success ) {
			$api_queue->mark_completed( $row['id'] );
			$success_count = (int) get_option( 'erp7sync_order_export_successful', 0 );
			update_option( 'erp7sync_order_export_successful', $success_count + 1 );
			update_option( 'erp7sync_order_export_last_sync', current_time( 'mysql' ) );
			if ( function_exists( 'erp7sync_increment_order_sync_count' ) && ! erp7sync_has_active_subscription() ) {
				erp7sync_increment_order_sync_count();
			}
			if ( function_exists( 'erp7sync_flush_usage_cache' ) ) {
				erp7sync_flush_usage_cache();
			}
			$order = wc_get_order( $order_id );
			if ( $order && is_a( $order, 'WC_Order' ) ) {
				$order->update_meta_data( '_erp7sync_synced', 'yes' );
				$order->update_meta_data( '_erp7sync_synced_date', current_time( 'mysql' ) );
				if ( ! empty( $data['odoo_order_id'] ) ) {
					$order->update_meta_data( '_erp7sync_order_id', sanitize_text_field( (string) $data['odoo_order_id'] ) );
				}
				// Clear previous sync error markers after a successful webhook.
				$order->delete_meta_data( '_erp7sync_sync_error' );
				$order->delete_meta_data( '_erp7sync_sync_error' );
				$order->delete_meta_data( '_erp7sync_sync_error_date' );
				$order->delete_meta_data( '_erp7sync_sync_error_date' );
				$order->save();
				erp7sync_invoice_exported_order( $order );
				$customer_id = $order->get_customer_id();
				if ( $customer_id && ! empty( $data['odoo_customer_id'] ) ) {
					erp7sync_update_user_meta( $customer_id, '_erp7sync_customer_id', absint( $data['odoo_customer_id'] ) );
					erp7sync_update_user_meta( $customer_id, '_erp7sync_synced', 'yes' );
					erp7sync_update_user_meta( $customer_id, '_erp7sync_synced_date', current_time( 'mysql' ) );
				}
			}
			$logger->info( sprintf( erp7sync_log_text( 'Order #%d saved in Odoo.' ), $order_id ), 'order-export' );
			$logger->debug( sprintf( 'Order #%1$d: connector job %2$s', $order_id, $job_id ), 'order-export' );
		} else {
			$api_queue->mark_failed( $row['id'], $message ? $message : __( 'Middleware reported failure', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			$logger->error( sprintf( erp7sync_log_text( 'Order #%1$d could not be saved in Odoo — %2$s' ), $order_id, $message ), 'order-export' );
			$logger->debug( sprintf( 'Order #%1$d failed: connector job %2$s', $order_id, $job_id ), 'order-export' );
		}
		// Decrement remaining and clear running when all order exports are finalized.
		$remaining = (int) get_option( 'erp7sync_order_export_remaining', 0 );
		if ( $remaining > 0 ) {
			update_option( 'erp7sync_order_export_remaining', max( 0, $remaining - 1 ) );
		}
		// By status, not count_pending(): rows in retry backoff are not available
		// now, but the run is not finished either — treating them as absent marks
		// a live run complete, which is the normal state under a rate limit.
		$pending  = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_ORDER_EXPORT, ERP7Sync_Api_Queue::STATUS_PENDING );
		$awaiting = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_ORDER_EXPORT, ERP7Sync_Api_Queue::STATUS_AWAITING_WEBHOOK );
		if ( 0 === $remaining && 0 === $pending && 0 === $awaiting ) {
			erp7sync_set_order_export_running( false );
			update_option( 'erp7sync_order_export_completed_at', current_time( 'mysql' ) );
		}
	} elseif ( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT === $row['type'] && is_array( $body ) && ! empty( $body['data']['import_orders_bulk'] ) ) {
		// One answer for a group of orders: every row under this job takes its own.
		erp7sync_apply_order_import_bulk_callback( $rows, $success, $message, is_array( $body['data'] ) ? $body['data'] : array(), $job_id, $api_queue, $logger );
	} elseif ( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT === $row['type'] ) {
		$odoo_order_id = isset( $row['payload']['odoo_order_id'] ) ? absint( $row['payload']['odoo_order_id'] ) : 0;
		if ( ! $odoo_order_id ) {
			$res = new WP_REST_Response( array( 'success' => false, 'message' => 'Invalid odoo_order_id in payload' ), 400 );
			$res->header( 'Content-Type', 'application/json' );
			return $res;
		}
		if ( $success ) {
			// Defer WC apply to background — heavy imports were blocking the webhook >120s and
			// causing connector "Job callback request failed / timeout of 120000ms exceeded".
			$order_payload = erp7sync_order_import_payload_from_webhook( $data, is_array( $body ) ? $body : array(), $odoo_order_id );
			if ( is_wp_error( $order_payload ) ) {
				$api_queue->mark_failed( $row['id'], $order_payload->get_error_message() );
				$logger->error(
					sprintf( erp7sync_log_text( 'Order import webhook: order %d - %s (job_id: %s)' ), $odoo_order_id, $order_payload->get_error_message(), $job_id ),
					'order-import'
				);
				$remaining = (int) get_option( 'erp7sync_order_import_remaining', 0 );
				if ( $remaining > 0 ) {
					update_option( 'erp7sync_order_import_remaining', max( 0, $remaining - 1 ) );
				}
			} elseif ( $api_queue->mark_webhook_received( $row['id'], $order_payload, 'order_data' ) ) {
				$logger->info(
					sprintf( erp7sync_log_text( 'Order import webhook: order %d deferred to background (job_id: %s)' ), $odoo_order_id, $job_id ),
					'order-import'
				);
				if ( ! wp_next_scheduled( 'erp7sync_process_api_queue_all' ) ) {
					wp_schedule_single_event( time() + 1, 'erp7sync_process_api_queue_all' );
				}
			} else {
				$api_queue->mark_failed( $row['id'], __( 'Failed to queue order import for background apply', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
				$logger->error( sprintf( erp7sync_log_text( 'Odoo sale order %d arrived but could not be queued for import.' ), $odoo_order_id ), 'order-import' );
				$logger->debug( sprintf( 'Odoo sale order %1$d: connector job %2$s', $odoo_order_id, $job_id ), 'order-import' );
				$remaining = (int) get_option( 'erp7sync_order_import_remaining', 0 );
				if ( $remaining > 0 ) {
					update_option( 'erp7sync_order_import_remaining', max( 0, $remaining - 1 ) );
				}
			}
		} else {
			$api_queue->mark_failed( $row['id'], $message ? $message : __( 'Middleware reported failure', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			$logger->error( sprintf( erp7sync_log_text( 'Odoo sale order %1$d could not be imported — %2$s' ), $odoo_order_id, $message ), 'order-import' );
			$logger->debug( sprintf( 'Odoo sale order %1$d failed: connector job %2$s', $odoo_order_id, $job_id ), 'order-import' );
			$remaining = (int) get_option( 'erp7sync_order_import_remaining', 0 );
			if ( $remaining > 0 ) {
				update_option( 'erp7sync_order_import_remaining', max( 0, $remaining - 1 ) );
			}
		}
		// Each imported order consumed one order credit server-side. Flush the
		// cached usage per webhook (cheap transient delete) so the banner and
		// limit modal stay accurate regardless of which path ends the run.
		if ( function_exists( 'erp7sync_flush_usage_cache' ) ) {
			erp7sync_flush_usage_cache();
		}
		// By status, not count_pending(): rows in retry backoff are not available
		// now, but the run is not finished either — treating them as absent marks
		// a live run complete, which is the normal state under a rate limit.
		$pending   = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT, ERP7Sync_Api_Queue::STATUS_PENDING );
		$awaiting  = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT, ERP7Sync_Api_Queue::STATUS_AWAITING_WEBHOOK );
		$deferred  = $api_queue->count_by_status( ERP7Sync_Api_Queue::TYPE_ORDER_IMPORT, ERP7Sync_Api_Queue::STATUS_WEBHOOK_RECEIVED );
		$remaining = (int) get_option( 'erp7sync_order_import_remaining', 0 );
		if ( 0 === $remaining && 0 === $pending && 0 === $awaiting && 0 === $deferred ) {
			update_option( 'erp7sync_order_import_running', false );
			update_option( 'erp7sync_order_import_completed_at', current_time( 'mysql' ) );
			// Imported orders consumed order credits server-side — refetch
			// usage so the banner/modal reflect the new counts immediately.
			if ( function_exists( 'erp7sync_flush_usage_cache' ) ) {
				erp7sync_flush_usage_cache();
			}
		}
	} else {
		// Pro add-on queue types (product export/import, inventory sync,
		// customer export): delegate to the Pro handler, which returns a
		// WP_REST_Response when it recognized and processed the row.
		$pro_response = apply_filters( 'erp7sync_handle_pro_webhook_row', null, $row, $success, $data, $message, $job_id, $body, $api_queue, $logger );
		if ( $pro_response instanceof WP_REST_Response ) {
			return $pro_response;
		}
		$logger->warning( sprintf( erp7sync_log_text( 'An answer arrived for "%s", which this site does not handle.' ), $row['type'] ), 'queue' );
		$logger->debug( sprintf( 'Unhandled answer for %1$s: connector job %2$s', $row['type'], $job_id ), 'queue' );
	}

	$res = new WP_REST_Response( array( 'success' => true, 'received' => true ), 200 );
	$res->header( 'Content-Type', 'application/json' );
	return $res;
}
