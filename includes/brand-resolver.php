<?php
/**
 * Brand Resolver
 *
 * Turns a product's brands (WooCommerce 9.6 and later, taxonomy
 * product_brand) into the IDs of the same brands on a remote store, matched
 * by slug. A brand missing on the remote store is created there, with its
 * parent brands, when category auto-create is on; otherwise it is left out.
 *
 * @package WC_Multi_Store_Sync
 */

if (!defined('ABSPATH')) {
    exit;
}

class WC_Multi_Store_Brand_Resolver {

    public const TAXONOMY = 'product_brand';

    /** Brands asked for per page. */
    private const PAGE_SIZE = 100;

    /**
     * Brands of each remote store, keyed by store URL and then by slug.
     * Null when the remote store has no brands endpoint.
     *
     * @var array<string, array<string, int>|null>
     */
    private array $remote = [];

    /**
     * Build the brands field for one store.
     *
     * Returns null when brands are not sent: the main store has no brands,
     * the remote store does not support them, or none of the product's brands
     * could be matched there. A product without brands gets a
     * single brand with ID 0, which the remote store reads as "no brands"
     * (an empty list would leave the remote brands as they are).
     *
     * @return list<array{id: int}>|\WP_Error|null
     */
    public function resolve(WC_Multi_Store_API_Client $api, WC_Product $product, string $store_url, bool $auto_create): array|\WP_Error|null {
        if (!taxonomy_exists(self::TAXONOMY)) {
            return null;
        }

        $terms = wp_get_post_terms($product->get_id(), self::TAXONOMY);
        if (is_wp_error($terms)) {
            return $terms;
        }

        $remote = $this->remote_brands($api, $store_url);
        if (is_wp_error($remote) || $remote === null) {
            return $remote;
        }

        $brands = [];
        $missing = [];
        foreach ($terms as $term) {
            $id = $this->remote_id($api, $store_url, $term, $auto_create);
            if (is_wp_error($id)) {
                return $id;
            }
            if ($id === null) {
                $missing[] = $term->slug;
                continue;
            }
            $brands[$id] = ['id' => $id];
        }

        if (!empty($missing)) {
            WC_Multi_Store_Logger::write(sprintf(
                'Brands of %s not found on %s, left out: %s',
                $product->get_sku() !== '' ? $product->get_sku() : '#' . $product->get_id(),
                $store_url,
                implode(', ', $missing)
            ), 'debug');
        }

        if (empty($terms)) {
            return [['id' => 0]];
        }

        // None of the product's brands is on the remote store: leave the
        // remote brands alone rather than clear them.
        return !empty($brands) ? array_values($brands) : null;
    }

    /**
     * Remote ID of a local brand, creating it (and its parents) when allowed.
     */
    private function remote_id(WC_Multi_Store_API_Client $api, string $store_url, WP_Term $term, bool $auto_create, int $depth = 0): int|\WP_Error|null {
        $key = self::slug_key($term->slug);
        if (isset($this->remote[$store_url][$key])) {
            return $this->remote[$store_url][$key];
        }
        if (!$auto_create || $depth > 10) {
            return null;
        }

        $data = [
            'name' => $term->name,
            'slug' => $term->slug,
            'description' => $term->description,
        ];
        if ($term->parent) {
            $parent = get_term($term->parent, self::TAXONOMY);
            if ($parent instanceof WP_Term) {
                $parent_id = $this->remote_id($api, $store_url, $parent, $auto_create, $depth + 1);
                if (is_wp_error($parent_id)) {
                    return $parent_id;
                }
                if ($parent_id !== null) {
                    $data['parent'] = $parent_id;
                }
            }
        }

        $created = $api->post('products/brands', $data);
        if (is_wp_error($created)) {
            return new \WP_Error('brand_create_failed', sprintf('Could not create brand "%s": %s', $term->slug, $created->get_error_message()));
        }
        $id = filter_var($created['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            return new \WP_Error('brand_create_failed', sprintf('Creating brand "%s" returned no ID', $term->slug));
        }

        $this->remote[$store_url][$key] = $id;
        WC_Multi_Store_Logger::write(sprintf('Created brand "%s" on %s', $term->slug, $store_url), 'info');

        return $id;
    }

    /**
     * All brands of the remote store by slug, fetched once per run. Null when
     * the remote store has no brands (WooCommerce before 9.6).
     *
     * @return array<string, int>|\WP_Error|null
     */
    private function remote_brands(WC_Multi_Store_API_Client $api, string $store_url): array|\WP_Error|null {
        if (array_key_exists($store_url, $this->remote)) {
            return $this->remote[$store_url];
        }

        $brands = [];
        $page = 1;
        do {
            $response = $api->get('products/brands', ['per_page' => self::PAGE_SIZE, 'page' => $page++]);
            if (is_wp_error($response)) {
                $error = $response->get_error_data();
                if (is_array($error) && ((int) ($error['status'] ?? 0) === 404 || ($error['wc_code'] ?? '') === 'rest_no_route')) {
                    return $this->remote[$store_url] = null;
                }
                return new \WP_Error('remote_brands_failed', 'Could not load the remote store\'s brands: ' . $response->get_error_message());
            }
            if (!array_is_list($response)) {
                return new \WP_Error('remote_brands_failed', 'The remote store returned an invalid brand list');
            }
            foreach ($response as $item) {
                $id = is_array($item) ? filter_var($item['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
                if ($id !== false && isset($item['slug'])) {
                    $brands[self::slug_key((string) $item['slug'])] = $id;
                }
            }
        } while (count($response) === self::PAGE_SIZE);

        return $this->remote[$store_url] = $brands;
    }

    /**
     * Slugs of non-Latin names are stored percent-encoded; compare them decoded.
     */
    private static function slug_key(string $slug): string {
        return mb_strtolower(rawurldecode($slug));
    }
}
