<?php
/**
 * Triggered when the Stock Prices Fetcher plugin is deleted (not just deactivated).
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

global $wpdb;

// Delete tables
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}stock_prices");
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}stock_price_logs");

// Delete options
delete_option('sp_api_key');
delete_option('sp_stock_exchange');
delete_option('sp_stock_symbols');

// Clear any scheduled events
wp_clear_scheduled_hook('sp_fetch_prices');

// Delete transients
delete_transient('sp_fetch_lock');
