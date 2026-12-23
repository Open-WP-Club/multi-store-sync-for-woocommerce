<?php
/**
 * Shared markup for the Add Store / Edit Store forms in admin/views/stores.php.
 *
 * Both forms post the same field names (so the same handler in
 * WC_Multi_Store_Settings_Integration processes either one) but differ in
 * id prefix (JS in admin-scripts.js relies on the 'edit_'/'add_' prefix to
 * find the matching sync-preview/exclusion containers), in which fields are
 * required, and in whether a saved value already exists to keep-or-replace.
 *
 * @package WC_Multi_Store_Sync
 */

// Exit if accessed directly
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Store Form Renderer Class
 */
class WC_Multi_Store_Store_Form_Renderer {

    /**
     * Render the Store URL / Consumer Key / Consumer Secret / Status rows.
     *
     * @param string $mode      'add' or 'edit'.
     * @param array  $store     Existing store config (empty array for 'add').
     * @param string $store_url Store URL (empty for 'add').
     */
    public static function render_core_fields(string $mode, array $store, string $store_url): void {
        $is_edit = $mode === 'edit';
        $prefix = $is_edit ? 'edit_' : '';
        ?>
        <tr>
            <th scope="row">
                <label for="<?php echo esc_attr($prefix); ?>store_url">
                    <?php esc_html_e('Store URL', 'multi-store-sync-for-woocommerce'); ?>
                    <?php if (!$is_edit): ?><span class="required">*</span><?php endif; ?>
                </label>
            </th>
            <td>
                <?php if ($is_edit && $store_url !== ''): ?>
                <details class="wc-mss-edit-saved-field">
                    <summary><?php esc_html_e('Saved — click to edit', 'multi-store-sync-for-woocommerce'); ?></summary>
                    <fieldset disabled>
                <?php endif; ?>
                <input type="url" name="store_url" id="<?php echo esc_attr($prefix); ?>store_url" class="regular-text" required
                       value="<?php echo esc_attr($store_url); ?>"
                       <?php if (!$is_edit): ?>placeholder="https://example.com"<?php endif; ?>>
                <?php if (!$is_edit): ?>
                <p class="description"><?php esc_html_e('Enter the full URL of your WooCommerce store', 'multi-store-sync-for-woocommerce'); ?></p>
                <?php endif; ?>
                <?php if ($is_edit && $store_url !== ''): ?>
                    </fieldset>
                </details>
                <?php endif; ?>
            </td>
        </tr>
        <tr>
            <th scope="row">
                <label for="<?php echo esc_attr($prefix); ?>consumer_key">
                    <?php esc_html_e('Consumer Key', 'multi-store-sync-for-woocommerce'); ?>
                    <?php if (!$is_edit): ?><span class="required">*</span><?php endif; ?>
                </label>
            </th>
            <td>
                <?php if ($is_edit && !empty($store['consumer_key'])): ?>
                <details class="wc-mss-edit-saved-field">
                    <summary><?php esc_html_e('Saved — click to edit', 'multi-store-sync-for-woocommerce'); ?></summary>
                    <fieldset disabled>
                <?php endif; ?>
                <input type="password" name="consumer_key" id="<?php echo esc_attr($prefix); ?>consumer_key" class="regular-text"
                       autocomplete="off"
                       <?php echo !$is_edit ? 'required' : ''; ?>
                       <?php if ($is_edit): ?>placeholder="<?php echo !empty($store['consumer_key'] ?? '') ? esc_attr__('Already set — leave blank to keep', 'multi-store-sync-for-woocommerce') : ''; ?>"<?php endif; ?>>
                <button type="button" class="button button-small wc-mss-toggle-password">
                    <?php esc_html_e('Show/Hide', 'multi-store-sync-for-woocommerce'); ?>
                </button>
                <?php if ($is_edit): ?>
                <p class="description"><?php esc_html_e('Leave blank to keep the saved key, or enter a new one to replace it.', 'multi-store-sync-for-woocommerce'); ?></p>
                <?php endif; ?>
                <?php if ($is_edit && !empty($store['consumer_key'])): ?>
                    </fieldset>
                </details>
                <?php endif; ?>
            </td>
        </tr>
        <tr>
            <th scope="row">
                <label for="<?php echo esc_attr($prefix); ?>consumer_secret">
                    <?php esc_html_e('Consumer Secret', 'multi-store-sync-for-woocommerce'); ?>
                    <?php if (!$is_edit): ?><span class="required">*</span><?php endif; ?>
                </label>
            </th>
            <td>
                <?php if ($is_edit && !empty($store['consumer_secret'])): ?>
                <details class="wc-mss-edit-saved-field">
                    <summary><?php esc_html_e('Saved — click to edit', 'multi-store-sync-for-woocommerce'); ?></summary>
                    <fieldset disabled>
                <?php endif; ?>
                <input type="password" name="consumer_secret" id="<?php echo esc_attr($prefix); ?>consumer_secret" class="regular-text"
                       autocomplete="off"
                       <?php echo !$is_edit ? 'required' : ''; ?>
                       <?php if ($is_edit): ?>placeholder="<?php echo !empty($store['consumer_secret'] ?? '') ? esc_attr__('Already set — leave blank to keep', 'multi-store-sync-for-woocommerce') : ''; ?>"<?php endif; ?>>
                <button type="button" class="button button-small wc-mss-toggle-password">
                    <?php esc_html_e('Show/Hide', 'multi-store-sync-for-woocommerce'); ?>
                </button>
                <?php if ($is_edit): ?>
                <p class="description"><?php esc_html_e('Leave blank to keep the saved secret, or enter a new one to replace it.', 'multi-store-sync-for-woocommerce'); ?></p>
                <?php endif; ?>
                <?php if ($is_edit && !empty($store['consumer_secret'])): ?>
                    </fieldset>
                </details>
                <?php endif; ?>
            </td>
        </tr>
        <tr>
            <th scope="row">
                <label for="<?php echo esc_attr($prefix); ?>status"><?php esc_html_e('Status', 'multi-store-sync-for-woocommerce'); ?></label>
            </th>
            <td>
                <select name="status" id="<?php echo esc_attr($prefix); ?>status">
                    <option value="active" <?php echo $is_edit ? selected($store['status'] ?? '', 'active', false) : ''; ?>><?php esc_html_e('Active', 'multi-store-sync-for-woocommerce'); ?></option>
                    <option value="inactive" <?php echo $is_edit ? selected($store['status'] ?? '', 'inactive', false) : ''; ?>><?php esc_html_e('Inactive', 'multi-store-sync-for-woocommerce'); ?></option>
                </select>
            </td>
        </tr>
        <?php
    }

