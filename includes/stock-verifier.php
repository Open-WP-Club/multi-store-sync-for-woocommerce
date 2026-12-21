<?php
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Table name is fixed; filter values are prepared, sort fields are sanitized, and pagination values are prepared below.
/**
 * Stock Verifier
 * Verifies stock levels on remote stores and tracks discrepancies
 *
 * @package WC_Multi_Store_Sync
 */

if (!defined('ABSPATH')) {
    exit;
}

class WC_Multi_Store_Stock_Verifier {

    /**
     * Verify stock on a remote store matches expected value
     *
     * @param int $product_id Main store product ID
     * @param string $store_url Remote store URL
     * @param int|null $expected_stock Quantity sent by sync, or null to recheck against current stock.
     * @param int $pending_id Existing discrepancy to recheck without inserting another row.
     * @param WC_Multi_Store_Product_Transformer|null $transformer Shared transformer for a recheck batch.
     * @return array Verification result
     */
    public static function verify_product_stock(int $product_id, string $store_url, ?int $expected_stock, int $pending_id = 0, ?WC_Multi_Store_Product_Transformer $transformer = null): array {
        $started_at = current_time('mysql');

        $product = wc_get_product($product_id);
        if (!$product) {
            return [
                'success' => false,
                'error' => 'Product not found',
            ];
        }

        $sku = $product->get_sku();
        if (empty($sku)) {
            return [
                'success' => false,
                'error' => 'Product has no SKU',
            ];
        }

        // Get store configuration — stores are keyed by URL in the option
        $stores = WC_Multi_Store_Settings::get_active_stores();
        $store_config = null;
        $matched_url = null;

        foreach ($stores as $url => $config) {
            if (untrailingslashit($url) === untrailingslashit($store_url)) {
                $store_config = $config;
                $matched_url = $url;
                break;
            }
        }

        if (!$store_config) {
            return [
                'success' => false,
                'error' => 'Store not found in configuration',
            ];
        }

        // Skip products excluded from this store via category/tag rules
        if (
            class_exists('WC_Multi_Store_Product_Exclusion_Filter') &&
            WC_Multi_Store_Product_Exclusion_Filter::should_exclude($product, $store_config)
        ) {
            return [
                'success' => true,
                'product_id' => $product_id,
                'sku' => $sku,
                'store_url' => $store_url,
                'skipped' => true,
                'reason' => 'excluded',
            ];
        }

        $transformer ??= new WC_Multi_Store_Product_Transformer();
        if ($expected_stock === null) {
            $expected_stock = self::current_stock_for_store($product, $store_config, $transformer);
            if ($expected_stock === null) {
                return ['success' => true, 'skipped' => true, 'reason' => 'stock_not_managed'];
            }
        }

        // Create API client
        $api = WC_Multi_Store_API_Client::for_store($matched_url, $store_config);

        // Find remote product
        try {
            $match_by = get_option('wc_multi_store_sync_settings')['match_products_by'] ?? 'sku';
            $remote_product = (new WC_Multi_Store_Remote_Product_Manager())->find_remote_product(
                $api, $product, $match_by, $matched_url, fresh: true
            );
            if (is_wp_error($remote_product)) {
                return [
                    'success' => false,
                    'error' => 'API Error: ' . $remote_product->get_error_message(),
                ];
            }

            if ($remote_product === null) {
                return [
                    'success' => false,
                    'error' => 'Product not found on remote store',
                ];
            }

            $remote_product = (object) $remote_product;
            $actual_stock = isset($remote_product->stock_quantity) ? intval($remote_product->stock_quantity) : null;

            // Check for discrepancy
            $has_discrepancy = ($actual_stock !== $expected_stock) || ($pending_id > 0 && empty($remote_product->manage_stock));

            $result = [
                'success' => true,
                'product_id' => $product_id,
                'sku' => $sku,
                'store_url' => $store_url,
                'expected_stock' => $expected_stock,
                'actual_stock' => $actual_stock,
                'has_discrepancy' => $has_discrepancy,
                'difference' => $has_discrepancy ? ($actual_stock - $expected_stock) : 0,
                'verified_at' => current_time('mysql'),
            ];

            if ($pending_id > 0) {
                if ($has_discrepancy) {
                    self::maybe_correct_pending_pair($product_id, $store_url);
                } else {
                    self::resolve_pending_pair($product_id, $store_url, $started_at, $pending_id);
                }
                return $result;
            }

            if ($has_discrepancy) {
                $discrepancy_id = self::log_discrepancy($result);
                if ($discrepancy_id) {
                    self::maybe_correct_pending_pair($product_id, $store_url);
                }

                WC_Multi_Store_Logger::write(sprintf(
                    'Stock discrepancy detected: Product #%d (SKU: %s) on %s - Expected: %d, Actual: %d, Difference: %+d',
                    $product_id,
                    $sku,
                    $store_url,
                    $expected_stock,
                    $actual_stock,
                    $actual_stock - $expected_stock
                ), 'warning');
            } elseif (!empty($remote_product->manage_stock)
                && self::current_stock_for_store($product, $store_config, $transformer) === $actual_stock) {
                self::resolve_pending_pair($product_id, $store_url, $started_at);
            }

            return $result;

        } catch (Exception $e) {
            return [
                'success' => false,
                'error' => 'API Error: ' . $e->getMessage(),
            ];
        }
    }

