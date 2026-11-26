<?php
if (!defined('ABSPATH')) exit;

class Zoho_Payments_API {
    private Zoho_Payments_OAuth $oauth;

    public function __construct(Zoho_Payments_OAuth $oauth) {
        $this->oauth = $oauth;
    }

    public function get_oauth(): Zoho_Payments_OAuth { return $this->oauth; }

    public function get_base_url(): string {
        $domain    = $this->oauth->get_oauth_domain();
        $subdomain = $this->oauth->is_live_mode() ? 'payments' : 'paymentssandbox';
        return "https://{$subdomain}.{$domain}/api/v1";
    }

    public function create_payment_session($amount, string $currency = 'INR', string $description = '', bool $is_retry = false) {
        $account_id = trim((string)$this->oauth->get_setting('account_id', ''));
        if ($account_id === '') return new WP_Error('missing_account_id', __('Zoho Payments Account ID is not configured.', 'zoho-payments-quickpay'));

        $access_token = $this->oauth->get_access_token($is_retry);
        if (is_wp_error($access_token)) return $access_token;

        $clean_amount = (float)$amount;
        if ($clean_amount <= 0) return new WP_Error('invalid_amount', __('Payment amount must be greater than zero.', 'zoho-payments-quickpay'));

        $clean_desc = trim(sanitize_text_field($description));
        if ($clean_desc === '') return new WP_Error('missing_description', __('Payment description is required.', 'zoho-payments-quickpay'));

        $endpoint = add_query_arg('account_id', sanitize_text_field($account_id), $this->get_base_url() . '/paymentsessions');
        $payload  = [
            'amount'      => ((float)$clean_amount == (int)$clean_amount) ? (int)$clean_amount : round($clean_amount, 2),
            'currency'    => strtoupper(sanitize_text_field($currency ?: 'INR')),
            'description' => $clean_desc,
            'meta_data'   => [['key' => 'Method', 'value' => 'Quick Pay WP']],
        ];

        $res = wp_remote_post($endpoint, [
            'timeout' => 25,
            'headers' => [
                'Authorization' => 'Zoho-oauthtoken ' . $access_token,
                'Content-Type'  => 'application/json',
                'Accept'        => 'application/json',
            ],
            'body'    => wp_json_encode($payload),
        ]);
        if (is_wp_error($res)) return $res;

        $status = (int)wp_remote_retrieve_response_code($res);
        $raw    = wp_remote_retrieve_body($res);
        $data   = json_decode($raw, true);

        if ($status === 401 && !$is_retry) {
            $this->oauth->clear_access_token();
            return $this->create_payment_session($amount, $currency, $description, true);
        }

        if ($status < 200 || $status >= 300 || !is_array($data)) {
            $msg = is_array($data) ? (string)($data['message'] ?? ($data['error_description'] ?? ($data['error'] ?? ''))) : '';
            if ($msg === '') {
                /* translators: %d: HTTP status code */
                $msg = sprintf(__('Zoho Payments API returned HTTP %d.', 'zoho-payments-quickpay'), $status);
            }
            return new WP_Error('session_creation_failed', $msg, ['status_code' => $status]);
        }

        $session_id = $data['payments_session_id']
            ?? ($data['payment_session_id'] ?? ($data['payments_session']['payments_session_id'] ?? ($data['payment_session']['payments_session_id'] ?? '')));

        if (!$session_id) {
            return new WP_Error('missing_session_id', __('Payment session was created, but no session ID was returned.', 'zoho-payments-quickpay'));
        }

        return [
            'payments_session_id' => (string)$session_id,
            'amount'              => $payload['amount'],
            'currency'            => $payload['currency'],
        ];
    }

    public function test_connection(): array {
        $token = $this->oauth->get_access_token();
        if (is_wp_error($token)) return ['success' => false, 'message' => $token->get_error_message()];
        return ['success' => true, 'message' => __('Successfully authenticated with Zoho Payments!', 'zoho-payments-quickpay')];
    }
}