    /**
     * Render the "Image Upload Credentials (Application Password)" block.
     *
     * @param string $mode      'add' or 'edit'.
     * @param array  $store     Existing store config (empty array for 'add').
     * @param string $store_url Store URL (empty for 'add').
     */
    public static function render_app_password_fields(string $mode, array $store, string $store_url): void {
        $is_edit = $mode === 'edit';
        $prefix = $is_edit ? 'edit_' : '';
        ?>
        <tr>
            <th scope="row" colspan="2">
                <h3><?php esc_html_e('Image Upload Credentials (Application Password)', 'multi-store-sync-for-woocommerce'); ?></h3>
                <p class="description"><?php esc_html_e('Required for image sync when Image Proxy is enabled. WooCommerce API keys cannot upload media — use a WordPress Application Password instead. In the remote store: Users → Edit Admin → Application Passwords → create new.', 'multi-store-sync-for-woocommerce'); ?></p>
            </th>
        </tr>
        <tr>
            <th scope="row">
                <label for="<?php echo esc_attr($prefix); ?>wp_username"><?php esc_html_e('WordPress Username', 'multi-store-sync-for-woocommerce'); ?></label>
            </th>
            <td>
                <?php if ($is_edit && !empty($store['wp_username'])): ?>
                <details class="wc-mss-edit-saved-field">
                    <summary><?php esc_html_e('Saved — click to edit', 'multi-store-sync-for-woocommerce'); ?></summary>
                    <fieldset disabled>
                <?php endif; ?>
                <input type="text" name="wp_username" id="<?php echo esc_attr($prefix); ?>wp_username" class="regular-text"
                       autocomplete="off"
                       <?php if ($is_edit): ?>value="<?php echo esc_attr($store['wp_username'] ?? ''); ?>"<?php endif; ?>>
                <p class="description"><?php esc_html_e('Admin username on the remote store', 'multi-store-sync-for-woocommerce'); ?></p>
                <?php if ($is_edit && !empty($store['wp_username'])): ?>
                    </fieldset>
                </details>
                <?php endif; ?>
            </td>
        </tr>
        <tr>
            <th scope="row">
                <label for="<?php echo esc_attr($prefix); ?>wp_app_password"><?php esc_html_e('Application Password', 'multi-store-sync-for-woocommerce'); ?></label>
            </th>
            <td>
                <?php if ($is_edit && !empty($store['wp_app_password'])): ?>
                <details class="wc-mss-edit-saved-field">
                    <summary><?php esc_html_e('Saved — click to edit', 'multi-store-sync-for-woocommerce'); ?></summary>
                    <fieldset disabled>
                <?php endif; ?>
                <input type="password" name="wp_app_password" id="<?php echo esc_attr($prefix); ?>wp_app_password" class="regular-text"
                       autocomplete="off"
                       <?php if ($is_edit): ?>placeholder="<?php echo !empty($store['wp_app_password'] ?? '') ? esc_attr__('Already set — leave blank to keep', 'multi-store-sync-for-woocommerce') : ''; ?>"<?php endif; ?>>
                <button type="button" class="button button-small wc-mss-toggle-password">
                    <?php esc_html_e('Show/Hide', 'multi-store-sync-for-woocommerce'); ?>
                </button>
                <?php if ($is_edit && !empty($store['wp_app_password'])): ?>
                    </fieldset>
                </details>
                <?php endif; ?>
                <?php if (!$is_edit): ?>
                <button type="button" class="button button-small" id="wc-mss-test-app-password"
                        data-store-url-field="store_url"
                        data-username-field="wp_username"
                        data-password-field="wp_app_password">
                    <?php esc_html_e('Test App Password', 'multi-store-sync-for-woocommerce'); ?>
                </button>
                <div id="wc-mss-test-app-password-result"></div>
                <?php endif; ?>
                <p class="description"><?php esc_html_e('The generated Application Password (spaces are OK)', 'multi-store-sync-for-woocommerce'); ?></p>
            </td>
        </tr>
        <?php
    }

