<?php
/**
 * WooCommerce Multi-Store API Client
 *
 * Handles communication with WooCommerce REST API v3
 *
 * @package WC_Multi_Store_Sync
 */

// Exit if accessed directly
if (!defined('ABSPATH')) {
    exit;
}

/**
 * WooCommerce REST API Client Class
 */
class WC_Multi_Store_API_Client {

    public const AUTH_METHOD_BASIC = 'basic_auth';
    public const AUTH_METHOD_QUERY_STRING = 'query_string';

    /** Maximum image payload held in memory during proxy uploads (20 MiB). */
    const int MAX_IMAGE_BYTES = 20 * 1024 * 1024;

    /**
     * Default configuration constants
     */
    const int DEFAULT_MAX_RETRIES = 3;
    const int DEFAULT_RETRY_DELAY_BASE = 2;
    const int DEFAULT_TIMEOUT = 60;
    const int DEFAULT_BATCH_SIZE = 100;
    const int BACKOFF_MULTIPLIER = 2;

    /** Seconds allowed to open the TCP/TLS connection, separate from the total timeout. */
    const int CONNECT_TIMEOUT = 10;

    /**
     * A retry starts only while the call has used less than this many seconds,
     * so one call takes at most about RETRY_WINDOW + DEFAULT_TIMEOUT seconds
     * and a background worker is not held for minutes by one slow store.
     */
    const int RETRY_WINDOW = 30;

    /** Longest Retry-After (seconds) honoured inside a call; longer waits are left to the queue. */
    const int MAX_RETRY_AFTER = 30;

    /**
     * Error codes that describe the store or its connection rather than the
     * data in one request. Only these count toward the circuit breaker.
     */
    const array STORE_LEVEL_ERRORS = [
        'network_error', 'http_request_failed', 'timeout', 'connect_error', 'dns_error', 'ssl_error',
        'server_error', 'rate_limit', 'auth_error', 'waf_blocked', 'html_response', 'polluted_json',
        'empty_response', 'redirect_detected', 'json_decode_error', 'invalid_response',
        'unexpected_list_response', 'max_retries_exceeded',
    ];

    /**
     * Details of the last request: HTTP status, retries, duration of the last
     * attempt and the remote error code. Read by track_request().
     * @var array<string, mixed>
     */
    private array $last_meta = [];

    private static bool $curl_hook_registered = false;

    /**
     * Rate limiting constants
     * WooCommerce REST API typically allows ~25 requests per second
     * We're more conservative to avoid hitting limits
     */
    const int RATE_LIMIT_REQUESTS = 20;      // Max requests per window
    const int RATE_LIMIT_WINDOW = 10;        // Window size in seconds
    const int RATE_LIMIT_PAUSE = 1;          // Pause duration when limit reached (seconds)

    /**
     * Transient key prefix for cross-process rate limit state.
     * Key format: wc_mss_rl_{md5(store_url)}  (42 chars — within WP limits)
     */
    const string RATE_LIMIT_TRANSIENT_PREFIX = 'wc_mss_rl_';

    /**
     * Object-cache group used when a persistent backend (Redis/Memcached) is
     * available. The cache key embeds a per-window bucket so stale data
     * expires automatically when the key rotates.
     */
    const string RATE_LIMIT_CACHE_GROUP = 'wc_mss_rate_limits';

    /**
     * Per-process timestamp cache — fast path, avoids a transient read on every
     * request when the process itself is well within the limit.
     * @var array<string, float[]>
     */
    private static array $request_timestamps = [];

    /**
     * API version
     */
    private string $api_version = 'wc/v3';

    /**
     * Max retry attempts
     */
    private int $max_retries;

    /**
     * Retry delay base in seconds
     */
    private int $retry_delay_base;

    /**
     * Constructor
     *
     * @param string $store_url Store URL
     * @param string $consumer_key Consumer Key
     * @param string $consumer_secret Consumer Secret
     * @param string $auth_method Authentication method (query_string or basic_auth)
     * @param int $timeout Request timeout in seconds (defaults to DEFAULT_TIMEOUT)
     * @param bool $verify_ssl Verify SSL certificate
     */
    public function __construct(
        private string $store_url = '',
        private string $consumer_key = '',
        private string $consumer_secret = '',
        private string $auth_method = 'query_string',
        private ?int $timeout = null,
        private bool $verify_ssl = true,
        private string $wp_username = '',
        private string $wp_app_password = '',
    ) {
        $this->store_url = rtrim($this->store_url, '/');
        $this->timeout = $this->timeout ?? self::DEFAULT_TIMEOUT;
        $this->max_retries = self::DEFAULT_MAX_RETRIES;
        $this->retry_delay_base = self::DEFAULT_RETRY_DELAY_BASE;
    }

    /**
     * Build a client for a store from its stored config array.
     *
     * auth_method is a global setting (Settings > Authentication Method) —
     * there is no per-store override field in the Add/Edit Store admin form —
     * so it's read from WC_Multi_Store_Settings here rather than from $config.
     *
     * @param string $store_url Store URL
     * @param array $config Store config: consumer_key/consumer_secret, optionally
     *                       wp_username/wp_app_password (used only for the
     *                       WP-core media-upload endpoint)
     * @return self
     */
    public static function for_store(string $store_url, array $config): self {
        return new self(
            $store_url,
            $config['consumer_key'] ?? '',
            $config['consumer_secret'] ?? '',
            WC_Multi_Store_Settings::get('auth_method', 'basic_auth'),
            null,
            true,
            $config['wp_username'] ?? '',
            $config['wp_app_password'] ?? '',
        );
    }

    /**
     * Sanitize error message to remove potential sensitive data like API keys
     *
     * Public and static so every layer that persists or forwards error text
     * (queue table, sync history, notifications) can redact secrets too.
     *
     * @param string $message Error message
     * @return string Sanitized message
     */
    public static function sanitize_error_message(string $message): string {
        // Credentials passed in a query string.
        $message = preg_replace('/\b(consumer_key|consumer_secret|password|token|oauth_signature)=[^&\s"\']+/i', '$1=[REDACTED]', $message);

        // WooCommerce REST keys (ck_… / cs_…).
        $message = preg_replace('/\b(?:ck|cs)_[A-Za-z0-9]{8,}\b/', '[REDACTED]', $message);

        // Authorization header values.
        $message = preg_replace('/\b(Basic|Bearer)\s+[A-Za-z0-9+\/=._-]+/', '$1 [REDACTED]', $message);

        // WordPress application passwords: six groups of four characters.
        $message = preg_replace('/\b(?=[A-Za-z ]{0,28}\d)(?:[A-Za-z0-9]{4} ){5}[A-Za-z0-9]{4}\b/', '[REDACTED]', $message);

        // Long opaque tokens that mix letters and digits. Shorter values and
        // words with underscores stay readable, so WooCommerce error codes
        // (woocommerce_rest_cannot_edit) and SKUs survive in logs.
        $message = preg_replace('/\b(?=[A-Za-z0-9]*\d)(?=[A-Za-z0-9]*[A-Za-z])[A-Za-z0-9]{32,}\b/', '[REDACTED]', $message);

        return $message;
    }

