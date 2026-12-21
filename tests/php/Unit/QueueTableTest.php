<?php
/**
 * Unit tests for WC_Multi_Store_Queue_Table
 */

use Brain\Monkey;
use Brain\Monkey\Functions;

class QueueTableTest extends WC_Multi_Store_TestCase
{
    private function expectEnqueueLock($wpdb): void
    {
        $wpdb->shouldReceive('get_var')->twice()->andReturn(1);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Functions\when('current_time')->justReturn('2024-06-15 12:00:00');
        Functions\when('wp_json_encode')->alias(fn($v) => json_encode($v));
        Functions\when('get_option')->justReturn([]);
        Functions\when('update_option')->justReturn(true);
        Functions\when('do_action')->justReturn(null);
    }

    // ─── Class structure ───────────────────────────

    public function test_class_exists(): void
    {
        $this->assertTrue(class_exists('WC_Multi_Store_Queue_Table'));
    }

    public function test_table_name_constant(): void
    {
        $this->assertEquals('wc_mss_queue', WC_Multi_Store_Queue_Table::TABLE_NAME);
    }

    public function test_db_version_constant(): void
    {
        $this->assertEquals('1.2', WC_Multi_Store_Queue_Table::DB_VERSION);
    }

    public function test_has_required_methods(): void
    {
        $methods = [
            'create_table', 'add', 'get_next_batch',
            'mark_processing', 'mark_completed', 'mark_failed',
            'get_stats', 'get_recent_items', 'cleanup', 'clear_all',
            'reset_stuck_items',
            'retry_item', 'retry_failed_items', 'clear_failed', 'clear_completed', 'clear_pending',
        ];

        foreach ($methods as $method) {
            $this->assertTrue(
                method_exists('WC_Multi_Store_Queue_Table', $method),
                "Missing method: {$method}"
            );
        }
    }

    // ─── add ───────────────────────────────────────

    public function test_add_inserts_new_item(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->insert_id = 1;
        $this->expectEnqueueLock($wpdb);

        // No existing item
        $wpdb->shouldReceive('prepare')->andReturn('SELECT ...');
        $wpdb->shouldReceive('get_row')->once()->andReturn(null);

        // Insert new item
        $wpdb->shouldReceive('insert')
            ->once()
            ->with(
                'wp_wc_mss_queue',
                \Mockery::on(fn($data) =>
                    $data['product_id'] === 42
                    && $data['store_url'] === 'https://store.com'
                    && $data['sync_type'] === 'full_product'
                    && $data['priority'] === 5
                    && $data['status'] === 'pending'
                    && $data['attempts'] === 0
                ),
                \Mockery::type('array')
            )
            ->andReturn(true);

        $result = WC_Multi_Store_Queue_Table::add(42, 'https://store.com');

        $this->assertEquals(1, $result);
    }

    public function test_add_returns_existing_id_for_duplicate(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $this->expectEnqueueLock($wpdb);

        // Existing pending item
        $wpdb->shouldReceive('prepare')->andReturn('SELECT ...');
        $wpdb->shouldReceive('get_row')
            ->once()
            ->andReturn(['id' => 99, 'status' => 'pending']);

        // No update since default priority
        $result = WC_Multi_Store_Queue_Table::add(42, 'https://store.com');

        $this->assertEquals(99, $result);
    }

    public function test_add_updates_priority_for_high_priority_duplicate(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $this->expectEnqueueLock($wpdb);

        $wpdb->shouldReceive('prepare')->andReturn('SELECT ...');
        $wpdb->shouldReceive('get_row')
            ->once()
            ->andReturn(['id' => 99, 'status' => 'pending']);

        // Should update priority when new priority < 5
        $wpdb->shouldReceive('update')
            ->once()
            ->with(
                'wp_wc_mss_queue',
                \Mockery::on(fn($data) => $data['priority'] === 1),
                ['id' => 99, 'status' => 'pending'],
                \Mockery::type('array'),
                ['%d', '%s']
            )
            ->andReturn(1);

        $result = WC_Multi_Store_Queue_Table::add(42, 'https://store.com', 'full_product', 1, 'manual_sync');

        $this->assertEquals(99, $result);
    }

