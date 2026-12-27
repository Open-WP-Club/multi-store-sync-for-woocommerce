<?php
/**
 * WooCommerce Multi-Store Sync Previewer
 *
 * Handles dry-run / preview mode for sync operations
 * Shows what will change before actually executing the sync
 *
 * @package WC_Multi_Store_Sync
 */

// Exit if accessed directly
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Sync Previewer Class
 */
class WC_Multi_Store_Sync_Previewer {

    /**
     * API Client instance
     *
     * @var WC_Multi_Store_API_Client|null
     */
    private ?WC_Multi_Store_API_Client $api_client;

    /**
     * Constructor
     *
     * @param WC_Multi_Store_API_Client|null $api_client API client instance
     */
    public function __construct(?WC_Multi_Store_API_Client $api_client = null) {
        $this->api_client = $api_client;
    }

    /**
     * Preview product sync
     *
     * @param int $product_id Local product ID
     * @param array $stores Array of store configurations
     * @param string $sync_type Sync type: full_product|price_quantity_categories|price_quantity|quantity
     * @return array Preview results with before/after comparisons
     */
    public function preview_product_sync(int $product_id, array $stores, string $sync_type = 'full_product'): array {
        $product = wc_get_product($product_id);

        if (!$product) {
            return [
                'success' => false,
                'message' => __('Product not found', 'multi-store-sync-for-woocommerce'),
            ];
        }

        $previews = [];

        foreach ($stores as $store_url => $store_config) {
            // Skip if store is not active
            if (isset($store_config['status']) && $store_config['status'] !== 'active') {
                continue;
            }

            $preview = $this->preview_product_to_store($product, $store_url, $store_config, $sync_type);
            $previews[$store_url] = $preview;
        }

        return [
            'success' => true,
            'previews' => $previews,
            'product_id' => $product_id,
            'product_name' => $product->get_name(),
            'product_sku' => $product->get_sku(),
            'sync_type' => $sync_type,
        ];
    }

    /**
     * Preview product sync to a single store
     *
     * @param WC_Product $product Product object
     * @param string $store_url Store URL
     * @param array $store_config Store configuration
     * @param string $sync_type Sync type
     * @return array Preview data with before/after comparison
     */
    private function preview_product_to_store(WC_Product $product, string $store_url, array $store_config, string $sync_type): array {
        // Initialize API client for this store
        $settings = get_option('wc_multi_store_sync_settings', []);
        $api = $this->api_client ?? WC_Multi_Store_API_Client::for_store($store_url, $store_config);

        // Get current state from remote store
        $remote_product = (new WC_Multi_Store_Remote_Product_Manager())->find_remote_product(
            $api, $product, $settings['match_products_by'] ?? 'sku', $store_url, fresh: true, persist: false
        );
        // A link to another product's remote copy is dropped by the real sync,
        // which then creates this product: preview it the same way.
        if (is_wp_error($remote_product) && $remote_product->get_error_code() === 'remote_link_borrowed') {
            $remote_product = null;
        }
        if (is_wp_error($remote_product)) {
            return [
                'success' => false,
                'store_url' => $store_url,
                'message' => $remote_product->get_error_message(),
            ];
        }

        // Build data that would be synced
        $sync_data = $this->build_sync_data($product, $sync_type, $store_config);

        // Compare before and after
        $changes = $this->compare_data($remote_product, $sync_data, $sync_type);

        return [
            'success' => true,
            'store_url' => $store_url,
            'store_name' => $store_config['name'] ?? $store_url,
            'remote_exists' => $remote_product !== null,
            'remote_product_id' => $remote_product ? $remote_product['id'] : null,
            'action' => $remote_product ? 'update' : 'create',
            'before' => $remote_product,
            'after' => $sync_data,
            'changes' => $changes,
            'has_changes' => !empty($changes),
            'conflicts' => $this->detect_conflicts($remote_product, $sync_data),
        ];
    }

