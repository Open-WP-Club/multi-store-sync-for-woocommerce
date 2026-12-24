<?php
/**
 * Store Health Check
 * Daily automated health checks for all configured stores
 *
 * @package WC_Multi_Store_Sync
 */

if (!defined('ABSPATH')) {
    exit;
}

class WC_Multi_Store_Health_Check {

    /**
     * Consecutive failures threshold for alert
     */
    const int FAILURE_THRESHOLD = 3;

    /**
     * Initialize health check
     */
    public function __construct() {
        // Schedule daily health check
        add_action('init', $this->schedule_health_check(...));

        // Hook for health check execution
        add_action('wc_multi_store_health_check', $this->run_health_check(...));

        // AJAX endpoint for manual health check
        add_action('wp_ajax_wc_mss_run_health_check', $this->ajax_run_health_check(...));

        // Hook for single store health check
        add_action('wp_ajax_wc_mss_check_single_store', $this->ajax_check_single_store(...));

        add_action('wp_ajax_wc_mss_store_diagnostic', $this->ajax_store_diagnostic(...));

        // AJAX endpoint for testing WP Application Password credentials
        add_action('wp_ajax_wc_mss_test_app_password', $this->ajax_test_app_password(...));

        // AS action fired when a store is added or updated
        add_action('wc_multi_store_health_check_single', $this->check_and_update_store(...));
    }

    /**
     * Schedule daily health check
     */
    public function schedule_health_check(): void {
        if (!WC_Multi_Store_Action_Scheduler_Manager::is_available()) {
            return;
        }

        $hook = 'wc_multi_store_health_check';
        $group = WC_Multi_Store_Action_Scheduler_Manager::ACTION_GROUP;

        if (!as_next_scheduled_action($hook, [], $group)) {
            as_schedule_recurring_action(time(), DAY_IN_SECONDS, $hook, [], $group);
        }
    }

