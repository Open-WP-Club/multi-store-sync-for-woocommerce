<?php
/**
 * WooCommerce Settings Integration
 *
 * Integrates Multi-Store Sync into WooCommerce > Settings
 *
 * @package WC_Multi_Store_Sync
 */

// Exit if accessed directly
if (!defined('ABSPATH')) {
    exit;
}

/**
 * WooCommerce Settings Integration Class
 */
class WC_Multi_Store_Settings_Integration extends WC_Settings_Page {

    /**
     * Constructor
     */
    public function __construct() {
        $this->id    = 'multi_store_sync';
        $this->label = __('Multi-Store Sync', 'multi-store-sync-for-woocommerce');

        // Parent constructor registers section/settings filters automatically
        parent::__construct();

        // Our sections contain independent filters and action forms. Render them
        // after WooCommerce's mainform to avoid nested forms and mixed nonces.
        // Core registers [$this, 'output']; a fresh closure would not match it.
        remove_action('woocommerce_settings_' . $this->id, [$this, 'output']);
        add_action('woocommerce_settings_' . $this->id, static function (): void {
            $GLOBALS['hide_save_button'] = true;
        });
        add_action('woocommerce_after_settings_' . $this->id, $this->output(...));

        // Handle AJAX requests
        add_action('wp_ajax_wc_mss_test_connection', $this->ajax_test_connection(...));
        // Note: wc_mss_sync_product is handled by WC_Multi_Store_Product_Edit class
        add_action('wp_ajax_wc_mss_force_sync_all', $this->ajax_force_sync_all(...));
        // History deletion is registered centrally by WC_Multi_Store_Admin_Ajax.
        // Note: wc_mss_queue_orphans_for_deletion is registered in wc-multi-store-sync.php
        // because this file is only loaded via the settings filter, not during AJAX requests

        // Enqueue admin scripts on WooCommerce settings pages
        add_action('admin_enqueue_scripts', $this->enqueue_admin_scripts(...));
    }

    /**
     * Get sections
     *
     * @return array
     */
    #[\Override]
    public function get_sections(): array {
        // Return sections directly - parent class handles the filter application.
        // Category/attribute mapping and conflict detection are optional features
        // (see WC_Multi_Store_Toggleable_Feature / WC_Multi_Store_Conflict_Detector)
        // — their tabs only show up once turned on, so a store that never enabled
        // them doesn't have to look at empty, irrelevant screens.
        $sections = [
            ''                    => __('Dashboard', 'multi-store-sync-for-woocommerce'),
            'stores'              => __('Stores', 'multi-store-sync-for-woocommerce'),
        ];

        if (class_exists('WC_Multi_Store_Category_Mapper') && WC_Multi_Store_Category_Mapper::is_enabled()) {
            $sections['category-mapping'] = __('Category Mapping', 'multi-store-sync-for-woocommerce');
        }

        if (class_exists('WC_Multi_Store_Attribute_Remapper') && WC_Multi_Store_Attribute_Remapper::is_enabled()) {
            $sections['attribute-mapping'] = __('Attribute Mapping', 'multi-store-sync-for-woocommerce');
        }

        $sections['settings']            = __('Settings', 'multi-store-sync-for-woocommerce');
        $sections['queue']               = __('Queue', 'multi-store-sync-for-woocommerce');
        $sections['weekly-verification'] = __('Weekly Verification', 'multi-store-sync-for-woocommerce');
        $sections['history']             = __('History', 'multi-store-sync-for-woocommerce');
        $sections['api-usage']           = __('API Usage', 'multi-store-sync-for-woocommerce');
        $sections['discrepancies']       = __('Discrepancies', 'multi-store-sync-for-woocommerce');

        if (class_exists('WC_Multi_Store_Conflict_Detector') && !empty(WC_Multi_Store_Conflict_Detector::get_settings()['enabled'])) {
            $sections['conflicts'] = __('Conflicts', 'multi-store-sync-for-woocommerce');
        }

        if (!empty(WC_Multi_Store_Settings::get_webhook_settings()['enabled'])) {
            $pending = WC_Multi_Store_Stock_Approvals::waiting_count();
            $sections['stock-approvals'] = $pending > 0
                /* translators: %d: number of stock changes waiting for approval. */
                ? sprintf(__('Stock Approvals (%d)', 'multi-store-sync-for-woocommerce'), $pending)
                : __('Stock Approvals', 'multi-store-sync-for-woocommerce');
        }

        $sections['deletion-audit']    = __('Deletion Audit', 'multi-store-sync-for-woocommerce');
        $sections['orphan-cleanup']    = __('Orphan Cleanup', 'multi-store-sync-for-woocommerce');
        $sections['dead-letter-queue'] = __('Dead Letters', 'multi-store-sync-for-woocommerce');
        $sections['sync-profiles']     = __('Sync Profiles', 'multi-store-sync-for-woocommerce');
        $sections['config']            = __('Export/Import', 'multi-store-sync-for-woocommerce');
        $sections['logs']              = __('Logs', 'multi-store-sync-for-woocommerce');

        return $sections;
    }

    /**
     * Output the settings
     */
    #[\Override]
    public function output(): void {
        global $current_section;

        // Match only the forms owned by the current section, in submission priority order.
        $forms = match ($current_section) {
            'stores' => [
                'wc_mss_add_store' => $this->handle_add_store(...),
                'wc_mss_update_store' => $this->handle_update_store(...),
                'wc_mss_delete_store' => $this->handle_delete_store(...),
            ],
            'settings' => ['wc_mss_save_settings' => $this->handle_save_settings(...)],
            'weekly-verification' => [
                'wc_mss_save_weekly_verification' => $this->handle_save_weekly_verification(...),
                'wc_mss_run_verification_now' => $this->handle_run_verification_now(...),
            ],
            '' => [
                'wc_mss_reschedule_actions' => $this->handle_reschedule_actions(...),
                'wc_mss_run_verification_now' => $this->handle_run_verification_now(...),
            ],
            'queue' => [
                'wc_mss_clear_pending_queue' => fn () => $this->handle_clear_queue('pending'),
                'wc_mss_clear_completed_queue' => fn () => $this->handle_clear_queue('completed'),
                'wc_mss_clear_failed_queue' => fn () => $this->handle_clear_queue('failed'),
                'wc_mss_reset_stuck_queue' => $this->handle_reset_stuck_queue(...),
                'wc_mss_retry_failed_queue' => $this->handle_retry_failed_queue(...),
            ],
            default => [],
        };
        foreach ($forms as $action => $handler) {
            if (isset($_POST[$action])) {
                check_admin_referer($action);
                $handler();
                break;
            }
        }

        require_once WC_MSS_PLUGIN_DIR . 'includes/admin-list-table.php';
        WC_Multi_Store_Admin_List_Table::process_bulk_action((string) $current_section);

        echo '<div class="wc-mss-settings-content">';
        match ($current_section) {
            ''                    => $this->output_dashboard(),
            'stores'              => $this->output_stores(),
            'category-mapping'    => $this->output_category_mapping(),
            'attribute-mapping'   => $this->output_attribute_mapping(),
            'settings'            => $this->output_settings(),
            'queue'               => $this->output_queue(),
            'weekly-verification' => $this->output_weekly_verification(),
            'history'             => $this->output_history(),
            'api-usage'           => $this->output_api_usage(),
            'discrepancies'       => $this->output_discrepancies(),
            'conflicts'           => $this->output_conflicts(),
            'deletion-audit'      => $this->output_deletion_audit(),
            'stock-approvals'     => $this->output_stock_approvals(),
            'orphan-cleanup'      => $this->output_orphan_cleanup(),
            'dead-letter-queue'   => $this->output_dead_letter_queue(),
            'sync-profiles'       => $this->output_sync_profiles(),
            'config'              => $this->output_config(),
            'logs'                => $this->output_logs(),
            default               => $this->output_dashboard(),
        };
        echo '</div>';
    }

    /**
     * Suppress the WooCommerce "Save changes" button — each section has its own submit button.
     */
    public function output_buttons(): void {}

    /**
     * Save settings (required override)
     */
    #[\Override]
    public function save(): void {
        // Custom save logic is handled in specific sections
    }

    /**
     * Get settings array (required override)
     */
    #[\Override]
    public function get_settings($current_section = ''): array {
        return [];
    }

    /**
     * Output dashboard section
     */
    private function output_dashboard(): void {
        $stores = WC_Multi_Store_Settings::get_stores();
        $settings = WC_Multi_Store_Settings::get_settings();
        $scheduler_status = WC_Multi_Store_Action_Scheduler_Manager::get_status();

        include WC_MSS_PLUGIN_DIR . 'admin/views/dashboard.php';
    }

