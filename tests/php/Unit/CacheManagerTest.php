<?php
/**
 * Unit tests for WC_Multi_Store_Cache_Manager
 */

use Brain\Monkey;
use Brain\Monkey\Functions;

class CacheManagerTest extends WC_Multi_Store_TestCase
{
    protected function setUp(): void {
        parent::setUp();
        Functions\when('get_option')->alias(static fn($name, $default = false) => $default);
    }

    /**
     * Test build_cache_key returns correct format
     */
    public function test_build_cache_key_format(): void
    {
        // Use reflection to test private method
        $reflection = new ReflectionClass('WC_Multi_Store_Cache_Manager');
        $method = $reflection->getMethod('build_cache_key');

        $key = $method->invoke(null, 'remote_product', array('https://example.com', 'SKU123', 'sku'));

        $this->assertStringContainsString('wc_mss_cache', $key);
        $this->assertStringContainsString('remote_product', $key);
    }

    /**
     * Test build_cache_key truncates long keys
     */
    public function test_build_cache_key_truncates_long_keys(): void
    {
        $reflection = new ReflectionClass('WC_Multi_Store_Cache_Manager');
        $method = $reflection->getMethod('build_cache_key');

        // Create a very long key
        $long_url = 'https://very-long-domain-name-that-should-cause-truncation-' . str_repeat('x', 200) . '.com';
        $key = $method->invoke(null, 'remote_product', array($long_url, 'SKU123', 'sku'));

        // WordPress silently rejects transient names longer than 172 characters.
        $this->assertLessThanOrEqual(172, strlen($key));
        // Should contain md5 hash for truncated keys
        $this->assertMatchesRegularExpression('/[a-f0-9]{32}$/', $key);
    }

    /**
     * Test get_remote_product returns null for empty search value
     */
    public function test_get_remote_product_empty_value_returns_null(): void
    {
        $result = WC_Multi_Store_Cache_Manager::get_remote_product('https://example.com', '', 'sku');
        $this->assertNull($result);
    }

    /**
     * Test set_remote_product returns false for empty search value
     */
    public function test_set_remote_product_empty_value_returns_false(): void
    {
        $result = WC_Multi_Store_Cache_Manager::set_remote_product('https://example.com', '', 'sku', array('id' => 1));
        $this->assertFalse($result);
    }

    /**
     * Test get_remote_product calls get_transient
     */
    public function test_get_remote_product_calls_transient(): void
    {
        $expected_data = array('id' => 123, 'name' => 'Test Product');

        Functions\expect('get_transient')
            ->once()
            ->andReturn($expected_data);

        $result = WC_Multi_Store_Cache_Manager::get_remote_product('https://example.com', 'SKU123', 'sku');

        $this->assertEquals($expected_data, $result);
    }

    /**
     * Test set_remote_product calls set_transient with correct expiration
     */
    public function test_set_remote_product_uses_correct_expiration(): void
    {
        Functions\expect('set_transient')
            ->once()
            ->with(
                \Mockery::type('string'),
                array('id' => 123),
                WC_Multi_Store_Cache_Manager::REMOTE_PRODUCT_EXPIRATION
            )
            ->andReturn(true);

        $result = WC_Multi_Store_Cache_Manager::set_remote_product('https://example.com', 'SKU123', 'sku', array('id' => 123));

        $this->assertTrue($result);
    }

    /**
     * Test delete_remote_product calls delete_transient
     */
    public function test_delete_remote_product_calls_delete_transient(): void
    {
        Functions\expect('delete_transient')
            ->once()
            ->andReturn(true);

        $result = WC_Multi_Store_Cache_Manager::delete_remote_product('https://example.com', 'SKU123', 'sku');

        $this->assertTrue($result);
    }

    /**
     * Test update_remote_product_after_sync returns false for empty values
     */
    public function test_update_remote_product_after_sync_empty_values_returns_false(): void
    {
        $result = WC_Multi_Store_Cache_Manager::update_remote_product_after_sync('https://example.com', '', 'sku', array());
        $this->assertFalse($result);

        $result = WC_Multi_Store_Cache_Manager::update_remote_product_after_sync('https://example.com', 'SKU123', 'sku', array());
        $this->assertFalse($result);
    }

