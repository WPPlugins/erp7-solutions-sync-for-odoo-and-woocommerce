<?php
/**
 * On-demand diagnostics for the connector's admin.
 *
 * Every support case so far has started the same way: something stalls, and
 * days pass while we ask the merchant for their logs, their versions, their
 * cron setup — and get back a screenshot, or a system report from a different
 * plugin, or nothing. The store already has all of it; what was missing was a
 * way to ask for it.
 *
 * This is that way: one authenticated read, made only when a human presses a
 * button in the connector's admin. Nothing is scheduled, nothing is pushed,
 * and nothing is stored here — the store answers the question it was asked and
 * forgets about it.
 *
 * The answer NEVER carries a credential. Not the Odoo API key, not the
 * connector token, not the webhook secret this very request authenticated
 * with. The rule is "say whether it is set, never what it is", and
 * erp7sync_diagnostics_is_secret_key() is where that rule lives.
 *
 * @package ERP7Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Field names whose VALUE must never leave the store.
 *
 * Matched on the key, not the value, so a credential added to settings later
 * is redacted by default rather than by remembering to add it here.
 *
 * @param string $key Field name.
 * @return bool
 */
function erp7sync_diagnostics_is_secret_key( $key ) {
	return (bool) preg_match( '/pass|secret|token|api[_-]?key|nonce|salt|auth|credential|private/i', (string) $key );
}

/**
 * "set" / "not set" for a value that must not be shown.
 *
 * @param mixed $value Value.
 * @return string
 */
function erp7sync_diagnostics_presence( $value ) {
	return ( '' !== (string) $value && null !== $value && false !== $value ) ? 'set' : 'not set';
}

/**
 * The environment a support case actually turns on.
 *
 * @return array
 */
function erp7sync_diagnostics_environment() {
	global $wp_version, $wpdb;

	$erp7sync_cron_disabled = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;

	return array(
		'site_url'            => get_site_url(),
		'home_url'            => home_url(),
		'plugin_version'      => defined( 'ERP7SYNC_VERSION' ) ? ERP7SYNC_VERSION : '',
		'plugin_installed_at' => function_exists( 'erp7sync_installed_at' ) ? erp7sync_installed_at() : '',
		'db_schema_version'   => (string) get_option( 'erp7sync_db_version', '' ),
		'wordpress'           => isset( $wp_version ) ? $wp_version : '',
		'woocommerce'         => defined( 'WC_VERSION' ) ? WC_VERSION : ( class_exists( 'WooCommerce' ) ? 'active' : 'not active' ),
		'php'                 => PHP_VERSION,
		'mysql'               => $wpdb ? $wpdb->db_version() : '',
		'server'              => isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '',
		'locale'              => get_locale(),
		'timezone'            => wp_timezone_string(),
		'site_time'           => current_time( 'mysql' ),
		'utc_time'            => gmdate( 'Y-m-d H:i:s' ),
		'multisite'           => is_multisite(),
		'https'               => is_ssl(),
		'memory_limit'        => (string) ini_get( 'memory_limit' ),
		'wp_memory_limit'     => defined( 'WP_MEMORY_LIMIT' ) ? WP_MEMORY_LIMIT : '',
		'max_execution_time'  => (string) ini_get( 'max_execution_time' ),
		'wp_debug'            => defined( 'WP_DEBUG' ) && WP_DEBUG,
		// Why a queue can look frozen while nothing is wrong with the queue.
		'wp_cron_disabled'    => (bool) $erp7sync_cron_disabled,
		'alternate_wp_cron'   => defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON,
		'hpos'                => class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled(),
		'theme'               => function_exists( 'wp_get_theme' ) ? (string) wp_get_theme() : '',
	);
}

/**
 * Other plugins on the site, because half of these cases are a conflict.
 *
 * @param int $limit Most this many, newest-irrelevant: the list is alphabetical.
 * @return array
 */
