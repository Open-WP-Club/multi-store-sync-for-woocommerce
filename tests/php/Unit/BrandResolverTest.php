<?php
/**
 * Brands are matched on the remote store by slug, and created there when
 * category auto-create is on.
 */

use Brain\Monkey\Functions;

if (!class_exists('WP_Term')) {
    class WP_Term {
        public int $term_id = 0;
        public string $name = '';
        public string $slug = '';
        public string $description = '';
        public int $parent = 0;
    }
}

class BrandResolverTest extends WC_Multi_Store_TestCase
{
    use WC_Multi_Store_Mocks_Product_Fields;

    private const STORE = 'https://store1.com';

    private WC_Multi_Store_Brand_Resolver $resolver;

    /** @var list<array{string, string, array}> */
    private array $calls = [];

    /** @var array<int, WP_Term> */
    private array $terms = [];

    protected function setUp(): void
    {
        parent::setUp();
        Functions\when('get_option')->justReturn([]);
        $this->resolver = new WC_Multi_Store_Brand_Resolver();
        Functions\when('taxonomy_exists')->alias(fn($t) => $t === 'product_brand');
        Functions\when('get_term')->alias(fn($id) => $this->terms[$id] ?? null);
    }

    private function term(int $id, string $name, string $slug, int $parent = 0): WP_Term
    {
        $term = new WP_Term();
        $term->term_id = $id;
        $term->name = $name;
        $term->slug = $slug;
        $term->parent = $parent;
        return $this->terms[$id] = $term;
    }

    /**
     * @param list<WP_Term> $brands
     */
    private function product(array $brands): \Mockery\MockInterface
    {
        Functions\when('wp_get_post_terms')->justReturn($brands);
        $product = \Mockery::mock('WC_Product');
        $this->allowFullProductFields($product);
        $product->shouldReceive('get_id')->andReturn(1);
        $product->shouldReceive('get_sku')->andReturn('MUG');
        return $product;
    }

    private function api(array|\WP_Error $remote, int $next_id = 900): \Mockery\MockInterface
    {
        $api = \Mockery::mock('WC_Multi_Store_API_Client');
        $api->shouldReceive('get')->andReturnUsing(function ($endpoint, $params) use ($remote) {
            $this->calls[] = ['GET', $endpoint, $params];
            return $remote instanceof \WP_Error ? $remote : array_slice($remote, ($params['page'] - 1) * 100, 100);
        });
        $api->shouldReceive('post')->andReturnUsing(function ($endpoint, $data) use (&$next_id) {
            $this->calls[] = ['POST', $endpoint, $data];
            return ['id' => $next_id++, 'slug' => $data['slug']];
        });
        return $api;
    }

    public function test_brands_are_matched_by_slug(): void
    {
        $product = $this->product([$this->term(3, 'Acme', 'acme')]);
        $api = $this->api([['id' => 41, 'slug' => 'other'], ['id' => 42, 'slug' => 'acme']]);

        $this->assertSame([['id' => 42]], $this->resolver->resolve($api, $product, self::STORE, true));
        $this->assertSame('products/brands', $this->calls[0][1]);
    }

    public function test_cyrillic_slugs_match_encoded_or_not(): void
    {
        $product = $this->product([$this->term(3, 'Пирин', rawurlencode('пирин'))]);
        $api = $this->api([['id' => 42, 'slug' => 'пирин']]);

        $this->assertSame([['id' => 42]], $this->resolver->resolve($api, $product, self::STORE, true));
    }

    public function test_a_missing_brand_is_created_after_its_parent(): void
    {
        $this->term(2, 'Acme Group', 'acme-group');
        $product = $this->product([$this->term(3, 'Acme', 'acme', 2)]);
        $api = $this->api([]);

        $result = $this->resolver->resolve($api, $product, self::STORE, true);

        $posts = array_values(array_filter($this->calls, fn($c) => $c[0] === 'POST'));
        $this->assertSame('acme-group', $posts[0][2]['slug']);
        $this->assertSame(['name' => 'Acme', 'slug' => 'acme', 'description' => '', 'parent' => 900], $posts[1][2]);
        $this->assertSame([['id' => 901]], $result);
    }

    public function test_created_brands_are_reused(): void
    {
        $api = $this->api([]);
        $this->resolver->resolve($api, $this->product([$this->term(3, 'Acme', 'acme')]), self::STORE, true);
        $this->resolver->resolve($api, $this->product([$this->term(3, 'Acme', 'acme')]), self::STORE, true);

        $this->assertCount(1, array_filter($this->calls, fn($c) => $c[0] === 'POST'));
        $this->assertCount(1, array_filter($this->calls, fn($c) => $c[0] === 'GET'));
    }

    public function test_without_auto_create_missing_brands_are_left_out(): void
    {
        $product = $this->product([$this->term(3, 'Acme', 'acme'), $this->term(4, 'Bolt', 'bolt')]);
        $api = $this->api([['id' => 44, 'slug' => 'bolt']]);

        $this->assertSame([['id' => 44]], $this->resolver->resolve($api, $product, self::STORE, false));
        $this->assertEmpty(array_filter($this->calls, fn($c) => $c[0] === 'POST'));
    }

    public function test_when_no_brand_can_be_matched_the_remote_brands_are_left_alone(): void
    {
        $product = $this->product([$this->term(3, 'Acme', 'acme')]);

        $this->assertNull($this->resolver->resolve($this->api([]), $product, self::STORE, false));
    }

    public function test_a_product_without_brands_clears_the_remote_brands(): void
    {
        // WooCommerce ignores an empty list; brand ID 0 sets no brands.
        $this->assertSame([['id' => 0]], $this->resolver->resolve($this->api([]), $this->product([]), self::STORE, true));
    }

    public function test_no_brands_are_sent_when_the_main_store_has_none(): void
    {
        Functions\when('taxonomy_exists')->justReturn(false);
        $api = \Mockery::mock('WC_Multi_Store_API_Client');
        $api->shouldNotReceive('get');

        $this->assertNull($this->resolver->resolve($api, $this->product([]), self::STORE, true));
    }

    public function test_no_brands_are_sent_when_the_remote_store_has_none(): void
    {
        $api = $this->api(new \WP_Error('not_found', 'No route', ['status' => 404, 'wc_code' => 'rest_no_route']));

        $this->assertNull($this->resolver->resolve($api, $this->product([$this->term(3, 'Acme', 'acme')]), self::STORE, true));
        $this->assertNull($this->resolver->resolve($api, $this->product([$this->term(3, 'Acme', 'acme')]), self::STORE, true));
        $this->assertCount(1, $this->calls, 'A store without brands is asked once');
    }

    public function test_other_errors_are_returned(): void
    {
        $api = $this->api(new \WP_Error('server_error', 'Down', ['status' => 500]));

        $this->assertInstanceOf(\WP_Error::class, $this->resolver->resolve($api, $this->product([$this->term(3, 'Acme', 'acme')]), self::STORE, true));
    }
}
