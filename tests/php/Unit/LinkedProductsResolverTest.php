<?php
/**
 * Upsells, cross-sells and grouped products are matched on the remote store
 * by SKU. What cannot be matched is left out.
 */

use Brain\Monkey\Functions;

class LinkedProductsResolverTest extends WC_Multi_Store_TestCase
{
    use WC_Multi_Store_Mocks_Product_Fields;

    private const STORE = 'https://store1.com';

    private WC_Multi_Store_Linked_Products_Resolver $resolver;

    /** @var list<string> sku parameter of each remote lookup */
    private array $lookups = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->resolver = new WC_Multi_Store_Linked_Products_Resolver();
        Functions\when('get_option')->justReturn([]);
    }

    /**
     * @param array<int, string> $skus Local product ID => SKU
     */
    private function localProducts(array $skus): void
    {
        Functions\when('wc_get_product')->alias(function ($id) use ($skus) {
            if (!array_key_exists($id, $skus)) {
                return false;
            }
            $linked = \Mockery::mock('WC_Product');
            $linked->shouldReceive('get_sku')->andReturn($skus[$id]);
            return $linked;
        });
    }

    private function product(string $type, array $upsells = [], array $cross_sells = [], array $children = []): \Mockery\MockInterface
    {
        $product = \Mockery::mock('WC_Product');
        $this->allowFullProductFields($product);
        $product->shouldReceive('get_id')->andReturn(1);
        $product->shouldReceive('get_sku')->andReturn('MAIN');
        $product->shouldReceive('is_type')->andReturnUsing(fn($t) => $t === $type);
        $product->shouldReceive('get_upsell_ids')->with('edit')->andReturn($upsells);
        $product->shouldReceive('get_cross_sell_ids')->with('edit')->andReturn($cross_sells);
        $product->shouldReceive('get_children')->andReturn($children);

        return $product;
    }

    /**
     * @param array<string, list<int>>|\WP_Error $remote Remote IDs by SKU
     */
    private function api(array|\WP_Error $remote): \Mockery\MockInterface
    {
        $api = \Mockery::mock('WC_Multi_Store_API_Client');
        $api->shouldReceive('get_products')->andReturnUsing(function ($sku, $type, $params) use ($remote) {
            $this->assertSame('sku', $type);
            $this->assertSame(100, $params['per_page']);
            $this->lookups[] = $sku;
            if ($remote instanceof \WP_Error) {
                return $remote;
            }
            // Like WooCommerce, also match the whole parameter as one SKU.
            $asked = array_merge(explode(',', $sku), [$sku]);
            $found = [];
            foreach ($remote as $remote_sku => $ids) {
                if (in_array((string) $remote_sku, $asked, true) || in_array(strtoupper((string) $remote_sku), $asked, true)) {
                    foreach ($ids as $id) {
                        $found[] = ['id' => $id, 'sku' => (string) $remote_sku];
                    }
                }
            }
            return $found;
        });

        return $api;
    }

    public function test_upsells_and_cross_sells_are_matched_by_sku_in_one_lookup(): void
    {
        $this->localProducts([11 => 'CUP', 12 => 'SAUCER', 13 => 'SPOON']);
        $api = $this->api(['CUP' => [501], 'SAUCER' => [502], 'SPOON' => [503]]);

        $result = $this->resolver->resolve($api, $this->product('simple', [11, 12], [13, 11]), self::STORE);

        $this->assertSame(['upsell_ids' => [501, 502], 'cross_sell_ids' => [503, 501]], $result);
        $this->assertCount(1, $this->lookups);
        $this->assertSame('CUP,SAUCER,SPOON', $this->lookups[0]);
    }

    public function test_linked_products_missing_on_the_remote_store_are_left_out(): void
    {
        $this->localProducts([11 => 'CUP', 12 => 'SAUCER']);
        $api = $this->api(['CUP' => [501]]);

        $result = $this->resolver->resolve($api, $this->product('simple', [11, 12]), self::STORE);

        $this->assertSame([501], $result['upsell_ids']);
    }

    public function test_linked_products_without_an_sku_or_gone_locally_are_left_out(): void
    {
        $this->localProducts([11 => '', 12 => 'SAUCER']);
        $api = $this->api(['SAUCER' => [502]]);

        $result = $this->resolver->resolve($api, $this->product('simple', [11, 12, 99]), self::STORE);

        $this->assertSame([502], $result['upsell_ids']);
        $this->assertSame(['SAUCER'], $this->lookups);
    }

    public function test_no_linked_products_sends_empty_lists_without_asking_the_remote_store(): void
    {
        $api = \Mockery::mock('WC_Multi_Store_API_Client');
        $api->shouldReceive('get_products')->never();

        $result = $this->resolver->resolve($api, $this->product('simple'), self::STORE);

        $this->assertSame(['upsell_ids' => [], 'cross_sell_ids' => []], $result, 'Empty lists clear links removed locally');
    }

    public function test_grouped_product_sends_its_children_matched_by_sku(): void
    {
        $this->localProducts([21 => 'PLATE', 22 => 'BOWL']);
        $api = $this->api(['PLATE' => [601], 'BOWL' => [602]]);

        $result = $this->resolver->resolve($api, $this->product('grouped', [], [], [21, 22]), self::STORE);

        $this->assertSame([601, 602], $result['grouped_products']);
    }

    public function test_only_a_grouped_product_sends_grouped_products(): void
    {
        $result = $this->resolver->resolve($this->api([]), $this->product('variable'), self::STORE);

        $this->assertArrayNotHasKey('grouped_products', $result);
    }

    public function test_an_sku_shared_by_two_remote_products_is_left_out(): void
    {
        $this->localProducts([11 => 'CUP', 12 => 'SAUCER']);
        $api = $this->api(['CUP' => [501, 777], 'SAUCER' => [502]]);

        $result = $this->resolver->resolve($api, $this->product('simple', [11, 12]), self::STORE);

        $this->assertSame([502], $result['upsell_ids']);
    }

    public function test_only_an_exact_sku_match_counts(): void
    {
        $this->localProducts([11 => 'CUP']);
        // The remote store answers with "cup" for "CUP" (case-insensitive database match).
        $api = $this->api(['cup' => [501]]);

        $result = $this->resolver->resolve($api, $this->product('simple', [11]), self::STORE);

        $this->assertSame([], $result['upsell_ids']);
    }

    public function test_numeric_skus_are_matched(): void
    {
        $this->localProducts([11 => '1001']);
        $api = $this->api(['1001' => [501]]);

        $result = $this->resolver->resolve($api, $this->product('simple', [11]), self::STORE);

        $this->assertSame([501], $result['upsell_ids']);
    }

    public function test_an_sku_with_a_comma_is_looked_up_on_its_own(): void
    {
        $this->localProducts([11 => 'CUP', 12 => 'SET,4']);
        $api = $this->api(['CUP' => [501], 'SET,4' => [502]]);

        $result = $this->resolver->resolve($api, $this->product('simple', [11, 12]), self::STORE);

        $this->assertSame([501, 502], $result['upsell_ids']);
        $this->assertSame(['CUP', 'SET,4'], $this->lookups);
    }

    public function test_many_skus_are_looked_up_in_chunks(): void
    {
        $skus = [];
        $remote = [];
        for ($i = 1; $i <= 120; $i++) {
            $skus[100 + $i] = 'P' . $i;
            $remote['P' . $i] = [1000 + $i];
        }
        $this->localProducts($skus);

        $result = $this->resolver->resolve($this->api($remote), $this->product('simple', array_keys($skus)), self::STORE);

        $this->assertCount(120, $result['upsell_ids']);
        $this->assertCount(3, $this->lookups);
    }

    public function test_a_failed_lookup_returns_the_error(): void
    {
        $this->localProducts([11 => 'CUP']);
        $api = $this->api(new \WP_Error('http_error', 'Server unavailable'));

        $result = $this->resolver->resolve($api, $this->product('simple', [11]), self::STORE);

        $this->assertInstanceOf(\WP_Error::class, $result);
    }

    public function test_matches_are_reused_but_misses_are_asked_again(): void
    {
        $this->localProducts([11 => 'CUP', 12 => 'SAUCER']);
        $api = $this->api(['CUP' => [501]]);

        $this->resolver->resolve($api, $this->product('simple', [11, 12]), self::STORE);
        $this->resolver->resolve($api, $this->product('simple', [11, 12]), self::STORE);

        $this->assertSame(['CUP,SAUCER', 'SAUCER'], $this->lookups);
    }

    public function test_matches_are_kept_per_store(): void
    {
        $this->localProducts([11 => 'CUP']);
        $api = $this->api(['CUP' => [501]]);

        $this->resolver->resolve($api, $this->product('simple', [11]), self::STORE);
        $this->resolver->resolve($api, $this->product('simple', [11]), 'https://store2.com');

        $this->assertSame(['CUP', 'CUP'], $this->lookups);
    }
}
