<?php
/**
 * Unit tests for WC_Multi_Store_Stock_Verifier
 */

use Brain\Monkey;
use Brain\Monkey\Functions;

class StockVerifierTest extends WC_Multi_Store_TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpStockVerifierMocks();
    }

    protected function setUpStockVerifierMocks(): void
    {
        Functions\when('get_option')->justReturn([]);
        Functions\when('current_time')->justReturn('2024-01-15 12:00:00');
        Functions\when('untrailingslashit')->alias(fn($str) => rtrim($str, '/'));
        Functions\when('absint')->alias(fn($val) => abs((int)$val));
        Functions\when('sanitize_sql_orderby')->alias(fn($val) => $val);
        Functions\when('get_transient')->justReturn(false);
        Functions\when('set_transient')->justReturn(true);
        // No stored remote-ID mapping by default, so verification searches by
        // SKU/slug unless a test stubs a stored ID.
        Functions\when('get_post_meta')->justReturn('');
    }

    public function test_class_exists(): void
    {
        $this->assertTrue(class_exists('WC_Multi_Store_Stock_Verifier'));
    }

    public function test_verify_product_stock_product_not_found(): void
    {
        Functions\when('wc_get_product')->justReturn(false);

        $result = WC_Multi_Store_Stock_Verifier::verify_product_stock(999, 'https://store.com', 10);

        $this->assertFalse($result['success']);
        $this->assertEquals('Product not found', $result['error']);
    }

    public function test_verify_product_stock_no_sku(): void
    {
        $product = \Mockery::mock('WC_Product');
        $product->shouldReceive('get_sku')->andReturn('');

        Functions\when('wc_get_product')->justReturn($product);

        $result = WC_Multi_Store_Stock_Verifier::verify_product_stock(1, 'https://store.com', 10);

        $this->assertFalse($result['success']);
        $this->assertEquals('Product has no SKU', $result['error']);
    }

    public function test_verify_product_stock_store_not_found(): void
    {
        $product = \Mockery::mock('WC_Product');
        $product->shouldReceive('get_sku')->andReturn('TEST-001');

        Functions\when('wc_get_product')->justReturn($product);
        Functions\when('get_option')->justReturn([]);

        $result = WC_Multi_Store_Stock_Verifier::verify_product_stock(1, 'https://unknown-store.com', 10);

        $this->assertFalse($result['success']);
        $this->assertEquals('Store not found in configuration', $result['error']);
    }

    public function test_get_discrepancies_returns_array(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('prepare')->andReturn('SELECT * FROM wp_wc_multi_store_stock_discrepancies WHERE 1=1 AND status = \'pending\' ORDER BY detected_at DESC LIMIT 50 OFFSET 0');
        $wpdb->shouldReceive('get_results')->andReturn([]);

        $result = WC_Multi_Store_Stock_Verifier::get_discrepancies();

        $this->assertIsArray($result);
    }

    public function test_get_discrepancies_with_filters(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('prepare')->andReturn('');
        $wpdb->shouldReceive('get_results')->andReturn([
            ['id' => 1, 'product_id' => 42, 'status' => 'pending'],
        ]);

        $result = WC_Multi_Store_Stock_Verifier::get_discrepancies([
            'status' => 'pending',
            'store_url' => 'https://store.com',
            'product_id' => 42,
        ]);

        $this->assertCount(1, $result);
    }

    public function test_discrepancy_filters_and_pagination_are_prepared_together(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $store = "https://shop.test/50%/ O'Reilly";
        $wpdb->shouldReceive('prepare')->once()->with(
            \Mockery::on(static fn(string $sql): bool =>
                str_contains($sql, 'status = %s AND store_url = %s AND product_id = %d')
                && str_contains($sql, 'ORDER BY difference ASC LIMIT %d OFFSET %d')
                && !str_contains($sql, $store)
            ),
            ['pending', $store, 42, 25, 50]
        )->andReturn('PREPARED');
        $wpdb->shouldReceive('get_results')->once()->with('PREPARED', ARRAY_A)->andReturn([['id' => 7]]);

        $this->assertSame([['id' => 7]], WC_Multi_Store_Stock_Verifier::get_discrepancies([
            'status' => 'pending', 'store_url' => $store, 'product_id' => 42,
            'orderby' => 'difference', 'order' => 'asc', 'limit' => 25, 'offset' => 50,
        ]));
    }

    public function test_discrepancy_unknown_sort_columns_and_directions_use_safe_defaults(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        // The test mock returns the input unchanged: the allowlist must reject it first.
        $wpdb->shouldReceive('prepare')->once()->with(
            \Mockery::on(static fn(string $sql): bool => str_contains($sql, 'ORDER BY detected_at DESC LIMIT %d OFFSET %d')),
            [50, 0]
        )->andReturn('PREPARED');
        $wpdb->shouldReceive('get_results')->once()->with('PREPARED', ARRAY_A)->andReturn([]);

        $this->assertSame([], WC_Multi_Store_Stock_Verifier::get_discrepancies([
            'status' => '', 'orderby' => 'missing_column', 'order' => 'ASC; DROP TABLE products',
        ]));
    }

    public function test_get_discrepancy_count_pending(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('prepare')->andReturn('');
        $wpdb->shouldReceive('get_var')->andReturn('5');

        $count = WC_Multi_Store_Stock_Verifier::get_discrepancy_count('pending');

        $this->assertEquals(5, $count);
    }

    public function test_get_discrepancy_count_all(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('get_var')->andReturn('12');

        $count = WC_Multi_Store_Stock_Verifier::get_discrepancy_count('all');

        $this->assertEquals(12, $count);
    }

    public function test_mark_resolved(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('update')
            ->once()
            ->withArgs(function ($table, $data, $where) {
                return $data['status'] === 'resolved'
                    && isset($data['resolved_at'])
                    && $where['id'] === 42;
            })
            ->andReturn(1);

        $result = WC_Multi_Store_Stock_Verifier::mark_resolved(42);

        $this->assertTrue($result);
    }

    public function test_mark_resolved_failure(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('update')->andReturn(false);

        $result = WC_Multi_Store_Stock_Verifier::mark_resolved(999);

        $this->assertFalse($result);
    }

    public function test_mark_ignored(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('update')
            ->once()
            ->withArgs(function ($table, $data, $where) {
                return $data['status'] === 'ignored' && $where['id'] === 42;
            })
            ->andReturn(1);

        $result = WC_Multi_Store_Stock_Verifier::mark_ignored(42);

        $this->assertTrue($result);
    }

    public function test_cleanup_old_discrepancies(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('prepare')->andReturn('');
        $wpdb->shouldReceive('query')->andReturn(7);

        $result = WC_Multi_Store_Stock_Verifier::cleanup_old_discrepancies(30);

        $this->assertEquals(7, $result);
    }

    public function test_auto_correct_not_found(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('prepare')->andReturn('');
        $wpdb->shouldReceive('get_row')->andReturn(null);

        $result = WC_Multi_Store_Stock_Verifier::auto_correct(999);

        $this->assertInstanceOf(WP_Error::class, $result);
        $this->assertEquals('not_found', $result->get_error_code());
    }

    public function test_auto_correct_product_not_found(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('prepare')->andReturn('');
        $wpdb->shouldReceive('get_row')->andReturn([
            'id' => 1,
            'product_id' => 999,
            'sku' => 'TEST-001',
            'store_url' => 'https://store.com',
        ]);

        Functions\when('wc_get_product')->justReturn(false);

        $result = WC_Multi_Store_Stock_Verifier::auto_correct(1);

        $this->assertInstanceOf(WP_Error::class, $result);
        $this->assertEquals('product_not_found', $result->get_error_code());
    }

    public function test_schedule_verification_not_available(): void
    {
        // Action Scheduler not available in tests: nothing may be scheduled
        $scheduled = 0;
        Functions\when('as_schedule_single_action')->alias(function () use (&$scheduled) {
            $scheduled++;
            return 1;
        });

        WC_Multi_Store_Stock_Verifier::schedule_verification(1, 'https://store.com', 10);

        $this->assertSame(0, $scheduled);
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function test_schedule_verification_schedules_single_delayed_action(): void
    {
        class_alias(\stdClass::class, 'ActionScheduler');
        Functions\when('as_schedule_recurring_action')->justReturn(1);
        $calls = [];
        Functions\when('as_schedule_single_action')->alias(function (...$args) use (&$calls) {
            $calls[] = $args;
            return 1;
        });

        $before = time();
        WC_Multi_Store_Stock_Verifier::schedule_verification(7, 'https://store.com', 10);
        $after = time();

        $this->assertCount(1, $calls);
        $this->assertGreaterThanOrEqual($before + 30, $calls[0][0], 'Verification runs 30s later so the sync can finish');
        $this->assertLessThanOrEqual($after + 30, $calls[0][0]);
        $this->assertSame(
            ['wc_multi_store_verify_stock', [7, 'https://store.com', 10], WC_Multi_Store_Action_Scheduler_Manager::ACTION_GROUP],
            array_slice($calls[0], 1)
        );
    }

    public function test_verify_store_not_in_config_returns_error(): void
    {
        $product = \Mockery::mock('WC_Product');
        $product->shouldReceive('get_sku')->andReturn('TEST-001');
        Functions\when('wc_get_product')->justReturn($product);

        // Stores config doesn't include the target store
        Functions\when('get_option')->alias(function ($option, $default = false) {
            if ($option === 'wc_multi_store_sync_stores') {
                return [
                    'https://other-store.com' => [
                        'url' => 'https://other-store.com',
                        'consumer_key' => 'ck_test',
                        'consumer_secret' => 'cs_test',
                    ],
                ];
            }
            return $default;
        });

        $result = WC_Multi_Store_Stock_Verifier::verify_product_stock(1, 'https://unknown-store.com', 10);

        $this->assertFalse($result['success']);
        $this->assertEquals('Store not found in configuration', $result['error']);
    }

    // ── verify_product_stock: full API path ─────────────────────

    /**
     * Helper to set up product + store + HTTP mocks for verify tests
     */
    private function setUpVerifyMocks(string $sku, string $store_url, string $responseBody): void
    {
        $product = \Mockery::mock('WC_Product');
        $product->shouldReceive('get_sku')->andReturn($sku);
        $product->shouldReceive('get_slug')->andReturn(strtolower($sku));
        $product->shouldReceive('get_id')->andReturn(1);
        Functions\when('wc_get_product')->justReturn($product);

        Functions\when('get_option')->alias(function ($option, $default = false) use ($store_url) {
            if ($option === 'wc_multi_store_sync_stores') {
                return [
                    $store_url => [
                        'url' => $store_url,
                        'consumer_key' => 'ck_test',
                        'consumer_secret' => 'cs_test',
                        'auth_method' => 'query_string',
                        'status' => 'active',
                    ],
                ];
            }
            if ($option === 'wc_multi_store_sync_settings') {
                return ['match_products_by' => 'sku'];
            }
            return $default;
        });

        $httpResponse = [
            'response' => ['code' => 200],
            'body' => $responseBody,
        ];
        Functions\when('wp_remote_request')->justReturn($httpResponse);
        Functions\when('wp_remote_get')->justReturn($httpResponse);
        Functions\when('wp_remote_retrieve_response_code')->alias(fn($r) => $r['response']['code'] ?? 200);
        Functions\when('wp_remote_retrieve_body')->alias(fn($r) => $r['body'] ?? '[]');
        Functions\when('wp_remote_retrieve_headers')->justReturn(new \ArrayObject());
        Functions\when('add_query_arg')->alias(function () {
            $args = func_get_args();
            if (count($args) === 2 && is_array($args[0])) {
                return $args[1] . '?' . http_build_query($args[0]);
            }
            return $args[count($args) - 1] ?? '';
        });
        Functions\when('trailingslashit')->alias(fn($s) => rtrim($s, '/') . '/');
        Functions\when('rest_url')->alias(fn($p = '') => 'https://example.com/wp-json/' . ltrim($p, '/'));
        Functions\when('get_transient')->justReturn(false);
        Functions\when('set_transient')->justReturn(true);
        Functions\when('wp_cache_get')->justReturn(false);
        Functions\when('wp_cache_set')->justReturn(true);
        // Exclusion filter: no categories/tags → product not excluded
        Functions\when('wp_get_post_terms')->justReturn([]);
    }

    // ── verify_product_stock: SKU/slug drift, stored remote-ID fallback ──

    public function test_verification_outage_does_not_erase_remote_identity_or_search_another_product(): void
    {
        $product = \Mockery::mock('WC_Product');
        $product->shouldReceive('get_sku')->andReturn('RENAMED-SKU');
        $product->shouldReceive('get_slug')->andReturn('renamed');
        Functions\when('wc_get_product')->justReturn($product);
        Functions\when('get_option')->alias(fn($key, $default = false) => match ($key) {
            'wc_multi_store_sync_stores' => ['https://store.com' => ['status' => 'active', 'consumer_key' => 'ck_test', 'consumer_secret' => 'cs_test']],
            'wc_multi_store_sync_settings' => ['match_products_by' => 'sku', 'auth_method' => 'query_string'],
            default => $default,
        });
        Functions\when('get_post_meta')->justReturn('999');
        Functions\expect('delete_post_meta')->never();
        Functions\when('trailingslashit')->alias(fn($s) => rtrim($s, '/') . '/');
        Functions\when('add_query_arg')->alias(fn($args, $url) => $url . '?' . http_build_query($args));
        Functions\when('wp_remote_retrieve_response_code')->alias(fn($r) => $r['response']['code']);
        Functions\when('wp_remote_retrieve_body')->alias(fn($r) => $r['body']);
        foreach ([
            new WP_Error('offline', 'Disconnected'),
            ['response' => ['code' => 403], 'body' => '{"message":"Forbidden"}'],
            ['response' => ['code' => 200], 'body' => '{"id":123}'],
        ] as $response) {
            Functions\when('wp_remote_get')->alias(function ($url) use ($response) {
                $this->assertStringContainsString('products/999', $url, 'Do not search by renamed SKU after a failed ID lookup');
                return $response;
            });
            $result = WC_Multi_Store_Stock_Verifier::verify_product_stock(1, 'https://store.com', 58);
            $this->assertFalse($result['success']);
            $this->assertStringContainsString('API Error:', $result['error']);
        }
    }

    public function test_verify_product_stock_resolves_via_stored_remote_id_when_sku_drifted(): void
    {
        $product = \Mockery::mock('WC_Product');
        $product->shouldReceive('get_sku')->andReturn('NEW-SKU');
        $product->shouldReceive('get_slug')->andReturn('new-slug');
        $product->shouldReceive('get_id')->andReturn(1);
        Functions\when('wc_get_product')->justReturn($product);

        $store_url = 'https://store.com';
        Functions\when('get_option')->alias(function ($option, $default = false) use ($store_url) {
            if ($option === 'wc_multi_store_sync_stores') {
                return [
                    $store_url => [
                        'url' => $store_url,
                        'consumer_key' => 'ck_test',
                        'consumer_secret' => 'cs_test',
                        'auth_method' => 'query_string',
                        'status' => 'active',
                    ],
                ];
            }
            if ($option === 'wc_multi_store_sync_settings') {
                return ['match_products_by' => 'sku'];
            }
            return $default;
        });

        // Product #1 has a stored remote ID (999) from its last successful
        // sync, even though its SKU has since changed locally.
        Functions\when('get_post_meta')->alias(
            fn($post_id, $key, $single = false) => ($post_id === 1 && str_contains($key, '_mss_remote_id_')) ? '999' : ''
        );

        $fallback_search_called = false;
        Functions\when('wp_remote_get')->alias(function ($url, $args = []) use (&$fallback_search_called) {
            if (str_contains($url, 'products/999')) {
                return [
                    'response' => ['code' => 200],
                    'body' => json_encode(['id' => 999, 'sku' => 'NEW-SKU', 'stock_quantity' => 5]),
                ];
            }
            $fallback_search_called = true;
            return ['response' => ['code' => 200], 'body' => '[]'];
        });
        Functions\when('wp_remote_retrieve_response_code')->alias(fn($r) => $r['response']['code'] ?? 200);
        Functions\when('wp_remote_retrieve_body')->alias(fn($r) => $r['body'] ?? '[]');
        Functions\when('wp_remote_retrieve_headers')->justReturn(new \ArrayObject());
        Functions\when('add_query_arg')->alias(function () {
            $args = func_get_args();
            if (count($args) === 2 && is_array($args[0])) {
                return $args[1] . '?' . http_build_query($args[0]);
            }
            return $args[count($args) - 1] ?? '';
        });
        Functions\when('trailingslashit')->alias(fn($s) => rtrim($s, '/') . '/');
        Functions\when('rest_url')->alias(fn($p = '') => 'https://example.com/wp-json/' . ltrim($p, '/'));
        Functions\when('get_transient')->justReturn(false);
        Functions\when('set_transient')->justReturn(true);
        Functions\when('wp_cache_get')->justReturn(false);
        Functions\when('wp_cache_set')->justReturn(true);
        Functions\when('wp_get_post_terms')->justReturn([]);

        $result = WC_Multi_Store_Stock_Verifier::verify_product_stock(1, $store_url, 5);

        $this->assertFalse($fallback_search_called, 'Must not fall back to search-by-value once the stored ID resolves');
        $this->assertTrue($result['success']);
        $this->assertEquals(5, $result['actual_stock']);
        $this->assertFalse($result['has_discrepancy']);
    }

    public function test_verify_null_remote_stock_shows_discrepancy(): void
    {
        $this->setUpVerifyMocks(
            'NULL-STOCK',
            'https://store.com',
            json_encode([['id' => 42, 'stock_quantity' => null, 'sku' => 'NULL-STOCK']])
        );

        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('insert')->andReturn(1);

        $result = WC_Multi_Store_Stock_Verifier::verify_product_stock(1, 'https://store.com', 10);

        $this->assertTrue($result['success']);
        $this->assertNull($result['actual_stock']);
        $this->assertTrue($result['has_discrepancy']);
    }

    public function test_verify_matching_stock_no_discrepancy(): void
    {
        $this->setUpVerifyMocks(
            'MATCH-STOCK',
            'https://store.com',
            json_encode([['id' => 42, 'stock_quantity' => 25, 'sku' => 'MATCH-STOCK']])
        );

        $result = WC_Multi_Store_Stock_Verifier::verify_product_stock(1, 'https://store.com', 25);

        $this->assertTrue($result['success']);
        $this->assertEquals(25, $result['actual_stock']);
        $this->assertFalse($result['has_discrepancy']);
        $this->assertEquals(0, $result['difference']);
    }

    public function test_verify_stock_difference_calculated_correctly(): void
    {
        $this->setUpVerifyMocks(
            'DIFF-STOCK',
            'https://store.com',
            json_encode([['id' => 42, 'stock_quantity' => 3, 'sku' => 'DIFF-STOCK']])
        );

        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('insert')->andReturn(1);

        $result = WC_Multi_Store_Stock_Verifier::verify_product_stock(1, 'https://store.com', 10);

        $this->assertTrue($result['success']);
        $this->assertTrue($result['has_discrepancy']);
        $this->assertEquals(3, $result['actual_stock']);
        $this->assertEquals(-7, $result['difference']); // 3 - 10 = -7
    }

    public function test_verify_remote_product_not_found(): void
    {
        $this->setUpVerifyMocks('MISSING', 'https://store.com', '[]');

        $result = WC_Multi_Store_Stock_Verifier::verify_product_stock(1, 'https://store.com', 10);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('not found on remote', $result['error']);
    }

    public function test_verify_result_contains_all_expected_fields(): void
    {
        $this->setUpVerifyMocks(
            'FIELDS-CHECK',
            'https://store.com',
            json_encode([['id' => 42, 'stock_quantity' => 10, 'sku' => 'FIELDS-CHECK']])
        );

        $result = WC_Multi_Store_Stock_Verifier::verify_product_stock(1, 'https://store.com', 10);

        $this->assertTrue($result['success']);
        $this->assertArrayHasKey('product_id', $result);
        $this->assertArrayHasKey('sku', $result);
        $this->assertArrayHasKey('store_url', $result);
        $this->assertArrayHasKey('expected_stock', $result);
        $this->assertArrayHasKey('actual_stock', $result);
        $this->assertArrayHasKey('has_discrepancy', $result);
        $this->assertArrayHasKey('difference', $result);
        $this->assertArrayHasKey('verified_at', $result);
    }

    // ── get_discrepancies ────────────────────────────────────────

    public function test_get_discrepancies_returns_empty_array(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('prepare')->andReturn('');
        $wpdb->shouldReceive('get_results')->andReturn([]);

        $result = WC_Multi_Store_Stock_Verifier::get_discrepancies();

        $this->assertIsArray($result);
        $this->assertEmpty($result);
    }

    public function test_get_discrepancies_with_store_url_filter(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('prepare')->andReturn('');
        $wpdb->shouldReceive('get_results')->andReturn([
            ['id' => 1, 'product_id' => 42, 'store_url' => 'https://store.com', 'difference' => -5],
        ]);

        $result = WC_Multi_Store_Stock_Verifier::get_discrepancies([
            'store_url' => 'https://store.com',
        ]);

        $this->assertCount(1, $result);
        $this->assertEquals('https://store.com', $result[0]['store_url']);
    }

    public function test_get_discrepancies_with_product_id_filter(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('prepare')->andReturn('');
        $wpdb->shouldReceive('get_results')->andReturn([
            ['id' => 1, 'product_id' => 42, 'difference' => 3],
        ]);

        $result = WC_Multi_Store_Stock_Verifier::get_discrepancies([
            'product_id' => 42,
        ]);

        $this->assertCount(1, $result);
        $this->assertEquals(42, $result[0]['product_id']);
    }

    public function test_get_discrepancies_custom_limit_and_offset(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('prepare')->andReturn('');
        $wpdb->shouldReceive('get_results')->andReturn([]);

        $result = WC_Multi_Store_Stock_Verifier::get_discrepancies([
            'limit' => 10,
            'offset' => 20,
            'orderby' => 'difference',
            'order' => 'ASC',
        ]);

        $this->assertIsArray($result);
    }

    // ── get_discrepancy_count ────────────────────────────────────

    public function test_get_discrepancy_count_all_skips_where_clause(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        // 'all' should NOT call prepare — uses a simple COUNT(*) without WHERE
        $wpdb->shouldReceive('get_var')->andReturn('25');

        $count = WC_Multi_Store_Stock_Verifier::get_discrepancy_count('all');

        $this->assertEquals(25, $count);
    }

    public function test_get_discrepancy_count_returns_zero_on_null(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('prepare')->andReturn('');
        $wpdb->shouldReceive('get_var')->andReturn(null);

        $count = WC_Multi_Store_Stock_Verifier::get_discrepancy_count('pending');

        $this->assertEquals(0, $count);
    }

    // ── mark_resolved ────────────────────────────────────────────

    public function test_mark_resolved_sets_status_and_timestamp(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('update')
            ->once()
            ->withArgs(function ($table, $data, $where) {
                return $data['status'] === 'resolved'
                    && $data['resolved_at'] === '2024-01-15 12:00:00'
                    && $where['id'] === 42;
            })
            ->andReturn(1);

        $result = WC_Multi_Store_Stock_Verifier::mark_resolved(42);

        $this->assertTrue($result);
    }

    // ── mark_ignored ─────────────────────────────────────────────

    public function test_mark_ignored_sets_status(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('update')
            ->once()
            ->withArgs(function ($table, $data, $where) {
                return $data['status'] === 'ignored' && $where['id'] === 5;
            })
            ->andReturn(1);

        $result = WC_Multi_Store_Stock_Verifier::mark_ignored(5);

        $this->assertTrue($result);
    }

    public function test_mark_ignored_returns_false_on_failure(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('update')->andReturn(false);

        $result = WC_Multi_Store_Stock_Verifier::mark_ignored(999);

        $this->assertFalse($result);
    }

    public function test_auto_correct_returns_error_when_product_deleted(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('prepare')->andReturn('');
        $wpdb->shouldReceive('get_row')->andReturn([
            'id' => 1,
            'product_id' => 999,
            'sku' => 'DELETED-001',
            'store_url' => 'https://store.com',
        ]);

        Functions\when('wc_get_product')->justReturn(false);

        $result = WC_Multi_Store_Stock_Verifier::auto_correct(1);

        $this->assertInstanceOf(\WP_Error::class, $result);
        $this->assertEquals('product_not_found', $result->get_error_code());
    }

    // ── cleanup_old_discrepancies ────────────────────────────────

    public function test_cleanup_deletes_old_resolved_and_ignored(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('prepare')->andReturn('');
        $wpdb->shouldReceive('query')->once()->andReturn(15);

        $result = WC_Multi_Store_Stock_Verifier::cleanup_old_discrepancies(60);

        $this->assertEquals(15, $result);
    }

    public function test_cleanup_returns_zero_when_nothing_to_delete(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('prepare')->andReturn('');
        $wpdb->shouldReceive('query')->once()->andReturn(0);

        $result = WC_Multi_Store_Stock_Verifier::cleanup_old_discrepancies(30);

        $this->assertEquals(0, $result);
    }

    public function test_cleanup_with_custom_days_parameter(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('prepare')->andReturn('');
        $wpdb->shouldReceive('query')->once()->andReturn(3);

        $result = WC_Multi_Store_Stock_Verifier::cleanup_old_discrepancies(7);

        $this->assertEquals(3, $result);
    }

    public function test_cleanup_returns_false_on_query_failure(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('prepare')->andReturn('');
        $wpdb->shouldReceive('query')->once()->andReturn(false);

        $result = WC_Multi_Store_Stock_Verifier::cleanup_old_discrepancies(30);

        $this->assertFalse($result);
    }

    // ── Discrepancy with multiple filters combined ───────────────

    public function test_get_discrepancies_all_filters_combined(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('prepare')->andReturn('');
        $wpdb->shouldReceive('get_results')->andReturn([
            [
                'id' => 1,
                'product_id' => 42,
                'sku' => 'COMBO-001',
                'store_url' => 'https://store.com',
                'expected_stock' => 10,
                'actual_stock' => 5,
                'difference' => -5,
                'status' => 'pending',
            ],
        ]);

        $result = WC_Multi_Store_Stock_Verifier::get_discrepancies([
            'status' => 'pending',
            'store_url' => 'https://store.com',
            'product_id' => 42,
            'limit' => 1,
            'offset' => 0,
            'orderby' => 'detected_at',
            'order' => 'DESC',
        ]);

        $this->assertCount(1, $result);
        $this->assertEquals(-5, $result[0]['difference']);
        $this->assertEquals('pending', $result[0]['status']);
    }

    // ── Empty status filter ──────────────────────────────────────

    public function test_get_discrepancies_empty_status_returns_all(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('prepare')->andReturnUsing(static fn (string $query): string => $query);
        $wpdb->shouldReceive('get_results')->andReturn([
            ['id' => 1, 'status' => 'pending'],
            ['id' => 2, 'status' => 'resolved'],
        ]);

        $result = WC_Multi_Store_Stock_Verifier::get_discrepancies([
            'status' => '',
        ]);

        $this->assertCount(2, $result);
    }
}
