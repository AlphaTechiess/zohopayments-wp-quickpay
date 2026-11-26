<?php
if (!defined('ABSPATH')) exit;

class Zoho_Payments_OAuth {
    public const OPTION_KEY = 'zoho_payments_settings';
    public const LOCK_KEY   = 'zoho_pay_tlock';

    private ?array $cached_settings = null;
    private ?string $cached_access_token = null;

    public function get_settings(): array {
        if ($this->cached_settings !== null) return $this->cached_settings;
        $defaults = [
            'edition'             => 'IN',
            'mode'                => 'sandbox',
            'account_id'          => '',
            'client_id'           => '',
            'client_secret'       => '',
            'checkout_api_key'    => '',
            'webhook_signing_key' => '',
            'refresh_token'       => '',
            'is_connected'        => false,
            'connected_at'        => 0,
            'connected_mode'      => '',
        ];
        $saved = get_option(self::OPTION_KEY, []);
        return $this->cached_settings = wp_parse_args(is_array($saved) ? $saved : [], $defaults);
    }

    public function update_settings(array $settings): bool {
        $this->cached_settings = $settings;
        return update_option(self::OPTION_KEY, $settings, false);
    }

    public function get_setting(string $key, $default = '') {
        $s = $this->get_settings();
        return $s[$key] ?? $default;
    }

    public function get_edition(): string { return $this->get_setting('edition', 'IN') === 'US' ? 'US' : 'IN'; }
    public function get_oauth_domain(): string { return $this->get_edition() === 'US' ? 'zoho.com' : 'zoho.in'; }
    public function get_auth_url(): string { return 'https://accounts.' . $this->get_oauth_domain() . '/oauth/v2/org/auth'; }
    public function get_token_url(): string { return 'https://accounts.' . $this->get_oauth_domain() . '/oauth/v2/token'; }
    public function get_api_console_url(): string { return 'https://api-console.zoho.com/add?client_type=ORG'; }
    public function is_live_mode(): bool { return $this->get_setting('mode', 'sandbox') === 'live'; }
    public function get_redirect_uri(): string { return home_url('/zoho-payments-callback/'); }

    private function token_transient_key(): string {
        $s = $this->get_settings();
        return 'zoho_pay_token_' . md5(($s['account_id'] ?? '') . '_' . ($s['mode'] ?? 'sandbox') . '_' . $this->get_edition());
    }

