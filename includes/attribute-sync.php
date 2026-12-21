<?php
/**
 * Attribute Sync
 * Synchronizes global product attributes (e.g. Color, Size) and their terms
 * to remote stores.
 *
 * Distinct from WC_Multi_Store_Attribute_Remapper, which only renames
 * attribute/term names in the product payload at sync time — it never
 * creates or updates the attribute/term definitions themselves on the
 * remote store.
 *
 * @package WC_Multi_Store_Sync
 */

if (!defined('ABSPATH')) {
    exit;
}

class WC_Multi_Store_Attribute_Sync {
    use WC_Multi_Store_Ajax_Auth_Guard;
    use WC_Multi_Store_Async_Sync;

    const LOG_CHANNEL = 'attributes';

    const CACHE_PREFIX = 'wc_mss_attribute_';
    const CACHE_TTL = HOUR_IN_SECONDS;

    const ASYNC_SYNC_ATTRIBUTE_HOOK = 'wc_mss_sync_attribute_async';
    const ASYNC_DELETE_ATTRIBUTE_HOOK = 'wc_mss_delete_attribute_async';
    const ASYNC_SYNC_TERM_HOOK = 'wc_mss_sync_attribute_term_async';
    const ASYNC_DELETE_TERM_HOOK = 'wc_mss_delete_attribute_term_async';

    public function __construct() {
        // Keep queued callbacks registered so disabled features can exit cleanly.
        add_action(self::ASYNC_SYNC_ATTRIBUTE_HOOK, $this->sync_attribute_by_id(...), 10, 3);
        add_action(self::ASYNC_DELETE_ATTRIBUTE_HOOK, $this->delete_attribute_by_slug(...), 10, 3);
        add_action(self::ASYNC_SYNC_TERM_HOOK, $this->sync_term_by_id(...), 10, 4);
        add_action(self::ASYNC_DELETE_TERM_HOOK, $this->delete_term_by_slug(...), 10, 4);

        $settings = self::get_settings();
        if (empty($settings['enabled'])) {
            return;
        }

        add_action('woocommerce_attribute_added', $this->on_attribute_saved(...), 10, 1);
        add_action('woocommerce_attribute_updated', $this->on_attribute_saved(...), 10, 1);
        add_action('woocommerce_attribute_deleted', $this->on_attribute_deleted(...), 10, 2);

        // Generic WP taxonomy-term hooks — fire for every taxonomy, so
        // filtered down to attribute taxonomies (pa_*) in the handlers.
        add_action('created_term', $this->on_term_saved(...), 10, 3);
        add_action('edited_term', $this->on_term_saved(...), 10, 3);
        add_action('delete_term', $this->on_term_deleted(...), 10, 4);
    }

    private function is_attribute_taxonomy(string $taxonomy): bool {
        return str_starts_with($taxonomy, 'pa_');
    }

    /**
     * When a global attribute is created or updated. Renaming an attribute
     * (slug change) isn't specially handled — like coupon codes elsewhere in
     * this plugin, the remote lookup is always by current slug, so a rename
     * creates a new remote attribute rather than renaming the existing one.
     */
    public function on_attribute_saved(int $attribute_id): void {
        if (!WC_Multi_Store_Settings::get('enabled')) {
            return;
        }

        $this->schedule_async(self::ASYNC_SYNC_ATTRIBUTE_HOOK, [$attribute_id]);
    }

    public function on_attribute_deleted(int $attribute_id, string $attribute_name): void {
        if (!WC_Multi_Store_Settings::get('enabled')) {
            return;
        }

        $this->schedule_async(self::ASYNC_DELETE_ATTRIBUTE_HOOK, [$attribute_name]);
    }

    public function on_term_saved(int $term_id, int $tt_id, string $taxonomy): void {
        if (!$this->is_attribute_taxonomy($taxonomy) || !WC_Multi_Store_Settings::get('enabled')) {
            return;
        }

        $this->schedule_async(self::ASYNC_SYNC_TERM_HOOK, [$term_id, $taxonomy]);
    }