    public function test_add_upgrades_sync_type_when_pending_row_is_narrower(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $this->expectEnqueueLock($wpdb);

        $wpdb->shouldReceive('prepare')->andReturn('SELECT ...');
        $wpdb->shouldReceive('get_row')
            ->once()
            ->andReturn(['id' => 99, 'status' => 'pending', 'sync_type' => 'quantity']);

        // The merged run must send the broader payload, not the narrow one.
        $wpdb->shouldReceive('update')
            ->once()
            ->with(
                'wp_wc_mss_queue',
                \Mockery::on(fn($data) => ($data['sync_type'] ?? '') === 'full_product'),
                ['id' => 99, 'status' => 'pending'],
                \Mockery::type('array'),
                ['%d', '%s']
            )
            ->andReturn(1);

        $result = WC_Multi_Store_Queue_Table::add(42, 'https://store.com', 'full_product');

        $this->assertEquals(99, $result);
    }

    public function test_add_returns_false_when_promoting_a_pending_row_fails(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $this->expectEnqueueLock($wpdb);
        $wpdb->shouldReceive('prepare')->andReturn('SELECT ...');
        $wpdb->shouldReceive('get_row')->once()
            ->andReturn(['id' => 99, 'status' => 'pending', 'sync_type' => 'quantity']);
        $wpdb->shouldReceive('update')->once()->andReturn(false);

        $this->assertFalse(WC_Multi_Store_Queue_Table::add(42, 'https://store.com', 'full_product'));
    }

    public function test_add_inserts_if_worker_claims_row_before_promotion(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->insert_id = 100;
        $this->expectEnqueueLock($wpdb);
        $wpdb->shouldReceive('prepare')->andReturn('SELECT ...');
        $wpdb->shouldReceive('get_row')->once()
            ->andReturn(['id' => 99, 'status' => 'pending', 'sync_type' => 'quantity']);
        $wpdb->shouldReceive('update')->once()->with(
            'wp_wc_mss_queue',
            ['sync_type' => 'full_product'],
            ['id' => 99, 'status' => 'pending'],
            ['%s'],
            ['%d', '%s']
        )->andReturn(0);
        $wpdb->shouldReceive('insert')->once()->with(
            'wp_wc_mss_queue',
            \Mockery::on(fn($data) => $data['sync_type'] === 'full_product' && $data['status'] === 'pending'),
            \Mockery::type('array')
        )->andReturn(1);

        $this->assertSame(100, WC_Multi_Store_Queue_Table::add(42, 'https://store.com', 'full_product'));
    }

    public function test_add_reuses_pending_row_when_requested_changes_are_already_present(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $this->expectEnqueueLock($wpdb);
        $wpdb->shouldReceive('prepare')->andReturn('SELECT ...');
        $wpdb->shouldReceive('get_row')->once()->andReturn([
            'id' => 99,
            'status' => 'pending',
            'sync_type' => 'full_product',
            'priority' => '1',
            'source' => 'manual',
            'product_sku' => 'SKU-42',
        ]);
        $wpdb->shouldNotReceive('update');
        $wpdb->shouldNotReceive('insert');

        $this->assertSame(99, WC_Multi_Store_Queue_Table::add(42, 'https://store.com', 'full_product', 1, 'manual', null, 'SKU-42'));
    }

    public function test_add_keeps_wider_sync_type_when_new_request_is_narrower(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $this->expectEnqueueLock($wpdb);

        $wpdb->shouldReceive('prepare')->andReturn('SELECT ...');
        $wpdb->shouldReceive('get_row')
            ->once()
            ->andReturn(['id' => 99, 'status' => 'pending', 'sync_type' => 'full_product']);

        // A narrow request riding along a broad pending sync must not narrow it.
        $wpdb->shouldNotReceive('update');
        $wpdb->shouldNotReceive('insert');

        $result = WC_Multi_Store_Queue_Table::add(42, 'https://store.com', 'quantity');

        $this->assertEquals(99, $result);
    }

    public function test_add_creates_new_item_when_existing_is_processing(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->insert_id = 100;
        $this->expectEnqueueLock($wpdb);

        $wpdb->shouldReceive('prepare')->andReturn('SELECT ...');
        $wpdb->shouldReceive('get_row')
            ->once()
            ->andReturn(['id' => 99, 'status' => 'processing']);

        // Should insert new item since existing is processing
        $wpdb->shouldReceive('insert')
            ->once()
            ->andReturn(true);

        $result = WC_Multi_Store_Queue_Table::add(42, 'https://store.com');

        $this->assertEquals(100, $result);
    }

