<?php
/**
 * Manual approval of stock changes from remote orders, and returning stock
 * when a remote order is cancelled or refunded.
 *
 * Drives the REST handler end to end with an in-memory options table,
 * product stock and approvals store.
 */

use Brain\Monkey\Functions;

class WebhookOrderApprovalTest extends WC_Multi_Store_TestCase
{
    private const STORE = 'https://child.example.com';

    private WC_Multi_Store_Webhook_Receiver $receiver;

    /** @var array<int, array<mixed>|WP_Error> Refund line items the remote store answers with, by refund ID */
    private array $refunds = [];

    /** @var list<array{string, int, int}> */
    private array $refundReads = [];
    private WC_MSS_Test_Memory_Stock_Approvals $approvals;

    private array $webhookSettings = [];
    private array $options = [];
    private array $transients = [];
    /** @var array<int, int> */
    private array $stock = [];
    /** @var array<string, int> */
    private array $skus = [];
    /** @var array<int, bool> */
    private array $managed = [];
    /** @var list<array{0:int, 1:?array}> */
    private array $queued = [];
    /** @var list<array{0:string, 1:array}> */
    private array $webhookLogs = [];
    /** @var list<bool> */
    private array $flagDuringIncrease = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->webhookSettings = [
            'enabled' => true,
            'webhook_secret' => 'secret',
            'trigger_statuses' => ['processing', 'completed'],
            'allow_negative_stock' => false,
        ];
        $this->options = [];
        $this->transients = [];
        $this->stock = [];
        $this->skus = [];
        $this->managed = [];
        $this->queued = [];
        $this->webhookLogs = [];
        $this->flagDuringIncrease = [];

        Functions\when('add_action')->justReturn(true);
        Functions\when('register_rest_route')->justReturn(true);
        Functions\when('get_option')->alias(function (string $opt, mixed $default = false): mixed {
            return match ($opt) {
                'wc_multi_store_sync_webhook_settings' => $this->webhookSettings,
                'wc_multi_store_sync_stores' => [self::STORE => ['status' => 'active']],
                'wc_multi_store_sync_settings' => ['enabled' => true],
                default => $this->options[$opt] ?? $default,
            };
        });
        Functions\when('update_option')->alias(function ($key, $value, $autoload = null): bool {
            $this->assertFalse($autoload, 'order receipts and jobs must never autoload');
            $this->options[$key] = $value;
            return true;
        });
        Functions\when('delete_option')->alias(function ($key): bool {
            unset($this->options[$key]);
            return true;
        });
        Functions\when('get_transient')->alias(fn(string $k) => $this->transients[$k] ?? false);
        Functions\when('set_transient')->alias(function (string $k, mixed $v): bool {
            $this->transients[$k] = $v;
            return true;
        });
        Functions\when('delete_transient')->justReturn(true);
        Functions\when('current_time')->justReturn('2026-12-24 10:00:00');
        Functions\when('absint')->alias(fn($v) => abs((int) $v));
        Functions\when('untrailingslashit')->alias(fn($s) => rtrim($s, '/\\'));
        Functions\when('wp_cache_delete')->justReturn(true);
        Functions\when('wc_delete_product_transients')->justReturn(null);
        Functions\when('get_post_meta')->justReturn('');
        Functions\when('update_post_meta')->justReturn(true);
        Functions\when('do_action')->justReturn(null);
        Functions\when('wp_json_encode')->alias(fn($d) => json_encode($d));
        Functions\when('_n')->alias(fn($single, $plural, $n) => $n === 1 ? $single : $plural);

        Functions\when('wc_get_product_id_by_sku')->alias(fn(string $sku) => $this->skus[$sku] ?? 0);
        Functions\when('wc_get_product')->alias(fn($id) => isset($this->stock[$id]) ? $this->makeProduct((int) $id) : false);
        Functions\when('wc_update_product_stock')->alias(function ($product, int $qty, string $op) {
            $id = is_object($product) ? $product->get_id() : (int) $product;
            if ($op === 'increase') {
                $this->flagDuringIncrease[] = WC_Multi_Store_Webhook_Receiver::$is_processing_webhook;
                $this->stock[$id] += $qty;
            } else {
                $this->stock[$id] -= $qty;
            }
            return $this->stock[$id];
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
            public function get_var(string $query): int
            {
                return str_contains($query, 'GET_LOCK') ? 1 : 0;
            }
            public function query(string $query): int|false
            {
                return $this->test->handleQuery($query);
            }
            public function insert(string $table, array $data, ?array $format = null): int|false
            {
                return $this->test->handleInsert($table, $data);
            }
        };

        $queue = Mockery::mock('WC_Multi_Store_Queue_Manager');
        $queue->shouldReceive('queue_webhook_stock_propagation')->andReturnUsing(function (int $id, ?array $pending) {
            $this->queued[] = [$id, $pending];
            return ['added' => 1, 'failed' => []];
        });
        WC_Multi_Store_Sync::reset_instance();
        WC_MSS()->queue_manager = $queue;

        WC_Multi_Store_Settings::clear_static_cache();
        $this->approvals = new WC_MSS_Test_Memory_Stock_Approvals();
        $this->refunds = [];
        $this->refundReads = [];
        $this->receiver = new WC_Multi_Store_Webhook_Receiver($this->approvals, function (string $store, int $order, int $refund) {
            $this->refundReads[] = [$store, $order, $refund];
            return $this->refunds[$refund] ?? new WP_Error('http_404', 'Refund not found');
        });
    }

    protected function tearDown(): void
    {
        WC_Multi_Store_Sync::reset_instance();
        parent::tearDown();
    }

    public function handleQuery(string $query): int
    {
        if (str_starts_with($query, 'INSERT IGNORE INTO wp_options')) {
            preg_match("/VALUES \(\x27([^\x27]+)\x27, /", $query, $m);
            if (isset($this->options[$m[1]])) {
                return 0;
            }
            $this->options[$m[1]] = ['state' => 'pending'];
            return 1;
        }
        if (preg_match('/- (\d+)\s+WHERE post_id = (\d+).*>= (\d+)/s', $query, $m)) {
            [, $qty, $id, $min] = $m;
            if (isset($this->stock[(int) $id]) && $this->stock[(int) $id] >= (int) $min) {
                $this->stock[(int) $id] -= (int) $qty;
                return 1;
            }
            return 0;
        }
        return 1;
    }