    /** Use the sync transform so a store's allocated stock can differ from the primary total. */
    private static function current_stock_for_store(WC_Product $product, array $store_config, WC_Multi_Store_Product_Transformer $transformer): ?int {
        if ($product->is_type('variation') || !$product->managing_stock() || $product->get_status() !== 'publish') {
            return null;
        }

        $stock = $product->get_stock_quantity();
        if ($stock === null) {
            return null;
        }

        $data = $transformer->apply_price_and_stock_rules(['stock_quantity' => $stock], $product, $store_config);
        return isset($data['stock_quantity']) ? (int) $data['stock_quantity'] : null;
    }

    /** Recheck a bounded batch of distinct product/store pairs, including previously failed ones. */
    public static function recheck_pending_discrepancies(): void {
        global $wpdb;
        $cursor_option = 'wc_mss_stock_recheck_cursor';
        $cursor = $previous_cursor = (int) get_option($cursor_option, 0);
        $limit = 25;
        $table = $wpdb->prefix . 'wc_multi_store_stock_discrepancies';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Current discrepancy state is required; the table uses the trusted prefix and fixed suffix.
        $pairs = $wpdb->get_results($wpdb->prepare(
            "SELECT MIN(id) AS pending_id, product_id, TRIM(TRAILING '/' FROM store_url) AS normalized_url
             FROM {$table} WHERE status IN ('pending', 'resolving')
             GROUP BY product_id, normalized_url
             HAVING MIN(id) > %d AND MAX(status = 'resolving') = 0
             ORDER BY pending_id ASC LIMIT %d",
            $cursor, $limit
        ), ARRAY_A);

        if (!is_array($pairs)) {
            return;
        }
        $transformer = new WC_Multi_Store_Product_Transformer();
        foreach ($pairs as $pair) {
            $cursor = (int) $pair['pending_id'];
            self::verify_product_stock((int) $pair['product_id'], $pair['normalized_url'], null, $cursor, $transformer);
        }
        $next_cursor = count($pairs) < $limit ? 0 : $cursor;
        if ($next_cursor !== $previous_cursor) {
            update_option($cursor_option, $next_cursor, false);
        }
    }

