<?php
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table names are fixed; filters use placeholders and pagination values are prepared.
/**
 * Conflict Detector
 * Detects changes made manually on remote stores before overwriting them
 *
 * @package WC_Multi_Store_Sync
 */

if (!defined('ABSPATH')) {
    exit;
}

class WC_Multi_Store_Conflict_Detector {
    use WC_Multi_Store_Ajax_Auth_Guard;

    /**
     * DB table names (without prefix)
     */
    const HASHES_TABLE = 'wc_mss_conflict_hashes';
    const LOG_TABLE    = 'wc_mss_conflict_log';

    /**
     * Legacy option keys (kept for migration only)
     */
    const LEGACY_HASH_OPTION_KEY = 'wc_mss_remote_product_hashes';
    const LEGACY_CONFLICT_LOG_KEY = 'wc_mss_conflict_log';

    /** @param array<string, mixed> $data */
    private static function send_ajax_error(array $data): void {
        wp_send_json_error($data);
    }

    /**
     * Fields to compare for conflict detection
     */
    const TRACKED_FIELDS = [
        'name',
        'description',
        'short_description',
        'regular_price',
        'sale_price',
        'sku',
        'stock_quantity',
        'stock_status',
        'status',
        'weight',
        'categories',
    ];

    /**
     * Create database tables for hashes and conflict log
     */
    public static function create_table(): bool {
        global $wpdb;

        $charset_collate = $wpdb->get_charset_collate();

        $hashes_table = $wpdb->prefix . self::HASHES_TABLE;
        $sql_hashes = "CREATE TABLE {$hashes_table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            local_product_id bigint(20) unsigned NOT NULL,
            store_url_hash varchar(32) NOT NULL,
            store_url varchar(500) NOT NULL,
            hash varchar(32) NOT NULL,
            snapshot longtext DEFAULT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY idx_product_store (local_product_id, store_url_hash),
            KEY idx_local_product_id (local_product_id)
        ) {$charset_collate};";

