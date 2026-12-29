<?php
/**
 * Variation Synchronizer
 * Handles synchronization of product variations to remote stores
 *
 * @package WC_Multi_Store_Sync
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Variation Synchronizer Class
 */
class WC_Multi_Store_Variation_Synchronizer {

    /**
     * Constructor
     *
     * @param WC_Multi_Store_Product_Extractor $extractor Product extractor instance
     * @param WC_Multi_Store_Product_Transformer $transformer Product transformer instance
     */
    public function __construct(
        private WC_Multi_Store_Product_Extractor $extractor = new WC_Multi_Store_Product_Extractor(),
        private WC_Multi_Store_Product_Transformer $transformer = new WC_Multi_Store_Product_Transformer(),
        private WC_Multi_Store_Global_Attribute_Resolver $attribute_ids = new WC_Multi_Store_Global_Attribute_Resolver(),
    ) {}

    /**
     * Sync product variations to remote store
     *
     * @param WC_Product $product Parent product object
     * @param int $remote_parent_id Remote parent product ID
     * @param WC_Multi_Store_API_Client $api API client
     * @param string $store_url Store URL for caching
     * @param array $store_config Store configuration (optional)
     * @param string $sync_type Sync type: full_product|price_quantity|price_quantity_categories|quantity
     * @return int Number of API calls made
     */
    public function sync_variations(WC_Product $product, int $remote_parent_id, WC_Multi_Store_API_Client $api, string $store_url = '', array $store_config = [], string $sync_type = 'full_product'): int {
        if (!$product->is_type('variable')) {
            return 0;
        }

        $api_calls = 0;
        $variation_ids = $product->get_children();

        if (empty($variation_ids)) {
            return 0;
        }

        // Get all remote variations once (batch) - check cache first
        $remote_variations = null;
        if (!empty($store_url)) {
            $remote_variations = WC_Multi_Store_Cache_Manager::get_remote_variations($store_url, $remote_parent_id);
        }

        if ($remote_variations === null || $remote_variations === false) {
            $remote_variations = $api->get_product_variations($remote_parent_id);
            $api_calls++; // Get variations call

            // Cache remote variations
            if (!is_wp_error($remote_variations) && !empty($store_url)) {
                WC_Multi_Store_Cache_Manager::set_remote_variations($store_url, $remote_parent_id, $remote_variations);
            }
        }

        if (is_wp_error($remote_variations)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Caught by the sync/queue handler, stored as text, escaped by the admin views.
            throw new \RuntimeException('Could not load remote variations: ' . $remote_variations->get_error_message());
        }

        // Build the SKU lookup map from this sync's remote data. Remote variations
        // are already cached by Cache_Manager; retaining a static map here can make
        // a later sync use stale data after the remote-variation cache is cleared.
        $remote_variations_by_sku = [];
        foreach ($remote_variations as $remote_var) {
            if (!empty($remote_var['sku'])) {
                $remote_variations_by_sku[$remote_var['sku']] = $remote_var;
            }
        }

        // Prepare batch operations for all variations
        $batch_creates = [];
        $batch_updates = [];
        $batch_deletes = [];

        // Build a set of local variation SKUs for orphan detection
        $local_variation_skus = [];
        // Attachment IDs are specific to this destination and this sync.
        $uploaded_images = [];

        foreach ($variation_ids as $variation_id) {
            $variation = wc_get_product($variation_id);

            if (!$variation) {
                continue;
            }

            $sku = $variation->get_sku();
            if (!empty($sku)) {
                $local_variation_skus[$sku] = true;
            }

            // Build variation data using extractor
            $variation_data = $this->extractor->build_variation_data($variation, $sync_type);

            // Upload variation image via API if enabled (bypasses CDN/firewall)
            if (!empty($variation_data['image']['src']) && WC_Multi_Store_Image_Proxy::is_enabled()) {
                $image_id = $variation->get_image_id();
                if (!isset($uploaded_images[$image_id])) {
                    $image_payload = $image_id ? WC_Multi_Store_Image_Proxy::get_image_data($image_id) : null;
                    if (!$image_payload) {
                        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The sync handler catches and escapes this message.
                        throw new \RuntimeException(sprintf('Could not read variation image %d', $image_id));
                    }
                    $upload_result = $api->upload_image($image_payload);
                    $api_calls++;
                    if (is_wp_error($upload_result)) {
                        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The sync handler catches and escapes this message.
                        throw new \RuntimeException('Variation image upload failed: ' . $upload_result->get_error_message());
                    }
                    $remote_image_id = filter_var($upload_result['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                    if ($remote_image_id === false) {
                        throw new \RuntimeException('Variation image upload returned no attachment ID');
                    }
                    $uploaded_images[$image_id] = $remote_image_id;
                }
                $variation_data['image'] = array_merge(
                    array_intersect_key($variation_data['image'], ['alt' => true]),
                    ['id' => $uploaded_images[$image_id]]
                );
            }

            // Apply per-store pricing rules if configured
            if (!empty($store_config)) {
                $variation_data = $this->transformer->apply_variation_pricing_rules($variation_data, $store_config);
                $variation_data = $this->transformer->apply_variation_stock_rules($variation_data, $variation, $store_config);
            }

            // Global attributes need the remote store's attribute IDs to
            // match the parent product's attributes there.
            $variation_data = $this->attribute_ids->resolve($api, $store_url, $variation_data);
            if (is_wp_error($variation_data)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Caught by the sync/queue handler, stored as text, escaped by the admin views.
                throw new \RuntimeException($variation_data->get_error_message());
            }

            // Find existing variation by SKU using the lookup map
            $remote_variation = $remote_variations_by_sku[$sku] ?? null;

            // Add to batch create or update
            if ($remote_variation) {
                // Light syncs (quantity/price_quantity/price_quantity_categories):
                // skip the update entirely when nothing in the light payload
                // actually differs from what remote already has. full_product
                // always updates unconditionally — unchanged, pre-existing
                // behavior, since it also carries attributes/image that this
                // cheap comparison doesn't cover.
                if ($sync_type !== 'full_product' && $this->light_variation_data_unchanged($variation_data, $remote_variation)) {
                    unset($variation, $variation_data);
                    continue;
                }

                $variation_data['id'] = $remote_variation['id'];
                $batch_updates[] = $variation_data;
            } else {
                $batch_creates[] = $variation_data;
            }

            // Free memory
            unset($variation, $variation_data);
        }

        // Check for orphan variations (remote variations that don't exist locally)
        // Only delete variations that HAVE a SKU which doesn't exist locally
        // Variations without SKU are skipped - we can't reliably match them
        $delete_orphan_variations = WC_Multi_Store_Settings::get('delete_orphan_variations', false);
        if ($delete_orphan_variations) {
            foreach ($remote_variations as $remote_var) {
                $remote_sku = $remote_var['sku'] ?? '';

                // Only delete if remote has a SKU that doesn't exist locally
                // Skip variations without SKU - they may exist in source too
                if (!empty($remote_sku) && !isset($local_variation_skus[$remote_sku])) {
                    $batch_deletes[] = $remote_var['id'];

                    WC_Multi_Store_Logger::write(
                        sprintf(
                            'Orphan variation detected: ID %d (SKU: %s) on remote parent %d - marked for deletion',
                            $remote_var['id'],
                            $remote_sku,
                            $remote_parent_id
                        ),
                        'info'
                    );
                }
            }
        }

        // Execute batch operations (massively reduces API calls)
        // WooCommerce batch API has a 100-item limit, so split into chunks
        if (!empty($batch_creates) || !empty($batch_updates) || !empty($batch_deletes)) {
            if (!empty($batch_deletes)) {
                WC_Multi_Store_Logger::write(
                    sprintf(
                        'Deleting %d orphan variation(s) from remote parent product %d',
                        count($batch_deletes),
                        $remote_parent_id
                    ),
                    'info'
                );
            }

            $chunks = $this->chunk_batch_operations($batch_creates, $batch_updates, $batch_deletes, 100);

            // A partially successful batch changes the remote state even if a later item fails.
            if ($store_url !== '') {
                WC_Multi_Store_Cache_Manager::set_remote_variations($store_url, $remote_parent_id, null);
            }
            foreach ($chunks as $batch_data) {
                $batch_result = $api->batch_product_variations($remote_parent_id, $batch_data);
                $api_calls++;

                if (is_wp_error($batch_result)) {
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Caught by the sync/queue handler, stored as text, escaped by the admin views.
                    throw new \RuntimeException('Batch variation sync failed: ' . $batch_result->get_error_message());
                }

                // Check for partial failures in successful batch response
                $this->log_batch_partial_failures($batch_result, $remote_parent_id, $batch_data);
                $this->validate_batch_response($batch_data, $batch_result);
                foreach (['create', 'update'] as $operation) {
                    foreach ($batch_data[$operation] ?? [] as $index => $sent) {
                        if (!empty($sent['image'])) {
                            $received = $batch_result[$operation][$index]['image']['id'] ?? 0;
                            if (!$received || (!empty($sent['image']['id']) && (int) $received !== (int) $sent['image']['id'])) {
                                throw new \RuntimeException('Variation image was not attached by the remote store');
                            }
                        }
                    }
                }
            }
        }

        // Clear cache after sync to ensure fresh data next time
        if (!empty($store_url)) {
            WC_Multi_Store_Cache_Manager::set_remote_variations($store_url, $remote_parent_id, null);
        }

        return $api_calls;
    }

    /** Confirm that every requested batch item has a valid result. */
    private function validate_batch_response(array $sent, array $result): void {
        foreach ($sent as $operation => $items) {
            $received = $result[$operation] ?? null;
            if (!is_array($received) || !array_is_list($received) || count($received) !== count($items)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Caught by sync handler and escaped by admin views.
                throw new \RuntimeException('Incomplete variation batch response for ' . $operation);
            }
            foreach ($items as $index => $item) {
                $id = is_array($received[$index])
                    ? filter_var($received[$index]['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
                    : false;
                $expected_id = $operation === 'delete' ? (int) $item : (int) ($item['id'] ?? 0);
                if ($id === false || ($operation !== 'create' && $id !== $expected_id)) {
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Caught by sync handler and escaped by admin views.
                    throw new \RuntimeException('Invalid variation ID in batch response for ' . $operation);
                }
            }
        }
    }

    /**
     * Whether a light-sync variation payload (price/stock fields only) is
     * identical to what the remote variation already has. Only checks the
     * fields a light sync actually carries — full_product's extra
     * attributes/image are out of scope here and always update unconditionally.
     *
     * @param array $variation_data Local variation payload about to be sent
     * @param array $remote_variation Current remote variation data
     * @return bool True if nothing relevant differs
     */
    private function light_variation_data_unchanged(array $variation_data, array $remote_variation): bool {
        foreach (['regular_price', 'sale_price', 'stock_quantity', 'stock_status', 'manage_stock'] as $field) {
            if (!array_key_exists($field, $variation_data)) {
                continue;
            }
            $remote_value = $remote_variation[$field] ?? null;
            if ((string) $variation_data[$field] !== (string) $remote_value) {
                return false;
            }
        }

        return true;
    }

    /**
     * Split batch operations into chunks that respect the 100-item API limit
     *
     * @param array $creates Items to create
     * @param array $updates Items to update
     * @param array $deletes Item IDs to delete
     * @param int $max_per_batch Maximum items per batch
     * @return array Array of batch data chunks
     */
    private function chunk_batch_operations(array $creates, array $updates, array $deletes, int $max_per_batch = 100): array {
        $chunks = [];

        // Merge all items into a flat list with their operation type
        $all_items = [];
        foreach ($creates as $item) {
            $all_items[] = ['op' => 'create', 'data' => $item];
        }
        foreach ($updates as $item) {
            $all_items[] = ['op' => 'update', 'data' => $item];
        }
        foreach ($deletes as $item) {
            $all_items[] = ['op' => 'delete', 'data' => $item];
        }

        // Split into chunks of max_per_batch
        $item_chunks = array_chunk($all_items, $max_per_batch);

        foreach ($item_chunks as $chunk) {
            $batch = [];
            foreach ($chunk as $item) {
                $batch[$item['op']][] = $item['data'];
            }
            $chunks[] = $batch;
        }

        return $chunks ?: [];
    }

    /**
     * Log partial failures from a batch API response
     *
     * WooCommerce batch API can return 200 OK with individual item errors.
     * Each item in the response may have an 'error' key indicating failure.
     *
     * @param array $batch_result Batch API response
     * @param int $remote_parent_id Remote parent product ID
     * @param array $sent Batch that was sent, to name the variation that failed
     */
    private function log_batch_partial_failures(array $batch_result, int $remote_parent_id, array $sent = []): void {
        foreach (['create', 'update', 'delete'] as $operation) {
            if (empty($batch_result[$operation]) || !is_array($batch_result[$operation])) {
                continue;
            }

            foreach ($batch_result[$operation] as $index => $item) {
                if (!empty($item['error'])) {
                    $error_msg = $item['error']['message'] ?? 'Unknown error';
                    $error_code = $item['error']['code'] ?? 'unknown';
                    $sent_item = is_array($sent[$operation][$index] ?? null) ? $sent[$operation][$index] : [];
                    $sku = $item['sku'] ?? ($sent_item['sku'] ?? ($item['id'] ?? '?'));

                    $message = sprintf(
                        'Batch variation %s failed for parent %d (SKU/ID: %s): [%s] %s',
                        $operation,
                        $remote_parent_id,
                        $sku,
                        $error_code,
                        $error_msg
                    );
                    WC_Multi_Store_Logger::write($message, 'error');
                    $duplicate = self::duplicate_value_message($error_code, $item['error']['data'] ?? null, $sent_item, $remote_parent_id);
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Caught by the sync/queue handler, stored as text, escaped by the admin views.
                    throw new \RuntimeException($duplicate ?? $message);
                }
            }
        }
    }

    /**
     * Actionable message for a variation whose SKU or GTIN another product already uses on the
     * remote store, or null for any other error. Like the product messages it contains "is
     * already used by another product", so the queue does not retry it: the same batch cannot
     * succeed until somebody fixes the products on the remote store.
     *
     * @param mixed $data Error data of the batch item; WooCommerce puts the owner in resource_id
     * @param array $sent_item Variation data that was sent
     */
    private static function duplicate_value_message(string $error_code, mixed $data, array $sent_item, int $remote_parent_id): ?string {
        $fields = [
            'product_invalid_global_unique_id' => ['GTIN', 'global_unique_id', ' GTIN (UPC, EAN or ISBN)'],
            'product_invalid_sku' => ['SKU', 'sku', ''],
            'woocommerce_rest_product_sku_unique' => ['SKU', 'sku', ''],
        ];
        if (!isset($fields[$error_code])) {
            return null;
        }
        [$label, $key, $what] = $fields[$error_code];

        $own_id = (int) ($sent_item['id'] ?? 0);
        $owner_id = is_array($data) ? (int) ($data['resource_id'] ?? 0) : 0;
        if ($owner_id === $own_id) {
            $owner_id = 0;
        }
        $variation = ($sent_item['sku'] ?? '') !== ''
            ? sprintf('variation with SKU "%s"', $sent_item['sku'])
            : ($own_id > 0 ? sprintf('variation #%d', $own_id) : 'a variation');

        return sprintf(
            '%s is already used by another product on the remote store%s, so %s of remote product #%d could not be saved. Fix or remove the duplicate%s on the remote store.',
            (string) ($sent_item[$key] ?? '') !== '' ? sprintf('%s "%s"', $label, $sent_item[$key]) : 'The ' . $label,
            $owner_id > 0 ? sprintf(' (remote product or variation #%d)', $owner_id) : '',
            $variation,
            $remote_parent_id,
            $what
        );
    }
}