    public function handleInsert(string $table, array $data): int
    {
        if ($table === 'wp_wc_mss_webhook_logs') {
            $this->webhookLogs[] = [$data['log_type'], $data];
        }
        return 1;
    }

    private function makeProduct(int $id): WC_Product
    {
        $test = $this;
        return new class ($id, $test) extends WC_Product {
            public function __construct(private int $id, private object $test)
            {
            }
            public function get_id(): int
            {
                return $this->id;
            }
            public function get_sku(): string
            {
                return (string) (array_search($this->id, $this->test->skuMap(), true) ?: '');
            }
            public function get_stock_quantity(): ?int
            {
                return $this->test->stockOf($this->id);
            }
            public function managing_stock(): bool
            {
                return $this->test->isManaged($this->id);
            }
            public function set_stock_status(string $s): void
            {
            }
            public function save(): int
            {
                return $this->id;
            }
        };
    }

    public function skuMap(): array
    {
        return $this->skus;
    }

    public function stockOf(int $id): int
    {
        return $this->stock[$id];
    }

    public function isManaged(int $id): bool
    {
        return $this->managed[$id] ?? true;
    }

    private function addProduct(int $id, string $sku, int $stock, bool $managed = true): void
    {
        $this->stock[$id] = $stock;
        $this->skus[$sku] = $id;
        $this->managed[$id] = $managed;
    }

    private function deliver(array $items, string $status = 'processing', int $id = 500, array $refunds = []): WP_REST_Response|WP_Error
    {
        $request = new WP_REST_Request();
        $request->set_body(json_encode(['id' => $id, 'status' => $status, 'line_items' => $items, 'refunds' => $refunds]));
        $request->set_param('store_url', self::STORE);
        return $this->receiver->handle_order_webhook($request);
    }

    private function receipt(int $id = 500): mixed
    {
        return $this->options['wc_mss_wh_order_' . md5(self::STORE . '|' . $id)] ?? null;
    }

    private function logTypes(): array
    {
        return array_column($this->webhookLogs, 0);
    }

    private function useModes(string $deduction, string $restock): void
    {
        $this->webhookSettings['deduction_mode'] = $deduction;
        $this->webhookSettings['restock_mode'] = $restock;
        WC_Multi_Store_Settings::clear_static_cache();
    }

    private function onlyRow(string $action): array
    {
        $rows = array_values(array_filter($this->approvals->rows, fn($r) => $r['action'] === $action));
        $this->assertCount(1, $rows);
        return $rows[0];
    }

    private function approveOnly(string $action): true|WP_Error
    {
        return $this->receiver->approve($this->onlyRow($action)['id']);
    }

    private function deductAutomatically(array $items, int $id = 500): void
    {
        $this->useModes('auto', 'manual');
        $this->deliver($items, 'processing', $id);
    }

    // ── modes ──────────────────────────────────────────────────────────────

    public function test_everything_waits_for_approval_by_default(): void
    {
        $this->assertSame('manual', WC_Multi_Store_Webhook_Receiver::deduction_mode([]));
        $this->assertSame('manual', WC_Multi_Store_Webhook_Receiver::restock_mode([]));
        $this->assertSame('manual', WC_Multi_Store_Webhook_Receiver::deduction_mode(['deduction_mode' => 'bogus']));
        $this->assertSame('auto', WC_Multi_Store_Webhook_Receiver::deduction_mode(['deduction_mode' => 'auto']));
        $this->assertSame('manual', WC_Multi_Store_Webhook_Receiver::restock_mode(['restock_mode' => 'bogus']));
        $this->assertSame('manual', WC_Multi_Store_Webhook_Receiver::restock_mode(['restock_mode' => 'auto']), 'returns are never automatic');
        $this->assertSame('off', WC_Multi_Store_Webhook_Receiver::restock_mode(['restock_mode' => 'off']));
    }

    public function test_an_order_waits_when_no_mode_is_saved(): void
    {
        $this->addProduct(10, 'A', 20);

        $response = $this->deliver([['sku' => 'A', 'quantity' => 3]]);

        $this->assertTrue($response->get_data()['awaiting_approval']);
        $this->assertSame(20, $this->stock[10]);
        $this->assertSame('pending', $this->onlyRow('deduct')['status']);
    }

    // ── automatic deductions ───────────────────────────────────────────────

    public function test_automatic_deduction_records_what_the_order_took(): void
    {
        $this->useModes('auto', 'manual');
        $this->addProduct(10, 'A', 20);

        $response = $this->deliver([['sku' => 'A', 'quantity' => 3]]);

        $this->assertSame(200, $response->get_status());
        $this->assertSame(17, $this->stock[10]);
        $this->assertSame([['product_id' => 10, 'sku' => 'A', 'quantity' => 3]], $this->receipt()['deducted']);
        $this->assertSame([], $this->approvals->rows, 'automatic deductions need no approval row');
    }

    public function test_an_order_whose_lines_all_fail_records_nothing_taken_when_kept(): void
    {
        $this->useModes('auto', 'manual');
        $this->addProduct(10, 'A', 20, managed: false);
        $this->addProduct(11, 'B', 5);

        $this->deliver([['sku' => 'A', 'quantity' => 1], ['sku' => 'B', 'quantity' => 0]]);

        $this->assertNull($this->receipt(), 'nothing was taken, so a later delivery may try again');
    }

    // ── manual deductions ──────────────────────────────────────────────────

    public function test_manual_deduction_waits_without_touching_stock(): void
    {
        $this->useModes('manual', 'manual');
        $this->addProduct(10, 'A', 20);
        $announced = [];
        Functions\when('do_action')->alias(function (string $hook, ...$args) use (&$announced) {
            $announced[] = [$hook, ...$args];
        });

        $response = $this->deliver([['sku' => 'A', 'quantity' => 3, 'name' => '<b>Shirt</b>']]);

        $this->assertSame(200, $response->get_status());
        $this->assertTrue($response->get_data()['awaiting_approval']);
        $this->assertSame(20, $this->stock[10]);
        $this->assertSame([], $this->queued);
        $row = $this->onlyRow('deduct');
        $this->assertSame('pending', $row['status']);
        $this->assertSame('processing', $row['order_status']);
        $this->assertSame([['product_id' => 10, 'sku' => 'A', 'quantity' => 3, 'name' => 'Shirt']], $row['lines']);
        $this->assertSame(['state' => 'awaiting_approval'], $this->receipt());
        $this->assertContains('approval_pending', $this->logTypes());
        $this->assertContains(['wc_mss_stock_approval_pending', self::STORE, 500, 'deduct'], $announced, 'listeners such as the email hear about it');
    }

