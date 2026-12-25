<?php
/**
 * Tests for history logging of the non-sync operations in WC_Multi_Store_Sync_Engine
 * (deletion, orphan deletion, restoration, variation deletion, status change).
 *
 * Each operation must map its data onto the right sync_type / product_name
 * and persist the row through WC_Multi_Store_Sync_History::log_sync().
 */

use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;

class SyncEngineHistoryLoggingTest extends WC_Multi_Store_TestCase
{
    private WC_Multi_Store_Sync_Engine $engine;

    /** @var array<string, mixed>|null */
    private ?array $row = null;

    private int $insertCount = 0;

    protected function setUp(): void
    {
        parent::setUp();
        WC_Multi_Store_Settings::clear_static_cache();

        Functions\when('get_option')->alias(function ($option, $default = false) {
            if ($option === 'wc_multi_store_sync_settings') {
                return ['enabled' => true, 'auth_method' => 'query_string', 'match_products_by' => 'sku'];
            }
            return $default;
        });
        Functions\when('current_time')->justReturn('2024-01-15 12:00:00');
        Functions\when('absint')->alias(fn($v) => abs((int) $v));
        Functions\when('sanitize_textarea_field')->returnArg();
        Functions\when('esc_url_raw')->returnArg();

        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->insert_id = 5;
        $this->row = null;
        $this->insertCount = 0;
        $wpdb->shouldReceive('insert')->andReturnUsing(function ($table, $data) {
            $this->row = ['table' => $table] + $data;
            $this->insertCount++;
            return 1;
        });

        $this->engine = new WC_Multi_Store_Sync_Engine();
    }

    private const STORE = 'https://s.com';
    private const CONFIG = ['consumer_key' => 'ck', 'consumer_secret' => 'cs'];

    /** Fake the remote store: $get handles reads, $write handles PUT/DELETE. */
    private function remote(callable $get, int $writeCode = 200, array $writeBody = ['id' => 1]): void
    {
        $response = fn(int $code, array $body) => ['response' => ['code' => $code], 'body' => json_encode($body)];
        Functions\when('wp_remote_get')->alias(fn($url) => $response(200, $get($url)));
        Functions\when('wp_remote_request')->justReturn($response($writeCode, $writeBody));
        Functions\when('wp_remote_retrieve_response_code')->alias(fn($r) => $r['response']['code']);
        Functions\when('wp_remote_retrieve_body')->alias(fn($r) => $r['body']);
        Functions\when('wp_remote_retrieve_header')->justReturn('');
        Functions\when('wp_remote_retrieve_headers')->justReturn(new \ArrayObject());
        Functions\when('wp_json_encode')->alias(fn($data) => json_encode($data));
        Functions\when('add_query_arg')->alias(fn($args, $url) => $url . '?' . http_build_query($args));
        Functions\when('trailingslashit')->alias(fn($v) => rtrim($v, '/') . '/');
        Functions\when('get_transient')->justReturn(false);
        Functions\when('set_transient')->justReturn(true);
        Functions\when('delete_transient')->justReturn(true);
    }

    public function test_deletion_history_maps_fields(): void
    {
        $this->remote(fn() => [['id' => 345]]);

        $this->engine->delete_product_from_store(12, 'SKU-12', self::STORE, self::CONFIG, 'hook');

        $this->assertSame(1, $this->insertCount);
        $this->assertStringEndsWith('wc_mss_sync_history', $this->row['table']);
        $this->assertSame(12, $this->row['product_id']);
        $this->assertSame('SKU-12', $this->row['product_sku']);
        $this->assertSame('Deleted Product', $this->row['product_name']);
        $this->assertSame(self::STORE, $this->row['store_url']);
        $this->assertSame('delete_product', $this->row['sync_type']);
        $this->assertSame('hook', $this->row['sync_source']);
        $this->assertSame('success', $this->row['status']);
        $this->assertSame('Product moved to trash successfully', $this->row['message']);
        $this->assertSame(345, $this->row['remote_product_id']);
        $this->assertSame(2, $this->row['api_calls']);
    }

    public function test_orphan_deletion_history_uses_orphan_type_and_name(): void
    {
        $this->remote(fn() => [], 400, ['message' => 'Remote refused']);

        $this->engine->delete_orphan_product_from_store(0, '', 50, self::STORE, self::CONFIG);

        $this->assertSame('delete_orphan', $this->row['sync_type']);
        $this->assertSame('Orphan Product', $this->row['product_name']);
        $this->assertSame('orphan_cleanup', $this->row['sync_source']);
        $this->assertSame('error', $this->row['status']);
        $this->assertStringContainsString('Remote refused', $this->row['message']);
        $this->assertSame(50, $this->row['remote_product_id']);
        $this->assertSame(1, $this->row['api_calls']);

        // Without a remote ID or SKU nothing is called and no remote ID is recorded.
        $this->engine->delete_orphan_product_from_store(0, '', 0, self::STORE, self::CONFIG);

        $this->assertNull($this->row['remote_product_id']);
        $this->assertSame(0, $this->row['api_calls']);
    }

    public function test_orphan_lookup_without_remote_id_searches_by_sku_even_when_matching_by_slug(): void
    {
        Functions\when('get_option')->alias(fn($option, $default = false) => $option === 'wc_multi_store_sync_settings'
            ? ['enabled' => true, 'auth_method' => 'query_string', 'match_products_by' => 'slug']
            : $default);
        WC_Multi_Store_Settings::clear_static_cache();
        $urls = [];
        $this->remote(function ($url) use (&$urls) {
            $urls[] = $url;
            return [];
        });

        (new WC_Multi_Store_Sync_Engine())->delete_orphan_product_from_store(0, 'SKU-9', 0, self::STORE, self::CONFIG);

        $this->assertStringContainsString('sku=SKU-9', $urls[0]);
        $this->assertStringNotContainsString('slug=', $urls[0]);
    }