    /**
     * Output queue section
     */
    private function output_queue(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only queue filter.
        $queue_status_filter = isset($_GET['queue_status']) ? sanitize_text_field(wp_unslash($_GET['queue_status'])) : 'all';
        $queue_stats = WC_Multi_Store_Queue_Table::get_stats();
        $queue_page = WC_Multi_Store_Admin_List_Table::page_number((int) ($queue_stats[$queue_status_filter] ?? $queue_stats['total']));
        $queue_items = WC_Multi_Store_Queue_Table::get_recent_items(50, $queue_status_filter, ($queue_page - 1) * 50);

        include WC_MSS_PLUGIN_DIR . 'admin/views/queue.php';
    }

    /**
     * Output stores section
     */
    private function output_stores(): void {
        $stores = WC_Multi_Store_Settings::get_stores();
        include WC_MSS_PLUGIN_DIR . 'admin/views/stores.php';
    }

    /**
     * Output category/tag mapping section
     */
    private function output_category_mapping(): void {
        include WC_MSS_PLUGIN_DIR . 'admin/views/category-mapping.php';
    }

    /**
     * Output attribute name/value mapping section
     */
    private function output_attribute_mapping(): void {
        include WC_MSS_PLUGIN_DIR . 'admin/views/attribute-mapping.php';
    }

    /**
     * Output settings section
     */
    private function output_settings(): void {
        $settings = WC_Multi_Store_Settings::get_settings();
        include WC_MSS_PLUGIN_DIR . 'admin/views/settings.php';
    }

    /**
     * Output history section
     */
    private function output_history(): void {
        include WC_MSS_PLUGIN_DIR . 'admin/views/history.php';
    }

    /**
     * Output API usage section
     */
    private function output_api_usage(): void {
        // Handle export CSV
        // Export is nonce-verified below and does not change state.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce-verified CSV download route.
        $action = isset($_GET['action']) ? sanitize_text_field(wp_unslash($_GET['action'])) : '';
        if ($action === 'export_csv') {
            check_admin_referer('wc_mss_export_api_usage');
            $days = isset($_GET['days']) ? absint(wp_unslash($_GET['days'])) : 30;
            $args = [
                'start_date' => date('Y-m-d', strtotime("-{$days} days")),
                'end_date' => date('Y-m-d'),
            ];

            $csv = WC_Multi_Store_API_Usage_Tracker::export_to_csv($args);

            header('Content-Type: text/csv');
            header('Content-Disposition: attachment; filename="api-usage-' . date('Y-m-d') . '.csv"');
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV download response must not be HTML escaped.
            echo $csv;
            exit;
        }

        if (isset($_POST['wc_mss_run_api_monitor'])) {
            check_admin_referer('wc_mss_run_api_monitor');
            if (current_user_can('manage_woocommerce')) {
                (new WC_Multi_Store_API_Monitor())->run();
                WC_Admin_Settings::add_message(__('Store API status updated.', 'multi-store-sync-for-woocommerce'));
            }
        }

        if (isset($_POST['wc_mss_reset_store'])) {
            check_admin_referer('wc_mss_reset_store');
            $store_url = isset($_POST['store_url']) ? esc_url_raw(wp_unslash($_POST['store_url'])) : '';
            $store = $store_url !== '' ? WC_Multi_Store_Settings::get_store($store_url) : null;
            if (!current_user_can('manage_woocommerce') || $store === null) {
                WC_Admin_Settings::add_error(__('Unknown store.', 'multi-store-sync-for-woocommerce'));
            } else {
                $test = (new WC_Multi_Store_API_Monitor())->reset_and_test($store_url, $store);
                if ($test['status'] === 'ok') {
                    /* translators: %s: store URL. */
                    WC_Admin_Settings::add_message(sprintf(__('%s was reset. Reading and writing work; queued items resume on the next queue run.', 'multi-store-sync-for-woocommerce'), $store_url));
                } else {
                    /* translators: 1: store URL, 2: error message. */
                    WC_Admin_Settings::add_error(sprintf(__('%1$s was reset, but the test failed: %2$s', 'multi-store-sync-for-woocommerce'), $store_url, implode(' ', $test['reasons'])));
                }
            }
        }

        // Handle clear API usage data
        if (isset($_POST['wc_mss_clear_api_usage'])) {
            check_admin_referer('wc_mss_clear_api_usage');
            $result = WC_Multi_Store_API_Usage_Tracker::clear_all_data();
            if ($result !== false) {
                WC_Admin_Settings::add_message(__('API usage data cleared successfully.', 'multi-store-sync-for-woocommerce'));
            } else {
                WC_Admin_Settings::add_error(__('Failed to clear API usage data.', 'multi-store-sync-for-woocommerce'));
            }
        }

        include WC_MSS_PLUGIN_DIR . 'admin/views/api-usage.php';
    }

    /**
     * Output discrepancies section
     */
    private function output_discrepancies(): void {
        include WC_MSS_PLUGIN_DIR . 'admin/views/discrepancies.php';
    }

    /**
     * Output conflicts section
     */
    private function output_conflicts(): void {
        $stores = WC_Multi_Store_Settings::get_stores();
        include WC_MSS_PLUGIN_DIR . 'admin/views/conflicts.php';
    }

    /**
     * Output logs section
     */
    private function output_logs(): void {
        $logger = new WC_Multi_Store_Logger();
        $logs = $logger->get_log(500);
        include WC_MSS_PLUGIN_DIR . 'admin/views/logs.php';
    }

    /**
     * Output the stock changes from remote orders, with those waiting for approval first
     */
    private function output_stock_approvals(): void {
        $approvals = new WC_Multi_Store_Stock_Approvals();
        $webhook_settings = WC_Multi_Store_Settings::get_webhook_settings();
        include WC_MSS_PLUGIN_DIR . 'admin/views/stock-approvals.php';
    }

    /**
     * Output deletion audit section
     */
    private function output_deletion_audit(): void {
        include WC_MSS_PLUGIN_DIR . 'admin/views/deletion-audit.php';
    }

    /**
     * Output orphan cleanup section
     */
    private function output_orphan_cleanup(): void {
        WC_Multi_Store_Orphan_Cleanup::render_admin_page();
    }

    /**
     * Output dead letter queue section
     */
    private function output_dead_letter_queue(): void {
        include WC_MSS_PLUGIN_DIR . 'admin/views/dead-letter-queue.php';
    }

    /**
     * Output sync profiles section
     */
    private function output_sync_profiles(): void {
        $profiles = WC_Multi_Store_Sync_Profiles::get_all();
        $presets  = WC_Multi_Store_Sync_Profiles::get_presets();
        include WC_MSS_PLUGIN_DIR . 'admin/views/sync-profiles.php';
    }

    /**
     * Output config export/import section
     */
    private function output_config(): void {
        include WC_MSS_PLUGIN_DIR . 'admin/views/config.php';
    }

    /**
     * Output weekly verification section
     */
    private function output_weekly_verification(): void {
        $settings = WC_Multi_Store_Weekly_Sync_Verifier::get_settings();
        $reports = WC_Multi_Store_Weekly_Sync_Verifier::get_reports(['limit' => 10]);
        $latest_report = WC_Multi_Store_Weekly_Sync_Verifier::get_latest_report();
        $next_run = WC_Multi_Store_Weekly_Sync_Verifier::get_next_scheduled_time();

        include WC_MSS_PLUGIN_DIR . 'admin/views/weekly-verification.php';
    }

    // PHPCS cannot follow output()'s form dispatch into these private handlers.
    // Each state-changing form is gated there by its action-specific check_admin_referer().
    // phpcs:disable WordPress.Security.NonceVerification.Missing