    /**
     * $deleted_term is the WP_Term snapshot WordPress passes just before
     * removal — needed because by the time the async job runs, get_term()
     * would return null.
     */
    public function on_term_deleted(int $term_id, int $tt_id, string $taxonomy, mixed $deleted_term): void {
        if (!$this->is_attribute_taxonomy($taxonomy) || !WC_Multi_Store_Settings::get('enabled')) {
            return;
        }

        if (!$deleted_term instanceof \WP_Term) {
            return;
        }

        $this->schedule_async(self::ASYNC_DELETE_TERM_HOOK, [$deleted_term->slug, $taxonomy]);
    }

    /**
     * Action Scheduler callback for on_attribute_saved().
     */
    public function sync_attribute_by_id(int $attribute_id, int $attempt = 0, ?array $store_urls = null): void {
        if (!WC_Multi_Store_Settings::get('enabled') || empty(self::get_settings()['enabled'])) {
            return;
        }
        $attribute = $this->get_local_attribute($attribute_id);
        if (!$attribute) {
            return;
        }

        $this->finish_async($this->sync_attribute_to_all_stores($attribute, $store_urls), self::ASYNC_SYNC_ATTRIBUTE_HOOK, [$attribute_id], $attempt);
    }

    /**
     * Action Scheduler callback for on_attribute_deleted().
     */
    public function delete_attribute_by_slug(string $slug, int $attempt = 0, ?array $store_urls = null): void {
        if (!WC_Multi_Store_Settings::get('enabled') || empty(self::get_settings()['enabled'])) {
            return;
        }
        $stores = self::get_sync_stores($store_urls);
        $results = [];

        foreach ($stores as $store) {
            $client = self::get_api_client($store);
            $remote = $this->find_remote_attribute($client, $slug, true);
            if (is_wp_error($remote)) {
                self::sync_log(sprintf('Attribute "%s" delete skipped on %s: lookup failed: %s', $slug, $store['store_url'], $remote->get_error_message()), 'error');
                $results[$store['store_url']] = false;
            } elseif ($remote) {
                $response = $client->delete('products/attributes/' . $remote['id'], ['force' => true]);
                $this->forget_remote_attributes($client);
                $results[$store['store_url']] = !is_wp_error($response);
                if (is_wp_error($response)) {
                    self::sync_log(sprintf('Failed to delete attribute "%s" from %s: %s', $slug, $store['store_url'], $response->get_error_message()), 'error');
                } else {
                    self::sync_log(sprintf('Attribute "%s" deleted from %s', $slug, $store['store_url']));
                }
            }
        }
        $this->finish_async($results, self::ASYNC_DELETE_ATTRIBUTE_HOOK, [$slug], $attempt);
    }

    /**
     * Action Scheduler callback for on_term_saved().
     */
    public function sync_term_by_id(int $term_id, string $taxonomy, int $attempt = 0, ?array $store_urls = null): void {
        if (!WC_Multi_Store_Settings::get('enabled') || empty(self::get_settings()['enabled'])) {
            return;
        }
        $term = get_term($term_id, $taxonomy);
        if (!$term instanceof \WP_Term) {
            return;
        }

        $this->finish_async($this->sync_term_to_all_stores($term, wc_attribute_taxonomy_slug($taxonomy), $store_urls), self::ASYNC_SYNC_TERM_HOOK, [$term_id, $taxonomy], $attempt);
    }

