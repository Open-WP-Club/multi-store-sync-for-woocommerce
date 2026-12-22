<?php

use Brain\Monkey\Functions;

class CliAuditLinksTest extends WC_Multi_Store_TestCase
{
    public function test_audit_is_read_only_until_repair_is_requested(): void
    {
        $store = 'https://store.example';
        $metaKey = '_mss_remote_id_' . md5($store);
        $meta = '100';
        $writes = [];
        WP_CLI::$logged = [];
        WC_Multi_Store_Settings::clear_static_cache();
        Functions\when('get_option')->alias(fn($key, $default = false) => match ($key) {
            'wc_multi_store_sync_stores' => [$store => ['status' => 'active', 'consumer_key' => 'ck', 'consumer_secret' => 'cs']],
            'wc_multi_store_sync_settings' => ['auth_method' => 'query_string'],
            default => $default,
        });
        Functions\when('get_post_meta')->alias(fn($id, $key) => $key === $metaKey ? $meta : '');
        Functions\when('update_post_meta')->alias(function ($id, $key, $value) use (&$writes, &$meta) {
            $writes[] = [$id, $key, $value];
            $meta = (string) $value;
            return true;
        });
        Functions\when('get_transient')->justReturn(false);
        Functions\when('set_transient')->justReturn(true);
        Functions\when('update_option')->justReturn(true);
        Functions\when('current_time')->justReturn('2024-01-15 12:00:00');
        Functions\when('delete_transient')->justReturn(true);
        Functions\when('get_post_type')->justReturn('product');
        Functions\when('wp_parse_args')->alias(fn($a, $b) => array_merge($b, (array) $a));
        Functions\when('add_query_arg')->alias(fn($args, $url) => $url . '?' . http_build_query($args));
        Functions\when('trailingslashit')->alias(fn($url) => rtrim($url, '/') . '/');
        Functions\when('wp_remote_retrieve_response_code')->alias(fn($r) => $r['response']['code']);
        Functions\when('wp_remote_retrieve_body')->alias(fn($r) => $r['body']);
        Functions\when('wp_remote_retrieve_headers')->justReturn(new ArrayObject());
        Functions\when('wp_remote_get')->alias(fn($url) => [
            'response' => ['code' => 200],
            'body' => json_encode(str_contains($url, '/products/100?')
                ? ['id' => 100, 'sku' => 'OTHER']
                : [['id' => 200, 'sku' => 'SKU-A']]),
        ]);
        $product = Mockery::mock('WC_Product');
        $product->shouldReceive('get_id')->andReturn(1);
        $product->shouldReceive('get_sku')->andReturn('SKU-A');
        $product->shouldReceive('get_slug')->andReturn('product');
        Functions\when('wc_get_product')->justReturn($product);

        WP_Query::$resultsQueue = [[1]];
        (new WC_Multi_Store_CLI_Commands())->audit_links([], ['store' => $store]);
        $this->assertSame([], $writes);
        $this->assertStringContainsString('stored 100, exact SKU match 200', WP_CLI::$logged[0][1]);

        WP_Query::$resultsQueue = [[1]];
        (new WC_Multi_Store_CLI_Commands())->audit_links([], ['store' => $store, 'repair' => true]);
        $this->assertSame([[1, $metaKey, 200]], $writes);
        WP_Query::$resultsQueue = null;
    }
}