    /**
     * Defense-in-depth: every form handler must verify the capability itself,
     * not rely solely on WooCommerce menu-level gating of `wc-settings`.
     */
    private function require_manage_capability(): void {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(
                esc_html__('You do not have permission to perform this action.', 'multi-store-sync-for-woocommerce'),
                esc_html__('Insufficient permissions', 'multi-store-sync-for-woocommerce'),
                ['response' => 403]
            );
        }
    }

    /**
     * Handle add store
     */
    private function handle_add_store(): void {
        $this->require_manage_capability();
        $post = wp_unslash($_POST);
        $post_string = static fn(string $key): string => isset($post[$key]) && is_string($post[$key]) ? $post[$key] : '';
        $store_url = esc_url_raw($post_string('store_url'));
        $consumer_key = sanitize_text_field($post_string('consumer_key'));
        $consumer_secret = sanitize_text_field($post_string('consumer_secret'));
        $status = sanitize_key($post_string('status'));
        $status = in_array($status, ['active', 'inactive'], true) ? $status : 'inactive';
        $wp_username = sanitize_text_field($post_string('wp_username'));
        $wp_app_password = sanitize_text_field($post_string('wp_app_password'));

        // Get exclusion filters
        $exclude_categories = array_map('absint', array_filter(isset($post['exclude_categories']) && is_array($post['exclude_categories']) ? $post['exclude_categories'] : [], 'is_string'));
        $exclude_tags = array_map('absint', array_filter(isset($post['exclude_tags']) && is_array($post['exclude_tags']) ? $post['exclude_tags'] : [], 'is_string'));

        // Cache purge
        $cache_purge_url    = esc_url_raw($post_string('cache_purge_url'));
        $cache_purge_method = in_array($post_string('cache_purge_method'), ['GET', 'POST'], true)
            ? $post_string('cache_purge_method')
            : 'GET';

        if (empty($store_url) || empty($consumer_key) || empty($consumer_secret)) {
            WC_Admin_Settings::add_error(__('Please fill in all required fields.', 'multi-store-sync-for-woocommerce'));
            return;
        }

        if (!filter_var($store_url, FILTER_VALIDATE_URL)) {
            WC_Admin_Settings::add_error(__('Invalid store URL. Please enter a valid URL including https://.', 'multi-store-sync-for-woocommerce'));
            return;
        }

        $store_config = [
            'consumer_key' => $consumer_key,
            'consumer_secret' => $consumer_secret,
            'status' => $status,
            'exclude_categories' => $exclude_categories,
            'exclude_tags' => $exclude_tags,
            'wp_username' => $wp_username,
            'wp_app_password' => $wp_app_password,
            'cache_purge_url'    => $cache_purge_url,
            'cache_purge_method' => $cache_purge_method,
            'added_date' => current_time('mysql'),
        ];

        $result = WC_Multi_Store_Settings::update_store($store_url, $store_config);
        if (is_wp_error($result)) {
            WC_Admin_Settings::add_error($result->get_error_message());
            return;
        }
        if (!$result) {
            WC_Admin_Settings::add_error(__('Could not save store settings. Please retry.', 'multi-store-sync-for-woocommerce'));
            return;
        }
        WC_Admin_Settings::add_message(__('Store added successfully.', 'multi-store-sync-for-woocommerce'));
        if (function_exists('as_schedule_single_action')) {
            as_schedule_single_action(time(), 'wc_multi_store_health_check_single', [$store_url], WC_Multi_Store_Action_Scheduler_Manager::ACTION_GROUP);
        }
    }

    /**
     * Handle delete store
     */
    private function handle_delete_store(): void {
        $this->require_manage_capability();
        $post = wp_unslash($_POST);
        $store_url = isset($post['store_url']) && is_string($post['store_url']) ? esc_url_raw($post['store_url']) : '';

        if ($store_url !== '' && WC_Multi_Store_Settings::delete_store($store_url)) {
            WC_Admin_Settings::add_message(__('Store deleted successfully.', 'multi-store-sync-for-woocommerce'));
        }
    }

    /**
     * Handle update store
     */
    private function handle_update_store(): void {
        $this->require_manage_capability();
        $post = wp_unslash($_POST);
        $post_string = static fn(string $key): string => isset($post[$key]) && is_string($post[$key]) ? $post[$key] : '';
        $original_url = esc_url_raw($post_string('original_store_url'));
        $store_url = esc_url_raw($post_string('store_url'));
        $consumer_key = sanitize_text_field($post_string('consumer_key'));
        $consumer_secret = sanitize_text_field($post_string('consumer_secret'));
        $status = sanitize_key($post_string('status'));
        $status = in_array($status, ['active', 'inactive'], true) ? $status : 'inactive';
        $wp_username = sanitize_text_field($post_string('wp_username'));
        $wp_app_password = sanitize_text_field($post_string('wp_app_password'));

        // Get exclusion filters
        $exclude_categories = array_map('absint', array_filter(isset($post['exclude_categories']) && is_array($post['exclude_categories']) ? $post['exclude_categories'] : [], 'is_string'));
        $exclude_tags = array_map('absint', array_filter(isset($post['exclude_tags']) && is_array($post['exclude_tags']) ? $post['exclude_tags'] : [], 'is_string'));

        // Cache purge
        $cache_purge_url    = esc_url_raw($post_string('cache_purge_url'));
        $cache_purge_method = in_array($post_string('cache_purge_method'), ['GET', 'POST'], true)
            ? $post_string('cache_purge_method')
            : 'GET';

        // Get existing store data to preserve other fields (and the saved credentials).
        $stores = WC_Multi_Store_Settings::get_stores();
        $existing_store = $stores[$original_url] ?? [];

        // Closed saved fields are omitted from the form submission.
        if (!isset($post['store_url'])) {
            $store_url = $original_url;
        }
        if (!isset($post['wp_username'])) {
            $wp_username = $existing_store['wp_username'] ?? '';
        }

        $origin = static function (string $url): string {
            $parts = wp_parse_url($url);
            if (!is_array($parts) || empty($parts['host']) || empty($parts['scheme'])) {
                return '';
            }
            $scheme = strtolower($parts['scheme']);
            $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
            return $scheme . '://' . strtolower($parts['host']) . ':' . $port;
        };
        $old_origin = $origin($original_url);
        $new_origin = $origin($store_url);
        $host_changed = $old_origin !== '' && $new_origin !== '' && $old_origin !== $new_origin;
        if ($host_changed && ($consumer_key === '' || $consumer_secret === ''
            || (!empty($existing_store['wp_app_password']) && $wp_app_password === ''))) {
            WC_Admin_Settings::add_error(__('Enter new credentials when changing the store host.', 'multi-store-sync-for-woocommerce'));
            return;
        }

        $normalized_url = WC_Multi_Store_Settings::validate_store_url($store_url);
        if (!is_wp_error($normalized_url) && $normalized_url !== $original_url && isset($stores[$normalized_url])) {
            WC_Admin_Settings::add_error(__('A store with that URL already exists.', 'multi-store-sync-for-woocommerce'));
            return;
        }

        // Blank key/secret on edit means "keep the saved one" — the view uses the
        // placeholder pattern so credentials are never embedded in the DOM.
        if (empty($consumer_key)) {
            $consumer_key = $existing_store['consumer_key'] ?? '';
        }
        if (empty($consumer_secret)) {
            $consumer_secret = $existing_store['consumer_secret'] ?? '';
        }

        if (empty($store_url) || empty($consumer_key) || empty($consumer_secret)) {
            WC_Admin_Settings::add_error(__('Please fill in all required fields.', 'multi-store-sync-for-woocommerce'));
            return;
        }

        if (!filter_var($store_url, FILTER_VALIDATE_URL)) {
            WC_Admin_Settings::add_error(__('Invalid store URL. Please enter a valid URL including https://.', 'multi-store-sync-for-woocommerce'));
            return;
        }

        $store_config = array_merge($existing_store, [
            'consumer_key' => $consumer_key,
            'consumer_secret' => $consumer_secret,
            'status' => $status,
            'exclude_categories' => $exclude_categories,
            'exclude_tags' => $exclude_tags,
            'wp_username' => $wp_username,
            'wp_app_password' => !empty($wp_app_password) ? $wp_app_password : ($existing_store['wp_app_password'] ?? ''),
            'cache_purge_url'    => $cache_purge_url,
            'cache_purge_method' => $cache_purge_method,
            'updated_date' => current_time('mysql'),
        ]);

        // On rename, save the new entry first and only then drop the old one.
        // Deleting first loses the store (and its credentials) whenever
        // update_store() rejects the URL or the write fails underneath.
        $result = WC_Multi_Store_Settings::update_store($store_url, $store_config);
        // The store is saved even when only cache invalidation failed
        // (update_store() says so in its error); complete the rename then.
        $saved = $result === true
            || (is_wp_error($result) && $result->get_error_code() === 'cache_invalidation_failed');
        if ($saved && $original_url !== $store_url) {
            // update_store() normalizes the key (trailing slash): never delete
            // the entry that was just saved under that normalized URL.
            $new_url = WC_Multi_Store_Settings::validate_store_url($store_url);
            if (!is_wp_error($new_url) && $new_url !== $original_url) {
                WC_Multi_Store_Settings::delete_store($original_url);
            }
        }
        if (is_wp_error($result)) {
            WC_Admin_Settings::add_error($result->get_error_message());
            return;
        }
        if (!$result) {
            WC_Admin_Settings::add_error(__('Could not save store settings. Please retry.', 'multi-store-sync-for-woocommerce'));
            return;
        }
        WC_Admin_Settings::add_message(__('Store updated successfully.', 'multi-store-sync-for-woocommerce'));
        if (function_exists('as_schedule_single_action')) {
            as_schedule_single_action(time(), 'wc_multi_store_health_check_single', [$store_url], WC_Multi_Store_Action_Scheduler_Manager::ACTION_GROUP);
        }
        // Redirect to remove edit_store param
        wp_safe_redirect(remove_query_arg('edit_store'));
        exit;
    }

    /**
     * Handle save settings
     */
    private function handle_save_settings(): void {
        $this->require_manage_capability();
        $post = wp_unslash($_POST);

        // Captured before update_all() overwrites it — used below to warn
        // when category/tag matching rules change under an already-synced store.
        $previous_settings = WC_Multi_Store_Settings::get_settings(false);
        $select_value = static function (string $field, array $allowed, string $default) use ($post): string {
            if (!isset($post[$field]) || !is_string($post[$field])) {
                return $default;
            }

            $value = sanitize_key($post[$field]);
            return in_array($value, $allowed, true) ? $value : $default;
        };

        $settings = [
            'enabled' => isset($post['enabled']),
            'sync_type_default' => $select_value('sync_type_default', ['full_product', 'price_quantity_categories', 'price_quantity', 'quantity'], 'full_product'),
            'auth_method' => $select_value(
                'auth_method',
                [WC_Multi_Store_API_Client::AUTH_METHOD_BASIC, WC_Multi_Store_API_Client::AUTH_METHOD_QUERY_STRING],
                WC_Multi_Store_API_Client::AUTH_METHOD_BASIC
            ),
            'match_products_by' => $select_value('match_products_by', ['sku', 'slug'], 'sku'),
            'category_match_mode' => $select_value('category_match_mode', ['full_path', 'leaf_only'], 'full_path'),
            'category_match_by' => $select_value('category_match_by', ['slug', 'name'], 'slug'),
            'category_auto_create' => isset($post['category_auto_create']),
            'stock_sync_enabled' => isset($post['stock_sync_enabled']),
            'auto_create_missing_products' => isset($post['auto_create_missing_products']),
            'auto_sync_new_products' => isset($post['auto_sync_new_products']),
            'auto_sync_deletions' => isset($post['auto_sync_deletions']),
            'deletion_mode' => $select_value('deletion_mode', ['trash', 'force'], 'trash'),
            'auto_sync_restorations' => isset($post['auto_sync_restorations']),
            'auto_sync_status' => isset($post['auto_sync_status']),
            'image_proxy_enabled' => isset($post['image_proxy_enabled']),
            'delete_orphan_variations' => isset($post['delete_orphan_variations']),
            'cleanup_on_uninstall' => isset($post['cleanup_on_uninstall']),
            'primary_authoritative' => isset($post['primary_authoritative']),
            'circuit_breaker_threshold' => max(1, min(100, intval($post['circuit_breaker_threshold'] ?? 10))),
            'circuit_breaker_duration'  => max(60, min(86400, intval($post['circuit_breaker_duration'] ?? 1800))),
        ];

        // Save webhook settings
        $existing_webhook_settings = get_option('wc_multi_store_sync_webhook_settings', []);
        $existing_webhook_settings = is_array($existing_webhook_settings) ? $existing_webhook_settings : [];
        $submitted_webhook_secret = isset($post['webhook_secret']) ? sanitize_text_field($post['webhook_secret']) : '';
        $webhook_secret = $submitted_webhook_secret !== ''
            ? $submitted_webhook_secret
            : ($existing_webhook_settings['webhook_secret'] ?? '');
        $valid_webhook_trigger_statuses = ['pending', 'processing', 'on-hold', 'completed'];
        $submitted_trigger_statuses = isset($post['trigger_statuses']) && is_array($post['trigger_statuses'])
            ? $post['trigger_statuses']
            : [];
        $trigger_statuses = [];
        foreach ($submitted_trigger_statuses as $submitted_status) {
            if (!is_string($submitted_status)) {
                continue;
            }

            $status = sanitize_key($submitted_status);
            if (in_array($status, $valid_webhook_trigger_statuses, true)) {
                $trigger_statuses[] = $status;
            }
        }

        $restock_statuses = [];
        $submitted_restock_statuses = isset($post['restock_statuses']) && is_array($post['restock_statuses']) ? $post['restock_statuses'] : [];
        foreach ($submitted_restock_statuses as $submitted_status) {
            $status = is_string($submitted_status) ? sanitize_key($submitted_status) : '';
            if (in_array($status, WC_Multi_Store_Webhook_Receiver::RESTOCK_STATUS_OPTIONS, true)) {
                $restock_statuses[] = $status;
            }
        }
        $restock_statuses = array_values(array_unique($restock_statuses));

        $webhook_settings = [
            'enabled' => isset($post['webhook_enabled']),
            'webhook_secret' => $webhook_secret,
            'trigger_statuses' => array_values(array_unique($trigger_statuses)),
            'allow_negative_stock' => isset($post['allow_negative_stock']),
            'deduction_mode' => $select_value('deduction_mode', ['manual', 'auto'], 'manual'),
            'restock_mode' => $select_value('restock_mode', ['manual', 'off'], 'manual'),
            'restock_statuses' => $restock_statuses,
            'auto_verify' => isset($post['auto_verify']),
            'webhook_log_retention_days' => max(30, min(180, intval($post['webhook_log_retention_days'] ?? WC_Multi_Store_Webhook_Logger::DEFAULT_RETENTION_DAYS))),
        ];

        update_option('wc_multi_store_sync_webhook_settings', $webhook_settings);

        // Save batch size and scheduled sync settings
        $scheduled_settings = get_option('wc_multi_store_sync_scheduled', []);
        if (isset($post['batch_size_peak'])) {
            $scheduled_settings['batch_size_peak'] = max(1, min(500, intval($post['batch_size_peak'])));
        }
        if (isset($post['batch_size_offpeak'])) {
            $scheduled_settings['batch_size_offpeak'] = max(1, min(500, intval($post['batch_size_offpeak'])));
        }
        // Scheduled sync settings
        $scheduled_settings['scheduled_sync_enabled'] = isset($post['scheduled_sync_enabled']) && $post['scheduled_sync_enabled'] === '1';
        if (isset($post['scheduled_sync_interval'])) {
            $valid_intervals = ['10min', '30min', 'hourly', 'daily'];
            $scheduled_settings['scheduled_sync_interval'] = in_array($post['scheduled_sync_interval'], $valid_intervals, true)
                ? $post['scheduled_sync_interval']
                : '10min';
        }
        if (isset($post['sync_all_products'])) {
            $scheduled_settings['sync_all_products'] = ($post['sync_all_products'] === '1');
        }
        if (isset($post['sync_modified_hours'])) {
            $scheduled_settings['sync_modified_hours'] = max(1, min(168, intval($post['sync_modified_hours'])));
        }

        // Scheduled sync specific settings
        if (isset($post['scheduled_sync_type'])) {
            $valid_types = ['use_default', 'full_product', 'price_quantity_categories', 'price_quantity', 'quantity'];
            $scheduled_settings['scheduled_sync_type'] = in_array($post['scheduled_sync_type'], $valid_types, true)
                ? sanitize_text_field($post['scheduled_sync_type'])
                : 'use_default';
        }
        if (isset($post['scheduled_stock_sync'])) {
            $valid_options = ['use_default', 'enabled', 'disabled'];
            $scheduled_settings['scheduled_stock_sync'] = in_array($post['scheduled_stock_sync'], $valid_options, true)
                ? sanitize_text_field($post['scheduled_stock_sync'])
                : 'use_default';
        }
        if (isset($post['scheduled_category_auto_create'])) {
            $valid_options = ['use_default', 'enabled', 'disabled'];
            $scheduled_settings['scheduled_category_auto_create'] = in_array($post['scheduled_category_auto_create'], $valid_options, true)
                ? sanitize_text_field($post['scheduled_category_auto_create'])
                : 'use_default';
        }

        update_option('wc_multi_store_sync_scheduled', $scheduled_settings);

        // Save email notification settings
        $current_email_settings = WC_Multi_Store_Email_Notifications::get_settings();
        $email_settings = [
            'enabled'               => isset($post['email_notifications_enabled']),
            'recipient_email'       => isset($post['email_recipient']) ? sanitize_email($post['email_recipient']) : $current_email_settings['recipient_email'],
            'failed_sync_enabled'   => isset($post['email_failed_sync_enabled']),
            'api_error_enabled'     => isset($post['email_api_error_enabled']),
            'low_stock_enabled'     => isset($post['email_low_stock_enabled']),
            'stock_approval_enabled' => isset($post['email_stock_approval_enabled']),
            'daily_summary_enabled' => isset($post['email_daily_summary_enabled']),
            'low_stock_threshold'   => max(0, intval($post['email_low_stock_threshold'] ?? $current_email_settings['low_stock_threshold'])),
            'daily_summary_time'    => isset($post['email_daily_summary_time']) ? sanitize_text_field($post['email_daily_summary_time']) : $current_email_settings['daily_summary_time'],
        ];
        if (empty($email_settings['recipient_email'])) {
            $email_settings['recipient_email'] = $current_email_settings['recipient_email'];
        }
        WC_Multi_Store_Email_Notifications::update_settings($email_settings);

        // Reschedule daily summary if settings changed
        if (class_exists('WC_Multi_Store_Email_Notifications')) {
            (new WC_Multi_Store_Email_Notifications())->schedule_daily_summary();
        }

        // Reschedule sync check with new interval
        if (class_exists('WC_Multi_Store_Action_Scheduler_Manager')) {
            WC_Multi_Store_Action_Scheduler_Manager::reschedule_sync_check();
        }

        if (WC_Multi_Store_Settings::update_all($settings)) {
            WC_Admin_Settings::add_message(__('Settings saved successfully.', 'multi-store-sync-for-woocommerce'));

            // Turning the mode on also clears what is already waiting: queue the primary's data
            // for every unresolved conflict (they resolve once the queue processes them).
            if ($settings['primary_authoritative'] && empty($previous_settings['primary_authoritative'])) {
                $queued_conflicts = WC_Multi_Store_Conflict_Detector::resolve_all('', 'overwrite');
                if ($queued_conflicts > 0) {
                    WC_Admin_Settings::add_message(sprintf(
                        /* translators: %d: number of conflicts queued for resolution. */
                        _n('%d existing conflict was queued to be overwritten from the primary site.', '%d existing conflicts were queued to be overwritten from the primary site.', $queued_conflicts, 'multi-store-sync-for-woocommerce'),
                        $queued_conflicts
                    ));
                }
            }

            $category_match_changed = ($previous_settings['category_match_by'] ?? 'slug') !== $settings['category_match_by']
                || ($previous_settings['category_match_mode'] ?? 'full_path') !== $settings['category_match_mode'];

            // Only worth the warning if there's already a store that may have
            // synced categories/tags under the OLD matching rule — a fresh
            // install has nothing to reconcile yet.
            if ($category_match_changed && !empty(WC_Multi_Store_Settings::get_stores())) {
                WC_Admin_Settings::add_message(__(
                    'Category/tag matching method changed: remote stores already have categories/tags created under the previous rule. Products synced under the new rule may create duplicate categories/tags on remote stores instead of reusing the existing ones. Review remote categories/tags after the next sync.',
                    'multi-store-sync-for-woocommerce'
                ));
            }
        }
    }

    /**
     * Handle save weekly verification settings
     */
    private function handle_save_weekly_verification(): void {
        $this->require_manage_capability();
        $post = wp_unslash($_POST);
        $valid_sync_types = ['use_default', 'full_product', 'price_quantity_categories', 'price_quantity', 'quantity'];
        $valid_options = ['use_default', 'enabled', 'disabled'];

        $settings = [
            'enabled' => isset($post['verification_enabled']),
            'schedule' => isset($post['verification_schedule']) ? sanitize_text_field($post['verification_schedule']) : 'weekly',
            'day_of_week' => intval($post['verification_day'] ?? 1),
            'time_of_day' => isset($post['verification_time']) ? sanitize_text_field($post['verification_time']) : '02:00',
            'check_stock' => isset($post['check_stock']),
            'check_prices' => isset($post['check_prices']),
            'product_limit' => intval($post['product_limit'] ?? 0),
            'batch_size' => max(1, min(100, intval($post['batch_size'] ?? 20))),
            'sample_mode' => isset($post['sample_mode']) ? sanitize_text_field($post['sample_mode']) : 'all',
            'auto_correct' => isset($post['auto_correct']),
            'auto_correct_limit' => max(0, min(10000, intval($post['auto_correct_limit'] ?? 500))),
            'email_enabled' => isset($post['email_enabled']),
            'email_recipients' => isset($post['email_recipients']) ? sanitize_text_field($post['email_recipients']) : '',
            // Auto-correct sync settings
            'weekly_sync_type' => isset($post['weekly_sync_type']) && in_array($post['weekly_sync_type'], $valid_sync_types, true)
                ? sanitize_text_field($post['weekly_sync_type'])
                : 'use_default',
            'weekly_stock_sync' => isset($post['weekly_stock_sync']) && in_array($post['weekly_stock_sync'], $valid_options, true)
                ? sanitize_text_field($post['weekly_stock_sync'])
                : 'use_default',
            'weekly_category_auto_create' => isset($post['weekly_category_auto_create']) && in_array($post['weekly_category_auto_create'], $valid_options, true)
                ? sanitize_text_field($post['weekly_category_auto_create'])
                : 'use_default',
        ];

        if (WC_Multi_Store_Weekly_Sync_Verifier::update_settings($settings)) {
            // Reschedule if settings changed
            WC_Multi_Store_Weekly_Sync_Verifier::schedule_verification();

            WC_Admin_Settings::add_message(__('Weekly verification settings saved successfully.', 'multi-store-sync-for-woocommerce'));
        }
    }

    /**
     * Handle reschedule actions
     */
    private function handle_reschedule_actions(): void {
        $this->require_manage_capability();
        if (!class_exists('WC_Multi_Store_Action_Scheduler_Manager')) {
            WC_Admin_Settings::add_error(__('Action Scheduler Manager not available.', 'multi-store-sync-for-woocommerce'));
            return;
        }

        if (!WC_Multi_Store_Action_Scheduler_Manager::is_available()) {
            WC_Admin_Settings::add_error(__('Action Scheduler is not available. Make sure WooCommerce is active.', 'multi-store-sync-for-woocommerce'));
            return;
        }

        WC_Multi_Store_Action_Scheduler_Manager::reschedule_all();

        WC_Admin_Settings::add_message(sprintf(
            /* translators: %s: time when actions were rescheduled. */
            __('Actions rescheduled successfully at %s. Refresh the page to see updated times.', 'multi-store-sync-for-woocommerce'),
            date('H:i:s', time())
        ));
    }

    /**
     * Handle clear queue items by status
     */
    private function handle_clear_queue(string $status): void {
        $this->require_manage_capability();

        $deleted = match ($status) {
            'pending' => WC_Multi_Store_Queue_Table::clear_pending(),
            'failed' => WC_Multi_Store_Queue_Table::clear_failed(),
            'completed' => WC_Multi_Store_Queue_Table::clear_completed(),
            default => 0,
        };

        WC_Admin_Settings::add_message(sprintf(
            /* translators: 1: number of cleared queue items, 2: queue status. */
            __('Cleared %1$d %2$s queue items.', 'multi-store-sync-for-woocommerce'),
            $deleted ?: 0,
            $status
        ));
    }

    /**
     * Handle reset stuck queue items
     */
    private function handle_reset_stuck_queue(): void {
        $this->require_manage_capability();
        $reset_count = WC_Multi_Store_Queue_Table::reset_stuck_items(10);

        if ($reset_count > 0) {
            WC_Admin_Settings::add_message(sprintf(
                /* translators: %d: number of queue items reset. */
                __('Reset %d stuck items back to pending status.', 'multi-store-sync-for-woocommerce'),
                $reset_count
            ));
        } else {
            WC_Admin_Settings::add_message(__('No stuck items found.', 'multi-store-sync-for-woocommerce'));
        }
    }

    /**
     * Handle retry failed queue items
     */
    private function handle_retry_failed_queue(): void {
        $this->require_manage_capability();
        $retry_count = WC_Multi_Store_Queue_Table::retry_failed_items();

        if ($retry_count > 0) {
            WC_Admin_Settings::add_message(sprintf(
                /* translators: %d: number of failed queue items queued for retry. */
                __('Queued %d failed items for retry.', 'multi-store-sync-for-woocommerce'),
                $retry_count
            ));
        } else {
            WC_Admin_Settings::add_message(__('No failed items to retry.', 'multi-store-sync-for-woocommerce'));
        }
    }

    /**
     * Handle run verification now
     */
    private function handle_run_verification_now(): void {
        $this->require_manage_capability();
        WC_Multi_Store_Logger::write('Manual weekly verification triggered from admin');

        // Check if WC_Multi_Store_Weekly_Sync_Verifier exists
        if (!class_exists('WC_Multi_Store_Weekly_Sync_Verifier')) {
            WC_Admin_Settings::add_error(__('Weekly Sync Verifier class not found.', 'multi-store-sync-for-woocommerce'));
            return;
        }

        // Run verification immediately (synchronously)
        try {
            $result = WC_Multi_Store_Weekly_Sync_Verifier::run_verification();

            // Handle error responses
            if (isset($result['error'])) {
                $error_messages = [
                    'No stores configured' => __('No stores are configured. Please add stores in the Stores tab first.', 'multi-store-sync-for-woocommerce'),
                    'No active stores' => __('No active stores found. Please ensure at least one store has "Active" status.', 'multi-store-sync-for-woocommerce'),
                    'No products to verify' => __('No products found to verify. Check your verification settings.', 'multi-store-sync-for-woocommerce'),
                ];
                $message = $error_messages[$result['error']] ?? $result['error'];
                WC_Admin_Settings::add_error($message);
                return;
            }

            if ($result && isset($result['discrepancies_found'])) {
                if ($result['discrepancies_found'] > 0) {
                    WC_Admin_Settings::add_message(sprintf(
                        /* translators: 1: products checked, 2: stores checked, 3: discrepancies found. */
                        __('Verification completed! Checked %1$d products across %2$d stores. Found %3$d discrepancies. Scroll down to see the report.', 'multi-store-sync-for-woocommerce'),
                        $result['products_checked'] ?? 0,
                        $result['stores_checked'] ?? 0,
                        $result['discrepancies_found']
                    ));
                } else {
                    WC_Admin_Settings::add_message(sprintf(
                        /* translators: 1: products checked, 2: stores checked. */
                        __('Verification completed! All %1$d products are in sync across %2$d stores.', 'multi-store-sync-for-woocommerce'),
                        $result['products_checked'] ?? 0,
                        $result['stores_checked'] ?? 0
                    ));
                }
            } else {
                WC_Admin_Settings::add_message(__('Verification completed. Refresh the page to see results.', 'multi-store-sync-for-woocommerce'));
            }
        } catch (Exception $e) {
            WC_Multi_Store_Logger::write('Verification error: ' . $e->getMessage(), 'error');
            WC_Admin_Settings::add_error(sprintf(
                /* translators: %s: verification error message. */
                __('Verification failed: %s', 'multi-store-sync-for-woocommerce'),
                $e->getMessage()
            ));
        }
    }

    // phpcs:enable WordPress.Security.NonceVerification.Missing

    /**
     * Enqueue admin scripts and styles
     *
     * @param string $hook Current admin page
     */
    public function enqueue_admin_scripts(string $hook): void {
        // Only load on WooCommerce settings page with our tab
        if ($hook !== 'woocommerce_page_wc-settings') {
            return;
        }

        // Check if we're on our tab
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin-screen context check.
        $tab = isset($_GET['tab']) ? sanitize_text_field(wp_unslash($_GET['tab'])) : '';
        if ($tab !== 'multi_store_sync') {
            return;
        }

        wp_enqueue_style(
            'wc-mss-admin',
            WC_MSS_PLUGIN_URL . 'admin/css/admin-styles.css',
            [],
            WC_MSS_VERSION
        );

        wp_enqueue_script(
            'wc-mss-admin-ui',
            WC_MSS_PLUGIN_URL . 'admin/js/admin-ui.js',
            ['wp-util', 'wp-i18n'],
            WC_MSS_VERSION,
            true
        );
        $script_deps = ['wc-mss-admin-ui', 'wp-i18n'];

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin-screen context check.
        $chart_section = isset($_GET['section']) ? sanitize_text_field(wp_unslash($_GET['section'])) : '';
        if ($chart_section === 'settings') {
            wp_enqueue_style('wp-jquery-ui-dialog');
            $script_deps[] = 'jquery-ui-dialog';
        }
        if (in_array($chart_section, ['api-usage', ''], true)) {
            wp_enqueue_script(
                'wc-mss-chartjs',
                WC_MSS_PLUGIN_URL . 'admin/js/vendor/chart.min.js',
                [],
                WC_MSS_VERSION,
                true
            );
            $script_deps[] = 'wc-mss-chartjs';
        }

        wp_enqueue_script(
            'wc-mss-admin',
            WC_MSS_PLUGIN_URL . 'admin/js/admin-scripts.js',
            $script_deps,
            WC_MSS_VERSION,
            true
        );

        wp_set_script_translations('wc-mss-admin', 'multi-store-sync-for-woocommerce', WC_MSS_PLUGIN_DIR . 'languages');
        wp_set_script_translations('wc-mss-admin-ui', 'multi-store-sync-for-woocommerce', WC_MSS_PLUGIN_DIR . 'languages');

        wp_localize_script('wc-mss-admin', 'wcMssAdmin', [
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('wc_mss_admin'),
            'force_sync_nonce' => wp_create_nonce('wc_mss_force_sync_all'),
            'health_check_nonce' => wp_create_nonce('wc_mss_run_health_check'),
            'single_store_nonce' => wp_create_nonce('wc_mss_check_single_store'),
            'store_diagnostic_nonce' => wp_create_nonce('wc_mss_store_diagnostic'),
            'test_app_password_nonce' => wp_create_nonce('wc_mss_test_app_password'),
            'scan_categories_nonce' => wp_create_nonce('wc_mss_scan_categories'),
            'stop_sync_nonce' => wp_create_nonce('wc_mss_stop_sync'),
            'verification_i18n' => [
                'starting' => __('Starting...', 'multi-store-sync-for-woocommerce'),
                'verifying' => __('Verifying products...', 'multi-store-sync-for-woocommerce'),
                'products' => __('products', 'multi-store-sync-for-woocommerce'),
                'batch' => __('Batch', 'multi-store-sync-for-woocommerce'),
                'discrepancies' => __('Discrepancies', 'multi-store-sync-for-woocommerce'),
                'completed' => __('Verification completed!', 'multi-store-sync-for-woocommerce'),
                'completed_results' => __('Verification completed. Refresh page to see results.', 'multi-store-sync-for-woocommerce'),
                'partial' => __('Verification was incomplete because a batch failed. Run it again.', 'multi-store-sync-for-woocommerce'),
                'cancelled' => __('Verification cancelled', 'multi-store-sync-for-woocommerce'),
                'waiting' => __('Waiting for background process...', 'multi-store-sync-for-woocommerce'),
                'background' => __('The verification is running in the background. Refresh this page to check progress.', 'multi-store-sync-for-woocommerce'),
                'working' => __('Processing...', 'multi-store-sync-for-woocommerce'),
                'confirm_stop_weekly' => __('Are you sure you want to disable weekly verification? You can re-enable it in the settings above.', 'multi-store-sync-for-woocommerce'),
                'confirm_stop_all' => __('WARNING: This will clear the entire queue and cancel pending sync jobs. The plugin will remain active. Products currently waiting to sync will be removed. Are you sure?', 'multi-store-sync-for-woocommerce'),
                'confirm_orphans' => __('This will queue all orphan products for deletion from their respective remote stores. Are you sure?', 'multi-store-sync-for-woocommerce'),
            ],
            'i18n' => [
                'confirm_sync_all' => __('Are you sure you want to force sync ALL products? This will queue all products for immediate sync.', 'multi-store-sync-for-woocommerce'),
                'syncing' => __('Syncing...', 'multi-store-sync-for-woocommerce'),
                'request_failed' => __('Request failed', 'multi-store-sync-for-woocommerce'),
                'copied' => __('Copied!', 'multi-store-sync-for-woocommerce'),
                'copy_failed' => __('Failed to copy. Please copy manually.', 'multi-store-sync-for-woocommerce'),
                'view_details' => __('View Details', 'multi-store-sync-for-woocommerce'),
                'hide_details' => __('Hide Details', 'multi-store-sync-for-woocommerce'),
                'total_requests' => __('Total Requests', 'multi-store-sync-for-woocommerce'),
                'successful' => __('Successful', 'multi-store-sync-for-woocommerce'),
                'failed' => __('Failed', 'multi-store-sync-for-woocommerce'),
                'failed_to_update' => __('Failed to update setting', 'multi-store-sync-for-woocommerce'),
                'dismiss_notice' => __('Dismiss this notice.', 'multi-store-sync-for-woocommerce'),
            ],
        ]);

        // Add section-specific data
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin-screen context check.
        $section = isset($_GET['section']) ? sanitize_text_field(wp_unslash($_GET['section'])) : '';

        if (in_array($section, ['', 'weekly-verification'], true)) {
            wp_enqueue_script('wc-mss-verification', WC_MSS_PLUGIN_URL . 'admin/js/verification.js', ['wc-mss-admin'], WC_MSS_VERSION, true);
        }

        // Chart data for API usage page
        if ($section === 'api-usage' && class_exists('WC_Multi_Store_API_Usage_Tracker')) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only chart range selector.
            $days = isset($_GET['days']) ? absint(wp_unslash($_GET['days'])) : 30;
            $args = [
                'start_date' => date('Y-m-d', strtotime("-{$days} days")),
                'end_date' => date('Y-m-d'),
                'days' => $days,
            ];
            $daily_trend = WC_Multi_Store_API_Usage_Tracker::get_daily_trend($args);
            wp_localize_script('wc-mss-admin', 'wcMssChartData', $daily_trend);
        }

        // Store data for stores page (category/tag product counts)
        if ($section === 'stores' || $section === '') {
            $categories = get_terms([
                'taxonomy' => 'product_cat',
                'hide_empty' => false,
            ]);
            $tags = get_terms([
                'taxonomy' => 'product_tag',
                'hide_empty' => false,
            ]);

            $cat_counts = [];
            if (!is_wp_error($categories)) {
                foreach ($categories as $cat) {
                    $cat_counts[$cat->term_id] = intval($cat->count);
                }
            }

            $tag_counts = [];
            if (!is_wp_error($tags)) {
                foreach ($tags as $tag) {
                    $tag_counts[$tag->term_id] = intval($tag->count);
                }
            }

            $product_count = wp_count_posts('product');
            $total_products = intval($product_count->publish ?? 0);

            wp_localize_script('wc-mss-admin', 'wcMssStoreData', [
                'totalProducts' => $total_products,
                'categoryProducts' => $cat_counts,
                'tagProducts' => $tag_counts,
            ]);
        }

        // Strings for the logs page
        if ($section === 'logs') {
            wp_localize_script('wc-mss-admin', 'wcMssLogsData', [
                'i18n' => [
                    'confirm_clear_log' => __('Are you sure you want to clear all sync logs? This cannot be undone.', 'multi-store-sync-for-woocommerce'),
                    'no_log_entries' => __('No log entries found.', 'multi-store-sync-for-woocommerce'),
                    'failed_to_clear_logs' => __('Failed to clear logs', 'multi-store-sync-for-woocommerce'),
                    'confirm_clear_warnings_errors' => __('Remove all [WARNING] and [ERROR] entries from the log? INFO entries will be kept.', 'multi-store-sync-for-woocommerce'),
                    'no_warnings_errors' => __('No warnings or errors found — everything looks good!', 'multi-store-sync-for-woocommerce'),
                    'failed_to_clear' => __('Failed to clear', 'multi-store-sync-for-woocommerce'),
                    'please_enter_sku' => __('Please enter at least one SKU', 'multi-store-sync-for-woocommerce'),
                    'please_select_category' => __('Please select a category', 'multi-store-sync-for-woocommerce'),
                    'queuing' => __('Queuing...', 'multi-store-sync-for-woocommerce'),
                    'force_full_sync' => __('Force Full Sync', 'multi-store-sync-for-woocommerce'),
                    'refresh_to_see_logs' => __('Refresh the page in a moment to see the sync log entries appear below.', 'multi-store-sync-for-woocommerce'),
                    'an_error_occurred' => __('An error occurred', 'multi-store-sync-for-woocommerce'),
                ],
            ]);
        }

        // Strings for the discrepancies page's category-scan feature
        if ($section === 'discrepancies') {
            wp_localize_script('wc-mss-admin', 'wcMssDiscrepanciesData', [
                'i18n' => [
                    'no_active_stores' => __('No active stores found.', 'multi-store-sync-for-woocommerce'),
                    'starting_scan' => __('Starting scan…', 'multi-store-sync-for-woocommerce'),
                    'scanning' => __('Scanning:', 'multi-store-sync-for-woocommerce'),
                    'scan_complete' => __('Scan complete.', 'multi-store-sync-for-woocommerce'),
                    'unknown_error' => __('Unknown error', 'multi-store-sync-for-woocommerce'),
                    'request_failed' => __('Request failed.', 'multi-store-sync-for-woocommerce'),
                    'all_match' => __('All categories match across all stores!', 'multi-store-sync-for-woocommerce'),
                    'mismatch_count_label' => __('product(s) with category mismatch', 'multi-store-sync-for-woocommerce'),
                    'local' => __('local', 'multi-store-sync-for-woocommerce'),
                    'remote' => __('remote', 'multi-store-sync-for-woocommerce'),
                ],
            ]);
        }

        // Strings for the sync-profiles page
        if ($section === 'sync-profiles') {
            wp_localize_script('wc-mss-admin', 'wcMssSyncProfilesData', [
                'i18n' => [
                    'enter_name' => __('Please enter a profile name.', 'multi-store-sync-for-woocommerce'),
                    'saving' => __('Saving…', 'multi-store-sync-for-woocommerce'),
                    'save_profile' => __('Save Profile', 'multi-store-sync-for-woocommerce'),
                    'error_saving' => __('Error saving profile.', 'multi-store-sync-for-woocommerce'),
                    /* translators: %s: preset name. */
                    'confirm_apply_preset' => __('Apply preset "%s"? This will overwrite your current settings.', 'multi-store-sync-for-woocommerce'),
                    'error_applying_preset' => __('Error applying preset.', 'multi-store-sync-for-woocommerce'),
                    /* translators: %s: profile name. */
                    'confirm_apply_profile' => __('Apply profile "%s"? This will overwrite your current settings.', 'multi-store-sync-for-woocommerce'),
                    'error_applying_profile' => __('Error applying profile.', 'multi-store-sync-for-woocommerce'),
                    'error_exporting_profile' => __('Error exporting profile.', 'multi-store-sync-for-woocommerce'),
                    /* translators: %s: profile name. */
                    'confirm_delete_profile' => __('Delete profile "%s"? This cannot be undone.', 'multi-store-sync-for-woocommerce'),
                    'error_deleting_profile' => __('Error deleting profile.', 'multi-store-sync-for-woocommerce'),
                ],
            ]);
        }

        // Strings for the category/tag mapping page
        if ($section === 'category-mapping') {
            wp_localize_script('wc-mss-admin', 'wcMssCategoryMappingData', [
                'i18n' => [
                    'loading' => __('Loading…', 'multi-store-sync-for-woocommerce'),
                    'load_failed' => __('Failed to load categories/tags for this store.', 'multi-store-sync-for-woocommerce'),
                    'no_mapping' => __('— Don\'t map (send as-is) —', 'multi-store-sync-for-woocommerce'),
                    'skip' => __('— Skip (don\'t sync) —', 'multi-store-sync-for-woocommerce'),
                    'saving' => __('Saving…', 'multi-store-sync-for-woocommerce'),
                    'saved' => __('Saved ✓', 'multi-store-sync-for-woocommerce'),
                    'save_failed' => __('Failed to save', 'multi-store-sync-for-woocommerce'),
                ],
            ]);
        }

        // Strings for the attribute name/value mapping page
        if ($section === 'attribute-mapping') {
            wp_localize_script('wc-mss-admin', 'wcMssAttributeMappingData', [
                'i18n' => [
                    'loading' => __('Loading…', 'multi-store-sync-for-woocommerce'),
                    'load_failed' => __('Failed to load attributes for this store.', 'multi-store-sync-for-woocommerce'),
                    'no_mapping' => __('— Don\'t map (send as-is) —', 'multi-store-sync-for-woocommerce'),
                    'skip' => __('— Skip (don\'t sync) —', 'multi-store-sync-for-woocommerce'),
                    'saving' => __('Saving…', 'multi-store-sync-for-woocommerce'),
                    'saved' => __('Saved ✓', 'multi-store-sync-for-woocommerce'),
                    'save_failed' => __('Failed to save', 'multi-store-sync-for-woocommerce'),
                    'no_values' => __('This attribute has no terms to map.', 'multi-store-sync-for-woocommerce'),
                ],
            ]);
        }
    }

    /**
     * AJAX: Test connection to store
     */
    public function ajax_test_connection(): void {
        check_ajax_referer('wc_mss_admin', 'nonce');

        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error('Unauthorized');
        }

        $store_url = isset($_POST['store_url']) && is_string($_POST['store_url']) ? esc_url_raw(wp_unslash($_POST['store_url'])) : '';
        $consumer_key = isset($_POST['consumer_key']) && is_string($_POST['consumer_key']) ? sanitize_text_field(wp_unslash($_POST['consumer_key'])) : '';
        $consumer_secret = isset($_POST['consumer_secret']) && is_string($_POST['consumer_secret']) ? sanitize_text_field(wp_unslash($_POST['consumer_secret'])) : '';

        if (empty($store_url) || !WC_Multi_Store_Settings::is_safe_remote_url($store_url)) {
            wp_send_json_error(__('Store URL is not allowed.', 'multi-store-sync-for-woocommerce'));
        }

        $api = WC_Multi_Store_API_Client::for_store($store_url, [
            'consumer_key' => $consumer_key,
            'consumer_secret' => $consumer_secret,
        ]);

        $result = $api->test_connection();

        if (is_wp_error($result)) {
            wp_send_json_error($result->get_error_message());
        } else {
            wp_send_json_success(__('Connection successful!', 'multi-store-sync-for-woocommerce'));
        }
    }

    /**
     * Handle force sync all AJAX request - schedules via Action Scheduler
     */
    public function ajax_force_sync_all(): void {
        check_ajax_referer('wc_mss_force_sync_all', 'nonce');

        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(['message' => __('Unauthorized', 'multi-store-sync-for-woocommerce')]);
            return;
        }

        // Check Action Scheduler is available
        if (!function_exists('as_schedule_single_action') || !function_exists('as_get_scheduled_actions')) {
            wp_send_json_error(['message' => __('Action Scheduler not available.', 'multi-store-sync-for-woocommerce')]);
            return;
        }

        // Get stores - bypass cache to ensure fresh data
        $stores = WC_Multi_Store_Settings::get_active_stores(false);

        if (empty($stores)) {
            $all_stores = WC_Multi_Store_Settings::get_stores();
            WC_Multi_Store_Logger::write(sprintf(
                'Force sync failed: No active stores. Total stores: %d',
                count($all_stores)
            ), 'warning');
            wp_send_json_error(['message' => __('No active stores configured. Please ensure at least one store has Status set to "Active".', 'multi-store-sync-for-woocommerce')]);
            return;
        }

        // Get product count for the message
        $product_count = wp_count_posts('product');
        $total_products = (int) ($product_count->publish ?? 0);

        if ($total_products === 0) {
            wp_send_json_error(['message' => __('No products found to sync.', 'multi-store-sync-for-woocommerce')]);
            return;
        }

        try {
            $scheduled = WC_Multi_Store_Action_Scheduler_Manager::restart_force_sync();
            if (!$scheduled) {
                WC_Multi_Store_Logger::write('Force sync scheduling failed: Action Scheduler returned no action ID.', 'error');
            }
        } catch (\Throwable $e) {
            WC_Multi_Store_Logger::write('Force sync scheduling failed: ' . $e->getMessage(), 'error');
            $scheduled = false;
        }

        if (!$scheduled) {
            wp_send_json_error(['message' => __('Could not schedule force sync. Check the Logs tab and try again.', 'multi-store-sync-for-woocommerce')]);
        }

        WC_Multi_Store_Logger::write(sprintf(
            'Force sync scheduled: %d published products to check for sync to %d stores',
            $total_products,
            count($stores)
        ), 'info');

        wp_send_json_success([
            'message' => sprintf(
                /* translators: %d: number of published products to check for force sync. */
                __('Force sync scheduled! %d products will be checked and eligible products queued. Check the Logs tab for progress.', 'multi-store-sync-for-woocommerce'),
                $total_products
            )
        ]);
    }

    /**
     * Process force sync batch (called by Action Scheduler)
     * Processes 50 products per batch to reduce Action Scheduler overhead
     */
    public static function process_force_sync_batch(int $page = 1, int $examined = 0, int $accepted = 0, ?int $after_id = null): void {
        $batch_size = 50; // Process 50 products per Action Scheduler action

        $args = [
            'post_type' => 'product',
            'post_status' => 'publish',
            'posts_per_page' => $batch_size,
            'paged' => $page,
            'fields' => 'ids',
            'orderby' => 'ID',
            'order' => 'ASC',
            'no_found_rows' => true,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        ];

        if ($after_id === null) {
            // Already scheduled actions can still carry only a page number.
            $query = new WP_Query($args);
        } else {
            unset($args['paged']);
            $args['wc_mss_force_sync_after_id'] = $after_id;
            $after_cursor = static function (string $where, WP_Query $query) use ($after_id): string {
                if ($query->get('wc_mss_force_sync_after_id') !== $after_id) {
                    return $where;
                }

                global $wpdb;
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name comes from WordPress.
                return $where . $wpdb->prepare(" AND {$wpdb->posts}.ID > %d", $after_id);
            };
            add_filter('posts_where', $after_cursor, 10, 2);
            try {
                $query = new WP_Query($args);
            } finally {
                remove_filter('posts_where', $after_cursor, 10);
            }
        }
        $product_ids = $query->posts;

        $batch_count = count($product_ids);

        if ($batch_count > 0) {
            $examined += $batch_count;
            $accepted += WC_MSS()->queue_manager->add_products($product_ids, 'force_sync', 1);
        }

        if ($batch_count === $batch_size) {
            if (!WC_Multi_Store_Action_Scheduler_Manager::schedule_force_sync_batch($page + 1, $examined, $accepted, (int) max($product_ids))) {
                $message = sprintf(
                    'Could not schedule page %d after examining %d products and accepting %d queue requests.',
                    $page + 1,
                    $examined,
                    $accepted
                );
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Action Scheduler catches the exception and records the failed action.
                throw new \RuntimeException($message);
            }

            // Log progress on the first batch and every 10 batches after that.
            if ($page === 1 || $page % 10 === 0) {
                WC_Multi_Store_Logger::write(sprintf(
                    'Force sync progress (batch %d): %d products examined, %d product-store queue requests accepted',
                    $page,
                    $examined,
                    $accepted
                ), 'info');
            }
            return;
        }

        WC_Multi_Store_Logger::write(sprintf(
            'Force sync queueing complete: %d products examined, %d product-store queue requests accepted',
            $examined,
            $accepted
        ), $accepted > 0 ? 'info' : 'warning');
    }

    /**
     * AJAX: Delete sync history
     */
    public function ajax_delete_history(): void {
        check_ajax_referer('wc_mss_admin', 'nonce');

        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(['message' => __('Unauthorized', 'multi-store-sync-for-woocommerce')]);
            return;
        }

        $delete_type = isset($_POST['delete_type']) ? sanitize_text_field(wp_unslash($_POST['delete_type'])) : '';

        if (empty($delete_type)) {
            wp_send_json_error(['message' => __('Invalid deletion type', 'multi-store-sync-for-woocommerce')]);
            return;
        }

        $deleted = 0;

        switch ($delete_type) {
            case 'all':
                // Clear all history
                if (WC_Multi_Store_Sync_History::clear_all()) {
                    $deleted = -1; // Signal all deleted
                }
                break;

            case 'errors':
                // Delete only error records
                $deleted = WC_Multi_Store_Sync_History::delete_errors();
                break;

            case 'successful':
                // Delete only successful records
                $deleted = WC_Multi_Store_Sync_History::delete_successful();
                break;

            case 'older_than':
                // Delete records older than X days
                $days = isset($_POST['days']) ? absint(wp_unslash($_POST['days'])) : 30;
                $deleted = WC_Multi_Store_Sync_History::cleanup_old_records($days);
                break;

            case 'by_store':
                // Delete records for specific store
                $store_url = isset($_POST['store_url']) ? esc_url_raw(wp_unslash($_POST['store_url'])) : '';
                if (!empty($store_url)) {
                    $deleted = WC_Multi_Store_Sync_History::delete_by_store($store_url);
                }
                break;

            default:
                wp_send_json_error(['message' => __('Unknown deletion type', 'multi-store-sync-for-woocommerce')]);
                return;
        }

        if ($deleted === -1) {
            wp_send_json_success([
                'message' => __('All history records deleted successfully', 'multi-store-sync-for-woocommerce'),
                'deleted' => 0,
                'remaining' => 0,
            ]);
        } elseif ($deleted > 0) {
            $remaining = WC_Multi_Store_Sync_History::get_count();
            wp_send_json_success([
                'message' => sprintf(
                    /* translators: %d: number of history records deleted. */
                    __('%d history records deleted successfully', 'multi-store-sync-for-woocommerce'),
                    $deleted
                ),
                'deleted' => $deleted,
                'remaining' => $remaining,
            ]);
        } else {
            wp_send_json_error(['message' => __('No records found to delete', 'multi-store-sync-for-woocommerce')]);
        }
    }

}

return new WC_Multi_Store_Settings_Integration();