    /**
     * Test get_remote_variations calls get_transient
     */
    public function test_get_remote_variations_calls_transient(): void
    {
        $expected_variations = array(array('id' => 1), array('id' => 2));

        Functions\expect('get_transient')
            ->once()
            ->andReturn($expected_variations);

        $result = WC_Multi_Store_Cache_Manager::get_remote_variations('https://example.com', 123);

        $this->assertEquals($expected_variations, $result);
    }

    /**
     * Test set_remote_variations calls set_transient
     */
    public function test_set_remote_variations_calls_transient(): void
    {
        $variations = array(array('id' => 1), array('id' => 2));

        Functions\expect('set_transient')
            ->once()
            ->andReturn(true);

        $result = WC_Multi_Store_Cache_Manager::set_remote_variations('https://example.com', 123, $variations);

        $this->assertTrue($result);
    }

    /**
     * Test get_remote_terms calls get_transient
     */
    public function test_get_remote_terms_calls_transient(): void
    {
        $expected_terms = array(array('id' => 1, 'name' => 'Widgets'));

        Functions\expect('get_transient')
            ->once()
            ->andReturn($expected_terms);

        $result = WC_Multi_Store_Cache_Manager::get_remote_terms('https://example.com', 'categories');

        $this->assertEquals($expected_terms, $result);
    }

    /**
     * Test set_remote_terms calls set_transient with the day-long expiration
     */
    public function test_set_remote_terms_calls_transient(): void
    {
        $terms = array(array('id' => 1, 'name' => 'Widgets'));

        Functions\expect('set_transient')
            ->once()
            ->with(
                \Mockery::type('string'),
                $terms,
                WC_Multi_Store_Cache_Manager::REMOTE_TERMS_EXPIRATION
            )
            ->andReturn(true);

        $result = WC_Multi_Store_Cache_Manager::set_remote_terms('https://example.com', 'categories', $terms);

        $this->assertTrue($result);
    }

    /**
     * Test clear_remote_terms deletes both categories and tags transients for one store
     */
    public function test_clear_remote_terms_for_specific_store(): void
    {
        Functions\expect('delete_transient')
            ->twice()
            ->andReturn(true);

        WC_Multi_Store_Cache_Manager::clear_remote_terms('https://example.com');
        $this->assertTrue(true);
    }

    /**
     * Test clear_remote_terms with no store sweeps all remote-terms transients
     */
    public function test_clear_remote_terms_for_all_stores(): void
    {
        // Configured stores include disabled stores: both must lose stale terms.
        Functions\when('get_option')->alias(static fn($name, $default = false) =>
            $name === 'wc_multi_store_sync_stores' ? [
                'https://active.test' => ['enabled' => true],
                'https://disabled.test' => ['enabled' => false],
            ] : $default
        );
        $deleted = [];
        Functions\when('delete_transient')->alias(static function ($key) use (&$deleted): bool {
            $deleted[] = $key;
            return true;
        });
        WC_Multi_Store_Cache_Manager::clear_remote_terms();
        $method = new ReflectionMethod(WC_Multi_Store_Cache_Manager::class, 'build_cache_key');
        $expected = [];
        foreach (['https://active.test', 'https://disabled.test'] as $store) {
            foreach (['categories', 'tags'] as $type) {
                $expected[] = $method->invoke(null, 'remote_terms', [$store, $type]);
            }
        }
        $this->assertSame($expected, $deleted);
    }

    /**
     * Test get_taxonomy_terms returns null for empty term ids
     */
    public function test_get_taxonomy_terms_empty_returns_null(): void
    {
        $result = WC_Multi_Store_Cache_Manager::get_taxonomy_terms('product_cat', array());
        $this->assertNull($result);
    }

