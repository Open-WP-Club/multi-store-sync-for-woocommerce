<?php
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Custom table name is fixed; all filter values use prepared placeholders and ordering is whitelisted.
/**
 * Deletion Audit Log Class
 * Enhanced logging specifically for product deletions
 *
 * @package WC_Multi_Store_Sync
 */

if (!defined('ABSPATH')) {
    exit;
}

class WC_Multi_Store_Deletion_Audit {

    use WC_Multi_Store_Archive_Before_Delete;

    /**
     * Database table name
     *
     * @var string
     */
    private const string TABLE_NAME = 'wc_mss_deletion_audit';

    /**
     * Create the deletion audit table
     */
    public static function create_table(): bool {
        global $wpdb;

        $table_name = $wpdb->prefix . self::TABLE_NAME;
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$table_name} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            product_id bigint(20) unsigned NOT NULL,
            product_sku varchar(100) DEFAULT NULL,
            product_name text DEFAULT NULL,
            user_id bigint(20) unsigned NOT NULL,
            user_name varchar(255) DEFAULT NULL,
            deletion_type varchar(50) NOT NULL DEFAULT 'manual',
            stores_affected text NOT NULL,
            product_data_before longtext DEFAULT NULL,
            product_data_after longtext DEFAULT NULL,
            status varchar(50) NOT NULL DEFAULT 'pending',
            error_message text DEFAULT NULL,
            deleted_at datetime NOT NULL,
            completed_at datetime DEFAULT NULL,
            PRIMARY KEY  (id),
            KEY product_id (product_id),
            KEY product_sku (product_sku),
            KEY user_id (user_id),
            KEY deleted_at (deleted_at),
            KEY status (status)
        ) $charset_collate;";

        if (!WC_Multi_Store_Database_Schema::apply($sql)) {
            return false;
        }

        WC_Multi_Store_Logger::write('Deletion audit table created/verified');

        return true;
    }

    /**
     * Log a product deletion
     *
     * @param int $product_id Product ID
     * @param array $stores_affected Array of store URLs
     * @param string $deletion_type Type of deletion (manual, bulk, category, etc.)
     * @param array|null $product_snapshot Product data captured before WordPress removed it
     * @return int|false Audit log ID or false on failure
     */
    public static function log_deletion(int $product_id, array $stores_affected = [], string $deletion_type = 'manual', ?array $product_snapshot = null): int|false {
        global $wpdb;

        if ($product_snapshot === null) {
            $product = wc_get_product($product_id);
            if (!$product) {
                WC_Multi_Store_Logger::write(sprintf('Deletion audit: Product ID %d not found', $product_id));
                return false;
            }
            $product_snapshot = self::capture_product_data($product);
        }

        $current_user = wp_get_current_user();
        $user_id = $current_user->ID;
        $user_name = $current_user->display_name;

        // Prepare stores affected
        $stores_json = json_encode($stores_affected);

        // Insert audit log
        $table_name = $wpdb->prefix . self::TABLE_NAME;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Deletion audits use a custom table and must reflect the latest deletion outcomes.
        $result = $wpdb->insert(
            $table_name,
            [
                'product_id' => $product_id,
                'product_sku' => $product_snapshot['sku'],
                'product_name' => $product_snapshot['name'],
                'user_id' => $user_id,
                'user_name' => $user_name,
                'deletion_type' => $deletion_type,
                'stores_affected' => $stores_json,
                'product_data_before' => json_encode($product_snapshot),
                'product_data_after' => wp_json_encode(['stores' => []]),
                'status' => 'pending',
                'deleted_at' => current_time('mysql'),
            ],
            [
                '%d', // product_id
                '%s', // product_sku
                '%s', // product_name
                '%d', // user_id
                '%s', // user_name
                '%s', // deletion_type
                '%s', // stores_affected
                '%s', // product_data_before
                '%s', // product_data_after
                '%s', // status
                '%s', // deleted_at
            ]
        );

        if ($result === false) {
            WC_Multi_Store_Logger::write(sprintf(
                'Failed to create deletion audit log for product ID %d: %s',
                $product_id,
                $wpdb->last_error
            ));
            return false;
        }

        $audit_id = $wpdb->insert_id;

        WC_Multi_Store_Logger::write(sprintf(
            'Deletion audit log created: ID %d, Product ID %d, User: %s, Stores: %d',
            $audit_id,
            $product_id,
            $user_name,
            count($stores_affected)
        ));

        return $audit_id;
    }

    /**
     * Update audit log status
     *
     * @param int $audit_id Audit log ID
     * @param string $status Status (pending, completed, failed)
     * @param string|null $error_message Optional error message
     * @return bool Success
     */
    public static function update_status(int $audit_id, string $status, ?string $error_message = null): bool {
        global $wpdb;

        $table_name = $wpdb->prefix . self::TABLE_NAME;

        $update_data = [
            'status' => $status,
        ];

        $update_format = ['%s'];

        if ($status === 'completed' || $status === 'failed') {
            $update_data['completed_at'] = current_time('mysql');
            $update_format[] = '%s';
        }

        if ($error_message !== null) {
            $update_data['error_message'] = $error_message;
            $update_format[] = '%s';
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Deletion audits use a custom table and must reflect the latest deletion outcomes.
        $result = $wpdb->update(
            $table_name,
            $update_data,
            ['id' => $audit_id],
            $update_format,
            ['%d']
        );

        return $result !== false;
    }

    /**
     * Record only the outcome committed by the queue transition. Retryable
     * failures keep their store pending until the queue reaches a terminal state.
     */
    public static function record_queue_outcome(array $queue_item, array $extra, ?string $worker_error = null): void {
        try {
            $audit_id = (int) ($extra['audit_id'] ?? 0);
            if ($audit_id <= 0 && $queue_item['source'] === 'product_delete' && !empty($queue_item['created_at'])) {
                $audit_id = self::find_legacy_audit_id(
                    (int) $queue_item['product_id'], $queue_item['store_url'], $queue_item['created_at']
                );
            }
            if (!$audit_id) {
                return;
            }

            global $wpdb;
            $table_name = $wpdb->prefix . WC_Multi_Store_Queue_Table::TABLE_NAME;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Audit the persisted queue transition, including retries and database failures.
            $terminal = $wpdb->get_row($wpdb->prepare(
                "SELECT status, last_error FROM {$table_name} WHERE id = %d AND status IN ('completed', 'failed')",
                $queue_item['id']
            ), ARRAY_A);
            if ($terminal && in_array($terminal['status'], ['completed', 'failed'], true)) {
                self::record_store_outcome(
                    $audit_id,
                    $queue_item['store_url'],
                    $terminal['status'],
                    $terminal['status'] === 'failed' ? ($worker_error ?? $terminal['last_error']) : null
                );
            }
        } catch (\Throwable $error) {
            WC_Multi_Store_Logger::write(
                sprintf('Could not record deletion audit for queue item %d: %s',
                    $queue_item['id'],
                    WC_Multi_Store_API_Client::sanitize_error_message($error->getMessage())
                ),
                'error'
            );
        }
    }

    /**
     * Record a terminal store outcome and recompute the overall audit status.
     */
    public static function record_store_outcome(
        int $audit_id,
        string $store_url,
        string $status,
        ?string $error_message = null,
        bool $only_missing = false
    ): bool {
        global $wpdb;

        $table_name = $wpdb->prefix . self::TABLE_NAME;
        $outcome = ['status' => $status];
        if ($status === 'failed' && $error_message !== null) {
            $outcome['error'] = WC_Multi_Store_API_Client::sanitize_error_message($error_message);
        }

        // A queue worker can finish while the deletion hook records an enqueue
        // failure for another store. Replay against the latest state on conflict.
        for ($attempt = 0; $attempt < 5; $attempt++) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Read the current audit state for a compare-and-swap update.
            $audit = $wpdb->get_row($wpdb->prepare(
                "SELECT stores_affected, product_data_after FROM {$table_name} WHERE id = %d",
                $audit_id
            ), ARRAY_A);
            if (!$audit) {
                return false;
            }

            $stores = json_decode($audit['stores_affected'], true);
            if (!is_array($stores) || !in_array($store_url, $stores, true)) {
                return false;
            }

            $previous = $audit['product_data_after'];
            $after = $previous === null ? ['stores' => [], 'legacy' => true] : json_decode($previous, true);
            $existing = $after['stores'][$store_url] ?? null;
            if ($existing === $outcome || ($only_missing && $existing !== null)) {
                return true;
            }
            $after['stores'][$store_url] = $outcome;

            $pending = false;
            $errors = [];
            foreach ($stores as $affected_store) {
                $store_result = $after['stores'][$affected_store] ?? null;
                if ($store_result === null) {
                    $pending = true;
                } elseif ($store_result['status'] === 'failed') {
                    $errors[] = $affected_store . ': ' . ($store_result['error'] ?? 'Deletion failed');
                }
            }

            $aggregate_error = $errors === [] ? null : implode("\n", $errors);
            $encoded = wp_json_encode($after);
            if ($encoded === false) {
                break;
            }

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Match the prior snapshot to avoid overwriting concurrent per-store outcomes.
            $updated = $wpdb->update($table_name, [
                'product_data_after' => $encoded,
                'status' => $pending ? 'pending' : ($errors === [] ? 'completed' : 'failed'),
                'error_message' => $aggregate_error,
                'completed_at' => $pending ? null : current_time('mysql'),
            ], ['id' => $audit_id, 'product_data_after' => $previous], ['%s', '%s', '%s', '%s'], ['%d', '%s']);
            if ($updated === 1) {
                return true;
            }
            if ($updated === false) {
                break;
            }
        }

        WC_Multi_Store_Logger::write(sprintf('Could not update deletion audit %d for store %s', $audit_id, $store_url), 'error');
        return false;
    }

    /**
     * Restore missing audit outcomes from terminal queue rows before they expire.
     * Returns false if any evidence could not be read or recorded.
     */
    public static function reconcile_pending_outcomes(): bool {
        global $wpdb;

        $audit_table = $wpdb->prefix . self::TABLE_NAME;
        $queue_table = $wpdb->prefix . WC_Multi_Store_Queue_Table::TABLE_NAME;
        $after_id = 0;
        $complete = true;
        $batch_size = 100;

        do {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Maintenance reads current audit rows in primary-key order.
            $audits = $wpdb->get_results($wpdb->prepare(
                "SELECT id, product_id, stores_affected, product_data_after FROM {$audit_table}
                 WHERE status = 'pending' AND id > %d ORDER BY id ASC LIMIT %d",
                $after_id,
                $batch_size
            ), ARRAY_A);
            if (!is_array($audits) || !empty($wpdb->last_error)) {
                return false;
            }

            foreach ($audits as $audit) {
                $after_id = (int) $audit['id'];
                $stores = json_decode($audit['stores_affected'], true);
                $after = json_decode($audit['product_data_after'] ?? 'null', true);
                if (!is_array($stores) || $stores === []) {
                    continue;
                }
                $missing = array_diff_key(array_fill_keys($stores, true), $after['stores'] ?? []);
                if ($missing === []) {
                    continue;
                }

                // Include pending/processing rows: a newer retry takes precedence
                // over an older terminal row for the same audit and store.
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Product ID is bound and queue rows are read from the database.
                $items = $wpdb->get_results($wpdb->prepare(
                    "SELECT store_url, status, last_error, extra_data FROM {$queue_table}
                     WHERE product_id = %d AND sync_type = 'delete_product' ORDER BY id DESC",
                    $audit['product_id']
                ), ARRAY_A);
                if (!is_array($items) || !empty($wpdb->last_error)) {
                    $complete = false;
                    continue;
                }

                foreach ($items as $item) {
                    $store_url = $item['store_url'];
                    $extra = json_decode($item['extra_data'] ?? 'null', true);
                    if (!isset($missing[$store_url]) || (int) ($extra['audit_id'] ?? 0) !== $after_id) {
                        continue;
                    }

                    unset($missing[$store_url]);
                    $status = $item['status'];
                    if (in_array($status, ['completed', 'failed'], true)
                        && !self::record_store_outcome($after_id, $store_url, $status, $item['last_error'], only_missing: true)) {
                        $complete = false;
                    }
                    if ($missing === []) {
                        break;
                    }
                }
            }
        } while (count($audits) === $batch_size);

        return $complete;
    }

    /**
     * Resolve an older queue item without an audit ID only when there is one
     * compatible pending audit. New audits always require an explicit ID.
     */
    public static function find_legacy_audit_id(int $product_id, string $store_url, string $queued_at): ?int {
        global $wpdb;

        $table_name = $wpdb->prefix . self::TABLE_NAME;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Legacy queue items are matched to current pending audit rows.
        $audits = $wpdb->get_results($wpdb->prepare(
            "SELECT id, stores_affected, product_data_after FROM {$table_name}
             WHERE product_id = %d AND status = 'pending' AND deleted_at <= %s",
            $product_id,
            $queued_at
        ), ARRAY_A);

        $match = null;
        foreach ($audits ?? [] as $audit) {
            $after = $audit['product_data_after'];
            $stores = json_decode($audit['stores_affected'], true);
            if (($after !== null && empty(json_decode($after, true)['legacy']))
                || !is_array($stores) || !in_array($store_url, $stores, true)) {
                continue;
            }
            if ($match !== null) {
                return null;
            }
            $match = (int) $audit['id'];
        }

        return $match;
    }

    /**
     * Capture product data for audit trail
     *
     * @param WC_Product $product Product object
     * @return array Product data
     */
    public static function capture_product_data(WC_Product $product): array {
        $data = [
            'id' => $product->get_id(),
            'name' => $product->get_name(),
            'sku' => $product->get_sku(),
            'type' => $product->get_type(),
            'status' => $product->get_status(),
            'price' => $product->get_price(),
            'regular_price' => $product->get_regular_price(),
            'sale_price' => $product->get_sale_price(),
            'stock_quantity' => $product->get_stock_quantity(),
            'stock_status' => $product->get_stock_status(),
            'manage_stock' => $product->get_manage_stock(),
            'categories' => [],
            'tags' => [],
            'images' => [],
        ];

        // Get categories
        $category_ids = $product->get_category_ids();
        foreach ($category_ids as $cat_id) {
            $term = get_term($cat_id, 'product_cat');
            if ($term && !is_wp_error($term)) {
                $data['categories'][] = $term->name;
            }
        }

        // Get tags
        $tag_ids = $product->get_tag_ids();
        foreach ($tag_ids as $tag_id) {
            $term = get_term($tag_id, 'product_tag');
            if ($term && !is_wp_error($term)) {
                $data['tags'][] = $term->name;
            }
        }

        // Get images
        $image_id = $product->get_image_id();
        if ($image_id) {
            $data['images']['main'] = wp_get_attachment_url($image_id);
        }

        $gallery_ids = $product->get_gallery_image_ids();
        foreach ($gallery_ids as $gallery_id) {
            $data['images']['gallery'][] = wp_get_attachment_url($gallery_id);
        }

        // For variable products, include variations
        if ($product->is_type('variable')) {
            $data['variations'] = [];
            $variations = $product->get_children();

            foreach ($variations as $variation_id) {
                $variation = wc_get_product($variation_id);
                if ($variation) {
                    $data['variations'][] = [
                        'id' => $variation_id,
                        'sku' => $variation->get_sku(),
                        'price' => $variation->get_price(),
                        'stock' => $variation->get_stock_quantity(),
                    ];
                }
            }
        }

        return $data;
    }

    /**
     * Get audit logs with filters
     *
     * @param array $args Query arguments
     * @return array Audit logs
     */
    public static function get_logs(array $args = []): array {
        global $wpdb;

        $defaults = [
            'limit' => 50,
            'offset' => 0,
            'product_id' => null,
            'user_id' => null,
            'status' => null,
            'deletion_type' => null,
            'date_from' => null,
            'date_to' => null,
            'orderby' => 'deleted_at',
            'order' => 'DESC',
        ];

        $args = wp_parse_args($args, $defaults);

        $table_name = $wpdb->prefix . self::TABLE_NAME;

        [$where_sql, $where_values] = self::build_where_clause($args);

        $allowed_columns = ['id', 'product_id', 'product_sku', 'product_name', 'user_id', 'deletion_type', 'status', 'deleted_at', 'completed_at'];
        if (!in_array($args['orderby'], $allowed_columns, true)) {
            $args['orderby'] = 'deleted_at';
        }
        $orderby = sanitize_sql_orderby($args['orderby'] . ' ' . $args['order']);
        if (!$orderby) {
            $orderby = 'deleted_at DESC';
        }

        $sql = "SELECT * FROM {$table_name} WHERE {$where_sql} ORDER BY {$orderby} LIMIT %d OFFSET %d";
        $where_values[] = $args['limit'];
        $where_values[] = $args['offset'];

        if (!empty($where_values)) {
            $sql = $wpdb->prepare($sql, $where_values);
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Deletion audits use a custom table and must reflect the latest deletion outcomes. SQL structure uses fixed table names and allowlisted ordering; runtime filters and pagination values are passed to prepare().
        $results = $wpdb->get_results($sql, ARRAY_A);

        // Decode JSON fields
        foreach ($results as &$result) {
            $result['stores_affected'] = json_decode($result['stores_affected'], true);
            $result['product_data_before'] = json_decode($result['product_data_before'], true);
            $result['product_data_after'] = json_decode($result['product_data_after'] ?? 'null', true);
        }

        return $results;
    }

    /**
     * Get total count of audit logs
     *
     * @param array $args Query arguments
     * @return int Total count
     */
    public static function get_total_count(array $args = []): int {
        global $wpdb;

        $defaults = [
            'product_id' => null,
            'user_id' => null,
            'status' => null,
            'deletion_type' => null,
            'date_from' => null,
            'date_to' => null,
        ];

        $args = wp_parse_args($args, $defaults);

        $table_name = $wpdb->prefix . self::TABLE_NAME;

        [$where_sql, $where_values] = self::build_where_clause($args);

        $sql = "SELECT COUNT(*) FROM {$table_name} WHERE {$where_sql}";

        if (!empty($where_values)) {
            $sql = $wpdb->prepare($sql, $where_values);
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Deletion audits use a custom table and must reflect the latest deletion outcomes. SQL structure uses fixed table names and allowlisted ordering; runtime filters and pagination values are passed to prepare().
        return (int) $wpdb->get_var($sql);
    }

    /**
     * Build the WHERE clause + prepared values shared by get_logs() and
     * get_total_count() — both filter on the same subset of $args.
     *
     * @param array $args Filter arguments (product_id, user_id, status, deletion_type, date_from, date_to)
     * @return array{0: string, 1: array} [$where_sql, $where_values]
     */
    private static function build_where_clause(array $args): array {
        $where = ['1=1'];
        $where_values = [];

        if ($args['product_id']) {
            $where[] = 'product_id = %d';
            $where_values[] = $args['product_id'];
        }

        if ($args['user_id']) {
            $where[] = 'user_id = %d';
            $where_values[] = $args['user_id'];
        }

        if ($args['status']) {
            $where[] = 'status = %s';
            $where_values[] = $args['status'];
        }

        if ($args['deletion_type']) {
            $where[] = 'deletion_type = %s';
            $where_values[] = $args['deletion_type'];
        }

        if ($args['date_from']) {
            $where[] = 'deleted_at >= %s';
            $where_values[] = $args['date_from'];
        }

        if ($args['date_to']) {
            $where[] = 'deleted_at <= %s';
            $where_values[] = $args['date_to'];
        }

        return [implode(' AND ', $where), $where_values];
    }

    /**
     * Delete old audit logs
     *
     * @param int $days Days to keep (default 90)
     * @return int Number of deleted logs
     */
    public static function cleanup_old_logs(int $days = 90): int {
        global $wpdb;

        $table_name = $wpdb->prefix . self::TABLE_NAME;

        $cutoff_date = date('Y-m-d H:i:s', strtotime("-{$days} days"));

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Deletion audits use a custom table and must reflect the latest deletion outcomes.
        $records = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$table_name} WHERE deleted_at < %s ORDER BY deleted_at ASC",
                $cutoff_date
            ),
            ARRAY_A
        );

        // The audit trail is evidence: never delete rows that could not be archived first.
        if (!empty($records) && self::archive_records_to_json('deletion-audit', $records, 'deleted_at') === false) {
            WC_Multi_Store_Logger::write('Deletion audit cleanup skipped: the archive file could not be written', 'error');
            return 0;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Deletion audits use a custom table and must reflect the latest deletion outcomes.
        $result = $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$table_name} WHERE deleted_at < %s",
                $cutoff_date
            )
        );

        WC_Multi_Store_Logger::write(sprintf('Cleaned up %d old deletion audit logs', $result));

        return $result;
    }
}
