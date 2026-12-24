<?php
/**
 * Remote store API monitor.
 *
 * Watches the WooCommerce REST API of every active store and reports problems
 * before a sync burst runs into them:
 *
 * - immediately, from live traffic: rejected credentials, firewall blocks and
 *   redirects that turn writes into reads;
 * - every 15 minutes, from the API usage table (no extra requests): error
 *   rate, retries and latency compared with the store's own 7-day baseline;
 * - a one-request probe only when a store has had no successful call for
 *   30 minutes, so quiet stores are still checked;
 * - once a day, through the health check: read-only API keys and changes to
 *   the remote WooCommerce, WordPress or PHP version.
 *
 * Problems show as an admin notice, in the Store API status panel of the API
 * Usage page, in the log and, when API error emails are on, by email.
 *
 * @package WC_Multi_Store_Sync
 */

// Exit if accessed directly
if (!defined('ABSPATH')) {
    exit;
}

class WC_Multi_Store_API_Monitor {

    public const string HOOK = 'wc_mss_api_monitor';
    public const int INTERVAL = 15 * MINUTE_IN_SECONDS;

    public const string STATE_OPTION = 'wc_mss_api_monitor_state';
    public const string INCIDENT_OPTION = 'wc_mss_api_monitor_incidents';
    public const string DISMISS_META = 'wc_mss_api_notice_dismissed';

    /** A store with no successful call for this long gets a probe. */
    public const int PROBE_IDLE_SECONDS = 30 * MINUTE_IN_SECONDS;

    /** The same alert for the same store is sent at most once in this period. */
    public const int ALERT_THROTTLE = 6 * HOUR_IN_SECONDS;

    /** Incidents (auth, firewall, redirect) keep a store red for this long unless traffic recovers. */
    public const int INCIDENT_TTL = HOUR_IN_SECONDS;

    /** Thresholds for the last-hour window. */
    public const int MIN_CALLS = 8;
    public const float ERROR_RATE_ALERT = 0.25;
    public const float ERROR_RATE_BASELINE_FACTOR = 3.0;
    public const float RETRY_RATE_ALERT = 0.10;
    public const int SLOW_MS = 2000;
    public const float SLOW_BASELINE_FACTOR = 3.0;

    /** Error categories from live traffic that are reported at once. */
    private const array INCIDENT_CATEGORIES = [
        'auth_error' => 'auth',
        'waf_blocked' => 'waf',
        'redirect_detected' => 'redirect',
        'unexpected_list_response' => 'redirect',
    ];

    /** Alerts raised in this process, to skip repeated throttle lookups. @var array<string, true> */
    private static array $raised = [];

    public static function reset_for_testing(): void {
        self::$raised = [];
    }

    public function __construct() {
        add_action('init', $this->schedule(...));
        add_action(self::HOOK, function (): void {
            $this->run();
        });
        add_action('wc_mss_api_request', $this->on_api_request(...), 20, 4);
        add_action('admin_notices', $this->render_notice(...));
        add_action('admin_init', $this->handle_dismiss(...));
    }

    public function schedule(): void {
        if (!WC_Multi_Store_Action_Scheduler_Manager::is_available()) {
            return;
        }

        $group = WC_Multi_Store_Action_Scheduler_Manager::ACTION_GROUP;
        if (!as_next_scheduled_action(self::HOOK, [], $group)) {
            as_schedule_recurring_action(time() + self::INTERVAL, self::INTERVAL, self::HOOK, [], $group);
        }
    }

