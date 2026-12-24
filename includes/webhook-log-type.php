<?php
/**
 * Webhook log type
 *
 * @package WC_Multi_Store_Sync
 */

if (!defined('ABSPATH')) {
    exit;
}

enum WC_Multi_Store_Webhook_Log_Type: string {
    case ORDER_RECEIVED = 'order_received';
    case STOCK_DEDUCTED = 'stock_deducted';
    case STOCK_SYNCED = 'stock_synced';
    case STOCK_SYNC_QUEUED = 'stock_sync_queued';
    case AUTH_FAILED = 'auth_failed';
    case VALIDATION_ERROR = 'validation_error';
    case PRODUCT_NOT_FOUND = 'product_not_found';
    case RATE_LIMITED = 'rate_limited';
    case APPROVAL_PENDING = 'approval_pending';
    case STOCK_RESTORED = 'stock_restored';

    /**
     * Human-readable label for this log type
     */
    public function label(): string {
        return match ($this) {
            self::ORDER_RECEIVED => __('Order received', 'multi-store-sync-for-woocommerce'),
            self::STOCK_DEDUCTED => __('Stock deducted', 'multi-store-sync-for-woocommerce'),
            self::STOCK_SYNCED => __('Stock synced', 'multi-store-sync-for-woocommerce'),
            self::STOCK_SYNC_QUEUED => __('Stock sync queued', 'multi-store-sync-for-woocommerce'),
            self::AUTH_FAILED => __('Auth failed', 'multi-store-sync-for-woocommerce'),
            self::VALIDATION_ERROR => __('Validation error', 'multi-store-sync-for-woocommerce'),
            self::PRODUCT_NOT_FOUND => __('Product not found', 'multi-store-sync-for-woocommerce'),
            self::RATE_LIMITED => __('Rate limited', 'multi-store-sync-for-woocommerce'),
            self::APPROVAL_PENDING => __('Waiting for approval', 'multi-store-sync-for-woocommerce'),
            self::STOCK_RESTORED => __('Stock returned', 'multi-store-sync-for-woocommerce'),
        };
    }
}
