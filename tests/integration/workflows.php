<?php
// End-to-end workflows between two real WooCommerce stores: the source runs
// every stage and checks the target through its REST API. Run only through
// tests/integration/run.sh, inside disposable WordPress containers.
if (!defined('WP_CLI') || !WP_CLI || !defined('ABSPATH') || wp_get_environment_type() !== 'local') {
    exit;
}
require_once __DIR__ . '/workflows-lib.php';

$stage = $args[0] ?? '';
$arg = $args[1] ?? '';

switch ($stage) {
    // One target store, plain settings and an empty queue.
    case 'setup':
        mssw_set_store();
        mssw_set_settings();
        mssw_reset_queue();
        foreach (['wc_mss_conflict_settings', 'wc_multi_store_sync_orders', 'wc_multi_store_sync_weekly_verification', 'wc_mss_category_mappings', 'wc_mss_tag_mappings'] as $option) {
            delete_option($option);
        }
        break;

    // Saving a product queues it; the queue runner sends it.
    case 'realtime':
        mssw_set_settings(['auto_sync_on_save' => true, 'auto_sync_new_products' => true, 'stock_sync_enabled' => true]);

        $product = mssw_simple('MSS-W-RT', ['regular_price' => '10', 'stock_quantity' => 5]);
        mssw_check(count(mssw_queue_rows($product->get_id(), 'pending')) === 1, 'A new published product was not queued once', mssw_queue_rows($product->get_id()));
        mssw_check(mssw_remote_one('MSS-W-RT') === null, 'The product reached the target before the queue ran');
        $run = mssw_process_queue();
        mssw_check($run['errors'] === 0 && $run['success'] >= 1, 'Queue run failed', $run);
        $remote = mssw_remote_one('MSS-W-RT');
        mssw_check($remote !== null && $remote['regular_price'] === '10' && $remote['stock_quantity'] === 5 && $remote['status'] === 'publish', 'New product not created on the target', $remote);

        $product = wc_get_product($product->get_id());
        $product->set_regular_price('12');
        $product->save();
        mssw_check(count(mssw_queue_rows($product->get_id(), 'pending')) === 1, 'A price change was not queued');
        mssw_process_queue();
        mssw_check(mssw_remote_one('MSS-W-RT')['regular_price'] === '12', 'Price change not sent');

        wc_update_product_stock($product, 2);
        $rows = mssw_queue_rows($product->get_id(), 'pending');
        mssw_check(count($rows) === 1 && (int) $rows[0]['priority'] === WC_Multi_Store_Queue_Manager::PRIORITY_CRITICAL, 'A stock change was not queued as critical', $rows);
        mssw_process_queue();
        mssw_check(mssw_remote_one('MSS-W-RT')['stock_quantity'] === 2, 'Stock change not sent');
        mssw_check(mssw_remote_by_sku('MSS-W-RT') !== [] && count(mssw_remote_by_sku('MSS-W-RT')) === 1, 'Repeated syncs duplicated the product');

        // Drafts stay local.
        $draft = mssw_simple('MSS-W-RT-DRAFT', ['status' => 'draft']);
        mssw_check(mssw_queue_rows($draft->get_id()) === [], 'A draft was queued');

        // A variation change queues its parent, never the variation itself.
        $parent = new WC_Product_Variable();
        $parent->set_props(['name' => 'MSS-W-RT-VAR', 'sku' => 'MSS-W-RT-VAR', 'status' => 'publish']);
        $size = mssw_attribute('Size', ['S'], true);
        $parent->set_attributes([$size]);
        $parent->save();
        $variation = new WC_Product_Variation();
        $variation->set_props(['parent_id' => $parent->get_id(), 'sku' => 'MSS-W-RT-VAR-S', 'regular_price' => '7', 'attributes' => ['size' => 'S']]);
        $variation->save();
        mssw_check(mssw_queue_rows($variation->get_id()) === [], 'A variation was queued on its own');
        mssw_check(mssw_queue_rows($parent->get_id(), 'pending') !== [], 'The parent of a new variation was not queued');
        mssw_process_queue();
        $remote_parent = mssw_remote_one('MSS-W-RT-VAR');
        mssw_check($remote_parent !== null && $remote_parent['type'] === 'variable' && count($remote_parent['variations']) === 1, 'Variable product not created with its variation', $remote_parent);
        mssw_check(mssw_remote_one('MSS-W-RT-VAR-S') === null || mssw_remote_one('MSS-W-RT-VAR-S')['type'] === 'variation', 'A variation became a standalone product');
        $variation = wc_get_product($variation->get_id());
        $variation->set_regular_price('8');
        $variation->save();
        mssw_process_queue();
        $remote_variation = mssw_remote('GET', 'products/' . $remote_parent['id'] . '/variations/' . $remote_parent['variations'][0]);
        mssw_check($remote_variation['data']['regular_price'] === '8', 'Variation price change not sent', $remote_variation['data']);

        // With automatic sync off, saving queues nothing.
        mssw_set_settings(['auto_sync_on_save' => false, 'auto_sync_new_products' => false, 'stock_sync_enabled' => false]);
        $product = wc_get_product($product->get_id());
        $product->set_regular_price('13');
        $product->save();
        wc_update_product_stock($product, 1);
        mssw_check(mssw_queue_rows($product->get_id(), 'pending') === [], 'Saving queued a sync with automatic sync off');

        $history = WC_Multi_Store_Sync_History::get_history(['limit' => 50, 'offset' => 0]);
        mssw_check(in_array('MSS-W-RT', array_column($history['results'], 'product_sku'), true), 'Sync history has no record of the product');
        break;

    // Each sync type sends only its own fields (driven by `wp mss sync --type=` in run.sh).
    case 'types-setup':
        // WooCommerce reports a saved stock change as a stock change, which
        // queues a sync of its own; keep that out of this comparison.
        mssw_set_settings(['stock_sync_enabled' => false]);
        $old = mssw_term('MSS-W Types Old');
        mssw_term('MSS-W Types New');
        $product = mssw_simple('MSS-W-TYPES', ['name' => 'Types v1', 'description' => 'Description v1', 'regular_price' => '10', 'stock_quantity' => 5, 'category_ids' => [$old]]);
        mssw_sync($product);
        $product->set_props(['name' => 'Types v2', 'description' => 'Description v2', 'regular_price' => '11', 'stock_quantity' => 6, 'category_ids' => [mssw_term('MSS-W Types New')]]);
        $product->save();
        mssw_check(mssw_queue_rows($product->get_id()) === [], 'Saving queued a sync with automatic sync off');
        break;

    case 'types-verify':
        $remote = mssw_remote_one('MSS-W-TYPES');
        $category = array_column($remote['categories'], 'name');
        // Every type also corrects a name that differs; only a full sync sends the rest.
        $expected = [
            'quantity' => [6, '10', ['MSS-W Types Old'], 'Types v2', 'Description v1'],
            'price_quantity' => [6, '11', ['MSS-W Types Old'], 'Types v2', 'Description v1'],
            'price_quantity_categories' => [6, '11', ['MSS-W Types New'], 'Types v2', 'Description v1'],
            'full_product' => [6, '11', ['MSS-W Types New'], 'Types v2', 'Description v2'],
        ][$arg] ?? null;
        mssw_check($expected !== null, 'Unknown sync type ' . $arg);
        $actual = [$remote['stock_quantity'], $remote['regular_price'], $category, $remote['name'], trim(wp_strip_all_tags($remote['description']))];
        mssw_check($actual === $expected, "After a $arg sync the target has the wrong fields", $actual);
        break;

    // Store rules: prices, stock share, mapped categories, tags, attributes and custom fields.
    case 'rules':
        $excluded = mssw_term('MSS-W Excluded');
        mssw_set_store([
            'pricing_rules' => ['enabled' => true, 'type' => 'percentage', 'percentage' => 10],
            'stock_allocation_rules' => ['enabled' => true, 'type' => 'percentage', 'percentage' => 50],
            'custom_field_mapping' => ['mssw_origin' => 'mssw_remote_origin'],
            'exclude_categories' => [$excluded],
        ]);
        mssw_set_settings(['category_mapper_enabled' => true, 'attribute_remapping_enabled' => true, 'auto_sync_on_save' => true]);
        WC_Multi_Store_Category_Mapper::set_mappings(MSSW_STORE, ['mssw-local' => 'mssw-mapped']);
        WC_Multi_Store_Category_Mapper::set_tag_mappings(MSSW_STORE, ['mssw-local-tag' => 'mssw-mapped-tag']);
        WC_Multi_Store_Attribute_Remapper::set_name_mappings(MSSW_STORE, ['Material' => 'Fabric']);
        WC_Multi_Store_Attribute_Remapper::set_value_mappings(MSSW_STORE, 'Material', ['Cotton' => 'Baumwolle']);
        $mapped = mssw_remote('POST', 'products/categories', ['name' => 'Mapped on target', 'slug' => 'mssw-mapped']);
        mssw_check($mapped['code'] === 201, 'Could not create the mapped category on the target', $mapped);

        $material = mssw_attribute('Material', ['Cotton']);
        $product = mssw_simple('MSS-W-RULES', [
            'regular_price' => '20', 'sale_price' => '15', 'stock_quantity' => 9,
            'category_ids' => [mssw_term('MSS-W Local', 'product_cat', ['slug' => 'mssw-local'])],
            'tag_ids' => [mssw_term('MSS-W Local Tag', 'product_tag', ['slug' => 'mssw-local-tag'])],
            'attributes' => [$material],
        ]);
        update_post_meta($product->get_id(), 'mssw_origin', 'Sofia');
        mssw_process_queue();
        $remote = mssw_remote_one('MSS-W-RULES');
        mssw_check($remote !== null, 'Product with store rules not created');
        mssw_check([(float) $remote['regular_price'], (float) $remote['sale_price']] === [22.0, 16.5], 'Pricing rule (+10%) not applied', [$remote['regular_price'], $remote['sale_price']]);
        mssw_check($remote['stock_quantity'] === 4, 'Stock allocation (50% of 9) not applied', $remote['stock_quantity']);
        mssw_check(array_column($remote['categories'], 'id') === [$mapped['data']['id']], 'Category not mapped to the existing target category', $remote['categories']);
        mssw_check(array_column($remote['tags'], 'slug') === ['mssw-mapped-tag'], 'Tag not mapped', $remote['tags']);
        mssw_check(count($remote['attributes']) === 1 && $remote['attributes'][0]['name'] === 'Fabric' && $remote['attributes'][0]['options'] === ['Baumwolle'], 'Attribute name and value not remapped', $remote['attributes']);
        $meta = array_column($remote['meta_data'], 'value', 'key');
        mssw_check(($meta['mssw_remote_origin'] ?? null) === 'Sofia' && !isset($meta['mssw_origin']), 'Custom field not mapped', $meta);

        // Variations get the same price and stock rules.
        $parent = new WC_Product_Variable();
        $parent->set_props(['name' => 'MSS-W-RULES-VAR', 'sku' => 'MSS-W-RULES-VAR', 'status' => 'publish']);
        $size = mssw_attribute('Size', ['M'], true);
        $parent->set_attributes([$size]);
        $parent->save();
        $variation = new WC_Product_Variation();
        $variation->set_props(['parent_id' => $parent->get_id(), 'sku' => 'MSS-W-RULES-VAR-M', 'regular_price' => '30', 'manage_stock' => true, 'stock_quantity' => 8, 'attributes' => ['size' => 'M']]);
        $variation->save();
        mssw_process_queue();
        $remote_parent = mssw_remote_one('MSS-W-RULES-VAR');
        $remote_variation = mssw_remote('GET', 'products/' . $remote_parent['id'] . '/variations/' . $remote_parent['variations'][0])['data'];
        mssw_check([(float) $remote_variation['regular_price'], $remote_variation['stock_quantity']] === [33.0, 4], 'Variation price or stock rules not applied', [$remote_variation['regular_price'], $remote_variation['stock_quantity']]);

        // A product in an excluded category is never queued or sent...
        $hidden = mssw_simple('MSS-W-EXCLUDED', ['category_ids' => [$excluded]]);
        mssw_check(mssw_queue_rows($hidden->get_id()) === [], 'An excluded product was queued');
        mssw_check(WC_MSS()->queue_manager->add_product($hidden->get_id(), 'wp_cli') === 0, 'An excluded product could be queued by hand');
        mssw_process_queue();
        mssw_check(mssw_remote_one('MSS-W-EXCLUDED') === null, 'An excluded product reached the target');
        // ...until it leaves the excluded category.
        $hidden->set_category_ids([mssw_term('MSS-W Local')]);
        $hidden->save();
        mssw_process_queue();
        mssw_check(mssw_remote_one('MSS-W-EXCLUDED') !== null, 'A product that left the excluded category was not sent');

        mssw_set_store();
        mssw_set_settings();
        break;

    // Status changes, trash, restore and permanent deletion follow the product.
    case 'lifecycle':
        mssw_set_settings(['auto_sync_status' => true, 'auto_sync_deletions' => true, 'auto_sync_restorations' => true, 'deletion_mode' => 'trash']);
        $product = mssw_simple('MSS-W-LIFE');
        mssw_sync($product);

        $status = static function (string $expected, string $message): void {
            mssw_process_queue();
            $remote = mssw_remote_one('MSS-W-LIFE', $expected === 'trash' ? 'trash' : 'any');
            mssw_check($remote !== null && $remote['status'] === $expected, $message, $remote['status'] ?? null);
        };
        $product->set_status('draft');
        $product->save();
        $status('draft', 'Unpublishing did not reach the target');
        $product->set_status('publish');
        $product->save();
        $status('publish', 'Publishing again did not reach the target');
        $product->set_status('private');
        $product->save();
        $status('private', 'Making the product private did not reach the target');
        $product->set_status('publish');
        $product->save();
        $status('publish', 'Publishing after private did not reach the target');

        wp_trash_post($product->get_id());
        $status('trash', 'Trashing did not move the target product to the trash');
        wp_untrash_post($product->get_id());
        mssw_process_queue();
        $restored = mssw_remote_one('MSS-W-LIFE');
        mssw_check($restored !== null && $restored['status'] === 'publish', 'Restoring did not bring the target product back', $restored['status'] ?? null);

        // Permanent deletion removes it for good and leaves an audit record,
        // straight from published and after the trash ("Empty trash").
        mssw_set_settings(['auto_sync_status' => true, 'auto_sync_deletions' => true, 'auto_sync_restorations' => true, 'deletion_mode' => 'force']);
        $id = $product->get_id();
        wc_get_product($id)->delete(true);
        mssw_process_queue();
        mssw_check(mssw_remote_by_sku('MSS-W-LIFE') === [] && mssw_remote_by_sku('MSS-W-LIFE', 'trash') === [], 'Permanent deletion left the target product');
        $audit = WC_Multi_Store_Deletion_Audit::get_logs(['product_id' => $id]);
        mssw_check(!empty($audit['results'] ?? $audit), 'Deletion audit has no record', $audit);

        mssw_set_settings(['auto_sync_status' => true, 'auto_sync_deletions' => true, 'auto_sync_restorations' => true, 'deletion_mode' => 'trash']);
        $binned = mssw_simple('MSS-W-LIFE-BIN');
        mssw_sync($binned);
        wp_trash_post($binned->get_id());
        mssw_process_queue();
        mssw_check(mssw_remote_one('MSS-W-LIFE-BIN', 'trash') !== null, 'Trashing did not reach the target');
        mssw_set_settings(['auto_sync_status' => true, 'auto_sync_deletions' => true, 'auto_sync_restorations' => true, 'deletion_mode' => 'force']);
        wp_delete_post($binned->get_id(), true);
        mssw_process_queue();
        mssw_check(mssw_remote_by_sku('MSS-W-LIFE-BIN', 'trash') === [], 'Deleting from the trash left the target product in its trash');

        // Deleting one variation deletes only that variation.
        $parent = new WC_Product_Variable();
        $parent->set_props(['name' => 'MSS-W-LIFE-VAR', 'sku' => 'MSS-W-LIFE-VAR', 'status' => 'publish']);
        $size = mssw_attribute('Size', ['S', 'L'], true);
        $parent->set_attributes([$size]);
        $parent->save();
        $variations = [];
        foreach (['S', 'L'] as $option) {
            $variation = new WC_Product_Variation();
            $variation->set_props(['parent_id' => $parent->get_id(), 'sku' => 'MSS-W-LIFE-VAR-' . $option, 'regular_price' => '5', 'attributes' => ['size' => $option]]);
            $variation->save();
            $variations[$option] = $variation;
        }
        mssw_sync($parent);
        $remote_parent = mssw_remote_one('MSS-W-LIFE-VAR');
        mssw_check(count($remote_parent['variations']) === 2, 'Both variations were not created', $remote_parent['variations']);
        $variations['L']->delete(true);
        mssw_process_queue();
        $left = mssw_remote('GET', 'products/' . $remote_parent['id'] . '/variations')['data'];
        mssw_check(array_column($left, 'sku') === ['MSS-W-LIFE-VAR-S'], 'Deleting a variation did not delete only that variation', array_column($left, 'sku'));
        mssw_set_settings();
        break;

    // A store that rejects requests: retries, dead letter queue and circuit breaker.
    case 'failures':
        mssw_set_settings(['circuit_breaker_threshold' => 3]);
        mssw_set_store(['consumer_secret' => 'cs_wrong_secret']);
        $product = mssw_simple('MSS-W-FAIL');
        mssw_check(WC_MSS()->queue_manager->add_product($product->get_id(), 'wp_cli') === 1, 'Could not queue the product');
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $run = mssw_process_queue(1);
            mssw_check($run['errors'] === 1, "Attempt $attempt against a rejecting store did not fail", $run);
            $row = mssw_queue_rows($product->get_id())[0];
            mssw_check((int) $row['attempts'] === $attempt, "Attempt $attempt was not counted", $row);
            mssw_check(!str_contains((string) $row['last_error'], 'cs_wrong_secret'), 'The queue stored the API secret in its error', $row['last_error']);
            if ($attempt < 3) {
                mssw_check($row['status'] === 'pending' && strtotime($row['scheduled_at']) > time(), 'A failed attempt was not scheduled for a later retry', $row);
                mssw_check(mssw_process_queue(1)['processed'] === 0, 'A retry ran before its time');
                mssw_make_retries_due();
            }
        }
        mssw_check($row['status'] === 'failed', 'Three failures did not fail the item for good', $row);
        $dead = WC_Multi_Store_Dead_Letter_Queue::get_items(['limit' => 50]);
        mssw_check(in_array((string) $product->get_id(), array_column($dead['results'], 'product_id'), true), 'The failed item is not in the dead letter queue', $dead);
        update_option('mssw_failed_id', $product->get_id());
        mssw_check(WC_Multi_Store_Circuit_Breaker::is_open(MSSW_STORE), 'Three store failures did not open the circuit', WC_Multi_Store_Circuit_Breaker::get_status(MSSW_STORE));

        // While the circuit is open nothing is sent and nothing burns attempts.
        $waiting = mssw_simple('MSS-W-FAIL-WAIT');
        WC_MSS()->queue_manager->add_product($waiting->get_id(), 'wp_cli');
        mssw_process_queue(1);
        $row = mssw_queue_rows($waiting->get_id())[0];
        mssw_check($row['status'] === 'pending' && (int) $row['attempts'] === 0, 'A store with an open circuit was still called', $row);

        // An inactive store keeps its items waiting too.
        WC_Multi_Store_Circuit_Breaker::reset(MSSW_STORE);
        mssw_set_store(['status' => 'inactive']);
        mssw_process_queue(1);
        $row = mssw_queue_rows($waiting->get_id())[0];
        mssw_check($row['status'] === 'pending' && (int) $row['attempts'] === 0, 'An inactive store was still called', $row);
        mssw_set_store(['consumer_secret' => 'cs_wrong_secret']);
        WC_Multi_Store_Circuit_Breaker::record_failure(MSSW_STORE, 'reopen for the CLI check');
        WC_Multi_Store_Circuit_Breaker::record_failure(MSSW_STORE, 'reopen for the CLI check');
        WC_Multi_Store_Circuit_Breaker::record_failure(MSSW_STORE, 'reopen for the CLI check');
        mssw_check(WC_Multi_Store_Circuit_Breaker::is_open(MSSW_STORE), 'Could not reopen the circuit');
        break;

    // After `wp mss stores reset` and `wp mss dlq retry` with good credentials.
    case 'failures-fix':
        mssw_set_store();
        mssw_set_settings();
        break;

    case 'failures-verify':
        mssw_check(!WC_Multi_Store_Circuit_Breaker::is_open(MSSW_STORE), '`wp mss stores reset` did not close the circuit');
        foreach (['MSS-W-FAIL', 'MSS-W-FAIL-WAIT'] as $sku) {
            mssw_check(mssw_remote_one($sku) !== null, "$sku did not reach the store once it accepted requests");
        }
        $dead = WC_Multi_Store_Dead_Letter_Queue::get_items(['limit' => 50]);
        foreach ($dead['results'] as $item) {
            if ((int) $item['product_id'] === mssw_option_id('failed_id')) {
                mssw_check($item['status'] === 'retried', 'The retried dead letter item was not marked as retried', $item);
            }
        }
        break;

    // Weekly verification finds remote drift; Primary Site Wins corrects it.
    case 'verification':
        update_option('wc_multi_store_sync_weekly_verification', ['enabled' => true, 'auto_correct' => false, 'email_enabled' => false]);
        $product = mssw_simple('MSS-W-VERIFY', ['stock_quantity' => 10, 'regular_price' => '10']);
        mssw_sync($product);
        mssw_reset_queue(); // the stock change WooCommerce reported on creation
        $remote = mssw_remote_one('MSS-W-VERIFY');
        mssw_remote('PUT', 'products/' . $remote['id'], ['stock_quantity' => 3, 'regular_price' => '9']);

        $find = static function (array $report): array {
            foreach ($report['details'] as $detail) {
                if (($detail['sku'] ?? '') === 'MSS-W-VERIFY') {
                    return $detail['discrepancies'];
                }
            }
            return [];
        };
        $report = WC_Multi_Store_Weekly_Sync_Verifier::run_verification(null, MSSW_STORE);
        mssw_check(!isset($report['error']), 'Verification did not run', $report);
        $types = array_column($find($report), 'type');
        mssw_check(in_array('stock', $types, true) && in_array('price', $types, true), 'Verification missed the remote stock and price changes', $find($report));
        mssw_check($report['stock_mismatches'] >= 1 && $report['price_mismatches'] >= 1, 'The report totals miss the mismatches', $report);
        mssw_check(WC_Multi_Store_Weekly_Sync_Verifier::get_latest_report() !== null, 'The report was not saved');
        mssw_check(mssw_queue_rows($product->get_id()) === [], 'Verification without auto-correct queued a correction');
        mssw_check(mssw_remote_one('MSS-W-VERIFY')['stock_quantity'] === 3, 'Verification without auto-correct changed the store');

        mssw_set_settings(['primary_authoritative' => true]);
        $report = WC_Multi_Store_Weekly_Sync_Verifier::run_verification(null, MSSW_STORE);
        mssw_check($find($report) !== [], 'The second verification did not find the drift');
        mssw_check(mssw_queue_rows($product->get_id(), 'pending') !== [], 'Primary Site Wins did not queue a correction');
        mssw_process_queue();
        $remote = mssw_remote_one('MSS-W-VERIFY');
        mssw_check([$remote['stock_quantity'], $remote['regular_price']] === [10, '10'], 'The correction did not restore the main store values', [$remote['stock_quantity'], $remote['regular_price']]);
        $report = WC_Multi_Store_Weekly_Sync_Verifier::run_verification(null, MSSW_STORE);
        mssw_check($find($report) === [], 'Verification still finds drift after the correction', $find($report));
        mssw_set_settings();
        delete_option('wc_multi_store_sync_weekly_verification');
        break;

    // Edits made on the target store are detected before they are overwritten.
    case 'conflicts':
        WC_Multi_Store_Conflict_Detector::update_settings(['enabled' => true, 'action_on_conflict' => 'block', 'notify_email' => false]);
        $product = mssw_simple('MSS-W-CONFLICT', ['regular_price' => '10']);
        mssw_sync($product);
        $remote = mssw_remote_one('MSS-W-CONFLICT');
        mssw_remote('PUT', 'products/' . $remote['id'], ['regular_price' => '99']);

        $product->set_regular_price('11');
        $product->save();
        $result = mssw_sync($product);
        mssw_check(!empty($result['skipped']), 'A remote edit did not block the sync', $result);
        mssw_check(mssw_remote_one('MSS-W-CONFLICT')['regular_price'] === '99', 'A blocked sync overwrote the remote edit');
        $conflicts = array_values(array_filter(
            WC_Multi_Store_Conflict_Detector::get_conflicts(MSSW_STORE, 50, 0, false),
            static fn (array $c): bool => (int) $c['local_product_id'] === $product->get_id()
        ));
        mssw_check(count($conflicts) === 1, 'The conflict was not recorded once', $conflicts);
        $changed = $conflicts[0]['changed_fields'];
        $changed = is_array($changed) ? $changed : (array) json_decode((string) $changed, true);
        mssw_check(in_array('regular_price', $changed, true), 'The conflict does not name the changed field', $conflicts[0]);

        // Overwrite: the main store's value wins once the queue runs.
        mssw_check(WC_Multi_Store_Conflict_Detector::resolve_conflict((int) $conflicts[0]['id'], 'overwrite'), 'Could not resolve the conflict');
        mssw_process_queue();
        mssw_check(mssw_remote_one('MSS-W-CONFLICT')['regular_price'] === '11', 'Overwrite did not send the main store price');
        mssw_check(WC_Multi_Store_Conflict_Detector::get_conflict_count(MSSW_STORE, false) === 0, 'The conflict stayed open');

        // Keep remote: the remote value stays and later syncs go through again.
        mssw_remote('PUT', 'products/' . $remote['id'], ['name' => 'Renamed on the target']);
        mssw_sync($product);
        $open = WC_Multi_Store_Conflict_Detector::get_conflicts(MSSW_STORE, 50, 0, false);
        mssw_check(count($open) === 1, 'The second remote edit was not recorded', $open);
        WC_Multi_Store_Conflict_Detector::resolve_conflict((int) $open[0]['id'], 'keep_remote');
        mssw_process_queue();
        mssw_check(mssw_remote_one('MSS-W-CONFLICT')['name'] === 'Renamed on the target', 'Keep remote overwrote the remote edit');
        $product->set_regular_price('12');
        $product->save();
        $result = mssw_sync($product, 'price_quantity');
        mssw_check(empty($result['skipped']) && mssw_remote_one('MSS-W-CONFLICT')['regular_price'] === '12', 'Syncs stayed blocked after keeping the remote version', $result);

        // Primary Site Wins: no one has to decide; the next sync repairs it.
        mssw_set_settings(['primary_authoritative' => true]);
        mssw_remote('PUT', 'products/' . $remote['id'], ['regular_price' => '1']);
        mssw_sync($product);
        mssw_check(mssw_remote_one('MSS-W-CONFLICT')['regular_price'] === '12', 'Primary Site Wins did not overwrite the remote edit');
        mssw_check(WC_Multi_Store_Conflict_Detector::get_conflict_count(MSSW_STORE, false) === 0, 'Primary Site Wins left the conflict open');

        // A description with markup WooCommerce's REST API removes on save
        // (a video embed, a style block) is still repaired.
        $embed = '<p>Watch it</p><iframe src="https://www.youtube.com/embed/x" width="560"></iframe><style>.x{color:red}</style><p>Specs</p>';
        $product->set_description($embed);
        $product->save();
        mssw_sync($product);
        mssw_remote('PUT', 'products/' . $remote['id'], ['description' => 'Edited on the target']);
        $result = mssw_sync($product);
        mssw_check(!empty($result['success']), 'Primary Site Wins could not repair a description the remote store sanitizes', $result);
        $stored = (string) (mssw_remote('GET', 'products/' . $remote['id'], null, ['context' => 'edit'])['data']['description'] ?? '');
        mssw_check(str_contains($stored, 'Watch it') && !str_contains($stored, 'Edited on the target'), 'The remote description was not repaired', $stored);
        mssw_check(WC_Multi_Store_Conflict_Detector::get_conflict_count(MSSW_STORE, false) === 0, 'The description conflict stayed open');
        mssw_set_settings();
        delete_option('wc_mss_conflict_settings');
        break;

    // Products that exist only on the target store are found and removed; others are not.
    case 'orphans':
        $kept = mssw_simple('MSS-W-KEPT');
        mssw_sync($kept);
        $orphan = mssw_remote('POST', 'products', ['name' => 'Only on the target', 'sku' => 'MSS-W-ORPHAN', 'regular_price' => '5']);
        mssw_check($orphan['code'] === 201, 'Could not create the remote-only product', $orphan);
        $returning = mssw_remote('POST', 'products', ['name' => 'Coming back', 'sku' => 'MSS-W-RETURNING', 'regular_price' => '5']);

        $cleanup = new WC_Multi_Store_Orphan_Cleanup();
        $scan = $cleanup->scan_store_for_orphans(MSSW_STORE);
        mssw_check(!empty($scan['success']) && empty($scan['results'][0]['error']), 'The orphan scan failed', $scan);
        $found = array_column($scan['results'][0]['orphans'], 'sku');
        mssw_check(in_array('MSS-W-ORPHAN', $found, true) && in_array('MSS-W-RETURNING', $found, true), 'The scan missed remote-only products', $found);
        mssw_check(!in_array('MSS-W-KEPT', $found, true), 'The scan reported a synced product as an orphan', $found);

        // A product created locally after the scan is not deleted.
        mssw_simple('MSS-W-RETURNING');
        $result = $cleanup->cleanup_orphans([
            ['store_url' => MSSW_STORE, 'product_id' => $orphan['data']['id']],
            ['store_url' => MSSW_STORE, 'product_id' => $returning['data']['id']],
        ], false);
        mssw_check($result['deleted'] === 1 && $result['skipped'] === 1, 'Cleanup did not delete only the orphan', $result);
        mssw_check(mssw_remote_one('MSS-W-ORPHAN', 'trash') !== null, 'The orphan was not moved to the trash');
        mssw_check(mssw_remote_one('MSS-W-RETURNING') !== null && mssw_remote_one('MSS-W-KEPT') !== null, 'Cleanup removed a product that has a local copy');
        break;

    // Orders on the main store change stock, and the new stock reaches the target.
    case 'orders':
        mssw_set_settings(['stock_sync_enabled' => true]);
        update_option('wc_multi_store_sync_orders', ['auto_sync_enabled' => true, 'sync_statuses' => ['completed']]);
        $product = mssw_simple('MSS-W-ORDER', ['stock_quantity' => 10]);
        mssw_sync($product);

        $order = wc_create_order();
        $order->add_product(wc_get_product($product->get_id()), 3);
        $order->calculate_totals();
        $order->update_status('processing');
        mssw_check((int) wc_get_product($product->get_id())->get_stock_quantity() === 7, 'The order did not reduce local stock');
        mssw_check(mssw_queue_rows($product->get_id(), 'pending') !== [], 'The stock change from an order was not queued');
        mssw_process_queue();
        mssw_check(mssw_remote_one('MSS-W-ORDER')['stock_quantity'] === 7, 'The order stock change did not reach the target');

        // Order sync: a configured status queues the order's products.
        $order->update_status('completed');
        $rows = mssw_queue_rows($product->get_id(), 'pending');
        mssw_check($rows !== [] && str_starts_with($rows[0]['source'], 'order_'), 'Completing the order did not queue its products', $rows);
        mssw_process_queue();

        // A refund that restocks, and a cancellation, give the stock back on the target too.
        $refund = wc_create_refund(['order_id' => $order->get_id(), 'amount' => 0, 'restock_items' => true,
            'line_items' => [array_key_first($order->get_items()) => ['qty' => 1, 'refund_total' => 0]]]);
        mssw_check(!is_wp_error($refund), 'Could not refund', is_wp_error($refund) ? $refund->get_error_message() : null);
        mssw_process_queue();
        mssw_check(mssw_remote_one('MSS-W-ORDER')['stock_quantity'] === 8, 'The restocked refund did not reach the target', mssw_remote_one('MSS-W-ORDER')['stock_quantity']);

        $second = wc_create_order();
        $second->add_product(wc_get_product($product->get_id()), 2);
        $second->calculate_totals();
        $second->update_status('processing');
        $second->update_status('cancelled');
        mssw_process_queue();
        mssw_check((int) wc_get_product($product->get_id())->get_stock_quantity() === 8 && mssw_remote_one('MSS-W-ORDER')['stock_quantity'] === 8, 'A cancelled order did not give the stock back on both stores');
        delete_option('wc_multi_store_sync_orders');
        break;

    // Orders placed on the target store are imported into the main store's order list.
    case 'remote-orders':
        $product = mssw_simple('MSS-W-REMOTE-ORDER', ['regular_price' => '15', 'stock_quantity' => 20]);
        mssw_sync($product);
        $remote_product = mssw_remote_one('MSS-W-REMOTE-ORDER');
        $created = mssw_remote('POST', 'orders', [
            'status' => 'processing', 'set_paid' => true,
            'billing' => ['first_name' => 'Remote', 'last_name' => 'Buyer', 'email' => 'remote-buyer@example.test'],
            'line_items' => [['product_id' => $remote_product['id'], 'quantity' => 2]],
        ]);
        mssw_check($created['code'] === 201, 'Could not place an order on the target', $created);
        $remote_order_id = (int) $created['data']['id'];

        $sync = new WC_Multi_Store_Remote_Order_Sync();
        $find = static function () use ($remote_order_id): ?array {
            foreach (WC_Multi_Store_Remote_Order_Table::get_orders(['store_url' => MSSW_STORE, 'limit' => 100]) as $row) {
                $row = (array) $row;
                if ((int) $row['remote_order_id'] === $remote_order_id) {
                    return $row;
                }
            }
            return null;
        };
        $result = $sync->sync_store_orders(MSSW_STORE, WC_Multi_Store_Settings::get_store(MSSW_STORE));
        mssw_check(!empty($result['success']), 'Importing remote orders failed', $result);
        $row = $find();
        mssw_check($row !== null, 'The remote order was not imported');
        mssw_check((float) $row['total'] === 30.0 && $row['status'] === 'processing' && $row['customer_email'] === 'remote-buyer@example.test', 'The imported order has the wrong data', $row);
        $items = WC_Multi_Store_Remote_Order_Table::get_order_items((int) $row['id']);
        mssw_check(count($items) === 1 && (int) ((array) $items[0])['quantity'] === 2, 'The imported order has the wrong lines', $items);

        sleep(1); // the import continues from the last modified date it saw
        mssw_remote('PUT', 'orders/' . $remote_order_id, ['status' => 'completed']);
        $sync->sync_store_orders(MSSW_STORE, WC_Multi_Store_Settings::get_store(MSSW_STORE));
        $again = $find();
        mssw_check($again !== null && $again['status'] === 'completed' && (int) $again['id'] === (int) $row['id'], 'A changed remote order was not updated in place', $again);
        break;

    // Store health check: healthy with good keys, unhealthy with bad ones.
    case 'health':
        $results = (new WC_Multi_Store_Health_Check())->run_health_check();
        mssw_check(!empty($results[MSSW_STORE]['healthy']), 'A working store was reported unhealthy', $results[MSSW_STORE] ?? $results);
        mssw_set_store(['consumer_secret' => 'cs_wrong_secret']);
        $results = (new WC_Multi_Store_Health_Check())->run_health_check();
        mssw_check(empty($results[MSSW_STORE]['healthy']), 'A store that rejects the keys was reported healthy', $results[MSSW_STORE] ?? $results);
        mssw_check(!str_contains(wp_json_encode($results), 'cs_wrong_secret'), 'The health check result shows the secret');
        mssw_set_store();
        break;

    // Sync profiles: save the settings, change them, apply the profile, export and import it.
    case 'profiles':
        mssw_set_settings(['sync_type_default' => 'price_quantity', 'category_auto_create' => false]);
        $id = WC_Multi_Store_Sync_Profiles::create_from_current_settings('E2E profile', 'Saved by the integration test');
        mssw_check($id !== '' && WC_Multi_Store_Sync_Profiles::get($id) !== null, 'The profile was not saved');
        mssw_set_settings(['sync_type_default' => 'quantity', 'category_auto_create' => true]);
        mssw_check(WC_Multi_Store_Sync_Profiles::apply($id), 'The profile could not be applied');
        WC_Multi_Store_Settings::clear_static_cache();
        $settings = WC_Multi_Store_Settings::get_settings(false);
        mssw_check($settings['sync_type_default'] === 'price_quantity' && empty($settings['category_auto_create']), 'Applying the profile did not restore its settings', $settings);
        $json = WC_Multi_Store_Sync_Profiles::export($id);
        $copy = WC_Multi_Store_Sync_Profiles::import((string) $json);
        mssw_check($copy !== null && $copy !== $id && WC_Multi_Store_Sync_Profiles::get($copy)['sync_settings']['sync_type_default'] === 'price_quantity', 'Export and import did not copy the profile');
        mssw_check(WC_Multi_Store_Sync_Profiles::delete($copy) && WC_Multi_Store_Sync_Profiles::get($copy) === null, 'The imported profile could not be deleted');
        mssw_set_settings();
        break;

    // The admin bulk actions queue the right sync type and the queue sends it.
    case 'bulk':
        wp_set_current_user(1);
        new WC_Multi_Store_Bulk_Actions(); // registered only for admin screens
        $products = [mssw_simple('MSS-W-BULK-1'), mssw_simple('MSS-W-BULK-2')];
        $ids = array_map(static fn (WC_Product $p): int => $p->get_id(), $products);
        mssw_reset_queue();
        $_REQUEST['_wpnonce'] = wp_create_nonce('bulk-posts');
        $redirect = apply_filters('handle_bulk_actions-edit-product', 'edit.php?post_type=product', 'mss_sync_full', $ids);
        mssw_check(str_contains($redirect, 'mss_synced=2'), 'The bulk full sync did not report two queued products', $redirect);
        foreach ($ids as $id) {
            $rows = mssw_queue_rows($id, 'pending');
            mssw_check(count($rows) === 1 && $rows[0]['sync_type'] === 'full_product' && $rows[0]['source'] === 'bulk_sync', 'Bulk full sync queued the wrong item', $rows);
        }
        mssw_process_queue();
        mssw_check(mssw_remote_one('MSS-W-BULK-1') !== null && mssw_remote_one('MSS-W-BULK-2') !== null, 'Bulk sync did not create the products');

        $redirect = apply_filters('handle_bulk_actions-edit-product', 'edit.php?post_type=product', 'mss_bulk_delete', $ids);
        mssw_check(str_contains($redirect, 'mss_bulk_deleted=2'), 'Bulk delete did not report two products', $redirect);
        mssw_process_queue();
        mssw_check(mssw_remote_one('MSS-W-BULK-1') === null && mssw_remote_one('MSS-W-BULK-2') === null, 'Bulk delete left products on the target');
        mssw_check(wc_get_product($ids[0]) !== false, 'Bulk delete from remote stores removed the local product');

        // A forged request without the list table nonce does nothing.
        $_REQUEST['_wpnonce'] = 'forged';
        $redirect = apply_filters('handle_bulk_actions-edit-product', 'edit.php?post_type=product', 'mss_sync_full', $ids);
        mssw_check($redirect === 'edit.php?post_type=product' && mssw_queue_rows($ids[0], 'pending') === [], 'A forged bulk request queued products');
        unset($_REQUEST['_wpnonce']);
        break;

    // Deleting a category: "uncategorize" re-sends the products, "delete" removes them remotely.
    case 'category-deletion':
        $gone = mssw_term('MSS-W Gone');
        $product = mssw_simple('MSS-W-CAT-UNCAT', ['category_ids' => [$gone]]);
        mssw_sync($product);
        mssw_set_settings(['category_deletion_action' => 'uncategorize']);
        wp_delete_term($gone, 'product_cat');
        mssw_process_queue();
        $remote = mssw_remote_one('MSS-W-CAT-UNCAT');
        mssw_check(array_column($remote['categories'], 'slug') === ['uncategorized'], 'The product kept the deleted category on the target', $remote['categories']);

        $doomed = mssw_term('MSS-W Doomed');
        $product = mssw_simple('MSS-W-CAT-DELETE', ['category_ids' => [$doomed]]);
        mssw_sync($product);
        mssw_set_settings(['category_deletion_action' => 'delete', 'auto_sync_deletions' => true, 'deletion_mode' => 'trash']);
        wp_delete_term($doomed, 'product_cat');
        mssw_process_queue();
        mssw_check(mssw_remote_one('MSS-W-CAT-DELETE') === null, 'Deleting the category did not remove its product from the target');
        mssw_check(wc_get_product($product->get_id()) === false, 'The "delete" action kept the local product');
        $rows = mssw_queue_rows($product->get_id());
        mssw_check(count($rows) === 1 && $rows[0]['sync_type'] === 'delete_product' && $rows[0]['status'] === 'completed', 'The deletion was not queued exactly once', $rows);
        mssw_set_settings();
        break;

    // Downloadable files reach the target when the feature is on.
    // Run on the target: WooCommerce only stores download URLs from approved directories.
    case 'target-approve-downloads':
        $register = wc_get_container()->get(Automattic\WooCommerce\Internal\ProductDownloads\ApprovedDirectories\Register::class);
        $register->add_approved_directory('http://source/wp-content/uploads/');
        break;

    case 'downloadable':
        mssw_set_settings(['downloadable_files_sync_enabled' => true, 'downloadable_files_sync_transfer_mode' => 'url']);
        $uploads = wp_upload_dir();
        file_put_contents($uploads['basedir'] . '/mssw-manual.pdf', '%PDF-1.4 integration fixture');
        wc_get_container()->get(Automattic\WooCommerce\Internal\ProductDownloads\ApprovedDirectories\Register::class)
            ->add_approved_directory('http://source/wp-content/uploads/');
        $download = new WC_Product_Download();
        $download->set_id('mssw-manual');
        $download->set_name('Manual');
        $download->set_file('http://source/wp-content/uploads/mssw-manual.pdf');
        $product = mssw_simple('MSS-W-DOWNLOAD', ['downloadable' => true, 'virtual' => true, 'download_limit' => 3, 'download_expiry' => 30]);
        $product->set_downloads([$download]);
        $product->save();
        mssw_check(count(wc_get_product($product->get_id())->get_downloads()) === 1, 'The local download was not saved');
        mssw_sync($product);
        $remote = mssw_remote_one('MSS-W-DOWNLOAD');
        mssw_check($remote['downloadable'] === true && $remote['download_limit'] === 3 && $remote['download_expiry'] === 30, 'Download settings not sent', $remote);
        mssw_check(array_column($remote['downloads'], 'file') === ['http://source/wp-content/uploads/mssw-manual.pdf'] && $remote['downloads'][0]['name'] === 'Manual', 'Download file not sent', $remote['downloads']);
        mssw_set_settings();
        break;

    // The Action Scheduler job, not a direct call, runs the queue.
    case 'scheduler':
        delete_transient('wc_mss_ensure_scheduled');
        foreach (as_get_scheduled_actions(['hook' => WC_Multi_Store_Action_Scheduler_Manager::ACTION_HOOK_QUEUE, 'status' => ActionScheduler_Store::STATUS_PENDING], 'ids') as $id) {
            ActionScheduler::store()->cancel_action($id);
        }
        do_action('init');
        mssw_check((bool) as_next_scheduled_action(WC_Multi_Store_Action_Scheduler_Manager::ACTION_HOOK_QUEUE, [], WC_Multi_Store_Action_Scheduler_Manager::ACTION_GROUP), 'The queue job was not scheduled');
        $product = mssw_simple('MSS-W-SCHEDULED');
        mssw_check(mssw_queue_rows($product->get_id(), 'pending') !== [], 'The product was not queued');
        mssw_check(mssw_run_actions(WC_Multi_Store_Action_Scheduler_Manager::ACTION_HOOK_QUEUE) >= 1, 'No queue job ran');
        mssw_check(mssw_remote_one('MSS-W-SCHEDULED') !== null, 'The scheduled queue job did not send the product');
        $failed = as_get_scheduled_actions(['group' => WC_Multi_Store_Action_Scheduler_Manager::ACTION_GROUP, 'status' => ActionScheduler_Store::STATUS_FAILED], 'ids');
        mssw_check($failed === [], 'A plugin job failed', $failed);
        break;

    // After a sync, a scheduled check reads the stock back from the target.
    case 'stock-verify':
        update_option('wc_multi_store_sync_webhook_settings', ['auto_verify' => true]);
        mssw_flush_caches();
        $product = mssw_simple('MSS-W-STOCKV', ['stock_quantity' => 6]);
        mssw_sync($product);
        $scheduled = as_get_scheduled_actions(['hook' => 'wc_multi_store_verify_stock', 'args' => [$product->get_id(), MSSW_STORE, 6], 'status' => ActionScheduler_Store::STATUS_PENDING], 'ids');
        mssw_check(count($scheduled) === 1, 'The stock check was not scheduled after the sync');
        $remote = mssw_remote_one('MSS-W-STOCKV');
        mssw_remote('PUT', 'products/' . $remote['id'], ['stock_quantity' => 2]);
        mssw_run_actions('wc_multi_store_verify_stock');
        $pending = array_values(array_filter(
            WC_Multi_Store_Stock_Verifier::get_discrepancies(['status' => 'pending', 'store_url' => MSSW_STORE])['results'] ?? WC_Multi_Store_Stock_Verifier::get_discrepancies(['status' => 'pending']),
            static fn ($d): bool => (int) ((array) $d)['product_id'] === $product->get_id()
        ));
        mssw_check(count($pending) === 1, 'The stock difference was not recorded', $pending);
        $discrepancy = (array) $pending[0];
        mssw_check((int) $discrepancy['expected_stock'] === 6 && (int) $discrepancy['actual_stock'] === 2, 'The recorded difference has the wrong numbers', $discrepancy);

        // Correcting it from the main store.
        mssw_check(WC_Multi_Store_Stock_Verifier::auto_correct((int) $discrepancy['id']) === true, 'Could not queue the correction');
        mssw_process_queue();
        mssw_check(mssw_remote_one('MSS-W-STOCKV')['stock_quantity'] === 6, 'The correction did not restore the stock on the target');
        delete_option('wc_multi_store_sync_webhook_settings');
        break;

    // Fixtures for the WP-CLI checks in run.sh.
    case 'cli-setup':
        $parent = mssw_term('MSS-W CLI Parent', 'product_cat', ['slug' => 'mssw-cli-parent']);
        $child = mssw_term('MSS-W CLI Child', 'product_cat', ['slug' => 'mssw-cli-child', 'parent' => $parent]);
        update_option('mssw_cli_parent', mssw_simple('MSS-W-CLI-PARENT', ['category_ids' => [$parent]])->get_id());
        update_option('mssw_cli_child', mssw_simple('MSS-W-CLI-CHILD', ['category_ids' => [$child]])->get_id());
        $linked = mssw_simple('MSS-W-CLI-LINK');
        mssw_sync($linked);
        update_option('mssw_cli_link', $linked->get_id());
        update_option('mssw_cli_link_remote', WC_Multi_Store_Remote_Product_Manager::get_stored_remote_id($linked->get_id(), MSSW_STORE));
        // A stored link that points at the wrong remote product.
        WC_Multi_Store_Remote_Product_Manager::save_remote_product_id($linked->get_id(), MSSW_STORE, 999999);
        mssw_reset_queue();
        update_option('wc_multi_store_sync_weekly_verification', ['enabled' => true, 'auto_correct' => false, 'email_enabled' => false]);
        break;

    case 'cli-link-repaired':
        $stored = WC_Multi_Store_Remote_Product_Manager::get_stored_remote_id(mssw_option_id('cli_link'), MSSW_STORE);
        mssw_check($stored === mssw_option_id('cli_link_remote'), '`wp mss audit-links --repair` did not repair the link', $stored);
        break;

    case 'cli-queued':
        $queued = static fn (string $name): bool => mssw_queue_rows(mssw_option_id($name), 'pending') !== [];
        $expected = $arg === 'parent-only' ? [true, false] : [true, true];
        mssw_check([$queued('cli_parent'), $queued('cli_child')] === $expected, "`wp mss sync --category` queued the wrong products ($arg)", [$queued('cli_parent'), $queued('cli_child')]);
        break;

    case 'cli-synced':
        foreach (['MSS-W-CLI-PARENT', 'MSS-W-CLI-CHILD'] as $sku) {
            mssw_check(mssw_remote_one($sku) !== null, "`wp mss queue process` did not send $sku");
        }
        break;

    // `wp mss config export/import`: keys stay out unless asked; import restores settings.
    case 'config-check':
        $config = json_decode((string) file_get_contents($arg), true);
        mssw_check(is_array($config) && !empty($config['plugin_version']), 'The export is not a config file');
        $store = $config['stores'][MSSW_STORE] ?? [];
        $with_keys = ($args[2] ?? '') === 'keys';
        $secret = (string) ($store['consumer_secret'] ?? '');
        mssw_check($with_keys ? $secret === 'cs_integration' : ($secret !== '' && !str_contains($secret, 'cs_integration')), 'The export has the wrong secret handling', $store);
        mssw_check($with_keys || !str_contains((string) file_get_contents($arg), 'cs_integration'), 'The export without keys still contains the secret');
        break;

    case 'config-change':
        delete_option('wc_multi_store_sync_weekly_verification');
        mssw_set_settings(['sync_type_default' => 'quantity']);
        mssw_set_store(['consumer_secret' => 'changed-after-export']);
        break;

    case 'config-verify':
        WC_Multi_Store_Settings::clear_static_cache();
        mssw_check(WC_Multi_Store_Settings::get_settings(false)['sync_type_default'] === 'full_product', 'Import did not restore the settings');
        mssw_check(WC_Multi_Store_Settings::get_store(MSSW_STORE)['consumer_secret'] === ($arg === 'keys' ? 'cs_integration' : 'changed-after-export'), 'Import handled the stored secret wrongly');
        mssw_set_store();
        mssw_set_settings();
        break;

    // The end state: an empty queue and no failed plugin jobs.
    case 'jobs-clean':
        mssw_process_queue();
        global $wpdb;
        $failed = $wpdb->get_results('SELECT product_id, sync_type, last_error FROM ' . $wpdb->prefix . WC_Multi_Store_Queue_Table::TABLE_NAME . " WHERE status IN ('failed', 'pending', 'processing')", ARRAY_A);
        mssw_check($failed === [], 'Queue items were left failed or unprocessed', $failed);
        $jobs = as_get_scheduled_actions(['group' => WC_Multi_Store_Action_Scheduler_Manager::ACTION_GROUP, 'status' => ActionScheduler_Store::STATUS_FAILED], 'ids');
        mssw_check($jobs === [], 'Plugin jobs failed', $jobs);
        break;

    default:
        throw new RuntimeException('Unknown workflow stage: ' . $stage);
}
WP_CLI::success('workflow: ' . trim($stage . ' ' . $arg));