    private function encrypt_token(string $plain): string {
        if ($plain === '') return '';
        $key = hash('sha256', wp_salt('auth'), true);
        $iv  = function_exists('random_bytes') ? random_bytes(16) : openssl_random_pseudo_bytes(16);
        $enc = openssl_encrypt($plain, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
        return $enc === false ? '' : 'zqp1:' . base64_encode($iv . $enc);
    }

    private function decrypt_token(string $val): string {
        if ($val === '') return '';
        if (strpos($val, 'zqp1:') !== 0) return trim($val); // Backward-compatible plaintext read
        $raw = base64_decode(substr($val, 5), true);
        if ($raw === false || strlen($raw) < 17) return '';
        $dec = openssl_decrypt(substr($raw, 16), 'aes-256-cbc', hash('sha256', wp_salt('auth'), true), OPENSSL_RAW_DATA, substr($raw, 0, 16));
        return $dec === false ? '' : trim((string)$dec);
    }

    public function get_authorization_url() {
        $s = $this->get_settings();
        if (empty($s['client_id'])) return new WP_Error('missing_client_id', __('Client ID is required to initiate OAuth.', 'zoho-payments-quickpay'));
        if (empty($s['account_id'])) return new WP_Error('missing_account_id', __('Zoho Payments Account ID is required to initiate OAuth.', 'zoho-payments-quickpay'));

        $state = wp_generate_password(32, false, false);
        set_transient('zoho_pay_oauth_state_' . $state, [
            'user_id' => get_current_user_id(),
            'mode'    => $this->get_setting('mode', 'sandbox'),
            'edition' => $this->get_edition(),
        ], 15 * MINUTE_IN_SECONDS);

        $is_live = $this->is_live_mode();
        $scope   = $is_live ? 'ZohoPay.payments.CREATE,ZohoPay.payments.READ' : 'ZohoPaySandbox.payments.CREATE,ZohoPaySandbox.payments.READ';
        $soid    = ($is_live ? 'zohopay.' : 'zohopaysandbox.') . sanitize_text_field($s['account_id']);

        $params = [
            'scope'         => $scope,
            'client_id'     => sanitize_text_field($s['client_id']),
            'soid'          => $soid,
            'state'         => $state,
            'response_type' => 'code',
            'redirect_uri'  => $this->get_redirect_uri(),
            'access_type'   => 'offline',
            'prompt'        => 'consent',
        ];
        return $this->get_auth_url() . '?' . str_replace('%2C', ',', http_build_query($params, '', '&', PHP_QUERY_RFC3986));
    }

    public function verify_state(string $state) {
        if ($state === '') return new WP_Error('invalid_state', __('Missing OAuth state parameter.', 'zoho-payments-quickpay'));
        $ctx = get_transient('zoho_pay_oauth_state_' . $state);
        delete_transient('zoho_pay_oauth_state_' . $state);
        if (!is_array($ctx) || !is_user_logged_in() || get_current_user_id() !== (int)($ctx['user_id'] ?? 0)) {
            return new WP_Error('invalid_state', __('OAuth state is invalid or expired. Please reconnect.', 'zoho-payments-quickpay'));
        }
        return $ctx;
    }

    public function handle_authorization_code(string $code) {
        $s = $this->get_settings();
        if (empty($s['client_id']) || empty($s['client_secret'])) {
            return new WP_Error('missing_credentials', __('Client ID and Client Secret are required.', 'zoho-payments-quickpay'));
        }

        $res = wp_remote_post($this->get_token_url(), [
            'timeout' => 25,
            'headers' => ['Accept' => 'application/json'],
            'body'    => [
                'code'          => sanitize_text_field($code),
                'client_id'     => sanitize_text_field($s['client_id']),
                'client_secret' => sanitize_text_field($s['client_secret']),
                'redirect_uri'  => $this->get_redirect_uri(),
                'grant_type'    => 'authorization_code',
            ],
        ]);
        if (is_wp_error($res)) return $res;

        $codeHttp = (int)wp_remote_retrieve_response_code($res);
        $data     = json_decode(wp_remote_retrieve_body($res), true);
        if ($codeHttp !== 200 || !is_array($data) || isset($data['error'])) {
            return new WP_Error('oauth_exchange_failed', (string)($data['error'] ?? __('Failed to exchange authorization code.', 'zoho-payments-quickpay')));
        }
        if (empty($data['refresh_token'])) {
            return new WP_Error('no_refresh_token', __('No refresh token received from Zoho. Please re-authorize with offline access.', 'zoho-payments-quickpay'));
        }

        $s['refresh_token']  = $this->encrypt_token(sanitize_text_field((string)$data['refresh_token']));
        $s['is_connected']   = true;
        $s['connected_at']   = time();
        $s['connected_mode'] = $s['mode'];
        $this->update_settings($s);

        if (!empty($data['access_token'])) {
            $this->cache_access_token(sanitize_text_field((string)$data['access_token']), (int)($data['expires_in'] ?? 3600));
        }
        return true;
    }

    public function get_access_token(bool $force_refresh = false) {
        if (!$force_refresh && $this->cached_access_token !== null) return $this->cached_access_token;

        $s       = $this->get_settings();
        $refresh = $this->decrypt_token((string)($s['refresh_token'] ?? ''));
        if ($refresh === '') {
            return new WP_Error('not_connected', __('Zoho Payments is not connected. Please authorize under Zoho Payments Settings.', 'zoho-payments-quickpay'));
        }

        $tKey = $this->token_transient_key();
        if (!$force_refresh) {
            $cached = get_transient($tKey);
            if (is_string($cached) && $cached !== '') return $this->cached_access_token = $cached;
        }

        $hasLock = add_option(self::LOCK_KEY, time(), '', 'no');
        if (!$hasLock) {
            for ($i = 0; $i < 5; $i++) {
                usleep(400000);
                $fresh = get_transient($tKey);
                if (is_string($fresh) && $fresh !== '') return $this->cached_access_token = $fresh;
            }
            $lockAt = (int)get_option(self::LOCK_KEY, 0);
            if ($lockAt === 0 || (time() - $lockAt) > 30) {
                delete_option(self::LOCK_KEY);
                $hasLock = add_option(self::LOCK_KEY, time(), '', 'no');
            }
        }

        try {
            $res = wp_remote_post($this->get_token_url(), [
                'timeout' => 20,
                'headers' => ['Accept' => 'application/json'],
                'body'    => [
                    'refresh_token' => $refresh,
                    'client_id'     => $s['client_id'],
                    'client_secret' => $s['client_secret'],
                    'grant_type'    => 'refresh_token',
                ],
            ]);
            if (is_wp_error($res)) return $res;

            $codeHttp = (int)wp_remote_retrieve_response_code($res);
            $data     = json_decode(wp_remote_retrieve_body($res), true);
            if ($codeHttp !== 200 || !is_array($data) || empty($data['access_token'])) {
                return new WP_Error('token_refresh_failed', (string)($data['error'] ?? __('Unable to refresh Zoho Payments access token.', 'zoho-payments-quickpay')));
            }

            $token = sanitize_text_field((string)$data['access_token']);
            $this->cache_access_token($token, (int)($data['expires_in'] ?? 3600));
            return $token;
        } finally {
            if ($hasLock) delete_option(self::LOCK_KEY);
        }
    }

    public function cache_access_token(string $access_token, int $expires_in = 3600): void {
        $ttl = max(60, ($expires_in > 0 ? $expires_in : 3600) - 300);
        set_transient($this->token_transient_key(), $access_token, $ttl);
        $this->cached_access_token = $access_token;
    }

    public function clear_access_token(): void {
        delete_transient($this->token_transient_key());
        $this->cached_access_token = null;
    }

    public function disconnect(): void {
        $s = $this->get_settings();
        $this->clear_access_token();
        delete_option(self::LOCK_KEY);
        $s['refresh_token']  = '';
        $s['is_connected']   = false;
        $s['connected_at']   = 0;
        $s['connected_mode'] = '';
        $this->update_settings($s);
    }
}