    /** Use the oldest open record as the correction identity shared by verification and retry. */
    private static function maybe_correct_pending_pair(int $product_id, string $store_url): void {
        if (!WC_Multi_Store_Settings::is_primary_authoritative()) {
            return;
        }

        global $wpdb;
        $table = $wpdb->prefix . 'wc_multi_store_stock_discrepancies';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use current discrepancy state to keep one automatic correction in flight per pair.
        $id = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT MIN(id) FROM {$table} WHERE product_id = %d
             AND TRIM(TRAILING '/' FROM store_url) = %s AND status IN ('pending', 'resolving')
             HAVING MAX(status = 'resolving') = 0",
            $product_id, untrailingslashit($store_url)
        ));
        self::maybe_auto_correct_from_primary($id, $product_id, $store_url);
    }

    /** Close pending records covered by this check and leave newer observations open. */
    private static function resolve_pending_pair(int $product_id, string $store_url, string $started_at, int $verified_id = 0): void {
        global $wpdb;
        $table = $wpdb->prefix . 'wc_multi_store_stock_discrepancies';
        $store_url = untrailingslashit($store_url);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Update current discrepancy state; the table uses the trusted prefix and fixed suffix.
        $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET status = 'resolved', resolved_at = %s
             WHERE product_id = %d AND TRIM(TRAILING '/' FROM store_url) = %s
             AND status = 'pending' AND (detected_at < %s OR id = %d)",
            current_time('mysql'), $product_id, $store_url, $started_at, $verified_id
        ));
    }

    /** Corrections tried per product and store before a human has to look (per 24 hours). */
    private const int AUTO_CORRECT_MAX_ATTEMPTS = 3;

    /**
     * In primary-wins mode, queue a correction for a freshly found stock discrepancy.
     *
     * A correction re-syncs stock and can schedule another verification, so a remote that keeps
     * disagreeing (for example one that rewrites stock itself) would loop forever. The attempt
     * counter stops that and leaves the discrepancy pending for manual review.
     *
     * @param int|false $discrepancy_id Row id from log_discrepancy()
     * @return bool True when a correction was queued
     */
    private static function maybe_auto_correct_from_primary(int|false $discrepancy_id, int $product_id, string $store_url): bool {
        if (!$discrepancy_id || !WC_Multi_Store_Settings::is_primary_authoritative()) {
            return false;
        }

        $counter_key = 'wc_mss_auto_stock_fix_' . md5($product_id . '|' . untrailingslashit($store_url));
        $attempts = (int) get_transient($counter_key);
        if ($attempts >= self::AUTO_CORRECT_MAX_ATTEMPTS) {
            WC_Multi_Store_Logger::write(sprintf(
                'Auto-correction skipped for product #%d on %s: %d attempts in 24h did not fix the stock. Left pending for review.',
                $product_id,
                $store_url,
                $attempts
            ), 'warning');
            return false;
        }
        set_transient($counter_key, $attempts + 1, DAY_IN_SECONDS);

        $result = self::auto_correct($discrepancy_id);
        return $result === true;
    }

    /**
     * Log stock discrepancy to database
     *
     * @param array $discrepancy Discrepancy data
     * @return int|false Insert ID or false on failure
     */
    private static function log_discrepancy(array $discrepancy): int|false {
        global $wpdb;

        $table_name = $wpdb->prefix . 'wc_multi_store_stock_discrepancies';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Stock discrepancies use a custom table; correction decisions and reports require current verification state.
        return $wpdb->insert(
            $table_name,
            [
                'product_id' => $discrepancy['product_id'],
                'sku' => $discrepancy['sku'],
                'store_url' => $discrepancy['store_url'],
                'expected_stock' => $discrepancy['expected_stock'],
                'actual_stock' => $discrepancy['actual_stock'],
                'difference' => $discrepancy['difference'],
                'detected_at' => $discrepancy['verified_at'],
                'status' => 'pending',
            ],
            ['%d', '%s', '%s', '%d', '%d', '%d', '%s', '%s']
        );
    }

    /**
     * Get all pending discrepancies
     *
     * @param array $args Query arguments
     * @return array Discrepancies
     */
    public static function get_discrepancies(array $args = []): array {
        global $wpdb;

        $table_name = $wpdb->prefix . 'wc_multi_store_stock_discrepancies';

        $defaults = [
            'status' => 'pending',
            'limit' => 50,
            'offset' => 0,
            'orderby' => 'detected_at',
            'order' => 'DESC',
        ];

        $args = wp_parse_args($args, $defaults);

        $where = ['1=1'];
        $where_values = [];

        if (!empty($args['status'])) {
            $where[] = 'status = %s';
            $where_values[] = $args['status'];
        }

        if (!empty($args['store_url'])) {
            $where[] = 'store_url = %s';
            $where_values[] = $args['store_url'];
        }

        if (!empty($args['product_id'])) {
            $where[] = 'product_id = %d';
            $where_values[] = $args['product_id'];
        }

        $where_clause = implode(' AND ', $where);

        $allowed_columns = ['id', 'product_id', 'sku', 'store_url', 'expected_stock', 'actual_stock', 'difference', 'detected_at', 'status'];
        $sort_column = in_array($args['orderby'], $allowed_columns, true) ? $args['orderby'] : 'detected_at';
        $sort_direction = strtoupper($args['order']) === 'ASC' ? 'ASC' : 'DESC';
        $orderby = sanitize_sql_orderby($sort_column . ' ' . $sort_direction);
        $limit = absint($args['limit']);
        $offset = absint($args['offset']);
        $where_values[] = $limit;
        $where_values[] = $offset;

        // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Filter placeholders vary with the selected filters; their values precede the two pagination values in $where_values.
        $query = $wpdb->prepare(
            "SELECT * FROM {$table_name} WHERE {$where_clause} ORDER BY {$orderby} LIMIT %d OFFSET %d",
            $where_values
        );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Stock discrepancies use a custom table; correction decisions and reports require current verification state. Filter and pagination values are prepared together; sort column/direction are allowlisted and the table name is fixed.
        return $wpdb->get_results($query, ARRAY_A);
    }

    /**
     * Get count of pending discrepancies
     *
     * @param string $status Status filter (default: 'pending')
     * @return int Count
     */
    public static function get_discrepancy_count(string $status = 'pending', string $store_url = ''): int {
        global $wpdb;

        $table_name = $wpdb->prefix . 'wc_multi_store_stock_discrepancies';

        if ($store_url !== '') {
            if ($status === 'all') {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Stock discrepancies use a custom table; correction decisions and reports require current verification state. Table name is the trusted WordPress prefix plus a fixed plugin suffix; the store URL is passed separately to prepare().
                return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table_name} WHERE store_url = %s", $store_url));
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Stock discrepancies use a custom table; correction decisions and reports require current verification state. Table name is the trusted WordPress prefix plus a fixed plugin suffix; runtime values are passed separately to prepare().
            return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table_name} WHERE status = %s AND store_url = %s", $status, $store_url));
        }

        if ($status === 'all') {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Stock discrepancies use a custom table; correction decisions and reports require current verification state. Table name is the trusted WordPress prefix plus a fixed plugin suffix; runtime values are passed separately to prepare().
            return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table_name}");
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Stock discrepancies use a custom table; correction decisions and reports require current verification state. Table name is the trusted WordPress prefix plus a fixed plugin suffix; runtime values are passed separately to prepare().
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$table_name} WHERE status = %s",
            $status
        ));
    }

    /**
     * Mark discrepancy as resolved
     *
     * @param int $discrepancy_id Discrepancy ID
     * @return bool Success
     */
    public static function mark_resolved(int $discrepancy_id): bool {
        global $wpdb;

        $table_name = $wpdb->prefix . 'wc_multi_store_stock_discrepancies';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Stock discrepancies use a custom table; correction decisions and reports require current verification state.
        return $wpdb->update(
            $table_name,
            [
                'status' => 'resolved',
                'resolved_at' => current_time('mysql'),
            ],
            ['id' => $discrepancy_id],
            ['%s', '%s'],
            ['%d']
        ) !== false;
    }

    /**
     * Mark discrepancy as ignored
     *
     * @param int $discrepancy_id Discrepancy ID
     * @return bool Success
     */
    public static function mark_ignored(int $discrepancy_id): bool {
        global $wpdb;

        $table_name = $wpdb->prefix . 'wc_multi_store_stock_discrepancies';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Stock discrepancies use a custom table; correction decisions and reports require current verification state.
        return $wpdb->update(
            $table_name,
            ['status' => 'ignored'],
            ['id' => $discrepancy_id],
            ['%s'],
            ['%d']
        ) !== false;
    }

    /**
     * Delete old resolved/ignored discrepancies
     *
     * @param int $days Delete records older than X days (default: 30)
     * @return int|false Number of rows deleted or false on failure
     */
    public static function cleanup_old_discrepancies(int $days = 30): int|false {
        global $wpdb;

        $table_name = $wpdb->prefix . 'wc_multi_store_stock_discrepancies';

        $date_threshold = date('Y-m-d H:i:s', strtotime("-{$days} days"));

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Stock discrepancies use a custom table; correction decisions and reports require current verification state. Table name is the trusted WordPress prefix plus a fixed plugin suffix; runtime values are passed separately to prepare().
        return $wpdb->query($wpdb->prepare(
            "DELETE FROM {$table_name} WHERE status IN ('resolved', 'ignored') AND detected_at < %s",
            $date_threshold
        ));
    }

    /**
     * Auto-correct a stock discrepancy by syncing from main store
     *
     * @param int $discrepancy_id Discrepancy ID
     * @return bool|WP_Error Success or error
     */
    public static function auto_correct(int $discrepancy_id): bool|WP_Error {
        global $wpdb;

        $table_name = $wpdb->prefix . 'wc_multi_store_stock_discrepancies';

        // Get discrepancy record
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Stock discrepancies use a custom table; correction decisions and reports require current verification state. Table name is the trusted WordPress prefix plus a fixed plugin suffix; runtime values are passed separately to prepare().
        $discrepancy = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$table_name} WHERE id = %d",
            $discrepancy_id
        ), ARRAY_A);

        if (!$discrepancy) {
            return new WP_Error('not_found', 'Discrepancy not found');
        }

        $product = wc_get_product($discrepancy['product_id']);
        if (!$product) {
            return new WP_Error('product_not_found', 'Product not found');
        }

        if (!in_array($discrepancy['status'] ?? 'pending', ['pending', 'resolving'], true)) {
            return new WP_Error('closed', 'Discrepancy is already resolved or ignored');
        }
        $store_url = null;
        foreach (WC_Multi_Store_Settings::get_active_stores() as $url => $config) {
            if (untrailingslashit($url) === untrailingslashit($discrepancy['store_url'])) {
                $store_url = $url;
                break;
            }
        }
        if ($store_url === null) {
            return new WP_Error('store_not_found', 'Active store not found in configuration');
        }

        $queued = WC_Multi_Store_Queue_Table::add(
            (int) $discrepancy['product_id'], $store_url, 'stock_correction',
            WC_Multi_Store_Queue_Manager::PRIORITY_CRITICAL,
            'stock_discrepancy_' . $discrepancy_id, null, $product->get_sku(),
            ['discrepancy_id' => $discrepancy_id]
        );
        if ($queued === false) {
            return new WP_Error('queue_failed', 'Stock correction could not be queued');
        }

        // Do not reopen a discrepancy if the worker has already completed it.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Stock discrepancies use a custom table; correction decisions and reports require current verification state.
        $updated = $wpdb->update($table_name, ['status' => 'resolving'],
            ['id' => $discrepancy_id, 'status' => 'pending'], ['%s'], ['%d', '%s']);
        if ($updated === false) {
            return new WP_Error('status_failed', 'Correction was queued, but its status could not be saved');
        }
        return true;
    }

    /** Sync only the affected store, then verify the stock actually received. */
    public static function process_correction(int $id, int $product_id, string $store_url, array $store_config, WC_Multi_Store_Sync_Engine $engine): array {
        global $wpdb;
        $table = $wpdb->prefix . 'wc_multi_store_stock_discrepancies';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Stock discrepancies use a custom table; correction decisions and reports require current verification state. Table name is the trusted WordPress prefix plus a fixed plugin suffix; runtime values are passed separately to prepare().
        $discrepancy = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $id), ARRAY_A);
        if (!$discrepancy || (int) $discrepancy['product_id'] !== $product_id
            || untrailingslashit($discrepancy['store_url']) !== untrailingslashit($store_url)) {
            return ['success' => false, 'message' => 'Stock discrepancy does not match the queue target'];
        }
        if (in_array($discrepancy['status'], ['resolved', 'ignored'], true)) {
            return ['success' => true, 'message' => 'Stock discrepancy already closed'];
        }
        $product = wc_get_product($product_id);
        if (!$product || $product->is_type('variation') || !$product->managing_stock() || $product->get_status() !== 'publish') {
            return ['success' => false, 'message' => 'Correction requires a published parent product with managed stock'];
        }
        if (($store_config['status'] ?? '') !== 'active' || WC_Multi_Store_Product_Exclusion_Filter::should_exclude($product, $store_config)) {
            return ['success' => false, 'message' => 'Stock correction store is inactive or product is excluded'];
        }

        $started_at = current_time('mysql');
        $result = $engine->sync_product_to_store($product, $store_url, $store_config, 'quantity', 'discrepancy_correction');
        if (empty($result['success']) || !empty($result['skipped'])) {
            return ['success' => false, 'message' => $result['message'] ?? 'Stock correction did not run'];
        }
        if (!isset($result['expected_stock'], $result['remote_id'])) {
            return ['success' => false, 'message' => 'Sync did not send a stock quantity'];
        }
        $remote = WC_Multi_Store_API_Client::for_store($store_url, $store_config)->get_product((int) $result['remote_id']);
        if (is_wp_error($remote)) {
            return ['success' => false, 'message' => 'Stock verification failed: ' . $remote->get_error_message()];
        }
        if ((int) ($remote['id'] ?? 0) !== (int) $result['remote_id'] || empty($remote['manage_stock'])
            || !isset($remote['stock_quantity']) || (int) $remote['stock_quantity'] !== $result['expected_stock']) {
            return ['success' => false, 'message' => 'Remote stock still differs after correction'];
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Stock discrepancies use a custom table; correction decisions and reports require current verification state.
        $updated = $wpdb->update($table,
            ['status' => 'resolved', 'resolved_at' => current_time('mysql')],
            ['id' => $id, 'status' => $discrepancy['status']], ['%s', '%s'], ['%d', '%s']);
        if ($updated === 1) {
            self::resolve_pending_pair($product_id, $store_url, $started_at);
        }
        return $updated !== 1
            ? ['success' => false, 'message' => 'Verified stock, but could not save discrepancy status']
            : ['success' => true, 'message' => 'Stock correction verified'];
    }

    /** Keep failed corrections available for retry, including missing store configurations. */
    public static function reset_correction(int $id): void {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Stock discrepancies use a custom table; correction decisions and reports require current verification state.
        $wpdb->update($wpdb->prefix . 'wc_multi_store_stock_discrepancies', ['status' => 'pending'],
            ['id' => $id, 'status' => 'resolving'], ['%s'], ['%d', '%s']);
    }

    /**
     * Create database table for stock discrepancies
     *
     * @return bool
     */
    public static function create_table(): bool {
        global $wpdb;

        $table_name = $wpdb->prefix . 'wc_multi_store_stock_discrepancies';
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE $table_name (
            id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            product_id bigint(20) UNSIGNED NOT NULL,
            sku varchar(100) NOT NULL,
            store_url varchar(255) NOT NULL,
            expected_stock int(11) NOT NULL,
            actual_stock int(11) NOT NULL,
            difference int(11) NOT NULL,
            detected_at datetime NOT NULL,
            resolved_at datetime DEFAULT NULL,
            status varchar(20) NOT NULL DEFAULT 'pending',
            PRIMARY KEY  (id),
            KEY product_id (product_id),
            KEY store_url (store_url),
            KEY status (status),
            KEY detected_at (detected_at)
        ) $charset_collate;";

        if (!WC_Multi_Store_Database_Schema::apply($sql)) {
            return false;
        }

        WC_Multi_Store_Logger::write('Stock discrepancies table created/updated');

        return true;
    }

    /**
     * Schedule verification for a product after sync
     *
     * @param int $product_id Product ID
     * @param string $store_url Store URL
     * @param int $expected_stock Expected stock level
     * @return void
     */
    public static function schedule_verification(int $product_id, string $store_url, int $expected_stock): void {
        // Schedule verification for 30 seconds in the future to allow sync to complete
        if (!WC_Multi_Store_Action_Scheduler_Manager::is_available()) {
            return;
        }

        as_schedule_single_action(
            time() + 30,
            'wc_multi_store_verify_stock',
            [$product_id, $store_url, $expected_stock],
            WC_Multi_Store_Action_Scheduler_Manager::ACTION_GROUP
        );

        WC_Multi_Store_Logger::write(sprintf(
            'Stock verification scheduled: Product #%d on %s (expected: %d)',
            $product_id,
            $store_url,
            $expected_stock
        ));
    }
}