    public function test_add_returns_false_on_insert_failure(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $this->expectEnqueueLock($wpdb);

        $wpdb->shouldReceive('prepare')->andReturn('SELECT ...');
        $wpdb->shouldReceive('get_row')->once()->andReturn(null);
        $wpdb->shouldReceive('insert')->once()->andReturn(false);

        $result = WC_Multi_Store_Queue_Table::add(42, 'https://store.com');

        $this->assertFalse($result);
    }

    public function test_add_with_extra_data_encodes_json(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->insert_id = 5;
        $this->expectEnqueueLock($wpdb);

        $wpdb->shouldReceive('prepare')->andReturn('SELECT ...');
        $wpdb->shouldReceive('get_row')->once()->andReturn(null);
        $wpdb->shouldReceive('insert')
            ->once()
            ->with(
                'wp_wc_mss_queue',
                \Mockery::on(fn($data) =>
                    $data['extra_data'] === '{"action":"delete"}'
                    && $data['product_sku'] === 'SKU-001'
                ),
                \Mockery::type('array')
            )
            ->andReturn(true);

        $result = WC_Multi_Store_Queue_Table::add(
            42, 'https://store.com', 'full_product', 5, 'manual',
            null, 'SKU-001', ['action' => 'delete']
        );

        $this->assertEquals(5, $result);
    }

    public function test_add_returns_false_when_enqueue_lock_is_busy(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('prepare')->once()->andReturn('lock query');
        $wpdb->shouldReceive('get_var')->once()->andReturn(0);
        $wpdb->shouldNotReceive('get_row');
        $wpdb->shouldNotReceive('insert');

        $this->assertFalse(WC_Multi_Store_Queue_Table::add(42, 'https://store.com'));
    }

    // ─── get_next_batch ────────────────────────────

    public function test_get_next_batch_returns_pending_items(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';

        $items = [
            ['id' => 1, 'product_id' => 42, 'status' => 'pending'],
            ['id' => 2, 'product_id' => 43, 'status' => 'pending'],
        ];

        $wpdb->shouldReceive('prepare')->andReturn('SELECT ...');
        $wpdb->shouldReceive('get_results')->once()->andReturn($items);

        $result = WC_Multi_Store_Queue_Table::get_next_batch(10);

        $this->assertCount(2, $result);
        $this->assertEquals(42, $result[0]['product_id']);
    }

    public function test_get_next_batch_returns_empty_when_no_pending(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';

        $wpdb->shouldReceive('prepare')->andReturn('SELECT ...');
        $wpdb->shouldReceive('get_results')->once()->andReturn([]);

        $result = WC_Multi_Store_Queue_Table::get_next_batch();

        $this->assertEmpty($result);
    }

    // ─── mark_processing ───────────────────────────

    public function test_mark_processing_updates_status(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';

        $wpdb->shouldReceive('update')
            ->once()
            ->with(
                'wp_wc_mss_queue',
                \Mockery::on(fn($data) =>
                    $data['status'] === 'processing'
                    && isset($data['started_at'])
                ),
                ['id' => 1, 'status' => 'pending'],
                ['%s', '%s'],
                ['%d', '%s']
            )
            ->andReturn(1);

        $result = WC_Multi_Store_Queue_Table::mark_processing(1);

        $this->assertEquals(1, $result);
    }

    // ─── mark_completed ────────────────────────────

    public function test_mark_completed_updates_status(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';

        $wpdb->shouldReceive('update')
            ->once()
            ->with(
                'wp_wc_mss_queue',
                \Mockery::on(fn($data) =>
                    $data['status'] === 'completed'
                    && isset($data['completed_at'])
                ),
                ['id' => 1],
                ['%s', '%s'],
                ['%d']
            )
            ->andReturn(1);

        $result = WC_Multi_Store_Queue_Table::mark_completed(1);

        $this->assertEquals(1, $result);
    }

    // ─── mark_failed ───────────────────────────────

