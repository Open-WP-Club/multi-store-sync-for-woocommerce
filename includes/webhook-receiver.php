<?php
/**
 * Webhook Receiver
 * Handles incoming webhooks from remote WooCommerce stores for order-based stock synchronization
 *
 * @package WC_Multi_Store_Sync
 */

if (!defined('ABSPATH')) {
    exit;
}

class WC_Multi_Store_Webhook_Receiver {

    /**
     * Rate limit: maximum requests per minute per IP
     */
    const int RATE_LIMIT_MAX_REQUESTS = 100;

    /**
     * Rate limit window in seconds
     */
    const int RATE_LIMIT_WINDOW = 60;

    private const string RECEIPT_PREFIX = 'wc_mss_wh_order_';
    private const string PROPAGATION_PREFIX = 'wc_mss_wh_stock_pending_';
    private const string PROPAGATION_CURSOR = 'wc_mss_wh_stock_cursor';

    /**
     * Flag to indicate webhook processing is in progress.
     * Used instead of define() so it can be reset after each webhook.
     *
     * @var bool
     */
    public static bool $is_processing_webhook = false;

    /**
     * Constructor
     */
    public function __construct() {
        add_action('rest_api_init', $this->register_routes(...));
        add_action(WC_Multi_Store_Action_Scheduler_Manager::ACTION_HOOK_QUEUE, $this->retry_stock_propagation(...), 5);
    }

    /**
     * Check rate limiting for incoming requests
     *
     * @param bool $has_credentials Whether the request presented any auth
     *                              material (a signature or secret header).
     * @return bool|WP_Error True if allowed, WP_Error if rate limited
     */
    private function check_rate_limit(bool $has_credentials): bool|WP_Error {
        $client_ip = WC_Multi_Store_Webhook_Logger::get_client_ip();
        $rate_key = 'wc_mss_webhook_rate_' . md5($client_ip);

        // Use wp_cache_add + wp_cache_incr for atomic increment when a persistent
        // object cache (Redis/Memcached) is active. Falls back to transients otherwise.
        $cache_group = 'wc_mss_rate_limits';
        $current_count = false;
        if (wp_using_ext_object_cache()) {
            wp_cache_add($rate_key, 0, $cache_group, self::RATE_LIMIT_WINDOW);
            $current_count = wp_cache_incr($rate_key, 1, $cache_group);
        }

        if ($current_count === false) {
            // Non-persistent object cache: fall back to transients (best-effort).
            $current_count = (int) get_transient($rate_key);
            set_transient($rate_key, $current_count + 1, self::RATE_LIMIT_WINDOW);
            $current_count++;
        }

        if ($current_count > self::RATE_LIMIT_MAX_REQUESTS) {
            WC_Multi_Store_Logger::write(
                sprintf('Rate limit exceeded for IP: %s (%d requests)', $client_ip, $current_count),
                'warning'
            );
            // Log to webhook logger — but only for credential-bearing requests.
            // Rate limiting runs before auth, so logging every rejected request
            // would hand credential-less floods a free DB write per request.
            // The file log above still records every event.
            if ($has_credentials) {
                WC_Multi_Store_Webhook_Logger::log_rate_limited($client_ip, $current_count);
            }
            return new WP_Error(
                'rate_limit_exceeded',
                __('Too many requests. Please try again later.', 'multi-store-sync-for-woocommerce'),
                ['status' => 429]
            );
        }

        return true;
    }

    /**
     * Register REST API routes for webhooks
     */
    public function register_routes(): void {
        register_rest_route('wc-multi-store-sync/v1', '/webhook/order', [
            'methods' => 'POST',
            'callback' => $this->handle_order_webhook(...),
            'permission_callback' => $this->verify_webhook_signature(...),
        ]);

        register_rest_route('wc-multi-store-sync/v1', '/webhook/test', [
            'methods' => 'POST',
            'callback' => $this->handle_test_webhook(...),
            'permission_callback' => $this->verify_webhook_signature(...),
        ]);
    }

