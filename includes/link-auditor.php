<?php
/**
 * Product Link Auditor
 *
 * Checks the stored local↔remote product links of one store and, when asked,
 * repairs them. Shared by `wp mss audit-links` and the "Check product links"
 * tool on the Dead Letter Queue screen.
 *
 * @package WC_Multi_Store_Sync
 */

if (!defined('ABSPATH')) {
    exit;
}

class WC_Multi_Store_Link_Auditor {

    /** Products checked per admin request: each costs one or two API calls. */
    const int BATCH_SIZE = 20;

    private WC_Multi_Store_Remote_Product_Manager $manager;

    public function __construct(private WC_Multi_Store_API_Client $client, private string $store_url) {
        $this->manager = new WC_Multi_Store_Remote_Product_Manager();
    }

    /**
     * Next product IDs to check, in ascending order, after $after_id.
     *
     * Paging by ID, not by page number, so links removed during a repair run
     * do not make the run skip products.
     *
     * @param string $store_url Store URL
     * @param int $after_id Last product ID already checked
     * @param int $limit Maximum IDs to return
     * @param bool $dead_letter_only Only products with open dead-letter entries for this store
     * @return list<int>
     */
    public static function next_product_ids(string $store_url, int $after_id, int $limit, bool $dead_letter_only = false): array {
        global $wpdb;

        if ($dead_letter_only) {
            $table = $wpdb->prefix . WC_Multi_Store_Dead_Letter_Queue::TABLE_NAME;
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name is the trusted WordPress prefix plus a fixed plugin suffix; all values are prepared.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Dead-letter state uses a custom table and must be current.
            $ids = $wpdb->get_col($wpdb->prepare(
                "SELECT DISTINCT product_id FROM {$table} WHERE status = 'dead' AND store_url = %s AND product_id > %d ORDER BY product_id ASC LIMIT %d",
                $store_url,
                $after_id,
                $limit
            ));
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Operator-started audit pages through linked products by ID; results must reflect links removed earlier in the same run.
            $ids = $wpdb->get_col($wpdb->prepare(
                "SELECT pm.post_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND p.post_type = 'product' AND pm.post_id > %d ORDER BY pm.post_id ASC LIMIT %d",
                '_mss_remote_id_' . md5($store_url),
                $after_id,
                $limit
            ));
        }

        return array_values(array_map('intval', (array) $ids));
    }

    /**
     * Check one product's stored link and, with $repair, fix it.
     *
     * Statuses: ok, unlinked (no stored link; nothing to check), review (needs
     * a person), repair (exact SKU match elsewhere), remove (link points at
     * another product's copy), repaired, removed.
     *
     * @param int $product_id Local product ID
     * @param bool $repair Save fixes; read-only otherwise
     * @return array{status: string, message: string, sku: string}
     */
    public function audit_product(int $product_id, bool $repair): array {
        $product = wc_get_product($product_id);
        $old_id = WC_Multi_Store_Remote_Product_Manager::get_stored_remote_id($product_id, $this->store_url);
        if (!$product || !$old_id) {
            return ['status' => 'unlinked', 'message' => sprintf('Product #%d: no stored link.', $product_id), 'sku' => ''];
        }
        $sku = $product->get_sku();
        if ($sku === '') {
            return ['status' => 'review', 'message' => sprintf('Product #%d: empty SKU; review manually.', $product_id), 'sku' => ''];
        }

        // No metadata or cache mutations during inspection.
        $remote = $this->manager->find_remote_product($this->client, $product, 'sku', $this->store_url, true, false);

        if (is_wp_error($remote) && $remote->get_error_code() === 'remote_link_borrowed') {
            $data = (array) $remote->get_error_data();
            if (!$repair) {
                return ['status' => 'remove', 'message' => sprintf('Product #%d (%s): %s Repair removes the link; the next full sync creates the product.', $product_id, $sku, $remote->get_error_message()), 'sku' => $sku];
            }
            if (WC_Multi_Store_Remote_Product_Manager::get_stored_remote_id($product_id, $this->store_url) !== $old_id) {
                return ['status' => 'review', 'message' => sprintf('Product #%d (%s): link changed concurrently; skipped.', $product_id, $sku), 'sku' => $sku];
            }
            WC_Multi_Store_Remote_Product_Manager::unlink_borrowed($product, $this->store_url, $old_id, (string) ($data['remote_sku'] ?? ''), (int) ($data['owner_id'] ?? 0));
            return ['status' => 'removed', 'message' => sprintf('Product #%d (%s): removed link to remote ID %d (product of local #%d).', $product_id, $sku, $old_id, (int) ($data['owner_id'] ?? 0)), 'sku' => $sku];
        }
        if (is_wp_error($remote) || !$remote) {
            return ['status' => 'review', 'message' => sprintf('Product #%d (%s): %s', $product_id, $sku, is_wp_error($remote) ? $remote->get_error_message() : 'No exact remote SKU match.'), 'sku' => $sku];
        }

        $new_id = (int) $remote['id'];
        if ($new_id === $old_id) {
            return ['status' => 'ok', 'message' => '', 'sku' => $sku];
        }
        if (!$repair) {
            return ['status' => 'repair', 'message' => sprintf('Product #%d (%s): stored %d, exact SKU match %d', $product_id, $sku, $old_id, $new_id), 'sku' => $sku];
        }
        if (WC_Multi_Store_Remote_Product_Manager::get_stored_remote_id($product_id, $this->store_url) !== $old_id) {
            return ['status' => 'review', 'message' => sprintf('Product #%d (%s): stored %d, exact SKU match %d (link changed concurrently; skipped)', $product_id, $sku, $old_id, $new_id), 'sku' => $sku];
        }
        WC_Multi_Store_Remote_Product_Manager::save_remote_product_id($product_id, $this->store_url, $new_id);
        if (WC_Multi_Store_Remote_Product_Manager::get_stored_remote_id($product_id, $this->store_url) !== $new_id) {
            return ['status' => 'review', 'message' => sprintf('Product #%d: failed to save repaired link.', $product_id), 'sku' => $sku];
        }
        WC_Multi_Store_Cache_Manager::delete_remote_product($this->store_url, $sku, 'sku');
        return ['status' => 'repaired', 'message' => sprintf('Repaired product #%d (%s): %d -> %d', $product_id, $sku, $old_id, $new_id), 'sku' => $sku];
    }

    /**
     * Send this store's dead-letter entries of a product back to the queue.
     *
     * @param int $product_id Local product ID
     * @return int Entries re-queued
     */
    public function retry_dead_letters(int $product_id): int {
        $items = WC_Multi_Store_Dead_Letter_Queue::get_items(['product_id' => $product_id, 'limit' => 100]);
        $count = 0;
        foreach ($items['results'] as $item) {
            if (($item['store_url'] ?? '') === $this->store_url && WC_Multi_Store_Dead_Letter_Queue::retry_item((int) $item['id'])) {
                $count++;
            }
        }
        return $count;
    }
}
