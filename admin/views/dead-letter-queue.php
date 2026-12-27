<?php
/**
 * Dead Letter Queue Admin View
 *
 * @package WC_Multi_Store_Sync
 */

if (!defined('ABSPATH')) {
    exit;
}

$dlq_stats = WC_Multi_Store_Dead_Letter_Queue::get_stats();
$items = WC_Multi_Store_Dead_Letter_Queue::get_items(['limit' => 50, 'offset' => (WC_Multi_Store_Admin_List_Table::page_number() - 1) * 50]);
if (empty($items['results']) && $items['total'] > 0) {
    $items = WC_Multi_Store_Dead_Letter_Queue::get_items(['limit' => 50, 'offset' => (WC_Multi_Store_Admin_List_Table::page_number($items['total']) - 1) * 50]);
}
?>

<div class="wrap wc-mss-page">
    <h2><?php esc_html_e('Dead Letter Queue', 'multi-store-sync-for-woocommerce'); ?></h2>
    <p class="description"><?php esc_html_e('Items that have permanently failed after exhausting all retry attempts. Review errors, retry, or dismiss.', 'multi-store-sync-for-woocommerce'); ?></p>

    <!-- Statistics -->
    <div class="wc-mss-dashboard-grid">
        <div class="card wc-mss-card">
            <h3><?php esc_html_e('Statistics', 'multi-store-sync-for-woocommerce'); ?></h3>
            <table class="widefat striped">
                <tr>
                    <td><?php esc_html_e('Dead Items', 'multi-store-sync-for-woocommerce'); ?></td>
                    <td><strong><?php echo esc_html($dlq_stats['total_dead']); ?></strong></td>
                </tr>
                <tr>
                    <td><?php esc_html_e('Retried', 'multi-store-sync-for-woocommerce'); ?></td>
                    <td><strong><?php echo esc_html($dlq_stats['total_retried']); ?></strong></td>
                </tr>
                <tr>
                    <td><?php esc_html_e('Resolved', 'multi-store-sync-for-woocommerce'); ?></td>
                    <td><strong><?php echo esc_html($dlq_stats['total_resolved']); ?></strong></td>
                </tr>
                <?php if ($dlq_stats['oldest_item']): ?>
                <tr>
                    <td><?php esc_html_e('Oldest Failure', 'multi-store-sync-for-woocommerce'); ?></td>
                    <td><?php echo esc_html($dlq_stats['oldest_item']); ?></td>
                </tr>
                <?php endif; ?>
            </table>

            <?php if ($dlq_stats['total_dead'] > 0): ?>
            <div class="wc-mss-result">
                <button type="button" class="button" id="wc-mss-dlq-retry-all" data-confirm="<?php echo esc_attr__('Retry all failed items?', 'multi-store-sync-for-woocommerce'); ?>"><?php esc_html_e('Retry All', 'multi-store-sync-for-woocommerce'); ?></button>
                <button type="button" class="button button-link-delete" id="wc-mss-dlq-clear-all" data-confirm="<?php echo esc_attr__('Clear all dead letter items? This cannot be undone.', 'multi-store-sync-for-woocommerce'); ?>"><?php esc_html_e('Clear All', 'multi-store-sync-for-woocommerce'); ?></button>
            </div>
            <?php endif; ?>
        </div>

        <?php if (!empty($dlq_stats['by_error'])): ?>
        <div class="card wc-mss-card">
            <h3><?php esc_html_e('Top Errors', 'multi-store-sync-for-woocommerce'); ?></h3>
            <table class="widefat striped">
                <?php foreach (array_slice($dlq_stats['by_error'], 0, 5) as $error): ?>
                <tr>
                    <td class="wc-mss-error-details" title="<?php echo esc_attr($error['error_summary']); ?>">
                        <?php echo esc_html($error['error_summary']); ?>
                    </td>
                    <td><strong><?php echo esc_html($error['count']); ?></strong></td>
                </tr>
                <?php endforeach; ?>
            </table>
        </div>
        <?php endif; ?>
    </div>

    <!-- Product link audit: the admin counterpart of `wp mss audit-links`. -->
    <?php $wc_mss_link_stores = WC_Multi_Store_Settings::get_stores(); ?>
    <?php if (!empty($wc_mss_link_stores)): ?>
    <div class="card wc-mss-card" id="wc-mss-link-audit">
        <h3><?php esc_html_e('Product Links', 'multi-store-sync-for-woocommerce'); ?></h3>
        <p class="description"><?php esc_html_e('Checks which remote product each local product is linked to. A link is repaired when the SKU has exactly one exact match on the remote store, and removed when it points at the remote copy of another local product (for example after "Duplicate"); the next full sync then creates the product. Remote products are not changed. Fixed products leave the dead letter queue and are synced again.', 'multi-store-sync-for-woocommerce'); ?></p>
        <p>
            <label for="wc-mss-link-audit-store"><?php esc_html_e('Store', 'multi-store-sync-for-woocommerce'); ?></label>
            <select id="wc-mss-link-audit-store">
                <?php foreach (array_keys($wc_mss_link_stores) as $wc_mss_store_url): ?>
                <option value="<?php echo esc_attr($wc_mss_store_url); ?>"><?php echo esc_html(wp_parse_url($wc_mss_store_url, PHP_URL_HOST) ?: $wc_mss_store_url); ?></option>
                <?php endforeach; ?>
            </select>
            <label for="wc-mss-link-audit-scope"><?php esc_html_e('Products', 'multi-store-sync-for-woocommerce'); ?></label>
            <select id="wc-mss-link-audit-scope">
                <option value="dead_letter"><?php esc_html_e('In the dead letter queue', 'multi-store-sync-for-woocommerce'); ?></option>
                <option value="all"><?php esc_html_e('All linked products (slow: one or two API calls each)', 'multi-store-sync-for-woocommerce'); ?></option>
            </select>
        </p>
        <p>
            <button type="button" class="button" id="wc-mss-link-audit-check" data-repair="0"><?php esc_html_e('Check links', 'multi-store-sync-for-woocommerce'); ?></button>
            <button type="button" class="button button-primary" id="wc-mss-link-audit-repair" data-repair="1" data-confirm="<?php echo esc_attr__('Repair and remove the wrong product links for this store, and sync the fixed products again?', 'multi-store-sync-for-woocommerce'); ?>"><?php esc_html_e('Repair links', 'multi-store-sync-for-woocommerce'); ?></button>
            <span class="spinner"></span>
        </p>
        <p id="wc-mss-link-audit-summary" aria-live="polite"></p>
        <ul id="wc-mss-link-audit-results" class="wc-mss-link-audit-results"></ul>
    </div>
    <?php endif; ?>

    <!-- Items Table -->
    <?php if (!empty($items['results'])): ?>
            <form method="post">
            <?php
            // Row and bulk actions are verified against 'bulk-wc-mss-<type>' in
            // process_bulk_action(); emit the nonce here so the form works even
            // though the list table's bulk toolbar is not its only renderer.
            wp_nonce_field('bulk-wc-mss-dead-letter-queue');
            ?>
            <?php
            $list_table = new WC_Multi_Store_Admin_List_Table('dead-letter-queue', [
                'id' => __('ID', 'multi-store-sync-for-woocommerce'),
                'product' => __('Product', 'multi-store-sync-for-woocommerce'),
                'sku' => __('SKU', 'multi-store-sync-for-woocommerce'),
                'store' => __('Store', 'multi-store-sync-for-woocommerce'),
                'sync_type' => __('Type', 'multi-store-sync-for-woocommerce'),
                'attempts' => __('Attempts', 'multi-store-sync-for-woocommerce'),
                'error' => __('Error', 'multi-store-sync-for-woocommerce'),
                'failed' => __('Failed At', 'multi-store-sync-for-woocommerce'),
                'actions' => __('Actions', 'multi-store-sync-for-woocommerce'),
            ], $items['results'], static function (array $item): void {
                ?>
                <td><?php echo esc_html($item['id']); ?></td>
                <td>
                    <a href="<?php echo esc_url(get_edit_post_link($item['product_id'])); ?>">#<?php echo esc_html($item['product_id']); ?></a>
                </td>
                <td><?php echo esc_html($item['product_sku'] ?: '-'); ?></td>
                <td><?php echo esc_html(wp_parse_url($item['store_url'], PHP_URL_HOST) ?: $item['store_url']); ?></td>
                <td><?php echo esc_html($item['sync_type']); ?></td>
                <td><?php echo esc_html($item['attempts']); ?></td>
                <td class="wc-mss-error-details" title="<?php echo esc_attr($item['last_error']); ?>">
                    <?php echo esc_html($item['last_error'] ?: '-'); ?>
                </td>
                <td><?php echo esc_html($item['failed_at']); ?></td>
                <td>
                    <button type="submit" class="button button-small" name="wc_mss_row_action" value="retry:<?php echo esc_attr($item['id']); ?>"><?php esc_html_e('Retry', 'multi-store-sync-for-woocommerce'); ?></button>
                    <button type="submit" class="button button-small" name="wc_mss_row_action" value="dismiss:<?php echo esc_attr($item['id']); ?>"><?php esc_html_e('Dismiss', 'multi-store-sync-for-woocommerce'); ?></button>
                </td>
                <?php
            }, static fn(array $item): bool => true, $items['total']);
            $list_table->display();
            ?>
            </form>

    <?php else: ?>
    <div class="notice notice-info inline">
        <p><?php esc_html_e('No items in the dead letter queue. All syncs are processing successfully!', 'multi-store-sync-for-woocommerce'); ?></p>
    </div>
    <?php endif; ?>
</div>
