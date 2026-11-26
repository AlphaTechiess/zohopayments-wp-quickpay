<?php
if (!defined('WP_UNINSTALL_PLUGIN')) exit;

function zoho_payments_purge_site(): void {
    global $wpdb;
    delete_option('zoho_payments_settings');
    delete_option('zoho_payments_db_version');
    delete_option('zoho_pay_tlock');
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin uninstall cleanup.
    $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_zoho\_pay\_%' OR option_name LIKE '\_transient\_timeout\_zoho\_pay\_%'");
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin uninstall cleanup.
    $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}zoho_payments");
    if (function_exists('wp_cache_flush')) wp_cache_flush();
}

zoho_payments_purge_site();

if (is_multisite()) {
    foreach (get_sites(['fields' => 'ids']) as $zoho_pay_blog_id) {
        switch_to_blog((int)$zoho_pay_blog_id);
        zoho_payments_purge_site();
        restore_current_blog();
    }
}