    public function test_redelivering_a_waiting_order_adds_no_second_approval_but_follows_its_edits(): void
    {
        $this->useModes('manual', 'manual');
        $this->addProduct(10, 'A', 20);

        $this->deliver([['sku' => 'A', 'quantity' => 3]]);
        $response = $this->deliver([['sku' => 'A', 'quantity' => 9]], 'completed');

        $this->assertTrue($response->get_data()['duplicate']);
        $this->assertCount(1, $this->approvals->rows);
        $this->assertSame(9, $this->onlyRow('deduct')['lines'][0]['quantity'], 'nothing was taken yet, so the waiting deduction takes the edited quantity');

        $this->assertTrue($this->approveOnly('deduct'));
        $this->assertSame(11, $this->stock[10]);
        $this->assertSame(['A' => 9], $this->receipt()['ordered']);
    }

    public function test_a_failed_save_frees_the_order_for_a_retry(): void
    {
        $this->useModes('manual', 'manual');
        $this->addProduct(10, 'A', 20);
        $this->approvals->failCreate = true;

        $response = $this->deliver([['sku' => 'A', 'quantity' => 3]]);

        $this->assertInstanceOf(WP_Error::class, $response);
        $this->assertSame(503, $response->get_error_data()['status']);
        $this->assertNull($this->receipt());
    }

    public function test_approving_a_deduction_takes_the_stock_once_and_queues_it(): void
    {
        $this->useModes('manual', 'manual');
        $this->addProduct(10, 'A', 20);
        $this->deliver([['sku' => 'A', 'quantity' => 3]]);
        $id = $this->onlyRow('deduct')['id'];

        $this->assertTrue($this->receiver->approve($id, 7));
        $this->assertSame(17, $this->stock[10]);
        $this->assertSame([[10, null]], $this->queued);
        $row = $this->approvals->find($id);
        $this->assertSame('applied', $row['status']);
        $this->assertSame(7, $row['decided_by']);
        $this->assertStringContainsString('Deducted stock for 1 product(s); 0 failed.', $row['message']);
        $this->assertSame('completed', $this->receipt()['state']);

        $second = $this->receiver->approve($id, 7);
        $this->assertInstanceOf(WP_Error::class, $second);
        $this->assertSame(17, $this->stock[10], 'a second approval must not deduct again');
    }

    public function test_a_deduction_that_takes_nothing_is_failed_and_can_be_approved_again(): void
    {
        $this->useModes('manual', 'manual');
        $this->addProduct(10, 'A', 1);
        $this->deliver([['sku' => 'A', 'quantity' => 3]]);
        $id = $this->onlyRow('deduct')['id'];

        $result = $this->receiver->approve($id);

        $this->assertInstanceOf(WP_Error::class, $result);
        $this->assertSame('failed', $this->approvals->find($id)['status']);
        $this->assertStringContainsString('Insufficient stock', $this->approvals->find($id)['message']);
        $this->assertSame(1, $this->stock[10]);

        $this->stock[10] = 10;
        $this->assertTrue($this->receiver->approve($id));
        $this->assertSame(7, $this->stock[10]);
    }

    public function test_rejecting_a_deduction_keeps_the_stock_and_blocks_later_deliveries(): void
    {
        $this->useModes('manual', 'manual');
        $this->addProduct(10, 'A', 20);
        $this->deliver([['sku' => 'A', 'quantity' => 3]]);
        $id = $this->onlyRow('deduct')['id'];

        $this->assertTrue($this->receiver->reject($id, 7));
        $this->assertSame('rejected', $this->approvals->find($id)['status']);
        $this->assertSame(['state' => 'completed', 'deducted' => [], 'rejected' => true], $this->receipt());

        $this->useModes('auto', 'manual');
        $response = $this->deliver([['sku' => 'A', 'quantity' => 3]], 'completed');
        $this->assertTrue($response->get_data()['duplicate']);
        $this->assertSame(20, $this->stock[10]);

        $this->assertInstanceOf(WP_Error::class, $this->receiver->reject($id));
    }

    public function test_unknown_approvals_are_reported(): void
    {
        $this->assertSame('approval_not_found', $this->receiver->approve(99)->get_error_code());
        $this->assertSame('approval_not_found', $this->receiver->reject(99)->get_error_code());
    }

    // ── returns ────────────────────────────────────────────────────────────

    public function test_cancelling_a_waiting_order_drops_its_deduction(): void
    {
        $this->useModes('manual', 'manual');
        $this->addProduct(10, 'A', 20);
        $this->deliver([['sku' => 'A', 'quantity' => 3]]);

        $response = $this->deliver([['sku' => 'A', 'quantity' => 3]], 'cancelled');

        $this->assertSame(200, $response->get_status());
        $row = $this->onlyRow('deduct');
        $this->assertSame('rejected', $row['status']);
        $this->assertStringContainsString('became cancelled', $row['message']);
        $this->assertSame(20, $this->stock[10]);
        $this->assertNull($this->approvals->find_for_order(self::STORE, 500, 'restock'));
        $this->assertTrue($this->receipt()['rejected']);
    }

    public function test_cancelling_an_order_while_it_is_being_approved_is_retried(): void
    {
        $this->useModes('manual', 'manual');
        $this->addProduct(10, 'A', 20);
        $this->deliver([['sku' => 'A', 'quantity' => 3]]);
        $id = $this->onlyRow('deduct')['id'];
        $this->approvals->rows[$id]['status'] = 'processing';

        $response = $this->deliver([['sku' => 'A', 'quantity' => 3]], 'cancelled');

        $this->assertInstanceOf(WP_Error::class, $response);
        $this->assertSame(503, $response->get_error_data()['status']);
        $this->assertSame('processing', $this->approvals->find($id)['status']);
        $this->assertSame(['state' => 'awaiting_approval'], $this->receipt(), 'the approval in progress keeps the order');
    }