    public function test_restoration_searches_the_remote_trash(): void
    {
        $urls = [];
        $this->remote(function ($url) use (&$urls) {
            $urls[] = $url;
            return str_contains($url, 'status=trash') ? [['id' => 900, 'status' => 'trash']] : [];
        });

        $result = $this->engine->restore_product_on_store(77, 'R-77', self::STORE, self::CONFIG);

        $this->assertTrue($result['success']);
        $this->assertSame('restored', $result['action']);
        $this->assertSame(900, $result['remote_id']);
        $this->assertStringContainsString('status=trash', $urls[0]);
    }

    public function test_permanent_deletion_finds_a_product_already_in_the_remote_trash(): void
    {
        Functions\when('get_option')->alias(fn($option, $default = false) => $option === 'wc_multi_store_sync_settings'
            ? ['enabled' => true, 'auth_method' => 'query_string', 'match_products_by' => 'sku', 'deletion_mode' => 'force']
            : $default);
        WC_Multi_Store_Settings::clear_static_cache();
        $urls = [];
        $this->remote(function ($url) use (&$urls) {
            $urls[] = $url;
            return str_contains($url, 'status=trash') ? [['id' => 345, 'status' => 'trash']] : [];
        });

        $result = $this->engine->delete_product_from_store(12, 'SKU-12', self::STORE, self::CONFIG, 'hook');

        $this->assertTrue($result['success']);
        $this->assertSame('deleted permanently', $result['action']);
        $this->assertCount(2, $urls);
        $this->assertStringContainsString('status=trash', $urls[1]);
    }

    public function test_deletion_to_the_trash_does_not_look_in_the_trash(): void
    {
        $urls = [];
        $this->remote(function ($url) use (&$urls) {
            $urls[] = $url;
            return [];
        });

        $result = $this->engine->delete_product_from_store(12, 'SKU-12', self::STORE, self::CONFIG, 'hook');

        $this->assertSame('skipped', $result['action']);
        $this->assertCount(1, $urls);
    }

    public function test_restoration_history_uses_restore_type(): void
    {
        $this->remote(fn() => [['id' => 900, 'status' => 'trash']]);

        $this->engine->restore_product_on_store(77, 'R-77', self::STORE, self::CONFIG);

        $this->assertSame('restore_product', $this->row['sync_type']);
        $this->assertSame('Restored Product', $this->row['product_name']);
        $this->assertSame(77, $this->row['product_id']);
        $this->assertSame('R-77', $this->row['product_sku']);
        $this->assertSame(900, $this->row['remote_product_id']);
        $this->assertSame(2, $this->row['api_calls']);
    }

    public function test_variation_deletion_records_variation_not_parent_id(): void
    {
        $parent = \Mockery::mock('WC_Product');
        $parent->shouldReceive('get_sku')->andReturn('PARENT');
        Functions\when('wc_get_product')->justReturn($parent);
        $this->remote(fn($url) => str_contains($url, 'variations')
            ? [['id' => 666, 'sku' => 'VAR-301']]
            : [['id' => 555]]);

        $this->engine->delete_variation_from_store(301, 'VAR-301', 300, self::STORE, self::CONFIG, 'webhook');

        $this->assertSame('delete_variation', $this->row['sync_type']);
        $this->assertSame('Deleted Variation', $this->row['product_name']);
        $this->assertSame(301, $this->row['product_id']);
        $this->assertSame('VAR-301', $this->row['product_sku']);
        $this->assertSame(666, $this->row['remote_product_id'], 'Remote variation id, not the parent id, must be recorded');
        $this->assertSame(3, $this->row['api_calls']);
    }

    #[DataProvider('statuses')]
    public function test_status_change_history_appends_new_status_to_message(string $newStatus): void
    {
        $this->remote(fn() => [['id' => 123]]);

        $this->engine->update_product_status_on_store(9, 'S-9', $newStatus, self::STORE, self::CONFIG);

        $this->assertSame('status_change', $this->row['sync_type']);
        $this->assertSame('Status Change', $this->row['product_name']);
        $this->assertSame(
            'Product status updated successfully to "' . $newStatus . '" (to: ' . $newStatus . ')',
            $this->row['message']
        );
        $this->assertSame(123, $this->row['remote_product_id']);
        $this->assertSame(2, $this->row['api_calls']);
    }

    /** @return array<string, array{string}> */
    public static function statuses(): array
    {
        return [
            'draft' => ['draft'],
            'publish' => ['publish'],
            'trash' => ['trash'],
            'private' => ['private'],
        ];
    }

    public function test_history_computes_memory_and_duration_metrics(): void
    {
        (new ReflectionMethod($this->engine, 'log_operation_history'))->invoke($this->engine, [
            'product_id' => 1, 'store_url' => self::STORE, 'sync_type' => 'delete_product',
            'sync_source' => 'manual', 'status' => 'success', 'message' => 'm',
            'start_time' => microtime(true) - 1.0, 'start_memory' => memory_get_usage(true), 'api_calls' => 0,
        ]);

        $this->assertGreaterThanOrEqual(1000, $this->row['duration_ms']);
        $this->assertLessThan(10000, $this->row['duration_ms']);
        $this->assertEqualsWithDelta(0.0, (float) $this->row['memory_mb'], 50.0);
        $this->assertSame(0, $this->row['api_calls']);
    }
}