    /**
     * Verify webhook signature for security
     *
     * @param WP_REST_Request $request
     * @return bool|WP_Error
     */
    public function verify_webhook_signature(WP_REST_Request $request): bool|WP_Error {
        // Read the auth material up front so credential-less scanner noise can
        // be told apart from real auth attempts (see the DB logging below).
        // The signature headers carry a base64 HMAC-SHA256 of the payload and
        // never put the shared secret on the wire; the clear-secret header is
        // a legacy bearer kept for backward compatibility.
        $signature = (string) $request->get_header('x-wc-webhook-signature'); // WooCommerce standard
        $mss_signature = (string) $request->get_header('x-wc-mss-signature'); // custom integrations
        $store_secret = (string) $request->get_header('x-wc-mss-secret'); // legacy clear bearer
        $has_credentials = ($signature !== '' || $mss_signature !== '' || $store_secret !== '');

        // Check rate limiting first
        $rate_check = $this->check_rate_limit($has_credentials);
        if (is_wp_error($rate_check)) {
            return $rate_check;
        }

        // Get webhook secret from settings
        $settings = WC_Multi_Store_Settings::get_webhook_settings();
        $webhook_secret = $settings['webhook_secret'] ?? '';

        // If no secret is set, reject the request
        if (empty($webhook_secret)) {
            WC_Multi_Store_Logger::write('Webhook rejected: No webhook secret configured', 'error');
            // Only credential-bearing attempts are worth a DB row; requests
            // with no auth material must not be able to flood webhook_logs.
            if ($has_credentials) {
                WC_Multi_Store_Webhook_Logger::log_auth_failed(
                    'Webhook secret not configured',
                    WC_Multi_Store_Webhook_Logger::get_client_ip()
                );
            }
            return new WP_Error(
                'webhook_not_configured',
                __('Webhook receiver is not configured. Please set up webhook secret in settings.', 'multi-store-sync-for-woocommerce'),
                ['status' => 503]
            );
        }

        // Prefer payload signatures over the clear-secret bearer below: an
        // HMAC can pass through proxies and access logs without leaking the
        // key, while x-wc-mss-secret travels in clear and any middlebox that
        // records headers captures it permanently. When a signature header is
        // present it is authoritative — the body must match it.
        if ($signature !== '' || $mss_signature !== '') {
            // Verify signature (base64 encoded HMAC-SHA256 of the payload)
            $payload = $request->get_body();
            $calculated_signature = base64_encode(hash_hmac('sha256', $payload, $webhook_secret, true));
            $provided_signature = $signature !== '' ? $signature : $mss_signature;

            if (!hash_equals($calculated_signature, $provided_signature)) {
                $reason = $signature !== '' ? 'Invalid WooCommerce signature' : 'Invalid payload signature';
                WC_Multi_Store_Logger::write('Webhook rejected: ' . $reason, 'error');
                WC_Multi_Store_Webhook_Logger::log_auth_failed(
                    $reason,
                    WC_Multi_Store_Webhook_Logger::get_client_ip()
                );
                return new WP_Error(
                    'invalid_signature',
                    __('Invalid webhook signature.', 'multi-store-sync-for-woocommerce'),
                    ['status' => 401]
                );
            }
        } elseif ($store_secret !== '') {
            // Legacy clear-secret bearer, kept for backward compatibility —
            // prefer the signature headers above. The presented value is never
            // written to any log (Webhook_Logger::log() redacts it as well).
            if (!hash_equals($webhook_secret, $store_secret)) {
                WC_Multi_Store_Logger::write('Webhook rejected: Invalid secret', 'error');
                WC_Multi_Store_Webhook_Logger::log_auth_failed(
                    'Invalid custom secret',
                    WC_Multi_Store_Webhook_Logger::get_client_ip()
                );
                return new WP_Error(
                    'invalid_secret',
                    __('Invalid webhook secret.', 'multi-store-sync-for-woocommerce'),
                    ['status' => 401]
                );
            }
        } else {
            // Unsigned WooCommerce activation ping (WC_Webhook::deliver_ping): core POSTs
            // `webhook_id=<id>` with a `Hookshot` User-Agent and no signature when a
            // webhook is created or activated, and refuses to save the webhook unless
            // the delivery URL answers 200. Every part of that request is forgeable, so
            // the exemption is kept as narrow as possible: only the order route (the one
            // WooCommerce pings), only for a registered store, and the handler answers a
            // ping with a constant 200 and no side effects (see handle_order_webhook()).
            // Anything beyond that — anything that reads stock or writes to the
            // database — must never be reachable through this branch.
            if ($this->is_ping_request($request) && $this->is_ping_route($request)) {
                $store_url = (string) $request->get_param('store_url');
                if ($store_url !== '' && $this->is_store_registered($store_url)) {
                    return true;
                }
            }

            // No credentials at all: file-log only. A DB row per anonymous
            // request would let anyone fill the webhook log table without ever
            // authenticating.
            WC_Multi_Store_Logger::write('Webhook rejected: No signature or secret provided', 'error');
            return new WP_Error(
                'missing_auth',
                __('Missing webhook authentication.', 'multi-store-sync-for-woocommerce'),
                ['status' => 401]
            );
        }

        return true;
    }

