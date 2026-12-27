<?php
/**
 * Product link repair outside WP-CLI: the "Duplicate" hook that keeps copies
 * from inheriting links, and the admin "Check / Repair links" endpoint.
 */

use Brain\Monkey\Functions;

class LinkAuditTest extends WC_Multi_Store_TestCase
{
    /** @var array{success: ?bool, data: mixed} */
    private array $response = ['success' => null, 'data' => null];

    protected function setUp(): void
    {
        parent::setUp();
        $_POST = [];
        WC_Multi_Store_Settings::clear_static_cache();
        Functions\when('current_user_can')->justReturn(true);
        Functions\when('check_ajax_referer')->justReturn(1);
        Functions\when('esc_url_raw')->returnArg();
        Functions\when('absint')->alias(fn($v) => abs((int) $v));
        Functions\when('get_option')->alias(fn($key, $default = false) => match ($key) {
            'wc_multi_store_sync_stores' => ['https://store.example' => ['status' => 'active', 'consumer_key' => 'ck', 'consumer_secret' => 'cs']],
            default => $default,
        });
        Functions\when('wp_send_json_success')->alias(function ($data = null) {
            $this->response = ['success' => true, 'data' => $data];
        });
        Functions\when('wp_send_json_error')->alias(function ($data = null) {
            $this->response = ['success' => false, 'data' => $data];
        });
    }

    protected function tearDown(): void
    {
        $_POST = [];
        WC_Multi_Store_Settings::clear_static_cache();
        parent::tearDown();
    }

    private function ajax(): WC_Multi_Store_Admin_Ajax
    {
        return (new ReflectionClass(WC_Multi_Store_Admin_Ajax::class))->newInstanceWithoutConstructor();
    }

    public function test_duplicating_a_product_drops_its_remote_links_only(): void
    {
        $meta = static fn(string $key) => new class($key) {
            public function __construct(private string $key) {}
            public function get_data(): array { return ['key' => $this->key, 'value' => '1']; }
        };
        $copy = Mockery::mock('WC_Product');
        $copy->shouldReceive('get_meta_data')->andReturn([$meta('_mss_remote_id_abc'), $meta('_mss_remote_id_def'), $meta('_custom')]);
        $copy->shouldReceive('delete_meta_data')->once()->with('_mss_remote_id_abc');
        $copy->shouldReceive('delete_meta_data')->once()->with('_mss_remote_id_def');
        $copy->shouldNotReceive('delete_meta_data')->with('_custom');

        WC_Multi_Store_Hooks::drop_copied_remote_links($copy);
        $this->addToAssertionCount(Mockery::getContainer()->mockery_getExpectationCount());
    }

    public function test_audit_endpoint_rejects_an_unknown_store(): void
    {
        $_POST = ['store_url' => 'https://unknown.example'];

        $this->ajax()->ajax_audit_links();

        $this->assertFalse($this->response['success']);
    }

    public function test_audit_endpoint_pages_by_product_id_and_reports_done(): void
    {
        $queries = [];
        $GLOBALS['wpdb'] = new class($queries) extends wpdb {
            public function __construct(private array &$queries) {}
            public function prepare(string $query, mixed ...$args): string { return vsprintf(str_replace(['%s', '%d'], ["'%s'", '%d'], $query), $args); }
            public function get_col(string $query): array { $this->queries[] = $query; return []; }
        };
        $_POST = ['store_url' => 'https://store.example', 'after' => '42', 'scope' => 'dead_letter', 'repair' => '1'];

        $this->ajax()->ajax_audit_links();

        $this->assertTrue($this->response['success']);
        $this->assertTrue($this->response['data']['done']);
        $this->assertSame(42, $this->response['data']['after']);
        $this->assertSame(0, $this->response['data']['counts']['checked']);
        $this->assertStringContainsString("store_url = 'https://store.example' AND product_id > 42", $queries[0]);
    }
}
