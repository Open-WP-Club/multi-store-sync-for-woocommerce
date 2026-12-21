<?php
/**
 * Unit tests for WC_Multi_Store_Variation_Synchronizer
 */

use Brain\Monkey;
use Brain\Monkey\Functions;

class VariationSynchronizerTest extends WC_Multi_Store_TestCase
{
    private WC_Multi_Store_Variation_Synchronizer $synchronizer;

    protected function setUp(): void
    {
        parent::setUp();

        Functions\when('get_option')->justReturn([]);
        Functions\when('get_transient')->justReturn(false);
        Functions\when('set_transient')->justReturn(true);
        Functions\when('delete_transient')->justReturn(true);
        Functions\when('do_action')->justReturn(null);
        Functions\when('current_time')->justReturn('2024-01-15 10:00:00');

        $extractor = \Mockery::mock('WC_Multi_Store_Product_Extractor');
        $transformer = \Mockery::mock('WC_Multi_Store_Product_Transformer');

        $this->synchronizer = new WC_Multi_Store_Variation_Synchronizer($extractor, $transformer);
    }

    // ─── Class structure ───────────────────────────

    public function test_class_exists(): void
    {
        $this->assertTrue(class_exists('WC_Multi_Store_Variation_Synchronizer'));
    }

    public function test_has_sync_variations_method(): void
    {
        $this->assertTrue(method_exists(WC_Multi_Store_Variation_Synchronizer::class, 'sync_variations'));
    }

    public function test_has_find_remote_parent_id_method(): void
    {
        $this->assertTrue(method_exists(WC_Multi_Store_Variation_Synchronizer::class, 'find_remote_parent_id'));
    }

    // ─── sync_variations: non-variable product ─────

    public function test_sync_variations_returns_zero_for_simple_product(): void
    {
        $product = \Mockery::mock('WC_Product');
        $product->shouldReceive('is_type')->with('variable')->andReturn(false);

        $api = \Mockery::mock('WC_Multi_Store_API_Client');

        $result = $this->synchronizer->sync_variations($product, 100, $api);

        $this->assertEquals(0, $result);
    }

    // ─── sync_variations: variable with no children ─

    public function test_sync_variations_returns_zero_when_no_children(): void
    {
        $product = \Mockery::mock('WC_Product');
        $product->shouldReceive('is_type')->with('variable')->andReturn(true);
        $product->shouldReceive('get_children')->andReturn([]);

        $api = \Mockery::mock('WC_Multi_Store_API_Client');

        $result = $this->synchronizer->sync_variations($product, 100, $api);

        $this->assertEquals(0, $result);
    }

    // ─── sync_variations: cached variations ────────

    // ─── sync_variations: API fetch (no cache) ──────

    public function test_sync_variations_fetches_and_batches(): void
    {
        // These are real static methods on loaded classes - mock underlying WP functions
        // CacheManager uses get_transient internally
        Functions\when('get_transient')->justReturn(false); // cache miss
        Functions\when('set_transient')->justReturn(true);

        // ImageProxy::is_enabled uses Settings::get which uses get_option
        Functions\when('get_option')->alias(function ($key, $default = false) {
            if ($key === 'wc_multi_store_sync_settings') {
                return ['image_proxy_enabled' => false, 'delete_orphan_variations' => false];
            }
            return $default;
        });

        $variation = \Mockery::mock('WC_Product_Variation');
        $variation->shouldReceive('get_sku')->andReturn('NEW-VAR');
        $variation->shouldReceive('get_image_id')->andReturn(0);

        Functions\when('wc_get_product')->alias(fn($id) => $variation);

        $extractor = \Mockery::mock('WC_Multi_Store_Product_Extractor');
        $extractor->shouldReceive('build_variation_data')
            ->andReturn(['sku' => 'NEW-VAR', 'regular_price' => '19.99']);

        $transformer = \Mockery::mock('WC_Multi_Store_Product_Transformer');

        $synchronizer = new WC_Multi_Store_Variation_Synchronizer($extractor, $transformer);

        $product = \Mockery::mock('WC_Product');
        $product->shouldReceive('is_type')->with('variable')->andReturn(true);
        $product->shouldReceive('get_children')->andReturn([20]);

        $api = \Mockery::mock('WC_Multi_Store_API_Client');
        // Remote has no variations
        $api->shouldReceive('get_product_variations')
            ->once()
            ->andReturn([]);
        // Should batch create
        $api->shouldReceive('batch_product_variations')
            ->once()
            ->with(100, \Mockery::on(fn($data) => isset($data['create']) && count($data['create']) === 1))
            ->andReturn(['create' => [['id' => 600]]]);

        $result = $synchronizer->sync_variations($product, 100, $api, 'https://store.com');

        // 1 for get_product_variations + 1 for batch = 2
        $this->assertEquals(2, $result);
    }

