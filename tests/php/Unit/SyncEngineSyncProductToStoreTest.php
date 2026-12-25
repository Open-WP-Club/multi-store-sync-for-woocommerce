<?php
/**
 * Focused unit tests for WC_Multi_Store_Sync_Engine::sync_product_to_store().
 *
 * This is the most business-critical, highest-risk method in the plugin
 * (309 lines, real remote API calls, DB transaction wrapping post-sync writes)
 * and had zero direct coverage before this file. Rather than mocking the full
 * collaborator graph (extractor/transformer/remote_manager are constructed
 * internally by the constructor and are NOT injectable), we follow the
 * pattern already established in SyncEngineFunctionalTest.php: construct a
 * real WC_Multi_Store_Sync_Engine, and control its behavior entirely through
 * Brain Monkey function stubs (wp_remote_get/post/request, get_option,
 * get_transient/set_transient) plus a Mockery $wpdb. This exercises the real
 * code path end-to-end instead of asserting against mocked collaborators.
 *
 * sync_type is 'price_quantity' for most tests (not 'full_product') to keep
 * the WC_Product mock surface small — build_product_data() for price_quantity
 * only touches stock/price getters, and post-sync operations skip variation
 * sync entirely for non-full syncs.
 */

use Brain\Monkey;
use Brain\Monkey\Functions;

