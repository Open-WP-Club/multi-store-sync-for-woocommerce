<?php
/**
 * SQL of the stock approvals store: one row per store, order and kind of
 * change, status moves only from the status the caller saw.
 */

use Brain\Monkey\Functions;

class StockApprovalsTest extends WC_Multi_Store_TestCase
{
    /** @var list<string> */
    private array $queries = [];
    private int|false $queryResult = 1;
    private mixed $row = null;
    private array $results = [];
    private mixed $var = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->queries = [];
        Functions\when('current_time')->justReturn('2026-12-24 10:00:00');
        Functions\when('wp_json_encode')->alias(fn($d) => json_encode($d));

        $test = $this;
        global $wpdb;
        $wpdb = new class ($test) extends wpdb {
            public function __construct(private object $test)
            {
            }
            public function prepare(string $query, mixed ...$args): string
            {
                $i = 0;
                return preg_replace_callback('/%[sd]/', function ($m) use (&$i, $args) {
                    $v = $args[$i++] ?? '';
                    return $m[0] === '%d' ? (string) (int) $v : "'" . addslashes((string) $v) . "'";
                }, $query);
            }
            public function query(string $query): int|false
            {
                return $this->test->record($query, 'query');
            }
            public function get_row(string $query, string $output = OBJECT): mixed
            {
                return $this->test->record($query, 'row');
            }
            public function get_results(string $query, string $output = OBJECT): array|object|null
            {
                return $this->test->record($query, 'results');
            }
            public function get_var(string $query): mixed
            {
                return $this->test->record($query, 'var');
            }
            public function get_charset_collate(): string
            {
                return 'DEFAULT CHARSET=utf8mb4';
            }
        };
        $wpdb->insert_id = 42;
    }

    public function record(string $query, string $kind): mixed
    {
        $this->queries[] = preg_replace('/\s+/', ' ', $query);
        return match ($kind) {
            'query' => $this->queryResult,
            'row' => $this->row,
            'results' => $this->results,
            'var' => $this->var,
        };
    }

    private function store(): WC_Multi_Store_Stock_Approvals
    {
        return new WC_Multi_Store_Stock_Approvals();
    }

    private function dbRow(array $overrides = []): array
    {
        return array_merge([
            'id' => '7', 'store_url' => 'https://child.example', 'store_url_hash' => md5('https://child.example'),
            'remote_order_id' => '55', 'action' => 'deduct', 'status' => 'pending', 'order_status' => 'processing',
            'items' => json_encode([['product_id' => 3, 'sku' => 'A', 'quantity' => 2]]), 'note' => '', 'message' => '',
        ], $overrides);
    }

    public function test_create_inserts_once_per_store_order_and_action(): void
    {
        $id = $this->store()->create('https://child.example', 55, 'deduct', 'pending', 'processing', [['product_id' => 3, 'sku' => 'A', 'quantity' => 2]], 'note');

        $this->assertSame(42, $id);
        $this->assertStringStartsWith('INSERT IGNORE INTO wp_wc_mss_stock_approvals', $this->queries[0]);
        $this->assertStringContainsString("'" . md5('https://child.example') . "', 55, 'deduct', 0, 'pending', 'processing'", $this->queries[0]);
        $this->assertStringContainsString('\\"sku\\":\\"A\\"', $this->queries[0]);
    }

    public function test_create_reports_an_existing_row_as_zero_and_a_database_error_as_false(): void
    {
        $this->queryResult = 0;
        $this->assertSame(0, $this->store()->create('https://child.example', 55, 'deduct', 'pending', 'processing', []));

        $this->queryResult = false;
        $this->assertFalse($this->store()->create('https://child.example', 55, 'deduct', 'pending', 'processing', []));
    }

    public function test_find_decodes_the_lines_and_ids(): void
    {
        $this->row = $this->dbRow();

        $row = $this->store()->find(7);

        $this->assertSame(7, $row['id']);
        $this->assertSame(55, $row['remote_order_id']);
        $this->assertSame([['product_id' => 3, 'sku' => 'A', 'quantity' => 2]], $row['lines']);
        $this->assertArrayNotHasKey('items', $row);
        $this->assertStringContainsString('WHERE id = 7', $this->queries[0]);
    }

    public function test_find_returns_null_when_missing_and_tolerates_corrupt_lines(): void
    {
        $this->assertNull($this->store()->find(7));

        $this->row = $this->dbRow(['items' => '{broken']);
        $this->assertSame([], $this->store()->find(7)['lines']);
    }

    public function test_find_for_order_matches_on_the_store_hash_order_and_action(): void
    {
        $this->row = $this->dbRow(['action' => 'restock']);

        $this->assertSame('restock', $this->store()->find_for_order('https://child.example', 55, 'restock')['action']);
        $this->assertStringContainsString("store_url_hash = '" . md5('https://child.example') . "' AND remote_order_id = 55 AND action = 'restock' AND refund_id = 0", $this->queries[0]);

        $this->store()->find_for_order('https://child.example', 55, 'restock', 71);
        $this->assertStringContainsString('AND refund_id = 71', $this->queries[1]);
    }

    public function test_a_partial_refund_is_its_own_row_and_its_lines_can_be_filled_in_later(): void
    {
        $this->store()->create('https://child.example', 55, 'restock', 'pending', 'completed', [], 'note', 71);
        $this->assertStringContainsString("55, 'restock', 71, 'pending'", $this->queries[0]);

        $this->assertTrue($this->store()->set_lines(9, [['product_id' => 3, 'sku' => 'A', 'quantity' => 1]]));
        $this->assertStringContainsString('SET items = \'[{\"product_id\":3,\"sku\":\"A\",\"quantity\":1}]\' WHERE id = 9', $this->queries[1]);

        $this->row = $this->dbRow(['refund_id' => '71']);
        $this->assertSame(71, $this->store()->find(9)['refund_id']);
    }

    public function test_transition_only_moves_a_row_still_in_the_expected_status(): void
    {
        $this->assertTrue($this->store()->transition(7, 'pending', 'processing'));
        $this->assertStringContainsString("SET status = 'processing' WHERE id = 7 AND status = 'pending'", $this->queries[0]);

        $this->queryResult = 0;
        $this->assertFalse($this->store()->transition(7, 'pending', 'processing'));
    }

    public function test_a_decision_records_its_message_time_and_user(): void
    {
        $this->store()->transition(7, 'processing', 'applied', 'Done', 9);

        $this->assertStringContainsString("SET status = 'applied', message = 'Done', decided_at = '2026-12-24 10:00:00', decided_by = 9 WHERE id = 7 AND status = 'processing'", $this->queries[0]);
    }

    public function test_get_list_filters_by_a_known_status_and_ignores_others(): void
    {
        $this->results = [$this->dbRow()];

        $rows = $this->store()->get_list('pending', 50, 100);
        $this->assertSame(7, $rows[0]['id']);
        $this->assertStringContainsString("WHERE status = 'pending' ORDER BY created_at DESC, id DESC LIMIT 50 OFFSET 100", $this->queries[0]);

        $this->store()->get_list("pending' OR 1=1 --");
        $this->assertStringNotContainsString('WHERE', $this->queries[1]);
    }

    public function test_count_filters_by_status(): void
    {
        $this->var = '3';

        $this->assertSame(3, $this->store()->count('pending'));
        $this->assertStringContainsString("WHERE status = 'pending'", $this->queries[0]);
        $this->assertSame(3, $this->store()->count());
        $this->assertStringNotContainsString('WHERE', $this->queries[1]);
    }

    public function test_waiting_count_is_zero_while_webhooks_are_off(): void
    {
        $settings = [];
        Functions\when('get_option')->alias(function ($key, $default = false) use (&$settings) {
            return $key === 'wc_multi_store_sync_webhook_settings' ? $settings : $default;
        });
        $this->var = '4';

        $this->assertSame(0, WC_Multi_Store_Stock_Approvals::waiting_count());
        $this->assertSame([], $this->queries, 'no query while webhooks are off');

        $settings = ['enabled' => true];
        WC_Multi_Store_Settings::clear_static_cache();
        $this->assertSame(4, WC_Multi_Store_Stock_Approvals::waiting_count());
        $this->assertStringContainsString("WHERE status = 'pending'", $this->queries[0]);
    }

    public function test_table_has_one_row_per_store_order_and_action(): void
    {
        // Same stand-in for WordPress's upgrade.php as the other schema tests.
        @mkdir(ABSPATH . 'wp-admin/includes', 0777, true);
        if (!file_exists(ABSPATH . 'wp-admin/includes/upgrade.php')) {
            file_put_contents(ABSPATH . 'wp-admin/includes/upgrade.php', '<?php function dbDelta($sql) { return []; }');
        }
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $sql = '';
        Functions\when('dbDelta')->alias(function ($statements, $execute = true) use (&$sql) {
            $sql = implode("\n", (array) $statements);
            return [];
        });
        $this->assertTrue(WC_Multi_Store_Stock_Approvals::create_table());
        $this->assertStringContainsString('UNIQUE KEY idx_order_action (store_url_hash, remote_order_id, action, refund_id)', $sql);
        $this->assertStringContainsString('items longtext NOT NULL', $sql);
    }
}