    public function test_mark_failed_retries_under_max_attempts(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';

        $wpdb->shouldReceive('prepare')->andReturn('UPDATE ...');
        $wpdb->shouldReceive('query')->once()->andReturn(1); // Increment attempts
        $wpdb->shouldReceive('get_var')->once()->andReturn('1'); // 1 attempt so far

        // Should set back to pending with scheduled_at
        $wpdb->shouldReceive('update')
            ->once()
            ->with(
                'wp_wc_mss_queue',
                \Mockery::on(fn($data) =>
                    $data['status'] === 'pending'
                    && isset($data['scheduled_at'])
                ),
                ['id' => 1],
                ['%s', '%s', '%s'],
                ['%d']
            )
            ->andReturn(1);

        $result = WC_Multi_Store_Queue_Table::mark_failed(1, 'API error');

        $this->assertEquals(1, $result);
    }

    public function test_mark_failed_permanently_at_max_attempts(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';

        $wpdb->shouldReceive('prepare')->andReturn('UPDATE ...');
        $wpdb->shouldReceive('query')->once()->andReturn(1);
        // get_var called twice: once for current attempts, once by DLQ notification threshold check
        $wpdb->shouldReceive('get_var')->andReturn('3', '0');

        // DLQ integration: get_row fetches item, insert adds to DLQ
        $wpdb->shouldReceive('get_row')->once()->andReturn([
            'id' => 1, 'product_id' => 100, 'store_url' => 'https://shop2.example.com',
            'sync_type' => 'full_product', 'source' => 'hook', 'attempts' => 3,
        ]);
        $wpdb->insert_id = 1;
        $wpdb->shouldReceive('insert')->once()->andReturn(1);

        // Should mark as failed permanently
        $wpdb->shouldReceive('update')
            ->once()
            ->with(
                'wp_wc_mss_queue',
                \Mockery::on(fn($data) =>
                    $data['status'] === 'failed'
                    && $data['last_error'] === 'API error'
                    && isset($data['completed_at'])
                ),
                ['id' => 1],
                ['%s', '%s', '%s'],
                ['%d']
            )
            ->andReturn(1);

        $result = WC_Multi_Store_Queue_Table::mark_failed(1, 'API error');

        $this->assertEquals(1, $result);
    }

    public function test_mark_failed_with_no_retry_flag(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';

        $wpdb->shouldReceive('prepare')->andReturn('UPDATE ...');
        $wpdb->shouldReceive('query')->once()->andReturn(1);
        // get_var called twice: once for current attempts, once by DLQ notification threshold check
        $wpdb->shouldReceive('get_var')->andReturn('1', '0');

        // DLQ integration: get_row fetches item, insert adds to DLQ
        $wpdb->shouldReceive('get_row')->once()->andReturn([
            'id' => 1, 'product_id' => 100, 'store_url' => 'https://shop2.example.com',
            'sync_type' => 'full_product', 'source' => 'hook', 'attempts' => 1,
        ]);
        $wpdb->insert_id = 1;
        $wpdb->shouldReceive('insert')->once()->andReturn(1);

        // Should mark as failed immediately despite low attempts
        $wpdb->shouldReceive('update')
            ->once()
            ->with(
                'wp_wc_mss_queue',
                \Mockery::on(fn($data) =>
                    $data['status'] === 'failed'
                    && isset($data['completed_at'])
                ),
                ['id' => 1],
                ['%s', '%s', '%s'],
                ['%d']
            )
            ->andReturn(1);

        $result = WC_Multi_Store_Queue_Table::mark_failed(1, 'No retry', true);

        $this->assertEquals(1, $result);
    }