    /**
     * Handle test webhook (for setup verification)
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function handle_test_webhook(WP_REST_Request $request): WP_REST_Response {
        $store_url = $request->get_param('store_url');

        WC_Multi_Store_Logger::write(sprintf(
            'Test webhook received from: %s',
            $store_url ?? 'unknown'
        ));

        return new WP_REST_Response([
            'success' => true,
            'message' => 'Webhook receiver is working correctly!',
            'timestamp' => current_time('mysql'),
        ], 200);
    }

    /**
     * Handle order webhook from remote store
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error
     */
    public function handle_order_webhook(WP_REST_Request $request): WP_REST_Response|WP_Error {
        $start_time = microtime(true);

        // Get order data from webhook payload
        $order_data = $request->get_json_params();

        // Get store URL from query parameter
        $store_url = $request->get_param('store_url');

        // WooCommerce webhook ping (sent upon webhook creation/activation), delivered
        // as `webhook_id=<id>` in a form body or as JSON. Pings can reach this handler
        // unauthenticated (see verify_webhook_signature()), so this branch must stay
        // free of side effects: no stock access, no database writes, a file-log line only.
        if ($this->is_ping_request($request)) {
            $webhook_id = $request->get_param('webhook_id') ?? ($order_data['webhook_id'] ?? null);
            WC_Multi_Store_Logger::write(sprintf(
                'Webhook ping received successfully from: %s (Webhook ID: %s)',
                is_string($store_url) ? $store_url : 'unknown',
                is_scalar($webhook_id) ? (string) $webhook_id : 'unknown'
            ));
            return new WP_REST_Response([
                'success' => true,
                'message' => 'Webhook ping received successfully.',
                'webhook_id' => $webhook_id,
            ], 200);
        }

        // Validate required data
        if (empty($order_data)) {
            WC_Multi_Store_Logger::write('Webhook rejected: Empty order data', 'error');
            WC_Multi_Store_Webhook_Logger::log_validation_error(
                'Empty order data',
                $store_url
            );
            return new WP_Error(
                'empty_data',
                __('Empty order data received.', 'multi-store-sync-for-woocommerce'),
                ['status' => 400]
            );
        }

        if (!is_string($store_url) || $store_url === '') {
            WC_Multi_Store_Logger::write('Webhook rejected: Missing store_url parameter', 'error');
            WC_Multi_Store_Webhook_Logger::log_validation_error(
                'Missing store_url parameter',
                null,
                $order_data
            );
            return new WP_Error(
                'missing_store_url',
                __('Missing store_url parameter.', 'multi-store-sync-for-woocommerce'),
                ['status' => 400]
            );
        }

        // Verify store URL is registered
        if (!$this->is_store_registered($store_url)) {
            WC_Multi_Store_Logger::write(sprintf(
                'Webhook rejected: Store not registered: %s',
                $store_url
            ), 'error');
            WC_Multi_Store_Webhook_Logger::log_validation_error(
                'Store not registered: ' . $store_url,
                $store_url,
                $order_data
            );
            return new WP_Error(
                'unknown_store',
                __('Store is not registered in the system.', 'multi-store-sync-for-woocommerce'),
                ['status' => 403]
            );
        }

        // Check if order-based stock sync is enabled
        $webhook_settings = WC_Multi_Store_Settings::get_webhook_settings();
        if (empty($webhook_settings['enabled'])) {
            return new WP_REST_Response([
                'success' => false,
                'message' => 'Order-based stock sync is disabled.',
            ], 200); // Return 200 to avoid webhook retries
        }


        // Extract order ID and status
        $order_id = isset($order_data['id']) && is_scalar($order_data['id']) ? absint($order_data['id']) : 0;
        $order_status = isset($order_data['status']) && is_string($order_data['status'])
            ? sanitize_text_field($order_data['status'])
            : '';
        $line_items = $order_data['line_items'] ?? [];

        if ($order_id <= 0 || $order_status === '' || !is_array($line_items)) {
            WC_Multi_Store_Logger::write('Webhook rejected: Invalid order payload', 'error');
            WC_Multi_Store_Webhook_Logger::log_validation_error(
                'Order ID, status, and line_items array are required',
                $store_url,
                $order_data
            );
            return new WP_Error(
                'invalid_order_data',
                __('Invalid order payload.', 'multi-store-sync-for-woocommerce'),
                ['status' => 400]
            );
        }

        // Check if this order status should trigger stock sync
        $trigger_statuses = $webhook_settings['trigger_statuses'] ?? ['processing', 'completed'];
        if (!is_array($trigger_statuses)) {
            $trigger_statuses = ['processing', 'completed'];
        }

        if (!in_array($order_status, $trigger_statuses)) {
            WC_Multi_Store_Logger::write(sprintf(
                'Order #%d from %s skipped: Status "%s" not in trigger list',
                $order_id,
                $store_url,
                $order_status
            ));
            return new WP_REST_Response([
                'success' => true,
                'message' => 'Order status not configured for stock sync.',
                'order_id' => $order_id,
                'status' => $order_status,
            ], 200);
        }

        if (empty($line_items)) {
            return new WP_REST_Response([
                'success' => true,
                'message' => 'Order has no line items.',
                'order_id' => $order_id,
            ], 200);
        }

        // One stock deduction per canonical store/order, independent of status.
        // A unique insert-only option_name atomically claims the order before any
        // stock writes. No TTL: pending claims after crashes need manual stock
        // reconciliation before an operator removes them to allow a safe retry.
        $store_url = untrailingslashit($store_url);
        $order_key = md5($store_url . '|' . $order_id);
        $claim_key = self::RECEIPT_PREFIX . $order_key;
        $dedup_key = 'wc_mss_wh_seen_' . md5($store_url . '|' . $order_id . '|' . $order_status);
        global $wpdb;
        // INSERT IGNORE never updates an existing receipt; add_option() uses an
        // upsert and cannot safely provide this claim under concurrent requests.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic durable claim; clear the corresponding option caches immediately below.
        $claimed = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            $claim_key,
            serialize(['state' => 'pending'])
        ));
        wp_cache_delete($claim_key, 'options');
        wp_cache_delete('notoptions', 'options');
        if ($claimed !== 1) {
            $claim = get_option($claim_key, []);
            if (is_array($claim) && ($claim['state'] ?? '') === 'completed') {
                return $this->duplicate_order_response($order_id);
            }
            $propagated = $this->process_propagation_job($order_key);
            if ($propagated === true) {
                return $this->duplicate_order_response($order_id);
            }
            if ($propagated === false) {
                return $this->pending_propagation_response(['order_id' => $order_id, 'duplicate' => true]);
            }
            wp_cache_delete($claim_key, 'options');
            $claim = get_option($claim_key, []);
            if (is_array($claim) && ($claim['state'] ?? '') === 'completed') {
                return $this->duplicate_order_response($order_id);
            }
            return new WP_Error(
                'order_processing_pending',
                __('Order stock processing is pending reconciliation. Please retry later.', 'multi-store-sync-for-woocommerce'),
                ['status' => 503]
            );
        }

        // Honor pre-upgrade markers for both standard trigger statuses and
        // both accepted URL spellings, then promote them to durable receipts.
        foreach (array_unique(array_merge(['processing', 'completed', $order_status], $trigger_statuses)) as $legacy_status) {
            if (!is_string($legacy_status)) {
                continue;
            }
            foreach ([$store_url, $store_url . '/'] as $legacy_url) {
                $legacy_key = 'wc_mss_wh_seen_' . md5($legacy_url . '|' . $order_id . '|' . $legacy_status);
                if (get_transient($legacy_key) !== false) {
                    update_option($claim_key, ['state' => 'completed'], false);
                    return $this->duplicate_order_response($order_id);
                }
            }
        }

        WC_Multi_Store_Logger::write(sprintf(
            'Processing order webhook: Order #%d from %s (status: %s, items: %d)',
            $order_id,
            $store_url,
            $order_status,
            count($line_items)
        ));

        // Log order received
        WC_Multi_Store_Webhook_Logger::log_order_received($order_data, $store_url, WC_Multi_Store_Webhook_Logger::get_client_ip());

        // Process stock deduction
        try {
            $result = $this->process_stock_deduction($order_id, $line_items, $store_url);
        } catch (\Throwable $e) {
            // The durable pending claim stays in place: stock may already have
            // changed before a downstream failure. Never replay it blindly.
            WC_Multi_Store_Logger::write('Order webhook processing interrupted: ' . $e->getMessage(), 'error');
            return new WP_Error('order_processing_interrupted', __('Order processing requires reconciliation.', 'multi-store-sync-for-woocommerce'), ['status' => 503]);
        } finally {
            // Always reset the webhook processing flag so subsequent
            // stock changes in this request are handled normally
            self::$is_processing_webhook = false;
        }

        $duration = round((microtime(true) - $start_time) * 1000, 2);

        if (is_wp_error($result)) {
            WC_Multi_Store_Logger::write(sprintf(
                'Order webhook failed: Order #%d from %s - %s (took %dms)',
                $order_id,
                $store_url,
                $result->get_error_message(),
                $duration
            ), 'error');

            return $result;
        }

        WC_Multi_Store_Logger::write(sprintf(
            'Order webhook deduction finished: Order #%d from %s - %d products processed (took %dms)',
            $order_id,
            $store_url,
            $result['products_processed'],
            $duration
        ));

        if (!empty($result['deducted_products'])) {
            $products = [];
            foreach ($result['deducted_products'] as $deducted) {
                $products[(int) $deducted['product_id']] = null;
            }

            // Persist the work before any queue write. Retries only enqueue
            // absolute stock updates and never re-enter order deduction.
            if (!update_option(self::PROPAGATION_PREFIX . $order_key, [
                'products' => $products,
                'product_data' => array_column($result['deducted_products'], null, 'product_id'),
                'order_id' => $order_id,
                'store_url' => $store_url,
                'dedup_key' => $dedup_key,
                'deductions_uncertain' => $result['deductions_uncertain'],
            ], false)) {
                WC_Multi_Store_Logger::write('Could not persist webhook stock propagation for order ' . $order_id, 'error');
                return new WP_Error(
                    'stock_propagation_not_saved',
                    __('Stock was deducted, but propagation needs reconciliation.', 'multi-store-sync-for-woocommerce'),
                    ['status' => 503]
                );
            }

            // A recurring worker may already have completed and removed the job.
            return $this->process_propagation_job($order_key) !== false
                ? new WP_REST_Response($result, 200)
                : $this->pending_propagation_response($result);
        }

        // Mark the order as handled unless every line failed. A retry is only safe when nothing
        // was deducted; after a partial success it would deduct the successful lines again.
        if ($result['products_failed'] === 0 || !empty($result['deductions_uncertain'])) {
            update_option($claim_key, ['state' => 'completed', 'deductions_uncertain' => !empty($result['deductions_uncertain'])], false);
            set_transient($dedup_key, 1, HOUR_IN_SECONDS);
        } else {
            // All failures occurred before a confirmed or possible stock write.
            delete_option($claim_key);
        }

        return new WP_REST_Response($result, 200);
    }

    private function duplicate_order_response(int $order_id): WP_REST_Response {
        return new WP_REST_Response([
            'success' => true,
            'message' => 'Duplicate webhook ignored (already processed).',
            'order_id' => $order_id,
            'duplicate' => true,
        ], 200);
    }

    /**
     * Process stock deduction for order items
     *
     * @param int $order_id Remote order ID
     * @param array $line_items Order line items
     * @param string $store_url Remote store URL
     * @return array|WP_Error
     */
    private function process_stock_deduction(int $order_id, array $line_items, string $store_url): array|WP_Error {
        $products_processed = 0;
        $products_failed = 0;
        $errors = [];
        $deducted_products = [];
        $deductions_uncertain = false;

        foreach ($line_items as $item) {
            // A negative quantity must never deduct (absint() would turn -4 into 4).
            $raw_quantity = $item['quantity'] ?? 0;
            $quantity = is_numeric($raw_quantity) && $raw_quantity > 0 ? absint($raw_quantity) : 0;
            $sku = sanitize_text_field($item['sku'] ?? '');
            $product_id = absint($item['product_id'] ?? 0);
            $variation_id = absint($item['variation_id'] ?? 0);

            if ($quantity <= 0) {
                continue;
            }

            // Find product in main store by SKU
            $main_product = null;
            if (!empty($sku)) {
                $main_product_id = wc_get_product_id_by_sku($sku);
                if ($main_product_id) {
                    $main_product = wc_get_product($main_product_id);
                }
            }

            if (!$main_product) {
                $errors[] = sprintf(
                    'Product with SKU "%s" not found in main store',
                    $sku
                );
                // Log product not found
                WC_Multi_Store_Webhook_Logger::log_product_not_found($sku, $order_id, $store_url);
                $products_failed++;
                continue;
            }

            // Deduct stock from main store. One bad line must not abort the order: earlier lines
            // are already deducted, so an escaping exception would make a retry deduct them twice.
            try {
                $deduction_result = $this->deduct_stock($main_product, $quantity, $order_id, $store_url);
            } catch (\Throwable $e) {
                $deductions_uncertain = true;
                WC_Multi_Store_Logger::write(sprintf('Stock deduction crashed for SKU %s: %s', $sku, $e->getMessage()), 'error');
                $deduction_result = new WP_Error('deduction_failed', 'Stock deduction failed unexpectedly');
            }

            if (is_wp_error($deduction_result)) {
                $errors[] = sprintf(
                    'SKU %s: %s',
                    $sku,
                    $deduction_result->get_error_message()
                );
                $products_failed++;
            } else {
                $products_processed++;
                $deducted_products[] = [
                    'product_id' => $main_product->get_id(),
                    'sku' => $sku,
                    'quantity' => $quantity,
                    'new_stock' => $deduction_result['new_stock'],
                ];
            }
        }

        $result = [
            'success' => true,
            'order_id' => $order_id,
            'store_url' => $store_url,
            'products_processed' => $products_processed,
            'products_failed' => $products_failed,
            'deductions_uncertain' => $deductions_uncertain,
        ];

        if (!empty($errors)) {
            $result['errors'] = $errors;
        }

        if (!empty($deducted_products)) {
            $result['deducted_products'] = $deducted_products;
        }

        return $result;
    }

    /**
     * Deduct stock from a product
     *
     * @param WC_Product $product Product object
     * @param int $quantity Quantity to deduct
     * @param int $order_id Remote order ID
     * @param string $store_url Remote store URL
     * @return array|WP_Error
     */
    private function deduct_stock(WC_Product $product, int $quantity, int $order_id, string $store_url): array|WP_Error {
        if (!$product->managing_stock()) {
            return new WP_Error(
                'stock_not_managed',
                sprintf('Product %s does not manage stock', $product->get_sku())
            );
        }

        $product_id = $product->get_id();
        $settings = WC_Multi_Store_Settings::get_webhook_settings();
        $allow_negative = $settings['allow_negative_stock'] ?? false;

        // Read current stock before deduction (for logging/history)
        $current_stock = (int) $product->get_stock_quantity();

        // Pre-check for negative stock (non-atomic, but avoids unnecessary work)
        if (($current_stock - $quantity) < 0 && !$allow_negative) {
            return new WP_Error(
                'insufficient_stock',
                sprintf(
                    'Insufficient stock for %s (current: %d, requested: %d)',
                    $product->get_sku(),
                    $current_stock,
                    $quantity
                )
            );
        }

        // Temporarily disable stock change hooks to prevent duplicate queueing.
        // Uses a static flag instead of define() so it can be reset after processing.
        // Hooks check this via the WC_MSS_WEBHOOK_PROCESSING constant OR this static flag.
        self::$is_processing_webhook = true;

        // Use WooCommerce CRUD for stock deduction — works with both
        // legacy postmeta and HPOS (High-Performance Order Storage).
        // wc_update_product_stock() handles cache clearing, stock status,
        // and fires appropriate hooks internally.
        global $wpdb;

        if ($allow_negative) {
            // Use WC's built-in stock reduction
            $final_stock = wc_update_product_stock($product_id, $quantity, 'decrease');
        } else {
            // Atomic deduction with floor at zero:
            // Use conditional UPDATE to prevent race conditions — only deduct
            // if sufficient stock exists. Check rows_affected to detect races.
            $table = $wpdb->postmeta;
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery -- $wpdb core postmeta table name, not user input. Batch-resolve current product SKUs without loading product objects; this query is bounded by the webhook batch.
            $rows = $wpdb->query($wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $wpdb core postmeta table name, not user input.
                "UPDATE {$table}
                 SET meta_value = CAST(meta_value AS SIGNED) - %d
                 WHERE post_id = %d AND meta_key = '_stock'
                 AND CAST(meta_value AS SIGNED) >= %d",
                $quantity,
                $product_id,
                $quantity
            ));

            if ($rows === 0) {
                // Race condition: stock was reduced by another request between
                // our pre-check and the UPDATE. Re-read and report actual stock.
                $product = wc_get_product($product_id);
                $actual_stock = $product ? (int) $product->get_stock_quantity() : 0;
                return new WP_Error(
                    'insufficient_stock',
                    sprintf(
                        'Insufficient stock for %s (current: %d, requested: %d) — concurrent deduction detected',
                        $product ? $product->get_sku() : '#' . $product_id,
                        $actual_stock,
                        $quantity
                    )
                );
            }

            // Clear caches and re-read
            wp_cache_delete($product_id, 'post_meta');
            wc_delete_product_transients($product_id);

            $product = wc_get_product($product_id);
            $final_stock = $product ? (int) $product->get_stock_quantity() : 0;

            // Update stock status via WC CRUD
            if ($product) {
                $product->set_stock_status($final_stock > 0 ? 'instock' : 'outofstock');
                $product->save();
            }
        }

        // Ensure $final_stock is an int
        $final_stock = (int) $final_stock;

        // Re-fetch product to ensure we have latest data
        $product = wc_get_product($product_id);

        // Record this stock update with tracking metadata (for centralized master approach)
        WC_Multi_Store_Stock_Update_Tracker::record_webhook_update($product->get_id(), $store_url);

        // Log the stock change
        WC_Multi_Store_Logger::write(sprintf(
            'Stock deducted: %s - Qty: %d (from %d to %d) - Remote Order #%d from %s',
            $product->get_sku(),
            $quantity,
            $current_stock,
            $final_stock,
            $order_id,
            $store_url
        ));

        // Log to webhook logger with full details
        WC_Multi_Store_Webhook_Logger::log_stock_deducted(
            $product_id,
            $product->get_sku(),
            $current_stock,
            $final_stock,
            $quantity,
            $order_id,
            $store_url
        );

        return [
            'product_id' => $product_id,
            'sku' => $product->get_sku(),
            'old_stock' => $current_stock,
            'new_stock' => $final_stock,
            'quantity_deducted' => $quantity,
        ];
    }

    private function pending_propagation_response(array $result): WP_REST_Response {
        $result['success'] = false;
        $result['propagation_pending'] = true;
        $result['message'] = __('Stock propagation is queued for retry.', 'multi-store-sync-for-woocommerce');
        return new WP_REST_Response($result, 202);
    }

    /**
     * Recover persisted propagation before the existing recurring queue run.
     */
    public function retry_stock_propagation(): void {
        if (empty(WC_Multi_Store_Settings::get_settings()['enabled'])) {
            return;
        }

        global $wpdb;
        $cursor = (int) get_option(self::PROPAGATION_CURSOR, 0);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Scan durable jobs in the WordPress options table; retries can change the set between runs.
        $jobs = $wpdb->get_results($wpdb->prepare(
            "SELECT option_id, option_name FROM {$wpdb->options}
             WHERE option_name LIKE %s AND option_id > %d ORDER BY option_id LIMIT 10",
            $wpdb->esc_like(self::PROPAGATION_PREFIX) . '%',
            $cursor
        ), ARRAY_A);
        if (!is_array($jobs)) {
            return;
        }

        // Rotate through outstanding jobs so a persistently failing store
        // does not prevent newer orders from propagating.
        $next_cursor = $cursor;
        $deadline = microtime(true) + 10;
        $visited = 0;
        foreach ($jobs as $job) {
            if (microtime(true) >= $deadline) {
                break;
            }
            $this->process_propagation_job(substr($job['option_name'], strlen(self::PROPAGATION_PREFIX)), $deadline);
            $next_cursor = (int) $job['option_id'];
            $visited++;
        }

        $next_cursor = $visited === count($jobs) && $visited < 10 ? 0 : $next_cursor;
        if ($next_cursor !== $cursor) {
            update_option(self::PROPAGATION_CURSOR, $next_cursor, false);
        }
    }

    /**
     * Resume an order's propagation without reading or changing its stock.
     *
     * @return bool|null True when queued, false when work remains, null if no job exists.
     */
    private function process_propagation_job(string $order_key, float $deadline = INF): ?bool {
        global $wpdb;
        $job_key = self::PROPAGATION_PREFIX . $order_key;
        $claim_key = self::RECEIPT_PREFIX . $order_key;
        $lock = 'wc_mss_wh_prop_' . md5($wpdb->options . '|' . $order_key);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Serialize recovery of the same job across workers and webhook duplicates.
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock)) !== 1) {
            return false;
        }

        try {
            // The caller may have cached the initial job before another
            // worker made progress. Reload it while holding the job lock.
            wp_cache_delete($job_key, 'options');
            wp_cache_delete('notoptions', 'options');
            $job = get_option($job_key, null);
            if (!is_array($job)) {
                return null;
            }

            $pending = $job['products'];
            foreach ($job['products'] as $product_id => $stores_pending) {
                if (microtime(true) >= $deadline) {
                    break;
                }
                try {
                    $queued = WC_MSS()->queue_manager->queue_webhook_stock_propagation((int) $product_id, $stores_pending);
                    $remaining = $queued['failed'];
                    if ($remaining === []) {
                        unset($pending[$product_id]);
                    } else {
                        $pending[$product_id] = $remaining;
                    }
                    if ($queued['added'] > 0) {
                        $product_data = $job['product_data'][$product_id] ?? [];
                        WC_Multi_Store_Webhook_Logger::log(WC_Multi_Store_Webhook_Log_Type::STOCK_SYNC_QUEUED->value, [
                            'product_id' => $product_id,
                            'product_sku' => $product_data['sku'] ?? null,
                            'new_stock' => $product_data['new_stock'] ?? null,
                            'remote_order_id' => $job['order_id'] ?? null,
                            'store_url' => $job['store_url'] ?? null,
                            'change_reason' => sprintf(
                                /* translators: %d: number of stores with accepted stock sync queue requests. */
                                __('Stock sync queued for %d store(s).', 'multi-store-sync-for-woocommerce'),
                                $queued['added']
                            ),
                        ]);
                    }
                } catch (\Throwable $e) {
                    WC_Multi_Store_Logger::write(sprintf(
                        'Could not enqueue webhook stock for product %d: %s',
                        $product_id,
                        WC_Multi_Store_API_Client::sanitize_error_message($e->getMessage())
                    ), 'warning');
                }
            }

            if ($pending !== $job['products']) {
                $job['products'] = $pending;
                if (!update_option($job_key, $job, false)) {
                    return false;
                }
            }
            if ($pending !== []) {
                return false;
            }

            $receipt = ['state' => 'completed', 'deductions_uncertain' => $job['deductions_uncertain']];
            if (!update_option($claim_key, $receipt, false) && get_option($claim_key) !== $receipt) {
                return false;
            }

            set_transient($job['dedup_key'], 1, HOUR_IN_SECONDS);
            delete_option($job_key);
            return true;
        } catch (\Throwable $e) {
            WC_Multi_Store_Logger::write(
                'Webhook stock propagation interrupted: ' . WC_Multi_Store_API_Client::sanitize_error_message($e->getMessage()),
                'error'
            );
            return false;
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the connection-scoped recovery lock.
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    /**
     * Check if the incoming request is a WooCommerce webhook ping (test request sent during webhook creation).
     *
     * WooCommerce core (WC_Webhook::deliver_ping) sends an unsigned test ping with body `webhook_id=<id>`
     * and User-Agent containing `Hookshot` when a webhook is created or activated.
     *
     * @param WP_REST_Request $request
     * @return bool
     */
    private function is_ping_request(WP_REST_Request $request): bool {
        $user_agent = (string) ($request->get_header('user-agent') ?: $request->get_header('user_agent'));
        $body = trim($request->get_body());
        $is_hookshot = str_contains($user_agent, 'Hookshot') || str_starts_with($user_agent, 'WooCommerce/');
        $json = (array) $request->get_json_params();
        $has_ping_body = preg_match('/^webhook_id=\d+$/', $body)
            || (count($json) === 1 && isset($json['webhook_id'])
                && is_scalar($json['webhook_id']) && ctype_digit((string) $json['webhook_id']));
        $has_ping_header = $request->get_header('x-wc-webhook-event') === 'woocommerce_webhook_ping';

        return ($is_hookshot || $has_ping_header) && $has_ping_body;
    }

    /**
     * Only the order delivery route is pinged by WooCommerce; the test route
     * keeps requiring credentials.
     *
     * @param WP_REST_Request $request
     * @return bool
     */
    private function is_ping_route(WP_REST_Request $request): bool {
        return str_ends_with(untrailingslashit((string) $request->get_route()), '/webhook/order');
    }

    /**
     * Check if a store URL is registered in the system
     *
     * @param string $store_url Store URL to check
     * @return bool
     */
    private function is_store_registered(string $store_url): bool {
        $stores = get_option('wc_multi_store_sync_stores', []);

        // Normalize URL for comparison
        $store_url = untrailingslashit($store_url);

        // Stores are keyed by URL: $stores[$url] = ['status' => 'active', ...]
        foreach ($stores as $registered_url => $config) {
            if (!isset($config['status']) || $config['status'] !== 'active') {
                continue;
            }

            if (untrailingslashit($registered_url) === $store_url) {
                return true;
            }
        }

        return false;
    }

    /**
     * Generate webhook URL for a specific store
     *
     * @param string $store_url Remote store URL
     * @return string
     */
    public static function get_webhook_url(string $store_url): string {
        return add_query_arg(
            ['store_url' => rawurlencode($store_url)],
            rest_url('wc-multi-store-sync/v1/webhook/order')
        );
    }

}