    private function imageSyncScenario(array $imageIds): array
    {
        WC_Multi_Store_Settings::clear_static_cache();
        Functions\when('get_option')->alias(static fn ($key, $default = false) =>
            $key === 'wc_multi_store_sync_settings' ? ['image_proxy_enabled' => true] : $default
        );
        Functions\when('get_post_mime_type')->justReturn('image/png');
        Functions\when('get_attached_file')->justReturn(false);
        Functions\when('wp_get_attachment_url')->alias(static fn ($id) => "https://images.example/image-{$id}.png");

        $variations = [];
        foreach ($imageIds as $variationId => $imageId) {
            $variation = \Mockery::mock('WC_Product_Variation');
            $variation->shouldReceive('get_sku')->andReturn("VAR-{$variationId}");
            $variation->shouldReceive('get_image_id')->andReturn($imageId);
            $variations[$variationId] = $variation;
        }
        Functions\when('wc_get_product')->alias(static fn ($id) => $variations[$id]);
        $extractor = \Mockery::mock('WC_Multi_Store_Product_Extractor');
        $extractor->shouldReceive('build_variation_data')->andReturnUsing(static fn ($variation) => [
            'sku' => $variation->get_sku(),
            'image' => ['src' => 'https://images.example/variation.png'],
        ]);
        $synchronizer = new WC_Multi_Store_Variation_Synchronizer($extractor, \Mockery::mock('WC_Multi_Store_Product_Transformer'));
        $product = \Mockery::mock('WC_Product');
        $product->shouldReceive('is_type')->with('variable')->andReturn(true);
        $product->shouldReceive('get_children')->andReturn(array_keys($imageIds));

        return [$synchronizer, $product];
    }

    public function test_shared_variation_images_upload_once_per_store_and_keep_each_variation(): void
    {
        [$synchronizer, $product] = $this->imageSyncScenario([20 => 7, 21 => 7, 22 => 8]);

        foreach (['https://one.example' => 100, 'https://two.example' => 200] as $store => $parentId) {
            $api = \Mockery::mock('WC_Multi_Store_API_Client');
            $api->shouldReceive('get_product_variations')->once()->with($parentId)->andReturn([
                ['id' => $parentId + 3, 'sku' => 'VAR-21'],
            ]);
            foreach ([7, 8] as $imageId) {
                $api->shouldReceive('upload_image')->once()
                    ->with(\Mockery::on(static fn ($image) => $image['filename'] === "image-{$imageId}.png"))
                    ->andReturn(['id' => $parentId + $imageId]);
            }
            $api->shouldReceive('batch_product_variations')->once()->with(
                $parentId,
                \Mockery::on(static fn ($batch) =>
                    array_column($batch['create'], 'sku') === ['VAR-20', 'VAR-22']
                    && array_column(array_column($batch['create'], 'image'), 'id') === [$parentId + 7, $parentId + 8]
                    && $batch['update'] === [['sku' => 'VAR-21', 'image' => ['id' => $parentId + 7], 'id' => $parentId + 3]]
                )
            )->andReturn([
                'create' => [
                    ['id' => $parentId + 1, 'image' => ['id' => $parentId + 7]],
                    ['id' => $parentId + 2, 'image' => ['id' => $parentId + 8]],
                ],
                'update' => [['id' => $parentId + 3, 'image' => ['id' => $parentId + 7]]],
            ]);

            $this->assertSame(4, $synchronizer->sync_variations($product, $parentId, $api, $store));
        }
    }

