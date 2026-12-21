<?php
// Disposable integration environment only; invoked by run.sh via WP-CLI.
if (!defined('WP_CLI') || !WP_CLI || !defined('ABSPATH') || wp_get_environment_type() !== 'local') {
    exit;
}

function mss_security_check(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$product = new WC_Product_Simple();
$product->set_name('Stock receipt regression');
$product->set_sku('MSS-SECURITY-STOCK');
$product->set_manage_stock(true);
$product->set_stock_quantity(20);
$product->save();
update_option('wc_multi_store_sync_webhook_settings', [
    'enabled' => true, 'webhook_secret' => 'disposable-integration-secret',
    'trigger_statuses' => ['processing', 'completed'], 'allow_negative_stock' => false,
]);
WC_Multi_Store_Settings::clear_static_cache();
$_SERVER['REMOTE_ADDR'] = '192.0.2.1';

$deliver = static function (int $order_id, string $store, string $status = 'processing') {
    $body = wp_json_encode([
        'id' => $order_id, 'status' => $status,
        'line_items' => [['sku' => 'MSS-SECURITY-STOCK', 'quantity' => 3]],
    ]);
    $request = new WP_REST_Request('POST', '/wc-multi-store-sync/v1/webhook/order');
    $request->set_header('content-type', 'application/json');
    $request->set_header('x-wc-webhook-signature', base64_encode(hash_hmac('sha256', $body, 'disposable-integration-secret', true)));
    $request->set_query_params(['store_url' => $store]);
    $request->set_body($body);
    return rest_do_request($request);
};

$first = $deliver(501, 'http://target');
mss_security_check($first->get_status() === 200, 'Initial webhook failed');
mss_security_check((int) wc_get_product($product->get_id())->get_stock_quantity() === 17, 'Initial stock deduction failed');
foreach ([['http://target/', 'processing'], ['http://target//', 'completed']] as [$store, $status]) {
    $response = $deliver(501, $store, $status);
    mss_security_check($response->get_status() === 200 && !empty($response->get_data()['duplicate']), 'Order receipt did not survive URL/status changes');
}
delete_transient('wc_mss_wh_seen_' . md5('http://target|501|processing'));
$response = $deliver(501, 'http://target');
mss_security_check(!empty($response->get_data()['duplicate']), 'Receipt depended on transient storage');
mss_security_check((int) wc_get_product($product->get_id())->get_stock_quantity() === 17, 'Duplicate delivery changed stock');

// An interrupted delivery must not release an order for another stock write.
$pending_key = 'wc_mss_wh_order_' . md5('http://target|502');
add_option($pending_key, ['state' => 'pending'], '', false);
$pending = $deliver(502, 'http://target');
mss_security_check($pending->get_status() === 503, 'Pending order did not fail closed');
mss_security_check((int) wc_get_product($product->get_id())->get_stock_quantity() === 17, 'Pending order changed stock');

global $wpdb;
$autoload = $wpdb->get_var($wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", 'wc_mss_wh_order_' . md5('http://target|501')));
mss_security_check(in_array($autoload, ['no', 'off'], true), 'Order receipts must not autoload');
WP_CLI::success('security: durable stock receipts');

// Simulate failure for one store after stock was deducted. The duplicate
// delivery must recover only that store's queue request.
$stock_before_propagation = (int) wc_get_product($product->get_id())->get_stock_quantity();
$stores_before_propagation = get_option('wc_multi_store_sync_stores');
$retry_store = 'https://stock-retry.invalid';
update_option('wc_multi_store_sync_stores', $stores_before_propagation + [
    $retry_store => ['store_url' => $retry_store, 'status' => 'active'],
]);
WC_Multi_Store_Settings::clear_static_cache();

$queue_table = $wpdb->prefix . WC_Multi_Store_Queue_Table::TABLE_NAME;
$log_table = $wpdb->prefix . WC_Multi_Store_Webhook_Logger::TABLE_NAME;
$queued_events = static fn (): int => (int) $wpdb->get_var(
    "SELECT COUNT(*) FROM {$log_table} WHERE remote_order_id = 503 AND log_type = 'stock_sync_queued'"
);
$queue_row = static fn (string $store): ?array => $wpdb->get_row($wpdb->prepare(
    "SELECT id, source FROM {$queue_table} WHERE product_id = %d AND store_url = %s AND status = 'pending'",
    $product->get_id(),
    $store
), ARRAY_A);
$failed_lock = 'wc_mss_enqueue_' . md5($product->get_id() . '|' . $retry_store);
$reject_enqueue = static fn (string $sql): string =>
    str_contains($sql, 'GET_LOCK') && str_contains($sql, $failed_lock) ? 'SELECT 0' : $sql;

add_filter('query', $reject_enqueue);
try {
    $partial = $deliver(503, 'http://target');
    mss_security_check($partial->get_status() === 202 && !empty($partial->get_data()['propagation_pending']), 'Partial propagation was reported as complete');
    mss_security_check((int) wc_get_product($product->get_id())->get_stock_quantity() === $stock_before_propagation - 3, 'Order did not deduct stock exactly once');
    $accepted = $queue_row('http://target');
    mss_security_check($accepted !== null && $queue_row($retry_store) === null, 'Expected exactly one successful store enqueue');
    mss_security_check($queued_events() === 1, 'Expected only the accepted queue request in the webhook log');
} finally {
    remove_filter('query', $reject_enqueue);
}

$accepted_lock = 'wc_mss_enqueue_' . md5($product->get_id() . '|http://target');
$accepted_attempts = 0;
$track_accepted_enqueue = static function (string $sql) use ($accepted_lock, &$accepted_attempts): string {
    if (str_contains($sql, 'GET_LOCK') && str_contains($sql, $accepted_lock)) {
        $accepted_attempts++;
    }
    return $sql;
};
add_filter('query', $track_accepted_enqueue);
try {
    $recovered = $deliver(503, 'http://target', 'completed');
    mss_security_check($recovered->get_status() === 200, 'Duplicate did not recover pending propagation');
    mss_security_check((int) wc_get_product($product->get_id())->get_stock_quantity() === $stock_before_propagation - 3, 'Retry deducted stock a second time');
    mss_security_check($accepted_attempts === 0 && $queue_row('http://target') === $accepted, 'Retry repeated an already accepted store enqueue');
    mss_security_check($queue_row($retry_store) !== null, 'Retry did not enqueue the previously failed store');
    mss_security_check($queued_events() === 2, 'Expected one more queue event after the retry');
    $completed = $deliver(503, 'http://target');
    mss_security_check($completed->get_status() === 200 && !empty($completed->get_data()['duplicate']), 'Recovered receipt was not marked complete');
} finally {
    remove_filter('query', $track_accepted_enqueue);
    update_option('wc_multi_store_sync_stores', $stores_before_propagation);
    WC_Multi_Store_Settings::clear_static_cache();
}
WP_CLI::success('webhook: partial queue failure recovered without deducting stock twice');
