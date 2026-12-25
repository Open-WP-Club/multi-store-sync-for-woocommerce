<?php
// Shared helpers for tests/integration/workflows.php. Disposable containers only.
if (!defined('WP_CLI') || !WP_CLI || !defined('ABSPATH') || wp_get_environment_type() !== 'local') {
    exit;
}

// The target store under a .test name, which counts as a development host.
const MSSW_STORE = 'http://target.test';

function mssw_check(bool $condition, string $message, mixed $context = null): void {
    if (!$condition) {
        throw new RuntimeException($message . ($context === null ? '' : ' — got ' . wp_json_encode($context)));
    }
}

/** The store as run.sh created it, with optional overrides. */
function mssw_store_config(array $overrides = []): array {
    return array_merge([
        'store_url' => MSSW_STORE, 'status' => 'active', 'auth_method' => 'basic_auth',
        'consumer_key' => 'ck_integration', 'consumer_secret' => 'cs_integration',
    ], $overrides);
}

/** Replace the store list with the one target store and the given overrides. */
function mssw_set_store(array $overrides = []): void {
    update_option('wc_multi_store_sync_stores', [MSSW_STORE => mssw_store_config($overrides)]);
    mssw_flush_caches();
}

/** Main settings: the plugin's defaults, sync on, then the given overrides. */
function mssw_set_settings(array $overrides = []): void {
    update_option('wc_multi_store_sync_settings', array_merge([
        'enabled' => true, 'auth_method' => 'basic_auth', 'sync_type_default' => 'full_product',
        'category_auto_create' => true, 'primary_authoritative' => false,
    ], $overrides));
    mssw_flush_caches();
}

function mssw_flush_caches(): void {
    WC_Multi_Store_Settings::clear_static_cache();
    WC_Multi_Store_Hooks::clear_settings_cache();
    WC_Multi_Store_Circuit_Breaker::clear_config_cache();
    WC_Multi_Store_Sync_Engine::clear_term_cache();
    wp_cache_flush();
}

/** Call the target store's REST API directly, the way a shop manager there would. */
function mssw_remote(string $method, string $path, ?array $body = null, array $query = []): array {
    $url = add_query_arg($query, MSSW_STORE . '/wp-json/wc/v3/' . ltrim($path, '/'));
    $response = wp_remote_request($url, [
        'method' => $method,
        'timeout' => 30,
        'headers' => [
            'Authorization' => 'Basic ' . base64_encode('ck_integration:cs_integration'),
            'Content-Type' => 'application/json',
        ],
        'body' => $body === null ? null : wp_json_encode($body),
    ]);
    mssw_check(!is_wp_error($response), "Remote $method $path failed", is_wp_error($response) ? $response->get_error_message() : null);
    $code = wp_remote_retrieve_response_code($response);
    $data = json_decode(wp_remote_retrieve_body($response), true);
    return ['code' => $code, 'data' => is_array($data) ? $data : []];
}

/** Remote products with this exact SKU, in any status including trash. */
function mssw_remote_by_sku(string $sku, string $status = 'any'): array {
    $result = mssw_remote('GET', 'products', null, ['sku' => $sku, 'status' => $status, 'per_page' => 100]);
    mssw_check($result['code'] === 200, "Remote lookup of $sku failed", $result);
    return array_values(array_filter($result['data'], static fn (array $p): bool => ($p['sku'] ?? '') === $sku));
}

/** The one remote product with this SKU, or null. Fails on duplicates. */
function mssw_remote_one(string $sku, string $status = 'any'): ?array {
    $found = mssw_remote_by_sku($sku, $status);
    mssw_check(count($found) <= 1, "Duplicate remote products for $sku", array_column($found, 'id'));
    return $found[0] ?? null;
}

/** Run the real queue processor until nothing is left to do now. */
function mssw_process_queue(int $rounds = 10): array {
    $totals = ['processed' => 0, 'success' => 0, 'errors' => 0];
    for ($i = 0; $i < $rounds; $i++) {
        $result = WC_MSS()->queue_manager->process_queue(100);
        if (($result['status'] ?? '') !== 'completed' || (int) $result['processed'] === 0) {
            break;
        }
        foreach ($totals as $key => $value) {
            $totals[$key] = $value + (int) $result[$key];
        }
    }
    return $totals;
}