    public function test_an_unexpected_error_while_approving_fails_the_row(): void
    {
        $this->addProduct(10, 'A', 20);
        $this->deductAutomatically([['sku' => 'A', 'quantity' => 3]]);
        $this->deliver([['sku' => 'A', 'quantity' => 3]], 'cancelled');
        $id = $this->onlyRow('restock')['id'];
        Functions\when('wc_get_product')->alias(function () {
            throw new RuntimeException('database went away');
        });

        $result = $this->receiver->approve($id);

        $this->assertSame('approval_failed', $result->get_error_code());
        $this->assertSame('failed', $this->approvals->find($id)['status']);
        $this->assertStringContainsString('database went away', $this->approvals->find($id)['message']);
    }

    public function test_a_return_waits_and_gives_back_exactly_what_was_taken(): void
    {
        $this->addProduct(10, 'A', 20);
        $this->deductAutomatically([['sku' => 'A', 'quantity' => 3]]);
        $this->queued = [];

        // A cancelled order's payload is not trusted for quantities.
        $response = $this->deliver([['sku' => 'A', 'quantity' => 50]], 'refunded');

        $this->assertTrue($response->get_data()['awaiting_approval']);
        $this->assertSame(17, $this->stock[10], 'nothing is returned before approval');
        $row = $this->onlyRow('restock');
        $this->assertSame('pending', $row['status']);
        $this->assertSame('refunded', $row['order_status']);
        $this->assertSame('', $row['note']);
        $this->assertSame(3, $row['lines'][0]['quantity']);

        $this->assertTrue($this->receiver->approve($row['id'], 3));
        $this->assertSame(20, $this->stock[10]);
        $this->assertSame([true], $this->flagDuringIncrease, 'the loop guard is raised while stock is returned');
        $this->assertFalse(WC_Multi_Store_Webhook_Receiver::$is_processing_webhook);
        $this->assertSame([[10, null]], $this->queued);
        $row = $this->approvals->find($row['id']);
        $this->assertSame('applied', $row['status']);
        $this->assertSame('Returned stock for 1 product.', $row['message']);
        $this->assertContains('stock_restored', $this->logTypes());
        $this->assertSame([], array_filter(array_keys($this->options), fn($k) => str_starts_with($k, 'wc_mss_wh_stock_pending_')), 'the return job is finished');
        $this->assertSame([['product_id' => 10, 'sku' => 'A', 'quantity' => 3]], $this->receipt()['deducted']);
        $this->assertSame([10 => 3], $this->receipt()['returned'], 'the receipt remembers what came back');
    }

    public function test_an_order_is_returned_only_once(): void
    {
        $this->addProduct(10, 'A', 20);
        $this->deductAutomatically([['sku' => 'A', 'quantity' => 3]]);

        $this->deliver([['sku' => 'A', 'quantity' => 3]], 'cancelled');
        $this->approveOnly('restock');
        $response = $this->deliver([['sku' => 'A', 'quantity' => 3]], 'refunded');

        $this->assertTrue($response->get_data()['duplicate']);
        $this->assertSame(20, $this->stock[10]);
    }

    public function test_only_the_lines_that_were_deducted_are_returned(): void
    {
        $this->addProduct(10, 'A', 20);
        $this->addProduct(11, 'B', 1);
        $this->deductAutomatically([['sku' => 'A', 'quantity' => 3], ['sku' => 'B', 'quantity' => 5]]);
        $this->assertSame(1, $this->stock[11], 'B had too little stock and was not deducted');

        $this->deliver([['sku' => 'A', 'quantity' => 3], ['sku' => 'B', 'quantity' => 5]], 'cancelled');
        $this->approveOnly('restock');

        $this->assertSame(20, $this->stock[10]);
        $this->assertSame(1, $this->stock[11]);
    }

    public function test_rejecting_a_return_keeps_the_stock(): void
    {
        $this->addProduct(10, 'A', 20);
        $this->deductAutomatically([['sku' => 'A', 'quantity' => 3]]);
        $this->deliver([['sku' => 'A', 'quantity' => 3]], 'cancelled');
        $row = $this->onlyRow('restock');

        $this->assertTrue($this->receiver->reject($row['id']));
        $this->assertSame(17, $this->stock[10]);
        $this->assertSame(['state' => 'completed', 'deductions_uncertain' => false, 'deducted' => [['product_id' => 10, 'sku' => 'A', 'quantity' => 3]], 'ordered' => ['A' => 3]], $this->receipt(), 'rejecting a return leaves the order receipt alone');
    }

    public function test_an_order_handled_before_this_feature_always_needs_a_person(): void
    {
        $this->addProduct(10, 'A', 20);
        $this->options['wc_mss_wh_order_' . md5(self::STORE . '|500')] = ['state' => 'completed'];

        $response = $this->deliver([['sku' => 'A', 'quantity' => 2]], 'cancelled');

        $this->assertTrue($response->get_data()['awaiting_approval']);
        $this->assertSame(20, $this->stock[10]);
        $row = $this->onlyRow('restock');
        $this->assertSame([['product_id' => 10, 'sku' => 'A', 'quantity' => 2, 'name' => '']], $row['lines']);
        $this->assertStringContainsString('Check the quantities', $row['note']);

        $this->assertTrue($this->receiver->approve($row['id']));
        $this->assertSame(22, $this->stock[10], 'with nothing recorded, the person decides the quantities');
    }

    public function test_an_order_that_never_took_stock_has_nothing_to_return(): void
    {
        $this->addProduct(10, 'A', 20);

        $response = $this->deliver([['sku' => 'A', 'quantity' => 2]], 'cancelled');

        $this->assertSame(200, $response->get_status());
        $this->assertStringContainsString('nothing to return', $response->get_data()['message']);
        $this->assertSame([], $this->approvals->rows);
        $this->assertSame(20, $this->stock[10]);
    }

    public function test_an_order_whose_deduction_took_nothing_has_nothing_to_return(): void
    {
        $this->addProduct(10, 'A', 20);
        $this->options['wc_mss_wh_order_' . md5(self::STORE . '|500')] = ['state' => 'completed', 'deducted' => []];

        $this->deliver([['sku' => 'A', 'quantity' => 2]], 'cancelled');

        $this->assertSame([], $this->approvals->rows);
        $this->assertSame(20, $this->stock[10]);
    }