    public static function invalidVariationImageUploads(): array
    {
        return [
            'API error' => [new WP_Error('upload_failed', 'Unavailable'), 'Variation image upload failed: Unavailable'],
            'invalid attachment ID' => [['id' => -5], 'Variation image upload returned no attachment ID'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidVariationImageUploads')]
    public function test_variation_upload_failure_stops_the_batch_and_next_run_retries(array|WP_Error $failure, string $message): void
    {
        [$synchronizer, $product] = $this->imageSyncScenario([20 => 7, 21 => 7]);
        $api = \Mockery::mock('WC_Multi_Store_API_Client');
        $api->shouldReceive('get_product_variations')->twice()->with(100)->andReturn([]);
        $api->shouldReceive('upload_image')->twice()->andReturn(
            $failure,
            ['id' => 107]
        );
        $api->shouldReceive('batch_product_variations')->once()->with(
            100,
            \Mockery::on(static fn ($batch) => array_column(array_column($batch['create'], 'image'), 'id') === [107, 107])
        )->andReturn(['create' => [
            ['id' => 201, 'image' => ['id' => 107]],
            ['id' => 202, 'image' => ['id' => 107]],
        ]]);

        try {
            $synchronizer->sync_variations($product, 100, $api, 'https://one.example');
            $this->fail('A failed upload must stop the variation batch.');
        } catch (\RuntimeException $error) {
            $this->assertSame($message, $error->getMessage());
        }

        $this->assertSame(3, $synchronizer->sync_variations($product, 100, $api, 'https://one.example'));
    }

    // ─── sync_variations: light syncs (quantity/price_quantity/price_quantity_categories) ──────

    private function mockLightSyncScenario(array $localOverrides = [], array $remoteOverrides = []): array {
        Functions\when('get_transient')->justReturn(false);
        Functions\when('set_transient')->justReturn(true);
        Functions\when('get_option')->alias(function ($key, $default = false) {
            if ($key === 'wc_multi_store_sync_settings') {
                return ['image_proxy_enabled' => false, 'delete_orphan_variations' => false];
            }
            return $default;
        });

        $variation = \Mockery::mock('WC_Product_Variation');
        $variation->shouldReceive('get_sku')->andReturn('VAR-1');
        $variation->shouldReceive('get_image_id')->andReturn(0);
        Functions\when('wc_get_product')->alias(fn($id) => $variation);

        $local = array_merge([
            'sku' => 'VAR-1',
            'regular_price' => '19.99',
            'sale_price' => '',
            'manage_stock' => true,
            'stock_quantity' => 5,
            'stock_status' => 'instock',
        ], $localOverrides);

        $extractor = \Mockery::mock('WC_Multi_Store_Product_Extractor');
        $extractor->shouldReceive('build_variation_data')->andReturn($local);

        $transformer = \Mockery::mock('WC_Multi_Store_Product_Transformer');
        $synchronizer = new WC_Multi_Store_Variation_Synchronizer($extractor, $transformer);

        $product = \Mockery::mock('WC_Product');
        $product->shouldReceive('is_type')->with('variable')->andReturn(true);
        $product->shouldReceive('get_children')->andReturn([20]);

        $remote = array_merge([
            'id' => 700,
            'sku' => 'VAR-1',
            'regular_price' => '19.99',
            'sale_price' => '',
            'manage_stock' => true,
            'stock_quantity' => 5,
            'stock_status' => 'instock',
        ], $remoteOverrides);

        return [$synchronizer, $product, $remote];
    }

    public function test_sync_variations_skips_update_when_light_sync_data_unchanged(): void
    {
        [$synchronizer, $product, $remote] = $this->mockLightSyncScenario();

        $api = \Mockery::mock('WC_Multi_Store_API_Client');
        $api->shouldReceive('get_product_variations')->once()->andReturn([$remote]);
        $api->shouldNotReceive('batch_product_variations');

        $result = $synchronizer->sync_variations($product, 100, $api, 'https://store.com', [], 'price_quantity');

        $this->assertEquals(1, $result, 'Only the get_product_variations call — no update sent when nothing changed');
    }

    public function test_sync_variations_updates_when_light_sync_stock_changed(): void
    {
        [$synchronizer, $product, $remote] = $this->mockLightSyncScenario(
            localOverrides: ['stock_quantity' => 8],
            remoteOverrides: ['stock_quantity' => 5]
        );

        $api = \Mockery::mock('WC_Multi_Store_API_Client');
        $api->shouldReceive('get_product_variations')->once()->andReturn([$remote]);
        $api->shouldReceive('batch_product_variations')
            ->once()
            ->with(100, \Mockery::on(fn($data) => isset($data['update']) && count($data['update']) === 1))
            ->andReturn(['update' => [['id' => 700]]]);

        $result = $synchronizer->sync_variations($product, 100, $api, 'https://store.com', [], 'price_quantity');

        $this->assertEquals(2, $result);
    }

    public function test_sync_variations_full_product_always_updates_even_when_unchanged(): void
    {
        [$synchronizer, $product, $remote] = $this->mockLightSyncScenario();

        $api = \Mockery::mock('WC_Multi_Store_API_Client');
        $api->shouldReceive('get_product_variations')->once()->andReturn([$remote]);
        $api->shouldReceive('batch_product_variations')
            ->once()
            ->with(100, \Mockery::on(fn($data) => isset($data['update']) && count($data['update']) === 1))
            ->andReturn(['update' => [['id' => 700]]]);

        // Default sync_type ('full_product') must NOT gain a skip-when-unchanged
        // optimization — that's out of scope and would change existing,
        // already-relied-upon behavior.
        $result = $synchronizer->sync_variations($product, 100, $api, 'https://store.com');

        $this->assertEquals(2, $result);
    }


    // ─── find_remote_parent_id ─────────────────────

    public function test_find_remote_parent_id_by_sku(): void
    {
        $parent = \Mockery::mock('WC_Product');
        $parent->shouldReceive('get_sku')->andReturn('PARENT-SKU');

        $api = \Mockery::mock('WC_Multi_Store_API_Client');
        $api->shouldReceive('get_products')
            ->once()
            ->with('PARENT-SKU', 'sku')
            ->andReturn([['id' => 999, 'name' => 'Parent Product']]);

        $result = $this->synchronizer->find_remote_parent_id($api, $parent, 'sku');

        $this->assertEquals(999, $result);
    }

    public function test_find_remote_parent_id_by_slug(): void
    {
        $parent = \Mockery::mock('WC_Product');
        $parent->shouldReceive('get_slug')->andReturn('my-product');

        $api = \Mockery::mock('WC_Multi_Store_API_Client');
        $api->shouldReceive('get_products')
            ->once()
            ->with('my-product', 'slug')
            ->andReturn([['id' => 500]]);

        $result = $this->synchronizer->find_remote_parent_id($api, $parent, 'slug');

        $this->assertEquals(500, $result);
    }

    public function test_find_remote_parent_id_returns_null_when_empty_sku(): void
    {
        $parent = \Mockery::mock('WC_Product');
        $parent->shouldReceive('get_sku')->andReturn('');

        $api = \Mockery::mock('WC_Multi_Store_API_Client');

        $result = $this->synchronizer->find_remote_parent_id($api, $parent, 'sku');

        $this->assertNull($result);
    }

    public function test_find_remote_parent_id_returns_null_when_not_found(): void
    {
        $parent = \Mockery::mock('WC_Product');
        $parent->shouldReceive('get_sku')->andReturn('MISSING');

        $api = \Mockery::mock('WC_Multi_Store_API_Client');
        $api->shouldReceive('get_products')
            ->once()
            ->andReturn([]);

        $result = $this->synchronizer->find_remote_parent_id($api, $parent, 'sku');

        $this->assertNull($result);
    }

    public function test_find_remote_parent_id_returns_null_on_api_error(): void
    {
        $parent = \Mockery::mock('WC_Product');
        $parent->shouldReceive('get_sku')->andReturn('ERR-SKU');

        $api = \Mockery::mock('WC_Multi_Store_API_Client');
        $api->shouldReceive('get_products')
            ->once()
            ->andReturn(new \WP_Error('api_error', 'Timeout'));

        $result = $this->synchronizer->find_remote_parent_id($api, $parent, 'sku');

        $this->assertNull($result);
    }

    // ─── Constructor ───────────────────────────────

    public function test_constructor_accepts_null_dependencies(): void
    {
        // Should not throw - creates default instances
        $sync = new WC_Multi_Store_Variation_Synchronizer();

        $this->assertInstanceOf(WC_Multi_Store_Variation_Synchronizer::class, $sync);
    }

    public function test_constructor_accepts_custom_dependencies(): void
    {
        $extractor = \Mockery::mock('WC_Multi_Store_Product_Extractor');
        $transformer = \Mockery::mock('WC_Multi_Store_Product_Transformer');

        $sync = new WC_Multi_Store_Variation_Synchronizer($extractor, $transformer);

        $this->assertInstanceOf(WC_Multi_Store_Variation_Synchronizer::class, $sync);
    }
    public function test_remote_variation_read_error_aborts_before_any_writes(): void
    {
        $product = \Mockery::mock('WC_Product');
        $product->shouldReceive('is_type')->with('variable')->andReturn(true);
        $product->shouldReceive('get_children')->andReturn([1]);
        $api = \Mockery::mock('WC_Multi_Store_API_Client');
        $api->shouldReceive('get_product_variations')->once()->with(100)->andReturn(new WP_Error('offline', 'Remote offline'));
        $api->shouldNotReceive('batch_product_variations');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Remote offline');
        $this->synchronizer->sync_variations($product, 100, $api, 'https://store1.com');
    }

    public function test_missing_or_wrong_variation_batch_results_abort_sync(): void
    {
        foreach ([[], ['update' => []], ['update' => [['id' => 999]]], ['update' => [['id' => 0]]], ['update' => ['bad']], ['update' => [['id' => 700], ['id' => 701]]]] as $response) {
            [$synchronizer, $product, $remote] = $this->mockLightSyncScenario(['stock_quantity' => 58]);
            $api = \Mockery::mock('WC_Multi_Store_API_Client');
            $api->shouldReceive('get_product_variations')->once()->andReturn([$remote]);
            $api->shouldReceive('batch_product_variations')->once()->andReturn($response);
            try {
                $synchronizer->sync_variations($product, 100, $api, 'https://store.com', [], 'quantity');
                $this->fail('Malformed variation batch must not report success');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('batch response', $e->getMessage());
            }
        }
    }

    public function test_batch_create_and_delete_results_require_valid_matching_ids(): void
    {
        $validate = new \ReflectionMethod($this->synchronizer, 'validate_batch_response');
        foreach ([
            [['create' => [['sku' => 'NEW']]], ['create' => [[]]]],
            [['create' => [['sku' => 'NEW']]], ['create' => [['id' => '1bad']]]],
            [['delete' => [7]], ['delete' => [['id' => 8]]]],
            [['delete' => [7]], []],
        ] as [$sent, $response]) {
            try {
                $validate->invoke($this->synchronizer, $sent, $response);
                $this->fail('Invalid variation batch result must be rejected');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('batch response', $e->getMessage());
            }
        }
        $validate->invoke($this->synchronizer,
            ['create' => [['sku' => 'NEW']], 'update' => [['id' => 5]], 'delete' => [7]],
            ['create' => [['id' => 9]], 'update' => [['id' => 5]], 'delete' => [['id' => 7]]]
        );
    }

    public function test_partial_variation_error_cannot_report_success(): void
    {
        $method = new \ReflectionMethod(WC_Multi_Store_Variation_Synchronizer::class, 'log_batch_partial_failures');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid variation');
        $method->invoke($this->synchronizer, ['update' => [
            ['id' => 1], ['id' => 2, 'error' => ['code' => 'invalid', 'message' => 'Invalid variation']],
        ]], 100);
    }

}