    public static function unschedule(): void {
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions(self::HOOK, [], WC_Multi_Store_Action_Scheduler_Manager::ACTION_GROUP);
        }
    }

    // ------------------------------------------------------------------
    // Live traffic
    // ------------------------------------------------------------------

    /**
     * Report configuration problems the moment a request shows them; waiting
     * for the circuit breaker would only repeat the same failure.
     *
     * @param string $store_url Store URL
     * @param string $endpoint Endpoint
     * @param string $method HTTP method
     * @param array $result Tracking data from the API client
     */
    public function on_api_request(string $store_url, string $endpoint, string $method, array $result): void {
        $kind = self::INCIDENT_CATEGORIES[(string) ($result['error_category'] ?? '')] ?? null;
        if ($kind === null) {
            return;
        }

        $message = (string) ($result['error_message'] ?? '');
        if ($kind === 'auth') {
            $message = sprintf(
                'The store rejected the API credentials on %s %s (HTTP %s%s): %s. Check that the API key still exists, has Read/Write permission and belongs to a user who can manage WooCommerce.',
                $method,
                $endpoint,
                $result['status_code'] ?? '?',
                !empty($result['error_code']) && $result['error_code'] !== 'auth_error' ? ', ' . $result['error_code'] : '',
                $message
            );
        }

        self::record_incident($store_url, $kind, $message);
        self::alert($store_url, $kind, $message);
    }

    /**
     * Send an alert for a store, at most once per kind per ALERT_THROTTLE.
     *
     * @param string $store_url Store URL
     * @param string $kind Alert kind
     * @param string $message What happened and what to check
     * @return bool True when the alert was raised now
     */
    public static function alert(string $store_url, string $kind, string $message): bool {
        $key = 'wc_mss_alert_' . md5($store_url . '|' . $kind);
        if (isset(self::$raised[$key]) || get_transient($key)) {
            return false;
        }
        self::$raised[$key] = true;
        set_transient($key, 1, self::ALERT_THROTTLE);

        WC_Multi_Store_Logger::write(sprintf('Store API alert (%s) for %s: %s', $kind, $store_url, $message), 'warning');
        do_action('wc_mss_store_alert', $store_url, $kind, $message);

        return true;
    }

    public static function alert_label(string $kind): string {
        return match ($kind) {
            'auth' => __('credentials rejected', 'multi-store-sync-for-woocommerce'),
            'waf' => __('blocked by a firewall', 'multi-store-sync-for-woocommerce'),
            'redirect' => __('requests redirected', 'multi-store-sync-for-woocommerce'),
            'circuit_open' => __('syncing paused', 'multi-store-sync-for-woocommerce'),
            'read_only' => __('read-only API key', 'multi-store-sync-for-woocommerce'),
            'down' => __('not responding', 'multi-store-sync-for-woocommerce'),
            'degraded' => __('degraded', 'multi-store-sync-for-woocommerce'),
            'version_change' => __('remote software updated', 'multi-store-sync-for-woocommerce'),
            'order_webhook' => __('orders not arriving', 'multi-store-sync-for-woocommerce'),
            default => $kind,
        };
    }

    private static function record_incident(string $store_url, string $kind, string $message): void {
        $incidents = self::get_incidents();
        $current = $incidents[$store_url] ?? null;
        // Avoid an options write per failing request in a burst.
        if ($current && $current['kind'] === $kind && (time() - (int) $current['at']) < 5 * MINUTE_IN_SECONDS) {
            return;
        }
        $incidents[$store_url] = ['kind' => $kind, 'message' => mb_substr($message, 0, 500), 'at' => time()];
        update_option(self::INCIDENT_OPTION, $incidents, true);
    }

    /**
     * @return array<string, array{kind:string, message:string, at:int}>
     */
    private static function get_incidents(): array {
        $incidents = get_option(self::INCIDENT_OPTION, []);

        return is_array($incidents) ? $incidents : [];
    }

    // ------------------------------------------------------------------
    // Daily details from the health check
    // ------------------------------------------------------------------

    /**
     * Record facts the daily health check already fetched: the remote
     * software versions and whether the key may write. A version change is
     * the most common reason a working store starts failing, so it is
     * reported even when nothing fails yet.
     *
     * @param string $store_url Store URL
     * @param array $environment system_status environment section
     * @param bool|null $write_ok Write access, or null when not checked
     * @param string $write_error Error text when write access failed
     */
    public static function record_health_details(string $store_url, array $environment, ?bool $write_ok, string $write_error = ''): void {
        $state = self::get_state();
        $store = $state['stores'][$store_url] ?? [];

        $versions = array_filter([
            'WooCommerce' => (string) ($environment['version'] ?? ''),
            'WordPress' => (string) ($environment['wp_version'] ?? ''),
            'PHP' => (string) ($environment['php_version'] ?? ''),
        ]);

        if ($versions !== []) {
            $previous = is_array($store['versions'] ?? null) ? $store['versions'] : [];
            $changes = [];
            foreach ($versions as $name => $version) {
                if (isset($previous[$name]) && $previous[$name] !== $version) {
                    $changes[] = sprintf('%s %s → %s', $name, $previous[$name], $version);
                }
            }
            if ($changes !== []) {
                $store['version_change'] = ['summary' => implode(', ', $changes), 'at' => time()];
                self::alert(
                    $store_url,
                    'version_change',
                    sprintf('The remote store updated: %s. Watch the next syncs; if errors start now, this update is the likely cause.', implode(', ', $changes))
                );
            }
            $store['versions'] = $versions;
        }

        if ($write_ok !== null) {
            $store['write_ok'] = $write_ok;
            $store['write_error'] = $write_ok ? '' : mb_substr($write_error, 0, 300);
            if (!$write_ok) {
                self::alert(
                    $store_url,
                    'read_only',
                    sprintf('The API key cannot write to this store: %s. Products cannot be created or updated until the key has Read/Write permission.', $write_error)
                );
            }
        }

        $state['stores'][$store_url] = $store;
        self::save_state($state);
    }

    // ------------------------------------------------------------------
    // Scheduled evaluation
    // ------------------------------------------------------------------

    /**
     * Evaluate every active store. Uses the API usage table, plus one probe
     * request for stores without recent successful traffic.
     *
     * @return array<string, array> Evaluation per store
     */
    public function run(): array {
        $stores = WC_Multi_Store_Settings::get_active_stores();
        if ($stores === []) {
            return [];
        }

        $state = self::get_state();
        $incidents = self::get_incidents();
        $incidents_changed = false;

        // The baseline scan covers a week, so refresh it once a day only.
        if ((int) ($state['baseline_at'] ?? 0) < time() - DAY_IN_SECONDS) {
            $state['baseline'] = WC_Multi_Store_API_Usage_Tracker::get_store_window_stats(8 * DAY_IN_SECONDS, HOUR_IN_SECONDS);
            $state['baseline_at'] = time();
        }
        $hour = WC_Multi_Store_API_Usage_Tracker::get_store_window_stats(HOUR_IN_SECONDS);

        $results = [];
        foreach ($stores as $store_url => $config) {
            $store_state = $state['stores'][$store_url] ?? [];
            $stats = $hour[$store_url] ?? null;
            // After a manual reset, judge only the calls made since then.
            $since_reset = time() - (int) ($store_state['reset_at'] ?? 0);
            if ($since_reset < HOUR_IN_SECONDS) {
                $stats = WC_Multi_Store_API_Usage_Tracker::get_store_window_stats(max(60, $since_reset))[$store_url] ?? null;
            }

            $probe = null;
            if (self::needs_probe($store_url, $stats, $store_state)) {
                $probe = WC_Multi_Store_API_Client::for_store($store_url, $config)->probe();
                $store_state['last_probe_at'] = time();
            }

            $incident = $incidents[$store_url] ?? null;
            // Successful traffic after the incident means it was fixed.
            if ($incident && $stats && $stats['last_success_at'] && strtotime($stats['last_success_at']) > (int) $incident['at']
                && (int) $stats['store_errors'] === 0) {
                $incident = null;
                unset($incidents[$store_url]);
                $incidents_changed = true;
            }

            $evaluation = self::evaluate(
                $stats,
                $state['baseline'][$store_url] ?? null,
                WC_Multi_Store_Circuit_Breaker::get_status($store_url),
                $incident,
                $probe,
                $store_state
            );

            $previous = (string) ($store_state['status'] ?? 'ok');
            if ($evaluation['status'] !== 'ok' && $evaluation['status'] !== $previous) {
                self::alert($store_url, $evaluation['status'], implode(' ', $evaluation['reasons']));
            } elseif ($evaluation['status'] === 'ok' && $previous !== 'ok') {
                WC_Multi_Store_Logger::write(sprintf('Store API recovered for %s.', $store_url));
            }

            $store_state['status'] = $evaluation['status'];
            $store_state['reasons'] = $evaluation['reasons'];
            $store_state['checked_at'] = time();
            $state['stores'][$store_url] = $store_state;
            $results[$store_url] = $evaluation;
        }

        // Forget stores that were removed or deactivated.
        $state['stores'] = array_intersect_key($state['stores'] ?? [], $stores);
        $state['checked_at'] = time();
        self::save_state($state);
        if ($incidents_changed) {
            update_option(self::INCIDENT_OPTION, $incidents, true);
        }

        return $results;
    }

    /**
     * Probe when the last hour had no successful call to the store and the
     * last probe was long enough ago.
     */
    private static function needs_probe(string $store_url, ?array $stats, array $store_state): bool {
        if ($stats && $stats['last_success_at'] && strtotime($stats['last_success_at']) > time() - self::PROBE_IDLE_SECONDS) {
            return false;
        }
        if (WC_Multi_Store_Circuit_Breaker::is_open($store_url)) {
            return false; // Already known to be failing; let the circuit rest.
        }
        // The 60 s slack keeps a 15-minute schedule from skipping every other probe.
        return (int) ($store_state['last_probe_at'] ?? 0) < time() - self::PROBE_IDLE_SECONDS + 60;
    }

    /**
     * Decide a store's status from what is known about it. Pure function.
     *
     * @param array|null $stats Last-hour stats (see get_store_window_stats)
     * @param array|null $baseline Same stats over the previous week
     * @param array $circuit Circuit breaker status
     * @param array|null $incident Recent auth/firewall/redirect incident
     * @param bool|WP_Error|null $probe Probe result, null when not probed
     * @param array $store_state Stored details (write_ok, write_error)
     * @return array{status:string, reasons:string[]}
     */
    public static function evaluate(?array $stats, ?array $baseline, array $circuit, ?array $incident, bool|\WP_Error|null $probe, array $store_state): array {
        $down = [];
        $degraded = [];

        if (!empty($circuit['open'])) {
            $down[] = sprintf(
                'Syncing is paused by the circuit breaker for about %d more minutes.%s',
                (int) ceil(($circuit['seconds_remaining'] ?? 0) / 60),
                !empty($circuit['last_error']) ? ' Last error: ' . $circuit['last_error'] : ''
            );
        }
        if ($incident && (time() - (int) $incident['at']) < self::INCIDENT_TTL) {
            $down[] = $incident['message'];
        }
        if ($probe instanceof WP_Error) {
            $down[] = 'The store did not answer a test request: ' . $probe->get_error_message();
        }
        if (($store_state['write_ok'] ?? null) === false) {
            $down[] = 'The API key cannot write: ' . ($store_state['write_error'] ?? '');
        }

        if ($stats && $stats['calls'] >= self::MIN_CALLS) {
            $rate = $stats['store_errors'] / $stats['calls'];
            $base_rate = $baseline && $baseline['calls'] >= 50 ? $baseline['store_errors'] / $baseline['calls'] : null;

            if ($rate >= self::ERROR_RATE_ALERT) {
                $degraded[] = sprintf('%d%% of API calls failed in the last hour (%d of %d).', (int) round($rate * 100), $stats['store_errors'], $stats['calls']);
            } elseif ($base_rate !== null && $rate >= 0.10 && $rate >= $base_rate * self::ERROR_RATE_BASELINE_FACTOR) {
                $degraded[] = sprintf('API errors rose to %d%% in the last hour; usually %s%%.', (int) round($rate * 100), number_format($base_rate * 100, 1));
            }

            if ($stats['retried'] / $stats['calls'] >= self::RETRY_RATE_ALERT) {
                $degraded[] = sprintf('%d of %d calls in the last hour only worked after a retry.', $stats['retried'], $stats['calls']);
            }

            $base_ms = $baseline && $baseline['calls'] >= 50 ? (int) $baseline['avg_ms'] : 0;
            if ($stats['avg_ms'] >= self::SLOW_MS && ($base_ms === 0 || $stats['avg_ms'] >= $base_ms * self::SLOW_BASELINE_FACTOR)) {
                $degraded[] = $base_ms > 0
                    ? sprintf('Responses are slow: %d ms on average in the last hour; usually %d ms.', $stats['avg_ms'], $base_ms)
                    : sprintf('Responses are slow: %d ms on average in the last hour.', $stats['avg_ms']);
            }
        }

        if ($down !== []) {
            return ['status' => 'down', 'reasons' => array_merge($down, $degraded)];
        }
        if ($degraded !== []) {
            return ['status' => 'degraded', 'reasons' => $degraded];
        }

        return ['status' => 'ok', 'reasons' => []];
    }

    // ------------------------------------------------------------------
    // Manual reset
    // ------------------------------------------------------------------

    /**
     * Reset a store after a fix: close its circuit, forget its incident and
     * alert throttles, then test it at once (one read and one write check)
     * and re-evaluate every store, so the panel shows the result now.
     *
     * @param string $store_url Store URL
     * @param array $config Store configuration
     * @return array{read:bool|WP_Error, write:bool|WP_Error, status:string, reasons:string[]}
     */
    public function reset_and_test(string $store_url, array $config): array {
        WC_Multi_Store_Circuit_Breaker::reset($store_url);

        $incidents = self::get_incidents();
        if (isset($incidents[$store_url])) {
            unset($incidents[$store_url]);
            update_option(self::INCIDENT_OPTION, $incidents, true);
        }
        foreach (['auth', 'waf', 'redirect', 'circuit_open', 'read_only', 'down', 'degraded'] as $kind) {
            delete_transient('wc_mss_alert_' . md5($store_url . '|' . $kind));
        }
        self::$raised = [];

        $client = WC_Multi_Store_API_Client::for_store($store_url, $config);
        $read = $client->probe();
        $write = is_wp_error($read) ? $read : $client->check_write_access();

        $state = self::get_state();
        $store_state = $state['stores'][$store_url] ?? [];
        if (!is_wp_error($write)) {
            $store_state['write_ok'] = true;
            $store_state['write_error'] = '';
        } elseif (WC_Multi_Store_API_Client::error_category($write) === 'auth_error') {
            $store_state['write_ok'] = false;
            $store_state['write_error'] = mb_substr($write->get_error_message(), 0, 300);
        }
        $store_state['last_probe_at'] = time();
        $store_state['reset_at'] = time();
        // Judge the store from this test, not from errors recorded before the fix.
        $store_state['status'] = is_wp_error($write) ? 'down' : 'ok';
        $store_state['reasons'] = is_wp_error($write) ? [$write->get_error_message()] : [];
        $store_state['checked_at'] = time();
        $state['stores'][$store_url] = $store_state;
        self::save_state($state);

        WC_Multi_Store_Logger::write(sprintf(
            'Store %s reset and tested: read %s, write %s.',
            $store_url,
            is_wp_error($read) ? 'failed (' . $read->get_error_message() . ')' : 'ok',
            is_wp_error($write) ? 'failed (' . $write->get_error_message() . ')' : 'ok'
        ), is_wp_error($write) ? 'warning' : 'info');

        return [
            'read' => $read,
            'write' => $write,
            'status' => $store_state['status'],
            'reasons' => $store_state['reasons'],
        ];
    }

    // ------------------------------------------------------------------
    // State
    // ------------------------------------------------------------------

    public static function get_state(): array {
        $state = get_option(self::STATE_OPTION, []);
        $state = is_array($state) ? $state : [];
        $state['stores'] = is_array($state['stores'] ?? null) ? $state['stores'] : [];

        return $state;
    }

    /**
     * Autoloaded, like the incident option: both are small and the admin
     * notice reads them on every admin page.
     */
    private static function save_state(array $state): void {
        update_option(self::STATE_OPTION, $state, true);
    }

    /**
     * Everything the Store API status panel shows, per active store.
     *
     * @return array<string, array>
     */
    public static function get_overview(): array {
        $stores = WC_Multi_Store_Settings::get_active_stores();
        if ($stores === []) {
            return [];
        }

        $state = self::get_state();
        $incidents = self::get_incidents();
        $hour = WC_Multi_Store_API_Usage_Tracker::get_store_window_stats(HOUR_IN_SECONDS);
        $day = WC_Multi_Store_API_Usage_Tracker::get_store_window_stats(DAY_IN_SECONDS);

        $overview = [];
        foreach ($stores as $store_url => $config) {
            $store_state = $state['stores'][$store_url] ?? [];
            $circuit = WC_Multi_Store_Circuit_Breaker::get_status($store_url);
            $incident = $incidents[$store_url] ?? null;
            if ($incident && (time() - (int) $incident['at']) >= self::INCIDENT_TTL) {
                $incident = null;
            }

            $status = (string) ($store_state['status'] ?? 'unknown');
            $reasons = (array) ($store_state['reasons'] ?? []);
            // Live signals override the last scheduled evaluation.
            if (!empty($circuit['open']) || $incident) {
                $live = self::evaluate(null, null, $circuit, $incident, null, $store_state);
                $status = 'down';
                // The stored circuit reason has an older countdown; keep the live one.
                $reasons = array_filter($reasons, static fn($r) => !str_starts_with((string) $r, 'Syncing is paused by the circuit breaker'));
                $reasons = array_values(array_unique(array_merge($live['reasons'], $reasons)));
            }

            $overview[$store_url] = [
                'name' => (string) ($config['name'] ?? ''),
                'status' => $status,
                'reasons' => $reasons,
                'checked_at' => $store_state['checked_at'] ?? null,
                'hour' => $hour[$store_url] ?? null,
                'day' => $day[$store_url] ?? null,
                'baseline' => $state['baseline'][$store_url] ?? null,
                'circuit' => $circuit,
                'events' => WC_Multi_Store_API_Usage_Tracker::get_store_last_events($store_url),
                'top_errors' => WC_Multi_Store_API_Usage_Tracker::get_top_error_codes($store_url, DAY_IN_SECONDS),
                'versions' => (array) ($store_state['versions'] ?? []),
                'version_change' => $store_state['version_change'] ?? null,
                'write_ok' => $store_state['write_ok'] ?? null,
            ];
        }

        return $overview;
    }

    // ------------------------------------------------------------------
    // Admin notice
    // ------------------------------------------------------------------

    /**
     * Stores that need attention, from stored state and live signals only
     * (no API usage queries), so the notice is cheap on every admin page.
     *
     * @return array<string, array{status:string, reason:string}>
     */
    public static function get_problem_stores(): array {
        $stores = WC_Multi_Store_Settings::get_active_stores();
        if ($stores === []) {
            return [];
        }

        $state = self::get_state();
        $incidents = self::get_incidents();
        $problems = [];
        foreach ($stores as $store_url => $config) {
            $store_state = $state['stores'][$store_url] ?? [];
            $incident = $incidents[$store_url] ?? null;
            $circuit = WC_Multi_Store_Circuit_Breaker::get_status($store_url);

            if ($incident && (time() - (int) $incident['at']) < self::INCIDENT_TTL) {
                $problems[$store_url] = ['status' => 'down', 'reason' => $incident['message']];
            } elseif (!empty($circuit['open'])) {
                $problems[$store_url] = ['status' => 'down', 'reason' => self::evaluate(null, null, $circuit, null, null, [])['reasons'][0]];
            } elseif (in_array($store_state['status'] ?? 'ok', ['down', 'degraded'], true)) {
                $problems[$store_url] = ['status' => $store_state['status'], 'reason' => (string) (($store_state['reasons'] ?? [''])[0] ?? '')];
            }
        }

        return $problems;
    }

    public function render_notice(): void {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }

        $problems = self::get_problem_stores();
        if ($problems === []) {
            return;
        }

        $hash = self::problems_hash($problems);
        if (get_user_meta(get_current_user_id(), self::DISMISS_META, true) === $hash) {
            return;
        }

        $has_down = in_array('down', array_column($problems, 'status'), true);
        $status_url = admin_url('admin.php?page=wc-settings&tab=multi_store_sync&section=api-usage#wc-mss-store-status');
        $dismiss_url = wp_nonce_url(add_query_arg('wc_mss_dismiss_api_notice', $hash), 'wc_mss_dismiss_api_notice');

        echo '<div class="notice ' . ($has_down ? 'notice-error' : 'notice-warning') . ' wc-mss-api-notice">';
        echo '<p><strong>' . esc_html__('Multi-Store Sync: remote store API problems', 'multi-store-sync-for-woocommerce') . '</strong></p><ul>';
        foreach ($problems as $store_url => $problem) {
            printf(
                '<li><strong>%1$s</strong> (%2$s): %3$s</li>',
                esc_html((string) wp_parse_url($store_url, PHP_URL_HOST)),
                esc_html($problem['status'] === 'down' ? __('failing', 'multi-store-sync-for-woocommerce') : __('degraded', 'multi-store-sync-for-woocommerce')),
                esc_html(mb_substr($problem['reason'], 0, 300))
            );
        }
        echo '</ul><p>';
        printf('<a href="%s" class="button button-small">%s</a> ', esc_url($status_url), esc_html__('Open store API status', 'multi-store-sync-for-woocommerce'));
        printf('<a href="%s">%s</a>', esc_url($dismiss_url), esc_html__('Hide until something changes', 'multi-store-sync-for-woocommerce'));
        echo '</p></div>';
    }

    public function handle_dismiss(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The nonce is verified below before anything is stored.
        if (!isset($_GET['wc_mss_dismiss_api_notice'])) {
            return;
        }
        check_admin_referer('wc_mss_dismiss_api_notice');
        if (!current_user_can('manage_woocommerce')) {
            return;
        }

        $hash = sanitize_key(wp_unslash($_GET['wc_mss_dismiss_api_notice']));
        update_user_meta(get_current_user_id(), self::DISMISS_META, $hash);
        wp_safe_redirect(remove_query_arg(['wc_mss_dismiss_api_notice', '_wpnonce']));
        exit;
    }

    /**
     * Changes when a store or its status changes, so a hidden notice comes
     * back for a new problem but not for the same one.
     */
    private static function problems_hash(array $problems): string {
        $key = [];
        foreach ($problems as $store_url => $problem) {
            $key[] = $store_url . '=' . $problem['status'];
        }
        sort($key);

        return md5(implode('|', $key));
    }
}
