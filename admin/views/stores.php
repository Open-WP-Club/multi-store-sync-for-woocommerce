<?php
/**
 * Stores Management View
 *
 * @package WC_Multi_Store_Sync
 */

// Exit if accessed directly
if (!defined('ABSPATH')) {
    exit;
}

// Get categories and tags once for reuse
$categories = get_terms([
    'taxonomy' => 'product_cat',
    'hide_empty' => false,
    'orderby' => 'name',
]);

$tags = get_terms([
    'taxonomy' => 'product_tag',
    'hide_empty' => false,
    'orderby' => 'name',
]);

// Get total product count
$total_products = wp_count_posts('product')->publish;

// Read-only GET route selectors; form submissions are nonce-checked in the settings dispatcher.
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only edit-form selector.
$editing_store_url = isset($_GET['edit_store']) ? sanitize_text_field(wp_unslash($_GET['edit_store'])) : '';
$editing_store = $editing_store_url && isset($stores[$editing_store_url]) ? $stores[$editing_store_url] : null;
?>

<div class="wrap wc-mss-stores wc-mss-page">
    <h1 class="wp-heading-inline"><?php esc_html_e('Manage Stores', 'multi-store-sync-for-woocommerce'); ?></h1>
    <?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only add-form selector. ?>
    <?php if (!$editing_store && !isset($_GET['add_new'])): ?>
    <a href="<?php echo esc_url(add_query_arg('add_new', '1')); ?>" class="page-title-action"><?php esc_html_e('Add New Store', 'multi-store-sync-for-woocommerce'); ?></a>
    <?php endif; ?>
    <hr class="wp-header-end">

    <?php settings_errors('wc_mss_stores'); ?>

    <?php if ($editing_store): ?>
    <!-- Edit Store Form -->
    <div class="wc-mss-store-form">
        <div class="wc-mss-store-form-header">
            <h2><?php /* translators: %s: store URL. */ printf(esc_html__('Edit Store: %s', 'multi-store-sync-for-woocommerce'), esc_html($editing_store_url)); ?></h2>
            <a href="<?php echo esc_url(remove_query_arg('edit_store')); ?>" class="button"><?php esc_html_e('Cancel', 'multi-store-sync-for-woocommerce'); ?></a>
        </div>
        <div class="wc-mss-store-form-body">
            <form method="post" action="">
                <?php wp_nonce_field('wc_mss_update_store'); ?>
                <input type="hidden" name="original_store_url" value="<?php echo esc_attr($editing_store_url); ?>">

                <table class="form-table">
                    <?php
                    WC_Multi_Store_Store_Form_Renderer::render_core_fields('edit', $editing_store, $editing_store_url);
                    WC_Multi_Store_Store_Form_Renderer::render_app_password_fields('edit', $editing_store, $editing_store_url);
                    ?>
                </table>

                <?php WC_Multi_Store_Store_Form_Renderer::render_diagnostics($editing_store, $editing_store_url); ?>

                <?php WC_Multi_Store_Store_Form_Renderer::render_cache_purge_fields('edit', $editing_store); ?>

                <?php
                $edit_exc_cats = $editing_store['exclude_categories'] ?? [];
                $edit_exc_tags = $editing_store['exclude_tags'] ?? [];
                $edit_sync_count = WC_Multi_Store_Settings::get_sync_product_count($edit_exc_cats, $edit_exc_tags);
                WC_Multi_Store_Store_Form_Renderer::render_sync_preview('edit_', $edit_sync_count, $total_products);
                ?>

                <div class="wc-mss-exclusions-section wc-mss-exclusions-first">
                    <?php
                    WC_Multi_Store_Store_Form_Renderer::render_exclusion_grid(
                        'edit_',
                        'categories',
                        $categories,
                        $edit_exc_cats,
                        __('Exclude Categories', 'multi-store-sync-for-woocommerce'),
                        __('Products directly assigned to selected categories will NOT be synced. Select each subcategory you also want to exclude.', 'multi-store-sync-for-woocommerce')
                    );
                    ?>
                </div>

                <div class="wc-mss-exclusions-section">
                    <?php
                    WC_Multi_Store_Store_Form_Renderer::render_exclusion_grid(
                        'edit_',
                        'tags',
                        $tags,
                        $edit_exc_tags,
                        __('Exclude Tags', 'multi-store-sync-for-woocommerce'),
                        __('Products with selected tags will NOT be synced to this store.', 'multi-store-sync-for-woocommerce')
                    );
                    ?>
                </div>

                <p class="submit">
                    <button type="submit" name="wc_mss_update_store" class="button button-primary">
                        <?php esc_html_e('Save Changes', 'multi-store-sync-for-woocommerce'); ?>
                    </button>
                    <a href="<?php echo esc_url(remove_query_arg('edit_store')); ?>" class="button">
                        <?php esc_html_e('Cancel', 'multi-store-sync-for-woocommerce'); ?>
                    </a>
                </p>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <?php
    // Show Add New Store form only when explicitly requested via URL param
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only add-form selector.
    $show_add_form = isset($_GET['add_new']) && !$editing_store;
    ?>

    <?php if ($show_add_form): ?>
    <!-- Add New Store Form -->
    <div class="wc-mss-store-form">
        <div class="wc-mss-store-form-header">
            <h2><?php esc_html_e('Add New Store', 'multi-store-sync-for-woocommerce'); ?></h2>
            <a href="<?php echo esc_url(remove_query_arg('add_new')); ?>" class="button"><?php esc_html_e('Cancel', 'multi-store-sync-for-woocommerce'); ?></a>
        </div>
        <div class="wc-mss-store-form-body">
        <form method="post" action="">
            <?php wp_nonce_field('wc_mss_add_store'); ?>

            <table class="form-table">
                <?php
                WC_Multi_Store_Store_Form_Renderer::render_core_fields('add', [], '');
                WC_Multi_Store_Store_Form_Renderer::render_app_password_fields('add', [], '');
                ?>
            </table>

            <?php WC_Multi_Store_Store_Form_Renderer::render_cache_purge_fields('add', []); ?>

            <?php WC_Multi_Store_Store_Form_Renderer::render_sync_preview('add_', $total_products, $total_products); ?>

            <div class="wc-mss-exclusions-section wc-mss-exclusions-first">
                <?php
                WC_Multi_Store_Store_Form_Renderer::render_exclusion_grid(
                    'add_',
                    'categories',
                    $categories,
                    [],
                    __('Exclude Categories', 'multi-store-sync-for-woocommerce'),
                    __('Products directly assigned to selected categories will NOT be synced. Select each subcategory you also want to exclude.', 'multi-store-sync-for-woocommerce')
                );
                ?>
            </div>

            <div class="wc-mss-exclusions-section">
                <?php
                WC_Multi_Store_Store_Form_Renderer::render_exclusion_grid(
                    'add_',
                    'tags',
                    $tags,
                    [],
                    __('Exclude Tags', 'multi-store-sync-for-woocommerce'),
                    __('Products with selected tags will NOT be synced to this store.', 'multi-store-sync-for-woocommerce')
                );
                ?>
            </div>

            <p class="submit">
                <button type="submit" name="wc_mss_add_store" class="button button-primary">
                    <?php esc_html_e('Add Store', 'multi-store-sync-for-woocommerce'); ?>
                </button>
                <button type="button" id="wc-mss-test-connection" class="button">
                    <?php esc_html_e('Test Connection', 'multi-store-sync-for-woocommerce'); ?>
                </button>
                <a href="<?php echo esc_url(remove_query_arg('add_new')); ?>" class="button">
                    <?php esc_html_e('Cancel', 'multi-store-sync-for-woocommerce'); ?>
                </a>
            </p>
        </form>
        </div>
    </div>
    <?php endif; ?>

    <!-- Existing Stores List -->
    <?php if (!$editing_store && !$show_add_form): ?>
    <div class="card wc-mss-card">
        <h2><?php esc_html_e('Configured Stores', 'multi-store-sync-for-woocommerce'); ?></h2>
        <?php if (!empty($stores)): ?>
        <p>
            <button type="button" id="wc-mss-run-health-check" class="button">
                <?php esc_html_e('Run Health Check', 'multi-store-sync-for-woocommerce'); ?>
            </button>
            <button type="button" id="wc-mss-export-exclusions" class="button">
                <?php esc_html_e('Export Exclusions', 'multi-store-sync-for-woocommerce'); ?>
            </button>
            <div id="wc-mss-health-check-result"></div>
        </p>
        <?php
        $api_problems = WC_Multi_Store_API_Monitor::get_problem_stores();
        $list_table = new WC_Multi_Store_Admin_List_Table('stores', [
            'stores-store-url' => __('Store', 'multi-store-sync-for-woocommerce'),
            'stores-status' => __('Status', 'multi-store-sync-for-woocommerce'),
            // The Check button's script writes into this third column.
            'stores-health' => __('Health', 'multi-store-sync-for-woocommerce'),
            'stores-exclusions' => __('Exclusions', 'multi-store-sync-for-woocommerce'),
            'stores-actions' => __('Actions', 'multi-store-sync-for-woocommerce')
        ], array_map(static fn($key, $value): array => ['key' => $key, 'value' => $value], array_keys($stores), array_values($stores)), static function (array $row) use ($total_products, $api_problems): void {
            $url = $row['key'];
            $store = $row['value'];
            ?>
            <td>
                <?php if (!empty($store['name'])): ?>
                    <strong><?php echo esc_html($store['name']); ?></strong><br>
                    <small><?php echo esc_html($url); ?></small>
                <?php else: ?>
                    <strong><?php echo esc_html($url); ?></strong>
                <?php endif; ?>
                <?php if (isset($store['added_date'])): ?>
                    <br><small class="description"><?php
                    /* translators: %s: date the store was added. */
                    printf(esc_html__('Added %s', 'multi-store-sync-for-woocommerce'), esc_html(date_i18n(get_option('date_format'), strtotime($store['added_date']))));
                    ?></small>
                <?php endif; ?>
            </td>
            <td>
                <?php
                $status = isset($store['status']) ? $store['status'] : 'inactive';
                echo esc_html($status === 'active' ? __('Active', 'multi-store-sync-for-woocommerce') : __('Inactive', 'multi-store-sync-for-woocommerce'));
                ?>
            </td>
            <td>
                <?php
                if (isset($api_problems[$url])) {
                    $problem = $api_problems[$url];
                    printf(
                        '<span class="wc-mss-api-status wc-mss-api-status-%1$s">%2$s</span> <a href="%3$s"><small>%4$s</small></a><br><small>%5$s</small><br>',
                        esc_attr($problem['status']),
                        esc_html($problem['status'] === 'down' ? __('Failing', 'multi-store-sync-for-woocommerce') : __('Degraded', 'multi-store-sync-for-woocommerce')),
                        esc_url(admin_url('admin.php?page=wc-settings&tab=multi_store_sync&section=api-usage#wc-mss-store-status')),
                        esc_html__('Details & reset', 'multi-store-sync-for-woocommerce'),
                        esc_html(mb_substr($problem['reason'], 0, 160))
                    );
                }
                if (isset($store['health_status'])) {
                    $health = $store['health_status'];
                    echo esc_html($health['message']);
                    /* translators: %s: date and time of the last health check. */
                    echo '<br><small>' . sprintf(esc_html__('Last: %s', 'multi-store-sync-for-woocommerce'), esc_html($health['checked_at'])) . '</small>';
                } elseif (!isset($api_problems[$url])) {
                    esc_html_e('Not checked', 'multi-store-sync-for-woocommerce');
                }
                ?>
            </td>
            <td>
                <?php
                $exc_cats = $store['exclude_categories'] ?? [];
                $exc_tags = $store['exclude_tags'] ?? [];
                $sync_count = WC_Multi_Store_Settings::get_sync_product_count($exc_cats, $exc_tags);
                $excluded_count = $total_products - $sync_count;

                if (!empty($exc_cats) || !empty($exc_tags)) {
                    $exclusions = [];
                    if (!empty($exc_cats)) {
                        /* translators: %d: number of excluded categories. */
                        $exclusions[] = sprintf(_n('%d cat', '%d cats', count($exc_cats), 'multi-store-sync-for-woocommerce'), count($exc_cats));
                    }
                    if (!empty($exc_tags)) {
                        /* translators: %d: number of excluded tags. */
                        $exclusions[] = sprintf(_n('%d tag', '%d tags', count($exc_tags), 'multi-store-sync-for-woocommerce'), count($exc_tags));
                    }
                    echo '<span>' . esc_html(implode(', ', $exclusions)) . '</span>';
                    /* translators: 1: products selected for sync, 2: total products. */
                    echo '<br><strong>' . sprintf(esc_html__('%1$d / %2$d products', 'multi-store-sync-for-woocommerce'), absint($sync_count), absint($total_products)) . '</strong>';
                } else {
                    esc_html_e('None', 'multi-store-sync-for-woocommerce');
                    /* translators: %d: total number of products. */
                    echo '<br><strong>' . sprintf(esc_html__('%d products', 'multi-store-sync-for-woocommerce'), absint($total_products)) . '</strong>';
                }
                ?>
            </td>
            <td>
                <a href="<?php echo esc_url(add_query_arg('edit_store', urlencode($url))); ?>" class="button button-small">
                    <?php esc_html_e('Edit', 'multi-store-sync-for-woocommerce'); ?>
                </a>
                <button type="button" class="button button-small wc-mss-check-store-btn"
                        data-store-url="<?php echo esc_attr($url); ?>">
                    <?php esc_html_e('Check', 'multi-store-sync-for-woocommerce'); ?>
                </button>
                <form method="post">
                    <?php wp_nonce_field('wc_mss_delete_store'); ?>
                    <input type="hidden" name="store_url" value="<?php echo esc_attr($url); ?>">
                    <button type="submit" name="wc_mss_delete_store" class="button button-small"
                            onclick="return confirm('<?php esc_attr_e('Are you sure you want to delete this store?', 'multi-store-sync-for-woocommerce'); ?>')">
                        <?php esc_html_e('Delete', 'multi-store-sync-for-woocommerce'); ?>
                    </button>
                </form>
            </td>
            <?php
        });
        $list_table->display();
        ?>
        <?php else: ?>
        <!-- Empty State -->
        <div class="wc-mss-empty-state">
            <p><?php esc_html_e('No stores configured yet.', 'multi-store-sync-for-woocommerce'); ?></p>
            <a href="<?php echo esc_url(add_query_arg('add_new', '1')); ?>" class="button button-primary">
                <?php esc_html_e('Add Your First Store', 'multi-store-sync-for-woocommerce'); ?>
            </a>
        </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <div class="card wc-mss-card">
        <h3><?php esc_html_e('How to get WooCommerce API Keys', 'multi-store-sync-for-woocommerce'); ?></h3>
        <ol>
            <li><?php esc_html_e('Go to your remote WooCommerce store admin panel', 'multi-store-sync-for-woocommerce'); ?></li>
            <li><?php esc_html_e('Navigate to WooCommerce > Settings > Advanced > REST API', 'multi-store-sync-for-woocommerce'); ?></li>
            <li><?php esc_html_e('Click "Add key"', 'multi-store-sync-for-woocommerce'); ?></li>
            <li><?php esc_html_e('Set Description, User, and Permissions to "Read/Write"', 'multi-store-sync-for-woocommerce'); ?></li>
            <li><?php esc_html_e('Click "Generate API key"', 'multi-store-sync-for-woocommerce'); ?></li>
            <li><?php esc_html_e('Copy the Consumer Key and Consumer Secret', 'multi-store-sync-for-woocommerce'); ?></li>
        </ol>
    </div>
