<?php
// Run only through tests/integration/run.sh in disposable containers.
if (!defined('WP_CLI') || !WP_CLI || !defined('ABSPATH') || wp_get_environment_type() !== 'local') {
    exit;
}

function mss_catalog_check(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$stage = $args[0];
$count = 12;
$products = [];
for ($number = 1; $number <= ($stage === 'target' ? $count + 1 : $count); $number++) {
    $product = new WC_Product_Simple();
    $product->set_name('Catalog fixture ' . $number);
    $product->set_sku('MSS-CATALOG-' . ($stage === 'source' && $number === 1 ? 'RENAMED' : $number));
    $product->set_status('publish');
    $product->set_manage_stock(true);
    $product->set_stock_quantity($number);
    $product->save();
    $products[] = $product;
}

if ($stage === 'target') {
    return;
}

$parent = wp_insert_term('MSS exclusion parent', 'product_cat');
$child = wp_insert_term('MSS exclusion child', 'product_cat', ['parent' => $parent['term_id']]);
wp_set_object_terms($products[0]->get_id(), [$child['term_id']], 'product_cat');
$preview_all = WC_Multi_Store_Settings::get_sync_product_count();
mss_catalog_check(WC_Multi_Store_Settings::get_sync_product_count([$parent['term_id']]) === $preview_all, 'Parent exclusion hid a child-only product from the sync preview');
mss_catalog_check(WC_Multi_Store_Settings::get_sync_product_count([$child['term_id']]) === $preview_all - 1, 'Explicit child exclusion did not affect the sync preview');
$category_filter = WC_Multi_Store_Weekly_Verification_Remote_Data_Fetcher::build_exclusion_tax_query([
    ['exclude_categories' => [$parent['term_id']]],
]);
$verification = new WP_Query(['post_type' => 'product', 'post__in' => [$products[0]->get_id()], 'tax_query' => $category_filter]);
mss_catalog_check(count($verification->posts) === 1, 'Parent exclusion hid a child-only product from verification');
wp_set_object_terms($products[1]->get_id(), [$parent['term_id']], 'product_cat');
$parentOnly = WC_Multi_Store_Category_Sync::get_product_ids($parent['term_id'], false);
$withChildren = WC_Multi_Store_Category_Sync::get_product_ids($parent['term_id'], true);
mss_catalog_check(in_array($products[1]->get_id(), $parentOnly, true) && !in_array($products[0]->get_id(), $parentOnly, true), 'Category sync included a child-only product without the option');
mss_catalog_check(in_array($products[0]->get_id(), $withChildren, true) && in_array($products[1]->get_id(), $withChildren, true), 'Category sync did not include both parent and child products when requested');
WP_CLI::success('catalog: category exclusions match directly assigned categories');

$fetcher = WC_Multi_Store_Weekly_Verification_Remote_Data_Fetcher::class;
$stores = WC_Multi_Store_Settings::get_active_stores();
$store_url = 'http://target';
$requests = 0;
$count_requests = static function ($preempt, array $args, string $url) use (&$requests) {
    if (str_starts_with($url, 'http://target/') && str_contains($url, '/wc/v3/products')) {
        $requests++;
    }
    return $preempt;
};
add_filter('pre_http_request', $count_requests, 10, 3);

try {
    $catalog = $fetcher::scan_verification_catalog($stores, 'sku');
    mss_catalog_check($requests === 1, 'Expected one request for both catalog projections');
    mss_catalog_check(in_array('MSS-CATALOG-13', array_column($catalog['ghosts'], 'remote_sku'), true), 'Expected to find the remote-only product');
    foreach ($products as $offset => $product) {
        $id = $catalog['index'][$store_url]['MSS-CATALOG-' . ($offset + 1)] ?? null;
        mss_catalog_check($id !== null, 'Remote index omitted a fixture');
        WC_Multi_Store_Remote_Product_Manager::save_remote_product_id($product->get_id(), $store_url, $id);
    }

    $mismatchDetected = false;
    try {
        $fetcher::get_remote_product($products[0], $store_url, $stores[$store_url]);
    } catch (Exception $exception) {
        $mismatchDetected = str_contains($exception->getMessage(), 'Remote identity mismatch');
    }
    mss_catalog_check($mismatchDetected, 'Expected a stored remote ID with a different SKU to be rejected');
    $products[0]->set_sku('MSS-CATALOG-1');
    $products[0]->save();

    $fetch = static function () use ($products, $stores, $store_url, $fetcher): array {
        return array_map(static function (WC_Product $product) use ($stores, $store_url, $fetcher): array {
            $remote = $fetcher::get_remote_product($product, $store_url, $stores[$store_url]);
            return [$remote->id ?? null, $remote->stock_quantity ?? null];
        }, $products);
    };

    $measure = static function (callable $read) use (&$requests): array {
        $requests = 0;
        memory_reset_peak_usage();
        $memory_start = memory_get_usage();
        $start = microtime(true);
        $data = $read();
        return [
            'data' => $data,
            'requests' => $requests,
            'ms' => round((microtime(true) - $start) * 1000, 1),
            'peak_delta_kib' => round((memory_get_peak_usage() - $memory_start) / 1024, 1),
        ];
    };

    $live = $measure($fetch);
    $batched = $measure(static function () use ($products, $stores, $fetcher, $fetch): array {
        $fetcher::prefetch_remote_batch_data(array_map(static fn (WC_Product $product): int => $product->get_id(), $products), $stores, null, 'sku');
        return $fetch();
    });
    mss_catalog_check($live['data'] === $batched['data'], 'Batching changed the matched products or stock');
    mss_catalog_check($live['requests'] === $count && $batched['requests'] === 1, 'Batching did not reduce product GETs to one request');
    unset($live['data'], $batched['data']);
    WP_CLI::success('catalog: ' . wp_json_encode(['live' => $live, 'batched' => $batched]));
} finally {
    remove_filter('pre_http_request', $count_requests, 10);
    $fetcher::clear_api_client_pool();
}

global $wpdb;
$queue_table = $wpdb->prefix . WC_Multi_Store_Queue_Table::TABLE_NAME;
$cursor = $products[0]->get_id();
WC_Multi_Store_Settings_Integration::process_force_sync_batch(2, 1, 0, $cursor);
$enqueued = $wpdb->get_col($wpdb->prepare(
    "SELECT DISTINCT product_id FROM {$queue_table} WHERE source = %s ORDER BY product_id ASC",
    'force_sync'
));
$expected = array_map(static fn (WC_Product $product): int => $product->get_id(), array_slice($products, 1));
mss_catalog_check(array_map('intval', $enqueued) === $expected, 'Force Sync cursor skipped or revisited a fixture');
WP_CLI::success('catalog: Force Sync resumed after the last processed product ID');
