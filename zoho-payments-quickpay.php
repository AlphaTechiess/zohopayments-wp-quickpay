<?php
/**
 * Plugin Name: Zoho Payments Quick Pay
 * Plugin URI: https://www.zoho.com/payments/
 * Description: Accept payments seamlessly on WordPress using Zoho Payments. Extends the native WordPress Button block with Quick Pay checkout, on-demand OAuth token caching, and HMAC-verified webhooks.
 * Version: 1.0
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * Author: Zoho Payments
 * Author URI: https://www.zoho.com/payments/
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: zoho-payments-quickpay
 */

if (!defined('ABSPATH')) exit;

define('ZOHO_PAYMENTS_VERSION', '1.0');
define('ZOHO_PAYMENTS_PLUGIN_FILE', __FILE__);
define('ZOHO_PAYMENTS_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('ZOHO_PAYMENTS_PLUGIN_URL', plugin_dir_url(__FILE__));
define('ZOHO_PAYMENTS_PLUGIN_BASENAME', plugin_basename(__FILE__));

final class Zoho_Payments {
    private static ?self $instance = null;
    public Zoho_Payments_OAuth $oauth;
    public Zoho_Payments_API $api;
    public Zoho_Payments_Admin $admin;
    public Zoho_Payments_Webhook $webhook;
    public Zoho_Payments_Block $block;

    public static function get_instance(): self {
        return self::$instance ??= new self();
    }

    private function __construct() {
        foreach (['oauth', 'api', 'admin', 'webhook', 'block'] as $mod) {
            require_once ZOHO_PAYMENTS_PLUGIN_DIR . 'includes/class-zoho-payments-' . $mod . '.php';
        }
        $this->oauth   = new Zoho_Payments_OAuth();
        $this->api     = new Zoho_Payments_API($this->oauth);
        $this->admin   = new Zoho_Payments_Admin($this->oauth, $this->api);
        $this->webhook = new Zoho_Payments_Webhook();
        $this->block   = new Zoho_Payments_Block($this->api);

        add_filter('plugin_action_links_' . ZOHO_PAYMENTS_PLUGIN_BASENAME, [$this, 'add_action_links']);
        add_action('init', [$this, 'register_rewrite_rules']);
    }

    public function register_rewrite_rules(): void {
        add_rewrite_rule('^zoho-payments-callback/?$', 'index.php?zoho_payments_callback=1', 'top');
    }

    public function add_action_links(array $links): array {
        array_unshift($links, '<a href="' . esc_url(admin_url('admin.php?page=zoho-payments-settings')) . '">' . esc_html__('Settings', 'zoho-payments-quickpay') . '</a>');
        return $links;
    }
}

function zoho_payments(): Zoho_Payments {
    return Zoho_Payments::get_instance();
}
zoho_payments();

function zoho_payments_create_db_tables(): void {
    global $wpdb;
    $table   = $wpdb->prefix . 'zoho_payments';
    $charset = $wpdb->get_charset_collate();
    $sql     = "CREATE TABLE {$table} (
        payment_id varchar(100) NOT NULL,
        amount decimal(10,2) NOT NULL,
        description text NOT NULL,
        customer_phone varchar(30) NOT NULL DEFAULT '',
        created_at datetime DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY  (payment_id)
    ) {$charset};";
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql);
}

register_activation_hook(__FILE__, static function () {
    add_rewrite_rule('^zoho-payments-callback/?$', 'index.php?zoho_payments_callback=1', 'top');
    flush_rewrite_rules(false);
    zoho_payments_create_db_tables();
});

register_deactivation_hook(__FILE__, static function () {
    delete_option('zoho_pay_tlock');
    flush_rewrite_rules(false);
});

add_action('admin_init', static function () {
    if (get_option('zoho_payments_db_version') !== ZOHO_PAYMENTS_VERSION) {
        zoho_payments_create_db_tables();
        update_option('zoho_payments_db_version', ZOHO_PAYMENTS_VERSION);
    }
});