    /**
     * Test get_taxonomy_terms normalizes single id to array
     */
    public function test_get_taxonomy_terms_normalizes_single_id(): void
    {
        Functions\expect('get_transient')
            ->once()
            ->andReturn(array('term' => 'data'));

        $result = WC_Multi_Store_Cache_Manager::get_taxonomy_terms('product_cat', 123);

        $this->assertIsArray($result);
    }

    /**
     * Test set_taxonomy_terms returns false for empty term ids
     */
    public function test_set_taxonomy_terms_empty_returns_false(): void
    {
        $result = WC_Multi_Store_Cache_Manager::set_taxonomy_terms('product_cat', array(), array());
        $this->assertFalse($result);
    }

    /**
     * Test cache constants are defined correctly
     */
    public function test_cache_constants(): void
    {
        $this->assertEquals('wc_mss_cache', WC_Multi_Store_Cache_Manager::CACHE_GROUP);
        $this->assertEquals(900, WC_Multi_Store_Cache_Manager::DEFAULT_EXPIRATION);
        $this->assertEquals(DAY_IN_SECONDS, WC_Multi_Store_Cache_Manager::REMOTE_PRODUCT_EXPIRATION);
        $this->assertEquals(1800, WC_Multi_Store_Cache_Manager::STORE_CONFIG_EXPIRATION);
        $this->assertEquals(3600, WC_Multi_Store_Cache_Manager::TAXONOMY_EXPIRATION);
        $this->assertEquals(86400, WC_Multi_Store_Cache_Manager::NEGATIVE_CACHE_EXPIRATION);
        $this->assertEquals('__WC_MSS_NOT_FOUND__', WC_Multi_Store_Cache_Manager::NOT_FOUND_MARKER);
    }

    /**
     * Test set_product_not_found returns false for empty search value
     */
    public function test_set_product_not_found_empty_value_returns_false(): void
    {
        $result = WC_Multi_Store_Cache_Manager::set_product_not_found('https://example.com', '', 'sku');
        $this->assertFalse($result);
    }

    /**
     * Test set_product_not_found uses correct expiration
     */
    public function test_set_product_not_found_uses_correct_expiration(): void
    {
        Functions\expect('set_transient')
            ->once()
            ->with(
                \Mockery::type('string'),
                WC_Multi_Store_Cache_Manager::NOT_FOUND_MARKER,
                WC_Multi_Store_Cache_Manager::NEGATIVE_CACHE_EXPIRATION
            )
            ->andReturn(true);

        $result = WC_Multi_Store_Cache_Manager::set_product_not_found('https://example.com', 'SKU123', 'sku');

        $this->assertTrue($result);
    }

    /**
     * Test is_product_not_found returns false for empty search value
     */
    public function test_is_product_not_found_empty_value_returns_false(): void
    {
        $result = WC_Multi_Store_Cache_Manager::is_product_not_found('https://example.com', '', 'sku');
        $this->assertFalse($result);
    }

    /**
     * Test is_product_not_found returns true when marker is cached
     */
    public function test_is_product_not_found_returns_true_when_marker_cached(): void
    {
        Functions\expect('get_transient')
            ->once()
            ->andReturn(WC_Multi_Store_Cache_Manager::NOT_FOUND_MARKER);

        $result = WC_Multi_Store_Cache_Manager::is_product_not_found('https://example.com', 'SKU123', 'sku');

        $this->assertTrue($result);
    }

    /**
     * Test is_product_not_found returns false when product data is cached
     */
    public function test_is_product_not_found_returns_false_when_product_cached(): void
    {
        Functions\expect('get_transient')
            ->once()
            ->andReturn(array('id' => 123));

        $result = WC_Multi_Store_Cache_Manager::is_product_not_found('https://example.com', 'SKU123', 'sku');

        $this->assertFalse($result);
    }

    /**
     * Test is_product_not_found returns false when nothing cached
     */
    public function test_is_product_not_found_returns_false_when_not_cached(): void
    {
        Functions\expect('get_transient')
            ->once()
            ->andReturn(false);

        $result = WC_Multi_Store_Cache_Manager::is_product_not_found('https://example.com', 'SKU123', 'sku');

        $this->assertFalse($result);
    }

