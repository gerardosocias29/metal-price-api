<?php
/**
 * Triggered when the plugin is deleted (not just deactivated).
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

global $wpdb;

// Delete tables
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}metal_prices");
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}metal_prices_logs");
