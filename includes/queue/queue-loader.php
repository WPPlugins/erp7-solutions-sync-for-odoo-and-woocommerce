<?php
/**
 * Queue System Loader
 *
 * Loads all queue-related classes
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Core queue classes
require_once ERP7SYNC_PLUGIN_DIR . 'includes/queue/class-odoo-wc-job.php';
require_once ERP7SYNC_PLUGIN_DIR . 'includes/queue/class-odoo-wc-queue-connection.php';
require_once ERP7SYNC_PLUGIN_DIR . 'includes/queue/class-odoo-wc-pending-dispatch.php';
require_once ERP7SYNC_PLUGIN_DIR . 'includes/queue/class-odoo-wc-queue.php';
require_once ERP7SYNC_PLUGIN_DIR . 'includes/queue/class-odoo-wc-batch.php';
require_once ERP7SYNC_PLUGIN_DIR . 'includes/queue/class-odoo-wc-batch-callbacks.php';
require_once ERP7SYNC_PLUGIN_DIR . 'includes/queue/class-odoo-wc-worker.php';

// Job classes
require_once ERP7SYNC_PLUGIN_DIR . 'includes/queue/jobs/class-import-single-order-job.php';
require_once ERP7SYNC_PLUGIN_DIR . 'includes/queue/jobs/class-import-single-product-job.php';
