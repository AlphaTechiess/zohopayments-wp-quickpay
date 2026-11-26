<?php
if (!defined('ABSPATH')) exit;

class Zoho_Payments_Block {
    private Zoho_Payments_API $api;
    private static bool $assets_enqueued = false;

    public function __construct(Zoho_Payments_API $api) {
        $this->api = $api;
        add_action('init', [$this, 'register_assets']);
        add_action('enqueue_block_editor_assets', [$this, 'enqueue_block_editor_assets']);
        add_filter('render_block', [$this, 'filter_core_button_render'], 10, 2);
        add_action('rest_api_init', [$this, 'register_session_routes']);
        add_action('wp_ajax_zoho_payments_create_session', [$this, 'handle_ajax_create_session']);
        add_action('wp_ajax_nopriv_zoho_payments_create_session', [$this, 'handle_ajax_create_session']);
    }

    public function register_assets(): void {
        wp_register_script('zoho-payments-block-editor', ZOHO_PAYMENTS_PLUGIN_URL . 'assets/js/block.min.js', ['wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-i18n', 'wp-hooks', 'wp-compose'], ZOHO_PAYMENTS_VERSION, true);
        wp_register_style('zoho-payments-block-style', ZOHO_PAYMENTS_PLUGIN_URL . 'assets/css/block.min.css', [], ZOHO_PAYMENTS_VERSION);
        wp_register_script('zoho-payments-frontend', ZOHO_PAYMENTS_PLUGIN_URL . 'assets/js/frontend.min.js', ['zoho-payments-widget-sdk'], ZOHO_PAYMENTS_VERSION, true);
    }

    public function enqueue_block_editor_assets(): void {
        wp_enqueue_script('zoho-payments-block-editor');
        wp_enqueue_style('zoho-payments-block-style');
    }

    public function enqueue_frontend_assets(): void {
        if (self::$assets_enqueued) return;
        $oauth    = $this->api->get_oauth();
        $settings = $oauth->get_settings();

        wp_enqueue_script('zoho-payments-widget-sdk', 'https://static.zohocdn.com/zpay/zpay-js/v1/zpayments.js', [], ZOHO_PAYMENTS_VERSION, true);
        wp_enqueue_style('zoho-payments-block-style');
        wp_enqueue_script('zoho-payments-frontend');

        wp_localize_script('zoho-payments-frontend', 'zohoPaymentsConfig', [
            'restUrl'        => esc_url_raw(rest_url('zoho-payments/v1/create-session')),
            'ajaxUrl'        => esc_url_raw(admin_url('admin-ajax.php')),
            'accountId'      => sanitize_text_field((string)($settings['account_id'] ?? '')),
            'checkoutApiKey' => sanitize_text_field((string)($settings['checkout_api_key'] ?? '')),
            'domain'         => $oauth->get_edition(),
            'isTestMode'     => !$oauth->is_live_mode(),
            'i18n'           => [
                'loading'        => __('Loading...', 'zoho-payments-quickpay'),
                'loading_sdk'    => __('Zoho Payments SDK is loading. Please wait a moment...', 'zoho-payments-quickpay'),
                'not_configured' => __('Zoho Payments is not configured.', 'zoho-payments-quickpay'),
                'network_error'  => __('Unable to connect to payment server. Please try again.', 'zoho-payments-quickpay'),
            ],
        ]);
        self::$assets_enqueued = true;
    }

