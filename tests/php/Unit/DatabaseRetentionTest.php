<?php
/**
 * What the plugin keeps in the database, and what daily maintenance removes:
 * the remote product cache, resolved conflicts, webhook logs and finished
 * Action Scheduler actions.
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

class DatabaseRetentionTest extends WC_Multi_Store_TestCase
{
    use WC_Multi_Store_Captures_Logs;

    /** @var array<string, mixed> */
    private array $options = [];

    /** @var list<array{0: string, 1: array}> */
    private array $prepared = [];

    /** @var list<array{0: string, 1: mixed, 2: int}> */
    private array $transientWrites = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->options = [];
        $this->prepared = [];
        $this->transientWrites = [];
        Functions\when('get_option')->alias(fn($name, $default = false) => $this->options[$name] ?? $default);
        Functions\when('update_option')->justReturn(true);
        Functions\when('add_action')->justReturn(true);
        Functions\when('current_time')->justReturn('2026-01-15 12:00:00');
        Functions\when('wp_date')->alias(static fn(string $format, ?int $timestamp = null) => date($format, $timestamp ?? time()));
        Functions\when('set_transient')->alias(function ($key, $value, $ttl) {
            $this->transientWrites[] = [$key, $value, $ttl];
            return true;
        });
        $this->captureLogs();
    }

    /** A $wpdb mock that records every prepared statement. */
    private function recordingWpdb(int|false $queryResult = 0): \Mockery\MockInterface
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->options = 'wp_options';
        $wpdb->last_error = '';
        $wpdb->shouldReceive('prepare')->andReturnUsing(function ($sql, ...$args) {
            $this->prepared[] = [$sql, $args];
            return $sql;
        });
        $wpdb->shouldReceive('esc_like')->andReturnUsing(static fn($s) => addcslashes($s, '_%\\'));
        $wpdb->shouldReceive('get_results')->andReturn([]);
        $wpdb->shouldReceive('get_var')->andReturn('0');
        $wpdb->shouldReceive('query')->andReturn($queryResult);
        return $wpdb;
    }

    /** @return list<array{0: string, 1: array}> prepared statements whose SQL contains $needle */
    private function preparedMatching(string $needle): array
    {
        return array_values(array_filter($this->prepared, static fn(array $p): bool => str_contains($p[0], $needle)));
    }

    /** A REST product as WooCommerce returns it, hypermedia links included. */
    private function restProduct(int $id): array
    {
        return [
            'id' => $id,
            'sku' => 'SKU-' . $id,
            'name' => 'Product ' . $id,
            'images' => [['id' => 7, 'src' => 'https://remote.test/a.jpg']],
            'meta_data' => [['key' => '_links', 'value' => 'a meta value, not REST links']],
            '_links' => [
                'self' => [['href' => 'https://remote.test/wp-json/wc/v3/products/' . $id]],
                'collection' => [['href' => 'https://remote.test/wp-json/wc/v3/products']],
            ],
        ];
    }

    // ── remote product cache ───────────────────────────────────────

    public function test_remote_product_cache_lives_one_day(): void
    {
        $this->assertSame(DAY_IN_SECONDS, WC_Multi_Store_Cache_Manager::REMOTE_PRODUCT_EXPIRATION);
        $this->assertLessThanOrEqual(DAY_IN_SECONDS, WC_Multi_Store_Cache_Manager::NEGATIVE_CACHE_EXPIRATION);
    }

    public function test_cached_product_drops_rest_links_and_keeps_every_other_field(): void
    {
        $product = $this->restProduct(5);

        WC_Multi_Store_Cache_Manager::set_remote_product('https://remote.test', 'SKU-5', 'sku', $product);
        WC_Multi_Store_Cache_Manager::update_remote_product_after_sync('https://remote.test', 'SKU-5', 'sku', $product);

        $this->assertCount(2, $this->transientWrites);
        $expected = $product;
        unset($expected['_links']);
        foreach ($this->transientWrites as [, $stored, $ttl]) {
            $this->assertSame($expected, $stored);
            $this->assertSame(DAY_IN_SECONDS, $ttl);
        }
    }

    public function test_cached_variations_drop_rest_links_from_each_variation(): void
    {
        $variations = [$this->restProduct(11), $this->restProduct(12)];

        WC_Multi_Store_Cache_Manager::set_remote_variations('https://remote.test', 10, $variations);

        [, $stored, $ttl] = $this->transientWrites[0];
        $this->assertSame(DAY_IN_SECONDS, $ttl);
        $this->assertSame([11, 12], array_column($stored, 'id'));
        foreach ($stored as $variation) {
            $this->assertArrayNotHasKey('_links', $variation);
            $this->assertSame('a meta value, not REST links', $variation['meta_data'][0]['value']);
        }
    }

    public function test_slimming_leaves_non_product_values_untouched(): void
    {
        foreach ([[], 'not_found', 0, null, [1, 2, 3], ['id' => 1]] as $value) {
            $this->assertSame($value, WC_Multi_Store_Cache_Manager::slim_remote_payload($value));
        }
    }

    public function test_slimmed_cache_entry_is_served_back_as_stored(): void
    {
        WC_Multi_Store_Cache_Manager::set_remote_product('https://remote.test', 'SKU-5', 'sku', $this->restProduct(5));
        $stored = $this->transientWrites[0][1];
        Functions\when('get_transient')->justReturn($stored);

        $cached = WC_Multi_Store_Cache_Manager::get_remote_product('https://remote.test', 'SKU-5', 'sku');

        $this->assertSame(5, $cached['id']);
        $this->assertSame('SKU-5', $cached['sku']);
        $this->assertArrayNotHasKey('_links', $cached);
    }

    // ── conflict log ───────────────────────────────────────────────

    public function test_resolved_conflicts_older_than_the_window_are_deleted(): void
    {
        $this->recordingWpdb(4);

        $this->assertSame(4, WC_Multi_Store_Conflict_Detector::cleanup_resolved(90));

        $deletes = $this->preparedMatching('DELETE FROM wp_wc_mss_conflict_log');
        $this->assertCount(1, $deletes);
        [$sql, $args] = $deletes[0];
        $this->assertStringContainsString('resolved = 1', $sql, 'Open conflicts await review and must never be pruned.');
        $this->assertStringContainsString('resolved_at < %s', $sql);
        $this->assertEqualsWithDelta(time() - 90 * DAY_IN_SECONDS, strtotime($args[0]), 5);
    }

    public function test_conflict_cleanup_refuses_a_window_that_would_delete_everything(): void
    {
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldNotReceive('query');

        $this->assertSame(0, WC_Multi_Store_Conflict_Detector::cleanup_resolved(0));
        $this->assertSame(0, WC_Multi_Store_Conflict_Detector::cleanup_resolved(-5));
    }

    public function test_conflict_cleanup_reports_zero_when_the_delete_fails(): void
    {
        $this->recordingWpdb(false);

        $this->assertSame(0, WC_Multi_Store_Conflict_Detector::cleanup_resolved(90));
    }

    // ── webhook log retention ──────────────────────────────────────

    public function test_webhook_logs_keep_thirty_days_by_default(): void
    {
        $this->assertSame(30, WC_Multi_Store_Webhook_Logger::DEFAULT_RETENTION_DAYS);
    }

    public function test_daily_maintenance_honours_the_configured_webhook_log_retention(): void
    {
        $this->options['wc_multi_store_sync_webhook_settings'] = ['webhook_log_retention_days' => 60];
        $this->recordingWpdb();
        Functions\when('delete_transient')->justReturn(true);

        $results = (new WC_Multi_Store_Action_Scheduler_Manager())->daily_maintenance_action();

        $this->assertArrayHasKey('webhook_logs', $results);
        $selects = $this->preparedMatching('FROM wp_wc_mss_webhook_logs WHERE created_at < %s');
        $this->assertNotEmpty($selects);
        $this->assertEqualsWithDelta(strtotime('-60 days'), strtotime($selects[0][1][0]), 5);
    }

    public function test_daily_maintenance_prunes_resolved_conflicts_and_finished_actions(): void
    {
        $this->recordingWpdb(2);
        Functions\when('delete_transient')->justReturn(true);

        $results = (new WC_Multi_Store_Action_Scheduler_Manager())->daily_maintenance_action();

        $this->assertSame(2, $results['conflicts']);
        // Action Scheduler is not loaded here, so the step is a no-op, not a failure.
        $this->assertSame(0, $results['finished_actions']);
        $this->assertNotEmpty($this->preparedMatching('DELETE FROM wp_wc_mss_conflict_log'));
        $this->assertStringContainsString('Conflicts=2, FinishedActions=0', implode("\n", $this->loggedMessages()));
    }

    // ── finished Action Scheduler actions ──────────────────────────

    /**
     * Define the Action Scheduler API with an in-memory store. Defining these
     * makes function_exists() true for the rest of the process, so every test
     * that calls this runs in its own process.
     *
     * @param array<string, list<int>> $finished status => action IDs older than the cutoff
     */
    private function defineScheduler(array $finished, array $failOn = []): object
    {
        Functions\when('as_schedule_recurring_action')->justReturn(1);
        Functions\when('as_schedule_single_action')->justReturn(1);
        eval('class ActionScheduler_Store { const STATUS_PENDING = "pending"; const STATUS_COMPLETE = "complete"; const STATUS_CANCELED = "canceled"; const STATUS_FAILED = "failed"; }');
        eval('class ActionScheduler { public static $store; public static function store() { return self::$store; } }');

        $store = new class ($finished, $failOn) {
            public array $queries = [];
            public array $deleted = [];

            public function __construct(public array $finished, public array $failOn)
            {
            }

            public function query_actions(array $args, string $mode = 'ids'): array
            {
                $this->queries[] = $args;
                $ids = array_values(array_diff($this->finished[$args['status']] ?? [], $this->deleted));
                return array_slice($ids, 0, $args['per_page']);
            }

            public function delete_action($id): void
            {
                if (in_array($id, $this->failOn, true)) {
                    throw new \RuntimeException('row locked');
                }
                $this->deleted[] = $id;
            }
        };
        \ActionScheduler::$store = $store;
        return $store;
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_finished_actions_of_the_plugin_group_are_deleted_after_seven_days(): void
    {
        $store = $this->defineScheduler(['complete' => [1, 2, 3], 'canceled' => [9]]);

        $deleted = WC_Multi_Store_Action_Scheduler_Manager::cleanup_finished_actions();

        $this->assertSame(4, $deleted);
        $this->assertSame([1, 2, 3, 9], $store->deleted);
        $statuses = array_unique(array_column($store->queries, 'status'));
        $this->assertSame(['complete', 'canceled'], array_values($statuses), 'Pending, running and failed actions are never touched.');
        foreach ($store->queries as $query) {
            $this->assertSame('wc_multi_store_sync', $query['group'], 'Other plugins keep the default retention.');
            $this->assertSame('<=', $query['modified_compare']);
            $this->assertEqualsWithDelta(time() - 7 * DAY_IN_SECONDS, $query['modified']->getTimestamp(), 5);
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_finished_action_cleanup_works_through_full_batches(): void
    {
        $batch = WC_Multi_Store_Action_Scheduler_Manager::FINISHED_ACTION_BATCH;
        $store = $this->defineScheduler(['complete' => range(1, $batch * 2 + 3)]);

        $this->assertSame($batch * 2 + 3, WC_Multi_Store_Action_Scheduler_Manager::cleanup_finished_actions());
        // Two full batches, one short batch that ends the loop, then one canceled query.
        $this->assertCount(4, $store->queries);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_finished_action_cleanup_is_bounded_per_run(): void
    {
        $batch = WC_Multi_Store_Action_Scheduler_Manager::FINISHED_ACTION_BATCH;
        $max = WC_Multi_Store_Action_Scheduler_Manager::FINISHED_ACTION_MAX_BATCHES;
        $this->defineScheduler(['complete' => range(1, $batch * ($max + 2))]);

        $this->assertSame($batch * $max, WC_Multi_Store_Action_Scheduler_Manager::cleanup_finished_actions());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_finished_action_cleanup_stops_when_nothing_in_a_batch_can_be_deleted(): void
    {
        $store = $this->defineScheduler(['complete' => [1, 2]], failOn: [1, 2]);

        $this->assertSame(0, WC_Multi_Store_Action_Scheduler_Manager::cleanup_finished_actions());
        $this->assertCount(1, array_filter($store->queries, static fn($q) => $q['status'] === 'complete'), 'Undeletable rows must not be fetched forever.');
        $this->assertContains('Failed to delete finished action 1: row locked', $this->loggedMessages());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_finished_action_cleanup_rejects_a_window_below_one_day(): void
    {
        $store = $this->defineScheduler(['complete' => [1]]);

        $this->assertSame(0, WC_Multi_Store_Action_Scheduler_Manager::cleanup_finished_actions(0));
        $this->assertSame([], $store->queries);
    }

    public function test_finished_action_cleanup_is_a_noop_without_action_scheduler(): void
    {
        if (WC_Multi_Store_Action_Scheduler_Manager::is_available()) {
            $this->markTestSkipped('Action Scheduler was defined by an earlier test in this process.');
        }

        $this->assertSame(0, WC_Multi_Store_Action_Scheduler_Manager::cleanup_finished_actions());
    }
}
