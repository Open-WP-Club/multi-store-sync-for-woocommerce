<?php
/**
 * Unit tests for WC_Multi_Store_Attribute_Sync
 */

use Brain\Monkey;
use Brain\Monkey\Functions;

// WP_Term is already stubbed (plain public properties, no constructor) by
// several other test files in this suite (e.g. CategoryMapperTest); reuse
// that shared shape instead of redeclaring it with a different signature.
if (!class_exists('WP_Term')) {
    class WP_Term {
        public int $term_id = 0;
        public string $name = '';
        public string $slug = '';
        public string $taxonomy = 'product_cat';
        public string $description = '';
        public int $parent = 0;
        public int $count = 0;
    }
}

if (!function_exists('wc_mss_test_make_term')) {
    function wc_mss_test_make_term(array $props = []): WP_Term {
        $term = new WP_Term();
        $term->term_id = $props['term_id'] ?? 1;
        $term->name = $props['name'] ?? 'Red';
        $term->slug = $props['slug'] ?? 'red';
        $term->description = $props['description'] ?? '';
        $term->taxonomy = $props['taxonomy'] ?? 'pa_color';
        return $term;
    }
}

/**
 * Same rationale as the API client stubs in CouponSyncTest/ReviewSyncTest:
 * exposes the get/post/put/delete methods, mockable per
 * test without needing a real HTTP client.
 */
if (!class_exists('WC_MSS_Attribute_Test_API_Client_Stub')) {
    class WC_MSS_Attribute_Test_API_Client_Stub extends WC_Multi_Store_API_Client {
        public ?\Closure $get_handler    = null;
        public ?\Closure $post_handler   = null;
        public ?\Closure $put_handler    = null;
        public ?\Closure $delete_handler = null;

        public function __construct() {}

        public function get_store_url(): string {
            return 'https://store1.com';
        }

        public function get(string $endpoint, array $params = []): array|\WP_Error {
            return ($this->get_handler)($endpoint, $params);
        }

        public function post(string $endpoint, array $data = []): array|\WP_Error {
            return ($this->post_handler)($endpoint, $data);
        }

        public function put(string $endpoint, array $data = []): array|\WP_Error {
            return ($this->put_handler)($endpoint, $data);
        }

        public function delete(string $endpoint, array $params = []): array|\WP_Error {
            return ($this->delete_handler)($endpoint, $params);
        }
    }
}

class AttributeSyncTest extends WC_Multi_Store_TestCase
{
    /** @var array<string, mixed> in-memory transient store */
    private array $transients = [];

    protected function setUp(): void
    {
        parent::setUp();

        WC_Multi_Store_Settings::clear_static_cache();

        $this->transients = [];
        Functions\when('get_transient')->alias(fn($key) => $this->transients[$key] ?? false);
        Functions\when('set_transient')->alias(function ($key, $value) {
            $this->transients[$key] = $value;
            return true;
        });
        Functions\when('delete_transient')->alias(function ($key) {
            unset($this->transients[$key]);
            return true;
        });
        Functions\when('add_action')->justReturn(true);
        Functions\when('get_option')->alias(function ($opt, $default = null) {
            return match ($opt) {
                'wc_multi_store_sync_settings'      => ['enabled' => true, 'auth_method' => 'basic_auth'],
                'wc_multi_store_sync_stores'        => ['https://store1.com' => ['status' => 'active', 'consumer_key' => 'ck', 'consumer_secret' => 'cs', 'store_url' => 'https://store1.com']],
                'wc_mss_attribute_sync_settings'    => ['enabled' => true],
                default                              => $default,
            };
        });
        Functions\when('update_option')->justReturn(true);
        Functions\when('wc_attribute_taxonomy_slug')->alias(fn($tax) => str_starts_with($tax, 'pa_') ? substr($tax, 3) : $tax);
    }

    private function makeSync(): WC_Multi_Store_Attribute_Sync
    {
        return new WC_Multi_Store_Attribute_Sync();
    }