    /** Render connection diagnostics for an existing store. */
    public static function render_diagnostics(array $store, string $store_url): void {
        ?>
        <section class="wc-mss-exclusions-section wc-mss-store-diagnostic-section" aria-labelledby="wc-mss-diagnostics-heading">
            <h3 id="wc-mss-diagnostics-heading"><?php esc_html_e('Store diagnostics', 'multi-store-sync-for-woocommerce'); ?></h3>
            <p class="description"><?php esc_html_e('Tests use the saved store URL. Newly entered credentials are tested without saving; blank fields use saved credentials. Save changes to keep new credentials.', 'multi-store-sync-for-woocommerce'); ?></p>
            <div class="wc-mss-store-diagnostics" data-store-url="<?php echo esc_attr($store_url); ?>" data-edit-credentials="1">
                <h4><?php esc_html_e('WooCommerce API', 'multi-store-sync-for-woocommerce'); ?></h4>
                <label for="wc-mss-diagnostic-sku"><?php esc_html_e('SKU (optional)', 'multi-store-sync-for-woocommerce'); ?></label>
                <input type="text" id="wc-mss-diagnostic-sku" class="wc-mss-diagnostic-sku" autocomplete="off">
                <p>
                    <button type="button" class="button wc-mss-diagnostic-btn" data-test="products"><?php esc_html_e('Test product access', 'multi-store-sync-for-woocommerce'); ?></button>
                    <button type="button" class="button wc-mss-diagnostic-btn" data-test="system_status"><?php esc_html_e('Test system status', 'multi-store-sync-for-woocommerce'); ?></button>
                </p>
                <div class="wc-mss-diagnostic-result" role="status" aria-live="polite"></div>
            </div>
            <div>
                <h4><?php esc_html_e('WordPress Application Password', 'multi-store-sync-for-woocommerce'); ?></h4>
                <button type="button" class="button" id="wc-mss-test-app-password-edit"
                        data-store-url="<?php echo esc_attr($store_url); ?>"
                        data-username-field="edit_wp_username"
                        data-password-field="edit_wp_app_password"
                        data-saved-username="<?php echo esc_attr($store['wp_username'] ?? ''); ?>"
                        data-has-saved-password="<?php echo !empty($store['wp_app_password'] ?? '') ? '1' : '0'; ?>">
                    <?php esc_html_e('Test WordPress login', 'multi-store-sync-for-woocommerce'); ?>
                </button>
                <div id="wc-mss-test-app-password-edit-result" role="status" aria-live="polite"></div>
                <p class="description"><?php esc_html_e('Tests login only; media upload permission is not checked.', 'multi-store-sync-for-woocommerce'); ?></p>
            </div>
        </section>
        <?php
    }