    /**
     * Action Scheduler callback for on_term_deleted().
     */
    public function delete_term_by_slug(string $slug, string $taxonomy, int $attempt = 0, ?array $store_urls = null): void {
        if (!WC_Multi_Store_Settings::get('enabled') || empty(self::get_settings()['enabled'])) {
            return;
        }
        $attribute_slug = wc_attribute_taxonomy_slug($taxonomy);
        $stores = self::get_sync_stores($store_urls);
        $results = [];

        foreach ($stores as $store) {
            $client = self::get_api_client($store);
            $remote_attribute = $this->find_remote_attribute($client, $attribute_slug);
            if (is_wp_error($remote_attribute)) {
                self::sync_log(sprintf('Term "%s" delete skipped on %s: attribute lookup failed: %s', $slug, $store['store_url'], $remote_attribute->get_error_message()), 'error');
                $results[$store['store_url']] = false;
                continue;
            }
            if (!$remote_attribute) {
                continue;
            }

            $remote_term = $this->find_remote_term($client, (int) $remote_attribute['id'], $slug);
            if (is_wp_error($remote_term)) {
                $this->forget_remote_attributes($client);
                self::sync_log(sprintf('Term "%s" delete skipped on %s: term lookup failed: %s', $slug, $store['store_url'], $remote_term->get_error_message()), 'error');
                $results[$store['store_url']] = false;
            } elseif ($remote_term) {
                $response = $client->delete('products/attributes/' . $remote_attribute['id'] . '/terms/' . $remote_term['id'], ['force' => true]);
                $results[$store['store_url']] = !is_wp_error($response);
                if (is_wp_error($response)) {
                    $this->forget_remote_attributes($client);
                    self::sync_log(sprintf('Failed to delete term "%s" from %s: %s', $slug, $store['store_url'], $response->get_error_message()), 'error');
                } else {
                    self::sync_log(sprintf('Term "%s" deleted from %s', $slug, $store['store_url']));
                }
            }
        }
        $this->finish_async($results, self::ASYNC_DELETE_TERM_HOOK, [$slug, $taxonomy], $attempt);
    }

    /**
     * Extract attribute data for the WooCommerce REST API
     */
    public function extract_attribute_data(object $attribute): array {
        return [
            'name' => $attribute->attribute_label,
            'slug' => $attribute->attribute_name,
            'type' => $attribute->attribute_type,
            'order_by' => $attribute->attribute_orderby,
            'has_archives' => (bool) $attribute->attribute_public,
        ];
    }

    /**
     * Sync a global attribute to all active remote stores
     */
    public function sync_attribute_to_all_stores(object $attribute, ?array $store_urls = null): array {
        $data = $this->extract_attribute_data($attribute);
        $stores = self::get_sync_stores($store_urls);
        $results = [];

        foreach ($stores as $store) {
            $client = self::get_api_client($store);
            $results[$store['store_url']] = $this->sync_attribute_to_store($client, $data);
        }

        return $results;
    }

    /**
     * Sync a global attribute to a specific remote store
     */
    public function sync_attribute_to_store(WC_Multi_Store_API_Client $client, array $data): bool {
        $existing = $this->find_remote_attribute($client, $data['slug'], true);
        if (is_wp_error($existing)) {
            self::sync_log($existing->get_error_message(), 'error');
            return false;
        }
        $response = $existing
            ? $client->put('products/attributes/' . $existing['id'], $data)
            : $client->post('products/attributes', $data);
        $this->forget_remote_attributes($client);

        if (is_wp_error($response)) {
            self::sync_log(sprintf(
                'Failed to sync attribute "%s": %s',
                $data['slug'],
                $response->get_error_message()
            ), 'error');
            return false;
        }

        return true;
    }

    /**
     * Extract term data for the WooCommerce REST API
     */
    public function extract_term_data(\WP_Term $term): array {
        return [
            'name' => $term->name,
            'slug' => $term->slug,
            'description' => $term->description,
        ];
    }

    /**
     * Sync an attribute term to all active remote stores
     */
    public function sync_term_to_all_stores(\WP_Term $term, string $attribute_slug, ?array $store_urls = null): array {
        $data = $this->extract_term_data($term);
        $stores = self::get_sync_stores($store_urls);
        $results = [];

        foreach ($stores as $store) {
            $client = self::get_api_client($store);
            $results[$store['store_url']] = $this->sync_term_to_store($client, $attribute_slug, $data);
        }

        return $results;
    }