    private function makeClient(): WC_MSS_Attribute_Test_API_Client_Stub
    {
        return new WC_MSS_Attribute_Test_API_Client_Stub();
    }

    private function localAttribute(): object
    {
        return (object) [
            'attribute_id' => 5,
            'attribute_name' => 'color',
            'attribute_label' => 'Color',
            'attribute_type' => 'select',
            'attribute_orderby' => 'menu_order',
            'attribute_public' => 0,
        ];
    }

    // ─── extract_attribute_data() ──────────────────────────────────────────

    public function test_extract_attribute_data_maps_fields(): void
    {
        $data = $this->makeSync()->extract_attribute_data($this->localAttribute());

        $this->assertSame('Color', $data['name']);
        $this->assertSame('color', $data['slug']);
        $this->assertSame('select', $data['type']);
        $this->assertSame('menu_order', $data['order_by']);
        $this->assertFalse($data['has_archives']);
    }

    // ─── sync_attribute_to_store() ─────────────────────────────────────────

    public function test_sync_attribute_to_store_creates_when_not_found(): void
    {
        $sync   = $this->makeSync();
        $client = $this->makeClient();

        $client->get_handler = fn($ep, $p) => [];
        $postCalled = false;
        $client->post_handler = function ($ep, $data) use (&$postCalled) {
            $postCalled = true;
            $this->assertSame('products/attributes', $ep);
            return ['id' => 10];
        };

        $data = $sync->extract_attribute_data($this->localAttribute());
        $result = $sync->sync_attribute_to_store($client, $data);

        $this->assertTrue($result);
        $this->assertTrue($postCalled);
    }

    public function test_sync_attribute_to_store_updates_existing_when_found(): void
    {
        $sync   = $this->makeSync();
        $client = $this->makeClient();

        $client->get_handler = fn($ep, $p) => [['id' => 20, 'slug' => 'pa_color']];
        $putCalled = false;
        $client->put_handler = function ($ep, $data) use (&$putCalled) {
            $putCalled = true;
            $this->assertSame('products/attributes/20', $ep);
            return ['id' => 20];
        };

        $data = $sync->extract_attribute_data($this->localAttribute());
        $result = $sync->sync_attribute_to_store($client, $data);

        $this->assertTrue($result);
        $this->assertTrue($putCalled);
    }

    public function test_sync_attribute_to_store_returns_false_on_api_error(): void
    {
        $sync   = $this->makeSync();
        $client = $this->makeClient();

        $client->get_handler  = fn($ep, $p) => [];
        $client->post_handler = fn($ep, $data) => new WP_Error('api_error', 'Connection refused');

        $data = $sync->extract_attribute_data($this->localAttribute());
        $result = $sync->sync_attribute_to_store($client, $data);

        $this->assertFalse($result);
    }

    // ─── extract_term_data() ───────────────────────────────────────────────

    public function test_extract_term_data_maps_fields(): void
    {
        $term = wc_mss_test_make_term(['name' => 'Red', 'slug' => 'red', 'description' => 'Red color']);
        $data = $this->makeSync()->extract_term_data($term);

        $this->assertSame('Red', $data['name']);
        $this->assertSame('red', $data['slug']);
        $this->assertSame('Red color', $data['description']);
    }

    // ─── sync_term_to_store() ──────────────────────────────────────────────

    public function test_sync_term_to_store_skips_when_attribute_not_found_remotely(): void
    {
        $sync   = $this->makeSync();
        $client = $this->makeClient();

        $client->get_handler = fn($ep, $p) => [];

        $data = $sync->extract_term_data(wc_mss_test_make_term());
        $result = $sync->sync_term_to_store($client, 'color', $data);

        $this->assertFalse($result);
    }