    /**
     * Return a copy of a WP_Error with its message redacted. Transport errors
     * (cURL timeouts etc.) embed the full request URL, which carries the
     * consumer key and secret when auth_method is query_string — those must
     * never leave the client.
     *
     * @param WP_Error $error Error to redact
     * @return WP_Error Copy with a sanitized message, same code and data
     */
    private function redact_error(WP_Error $error): WP_Error {
        return new WP_Error(
            $error->get_error_code(),
            self::sanitize_error_message($error->get_error_message()),
            $error->get_error_data()
        );
    }

    /**
     * Build API endpoint URL
     *
     * @param string $endpoint Endpoint path
     * @return string Full URL
     */
    private function build_url(string $endpoint): string {
        $endpoint = ltrim($endpoint, '/');
        $url = $this->store_url . '/wp-json/' . $this->api_version . '/' . $endpoint;

        // Add authentication to query string if needed
        if ($this->auth_method === 'query_string') {
            $url = add_query_arg([
                'consumer_key' => $this->consumer_key,
                'consumer_secret' => $this->consumer_secret,
            ], $url);
        }

        return $url;
    }

    /**
     * Get request headers
     *
     * @return array Headers
     */
    private function get_headers(): array {
        $headers = [
            'Content-Type' => 'application/json',
            'Connection' => 'keep-alive', // Reuse TCP connections for better performance
        ];

        // Add basic auth header if needed
        if ($this->auth_method === 'basic_auth') {
            $headers['Authorization'] = 'Basic ' . base64_encode($this->consumer_key . ':' . $this->consumer_secret);
        }

        return $headers;
    }

    /**
     * Track API request for usage statistics
     *
     * @param string $endpoint Endpoint path
     * @param string $method HTTP method
     * @param float $start_time Request start time
     * @param mixed $response Response data
     * @param int|null $request_size Request body size
     */
    private function track_request(string $endpoint, string $method, float $start_time, mixed $response, ?int $request_size = null): void {
        $meta = $this->last_meta;
        // Duration of the last attempt is the real latency; the total, which
        // includes backoff sleeps, would hide a slow store behind retries.
        $response_time = $meta['attempt_ms'] ?? round((microtime(true) - $start_time) * 1000);

        $result = [
            'response_time' => (int) $response_time,
            'request_size' => $request_size,
            'response_size' => $meta['bytes'] ?? null,
            'success' => true,
            'status_code' => $meta['status'] ?? null,
            'error_message' => null,
            'error_code' => null,
            'error_category' => null,
            'retries' => (int) ($meta['retries'] ?? 0),
        ];

        if (is_wp_error($response)) {
            $category = self::error_category($response);
            $error_data = $response->get_error_data();
            $result['success'] = false;
            $result['error_message'] = self::sanitize_error_message($response->get_error_message());
            $result['error_category'] = $category;
            $wc_code = is_array($error_data) && is_string($error_data['wc_code'] ?? null) ? $error_data['wc_code'] : '';
            $result['error_code'] = substr($wc_code !== '' ? $wc_code : $category, 0, 64);
            $result['status_code'] = is_array($error_data) && isset($error_data['status']) ? (int) $error_data['status'] : null;
            if (in_array($category, self::STORE_LEVEL_ERRORS, true)) {
                WC_Multi_Store_Circuit_Breaker::note_store_failure($this->store_url, $category);
            }
        } else {
            $result['status_code'] ??= 200;
        }

        // Fire the tracking action
        do_action('wc_mss_api_request', $this->store_url, $endpoint, $method, $result);
    }

    /**
     * Name the kind of failure, refining transport errors by their cURL code.
     *
     * @param WP_Error $error Error from this client
     * @return string Category such as timeout, connect_error, waf_blocked or client_error
     */
    public static function error_category(WP_Error $error): string {
        $code = (string) $error->get_error_code();
        if ($code !== 'http_request_failed' && $code !== 'network_error') {
            return $code;
        }

        $message = $error->get_error_message();
        return match (true) {
            (bool) preg_match('/cURL error 28\b|timed out/i', $message) => 'timeout',
            (bool) preg_match('/cURL error 6\b|resolve host/i', $message) => 'dns_error',
            (bool) preg_match('/cURL error 7\b|connection refused|failed to connect/i', $message) => 'connect_error',
            (bool) preg_match('/cURL error (35|51|58|60|77)\b|SSL/i', $message) => 'ssl_error',
            default => $code,
        };
    }

    /**
     * Common wp_remote_* arguments. Writes never follow redirects: a 301/302
     * turns a POST into a GET, which on WooCommerce returns a product list
     * with HTTP 200 instead of creating or updating anything.
     *
     * @param string $method HTTP method
     * @return array Request arguments
     */
    private function request_args(string $method = 'GET'): array {
        self::register_curl_hook();

        $args = [
            'timeout' => $this->timeout,
            'headers' => $this->get_headers(),
            'sslverify' => $this->verify_ssl,
            'wc_mss_connect_timeout' => self::CONNECT_TIMEOUT,
        ];
        if ($method !== 'GET') {
            $args['redirection'] = 0;
        }

        return $args;
    }

    private static function register_curl_hook(): void {
        if (!self::$curl_hook_registered && function_exists('add_action')) {
            add_action('http_api_curl', [self::class, 'apply_connect_timeout'], 10, 2);
            self::$curl_hook_registered = true;
        }
    }

    /**
     * Give this plugin's requests a short connect timeout so an unreachable
     * store fails in seconds rather than after the full request timeout.
     *
     * @param mixed $handle cURL handle
     * @param mixed $args   Parsed request arguments
     */
    public static function apply_connect_timeout(mixed $handle, mixed $args): void {
        if (is_array($args) && !empty($args['wc_mss_connect_timeout']) && function_exists('curl_setopt') && defined('CURLOPT_CONNECTTIMEOUT')) {
            curl_setopt($handle, CURLOPT_CONNECTTIMEOUT, (int) $args['wc_mss_connect_timeout']);
        }
    }

    /**
     * Writes return one object. A JSON list means the request reached a
     * collection route, almost always because a redirect turned it into a GET.
     *
     * @param array|WP_Error $response Processed response
     * @param string $method HTTP method
     * @param string $endpoint Endpoint path
     * @return array|WP_Error
     */
    private function expect_object(array|\WP_Error $response, string $method, string $endpoint): array|\WP_Error {
        if (is_array($response) && $response !== [] && array_is_list($response)) {
            return new WP_Error(
                'unexpected_list_response',
                sprintf(
                    '%s %s returned a list instead of one object. The request was probably redirected and turned into a read; check that the store URL is the final address (https, www).',
                    $method,
                    $endpoint
                ),
                ['status' => $this->last_meta['status'] ?? 200]
            );
        }

        return $response;
    }

