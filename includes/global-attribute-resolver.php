<?php
/**
 * Global Attribute Resolver
 *
 * The REST API saves an attribute sent without an ID as a custom attribute
 * of the product, even when a global attribute of the same name exists. This
 * class gives each global attribute in a payload the ID of the matching
 * global attribute on the remote store, creating it there when it is missing.
 *
 * The extractor marks global attributes with the HINT key (their local
 * taxonomy, e.g. pa_color). The hint never reaches the remote store.
 *
 * @package WC_Multi_Store_Sync
 */

if (!defined('ABSPATH')) {
    exit;
}

class WC_Multi_Store_Global_Attribute_Resolver {

    /** Payload key that carries the local taxonomy of a global attribute. */
    public const HINT = '_taxonomy';

    /** Attributes asked for per page. */
    private const PAGE_SIZE = 100;

    /**
     * Global attributes of each remote store, keyed by store URL.
     *
     * @var array<string, list<array<string, mixed>>>
     */
    private array $remote = [];

    /**
     * Remote attribute ID found for each local taxonomy and name, keyed by
     * store URL. Null means none: the attribute is sent as a custom one.
     * Kept for the whole run, so a product and its variations always agree.
     *
     * @var array<string, array<string, int|null>>
     */
    private array $resolved = [];

    /**
     * Remove the hints from attributes, for payloads that are not sent.
     *
     * @param array<string, mixed> $data Product or variation data
     * @return array<string, mixed>
     */
    public static function strip_hints(array $data): array {
        foreach (['attributes', 'default_attributes'] as $field) {
            if (!isset($data[$field]) || !is_array($data[$field])) {
                continue;
            }
            foreach ($data[$field] as $index => $attribute) {
                if (is_array($attribute)) {
                    unset($data[$field][$index][self::HINT]);
                }
            }
        }

        return $data;
    }

    /**
     * Give the global attributes of a product or variation payload their
     * remote IDs, and remove the hints.
     *
     * @param array<string, mixed> $data Product or variation data
     * @return array<string, mixed>|\WP_Error
     */
    public function resolve(WC_Multi_Store_API_Client $api, string $store_url, array $data): array|\WP_Error {
        foreach (['attributes', 'default_attributes'] as $field) {
            if (!isset($data[$field]) || !is_array($data[$field])) {
                continue;
            }
            foreach ($data[$field] as $index => $attribute) {
                if (!is_array($attribute) || empty($attribute[self::HINT])) {
                    continue;
                }
                $remote_id = $this->remote_id($api, $store_url, (string) $attribute[self::HINT], (string) ($attribute['name'] ?? ''));
                if (is_wp_error($remote_id)) {
                    return $remote_id;
                }
                if ($remote_id !== null) {
                    $data[$field][$index]['id'] = $remote_id;
                }
            }
        }

        return self::strip_hints($data);
    }

    /**
     * ID of the remote global attribute for a local taxonomy.
     *
     * An attribute renamed by the per-store attribute mapping is matched by
     * its new name, and is sent as a custom attribute when the remote store
     * has no global attribute of that name. Otherwise it is matched by slug
     * and created on the remote store when missing.
     */
    private function remote_id(WC_Multi_Store_API_Client $api, string $store_url, string $taxonomy, string $name): int|\WP_Error|null {
        $key = $taxonomy . "\0" . $name;
        if (array_key_exists($key, $this->resolved[$store_url] ?? [])) {
            return $this->resolved[$store_url][$key];
        }

        $remote = $this->remote_attributes($api, $store_url);
        if (is_wp_error($remote)) {
            return $remote;
        }

        $slug = wc_attribute_taxonomy_slug($taxonomy);
        if ($name !== '' && $name !== wc_attribute_label($taxonomy)) {
            $id = $this->find($remote, fn(array $item): bool => mb_strtolower((string) ($item['name'] ?? '')) === mb_strtolower($name));
        } else {
            $id = $this->find($remote, fn(array $item): bool => wc_attribute_taxonomy_slug((string) ($item['slug'] ?? '')) === $slug)
                ?? $this->create($api, $store_url, $slug, $name);
        }

        $this->resolved[$store_url][$key] = $id;

        return $id;
    }

    /**
     * @param list<array<string, mixed>> $remote
     */
    private function find(array $remote, callable $matches): ?int {
        foreach ($remote as $item) {
            $id = filter_var($item['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id !== false && $matches($item)) {
                return $id;
            }
        }

        return null;
    }

    /**
     * Create a global attribute on the remote store like the local one.
     * On failure the attribute is sent as a custom one, as before.
     */
    private function create(WC_Multi_Store_API_Client $api, string $store_url, string $slug, string $name): ?int {
        $data = ['name' => $name !== '' ? $name : $slug, 'slug' => $slug];
        foreach (wc_get_attribute_taxonomies() as $local) {
            if (($local->attribute_name ?? '') === $slug) {
                $data = [
                    'name' => $local->attribute_label,
                    'slug' => $slug,
                    'type' => $local->attribute_type,
                    'order_by' => $local->attribute_orderby,
                    'has_archives' => (bool) $local->attribute_public,
                ];
                break;
            }
        }

        $created = $api->post('products/attributes', $data);
        $id = is_wp_error($created) ? false : filter_var($created['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            WC_Multi_Store_Logger::write(sprintf(
                'Could not create global attribute "%s" on %s, sent as a custom attribute: %s',
                $slug,
                $store_url,
                is_wp_error($created) ? $created->get_error_message() : 'no attribute ID returned'
            ), 'warning');
            return null;
        }

        $this->remote[$store_url][] = $created;
        WC_Multi_Store_Logger::write(sprintf('Created global attribute "%s" on %s', $slug, $store_url), 'info');

        return $id;
    }

    /**
     * All global attributes of the remote store, fetched once per run.
     *
     * @return list<array<string, mixed>>|\WP_Error
     */
    private function remote_attributes(WC_Multi_Store_API_Client $api, string $store_url): array|\WP_Error {
        if (isset($this->remote[$store_url])) {
            return $this->remote[$store_url];
        }

        $attributes = [];
        $page = 1;
        do {
            $response = $api->get('products/attributes', ['per_page' => self::PAGE_SIZE, 'page' => $page++]);
            if (is_wp_error($response)) {
                return new \WP_Error('remote_attributes_failed', 'Could not load the remote store\'s global attributes: ' . $response->get_error_message());
            }
            if (!array_is_list($response)) {
                return new \WP_Error('remote_attributes_failed', 'The remote store returned an invalid attribute list');
            }
            foreach ($response as $item) {
                if (is_array($item)) {
                    $attributes[] = $item;
                }
            }
        } while (count($response) === self::PAGE_SIZE);

        return $this->remote[$store_url] = $attributes;
    }
}
