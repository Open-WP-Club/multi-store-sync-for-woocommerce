<?php
/**
 * Queue Manager Class
 * Handles queuing and batch processing of product syncs
 *
 * @package WC_Multi_Store_Sync
 */

if (!defined('ABSPATH')) {
    exit;
}

class WC_Multi_Store_Queue_Manager {

    /**
     * Queue priority constants
     */
    const int PRIORITY_CRITICAL = 1;  // Stock changes - highest priority
    const int PRIORITY_HIGH = 2;       // Price changes, deletions, status changes
    const int PRIORITY_NORMAL = 3;     // Product updates, variations
    const int PRIORITY_LOW = 10;       // Scheduled syncs, bulk operations

    /**
     * MySQL advisory lock name for queue processing
     */
    const string LOCK_NAME = 'wc_mss_queue_processor';

    /**
     * Constructor
     */
    public function __construct() {}

    /**
     * Queue a product operation to stores with common logic
     *
     * This helper method consolidates the duplicated code pattern across
     * add_product_deletion, add_product_restoration, add_product_status_change,
     * and add_variation_deletion methods.
     *
     * @param array $args {
     *     Arguments for queuing the operation.
     *
     *     @type int      $product_id       Product/Variation ID
     *     @type string   $product_sku      Product SKU
     *     @type array    $category_ids     Product category IDs for exclusion check
     *     @type array    $tag_ids          Product tag IDs for exclusion check
     *     @type string   $sync_type        Queue sync type (delete_product, restore_product, etc.)
     *     @type string   $trigger          What triggered the queue
     *     @type int      $priority         Queue priority
     *     @type array    $transient_data   Additional data to store in transient
     *     @type string   $log_action       Action name for logging (e.g., 'deletion', 'restoration')
     *     @type array    $specific_stores  Optional specific stores to use (null = all active)
     *     @type bool     $skip_exclusion   Whether to skip exclusion check (for specific stores)
     * }
     * @return int Number of queue items added
     */
    private function queue_product_operation(array $args): int {
        $defaults = [
            'product_id' => 0,
            'product_sku' => '',
            'category_ids' => [],
            'tag_ids' => [],
            'sync_type' => '',
            'trigger' => 'unknown',
            'priority' => self::PRIORITY_HIGH,
            'transient_data' => [],
            'log_action' => 'operation',
            'specific_stores' => null,
            'skip_exclusion' => false,
        ];

        $args = wp_parse_args($args, $defaults);

        // Use specific stores if provided, otherwise get all active stores
        $stores = !empty($args['specific_stores'])
            ? $args['specific_stores']
            : WC_Multi_Store_Settings::get_active_stores();

        if (empty($stores)) {
            return 0;
        }

        $added = 0;
        foreach ($stores as $store_url => $store_config) {
            // Check exclusion unless skipped (e.g., when specific stores already filtered)
            if (!$args['skip_exclusion'] &&
                WC_Multi_Store_Product_Exclusion_Filter::should_exclude_by_ids(
                    $args['category_ids'],
                    $args['tag_ids'],
                    $store_config
                )
            ) {
                WC_Multi_Store_Logger::write(sprintf(
                    'Product %s skipped for store %s: Product ID %d excluded by category/tag filter',
                    $args['log_action'],
                    $store_url,
                    $args['product_id']
                ));
                continue;
            }

            // Prepare extra data for special operations (deletion, status change, etc.)
            $extra_data = $args['transient_data'];

            // Add to queue with SKU and extra_data stored directly in the table
            $result = WC_Multi_Store_Queue_Table::add(
                $args['product_id'],
                $store_url,
                $args['sync_type'],
                $args['priority'],
                $args['trigger'],
                null, // scheduled_at
                $args['product_sku'], // SKU stored directly
                $extra_data // extra data stored directly
            );

            if ($result) {
                $added++;
            } elseif ($args['sync_type'] === 'delete_product' && !empty($extra_data['audit_id'])) {
                WC_Multi_Store_Deletion_Audit::record_store_outcome(
                    (int) $extra_data['audit_id'], $store_url, 'failed', 'Failed to queue deletion'
                );
            }
        }

        if ($added > 0) {
            WC_Multi_Store_Logger::write(sprintf(
                'Product %s queued: SKU %s to %d store(s) (Trigger: %s, Priority: %d)',
                $args['log_action'],
                $args['product_sku'] ?: 'no-sku',
                $added,
                $args['trigger'],
                $args['priority']
            ));
        }

        return $added;
    }