    /**
     * Build the base sync payload with the same pricing and stock rules.
     */
    private function build_sync_data(WC_Product $product, string $sync_type, array $store_config): array {
        if (!in_array($sync_type, ['full_product', 'price_quantity_categories', 'price_quantity', 'quantity'], true)) {
            return [];
        }

        $product_data = (new WC_Multi_Store_Product_Extractor(cache_taxonomy_terms: false))->build_product_data($product, $sync_type);
        $product_data = (new WC_Multi_Store_Product_Transformer())->apply_price_and_stock_rules($product_data, $product, $store_config);
        unset($product_data['downloads']);
        return WC_Multi_Store_Global_Attribute_Resolver::strip_hints($product_data);
    }

    /**
     * Compare data to detect changes
     *
     * @param array|null $before Remote product data (before)
     * @param array $after Sync data (after)
     * @param string $sync_type Sync type
     * @return array Array of changes
     */
    private function compare_data(?array $before, array $after, string $sync_type): array {
        $changes = [];

        if (!$before) {
            // New product - all fields are "changes"
            foreach ($after as $key => $value) {
                $changes[$key] = [
                    'before' => null,
                    'after' => $value,
                    'type' => 'new',
                ];
            }
            return $changes;
        }

        // Compare fields
        foreach ($after as $key => $new_value) {
            $old_value = $before[$key] ?? null;

            // Normalize values for comparison
            $old_normalized = $this->normalize_value($old_value);
            $new_normalized = $this->normalize_value($new_value);

            if ($old_normalized !== $new_normalized) {
                $changes[$key] = [
                    'before' => $old_value,
                    'after' => $new_value,
                    'type' => 'modified',
                ];
            }
        }

        return $changes;
    }

    /**
     * Normalize value for comparison
     *
     * @param mixed $value Value to normalize
     * @return mixed Normalized value
     */
    private function normalize_value(mixed $value): mixed {
        if (is_numeric($value)) {
            return (float) $value;
        }
        if (is_string($value)) {
            return trim($value);
        }
        return $value;
    }

    /**
     * Detect potential conflicts
     *
     * @param array|null $remote_product Remote product data
     * @param array $sync_data Sync data
     * @return array Array of conflicts
     */
    private function detect_conflicts(?array $remote_product, array $sync_data): array {
        $conflicts = [];

        if (!$remote_product) {
            return $conflicts;
        }

        // Check for potential conflicts
        // Example: Remote stock is higher than what we're trying to sync
        if (isset($sync_data['stock_quantity']) && isset($remote_product['stock_quantity'])) {
            if ($remote_product['stock_quantity'] > $sync_data['stock_quantity']) {
                $conflicts[] = [
                    'field' => 'stock_quantity',
                    'type' => 'warning',
                    'message' => sprintf(
                        /* translators: 1: remote stock quantity, 2: local stock quantity. */
                        __('Remote stock (%1$d) is higher than local stock (%2$d). Syncing will reduce remote stock.', 'multi-store-sync-for-woocommerce'),
                        $remote_product['stock_quantity'],
                        $sync_data['stock_quantity']
                    ),
                ];
            }
        }

        // Check for price conflicts
        if (isset($sync_data['regular_price']) && isset($remote_product['regular_price'])) {
            $price_diff_percent = abs(($remote_product['regular_price'] - $sync_data['regular_price']) / $remote_product['regular_price'] * 100);
            if ($price_diff_percent > 20) { // 20% difference threshold
                $conflicts[] = [
                    'field' => 'regular_price',
                    'type' => 'warning',
                    'message' => sprintf(
                        /* translators: 1: remote price, 2: local price, 3: percentage difference. */
                        __('Price difference is significant: Remote: %1$s, Local: %2$s (%3$d%% change)', 'multi-store-sync-for-woocommerce'),
                        wc_price($remote_product['regular_price']),
                        wc_price($sync_data['regular_price']),
                        round($price_diff_percent)
                    ),
                ];
            }
        }

        return $conflicts;
    }

