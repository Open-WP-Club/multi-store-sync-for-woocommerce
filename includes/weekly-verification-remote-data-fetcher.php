<?php
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Dynamic IN() placeholder lists contain only generated %d markers; all values are passed to prepare().
/**
 * Weekly Verification Remote Data Fetcher
 * Remote API fetching, batching/caching, and product-selection for the weekly
 * sync verifier — extracted from WC_Multi_Store_Weekly_Sync_Verifier, which
 * delegates to this class.
 *
 * @package WC_Multi_Store_Sync
 */

if (!defined('ABSPATH')) {
    exit;
}

class WC_Multi_Store_Weekly_Verification_Remote_Data_Fetcher {

    /**
     * API client pool - reuse clients instead of creating new ones for each product
     * Key: store_url, Value: WC_Multi_Store_API_Client instance
     *
     * @var array
     */
    private static array $api_client_pool = [];

    /**
     * Prefetched remote products and confirmed misses for the current chunk.
     *
     * @var array<string, array<int, array|null>>
     */
    private static array $batch_cache = [];

    /**
     * Safety cap on remote-catalog streaming pages when building the
     * sku/slug → remote-ID index (100 products/page). Sized to match
     * get_products_to_verify()'s own 50,000-product cap.
     */
    const int REMOTE_INDEX_MAX_PAGES = 500;

    /**
     * How many products' worth of remote IDs to request per batch-fetch
     * call (WooCommerce REST API's practical per_page/include ceiling).
     */
    const int REMOTE_BATCH_FETCH_SIZE = 100;

    /**
     * Max remote pages fetched per store during ghost scan. 100 pages × 100 per page = 10k products/store.
     */
    const int GHOST_SCAN_MAX_PAGES = 100;

    /**
     * Hard cap on ghost descriptors retained per scan. Past this, scan stops early and
     * logs a truncation warning — prevents unbounded memory growth on catalogues that are
     * mostly drift (rare but catastrophic if it happens).
     */
    const int GHOST_SCAN_MAX_RESULTS = 1000;

    /**
     * Get or create an API client for a store (pooled)
     *
     * @param string $store_url Store URL
     * @param array $store Store configuration
     * @return WC_Multi_Store_API_Client
     */
    private static function get_api_client(string $store_url, array $store): WC_Multi_Store_API_Client {
        if (!isset(self::$api_client_pool[$store_url])) {
            self::$api_client_pool[$store_url] = WC_Multi_Store_API_Client::for_store($store_url, $store);
        }
        return self::$api_client_pool[$store_url];
    }

    /**
     * Clear API client pool and prefetch batch cache (call after verification completes)
     */
    public static function clear_api_client_pool(): void {
        self::$api_client_pool = [];
        self::$batch_cache = [];
    }

    /**
     * Reset just the per-run prefetch cache (called at the start of a
     * verification run) without discarding the pooled API clients, which
     * are meant to be reused across calls.
     */
    public static function reset_batch_cache(): void {
        self::$batch_cache = [];
    }

    /**
     * Get remote product data for comparison
     *
     * @param WC_Product $product Local product
     * @param string $store_url Store URL
     * @param array $store Store configuration
     * @return object|null Remote product data
     */
    public static function get_remote_product(WC_Product $product, string $store_url, array $store): ?object {
        $settings = get_option('wc_multi_store_sync_settings', []);
        $match_by = $settings['match_products_by'] ?? 'sku';
        $product_id = $product->get_id();
        if (array_key_exists($product_id, self::$batch_cache[$store_url] ?? [])) {
            $cached = self::$batch_cache[$store_url][$product_id];
            if ($cached === null) {
                return null;
            }
            $search_value = $match_by === 'sku' ? $product->get_sku() : $product->get_slug();
            if ($search_value !== '') {
                WC_Multi_Store_Cache_Manager::update_remote_product_after_sync($store_url, $search_value, $match_by, $cached);
            }
            return (object) $cached;
        }

        $remote_product = (new WC_Multi_Store_Remote_Product_Manager())->find_remote_product(
            self::get_api_client($store_url, $store), $product, $match_by, $store_url, fresh: true
        );
        if (is_wp_error($remote_product)) {
            throw new Exception(sprintf(
                'API error fetching products from %s: %s',
                esc_url_raw($store_url),
                esc_html($remote_product->get_error_message())
            ));
        }

        return $remote_product === null ? null : (object) $remote_product;
    }