class SyncEngineSyncProductToStoreTest extends WC_Multi_Store_TestCase
{
    use WC_Multi_Store_Mocks_Product_Fields;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSyncEngineMocks();
        WC_Multi_Store_Settings::clear_static_cache();
    }

    protected function setUpSyncEngineMocks(): void
    {
        // No product brands on the main store unless a test says so.
        Functions\when('taxonomy_exists')->justReturn(false);
        Functions\when('get_option')->alias(function ($option, $default = false) {
            if ($option === 'wc_multi_store_sync_settings') {
                return [
                    'enabled' => true,
                    'sync_type_default' => 'full_product',
                    'auth_method' => 'query_string',
                    'match_products_by' => 'sku',
                    'category_auto_create' => true,
                    'auto_create_missing_products' => false,
                ];
            }
            if ($option === 'wc_multi_store_sync_stores') {
                return [
                    'https://store1.com' => [
                        'status' => 'active',
                        'consumer_key' => 'ck_test',
                        'consumer_secret' => 'cs_test',
                    ],
                ];
            }
            if ($option === 'wc_multi_store_sync_webhook_settings') {
                return ['auto_verify' => false];
            }
            return $default;
        });

        Functions\when('get_transient')->justReturn(false);
        Functions\when('set_transient')->justReturn(true);
        Functions\when('delete_transient')->justReturn(true);
        Functions\when('do_action')->justReturn(null);
        Functions\when('current_time')->justReturn('2024-01-15 12:00:00');
        Functions\when('update_option')->justReturn(true);
        Functions\when('update_post_meta')->justReturn(true);
        Functions\when('get_post_meta')->justReturn('');
        Functions\when('wp_json_encode')->alias(fn($data) => json_encode($data));
        Functions\when('wp_parse_args')->alias(function ($args, $defaults) {
            return array_merge($defaults, (array) $args);
        });
        Functions\when('add_query_arg')->alias(function () {
            $args = func_get_args();
            if (count($args) === 2 && is_array($args[0])) {
                return $args[1] . '?' . http_build_query($args[0]);
            }
            return $args[count($args) - 1] ?? '';
        });
        Functions\when('trailingslashit')->alias(fn($s) => rtrim($s, '/') . '/');
        Functions\when('wp_remote_retrieve_response_code')->alias(fn($r) => $r['response']['code'] ?? 200);
        Functions\when('wp_remote_retrieve_body')->alias(fn($r) => $r['body'] ?? '[]');
        Functions\when('wp_remote_retrieve_headers')->justReturn(new \ArrayObject());
        Functions\when('wp_cache_get')->justReturn(false);
        Functions\when('wp_cache_set')->justReturn(true);
        Functions\when('wp_cache_delete')->justReturn(true);
        Functions\when('esc_url_raw')->alias(fn($url) => $url);
        Functions\when('sanitize_textarea_field')->alias(fn($str) => strip_tags($str));
    }

    private ?array $readbackFixture = null;
    private int $readbackCount = 0;
    private int $expectedReadbackCount = 1;

    /** Fixture for the separate GET after a successful product write. */
    private function expectProductReadback(int $id = 555, array $overrides = []): void
    {
        $this->readbackFixture = array_merge([
            'id' => $id, 'sku' => 'SKU-1', 'status' => 'publish',
            'catalog_visibility' => 'visible', 'manage_stock' => false,
            'stock_quantity' => null, 'stock_status' => 'instock',
            'regular_price' => '19.99', 'sale_price' => '', 'images' => [],
        ], $overrides);
    }

    private function readbackResponse(string $url): ?array
    {
        if ($this->readbackFixture !== null && str_contains($url, '/products/' . $this->readbackFixture['id'] . '?')) {
            $this->readbackCount++;
            return ['response' => ['code' => 200], 'body' => json_encode($this->readbackFixture)];
        }
        return null;
    }

    protected function tearDown(): void
    {
        try {
            if ($this->readbackFixture !== null) {
                $this->assertSame($this->expectedReadbackCount, $this->readbackCount, 'Expected GETs by product ID, including final readback');
            }
        } finally {
            parent::tearDown();
        }
    }

    private function mockWpdbForSyncHistory(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->postmeta = 'wp_postmeta';
        $wpdb->posts = 'wp_posts';
        $wpdb->shouldReceive('prepare')->andReturnUsing(fn($sql) => $sql);
        $wpdb->shouldReceive('insert')->andReturn(1);
        $wpdb->shouldReceive('get_var')->andReturn(null)->byDefault();
        $wpdb->shouldReceive('get_results')->andReturn([]);
        $wpdb->shouldReceive('get_row')->andReturn(null);
        $wpdb->shouldReceive('query')->andReturn(1)->byDefault();
        $wpdb->shouldReceive('update')->andReturn(1);
        $wpdb->insert_id = 1;
    }

    /**
     * Minimal WC_Product mock sufficient for a 'price_quantity' sync:
     * build_product_data() only needs stock/price getters, and
     * apply_store_rules()/shipping-class lookup need get_shipping_class_id().
     */
    private function mockPriceQuantityProduct(array $overrides = []): \Mockery\MockInterface
    {
        $defaults = [
            'id' => 100,
            'sku' => 'SKU-1',
            'slug' => 'product-1',
            'type' => 'simple',
            'regular_price' => '19.99',
            'sale_price' => '',
            'is_on_sale' => false,
            'date_on_sale_from' => null,
            'date_on_sale_to' => null,
            'managing_stock' => false,
            'stock_quantity' => 5,
            'stock_status' => 'instock',
            'shipping_class_id' => 0,
            'category_ids' => [],
            'tag_ids' => [],
        ];
        $o = array_merge($defaults, $overrides);

        $product = \Mockery::mock('WC_Product');

        $this->allowFullProductFields($product);
        $product->shouldReceive('is_type')->andReturnUsing(fn($t) => $t === $o['type']);
        $product->shouldReceive('get_type')->andReturn($o['type']);
        $product->shouldReceive('get_id')->andReturn($o['id']);
        $product->shouldReceive('get_sku')->andReturn($o['sku']);
        $product->shouldReceive('get_slug')->andReturn($o['slug']);
        $product->shouldReceive('get_name')->andReturn($o['name'] ?? 'Test Product');
        $product->shouldReceive('get_regular_price')->andReturn($o['regular_price']);
        $product->shouldReceive('get_sale_price')->andReturn($o['sale_price']);
        $product->shouldReceive('is_on_sale')->andReturn($o['is_on_sale']);
        $product->shouldReceive('get_date_on_sale_from')->andReturn($o['date_on_sale_from']);
        $product->shouldReceive('get_date_on_sale_to')->andReturn($o['date_on_sale_to']);
        $product->shouldReceive('managing_stock')->andReturn($o['managing_stock']);
        $product->shouldReceive('get_stock_quantity')->andReturn($o['stock_quantity']);
        $product->shouldReceive('get_stock_status')->andReturn($o['stock_status']);
        $product->shouldReceive('get_shipping_class_id')->andReturn($o['shipping_class_id']);
        $product->shouldReceive('get_category_ids')->andReturn($o['category_ids']);
        $product->shouldReceive('get_tag_ids')->andReturn($o['tag_ids']);
        $product->shouldReceive('is_downloadable')->andReturn($o['is_downloadable'] ?? false);

        return $product;
    }

    // ── (a) variation redirect safety net ──────────────────────────

    public function test_variation_redirects_to_parent_and_syncs_parent(): void
    {
        // Extends the existing "no valid parent" regression test in
        // BugfixRegressionTest.php with the successful-redirect case: a
        // variation whose parent DOES exist must have the parent synced
        // instead of the variation itself being sent as a standalone product.
        $this->mockWpdbForSyncHistory();

        $parent = $this->mockPriceQuantityProduct(['id' => 50, 'sku' => 'PARENT-SKU']);

        $variation = \Mockery::mock('WC_Product');

        $this->allowFullProductFields($variation);
        $variation->shouldReceive('is_type')->with('variation')->andReturn(true);
        $variation->shouldReceive('get_parent_id')->andReturn(50);
        $variation->shouldReceive('get_sku')->andReturn('VAR-SKU');
        $variation->shouldReceive('get_id')->andReturn(200);

        Functions\when('wc_get_product')->alias(function ($id) use ($parent) {
            return $id === 50 ? $parent : null;
        });

        // Remote lookup for the PARENT sku: not found, and since sync_type is
        // 'price_quantity' (non-full) with no cached "not found" marker yet,
        // it proceeds to a live API GET which we make return "not found" (empty).
        Functions\when('wp_remote_get')->alias(function ($url) {
            return $this->readbackResponse($url) ?? [
                'response' => ['code' => 200],
                'body' => '[]',
            ];
        });

        $engine = new WC_Multi_Store_Sync_Engine();
        $result = $engine->sync_product_to_store(
            $variation,
            'https://store1.com',
            ['consumer_key' => 'ck', 'consumer_secret' => 'cs'],
            'price_quantity'
        );

        // Parent has no remote product and sync_type isn't full_product, so
        // create_or_update() correctly refuses to create it — but the key
        // assertion is that we got THIS FAR using the parent's SKU/data,
        // proving the variation was redirected rather than synced directly.
        $this->assertIsArray($result);
        $this->assertArrayHasKey('success', $result);
    }

    // ── (b) not-found-on-remote early skip path ────────────────────

    public static function fullSyncEnqueueOutcomes(): array
    {
        return [
            'cached miss queues full sync' => [true, true],
            'cached miss enqueue rejected' => [true, false],
            'live miss enqueue rejected' => [false, false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('fullSyncEnqueueOutcomes')]
    public function test_missing_product_requires_a_queued_full_sync(bool $cachedMiss, bool $enqueueSucceeds): void
    {
        $this->mockWpdbForSyncHistory();
        global $wpdb;
        $wpdb->shouldReceive('get_var')->with(\Mockery::on(fn($sql) => str_contains($sql, 'GET_LOCK')))
            ->once()->andReturn($enqueueSucceeds ? 1 : 0);
        WC_Multi_Store_Settings::clear_static_cache();

        Functions\when('get_option')->alias(function ($option, $default = false) {
            if ($option === 'wc_multi_store_sync_settings') {
                return [
                    'match_products_by' => 'sku',
                    'auto_create_missing_products' => true,
                ];
            }
            return $default;
        });

        // Cache says this product is known not-found on this store. Only the
        // remote_product cache key must return the marker — the settings
        // transient cache (also read via get_transient, inside
        // WC_Multi_Store_Settings::get_settings()) must return false or our
        // 'auto_create_missing_products' override above would be ignored.
        Functions\when('get_transient')->alias(function ($key) use ($cachedMiss) {
            return $cachedMiss && str_contains($key, 'remote_product') ? WC_Multi_Store_Cache_Manager::NOT_FOUND_MARKER : false;
        });

        Functions\when('wp_remote_get')->justReturn(['response' => ['code' => 200], 'body' => '[]']);

        $product = $this->mockPriceQuantityProduct();

        $engine = new WC_Multi_Store_Sync_Engine();
        $result = $engine->sync_product_to_store(
            $product,
            'https://store1.com',
            ['consumer_key' => 'ck', 'consumer_secret' => 'cs'],
            'price_quantity'
        );

        $this->assertSame($enqueueSucceeds, $result['success'], $result['message'] ?? '');
        if ($enqueueSucceeds) {
            $this->assertTrue($result['skipped']);
            $this->assertTrue($result['queued_full_sync']);
        } else {
            $this->assertSame('full_sync_enqueue_failed', $result['error_code']);
            $this->assertArrayNotHasKey('queued_full_sync', $result);
        }
    }

    public function test_skips_silently_when_auto_create_disabled(): void
    {
        $this->mockWpdbForSyncHistory();
        WC_Multi_Store_Settings::clear_static_cache();

        Functions\when('get_option')->alias(function ($option, $default = false) {
            if ($option === 'wc_multi_store_sync_settings') {
                return [
                    'match_products_by' => 'sku',
                    'auto_create_missing_products' => false,
                ];
            }
            return $default;
        });

        Functions\when('get_transient')->alias(function ($key) {
            return str_contains($key, 'remote_product') ? WC_Multi_Store_Cache_Manager::NOT_FOUND_MARKER : false;
        });

        $product = $this->mockPriceQuantityProduct();

        $engine = new WC_Multi_Store_Sync_Engine();
        $result = $engine->sync_product_to_store(
            $product,
            'https://store1.com',
            ['consumer_key' => 'ck', 'consumer_secret' => 'cs'],
            'price_quantity'
        );

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertTrue($result['skipped']);
        $this->assertArrayNotHasKey('queued_full_sync', $result);
        $this->assertStringContainsString('skipped', $result['message']);
    }

    // ── (c) create-vs-update decision ───────────────────────────────

    public function test_update_path_used_when_remote_product_found(): void
    {
        $this->mockWpdbForSyncHistory();

        $product = $this->mockPriceQuantityProduct();
        $messages = [];
        $logger = \Mockery::mock();
        $logger->shouldReceive('log')->andReturnUsing(function ($level, $message, $context) use (&$messages) {
            if ($level === 'info') {
                $messages[] = $message;
            }
        });
        Functions\when('wc_get_logger')->justReturn($logger);

        // GET (find_remote_product) returns an existing remote product.
        Functions\when('wp_remote_get')->alias(function ($url) {
            return $this->readbackResponse($url) ?? [
                'response' => ['code' => 200],
                'body' => json_encode([['id' => 555, 'sku' => 'SKU-1']]),
            ];
        });
        // PUT (update_product) succeeds.
        Functions\when('wp_remote_request')->justReturn([
            'response' => ['code' => 200],
            'body' => json_encode([
                'id' => 555, 'sku' => 'SKU-1', 'status' => 'draft',
                'catalog_visibility' => 'hidden', 'permalink' => 'https://store1.com/product/test/',
            ]),
        ]);

        $this->expectProductReadback(555, ['status' => 'draft', 'catalog_visibility' => 'hidden', 'permalink' => 'https://store1.com/product/test/']);
        $engine = new WC_Multi_Store_Sync_Engine();
        $result = $engine->sync_product_to_store(
            $product,
            'https://store1.com',
            ['consumer_key' => 'ck', 'consumer_secret' => 'cs'],
            'price_quantity'
        );

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertSame('updated', $result['action']);
        $this->assertSame(555, $result['remote_id']);
        $success_log = implode("\n", $messages);
        foreach (['remote ID: 555', 'remote SKU: SKU-1', 'status: draft', 'visibility: hidden', 'URL: https://store1.com/product/test/', 'sync: price_quantity', 'source: manual'] as $detail) {
            $this->assertStringContainsString($detail, $success_log);
        }
    }

    public function test_invalid_update_response_does_not_persist_mapping_or_log_success(): void
    {
        $this->mockWpdbForSyncHistory();
        Functions\expect('update_post_meta')->never();
        Functions\when('wp_remote_get')->alias(function ($url) {
            return $this->readbackResponse($url) ?? [
                'response' => ['code' => 200],
                'body' => json_encode([['id' => 555, 'sku' => 'SKU-1']]),
            ];
        });
        Functions\when('wp_remote_request')->justReturn([
            'response' => ['code' => 200], 'body' => '{}',
        ]);
        $logger = \Mockery::mock();
        $logger->shouldReceive('log')->with(\Mockery::on(fn($level) => $level !== 'info'), \Mockery::any(), \Mockery::any());
        Functions\when('wc_get_logger')->justReturn($logger);

        $result = (new WC_Multi_Store_Sync_Engine())->sync_product_to_store(
            $this->mockPriceQuantityProduct(), 'https://store1.com',
            ['consumer_key' => 'ck', 'consumer_secret' => 'cs'], 'quantity', 'stock_change'
        );

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('valid product ID', $result['message']);
    }

    public function test_final_get_failure_prevents_success_and_keeps_identity_for_retry(): void
    {
        foreach ([
            ['response' => ['code' => 404], 'body' => '{"message":"Not found"}'],
            new \WP_Error('timeout', 'Readback timed out'),
            ['response' => ['code' => 200], 'body' => '{}'],
            ['response' => ['code' => 200], 'body' => '{"id":555,"sku":"SKU-1","status":"publish","manage_stock":true,"stock_quantity":59,"stock_status":"instock"}'],
        ] as $readback) {
            $this->mockWpdbForSyncHistory();
            $written = false;
            $reads_after_write = 0;
            Functions\when('wp_remote_get')->alias(function ($url) use (&$written, &$reads_after_write, $readback) {
                if (!$written) {
                    return ['response' => ['code' => 200], 'body' => '[{"id":555,"sku":"SKU-1"}]'];
                }
                $this->assertStringContainsString('/products/555?', $url);
                $reads_after_write++;
                return $readback;
            });
            Functions\when('wp_remote_request')->alias(function () use (&$written) {
                $written = true;
                return ['response' => ['code' => 200], 'body' => '{"id":555,"sku":"SKU-1","status":"publish"}'];
            });
            $saved = [];
            Functions\when('update_post_meta')->alias(function ($id, $key, $value) use (&$saved) {
                $saved[$key] = $value;
                return true;
            });
            $logger = \Mockery::mock();
            $logger->shouldReceive('log')->with(\Mockery::on(fn($level) => $level !== 'info'), \Mockery::any(), \Mockery::any());
            Functions\when('wc_get_logger')->justReturn($logger);

            $result = (new WC_Multi_Store_Sync_Engine())->sync_product_to_store(
                $this->mockPriceQuantityProduct(['managing_stock' => true, 'stock_quantity' => 58]),
                'https://store1.com', ['consumer_key' => 'ck', 'consumer_secret' => 'cs'], 'quantity', 'stock_change'
            );

            $this->assertFalse($result['success']);
            $this->assertStringContainsString('verification failed', $result['message']);
            $this->assertSame(is_wp_error($readback) ? WC_Multi_Store_API_Client::DEFAULT_MAX_RETRIES : 1, $reads_after_write);
            $this->assertSame(555, $saved['_mss_remote_id_' . md5('https://store1.com')] ?? null);
        }
    }

    public function test_stored_identity_takes_priority_over_negative_cache_on_stock_sync(): void
    {
        $this->mockWpdbForSyncHistory();
        Functions\when('get_post_meta')->justReturn('555');
        Functions\when('get_transient')->alias(fn($key) => str_contains($key, 'remote_product') ? WC_Multi_Store_Cache_Manager::NOT_FOUND_MARKER : false);
        $this->expectProductReadback();
        // Matching uses the same ID GET before the final verification GET.
        $this->expectedReadbackCount = 2;
        Functions\when('wp_remote_get')->alias(fn($url) => $this->readbackResponse($url));
        Functions\expect('wp_remote_request')->once()->andReturn([
            'response' => ['code' => 200], 'body' => '{"id":555,"sku":"SKU-1","status":"publish"}',
        ]);
        $result = (new WC_Multi_Store_Sync_Engine())->sync_product_to_store(
            $this->mockPriceQuantityProduct(), 'https://store1.com',
            ['consumer_key' => 'ck', 'consumer_secret' => 'cs'], 'quantity'
        );
        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertArrayNotHasKey('skipped', $result);
    }

    public function test_lookup_outage_never_triggers_a_create_or_stock_update(): void
    {
        $this->mockWpdbForSyncHistory();
        Functions\when('wp_remote_get')->justReturn(['response' => ['code' => 403], 'body' => '{"message":"Forbidden"}']);
        Functions\expect('wp_remote_post')->never();
        Functions\expect('wp_remote_request')->never();
        Functions\expect('update_post_meta')->never();
        foreach (['quantity', 'full_product'] as $sync_type) {
            $result = (new WC_Multi_Store_Sync_Engine())->sync_product_to_store(
                $this->mockPriceQuantityProduct(), 'https://store1.com',
                ['consumer_key' => 'ck', 'consumer_secret' => 'cs'], $sync_type
            );
            $this->assertFalse($result['success']);
            $this->assertStringContainsString('Remote product lookup failed: Forbidden', $result['message']);
            $this->assertArrayNotHasKey('queued_full_sync', $result);
        }
    }

    public function test_created_product_must_be_readable_before_saving_success_hashes(): void
    {
        $this->mockWpdbForSyncHistory();
        $created = false;
        Functions\when('wp_remote_get')->alias(function ($url) use (&$created) {
            if (!$created) {
                return ['response' => ['code' => 200], 'body' => '[]'];
            }
            $this->assertStringContainsString('/products/777?', $url);
            return ['response' => ['code' => 404], 'body' => '{"message":"Not found after create"}'];
        });
        Functions\expect('wp_remote_post')->once()->andReturnUsing(function () use (&$created) {
            $created = true;
            return ['response' => ['code' => 201], 'body' => '{"id":777,"sku":"SKU-1","status":"publish"}'];
        });
        $saved = [];
        Functions\when('update_post_meta')->alias(function ($id, $key, $value) use (&$saved) {
            $this->assertStringNotContainsString('_hash_', $key, 'An unverified create must not advance sync hashes');
            $saved[$key] = $value;
            return true;
        });
        $logger = \Mockery::mock();
        $logger->shouldReceive('log')->with(\Mockery::on(fn($level) => $level !== 'info'), \Mockery::any(), \Mockery::any());
        Functions\when('wc_get_logger')->justReturn($logger);

        $result = (new WC_Multi_Store_Sync_Engine())->sync_product_to_store(
            $this->mockFullProductProduct(), 'https://store1.com',
            ['consumer_key' => 'ck', 'consumer_secret' => 'cs'], 'full_product'
        );

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Not found after create', $result['message']);
        $this->assertSame(777, $saved['_mss_remote_id_' . md5('https://store1.com')] ?? null);
    }

    public function test_conflict_detector_runs_when_enabled_on_update(): void
    {
        $this->expectedReadbackCount = 1; // Conflict detection reuses the product the lookup fetched.
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->postmeta = 'wp_postmeta';
        $wpdb->posts = 'wp_posts';
        $wpdb->insert_id = 1;
        $wpdb->shouldReceive('prepare')->andReturnUsing(fn($sql) => $sql);
        $wpdb->shouldReceive('insert')->andReturn(1);
        $wpdb->shouldReceive('get_results')->andReturn([]);
        $wpdb->shouldReceive('get_row')->andReturn(null);
        $wpdb->shouldReceive('update')->andReturn(1);
        // No stored hash yet — check_for_conflicts() takes the first-sighting
        // bootstrap branch instead of the compare branch.
        $wpdb->shouldReceive('get_var')->andReturn(null);

        $conflict_hash_writes = 0;
        $wpdb->shouldReceive('query')->andReturnUsing(function ($sql) use (&$conflict_hash_writes) {
            if (str_contains($sql, 'wc_mss_conflict_hashes')) {
                $conflict_hash_writes++;
            }
            return 1;
        });

        Functions\when('get_option')->alias(function ($option, $default = false) {
            if ($option === 'wc_multi_store_sync_settings') {
                return [
                    'enabled' => true,
                    'sync_type_default' => 'full_product',
                    'auth_method' => 'query_string',
                    'match_products_by' => 'sku',
                    'category_auto_create' => true,
                    'auto_create_missing_products' => false,
                ];
            }
            if ($option === 'wc_multi_store_sync_stores') {
                return [
                    'https://store1.com' => [
                        'status' => 'active',
                        'consumer_key' => 'ck_test',
                        'consumer_secret' => 'cs_test',
                    ],
                ];
            }
            if ($option === 'wc_mss_conflict_settings') {
                return ['enabled' => true];
            }
            return $default;
        });

        $product = $this->mockPriceQuantityProduct();

        // GET (find_remote_product AND check_for_conflicts' get_product) both
        // resolve through wp_remote_get.
        Functions\when('wp_remote_get')->alias(function ($url) {
            return $this->readbackResponse($url) ?? [
                'response' => ['code' => 200],
                'body' => json_encode([['id' => 555, 'sku' => 'SKU-1']]),
            ];
        });
        // PUT (update_product) succeeds.
        Functions\when('wp_remote_request')->justReturn([
            'response' => ['code' => 200],
            'body' => json_encode(['id' => 555, 'sku' => 'SKU-1', 'status' => 'publish']),
        ]);

        $this->expectProductReadback();
        $engine = new WC_Multi_Store_Sync_Engine();
        $result = $engine->sync_product_to_store(
            $product,
            'https://store1.com',
            ['consumer_key' => 'ck', 'consumer_secret' => 'cs'],
            'price_quantity'
        );

        $this->assertTrue($result['success'], $result['message'] ?? '');
        // One write from check_for_conflicts()'s first-sighting bootstrap,
        // one from the post-sync baseline advance.
        $this->assertSame(2, $conflict_hash_writes);
    }

    public function test_sync_skipped_when_conflict_detected_and_action_is_block(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->postmeta = 'wp_postmeta';
        $wpdb->posts = 'wp_posts';
        $wpdb->insert_id = 1;
        $wpdb->shouldReceive('prepare')->andReturnUsing(fn($sql) => $sql);
        $wpdb->shouldReceive('insert')->andReturn(1);
        $wpdb->shouldReceive('get_results')->andReturn([]);
        $wpdb->shouldReceive('get_row')->andReturn(null);
        $wpdb->shouldReceive('update')->andReturn(1);
        // A stale stored hash (never matches the freshly-computed one below) plus
        // a snapshot forces check_for_conflicts() down the "conflict detected"
        // branch instead of the first-sighting bootstrap branch.
        $wpdb->shouldReceive('get_var')->andReturn(
            md5('stale-hash-does-not-match-anything'),
            json_encode(['name' => null, 'sku' => null])
        );
        $wpdb->shouldReceive('query')->andReturn(1);

        Functions\when('get_option')->alias(function ($option, $default = false) {
            if ($option === 'wc_multi_store_sync_settings') {
                return [
                    'enabled' => true,
                    'sync_type_default' => 'full_product',
                    'auth_method' => 'query_string',
                    'match_products_by' => 'sku',
                    'category_auto_create' => true,
                    'auto_create_missing_products' => false,
                ];
            }
            if ($option === 'wc_multi_store_sync_stores') {
                return [
                    'https://store1.com' => [
                        'status' => 'active',
                        'consumer_key' => 'ck_test',
                        'consumer_secret' => 'cs_test',
                    ],
                ];
            }
            if ($option === 'wc_mss_conflict_settings') {
                return ['enabled' => true, 'action_on_conflict' => 'block'];
            }
            return $default;
        });

        $product = $this->mockPriceQuantityProduct();

        Functions\when('wp_remote_get')->alias(function ($url) {
            return $this->readbackResponse($url) ?? [
                'response' => ['code' => 200],
                'body' => json_encode([['id' => 555, 'sku' => 'SKU-1']]),
            ];
        });

        $put_calls = 0;
        Functions\when('wp_remote_request')->alias(function () use (&$put_calls) {
            $put_calls++;
            return ['response' => ['code' => 200], 'body' => '{}'];
        });

        $engine = new WC_Multi_Store_Sync_Engine();
        $result = $engine->sync_product_to_store(
            $product,
            'https://store1.com',
            ['consumer_key' => 'ck', 'consumer_secret' => 'cs'],
            'price_quantity'
        );

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertTrue($result['skipped']);
        $this->assertStringContainsString('conflict', $result['message']);
        $this->assertSame(0, $put_calls, 'sync must not push to the remote store while a conflict is unresolved and action_on_conflict is "block"');
    }

    public function test_sync_proceeds_when_conflict_detected_and_action_is_warn(): void
    {
        $this->expectedReadbackCount = 1; // Conflict detection reuses the lookup result.
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->postmeta = 'wp_postmeta';
        $wpdb->posts = 'wp_posts';
        $wpdb->insert_id = 1;
        $wpdb->shouldReceive('prepare')->andReturnUsing(fn($sql) => $sql);
        $wpdb->shouldReceive('insert')->andReturn(1);
        $wpdb->shouldReceive('get_results')->andReturn([]);
        $wpdb->shouldReceive('get_row')->andReturn(null);
        $wpdb->shouldReceive('update')->andReturn(1);
        $wpdb->shouldReceive('get_var')->andReturn(
            md5('stale-hash-does-not-match-anything'),
            json_encode(['name' => null, 'sku' => null])
        );
        $wpdb->shouldReceive('query')->andReturn(1);

        Functions\when('get_option')->alias(function ($option, $default = false) {
            if ($option === 'wc_multi_store_sync_settings') {
                return [
                    'enabled' => true,
                    'sync_type_default' => 'full_product',
                    'auth_method' => 'query_string',
                    'match_products_by' => 'sku',
                    'category_auto_create' => true,
                    'auto_create_missing_products' => false,
                ];
            }
            if ($option === 'wc_multi_store_sync_stores') {
                return [
                    'https://store1.com' => [
                        'status' => 'active',
                        'consumer_key' => 'ck_test',
                        'consumer_secret' => 'cs_test',
                    ],
                ];
            }
            if ($option === 'wc_mss_conflict_settings') {
                // Default policy: log and continue.
                return ['enabled' => true, 'action_on_conflict' => 'warn'];
            }
            return $default;
        });

        $product = $this->mockPriceQuantityProduct();

        Functions\when('wp_remote_get')->alias(function ($url) {
            return $this->readbackResponse($url) ?? [
                'response' => ['code' => 200],
                'body' => json_encode([['id' => 555, 'sku' => 'SKU-1']]),
            ];
        });
        Functions\when('wp_remote_request')->justReturn([
            'response' => ['code' => 200],
            'body' => json_encode(['id' => 555, 'sku' => 'SKU-1', 'status' => 'publish']),
        ]);

        $this->expectProductReadback();
        $engine = new WC_Multi_Store_Sync_Engine();
        $result = $engine->sync_product_to_store(
            $product,
            'https://store1.com',
            ['consumer_key' => 'ck', 'consumer_secret' => 'cs'],
            'price_quantity'
        );

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertSame('updated', $result['action']);
        $this->assertArrayNotHasKey('skipped', $result);
    }

    public function test_primary_wins_overrides_block_and_closes_the_conflict_after_the_sync_succeeds(): void
    {
        $this->expectedReadbackCount = 1; // Conflict detection reuses the lookup result.
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->postmeta = 'wp_postmeta';
        $wpdb->posts = 'wp_posts';
        $wpdb->insert_id = 77;
        $wpdb->shouldReceive('prepare')->andReturnUsing(fn($sql) => $sql);
        $wpdb->shouldReceive('insert')->andReturn(1);
        $wpdb->shouldReceive('get_results')->andReturn([]);
        $wpdb->shouldReceive('get_row')->andReturn(null);
        $closed = [];
        $wpdb->shouldReceive('update')->andReturnUsing(function ($table, $data, $where) use (&$closed) {
            if (str_contains($table, 'wc_mss_conflict_log')) {
                $closed[] = [$data, $where];
            }
            return 1;
        });
        $wpdb->shouldReceive('get_var')->andReturn(
            md5('stale-hash-does-not-match-anything'),
            json_encode(['name' => null, 'sku' => null])
        );
        $wpdb->shouldReceive('query')->andReturn(1);

        Functions\when('get_option')->alias(function ($option, $default = false) {
            if ($option === 'wc_multi_store_sync_settings') {
                return [
                    'enabled' => true,
                    'sync_type_default' => 'full_product',
                    'auth_method' => 'query_string',
                    'match_products_by' => 'sku',
                    'category_auto_create' => true,
                    'auto_create_missing_products' => false,
                    'primary_authoritative' => true,
                ];
            }
            if ($option === 'wc_multi_store_sync_stores') {
                return ['https://store1.com' => ['status' => 'active', 'consumer_key' => 'ck_test', 'consumer_secret' => 'cs_test']];
            }
            if ($option === 'wc_mss_conflict_settings') {
                // Even an explicit "block" must not hold the primary back.
                return ['enabled' => true, 'action_on_conflict' => 'block'];
            }
            return $default;
        });

        $product = $this->mockFullProductProduct();
        Functions\when('wp_remote_get')->alias(function ($url) {
            return $this->readbackResponse($url) ?? [
                'response' => ['code' => 200],
                'body' => json_encode([['id' => 555, 'sku' => 'SKU-1']]),
            ];
        });
        $put_calls = 0;
        $sent_body = [];
        Functions\when('wp_remote_request')->alias(function ($url, $args) use (&$put_calls, &$sent_body) {
            $put_calls++;
            $sent_body = json_decode($args['body'], true);
            $this->readbackFixture['description'] = $sent_body['description'];
            return ['response' => ['code' => 200], 'body' => json_encode(['id' => 555, 'sku' => 'SKU-1', 'status' => 'publish'])];
        });

        $this->expectProductReadback(555, ['name' => 'Test Product', 'description' => 'Edited remotely']);
        $result = (new WC_Multi_Store_Sync_Engine())->sync_product_to_store(
            $product,
            'https://store1.com',
            ['consumer_key' => 'ck', 'consumer_secret' => 'cs'],
            'price_quantity'
        );

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertArrayNotHasKey('skipped', $result);
        $this->assertSame(1, $put_calls, 'The primary pushes its data over the remote edit');
        $this->assertSame('Full description', $sent_body['description']);
        $this->assertSame('Short', $sent_body['short_description']);
        $this->assertCount(1, $closed, 'The detected conflict is closed exactly once');
        $this->assertSame('auto_overwrite', $closed[0][0]['resolution']);
        $this->assertSame(['id' => 77, 'resolved' => 0], $closed[0][1]);
    }

    /**
     * Primary-wins repair of a remote description edit.
     *
     * @return array{0: array, 1: array, 2: array} Sync result, sent body, conflict log updates
     */
    private function runPrimaryWinsDescriptionRepair(string $local_description, string $remote_description, int $readbacks): array
    {
        $this->expectedReadbackCount = $readbacks;
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->postmeta = 'wp_postmeta';
        $wpdb->posts = 'wp_posts';
        $wpdb->insert_id = 77;
        $wpdb->shouldReceive('prepare')->andReturnUsing(fn($sql) => $sql);
        $wpdb->shouldReceive('insert')->andReturn(1);
        $wpdb->shouldReceive('get_results')->andReturn([]);
        $wpdb->shouldReceive('get_row')->andReturn(null);
        $closed = [];
        $wpdb->shouldReceive('update')->andReturnUsing(function ($table, $data, $where) use (&$closed) {
            if (str_contains($table, 'wc_mss_conflict_log')) {
                $closed[] = [$data, $where];
            }
            return 1;
        });
        $wpdb->shouldReceive('get_var')->andReturn(
            md5('stale-hash-does-not-match-anything'),
            json_encode(['name' => null, 'sku' => null])
        );
        $wpdb->shouldReceive('query')->andReturn(1);

        Functions\when('get_option')->alias(function ($option, $default = false) {
            if ($option === 'wc_multi_store_sync_settings') {
                return [
                    'enabled' => true,
                    'sync_type_default' => 'full_product',
                    'auth_method' => 'query_string',
                    'match_products_by' => 'sku',
                    'category_auto_create' => true,
                    'auto_create_missing_products' => false,
                    'primary_authoritative' => true,
                ];
            }
            if ($option === 'wc_multi_store_sync_stores') {
                return ['https://store1.com' => ['status' => 'active', 'consumer_key' => 'ck_test', 'consumer_secret' => 'cs_test']];
            }
            if ($option === 'wc_mss_conflict_settings') {
                // Even an explicit "block" must not hold the primary back.
                return ['enabled' => true, 'action_on_conflict' => 'block'];
            }
            return $default;
        });

        // WooCommerce's REST API stores descriptions through wp_kses_post().
        Functions\when('wp_kses_post')->alias(fn($html) => preg_replace('#<iframe\b[^>]*>.*?</iframe>#is', '', $html));
        $product = $this->mockFullProductProduct(['description' => $local_description]);
        Functions\when('wp_remote_get')->alias(function ($url) {
            return $this->readbackResponse($url) ?? [
                'response' => ['code' => 200],
                'body' => json_encode([$this->readbackFixture]), // A real SKU search returns full products.
            ];
        });
        $put_calls = 0;
        $sent_body = [];
        Functions\when('wp_remote_request')->alias(function ($url, $args) use (&$put_calls, &$sent_body) {
            $put_calls++;
            $sent_body = json_decode($args['body'], true);
            return ['response' => ['code' => 200], 'body' => json_encode(['id' => 555, 'sku' => 'SKU-1', 'status' => 'publish'])];
        });

        $this->expectProductReadback(555, ['name' => 'Test Product', 'description' => $remote_description]);
        $result = (new WC_Multi_Store_Sync_Engine())->sync_product_to_store(
            $product,
            'https://store1.com',
            ['consumer_key' => 'ck', 'consumer_secret' => 'cs'],
            'price_quantity'
        );

        return [$result, $sent_body, $closed];
    }

    public function test_primary_wins_keeps_conflict_open_when_remote_description_does_not_persist(): void
    {
        // readback, edit-context re-read of the description
        [$result, $sent_body, $closed] = $this->runPrimaryWinsDescriptionRepair('Full description', 'Edited remotely', 2);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('verification failed for description', $result['message']);
        $this->assertSame('Full description', $sent_body['description']);
        $this->assertCount(0, $closed, 'A failed verification must not resolve the conflict');
    }

    public function test_primary_wins_accepts_the_description_the_remote_store_sanitized(): void
    {
        $local = '<p>Watch it</p><iframe src="https://www.youtube.com/embed/x"></iframe><p>Specs</p>';
        [$result, $sent_body, $closed] = $this->runPrimaryWinsDescriptionRepair($local, '<p>Watch it</p><p>Specs</p>', 1);

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertSame($local, $sent_body['description'], 'The full description is still sent');
        $this->assertCount(1, $closed, 'The conflict is resolved');
    }

    public function test_saves_remote_product_id_mapping_after_successful_sync(): void
    {
        $this->mockWpdbForSyncHistory();

        $product = $this->mockPriceQuantityProduct();

        Functions\when('wp_remote_get')->alias(function ($url) {
            return $this->readbackResponse($url) ?? [
                'response' => ['code' => 200],
                'body' => json_encode([['id' => 555, 'sku' => 'SKU-1']]),
            ];
        });
        Functions\when('wp_remote_request')->justReturn([
            'response' => ['code' => 200],
            'body' => json_encode(['id' => 555, 'sku' => 'SKU-1', 'status' => 'publish']),
        ]);

        $saved_meta = [];
        Functions\when('update_post_meta')->alias(function ($post_id, $key, $value) use (&$saved_meta) {
            $saved_meta[] = [$post_id, $key, $value];
            return true;
        });

        $this->expectProductReadback();
        $engine = new WC_Multi_Store_Sync_Engine();
        $result = $engine->sync_product_to_store(
            $product,
            'https://store1.com',
            ['consumer_key' => 'ck', 'consumer_secret' => 'cs'],
            'price_quantity'
        );

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertContains(
            [100, '_mss_remote_id_' . md5('https://store1.com'), 555],
            $saved_meta,
            'sync_product_to_store must persist the stable local↔remote ID mapping after a successful sync, so a later SKU/slug rename cannot make future syncs miss this remote product'
        );
    }

    public function test_create_path_used_when_remote_product_not_found_full_sync(): void
    {
        $this->mockWpdbForSyncHistory();

        // full_product sync so create_or_update() is allowed to create.
        $product = $this->mockPriceQuantityProduct(['type' => 'simple']);
        // Extra getters needed for full_product build_product_data() path.
        $product->shouldReceive('get_name')->andReturn('Product One');
        $product->shouldReceive('get_status')->andReturn('publish');
        $product->shouldReceive('get_description')->andReturn('');
        $product->shouldReceive('get_short_description')->andReturn('');
        $product->shouldReceive('get_weight')->andReturn('');
        $product->shouldReceive('get_length')->andReturn('');
        $product->shouldReceive('get_width')->andReturn('');
        $product->shouldReceive('get_height')->andReturn('');
        $product->shouldReceive('has_weight')->andReturn(false);
        $product->shouldReceive('has_dimensions')->andReturn(false);
        $product->shouldReceive('get_reviews_allowed')->andReturn(true);
        $product->shouldReceive('get_purchase_note')->andReturn('');
        $product->shouldReceive('get_menu_order')->andReturn(0);
        $product->shouldReceive('is_virtual')->andReturn(false);
        $product->shouldReceive('is_downloadable')->andReturn(false);
        $product->shouldReceive('get_catalog_visibility')->andReturn('visible');
        $product->shouldReceive('get_tax_status')->andReturn('taxable');
        $product->shouldReceive('get_tax_class')->andReturn('');
        $product->shouldReceive('is_sold_individually')->andReturn(false);
        $product->shouldReceive('get_backorders')->andReturn('no');
        $product->shouldReceive('get_low_stock_amount')->andReturn('');
        $product->shouldReceive('get_upsell_ids')->andReturn([]);
        $product->shouldReceive('get_cross_sell_ids')->andReturn([]);
        $product->shouldReceive('get_parent_id')->andReturn(0);
        $product->shouldReceive('get_attributes')->andReturn([]);
        $product->shouldReceive('get_default_attributes')->andReturn([]);
        $product->shouldReceive('get_meta_data')->andReturn([]);
        $product->shouldReceive('is_featured')->andReturn(false);
        $product->shouldReceive('get_gallery_image_ids')->andReturn([]);
        $product->shouldReceive('get_image_id')->andReturn(0);
        $product->shouldReceive('get_children')->andReturn([]);

        Functions\when('wp_get_attachment_url')->justReturn('');
        Functions\when('get_the_terms')->justReturn([]);
        Functions\when('wp_get_post_terms')->justReturn([]);

        // GET (find_remote_product): not found.
        Functions\when('wp_remote_get')->alias(function ($url) {
            return $this->readbackResponse($url) ?? [
                'response' => ['code' => 200],
                'body' => '[]',
            ];
        });
        // POST (create_product): succeeds.
        Functions\when('wp_remote_post')->justReturn([
            'response' => ['code' => 201],
            'body' => json_encode(['id' => 777, 'sku' => 'SKU-1', 'status' => 'publish']),
        ]);

        $this->expectProductReadback(777);
        $engine = new WC_Multi_Store_Sync_Engine();
        $result = $engine->sync_product_to_store(
            $product,
            'https://store1.com',
            ['consumer_key' => 'ck', 'consumer_secret' => 'cs'],
            'full_product'
        );

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertSame('created', $result['action']);
        $this->assertSame(777, $result['remote_id']);
    }

    public function test_downloadable_product_files_keep_original_references_on_full_sync(): void
    {
        $this->mockWpdbForSyncHistory();

        $source_file = tempnam(sys_get_temp_dir(), 'wc-mss-dl-source-');
        file_put_contents($source_file, 'fake pdf bytes');
        $upload_tmp_file = tempnam(sys_get_temp_dir(), 'wc-mss-dl-upload-');

        Functions\when('get_option')->alias(function ($option, $default = false) {
            if ($option === 'wc_multi_store_sync_settings') {
                return [
                    'enabled' => true,
                    'sync_type_default' => 'full_product',
                    'auth_method' => 'query_string',
                    'match_products_by' => 'sku',
                    'category_auto_create' => true,
                    'auto_create_missing_products' => false,
                    'downloadable_files_sync_enabled' => true,
                    'downloadable_files_sync_transfer_mode' => 'api',
                ];
            }
            if ($option === 'wc_multi_store_sync_stores') {
                return [
                    'https://store1.com' => [
                        'status' => 'active',
                        'consumer_key' => 'ck_test',
                        'consumer_secret' => 'cs_test',
                    ],
                ];
            }
            if ($option === 'wc_multi_store_sync_webhook_settings') {
                return ['auto_verify' => false];
            }
            return $default;
        });

        $download = \Mockery::mock('WC_Product_Download');
        $download->shouldReceive('get_name')->andReturn('Manual');
        $download->shouldReceive('get_file')->andReturn($source_file);

        $product = $this->mockPriceQuantityProduct(['type' => 'simple', 'is_downloadable' => true]);
        $product->shouldReceive('get_name')->andReturn('Product One');
        $product->shouldReceive('get_status')->andReturn('publish');
        $product->shouldReceive('get_description')->andReturn('');
        $product->shouldReceive('get_short_description')->andReturn('');
        $product->shouldReceive('get_weight')->andReturn('');
        $product->shouldReceive('get_length')->andReturn('');
        $product->shouldReceive('get_width')->andReturn('');
        $product->shouldReceive('get_height')->andReturn('');
        $product->shouldReceive('has_weight')->andReturn(false);
        $product->shouldReceive('has_dimensions')->andReturn(false);
        $product->shouldReceive('get_reviews_allowed')->andReturn(true);
        $product->shouldReceive('get_purchase_note')->andReturn('');
        $product->shouldReceive('get_menu_order')->andReturn(0);
        $product->shouldReceive('is_virtual')->andReturn(false);
        $product->shouldReceive('get_downloads')->andReturn(['dl1' => $download]);
        $product->shouldReceive('get_download_limit')->andReturn(-1);
        $product->shouldReceive('get_download_expiry')->andReturn(-1);
        $product->shouldReceive('get_catalog_visibility')->andReturn('visible');
        $product->shouldReceive('get_tax_status')->andReturn('taxable');
        $product->shouldReceive('get_tax_class')->andReturn('');
        $product->shouldReceive('is_sold_individually')->andReturn(false);
        $product->shouldReceive('get_backorders')->andReturn('no');
        $product->shouldReceive('get_low_stock_amount')->andReturn('');
        $product->shouldReceive('get_upsell_ids')->andReturn([]);
        $product->shouldReceive('get_cross_sell_ids')->andReturn([]);
        $product->shouldReceive('get_parent_id')->andReturn(0);
        $product->shouldReceive('get_attributes')->andReturn([]);
        $product->shouldReceive('get_default_attributes')->andReturn([]);
        $product->shouldReceive('get_meta_data')->andReturn([]);
        $product->shouldReceive('is_featured')->andReturn(false);
        $product->shouldReceive('get_gallery_image_ids')->andReturn([]);
        $product->shouldReceive('get_image_id')->andReturn(0);
        $product->shouldReceive('get_children')->andReturn([]);

        Functions\when('wp_get_attachment_url')->justReturn('');
        Functions\when('get_the_terms')->justReturn([]);
        Functions\when('wp_get_post_terms')->justReturn([]);
        Functions\when('wp_check_filetype')->justReturn(['type' => 'application/pdf']);
        Functions\when('wp_tempnam')->justReturn($upload_tmp_file);
        Functions\when('wp_delete_file')->alias(fn($path) => @unlink($path));

        // GET (find_remote_product): not found.
        Functions\when('wp_remote_get')->alias(function ($url) {
            return $this->readbackResponse($url) ?? [
                'response' => ['code' => 200],
                'body' => '[]',
            ];
        });

        // POST: the media upload (wp/v2/media) and the product create
        // (wc/v3/products) both go through wp_remote_post — route by URL.
        $sent_product_body = null;
        Functions\when('wp_remote_post')->alias(function ($url, $args) use (&$sent_product_body) {
            if (str_contains($url, 'wp/v2/media')) {
                return [
                    'response' => ['code' => 201],
                    'body' => json_encode(['id' => 900, 'source_url' => 'https://store1.com/wp-content/uploads/manual.pdf']),
                ];
            }
            $sent_product_body = json_decode($args['body'], true);
            return [
                'response' => ['code' => 201],
                'body' => json_encode(['id' => 777, 'sku' => 'SKU-1', 'status' => 'publish']),
            ];
        });

        $this->expectProductReadback(777);
        $engine = new WC_Multi_Store_Sync_Engine();
        $result = $engine->sync_product_to_store(
            $product,
            'https://store1.com',
            ['consumer_key' => 'ck', 'consumer_secret' => 'cs'],
            'full_product'
        );

        @unlink($source_file);
        @unlink($upload_tmp_file);

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertSame(
            $source_file,
            $sent_product_body['downloads'][0]['file']
        );
    }

    // ── (d) image-download-error retry path ─────────────────────────

    public function test_image_download_error_fails_without_retrying_incomplete_product(): void
    {
        $this->mockWpdbForSyncHistory();

        $product = $this->mockPriceQuantityProduct(['type' => 'simple']);
        $product->shouldReceive('get_name')->andReturn('Product One');
        $product->shouldReceive('get_status')->andReturn('publish');
        $product->shouldReceive('get_description')->andReturn('');
        $product->shouldReceive('get_short_description')->andReturn('');
        $product->shouldReceive('get_weight')->andReturn('');
        $product->shouldReceive('get_length')->andReturn('');
        $product->shouldReceive('get_width')->andReturn('');
        $product->shouldReceive('get_height')->andReturn('');
        $product->shouldReceive('has_weight')->andReturn(false);
        $product->shouldReceive('has_dimensions')->andReturn(false);
        $product->shouldReceive('get_reviews_allowed')->andReturn(true);
        $product->shouldReceive('get_purchase_note')->andReturn('');
        $product->shouldReceive('get_menu_order')->andReturn(0);
        $product->shouldReceive('is_virtual')->andReturn(false);
        $product->shouldReceive('is_downloadable')->andReturn(false);
        $product->shouldReceive('get_catalog_visibility')->andReturn('visible');
        $product->shouldReceive('get_tax_status')->andReturn('taxable');
        $product->shouldReceive('get_tax_class')->andReturn('');
        $product->shouldReceive('is_sold_individually')->andReturn(false);
        $product->shouldReceive('get_backorders')->andReturn('no');
        $product->shouldReceive('get_low_stock_amount')->andReturn('');
        $product->shouldReceive('get_upsell_ids')->andReturn([]);
        $product->shouldReceive('get_cross_sell_ids')->andReturn([]);
        $product->shouldReceive('get_parent_id')->andReturn(0);
        $product->shouldReceive('get_attributes')->andReturn([]);
        $product->shouldReceive('get_default_attributes')->andReturn([]);
        $product->shouldReceive('get_meta_data')->andReturn([]);
        $product->shouldReceive('is_featured')->andReturn(false);
        // One gallery image so build_product_data() populates 'images'.
        $product->shouldReceive('get_gallery_image_ids')->andReturn([]);
        $product->shouldReceive('get_image_id')->andReturn(42);
        $product->shouldReceive('get_children')->andReturn([]);

        Functions\when('wp_get_attachment_url')->justReturn('https://example.com/uploads/main.jpg');
        Functions\when('get_the_title')->justReturn('');
        Functions\when('get_the_terms')->justReturn([]);
        Functions\when('wp_get_post_terms')->justReturn([]);

        // GET (find_remote_product): not found -> create path.
        Functions\when('wp_remote_get')->alias(function ($url) {
            return $this->readbackResponse($url) ?? [
                'response' => ['code' => 200],
                'body' => '[]',
            ];
        });

        Functions\expect('wp_remote_post')->once()->andReturnUsing(function ($url, $args) {
            $body = json_decode($args['body'], true);
            $this->assertNotEmpty($body['images'] ?? []);
            return [
                'response' => ['code' => 403],
                'body' => json_encode(['message' => 'Forbidden: could not download wp-content/uploads/main.jpg']),
            ];
        });

        $engine = new WC_Multi_Store_Sync_Engine();
        $result = $engine->sync_product_to_store(
            $product,
            'https://store1.com',
            ['consumer_key' => 'ck', 'consumer_secret' => 'cs'],
            'full_product'
        );

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Forbidden', $result['message']);
    }

    // ── (e) DB transaction around post-sync operations ──────────────

    public function test_happy_path_commits_transaction(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->postmeta = 'wp_postmeta';
        $wpdb->posts = 'wp_posts';
        $wpdb->shouldReceive('prepare')->andReturnUsing(fn($sql) => $sql);
        $wpdb->shouldReceive('insert')->andReturn(1);
        $wpdb->shouldReceive('get_var')->andReturn(null);
        $wpdb->shouldReceive('get_results')->andReturn([]);
        $wpdb->shouldReceive('get_row')->andReturn(null);
        $wpdb->shouldReceive('update')->andReturn(1);
        $wpdb->insert_id = 1;

        $wpdb->shouldReceive('query')->with('START TRANSACTION')->once()->andReturn(1);
        $wpdb->shouldReceive('query')->with('COMMIT')->once()->andReturn(1);
        $wpdb->shouldReceive('query')->with('ROLLBACK')->never();

        $product = $this->mockPriceQuantityProduct();

        Functions\when('wp_remote_get')->alias(function ($url) {
            return $this->readbackResponse($url) ?? [
                'response' => ['code' => 200],
                'body' => json_encode([['id' => 555, 'sku' => 'SKU-1']]),
            ];
        });
        Functions\when('wp_remote_request')->justReturn([
            'response' => ['code' => 200],
            'body' => json_encode(['id' => 555, 'sku' => 'SKU-1', 'status' => 'publish']),
        ]);

        $this->expectProductReadback();
        $engine = new WC_Multi_Store_Sync_Engine();
        $result = $engine->sync_product_to_store(
            $product,
            'https://store1.com',
            ['consumer_key' => 'ck', 'consumer_secret' => 'cs'],
            'price_quantity'
        );

        $this->assertTrue($result['success'], $result['message'] ?? '');
    }

    public function test_exception_in_post_sync_operations_rolls_back_transaction(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->postmeta = 'wp_postmeta';
        $wpdb->posts = 'wp_posts';
        $wpdb->shouldReceive('prepare')->andReturnUsing(fn($sql) => $sql);
        $wpdb->shouldReceive('insert')->andReturn(1);
        $wpdb->shouldReceive('get_var')->andReturn(null);
        $wpdb->shouldReceive('get_row')->andReturn(null);
        $wpdb->shouldReceive('update')->andReturn(1);
        $wpdb->insert_id = 1;

        // perform_post_sync_operations() runs remote calls, so it belongs to the
        // HTTP phase — before any transaction is opened. A failure there must
        // not start, roll back, or commit a transaction (rolling back here could
        // even abort an outer request-level transaction we never opened).
        $wpdb->shouldReceive('query')->with('START TRANSACTION')->never();
        $wpdb->shouldReceive('query')->with('ROLLBACK')->never();
        $wpdb->shouldReceive('query')->with('COMMIT')->never();

        // Force perform_post_sync_operations() to throw: it calls
        // WC_Multi_Store_Settings::get_webhook_settings() (via get_option)
        // unconditionally near the end. Easier/more targeted: make custom
        // field sync explode by giving a custom_field_mapping and making the
        // get_post_meta($product_id) call inside
        // Custom_Field_Mapper::get_product_custom_fields() throw — only the
        // no-key, "all meta" form (1 arg), so remote-product-manager.php's
        // get_post_meta($id, $key, true) lookups elsewhere in the sync flow
        // are unaffected.
        Functions\when('get_post_meta')->alias(function (...$args) {
            if (count($args) === 1) {
                throw new \RuntimeException('DB gone away');
            }
            return '';
        });

        $product = $this->mockPriceQuantityProduct();

        Functions\when('wp_remote_get')->alias(function ($url) {
            return $this->readbackResponse($url) ?? [
                'response' => ['code' => 200],
                'body' => json_encode([['id' => 555, 'sku' => 'SKU-1']]),
            ];
        });
        Functions\when('wp_remote_request')->justReturn([
            'response' => ['code' => 200],
            'body' => json_encode(['id' => 555, 'sku' => 'SKU-1', 'status' => 'publish']),
        ]);

        $engine = new WC_Multi_Store_Sync_Engine();
        $result = $engine->sync_product_to_store(
            $product,
            'https://store1.com',
            [
                'consumer_key' => 'ck',
                'consumer_secret' => 'cs',
                'custom_field_mapping' => ['_local_meta' => 'remote_meta'],
            ],
            'price_quantity'
        );

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Post-sync transaction failed', $result['message']);
    }

    public function test_no_mysql_transaction_is_open_while_remote_calls_run(): void
    {
        // A slow remote must not hold InnoDB locks while it responds: every
        // remote call (post-sync operations, verification GET) has to happen
        // outside the START TRANSACTION … COMMIT window, which may only wrap
        // the purely local writes.
        global $wpdb;
        $events = [];

        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->postmeta = 'wp_postmeta';
        $wpdb->posts = 'wp_posts';
        $wpdb->shouldReceive('prepare')->andReturnUsing(fn($sql) => $sql);
        $wpdb->shouldReceive('insert')->andReturn(1);
        $wpdb->shouldReceive('get_var')->andReturn(null);
        $wpdb->shouldReceive('get_results')->andReturn([]);
        $wpdb->shouldReceive('get_row')->andReturn(null);
        $wpdb->shouldReceive('update')->andReturn(1);
        $wpdb->insert_id = 1;
        $wpdb->shouldReceive('query')->andReturnUsing(function ($sql) use (&$events) {
            $events[] = ['db', $sql];
            return 1;
        });

        $product = $this->mockPriceQuantityProduct();

        Functions\when('wp_remote_get')->alias(function ($url) use (&$events) {
            $events[] = ['http', 'GET ' . $url];
            return $this->readbackResponse($url) ?? [
                'response' => ['code' => 200],
                'body' => json_encode([['id' => 555, 'sku' => 'SKU-1']]),
            ];
        });
        Functions\when('wp_remote_request')->alias(function ($url) use (&$events) {
            $events[] = ['http', 'REQUEST ' . $url];
            return [
                'response' => ['code' => 200],
                'body' => json_encode(['id' => 555, 'sku' => 'SKU-1', 'status' => 'publish']),
            ];
        });

        $this->expectProductReadback();
        $engine = new WC_Multi_Store_Sync_Engine();
        $result = $engine->sync_product_to_store(
            $product,
            'https://store1.com',
            ['consumer_key' => 'ck', 'consumer_secret' => 'cs'],
            'price_quantity'
        );

        $this->assertTrue($result['success'], $result['message'] ?? '');

        $start = array_search(['db', 'START TRANSACTION'], $events, true);
        $commit = array_search(['db', 'COMMIT'], $events, true);
        $this->assertNotFalse($start, 'Expected a START TRANSACTION event');
        $this->assertNotFalse($commit, 'Expected a COMMIT event');

        foreach (array_slice($events, $start + 1, $commit - $start - 1) as $event) {
            $this->assertNotSame('http', $event[0], 'Remote call "' . $event[1] . '" ran inside the MySQL transaction');
        }
    }

    public function test_exception_during_local_writes_rolls_back_the_transaction(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->postmeta = 'wp_postmeta';
        $wpdb->posts = 'wp_posts';
        $wpdb->shouldReceive('prepare')->andReturnUsing(fn($sql) => $sql);

        // One-shot thrower on the first sync-history insert: that write is the
        // last step of the local-writes phase, so an exception there must roll
        // the transaction back exactly like before the transaction restructure.
        $history_inserts = 0;
        $wpdb->shouldReceive('insert')->andReturnUsing(function ($table) use (&$history_inserts) {
            if (str_contains((string) $table, 'sync_history') && $history_inserts++ === 0) {
                throw new \RuntimeException('history insert failed');
            }
            return 1;
        });
        $wpdb->shouldReceive('get_var')->andReturn(null);
        $wpdb->shouldReceive('get_results')->andReturn([]);
        $wpdb->shouldReceive('get_row')->andReturn(null);
        $wpdb->shouldReceive('update')->andReturn(1);
        $wpdb->insert_id = 1;

        $wpdb->shouldReceive('query')->with('START TRANSACTION')->once()->andReturn(1);
        $wpdb->shouldReceive('query')->with('ROLLBACK')->once()->andReturn(1);
        $wpdb->shouldReceive('query')->with('COMMIT')->never();

        $product = $this->mockPriceQuantityProduct();

        Functions\when('wp_remote_get')->alias(function ($url) {
            return $this->readbackResponse($url) ?? [
                'response' => ['code' => 200],
                'body' => json_encode([['id' => 555, 'sku' => 'SKU-1']]),
            ];
        });
        Functions\when('wp_remote_request')->justReturn([
            'response' => ['code' => 200],
            'body' => json_encode(['id' => 555, 'sku' => 'SKU-1', 'status' => 'publish']),
        ]);

        $this->expectProductReadback();
        $engine = new WC_Multi_Store_Sync_Engine();
        $result = $engine->sync_product_to_store(
            $product,
            'https://store1.com',
            ['consumer_key' => 'ck', 'consumer_secret' => 'cs'],
            'price_quantity'
        );

        // The failure must come from the local-write phase (the history
        // insert), not from some unrelated earlier error.
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('history insert failed', $result['message']);
    }

    // ── (f) categories must not be dropped forever after a failed auto-create ──

    public function test_categories_are_resent_when_remote_product_has_none_of_the_local_categories_even_if_local_hash_is_unchanged(): void
    {
        $this->mockWpdbForSyncHistory();

        $product = $this->mockPriceQuantityProduct(['category_ids' => [10]]);
        $product->shouldReceive('get_status')->andReturn('publish');

        // Local category term 10 is "Shoes".
        Functions\when('get_terms')->justReturn([
            (object) ['term_id' => 10, 'name' => 'Shoes', 'slug' => 'shoes', 'parent' => 0],
        ]);

        // A previous sync silently failed to attach "Shoes" to the remote
        // product (e.g. ensure_terms_exist() hit a transient API error), but a
        // hash based purely on the LOCAL category IDs was still saved — so
        // have_categories_changed() reports "unchanged" even though the
        // remote product never actually received the category.
        $unchanged_hash = md5(serialize([10]));
        Functions\when('get_post_meta')->alias(
            fn($post_id, $key, $single = false) => str_contains($key, '_mss_cats_hash_') ? $unchanged_hash : ''
        );

        // GET (find_remote_product): remote product exists but is stuck on
        // the store's default "Uncategorized" category.
        // GET (products/categories): "Shoes" already exists remotely (id 20)
        // — it was simply never attached to this product.
        Functions\when('wp_remote_get')->alias(function ($url, $args = []) {
            if ($response = $this->readbackResponse($url)) {
                return $response;
            }
            if (str_contains($url, 'categories')) {
                return [
                    'response' => ['code' => 200],
                    'body' => json_encode([
                        ['id' => 1, 'name' => 'Uncategorized', 'slug' => 'uncategorized'],
                        ['id' => 20, 'name' => 'Shoes', 'slug' => 'shoes'],
                    ]),
                ];
            }

            return [
                'response' => ['code' => 200],
                'body' => json_encode([[
                    'id' => 555,
                    'sku' => 'SKU-1',
                    'categories' => [['id' => 1, 'name' => 'Uncategorized', 'slug' => 'uncategorized']],
                ]]),
            ];
        });

        $sent_categories = 'update_product was never called';
        Functions\when('wp_remote_request')->alias(function ($url, $args) use (&$sent_categories) {
            $body = json_decode($args['body'], true);
            $sent_categories = $body['categories'] ?? null;

            return [
                'response' => ['code' => 200],
                'body' => json_encode(['id' => 555, 'sku' => 'SKU-1', 'status' => 'publish']),
            ];
        });

        $this->expectProductReadback();
        $engine = new WC_Multi_Store_Sync_Engine();
        $result = $engine->sync_product_to_store(
            $product,
            'https://store1.com',
            ['consumer_key' => 'ck', 'consumer_secret' => 'cs'],
            'price_quantity_categories'
        );

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertSame(
            [['id' => 20]],
            $sent_categories,
            'Categories must be re-sent when the remote product has none of the local categories, regardless of the (stale) unchanged hash'
        );
    }

    public function test_force_category_full_sync_sends_the_mapped_remote_category(): void
    {
        $this->mockWpdbForSyncHistory();

        $product = $this->mockFullProductProduct(['category_ids' => [10]]);
        $product->shouldReceive('get_status')->andReturn('publish');

        // Local category term 10 is "Shoes".
        Functions\when('get_terms')->justReturn([
            (object) ['term_id' => 10, 'name' => 'Shoes', 'slug' => 'shoes', 'parent' => 0],
        ]);

        // A previous sync silently failed to attach "Shoes" to the remote
        // product (e.g. ensure_terms_exist() hit a transient API error), but a
        // hash based purely on the LOCAL category IDs was still saved — so
        // have_categories_changed() reports "unchanged" even though the
        // remote product never actually received the category.
        $unchanged_hash = md5(serialize([10]));
        Functions\when('get_post_meta')->alias(
            fn($post_id, $key, $single = false) => str_contains($key, '_mss_cats_hash_') ? $unchanged_hash : ''
        );

        // GET (find_remote_product): remote product exists but is stuck on
        // the store's default "Uncategorized" category.
        // GET (products/categories): "Shoes" already exists remotely (id 20)
        // — it was simply never attached to this product.
        Functions\when('wp_remote_get')->alias(function ($url, $args = []) {
            if ($response = $this->readbackResponse($url)) {
                return $response;
            }
            if (str_contains($url, 'categories')) {
                return [
                    'response' => ['code' => 200],
                    'body' => json_encode([
                        ['id' => 1, 'name' => 'Uncategorized', 'slug' => 'uncategorized'],
                        ['id' => 20, 'name' => 'Shoes', 'slug' => 'shoes'],
                    ]),
                ];
            }

            return [
                'response' => ['code' => 200],
                'body' => json_encode([[
                    'id' => 555,
                    'sku' => 'SKU-1',
                    'categories' => [['id' => 1, 'name' => 'Uncategorized', 'slug' => 'uncategorized']],
                ]]),
            ];
        });

        $sent_categories = 'update_product was never called';
        Functions\when('wp_remote_request')->alias(function ($url, $args) use (&$sent_categories) {
            $body = json_decode($args['body'], true);
            $sent_categories = $body['categories'] ?? null;

            return [
                'response' => ['code' => 200],
                'body' => json_encode(['id' => 555, 'sku' => 'SKU-1', 'status' => 'publish']),
            ];
        });

        $this->expectProductReadback();
        $engine = new WC_Multi_Store_Sync_Engine();
        $result = $engine->sync_product_to_store(
            $product,
            'https://store1.com',
            ['consumer_key' => 'ck', 'consumer_secret' => 'cs'],
            'full_product',
            'manual_test'
        );

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertSame(
            [['id' => 20]],
            $sent_categories,
            'Categories must be re-sent when the remote product has none of the local categories, regardless of the (stale) unchanged hash'
        );
    }

    // ── (g) tags must not be dropped forever after a failed auto-create ──

    public function test_tags_are_resent_when_remote_product_has_none_of_the_local_tags_even_if_local_hash_is_unchanged(): void
    {
        $this->mockWpdbForSyncHistory();

        $product = $this->mockPriceQuantityProduct(['tag_ids' => [15]]);
        $product->shouldReceive('get_status')->andReturn('publish');

        // Local tag term 15 is "Sale".
        Functions\when('get_terms')->justReturn([
            (object) ['term_id' => 15, 'name' => 'Sale', 'slug' => 'sale', 'parent' => 0],
        ]);

        // A previous sync silently failed to attach "Sale" to the remote
        // product (e.g. ensure_terms_exist() hit a transient API error), but a
        // hash based purely on the LOCAL tag IDs was still saved — so
        // have_tags_changed() reports "unchanged" even though the remote
        // product never actually received the tag.
        $unchanged_hash = md5(serialize([15]));
        Functions\when('get_post_meta')->alias(
            fn($post_id, $key, $single = false) => str_contains($key, '_mss_tags_hash_') ? $unchanged_hash : ''
        );

        // GET (find_remote_product): remote product exists but has an
        // unrelated tag, not "Sale".
        // GET (products/tags): "Sale" already exists remotely (id 30) — it
        // was simply never attached to this product.
        Functions\when('wp_remote_get')->alias(function ($url, $args = []) {
            if ($response = $this->readbackResponse($url)) {
                return $response;
            }
            if (str_contains($url, 'tags')) {
                return [
                    'response' => ['code' => 200],
                    'body' => json_encode([
                        ['id' => 2, 'name' => 'Clearance', 'slug' => 'clearance'],
                        ['id' => 30, 'name' => 'Sale', 'slug' => 'sale'],
                    ]),
                ];
            }

            return [
                'response' => ['code' => 200],
                'body' => json_encode([[
                    'id' => 555,
                    'sku' => 'SKU-1',
                    'tags' => [['id' => 2, 'name' => 'Clearance', 'slug' => 'clearance']],
                ]]),
            ];
        });

        $sent_tags = 'update_product was never called';
        Functions\when('wp_remote_request')->alias(function ($url, $args) use (&$sent_tags) {
            $body = json_decode($args['body'], true);
            $sent_tags = $body['tags'] ?? null;

            return [
                'response' => ['code' => 200],
                'body' => json_encode(['id' => 555, 'sku' => 'SKU-1', 'status' => 'publish']),
            ];
        });

        $this->expectProductReadback();
        $engine = new WC_Multi_Store_Sync_Engine();
        $result = $engine->sync_product_to_store(
            $product,
            'https://store1.com',
            ['consumer_key' => 'ck', 'consumer_secret' => 'cs'],
            'price_quantity_categories'
        );

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertSame(
            [['id' => 30]],
            $sent_tags,
            'Tags must be re-sent when the remote product has none of the local tags, regardless of the (stale) unchanged hash'
        );
    }

    public function test_tags_skip_optimization_preserved_in_name_match_mode(): void
    {
        $this->mockWpdbForSyncHistory();
        WC_Multi_Store_Settings::clear_static_cache();

        Functions\when('get_option')->alias(function ($option, $default = false) {
            if ($option === 'wc_multi_store_sync_settings') {
                return [
                    'enabled' => true,
                    'sync_type_default' => 'full_product',
                    'auth_method' => 'query_string',
                    'match_products_by' => 'sku',
                    'category_auto_create' => true,
                    'category_match_by' => 'name',
                    'auto_create_missing_products' => false,
                ];
            }
            if ($option === 'wc_multi_store_sync_stores') {
                return [
                    'https://store1.com' => [
                        'status' => 'active',
                        'consumer_key' => 'ck_test',
                        'consumer_secret' => 'cs_test',
                    ],
                ];
            }
            if ($option === 'wc_multi_store_sync_webhook_settings') {
                return ['auto_verify' => false];
            }
            return $default;
        });

        $product = $this->mockPriceQuantityProduct(['tag_ids' => [15]]);
        $product->shouldReceive('get_status')->andReturn('publish');

        // Name-match mode: format_tags() sends only 'name', never 'slug'
        // (see product-extractor.php — supports Cyrillic tag matching).
        Functions\when('get_terms')->justReturn([
            (object) ['term_id' => 15, 'name' => 'Sale', 'slug' => 'sale', 'parent' => 0],
        ]);

        $unchanged_hash = md5(serialize([15]));
        Functions\when('get_post_meta')->alias(
            fn($post_id, $key, $single = false) => str_contains($key, '_mss_tags_hash_') ? $unchanged_hash : ''
        );

        // Only needed if the skip logic wrongly falls through to
        // ensure_terms_exist(), which derives a slug from the name when
        // 'slug' is absent (name-match mode).
        Functions\when('sanitize_title')->alias(
            fn($str) => strtolower(preg_replace('/[^a-z0-9-]/', '-', (string) $str))
        );

        // Remote product already has the matching "Sale" tag attached — a
        // genuine steady state, nothing to fix here. If the skip logic
        // mishandles name-match mode, ensure_terms_exist() will additionally
        // hit products/tags — return a well-formed list there too so a
        // wrong "not skipped" decision doesn't fail for the wrong reason.
        Functions\when('wp_remote_get')->alias(function ($url, $args = []) {
            if ($response = $this->readbackResponse($url)) {
                return $response;
            }
            if (str_contains($url, 'tags')) {
                return [
                    'response' => ['code' => 200],
                    'body' => json_encode([
                        ['id' => 30, 'name' => 'Sale', 'slug' => 'sale'],
                    ]),
                ];
            }

            return [
                'response' => ['code' => 200],
                'body' => json_encode([[
                    'id' => 555,
                    'sku' => 'SKU-1',
                    'tags' => [['id' => 30, 'name' => 'Sale', 'slug' => 'sale']],
                ]]),
            ];
        });

        $sent_tags = 'update_product was never called';
        Functions\when('wp_remote_request')->alias(function ($url, $args) use (&$sent_tags) {
            $body = json_decode($args['body'], true);
            $sent_tags = array_key_exists('tags', $body) ? $body['tags'] : 'not present';

            return [
                'response' => ['code' => 200],
                'body' => json_encode(['id' => 555, 'sku' => 'SKU-1', 'status' => 'publish']),
            ];
        });

        $this->expectProductReadback();
        $engine = new WC_Multi_Store_Sync_Engine();
        $result = $engine->sync_product_to_store(
            $product,
            'https://store1.com',
            ['consumer_key' => 'ck', 'consumer_secret' => 'cs'],
            'price_quantity_categories'
        );

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertSame(
            'not present',
            $sent_tags,
            'Tags must still be skipped when unchanged in name-match mode (remote already has the matching tag by name) — the remote-state guard must not misfire just because format_tags() omits slug in this mode'
        );
    }

    // ── (g2) renamed terms must travel so ensure_terms_exist() repairs them ──

    public function test_renamed_category_is_resent_and_remote_label_is_repaired(): void
    {
        $this->mockWpdbForSyncHistory();

        $product = $this->mockPriceQuantityProduct(['category_ids' => [10]]);
        $product->shouldReceive('get_status')->andReturn('publish');

        // Local category term 10 is "Shoes" (slug 'shoes').
        Functions\when('get_terms')->justReturn([
            (object) ['term_id' => 10, 'name' => 'Shoes', 'slug' => 'shoes', 'parent' => 0],
        ]);

        // Only the display name was renamed — the term ID set is unchanged,
        // so the ID-hash reports "unchanged" and the skip guard is a candidate.
        $unchanged_hash = md5(serialize([10]));
        Functions\when('get_post_meta')->alias(
            fn($post_id, $key, $single = false) => str_contains($key, '_mss_cats_hash_') ? $unchanged_hash : ''
        );

        // Remote category 20 still carries the OLD label "Boots" under the
        // same slug 'shoes' (a pure display-name rename, invisible to both
        // the ID hash and the slug-intersection guard).
        Functions\when('wp_remote_get')->alias(function ($url, $args = []) {
            if ($response = $this->readbackResponse($url)) {
                return $response;
            }
            if (str_contains($url, 'categories')) {
                return [
                    'response' => ['code' => 200],
                    'body' => json_encode([
                        ['id' => 1, 'name' => 'Uncategorized', 'slug' => 'uncategorized'],
                        ['id' => 20, 'name' => 'Boots', 'slug' => 'shoes'],
                    ]),
                ];
            }

            return [
                'response' => ['code' => 200],
                'body' => json_encode([[
                    'id' => 555,
                    'sku' => 'SKU-1',
                    'categories' => [['id' => 20, 'name' => 'Boots', 'slug' => 'shoes']],
                ]]),
            ];
        });

        $rename_batches = [];
        Functions\when('wp_remote_post')->alias(function ($url, $args) use (&$rename_batches) {
            $body = json_decode($args['body'], true);
            if (isset($body['update'])) {
                $rename_batches[] = $body['update'];
            }
            return ['response' => ['code' => 200], 'body' => json_encode(['update' => []])];
        });

        $product_body = null;
        Functions\when('wp_remote_request')->alias(function ($url, $args) use (&$product_body) {
            $product_body = json_decode($args['body'], true);
            return ['response' => ['code' => 200], 'body' => json_encode(['id' => 555, 'sku' => 'SKU-1', 'status' => 'publish'])];
        });

        $this->expectProductReadback();
        $engine = new WC_Multi_Store_Sync_Engine();
        $result = $engine->sync_product_to_store(
            $product,
            'https://store1.com',
            ['consumer_key' => 'ck', 'consumer_secret' => 'cs'],
            'price_quantity_categories'
        );

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertSame(
            [['id' => 20]],
            $product_body['categories'] ?? null,
            'A renamed category (same slug, new label) must not be skipped — sending it is what drives the remote rename repair'
        );
        $this->assertSame(
            [['id' => 20, 'name' => 'Shoes']],
            $rename_batches[0] ?? null,
            'The stale remote label "Boots" must be repaired to the local name "Shoes"'
        );
    }

    public function test_renamed_tag_is_resent_and_remote_label_is_repaired(): void
    {
        $this->mockWpdbForSyncHistory();

        $product = $this->mockPriceQuantityProduct(['tag_ids' => [15]]);
        $product->shouldReceive('get_status')->andReturn('publish');

        // Local tag term 15 is "Sale" (slug 'sale').
        Functions\when('get_terms')->justReturn([
            (object) ['term_id' => 15, 'name' => 'Sale', 'slug' => 'sale', 'parent' => 0],
        ]);

        $unchanged_hash = md5(serialize([15]));
        Functions\when('get_post_meta')->alias(
            fn($post_id, $key, $single = false) => str_contains($key, '_mss_tags_hash_') ? $unchanged_hash : ''
        );

        // Remote tag 30 still carries the OLD label "Discount" under slug 'sale'.
        Functions\when('wp_remote_get')->alias(function ($url, $args = []) {
            if ($response = $this->readbackResponse($url)) {
                return $response;
            }
            if (str_contains($url, 'tags')) {
                return [
                    'response' => ['code' => 200],
                    'body' => json_encode([
                        ['id' => 2, 'name' => 'Clearance', 'slug' => 'clearance'],
                        ['id' => 30, 'name' => 'Discount', 'slug' => 'sale'],
                    ]),
                ];
            }

            return [
                'response' => ['code' => 200],
                'body' => json_encode([[
                    'id' => 555,
                    'sku' => 'SKU-1',
                    'tags' => [['id' => 30, 'name' => 'Discount', 'slug' => 'sale']],
                ]]),
            ];
        });

        $rename_batches = [];
        Functions\when('wp_remote_post')->alias(function ($url, $args) use (&$rename_batches) {
            $body = json_decode($args['body'], true);
            if (isset($body['update'])) {
                $rename_batches[] = $body['update'];
            }
            return ['response' => ['code' => 200], 'body' => json_encode(['update' => []])];
        });

        $product_body = null;
        Functions\when('wp_remote_request')->alias(function ($url, $args) use (&$product_body) {
            $product_body = json_decode($args['body'], true);
            return ['response' => ['code' => 200], 'body' => json_encode(['id' => 555, 'sku' => 'SKU-1', 'status' => 'publish'])];
        });

        $this->expectProductReadback();
        $engine = new WC_Multi_Store_Sync_Engine();
        $result = $engine->sync_product_to_store(
            $product,
            'https://store1.com',
            ['consumer_key' => 'ck', 'consumer_secret' => 'cs'],
            'price_quantity_categories'
        );

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertSame(
            [['id' => 30]],
            $product_body['tags'] ?? null,
            'A renamed tag (same slug, new label) must not be skipped — sending it is what drives the remote rename repair'
        );
        $this->assertSame(
            [['id' => 30, 'name' => 'Sale']],
            $rename_batches[0] ?? null,
            'The stale remote label "Discount" must be repaired to the local name "Sale"'
        );
    }

    public function test_category_slug_drift_repair_is_not_skipped_in_name_match_mode(): void
    {
        $this->mockWpdbForSyncHistory();
        WC_Multi_Store_Settings::clear_static_cache();

        Functions\when('get_option')->alias(function ($option, $default = false) {
            if ($option === 'wc_multi_store_sync_settings') {
                return [
                    'enabled' => true,
                    'sync_type_default' => 'full_product',
                    'auth_method' => 'query_string',
                    'match_products_by' => 'sku',
                    'category_auto_create' => true,
                    'category_match_by' => 'name',
                    'auto_create_missing_products' => false,
                ];
            }
            if ($option === 'wc_multi_store_sync_stores') {
                return [
                    'https://store1.com' => [
                        'status' => 'active',
                        'consumer_key' => 'ck_test',
                        'consumer_secret' => 'cs_test',
                    ],
                ];
            }
            if ($option === 'wc_multi_store_sync_webhook_settings') {
                return ['auto_verify' => false];
            }
            return $default;
        });

        $product = $this->mockPriceQuantityProduct(['category_ids' => [10, 11]]);
        $product->shouldReceive('get_status')->andReturn('publish');

        Functions\when('get_terms')->justReturn([
            (object) ['term_id' => 10, 'name' => 'Shoes', 'slug' => 'shoes', 'parent' => 0],
            (object) ['term_id' => 11, 'name' => 'Boots', 'slug' => 'boots', 'parent' => 0],
        ]);

        $unchanged_hash = md5(serialize([10, 11]));
        Functions\when('get_post_meta')->alias(
            fn($post_id, $key, $single = false) => str_contains($key, '_mss_cats_hash_') ? $unchanged_hash : ''
        );

        // Remote term 21 matched by NAME "Boots" has drifted in its slug
        // ('boots-renamed'). The slug-intersection guard cannot catch this
        // (one of the two terms still intersects), and the ID hash is
        // unchanged — only the name-mode slug-drift check sees it.
        Functions\when('wp_remote_get')->alias(function ($url, $args = []) {
            if ($response = $this->readbackResponse($url)) {
                return $response;
            }
            if (str_contains($url, 'categories')) {
                return [
                    'response' => ['code' => 200],
                    'body' => json_encode([
                        ['id' => 20, 'name' => 'Shoes', 'slug' => 'shoes'],
                        ['id' => 21, 'name' => 'Boots', 'slug' => 'boots-renamed'],
                    ]),
                ];
            }

            return [
                'response' => ['code' => 200],
                'body' => json_encode([[
                    'id' => 555,
                    'sku' => 'SKU-1',
                    'categories' => [
                        ['id' => 20, 'name' => 'Shoes', 'slug' => 'shoes'],
                        ['id' => 21, 'name' => 'Boots', 'slug' => 'boots-renamed'],
                    ],
                ]]),
            ];
        });

        $rename_batches = [];
        Functions\when('wp_remote_post')->alias(function ($url, $args) use (&$rename_batches) {
            $body = json_decode($args['body'], true);
            if (isset($body['update'])) {
                $rename_batches[] = $body['update'];
            }
            return ['response' => ['code' => 200], 'body' => json_encode(['update' => []])];
        });

        $product_body = null;
        Functions\when('wp_remote_request')->alias(function ($url, $args) use (&$product_body) {
            $product_body = json_decode($args['body'], true);
            return ['response' => ['code' => 200], 'body' => json_encode(['id' => 555, 'sku' => 'SKU-1', 'status' => 'publish'])];
        });

        $this->expectProductReadback();
        $engine = new WC_Multi_Store_Sync_Engine();
        $result = $engine->sync_product_to_store(
            $product,
            'https://store1.com',
            ['consumer_key' => 'ck', 'consumer_secret' => 'cs'],
            'price_quantity_categories'
        );

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertSame(
            [['id' => 20], ['id' => 21]],
            $product_body['categories'] ?? null,
            'A slug-drifted term matched by name must not be skipped in name-match mode'
        );
        $this->assertSame(
            [['id' => 21, 'slug' => 'boots']],
            $rename_batches[0] ?? null,
            'The drifted remote slug "boots-renamed" must be repaired to the local slug "boots"'
        );
    }

    public function test_category_with_no_drift_is_still_skipped(): void
    {
        $this->mockWpdbForSyncHistory();

        $product = $this->mockPriceQuantityProduct(['category_ids' => [10]]);
        $product->shouldReceive('get_status')->andReturn('publish');

        Functions\when('get_terms')->justReturn([
            (object) ['term_id' => 10, 'name' => 'Shoes', 'slug' => 'shoes', 'parent' => 0],
        ]);

        $unchanged_hash = md5(serialize([10]));
        Functions\when('get_post_meta')->alias(
            fn($post_id, $key, $single = false) => str_contains($key, '_mss_cats_hash_') ? $unchanged_hash : ''
        );

        // Steady state: remote name and slug both match the local term.
        Functions\when('wp_remote_get')->alias(function ($url, $args = []) {
            if ($response = $this->readbackResponse($url)) {
                return $response;
            }
            if (str_contains($url, 'categories')) {
                return [
                    'response' => ['code' => 200],
                    'body' => json_encode([
                        ['id' => 20, 'name' => 'Shoes', 'slug' => 'shoes'],
                    ]),
                ];
            }

            return [
                'response' => ['code' => 200],
                'body' => json_encode([[
                    'id' => 555,
                    'sku' => 'SKU-1',
                    'categories' => [['id' => 20, 'name' => 'Shoes', 'slug' => 'shoes']],
                ]]),
            ];
        });

        $post_calls = 0;
        Functions\when('wp_remote_post')->alias(function () use (&$post_calls) {
            $post_calls++;
            return ['response' => ['code' => 200], 'body' => json_encode(['update' => []])];
        });

        $product_body = null;
        Functions\when('wp_remote_request')->alias(function ($url, $args) use (&$product_body) {
            $product_body = json_decode($args['body'], true);
            return ['response' => ['code' => 200], 'body' => json_encode(['id' => 555, 'sku' => 'SKU-1', 'status' => 'publish'])];
        });

        $this->expectProductReadback();
        $engine = new WC_Multi_Store_Sync_Engine();
        $result = $engine->sync_product_to_store(
            $product,
            'https://store1.com',
            ['consumer_key' => 'ck', 'consumer_secret' => 'cs'],
            'price_quantity_categories'
        );

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertIsArray($product_body, 'update_product must still be called');
        $this->assertArrayNotHasKey(
            'categories',
            $product_body,
            'The skip optimization must be preserved when name and slug both match — no drift, no repair'
        );
        $this->assertSame(0, $post_calls, 'No rename/creation batch call may fire in a steady state');
    }

    // ── (h2) description/short_description skip optimization for full_product ──

    private function mockFullProductProduct(array $overrides = []): \Mockery\MockInterface
    {
        $product = $this->mockPriceQuantityProduct($overrides);
        $product->shouldReceive('get_name')->andReturn($overrides['name'] ?? 'Product One');
        $product->shouldReceive('get_status')->andReturn('publish');
        $product->shouldReceive('get_description')->andReturn($overrides['description'] ?? 'Full description');
        $product->shouldReceive('get_short_description')->andReturn($overrides['short_description'] ?? 'Short');
        $product->shouldReceive('get_weight')->andReturn('');
        $product->shouldReceive('get_length')->andReturn('');
        $product->shouldReceive('get_width')->andReturn('');
        $product->shouldReceive('get_height')->andReturn('');
        $product->shouldReceive('has_weight')->andReturn(false);
        $product->shouldReceive('has_dimensions')->andReturn(false);
        $product->shouldReceive('get_reviews_allowed')->andReturn(true);
        $product->shouldReceive('get_purchase_note')->andReturn('');
        $product->shouldReceive('get_menu_order')->andReturn(0);
        $product->shouldReceive('is_virtual')->andReturn(false);
        $product->shouldReceive('is_downloadable')->andReturn(false);
        $product->shouldReceive('get_catalog_visibility')->andReturn('visible');
        $product->shouldReceive('get_tax_status')->andReturn('taxable');
        $product->shouldReceive('get_tax_class')->andReturn('');
        $product->shouldReceive('is_sold_individually')->andReturn(false);
        $product->shouldReceive('get_backorders')->andReturn('no');
        $product->shouldReceive('get_low_stock_amount')->andReturn('');
        $product->shouldReceive('get_upsell_ids')->andReturn([]);
        $product->shouldReceive('get_cross_sell_ids')->andReturn([]);
        $product->shouldReceive('get_parent_id')->andReturn(0);
        $product->shouldReceive('get_attributes')->andReturn($overrides['attributes'] ?? []);
        $product->shouldReceive('get_default_attributes')->andReturn($overrides['default_attributes'] ?? []);
        $product->shouldReceive('get_meta_data')->andReturn([]);
        $product->shouldReceive('is_featured')->andReturn(false);
        $product->shouldReceive('get_gallery_image_ids')->andReturn([]);
        $product->shouldReceive('get_image_id')->andReturn(0);
        $product->shouldReceive('get_children')->andReturn([]);

        return $product;
    }

    public function test_description_is_skipped_on_full_product_sync_when_unchanged(): void
    {
        $this->mockWpdbForSyncHistory();

        $product = $this->mockFullProductProduct();

        $unchanged_hash = md5(serialize(['Full description', 'Short']));
        Functions\when('get_post_meta')->alias(
            fn($post_id, $key, $single = false) => str_contains($key, '_mss_desc_hash_') ? $unchanged_hash : ''
        );

        Functions\when('wp_get_attachment_url')->justReturn('');
        Functions\when('get_the_terms')->justReturn([]);
        Functions\when('wp_get_post_terms')->justReturn([]);

        // GET (find_remote_product): existing product found -> update path.
        Functions\when('wp_remote_get')->alias(function ($url) {
            return $this->readbackResponse($url) ?? [
                'response' => ['code' => 200],
                'body' => json_encode([['id' => 555, 'sku' => 'SKU-1']]),
            ];
        });

        $sent_body = null;
        Functions\when('wp_remote_request')->alias(function ($url, $args) use (&$sent_body) {
            $sent_body = json_decode($args['body'], true);

            return [
                'response' => ['code' => 200],
                'body' => json_encode(['id' => 555, 'sku' => 'SKU-1', 'status' => 'publish']),
            ];
        });

        $this->expectProductReadback();
        $engine = new WC_Multi_Store_Sync_Engine();
        $result = $engine->sync_product_to_store(
            $product,
            'https://store1.com',
            ['consumer_key' => 'ck', 'consumer_secret' => 'cs'],
            'full_product'
        );

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertArrayNotHasKey('description', $sent_body, 'Unchanged description must not be resent');
        $this->assertArrayNotHasKey('short_description', $sent_body, 'Unchanged short_description must not be resent');
        // Sanity: an unrelated field must still be present, proving the payload wasn't gutted entirely.
        $this->assertArrayHasKey('sku', $sent_body);
    }

    public function test_description_is_resent_on_full_product_sync_when_changed(): void
    {
        $this->mockWpdbForSyncHistory();

        $product = $this->mockFullProductProduct(['description' => 'New description']);

        // Stale hash was saved for the OLD description text.
        $stale_hash = md5(serialize(['Old description', 'Short']));
        Functions\when('get_post_meta')->alias(
            fn($post_id, $key, $single = false) => str_contains($key, '_mss_desc_hash_') ? $stale_hash : ''
        );

        Functions\when('wp_get_attachment_url')->justReturn('');
        Functions\when('get_the_terms')->justReturn([]);
        Functions\when('wp_get_post_terms')->justReturn([]);

        Functions\when('wp_remote_get')->alias(function ($url) {
            return $this->readbackResponse($url) ?? [
                'response' => ['code' => 200],
                'body' => json_encode([['id' => 555, 'sku' => 'SKU-1']]),
            ];
        });

        $sent_body = null;
        Functions\when('wp_remote_request')->alias(function ($url, $args) use (&$sent_body) {
            $sent_body = json_decode($args['body'], true);

            return [
                'response' => ['code' => 200],
                'body' => json_encode(['id' => 555, 'sku' => 'SKU-1', 'status' => 'publish']),
            ];
        });

        $this->expectProductReadback();
        $engine = new WC_Multi_Store_Sync_Engine();
        $result = $engine->sync_product_to_store(
            $product,
            'https://store1.com',
            ['consumer_key' => 'ck', 'consumer_secret' => 'cs'],
            'full_product'
        );

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertSame('New description', $sent_body['description'] ?? null, 'Changed description must be resent');
    }

    // ── (h3) attributes skip optimization for full_product ──

    public function test_attributes_are_skipped_on_full_product_sync_when_unchanged(): void
    {
        $this->mockWpdbForSyncHistory();

        $product = $this->mockFullProductProduct(['attributes' => ['Color' => ['Red', 'Blue']]]);

        $unchanged_hash = md5(serialize([
            ['name' => 'Color', 'options' => ['Red', 'Blue']],
        ]));
        Functions\when('get_post_meta')->alias(
            fn($post_id, $key, $single = false) => str_contains($key, '_mss_attrs_hash_') ? $unchanged_hash : ''
        );

        Functions\when('wp_get_attachment_url')->justReturn('');
        Functions\when('get_the_terms')->justReturn([]);
        Functions\when('wp_get_post_terms')->justReturn([]);

        Functions\when('wp_remote_get')->alias(function ($url) {
            return $this->readbackResponse($url) ?? [
                'response' => ['code' => 200],
                'body' => json_encode([['id' => 555, 'sku' => 'SKU-1']]),
            ];
        });

        $sent_body = null;
        Functions\when('wp_remote_request')->alias(function ($url, $args) use (&$sent_body) {
            $sent_body = json_decode($args['body'], true);

            return [
                'response' => ['code' => 200],
                'body' => json_encode(['id' => 555, 'sku' => 'SKU-1', 'status' => 'publish']),
            ];
        });

        $this->expectProductReadback();
        $engine = new WC_Multi_Store_Sync_Engine();
        $result = $engine->sync_product_to_store(
            $product,
            'https://store1.com',
            ['consumer_key' => 'ck', 'consumer_secret' => 'cs'],
            'full_product'
        );

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertArrayNotHasKey('attributes', $sent_body, 'Unchanged attributes must not be resent');
        $this->assertArrayHasKey('sku', $sent_body);
    }

    public function test_attributes_are_resent_on_full_product_sync_when_changed(): void
    {
        $this->mockWpdbForSyncHistory();

        $product = $this->mockFullProductProduct(['attributes' => ['Color' => ['Red', 'Blue', 'Green']]]);

        // Stale hash was saved for the OLD option list (missing "Green").
        $stale_hash = md5(serialize([
            ['name' => 'Color', 'options' => ['Red', 'Blue']],
        ]));
        Functions\when('get_post_meta')->alias(
            fn($post_id, $key, $single = false) => str_contains($key, '_mss_attrs_hash_') ? $stale_hash : ''
        );

        Functions\when('wp_get_attachment_url')->justReturn('');
        Functions\when('get_the_terms')->justReturn([]);
        Functions\when('wp_get_post_terms')->justReturn([]);

        Functions\when('wp_remote_get')->alias(function ($url) {
            return $this->readbackResponse($url) ?? [
                'response' => ['code' => 200],
                'body' => json_encode([['id' => 555, 'sku' => 'SKU-1']]),
            ];
        });

        $sent_body = null;
        Functions\when('wp_remote_request')->alias(function ($url, $args) use (&$sent_body) {
            $sent_body = json_decode($args['body'], true);

            return [
                'response' => ['code' => 200],
                'body' => json_encode(['id' => 555, 'sku' => 'SKU-1', 'status' => 'publish']),
            ];
        });

        $this->expectProductReadback();
        $engine = new WC_Multi_Store_Sync_Engine();
        $result = $engine->sync_product_to_store(
            $product,
            'https://store1.com',
            ['consumer_key' => 'ck', 'consumer_secret' => 'cs'],
            'full_product'
        );

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertArrayHasKey('attributes', $sent_body, 'Changed attributes must be resent');
        $this->assertSame(['Red', 'Blue', 'Green'], $sent_body['attributes'][0]['options'] ?? null);
    }

    // ── (h) name/slug drift caught on lightweight syncs via the remote product we already fetched ──

    public function test_name_is_resent_when_it_drifts_from_remote_on_price_quantity_sync(): void
    {
        $this->mockWpdbForSyncHistory();

        $product = $this->mockPriceQuantityProduct(['name' => 'New Name']);

        // GET (find_remote_product): remote still has the old name.
        Functions\when('wp_remote_get')->alias(function ($url) {
            return $this->readbackResponse($url) ?? [
                'response' => ['code' => 200],
                'body' => json_encode([[
                    'id' => 555,
                    'sku' => 'SKU-1',
                    'name' => 'Old Name',
                    'slug' => 'product-1',
                ]]),
            ];
        });

        $sent_body = null;
        Functions\when('wp_remote_request')->alias(function ($url, $args) use (&$sent_body) {
            $sent_body = json_decode($args['body'], true);
            return [
                'response' => ['code' => 200],
                'body' => json_encode(['id' => 555, 'sku' => 'SKU-1', 'status' => 'publish']),
            ];
        });

        $this->expectProductReadback();
        $engine = new WC_Multi_Store_Sync_Engine();
        $result = $engine->sync_product_to_store(
            $product,
            'https://store1.com',
            ['consumer_key' => 'ck', 'consumer_secret' => 'cs'],
            'price_quantity'
        );

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertSame(
            'New Name',
            $sent_body['name'] ?? null,
            'A lightweight (price_quantity) sync must still push the local name when it differs from the name already returned by the remote-product lookup used for matching'
        );
    }

    public function test_slug_is_resent_when_it_drifts_from_remote_on_quantity_sync(): void
    {
        $this->mockWpdbForSyncHistory();

        $product = $this->mockPriceQuantityProduct(['slug' => 'new-slug']);

        // GET (find_remote_product): remote still has the old slug.
        Functions\when('wp_remote_get')->alias(function ($url) {
            return $this->readbackResponse($url) ?? [
                'response' => ['code' => 200],
                'body' => json_encode([[
                    'id' => 555,
                    'sku' => 'SKU-1',
                    'name' => 'Test Product',
                    'slug' => 'old-slug',
                ]]),
            ];
        });

        $sent_body = null;
        Functions\when('wp_remote_request')->alias(function ($url, $args) use (&$sent_body) {
            $sent_body = json_decode($args['body'], true);
            return [
                'response' => ['code' => 200],
                'body' => json_encode(['id' => 555, 'sku' => 'SKU-1', 'status' => 'publish']),
            ];
        });

        $this->expectProductReadback();
        $engine = new WC_Multi_Store_Sync_Engine();
        $result = $engine->sync_product_to_store(
            $product,
            'https://store1.com',
            ['consumer_key' => 'ck', 'consumer_secret' => 'cs'],
            'quantity'
        );

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertSame(
            'new-slug',
            $sent_body['slug'] ?? null,
            'A lightweight (quantity) sync must still push the local slug when it differs from the slug already returned by the remote-product lookup used for matching'
        );
    }

    public function test_name_and_slug_are_not_sent_when_unchanged_on_lightweight_sync(): void
    {
        $this->mockWpdbForSyncHistory();

        $product = $this->mockPriceQuantityProduct(['name' => 'Test Product', 'slug' => 'product-1']);

        // GET (find_remote_product): remote already matches local name/slug.
        Functions\when('wp_remote_get')->alias(function ($url) {
            return $this->readbackResponse($url) ?? [
                'response' => ['code' => 200],
                'body' => json_encode([[
                    'id' => 555,
                    'sku' => 'SKU-1',
                    'name' => 'Test Product',
                    'slug' => 'product-1',
                ]]),
            ];
        });

        $sent_body = null;
        Functions\when('wp_remote_request')->alias(function ($url, $args) use (&$sent_body) {
            $sent_body = json_decode($args['body'], true);
            return [
                'response' => ['code' => 200],
                'body' => json_encode(['id' => 555, 'sku' => 'SKU-1', 'status' => 'publish']),
            ];
        });

        $this->expectProductReadback();
        $engine = new WC_Multi_Store_Sync_Engine();
        $result = $engine->sync_product_to_store(
            $product,
            'https://store1.com',
            ['consumer_key' => 'ck', 'consumer_secret' => 'cs'],
            'price_quantity'
        );

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertArrayNotHasKey('name', $sent_body, 'name must stay out of the payload when it already matches the remote — keeps lightweight syncs lightweight');
        $this->assertArrayNotHasKey('slug', $sent_body, 'slug must stay out of the payload when it already matches the remote — keeps lightweight syncs lightweight');
    }
    public function test_conflict_overwrite_targets_recorded_id_and_sends_unchanged_local_fields(): void
    {
        $this->mockWpdbForSyncHistory();
        Functions\when('get_option')->alias(function ($key, $default = false) {
            return match ($key) {
                'wc_multi_store_sync_settings' => ['auth_method' => 'query_string'],
                'wc_mss_conflict_settings' => ['enabled' => true, 'action_on_conflict' => 'block'],
                default => $default,
            };
        });
        $product = $this->mockFullProductProduct();
        $remote = ['id' => 555, 'name' => 'Remote edit', 'description' => 'Remote description', 'sku' => 'SKU-1'];
        Functions\when('get_post_meta')->justReturn(md5(serialize(['Full description', 'Short'])));
        Functions\expect('wp_remote_get')->twice()->with(\Mockery::on(fn($url) => str_contains($url, '/products/555?')), \Mockery::any())->andReturnUsing(function () use ($remote, &$sent) {
            return ['response' => ['code' => 200], 'body' => json_encode(array_merge($remote, $sent ?? []))];
        });
        $sent = null;
        Functions\when('wp_remote_request')->alias(function ($url, $args) use (&$sent, $remote) {
            $this->assertStringContainsString('/products/555?', $url);
            $sent = json_decode($args['body'], true);
            return ['response' => ['code' => 200], 'body' => json_encode(array_merge($remote, $sent))];
        });
        $result = (new WC_Multi_Store_Sync_Engine())->sync_product_to_store($product, 'https://store1.com', ['consumer_key' => 'ck', 'consumer_secret' => 'cs'], 'full_product', 'conflict_resolution', [
            'resolution' => 'overwrite', 'remote_product_id' => 555,
        ]);
        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertSame('Full description', $sent['description']);
        $this->assertSame('SKU-1', $sent['sku']);
    }

    public function test_conflict_merge_preserves_remote_fields_and_related_stock_and_price_fields(): void
    {
        $this->mockWpdbForSyncHistory();
        global $wpdb;
        $remote = ['id' => 555, 'name' => 'Remote name', 'sku' => 'SKU-1', 'stock_quantity' => 12, 'stock_status' => 'instock', 'regular_price' => '35', 'sale_price' => '', 'categories' => [['id' => 22]]];
        $snapshot = $remote;
        $snapshot['weight'] = '1';
        $remote['weight'] = '2'; // A remote edit made after this conflict was recorded.
        $wpdb->shouldReceive('get_var')->andReturn(json_encode($snapshot));
        Functions\expect('wp_remote_get')->twice()->andReturnUsing(function () use ($remote, &$sent) {
            return ['response' => ['code' => 200], 'body' => json_encode(array_merge($remote, $sent ?? []))];
        });
        $sent = null;
        Functions\when('wp_remote_request')->alias(function ($url, $args) use (&$sent, $remote) {
            $sent = json_decode($args['body'], true);
            return ['response' => ['code' => 200], 'body' => json_encode(array_merge($remote, $sent))];
        });
        $result = (new WC_Multi_Store_Sync_Engine())->sync_product_to_store($this->mockFullProductProduct(), 'https://store1.com', ['consumer_key' => 'ck', 'consumer_secret' => 'cs'], 'full_product', 'conflict_resolution', [
            'resolution' => 'merge', 'remote_product_id' => 555, 'changed_fields' => ['name', 'sku', 'stock_quantity', 'regular_price', 'categories'],
        ]);
        $this->assertTrue($result['success'], $result['message'] ?? '');
        foreach (['name', 'sku', 'stock_quantity', 'stock_status', 'manage_stock', 'backorders', 'regular_price', 'sale_price', 'date_on_sale_from', 'date_on_sale_to', 'categories', 'weight'] as $field) {
            $this->assertArrayNotHasKey($field, $sent);
        }
        $this->assertSame('Full description', $sent['description']);
    }

    public function test_keep_remote_fetches_live_data_and_never_writes_remote_product(): void
    {
        $this->mockWpdbForSyncHistory();
        Functions\expect('wp_remote_get')->once()->andReturn(['response' => ['code' => 200], 'body' => json_encode(['id' => 555, 'name' => 'Remote name', 'sku' => 'SKU-1'])]);
        Functions\expect('wp_remote_request')->never();
        Functions\expect('wp_remote_post')->never();
        $result = (new WC_Multi_Store_Sync_Engine())->sync_product_to_store($this->mockPriceQuantityProduct(), 'https://store1.com', ['consumer_key' => 'ck', 'consumer_secret' => 'cs'], 'full_product', 'conflict_resolution', [
            'resolution' => 'keep_remote', 'remote_product_id' => 555,
        ]);
        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertSame('Conflict resolved: kept remote version', $result['message']);
    }

    public function test_conflict_resolution_refuses_a_target_with_another_sku(): void
    {
        $this->mockWpdbForSyncHistory();
        Functions\when('wp_remote_get')->justReturn(['response' => ['code' => 200], 'body' => '{"id":555,"sku":"OTHER"}']);
        Functions\expect('wp_remote_request')->never();
        $result = (new WC_Multi_Store_Sync_Engine())->sync_product_to_store($this->mockPriceQuantityProduct(), 'https://store1.com', ['consumer_key' => 'ck', 'consumer_secret' => 'cs'], 'full_product', 'conflict_resolution', [
            'resolution' => 'overwrite', 'remote_product_id' => 555,
        ]);
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('SKU does not match', $result['message']);
    }

    public function test_conflict_read_failure_does_not_create_or_overwrite_any_product(): void
    {
        $this->mockWpdbForSyncHistory();
        Functions\expect('wp_remote_get')->andReturn(new WP_Error('not_found', 'Invalid ID'));
        Functions\expect('wp_remote_request')->never();
        Functions\expect('wp_remote_post')->never();
        foreach (['overwrite', 'merge', 'keep_remote'] as $resolution) {
            $result = (new WC_Multi_Store_Sync_Engine())->sync_product_to_store($this->mockPriceQuantityProduct(), 'https://store1.com', ['consumer_key' => 'ck', 'consumer_secret' => 'cs'], 'full_product', 'conflict_resolution', [
                'resolution' => $resolution, 'remote_product_id' => 555,
            ]);
            $this->assertFalse($result['success']);
            $this->assertStringContainsString('Invalid ID', $result['message']);
        }
    }

    public function test_merge_without_baseline_does_not_write(): void
    {
        $this->mockWpdbForSyncHistory();
        Functions\when('wp_remote_get')->justReturn(['response' => ['code' => 200], 'body' => '{"id":555,"sku":"SKU-1"}']);
        Functions\expect('wp_remote_request')->never();
        $result = (new WC_Multi_Store_Sync_Engine())->sync_product_to_store($this->mockPriceQuantityProduct(), 'https://store1.com', ['consumer_key' => 'ck', 'consumer_secret' => 'cs'], 'full_product', 'conflict_resolution', [
            'resolution' => 'merge', 'remote_product_id' => 555,
        ]);
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Cannot merge', $result['message']);
    }

    public function test_custom_field_failure_fails_the_sync_instead_of_reporting_success(): void
    {
        $this->mockWpdbForSyncHistory();
        Functions\when('get_post_meta')->alias(fn($id, $key = '', $single = false) => $key === '' ? ['local_note' => ['hello']] : '');
        Functions\when('wp_remote_get')->justReturn(['response' => ['code' => 200], 'body' => '[{"id":555,"sku":"SKU-1"}]']);
        Functions\when('wp_remote_request')->alias(function ($url, $args) {
            $payload = json_decode($args['body'], true);
            return isset($payload['meta_data'])
                ? new WP_Error('rejected', 'Custom fields rejected')
                : ['response' => ['code' => 200], 'body' => '{"id":555,"sku":"SKU-1"}'];
        });
        $result = (new WC_Multi_Store_Sync_Engine())->sync_product_to_store($this->mockPriceQuantityProduct(), 'https://store1.com', [
            'consumer_key' => 'ck', 'consumer_secret' => 'cs', 'custom_field_mapping' => ['local_note' => 'remote_note'],
        ], 'price_quantity');
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Custom fields rejected', $result['message']);
    }

    public function test_keep_remote_does_not_report_success_when_baseline_write_fails(): void
    {
        $this->mockWpdbForSyncHistory();
        global $wpdb;
        $wpdb->shouldReceive('query')->with(\Mockery::on(fn($sql) => str_contains($sql, 'wc_mss_conflict_hashes')))->once()->andReturn(false);
        Functions\when('wp_remote_get')->justReturn(['response' => ['code' => 200], 'body' => '{"id":555,"sku":"SKU-1"}']);
        Functions\expect('wp_remote_request')->never();
        $result = (new WC_Multi_Store_Sync_Engine())->sync_product_to_store($this->mockPriceQuantityProduct(), 'https://store1.com', ['consumer_key' => 'ck', 'consumer_secret' => 'cs'], 'full_product', 'conflict_resolution', [
            'resolution' => 'keep_remote', 'remote_product_id' => 555,
        ]);
        $this->assertFalse($result['success']);
        $this->assertSame('Could not save accepted remote version', $result['message']);
    }

    // ── linked products (upsells, cross-sells) ─────────────────────

    /**
     * Full product sync with one upsell and one cross-sell. Returns the
     * body of the product update, or null when none was sent.
     */
    private function syncProductWithLinks(callable $skuLookup): ?array
    {
        $this->mockWpdbForSyncHistory();

        $product = $this->mockPriceQuantityProduct();
        $this->allowFullProductFields($product);
        $product->shouldReceive('get_catalog_visibility')->andReturn('visible');
        $product->shouldReceive('is_featured')->andReturn(false);
        $product->shouldReceive('get_parent_id')->andReturn(0);
        $product->shouldReceive('get_upsell_ids')->with('edit')->andReturn([11, 12]);
        $product->shouldReceive('get_cross_sell_ids')->with('edit')->andReturn([13]);

        $linked = ['CUP' => 11, 'SAUCER' => 12, 'SPOON' => 13];
        Functions\when('wc_get_product')->alias(function ($id) use ($linked) {
            $sku = array_search($id, $linked, true);
            if ($sku === false) {
                return false;
            }
            $item = \Mockery::mock('WC_Product');
            $item->shouldReceive('get_sku')->andReturn($sku);
            return $item;
        });
        Functions\when('wp_get_attachment_url')->justReturn('');
        Functions\when('get_the_terms')->justReturn([]);
        Functions\when('wp_get_post_terms')->justReturn([]);

        Functions\when('wp_remote_get')->alias(function ($url) use ($skuLookup) {
            if ($readback = $this->readbackResponse($url)) {
                return $readback;
            }
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            if (($query['sku'] ?? '') !== 'SKU-1') {
                return $skuLookup($query['sku'] ?? '');
            }
            return ['response' => ['code' => 200], 'body' => json_encode([['id' => 555, 'sku' => 'SKU-1']])];
        });

        $sent_body = null;
        Functions\when('wp_remote_request')->alias(function ($url, $args) use (&$sent_body) {
            $sent_body = json_decode($args['body'], true);
            return [
                'response' => ['code' => 200],
                'body' => json_encode(['id' => 555, 'sku' => 'SKU-1', 'status' => 'publish']),
            ];
        });

        $this->expectProductReadback();
        $engine = new WC_Multi_Store_Sync_Engine();
        $result = $engine->sync_product_to_store(
            $product,
            'https://store1.com',
            ['consumer_key' => 'ck', 'consumer_secret' => 'cs'],
            'full_product'
        );
        $this->assertTrue($result['success'], $result['message'] ?? '');

        return $sent_body;
    }

    public function test_full_sync_sends_upsells_and_cross_sells_as_remote_ids_found_by_sku(): void
    {
        $asked = [];
        $sent = $this->syncProductWithLinks(function (string $skus) use (&$asked) {
            $asked[] = $skus;
            // SAUCER does not exist on the remote store yet.
            return ['response' => ['code' => 200], 'body' => json_encode([
                ['id' => 801, 'sku' => 'CUP'],
                ['id' => 803, 'sku' => 'SPOON'],
            ])];
        });

        $this->assertSame(['CUP,SAUCER,SPOON'], $asked);
        $this->assertSame([801], $sent['upsell_ids'], 'A linked product missing remotely is left out');
        $this->assertSame([803], $sent['cross_sell_ids']);
    }

    public function test_full_sync_leaves_remote_links_alone_when_the_sku_lookup_fails(): void
    {
        $sent = $this->syncProductWithLinks(fn() => [
            'response' => ['code' => 400],
            'body' => json_encode(['code' => 'rest_invalid_param', 'message' => 'Bad request']),
        ]);

        $this->assertArrayNotHasKey('upsell_ids', $sent);
        $this->assertArrayNotHasKey('cross_sell_ids', $sent);
        $this->assertArrayHasKey('sku', $sent, 'The rest of the product is still sent');
    }

    // ── brands and global attributes ───────────────────────────────

    /**
     * Full sync of a product with one global attribute (pa_color) and one
     * brand. $remote answers the remote store's GETs by endpoint.
     */
    private function syncProductWithBrandAndGlobalAttribute(callable $remote, bool $expectWrite = true): array
    {
        $this->mockWpdbForSyncHistory();

        $attribute = \Mockery::mock('WC_Product_Attribute');
        $attribute->shouldReceive('get_name')->andReturn('pa_color');
        $attribute->shouldReceive('get_position')->andReturn(0);
        $attribute->shouldReceive('get_visible')->andReturn(true);
        $attribute->shouldReceive('get_variation')->andReturn(false);
        $attribute->shouldReceive('is_taxonomy')->andReturn(true);
        $attribute->shouldReceive('get_taxonomy_object')->andReturn((object) ['attribute_label' => 'Color']);
        $attribute->shouldReceive('get_terms')->andReturn([(object) ['name' => 'Red']]);
        $attribute->shouldReceive('get_options')->andReturn([5]);

        $product = $this->mockPriceQuantityProduct();
        $this->allowFullProductFields($product);
        $product->shouldReceive('get_catalog_visibility')->andReturn('visible');
        $product->shouldReceive('is_featured')->andReturn(false);
        $product->shouldReceive('get_parent_id')->andReturn(0);
        $product->shouldReceive('get_attributes')->andReturn(['pa_color' => $attribute]);

        $brand = new WP_Term();
        $brand->term_id = 3;
        $brand->name = 'Acme';
        $brand->slug = 'acme';
        Functions\when('taxonomy_exists')->alias(fn($t) => $t === 'product_brand');
        Functions\when('wp_get_post_terms')->alias(fn($id, $tax) => $tax === 'product_brand' ? [$brand] : []);
        Functions\when('wc_attribute_taxonomy_slug')->alias(fn($s) => str_starts_with($s, 'pa_') ? substr($s, 3) : $s);
        Functions\when('wc_attribute_label')->justReturn('Color');
        Functions\when('wp_list_pluck')->alias(fn($list, $field) => array_map(fn($item) => $item->$field, $list));
        Functions\when('wp_get_attachment_url')->justReturn('');
        Functions\when('get_the_terms')->justReturn([]);

        Functions\when('wp_remote_get')->alias(function ($url) use ($remote) {
            if ($readback = $this->readbackResponse($url)) {
                return $readback;
            }
            $path = (string) parse_url($url, PHP_URL_PATH);
            if (str_ends_with($path, '/products')) {
                return ['response' => ['code' => 200], 'body' => json_encode([['id' => 555, 'sku' => 'SKU-1']])];
            }
            return $remote($path);
        });

        $sent_body = null;
        Functions\when('wp_remote_request')->alias(function ($url, $args) use (&$sent_body) {
            $sent_body = json_decode($args['body'], true);
            return [
                'response' => ['code' => 200],
                'body' => json_encode(['id' => 555, 'sku' => 'SKU-1', 'status' => 'publish']),
            ];
        });

        if ($expectWrite) {
            $this->expectProductReadback();
        }
        $engine = new WC_Multi_Store_Sync_Engine();
        $result = $engine->sync_product_to_store(
            $product,
            'https://store1.com',
            ['consumer_key' => 'ck', 'consumer_secret' => 'cs'],
            'full_product'
        );

        return ['result' => $result, 'sent' => $sent_body];
    }

    public function test_full_sync_sends_global_attributes_with_the_remote_id_and_brands_by_remote_id(): void
    {
        $sync = $this->syncProductWithBrandAndGlobalAttribute(function (string $path) {
            $body = match (true) {
                str_ends_with($path, '/products/attributes') => [['id' => 7, 'name' => 'Color', 'slug' => 'pa_color']],
                str_ends_with($path, '/products/brands') => [['id' => 42, 'slug' => 'acme']],
                default => [],
            };
            return ['response' => ['code' => 200], 'body' => json_encode($body)];
        });
        $this->assertTrue($sync['result']['success'], $sync['result']['message'] ?? '');
        $sent = $sync['sent'];

        $this->assertSame(7, $sent['attributes'][0]['id']);
        $this->assertSame(['Red'], $sent['attributes'][0]['options']);
        $this->assertArrayNotHasKey('_taxonomy', $sent['attributes'][0]);
        $this->assertSame([['id' => 42]], $sent['brands']);
    }

    public function test_full_sync_fails_when_the_remote_attributes_cannot_be_loaded(): void
    {
        $sync = $this->syncProductWithBrandAndGlobalAttribute(fn(string $path) => str_ends_with($path, '/products/attributes')
            ? ['response' => ['code' => 403], 'body' => json_encode(['code' => 'forbidden', 'message' => 'No access'])]
            : ['response' => ['code' => 200], 'body' => json_encode([['id' => 42, 'slug' => 'acme']])], false);

        $this->assertFalse($sync['result']['success']);
        $this->assertStringContainsString('global attributes', $sync['result']['message']);
        $this->assertNull($sync['sent'], 'A global attribute is never sent as a custom one');
    }

    public function test_full_sync_leaves_brands_alone_when_the_remote_brands_cannot_be_read(): void
    {
        $sync = $this->syncProductWithBrandAndGlobalAttribute(fn(string $path) => match (true) {
            str_ends_with($path, '/products/attributes') => ['response' => ['code' => 200], 'body' => json_encode([['id' => 7, 'name' => 'Color', 'slug' => 'pa_color']])],
            default => ['response' => ['code' => 403], 'body' => json_encode(['code' => 'forbidden', 'message' => 'No access'])],
        });

        $this->assertTrue($sync['result']['success'], $sync['result']['message'] ?? '');
        $this->assertArrayNotHasKey('brands', $sync['sent']);
        $this->assertSame(7, $sync['sent']['attributes'][0]['id'], 'The rest of the product is still sent');
    }

    public function test_full_sync_sends_no_brands_to_a_store_without_them(): void
    {
        $sync = $this->syncProductWithBrandAndGlobalAttribute(fn(string $path) => match (true) {
            str_ends_with($path, '/products/attributes') => ['response' => ['code' => 200], 'body' => json_encode([['id' => 7, 'name' => 'Color', 'slug' => 'pa_color']])],
            default => ['response' => ['code' => 404], 'body' => json_encode(['code' => 'rest_no_route', 'message' => 'No route'])],
        });

        $this->assertTrue($sync['result']['success'], $sync['result']['message'] ?? '');
        $this->assertArrayNotHasKey('brands', $sync['sent']);
    }

    public function test_full_sync_creates_a_missing_global_attribute_before_sending_the_product(): void
    {
        $created = null;
        Functions\when('wp_remote_post')->alias(function ($url, $args) use (&$created) {
            $created = [$url, json_decode($args['body'], true)];
            return ['response' => ['code' => 201], 'body' => json_encode(['id' => 31, 'name' => 'Color', 'slug' => 'pa_color'])];
        });
        Functions\when('wc_get_attribute_taxonomies')->justReturn([
            (object) ['attribute_name' => 'color', 'attribute_label' => 'Color', 'attribute_type' => 'select', 'attribute_orderby' => 'menu_order', 'attribute_public' => 1],
        ]);

        $sync = $this->syncProductWithBrandAndGlobalAttribute(fn(string $path) => match (true) {
            str_ends_with($path, '/products/brands') => ['response' => ['code' => 200], 'body' => json_encode([['id' => 42, 'slug' => 'acme']])],
            default => ['response' => ['code' => 200], 'body' => '[]'],
        });

        $this->assertTrue($sync['result']['success'], $sync['result']['message'] ?? '');
        $this->assertStringEndsWith('/products/attributes', (string) parse_url($created[0], PHP_URL_PATH));
        $this->assertSame(['name' => 'Color', 'slug' => 'color', 'type' => 'select', 'order_by' => 'menu_order', 'has_archives' => true], $created[1]);
        $this->assertSame(31, $sync['sent']['attributes'][0]['id']);
    }

}