    public function test_mark_failed_redacts_credentials_before_persisting(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';

        $wpdb->shouldReceive('prepare')->andReturn('UPDATE ...');
        $wpdb->shouldReceive('query')->once()->andReturn(1);
        // get_var called twice: once for current attempts, once by DLQ notification threshold check
        $wpdb->shouldReceive('get_var')->andReturn('1', '0');

        // DLQ integration: get_row fetches item, insert adds to DLQ
        $wpdb->shouldReceive('get_row')->once()->andReturn([
            'id' => 1, 'product_id' => 100, 'store_url' => 'https://shop2.example.com',
            'sync_type' => 'full_product', 'source' => 'hook', 'attempts' => 1,
        ]);
        $wpdb->insert_id = 1;
        $wpdb->shouldReceive('insert')->once()->andReturn(1);

        // The transport error embeds the request URL (query_string auth):
        // no credential may reach the stored last_error.
        $leaky = 'cURL error 28 for https://shop2.example.com/wp-json/wc/v3/products'
            . '?consumer_key=ck_supersecret1234567890&consumer_secret=cs_supersecret1234567890';

        $wpdb->shouldReceive('update')
            ->once()
            ->with(
                'wp_wc_mss_queue',
                \Mockery::on(function ($data) {
                    return $data['status'] === 'failed'
                        && !str_contains($data['last_error'], 'ck_supersecret1234567890')
                        && !str_contains($data['last_error'], 'cs_supersecret1234567890')
                        && str_contains($data['last_error'], 'consumer_key=[REDACTED]')
                        && str_contains($data['last_error'], 'consumer_secret=[REDACTED]');
                }),
                ['id' => 1],
                ['%s', '%s', '%s'],
                ['%d']
            )
            ->andReturn(1);

        $result = WC_Multi_Store_Queue_Table::mark_failed(1, $leaky, true);

        $this->assertEquals(1, $result);
    }

    // ─── get_stats ─────────────────────────────────

    public function test_get_stats_returns_all_status_counts(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';

        $wpdb->shouldReceive('get_row')
            ->once()
            ->andReturn([
                'pending'    => '10',
                'processing' => '2',
                'completed'  => '50',
                'failed'     => '3',
                'total'      => '65',
            ]);

        $stats = WC_Multi_Store_Queue_Table::get_stats();

        $this->assertEquals(10, $stats['pending']);
        $this->assertEquals(2, $stats['processing']);
        $this->assertEquals(50, $stats['completed']);
        $this->assertEquals(3, $stats['failed']);
        $this->assertEquals(65, $stats['total']);
    }

    public function test_get_stats_returns_zeroes_for_empty_table(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('get_row')->once()->andReturn(null);

        $this->assertSame([
            'pending' => 0,
            'processing' => 0,
            'completed' => 0,
            'failed' => 0,
            'total' => 0,
        ], WC_Multi_Store_Queue_Table::get_stats());
    }

    public function test_get_recent_items_returns_empty_queue(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('prepare')->once()->with(\Mockery::pattern('/SELECT \*/'), 50, 0)->andReturn('SQL');
        $wpdb->shouldReceive('get_results')->once()->with('SQL', ARRAY_A)->andReturn([]);

        $this->assertSame([], WC_Multi_Store_Queue_Table::get_recent_items());
    }

    public function test_get_recent_items_filters_by_status(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('prepare')->once()->with(
            \Mockery::on(fn(string $sql): bool => str_contains($sql, 'WHERE status = %s')),
            'failed',
            5,
            0
        )->andReturn('FILTERED');
        $wpdb->shouldReceive('get_results')->once()->andReturn([]);

        $this->assertSame([], WC_Multi_Store_Queue_Table::get_recent_items(5, 'failed'));
    }

    public function test_get_recent_items_paginates_with_status_filter(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('prepare')->once()->with(
            \Mockery::on(fn(string $sql): bool => str_contains($sql, 'WHERE status = %s') && str_contains($sql, 'LIMIT %d OFFSET %d')),
            'failed', 50, 100
        )->andReturn('PAGE3');
        $wpdb->shouldReceive('get_results')->once()->with('PAGE3', ARRAY_A)->andReturn([]);
        $this->assertSame([], WC_Multi_Store_Queue_Table::get_recent_items(50, 'failed', 100));
    }

    public function test_get_recent_items_clamps_limit_to_one(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('prepare')->once()->with(\Mockery::type('string'), 1, 0)->andReturn('SQL');
        $wpdb->shouldReceive('get_results')->once()->andReturn([]);

        WC_Multi_Store_Queue_Table::get_recent_items(0);
        $this->addToAssertionCount(1);
    }

    public function test_get_recent_items_adds_product_name_and_preserves_stored_sku(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('prepare')->once()->andReturn('SQL');
        $wpdb->shouldReceive('get_results')->once()->andReturn([
            ['product_id' => 7, 'product_sku' => 'STORED-SKU'],
        ]);
        $product = \Mockery::mock('WC_Product');
        $product->shouldReceive('get_name')->once()->andReturn('Test Product');
        $product->shouldNotReceive('get_sku');
        Functions\when('wc_get_product')->justReturn($product);

        $item = WC_Multi_Store_Queue_Table::get_recent_items()[0];
        $this->assertSame('STORED-SKU', $item['product_sku']);
        $this->assertSame('Test Product', $item['product_name']);
    }

