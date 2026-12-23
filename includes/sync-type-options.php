<?php
/**
 * Shared <option> renderer for the sync-type dropdowns repeated across
 * admin/views/settings.php and admin/views/weekly-verification.php.
 *
 * Each call site keeps its own label wording/order/extra options (they're
 * genuinely different per context — e.g. weekly-verification.php has an
 * extra "Use General Settings" choice) — this only removes the repeated
 * <option value="..." <?php selected(...); ?>>label</option> boilerplate.
 *
 * @package WC_Multi_Store_Sync
 */

// Exit if accessed directly
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Sync Type Options Class
 */
class WC_Multi_Store_Sync_Type_Options {

    /**
     * Render a list of <option> elements.
     *
     * @param array<string,string> $options  value => label, in caller-specified order.
     * @param string               $selected Currently selected value; pass '' to leave
     *                                        none pre-selected (browser defaults to the first option).
     */
    /**
     * Readable label for a stored sync type, for lists such as the queue
     * and sync history. Unknown values are shown as words.
     */
    public static function label(string $sync_type): string {
        $labels = [
            'full_product' => __('Full product', 'multi-store-sync-for-woocommerce'),
            'price_quantity_categories' => __('Price, quantity & categories', 'multi-store-sync-for-woocommerce'),
            'price_quantity' => __('Price & quantity', 'multi-store-sync-for-woocommerce'),
            'quantity' => __('Quantity', 'multi-store-sync-for-woocommerce'),
            'delete_product' => __('Delete product', 'multi-store-sync-for-woocommerce'),
            'delete_variation' => __('Delete variation', 'multi-store-sync-for-woocommerce'),
            'delete_orphan' => __('Delete orphan', 'multi-store-sync-for-woocommerce'),
            'restore_product' => __('Restore product', 'multi-store-sync-for-woocommerce'),
            'status_change' => __('Status change', 'multi-store-sync-for-woocommerce'),
            'stock_correction' => __('Stock correction', 'multi-store-sync-for-woocommerce'),
        ];

        return $labels[$sync_type] ?? self::humanize($sync_type);
    }

    /**
     * stock_change → "Stock change".
     */
    public static function humanize(string $value): string {
        return $value === '' ? '—' : ucfirst(str_replace(['_', '-'], ' ', $value));
    }

    public static function render(array $options, string $selected = ''): void {
        foreach ($options as $value => $label) {
            printf(
                '<option value="%s"%s>%s</option>',
                esc_attr($value),
                selected($selected, $value, false),
                esc_html($label)
            );
        }
    }
}