    public function filter_core_button_render(string $block_content, array $block): string {
        $name = $block['blockName'] ?? '';
        $is_core   = ($name === 'core/button');
        $is_legacy = ($name === 'zoho-payments/pay-button');
        if (!$is_core && !$is_legacy) return $block_content;

        $attrs = is_array($block['attrs'] ?? null) ? $block['attrs'] : [];
        if ($is_core && empty($attrs['zohoPayEnabled'])) return $block_content;

        $this->enqueue_frontend_assets();
        $clean_curr   = ($this->api->get_oauth()->get_edition() === 'US') ? 'USD' : 'INR';
        $clean_amount = number_format((float)($attrs['zohoAmount'] ?? ($attrs['amount'] ?? 100)), 2, '.', '');
        $clean_desc   = trim(sanitize_text_field((string)($attrs['zohoDescription'] ?? ($attrs['description'] ?? ''))));
        $clean_url    = trim(esc_url_raw((string)($attrs['zohoRedirectUrl'] ?? ($attrs['redirectUrl'] ?? ''))));
        $sig          = wp_hash($clean_amount . '|' . $clean_curr . '|' . $clean_desc . '|' . $clean_url);

        if ($is_legacy && $block_content === '') {
            $text = !empty($attrs['text']) ? (string)$attrs['text'] : __('Pay Now', 'zoho-payments-quickpay');
            return sprintf('<div class="wp-block-button"><a class="wp-block-button__link wp-element-button zoho-pay-button" role="button" href="#" data-amount="%s" data-currency="%s" data-description="%s" data-redirect="%s" data-sig="%s">%s</a></div>', esc_attr($clean_amount), esc_attr($clean_curr), esc_attr($clean_desc), esc_url($clean_url), esc_attr($sig), esc_html($text));
        }

        if (class_exists('WP_HTML_Tag_Processor')) {
            $tags = new WP_HTML_Tag_Processor($block_content);
            if ($tags->next_tag(['tag_name' => 'a']) || $tags->next_tag(['tag_name' => 'button'])) {
                $tags->add_class('zoho-pay-button');
                $tags->set_attribute('data-amount', $clean_amount);
                $tags->set_attribute('data-currency', $clean_curr);
                $tags->set_attribute('data-description', $clean_desc);
                $tags->set_attribute('data-redirect', $clean_url);
                $tags->set_attribute('data-sig', $sig);
                $tags->set_attribute('role', 'button');
                $tags->set_attribute('href', '#');
                return $tags->get_updated_html();
            }
        }
        return $block_content;
    }

    private function process_session_request($amount, $currency, $description, $redirect_url, $signature) {
        $clean_curr   = ($this->api->get_oauth()->get_edition() === 'US') ? 'USD' : 'INR';
        $clean_amount = number_format((float)$amount, 2, '.', '');
        $clean_desc   = trim(sanitize_text_field((string)$description));
        $clean_url    = trim(esc_url_raw((string)$redirect_url));

        $expected_sig = wp_hash($clean_amount . '|' . $clean_curr . '|' . $clean_desc . '|' . $clean_url);
        if (!hash_equals($expected_sig, (string)$signature)) {
            return new WP_Error('invalid_signature', __('Invalid payment session signature.', 'zoho-payments-quickpay'));
        }
        if ((float)$clean_amount <= 0) return new WP_Error('invalid_amount', __('Payment amount must be greater than zero.', 'zoho-payments-quickpay'));
        if ($clean_desc === '') return new WP_Error('missing_description', __('Payment description is required.', 'zoho-payments-quickpay'));

        $session = $this->api->create_payment_session((float)$clean_amount, $clean_curr, $clean_desc);
        if (is_wp_error($session)) return $session;

        return [
            'success'             => true,
            'payments_session_id' => $session['payments_session_id'],
            'amount'              => $session['amount'],
            'currency'            => $session['currency'],
            'description'         => $clean_desc,
            'redirect_url'        => $clean_url,
        ];
    }

    public function register_session_routes(): void {
        register_rest_route('zoho-payments/v1', '/create-session', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [$this, 'handle_create_session'],
            'permission_callback' => '__return_true',
        ]);
    }

    public function handle_create_session(WP_REST_Request $request): WP_REST_Response {
        $res = $this->process_session_request(
            $request->get_param('amount'),
            $request->get_param('currency'),
            $request->get_param('description'),
            $request->get_param('redirect_url'),
            $request->get_param('sig')
        );
        if (is_wp_error($res)) return new WP_REST_Response(['success' => false, 'message' => $res->get_error_message()], 400);
        return new WP_REST_Response($res, 200);
    }

    public function handle_ajax_create_session(): void {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- Authenticated via tamper-proof wp_hash HMAC signature in process_session_request().
        $res = $this->process_session_request(
            isset($_POST['amount']) ? sanitize_text_field(wp_unslash($_POST['amount'])) : '',
            isset($_POST['currency']) ? sanitize_text_field(wp_unslash($_POST['currency'])) : 'INR',
            isset($_POST['description']) ? sanitize_text_field(wp_unslash($_POST['description'])) : '',
            isset($_POST['redirect_url']) ? esc_url_raw(wp_unslash($_POST['redirect_url'])) : '',
            isset($_POST['sig']) ? sanitize_text_field(wp_unslash($_POST['sig'])) : ''
        );
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        if (is_wp_error($res)) wp_send_json_error(['message' => $res->get_error_message()], 400);
        wp_send_json_success($res, 200);
    }
}
