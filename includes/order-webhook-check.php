<?php
/**
 * Order webhook check
 *
 * WooCommerce disables a webhook by itself after repeated failed deliveries,
 * and from then on a remote store's orders silently stop changing the main
 * store's stock. The daily store health check reads each remote store's
 * webhooks and reports when none is sending orders here, when it is paused
 * or disabled, or when it only sends new orders.
 *
 * @package WC_Multi_Store_Sync
 */

if (!defined('ABSPATH')) {
    exit;
}

class WC_Multi_Store_Order_Webhook_Check {

    private const string ROUTE = 'wc-multi-store-sync/v1/webhook/order';

    /**
     * Read a remote store's webhooks and judge the one that sends orders here
     *
     * @return array{status: string, message: string}
     */
    public static function check(WC_Multi_Store_API_Client $api, string $store_url): array {
        $webhooks = $api->get('webhooks', ['per_page' => 100]);
        if (is_wp_error($webhooks)) {
            return [
                'status' => 'warning',
                'message' => sprintf(
                    /* translators: %s: error from the remote store. */
                    __('The order webhook could not be checked: %s', 'multi-store-sync-for-woocommerce'),
                    $webhooks->get_error_message()
                ),
            ];
        }
        return self::evaluate($webhooks, $store_url, WC_Multi_Store_Webhook_Receiver::get_webhook_url($store_url));
    }

    /**
     * @param array<mixed> $webhooks The remote store's webhooks, as its REST API lists them
     * @param string $expected_url The delivery URL this store should use
     * @return array{status: string, message: string} status is pass, warning or fail
     */
    public static function evaluate(array $webhooks, string $store_url, string $expected_url): array {
        $host = strtolower((string) wp_parse_url($expected_url, PHP_URL_HOST));
        $ours = [];
        foreach ($webhooks as $webhook) {
            $delivery = is_array($webhook) && is_string($webhook['delivery_url'] ?? null) ? $webhook['delivery_url'] : '';
            if ($delivery === '' || strtolower((string) wp_parse_url($delivery, PHP_URL_HOST)) !== $host
                || !str_contains(rawurldecode($delivery), self::ROUTE)) {
                continue;
            }
            $ours[] = $webhook;
        }

        if ($ours === []) {
            return [
                'status' => 'fail',
                'message' => __('No webhook on this store sends its orders to the main store, so its orders do not change stock. Add one under WooCommerce → Settings → Advanced → Webhooks with the topic "Order updated".', 'multi-store-sync-for-woocommerce'),
            ];
        }

        $for_this_store = array_values(array_filter($ours, static fn(array $webhook): bool => self::names_store((string) $webhook['delivery_url'], $store_url)));
        if ($for_this_store === []) {
            return [
                'status' => 'fail',
                'message' => __('This store\'s order webhook uses the delivery URL of another store, so the main store rejects its orders. Copy the delivery URL for this store from Order-Based Stock Sync.', 'multi-store-sync-for-woocommerce'),
            ];
        }

        $active = array_values(array_filter($for_this_store, static fn(array $webhook): bool => ($webhook['status'] ?? '') === 'active'));
        if ($active === []) {
            $status = (string) ($for_this_store[0]['status'] ?? '');
            return [
                'status' => 'fail',
                'message' => $status === 'disabled'
                    ? __('WooCommerce disabled this store\'s order webhook after repeated failed deliveries, so its orders no longer change stock. Set the webhook\'s status back to Active; orders missed meanwhile appear on the Stock Approvals page after the next order import.', 'multi-store-sync-for-woocommerce')
                    : __('This store\'s order webhook is paused, so its orders do not change stock. Set its status to Active.', 'multi-store-sync-for-woocommerce'),
            ];
        }

        foreach ($active as $webhook) {
            if (($webhook['topic'] ?? '') === 'order.updated') {
                return ['status' => 'pass', 'message' => __('Order webhook active (Order updated)', 'multi-store-sync-for-woocommerce')];
            }
        }
        return [
            'status' => 'warning',
            'message' => __('This store\'s order webhook only sends new orders, so cancellations and refunds do not return stock. Change its topic to "Order updated".', 'multi-store-sync-for-woocommerce'),
        ];
    }

    private static function names_store(string $delivery_url, string $store_url): bool {
        $query = (string) wp_parse_url($delivery_url, PHP_URL_QUERY);
        parse_str($query, $params);
        $named = is_string($params['store_url'] ?? null) ? $params['store_url'] : '';
        // The URL is encoded once more than parse_str() undoes.
        $named = rawurldecode($named);
        return untrailingslashit($named) === untrailingslashit($store_url);
    }
}