    /**
     * Test get_remote_product returns null when NOT_FOUND_MARKER is cached
     */
    public function test_get_remote_product_returns_null_when_not_found_marker(): void
    {
        Functions\expect('get_transient')
            ->once()
            ->andReturn(WC_Multi_Store_Cache_Manager::NOT_FOUND_MARKER);

        $result = WC_Multi_Store_Cache_Manager::get_remote_product('https://example.com', 'SKU123', 'sku');

        $this->assertNull($result);
    }

    public function test_clear_all_reports_success_when_generation_is_persisted(): void
    {
        Functions\expect('update_option')->once()
            ->with('wc_mss_cache_generation', \Mockery::type('string'), false)->andReturn(true);
        $this->assertSame(1, WC_Multi_Store_Cache_Manager::clear_all());
    }

    public function test_clear_all_reports_failure_when_generation_cannot_be_persisted(): void
    {
        Functions\expect('update_option')->once()->andReturn(false);
        $this->assertSame(0, WC_Multi_Store_Cache_Manager::clear_all());
    }

    public function test_clear_store_cache_reports_success_when_generation_is_persisted(): void
    {
        Functions\expect('update_option')->once()
            ->with('wc_mss_cache_store_generation_' . md5('https://store1.com'), \Mockery::type('string'), false)->andReturn(true);
        $this->assertTrue(WC_Multi_Store_Cache_Manager::clear_store_cache('https://store1.com'));
    }

    public function test_clear_store_cache_reports_failure_when_generation_cannot_be_persisted(): void
    {
        Functions\expect('update_option')->once()->andReturn(false);
        $this->assertFalse(WC_Multi_Store_Cache_Manager::clear_store_cache('https://store1.com'));
    }

    public function test_distinct_store_urls_skus_and_part_boundaries_do_not_share_cache_keys(): void
    {
        $method = new ReflectionMethod(WC_Multi_Store_Cache_Manager::class, 'build_cache_key');
        $keys = [];
        foreach ([
            ['https://shop.test', 'AB-1', 'sku'],
            ['https://shop.test', 'AB.1', 'sku'],
            ['https://shop.test', 'ab-1', 'sku'],
            ['https://shop.test', 'AB/1', 'sku'],
            ['https://shop.test/a.b', 'AB-1', 'sku'],
            ['https://shop.test/ab', 'AB-1', 'sku'],
            ['https://shop.test', 'AB_1', 'sku'],
            ['https://shop.test_AB', '1', 'sku'],
        ] as $parts) {
            $keys[] = $method->invoke(null, 'remote_product', $parts);
        }
        $this->assertCount(count($keys), array_unique($keys));
    }

    public function test_empty_store_does_not_clear_every_stores_cache(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->shouldReceive('query')->never();
        $this->assertFalse(WC_Multi_Store_Cache_Manager::clear_store_cache(''));
    }

    // ── update_remote_product_after_sync ──────────────────────────

    public function test_update_remote_product_after_sync_success(): void
    {
        $product_data = ['id' => 123, 'name' => 'Updated Product', 'price' => '19.99'];

        Functions\expect('set_transient')
            ->once()
            ->with(
                \Mockery::type('string'),
                $product_data,
                WC_Multi_Store_Cache_Manager::REMOTE_PRODUCT_EXPIRATION
            )
            ->andReturn(true);

        $result = WC_Multi_Store_Cache_Manager::update_remote_product_after_sync(
            'https://store.com',
            'SKU-001',
            'sku',
            $product_data
        );

        $this->assertTrue($result);
    }

    public function test_update_remote_product_after_sync_empty_search_value(): void
    {
        $result = WC_Multi_Store_Cache_Manager::update_remote_product_after_sync(
            'https://store.com',
            '',
            'sku',
            ['id' => 123]
        );

        $this->assertFalse($result);
    }

