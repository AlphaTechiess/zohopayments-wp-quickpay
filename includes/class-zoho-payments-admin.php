<?php
if (!defined('ABSPATH')) exit;

class Zoho_Payments_Admin {
    private Zoho_Payments_OAuth $oauth;
    private Zoho_Payments_API $api;

    public function __construct(Zoho_Payments_OAuth $oauth, Zoho_Payments_API $api) {
        $this->oauth = $oauth;
        $this->api   = $api;

        add_action('init', [$this, 'handle_oauth_callback_page']);
        add_action('admin_menu', [$this, 'register_admin_menu']);
        add_action('admin_head', [$this, 'render_menu_icon_styles']);
        add_action('admin_init', [$this, 'handle_admin_actions']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_admin_assets']);
    }

    public function render_menu_icon_styles(): void {
        echo '<style>#adminmenu .toplevel_page_zoho-payments-settings .wp-menu-image img{width:18px;height:auto;padding-top:7px;opacity:1}</style>';
    }

    public function register_admin_menu(): void {
        $icon = ZOHO_PAYMENTS_PLUGIN_URL . 'assets/icon.svg';
        add_menu_page(__('Zoho Payments', 'zoho-payments-quickpay'), __('Zoho Payments', 'zoho-payments-quickpay'), 'manage_options', 'zoho-payments-settings', [$this, 'render_settings_page'], $icon, 56);
        add_submenu_page('zoho-payments-settings', __('Settings', 'zoho-payments-quickpay'), __('Settings', 'zoho-payments-quickpay'), 'manage_options', 'zoho-payments-settings', [$this, 'render_settings_page']);
        add_submenu_page('zoho-payments-settings', __('Payments', 'zoho-payments-quickpay'), __('Payments', 'zoho-payments-quickpay'), 'manage_options', 'zoho-payments-list', [$this, 'render_payments_page']);
    }

    public function enqueue_admin_assets(string $hook): void {
        if (strpos($hook, 'zoho-payments') === false) return;
        wp_enqueue_style('zoho-payments-admin-css', ZOHO_PAYMENTS_PLUGIN_URL . 'assets/css/admin.min.css', [], ZOHO_PAYMENTS_VERSION);
        wp_enqueue_script('zoho-payments-admin-js', ZOHO_PAYMENTS_PLUGIN_URL . 'assets/js/admin.min.js', [], ZOHO_PAYMENTS_VERSION, true);
    }

    public function handle_admin_actions(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Routing admin page actions; each action verifies its own nonce.
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        if ($page !== 'zoho-payments-settings' || !current_user_can('manage_options')) return;

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Action router; nonces verified in each branch below.
        $action = isset($_GET['action']) ? sanitize_key(wp_unslash($_GET['action'])) : '';

        if ($action === 'connect') {
            check_admin_referer('zoho_payments_connect');
            $auth_url = $this->oauth->get_authorization_url();
            if (is_wp_error($auth_url)) wp_die(esc_html($auth_url->get_error_message()));
            add_filter('allowed_redirect_hosts', static function (array $hosts): array {
                $hosts[] = 'accounts.zoho.in';
                $hosts[] = 'accounts.zoho.com';
                return $hosts;
            });
            wp_safe_redirect($auth_url);
            exit;
        }

        if ($action === 'disconnect') {
            check_admin_referer('zoho_payments_disconnect');
            $this->oauth->disconnect();
            wp_safe_redirect(add_query_arg(['page' => 'zoho-payments-settings', 'message' => 'disconnected'], admin_url('admin.php')));
            exit;
        }

        if ($action === 'test_connection') {
            check_admin_referer('zoho_payments_test');
            $res = $this->api->test_connection();
            wp_safe_redirect(add_query_arg([
                'page'       => 'zoho-payments-settings',
                'message'    => $res['success'] ? 'test_success' : 'test_failed',
                'error_text' => $res['success'] ? '' : rawurlencode($res['message']),
            ], admin_url('admin.php')));
            exit;
        }

        if (isset($_POST['zoho_payments_save'])) {
            check_admin_referer('zoho_payments_settings_action', 'zoho_payments_settings_nonce');
            $this->save_settings();
            wp_safe_redirect(add_query_arg(['page' => 'zoho-payments-settings', 'message' => 'saved'], admin_url('admin.php')));
            exit;
        }
    }

    public function handle_oauth_callback_page(): void {
        $uri = isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- OAuth 2.0 callback verified via cryptographic state transient below.
        $is_cb = (strpos($uri, '/zoho-payments-callback') !== false) || isset($_GET['zoho_payments_callback']);
        if (!$is_cb) return;

        if (!current_user_can('manage_options')) {
            $this->render_callback_screen(false, __('Administrator login is required to complete OAuth authorization.', 'zoho-payments-quickpay'));
            exit;
        }

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Verified via one-time cryptographic state transient.
        $error = isset($_GET['error']) ? sanitize_text_field(wp_unslash($_GET['error'])) : '';
        $state = isset($_GET['state']) ? sanitize_text_field(wp_unslash($_GET['state'])) : '';
        $code  = isset($_GET['code']) ? sanitize_text_field(wp_unslash($_GET['code'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        if ($error !== '') {
            /* translators: %s: error code from Zoho */
            $this->render_callback_screen(false, sprintf(__('Zoho authorization returned an error: %s', 'zoho-payments-quickpay'), $error));
            exit;
        }

        $verified = $this->oauth->verify_state($state);
        if (is_wp_error($verified)) {
            $this->render_callback_screen(false, $verified->get_error_message());
            exit;
        }

        if ($code === '') {
            $this->render_callback_screen(false, __('No authorization code was received from Zoho.', 'zoho-payments-quickpay'));
            exit;
        }

        $res = $this->oauth->handle_authorization_code($code);
        if (is_wp_error($res)) $this->render_callback_screen(false, $res->get_error_message());
        else $this->render_callback_screen(true, __('Your Zoho Payments account has been authorized and connected!', 'zoho-payments-quickpay'));
        exit;
    }

    private function render_callback_screen(bool $ok, string $msg): void {
        $url   = admin_url('admin.php?page=zoho-payments-settings' . ($ok ? '&message=connected' : ''));
        $title = $ok ? __('Zoho Payments Authorized', 'zoho-payments-quickpay') : __('Authorization Failed', 'zoho-payments-quickpay');
        status_header($ok ? 200 : 400);
        nocache_headers();
        echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . ($ok ? '<meta http-equiv="refresh" content="3;url=' . esc_url($url) . '">' : '')
            . '<title>' . esc_html($title) . '</title>'
            . '<style>body{margin:0;background:#f0f2f5;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;display:flex;align-items:center;justify-content:center;min-height:100vh}.c{max-width:460px;width:90%;background:#fff;border-radius:12px;padding:36px;text-align:center;box-shadow:0 4px 20px rgba(0,0,0,.08)}.i{width:56px;height:56px;border-radius:50%;background:' . ($ok ? '#16a34a' : '#dc2626') . ';color:#fff;font-size:32px;line-height:56px;margin:0 auto 16px;font-weight:700}a{display:inline-block;margin-top:18px;padding:10px 22px;background:#0d6efd;color:#fff;text-decoration:none;border-radius:6px;font-weight:600}</style></head>'
            . '<body><div class="c"><div class="i">' . ($ok ? '✓' : '×') . '</div><h2>' . esc_html($title) . '</h2><p style="color:#50575e">' . esc_html($msg) . '</p><a href="' . esc_url($url) . '">' . esc_html__('Back to Settings', 'zoho-payments-quickpay') . '</a></div></body></html>';
    }

    private function save_settings(): void {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce already verified in handle_admin_actions().
        $cur = $this->oauth->get_settings();
        $ed  = (isset($_POST['edition']) && sanitize_text_field(wp_unslash($_POST['edition'])) === 'US') ? 'US' : 'IN';
        $m   = !empty($_POST['enable_sandbox']) ? 'sandbox' : 'live';
        $aid = isset($_POST['account_id']) ? sanitize_text_field(wp_unslash($_POST['account_id'])) : '';
        $cid = isset($_POST['client_id']) ? sanitize_text_field(wp_unslash($_POST['client_id'])) : '';
        $cs  = isset($_POST['client_secret']) ? sanitize_text_field(wp_unslash($_POST['client_secret'])) : '';
        $ak  = isset($_POST['checkout_api_key']) ? sanitize_text_field(wp_unslash($_POST['checkout_api_key'])) : '';
        $wk  = isset($_POST['webhook_signing_key']) ? sanitize_text_field(wp_unslash($_POST['webhook_signing_key'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        if ($cur['mode'] !== $m || $cur['account_id'] !== $aid || $cur['client_id'] !== $cid || $cur['edition'] !== $ed) {
            $this->oauth->clear_access_token();
        }
        $cur['edition']             = $ed;
        $cur['mode']                = $m;
        $cur['account_id']          = $aid;
        $cur['client_id']           = $cid;
        $cur['client_secret']       = $cs;
        $cur['checkout_api_key']    = $ak;
        $cur['webhook_signing_key'] = $wk;
        $this->oauth->update_settings($cur);
    }

    public function render_settings_page(): void {
        $s            = $this->oauth->get_settings();
        $is_connected = !empty($s['is_connected']) && !empty($s['refresh_token']);
        $redirect_uri = $this->oauth->get_redirect_uri();
        $webhook_url  = Zoho_Payments_Webhook::get_webhook_url();

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Admin redirect status query params.
        $msg = isset($_GET['message']) ? sanitize_key(wp_unslash($_GET['message'])) : '';
        $err = isset($_GET['error_text']) ? sanitize_text_field(wp_unslash($_GET['error_text'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        ?>
        <div class="wrap zqp-wrap">
            <div class="zqp-header">
                <h1><?php esc_html_e('Zoho Payments Quick Pay — Settings', 'zoho-payments-quickpay'); ?></h1>
                <span class="zqp-badge <?php echo esc_attr($s['mode']); ?>"><?php echo $s['mode'] === 'live' ? esc_html__('● Live Mode', 'zoho-payments-quickpay') : esc_html__('○ Sandbox Mode', 'zoho-payments-quickpay'); ?></span>
            </div>
            <?php if ($msg === 'saved') : ?><div class="notice notice-success is-dismissible"><p><?php esc_html_e('Settings saved successfully.', 'zoho-payments-quickpay'); ?></p></div><?php endif; ?>
            <?php if ($msg === 'connected') : ?><div class="notice notice-success is-dismissible"><p><?php esc_html_e('Zoho Payments connected successfully!', 'zoho-payments-quickpay'); ?></p></div><?php endif; ?>
            <?php if ($msg === 'disconnected') : ?><div class="notice notice-info is-dismissible"><p><?php esc_html_e('Zoho Payments disconnected.', 'zoho-payments-quickpay'); ?></p></div><?php endif; ?>
            <?php if ($msg === 'test_success') : ?><div class="notice notice-success is-dismissible"><p><?php esc_html_e('Connection test succeeded!', 'zoho-payments-quickpay'); ?></p></div><?php endif; ?>
            <?php if ($msg === 'test_failed') : ?><div class="notice notice-error is-dismissible"><p><?php echo esc_html($err ?: __('Connection test failed.', 'zoho-payments-quickpay')); ?></p></div><?php endif; ?>

            <div class="zqp-card">
                <form method="post" action="">
                    <?php wp_nonce_field('zoho_payments_settings_action', 'zoho_payments_settings_nonce'); ?>
                    <table class="form-table" role="presentation">
                        <tr>
                            <th><?php esc_html_e('Edition', 'zoho-payments-quickpay'); ?> <span style="color:#d63638">*</span></th>
                            <td>
                                <div class="zqp-ed-wrap" id="zqp-ed-wrap">
                                    <button type="button" class="zqp-ed-card <?php echo $s['edition'] === 'IN' ? 'is-active' : ''; ?>" data-edition="IN" aria-pressed="<?php echo $s['edition'] === 'IN' ? 'true' : 'false'; ?>">
                                        <span class="zqp-flag" aria-hidden="true">🇮🇳</span>
                                        <span><?php esc_html_e('India', 'zoho-payments-quickpay'); ?></span>
                                    </button>
                                    <button type="button" class="zqp-ed-card <?php echo $s['edition'] === 'US' ? 'is-active' : ''; ?>" data-edition="US" aria-pressed="<?php echo $s['edition'] === 'US' ? 'true' : 'false'; ?>">
                                        <span class="zqp-flag" aria-hidden="true">🇺🇸</span>
                                        <span><?php esc_html_e('United States', 'zoho-payments-quickpay'); ?></span>
                                    </button>
                                </div>
                                <input type="hidden" name="edition" id="zqp-edition-input" value="<?php echo esc_attr($s['edition']); ?>" />
                                <p class="description"><?php esc_html_e('Choose India if your Zoho account is on zoho.in, or United States if it is on zoho.com.', 'zoho-payments-quickpay'); ?></p>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="zqp-sandbox-toggle"><?php esc_html_e('Enable Sandbox', 'zoho-payments-quickpay'); ?></label></th>
                            <td>
                                <label class="zqp-toggle">
                                    <input type="checkbox" id="zqp-sandbox-toggle" name="enable_sandbox" value="1" <?php checked($s['mode'], 'sandbox'); ?> />
                                    <span class="zqp-toggle-slider" aria-hidden="true"></span>
                                </label>
                            </td>
                        </tr>
                        <tr><th><?php esc_html_e('Account ID', 'zoho-payments-quickpay'); ?></th><td><input type="text" class="regular-text" name="account_id" value="<?php echo esc_attr($s['account_id']); ?>" /></td></tr>
                        <tr><th><?php esc_html_e('OAuth Client ID', 'zoho-payments-quickpay'); ?></th><td><input type="text" class="regular-text" name="client_id" value="<?php echo esc_attr($s['client_id']); ?>" /><p class="description"><a href="<?php echo esc_url($this->oauth->get_api_console_url()); ?>" target="_blank" rel="noopener"><?php esc_html_e('Create Zoho ORG Client →', 'zoho-payments-quickpay'); ?></a></p></td></tr>
                        <tr><th><?php esc_html_e('OAuth Client Secret', 'zoho-payments-quickpay'); ?></th><td><input type="password" class="regular-text" name="client_secret" value="<?php echo esc_attr($s['client_secret']); ?>" /></td></tr>
                        <tr><th><?php esc_html_e('Checkout API Key', 'zoho-payments-quickpay'); ?></th><td><input type="password" class="regular-text" name="checkout_api_key" value="<?php echo esc_attr($s['checkout_api_key']); ?>" /></td></tr>
                        <tr><th><?php esc_html_e('Webhook Signing Key', 'zoho-payments-quickpay'); ?></th><td><input type="password" class="regular-text" name="webhook_signing_key" value="<?php echo esc_attr($s['webhook_signing_key']); ?>" /></td></tr>
                        <tr>
                            <th><?php esc_html_e('Authorized Redirect URI', 'zoho-payments-quickpay'); ?></th>
                            <td><div class="zqp-copy-row"><code><?php echo esc_html($redirect_uri); ?></code><button type="button" class="zqp-copy-btn" data-copy="<?php echo esc_attr($redirect_uri); ?>" aria-label="<?php esc_attr_e('Copy Authorized Redirect URI', 'zoho-payments-quickpay'); ?>" title="<?php esc_attr_e('Copy', 'zoho-payments-quickpay'); ?>"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"></rect><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path></svg></button></div></td>
                        </tr>
                        <tr>
                            <th><?php esc_html_e('Webhook URL', 'zoho-payments-quickpay'); ?></th>
                            <td><div class="zqp-copy-row"><code><?php echo esc_html($webhook_url); ?></code><button type="button" class="zqp-copy-btn" data-copy="<?php echo esc_attr($webhook_url); ?>" aria-label="<?php esc_attr_e('Copy Webhook URL', 'zoho-payments-quickpay'); ?>" title="<?php esc_attr_e('Copy', 'zoho-payments-quickpay'); ?>"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"></rect><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path></svg></button></div></td>
                        </tr>
                        <tr>
                            <th><?php esc_html_e('OAuth Connection', 'zoho-payments-quickpay'); ?></th>
                            <td>
                                <span class="zqp-badge <?php echo $is_connected ? 'live' : 'off'; ?>"><?php echo $is_connected ? esc_html__('Connected', 'zoho-payments-quickpay') : esc_html__('Not Connected', 'zoho-payments-quickpay'); ?></span>
                                <p style="margin-top:10px">
                                    <a class="button button-primary" href="<?php echo esc_url(wp_nonce_url(admin_url('admin.php?page=zoho-payments-settings&action=connect'), 'zoho_payments_connect')); ?>"><?php echo $is_connected ? esc_html__('Reconnect OAuth', 'zoho-payments-quickpay') : esc_html__('Connect Zoho OAuth', 'zoho-payments-quickpay'); ?></a>
                                    <?php if ($is_connected) : ?>
                                        <a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin.php?page=zoho-payments-settings&action=test_connection'), 'zoho_payments_test')); ?>"><?php esc_html_e('Test Connection', 'zoho-payments-quickpay'); ?></a>
                                        <a class="button button-link-delete" href="<?php echo esc_url(wp_nonce_url(admin_url('admin.php?page=zoho-payments-settings&action=disconnect'), 'zoho_payments_disconnect')); ?>"><?php esc_html_e('Disconnect', 'zoho-payments-quickpay'); ?></a>
                                    <?php endif; ?>
                                </p>
                            </td>
                        </tr>
                    </table>
                    <p class="submit"><button type="submit" name="zoho_payments_save" class="button button-primary"><?php esc_html_e('Save Settings', 'zoho-payments-quickpay'); ?></button></p>
                </form>
            </div>
        </div>
        <?php
    }

    public function render_payments_page(): void {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin payment log table.
        $rows = $wpdb->get_results("SELECT payment_id, amount, description, customer_phone, created_at FROM {$wpdb->prefix}zoho_payments ORDER BY created_at DESC LIMIT 100");
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Zoho Quick Pay — Payments', 'zoho-payments-quickpay'); ?></h1>
            <table class="widefat striped" style="margin-top:14px">
                <thead><tr><th><?php esc_html_e('Payment ID', 'zoho-payments-quickpay'); ?></th><th><?php esc_html_e('Amount', 'zoho-payments-quickpay'); ?></th><th><?php esc_html_e('Description', 'zoho-payments-quickpay'); ?></th><th><?php esc_html_e('Phone', 'zoho-payments-quickpay'); ?></th><th><?php esc_html_e('Date', 'zoho-payments-quickpay'); ?></th></tr></thead>
                <tbody>
                <?php if (empty($rows)) : ?>
                    <tr><td colspan="5"><?php esc_html_e('No Quick Pay payments recorded yet.', 'zoho-payments-quickpay'); ?></td></tr>
                <?php else : foreach ($rows as $r) : ?>
                    <tr>
                        <td><code><?php echo esc_html($r->payment_id); ?></code></td>
                        <td><?php echo esc_html(number_format((float)$r->amount, 2)); ?></td>
                        <td><?php echo esc_html($r->description); ?></td>
                        <td><?php echo esc_html($r->customer_phone); ?></td>
                        <td><?php echo esc_html($r->created_at); ?></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
        <?php
    }
}