</div>

<?php
// Prepare exclusions data for export (with names, not just IDs)
$exclusions_export = [
    'exported_at' => current_time('mysql'),
    'source_site' => get_site_url(),
    'source_site_name' => get_bloginfo('name'),
    'stores' => [],
];

foreach ($stores as $store_url => $store) {
    $store_exclusions = [
        'store_url' => $store_url,
        'status' => $store['status'] ?? 'inactive',
        'excluded_categories' => [],
        'excluded_tags' => [],
    ];

    // Get category names
    if (!empty($store['exclude_categories'])) {
        foreach ($store['exclude_categories'] as $cat_id) {
            $term = get_term($cat_id, 'product_cat');
            if ($term && !is_wp_error($term)) {
                $store_exclusions['excluded_categories'][] = [
                    'id' => $cat_id,
                    'name' => $term->name,
                    'slug' => $term->slug,
                ];
            }
        }
    }

    // Get tag names
    if (!empty($store['exclude_tags'])) {
        foreach ($store['exclude_tags'] as $tag_id) {
            $term = get_term($tag_id, 'product_tag');
            if ($term && !is_wp_error($term)) {
                $store_exclusions['excluded_tags'][] = [
                    'id' => $tag_id,
                    'name' => $term->name,
                    'slug' => $term->slug,
                ];
            }
        }
    }

    $exclusions_export['stores'][] = $store_exclusions;
}
?>

<script>
(function() {
    var exportBtn = document.getElementById('wc-mss-export-exclusions');
    if (!exportBtn) return;

    // JSON_HEX_* escapes keep embedded HTML tags, comments or quotes in
    // exclusion strings from breaking out of this script block. The
    // exported download below is re-encoded from the parsed object, so it
    // still contains the original characters.
    var exclusionsData = <?php echo wp_json_encode($exclusions_export, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

    exportBtn.addEventListener('click', function() {
        // Create formatted JSON string
        var jsonStr = JSON.stringify(exclusionsData, null, 2);

        // Create blob and download
        var blob = new Blob([jsonStr], { type: 'application/json' });
        var url = URL.createObjectURL(blob);

        var a = document.createElement('a');
        a.href = url;
        a.download = 'store-exclusions-' + new Date().toISOString().slice(0, 10) + '.json';
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        URL.revokeObjectURL(url);
    });
})();
</script>