    public function test_a_return_while_the_deduction_is_still_running_is_retried_later(): void
    {
        $this->addProduct(10, 'A', 20);
        $this->options['wc_mss_wh_order_' . md5(self::STORE . '|500')] = ['state' => 'pending'];

        $response = $this->deliver([['sku' => 'A', 'quantity' => 2]], 'cancelled');

        $this->assertInstanceOf(WP_Error::class, $response);
        $this->assertSame(503, $response->get_error_data()['status']);
        $this->assertSame([], $this->approvals->rows);
    }

    public function test_a_return_while_stock_is_still_being_queued_uses_the_queued_job(): void
    {
        $this->addProduct(10, 'A', 17);
        $key = md5(self::STORE . '|500');
        $this->options['wc_mss_wh_order_' . $key] = ['state' => 'pending'];
        $this->options['wc_mss_wh_stock_pending_' . $key] = [
            'products' => [10 => [self::STORE]],
            'product_data' => [10 => ['product_id' => 10, 'sku' => 'A', 'quantity' => 3, 'new_stock' => 17]],
            'order_id' => 500, 'store_url' => self::STORE, 'dedup_key' => 'x', 'deductions_uncertain' => false,
        ];

        $this->deliver([['sku' => 'A', 'quantity' => 2]], 'cancelled');
        $this->approveOnly('restock');

        $this->assertSame(20, $this->stock[10]);
        $this->assertSame([['product_id' => 10, 'sku' => 'A', 'quantity' => 3]], $this->onlyRow('restock')['lines']);
    }

    public function test_a_product_that_no_longer_manages_stock_fails_the_return(): void
    {
        $this->addProduct(10, 'A', 20);
        $this->deductAutomatically([['sku' => 'A', 'quantity' => 3]]);
        $this->managed[10] = false;
        $this->deliver([['sku' => 'A', 'quantity' => 3]], 'cancelled');

        $this->assertInstanceOf(WP_Error::class, $this->approveOnly('restock'));

        $row = $this->onlyRow('restock');
        $this->assertSame('failed', $row['status']);
        $this->assertStringContainsString('does not manage stock', $row['message']);
        $this->assertSame(17, $this->stock[10]);

        $this->managed[10] = true;
        $this->assertTrue($this->receiver->approve($row['id']));
        $this->assertSame(20, $this->stock[10]);
    }

    public function test_a_deleted_product_is_reported_in_the_return(): void
    {
        $this->addProduct(10, 'A', 20);
        $this->deductAutomatically([['sku' => 'A', 'quantity' => 3]]);
        $this->deliver([], 'cancelled');
        unset($this->stock[10], $this->skus['A']);

        $this->approveOnly('restock');

        $row = $this->onlyRow('restock');
        $this->assertSame('failed', $row['status']);
        $this->assertStringContainsString('SKU "A" not found', $row['message']);
    }

    public function test_returns_can_be_turned_off(): void
    {
        $this->addProduct(10, 'A', 20);
        $this->deductAutomatically([['sku' => 'A', 'quantity' => 3]]);
        $this->useModes('auto', 'off');

        $response = $this->deliver([['sku' => 'A', 'quantity' => 3]], 'cancelled', refunds: [['id' => 9]]);

        $this->assertSame('Order status not configured for stock sync.', $response->get_data()['message']);
        $this->assertSame([], $this->approvals->rows);
        $this->assertSame([], $this->refundReads, 'refunds are not read either');
        $this->assertSame(17, $this->stock[10]);
    }

    public function test_only_the_chosen_statuses_return_stock(): void
    {
        $this->webhookSettings['restock_statuses'] = ['failed'];
        $this->addProduct(10, 'A', 20);
        $this->deductAutomatically([['sku' => 'A', 'quantity' => 3]]);

        $this->deliver([['sku' => 'A', 'quantity' => 3]], 'cancelled');
        $this->assertSame([], $this->approvals->rows);

        $this->deliver([['sku' => 'A', 'quantity' => 3]], 'failed');
        $this->assertTrue($this->approveOnly('restock'));
        $this->assertSame(20, $this->stock[10]);
    }

    public function test_a_corrupt_status_list_falls_back_to_cancelled_and_refunded(): void
    {
        $this->webhookSettings['restock_statuses'] = 'cancelled';
        $this->addProduct(10, 'A', 20);
        $this->deductAutomatically([['sku' => 'A', 'quantity' => 3]]);

        $this->deliver([], 'refunded');

        $this->assertSame('pending', $this->onlyRow('restock')['status']);
    }

    public function test_a_return_from_an_unregistered_store_is_rejected(): void
    {
        $request = new WP_REST_Request();
        $request->set_body(json_encode(['id' => 500, 'status' => 'cancelled', 'line_items' => []]));
        $request->set_param('store_url', 'https://stranger.example.com');

        $response = $this->receiver->handle_order_webhook($request);

        $this->assertSame('unknown_store', $response->get_error_code());
        $this->assertSame([], $this->approvals->rows);
    }

    // ── partial refunds ────────────────────────────────────────────────────

    public function test_a_partial_refund_waits_with_the_refunded_products(): void
    {
        $this->addProduct(10, 'A', 20);
        $this->addProduct(11, 'B', 20);
        $this->deductAutomatically([['sku' => 'A', 'quantity' => 3], ['sku' => 'B', 'quantity' => 2]]);
        $this->refunds[71] = [['sku' => 'A', 'quantity' => 1, 'name' => 'Shirt']];

        $response = $this->deliver([['sku' => 'A', 'quantity' => 3], ['sku' => 'B', 'quantity' => 2]], 'completed', refunds: [['id' => 71, 'total' => '-10.00']]);

        $this->assertTrue($response->get_data()['duplicate'], 'the order itself was already handled');
        $this->assertSame([[self::STORE, 500, 71]], $this->refundReads);
        $rows = array_values($this->approvals->rows);
        $this->assertCount(1, $rows);
        $this->assertSame(71, $rows[0]['refund_id']);
        $this->assertSame('pending', $rows[0]['status']);
        $this->assertSame([['product_id' => 10, 'sku' => 'A', 'quantity' => 1, 'name' => 'Shirt']], $rows[0]['lines']);
        $this->assertSame(17, $this->stock[10]);

        $this->assertTrue($this->receiver->approve($rows[0]['id']));
        $this->assertSame(18, $this->stock[10]);
        $this->assertSame(18, $this->stock[11]);
    }