    public function test_get_recent_items_marks_missing_product_as_deleted(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('prepare')->once()->andReturn('SQL');
        $wpdb->shouldReceive('get_results')->once()->andReturn([
            ['product_id' => 404, 'product_sku' => ''],
        ]);
        Functions\when('wc_get_product')->justReturn(null);

        $item = WC_Multi_Store_Queue_Table::get_recent_items()[0];
        $this->assertSame('N/A', $item['product_sku']);
        $this->assertSame('Deleted', $item['product_name']);
    }

    // ─── retry_item ───────────────────────────────

    public function test_retry_item_returns_false_when_failed_item_is_missing(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('prepare')->once()->andReturn('SQL');
        $wpdb->shouldReceive('get_row')->once()->andReturn(null);

        $this->assertFalse(WC_Multi_Store_Queue_Table::retry_item(99));
    }

    public function test_retry_item_returns_false_when_queue_update_fails(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('prepare')->once()->andReturn('SQL');
        $wpdb->shouldReceive('get_row')->once()->andReturn([
            'id' => 9, 'product_id' => 42, 'store_url' => 'https://shop.example.com',
        ]);
        $wpdb->shouldReceive('update')->once()->andReturn(false);
        $wpdb->shouldNotReceive('query');

        $this->assertFalse(WC_Multi_Store_Queue_Table::retry_item(9));
    }

    public function test_retry_item_resets_state_and_marks_dead_letter_retried(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('prepare')->twice()->andReturn('SELECT', 'UPDATE DLQ');
        $wpdb->shouldReceive('get_row')->once()->andReturn([
            'id' => 9, 'product_id' => 42, 'store_url' => 'https://shop.example.com',
        ]);
        $wpdb->shouldReceive('update')->once()->with(
            'wp_wc_mss_queue',
            [
                'status' => 'pending', 'attempts' => 0, 'last_error' => null,
                'started_at' => null, 'completed_at' => null, 'scheduled_at' => null,
            ],
            ['id' => 9],
            ['%s', '%d', '%s', '%s', '%s', '%s'],
            ['%d']
        )->andReturn(1);
        $wpdb->shouldReceive('query')->once()->with('UPDATE DLQ')->andReturn(1);

        $this->assertTrue(WC_Multi_Store_Queue_Table::retry_item(9));
    }

    public function test_retry_failed_items_does_not_touch_dlq_when_nothing_was_reset(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('query')->once()->andReturn(0);
        $wpdb->shouldNotReceive('prepare');

        $this->assertSame(0, WC_Multi_Store_Queue_Table::retry_failed_items());
    }

    // ─── cleanup ───────────────────────────────────

    public function test_cleanup_deletes_old_items(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';

        $wpdb->shouldReceive('prepare')->andReturn('DELETE ...');
        $wpdb->shouldReceive('query')->once()->andReturn(25);

        $deleted = WC_Multi_Store_Queue_Table::cleanup(7);

        $this->assertEquals(25, $deleted);
    }

    // ─── clear_all ─────────────────────────────────

    public function test_clear_all_truncates_table(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';

        $wpdb->shouldReceive('query')
            ->once()
            ->with('TRUNCATE TABLE wp_wc_mss_queue')
            ->andReturn(1);

        $result = WC_Multi_Store_Queue_Table::clear_all();

        $this->assertEquals(1, $result);
    }

    // ─── reset_stuck_items ─────────────────────────

    public function test_reset_stuck_items_resets_processing(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';

        $wpdb->shouldReceive('prepare')->andReturn('UPDATE ...');
        $wpdb->shouldReceive('get_results')->andReturn([]); // Pre-read of rows about to be parked as failed.
        $wpdb->shouldReceive('query')->once()->andReturn(3);

        $reset = WC_Multi_Store_Queue_Table::reset_stuck_items(10);

        $this->assertEquals(3, $reset);
    }

