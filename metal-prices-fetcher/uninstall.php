<?php
/**
 * Triggered when the Metal Prices Fetcher plugin is deleted (not just deactivated).
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

global $wpdb;

// Delete tables
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}metal_prices");
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}metal_price_logs");

// Delete options
delete_option('mp_api_key');
delete_option('mp_api_currencies');

// Clear any scheduled events
wp_clear_scheduled_hook('mp_fetch_prices');

// Delete transients
delete_transient('mp_fetch_lock');