    /**
     * Sync an attribute term to a specific remote store. The parent
     * attribute must already exist there (resolved by slug) — if it
     * doesn't, the attribute sync hook will create it on its own next save,
     * and this term will follow on its own next save too.
     */
    public function sync_term_to_store(WC_Multi_Store_API_Client $client, string $attribute_slug, array $data): bool {
        $remote_attribute = $this->find_remote_attribute($client, $attribute_slug);
        if (is_wp_error($remote_attribute) || !$remote_attribute) {
            self::sync_log(sprintf(
                'Skipped term sync: attribute "%s" not found remotely',
                $attribute_slug
            ), 'warning');
            return false;
        }

        $endpoint = 'products/attributes/' . $remote_attribute['id'] . '/terms';
        $existing = $this->find_remote_term($client, (int) $remote_attribute['id'], $data['slug']);
        if (is_wp_error($existing)) {
            $this->forget_remote_attributes($client);
            self::sync_log($existing->get_error_message(), 'error');
            return false;
        }
        $response = $existing
            ? $client->put($endpoint . '/' . $existing['id'], $data)
            : $client->post($endpoint, $data);

        if (is_wp_error($response)) {
            $this->forget_remote_attributes($client);
            self::sync_log(sprintf(
                'Failed to sync attribute term "%s": %s',
                $data['slug'],
                $response->get_error_message()
            ), 'error');
            return false;
        }

        return true;
    }

    /**
     * Find a remote global attribute by slug. The attributes list endpoint
     * has no slug filter, so unlike find_remote_term() this fetches the
     * (typically small) full list and matches client-side.
     *
     * The list is cached per store. Only a hit is trusted: a miss refetches, so a
     * stale list can't cause a duplicate. $fresh skips the cache (attribute writes).
     */
    private function find_remote_attribute(WC_Multi_Store_API_Client $client, string $slug, bool $fresh = false): array|\WP_Error|null {
        $wanted = wc_attribute_taxonomy_slug($slug);
        $cache_key = self::CACHE_PREFIX . md5($client->get_store_url());
        $match = static function (array $attributes) use ($wanted): ?array {
            foreach ($attributes as $attribute) {
                if (wc_attribute_taxonomy_slug($attribute['slug'] ?? '') === $wanted) {
                    return $attribute;
                }
            }
            return null;
        };

        $cached = $fresh ? false : get_transient($cache_key);
        if (is_array($cached) && ($found = $match($cached))) {
            return $found;
        }

        $attributes = [];
        $page = 1;
        // Walk every page: a store with more than 100 attributes would otherwise report an
        // existing one as missing and get a duplicate on the next sync.
        do {
            $response = $client->get('products/attributes', ['per_page' => 100, 'page' => $page++]);
            if (is_wp_error($response)) {
                return $response;
            }
            array_push($attributes, ...$response);
        } while (count($response) === 100);
        set_transient($cache_key, $attributes, self::CACHE_TTL);

        return $match($attributes);
    }

    private function forget_remote_attributes(WC_Multi_Store_API_Client $client): void {
        delete_transient(self::CACHE_PREFIX . md5($client->get_store_url()));
    }

    private function find_remote_term(WC_Multi_Store_API_Client $client, int $remote_attribute_id, string $slug): array|\WP_Error|null {
        $response = $client->get('products/attributes/' . $remote_attribute_id . '/terms', ['slug' => $slug, 'per_page' => 1]);
        if (is_wp_error($response)) {
            return $response;
        }

        return $response[0] ?? null;
    }

    private function get_local_attribute(int $attribute_id): ?object {
        foreach (wc_get_attribute_taxonomies() as $attribute) {
            if ((int) $attribute->attribute_id === $attribute_id) {
                return $attribute;
            }
        }

        return null;
    }

    /**
     * Get attribute sync settings
     */
    public static function get_settings(): array {
        return get_option('wc_mss_attribute_sync_settings', [
            'enabled' => false,
        ]);
    }

    /**
     * AJAX handler: Toggle attribute sync on/off
     */
    public static function ajax_toggle(): void {
        self::toggle_option_feature(
            'wc_mss_attribute_sync_settings',
            self::get_settings(),
            __('Attribute sync enabled', 'multi-store-sync-for-woocommerce'),
            __('Attribute sync disabled', 'multi-store-sync-for-woocommerce')
        );
    }
}