    /**
     * Check and enforce rate limit before making a request.
     *
     * Two-layer sliding window:
     *   1. In-memory (this process) — zero-overhead fast path.
     *   2. Transient (shared across PHP-FPM workers) — cross-process visibility.
     *
     * The two layers are merged on each check: the union of in-memory timestamps
     * and the transient value gives each worker full visibility into all recent
     * requests, regardless of which worker made them.
     *
     * Race-condition note: the transient read-modify-write is not atomic (no
     * Redis MULTI/EXEC or MySQL SELECT … FOR UPDATE). In the worst case, a burst
     * of concurrent workers may undercount by up to (pool_size − 1) requests
     * within a single window.  For the typical small-store PHP-FPM pool (≤ 20
     * workers) this is acceptable and vastly better than the previous per-process
     * approach which provided zero cross-process protection.
     */
    private function enforce_rate_limit(): void {
        $store_key     = md5($this->store_url);
        $transient_key = self::RATE_LIMIT_TRANSIENT_PREFIX . $store_key;
        $now           = microtime(true);

        $wait_time = $this->sliding_window_record($store_key, $transient_key, $now);

        if ($wait_time > 0.0) {
            WC_Multi_Store_Logger::write(sprintf(
                'Rate limit reached for %s (%d/%d requests in %ds window), waiting %.2fs',
                $this->store_url,
                self::RATE_LIMIT_REQUESTS,
                self::RATE_LIMIT_REQUESTS,
                self::RATE_LIMIT_WINDOW,
                $wait_time
            ), 'debug');

            usleep((int)($wait_time * 1_000_000));

            // Re-record after the wait with a fresh timestamp.
            $this->sliding_window_record($store_key, $transient_key, microtime(true));
        }
    }

    /**
     * Merge in-memory + transient timestamps, prune the window, check the limit,
     * and — if not over limit — record the current request.
     *
     * When a persistent object cache is available (Redis/Memcached), takes a
     * fast path that uses wp_cache_add + wp_cache_incr — atomic, O(1), and
     * with zero wp_options I/O. Otherwise falls back to the transient-backed
     * sliding window.
     *
     * @param string $store_key     md5 of store URL (in-memory array key)
     * @param string $transient_key WordPress transient key
     * @param float  $now           Current microtime
     * @return float Seconds to wait (0.0 = no wait needed, request was recorded)
     */
    private function sliding_window_record(string $store_key, string $transient_key, float $now): float {
        // Fast path: atomic counter in a persistent object cache, no DB I/O.
        if (function_exists('wp_using_ext_object_cache') && wp_using_ext_object_cache()) {
            return $this->cache_window_record($store_key, $now);
        }

        return $this->transient_window_record($store_key, $transient_key, $now);
    }

    /**
     * Fixed-window counter backed by the persistent object cache.
     *
     * The bucket key rotates every RATE_LIMIT_WINDOW seconds; the cache
     * backend's atomic incr() avoids the read-modify-write race that affects
     * the transient path. Trade-off: traffic can burst at bucket boundaries,
     * which is acceptable for "be polite to remote" usage.
     *
     * @param string $store_key md5 of store URL
     * @param float  $now       Current microtime
     * @return float Seconds to wait (0.0 = no wait needed)
     */
    private function cache_window_record(string $store_key, float $now): float {
        $window    = self::RATE_LIMIT_WINDOW;
        $bucket    = (int) floor($now / $window);
        $cache_key = 'rl_' . $store_key . '_' . $bucket;

        wp_cache_add($cache_key, 0, self::RATE_LIMIT_CACHE_GROUP, $window + 2);
        $count = wp_cache_incr($cache_key, 1, self::RATE_LIMIT_CACHE_GROUP);

        // Non-persistent backend (incr unsupported / counter lost): allow the
        // request rather than wedging the caller. The transient path would
        // catch a real burst on the next call.
        if ($count === false) {
            return 0.0;
        }

        if ($count > self::RATE_LIMIT_REQUESTS) {
            $bucket_end = (float) (($bucket + 1) * $window);
            return max((float) self::RATE_LIMIT_PAUSE, $bucket_end - $now + 0.1);
        }

        return 0.0;
    }

    /**
     * Transient-backed sliding window (used when no persistent object cache).
     *
     * Known limitation: the transient read-modify-write is not atomic across
     * PHP-FPM workers. Under concurrent load a worker may undercount requests
     * by up to (pool_size - 1). Acceptable for typical store sizes.
     *
     * @param string $store_key     md5 of store URL
     * @param string $transient_key WordPress transient key
     * @param float  $now           Current microtime
     * @return float Seconds to wait (0.0 = no wait needed, request was recorded)
     */
    private function transient_window_record(string $store_key, string $transient_key, float $now): float {
        $window_start = $now - self::RATE_LIMIT_WINDOW;

        // In-memory timestamps for this process (may include entries other
        // processes have never seen).
        $local = self::$request_timestamps[$store_key] ?? [];

        // Persisted timestamps written by other (or this) process earlier.
        $persisted = get_transient($transient_key);
        $persisted = is_array($persisted) ? $persisted : [];

        // Merge, deduplicate (defending against the same timestamp appearing in
        // both layers after this process's last write), and prune. Skip sort —
        // we only need the oldest, which min() computes in O(N).
        $merged = array_values(array_unique(array_merge($local, $persisted)));
        $merged = array_values(array_filter($merged, fn($ts) => $ts > $window_start));

        if (count($merged) >= self::RATE_LIMIT_REQUESTS) {
            return max((float) self::RATE_LIMIT_PAUSE, (min($merged) + self::RATE_LIMIT_WINDOW) - $now + 0.1);
        }

        // Record the request in both layers.
        $merged[] = $now;

        self::$request_timestamps[$store_key] = $merged;
        set_transient($transient_key, $merged, self::RATE_LIMIT_WINDOW + 2);

        return 0.0;
    }

    /**
     * Get store URL
     *
     * @return string Store URL
     */
    public function get_store_url(): string {
        return $this->store_url;
    }


    /**
     * Make GET request
     *
     * @param string $endpoint Endpoint path
     * @param array $params Query parameters
     * @return array|WP_Error Response array or WP_Error
     */
    public function get(string $endpoint, array $params = []): array|\WP_Error {
        $this->enforce_rate_limit();
        $this->last_meta = [];
        $start_time = microtime(true);

        $response = $this->execute_with_retry(function() use ($endpoint, $params) {
            $url = $this->build_url($endpoint);

            // Add additional query parameters
            if (!empty($params)) {
                $url = add_query_arg($params, $url);
            }

            $response = wp_remote_get($url, $this->request_args('GET'));

            return $this->process_response($response);
        });

        $this->track_request($endpoint, 'GET', $start_time, $response);

        return $response;
    }