    /**
     * Render the Cache Purge block.
     *
     * @param string $mode  'add' or 'edit'.
     * @param array  $store Existing store config (empty array for 'add').
     */
    public static function render_cache_purge_fields(string $mode, array $store): void {
        $is_edit = $mode === 'edit';
        $prefix = $is_edit ? 'edit_' : 'add_';
        $purge_url = $is_edit ? ($store['cache_purge_url'] ?? '') : '';
        $purge_method = $is_edit ? ($store['cache_purge_method'] ?? 'GET') : 'GET';
        ?>
        <div class="wc-mss-exclusions-section">
            <h4><?php esc_html_e('Cache Purge', 'multi-store-sync-for-woocommerce'); ?></h4>
            <p class="description">
                <?php esc_html_e('After each successful sync, the plugin sends a request to this URL to clear the page cache on the remote store. Leave blank to disable.', 'multi-store-sync-for-woocommerce'); ?>
                <br>
                <?php echo wp_kses_post(__('Placeholders: <code>{product_id}</code>, <code>{sku}</code>, <code>{remote_id}</code>', 'multi-store-sync-for-woocommerce')); ?>
                <br>
                <?php echo wp_kses_post(__('Examples: WP Rocket — <code>https://remote.com/?action=rocket_clear_cache&nonce=KEY&post_id={remote_id}</code> &nbsp;|&nbsp; LiteSpeed — <code>https://remote.com/wp-json/litespeed/v1/purge</code> (POST)', 'multi-store-sync-for-woocommerce')); ?>
            </p>
            <table class="form-table">
                <tr>
                    <th scope="row"><label for="<?php echo esc_attr($prefix); ?>cache_purge_url"><?php esc_html_e('Purge URL', 'multi-store-sync-for-woocommerce'); ?></label></th>
                    <td>
                        <input type="url" name="cache_purge_url" id="<?php echo esc_attr($prefix); ?>cache_purge_url" class="large-text"
                               value="<?php echo esc_attr($purge_url); ?>"
                               placeholder="https://remote-store.com/cache-purge?secret=KEY&url={product_id}">
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="<?php echo esc_attr($prefix); ?>cache_purge_method"><?php esc_html_e('Method', 'multi-store-sync-for-woocommerce'); ?></label></th>
                    <td>
                        <select name="cache_purge_method" id="<?php echo esc_attr($prefix); ?>cache_purge_method">
                            <option value="GET"  <?php echo selected($purge_method, 'GET', false); ?>>GET</option>
                            <option value="POST" <?php echo selected($purge_method, 'POST', false); ?>>POST</option>
                        </select>
                    </td>
                </tr>
            </table>
        </div>
        <?php
    }

    /**
     * Render the Sync Preview box.
     *
     * @param string $prefix        'edit_' or 'add_' (matches the span id JS looks for).
     * @param int    $synced_count  Products that will be synced.
     * @param int    $total_products Total published products.
     */
    public static function render_sync_preview(string $prefix, int $synced_count, int $total_products): void {
        ?>
        <div class="wc-mss-sync-preview">
            <strong><?php esc_html_e('Sync Preview:', 'multi-store-sync-for-woocommerce'); ?></strong>
            <span id="<?php echo esc_attr($prefix); ?>sync_preview">
                <?php
                echo sprintf(
                    /* translators: 1: products selected for sync, 2: total products. */
                    esc_html__('%1$d of %2$d products will be synced', 'multi-store-sync-for-woocommerce'),
                    absint($synced_count),
                    absint($total_products)
                );
                ?>
            </span>
        </div>
        <?php
    }

    /**
     * Render an exclusion checkbox grid (used for both categories and tags).
     *
     * @param string        $prefix      'edit_' or 'add_' (matches the container id JS looks for).
     * @param string        $group       'categories' or 'tags' — drives field name and container id.
     * @param array<object> $terms       WP_Term objects to list.
     * @param array<int>    $excluded    Term IDs currently excluded.
     * @param string        $heading     Section heading text.
     * @param string        $description Section description text.
     */
    public static function render_exclusion_grid(string $prefix, string $group, array $terms, array $excluded, string $heading, string $description): void {
        $container_id = $prefix . 'exclude_' . $group;
        $field_name = 'exclude_' . $group . '[]';
        ?>
        <h4><?php echo esc_html($heading); ?></h4>
        <p class="description"><?php echo esc_html($description); ?></p>

        <div class="wc-mss-select-actions">
            <button type="button" class="button button-small" onclick="wcMssSelectAll('<?php echo esc_js($container_id); ?>')"><?php esc_html_e('Select All', 'multi-store-sync-for-woocommerce'); ?></button>
            <button type="button" class="button button-small" onclick="wcMssDeselectAll('<?php echo esc_js($container_id); ?>')"><?php esc_html_e('Deselect All', 'multi-store-sync-for-woocommerce'); ?></button>
            <span class="wc-mss-selected-count" data-target="<?php echo esc_attr($container_id); ?>">
                <?php echo count($excluded); ?> selected
            </span>
        </div>

        <div class="wc-mss-checkbox-grid" id="<?php echo esc_attr($container_id); ?>">
            <?php foreach ($terms as $term):
                $is_checked = in_array($term->term_id, $excluded);
            ?>
            <label class="wc-mss-checkbox-item <?php echo $is_checked ? 'selected' : ''; ?>">
                <input type="checkbox" name="<?php echo esc_attr($field_name); ?>" value="<?php echo esc_attr($term->term_id); ?>"
                       <?php checked($is_checked); ?>>
                <span><?php echo esc_html($term->name); ?></span>
                <span class="count">(<?php echo esc_html($term->count); ?>)</span>
            </label>
            <?php endforeach; ?>
        </div>
        <?php
    }
}
