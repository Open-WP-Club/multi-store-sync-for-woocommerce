<?php
/**
 * Store API monitor: status rules, immediate alerts, throttling, version
 * tracking and the admin notice.
 */

use Brain\Monkey\Functions;

class ApiMonitorTest extends WC_Multi_Store_TestCase
{
    private const STORE = 'https://shop.example';

    /** @var array<string, mixed> */
    private array $options = [];

    /** @var array<string, mixed> */
    private array $transients = [];

    /** @var array<int, array> */
    private array $alerts = [];

    private string $dismissed = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->options = [
            'wc_multi_store_sync_stores' => [self::STORE => ['status' => 'active', 'consumer_key' => 'ck', 'consumer_secret' => 'cs']],
        ];
        $this->transients = [];
        $this->alerts = [];
        $this->dismissed = '';
        WC_Multi_Store_Settings::clear_static_cache();

        Functions\when('get_option')->alias(fn($name, $default = false) => $this->options[$name] ?? $default);
        Functions\when('update_option')->alias(function ($name, $value) {
            $this->options[$name] = $value;
            return true;
        });
        Functions\when('get_transient')->alias(fn($key) => $this->transients[$key] ?? false);
        Functions\when('set_transient')->alias(function ($key, $value) {
            $this->transients[$key] = $value;
            return true;
        });
        Functions\when('do_action')->alias(function (string $hook, ...$args): void {
            if ($hook === 'wc_mss_store_alert') {
                $this->alerts[] = $args;
            }
        });
        Functions\when('current_user_can')->justReturn(true);
        Functions\when('get_current_user_id')->justReturn(1);
        Functions\when('get_user_meta')->alias(fn() => $this->dismissed);
        Functions\when('admin_url')->alias(static fn($path = '') => 'https://main.example/wp-admin/' . $path);
        Functions\when('add_query_arg')->alias(static fn($key, $value = '', $url = '') => is_array($key)
            ? $value . (str_contains((string) $value, '?') ? '&' : '?') . http_build_query($key)
            : '?' . $key . '=' . $value);
        Functions\when('wp_nonce_url')->alias(static fn($url) => $url . '&_wpnonce=x');
        Functions\when('wp_parse_url')->alias(static fn($url, $part = -1) => parse_url($url, $part));
        Functions\when('esc_html')->returnArg();
        Functions\when('esc_url')->returnArg();
    }

    protected function tearDown(): void
    {
        WC_Multi_Store_Settings::clear_static_cache();
        parent::tearDown();
    }

    private static function stats(int $calls, int $store_errors = 0, int $retried = 0, int $avg_ms = 300): array
    {
        return [
            'calls' => $calls,
            'errors' => $store_errors,
            'store_errors' => $store_errors,
            'retried' => $retried,
            'avg_ms' => $avg_ms,
            'max_ms' => $avg_ms * 2,
            'last_success_at' => null,
            'last_error_at' => null,
        ];
    }

    private static function closed(): array
    {
        return ['open' => false, 'consecutive_errors' => 0, 'seconds_remaining' => 0, 'last_error' => ''];
    }

    // ─── evaluate() ────────────────────────────────────────────

    public function test_healthy_store_is_ok(): void
    {
        $result = WC_Multi_Store_API_Monitor::evaluate(self::stats(100, 1), self::stats(5000, 20), self::closed(), null, true, ['write_ok' => true]);

        $this->assertSame(['status' => 'ok', 'reasons' => []], $result);
    }

    public function test_high_error_rate_is_degraded(): void
    {
        $result = WC_Multi_Store_API_Monitor::evaluate(self::stats(40, 12), null, self::closed(), null, null, []);

        $this->assertSame('degraded', $result['status']);
        $this->assertStringContainsString('30% of API calls failed', $result['reasons'][0]);
    }

    public function test_error_rate_rising_above_the_baseline_is_degraded(): void
    {
        $result = WC_Multi_Store_API_Monitor::evaluate(self::stats(100, 15), self::stats(10000, 100), self::closed(), null, null, []);

        $this->assertSame('degraded', $result['status']);
        $this->assertStringContainsString('usually 1.0%', $result['reasons'][0]);
    }

    public function test_few_calls_are_not_judged(): void
    {
        $result = WC_Multi_Store_API_Monitor::evaluate(self::stats(3, 3), null, self::closed(), null, null, []);

        $this->assertSame('ok', $result['status']);
    }

    public function test_frequent_retries_are_degraded(): void
    {
        $result = WC_Multi_Store_API_Monitor::evaluate(self::stats(50, 0, 10), null, self::closed(), null, null, []);

        $this->assertSame('degraded', $result['status']);
        $this->assertStringContainsString('10 of 50 calls', $result['reasons'][0]);
    }

    public function test_slow_responses_compared_with_baseline(): void
    {
        $slow = WC_Multi_Store_API_Monitor::evaluate(self::stats(50, 0, 0, 4000), self::stats(5000, 0, 0, 800), self::closed(), null, null, []);
        $usual = WC_Multi_Store_API_Monitor::evaluate(self::stats(50, 0, 0, 2500), self::stats(5000, 0, 0, 2000), self::closed(), null, null, []);

        $this->assertSame('degraded', $slow['status']);
        $this->assertStringContainsString('usually 800 ms', $slow['reasons'][0]);
        $this->assertSame('ok', $usual['status'], 'A store that is always slow is not a new problem.');
    }

    public function test_down_signals(): void
    {
        $open = ['open' => true, 'seconds_remaining' => 600, 'last_error' => 'HTTP 503'] + self::closed();
        $incident = ['kind' => 'auth', 'message' => 'Credentials rejected', 'at' => time()];

        $this->assertSame('down', WC_Multi_Store_API_Monitor::evaluate(null, null, $open, null, null, [])['status']);
        $this->assertSame('down', WC_Multi_Store_API_Monitor::evaluate(null, null, self::closed(), $incident, null, [])['status']);
        $this->assertSame('down', WC_Multi_Store_API_Monitor::evaluate(null, null, self::closed(), null, new WP_Error('timeout', 'Timed out'), [])['status']);
        $this->assertSame('down', WC_Multi_Store_API_Monitor::evaluate(null, null, self::closed(), null, null, ['write_ok' => false, 'write_error' => 'read only'])['status']);
    }

    public function test_old_incident_no_longer_counts(): void
    {
        $incident = ['kind' => 'auth', 'message' => 'Credentials rejected', 'at' => time() - 2 * HOUR_IN_SECONDS];

        $this->assertSame('ok', WC_Multi_Store_API_Monitor::evaluate(null, null, self::closed(), $incident, null, [])['status']);
    }

    // ─── live traffic ──────────────────────────────────────────

    public function test_rejected_credentials_alert_once_and_record_an_incident(): void
    {
        $monitor = new WC_Multi_Store_API_Monitor();
        $result = ['error_category' => 'auth_error', 'error_code' => 'woocommerce_rest_cannot_edit', 'status_code' => 401, 'error_message' => 'Sorry'];

        $monitor->on_api_request(self::STORE, 'products/5', 'PUT', $result);
        $monitor->on_api_request(self::STORE, 'products/6', 'PUT', $result);

        $this->assertCount(1, $this->alerts);
        $this->assertSame([self::STORE, 'auth'], array_slice($this->alerts[0], 0, 2));
        $this->assertStringContainsString('woocommerce_rest_cannot_edit', $this->alerts[0][2]);
        $this->assertSame('auth', $this->options[WC_Multi_Store_API_Monitor::INCIDENT_OPTION][self::STORE]['kind']);
    }

    public function test_alert_throttle_survives_a_new_process(): void
    {
        WC_Multi_Store_API_Monitor::alert(self::STORE, 'waf', 'Blocked');
        WC_Multi_Store_API_Monitor::reset_for_testing();
        WC_Multi_Store_API_Monitor::alert(self::STORE, 'waf', 'Blocked');
        WC_Multi_Store_API_Monitor::alert(self::STORE, 'redirect', 'Redirected');

        $this->assertSame(['waf', 'redirect'], array_column($this->alerts, 1));
    }

    public function test_item_level_errors_raise_nothing(): void
    {
        (new WC_Multi_Store_API_Monitor())->on_api_request(self::STORE, 'products', 'POST', ['error_category' => 'client_error']);

        $this->assertSame([], $this->alerts);
        $this->assertArrayNotHasKey(WC_Multi_Store_API_Monitor::INCIDENT_OPTION, $this->options);
    }

    // ─── health check details ──────────────────────────────────

    public function test_version_change_is_reported(): void
    {
        WC_Multi_Store_API_Monitor::record_health_details(self::STORE, ['version' => '9.8.1', 'wp_version' => '6.8', 'php_version' => '8.3.1'], true);
        $this->assertSame([], $this->alerts, 'The first reading is not a change.');

        WC_Multi_Store_API_Monitor::record_health_details(self::STORE, ['version' => '10.0.0', 'wp_version' => '6.8', 'php_version' => '8.3.1'], true);

        $this->assertSame('version_change', $this->alerts[0][1]);
        $this->assertStringContainsString('WooCommerce 9.8.1 → 10.0.0', $this->alerts[0][2]);
        $state = WC_Multi_Store_API_Monitor::get_state();
        $this->assertSame('10.0.0', $state['stores'][self::STORE]['versions']['WooCommerce']);
        $this->assertSame('WooCommerce 9.8.1 → 10.0.0', $state['stores'][self::STORE]['version_change']['summary']);
    }

    public function test_read_only_key_is_reported(): void
    {
        WC_Multi_Store_API_Monitor::record_health_details(self::STORE, [], false, 'No write permission');

        $this->assertSame('read_only', $this->alerts[0][1]);
        $this->assertFalse(WC_Multi_Store_API_Monitor::get_state()['stores'][self::STORE]['write_ok']);
    }

    // ─── reset & test ──────────────────────────────────────────

    private function stubHttp(int $write_code): void
    {
        Functions\when('wp_remote_retrieve_response_code')->alias(static fn($r) => $r['response']['code'] ?? 200);
        Functions\when('wp_remote_retrieve_body')->alias(static fn($r) => $r['body'] ?? '');
        Functions\when('wp_remote_get')->justReturn(['response' => ['code' => 200], 'body' => '[{"id":1}]']);
        Functions\when('wp_remote_post')->justReturn($write_code === 200
            ? ['response' => ['code' => 200], 'body' => '[]']
            : ['response' => ['code' => $write_code], 'body' => '{"code":"woocommerce_rest_authentication_error","message":"No write permission"}']);
        Functions\when('delete_transient')->alias(function ($key) {
            unset($this->transients[$key]);
            return true;
        });
    }

    public function test_reset_closes_the_circuit_clears_the_incident_and_tests_the_store(): void
    {
        $this->stubHttp(200);
        $this->transients['wc_mss_cb_' . md5(self::STORE)] = ['consecutive_errors' => 10, 'open_until' => time() + 600, 'opened_at' => time()];
        $this->transients['wc_mss_alert_' . md5(self::STORE . '|auth')] = 1;
        $this->options[WC_Multi_Store_API_Monitor::INCIDENT_OPTION] = [self::STORE => ['kind' => 'auth', 'message' => 'Rejected', 'at' => time()]];
        $this->options[WC_Multi_Store_API_Monitor::STATE_OPTION] = ['stores' => [self::STORE => ['status' => 'down', 'reasons' => ['Rejected']]]];

        $result = (new WC_Multi_Store_API_Monitor())->reset_and_test(self::STORE, ['consumer_key' => 'ck', 'consumer_secret' => 'cs']);

        $this->assertSame('ok', $result['status']);
        $this->assertTrue($result['read']);
        $this->assertTrue($result['write']);
        $this->assertFalse(WC_Multi_Store_Circuit_Breaker::is_open(self::STORE));
        $this->assertArrayNotHasKey('wc_mss_alert_' . md5(self::STORE . '|auth'), $this->transients);
        $this->assertSame([], $this->options[WC_Multi_Store_API_Monitor::INCIDENT_OPTION]);
        $this->assertSame([], WC_Multi_Store_API_Monitor::get_problem_stores());
    }

    public function test_reset_reports_a_read_only_key(): void
    {
        $this->stubHttp(401);

        $result = (new WC_Multi_Store_API_Monitor())->reset_and_test(self::STORE, ['consumer_key' => 'ck', 'consumer_secret' => 'cs']);

        $this->assertSame('down', $result['status']);
        $this->assertStringContainsString('No write permission', $result['reasons'][0]);
        $this->assertFalse(WC_Multi_Store_API_Monitor::get_state()['stores'][self::STORE]['write_ok']);
    }

    // ─── admin notice ──────────────────────────────────────────

    public function test_notice_lists_failing_stores_until_dismissed(): void
    {
        $this->options[WC_Multi_Store_API_Monitor::STATE_OPTION] = [
            'stores' => [self::STORE => ['status' => 'degraded', 'reasons' => ['30% of API calls failed in the last hour (12 of 40).']]],
        ];
        $monitor = new WC_Multi_Store_API_Monitor();

        ob_start();
        $monitor->render_notice();
        $html = ob_get_clean();

        $this->assertStringContainsString('shop.example', $html);
        $this->assertStringContainsString('30% of API calls failed', $html);
        $this->assertStringContainsString('notice-warning', $html);

        preg_match('/wc_mss_dismiss_api_notice=([a-f0-9]+)/', $html, $m);
        $this->dismissed = $m[1];
        ob_start();
        $monitor->render_notice();
        $this->assertSame('', ob_get_clean());
    }

    public function test_notice_is_silent_when_all_stores_are_ok(): void
    {
        $this->options[WC_Multi_Store_API_Monitor::STATE_OPTION] = ['stores' => [self::STORE => ['status' => 'ok']]];

        ob_start();
        (new WC_Multi_Store_API_Monitor())->render_notice();

        $this->assertSame('', ob_get_clean());
    }

    public function test_recent_incident_shows_before_the_next_scheduled_check(): void
    {
        $this->options[WC_Multi_Store_API_Monitor::INCIDENT_OPTION] = [
            self::STORE => ['kind' => 'auth', 'message' => 'The store rejected the API credentials', 'at' => time()],
        ];

        $problems = WC_Multi_Store_API_Monitor::get_problem_stores();

        $this->assertSame('down', $problems[self::STORE]['status']);
    }
}