function erp7sync_diagnostics_active_plugins( $limit = 80 ) {
	if ( ! function_exists( 'get_plugins' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	$all    = function_exists( 'get_plugins' ) ? get_plugins() : array();
	$active = (array) get_option( 'active_plugins', array() );
	if ( is_multisite() ) {
		$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
	}

	$out = array();
	foreach ( $active as $file ) {
		if ( count( $out ) >= $limit ) {
			break;
		}
		$out[] = array(
			'name'    => isset( $all[ $file ]['Name'] ) ? $all[ $file ]['Name'] : $file,
			'version' => isset( $all[ $file ]['Version'] ) ? $all[ $file ]['Version'] : '',
		);
	}
	return $out;
}

/**
 * The connection, said out loud but never quoted.
 *
 * @return array
 */
function erp7sync_diagnostics_connection() {
	$settings = function_exists( 'erp7sync_get_settings' ) ? (array) erp7sync_get_settings() : array();

	return array(
		'odoo_host'        => isset( $settings['odoo_url'] ) ? (string) $settings['odoo_url'] : '',
		'odoo_database'    => isset( $settings['odoo_database'] ) ? (string) $settings['odoo_database'] : '',
		'odoo_version'     => (string) get_option( 'erp7sync_odoo_version', '' ),
		'odoo_uid'         => (string) get_option( 'erp7sync_odoo_uid', '' ),
		'odoo_username'    => isset( $settings['odoo_username'] ) ? (string) $settings['odoo_username'] : '',
		'odoo_api_key'     => erp7sync_diagnostics_presence( isset( $settings['odoo_password'] ) ? $settings['odoo_password'] : '' ),
		'connector_url'    => defined( 'ERP7SYNC_DEFAULT_API_BASE_URL' ) ? ERP7SYNC_DEFAULT_API_BASE_URL : '',
		'connector_token'  => erp7sync_diagnostics_presence( get_option( 'erp7sync_api_token', '' ) ),
		'webhook_secret'   => erp7sync_diagnostics_presence( get_option( 'erp7sync_order_sync_webhook_secret', '' ) ),
		'registered'       => '' !== (string) get_option( 'erp7sync_registered_credentials_hash', '' ),
		'last_connection'  => (string) get_option( 'erp7sync_last_connection_test', '' ),
	);
}

/**
 * What the store thinks its plan is — the answer to "why did it stop at 50%".
 *
 * Read from the cache, never from the network: a diagnostics call must not
 * change the thing it is reporting on.
 *
 * @return array
 */
function erp7sync_diagnostics_plan() {
	$usage = get_transient( 'erp7sync_usage_summary' );
	if ( ! is_array( $usage ) ) {
		$usage = get_option( 'erp7sync_usage_summary_last', null );
	}

	$blocked = array();
	if ( function_exists( 'erp7sync_get_sync_blocked_reason' ) ) {
		foreach ( array( 'product_import', 'product_export', 'inventory_sync' ) as $flow ) {
			$reason = erp7sync_get_sync_blocked_reason( $flow );
			if ( is_array( $reason ) ) {
				$blocked[ $flow ] = $reason;
			}
		}
	}

	return array(
		'usage'          => is_array( $usage ) ? $usage : null,
		'usage_source'   => is_array( get_transient( 'erp7sync_usage_summary' ) ) ? 'live cache' : 'last known',
		'blocked_flows'  => $blocked,
	);
}

/**
 * The queue, by type and status, plus how long it has been that way.
 *
 * @return array
 */
function erp7sync_diagnostics_queue() {
	global $wpdb;

	$table = function_exists( 'erp7sync_db_table' ) ? erp7sync_db_table( 'odoo_api_queue' ) : $wpdb->prefix . 'odoo_api_queue';
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
	if ( $exists !== $table ) {
		return array( 'table' => $table, 'exists' => false, 'rows' => array() );
	}

	$rows = $wpdb->get_results(
		"SELECT type, status, COUNT(*) AS rows_count, MIN(created_at) AS oldest, MAX(processed_at) AS last_processed
		 FROM {$table} GROUP BY type, status ORDER BY type, status",
		ARRAY_A
	);
	$stuck = $wpdb->get_results(
		"SELECT id, type, status, attempts, created_at, error_message
		 FROM {$table}
		 WHERE status IN ('processing','awaiting_webhook','failed')
		 ORDER BY id DESC LIMIT 20",
		ARRAY_A
	);
	// phpcs:enable

	return array(
		'table'  => $table,
		'exists' => true,
		'rows'   => array_map(
			static function ( $r ) {
				return array(
					'type'           => $r['type'],
					'status'         => $r['status'],
					'count'          => (int) $r['rows_count'],
					'oldest'         => $r['oldest'],
					'last_processed' => $r['last_processed'],
				);
			},
			(array) $rows
		),
		'recent_unfinished' => array_map(
			static function ( $r ) {
				return array(
					'id'       => (int) $r['id'],
					'type'     => $r['type'],
					'status'   => $r['status'],
					'attempts' => (int) $r['attempts'],
					'created'  => $r['created_at'],
					'error'    => is_string( $r['error_message'] ) ? mb_substr( $r['error_message'], 0, 500 ) : '',
				);
			},
			(array) $stuck
		),
	);
}

/**
 * Runs in flight, and what WP-Cron intends to do about them.
 *
 * @return array
 */
function erp7sync_diagnostics_runs() {
	$hooks = array(
		'erp7sync_process_api_queue_all',
		'erp7sync_process_api_queue_product_import',
		'erp7sync_sync_products',
		'erp7sync_sync_orders',
		'erp7sync_import_orders',
	);
	$schedule = array();
	foreach ( $hooks as $hook ) {
		$next = wp_next_scheduled( $hook );
		$schedule[ $hook ] = $next ? gmdate( 'Y-m-d H:i:s', $next ) . ' UTC' : null;
	}

	return array(
		'product_import' => array(
			'running'       => (bool) get_option( 'erp7sync_product_import_running', false ),
			'remaining'     => (int) get_option( 'erp7sync_product_import_remaining', 0 ),
			'batch_total'   => (int) get_option( 'erp7sync_product_import_batch_total', 0 ),
			'quota_skipped' => (int) get_option( 'erp7sync_product_import_quota_skipped', 0 ),
			'stop_flag'     => (bool) get_option( 'erp7sync_product_import_stop', false ),
		),
		'realtime'       => array(
			'running'   => (bool) get_option( 'erp7sync_realtime_sync_running', false ),
			'type'      => (string) get_option( 'erp7sync_realtime_sync_type', '' ),
			'count'     => (int) get_option( 'erp7sync_realtime_sync_count', 0 ),
			'processed' => (int) get_option( 'erp7sync_realtime_sync_processed', 0 ),
			'failed'    => (int) get_option( 'erp7sync_realtime_sync_failed', 0 ),
			'preparing' => function_exists( 'erp7sync_realtime_sync_preparing' ) ? erp7sync_realtime_sync_preparing() : '',
		),
		'next_scheduled' => $schedule,
	);
}

/**
 * The sync settings, minus anything that authenticates.
 *
 * @return array
 */
function erp7sync_diagnostics_settings() {
	// The same answer the store pushes to the connector on login, so a live read
	// and the stored snapshot cannot disagree about what this store is set to.
	// Two definitions of "the settings" is one too many for a support tool: the
	// support view would show one and the log read the other, and whichever an
	// operator happened to open would be the one they believed.
	//
	// Without the layout: the connector already has that from the push, and it
	// has no place on a routine log read.
	if ( function_exists( 'erp7sync_settings_for_support' ) ) {
		return erp7sync_settings_for_support( false );
	}

	$out = array();
	foreach ( array( 'erp7sync_integration_settings' ) as $option ) {
		$values = get_option( $option, array() );
		if ( ! is_array( $values ) ) {
			continue;
		}
		foreach ( $values as $key => $value ) {
			if ( erp7sync_diagnostics_is_secret_key( $key ) ) {
				$out[ $key ] = erp7sync_diagnostics_presence( is_scalar( $value ) ? $value : '' );
				continue;
			}
			$out[ $key ] = is_scalar( $value ) ? $value : wp_json_encode( $value );
		}
	}
	return $out;
}

/**
 * What the store holds, so "nothing imported" can be told from "nothing asked".
 *
 * @return array
 */
function erp7sync_diagnostics_counts() {
	$counts = array(
		'products' => 0,
		'orders'   => 0,
		'customers' => 0,
	);
	$products = wp_count_posts( 'product' );
	if ( is_object( $products ) ) {
		$counts['products'] = (int) ( $products->publish ?? 0 ) + (int) ( $products->draft ?? 0 ) + (int) ( $products->private ?? 0 );
	}
	if ( function_exists( 'wc_get_orders' ) ) {
		$orders = wc_get_orders( array( 'limit' => 1, 'return' => 'ids', 'paginate' => true ) );
		$counts['orders'] = is_object( $orders ) && isset( $orders->total ) ? (int) $orders->total : 0;
	}
	// `?? 0` does not save this: the cast binds first, so the key is read
	// either way — and a store with no customer accounts yet has no such key.
	$erp7sync_user_counts = function_exists( 'count_users' ) ? count_users() : array();
	$erp7sync_roles       = isset( $erp7sync_user_counts['avail_roles'] ) && is_array( $erp7sync_user_counts['avail_roles'] )
		? $erp7sync_user_counts['avail_roles']
		: array();
	$counts['customers']  = isset( $erp7sync_roles['customer'] ) ? (int) $erp7sync_roles['customer'] : 0;

	if ( function_exists( 'erp7sync_get_directional_record_counts' ) ) {
		$counts['synced'] = erp7sync_get_directional_record_counts();
	}
	return $counts;
}

/**
 * The log rows themselves.
 *
 * @param array $args limit|level|context|since|search.
 * @return array
 */
function erp7sync_diagnostics_logs( $args = array() ) {
	global $wpdb;

	$limit   = isset( $args['limit'] ) ? max( 1, min( 1000, (int) $args['limit'] ) ) : 200;
	$level   = isset( $args['level'] ) ? sanitize_text_field( (string) $args['level'] ) : '';
	$context = isset( $args['context'] ) ? sanitize_text_field( (string) $args['context'] ) : '';
	$since   = isset( $args['since'] ) ? sanitize_text_field( (string) $args['since'] ) : '';
	$search  = isset( $args['search'] ) ? sanitize_text_field( (string) $args['search'] ) : '';

	$table = function_exists( 'erp7sync_db_table' ) ? erp7sync_db_table( 'odoo_logs' ) : $wpdb->prefix . 'odoo_logs';
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
	if ( $exists !== $table ) {
		return array( 'total' => 0, 'returned' => 0, 'rows' => array() );
	}

	$where  = array();
	$params = array();
	if ( '' !== $level && 'all' !== $level ) {
		$where[]  = 'log_type = %s';
		$params[] = $level;
	}
	if ( '' !== $context ) {
		$where[]  = 'log_context = %s';
		$params[] = $context;
	}
	if ( '' !== $since ) {
		$where[]  = 'log_time >= %s';
		$params[] = $since;
	}
	if ( '' !== $search ) {
		$where[]  = 'log_message LIKE %s';
		$params[] = '%' . $wpdb->esc_like( $search ) . '%';
	}
	$clause = $where ? ( 'WHERE ' . implode( ' AND ', $where ) ) : '';

	$total_sql = "SELECT COUNT(*) FROM {$table} {$clause}";
	$total     = (int) ( $params ? $wpdb->get_var( $wpdb->prepare( $total_sql, $params ) ) : $wpdb->get_var( $total_sql ) );

	$rows_sql       = "SELECT id, log_time, log_type, log_context, log_message FROM {$table} {$clause} ORDER BY id DESC LIMIT %d";
	$rows_params    = array_merge( $params, array( $limit ) );
	$rows           = $wpdb->get_results( $wpdb->prepare( $rows_sql, $rows_params ), ARRAY_A );
	// phpcs:enable

	return array(
		'total'    => $total,
		'returned' => is_array( $rows ) ? count( $rows ) : 0,
		'rows'     => array_map(
			static function ( $r ) {
				return array(
					'id'      => (int) $r['id'],
					'time'    => $r['log_time'],
					'level'   => $r['log_type'],
					'context' => $r['log_context'],
					// A single product callback can carry base64 images; a log
					// read must not become a payload transfer.
					'message' => is_string( $r['log_message'] ) ? mb_substr( $r['log_message'], 0, 2000 ) : '',
				);
			},
			(array) $rows
		),
	);
}

/**
 * WordPress's own error log, where a fatal lands.
 *
 * The plugin's log records what the plugin decided; a PHP fatal or a memory
 * exhaustion is not a decision, and leaves nothing there at all — a sync just
 * stops mid-run. That trace is in WordPress's debug.log, if the site keeps
 * one.
 *
 * Only the tail, and only when asked for: this file is written by every plugin
 * on the site, and on a busy one it grows to hundreds of megabytes.
 *
 * @param int $max_bytes How much of the end of the file to read.
 * @return array
 */
function erp7sync_diagnostics_debug_log( $max_bytes = 200000 ) {
	$max_bytes = max( 1024, min( 2000000, (int) $max_bytes ) );

	// WP_DEBUG_LOG can be true (the default location) or a path of its own;
	// a host may also route PHP errors somewhere else entirely.
	$candidates = array();
	if ( defined( 'WP_DEBUG_LOG' ) && is_string( WP_DEBUG_LOG ) && '' !== WP_DEBUG_LOG ) {
		$candidates[] = WP_DEBUG_LOG;
	}
	$candidates[] = ( defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : ABSPATH . 'wp-content' ) . '/debug.log';
	$ini_log = (string) ini_get( 'error_log' );
	if ( '' !== $ini_log ) {
		$candidates[] = $ini_log;
	}

	foreach ( $candidates as $path ) {
		if ( ! is_string( $path ) || '' === $path || ! @is_readable( $path ) || ! @is_file( $path ) ) {
			continue;
		}
		$size = (int) @filesize( $path );
		$handle = @fopen( $path, 'rb' );
		if ( ! $handle ) {
			continue;
		}
		if ( $size > $max_bytes ) {
			@fseek( $handle, -$max_bytes, SEEK_END );
			// The first line after seeking mid-file is a fragment; drop it.
			@fgets( $handle );
		}
		$contents = (string) stream_get_contents( $handle );
		@fclose( $handle );

		return array(
			'found'     => true,
			'path'      => $path,
			'size'      => $size,
			'truncated' => $size > $max_bytes,
			'modified'  => gmdate( 'Y-m-d H:i:s', (int) @filemtime( $path ) ) . ' UTC',
			'tail'      => $contents,
		);
	}

	return array(
		'found'   => false,
		'checked' => array_values( array_unique( array_filter( $candidates, 'is_string' ) ) ),
		'note'    => ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG )
			? 'Logging is on, but no readable file was found at the usual paths.'
			: 'This site does not keep a WordPress debug log (WP_DEBUG_LOG is off).',
	);
}

/**
 * WordPress's own Site Health report.
 *
 * This is what a merchant sends when asked for "the system report": the same
 * data behind Tools -> Site Health -> Info, and the same thing its "Copy site
 * info" button produces. Asking for it here removes the round trip — and the
 * chance of getting a report from a different plugin, which is exactly what
 * happened on the case that prompted all of this.
 *
 * WordPress's own rule for what may leave the site is respected: sections and
 * fields it marks `private` are dropped, precisely as WP_Debug_Data::format()
 * drops them for the merchant's own copy button. Our credential redaction runs
 * over the rest, because "the same as the copy button" is a floor, not a
 * ceiling.
 *
 * @return array
 */
function erp7sync_diagnostics_site_health() {
	if ( ! class_exists( 'WP_Debug_Data' ) ) {
		// A REST request loads almost none of wp-admin, and Site Health leans on
		// several of its helpers — get_home_path() among them, whose absence is
		// a fatal rather than a missing field.
		foreach ( array(
			'admin/includes/file.php',
			'admin/includes/plugin.php',
			'admin/includes/theme.php',
			'admin/includes/update.php',
			'admin/includes/misc.php',
			'admin/includes/class-wp-debug-data.php',
		) as $erp7sync_include ) {
			$erp7sync_path = ABSPATH . 'wp-' . $erp7sync_include;
			if ( is_readable( $erp7sync_path ) ) {
				require_once $erp7sync_path;
			}
		}
	}
	if ( ! class_exists( 'WP_Debug_Data' ) || ! method_exists( 'WP_Debug_Data', 'debug_data' ) ) {
		return array(
			'available' => false,
			'note'      => 'This WordPress version does not expose Site Health info to the plugin.',
		);
	}

	try {
		$info = WP_Debug_Data::debug_data();
	} catch ( Exception $e ) {
		return array( 'available' => false, 'note' => 'Site Health could not be built: ' . $e->getMessage() );
	} catch ( Error $e ) {
		return array( 'available' => false, 'note' => 'Site Health could not be built: ' . $e->getMessage() );
	}

	$sections = array();
	foreach ( (array) $info as $section_name => $section ) {
		// WordPress's own answer to "may this leave the site".
		if ( ! empty( $section['private'] ) || empty( $section['fields'] ) ) {
			continue;
		}
		// Directory sizes are computed on demand by Site Health's own AJAX
		// call; asking for them here would walk the whole uploads folder.
		if ( 'wp-paths-sizes' === $section_name ) {
			continue;
		}

		$fields = array();
		foreach ( (array) $section['fields'] as $field_name => $field ) {
			if ( ! empty( $field['private'] ) ) {
				continue;
			}
			$value = isset( $field['debug'] ) ? $field['debug'] : ( isset( $field['value'] ) ? $field['value'] : '' );
			if ( is_bool( $value ) ) {
				$value = $value ? 'true' : 'false';
			} elseif ( is_array( $value ) || is_object( $value ) ) {
				$value = wp_json_encode( $value );
			}
			// Belt and braces: a plugin adding a field of its own through the
			// debug_information filter has not read our rules.
			if ( erp7sync_diagnostics_is_secret_key( (string) $field_name ) || erp7sync_diagnostics_is_secret_key( (string) ( $field['label'] ?? '' ) ) ) {
				$value = erp7sync_diagnostics_presence( $value );
			}
			$fields[] = array(
				'name'  => (string) $field_name,
				'label' => isset( $field['label'] ) ? (string) $field['label'] : (string) $field_name,
				'value' => is_scalar( $value ) ? (string) $value : '',
			);
		}

		if ( empty( $fields ) ) {
			continue;
		}
		$sections[] = array(
			'name'   => (string) $section_name,
			'label'  => isset( $section['label'] ) ? (string) $section['label'] : (string) $section_name,
			'fields' => $fields,
		);
	}

	return array(
		'available' => true,
		'sections'  => $sections,
	);
}

/**
 * Everything above, in one answer.
 *
 * @param array $args Log filters, plus 'debug_log' to include WordPress's own.
 * @return array
 */
function erp7sync_diagnostics_payload( $args = array() ) {
	$payload = array(
		'generated_at'   => current_time( 'mysql' ),
		'environment'    => erp7sync_diagnostics_environment(),
		'connection'     => erp7sync_diagnostics_connection(),
		'plan'           => erp7sync_diagnostics_plan(),
		'settings'       => erp7sync_diagnostics_settings(),
		'queue'          => erp7sync_diagnostics_queue(),
		'runs'           => erp7sync_diagnostics_runs(),
		'counts'         => erp7sync_diagnostics_counts(),
		'active_plugins' => erp7sync_diagnostics_active_plugins(),
		'logs'           => erp7sync_diagnostics_logs( $args ),
	);

	// Asked for explicitly: building it walks every plugin, theme and constant
	// on the site, which is work a routine log read has no reason to do.
	if ( ! empty( $args['site_health'] ) ) {
		$payload['site_health'] = erp7sync_diagnostics_site_health();
	}

	// Asked for explicitly: the connector wants this only when it is refreshing
	// its stored copy of the settings, not on a log read.
	if ( ! empty( $args['settings_layout'] ) && function_exists( 'erp7sync_settings_layout' ) ) {
		$payload['settings']['_layout'] = erp7sync_settings_layout();
	} elseif ( ! empty( $args['settings_layout'] ) ) {
		$erp7sync_layout_file = defined( 'ERP7SYNC_PLUGIN_DIR' ) ? ERP7SYNC_PLUGIN_DIR . 'includes/settings-layout.php' : __DIR__ . '/settings-layout.php';
		if ( file_exists( $erp7sync_layout_file ) ) {
			require_once $erp7sync_layout_file;
			$payload['settings']['_layout'] = erp7sync_settings_layout();
		}
	}

	// Asked for explicitly, because it is large and belongs to the whole site
	// rather than to this plugin.
	if ( ! empty( $args['debug_log'] ) ) {
		$payload['debug_log'] = erp7sync_diagnostics_debug_log(
			isset( $args['debug_log_bytes'] ) ? (int) $args['debug_log_bytes'] : 200000
		);
	}

	return $payload;
}

/**
 * REST: GET /odoo-connector/v1/diagnostics
 *
 * Authenticated with the same shared secret the connector already uses to call
 * back into the store, so a store that can receive results can also be asked
 * for its logs — with no new credential to issue, store or leak.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response
 */
function erp7sync_rest_diagnostics( $request ) {
	$secret = function_exists( 'erp7sync_ensure_order_sync_webhook_secret' )
		? erp7sync_ensure_order_sync_webhook_secret()
		: (string) get_option( 'erp7sync_order_sync_webhook_secret', '' );

	$response = static function ( $body, $status ) {
		$res = new WP_REST_Response( $body, $status );
		$res->header( 'Content-Type', 'application/json' );
		return $res;
	};

	if ( '' === $secret ) {
		return $response(
			array( 'success' => false, 'message' => 'Diagnostics secret is not configured on this site' ),
			403
		);
	}

	$provided = (string) $request->get_header( 'X-Odoo-Webhook-Secret' );
	if ( '' === $provided ) {
		$body     = $request->get_json_params();
		$provided = is_array( $body ) && isset( $body['webhook_secret'] ) ? (string) $body['webhook_secret'] : '';
	}
	if ( '' === $provided || ! hash_equals( $secret, $provided ) ) {
		return $response( array( 'success' => false, 'message' => 'Invalid or missing secret' ), 403 );
	}

	$erp7sync_debug_log_raw   = $request->get_param( 'debug_log' );
	$erp7sync_site_health_raw = $request->get_param( 'site_health' );
	$payload = erp7sync_diagnostics_payload(
		array(
			'limit'     => $request->get_param( 'limit' ),
			'level'     => $request->get_param( 'level' ),
			'context'   => $request->get_param( 'context' ),
			'since'     => $request->get_param( 'since' ),
			'search'    => $request->get_param( 'search' ),
			'debug_log'   => in_array( (string) $erp7sync_debug_log_raw, array( '1', 'true', 'yes' ), true ),
			'site_health' => in_array( (string) $erp7sync_site_health_raw, array( '1', 'true', 'yes' ), true ),
			'settings_layout' => in_array( (string) $request->get_param( 'settings_layout' ), array( '1', 'true', 'yes' ), true ),
		)
	);

	// The store says so in its own log too: a support read is not a silent one.
	if ( class_exists( 'ERP7Sync_Logger' ) ) {
		$logger = new ERP7Sync_Logger();
		$logger->info( erp7sync_log_text( 'Diagnostics requested by the connector (support).' ), 'api' );
	}

	return $response( array( 'success' => true, 'data' => $payload ), 200 );
}