/** Queue rows for a product, newest first. */
function mssw_queue_rows(int $product_id, ?string $status = null): array {
    global $wpdb;
    $table = $wpdb->prefix . WC_Multi_Store_Queue_Table::TABLE_NAME;
    $sql = $wpdb->prepare("SELECT * FROM {$table} WHERE product_id = %d", $product_id);
    if ($status !== null) {
        $sql .= $wpdb->prepare(' AND status = %s', $status);
    }
    return $wpdb->get_results($sql . ' ORDER BY id DESC', ARRAY_A);
}

/** Forget queue rows and remote lookups so each stage starts clean. */
function mssw_reset_queue(): void {
    global $wpdb;
    $wpdb->query('DELETE FROM ' . $wpdb->prefix . WC_Multi_Store_Queue_Table::TABLE_NAME);
    WC_Multi_Store_Circuit_Breaker::reset(MSSW_STORE);
}

/** Make retries that are scheduled for later due now, as if the time had passed. */
function mssw_make_retries_due(): void {
    global $wpdb;
    $table = $wpdb->prefix . WC_Multi_Store_Queue_Table::TABLE_NAME;
    $wpdb->query($wpdb->prepare("UPDATE {$table} SET scheduled_at = %s WHERE status = 'pending'", gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS)));
}

function mssw_simple(string $sku, array $props = []): WC_Product_Simple {
    $product = new WC_Product_Simple();
    $product->set_props(array_merge([
        'name' => $sku, 'sku' => $sku, 'regular_price' => '10', 'status' => 'publish',
        'manage_stock' => true, 'stock_quantity' => 5,
    ], $props));
    $product->save();
    return $product;
}

function mssw_term(string $name, string $taxonomy = 'product_cat', array $args = []): int {
    $existing = get_term_by('name', $name, $taxonomy);
    if ($existing) {
        return (int) $existing->term_id;
    }
    $term = wp_insert_term($name, $taxonomy, $args);
    mssw_check(!is_wp_error($term), "Could not create $taxonomy $name", is_wp_error($term) ? $term->get_error_message() : null);
    return (int) $term['term_id'];
}

/** Sync one product now through the real engine (the "Sync now" path). */
function mssw_sync(WC_Product $product, string $type = 'full_product'): array {
    $product = wc_get_product($product->get_id());
    $result = WC_MSS()->sync_engine->sync_product_to_store($product, MSSW_STORE, mssw_store_config(WC_Multi_Store_Settings::get_store(MSSW_STORE) ?? []), $type, 'manual');
    mssw_check(!empty($result['success']), 'Sync of ' . $product->get_sku() . ' failed', $result);
    // Creating a product with stock reports a stock change that queues a
    // sync of its own; this sync already sent that state.
    global $wpdb;
    $wpdb->query($wpdb->prepare('DELETE FROM ' . $wpdb->prefix . WC_Multi_Store_Queue_Table::TABLE_NAME . " WHERE product_id = %d AND status = 'pending' AND source IN ('stock_change', 'new_product', 'product_save', 'price_change')", $product->get_id()));
    return $result;
}

function mssw_option_id(string $name): int {
    return (int) get_option('mssw_' . $name);
}

function mssw_attribute(string $name, array $options, bool $variation = false): WC_Product_Attribute {
    $attribute = new WC_Product_Attribute();
    $attribute->set_name($name);
    $attribute->set_options($options);
    $attribute->set_visible(true);
    $attribute->set_variation($variation);
    return $attribute;
}

/** Run the plugin's due or future Action Scheduler jobs for a hook through the real runner. */
function mssw_run_actions(string $hook): int {
    $ids = as_get_scheduled_actions(['hook' => $hook, 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 100], 'ids');
    foreach ($ids as $id) {
        ActionScheduler::runner()->process_action($id, 'mssw-integration');
    }
    return count($ids);
}
