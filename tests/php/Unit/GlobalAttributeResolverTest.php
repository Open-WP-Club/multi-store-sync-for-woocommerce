<?php
/**
 * Global attributes are sent with the remote store's attribute ID, so the
 * remote store keeps them global instead of saving custom attributes.
 */

use Brain\Monkey\Functions;

class GlobalAttributeResolverTest extends WC_Multi_Store_TestCase
{
    private const STORE = 'https://store1.com';

    private WC_Multi_Store_Global_Attribute_Resolver $resolver;

    /** @var list<array{string, string, array}> method, endpoint, data */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        Functions\when('get_option')->justReturn([]);
        $this->resolver = new WC_Multi_Store_Global_Attribute_Resolver();
        Functions\when('wc_attribute_taxonomy_slug')->alias(fn($s) => str_starts_with($s, 'pa_') ? substr($s, 3) : $s);
        Functions\when('wc_attribute_label')->alias(fn($t) => ['pa_color' => 'Color', 'pa_size' => 'Size'][$t] ?? $t);
        Functions\when('wc_get_attribute_taxonomies')->justReturn([
            (object) ['attribute_name' => 'size', 'attribute_label' => 'Size', 'attribute_type' => 'select', 'attribute_orderby' => 'menu_order', 'attribute_public' => 0],
        ]);
    }

    /**
     * @param list<array<string, mixed>> $remote Remote global attributes
     */
    private function api(array|\WP_Error $remote, array|\WP_Error|null $created = null): \Mockery\MockInterface
    {
        $api = \Mockery::mock('WC_Multi_Store_API_Client');
        $api->shouldReceive('get')->andReturnUsing(function ($endpoint, $params) use ($remote) {
            $this->calls[] = ['GET', $endpoint, $params];
            if ($remote instanceof \WP_Error) {
                return $remote;
            }
            return array_slice($remote, ($params['page'] - 1) * $params['per_page'], $params['per_page']);
        });
        $api->shouldReceive('post')->andReturnUsing(function ($endpoint, $data) use ($created) {
            $this->calls[] = ['POST', $endpoint, $data];
            return $created ?? new \WP_Error('unexpected', 'No create expected');
        });

        return $api;
    }

    private function colorPayload(): array
    {
        return [
            'attributes' => [
                ['name' => 'Color', 'position' => 0, 'visible' => true, 'variation' => true, 'options' => ['Red'], '_taxonomy' => 'pa_color'],
                ['name' => 'Material', 'position' => 1, 'visible' => true, 'variation' => false, 'options' => ['Clay']],
            ],
            'default_attributes' => [
                ['name' => 'Color', 'option' => 'Red', '_taxonomy' => 'pa_color'],
            ],
        ];
    }

    public function test_global_attributes_get_the_remote_id_matched_by_slug(): void
    {
        $api = $this->api([['id' => 7, 'name' => 'Colour', 'slug' => 'pa_color']]);

        $data = $this->resolver->resolve($api, self::STORE, $this->colorPayload());

        $this->assertSame(7, $data['attributes'][0]['id']);
        $this->assertSame(7, $data['default_attributes'][0]['id']);
        $this->assertArrayNotHasKey('id', $data['attributes'][1], 'Custom attributes stay custom');
        $this->assertArrayNotHasKey('_taxonomy', $data['attributes'][0], 'The hint never reaches the remote store');
        $this->assertArrayNotHasKey('_taxonomy', $data['default_attributes'][0]);
        $this->assertCount(1, $this->calls, 'The attribute list is fetched once');
    }

    public function test_variation_attributes_get_the_same_remote_id(): void
    {
        $api = $this->api([['id' => 7, 'name' => 'Color', 'slug' => 'pa_color']]);
        $this->resolver->resolve($api, self::STORE, $this->colorPayload());

        $variation = $this->resolver->resolve($api, self::STORE, [
            'sku' => 'MUG-RED',
            'attributes' => [['name' => 'Color', 'option' => 'Red', '_taxonomy' => 'pa_color']],
        ]);

        $this->assertSame(['name' => 'Color', 'option' => 'Red', 'id' => 7], $variation['attributes'][0]);
        $this->assertCount(1, $this->calls, 'The product and its variations share one lookup');
    }

    public function test_a_missing_global_attribute_is_created_like_the_local_one(): void
    {
        $api = $this->api([['id' => 7, 'name' => 'Color', 'slug' => 'pa_color']], ['id' => 9, 'name' => 'Size', 'slug' => 'pa_size']);

        $data = $this->resolver->resolve($api, self::STORE, [
            'attributes' => [['name' => 'Size', 'options' => ['L'], '_taxonomy' => 'pa_size']],
        ]);
        $again = $this->resolver->resolve($api, self::STORE, [
            'attributes' => [['name' => 'Size', 'options' => ['M'], '_taxonomy' => 'pa_size']],
        ]);

        $this->assertSame(9, $data['attributes'][0]['id']);
        $this->assertSame(9, $again['attributes'][0]['id']);
        $posts = array_values(array_filter($this->calls, fn($c) => $c[0] === 'POST'));
        $this->assertCount(1, $posts, 'Created once');
        $this->assertSame('products/attributes', $posts[0][1]);
        $this->assertSame(['name' => 'Size', 'slug' => 'size', 'type' => 'select', 'order_by' => 'menu_order', 'has_archives' => false], $posts[0][2]);
    }

    public function test_when_creating_fails_the_attribute_is_sent_as_before(): void
    {
        $api = $this->api([], new \WP_Error('forbidden', 'Not allowed'));

        $data = $this->resolver->resolve($api, self::STORE, [
            'attributes' => [['name' => 'Size', 'options' => ['L'], '_taxonomy' => 'pa_size']],
        ]);

        $this->assertSame([['name' => 'Size', 'options' => ['L']]], $data['attributes']);
    }

    public function test_a_renamed_attribute_is_matched_by_its_new_name(): void
    {
        // The per-store mapping renamed "Color" to "Цвят".
        $api = $this->api([['id' => 7, 'name' => 'Color', 'slug' => 'pa_color'], ['id' => 12, 'name' => 'цвят', 'slug' => 'pa_tsvyat']]);

        $data = $this->resolver->resolve($api, self::STORE, [
            'attributes' => [['name' => 'Цвят', 'options' => ['Червен'], '_taxonomy' => 'pa_color']],
        ]);

        $this->assertSame(12, $data['attributes'][0]['id']);
    }

    public function test_a_renamed_attribute_without_a_remote_match_stays_custom_and_is_not_created(): void
    {
        $api = $this->api([['id' => 7, 'name' => 'Color', 'slug' => 'pa_color']]);

        $data = $this->resolver->resolve($api, self::STORE, [
            'attributes' => [['name' => 'Farbe', 'options' => ['Rot'], '_taxonomy' => 'pa_color']],
        ]);

        $this->assertArrayNotHasKey('id', $data['attributes'][0]);
        $this->assertEmpty(array_filter($this->calls, fn($c) => $c[0] === 'POST'));
    }

    public function test_payload_without_global_attributes_asks_nothing(): void
    {
        $api = \Mockery::mock('WC_Multi_Store_API_Client');
        $api->shouldNotReceive('get');

        $payload = ['sku' => 'X', 'attributes' => [['name' => 'Material', 'options' => ['Clay']]]];

        $this->assertSame($payload, $this->resolver->resolve($api, self::STORE, $payload));
    }

    public function test_failing_to_load_the_remote_attributes_is_an_error(): void
    {
        $api = $this->api(new \WP_Error('http_error', 'Timeout'));

        $result = $this->resolver->resolve($api, self::STORE, $this->colorPayload());

        $this->assertInstanceOf(\WP_Error::class, $result);
        $this->assertStringContainsString('Timeout', $result->get_error_message());
    }

    public function test_all_pages_of_remote_attributes_are_read(): void
    {
        $remote = [];
        for ($i = 1; $i <= 100; $i++) {
            $remote[] = ['id' => $i, 'name' => 'A' . $i, 'slug' => 'pa_a' . $i];
        }
        $remote[] = ['id' => 101, 'name' => 'Color', 'slug' => 'pa_color'];

        $data = $this->resolver->resolve($this->api($remote), self::STORE, $this->colorPayload());

        $this->assertSame(101, $data['attributes'][0]['id']);
        $this->assertCount(2, $this->calls);
    }

    public function test_strip_hints_removes_them_from_previews(): void
    {
        $data = WC_Multi_Store_Global_Attribute_Resolver::strip_hints($this->colorPayload());

        $this->assertArrayNotHasKey('_taxonomy', $data['attributes'][0]);
        $this->assertArrayNotHasKey('_taxonomy', $data['default_attributes'][0]);
    }
}