    public function test_update_remote_product_after_sync_empty_product_data(): void
    {
        $result = WC_Multi_Store_Cache_Manager::update_remote_product_after_sync(
            'https://store.com',
            'SKU-001',
            'sku',
            []
        );

        $this->assertFalse($result);
    }

    // ── set_taxonomy_terms sorting ───────────────────────────────

    public function test_set_taxonomy_terms_sorts_ids_for_consistent_key(): void
    {
        $terms_data = [['term_id' => 1, 'name' => 'Cat A'], ['term_id' => 2, 'name' => 'Cat B']];

        // Both calls should produce the same cache key regardless of ID order
        $keys = [];
        Functions\when('set_transient')->alias(function ($key, $data, $exp) use (&$keys) {
            $keys[] = $key;
            return true;
        });

        WC_Multi_Store_Cache_Manager::set_taxonomy_terms('product_cat', [3, 1, 2], $terms_data);
        WC_Multi_Store_Cache_Manager::set_taxonomy_terms('product_cat', [2, 3, 1], $terms_data);

        $this->assertEquals($keys[0], $keys[1], 'Cache keys should be identical regardless of term ID order');
    }

    public function test_get_taxonomy_terms_sorts_ids_for_consistent_lookup(): void
    {
        $cached_terms = [['term_id' => 5, 'name' => 'Tag']];

        $keys = [];
        Functions\when('get_transient')->alias(function ($key) use (&$keys, $cached_terms) {
            $keys[] = $key;
            return $cached_terms;
        });

        WC_Multi_Store_Cache_Manager::get_taxonomy_terms('product_tag', [5, 3, 1]);
        WC_Multi_Store_Cache_Manager::get_taxonomy_terms('product_tag', [1, 3, 5]);

        $this->assertEquals($keys[0], $keys[1], 'Lookup keys should match regardless of term ID order');
    }

    // ── cache key consistency ────────────────────────────────────

    public function test_same_inputs_produce_same_cache_key(): void
    {
        $reflection = new ReflectionClass('WC_Multi_Store_Cache_Manager');
        $method = $reflection->getMethod('build_cache_key');

        $key1 = $method->invoke(null, 'remote_product', ['https://store.com', 'SKU-001', 'sku']);
        $key2 = $method->invoke(null, 'remote_product', ['https://store.com', 'SKU-001', 'sku']);

        $this->assertEquals($key1, $key2);
    }

    public function test_different_match_types_produce_different_keys(): void
    {
        $reflection = new ReflectionClass('WC_Multi_Store_Cache_Manager');
        $method = $reflection->getMethod('build_cache_key');

        $key_sku = $method->invoke(null, 'remote_product', ['https://store.com', 'test-product', 'sku']);
        $key_slug = $method->invoke(null, 'remote_product', ['https://store.com', 'test-product', 'slug']);

        $this->assertNotEquals($key_sku, $key_slug);
    }

    public function test_different_stores_produce_different_keys(): void
    {
        $reflection = new ReflectionClass('WC_Multi_Store_Cache_Manager');
        $method = $reflection->getMethod('build_cache_key');

        $key1 = $method->invoke(null, 'remote_product', ['https://store1.com', 'SKU-001', 'sku']);
        $key2 = $method->invoke(null, 'remote_product', ['https://store2.com', 'SKU-001', 'sku']);

        $this->assertNotEquals($key1, $key2);
    }

    // ── get_remote_product cache miss ────────────────────────────

    public function test_get_remote_product_returns_false_when_not_cached(): void
    {
        Functions\expect('get_transient')
            ->once()
            ->andReturn(false);

        $result = WC_Multi_Store_Cache_Manager::get_remote_product('https://store.com', 'SKU-999', 'sku');

        $this->assertFalse($result);
    }

    // ── set_product_not_found and negative cache flow ────────────