        $log_table = $wpdb->prefix . self::LOG_TABLE;
        $sql_log = "CREATE TABLE {$log_table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            local_product_id bigint(20) unsigned NOT NULL,
            remote_product_id bigint(20) unsigned NOT NULL,
            store_url varchar(500) NOT NULL,
            changed_fields text NOT NULL,
            detected_at datetime NOT NULL,
            resolved tinyint(1) NOT NULL DEFAULT 0,
            resolution varchar(50) DEFAULT NULL,
            resolved_at datetime DEFAULT NULL,
            legacy_entry_key char(64) DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY idx_legacy_entry_key (legacy_entry_key),
            KEY idx_resolved (resolved),
            KEY idx_store_url (store_url(191)),
            KEY idx_detected_at (detected_at),
            KEY idx_local_product_id (local_product_id),
            KEY idx_resolved_detected (resolved, detected_at),
            KEY idx_product_resolved (local_product_id, resolved)
        ) {$charset_collate};";

        if (!WC_Multi_Store_Database_Schema::apply($sql_hashes, $sql_log) || !self::maybe_migrate_from_options()) {
            return false;
        }

        WC_Multi_Store_Logger::write('Conflict detector tables created/upgraded');

        return true;
    }

    /**
     * One-time migration from wp_options to dedicated tables
     */
    public static function maybe_migrate_from_options(): bool {
        if (get_option('wc_mss_conflict_db_migrated')) {
            return true;
        }

        global $wpdb;

        $old_hashes = get_option(self::LEGACY_HASH_OPTION_KEY, []);
        $old_log = get_option(self::LEGACY_CONFLICT_LOG_KEY, []);
        if ((!is_array($old_hashes) && !empty($old_hashes)) || (!is_array($old_log) && !empty($old_log))) {
            WC_Multi_Store_Logger::write('Conflict history migration found invalid legacy option data', 'error');
            return false;
        }
        $old_hashes = is_array($old_hashes) ? $old_hashes : [];
        $old_log = is_array($old_log) ? $old_log : [];

        $hashes_table = $wpdb->prefix . self::HASHES_TABLE;
        foreach ($old_hashes as $key => $entry) {
            // Key format: "{product_id}_{md5(store_url)}"
            $parts = explode('_', (string) $key, 2);
            if (count($parts) !== 2 || !is_array($entry)) {
                WC_Multi_Store_Logger::write('Conflict history migration found an invalid legacy snapshot', 'error');
                return false;
            }
            $snapshot = wp_json_encode($entry['snapshot'] ?? null);
            if ($snapshot === false) {
                return false;
            }

            // Preserve a newer snapshot if this row has already been migrated.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Legacy snapshot migration.
            $copied = $wpdb->query($wpdb->prepare(
                "INSERT INTO {$hashes_table}
                    (local_product_id, store_url_hash, store_url, hash, snapshot, updated_at)
                 VALUES (%d, %s, %s, %s, %s, %s)
                 ON DUPLICATE KEY UPDATE id = id",
                (int) $parts[0],
                $parts[1],
                '',
                $entry['hash'] ?? '',
                $snapshot,
                isset($entry['timestamp'])
                    ? gmdate('Y-m-d H:i:s', $entry['timestamp'])
                    : current_time('mysql', true)
            ));
            if ($copied === false) {
                return false;
            }
        }

        $log_table = $wpdb->prefix . self::LOG_TABLE;
        foreach (array_reverse($old_log, true) as $key => $entry) {
            if (!is_array($entry)) {
                WC_Multi_Store_Logger::write('Conflict history migration found an invalid legacy log entry', 'error');
                return false;
            }
            $changed_fields = wp_json_encode($entry['changed_fields'] ?? []);
            $encoded_entry = wp_json_encode([$key, $entry]);
            if ($changed_fields === false || $encoded_entry === false) {
                return false;
            }

            // The original array key distinguishes otherwise identical log entries.
            $entry_key = hash('sha256', $encoded_entry);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Retry-safe legacy log migration.
            $copied = $wpdb->query($wpdb->prepare(
                "INSERT INTO {$log_table}
                    (local_product_id, remote_product_id, store_url, changed_fields, detected_at, resolved,
                     resolution, resolved_at, legacy_entry_key)
                 VALUES (%d, %d, %s, %s, %s, %d, NULLIF(%s, ''), NULLIF(%s, ''), %s)
                 ON DUPLICATE KEY UPDATE id = id",
                (int) ($entry['local_product_id'] ?? 0),
                (int) ($entry['remote_product_id'] ?? 0),
                $entry['store_url'] ?? '',
                $changed_fields,
                $entry['detected_at'] ?? current_time('mysql', true),
                (int) ($entry['resolved'] ?? 0),
                $entry['resolution'] ?? '',
                $entry['resolved_at'] ?? '',
                $entry_key
            ));
            if ($copied === false) {
                return false;
            }
        }

        if (($old_hashes !== [] && !delete_option(self::LEGACY_HASH_OPTION_KEY))
            || ($old_log !== [] && !delete_option(self::LEGACY_CONFLICT_LOG_KEY))
            || !update_option('wc_mss_conflict_db_migrated', true, false)) {
            return false;
        }
        WC_Multi_Store_Logger::write('Conflict detector: migrated from wp_options to DB tables');

        return true;
    }

    /**
     * Check for conflicts before syncing a product to a remote store
     *
     * @param WC_Multi_Store_API_Client $client API client
     * @param int $remote_product_id Remote product ID
     * @param int $local_product_id Local product ID
     * @param string $store_url Remote store URL
     * @param array|null $remote_product The product as just fetched from the remote store, to save a second GET
     * @return array{has_conflict: bool, changed_fields: array, remote_data: array|null, conflict_id?: int, baseline_missing?: bool, error?: string}
     */
    public static function check_for_conflicts(
        WC_Multi_Store_API_Client $client,
        int $remote_product_id,
        int $local_product_id,
        string $store_url,
        ?array $remote_product = null
    ): array {
        $settings = self::get_settings();
        if (empty($settings['enabled'])) {
            return ['has_conflict' => false, 'changed_fields' => [], 'remote_data' => null];
        }

        if ($remote_product === null || filter_var($remote_product['id'] ?? null, FILTER_VALIDATE_INT) !== $remote_product_id) {
            $remote_product = $client->get_product($remote_product_id);
        }
        if (is_wp_error($remote_product)) {
            return ['has_conflict' => false, 'changed_fields' => [], 'remote_data' => null, 'error' => $remote_product->get_error_message()];
        }

        $last_known_hash = self::get_stored_hash($local_product_id, $store_url);

        if (!$last_known_hash) {
            if ($settings['action_on_conflict'] === 'primary_wins') {
                // No prior baseline means we cannot know which fields drifted.
                // Let the engine perform a full repair before saving a baseline.
                return ['has_conflict' => false, 'changed_fields' => [], 'remote_data' => $remote_product, 'baseline_missing' => true];
            }
            self::store_hash($local_product_id, $store_url, $remote_product);
            return ['has_conflict' => false, 'changed_fields' => [], 'remote_data' => $remote_product];
        }

        $current_hash = self::calculate_hash($remote_product);

        if ($current_hash === $last_known_hash) {
            return ['has_conflict' => false, 'changed_fields' => [], 'remote_data' => $remote_product];
        }

        $changed_fields = self::identify_changed_fields($remote_product, $local_product_id, $store_url);

        $conflict_id = self::log_conflict($local_product_id, $remote_product_id, $store_url, $changed_fields);

        // Nobody has to act on a conflict the primary resolves by itself.
        if ($settings['action_on_conflict'] !== 'primary_wins') {
            WC_Multi_Store_Email_Notifications::trigger_conflict_detected($local_product_id, $remote_product_id, $store_url, $changed_fields);
        }

        WC_Multi_Store_Logger::write(sprintf(
            'CONFLICT DETECTED: Product #%d on %s was modified remotely. Changed fields: %s',
            $local_product_id,
            $store_url,
            implode(', ', $changed_fields)
        ), 'warning');

        return [
            'has_conflict'   => true,
            'changed_fields' => $changed_fields,
            'remote_data'    => $remote_product,
            'conflict_id'    => $conflict_id,
        ];
    }

    /**
     * Store the hash of a remote product after a successful sync
     */
    public static function store_hash(int $local_product_id, string $store_url, array $remote_product): bool {
        global $wpdb;

        $table = $wpdb->prefix . self::HASHES_TABLE;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conflict state uses custom tables; cached hashes or decisions could resolve the wrong product state.
        return $wpdb->query($wpdb->prepare(
            "INSERT INTO {$table}
                (local_product_id, store_url_hash, store_url, hash, snapshot, updated_at)
             VALUES (%d, %s, %s, %s, %s, %s)
             ON DUPLICATE KEY UPDATE
                store_url  = VALUES(store_url),
                hash       = VALUES(hash),
                snapshot   = VALUES(snapshot),
                updated_at = VALUES(updated_at)",
            $local_product_id,
            md5($store_url),
            $store_url,
            self::calculate_hash($remote_product),
            wp_json_encode(self::extract_tracked_fields($remote_product)),
            current_time('mysql', true)
        )) !== false;
    }

    /**
     * Get stored hash for a product/store combination
     */
    private static function get_stored_hash(int $local_product_id, string $store_url): ?string {
        global $wpdb;

        $table = $wpdb->prefix . self::HASHES_TABLE;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conflict state uses custom tables; cached hashes or decisions could resolve the wrong product state.
        return $wpdb->get_var($wpdb->prepare(
            "SELECT hash FROM {$table} WHERE local_product_id = %d AND store_url_hash = %s LIMIT 1",
            $local_product_id,
            md5($store_url)
        )) ?: null;
    }

    /**
     * Get stored snapshot for a product/store combination
     */
    private static function get_stored_snapshot(int $local_product_id, string $store_url): ?array {
        global $wpdb;

        $table = $wpdb->prefix . self::HASHES_TABLE;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conflict state uses custom tables; cached hashes or decisions could resolve the wrong product state.
        $json = $wpdb->get_var($wpdb->prepare(
            "SELECT snapshot FROM {$table} WHERE local_product_id = %d AND store_url_hash = %s LIMIT 1",
            $local_product_id,
            md5($store_url)
        ));

        if (!$json) {
            return null;
        }

        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Calculate a hash of the tracked fields in a remote product
     */
    private static function calculate_hash(array $remote_product): string {
        return md5(wp_json_encode(self::extract_tracked_fields($remote_product)));
    }

    /**
     * Extract only the tracked fields from remote product data
     */
    private static function extract_tracked_fields(array $product): array {
        $fields = [];
        foreach (self::TRACKED_FIELDS as $field) {
            $fields[$field] = $product[$field] ?? null;
        }
        return $fields;
    }

    /**
     * Identify which fields changed on the remote product
     */
    public static function identify_changed_fields(array $remote_product, int $local_product_id, string $store_url): array {
        $snapshot = self::get_stored_snapshot($local_product_id, $store_url);
        if (!$snapshot) {
            return ['unknown'];
        }

        $current = self::extract_tracked_fields($remote_product);
        $changed = [];

        foreach (self::TRACKED_FIELDS as $field) {
            if (wp_json_encode($snapshot[$field] ?? null) !== wp_json_encode($current[$field] ?? null)) {
                $changed[] = $field;
            }
        }

        return $changed;
    }

    /**
     * Log a conflict for admin review
     */
    private static function log_conflict(int $local_product_id, int $remote_product_id, string $store_url, array $changed_fields): int {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Conflict state uses custom tables; cached hashes or decisions could resolve the wrong product state.
        $wpdb->insert(
            $wpdb->prefix . self::LOG_TABLE,
            [
                'local_product_id'  => $local_product_id,
                'remote_product_id' => $remote_product_id,
                'store_url'         => $store_url,
                'changed_fields'    => wp_json_encode($changed_fields),
                'detected_at'       => current_time('mysql'),
                'resolved'          => 0,
            ],
            ['%d', '%d', '%s', '%s', '%s', '%d']
        );

        return (int) $wpdb->insert_id;
    }

    /**
     * Mark a conflict resolved because the sync that followed it overwrote the remote edit
     * with the primary's data (primary-wins mode). Call only after that sync succeeded.
     */
    public static function mark_auto_resolved(int $id): bool {
        global $wpdb;

        if ($id < 1) {
            return false;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conflict state uses custom tables; cached hashes or decisions could resolve the wrong product state.
        return $wpdb->update(
            $wpdb->prefix . self::LOG_TABLE,
            ['resolved' => 1, 'resolution' => 'auto_overwrite', 'resolved_at' => current_time('mysql')],
            ['id' => $id, 'resolved' => 0],
            ['%d', '%s', '%s'],
            ['%d', '%d']
        ) === 1;
    }

    /**
     * Get all conflicts with optional filters
     *
     * @param string $store_url  Filter by store URL (empty = all)
     * @param int    $limit      Max rows to return
     * @param int    $offset     Row offset for pagination
     * @param bool   $include_resolved  Include resolved conflicts (default true)
     */
    public static function get_conflicts(string $store_url = '', int $limit = 50, int $offset = 0, bool $include_resolved = true): array {
        global $wpdb;

        $table = $wpdb->prefix . self::LOG_TABLE;
        $queue = $wpdb->prefix . WC_Multi_Store_Queue_Table::TABLE_NAME;
        $columns = "{$table}.*, (SELECT status FROM {$queue} WHERE source = CONCAT('conflict_resolution_', {$table}.id) AND sync_type = 'conflict_resolution' ORDER BY id DESC LIMIT 1) AS queue_status";
        if ($store_url !== '') {
            if ($include_resolved) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conflict state uses custom tables; cached hashes or decisions could resolve the wrong product state.
                $rows = $wpdb->get_results($wpdb->prepare(
                    "SELECT {$columns} FROM {$table} WHERE store_url = %s ORDER BY detected_at DESC LIMIT %d OFFSET %d",
                    $store_url,
                    $limit,
                    $offset
                ), ARRAY_A);
            } else {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conflict state uses custom tables; cached hashes or decisions could resolve the wrong product state.
                $rows = $wpdb->get_results($wpdb->prepare(
                    "SELECT {$columns} FROM {$table} WHERE resolved = 0 AND store_url = %s ORDER BY detected_at DESC LIMIT %d OFFSET %d",
                    $store_url,
                    $limit,
                    $offset
                ), ARRAY_A);
            }
        } elseif ($include_resolved) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conflict state uses custom tables; cached hashes or decisions could resolve the wrong product state.
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT {$columns} FROM {$table} ORDER BY detected_at DESC LIMIT %d OFFSET %d",
                $limit,
                $offset
            ), ARRAY_A);
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conflict state uses custom tables; cached hashes or decisions could resolve the wrong product state.
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT {$columns} FROM {$table} WHERE resolved = 0 ORDER BY detected_at DESC LIMIT %d OFFSET %d",
                $limit,
                $offset
            ), ARRAY_A);
        }

        return array_map(static function (array $row): array {
            $row['changed_fields'] = json_decode($row['changed_fields'], true) ?? [];
            $row['resolved']       = (bool) $row['resolved'];
            return $row;
        }, $rows ?: []);
    }

    /** Count records matching the native admin list filters. */
    public static function get_conflict_count(string $store_url = '', bool $include_resolved = true): int {
        global $wpdb;
        $table = $wpdb->prefix . self::LOG_TABLE;
        $where = $include_resolved ? '1=1' : 'resolved = 0';
        if ($store_url !== '') {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Conflict state uses custom tables; cached hashes or decisions could resolve the wrong product state. Predicate is one of two fixed literals; the optional store URL is passed separately to prepare().
            return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE {$where} AND store_url = %s", $store_url));
        }
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed predicates and plugin table name only. Conflict state uses custom tables; cached hashes or decisions could resolve the wrong product state. Predicate is one of two fixed literals; the optional store URL is passed separately to prepare().
        return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE {$where}");
    }

    /** Queue a resolution; only the worker may mark the conflict resolved. */
    public static function resolve_conflict(int $id, string $resolution): bool {
        global $wpdb;

        if (!in_array($resolution, ['overwrite', 'keep_remote', 'merge'], true)) {
            return false;
        }
        $table = $wpdb->prefix . self::LOG_TABLE;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conflict state uses custom tables; cached hashes or decisions could resolve the wrong product state.
        $conflict = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$table} WHERE id = %d AND resolved = 0",
            $id
        ), ARRAY_A);
        if (!$conflict) {
            return false;
        }

        return WC_Multi_Store_Queue_Table::add(
            (int) $conflict['local_product_id'],
            $conflict['store_url'],
            'conflict_resolution',
            WC_Multi_Store_Queue_Manager::PRIORITY_HIGH,
            'conflict_resolution_' . $id,
            null,
            null,
            ['conflict_id' => $id, 'resolution' => $resolution]
        ) !== false;
    }

    /** Queue all unresolved conflicts, optionally filtered by store. */
    public static function resolve_all(string $store_url = '', string $resolution = 'overwrite'): int {
        global $wpdb;

        $table = $wpdb->prefix . self::LOG_TABLE;
        $ids = $store_url !== ''
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conflict state uses custom tables; cached hashes or decisions could resolve the wrong product state.
            ? $wpdb->get_col($wpdb->prepare("SELECT id FROM {$table} WHERE resolved = 0 AND store_url = %s", $store_url))
            : $wpdb->get_col("SELECT id FROM {$table} WHERE resolved = 0");
        $queued = 0;
        // ponytail: enqueues in this request; batch scheduling if large conflict counts cause timeouts.
        foreach ($ids as $id) {
            if (self::resolve_conflict((int) $id, $resolution)) {
                $queued++;
            }
        }
        return $queued;
    }

    /** Execute through the regular queue worker, including its retries and dead letters. */
    public static function process_resolution(int $id, string $resolution, int $product_id, string $store_url, array $store_config, WC_Multi_Store_Sync_Engine $engine): array {
        global $wpdb;

        if (!in_array($resolution, ['overwrite', 'keep_remote', 'merge'], true)) {
            return ['success' => false, 'message' => 'Invalid conflict resolution'];
        }
        $table = $wpdb->prefix . self::LOG_TABLE;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conflict state uses custom tables; cached hashes or decisions could resolve the wrong product state.
        $conflict = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$table} WHERE id = %d",
            $id
        ), ARRAY_A);
        if (!$conflict || (int) $conflict['local_product_id'] !== $product_id || $conflict['store_url'] !== $store_url) {
            return ['success' => false, 'message' => 'Conflict not found or queue target does not match'];
        }
        if (!empty($conflict['resolved'])) {
            return ['success' => true, 'message' => 'Conflict already resolved'];
        }
        $product = wc_get_product($product_id);
        if (!$product || $product->is_type('variation')) {
            return ['success' => false, 'message' => 'Conflict parent product not found'];
        }
        if (($store_config['status'] ?? '') !== 'active') {
            return ['success' => false, 'message' => 'Conflict store is inactive'];
        }

        $result = $engine->sync_product_to_store($product, $store_url, $store_config, 'full_product', 'conflict_resolution', [
            'resolution' => $resolution,
            'remote_product_id' => (int) $conflict['remote_product_id'],
            'changed_fields' => json_decode($conflict['changed_fields'], true) ?: [],
        ]);
        if (empty($result['success']) || !empty($result['skipped'])) {
            return ['success' => false, 'message' => $result['message'] ?? 'Conflict resolution did not complete'];
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conflict state uses custom tables; cached hashes or decisions could resolve the wrong product state.
        $updated = $wpdb->update(
            $wpdb->prefix . self::LOG_TABLE,
            ['resolved' => 1, 'resolution' => $resolution, 'resolved_at' => current_time('mysql')],
            ['id' => $id, 'resolved' => 0],
            ['%d', '%s', '%s'],
            ['%d', '%d']
        );
        return $updated !== 1
            ? ['success' => false, 'message' => 'Could not save conflict resolution']
            : $result;
    }

    /**
     * Delete conflicts that were resolved more than $days ago.
     * Unresolved conflicts are kept however old they are: they await review.
     *
     * @return int Number of rows deleted
     */
    public static function cleanup_resolved(int $days = 90): int {
        global $wpdb;

        if ($days < 1) {
            return 0;
        }

        $table_name = $wpdb->prefix . self::LOG_TABLE;
        // resolved_at is written with current_time('mysql'), so compare in site time.
        $cutoff = wp_date('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Retention delete on the plugin's custom conflict table.
        $deleted = $wpdb->query($wpdb->prepare(
            "DELETE FROM {$table_name} WHERE resolved = 1 AND resolved_at IS NOT NULL AND resolved_at < %s",
            $cutoff
        ));

        return max(0, (int) $deleted);
    }

    /**
     * Clear the entire conflict log
     */
    public static function clear_log(): void {
        global $wpdb;
        $table_name = esc_sql($wpdb->prefix . self::LOG_TABLE);
        $wpdb->query("TRUNCATE TABLE {$table_name}");
    }

    /**
     * Get conflict detection settings
     */
    public static function get_settings(): array {
        $settings = wp_parse_args(get_option('wc_mss_conflict_settings', []), [
            'enabled' => false,
            'action_on_conflict' => 'warn',
            'notify_email' => true,
        ]);

        // Primary-wins mode: remote edits are overwritten by the next sync, so never block
        // on them and never ask a human to decide.
        if (WC_Multi_Store_Settings::is_primary_authoritative()) {
            $settings['enabled'] = true;
            $settings['action_on_conflict'] = 'primary_wins';
        }

        return $settings;
    }

    /**
     * Update conflict detection settings
     */
    public static function update_settings(array $settings): void {
        $current = self::get_settings();
        update_option('wc_mss_conflict_settings', array_merge($current, $settings));
    }

    /**
     * Get conflict statistics
     */
    public static function get_stats(): array {
        global $wpdb;

        $table = $wpdb->prefix . self::LOG_TABLE;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conflict state uses custom tables; cached hashes or decisions could resolve the wrong product state.
        $total      = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conflict state uses custom tables; cached hashes or decisions could resolve the wrong product state.
        $unresolved = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE resolved = 0");
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conflict state uses custom tables; cached hashes or decisions could resolve the wrong product state.
        $stores     = (int) $wpdb->get_var("SELECT COUNT(DISTINCT store_url) FROM {$table}");

        return [
            'total'            => $total,
            'unresolved'       => $unresolved,
            'resolved'         => $total - $unresolved,
            'stores_affected'  => $stores,
        ];
    }

    /**
     * AJAX handler: Get conflicts
     */
    public static function ajax_get_conflicts(): void {
        if (!self::verify_admin_request('wc_mss_admin', __('Unauthorized', 'multi-store-sync-for-woocommerce'))) {
            return;
        }

        // verify_admin_request() above checks the AJAX nonce and manage_woocommerce capability.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only AJAX filters behind the shared auth guard.
        $store_url        = isset($_GET['store_url']) ? esc_url_raw(wp_unslash($_GET['store_url'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only AJAX filters behind the shared auth guard.
        $limit             = isset($_GET['limit']) ? absint(wp_unslash($_GET['limit'])) : 50;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only AJAX filters behind the shared auth guard.
        $offset            = isset($_GET['offset']) ? absint(wp_unslash($_GET['offset'])) : 0;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only AJAX filters behind the shared auth guard.
        $include_resolved = (isset($_GET['status']) ? sanitize_text_field(wp_unslash($_GET['status'])) : 'unresolved') !== 'unresolved';

        $conflicts = self::get_conflicts($store_url, $limit, $offset, $include_resolved);

        // Enrich with product display data — get_conflicts() stays a thin DB
        // read (and keeps its existing test coverage) since this is purely
        // a presentation concern of the admin table. Products are batch-loaded
        // once instead of one wc_get_product() call per row (each of which
        // fully hydrates a WC_Product with its own meta/term lookups).
        $product_ids = array_unique(array_column($conflicts, 'local_product_id'));
        $products_by_id = [];
        if (!empty($product_ids)) {
            foreach (wc_get_products(['include' => $product_ids, 'limit' => -1, 'return' => 'objects']) as $product) {
                $products_by_id[$product->get_id()] = $product;
            }
        }

        foreach ($conflicts as &$conflict) {
            $product = $products_by_id[$conflict['local_product_id']] ?? null;
            $conflict['product_name'] = $product ? $product->get_name() : __('(Product not found)', 'multi-store-sync-for-woocommerce');
            $conflict['product_sku']  = $product ? $product->get_sku() : '';
            $conflict['edit_url']     = $product ? get_edit_post_link($conflict['local_product_id']) : '';
        }
        unset($conflict);

        wp_send_json_success([
            'conflicts' => $conflicts,
            'stats'     => self::get_stats(),
        ]);
    }

    /**
     * AJAX handler: Resolve a conflict
     */
    public static function ajax_resolve_conflict(): void {
        check_ajax_referer('wc_mss_admin', 'nonce');
        if (!self::verify_admin_request('wc_mss_admin', __('Unauthorized', 'multi-store-sync-for-woocommerce'))) {
            return;
        }

        $id         = isset($_POST['id']) ? absint(wp_unslash($_POST['id'])) : 0;
        $resolution = isset($_POST['resolution']) ? sanitize_text_field(wp_unslash($_POST['resolution'])) : 'overwrite';

        if (!in_array($resolution, ['overwrite', 'keep_remote', 'merge'], true)) {
            self::send_ajax_error(['message' => __('Invalid resolution type', 'multi-store-sync-for-woocommerce')]);
            return;
        }

        if ($id > 0 && self::resolve_conflict($id, $resolution)) {
            wp_send_json_success(['message' => __('Conflict resolution queued. It will be marked resolved after successful processing.', 'multi-store-sync-for-woocommerce')]);
        } else {
            wp_send_json_error(['message' => __('Conflict not found or could not be queued', 'multi-store-sync-for-woocommerce')]);
        }
    }

    /**
     * AJAX handler: Resolve all conflicts
     */
    public static function ajax_resolve_all(): void {
        check_ajax_referer('wc_mss_admin', 'nonce');
        if (!self::verify_admin_request('wc_mss_admin', __('Unauthorized', 'multi-store-sync-for-woocommerce'))) {
            return;
        }

        $store_url  = isset($_POST['store_url']) ? sanitize_text_field(wp_unslash($_POST['store_url'])) : '';
        $resolution = isset($_POST['resolution']) ? sanitize_text_field(wp_unslash($_POST['resolution'])) : 'overwrite';

        if (!in_array($resolution, ['overwrite', 'keep_remote', 'merge'], true)) {
            wp_send_json_error(['message' => __('Invalid resolution type', 'multi-store-sync-for-woocommerce')]);
            return;
        }

        $queued = self::resolve_all($store_url, $resolution);

        wp_send_json_success([
            /* translators: %d: number of conflicts queued. */
            'message'  => sprintf(__('%d conflict resolution(s) queued; unresolved items remain visible until processing succeeds.', 'multi-store-sync-for-woocommerce'), $queued),
            'queued' => $queued,
        ]);
    }

    /**
     * AJAX handler: Toggle conflict detection on/off
     */
    public static function ajax_toggle(): void {
        check_ajax_referer('wc_mss_admin', 'nonce');
        if (!self::verify_admin_request('wc_mss_admin', __('Unauthorized', 'multi-store-sync-for-woocommerce'))) {
            return;
        }

        $enabled = isset($_POST['enabled']) && is_string($_POST['enabled']) && '1' === sanitize_text_field(wp_unslash($_POST['enabled']));
        self::update_settings(['enabled' => $enabled]);

        wp_send_json_success([
            'message' => $enabled
                ? __('Conflict detection enabled', 'multi-store-sync-for-woocommerce')
                : __('Conflict detection disabled', 'multi-store-sync-for-woocommerce'),
            'enabled' => $enabled,
        ]);
    }
}
