<?php

use Brain\Monkey\Functions;

class CliAuditLinksTest extends WC_Multi_Store_TestCase
{
    private const STORE = 'https://store.example';

    /** @var array<int, string> */
    private array $meta = [];

    /** @var list<array{int, string, mixed}> */
    private array $writes = [];

    /** @var list<array{int, string}> */
    private array $deletes = [];

    /** @var list<string> */
    private array $queries = [];

    /** @var list<array<string, mixed>> Dead-letter rows the auditor may queue again */
    private array $deadLetters = [];

    /** @var list<int> */
    private array $retried = [];

    protected function setUp(): void
    {
        parent::setUp();
        WP_CLI::$logged = [];
        WC_Multi_Store_Settings::clear_static_cache();
        $metaKey = '_mss_remote_id_' . md5(self::STORE);
        Functions\when('get_option')->alias(fn($key, $default = false) => match ($key) {
            'wc_multi_store_sync_stores' => [self::STORE => ['status' => 'active', 'consumer_key' => 'ck', 'consumer_secret' => 'cs']],
            'wc_multi_store_sync_settings' => ['auth_method' => 'query_string'],
            default => $default,
        });
        Functions\when('get_post_meta')->alias(fn($id, $key) => $key === $metaKey ? ($this->meta[$id] ?? '') : '');
        Functions\when('update_post_meta')->alias(function ($id, $key, $value) {
            $this->writes[] = [$id, $key, $value];
            $this->meta[$id] = (string) $value;
            return true;
        });
        Functions\when('delete_post_meta')->alias(function ($id, $key) {
            $this->deletes[] = [$id, $key];
            unset($this->meta[$id]);
            return true;
        });
        Functions\when('get_transient')->justReturn(false);
        Functions\when('set_transient')->justReturn(true);
        Functions\when('update_option')->justReturn(true);
        Functions\when('current_time')->justReturn('2024-01-15 12:00:00');
        Functions\when('delete_transient')->justReturn(true);
        Functions\when('get_post_type')->justReturn('product');
        Functions\when('wp_parse_args')->alias(fn($a, $b) => array_merge($b, (array) $a));
        Functions\when('sanitize_sql_orderby')->alias(fn($o) => $o);
        Functions\when('add_query_arg')->alias(fn($args, $url) => $url . '?' . http_build_query($args));
        Functions\when('trailingslashit')->alias(fn($url) => rtrim($url, '/') . '/');
        Functions\when('wp_remote_retrieve_response_code')->alias(fn($r) => $r['response']['code']);
        Functions\when('wp_remote_retrieve_body')->alias(fn($r) => $r['body']);
        Functions\when('wp_remote_retrieve_headers')->justReturn(new ArrayObject());

        $test = $this;
        $GLOBALS['wpdb'] = new class($test) extends wpdb {
            public function __construct(private CliAuditLinksTest $test) { $this->insert_id = 5; }
            public function get_col(string $query): array { return $this->test->col($query); }
            public function get_results(string $query, string $output = OBJECT): array { return $this->test->deadLetterRows($query); }
            public function get_row(string $query, string $output = OBJECT): mixed { return $this->test->deadLetterRow($query); }
            public function get_var(string $query): mixed { return str_contains($query, 'GET_LOCK') ? 1 : null; }
            public function update(string $table, array $data, array $where, ?array $format = null, ?array $where_format = null): int|false {
                $this->test->retried($where['id'] ?? 0);
                return 1;
            }
        };
    }

    /** @internal Fake wpdb: the IDs to audit, one page. */
    public function col(string $query): array
    {
        $this->queries[] = $query;
        return count($this->queries) === 1 ? array_keys($this->meta) : [];
    }

    /** @internal */
    public function deadLetterRows(string $query): array
    {
        return $this->deadLetters;
    }

    /** @internal */
    public function deadLetterRow(string $query): ?array
    {
        return str_contains($query, 'dead_letter') ? ($this->deadLetters[0] ?? null) : null;
    }

    /** @internal */
    public function retried(int $id): void
    {
        $this->retried[] = $id;
    }

    private function product(int $id, string $sku): void
    {
        $product = Mockery::mock('WC_Product');
        $product->shouldReceive('get_id')->andReturn($id);
        $product->shouldReceive('get_sku')->andReturn($sku);
        $product->shouldReceive('get_slug')->andReturn('product');
        Functions\when('wc_get_product')->justReturn($product);
    }

    private function remote(array $byId, array $search): void
    {
        Functions\when('wp_remote_get')->alias(fn($url) => [
            'response' => ['code' => 200],
            'body' => json_encode(preg_match('#/products/\d+\?#', $url) ? $byId : $search),
        ]);
    }

    public function test_audit_is_read_only_until_repair_is_requested(): void
    {
        $this->meta = [1 => '100'];
        $this->product(1, 'SKU-A');
        $this->remote(['id' => 100, 'sku' => 'OTHER'], [['id' => 200, 'sku' => 'SKU-A']]);

        (new WC_Multi_Store_CLI_Commands())->audit_links([], ['store' => self::STORE]);
        $this->assertSame([], $this->writes);
        $this->assertStringContainsString('stored 100, exact SKU match 200', WP_CLI::$logged[0][1]);

        $this->queries = [];
        (new WC_Multi_Store_CLI_Commands())->audit_links([], ['store' => self::STORE, 'repair' => true]);
        $this->assertSame([[1, '_mss_remote_id_' . md5(self::STORE), 200]], $this->writes);
    }

    public function test_repair_removes_a_link_copied_from_another_product_and_requeues_its_dead_letters(): void
    {
        // Product 2 was duplicated from product 1 (SKU OTHER) and got a new SKU.
        $this->meta = [2 => '100'];
        $this->product(2, 'SKU-COPY');
        Functions\when('wc_get_product_id_by_sku')->alias(fn($sku) => $sku === 'OTHER' ? 1 : 0);
        $this->remote(['id' => 100, 'sku' => 'OTHER'], []);
        $this->deadLetters = [['id' => 7, 'product_id' => 2, 'store_url' => self::STORE, 'sync_type' => 'full_product', 'product_sku' => 'SKU-COPY', 'extra_data' => null, 'status' => 'dead']];

        (new WC_Multi_Store_CLI_Commands())->audit_links([], ['store' => self::STORE, 'dead-letter-only' => true]);
        $this->assertSame([], $this->deletes, 'Read-only run keeps the link.');
        $this->assertStringContainsString('belongs to local product 1', WP_CLI::$logged[0][1]);
        $this->assertStringContainsString('wc_mss_dead_letter_queue', $this->queries[0], 'Dead-letter scope reads the dead-letter table.');

        $this->queries = [];
        WP_CLI::$logged = [];
        (new WC_Multi_Store_CLI_Commands())->audit_links([], ['store' => self::STORE, 'repair' => true]);
        $this->assertSame([[2, '_mss_remote_id_' . md5(self::STORE)]], $this->deletes);
        $this->assertStringContainsString('removed link to remote ID 100', WP_CLI::$logged[0][1]);
        $this->assertStringContainsString('fixed 1 links; 0 need review; 1 dead-letter item(s) queued again', end(WP_CLI::$logged)[1]);
        $this->assertContains(7, $this->retried);
    }
}