    public function test_a_refund_is_read_and_recorded_once(): void
    {
        $this->addProduct(10, 'A', 20);
        $this->deductAutomatically([['sku' => 'A', 'quantity' => 3]]);
        $this->refunds[71] = [['sku' => 'A', 'quantity' => 1]];
        $this->refunds[72] = [['sku' => 'A', 'quantity' => 1]];

        $this->deliver([['sku' => 'A', 'quantity' => 3]], 'completed', refunds: [['id' => 71]]);
        $this->deliver([['sku' => 'A', 'quantity' => 3]], 'completed', refunds: [['id' => 72], ['id' => 71]]);

        $this->assertSame([71, 72], array_column($this->refundReads, 2));
        $this->assertCount(2, $this->approvals->rows);
    }

    public function test_refunds_never_return_more_than_the_order_took(): void
    {
        $this->addProduct(10, 'A', 20);
        $this->deductAutomatically([['sku' => 'A', 'quantity' => 3]]);
        $this->refunds[71] = [['sku' => 'A', 'quantity' => 2]];
        $this->refunds[72] = [['sku' => 'A', 'quantity' => 2]];
        $this->deliver([['sku' => 'A', 'quantity' => 3]], 'completed', refunds: [['id' => 71], ['id' => 72]]);
        [$first, $second] = array_column(array_values($this->approvals->rows), 'id');

        $this->assertTrue($this->receiver->approve($first));
        $this->assertTrue($this->receiver->approve($second));

        $this->assertSame(20, $this->stock[10], 'only 1 of the second refund was still owed');
        $this->assertSame([10 => 3], $this->receipt()['returned']);
    }

    public function test_a_full_refund_after_a_partial_one_returns_only_the_rest(): void
    {
        $this->addProduct(10, 'A', 20);
        $this->deductAutomatically([['sku' => 'A', 'quantity' => 3]]);
        $this->refunds[71] = [['sku' => 'A', 'quantity' => 1]];
        $this->deliver([['sku' => 'A', 'quantity' => 3]], 'completed', refunds: [['id' => 71]]);
        $this->approveOnly('restock');
        $this->assertSame(18, $this->stock[10]);

        $this->deliver([['sku' => 'A', 'quantity' => 3]], 'refunded', refunds: [['id' => 71], ['id' => 80]]);

        $full = $this->approvals->find_for_order(self::STORE, 500, 'restock');
        $this->assertSame(2, $full['lines'][0]['quantity'], 'the whole-order return offers what is left');
        $this->assertSame([71], array_column($this->refundReads, 2), 'a refunded order is handled as a whole');
        $this->assertTrue($this->receiver->approve($full['id']));
        $this->assertSame(20, $this->stock[10]);
    }

    public function test_a_refund_of_money_only_is_recorded_without_waiting(): void
    {
        $this->addProduct(10, 'A', 20);
        $this->deductAutomatically([['sku' => 'A', 'quantity' => 3]]);
        $this->refunds[71] = [];

        $this->deliver([['sku' => 'A', 'quantity' => 3]], 'completed', refunds: [['id' => 71]]);

        $row = array_values($this->approvals->rows)[0];
        $this->assertSame('applied', $row['status']);
        $this->assertSame('This refund returned no products.', $row['message']);
        $this->assertSame(0, $this->approvals->count('pending'));
    }

    public function test_an_unreadable_refund_is_read_again_on_approval(): void
    {
        $this->addProduct(10, 'A', 20);
        $this->deductAutomatically([['sku' => 'A', 'quantity' => 3]]);

        $this->deliver([['sku' => 'A', 'quantity' => 3]], 'completed', refunds: [['id' => 71]]);
        $row = array_values($this->approvals->rows)[0];
        $this->assertSame('pending', $row['status']);
        $this->assertSame([], $row['lines']);
        $this->assertStringContainsString('Refund not found', $row['note']);

        $failed = $this->receiver->approve($row['id']);
        $this->assertSame('refund_unreadable', $failed->get_error_code());
        $this->assertSame('failed', $this->approvals->find($row['id'])['status']);

        $this->refunds[71] = [['sku' => 'A', 'quantity' => 2]];
        $this->assertTrue($this->receiver->approve($row['id']));
        $this->assertSame(19, $this->stock[10]);
        $this->assertSame(2, $this->approvals->find($row['id'])['lines'][0]['quantity']);
    }

    public function test_a_refund_on_an_order_that_took_nothing_is_ignored(): void
    {
        $this->refunds[71] = [['sku' => 'A', 'quantity' => 1]];

        $this->deliver([], 'on-hold', refunds: [['id' => 71]]);

        $this->assertSame([], $this->refundReads);
        $this->assertSame([], $this->approvals->rows);
    }

    public function test_a_refund_waits_until_the_deduction_is_decided(): void
    {
        $this->useModes('manual', 'manual');
        $this->addProduct(10, 'A', 20);
        $this->deliver([['sku' => 'A', 'quantity' => 3]]);
        $this->refunds[71] = [['sku' => 'A', 'quantity' => 1]];
        $this->deliver([['sku' => 'A', 'quantity' => 3]], 'processing', refunds: [['id' => 71]]);
        $refund = $this->approvals->find_for_order(self::STORE, 500, 'restock', 71);

        $early = $this->receiver->approve($refund['id']);
        $this->assertSame('deduction_waiting', $early->get_error_code());
        $this->assertSame('pending', $this->approvals->find($refund['id'])['status'], 'it can be approved later');

        $this->assertTrue($this->approveOnly('deduct'));
        $this->assertTrue($this->receiver->approve($refund['id']));
        $this->assertSame(18, $this->stock[10]);
    }

    public function test_a_refund_after_a_rejected_deduction_returns_nothing(): void
    {
        $this->useModes('manual', 'manual');
        $this->addProduct(10, 'A', 20);
        $this->deliver([['sku' => 'A', 'quantity' => 3]]);
        $this->receiver->reject($this->onlyRow('deduct')['id']);
        $this->refunds[71] = [['sku' => 'A', 'quantity' => 1]];
        $this->deliver([['sku' => 'A', 'quantity' => 3]], 'processing', refunds: [['id' => 71]]);

        $refund = $this->approvals->find_for_order(self::STORE, 500, 'restock', 71);
        $this->assertTrue($this->receiver->approve($refund['id']));

        $this->assertSame(20, $this->stock[10]);
        $this->assertStringContainsString('Nothing to return', $this->approvals->find($refund['id'])['message']);
    }

