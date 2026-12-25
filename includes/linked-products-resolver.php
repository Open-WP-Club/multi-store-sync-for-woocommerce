<?php
/**
 * Linked Products Resolver
 *
 * Turns a product's upsells, cross-sells and grouped products into the IDs
 * of the same products on a remote store. Products are matched by SKU only:
 * local IDs mean nothing on another store. A linked product without an SKU,
 * or with no exact, unique SKU match on the remote store, is left out.
 *
 * @package WC_Multi_Store_Sync
 */

if (!defined('ABSPATH')) {
    exit;
}

class WC_Multi_Store_Linked_Products_Resolver {

    /**
     * SKUs looked up per request. A page holds up to 100 products, which
     * leaves room for SKUs that more than one remote product shares.
     */
    private const LOOKUP_CHUNK = 50;

    /** Products asked for per request. */
    private const PAGE_SIZE = 100;

    /**
     * Remote IDs already found in this request, keyed by store URL and SKU.
     * Only matches are kept: a product missing now may be created by a later
     * sync in the same run.
     *
     * @var array<string, array<string, int>>
     */
    private array $resolved = [];

    /**
     * Build the linked product fields for one store.
     *
     * Returns upsell_ids and cross_sell_ids, and grouped_products for a
     * grouped product. Returns a WP_Error when the remote store could not be
     * asked: the caller then leaves the remote links as they are instead of
     * clearing them.
     *
     * @return array<string, list<int>>|\WP_Error
     */
    public function resolve(WC_Multi_Store_API_Client $api, WC_Product $product, string $store_url): array|\WP_Error {
        $groups = [
            'upsell_ids' => $product->get_upsell_ids('edit'),
            'cross_sell_ids' => $product->get_cross_sell_ids('edit'),
        ];
        if ($product->is_type('grouped')) {
            $groups['grouped_products'] = $product->get_children();
        }

        $skus_by_group = [];
        $all_skus = [];
        foreach ($groups as $field => $ids) {
            $skus_by_group[$field] = [];
            foreach (array_unique(array_map('intval', (array) $ids)) as $id) {
                $sku = $this->local_sku($id);
                if ($sku === '') {
                    continue;
                }
                $skus_by_group[$field][] = $sku;
                $all_skus[$sku] = true;
            }
        }

        $lookup = $this->lookup_remote_ids($api, array_map('strval', array_keys($all_skus)), $store_url);
        if (is_wp_error($lookup)) {
            return $lookup;
        }

        $result = [];
        $missing = [];
        foreach ($skus_by_group as $field => $skus) {
            $result[$field] = [];
            foreach ($skus as $sku) {
                if (isset($lookup[$sku])) {
                    $result[$field][] = $lookup[$sku];
                } else {
                    $missing[$sku] = true;
                }
            }
        }

        if (!empty($missing)) {
            WC_Multi_Store_Logger::write(sprintf(
                'Linked products of %s not found on %s by SKU, left out: %s',
                $product->get_sku() !== '' ? $product->get_sku() : '#' . $product->get_id(),
                $store_url,
                implode(', ', array_keys($missing))
            ), 'debug');
        }

        return $result;
    }

    /**
     * SKU of a local product, or an empty string when it has none or is gone.
     */
    private function local_sku(int $product_id): string {
        if ($product_id <= 0) {
            return '';
        }
        $linked = wc_get_product($product_id);
        if (!$linked instanceof WC_Product) {
            return '';
        }

        return (string) $linked->get_sku();
    }

    /**
     * Find the remote product ID of each SKU.
     *
     * @param list<string> $skus
     * @return array<string, int>|\WP_Error Remote IDs keyed by SKU; SKUs without a match are absent
     */
    private function lookup_remote_ids(WC_Multi_Store_API_Client $api, array $skus, string $store_url): array|\WP_Error {
        $known = $this->resolved[$store_url] ?? [];
        $pending = array_values(array_filter($skus, static fn(string $sku): bool => !isset($known[$sku])));

        // The REST API splits the sku parameter on commas, so an SKU that
        // contains one is looked up on its own.
        $plain = array_values(array_filter($pending, static fn(string $sku): bool => !str_contains($sku, ',')));
        $queries = array_chunk($plain, self::LOOKUP_CHUNK);
        foreach (array_diff($pending, $plain) as $sku) {
            $queries[] = [$sku];
        }

        foreach ($queries as $query) {
            $found = $this->query_remote($api, $query);
            if (is_wp_error($found)) {
                return $found;
            }
            $known = $found + $known;
        }
        $this->resolved[$store_url] = $known;

        $ids = [];
        foreach ($skus as $sku) {
            if (isset($known[$sku])) {
                $ids[$sku] = $known[$sku];
            }
        }

        return $ids;
    }

    /**
     * Ask the remote store for products with these SKUs.
     *
     * Only an exact SKU match counts, and an SKU found on more than one remote
     * product is treated as missing rather than guessing between them.
     *
     * @param list<string> $skus
     * @return array<string, int>|\WP_Error
     */
    private function query_remote(WC_Multi_Store_API_Client $api, array $skus): array|\WP_Error {
        $products = $api->get_products(implode(',', $skus), 'sku', ['per_page' => self::PAGE_SIZE]);
        if (is_wp_error($products)) {
            return $products;
        }
        if (!array_is_list($products)) {
            return new \WP_Error('invalid_product_response', 'Remote SKU lookup returned an invalid product list');
        }

        $wanted = array_flip($skus);
        $matches = [];
        foreach ($products as $item) {
            if (!is_array($item)) {
                continue;
            }
            $sku = $item['sku'] ?? null;
            $id = filter_var($item['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!is_string($sku) || !isset($wanted[$sku]) || $id === false) {
                continue;
            }
            $matches[$sku][] = $id;
        }

        $ids = [];
        foreach ($matches as $sku => $found) {
            if (count(array_unique($found)) === 1) {
                $ids[$sku] = $found[0];
            }
        }

        return $ids;
    }
}
