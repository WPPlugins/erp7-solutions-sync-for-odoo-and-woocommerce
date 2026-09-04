<?php
/**
 * Uninstall script
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Load helpers and purge all data.
if ( ! function_exists( 'erp7sync_db_table' ) ) {
	require_once __DIR__ . '/includes/helpers.php';
}
if ( ! function_exists( 'erp7sync_delete_plugin_data' ) ) {
	require_once __DIR__ . '/includes/functions.php';
}

// Goodbye ping BEFORE the purge below deletes the token and settings it needs.
// Blocking on purpose: this process is about to die, and a non-blocking
// request would be torn down before it is sent. Worst case is a 5s wait.
if ( function_exists( 'erp7sync_send_goodbye_ping' ) ) {
	erp7sync_send_goodbye_ping( 'uninstalled', true );
}

if ( function_exists( 'erp7sync_delete_plugin_data' ) ) {
	erp7sync_delete_plugin_data(
		array(
			'drop_tables' => true,
			'clean_meta' => true,
		)
	);
}
