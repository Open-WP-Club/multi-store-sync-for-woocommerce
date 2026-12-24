<?php
/**
 * Stock Approvals View
 *
 * Stock changes asked for by orders on remote stores. Those waiting for
 * approval can be approved or rejected; the rest are the record of what
 * was applied.
 *
 * @var WC_Multi_Store_Stock_Approvals $approvals
 * @var array $webhook_settings
 *
 * @package WC_Multi_Store_Sync
 */

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list filter.
$status_filter = isset($_GET['status']) && is_string($_GET['status']) ? sanitize_key(wp_unslash($_GET['status'])) : WC_Multi_Store_Stock_Approvals::STATUS_PENDING;
if ($status_filter !== 'all' && !in_array($status_filter, WC_Multi_Store_Stock_Approvals::STATUSES, true)) {
    $status_filter = WC_Multi_Store_Stock_Approvals::STATUS_PENDING;
}
$query_status = $status_filter === 'all' ? '' : $status_filter;
$total = $approvals->count($query_status);
$page_num = WC_Multi_Store_Admin_List_Table::page_number($total);
$rows = $approvals->get_list($query_status, 50, ($page_num - 1) * 50);

$status_labels = [
    WC_Multi_Store_Stock_Approvals::STATUS_PENDING => __('Waiting for approval', 'multi-store-sync-for-woocommerce'),
    WC_Multi_Store_Stock_Approvals::STATUS_PROCESSING => __('Processing', 'multi-store-sync-for-woocommerce'),
    WC_Multi_Store_Stock_Approvals::STATUS_APPLIED => __('Applied', 'multi-store-sync-for-woocommerce'),
    WC_Multi_Store_Stock_Approvals::STATUS_REJECTED => __('Rejected', 'multi-store-sync-for-woocommerce'),
    WC_Multi_Store_Stock_Approvals::STATUS_FAILED => __('Failed', 'multi-store-sync-for-woocommerce'),
];
$base_url = admin_url('admin.php?page=wc-settings&tab=multi_store_sync&section=stock-approvals');
$settings_url = admin_url('admin.php?page=wc-settings&tab=multi_store_sync&section=settings');
$mode_labels = [
    'auto' => __('automatic', 'multi-store-sync-for-woocommerce'),
    'manual' => __('waits for approval', 'multi-store-sync-for-woocommerce'),
    'off' => __('off', 'multi-store-sync-for-woocommerce'),
];
$actionable = static fn(array $row): bool => in_array($row['status'], [WC_Multi_Store_Stock_Approvals::STATUS_PENDING, WC_Multi_Store_Stock_Approvals::STATUS_FAILED], true);
?>
<div class="wrap wc-mss-stock-approvals wc-mss-page">
    <h1><?php esc_html_e('Stock Approvals', 'multi-store-sync-for-woocommerce'); ?></h1>

    <p class="description">
        <?php esc_html_e('Stock changes asked for by orders on remote stores: a deduction when an order is placed, a return when it is cancelled or refunded, in whole or in part. Approving applies the change to the main store and sends the new stock to every store. Rejecting leaves the stock as it is.', 'multi-store-sync-for-woocommerce'); ?>
    </p>
    <p>
        <?php
        printf(
            /* translators: 1: how new orders are handled, 2: how cancelled and refunded orders are handled. */
            esc_html__('New orders: %1$s. Cancelled and refunded orders: %2$s.', 'multi-store-sync-for-woocommerce'),
            '<strong>' . esc_html($mode_labels[WC_Multi_Store_Webhook_Receiver::deduction_mode($webhook_settings)]) . '</strong>',
            '<strong>' . esc_html($mode_labels[WC_Multi_Store_Webhook_Receiver::restock_mode($webhook_settings)]) . '</strong>'
        );
        ?>
        <a href="<?php echo esc_url($settings_url); ?>"><?php esc_html_e('Change', 'multi-store-sync-for-woocommerce'); ?></a>
    </p>

    <?php
    // Stores whose last health check found their order webhook broken.
    foreach (WC_Multi_Store_Settings::get_active_stores() as $webhook_store_url => $webhook_store) {
        $webhook_check = $webhook_store['health_status']['checks']['order_webhook'] ?? null;
        if (!is_array($webhook_check) || ($webhook_check['status'] ?? 'pass') === 'pass') {
            continue;
        }
        printf(
            '<div class="notice notice-warning inline"><p><strong>%1$s</strong> %2$s</p></div>',
            esc_html((string) $webhook_store_url),
            esc_html((string) ($webhook_check['message'] ?? ''))
        );
    }
    ?>

    <ul class="subsubsub">
        <?php
        $filters = [WC_Multi_Store_Stock_Approvals::STATUS_PENDING => $status_labels[WC_Multi_Store_Stock_Approvals::STATUS_PENDING]]
            + [WC_Multi_Store_Stock_Approvals::STATUS_FAILED => $status_labels[WC_Multi_Store_Stock_Approvals::STATUS_FAILED]]
            + ['all' => __('All', 'multi-store-sync-for-woocommerce')];
        $links = [];
        foreach ($filters as $key => $label) {
            $count = $approvals->count($key === 'all' ? '' : $key);
            $links[] = sprintf(
                '<li><a href="%1$s"%2$s>%3$s <span class="count">(%4$d)</span></a>',
                esc_url(add_query_arg('status', $key, $base_url)),
                $status_filter === $key ? ' class="current" aria-current="page"' : '',
                esc_html($label),
                $count
            );
        }
        echo wp_kses_post(implode(' |</li>', $links) . '</li>');
        ?>
    </ul>
    <br class="clear">

    <?php if ($rows === []): ?>
        <div class="notice notice-info inline">
            <p>
                <?php
                echo $status_filter === WC_Multi_Store_Stock_Approvals::STATUS_PENDING
                    ? esc_html__('Nothing is waiting for approval.', 'multi-store-sync-for-woocommerce')
                    : esc_html__('No stock changes found.', 'multi-store-sync-for-woocommerce');
                ?>
            </p>
        </div>
    <?php else: ?>
        <form method="post">
            <?php
            wp_nonce_field('bulk-wc-mss-stock-approvals');
            $render_row = static function (array $row) use ($status_labels, $actionable): void {
                $is_return = in_array($row['action'], WC_Multi_Store_Stock_Approvals::RETURN_ACTIONS, true);
                $is_edit = in_array($row['action'], [WC_Multi_Store_Stock_Approvals::ACTION_EDIT_DEDUCT, WC_Multi_Store_Stock_Approvals::ACTION_EDIT_RESTOCK], true);
                ?>
                <td><small><?php echo esc_html(get_date_from_gmt((string) $row['created_at'], 'Y-m-d H:i')); ?></small></td>
                <td><span title="<?php echo esc_attr($row['store_url']); ?>"><?php echo esc_html((string) (wp_parse_url($row['store_url'], PHP_URL_HOST) ?: $row['store_url'])); ?></span></td>
                <td>#<?php echo esc_html((string) $row['remote_order_id']); ?><br><small><?php echo esc_html((string) $row['order_status']); ?></small></td>
                <td>
                    <?php
                    echo $is_return
                        ? esc_html__('Return to stock (+)', 'multi-store-sync-for-woocommerce')
                        : esc_html__('Deduct from stock (−)', 'multi-store-sync-for-woocommerce');
                    if ($is_edit) {
                        echo '<br><small>' . esc_html__('Order edited', 'multi-store-sync-for-woocommerce') . '</small>';
                    } elseif (!empty($row['refund_id'])) {
                        /* translators: %d: refund ID on the remote store. */
                        echo '<br><small>' . esc_html(sprintf(__('Partial refund #%d', 'multi-store-sync-for-woocommerce'), (int) $row['refund_id'])) . '</small>';
                    }
                    ?>
                </td>
                <td>
                    <?php foreach ($row['lines'] as $line): ?>
                        <?php
                        $product_id = (int) ($line['product_id'] ?? 0);
                        $label = (string) ($line['sku'] ?? '') !== '' ? (string) $line['sku'] : __('(no SKU)', 'multi-store-sync-for-woocommerce');
                        ?>
                        <div>
                            <?php if ($product_id > 0): ?>
                                <a href="<?php echo esc_url((string) get_edit_post_link($product_id)); ?>"><code><?php echo esc_html($label); ?></code></a>
                            <?php else: ?>
                                <code><?php echo esc_html($label); ?></code>
                                <small><?php esc_html_e('not found in the main store', 'multi-store-sync-for-woocommerce'); ?></small>
                            <?php endif; ?>
                            &times; <?php echo esc_html((string) (int) ($line['quantity'] ?? 0)); ?>
                            <?php if (!empty($line['name'])): ?>
                                <small><?php echo esc_html((string) $line['name']); ?></small>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </td>
                <td>
                    <strong><?php echo esc_html($status_labels[$row['status']] ?? (string) $row['status']); ?></strong>
                    <?php if (!empty($row['note'])): ?>
                        <br><small class="wc-mss-error-details"><?php echo esc_html((string) $row['note']); ?></small>
                    <?php endif; ?>
                    <?php if (!empty($row['message'])): ?>
                        <br><small><?php echo esc_html((string) $row['message']); ?></small>
                    <?php endif; ?>
                </td>
                <td>
                    <?php if ($actionable($row)): ?>
                        <button type="submit" name="wc_mss_row_action" value="approve:<?php echo esc_attr((string) $row['id']); ?>" class="button button-small button-primary">
                            <?php esc_html_e('Approve', 'multi-store-sync-for-woocommerce'); ?>
                        </button>
                        <button type="submit" name="wc_mss_row_action" value="reject:<?php echo esc_attr((string) $row['id']); ?>" class="button button-small">
                            <?php esc_html_e('Reject', 'multi-store-sync-for-woocommerce'); ?>
                        </button>
                    <?php endif; ?>
                </td>
                <?php
            };
            $list_table = new WC_Multi_Store_Admin_List_Table('stock-approvals', [
                'created' => __('Received', 'multi-store-sync-for-woocommerce'),
                'store' => __('Store', 'multi-store-sync-for-woocommerce'),
                'order' => __('Order', 'multi-store-sync-for-woocommerce'),
                'change' => __('Change', 'multi-store-sync-for-woocommerce'),
                'products' => __('Products', 'multi-store-sync-for-woocommerce'),
                'status' => __('Status', 'multi-store-sync-for-woocommerce'),
                'actions' => __('Actions', 'multi-store-sync-for-woocommerce'),
            ], $rows, $render_row, $actionable, $total);
            $list_table->display();
            ?>
        </form>
    <?php endif; ?>
</div>