    // ── edited orders ──────────────────────────────────────────────────────

    private function edits(): array
    {
        return array_values(array_filter($this->approvals->rows, fn($r) => str_starts_with($r['action'], 'edit_')));
    }

    public function test_an_order_edited_to_take_more_waits_for_the_difference(): void
    {
        $this->addProduct(10, 'A', 20);
        $this->deductAutomatically([['sku' => 'A', 'quantity' => 3]]);
        $announced = [];
        Functions\when('do_action')->alias(function (string $hook, ...$args) use (&$announced) {
            $announced[] = [$hook, ...$args];
        });

        $response = $this->deliver([['sku' => 'A', 'quantity' => 5]]);

        $this->assertTrue($response->get_data()['duplicate']);
        $this->assertSame(17, $this->stock[10], 'nothing changes before approval, even in automatic mode');
        [$edit] = $this->edits();
        $this->assertSame('edit_deduct', $edit['action']);
        $this->assertSame(1, $edit['refund_id'], 'the first edit of the order');
        $this->assertSame([['product_id' => 10, 'sku' => 'A', 'quantity' => 2, 'name' => '']], $edit['lines']);
        $this->assertStringContainsString('edited on the remote store (edit 1)', $edit['note']);
        $this->assertContains(['wc_mss_stock_approval_pending', self::STORE, 500, 'edit_deduct'], $announced);
        $this->assertSame(['A' => 5], $this->receipt()['ordered']);

        $this->queued = [];
        $this->assertTrue($this->receiver->approve($edit['id']));
        $this->assertSame(15, $this->stock[10]);
        $this->assertSame([[10, null]], $this->queued, 'the new stock goes to every store');
        $this->assertSame([['product_id' => 10, 'sku' => 'A', 'quantity' => 2]], $this->receipt()['added']);
        $this->assertSame([], array_filter(array_keys($this->options), fn($k) => str_starts_with($k, 'wc_mss_wh_stock_pending_')));
    }

    public function test_an_order_edited_to_take_less_waits_to_return_the_difference(): void
    {
        $this->addProduct(10, 'A', 20);
        $this->addProduct(11, 'B', 20);
        $this->deductAutomatically([['sku' => 'A', 'quantity' => 3], ['sku' => 'B', 'quantity' => 1]]);

        // A down by one, B removed, C added.
        $this->addProduct(12, 'C', 20);
        $this->deliver([['sku' => 'A', 'quantity' => 2], ['sku' => 'C', 'quantity' => 4]]);

        $byAction = array_column($this->edits(), null, 'action');
        $this->assertSame([['product_id' => 12, 'sku' => 'C', 'quantity' => 4, 'name' => '']], $byAction['edit_deduct']['lines']);
        $this->assertSame(
            [['product_id' => 10, 'sku' => 'A', 'quantity' => 1, 'name' => ''], ['product_id' => 11, 'sku' => 'B', 'quantity' => 1, 'name' => '']],
            $byAction['edit_restock']['lines']
        );

        $this->assertTrue($this->receiver->approve($byAction['edit_restock']['id']));
        $this->assertSame([18, 20], [$this->stock[10], $this->stock[11]]);
        $this->assertTrue($this->receiver->approve($byAction['edit_deduct']['id']));
        $this->assertSame(16, $this->stock[12]);
    }

    public function test_an_unchanged_or_reordered_delivery_records_no_edit(): void
    {
        $this->addProduct(10, 'A', 20);
        $this->addProduct(11, 'B', 20);
        $this->deductAutomatically([['sku' => 'A', 'quantity' => 3], ['sku' => 'B', 'quantity' => 1]]);

        $this->deliver([['sku' => 'B', 'quantity' => 1], ['sku' => 'A', 'quantity' => 1], ['sku' => 'A', 'quantity' => 2]], 'completed');

        $this->assertSame([], $this->edits());
    }

    public function test_each_edit_is_compared_with_the_one_before(): void
    {
        $this->addProduct(10, 'A', 20);
        $this->deductAutomatically([['sku' => 'A', 'quantity' => 3]]);

        $this->deliver([['sku' => 'A', 'quantity' => 5]]);
        $this->deliver([['sku' => 'A', 'quantity' => 5]]);
        $this->deliver([['sku' => 'A', 'quantity' => 4]]);

        $edits = $this->edits();
        $this->assertSame([['edit_deduct', 1, 2], ['edit_restock', 2, 1]], array_map(fn($r) => [$r['action'], $r['refund_id'], $r['lines'][0]['quantity']], $edits));
        $this->assertSame(2, $this->receipt()['edits']);
    }

    public function test_a_return_after_an_approved_edit_gives_back_the_extra_too(): void
    {
        $this->addProduct(10, 'A', 20);
        $this->deductAutomatically([['sku' => 'A', 'quantity' => 3]]);
        $this->deliver([['sku' => 'A', 'quantity' => 5]]);
        $this->assertTrue($this->receiver->approve($this->edits()[0]['id']));
        $this->assertSame(15, $this->stock[10]);

        $this->deliver([['sku' => 'A', 'quantity' => 5]], 'cancelled');
        $return = $this->onlyRow('restock');

        $this->assertSame([['product_id' => 10, 'sku' => 'A', 'quantity' => 5]], $return['lines']);
        $this->assertTrue($this->receiver->approve($return['id']));
        $this->assertSame(20, $this->stock[10]);
    }

    public function test_an_edit_that_took_less_never_returns_more_than_was_taken(): void
    {
        $this->addProduct(10, 'A', 20);
        $this->deductAutomatically([['sku' => 'A', 'quantity' => 3]]);
        $this->deliver([['sku' => 'A', 'quantity' => 1]]);
        $this->deliver([['sku' => 'A', 'quantity' => 1]], 'cancelled');

        $this->assertTrue($this->approveOnly('restock'));
        $this->assertTrue($this->approveOnly('edit_restock'));

        $this->assertSame(20, $this->stock[10]);
        $this->assertStringContainsString('Nothing to return', $this->onlyRow('edit_restock')['message']);
    }

