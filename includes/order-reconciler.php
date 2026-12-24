<?php
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fixed plugin table name; every value uses a placeholder. Reconciliation must read live rows.
/**
 * Order reconciliation
 *
 * A webhook that a remote store stops sending, or a delivery that never
 * arrives, leaves an order that never touched the main store's stock, and
 * nothing says so. After every import of remote orders, this compares the
 * imported orders with what the webhook handled, and puts every order that
 * was missed on the Stock Approvals page.
 *
 * @package WC_Multi_Store_Sync
 */

if (!defined('ABSPATH')) {
    exit;
}

class WC_Multi_Store_Order_Reconciler {

    /** When reconciliation started; older orders were handled before it existed. */
    public const string SINCE_OPTION = 'wc_mss_reconcile_since';

    /** A webhook may still be on its way for an order imported this recently. */
    public const int SETTLE_SECONDS = 15 * MINUTE_IN_SECONDS;

    /** Orders whose import is older than this were already checked by earlier runs. */
    public const int LOOKBACK_SECONDS = 7 * DAY_IN_SECONDS;

    public const int BATCH = 1000;

    public function __construct() {
        add_action('wc_mss_remote_orders_synced', function (): void {
            $this->run();
        });
    }

    /**
     * Check the recently imported orders against what the webhook handled
     *
     * @return array{checked: int, deduct: int, restock: int}
     */
    public function run(): array {
        $result = ['checked' => 0, 'deduct' => 0, 'restock' => 0];
        $receiver = WC_MSS()->webhook_receiver;
        $settings = WC_Multi_Store_Settings::get_webhook_settings();
        if ($receiver === null || empty($settings['enabled'])) {
            return $result;
        }

        // Imported orders record their times in the site's time zone, so this does too.
        $now = strtotime(current_time('mysql') . ' UTC') ?: time();
        $since = get_option(self::SINCE_OPTION, '');
        if (!is_string($since) || $since === '') {
            // The first run only marks the start: earlier orders predate this check.
            update_option(self::SINCE_OPTION, gmdate('Y-m-d H:i:s', $now), false);
            return $result;
        }

        $statuses = array_values(array_filter(array_unique(array_merge(
            is_array($settings['trigger_statuses'] ?? null) ? $settings['trigger_statuses'] : ['processing', 'completed'],
            is_array($settings['restock_statuses'] ?? null) ? $settings['restock_statuses'] : WC_Multi_Store_Webhook_Receiver::DEFAULT_RESTOCK_STATUSES
        )), 'is_string'));
        if ($statuses === []) {
            return $result;
        }

        $from = max(strtotime($since . ' UTC') ?: 0, $now - self::LOOKBACK_SECONDS);
        // Remote order dates are in the remote store's time zone: allow a day either way.
        $created_from = (strtotime($since . ' UTC') ?: 0) - DAY_IN_SECONDS;

        global $wpdb;
        $table = $wpdb->prefix . WC_Multi_Store_Remote_Order_Table::ORDERS_TABLE;
        $placeholders = implode(', ', array_fill(0, count($statuses), '%s'));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT remote_order_id, remote_store_url, status, line_items FROM {$table}
             WHERE last_updated >= %s AND last_updated <= %s AND date_created >= %s AND status IN ({$placeholders})
             ORDER BY id ASC LIMIT %d",
            gmdate('Y-m-d H:i:s', $from),
            gmdate('Y-m-d H:i:s', $now - self::SETTLE_SECONDS),
            gmdate('Y-m-d H:i:s', $created_from),
            ...array_merge($statuses, [self::BATCH])
        ), ARRAY_A);

        $stores = WC_Multi_Store_Settings::get_active_stores();
        $active = array_map('untrailingslashit', array_map('strval', array_keys($stores)));
        foreach ((array) $rows as $row) {
            $store_url = untrailingslashit((string) $row['remote_store_url']);
            if (!in_array($store_url, $active, true)) {
                continue;
            }
            $result['checked']++;
            $kind = $receiver->reconcile_order($store_url, (int) $row['remote_order_id'], (string) $row['status'], self::line_items((string) $row['line_items']));
            if (isset($result[$kind])) {
                $result[$kind]++;
            }
        }

        if ($result['deduct'] + $result['restock'] > 0) {
            WC_Multi_Store_Logger::write(sprintf(
                'Order reconciliation: %d order(s) were not received through the webhook and %d return(s) were missed; they wait on the Stock Approvals page',
                $result['deduct'],
                $result['restock']
            ), 'warning');
        }

        return $result;
    }

    /**
     * The stored order lines, in the shape a webhook delivers them
     *
     * @return list<array{sku: string, quantity: int, name: string}>
     */
    private static function line_items(string $json): array {
        $items = [];
        foreach ((array) json_decode($json, true) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $items[] = [
                'sku' => is_scalar($item['product_sku'] ?? null) ? (string) $item['product_sku'] : '',
                'quantity' => is_numeric($item['quantity'] ?? null) ? (int) $item['quantity'] : 0,
                'name' => is_scalar($item['product_name'] ?? null) ? (string) $item['product_name'] : '',
            ];
        }
        return $items;
    }
}