    /**
     * Unschedule health check (on deactivation)
     */
    public static function unschedule_health_check(): void {
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions(
                'wc_multi_store_health_check',
                [],
                WC_Multi_Store_Action_Scheduler_Manager::ACTION_GROUP
            );
        }
    }

    /**
     * Run health check on all stores
     *
     * @return array Health check results
     */
    public function run_health_check(): array {
        $stores = WC_Multi_Store_Settings::get_stores();
        $results = [];

        foreach ($stores as $store_url => $store_config) {
            $result = $this->check_store_health($store_url, $store_config);
            $results[$store_url] = $result;

            // Update store health status
            $this->update_store_health_status($store_url, $result);

            // Track failures and send alerts if threshold exceeded
            $this->track_failures($store_url, $result);

            // Log if there's an issue
            if (!$result['healthy']) {
                WC_Multi_Store_Logger::write(sprintf(
                    'Health check failed for store: %s - %s',
                    $store_url,
                    $result['message']
                ), 'warning');
            }
        }

        // Save overall health check results
        update_option('wc_mss_last_health_check', [
            'timestamp' => current_time('mysql'),
            'results' => $results,
        ]);

        return $results;
    }

    /**
     * Check health of a single store
     *
     * @param string $store_url Store URL
     * @param array $store_config Store configuration
     * @return array Health check result
     */
    private function check_store_health(string $store_url, array $store_config): array {
        $result = [
            'healthy' => false,
            'message' => '',
            'response_time' => 0,
            'checked_at' => current_time('mysql'),
            'checks' => [],
        ];

        $start_time = microtime(true);

        try {
            // Initialize API client
            $api = WC_Multi_Store_API_Client::for_store($store_url, $store_config);

            // Check 1: Basic connectivity
            $result['checks']['connectivity'] = ['status' => 'checking'];
            // Only the environment section is needed; _fields keeps the
            // remote store from building the full (slow) status report.
            $response = $api->get('system_status', ['_fields' => 'environment']);

            $response_time = round((microtime(true) - $start_time) * 1000, 2);
            $result['response_time'] = $response_time;

            if (is_wp_error($response)) {
                $result['checks']['connectivity'] = [
                    'status' => 'fail',
                    'message' => $response->get_error_message(),
                ];
                $error_data = $response->get_error_data();
                $http_status = is_array($error_data) && !empty($error_data['status']) ? (int) $error_data['status'] : 0;
                $result['message'] = sprintf(
                    /* translators: 1: HTTP status or empty string, 2: remote error message. */
                    __('WooCommerce API system status check failed%1$s: %2$s. WordPress Application Password was not checked.', 'multi-store-sync-for-woocommerce'),
                    $http_status ? ' (HTTP ' . $http_status . ')' : '',
                    $response->get_error_message()
                );
                return $result;
            }

            $result['checks']['connectivity'] = [
                'status' => 'pass',
                'message' => sprintf('Connected in %sms', $response_time),
            ];

            // Check 2: API version compatibility
            $result['checks']['api_version'] = ['status' => 'checking'];
            $environment = is_array($response['environment'] ?? null) ? $response['environment'] : [];
            if (!empty($environment['version'])) {
                $result['checks']['api_version'] = [
                    'status' => 'pass',
                    'message' => sprintf(
                        'WooCommerce %s, WordPress %s, PHP %s',
                        (string) $environment['version'],
                        (string) ($environment['wp_version'] ?? '?'),
                        (string) ($environment['php_version'] ?? '?')
                    ),
                ];
            } else {
                $result['checks']['api_version'] = [
                    'status' => 'warning',
                    'message' => 'API version could not be verified',
                ];
            }

            // Check 3: Response time threshold
            $result['checks']['response_time'] = ['status' => 'checking'];
            if ($response_time < 1000) {
                $result['checks']['response_time'] = [
                    'status' => 'pass',
                    'message' => sprintf('Fast response: %sms', $response_time),
                ];
            } elseif ($response_time < 5000) {
                $result['checks']['response_time'] = [
                    'status' => 'warning',
                    'message' => sprintf('Slow response: %sms', $response_time),
                ];
            } else {
                $result['checks']['response_time'] = [
                    'status' => 'fail',
                    'message' => sprintf('Very slow response: %sms', $response_time),
                ];
            }

            // Check 4: SSL certificate (for HTTPS URLs)
            $result['checks']['ssl'] = ['status' => 'checking'];
            $parsed_url = wp_parse_url($store_url);
            if (isset($parsed_url['scheme']) && $parsed_url['scheme'] === 'https') {
                $result['checks']['ssl'] = [
                    'status' => 'pass',
                    'message' => 'HTTPS enabled',
                ];
            } else {
                $result['checks']['ssl'] = [
                    'status' => 'warning',
                    'message' => 'Not using HTTPS',
                ];
            }

            // Check 5: the key may write. A read-only key passes every read
            // above and only fails when a product is created or updated.
            $write = $api->check_write_access();
            $write_ok = null;
            if (!is_wp_error($write)) {
                $write_ok = true;
                $result['checks']['write_access'] = ['status' => 'pass', 'message' => 'API key can write'];
            } elseif (WC_Multi_Store_API_Client::error_category($write) === 'auth_error') {
                $write_ok = false;
                $result['checks']['write_access'] = ['status' => 'fail', 'message' => 'API key cannot write: ' . $write->get_error_message()];
            } else {
                $result['checks']['write_access'] = ['status' => 'warning', 'message' => 'Write access could not be checked: ' . $write->get_error_message()];
            }

            WC_Multi_Store_API_Monitor::record_health_details(
                $store_url,
                $environment,
                $write_ok,
                is_wp_error($write) ? $write->get_error_message() : ''
            );

            // Check 6: the store still sends its orders here. Reported, but it does not make
            // the API unhealthy: products keep syncing while the webhook is broken.
            $order_webhook = null;
            if (!empty(WC_Multi_Store_Settings::get_webhook_settings()['enabled'])) {
                $order_webhook = WC_Multi_Store_Order_Webhook_Check::check($api, $store_url);
                $result['checks']['order_webhook'] = [
                    'status' => $order_webhook['status'] === 'pass' ? 'pass' : 'warning',
                    'message' => $order_webhook['message'],
                ];
                if ($order_webhook['status'] === 'fail') {
                    WC_Multi_Store_API_Monitor::alert($store_url, 'order_webhook', $order_webhook['message']);
                }
            }

            // Overall health determination
            $has_failures = false;
            foreach ($result['checks'] as $check) {
                if ($check['status'] === 'fail') {
                    $has_failures = true;
                    break;
                }
            }

            $result['healthy'] = !$has_failures;
            $result['message'] = $has_failures
                ? 'One or more checks failed'
                /* translators: %s: response time in milliseconds. */
                : sprintf(__('WooCommerce API system status check passed (%sms). WordPress Application Password was not checked.', 'multi-store-sync-for-woocommerce'), $response_time);
            if ($order_webhook !== null && $order_webhook['status'] !== 'pass') {
                $result['message'] .= ' ' . $order_webhook['message'];
            }

        } catch (Exception $e) {
            $result['message'] = $e->getMessage();
            $result['checks']['exception'] = [
                'status' => 'fail',
                'message' => $e->getMessage(),
            ];
        }

        return $result;
    }

    /**
     * Track consecutive failures and send alert if threshold exceeded
     *
     * @param string $store_url Store URL
     * @param array $result Health check result
     */
    private function track_failures(string $store_url, array $result): void {
        $failure_counts = get_option('wc_mss_health_failure_counts', []);
        if (!is_array($failure_counts)) {
            $failure_counts = [];
        }

        if (!$result['healthy']) {
            // Increment failure count
            $failure_counts[$store_url] = isset($failure_counts[$store_url])
                ? $failure_counts[$store_url] + 1
                : 1;

            // Send alert if threshold exceeded
            if ($failure_counts[$store_url] === self::FAILURE_THRESHOLD) {
                $this->send_health_alert($store_url, $result, $failure_counts[$store_url]);
            }
        } else {
            // Reset failure count on success
            $failure_counts[$store_url] = 0;
        }

        update_option('wc_mss_health_failure_counts', $failure_counts);
    }

    /**
     * Send health alert email
     *
     * @param string $store_url Store URL
     * @param array $result Health check result
     * @param int $failure_count Consecutive failure count
     */
    private function send_health_alert(string $store_url, array $result, int $failure_count): void {
        // The keys the Email Notifications settings save. A store that is down is a
        // store API problem, so the alert follows "API error alerts" (on by default).
        $email_settings = get_option('wc_multi_store_sync_email_settings', []);
        if (!is_array($email_settings) || empty($email_settings['enabled'])) {
            return;
        }
        if (array_key_exists('api_error_enabled', $email_settings) && empty($email_settings['api_error_enabled'])) {
            return;
        }

        $recipients = trim(is_scalar($email_settings['recipient_email'] ?? null) ? (string) $email_settings['recipient_email'] : '');
        if ($recipients === '') {
            $recipients = (string) get_option('admin_email');
        }
        $site_name = get_bloginfo('name');

        $subject = sprintf(
            '[%s] Store Health Alert: %s',
            $site_name,
            wp_parse_url($store_url, PHP_URL_HOST)
        );

        $message = sprintf(
            "A remote store has failed %d consecutive health checks.\n\n" .
            "Store URL: %s\n" .
            "Last Error: %s\n" .
            "Checked At: %s\n\n" .
            "Please check the store connection settings and ensure the remote store is accessible.\n\n" .
            "---\n" .
            "WC Multi-Store Sync\n" .
            "%s",
            $failure_count,
            $store_url,
            $result['message'],
            $result['checked_at'],
            home_url()
        );

        wp_mail($recipients, $subject, $message);

        WC_Multi_Store_Logger::write(sprintf(
            'Health alert sent for store %s (%d consecutive failures)',
            $store_url,
            $failure_count
        ), 'warning');
    }

    /**
     * Update store health status in store configuration
     *
     * @param string $store_url Store URL
     * @param array $health_result Health check result
     */
    private function update_store_health_status(string $store_url, array $health_result): void {
        $store = WC_Multi_Store_Settings::get_store($store_url);

        if ($store) {
            $store['health_status'] = $health_result;
            WC_Multi_Store_Settings::update_store($store_url, $store);
        }
    }

    /**
     * AJAX handler for manual health check
     */
    public function ajax_run_health_check(): void {
        // Verify nonce
        if (!check_ajax_referer('wc_mss_run_health_check', 'nonce', false)) {
            wp_send_json_error(['message' => 'Invalid nonce']);
            return;
        }

        // Check capabilities
        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(['message' => 'Insufficient permissions']);
            return;
        }

        $results = $this->run_health_check();

        $healthy_count = 0;
        $total_count = count($results);

        foreach ($results as $result) {
            if ($result['healthy']) {
                $healthy_count++;
            }
        }

        wp_send_json_success([
            'message' => sprintf(
                '%d of %d stores are healthy',
                $healthy_count,
                $total_count
            ),
            'results' => $results,
            'healthy_count' => $healthy_count,
            'total_count' => $total_count,
        ]);
    }

    /**
     * AJAX handler for single store health check
     */
    public function ajax_check_single_store(): void {
        // Verify nonce
        if (!check_ajax_referer('wc_mss_check_single_store', 'nonce', false)) {
            wp_send_json_error(['message' => 'Invalid nonce']);
            return;
        }

        // Check capabilities
        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(['message' => 'Insufficient permissions']);
            return;
        }

        $store_url = isset($_POST['store_url']) && is_string($_POST['store_url']) ? esc_url_raw(wp_unslash($_POST['store_url'])) : '';

        if (empty($store_url)) {
            wp_send_json_error(['message' => 'Store URL is required']);
            return;
        }

        $store_config = WC_Multi_Store_Settings::get_store($store_url);

        if (!$store_config) {
            wp_send_json_error(['message' => 'Store not found']);
            return;
        }

        $result = $this->check_store_health($store_url, $store_config);

        // Update store health status
        $this->update_store_health_status($store_url, $result);

        wp_send_json_success([
            'store_url' => $store_url,
            'result' => $result,
        ]);
    }

    /**
     * Run health check for a single store and persist the result.
     * Called after a store is added or updated so the health column
     * is never stuck on "Not checked" until the daily cron fires.
     *
     * @param string $store_url Store URL
     * @return array|null Health result or null when store not found
     */
    public function check_and_update_store(string $store_url): ?array {
        $store_config = WC_Multi_Store_Settings::get_store($store_url);
        if (!$store_config) {
            return null;
        }

        $result = $this->check_store_health($store_url, $store_config);
        $this->update_store_health_status($store_url, $result);
        $this->track_failures($store_url, $result);

        return $result;
    }

    /** Run a read-only diagnostic using credentials saved for a configured store. */
    public function ajax_store_diagnostic(): void {
        if (!check_ajax_referer('wc_mss_store_diagnostic', 'nonce', false) || !current_user_can('manage_woocommerce')) {
            wp_send_json_error(['message' => __('Access denied.', 'multi-store-sync-for-woocommerce')]);
            return;
        }
        $url = isset($_POST['store_url']) && is_string($_POST['store_url']) ? esc_url_raw(wp_unslash($_POST['store_url'])) : '';
        $type = isset($_POST['test']) && is_string($_POST['test']) ? sanitize_key(wp_unslash($_POST['test'])) : '';
        $sku = isset($_POST['sku']) && is_string($_POST['sku']) ? sanitize_text_field(wp_unslash($_POST['sku'])) : '';
        $store = WC_Multi_Store_Settings::get_store($url);
        if (!$store || !WC_Multi_Store_Settings::is_safe_remote_url($url) || !in_array($type, ['products', 'system_status', 'wordpress'], true)) {
            wp_send_json_error(['message' => __('Invalid store or diagnostic.', 'multi-store-sync-for-woocommerce')]);
            return;
        }

        // Optional edit-form credentials are used only for this request, never saved.
        $saved_store = $store;
        if ($type !== 'wordpress') {
            foreach (['consumer_key', 'consumer_secret'] as $field) {
                $value = isset($_POST[$field]) && is_string($_POST[$field]) ? sanitize_text_field(wp_unslash($_POST[$field])) : '';
                if ($value !== '') {
                    $store[$field] = $value;
                }
            }
        }

        $details = [
            'test' => $type,
            'endpoint' => $type === 'wordpress' ? '/wp-json/wp/v2/users/me' : '/wp-json/wc/v3/' . $type,
            'authentication' => $type === 'wordpress' ? 'WordPress Application Password' : WC_Multi_Store_Settings::get('auth_method', 'basic_auth'),
            'success' => false,
            'http_status' => null,
            'error_code' => '',
            'message' => '',
        ];
        if ($type === 'wordpress') {
            $username = $store['wp_username'] ?? '';
            $password = $store['wp_app_password'] ?? '';
            if ($username === '' || $password === '') {
                $details['message'] = __('WordPress username or Application Password is missing.', 'multi-store-sync-for-woocommerce');
                wp_send_json_success($details);
                return;
            }
            $settings = WC_Multi_Store_Settings::get_settings();
            $response = wp_remote_get(rtrim($url, '/') . $details['endpoint'], [
                'timeout' => 15,
                'redirection' => 0,
                'sslverify' => !($settings['disable_ssl_verification'] ?? false),
                'headers' => ['Authorization' => 'Basic ' . base64_encode($username . ':' . $password)],
            ]);
            if (is_wp_error($response)) {
                $details['error_code'] = sanitize_key($response->get_error_code());
                $details['message'] = __('Connection failed. Check the server and TLS configuration.', 'multi-store-sync-for-woocommerce');
            } else {
                $details['http_status'] = (int) wp_remote_retrieve_response_code($response);
                $body = json_decode(wp_remote_retrieve_body($response), true);
                $details['success'] = $details['http_status'] === 200 && is_array($body) && !empty($body['id']);
                $details['error_code'] = is_array($body) && is_string($body['code'] ?? null) ? sanitize_key($body['code']) : '';
                $details['message'] = $details['success']
                    ? __('Authentication succeeded. Media upload permission was not tested.', 'multi-store-sync-for-woocommerce')
                    : __('WordPress authentication failed or returned an unexpected response.', 'multi-store-sync-for-woocommerce');
            }
        } else {
            $api = WC_Multi_Store_API_Client::for_store($url, $store);
            $params = $type === 'products' ? ['per_page' => 1] : [];
            if ($type === 'products' && $sku !== '') {
                $params['sku'] = $sku;
            }
            $response = $api->get($type, $params);
            if (is_wp_error($response)) {
                $error = $response->get_error_data();
                $details['http_status'] = is_array($error) && isset($error['status']) ? (int) $error['status'] : null;
                $remote_code = is_array($error) ? ($error['data']['code'] ?? '') : '';
                $details['error_code'] = is_string($remote_code) && $remote_code !== '' ? sanitize_key($remote_code) : sanitize_key($response->get_error_code());
                $message = $response->get_error_message();
                foreach ([$store, $saved_store] as $credentials) {
                    foreach (['consumer_key', 'consumer_secret', 'wp_username', 'wp_app_password'] as $field) {
                        if (!empty($credentials[$field]) && is_string($credentials[$field])) {
                            $message = str_replace($credentials[$field], '[REDACTED]', $message);
                        }
                    }
                }
                $details['message'] = WC_Multi_Store_API_Client::sanitize_error_message($message);
            } elseif ($type === 'products' && !array_is_list($response)) {
                $details['message'] = __('Unexpected product response; a list was expected.', 'multi-store-sync-for-woocommerce');
            } else {
                $details['success'] = true;
                $details['message'] = $type === 'products'
                    ? ($sku !== '' && count($response) === 0 ? __('Product access succeeded; no product matched this SKU.', 'multi-store-sync-for-woocommerce') : __('Product read access succeeded.', 'multi-store-sync-for-woocommerce'))
                    : __('System status access succeeded.', 'multi-store-sync-for-woocommerce');
            }
        }
        // Error codes originate remotely too; never reflect a stored credential.
        foreach ([$store, $saved_store] as $credentials) {
            foreach (['consumer_key', 'consumer_secret', 'wp_username', 'wp_app_password'] as $field) {
                if (!empty($credentials[$field]) && is_string($credentials[$field]) && str_contains($details['error_code'], $credentials[$field])) {
                    $details['error_code'] = '';
                }
            }
        }
        wp_send_json_success($details);
    }

    /**
     * AJAX handler: test WP Application Password credentials.
     * Sends a GET to /wp/v2/users/me with Basic Auth and reports success/failure.
     */
    public function ajax_test_app_password(): void {
        if (!check_ajax_referer('wc_mss_test_app_password', 'nonce', false)) {
            wp_send_json_error(['message' => 'Invalid nonce']);
            return;
        }

        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(['message' => 'Insufficient permissions']);
            return;
        }

        $store_url        = isset($_POST['store_url']) && is_string($_POST['store_url']) ? esc_url_raw(wp_unslash($_POST['store_url'])) : '';
        $wp_username      = isset($_POST['wp_username']) && is_string($_POST['wp_username']) ? sanitize_text_field(wp_unslash($_POST['wp_username'])) : '';
        $wp_password      = isset($_POST['wp_app_password']) && is_string($_POST['wp_app_password']) ? sanitize_text_field(wp_unslash($_POST['wp_app_password'])) : '';
        $use_saved        = isset($_POST['use_saved_password']) && is_string($_POST['use_saved_password']) && '1' === sanitize_text_field(wp_unslash($_POST['use_saved_password']));

        // Saved-credentials path: only allow reusing the stored password if the
        // URL is one we actually have on file. Without this an attacker who
        // captures the nonce can swap store_url to anything they like.
        if ($use_saved) {
            $store_config = WC_Multi_Store_Settings::get_store($store_url);
            if (!$store_config) {
                wp_send_json_error(['message' => 'Unknown store URL']);
                return;
            }
            if (empty($wp_password)) {
                $wp_password = $store_config['wp_app_password'] ?? '';
            }
            if (empty($wp_username)) {
                $wp_username = $store_config['wp_username'] ?? '';
            }
        }

        if (empty($store_url) || empty($wp_username) || empty($wp_password)) {
            wp_send_json_error(['message' => 'Store URL, username and application password are required']);
            return;
        }

        // Block link-local targets (cloud-metadata IPs) before dialing.
        if (!WC_Multi_Store_Settings::is_safe_remote_url($store_url)) {
            wp_send_json_error(['message' => 'Store URL is not allowed']);
            return;
        }

        $settings = WC_Multi_Store_Settings::get_settings();
        $verify_ssl = !($settings['disable_ssl_verification'] ?? false);

        $url      = rtrim($store_url, '/') . '/wp-json/wp/v2/users/me';
        $response = wp_remote_get($url, [
            'timeout'   => 15,
            'sslverify' => $verify_ssl,
            'headers'   => [
                'Authorization' => 'Basic ' . base64_encode($wp_username . ':' . $wp_password),
            ],
        ]);

        if (is_wp_error($response)) {
            wp_send_json_error(['message' => 'Connection failed: ' . $response->get_error_message()]);
            return;
        }

        $code = wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);

        if ($code === 200 && !empty($body['name'])) {
            wp_send_json_success([
                'message' => sprintf('Connected as "%s" (ID %d)', $body['name'], $body['id'] ?? 0),
            ]);
        } elseif ($code === 401) {
            wp_send_json_error(['message' => 'Authentication failed — check username and application password']);
        } elseif ($code === 403) {
            wp_send_json_error(['message' => 'Access forbidden — the user may lack required permissions']);
        } else {
            $error = $body['message'] ?? ('Unexpected response: HTTP ' . $code);
            wp_send_json_error(['message' => $error]);
        }
    }

}
