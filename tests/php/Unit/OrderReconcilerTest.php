<?php
/**
 * Unit tests for WC_Multi_Store_Order_Reconciler
 */

use Brain\Monkey\Functions;

class OrderReconcilerTest extends WC_Multi_Store_TestCase
{
    private array $webhookSettings = [];
    private array $options = [];
    /** @var list<string> */
    private array $queries = [];
    private array $rows = [];
    /** @var list<array{string, int, string, array}> */
    private array $reconciled = [];
    /** @var array<int, string> What the receiver records for each order ID */
    private array $outcomes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->webhookSettings = ['enabled' => true, 'trigger_statuses' => ['processing', 'completed'], 'restock_statuses' => ['cancelled']];
        $this->options = ['wc_mss_reconcile_since' => '2026-12-20 00:00:00'];

        Functions\when('add_action')->justReturn(true);
        Functions\when('current_time')->justReturn('2026-12-24 12:00:00');
        Functions\when('untrailingslashit')->alias(fn($s) => rtrim((string) $s, '/\\'));
        Functions\when('get_option')->alias(fn(string $opt, $default = false) => match ($opt) {
            'wc_multi_store_sync_webhook_settings' => $this->webhookSettings,
            'wc_multi_store_sync_stores' => ['https://child.example/' => ['status' => 'active'], 'https://paused.example' => ['status' => 'inactive']],
            default => $this->options[$opt] ?? $default,
        });
        Functions\when('update_option')->alias(function ($key, $value) {
            $this->options[$key] = $value;
            return true;
        });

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
            public function get_results(string $query, $output = OBJECT): array
            {
                return $this->test->answer($query);
            }
        };

        $receiver = Mockery::mock(WC_Multi_Store_Webhook_Receiver::class);
        $receiver->shouldReceive('reconcile_order')->andReturnUsing(function (string $store, int $id, string $status, array $items) {
            $this->reconciled[] = [$store, $id, $status, $items];
            return $this->outcomes[$id] ?? '';
        });
        WC_Multi_Store_Sync::reset_instance();
        WC_MSS()->webhook_receiver = $receiver;
        WC_Multi_Store_Settings::clear_static_cache();
    }

    protected function tearDown(): void
    {
        WC_Multi_Store_Sync::reset_instance();
        parent::tearDown();
    }

    public function answer(string $query): array
    {
        $this->queries[] = $query;
        return $this->rows;
    }

    private function row(int $id, string $status, string $store = 'https://child.example/'): array
    {
        return [
            'remote_order_id' => (string) $id,
            'remote_store_url' => $store,
            'status' => $status,
            'line_items' => json_encode([['product_sku' => 'A', 'quantity' => 2, 'product_name' => 'Shirt', 'total' => 10]]),
        ];
    }

    public function test_the_first_run_only_marks_where_checking_starts(): void
    {
        unset($this->options['wc_mss_reconcile_since']);

        $result = (new WC_Multi_Store_Order_Reconciler())->run();

        $this->assertSame(['checked' => 0, 'deduct' => 0, 'restock' => 0], $result);
        $this->assertSame('2026-12-24 12:00:00', $this->options['wc_mss_reconcile_since']);
        $this->assertSame([], $this->queries, 'older orders predate the check');
    }

    public function test_recent_orders_are_compared_with_what_the_webhook_handled(): void
    {
        $this->rows = [$this->row(41, 'processing'), $this->row(42, 'cancelled'), $this->row(43, 'completed')];
        $this->outcomes = [41 => 'deduct', 42 => 'restock'];

        $result = (new WC_Multi_Store_Order_Reconciler())->run();

        $this->assertSame(['checked' => 3, 'deduct' => 1, 'restock' => 1], $result);
        $this->assertSame(['https://child.example', 41, 'processing', [['sku' => 'A', 'quantity' => 2, 'name' => 'Shirt']]], $this->reconciled[0]);
        $query = $this->queries[0];
        $this->assertStringContainsString("last_updated >= '2026-12-20 00:00:00'", $query);
        $this->assertStringContainsString("last_updated <= '2026-12-24 11:45:00'", $query, 'just imported orders get time for their webhook');
        $this->assertStringContainsString("date_created >= '2026-12-19 00:00:00'", $query, 'a day of slack for the remote time zone');
        $this->assertStringContainsString("status IN ('processing', 'completed', 'cancelled')", $query);
        $this->assertStringContainsString('LIMIT 1000', $query);
    }

    public function test_only_the_last_week_of_imports_is_read_again(): void
    {
        $this->options['wc_mss_reconcile_since'] = '2026-01-01 00:00:00';

        (new WC_Multi_Store_Order_Reconciler())->run();

        $this->assertStringContainsString("last_updated >= '2026-12-17 12:00:00'", $this->queries[0]);
    }

    public function test_orders_from_stores_no_longer_active_are_skipped(): void
    {
        $this->rows = [$this->row(41, 'processing', 'https://paused.example'), $this->row(42, 'processing', 'https://gone.example')];

        $result = (new WC_Multi_Store_Order_Reconciler())->run();

        $this->assertSame(0, $result['checked']);
        $this->assertSame([], $this->reconciled);
    }

    public function test_nothing_runs_while_the_webhook_receiver_is_off(): void
    {
        $this->webhookSettings['enabled'] = false;
        WC_Multi_Store_Settings::clear_static_cache();

        (new WC_Multi_Store_Order_Reconciler())->run();

        $this->assertSame([], $this->queries);
    }

    public function test_corrupt_order_lines_are_read_safely(): void
    {
        $row = $this->row(41, 'processing');
        $row['line_items'] = json_encode(['junk', ['product_sku' => ['x'], 'quantity' => 'many']]);
        $this->rows = [$row];

        (new WC_Multi_Store_Order_Reconciler())->run();

        $this->assertSame([['sku' => '', 'quantity' => 0, 'name' => '']], $this->reconciled[0][3]);
    }

    public function test_it_runs_after_every_order_import(): void
    {
        $hooks = [];
        Functions\when('add_action')->alias(function (string $hook) use (&$hooks) {
            $hooks[] = $hook;
            return true;
        });

        new WC_Multi_Store_Order_Reconciler();

        $this->assertSame(['wc_mss_remote_orders_synced'], $hooks);
    }
}
