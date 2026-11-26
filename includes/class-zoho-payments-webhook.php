<?php
if (!defined('ABSPATH')) exit;

class Zoho_Payments_Webhook {
    public const REST_NAMESPACE = 'zoho-payments/v1';
    public const REST_ROUTE     = '/webhook';

    public function __construct() {
        add_action('rest_api_init', [$this, 'register_routes']);
    }

    public function register_routes(): void {
        register_rest_route(self::REST_NAMESPACE, self::REST_ROUTE, [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [$this, 'handle_webhook'],
            'permission_callback' => '__return_true',
        ]);
    }

    public static function get_webhook_url(): string {
        return rest_url(self::REST_NAMESPACE . self::REST_ROUTE);
    }

    public function handle_webhook(WP_REST_Request $request): WP_REST_Response {
        $raw_body = (string)$request->get_body();
        $sig      = (string)($request->get_header('x-zoho-webhook-signature') ?: $request->get_header('X-Zoho-Webhook-Signature'));
        $settings = get_option(Zoho_Payments_OAuth::OPTION_KEY, []);
        $key      = trim((string)($settings['webhook_signing_key'] ?? ''));

        if ($key === '') return new WP_REST_Response(['status' => 'error', 'message' => 'Webhook signing key is not configured.'], 500);
        if (!$this->verify_signature($raw_body, $sig, $key)) return new WP_REST_Response(['status' => 'error', 'message' => 'Invalid webhook signature.'], 401);

        $payload = json_decode($raw_body, true);
        if (!is_array($payload)) return new WP_REST_Response(['status' => 'error', 'message' => 'Invalid JSON payload.'], 400);

        if (!$this->is_quick_pay_transaction($payload)) {
            return new WP_REST_Response(['status' => 'ok', 'message' => 'Ignored: Transaction not initiated by Quick Pay WP.'], 200);
        }
        if (!$this->is_payment_success($payload)) {
            return new WP_REST_Response(['status' => 'ok', 'message' => 'Ignored: Only successful payments are recorded.'], 200);
        }

        $payment_data = $this->extract_payment_details($payload);
        if ($payment_data['payment_id'] === '' || $payment_data['amount'] <= 0) {
            return new WP_REST_Response(['status' => 'ok', 'message' => 'Ignored: Incomplete payment data.'], 200);
        }

        $this->record_successful_payment($payment_data);
        return new WP_REST_Response(['status' => 'ok', 'message' => 'Payment recorded successfully.'], 200);
    }

    private function is_quick_pay_transaction(array $payload): bool {
        $payment = $payload['event_object']['payment'] ?? ($payload['data']['payment'] ?? ($payload['payment'] ?? []));
        $meta    = is_array($payment['meta_data'] ?? null) ? $payment['meta_data'] : ($payload['meta_data'] ?? []);
        if (is_array($meta)) {
            foreach ($meta as $item) {
                if (is_array($item) && isset($item['key'], $item['value']) && strcasecmp((string)$item['key'], 'Method') === 0 && strcasecmp((string)$item['value'], 'Quick Pay WP') === 0) {
                    return true;
                }
            }
        }
        return false;
    }

    private function is_payment_success(array $payload): bool {
        $event = strtolower((string)($payload['event_type'] ?? ($payload['event'] ?? '')));
        if (strpos($event, 'succeed') !== false || strpos($event, 'success') !== false) return true;
        $st = strtolower(trim((string)($payload['event_object']['payment']['status'] ?? ($payload['status'] ?? ''))));
        return in_array($st, ['success', 'succeeded', 'paid', 'completed'], true);
    }

    private function extract_payment_details(array $payload): array {
        $p        = is_array($payload['event_object']['payment'] ?? null) ? $payload['event_object']['payment'] : (is_array($payload['payment'] ?? null) ? $payload['payment'] : []);
        $pid      = (string)($p['payment_id'] ?? ($p['id'] ?? ($payload['payment_id'] ?? '')));
        $amount   = (float)($p['amount'] ?? ($payload['amount'] ?? 0));
        $desc     = (string)($p['description'] ?? ($payload['description'] ?? ''));
        $rawPhone = trim((string)($p['phone'] ?? ($p['customer']['phone'] ?? ($payload['phone'] ?? ''))));
        $dialing  = (!empty($p['dialing_code']) && $rawPhone !== '' && strpos($rawPhone, '+') === false) ? trim((string)$p['dialing_code']) . ' ' : '';

        return [
            'payment_id'     => sanitize_text_field($pid),
            'amount'         => $amount,
            'description'    => sanitize_text_field($desc),
            'customer_phone' => sanitize_text_field($dialing . $rawPhone),
        ];
    }

    private function record_successful_payment(array $data): void {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin payment log table.
        $inserted = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->prefix}zoho_payments (payment_id, amount, description, customer_phone, created_at) VALUES (%s, %f, %s, %s, %s)", $data['payment_id'], $data['amount'], $data['description'], $data['customer_phone'], current_time('mysql')));
        if ($inserted === false && function_exists('zoho_payments_create_db_tables')) {
            zoho_payments_create_db_tables();
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin payment log table.
            $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->prefix}zoho_payments (payment_id, amount, description, customer_phone, created_at) VALUES (%s, %f, %s, %s, %s)", $data['payment_id'], $data['amount'], $data['description'], $data['customer_phone'], current_time('mysql')));
        }
    }

    public function verify_signature(string $raw_body, string $sig_header, string $signing_key): bool {
        if ($raw_body === '' || $sig_header === '' || $signing_key === '') return false;
        $ts = $sig = '';
        foreach (explode(',', $sig_header) as $part) {
            $kv = explode('=', trim($part), 2);
            if (count($kv) === 2) {
                $k = trim($kv[0]);
                if ($k === 't') $ts = trim($kv[1]);
                elseif ($k === 'v' || $k === 'v1') $sig = trim($kv[1]);
            }
        }
        if ($ts === '' || $sig === '') return false;
        $tsSec = strlen($ts) > 11 ? (int)($ts / 1000) : (int)$ts;
        if (abs(time() - $tsSec) > 900) return false;
        return hash_equals(strtolower(hash_hmac('sha256', $ts . '.' . $raw_body, $signing_key)), strtolower($sig));
    }
}
