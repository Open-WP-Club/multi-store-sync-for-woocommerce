<?php
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table_name and $dlq_table are $wpdb->prefix plus fixed plugin table constants, never request data.
// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- get_recent_items() interpolates only its fixed ORDER BY/LIMIT SQL literal; user values remain prepared.
/**
 * Queue Table Manager
 * Manages database table for sync queue
 *
 * @package WC_Multi_Store_Sync
 */

if (!defined('ABSPATH')) {
    exit;
}

class WC_Multi_Store_Queue_Table {

    /**
     * Table name (without prefix)
     */
    const string TABLE_NAME = 'wc_mss_queue';

    /**
     * Database version
     */
    const string DB_VERSION = '1.2';

    /**
     * Create queue table
     */
    public static function create_table(): bool {
        global $wpdb;

        $table_name = $wpdb->prefix . self::TABLE_NAME;
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$table_name} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            product_id bigint(20) unsigned NOT NULL,
            product_sku varchar(100) DEFAULT NULL,
            store_url varchar(255) NOT NULL,
            sync_type varchar(50) NOT NULL DEFAULT 'full_product',
            priority tinyint(3) unsigned NOT NULL DEFAULT 5,
            source varchar(100) NOT NULL DEFAULT 'manual',
            status varchar(20) NOT NULL DEFAULT 'pending',
            attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
            last_error text DEFAULT NULL,
            extra_data text DEFAULT NULL,
            created_at datetime NOT NULL,
            scheduled_at datetime DEFAULT NULL,
            started_at datetime DEFAULT NULL,
            completed_at datetime DEFAULT NULL,
            PRIMARY KEY (id),
            KEY idx_status_priority (status, priority, created_at),
            KEY idx_product_id (product_id),
            KEY idx_store_url (store_url),
            KEY idx_scheduled_at (scheduled_at),
            KEY idx_status (status),
            KEY idx_queue_processing (status, scheduled_at, attempts, priority, created_at),
            KEY idx_store_status (store_url(191), status)
        ) {$charset_collate}";

        if (!WC_Multi_Store_Database_Schema::apply($sql)) {
            return false;
        }

        // Store DB version
        update_option('wc_mss_queue_db_version', self::DB_VERSION);

        WC_Multi_Store_Logger::write('Queue table created/upgraded successfully');

        return true;
    }

    /**
     * Add item to queue
     *
     * @param int $product_id Product ID
     * @param string $store_url Store URL
     * @param string $sync_type Sync type
     * @param int $priority Priority (1-10, lower = higher priority)
     * @param string $source Source of sync
     * @param string|null $scheduled_at MySQL datetime string for when to run (null = immediate)
     * @param string|null $product_sku Product SKU (stored for deletion operations)
     * @param array|null $extra_data Additional data for special operations (will be JSON encoded)
     * @return int|false Insert ID or false on failure
     */
    public static function add(int $product_id, string $store_url, string $sync_type = 'full_product', int $priority = 5, string $source = 'manual', ?string $scheduled_at = null, ?string $product_sku = null, ?array $extra_data = null): int|false {
        global $wpdb;

        $table_name = $wpdb->prefix . self::TABLE_NAME;
        $lock_name = 'wc_mss_enqueue_' . md5((string) $product_id . '|' . $store_url);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Connection-scoped advisory locking must execute in MySQL; caching would break mutual exclusion.
        $lock_acquired = (int) $wpdb->get_var(
            $wpdb->prepare('SELECT GET_LOCK(%s, 2)', $lock_name)
        ) === 1;

        if (!$lock_acquired) {
            WC_Multi_Store_Logger::write('Queue add skipped: could not acquire enqueue lock.', 'warning');
            return false;
        }

        try {

        // Corrections and conflict decisions must keep their identity across enqueue and retry.
        $is_resolution = in_array($sync_type, ['conflict_resolution', 'stock_correction'], true);
        // Deletions, restores and status changes are different operations from a regular sync:
        // a pending full_product row must not swallow them (the remote deletion would never run).
        $is_distinct_operation = in_array($sync_type, ['delete_product', 'delete_variation', 'delete_orphan', 'restore_product', 'status_change'], true);
        if ($is_resolution) {
            $operation_filter = $wpdb->prepare(" AND sync_type = %s AND source = %s", $sync_type, $source);
        } elseif ($is_distinct_operation) {
            $operation_filter = $wpdb->prepare(" AND sync_type = %s", $sync_type);
        } else {
            $operation_filter = " AND sync_type NOT IN ('conflict_resolution', 'stock_correction', 'delete_product', 'delete_variation', 'delete_orphan', 'restore_product', 'status_change')";
        }

        // Check if already queued (pending or processing)
        // Include 'processing' to prevent duplicates when items are stuck processing
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Queue state uses a custom table; cached reads could duplicate work or miss a concurrent status transition. Operation predicate is either a fixed literal or a separately prepared sync type/source pair; product and store values are prepared.
        $existing = $wpdb->get_row($wpdb->prepare(
            "SELECT id, status, sync_type, priority, source, product_sku, extra_data FROM {$table_name} WHERE product_id = %d AND store_url = %s AND status IN ('pending', 'processing'){$operation_filter}",
            $product_id,
            $store_url
        ), ARRAY_A);

        if ($existing && $sync_type === 'delete_product') {
            $audit_id = (int) ($extra_data['audit_id'] ?? 0);
            $existing_data = json_decode($existing['extra_data'] ?? 'null', true);
            if ((int) ($existing_data['audit_id'] ?? 0) !== $audit_id) {
                // Older and newer deletions for the same store can belong to
                // different audits. Find a matching row without relying on SQL JSON support.
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Queue identity must reflect concurrent enqueues.
                $candidates = $wpdb->get_results($wpdb->prepare(
                    "SELECT id, status, sync_type, priority, source, product_sku, extra_data
                     FROM {$table_name} WHERE product_id = %d AND store_url = %s
                     AND status IN ('pending', 'processing') AND sync_type = 'delete_product' ORDER BY id ASC",
                    $product_id,
                    $store_url
                ), ARRAY_A);
                $existing = null;
                foreach ($candidates ?? [] as $candidate) {
                    $candidate_data = json_decode($candidate['extra_data'] ?? 'null', true);
                    if ((int) ($candidate_data['audit_id'] ?? 0) === $audit_id) {
                        $existing = $candidate;
                        break;
                    }
                }
            }
        }

        if ($existing && $is_resolution) {
            return (int) $existing['id'];
        }

        if ($existing && $existing['status'] === 'pending') {
            $existing_id = (int) $existing['id'];
            // Update priority if new priority is higher (lower number)
            // Also update SKU and extra_data if provided (for deletion operations)
            $update_data = [];
            $update_format = [];

            // A pending row must not absorb a request with a wider sync_type
            // (e.g. a 'quantity' row swallowing a later 'full_product'): the
            // merged run would send only the narrow payload and silently drop
            // the wider request. Keep the broader of the two.
            if (self::sync_type_rank($sync_type) > self::sync_type_rank((string) ($existing['sync_type'] ?? ''))) {
                $update_data['sync_type'] = $sync_type;
                $update_format[] = '%s';
            }

            if ($priority < 5) {
                $update_data['priority'] = $priority;
                $update_data['source'] = $source;
                $update_format[] = '%d';
                $update_format[] = '%s';
            }

            // Always update SKU and extra_data if provided
            if ($product_sku !== null) {
                $update_data['product_sku'] = $product_sku;
                $update_format[] = '%s';
            }
            if ($extra_data !== null) {
                $update_data['extra_data'] = wp_json_encode($extra_data);
                $update_format[] = '%s';
            }

            $existing_values = array_intersect_key($existing, $update_data);
            if (array_intersect_assoc($update_data, $existing_values) === $update_data) {
                return $existing_id;
            }

            // Claiming and promotion are competing writes to the pending row.
            // A worker that wins this race gets a stable payload for its run.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Queue state uses a custom table and must reflect a concurrent claim.
            $updated = $wpdb->update(
                $table_name,
                $update_data,
                ['id' => $existing_id, 'status' => 'pending'],
                $update_format,
                ['%d', '%s']
            );
            if ($updated === false) {
                return false;
            }
            if ($updated > 0) {
                return $existing_id;
            }

        }

        // If a worker already claimed the matching row, enqueue the request
        // separately so it does not disappear with that worker's completion.
        // Insert new queue item
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Queue state uses a custom table; cached reads could duplicate work or miss a concurrent status transition.
        $result = $wpdb->insert(
            $table_name,
            [
                'product_id' => $product_id,
                'product_sku' => $product_sku,
                'store_url' => $store_url,
                'sync_type' => $sync_type,
                'priority' => $priority,
                'source' => $source,
                'status' => 'pending',
                'attempts' => 0,
                'extra_data' => $extra_data !== null ? wp_json_encode($extra_data) : null,
                'created_at' => current_time('mysql'),
                'scheduled_at' => $scheduled_at,
            ],
            ['%d', '%s', '%s', '%s', '%d', '%s', '%s', '%d', '%s', '%s', '%s']
        );

        return $result ? $wpdb->insert_id : false;
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Connection-scoped advisory locking must execute in MySQL; caching would break mutual exclusion.
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock_name));
        }
    }

    /**
     * Payload breadth of a sync_type, used when merging a new request into an
     * existing pending row so the merged run sends the broader payload.
     *
     * quantity < price_quantity < price_quantity_categories < full_product.
     * Unknown types fall through Product_Extractor's default case and build a
     * full payload, so they rank with full_product.
     *
     * @param string $sync_type Sync type
     * @return int Breadth rank
     */
    private static function sync_type_rank(string $sync_type): int {
        return match ($sync_type) {
            'quantity' => 1,
            'price_quantity' => 2,
            'price_quantity_categories' => 3,
            default => 4,
        };
    }

    /**
     * Get next batch of items to process
     *
     * @param int   $limit          Number of items to get
     * @param array $exclude_stores Store URLs to exclude (e.g. inactive stores)
     * @return array Queue items
     */
    public static function get_next_batch($limit = 10, array $exclude_stores = []): array {
        global $wpdb;

        $table_name = $wpdb->prefix . self::TABLE_NAME;
        $current_time = current_time('mysql');
        // LIMIT 0 would make the queue look permanently empty and a negative LIMIT is a SQL error.
        $limit = max(1, (int) $limit);

        $clean_exclude = array_values(array_filter(array_unique($exclude_stores), 'is_string'));

        $sql = "SELECT * FROM {$table_name}
            WHERE status = 'pending'
            AND (scheduled_at IS NULL OR scheduled_at <= %s)
            AND attempts < 3";
        $params = [$current_time];

        if (!empty($clean_exclude)) {
            $placeholders = implode(', ', array_fill(0, count($clean_exclude), '%s'));
            $sql .= " AND store_url NOT IN ({$placeholders})";
            $params = array_merge($params, $clean_exclude);
        }

        $sql .= " ORDER BY priority ASC, store_url ASC, created_at ASC LIMIT %d";
        $params[] = $limit;

        // InterpolatedNotPrepared and UnfinishedPrepare are disabled file-wide (see the top of
        // this file); only NotPrepared needs a local exception for the assembled $sql string.
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- The placeholders are dynamically generated %s tokens; values are passed to prepare().
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Queue state uses a custom table; cached reads could duplicate work or miss a concurrent status transition. The SQL is assembled from the trusted table name, fixed literals and a dynamically sized list of %s placeholders whose values are bound by prepare().
        $items = $wpdb->get_results($wpdb->prepare($sql, ...$params), ARRAY_A);
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

        // $wpdb returns null when the query fails; treat that as "nothing to do" instead of a TypeError.
        return is_array($items) ? $items : [];
    }

    public static function get_processing_item(int $id): ?array {
        global $wpdb;

        $table_name = $wpdb->prefix . self::TABLE_NAME;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Payload must reflect the current queue row without caching.
        $item = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$table_name} WHERE id = %d AND status = 'processing'",
            $id
        ), ARRAY_A);

        return is_array($item) ? $item : null;
    }

    /**
     * Mark item as processing
     *
     * @param int $id Queue item ID
     * @return bool Success
     */
    public static function mark_processing($id): int|false {
        global $wpdb;

        $table_name = $wpdb->prefix . self::TABLE_NAME;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Queue state uses a custom table; cached reads could duplicate work or miss a concurrent status transition.
        return $wpdb->update(
            $table_name,
            [
                'status' => 'processing',
                'started_at' => current_time('mysql'),
            ],
            ['id' => $id, 'status' => 'pending'],
            ['%s', '%s'],
            ['%d', '%s']
        );
    }

    /**
     * Mark item as completed
     *
     * @param int $id Queue item ID
     * @return bool Success
     */
    public static function mark_completed($id): int|false {
        global $wpdb;

        $table_name = $wpdb->prefix . self::TABLE_NAME;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Queue state uses a custom table; cached reads could duplicate work or miss a concurrent status transition.
        return $wpdb->update(
            $table_name,
            [
                'status' => 'completed',
                'completed_at' => current_time('mysql'),
            ],
            ['id' => $id],
            ['%s', '%s'],
            ['%d']
        );
    }

    /**
     * Mark item as failed
     *
     * @param int $id Queue item ID
     * @param string $error Error message
     * @param bool $no_retry If true, skip retries and fail immediately
     * @return bool Success
     */
    public static function mark_failed(int $id, string $error = '', bool $no_retry = false): int|false {
        global $wpdb;

        // Error text can embed request URLs that carry the API credentials
        // (query-string auth). Never persist those into the queue table, the
        // dead-letter copy, or the admin screens that read them.
        $error = WC_Multi_Store_API_Client::sanitize_error_message($error);

        $table_name = $wpdb->prefix . self::TABLE_NAME;

        // Increment attempts
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Queue state uses a custom table; cached reads could duplicate work or miss a concurrent status transition.
        $wpdb->query($wpdb->prepare(
            "UPDATE {$table_name} SET attempts = attempts + 1 WHERE id = %d",
            $id
        ));

        // Get current attempts
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Queue state uses a custom table; cached reads could duplicate work or miss a concurrent status transition.
        $attempts = $wpdb->get_var($wpdb->prepare(
            "SELECT attempts FROM {$table_name} WHERE id = %d",
            $id
        ));

        // If no_retry flag is set or max attempts reached, mark as failed permanently
        if ($no_retry || $attempts >= 3) {
            // Move to dead letter queue before marking as failed
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Queue state uses a custom table; cached reads could duplicate work or miss a concurrent status transition.
            $item = $wpdb->get_row(
                $wpdb->prepare("SELECT * FROM {$table_name} WHERE id = %d", $id),
                ARRAY_A
            );
            if ($item) {
                $item['last_error'] = $error;
                WC_Multi_Store_Dead_Letter_Queue::add_from_queue($item);
            }

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Queue state uses a custom table; cached reads could duplicate work or miss a concurrent status transition.
            return $wpdb->update(
                $table_name,
                [
                    'status' => 'failed',
                    'last_error' => $error,
                    'completed_at' => current_time('mysql'),
                ],
                ['id' => $id],
                ['%s', '%s', '%s'],
                ['%d']
            );
        } else {
            // Retry - keep as pending, schedule for later
            $retry_delay = pow(2, $attempts) * 5; // Exponential backoff: 10, 20, 40 minutes (the interval below is in minutes)
            $scheduled_at = (new DateTimeImmutable())->add(new DateInterval("PT{$retry_delay}M"))->format('Y-m-d H:i:s');

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Queue state uses a custom table; cached reads could duplicate work or miss a concurrent status transition.
            return $wpdb->update(
                $table_name,
                [
                    'status' => 'pending',
                    'last_error' => $error,
                    'scheduled_at' => $scheduled_at,
                ],
                ['id' => $id],
                ['%s', '%s', '%s'],
                ['%d']
            );
        }
    }

    /**
     * Get queue statistics
     *
     * @return array Statistics
     */
    public static function get_stats(): array {
        global $wpdb;

        $table_name = $wpdb->prefix . self::TABLE_NAME;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Queue state uses a custom table; cached reads could duplicate work or miss a concurrent status transition.
        $row = $wpdb->get_row(
            "SELECT
                SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending,
                SUM(CASE WHEN status = 'processing' THEN 1 ELSE 0 END) AS processing,
                SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) AS completed,
                SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed,
                COUNT(*) AS total
            FROM {$table_name}",
            ARRAY_A
        );

        return [
            'pending'    => (int) ($row['pending'] ?? 0),
            'processing' => (int) ($row['processing'] ?? 0),
            'completed'  => (int) ($row['completed'] ?? 0),
            'failed'     => (int) ($row['failed'] ?? 0),
            'total'      => (int) ($row['total'] ?? 0),
        ];
    }

    /** Count pending items, including tasks scheduled for a future run. */
    public static function count_pending(): int {
        global $wpdb;

        $table_name = $wpdb->prefix . self::TABLE_NAME;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name comes from the fixed plugin table name and the WordPress prefix.
        return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table_name} WHERE status = 'pending'");
    }

    /**
     * Get recent queue items for display
     *
     * @param int $limit Number of items to get
     * @param string $status Filter by status (all, pending, processing, completed, failed)
     * @param int $offset Pagination offset
     * @return array Queue items with product info
     */
    public static function get_recent_items(int $limit = 50, string $status = 'all', int $offset = 0): array {
        global $wpdb;

        $table_name = $wpdb->prefix . self::TABLE_NAME;
        $limit = max(1, $limit);

        // Note: never splice an already-prepare()'d fragment into a second
        // prepare() call — a literal "%" in the escaped value would desync the
        // placeholders in the outer query. Build one prepared statement per branch instead.
        $order_sql = "ORDER BY
                CASE status
                    WHEN 'processing' THEN 1
                    WHEN 'pending' THEN 2
                    WHEN 'failed' THEN 3
                    WHEN 'completed' THEN 4
                END,
                priority ASC,
                created_at DESC
            LIMIT %d OFFSET %d";

        if ($status !== 'all') {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Queue state uses a custom table; cached reads could duplicate work or miss a concurrent status transition.
            $items = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT * FROM {$table_name} WHERE status = %s {$order_sql}",
                    $status,
                    $limit,
                    max(0, $offset)
                ),
                ARRAY_A
            );
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Queue state uses a custom table; cached reads could duplicate work or miss a concurrent status transition.
            $items = $wpdb->get_results(
                $wpdb->prepare("SELECT * FROM {$table_name} {$order_sql}", $limit, max(0, $offset)),
                ARRAY_A
            );
        }

        // Batch-prime post + meta caches so per-row wc_get_product() hits cache instead of N+1 SQL
        if (!empty($items) && function_exists('_prime_post_caches')) {
            $product_ids = array_unique(array_map(static fn($item) => (int) $item['product_id'], $items));
            _prime_post_caches($product_ids, false, true);
        }

        foreach ($items as &$item) {
            $product = wc_get_product($item['product_id']);

            if (empty($item['product_sku'])) {
                $item['product_sku'] = $product ? $product->get_sku() : 'N/A';
            }

            $item['product_name'] = $product ? $product->get_name() : 'Deleted';
        }

        return $items;
    }

    /**
     * Clear old completed/failed items
     *
     * @param int $days Keep items from last X days
     * @return int Number of rows deleted
     */
    public static function cleanup($days = 7): int|false {
        global $wpdb;

        $table_name = $wpdb->prefix . self::TABLE_NAME;
        $cutoff_date = (new DateTimeImmutable())->sub(new DateInterval('P' . max(0, (int) $days) . 'D'))->format('Y-m-d H:i:s');

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Queue state uses a custom table; cached reads could duplicate work or miss a concurrent status transition.
        $deleted = $wpdb->query($wpdb->prepare(
            "DELETE FROM {$table_name}
            WHERE status IN ('completed', 'failed')
            AND completed_at < %s",
            $cutoff_date
        ));

        WC_Multi_Store_Logger::write(sprintf('Queue cleanup: removed %d old items', $deleted));

        return $deleted;
    }

    /**
     * Clear all queue items
     *
     * @return int Number of rows deleted
     */
    public static function clear_all(): int|false {
        global $wpdb;

        $table_name = esc_sql($wpdb->prefix . self::TABLE_NAME);
        return $wpdb->query("TRUNCATE TABLE {$table_name}");
    }

    /**
     * Reset items stuck in "processing" status
     * Items stuck for more than X minutes are reset to pending
     *
     * @param int $minutes Minutes threshold (default 10)
     * @return int Number of items reset
     */
    public static function reset_stuck_items($minutes = 10): int|false {
        global $wpdb;

        $table_name = $wpdb->prefix . self::TABLE_NAME;
        $cutoff_time = (new DateTimeImmutable())->sub(new DateInterval('PT' . max(0, (int) $minutes) . 'M'))->format('Y-m-d H:i:s');

        // Every reset counts as an attempt. An item that keeps crashing the worker (fatal error,
        // timeout) never reaches mark_failed(), so without this it would be retried forever; after
        // the third strike it is parked as failed where it is visible and can be retried by hand.
        // Rows hitting the limit this round are also copied to the dead-letter queue below —
        // the same path mark_failed() takes — so parked items show up on the dead-letter
        // screen and retry_item() has a DLQ entry to mark as retried.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Queue state uses a custom table; cached reads could duplicate work or miss a concurrent status transition.
        $doomed = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table_name}
            WHERE status = 'processing'
            AND started_at < %s
            AND attempts + 1 >= 3",
            $cutoff_time
        ), ARRAY_A);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Queue state uses a custom table; cached reads could duplicate work or miss a concurrent status transition.
        $reset_count = $wpdb->query($wpdb->prepare(
            "UPDATE {$table_name}
            SET status = IF(attempts + 1 >= 3, 'failed', 'pending'),
                completed_at = IF(attempts + 1 >= 3, %s, completed_at),
                attempts = attempts + 1, started_at = NULL
            WHERE status = 'processing'
            AND started_at < %s",
            current_time('mysql'),
            $cutoff_time
        ));

        if ($reset_count > 0) {
            WC_Multi_Store_Logger::write(sprintf(
                'Reset %d stuck items (processing for more than %d minutes)',
                $reset_count,
                $minutes
            ));

            if (is_array($doomed)) {
                foreach ($doomed as $item) {
                    $item['attempts']   = (int) ($item['attempts'] ?? 0) + 1; // The UPDATE above has already incremented it.
                    $item['last_error'] = sprintf(
                        'Stuck in processing for more than %d minutes (worker crash or timeout)',
                        max(0, (int) $minutes)
                    );
                    WC_Multi_Store_Dead_Letter_Queue::add_from_queue($item);
                    if (($item['sync_type'] ?? '') === 'delete_product' && class_exists('WC_Multi_Store_Deletion_Audit')) {
                        $extra = json_decode($item['extra_data'] ?? 'null', true);
                        WC_Multi_Store_Deletion_Audit::record_queue_outcome(
                            $item, is_array($extra) ? $extra : [], $item['last_error']
                        );
                    }
                }
            }
        }

        return $reset_count;
    }

    /**
     * Retry a single failed queue item by resetting it to pending.
     * Also marks any corresponding DLQ entry as retried.
     *
     * @param int $id Queue item ID
     * @return bool Success
     */
    public static function retry_item(int $id): bool {
        global $wpdb;

        $table_name = $wpdb->prefix . self::TABLE_NAME;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Queue state uses a custom table; cached reads could duplicate work or miss a concurrent status transition.
        $item = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$table_name} WHERE id = %d AND status = 'failed'", $id),
            ARRAY_A
        );

        if (!$item) {
            return false;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Queue state uses a custom table; cached reads could duplicate work or miss a concurrent status transition.
        $result = $wpdb->update(
            $table_name,
            [
                'status'       => 'pending',
                'attempts'     => 0,
                'last_error'   => null,
                'started_at'   => null,
                'completed_at' => null,
                'scheduled_at' => null,
            ],
            ['id' => $id],
            ['%s', '%d', '%s', '%s', '%s', '%s'],
            ['%d']
        );

        if ($result === false) {
            return false;
        }

        // Mark corresponding DLQ entry as retried so it doesn't accumulate duplicates
        if (class_exists('WC_Multi_Store_Dead_Letter_Queue')) {
            $dlq_table = $wpdb->prefix . WC_Multi_Store_Dead_Letter_Queue::TABLE_NAME;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Queue state uses a custom table; cached reads could duplicate work or miss a concurrent status transition.
            $wpdb->query($wpdb->prepare(
                "UPDATE {$dlq_table}
                 SET status = 'retried', retried_at = %s
                 WHERE original_queue_id = %d AND status = 'dead'",
                current_time('mysql'),
                $id
            ));
        }

        WC_Multi_Store_Logger::write(sprintf(
            'Queue item %d (product %d, store %s) manually reset to pending for retry',
            $id,
            $item['product_id'],
            $item['store_url']
        ));

        return true;
    }

    /**
     * Retry all failed items
     * Resets failed items back to pending for re-processing
     *
     * @return int Number of items reset
     */
    public static function retry_failed_items(): int|false {
        global $wpdb;

        $table_name = $wpdb->prefix . self::TABLE_NAME;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Queue state uses a custom table; cached reads could duplicate work or miss a concurrent status transition.
        $reset_count = $wpdb->query(
            "UPDATE {$table_name}
            SET status = 'pending',
                attempts = 0,
                last_error = NULL,
                started_at = NULL,
                completed_at = NULL,
                scheduled_at = NULL
            WHERE status = 'failed'"
        );

        if ($reset_count > 0) {
            // Also mark corresponding DLQ entries as retried
            if (class_exists('WC_Multi_Store_Dead_Letter_Queue')) {
                $dlq_table = $wpdb->prefix . WC_Multi_Store_Dead_Letter_Queue::TABLE_NAME;
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Queue state uses a custom table; cached reads could duplicate work or miss a concurrent status transition.
                $wpdb->query($wpdb->prepare(
                    "UPDATE {$dlq_table} SET status = 'retried', retried_at = %s WHERE status = 'dead'",
                    current_time('mysql')
                ));
            }

            WC_Multi_Store_Logger::write(sprintf(
                'Retry failed: %d items reset to pending for re-processing',
                $reset_count
            ));
        }

        return $reset_count;
    }

    /**
     * Clear all failed items from queue
     *
     * @return int Number of items deleted
     */
    public static function clear_failed(): int|false {
        global $wpdb;

        $table_name = $wpdb->prefix . self::TABLE_NAME;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Queue state uses a custom table; cached reads could duplicate work or miss a concurrent status transition.
        $deleted = $wpdb->query(
            "DELETE FROM {$table_name} WHERE status = 'failed'"
        );

        if ($deleted > 0) {
            WC_Multi_Store_Logger::write(sprintf('Cleared %d failed queue items', $deleted));
        }

        return $deleted;
    }

    /**
     * Clear all completed items from queue
     *
     * @return int Number of items deleted
     */
    public static function clear_completed(): int|false {
        global $wpdb;

        $table_name = $wpdb->prefix . self::TABLE_NAME;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Queue state uses a custom table; cached reads could duplicate work or miss a concurrent status transition.
        $deleted = $wpdb->query(
            "DELETE FROM {$table_name} WHERE status = 'completed'"
        );

        if ($deleted > 0) {
            WC_Multi_Store_Logger::write(sprintf('Cleared %d completed queue items', $deleted));
        }

        return $deleted;
    }

    /**
     * Clear all pending items from queue
     *
     * @return int Number of items deleted
     */
    public static function clear_pending(): int|false {
        global $wpdb;

        $table_name = $wpdb->prefix . self::TABLE_NAME;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Queue state uses a custom table; cached reads could duplicate work or miss a concurrent status transition.
        $deleted = $wpdb->query(
            "DELETE FROM {$table_name} WHERE status = 'pending'"
        );

        if ($deleted > 0) {
            WC_Multi_Store_Logger::write(sprintf('Cleared %d pending queue items', $deleted));
        }

        return $deleted;
    }
}