    /**
     * Make POST request
     *
     * @param string $endpoint Endpoint path
     * @param array $data Request body data
     * @return array|WP_Error Response array or WP_Error
     */
    public function post(string $endpoint, array $data = []): array|\WP_Error {
        $this->enforce_rate_limit();
        $this->last_meta = [];
        $start_time = microtime(true);
        $body = json_encode($data);
        $request_size = strlen($body);

        $response = $this->execute_with_retry(function() use ($endpoint, $body) {
            $url = $this->build_url($endpoint);

            $args = $this->request_args('POST');
            $args['body'] = $body;

            $response = wp_remote_post($url, $args);

            return $this->expect_object($this->process_response($response), 'POST', $endpoint);
        });

        $this->track_request($endpoint, 'POST', $start_time, $response, $request_size);

        return $response;
    }

    /**
     * Make PUT request
     *
     * @param string $endpoint Endpoint path
     * @param array $data Request body data
     * @return array|WP_Error Response array or WP_Error
     */
    public function put(string $endpoint, array $data = []): array|\WP_Error {
        $this->enforce_rate_limit();
        $this->last_meta = [];
        $start_time = microtime(true);
        $body = json_encode($data);
        $request_size = strlen($body);

        $response = $this->execute_with_retry(function() use ($endpoint, $body) {
            $url = $this->build_url($endpoint);

            $args = $this->request_args('PUT');
            $args['method'] = 'PUT';
            $args['body'] = $body;

            $response = wp_remote_request($url, $args);

            return $this->expect_object($this->process_response($response), 'PUT', $endpoint);
        });

        $this->track_request($endpoint, 'PUT', $start_time, $response, $request_size);

        return $response;
    }

    /**
     * Make DELETE request
     *
     * @param string $endpoint Endpoint path
     * @param array $params Query parameters
     * @return array|WP_Error Response array or WP_Error
     */
    public function delete(string $endpoint, array $params = []): array|\WP_Error {
        $this->enforce_rate_limit();
        $this->last_meta = [];
        $start_time = microtime(true);

        $response = $this->execute_with_retry(function() use ($endpoint, $params) {
            $url = $this->build_url($endpoint);

            if (!empty($params)) {
                $url = add_query_arg($params, $url);
            }

            $args = $this->request_args('DELETE');
            $args['method'] = 'DELETE';

            return $this->process_response(wp_remote_request($url, $args));
        });

        $this->track_request($endpoint, 'DELETE', $start_time, $response);

        return $response;
    }