    public function test_an_edit_waiting_when_the_order_is_cancelled_is_not_deducted(): void
    {
        $this->addProduct(10, 'A', 20);
        $this->deductAutomatically([['sku' => 'A', 'quantity' => 3]]);
        $this->deliver([['sku' => 'A', 'quantity' => 5]]);
        $this->deliver([['sku' => 'A', 'quantity' => 5]], 'cancelled');

        $result = $this->approveOnly('edit_deduct');

        $this->assertSame('order_returned', $result->get_error_code());
        $this->assertSame('rejected', $this->onlyRow('edit_deduct')['status']);
        $this->assertSame(17, $this->stock[10]);
    }

    public function test_an_edit_that_cannot_be_deducted_fails_and_can_be_tried_again(): void
    {
        $this->addProduct(10, 'A', 4);
        $this->deductAutomatically([['sku' => 'A', 'quantity' => 3]]);
        $this->deliver([['sku' => 'A', 'quantity' => 6]]);

        $this->assertInstanceOf(WP_Error::class, $this->approveOnly('edit_deduct'));
        $this->assertSame('failed', $this->onlyRow('edit_deduct')['status']);
        $this->assertStringContainsString('Insufficient stock', $this->onlyRow('edit_deduct')['message']);

        $this->stock[10] = 10;
        $this->assertTrue($this->approveOnly('edit_deduct'));
        $this->assertSame(7, $this->stock[10]);
    }

    public function test_rejecting_an_edit_keeps_the_stock(): void
    {
        $this->addProduct(10, 'A', 20);
        $this->deductAutomatically([['sku' => 'A', 'quantity' => 3]]);
        $this->deliver([['sku' => 'A', 'quantity' => 5]]);

        $this->assertTrue($this->receiver->reject($this->edits()[0]['id']));

        $this->assertSame(17, $this->stock[10]);
        $this->assertArrayNotHasKey('added', $this->receipt());
    }

    public function test_orders_from_before_edits_were_tracked_start_from_the_next_delivery(): void
    {
        $this->addProduct(10, 'A', 20);
        $this->options['wc_mss_wh_order_' . md5(self::STORE . '|500')] = ['state' => 'completed', 'deducted' => [['product_id' => 10, 'sku' => 'A', 'quantity' => 3]]];

        $this->deliver([['sku' => 'A', 'quantity' => 5]]);
        $this->assertSame([], $this->edits(), 'what was ordered before is unknown');
        $this->assertSame(['A' => 5], $this->receipt()['ordered']);

        $this->deliver([['sku' => 'A', 'quantity' => 6]]);
        $this->assertSame(1, $this->edits()[0]['lines'][0]['quantity']);
    }

    public function test_edits_are_ignored_for_rejected_and_failed_to_save_orders(): void
    {
        $this->useModes('manual', 'manual');
        $this->addProduct(10, 'A', 20);
        $this->deliver([['sku' => 'A', 'quantity' => 3]]);
        $this->receiver->reject($this->onlyRow('deduct')['id']);
        $this->deliver([['sku' => 'A', 'quantity' => 5]]);
        $this->assertSame([], $this->edits(), 'a rejected order took nothing');

        $this->deductAutomatically([['sku' => 'A', 'quantity' => 3]], 501);
        $this->approvals->failCreate = true;
        $this->deliver([['sku' => 'A', 'quantity' => 5]], 'processing', 501);
        $this->assertSame(['A' => 3], $this->receipt(501)['ordered'], 'the difference is found again on the next delivery');
    }

    // ── orders found by the order import ───────────────────────────────────

    public function test_a_missed_order_is_held_for_approval_even_in_automatic_mode(): void
    {
        $this->useModes('auto', 'manual');
        $this->addProduct(10, 'A', 20);

        $kind = $this->receiver->reconcile_order(self::STORE . '/', 500, 'processing', [['sku' => 'A', 'quantity' => 3]]);

        $this->assertSame('deduct', $kind);
        $this->assertSame(20, $this->stock[10]);
        $row = $this->onlyRow('deduct');
        $this->assertStringContainsString('No webhook delivered this order', $row['note']);
        $this->assertSame(['state' => 'awaiting_approval'], $this->receipt());

        // The webhook arriving late must not deduct it as well.
        $response = $this->deliver([['sku' => 'A', 'quantity' => 3]]);
        $this->assertTrue($response->get_data()['duplicate']);
        $this->assertSame(20, $this->stock[10]);
    }

    public function test_an_order_a_webhook_already_handled_is_left_alone(): void
    {
        $this->addProduct(10, 'A', 20);
        $this->deductAutomatically([['sku' => 'A', 'quantity' => 3]]);

        $this->assertSame('', $this->receiver->reconcile_order(self::STORE, 500, 'completed', [['sku' => 'A', 'quantity' => 3]]));
        $this->assertSame([], $this->approvals->rows);
        $this->assertSame(17, $this->stock[10]);
    }

    public function test_a_missed_cancellation_offers_the_return(): void
    {
        $this->addProduct(10, 'A', 20);
        $this->deductAutomatically([['sku' => 'A', 'quantity' => 3]]);

        $this->assertSame('restock', $this->receiver->reconcile_order(self::STORE, 500, 'cancelled', [['sku' => 'A', 'quantity' => 3]]));
        $this->assertStringContainsString('No webhook delivered', $this->onlyRow('restock')['note']);
        $this->assertSame('', $this->receiver->reconcile_order(self::STORE, 500, 'cancelled', []), 'only once');
    }

    public function test_reconciling_skips_orders_that_need_nothing(): void
    {
        $this->addProduct(10, 'A', 20);

        $this->assertSame('', $this->receiver->reconcile_order(self::STORE, 500, 'pending', [['sku' => 'A', 'quantity' => 3]]), 'not a trigger status');
        $this->assertSame('', $this->receiver->reconcile_order(self::STORE, 500, 'cancelled', [['sku' => 'A', 'quantity' => 3]]), 'nothing was taken');
        $this->assertSame('', $this->receiver->reconcile_order(self::STORE, 0, 'processing', [['sku' => 'A', 'quantity' => 3]]));
        $this->assertSame('', $this->receiver->reconcile_order(self::STORE, 501, 'processing', []));
        $this->webhookSettings['enabled'] = false;
        WC_Multi_Store_Settings::clear_static_cache();
        $this->assertSame('', $this->receiver->reconcile_order(self::STORE, 502, 'processing', [['sku' => 'A', 'quantity' => 3]]));
        $this->assertSame([], $this->approvals->rows);
    }
}