    public function test_sync_term_to_store_creates_when_not_found(): void
    {
        $sync   = $this->makeSync();
        $client = $this->makeClient();

        $client->get_handler = fn($ep, $p) => match (true) {
            $ep === 'products/attributes'              => [['id' => 5, 'slug' => 'pa_color']],
            $ep === 'products/attributes/5/terms'       => [],
            default                                     => [],
        };
        $postCalled = false;
        $client->post_handler = function ($ep, $data) use (&$postCalled) {
            $postCalled = true;
            $this->assertSame('products/attributes/5/terms', $ep);
            return ['id' => 30];
        };

        $data = $sync->extract_term_data(wc_mss_test_make_term());
        $result = $sync->sync_term_to_store($client, 'color', $data);

        $this->assertTrue($result);
        $this->assertTrue($postCalled);
    }

    public function test_sync_term_to_store_updates_existing_when_found(): void
    {
        $sync   = $this->makeSync();
        $client = $this->makeClient();

        $client->get_handler = fn($ep, $p) => match (true) {
            $ep === 'products/attributes'         => [['id' => 5, 'slug' => 'pa_color']],
            $ep === 'products/attributes/5/terms' => [['id' => 40, 'slug' => 'red']],
            default                                => [],
        };
        $putCalled = false;
        $client->put_handler = function ($ep, $data) use (&$putCalled) {
            $putCalled = true;
            $this->assertSame('products/attributes/5/terms/40', $ep);
            return ['id' => 40];
        };

        $data = $sync->extract_term_data(wc_mss_test_make_term());
        $result = $sync->sync_term_to_store($client, 'color', $data);

        $this->assertTrue($result);
        $this->assertTrue($putCalled);
    }

    // ─── remote attribute list cache ────────────────────────────────────────

    /** Client that serves $remote as the attribute list and counts list requests. */
    private function listingClient(array &$remote, int &$lists): WC_MSS_Attribute_Test_API_Client_Stub
    {
        $client = $this->makeClient();
        $client->get_handler = function ($ep) use (&$remote, &$lists) {
            if ($ep !== 'products/attributes') {
                return [];
            }
            $lists++;
            return $remote;
        };
        $client->post_handler = fn() => ['id' => 99];
        return $client;
    }

    public function test_second_attribute_lookup_makes_no_http_call(): void
    {
        $remote = [['id' => 5, 'slug' => 'pa_color']];
        $lists = 0;
        $client = $this->listingClient($remote, $lists);

        $this->assertTrue($this->makeSync()->sync_term_to_store($client, 'color', ['slug' => 'red']));
        $this->assertTrue($this->makeSync()->sync_term_to_store($client, 'color', ['slug' => 'blue']));
        $this->assertSame(1, $lists);
    }

    public function test_cached_miss_refetches_instead_of_concluding_missing(): void
    {
        $remote = [['id' => 5, 'slug' => 'pa_color']];
        $lists = 0;
        $client = $this->listingClient($remote, $lists);
        $this->makeSync()->sync_term_to_store($client, 'color', ['slug' => 'red']);

        $remote[] = ['id' => 6, 'slug' => 'pa_size'];

        $this->assertTrue($this->makeSync()->sync_term_to_store($client, 'size', ['slug' => 'xl']));
        $this->assertSame(2, $lists);
    }

    public function test_attribute_create_invalidates_cache(): void
    {
        $remote = [['id' => 5, 'slug' => 'pa_color']];
        $lists = 0;
        $client = $this->listingClient($remote, $lists);
        $this->makeSync()->sync_term_to_store($client, 'color', ['slug' => 'red']);
        $this->assertCount(1, $this->transients);

        $this->assertTrue($this->makeSync()->sync_attribute_to_store($client, ['slug' => 'size']));

        $this->assertSame([], $this->transients);
    }