    /**
     * Format preview for display
     *
     * @param array $preview Preview data
     * @return string HTML formatted preview
     */
    public function format_preview_html(array $preview): string {
        if (!$preview['success']) {
            return '<div class="wc-mss-preview-error">' . esc_html($preview['message']) . '</div>';
        }

        $html = '<div class="wc-mss-preview">';
        /* translators: %s: store name. */
        $html .= '<h3>' . sprintf(__('Preview: %s', 'multi-store-sync-for-woocommerce'), esc_html($preview['store_name'])) . '</h3>';

        // Action
        $html .= '<p><strong>' . __('Action:', 'multi-store-sync-for-woocommerce') . '</strong> ';
        $html .= $preview['action'] === 'create' ? __('Create new product', 'multi-store-sync-for-woocommerce') : __('Update existing product', 'multi-store-sync-for-woocommerce');
        $html .= '</p>';

        // Conflicts
        if (!empty($preview['conflicts'])) {
            $html .= '<div class="wc-mss-preview-conflicts">';
            $html .= '<h4>' . __('⚠️ Warnings:', 'multi-store-sync-for-woocommerce') . '</h4>';
            foreach ($preview['conflicts'] as $conflict) {
                $html .= '<div class="wc-mss-conflict wc-mss-conflict-' . esc_attr($conflict['type']) . '">';
                $html .= esc_html($conflict['message']);
                $html .= '</div>';
            }
            $html .= '</div>';
        }

        // Changes
        if (!empty($preview['changes'])) {
            $html .= '<div class="wc-mss-preview-changes">';
            $html .= '<h4>' . __('Changes:', 'multi-store-sync-for-woocommerce') . '</h4>';
            $html .= '<table class="wc-mss-preview-table">';
            $html .= '<thead><tr><th>' . __('Field', 'multi-store-sync-for-woocommerce') . '</th><th>' . __('Before', 'multi-store-sync-for-woocommerce') . '</th><th>' . __('After', 'multi-store-sync-for-woocommerce') . '</th></tr></thead>';
            $html .= '<tbody>';

            foreach ($preview['changes'] as $field => $change) {
                $html .= '<tr>';
                $html .= '<td><strong>' . esc_html($this->format_field_name($field)) . '</strong></td>';
                $html .= '<td>' . esc_html($this->format_field_value($field, $change['before'])) . '</td>';
                $html .= '<td>' . esc_html($this->format_field_value($field, $change['after'])) . '</td>';
                $html .= '</tr>';
            }

            $html .= '</tbody></table>';
            $html .= '</div>';
        } else {
            $html .= '<p class="wc-mss-no-changes">' . __('No changes detected.', 'multi-store-sync-for-woocommerce') . '</p>';
        }

        $html .= '</div>';

        return $html;
    }

    /**
     * Format field name for display
     *
     * @param string $field Field name
     * @return string Formatted field name
     */
    private function format_field_name(string $field): string {
        $names = [
            'name' => __('Name', 'multi-store-sync-for-woocommerce'),
            'regular_price' => __('Regular Price', 'multi-store-sync-for-woocommerce'),
            'sale_price' => __('Sale Price', 'multi-store-sync-for-woocommerce'),
            'stock_quantity' => __('Stock Quantity', 'multi-store-sync-for-woocommerce'),
            'stock_status' => __('Stock Status', 'multi-store-sync-for-woocommerce'),
            'sku' => __('SKU', 'multi-store-sync-for-woocommerce'),
            'description' => __('Description', 'multi-store-sync-for-woocommerce'),
            'short_description' => __('Short Description', 'multi-store-sync-for-woocommerce'),
        ];

        return $names[$field] ?? ucwords(str_replace('_', ' ', $field));
    }

    /**
     * Format field value for display
     *
     * @param string $field Field name
     * @param mixed $value Field value
     * @return string Formatted value
     */
    private function format_field_value(string $field, mixed $value): string {
        if ($value === null || $value === '') {
            return __('(empty)', 'multi-store-sync-for-woocommerce');
        }

        if (in_array($field, ['regular_price', 'sale_price'])) {
            return wc_price($value);
        }

        if (is_bool($value)) {
            return $value ? __('Yes', 'multi-store-sync-for-woocommerce') : __('No', 'multi-store-sync-for-woocommerce');
        }

        if (is_array($value)) {
            return array_filter($value, 'is_array')
                ? (string) wp_json_encode($value)
                : implode(', ', $value);
        }

        // Truncate long text
        if (strlen($value) > 100) {
            return substr($value, 0, 100) . '...';
        }

        return (string) $value;
    }
}