    /**
     * Build a per-store sku/slug → remote-product-ID index by streaming each
     * store's full catalog once (same streaming pattern as scan_ghost_products(),
     * which already proves this is memory-safe for large catalogs — only the
     * search value and numeric ID are kept, not full product data).
     *
     * This is phase 1 of the batch prefetch: it tells us WHICH remote ID (if
     * any) corresponds to each local product, without yet fetching the full
     * product data needed for stock/price/category comparison. Phase 2
     * (prefetch_remote_batch_data()) uses this index to fetch full data in
     * chunks via the REST API's include= filter instead of one call per item.
     *
     * @param array  $active_stores Active store configurations keyed by URL
     * @param string $match_by      'sku' or 'slug'
     * @return array<string, array<string, int>> [store_url => [search_value => remote_id]]
     */
    public static function build_remote_index(array $active_stores, string $match_by): array {
        return self::scan_catalog($active_stores, $match_by, true, false)['index'];
    }

    /**
     * Collect both projections from one stream of published products per store.
     */
    public static function scan_verification_catalog(array $active_stores, string $match_by): array {
        return self::scan_catalog($active_stores, $match_by, true, true);
    }

    /**
     * Resolve local product IDs to their SKU or slug in a single bulk query,
     * instead of one wc_get_product() call per product just to read a field
     * we already have the answer to in postmeta/post_name.
     *
     * @param array  $product_ids Local product IDs
     * @param string $match_by    'sku' or 'slug'
     * @return array<int, string> product_id => search value (only present when non-empty)
     */
    public static function load_search_values_for_products(array $product_ids, string $match_by): array {
        global $wpdb;

        if (empty($product_ids)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($product_ids), '%d'));

        // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $placeholders contains only generated %d tokens for the supplied ID list; the IDs are passed separately to prepare() and both tables are WordPress core tables.
        if ($match_by === 'sku') {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read a fresh catalog projection for this scan; batched SQL avoids loading a product object per row.
            $rows = $wpdb->get_results($wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Placeholder list is generated from one %d per supplied product ID and all IDs are passed to prepare().
                "SELECT post_id, meta_value FROM {$wpdb->postmeta}
                 WHERE meta_key = '_sku' AND meta_value <> '' AND post_id IN ({$placeholders})",
                ...$product_ids
            ));
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read a fresh catalog projection for this scan; batched SQL avoids loading a product object per row.
            $rows = $wpdb->get_results($wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Placeholder list is generated from one %d per supplied product ID and all IDs are passed to prepare().
                "SELECT ID AS post_id, post_name AS meta_value FROM {$wpdb->posts}
                 WHERE post_name <> '' AND ID IN ({$placeholders})",
                ...$product_ids
            ));
        }
        // phpcs:enable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

        $map = [];
        foreach ((array) $rows as $row) {
            $map[(int) $row->post_id] = $row->meta_value;
        }
        return $map;
    }

    /**
     * Phase 2 of the batch prefetch: for a chunk of local product IDs, resolve
     * each store's remote data via a single batched include= fetch (instead of
     * one get_products() call per product per store) and populate $batch_cache
     * so get_remote_product() can serve verify_product() from memory.
     *
     * A null index uses saved remote IDs only and leaves other products for
     * live lookup. This is used by async batches without scanning the catalog.
     */
    public static function prefetch_remote_batch_data(array $product_ids, array $active_stores, ?array $remote_index, string $match_by): void {
        if ($active_stores === []) {
            return;
        }

        $search_values = $remote_index === null ? [] : self::load_search_values_for_products($product_ids, $match_by);
        foreach ($active_stores as $store_url => $store) {
            $store_index = $remote_index[$store_url] ?? null;
            $remote_ids = [];
            $stored_ids = [];

            foreach ($product_ids as $product_id) {
                if (array_key_exists($product_id, self::$batch_cache[$store_url] ?? [])) {
                    continue;
                }

                $search_value = $search_values[$product_id] ?? '';
                $stored_id = WC_Multi_Store_Remote_Product_Manager::get_stored_remote_id((int) $product_id, $store_url);
                $remote_id = $stored_id ?? $store_index[$search_value] ?? null;
                if ($remote_id === null) {
                    if ($store_index !== null && $search_value !== '') {
                        self::$batch_cache[$store_url][$product_id] = null;
                    }
                    continue;
                }

                $remote_ids[$product_id] = $remote_id;
                $stored_ids[$product_id] = $stored_id !== null;
            }

            if ($remote_ids === []) {
                continue;
            }

            $response = self::get_api_client($store_url, $store)->get_products('', $match_by, [
                'include' => implode(',', array_unique($remote_ids)),
                'per_page' => self::REMOTE_BATCH_FETCH_SIZE,
            ]);

            if (is_wp_error($response)) {
                WC_Multi_Store_Logger::write(sprintf(
                    'Batch prefetch failed for %s: %s. Falling back to live lookups.',
                    $store_url,
                    $response->get_error_message()
                ), 'warning');
                continue;
            }

            $by_id = [];
            foreach ($response as $remote) {
                $id = filter_var($remote['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($id !== false) {
                    $by_id[$id] = $remote;
                }
            }

            foreach ($remote_ids as $product_id => $remote_id) {
                $product_data = $by_id[$remote_id] ?? null;
                // Confirm a missing stored ID with the live lookup.
                if ($product_data === null && $stored_ids[$product_id]) {
                    continue;
                }

                self::$batch_cache[$store_url][$product_id] = $product_data;
            }
        }
    }

    /**
     * Get products to verify based on settings
     *
     * @param array $settings Verification settings
     * @return array Product IDs
     */
    public static function get_products_to_verify(array $settings): array {
        $limit = intval($settings['product_limit'] ?? 0);
        $sample_mode = $settings['sample_mode'] ?? 'all';

        // Get active stores for filtering (cached)
        $active_stores = WC_Multi_Store_Settings::get_active_stores();

        // Build tax_query to exclude products that are excluded from ALL stores
        $tax_query = self::build_exclusion_tax_query($active_stores);

        // Apply a sensible maximum to prevent memory issues
        // If no limit set, use a maximum of 50000 products per verification run
        $max_products = 50000;
        $effective_limit = $limit > 0 ? min($limit, $max_products) : $max_products;

        $args = [
            'post_type' => 'product',
            'post_status' => 'publish',
            'fields' => 'ids',
            'posts_per_page' => $effective_limit,
            'no_found_rows' => true, // Skip counting for better performance
        ];

        // Add tax_query if we have exclusions
        if (!empty($tax_query)) {
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- Required to apply configured product-category exclusions during verification.
            $args['tax_query'] = $tax_query;
        }

        switch ($sample_mode) {
            case 'recent':
                $args['orderby'] = 'date';
                $args['order'] = 'DESC';
                break;
            case 'random':
                $args['orderby'] = 'rand';
                break;
            case 'modified':
                $args['orderby'] = 'modified';
                $args['order'] = 'DESC';
                break;
            default:
                $args['orderby'] = 'ID';
                $args['order'] = 'ASC';
        }

        $query = new WP_Query($args);

        WC_Multi_Store_Logger::write(sprintf(
            'Products to verify: %d (filtered from %d total published products)',
            count($query->posts),
            wp_count_posts('product')->publish
        ));

        return $query->posts;
    }

    /**
     * Build tax_query to exclude products that are excluded from ALL stores
     * Only excludes categories/tags that are excluded in EVERY active store
     *
     * @param array $active_stores Active store configurations
     * @return array Tax query array
     */
    public static function build_exclusion_tax_query(array $active_stores): array {
        if (empty($active_stores)) {
            return [];
        }

        // Find categories excluded from ALL stores
        $common_excluded_categories = null;
        $common_excluded_tags = null;

        foreach ($active_stores as $store) {
            $store_excluded_cats = $store['exclude_categories'] ?? [];
            $store_excluded_tags = $store['exclude_tags'] ?? [];

            if ($common_excluded_categories === null) {
                $common_excluded_categories = $store_excluded_cats;
            } else {
                // Keep only categories excluded in ALL stores (intersection)
                $common_excluded_categories = array_intersect($common_excluded_categories, $store_excluded_cats);
            }

            if ($common_excluded_tags === null) {
                $common_excluded_tags = $store_excluded_tags;
            } else {
                // Keep only tags excluded in ALL stores (intersection)
                $common_excluded_tags = array_intersect($common_excluded_tags, $store_excluded_tags);
            }
        }

        $tax_query = [];

        // Exclude products in categories that are excluded from ALL stores
        if (!empty($common_excluded_categories)) {
            $tax_query[] = [
                'taxonomy' => 'product_cat',
                'field' => 'term_id',
                'terms' => array_values($common_excluded_categories),
                'operator' => 'NOT IN',
            ];
        }

        // Exclude products with tags that are excluded from ALL stores
        if (!empty($common_excluded_tags)) {
            $tax_query[] = [
                'taxonomy' => 'product_tag',
                'field' => 'term_id',
                'terms' => array_values($common_excluded_tags),
                'operator' => 'NOT IN',
            ];
        }

        if (count($tax_query) > 1) {
            $tax_query['relation'] = 'AND';
        }

        return $tax_query;
    }

    /**
     * Build a hash set of all local SKUs (products + variations) in a single SQL query.
     * Replaces N per-row `wc_get_product_id_by_sku()` calls with one query + O(1) lookups.
     *
     * @return array<string, true> SKU set keyed by SKU value
     */
    private static function load_local_sku_set(): array {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read a fresh catalog projection for this scan; batched SQL avoids loading a product object per row.
        $rows = $wpdb->get_col(
            "SELECT pm.meta_value
             FROM {$wpdb->postmeta} pm
             INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             WHERE pm.meta_key = '_sku'
               AND pm.meta_value <> ''
               AND p.post_type IN ('product', 'product_variation')
               AND p.post_status IN ('publish', 'private', 'draft')"
        );

        $set = [];
        foreach ((array) $rows as $sku) {
            $set[$sku] = true;
        }
        return $set;
    }

    /**
     * Build a hash set of all local product slugs in a single SQL query.
     * Replaces N per-row `get_page_by_path()` calls.
     *
     * @return array<string, true> Slug set keyed by slug value
     */
    private static function load_local_slug_set(): array {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read a fresh catalog projection for this scan; batched SQL avoids loading a product object per row.
        $rows = $wpdb->get_col(
            "SELECT post_name FROM {$wpdb->posts}
             WHERE post_type = 'product'
               AND post_status IN ('publish', 'private', 'draft')
               AND post_name <> ''"
        );

        $set = [];
        foreach ((array) $rows as $slug) {
            $set[$slug] = true;
        }
        return $set;
    }

    /**
     * Scan each remote store for products that have no local counterpart (ghost products).
     * A ghost is a remote product whose SKU (or slug) cannot be found in the local catalogue.
     *
     * Streams remote pages through a callback (constant memory) and tests each remote SKU/slug
     * against a pre-loaded local hash set (O(1) lookup). Stops early at GHOST_SCAN_MAX_RESULTS.
     *
     * @param array $active_stores Active store configurations keyed by URL
     * @param array $settings Verification settings
     * @return array List of ghost product descriptors
     */
    public static function scan_ghost_products(array $active_stores, array $settings): array {
        $sync_settings = WC_Multi_Store_Settings::get_settings();
        $match_by = $sync_settings['match_products_by'] ?? 'sku';

        return self::scan_catalog($active_stores, $match_by, false, true)['ghosts'];
    }

    private static function scan_catalog(array $active_stores, string $match_by, bool $include_index, bool $include_ghosts): array {
        $local_set = $include_ghosts
            ? ($match_by === 'sku' ? self::load_local_sku_set() : self::load_local_slug_set())
            : [];
        $index = [];
        $ghosts = [];
        $truncated = false;

        foreach ($active_stores as $store_url => $store) {
            $store_index = [];
            $store_name = parse_url($store_url, PHP_URL_HOST);
            $page_number = 0;
            $error = self::get_api_client($store_url, $store)->stream_products(
                ['per_page' => self::REMOTE_BATCH_FETCH_SIZE, 'status' => 'publish', '_fields' => 'id,sku,slug,name'],
                function (array $page) use ($store_url, $store_name, $match_by, $local_set, $include_index, $include_ghosts, &$page_number, &$store_index, &$ghosts, &$truncated): bool {
                    $page_number++;
                    foreach ($page as $product) {
                        $remote = (array) $product;
                        $search_value = $remote[$match_by === 'sku' ? 'sku' : 'slug'] ?? '';
                        if ($search_value === '') {
                            continue;
                        }

                        if ($include_index && !empty($remote['id'])) {
                            $store_index[$search_value] = (int) $remote['id'];
                        }

                        if ($include_ghosts && !$truncated && $page_number <= self::GHOST_SCAN_MAX_PAGES && !isset($local_set[$search_value])) {
                            $ghosts[] = [
                                'store_url' => $store_url,
                                'store_name' => $store_name,
                                'remote_id' => $remote['id'] ?? null,
                                'remote_sku' => $remote['sku'] ?? '',
                                'remote_name' => $remote['name'] ?? '',
                            ];
                            $truncated = count($ghosts) >= self::GHOST_SCAN_MAX_RESULTS;
                            if ($truncated && !$include_index) {
                                return false;
                            }
                        }
                    }
                    return true;
                },
                $include_index ? self::REMOTE_INDEX_MAX_PAGES : self::GHOST_SCAN_MAX_PAGES
            );

            if (is_wp_error($error)) {
                WC_Multi_Store_Logger::write(sprintf('Remote catalog scan failed for %s: %s', $store_url, $error->get_error_message()), 'warning');
            } elseif ($include_index) {
                $index[$store_url] = $store_index;
            }

            if (!$include_index && count($ghosts) >= self::GHOST_SCAN_MAX_RESULTS) {
                break;
            }
        }

        if ($truncated) {
            WC_Multi_Store_Logger::write(sprintf('Ghost product scan truncated at %d results', self::GHOST_SCAN_MAX_RESULTS), 'warning');
        }

        return ['index' => $index, 'ghosts' => $ghosts];
    }
}