    public function test_attribute_write_ignores_stale_cache(): void
    {
        $remote = [['id' => 5, 'slug' => 'pa_color']];
        $lists = 0;
        $client = $this->listingClient($remote, $lists);
        $this->makeSync()->sync_term_to_store($client, 'color', ['slug' => 'red']);

        $remote = [['id' => 8, 'slug' => 'pa_color']];
        $put = null;
        $client->put_handler = function ($ep) use (&$put) {
            $put = $ep;
            return ['id' => 8];
        };
        $this->makeSync()->sync_attribute_to_store($client, ['slug' => 'color']);

        $this->assertSame('products/attributes/8', $put);
    }

    public function test_failed_term_call_drops_possibly_stale_attribute_id(): void
    {
        $remote = [['id' => 5, 'slug' => 'pa_color']];
        $lists = 0;
        $client = $this->listingClient($remote, $lists);
        $client->post_handler = fn() => new WP_Error('woocommerce_rest_taxonomy_invalid', 'Gone');

        $this->assertFalse($this->makeSync()->sync_term_to_store($client, 'color', ['slug' => 'red']));
        $this->assertSame([], $this->transients);
    }

    public function test_attribute_lookup_error_is_not_cached(): void
    {
        $client = $this->makeClient();
        $client->get_handler = fn() => new WP_Error('offline', 'Offline');

        $this->assertFalse($this->makeSync()->sync_term_to_store($client, 'color', ['slug' => 'red']));
        $this->assertSame([], $this->transients);
    }

    // ─── ajax_toggle() ──────────────────────────────────────────────────────

    public function test_ajax_toggle_enables_and_persists(): void
    {
        $_POST['enabled'] = '1';
        $saved = null;
        Functions\when('update_option')->alias(function ($opt, $value) use (&$saved) {
            $saved = [$opt, $value];
            return true;
        });
        Functions\when('check_ajax_referer')->justReturn(true);
        Functions\when('current_user_can')->justReturn(true);
        Functions\when('wp_send_json_success')->alias(function ($data) {
            $this->assertTrue($data['enabled']);
        });

        WC_Multi_Store_Attribute_Sync::ajax_toggle();

        $this->assertSame('wc_mss_attribute_sync_settings', $saved[0]);
        $this->assertTrue($saved[1]['enabled']);

        unset($_POST['enabled']);
    }
    public function test_term_lookup_error_does_not_create_duplicate(): void
    {
        $client = $this->makeClient();
        $client->get_handler = fn($endpoint) => $endpoint === 'products/attributes'
            ? [['id' => 5, 'slug' => 'pa_color']]
            : new WP_Error('offline', 'Offline');
        $this->assertFalse($this->makeSync()->sync_term_to_store($client, 'color', ['slug' => 'red']));
    }

    public function test_delete_attribute_logs_lookup_failure(): void
    {
        $logged = new \ArrayObject();
        Functions\when('wc_get_logger')->justReturn(new class ($logged) {
            public function __construct(private \ArrayObject $messages) {}
            public function log($level, $message, $context = []): void { $this->messages[] = $level . ': ' . $message; }
        });
        Functions\when('get_transient')->justReturn(false);
        Functions\when('set_transient')->justReturn(true);
        Functions\when('add_query_arg')->alias(fn($args, $url) => $url . '?' . http_build_query($args));
        Functions\when('wp_remote_retrieve_response_code')->alias(fn($r) => $r['response']['code']);
        Functions\when('wp_remote_retrieve_body')->alias(fn($r) => $r['body']);
        Functions\when('current_time')->justReturn('2024-01-15 12:00:00');
        Functions\expect('wp_remote_get')->once()->andReturn(['response' => ['code' => 403], 'body' => '{"code":"forbidden","message":"Rejected credentials"}']);
        Functions\expect('wp_remote_request')->never();

        try {
            $this->makeSync()->delete_attribute_by_slug('color', 99);
            $this->fail('Exhausted retries must surface as an exception');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('no further retry', $e->getMessage());
        }

        $this->assertCount(1, array_filter((array) $logged, fn($m) => str_starts_with($m, 'error') && str_contains($m, 'delete skipped') && str_contains($m, 'color')));
    }
}