    /**
     * Get product data for queuing operations
     * Uses direct SQL queries to avoid loading full product object
     *
     * @param int $product_id Product ID
     * @return array|null Product data array or null if not found
     */
    private function get_product_queue_data(int $product_id, bool $include_trashed = false): ?array {
        global $wpdb;

        // A product moved to the trash is already in the trash when
        // transition_post_status fires, so its deletion must still find it.
        $include_trashed = (int) $include_trashed;

        // Check if product exists and get SKU in one query
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current product projections when enqueueing; batched SQL avoids loading full product and term objects.
        $sku = $wpdb->get_var($wpdb->prepare(
            "SELECT pm.meta_value FROM {$wpdb->postmeta} pm
            INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
            WHERE pm.post_id = %d AND pm.meta_key = '_sku'
            AND p.post_type IN ('product', 'product_variation')
            AND (p.post_status != 'trash' OR %d = 1)",
            $product_id,
            $include_trashed
        ));

        // If no SKU found, check if product exists at all
        if ($sku === null) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current product projections when enqueueing; batched SQL avoids loading full product and term objects.
            $exists = $wpdb->get_var($wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} p
                WHERE p.ID = %d AND p.post_type IN ('product', 'product_variation')
                AND (p.post_status != 'trash' OR %d = 1)",
                $product_id,
                $include_trashed
            ));
            if (!$exists) {
                return null;
            }
            $sku = ''; // Product exists but has no SKU
        }

        // Get categories and tags using shared helper
        $terms_data = $this->get_product_terms($product_id);

        return [
            'sku' => $sku,
            'categories' => $terms_data['categories'],
            'tags' => $terms_data['tags'],
        ];
    }

    /**
     * Get product terms (categories and tags) by product ID
     * Optimized single SQL query for both taxonomies
     *
     * @param int $product_id Product ID
     * @return array Array with 'categories' and 'tags' keys
     */
    public function get_product_terms(int $product_id): array {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current product projections when enqueueing; batched SQL avoids loading full product and term objects.
        $terms = $wpdb->get_results($wpdb->prepare(
            "SELECT tt.term_id, tt.taxonomy FROM {$wpdb->term_relationships} tr
            INNER JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
            WHERE tr.object_id = %d AND tt.taxonomy IN ('product_cat', 'product_tag')",
            $product_id
        ));

        $categories = [];
        $tags = [];
        foreach ($terms as $term) {
            if ($term->taxonomy === 'product_cat') {
                $categories[] = (int) $term->term_id;
            } else {
                $tags[] = (int) $term->term_id;
            }
        }

        return [
            'categories' => $categories,
            'tags' => $tags,
        ];
    }

    /**
     * Add a product to the sync queue for all active stores
     *
     * @param int $product_id Product ID
     * @param string $trigger What triggered the queue (e.g., 'product_save', 'order', 'manual')
     * @param int $priority Priority (lower number = higher priority)
     * @param string|null $sync_type_override Sync type to use instead of the store default
     * @param string|null $only_store Queue for this active store only instead of all of them
     * @return int Number of queue items added
     */
    public function add_product(int $product_id, string $trigger = 'unknown', int $priority = self::PRIORITY_LOW, ?string $sync_type_override = null, ?string $only_store = null): int {
        $stores = WC_Multi_Store_Settings::get_active_stores();
        if ($only_store !== null) {
            $stores = array_intersect_key($stores, [$only_store => true]);
        }

        if (empty($stores)) {
            return 0;
        }

        return $this->queue_single_product($product_id, $trigger, $priority, $sync_type_override, $stores)['added'];
    }

    /**
     * Queue the latest stock for eligible stores. A null target list means
     * the initial pass.
     *
     * @param list<string>|null $stores_pending
     * @return array{added: int, failed: list<string>}
     */
    public function queue_webhook_stock_propagation(int $product_id, ?array $stores_pending = null): array {
        $stores = WC_Multi_Store_Settings::get_active_stores();
        $waiting = [];
        if ($stores_pending !== null) {
            $target_keys = array_fill_keys($stores_pending, true);
            $stores = array_intersect_key($stores, $target_keys);
            // Keep temporarily inactive targets outstanding. Removed stores
            // are no longer part of the sync configuration.
            $configured = WC_Multi_Store_Settings::get_stores();
            $waiting = array_keys(array_diff_key(array_intersect_key($configured, $target_keys), $stores));
        }

        if ($stores === []) {
            return ['added' => 0, 'failed' => $waiting];
        }

        $result = $this->queue_single_product($product_id, 'webhook_stock_change', self::PRIORITY_CRITICAL, null, $stores);
        $result['failed'] = array_merge($waiting, $result['failed']);
        return $result;
    }

    /**
     * Resolve a single product's sync type and exclusion terms before enqueue.
     *
     * @return array{added: int, failed: list<string>}
     */
    private function queue_single_product(int $product_id, string $trigger, int $priority, ?string $sync_type_override, array $stores): array {
        // Variations don't have direct category assignments in wp_term_relationships;
        // use the parent product's terms so the exclusion check works correctly.
        // get_post_type()/wp_get_post_parent_id() hit WP's post cache (already warm
        // in virtually every caller here, since the product was just loaded/saved),
        // avoiding the raw wp_posts query this used to run on every single product.
        $terms_id = $product_id;
        if (get_post_type($product_id) === 'product_variation') {
            $parent_id = wp_get_post_parent_id($product_id);
            if ($parent_id > 0) {
                $terms_id = $parent_id;
            }
        }

        // Get product categories and tags for exclusion check
        $terms_data = $this->get_product_terms($terms_id);
        $product_categories = $terms_data['categories'];
        $product_tags = $terms_data['tags'];

        // Use override sync type if provided, otherwise use default from settings
        if ($sync_type_override !== null) {
            $sync_type = $sync_type_override;
        } else {
            // Settings are cached, this is fast
            $settings = WC_Multi_Store_Settings::get_settings();
            $sync_type = $settings['sync_type_default'] ?? 'full_product';
        }

        return $this->queue_product_to_stores($product_id, $product_categories, $product_tags, $sync_type, $priority, $trigger, $stores);
    }

    /**
     * Shared tail end of add_product()/add_products(): given a product's
     * already-resolved categories/tags (variations pre-resolved to their
     * parent's terms by the caller), run the per-store exclusion check and
     * enqueue. Extracted so add_products() can supply categories/tags from a
     * single bulk lookup instead of add_product() re-querying them per item.
     *
     * @param int    $product_id
     * @param array  $product_categories
     * @param array  $product_tags
     * @param string $sync_type
     * @param int    $priority
     * @param string $trigger
     * @param array  $stores Active stores (already fetched by the caller)
     * @return array{added: int, failed: list<string>}
     */
    private function queue_product_to_stores(int $product_id, array $product_categories, array $product_tags, string $sync_type, int $priority, string $trigger, array $stores): array {
        $added = 0;
        $failed = [];
        foreach ($stores as $store_url => $store_config) {
            // Check if product should be excluded for this store
            if (WC_Multi_Store_Product_Exclusion_Filter::should_exclude_by_ids($product_categories, $product_tags, $store_config)) {
                continue;
            }

            $result = WC_Multi_Store_Queue_Table::add(
                $product_id,
                $store_url,
                $sync_type,
                $priority,
                $trigger
            );

            if ($result) {
                $added++;
            } else {
                $failed[] = $store_url;
            }
        }

        // Log without loading full product - just log the ID
        // SKU will be available when queue is processed
        if ($added > 0) {
            WC_Multi_Store_Logger::write(sprintf(
                'Product ID %d queued to %d store(s) (Trigger: %s, Priority: %d)',
                $product_id,
                $added,
                $trigger,
                $priority
            ));
        }

        return ['added' => $added, 'failed' => $failed];
    }

    /**
     * Resolve which of the given IDs are product_variation posts and their
     * parent product ID, in a single query instead of one get_var() call per ID.
     *
     * @param int[] $product_ids
     * @return array<int, int> variation_id => parent_id (only variations present)
     */
    private function get_variation_parents_bulk(array $product_ids): array {
        global $wpdb;

        if (empty($product_ids)) {
            return [];
        }

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The list contains only generated %d tokens; IDs are passed separately to prepare() and $wpdb->posts is a core table.
        $placeholders = implode(',', array_fill(0, count($product_ids), '%d'));
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- %d list is generated from trusted integer product IDs; $wpdb->posts is a core table name. Read current product projections when enqueueing; batched SQL avoids loading full product and term objects.
        $rows = $wpdb->get_results($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- generated %d list from trusted integer product IDs; $wpdb->posts is a core table.
            "SELECT ID, post_parent FROM {$wpdb->posts}
             WHERE ID IN ({$placeholders}) AND post_type = 'product_variation'",
            ...$product_ids
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

        $map = [];
        foreach ((array) $rows as $row) {
            $map[(int) $row->ID] = (int) $row->post_parent;
        }
        return $map;
    }

    /**
     * Bulk version of get_product_terms(): resolves categories/tags for every
     * given ID in a single query instead of one per ID.
     *
     * @param int[] $product_ids
     * @return array<int, array{categories: int[], tags: int[]}>
     */
    private function get_product_terms_bulk(array $product_ids): array {
        global $wpdb;

        $map = [];
        foreach ($product_ids as $id) {
            $map[$id] = ['categories' => [], 'tags' => []];
        }

        if (empty($product_ids)) {
            return $map;
        }

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The list contains only generated %d tokens; IDs are passed separately to prepare() and $wpdb core table names are fixed.
        $placeholders = implode(',', array_fill(0, count($product_ids), '%d'));
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- %d list is generated from trusted integer product IDs; $wpdb core table names are not user input. Read current product projections when enqueueing; batched SQL avoids loading full product and term objects.
        $rows = $wpdb->get_results($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- generated %d list from trusted integer product IDs; $wpdb core table names are not user input.
            "SELECT tr.object_id, tt.term_id, tt.taxonomy FROM {$wpdb->term_relationships} tr
            INNER JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
            WHERE tr.object_id IN ({$placeholders}) AND tt.taxonomy IN ('product_cat', 'product_tag')",
            ...$product_ids
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

        foreach ((array) $rows as $row) {
            $object_id = (int) $row->object_id;
            if (!isset($map[$object_id])) {
                $map[$object_id] = ['categories' => [], 'tags' => []];
            }
            if ($row->taxonomy === 'product_cat') {
                $map[$object_id]['categories'][] = (int) $row->term_id;
            } else {
                $map[$object_id]['tags'][] = (int) $row->term_id;
            }
        }

        return $map;
    }

    /**
     * Add multiple products to the sync queue
     *
     * @param array $product_ids Array of product IDs
     * @param string $trigger What triggered the queue
     * @param int $priority Priority level
     * @param string|null $sync_type_override Sync type to use instead of the store default
     * @return int Number of queue items added
     */
    public function add_products(array $product_ids, string $trigger = 'unknown', int $priority = self::PRIORITY_LOW, ?string $sync_type_override = null): int {
        if (empty($product_ids)) {
            return 0;
        }

        $stores = WC_Multi_Store_Settings::get_active_stores();
        if (empty($stores)) {
            return 0;
        }

        $product_ids = array_values(array_unique(array_map('intval', $product_ids)));

        if ($sync_type_override !== null) {
            $sync_type = $sync_type_override;
        } else {
            $settings = WC_Multi_Store_Settings::get_settings();
            $sync_type = $settings['sync_type_default'] ?? 'full_product';
        }

        // Bulk-resolve variation parents and categories/tags in 2-3 fixed
        // queries instead of add_product()'s ~2-3 queries PER product
        // (get_product_terms() + a variation-parent get_var() call, each
        // called once per ID when this simply looped add_product() before).
        $parent_map = $this->get_variation_parents_bulk($product_ids);

        $lookup_ids = $product_ids;
        foreach ($parent_map as $variation_id => $parent_id) {
            if ($parent_id > 0) {
                $lookup_ids[] = $parent_id;
            }
        }
        $terms_map = $this->get_product_terms_bulk(array_values(array_unique($lookup_ids)));

        $added_count = 0;

        foreach ($product_ids as $product_id) {
            $parent_id = $parent_map[$product_id] ?? 0;
            $effective_id = $parent_id > 0 ? $parent_id : $product_id;
            $terms_data = $terms_map[$effective_id] ?? ['categories' => [], 'tags' => []];

            $added_count += $this->queue_product_to_stores(
                $product_id,
                $terms_data['categories'],
                $terms_data['tags'],
                $sync_type,
                $priority,
                $trigger,
                $stores
            )['added'];
        }

        if ($added_count > 0) {
            WC_Multi_Store_Logger::write(sprintf(
                '%d queue item(s) added for %d product(s) (Trigger: %s, Priority: %d, Type: %s)',
                $added_count,
                count($product_ids),
                $trigger,
                $priority,
                $sync_type_override ?: 'default'
            ));
        }

        return $added_count;
    }

    /**
     * Add a product deletion to the sync queue for all active stores
     *
     * @param int $product_id Product ID
     * @param string $trigger What triggered the queue (e.g., 'product_delete')
     * @param int $priority Priority (lower number = higher priority)
     * @param array|null $specific_stores Optional array of specific stores to delete from (if null, uses all active stores)
     * @param int|null $audit_id Optional deletion audit ID for tracking
     * @return int Number of queue items added
     */
    public function add_product_deletion(int $product_id, string $trigger = 'product_delete', int $priority = self::PRIORITY_HIGH, ?array $specific_stores = null, ?int $audit_id = null, ?array $pre_cached_data = null): int {
        $product_data = $pre_cached_data ?? $this->get_product_queue_data($product_id, true);

        if (!$product_data) {
            WC_Multi_Store_Logger::write(sprintf('Cannot queue deletion: Product ID %d not found', $product_id));
            if ($audit_id !== null) {
                foreach (array_keys($specific_stores ?? WC_Multi_Store_Settings::get_active_stores()) as $store_url) {
                    WC_Multi_Store_Deletion_Audit::record_store_outcome($audit_id, $store_url, 'failed', 'Product data unavailable for deletion');
                }
            }
            return 0;
        }

        return $this->queue_product_operation([
            'product_id' => $product_id,
            'product_sku' => $product_data['sku'],
            'category_ids' => $product_data['categories'],
            'tag_ids' => $product_data['tags'],
            'sync_type' => 'delete_product',
            'trigger' => $trigger,
            'priority' => $priority,
            'transient_data' => [
                'categories' => $product_data['categories'],
                'tags' => $product_data['tags'],
                'audit_id' => $audit_id,
            ],
            'log_action' => 'deletion',
            'specific_stores' => $specific_stores,
            'skip_exclusion' => !empty($specific_stores),
        ]);
    }

    /**
     * Add a remote orphan product deletion to the queue
     *
     * Orphan products are products that exist on a remote store but shouldn't
     * (e.g., excluded by category/tag filter). Unlike regular deletions,
     * orphans may not have a corresponding local product.
     *
     * @param array $orphan_data {
     *     Orphan product data from verification report.
     *
     *     @type int    $product_id        Local product ID (may still exist)
     *     @type string $sku               Product SKU
     *     @type string $store_url         Store URL where orphan exists
     *     @type int    $remote_product_id Remote product ID to delete
     *     @type array  $exclusion_reasons Why product was excluded
     * }
     * @param string $trigger What triggered the queue
     * @param int $priority Priority (lower number = higher priority)
     * @return bool Whether the item was queued successfully
     */
    public function add_remote_orphan_deletion(array $orphan_data, string $trigger = 'orphan_cleanup', int $priority = self::PRIORITY_HIGH): bool {
        $store_url = $orphan_data['store_url'] ?? '';
        $remote_product_id = $orphan_data['remote_product_id'] ?? null;
        $product_id = $orphan_data['product_id'] ?? 0;
        $sku = $orphan_data['sku'] ?? '';

        // Need either store_url + remote_product_id, or store_url + sku
        if (empty($store_url)) {
            WC_Multi_Store_Logger::write('Cannot queue orphan deletion: Missing store_url', 'warning');
            return false;
        }

        if (empty($remote_product_id) && empty($sku)) {
            WC_Multi_Store_Logger::write('Cannot queue orphan deletion: Need either remote_product_id or sku', 'warning');
            return false;
        }

        // Prepare extra data for orphan deletion
        $extra_data = [
            'remote_product_id' => $remote_product_id,
            'exclusion_reasons' => $orphan_data['exclusion_reasons'] ?? [],
            'is_orphan' => true,
        ];

        // Add to queue with SKU and extra_data stored directly in the table
        $result = WC_Multi_Store_Queue_Table::add(
            $product_id,
            $store_url,
            'delete_orphan',
            $priority,
            $trigger,
            null, // scheduled_at
            $sku, // SKU stored directly
            $extra_data // extra data stored directly
        );

        if ($result) {
            WC_Multi_Store_Logger::write(sprintf(
                'Orphan deletion queued: SKU %s (remote ID: %d) from %s (Trigger: %s)',
                $sku ?: 'no-sku',
                $remote_product_id,
                $store_url,
                $trigger
            ));
        }

        return (bool) $result;
    }

    /**
     * Add a product restoration to the sync queue for all active stores
     *
     * @param int $product_id Product ID
     * @param string $trigger What triggered the queue (e.g., 'product_restore')
     * @param int $priority Priority (lower number = higher priority)
     * @return int Number of queue items added
     */
    public function add_product_restoration(int $product_id, string $trigger = 'product_restore', int $priority = self::PRIORITY_HIGH): int {
        $product_data = $this->get_product_queue_data($product_id);

        if (!$product_data) {
            WC_Multi_Store_Logger::write(sprintf('Cannot queue restoration: Product ID %d not found', $product_id));
            return 0;
        }

        return $this->queue_product_operation([
            'product_id' => $product_id,
            'product_sku' => $product_data['sku'],
            'category_ids' => $product_data['categories'],
            'tag_ids' => $product_data['tags'],
            'sync_type' => 'restore_product',
            'trigger' => $trigger,
            'priority' => $priority,
            'transient_data' => [
                'categories' => $product_data['categories'],
                'tags' => $product_data['tags'],
            ],
            'log_action' => 'restoration',
        ]);
    }

    /**
     * Add a product status change to the sync queue for all active stores
     *
     * @param int $product_id Product ID
     * @param string $old_status Old status
     * @param string $new_status New status
     * @param string $trigger What triggered the queue (e.g., 'status_change')
     * @param int $priority Priority (lower number = higher priority)
     * @return int Number of queue items added
     */
    public function add_product_status_change(int $product_id, string $old_status, string $new_status, string $trigger = 'status_change', int $priority = self::PRIORITY_HIGH): int {
        $product_data = $this->get_product_queue_data($product_id);

        if (!$product_data) {
            WC_Multi_Store_Logger::write(sprintf('Cannot queue status change: Product ID %d not found', $product_id));
            return 0;
        }

        $added = $this->queue_product_operation([
            'product_id' => $product_id,
            'product_sku' => $product_data['sku'],
            'category_ids' => $product_data['categories'],
            'tag_ids' => $product_data['tags'],
            'sync_type' => 'status_change',
            'trigger' => $trigger,
            'priority' => $priority,
            'transient_data' => [
                'old_status' => $old_status,
                'new_status' => $new_status,
            ],
            'log_action' => 'status change',
        ]);

        // Additional logging with status details
        if ($added > 0) {
            WC_Multi_Store_Logger::write(sprintf(
                'Status change details: SKU %s from "%s" to "%s"',
                $product_data['sku'] ?: 'no-sku',
                $old_status,
                $new_status
            ));
        }

        return $added;
    }

    /**
     * Add a variation deletion to the sync queue for all active stores
     *
     * @param int $variation_id Variation ID
     * @param string $trigger What triggered the queue (e.g., 'variation_delete')
     * @param int $priority Priority (lower number = higher priority)
     * @param array{sku?: string, parent_id?: int}|null $pre_cached_data SKU and parent read before the variation was deleted
     * @return int Number of queue items added
     */
    public function add_variation_deletion(int $variation_id, string $trigger = 'variation_delete', int $priority = self::PRIORITY_HIGH, ?array $pre_cached_data = null): int {
        global $wpdb;

        if ($pre_cached_data !== null) {
            // Read before the variation was deleted
            $variation_data = (object) [
                'post_parent' => (int) ($pre_cached_data['parent_id'] ?? 0),
                'sku' => (string) ($pre_cached_data['sku'] ?? ''),
            ];
        } else {
            // Get variation data and parent ID with direct SQL - no product object loading
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current product projections when enqueueing; batched SQL avoids loading full product and term objects.
            $variation_data = $wpdb->get_row($wpdb->prepare(
                "SELECT p.post_parent, pm.meta_value as sku
                FROM {$wpdb->posts} p
                LEFT JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '_sku'
                WHERE p.ID = %d AND p.post_type = 'product_variation'",
                $variation_id
            ));
        }

        if (!$variation_data || !$variation_data->post_parent) {
            WC_Multi_Store_Logger::write(sprintf('Cannot queue variation deletion: Variation ID %d not found or has no parent', $variation_id));
            return 0;
        }

        $parent_id = (int) $variation_data->post_parent;
        $sku = $variation_data->sku ?: '';

        // Get parent product categories and tags
        $terms_data = $this->get_product_terms($parent_id);

        return $this->queue_product_operation([
            'product_id' => $variation_id,
            'product_sku' => $sku,
            'category_ids' => $terms_data['categories'],
            'tag_ids' => $terms_data['tags'],
            'sync_type' => 'delete_variation',
            'trigger' => $trigger,
            'priority' => $priority,
            'transient_data' => [
                'parent_id' => $parent_id,
            ],
            'log_action' => 'variation deletion',
        ]);
    }

    /**
     * Process the queue
     *
     * @param int $batch_size Number of products to process (0 = use time-based batch size)
     * @return array Processing results
     */
    public function process_queue($batch_size = 0, ?callable $item_callback = null): array {
        global $wpdb;

        // Acquire a MySQL advisory lock (atomic, no race conditions).
        // GET_LOCK returns 1 if acquired, 0 if already held by another connection.
        // Timeout of 0 means non-blocking: returns immediately if lock is held.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Connection-scoped advisory locking must execute in MySQL; caching would break mutual exclusion.
        $lock_acquired = $wpdb->get_var($wpdb->prepare(
            "SELECT GET_LOCK(%s, 0)",
            self::LOCK_NAME
        ));

        if ($lock_acquired != 1) {
            WC_Multi_Store_Logger::write('Queue processor: Already running (DB lock held), skipping.');
            return [
                'status' => 'skipped',
                'message' => 'Queue processor already running',
            ];
        }

        try {
            $results = $this->do_process_queue($batch_size, $item_callback);
        } finally {
            // Release the advisory lock
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Connection-scoped advisory locking must execute in MySQL; caching would break mutual exclusion.
            $wpdb->query($wpdb->prepare("SELECT RELEASE_LOCK(%s)", self::LOCK_NAME));
        }

        return $results;
    }

    /**
     * Internal queue processing
     *
     * @param int $batch_size Batch size
     * @return array Results
     */
    private function do_process_queue($batch_size, ?callable $item_callback = null): array {
        // Reset stuck items only while holding the processor lock. Running the
        // reset before the lock (or when the lock is held by someone else) would
        // flip rows that a live worker is processing right now back to 'pending',
        // where Queue_Table::add() merges new requests into them — and the live
        // worker then completes the row, silently dropping those requests. A
        // crashed worker releases the advisory lock with its connection, so the
        // next lock holder recovers its rows here just the same.
        // Use a shorter timeout (5 min) to be more aggressive about recovery.
        WC_Multi_Store_Queue_Table::reset_stuck_items(5);

        // Get batch size from time manager if not specified
        if ($batch_size === 0) {
            $batch_size = WC_Multi_Store_Time_Manager::get_batch_size();
        }

        // Fetch stores once before batch fetch to avoid N+1 queries and exclude inactive stores
        $stores = WC_Multi_Store_Settings::get_stores();
        $inactive_stores = [];
        foreach ($stores as $url => $config) {
            if (($config['status'] ?? '') !== 'active') {
                $inactive_stores[] = $url;
            }
        }

        // Get next batch from queue table, excluding inactive stores so they do not starve the queue
        $queue_items = WC_Multi_Store_Queue_Table::get_next_batch($batch_size, $inactive_stores);

        $time_period = WC_Multi_Store_Time_Manager::get_time_period();

        if (empty($queue_items)) {
            return [
                'status' => 'empty',
                'message' => 'Queue is empty',
            ];
        }

        WC_Multi_Store_Logger::write(sprintf(
            'Queue processor started: processing %d item(s) (%s)',
            count($queue_items),
            $time_period
        ));

        $sync_engine = WC_MSS()->sync_engine;

        $processed = 0;
        $success_count = 0;
        $error_count = 0;
        $memory_limit = wp_convert_hr_to_bytes(ini_get('memory_limit'));
        $total_items = count($queue_items);
        $item_index = 0;

        foreach ($queue_items as $queue_item) {
            $item_index++;
            if ($memory_limit > 0 && memory_get_usage(true) > $memory_limit * 0.85) {
                WC_Multi_Store_Logger::write('Queue processor: approaching memory limit, stopping batch early', 'warning');
                break;
            }

            $item_id = $queue_item['id'];
            $product_id = $queue_item['product_id'];
            $store_url = $queue_item['store_url'];

            $notify = $item_callback ? static function (string $status, string $message = '') use ($item_callback, &$queue_item, $item_index, $total_items): void {
                ($item_callback)([
                    'status'     => $status,
                    'message'    => $message,
                    'item_id'    => $queue_item['id'],
                    'product_id' => $queue_item['product_id'],
                    'sku'        => $queue_item['product_sku'] ?? '',
                    'store_url'  => $queue_item['store_url'],
                    'sync_type'  => $queue_item['sync_type'],
                    'index'      => $item_index,
                    'total'      => $total_items,
                ]);
            } : null;

            if (WC_Multi_Store_Circuit_Breaker::is_open($store_url)) {
                $cb_status = WC_Multi_Store_Circuit_Breaker::get_status($store_url);
                $mins      = (int) ceil($cb_status['seconds_remaining'] / 60);
                WC_Multi_Store_Logger::write(sprintf(
                    'Circuit open for %s — skipping item %d, resumes in ~%d min.',
                    $store_url, $item_id, $mins
                ), 'debug');
                if ($notify) $notify('skipped', "Circuit open — server recovering (~{$mins} min)");
                continue;
            }

            // A store disabled for maintenance must not burn attempts or be
            // dead-lettered: skip before claiming so the row stays pending and
            // resumes automatically once the store is active again.
            if (isset($stores[$store_url]) && ($stores[$store_url]['status'] ?? '') !== 'active') {
                if ($notify) $notify('skipped', 'Store is not active — resumes when the store is reactivated');
                continue;
            }

            // Claim the item. The update only matches rows that are still pending, so if another
            // runner got there first nothing changes and we must not process it a second time.
            if (!WC_Multi_Store_Queue_Table::mark_processing($item_id)) {
                if ($notify) $notify('skipped', 'Item already claimed by another worker');
                continue;
            }

            // A promotion may have changed the payload since batch selection.
            // Enqueue only updates pending rows, so this claimed payload is stable.
            $claimed_item = WC_Multi_Store_Queue_Table::get_processing_item($item_id);
            if ($claimed_item === null) {
                $message = 'Could not load the claimed queue item';
                WC_Multi_Store_Queue_Table::mark_failed($item_id, $message);
                $error_count++;
                $processed++;
                if ($notify) $notify('error', $message);
                continue;
            }

            $queue_item = $claimed_item;
            $sync_type = $queue_item['sync_type'];
            $stored_sku = $queue_item['product_sku'] ?? null;
            $decoded_extra = !empty($queue_item['extra_data']) ? json_decode($queue_item['extra_data'], true) : null;
            $stored_extra = is_array($decoded_extra) ? $decoded_extra : [];

            $result = null;
            $store_failures_before = WC_Multi_Store_Circuit_Breaker::store_failure_count($store_url);
            try {
                // Get store config from pre-loaded stores
                if (!isset($stores[$store_url])) {
                    WC_Multi_Store_Queue_Table::mark_failed($item_id, 'Store configuration not found');
                    $error_count++;
                    $processed++;
                    if ($notify) $notify('error', 'Store configuration not found');
                    continue;
                }

                $outcome = $this->execute_queue_operation($queue_item, $stored_sku, $stored_extra, $stores[$store_url], $sync_engine);
                if (isset($outcome['rejection'])) {
                    WC_Multi_Store_Queue_Table::mark_failed($item_id, $outcome['rejection']);
                    WC_Multi_Store_Logger::write($outcome['log']);
                    $error_count++;
                    $processed++;
                    if ($notify) $notify('error', $outcome['message'] ?? $outcome['rejection']);
                    continue;
                }

                if (!empty($outcome['skipped'])) {
                    WC_Multi_Store_Queue_Table::mark_completed($item_id);
                    WC_Multi_Store_Logger::write($outcome['log'], 'debug');
                    $success_count++;
                    $processed++;
                    if ($notify) $notify('skipped', $outcome['message']);
                    continue;
                }

                $result = $outcome['result'];
                $transient_key = $outcome['transient_key'];

                if ($result && isset($result['success']) && $result['success']) {
                    WC_Multi_Store_Queue_Table::mark_completed($item_id);
                    $success_count++;
                    WC_Multi_Store_Circuit_Breaker::record_success($store_url);
                    if ($notify) $notify('success');

                    // Clean up transient only on success (so retries can still access the data)
                    if ($transient_key) {
                        delete_transient($transient_key);
                    }
                } else {
                    $error_message = $this->record_item_failure(
                        $item_id,
                        $product_id,
                        $store_url,
                        (string) ($result['message'] ?? 'Unknown error'),
                        $result['error_code'] ?? null,
                        store_level: WC_Multi_Store_Circuit_Breaker::store_failure_count($store_url) > $store_failures_before
                    );
                    $error_count++;
                    if ($notify) $notify('error', $error_message);
                }

                $processed++;

            } catch (\Throwable $e) {
                $result = null;
                $exception_message = $this->record_item_failure(
                    $item_id,
                    $product_id,
                    $store_url,
                    $e->getMessage(),
                    classify: false,
                    store_level: WC_Multi_Store_Circuit_Breaker::store_failure_count($store_url) > $store_failures_before
                );
                $error_count++;
                $processed++;
                if ($notify) $notify('error', $exception_message);

                WC_Multi_Store_Logger::write(sprintf(
                    'Exception processing queue item %d (Product ID %d): %s in %s:%d',
                    $item_id,
                    $product_id,
                    $exception_message,
                    $e->getFile(),
                    $e->getLine()
                ), 'error');
            } finally {
                if ($sync_type === 'delete_product' && class_exists('WC_Multi_Store_Deletion_Audit')) {
                    WC_Multi_Store_Deletion_Audit::record_queue_outcome($queue_item, $stored_extra);
                }
                if ($sync_type === 'stock_correction' && empty($result['success'])) {
                    WC_Multi_Store_Stock_Verifier::reset_correction((int) ($stored_extra['discrepancy_id'] ?? 0));
                }
            }

            // Free memory
            unset($outcome, $result);

            // Throttle: brief pause every 50 items to give remote APIs breathing room
            // Note: the API client already has its own rate limiter, so this is just a safety net
            if ($processed > 0 && $processed % 50 === 0) {
                usleep(500000); // 0.5 seconds
            }
        }

        // Get remaining count
        $remaining = WC_Multi_Store_Queue_Table::count_pending();

        WC_Multi_Store_Logger::write(sprintf(
            'Queue processor finished: %d processed, %d success, %d errors, %d pending',
            $processed,
            $success_count,
            $error_count,
            $remaining
        ));

        return [
            'status' => 'completed',
            'processed' => $processed,
            'success' => $success_count,
            'errors' => $error_count,
            'remaining' => $remaining,
            'time_period' => $time_period,
        ];
    }

    private function execute_queue_operation(
        array $queue_item,
        ?string $stored_sku,
        array $stored_extra,
        array $store_config,
        WC_Multi_Store_Sync_Engine $sync_engine
    ): array {
        $item_id = $queue_item['id'];
        $product_id = $queue_item['product_id'];
        $store_url = $queue_item['store_url'];
        $sync_type = $queue_item['sync_type'];

        $transient_key = null; // Track transient for cleanup on success only

        // Handle special sync types
        if ($sync_type === 'stock_correction') {
            $result = WC_Multi_Store_Stock_Verifier::process_correction(
                (int) ($stored_extra['discrepancy_id'] ?? 0), (int) $product_id, $store_url, $store_config, $sync_engine
            );
        } elseif ($sync_type === 'conflict_resolution') {
            $result = WC_Multi_Store_Conflict_Detector::process_resolution(
                (int) ($stored_extra['conflict_id'] ?? 0),
                (string) ($stored_extra['resolution'] ?? ''),
                (int) $product_id,
                $store_url,
                $store_config,
                $sync_engine
            );
        } elseif ($sync_type === 'delete_product') {
            $product_sku = $stored_sku;
            $transient_key = 'wc_mss_delete_' . $product_id . '_' . md5($store_url);

            if (empty($product_sku)) {
                return [
                    'rejection' => 'Product SKU not found for deletion',
                    'message' => 'Product SKU not found for deletion',
                    'log' => sprintf('Product deletion: SKU not found for ID %d, queue item %d failed', $product_id, $item_id),
                ];
            }

            // Delete product from remote store
            $result = $sync_engine->delete_product_from_store(
                $product_id,
                $product_sku,
                $store_url,
                $store_config,
                $queue_item['source']
            );

        } elseif ($sync_type === 'status_change') {
            $product_sku = $stored_sku;
            $new_status = $stored_extra['new_status'] ?? null;
            $transient_key = 'wc_mss_status_' . $product_id . '_' . md5($store_url);

            // If SKU is missing from stored data, try to look it up from the live product
            if (empty($product_sku)) {
                $product = wc_get_product($product_id);
                if ($product) {
                    $product_sku = $product->get_sku();
                }
            }

            if (empty($new_status)) {
                return [
                    'rejection' => 'Status change data not found: missing new_status',
                    'message' => 'Status change data not found',
                    'log' => sprintf('Product status change data not found for ID %d, queue item %d failed', $product_id, $item_id),
                ];
            }

            // Update product status on remote store
            $result = $sync_engine->update_product_status_on_store(
                $product_id,
                $product_sku,
                $new_status,
                $store_url,
                $store_config,
                $queue_item['source']
            );

        } elseif ($sync_type === 'restore_product') {
            $product_sku = $stored_sku;
            $transient_key = 'wc_mss_restore_' . $product_id . '_' . md5($store_url);

            if (empty($product_sku)) {
                return [
                    'rejection' => 'Product SKU not found for restoration',
                    'message' => 'Product SKU not found for restoration',
                    'log' => sprintf('Product restoration data not found for ID %d, queue item %d failed', $product_id, $item_id),
                ];
            }

            // Restore product on remote store
            $result = $sync_engine->restore_product_on_store(
                $product_id,
                $product_sku,
                $store_url,
                $store_config,
                $queue_item['source']
            );

        } elseif ($sync_type === 'delete_variation') {
            $product_sku = $stored_sku;
            $parent_id = $stored_extra['parent_id'] ?? null;
            $transient_key = 'wc_mss_delete_var_' . $product_id . '_' . md5($store_url);

            if (empty($product_sku) || empty($parent_id)) {
                return [
                    'rejection' => 'Variation data not found for deletion',
                    'message' => 'Variation data not found for deletion',
                    'log' => sprintf('Variation deletion data not found for ID %d, queue item %d failed', $product_id, $item_id),
                ];
            }

            // Delete variation from remote store
            $result = $sync_engine->delete_variation_from_store(
                $product_id,
                $product_sku,
                $parent_id,
                $store_url,
                $store_config,
                $queue_item['source']
            );

        } elseif ($sync_type === 'delete_orphan') {
            $product_sku = $stored_sku;
            $remote_product_id = $stored_extra['remote_product_id'] ?? null;
            $transient_key = 'wc_mss_orphan_delete_' . $product_id . '_' . md5($store_url);

            // Need either remote_product_id OR sku for deletion
            if (empty($remote_product_id) && empty($product_sku)) {
                return [
                    'rejection' => 'Orphan data not found (need remote_product_id or sku)',
                    'message' => 'Orphan data not found',
                    'log' => sprintf('Orphan deletion data not found for ID %d, queue item %d failed', $product_id, $item_id),
                ];
            }

            // Delete orphan product (sync engine will look up by SKU if remote_product_id is empty)
            $result = $sync_engine->delete_orphan_product_from_store(
                $product_id,
                $product_sku ?: '',
                $remote_product_id,
                $store_url,
                $store_config,
                $queue_item['source']
            );

        } else {
            // Regular sync (create/update)
            $product = wc_get_product($product_id);

            if (!$product) {
                // Product no longer exists, mark as failed
                return [
                    'rejection' => 'Product not found',
                    'message' => 'Product not found',
                    'log' => sprintf('Product ID %d not found, queue item %d failed', $product_id, $item_id),
                ];
            }

            // Skip non-published products - only published products should be synced to remote stores
            if ($product->get_status() !== 'publish') {
                return [
                    'skipped' => true,
                    'message' => 'Not published (' . $product->get_status() . ')',
                    'log' => sprintf(
                        'Skipping sync for product %s (ID %d) - status is "%s", only published products are synced',
                        $product->get_sku() ?: 'no-sku',
                        $product_id,
                        $product->get_status()
                    ),
                ];
            }

            // Re-check exclusion at processing time — catches products moved to an excluded
            // category after being queued, and variations whose queue-time check used empty categories
            $exclusion_target = $product->is_type('variation')
                ? (wc_get_product($product->get_parent_id()) ?: $product)
                : $product;
            if (WC_Multi_Store_Product_Exclusion_Filter::should_exclude($exclusion_target, $store_config)) {
                return [
                    'skipped' => true,
                    'message' => 'Excluded by category/tag filter',
                    'log' => sprintf(
                        'Product %s (ID %d) skipped for store %s: excluded by category/tag filter',
                        $product->get_sku() ?: 'no-sku',
                        $product_id,
                        $store_url
                    ),
                ];
            }

            // Sync product to this specific store
            $result = $sync_engine->sync_product_to_store(
                $product,
                $store_url,
                $store_config,
                $sync_type,
                $queue_item['source']
            );
        }

        return ['result' => $result, 'transient_key' => $transient_key];
    }

    private function record_item_failure(
        int $item_id,
        int $product_id,
        string $store_url,
        string $message,
        ?string $error_code = null,
        bool $classify = true,
        bool $store_level = false
    ): string {
        $message = WC_Multi_Store_API_Client::sanitize_error_message($message);
        $local_enqueue_error = $error_code === 'full_sync_enqueue_failed';
        $no_retry = $classify && !$local_enqueue_error && (
            str_contains($message, 'Product not found on remote store')
            || str_contains($message, 'Product has no SKU')
            // A duplicate or invalid GTIN or SKU, or a refused downloadable file
            || WC_Multi_Store_Remote_Error_Explainer::is_permanent($message)
            // A wrong product link or duplicate remote SKUs stay wrong until
            // someone repairs them; retrying only fills the dead-letter queue.
            || str_contains($message, 'Remote identity mismatch')
            || str_contains($message, 'did not return one exact product match')
        );

        WC_Multi_Store_Queue_Table::mark_failed($item_id, $message, $no_retry);
        WC_Multi_Store_Email_Notifications::trigger_sync_failed($product_id, $store_url, $message);
        // Only failures of the store itself (connection, 5xx, 429, auth,
        // firewall) count toward the circuit; a 400 for one product's data
        // says nothing about the store's health.
        if ($store_level && !$no_retry && !$local_enqueue_error
            && WC_Multi_Store_Circuit_Breaker::record_failure($store_url, $message)) {
            WC_Multi_Store_API_Monitor::alert(
                $store_url,
                'circuit_open',
                sprintf('Syncing to this store is paused after repeated failures. Last error: %s', $message)
            );
        }

        return $message;
    }

    /**
     * Clear the queue
     *
     * @return int Number of items cleared
     */
    public function clear_queue(): int|false {
        WC_Multi_Store_Logger::write('Queue cleared manually');
        return WC_Multi_Store_Queue_Table::clear_all();
    }

    /**
     * Check if a product is in the queue
     *
     * @param int $product_id Product ID
     * @return bool True if in queue
     */
    public function is_queued($product_id): bool {
        global $wpdb;
        $table_name = $wpdb->prefix . WC_Multi_Store_Queue_Table::TABLE_NAME;

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table_name is $wpdb->prefix plus a fixed plugin table constant; only product_id is a prepared value.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current queue state before scheduling work; cached counts could miss concurrent enqueues.
        $count = $wpdb->get_var($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed custom queue table name, not user input.
            "SELECT COUNT(*) FROM {$table_name} WHERE product_id = %d AND status = 'pending'",
            $product_id
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        return $count > 0;
    }

    /**
     * Get queue statistics
     *
     * @return array Statistics
     */
    public function get_statistics(): array {
        return WC_Multi_Store_Queue_Table::get_stats();
    }

}