    /**
     * Process API response
     *
     * @param array|WP_Error $response Response from wp_remote_*
     * @return array|WP_Error Processed response or WP_Error
     */
    private function process_response(array|\WP_Error $response): array|\WP_Error {
        if (is_wp_error($response)) {
            return $this->redact_error($response);
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = (string) wp_remote_retrieve_body($response);
        // A UTF-8 byte order mark makes json_decode fail but carries no meaning.
        if (str_starts_with($body, "\xEF\xBB\xBF")) {
            $body = substr($body, 3);
        }
        $this->last_meta['status'] = $code;
        $this->last_meta['bytes'] = strlen($body);

        // Writes do not follow redirects (see request_args()); report them.
        if ($code >= 300 && $code < 400) {
            $location = (string) wp_remote_retrieve_header($response, 'location');
            $location = $location !== '' ? strtok($location, '?') : 'an unknown address';
            return new WP_Error(
                'redirect_detected',
                self::sanitize_error_message(sprintf(
                    'The remote store redirected the request (HTTP %d to %s). Set the store URL to the final address; redirects turn writes into reads.',
                    $code,
                    $location
                )),
                ['status' => $code]
            );
        }

        // Check for HTTP errors first, before JSON parsing
        // This handles cases where servers return HTML error pages (e.g., 403 from firewalls/CDNs)
        if ($code >= 400) {
            $error_code = $this->categorize_error($code, $response);
            $wc_code = '';

            // Try to parse JSON to get a proper error message from the API
            $data = json_decode($body, true);

            if (json_last_error() === JSON_ERROR_NONE && is_array($data) && isset($data['message']) && is_string($data['message'])) {
                // Valid JSON with error message from WooCommerce API
                $message = $data['message'];
                $wc_code = is_string($data['code'] ?? null) ? sanitize_key($data['code']) : '';
            } else {
                // Non-JSON response (HTML error page, etc.) - provide meaningful error based on status
                $message = $this->get_http_error_message($code, $body);
                $data = null;
                $waf = $this->detect_waf($body, $response);
                if ($waf !== null) {
                    $error_code = 'waf_blocked';
                    $message = sprintf('%s (HTTP %d)', $waf, $code);
                } elseif (($title = self::html_title($body)) !== '') {
                    $message .= ': "' . $title . '"';
                }
            }

            $error_data = [
                'status' => $code,
                'data' => $data,
                'body_preview' => self::sanitize_error_message(substr($body, 0, 200)),
                'wc_code' => $wc_code,
            ];
            $retry_after = self::parse_retry_after((string) wp_remote_retrieve_header($response, 'retry-after'));
            if ($retry_after !== null) {
                $error_data['retry_after'] = $retry_after;
            }

            return new WP_Error(
                $error_code,
                // The message can come from the remote response body and
                // reflect the request URL — redact before returning it.
                self::sanitize_error_message($message),
                $error_data
            );
        }

        // For success responses, parse JSON
        $data = json_decode($body, true);

        // Check for JSON decode errors on success responses
        if (json_last_error() !== JSON_ERROR_NONE) {
            return $this->describe_non_json($code, $body, $response, json_last_error_msg());
        }

        if (!is_array($data)) {
            return new WP_Error('invalid_response', sprintf('Expected a JSON object or array (HTTP %d)', $code), ['status' => $code]);
        }

        return $data;
    }

    /**
     * Explain a successful HTTP status whose body is not JSON. The usual
     * causes each need a different fix on the remote store, so name them.
     *
     * @param int $code HTTP status
     * @param string $body Response body
     * @param array $response Raw response
     * @param string $json_error json_last_error_msg()
     * @return WP_Error
     */
    private function describe_non_json(int $code, string $body, array $response, string $json_error): WP_Error {
        $data = ['status' => $code, 'body_preview' => self::sanitize_error_message(substr($body, 0, 200))];
        $trimmed = ltrim($body);

        if ($trimmed === '') {
            return new WP_Error('empty_response', sprintf('The remote store returned an empty response (HTTP %d). This is usually a PHP fatal error on the remote store; check its PHP error log.', $code), $data);
        }

        $waf = $this->detect_waf($body, $response);
        if ($waf !== null) {
            return new WP_Error('waf_blocked', sprintf('%s (HTTP %d)', $waf, $code), $data);
        }

        // Text printed before the JSON (PHP notices, debug output from a plugin).
        $json_start = strcspn($body, '{[');
        if ($json_start > 0 && $json_start < strlen($body)) {
            json_decode(substr($body, $json_start), true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $prefix = trim(preg_replace('/\s+/', ' ', strip_tags(substr($body, 0, min($json_start, 300)))));
                return new WP_Error(
                    'polluted_json',
                    self::sanitize_error_message(sprintf(
                        'The remote store printed text before the JSON response (HTTP %d): "%s". This is usually a PHP notice or warning; turn off display_errors or fix the plugin on the remote store.',
                        $code,
                        mb_substr($prefix, 0, 150)
                    )),
                    $data
                );
            }
        }

        if (str_starts_with($trimmed, '<')) {
            $title = self::html_title($body);
            $hint = stripos($body, 'maintenance') !== false
                ? 'The remote store appears to be in maintenance mode'
                : 'The remote store returned an HTML page instead of JSON; check maintenance mode, caching, security plugins or a login redirect';
            return new WP_Error(
                'html_response',
                self::sanitize_error_message(sprintf('%s (HTTP %d)%s', $hint, $code, $title !== '' ? ': "' . $title . '"' : '')),
                $data
            );
        }

        return new WP_Error('json_decode_error', sprintf('Invalid JSON response: %s (HTTP %d)', $json_error, $code), $data);
    }

    /**
     * Recognise firewall and CDN challenge pages.
     *
     * @param string $body Response body
     * @param array $response Raw response
     * @return string|null Description, or null when no firewall is recognised
     */
    private function detect_waf(string $body, array $response): ?string {
        $header = static fn(string $name): string => strtolower((string) wp_remote_retrieve_header($response, $name));
        $sample = substr($body, 0, 5000);

        if ($header('cf-mitigated') !== '' || preg_match('/Just a moment\.\.\.|cf-chl-|Attention Required! \| Cloudflare|cf-browser-verification/i', $sample)) {
            return 'Cloudflare blocked the request with a challenge page. Allow this server\'s IP or the /wp-json/ path in Cloudflare';
        }
        if ($header('x-sucuri-id') !== '' || stripos($sample, 'Sucuri WebSite Firewall') !== false) {
            return 'The Sucuri firewall blocked the request. Allowlist this server\'s IP in Sucuri';
        }
        if (stripos($sample, 'wordfence') !== false) {
            return 'Wordfence blocked the request. Allowlist this server\'s IP in Wordfence on the remote store';
        }
        if (preg_match('/mod_?security|Imunify360|Request Rejected|Access Denied - Sucuri/i', $sample)) {
            return 'A web application firewall blocked the request. Ask the remote host to allowlist this server\'s IP';
        }

        return null;
    }

    /**
     * Title of an HTML page, for error messages.
     */
    private static function html_title(string $body): string {
        if (!preg_match('/<title[^>]*>(.*?)<\/title>/is', substr($body, 0, 10000), $m)) {
            return '';
        }
        $title = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($m[1]), ENT_QUOTES)));

        return mb_substr($title, 0, 100);
    }

    /**
     * Seconds from a Retry-After header (delta seconds or an HTTP date).
     */
    private static function parse_retry_after(string $value): ?int {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (ctype_digit($value)) {
            return (int) $value;
        }
        $timestamp = strtotime($value);

        return $timestamp === false ? null : max(0, $timestamp - time());
    }

    /**
     * Get a human-readable error message based on HTTP status code
     *
     * @param int $code HTTP status code
     * @param string $body Response body
     * @return string Human-readable error message
     */
    private function get_http_error_message(int $code, string $body): string {
        $message = match ($code) {
            400 => 'Bad request - the server could not understand the request',
            401 => 'Unauthorized - invalid or missing API credentials',
            403 => 'Forbidden - access denied. Check API credentials and permissions, or the server may be blocking requests (firewall/CDN)',
            404 => 'Not found - the requested resource does not exist',
            405 => 'Method not allowed',
            408 => 'Request timeout',
            429 => 'Too many requests - rate limit exceeded',
            500 => 'Internal server error',
            502 => 'Bad gateway - the server received an invalid response',
            503 => 'Service unavailable - the server is temporarily overloaded or under maintenance',
            504 => 'Gateway timeout',
            default => null,
        };

        if ($message !== null) {
            return sprintf('%s (HTTP %d)', $message, $code);
        }

        return sprintf('HTTP error %d', $code);
    }

    /**
     * Categorize error based on HTTP status code and response
     *
     * @param int $code HTTP status code
     * @param array|WP_Error $response Response
     * @return string Error code
     */
    private function categorize_error(int $code, array|\WP_Error $response): string {
        // Network/connection errors (always retryable)
        if (is_wp_error($response)) {
            $error_code = $response->get_error_code();
            if (in_array($error_code, ['http_request_failed', 'connect_error', 'timeout'])) {
                return 'network_error';
            }
        }

        // Categorize by HTTP status code
        return match (true) {
            $code >= 500 => 'server_error',             // Retryable
            $code === 429 => 'rate_limit',              // Retryable with delay
            $code === 408 => 'timeout',                 // Retryable
            $code === 401, $code === 403 => 'auth_error', // Not retryable
            $code === 404 => 'not_found',               // Not retryable
            $code >= 400 => 'client_error',             // Not retryable
            default => 'api_error',
        };
    }

    /**
     * Check if error is transient (retryable)
     *
     * @param mixed $error Error object
     * @return bool True if error is transient
     */
    private function is_transient_error(mixed $error): bool {
        if (!is_wp_error($error)) {
            return false;
        }

        $transient_codes = [
            'network_error',
            'server_error',
            'rate_limit',
            'timeout',
            'http_request_failed',
        ];

        return in_array($error->get_error_code(), $transient_codes, true)
            && self::error_category($error) !== 'ssl_error';
    }

    /**
     * Execute request with retry logic
     *
     * @param callable $callback Request callback function
     * @param array $args Callback arguments
     * @return array|WP_Error Response or error
     */
    private function execute_with_retry(callable $callback, array $args = []): array|\WP_Error {
        $attempt = 0;
        $started = microtime(true);

        while ($attempt < $this->max_retries) {
            $attempt++;

            $attempt_start = microtime(true);
            $response = $callback(...$args);
            $this->last_meta['attempt_ms'] = (int) round((microtime(true) - $attempt_start) * 1000);
            $this->last_meta['retries'] = $attempt - 1;

            // Success - return response
            if (!is_wp_error($response)) {
                return $response;
            }

            // Check if error is retryable
            if (!$this->is_transient_error($response)) {
                // Permanent error - don't retry
                return $this->redact_error($response);
            }

            // Calculate exponential backoff delay, with jitter (0-1 s) to
            // prevent a thundering herd.
            $delay = $this->retry_delay_base * pow(self::BACKOFF_MULTIPLIER, $attempt - 1) + mt_rand(0, 1000) / 1000;

            $error_data = $response->get_error_data();
            $retry_after = is_array($error_data) && isset($error_data['retry_after']) ? (int) $error_data['retry_after'] : null;
            if ($retry_after !== null) {
                $delay = max($delay, (float) $retry_after);
            }

            $stop_reason = match (true) {
                $attempt >= $this->max_retries => '',
                $retry_after !== null && $retry_after > self::MAX_RETRY_AFTER => sprintf('server asked to retry after %ds', $retry_after),
                (microtime(true) - $started) + $delay > self::RETRY_WINDOW => 'retry window used up',
                default => null,
            };

            if ($stop_reason !== null) {
                if (!is_array($error_data)) {
                    $error_data = ['original_data' => $error_data];
                }
                $error_data['retry_attempts'] = $attempt;
                $suffix = ' (after ' . $attempt . ' attempts' . ($stop_reason !== '' ? '; ' . $stop_reason : '') . ')';
                return new WP_Error(
                    $response->get_error_code(),
                    self::sanitize_error_message($response->get_error_message()) . $suffix,
                    $error_data
                );
            }

            // Log retry attempt with sanitized message to avoid exposing credentials
            WC_Multi_Store_Logger::write(sprintf(
                'Retry attempt %d/%d after %0.2fs for %s: %s',
                $attempt,
                $this->max_retries,
                $delay,
                $this->store_url,
                self::sanitize_error_message($response->get_error_message())
            ), 'warning');

            // Sleep before retry
            usleep((int) round($delay * 1000000));
        }

        return new WP_Error('max_retries_exceeded', 'Maximum retry attempts exceeded');
    }

    // ========================================
    // Product Operations
    // ========================================

    /**
     * Get products
     *
     * @param string $search Search term (SKU or slug)
     * @param string $search_type Search type ('sku' or 'slug')
     * @param array $params Additional parameters
     * @return array|WP_Error Products array or WP_Error
     */
    public function get_products(string $search = '', string $search_type = 'sku', array $params = []): array|\WP_Error {
        $default_params = [
            'per_page' => self::DEFAULT_BATCH_SIZE,
        ];

        if (!empty($search)) {
            if ($search_type === 'sku') {
                $default_params['sku'] = $search;
            } else {
                $default_params['slug'] = $search;
            }
        }

        $params = wp_parse_args($params, $default_params);

        return $this->get('products', $params);
    }

    /**
     * Get single product
     *
     * @param int $product_id Product ID
     * @return array|WP_Error Product data or WP_Error
     */
    public function get_product(int $product_id): array|\WP_Error {
        return $this->get('products/' . $product_id);
    }

    /**
     * Create product
     *
     * @param array $data Product data
     * @return array|WP_Error Created product data or WP_Error
     */
    public function create_product(array $data): array|\WP_Error {
        return $this->post('products', $data);
    }

    /**
     * Update product
     *
     * @param int $product_id Product ID
     * @param array $data Product data
     * @return array|WP_Error Updated product data or WP_Error
     */
    public function update_product(int $product_id, array $data): array|\WP_Error {
        return $this->put('products/' . $product_id, $data);
    }

    /**
     * Delete product
     *
     * @param int $product_id Product ID
     * @param bool $force Force delete (bypass trash)
     * @return array|WP_Error Deleted product data or WP_Error
     */
    public function delete_product(int $product_id, bool $force = false): array|\WP_Error {
        $params = ['force' => $force];
        return $this->delete('products/' . $product_id, $params);
    }

    // ========================================
    // Product Variation Operations
    // ========================================

    /**
     * Get product variations
     *
     * @param int $product_id Product ID
     * @param array $params Additional parameters
     * @return array|WP_Error Variations array or WP_Error
     */
    public function get_product_variations(int $product_id, array $params = []): array|\WP_Error {
        $default_params = [
            'per_page' => self::DEFAULT_BATCH_SIZE,
        ];

        $params = wp_parse_args($params, $default_params);

        $endpoint = 'products/' . $product_id . '/variations';
        // Explicit page requests retain their single-page semantics. Syncs
        // need the entire set to avoid re-creating variations after page one.
        return isset($params['page'])
            ? $this->get($endpoint, $params)
            : $this->get_all_paginated($endpoint, $params, 0);
    }

    /**
     * Delete product variation
     *
     * @param int $product_id Product ID
     * @param int $variation_id Variation ID
     * @param bool $force Force delete
     * @return array|WP_Error Deleted variation data or WP_Error
     */
    public function delete_product_variation(int $product_id, int $variation_id, bool $force = false): array|\WP_Error {
        $params = ['force' => $force];
        return $this->delete('products/' . $product_id . '/variations/' . $variation_id, $params);
    }

    // ========================================
    // Image Upload Operations
    // ========================================

    /**
     * Upload an image to the remote store via WordPress REST API media endpoint
     *
     * Reads the image file from local disk and sends it as binary data to
     * POST /wp-json/wp/v2/media. No custom endpoint or plugin needed on the
     * receiving side — just standard WordPress REST API.
     *
     * Authentication: WooCommerce consumer key/secret — WC_REST_Authentication
     * hooks into determine_current_user for ALL REST routes, so the API key
     * user is authenticated automatically.
     *
     * @param array $image_info {file_path|url, filename, mime_type} from WC_Multi_Store_Image_Proxy::get_image_data()
     * @return array|WP_Error WordPress media response with 'id' on success
     */
    public function upload_image(array $image_info): array|\WP_Error {
        $this->enforce_rate_limit();
        $this->last_meta = [];
        $start_time = microtime(true);

        if (isset($image_info['file_path'])) {
            if (!file_exists($image_info['file_path']) || !is_readable($image_info['file_path'])) {
                return new \WP_Error('file_read_error', 'Could not read image file: ' . $image_info['file_path']);
            }
            $file_size = filesize($image_info['file_path']);
            if ($file_size === false || $file_size > self::MAX_IMAGE_BYTES) {
                return new \WP_Error('image_too_large', 'Image exceeds the 20 MiB upload limit.');
            }
            $file_contents = file_get_contents($image_info['file_path']);
            if ($file_contents === false) {
                return new \WP_Error('file_read_error', 'Could not read image file: ' . $image_info['file_path']);
            }
        } else {
            // Image stored externally — fetch via HTTP
            $remote = wp_safe_remote_get($image_info['url'], [
                'timeout' => 30,
                'sslverify' => $this->verify_ssl,
                'limit_response_size' => self::MAX_IMAGE_BYTES + 1,
            ]);
            if (is_wp_error($remote)) {
                return new \WP_Error('image_fetch_error', 'Could not fetch image from URL: ' . $image_info['url']);
            }
            $content_type = wp_remote_retrieve_header($remote, 'content-type');
            $allowed_image_types = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif'];
            if (!in_array(strtok($content_type, ';'), $allowed_image_types, true)) {
                return new \WP_Error('invalid_image_type', 'Remote URL did not return a valid image (content-type: ' . $content_type . '): ' . $image_info['url']);
            }
            $file_contents = wp_remote_retrieve_body($remote);
            if ($file_contents === '') {
                return new \WP_Error('image_fetch_empty', 'Empty response fetching image from URL: ' . $image_info['url']);
            }
            if (strlen($file_contents) > self::MAX_IMAGE_BYTES) {
                return new \WP_Error('image_too_large', 'Remote image exceeds the 20 MiB upload limit.');
            }
        }

        $request_size = strlen($file_contents);

        $url = $this->store_url . '/wp-json/wp/v2/media';

        // wp/v2/media is a WordPress core endpoint — requires WordPress credentials.
        // Use Application Password (username:app_password) if configured, as WooCommerce
        // API keys (ck_xxx:cs_xxx) are not valid WordPress usernames and will be rejected.
        if (!empty($this->wp_username) && !empty($this->wp_app_password)) {
            $media_auth = base64_encode($this->wp_username . ':' . $this->wp_app_password);
        } else {
            $media_auth = base64_encode($this->consumer_key . ':' . $this->consumer_secret);
        }

        $headers = [
            'Content-Type' => $image_info['mime_type'],
            'Content-Disposition' => 'attachment; filename="' . $image_info['filename'] . '"',
            'Authorization' => 'Basic ' . $media_auth,
        ];

        $args = $this->request_args('POST');
        $args['headers'] = $headers;
        $args['body'] = $file_contents;
        $attempt_start = microtime(true);
        $response = wp_remote_post($url, $args);
        $this->last_meta['attempt_ms'] = (int) round((microtime(true) - $attempt_start) * 1000);

        $result = $this->expect_object($this->process_response($response), 'POST', 'wp/v2/media');
        $this->track_request('wp/v2/media', 'POST', $start_time, $result, $request_size);

        return $result;
    }

    // ========================================
    // Category Operations
    // ========================================

    /**
     * Get categories
     *
     * @param string $slug Category slug
     * @param array $params Additional parameters
     * @return array|WP_Error Categories array or WP_Error
     */
    public function get_categories(string $slug = '', array $params = []): array|\WP_Error {
        $default_params = [
            'per_page' => self::DEFAULT_BATCH_SIZE,
        ];

        if (!empty($slug)) {
            $default_params['slug'] = $slug;
        }

        $params = wp_parse_args($params, $default_params);

        return $this->get('products/categories', $params);
    }

    /**
     * Create category
     *
     * @param array $data Category data
     * @return array|WP_Error Created category data or WP_Error
     */
    public function create_category(array $data): array|\WP_Error {
        return $this->post('products/categories', $data);
    }

    /**
     * Delete category
     *
     * @param int $category_id Category ID
     * @param bool $force Force delete
     * @return array|WP_Error Deleted category data or WP_Error
     */
    public function delete_category(int $category_id, bool $force = false): array|\WP_Error {
        $params = ['force' => $force];
        return $this->delete('products/categories/' . $category_id, $params);
    }

    // ========================================
    // Tag Operations
    // ========================================

    /**
     * Get tags
     *
     * @param string $slug Tag slug
     * @param array $params Additional parameters
     * @return array|WP_Error Tags array or WP_Error
     */
    public function get_tags(string $slug = '', array $params = []): array|\WP_Error {
        $default_params = [
            'per_page' => self::DEFAULT_BATCH_SIZE,
        ];

        if (!empty($slug)) {
            $default_params['slug'] = $slug;
        }

        $params = wp_parse_args($params, $default_params);

        return $this->get('products/tags', $params);
    }

    /**
     * Create tag
     *
     * @param array $data Tag data
     * @return array|WP_Error Created tag data or WP_Error
     */
    public function create_tag(array $data): array|\WP_Error {
        return $this->post('products/tags', $data);
    }

    /**
     * Delete tag
     *
     * @param int $tag_id Tag ID
     * @param bool $force Force delete
     * @return array|WP_Error Deleted tag data or WP_Error
     */
    public function delete_tag(int $tag_id, bool $force = false): array|\WP_Error {
        $params = ['force' => $force];
        return $this->delete('products/tags/' . $tag_id, $params);
    }

    // ========================================
    // Attribute Operations
    // ========================================

    /**
     * Get global product attributes (e.g. Color, Size)
     *
     * @param array $params Additional parameters
     * @return array|WP_Error Attributes array or WP_Error
     */
    public function get_attributes(array $params = []): array|\WP_Error {
        $default_params = [
            'per_page' => self::DEFAULT_BATCH_SIZE,
        ];

        $params = wp_parse_args($params, $default_params);

        return $this->get('products/attributes', $params);
    }

    // ========================================
    // Batch Term Operations
    // ========================================

    /**
     * Batch create/update/delete categories
     *
     * @param array $batch Batch data with 'create', 'update', 'delete' keys
     * @return array|WP_Error Batch result or WP_Error
     */
    public function batch_categories(array $batch): array|\WP_Error {
        return self::validate_batch($batch) ?? $this->post('products/categories/batch', $batch);
    }

    /**
     * Batch create/update/delete tags
     *
     * @param array $batch Batch data with 'create', 'update', 'delete' keys
     * @return array|WP_Error Batch result or WP_Error
     */
    public function batch_tags(array $batch): array|\WP_Error {
        return self::validate_batch($batch) ?? $this->post('products/tags/batch', $batch);
    }

    /**
     * Validate a batch payload before sending: must be a non-empty array,
     * and its combined create/update/delete items must fit the WooCommerce
     * batch endpoint's 100-item limit. Shared by all batch_*() methods.
     *
     * @param array $batch Batch data with 'create', 'update', 'delete' keys
     * @return WP_Error|null Error if invalid, null if the batch is valid
     */
    private static function validate_batch(array $batch): ?WP_Error {
        if (empty($batch) || !is_array($batch)) {
            return new WP_Error('invalid_batch', 'Invalid batch data');
        }

        $total = 0;
        $total += isset($batch['create']) ? count($batch['create']) : 0;
        $total += isset($batch['update']) ? count($batch['update']) : 0;
        $total += isset($batch['delete']) ? count($batch['delete']) : 0;

        if ($total > 100) {
            return new WP_Error('batch_too_large', 'Batch size exceeds 100 items');
        }

        return null;
    }

    // ========================================
    // Order Operations (Optional - for future use)
    // ========================================

    /**
     * Get orders
     *
     * @param array $params Query parameters
     * @return array|WP_Error Orders array or WP_Error
     */
    public function get_orders(array $params = []): array|\WP_Error {
        $default_params = [
            'per_page' => self::DEFAULT_BATCH_SIZE,
        ];

        $params = wp_parse_args($params, $default_params);

        return $this->get('orders', $params);
    }

    // ========================================
    // Batch Operations
    // ========================================

    /**
     * Batch operations for product variations (mixed create/update/delete)
     * Reduces API calls by up to 50x when syncing multiple variations
     *
     * @param int $product_id Parent product ID
     * @param array $batch Batch data with 'create', 'update', 'delete' keys
     * @return array|WP_Error Batch results or WP_Error
     */
    public function batch_product_variations(int $product_id, array $batch): array|\WP_Error {
        return self::validate_batch($batch) ?? $this->post('products/' . $product_id . '/variations/batch', $batch);
    }

    // ========================================
    // Paginated Retrieval
    // ========================================

    /**
     * Get all products with automatic pagination
     *
     * Follows the X-WP-TotalPages header to retrieve all pages.
     * Use this when you need the complete product list (e.g., verification).
     *
     * @param array $params Query parameters (per_page defaults to 100)
     * @param int $max_pages Safety limit on pages to fetch (0 = unlimited)
     * @return array|WP_Error All products or WP_Error
     */
    public function get_all_products(array $params = [], int $max_pages = 50): array|\WP_Error {
        return $this->get_all_paginated('products', $params, $max_pages);
    }

    /**
     * Stream each page of a paginated WooCommerce REST API endpoint to a callback.
     *
     * Lets callers process pages one at a time without ever holding the full
     * accumulated result set in memory. The callback receives ($page_items, $page_number)
     * and may return false to stop pagination early.
     *
     * @param string   $endpoint    API endpoint
     * @param array    $params      Query parameters
     * @param callable $on_page     fn(array $items, int $page) — return false to stop
     * @param int      $max_pages   Safety limit (0 = unlimited)
     * @return WP_Error|null        WP_Error on transport / HTTP / JSON failure, null on success
     */
    private function paginate_each(string $endpoint, array $params, callable $on_page, int $max_pages = 50): ?\WP_Error {
        $params['per_page'] = $params['per_page'] ?? self::DEFAULT_BATCH_SIZE;
        $params['page'] = 1;

        $pages_fetched = 0;

        do {
            $this->enforce_rate_limit();
            $this->last_meta = [];
            $start_time = microtime(true);

            $url = $this->build_url($endpoint);
            $url = add_query_arg($params, $url);

            $raw_response = wp_remote_get($url, $this->request_args('GET'));

            if (is_wp_error($raw_response)) {
                $this->track_request($endpoint, 'GET', $start_time, $raw_response);
                return $this->redact_error($raw_response);
            }

            $code = wp_remote_retrieve_response_code($raw_response);
            if ($code >= 400) {
                $processed = $this->process_response($raw_response);
                $this->track_request($endpoint, 'GET', $start_time, $processed);
                return $processed instanceof \WP_Error ? $processed : new \WP_Error('http_error', 'HTTP ' . $code);
            }

            $body = wp_remote_retrieve_body($raw_response);
            if (str_starts_with($body, "\xEF\xBB\xBF")) {
                $body = substr($body, 3);
            }
            $this->last_meta['status'] = $code;
            $this->last_meta['bytes'] = strlen($body);
            $data = json_decode($body, true);

            if (json_last_error() !== JSON_ERROR_NONE) {
                $error = $this->describe_non_json($code, $body, $raw_response, json_last_error_msg());
                $error = new \WP_Error($error->get_error_code(), $error->get_error_message() . ' on page ' . $params['page'], $error->get_error_data());
                $this->track_request($endpoint, 'GET', $start_time, $error);
                return $error;
            }
            // Collection endpoints must return a JSON list of objects. An
            // error-shaped object or scalar must not become a partial catalogue.
            if (!is_array($data) || !array_is_list($data) || !str_starts_with(ltrim($body), '[')
                || count(array_filter($data, 'is_array')) !== count($data)) {
                $error = new \WP_Error('invalid_response', 'Expected a JSON list of objects on page ' . $params['page']);
                $this->track_request($endpoint, 'GET', $start_time, $error);
                return $error;
            }

            $this->track_request($endpoint, 'GET', $start_time, $data);

            $current_page = (int) $params['page'];
            $continue = $on_page($data, $current_page);
            $pages_fetched++;

            if ($continue === false) {
                break;
            }

            $total_pages = (int) wp_remote_retrieve_header($raw_response, 'x-wp-totalpages');
            $params['page']++;

            $has_more = !empty($data) && (
                ($total_pages > 0 && $params['page'] <= $total_pages) ||
                ($total_pages === 0 && count($data) >= $params['per_page'])
            );

            if ($max_pages > 0 && $pages_fetched >= $max_pages) {
                WC_Multi_Store_Logger::write(sprintf(
                    'Pagination safety limit reached: %d pages fetched for %s',
                    $pages_fetched,
                    $endpoint
                ), 'warning');
                break;
            }
        } while ($has_more);

        return null;
    }

    /**
     * Get all items from a paginated WooCommerce REST API endpoint.
     *
     * Thin wrapper around paginate_each() that accumulates the full result set.
     * Prefer paginate_each() directly when working with large catalogues.
     *
     * @param string $endpoint API endpoint
     * @param array $params Query parameters
     * @param int $max_pages Safety limit (0 = unlimited)
     * @return array|WP_Error All items or WP_Error on first failure
     */
    private function get_all_paginated(string $endpoint, array $params = [], int $max_pages = 50): array|\WP_Error {
        $all_items = [];
        $err = $this->paginate_each(
            $endpoint,
            $params,
            function (array $page) use (&$all_items): void {
                array_push($all_items, ...$page);
            },
            $max_pages
        );

        return $err ?? $all_items;
    }

    /**
     * Stream pages of products through a callback. Public wrapper around paginate_each().
     *
     * Use this when iterating large remote catalogues (10k+ products) to avoid
     * loading the whole list into memory. The callback receives one page at a time;
     * return false to stop early.
     *
     * @param array    $params    Query parameters (per_page defaults to 100)
     * @param callable $on_page   fn(array $items, int $page) — return false to stop
     * @param int      $max_pages Safety limit (0 = unlimited)
     * @return WP_Error|null      WP_Error on first failure, null on success
     */
    public function stream_products(array $params, callable $on_page, int $max_pages = 50): ?\WP_Error {
        return $this->paginate_each('products', $params, $on_page, $max_pages);
    }

    // ========================================
    // Utility Methods
    // ========================================

    /**
     * Cheap liveness check: one product ID, one attempt, short timeout.
     *
     * @return bool|WP_Error True when the products endpoint answers with a list
     */
    public function probe(): bool|\WP_Error {
        $saved = [$this->max_retries, $this->timeout];
        $this->max_retries = 1;
        $this->timeout = 15;
        try {
            $result = $this->get('products', ['per_page' => 1, '_fields' => 'id']);
        } finally {
            [$this->max_retries, $this->timeout] = $saved;
        }

        if (is_wp_error($result)) {
            return $result;
        }

        return array_is_list($result)
            ? true
            : new WP_Error('invalid_response', 'The products endpoint did not return a list.');
    }

    /**
     * Check that the API key may write, without changing anything: an empty
     * batch is a no-op for a read/write key and a 401 for a read-only key.
     *
     * @return bool|WP_Error True when writes are allowed
     */
    public function check_write_access(): bool|\WP_Error {
        $saved = $this->max_retries;
        $this->max_retries = 1;
        try {
            $result = $this->post('products/batch', ['create' => [], 'update' => [], 'delete' => []]);
        } finally {
            $this->max_retries = $saved;
        }

        return is_wp_error($result) ? $result : true;
    }

    /**
     * Test connection to store
     *
     * @return bool|WP_Error True if connection successful, WP_Error otherwise
     */
    public function test_connection(): bool|\WP_Error {
        $result = $this->get('system_status');

        if (is_wp_error($result)) {
            return $result;
        }

        return true;
    }

}