    public function test_negative_cache_full_flow(): void
    {
        // First: set product as not found
        Functions\expect('set_transient')
            ->once()
            ->with(
                \Mockery::type('string'),
                WC_Multi_Store_Cache_Manager::NOT_FOUND_MARKER,
                WC_Multi_Store_Cache_Manager::NEGATIVE_CACHE_EXPIRATION
            )
            ->andReturn(true);

        $set_result = WC_Multi_Store_Cache_Manager::set_product_not_found('https://store.com', 'MISSING-SKU', 'sku');
        $this->assertTrue($set_result);

        // Then: check that get_remote_product returns null for NOT_FOUND_MARKER
        Functions\expect('get_transient')
            ->once()
            ->andReturn(WC_Multi_Store_Cache_Manager::NOT_FOUND_MARKER);

        $get_result = WC_Multi_Store_Cache_Manager::get_remote_product('https://store.com', 'MISSING-SKU', 'sku');
        $this->assertNull($get_result);
    }

    // ── remote variations ────────────────────────────────────────

    public function test_set_remote_variations_uses_product_expiration(): void
    {
        $variations = [
            ['id' => 10, 'sku' => 'VAR-S'],
            ['id' => 11, 'sku' => 'VAR-M'],
            ['id' => 12, 'sku' => 'VAR-L'],
        ];

        Functions\expect('set_transient')
            ->once()
            ->with(
                \Mockery::type('string'),
                $variations,
                WC_Multi_Store_Cache_Manager::REMOTE_PRODUCT_EXPIRATION
            )
            ->andReturn(true);

        $result = WC_Multi_Store_Cache_Manager::set_remote_variations('https://store.com', 500, $variations);

        $this->assertTrue($result);
    }

    public function test_get_remote_variations_returns_false_when_not_cached(): void
    {
        Functions\expect('get_transient')
            ->once()
            ->andReturn(false);

        $result = WC_Multi_Store_Cache_Manager::get_remote_variations('https://store.com', 999);

        $this->assertFalse($result);
    }

    public function test_get_remote_variations_coerces_null_to_false(): void
    {
        Functions\expect('get_transient')
            ->once()
            ->andReturn(null);

        $result = WC_Multi_Store_Cache_Manager::get_remote_variations('https://store.com', 999);

        $this->assertFalse($result);
    }

    public function test_remote_variations_cache_rejects_invalid_values_and_preserves_arrays(): void
    {
        foreach ([null, false, true, '', 'corrupt', 123, new \stdClass(), [], [['id' => 10]]] as $cached) {
            Functions\when('get_transient')->justReturn($cached);
            $this->assertSame(
                is_array($cached) ? $cached : false,
                WC_Multi_Store_Cache_Manager::get_remote_variations('https://store.com', 999)
            );
        }
    }

    public function test_set_remote_variations_null_deletes_the_cache(): void
    {
        Functions\expect('set_transient')->never();
        Functions\expect('delete_transient')->once()
            ->with((new ReflectionMethod(WC_Multi_Store_Cache_Manager::class, 'build_cache_key'))->invoke(null, 'remote_variations', ['https://store.com', 999]))
            ->andReturn(true);

        $this->assertTrue(WC_Multi_Store_Cache_Manager::set_remote_variations('https://store.com', 999, null));
    }

    public function test_invalid_cache_values_are_misses_and_valid_empty_arrays_are_preserved(): void {
        foreach ([null, false, true, '', 'corrupt', 123, new stdClass(), [], [['id' => 10]]] as $cached) {
            Functions\when('get_transient')->justReturn($cached);
            $expected = is_array($cached) ? $cached : false;
            $this->assertSame($expected, WC_Multi_Store_Cache_Manager::get_remote_product('https://store.test', 'SKU', 'sku'));
            $this->assertSame($expected, WC_Multi_Store_Cache_Manager::get_remote_terms('https://store.test', 'categories'));
            $this->assertSame($expected, WC_Multi_Store_Cache_Manager::get_taxonomy_terms('product_cat', [1]));
        }
        Functions\when('get_transient')->justReturn(WC_Multi_Store_Cache_Manager::NOT_FOUND_MARKER);
        $this->assertNull(WC_Multi_Store_Cache_Manager::get_remote_product('https://store.test', 'SKU', 'sku'));
    }
}