    public function test_reset_stuck_items_returns_zero_when_none(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';

        $wpdb->shouldReceive('prepare')->andReturn('UPDATE ...');
        $wpdb->shouldReceive('get_results')->andReturn([]); // Pre-read of rows about to be parked as failed.
        $wpdb->shouldReceive('query')->once()->andReturn(0);

        $reset = WC_Multi_Store_Queue_Table::reset_stuck_items();

        $this->assertEquals(0, $reset);
    }

    // ─── retry_failed_items ────────────────────────

    public function test_retry_failed_items_resets_to_pending(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';

        $wpdb->shouldReceive('query')
            ->once()
            ->with(\Mockery::pattern("/SET status = 'pending'/"))
            ->andReturn(5);

        // DLQ cleanup query (called because reset_count > 0 and class exists)
        $wpdb->shouldReceive('prepare')
            ->once()
            ->with(\Mockery::pattern("/SET status = 'retried'/"), \Mockery::any())
            ->andReturn("UPDATE wp_wc_mss_dead_letter_queue SET status = 'retried', retried_at = '2025-01-01' WHERE status = 'dead'");

        $wpdb->shouldReceive('query')
            ->once()
            ->with(\Mockery::pattern("/SET status = 'retried'/"))
            ->andReturn(3);

        $result = WC_Multi_Store_Queue_Table::retry_failed_items();

        $this->assertEquals(5, $result);
    }

    // ─── clear_failed ──────────────────────────────

    public function test_clear_failed_deletes_failed_items(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';

        $wpdb->shouldReceive('query')
            ->once()
            ->with(\Mockery::pattern("/status = 'failed'/"))
            ->andReturn(7);

        $result = WC_Multi_Store_Queue_Table::clear_failed();

        $this->assertEquals(7, $result);
    }

    // ─── clear_completed ───────────────────────────

    public function test_clear_completed_deletes_completed_items(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';

        $wpdb->shouldReceive('query')
            ->once()
            ->with(\Mockery::pattern("/status = 'completed'/"))
            ->andReturn(50);

        $result = WC_Multi_Store_Queue_Table::clear_completed();

        $this->assertEquals(50, $result);
    }

    // ─── clear_pending ─────────────────────────────

    public function test_clear_pending_deletes_pending_items(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';

        $wpdb->shouldReceive('query')
            ->once()
            ->with(\Mockery::pattern("/status = 'pending'/"))
            ->andReturn(10);

        $result = WC_Multi_Store_Queue_Table::clear_pending();

        $this->assertEquals(10, $result);
    }
    public static function resolutionTypes(): array
    {
        return [['conflict_resolution'], ['stock_correction']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('resolutionTypes')]
    public function test_resolution_queue_deduplicates_pending_and_processing_decisions(string $sync_type): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('get_var')->times(4)->andReturn(1);
        $wpdb->shouldReceive('prepare')->andReturnUsing(function ($sql, ...$args) use ($sync_type) {
            if ($sql === ' AND sync_type = %s AND source = %s') {
                $this->assertSame([$sync_type, 'resolution_7'], $args);
            }
            return $sql;
        });
        $wpdb->shouldReceive('get_row')->twice()->with(\Mockery::on(fn($sql) => str_contains($sql, "AND sync_type = %s AND source = %s")), ARRAY_A)
            ->andReturn(['id' => 99, 'status' => 'pending'], ['id' => 99, 'status' => 'processing']);
        $wpdb->shouldNotReceive('insert');
        $wpdb->shouldNotReceive('update');
        foreach (['overwrite', 'merge'] as $resolution) {
            $this->assertSame(99, WC_Multi_Store_Queue_Table::add(42, 'https://store.com', $sync_type, 2, 'resolution_7', null, null, ['conflict_id' => 7, 'resolution' => $resolution]));
        }
    }

    public function test_normal_sync_never_merges_into_a_conflict_decision(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->insert_id = 100;
        $this->expectEnqueueLock($wpdb);
        $wpdb->shouldReceive('prepare')->andReturnUsing(fn($sql, ...$args) => $sql);
        $wpdb->shouldReceive('get_row')->once()->with(\Mockery::on(fn($sql) => str_contains($sql, "AND sync_type NOT IN ('conflict_resolution', 'stock_correction',")), ARRAY_A)->andReturn(null);
        $wpdb->shouldReceive('insert')->once()->andReturn(1);
        $this->assertSame(100, WC_Multi_Store_Queue_Table::add(42, 'https://store.com'));
    }

}
